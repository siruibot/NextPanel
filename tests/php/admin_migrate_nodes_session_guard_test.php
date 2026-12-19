<?php
/**
 * 第 108 轮：迁移参数数组输入、节点/登录口令标量守卫与线路同步提前释放会话锁回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t108_check($label, $actual, $expected = true)
{
	global $pass, $fail;

	if ($actual === $expected) {
		++$pass;
		echo "[PASS] $label\n";
	}
	else {
		++$fail;
		echo '[FAIL] ' . $label . ' expected=' . var_export($expected, true)
			. ' actual=' . var_export($actual, true) . "\n";
	}
}

$GLOBALS['t108_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t108_warnings'][] = $errstr;
	return true;
});

function t108_reset_warnings()
{
	$GLOBALS['t108_warnings'] = array();
}

function t108_no_warnings()
{
	return count($GLOBALS['t108_warnings']) === 0;
}

function t108_extract_block($src, $needle)
{
	$pos = strpos($src, $needle);

	if ($pos === false) {
		return '';
	}

	$open = strpos($src, '{', $pos);

	if ($open === false) {
		return '';
	}

	$depth = 0;
	$len = strlen($src);

	for ($i = $open; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		elseif ($src[$i] === '}') {
			--$depth;

			if ($depth === 0) {
				return substr($src, $pos, $i - $pos + 1);
			}
		}
	}

	return '';
}

class T108ExitException extends Exception
{
}

function t108_exit($msg = '')
{
	throw new T108ExitException(is_string($msg) ? $msg : strval($msg));
}

function t108_header($header = '')
{
	$GLOBALS['t108_headers'][] = $header;
}

function t108_run($fn)
{
	try {
		$ret = $fn();
		return array('ret' => $ret, 'exit' => null, 'error' => null);
	}
	catch (T108ExitException $e) {
		return array('ret' => null, 'exit' => $e->getMessage(), 'error' => null);
	}
	catch (Throwable $e) {
		return array('ret' => null, 'exit' => null, 'error' => get_class($e) . ':' . $e->getMessage());
	}
}

class T108Tpl
{
	public $vars = array();

	public function assign($key, $value)
	{
		$this->vars[$key] = $value;
	}

	public function display($tpl)
	{
		return 'TPL:' . $tpl;
	}
}

if (!function_exists('needRole')) {
	function needRole($role = '')
	{
	}
}

function ep_session_start()
{
	if (!isset($_SESSION) || !is_array($_SESSION)) {
		$_SESSION = array();
	}
}

function ep_session_release_lock()
{
	$GLOBALS['t108_lock_count'] = isset($GLOBALS['t108_lock_count']) ? $GLOBALS['t108_lock_count'] + 1 : 1;
	return true;
}

function ep_request_str($key, $default = '', $src = null, $trim = true)
{
	$val = isset($_REQUEST[$key]) ? $_REQUEST[$key] : $default;

	if (!is_scalar($val)) {
		return $default;
	}

	return $trim ? trim(strval($val)) : strval($val);
}

$GLOBALS['t108_apicall'] = null;
$GLOBALS['t108_daocall'] = null;

function apicall($mod, $func, $args = array())
{
	if (is_callable($GLOBALS['t108_apicall'])) {
		return call_user_func($GLOBALS['t108_apicall'], $mod, $func, $args);
	}

	return false;
}

function daocall($mod, $func, $args = array())
{
	if (is_callable($GLOBALS['t108_daocall'])) {
		return call_user_func($GLOBALS['t108_daocall'], $mod, $func, $args);
	}

	return false;
}

/* ── 1. admin/control/migrate.ctl.php::add ──────────────────────── */
$migrate_src = (string) @file_get_contents($web . '/admin/control/migrate.ctl.php');
$m_madd = t108_extract_block($migrate_src, 'public function add()');
$m_mhost = t108_extract_block($migrate_src, 'private function _safeMigrateHost(');
$m_mpfx = t108_extract_block($migrate_src, 'private function _safeMigratePrefix(');

if ($m_madd !== '' && $m_mhost !== '' && $m_mpfx !== '') {
	$m_madd = str_replace('exit(', 't108_exit(', $m_madd);
	$m_madd = str_replace('header(', 't108_header(', $m_madd);
	eval('class T108MigrateProbe {
		public $migrate_nolog = 0;
		public function require_post() {}
		' . $m_madd . '
		' . $m_mhost . '
		' . $m_mpfx . '
	}');
}

function t108_migrate_add($req)
{
	$_SESSION = array();
	$_REQUEST = $req;
	$GLOBALS['t108_headers'] = array();
	$p = new T108MigrateProbe();
	return t108_run(function () use ($p) { return $p->add(); });
}

t108_reset_warnings();
$r = t108_migrate_add(array(
	'migrate_host' => '1.2.3.4',
	'migrate_skey' => 'skey1',
	'migrate_port' => array('bad'),
	'migrate_temp_del' => array('bad'),
	'migrate_change_uid' => array('bad'),
	'migrate_prefix' => array('bad'),
	'migrate_nolog' => array('bad'),
));
t108_check('迁移添加对数组端口/选项/前缀安全降级且不再 preg_match(array)',
	$r['error'] === null && $r['exit'] === ''
	&& isset($_SESSION['migrate_port']) && $_SESSION['migrate_port'] === 3312
	&& $_SESSION['migrate_temp_del'] === 0 && $_SESSION['migrate_change_uid'] === 0
	&& $_SESSION['migrate_prefix'] === '' && $_SESSION['migrate_nolog'] === 0
	&& count($GLOBALS['t108_headers']) === 1 && t108_no_warnings());

$r = t108_migrate_add(array(
	'migrate_host' => '1.2.3.4',
	'migrate_skey' => 'skey1',
	'migrate_port' => '3322',
	'migrate_prefix' => 'bad-prefix',
));
t108_check('迁移添加仍拒绝非法前缀格式', $r['error'] === null
	&& strpos((string) $r['exit'], '账号前缀只能包含') !== false);

t108_reset_warnings();
$r = t108_migrate_add(array(
	'migrate_host' => '1.2.3.4',
	'migrate_skey' => 'skey1',
	'migrate_port' => '3322',
	'migrate_prefix' => 'abc_1',
	'type' => '1',
));
t108_check('迁移添加正常标量参数写入会话并跳转产品迁移页',
	$r['error'] === null && $r['exit'] === ''
	&& $_SESSION['migrate_port'] === 3322 && $_SESSION['migrate_prefix'] === 'abc_1'
	&& $GLOBALS['t108_headers'][0] === 'Location:?c=migrate&a=migrateProductFrom'
	&& t108_no_warnings());

t108_reset_warnings();
$_SESSION = array('migrate_skey' => array('bad'));
$_REQUEST = array('migrate_host' => '1.2.3.4');
$p = new T108MigrateProbe();
$r = t108_run(function () use ($p) { return $p->add(); });
t108_check('迁移添加对会话脏 migrate_skey 数组安全归一并拒绝',
	$r['error'] === null && strpos((string) $r['exit'], '目标服务器安全码未设置') !== false
	&& t108_no_warnings());

/* ── 2. admin/control/session.ctl.php::changePassword ───────────── */
$sess_src = (string) @file_get_contents($web . '/admin/control/session.ctl.php');
$m_chg = t108_extract_block($sess_src, 'public function changePassword()');

if ($m_chg !== '') {
	eval('class T108SessionProbe {
		public $_tpl;
		public $reset_ok = true;
		public function __construct() { $this->_tpl = new T108Tpl(); }
		public function require_post() {}
		public function resetAdminInfo($u, $p) { return $this->reset_ok; }
		' . $m_chg . '
	}');
}

$GLOBALS['t108_admin_calls'] = array();
$GLOBALS['t108_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'nodes' && $func === 'changeAdminInfo') {
		$GLOBALS['t108_admin_calls'][] = $args;
		return true;
	}
	return false;
};

t108_reset_warnings();
$GLOBALS['demo'] = false;
$GLOBALS['node_cfg'] = array('localhost' => array('passwd' => array('bad')));
$_REQUEST = array('oldpasswd' => 'x', 'admin' => 'admin', 'passwd' => '123456');
$sp = new T108SessionProbe();
$r = t108_run(function () use ($sp) { return $sp->changePassword(); });
t108_check('管理员改密对数组历史口令安全降级为原密码不对',
	$r['error'] === null && $r['ret'] === 'TPL:msg.html'
	&& $sp->_tpl->vars['msg'] === '原密码不对!'
	&& count($GLOBALS['t108_admin_calls']) === 0 && t108_no_warnings());

t108_reset_warnings();
$GLOBALS['node_cfg'] = array('localhost' => array('passwd' => 'oldpass'));
$_REQUEST = array('oldpasswd' => 'oldpass', 'admin' => 'admin', 'passwd' => '123456');
$r = t108_run(function () use ($sp) { return $sp->changePassword(); });
t108_check('管理员改密正常路径仍可提交修改',
	$r['error'] === null && $sp->_tpl->vars['msg'] === '修改管理信息成功'
	&& count($GLOBALS['t108_admin_calls']) === 1 && t108_no_warnings());

/* ── 3. admin/control/views.ctl.php::viewsSync ──────────────────── */
$views_src = (string) @file_get_contents($web . '/admin/control/views.ctl.php');
$m_vsync = t108_extract_block($views_src, 'public function viewsSync()');

if ($m_vsync !== '') {
	$m_vsync = str_replace('exit(', 't108_exit(', $m_vsync);
	eval('class T108ViewsProbe {
		public function require_post() {}
		' . $m_vsync . '
	}');
}

$GLOBALS['t108_lock_count'] = 0;
$GLOBALS['t108_sync_calls'] = array();
$GLOBALS['t108_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'bind' && $func === 'getBindDir') {
		return $GLOBALS['t108_bind_dir'];
	}
	if ($mod === 'dnssync' && $func === 'syncViewAndIp') {
		$GLOBALS['t108_sync_calls'][] = $args;
		return true;
	}
	return false;
};
$GLOBALS['t108_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'servers' && $func === 'serverGet') {
		return $GLOBALS['t108_servers'];
	}
	return false;
};

t108_reset_warnings();
$GLOBALS['t108_bind_dir'] = array('bad');
$GLOBALS['t108_servers'] = array(array('server' => 'ns1'));
$_REQUEST = array('step' => '1');
$vp = new T108ViewsProbe();
$r = t108_run(function () use ($vp) { return $vp->viewsSync(); });
t108_check('线路同步对数组 bind_dir 安全降级并提示先安装 bind',
	$r['error'] === null && $r['exit'] === '请先安装bind' && t108_no_warnings());

$tmp = sys_get_temp_dir() . '/t108_bind_' . getmypid() . '_' . mt_rand(1000, 9999);
@mkdir($tmp . '/sbin', 0777, true);
file_put_contents($tmp . '/sbin/named', 'bin');

t108_reset_warnings();
$GLOBALS['t108_bind_dir'] = $tmp . '/';
$GLOBALS['t108_servers'] = array(array('server' => 'ns1'));
$GLOBALS['t108_lock_count'] = 0;
$_REQUEST = array('step' => '1');
$r = t108_run(function () use ($vp) { return $vp->viewsSync(); });
t108_check('线路同步提前释放会话锁并正常执行 step=1',
	$r['error'] === null && $r['exit'] === '成功'
	&& $GLOBALS['t108_lock_count'] >= 1
	&& count($GLOBALS['t108_sync_calls']) === 1 && t108_no_warnings());

$_REQUEST = array('step' => array('1'));
$r = t108_run(function () use ($vp) { return $vp->viewsSync(); });
t108_check('线路同步对数组 step 安全降级为参数错误',
	$r['error'] === null && $r['exit'] === '参数错误' && t108_no_warnings());

@unlink($tmp . '/sbin/named');
@rmdir($tmp . '/sbin');
@rmdir($tmp);

/* ── 4. 源级检查 ───────────────────────────────────────────────── */
$nodes_src = (string) @file_get_contents($web . '/admin/control/nodes.ctl.php');
t108_check('迁移参数与节点/登录口令标量守卫源码接线完整',
	strpos($migrate_src, "intval(ep_request_str('migrate_port'))") !== false
	&& strpos($migrate_src, "\$raw_prefix = ep_request_str('migrate_prefix', '', null, false);") !== false
	&& strpos($migrate_src, "is_scalar(\$_SESSION['migrate_skey'])") !== false
	&& strpos($nodes_src, "\$saved_db_passwd = isset(\$GLOBALS['node_cfg'][\$name]['db_passwd']) && is_scalar") !== false
	&& strpos($nodes_src, "\$old_db_passwd = isset(\$GLOBALS['node_cfg'][\$name]['db_passwd']) && is_scalar") !== false
	&& strpos($sess_src, "is_scalar(\$GLOBALS['node_cfg']['localhost']['passwd'])") !== false
	&& strpos($sess_src, "is_scalar(\$GLOBALS['node_cfg']['localhost']['user'])") !== false);

$rel = $m_vsync !== '' ? strpos($m_vsync, 'ep_session_release_lock()') : false;
$slow = $m_vsync !== '' ? strpos($m_vsync, "apicall('bind', 'getBindDir'") : false;
t108_check('viewsSync 在 getBindDir 前释放会话锁',
	$rel !== false && $slow !== false && $rel < $slow);

restore_error_handler();
printf("\nPHP admin_migrate_nodes_session_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
