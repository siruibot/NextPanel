<?php
/**
 * 第 102 轮：产品 API 类型白名单/db 名兜底、站点开通提示语修正与计划任务步长上限回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t102_check($label, $actual, $expected = true)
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

$GLOBALS['t102_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t102_warnings'][] = $errstr;
	return true;
});

function t102_reset_warnings()
{
	$GLOBALS['t102_warnings'] = array();
}

function t102_no_warnings()
{
	return count($GLOBALS['t102_warnings']) === 0;
}

function t102_extract_block($src, $needle)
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

if (!function_exists('load_lib')) {
	function load_lib($name)
	{
	}
}

if (!function_exists('load_conf')) {
	function load_conf($name)
	{
	}
}

if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		return true;
	}
}

if (!function_exists('ep_request_str')) {
	function ep_request_str($key, $default = '', $src = null, $trim = true)
	{
		$val = isset($_REQUEST[$key]) ? $_REQUEST[$key] : $default;

		if (!is_scalar($val)) {
			return $default;
		}

		return $trim ? trim(strval($val)) : strval($val);
	}
}

$GLOBALS['t102_add_ret'] = true;

if (!function_exists('apicall')) {
	function apicall($mod, $func, $args = array())
	{
		if ($mod === 'vhost' && $func === 'addVhost') {
			return $GLOBALS['t102_add_ret'];
		}

		return true;
	}
}

/* ── 1. framework/api/product.api.php ───────────────────────────── */
require_once $web . '/framework/api.php';
require_once $web . '/framework/api/product.api.php';

if (!class_exists('VhostProduct')) {
	class VhostProduct
	{
	}
}

$productApi = new ProductAPI();

t102_reset_warnings();
$p_ok = $productApi->newProduct('vhost');
$p_bad1 = $productApi->newProduct('unknown_type');
$p_bad2 = $productApi->newProduct('../evil');
$p_bad3 = $productApi->newProduct('');
$p_bad4 = $productApi->newProduct(array('vhost'));
t102_check('ProductAPI newProduct 白名单类型/缺类安全返回 false',
	$p_ok instanceof VhostProduct && $p_bad1 === false && $p_bad2 === false
	&& $p_bad3 === false && $p_bad4 === false && t102_no_warnings());

t102_reset_warnings();
t102_check('ProductAPI getDbName 对缺键/非标量安全兜底',
	$productApi->getDbName(array('db_name' => 'custom', 'uid' => 'bob')) === 'custom'
	&& $productApi->getDbName(array('uid' => 'abc')) === 'abc'
	&& $productApi->getDbName(array('uid' => 'bob')) === 'abob'
	&& $productApi->getDbName(array()) === ''
	&& $productApi->getDbName('not-array') === ''
	&& $productApi->getDbName(array('uid' => array('x'), 'db_name' => array('y'))) === ''
	&& t102_no_warnings());

/* ── 2. admin/control/product.ctl.php::sell ─────────────────────── */
$product_src = (string) @file_get_contents($web . '/admin/control/product.ctl.php');
$m_sell = t102_extract_block($product_src, 'public function sell()');

if ($m_sell !== '') {
	eval('class T102ProductSellProbe { public function require_post() {} public function displayMyMsg($m) { return $m; } ' . $m_sell . ' }');
}

function t102_run_sell($result, $edit, $last_error = '')
{
	$GLOBALS['t102_add_ret'] = $result;
	$GLOBALS['last_error'] = $last_error;
	$_REQUEST = array('name' => 'tenant1', 'edit' => strval($edit));

	if (class_exists('T102ProductSellProbe')) {
		return (new T102ProductSellProbe())->sell();
	}

	return '';
}

t102_reset_warnings();
$s1 = t102_run_sell(true, 0);
$s2 = t102_run_sell(true, 1);
$s3 = t102_run_sell(false, 0, '站点名称非法');
$s4 = t102_run_sell(false, 1, '');
$s5 = t102_run_sell('账号已存在', 0, '');
t102_check('站点开通严格判定 addVhost 结果并保留错误信息',
	$s1 === '创建网站成功' && $s2 === '修改网站成功'
	&& $s3 === '创建网站失败：站点名称非法' && $s4 === '修改网站失败'
	&& $s5 === '账号已存在' && t102_no_warnings());

/* ── 3. framework/api/admincron.api.php::checkCronField ─────────── */
$cron_src = (string) @file_get_contents($web . '/framework/api/admincron.api.php');
$m_field = t102_extract_block($cron_src, 'private function checkCronField(');

if ($m_field !== '') {
	eval('class T102CronFieldProbe { ' . $m_field . ' }');
}

$cronRef = new ReflectionClass('T102CronFieldProbe');
$cronObj = $cronRef->newInstanceWithoutConstructor();
$cronField = $cronRef->getMethod('checkCronField');

if (PHP_VERSION_ID < 80100) {
	$cronField->setAccessible(true);
}

$cases = array(
	array('*/5', 0, 59, true),
	array('*/59', 0, 59, true),
	array('*/60', 0, 59, false),
	array('*/23', 0, 23, true),
	array('*/24', 0, 23, false),
	array('*/0', 0, 59, false),
	array('*/abc', 0, 59, false),
	array('*/999999999999', 0, 59, false),
	array('*', 0, 59, true),
	array('1-5', 0, 59, true),
	array('1-60', 0, 59, false),
	array('5,10', 0, 59, true),
	array('1-5/2', 0, 59, true),
);

$field_ok = true;

foreach ($cases as $c) {
	if ($cronField->invoke($cronObj, $c[0], $c[1], $c[2]) !== $c[3]) {
		$field_ok = false;
	}
}

t102_reset_warnings();
t102_check('Admincron 计划任务字段步长不超过字段上限且拒绝畸形表达式',
	$field_ok && t102_no_warnings());

restore_error_handler();
printf("\nPHP product_cron_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
