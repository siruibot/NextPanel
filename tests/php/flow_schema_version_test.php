<?php
/**
 * 流量库结构升级用 PRAGMA user_version 标记（低负载）。
 *
 * Flow::__construct() 在流量库已存在时每次都调用 upgrade()，后者无条件执行
 * 3 次 PRAGMA table_info(flow_hour/flow_day/flow_month)。流量库结构稳定后
 * 这些查询纯属重复开销（用户首页/后台流量页每次打开都触发）。
 *
 * 优化：init() 建表后、upgrade() 补列成功后写入 PRAGMA user_version；
 * 后续打开先读 user_version（1 次 PRAGMA），>= 当前版本直接跳过 3 次 table_info。
 * 旧库（user_version=0 且缺 flow_cache）仍会被正确补列并升级版本号。
 * 版本 2 额外为三张流量表建立 t 列索引（getAll/getListflow 按 t 过滤，
 * 避免每次流量排行页全表扫描）。
 */
$root = dirname(__DIR__, 2);
require_once $root . '/data/kangle/nodewww/webftp/framework/lib/flow.lib.php';

$tmp = sys_get_temp_dir() . '/np-flowschema-' . getmypid();
@mkdir($tmp, 0700, true);
$GLOBALS['safe_dir'] = $tmp . '/';

$pass = 0;
$fail = 0;
function flow_ver_check($label, $actual, $expected = true)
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

function flow_ver_read($file)
{
	$pdo = new PDO('sqlite:' . $file);
	$ver = intval($pdo->query('PRAGMA user_version')->fetchColumn());
	$cols = array();
	$st = $pdo->query('PRAGMA table_info(flow_day)');
	if ($st) {
		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$cols[] = $row['name'];
		}
	}
	$idx = array();
	foreach (array('flow_hour', 'flow_day', 'flow_month') as $tbl) {
		$st = $pdo->query('PRAGMA index_list(' . $tbl . ')');
		if ($st) {
			foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
				if (isset($row['name'])) {
					$idx[] = $row['name'];
				}
			}
		}
	}
	return array('ver' => $ver, 'cols' => $cols, 'idx' => $idx);
}

// 1. 新库：init 建表后应写入 user_version=2，包含 flow_cache 与三张表 t 索引
$flow_new = new Flow('new_flow.db');
$info_new = flow_ver_read($tmp . '/new_flow.db');
flow_ver_check('新建流量库包含 flow_cache 列', in_array('flow_cache', $info_new['cols'], true));
flow_ver_check('新建流量库写入结构版本 user_version=2', $info_new['ver'] === 2);
foreach (array('idx_flow_hour_t', 'idx_flow_day_t', 'idx_flow_month_t') as $index_name) {
	flow_ver_check('新建流量库存在索引 ' . $index_name, in_array($index_name, $info_new['idx'], true));
}
$flow_new_pdo = $flow_new->getPdo();
flow_ver_check('新建流量库启用 WAL 并发模式',
	strtolower(strval($flow_new_pdo->query('PRAGMA journal_mode')->fetchColumn())) === 'wal');
flow_ver_check('新建流量库 busy_timeout=5000（并发写锁退避）',
	intval($flow_new_pdo->query('PRAGMA busy_timeout')->fetchColumn()) === 5000);
flow_ver_check('新建流量库 synchronous=NORMAL（降低高频写入 fsync 负担）',
	intval($flow_new_pdo->query('PRAGMA synchronous')->fetchColumn()) === 1);

$flow_new_pdo->beginTransaction();
$flow_new_pdo->exec("CREATE TRIGGER block_insert BEFORE INSERT ON flow_day WHEN NEW.name='blocked' AND NEW.flow>0 BEGIN SELECT RAISE(ABORT,'blocked'); END");
$flow_new_pdo->exec("CREATE TRIGGER block_update BEFORE UPDATE ON flow_day WHEN NEW.name='blocked' BEGIN SELECT RAISE(ABORT,'blocked'); END");
flow_ver_check('拒写时报告失败', $flow_new->addFlow('flow_day', 'blocked', '20261216', 100), false);
flow_ver_check('首次拒写不残留零流量记录', (int)$flow_new_pdo->query("SELECT count(*) FROM flow_day WHERE name='blocked'")->fetchColumn(), 0);
$flow_new_pdo->exec("INSERT INTO flow_day(name,t,flow,flow_cache) VALUES ('legacy','20261216',NULL,7)");
flow_ver_check('旧记录可累加', $flow_new->addFlow('flow_day', 'legacy', '20261216', 100, 5));
flow_ver_check('空计数从零起算，保留已有缓存值', (int)$flow_new_pdo->query("SELECT count(*) FROM flow_day WHERE name='legacy' AND flow=100 AND flow_cache=12")->fetchColumn(), 1);
$flow_new_pdo->exec("CREATE TRIGGER skip_insert BEFORE INSERT ON flow_day WHEN NEW.name='skipped' BEGIN SELECT RAISE(IGNORE); END");
flow_ver_check('未写入任何行不能报告成功', $flow_new->addFlow('flow_day', 'skipped', '20261216', 100), false);

$flow_new_pdo->rollBack();

// 2. 旧库（无 flow_cache、user_version=0）：仍能补列并升级版本
$old_file = $tmp . '/old_flow.db';
$pdo_old = new PDO('sqlite:' . $old_file);
$pdo_old->exec('CREATE TABLE flow_hour (name VARCHAR(255), t VARCHAR(10), flow INTEGER, PRIMARY KEY(name,t))');
$pdo_old->exec('CREATE TABLE flow_day (name VARCHAR(255), t VARCHAR(8), flow INTEGER, PRIMARY KEY(name,t))');
$pdo_old->exec('CREATE TABLE flow_month (name VARCHAR(255), t VARCHAR(6), flow INTEGER, PRIMARY KEY(name,t))');
$pdo_old->exec("INSERT INTO flow_day (name,t,flow) VALUES ('site_old','20261216',4096)");
$pdo_old = null;

$flow_old = new Flow('old_flow.db');
$info_old = flow_ver_read($old_file);
flow_ver_check('旧库补齐 flow_cache 列', in_array('flow_cache', $info_old['cols'], true));
flow_ver_check('旧库升级后写入 user_version=2', $info_old['ver'] === 2);
flow_ver_check('旧库升级后建立 t 列索引', in_array('idx_flow_day_t', $info_old['idx'], true));

// 3. 已迁移库再次打开：数据正常读取（跳过 table_info 路径）且版本保持
$rows = $flow_old->getFlow('flow_day', 'site_old', '20261216');
flow_ver_check('已迁移旧库数据仍可读',
	is_array($rows) && isset($rows[0]['flow']) && intval($rows[0]['flow']) === 4096);

$flow_again = new Flow('new_flow.db');
flow_ver_check('已迁移新库重复构造成功（pdo 有效）', is_object($flow_again->getPdo()));

// 4. 新库写入流量仍正常（首次写入 + 重复累加）
flow_ver_check('新库 addFlow 正常', $flow_again->addFlow('flow_day', 'site1', '20261216', 2048, 0));
$rows2 = $flow_again->getFlow('flow_day', 'site1', '20261216');
flow_ver_check('新库 getFlow 读回数值',
	is_array($rows2) && isset($rows2[0]['flow']) && intval($rows2[0]['flow']) === 2048);
flow_ver_check('重复 addFlow 累加而非覆盖',
	$flow_again->addFlow('flow_day', 'site1', '20261216', 1024, 4)
	&& ($rows3 = $flow_again->getFlow('flow_day', 'site1', '20261216')) !== false
	&& intval($rows3[0]['flow']) === 3072
	&& intval($rows3[0]['flow_cache']) === 4);

// 5. getListflow 表白名单与 t 强转（防注入）
flow_ver_check('getListflow 拒绝非法表名',
	$flow_again->getListflow('flow_day; DROP TABLE flow_day', '20261216') === false);
$list = $flow_again->getListflow('flow_day', '20261216');
flow_ver_check('getListflow 正常读取',
	is_array($list) && count($list) === 1 && $list[0]['name'] === 'site1' && intval($list[0]['flow']) === 3);

// 6. clean 事务回滚/提交闭环
flow_ver_check('写入过期流量用于清理', $flow_again->addFlow('flow_day', 'old_site', '20000101', 10, 0));
flow_ver_check('clean 清理成功', $flow_again->clean() === true);
$old_rows = $flow_again->getFlow('flow_day', 'old_site', '20000101');
flow_ver_check('clean 删除过期数据且事务已结束',
	(!is_array($old_rows) || count($old_rows) === 0) && !$flow_again->getPdo()->inTransaction());

unset($flow_new, $flow_old, $flow_again);
foreach ((array) @glob($tmp . '/*') as $file) {
	@unlink($file);
}
@rmdir($tmp);

printf("\nPHP flow_schema_version_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
