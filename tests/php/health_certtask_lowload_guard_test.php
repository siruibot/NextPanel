<?php
/**
 * 第 124 轮：健康探测/证书任务 DAO 建表只读预检与错误页脏行/控制层标量守卫回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t124_check($label, $actual, $expected = true)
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

$GLOBALS['t124_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t124_warnings'][] = $errstr;
	return true;
});

function t124_reset_warnings()
{
	$GLOBALS['t124_warnings'] = array();
}

function t124_no_warnings()
{
	return count($GLOBALS['t124_warnings']) === 0;
}

function t124_extract_method($src, $sig)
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

if (!function_exists('getRole')) {
	function getRole($role)
	{
		return $role === 'vhost' ? 'vh1' : 'admin';
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = array())
	{
		$key = $module . '::' . $method;
		return isset($GLOBALS['t124_dao'][$key]) ? $GLOBALS['t124_dao'][$key] : false;
	}
}

class T124Tpl
{
	public $vars = array();

	public function assign($k, $v)
	{
		$this->vars[$k] = $v;
	}

	public function fetch($tpl)
	{
		return 'TPL:' . $tpl;
	}
}

/* ── 1. CerttaskDAO::ensureTable 只读预检 ─────────────────────────── */
$ct_src = (string) @file_get_contents($web . '/framework/dao/certtask.dao.php');
$ct_ens = t124_extract_method($ct_src, 'public function ensureTable()');
t124_check('certtask 提取 ensureTable 方法', $ct_ens !== '');

if ($ct_ens !== '') {
	$ct_eval = $ct_ens;

	eval('
		class T124CerttaskReadyProbe {
			public $_TABLE = "cert_task";
			public $log_table = "cert_task_log";
			public $ddl = 0;
			public $pragmas = 0;
			public $hasDue = true;
			public $statements = array();
			public function executex($sql, $type = null) {
				$sql = trim($sql);
				if (stripos($sql, "PRAGMA table_info(cert_task)") === 0) {
					++$this->pragmas;
					return array(array("name" => "id"), array("name" => "vhost"), array("name" => "node"),
						array("name" => "type"), array("name" => "status"), array("name" => "retry"),
						array("name" => "next_run"), array("name" => "error"), array("name" => "ctime"), array("name" => "mtime"));
				}
				if (stripos($sql, "PRAGMA table_info(cert_task_log)") === 0) {
					++$this->pragmas;
					return array(array("name" => "id"), array("name" => "task_id"), array("name" => "ts"),
						array("name" => "level"), array("name" => "msg"));
				}
				if (stripos($sql, "PRAGMA index_list(cert_task)") === 0) {
					++$this->pragmas;
					$rows = array(array("name" => "IDX_CERTTASK_VHOST_NODE"), array("name" => "IDX_CERTTASK_STATUS_RUN"));
					if ($this->hasDue) $rows[] = array("name" => "IDX_CERTTASK_DUE");
					return $rows;
				}
				if (stripos($sql, "PRAGMA index_list(cert_task_log)") === 0) {
					++$this->pragmas;
					return array(array("name" => "IDX_CERTTASKLOG_TASK"));
				}
				++$this->ddl;
				$this->statements[] = $sql;
				return 0;
			}
			' . $ct_eval . '
		}
		class T124CerttaskMissingProbe {
			public $_TABLE = "cert_task";
			public $log_table = "cert_task_log";
			public $ddl = 0;
			public $pragmas = 0;
			public function executex($sql, $type = null) {
				$sql = trim($sql);
				if (stripos($sql, "PRAGMA ") === 0) {
					++$this->pragmas;
					return array();
				}
				++$this->ddl;
				return 0;
			}
			' . $ct_eval . '
		}
	');
	$probe = new T124CerttaskReadyProbe();
	$r = $probe->ensureTable();
	t124_check('CerttaskDAO 表列与四索引齐全时仅 4 次只读 PRAGMA、零 DDL',
		$r === true && $probe->ddl === 0 && $probe->pragmas === 4);

	// PHP 8.1+ 继承方法共享静态变量，用独立方法体模拟新请求。
	eval('class T124ExistingQueue extends T124CerttaskReadyProbe {' . $ct_eval . '}');
	$legacy = new T124ExistingQueue();
	$legacy->hasDue = false;
	t124_check('旧库只补一次到期索引，不重复建表', $legacy->ensureTable() && $legacy->ensureTable()
		&& $legacy->pragmas === 4 && $legacy->ddl === 1
		&& strpos($legacy->statements[0], 'CREATE INDEX IF NOT EXISTS IDX_CERTTASK_DUE ON cert_task') === 0);

	$probe2 = new T124CerttaskMissingProbe();
	$r2 = $probe2->ensureTable();
	t124_check('CerttaskDAO 表缺失时回退 6 条幂等 DDL 建表',
		$r2 === true && $probe2->ddl === 6 && $probe2->pragmas === 1);
}

/* ── 2. HealthnodeDAO::ensureTable 只读预检 ───────────────────────── */
$hn_src = (string) @file_get_contents($web . '/framework/dao/healthnode.dao.php');
$hn_ens = t124_extract_method($hn_src, 'public function ensureTable()');
t124_check('healthnode 提取 ensureTable 方法', $hn_ens !== '');

if ($hn_ens !== '') {
	eval('
		class T124HealthReadyProbe {
			public $_TABLE = "health_node";
			public $_EVENT_TABLE = "health_event";
			public $ddl = 0;
			public $pragmas = 0;
			public function executex($sql, $type = null) {
				$sql = trim($sql);
				if (stripos($sql, "PRAGMA table_info(health_node)") === 0) {
					++$this->pragmas;
					$cols = array("name","type","host","port","url","expect","node","cycle","timeout","enabled",
						"status","errcount","latency","lasterr","lastcheck","lastswitch");
					$out = array();
					foreach ($cols as $c) { $out[] = array("name" => $c); }
					return $out;
				}
				if (stripos($sql, "PRAGMA table_info(health_event)") === 0) {
					++$this->pragmas;
					$cols = array("id","node","action","reason","detail","ejected","ts");
					$out = array();
					foreach ($cols as $c) { $out[] = array("name" => $c); }
					return $out;
				}
				if (stripos($sql, "PRAGMA index_list(health_event)") === 0) {
					++$this->pragmas;
					return array(array("name" => "idx_health_event_ts"), array("name" => "idx_health_event_node"));
				}
				++$this->ddl;
				return 0;
			}
			' . $hn_ens . '
		}
		class T124HealthMissingProbe {
			public $_TABLE = "health_node";
			public $_EVENT_TABLE = "health_event";
			public $ddl = 0;
			public $pragmas = 0;
			public function executex($sql, $type = null) {
				$sql = trim($sql);
				if (stripos($sql, "PRAGMA ") === 0) {
					++$this->pragmas;
					return array();
				}
				++$this->ddl;
				return 0;
			}
			' . $hn_ens . '
		}
	');
	$probe = new T124HealthReadyProbe();
	$r = $probe->ensureTable();
	t124_check('HealthnodeDAO 表列与两索引齐全时仅 3 次只读 PRAGMA、零 DDL',
		$r === true && $probe->ddl === 0 && $probe->pragmas === 3);

	$probe2 = new T124HealthMissingProbe();
	$r2 = $probe2->ensureTable();
	t124_check('HealthnodeDAO 表缺失时回退 4 条幂等 DDL 建表',
		$r2 === true && $probe2->ddl === 4 && $probe2->pragmas === 1);
}

/* ── 3. InfoControl::showErrorPage 脏行归一 ───────────────────────── */
$info_src = (string) @file_get_contents($web . '/vhost/control/info.ctl.php');
$show_src = t124_extract_method($info_src, 'public function showErrorPage()');
t124_check('info 提取 showErrorPage 方法', $show_src !== '');

if ($show_src !== '') {
	eval('class T124InfoShowProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T124Tpl(); }
		' . $show_src . '
	}');
	$GLOBALS['t124_dao'] = array(
		'vhostinfo::getInfo' => array(
			'bad-row',
			array('name' => array('bad'), 'value' => null),
			array('name' => '404', 'value' => '404.html'),
		),
	);
	$probe = new T124InfoShowProbe();
	t124_reset_warnings();
	$ret = $probe->showErrorPage();
	$vars = $probe->_tpl->vars;
	t124_check('info showErrorPage 过滤非数组行并标量化 name/value',
		$ret === 'TPL:info/showErrorPage.html'
		&& $vars['sum'] === 2 && is_array($vars['list'])
		&& $vars['list'][0] === array('name' => '', 'value' => '')
		&& $vars['list'][1] === array('name' => '404', 'value' => '404.html')
		&& t124_no_warnings());
}

/* ── 4. 其余数组入参/脏行守卫源级接线 ────────────────────────────── */
$wf_src = (string) @file_get_contents($web . '/vhost/control/webftp.ctl.php');
$sh_src = (string) @file_get_contents($web . '/vhost/control/shell.ctl.php');
t124_check('webftp is_dir 与 shell -c 统一经 ep_request_str 标量读取',
	strpos($wf_src, "ep_request_str('is_dir')") !== false
	&& strpos($sh_src, "ep_request_str('-c')") !== false);

t124_check('健康/证书任务 DAO 源码包含只读 PRAGMA 预检',
	strpos($ct_src, "PRAGMA table_info(") !== false
	&& strpos($ct_src, 'PRAGMA index_list(') !== false
	&& strpos($ct_src, 'if ($schema_ok)') !== false
	&& strpos($hn_src, 'PRAGMA table_info(') !== false
	&& strpos($hn_src, 'PRAGMA index_list(') !== false
	&& strpos($hn_src, 'if ($schema_ok)') !== false);

restore_error_handler();

printf("\nPHP health_certtask_lowload_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
