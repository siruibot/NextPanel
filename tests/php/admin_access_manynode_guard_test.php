<?php
/**
 * 第 107 轮：过滤关键词导出/只读页会话锁、多节点列表脏行与数组状态开关回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t107_check($label, $actual, $expected = true)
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

$GLOBALS['t107_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t107_warnings'][] = $errstr;
	return true;
});

function t107_reset_warnings()
{
	$GLOBALS['t107_warnings'] = array();
}

function t107_no_warnings()
{
	return count($GLOBALS['t107_warnings']) === 0;
}

function t107_extract_block($src, $needle)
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

class T107ExitException extends Exception
{
}

function t107_exit($msg = '')
{
	throw new T107ExitException(is_string($msg) ? $msg : strval($msg));
}

function t107_header($header = '')
{
	$GLOBALS['t107_headers'][] = $header;
}

function t107_run($fn)
{
	try {
		$ret = $fn();
		return array('ret' => $ret, 'exit' => null, 'error' => null);
	}
	catch (T107ExitException $e) {
		return array('ret' => null, 'exit' => $e->getMessage(), 'error' => null);
	}
	catch (Throwable $e) {
		return array('ret' => null, 'exit' => null, 'error' => get_class($e) . ':' . $e->getMessage());
	}
}

class T107Tpl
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

	public function display($tpl)
	{
		$this->fetched[] = $tpl;
		return 'TPL:' . $tpl;
	}
}

function ep_request_str($key, $default = '', $src = null, $trim = true)
{
	$val = isset($_REQUEST[$key]) ? $_REQUEST[$key] : $default;

	if (!is_scalar($val)) {
		return $default;
	}

	return $trim ? trim(strval($val)) : strval($val);
}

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

function ep_strip_html_chars($v)
{
	if (!is_scalar($v)) {
		return '';
	}

	return preg_replace('/[<>"\'`\\\\\x00-\x1F\x7F]/', '', strval($v));
}

function ep_session_release_lock()
{
	$GLOBALS['t107_lock_count'] = isset($GLOBALS['t107_lock_count']) ? $GLOBALS['t107_lock_count'] + 1 : 1;
	return true;
}

function get_number_version()
{
	return '5.0.0';
}

$GLOBALS['t107_audit'] = array();

function audit($mod, $action, $target, $result, $extra = array())
{
	$GLOBALS['t107_audit'][] = array($mod, $action, $target, $result, $extra);
}

$GLOBALS['t107_daocall'] = null;
$GLOBALS['t107_apicall'] = null;

function daocall($mod, $func, $args = array())
{
	if (is_callable($GLOBALS['t107_daocall'])) {
		return call_user_func($GLOBALS['t107_daocall'], $mod, $func, $args);
	}

	return false;
}

function apicall($mod, $func, $args = array())
{
	if (is_callable($GLOBALS['t107_apicall'])) {
		return call_user_func($GLOBALS['t107_apicall'], $mod, $func, $args);
	}

	return false;
}

/* ── 1. admin/control/access.ctl.php ───────────────────────────── */
$access_src = (string) @file_get_contents($web . '/admin/control/access.ctl.php');
$m_save = t107_extract_block($access_src, 'public function saveFile()');

if ($m_save !== '') {
	$m_save = str_replace('exit(', 't107_exit(', $m_save);
	$m_save = str_replace('header(', 't107_header(', $m_save);
	eval('class T107AccessProbe { ' . $m_save . ' }');
}

$GLOBALS['t107_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'filter' && $func === 'listFilter') {
		return array(
			array('value' => 'badword'),
			'dirty-row',
			array('value' => array('bad')),
			array('value' => 'second'),
		);
	}

	return false;
};

t107_reset_warnings();
$ap = new T107AccessProbe();
ob_start();
$r = t107_run(function () use ($ap) { return $ap->saveFile(); });
$out = ob_get_clean();
t107_check('过滤关键词导出跳过脏行并只输出标量 value',
	$r['error'] === null && $r['exit'] === ''
	&& $out === "badword\r\nsecond\r\n"
	&& count($GLOBALS['t107_headers']) === 2 && t107_no_warnings());

$m_filter = t107_extract_block($access_src, 'public function filterFrom()');
$m_ip = t107_extract_block($access_src, 'public function ip()');
$rel_f = $m_filter !== '' ? strpos($m_filter, 'ep_session_release_lock()') : false;
$slow_f = $m_filter !== '' ? strpos($m_filter, 'new Access(null,') : false;
$rel_i = $m_ip !== '' ? strpos($m_ip, 'ep_session_release_lock()') : false;
$slow_i = $m_ip !== '' ? strpos($m_ip, 'new Access()') : false;
t107_check('过滤规则页/IP 封禁页在 WHM 读链前释放会话锁',
	$rel_f !== false && $slow_f !== false && $rel_f < $slow_f
	&& $rel_i !== false && $slow_i !== false && $rel_i < $slow_i);

/* ── 2. admin/control/manynode.ctl.php ─────────────────────────── */
$mn_src = (string) @file_get_contents($web . '/admin/control/manynode.ctl.php');
$m_norm = t107_extract_block($mn_src, 'private function normalizeRegion(');
$m_page = t107_extract_block($mn_src, 'public function pageList()');
$m_auto = t107_extract_block($mn_src, 'public function autoSync()');
$m_toggle = t107_extract_block($mn_src, 'public function toggle()');
$m_up = t107_extract_block($mn_src, 'public function upgradeNode()');

if ($m_norm !== '' && $m_page !== '') {
	eval('class T107ManyPageProbe {
		public $daoname = "manynode";
		public $_tpl;
		public function __construct() { $this->_tpl = new T107Tpl(); }
		public function display($tpl) { return $this->_tpl->display($tpl); }
		' . $m_norm . '
		' . $m_page . '
	}');
}

if ($m_auto !== '' && $m_toggle !== '' && $m_up !== '') {
	foreach (array('m_auto', 'm_toggle', 'm_up') as $v) {
		$$v = str_replace('exit(', 't107_exit(', $$v);
	}

	eval('class T107ManyActionProbe {
		public $daoname = "manynode";
		public $_tpl;
		public function __construct() { $this->_tpl = new T107Tpl(); }
		public function require_post() {}
		public function pageList() { return "PAGE"; }
		' . $m_auto . '
		' . $m_toggle . '
		' . $m_up . '
	}');
}

$GLOBALS['t107_lock_count'] = 0;
$GLOBALS['t107_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'setting' && $func === 'get') {
		return 'master';
	}

	if ($mod === 'manynode' && $func === 'pageList') {
		return array(
			array('name' => 'n1', 'host' => '1.1.1.1'),
			'dirty-row',
			array('name' => array('bad')),
		);
	}

	if ($mod === 'healthnode' && $func === 'listAll') {
		return array(
			'dirty-row',
			array('node' => array('bad')),
			array('node' => 'n1', 'status' => 1, 'latency' => 20, 'lastcheck' => 100),
			array('node' => 'n2'),
		);
	}

	if ($mod === 'manynode' && $func === 'regions') {
		return array('r1');
	}

	return false;
};
$GLOBALS['t107_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'cdnPrimary' && $func === 'autoSyncStatus') {
		return array('enabled' => 1, 'cron_installed' => 1, 'interval_minutes' => 10);
	}

	return false;
};

t107_reset_warnings();
$_REQUEST = array('page' => '1');
$mp = new T107ManyPageProbe();
$r = t107_run(function () use ($mp) { return $mp->pageList(); });
$list = isset($mp->_tpl->vars['list']) ? $mp->_tpl->vars['list'] : array();
t107_check('多节点列表跳过非数组节点行并安全聚合健康探测脏行',
	$r['error'] === null && $r['ret'] === 'TPL:manynode/pagelist.html'
	&& $GLOBALS['t107_lock_count'] >= 1
	&& count($list) === 2
	&& $list[0]['name'] === 'n1' && $list[0]['health_status'] === 1
	&& $list[0]['health_latency'] === 20 && $list[0]['health_lastcheck'] === 100
	&& $list[1]['health_status'] === -1
	&& $mp->_tpl->vars['auto_sync'] === 1 && t107_no_warnings());

$GLOBALS['t107_setting_calls'] = array();
$GLOBALS['t107_cron_calls'] = array();
$GLOBALS['t107_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'setting' && $func === 'add') {
		$GLOBALS['t107_setting_calls'][] = $args;
		return true;
	}
	if ($mod === 'manynode' && $func === 'get') {
		return 'dirty-nodes';
	}
	return false;
};
$GLOBALS['t107_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'cdnPrimary' && ($func === 'install_cron' || $func === 'uninstall_cron')) {
		$GLOBALS['t107_cron_calls'][] = $func;
		return true;
	}
	return false;
};

$ma = new T107ManyActionProbe();
$_REQUEST = array('status' => array('1'));
$r = t107_run(function () use ($ma) { return $ma->autoSync(); });
t107_check('多节点自动同步开关对 status 数组严格拒绝（不再 intval 成 1）',
	$r['error'] === null && $r['exit'] === '参数错误'
	&& count($GLOBALS['t107_setting_calls']) === 0 && count($GLOBALS['t107_cron_calls']) === 0);

$_REQUEST = array();
$r = t107_run(function () use ($ma) { return $ma->autoSync(); });
t107_check('多节点自动同步开关缺省 status 拒绝',
	$r['error'] === null && $r['exit'] === '参数错误' && count($GLOBALS['t107_setting_calls']) === 0);

t107_reset_warnings();
$_REQUEST = array('status' => '1');
$r = t107_run(function () use ($ma) { return $ma->autoSync(); });
t107_check('多节点自动同步 status=1 正常开启并安装 cron',
	$r['error'] === null && $r['ret'] === 'PAGE'
	&& $GLOBALS['t107_setting_calls'][0][1] === '1'
	&& $GLOBALS['t107_cron_calls'][0] === 'install_cron' && t107_no_warnings());

$_REQUEST = array('status' => '0');
$r = t107_run(function () use ($ma) { return $ma->autoSync(); });
t107_check('多节点自动同步 status=0 正常关闭并卸载 cron',
	$r['error'] === null && $r['ret'] === 'PAGE'
	&& $GLOBALS['t107_setting_calls'][1][1] === '0'
	&& $GLOBALS['t107_cron_calls'][1] === 'uninstall_cron');

$GLOBALS['t107_lock_count'] = 0;
$r = t107_run(function () use ($ma) { return $ma->toggle(); });
t107_check('多节点停用对非数组节点结果安全降级并释放会话锁',
	$r['error'] === null && $r['ret'] === 'PAGE'
	&& $GLOBALS['t107_lock_count'] >= 1
	&& strpos($ma->_tpl->vars['msg'], '当前没有辅节点') !== false && t107_no_warnings());

$GLOBALS['t107_audit'] = array();
$GLOBALS['t107_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'cdnPrimary' && $func === 'upgrade_node') {
		return array('ok' => false, 'error' => array('bad'));
	}
	return false;
};
$_REQUEST = array('name' => 'n1');
$r = t107_run(function () use ($ma) { return $ma->upgradeNode(); });
t107_check('多节点单节点升级对数组 error 安全回落审计文案',
	$r['error'] === null && $r['ret'] === 'PAGE'
	&& count($GLOBALS['t107_audit']) === 1
	&& $GLOBALS['t107_audit'][0][4]['error'] === '接口返回异常' && t107_no_warnings());

t107_check('多节点源级保持健康聚合/自动同步开关旧契约',
	strpos($mn_src, "\$health[\$node_name]['up'] = true") !== false
	&& strpos($mn_src, "\$health[\$node_name]['status'] = \$agg['up'] ? 1 : 0") !== false
	&& strpos($mn_src, "\$raw_status !== '0' && \$raw_status !== '1'") !== false
	&& strpos($mn_src, 'is_array($nodes) && !empty($nodes)') !== false
	&& strpos($mn_src, 'ep_session_release_lock();') !== false);

restore_error_handler();
printf("\nPHP admin_access_manynode_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
