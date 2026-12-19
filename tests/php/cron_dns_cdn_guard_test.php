<?php
/**
 * 第 99 轮：系统计划任务名称/命令边界、外部 DNS domain_update 字段白名单、
 * CDN 旧接口 REMOTE_ADDR/SERVER_NAME 缺失字段兜底回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t99_check($label, $actual, $expected = true)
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

$GLOBALS['t99_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t99_warnings'][] = $errstr;
	return true;
});

function t99_reset_warnings()
{
	$GLOBALS['t99_warnings'] = array();
}

function t99_no_warnings()
{
	return count($GLOBALS['t99_warnings']) === 0;
}

function t99_extract_block($src, $needle)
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

class T99Exit extends Exception
{
}

function t99_exit($msg = '')
{
	throw new T99Exit(strval($msg));
}

$GLOBALS['t99_last_error'] = '';

if (!function_exists('setLastError')) {
	function setLastError($msg)
	{
		$GLOBALS['t99_last_error'] = strval($msg);
	}
}

if (!function_exists('ep_php_cli_binary')) {
	function ep_php_cli_binary()
	{
		return PHP_BINARY;
	}
}

if (!function_exists('ep_php_cli_ini')) {
	function ep_php_cli_ini()
	{
		return '';
	}
}

/* ── 1. CronAPI::system_add / system_del ────────────────────────── */
require_once $web . '/framework/api.php';
require_once $web . '/framework/api/cron.api.php';

$cronApi = new CronAPI();
$base_cron = array('circle' => 'min', 'step' => '5', 'type' => 'php', 'cmd' => '/bin/true');
$bad_names = array('../evil', 'a/b', '.hidden', '', 'a b', 'x' . str_repeat('a', 70), array('x'));

$name_ok = true;

foreach ($bad_names as $bad) {
	$GLOBALS['t99_last_error'] = '';

	if ($cronApi->system_add($bad, null, $base_cron) !== false || $GLOBALS['t99_last_error'] === '') {
		$name_ok = false;
	}
}

t99_check('系统计划任务名称拒绝穿越/斜杠/空白/超长/非标量', $name_ok);
t99_check('系统计划任务删除同样校验名称', $cronApi->system_del('../ep_sync_flow') === false);

$bad_crons = array(
	'not-array' => 'x',
	'missing-circle' => array('step' => '5', 'type' => 'php', 'cmd' => '/bin/true'),
	'bad-circle' => array('circle' => 'year', 'step' => '5', 'type' => 'php', 'cmd' => '/bin/true'),
	'array-step' => array('circle' => 'min', 'step' => array('5'), 'type' => 'php', 'cmd' => '/bin/true'),
	'array-cmd' => array('circle' => 'min', 'step' => '5', 'type' => 'php', 'cmd' => array('/bin/true')),
);
$cron_ok = true;

foreach ($bad_crons as $bc) {
	if ($cronApi->system_add('t99_bad_cron', null, $bc) !== false) {
		$cron_ok = false;
	}
}

t99_check('系统计划任务拒绝非数组/缺字段/非法 circle/非标量字段',
	$cron_ok && $cronApi->system_add('t99_bad_vh', 'not-array', $base_cron) === false);

$reject_cases = array(
	array('step' => 'abc', 'cmd' => '/bin/true'),
	array('step' => '0', 'cmd' => '/bin/true'),
	array('step' => '60', 'cmd' => '/bin/true'),
	array('step' => '5', 'cmd' => "/bin/true\nmalicious"),
	array('step' => '5', 'cmd' => '/bin/true %s'),
);

$reject_ok = true;

foreach ($reject_cases as $case) {
	$c = array_merge($base_cron, $case);
	$name = 't99_reject_' . substr(md5(json_encode($case)), 0, 8);
	$file = '/etc/cron.d/' . $name;

	if ($cronApi->system_add($name, null, $c) !== false || file_exists($file)) {
		$reject_ok = false;
	}
}

t99_reset_warnings();
t99_check('系统计划任务拒绝非法分钟间隔/换行/% 命令且不落盘',
	$reject_ok && t99_no_warnings());

/* ── 2. api/control/dns.ctl.php::domain_update ──────────────────── */
$GLOBALS['t99_dao_calls'] = array();
$GLOBALS['t99_dao_result'] = true;

function ep_request_str($key, $default = '', $src = null, $trim = true)
{
	$val = isset($_REQUEST[$key]) ? $_REQUEST[$key] : $default;

	if (!is_scalar($val)) {
		return $default;
	}

	return $trim ? trim(strval($val)) : strval($val);
}

function daocall($mod, $func, $args = array())
{
	$GLOBALS['t99_dao_calls'][] = array($mod, $func, $args);

	if ($mod === 'domains' && $func === 'domainUpdate') {
		return $GLOBALS['t99_dao_result'];
	}

	return true;
}

$dns_src = (string) @file_get_contents($web . '/api/control/dns.ctl.php');
$m_update = str_replace('exit(', 't99_exit(', t99_extract_block($dns_src, 'public function domain_update()'));

if ($m_update !== '') {
	eval('class T99DnsDomainUpdateProbe { ' . $m_update . ' }');
}

function t99_run_domain_update($request, $dao_result = true)
{
	$_REQUEST = $request;
	$GLOBALS['t99_dao_calls'] = array();
	$GLOBALS['t99_dao_result'] = $dao_result;

	try {
		if (class_exists('T99DnsDomainUpdateProbe')) {
			(new T99DnsDomainUpdateProbe())->domain_update();
		}
	}
	catch (T99Exit $e) {
		return json_decode($e->getMessage(), true);
	}

	return null;
}

t99_reset_warnings();
$r_arr = t99_run_domain_update(array('name' => 'example.com', 'passwd' => array('x')));
t99_check('DNS domain_update 拒绝数组字段且不触库',
	is_array($r_arr) && $r_arr['status'] === 400
	&& strpos($r_arr['msg'], 'params(passwd) invalid') !== false
	&& count($GLOBALS['t99_dao_calls']) === 0 && t99_no_warnings());

$r_empty = t99_run_domain_update(array('name' => 'example.com', 'unknown' => '1'));
t99_check('DNS domain_update 无可更新字段返回参数错误且不触库',
	is_array($r_empty) && $r_empty['status'] === 400
	&& count($GLOBALS['t99_dao_calls']) === 0);

$r_ok = t99_run_domain_update(array(
	'name' => 'example.com', 'passwd' => 'secret', 'salt' => 'abc123',
	'status' => '1', 'max_record' => '50', 'server' => 'ns1.example.com',
	'unknown' => 'ignored', 'junk' => array('x'),
), true);
$call = count($GLOBALS['t99_dao_calls']) === 1 ? $GLOBALS['t99_dao_calls'][0] : null;
$expect_fields = array('passwd', 'salt', 'status', 'max_record', 'server');

t99_check('DNS domain_update 只转发白名单标量字段',
	is_array($r_ok) && $r_ok['status'] === 200 && is_array($call)
	&& $call[0] === 'domains' && $call[1] === 'domainUpdate'
	&& $call[2][0] === 'example.com' && is_array($call[2][1])
	&& array_keys($call[2][1]) === $expect_fields
	&& $call[2][1]['passwd'] === 'secret');

$r_fail = t99_run_domain_update(array('name' => 'example.com', 'status' => '0'), false);
t99_check('DNS domain_update 写库失败返回 400', is_array($r_fail) && $r_fail['status'] === 400);

/* ── 3. api/control/cdn.ctl.php REMOTE_ADDR/SERVER_NAME 兜底 ────── */
$cdn_src = (string) @file_get_contents($web . '/api/control/cdn.ctl.php');
t99_check('CDN 旧接口缺失 REMOTE_ADDR/SERVER_NAME 时安全降级为空串',
	substr_count($cdn_src, "\$remote_ip = isset(\$_SERVER['REMOTE_ADDR']) && is_scalar(\$_SERVER['REMOTE_ADDR'])") >= 2
	&& strpos($cdn_src, "\$server_name = isset(\$_SERVER['SERVER_NAME']) && is_scalar(\$_SERVER['SERVER_NAME'])") !== false
	&& strpos($cdn_src, "'http://' . \$_SERVER['REMOTE_ADDR'] . '/'") === false
	&& strpos($cdn_src, 'gethostbyname($_SERVER[\'SERVER_NAME\'])') === false);

restore_error_handler();
printf("\nPHP cron_dns_cdn_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
