<?php
/**
 * 第 112 轮：WebappAPI getPhyDir/getInfo 数组与异常响应守卫、DockerApi 非标量容器 ID/infra 标签守卫回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t112_check($label, $actual, $expected = true)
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

$GLOBALS['t112_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t112_warnings'][] = $errstr;
	return true;
});

function t112_reset_warnings()
{
	$GLOBALS['t112_warnings'] = array();
}

function t112_no_warnings()
{
	return count($GLOBALS['t112_warnings']) === 0;
}

if (!class_exists('API')) {
	class API
	{
		public function __construct()
		{
		}
	}
}

class WhmCall
{
	public function __construct($mod = '', $func = '') {}
	public function addParam($k, $v) {}
}

class T112WhmResult
{
	private $data;

	public function __construct($data)
	{
		$this->data = $data;
	}

	public function get($key, $index = 0)
	{
		return array_key_exists($key, $this->data) ? $this->data[$key] : false;
	}
}

class T112Whm
{
	public $result;

	public function __construct($result)
	{
		$this->result = $result;
	}

	public function call($call, $timeout = 0)
	{
		return $this->result;
	}
}

$GLOBALS['t112_phy_result'] = null;
$GLOBALS['t112_http_response'] = null;
$GLOBALS['t112_audit'] = array();

function apicall($mod, $func, $args = array())
{
	if ($mod === 'vhost' && $func === 'getNode') {
		return 'localhost';
	}
	if ($mod === 'nodes' && $func === 'makeWhm') {
		return new T112Whm($GLOBALS['t112_phy_result']);
	}
	return false;
}

function daocall($mod, $func, $args = array())
{
	if ($mod === 'setting' && $func === 'get') {
		return 'https://store.example';
	}
	return false;
}

function ep_webapp_store_host($raw)
{
	return 'store.example';
}

function ep_safe_http_request($url, $httpsOnly = true)
{
	return $GLOBALS['t112_http_response'];
}

function ep_cmd_timeout($cmd, $seconds = 30, $env = '')
{
	return $cmd;
}

function audit($mod, $action, $target, $result, $extra = array())
{
	$GLOBALS['t112_audit'][] = array($mod, $action, $target, $result, $extra);
}

require_once $web . '/framework/api/webapp.api.php';
require_once $web . '/framework/api/docker.api.php';

/* ── 1. WebappAPI::getPhyDir ────────────────────────────────────── */
$wa = new WebappAPI();

t112_reset_warnings();
$GLOBALS['t112_phy_result'] = new T112WhmResult(array('add_dir' => '/wwwroot', 'host' => "example.com|sub\nother.com|x\n"));
$out = $wa->getPhyDir('vh1', 'example.com', array('bad'));
t112_check('getPhyDir 对数组 dir 归一为空串并正常拼接目录',
	$out === 'sub/wwwroot' && t112_no_warnings());

t112_reset_warnings();
$GLOBALS['t112_phy_result'] = new T112WhmResult(array('add_dir' => '/wwwroot', 'host' => "example.com|sub\n"));
$out = $wa->getPhyDir('vh1', array('bad'), '/dir');
t112_check('getPhyDir 对数组 domain 归一为空串并安全未命中',
	$out === false && t112_no_warnings());

t112_reset_warnings();
$GLOBALS['t112_phy_result'] = new T112WhmResult(array('add_dir' => array('bad'), 'host' => "example.com|sub\n"));
$out = $wa->getPhyDir('vh1', 'example.com', '/dir');
t112_check('getPhyDir 对数组 add_dir 归一为空串不触发拼接告警',
	$out === 'sub/dir' && t112_no_warnings());

/* ── 2. WebappAPI::getInfo ──────────────────────────────────────── */
t112_reset_warnings();
$GLOBALS['t112_http_response'] = array(
	'code' => 0,
	'body' => '<result status="200"><url>https://dl.example/a.zip</url><md5>abc</md5></result>',
);
$info = $wa->getInfo(array('bad'));
t112_check('getInfo 对数组 appid 归一为空串并正常解析 XML',
	is_array($info) && $info['url'] === 'https://dl.example/a.zip'
	&& $info['md5'] === 'abc' && t112_no_warnings());

t112_reset_warnings();
$GLOBALS['t112_http_response'] = array('body' => '<result status="200"></result>');
$info = $wa->getInfo('app1');
t112_check('getInfo 对缺少 code 的响应安全失败不产生下标告警',
	$info === false && $wa->err_msg !== '' && t112_no_warnings());

$webapp_src = (string) @file_get_contents($web . '/framework/api/webapp.api.php');
t112_check('webapp.api 源级保留 host[1]/dir[0] 契约并补齐标量守卫',
	strpos($webapp_src, '$domain = is_scalar($domain) ? strval($domain) : \'\';') !== false
	&& strpos($webapp_src, '$dir = is_scalar($dir) ? strval($dir) : \'\';') !== false
	&& strpos($webapp_src, '$add_dir = is_scalar($add_dir) ? strval($add_dir) : \'\';') !== false
	&& strpos($webapp_src, 'isset($hi[1])') !== false);

/* ── 3. DockerApi ───────────────────────────────────────────────── */
$da = new DockerApi();
$ref = new ReflectionClass('DockerApi');
$m_op = $ref->getMethod('opContainer');
$m_label = $ref->getMethod('hasInfraLabelJson');

if (PHP_VERSION_ID < 80100) {
	$m_op->setAccessible(true);
	$m_label->setAccessible(true);
}

t112_reset_warnings();
$GLOBALS['t112_audit'] = array();
$res = $m_op->invoke($da, array('bad'), 'start');
t112_check('Docker 容器操作对数组 id 安全拒绝并记录审计（不再 Array to string 告警）',
	is_array($res) && empty($res['success'])
	&& strpos((string) $res['msg'], '非法的容器标识') !== false
	&& count($GLOBALS['t112_audit']) === 1
	&& t112_no_warnings());

t112_reset_warnings();
$arr_label = $m_label->invoke($da, '{"com.nextpanel.role":["infra"]}');
$ok_label = $m_label->invoke($da, '{"com.nextpanel.role":"infra"}');
$txt_label = $m_label->invoke($da, 'foo=bar,com.nextpanel.role=infra');
t112_check('Docker infra 标签解析对数组标签值安全降级，正常 JSON/文本仍识别',
	$arr_label === false && $ok_label === true && $txt_label === true && t112_no_warnings());

$docker_src = (string) @file_get_contents($web . '/framework/api/docker.api.php');
t112_check('docker.api 源级对 opContainer/doOpContainer 与标签值做标量守卫',
	substr_count($docker_src, "\$id = is_scalar(\$id) ? trim(strval(\$id)) : '';") >= 2
	&& strpos($docker_src, "is_scalar(\$labels['com.nextpanel.role'])") !== false);

restore_error_handler();
printf("\nPHP api_webapp_docker_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
