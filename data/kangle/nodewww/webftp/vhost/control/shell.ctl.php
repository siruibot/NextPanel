<?php
needRole('vhost');
class ShellControl extends Control
{
	/**
	 * index
	 * @see nodewww/webftp/framework/Control::index()
	 */
	public function index()
	{
		return $this->_tpl->fetch('shell/index.html');
	}

	/**
	 * wget 
	 */
	public function wget()
	{
		$this->require_post();
		// 公网解析与节点下载会话可能等待网络，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$arr['url'] = filterParam(ep_request_str('url', '', null, false), 'url');

		/* 公网校验与节点连接共用同一次 DNS 结果；--resolve 钉住已校验 IP，
		 * 防止 TTL=0 域名在校验后重绑定到回环/云元数据地址。 */
		$target = ep_http_target($arr['url'], true);

		if ($target === false || strpos($arr['url'], "'") !== false) {
			exit('请输入合法的 http/https 下载地址');
		}

		$arr['resolve'] = $target['resolve'];

		/* filename 会拼成站点内的落盘路径：必须限制为单段文件名，
		 * 否则 ../ 可让站点用户把下载内容写到站点目录之外。 */
		// 与 dir 同口径剔除 shell 元字符；节点再用单引号包住完整落盘路径。
		$filename = filterParam(ep_request_str('filename'), 'dir');

		if ($filename === '') {
			exit('请输入存放文件名');
		}

		if (basename($filename) !== $filename || strpos($filename, '..') !== false || preg_match('#[\\\\/]#', $filename)) {
			exit('文件名不合法');
		}

		$dir = filterParam(isset($_REQUEST['dir']) ? $_REQUEST['dir'] : '', 'dir');

		if ($dir === '') {
			exit('目录不合法');
		}

		$arr['file'] = $dir . '/' . $filename;

		if (ep_request_str('-c') !== '') {
			// curl 的断点续传参数；不再沿用 wget 的 -c。
			$arr['ext_arg'] = '-C -';
		}

		return $this->whmshell('wget', $arr);
	}

	/**
	 * 数据库导出
	 * Enter description here ...
	 */
	public function mysqldumpout()
	{
		$this->require_post();
		// 数据库导出/导入与站点备份/恢复为重型操作，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$passwd = $this->shellSafePassword(ep_request_str('passwd', '', null, false));

		if ($passwd == '') {
			return false;
		}

		$attr['defaults'] = $this->mysqlDefaults($passwd, 'local');

		if ($attr['defaults'] === '') {
			return false;
		}

		$attr['file'] = '/backup/' . getRole('vhost') . '_' . date('YmdHis', time()) . '.sql.7z';
		$attr['host'] = 'localhost';
		return $this->whmshell('mysql_dump_out', $attr);
	}

	/**
	 * 数据库远程导入
	 */
	public function remotemysqldumpin()
	{
		$this->require_post();
		// 数据库导出/导入与站点备份/恢复为重型操作，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$arr['rehost'] = filterParam(ep_request_str('rehost'));
		$arr['reuser'] = filterParam(ep_request_str('reuser'));
		$repasswd = $this->shellSafePassword(ep_request_str('repasswd', '', null, false));
		$arr['redate'] = filterParam(ep_request_str('redate'));
		$passwd = $this->shellSafePassword(ep_request_str('passwd', '', null, false));

		/* 这些字段会被 WHM 的 ${url:...} 直接替换进 shell 命令。filterParam
		 * 默认只去控制字符，`;`、`$()`、反引号等仍可注入；主机/账号/库名
		 * 改用白名单，口令由 shellSafePassword 拒绝 shell 元字符。 */
		if (!preg_match('/^[A-Za-z0-9._:\-\[\]]+$/', $arr['rehost'])
			|| !preg_match('/^[A-Za-z0-9_.\-]+$/', $arr['reuser'])
			|| !preg_match('/^[A-Za-z0-9_$.\-]+$/', $arr['redate'])) {
			return false;
		}
		if ($arr['rehost'] == '' || $arr['reuser'] == '' || $repasswd == '' || $arr['redate'] == '' || $passwd == '') {
			return false;
		}

		$arr['redefaults'] = $this->mysqlDefaults($repasswd, 'remote');
		$arr['defaults'] = $this->mysqlDefaults($passwd, 'local');

		if ($arr['redefaults'] === '' || $arr['defaults'] === '') {
			return false;
		}

		$arr['host'] = 'localhost';
		return $this->whmshell('remote_mysql_dumpin_sql', $arr);
	}

	/**
	 * 数据库导入
	 * Enter description here ...
	 */
	public function mysqldumpin()
	{
		$this->require_post();
		// 数据库导出/导入与站点备份/恢复为重型操作，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$passwd = $this->shellSafePassword(isset($_REQUEST['passwd']) ? $_REQUEST['passwd'] : '');
		// file 用于定位服务器上的备份包，按路径类型收敛（拒绝 '..'），
		// 避免站点用户借用 .. 读取/导入站点目录之外的压缩包。
		$attr['file'] = filterParam(isset($_REQUEST['file']) ? $_REQUEST['file'] : '', 'path');
		if ($passwd == '' || $attr['file'] == '') {
			return false;
		}

		$attr['defaults'] = $this->mysqlDefaults($passwd, 'local');

		if ($attr['defaults'] === '') {
			return false;
		}

		$attr['host'] = 'localhost';
		if (substr($attr['file'], 0 - 3) == '.7z' || substr($attr['file'], 0 - 4) == '.zip') {
			return $this->whmshell('mysql_dump_in_compress', $attr);
		}

		return $this->whmshell('mysql_dump_in', $attr);
	}

	/**
	 * 网站备份
	 * file 
	 * backup_logs
	 */
	public function bakupweb()
	{
		$this->require_post();
		// 数据库导出/导入与站点备份/恢复为重型操作，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$backup_logs = ep_request_str('backup_logs');

		if ($backup_logs) {
			$attr['ext_arg'] = '-xr0!logs';
		}

		$password = ep_request_str('password', '', null, false);

		if ($password !== '') {
			$password = $this->shellSafePassword($password);

			if ($password === '') {
				return false;
			}

			$attr['password'] = '-p' . $password;
		}

		$attr['file'] = '/backup/' . getRole('vhost') . '_' . date('Ymd_His', time()) . '.web.7z';
		return $this->whmshell('backup_web', $attr);
	}

	/**
	 * 恢复网站
	 * input file
	 */
	public function restoreweb()
	{
		$this->require_post();
		// 数据库导出/导入与站点备份/恢复为重型操作，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$attr['file'] = filterParam(ep_request_str('file'), 'dir');

		if ($attr['file'] == '') {
			return false;
		}

		$password = ep_request_str('password', '', null, false);

		if ($password !== '') {
			$password = $this->shellSafePassword($password);

			if ($password === '') {
				return false;
			}

			$attr['password'] = '-p' . $password;
		}

		if (ep_request_str('coverfile') === '1') {
			$attr['ext_arg'] = '-aoa';
		}
		else {
			$attr['ext_arg'] = '-aos';
		}

		return $this->whmshell('restore_web', $attr);
	}

	/**
	 * 备份所有，数据库和网站
	 */
	public function baupall()
	{
	}

	/**
	 * 恢复所有
	 * Enter description here ...
	 */
	public function restoreall()
	{
	}

	/**
	 * 
	 * Enter description here ...
	 */
	public function query()
	{
		// 长任务执行期间每 2s 轮询一次；只读会话，先释放文件会话锁再查询 WHM。
		ep_session_release_lock();
		$vh = getRole('vhost');
		$session = filterParam(ep_request_str('session', '', null, false));
		$result = apicall('shell', 'query', array($session, $vh));

		// 连接失败返回 false，XML 解析失败返回 null；只判 false 会让 null
		// 落到 else 分支，$result->getCode() 在 PHP 8 致命。
		if (!is_object($result)) {
			$ret['code'] = '500';
			$ret['out'] = null;
		}
		else {
			$code = $result->getCode();
			$out = $result->get('out');
			$ret['code'] = is_scalar($code) ? strval($code) : '500';
			/* 节点返回的 out 若为数组/对象，(string) 会触发 Array to string conversion 告警。 */
			$ret['out'] = is_scalar($out) ? strval($out) : '';
		}

		echo json_encode($ret);
		exit();
	}

	/**
	 * 口令类字段会进入节点 WHM 的 shell 命令模板（${url:passwd} 是字符串
	 * 直接替换，不经 escapeshellarg）。这里在保留正常符号的前提下拒绝
	 * 空白与 shell 元字符，避免站点用户借口令注入额外命令。
	 *
	 * @param mixed $value
	 * @return string
	 */
	private function shellSafePassword($value)
	{
		$value = filterParam($value, 'param');

		if ($value === '') {
			return '';
		}

		if (preg_match('/[\s;|&$`\\\\"\'<>*?(){}\[\]!]/', $value)) {
			return '';
		}

		return $value;
	}

	/**
	 * 把数据库口令写到 root 持有的专用目录，再以 0600/chown 授权给当前站点。
	 * WHM 命令只收到文件路径，口令不再进入 sh/mysql/mysqldump 的 argv。
	 */
	private function mysqlDefaults($password, $kind)
	{
		$vh = getRole('vhost');
		$user = ep_vhost_user($vh);
		$uid = (isset($user['uid']) && is_scalar($user['uid'])) ? intval($user['uid']) : 0;
		$safe_dir = (isset($GLOBALS['safe_dir']) && is_scalar($GLOBALS['safe_dir']))
			? rtrim(strval($GLOBALS['safe_dir']), '/') : '';

		if ($uid <= 0 || $safe_dir === '' || !in_array($kind, array('local', 'remote'), true)) {
			return '';
		}

		$name = hash('sha256', $vh) . '-' . $kind . '.cnf';
		$file = ep_mysql_write_client_cnf($safe_dir . '/dbcnf', $name, $password, $uid);
		return $file === false ? '' : $file;
	}

	/**
	 * @param  $call
	 * @param  $attr
	 */
	private function whmshell($call, $attr)
	{
		$result = apicall('shell', 'whmshell', array($call, getRole('vhost'), $attr));

		if (!is_object($result)) {
			trigger_error('调用shell失败');
			return false;
		}

		$this->assign('code', $result->getCode());
		$this->assign('session', $result->get('session'));
		$this->display('shell.html');
		exit();
	}
}

?>