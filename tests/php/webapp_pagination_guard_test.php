<?php
/**
 * 第 97 轮：WebApp 安装记录失败回滚 / 轮询 phy_dir 边界 / 后台分页零页与
 * 空列表健壮性回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t97_check($label, $actual, $expected = true)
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

$GLOBALS['t97_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t97_warnings'][] = $errstr;
	return true;
});

function t97_reset_warnings()
{
	$GLOBALS['t97_warnings'] = array();
}

function t97_no_warnings()
{
	return count($GLOBALS['t97_warnings']) === 0;
}

function t97_extract_block($src, $needle)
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

class T97Exit extends Exception
{
}

class WhmCall
{
	public $package;
	public $name;
	public $params = array();

	public function __construct($package, $name)
	{
		$this->package = $package;
		$this->name = $name;
	}

	public function addParam($name, $value)
	{
		$this->params[$name] = $value;
	}
}

class T97WhmResult
{
	public $code;

	public function __construct($code)
	{
		$this->code = $code;
	}

	public function getCode()
	{
		return $this->code;
	}
}

class T97Whm
{
	public $result = false;
	public $calls = 0;

	public function call($whmcall, $timeout = null)
	{
		++$this->calls;
		return $this->result;
	}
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

function is_https()
{
	return false;
}

function path_has_traversal($path)
{
	if (!is_string($path)) {
		return true;
	}

	foreach (explode('/', str_replace('\\', '/', $path)) as $seg) {
		if ($seg === '..') {
			return true;
		}
	}

	return false;
}

$GLOBALS['t97_remove_calls'] = array();
$GLOBALS['t97_add_ret'] = 1;
$GLOBALS['t97_phy_dir'] = '/wwwroot/app';
$GLOBALS['t97_appinfo'] = array('appdir' => 'app', 'install' => '', 'md5' => '', 'url' => '');
$GLOBALS['t97_whm'] = null;

function apicall($mod, $func, $args = array())
{
	if ($mod === 'webapp' && $func === 'getPhyDir') {
		return $GLOBALS['t97_phy_dir'];
	}

	if ($mod === 'vhost' && $func === 'getNode') {
		return 'localhost';
	}

	if ($mod === 'nodes' && $func === 'makeWhm') {
		return $GLOBALS['t97_whm'];
	}

	return true;
}

function daocall($mod, $func, $args = array())
{
	if ($mod === 'vhostwebapp' && $func === 'add') {
		return $GLOBALS['t97_add_ret'];
	}

	if ($mod === 'vhostwebapp' && $func === 'remove') {
		$GLOBALS['t97_remove_calls'][] = $args;
		return true;
	}

	return true;
}

$webapp_src = (string) @file_get_contents($web . '/vhost/control/webapp.ctl.php');
$m_install = t97_extract_block($webapp_src, 'public function ajaxInstall()');
$m_check = t97_extract_block($webapp_src, 'public function ajaxCheckAppinstall()');

if ($m_install !== '' && $m_check !== '') {
	eval('
class T97WebappProbe {
	private function exitJson(array $data) { throw new T97Exit(json_encode($data)); }
	private function fetchAppInfo($appid) { return $GLOBALS["t97_appinfo"]; }
	public function require_post() {}
' . $m_install . "\n" . $m_check . '
}');
}

function t97_run_install($add_ret, $whm_result, $id = 0)
{
	$GLOBALS['t97_add_ret'] = $add_ret;
	$GLOBALS['t97_remove_calls'] = array();
	$whm = new T97Whm();
	$whm->result = $whm_result;
	$GLOBALS['t97_whm'] = $whm;
	$_REQUEST = array(
		'appid' => 'app1', 'appname' => 'App', 'appver' => '1.0',
		'domain' => 'example.com', 'dir' => '', 'id' => strval($id),
	);

	try {
		if (class_exists('T97WebappProbe')) {
			(new T97WebappProbe())->ajaxInstall();
		}
	}
	catch (T97Exit $e) {
		return array(json_decode($e->getMessage(), true), $whm, count($GLOBALS['t97_remove_calls']), $GLOBALS['t97_remove_calls']);
	}

	return array(null, $whm, count($GLOBALS['t97_remove_calls']), $GLOBALS['t97_remove_calls']);
}

t97_reset_warnings();
$r1 = t97_run_install(false, new T97WhmResult(200));
t97_check('WebApp 安装记录 add 失败时中止且不调用节点 WHM',
	is_array($r1[0]) && $r1[0]['code'] === 500 && $r1[0]['msg'] === '保存安装记录失败'
	&& $r1[1]->calls === 0 && $r1[2] === 0
	&& t97_no_warnings());

$r2 = t97_run_install(55, false);
t97_check('WebApp 新建记录后 WHM 连接失败回滚记录',
	is_array($r2[0]) && $r2[0]['code'] === 500 && $r2[0]['msg'] === '节点未响应'
	&& $r2[1]->calls === 1 && $r2[2] === 1
	&& $r2[3][0][0] === 55 && $r2[3][0][1] === 'tenant-a');

$r3 = t97_run_install(56, new T97WhmResult(500));
t97_check('WebApp 新建记录后 WHM 返回非 2xx 回滚记录并回传错误码',
	is_array($r3[0]) && $r3[0]['code'] === 500 && $r3[0]['id'] === 56
	&& $r3[2] === 1 && $r3[3][0][0] === 56);

$r4 = t97_run_install(57, new T97WhmResult(200));
t97_check('WebApp 安装成功保留记录且不回滚',
	is_array($r4[0]) && $r4[0]['code'] === 200 && $r4[0]['id'] === 57
	&& $r4[2] === 0 && $r4[1]->calls === 1);

$r5 = t97_run_install(1, false, 9);
t97_check('WebApp 编辑已有记录（id!=0）失败不回滚既有记录',
	is_array($r5[0]) && $r5[0]['code'] === 500 && $r5[2] === 0);

function t97_run_check($op, $phy_dir, $whm_code = 200)
{
	$whm = new T97Whm();
	$whm->result = new T97WhmResult($whm_code);
	$GLOBALS['t97_whm'] = $whm;
	$_REQUEST = array('op' => $op, 'phy_dir' => $phy_dir);

	try {
		if (class_exists('T97WebappProbe')) {
			(new T97WebappProbe())->ajaxCheckAppinstall();
		}
	}
	catch (T97Exit $e) {
		return array(json_decode($e->getMessage(), true), $whm);
	}

	return array(null, $whm);
}

$c1 = t97_run_check('install', '../etc');
$c2 = t97_run_check('install', '');
$c3 = t97_run_check('install', "/wwwroot/app\nX");
t97_check('WebApp 轮询拒绝 .. 穿越/空值/换行 phy_dir 且不请求节点',
	is_array($c1[0]) && $c1[0]['code'] === 400 && $c1[1]->calls === 0
	&& is_array($c2[0]) && $c2[0]['code'] === 400 && $c2[1]->calls === 0
	&& is_array($c3[0]) && $c3[0]['code'] === 400 && $c3[1]->calls === 0);

$c4 = t97_run_check('install', '/wwwroot/app', 200);
$c5 = t97_run_check('evil', '/wwwroot/app', 200);
t97_check('WebApp 轮询合法 phy_dir 正常查询且 op 收敛为 install/uninstall',
	is_array($c4[0]) && $c4[0]['code'] === 200 && $c4[0]['op'] === 'install' && $c4[1]->calls === 1
	&& is_array($c5[0]) && $c5[0]['code'] === 200 && $c5[0]['op'] === 'uninstall' && $c5[1]->calls === 1);

/* 后台分页空数据/越界页回归 */
$vhost_src = (string) @file_get_contents($web . '/admin/control/vhost.ctl.php');
$product_src = (string) @file_get_contents($web . '/admin/control/vhostproduct.ctl.php');
t97_check('站点与产品列表分页总页数至少为 1 且越界页夹到末页',
	strpos($vhost_src, 'max(1, (int) ceil($count / $page_count))') !== false
	&& strpos($vhost_src, 'if ($page > $total_page) {') !== false
	&& strpos($product_src, 'max(1, (int) ceil($count / $page_count))') !== false
	&& strpos($product_src, 'if ($page > $total_page) {') !== false);
t97_check('产品列表 DAO 失败降级为空数组，避免模板 foreach(false)',
	strpos($product_src, '$list = is_array($list) ? $list : array();') !== false);

restore_error_handler();
printf("\nPHP webapp_pagination_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
