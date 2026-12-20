<?php
/**
 * 第 125 轮：API 防重放 nonce 表/DNS 建库 sqlite_master 只读预检回归。
 *
 * 覆盖：
 *   - runtime ep_api_nonce_db_consume() 先只读查 sqlite_master，再按需 CREATE；
 *   - UtilsAPI::createDnsDb() 先用一条只读 sqlite_master 查询确认 5 表 2 索引，
 *     齐全时跳过 7 条 DDL，缺表/缺索引时仍完整补齐；
 *   - 真实 SQLite 两次建库结果与索引集合保持。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t125_check($label, $actual, $expected = true)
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

if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!defined('SYS_ROOT')) {
	define('SYS_ROOT', '/app');
}
if (!function_exists('load_lib')) {
	function load_lib($name)
	{
	}
}
if (!function_exists('setLastError')) {
	function setLastError($msg)
	{
		$GLOBALS['last_error'] = is_scalar($msg) ? strval($msg) : '';
	}
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/utils.api.php';

/* ── 1. 源级预检顺序 ─────────────────────────────────────────────── */
$rt_src = (string) @file_get_contents($web . '/framework/runtime.php');
$utils_src = (string) @file_get_contents($web . '/framework/api/utils.api.php');

$rt_probe = strpos($rt_src, "sqlite_master WHERE type = 'table' AND name = 'ep_api_nonce'");
$rt_create = strpos($rt_src, "CREATE TABLE IF NOT EXISTS ep_api_nonce");
t125_check('runtime nonce 表先用只读 sqlite_master 预检再按需建表',
	$rt_probe !== false && $rt_create !== false && $rt_probe < $rt_create
	&& strpos($rt_src, 'if (!$exists)') !== false
	&& strpos($rt_src, 'INSERT INTO ep_api_nonce (nonce_hash, created_at) VALUES (?, ?)') !== false);

$utils_probe = strpos($utils_src, "SELECT name FROM sqlite_master WHERE type IN ('table', 'index')");
$utils_foreach = strpos($utils_src, 'foreach ($sqls as $sql)');
t125_check('createDnsDb 先用一条只读 sqlite_master 查询确认 5 表 2 索引',
	$utils_probe !== false && $utils_foreach !== false && $utils_probe < $utils_foreach
	&& strpos($utils_src, "count(array_unique(\$found)) === 7") !== false
	&& strpos($utils_src, 'if (!$schema_ready)') !== false);
t125_check('DNS 建库预检名单覆盖 5 表 2 索引',
	strpos($utils_src, "'domains', 'records', 'servers', 'slaves', 'views', 'idx_records_domain_view', 'idx_domains_server'") !== false);

/* ── 2. 真实 SQLite 两次 createDnsDb 保持幂等与完整索引 ───────────── */
$tmp = sys_get_temp_dir() . '/t125_dns_' . getmypid() . '_' . mt_rand(1000, 9999);
@mkdir($tmp, 0700, true);
$GLOBALS['safe_dir'] = $tmp . '/';
$utils = new UtilsAPI();
$ok1 = $utils->createDnsDb();
$ok2 = $utils->createDnsDb();
t125_check('createDnsDb 首次与重复调用均成功',
	$ok1 === true && $ok2 === true);

$dns_file = $GLOBALS['safe_dir'] . 'dns.db';
$names = array();

if (is_file($dns_file)) {
	try {
		$pdo = new PDO('sqlite:' . $dns_file);
		$st = $pdo->query("SELECT name FROM sqlite_master WHERE type IN ('table', 'index')");
		$names = $st ? $st->fetchAll(PDO::FETCH_COLUMN) : array();
	}
	catch (Throwable $e) {
		$names = array();
	}
}

$expected = array('domains', 'records', 'servers', 'slaves', 'views', 'idx_records_domain_view', 'idx_domains_server');
t125_check('createDnsDb 生成 5 表 2 索引齐全',
	count(array_intersect($expected, $names)) === 7);

/* ── 3. 缺索引旧库仍会补齐（预检失败回退 DDL） ───────────────────── */
$tmp2 = sys_get_temp_dir() . '/t125_dns_old_' . getmypid() . '_' . mt_rand(1000, 9999);
@mkdir($tmp2, 0700, true);
$old_file = $tmp2 . '/dns.db';
$pdo2 = new PDO('sqlite:' . $old_file);
$pdo2->exec('CREATE TABLE domains (name VARCHAR(255) PRIMARY KEY NULL, passwd VARCHAR(255) NULL, salt VARCHAR(255) NULL, status INTEGER NULL, max_record INTEGER NULL, server VARCHAR(255) NULL)');
$pdo2 = null;

$GLOBALS['safe_dir'] = $tmp2 . '/';
$ok3 = $utils->createDnsDb();
$names2 = array();

if (is_file($old_file)) {
	try {
		$pdo3 = new PDO('sqlite:' . $old_file);
		$st3 = $pdo3->query("SELECT name FROM sqlite_master WHERE type IN ('table', 'index')");
		$names2 = $st3 ? $st3->fetchAll(PDO::FETCH_COLUMN) : array();
	}
	catch (Throwable $e) {
		$names2 = array();
	}
}
t125_check('旧库缺索引/表时预检回退仍补齐全部对象',
	$ok3 === true && count(array_intersect($expected, $names2)) === 7);

@unlink($dns_file);
@unlink($old_file);
@rmdir($tmp);
@rmdir($tmp2);

printf("\nPHP nonce_dns_lowload_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
