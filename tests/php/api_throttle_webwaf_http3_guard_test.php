<?php
/**
 * 第 113 轮：AcmethrottleApi 数组参数/safe_dir 缺失/阻塞列表、WebwafAPI 状态与缓存编码、
 * Http3API 未来时间戳缓存过期回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t113_check($label, $actual, $expected = true)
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

$GLOBALS['t113_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t113_warnings'][] = $errstr;
	return true;
});

function t113_reset_warnings()
{
	$GLOBALS['t113_warnings'] = array();
}

function t113_no_warnings()
{
	return count($GLOBALS['t113_warnings']) === 0;
}

function t113_rmdir($dir)
{
	if (!is_dir($dir)) {
		return;
	}

	foreach (scandir($dir) as $f) {
		if ($f === '.' || $f === '..') {
			continue;
		}

		$p = $dir . '/' . $f;

		if (is_dir($p)) {
			t113_rmdir($p);
		}
		else {
			@unlink($p);
		}
	}

	@rmdir($dir);
}

if (!class_exists('API')) {
	class API
	{
		public function __construct()
		{
		}
	}
}

$GLOBALS['t113_audit'] = array();
function audit($mod, $action, $target, $result, $extra = array())
{
	$GLOBALS['t113_audit'][] = array($mod, $action, $target, $result, $extra);
}

$GLOBALS['t113_setting'] = array();
$GLOBALS['t113_set_add'] = array();

function daocall($mod, $func, $args = array())
{
	if ($mod !== 'setting') {
		return false;
	}

	if ($func === 'get') {
		$key = $args[0];

		if ($key === 'http3_support_cache') {
			return $GLOBALS['t113_setting']['cache'];
		}
		return false;
	}

	if ($func === 'add') {
		$GLOBALS['t113_set_add'][] = $args;
		return true;
	}

	return false;
}

require_once $web . '/framework/api/webwaf.api.php';
require_once $web . '/framework/api/http3.api.php';
require_once $web . '/framework/api/acmethrottle.api.php';

/* ── 1. WebwafAPI::buildStatus / writeCache ─────────────────────── */
$wf = new WebwafAPI();

t113_reset_warnings();
$st = $wf->buildStatus(array('installed' => 1, 'reason' => array('bad'), 'endpoint' => array('bad')), '2');
t113_check('webwaf buildStatus 对数组 reason/endpoint 归一为 unknown/空串',
	is_array($st) && $st['code'] === 2 && $st['installed'] === true
	&& $st['reason'] === 'unknown' && $st['endpoint'] === '' && t113_no_warnings());

t113_reset_warnings();
$st = $wf->buildStatus(false);
t113_check('webwaf buildStatus 对 false 探测结果安全降级',
	$st['installed'] === false && $st['reason'] === 'unknown' && t113_no_warnings());

$ref_wf = new ReflectionClass('WebwafAPI');
$m_wcache = $ref_wf->getMethod('writeCache');

if (PHP_VERSION_ID < 80100) {
	$m_wcache->setAccessible(true);
}

t113_reset_warnings();
$GLOBALS['t113_set_add'] = array();
$m_wcache->invoke($wf, array('x' => "\xFF"));
t113_check('webwaf writeCache 对非法 UTF-8 结果不写入残缺缓存',
	count($GLOBALS['t113_set_add']) === 0 && t113_no_warnings());

t113_reset_warnings();
$m_wcache->invoke($wf, array('installed' => true, 'reason' => 'ok', 'endpoint' => ''));
t113_check('webwaf writeCache 正常结果仍按 base64 写入缓存',
	count($GLOBALS['t113_set_add']) === 1
	&& $GLOBALS['t113_set_add'][0][0] === 'safeline_probe_cache'
	&& strpos($GLOBALS['t113_set_add'][0][1], '|') !== false && t113_no_warnings());

/* ── 2. Http3API::supportsHttp3 未来时间戳缓存 ──────────────────── */
class T113Http3 extends Http3API
{
	public $bin_calls = 0;

	public function checkBinSupport()
	{
		++$this->bin_calls;
		return false;
	}
}

$h3 = new T113Http3();

t113_reset_warnings();
$GLOBALS['t113_setting']['cache'] = time() . ':1';
$GLOBALS['t113_set_add'] = array();
$ok = $h3->supportsHttp3(false);
t113_check('HTTP3 正常新鲜缓存命中且不重写缓存',
	$ok === true && count($GLOBALS['t113_set_add']) === 0
	&& t113_no_warnings());

t113_reset_warnings();
$GLOBALS['t113_setting']['cache'] = (time() + 3600) . ':1';
$GLOBALS['t113_set_add'] = array();
$ok = $h3->supportsHttp3(false);
$wrote_ok = count($GLOBALS['t113_set_add']) === 1
	&& $GLOBALS['t113_set_add'][0][0] === 'http3_support_cache'
	&& strpos($GLOBALS['t113_set_add'][0][1], ':0') !== false;
t113_check('HTTP3 未来时间戳缓存按过期处理（不再永不过期）',
	$ok === false && $wrote_ok && t113_no_warnings());

/* ── 3. AcmethrottleApi ─────────────────────────────────────────── */
$mt = new AcmethrottleApi();
$ref_mt = new ReflectionClass('AcmethrottleApi');
$m_norm = $ref_mt->getMethod('norm');

if (PHP_VERSION_ID < 80100) {
	$m_norm->setAccessible(true);
}

t113_reset_warnings();
$n1 = $m_norm->invoke($mt, array('bad'));
$n2 = $m_norm->invoke($mt, ' *.Bad.Domain. ');
t113_check('acmethrottle norm 对数组域名为空串、正常域名归一保持',
	$n1 === '' && $n2 === 'bad.domain' && t113_no_warnings());

t113_reset_warnings();
unset($GLOBALS['safe_dir']);
$s0 = $mt->status('no-safe-dir.example');
t113_check('acmethrottle safe_dir 缺失时 status 安全返回默认且不告警/不建库',
	is_array($s0) && intval($s0['fail_count']) === 0 && $s0['row_exists'] === false
	&& t113_no_warnings());

$tmp = sys_get_temp_dir() . '/np_t113_' . getmypid() . '_' . mt_rand(1000, 9999);
mkdir($tmp, 0700, true);
$GLOBALS['safe_dir'] = $tmp;

t113_reset_warnings();
$ok = $mt->recordFail('arr.example.com', array('bad-err'), array('prov'), array('ca'));
$s1 = $mt->status('arr.example.com');
t113_check('acmethrottle recordFail 对数组 err/provider/ca 标量归一并正常落库',
	$ok === true && is_array($s1) && intval($s1['fail_count']) === 1
	&& is_string($s1['last_error']) && t113_no_warnings());

t113_reset_warnings();
$blocked = $mt->listBlocked();
t113_check('acmethrottle listBlocked 正常返回数组且无告警',
	is_array($blocked) && t113_no_warnings());

t113_rmdir($tmp);

$thsrc = (string) @file_get_contents($web . '/framework/api/acmethrottle.api.php');
$wfsrc = (string) @file_get_contents($web . '/framework/api/webwaf.api.php');
$h3src = (string) @file_get_contents($web . '/framework/api/http3.api.php');

t113_check('源级接线：三处 API 守卫与既有契约保持',
	strpos($thsrc, '$base = (isset($GLOBALS[\'safe_dir\']) && is_scalar($GLOBALS[\'safe_dir\']))') !== false
	&& strpos($thsrc, "if (!is_scalar(\$domain)) {") !== false
	&& strpos($thsrc, '$err = is_scalar($err) ? strval($err) : \'\';') !== false
	&& strpos($thsrc, "\$clean = preg_replace('/\\s+/', ' ', strval(\$err));") !== false
	&& strpos($wfsrc, '$probe = is_array($probe) ? $probe : array();') !== false
	&& strpos($wfsrc, 'if (!is_string($json) || $json === \'\') {') !== false
	&& strpos($h3src, 'if ($age >= 0 && $age < self::CACHE_TTL) {') !== false);

restore_error_handler();
printf("\nPHP api_throttle_webwaf_http3_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
