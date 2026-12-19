<?php
/**
 * 第 105 轮：健康探测/服务器/证书分发/备份数据库检测的数组入参与脏行防护、hostcdn 只读页会话锁释放回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t105_check($label, $actual, $expected = true)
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

$GLOBALS['t105_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t105_warnings'][] = $errstr;
	return true;
});

function t105_reset_warnings()
{
	$GLOBALS['t105_warnings'] = array();
}

function t105_no_warnings()
{
	return count($GLOBALS['t105_warnings']) === 0;
}

function t105_extract_block($src, $needle)
{
	$pos = strpos($src, $needle);

	if ($pos === false) {
		return '';
	}

	$open = strpos($src, '{', $pos);

	if ($open === false) {
		return '';
	}

	$depth = 0;
	$len = strlen($src);

	for ($i = $open; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		elseif ($src[$i] === '}') {
			--$depth;

			if ($depth === 0) {
				return substr($src, $pos, $i - $pos + 1);
			}
		}
	}

	return '';
}

class T105ExitException extends Exception
{
}

function t105_exit($msg = '')
{
	throw new T105ExitException(is_string($msg) ? $msg : strval($msg));
}

function t105_header($header = '')
{
	$GLOBALS['t105_headers'][] = $header;
}

function t105_run($fn)
{
	try {
		$ret = $fn();
		return array('ret' => $ret, 'exit' => null, 'error' => null);
	}
	catch (T105ExitException $e) {
		return array('ret' => null, 'exit' => $e->getMessage(), 'error' => null);
	}
	catch (Throwable $e) {
		return array('ret' => null, 'exit' => null, 'error' => get_class($e) . ':' . $e->getMessage());
	}
}

class T105Tpl
{
	public $vars = array();
	public $fetched = array();

	public function assign($key, $value)
	{
		$this->vars[$key] = $value;
	}

	public function fetch($tpl)
	{
		$this->fetched[] = $tpl;
		return 'TPL:' . $tpl;
	}
}

if (!function_exists('needRole')) {
	function needRole($role = '')
	{
	}
}

if (!function_exists('ep_request_str')) {
	function ep_request_str($key, $default = '', $src = null, $trim = true)
	{
		$val = isset($_REQUEST[$key]) ? $_REQUEST[$key] : $default;

		if (!is_scalar($val)) {
			return $default;
		}

		return $trim ? trim(strval($val)) : strval($val);
	}
}

if (!function_exists('filterParam')) {
	function filterParam($param, $type = 'param')
	{
		if ($param === null || is_array($param) || is_object($param)) {
			return '';
		}

		$param = trim(strval($param));

		if ($type === 'word') {
			return preg_match('/^[A-Za-z0-9_]+$/', $param) ? $param : '';
		}

		return preg_match('/[\x00-\x1F\x7F]/', $param) ? '' : $param;
	}
}

if (!function_exists('ep_strip_html_chars')) {
	function ep_strip_html_chars($v)
	{
		if (!is_scalar($v)) {
			return '';
		}

		return preg_replace('/[<>"\'`\\\\\x00-\x1F\x7F]/', '', strval($v));
	}
}

if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['t105_lock_count'] = isset($GLOBALS['t105_lock_count']) ? $GLOBALS['t105_lock_count'] + 1 : 1;
		return true;
	}
}

$GLOBALS['t105_audit'] = array();

function audit($mod, $action, $target, $result, $extra = array())
{
	$GLOBALS['t105_audit'][] = array($mod, $action, $target, $result, $extra);
}

$GLOBALS['t105_daocall'] = null;
$GLOBALS['t105_apicall'] = null;

function daocall($mod, $func, $args = array())
{
	if (is_callable($GLOBALS['t105_daocall'])) {
		return call_user_func($GLOBALS['t105_daocall'], $mod, $func, $args);
	}

	return false;
}

function apicall($mod, $func, $args = array())
{
	if (is_callable($GLOBALS['t105_apicall'])) {
		return call_user_func($GLOBALS['t105_apicall'], $mod, $func, $args);
	}

	return false;
}

/* ── 1. admin/control/health.ctl.php ────────────────────────────── */
$health_src = (string) @file_get_contents($web . '/admin/control/health.ctl.php');
$m_toggle = t105_extract_block($health_src, 'public function toggleTarget()');
$m_enabled = t105_extract_block($health_src, 'public function setEnabled()');
$m_settings = t105_extract_block($health_src, 'public function saveSettings()');

if ($m_toggle !== '' && $m_enabled !== '' && $m_settings !== '') {
	foreach (array('m_toggle', 'm_enabled', 'm_settings') as $v) {
		$$v = str_replace('exit(', 't105_exit(', $$v);
		$$v = str_replace('header(', 't105_header(', $$v);
	}

	eval('class T105HealthProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T105Tpl(); }
		public function require_post() {}
		public function index() { return "INDEX"; }
		' . $m_toggle . '
		' . $m_enabled . '
		' . $m_settings . '
	}');
}

$GLOBALS['t105_health_saved'] = array();
$GLOBALS['t105_health_toggle_api'] = array();
$GLOBALS['t105_health_many'] = null;
$GLOBALS['t105_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'healthnode' && $func === 'save') {
		$GLOBALS['t105_health_saved'][] = $args;
		return true;
	}

	if ($mod === 'setting' && $func === 'addMany') {
		$GLOBALS['t105_health_many'] = $args;
		return true;
	}

	return false;
};
$GLOBALS['t105_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'healthprobe' && $func === 'setEnabled') {
		$GLOBALS['t105_health_toggle_api'][] = $args;
		return true;
	}

	return false;
};

t105_reset_warnings();
$_REQUEST = array('name' => 't1', 'enabled' => array('x'));
$hp = new T105HealthProbe();
$r = t105_run(function () use ($hp) { $hp->toggleTarget(); });
$j = is_string($r['exit']) ? json_decode($r['exit'], true) : null;
t105_check('health toggleTarget 对 enabled 数组降级为 0 并正常返回 JSON',
	$r['error'] === null && is_array($j) && !empty($j['success'])
	&& count($GLOBALS['t105_health_saved']) === 1
	&& $GLOBALS['t105_health_saved'][0][1]['enabled'] === 0 && t105_no_warnings());

$_REQUEST = array('name' => 't1', 'enabled' => '1');
$r = t105_run(function () use ($hp) { $hp->toggleTarget(); });
t105_check('health toggleTarget enabled=1 保持启用',
	$r['error'] === null && $GLOBALS['t105_health_saved'][1][1]['enabled'] === 1);

t105_reset_warnings();
$_REQUEST = array('enabled' => array('x'));
$r = t105_run(function () use ($hp) { return $hp->setEnabled(); });
t105_check('health setEnabled 对 enabled 数组降级为 0',
	$r['error'] === null && $r['ret'] === 'INDEX'
	&& count($GLOBALS['t105_health_toggle_api']) === 1
	&& $GLOBALS['t105_health_toggle_api'][0][0] === 0 && t105_no_warnings());

$_REQUEST = array('enabled' => '1');
$r = t105_run(function () use ($hp) { return $hp->setEnabled(); });
t105_check('health setEnabled enabled=1 保持启用',
	$r['error'] === null && $GLOBALS['t105_health_toggle_api'][1][0] === 1);

t105_reset_warnings();
$GLOBALS['t105_headers'] = array();
$_REQUEST = array('auto_del' => array('x'), 'notify' => array('x'));
$r = t105_run(function () use ($hp) { $hp->saveSettings(); });
$many = is_array($GLOBALS['t105_health_many']) ? $GLOBALS['t105_health_many'][0] : array();
t105_check('health saveSettings 对数组选项降级（auto_del=0/notify 默认 1）',
	$r['error'] === null && $r['exit'] === ''
	&& isset($many['healthprobe_auto_del'], $many['healthprobe_notify'])
	&& $many['healthprobe_auto_del'] === 0 && $many['healthprobe_notify'] === 1
	&& count($GLOBALS['t105_headers']) === 1 && t105_no_warnings());

$_REQUEST = array('auto_del' => '1', 'notify' => '0');
$r = t105_run(function () use ($hp) { $hp->saveSettings(); });
$many = is_array($GLOBALS['t105_health_many']) ? $GLOBALS['t105_health_many'][0] : array();
t105_check('health saveSettings 标量开关保持原语义',
	$r['error'] === null && $many['healthprobe_auto_del'] === 1 && $many['healthprobe_notify'] === 0);

/* ── 2. admin/control/servers.ctl.php ───────────────────────────── */
$servers_src = (string) @file_get_contents($web . '/admin/control/servers.ctl.php');
$m_tools = t105_extract_block($servers_src, 'public function tools()');
$m_splist = t105_extract_block($servers_src, 'public function serverPageList()');

if ($m_tools !== '' && $m_splist !== '') {
	eval('class T105ServersProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T105Tpl(); }
		public function assign($k, $v) { $this->_tpl->assign($k, $v); }
		public function fetch($tpl) { return "TPL:" . $tpl; }
		' . $m_tools . '
		' . $m_splist . '
	}');
}

$GLOBALS['t105_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'views' && $func === 'viewsList') {
		return array();
	}

	if ($mod === 'slaves' && $func === 'slavesGet') {
		return array(
			'dirty-row',
			array('slave' => array('bad')),
			array('other' => 'x'),
			array('slave' => 'slave1'),
		);
	}

	if ($mod === 'servers' && $func === 'serverPageList') {
		return array(
			array('server' => 's1'),
			'dirty-row',
			array('name' => 'noserver'),
			array('server' => 's2'),
		);
	}

	return false;
};

t105_reset_warnings();
$_REQUEST = array('server' => array('x'), 'domain' => 'd.example.com', 'view' => 'v', 'node' => 'n');
$sp = new T105ServersProbe();
$r = t105_run(function () use ($sp) { return $sp->tools(); });
t105_check('服务器 DNS 工具页跳过脏辅服务器行并归一节点下拉',
	$r['error'] === null && $r['ret'] === 'TPL:servers/tools.html'
	&& $sp->_tpl->vars['nodes'] === array('localhost', 'slave1') && t105_no_warnings());

$GLOBALS['t105_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'servers' && $func === 'serverPageList') {
		return array(
			array('server' => 's1'),
			'dirty-row',
			array('name' => 'noserver'),
			array('server' => 's2'),
		);
	}

	if ($mod === 'slaves' && $func === 'slavesGet') {
		return array(
			'dirty-row',
			array('server' => 's1', 'slave' => 'sl1'),
			array('server' => 's2'),
			array('server' => 's1', 'slave' => 'sl2'),
			array('server' => 's2', 'slave' => array('bad')),
		);
	}

	return false;
};

t105_reset_warnings();
$_REQUEST = array('page' => array('x'));
$sp = new T105ServersProbe();
$r = t105_run(function () use ($sp) { return $sp->serverPageList(); });
$list = isset($sp->_tpl->vars['list']) ? $sp->_tpl->vars['list'] : array();
t105_check('服务器分页列表跳过脏行并安全聚合辅服务器',
	$r['error'] === null && $r['ret'] === 'TPL:servers/pagelist.html'
	&& count($list) === 2
	&& $list[0]['server'] === 's1' && count($list[0]['slaves']) === 2
	&& $list[1]['server'] === 's2' && count($list[1]['slaves']) === 0
	&& $sp->_tpl->vars['page'] === 1 && t105_no_warnings());

/* ── 3. admin/control/certdeploy.ctl.php ────────────────────────── */
$cdeploy_src = (string) @file_get_contents($web . '/admin/control/certdeploy.ctl.php');
$m_pl = t105_extract_block($cdeploy_src, 'public function pageList()');
$m_norm = t105_extract_block($cdeploy_src, 'private function normalizeResult(');
$m_del = t105_extract_block($cdeploy_src, 'public function del()');

if ($m_pl !== '' && $m_norm !== '' && $m_del !== '') {
	$m_del = str_replace('exit(', 't105_exit(', $m_del);
	eval('class T105CertdeployProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T105Tpl(); }
		public function require_post() {}
		' . $m_pl . '
		' . $m_norm . '
		' . $m_del . '
	}');
}

$GLOBALS['t105_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'vhost' && $func === 'listCertVhostNames') {
		return array('v1', 'v2');
	}

	if ($mod === 'manynode' && $func === 'get') {
		return array(
			'dirty-row',
			array('name' => array('bad')),
			array('other' => 'x'),
			array('name' => 'n1'),
		);
	}

	if ($mod === 'setting' && $func === 'get') {
		return null;
	}

	if ($mod === 'certtask' && $func === 'get') {
		return array('vhost' => 'v9', 'node' => array('bad'));
	}

	return false;
};
$GLOBALS['t105_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'certtask' && $func === 'listTasks') {
		return array('total' => 1, 'list' => array(array('id' => 1)), 'counts' => array());
	}

	if ($mod === 'certtask' && $func === 'deleteTask') {
		return true;
	}

	return false;
};

t105_reset_warnings();
$_REQUEST = array('status' => 'pending', 'page' => '1');
$cp = new T105CertdeployProbe();
$r = t105_run(function () use ($cp) { return $cp->pageList(); });
t105_check('证书分发列表跳过脏节点行并保留有效节点名',
	$r['error'] === null && $r['ret'] === 'TPL:certdeploy/list.html'
	&& $cp->_tpl->vars['nodes'] === array('n1')
	&& $cp->_tpl->vars['vhosts'] === array('v1', 'v2') && t105_no_warnings());

$GLOBALS['t105_audit'] = array();
t105_reset_warnings();
$_REQUEST = array('id' => '7');
$cp = new T105CertdeployProbe();
$r = t105_run(function () use ($cp) { return $cp->del(); });
t105_check('证书分发删除对脏 task 行安全回落审计目标',
	$r['error'] === null && $r['ret'] === 'TPL:msg.html'
	&& count($GLOBALS['t105_audit']) === 1
	&& $GLOBALS['t105_audit'][0][2] === 'task#7' && t105_no_warnings());

$GLOBALS['t105_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'certtask' && $func === 'get') {
		return array('vhost' => 'v9', 'node' => 'n9');
	}

	return false;
};
$GLOBALS['t105_audit'] = array();
$r = t105_run(function () use ($cp) { return $cp->del(); });
t105_check('证书分发删除正常 task 行审计保留 vhost@node',
	$r['error'] === null && count($GLOBALS['t105_audit']) === 1
	&& $GLOBALS['t105_audit'][0][2] === 'v9@n9' && t105_no_warnings());

/* ── 4. admin/control/backup.ctl.php::check_mysql ───────────────── */
$backup_src = (string) @file_get_contents($web . '/admin/control/backup.ctl.php');
$m_mysql = t105_extract_block($backup_src, 'public function check_mysql()');

if ($m_mysql !== '') {
	eval('class T105BackupProbe { ' . $m_mysql . ' }');
}

t105_reset_warnings();
$GLOBALS['node_cfg'] = array();
$bp = new T105BackupProbe();
$r = t105_run(function () use ($bp) { return $bp->check_mysql(); });
t105_check('check_mysql 在 node_cfg 缺失时安全返回 false',
	$r['error'] === null && $r['ret'] === false && t105_no_warnings());

t105_reset_warnings();
$GLOBALS['node_cfg'] = array('localhost' => array(
	'db_user' => array('bad'),
	'db_passwd' => 'pass',
	'db_port' => array('bad'),
));
$r = t105_run(function () use ($bp) { return $bp->check_mysql(); });
t105_check('check_mysql 对非标量 db_user/db_port 安全拒绝',
	$r['error'] === null && $r['ret'] === false && t105_no_warnings());

/* ── 5. 源级检查：只读页锁释放与输入收敛 ──────────────────────── */
$hostcdn_src = (string) @file_get_contents($web . '/admin/control/hostcdn.ctl.php');
$m_hcdn = t105_extract_block($hostcdn_src, 'public function hostcdn()');
$rel = $m_hcdn !== '' ? strpos($m_hcdn, 'ep_session_release_lock()') : false;
$slow = $m_hcdn !== '' ? strpos($m_hcdn, '$this->addTable()') : false;
t105_check('hostcdn 只读页在 WHM 建表/读链前释放会话锁',
	$rel !== false && $slow !== false && $rel < $slow);

t105_check('health 控制器输入不再直用 intval($_REQUEST[*]) 数组陷阱',
	strpos($health_src, "intval(\$_REQUEST['enabled'])") === false
	&& strpos($health_src, "intval(\$_REQUEST['auto_del'])") === false
	&& strpos($health_src, "intval(\$_REQUEST['notify'])") === false
	&& strpos($health_src, "ep_request_str('notify', '1')") !== false);

t105_check('servers 控制器包含脏行守卫与空 slaves 兜底',
	strpos($servers_src, "if (is_array(\$slave) && isset(\$slave['slave']) && is_scalar(\$slave['slave']))") !== false
	&& strpos($servers_src, '$clean_list = array();') !== false
	&& strpos($servers_src, "if (is_array(\$sl) && isset(\$sl['server'], \$sl['slave'])") !== false
	&& strpos($servers_src, "\$li['slaves'] = array();") !== false);

t105_check('certdeploy 控制器包含节点脏行守卫与 task 目标回落',
	strpos($cdeploy_src, "if (is_array(\$n) && isset(\$n['name']) && is_scalar(\$n['name']))") !== false
	&& strpos($cdeploy_src, "\$target = 'task#' . \$id;") !== false
	&& strpos($cdeploy_src, "is_scalar(\$task['vhost']) && is_scalar(\$task['node'])") !== false);

t105_check('check_mysql 源级守卫 node_cfg 与标量字段',
	strpos($backup_src, "isset(\$GLOBALS['node_cfg']['localhost']) && is_array(\$GLOBALS['node_cfg']['localhost'])") !== false
	&& strpos($backup_src, "\$user = isset(\$G['db_user']) && is_scalar(\$G['db_user']) ? strval(\$G['db_user']) : '';") !== false
	&& strpos($backup_src, "\$port = isset(\$G['db_port']) && is_scalar(\$G['db_port']) ? intval(\$G['db_port']) : 3306;") !== false);

restore_error_handler();
printf("\nPHP admin_health_servers_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
