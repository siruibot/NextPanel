<?php
/**
 * 辅节点 XML 清单输出转义回归（安全 / 可靠性）。
 *
 * api/control/cdn.ctl.php::build_vh() 被主节点通过 ?c=cdn&a=list_vh 拉取，
 * 响应会被 cdn.api.php 原样落盘成 kangle vh.d/<节点>.xml 并加载。旧实现
 * 直接把站点名 / 状态 / 域名 / 回源串拼进单引号属性且不做 XML 转义：含
 * 单引号或 & 的历史脏数据可闭合属性注入额外 <vh>/<host> 节点或让 XML
 * 解析失败导致整节点站点清单同步失败。现与 shell.api.php::build_vh() 同
 * 口径使用 utils.xmlencode，并补齐缺失字段/异常行守卫。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function cxg_check($label, $actual, $expected = true)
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

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/utils.api.php';

$GLOBALS['cxg_domains'] = array();
$GLOBALS['cxg_errors'] = array();
set_error_handler(function ($no, $str) {
	$GLOBALS['cxg_errors'][] = strval($str);
	return true;
});

if (!class_exists('Control')) {
	class Control
	{
		public function __construct()
		{
		}
	}
}

function apicall($mod, $func, $args = array())
{
	if ($mod === 'utils' && $func === 'xmlencode') {
		$api = new UtilsAPI();
		return $api->xmlencode(isset($args[0]) ? strval($args[0]) : '');
	}

	return true;
}

function daocall($mod, $func, $args = array())
{
	if ($mod === 'vhostinfo' && $func === 'getDomain') {
		return $GLOBALS['cxg_domains'];
	}

	return true;
}

require_once $web . '/api/control/cdn.ctl.php';

$cdn = new CdnControl();
$rm = new ReflectionMethod('CdnControl', 'build_vh');

if (PHP_VERSION_ID < 80100) {
	$rm->setAccessible(true);
}

function cxg_render($rm, $cdn, $vh)
{
	$GLOBALS['cxg_errors'] = array();
	ob_start();

	try {
		$rm->invoke($cdn, $vh);
	}
	catch (Throwable $e) {
		ob_end_clean();
		return array('out' => '', 'error' => $e->getMessage());
	}

	return array('out' => ob_get_clean(), 'error' => '');
}

/* 1. 含引号/尖括号/& 的脏数据：全部转义且解析后值保持原样 */
$_SERVER['SERVER_NAME'] = '127.0.0.1';
$GLOBALS['cxg_domains'] = array(
	array('name' => "d<omain'&x", 'value' => "http://back'&<end"),
);
$r = cxg_render($rm, $cdn, array('name' => "site'&<1", 'status' => "0'><x"));
$xml = @simplexml_load_string($r['out']);
$attrs_ok = false;

if (is_object($xml)) {
	$attrs_ok = ((string) $xml['name'] === "@127.0.0.1:site'&<1")
		&& ((string) $xml['status'] === "0'><x")
		&& ((string) $xml->host['dir'] === "http://back'&<end")
		&& ((string) $xml->host === "d<omain'&x");
}

cxg_check('build_vh 对站点名/状态/域名/回源串做 XML 转义且属性值可还原',
	$r['error'] === '' && $xml !== false && $attrs_ok
	&& strpos($r['out'], '&#39;') !== false
	&& strpos($r['out'], '&amp;') !== false
	&& strpos($r['out'], '&lt;') !== false
	&& strpos($r['out'], '&gt;') !== false
	&& strpos($r['out'], "name='@127.0.0.1:site'") === false);

/* 2. 非 http:// 域名值回退本机地址；缺 status 不发告警且默认 0 */
$GLOBALS['cxg_domains'] = array(
	array('name' => 'plain.example', 'value' => '/sub/dir'),
);
$r2 = cxg_render($rm, $cdn, array('name' => 'vh2'));
$xml2 = @simplexml_load_string($r2['out']);

cxg_check('build_vh 非 http 域名回退本机地址且缺 status 默认 0 不告警',
	$r2['error'] === '' && $xml2 !== false
	&& count($GLOBALS['cxg_errors']) === 0
	&& (string) $xml2['status'] === '0'
	&& (string) $xml2->host['dir'] === 'http://127.0.0.1/');

/* 3. 异常行/缺失字段被跳过，输出仍是合法 XML */
$GLOBALS['cxg_domains'] = array('not-an-array', array('name' => 'only-name'), array('value' => 'only-value'));
$r3 = cxg_render($rm, $cdn, array('name' => 'vh3', 'status' => 1));
$xml3 = @simplexml_load_string($r3['out']);

cxg_check('build_vh 跳过畸形域名行且输出仍可解析',
	$r3['error'] === '' && $xml3 !== false
	&& count($xml3->host) === 0
	&& (string) $xml3['status'] === '1');

/* 4. CLI 无 SERVER_NAME 时回退主机名且不产生未定义下标告警 */
unset($_SERVER['SERVER_NAME']);
$GLOBALS['cxg_domains'] = array();
$r4 = cxg_render($rm, $cdn, array('name' => 'vh4', 'status' => 0));
$xml4 = @simplexml_load_string($r4['out']);

cxg_check('build_vh 缺 SERVER_NAME 时回退主机名且无告警',
	$r4['error'] === '' && $xml4 !== false
	&& count($GLOBALS['cxg_errors']) === 0
	&& substr((string) $xml4['name'], -4) === ':vh4');

/* 5. 源码接线：与 shell.api::build_vh 同口径 */
$ctl_src = (string) @file_get_contents($web . '/api/control/cdn.ctl.php');
$shell_src = (string) @file_get_contents($web . '/framework/api/shell.api.php');

cxg_check('api/control/cdn.ctl build_vh 使用 utils.xmlencode 且防护缺失键',
	strpos($ctl_src, "apicall('utils', 'xmlencode'") !== false
	&& strpos($ctl_src, "isset(\$_SERVER['SERVER_NAME'])") !== false
	&& strpos($ctl_src, "!isset(\$domain['value'], \$domain['name'])") !== false
	&& strpos($shell_src, "apicall('utils', 'xmlencode'") !== false);

restore_error_handler();

printf("\nPHP cdn_xml_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
