<?php
/**
 * 缓存规则属性边界/开启顺序、DNS 线路并发新增与证书任务并发领取回归。
 *
 * 1) cache.ctl.php：
 *    - mark_cache_control 的 max_age/static 会作为 XML 属性写入 access.xml，
 *      kangle 不转义单引号属性值；现按数字（空值默认 3600）与 0/1 收口；
 *    - cacheAddTable() 返回严格 bool，并在 cacheAdd() 写链前确保表存在；
 *    - cacheCheckOn() 只接受 status=1/2（非法值不再被当成开启），并按
 *      “建表 → 写默认静态规则 → 挂 BEGIN” 顺序执行，避免默认规则失败后残留
 *      指向空表的 BEGIN 挂载。
 * 2) views.dao.php / views.ctl.php：
 *    - 新增 viewsAddNext() 用单条 INSERT ... SELECT 原子分配 id（原控制器先
 *      全表 MAX(id)+1 再 INSERT OR REPLACE，并发添加同 id 会静默覆盖），
 *      name 冲突返回 false；viewsSync 非法 step 返回参数错误。
 * 3) certtask.dao.php / certtask.api.php：
 *    - claimTask() 增加 next_run <= now 条件，避免两个 worker 拿到同一到期
 *      列表时，后者在前者失败退避后立刻再次领取导致重复推送/覆盖 retry；
 *    - manualRetry() 拒绝接管仍在执行中的 running 任务，并检查状态重置结果。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (!defined('DBPRE')) {
	define('DBPRE', '');
}

if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}
if (!function_exists('needRole')) {
	function needRole($role)
	{
	}
}
if (!function_exists('getRole')) {
	function getRole($role)
	{
		return 'tenant-a';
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
		return is_scalar($v) ? strval($v) : '';
	}
}
if (!function_exists('filterParam')) {
	function filterParam($param, $type = 'param')
	{
		if ($param === null || !is_scalar($param)) {
			return '';
		}
		return trim(strval($param));
	}
}
if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['cvt_lock_count']++;
		return true;
	}
}
if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
		$GLOBALS['cvt_audits'][] = array($module, $action, $target, $result, $detail);
	}
}
if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['cvt_api_calls'][] = $module . '.' . $method;
		if ($module === 'vhost' && $method === 'updateVhostSyncseq') {
			return true;
		}
		return false;
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$GLOBALS['cvt_dao_calls'][] = $module . '.' . $method;
		if (is_callable($GLOBALS['cvt_dao_handler'])) {
			return call_user_func($GLOBALS['cvt_dao_handler'], $module, $method, $args);
		}
		return false;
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
		}

		public function assign($k, $v = null)
		{
			return $this->_tpl->assign($k, $v);
		}

		public function fetch($t)
		{
			return $this->_tpl->fetch($t);
		}
	}
}

if (!class_exists('Access')) {
	class Access
	{
		public static $tables = array();
		public static $listTableReturn = null;
		public static $calls = array();
		public static $addTableOk = true;
		public static $addChainOk = true;
		public static $addChainFailTable = '';
		public static $delOk = true;
		public static $findChainReturn = false;
		public static $listChainReturn = false;
		public static $addedChains = array();

		public function __construct($vh = null, $scope = 'request')
		{
			self::$calls[] = 'new';
		}

		public function listTable()
		{
			self::$calls[] = 'listTable';
			return self::$listTableReturn === null ? self::$tables : self::$listTableReturn;
		}

		public function addTable($table)
		{
			self::$calls[] = 'addTable:' . strval($table);
			if (!self::$addTableOk) {
				return false;
			}
			self::$tables[] = $table;
			return true;
		}

		public function addChain($table, $arr, $models = null)
		{
			self::$calls[] = 'addChain:' . strval($table);
			if (self::$addChainFailTable !== '' && self::$addChainFailTable === strval($table)) {
				return false;
			}
			if (!self::$addChainOk) {
				return false;
			}
			self::$addedChains[] = array($table, $arr, $models);
			return true;
		}

		public function findChain($table, $name)
		{
			self::$calls[] = 'findChain:' . strval($table) . ':' . strval($name);
			return self::$findChainReturn;
		}

		public function listChain($table, $detail = 1)
		{
			self::$calls[] = 'listChain:' . strval($table);
			return self::$listChainReturn;
		}

		public function delChainByName($table, $name)
		{
			self::$calls[] = 'delChainByName:' . strval($table) . ':' . strval($name);
			return self::$delOk;
		}
	}
}

function cvt_reset_access()
{
	Access::$tables = array();
	Access::$listTableReturn = null;
	Access::$calls = array();
	Access::$addTableOk = true;
	Access::$addChainOk = true;
	Access::$addChainFailTable = '';
	Access::$delOk = true;
	Access::$findChainReturn = false;
	Access::$listChainReturn = false;
	Access::$addedChains = array();
}

function cvt_access_list($prefix)
{
	$out = array();
	foreach (Access::$calls as $c) {
		if ($c === $prefix || strpos($c, $prefix . ':') === 0) {
			$out[] = $c;
		}
	}
	return $out;
}

class CvtExit extends Exception
{
}
function cvt_exit($msg = '')
{
	throw new CvtExit(strval($msg));
}
function cvt_capture($obj, $method, $args = array())
{
	try {
		call_user_func_array(array($obj, $method), $args);
	}
	catch (CvtExit $e) {
		return $e->getMessage();
	}
	return '__NO_EXIT__';
}

function cvt_extract_method($src, $name)
{
	$needle = 'function ' . $name . '(';
	$p = strpos($src, $needle);
	if ($p === false) {
		return null;
	}
	$b = strpos($src, '{', $p);
	if ($b === false) {
		return null;
	}
	$depth = 0;
	$len = strlen($src);
	for ($i = $b; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		else if ($src[$i] === '}') {
			--$depth;
			if ($depth === 0) {
				return substr($src, $p, $i - $p + 1);
			}
		}
	}
	return null;
}

$pass = 0;
$fail = 0;
function cvt_check($label, $actual, $expected = true)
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

require_once $web . '/vhost/control/cache.ctl.php';
require_once $web . '/framework/dao.php';
require_once $web . '/framework/dao/views.dao.php';
require_once $web . '/framework/dao/certtask.dao.php';
require_once $web . '/framework/api.php';
require_once $web . '/framework/api/certtask.api.php';

$GLOBALS['cvt_lock_count'] = 0;
$GLOBALS['cvt_api_calls'] = array();
$GLOBALS['cvt_dao_calls'] = array();
$GLOBALS['cvt_dao_handler'] = null;
$GLOBALS['cvt_audits'] = array();

/* ── 1. cache.ctl.php（提取真实方法 + exit 替换为可捕获异常） ─────────── */
$csrc = (string) @file_get_contents($web . '/vhost/control/cache.ctl.php');
$cmethods = '';
foreach (array('cacheAdd', 'filterCacheValue', 'cacheAddTable', 'cacheCheckOn', 'cacheAddDefaultRule', 'cacheAddChain') as $m) {
	$body = cvt_extract_method($csrc, $m);
	if ($body === null) {
		$body = 'function ' . $m . '() { return null; }';
	}
	$body = str_replace('exit(', 'cvt_exit(', $body);
	$cmethods .= 'public ' . $body . "\n";
}
eval('class CvtCacheProbe extends Control { const DEFAULT_STATIC_EXTS = \'jpg|jpeg|png|gif|bmp|webp|svg|ico|css|js|woff|woff2|ttf|otf|eot|mp4|mp3|flv|txt|xml|pdf\'; public $access; public function require_post() {} ' . $cmethods . ' }');

function cvt_cache_probe()
{
	$p = new CvtCacheProbe();
	$p->access = new Access('tenant-a');
	return $p;
}

class CvtChainResult
{
	public function children()
	{
		return array(array('name' => 'chain'));
	}
}

cvt_reset_access();
Access::$listTableReturn = array(CACHE_TABLE);
$_REQUEST = array('mode' => 'content-type', 'cache_value' => 'text/html', 'max_age' => '3600', 'static' => '1');
$msg = cvt_capture(cvt_cache_probe(), 'cacheAdd');
cvt_check('cacheAdd 正常规则写入 mark_cache_control 数字 max_age 与 static',
	$msg === '成功'
	&& count(Access::$addedChains) === 1
	&& Access::$addedChains[0][0] === CACHE_TABLE
	&& Access::$addedChains[0][2]['mark_cache_control'] === array('max_age' => '3600', 'static' => '1'));

cvt_reset_access();
Access::$listTableReturn = array(CACHE_TABLE);
$_REQUEST = array('mode' => 'url', 'cache_value' => '/static/', 'max_age' => "3600'><mark_multi_server nodes='127.0.0.1:80'/><x y='", 'static' => '1');
$msg = cvt_capture(cvt_cache_probe(), 'cacheAdd');
cvt_check('cacheAdd 拒绝可闭合 XML 属性的 max_age 且不写链',
	$msg === '缓存时长不合法' && count(Access::$addedChains) === 0);

cvt_reset_access();
Access::$listTableReturn = array(CACHE_TABLE);
$_REQUEST = array('mode' => 'url', 'cache_value' => '/static/', 'max_age' => '', 'static' => '2');
$msg = cvt_capture(cvt_cache_probe(), 'cacheAdd');
cvt_check('cacheAdd 空 max_age 默认 3600、static 归一为 0/1',
	$msg === '成功'
	&& count(Access::$addedChains) === 1
	&& Access::$addedChains[0][2]['mark_cache_control'] === array('max_age' => '3600', 'static' => '0'));

cvt_reset_access();
Access::$listTableReturn = array();
Access::$addTableOk = false;
$_REQUEST = array('mode' => 'url', 'cache_value' => '/static/', 'max_age' => '3600', 'static' => '0');
$msg = cvt_capture(cvt_cache_probe(), 'cacheAdd');
cvt_check('cacheAdd 建表失败明确报错且不写链',
	$msg === '增加失败：不能创建缓存规则表' && count(Access::$addedChains) === 0);

cvt_reset_access();
Access::$listTableReturn = array();
Access::$addTableOk = false;
$r = (new ReflectionMethod('CvtCacheProbe', 'cacheAddTable'))->invoke(cvt_cache_probe());
cvt_check('cacheAddTable 失败返回严格 false（原返回 HTML 字符串恒真）', $r === false);

cvt_reset_access();
Access::$listTableReturn = array(new SimpleXMLElement('<t>' . CACHE_TABLE . '</t>'));
$r = (new ReflectionMethod('CvtCacheProbe', 'cacheAddTable'))->invoke(cvt_cache_probe());
cvt_check('cacheAddTable 按字符串匹配 SimpleXMLElement 表名且不重复建表',
	$r === true && count(cvt_access_list('addTable')) === 0);

/* 非法 status 不再被当成开启 */
cvt_reset_access();
Access::$listTableReturn = array(CACHE_TABLE);
Access::$listChainReturn = false;
$_REQUEST = array('status' => '99');
$msg = cvt_capture(cvt_cache_probe(), 'cacheCheckOn');
cvt_check('cacheCheckOn 非法 status 返回参数错误且不写链',
	$msg === '参数错误' && count(Access::$addedChains) === 0);

/* status=2 关闭：删链失败 / 成功 */
cvt_reset_access();
Access::$delOk = false;
$_REQUEST = array('status' => '2');
$msg = cvt_capture(cvt_cache_probe(), 'cacheCheckOn');
cvt_check('cacheCheckOn 关闭删链失败如实报错',
	$msg === '关闭失败：访问链删除异常' && count(cvt_access_list('delChainByName')) === 1);

cvt_reset_access();
$_REQUEST = array('status' => '2');
$msg = cvt_capture(cvt_cache_probe(), 'cacheCheckOn');
cvt_check('cacheCheckOn 关闭成功', $msg === '成功' && count(cvt_access_list('delChainByName')) === 1);

/* 开启顺序：先默认规则（CACHE_TABLE）再挂 BEGIN */
cvt_reset_access();
Access::$listTableReturn = array(CACHE_TABLE);
Access::$listChainReturn = false;
Access::$findChainReturn = false;
$_REQUEST = array('status' => '1');
$msg = cvt_capture(cvt_cache_probe(), 'cacheCheckOn');
cvt_check('cacheCheckOn 开启先写默认静态规则再挂 BEGIN',
	$msg === '成功'
	&& count(Access::$addedChains) === 2
	&& Access::$addedChains[0][0] === CACHE_TABLE
	&& Access::$addedChains[0][2]['acl_file_ext']['v'] === CvtCacheProbe::DEFAULT_STATIC_EXTS
	&& Access::$addedChains[1][0] === BEGIN
	&& Access::$addedChains[1][1]['action'] === 'table:!cache_control');

cvt_reset_access();
Access::$listTableReturn = array(CACHE_TABLE);
Access::$listChainReturn = false;
Access::$addChainFailTable = CACHE_TABLE;
$_REQUEST = array('status' => '1');
$msg = cvt_capture(cvt_cache_probe(), 'cacheCheckOn');
cvt_check('cacheCheckOn 默认规则写入失败时不挂 BEGIN（无残链）',
	$msg === '开启失败：默认静态缓存规则写入失败'
	&& count(Access::$addedChains) === 0
	&& count(cvt_access_list('addChain')) === 1);

cvt_reset_access();
Access::$listTableReturn = array(CACHE_TABLE);
Access::$listChainReturn = new CvtChainResult();
$_REQUEST = array('status' => '1');
$msg = cvt_capture(cvt_cache_probe(), 'cacheCheckOn');
cvt_check('cacheCheckOn 已有规则时跳过默认规则只挂 BEGIN',
	$msg === '成功'
	&& count(Access::$addedChains) === 1
	&& Access::$addedChains[0][0] === BEGIN);

cvt_reset_access();
Access::$listTableReturn = array();
Access::$addTableOk = false;
$_REQUEST = array('status' => '1');
$msg = cvt_capture(cvt_cache_probe(), 'cacheCheckOn');
cvt_check('cacheCheckOn 建表失败不挂 BEGIN',
	$msg === '开启失败：不能增加表' && count(Access::$addedChains) === 0);

/* ── 2. DNS 线路并发新增 views.dao.php / views.ctl.php ───────────────── */
class CvtViewsDAO extends ViewsDAO
{
	public $sqls = array();
	public $ret = 1;

	protected function executex($sql, $type = 'result')
	{
		$this->sqls[] = $sql;
		if ($this->ret === 'throw') {
			throw new RuntimeException('db down');
		}
		return $this->ret;
	}
}

$vdao = new CvtViewsDAO();
$ok = $vdao->viewsAddNext(array('name' => "v'1", 'desc' => "d'2", 'key' => 'YWJj'));
cvt_check('viewsAddNext 用单条 INSERT ... SELECT 原子分配 id 并转义引号',
	$ok === true
	&& count($vdao->sqls) === 1
	&& strpos($vdao->sqls[0], 'INSERT INTO views') === 0
	&& stripos($vdao->sqls[0], 'SELECT COALESCE(MAX(`id`),0)+1') !== false
	&& strpos($vdao->sqls[0], "'v''1'") !== false
	&& strpos($vdao->sqls[0], "'d''2'") !== false
	&& strpos($vdao->sqls[0], "'YWJj'") !== false);

$vdao->sqls = array();
$vdao->ret = false;
cvt_check('viewsAddNext 数据库失败返回 false', $vdao->viewsAddNext(array('name' => 'v2')) === false);

$vdao->sqls = array();
cvt_check('viewsAddNext 拒绝非数组/空名称且不执行 SQL',
	$vdao->viewsAddNext('bad') === false
	&& $vdao->viewsAddNext(array('name' => '')) === false
	&& count($vdao->sqls) === 0);

$vctl = (string) @file_get_contents($web . '/admin/control/views.ctl.php');
cvt_check('viewsAdd 改调 DAO 原子新增（不再先全表算 MAX(id)）',
	strpos($vctl, "daocall('views', 'viewsAddNext'") !== false
	&& strpos($vctl, "daocall('views', 'viewsAdd',") === false
	&& strpos($vctl, 'next_id') === false);

cvt_check('viewsSync 非法 step 返回参数错误且分页结果兜底数组',
	strpos($vctl, "exit('参数错误');") !== false
	&& strpos($vctl, '$list = is_array($list) ? $list : array();') !== false);

/* ── 3. 证书任务并发领取与手动重试互斥 ──────────────────────────────── */
class CvtCerttaskDAO extends CerttaskDAO
{
	public $sqls = array();
	public $ret = 1;

	protected function executex($sql, $type = 'result')
	{
		$this->sqls[] = $sql;
		if ($this->ret === 'throw') {
			throw new RuntimeException('db down');
		}
		return $this->ret;
	}
}

$cdao = new CvtCerttaskDAO();
$ok = $cdao->claimTask(5, 1700000000);
cvt_check('claimTask 领取条件同时校验状态与 next_run 到期',
	$ok === true
	&& count($cdao->sqls) === 1
	&& strpos($cdao->sqls[0], '`id`=5') !== false
	&& strpos($cdao->sqls[0], "`status` IN ('pending','failed')") !== false
	&& strpos($cdao->sqls[0], '`next_run`<=1700000000') !== false);

$cdao->ret = 0;
cvt_check('claimTask 影响行数为 0（已被并发领取/未到期）返回 false',
	$cdao->claimTask(5, 1700000000) === false);

$cdao->ret = 'throw';
cvt_check('claimTask 异常安全返回 false', $cdao->claimTask(5, 1700000000) === false);

$cdao->ret = true;
$cdao->sqls = array();
$cdao->claimTask(7);
cvt_check('claimTask 默认使用当前时间作为到期判定',
	isset($cdao->sqls[0])
	&& preg_match('/`next_run`<=\d{10}/', $cdao->sqls[0]) === 1);

function cvt_run_manual_retry($task, $update_ret = true, $extra = array())
{
	$GLOBALS['cvt_calls'] = array();
	$GLOBALS['cvt_get_count'] = 0;
	$GLOBALS['cvt_dao_handler'] = function ($module, $method, $args) use ($task, $update_ret, $extra) {
		$GLOBALS['cvt_calls'][] = $module . '.' . $method;

		if ($module === 'certtask' && $method === 'get') {
			++$GLOBALS['cvt_get_count'];

			if ($GLOBALS['cvt_get_count'] > 1 && isset($extra['after_update_task'])) {
				return $extra['after_update_task'];
			}
			return $task;
		}

		if ($module === 'certtask' && $method === 'updateTask') {
			if (isset($extra['update_calls'])) {
				$GLOBALS['cvt_update_args'] = $args;
			}
			return $update_ret;
		}

		if ($module === 'certtask' && $method === 'addLog') {
			return true;
		}

		if ($module === 'certtask' && $method === 'claimTask') {
			return isset($extra['claim']) ? $extra['claim'] : false;
		}

		return false;
	};
	$api = new CerttaskAPI();
	$ret = $api->manualRetry(9);
	$GLOBALS['cvt_dao_handler'] = null;
	return array($ret, $GLOBALS['cvt_calls']);
}

list($ret, $calls) = cvt_run_manual_retry(array('id' => 9, 'status' => 'running', 'mtime' => time(), 'retry' => 2));
cvt_check('manualRetry 拒绝接管正在执行中的任务',
	$ret['success'] === false
	&& strpos($ret['msg'], '正在执行中') !== false
	&& !in_array('certtask.updateTask', $calls, true));

list($ret, $calls) = cvt_run_manual_retry(array('id' => 9, 'status' => 'pending', 'mtime' => time() - 10, 'retry' => 0), false);
cvt_check('manualRetry 状态重置失败时明确返回失败',
	$ret['success'] === false
	&& strpos($ret['msg'], '重置任务状态失败') !== false
	&& !in_array('certtask.addLog', $calls, true));

list($ret, $calls) = cvt_run_manual_retry(array('id' => 9, 'status' => 'failed', 'mtime' => 1, 'retry' => 2, 'next_run' => 100), 0);
cvt_check('手动重置未匹配任何记录时不写成功日志也不尝试领取',
	$ret['success'] === false && !in_array('certtask.addLog', $calls, true)
	&& !in_array('certtask.claimTask', $calls, true));

list($ret, $calls) = cvt_run_manual_retry(
	array('id' => 9, 'status' => 'running', 'mtime' => time() - 700, 'retry' => 1),
	true,
	array('claim' => false, 'after_update_task' => array('id' => 9, 'status' => 'pending', 'retry' => 0, 'vhost' => 'v', 'node' => 'n'))
);
cvt_check('manualRetry 允许接管卡死 running 并继续走 claim（并发占用时如实失败）',
	in_array('certtask.updateTask', $calls, true)
	&& in_array('certtask.claimTask', $calls, true)
	&& $ret['success'] === false
	&& strpos($ret['msg'], '任务正被其它进程处理') !== false);

printf("\nPHP cache_views_certtask_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
