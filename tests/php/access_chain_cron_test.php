<?php
/**
 * 访问控制链/定时任务/SSL 管理健壮性与低负载回归（安全 / 可靠性 / 低负载）。
 *
 * 1) protection.ctl.php：表存在性按字符串分别判断 BEGIN 与 !deny_referer，
 *    进页不再无条件重复 addTable(BEGIN)（内核回报「表名称重名」且每次白等
 *    WHM 往返）；建表失败明确提示；清空规则表失败不再继续删链谎报成功。
 * 2) banip.ctl.php：addTable() 返回严格 bool（原失败返回 HTML 字符串恒为真），
 *    建表失败在开关/批量导入前置报错；非法 status 返回参数错误。
 * 3) geoip.ctl.php：switchGeo 一次 listTable 校验两张表；addPreset 整批只
 *    ensureTable 一次（原 6 个大洲各拉一次完整表列表，最多 6 次多余 WHM 往返）。
 * 4) crontab.api.php：runDay/reloadNode 严格返回 bool，节点 XML 解析失败
 *    （null）与内核非 200 不再被当成成功，畸形节点配置按失败处理。
 * 5) capability.ctl.php：capabilityGet 与页面同口径校验 checkAccess，
 *    未开通产品不能直接请求负载/连接数据。
 * 6) ssl.ctl.php：ssl()/domainSsl() 对缺失站点行提前明确拒绝（避免空 uid
 *    进 posix_seteuid 抛 TypeError）；sslForm 忽略带路径的脏证书文件名；
 *    http2 状态归一为 0/1。
 * 7) certdeploy.ctl.php：certtask API 返回 false 时不再对 false 取下标。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (!defined('ACC_TEST_RUN')) {
	define('ACC_TEST_RUN', 1);
}

$GLOBALS['acc_api_override'] = null;
$GLOBALS['acc_dao_override'] = null;
$GLOBALS['acc_api_calls'] = array();
$GLOBALS['acc_dao_calls'] = array();
$GLOBALS['acc_role'] = 'tenant-a';
$GLOBALS['acc_access_ok'] = true;
$GLOBALS['acc_lock_count'] = 0;
$GLOBALS['acc_change_user'] = 0;
$GLOBALS['acc_change_super'] = 0;
$GLOBALS['acc_audit'] = array();
$GLOBALS['acc_vhost_user'] = array();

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
if (!function_exists('getRole')) {
	function getRole($role)
	{
		return $GLOBALS['acc_role'];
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
		if ($param === null || !is_scalar($param)) {
			return '';
		}
		$param = trim(strval($param));
		if (preg_match('/[\x00-\x1F\x7F]/', $param)) {
			return '';
		}
		if ($type === 'path' && strpos($param, '..') !== false) {
			return '';
		}
		return $param;
	}
}
if (!function_exists('ep_strip_html_chars')) {
	function ep_strip_html_chars($v)
	{
		return is_scalar($v) ? strval($v) : '';
	}
}
if (!function_exists('ep_cert_filename_valid')) {
	function ep_cert_filename_valid($name)
	{
		if (!is_string($name) || $name === '' || strlen($name) > 128) {
			return false;
		}
		if (strpos($name, '..') !== false) {
			return false;
		}
		return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) === 1;
	}
}
if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['acc_lock_count']++;
		return true;
	}
}
if (!function_exists('ep_vhost_user')) {
	function ep_vhost_user($vhost)
	{
		return $GLOBALS['acc_vhost_user'];
	}
}
if (!function_exists('change_to_user')) {
	function change_to_user($uid, $gid)
	{
		$GLOBALS['acc_change_user']++;
	}
}
if (!function_exists('change_to_super')) {
	function change_to_super()
	{
		$GLOBALS['acc_change_super']++;
	}
}
if (!function_exists('notice_cdn_changed')) {
	function notice_cdn_changed($vh = null)
	{
	}
}
if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
		$GLOBALS['acc_audit'][] = array($module, $action, $target, $result, $detail);
	}
}
if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['acc_api_calls'][] = $module . '.' . $method;
		if (is_callable($GLOBALS['acc_api_override'])) {
			$r = call_user_func($GLOBALS['acc_api_override'], $module, $method, $args);
			if ($r !== '__ACC_FALLBACK__') {
				return $r;
			}
		}
		if ($module === 'access' && $method === 'checkAccess') {
			return !empty($GLOBALS['acc_access_ok']) ? true : '您的空间不支持该功能，请联系管理员';
		}
		if ($module === 'vhost' && $method === 'updateVhostSyncseq') {
			return true;
		}
		if ($module === 'vhost' && $method === 'check_ssl') {
			return 0;
		}
		if ($module === 'vhost' && $method === 'noticeChange') {
			return true;
		}
		if ($module === 'geo' && $method === 'checkSource') {
			return array('available' => true, 'kernel' => true, 'chain' => true, 'data' => true, 'hint' => '', 'checked_at' => time());
		}
		if ($module === 'geo' && $method === 'hintText') {
			return '';
		}
		if ($module === 'nodes' && $method === 'makeWhm') {
			return new AccDummyWhm();
		}
		return false;
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$GLOBALS['acc_dao_calls'][] = $module . '.' . $method;
		if (is_callable($GLOBALS['acc_dao_override'])) {
			return call_user_func($GLOBALS['acc_dao_override'], $module, $method, $args);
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
if (!class_exists('API')) {
	class API
	{
		public function __construct()
		{
		}
	}
}
if (!class_exists('WhmCall')) {
	class WhmCall
	{
		public $params = array();
		private $package;
		private $callName;

		public function __construct($package, $callName)
		{
			$this->package = $package;
			$this->callName = $callName;
		}

		public function addParam($name, $value)
		{
			$this->params[$name] = $value;
		}

		public function getCallName()
		{
			return $this->callName;
		}
	}
}
if (!class_exists('AccTpl')) {
	class AccTpl
	{
		public $vars = array();

		public function assign($k, $v = null)
		{
			$this->vars[$k] = $v;
			return true;
		}

		public function fetch($t)
		{
			return 'TPL:' . $t;
		}
	}
}
if (!class_exists('AccDummyWhm')) {
	class AccDummyWhm
	{
		public function call($call, $tmo = 0)
		{
			return false;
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
		public static $addTableFailsFor = array();
		public static $emptyOk = true;
		public static $addChainOk = true;
		public static $delOk = true;
		public static $findChainReturn = false;
		public static $listChainReturn = false;
		public static $addedChains = array();

		public function __construct($vh = null, $access = 'request')
		{
			self::$calls[] = 'new:' . strval($vh) . ':' . strval($access);
		}

		public function listTable()
		{
			self::$calls[] = 'listTable';
			return self::$listTableReturn === null ? self::$tables : self::$listTableReturn;
		}

		public function addTable($table)
		{
			self::$calls[] = 'addTable:' . strval($table);
			if (in_array($table, self::$addTableFailsFor, true) || !self::$addTableOk) {
				return false;
			}
			self::$tables[] = $table;
			return true;
		}

		public function listChain($table, $detail = 1)
		{
			self::$calls[] = 'listChain:' . strval($table);
			return self::$listChainReturn;
		}

		public function findChain($table, $name)
		{
			self::$calls[] = 'findChain:' . strval($table) . ':' . strval($name);
			return self::$findChainReturn;
		}

		public function addChain($table, $arr, $models = null)
		{
			self::$calls[] = 'addChain:' . strval($table);
			self::$addedChains[] = array($table, $arr, $models);
			return self::$addChainOk;
		}

		public function delChainByName($table, $name)
		{
			self::$calls[] = 'delChainByName:' . strval($table) . ':' . strval($name);
			return self::$delOk;
		}

		public function delChain($table, $id)
		{
			self::$calls[] = 'delChain:' . strval($table) . ':' . strval($id);
			return self::$delOk;
		}

		public function emptyTable($table)
		{
			self::$calls[] = 'emptyTable:' . strval($table);
			return self::$emptyOk;
		}
	}
}

function acc_reset_access()
{
	Access::$tables = array();
	Access::$listTableReturn = null;
	Access::$calls = array();
	Access::$addTableOk = true;
	Access::$addTableFailsFor = array();
	Access::$emptyOk = true;
	Access::$addChainOk = true;
	Access::$delOk = true;
	Access::$findChainReturn = false;
	Access::$listChainReturn = false;
	Access::$addedChains = array();
}

function acc_access_count($prefix)
{
	$n = 0;
	foreach (Access::$calls as $c) {
		if (is_string($c) && strpos($c, $prefix) === 0) {
			$n++;
		}
	}
	return $n;
}

function acc_access_list($prefix)
{
	$out = array();
	foreach (Access::$calls as $c) {
		if (is_string($c) && strpos($c, $prefix) === 0) {
			$out[] = $c;
		}
	}
	return $out;
}

class AccExit extends Exception
{
}
function acc_probe_exit($msg = '')
{
	throw new AccExit(strval($msg));
}
function acc_capture_exit($obj, $method, $args = array())
{
	try {
		call_user_func_array(array($obj, $method), $args);
	}
	catch (AccExit $e) {
		return $e->getMessage();
	}
	return '__NO_EXIT__';
}

function acc_extract_method($src, $name)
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

function acc_invoke($obj, $method, $args = array())
{
	$m = new ReflectionMethod($obj, $method);
	if (PHP_VERSION_ID < 80100) {
		$m->setAccessible(true);
	}
	return $m->invokeArgs($obj, $args);
}

$pass = 0;
$fail = 0;
function acc_check($label, $actual, $expected = true)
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

require_once $web . '/vhost/control/banip.ctl.php';
require_once $web . '/vhost/control/geoip.ctl.php';
require_once $web . '/framework/api/crontab.api.php';

if (!defined('DENY_PATH_TABLE')) {
	define('DENY_PATH_TABLE', '!deny_referer');
}
if (!defined('BEGIN')) {
	define('BEGIN', 'BEGIN');
}

/* ── 1. 防盗链 protection.ctl.php（提取真实方法执行，exit 替换为可捕获异常） ── */
$psrc = (string) @file_get_contents($web . '/vhost/control/protection.ctl.php');
$pmethods = '';
foreach (array('addProtectionTableFrom', 'addProtectionTable', 'emptyAllSettin', 'startHotlinking', 'show_msg') as $m) {
	$body = acc_extract_method($psrc, $m);
	if ($body === null) {
		$body = 'function ' . $m . '() { return null; }';
	}
	$body = str_replace('exit(', 'acc_probe_exit(', $body);
	$body = str_replace('= ACTION;', "= 'table:!deny_referer';", $body);
	$pmethods .= 'public ' . $body . "\n";
}
eval('class AccProtectionProbe extends Control { ' . $pmethods . ' }');

function acc_new_protection()
{
	$p = new AccProtectionProbe();
	$p->_tpl = new AccTpl();
	return $p;
}

acc_reset_access();
Access::$listTableReturn = array(
	new SimpleXMLElement('<t>BEGIN</t>'),
	new SimpleXMLElement('<t>!deny_referer</t>'),
);
$p = acc_new_protection();
$ret = $p->addProtectionTableFrom();
acc_check('protection 表已存在时进页不再重复 addTable(BEGIN)',
	$ret === 'TPL:protection/add.html' && acc_access_count('addTable:') === 0);

acc_reset_access();
Access::$listTableReturn = array(new SimpleXMLElement('<t>BEGIN</t>'));
$p = acc_new_protection();
$ret = $p->addProtectionTableFrom();
$added = acc_access_list('addTable:');
acc_check('protection 仅缺目标表时只补建 !deny_referer（不再重名建 BEGIN）',
	$ret === 'TPL:protection/add.html'
	&& $added === array('addTable:!deny_referer'));

acc_reset_access();
Access::$listTableReturn = array();
$p = acc_new_protection();
$ret = $p->addProtectionTableFrom();
$added = acc_access_list('addTable:');
acc_check('protection 两表均缺失时按 BEGIN → !deny_referer 各建一次',
	$ret === 'TPL:protection/add.html'
	&& $added === array('addTable:BEGIN', 'addTable:!deny_referer'));

acc_reset_access();
Access::$listTableReturn = array();
Access::$addTableFailsFor = array('!deny_referer');
$p = acc_new_protection();
$ret = $p->addProtectionTableFrom();
acc_check('protection 建表失败返回错误页并停止后续 listChain',
	$ret === 'TPL:msg.html'
	&& isset($p->_tpl->vars['msg'])
	&& strpos(strval($p->_tpl->vars['msg']), '初始化防盗链规则表失败') !== false
	&& acc_access_count('listChain:') === 0);

acc_reset_access();
Access::$emptyOk = false;
$p = acc_new_protection();
$msg = acc_capture_exit($p, 'emptyAllSettin');
acc_check('protection emptyTable 失败中止并报错，不删除 BEGIN 挂载',
	$msg === '清空失败：规则表清空异常'
	&& acc_access_count('delChainByName:') === 0);

acc_reset_access();
$p = acc_new_protection();
$msg = acc_capture_exit($p, 'emptyAllSettin');
acc_check('protection 清空成功后卸下 BEGIN 并触发站点重载',
	$msg === '成功'
	&& acc_access_count('delChainByName:BEGIN:!deny_referer') === 1
	&& in_array('vhost.updateVhostSyncseq', $GLOBALS['acc_api_calls'], true));

acc_reset_access();
Access::$listTableReturn = array();
Access::$addTableFailsFor = array('!deny_referer');
$p = acc_new_protection();
$msg = acc_capture_exit($p, 'startHotlinking');
acc_check('protection startHotlinking 建表失败明确拒绝且不写链',
	$msg === '初始化防盗链规则表失败，请稍后重试'
	&& acc_access_count('addChain:') === 0);

acc_reset_access();
Access::$listTableReturn = array('BEGIN', '!deny_referer');
Access::$delOk = false;
$_REQUEST = array('status' => '0');
$p = acc_new_protection();
$msg = acc_capture_exit($p, 'startHotlinking');
acc_check('protection 关闭防盗链删链失败不谎报成功',
	$msg === '关闭防盗链失败：访问链删除异常');

acc_reset_access();
Access::$listTableReturn = array('BEGIN', '!deny_referer');
$_REQUEST = array('status' => '1');
$p = acc_new_protection();
$msg = acc_capture_exit($p, 'startHotlinking');
acc_check('protection 开启防盗链写入 BEGIN 挂载链并使站点重载',
	$msg === '成功'
	&& count(Access::$addedChains) === 1
	&& Access::$addedChains[0][0] === 'BEGIN'
	&& Access::$addedChains[0][1]['action'] === 'table:!deny_referer'
	&& Access::$addedChains[0][1]['name'] === '!deny_referer');

/* ── 2. 黑名单 banip.ctl.php ─────────────────────────────────────────── */
function acc_new_banip()
{
	$c = new BanipControl();
	$c->_tpl = new AccTpl();
	return $c;
}

acc_reset_access();
Access::$listTableReturn = array(new SimpleXMLElement('<t>!deny_vhost_ip</t>'), new SimpleXMLElement('<t>!deny_url</t>'));
$b = acc_new_banip();
$ret = $b->addTableFrom();
acc_check('banip 两表已存在时进页不再建表',
	$ret === 'TPL:banip/addFrom.html' && acc_access_count('addTable:') === 0);

acc_reset_access();
Access::$listTableReturn = array();
$b = acc_new_banip();
$ret = $b->addTableFrom();
acc_check('banip 两表缺失时各创建一次',
	$ret === 'TPL:banip/addFrom.html'
	&& acc_access_list('addTable:') === array('addTable:!deny_vhost_ip', 'addTable:!deny_url'));

acc_reset_access();
Access::$listTableReturn = array();
Access::$addTableOk = false;
$b = acc_new_banip();
$ret = $b->addTableFrom();
acc_check('banip 建表失败返回明确错误页且不继续读链',
	$ret === 'TPL:msg.html'
	&& isset($b->_tpl->vars['msg'])
	&& strpos(strval($b->_tpl->vars['msg']), '初始化 IP/URL 封禁规则表失败') !== false
	&& acc_access_count('listChain:') === 0);

acc_reset_access();
Access::$listTableReturn = array();
Access::$addTableOk = false;
$_REQUEST = array('status' => '1');
$b = acc_new_banip();
$ret = $b->switchIp();
acc_check('banip switchIp 建表失败阻止继续写链',
	$ret === 'TPL:msg.html'
	&& isset($b->_tpl->vars['msg'])
	&& strpos(strval($b->_tpl->vars['msg']), '开启IP封禁失败：规则表创建异常') !== false
	&& acc_access_count('addChain:') === 0);

acc_reset_access();
Access::$listTableReturn = array();
Access::$addTableOk = false;
$b = acc_new_banip();
$r = acc_invoke($b, 'addTable', array('!deny_vhost_ip'));
acc_check('banip addTable 失败返回严格 false（原返回 HTML 字符串恒真）', $r === false);

acc_reset_access();
Access::$listTableReturn = array(new SimpleXMLElement('<t>!deny_vhost_ip</t>'));
$b = acc_new_banip();
$r = acc_invoke($b, 'addTable', array('!deny_vhost_ip'));
acc_check('banip addTable 对 SimpleXMLElement 表名按字符串匹配成功',
	$r === true && acc_access_count('addTable:') === 0);

$bsrc = (string) @file_get_contents($web . '/vhost/control/banip.ctl.php');
acc_check('banip 开关非法 status 返回参数错误（不再默认成功）',
	substr_count($bsrc, "exit('参数错误');") === 2);
acc_check('banip 批量导入在建表失败时明确报错且不导入',
	strpos($bsrc, '创建规则表失败，未导入任何规则') !== false
	&& strpos($bsrc, 'if (!$this->addTable(DENY_BANIP_TABLE) || !$this->addTable(BEGIN))') !== false);

/* ── 3. 地区封禁 geoip.ctl.php ───────────────────────────────────────── */
$g = new GeoipControl();
$GLOBALS['acc_api_override'] = null;

acc_reset_access();
Access::$listTableReturn = array(new SimpleXMLElement('<t>!deny_geo</t>'), new SimpleXMLElement('<t>BEGIN</t>'));
$r = acc_invoke($g, 'ensureTables', array(array('!allow_geo', '!deny_geo')));
acc_check('geoip ensureTables 一次 listTable 校验多张表且只补缺失项',
	$r === true
	&& acc_access_count('listTable') === 1
	&& acc_access_list('addTable:') === array('addTable:!allow_geo'));

acc_reset_access();
Access::$listTableReturn = array('BEGIN');
$r = acc_invoke($g, 'ensureTables', array(array('!deny_geo', 'BEGIN')));
acc_check('geoip ensureTables 已存在表不重复创建', $r === true && acc_access_count('addTable:') === 1);

acc_reset_access();
Access::$listTableReturn = false;
$r = acc_invoke($g, 'ensureTables', array(array('!deny_geo', 'BEGIN')));
acc_check('geoip ensureTables 表列表读取失败直接失败', $r === false && acc_access_count('addTable:') === 0);

acc_reset_access();
Access::$listTableReturn = array();
Access::$addTableFailsFor = array('!allow_geo');
$r = acc_invoke($g, 'ensureTables', array(array('!allow_geo', '!deny_geo')));
acc_check('geoip ensureTables 建表失败立即中止不继续返回成功',
	$r === false && acc_access_list('addTable:') === array('addTable:!allow_geo'));

acc_reset_access();
Access::$listTableReturn = array('!deny_geo');
$r = acc_invoke($g, 'addRegionRule', array('!deny_geo', 'deny', array('欧洲'), '欧洲', true));
acc_check('geoip addRegionRule 批量就绪时不再重复 listTable',
	$r === true
	&& acc_access_count('listTable') === 0
	&& count(Access::$addedChains) === 1
	&& Access::$addedChains[0][1]['action'] === 'deny'
	&& Access::$addedChains[0][2]['acl_header'][0]['val'] === '^欧洲$');

acc_reset_access();
Access::$listTableReturn = array('!deny_geo');
$r = acc_invoke($g, 'addRegionRule', array('!deny_geo', 'deny', array('欧洲'), '欧洲'));
acc_check('geoip addRegionRule 单条写入仍确保表存在', $r === true && acc_access_count('listTable') === 1);

$gsrc = (string) @file_get_contents($web . '/vhost/control/geoip.ctl.php');
acc_check('geoip switchGeo 合并为一次 ensureTables 校验',
	strpos($gsrc, '$ok = $this->ensureTables(array($table, self::BEGIN));') !== false
	&& strpos($gsrc, '&& $this->ensureTable(self::BEGIN)') === false);

$preset = acc_extract_method($gsrc, 'addPreset');
acc_check('geoip addPreset 整批只确保一次封禁表并复用就绪标记',
	is_string($preset)
	&& strpos($preset, '$targets[] = $continent;') !== false
	&& strpos($preset, "if (!\$this->ensureTable(self::DENY_TABLE)) {") !== false
	&& strpos($preset, "addRegionRule(self::DENY_TABLE, 'deny', array(\$continent), \$continent, true)") !== false
	&& !preg_match('/addRegionRule\(self::DENY_TABLE, \'deny\', array\(\$continent\), \$continent\)/', $preset));

/* ── 4. 计划任务 crontab.api.php ─────────────────────────────────────── */
class AccFakeWhm
{
	public $calls = array();
	public $results = array();
	public $lastCall = null;

	public function call($whmCall, $tmo = 0)
	{
		$this->calls[] = $whmCall->getCallName();
		$this->lastCall = $whmCall;
		if (empty($this->results)) {
			return false;
		}
		$next = array_shift($this->results);
		return $next;
	}
}
class AccFakeCode
{
	private $code;

	public function __construct($code)
	{
		$this->code = $code;
	}

	public function getCode()
	{
		return $this->code;
	}
}

function acc_cron_run($nodes, $emitted)
{
	$GLOBALS['node_cfg'] = $nodes;
	$whm = new AccFakeWhm();
	$whm->results = $emitted;
	$GLOBALS['acc_cron_whm'] = $whm;
	$GLOBALS['acc_makewhm_calls'] = array();
	$GLOBALS['acc_api_override'] = function ($module, $method, $args) use ($whm) {
		if ($module === 'nodes' && $method === 'makeWhm2') {
			$GLOBALS['acc_makewhm_calls'][] = $args;
			return $whm;
		}
		return '__ACC_FALLBACK__';
	};
	$api = new CrontabAPI();
	$ret = $api->runDay();
	$GLOBALS['acc_api_override'] = null;
	return array($ret, $whm, $GLOBALS['acc_makewhm_calls']);
}

$good = array(
	'localhost' => array('host' => 'localhost', 'port' => '3311', 'user' => 'admin', 'passwd' => 'p1'),
	'n2' => array('host' => '10.0.0.2', 'port' => 3311, 'user' => 'u2', 'passwd' => 'p2'),
);
list($r, $whm, $mkcalls) = acc_cron_run($good, array(new AccFakeCode(200), new AccFakeCode(200)));
acc_check('cron runDay 全部节点 200 返回 true 并逐节点 reload_all_vh',
	$r === true
	&& count($mkcalls) === 2
	&& $mkcalls[0][0] === 'localhost'
	&& $mkcalls[1][0] === '10.0.0.2'
	&& $whm->calls === array('reload_all_vh', 'reload_all_vh'));

list($r) = acc_cron_run(array('localhost' => $good['localhost']), array(false));
acc_check('cron runDay 节点连接失败返回 false', $r === false);

list($r) = acc_cron_run(array('localhost' => $good['localhost']), array(null));
acc_check('cron runDay 节点 XML 解析失败（null）不再当成功', $r === false);

list($r) = acc_cron_run(array('localhost' => $good['localhost']), array(new AccFakeCode(500)));
acc_check('cron runDay 内核返回非 200 视为失败', $r === false);

$mixed = array(
	'ok' => $good['localhost'],
	'bad' => array('host' => '10.0.0.3', 'port' => '3311', 'user' => 'u', 'passwd' => 'p'),
);
list($r, $whm) = acc_cron_run($mixed, array(new AccFakeCode(500), new AccFakeCode(200)));
acc_check('cron runDay 单节点失败不中断其余节点且整体返回 false',
	$r === false && count($whm->calls) === 2);

$malformed = array(
	'bad_host' => array('host' => 'evil host;id', 'port' => '3311', 'user' => 'u', 'passwd' => 'p'),
	'no_port' => array('host' => '10.0.0.4', 'user' => 'u', 'passwd' => 'p'),
	'not_array' => 'oops',
);
list($r, $whm, $mkcalls) = acc_cron_run($malformed, array());
acc_check('cron runDay 畸形节点配置按失败处理且不发起 WHM 连接',
	$r === false && count($mkcalls) === 0 && count($whm->calls) === 0);

list($r) = acc_cron_run(array(), array());
acc_check('cron runDay 无节点配置返回 true', $r === true);

/* ── 5. 能力查询能力校验 capability.ctl.php ─────────────────────────── */
$capsrc = (string) @file_get_contents($web . '/vhost/control/capability.ctl.php');
$capbody = acc_extract_method($capsrc, 'capabilityGet');
if ($capbody === null) {
	$capbody = 'function capabilityGet() { return null; }';
}
$capbody = str_replace('exit(', 'acc_probe_exit(', $capbody);
$capbody = str_replace('header(', 'acc_probe_header(', $capbody);
function acc_probe_header($header)
{
}
eval('class AccCapabilityProbe { public $whm; public ' . $capbody . ' }');

class AccCapResult
{
	public $data = array();

	public function getCode()
	{
		return 200;
	}

	public function get($name, $index = 0)
	{
		return isset($this->data[$name]) ? $this->data[$name] : false;
	}
}

$GLOBALS['acc_access_ok'] = false;
$GLOBALS['acc_lock_count'] = 0;
$cap = new AccCapabilityProbe();
$cap->whm = new AccFakeWhm();
$msg = acc_capture_exit($cap, 'capabilityGet');
$j = json_decode($msg, true);
acc_check('capabilityGet 未开通产品返回 403 JSON 且不释放锁/不调用 WHM',
	is_array($j) && $j['error'] === 1 && $j['code'] === 403
	&& $GLOBALS['acc_lock_count'] === 0
	&& count($cap->whm->calls) === 0);

$GLOBALS['acc_access_ok'] = true;
$GLOBALS['acc_lock_count'] = 0;
$cap = new AccCapabilityProbe();
$cap->whm = new AccFakeWhm();
$res = new AccCapResult();
$res->data = array('speed' => '42', 'connect' => '7');
$cap->whm->results = array($res);
$msg = acc_capture_exit($cap, 'capabilityGet');
$j = json_decode($msg, true);
acc_check('capabilityGet 有权限时返回负载/连接数并携带当前站点',
	is_array($j) && $j['speed'] === 42 && $j['connect'] === 7
	&& $GLOBALS['acc_lock_count'] === 1
	&& count($cap->whm->calls) === 1
	&& $cap->whm->lastCall->params['vh'] === 'tenant-a');

/* ── 6. SSL 控制器 ssl.ctl.php ───────────────────────────────────────── */
$sslsrc = (string) @file_get_contents($web . '/vhost/control/ssl.ctl.php');
$sslmethods = '';
foreach (array('sslForm', 'ssl', 'domainSsl', 'http2') as $m) {
	$body = acc_extract_method($sslsrc, $m);
	if ($body === null) {
		$body = 'function ' . $m . '() { return null; }';
	}
	$body = str_replace('exit(', 'acc_probe_exit(', $body);
	$sslmethods .= 'public ' . $body . "\n";
}
eval('class AccSslProbe extends Control { public $access; public function require_post() {} public function check_cert($c, $k) { return true; } ' . $sslmethods . ' }');

function acc_new_ssl_probe()
{
	$p = new AccSslProbe();
	$p->_tpl = new AccTpl();
	$p->access = new Access('tenant-a');
	return $p;
}

$GLOBALS['acc_vhost_user'] = array();
$GLOBALS['acc_change_user'] = 0;
$_REQUEST = array();
$p = acc_new_ssl_probe();
$msg = acc_capture_exit($p, 'ssl');
acc_check('ssl 站点行缺失时明确拒绝且不降权',
	strpos($msg, '站点信息读取失败') !== false && $GLOBALS['acc_change_user'] === 0);

$_POST = array('domain' => 'demo.example.com');
$GLOBALS['acc_vhost_user'] = array();
$GLOBALS['acc_change_user'] = 0;
$GLOBALS['acc_dao_calls'] = array();
$GLOBALS['acc_dao_override'] = function ($module, $method, $args) {
	if ($module === 'vhostinfo' && $method === 'getInfo') {
		return array(array('name' => 'demo.example.com', 'value' => 'server://1.2.3.4:80'));
	}
	return false;
};
$p = acc_new_ssl_probe();
$msg = acc_capture_exit($p, 'domainSsl');
acc_check('domainSsl 站点行缺失在写库/降权前拒绝',
	strpos($msg, '站点信息读取失败') !== false
	&& $GLOBALS['acc_change_user'] === 0
	&& !in_array('vhost.updateInfo', $GLOBALS['acc_dao_calls'], true));
$GLOBALS['acc_dao_override'] = null;

$GLOBALS['acc_vhost_user'] = array('uid' => 1, 'gid' => 1);
$GLOBALS['acc_last_vhost_update'] = null;
$GLOBALS['acc_dao_override'] = function ($module, $method, $args) {
	if ($module === 'vhost' && $method === 'updateVhost') {
		$GLOBALS['acc_last_vhost_update'] = $args;
		return true;
	}
	return false;
};
$_REQUEST = array('status' => '2');
$p = acc_new_ssl_probe();
$msg = acc_capture_exit($p, 'http2');
acc_check('http2 非 1 状态归一为 0 后写库',
	$msg === '成功'
	&& is_array($GLOBALS['acc_last_vhost_update'])
	&& $GLOBALS['acc_last_vhost_update'][1] === array('http2' => 0));
$_REQUEST = array('status' => '1');
$p = acc_new_ssl_probe();
$msg = acc_capture_exit($p, 'http2');
acc_check('http2 状态 1 保持 1',
	$msg === '成功'
	&& $GLOBALS['acc_last_vhost_update'][1] === array('http2' => 1));
$GLOBALS['acc_dao_override'] = null;

$ssl_tmp = sys_get_temp_dir() . '/acc_ssl_' . getmypid() . '_' . mt_rand(1000, 9999);
@mkdir($ssl_tmp . '/site', 0700, true);
file_put_contents($ssl_tmp . '/secret.crt', 'SECRET-OUTSIDE');
file_put_contents($ssl_tmp . '/site/ok.crt', 'OKCERT');

$GLOBALS['acc_vhost_user'] = array(
	'port' => '80s', 'doc_root' => $ssl_tmp . '/site', 'uid' => 1000, 'gid' => 1000,
	'certificate' => '../secret.crt', 'certificate_key' => '', 'http2' => 0,
);
$GLOBALS['acc_change_user'] = 0;
$GLOBALS['acc_change_super'] = 0;
$p = acc_new_ssl_probe();
$ret = $p->sslForm();
acc_check('sslForm 拒绝读取越界的脏证书文件名（证书字段保持为空）',
	$ret === 'TPL:ssl.html'
	&& isset($p->_tpl->vars['certificate'])
	&& $p->_tpl->vars['certificate'] === '');

$GLOBALS['acc_vhost_user']['certificate'] = 'ok.crt';
$p = acc_new_ssl_probe();
$p->sslForm();
acc_check('sslForm 正常证书文件可读取且先降权再恢复',
	isset($p->_tpl->vars['certificate'])
	&& $p->_tpl->vars['certificate'] === 'OKCERT'
	&& $GLOBALS['acc_change_user'] > 0
	&& $GLOBALS['acc_change_super'] > 0);

@unlink($ssl_tmp . '/secret.crt');
@unlink($ssl_tmp . '/site/ok.crt');
@rmdir($ssl_tmp . '/site');
@rmdir($ssl_tmp);

/* ── 7. 证书分发 certdeploy.ctl.php ──────────────────────────────────── */
$cdsrc = (string) @file_get_contents($web . '/admin/control/certdeploy.ctl.php');
acc_check('certdeploy 归一 certtask 失败返回值，避免对 false 取下标',
	strpos($cdsrc, 'private function normalizeResult($ret, $defaults)') !== false
	&& strpos($cdsrc, 'if (!is_array($ret)) {') !== false
	&& strpos($cdsrc, "\$this->normalizeResult(apicall('certtask', 'listTasks'") !== false
	&& strpos($cdsrc, "\$this->normalizeResult(apicall('certtask', 'taskDetail'") !== false
	&& strpos($cdsrc, "\$this->normalizeResult(apicall('certtask', 'manualRetry'") !== false);

/* ── 8. CDN 规则删除 ID 归一与防盗链源码接线 ─────────────────────────── */
$hcsrc = (string) @file_get_contents($web . '/admin/control/hostcdn.ctl.php');
acc_check('hostcdn delHostcdn 删除 ID 转整数后再下发 WHM',
	strpos($hcsrc, '$id = intval(ep_request_str(\'id\'));') !== false
	&& strpos($hcsrc, '$id < 0 || !$access->delChain(CDN_TABLE, $id)') !== false);

$pfrom = acc_extract_method($psrc, 'addProtectionTableFrom');
acc_check('protection 进页方法不再无条件 addTable(BEGIN)',
	is_string($pfrom)
	&& strpos($pfrom, '$access->addTable(') === false
	&& strpos($pfrom, 'if (!$this->addProtectionTable())') !== false);

printf("\nPHP access_chain_cron_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
