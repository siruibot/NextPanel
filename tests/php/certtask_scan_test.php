<?php
/**
 * 证书分发任务每分钟 cron 扫描的 N×M 查询优化回归。
 *
 * CerttaskAPI::scanCertChanges() 由 cron 每分钟执行，需要遍历「持有证书的
 * 站点 × 所有辅节点」。旧实现最内层每对都调用一次
 * daocall('certtask','findByVhostNode')，产生 站点数×节点数 次 SQLite 查询
 * 与一次 upsert 内的重复查询；站点与节点稍多就形成每分钟持续负载。
 * 优化后一次 getScanIndex() 取回全部 (vhost,node,status,mtime) 建立内存索引，
 * 只有真正需要 upsert 的 (站点,节点) 才再查库。
 *
 * 同时覆盖 CerttaskDAO::getScanIndex() 的索引构建与畸形行跳过。
 */
$root = dirname(__DIR__, 2);

if (!defined('DBPRE')) {
	define('DBPRE', '');
}

if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}

$GLOBALS['cts_calls'] = array();
$GLOBALS['cts_nodes'] = array();
$GLOBALS['cts_vhosts'] = array();
$GLOBALS['cts_index'] = array();
$GLOBALS['cts_find_calls'] = 0;
$GLOBALS['cts_insert_calls'] = 0;
$GLOBALS['cts_update_calls'] = 0;

if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$GLOBALS['cts_calls'][] = $module . '.' . $method;

		if ($module === 'vhost' && $method === 'getVhost') {
			if (!empty($GLOBALS['cts_lookup_error'])) throw new RuntimeException('fixture lookup');
			return $GLOBALS['cts_event_vhost'];
		}
		if ($module === 'manynode' && $method === 'get') {
			return $GLOBALS['cts_nodes'];
		}

		if ($module === 'vhost' && $method === 'listVhostNotcdn') {
			return $GLOBALS['cts_vhosts'];
		}

		if ($module === 'certtask' && $method === 'getScanIndex') {
			return $GLOBALS['cts_index'];
		}

		if ($module === 'certtask' && $method === 'findByVhostNode') {
			++$GLOBALS['cts_find_calls'];
			if (isset($GLOBALS['cts_event_pairs'])) {
				$GLOBALS['cts_event_pairs'][] = $args;
				if ($args[1] === 'broken') throw new RuntimeException('fixture node');
			}
			$key = strval($args[0]) . "\x1f" . strval($args[1]);
			return isset($GLOBALS['cts_index'][$key]) ? $GLOBALS['cts_index'][$key] : false;
		}

		if ($module === 'certtask' && $method === 'insertTask') {
			++$GLOBALS['cts_insert_calls'];
			return 777;
		}

		if ($module === 'certtask' && $method === 'updateTask') {
			++$GLOBALS['cts_update_calls'];
			return true;
		}

		if ($module === 'certtask' && $method === 'addLog') {
			return true;
		}

		return false;
	}
}

require_once $root . '/data/kangle/nodewww/webftp/framework/lib/pathguard.php';
require_once $root . '/data/kangle/nodewww/webftp/framework/api.php';
require_once $root . '/data/kangle/nodewww/webftp/framework/api/certtask.api.php';
require_once $root . '/data/kangle/nodewww/webftp/framework/dao.php';
require_once $root . '/data/kangle/nodewww/webftp/framework/dao/certtask.dao.php';

$pass = 0;
$fail = 0;
function cts_check($label, $actual, $expected = true)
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

/* ── A. CerttaskDAO::getScanIndex() ────────────────────────────── */
class CountingCerttaskDAO extends CerttaskDAO
{
	public $select_rows = array();
	public $select_queries = array();

	protected function executex($sql, $type = 'result')
	{
		$sql = trim($sql);

		if (stripos($sql, 'select') === 0) {
			$this->select_queries[] = $sql;
			return $this->select_rows;
		}

		return 0;
	}
}

$dao = new CountingCerttaskDAO();
$dao->select_rows = array(
	array('vhost' => 'vh1', 'node' => 'n1', 'status' => 'success', 'mtime' => 1234),
	array('vhost' => 'vh2', 'node' => 'n2', 'status' => 'pending', 'mtime' => 5678),
	array('vhost' => '', 'node' => 'bad'),
	array('vhost' => 'no-node'),
	'not-a-row',
);

$idx = null;
try {
	$idx = $dao->getScanIndex();
}
catch (Throwable $e) {
	$idx = null;
}

cts_check('getScanIndex 返回索引数组', is_array($idx));
cts_check('索引以 vhost/node 为键并保留状态与 mtime',
	is_array($idx)
	&& isset($idx["vh1\x1fn1"], $idx["vh2\x1fn2"])
	&& $idx["vh1\x1fn1"]['status'] === 'success'
	&& intval($idx["vh1\x1fn1"]['mtime']) === 1234
	&& $idx["vh2\x1fn2"]['status'] === 'pending');
cts_check('畸形行（缺字段/非数组）被跳过', is_array($idx) && count($idx) === 2);
cts_check('getScanIndex 只发出 1 条 SELECT', count($dao->select_queries) === 1);

// A successful empty query is distinct from a failed query.
$dao->select_rows = array();
cts_check('空索引可用于首次调度', $dao->getScanIndex() === array());
$dao->select_rows = false;
cts_check('查询失败不能伪装成空索引', $dao->getScanIndex() === false);
$dao->select_rows = array(array('vhost' => 'vh1', 'node' => 'n1', 'status' => 'pending', 'mtime' => 2));
cts_check('查询失败后下一轮可以恢复', count($dao->getScanIndex()) === 1);

// PDO exception mode must not interrupt processing of already queued work.
class ThrowingScanDAO extends CountingCerttaskDAO
{
	protected function executex($sql, $type = 'result')
	{
		if (stripos(trim($sql), 'select') === 0) {
			throw new PDOException('fixture: index read failed');
		}
		return parent::executex($sql, $type);
	}
}
$failure = null;
try {
	$failure = (new ThrowingScanDAO())->getScanIndex();
} catch (PDOException $e) {
	$failure = 'exception';
}
cts_check('数据库异常和查询返回 false 采用同一失败标记', $failure === false);

/* ── B. scanCertChanges() 扫描查询次数 ─────────────────────────── */
$tmp = sys_get_temp_dir() . '/np-ctscan-' . getmypid();
@mkdir($tmp, 0700, true);
file_put_contents($tmp . '/ssl.crt', 'crt');
file_put_contents($tmp . '/ssl.key', 'key');
touch($tmp . '/ssl.crt', 5000);
touch($tmp . '/ssl.key', 5000);

$GLOBALS['cts_nodes'] = array(array('name' => 'n1'), array('name' => 'n2'));
$GLOBALS['cts_vhosts'] = array(
	array('name' => 'vh1', 'doc_root' => $tmp, 'certificate' => 'ssl.crt', 'certificate_key' => 'ssl.key'),
	array('name' => 'vh2', 'doc_root' => $tmp, 'certificate' => '', 'certificate_key' => ''),
);

$api = new CerttaskAPI();
$m = new ReflectionMethod('CerttaskAPI', 'scanCertChanges');
$m->setAccessible(true);

function cts_reset_counters()
{
	$GLOBALS['cts_calls'] = array();
	$GLOBALS['cts_find_calls'] = 0;
	$GLOBALS['cts_insert_calls'] = 0;
	$GLOBALS['cts_update_calls'] = 0;
}

// 场景 1：两个任务都是 success 且 mtime 比证书新 → 无变更，不应查库
$GLOBALS['cts_index'] = array(
	"vh1\x1fn1" => array('id' => 11, 'vhost' => 'vh1', 'node' => 'n1', 'status' => 'success', 'mtime' => 9000),
	"vh1\x1fn2" => array('id' => 12, 'vhost' => 'vh1', 'node' => 'n2', 'status' => 'success', 'mtime' => 9000),
);
cts_reset_counters();
$touched = $m->invoke($api);
cts_check('无变更时返回 0', $touched === 0);
cts_check('无变更时只调用 1 次 getScanIndex',
	in_array('certtask.getScanIndex', $GLOBALS['cts_calls'], true)
	&& count(array_keys($GLOBALS['cts_calls'], 'certtask.getScanIndex', true)) === 1);
cts_check('无变更时不再逐对调用 findByVhostNode（N×M 消除）', $GLOBALS['cts_find_calls'] === 0);

// 场景 2：n1 的 success mtime 早于证书 mtime → 应重置任务
$GLOBALS['cts_index'] = array(
	"vh1\x1fn1" => array('id' => 11, 'vhost' => 'vh1', 'node' => 'n1', 'status' => 'success', 'mtime' => 1000),
	"vh1\x1fn2" => array('id' => 12, 'vhost' => 'vh1', 'node' => 'n2', 'status' => 'success', 'mtime' => 9000),
);
cts_reset_counters();
$touched = $m->invoke($api);
cts_check('证书更新时重开对应任务（返回 1）', $touched === 1);
cts_check('重开走 updateTask 且仅 1 次', $GLOBALS['cts_update_calls'] === 1);
cts_check('仅被命中的那一对在 upsert 内查库（findByVhostNode=1）',
	$GLOBALS['cts_find_calls'] === 1);

// 场景 3：n2 尚无任务记录 → 只对它新建
$GLOBALS['cts_index'] = array(
	"vh1\x1fn1" => array('id' => 11, 'vhost' => 'vh1', 'node' => 'n1', 'status' => 'success', 'mtime' => 9000),
);
cts_reset_counters();
$touched = $m->invoke($api);
cts_check('首见持证站点时为缺失节点建任务（返回 1）', $touched === 1);
cts_check('缺失节点走 insertTask 且仅 1 次', $GLOBALS['cts_insert_calls'] === 1);
cts_check('缺失节点场景 findByVhostNode 仅 upsert 内 1 次', $GLOBALS['cts_find_calls'] === 1);

// 同一个逻辑节点即使重复出现也只能调度一次。
$GLOBALS['cts_nodes'][] = array('name' => 'n2');
$GLOBALS['cts_nodes'][] = array('name' => '');
cts_reset_counters();
$touched = $m->invoke($api);
cts_check('未建任务的重复节点仅调度一次', $touched === 1 && $GLOBALS['cts_insert_calls'] === 1 && $GLOBALS['cts_find_calls'] === 1);

$GLOBALS['cts_index'] = array(
	"vh1\x1fn1" => array('id' => 11, 'vhost' => 'vh1', 'node' => 'n1', 'status' => 'pending', 'mtime' => 1000),
	"vh1\x1fn2" => array('id' => 12, 'vhost' => 'vh1', 'node' => 'n2', 'status' => 'success', 'mtime' => 9000),
);
cts_check('能单独更改测试文件的修改时间', touch($tmp . '/ssl.key', 12000));
cts_reset_counters();
$touched = $m->invoke($api);
cts_check('仅密钥更新：不重开 pending，且 success 只更新一次', $touched === 1 && $GLOBALS['cts_update_calls'] === 1 && $GLOBALS['cts_find_calls'] === 1);
$GLOBALS['cts_nodes'] = array(array('name' => 'n1'), array('name' => 'n2'));

// 场景 4：索引接口返回非数组时安全降级（不抛错）
$GLOBALS['cts_index'] = false;
cts_reset_counters();
$touched = null;
try {
	$touched = $m->invoke($api);
}
catch (Throwable $e) {
	$touched = null;
}
cts_check('索引异常时跳过本轮扫描，不重置已有任务', $touched === 0
	&& $GLOBALS['cts_find_calls'] === 0 && $GLOBALS['cts_insert_calls'] === 0 && $GLOBALS['cts_update_calls'] === 0);

$valid = $GLOBALS['cts_vhosts'][0];
$GLOBALS['cts_index'] = array();
$GLOBALS['cts_vhosts'] = array($valid, $valid);
cts_reset_counters();
$touched = $m->invoke($api);
cts_check('索引恢复且为空：每个站点节点组合只创建一次', $touched === 2
	&& $GLOBALS['cts_find_calls'] === 2 && $GLOBALS['cts_insert_calls'] === 2);

$missingKey = array_merge($valid, array('certificate_key' => 'not-yet-written.key'));
$missingCert = array_merge($valid, array('certificate' => 'not-yet-written.crt'));
$GLOBALS['cts_vhosts'] = array($missingKey, $missingCert);
cts_reset_counters();
$touched = $m->invoke($api);
cts_check('未成对的证书文件不触发任务', $touched === 0 && !$GLOBALS['cts_find_calls'] && !$GLOBALS['cts_insert_calls']);
cts_check('无完整文件对时不读取任务表', !in_array('certtask.getScanIndex', $GLOBALS['cts_calls'], true));

$GLOBALS['cts_vhosts'] = array($missingKey, $valid);
cts_reset_counters();
$touched = $m->invoke($api);
cts_check('不完整记录不遮蔽后续有效站点', $touched === 2 && $GLOBALS['cts_insert_calls'] === 2);

// 扫描和写入按同一名称匹配，清单内重复行不得清空既有退避时间。
$GLOBALS['cts_nodes'] = array(array('name'=>' n1 '), array('name'=>'n1'), array('name'=>'  '));
$GLOBALS['cts_vhosts'] = array($valid, array_merge($valid, array('name'=>' vh1 ')));
$GLOBALS['cts_index'] = array("vh1\x1fn1"=>array('id'=>11, 'status'=>'failed', 'mtime'=>1000));
cts_reset_counters();
$touched = $m->invoke($api);
cts_check('首尾空白不重置退避中的任务', $touched === 0 && !$GLOBALS['cts_find_calls']
    && !$GLOBALS['cts_update_calls'] && !$GLOBALS['cts_insert_calls']);
$GLOBALS['cts_index'] = array();
cts_reset_counters();
$touched = $m->invoke($api);
cts_check('缺失任务只创建一次', $touched === 1 && $GLOBALS['cts_find_calls'] === 1 && $GLOBALS['cts_insert_calls'] === 1);
$GLOBALS['cts_vhosts'] = array(array_merge($valid, array('name'=>" \t")));
cts_reset_counters();
cts_check('全空白站点不读取任务表', $m->invoke($api) === 0 && !in_array('certtask.getScanIndex', $GLOBALS['cts_calls'], true));
$GLOBALS['cts_nodes'] = array(array('name'=>" \t"), array('name'=>false), array('name'=>array()), null);
cts_reset_counters();
cts_check('空节点清单不读取站点或任务表', $m->invoke($api) === 0
    && !in_array('vhost.listVhostNotcdn', $GLOBALS['cts_calls'], true)
    && !in_array('certtask.getScanIndex', $GLOBALS['cts_calls'], true));

// 即时事件入口：只记录调用，不接触实际节点。
$eventSite = array_merge($valid, array('name'=>' vh1 ', 'cdn'=>0));
$GLOBALS['cts_event_vhost'] = $eventSite;
$GLOBALS['cts_nodes'] = array(array('name'=>' one '), array('name'=>'one'), array('name'=>'two'));
$GLOBALS['cts_index'] = array();
function cts_event($api, $site) {
	cts_reset_counters();
	$GLOBALS['cts_event_pairs'] = array();
	set_error_handler(function ($level, $message) { throw new ErrorException($message, 0, $level); });
	try {
		return $api->onCertOrCdnChanged($site);
	} catch (Throwable $e) {
		return -1;
	} finally {
		restore_error_handler();
	}
}
cts_check('变更钩子按归一化名称只调度一次', cts_event($api, array('name'=>' vh1 ')) === 2
	&& $GLOBALS['cts_event_pairs'] === array(array('vh1','one'),array('vh1','two')) && $GLOBALS['cts_insert_calls'] === 2);
$GLOBALS['cts_nodes'] = array(null, array(), 'bad', array('name'=>array()), array('name'=>true), array('name'=>'  '), array('name'=>'two'));
cts_check('异常节点记录不遮蔽后续有效节点', cts_event($api, 'vh1') === 1 && $GLOBALS['cts_event_pairs'] === array(array('vh1','two')));
$GLOBALS['cts_nodes'] = array(array('name'=>'broken'),array('name'=>'two'));
cts_check('单节点异常不阻止后续入队', cts_event($api, 'vh1') === 1 && $GLOBALS['cts_find_calls'] === 2 && $GLOBALS['cts_insert_calls'] === 1);
$GLOBALS['cts_lookup_error'] = true;
cts_check('查询异常不从钩子外抛', cts_event($api, 'vh1') === 0 && !$GLOBALS['cts_find_calls']);
$GLOBALS['cts_lookup_error'] = false;
$GLOBALS['cts_nodes'] = array(array('name'=>'one'));
foreach (array(array('certificate'=>''), array('certificate_key'=>" \t"), array('certificate'=>array()),
	array('name'=>' @mirror '), array('cdn'=>1)) as $i => $change) {
	$GLOBALS['cts_event_vhost'] = array_merge($eventSite, $change);
	cts_check('无效证书配置或镜像行不读取节点清单 ' . $i, cts_event($api, 'vh1') === 0
		&& !in_array('manynode.get', $GLOBALS['cts_calls'], true) && !$GLOBALS['cts_find_calls']);
}
$GLOBALS['cts_event_vhost'] = $eventSite;
cts_check('嵌套名称不触发站点查询', cts_event($api, array('name'=>array('bad'))) === 0 && !$GLOBALS['cts_calls']);
$GLOBALS['cts_index'] = array("vh1\x1fone"=>array('id'=>13,'status'=>'running','mtime'=>time()));
cts_check('执行中任务不产生重置写入', cts_event($api, 'vh1') === 1 && !$GLOBALS['cts_update_calls'] && !$GLOBALS['cts_insert_calls']);
unset($GLOBALS['cts_event_pairs']);
$GLOBALS['cts_vhosts'] = array(array_merge($valid, array('name'=>' @mirror ')), array_merge($valid, array('cdn'=>1)));
cts_reset_counters();
cts_check('扫描不为镜像站点读取索引', $m->invoke($api) === 0 && !in_array('certtask.getScanIndex', $GLOBALS['cts_calls'], true));

// 布尔值不能作为站点标识，但数字字符串 0 应保留。
$GLOBALS['cts_event_vhost'] = array_merge($eventSite, array('name'=>true));
cts_check('布尔站点名不转换为数字站点', cts_event($api, 'vh1') === 0 && !$GLOBALS['cts_event_pairs']);
$GLOBALS['cts_event_vhost'] = $eventSite;
$GLOBALS['cts_nodes'] = array(array('name'=>0), array('name'=>' 0 '), array('name'=>false));
$GLOBALS['cts_index'] = array();
cts_check('数字零名称保留并去重', cts_event($api, 'vh1') === 1 && $GLOBALS['cts_event_pairs'] === array(array('vh1','0')));
$GLOBALS['cts_vhosts'] = array(array_merge($valid, array('name'=>true)));
cts_reset_counters();
cts_check('扫描忽略布尔站点名', $m->invoke($api) === 0 && !in_array('certtask.getScanIndex', $GLOBALS['cts_calls'], true));
unset($GLOBALS['cts_event_pairs']);

// A transient index error must cost one read, not a per-pair lookup or write storm.
$GLOBALS['cts_nodes'] = array();
$GLOBALS['cts_vhosts'] = array();
for ($n = 0; $n < 12; ++$n) $GLOBALS['cts_nodes'][] = array('name' => 'node' . $n);
for ($v = 0; $v < 40; ++$v) $GLOBALS['cts_vhosts'][] = array_merge($valid, array('name' => 'site' . $v));
$GLOBALS['cts_index'] = false;
cts_reset_counters();
$touched = $m->invoke($api);
printf("index-error 40x12: touched=%d lookup=%d insert=%d update=%d\n", $touched,
	$GLOBALS['cts_find_calls'], $GLOBALS['cts_insert_calls'], $GLOBALS['cts_update_calls']);
cts_check('40 站点与 12 节点：索引异常不放大查询', $touched === 0
	&& count(array_keys($GLOBALS['cts_calls'], 'certtask.getScanIndex', true)) === 1
	&& !$GLOBALS['cts_find_calls'] && !$GLOBALS['cts_insert_calls'] && !$GLOBALS['cts_update_calls']);
// Reuse the same workload after recovery: no stale failure or per-pair reads.
$GLOBALS['cts_index'] = array();
foreach ($GLOBALS['cts_vhosts'] as $site) {
	foreach ($GLOBALS['cts_nodes'] as $node) {
		$key = $site['name'] . "\x1f" . $node['name'];
		$GLOBALS['cts_index'][$key] = array('status' => 'success', 'mtime' => 50000);
	}
}
cts_reset_counters();
$touched = $m->invoke($api);
cts_check('索引恢复后 480 个未变组合只读取一次索引，不逐对写入', $touched === 0
	&& count(array_keys($GLOBALS['cts_calls'], 'certtask.getScanIndex', true)) === 1
	&& !$GLOBALS['cts_find_calls'] && !$GLOBALS['cts_insert_calls'] && !$GLOBALS['cts_update_calls']);
$GLOBALS['cts_vhosts'] = array_fill(0, 40, $missingCert);
cts_reset_counters();
cts_check('无候选站点不读全量索引也不写库', $m->invoke($api) === 0
	&& !in_array('certtask.getScanIndex', $GLOBALS['cts_calls'], true) && !$GLOBALS['cts_find_calls']);

@unlink($tmp . '/ssl.crt');
@unlink($tmp . '/ssl.key');
@rmdir($tmp);

printf("\nPHP certtask_scan_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
