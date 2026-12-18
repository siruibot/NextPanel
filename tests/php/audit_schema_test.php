<?php
/**
 * 审计表结构检查快路径回归（低负载 / 高并发）。
 *
 * AuditDAO::ensureTable() 在每个触发审计的请求首次调用时原先无条件执行
 * 4 条 CREATE TABLE/INDEX IF NOT EXISTS（表 + 3 索引）。表结构稳定后这些
 * DDL 全是 no-op，却仍要解析 SQL、检查 schema，并让高并发请求多出 4 条
 * 写类语句。现先用一条 sqlite_master 只读查询确认表与索引齐全，齐全直接
 * 放行；任一缺失再走幂等建表补齐。
 *
 * 用带计数的 PDO 子类验证：
 *   1. 空库首次 ensureTable：探测 1 次 + 4 条 DDL，表/索引齐全；
 *   2. 结构齐全的新进程：只执行 1 条 sqlite_master 查询，0 条 DDL；
 *   3. 正常请求 add()：仅 1 条 INSERT（审计写入），记录内容正确；
 *   4. 索引被删后新进程：能检测缺失并补齐；
 *   5. 源码中断言探测查询位于 DDL 之前。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

class AuditSpyPdo extends PDO
{
	public $exec_calls = 0;
	public $prep_sql = array();

	#[\ReturnTypeWillChange]
	public function exec($statement)
	{
		++$this->exec_calls;
		return parent::exec($statement);
	}

	#[\ReturnTypeWillChange]
	public function prepare($query, $options = array())
	{
		$this->prep_sql[] = (string) $query;
		return parent::prepare($query, $options);
	}
}

if (isset($argv[1]) && $argv[1] === '--child') {
	$db = isset($argv[2]) ? strval($argv[2]) : '';
	$mode = isset($argv[3]) ? strval($argv[3]) : 'ensure';

	if (!function_exists('load_lib')) {
		function load_lib($module)
		{
		}
	}

	require_once $web . '/framework/lib/db.lib.php';
	require_once $web . '/framework/dao.php';
	require_once $web . '/framework/dao/audit.dao.php';

	$GLOBALS['safe_dir'] = dirname($db) . '/';
	$spy = new AuditSpyPdo('sqlite:' . $db);
	$spy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
	$GLOBALS['dbs'] = array('vhs' => $spy);
	$spy->exec_calls = 0;
	$spy->prep_sql = array();

	$dao = new AuditDAO();
	$ok = $dao->ensureTable();
	$out = array(
		'ok' => $ok,
		'exec_calls' => $spy->exec_calls,
		'prep_sql' => $spy->prep_sql,
	);

	if ($mode === 'add') {
		$spy->exec_calls = 0;
		$out['add_ok'] = $dao->add(array(
			'ts' => 1700000000,
			'actor' => 'admin:root',
			'role' => 'admin',
			'module' => 'vhost',
			'action' => 'edit',
			'target' => 'demo',
			'result' => 'success',
			'detail' => '{"k":"v"}',
			'ip' => '127.0.0.1',
			'ua' => 'test-agent',
		));
		$out['add_exec_calls'] = $spy->exec_calls;
		$out['rows'] = $dao->countAll();
	}

	echo json_encode($out);
	exit(0);
}

$pass = 0;
$fail = 0;
function audit_schema_check($label, $actual, $expected = true)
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

function audit_cleanup($dir)
{
	if (!is_dir($dir)) {
		return;
	}

	$dh = @opendir($dir);

	if ($dh) {
		while (($f = readdir($dh)) !== false) {
			if ($f === '.' || $f === '..') {
				continue;
			}

			$p = $dir . '/' . $f;

			if (is_link($p) || is_file($p)) {
				@unlink($p);
			}
			elseif (is_dir($p)) {
				audit_cleanup($p);
			}
		}

		closedir($dh);
	}

	@rmdir($dir);
}

function audit_run_child($db, $mode = 'ensure')
{
	$cmd = array(PHP_BINARY, __FILE__, '--child', $db, $mode);
	$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
	$p = @proc_open($cmd, $spec, $pipes);

	if (!is_resource($p)) {
		return array('code' => 1, 'out' => '', 'err' => 'cannot start child', 'data' => null);
	}

	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$code = proc_close($p);

	return array('code' => $code, 'out' => $out, 'err' => $err, 'data' => json_decode(trim($out), true));
}

$base = sys_get_temp_dir() . '/np-audit_schema-' . getmypid() . '-' . bin2hex(random_bytes(4));
@mkdir($base, 0700, true);
$db = $base . '/vhs.db';

/* 1. 空库首次 ensureTable：探测后走 DDL 建表 + 3 索引 */
$r1 = audit_run_child($db, 'ensure');
$d1 = $r1['data'];
$clean1 = $r1['code'] === 0 && $r1['err'] === '' && is_array($d1);

audit_schema_check('空库首次 ensureTable 成功且无 stderr/告警',
	$clean1 && $d1['ok'] === true && $r1['err'] === '');

audit_schema_check('空库首次先探测 sqlite_master（1 条只读查询）再执行 4 条 DDL',
	$clean1 && count($d1['prep_sql']) === 1
	&& stripos($d1['prep_sql'][0], 'sqlite_master') !== false
	&& $d1['exec_calls'] === 4);

$pdo = new PDO('sqlite:' . $db);
$objs = $pdo->query("SELECT name FROM sqlite_master WHERE type IN ('table','index')")->fetchAll(PDO::FETCH_COLUMN);
$pdo = null;

audit_schema_check('表 ep_audit_log 与 3 个索引均已创建',
	in_array('ep_audit_log', $objs, true)
	&& in_array('idx_audit_ts', $objs, true)
	&& in_array('idx_audit_actor', $objs, true)
	&& in_array('idx_audit_mod', $objs, true));

/* 2. 结构齐全的新进程（模拟下一个 HTTP 请求）：只探测，不执行任何 DDL */
$r2 = audit_run_child($db, 'ensure');
$d2 = $r2['data'];
$clean2 = $r2['code'] === 0 && $r2['err'] === '' && is_array($d2);

audit_schema_check('结构齐全的新进程只执行 1 条 sqlite_master 探测、0 条 DDL',
	$clean2 && $d2['ok'] === true
	&& count($d2['prep_sql']) === 1
	&& stripos($d2['prep_sql'][0], 'sqlite_master') !== false
	&& $d2['exec_calls'] === 0);

/* 3. 正常写入审计：整个请求仅 1 条 INSERT，不再附带 4 条 DDL */
$r3 = audit_run_child($db, 'add');
$d3 = $r3['data'];
$clean3 = $r3['code'] === 0 && $r3['err'] === '' && is_array($d3);

audit_schema_check('正常请求 add() 成功且整请求仅 1 条 INSERT（无 DDL 放大）',
	$clean3 && $d3['ok'] === true && $d3['add_ok'] === true
	&& $d3['exec_calls'] === 0 && $d3['add_exec_calls'] === 1
	&& intval($d3['rows']) === 1);

$pdo = new PDO('sqlite:' . $db);
$row = $pdo->query("SELECT * FROM ep_audit_log ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$pdo = null;

audit_schema_check('审计记录字段写入正确',
	is_array($row)
	&& intval($row['ts']) === 1700000000
	&& $row['actor'] === 'admin:root'
	&& $row['role'] === 'admin'
	&& $row['module'] === 'vhost'
	&& $row['action'] === 'edit'
	&& $row['target'] === 'demo'
	&& $row['result'] === 'success'
	&& $row['detail'] === '{"k":"v"}'
	&& $row['ip'] === '127.0.0.1'
	&& $row['ua'] === 'test-agent');

/* 4. 删除索引后新进程：检测缺失并幂等补齐 */
$pdo = new PDO('sqlite:' . $db);
$pdo->exec('DROP INDEX idx_audit_mod');
$pdo = null;

$r4 = audit_run_child($db, 'ensure');
$d4 = $r4['data'];
$clean4 = $r4['code'] === 0 && $r4['err'] === '' && is_array($d4);

$pdo = new PDO('sqlite:' . $db);
$indexes4 = $pdo->query("SELECT name FROM sqlite_master WHERE type='index'")->fetchAll(PDO::FETCH_COLUMN);
$pdo = null;

audit_schema_check('索引缺失时回退 DDL 补齐且重复执行仍成功',
	$clean4 && $d4['ok'] === true && $d4['exec_calls'] >= 1
	&& in_array('idx_audit_mod', $indexes4, true)
	&& in_array('idx_audit_ts', $indexes4, true));

/* 5. 源码顺序断言：探测必须在 DDL 之前 */
$src = (string) @file_get_contents($web . '/framework/dao/audit.dao.php');
$fnPos = strpos($src, 'public function ensureTable()');
$fnEnd = $fnPos === false ? false : strpos($src, 'public function add(', $fnPos);
$body = ($fnPos !== false && $fnEnd !== false) ? substr($src, $fnPos, $fnEnd - $fnPos) : '';
$probePos = strpos($body, 'sqlite_master');
$ddlPos = strpos($body, 'CREATE TABLE IF NOT EXISTS');

audit_schema_check('ensureTable 源码先查 sqlite_master 再执行 CREATE DDL',
	$body !== '' && $probePos !== false && $ddlPos !== false && $probePos < $ddlPos);

audit_cleanup($base);

printf("\nPHP audit_schema_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
