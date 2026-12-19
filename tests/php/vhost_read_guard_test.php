<?php
/**
 * 第 103 轮：缓存清理脏域名行、连接信息失败语义、跳转配置输入边界与只读页会话锁释放回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t103_check($label, $actual, $expected = true)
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

$GLOBALS['t103_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t103_warnings'][] = $errstr;
	return true;
});

function t103_reset_warnings()
{
	$GLOBALS['t103_warnings'] = array();
}

function t103_no_warnings()
{
	return count($GLOBALS['t103_warnings']) === 0;
}

function t103_extract_block($src, $needle)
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

class T103ExitException extends Exception
{
}

function t103_exit($msg = '')
{
	throw new T103ExitException(strval($msg));
}

function t103_run($fn)
{
	try {
		$fn();
		return array('exit' => null, 'error' => null);
	}
	catch (T103ExitException $e) {
		return array('exit' => $e->getMessage(), 'error' => null);
	}
	catch (Throwable $e) {
		return array('exit' => null, 'error' => get_class($e) . ':' . $e->getMessage());
	}
}

class T103Tpl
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
}

class T103Result
{
	private $data;

	public function __construct($data)
	{
		$this->data = $data;
	}

	public function get($key, $index = 0)
	{
		if (!is_array($this->data) || !array_key_exists($key, $this->data)) {
			return false;
		}

		$value = $this->data[$key];
		return is_scalar($value) || is_array($value) ? $value : false;
	}
}

class T103Whm
{
	public $result;

	public function __construct($result)
	{
		$this->result = $result;
	}

	public function call($call)
	{
		return $this->result;
	}
}

class WhmCall
{
	public $params = array();

	public function __construct($mod = '', $func = '')
	{
	}

	public function addParam($key, $value)
	{
		$this->params[$key] = $value;
	}
}

class T103Access
{
	public $calls = array();

	public function addChain($table, $arr, $models = null)
	{
		$this->calls[] = array('table' => $table, 'arr' => $arr, 'models' => $models);
		return !empty($GLOBALS['t103_addchain_ret']);
	}
}

if (!function_exists('getRole')) {
	function getRole($role = '')
	{
		return 'tenant1';
	}
}

if (!function_exists('setLastError')) {
	function setLastError($msg)
	{
		$GLOBALS['t103_last_error'] = $msg;
	}
}

if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['t103_lock_count'] = isset($GLOBALS['t103_lock_count']) ? $GLOBALS['t103_lock_count'] + 1 : 1;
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

if (!function_exists('ep_strip_html_chars')) {
	function ep_strip_html_chars($v)
	{
		if (!is_scalar($v)) {
			return '';
		}

		return preg_replace('/[<>"\'`\\\\\x00-\x1F\x7F]/', '', strval($v));
	}
}

if (!function_exists('checkDomain')) {
	function checkDomain($domain)
	{
		if (!is_string($domain) || $domain === '' || !preg_match('/^[-a-z0-9_*.]{2,512}$/i', $domain)) {
			return false;
		}

		if (stripos($domain, '.') === false || substr($domain, -1) === '.' || substr($domain, 0, 1) === '.'
			|| substr_count($domain, '*') > 1) {
			return false;
		}

		if (strpos($domain, '*') !== false && strncmp($domain, '*.', 2) !== 0) {
			return false;
		}

		return true;
	}
}

$GLOBALS['t103_domain_rows'] = array();
$GLOBALS['t103_clean_ret'] = false;
$GLOBALS['t103_check_access'] = true;
$GLOBALS['t103_whm'] = null;
$GLOBALS['t103_addchain_ret'] = true;
$GLOBALS['t103_last_error'] = '';
$GLOBALS['t103_sync_calls'] = 0;

function daocall($mod, $func, $args = array())
{
	if ($mod === 'vhostinfo' && $func === 'getDomain') {
		return $GLOBALS['t103_domain_rows'];
	}

	return false;
}

function apicall($mod, $func, $args = array())
{
	if ($mod === 'vhost' && $func === 'cleanCache') {
		return $GLOBALS['t103_clean_ret'];
	}

	if ($mod === 'access' && $func === 'checkAccess') {
		return $GLOBALS['t103_check_access'];
	}

	if ($mod === 'nodes' && $func === 'makeWhm') {
		return $GLOBALS['t103_whm'];
	}

	if ($mod === 'vhost' && $func === 'updateVhostSyncseq') {
		$GLOBALS['t103_sync_calls'] = $GLOBALS['t103_sync_calls'] + 1;
		return true;
	}

	return false;
}

if (!defined('TABLENAME')) {
	define('TABLENAME', '!rewrite');
}

/* ── 1. vhost/control/cacheclean.ctl.php ─────────────────────────── */
$cacheclean_src = (string) @file_get_contents($web . '/vhost/control/cacheclean.ctl.php');
$m_from = t103_extract_block($cacheclean_src, 'public function cachecleanFrom()');
$m_clean = t103_extract_block($cacheclean_src, 'public function cacheclean()');

if ($m_from !== '' && $m_clean !== '') {
	$m_clean = str_replace('exit(', 't103_exit(', $m_clean);
	eval('class T103CachecleanProbe {
		public $posted = false;
		public $_tpl;
		public function __construct() { $this->_tpl = new T103Tpl(); }
		public function require_post() { $this->posted = true; }
		' . $m_from . '
		' . $m_clean . '
	}');
}

function t103_cacheclean_new()
{
	return new T103CachecleanProbe();
}

t103_reset_warnings();
$p = t103_cacheclean_new();
$GLOBALS['t103_domain_rows'] = array(
	array('name' => 'www.example.com'),
	array('name' => '*.example.com'),
	array('name' => 'localhost'),
	'dirty-row-string',
	array('id' => 1),
	array('name' => array('nested')),
	array('name' => 123),
	array('name' => 'a.b'),
);
$out = $p->cachecleanFrom();
t103_check('cachecleanFrom 跳过脏行/数组名并过滤通配与无点域名',
	$p->_tpl->vars['list'] === array('www.example.com', 'a.b')
	&& $out === 'TPL:cacheclean/cachecleanfrom.html'
	&& t103_no_warnings());

t103_reset_warnings();
$p = t103_cacheclean_new();
$GLOBALS['t103_domain_rows'] = false;
$p->cachecleanFrom();
t103_check('cachecleanFrom 查询失败返回 false 时列表降级为空数组无告警',
	$p->_tpl->vars['list'] === array() && t103_no_warnings());

t103_reset_warnings();
$p = t103_cacheclean_new();
$GLOBALS['t103_domain_rows'] = array();
$GLOBALS['t103_clean_ret'] = new T103Result(array('count' => '5'));
$_REQUEST = array('url' => 'http://example.com/a,');
$r = t103_run(function () use ($p) { $p->cacheclean(); });
t103_check('cacheclean 正常返回 count 并强制 POST/释放会话锁',
	$r['exit'] === '成功:清除缓存数 5' && $r['error'] === null
	&& $p->posted === true && $GLOBALS['t103_lock_count'] >= 1 && t103_no_warnings());

t103_reset_warnings();
$p = t103_cacheclean_new();
$GLOBALS['t103_clean_ret'] = new T103Result(array('count' => -3));
$_REQUEST = array('url' => 'http://example.com/a');
$r = t103_run(function () use ($p) { $p->cacheclean(); });
t103_check('cacheclean 负数 count 归零', $r['exit'] === '成功:清除缓存数 0' && $r['error'] === null && t103_no_warnings());

t103_reset_warnings();
$p = t103_cacheclean_new();
$GLOBALS['t103_clean_ret'] = new T103Result(array('count' => array('bad')));
$_REQUEST = array('url' => 'http://example.com/a');
$r = t103_run(function () use ($p) { $p->cacheclean(); });
t103_check('cacheclean 非标量 count 降级为 0 不告警', $r['exit'] === '成功:清除缓存数 0' && $r['error'] === null && t103_no_warnings());

t103_reset_warnings();
$p = t103_cacheclean_new();
$GLOBALS['t103_clean_ret'] = true;
$_REQUEST = array('url' => 'http://example.com/a');
$r = t103_run(function () use ($p) { $p->cacheclean(); });
t103_check('cacheclean 返回非对象时按失败处理而非致命调用', $r['exit'] === '清除失败' && $r['error'] === null && t103_no_warnings());

t103_reset_warnings();
$p = t103_cacheclean_new();
$_REQUEST = array('url' => array('x'));
$r = t103_run(function () use ($p) { $p->cacheclean(); });
t103_check('cacheclean url 为数组时提示为空不抛 TypeError', $r['exit'] === 'url不能为空' && $r['error'] === null && t103_no_warnings());

/* ── 2. vhost/control/connection.ctl.php ─────────────────────────── */
$conn_src = (string) @file_get_contents($web . '/vhost/control/connection.ctl.php');
$m_from = t103_extract_block($conn_src, 'public function connectionFrom()');
$m_get = t103_extract_block($conn_src, 'public function connectionGet()');
$m_msg = t103_extract_block($conn_src, 'private function showMsg(');

if ($m_from !== '' && $m_get !== '' && $m_msg !== '') {
	$m_msg = str_replace('private function showMsg(', 'public function showMsg(', $m_msg);
	eval('class T103ConnectionProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T103Tpl(); }
		' . $m_from . '
		' . $m_get . '
		' . $m_msg . '
	}');
}

t103_reset_warnings();
$GLOBALS['t103_whm'] = null;
$GLOBALS['t103_last_error'] = '';
$GLOBALS['t103_lock_count'] = 0;
$c = new T103ConnectionProbe();
$ret = $c->connectionGet();
t103_check('connectionGet 节点缺失时返回 false 并记录错误（不再 exit 裸文本）',
	$ret === false && $GLOBALS['t103_last_error'] === 'make whm error'
	&& $GLOBALS['t103_lock_count'] >= 1 && t103_no_warnings());

t103_reset_warnings();
$GLOBALS['t103_whm'] = null;
$GLOBALS['t103_check_access'] = true;
$c = new T103ConnectionProbe();
$out = $c->connectionFrom();
t103_check('connectionFrom 在节点缺失时渲染 showMsg 友好提示页',
	$out === 'TPL:msg.html' && $c->_tpl->vars['msg'] === '获取连接信息失败，请联系管理员'
	&& t103_no_warnings());

t103_reset_warnings();
$GLOBALS['t103_whm'] = new T103Whm(new T103Result(array('connection' => array('bad'))));
$c = new T103ConnectionProbe();
$out = $c->connectionFrom();
t103_check('connectionFrom 对非标量 connection 归一为空串并渲染页面',
	$out === 'TPL:connection/connectionfrom.html' && $c->_tpl->vars['con'] === '' && t103_no_warnings());

t103_reset_warnings();
$GLOBALS['t103_whm'] = new T103Whm(new T103Result(array('connection' => 'u@host:22')));
$c = new T103ConnectionProbe();
$out = $c->connectionFrom();
t103_check('connectionFrom 正常连接信息原样渲染',
	$out === 'TPL:connection/connectionfrom.html' && $c->_tpl->vars['con'] === 'u@host:22' && t103_no_warnings());

/* ── 3. vhost/control/rewrite.ctl.php::rewriteAdd ────────────────── */
$rewrite_src = (string) @file_get_contents($web . '/vhost/control/rewrite.ctl.php');
$m_add = t103_extract_block($rewrite_src, 'public function rewriteAdd()');

if ($m_add !== '') {
	$m_add = str_replace('exit(', 't103_exit(', $m_add);
	eval('class T103RewriteAddProbe {
		public $access;
		public $posted = false;
		public function __construct() { $this->access = new T103Access(); }
		public function require_post() { $this->posted = true; }
		' . $m_add . '
	}');
}

function t103_rewrite_add($req)
{
	$_REQUEST = $req;
	$_POST = $req;
	$p = new T103RewriteAddProbe();
	$r = t103_run(function () use ($p) { $p->rewriteAdd(); });
	return array('out' => $r, 'probe' => $p);
}

t103_reset_warnings();
$res = t103_rewrite_add(array('host' => 'old.example.com', 'dst' => 'new.example.com', 'code' => '200'));
t103_check('rewriteAdd 拒绝非白名单跳转方式且不写链',
	$res['out']['exit'] === '跳转方式不合法' && $res['out']['error'] === null
	&& count($res['probe']->access->calls) === 0 && t103_no_warnings());

$res = t103_rewrite_add(array('host' => 'old.example.com', 'dst' => 'new.example.com', 'code' => '-1'));
t103_check('rewriteAdd 拒绝负跳转方式（原实现绕过跳转域名校验）',
	$res['out']['exit'] === '跳转方式不合法' && count($res['probe']->access->calls) === 0);

$res = t103_rewrite_add(array('host' => 'old.example.com', 'dst' => 'bad domain.com', 'code' => '301'));
t103_check('rewriteAdd 拒绝跳转目标内嵌空白',
	$res['out']['exit'] === '跳转域名输入错误' && count($res['probe']->access->calls) === 0);

$res = t103_rewrite_add(array('host' => 'bad host.com', 'dst' => 'new.example.com', 'code' => '301'));
t103_check('rewriteAdd 拒绝源域名内嵌空白',
	$res['out']['exit'] === '域名输入错误' && count($res['probe']->access->calls) === 0);

t103_reset_warnings();
$res = t103_rewrite_add(array('host' => 'old.example.com', 'dst' => 'new.example.com', 'code' => '301'));
$models = isset($res['probe']->access->calls[0]['models']) ? $res['probe']->access->calls[0]['models'] : array();
t103_check('rewriteAdd 301 跳转写出 mark_rewrite 与 acl_host',
	$res['out']['exit'] === '成功' && $res['out']['error'] === null
	&& isset($models['mark_rewrite']['code']) && $models['mark_rewrite']['code'] === 301
	&& $models['mark_rewrite']['dst'] === 'http://new.example.com$1'
	&& $models['acl_host']['v'] === 'old.example.com'
	&& $res['probe']->posted === true && t103_no_warnings());

$res = t103_rewrite_add(array('host' => '*.example.com', 'dst' => 'new.example.com', 'code' => '0'));
$models = isset($res['probe']->access->calls[0]['models']) ? $res['probe']->access->calls[0]['models'] : array();
t103_check('rewriteAdd 通配改写回源域名生成 mark_host_rewrite/acl_wide_host',
	$res['out']['exit'] === '成功' && $res['out']['error'] === null
	&& isset($models['mark_host_rewrite']['host']) && $models['mark_host_rewrite']['host'] === 'new.example.com'
	&& $models['mark_host_rewrite']['reg_host'] === '(.*)\\.example\\.com'
	&& isset($models['acl_wide_host']['v']) && $models['acl_wide_host']['v'] === '*.example.com'
	&& t103_no_warnings());

$res = t103_rewrite_add(array('host' => 'old.example.com', 'dst' => 'nodot', 'code' => '302'));
t103_check('rewriteAdd 跳转目标缺少点号时拒绝',
	$res['out']['exit'] === '跳转域名输入错误' && count($res['probe']->access->calls) === 0);

/* ── 4. 只读页会话锁释放与模板安全（源级回归） ───────────────────── */
$m_rf = t103_extract_block($rewrite_src, 'public function rewriteFrom()');
$m_cf_src = (string) @file_get_contents($web . '/vhost/control/cache.ctl.php');
$m_cf = t103_extract_block($m_cf_src, 'public function cacheFrom()');
$webwaf_src = (string) @file_get_contents($web . '/vhost/control/webwaf.ctl.php');
$m_wf = t103_extract_block($webwaf_src, 'public function webwafFrom()');

$lock_ok = true;
foreach (array(
	array($m_rf, '$this->access->listChain(TABLENAME)'),
	array($m_cf, 'cacheGetChain'),
	array($m_wf, "apicall('access', 'checkAccess'"),
) as $pair) {
	$body = $pair[0];
	$slow = $pair[1];
	$rel = $body !== '' ? strpos($body, 'ep_session_release_lock()') : false;
	$slow_pos = $body !== '' ? strpos($body, $slow) : false;

	if ($rel === false || $slow_pos === false || $rel >= $slow_pos) {
		$lock_ok = false;
	}
}
t103_check('rewriteFrom/cacheFrom/webwafFrom 在读取 WHM 前释放会话锁', $lock_ok);

t103_check('rewriteFrom 域名改写节点显式转字符串避免 null 告警',
	strpos($m_rf, "str_replace('\$1','*',(string) \$ch['host'])") !== false);

$rewrites_src = (string) @file_get_contents($web . '/vhost/control/rewrites.ctl.php');
$m_rule = t103_extract_block($rewrites_src, 'private function getRuleList()');
t103_check('getRuleList 目录不可读时返回空数组而非 false',
	$m_rule !== '' && strpos($m_rule, 'return array();') !== false
	&& strpos($m_rule, 'return false;') === false);

$m_waf_switch = t103_extract_block($webwaf_src, 'public function webwafSwitch()');
t103_check('webwafSwitch 对 status 数组入参降级为 0 且 reason 缺失安全兜底',
	$m_waf_switch !== ''
	&& strpos($m_waf_switch, "is_scalar(\$_POST['status'])") !== false
	&& strpos($m_waf_switch, "is_scalar(\$probe['reason'])") !== false);
t103_check('webwafFrom 对非数组 probe 结果安全降级',
	strpos($m_wf, '$installed = is_array($probe) && !empty($probe[\'installed\']);') !== false
	&& strpos($m_wf, 'is_scalar($probe[\'reason\'])') !== false);

restore_error_handler();
printf("\nPHP vhost_read_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
