<?php
/**
 * 第 110 轮：地区封禁数组 status/id、权限文案标量、抗 CC/CDN 只读页会话锁与 CDN 建表守卫回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t110_check($label, $actual, $expected = true)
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

$GLOBALS['t110_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t110_warnings'][] = $errstr;
	return true;
});

function t110_reset_warnings()
{
	$GLOBALS['t110_warnings'] = array();
}

function t110_no_warnings()
{
	return count($GLOBALS['t110_warnings']) === 0;
}

function t110_extract_block($src, $needle)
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

class T110ExitException extends Exception
{
}

class T110Tpl
{
	public $vars = array();
	public function assign($k, $v) { $this->vars[$k] = $v; }
	public function fetch($tpl) { return 'TPL:' . $tpl; }
}

class T110JsonException extends Exception
{
	public $data;

	public function __construct($data)
	{
		parent::__construct('');
		$this->data = $data;
	}
}

function t110_exit($msg = '')
{
	throw new T110ExitException(is_string($msg) ? $msg : strval($msg));
}

function t110_run($fn)
{
	try {
		$ret = $fn();
		return array('ret' => $ret, 'exit' => null, 'error' => null, 'json' => null);
	}
	catch (T110JsonException $e) {
		return array('ret' => null, 'exit' => null, 'error' => null, 'json' => $e->data);
	}
	catch (T110ExitException $e) {
		return array('ret' => null, 'exit' => $e->getMessage(), 'error' => null, 'json' => null);
	}
	catch (Throwable $e) {
		return array('ret' => null, 'exit' => null, 'error' => get_class($e) . ':' . $e->getMessage(), 'json' => null);
	}
}

function ep_request_str($key, $default = '', $src = null, $trim = true)
{
	$val = isset($_REQUEST[$key]) ? $_REQUEST[$key] : $default;

	if (!is_scalar($val)) {
		return $default;
	}

	return $trim ? trim(strval($val)) : strval($val);
}

function ep_session_release_lock()
{
	$GLOBALS['t110_lock_count'] = isset($GLOBALS['t110_lock_count']) ? $GLOBALS['t110_lock_count'] + 1 : 1;
	return true;
}

function getRole($role = '')
{
	return $role === 'vhost' ? 'tenant1' : '';
}

function audit($mod, $action, $target, $result, $extra = array())
{
}

$GLOBALS['t110_apicall'] = null;

function apicall($mod, $func, $args = array())
{
	if (is_callable($GLOBALS['t110_apicall'])) {
		return call_user_func($GLOBALS['t110_apicall'], $mod, $func, $args);
	}

	return false;
}

/* ── 1. vhost/control/geoip.ctl.php ─────────────────────────────── */
$geo_src = (string) @file_get_contents($web . '/vhost/control/geoip.ctl.php');
$m_switch = t110_extract_block($geo_src, 'public function switchGeo()');
$m_del = t110_extract_block($geo_src, 'public function delRegion()');
$m_reqgeo = t110_extract_block($geo_src, 'private function requireGeo()');

if ($m_switch !== '' && $m_del !== '' && $m_reqgeo !== '') {
	foreach (array('m_switch', 'm_del', 'm_reqgeo') as $v) {
		$$v = preg_replace('/(?<![A-Za-z_])exit\(/', 't110_exit(', $$v);
	}

	eval('class T110GeoProbe {
		public $access;
		public $_tpl;
		public function __construct() {
			$this->_tpl = new T110Tpl();
			$this->access = new T110GeoAccess();
		}
		public function require_post() {}
		public function requireGeo() {}
		public function modeParam() { return "deny"; }
		public function tableOf($mode) { return "!deny_geo"; }
		public function labelOf($mode) { return "封禁"; }
		public function status($refresh = false) { return array("available" => true); }
		public function hint($status) { return ""; }
		public function json_exit($arr) { throw new T110JsonException($arr); }
		' . $m_switch . '
		' . $m_del . '
	}');
}

eval('class T110GeoAccess {
	public $calls = array();
	public function findChain($t, $n) { return false; }
	public function addChain($t, $a, $m = null) { $this->calls[] = array("add", $t, $a); return true; }
	public function delChainByName($t, $n) { $this->calls[] = array("del", $t, $n); return true; }
	public function delChain($t, $id) { $this->calls[] = array("delid", $t, $id); return true; }
}');

t110_reset_warnings();
$_REQUEST = array('status' => array('1'), 'mode' => 'deny');
$gp = new T110GeoProbe();
$r = t110_run(function () use ($gp) { return $gp->switchGeo(); });
t110_check('地区封禁开关对数组 status 拒绝（不再 intval 成 1 误开启）',
	$r['error'] === null && is_array($r['json']) && $r['json']['code'] === 400
	&& count($gp->access->calls) === 0 && t110_no_warnings());

$_REQUEST = array('mode' => 'deny');
$r = t110_run(function () use ($gp) { return $gp->switchGeo(); });
t110_check('地区封禁开关缺省 status 维持参数错误',
	$r['error'] === null && is_array($r['json']) && $r['json']['code'] === 400);

t110_reset_warnings();
$_REQUEST = array('id' => array('5'), 'mode' => 'deny');
$gp2 = new T110GeoProbe();
$r = t110_run(function () use ($gp2) { return $gp2->delRegion(); });
t110_check('地区规则删除对数组 id 拒绝（不再 intval 成 1 误删首条）',
	$r['error'] === null && is_array($r['json']) && $r['json']['code'] === 400
	&& count($gp2->access->calls) === 0 && t110_no_warnings());

t110_reset_warnings();
$_REQUEST = array('id' => '0', 'mode' => 'deny');
$r = t110_run(function () use ($gp2) { return $gp2->delRegion(); });
t110_check('地区规则删除标量 id 正常下发访问链删除',
	$r['error'] === null && is_array($r['json']) && $r['json']['code'] === 200
	&& count($gp2->access->calls) === 1 && $gp2->access->calls[0][2] === 0
	&& t110_no_warnings());

$GLOBALS['t110_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'access' && $func === 'checkAccess') {
		return array('bad-permission');
	}
	return false;
};

if ($m_reqgeo !== '') {
	$m_reqgeo = str_replace('private function requireGeo(', 'public function requireGeo(', $m_reqgeo);
	eval('class T110ReqGeoProbe {
		public function json_exit($arr) { throw new T110JsonException($arr); }
		' . $m_reqgeo . '
	}');
}

t110_reset_warnings();
$rg = new T110ReqGeoProbe();
$r = t110_run(function () use ($rg) { return $rg->requireGeo(); });
t110_check('地区权限拒绝对数组权限结果安全归为空文案并返回 403',
	$r['error'] === null && is_array($r['json']) && $r['json']['code'] === 403
	&& $r['json']['msg'] === '' && t110_no_warnings());

$m_gshow = t110_extract_block($geo_src, 'public function show()');
$rel_g = $m_gshow !== '' ? strpos($m_gshow, 'ep_session_release_lock()') : false;
$slow_g = $m_gshow !== '' ? strpos($m_gshow, "apicall('access', 'checkAccess'") : false;
t110_check('地区封禁只读页在 WHM/探测前释放会话锁',
	$rel_g !== false && $slow_g !== false && $rel_g < $slow_g);

/* ── 2. vhost/control/anticc.ctl.php ────────────────────────────── */
$anticc_src = (string) @file_get_contents($web . '/vhost/control/anticc.ctl.php');
$m_afrom = t110_extract_block($anticc_src, 'public function anticcFrom()');
$rel_a = $m_afrom !== '' ? strpos($m_afrom, 'ep_session_release_lock()') : false;
$slow_a = $m_afrom !== '' ? strpos($m_afrom, '$this->anticcAddTable()') : false;
t110_check('抗 CC 只读页在建表/读链前释放会话锁',
	$rel_a !== false && $slow_a !== false && $rel_a < $slow_a);

/* ── 3. vhost/control/cdn.ctl.php ───────────────────────────────── */
$cdn_src = (string) @file_get_contents($web . '/vhost/control/cdn.ctl.php');
$m_cfrom = t110_extract_block($cdn_src, 'public function addTableFrom()');
$rel_c = $m_cfrom !== '' ? strpos($m_cfrom, 'ep_session_release_lock()') : false;
$slow_c = $m_cfrom !== '' ? strpos($m_cfrom, '$this->addTable(DENY_BANIP_TABLE)') : false;
t110_check('CDN 封禁只读页在建表/读链前释放会话锁',
	$rel_c !== false && $slow_c !== false && $rel_c < $slow_c);

class Access
{
	public static $tables = null;
	public static $addCalls = array();

	public function __construct($vh = null)
	{
	}

	public function listTable()
	{
		return self::$tables;
	}

	public function addTable($table)
	{
		self::$addCalls[] = $table;
		return true;
	}
}

$m_caddtable = t110_extract_block($cdn_src, 'private function addTable(');

if ($m_caddtable !== '') {
	$m_caddtable = str_replace('private function addTable(', 'public function addTable(', $m_caddtable);
	$m_caddtable = str_replace('exit(', 't110_exit(', $m_caddtable);
	eval('class T110CdnTableProbe { ' . $m_caddtable . ' }');
}

t110_reset_warnings();
Access::$tables = false;
Access::$addCalls = array();
$ct = new T110CdnTableProbe();
$r = t110_run(function () use ($ct) { return $ct->addTable('!cdn'); });
t110_check('CDN 建表对 listTable 非数组结果安全降级并补建',
	$r['error'] === null && $r['ret'] === true
	&& Access::$addCalls === array('!cdn') && t110_no_warnings());

t110_reset_warnings();
Access::$tables = array(new SimpleXMLElement('<t>!cdn</t>'));
Access::$addCalls = array();
$r = t110_run(function () use ($ct) { return $ct->addTable('!cdn'); });
t110_check('CDN 建表按字符串比对 SimpleXMLElement 节点避免重复建表',
	$r['error'] === null && $r['ret'] === true
	&& Access::$addCalls === array() && t110_no_warnings());

restore_error_handler();
printf("\nPHP vhost_geoip_anticc_cdn_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
