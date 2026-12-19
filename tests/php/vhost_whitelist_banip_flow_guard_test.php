<?php
/**
 * 第 109 轮：黑白名单 life_time 数组入参、只读页会话锁、流量/解析分页脏行回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t109_check($label, $actual, $expected = true)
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

$GLOBALS['t109_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t109_warnings'][] = $errstr;
	return true;
});

function t109_reset_warnings()
{
	$GLOBALS['t109_warnings'] = array();
}

function t109_no_warnings()
{
	return count($GLOBALS['t109_warnings']) === 0;
}

function t109_extract_block($src, $needle)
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

class T109ExitException extends Exception
{
}

function t109_exit($msg = '')
{
	throw new T109ExitException(is_string($msg) ? $msg : strval($msg));
}

function t109_run($fn)
{
	try {
		$ret = $fn();
		return array('ret' => $ret, 'exit' => null, 'error' => null);
	}
	catch (T109ExitException $e) {
		return array('ret' => null, 'exit' => $e->getMessage(), 'error' => null);
	}
	catch (Throwable $e) {
		return array('ret' => null, 'exit' => null, 'error' => get_class($e) . ':' . $e->getMessage());
	}
}

class T109Tpl
{
	public $vars = array();
	public $fetched = array();

	public function assign($key, $value)
	{
		$this->vars[$key] = $value;
	}

	public function fetch($tpl)
	{
		$this->fetched[] = $tpl;
		return 'TPL:' . $tpl;
	}

	public function display($tpl)
	{
		$this->fetched[] = $tpl;
		return 'TPL:' . $tpl;
	}
}

if (!defined('DENY_BANIP_TABLE')) {
	define('DENY_BANIP_TABLE', '!deny_vhost_ip');
}
if (!defined('DENY_BANURL_TABLE')) {
	define('DENY_BANURL_TABLE', '!deny_url');
}
if (!defined('ALLOW_BANIP_TABLE')) {
	define('ALLOW_BANIP_TABLE', '!ep_wl_ip');
}
if (!defined('ALLOW_BANURL_TABLE')) {
	define('ALLOW_BANURL_TABLE', '!ep_wl_url');
}
if (!defined('ALLOW_ACTION')) {
	define('ALLOW_ACTION', 'allow');
}
if (!defined('BEGIN')) {
	define('BEGIN', 'BEGIN');
}

function ep_request_str($key, $default = '', $src = null, $trim = true)
{
	$val = isset($_REQUEST[$key]) ? $_REQUEST[$key] : $default;

	if (!is_scalar($val)) {
		return $default;
	}

	return $trim ? trim(strval($val)) : strval($val);
}

function filterParam($param, $type = 'param')
{
	if ($param === null || is_array($param) || is_object($param)) {
		return '';
	}

	$param = trim(strval($param));

	if ($type === 'int') {
		return preg_match('/^-?[0-9]+$/', $param) ? $param : '';
	}

	if ($type === 'word') {
		return preg_match('/^[A-Za-z0-9_]+$/', $param) ? $param : '';
	}

	return preg_match('/[\x00-\x1F\x7F]/', $param) ? '' : $param;
}

function ep_session_release_lock()
{
	$GLOBALS['t109_lock_count'] = isset($GLOBALS['t109_lock_count']) ? $GLOBALS['t109_lock_count'] + 1 : 1;
	return true;
}

function getRole($role = '')
{
	return $role === 'vhost' ? 'tenant1' : '';
}

function audit($mod, $action, $target, $result, $extra = array())
{
}

$GLOBALS['t109_api_calls'] = array();
$GLOBALS['t109_apicall'] = null;

function apicall($mod, $func, $args = array())
{
	if (is_callable($GLOBALS['t109_apicall'])) {
		return call_user_func($GLOBALS['t109_apicall'], $mod, $func, $args);
	}

	return false;
}

class T109Access
{
	public $calls = array();

	public function addChain($table, $arr, $models = null)
	{
		$this->calls[] = array($table, $arr, $models);
		return true;
	}
}

/* ── 1. banip.ctl.php::addBanip ─────────────────────────────────── */
$banip_src = (string) @file_get_contents($web . '/vhost/control/banip.ctl.php');
$m_badd = t109_extract_block($banip_src, 'public function addBanip()');
$m_bcheck = t109_extract_block($banip_src, 'private function checkIp(');

if ($m_badd !== '' && $m_bcheck !== '') {
	$m_badd = str_replace('exit(', 't109_exit(', $m_badd);
	eval('class T109BanipProbe {
		public $access;
		public function __construct() { $this->access = new T109Access(); }
		public function require_post() {}
		' . $m_badd . '
		' . $m_bcheck . '
	}');
}

$GLOBALS['t109_apicall'] = function ($mod, $func, $args) {
	return true;
};

t109_reset_warnings();
$_REQUEST = array('ip' => '1.2.3.4', 'life_time' => array('bad'));
$bp = new T109BanipProbe();
$r = t109_run(function () use ($bp) { return $bp->addBanip(); });
t109_check('黑名单添加对数组 life_time 降级为永久（expire=0）',
	$r['error'] === null && $r['exit'] === '成功'
	&& count($bp->access->calls) === 1
	&& $bp->access->calls[0][1]['expire'] === 0
	&& $bp->access->calls[0][2]['acl_src']['ip'] === '1.2.3.4'
	&& t109_no_warnings());

t109_reset_warnings();
$_REQUEST = array('ip' => '1.2.3.4', 'life_time' => '5');
$r = t109_run(function () use ($bp) { return $bp->addBanip(); });
$expire = $bp->access->calls[1][1]['expire'];
t109_check('黑名单添加标量 life_time 正常计算过期时间',
	$r['error'] === null && $expire >= time() + 295 && $expire <= time() + 305
	&& t109_no_warnings());

$_REQUEST = array('ip' => 'bad-ip');
$r = t109_run(function () use ($bp) { return $bp->addBanip(); });
t109_check('黑名单添加非法 IP 维持拒绝',
	$r['error'] === null && strpos((string) $r['exit'], 'IP格式错误') !== false);

/* ── 2. whitelist.ctl.php::addBanip ─────────────────────────────── */
$wl_src = (string) @file_get_contents($web . '/vhost/control/whitelist.ctl.php');
$m_wadd = t109_extract_block($wl_src, 'public function addBanip()');

if ($m_wadd !== '') {
	$m_wadd = str_replace('exit(', 't109_exit(', $m_wadd);
	eval('class T109WhitelistProbe {
		public $access;
		public function __construct() { $this->access = new T109Access(); }
		public function require_post() {}
		public function ensureEnabled($t) { return true; }
		public function lastError() { return ""; }
		' . $m_wadd . '
	}');
}

$GLOBALS['t109_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'whitelist' && $func === 'validateIp') {
		return true;
	}
	return true;
};

t109_reset_warnings();
$_REQUEST = array('ip' => '10.0.0.1', 'life_time' => array('bad'));
$wp = new T109WhitelistProbe();
$r = t109_run(function () use ($wp) { return $wp->addBanip(); });
t109_check('白名单添加对数组 life_time 降级为永久（expire=0）',
	$r['error'] === null && $r['exit'] === '成功'
	&& count($wp->access->calls) === 1
	&& $wp->access->calls[0][1]['expire'] === 0
	&& $wp->access->calls[0][1]['action'] === 'allow'
	&& t109_no_warnings());

t109_reset_warnings();
$_REQUEST = array('ip' => '10.0.0.1', 'life_time' => '3');
$r = t109_run(function () use ($wp) { return $wp->addBanip(); });
$expire = $wp->access->calls[1][1]['expire'];
t109_check('白名单添加标量 life_time 正常计算过期时间',
	$r['error'] === null && $expire >= time() + 175 && $expire <= time() + 185
	&& t109_no_warnings());

/* ── 3. 只读页会话锁（banip/whitelist addTableFrom） ────────────── */
$m_bt = t109_extract_block($banip_src, 'public function addTableFrom()');
$m_wt = t109_extract_block($wl_src, 'public function addTableFrom()');
$rel_b = $m_bt !== '' ? strpos($m_bt, 'ep_session_release_lock()') : false;
$slow_b = $m_bt !== '' ? strpos($m_bt, "apicall('access', 'checkAccess'") : false;
$rel_w = $m_wt !== '' ? strpos($m_wt, 'ep_session_release_lock()') : false;
$slow_w = $m_wt !== '' ? strpos($m_wt, "apicall('access', 'checkAccess'") : false;
t109_check('黑名单/白名单只读页在访问链检查前释放会话锁',
	$rel_b !== false && $slow_b !== false && $rel_b < $slow_b
	&& $rel_w !== false && $slow_w !== false && $rel_w < $slow_w);

/* ── 4. admin/control/flow.ctl.php::flowSort ────────────────────── */
class flow
{
	public static $rows = array();

	public function __construct($db = '')
	{
	}

	public function getAll($table, $t, $count)
	{
		return self::$rows;
	}
}

$flow_src = (string) @file_get_contents($web . '/admin/control/flow.ctl.php');
$m_fsort = t109_extract_block($flow_src, 'public function flowSort()');

if ($m_fsort !== '') {
	eval('class T109FlowProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T109Tpl(); }
		' . $m_fsort . '
	}');
}

t109_reset_warnings();
flow::$rows = array(
	array('t' => '20260101', 'flow' => 10),
	'dirty-row',
	array('flow' => 20),
);
$_REQUEST = array('t' => 'day', 'count' => '25');
$fp = new T109FlowProbe();
$r = t109_run(function () use ($fp) { return $fp->flowSort(); });
$flows = isset($fp->_tpl->vars['flows']) ? $fp->_tpl->vars['flows'] : array();
t109_check('流量排行跳过非数组脏行且 date 仅取标量 t',
	$r['error'] === null && $r['ret'] === 'TPL:flow/sort.html'
	&& count($flows) === 2 && $fp->_tpl->vars['date'] === '20260101'
	&& t109_no_warnings());

flow::$rows = false;
$r = t109_run(function () use ($fp) { return $fp->flowSort(); });
t109_check('流量排行查询失败返回 false 时降级为空列表',
	$r['error'] === null && $fp->_tpl->vars['flows'] === array()
	&& $fp->_tpl->vars['date'] === '' && t109_no_warnings());

/* ── 5. admin/control/record.ctl.php::recordPageList ────────────── */
$record_src = (string) @file_get_contents($web . '/admin/control/record.ctl.php');
$m_rlist = t109_extract_block($record_src, 'public function recordPageList()');

if ($m_rlist !== '') {
	eval('class T109RecordProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T109Tpl(); }
		' . $m_rlist . '
	}');
}

$GLOBALS['t109_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'records' && $func === 'recordPageList') {
		return $GLOBALS['t109_record_rows'];
	}
	return false;
};

if (!function_exists('daocall')) {
	function daocall($mod, $func, $args = array())
	{
		if (is_callable($GLOBALS['t109_daocall'])) {
			return call_user_func($GLOBALS['t109_daocall'], $mod, $func, $args);
		}
		return false;
	}
}

t109_reset_warnings();
$GLOBALS['t109_record_rows'] = array(
	array('id' => 1, 'domain' => 'example.com', 'name' => '@'),
	'dirty-row',
	array('id' => 2, 'domain' => 'example.com', 'name' => 'www'),
);
$_REQUEST = array('page' => '1');
$rp = new T109RecordProbe();
$r = t109_run(function () use ($rp) { return $rp->recordPageList(); });
$list = isset($rp->_tpl->vars['list']) ? $rp->_tpl->vars['list'] : array();
t109_check('解析记录分页跳过非数组脏行并保留有效行',
	$r['error'] === null && $r['ret'] === 'TPL:record/pagelist.html'
	&& count($list) === 2 && $list[1]['id'] === 2 && t109_no_warnings());

$GLOBALS['t109_record_rows'] = false;
$r = t109_run(function () use ($rp) { return $rp->recordPageList(); });
t109_check('解析记录分页 DAO 返回 false 时降级为空数组',
	$r['error'] === null && $rp->_tpl->vars['list'] === array() && t109_no_warnings());

t109_check('源级接线：黑白名单 life_time 均走 ep_request_str',
	substr_count($banip_src, "intval(ep_request_str('life_time'))") === 1
	&& substr_count($wl_src, "intval(ep_request_str('life_time'))") === 1
	&& strpos($flow_src, '$clean_flows = array();') !== false
	&& strpos($record_src, '$clean_list = array();') !== false);

restore_error_handler();
printf("\nPHP vhost_whitelist_banip_flow_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
