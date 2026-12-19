<?php
/**
 * 第 111 轮：伪静态目录 id 数组入参、文件管理分片数组入参与 ACME DNS 接口异常返回值回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t111_check($label, $actual, $expected = true)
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

$GLOBALS['t111_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t111_warnings'][] = $errstr;
	return true;
});

function t111_reset_warnings()
{
	$GLOBALS['t111_warnings'] = array();
}

function t111_no_warnings()
{
	return count($GLOBALS['t111_warnings']) === 0;
}

function t111_extract_block($src, $needle)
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

class T111ExitException extends Exception
{
}

class T111JsonException extends Exception
{
	public $data;

	public function __construct($data)
	{
		parent::__construct('');
		$this->data = $data;
	}
}

function t111_exit($msg = '')
{
	throw new T111ExitException(is_string($msg) ? $msg : strval($msg));
}

function t111_run($fn)
{
	try {
		$ret = $fn();
		return array('ret' => $ret, 'exit' => null, 'error' => null, 'json' => null);
	}
	catch (T111JsonException $e) {
		return array('ret' => null, 'exit' => null, 'error' => null, 'json' => $e->data);
	}
	catch (T111ExitException $e) {
		return array('ret' => null, 'exit' => $e->getMessage(), 'error' => null, 'json' => null);
	}
	catch (Throwable $e) {
		return array('ret' => null, 'exit' => null, 'error' => get_class($e) . ':' . $e->getMessage(), 'json' => null);
	}
}

class T111Tpl
{
	public $vars = array();
	public $fetched = array();

	public function assign($k, $v)
	{
		$this->vars[$k] = $v;
	}

	public function fetch($tpl)
	{
		$this->fetched[] = $tpl;
		return 'TPL:' . $tpl;
	}
}

function ep_request_str($key, $default = '', $src = null, $trim = true)
{
	$arr = is_array($src) ? $src : $_REQUEST;
	$val = isset($arr[$key]) ? $arr[$key] : $default;

	if (!is_scalar($val)) {
		return $default;
	}

	return $trim ? trim(strval($val)) : strval($val);
}

function ep_session_release_lock()
{
	$GLOBALS['t111_lock_count'] = isset($GLOBALS['t111_lock_count']) ? $GLOBALS['t111_lock_count'] + 1 : 1;
	return true;
}

function getRole($role = '')
{
	return $role === 'vhost' ? 'tenant1' : '';
}

function ep_vhost_user($vhost)
{
	return $GLOBALS['t111_vhost_user'];
}

function change_to_user($uid, $gid)
{
	$GLOBALS['t111_change_user'][] = array($uid, $gid);
}

function change_to_super()
{
	$GLOBALS['t111_super'] = true;
}

$GLOBALS['t111_audit'] = array();

function audit($mod, $action, $target, $result, $extra = array())
{
	$GLOBALS['t111_audit'][] = array($mod, $action, $target, $result, $extra);
}

$GLOBALS['t111_apicall'] = null;

function apicall($mod, $func, $args = array())
{
	if (is_callable($GLOBALS['t111_apicall'])) {
		return call_user_func($GLOBALS['t111_apicall'], $mod, $func, $args);
	}

	return false;
}

/* ── 1. vhost/control/rewrites.ctl.php edit/del ─────────────────── */
$rew_src = (string) @file_get_contents($web . '/vhost/control/rewrites.ctl.php');
$m_edit = t111_extract_block($rew_src, 'public function edit()');
$m_del = t111_extract_block($rew_src, 'public function del()');

if ($m_edit !== '' && $m_del !== '') {
	foreach (array('m_edit', 'm_del') as $v) {
		$$v = str_replace('exit(', 't111_exit(', $$v);
	}

	eval('class T111RewriteProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T111Tpl(); }
		public function require_post() {}
		' . $m_edit . '
		' . $m_del . '
	}');
}

$GLOBALS['t111_vhost_user'] = array('cdn' => 0, 'doc_root' => '/tmp', 'uid' => 1, 'gid' => 1);

t111_reset_warnings();
$_POST = array('id' => array('1'), 'content' => 'rules');
$_REQUEST = $_POST;
$rw = new T111RewriteProbe();
$r = t111_run(function () use ($rw) { return $rw->edit(); });
t111_check('伪静态编辑对数组 id 拒绝并提示选择目录（不再 intval 成 1）',
	$r['error'] === null && $r['exit'] === '请选择目录' && t111_no_warnings());

t111_reset_warnings();
$_POST = array('id' => array('1'));
$_REQUEST = $_POST;
$r = t111_run(function () use ($rw) { return $rw->del(); });
t111_check('伪静态删除对数组 id 拒绝并提示选择目录（不再 intval 成 1）',
	$r['error'] === null && $r['exit'] === '请选择目录' && t111_no_warnings());

t111_check('伪静态 show/edit/del id 源级收敛为 ep_request_str 标量读取',
	strpos($rew_src, "intval(ep_request_str('id', '0', \$_GET))") !== false
	&& substr_count($rew_src, "\$raw_id = ep_request_str('id', '', \$_POST);") === 2);

/* ── 2. admin/control/filemanager.ctl.php::upload ───────────────── */
$fm_src = (string) @file_get_contents($web . '/admin/control/filemanager.ctl.php');
$m_upload = t111_extract_block($fm_src, 'public function upload()');

if ($m_upload !== '') {
	eval('class T111FmUploadProbe {
		public function require_post() {}
		public function jsonOut($r) { throw new T111JsonException($r); }
		' . $m_upload . '
	}');
}

$GLOBALS['t111_fm_calls'] = array();
$GLOBALS['t111_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'filemanager' && $func === 'upload') {
		$GLOBALS['t111_fm_calls'][] = $args;
		return array('success' => true);
	}
	return false;
};

t111_reset_warnings();
$_REQUEST = array('dir' => '/', 'name' => 'a.bin', 'chunk' => array('x'), 'chunks' => array('y'));
$fu = new T111FmUploadProbe();
$r = t111_run(function () use ($fu) { return $fu->upload(); });
t111_check('文件上传对数组 chunk/chunks 回落为 0/1 分片并正常调用 API',
	$r['error'] === null && is_array($r['json']) && !empty($r['json']['success'])
	&& count($GLOBALS['t111_fm_calls']) === 1
	&& $GLOBALS['t111_fm_calls'][0] === array('/', 'a.bin', 0, 1) && t111_no_warnings());

t111_reset_warnings();
$_REQUEST = array('dir' => '/', 'name' => 'a.bin', 'chunk' => '2', 'chunks' => '5');
$r = t111_run(function () use ($fu) { return $fu->upload(); });
t111_check('文件上传标量 chunk/chunks 保持原分片序号',
	$r['error'] === null && count($GLOBALS['t111_fm_calls']) === 2
	&& $GLOBALS['t111_fm_calls'][1] === array('/', 'a.bin', 2, 5) && t111_no_warnings());

/* ── 3. admin/control/acmessl.ctl.php ───────────────────────────── */
$acme_src = (string) @file_get_contents($web . '/admin/control/acmessl.ctl.php');
$m_rdel = t111_extract_block($acme_src, 'public function dnsRecordDel()');
$m_tstat = t111_extract_block($acme_src, 'public function throttleStatus()');
$m_dcfg = t111_extract_block($acme_src, 'public function dnsconfig()');
$m_dns = t111_extract_block($acme_src, 'public function dns()');

if ($m_rdel !== '' && $m_tstat !== '' && $m_dcfg !== '' && $m_dns !== '') {
	eval('class T111AcmeProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T111Tpl(); }
		public function require_post() {}
		public function outJson($arr) { throw new T111JsonException($arr); }
		public function getVhostList() { return array(); }
		' . $m_rdel . '
		' . $m_tstat . '
		' . $m_dcfg . '
		' . $m_dns . '
	}');
}

$GLOBALS['t111_apicall'] = function ($mod, $func, $args) {
	if ($mod === 'dnsapi' && $func === 'deleteRecord') {
		return $GLOBALS['t111_del_ret'];
	}
	if ($mod === 'acmethrottle' && $func === 'status') {
		return $GLOBALS['t111_throttle_ret'];
	}
	if ($mod === 'dnsapi' && ($func === 'providers' || $func === 'listCredentials')) {
		return false;
	}
	if ($mod === 'acmethrottle' && ($func === 'listBlocked' || $func === 'failLimit')) {
		return false;
	}
	return false;
};

$GLOBALS['t111_audit'] = array();
t111_reset_warnings();
$ac = new T111AcmeProbe();
$GLOBALS['t111_del_ret'] = false;
$_REQUEST = array('cred' => '1', 'zone' => 'example.com', 'record_id' => '99');
$r = t111_run(function () use ($ac) { return $ac->dnsRecordDel(); });
t111_check('ACME 删除记录对 false 返回值补齐失败结构且不审计成功',
	$r['error'] === null && is_array($r['json']) && $r['json']['code'] === 1
	&& count($GLOBALS['t111_audit']) === 0 && t111_no_warnings());

$GLOBALS['t111_del_ret'] = array('code' => array('bad'));
$r = t111_run(function () use ($ac) { return $ac->dnsRecordDel(); });
t111_check('ACME 删除记录对非标量 code 安全归一不触发 strval 告警',
	$r['error'] === null && is_array($r['json']) && count($GLOBALS['t111_audit']) === 0
	&& t111_no_warnings());

$GLOBALS['t111_del_ret'] = array('code' => 0, 'msg' => 'ok');
$r = t111_run(function () use ($ac) { return $ac->dnsRecordDel(); });
t111_check('ACME 删除记录成功路径保留审计',
	$r['error'] === null && is_array($r['json']) && count($GLOBALS['t111_audit']) === 1
	&& $GLOBALS['t111_audit'][0][2] === 'example.com#99' && t111_no_warnings());

$GLOBALS['t111_throttle_ret'] = false;
$_REQUEST = array('domain' => 'example.com');
$r = t111_run(function () use ($ac) { return $ac->throttleStatus(); });
t111_check('ACME 节流状态对 false 返回值安全补齐 code=0',
	$r['error'] === null && is_array($r['json']) && $r['json']['code'] === 0 && t111_no_warnings());

$GLOBALS['t111_throttle_ret'] = array('blocked' => 1);
$r = t111_run(function () use ($ac) { return $ac->throttleStatus(); });
t111_check('ACME 节流状态正常返回值保留 blocked 并附加 code=0',
	$r['error'] === null && is_array($r['json']) && $r['json']['code'] === 0
	&& $r['json']['blocked'] === 1 && t111_no_warnings());

t111_reset_warnings();
$r = t111_run(function () use ($ac) { return $ac->dnsconfig(); });
t111_check('ACME DNS 凭据页对 API false 返回值归一为空数组/fail_limit=0',
	$r['error'] === null && $r['ret'] === 'TPL:acmessl/dnsconfig.html'
	&& $ac->_tpl->vars['providers'] === array() && $ac->_tpl->vars['creds'] === array()
	&& $ac->_tpl->vars['blocked'] === array() && $ac->_tpl->vars['fail_limit'] === 0
	&& t111_no_warnings());

$r = t111_run(function () use ($ac) { return $ac->dns(); });
t111_check('ACME DNS 记录页对 API false 返回值归一为空数组',
	$r['error'] === null && $r['ret'] === 'TPL:acmessl/dns.html'
	&& $ac->_tpl->vars['creds'] === array() && t111_no_warnings());

t111_check('源级接线：分片参数与 ACME 返回值守卫已落地',
	strpos($fm_src, "\$chunkIndex = intval(ep_request_str('chunk'));") !== false
	&& strpos($fm_src, "\$totalChunks = intval(ep_request_str('chunks', '1'));") !== false
	&& strpos($acme_src, "if (!is_array(\$ret)) {") !== false
	&& strpos($acme_src, "删除 DNS 记录失败") !== false
	&& strpos($acme_src, "is_scalar(\$fail_limit) ? \$fail_limit : 0") !== false);

restore_error_handler();
printf("\nPHP vhost_rewrites_filemanager_acme_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
