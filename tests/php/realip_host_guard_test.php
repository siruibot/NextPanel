<?php
/**
 * 第 116 轮：RealipControl 数组消息/无权限文本/只读锁释放、HostControl SSH 开关标量解析、
 * root 改密数组参数与宿主机信息页脏返回回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t116_check($label, $actual, $expected = true)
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

$GLOBALS['t116_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t116_warnings'][] = $errstr;
	return true;
});

function t116_reset_warnings()
{
	$GLOBALS['t116_warnings'] = array();
}

function t116_no_warnings()
{
	return count($GLOBALS['t116_warnings']) === 0;
}

function t116_extract_method($src, $sig)
{
	$start = strpos($src, $sig);

	if ($start === false) {
		return '';
	}

	$begin = strpos($src, '{', $start);
	$depth = 0;
	$len = strlen($src);

	for ($i = $begin; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		else if ($src[$i] === '}') {
			--$depth;

			if ($depth === 0) {
				return substr($src, $start, $i - $start + 1);
			}
		}
	}

	return '';
}

if (!function_exists('needRole')) {
	function needRole($role)
	{
	}
}

if (!function_exists('load_api')) {
	function load_api($name)
	{
	}
}

if (!function_exists('getRole')) {
	function getRole($role)
	{
		return $role === 'vhost' ? 'vh1' : 'admin';
	}
}

if (!function_exists('ep_request_str')) {
	function ep_request_str($key, $default = '', $src = null, $trim = true)
	{
		if ($src === null) {
			$src = $_REQUEST;
		}

		if (!is_array($src) || !isset($src[$key]) || !is_scalar($src[$key])) {
			return $default;
		}

		$v = strval($src[$key]);
		return $trim ? trim($v) : $v;
	}
}

if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['t116_lock'] = isset($GLOBALS['t116_lock']) ? $GLOBALS['t116_lock'] + 1 : 1;
		return true;
	}
}

if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
		$GLOBALS['t116_audit'][] = array($module, $action, $target, $result, $detail);
		return true;
	}
}

if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
	if ($module === 'host' && ($method === 'setSshEnabled' || $method === 'changeRootPassword')) {
		$GLOBALS['t116_host_args'][] = array($method, $args);
	}

		$key = $module . '::' . $method;

		if (array_key_exists($key, $GLOBALS['t116_api'])) {
			return $GLOBALS['t116_api'][$key];
		}

		return false;
	}
}

class T116Tpl
{
	public $vars = array();

	public function assign($k, $v = null)
	{
		$this->vars[$k] = $v;
		return true;
	}

	public function fetch($tpl)
	{
		return 'TPL:' . $tpl;
	}
}

if (!class_exists('Control')) {
	class Control
	{
		public $_tpl;

		public function __construct()
		{
		}

		public function require_post()
		{
			$GLOBALS['t116_post'] = isset($GLOBALS['t116_post']) ? $GLOBALS['t116_post'] + 1 : 1;
		}

		public function assign($k, $v = null)
		{
			if (is_object($this->_tpl)) {
				$this->_tpl->assign($k, $v);
			}
			return true;
		}
	}
}

class T116ExitException extends Exception
{
}

require_once $web . '/vhost/control/realip.ctl.php';
require_once $web . '/admin/control/host.ctl.php';

/* ── 1. RealipControl::realipForm ───────────────────────────────── */
$GLOBALS['t116_lock'] = 0;
$GLOBALS['t116_api'] = array(
	'access::checkAccess' => true,
	'realip::getStatus' => array('success' => false, 'msg' => array('bad')),
);
$_REQUEST = array();
$rp = new RealipControl();
$rp->_tpl = new T116Tpl();
t116_reset_warnings();
$ret = $rp->realipForm();
t116_check('realipForm 只读页释放会话锁且数组失败消息回落提示',
	$ret === 'TPL:msg.html' && $GLOBALS['t116_lock'] === 1
	&& $rp->_tpl->vars['msg'] === '读取真实IP设置失败，请重试'
	&& t116_no_warnings());

$GLOBALS['t116_lock'] = 0;
$GLOBALS['t116_api'] = array(
	'access::checkAccess' => true,
	'realip::getStatus' => array('success' => true, 'enabled' => 1, 'header' => 'X-Real-IP'),
	'realip::knownHeaders' => array('X-Real-IP', 'X-Forwarded-For'),
);
$rp = new RealipControl();
$rp->_tpl = new T116Tpl();
t116_reset_warnings();
$ret = $rp->realipForm();
t116_check('realipForm 正常状态返回表单并释放锁',
	$ret === 'TPL:realip/form.html' && $GLOBALS['t116_lock'] === 1
	&& is_array($rp->_tpl->vars['realip']) && $rp->_tpl->vars['realip_headers'] === array('X-Real-IP', 'X-Forwarded-For')
	&& t116_no_warnings());

/* ── 2. RealipControl::save（方法体提取） ───────────────────────── */
$rp_src = (string) @file_get_contents($web . '/vhost/control/realip.ctl.php');
$save_src = t116_extract_method($rp_src, 'public function save()');

if ($save_src !== '') {
	$save_src = str_replace('exit(', 'throw new T116ExitException(', $save_src);
	eval('class T116RealipSaveProbe extends Control { public function __construct() {} ' . $save_src . ' }');

	$GLOBALS['t116_audit'] = array();
	$GLOBALS['t116_api'] = array('access::checkAccess' => array('bad-access'));
	$_REQUEST = array();
	t116_reset_warnings();
	$probe = new T116RealipSaveProbe();
	$probe->_tpl = new T116Tpl();
	$deny_msg = null;

	try {
		$probe->save();
	}
	catch (T116ExitException $e) {
		$deny_msg = $e->getMessage();
	}

	t116_check('realip save 无权限数组返回安全中文提示并入审计',
		$deny_msg === '无权限操作' && count($GLOBALS['t116_audit']) === 1
		&& $GLOBALS['t116_audit'][0][3] === 'deny' && t116_no_warnings());

	$GLOBALS['t116_audit'] = array();
	$GLOBALS['t116_api'] = array(
		'access::checkAccess' => true,
		'realip::save' => array('success' => true, 'header' => array('bad'), 'changed' => true),
	);
	$_REQUEST = array('status' => '1', 'header' => 'X-Real-IP');
	t116_reset_warnings();
	$probe = new T116RealipSaveProbe();
	$probe->_tpl = new T116Tpl();
	$success_msg = null;

	try {
		$probe->save();
	}
	catch (T116ExitException $e) {
		$success_msg = $e->getMessage();
	}

	t116_check('realip save 成功但 header 为数组时审计 header 回落空串',
		$success_msg === '成功' && count($GLOBALS['t116_audit']) === 1
		&& $GLOBALS['t116_audit'][0][3] === 'success'
		&& $GLOBALS['t116_audit'][0][4]['header'] === '' && t116_no_warnings());

	$GLOBALS['t116_api'] = array(
		'access::checkAccess' => true,
		'realip::save' => array('success' => false, 'msg' => array('bad')),
	);
	$_REQUEST = array('status' => '0', 'header' => 'X-Real-IP');
	t116_reset_warnings();
	$probe = new T116RealipSaveProbe();
	$probe->_tpl = new T116Tpl();
	$err_msg = null;

	try {
		$probe->save();
	}
	catch (T116ExitException $e) {
		$err_msg = $e->getMessage();
	}

	t116_check('realip save 失败且 msg 为数组时回落默认错误文案',
		$err_msg === '保存设置失败，请重试' && t116_no_warnings());
}
else {
	t116_check('realip save 方法提取失败', false, true);
}

/* ── 3. HostControl::index ──────────────────────────────────────── */
$host = new HostControl();
$host->_tpl = new T116Tpl();
$GLOBALS['t116_api'] = array('host::getSshPort' => false, 'host::getSshStatus' => false);
t116_reset_warnings();
$ret = $host->index();
t116_check('host index 对 false 返回安全赋默认值',
	$ret === 'TPL:host/index.html' && $host->_tpl->vars['ssh_port'] === ''
	&& $host->_tpl->vars['ssh_running'] === false && t116_no_warnings());

$GLOBALS['t116_api'] = array(
	'host::getSshPort' => array('port' => 2222),
	'host::getSshStatus' => array('running' => 1),
);
t116_reset_warnings();
$ret = $host->index();
t116_check('host index 正常端口/状态按标量布尔输出',
	$ret === 'TPL:host/index.html' && $host->_tpl->vars['ssh_port'] === '2222'
	&& $host->_tpl->vars['ssh_running'] === true && t116_no_warnings());

/* ── 4. HostControl::toggleSsh / changeRootPassword（方法体提取） ── */
$host_src = (string) @file_get_contents($web . '/admin/control/host.ctl.php');
$toggle_src = t116_extract_method($host_src, 'public function toggleSsh()');
$pass_src = t116_extract_method($host_src, 'public function changeRootPassword()');

if ($toggle_src !== '' && $pass_src !== '') {
	$toggle_src = str_replace('exit(', 'throw new T116ExitException(', $toggle_src);
	$pass_src = str_replace('exit(', 'throw new T116ExitException(', $pass_src);
	eval('class T116HostProbe extends Control { public function __construct() {} ' . $toggle_src . ' }');
	eval('class T116HostPassProbe extends Control { public function __construct() {} ' . $pass_src . ' }');

	$GLOBALS['t116_api'] = array('host::setSshEnabled' => array('success' => true));
	$GLOBALS['t116_host_args'] = array();
	$_REQUEST = array('enabled' => array('x'));
	t116_reset_warnings();
	$hp = new T116HostProbe();
	$hp->_tpl = new T116Tpl();

	$out = null;
	try {
		$hp->toggleSsh();
	}
	catch (T116ExitException $e) {
		$out = $e->getMessage();
	}

	$arg0 = isset($GLOBALS['t116_host_args'][0][1][0]) ? $GLOBALS['t116_host_args'][0][1][0] : null;
	t116_check('host toggleSsh 对数组 enabled 按关闭处理且无告警',
		$out === '{"success":true}' && $arg0 === false
		&& count($GLOBALS['t116_host_args']) === 1 && t116_no_warnings());

	$_REQUEST = array('enabled' => '1');
	$GLOBALS['t116_host_args'] = array();
	t116_reset_warnings();
	try {
		$hp->toggleSsh();
	}
	catch (T116ExitException $e) {
	}

	$arg1 = isset($GLOBALS['t116_host_args'][0][1][0]) ? $GLOBALS['t116_host_args'][0][1][0] : null;
	t116_check('host toggleSsh 对标量 enabled=1 保持开启',
		$arg1 === true && t116_no_warnings());

	$GLOBALS['t116_api'] = array('host::changeRootPassword' => array('success' => true, 'msg' => 'ok'));
	$GLOBALS['t116_host_args'] = array();
	$_REQUEST = array('password' => array('bad'));
	t116_reset_warnings();
	$pp = new T116HostPassProbe();
	$pp->_tpl = new T116Tpl();
	ob_start();
	$pass_out = null;

	try {
		$pp->changeRootPassword();
	}
	catch (T116ExitException $e) {
		$pass_out = $e->getMessage();
	}

	ob_end_clean();
	$parg = isset($GLOBALS['t116_host_args'][0][1][0]) ? $GLOBALS['t116_host_args'][0][1][0] : null;
	t116_check('host changeRootPassword 对数组密码归一为空串且无告警',
		$pass_out === '{"success":true,"msg":"ok"}' && $parg === '' && t116_no_warnings());

	$GLOBALS['t116_host_args'] = array();
	$_REQUEST = array('password' => 'secret123');
	t116_reset_warnings();
	try {
		$pp->changeRootPassword();
	}
	catch (T116ExitException $e) {
	}

	$parg2 = isset($GLOBALS['t116_host_args'][0][1][0]) ? $GLOBALS['t116_host_args'][0][1][0] : null;
	t116_check('host changeRootPassword 正常标量密码保持原值',
		$parg2 === 'secret123' && t116_no_warnings());
}
else {
	t116_check('host 方法提取失败', false, true);
}

/* ── 5. 源级接线 ───────────────────────────────────────────────── */
$GLOBALS['t116_lock_src'] = $rp_src;
$rf_pos = strpos($rp_src, 'public function realipForm()');
$rf_lock = $rf_pos !== false ? strpos($rp_src, 'ep_session_release_lock();', $rf_pos) : false;
$rf_api = $rf_pos !== false ? strpos($rp_src, "apicall('access'", $rf_pos) : false;
t116_check('源级接线：Realip/Host 守卫保持',
	$rf_lock !== false && $rf_api !== false && $rf_lock < $rf_api
	&& strpos($rp_src, "\$deny_msg = (is_scalar(\$check_result) && strval(\$check_result) !== '') ? strval(\$check_result) : '无权限操作';") !== false
	&& strpos($rp_src, "\$msg = is_scalar(\$msg) ? strval(\$msg) : '操作失败，请重试';") !== false
	&& strpos($host_src, "\$enabled = ep_request_str('enabled') === '1';") !== false
	&& strpos($host_src, "\$pass = ep_request_str('password', '', null, false);") !== false
	&& strpos($host_src, "\$ssh_port = (is_array(\$ssh) && isset(\$ssh['port']) && is_scalar(\$ssh['port'])) ? strval(\$ssh['port']) : '';") !== false);

restore_error_handler();
printf("\nPHP realip_host_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
