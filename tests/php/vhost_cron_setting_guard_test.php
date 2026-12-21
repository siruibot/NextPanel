<?php
/**
 * 第 118 轮：建站/产品入参数组净化与脏站点行守卫、计划任务脏行/路径守卫、
 * 后台流量页与设置/用户底部栏锁释放、admin 首页 Kangle 信息 60 秒缓存回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t118_check($label, $actual, $expected = true)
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

$GLOBALS['t118_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t118_warnings'][] = $errstr;
	return true;
});

function t118_reset_warnings()
{
	$GLOBALS['t118_warnings'] = array();
}

function t118_no_warnings()
{
	return count($GLOBALS['t118_warnings']) === 0;
}

function t118_warning_has($needle)
{
	foreach ($GLOBALS['t118_warnings'] as $w) {
		if (strpos($w, $needle) !== false) {
			return true;
		}
	}

	return false;
}

function t118_extract_method($src, $sig)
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

class T118Tpl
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

	public function display($tpl)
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

if (!function_exists('load_conf')) {
	function load_conf($name)
	{
	}
}

if (!function_exists('setLastError')) {
	function setLastError($msg)
	{
		$GLOBALS['t118_last_error'] = strval($msg);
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
		$GLOBALS['t118_lock'] = isset($GLOBALS['t118_lock']) ? $GLOBALS['t118_lock'] + 1 : 1;
		return true;
	}
}

if (!function_exists('getRole')) {
	function getRole($role)
	{
		return $role === 'vhost' ? 'site1' : false;
	}
}

if (!function_exists('modcall')) {
	function modcall($module, $func, $args = null)
	{
		$GLOBALS['t118_modcall'][] = array($module, $func, $args);
		return true;
	}
}

if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['t118_api_calls'][] = array($module, $method, $args);

		if ($module === 'utils' && $method === 'xmlencode') {
			return htmlspecialchars(strval($args[0]), ENT_QUOTES);
		}

		if ($module === 'nodes' && $method === 'getKangleInfo') {
			$GLOBALS['t118_kangle_calls'] = isset($GLOBALS['t118_kangle_calls'])
				? $GLOBALS['t118_kangle_calls'] + 1 : 1;
		}

		$key = $module . '::' . $method;

		if (isset($GLOBALS['t118_api_map']) && array_key_exists($key, $GLOBALS['t118_api_map'])) {
			return $GLOBALS['t118_api_map'][$key];
		}

		return false;
	}
}

if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$GLOBALS['t118_dao_calls'][] = array($module, $method, $args);
		$key = $module . '::' . $method;

		if (isset($GLOBALS['t118_dao_map']) && array_key_exists($key, $GLOBALS['t118_dao_map'])) {
			return $GLOBALS['t118_dao_map'][$key];
		}

		return false;
	}
}

if (!function_exists('ep_php_cli_binary')) {
	function ep_php_cli_binary()
	{
		return PHP_BINARY;
	}
}

if (!function_exists('is_win')) {
	function is_win()
	{
		return false;
	}
}

if (!function_exists('sys_info')) {
	function sys_info()
	{
		return array(
			'memTotal' => 100,
			'memUsed' => 10,
			'memRealUsed' => 10,
			'memCached' => 0,
			'diskPct' => 20,
		);
	}
}

if (!function_exists('ep_request_hostname')) {
	function ep_request_hostname()
	{
		return 'panel.test';
	}
}

if (!function_exists('ep_server_ip_for_display')) {
	function ep_server_ip_for_display()
	{
		return '127.0.0.1';
	}
}

if (!function_exists('ep_write_file_atomic')) {
	function ep_write_file_atomic($file, $content, $mode = 0600)
	{
		return @file_put_contents($file, $content) !== false;
	}
}

if (!defined('NEXPANEL_VERSION')) {
	define('NEXPANEL_VERSION', '9.9.9');
}
if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!defined('PHP_DEFAULT_VERSION')) {
	define('PHP_DEFAULT_VERSION', '74');
}
if (!defined('IIS_DEFAULT_VERSION')) {
	define('IIS_DEFAULT_VERSION', '74');
}

if (!class_exists('WhmCall')) {
	class WhmCall
	{
		public $params = array();

		public function __construct($a = '', $b = '', $c = 0)
		{
		}

		public function addParam($name, $value)
		{
			$this->params[$name] = $value;
		}
	}
}

class T118Product
{
	public function sell($name, $product_id, $arr)
	{
		$GLOBALS['t118_sell_calls'][] = array($name, $product_id, $arr);
		return isset($GLOBALS['t118_sell_ok']) ? $GLOBALS['t118_sell_ok'] : false;
	}
}

class T118Result
{
	private $data;

	public function __construct($data)
	{
		$this->data = $data;
	}

	public function get($k)
	{
		return array_key_exists($k, $this->data) ? $this->data[$k] : false;
	}
}

class T118WhmStub
{
	public function call($call, $timeout = 10)
	{
		$GLOBALS['t118_whm_calls'][] = $call;
		return isset($GLOBALS['t118_whm_return']) ? $GLOBALS['t118_whm_return'] : false;
	}
}

class T118DbStub
{
	public function used($name)
	{
		$GLOBALS['t118_db_used'][] = $name;
		return 7;
	}
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/vhostproduct.api.php';
require_once $web . '/framework/api/cron.api.php';
require_once $web . '/framework/lib/urlguard.php';

/* ── 1. VhostAPI：建站入参数组净化、脏产品行、配额与通知守卫 ──────── */
$vhost_src = (string) @file_get_contents($web . '/framework/api/vhost.api.php');
$m_addv = t118_extract_method($vhost_src, 'public function addVhost($params)');
$m_name = t118_extract_method($vhost_src, 'public function checkName($name, $checkExsit = true)');
$m_notice = t118_extract_method($vhost_src, 'public function noticeChange($node = \'localhost\', $name = null, $init = 0)');
$m_quota = t118_extract_method($vhost_src, 'public function getQuota($user)');

if ($m_addv !== '' && $m_name !== '' && $m_notice !== '' && $m_quota !== '') {
	eval('class T118VhostApiProbe { ' . $m_addv . ' ' . $m_name . ' ' . $m_notice . ' ' . $m_quota . ' }');
}

t118_check('VhostAPI 目标方法提取', class_exists('T118VhostApiProbe', false));

if (class_exists('T118VhostApiProbe', false)) {
	$vp = new T118VhostApiProbe();

	$GLOBALS['t118_api_calls'] = array();
	$GLOBALS['t118_dao_calls'] = array();
	$GLOBALS['t118_api_map'] = array();
	$GLOBALS['t118_dao_map'] = array();
	$GLOBALS['t118_last_error'] = '';
	t118_reset_warnings();
	$ret = $vp->addVhost('not-array');
	t118_check('addVhost 非数组入参直接失败且无告警',
		$ret === false && $GLOBALS['t118_last_error'] === '参数错误'
		&& count($GLOBALS['t118_api_calls']) === 0 && t118_no_warnings());

	/* 编辑模式全数组字段：入口净化后 trim 不再 TypeError，字段落为空串 */
	$GLOBALS['t118_api_map'] = array('product::newProduct' => new T118Product());
	$GLOBALS['t118_dao_map'] = array();
	$GLOBALS['t118_sell_calls'] = array();
	$GLOBALS['t118_sell_ok'] = true;
	$GLOBALS['t118_last_error'] = '';
	t118_reset_warnings();
	$ret = $vp->addVhost(array(
		'edit' => 1,
		'name' => array('x'),
		'uid' => array('u'),
		'passwd' => array('p'),
		'gid' => array('g'),
		'doc_root' => array('d'),
		'vhost_domains' => array('v'),
		'product_id' => array('p'),
		'product_name' => array('n'),
		'htaccess' => array('h'),
		'module' => array('m'),
		'speed_limit' => array('s'),
	));
	$call = isset($GLOBALS['t118_sell_calls'][0]) ? $GLOBALS['t118_sell_calls'][0] : null;
	t118_check('addVhost 数组字段净化后 trim/落库参数全为标量且无告警',
		$ret === true && count($GLOBALS['t118_sell_calls']) === 1
		&& is_array($call) && $call[0] === ''
		&& is_array($call[2]) && $call[2]['uid'] === ''
		&& $call[2]['gid'] === '' && $call[2]['doc_root'] === ''
		&& $call[2]['vhost_domains'] === '' && $call[2]['htaccess'] === ''
		&& $call[2]['module'] === '' && $call[2]['speed_limit'] === 0
		&& t118_no_warnings());

	/* 产品服务不可用：不再对 false 调用 sell() */
	$GLOBALS['t118_api_map'] = array('product::newProduct' => false);
	$GLOBALS['t118_dao_map'] = array();
	$GLOBALS['t118_sell_calls'] = array();
	$GLOBALS['t118_sell_ok'] = true;
	$GLOBALS['t118_last_error'] = '';
	t118_reset_warnings();
	$ret = $vp->addVhost(array('edit' => 1, 'name' => 'site'));
	t118_check('addVhost newProduct 返回 false 时安全失败不致命调用',
		$ret === false && $GLOBALS['t118_last_error'] === '产品服务不可用'
		&& count($GLOBALS['t118_sell_calls']) === 0 && t118_no_warnings());

	/* 脏产品行：字符串/数组字段不再下标告警 */
	$GLOBALS['t118_dao_map'] = array('product::getProductByName' => 'dirty-row');
	$GLOBALS['t118_api_map'] = array('product::newProduct' => new T118Product());
	$GLOBALS['t118_sell_calls'] = array();
	$GLOBALS['t118_sell_ok'] = true;
	$GLOBALS['t118_last_error'] = '';
	t118_reset_warnings();
	$ret = $vp->addVhost(array('edit' => 1, 'name' => 'site', 'product_name' => 'p1'));
	t118_check('addVhost 产品行非数组按产品未找到拒绝且无告警',
		$ret === false && $GLOBALS['t118_last_error'] === '产品没找到'
		&& count($GLOBALS['t118_sell_calls']) === 0 && t118_no_warnings());

	$GLOBALS['t118_dao_map'] = array('product::getProductByName' => array(
		'id' => array('bad'), 'subdir' => array('bad'), 'other' => array('x'),
	));
	$GLOBALS['t118_api_map'] = array('product::newProduct' => new T118Product());
	$GLOBALS['t118_sell_calls'] = array();
	$GLOBALS['t118_sell_ok'] = true;
	$GLOBALS['t118_last_error'] = '';
	t118_reset_warnings();
	$ret = $vp->addVhost(array('edit' => 1, 'name' => 'site', 'product_name' => 'p1'));
	$call = isset($GLOBALS['t118_sell_calls'][0]) ? $GLOBALS['t118_sell_calls'][0] : null;
	t118_check('addVhost 产品行数组字段归一为标量且无告警',
		$ret === true && is_array($call) && $call[1] === 0
		&& $call[2]['other'] === '' && $call[2]['subdir'] === ''
		&& t118_no_warnings());

	/* checkName 非标量入参 */
	$GLOBALS['t118_dao_map'] = array('vhost::getVhost' => false);
	t118_reset_warnings();
	t118_check('checkName 数组入参安全返回 false 且无告警',
		$vp->checkName(array('x')) === false && t118_no_warnings());
	t118_reset_warnings();
	t118_check('checkName 合法名称保持 true',
		$vp->checkName('site1') === true && t118_no_warnings());

	/* noticeChange 脏 module 字段 */
	$GLOBALS['t118_api_map'] = array('nodes::makeWhm' => new T118WhmStub());
	$GLOBALS['t118_dao_map'] = array('vhost::getVhost' => array('module' => array('bad')));
	$GLOBALS['t118_whm_return'] = true;
	$GLOBALS['t118_whm_calls'] = array();
	$GLOBALS['t118_modcall'] = array();
	t118_reset_warnings();
	$ret = $vp->noticeChange('localhost', 'site');
	t118_check('noticeChange 对数组 module 不触发 modcall 且无告警',
		$ret === true && count($GLOBALS['t118_modcall']) === 0 && t118_no_warnings());

	/* getQuota 脏用户行/配额字段 */
	$GLOBALS['t118_whm_return'] = new T118Result(array('quota_limit' => '10G', 'quota_used' => '1G'));
	$GLOBALS['t118_whm'] = new T118WhmStub();
	$GLOBALS['t118_db'] = new T118DbStub();
	$GLOBALS['t118_api_map'] = array(
		'nodes::makeWhm' => $GLOBALS['t118_whm'],
		'nodes::makeDbProduct' => $GLOBALS['t118_db'],
	);
	t118_reset_warnings();
	t118_check('getQuota 非数组用户安全返回 false 且无告警',
		$vp->getQuota(false) === false && t118_no_warnings());
	t118_reset_warnings();
	t118_check('getQuota 缺少站点名安全返回 false 且无告警',
		$vp->getQuota(array('name' => array('bad'))) === false && t118_no_warnings());

	$GLOBALS['t118_api_calls'] = array();
	$GLOBALS['t118_db_used'] = array();
	t118_reset_warnings();
	$q = $vp->getQuota(array(
		'name' => 'site', 'db_quota' => 1,
		'db_type' => array('bad'), 'db_name' => array('bad'),
	));
	$db_call = null;
	foreach ($GLOBALS['t118_api_calls'] as $c) {
		if ($c[0] === 'nodes' && $c[1] === 'makeDbProduct') {
			$db_call = $c;
		}
	}
	t118_check('getQuota 脏 db_type/db_name 标量化并复用配额结果',
		is_array($q) && $q['web_limit'] === '10G' && $q['web_used'] === '1G'
		&& $q['db_limit'] === 1 && $q['db_used'] === 7
		&& is_array($db_call) && $db_call[2][1] === ''
		&& $GLOBALS['t118_db_used'] === array('')
		&& t118_no_warnings());

	$GLOBALS['t118_api_calls'] = array();
	$GLOBALS['t118_whm_return'] = new T118Result(array('quota_limit' => array('bad'), 'quota_used' => '2G'));
	t118_reset_warnings();
	$q2 = $vp->getQuota(array('name' => 'site', 'db_quota' => array('bad')));
	$made_db = false;
	foreach ($GLOBALS['t118_api_calls'] as $c) {
		if ($c[0] === 'nodes' && $c[1] === 'makeDbProduct') {
			$made_db = true;
		}
	}
	t118_check('getQuota 数组配额字段按 0 处理且返回文本安全',
		is_array($q2) && $q2['web_limit'] === '' && $q2['web_used'] === '2G'
		&& !$made_db && t118_no_warnings());
}

/* ── 2. VhostproductAPI::add 数组入参守卫 ─────────────────────────── */
$vprod = new VhostproductAPI();

$GLOBALS['t118_dao_map'] = array();
$GLOBALS['t118_dao_calls'] = array();
$GLOBALS['t118_last_error'] = '';
t118_reset_warnings();
$ret = $vprod->add(array('product_name' => array('bad')));
t118_check('VhostproductAPI::add 数组产品名安全拒绝且无告警',
	$ret === false && $GLOBALS['t118_last_error'] === '产品名不能为空'
	&& count($GLOBALS['t118_dao_calls']) === 0 && t118_no_warnings());

$GLOBALS['t118_dao_map'] = array('product::getProductByName' => false, 'product::addProduct' => true);
$GLOBALS['t118_dao_calls'] = array();
$GLOBALS['t118_last_error'] = '';
t118_reset_warnings();
$ret = $vprod->add(array(
	'product_name' => 'p1', 'cdn' => '1',
	'speed_limit' => array('bad'), 'x' => array('y'),
));
$saved = null;
foreach ($GLOBALS['t118_dao_calls'] as $c) {
	if ($c[0] === 'product' && $c[1] === 'addProduct') {
		$saved = $c[2][0];
	}
}
t118_check('VhostproductAPI::add 数组字段净化为空串并保留 CDN 归一',
	$ret === true && is_array($saved)
	&& $saved['product_name'] === 'p1'
	&& $saved['subdir_flag'] === 1 && $saved['templete'] === 'html'
	&& $saved['db_quota'] === 0 && $saved['web_quota'] === 0
	&& $saved['speed_limit'] === '' && $saved['x'] === ''
	&& t118_no_warnings());

$GLOBALS['t118_dao_map'] = array('product::getProductByName' => array('id' => 1));
$GLOBALS['t118_last_error'] = '';
t118_reset_warnings();
$ret = $vprod->add(array('product_name' => 'dup'));
t118_check('VhostproductAPI::add 重名产品安全拒绝且无告警',
	$ret === false && $GLOBALS['t118_last_error'] === '产品名重复' && t118_no_warnings());

/* ── 3. ProductDAO::addProduct 数组 speed_limit 按 0 处理 ──────────── */
require_once $web . '/framework/dao.php';
require_once $web . '/framework/dao/product.dao.php';

class T118ProductDaoProbe extends ProductDAO
{
	public $captured = null;

	public function insert($arr, $cmd = 'INSERT')
	{
		$this->captured = $arr;
		return true;
	}

	public function update($arr, $where)
	{
		$this->captured = $arr;
		return true;
	}
}

$pdao = new T118ProductDaoProbe();
$pdao->captured = null;
t118_reset_warnings();
$ok = $pdao->addProduct(array('product_name' => 'p', 'speed_limit' => array('bad')));
t118_check('ProductDAO 数组 speed_limit 归零不变成 1024',
	$ok === true && is_array($pdao->captured) && $pdao->captured['speed_limit'] === 0
	&& t118_no_warnings());

$pdao->captured = null;
$ok2 = $pdao->addProduct(array('product_name' => 'p', 'speed_limit' => '2'));
t118_check('ProductDAO 标量 speed_limit 保持 *1024',
	$ok2 === true && $pdao->captured['speed_limit'] === 2048 && t118_no_warnings());

/* ── 4. CronAPI：脏站点行、路径穿越与脏 cron 行 ───────────────────── */
$cron_api = new CronAPI();
$cron_tmp = sys_get_temp_dir() . '/t118_cron_' . getmypid() . '_' . mt_rand(1000, 9999);
@mkdir($cron_tmp . '/cron.d', 0700, true);

$GLOBALS['t118_dao_map'] = array('vhost::getVhost' => array('name' => 'site'));
$GLOBALS['t118_api_map'] = array();
$GLOBALS['t118_last_error'] = '';
t118_reset_warnings();
$ret = $cron_api->add('site1', array('t' => '* * * * *', 'cmd' => 'https://93.184.216.34/x'));
t118_check('CronAPI::add 脏站点行缺 cron 字段按不支持处理且无未定义键告警',
	$ret === false && t118_warning_has('vhost not support cron')
	&& !t118_warning_has('Undefined'));

$GLOBALS['t118_api_calls'] = array();
t118_reset_warnings();
$ret = $cron_api->sync(array());
t118_check('CronAPI::sync 数组入参缺站点名安全失败且无告警',
	$ret === false && $GLOBALS['t118_last_error'] === '站点名非法，无法同步计划任务'
	&& t118_no_warnings());

$GLOBALS['t118_dao_map'] = array('vhost::getVhost' => array('name' => '../evil', 'doc_root' => $cron_tmp));
$GLOBALS['t118_last_error'] = '';
t118_reset_warnings();
$ret = $cron_api->sync('../evil');
t118_check('CronAPI::sync 非法站点名拒绝写入 cron.d 且无告警',
	$ret === false && $GLOBALS['t118_last_error'] === '站点名非法，无法写入计划任务文件'
	&& t118_no_warnings());
t118_check('CronAPI::sync 不会在 cron.d 外写出 ../evil 对应文件',
	!is_file($cron_tmp . '/cron_../evil.xml') && !is_file(dirname($cron_tmp) . '/evil.xml')
	&& !is_file($cron_tmp . '/cron.d/cron_../evil.xml'));

$GLOBALS['t118_dao_map'] = array(
	'vhost::getVhost' => array('name' => 'site1', 'doc_root' => $cron_tmp . '/docroot'),
	'cron::get' => array(
		'dirty-row',
		array('id' => 9),
		array(
			'id' => 1, 'cmd_type' => 0,
			'min' => '*', 'hour' => '*', 'day' => '*', 'month' => '*', 'mday' => '*',
			'cmd' => 'https://93.184.216.34/ok',
		),
	),
);
$GLOBALS['safe_dir'] = $cron_tmp . '/';
$GLOBALS['t118_api_map'] = array();
$GLOBALS['t118_last_error'] = '';
t118_reset_warnings();
$ret = $cron_api->sync('site1');
$cron_file = $cron_tmp . '/cron.d/cron_site1.xml';
$cron_content = (string) @file_get_contents($cron_file);
t118_check('CronAPI::sync 跳过非数组/缺字段脏行并写出合法 cron XML',
	$ret === true && strpos($cron_content, 'https://93.184.216.34/ok') !== false
	&& strpos($cron_content, "runas='site1'") !== false
	&& t118_no_warnings());

$GLOBALS['t118_dao_map'] = array();
$GLOBALS['t118_last_error'] = '';
t118_reset_warnings();
$ret = $cron_api->delAll('../evil');
t118_check('CronAPI::delAll 非法站点名拒绝定位计划任务文件',
	$ret === false && strpos($GLOBALS['t118_last_error'], '站点名非法') !== false
	&& t118_no_warnings());

@unlink($cron_file);
@rmdir($cron_tmp . '/cron.d');
@rmdir($cron_tmp);

/* ── 5. admin/control/flow.ctl.php::flowSort 只读释放锁 ───────────── */
if (!class_exists('flow')) {
	class flow
	{
		public static $rows = array();

		public function __construct($db = '')
		{
		}

		public function getAll($table, $t, $count)
		{
			return self::$rows;
		}
	}
}

$flow_src = (string) @file_get_contents($web . '/admin/control/flow.ctl.php');
$m_fsort = t118_extract_method($flow_src, 'public function flowSort()');

if ($m_fsort !== '') {
	eval('class T118FlowProbe { public $_tpl; public function __construct() { $this->_tpl = new T118Tpl(); } '
		. 'public function display($t) { return "TPL:" . $t; } ' . $m_fsort . ' }');
	flow::$rows = array(array('t' => '20261220', 'flow' => 10), 'dirty-row');
	$_REQUEST = array('t' => 'day', 'count' => '25');
	$GLOBALS['t118_lock'] = 0;
	t118_reset_warnings();
	$fp = new T118FlowProbe();
	$out = $fp->flowSort();
	t118_check('admin flowSort 先释放会话锁再读流量库并跳过脏行',
		$out === 'TPL:flow/sort.html' && $GLOBALS['t118_lock'] === 1
		&& $fp->_tpl->vars['date'] === '20261220'
		&& count($fp->_tpl->vars['flows']) === 1 && t118_no_warnings());
}
else {
	t118_check('admin flowSort 方法提取', false);
}

/* ── 6. 系统设置页与用户底部栏/改密表单锁释放 ─────────────────────── */
$setting_src = (string) @file_get_contents($web . '/admin/control/setting.ctl.php');
$m_sfrom = t118_extract_method($setting_src, 'public function setFrom()');
$m_sindex = t118_extract_method($setting_src, 'public function index()');
$m_sadd = t118_extract_method($setting_src, 'public function add()');

if ($m_sfrom !== '' && $m_sindex !== '' && $m_sadd !== '') {
	eval('class T118SettingProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T118Tpl(); }
		public function assign($k, $v = null) { $this->_tpl->assign($k, $v); return true; }
		public function fetch($t) { return $this->_tpl->fetch($t); }
		public function require_post() {}
		private function diskInfo($p) { return array(0, "-", "-"); }
		' . $m_sfrom . ' ' . $m_sindex . ' ' . $m_sadd . '
	}');
	$GLOBALS['t118_lock'] = 0;
	$GLOBALS['settingrule'] = array('g' => array('a' => array('label' => 'A')));
	$GLOBALS['setting_cfg'] = array('a' => '1');
	$_REQUEST = array('sub' => 'g');
	t118_reset_warnings();
	$sp = new T118SettingProbe();
	$ret_from = $sp->setFrom();
	$ret_idx = $sp->index();
	t118_check('SettingControl setFrom/index 只读页释放会话锁并正常渲染',
		$ret_from === 'TPL:setting/setFrom.html' && $ret_idx === 'TPL:setting/show.html'
		&& $GLOBALS['t118_lock'] === 2 && t118_no_warnings());

	$GLOBALS['t118_dao_map'] = array('setting::add' => true);
	$GLOBALS['t118_dao_calls'] = array();
	$GLOBALS['t118_lock'] = 0;
	$_REQUEST = array('name' => 'k', 'value' => 'v');
	t118_reset_warnings();
	$sp2 = new T118SettingProbe();
	$sp2->add();
	t118_check('SettingControl add 写库前释放会话锁并写入设置',
		$GLOBALS['t118_lock'] === 1 && count($GLOBALS['t118_dao_calls']) === 1
		&& $GLOBALS['t118_dao_calls'][0][0] === 'setting'
		&& $GLOBALS['t118_dao_calls'][0][1] === 'add' && t118_no_warnings());
}
else {
	t118_check('SettingControl 方法提取', false);
}

$sess_src = (string) @file_get_contents($web . '/vhost/control/session.ctl.php');
$m_foot2 = t118_extract_method($sess_src, 'public function foot2()');
$m_chpform = t118_extract_method($sess_src, 'public function changePasswordForm()');

if ($m_foot2 !== '' && $m_chpform !== '') {
	eval('class T118SessionPartsProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T118Tpl(); }
		public function assign($k, $v = null) { $this->_tpl->assign($k, $v); return true; }
		' . $m_foot2 . ' ' . $m_chpform . '
	}');
	$GLOBALS['t118_dao_map'] = array('setting::getAll' => array('a' => 'b'));
	$GLOBALS['t118_lock'] = 0;
	$_SESSION = array('quota' => array('site1' => array('db_limit' => 5)));
	t118_reset_warnings();
	$spx = new T118SessionPartsProbe();
	$ret_foot = $spx->foot2();
	$ret_chp = $spx->changePasswordForm();
	t118_check('vhost foot2/changePasswordForm 只读渲染前释放会话锁',
		$ret_foot === 'TPL:common/foot.html' && $ret_chp === 'TPL:changePassword.html'
		&& $GLOBALS['t118_lock'] === 2
		&& $spx->_tpl->vars['db_limit'] === 5
		&& $spx->_tpl->vars['setting'] === array('a' => 'b')
		&& t118_no_warnings());
}
else {
	t118_check('vhost session foot2/changePasswordForm 提取', false);
}

/* ── 7. admin/control/index.ctl.php：Kangle 信息 60 秒文件缓存 ─────── */
class T118KangleInfo
{
	public function get($k)
	{
		if ($k === 'version') {
			return '1.2.3';
		}
		if ($k === 'type') {
			return 'ep';
		}
		return false;
	}
}

$admin_idx_src = (string) @file_get_contents($web . '/admin/control/index.ctl.php');
$m_amain = t118_extract_method($admin_idx_src, 'public function main()');

if ($m_amain !== '') {
	eval('class T118AdminMainProbe {
		public $_tpl;
		public $displayed = "";
		public function __construct() { $this->_tpl = new T118Tpl(); }
		public function assign($k, $v = null) { $this->_tpl->assign($k, $v); return true; }
		public function display($t) { $this->displayed = $t; return "TPL:" . $t; }
		' . $m_amain . '
	}');
	$idx_tmp = sys_get_temp_dir() . '/t118_idx_' . getmypid() . '_' . mt_rand(1000, 9999);
	@mkdir($idx_tmp, 0700, true);
	$GLOBALS['safe_dir'] = $idx_tmp . '/';
	$GLOBALS['t118_dao_map'] = array(
		'vhost::isok' => array('integrity_check' => 'ok'),
		'vhost::countVhost' => 4,
		'manynode::get' => array(array('host' => 'h1', 'syncstatus' => 0), 'dirty'),
	);
	$GLOBALS['t118_api_map'] = array('nodes::getKangleInfo' => new T118KangleInfo());
	$_SESSION = array();
	$_REQUEST = array();

	$GLOBALS['t118_lock'] = 0;
	$GLOBALS['t118_kangle_calls'] = 0;
	t118_reset_warnings();
	$p1 = new T118AdminMainProbe();
	$p1->main();
	$cache_kfile = $idx_tmp . '/.ep-cache/kangle_info.cache';
	t118_check('admin 首页首次加载请求 Kangle 信息并写入 60 秒缓存',
		$GLOBALS['t118_lock'] === 1 && $GLOBALS['t118_kangle_calls'] === 1
		&& $p1->_tpl->vars['kangle_version'] === '1.2.3'
		&& $p1->_tpl->vars['kangle_type'] === 'ep'
		&& $p1->_tpl->vars['dbisok'] === 'ok'
		&& is_file($cache_kfile) && t118_no_warnings());

	$GLOBALS['t118_kangle_calls'] = 0;
	t118_reset_warnings();
	$p2 = new T118AdminMainProbe();
	$p2->main();
	t118_check('admin 首页缓存命中时不重复请求 WHM 且版本一致',
		$GLOBALS['t118_kangle_calls'] === 0
		&& $p2->_tpl->vars['kangle_version'] === '1.2.3'
		&& $p2->_tpl->vars['kangle_type'] === 'ep'
		&& t118_no_warnings());

	@file_put_contents($cache_kfile, 'not-json');
	$GLOBALS['t118_kangle_calls'] = 0;
	t118_reset_warnings();
	$p3 = new T118AdminMainProbe();
	$p3->main();
	t118_check('admin 首页 Kangle 缓存损坏时回退真实查询且无告警',
		$GLOBALS['t118_kangle_calls'] === 1
		&& $p3->_tpl->vars['kangle_version'] === '1.2.3'
		&& $p3->_tpl->vars['kangle_type'] === 'ep'
		&& t118_no_warnings());

	foreach ((array) @glob($idx_tmp . '/.ep-cache/*') as $f) {
		@unlink($f);
	}
	@rmdir($idx_tmp . '/.ep-cache');
	@rmdir($idx_tmp);
}
else {
	t118_check('admin main 方法提取', false);
}

restore_error_handler();
printf("\nPHP vhost_cron_setting_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
