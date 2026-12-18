<?php
/**
 * 配置写入输入收敛回归（安全 / 可靠性 / 可用性）。
 *
 * 1) admin/control/response.ctl.php::addGzip() 之前未过滤 gzip 值：该值作为
 *    kangle acl_header val 属性下发，而内核生成 XML 时不转义单引号/尖括号，
 *    可闭合属性注入其它配置节点或破坏 access.xml 解析。vhost 端已有
 *    ep_strip_html_chars(filterParam(...))，admin 端遗漏；现统一同口径。
 * 2) vhost/control/cdn.ctl.php::checkIp() 原用 is_numeric 逐段判断，放行
 *    1e9.2.3.4 / 999.1.1.1 / 1.2.3.4/+1 / 越界前缀等非法 IP/CIDR，写入
 *    kangle acl_src 后规则静默失效或配置异常；现复用 whitelist.api 的
 *    validateIp 统一口径（IPv4/IPv6 + 前缀范围）。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

class CigProbeExit extends Exception
{
}

function cig_probe_exit($msg = '')
{
	throw new CigProbeExit(strval($msg));
}

function cig_extract_function($src, $name)
{
	$needle = 'function ' . $name . '(';
	$pos = strpos($src, $needle);

	if ($pos === false) {
		return '';
	}

	$open = strpos($src, '{', $pos);
	$depth = 0;
	$len = strlen($src);

	for ($i = $open; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		else if ($src[$i] === '}') {
			--$depth;

			if ($depth === 0) {
				return substr($src, $pos, $i - $pos + 1);
			}
		}
	}

	return '';
}

$pass = 0;
$fail = 0;
function cig_check($label, $actual, $expected = true)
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

/* 提取 runtime.php 中真实的入参收敛函数，保证测的是生产逻辑 */
$runtime = (string) @file_get_contents($web . '/framework/runtime.php');

foreach (array('ep_request_str', 'filterParam', 'ep_strip_html_chars') as $fn) {
	$code = cig_extract_function($runtime, $fn);

	if ($code !== '') {
		eval($code);
	}
}

cig_check('已从 runtime.php 提取真实 ep_request_str/filterParam/ep_strip_html_chars',
	function_exists('ep_request_str') && function_exists('filterParam') && function_exists('ep_strip_html_chars'));

/* ── 1. 管理端 response.addGzip 输入收敛 ── */

$GLOBALS['cig_events'] = array();
$GLOBALS['cig_access_calls'] = array();
$GLOBALS['cig_add_chain_ok'] = true;

function ep_session_release_lock()
{
	$GLOBALS['cig_events'][] = 'release';
	return true;
}

function needRole($role)
{
}

function load_lib($module)
{
}

function getRole($role)
{
	return $role === 'vhost' ? 'demo' : '';
}

if (!class_exists('Control')) {
	class Control
	{
		public function __construct()
		{
		}

		public function require_post()
		{
		}
	}
}

class Access
{
	private $access;

	public function __construct($vh = null, $access = 'request')
	{
		$this->access = $access;
	}

	public function findChain($table, $name)
	{
		$GLOBALS['cig_events'][] = 'findChain';
		return false;
	}

	public function addChain($table, $arr, $models = null)
	{
		$GLOBALS['cig_events'][] = 'addChain';
		$GLOBALS['cig_access_calls'][] = array(
			'access' => $this->access,
			'table' => $table,
			'arr' => $arr,
			'models' => $models,
		);
		return $GLOBALS['cig_add_chain_ok'];
	}
}

if (!defined('GZIPNAME')) {
	define('GZIPNAME', 'gzip');
}

$adminSrc = (string) @file_get_contents($web . '/admin/control/response.ctl.php');
$vhostSrc = (string) @file_get_contents($web . '/vhost/control/response.ctl.php');

$addGzip = cig_extract_function($adminSrc, 'addGzip');
cig_check('提取 admin/control/response.ctl.php::addGzip 方法体', $addGzip !== '');

$probeClass = 'class CigAdminResponseProbe { public function require_post() {} '
	. str_replace('exit(', 'cig_probe_exit(', $addGzip) . ' }';

if ($addGzip !== '') {
	eval($probeClass);
}

$probe = class_exists('CigAdminResponseProbe', false) ? new CigAdminResponseProbe() : null;

function cig_run_gzip($probe, $value)
{
	$_REQUEST = array('gzip' => $value);
	$GLOBALS['cig_events'] = array();
	$GLOBALS['cig_access_calls'] = array();
	$msg = '';
	$thrown = false;

	try {
		$probe->addGzip();
	}
	catch (CigProbeExit $e) {
		$thrown = true;
		$msg = $e->getMessage();
	}

	return array('thrown' => $thrown, 'msg' => $msg);
}

$res = $probe ? cig_run_gzip($probe, 'text/html') : array('thrown' => false, 'msg' => '');
$call = isset($GLOBALS['cig_access_calls'][0]) ? $GLOBALS['cig_access_calls'][0] : null;

cig_check('addGzip 合法 Content-Type 保存成功', $res['thrown'] && $res['msg'] === '增加成功' && is_array($call));
cig_check('addGzip 写入 response BEGIN 链且保留合法 val',
	$call !== null && $call['access'] === 'response' && $call['table'] === 'BEGIN'
	&& isset($call['arr']['name']) && $call['arr']['name'] === 'gzip'
	&& isset($call['models']['acl_header']['val']) && $call['models']['acl_header']['val'] === 'text/html'
	&& isset($call['models']['mark_response_flag']['flagvalue']) && $call['models']['mark_response_flag']['flagvalue'] === 'gzip');
cig_check('addGzip 在访问 WHM 前释放文件会话锁',
	$GLOBALS['cig_events'] === array('release', 'findChain', 'addChain'));

$res = $probe ? cig_run_gzip($probe, "text/html'><script>alert(1)</script>") : array('thrown' => false, 'msg' => '');
$call = isset($GLOBALS['cig_access_calls'][0]) ? $GLOBALS['cig_access_calls'][0] : null;
$val = ($call !== null && isset($call['models']['acl_header']['val'])) ? $call['models']['acl_header']['val'] : '';

cig_check('addGzip 剥离引号/尖括号，属性注入失效',
	$res['thrown'] && $res['msg'] === '增加成功' && $val !== ''
	&& preg_match('/[\'"<>`\\\\]/', $val) === 0
	&& strpos($val, ']]>') === false
	&& strpos($val, 'text/html') === 0
	&& array_keys($call['models']) === array('acl_header', 'mark_response_flag'));

$empty_ok = true;

foreach (array('', '   ', "''", '""', "<'\"") as $v) {
	if (!$probe) {
		$empty_ok = false;
		break;
	}

	$r = cig_run_gzip($probe, $v);

	if (!$r['thrown'] || $r['msg'] !== '增加失败' || count($GLOBALS['cig_access_calls']) !== 0
		|| in_array('findChain', $GLOBALS['cig_events'], true) || in_array('addChain', $GLOBALS['cig_events'], true)) {
		$empty_ok = false;
	}
}

cig_check('addGzip 拒绝空值/纯危险字符值且不触碰访问链', $empty_ok);

$res = $probe ? cig_run_gzip($probe, "text/html\r\nX-Injected: 1") : array('thrown' => false, 'msg' => '');

cig_check('addGzip 拒绝控制字符（filterParam 同口径），不写访问链',
	$res['thrown'] && $res['msg'] === '增加失败' && count($GLOBALS['cig_access_calls']) === 0);

if ($probe) {
	$GLOBALS['cig_add_chain_ok'] = false;
	$res = cig_run_gzip($probe, 'application/javascript');
	$GLOBALS['cig_add_chain_ok'] = true;
}
else {
	$res = array('thrown' => false, 'msg' => '');
}

cig_check('addGzip 访问链写入失败如实返回失败',
	$res['thrown'] && $res['msg'] === '增加失败' && count($GLOBALS['cig_access_calls']) === 1);

cig_check('admin response.addGzip 与 vhost 端统一使用真实字符剥离过滤',
	strpos($adminSrc, "ep_strip_html_chars(filterParam(ep_request_str('gzip')))") !== false
	&& strpos($vhostSrc, "ep_strip_html_chars(filterParam(ep_request_str('gzip')))") !== false
	&& strpos($adminSrc, '$gzip_input') === false);

/* ── 2. 用户端 cdn.checkIp 严格 IP/CIDR 校验 ── */

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/whitelist.api.php';

$GLOBALS['cig_apicalls'] = array();

function apicall($mod, $func, $args = array())
{
	$GLOBALS['cig_apicalls'][] = $mod . ':' . $func;

	if ($mod === 'whitelist' && $func === 'validateIp') {
		$api = new WhitelistAPI();
		return $api->validateIp(isset($args[0]) ? $args[0] : '');
	}

	return true;
}

require_once $web . '/vhost/control/cdn.ctl.php';

$cdn = new CdnControl();
$rm = new ReflectionMethod('CdnControl', 'checkIp');

if (PHP_VERSION_ID < 80100) {
	$rm->setAccessible(true);
}

$valid_ips = array(
	'1.2.3.4',
	'203.0.113.7/24',
	'0.0.0.0/0',
	'10.0.0.1/32',
	'2001:db8::1',
	'2001:db8::/64',
	'::1/128',
);
$valid_ok = true;

foreach ($valid_ips as $ip) {
	$GLOBALS['cig_apicalls'] = array();

	try {
		if ($rm->invoke($cdn, $ip) !== true) {
			$valid_ok = false;
		}
	}
	catch (Throwable $e) {
		$valid_ok = false;
	}
}

cig_check('checkIp 接受合法 IPv4/IPv6 与 CIDR（含 0.0.0.0/0）', $valid_ok);

$bad_ips = array(
	'1e9.2.3.4',
	'999.1.1.1',
	'1.2.3.4/33',
	'1.2.3.4/-1',
	'1.2.3.4/+1',
	'1.2.3.4/ 1',
	'1.2.3.4/abc',
	'1.2.3',
	'1.2.3.4.5',
	'1.2.3.4/24/1',
	'1.2.3.4;id',
	'1.2.3.4 5.6.7.8',
	'abc',
	'',
	'   ',
	'2001:db8::/129',
	'2001:db8::/-1',
	'256.0.0.1',
	'.1.2.3',
);
$bad_ok = true;

foreach ($bad_ips as $ip) {
	try {
		if ($rm->invoke($cdn, $ip) !== false) {
			$bad_ok = false;
			echo '  [bad accepted] ' . var_export($ip, true) . "\n";
		}
	}
	catch (Throwable $e) {
		$bad_ok = false;
	}
}

cig_check('checkIp 拒绝指数/越界/带符号/前缀越界/注入字符等非法值', $bad_ok);
cig_check('checkIp 非标量入参（数组/null）返回 false',
	$rm->invoke($cdn, array('1.2.3.4')) === false && $rm->invoke($cdn, null) === false);

$GLOBALS['cig_apicalls'] = array();
$rm->invoke($cdn, '1.2.3.4');
cig_check('checkIp 通过 whitelist.validateIp 统一校验口径',
	in_array('whitelist:validateIp', $GLOBALS['cig_apicalls'], true));

$cdnSrc = (string) @file_get_contents($web . '/vhost/control/cdn.ctl.php');
$posCheck = strpos($cdnSrc, 'if (!$this->checkIp($ip))');
$posAdd = $posCheck === false ? false : strpos($cdnSrc, '$access->addChain(DENY_BANIP_TABLE, $arr, $models)', $posCheck);

cig_check('cdn.ctl.checkIp 移除旧 is_numeric 逐段判定并复用白名单校验',
	strpos($cdnSrc, "apicall('whitelist', 'validateIp'") !== false
	&& strpos($cdnSrc, 'is_numeric($strs') === false
	&& strpos($cdnSrc, "explode('.', \$str)") === false);
cig_check('cdn.addBanip 先完成 checkIp 校验再写访问链',
	$posCheck !== false && $posAdd !== false && $posCheck < $posAdd);

printf("\nPHP config_input_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
