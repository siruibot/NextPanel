<?php
/**
 * CDN 辅节点同步载荷边界与远程备份连通测试返回值归一回归。
 *
 * 1) cdnSlave.api.php：
 *    - noticeKangle() 原实现只做真值判断，WhmResult(status=500) 也当成重载成功；
 *      现按 getCode()==200 判定并兼容测试桩 true；
 *    - url 缓存清理数组原先无上限（每个 URL 一次 WHM clean_cache 串行往返），
 *      现与站点同步同样按 MAX_ITEMS 截断并显式报错；
 *    - 单站点附加证书数量上限 128，且 sync_vhost 的旧域名清理失败时显式失败；
 * 2) backupremote.ctl.php：
 *    - save() 在写库后释放会话锁（后续 install_cron 写 /etc/cron.d 为慢动作）；
 *    - testRemote() 对 API 返回补齐 result/code/msg 并做标量归一，避免缺键告警。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}
if (!function_exists('needRole')) {
	function needRole($role)
	{
	}
}

$GLOBALS['csb_api_handler'] = null;
$GLOBALS['csb_dao_handler'] = null;
$GLOBALS['csb_api_calls'] = array();
$GLOBALS['csb_dao_calls'] = array();
$GLOBALS['csb_lock'] = 0;
$GLOBALS['csb_audit'] = array();
$GLOBALS['csb_clean_calls'] = 0;

if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['csb_api_calls'][] = $module . '.' . $method;
		if (is_callable($GLOBALS['csb_api_handler'])) {
			$r = call_user_func($GLOBALS['csb_api_handler'], $module, $method, $args);
			if ($r !== '__CSB_FALLBACK__') {
				return $r;
			}
		}
		if ($module === 'vhost' && $method === 'cleanCache') {
			$GLOBALS['csb_clean_calls']++;
			return true;
		}
		if ($module === 'remotestorage' && $method === 'markTest') {
			return true;
		}
		return false;
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$GLOBALS['csb_dao_calls'][] = $module . '.' . $method;
		if (is_callable($GLOBALS['csb_dao_handler'])) {
			return call_user_func($GLOBALS['csb_dao_handler'], $module, $method, $args);
		}
		return false;
	}
}
if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['csb_lock']++;
		return true;
	}
}
if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
		$GLOBALS['csb_audit'][] = array($module, $action, $target, $result, $detail);
	}
}

if (!class_exists('Control')) {
	class Control
	{
		public $_tpl;

		public function __construct()
		{
		}

		public function require_post()
		{
		}

		public function assign($k, $v = null)
		{
			return true;
		}

		public function fetch($t)
		{
			return 'TPL:' . $t;
		}
	}
}
if (!class_exists('WhmCall')) {
	class WhmCall
	{
		public $params = array();
		private $package;
		private $callName;

		public function __construct($package, $callName)
		{
			$this->package = $package;
			$this->callName = $callName;
		}

		public function addParam($name, $value)
		{
			$this->params[$name] = $value;
		}

		public function getCallName()
		{
			return $this->callName;
		}
	}
}

class CsbExit extends Exception
{
}
function csb_exit($msg = '')
{
	throw new CsbExit(strval($msg));
}
function csb_capture($obj, $method, $args = array())
{
	try {
		call_user_func_array(array($obj, $method), $args);
	}
	catch (CsbExit $e) {
		return $e->getMessage();
	}
	return '__NO_EXIT__';
}
function csb_extract_method($src, $name)
{
	$needle = 'function ' . $name . '(';
	$p = strpos($src, $needle);
	if ($p === false) {
		return null;
	}
	$b = strpos($src, '{', $p);
	if ($b === false) {
		return null;
	}
	$depth = 0;
	$len = strlen($src);
	for ($i = $b; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		else if ($src[$i] === '}') {
			--$depth;
			if ($depth === 0) {
				return substr($src, $p, $i - $p + 1);
			}
		}
	}
	return null;
}

class CsbWhmResult
{
	private $code;

	public function __construct($code)
	{
		$this->code = $code;
	}

	public function getCode()
	{
		return $this->code;
	}
}

$pass = 0;
$fail = 0;
function csb_check($label, $actual, $expected = true)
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

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/cdnSlave.api.php';
require_once $web . '/admin/control/backupremote.ctl.php';

/* ── 1. cdnSlave noticeKangle 重载结果判定 ──────────────────────────── */
class CsbFakeWhm
{
	public $ret = false;
	public $calls = array();

	public function call($call)
	{
		$this->calls[] = $call->getCallName();
		return $this->ret;
	}
}

$cross_whm = new CsbFakeWhm();
$GLOBALS['csb_api_handler'] = function ($module, $method, $args) use ($cross_whm) {
	if ($module === 'nodes' && $method === 'makeWhm') {
		return $cross_whm;
	}
	return '__CSB_FALLBACK__';
};
$slave = new CdnSlaveAPI();
$m = new ReflectionMethod($slave, 'noticeKangle');
if (PHP_VERSION_ID < 80100) {
	$m->setAccessible(true);
}

$cross_whm->ret = true;
csb_check('noticeKangle 兼容桩 true 返回成功', $m->invoke($slave, '@m1_s1,') === true);

$cross_whm->ret = new CsbWhmResult(200);
csb_check('noticeKangle 内核 200 返回成功', $m->invoke($slave, '@m1_s1,') === true);

$cross_whm->ret = new CsbWhmResult(500);
csb_check('noticeKangle 内核 status=500 不再当成功', $m->invoke($slave, '@m1_s1,') === false);

$cross_whm->ret = null;
csb_check('noticeKangle XML 解析失败 null 返回失败', $m->invoke($slave, '@m1_s1,') === false);

$cross_whm->ret = false;
csb_check('noticeKangle 连接失败 false 返回失败', $m->invoke($slave, '@m1_s1,') === false);

/* ── 2. cdnSlave sync() 缓存清理 URL 数量上限 ───────────────────────── */
$tmp = sys_get_temp_dir() . '/csb_cdn_' . getmypid() . '_' . mt_rand(1000, 9999);
@mkdir($tmp . '/etc', 0700, true);
$GLOBALS['safe_dir'] = $tmp . '/etc/';
$GLOBALS['csb_clean_calls'] = 0;
$urls = array();
for ($i = 0; $i < 5001; ++$i) {
	$urls[] = 'http://a.example/u' . $i;
}
$r = $slave->sync('m1', array(), array(), $urls);
csb_check('sync 超量缓存清理 URL 截断到 MAX_ITEMS 并显式报错',
	is_array($r)
	&& $r['success'] === false
	&& $r['purged'] === 5000
	&& $GLOBALS['csb_clean_calls'] === 5000
	&& strpos(implode(';', $r['errors']), '单次缓存清理超过上限') !== false);

$r2 = $slave->sync('m1', array(), array(), array('http://a.example/ok'));
csb_check('sync 合法 URL 正常清理并返回成功',
	is_array($r2) && $r2['success'] === true && $r2['purged'] === 1
	&& $GLOBALS['csb_clean_calls'] === 5001);

/* ── 3. cdnSlave sync_vhost 附加证书数量上限 ────────────────────────── */
$GLOBALS['csb_dao_calls'] = array();
$vhm = new ReflectionMethod($slave, 'sync_vhost');
if (PHP_VERSION_ID < 80100) {
	$vhm->setAccessible(true);
}
$names = '';
$vh = array(
	'v' => array('name' => 'site1'),
	'certs' => array_fill(0, 129, 'ZGF0YQ=='),
);
$ret = $vhm->invokeArgs($slave, array('m1', $vh, &$names));
csb_check('sync_vhost 拒绝超过 128 张附加证书且不触碰数据库',
	is_array($ret) && $ret['ok'] === false
	&& strpos($ret['error'], '附加证书数量超过上限') !== false
	&& count($GLOBALS['csb_dao_calls']) === 0 && $names === '');

/* ── 4. cdnSlave 源码接线 ───────────────────────────────────────────── */
$slave_src = (string) @file_get_contents($web . '/framework/api/cdnSlave.api.php');
csb_check('cdnSlave 旧域名清理失败显式失败并清理半套站点',
	strpos($slave_src, "if (daocall('vhostinfo', 'delAllInfo', array(\$vh_name)) === false) {") !== false
	&& strpos($slave_src, '清理站点旧域名失败') !== false
	&& strpos($slave_src, '附加证书数量超过上限') !== false
	&& strpos($slave_src, '单次缓存清理超过上限') !== false);

@rmdir($tmp . '/cdn');
@rmdir($tmp . '/etc');
@rmdir($tmp);

/* ── 5. backupremote.ctl.php save 释放锁 + testRemote 返回值归一 ────── */
$bkp_src = (string) @file_get_contents($web . '/admin/control/backupremote.ctl.php');
$save_body = csb_extract_method($bkp_src, 'save');
$p1 = is_string($save_body) ? strpos($save_body, 'ep_session_release_lock()') : false;
$p2 = is_string($save_body) ? strpos($save_body, "apicall('remotestorage', 'install_cron'") : false;
csb_check('backupremote save 在写 cron 前释放会话锁',
	is_string($save_body) && $p1 !== false && $p2 !== false && $p1 < $p2);

$body = csb_extract_method($bkp_src, 'testRemote');
$reqm = csb_extract_method($bkp_src, 'req');
if ($body === null) {
	$body = 'function testRemote() { return null; }';
}
if ($reqm === null) {
	$reqm = 'function req($key) { return ""; }';
}
$body = str_replace('exit(', 'csb_exit(', $body);
$body = str_replace('header(', 'csb_header(', $body);
function csb_header($header)
{
}
eval('class CsbBackupProbe { public function require_post() {} public ' . $reqm . ' public ' . $body . ' }');

function csb_run_test_remote($type, $ret_value, $request)
{
	$GLOBALS['csb_test_ret'] = $ret_value;
	$GLOBALS['csb_lock'] = 0;
	$GLOBALS['csb_audit'] = array();
	$GLOBALS['csb_dao_handler'] = function ($module, $method, $args) {
		if ($module === 'setting' && $method === 'get') {
			return '';
		}
		return false;
	};
	$GLOBALS['csb_api_handler'] = function ($module, $method, $args) {
		if ($module === 'remotestorage' && $method === 'testRemote') {
			return $GLOBALS['csb_test_ret'];
		}
		if ($module === 'remotestorage' && $method === 'markTest') {
			return true;
		}
		return '__CSB_FALLBACK__';
	};
	$_REQUEST = $request;
	$p = new CsbBackupProbe();
	$msg = csb_capture($p, 'testRemote');
	return array(json_decode($msg, true), $msg);
}

list($j, $raw) = csb_run_test_remote('sftp', array('result' => true, 'code' => 'OK', 'msg' => 'ok'), array('type' => 'sftp', 'host' => 'h', 'user' => 'u', 'passwd' => 'p'));
csb_check('testRemote 正常返回 JSON 并释放会话锁',
	is_array($j) && $j['type'] === 'sftp' && $j['result'] === true
	&& $j['code'] === 'OK' && $j['msg'] === 'ok'
	&& $GLOBALS['csb_lock'] === 1
	&& count($GLOBALS['csb_audit']) === 1);

list($j, $raw) = csb_run_test_remote('s3', array('result' => '1'), array('type' => 's3', 'endpoint' => 'https://e', 'bucket' => 'b', 'access_key' => 'a', 'secret_key' => 's'));
csb_check('testRemote 补齐缺失 code/msg 并归一 result 为布尔',
	is_array($j) && $j['result'] === true
	&& $j['code'] === 'E_INTERNAL'
	&& $j['msg'] === '远程测试未返回完整结果');

list($j, $raw) = csb_run_test_remote('webdav', false, array('type' => 'webdav', 'url' => 'https://d'));
csb_check('testRemote API 返回 false 时输出结构化失败 JSON',
	is_array($j) && $j['result'] === false
	&& $j['code'] === 'E_INTERNAL'
	&& $j['msg'] === '远程测试未能执行');

list($j, $raw) = csb_run_test_remote('webdav', array('result' => false, 'code' => array('x'), 'msg' => array('y')), array('type' => 'webdav', 'url' => 'https://d'));
csb_check('testRemote 非标量 code/msg 归一为安全标量',
	is_array($j) && $j['result'] === false
	&& $j['code'] === 'E_INTERNAL'
	&& $j['msg'] === '');

printf("\nPHP cdn_slave_backupremote_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
