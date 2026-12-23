<?php
needRole('admin');
class NodesControl extends Control
{
	public function __construct()
	{
		parent::__construct();
	}

	public function __destruct()
	{
		parent::__destruct();
	}

	public function testDnsdun()
	{
		$this->require_post();
		// 远端 DNS 平台连通测试含网络等待，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$json['code'] = 400;
		$domain = ep_request_str('domain');
		$domainkey = ep_request_str('domainkey', '', null, false);

		if (apicall('record', 'test', array($domain, $domainkey))) {
			$json['code'] = 200;
		}
		else {
			// API 失败不一定写入 last_error，直接读取在 PHP 8 会告警。
			$json['msg'] = isset($GLOBALS['last_error']) ? strval($GLOBALS['last_error']) : '';
		}

		exit(json_encode($json));
	}

	public function checkEnt()
	{
		// 授权校验可能访问远端授权服务，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$json['code'] = 10;

		if (!isEnt()) {
			$json['message'] = '没有授权信息';
			exit(json_encode($json));
		}

		$ret = apicall('access', 'checkEntAccess', array());

		if (!$ret) {
			$json['message'] = isset($GLOBALS['last_error']) ? strval($GLOBALS['last_error']) : '';
			exit(json_encode($json));
		}

		$json['code'] = 1;
		$json['expire'] = EP_ENT_EXPIRE;
		$file = $GLOBALS['safe_dir'] . '/index.html';

		if (!file_exists($file)) {
			$json['warning'] = $file . '不存在';
		}

		exit(json_encode($json));
	}

	/**
	 * 虚拟主机设置
	 */
	public function virtualhost()
	{
		$this->_tpl->display('virtualhost/virtualhost.html');
	}

	/**
	 * 验证状态,ajax
	 * @return string
	 */
	public function ajaxCheckNode()
	{
		// 节点检测需等待远端 WHM 返回，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// 统一走 ep_request_str：未定义或数组参数都安全降级为空串，避免 PHP 8 TypeError。
		$node = ep_request_str('node');

		// 缺少 node 参数时返回 JSON 错误，避免裸 500
		if ($node === '') {
			header('Content-Type: application/json; charset=utf-8');
			exit(json_encode(array('code' => 400, 'msg' => '缺少 node 参数')));
		}

		// 防御性捕获检测过程中可能出现的异常（如节点配置缺失导致 WhmCall 未加载），
		// 统一以 JSON 错误返回，避免裸 500
		try {
			$result = apicall('nodes', 'checkNode', array($node));
		} catch (\Throwable $e) {
			header('Content-Type: application/json; charset=utf-8');
			exit(json_encode(array('code' => 500, 'msg' => '节点检测失败: ' . $e->getMessage())));
		}

		if (!is_array($result)) {
			header('Content-Type: application/json; charset=utf-8');
			exit(json_encode(array('code' => 500, 'msg' => '节点检测返回异常')));
		}

		header('Content-Type: application/json; charset=utf-8');
		/* 与面板其余异步接口（证书部署、远程备份、通知等）一致返回 JSON：
		 * 前端改用 fetch 读取，不再解析 XML 响应。XML 版本要求把节点名
		 * 转义后拼进属性，名字里出现单引号或控制字符就会让整段响应不可解析；
		 * JSON 由 json_encode 负责转义。whm/db/sqlsrv 缺键时按 0 处理，
		 * 避免 PHP 8 未定义键告警。 */
		return json_encode(array(
			'code' => 0,
			'node' => $node,
			'whm' => isset($result['whm']) ? intval($result['whm']) : 0,
			'db' => isset($result['db']) ? intval($result['db']) : 0,
			'sqlsrv' => isset($result['sqlsrv']) ? intval($result['sqlsrv']) : 0,
		));
	}

	/**
	 * 服务器设置界面
	 */
	public function editForm()
	{
		$name = ep_request_str('name');
		$node = (isset($GLOBALS['node_cfg'][$name]) && is_array($GLOBALS['node_cfg'][$name])) ? $GLOBALS['node_cfg'][$name] : array();

		// 未提供有效节点名称时，给出友好提示并渲染默认表单，避免裸 500
		if ($name === '') {
			$this->assign('msg', '请选择要编辑的节点');
		}
		elseif (!is_array($node) || empty($node)) {
			$this->assign('msg', '没有这个节点,请重开浏览器再试');
		}

		switch (ep_request_str('e')) {
		case 'dev':
			$this->assign('msg', '磁盘不能为空或包含非法字符');
			break;

		case 'mysql':
			$this->assign('msg', 'mysql连接错误,请确认账号密码是否正确<br>如果不需要mysql,可不填写账号密码');
			break;

		case 'flushconfig':
			$this->assign('msg', '更新配置文件失败' . (isset($GLOBALS['last_error']) ? strval($GLOBALS['last_error']) : ''));
			break;

		default:
			break;
		}

		if (ep_request_str('success') === '1') {
			$this->assign('msg', '更新成功,需要重新初始化服务器,<a href=?c=nodes&a=initForm&name=localhost><b class=red>点击进入</b></a>');
		}

		// 仅当存在有效节点时才调用 whm 检测磁盘，避免未传/错误 name 时
		// makeWhm 返回非对象，进而 new WhmCall 触发 "Class not found" 导致 500
		if ($name !== '' && isset($GLOBALS['node_cfg'][$name]) && is_array($GLOBALS['node_cfg'][$name])) {
			$whm = apicall('nodes', 'makeWhm', array($name));

			if ($whm) {
				// 磁盘探测需等待远端 WHM 返回（超时 10s），只读会话：先释放文件会话锁。
				ep_session_release_lock();
				$whmCall = new WhmCall('vhost.whm', 'list_dev');
				$result = $whm->call($whmCall, 10);

				if ($result) {
					$this->assign('devs', $result->getAll('dev'));
				}
			}
		}

		$viewdir = dirname(__FILE__) . '/../../vhost/view/';
		$view_dir = array();
		$op = @opendir($viewdir);

		/* opendir 失败返回 false，readdir(false)/count(未定义变量) 在 PHP 8
		 * 都会抛 TypeError；目录不可读时回退到 default 模板。 */
		if ($op !== false) {
			while (($dir = readdir($op)) !== false) {
				if ($dir == '.' || $dir == '..') {
					continue;
				}

				if (is_dir($viewdir . $dir)) {
					$view_dir[] = $dir;
				}
			}

			closedir($op);
		}

		if (count($view_dir) === 0) {
			$view_dir[] = 'default';
		}

		$phpversions = modcall('php', 'php_get_version');

		$setting = daocall('setting', 'getAll');

		if (!is_array($setting)) {
			$setting = array();
		}

		$setting += array(
			'logs_day' => 0, 'webalizer' => 0, 'no_del_data' => 0, 'skey' => '',
			'footer' => '', 'vhost_domain' => '', 'cname_host' => '', 'domain_bind' => 0,
			'view_dir' => '', 'default_version' => '', 'ftp_port' => '', 'ftp_pasv_port' => ''
		);

		if(!isset($setting['phpcli_version'])){
			$setting['phpcli_version'] = modcall('php', 'php_get_cli_version');
		}

		/* addnode.html 直接输出 $node.* 与 $setting.title（htmlspecialchars 收到 null
		 * 在 PHP 8.1+ 会弃用）。默认空串，渲染结果与原 null 等价。 */
		$node += array(
			'name' => $name, 'db_host' => '', 'db_port' => '', 'db_user' => '',
			'db_passwd' => '', 'port' => '', 'dev' => ''
		);

		if (!isset($setting['title'])) {
			$setting['title'] = '';
		}

		if (!isset($setting['file_encoding'])) {
			$setting['file_encoding'] = '';
		}

		// CLI 只取主容器内置的 php7.4；额外容器版本无容器内 CLI
		$phpcli_versions = array();
		$phpversions = is_array($phpversions) ? $phpversions : array();
		if (isset($phpversions['php74'])) {
			$phpcli_versions['php74'] = $phpversions['php74'];
		}

		$this->_tpl->assign('view_dir_count', count($view_dir));
		$this->_tpl->assign('view_dir', $view_dir);
		$this->_tpl->assign('phpversions', $phpversions);
		$this->_tpl->assign('phpcli_versions', $phpcli_versions);
		$os = substr(php_uname('s'), 0, 3);
		$this->_tpl->assign('os', $os);
		$this->_tpl->assign('action', 'edit');
		$this->_tpl->assign('node', $node);
		$this->assign('setting', $setting);
		return $this->display('nodes/addnode.html');
	}

	/**
	 * 服务器初始化界面
	 */
	public function initForm()
	{
		$this->_tpl->assign('name', ep_strip_html_chars(ep_request_str('name')));
		// node.cfg.php 尚未生成时 $GLOBALS['node_cfg'] 未定义，直接取下标会告警。
		// init.html 通过 $smarty.session.setup_wizard 判断安装向导态；会话无该键时
		// 模板直接下标访问会告警。补 0 与原「未设置」分支一致。
		if (!isset($_SESSION['setup_wizard'])) {
			$_SESSION['setup_wizard'] = 0;
		}
		$dev = node_cfg_get('dev', 'localhost', '');
		$this->_tpl->assign('dev', $dev);
		$this->_tpl->display('nodes/init.html');
	}

	/**
	 * 服务器设置
	 */
	public function edit()
	{
		$this->require_post();
		// 保存节点设置需修复 MySQL 权限并写配置（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// name 会拼进多个 Location 头：ep_request_str 已处理数组/缺失，
		// 这里再剔除控制字符，防止 CR/LF 注入响应头；空值直接回表单。
		$name = preg_replace('/[\x00-\x1F\x7F]/', '', ep_request_str('name'));

		if ($name === '') {
			header('Location:?c=nodes&a=editForm&e=name');
			exit();
		}

		/* 节点名会作为 node_cfg PHP 数组键写入配置并拼进跳转 URL：只允许与节点
		 * 配置文件同口径的安全字符，避免引号/空格/&/< 等污染配置或截断 Location。 */
		if (!preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $name)) {
			header('Location:?c=nodes&a=editForm&e=name');
			exit();
		}

		/* dev 会进入 kangle XML 属性、linxftp.conf 与 db_config.php 生成的
		 * SQL：只允许路径安全字符并拒绝 `..`，防止引号/换行/尖括号注入配置。 */
		$dev = ep_node_dev_normalize(ep_request_str('dev'));

		if ($dev === '') {
			header('Location:?c=nodes&a=editForm&e=dev&name=' . $name);
			exit();
		}

		/* view_dir 会拼进 templates_c/<view_dir>/ 路径并被清理缓存递归删除：
		 * 与 tpl.php 同口径只接受单段安全目录名，非法回落 default。 */
		$view_dir = ep_request_str('view_dir');

		if ($view_dir === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $view_dir)) {
			$view_dir = 'default';
		}

		// 逐项检查写入结果：原实现忽略所有 daocall 返回值，数据库异常时仍跳转
		// 「更新成功」，实际设置仍是旧值。
		$settings = array(
			'logs_day' => intval(ep_request_str('logs_day')),
			'view_dir' => $view_dir,
			'domain_note' => ep_request_str('domain_note', '', null, false),
			'footer' => ep_request_str('footer', '', null, false),
			/* 这两个值会拼进 /etc/init.d/pureftpd 启动脚本：统一归一化为数字端口
			 * 与 "min:max" 范围，阻断换行/分号/命令替换注入 root 脚本。 */
			'ftp_port' => strval(ep_ftp_normalize_port(ep_request_str('ftp_port'), 21)),
			'ftp_pasv_port' => ep_ftp_normalize_pasv_range(ep_request_str('ftp_pasv_port')),
			'no_del_data' => intval(ep_request_str('no_del_data')),
			'webalizer' => ep_request_str('webalizer', '', null, false),
			'vhost_domain' => ep_request_str('vhost_domain'),
			'dnsdundomain' => ep_request_str('dnsdundomain', '', null, false),
			'dnsdundomainkey' => ep_request_str('dnsdundomainkey', '', null, false),
			'cname_host' => ep_request_str('cname_host', '', null, false),
			'domain_bind' => ep_request_str('domain_bind', '', null, false),
			'default_version' => ep_request_str('default_version', '', null, false),
			'phpcli_version' => ep_request_str('phpcli_version', '', null, false),
			'file_encoding' => ep_request_str('file_encoding', '', null, false),
		);

		$skey = ep_request_str('skey', '', null, false);
		if ($skey !== '') {
			$settings['skey'] = $skey;
		}

		// 节点设置一批 16 项左右，单事务原子写入：任一项失败整批回滚，
		// 避免「更新失败」提示下部分设置已生效，并减少多次 SQLite 提交开销。
		$failed = daocall('setting', 'addMany', array($settings));

		if ($failed !== true) {
			$setting_name = is_string($failed) && $failed !== '__commit__' ? $failed : '事务提交失败';
			$GLOBALS['last_error'] = '：' . $setting_name . ' 保存失败';
			header('Location:?c=nodes&a=editForm&e=flushconfig&name=' . $name);
			exit();
		}

		// 原实现忽略切换结果：/usr/bin 只读时软链未建立，界面仍提示更新成功。
		if (!modcall('php', 'php_set_cli_version', array($settings['phpcli_version']))) {
			$GLOBALS['last_error'] = '：PHP CLI 版本切换失败（/usr/bin 不可写或 php74 缺失）';
			header('Location:?c=nodes&a=editForm&e=flushconfig&name=' . $name);
			exit();
		}

		if (daocall('setting', 'get', array('kangle_type')) == 'enterprise') {
			if (!daocall('setting', 'add', array('title', ep_request_str('title', '', null, false)))) {
				$GLOBALS['last_error'] = '：title 保存失败';
				header('Location:?c=nodes&a=editForm&e=flushconfig&name=' . $name);
				exit();
			}
		}

		$db_host = ep_request_str('db_host');
		$db_user = ep_request_str('db_user');
		$db_passwd = ep_request_str('db_passwd', '', null, false);

		// 表单留空表示不修改：编辑节点时沿用原库口令，避免偶发保存把口令置空导致 fixPriv 失败。
		if ($db_passwd === '') {
			$saved_db_passwd = isset($GLOBALS['node_cfg'][$name]['db_passwd']) && is_scalar($GLOBALS['node_cfg'][$name]['db_passwd'])
				? strval($GLOBALS['node_cfg'][$name]['db_passwd']) : '';

			if ($saved_db_passwd !== '') {
				$db_passwd = $saved_db_passwd;
			}
		}

		$GLOBALS['node_cfg'][$name]['db_user'] = $db_user;
		$GLOBALS['node_cfg'][$name]['dev'] = $dev;
		/* 端口会拼进 WHM/DB 连接 URL 并写入 node_cfg：强制 1-65535 数字，非法回退默认。 */
		$ep_port = intval(ep_request_str('ep_port'));
		$GLOBALS['node_cfg'][$name]['ep_port'] = ($ep_port > 0 && $ep_port <= 65535) ? strval($ep_port) : '3312';
		$port = intval(ep_request_str('port'));
		$GLOBALS['node_cfg'][$name]['port'] = ($port > 0 && $port <= 65535) ? strval($port) : '3311';
		$db_port = intval(ep_request_str('db_port'));
		$GLOBALS['node_cfg'][$name]['db_port'] = ($db_port > 0 && $db_port <= 65535) ? strval($db_port) : '3306';
		$GLOBALS['node_cfg'][$name]['db_host'] = $db_host ?: 'localhost';
		$old_db_passwd = isset($GLOBALS['node_cfg'][$name]['db_passwd']) && is_scalar($GLOBALS['node_cfg'][$name]['db_passwd'])
			? strval($GLOBALS['node_cfg'][$name]['db_passwd']) : '';
		$db_result = apicall('utils', 'fixPriv', array($db_host, $db_user, $old_db_passwd, $db_passwd));

		if ($db_result) {
			$GLOBALS['node_cfg'][$name]['db_passwd'] = $db_passwd;
		}
		else {
			// 填了数据库账号却连不上：口令并未变更，继续写配置并跳转「更新成功」
			// 会让用户以为新密码已生效。
			header('Location:?c=nodes&a=editForm&e=mysql&name=' . $name);
			exit();
		}

		if ($db_user !== '' && $db_passwd !== '' && ep_request_str('del_test_database') !== '') {
			apicall('nodes', 'delMysqlTestDatabase', array('localhost'));
		}

		$GLOBALS['node_cfg'][$name]['sqlsrv_user'] = ep_request_str('sqlsrv_user');
		$GLOBALS['node_cfg'][$name]['sqlsrv_passwd'] = ep_request_str('sqlsrv_passwd', '', null, false);
		$sqlsrv_port = intval(ep_request_str('sqlsrv_port'));
		$GLOBALS['node_cfg'][$name]['sqlsrv_port'] = ($sqlsrv_port > 0 && $sqlsrv_port <= 65535) ? strval($sqlsrv_port) : '1433';
		$result = apicall('utils', 'writeConfig', array($GLOBALS['node_cfg'], 'name', 'node', $GLOBALS['safe_dir']));

		if (!$result) {
			header('Location:?c=nodes&a=editForm&e=flushconfig&name=' . $name);
			exit();
		}

		if ($GLOBALS['node_cfg'][$name]['db_user'] != '') {
			$db = apicall('nodes', 'makeDbProduct', array('localhost'));

			if (!$db) {
				header('Location:?c=nodes&a=editForm&e=mysql&name=' . $name);
				exit();
			}
		}

		$tpl = tpl::template_config(dirname(dirname(__FILE__)) . '/template_config/');
		$node = $GLOBALS['node_cfg'][$name];
		/* 该模板直接生成 PHP 源码：host 非白名单字符 / 非数字端口会破坏语法，
		 * 甚至被拼成额外 PHP 语句。写入前统一收敛。 */
		if (isset($node['db_host'])) {
			$node['db_host'] = preg_replace('/[^A-Za-z0-9_.:\-]/', '', strval($node['db_host']));
		}
		if (isset($node['db_port'])) {
			$node['db_port'] = intval($node['db_port']);
		}
		$tpl->assign('node', $node);
		$tpl->assign('db_skey', getRandPasswd(29));
		$tpl->assign('auth_type', extension_loaded('mcrypt') ? 'cookie' : 'http');
		$phpmyadmin_config = $tpl->fetch('phpmyadmin_config.html');
		/* 安全补丁同步后的 phpMyAdmin 位于独立运行目录 runtime/（优先）；
		 * 配置必须写入当前生效目录，否则新版仍读取旧配置。 */
		$phpmyadmin_base = dirname($GLOBALS['safe_dir']) . '/nodewww/dbadmin';
		$phpmyadmin_dir = is_file($phpmyadmin_base . '/runtime/index.php') ? $phpmyadmin_base . '/runtime' : $phpmyadmin_base . '/mysql';
		if ($phpmyadmin_dir === $phpmyadmin_base . '/runtime' && !is_file($phpmyadmin_base . '/runtime/libraries/classes/Version.php')) {
			$phpmyadmin_dir = $phpmyadmin_base . '/mysql';
		}
		$phpmyadmin_cfg = $phpmyadmin_dir . '/config.inc.php';
		// 该文件含 MySQL 账号与 blowfish secret：直接 'wb' 会先截断旧配置，
		// 短写后再 unlink 会把原本可用的 phpMyAdmin 配置一并删掉。先写同目录
		// 临时文件、校验完整后原子 rename，失败时旧配置保持可用。
		$phpmyadmin_tmp = $phpmyadmin_cfg . '.tmp.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
		if (is_link($phpmyadmin_tmp)) {
			$GLOBALS['last_error'] = '临时配置文件为符号链接，已拒绝写入';
			header('Location:?c=nodes&a=editForm&e=flushconfig&name=' . $name);
			exit();
		}
		$write_ok = false;
		/* 含 MySQL 账号与 blowfish secret：创建瞬间就收紧为属主可读（umask 0077），
		 * 并以独占创建（xb）封住 is_link 检查与写入之间的软链替换窗口。 */
		$old_umask = @umask(0077);
		$fp = @fopen($phpmyadmin_tmp, 'xb');
		@umask($old_umask);

		if ($fp) {
			$len = strlen($phpmyadmin_config);
			$written = 0;

			while ($written < $len) {
				$n = @fwrite($fp, substr($phpmyadmin_config, $written));

				if ($n === false || $n === 0) {
					break;
				}

				$written += $n;
			}

			$flushed = @fflush($fp);
			$closed = @fclose($fp);
			$write_ok = ($written === $len && $flushed && $closed);

			if ($write_ok) {
				/* 含 MySQL 账号与 blowfish secret，仅属主可读。 */
				@chmod($phpmyadmin_tmp, 0600);
				$write_ok = @rename($phpmyadmin_tmp, $phpmyadmin_cfg);
			}

			if (!$write_ok) {
				@unlink($phpmyadmin_tmp);
			}
		}

		if (!$write_ok) {
			$GLOBALS['last_error'] = '无法写入 phpMyAdmin 配置（目录权限或磁盘空间不足）';
			header('Location:?c=nodes&a=editForm&e=flushconfig&name=' . $name);
			exit();
		}

		if (isset($_SESSION['setup_wizard']) && $_SESSION['setup_wizard'] == 1) {
			return $this->initForm();
		}

		header('Location:?c=nodes&a=editForm&success=1&name=' . $name);
		exit();
	}

	/**
	 * 初始化服务器
	 * @return Ambigous <string, void, unknown>
	 */
	public function init()
	{
		$this->require_post();
		$name = ep_request_str('name');
		$config_flag = ep_request_str('config_flag');
		$init_flag = ep_request_str('init_flag');
		$reboot_flag = ep_request_str('reboot_flag');

		if (apicall('nodes', 'init', array($name, $config_flag, $init_flag, $reboot_flag))) {
			// 仅在需要重启时追加脚本：未初始化时下面拼接 $msg 会在 PHP 8 告警。
			$msg = '';

			if ($reboot_flag === '1') {
				$msg = '<script>(function(){var f=new FormData();f.append("name","' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '");f.append("_csrf","' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '");fetch("?c=nodes&a=reboot",{method:"POST",body:f,credentials:"same-origin"}).catch(function(){});})();</script>';
			}

			if (isset($_SESSION['setup_wizard']) && $_SESSION['setup_wizard'] == 1) {
				$_SESSION['setup_wizard'] = 0;
				$this->assign('msg', '设置成功，<a href="?c=product&a=sellForm&product=vhost">点这里现在可以增加网站了</a>.' . $msg);
			}
			else {
				$this->_tpl->assign('msg', '初始化成功,现在可以在新增网站里开通网站了' . $msg);
			}
		}
		else {
			$this->_tpl->assign('msg', '初始化失败');
		}

		return $this->fetch('msg.html');
	}

	/**
	 * 重启kangle
	 */
	public function reboot()
	{
		$this->require_post();
		// 节点重启需等待远端返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		apicall('nodes', 'reboot', array(ep_request_str('name')));
		header('Cache-Control: no-cache');
		exit();
	}
}

?>