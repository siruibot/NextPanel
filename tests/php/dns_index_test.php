<?php
/**
 * DNS 表查询索引回归（低负载 / 高并发性能）。
 *
 * records 表只有自增主键；recordGetCount / recordListByDomain / zone 生成都按
 * domain（及 view）过滤，记录量增大后每次都是全表扫描。createDnsDb() 现以
 * IF NOT EXISTS 幂等补齐 idx_records_domain_view / idx_domains_server，旧库
 * 初始化/升级自动获得索引且不破坏已有数据。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/utils.api.php';

$pass = 0;
$fail = 0;
function dnsidx_check($label, $actual, $expected = true)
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

$base = sys_get_temp_dir() . '/np-dnsidx-' . getmypid() . '-' . substr(md5(uniqid('', true)), 0, 8);
@mkdir($base, 0700, true);
$GLOBALS['safe_dir'] = $base . '/';
$dns = $base . '/dns.db';

/* 先模拟旧库：已有表与数据但没有新索引 */
$seed = new PDO('sqlite:' . $dns);
$seed->exec('CREATE TABLE [domains] ([name] VARCHAR(255) PRIMARY KEY NULL, [passwd] VARCHAR(255) NULL, [salt] VARCHAR(255) NULL, [status] INTEGER NULL, [max_record] INTEGER NULL, [server] VARCHAR(255) NULL)');
$seed->exec('CREATE TABLE [records] ([id] INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, [domain] VARCHAR(255) NULL, [name] VARCHAR(255) NULL, [type] VARCHAR(16) NULL, [value] TEXT NULL, [view] VARCHAR(255) NULL, [ttl] INTEGER NULL, [status] INTEGER DEFAULT 0 NULL, [prio] INTEGER NULL, [change_date] TIMESTAMP NULL)');
$seed->exec("INSERT INTO [domains] ([name],[server]) VALUES ('old.example','ns1')");
$seed->exec("INSERT INTO [records] ([domain],[name],[type],[value],[view]) VALUES ('old.example','www','A','1.1.1.1','any')");
$seed = null;

$utils = new UtilsAPI();
$ok1 = false;
try {
	$ok1 = $utils->createDnsDb();
}
catch (Throwable $e) {
	$ok1 = false;
}
dnsidx_check('旧库初始化 createDnsDb 成功', $ok1 === true);

$pdo = new PDO('sqlite:' . $dns);
$indexes = $pdo->query("SELECT name FROM sqlite_master WHERE type='index'")->fetchAll(PDO::FETCH_COLUMN);
dnsidx_check('records 复合索引已创建',
	in_array('idx_records_domain_view', $indexes, true));
dnsidx_check('domains server 索引已创建',
	in_array('idx_domains_server', $indexes, true));
$row = $pdo->query("SELECT COUNT(*) FROM [records] WHERE [domain]='old.example'")->fetchColumn();
dnsidx_check('旧库已有解析记录未被破坏', intval($row) === 1);
$plan = $pdo->query("EXPLAIN QUERY PLAN SELECT * FROM [records] WHERE [domain]='old.example' AND [view]='any'")->fetchAll(PDO::FETCH_ASSOC);
$plan_str = json_encode($plan);
dnsidx_check('按 domain+view 查询命中索引而非全表扫描',
	strpos($plan_str, 'idx_records_domain_view') !== false);
$pdo = null;

/* 幂等：再次初始化仍成功且索引仍在 */
$ok2 = false;
try {
	$ok2 = $utils->createDnsDb();
}
catch (Throwable $e) {
	$ok2 = false;
}
dnsidx_check('重复 createDnsDb 幂等成功', $ok2 === true);
$pdo = new PDO('sqlite:' . $dns);
$indexes2 = $pdo->query("SELECT name FROM sqlite_master WHERE type='index'")->fetchAll(PDO::FETCH_COLUMN);
dnsidx_check('重复初始化后索引仍存在',
	in_array('idx_records_domain_view', $indexes2, true)
	&& in_array('idx_domains_server', $indexes2, true));
$pdo = null;

$src = (string) @file_get_contents($web . '/framework/api/utils.api.php');
dnsidx_check('utils.api 建库 SQL 使用 IF NOT EXISTS 幂等创建索引',
	strpos($src, "CREATE INDEX IF NOT EXISTS [idx_records_domain_view] ON [records] ([domain] ASC, [view] ASC)") !== false
	&& strpos($src, "CREATE INDEX IF NOT EXISTS [idx_domains_server] ON [domains] ([server] ASC)") !== false);

foreach (array($dns, $dns . '-wal', $dns . '-shm') as $f) {
	if (is_file($f)) {
		@unlink($f);
	}
}
@rmdir($base);

printf("\nPHP dns_index_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
