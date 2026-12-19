<?php
/**
 * 第 114 轮：安全预设错误数组/脏设置、MIME 脏行、DNS 域名分页脏行、Shell 查询与
 * mysqlDefaults safe_dir/uid 守卫回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t114_check($label, $actual, $expected = true)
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

$GLOBALS['t114_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t114_warnings'][] = $errstr;
	return true;
});

function t114_reset_warnings()
{
	$GLOBALS['t114_warnings'] = array();
}

function t114_no_warnings()
{
	return count($GLOBALS['t114_warnings']) === 0;
}

if (!function_exists('needRole')) {
	function needRole($role)
	{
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
	function filterParam($value, $type = '')
	{
		if (!is_scalar($value)) {
			return '';
		}

		$v = trim(strval($value));

		if ($type === 'int') {
			return intval($v);
		}

		return $v;
	}
}

if (!function_exists('getRole')) {
	function getRole($role)
	{
		return $role === 'vhost' ? 'vh1' : 'admin';
	}
}

if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['t114_lock'] = isset($GLOBALS['t114_lock']) ? $GLOBALS['t114_lock'] + 1 : 1;
		return true;
	}
}

if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
		$GLOBALS['t114_audit'][] = array($module, $action, $target, $result, $detail);
		return true;
	}
}

if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$key = $module . '::' . $method;

		if (array_key_exists($key, $GLOBALS['t114_api'])) {
			return $GLOBALS['t114_api'][$key];
		}

		return false;
	}
}

if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$key = $module . '::' . $method;

		if ($key === 'domains::domainPageList') {
			if (is_array($args) && isset($args[2]) && is_int($args[2]) === false) {
				// by-ref 参数在桩内仅在引用可写时生效
			}
			if (is_array($args) && array_key_exists(2, $args)) {
				$args[2] = $GLOBALS['t114_domain_count'];
			}
			return $GLOBALS['t114_domain_list'];
		}

		if (array_key_exists($key, $GLOBALS['t114_dao'])) {
			return $GLOBALS['t114_dao'][$key];
		}

		return true;
	}
}

if (!function_exists('ep_vhost_user')) {
	function ep_vhost_user($vh)
	{
		return $GLOBALS['t114_vhost_user'];
	}
}

if (!function_exists('ep_mysql_write_client_cnf')) {
	function ep_mysql_write_client_cnf($dir, $name, $password, $uid)
	{
		$GLOBALS['t114_cnf_calls'][] = array($dir, $name, $password, $uid);
		return $dir . '/' . $name;
	}
}

if (!class_exists('Control')) {
	class Control
	{
		public $_tpl;

		public function __construct()
		{
		}

		public function require_post()
		{
			$GLOBALS['t114_require_post'] = isset($GLOBALS['t114_require_post']) ? $GLOBALS['t114_require_post'] + 1 : 1;
		}
	}
}

class T114Tpl
{
	public $vars = array();

	public function assign($k, $v = null)
	{
		$this->vars[$k] = $v;
		return true;
	}

	public function fetch($tpl)
	{
		$this->vars['__tpl'] = $tpl;
		return 'TPL:' . $tpl;
	}
}

class T114ShellResult
{
	public $code;
	public $out;

	public function __construct($code, $out)
	{
		$this->code = $code;
		$this->out = $out;
	}

	public function getCode()
	{
		return $this->code;
	}

	public function get($k)
	{
		return $this->out;
	}
}

class T114ExitException extends Exception
{
}

require_once $web . '/admin/control/security.ctl.php';
require_once $web . '/vhost/control/mime.ctl.php';
require_once $web . '/admin/control/dnsdomain.ctl.php';
require_once $web . '/vhost/control/shell.ctl.php';

/* ── 1. SecurityControl ─────────────────────────────────────────── */
$sec = new SecurityControl();
$sec->_tpl = new T114Tpl();

t114_reset_warnings();
$GLOBALS['t114_api'] = array(
	'secpreset::applyAll' => array(
		'success' => false, 'sites_ok' => 1, 'sites_failed' => 1,
		'features_applied' => 2, 'features_skipped' => 0,
		'errors' => array('ok err', array('nested'), new stdClass(), '', 'e5', 'e6', 7),
	),
);
$GLOBALS['t114_dao'] = array(
	'setting::addMany' => true,
	'setting::getAll' => array(
		'security_preset_mode' => array('bad'),
		'security_preset_time' => array('bad'),
		'cdn_preset_mode' => array('bad'),
		'cdn_preset_time' => array('bad'),
		'dns_preset_mode' => array('bad'),
		'dns_preset_time' => array('bad'),
	),
);
$GLOBALS['t114_audit'] = array();
$_REQUEST = array('mode' => 'strict');
$ret = $sec->applyPreset();
$msg = isset($sec->_tpl->vars['msg']) ? $sec->_tpl->vars['msg'] : '';
t114_check('security applyPreset 对数组/对象错误项安全拼接且不回显 Array',
	$ret === 'TPL:security/add.html' && is_string($msg)
	&& strpos($msg, 'ok err') !== false && strpos($msg, 'Array') === false
	&& strpos($msg, 'e5') !== false && t114_no_warnings());

t114_check('security addFrom 对数组设置值与时间安全降级',
	$sec->_tpl->vars['preset_mode'] === '' && $sec->_tpl->vars['preset_time'] === 0
	&& $sec->_tpl->vars['cdn_preset_mode'] === '' && $sec->_tpl->vars['cdn_preset_time'] === 0
	&& $sec->_tpl->vars['dns_preset_mode'] === '' && $sec->_tpl->vars['dns_preset_time'] === 0);

$ref_sec = new ReflectionClass('SecurityControl');
$m_serr = $ref_sec->getMethod('scalarErrors');

if (PHP_VERSION_ID < 80100) {
	$m_serr->setAccessible(true);
}

t114_reset_warnings();
$out = $m_serr->invoke($sec, array('a', array('x'), null, 'b', new stdClass(), 'c', 'd', 'e', 'f'));
t114_check('security scalarErrors 仅取最多 5 条非空标量',
	$out === array('a', 'b', 'c', 'd', 'e') && t114_no_warnings());

t114_reset_warnings();
unset($GLOBALS['safe_dir']);
$sec2 = new SecurityControl();
$sec2->_tpl = new T114Tpl();
$ret2 = $sec2->sslForm();
t114_check('security sslForm 在 safe_dir 缺失时不告警且按未配置展示',
	$ret2 === 'TPL:security/ssl.html' && $sec2->_tpl->vars['ssl'] === 0
	&& $sec2->_tpl->vars['crt'] === '' && $sec2->_tpl->vars['key'] === ''
	&& t114_no_warnings());

/* ── 2. MimeControl::mimeFrom ───────────────────────────────────── */
$mime = new MimeControl();
$mime->_tpl = new T114Tpl();
$GLOBALS['t114_dao'] = array(
	'vhostinfo::getInfo' => array(
		'bad-row',
		array('name' => array('x'), 'value' => array('y')),
		array('name' => 'txt', 'value' => 'text/plain,1,60'),
	),
);
t114_reset_warnings();
$mime_ret = $mime->mimeFrom();
$rows = isset($mime->_tpl->vars['mime']) ? $mime->_tpl->vars['mime'] : null;
t114_check('mimeFrom 跳过非数组脏行并归一数组 name/value',
	$mime_ret === 'TPL:mime/mimefrom.html' && is_array($rows) && count($rows) === 2
	&& $rows[0]['file_ext'] === '' && $rows[0]['mime_type'] === ''
	&& $rows[1]['file_ext'] === 'txt' && $rows[1]['mime_type'] === 'text/plain'
	&& $rows[1]['gzip'] === '1' && $rows[1]['cache_time'] === '60'
	&& t114_no_warnings());

/* ── 3. DnsdomainControl::dnsdomainPageList ─────────────────────── */
$dns = new DnsdomainControl();
$dns->_tpl = new T114Tpl();
$GLOBALS['t114_domain_list'] = array(
	'bad-row',
	array('name' => array('x'), 'max_record' => array('y'), 'server' => array('z'), 'status' => array('s')),
	array('name' => 'example.com', 'max_record' => '100', 'server' => 'ns1', 'status' => '0', 'extra' => 'drop'),
);
$GLOBALS['t114_domain_count'] = 10;
t114_reset_warnings();
$_REQUEST = array('page' => array('x'));
$dns_ret = $dns->dnsdomainPageList();
$dlist = isset($dns->_tpl->vars['list']) ? $dns->_tpl->vars['list'] : null;
t114_check('dnsdomainPageList 跳过脏行并归一 name/max_record/server/status',
	$dns_ret === 'TPL:dnsdomain/pagelist.html' && is_array($dlist) && count($dlist) === 2
	&& $dlist[0]['name'] === '' && $dlist[0]['max_record'] === 0 && $dlist[0]['server'] === '' && $dlist[0]['status'] === 0
	&& $dlist[1]['name'] === 'example.com' && $dlist[1]['max_record'] === 100
	&& $dlist[1]['server'] === 'ns1' && $dlist[1]['status'] === 0
	&& !isset($dlist[1]['extra']) && t114_no_warnings());

$GLOBALS['t114_domain_list'] = false;
t114_reset_warnings();
$dns_ret = $dns->dnsdomainPageList();
t114_check('dnsdomainPageList 对 DAO 返回 false 归一为空列表',
	$dns_ret === 'TPL:dnsdomain/pagelist.html' && $dns->_tpl->vars['list'] === array()
	&& t114_no_warnings());

/* ── 4. ShellControl::mysqlDefaults / query ─────────────────────── */
$shell = new ShellControl();
$ref_shell = new ReflectionClass('ShellControl');
$m_mydef = $ref_shell->getMethod('mysqlDefaults');

if (PHP_VERSION_ID < 80100) {
	$m_mydef->setAccessible(true);
}

$GLOBALS['t114_vhost_user'] = array('uid' => array('bad'));
$GLOBALS['safe_dir'] = array('bad');
$GLOBALS['t114_cnf_calls'] = array();
t114_reset_warnings();
$out = $m_mydef->invoke($shell, 'bad', 'local');
t114_check('shell mysqlDefaults 对数组 uid/safe_dir 安全返回空串',
	$out === '' && count($GLOBALS['t114_cnf_calls']) === 0 && t114_no_warnings());

$GLOBALS['t114_vhost_user'] = array('uid' => 1000);
$GLOBALS['safe_dir'] = '/tmp/safe/';
t114_reset_warnings();
$out = $m_mydef->invoke($shell, 'vh1', 'local');
t114_check('shell mysqlDefaults 正常路径仍写入专用目录',
	$out === '/tmp/safe/dbcnf/' . hash('sha256', 'vh1') . '-local.cnf'
	&& count($GLOBALS['t114_cnf_calls']) === 1 && t114_no_warnings());

$src = (string) @file_get_contents($web . '/vhost/control/shell.ctl.php');
$start = strpos($src, 'public function query()');
$probe_src = '';

if ($start !== false) {
	$depth = 0;
	$begin = strpos($src, '{', $start);
	$i = $begin;
	$len = strlen($src);

	for (; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		else if ($src[$i] === '}') {
			--$depth;

			if ($depth === 0) {
				$probe_src = substr($src, $start, $i - $start + 1);
				break;
			}
		}
	}
}

if ($probe_src !== '') {
	$probe_src = str_replace('exit(', 'throw new T114ExitException(', $probe_src);
	eval('class T114ShellQueryProbe extends Control { ' . $probe_src . ' }');

	$GLOBALS['t114_api'] = array(
		'shell::query' => new T114ShellResult(array('bad-code'), array('bad-out')),
	);
	$_REQUEST = array('session' => 'sess1');
	t114_reset_warnings();
	$probe = new T114ShellQueryProbe();
	ob_start();

	try {
		$probe->query();
		$json_out = ob_get_clean();
	}
	catch (T114ExitException $e) {
		$json_out = ob_get_clean();
	}

	$decoded = json_decode($json_out, true);
	t114_check('shell query 对数组 code/out 标量归一且输出合法 JSON',
		is_array($decoded) && $decoded['code'] === '500' && $decoded['out'] === ''
		&& t114_no_warnings());
}
else {
	t114_check('shell query 方法提取失败', false, true);
}

/* ── 5. 源级接线 ───────────────────────────────────────────────── */
$sec_src = (string) @file_get_contents($web . '/admin/control/security.ctl.php');
$mime_src = (string) @file_get_contents($web . '/vhost/control/mime.ctl.php');
$dns_src = (string) @file_get_contents($web . '/admin/control/dnsdomain.ctl.php');

t114_check('源级接线：四处守卫与既有契约保持',
	strpos($sec_src, 'private function scalarErrors($errors)') !== false
	&& strpos($sec_src, "implode('；', \$this->scalarErrors(\$errors))") !== false
	&& strpos($sec_src, 'if (count($out) >= 5) {') !== false
	&& strpos($sec_src, '安全目录未初始化，无法保存证书') !== false
	&& strpos($mime_src, "if (!is_array(\$m)) {") !== false
	&& strpos($mime_src, "\$mime_value = (isset(\$m['value']) && is_scalar(\$m['value'])) ? strval(\$m['value']) : '';") !== false
	&& strpos($dns_src, "\$raw_list = daocall('domains', 'domainPageList'") !== false
	&& strpos($dns_src, "is_scalar(\$count) ? intval(\$count) : 0") !== false
	&& strpos($src, "is_scalar(\$out) ? strval(\$out) : ''") !== false);

restore_error_handler();
printf("\nPHP admin_security_mime_dnsdomain_shell_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
