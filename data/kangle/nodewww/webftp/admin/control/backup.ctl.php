<?php
needRole('admin');
class BackupControl extends control
{
	public function resetTime()
	{
		$this->require_post();
		// 原实现忽略写入结果仍重新渲染表单：数据库异常时备份计时未清零，
		// 定时备份会认为本轮已执行而跳过，用户以为重置成功。两项时间需单事务
		// 一起成功/回滚，避免只清零其中一项。
		if (daocall('setting', 'addMany', array(array('last_all_time' => 0, 'backup_last_time' => 0))) !== true) {
			exit('重置备份计时失败（数据库写入异常）');
		}

		return $this->addForm();
	}

	public function restore()
	{
		/* 兼容既有调用方：GET 仅作只读展示（列出备份目录 + 渲染恢复向导），
		 * 真正触发恢复仍由 shell.php 后台执行；这里不写库、不执行命令，
		 * 无需强制 POST，避免旧书签/自动恢复向导入口变成 405。 */
		$setting = daocall('setting', 'getAll', array());
		$setting = is_array($setting) ? $setting : array();
		$ftp_dir = daocall('setting', 'get', array('ftp_dir'));
		$ftp_dir = is_scalar($ftp_dir) ? strval($ftp_dir) : '';
		$backup_dir = (isset($setting['backup_dir']) && is_scalar($setting['backup_dir'])
			&& strval($setting['backup_dir']) !== '') ? strval($setting['backup_dir']) : '/backup/';
		// backup_save_place 为可选配置（与 backupremote.ctl.php 一致缺省 'l' 本地），
		// getAll 缺键或数组脏值时直接取值 PHP 8 告警/类型错误；归一为标量默认值。
		$backup_save_place = isset($setting['backup_save_place']) ? $setting['backup_save_place'] : 'l';

		if (!is_scalar($backup_save_place)) {
			$backup_save_place = 'l';
		}

		$backup_save_place = strval($backup_save_place);

		// 远程备份目录列举需等待 FTP 连接/列表返回，只读会话：先释放文件会话锁。
		ep_session_release_lock();

		// 目录由备份任务创建。读取异常和失败返回值都应清空上一次的选择。
		try {
			if ($backup_save_place === 'r') {
				$listdir = apicall('restore', 'listFtpDirFile', array($ftp_dir));
			} else {
				$listdir = apicall('restore', 'listLocalDirFile', array($backup_dir));
			}
		} catch (Exception $e) {
			$listdir = false;
		}

		$listingFailed = false;
		if (!is_array($listdir)) {
			$listingFailed = true;
			$listdir = array();
		}

		/* 备份目录条目若混入数组/对象，模板 escape/substr 会告警或 500；只保留非空标量。 */
		$clean_dirs = array();

		foreach ($listdir as $item) {
			if (is_scalar($item) && strval($item) !== '') {
				$clean_dirs[] = strval($item);
			}
		}

		$listdir = $clean_dirs;
		$this->_tpl->assign('listdir', $listdir);
		$this->_tpl->assign('backup_dir', $backup_dir);
		$this->_tpl->assign('backup_save_place', $backup_save_place);
		/* backup/restore.html 直接输出 {{$dir}} 与 {{$cmd}}。从 backup/index.html
		 * 的「自动恢复向导」进入时不带 dir 参数，或 dir 被过滤为空直接返回时，
		 * 原实现都不会赋值，PHP 8 报 Undefined array key / property on null。
		 * 先给空串兜底，携带 dir 的分支再覆盖。 */
		$this->_tpl->assign('dir', '');
		$this->_tpl->assign('cmd', '');
		$this->_tpl->assign('restore_site', '');
		$this->_tpl->assign('restore_error', '');
		$this->_tpl->assign('restore_invalid_site', false);
		if ($listingFailed) {
			$this->_tpl->assign('restore_error', '读取备份目录失败，请检查存储配置后重试。');
			return $this->fetch('backup/restore.html');
		}

		// 切换备份时也要保留单站范围，不能依赖上一条命令是否生成成功。
		$vhost_arg = '';
		if (array_key_exists('vhost', $_REQUEST)) {
			$vhost = is_string($_REQUEST['vhost']) ? ep_request_str('vhost') : '';
			if (!$this->validRestoreVhost($vhost)) {
				$this->_tpl->assign('restore_invalid_site', true);
				$this->_tpl->assign('restore_error', '网站选择无效，未生成恢复命令。');
				return $this->fetch('backup/restore.html');
			}
			$this->_tpl->assign('restore_site', $vhost);
			$vhost_arg = ' ' . escapeshellarg($vhost);
		}

		if (array_key_exists('dir', $_REQUEST)) {
			// 与 RestoreAPI::restore 的单层目录约束一致，过期选择或列举失败时不提供命令。
			$dir = ep_request_str('dir');
			if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $dir)
				|| $dir === '0' || strpos($dir, '..') !== false || !in_array($dir, $listdir, true)) {
				$this->_tpl->assign('restore_error', '所选备份不存在或已过期，请重新选择。');
				return $this->fetch('backup/restore.html');
			}

			$cmd = $this->panelShell();
			if ($cmd === false) {
				$this->_tpl->assign('restore_error', '未能生成恢复命令，请检查面板 CLI 配置。');
				return $this->fetch('backup/restore.html');
			}
			if (strncasecmp(PHP_OS, 'WIN', 3) != 0) {
				$cmd = 'nohup ' . $cmd;
			}
			$cmd .= ' restore ' . escapeshellarg($dir) . $vhost_arg;
			$this->_tpl->assign('dir', $dir);
			$this->_tpl->assign('cmd', $cmd);
		}

		return $this->fetch('backup/restore.html');
	}

	private function validRestoreVhost($name)
	{
		// RestoreAPI 用 if ($vhname) 区分单站/全站，字符串 '0' 也会被当成全站。
		return is_string($name) && $name !== '0' && preg_match('/^[A-Za-z0-9._-]+$/D', $name);
	}

	private function panelShell()
	{
		$cmd = apicall('process', 'get_easypanel_shell', array());
		return is_string($cmd) && trim($cmd) !== '' && preg_match('//u', $cmd) ? $cmd : false;
	}

	public function getVhosts()
	{
		try {
			$rows = apicall('vhost', 'get', array(null, 'rows', array('name')));
		} catch (Exception $e) {
			$rows = false;
		}
		// 失败不能伪装成“没有网站”。保留旧客户端依赖的数组和计数。
		if (!is_array($rows)) {
			exit(json_encode(array('vhs' => array(), 'count' => 0, 'error' => 'LIST_UNAVAILABLE')));
		}
		$vhs = array();
		foreach ($rows as $row) {
			if (is_array($row) && isset($row['name']) && $this->validRestoreVhost($row['name'])) {
				$vhs[$row['name']] = array('name' => $row['name']);
			}
		}
		exit(json_encode(array('vhs' => array_values($vhs), 'count' => count($vhs))));
	}

	public function addForm()
	{
		$setting = daocall('setting', 'getAll', array());

		// getAll() 只返回已配置键；模板用 $setting.backup_hour == $i 选默认小时，
		// 未配置时每个循环项都会触发 Undefined array key（null==0 的渲染结果不变）。
		if (!is_array($setting)) {
			$setting = array();
		}

		/* 模板在 foreach 内直接与 $setting.backup_hour / backup_save_place /
		 * volumn_size 比较，未配置时逐项告警；默认空值渲染结果与原 null 一致。 */
		$setting += array(
			'backup_hour' => 0,
			'backup_save_place' => '',
			'volumn_size' => '',
			'ftp_host' => '', 'ftp_port' => '', 'ftp_user' => '', 'ftp_passwd' => '', 'ftp_dir' => ''
		);

		$dir = '/backup/';
		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			$dev = $GLOBALS['node_cfg']['localhost']['dev'] ?? '';
			if (is_string($dev) && $dev !== '') {
				$dir = rtrim($dev, '/\\') . '/backup/';
			}
		}

		$volumn_size = array('200', '650', '1800');
		$backup_save_place = array(
			array('l', '本地'),
			array('r', '远程'),
			array('lr', '本地和远程')
			);
		$this->_tpl->assign('backup_save_place', $backup_save_place);
		$this->_tpl->assign('volumn_size', $volumn_size);
		$this->_tpl->assign('dir', $dir);
		$this->_tpl->assign('setting', $setting);
		return $this->_tpl->fetch('backup/index.html');
	}

	public function add()
	{
		$this->require_post();
		// 先完成全部校验再落库：原实现边存边校验，目录含空格等错误发生在中途，
		// 已经写入了大半设置却直接 exit，形成「部分保存」且没有任何提示。
		$backup_hour = intval(ep_request_str('backup_hour'));

		if ($backup_hour < 0 || 23 < $backup_hour) {
			$backup_hour = 0;
		}

		$backsavedir = ep_request_str('backup_dir');

		if (substr($backsavedir, 0 - 1) == '\\') {
			$len = strlen($backsavedir);
			$backsavedir[$len - 1] = '/';
		}

		if (substr($backsavedir, 0 - 1) != '/') {
			$backsavedir .= '/';
		}

		if (stripos($backsavedir, ' ') !== false) {
			exit('目录中不能包含空格');
		}

		$ftp_host = ep_request_str('ftp_host');
		$ftp_dir = ep_request_str('ftp_dir');

		if ($ftp_host !== '' && $ftp_dir === '') {
			exit('远程目录未设置');
		}

		$ftp_dir = trim($ftp_dir, '/');
		$ftp_dir = trim($ftp_dir, '\\');

		if (stripos($ftp_dir, ' ') !== false) {
			exit('目录中不能包含空格');
		}

		// 表单留空表示不修改：机密字段沿用库里已保存的值，避免偶发保存清空口令。
		$ftp_passwd_val = ep_request_str('ftp_passwd');
		if ($ftp_passwd_val === '') {
			$saved = daocall('setting', 'get', array('ftp_passwd'));
			$ftp_passwd_val = ($saved !== null && $saved !== '') ? $saved : '';
		}
		$backup_passwd_val = ep_request_str('backup_passwd');
		if ($backup_passwd_val === '') {
			$saved = daocall('setting', 'get', array('backup_passwd'));
			$backup_passwd_val = ($saved !== null && $saved !== '') ? $saved : '';
		}

		$settings = array(
			'backup' => ep_request_str('backup'),
			'ftp_host' => $ftp_host,
			'ftp_port' => ep_request_str('ftp_port'),
			'ftp_user' => ep_request_str('ftp_user'),
			'ftp_passwd' => $ftp_passwd_val,
			'backup_all_date' => intval(ep_request_str('backup_all_date')),
			'backup_date' => intval(ep_request_str('backup_date')),
			/* 该值会拼进 7z 命令行 `-v<N>m`：必须收敛为纯数字，阻断 shell 注入。 */
			'volumn_size' => ep_backup_volume_size(ep_request_str('volumn_size')),
			'backup_save_place' => ep_request_str('backup_save_place') ?: 'l',
			'backup_lowrun' => intval(ep_request_str('backup_lowrun')),
			'backup_mysql_single' => intval(ep_request_str('backup_mysql_single')),
			'backup_hour' => $backup_hour,
			'backup_dir' => $backsavedir,
			'ftp_dir' => $ftp_dir,
			'backup_mysql' => intval(ep_request_str('backup_mysql')),
			'backup_passwd' => $backup_passwd_val,
			'backup_save_day' => ep_request_str('backup_save_day'),
			'backup_web' => intval(ep_request_str('backup_web')),
		);

		// 可靠性 + 低负载：17 项备份设置单事务原子写入；任一项失败全部回滚，
		// 避免「保存失败」但前几项已生效的半套配置，并只做一次 SQLite 提交。
		$failed = daocall('setting', 'addMany', array($settings));

		if ($failed !== true) {
			$name = is_string($failed) && $failed !== '__commit__' ? $failed : '数据库事务提交失败';
			exit('保存备份设置失败：' . $name . '（数据库写入异常）');
		}

		return $this->addForm();
	}

	public function testFtp()
	{
		$this->require_post();
		// FTP 连通测试含 10s 连接等待，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$user = ep_request_str('user');
		$host = ep_request_str('host');
		$passwd = ep_request_str('passwd');
		// 端口可能为空串/非数字，直接传给 ftp_connect 的 int 形参在 PHP 8 抛 TypeError。
		$port = ep_ftp_normalize_port(ep_request_str('port'));

		// 编辑页不再回显口令：表单留空时回退用库里已保存的值，便于「保存后复测」。
		if ($host === '') {
			$saved = daocall('setting', 'get', array('ftp_host'));
			$host = ($saved !== null && $saved !== '') ? $saved : '';
		}
		if ($user === '') {
			$saved = daocall('setting', 'get', array('ftp_user'));
			$user = ($saved !== null && $saved !== '') ? $saved : '';
		}
		if ($passwd === '') {
			$saved = daocall('setting', 'get', array('ftp_passwd'));
			$passwd = ($saved !== null && $saved !== '') ? $saved : '';
		}

		/* 主机格式与元数据地址约束：ftp_connect 会真实建 TCP 连接，云元数据
		 * 地址/非法主机不得经此处探测；端口已由 ep_ftp_normalize_port 收敛。 */
		$bare_host = trim(strval($host), '[]');
		$host_ok = $bare_host !== ''
			&& preg_match('/^[A-Za-z0-9._:-]+$/', $bare_host)
			&& strpos($bare_host, '..') === false
			&& (!function_exists('ep_is_admin_http_url') || ep_is_admin_http_url('http://' . $bare_host . '/'));

		// 连接失败时 ftp_connect 返回 false，原实现继续把 false 传给 ftp_login，
		// PHP 8 直接抛 TypeError（500），前端只能显示异常而不是「failed」。
		$ftpcon = $host_ok ? @ftp_connect($host, $port, 10) : false;

		if (!$ftpcon) {
			exit('failed');
		}

		$ftplogin = @ftp_login($ftpcon, $user, $passwd);
		@ftp_close($ftpcon);

		if ($ftplogin) {
			exit('success');
		}

		exit('failed');
	}

	public function backupNow()
	{
		$this->require_post();
		$cmd = $this->panelShell();
		if ($cmd === false) {
			exit(json_encode(array(
				'result' => false,
				'code' => 'SHELL_UNAVAILABLE',
				'msg' => '生成备份命令失败，请检查面板 CLI 配置。',
			)));
		}
		$cmd .= ' backup all';
		if (strncasecmp(PHP_OS, 'WIN', 3) != 0) {
			$cmd .= ' &';
		}

		// 模板用 .text() 显示结果，HTML 标签和实体会原样进入用户复制的命令。
		exit(json_encode(array(
			'result' => true,
			'code' => 'OK',
			'msg' => "请在容器内命令行执行以下命令开始一次全量备份：\n" . $cmd,
		)));
	}

	/**
 	 * Enter description here ...
 	 */
	public function check_mysql()
	{
		/* node.cfg 缺失/脏行时直接取下标在 PHP 8 会告警，且 PDO 以空账号
		 * 重试没有意义；统一按数组/标量归一后再判断。 */
		$G = (isset($GLOBALS['node_cfg']['localhost']) && is_array($GLOBALS['node_cfg']['localhost']))
			? $GLOBALS['node_cfg']['localhost'] : array();
		$user = isset($G['db_user']) && is_scalar($G['db_user']) ? strval($G['db_user']) : '';
		$passwd = isset($G['db_passwd']) && is_scalar($G['db_passwd']) ? strval($G['db_passwd']) : '';
		$port = isset($G['db_port']) && is_scalar($G['db_port']) ? intval($G['db_port']) : 3306;

		if ($port <= 0) {
			$port = 3306;
		}

		if (!$user || !$passwd) {
			return false;
		}

		// 数据库探测可能等待连接，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// CVE-2026-151070：固定 utf8mb4 连接字符集，规避 gb18030 下 mysqlnd 转义绕过。
		$dsn = 'mysql:host=localhost;port=' . $port . ';charset=utf8mb4';
		// 连接失败时 new PDO 会抛异常，查询失败与明确关闭需要分开反馈。
		try {
			$pdo = new PDO($dsn, $user, $passwd, array(PDO::ATTR_TIMEOUT => 5));
		}
		catch (PDOException $e) {
			exit('unknown');
		}
		exit(self::binlogStatus($pdo));
	}

	private static function binlogStatus($pdo)
	{
		try {
			$result = $pdo->query('SELECT @@GLOBAL.log_bin');
			$value = $result ? $result->fetchColumn() : false;
		}
		catch (PDOException $e) {
			return 'unknown';
		}

		// fetchColumn() 的 false 是未取到行，不能按整数 0 处理。
		if (!is_int($value) && !is_string($value)) {
			return 'unknown';
		}
		$value = strtoupper(trim((string) $value));
		if ($value === '1' || $value === 'ON') {
			return 'success';
		}
		return ($value === '0' || $value === 'OFF') ? 'disabled' : 'unknown';
	}
}

?>