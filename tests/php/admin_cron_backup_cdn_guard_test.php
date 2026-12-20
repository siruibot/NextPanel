<?php
/**
 * 第 122 轮：管理控制器与 API 的数组入参/脏行/本地渲染守卫回归。
 *
 * 覆盖：
 *   - AdmincronControl：id[] / enabled[] 数组不再被 intval() 误算为 1，
 *     避免误删/误启 id=1 任务；DAO 脏行归一；lastError/日志非标量兜底；
 *   - AdmincronAPI：describe()/checkCron() 数组参数安全失败；
 *   - BackupControl::restore()：脏设置数组/非标量 listdir 条目不告警；
 *   - CdnControl：节点站点脏行跳过、sync 错误数组不触发 Array to string；
 *   - WebFTP：dir/file 数组参数按标量兜底；
 *   - CdnpresetAPI::uploadPattern() 单请求静态缓存。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t122_check($label, $actual, $expected = true)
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

$GLOBALS['t122_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t122_warnings'][] = $errstr;
	return true;
});

function t122_reset_warnings()
{
	$GLOBALS['t122_warnings'] = array();
}

function t122_no_warnings()
{
	return count($GLOBALS['t122_warnings']) === 0;
}

function t122_capture(callable $fn)
{
	try {
		return array('thrown' => false, 'ret' => $fn());
	}
	catch (Throwable $e) {
		return array('thrown' => true, 'ret' => $e);
	}
}

if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!defined('SYS_ROOT')) {
	define('SYS_ROOT', '/app');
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
if (!function_exists('is_win')) {
	function is_win()
	{
		return false;
	}
}
if (!function_exists('setLastError')) {
	function setLastError($msg)
	{
		$GLOBALS['last_error'] = is_scalar($msg) ? strval($msg) : '';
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
if (!function_exists('ep_strip_html_chars')) {
	function ep_strip_html_chars($v)
	{
		if (!is_scalar($v)) {
			return '';
		}

		return preg_replace('/[<>"\'`\\\\\x00-\x1F\x7F]/', '', strval($v));
	}
}
if (!function_exists('filterParam')) {
	function filterParam($param, $type = 'param')
	{
		if (!is_scalar($param)) {
			return '';
		}

		$param = trim(strval($param));

		if ($type === 'path') {
			return $param === '' || strpos($param, '..') !== false ? '' : $param;
		}

		return $param;
	}
}
if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['t122_lock'] = isset($GLOBALS['t122_lock']) ? $GLOBALS['t122_lock'] + 1 : 1;
		return true;
	}
}
if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
		$GLOBALS['t122_audit'][] = array($module, $action, $target, $result, $detail);
		return true;
	}
}

class T122Tpl
{
	public $vars = array();

	public function assign($key, $value)
	{
		$this->vars[$key] = $value;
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
			$this->_tpl = new T122Tpl();
		}

		public function require_post()
		{
		}

		public function fetch($tpl)
		{
			return 'TPL:' . $tpl;
		}
	}
}

class T122WhmReturn extends Exception
{
	public $code_num;
	public $data;

	public function __construct($code, $data = null)
	{
		parent::__construct('whm_return');
		$this->code_num = $code;
		$this->data = $data;
	}
}

if (!function_exists('whm_return')) {
	function whm_return($code, $data = null)
	{
		throw new T122WhmReturn($code, $data);
	}
}

$GLOBALS['t122_api'] = array();
$GLOBALS['t122_dao'] = array();

if (!function_exists('apicall')) {
	function apicall($mod, $func, $args = array())
	{
		$GLOBALS['t122_api'][] = array($mod, $func, $args);
		$key = $mod . '::' . $func;

		if (array_key_exists($key, $GLOBALS['t122_dao']) && $GLOBALS['t122_dao'][$key] !== null) {
			return is_callable($GLOBALS['t122_dao'][$key]) ? call_user_func($GLOBALS['t122_dao'][$key], $args) : $GLOBALS['t122_dao'][$key];
		}

		if (array_key_exists($key, $GLOBALS['t122_api'])) {
			return $GLOBALS['t122_api'][$key];
		}

		return true;
	}
}
if (!function_exists('daocall')) {
	function daocall($mod, $func, $args = array())
	{
		$key = $mod . '::' . $func;

		if (array_key_exists($key, $GLOBALS['t122_dao'])) {
			$v = $GLOBALS['t122_dao'][$key];
			return is_callable($v) ? call_user_func($v, $args) : $v;
		}

		return false;
	}
}

/* ── 1. AdmincronControl 动态方法与脏行渲染 ───────────────────────── */
require_once $web . '/admin/control/admincron.ctl.php';

$ac = new AdmincronControl();
$rmTpl = new ReflectionProperty('AdmincronControl', '_tpl');
$rmTpl->setAccessible(true);
$rmTpl->setValue($ac, new T122Tpl());
$rmId = new ReflectionMethod('AdmincronControl', 'requestId');
$rmId->setAccessible(true);
$rmClean = new ReflectionMethod('AdmincronControl', 'cleanTask');
$rmClean->setAccessible(true);
$rmErr = new ReflectionMethod('AdmincronControl', 'lastError');
$rmErr->setAccessible(true);

$_REQUEST = array('id' => array('x'));
t122_reset_warnings();
t122_check('admincron requestId 数组入参回落 0（不再被 intval 误算为 1）',
	$rmId->invoke($ac) === 0 && t122_no_warnings());
$_REQUEST = array('id' => '7');
t122_check('admincron requestId 标量 id 正常解析', $rmId->invoke($ac) === 7);

$dirty = array(
	'name' => array('bad'), 'type' => array('x'), 'cmd' => null, 'cron' => array('c'),
	'id' => array('x'), 'flock' => array('x'), 'enabled' => array('x'),
	'last_run' => array('x'), 'last_status' => array('x'),
);
$clean = $rmClean->invoke($ac, $dirty);
t122_check('admincron cleanTask 归一脏行数组字段并拒绝非数组行',
	$rmClean->invoke($ac, 'bad-row') === null
	&& is_array($clean) && $clean['name'] === '' && $clean['type'] === '' && $clean['cmd'] === ''
	&& $clean['cron'] === '' && $clean['id'] === 0 && $clean['flock'] === 0
	&& $clean['enabled'] === 0 && $clean['last_run'] === 0 && $clean['last_status'] === 0);

$GLOBALS['last_error'] = array('bad-error');
t122_check('admincron lastError 数组错误安全回落空串', $rmErr->invoke($ac) === '' && t122_no_warnings());
$GLOBALS['last_error'] = 'boom';
t122_check('admincron lastError 标量错误保留', $rmErr->invoke($ac) === 'boom');

$GLOBALS['t122_dao'] = array(
	'admincron::getList' => array(
		'bad-row',
		array('name' => array('x'), 'cmd' => array('x'), 'cron' => array('x'), 'id' => array('x')),
		array('name' => 'good', 'cmd' => 'echo 1', 'cron' => '*/5 * * * *', 'type' => 'shell',
			'id' => '2', 'flock' => '1', 'enabled' => '1', 'last_run' => '1700000000', 'last_status' => '1'),
	),
	'admincron::get' => false,
);
$GLOBALS['t122_api'] = array('admincron::describe' => array('bad-desc'));
$_REQUEST = array('keyword' => array('x'), 'page' => array('bad'));
t122_reset_warnings();
$ret = $ac->index();
$vars = $ac->_tpl->vars;
t122_check('admincron index 对脏行/数组关键词/数组页码安全渲染且无告警',
	$ret === 'TPL:admincron/list.html'
	&& isset($vars['tasks']) && is_array($vars['tasks']) && count($vars['tasks']) === 2
	&& $vars['tasks'][0]['name'] === '' && $vars['tasks'][0]['cron_desc'] === ''
	&& $vars['tasks'][1]['name'] === 'good' && $vars['tasks'][1]['id'] === 2
	&& $vars['tasks'][1]['status_text'] === '成功'
	&& $vars['count'] === 2 && $vars['page'] === 1 && t122_no_warnings());

$_REQUEST = array('id' => array('x'));
t122_reset_warnings();
$ret = $ac->editForm();
t122_check('admincron editForm 数组 id 查不到任务时安全返回提示页',
	$ret === 'TPL:msg.html' && $ac->_tpl->vars['msg'] === '任务不存在' && t122_no_warnings());

/* ── 2. AdmincronAPI describe/checkCron 标量守卫 ──────────────────── */
require_once $web . '/framework/api.php';
require_once $web . '/framework/api/admincron.api.php';

$acApi = new AdmincronAPI();
t122_reset_warnings();
t122_check('AdmincronAPI describe/checkCron 拒绝数组入参且无告警',
	$acApi->describe(array('* * * * *')) === ''
	&& $acApi->checkCron(array('* * * * *')) === false
	&& t122_no_warnings());
t122_check('AdmincronAPI 标量 cron 描述与校验保持',
	$acApi->describe('*/5 * * * *') === '每 5 分钟执行'
	&& $acApi->checkCron('*/5 * * * *') === true);

/* ── 3. BackupControl::restore 脏设置/listdir 守卫 ─────────────────── */
require_once $web . '/admin/control/backup.ctl.php';

$GLOBALS['t122_dao'] = array(
	'setting::getAll' => array('backup_dir' => array('bad'), 'backup_save_place' => array('bad')),
	'setting::get' => array('bad-ftp-dir'),
);
$GLOBALS['t122_api'] = array(
	'restore::listLocalDirFile' => array('a.zip', array('bad'), '', '42', null, 'b.zip'),
);
$_REQUEST = array('dir' => array('bad'));
$bc = new BackupControl();
$bc->_tpl = new T122Tpl();
t122_reset_warnings();
$ret = $bc->restore();
t122_check('backup restore 对数组设置/脏 listdir 条目安全归一且无告警',
	$ret === 'TPL:backup/restore.html'
	&& $bc->_tpl->vars['listdir'] === array('a.zip', '42', 'b.zip')
	&& $bc->_tpl->vars['backup_dir'] === '/backup/'
	&& $bc->_tpl->vars['backup_save_place'] === 'l'
	&& t122_no_warnings());

/* ── 4. CdnControl 节点接口脏行与错误数组安全 ──────────────────────── */
require_once $web . '/api/control/cdn.ctl.php';

class T122FlowObj
{
	public function get($k, $d = 0)
	{
		return '';
	}
}

$GLOBALS['t122_dao'] = array(
	'vhost::listCdnVhost' => array(
		'bad-row',
		array('name' => array('bad')),
		array('name' => '@node1_good', 'sync_seq' => array('x')),
		array('name' => '@node1_site2', 'sync_seq' => '5'),
	),
);
$GLOBALS['t122_api'] = array('vhost::getflow' => new T122FlowObj());
$_REQUEST = array('nodename' => 'node1');
$cc = new CdnControl();
t122_reset_warnings();
$out = t122_capture(function () use ($cc) {
	$cc->get_vhost_info();
});
$data = $out['thrown'] ? $out['ret']->data : null;
$decoded = is_array($data) && isset($data['vhs']) ? json_decode($data['vhs'], true) : null;
t122_check('cdn get_vhost_info 跳过脏站点行并对 sync_seq 标量化',
	$out['thrown'] && $out['ret']->code_num === 200
	&& is_array($decoded) && isset($decoded['good'], $decoded['site2'])
	&& !isset($decoded['bad']) && $decoded['good']['sync_seq'] === 0
	&& $decoded['site2']['sync_seq'] === 5 && t122_no_warnings());

$GLOBALS['t122_dao'] = array(
	'vhost::listCdnVhost' => array(
		array('name' => array('bad')),
		array('name' => 'site1', 'sync_seq' => array('x')),
	),
	'cdnSlave::sync' => null,
);
$GLOBALS['t122_api'] = array('cdn::getflow' => new T122FlowObj());
$_REQUEST = array('nodename' => 'node1');
$out = t122_capture(function () use ($cc) {
	$cc->getflow2();
});
$data = $out['thrown'] ? $out['ret']->data : null;
$decoded = is_array($data) && isset($data['vhs']) ? json_decode($data['vhs'], true) : null;
t122_check('cdn getflow2 跳过数组 name 脏行且正常返回',
	$out['thrown'] && $out['ret']->code_num === 200
	&& is_array($decoded) && isset($decoded['site1']) && count($decoded) === 1
	&& t122_no_warnings());

$GLOBALS['t122_dao']['cdnSlave::sync'] = array(
	'success' => false,
	'errors' => array(array('bad'), 'err-first', null, 'err-second'),
);
$_REQUEST = array('nodename' => 'node1', 'sync' => '[]', 'del' => '[]', 'url' => '[]');
$out = t122_capture(function () use ($cc) {
	$cc->sync();
});
$data = $out['thrown'] ? $out['ret']->data : null;
t122_check('cdn sync 错误数组仅标量化并拼接，不触发 Array to string',
	$out['thrown'] && $out['ret']->code_num === 500
	&& is_array($data) && $data['error'] === 'err-first; err-second'
	&& t122_no_warnings());

/* ── 5. CDN 预设 uploadPattern 静态缓存 ───────────────────────────── */
require_once $web . '/framework/api/cdnpreset.api.php';

$cdn = new CdnpresetAPI();
$rmUp = new ReflectionMethod('CdnpresetAPI', 'uploadPattern');
$rmUp->setAccessible(true);
$u1 = $rmUp->invoke($cdn);
$u2 = $rmUp->invoke($cdn);
t122_check('CdnpresetAPI uploadPattern 返回稳定且非空（静态缓存）',
	is_string($u1) && $u1 !== '' && $u1 === $u2);

/* ── 6. 源级接线断言 ─────────────────────────────────────────────── */
$ac_src = (string) @file_get_contents($web . '/admin/control/admincron.ctl.php');
$ac_api_src = (string) @file_get_contents($web . '/framework/api/admincron.api.php');
$bc_src = (string) @file_get_contents($web . '/admin/control/backup.ctl.php');
$cdn_src = (string) @file_get_contents($web . '/api/control/cdn.ctl.php');
$wf_src = (string) @file_get_contents($web . '/vhost/control/webftp.ctl.php');

t122_check('admincron 控制器全面改用标量 id/enabled/page 读取',
	strpos($ac_src, 'private function requestId()') !== false
	&& strpos($ac_src, 'private function cleanTask($task)') !== false
	&& strpos($ac_src, "ep_request_str('enabled', '0') === '1'") !== false
	&& strpos($ac_src, 'is_scalar($log)') !== false
	&& substr_count($ac_src, "intval(isset(\$_REQUEST['id'])") === 0);
t122_check('计划任务 API 对数组 cron 表达式安全拒绝',
	strpos($ac_api_src, 'if (!is_scalar($cron))') !== false
	&& strpos($ac_api_src, 'if (!is_scalar($expr))') !== false);
t122_check('备份恢复页对脏设置与 listdir 条目做标量守卫',
	strpos($bc_src, "is_scalar(\$setting['backup_dir'])") !== false
	&& strpos($bc_src, "is_scalar(\$backup_save_place)") !== false
	&& strpos($bc_src, 'if (!is_array($listdir))') !== false
	&& strpos($bc_src, '$clean_dirs[] = strval($item);') !== false);
t122_check('CDN 节点接口对脏站点与 sync 错误数组做标量守卫',
	strpos($cdn_src, "is_scalar(\$vh['name'])") !== false
	&& strpos($cdn_src, "is_scalar(\$vh['sync_seq'])") !== false
	&& strpos($cdn_src, '$errText = array();') !== false
	&& strpos($cdn_src, 'is_scalar($err)') !== false);
t122_check('WebFTP dir/file 数组入参按标量兜底',
	strpos($wf_src, "is_scalar(\$_REQUEST['dir'])") !== false
	&& strpos($wf_src, "is_scalar(\$_REQUEST['file'])") !== false);

restore_error_handler();

printf("\nPHP admin_cron_backup_cdn_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
