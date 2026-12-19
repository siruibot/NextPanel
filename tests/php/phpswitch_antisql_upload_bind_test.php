<?php
/**
 * 第 96 轮：PHP 版本切换 handler 前缀 / 防注入规则开关幂等 /
 * 防上传规则限额与开关 / BIND 安装检测与非法步骤回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t96_check($label, $actual, $expected = true)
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

$GLOBALS['t96_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t96_warnings'][] = $errstr;
	return true;
});

function t96_reset_warnings()
{
	$GLOBALS['t96_warnings'] = array();
}

function t96_no_warnings()
{
	return count($GLOBALS['t96_warnings']) === 0;
}

function t96_extract_block($src, $needle)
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

class T96Exit extends Exception
{
}

function t96_exit($msg = '')
{
	throw new T96Exit(strval($msg));
}

function ep_session_release_lock()
{
	return true;
}

function ep_request_str($key, $default = '', $src = null, $trim = true)
{
	$val = isset($_REQUEST[$key]) ? $_REQUEST[$key] : $default;

	if (!is_scalar($val)) {
		return $default;
	}

	return $trim ? trim(strval($val)) : strval($val);
}

function getRole($role)
{
	return $role === 'vhost' ? 'tenant-a' : '';
}

function is_win()
{
	return false;
}

$GLOBALS['t96_calls'] = array();
$GLOBALS['t96_args'] = array();
$GLOBALS['t96_prefix'] = 'cmd:';

function t96_reset_calls()
{
	$GLOBALS['t96_calls'] = array();
	$GLOBALS['t96_args'] = array();
}

function t96_last_args($needle)
{
	if (empty($GLOBALS['t96_args'][$needle])) {
		return null;
	}

	$list = $GLOBALS['t96_args'][$needle];
	return end($list);
}

function apicall($mod, $func, $args = array())
{
	$key = $mod . ':' . $func;
	$GLOBALS['t96_calls'][] = 'api:' . $key;
	$GLOBALS['t96_args'][$key][] = $args;

	if ($mod === 'access' && $func === 'checkAccess') {
		return true;
	}

	if ($mod === 'vhost' && $func === 'updateVhostSyncseq') {
		return true;
	}

	if ($mod === 'vhost' && $func === 'updateInfo') {
		return true;
	}

	if ($mod === 'vhost' && $func === 'addInfo') {
		return true;
	}

	if ($mod === 'vhostinfo' && $func === 'set2') {
		return true;
	}

	if ($mod === 'bind' && $func === 'rundViewKey') {
		return true;
	}

	return true;
}

function daocall($mod, $func, $args = array())
{
	$GLOBALS['t96_calls'][] = 'dao:' . $mod . ':' . $func;

	if ($mod === 'servers' && $func === 'serverGet') {
		return array(array('server' => 'ns1.example.com'));
	}

	return true;
}

function modcall($mod, $func, $args = array())
{
	$GLOBALS['t96_calls'][] = 'mod:' . $mod . ':' . $func;

	if ($mod === 'php' && $func === 'php_get_version') {
		return array('php74' => 'PHP-7.4', 'php82' => 'PHP-8.2');
	}

	if ($mod === 'php' && $func === 'php_get_handler_prefix') {
		return $GLOBALS['t96_prefix'];
	}

	return true;
}

class T96Access
{
	public $found = false;
	public $add_ok = true;
	public $del_ok = true;
	public $calls = array();
	public $models = null;

	public function findChain($table, $name)
	{
		$this->calls[] = 'find';
		return $this->found;
	}

	public function addChain($table, $arr, $models = null)
	{
		$this->calls[] = 'add';
		$this->models = $models;
		return $this->add_ok;
	}

	public function delChainByName($table, $name)
	{
		$this->calls[] = 'del';
		return $this->del_ok;
	}
}

/* ── 1. index.ctl.php 旧版 PHP 切换入口 ─────────────────────────── */
$idx_src = (string) @file_get_contents($web . '/vhost/control/index.ctl.php');
$m_phpset = t96_extract_block($idx_src, 'public function phpset()');
$m_phpset = str_replace('exit(', 't96_exit(', $m_phpset);

if ($m_phpset !== '') {
	eval('class T96IndexPhpsetProbe { public function require_post() {} ' . $m_phpset . ' }');
}

t96_reset_calls();
t96_reset_warnings();
$GLOBALS['t96_prefix'] = 'server:';
$_REQUEST = array('op' => 'change', 'v' => 'php82');
$msg_server = '';

try {
	if (class_exists('T96IndexPhpsetProbe')) {
		(new T96IndexPhpsetProbe())->phpset();
	}
}
catch (T96Exit $e) {
	$msg_server = $e->getMessage();
}

$args_server = t96_last_args('vhost:updateInfo');
t96_check('旧版 PHP 切换按扩展配置写入 server: handler 前缀',
	$msg_server === '修改成功' && is_array($args_server)
	&& isset($args_server[2]['value']) && $args_server[2]['value'] === '1,server:php82,*'
	&& t96_no_warnings());

t96_reset_calls();
$GLOBALS['t96_prefix'] = 'weird:';
$_REQUEST = array('op' => 'change', 'v' => 'php82');
$msg_fallback = '';

try {
	if (class_exists('T96IndexPhpsetProbe')) {
		(new T96IndexPhpsetProbe())->phpset();
	}
}
catch (T96Exit $e) {
	$msg_fallback = $e->getMessage();
}

$args_fallback = t96_last_args('vhost:updateInfo');
t96_check('旧版 PHP 切换非法前缀回落 cmd:',
	$msg_fallback === '修改成功' && is_array($args_fallback)
	&& isset($args_fallback[2]['value']) && $args_fallback[2]['value'] === '1,cmd:php82,*');

/* ── 2. antisql.ctl.php ─────────────────────────────────────────── */
if (!defined('SQL_TABLE_NAME')) {
	define('SQL_TABLE_NAME', '!anti_sql');
}
if (!defined('BEGIN')) {
	define('BEGIN', 'BEGIN');
}
if (!defined('ACTION')) {
	define('ACTION', 'table:!anti_sql');
}
$sql_src = (string) @file_get_contents($web . '/vhost/control/antisql.ctl.php');
$m_sql_add = str_replace('exit(', 't96_exit(', t96_extract_block($sql_src, 'public function antisqlAdd('));
$m_sql_on = str_replace('exit(', 't96_exit(', t96_extract_block($sql_src, 'public function antisqlCheckOn('));

if ($m_sql_add !== '' && $m_sql_on !== '') {
	eval('class T96AntisqlProbe { private $access; public function __construct($a) { $this->access = $a; } public function require_post() {} ' . $m_sql_add . ' ' . $m_sql_on . ' }');
}

$sql_access = new T96Access();

function t96_run_sql_add($access, $value, $charset = 'utf-8')
{
	$_REQUEST = array('param_value' => $value, 'charset' => $charset);

	try {
		if (class_exists('T96AntisqlProbe')) {
			(new T96AntisqlProbe($access))->antisqlAdd();
		}
	}
	catch (T96Exit $e) {
		return $e->getMessage();
	}

	return '';
}

t96_reset_warnings();
$sql_access->calls = array();
$m_empty = t96_run_sql_add($sql_access, '');
$m_nl = t96_run_sql_add($sql_access, "union\nselect");
$m_long = t96_run_sql_add($sql_access, str_repeat('a', 4097));
t96_check('防注入规则拒绝空值/换行控制字符/超长正则',
	$m_empty === '参数值正则不合法' && $m_nl === '参数值正则不合法'
	&& $m_long === '参数值正则不合法' && count($sql_access->calls) === 0
	&& t96_no_warnings());

$sql_access->calls = array();
$regex = "(select|union)[\\s(]+'[a-z]+";
$m_ok = t96_run_sql_add($sql_access, $regex, 'utf-8');
t96_check('防注入规则保留含引号/反斜杠的合法正则',
	$m_ok === '成功' && in_array('add', $sql_access->calls, true)
	&& is_array($sql_access->models)
	&& $sql_access->models['mark_param']['value'] === $regex
	&& $sql_access->models['mark_param']['charset'] === 'utf-8');

$sql_access->calls = array();
$m_badcs = t96_run_sql_add($sql_access, 'safe', "utf-8' bad");
t96_check('防注入规则仍拒绝非法编码且不写链',
	$m_badcs === '编码不合法' && count($sql_access->calls) === 0);

function t96_run_sql_on($access, $status)
{
	$_REQUEST = array('status' => strval($status));

	try {
		if (class_exists('T96AntisqlProbe')) {
			(new T96AntisqlProbe($access))->antisqlCheckOn();
		}
	}
	catch (T96Exit $e) {
		return $e->getMessage();
	}

	return '';
}

$sql_access->calls = array();
$sql_access->found = false;
$r_on = t96_run_sql_on($sql_access, 1);
t96_check('防注入开关未挂载时开启写入 BEGIN 链', $r_on === '成功' && in_array('add', $sql_access->calls, true));

$sql_access->calls = array();
$sql_access->found = true;
$r_repeat = t96_run_sql_on($sql_access, 1);
t96_check('防注入开关已挂载时重复开启不再 addChain',
	$r_repeat === '成功' && !in_array('add', $sql_access->calls, true));

$sql_access->calls = array();
$r_off = t96_run_sql_on($sql_access, 2);
t96_check('防注入开关关闭时删除已挂载链', $r_off === '成功' && in_array('del', $sql_access->calls, true));

$sql_access->calls = array();
$sql_access->found = false;
$r_off2 = t96_run_sql_on($sql_access, 2);
t96_check('防注入开关未挂载时关闭幂等成功', $r_off2 === '成功' && !in_array('del', $sql_access->calls, true));

$sql_access->calls = array();
$r_bad = t96_run_sql_on($sql_access, 9);
t96_check('防注入开关非法状态返回参数错误且不写链',
	$r_bad === '参数错误' && !in_array('add', $sql_access->calls, true)
	&& !in_array('del', $sql_access->calls, true));

/* ── 3. antiupload.ctl.php ──────────────────────────────────────── */
if (!defined('UPLOAD_TABLE_NAME')) {
	define('UPLOAD_TABLE_NAME', '!anti_up_inject');
}
$up_src = (string) @file_get_contents($web . '/vhost/control/antiupload.ctl.php');
$m_up_add = str_replace('exit(', 't96_exit(', t96_extract_block($up_src, 'public function antiuploadAdd('));
$m_up_start = str_replace('exit(', 't96_exit(', t96_extract_block($up_src, 'public function antiuploadStart('));
$m_up_check = t96_extract_block($up_src, 'private function check_filename(');

if ($m_up_add !== '' && $m_up_start !== '' && $m_up_check !== '') {
	eval('class T96UploadProbe { private $access; public function __construct($a) { $this->access = $a; } public function require_post() {} public function show_msg($m) { return "MSG:" . $m; } ' . $m_up_add . ' ' . $m_up_start . ' ' . $m_up_check . ' }');
}

$up_access = new T96Access();

function t96_run_upload_add($access, $filename)
{
	$_REQUEST = array('filename' => $filename);

	try {
		if (class_exists('T96UploadProbe')) {
			return (new T96UploadProbe($access))->antiuploadAdd();
		}
	}
	catch (T96Exit $e) {
		return $e->getMessage();
	}

	return '';
}

t96_reset_warnings();
$up_access->calls = array();
$u_empty = t96_run_upload_add($up_access, '');
$u_long = t96_run_upload_add($up_access, str_repeat('a', 256));
$u_many = t96_run_upload_add($up_access, implode(',', array_fill(0, 51, 'php')));
t96_check('防上传规则拒绝空值/超长/超过 50 项扩展名',
	$u_empty === 'MSG:文件名不能为空'
	&& $u_long === 'MSG:文件名列表过长'
	&& $u_many === 'MSG:文件名写入有误，请重新输入'
	&& count($up_access->calls) === 0 && t96_no_warnings());

$up_access->calls = array();
$u_ok = t96_run_upload_add($up_access, 'php,asp');
t96_check('防上传规则合法后缀生成 mark_post_file 且保留原字符集约束',
	$u_ok === '成功' && in_array('add', $up_access->calls, true)
	&& is_array($up_access->models)
	&& $up_access->models['mark_post_file']['filename'] === '\\.(php)|(asp)$');

function t96_run_upload_start($access, $status)
{
	$_REQUEST = array('status' => strval($status));

	try {
		if (class_exists('T96UploadProbe')) {
			(new T96UploadProbe($access))->antiuploadStart();
		}
	}
	catch (T96Exit $e) {
		return $e->getMessage();
	}

	return '';
}

$up_access->calls = array();
$up_access->found = false;
$s_on = t96_run_upload_start($up_access, 0);
$up_access->calls = array();
$up_access->found = true;
$s_repeat = t96_run_upload_start($up_access, 0);
$up_access->calls = array();
$s_off = t96_run_upload_start($up_access, 1);
$up_access->found = false;
$up_access->calls = array();
$s_off2 = t96_run_upload_start($up_access, 1);
$up_access->calls = array();
$s_bad = t96_run_upload_start($up_access, 9);
t96_check('防上传开关幂等/非法状态报错且写入失败报设置失败',
	$s_on === '成功' && $s_repeat === '成功' && $s_off === '成功' && $s_off2 === '成功'
	&& $s_bad === '参数错误'
	&& !in_array('add', $up_access->calls, true)
	&& !in_array('del', $up_access->calls, true));

$m_up_del = t96_extract_block($up_src, 'public function antiuploadDel(');
t96_check('防上传删除先释放会话锁再调用 WHM',
	$m_up_del !== ''
	&& strpos($m_up_del, 'ep_session_release_lock();') !== false
	&& strpos($m_up_del, 'delChain(') !== false
	&& strpos($m_up_del, 'ep_session_release_lock();') < strpos($m_up_del, 'delChain('));

/* ── 4. admin/control/bind.ctl.php ──────────────────────────────── */
$bind_src = (string) @file_get_contents($web . '/admin/control/bind.ctl.php');
$m_bind_installed = t96_extract_block($bind_src, 'private function bindInstalled()');
$m_bind_init = str_replace('exit(', 't96_exit(', t96_extract_block($bind_src, 'public function init()'));
$m_bind_select = str_replace('exit(', 't96_exit(', t96_extract_block($bind_src, 'public function bindInstallSelect()'));

if ($m_bind_installed !== '' && $m_bind_init !== '' && $m_bind_select !== '') {
	eval('class T96BindProbe { private $bind_dir; public function __construct($d) { $this->bind_dir = $d; } public function require_post() {} private function errMsg() { return "失败"; } ' . $m_bind_installed . ' ' . $m_bind_init . ' ' . $m_bind_select . ' }');
}

$tmp = rtrim(sys_get_temp_dir(), '/') . '/ep_t96_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp . '/sbin', 0700, true);
@touch($tmp . '/sbin/named');

t96_reset_warnings();
$bind_bad_msg = '';
$_REQUEST = array('step' => '1');

try {
	if (class_exists('T96BindProbe')) {
		(new T96BindProbe(''))->init();
	}
}
catch (T96Exit $e) {
	$bind_bad_msg = $e->getMessage();
}

t96_check('BIND 目录为空/为 false 时统一按未安装拒绝', $bind_bad_msg === 'bind未安装');

function t96_run_bind_select($dir)
{
	try {
		if (class_exists('T96BindProbe')) {
			return (new T96BindProbe($dir))->bindInstallSelect();
		}
	}
	catch (T96Exit $e) {
		return $e->getMessage();
	}

	return '';
}

$bind_select_bad = t96_run_bind_select('');
$bind_select_ok = t96_run_bind_select($tmp . '/');
t96_check('BIND 安装检测对空目录返回 400、有效目录返回 200',
	$bind_select_bad === '{"code":400}' && $bind_select_ok === '{"code":200}');

$bind_step_msg = '';
$_REQUEST = array('step' => '9');

try {
	if (class_exists('T96BindProbe')) {
		(new T96BindProbe($tmp . '/'))->init();
	}
}
catch (T96Exit $e) {
	$bind_step_msg = $e->getMessage();
}

t96_check('BIND 初始化非法 step 返回参数错误而非成功',
	$bind_step_msg === '参数错误' && t96_no_warnings());

/* 清理临时目录 */
@unlink($tmp . '/sbin/named');
@rmdir($tmp . '/sbin');
@rmdir($tmp);

restore_error_handler();
printf("\nPHP phpswitch_antisql_upload_bind_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
