<?php
/**
 * CDN 同步事务一致性 / 大载荷分片 / DAO 转义回归（可靠性 / 安全 / 低负载）。
 *
 * 背景：
 *  1. cdnSlave 旧实现把 access/证书文件的 rename 与 unlink 放在数据库事务内
 *     直接执行：commit 失败回滚后数据库站点仍在，但文件已被覆盖/删除，站点
 *     立即失联；失败站点也只清理 vhostinfo，不清理 vhost 主行，提交后留下
 *     残缺站点。现要求事务内只暂存落盘操作，commit 成功后按序执行，回滚时
 *     仅清理临时文件；
 *  2. 主节点旧实现把全部站点/证书打成一个 JSON POST：大站点量会超过辅节点
 *     post_max_size 被整包丢弃，同步永远失败。现要求按条数与字节数分片；
 *  3. vhost.dao listCdnVhost 直接拼接前缀，补齐 daddslashes 纵深防御。
 */
error_reporting(E_ALL);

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

require_once $web . '/framework/api.php';

/* 极简 WhmCall 桩：记录 noticeKangle 传入的 reload 站点名单。 */
if (!class_exists('WhmCall')) {
	class WhmCall
	{
		public $package;
		public $callName;
		public $params = array();

		public function __construct($package, $callName)
		{
			$this->package = $package;
			$this->callName = $callName;
		}

		public function addParam($name, $value)
		{
			$this->params[$name] = $value;
		}
	}
}

class CdnSlaveTestWhm
{
	public function call($whmCall)
	{
		if ($whmCall instanceof WhmCall && isset($whmCall->params['names'])) {
			$GLOBALS['cs_hub']->reload_names[] = $whmCall->params['names'];
		}

		return true;
	}
}

class CdnSlaveTestHub
{
	public $calls = array();
	public $vhosts = array();
	public $infos = array();
	public $reload_names = array();
	public $begin_ret = true;
	public $commit_ret = true;
	public $del_allinfo_ret = true;
	public $del_vhost_mode = 'ok';
	public $get_vhost_mode = 'ok';
	public $fail_addinfo_for = '';
	public $addbind_ret = true;
	public $clean_error = '';
	private $snapshot = null;

	public function reset()
	{
		$this->calls = array();
		$this->vhosts = array();
		$this->infos = array();
		$this->reload_names = array();
		$this->begin_ret = true;
		$this->commit_ret = true;
		$this->del_allinfo_ret = true;
		$this->del_vhost_mode = 'ok';
		$this->get_vhost_mode = 'ok';
		$this->fail_addinfo_for = '';
		$this->addbind_ret = true;
		$this->clean_error = '';
		$this->snapshot = null;
	}

	public function begin()
	{
		$this->calls[] = 'begin';

		if (!$this->begin_ret) {
			return false;
		}

		$this->snapshot = array($this->vhosts, $this->infos);
		return true;
	}

	public function commit()
	{
		$this->calls[] = 'commit';

		if (!$this->commit_ret) {
			return false;
		}

		$this->snapshot = null;
		return true;
	}

	public function rollback()
	{
		$this->calls[] = 'rollback';

		if (is_array($this->snapshot)) {
			$this->vhosts = $this->snapshot[0];
			$this->infos = $this->snapshot[1];
			$this->snapshot = null;
		}

		return true;
	}
}

$GLOBALS['cs_hub'] = new CdnSlaveTestHub();

function daocall($mod, $func, $args = array())
{
	$hub = $GLOBALS['cs_hub'];

	if ($mod === 'vhost') {
		if ($func === 'begin') {
			return $hub->begin();
		}
		if ($func === 'commit') {
			return $hub->commit();
		}
		if ($func === 'rollback') {
			return $hub->rollback();
		}
		if ($func === 'insertVhost') {
			$arr = is_array($args[0]) ? $args[0] : array();
			$name = isset($arr['name']) ? strval($arr['name']) : '';
			$hub->calls[] = 'insertVhost:' . $name;
			$hub->vhosts[$name] = $arr;
			return isset($arr['uid']) ? $arr['uid'] : '';
		}
		if ($func === 'getVhost') {
			$name = strval($args[0]);
			if ($hub->get_vhost_mode === 'fail') {
				return false;
			}
			return isset($hub->vhosts[$name]) ? $hub->vhosts[$name] : false;
		}
		if ($func === 'delVhost') {
			$name = strval($args[0]);
			$hub->calls[] = 'delVhost:' . $name;

			if ($hub->del_vhost_mode === 'fail') {
				return false;
			}

			if ($hub->del_vhost_mode === 'zero') {
				return 0;
			}

			$existed = isset($hub->vhosts[$name]);
			unset($hub->vhosts[$name]);
			return $existed ? 1 : 0;
		}
	}

	if ($mod === 'vhostinfo') {
		if ($func === 'delAllInfo') {
			$name = strval($args[0]);
			$hub->calls[] = 'delAllInfo:' . $name;

			if (!$hub->del_allinfo_ret) {
				return false;
			}

			unset($hub->infos[$name]);
			return 1;
		}
		if ($func === 'addInfo') {
			$name = strval($args[0]);
			$hub->calls[] = 'addInfo:' . $name;

			if ($name !== '' && $name === $hub->fail_addinfo_for) {
				return false;
			}

			$hub->infos[$name][] = array(
				'name' => isset($args[1]) ? strval($args[1]) : '',
				'type' => isset($args[2]) ? intval($args[2]) : 0,
				'value' => isset($args[3]) ? strval($args[3]) : '',
			);
			return 1;
		}
		if ($func === 'addBind') {
			$hub->calls[] = 'addBind:' . strval($args[0]);
			return $hub->addbind_ret;
		}
	}

	return false;
}

$GLOBALS['cs_clean_called'] = 0;

function apicall($mod, $func, $args = array())
{
	if ($mod === 'nodes' && $func === 'makeWhm') {
		return new CdnSlaveTestWhm();
	}
	if ($mod === 'vhost' && $func === 'cleanCache') {
		$GLOBALS['cs_clean_called']++;
		return true;
	}

	return true;
}

require_once $web . '/framework/api/cdnSlave.api.php';
require_once $web . '/framework/api/cdnPrimary.api.php';
require_once $web . '/framework/dao.php';
require_once $web . '/framework/dao/vhost.dao.php';
require_once $web . '/framework/dao/vhostinfo.dao.php';

$pass = 0;
$fail = 0;
function csc_check($label, $actual, $expected = true)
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

function csc_rmdir($dir)
{
	if (!is_dir($dir)) {
		return;
	}

	$items = @scandir($dir);

	if (is_array($items)) {
		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}

			$path = $dir . '/' . $item;

			if (is_dir($path)) {
				csc_rmdir($path);
			}
			else {
				@unlink($path);
			}
		}
	}

	@rmdir($dir);
}

function csc_tmp_files($cdn_dir)
{
	/* 临时文件改为随机名（防站点目录预置软链写穿），命名形如
	 * <name>.xml.tmp.<pid>.<rand>，不能再以 .cdn-* 前缀判断残留。 */
	$left = array();
	$names = glob(rtrim($cdn_dir, '/') . '/*.tmp.*');

	if (is_array($names)) {
		$left = $names;
	}

	return $left;
}

$tmp = rtrim(sys_get_temp_dir(), '/') . '/np_csc_' . getmypid() . '_' . mt_rand(1000, 9999);
$webftp_dir = $tmp . '/webftp';
$cdn_dir = $tmp . '/cdn';
@mkdir($webftp_dir, 0700, true);
@mkdir($cdn_dir, 0700, true);
$GLOBALS['safe_dir'] = $webftp_dir . '/';
$hub = $GLOBALS['cs_hub'];

function csc_entry($name, $uid = 'u1', $extra = array())
{
	$entry = array(
		'v' => array('name' => $name, 'uid' => $uid, 'port' => 0, 'ip' => '1.2.3.4'),
		'info' => array(array('name' => $name . '.example.com', 'type' => 0, 'value' => 'http://1.2.3.4:0/')),
		'access' => base64_encode('<vh name="' . $name . '"/>'),
	);

	foreach ($extra as $k => $v) {
		$entry[$k] = $v;
	}

	return $entry;
}

$slave = new CdnSlaveAPI();

/* ── 1. A/B：事务失败回滚时不得覆盖/删除正在使用的 CDN 文件 ───────────── */
$old_xml = $cdn_dir . '/@m1_site1.xml';
file_put_contents($old_xml, 'OLD-ACCESS');
$hub->reset();
$hub->vhosts['@m1_site1'] = array('name' => '@m1_site1', 'access' => '@m1_site1.xml', 'uid' => 'old');
$hub->commit_ret = false;

$r = $slave->sync('m1', array(csc_entry('site1', 'u2')), array(), array());
csc_check('提交失败返回 success=false 且报事务失败',
	is_array($r) && $r['success'] === false && count($r['errors']) > 0
	&& strpos(implode(';', $r['errors']), '数据库事务失败') !== false);
csc_check('提交失败回滚后数据库旧站点恢复',
	isset($hub->vhosts['@m1_site1']) && $hub->vhosts['@m1_site1']['uid'] === 'old');
csc_check('提交失败回滚后旧 access 文件内容未被覆盖',
	file_get_contents($old_xml) === 'OLD-ACCESS');
csc_check('提交失败回滚后不残留 .cdn-* 临时文件',
	count(csc_tmp_files($cdn_dir)) === 0);
csc_check('提交失败流程包含 rollback 且未执行 reload',
	in_array('rollback', $hub->calls, true) && count($hub->reload_names) === 0);

$del_file = $cdn_dir . '/@m1_site1.crt';
file_put_contents($del_file, 'CERT');
$hub->reset();
$hub->vhosts['@m1_site1'] = array('name' => '@m1_site1', 'certificate' => '@m1_site1.crt');
$hub->commit_ret = false;
$r = $slave->sync('m1', array(), array('site1'), array());
csc_check('删除事务提交失败时文件保留',
	$r['success'] === false && is_file($old_xml) && file_get_contents($old_xml) === 'OLD-ACCESS'
	&& is_file($del_file));
csc_check('删除事务提交失败后站点仍在库中', isset($hub->vhosts['@m1_site1']));

/* ── 2. C：提交成功后才真正落盘（新建/覆盖/删除） ──────────────────── */
$hub->reset();
$r = $slave->sync('m1', array(csc_entry('site2', 'u3')), array(), array());
csc_check('成功同步返回 success=true 且 synced=1',
	$r['success'] === true && $r['synced'] === 1 && $r['deleted'] === 0);
$new_xml = $cdn_dir . '/@m1_site2.xml';
csc_check('提交成功后 access 文件已落盘且内容正确',
	is_file($new_xml) && file_get_contents($new_xml) === '<vh name="site2"/>');
csc_check('提交成功后无临时文件残留', count(csc_tmp_files($cdn_dir)) === 0);
csc_check('成功站点进入 reload_vh 名单',
	count($hub->reload_names) === 1 && $hub->reload_names[0] === '@m1_site2,');
csc_check('uid 正常拼接为 cdn<node>_<uid>',
	isset($hub->vhosts['@m1_site2']) && $hub->vhosts['@m1_site2']['uid'] === 'cdnm1_u3');

$hub->reset();
$hub->vhosts['@m1_site2'] = array('name' => '@m1_site2');
$r = $slave->sync('m1', array(), array('site2'), array());
csc_check('成功删除返回 deleted=1 且 access 文件被清理',
	$r['success'] === true && $r['deleted'] === 1 && !is_file($new_xml)
	&& !isset($hub->vhosts['@m1_site2']));
csc_check('删除后 reload_vh 名单包含被删站点',
	count($hub->reload_names) === 1 && $hub->reload_names[0] === '@m1_site2,');

/* ── 3. D：失败站点清理 vhost 主行 + 不发布其文件 ───────────────────── */
$hub->reset();
$hub->fail_addinfo_for = '@m1_badsite';
$r = $slave->sync('m1', array(csc_entry('badsite')), array(), array());
csc_check('域名写入失败返回 success=false',
	$r['success'] === false && strpos(implode(';', $r['errors']), '写入站点域名失败') !== false);
csc_check('域名写入失败时 vhost 主行被清理（不残留残缺站点）',
	!isset($hub->vhosts['@m1_badsite']) && !isset($hub->infos['@m1_badsite']));
csc_check('域名写入失败时该站点 access 文件不会被发布',
	!is_file($cdn_dir . '/@m1_badsite.xml') && count(csc_tmp_files($cdn_dir)) === 0);
csc_check('失败站点不进入 reload_vh 名单', count($hub->reload_names) === 0);

$hub->reset();
$hub->get_vhost_mode = 'fail';
$r = $slave->sync('m1', array(csc_entry('ghost')), array(), array());
csc_check('回查站点失败时清理主行并报错',
	$r['success'] === false && strpos(implode(';', $r['errors']), '写入站点失败') !== false
	&& !isset($hub->vhosts['@m1_ghost']) && !is_file($cdn_dir . '/@m1_ghost.xml'));

$hub->reset();
$hub->addbind_ret = false;
$r = $slave->sync('m1', array(csc_entry('portsite', 'u1', array('v' => array('name' => 'portsite', 'uid' => 'u1', 'port' => 8443, 'ip' => '1.2.3.4')))), array(), array());
csc_check('端口绑定失败时清理站点主行与域名',
	$r['success'] === false && strpos(implode(';', $r['errors']), '写入站点端口失败') !== false
	&& !isset($hub->vhosts['@m1_portsite']) && !isset($hub->infos['@m1_portsite'])
	&& !is_file($cdn_dir . '/@m1_portsite.xml'));

/* ── 4. E：混合批次中成功站点照常提交，reload 仅含成功站点 ─────────── */
$hub->reset();
$hub->fail_addinfo_for = '@m1_mixbad';
$r = $slave->sync('m1', array(csc_entry('mixgood'), csc_entry('mixbad')), array(), array());
csc_check('混合批次部分成功：success=false 但成功站点已提交',
	$r['success'] === false && $r['synced'] === 1
	&& isset($hub->vhosts['@m1_mixgood']) && !isset($hub->vhosts['@m1_mixbad']));
csc_check('混合批次 reload 名单只含成功站点',
	count($hub->reload_names) === 1 && $hub->reload_names[0] === '@m1_mixgood,');
csc_check('混合批次成功站点文件存在，失败站点文件不存在',
	is_file($cdn_dir . '/@m1_mixgood.xml') && !is_file($cdn_dir . '/@m1_mixbad.xml')
	&& count(csc_tmp_files($cdn_dir)) === 0);

/* ── 5. F：删除写库失败必须抛错回滚，不能继续提交或删文件 ──────────── */
$keep = $cdn_dir . '/@m1_keepsite.xml';
file_put_contents($keep, 'KEEP');
$hub->reset();
$hub->vhosts['@m1_keepsite'] = array('name' => '@m1_keepsite');
$hub->del_vhost_mode = 'fail';
$r = $slave->sync('m1', array(), array('keepsite'), array());
csc_check('delVhost 返回 false 时抛错回滚并保留站点与文件',
	$r['success'] === false && in_array('rollback', $hub->calls, true)
	&& isset($hub->vhosts['@m1_keepsite']) && is_file($keep)
	&& !in_array('commit', $hub->calls, true));
$hub->reset();
$hub->vhosts['@m1_keepsite'] = array('name' => '@m1_keepsite');
$hub->del_allinfo_ret = false;
$r2 = $slave->sync('m1', array(), array('keepsite'), array());
csc_check('delAllInfo 返回 false 时同样回滚并保留文件',
	$r2['success'] === false && in_array('rollback', $hub->calls, true)
	&& isset($hub->vhosts['@m1_keepsite']) && is_file($keep));

/* 删除不存在的站点（DEL 影响 0 行）不算失败 */
$hub->reset();
$hub->del_vhost_mode = 'zero';
$r = $slave->sync('m1', array(), array('nosite'), array());
csc_check('删除 0 行（站点本就不存在）视为成功且不误报',
	$r['success'] === true && $r['deleted'] === 1);

/* 缓存清理 URL：控制字符提前拒绝（否则会进入错误消息破坏 WHM XML 响应） */
$GLOBALS['cs_clean_called'] = 0;
$r = $slave->sync('m1', array(), array(), array("http://a.example/\x01bad"));
csc_check('缓存清理 URL 含控制字符被拒绝且不调用 cleanCache',
	$r['success'] === false && $r['purged'] === 0
	&& strpos(implode(';', $r['errors']), '忽略非法缓存清理 URL') !== false
	&& $GLOBALS['cs_clean_called'] === 0);

$r = $slave->sync('m1', array(), array(), array('http://a.example/ok'));
csc_check('合法缓存清理 URL 正常下发且 purged 计数正确',
	$r['success'] === true && $r['purged'] === 1 && $GLOBALS['cs_clean_called'] === 1);

/* ── 6. G：uid 载荷为数组/含非法字符时清洗且不产生告警 ─────────────── */
$warns = array();
set_error_handler(function ($no, $str) use (&$warns) {
	$warns[] = $str;
	return true;
});
$hub->reset();
$r = $slave->sync('m1', array(csc_entry('uidarr', array('x'))), array(), array());
$u1 = isset($hub->vhosts['@m1_uidarr']) ? $hub->vhosts['@m1_uidarr']['uid'] : '';
csc_check('uid 数组载荷降级为 0 且无告警',
	$r['success'] === true && $u1 === 'cdnm1_0' && count($warns) === 0);

$hub->reset();
$r = $slave->sync('m1', array(csc_entry('uidbad', " ../x y\tz")), array(), array());
$u2 = isset($hub->vhosts['@m1_uidbad']) ? $hub->vhosts['@m1_uidbad']['uid'] : '';
csc_check('uid 含空白/斜杠被清洗掉',
	$r['success'] === true && $u2 !== '' && !preg_match('/[\s\/\\\\]/', $u2)
	&& strpos($u2, 'cdnm1_') === 0);
restore_error_handler();

/* ── 7. H：主节点分片 JSON 批次 ─────────────────────────────────────── */
$rc = new ReflectionClass('CdnPrimaryAPI');
$primary = $rc->newInstanceWithoutConstructor();
$m = $rc->getMethod('splitJsonBatches');

if (PHP_VERSION_ID < 80100) {
	$m->setAccessible(true);
}

$items = array();
for ($i = 0; $i < 250; ++$i) {
	$items[] = array('name' => 'v' . $i, 'pad' => str_repeat('x', 100));
}
$batches = $m->invoke($primary, $items, 100, 1048576);
$merged = array();
$all_json_ok = true;

foreach ($batches as $b) {
	$decoded = json_decode($b, true);

	if (!is_array($decoded)) {
		$all_json_ok = false;
		continue;
	}

	foreach ($decoded as $d) {
		$merged[] = $d;
	}
}

csc_check('按条数分片：250 条 / 每批 100 → 3 批且每批合法 JSON',
	$all_json_ok && count($batches) === 3 && count($merged) === 250
	&& count(json_decode($batches[0], true)) === 100
	&& count(json_decode($batches[1], true)) === 100
	&& count(json_decode($batches[2], true)) === 50);
csc_check('分片合并后内容与原始条目完全一致', $merged === $items);

$big = array(array('name' => 'a', 'data' => str_repeat('y', 600)), array('name' => 'b', 'data' => str_repeat('z', 600)));
$by_bytes = $m->invoke($primary, $big, 100, 900);
csc_check('按字节上限分片：两条大载荷拆成 2 批',
	is_array($by_bytes) && count($by_bytes) === 2
	&& json_decode($by_bytes[0], true) === array($big[0])
	&& json_decode($by_bytes[1], true) === array($big[1]));

$single_huge = array(array('name' => 'huge', 'data' => str_repeat('q', 2000)));
$huge_batches = $m->invoke($primary, $single_huge, 100, 500);
csc_check('单条超过字节上限仍独立成批（不丢弃数据）',
	is_array($huge_batches) && count($huge_batches) === 1
	&& json_decode($huge_batches[0], true) === $single_huge);

$empty_batches = $m->invoke($primary, array(), 100, 4096);
csc_check('空输入返回空批次数组', $empty_batches === array());

$bad_utf8 = array(array('name' => "\xB1\x31"));
$bad_ret = $m->invoke($primary, $bad_utf8, 100, 4096);
csc_check('非法 UTF-8 导致 json_encode 失败时返回 false', $bad_ret === false);

/* ── 8. I：vhost.dao listCdnVhost 前缀转义 ──────────────────────────── */
class CdnSyncVhostDaoProbe extends VhostDAO
{
	public $last_where = '';

	public function select($fields, $where = '', $type = 'rows', $order = '')
	{
		$this->last_where = $where;
		return array();
	}
}

$dao = new CdnSyncVhostDaoProbe();
$dao->listCdnVhost("@m1_' OR '1'='1", array('name'));
csc_check('listCdnVhost 对前缀做 daddslashes 转义',
	strpos($dao->last_where, "''") !== false
	&& strpos($dao->last_where, "' OR '1'='1") === false);

/* ── 8b. K：vhostinfo getAllMap 批量预取（消除全量同步 N+1） ────────── */
class CdnSyncVhostInfoDaoProbe extends VhostinfoDAO
{
	public $wheres = array();
	public $rows = array();
	public $ret_false = false;

	public function select($fields, $where = '', $type = 'rows', $order = '')
	{
		$this->wheres[] = $where;

		if ($this->ret_false) {
			return false;
		}

		return $this->rows;
	}
}

$info_dao = new CdnSyncVhostInfoDaoProbe();
$info_dao->rows = array(
	array('vhost' => 's1', 'type' => 0, 'name' => 'a.example', 'value' => 'http://1.2.3.4/'),
	array('vhost' => 's2', 'type' => 0, 'name' => 'b.example', 'value' => 'http://1.2.3.5/'),
	array('vhost' => 's1', 'type' => 1, 'name' => '404', 'value' => '/404.html'),
	array('no_vhost' => 'x'),
);
$map = $info_dao->getAllMap(array('s1', 's2', "s'3", ''));
csc_check('getAllMap 单条 IN 查询取回并按站点分组',
	count($info_dao->wheres) === 1
	&& strpos($info_dao->wheres[0], "`vhost` IN ('s1','s2','s''3')") !== false
	&& count($map['s1']) === 2 && count($map['s2']) === 1
	&& !isset($map['s3']));

$info_dao = new CdnSyncVhostInfoDaoProbe();
$many = array();
for ($i = 0; $i < 501; ++$i) {
	$many[] = 'site' . $i;
}
$info_dao->getAllMap($many);
csc_check('getAllMap 超过 500 站点自动分片（2 条 SQL）', count($info_dao->wheres) === 2);

$info_dao = new CdnSyncVhostInfoDaoProbe();
csc_check('getAllMap 空输入不执行 SQL 返回空数组',
	$info_dao->getAllMap(array()) === array() && count($info_dao->wheres) === 0);

$info_dao = new CdnSyncVhostInfoDaoProbe();
$info_dao->ret_false = true;
csc_check('getAllMap 查询失败安全返回空数组', $info_dao->getAllMap(array('s1')) === array());

/* ── 9. J：源码接线断言 ─────────────────────────────────────────────── */
$slave_src = (string) @file_get_contents($web . '/framework/api/cdnSlave.api.php');
$primary_src = (string) @file_get_contents($web . '/framework/api/cdnPrimary.api.php');
$dao_src = (string) @file_get_contents($web . '/framework/dao/vhost.dao.php');

csc_check('cdnSlave 落盘操作延迟到 commit 之后（暂存队列 + flush + discard）',
	strpos($slave_src, 'private $pending_ops = array();') !== false
	&& strpos($slave_src, 'flushPendingOps()') !== false
	&& strpos($slave_src, 'discardPendingOpsSince($mark)') !== false
	&& strpos($slave_src, 'private function cleanupFailedVhost(') !== false);
csc_check('cdnSlave 不再在事务内直接 unlink/rename 目标文件',
	strpos($slave_src, "foreach (\$files as \$f) {\n\t\t\t\$this->pending_ops[] = array('type' => 'unlink'") !== false
	&& strpos($slave_src, "if (!@rename(\$tmp, \$target))") === false);
csc_check('cdnPrimary 分片推送接线（常量 + splitJsonBatches + 多批次循环）',
	strpos($primary_src, 'const MAX_SYNC_BATCH_ITEMS') !== false
	&& strpos($primary_src, 'const MAX_SYNC_BATCH_BYTES') !== false
	&& strpos($primary_src, 'private function splitJsonBatches(') !== false
	&& strpos($primary_src, '$sync_batches = $this->splitJsonBatches(') !== false
	&& strpos($primary_src, 'foreach ($work as $batch)') !== false);
csc_check('cdnPrimary 批量预取 vhostinfo 接线（getAllMap + load_vhost_info 传 map）',
	strpos($primary_src, "daocall('vhostinfo', 'getAllMap', array(\$wanted))") !== false
	&& strpos($primary_src, '$this->load_vhost_info($name, $vhs, $info_map)') !== false
	&& strpos($primary_src, 'private function load_vhost_info($name, $vhs, $info_map = null)') !== false
	&& strpos($primary_src, 'if (is_array($info_map)) {') !== false);
csc_check('主/从两端缓存清理 URL 控制字符拒绝接线',
	strpos($primary_src, "preg_match('/[\\x00-\\x20\\x7f]/', \$target)") !== false
	&& strpos($primary_src, "preg_match('/[\\x00-\\x20\\x7f]/', \$u)") !== false
	&& strpos($slave_src, "preg_match('/[\\x00-\\x20\\x7f]/', \$u)") !== false);
csc_check('vhost.dao listCdnVhost 使用 daddslashes',
	strpos($dao_src, '$this->daddslashes((string) $prefix)') !== false);

csc_rmdir($tmp);

printf("\nPHP cdn_sync_consistency_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
