<?php
/**
 * 第 115 轮：HttpauthAPI sync/getFileName 脏行与 safe_dir、HttpauthControl 脏列表/错误文本、
 * RestoreControl 远程目录标量过滤回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t115_check($label, $actual, $expected = true)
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

$GLOBALS['t115_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t115_warnings'][] = $errstr;
	return true;
});

function t115_reset_warnings()
{
	$GLOBALS['t115_warnings'] = array();
}

function t115_no_warnings()
{
	return count($GLOBALS['t115_warnings']) === 0;
}

function t115_rmdir($dir)
{
	if (!is_dir($dir)) {
		return;
	}

	foreach (scandir($dir) as $f) {
		if ($f === '.' || $f === '..') {
			continue;
		}

		$p = $dir . '/' . $f;

		if (is_dir($p)) {
			t115_rmdir($p);
		}
		else {
			@unlink($p);
		}
	}

	@rmdir($dir);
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

if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['t115_lock'] = isset($GLOBALS['t115_lock']) ? $GLOBALS['t115_lock'] + 1 : 1;
		return true;
	}
}

if (!function_exists('ep_strip_html_chars')) {
	function ep_strip_html_chars($v)
	{
		return is_scalar($v) ? strval($v) : '';
	}
}

if (!function_exists('filterParam')) {
	function filterParam($v, $type = '')
	{
		if (!is_scalar($v)) {
			return '';
		}

		$s = trim(strval($v));

		if ($type === 'path') {
			$s = str_replace(array('..', "\0"), '', $s);
		}

		return $s;
	}
}

if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$key = $module . '::' . $method;

		if (array_key_exists($key, $GLOBALS['t115_api'])) {
			return $GLOBALS['t115_api'][$key];
		}

		return false;
	}
}

if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$key = $module . '::' . $method;

		if ($key === 'httpauth::getAll') {
			return $GLOBALS['t115_httpusers'];
		}

		if ($key === 'setting::get') {
			return $GLOBALS['t115_setting_get'];
		}

		if ($key === 'setting::add') {
			$GLOBALS['t115_set_add'][] = $args;
			return true;
		}

		return false;
	}
}

if (!class_exists('API')) {
	class API
	{
		public function __construct()
		{
		}
	}
}

class T115Tpl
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

if (!class_exists('Control')) {
	class Control
	{
		public $_tpl;

		public function __construct()
		{
		}

		public function assign($k, $v = null)
		{
			if (is_object($this->_tpl)) {
				$this->_tpl->assign($k, $v);
			}
			return true;
		}
	}
}

require_once $web . '/framework/api/httpauth.api.php';
require_once $web . '/vhost/control/httpauth.ctl.php';
require_once $web . '/admin/control/restore.ctl.php';

/* ── 1. HttpauthAPI::getFileName / sync ─────────────────────────── */
$api = new HttpauthAPI();

t115_reset_warnings();
unset($GLOBALS['safe_dir']);
$fn1 = $api->getFileName('vh1');
$GLOBALS['safe_dir'] = array('bad');
$fn2 = $api->getFileName('vh1');
$GLOBALS['safe_dir'] = '/tmp/safe';
$fn3 = $api->getFileName('vh1');
$GLOBALS['safe_dir'] = '/tmp/safe/';
$fn4 = $api->getFileName('vh1');
t115_check('httpauth getFileName 对 safe_dir 缺失/数组返回 false，正常路径归一',
	$fn1 === false && $fn2 === false
	&& $fn3 === '/tmp/safe/httpauth/vh1.txt'
	&& $fn4 === '/tmp/safe/httpauth/vh1.txt'
	&& t115_no_warnings());

$tmp = sys_get_temp_dir() . '/np_t115_' . getmypid() . '_' . mt_rand(1000, 9999);
mkdir($tmp, 0700, true);
$GLOBALS['safe_dir'] = $tmp . '/';
$GLOBALS['t115_httpusers'] = array(
	'bad-row',
	array('user' => array('x'), 'passwd' => 'hash-x'),
	array('user' => 'nokey'),
	array('user' => 'arrpw', 'passwd' => array('hash')),
	array('user' => "evil\nadmin", 'passwd' => 'hash-evil'),
	array('user' => 'evilpw', 'passwd' => "hash\nadmin:hash"),
	array('user' => 'alice', 'passwd' => 'hash1'),
	array('user' => 'bob', 'passwd' => 'hash2'),
);
t115_reset_warnings();
$ok = $api->sync('vh1');
$file = $tmp . '/httpauth/vh1.txt';
$content = is_file($file) ? file_get_contents($file) : null;
t115_check('httpauth sync 跳过脏行与换行注入，只写合法用户',
	$ok === true && $content === "alice:hash1\r\nbob:hash2\r\n" && t115_no_warnings());

$GLOBALS['t115_httpusers'] = false;
t115_reset_warnings();
$ok2 = $api->sync('vh1');
$content2 = is_file($file) ? file_get_contents($file) : null;
t115_check('httpauth sync 对 DAO false 失败且不清空既有认证文件',
	$ok2 === false && $content2 === "alice:hash1\r\nbob:hash2\r\n"
	&& !empty($GLOBALS['last_error']) && t115_no_warnings());

t115_rmdir($tmp);

/* ── 2. HttpauthControl ─────────────────────────────────────────── */
$ctl = new HttpauthControl();
$ctl->_tpl = new T115Tpl();
$GLOBALS['t115_httpusers'] = array(
	'bad-row',
	array('user' => array('x')),
	array('user' => 'alice'),
	array('user' => 'bob', 'extra' => array('x')),
);
t115_reset_warnings();
$ret = $ctl->index();
$users = isset($ctl->_tpl->vars['httpusers']) ? $ctl->_tpl->vars['httpusers'] : null;
t115_check('httpauth 列表跳过脏行并仅保留标量 user',
	$ret === 'TPL:httpauth/index.html'
	&& $users === array(array('user' => 'alice'), array('user' => 'bob'))
	&& t115_no_warnings());

$ref_hc = new ReflectionClass('HttpauthControl');
$m_le = $ref_hc->getMethod('lastError');

if (PHP_VERSION_ID < 80100) {
	$m_le->setAccessible(true);
}

$GLOBALS['last_error'] = array('bad');
$GLOBALS['t115_warnings'] = array();
$le1 = $m_le->invoke($ctl);
$GLOBALS['last_error'] = '写入失败';
$le2 = $m_le->invoke($ctl);
t115_check('httpauth lastError 对数组错误回落空串、正常字符串保留',
	$le1 === '' && $le2 === '写入失败' && t115_no_warnings());

/* ── 3. RestoreControl::restoreForm ─────────────────────────────── */
$rc = new RestoreControl();
$rc->_tpl = new T115Tpl();
$GLOBALS['t115_setting_get'] = array('bad-ftp-dir');
$GLOBALS['t115_api'] = array('restore::listFtpDirFile' => array('a.zip', array('bad'), 42, null, 'b.zip'));
$GLOBALS['t115_set_add'] = array();
$_POST = array('dir' => array('bad'));
$_REQUEST = array();
t115_reset_warnings();
$ret = $rc->restoreForm();
$list = isset($rc->_tpl->vars['listdir']) ? $rc->_tpl->vars['listdir'] : null;
t115_check('restoreForm 对数组 ftp_dir/listdir 条目安全归一，数组 dir 不写设置',
	$ret === 'TPL:restore/index.html' && $list === array('a.zip', '42', 'b.zip')
	&& count($GLOBALS['t115_set_add']) === 0
	&& t115_no_warnings());

$GLOBALS['t115_setting_get'] = '/backup';
$GLOBALS['t115_api'] = array('restore::listFtpDirFile' => false);
$_POST = array('dir' => '/backup/now');
t115_reset_warnings();
$ret = $rc->restoreForm();
t115_check('restoreForm 正常 POST dir 仍写入设置且非数组 listdir 原样保留',
	$ret === 'TPL:restore/index.html' && count($GLOBALS['t115_set_add']) === 1
	&& $GLOBALS['t115_set_add'][0] === array('backup_now_dir', '/backup/now')
	&& $rc->_tpl->vars['listdir'] === false && t115_no_warnings());

/* ── 4. 源级接线 ───────────────────────────────────────────────── */
$api_src = (string) @file_get_contents($web . '/framework/api/httpauth.api.php');
$ctl_src = (string) @file_get_contents($web . '/vhost/control/httpauth.ctl.php');
$res_src = (string) @file_get_contents($web . '/admin/control/restore.ctl.php');

t115_check('源级接线：HTTP 认证与恢复页守卫保持',
	strpos($api_src, "if (!is_array(\$user) || !isset(\$user['user'], \$user['passwd'])") !== false
	&& strpos($api_src, "strpos(\$pw, \"\\n\") !== false") !== false
	&& strpos($api_src, "!isset(\$GLOBALS['safe_dir']) || !is_scalar(\$GLOBALS['safe_dir'])") !== false
	&& strpos($ctl_src, "if (!isset(\$GLOBALS['last_error']) || !is_scalar(\$GLOBALS['last_error'])) {") !== false
	&& strpos($ctl_src, "if (!is_array(\$row) || !isset(\$row['user']) || !is_scalar(\$row['user'])) {") !== false
	&& strpos($res_src, "\$ftp_dir = is_scalar(\$ftp_dir) ? strval(\$ftp_dir) : '';") !== false
	&& strpos($res_src, "if (is_scalar(\$row)) {") !== false);

restore_error_handler();
printf("\nPHP httpauth_restore_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
