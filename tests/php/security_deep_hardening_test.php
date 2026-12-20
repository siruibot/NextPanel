<?php
/**
 * 第 121 轮：安全预设深度加固回归。
 *
 * 覆盖：
 *   - Web/CDN 预设新增认证伪造/客户端证书伪造头拦截链；
 *   - 响应加固新增 CORP / CSP object-src / 代理指纹剥离；
 *   - 暴露防护新增私钥/证书/密钥库扩展拦截；
 *   - BIND 预设 auth-nxdomain/dnssec-validation 防缓存投毒；
 *   - 预设指纹与大型正则单请求静态缓存（低负载）；
 *   - 后台安全页文案与安全基线接线。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t121_check($label, $actual, $expected = true)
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

if (!function_exists('load_lib')) {
	function load_lib($name)
	{
	}
}

if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		return false;
	}
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/secpreset.api.php';
require_once $web . '/framework/api/cdnpreset.api.php';
require_once $web . '/framework/api/dnspreset.api.php';
require_once $web . '/framework/api/bind.api.php';

/* ── 1. 静态缓存（低负载）与指纹稳定 ─────────────────────────────── */
$sec = new SecpresetAPI();
$sql1 = $sec->sqlPattern();
$sql2 = $sec->sqlPattern();
$exp1 = $sec->exploitPattern();
$exp2 = $sec->exploitPattern();
$fp1 = $sec->rulesFingerprint();
$fp2 = $sec->rulesFingerprint();

t121_check('SecpresetAPI sqlPattern/exploitPattern 返回稳定且非空',
	is_string($sql1) && $sql1 !== '' && $sql1 === $sql2
	&& is_string($exp1) && $exp1 !== '' && $exp1 === $exp2);
t121_check('SecpresetAPI rulesFingerprint 稳定且 meta 前缀正确',
	$fp1 === $fp2 && strlen($fp1) === 16
	&& strpos($sec->rulesMetaName(), 'secpreset_rules_' . $fp1) === 0);

$cdn = new CdnpresetAPI();
$csql1 = $cdn->sqlPattern();
$csql2 = $cdn->sqlPattern();
$cexp1 = $cdn->exploitPattern();
$cexp2 = $cdn->exploitPattern();
$cfp1 = $cdn->rulesFingerprint();
$cfp2 = $cdn->rulesFingerprint();

t121_check('CdnpresetAPI sqlPattern/exploitPattern/rulesFingerprint 稳定缓存',
	$csql1 !== '' && $csql1 === $csql2
	&& $cexp1 !== '' && $cexp1 === $cexp2
	&& $cfp1 === $cfp2 && strlen($cfp1) === 16
	&& strpos($cdn->rulesMetaName(), 'secpreset_cdn_rules_' . $cfp1) === 0);

$sec_src = (string) @file_get_contents($web . '/framework/api/secpreset.api.php');
$cdn_src = (string) @file_get_contents($web . '/framework/api/cdnpreset.api.php');
t121_check('Web/CDN 预设指纹与大型正则均有单请求静态缓存',
	substr_count($sec_src, 'static $cached = null;') >= 3
	&& substr_count($cdn_src, 'static $cached = null;') >= 4);

/* ── 2. Web/CDN 新增污染头与响应/暴露规则 ─────────────────────────── */
$newHeaders = array(
	'CHAIN_POISON_XFWDUSER' => array('X-Forwarded-User', 'secpreset_poison_xfwduser_v1', 'secpreset_cdn_poison_xfwduser_v1'),
	'CHAIN_POISON_XREMOTEUSER' => array('X-Remote-User', 'secpreset_poison_xremoteuser_v1', 'secpreset_cdn_poison_xremoteuser_v1'),
	'CHAIN_POISON_XAUTHUSER' => array('X-Authenticated-User', 'secpreset_poison_xauthuser_v1', 'secpreset_cdn_poison_xauthuser_v1'),
	'CHAIN_POISON_XWEBAUTH' => array('X-WEBAUTH-USER', 'secpreset_poison_xwebauth_v1', 'secpreset_cdn_poison_xwebauth_v1'),
	'CHAIN_POISON_XCLIENTCERT' => array('X-Forwarded-Client-Cert', 'secpreset_poison_xclientcert_v1', 'secpreset_cdn_poison_xclientcert_v1'),
	'CHAIN_POISON_XSSLCLIENT' => array('X-SSL-Client-S-DN', 'secpreset_poison_xsslclient_v1', 'secpreset_cdn_poison_xsslclient_v1'),
	'CHAIN_POISON_XAUTHUSERHDR' => array('X-Auth-User', 'secpreset_poison_xauthuserhdr_v1', 'secpreset_cdn_poison_xauthuserhdr_v1'),
	'CHAIN_POISON_XAUTHREQUSER' => array('X-Auth-Request-User', 'secpreset_poison_xauthrequser_v1', 'secpreset_cdn_poison_xauthrequser_v1'),
	'CHAIN_POISON_XFWDEMAIL' => array('X-Forwarded-Email', 'secpreset_poison_xfwdemail_v1', 'secpreset_cdn_poison_xfwdemail_v1'),
	'CHAIN_POISON_XFWDPREF' => array('X-Forwarded-Preferred-Username', 'secpreset_poison_xfwdpref_v1', 'secpreset_cdn_poison_xfwdpref_v1'),
	'CHAIN_POISON_XORIGINIP' => array('X-Originating-IP', 'secpreset_poison_xoriginip_v1', 'secpreset_cdn_poison_xoriginip_v1'),
	'CHAIN_POISON_XREMOTEIP' => array('X-Remote-IP', 'secpreset_poison_xremoteip_v1', 'secpreset_cdn_poison_xremoteip_v1'),
	'CHAIN_POISON_XREMOTEADDR' => array('X-Remote-Addr', 'secpreset_poison_xremoteaddr_v1', 'secpreset_cdn_poison_xremoteaddr_v1'),
	'CHAIN_POISON_XPROXYUSERIP' => array('X-ProxyUser-Ip', 'secpreset_poison_xproxyuserip_v1', 'secpreset_cdn_poison_xproxyuserip_v1'),
	'CHAIN_POISON_XORIGFWD' => array('X-Original-Forwarded-For', 'secpreset_poison_xorigfwd_v1', 'secpreset_cdn_poison_xorigfwd_v1'),
);
$headerSourceOk = true;
foreach ($newHeaders as $const => $names) {
	if (strpos($sec_src, "const $const = '" . $names[1] . "';") === false
		|| strpos($cdn_src, "const $const = '" . $names[2] . "';") === false
		|| strpos($sec_src, "=> '" . $names[0] . "'") === false
		|| strpos($cdn_src, "'" . $names[2] . "', '" . $names[0] . "'") === false) {
		$headerSourceOk = false;
	}
}
t121_check('Web/CDN 预设新增十五类认证/代理/来源/客户端证书伪造头拦截链', $headerSourceOk);

t121_check('Web/CDN 响应加固新增 CORP、CSP object-src 与代理指纹剥离',
	strpos($sec_src, "'mark_add_header#corp'") !== false
	&& strpos($sec_src, "'Cross-Origin-Resource-Policy'") !== false
	&& strpos($sec_src, "'same-site'") !== false
	&& strpos($sec_src, "'mark_remove_header#via'") !== false
	&& strpos($sec_src, "'X-Application-Context'") !== false
	&& strpos($sec_src, "'X-Envoy-Upstream-Service-Time'") !== false
	&& strpos($sec_src, "object-src 'none'") !== false
	&& strpos($sec_src, 'upgrade-insecure-requests') !== false
	&& strpos($sec_src, 'block-all-mixed-content') !== false
	&& strpos($sec_src, "'X-Page-Speed'") !== false
	&& strpos($sec_src, "'X-Mod-Pagespeed'") !== false
	&& strpos($sec_src, "'X-Backend'") !== false
	&& strpos($sec_src, "'X-SourceFiles'") !== false
	&& strpos($sec_src, "'Server-Timing'") !== false
	&& strpos($sec_src, "'X-Exception'") !== false
	&& strpos($sec_src, "'X-Stacktrace'") !== false
	&& strpos($sec_src, "'X-Debug'") !== false
	&& strpos($sec_src, 'serial=(), bluetooth=(), nfc=()') !== false
	&& strpos($cdn_src, "'mark_add_header#corp'") !== false
	&& strpos($cdn_src, "'Cross-Origin-Resource-Policy'") !== false
	&& strpos($cdn_src, "object-src 'none'") !== false
	&& strpos($cdn_src, 'upgrade-insecure-requests') !== false
	&& strpos($cdn_src, 'block-all-mixed-content') !== false
	&& strpos($cdn_src, "'X-Page-Speed'") !== false
	&& strpos($cdn_src, "'X-Mod-Pagespeed'") !== false
	&& strpos($cdn_src, "'X-Backend'") !== false
	&& strpos($cdn_src, "'X-SourceFiles'") !== false
	&& strpos($cdn_src, "'Server-Timing'") !== false
	&& strpos($cdn_src, "'X-Exception'") !== false
	&& strpos($cdn_src, "'X-Stacktrace'") !== false
	&& strpos($cdn_src, "'X-Debug'") !== false
	&& strpos($cdn_src, 'serial=(), bluetooth=(), nfc=()') !== false
	&& strpos($cdn_src, "'X-Application-Context'") !== false);

t121_check('Web/CDN 暴露与路径防护新增私钥/证书/密钥库/配置扩展',
	strpos($sec_src, 'key|pem|p12|pfx|jks|keystore|kdbx|ovpn|ppk|mobileconfig') !== false
	&& substr_count($cdn_src, 'key|pem|p12|pfx|jks|keystore|kdbx|ovpn|ppk|mobileconfig') >= 2);

/* ── 3. DNS 预设 anti-poison 指令与功能项 ─────────────────────────── */
$bind = new BindAPI();
$key = 'secret "dGVzdGtleQ==";';
$strictConf = $bind->renderNamedConf($key, 'strict');
$balancedConf = $bind->renderNamedConf($key, 'balanced');
$offConf = $bind->renderNamedConf($key, '');

t121_check('BIND strict/balanced 渲染 auth-nxdomain no 与 dnssec-validation no 防投毒',
	strpos($strictConf, "auth-nxdomain no;") !== false
	&& strpos($strictConf, "dnssec-validation no;") !== false
	&& strpos($balancedConf, "auth-nxdomain no;") !== false
	&& strpos($balancedConf, "dnssec-validation no;") !== false
	&& strpos($offConf, 'auth-nxdomain') === false
	&& strpos($offConf, 'dnssec-validation') === false);

$dns = new DnspresetAPI();
$dp = $dns->presets();
t121_check('DNS 预设 strict/balanced 声明 NXDOMAIN AA 与 DNSSEC 验证防投毒功能',
	isset($dp['strict']['features']) && in_array('nxdomain_aa_guard', $dp['strict']['features'], true)
	&& in_array('dnssec_validation_off', $dp['strict']['features'], true)
	&& isset($dp['balanced']['features']) && in_array('nxdomain_aa_guard', $dp['balanced']['features'], true)
	&& in_array('dnssec_validation_off', $dp['balanced']['features'], true));

$dnsRes = $dns->apply('invalid-mode');
t121_check('DNS 预设非法模式仍安全拒绝',
	is_array($dnsRes) && empty($dnsRes['ok']) && !empty($dnsRes['errors']));

/* ── 4. 后台安全页文案与宿主基线接线 ──────────────────────────────── */
$tpl = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
t121_check('安全页文案说明认证伪造头/CORP/CSP object-src/私钥暴露拦截',
	strpos($tpl, 'X-Forwarded-User') !== false
	&& strpos($tpl, 'X-SSL-Client-S-DN') !== false
	&& strpos($tpl, 'Cross-Origin-Resource-Policy') !== false
	&& strpos($tpl, "object-src 'none'") !== false
	&& strpos($tpl, 'key/pem/p12/pfx') !== false
	&& strpos($tpl, 'X-Auth-User') !== false
	&& strpos($tpl, 'X-Forwarded-Preferred-Username') !== false
	&& strpos($tpl, 'upgrade-insecure-requests') !== false
	&& strpos($tpl, 'block-all-mixed-content') !== false
	&& strpos($tpl, 'X-Originating-IP') !== false
	&& strpos($tpl, 'X-ProxyUser-Ip') !== false
	&& strpos($tpl, 'X-Page-Speed') !== false
	&& strpos($tpl, 'X-SourceFiles') !== false
	&& strpos($tpl, 'X-Original-Forwarded-For') !== false
	&& strpos($tpl, 'Server-Timing') !== false
	&& strpos($tpl, 'identity-credentials-get=()') !== false
	&& strpos($tpl, 'otp-credentials=()') !== false
	&& strpos($tpl, 'X-Exception') !== false
	&& strpos($tpl, 'X-Stacktrace') !== false
	&& strpos($tpl, 'X-Debug') !== false);
t121_check('安全页文案说明 BIND auth-nxdomain/dnssec-validation 防投毒',
	strpos($tpl, 'auth-nxdomain no') !== false
	&& strpos($tpl, 'dnssec-validation no') !== false);

$libSecurity = (string) @file_get_contents($root . '/lib/security.sh');
t121_check('宿主严格基线保留 ARP/重定向/火星包抗污染与抗劫持项',
	strpos($libSecurity, 'net.ipv4.conf.all.accept_redirects = 0') !== false
	&& strpos($libSecurity, 'net.ipv4.conf.all.log_martians = 1') !== false
	&& strpos($libSecurity, 'net.ipv4.conf.all.arp_ignore = 1') !== false
	&& strpos($libSecurity, 'net.ipv4.conf.all.proxy_arp = 0') !== false
	&& strpos($libSecurity, 'fs.protected_symlinks = 1') !== false);

printf("\nPHP security_deep_hardening_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
