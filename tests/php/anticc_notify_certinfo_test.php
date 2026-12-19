<?php
/**
 * 防 CC 白名单 XML 注入收口、通知渠道校验返回兜底与证书信息读取边界回归。
 *
 * 1) anticc.ctl.php：
 *    - whiteip 原实现仅判断含 '.' 就拼进 acl_srcs 的 v 元素文本（kangle 对
 *      acl_srcs/acl_file_ext 的 v 不转义 < > &），可闭合节点注入代理链；
 *      IPv6 还会因无 '.' 被静默丢弃。现严格校验 IP/CIDR/起止段/IPv4 通配并限
 *      100 条、最多 200 行；
 *    - whiteurl 限制单条 2048 字节、最多 200 条，拒绝控制字符与 ]]>；
 *    - request/second 负数归一为 0；
 *    - anticcCheckOn 非法 status 返回参数错误，不再空转报成功。
 * 2) notify.ctl.php add()：validate 返回 false/缺键时不再直接读 ['ok'] 告警，
 *    校验通过但缺 cfg 时回退本地归一配置。
 * 3) certinfo.api.php：parse 拒绝超过 2MiB 输入与畸形 SAN 扩展；readFile 基于
 *    realpath(doc_root) 做越界校验并限制文件大小与可读性；flatten 跳过非标量。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!function_exists('needRole')) {
	function needRole($role)
	{
	}
}
if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}
if (!function_exists('getRole')) {
	function getRole($role)
	{
		return 'tenant-a';
	}
}
if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		return true;
	}
}
if (!function_exists('ep_request_str')) {
	function ep_request_str($key, $default = '', $x = null, $trim = true)
	{
		if (!isset($_REQUEST[$key]) || !is_scalar($_REQUEST[$key])) {
			return $default;
		}

		return $trim ? trim(strval($_REQUEST[$key])) : strval($_REQUEST[$key]);
	}
}

$GLOBALS['acn_api_handler'] = null;
$GLOBALS['acn_dao_handler'] = null;
$GLOBALS['acn_dao_calls'] = array();
$GLOBALS['acn_audit'] = array();

if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		if (is_callable($GLOBALS['acn_api_handler'])) {
			$r = call_user_func($GLOBALS['acn_api_handler'], $module, $method, $args);
			if ($r !== '__ACN_FALLBACK__') {
				return $r;
			}
		}
		if ($module === 'access' && $method === 'checkAccess') {
			return true;
		}
		if ($module === 'vhost' && $method === 'updateVhostSyncseq') {
			return true;
		}
		return false;
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$GLOBALS['acn_dao_calls'][] = $module . '.' . $method;
		if (is_callable($GLOBALS['acn_dao_handler'])) {
			$r = call_user_func($GLOBALS['acn_dao_handler'], $module, $method, $args);
			if ($r !== '__ACN_FALLBACK__') {
				return $r;
			}
		}
		return false;
	}
}
if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
		$GLOBALS['acn_audit'][] = array($module, $action, $target, $result, $detail);
	}
}

if (!class_exists('Control')) {
	class AcnTpl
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
	class Control
	{
		public $_tpl;

		public function __construct()
		{
			$this->_tpl = new AcnTpl();
		}

		public function require_post()
		{
		}
	}
}

$pass = 0;
$fail = 0;
function acn_check($label, $actual, $expected = true)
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

function acn_extract($src, $needle)
{
	$start = strpos($src, $needle);

	if ($start === false) {
		return '';
	}

	$open = strpos($src, '{', $start);

	if ($open === false) {
		return '';
	}

	$depth = 0;
	$len = strlen($src);

	for ($i = $open; $i < $len; ++$i) {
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

function acn_rmrf($dir)
{
	if (!is_dir($dir)) {
		return;
	}

	$items = scandir($dir);

	if (!is_array($items)) {
		return;
	}

	foreach ($items as $f) {
		if ($f === '.' || $f === '..') {
			continue;
		}

		$p = $dir . '/' . $f;

		if (is_link($p) || is_file($p)) {
			@unlink($p);
		}
		else {
			acn_rmrf($p);
		}
	}

	@rmdir($dir);
}

/* ── 1. anticc.ctl.php 白名单/开关 ──────────────────────────────────── */
class AcnExit extends Exception
{
}
function acn_exit($msg = '')
{
	throw new AcnExit(is_scalar($msg) ? strval($msg) : '');
}

class AcnAccess
{
	public $find = false;
	public $added = array();
	public $deleted = array();

	public function findChain($table, $name)
	{
		return $this->find ? new stdClass() : false;
	}

	public function delChainByName($table, $name)
	{
		$this->deleted[] = array($table, $name);
		return true;
	}

	public function addChain($table, $arr, $models = null)
	{
		$this->added[] = array($table, $arr, $models);
		return true;
	}
}

$anticc_src = (string) @file_get_contents($web . '/vhost/control/anticc.ctl.php');
$m_add = acn_extract($anticc_src, 'public function anticcAdd(');
$m_mode = acn_extract($anticc_src, 'private function anticc_mode(');
$m_norm = acn_extract($anticc_src, 'private function normalizeWhiteIps(');
$m_valid = acn_extract($anticc_src, 'private function validWhiteIpEntry(');
$m_check = acn_extract($anticc_src, 'public function anticcCheckOn(');

acn_check('anticc 关键方法可提取', $m_add !== '' && $m_mode !== '' && $m_norm !== ''
	&& $m_valid !== '' && $m_check !== '');

if (!defined('BEGIN')) {
	define('BEGIN', 'BEGIN');
}
if (!defined('TABLENAME')) {
	define('TABLENAME', '!anticc');
}
if (!defined('ACTION')) {
	define('ACTION', 'table:!anticc');
}

if ($m_add !== '' && $m_mode !== '' && $m_norm !== '' && $m_valid !== '' && $m_check !== '') {
	$eval_src = '';
	foreach (array($m_add, $m_mode, $m_norm, $m_valid, $m_check) as $one) {
		$eval_src .= ' ' . str_replace('exit(', 'acn_exit(', $one);
	}

	eval('class AcnAnticcProbe { private $access; public function __construct($access) { $this->access = $access; } public function require_post() {} ' . $eval_src . ' }');
}

function acn_anticc_run($method, $req, $find = false)
{
	$acc = new AcnAccess();
	$acc->find = $find;
	$probe = new AcnAnticcProbe($acc);
	$_REQUEST = $req;
	$msg = '__NO_EXIT__';

	try {
		call_user_func(array($probe, $method));
	}
	catch (AcnExit $e) {
		$msg = $e->getMessage();
	}

	return array($msg, $acc);
}

$base_req = array('mode' => 'redirect', 'request' => '100', 'second' => '10',
	'whiteip' => '', 'whiteurl' => '', 'whiteext' => '');

$inj = "1.2.3.4</acl_srcs></chain><chain action='proxy' name='ep-injected'>"
	. "<mark_multi_server proto='http' nodes='127.0.0.1:39093:0:1'></mark_multi_server></chain><chain action='continue'>";
list($msg, $acc) = acn_anticc_run('anticcAdd', array_merge($base_req, array('whiteip' => $inj)), true);
acn_check('anticcAdd 拒绝白名单 IP 中的 XML/代理链注入且不删旧链',
	strpos($msg, '白名单IP格式不合法') !== false
	&& count($acc->added) === 0 && count($acc->deleted) === 0);

list($msg, $acc) = acn_anticc_run('anticcAdd', array_merge($base_req, array(
	'whiteip' => "1.2.3.4\n\n2001:db8::1 | 10.0.0.0/8\n127.0.0.1-127.0.0.255\n192.168.*.*\n1.2.3.4",
)));
$models = isset($acc->added[0][2]) ? $acc->added[0][2] : array();
acn_check('anticcAdd 支持 IPv4/IPv6/CIDR/起止段/通配并去重',
	$msg === '成功' && isset($models['acl_srcs'])
	&& $models['acl_srcs']['v'] === '1.2.3.4|2001:db8::1|10.0.0.0/8|127.0.0.1-127.0.0.255|192.168.*.*');

$bad_ips = array(
	'10.0.0.0/33',
	'2001:db8::/129',
	'10.0.0.9-10.0.0.1',
	'1.2.3.4-::1',
	'999.1.1.1',
	'1.2.3.4</acl_srcs>',
	'localhost',
	implode("\n", array_fill(0, 101, '10.0.0.1')),
);
$all_rejected = true;
foreach ($bad_ips as $bad_ip) {
	if ($bad_ip === implode("\n", array_fill(0, 101, '10.0.0.1'))) {
		// 101 个重复行在去重前按行数上限拒绝
		$payload = array();
		for ($i = 0; $i < 101; ++$i) {
			$payload[] = '10.0.0.' . $i;
		}
		$bad_ip = implode("\n", $payload);
	}

	list($m, $a) = acn_anticc_run('anticcAdd', array_merge($base_req, array('whiteip' => $bad_ip)), true);

	if (strpos($m, '白名单IP格式不合法') === false || count($a->added) !== 0 || count($a->deleted) !== 0) {
		$all_rejected = false;
	}
}
acn_check('anticcAdd 拒绝非法 CIDR/倒序段/跨族段/越界段/超 100 条', $all_rejected);

list($msg, $acc) = acn_anticc_run('anticcAdd', array_merge($base_req, array(
	'whiteurl' => "/static/\n^/assets/.*\\.js\$",
	'whiteip' => '127.0.0.1',
	'request' => '-5', 'second' => '-10',
)));
$models = isset($acc->added[0][2]) ? $acc->added[0][2] : array();
acn_check('anticcAdd 正常 URL 规则生效，负 request/second 归一为 0',
	$msg === '成功' && isset($models['acl_url#0'], $models['acl_url#1'], $models['mark_anti_cc'])
	&& $models['acl_url#0']['url'] === '/static/'
	&& $models['acl_url#1']['url'] === '^/assets/.*\\.js$'
	&& $models['mark_anti_cc']['request'] === 0 && $models['mark_anti_cc']['second'] === 0
	&& isset($models['acl_srcs']) && $models['acl_srcs']['v'] === '127.0.0.1');

$url_inj = "/x]]></acl_url></chain><chain action='proxy'><mark_multi_server nodes='127.0.0.1:1:0:1'></mark_multi_server></chain><chain action='continue'><acl_url><![CDATA[/";
list($msg, $acc) = acn_anticc_run('anticcAdd', array_merge($base_req, array('whiteurl' => $url_inj)), true);
acn_check('anticcAdd 拒绝 whiteurl 中的 CDATA 终止符注入',
	strpos($msg, '非法字符或终止符') !== false && count($acc->added) === 0 && count($acc->deleted) === 0);

list($msg, $acc) = acn_anticc_run('anticcAdd', array_merge($base_req, array('whiteurl' => str_repeat('a', 2049))));
acn_check('anticcAdd 拒绝超长 whiteurl', strpos($msg, '过长') !== false && count($acc->added) === 0);

$many_urls = array();
for ($i = 0; $i < 201; ++$i) {
	$many_urls[] = '/u' . $i;
}
list($msg, $acc) = acn_anticc_run('anticcAdd', array_merge($base_req, array('whiteurl' => implode("\n", $many_urls))));
acn_check('anticcAdd 拒绝超过 200 条 whiteurl', strpos($msg, '数量过多') !== false && count($acc->added) === 0);

list($msg, $acc) = acn_anticc_run('anticcAdd', array_merge($base_req, array('whiteurl' => "/ok\x01x")));
acn_check('anticcAdd 拒绝 whiteurl 控制字符', strpos($msg, '非法字符或终止符') !== false && count($acc->added) === 0);

list($msg, $acc) = acn_anticc_run('anticcCheckOn', array('status' => '1'));
acn_check('anticcCheckOn status=1 挂载 BEGIN 链', $msg === '成功' && count($acc->added) === 1
	&& $acc->added[0][0] === BEGIN && $acc->added[0][1]['action'] === ACTION);

list($msg, $acc) = acn_anticc_run('anticcCheckOn', array('status' => '9'), true);
acn_check('anticcCheckOn 非法 status 返回参数错误且不操作链',
	$msg === '参数错误' && count($acc->added) === 0 && count($acc->deleted) === 0);

/* ── 2. notify.ctl.php add() 校验返回兜底 ───────────────────────────── */
require_once $web . '/admin/control/notify.ctl.php';
$notify_ctl = new NotifyControl();

$notify_req = array(
	'name' => 'hook1',
	'type' => 'webhook',
	'enabled' => '1',
	'remark' => '',
	'hook_url' => 'https://hooks.example/x',
	'hook_method' => 'POST',
	'hook_body_type' => 'json',
	'timeout' => '10',
);

$GLOBALS['acn_dao_calls'] = array();
$GLOBALS['acn_dao_handler'] = function ($module, $method, $args) {
	if ($module === 'notifychannel' && $method === 'ensureTable') {
		return true;
	}
	return '__ACN_FALLBACK__';
};
$GLOBALS['acn_api_handler'] = function ($module, $method, $args) {
	if ($module === 'notify' && $method === 'validate') {
		return false;
	}
	return '__ACN_FALLBACK__';
};
$_REQUEST = $notify_req;
$out = $notify_ctl->add();
$err = isset($notify_ctl->_tpl->vars['err']) ? strval($notify_ctl->_tpl->vars['err']) : '';
acn_check('notify add 对 validate 返回 false 输出校验服务不可用且不写库',
	$out === 'TPL:notify/from.html' && strpos($err, '校验服务不可用') !== false
	&& !in_array('notifychannel.add', $GLOBALS['acn_dao_calls'], true)
	&& !in_array('notifychannel.updateChannel', $GLOBALS['acn_dao_calls'], true));

$GLOBALS['acn_dao_calls'] = array();
$GLOBALS['acn_api_handler'] = function ($module, $method, $args) {
	if ($module === 'notify' && $method === 'validate') {
		return array('ok' => false, 'msg' => '配置非法');
	}
	return '__ACN_FALLBACK__';
};
$out = $notify_ctl->add();
$err = isset($notify_ctl->_tpl->vars['err']) ? strval($notify_ctl->_tpl->vars['err']) : '';
acn_check('notify add 透传 validate 失败文案', $out === 'TPL:notify/from.html' && $err === '配置非法');

$GLOBALS['acn_added_row'] = null;
$GLOBALS['acn_updated_row'] = null;
$GLOBALS['acn_dao_handler'] = function ($module, $method, $args) {
	if ($module !== 'notifychannel') {
		return '__ACN_FALLBACK__';
	}
	if ($method === 'ensureTable') {
		return true;
	}
	if ($method === 'getByName') {
		return false;
	}
	if ($method === 'add') {
		$GLOBALS['acn_added_row'] = isset($args[0]) ? $args[0] : null;
		return 7;
	}
	if ($method === 'pageList') {
		return array();
	}
	return '__ACN_FALLBACK__';
};
$GLOBALS['acn_api_handler'] = function ($module, $method, $args) {
	if ($module === 'notify' && $method === 'validate') {
		return array('ok' => true, 'cfg' => array('url' => 'https://validated.example/hook', 'method' => 'POST',
			'body_type' => 'json', 'body_template' => '', 'headers' => array(), 'sign_key' => 'k', 'timeout' => 10));
	}
	return '__ACN_FALLBACK__';
};
$_REQUEST = $notify_req;
$out = $notify_ctl->add();
$row = $GLOBALS['acn_added_row'];
$cfg = is_array($row) ? json_decode($row['config'], true) : null;
acn_check('notify add 使用 validate 规范化后的 cfg 落库',
	$out === 'TPL:notify/list.html' && is_array($row)
	&& is_array($cfg) && $cfg['url'] === 'https://validated.example/hook' && $cfg['sign_key'] === 'k');

$GLOBALS['acn_dao_handler'] = function ($module, $method, $args) {
	if ($module !== 'notifychannel') {
		return '__ACN_FALLBACK__';
	}
	if ($method === 'ensureTable') {
		return true;
	}
	if ($method === 'get' && isset($args[0]) && intval($args[0]) === 3) {
		return array('id' => 3, 'type' => 'webhook', 'config' => '{}');
	}
	if ($method === 'getByName') {
		return array('id' => 3);
	}
	if ($method === 'updateChannel') {
		$GLOBALS['acn_updated_row'] = isset($args[1]) ? $args[1] : null;
		return true;
	}
	if ($method === 'pageList') {
		return array();
	}
	return '__ACN_FALLBACK__';
};
$GLOBALS['acn_api_handler'] = function ($module, $method, $args) {
	if ($module === 'notify' && $method === 'validate') {
		return array('ok' => true);
	}
	if ($module === 'notify' && $method === 'secretKeys') {
		return array('sign_key');
	}
	if ($module === 'notify' && $method === 'decodeConfig') {
		return array();
	}
	return '__ACN_FALLBACK__';
};
$edit_req = $notify_req;
$edit_req['id'] = '3';
$edit_req['hook_sign_key'] = 'secret-sign';
$_REQUEST = $edit_req;
$out = $notify_ctl->add();
$row = $GLOBALS['acn_updated_row'];
$cfg = is_array($row) ? json_decode($row['config'], true) : null;
acn_check('notify add 校验成功但缺 cfg 时回退本地归一配置',
	$out === 'TPL:notify/list.html' && is_array($row)
	&& is_array($cfg) && $cfg['url'] === 'https://hooks.example/x' && $cfg['sign_key'] === 'secret-sign');

/* ── 3. certinfo.api.php 解析/读取边界 ──────────────────────────────── */
require_once $web . '/framework/api.php';
require_once $web . '/framework/api/certinfo.api.php';

$ci = new CertinfoAPI();

acn_check('certinfo domainMatches 通配/大小写/后缀伪装语义正确',
	$ci->domainMatches('*.example.com', 'a.example.com') === true
	&& $ci->domainMatches('*.example.com', 'example.com') === false
	&& $ci->domainMatches('*.example.com', 'a.b.example.com') === false
	&& $ci->domainMatches('EXAMPLE.COM', 'example.com.') === true
	&& $ci->domainMatches('example.com', 'evil-example.com') === false);

$t = sys_get_temp_dir() . '/acn_' . getmypid() . '_' . mt_rand(1000, 9999);
@mkdir($t . '/doc', 0700, true);
@mkdir($t . '/outside', 0700, true);
file_put_contents($t . '/doc/ssl.crt', 'CERT-DATA');
file_put_contents($t . '/outside/secret.crt', 'SECRET');
@symlink($t . '/outside/secret.crt', $t . '/doc/link.crt');
$big = $t . '/doc/big.crt';
$fp = @fopen($big, 'wb');

if ($fp) {
	@ftruncate($fp, 1024001);
	@fclose($fp);
}

$r_ok = $ci->readFile($t . '/doc', 'ssl.crt');
$r_link = $ci->readFile($t . '/doc', 'link.crt');
$r_trav = $ci->readFile($t . '/doc', '../outside/secret.crt');
$r_sub = $ci->readFile($t . '/doc', 'sub/ssl.crt');
$r_big = $ci->readFile($t . '/doc', 'big.crt');
$r_miss = $ci->readFile($t . '/doc', 'none.crt');
$r_noroot = $ci->readFile($t . '/nodoc', 'ssl.crt');

acn_check('certinfo readFile 正常读取且拒绝软链/穿越/超大/缺失/无效根',
	$r_ok === 'CERT-DATA' && $r_link === '' && $r_trav === '' && $r_sub === ''
	&& $r_big === '' && $r_miss === '' && $r_noroot === '');

$bad_parse = $ci->parse(array('x'));
$bad_empty = $ci->parse('');
$bad_nul = $ci->parse("-----BEGIN CERTIFICATE-----\0-----END CERTIFICATE-----");
$bad_big = $ci->parse(str_repeat('A', 2097153));
$bad_garbage = $ci->parse("-----BEGIN CERTIFICATE-----\nnot-base64\n-----END CERTIFICATE-----");
acn_check('certinfo parse 拒绝非字符串/空/NUL/超大/畸形证书',
	$bad_parse === false && $bad_empty === false && $bad_nul === false
	&& $bad_big === false && $bad_garbage === false);

$pem = "-----BEGIN CERTIFICATE-----\n"
	. "MIIDazCCAlOgAwIBAgIUK9lKnmM5k+FGL+cBPul3p78o64QwDQYJKoZIhvcNAQEL\n"
	. "BQAwLjEWMBQGA1UECgwNTmV4dFBhbmVsVGVzdDEUMBIGA1UEAwwLZXhhbXBsZS5j\n"
	. "b20wHhcNMjYxMjE5MTM0NzE1WhcNMzYxMjE2MTM0NzE1WjAuMRYwFAYDVQQKDA1O\n"
	. "ZXh0UGFuZWxUZXN0MRQwEgYDVQQDDAtleGFtcGxlLmNvbTCCASIwDQYJKoZIhvcN\n"
	. "AQEBBQADggEPADCCAQoCggEBAKCGUJ5Nw51jQxcBdOQAIzQ1hUNaEo45UBigpdwX\n"
	. "1yPSqzqGSTiB8ABO6mZiGBlwXIXCnT6p59x1qZhm5KCzTaC4/lRn3g5pgJgYMOlD\n"
	. "bd8SsheXyGhtZOi0Y9Hf3g70zP050xGblLqCoPI7l5e0CaJ+vQlTcRw/GCE2NXUt\n"
	. "YyAgzpfwnnl6g7a3iuycCTL4Tv3auBMQHjetpSbMKw8ysxLyU7C3kM6HEJpU4S6s\n"
	. "jDDtoDmAbFnLTMwySewIS8/ALvWnwMHHIiqRZHhcHXbGyA9AZBaRI1pg+ckpUHG0\n"
	. "/7f+NGyuJrWyeVt6ZiO9HHMX/LvHsj+BuHVuaSQEnHa12jcCAwEAAaOBgDB+MB0G\n"
	. "A1UdDgQWBBTnp0U/OHqAqIFFQGzI0eSioPPx9DAfBgNVHSMEGDAWgBTnp0U/OHqA\n"
	. "qIFFQGzI0eSioPPx9DAPBgNVHRMBAf8EBTADAQH/MCsGA1UdEQQkMCKCC2V4YW1w\n"
	. "bGUuY29tgg0qLmV4YW1wbGUuY29thwTAAAIKMA0GCSqGSIb3DQEBCwUAA4IBAQAd\n"
	. "jEJpDYB9sSm2h/G654u0T1wVGRIYcYDHLCM84abNgAD5mYPLjQn6tYB9/pttJIX4\n"
	. "KhmXLcPOQMzVq8svQrR4/1nPCQGfUIK/F1JkhO1KKsA4bCb4bXGMDHkFY0Et4Jkd\n"
	. "6SRlYpcWn+zzVNfU+JM75SIF0P4M3AUU4gNo4DEiHIdURISat4DG+YESMXg70n17\n"
	. "AqJ3X+m2RSXqGqrgRVMeJEOzaW0uBXKNpRqJ9hOKESkYToxubLHhBNQxZ/pB3ebT\n"
	. "NLmJ4WWKKw5WNtDlBdAFvjiTOBUoDi4emi2ljwuRFgQpbjDG5krIS5to6pc9HwjY\n"
	. "NAr8aFdXvbO5sfjtcOGd\n"
	. "-----END CERTIFICATE-----\n";

$info = $ci->parse($pem, 'www.example.com', 1800000000);
acn_check('certinfo parse 解析品牌/CN/SAN/域名匹配/密钥位数',
	is_array($info) && $info['brand'] === 'NextPanelTest'
	&& $info['subject_cn'] === 'example.com'
	&& in_array('example.com', $info['sans'], true)
	&& in_array('*.example.com', $info['sans'], true)
	&& in_array('192.0.2.10', $info['sans'], true)
	&& $info['domain_mismatch'] === false
	&& $info['key_bits'] === 2048 && $info['serial'] !== '' && $info['sig_alg'] !== '');

$info_bad_domain = $ci->parse($pem, 'example.org', 1800000000);
acn_check('certinfo parse 不匹配域名置 domain_mismatch', is_array($info_bad_domain) && $info_bad_domain['domain_mismatch'] === true);

$early = $ci->parse($pem, null, $info['not_before'] - 1);
$late = $ci->parse($pem, null, $info['not_after'] + 1);
acn_check('certinfo parse 生效前/过期时间判定正确',
	is_array($early) && $early['not_yet_valid'] === true && $early['expired'] === false
	&& is_array($late) && $late['expired'] === true && $late['days_left'] < 0);

$m_flatten = new ReflectionMethod('CertinfoAPI', 'flatten');

if (PHP_VERSION_ID < 80100) {
	$m_flatten->setAccessible(true);
}

$flat = $m_flatten->invoke($ci, array('A', array('nested'), 'B'));
acn_check('certinfo flatten 拼接多值并跳过嵌套非标量', $flat === 'A / B');
acn_check('certinfo domainMatches 支持 punycode 通配',
	$ci->domainMatches('*.xn--fiq228c.com', 'a.xn--fiq228c.com') === true);

acn_rmrf($t);

printf("\nPHP anticc_notify_certinfo_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
