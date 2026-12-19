<?php
/**
 * 第 100 轮：模板环境设置提示语保留、Tplenv API 标量边界与脏 vhostinfo 行兜底。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t100_check($label, $actual, $expected = true)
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

$GLOBALS['t100_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t100_warnings'][] = $errstr;
	return true;
});

function t100_reset_warnings()
{
	$GLOBALS['t100_warnings'] = array();
}

function t100_no_warnings()
{
	return count($GLOBALS['t100_warnings']) === 0;
}

if (!function_exists('load_lib')) {
	function load_lib($name)
	{
	}
}

if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		return true;
	}
}

if (!function_exists('getRole')) {
	function getRole($role)
	{
		return $role === 'vhost' ? 'tenant-a' : '';
	}
}

if (!function_exists('ep_vhost_user')) {
	function ep_vhost_user($vhost)
	{
		return array('templete' => 'php', 'subtemplete' => '');
	}
}

if (!function_exists('needRole')) {
	function needRole($role)
	{
	}
}

if (!function_exists('daocall')) {
	function daocall($mod, $func, $args = array())
	{
		if ($mod === 'vhostinfo' && $func === 'getInfo') {
			return isset($GLOBALS['t100_info']) ? $GLOBALS['t100_info'] : array();
		}

		return true;
	}
}

if (!function_exists('apicall')) {
	function apicall($mod, $func, $args = array())
	{
		$GLOBALS['t100_api_calls'][] = array($mod, $func, $args);

		if ($mod === 'tplenv' && $func === 'setEnv') {
			return !empty($GLOBALS['t100_setenv_ret']);
		}

		if ($mod === 'vhost' && $func === 'addInfo') {
			return !empty($GLOBALS['t100_addinfo_ret']);
		}

		return true;
	}
}

if (!class_exists('Control')) {
	class Control
	{
		public $assigned = array();

		public function __construct()
		{
		}

		public function assign($name, $value)
		{
			$this->assigned[$name] = $value;
		}

		public function fetch($tpl = '')
		{
			return $tpl;
		}

		public function require_post()
		{
		}
	}
}

/* ── 1. framework/api/tplenv.api.php ────────────────────────────── */
require_once $web . '/framework/api.php';
require_once $web . '/framework/api/tplenv.api.php';

$envRef = new ReflectionClass('TplenvAPI');
$tplenvApi = $envRef->newInstanceWithoutConstructor();

$rules = array(
	'color' => array('value' => array('RADIO', array(array('Red', 'red'), array('Blue', 'blue')))),
	'title' => array('value' => array('TEXT', '/^[a-z]{1,10}$/')),
);

t100_reset_warnings();
t100_check('Tplenv checkEnv 拒绝非标量值且不产生告警',
	$tplenvApi->checkEnv('color', array('x'), $rules) === ENV_CHECK_NOT_FOUND
	&& $tplenvApi->checkEnv('title', array('x'), $rules) === ENV_CHECK_NOT_FOUND
	&& $tplenvApi->checkEnv(array('x'), 'red', $rules) === ENV_CHECK_NOT_FOUND
	&& t100_no_warnings());
t100_check('Tplenv checkEnv 正常 RADIO/TEXT 校验',
	$tplenvApi->checkEnv('color', 'blue', $rules) === ENV_CHECK_SUCCESS
	&& $tplenvApi->checkEnv('color', 'green', $rules) === ENV_CHECK_FAILED
	&& $tplenvApi->checkEnv('title', 'abc', $rules) === ENV_CHECK_SUCCESS
	&& $tplenvApi->checkEnv('title', 'ABC', $rules) === ENV_CHECK_FAILED
	&& $tplenvApi->checkEnv('missing', 'x', $rules) === ENV_CHECK_NOT_FOUND);

$GLOBALS['tplenv'] = array('php' => array('color' => $rules['color'], 'title' => $rules['title']));
$GLOBALS['t100_api_calls'] = array();
$GLOBALS['t100_addinfo_ret'] = true;
t100_reset_warnings();
$ret_ok = $tplenvApi->setEnv('tenant-a', 'php', '', 'title', 'abc');
$ret_arr = $tplenvApi->setEnv('tenant-a', 'php', '', 'title', array('x'));
$ret_arr_name = $tplenvApi->setEnv('tenant-a', 'php', '', array('x'), 'abc');
t100_check('Tplenv setEnv 拒绝数组字段且正常值写入 vhostinfo',
	$ret_ok === true && $ret_arr === false && $ret_arr_name === false
	&& t100_no_warnings() && count($GLOBALS['t100_api_calls']) === 1
	&& $GLOBALS['t100_api_calls'][0][0] === 'vhost'
	&& $GLOBALS['t100_api_calls'][0][1] === 'addInfo'
	&& $GLOBALS['t100_api_calls'][0][2][3] === 'abc');

t100_reset_warnings();
$ret_bad = $tplenvApi->setEnv('tenant-a', 'php', '', 'title', 'TOO_LONG');
t100_check('Tplenv 非法值只记录键名不拼接原始输入',
	$ret_bad === false && count($GLOBALS['t100_warnings']) === 1
	&& strpos($GLOBALS['t100_warnings'][0], '环境变量参数值不合法：title') !== false
	&& strpos($GLOBALS['t100_warnings'][0], 'TOO_LONG') === false);

/* ── 2. vhost/control/tplenv.ctl.php ────────────────────────────── */
require_once $web . '/vhost/control/tplenv.ctl.php';

$ctlRef = new ReflectionClass('TplenvControl');
$ctl = $ctlRef->newInstanceWithoutConstructor();
$ctl->assigned = array();

t100_reset_warnings();
$GLOBALS['t100_info'] = array(
	array('name' => 'a', 'value' => '1'),
	array('name' => array('bad'), 'value' => '2'),
	array('value' => '3'),
	array('name' => 'b', 'value' => array('bad')),
);
$ctl->index('设置成功');
t100_check('tplenv 页面保留明确提示语并跳过脏 vhostinfo 行',
	isset($ctl->assigned['msg']) && $ctl->assigned['msg'] === '设置成功'
	&& isset($ctl->assigned['val']) && $ctl->assigned['val'] === array('a' => '1')
	&& t100_no_warnings());

$ctl->assigned = array();
$ctl->index();
t100_check('tplenv 默认打开页面仍把 msg 置为空串',
	isset($ctl->assigned['msg']) && $ctl->assigned['msg'] === '');

$ctl->assigned = array();
$ctl->assigned = array();
$GLOBALS['t100_setenv_ret'] = true;
$_REQUEST = array('name' => 'title', 'title' => 'abc');
$ctl->setEnv();
$msg_ok = isset($ctl->assigned['msg']) ? $ctl->assigned['msg'] : null;

$ctl->assigned = array();
$GLOBALS['t100_setenv_ret'] = false;
$ctl->setEnv();
$msg_fail = isset($ctl->assigned['msg']) ? $ctl->assigned['msg'] : null;

$ctl->assigned = array();
$_REQUEST = array('name' => '');
$ctl->setEnv();
$msg_param = isset($ctl->assigned['msg']) ? $ctl->assigned['msg'] : null;

t100_check('tplenv setEnv 成功/失败/参数错误提示不再被 index() 覆盖',
	$msg_ok === '设置成功' && $msg_fail === '设置失败' && $msg_param === '参数错误');

/* ── 3. realip.api.php header 标量边界 ──────────────────────────── */
$realip_src = (string) @file_get_contents($web . '/framework/api/realip.api.php');
t100_check('RealipAPI save 对非标量 header 先拒绝再做 trim',
	strpos($realip_src, "if (!is_scalar(\$header)) {") !== false
	&& strpos($realip_src, "请输入有效的Header名称") !== false);

restore_error_handler();
printf("\nPHP tplenv_realip_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
