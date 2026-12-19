<?php
/**
 * CDN 旧同步链路与站点文件权限/清理缓存边界回归（安全 / 可靠性 / 低负载）。
 *
 * 1) cdn.api.php：
 *    - access 文件读取统一走 read_doc_file_b64()：软链/超 8MiB/不可读一律跳过，
 *      避免 root 同步进程被站点用户可控大文件拖垮；
 *    - test_node/del_node/del_node_cdn 对 callEpanel 非对象返回值判失败，不再致命；
 *    - del_cdn() 聚合每个节点结果，不再无条件返回 true；
 *    - sync_host_flow() 对 getflow2 非对象/非 200/非法 JSON 降级，批量同步跳过
 *      每站点重复 test_node（N 次额外往返降为 0）；
 *    - delPrefix() 校验节点前缀，异常辅节点不能借任意 name 误删本地站点；
 *    - sync_vhost_domain/sync_vhost_access 配置缺失时返回结构化错误而非 exit；
 *    - validateListVhResponse() 校验 host 域名标签与 dir 属性边界；
 *    - getDiffArr() 改哈希索引，去掉 O(n*m) 遍历。
 * 2) vhost.api.php：
 *    - setSystemFile() 拒绝非单段文件名/软链/越界 realpath（中间目录软链）；
 *    - cleanCache() 节点不可达返回 false 并 setLastError，不再 exit 打断响应。
 * 3) cdnPrimary.api.php：
 *    - insert_flow() 捕获 Throwable、事务失败/短写显式失败并回滚；
 *    - sync_localhost_flow() 对非对象 getFlow 结果安全降级。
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
if (!function_exists('getRole')) {
	function getRole($role)
	{
		return isset($GLOBALS['ch_role']) ? $GLOBALS['ch_role'] : 'demo';
	}
}
if (!function_exists('setLastError')) {
	function setLastError($msg)
	{
		$GLOBALS['ch_last_error'] = strval($msg);
	}
}
if (!function_exists('getLastError')) {
	function getLastError()
	{
		return isset($GLOBALS['ch_last_error']) ? $GLOBALS['ch_last_error'] : '';
	}
}
if (!function_exists('is_win')) {
	function is_win()
	{
		return false;
	}
}

$GLOBALS['ch_errors'] = array();
$GLOBALS['ch_last_error'] = '';
$GLOBALS['ch_role'] = 'demo';
$GLOBALS['ch_setting'] = array('local_cdn_name' => 'main');
$GLOBALS['ch_dao_handler'] = null;
$GLOBALS['ch_api_handler'] = null;
$GLOBALS['ch_manynode_updates'] = array();

set_error_handler(function ($no, $str) {
	$GLOBALS['ch_errors'][] = strval($str);
	return true;
});

if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		if (is_callable($GLOBALS['ch_dao_handler'])) {
			$r = call_user_func($GLOBALS['ch_dao_handler'], $module, $method, $args);
			if ($r !== '__CH_FALLBACK__') {
				return $r;
			}
		}
		if ($module === 'setting' && $method === 'getAll') {
			return $GLOBALS['ch_setting'];
		}
		return false;
	}
}
if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		if (is_callable($GLOBALS['ch_api_handler'])) {
			$r = call_user_func($GLOBALS['ch_api_handler'], $module, $method, $args);
			if ($r !== '__CH_FALLBACK__') {
				return $r;
			}
		}
		return false;
	}
}

if (!class_exists('WhmCall')) {
	class WhmCall
	{
		public $params = array();
		private $pkg;
		private $call;

		public function __construct($pkg, $call)
		{
			$this->pkg = $pkg;
			$this->call = $call;
		}

		public function addParam($name, $value)
		{
			$this->params[$name] = $value;
		}

		public function getCallName()
		{
			return $this->call;
		}
	}
}

class ChResult
{
	private $code;
	private $data;

	public function __construct($code, $data = array())
	{
		$this->code = $code;
		$this->data = is_array($data) ? $data : array();
	}

	public function getCode()
	{
		return $this->code;
	}

	public function get($key, $default = null)
	{
		return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
	}
}

class ChWhm
{
	public $calls = array();
	public $results = array();
	public $default = null;

	public function callEpanel($call, $timeout = 0)
	{
		$name = $call->getCallName();
		$this->calls[] = array('call' => $name, 'params' => $call->params);

		if (array_key_exists($name, $this->results)) {
			$r = $this->results[$name];
			return is_callable($r) ? call_user_func($r, $call) : $r;
		}

		return $this->default;
	}

	public function call($call, $timeout = 0)
	{
		return $this->callEpanel($call, $timeout);
	}
}

class ChPdo
{
	public $begin_result = true;
	public $throw_begin = false;
	public $commit_result = true;
	public $commit_throw = false;
	public $begin_calls = 0;
	public $commit_calls = 0;
	public $rollback_calls = 0;

	public function beginTransaction()
	{
		$this->begin_calls++;

		if ($this->throw_begin) {
			throw new Error('begin failed');
		}

		return $this->begin_result;
	}

	public function commit()
	{
		$this->commit_calls++;

		if ($this->commit_throw) {
			throw new RuntimeException('commit failed');
		}

		return $this->commit_result;
	}

	public function rollBack()
	{
		$this->rollback_calls++;
		return true;
	}

	public function inTransaction()
	{
		return true;
	}
}

if (!class_exists('flow')) {
	class flow
	{
		public static $pdo = null;
		public static $calls = array();
		public static $clean_called = 0;
		public static $add_result = true;
		public static $throw_add = false;
		private $db;

		public function __construct($db)
		{
			$this->db = $db;
		}

		public function getPdo()
		{
			return self::$pdo;
		}

		public function clean()
		{
			self::$clean_called++;
			return true;
		}

		public function addFlow($table, $name, $t, $flow, $flow_cache = 0)
		{
			if (self::$throw_add) {
				throw new Error('addFlow failed');
			}

			self::$calls[] = array($table, $name, $t, intval($flow), intval($flow_cache));
			return self::$add_result;
		}
	}
}

$pass = 0;
$fail = 0;
function ch_check($label, $actual, $expected = true)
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

function ch_extract_brace($src, $needle)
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

$runtime_src = (string) @file_get_contents($web . '/framework/runtime.php');
$doc_file_fn = ch_extract_brace($runtime_src, 'function ep_doc_file(');

if ($doc_file_fn !== '') {
	eval($doc_file_fn);
}

function ch_rmrf($dir)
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
			ch_rmrf($p);
		}
	}

	@rmdir($dir);
}

function ch_tmpdir($tag)
{
	$dir = sys_get_temp_dir() . '/ch_' . $tag . '_' . getmypid() . '_' . mt_rand(1000, 9999);
	@mkdir($dir, 0700, true);
	return $dir;
}

function ch_invoke($obj, $method, $args = array())
{
	$m = new ReflectionMethod(get_class($obj), $method);

	if (PHP_VERSION_ID < 80100) {
		$m->setAccessible(true);
	}

	return $m->invokeArgs($obj, $args);
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/cdn.api.php';
require_once $web . '/framework/api/vhost.api.php';
require_once $web . '/framework/api/cdnPrimary.api.php';

ch_check('runtime 提供 ep_doc_file 函数', function_exists('ep_doc_file'));

/* ── 1. CdnAPI 站点文件读取上限与软链拒绝 ───────────────────────────── */
$tmp = ch_tmpdir('cdn');
@mkdir($tmp . '/doc', 0700, true);
file_put_contents($tmp . '/doc/access.xml', 'rule');
file_put_contents($tmp . '/secret.txt', 'secret');
@symlink($tmp . '/secret.txt', $tmp . '/doc/link.xml');
$big = $tmp . '/doc/big.xml';
$fp = @fopen($big, 'wb');

if ($fp) {
	@ftruncate($fp, 8388609);
	@fclose($fp);
}

$cdn = new CdnAPI();
$normal = ch_invoke($cdn, 'read_doc_file_b64', array($tmp . '/doc/access.xml'));
$link_ret = ch_invoke($cdn, 'read_doc_file_b64', array($tmp . '/doc/link.xml'));
$big_ret = ch_invoke($cdn, 'read_doc_file_b64', array($big));
$missing_ret = ch_invoke($cdn, 'read_doc_file_b64', array($tmp . '/doc/none.xml'));
$array_ret = ch_invoke($cdn, 'read_doc_file_b64', array(array('x')));

ch_check('read_doc_file_b64 正常文件返回 base64', $normal === base64_encode('rule'));
ch_check('read_doc_file_b64 拒绝软链/超 8MiB/缺失/非字符串',
	$link_ret === null && $big_ret === null && $missing_ret === null && $array_ret === null);

/* ── 2. CdnAPI test_node/del_node/del_node_cdn 对非对象结果安全降级 ──── */
$whm_bad = new ChWhm();
$whm_bad->default = 'error-string';
$GLOBALS['ch_api_handler'] = function ($m, $f, $a) use ($whm_bad) {
	if ($m === 'nodes' && $f === 'makeEpanelWhm') {
		return $whm_bad;
	}
	return '__CH_FALLBACK__';
};
$node = array('name' => 'n1', 'host' => '1.2.3.4', 'port' => '3312', 'skey' => 'secret');

ch_check('test_node 对错误字符串结果返回 false 不致命', $cdn->test_node($node) === false);
ch_check('del_node 对错误字符串结果返回 false 不致命', $cdn->del_node($node) === false);
ch_check('del_node_cdn 对错误字符串结果返回 false 不致命', $cdn->del_node_cdn($node, 'site1') === false);

$whm_ok = new ChWhm();
$whm_ok->default = new ChResult(200, array());
$GLOBALS['ch_api_handler'] = function ($m, $f, $a) use ($whm_ok) {
	if ($m === 'nodes' && $f === 'makeEpanelWhm') {
		return $whm_ok;
	}
	return '__CH_FALLBACK__';
};
ch_check('test_node 内核 200 仍判成功', $cdn->test_node($node) === true);

/* ── 3. CdnAPI del_cdn 聚合多节点结果 ───────────────────────────────── */
$whm_n1 = new ChWhm();
$whm_n1->default = new ChResult(200, array());
$whm_n2 = new ChWhm();
$whm_n2->default = new ChResult(500, array());
$GLOBALS['ch_api_handler'] = function ($m, $f, $a) use ($whm_n1, $whm_n2) {
	if ($m === 'nodes' && $f === 'makeEpanelWhm') {
		return (isset($a[0]) && $a[0] === '2.2.2.2') ? $whm_n2 : $whm_n1;
	}
	return '__CH_FALLBACK__';
};
$del_nodes = array(
	array('name' => 'node-a', 'host' => '1.1.1.1', 'port' => '3312', 'skey' => 'k'),
	array('name' => 'node-b', 'host' => '2.2.2.2', 'port' => '3312', 'skey' => 'k'),
);
$dr = $cdn->del_cdn('site1', $del_nodes);
ch_check('del_cdn 聚合成功/失败节点并返回真实 success',
	is_array($dr) && $dr['success'] === false && $dr['ok'] === 1 && $dr['total'] === 2
	&& count($dr['errors']) === 1 && strpos($dr['errors'][0], 'node-b') !== false);
ch_check('del_cdn 仍向节点传递 vhost 参数',
	isset($whm_n1->calls[0]['params']['vhost']) && $whm_n1->calls[0]['params']['vhost'] === 'site1');

/* ── 4. CdnAPI sync_host_flow：异常响应降级 + 去重探测 + 前缀校验 ────── */
$whm_flow = new ChWhm();
$whm_flow->results['test'] = new ChResult(200, array());
$whm_flow->results['getflow2'] = function () {
	return $GLOBALS['ch_flow2_result'];
};
$whm_flow->results['sync_vhost_cdn'] = new ChResult(200, array());
$whm_flow->results['del_cdn'] = new ChResult(200, array());
$GLOBALS['ch_api_handler'] = function ($m, $f, $a) use ($whm_flow) {
	if ($m === 'nodes' && $f === 'makeEpanelWhm') {
		return $whm_flow;
	}
	return '__CH_FALLBACK__';
};
$GLOBALS['ch_dao_handler'] = function ($m, $f, $a) {
	if ($m === 'setting' && $f === 'getAll') {
		return array('local_cdn_name' => 'main');
	}
	if ($m === 'vhost' && $f === 'listVhostNotcdn') {
		return array(
			array('name' => 's1', 'sync_seq' => 1),
			array('name' => 's2', 'sync_seq' => 2),
		);
	}
	if ($m === 'vhost' && $f === 'getVhost') {
		return false;
	}
	if ($m === 'manynode' && $f === 'updateManynode') {
		$GLOBALS['ch_manynode_updates'][] = $a;
		return true;
	}
	return '__CH_FALLBACK__';
};
$flow_cdn = new CdnAPI();

$GLOBALS['ch_flow2_result'] = 'error-string';
$whm_flow->calls = array();
$r_err = $flow_cdn->sync_host_flow($node, 't', 'm', 'd', 'h');
ch_check('sync_host_flow 对非对象 getflow2 返回失败且先探测一次',
	$r_err === false && count($whm_flow->calls) === 2
	&& $whm_flow->calls[0]['call'] === 'test' && $whm_flow->calls[1]['call'] === 'getflow2');

flow::$pdo = new ChPdo();
flow::$calls = array();
flow::$add_result = true;
flow::$throw_add = false;
$GLOBALS['clean_flow_flag'] = 0;
$GLOBALS['ch_errors'] = array();
$GLOBALS['ch_manynode_updates'] = array();
$GLOBALS['ch_flow2_result'] = new ChResult(200, array(
	'vhs' => json_encode(array(
		array('name' => '@main_s1', 'sync_seq' => 9, 'flow_limit' => 10, 'flow_cache' => 3),
	)),
));
$whm_flow->calls = array();
$r_ok = $flow_cdn->sync_host_flow($node, 't', 'm', 'd', 'h');
ch_check('sync_host_flow 正常路径仅 2 次请求（跳过每站点重复测试）',
	$r_ok === true && count($whm_flow->calls) === 2 && flow::$calls[0][1] === 's1'
	&& count(flow::$calls) === 3 && strpos($GLOBALS['ch_errors'] ? implode(';', $GLOBALS['ch_errors']) : '', 'Warning') === false);
ch_check('sync_host_flow 成功写入流量后更新节点状态为 flow_success',
	count($GLOBALS['ch_manynode_updates']) >= 2
	&& $GLOBALS['ch_manynode_updates'][count($GLOBALS['ch_manynode_updates']) - 1][1]['syncstatus'] === 1);

$whm_flow->calls = array();
$GLOBALS['ch_flow2_result'] = new ChResult(404, array());
$r_404 = $flow_cdn->sync_host_flow($node, 't', 'm', 'd', 'h');
ch_check('sync_host_flow 404（无 CDN 站点）回退同步全部本地站点',
	$r_404 === true && count($whm_flow->calls) === 2);

$whm_flow->calls = array();
$GLOBALS['ch_flow2_result'] = new ChResult(200, array('vhs' => 'not-json'));
$r_badjson = $flow_cdn->sync_host_flow($node, 't', 'm', 'd', 'h');
ch_check('sync_host_flow 非法 JSON 回退本地站点且不中断',
	$r_badjson === true && count($whm_flow->calls) === 2);

flow::$calls = array();
$GLOBALS['ch_errors'] = array();
$GLOBALS['ch_flow2_result'] = new ChResult(200, array(
	'vhs' => json_encode(array(
		array('name' => array('bad'), 'sync_seq' => 1),
		array('name' => 'badname', 'sync_seq' => 1),
		array('name' => '@main_', 'sync_seq' => 1),
		array('name' => '@main_s1', 'sync_seq' => 9, 'flow_limit' => 5),
	)),
));
$whm_flow->calls = array();
$r_mal = $flow_cdn->sync_host_flow($node, 't', 'm', 'd', 'h');
ch_check('sync_host_flow 忽略畸形/无前缀远端 name，仅合法条目入库',
	$r_mal === true && count(flow::$calls) === 3 && flow::$calls[0][1] === 's1'
	&& count($GLOBALS['ch_errors']) === 0);

/* delPrefix 前缀精确匹配（独立调用） */
$dp = $flow_cdn->delPrefix(array(
	array('name' => '@main_ok'),
	array('name' => '@other_evil'),
	array('name' => '@main_'),
), '@main_');
ch_check('delPrefix 仅剥离精确前缀并跳过空名',
	is_array($dp) && count($dp) === 1 && $dp[0]['name'] === 'ok');

/* ── 5. CdnAPI sync_vhost_domain/access 缺配置返回错误而非 exit ──────── */
$GLOBALS['ch_dao_handler'] = function ($m, $f, $a) use ($tmp) {
	if ($m === 'setting' && $f === 'getAll') {
		return array();
	}
	if ($m === 'manynode' && $f === 'get') {
		return array(array('name' => 'n1', 'host' => '1.1.1.1', 'port' => '3312', 'skey' => 'k'));
	}
	if ($m === 'vhost' && $f === 'getVhost') {
		return array('doc_root' => $tmp . '/doc', 'access' => 'access.xml');
	}
	return '__CH_FALLBACK__';
};
$GLOBALS['ch_api_handler'] = function ($m, $f, $a) use ($whm_ok) {
	if ($m === 'nodes' && $f === 'makeEpanelWhm') {
		return $whm_ok;
	}
	return '__CH_FALLBACK__';
};
$GLOBALS['ch_role'] = 'demo';
$cdn_noname = new CdnAPI();
$rd = $cdn_noname->sync_vhost_domain(array('name' => 'x.example', 'type' => 0, 'value' => ''), 'add');
$ra = $cdn_noname->sync_vhost_access();
ch_check('sync_vhost_domain 缺 local_cdn_name 返回结构化错误（不 exit）',
	is_array($rd) && $rd['success'] === false && $rd['ok'] === 0 && $rd['total'] === 1
	&& isset($rd['errors'][0]) && strpos($rd['errors'][0], '本地节点名称未设置') !== false);
ch_check('sync_vhost_access 缺 local_cdn_name 读取 access 后返回结构化错误（不 exit）',
	is_array($ra) && $ra['success'] === false && $ra['ok'] === 0 && $ra['total'] === 1
	&& isset($ra['errors'][0]) && strpos($ra['errors'][0], '本地节点名称未设置') !== false);

/* ── 6. CdnAPI validateListVhResponse 域名/回源边界 ─────────────────── */
function ch_vh_xml($inner, $marker = true)
{
	return '<vhs>' . $inner . '</vhs>' . ($marker ? '<!--configfileisok-->' : '');
}
$vh_ok_xml = ch_vh_xml('<vh name="@1.2.3.4:site1" doc_root="www" status="1" inherit="off"><host dir="http://1.2.3.4/">*.example.com</host></vh>');
$vh_bad_host = ch_vh_xml('<vh name="@1.2.3.4:site1" doc_root="www" status="1" inherit="off"><host dir="http://1.2.3.4/">bad host</host></vh>');
$vh_bad_dir = ch_vh_xml('<vh name="@1.2.3.4:site1" doc_root="www" status="1" inherit="off"><host dir="http://1.2.3.4/a b">example.com</host></vh>');
$vh_long_dir = ch_vh_xml('<vh name="@1.2.3.4:site1" doc_root="www" status="1" inherit="off"><host dir="http://1.2.3.4/' . str_repeat('a', 2100) . '">example.com</host></vh>');
$vh_bad_root = ch_vh_xml('<vh name="@1.2.3.4:site1" doc_root="/" status="1" inherit="off"><host dir="http://1.2.3.4/">example.com</host></vh>');
$vh_no_marker = ch_vh_xml('<vh name="@1.2.3.4:site1" doc_root="www" status="1" inherit="off"><host dir="http://1.2.3.4/">example.com</host></vh>', false);
$vh_doctype = '<!DOCTYPE vhs [<!ENTITY x "y">]>' . ch_vh_xml('<vh name="@1.2.3.4:site1" doc_root="www" status="1" inherit="off"><host dir="http://1.2.3.4/">example.com</host></vh>');

ch_check('validateListVhResponse 合法清单通过', ch_invoke($cdn, 'validateListVhResponse', array($vh_ok_xml)) === true);
ch_check('validateListVhResponse 拒绝带空白域名标签/异常 dir/超长 dir/越界 doc_root',
	ch_invoke($cdn, 'validateListVhResponse', array($vh_bad_host)) === false
	&& ch_invoke($cdn, 'validateListVhResponse', array($vh_bad_dir)) === false
	&& ch_invoke($cdn, 'validateListVhResponse', array($vh_long_dir)) === false
	&& ch_invoke($cdn, 'validateListVhResponse', array($vh_bad_root)) === false);
ch_check('validateListVhResponse 拒绝缺标记与 DOCTYPE/ENTITY',
	ch_invoke($cdn, 'validateListVhResponse', array($vh_no_marker)) === false
	&& ch_invoke($cdn, 'validateListVhResponse', array($vh_doctype)) === false);

/* ── 7. CdnAPI getDiffArr 哈希索引语义保持 ──────────────────────────── */
$s_arr = array(
	array('name' => 'a', 'v' => 1),
	array('name' => 'b', 'v' => 2),
	array('name' => 'a', 'v' => 3),
	array('name' => array('bad')),
);
$got = $cdn->getDiffArr($s_arr, array('a', 'b', 'a', 'none', array('x')));
ch_check('getDiffArr 按 c_arr 顺序返回匹配行且跳过非标量名',
	count($got) === 5 && $got[0]['v'] === 1 && $got[1]['v'] === 3
	&& $got[2]['v'] === 2 && $got[3]['v'] === 1 && $got[4]['v'] === 3);

/* ── 8. VhostAPI setSystemFile 中间目录软链/穿越防护 ─────────────────── */
$t2 = ch_tmpdir('vhost');
@mkdir($t2 . '/doc', 0700, true);
@mkdir($t2 . '/outside', 0700, true);
file_put_contents($t2 . '/doc/ssl.key', 'k');
chmod($t2 . '/doc/ssl.key', 0644);
file_put_contents($t2 . '/outside/secret.key', 's');
chmod($t2 . '/outside/secret.key', 0644);
@symlink($t2 . '/outside/secret.key', $t2 . '/doc/link.key');
@symlink($t2 . '/outside', $t2 . '/doc/sub');

$vhapi = new VhostAPI();
$ok_real = $vhapi->setSystemFile('vh', $t2 . '/doc', array('ssl.key'));
clearstatcache(true, $t2 . '/doc/ssl.key');
$mode_real = substr(sprintf('%o', fileperms($t2 . '/doc/ssl.key')), -4);
$ok_link = $vhapi->setSystemFile('vh', $t2 . '/doc', array('link.key'));
$ok_sub = $vhapi->setSystemFile('vh', $t2 . '/doc', array('sub/secret.key'));
$ok_trav = $vhapi->setSystemFile('vh', $t2 . '/doc', array('../outside/secret.key'));
clearstatcache(true, $t2 . '/outside/secret.key');
$mode_secret = substr(sprintf('%o', fileperms($t2 . '/outside/secret.key')), -4);

ch_check('setSystemFile 正常文件返回成功', $ok_real === true);
ch_check('setSystemFile 正常文件收紧到 0600', $mode_real === '0600');
ch_check('setSystemFile 拒绝软链/子目录/穿越且目标权限不变',
	$ok_link === false && $ok_sub === false && $ok_trav === false && $mode_secret === '0644');

/* ── 9. VhostAPI cleanCache 节点不可达返回 false 而非 exit ──────────── */
$GLOBALS['ch_dao_handler'] = function ($m, $f, $a) {
	if ($m === 'vhostinfo' && $f === 'getDomain') {
		return array(array('name' => 'demo.com'));
	}
	if ($m === 'manynode' && $f === 'getCount') {
		return 0;
	}
	return '__CH_FALLBACK__';
};
$GLOBALS['ch_api_handler'] = function ($m, $f, $a) {
	if ($m === 'nodes' && $f === 'makeWhm') {
		return false;
	}
	return '__CH_FALLBACK__';
};
$GLOBALS['ch_last_error'] = '';
$cc = $vhapi->cleanCache('https://demo.com/a.js', 'demo', true);
ch_check('cleanCache 节点不可达返回 false 并设置错误文本',
	$cc === false && strpos(getLastError(), '清除缓存失败') !== false);

/* ── 10. cdnPrimary insert_flow 事务/Throwable 与流量读取判定 ────────── */
$GLOBALS['ch_dao_handler'] = function ($m, $f, $a) {
	if ($m === 'setting' && $f === 'getAll') {
		return array();
	}
	return '__CH_FALLBACK__';
};
$primary = new CdnPrimaryAPI();
$float_vhs = array('s1' => array('flow_limit' => 5, 'flow_cache' => 2));

$pdo_ok = new ChPdo();
flow::$pdo = $pdo_ok;
flow::$calls = array();
flow::$add_result = true;
flow::$throw_add = false;
flow::$clean_called = 0;
$GLOBALS['clean_flow_flag'] = 0;
$r_if = ch_invoke($primary, 'insert_flow', array($float_vhs, 'global.db'));
ch_check('cdnPrimary insert_flow 单事务写入 3 表并提交',
	$r_if === true && $pdo_ok->begin_calls === 1 && $pdo_ok->commit_calls === 1
	&& $pdo_ok->rollback_calls === 0 && count(flow::$calls) === 3
	&& flow::$calls[0][0] === 'flow_hour' && flow::$calls[0][1] === 's1'
	&& flow::$calls[0][3] === 5 && flow::$calls[0][4] === 2);

$pdo_fail = new ChPdo();
flow::$pdo = $pdo_fail;
flow::$add_result = false;
flow::$clean_called = 0;
$GLOBALS['ch_errors'] = array();
$r_if2 = ch_invoke($primary, 'insert_flow', array($float_vhs, 'global.db'));
ch_check('cdnPrimary insert_flow addFlow 失败回滚并返回 false',
	$r_if2 === false && $pdo_fail->commit_calls === 0 && $pdo_fail->rollback_calls === 1);

$pdo_err = new ChPdo();
$pdo_err->throw_begin = true;
flow::$pdo = $pdo_err;
flow::$add_result = true;
flow::$throw_add = true;
$GLOBALS['ch_errors'] = array();
$r_if3 = ch_invoke($primary, 'insert_flow', array($float_vhs, 'global.db'));
ch_check('cdnPrimary insert_flow 捕获 Error（非 Exception）并返回 false',
	$r_if3 === false && $pdo_err->commit_calls === 0 && $pdo_err->rollback_calls === 0);

flow::$pdo = false;
$r_if4 = ch_invoke($primary, 'insert_flow', array($float_vhs, 'global.db'));
ch_check('cdnPrimary insert_flow pdo 不可用返回 false', $r_if4 === false);

$pdo_cmt = new ChPdo();
$pdo_cmt->commit_result = false;
flow::$pdo = $pdo_cmt;
flow::$add_result = true;
flow::$throw_add = false;
$r_if5 = ch_invoke($primary, 'insert_flow', array($float_vhs, 'global.db'));
ch_check('cdnPrimary insert_flow commit 返回 false 时判失败', $r_if5 === false);

$GLOBALS['ch_api_handler'] = function ($m, $f, $a) {
	if ($m === 'vhost' && $f === 'getFlow') {
		return 'not-an-object';
	}
	return '__CH_FALLBACK__';
};
$r_slf = ch_invoke($primary, 'sync_localhost_flow', array('global.db'));
ch_check('cdnPrimary sync_localhost_flow 非对象 getFlow 返回 false 不致命', $r_slf === false);

restore_error_handler();

ch_rmrf($tmp);
ch_rmrf($t2);

printf("\nPHP cdn_vhost_sync_hardening_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
