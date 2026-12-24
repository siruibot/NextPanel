<?php
/**
 * 第 104 轮：域名/SSI/证书台账脏行防护、SSL 域名边界、只读页会话锁释放与改库密/HTTP3/HSTS 输入收敛回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t104_check($label, $actual, $expected = true)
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

$GLOBALS['t104_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t104_warnings'][] = $errstr;
	return true;
});

function t104_reset_warnings()
{
	$GLOBALS['t104_warnings'] = array();
}

function t104_no_warnings()
{
	return count($GLOBALS['t104_warnings']) === 0;
}

function t104_extract_block($src, $needle)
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

class T104ExitException extends Exception
{
}

function t104_exit($msg = '')
{
	throw new T104ExitException(strval($msg));
}

function t104_run($fn)
{
	try {
		$fn();
		return array('exit' => null, 'error' => null);
	}
	catch (T104ExitException $e) {
		return array('exit' => $e->getMessage(), 'error' => null);
	}
	catch (Throwable $e) {
		return array('exit' => null, 'error' => get_class($e) . ':' . $e->getMessage());
	}
}

class T104Tpl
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

class T104Stmt
{
	public $sql;
	public $params = array();
	private $rows;

	public function __construct($sql, $rows)
	{
		$this->sql = $sql;
		$this->rows = $rows;
	}

	public function execute($params = null)
	{
		$this->params = is_array($params) ? $params : array();
		$GLOBALS['t104_pdo']->executed[] = array('sql' => $this->sql, 'params' => $this->params);
		return true;
	}

	public function fetchAll($mode = null)
	{
		return $this->rows;
	}

	public function fetch($mode = null)
	{
		return count($this->rows) > 0 ? $this->rows[0] : false;
	}
}

class T104Pdo
{
	public $existing = array();
	public $executed = array();
	public $prepares = array();

	public function prepare($sql, $options = array())
	{
		$this->prepares[] = $sql;
		$rows = stripos(ltrim($sql), 'SELECT') === 0 ? $this->existing : array();
		return new T104Stmt($sql, $rows);
	}
}

class T104Db
{
	public static $calls = array();

	public function password($db, $passwd)
	{
		self::$calls[] = array($db, $passwd);
		return true;
	}
}

if (!function_exists('needRole')) {
	function needRole($role = '')
	{
	}
}

function getRole($role = '')
{
	return $role === 'vhost' ? 'tenant1' : '';
}

if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['t104_lock_count'] = isset($GLOBALS['t104_lock_count']) ? $GLOBALS['t104_lock_count'] + 1 : 1;
		return true;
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

		if ($type === 'word') {
			return preg_match('/^[A-Za-z0-9_]+$/', $param) ? $param : '';
		}

		return preg_match('/[\x00-\x1F\x7F]/', $param) ? '' : $param;
	}
}

if (!function_exists('ep_cert_filename_valid')) {
	function ep_cert_filename_valid($name)
	{
		if (!is_string($name) || $name === '' || strlen($name) > 128) {
			return false;
		}

		if ($name[0] === '.') {
			return false;
		}

		if (preg_match('/[\s\x00-\x1F\x7F"\'\\\\\/;]/', $name)) {
			return false;
		}

		return strpos($name, '..') === false;
	}
}

if (!function_exists('change_to_user')) {
	function change_to_user($uid, $gid)
	{
		$GLOBALS['t104_change_user_calls'][] = array($uid, $gid);
	}
}

if (!function_exists('change_to_super')) {
	function change_to_super()
	{
		$GLOBALS['t104_change_super_calls'] = isset($GLOBALS['t104_change_super_calls']) ? $GLOBALS['t104_change_super_calls'] + 1 : 1;
	}
}

function ep_login_guard_check($scope)
{
	return 0;
}

function ep_login_guard_fail($scope)
{
}

function ep_login_guard_clear($scope)
{
}

function audit($mod, $action, $target, $result, $extra = array())
{
}

function ep_vhost_user($vhost)
{
	return $GLOBALS['t104_vhost_user'];
}

$GLOBALS['t104_vhost_user'] = array();
$GLOBALS['t104_cname_host'] = '*.example.com';
$GLOBALS['t104_domain_rows'] = array();
$GLOBALS['t104_maps'] = array();
$GLOBALS['t104_vhost_row'] = array();
$GLOBALS['t104_info_rows'] = array();
$GLOBALS['t104_pdo'] = null;
$GLOBALS['t104_db'] = false;
$GLOBALS['t104_http3_supported'] = true;
$GLOBALS['t104_set_status_calls'] = array();
$GLOBALS['t104_cert_files'] = array();

function daocall($mod, $func, $args = array())
{
	if ($mod === 'setting' && $func === 'get') {
		$key = isset($args[0]) ? $args[0] : '';
		if ($key === 'cname_host') {
			return $GLOBALS['t104_cname_host'];
		}
		return false;
	}

	if ($mod === 'vhostinfo' && $func === 'getDomainCount') {
		return count(array_filter((array) $GLOBALS['t104_domain_rows'], 'is_array'));
	}

	if ($mod === 'vhostinfo' && $func === 'getDomainPage') {
		return $GLOBALS['t104_domain_rows'];
	}

	if ($mod === 'vhostinfo' && $func === 'getMap') {
		return $GLOBALS['t104_maps'];
	}

	if ($mod === 'vhostinfo' && $func === 'getInfo') {
		return $GLOBALS['t104_info_rows'];
	}

	if ($mod === 'vhost' && $func === 'getVhost') {
		return $GLOBALS['t104_vhost_row'];
	}

	return false;
}

function apicall($mod, $func, $args = array())
{
	if ($mod === 'nodes' && $func === 'makeDbProduct') {
		return $GLOBALS['t104_db'];
	}

	if ($mod === 'http3' && $func === 'supportsHttp3') {
		return $GLOBALS['t104_http3_supported'];
	}

	if ($mod === 'http3' && $func === 'setStatus') {
		$GLOBALS['t104_set_status_calls'][] = $args;
		return true;
	}

	if ($mod === 'vhost' && $func === 'checkPassword') {
		return true;
	}

	if ($mod === 'certinfo' && $func === 'readFile') {
		$name = isset($args[1]) ? strval($args[1]) : '';
		$GLOBALS['t104_cert_files'][] = $name;
		return $name === '' ? '' : 'PEM:' . $name;
	}

	if ($mod === 'certinfo' && $func === 'parse') {
		$pem = isset($args[0]) ? strval($args[0]) : '';
		$domain = isset($args[1]) && is_scalar($args[1]) ? strval($args[1]) : 'vh.example.com';
		if ($pem === '') {
			return false;
		}
		return array(
			'brand' => 'BrandX',
			'sans' => array($domain),
			'san_text' => $domain,
			'subject_cn' => $domain,
			'not_before' => 100,
			'not_after' => 200,
		);
	}

	return false;
}

if (!defined('SSI_MAP')) {
	define('SSI_MAP', '1,ssi,*');
}

/* ── 1. vhost/control/domain.ctl.php::show ──────────────────────── */
$domain_src = (string) @file_get_contents($web . '/vhost/control/domain.ctl.php');
$m_show = t104_extract_block($domain_src, 'public function show()');

if ($m_show !== '') {
	eval('class T104DomainProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T104Tpl(); }
		public function fetch($tpl) { return "TPL:" . $tpl; }
		' . $m_show . '
	}');
}

t104_reset_warnings();
$GLOBALS['t104_vhost_user'] = array('name' => 'tenant1', 'cdn' => 0, 'port' => '80s', 'subdir_flag' => 0, 'subdir' => '/');
$GLOBALS['t104_domain_rows'] = array(
	array('name' => 'good.example.com', 'value' => '/'),
	'dirty-row',
	array('name' => 'novalue.example.com'),
	array('name' => 'second.example.com', 'value' => '/sub'),
);
$dp = new T104DomainProbe();
$r = t104_run(function () use ($dp) { $dp->show(); });
$list = isset($dp->_tpl->vars['list']) ? $dp->_tpl->vars['list'] : array();
t104_check('域名页普通站点跳过非数组脏行并保留有效行',
	$r['error'] === null && t104_no_warnings()
	&& count($list) === 3
	&& $list[0]['name'] === 'good.example.com' && $list[0]['id'] === 0
	&& $list[2]['name'] === 'second.example.com' && $list[2]['id'] === 2
	&& $dp->_tpl->vars['ssl'] === 1);

t104_reset_warnings();
$GLOBALS['t104_vhost_user'] = array('name' => 'tenant1', 'cdn' => 1, 'port' => '80', 'subdir_flag' => 1);
$GLOBALS['t104_domain_rows'] = array(
	array('name' => 'c.example.com', 'value' => 'server://nodes=1.2.3.4:80:0:1'),
	'dirty-row',
	array('name' => 'novalue'),
	array('name' => 'arrvalue', 'value' => array('bad')),
	array('name' => 'c2.example.com', 'value' => 'server://nodes=5.6.7.8:443s:0:1'),
);
$dp = new T104DomainProbe();
$r = t104_run(function () use ($dp) { $dp->show(); });
$list = isset($dp->_tpl->vars['list']) ? $dp->_tpl->vars['list'] : array();
t104_check('域名页 CDN 站点跳过脏行/非标量 value 并正常解析回源串',
	$r['error'] === null && t104_no_warnings()
	&& count($list) === 4
	&& $list[0]['value'] === '1.2.3.4'
	&& $list[1]['value'] === ''
	&& $list[2]['value'] === ''
	&& $list[3]['value'] === '5.6.7.8');

t104_reset_warnings();
$GLOBALS['t104_domain_rows'] = array('only-dirty', 123, false);
$dp = new T104DomainProbe();
$r = t104_run(function () use ($dp) { $dp->show(); });
t104_check('域名页全部脏行时列表为空且 sum=0',
	$r['error'] === null && t104_no_warnings()
	&& $dp->_tpl->vars['list'] === array() && $dp->_tpl->vars['sum'] === 0);

/* ── 2. vhost/control/ssi.ctl.php::show ─────────────────────────── */
$ssi_src = (string) @file_get_contents($web . '/vhost/control/ssi.ctl.php');
$m_ssi = t104_extract_block($ssi_src, 'public function show()');

if ($m_ssi !== '') {
	eval('class T104SsiProbe {
		public $_tpl;
		public function __construct() { $this->_tpl = new T104Tpl(); }
		' . $m_ssi . '
	}');
}

t104_reset_warnings();
$GLOBALS['t104_maps'] = array(
	array('name' => '1,foo', 'id' => '7'),
	array('name' => '0,bar', 'id' => 8),
	'dirty-row',
	array('id' => 9),
	array('name' => array('bad'), 'id' => 10),
	array('name' => '', 'id' => 11),
	array('name' => '0,noid'),
);
$sp = new T104SsiProbe();
$r = t104_run(function () use ($sp) { $sp->show(); });
$fm = isset($sp->_tpl->vars['file_map']) ? $sp->_tpl->vars['file_map'] : array();
$pm = isset($sp->_tpl->vars['path_map']) ? $sp->_tpl->vars['path_map'] : array();
t104_check('SSI 列表跳过脏行/缺 name 行并归一 id 为整数',
	$r['error'] === null && t104_no_warnings()
	&& count($fm) === 1 && $fm[0]['id'] === 7 && $fm[0]['rawname'] === 'foo'
	&& count($pm) === 2 && $pm[0]['id'] === 8 && $pm[0]['rawname'] === 'bar'
	&& $pm[1]['id'] === 0 && $pm[1]['rawname'] === 'noid');

t104_reset_warnings();
$GLOBALS['t104_maps'] = false;
$sp = new T104SsiProbe();
$r = t104_run(function () use ($sp) { $sp->show(); });
t104_check('SSI 查询失败返回 false 时列表降级为空数组',
	$r['error'] === null && t104_no_warnings()
	&& $sp->_tpl->vars['file_map'] === array() && $sp->_tpl->vars['path_map'] === array());

/* ── 3. vhost/control/certledger.ctl.php::syncLiveCerts ─────────── */
$cert_src = (string) @file_get_contents($web . '/vhost/control/certledger.ctl.php');
$m_sync = t104_extract_block($cert_src, 'private function syncLiveCerts(');

if ($m_sync !== '') {
	$m_sync = str_replace('private function syncLiveCerts(', 'public function syncLiveCerts(', $m_sync);
	eval('class T104CertProbe {
		const TABLE = "cert_ledger";
		public function pdo() { return $GLOBALS["t104_pdo"]; }
		' . $m_sync . '
	}');
}

t104_reset_warnings();
$GLOBALS['t104_pdo'] = new T104Pdo();
$GLOBALS['t104_change_user_calls'] = array();
$GLOBALS['t104_cert_files'] = array();
$GLOBALS['t104_vhost_row'] = array(
	'doc_root' => '/srv/site',
	'uid' => array('bad'),
	'gid' => '1001',
	'certificate' => array('bad'),
);
$GLOBALS['t104_info_rows'] = array(
	'dirty-row',
	array('type' => 0, 'name' => 'a.example.com', 'value' => array('bad')),
	array('type' => array(0), 'name' => 'b.example.com', 'value' => 'server://x;b.crt|b.key'),
	array('name' => 'c.example.com', 'value' => 'server://x;c.crt|c.key'),
	array('type' => 0, 'name' => 'd.example.com', 'value' => 'server://x;d.crt|d.key'),
);
$cp = new T104CertProbe();
$r = t104_run(function () use ($cp) { $cp->syncLiveCerts('vh1'); });
$inserts = array();
foreach ($GLOBALS['t104_pdo']->executed as $ex) {
	if (stripos(ltrim($ex['sql']), 'INSERT') === 0) {
		$inserts[] = $ex['params'];
	}
}
t104_check('证书台账同步跳过脏 vhostinfo 行并归一 uid/gid',
	$r['error'] === null && t104_no_warnings()
	&& count($inserts) === 1
	&& $inserts[0][':domain'] === 'd.example.com'
	&& $inserts[0][':cert_file'] === 'd.crt'
	&& count($GLOBALS['t104_change_user_calls']) === 1
	&& $GLOBALS['t104_change_user_calls'][0] === array(0, 1001));

/* ── 4. vhost/control/session.ctl.php::changeDbPassword ─────────── */
$session_src = (string) @file_get_contents($web . '/vhost/control/session.ctl.php');
$m_reauth = t104_extract_block($session_src, 'private function requireCurrentPassword()');
$m_dbpass = t104_extract_block($session_src, 'public function changeDbPassword()');

if ($m_reauth !== '' && $m_dbpass !== '') {
	$m_reauth = str_replace('private function requireCurrentPassword(', 'public function requireCurrentPassword(', $m_reauth);
	$m_dbpass = str_replace('exit(', 't104_exit(', $m_dbpass);
	eval('class T104SessionProbe {
		public function require_post() {}
		' . $m_reauth . '
		' . $m_dbpass . '
	}');
}

function t104_dbpass_run($vhost_row, $db, $req)
{
	$_SESSION = array();
	$_REQUEST = $req;
	$GLOBALS['t104_vhost_row'] = $vhost_row;
	$GLOBALS['t104_db'] = $db;
	$p = new T104SessionProbe();
	return t104_run(function () use ($p) { $p->changeDbPassword(); });
}

t104_reset_warnings();
T104Db::$calls = array();
$r = t104_dbpass_run(array('db_quota' => 1, 'db_type' => array('bad'), 'db_name' => 'db'), new T104Db(), array('passwd' => 'newpass', 'oldpasswd' => 'right'));
t104_check('改库密对非标量 db_type 归一为空并拒绝（不再数组转字符串告警）',
	$r['exit'] === '数据库配置缺失，请联系管理员' && $r['error'] === null
	&& count(T104Db::$calls) === 0 && t104_no_warnings());

$r = t104_dbpass_run(array('db_quota' => 1, 'db_type' => 'mysql', 'db_name' => array('x')), new T104Db(), array('passwd' => 'newpass', 'oldpasswd' => 'right'));
t104_check('改库密缺少 db_name 时拒绝',
	$r['exit'] === '数据库配置缺失，请联系管理员' && count(T104Db::$calls) === 0);

$r = t104_dbpass_run(array('db_quota' => 1, 'db_type' => 'mysql', 'db_name' => 'db'), true, array('passwd' => 'newpass', 'oldpasswd' => 'right'));
t104_check('改库密返回非对象数据库产品时按失败处理不抛致命调用',
	$r['exit'] === '修改数据库密码失败' && $r['error'] === null && t104_no_warnings());

$r = t104_dbpass_run(array('db_quota' => 1, 'db_type' => 'mysql', 'db_name' => 'db'), new T104Db(), array('passwd' => 'newpass', 'oldpasswd' => 'right'));
t104_check('改库密正常路径使用归一后的 db_name/db_type',
	$r['exit'] === '修改数据库密码成功' && count(T104Db::$calls) === 1
	&& T104Db::$calls[0] === array('db', 'newpass') && t104_no_warnings());

/* ── 5. vhost/control/http3.ctl.php::save ───────────────────────── */
$http3_src = (string) @file_get_contents($web . '/vhost/control/http3.ctl.php');
$m_h3save = t104_extract_block($http3_src, 'public function save()');

if ($m_h3save !== '') {
	$m_h3save = str_replace('exit(', 't104_exit(', $m_h3save);
	eval('class T104Http3Probe {
		public function require_post() {}
		' . $m_h3save . '
	}');
}

function t104_http3_save($status, $supported = true)
{
	$_REQUEST = array('status' => $status);
	$GLOBALS['t104_http3_supported'] = $supported;
	$GLOBALS['t104_set_status_calls'] = array();
	$p = new T104Http3Probe();
	return t104_run(function () use ($p) { $p->save(); });
}

t104_reset_warnings();
$r = t104_http3_save(array('x'));
t104_check('HTTP3 save 对 status 数组入参降级为 0',
	$r['exit'] === '成功' && $r['error'] === null
	&& count($GLOBALS['t104_set_status_calls']) === 1
	&& $GLOBALS['t104_set_status_calls'][0][1] === 0 && t104_no_warnings());

$r = t104_http3_save('1');
t104_check('HTTP3 save status=1 保持开启',
	$r['exit'] === '成功' && count($GLOBALS['t104_set_status_calls']) === 1
	&& $GLOBALS['t104_set_status_calls'][0][1] === 1);

$r = t104_http3_save('1', false);
t104_check('HTTP3 内核不支持时拒绝写状态',
	$r['exit'] === '本节点内核不支持 HTTP/3，设置未生效'
	&& count($GLOBALS['t104_set_status_calls']) === 0);

/* ── 6. vhost/control/hsts.ctl.php::requestOpts ─────────────────── */
$hsts_src = (string) @file_get_contents($web . '/vhost/control/hsts.ctl.php');
$m_opts = t104_extract_block($hsts_src, 'private function requestOpts()');

if ($m_opts !== '') {
	eval('class T104HstsProbe { ' . $m_opts . ' }');
}

$ref = new ReflectionClass('T104HstsProbe');
$obj = $ref->newInstanceWithoutConstructor();
$meth = $ref->getMethod('requestOpts');

if (PHP_VERSION_ID < 80100) {
	$meth->setAccessible(true);
}

t104_reset_warnings();
$_REQUEST = array('max_age' => '123', 'include_subdomains' => array('x'), 'preload' => '1');
$opts = $meth->invoke($obj);
t104_check('HSTS requestOpts 对数组开关入参降级为 0',
	is_array($opts) && $opts['max_age'] === '123'
	&& $opts['include_subdomains'] === 0 && $opts['preload'] === 1 && t104_no_warnings());

$_REQUEST = array('max_age' => '', 'include_subdomains' => '1', 'preload' => '0');
$opts = $meth->invoke($obj);
t104_check('HSTS requestOpts 正常标量开关保持原语义',
	is_array($opts) && $opts['include_subdomains'] === 1 && $opts['preload'] === 0);

/* ── 7. 源级检查：SSL 域名边界/CertLedger/Index/只读页锁 ────────── */
$ssl_src = (string) @file_get_contents($web . '/vhost/control/ssl.ctl.php');
t104_check('SSL 控制器三处域名入口校验非法域名与 info[0] 行结构',
	substr_count($ssl_src, 'ep_cert_filename_valid($domain)') >= 3
	&& strpos($ssl_src, "if (!is_array(\$info) || empty(\$info[0]) || !is_array(\$info[0])") !== false
	&& strpos($ssl_src, "isset(\$info[0]['name'], \$info[0]['value'])") !== false);

t104_check('证书台账同步源级包含脏行守卫与 uid/gid 标量归一',
	strpos($cert_src, "if (!is_array(\$row) || !isset(\$row['type'], \$row['value'], \$row['name'])") !== false
	&& strpos($cert_src, "\$uid = isset(\$user['uid']) && is_scalar(\$user['uid'])") !== false
	&& strpos($cert_src, "\$gid = isset(\$user['gid']) && is_scalar(\$user['gid'])") !== false);

$index_src = (string) @file_get_contents($web . '/vhost/control/index.ctl.php');
t104_check('首页 main 归一缺失/非标量 user 字段并校验 node_info.host',
	strpos($index_src, "\$defaults = array('db_quota' => 0, 'db_type' => '', 'port' => '', 'module' => '');") !== false
	&& strpos($index_src, "if (is_array(\$node_info) && isset(\$node_info['host']) && is_scalar(\$node_info['host']))") !== false
	&& strpos($index_src, "strchr(strval(\$user['port']), 's')") !== false);

t104_check('改库密源级校验 db_type/db_name 与数据库对象方法',
	strpos($session_src, "数据库配置缺失，请联系管理员") !== false
	&& strpos($session_src, "is_object(\$db) && method_exists(\$db, 'password')") !== false);

$lock_cases = array(
	array('vhost/control/protection.ctl.php', 'addProtectionTableFrom', "apicall('access', 'checkAccess'"),
	array('vhost/control/speed.ctl.php', 'speedFrom', '$this->speedAddTable()'),
	array('vhost/control/indexfile.ctl.php', 'indexfileFrom', '$this->indexfileList()'),
	array('vhost/control/response.ctl.php', 'gzipFrom', "apicall('access', 'checkAccess'"),
	array('vhost/control/hsts.ctl.php', 'hstsFrom', "apicall('hsts', 'overview'"),
	array('vhost/control/http3.ctl.php', 'show', "apicall('access', 'checkAccess'"),
);
$lock_ok = true;
foreach ($lock_cases as $case) {
	$src = (string) @file_get_contents($web . '/' . $case[0]);
	$body = t104_extract_block($src, 'public function ' . $case[1] . '()');
	$rel = $body !== '' ? strpos($body, 'ep_session_release_lock()') : false;
	$slow = $body !== '' ? strpos($body, $case[2]) : false;
	if ($rel === false || $slow === false || $rel >= $slow) {
		$lock_ok = false;
	}
}
t104_check('只读页在建表/WHM/探测前先释放会话锁', $lock_ok);

restore_error_handler();
printf("\nPHP vhost_render_ssl_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
