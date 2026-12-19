<?php
/**
 * 第 98 轮：php.ini 配置解析注释行/CRLF、通知错误 UTF-8 截断边界、
 * HSTS 参数非标量兜底与系统信息 /proc 空行健壮性回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t98_check($label, $actual, $expected = true)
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

$GLOBALS['t98_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t98_warnings'][] = $errstr;
	return true;
});

function t98_reset_warnings()
{
	$GLOBALS['t98_warnings'] = array();
}

function t98_no_warnings()
{
	return count($GLOBALS['t98_warnings']) === 0;
}

/* ── 1. framework/lib/phpini.lib.php ────────────────────────────── */
require_once $web . '/framework/lib/phpini.lib.php';

t98_reset_warnings();
t98_check('php.ini 解析忽略被分号注释的历史配置行',
	np_ini_match_value("; memory_limit = 256M\nmemory_limit = 128M\n", 'memory_limit') === '128M');
t98_check('php.ini 解析兼容键前后空白与 CRLF 行尾',
	np_ini_match_value("  memory_limit=64M\r\n", 'memory_limit') === '64M'
	&& np_ini_match_value("upload_max_filesize = 32M\r\n", 'upload_max_filesize') === '32M');
t98_check('php.ini 解析锚定行首不误中前缀键',
	np_ini_match_value("foo.memory_limit = 1\nmemory_limit = 2\n", 'memory_limit') === '2'
	&& np_ini_match_value("opcacheXenable = Evil\nopcache.enable = On\n", 'opcache.enable') === 'On');
t98_check('php.ini 解析非标量键名返回 null 且无告警',
	np_ini_match_value("memory_limit = 128M\n", array('x')) === null && t98_no_warnings());

/* ── 2. framework/dao/notifychannel.dao.php cutUtf8 ──────────────── */
if (!defined('FIELD_TYPE_AUTO')) {
	define('FIELD_TYPE_AUTO', 1);
	define('FIELD_TYPE_INT', 2);
	define('FIELD_TYPE_STRING', 0);
}
if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!class_exists('DAO')) {
	class DAO
	{
		public function __construct()
		{
		}
	}
}

require_once $web . '/framework/dao/notifychannel.dao.php';

$ncRef = new ReflectionClass('NotifychannelDAO');
$ncObj = $ncRef->newInstanceWithoutConstructor();
$cut = $ncRef->getMethod('cutUtf8');

if (PHP_VERSION_ID < 80100) {
	$cut->setAccessible(true);
}

$cutCases = array(
	array('abc', 2, 'ab'),
	array("\xC3\xA9", 1, ''),
	array("\xC3\xA9a", 2, "\xC3\xA9"),
	array("\xC3\xA9\xC3\xA9", 3, "\xC3\xA9"),
	array("\xE4\xBD\xA0", 1, ''),
	array("\xE4\xBD\xA0", 2, ''),
	array("\xE4\xBD\xA0", 3, "\xE4\xBD\xA0"),
	array("\xF0\x9F\x98\x80", 3, ''),
	array("\xF0\x9F\x98\x80", 4, "\xF0\x9F\x98\x80"),
);

$cutOk = true;

foreach ($cutCases as $case) {
	$out = $cut->invoke($ncObj, $case[0], $case[1]);

	if ($out !== $case[2] || preg_match('//u', $out) !== 1 || json_encode($out) === false) {
		$cutOk = false;
	}
}

$longCn = str_repeat("\xE4\xBD\xA0", 300);
$longOut = $cut->invoke($ncObj, $longCn, 481);
t98_reset_warnings();
t98_check('通知错误 UTF-8 截断不残留残缺首字节/续字节',
	$cutOk && strlen($longOut) <= 481 && preg_match('//u', $longOut) === 1
	&& $longOut === str_repeat("\xE4\xBD\xA0", 160) && t98_no_warnings());

/* ── 3. framework/api/hsts.api.php ──────────────────────────────── */
require_once $web . '/framework/api.php';
require_once $web . '/framework/api/hsts.api.php';

if (!function_exists('getRole')) {
	function getRole($role)
	{
		return $role === 'vhost' ? 'tenant-a' : '';
	}
}

$GLOBALS['t98_vhost'] = array('name' => 'tenant-a');

if (!function_exists('daocall')) {
	function daocall($mod, $func, $args = array())
	{
		if ($mod === 'vhost' && $func === 'getVhost') {
			return $GLOBALS['t98_vhost'];
		}

		return true;
	}
}

$hsts = new HstsAPI();
$hRef = new ReflectionClass('HstsAPI');
$mNorm = $hRef->getMethod('normalizeDomain');
$mBuild = $hRef->getMethod('buildHeaderValue');

if (PHP_VERSION_ID < 80100) {
	$mNorm->setAccessible(true);
	$mBuild->setAccessible(true);
}

t98_reset_warnings();
t98_check('HSTS 域名归一化拒绝非标量且不告警',
	$mNorm->invoke($hsts, array('x')) === ''
	&& $mNorm->invoke($hsts, ' EXample.COM ') === 'example.com'
	&& t98_no_warnings());

t98_reset_warnings();
$val = $mBuild->invoke($hsts, array('max_age' => '31536000', 'include_subdomains' => 1));
t98_check('HSTS 头值生成与参数白名单',
	$val === 'max-age=31536000; includeSubDomains'
	&& $mBuild->invoke($hsts, array('max_age' => '0')) === false
	&& $mBuild->invoke($hsts, array('max_age' => '63072001')) === false
	&& $mBuild->invoke($hsts, array('max_age' => array('x'))) === false
	&& t98_no_warnings());

t98_reset_warnings();
$GLOBALS['t98_vhost'] = array('name' => 'tenant-a');
$portMissing = $hsts->checkSslPort('tenant-a');
$GLOBALS['t98_vhost'] = array('name' => 'tenant-a', 'port' => '80,443s');
$portSsl = $hsts->checkSslPort('tenant-a');
t98_check('HSTS 端口检测对缺失 port 字段安全降级',
	$portMissing['ok'] === false && $portSsl['ok'] === true && t98_no_warnings());

/* ── 4. framework/lib/sysinfo.lib.php ───────────────────────────── */
require_once $web . '/framework/lib/sysinfo.lib.php';

$sys_src = (string) @file_get_contents($web . '/framework/lib/sysinfo.lib.php');
t98_check('系统信息解析对空 /proc 内容判空，不再直接取下标',
	strpos($sys_src, "preg_split('/\\s+/', trim(implode('', \$str)))") !== false
	&& strpos($sys_src, "if (!is_array(\$parts) || !isset(\$parts[0]) || \$parts[0] === '')") !== false
	&& strpos($sys_src, "isset(\$chunks[0]) ? implode(' ', \$chunks[0]) : ''") !== false);

t98_reset_warnings();
$sysinfo = sys_info();
t98_check('sys_info 返回数组或 false 且无 PHP 告警',
	($sysinfo === false || is_array($sysinfo)) && t98_no_warnings());

restore_error_handler();
printf("\nPHP ini_utf8_hsts_sysinfo_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
