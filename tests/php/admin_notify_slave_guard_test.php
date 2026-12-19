<?php
/**
 * 第 106 轮：通知渠道脏行/数组摘要、辅服务器脏行与 skey 白名单、远程备份脏配置回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t106_check($label, $actual, $expected = true)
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

$GLOBALS['t106_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t106_warnings'][] = $errstr;
	return true;
});

function t106_reset_warnings()
{
	$GLOBALS['t106_warnings'] = array();
}

function t106_no_warnings()
{
	return count($GLOBALS['t106_warnings']) === 0;
}

function t106_extract_block($src, $needle)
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

class T106ExitException extends Exception
{
}

function t106_exit($msg = '')
{
	throw new T106ExitException(is_string($msg) ? $msg : strval($msg));
}

function t106_run($fn)
{
	try {
		$ret = $fn();
		return array('ret' => $ret, 'exit' => null, 'error' => null);
	}
	catch (T106ExitException $e) {
		return array('ret' => null, 'exit' => $e->getMessage(), 'error' => null);
	}
	catch (Throwable $e) {
		return array('ret' => null, 'exit' => null, 'error' => get_class($e) . ':' . $e->getMessage());
	}
}

class T106Tpl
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

if (!class_exists('Control')) {
	class Control
	{
		public $_tpl;

		public function __construct()
		{
			$this->_tpl = new T106Tpl();
		}

		public function __destruct()
		{
		}

		public function require_post()
		{
		}

		public function assign($key, $value)
		{
			$this->_tpl->assign($key, $value);
		}

		public function fetch($tpl)
		{
			return $this->_tpl->fetch($tpl);
		}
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

		if ($type === 'int') {
			return preg_match('/^-?[0-9]+$/', $param) ? $param : '';
		}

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
		$GLOBALS['t106_lock_count'] = isset($GLOBALS['t106_lock_count']) ? $GLOBALS['t106_lock_count'] + 1 : 1;
		return true;
	}
}

$GLOBALS['t106_audit'] = array();

function audit($mod, $action, $target, $result, $extra = array())
{
	$GLOBALS['t106_audit'][] = array($mod, $action, $target, $result, $extra);
}

$GLOBALS['t106_daocall'] = null;
$GLOBALS['t106_apicall'] = null;

function daocall($mod, $func, $args = array())
{
	if (is_callable($GLOBALS['t106_daocall'])) {
		return call_user_func($GLOBALS['t106_daocall'], $mod, $func, $args);
	}

	return false;
}

function apicall($mod, $func, $args = array())
{
	if (is_callable($GLOBALS['t106_apicall'])) {
		return call_user_func($GLOBALS['t106_apicall'], $mod, $func, $args);
	}

	return false;
}

require_once $web . '/admin/control/notify.ctl.php';
require_once $web . '/admin/control/backupremote.ctl.php';

/* ── 1. notify.ctl.php ──────────────────────────────────────────── */
$notify = new NotifyControl();

$GLOBALS['t106_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'notifychannel' && $func === 'ensureTable') {
		return true;
	}

	if ($mod === 'notifychannel' && $func === 'pageList') {
		return array(
			array('id' => 1, 'name' => 'ok', 'type' => 'smtp', 'enabled' => 1, 'remark' => 'r',
				'config' => '{}', 'last_status' => 0, 'last_time' => 0, 'last_error' => '', 'createtime' => 100),
			'dirty-row',
			array('id' => 2, 'type' => 'webhook', 'name' => array('bad')),
		);
	}

	return false;
};
$GLOBALS['t106_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'notify' && $func === 'decodeConfig') {
		$row = isset($args[0]) && is_array($args[0]) ? $args[0] : array();
		if (isset($row['id']) && intval($row['id']) === 1) {
			return array('to' => array('bad'), 'host' => array('x'), 'port' => array('y'));
		}
		if (isset($row['id']) && intval($row['id']) === 2) {
			return array('url' => array('bad'));
		}
		return array();
	}

	return false;
};

t106_reset_warnings();
$_REQUEST = array('page' => '1');
$r = t106_run(function () use ($notify) { return $notify->pageList(); });
$list = isset($notify->_tpl->vars['list']) ? $notify->_tpl->vars['list'] : array();
t106_check('通知列表跳过非数组脏行并对数组 config 摘要安全降级',
	$r['error'] === null && $r['ret'] === 'TPL:notify/list.html'
	&& count($list) === 2
	&& $list[0]['name'] === 'ok' && strpos($list[0]['target'], '未填收件人') !== false
	&& $list[1]['name'] === '' && $list[1]['target'] === '未填地址'
	&& t106_no_warnings());

$GLOBALS['t106_audit'] = array();
$GLOBALS['t106_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'notifychannel' && $func === 'ensureTable') {
		return true;
	}
	if ($mod === 'notifychannel' && $func === 'get') {
		return array('id' => 5, 'name' => array('bad'), 'type' => array('x'));
	}
	if ($mod === 'notifychannel' && $func === 'del') {
		return false;
	}
	return false;
};

t106_reset_warnings();
$_REQUEST = array('id' => '5');
$r = t106_run(function () use ($notify) { return $notify->del(); });
t106_check('通知删除对脏 name/type 行安全回落审计目标',
	$r['error'] === null && $r['ret'] === 'TPL:msg.html'
	&& count($GLOBALS['t106_audit']) === 1
	&& $GLOBALS['t106_audit'][0][2] === '#5' && t106_no_warnings());

$GLOBALS['t106_audit'] = array();
$GLOBALS['t106_toggled'] = array();
$GLOBALS['t106_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'notifychannel' && $func === 'ensureTable') {
		return true;
	}
	if ($mod === 'notifychannel' && $func === 'get') {
		return array('id' => 6, 'name' => array('bad'), 'enabled' => array('x'));
	}
	if ($mod === 'notifychannel' && $func === 'setEnabled') {
		$GLOBALS['t106_toggled'][] = $args;
		return false;
	}
	return false;
};

t106_reset_warnings();
$_REQUEST = array('id' => '6');
$r = t106_run(function () use ($notify) { return $notify->toggle(); });
t106_check('通知切换对脏 enabled/name 行按 0 处理并安全回落',
	$r['error'] === null && $r['ret'] === 'TPL:msg.html'
	&& count($GLOBALS['t106_toggled']) === 1 && $GLOBALS['t106_toggled'][0][1] === 1
	&& count($GLOBALS['t106_audit']) === 1 && $GLOBALS['t106_audit'][0][2] === '#6'
	&& t106_no_warnings());

$GLOBALS['t106_toggled'] = array();
$GLOBALS['t106_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'notifychannel' && $func === 'ensureTable') {
		return true;
	}
	if ($mod === 'notifychannel' && $func === 'get') {
		return array('id' => 8, 'name' => 'ok', 'enabled' => 1);
	}
	if ($mod === 'notifychannel' && $func === 'setEnabled') {
		$GLOBALS['t106_toggled'][] = $args;
		return true;
	}
	if ($mod === 'notifychannel' && $func === 'pageList') {
		return array();
	}
	return false;
};
$r = t106_run(function () use ($notify) { return $notify->toggle(); });
t106_check('通知切换正常行 enabled=1 取反为 0',
	$r['error'] === null && count($GLOBALS['t106_toggled']) === 1
	&& $GLOBALS['t106_toggled'][0][1] === 0 && t106_no_warnings());

$GLOBALS['t106_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'notifychannel' && $func === 'ensureTable') {
		return true;
	}
	if ($mod === 'notifychannel' && $func === 'get') {
		return array('id' => 9, 'type' => 'webhook', 'name' => array('bad'), 'config' => '{}');
	}
	return false;
};
$GLOBALS['t106_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'notify' && $func === 'decodeConfig') {
		return array('headers' => array('X-Test' => array('bad'), 'Y-Test' => '1'));
	}
	return false;
};

t106_reset_warnings();
$_REQUEST = array('id' => '9');
$r = t106_run(function () use ($notify) { return $notify->addFrom(); });
$ch = isset($notify->_tpl->vars['channel']) ? $notify->_tpl->vars['channel'] : array();
t106_check('通知编辑表单对脏 name 与数组 header 值安全归一',
	$r['error'] === null && $r['ret'] === 'TPL:notify/from.html'
	&& isset($ch['name']) && $ch['name'] === ''
	&& isset($ch['cfg']['headers']) && $ch['cfg']['headers'] === 'Y-Test: 1'
	&& t106_no_warnings());

$GLOBALS['t106_audit'] = array();
$GLOBALS['t106_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'notifychannel' && $func === 'ensureTable') {
		return true;
	}
	if ($mod === 'notifychannel' && $func === 'get') {
		return array('name' => array('bad'), 'type' => array('bad'));
	}
	return false;
};
$GLOBALS['t106_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'notify' && $func === 'testSend') {
		return array('success' => false, 'status' => array('x'), 'error' => array('y'),
			'msg' => array('z'), 'http_code' => array('h'));
	}
	return false;
};

t106_reset_warnings();
$_REQUEST = array('id' => '7');
ob_start();
$r = t106_run(function () use ($notify) { return $notify->testSend(); });
$out = ob_get_clean();
$j = json_decode($out, true);
t106_check('通知测试发送对脏渠道行/数组结果字段归一为合法 JSON',
	$r['error'] === null && is_array($j)
	&& $j['status'] === 'failed' && $j['error'] === '' && $j['msg'] === '发送失败'
	&& $j['http_code'] === 0 && $j['name'] === '' && $j['type'] === ''
	&& count($GLOBALS['t106_audit']) === 1 && $GLOBALS['t106_audit'][0][2] === '#7'
	&& t106_no_warnings());

/* ── 2. slave.ctl.php ───────────────────────────────────────────── */
$slave_src = (string) @file_get_contents($web . '/admin/control/slave.ctl.php');
$m_check = t106_extract_block($slave_src, 'public function checkSlave()');
$m_all = t106_extract_block($slave_src, 'public function slaveGetAll()');
$m_plist = t106_extract_block($slave_src, 'public function slavePageList()');

if ($m_check !== '' && $m_all !== '' && $m_plist !== '') {
	foreach (array('m_check', 'm_all', 'm_plist') as $v) {
		$$v = str_replace('exit(', 't106_exit(', $$v);
	}

	eval('class T106SlaveProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T106Tpl(); }
		' . $m_check . '
		' . $m_all . '
		' . $m_plist . '
	}');
}

$GLOBALS['t106_dns_calls'] = array();
$GLOBALS['t106_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'slaves' && $func === 'slavesGet') {
		return array('skey' => array('bad'));
	}
	return false;
};
$GLOBALS['t106_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'dnssync' && $func === 'test_dns') {
		$GLOBALS['t106_dns_calls'][] = $args;
		return true;
	}
	return false;
};

t106_reset_warnings();
$_REQUEST = array('slave' => '1.2.3.4', 'server' => 'ns1');
$sl = new T106SlaveProbe();
$r = t106_run(function () use ($sl) { return $sl->checkSlave(); });
$j = is_string($r['exit']) ? json_decode($r['exit'], true) : null;
t106_check('辅节点连通检测对数组 skey 归一为空并拒绝探测',
	$r['error'] === null && is_array($j) && $j['code'] === 400
	&& strpos($j['msg'], '主节和安全码不能为空') !== false
	&& count($GLOBALS['t106_dns_calls']) === 0 && t106_no_warnings());

$GLOBALS['t106_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'slaves' && $func === 'slavesGet') {
		return array('skey' => 'skey123');
	}
	return false;
};
$GLOBALS['t106_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'dnssync' && $func === 'test_dns') {
		$GLOBALS['t106_dns_calls'][] = $args;
		return new T106WhmResult();
	}
	return false;
};
class T106WhmResult
{
	public function getCode()
	{
		return 200;
	}

	public function get($k)
	{
		return '';
	}
}

$r = t106_run(function () use ($sl) { return $sl->checkSlave(); });
$j = is_string($r['exit']) ? json_decode($r['exit'], true) : null;
t106_check('辅节点连通检测正常 skey 路径可用',
	$r['error'] === null && is_array($j) && $j['code'] === 200
	&& count($GLOBALS['t106_dns_calls']) === 1
	&& $GLOBALS['t106_dns_calls'][0][0]['skey'] === 'skey123' && t106_no_warnings());

$GLOBALS['t106_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'slaves' && $func === 'slavesGet') {
		return array(
			array('server' => 'ns1', 'slave' => '1.1.1.1', 'skey' => 'secret'),
			'dirty-row',
			array('server' => 'ns1'),
			array('server' => array('bad'), 'slave' => '2.2.2.2'),
			array('server' => 'ns1', 'slave' => '2.2.2.2', 'skey' => 'secret2'),
		);
	}
	return false;
};

t106_reset_warnings();
$r = t106_run(function () use ($sl) { return $sl->slaveGetAll(); });
$j = is_string($r['exit']) ? json_decode($r['exit'], true) : null;
t106_check('辅节点 JSON 列表跳过脏行、白名单输出且不泄露 skey',
	$r['error'] === null && is_array($j) && $j['count'] === 2
	&& count($j['slaves']) === 2
	&& $j['slaves'][0] === array('server' => 'ns1', 'slave' => '1.1.1.1')
	&& $j['slaves'][1] === array('server' => 'ns1', 'slave' => '2.2.2.2')
	&& !isset($j['slaves'][0]['skey']) && t106_no_warnings());

$GLOBALS['t106_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'slaves' && $func === 'slavePageList') {
		return array(
			array('server' => 'ns1', 'slave' => '1.1.1.1', 'ns' => 'ns.x.', 'skey' => 'k1'),
			'dirty-row',
			array('server' => 'ns1', 'slave' => array('bad')),
			array('server' => 'ns1', 'slave' => '2.2.2.2'),
		);
	}
	return false;
};

t106_reset_warnings();
$_REQUEST = array('server' => 'ns1', 'page' => '1');
$r = t106_run(function () use ($sl) { return $sl->slavePageList(); });
$list = isset($sl->_tpl->vars['list']) ? $sl->_tpl->vars['list'] : array();
t106_check('辅节点分页列表跳过脏行并归一 ns/skey 字段',
	$r['error'] === null && $r['ret'] === 'TPL:slave/pagelist.html'
	&& count($list) === 2
	&& $list[0]['ns'] === 'ns.x.' && $list[0]['skey'] === 'k1'
	&& $list[1]['ns'] === '' && $list[1]['skey'] === ''
	&& t106_no_warnings());

/* ── 3. backupremote.ctl.php ────────────────────────────────────── */
$bkp = new BackupremoteControl();

$GLOBALS['t106_daocall'] = function ($mod, $func, $args) {
	if ($mod === 'setting' && $func === 'getAll') {
		return array('backup_remote_type' => array('bad'));
	}
	if ($mod === 'setting' && $func === 'get') {
		$key = isset($args[0]) ? $args[0] : '';
		if ($key === 'sftp_passwd' || $key === 'ftp_host') {
			return array('bad');
		}
		return '';
	}
	return false;
};
$GLOBALS['t106_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'remotestorage' && $func === 'cron_exists') {
		return false;
	}
	return false;
};

t106_reset_warnings();
$r = t106_run(function () use ($bkp) { return $bkp->addForm(); });
t106_check('远程备份表单对数组 backup_remote_type 回落 ftp 无告警',
	$r['error'] === null && $r['ret'] === 'TPL:backup/remote.html'
	&& $bkp->_tpl->vars['remote_type'] === 'ftp' && t106_no_warnings());

$ref = new ReflectionClass('BackupremoteControl');
$pref = $ref->newInstanceWithoutConstructor();
$m_pres = $ref->getMethod('preserveSecret');
$m_val = $ref->getMethod('validateType');

if (PHP_VERSION_ID < 80100) {
	$m_pres->setAccessible(true);
	$m_val->setAccessible(true);
}

t106_reset_warnings();
$saved = $m_pres->invoke($pref, '', 'sftp_passwd');
t106_check('preserveSecret 对非标量历史值安全降级为空串',
	$saved === '' && t106_no_warnings());

$err = $m_val->invoke($pref, 'ftp', 21, '', '', '', '', '', '', '', '', '');
t106_check('validateType ftp 分支对非标量历史主机安全报缺失',
	is_string($err) && strpos($err, 'FTP 主机地址和账号不能为空') !== false && t106_no_warnings());

restore_error_handler();
printf("\nPHP admin_notify_slave_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
