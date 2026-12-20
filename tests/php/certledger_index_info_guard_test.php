<?php
/**
 * 第 123 轮：证书台账/首页文件/错误页控制器数组入参与建表预检回归。
 *
 * 覆盖：
 *   - CertledgerControl::del() id[] 不再被 intval() 误算为 1 误删台账行；
 *   - IndexfileControl::indexfileAdd() id[] 不再误算为 1，按默认 100 兜底；
 *   - InfoControl::addErrorPage() name[] 不再误算为 1，按非法错误码拒绝；
 *   - CertledgerControl::ensureTable() 已存在表+索引时零 DDL（低负载/高并发）；
 *   - AdmincronDAO::ensureTable() 表已存在时跳过 CREATE TABLE，仅缺列才 ALTER。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t123_check($label, $actual, $expected = true)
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

$GLOBALS['t123_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t123_warnings'][] = $errstr;
	return true;
});

function t123_reset_warnings()
{
	$GLOBALS['t123_warnings'] = array();
}

function t123_no_warnings()
{
	return count($GLOBALS['t123_warnings']) === 0;
}

function t123_extract_method($src, $sig)
{
	$start = strpos($src, $sig);

	if ($start === false) {
		return '';
	}

	$begin = strpos($src, '{', $start);
	$depth = 0;
	$len = strlen($src);

	for ($i = $begin; $i < $len; ++$i) {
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

class T123Exit extends Exception
{
}

if (!function_exists('needRole')) {
	function needRole($role)
	{
	}
}
if (!function_exists('getRole')) {
	function getRole($role)
	{
		return $role === 'vhost' ? 'vh1' : 'admin';
	}
}
if (!function_exists('ep_request_str')) {
	function ep_request_str($key, $default = '', $src = null, $trim = true)
	{
		if ($src === null) {
			$src = $_REQUEST;
		}

		if (!is_array($src) || !isset($src[$key]) || !is_scalar($src[$key])) {
			return $default;
		}

		$v = strval($src[$key]);
		return $trim ? trim($v) : $v;
	}
}
if (!function_exists('filterParam')) {
	function filterParam($param, $type = 'param')
	{
		if (!is_scalar($param)) {
			return '';
		}

		$param = trim(strval($param));

		if ($type === 'dir' || $type === 'path') {
			return $param === '' || strpos($param, '..') !== false ? '' : $param;
		}

		return $param;
	}
}
if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['t123_lock'] = isset($GLOBALS['t123_lock']) ? $GLOBALS['t123_lock'] + 1 : 1;
		return true;
	}
}
if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
		return true;
	}
}
if (!function_exists('apicall')) {
	function apicall($module, $method, $args = array())
	{
		$GLOBALS['t123_api'][] = array($module, $method, $args);
		return true;
	}
}

/* ── 1. CertledgerControl::del 数组 id 拒绝 ───────────────────────── */
$cert_src = (string) @file_get_contents($web . '/vhost/control/certledger.ctl.php');
$del_src = t123_extract_method($cert_src, 'public function del()');
t123_check('certledger 提取 del 方法', $del_src !== '');

if ($del_src !== '') {
	$del_eval = str_replace('exit(', 'throw new T123Exit(', $del_src);
	eval('class T123CertDelProbe { public function require_post() {} ' . $del_eval . ' }');
	$probe = new T123CertDelProbe();
	$_REQUEST = array('id' => array('x'));
	t123_reset_warnings();
	$msg = '';

	try {
		$probe->del();
	}
	catch (T123Exit $e) {
		$msg = $e->getMessage();
	}

	t123_check('certledger del 对数组 id 返回参数错误且无告警',
		$msg === '参数错误' && t123_no_warnings());
}

/* ── 2. IndexfileControl::indexfileAdd 数组 id 兜底 100 ───────────── */
$idx_src = (string) @file_get_contents($web . '/vhost/control/indexfile.ctl.php');
$add_src = t123_extract_method($idx_src, 'public function indexfileAdd()');
t123_check('indexfile 提取 indexfileAdd 方法', $add_src !== '');

if ($add_src !== '') {
	$add_eval = str_replace('exit(', 'throw new T123Exit(', $add_src);
	eval('class T123IndexAddProbe { public function require_post() {} ' . $add_eval . ' }');
	$probe = new T123IndexAddProbe();
	$GLOBALS['t123_api'] = array();
	$_REQUEST = array('id' => array('x'), 'file' => 'index.php');
	t123_reset_warnings();
	$msg = '';

	try {
		$probe->indexfileAdd();
	}
	catch (T123Exit $e) {
		$msg = $e->getMessage();
	}

	$ap = isset($GLOBALS['t123_api'][0]) ? $GLOBALS['t123_api'][0] : null;
	t123_check('indexfileAdd 对数组 id 使用默认顺序 100（不再误算为 1）',
		$msg === '成功' && is_array($ap) && $ap[0] === 'vhost' && $ap[1] === 'addInfo'
		&& $ap[2][0] === 'vh1' && $ap[2][1] === 'index.php' && $ap[2][3] === 100
		&& t123_no_warnings());
}

/* ── 3. InfoControl::addErrorPage 数组 name 拒绝 ──────────────────── */
$info_src = (string) @file_get_contents($web . '/vhost/control/info.ctl.php');
$err_src = t123_extract_method($info_src, 'public function addErrorPage()');
t123_check('info 提取 addErrorPage 方法', $err_src !== '');

if ($err_src !== '') {
	eval('class T123InfoErrProbe { public function require_post() {} public function showErrorPage() { return "PAGE"; } ' . $err_src . ' }');
	$probe = new T123InfoErrProbe();
	$GLOBALS['t123_api'] = array();
	$_REQUEST = array('name' => array('x'), 'value' => '404.html');
	t123_reset_warnings();
	$ret = $probe->addErrorPage();
	$has_invalid = false;

	foreach ($GLOBALS['t123_warnings'] as $w) {
		if (strpos($w, '错误码或错误页地址不合法') !== false) {
			$has_invalid = true;
		}
	}

	t123_check('addErrorPage 对数组 name 按非法错误码拒绝且不写配置',
		$ret === 'PAGE' && $has_invalid && count($GLOBALS['t123_api']) === 0);
}

/* ── 4. CertledgerControl::ensureTable 已存在表+索引零 DDL ────────── */
$ens_src = t123_extract_method($cert_src, 'private function ensureTable()');
t123_check('certledger 提取 ensureTable 方法', $ens_src !== '');
t123_check('certledger ensureTable 预检 sqlite_master 表与索引',
	strpos($ens_src, "sqlite_master WHERE type = 'table'") !== false
	&& strpos($ens_src, "sqlite_master WHERE type = 'index'") !== false
	&& strpos($ens_src, 'idx_cert_ledger_vhost') !== false
	&& strpos($ens_src, 'if ($has_table && $has_index)') !== false);

if ($ens_src !== '') {
	$ens_eval = str_replace('private function ensureTable()', 'public function ensureTable()', $ens_src);
	eval('
		class T123FakeCertStmt {
			public $sql;
			public function __construct($sql) { $this->sql = $sql; }
			public function execute($params = array()) { return true; }
			public function fetchColumn() {
				if (strpos($this->sql, "type = \'table\'") !== false) { return "cert_ledger"; }
				if (strpos($this->sql, "type = \'index\'") !== false) { return "idx_cert_ledger_vhost"; }
				return false;
			}
		}
		class T123FakeCertPdo {
			public $execs = 0;
			public $prepares = array();
			public function prepare($sql) { $this->prepares[] = $sql; return new T123FakeCertStmt($sql); }
			public function exec($sql) { ++$this->execs; return 0; }
		}
		class T123CertEnsProbe {
			const TABLE = "cert_ledger";
			public $pdo;
			public function __construct($pdo) { $this->pdo = $pdo; }
			public function pdo() { return $this->pdo; }
			' . $ens_eval . '
		}
	');
	$fake = new T123FakeCertPdo();
	$probe = new T123CertEnsProbe($fake);
	$ok = $probe->ensureTable();
	t123_check('certledger ensureTable 表与索引已存在时零 DDL 直接通过',
		$ok === true && $fake->execs === 0 && count($fake->prepares) === 2);
}

/* ── 5. AdmincronDAO::ensureTable 表已存在跳过 CREATE ─────────────── */
$dao_src = (string) @file_get_contents($web . '/framework/dao/admincron.dao.php');
$dao_ens = t123_extract_method($dao_src, 'public function ensureTable()');
t123_check('admincron DAO 提取 ensureTable 方法', $dao_ens !== '');

if ($dao_ens !== '') {
	eval('
		class T123CronDaoProbe {
			public $mode = "full";
			public $created = false;
			public $calls = array();
			public function executex($sql, $type = null) {
				$this->calls[] = array($sql, $type);
				if (stripos($sql, "PRAGMA table_info") !== false) {
					if ($this->mode === "absent" && !$this->created) { return array(); }
					if ($this->mode === "noflock") { return array(array("name" => "id"), array("name" => "name")); }
					return array(array("name" => "id"), array("name" => "flock"));
				}
				if (stripos($sql, "CREATE TABLE") !== false) { $this->created = true; return true; }
				if (stripos($sql, "ALTER TABLE") !== false) { return true; }
				return true;
			}
			' . $dao_ens . '
		}
	');

	$p1 = new T123CronDaoProbe();
	$p1->mode = 'full';
	$r1 = $p1->ensureTable();
	$p2 = new T123CronDaoProbe();
	$p2->mode = 'noflock';
	$r2 = $p2->ensureTable();
	$p3 = new T123CronDaoProbe();
	$p3->mode = 'absent';
	$r3 = $p3->ensureTable();

	$p1_create = false;
	foreach ($p1->calls as $c) {
		if (stripos($c[0], 'CREATE TABLE') !== false) {
			$p1_create = true;
		}
	}
	$p2_alter = false;
	$p2_create = false;
	foreach ($p2->calls as $c) {
		if (stripos($c[0], 'ALTER TABLE') !== false) {
			$p2_alter = true;
		}
		if (stripos($c[0], 'CREATE TABLE') !== false) {
			$p2_create = true;
		}
	}

	t123_check('admincron DAO 表/列已齐仅 1 次 PRAGMA（跳过 CREATE）',
		$r1 === true && count($p1->calls) === 1 && !$p1_create);
	t123_check('admincron DAO 旧表缺 flock 直接 ALTER（不重复 CREATE）',
		$r2 === true && $p2_alter && !$p2_create);
	t123_check('admincron DAO 缺表时 CREATE 后确认列并成功',
		$r3 === true && $p3->created);
}

/* ── 6. 源级接线断言 ─────────────────────────────────────────────── */
t123_check('certledger/indexfile/info 已改用标量 ep_request_str 读取 id/name',
	strpos($cert_src, "intval(ep_request_str('id', '0'))") !== false
	&& strpos($idx_src, "intval(ep_request_str('id', '0'))") !== false
	&& strpos($info_src, "intval(ep_request_str('name', '0'))") !== false);

restore_error_handler();

printf("\nPHP certledger_index_info_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
