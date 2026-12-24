<?php
/**
 * 第 117 轮：vhost 只读页面会话锁释放、访问控制消息/数组兜底、
 * 站点域名脏返回守卫、顶部栏锁释放与 UtilsAPI::writeConfig 低负载一次性写入回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t117_check($label, $actual, $expected = true)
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

$GLOBALS['t117_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t117_warnings'][] = $errstr;
	return true;
});

function t117_reset_warnings()
{
	$GLOBALS['t117_warnings'] = array();
}

function t117_no_warnings()
{
	return count($GLOBALS['t117_warnings']) === 0;
}

function t117_extract_method($src, $sig)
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

class T117Exit extends Exception
{
}

class T117Tpl
{
	public $vars = array();

	public function assign($k, $v = null)
	{
		$this->vars[$k] = $v;
		return true;
	}

	public function fetch($tpl)
	{
		return 'TPL:' . $tpl;
	}
}

if (!function_exists('needRole')) {
	function needRole($role)
	{
	}
}

if (!function_exists('load_lib')) {
	function load_lib($name)
	{
	}
}

if (!function_exists('load_api')) {
	function load_api($name)
	{
	}
}

if (!function_exists('getRole')) {
	function getRole($role)
	{
		if (isset($GLOBALS['t117_roles'][$role])) {
			return $GLOBALS['t117_roles'][$role];
		}

		return $role === 'vhost' ? 'vh1' : false;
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
		if ($param === null || is_array($param) || is_object($param)) {
			return '';
		}

		return trim(strval($param));
	}
}

if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['t117_lock'] = isset($GLOBALS['t117_lock']) ? $GLOBALS['t117_lock'] + 1 : 1;
		$GLOBALS['t117_order'][] = 'lock';
		return true;
	}
}

if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['t117_api_log'][] = array($module, $method, $args);
		$key = $module . '::' . $method;

		if (array_key_exists($key, $GLOBALS['t117_api'])) {
			return $GLOBALS['t117_api'][$key];
		}

		return false;
	}
}

if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		if ($module === 'setting' && $method === 'get') {
			$name = (is_array($args) && isset($args[0])) ? strval($args[0]) : '';
			return isset($GLOBALS['t117_setting'][$name]) ? $GLOBALS['t117_setting'][$name] : false;
		}

		if ($module === 'vhostinfo' && $method === 'findDomain') {
			$domain = (is_array($args) && isset($args[0])) ? strval($args[0]) : '';
			return isset($GLOBALS['t117_find_map'][$domain]) ? $GLOBALS['t117_find_map'][$domain] : false;
		}

		$key = $module . '::' . $method;

		if (isset($GLOBALS['t117_dao']) && array_key_exists($key, $GLOBALS['t117_dao'])) {
			return $GLOBALS['t117_dao'][$key];
		}

		return false;
	}
}

if (!function_exists('ep_vhost_user')) {
	function ep_vhost_user($vhost)
	{
		return isset($GLOBALS['t117_vhost_user']) ? $GLOBALS['t117_vhost_user'] : array();
	}
}

if (!function_exists('checkDomain')) {
	function checkDomain($domain)
	{
		return true;
	}
}

if (!function_exists('load_conf')) {
	function load_conf($name)
	{
	}
}

if (!function_exists('notice_cdn_changed')) {
	function notice_cdn_changed()
	{
	}
}

if (!function_exists('ep_request_host')) {
	function ep_request_host()
	{
		return '';
	}
}

if (!function_exists('ep_resolve_host_ips')) {
	function ep_resolve_host_ips($host)
	{
		return array();
	}
}

$GLOBALS['t117_api'] = array();
$GLOBALS['t117_api_log'] = array();
$GLOBALS['t117_setting'] = array();
$GLOBALS['t117_dao'] = array();
$GLOBALS['t117_find_map'] = array();
$GLOBALS['t117_lock'] = 0;
$GLOBALS['t117_order'] = array();

/* ── 1. show_msg / showMsg 对数组消息的兜底 ───────────────────────── */
$msg_files = array(
	'anticc' => 'show_msg',
	'antisql' => 'show_msg',
	'antiupload' => 'show_msg',
	'banip' => 'show_msg',
	'cache' => 'show_msg',
	'certledger' => 'show_msg',
	'geoip' => 'show_msg',
	'protection' => 'show_msg',
	'response' => 'show_msg',
	'rewrite' => 'show_msg',
	'whitelist' => 'show_msg',
	'connection' => 'showMsg',
);
$msg_i = 0;

foreach ($msg_files as $file => $method) {
	$src = (string) @file_get_contents($web . '/vhost/control/' . $file . '.ctl.php');
	$body = t117_extract_method($src, 'private function ' . $method . '($msg)');

	if ($body === '') {
		t117_check($file . ' ' . $method . ' 方法提取', false);
		continue;
	}

	$body = str_replace('private function ' . $method . '(', 'public function ' . $method . '(', $body);
	$cls = 'T117MsgProbe' . $msg_i;
	++$msg_i;
	eval('class ' . $cls . ' { public $_tpl; public function __construct() { $this->_tpl = new T117Tpl(); } ' . $body . ' }');
	$probe = new $cls();

	t117_reset_warnings();
	$ret = $probe->$method(array('bad'));

	t117_check($file . ' ' . $method . ' 数组消息回落默认提示且无告警',
		$ret === 'TPL:msg.html' && $probe->_tpl->vars['msg'] === '操作失败，请重试'
		&& t117_no_warnings());

	t117_reset_warnings();
	$ret2 = $probe->$method('真实提示');

	t117_check($file . ' ' . $method . ' 标量消息保持原样',
		$ret2 === 'TPL:msg.html' && $probe->_tpl->vars['msg'] === '真实提示'
		&& t117_no_warnings());
}

/* 源级确认所有 vhost 控制器不再把 checkAccess 原值直接交给模板 msg */
$raw_assign = 0;
foreach (glob($web . '/vhost/control/*.ctl.php') as $f) {
	$s = (string) @file_get_contents($f);

	if (strpos($s, "\$this->_tpl->assign('msg', \$check_result);") !== false) {
		++$raw_assign;
	}
}

t117_check('vhost 控制器已无 checkAccess 数组直传模板 msg', $raw_assign === 0);

/* ── 2. 访问控制拒绝时数组消息在页面分支安全回落 ─────────────────── */
$deny_cases = array(
	array('antisql', 'public function antisqlAdd()'),
	array('capability', 'public function capabilityFrom()'),
	array('http3', 'public function show()'),
	array('webwaf', 'public function webwafFrom()'),
);

foreach ($deny_cases as $idx => $case) {
	$src = (string) @file_get_contents($web . '/vhost/control/' . $case[0] . '.ctl.php');
	$body = t117_extract_method($src, $case[1]);

	if ($body === '') {
		t117_check($case[0] . ' 访问拒绝分支方法提取', false);
		continue;
	}

	$body = str_replace('exit(', 'throw new T117Exit(', $body);
	$cls = 'T117DenyProbe' . $idx;
	eval('class ' . $cls . ' { public $_tpl; public function __construct() { $this->_tpl = new T117Tpl(); } '
		. 'public function require_post() {} ' . $body . ' }');
	$probe = new $cls();
	$GLOBALS['t117_api'] = array('access::checkAccess' => array('bad'));
	$GLOBALS['t117_lock'] = 0;
	$_REQUEST = array();
	t117_reset_warnings();
	$mname = '';
	preg_match('/function\s+([A-Za-z0-9_]+)\s*\(/', $case[1], $mm);
	$mname = isset($mm[1]) ? $mm[1] : '';
	$ret = '';
	$err = null;

	try {
		$ret = $probe->$mname();
	}
	catch (T117Exit $e) {
		$err = $e->getMessage();
	}

	t117_check($case[0] . ' 访问控制数组返回时 msg 回落字符串且无告警',
		$err === null && $ret === 'TPL:msg.html'
		&& isset($probe->_tpl->vars['msg']) && $probe->_tpl->vars['msg'] === '无权限操作'
		&& t117_no_warnings());
}

/* ── 3. antisqlFrom / antiuploadFrom 先释放会话锁再访问 WHM 链 ─────── */
if (!defined('SQL_TABLE_NAME')) {
	define('SQL_TABLE_NAME', '!anti_sql');
}
if (!defined('BEGIN')) {
	define('BEGIN', 'BEGIN');
}
if (!defined('UPLOAD_TABLE_NAME')) {
	define('UPLOAD_TABLE_NAME', '!anti_up_inject');
}

class T117AccessStub
{
	public $calls = array();
	public $list = array();
	public $chain = false;
	public $found = false;

	public function listTable()
	{
		$this->calls[] = 'listTable';
		$GLOBALS['t117_order'][] = 'listTable';
		return $this->list;
	}

	public function addTable($name)
	{
		$this->calls[] = 'addTable';
		$GLOBALS['t117_order'][] = 'addTable';
		return true;
	}

	public function listChain($table)
	{
		$this->calls[] = 'listChain';
		$GLOBALS['t117_order'][] = 'listChain';
		return $this->chain;
	}

	public function findChain($begin, $table)
	{
		$this->calls[] = 'findChain';
		$GLOBALS['t117_order'][] = 'findChain';
		return $this->found;
	}

	public function addChain($table, $arr, $models)
	{
		return true;
	}
}

/* antisqlFrom */
$sql_src = (string) @file_get_contents($web . '/vhost/control/antisql.ctl.php');
$m_from = t117_extract_method($sql_src, 'public function antisqlFrom()');
$m_addtbl = t117_extract_method($sql_src, 'private function antisqlAddTable()');

if ($m_from !== '' && $m_addtbl !== '') {
	$m_from = str_replace('exit(', 'throw new T117Exit(', $m_from);
	eval('class T117AntisqlFromProbe { public $_tpl; public $access; public function __construct() { $this->_tpl = new T117Tpl(); } ' . $m_addtbl . ' ' . $m_from . ' }');
	$probe = new T117AntisqlFromProbe();
	$access = new T117AccessStub();
	$access->list = array(SQL_TABLE_NAME);
	$probe->access = $access;
	$GLOBALS['t117_order'] = array();
	$GLOBALS['t117_lock'] = 0;
	t117_reset_warnings();
	$out = $probe->antisqlFrom();
	t117_check('antisqlFrom 先释放会话锁再读取访问链并正常渲染',
		$out === 'TPL:antisql/antisqlfrom.html'
		&& $GLOBALS['t117_lock'] === 1
		&& isset($GLOBALS['t117_order'][0]) && $GLOBALS['t117_order'][0] === 'lock'
		&& strpos($m_from, 'ep_session_release_lock();') !== false
		&& strpos($m_from, 'ep_session_release_lock();') < strpos($m_from, '$this->access->listChain(')
		&& t117_no_warnings());
}
else {
	t117_check('antisqlFrom 方法提取', false);
}

/* antiuploadFrom */
$up_src = (string) @file_get_contents($web . '/vhost/control/antiupload.ctl.php');
$m_up_from = t117_extract_method($up_src, 'public function antiuploadFrom()');

if ($m_up_from !== '') {
	$m_up_from = str_replace('exit(', 'throw new T117Exit(', $m_up_from);
	eval('class T117UploadFromProbe { public $_tpl; public $access; public function __construct() { $this->_tpl = new T117Tpl(); } ' . $m_up_from . ' }');
	$probe = new T117UploadFromProbe();
	$access = new T117AccessStub();
	$access->list = array(UPLOAD_TABLE_NAME);
	$access->chain = false;
	$access->found = false;
	$probe->access = $access;
	$GLOBALS['t117_api'] = array('access::checkAccess' => true);
	$GLOBALS['t117_order'] = array();
	$GLOBALS['t117_lock'] = 0;
	t117_reset_warnings();
	$out = $probe->antiuploadFrom();
	t117_check('antiuploadFrom 先释放会话锁再读取上传规则链并正常渲染',
		$out === 'TPL:antiupload/antiuploadfrom.html'
		&& $GLOBALS['t117_lock'] === 1
		&& isset($GLOBALS['t117_order'][0]) && $GLOBALS['t117_order'][0] === 'lock'
		&& strpos($m_up_from, 'ep_session_release_lock();') !== false
		&& strpos($m_up_from, 'ep_session_release_lock();') < strpos($m_up_from, "apicall('access', 'checkAccess'")
		&& t117_no_warnings());
}
else {
	t117_check('antiuploadFrom 方法提取', false);
}

/* ── 4. flow viewFlow 释放会话锁并正常汇总 ────────────────────────── */
$flow_src = (string) @file_get_contents($web . '/vhost/control/flow.ctl.php');
$m_flow = t117_extract_method($flow_src, 'public function viewFlow()');

if ($m_flow !== '') {
	eval('class T117FlowProbe { public $_tpl; public function __construct() { $this->_tpl = new T117Tpl(); } ' . $m_flow . ' }');
	$probe = new T117FlowProbe();
	$GLOBALS['t117_api'] = array('flow::getFlow' => array(
		array('flow' => 100, 'flow_cache' => 25, 't' => '2026122010'),
		'bad-row',
	));
	$GLOBALS['t117_lock'] = 0;
	$_REQUEST = array('t' => 'day');
	t117_reset_warnings();
	$out = $probe->viewFlow();
	t117_check('flow viewFlow 先释放会话锁并汇总流量/缓存命中率',
		$out === 'TPL:flow/index.html'
		&& $GLOBALS['t117_lock'] === 1
		&& $probe->_tpl->vars['flow_total'] === 100
		&& $probe->_tpl->vars['flow_cache_total'] === 25
		&& strpos($m_flow, 'ep_session_release_lock();') !== false
		&& strpos($m_flow, 'ep_session_release_lock();') < strpos($m_flow, "apicall('flow', 'getFlow'")
		&& t117_no_warnings());
	$GLOBALS['t117_api']['flow::getFlow'] = false;
	$probe->viewFlow();
	t117_check('流量读取失败不得显示为零', $probe->_tpl->vars['flow_total'] === null && $probe->_tpl->vars['flow_cache_total'] === null && $probe->_tpl->vars['cache_rate'] === null);
	$GLOBALS['t117_api']['flow::getFlow'] = array();
	$probe->viewFlow();
	t117_check('空列表保留零流量', $probe->_tpl->vars['flow_total'] === 0 && $probe->_tpl->vars['cache_rate'] === 0);
	$_REQUEST['t'] = 'year';
	$GLOBALS['t117_api']['flow::getFlow'] = array(array('t' => '202603', 'flow' => 20, 'flow_cache' => 5));
	$probe->viewFlow();
	t117_check('年度流量按月标注', $probe->_tpl->vars['cate'] === "'3月'" && $probe->_tpl->vars['cache_rate'] == 25);
}
else {
	t117_check('flow viewFlow 方法提取', false);
}

/* ── 5. vhost/index top 释放会话锁 ────────────────────────────────── */
$idx_src = (string) @file_get_contents($web . '/vhost/control/index.ctl.php');
$m_top = t117_extract_method($idx_src, 'public function top()');

if ($m_top !== '') {
	eval('class T117TopProbe { public $_tpl; public function __construct() { $this->_tpl = new T117Tpl(); } '
		. 'public function assign($k, $v = null) { $this->_tpl->assign($k, $v); return true; } ' . $m_top . ' }');
	$probe = new T117TopProbe();
	$GLOBALS['t117_vhost_user'] = array(
		'port' => '80s', 'templete' => 'tpl', 'subtemplete' => 'sub', 'node' => 'localhost',
	);
	$GLOBALS['t117_api'] = array('tplenv::hasEnv' => true);
	$GLOBALS['t117_lock'] = 0;
	$_SESSION = array();
	$_REQUEST = array();
	t117_reset_warnings();
	$out = $probe->top();
	t117_check('vhost top 先释放会话锁再读取站点模板环境并渲染',
		$out === 'TPL:top.html'
		&& $GLOBALS['t117_lock'] === 1
		&& $probe->_tpl->vars['hasEnv'] === true
		&& $probe->_tpl->vars['ssl'] === 1
		&& strpos($m_top, 'ep_session_release_lock();') !== false
		&& t117_no_warnings());
}
else {
	t117_check('vhost top 方法提取', false);
}

/* ── 6. vhost/control/domain.ctl.php 脏返回与数组入参 ─────────────── */
$dom_src = (string) @file_get_contents($web . '/vhost/control/domain.ctl.php');

/* 6.1 show()：数组 port/name/subdir 归一不告警并释放锁 */
$m_show = t117_extract_method($dom_src, 'public function show()');

if ($m_show !== '') {
	eval('class T117DomainShowProbe { public $_tpl; public function __construct() { $this->_tpl = new T117Tpl(); } '
		. 'public function fetch($t) { return "TPL:" . $t; } ' . $m_show . ' }');
	$probe = new T117DomainShowProbe();
	$GLOBALS['t117_vhost_user'] = array(
		'cdn' => 0,
		'port' => array('bad'),
		'name' => array('bad'),
		'subdir_flag' => array('bad'),
		'subdir' => array('bad'),
	);
	$GLOBALS['t117_dao'] = array(
		'vhostinfo::getDomainCount' => 2,
		'vhostinfo::getDomainPage' => array(
			array('name' => 'a.example.com', 'value' => '/'),
			'dirty-row',
			array('name' => 'b.example.com'),
		),
	);
	$GLOBALS['t117_lock'] = 0;
	$_REQUEST = array();
	t117_reset_warnings();
	$out = $probe->show();
	$vars = $probe->_tpl->vars;
	t117_check('domain show 先释放锁且数组字段归一不告警',
		$out === 'TPL:domain/show.html'
		&& $GLOBALS['t117_lock'] === 1
		&& $vars['ssl'] === 0
		&& $vars['sum'] === 2
		&& $vars['domain'] === array('domain' => '')
		&& t117_no_warnings());
}
else {
	t117_check('domain show 方法提取', false);
}

/* 6.2 add()：findDomain 缺 vhost 键/数组 vhost 时 fail-closed */
$m_add = t117_extract_method($dom_src, 'public function add()');

if ($m_add !== '') {
	$m_add_x = str_replace('exit(', 'throw new T117Exit(', $m_add);
	eval('class T117DomainAddProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T117Tpl(); }
		public function require_post() {}
		public function releaseForeignDomain($owner, $domain, $current) {
			$GLOBALS[\'t117_release\'][] = array($owner, $domain, $current);
			return false;
		}
		' . $m_add_x . '
	}');

	foreach (array(
		'missing_vhost' => array('other' => 'x'),
		'array_vhost' => array('vhost' => array('bad')),
	) as $label => $row) {
		$probe = new T117DomainAddProbe();
		$GLOBALS['t117_release'] = array();
		$GLOBALS['t117_find_map'] = array('x.example.com' => $row);
		$GLOBALS['t117_setting'] = array();
		$GLOBALS['t117_roles'] = array('vhost' => 'attacker', 'admin' => false);
		$GLOBALS['t117_lock'] = 0;
		$_SESSION = array();
		$_REQUEST = array('domain' => 'x.example.com');
		t117_reset_warnings();
		$msg = null;

		try {
			$probe->add();
		}
		catch (T117Exit $e) {
			$msg = $e->getMessage();
		}

		t117_check('domain add 对 ' . $label . ' 脏归属 fail-closed 且释放锁',
			$msg === '该域名已被他人绑定，请联系管理员'
			&& $GLOBALS['t117_lock'] === 1
			&& count($GLOBALS['t117_release']) === 1
			&& $GLOBALS['t117_release'][0][0] === ''
			&& t117_no_warnings());
	}
}
else {
	t117_check('domain add 方法提取', false);
}

/* 6.3 del()：缺 recordid 不告警不误调远端；标量 recordid 传整数 */
$m_del = t117_extract_method($dom_src, 'public function del()');

if ($m_del !== '') {
	$m_del_x = str_replace('exit(', 'throw new T117Exit(', $m_del);
	eval('class T117DomainDelProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T117Tpl(); }
		public function require_post() {}
		' . $m_del_x . '
	}');

	$GLOBALS['t117_roles'] = array('vhost' => 'vh1', 'admin' => false);
	$GLOBALS['t117_setting'] = array('vhost_domain' => '.test');
	$GLOBALS['t117_vhost_user'] = array('cdn' => 0);
	$_REQUEST = array('domain' => 'x.test');

	/* 缺 recordid 键 */
	$probe = new T117DomainDelProbe();
	$GLOBALS['t117_dao'] = array(
		'vhost::getVhost' => array('status' => 1),
	);
	$GLOBALS['t117_api'] = array(
		'vhost::delInfo' => true,
		'secpreset::refreshHostGuard' => true,
	);
	$GLOBALS['t117_api_log'] = array();
	$GLOBALS['t117_lock'] = 0;
	t117_reset_warnings();
	$msg = null;

	try {
		$probe->del();
	}
	catch (T117Exit $e) {
		$msg = $e->getMessage();
	}

	$called = 0;
	foreach ($GLOBALS['t117_api_log'] as $call) {
		if ($call[0] === 'record' && $call[1] === 'delDnsdunRecord') {
			++$called;
		}
	}

	t117_check('domain del 对缺失 recordid 不告警且不调用远端删除',
		$msg === '成功' && $called === 0 && $GLOBALS['t117_lock'] === 1 && t117_no_warnings());

	/* 标量 recordid 传整数 */
	$probe = new T117DomainDelProbe();
	$GLOBALS['t117_dao'] = array(
		'vhost::getVhost' => array('status' => 1, 'recordid' => '123'),
	);
	$GLOBALS['t117_api'] = array(
		'record::delDnsdunRecord' => true,
		'vhost::delInfo' => true,
		'secpreset::refreshHostGuard' => true,
	);
	$GLOBALS['t117_api_log'] = array();
	$GLOBALS['t117_lock'] = 0;
	t117_reset_warnings();
	$msg2 = null;

	try {
		$probe->del();
	}
	catch (T117Exit $e) {
		$msg2 = $e->getMessage();
	}

	$arg_id = null;
	$called2 = 0;
	foreach ($GLOBALS['t117_api_log'] as $call) {
		if ($call[0] === 'record' && $call[1] === 'delDnsdunRecord') {
			++$called2;
			$arg_id = is_array($call[2]) && isset($call[2][0]) ? $call[2][0] : null;
		}
	}

	t117_check('domain del 标量 recordid 转为整数传给远端删除',
		$msg2 === '成功' && $called2 === 1 && $arg_id === 123 && t117_no_warnings());
}
else {
	t117_check('domain del 方法提取', false);
}

/* 源级接线：泛域与主域归属守卫 */
t117_check('domain add 保留泛域统一授权入口并对脏 owner 标量归一',
	strpos($dom_src, '$owner !== strval($vhost)') !== false
	&& strpos($dom_src, "\$ret['vhost'] = '';") !== false
	&& strpos($dom_src, "releaseForeignDomain(\$ret['vhost'], \$domain2, \$vhost)") !== false
	&& strpos($dom_src, "if (\$ret && (!isset(\$ret['vhost']) || \$ret['vhost'] != \$vhost))") !== false);

t117_check('domain releaseForeignDomain 参数先标量化再比较',
	strpos($dom_src, "\$owner = is_scalar(\$owner) ? strval(\$owner) : '';") !== false
	&& strpos($dom_src, "\$domain = is_scalar(\$domain) ? strval(\$domain) : '';") !== false
	&& strpos($dom_src, "\$current = is_scalar(\$current) ? strval(\$current) : '';") !== false);

/* ── 7. admin/control/domain.ctl.php 写保留域名前释放会话锁 ───────── */
$adm_dom = (string) @file_get_contents($web . '/admin/control/domain.ctl.php');
$m_dadd = t117_extract_method($adm_dom, 'public function domainAdd()');
$m_ddel = t117_extract_method($adm_dom, 'public function domainDel()');

t117_check('admin domainAdd 先 require_post 再释放锁并原子写配置',
	$m_dadd !== ''
	&& strpos($m_dadd, '$this->require_post();') !== false
	&& strpos($m_dadd, 'ep_session_release_lock();') !== false
	&& strpos($m_dadd, '$this->require_post();') < strpos($m_dadd, 'ep_session_release_lock();')
	&& strpos($m_dadd, 'ep_session_release_lock();') < strpos($m_dadd, '$this->persistDomains('));

t117_check('admin domainDel 先 require_post 再释放锁并原子写配置',
	$m_ddel !== ''
	&& strpos($m_ddel, '$this->require_post();') !== false
	&& strpos($m_ddel, 'ep_session_release_lock();') !== false
	&& strpos($m_ddel, '$this->require_post();') < strpos($m_ddel, 'ep_session_release_lock();')
	&& strpos($m_ddel, 'ep_session_release_lock();') < strpos($m_ddel, '$this->persistDomains('));

/* ── 8. UtilsAPI::writeConfig 低负载一次性写入与脏节点守卫 ─────────── */
if (!class_exists('API')) {
	class API
	{
	}
}

require_once $web . '/framework/api/utils.api.php';

$tmp = sys_get_temp_dir() . '/t117_' . getmypid() . '_' . mt_rand(1000, 9999);
@mkdir($tmp, 0700, true);

$utils_src = (string) @file_get_contents($web . '/framework/api/utils.api.php');
t117_check('writeConfig 保留头部短写校验并改为单块写入 body',
	strpos($utils_src, 'while ($h_off < $h_len)') !== false
	&& strpos($utils_src, 'if ($h_off !== $h_len)') !== false
	&& strpos($utils_src, '$body .= $this->formatItemConfig($node, $keyname, $cfg_name);') !== false
	&& strpos($utils_src, 'while ($b_off < $b_len)') !== false
	&& strpos($utils_src, 'while ($t_off < $t_len)') !== false);

$utils = new UtilsAPI();
$nodes = array(
	array('name' => 'alpha', 'v' => '1', 'arr' => array('x')),
	'dirty-node',
	array('v' => 'nokey'),
	array('name' => array('bad'), 'v' => '2'),
);
t117_reset_warnings();
$ok_write = $utils->writeConfig($nodes, 'name', 't117', $tmp . '/');
$file = $tmp . '/t117.cfg.php';
$content = @file_get_contents($file);

t117_check('writeConfig 跳过脏节点/数组键并完整写出配置文件',
	$ok_write === true && is_string($content)
	&& strpos($content, "<?php\r\n") === 0
	&& strpos($content, "\$GLOBALS['t117_cfg']['alpha']=array('name'=>'alpha','v'=>'1','arr'=>'');\r\n") !== false
	&& strpos($content, "\$GLOBALS['t117_cfg']['']=array('v'=>'nokey');\r\n") !== false
	&& strpos($content, "\$GLOBALS['t117_cfg']['']=array('name'=>'','v'=>'2');\r\n") !== false
	&& substr($content, -2) === '?>'
	&& t117_no_warnings());

t117_reset_warnings();
$ok_empty = $utils->writeConfig('not-an-array', 'name', 't117_empty', $tmp . '/');
$empty_content = @file_get_contents($tmp . '/t117_empty.cfg.php');

t117_check('writeConfig 非数组 nodes 归一为空数组且无告警',
	$ok_empty === true && $empty_content === "<?php\r\n?>"
	&& t117_no_warnings());

@unlink($tmp . '/t117.cfg.php');
@unlink($tmp . '/t117_empty.cfg.php');
@rmdir($tmp);

restore_error_handler();
printf("\nPHP vhost_readonly_msg_domain_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
