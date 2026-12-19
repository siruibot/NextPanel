<?php
/**
 * 第 94 轮：传输库 / 面板 SSL 保存 / 多节点 / 流量查询加固回归。
 *
 * 覆盖：
 *   1) whm.lib.php：XML 解析禁用外部 DTD/网络、认证状态取最终响应、错误不回显签名 URL、
 *      认证头去 CR/LF、WhmValue 空节点转字符串不告警、WhmCall 非标量参数降级；
 *   2) whmdom.lib.php：补齐 __construct（旧式方法名不会初始化）、参数归一、
 *      认证头去 CR/LF、未初始化/缺节点结果读取返回 false 不告警；
 *   3) curl.lib.php：URL 协议校验、URL 自带端口优先、端口/超时归一、NOSIGNAL、
 *      未初始化安全失败、响应超过 4MiB 失败关闭；
 *   4) certpair.php / ep_write_file_atomic()：空证书/私钥 fail-closed、私钥 umask 收紧、
 *      临时文件创建后、写内容前即收紧权限；
 *   5) security.ctl.php：PEM 大小上限、随机临时文件名、umask 与 chmod 失败中止、
 *      非法 PEM 不再泄漏 openssl E_WARNING；
 *   6) manynode.ctl.php：syncDelNodeCdn 参数字段白名单、toggle 通知远端清理并汇总失败、
 *      checkResolution 解析结果请求内缓存；
 *   7) flow.lib.php：getAll 表名白名单与合法表聚合读取。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function tsng_check($label, $actual, $expected = true)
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

$GLOBALS['tsng_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['tsng_warnings'][] = $errstr;
	return true;
});

function tsng_reset_warnings()
{
	$GLOBALS['tsng_warnings'] = array();
}

function tsng_no_warnings()
{
	return count($GLOBALS['tsng_warnings']) === 0;
}

function tsng_prop($obj, $name)
{
	$rp = new ReflectionProperty(get_class($obj), $name);
	$rp->setAccessible(true);
	return $rp->getValue($obj);
}

function tsng_extract_block($src, $needle)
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

/* ── 1. whm.lib.php ─────────────────────────────────────────────── */
require_once $web . '/framework/lib/whm.lib.php';

tsng_reset_warnings();
$r = new WhmResult();
$r->setResult(array('a' => array('x', 'y')));
tsng_check('WhmResult 缺节点/越界读取返回 false 不告警',
	$r->get('missing') === false && $r->get('a', 9) === false
	&& $r->getAll('missing') === array() && tsng_no_warnings());
$r->add('b', 'z');
tsng_check('WhmResult 正常节点读取', $r->get('b') === 'z');

tsng_reset_warnings();
$v = new WhmValue();
tsng_check('WhmValue 空节点转字符串返回空串不告警', (string) $v === '' && tsng_no_warnings());
$v->setCharacter('0');
tsng_check('WhmValue 文本值 "0" 原样返回', (string) $v === '0');
$v2 = new WhmValue();
$v2->setName('n');
$v2->setCharacter('t');
$v2->offsetSet('k', 'child');
tsng_check('WhmValue offsetGet 缺失返回 null', $v2->offsetGet('none') === null && $v2->getName() === 'n');

tsng_reset_warnings();
$call = new WhmCall('core.whm', 'demo');
$call->addParam('arr', array('a' => 1));
$call->addParam('num', 5);
$call->addParam('str', 'a b');
$post = $call->buildPostData();
tsng_check('WhmCall 非标量参数降级为空串且不抛 TypeError',
	$post === 'arr=&num=5&str=a+b' && tsng_no_warnings());

$whm_src = (string) @file_get_contents($web . '/framework/lib/whm.lib.php');
tsng_check('whm.lib XML 解析禁用外部 DTD/网络并静默 libxml 警告',
	substr_count($whm_src, 'LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING') >= 2);
tsng_check('whm.lib 认证状态扫描最终响应头并兼容 HTTP/2',
	strpos($whm_src, "foreach (\$meta['wrapper_data'] as \$hdr)") !== false
	&& strpos($whm_src, '$status_line = trim($hdr);') !== false
	&& strpos($whm_src, 'HTTP\\/\\d(?:') !== false);
tsng_check('whm.lib 错误不回显签名 URL 且认证头剔除 CR/LF',
	strpos($whm_src, "connect to host ' . \$this->whm_url") !== false
	&& strpos($whm_src, "connect to host' . \$url") === false
	&& strpos($whm_src, 'str_replace(array("\r", "\n"), \'\', strval($this->auth))') !== false);
tsng_check('WhmValue 空子节点转字符串已判空',
	strpos($whm_src, "isset(\$this->childs[0]) ? (string) \$this->childs[0] : ''") !== false);

/* ── 2. whmdom.lib.php ──────────────────────────────────────────── */
require_once $web . '/framework/lib/whmdom.lib.php';

tsng_reset_warnings();
$dc = new WhmdomCall('pkg', 'demo');
$dc->addParam('arr', array(1));
$dc->addParam('n', 7);
$dpost = $dc->buildPostData();
tsng_check('WhmdomCall 正常构造与参数归一',
	$dc->getCallName() === 'demo' && $dc->buildUrl() === 'pkg?whm_call=demo'
	&& $dpost === 'arr=&n=7' && tsng_no_warnings());
$dc2 = new WhmdomCall('p1', 'a');
$dc2->WhmCall('p2', 'b');
tsng_check('WhmdomCall 兼容旧式 WhmCall() 初始化',
	$dc2->getCallName() === 'b' && $dc2->buildUrl() === 'p2?whm_call=b');

tsng_reset_warnings();
$dclient = new WhmdomClient();
tsng_check('WhmdomClient 未填充/缺节点读取返回 false 不告警',
	$dclient->get('x') === false && tsng_no_warnings());
$dres = new WhmdomResult();
$dres->add('a', 'v');
tsng_check('WhmdomResult 缺节点读取返回 false、正常读取正确',
	$dres->get('missing') === false && $dres->get('a') === 'v');
$rp = new ReflectionProperty('WhmdomClient', 'result');
$rp->setAccessible(true);
$rp->setValue($dclient, array('ok' => array('v1', 'v2')));
tsng_check('WhmdomClient 已填充结果读取正常',
	$dclient->get('ok') === 'v1' && $dclient->get('ok', 5) === false);

$whd_src = (string) @file_get_contents($web . '/framework/lib/whmdom.lib.php');
tsng_check('whmdom 补齐 __construct 并归一非标量参数',
	strpos($whd_src, 'public function __construct($package, $callName)') !== false
	&& substr_count($whd_src, 'is_scalar($val)') >= 1
	&& substr_count($whd_src, 'is_scalar($value)') >= 1);
tsng_check('whmdom 认证头剔除 CR/LF 且结果读取先判数组',
	strpos($whd_src, 'str_replace(array("\r", "\n"), \'\', strval($this->auth))') !== false
	&& strpos($whd_src, '!is_array($this->result) || !isset($this->result[$name])') !== false);

/* ── 3. curl.lib.php ────────────────────────────────────────────── */
require_once $web . '/framework/lib/curl.lib.php';

tsng_reset_warnings();
$c0 = new Curl('http://example.com', 99999, 1, 0);
tsng_check('Curl 构造归一非法端口与 0 超时',
	tsng_prop($c0, 'port') === null && tsng_prop($c0, 'timeout') === 15);
$c1 = new Curl('https://example.com', 8443, 1, 999);
tsng_check('Curl 构造保留合法端口并限制超时上限',
	tsng_prop($c1, 'port') === 8443 && tsng_prop($c1, 'timeout') === 300);
$c2 = new Curl('file:///etc/passwd');
tsng_check('Curl 拒绝非 http/https URL',
	$c2->init() === false && strpos($c2->getError(), 'unsupported or invalid url') !== false);
tsng_check('Curl 未初始化时参数/调用安全失败',
	$c2->addParam(CURLOPT_TIMEOUT, 1) === false && $c2->call() === false
	&& strpos($c2->getError(), 'not initialized') !== false);
$c3 = new Curl('http://example.com:8080/x', null, 1, 5);
tsng_check('Curl 合法 URL 初始化与参数设置成功',
	$c3->init() === true && $c3->addParam(CURLOPT_TIMEOUT, 5) !== false && tsng_no_warnings());

$curl_src = (string) @file_get_contents($web . '/framework/lib/curl.lib.php');
tsng_check('Curl 显式校验协议且 URL 端口优先',
	strpos($curl_src, "in_array(\$scheme, array('http', 'https'), true)") !== false
	&& strpos($curl_src, 'parse_url($this->url, PHP_URL_PORT)') !== false);
tsng_check('Curl 启用 NOSIGNAL 并在响应超限时失败关闭',
	strpos($curl_src, 'CURLOPT_NOSIGNAL') !== false
	&& strpos($curl_src, '$this->overflow = true;') !== false
	&& strpos($curl_src, "response exceeds 4194304 bytes") !== false);

/* ── 4. certpair.php / ep_write_file_atomic ─────────────────────── */
require_once $web . '/framework/lib/certpair.php';

$tmp = rtrim(sys_get_temp_dir(), '/') . '/ep_tsng_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);

$crt_a = "-----BEGIN CERTIFICATE-----\nAAA\n-----END CERTIFICATE-----\n";
$key_a = "-----BEGIN PRIVATE KEY-----\nKKK\n-----END PRIVATE KEY-----\n";
$cp_crt = $tmp . '/ssl.crt';
$cp_key = $tmp . '/ssl.key';

tsng_reset_warnings();
$r_empty_crt = ep_replace_cert_pair($cp_crt, $cp_key, '', $key_a);
$r_empty_key = ep_replace_cert_pair($cp_crt, $cp_key, $crt_a, '');
tsng_check('ep_replace_cert_pair 空证书/空私钥 fail-closed 且不落盘',
	$r_empty_crt === 'write_crt' && $r_empty_key === 'write_key'
	&& !file_exists($cp_crt) && !file_exists($cp_key) && tsng_no_warnings());

$r_ok = ep_replace_cert_pair($cp_crt, $cp_key, $crt_a, $key_a);
clearstatcache();
tsng_check('ep_replace_cert_pair 正常写入且私钥权限 0600',
	$r_ok === '' && file_get_contents($cp_crt) === $crt_a
	&& file_get_contents($cp_key) === $key_a
	&& ((fileperms($cp_key) & 0777) === 0600));

$r_keep = ep_replace_cert_pair($cp_crt, $cp_key, $crt_a, '');
tsng_check('ep_replace_cert_pair 空私钥不覆盖旧证书对',
	$r_keep === 'write_key' && file_get_contents($cp_crt) === $crt_a
	&& file_get_contents($cp_key) === $key_a);

$cp_src = (string) @file_get_contents($web . '/framework/lib/certpair.php');
tsng_check('ep_replace_cert_pair 私钥写入前 umask 收紧',
	strpos($cp_src, 'umask(0077)') !== false
	&& strpos($cp_src, 'umask($old_umask)') !== false
	&& strpos($cp_src, "if (\$certificate_key === '')") !== false);

$runtime_src = (string) @file_get_contents($web . '/framework/runtime.php');
$aw_fn = tsng_extract_block($runtime_src, 'function ep_write_file_atomic(');

if ($aw_fn !== '' && !function_exists('ep_write_file_atomic')) {
	eval($aw_fn);
}

$aw_pos = $aw_fn !== '' ? strpos($aw_fn, '@chmod($tmp, $mode);') : false;
$aw_len_pos = $aw_fn !== '' ? strpos($aw_fn, '$len = strlen($content);') : false;
tsng_check('ep_write_file_atomic 创建后、写内容前即收紧临时文件权限',
	$aw_fn !== '' && $aw_pos !== false && $aw_len_pos !== false && $aw_pos < $aw_len_pos);

$aw_file = $tmp . '/secret.conf';
$aw_ok = function_exists('ep_write_file_atomic') ? ep_write_file_atomic($aw_file, 'secret', 0600) : false;
clearstatcache();
tsng_check('ep_write_file_atomic 0600 文件权限与内容正确',
	$aw_ok === true && file_get_contents($aw_file) === 'secret'
	&& ((fileperms($aw_file) & 0777) === 0600));

/* ── 5. security.ctl.php ────────────────────────────────────────── */
$sec_src = (string) @file_get_contents($web . '/admin/control/security.ctl.php');
tsng_check('security ssl 限制 PEM 大小、随机临时名并拒绝软链',
	strpos($sec_src, 'strlen($crt) > 1048576 || strlen($key) > 1048576') !== false
	&& strpos($sec_src, 'is_link($crt_tmp) || is_link($key_tmp)') !== false
	&& strpos($sec_src, "random_int(1000, 999999)") !== false);
tsng_check('security ssl 私钥 umask 收紧且 chmod 失败中止替换',
	strpos($sec_src, '$old_umask = umask(0077);') !== false
	&& strpos($sec_src, 'if (!@chmod($key_tmp, 0600))') !== false
	&& strpos($sec_src, '设置私钥权限失败，已取消保存') !== false);

$method = tsng_extract_block($sec_src, 'private function check_cert($cert, $key){');
$method = str_replace('private function check_cert', 'public function check_cert', $method);

if ($method !== '') {
	eval('class TsngCertCheckR94 { ' . $method . ' }');
}

tsng_reset_warnings();
$check_msg = class_exists('TsngCertCheckR94')
	? (new TsngCertCheckR94())->check_cert('not-a-cert', 'not-a-key') : '';
tsng_check('security check_cert 非法 PEM 返回提示且无 E_WARNING 泄漏',
	$check_msg === 'SSL证书填写错误，请检查！' && tsng_no_warnings());

$vssl_src = (string) @file_get_contents($web . '/vhost/control/ssl.ctl.php');
$certapi_src = (string) @file_get_contents($web . '/api/control/cert.ctl.php');
$acme_src = (string) @file_get_contents($web . '/admin/control/acmessl.ctl.php');
tsng_check('站点/API/ACME 证书校验抑制 openssl 警告',
	strpos($vssl_src, '@openssl_x509_read($cert)') !== false
	&& strpos($certapi_src, '@openssl_x509_read($certificate)') !== false
	&& strpos($acme_src, '@openssl_x509_read($certificate)') !== false);

/* ── 6. manynode.ctl.php ────────────────────────────────────────── */
$mn_src = (string) @file_get_contents($web . '/admin/control/manynode.ctl.php');
tsng_check('manynode syncDelNodeCdn 校验节点名/主机/端口/skey',
	strpos($mn_src, "!preg_match('/^[0-9a-z]{2,15}$/', \$name)") !== false
	&& strpos($mn_src, 'A-Za-z0-9_.\\-:') !== false
	&& strpos($mn_src, "strlen(\$skey) > 512") !== false
	&& strpos($mn_src, "'host' => \$host,") !== false
	&& strpos($mn_src, "'port' => \$port,") !== false);
tsng_check('manynode toggle 通知远端清理并汇总失败，解析结果请求内缓存',
	strpos($mn_src, '$remote_failed = array();') !== false
	&& strpos($mn_src, "apicall('cdn', 'del_node', array(\$node)) === false") !== false
	&& strpos($mn_src, '以下节点的远端数据清理失败') !== false
	&& strpos($mn_src, 'static $cache = array();') !== false
	&& strpos($mn_src, '$cache[$host] = $ips;') !== false);

/* ── 7. flow.lib.php ────────────────────────────────────────────── */
require_once $web . '/framework/lib/flow.lib.php';

$flow_src = (string) @file_get_contents($web . '/framework/lib/flow.lib.php');
tsng_check('Flow getAll 表名白名单校验',
	strpos($flow_src, "static \$tables = array('flow_hour' => true, 'flow_day' => true, 'flow_month' => true);") !== false
	&& strpos($flow_src, "if (!isset(\$tables[\$table])) {") !== false);

tsng_reset_warnings();
$GLOBALS['safe_dir'] = $tmp . '/';
$flow = new Flow('r94_flow.db');
$add_ok = $flow->addFlow('flow_day', 'site_a', '20261220', 2048, 0);
$rows = $flow->getAll('flow_day', 20261220, 10);
tsng_check('Flow getAll 合法表返回聚合结果',
	$add_ok === true && is_array($rows) && count($rows) === 1
	&& $rows[0]['name'] === 'site_a' && intval($rows[0]['flow']) === 2
	&& tsng_no_warnings());
$bad_rows = $flow->getAll('flow_day_evil', 20261220, 10);
tsng_check('Flow getAll 拒绝未知表名且不告警', $bad_rows === false && tsng_no_warnings());

/* 清理临时目录 */
if (is_dir($tmp)) {
	foreach (glob($tmp . '/*') as $f) {
		if (is_file($f) || is_link($f)) {
			@unlink($f);
		}
	}

	@rmdir($tmp);
}

restore_error_handler();
printf("\nPHP transport_ssl_node_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
