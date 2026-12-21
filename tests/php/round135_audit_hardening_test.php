<?php
/**
 * 第 135 轮：SSRF 特殊用途地址/商店主机/请求 Host 校验加固、webapp 安装会话锁
 * 优化与 UI 主题脚本 localStorage 容错回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
$GLOBALS['r135_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}
	$GLOBALS['r135_warnings'][] = $errstr;
	return true;
});

function r135_reset_warnings()
{
	$GLOBALS['r135_warnings'] = array();
}

function r135_no_warnings()
{
	return count($GLOBALS['r135_warnings']) === 0;
}

function r135_check($label, $actual, $expected = true)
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

function r135_extract_fn($src, $name)
{
	$start = strpos($src, 'function ' . $name . '(');

	if ($start === false) {
		return '';
	}

	$open = strpos($src, '{', $start);

	if ($open === false) {
		return '';
	}

	$depth = 0;
	$len = strlen($src);

	for ($i = $open; $i < $len; ++$i) {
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

require_once $web . '/framework/lib/urlguard.php';

/* ── 1. SSRF 特殊用途网段补齐 ─────────────────────────────────── */
foreach (array('224.0.0.1', '239.255.255.250', '198.18.0.1', '198.19.255.255',
	'192.0.0.9', '192.0.2.1', '192.88.99.1', '198.51.100.1', '203.0.113.1',
	'ff02::1', 'ff05::1', '2001:db8::1', '100::1', '64:ff9b::e000:1', '2002:e000:1::1') as $ip) {
	r135_check('SSRF 拒绝特殊用途地址 ' . $ip, ep_ip_is_public($ip), false);
}

r135_check('SSRF 仍放行公网 IPv4/IPv6',
	ep_ip_is_public('8.8.8.8') === true && ep_ip_is_public('2606:4700:4700::1111') === true);
r135_check('URL 目标拒绝组播与文档地址',
	ep_is_public_http_url('http://224.0.0.1/') === false
	&& ep_is_public_http_url('http://[2001:db8::1]/') === false
	&& ep_is_public_http_url('http://198.18.0.1/') === false);

/* ── 2. 应用商店主机校验与正则修复 ────────────────────────────── */
r135_reset_warnings();
$store_ok = ep_webapp_store_host('mirror.example.com:8443') === 'mirror.example.com:8443'
	&& ep_webapp_store_host('localhost:3311') === 'localhost:3311'
	&& ep_webapp_store_host('mirror.example.com:99999') === ''
	&& ep_webapp_store_host('mirror.example.com:0') === ''
	&& ep_webapp_store_host('-bad.example.com') === ''
	&& ep_webapp_store_host('a..b.example.com') === ''
	&& ep_webapp_store_host('http://evil.example') === ''
	&& ep_webapp_store_host('user@evil.example') === ''
	&& ep_webapp_store_host('') === 'webapp.kanglesoft.com';
r135_check('商店主机校验覆盖端口范围/主机标签/协议路径且无 PHP 警告',
	$store_ok && r135_no_warnings());

$urlguard = (string) @file_get_contents($web . '/framework/lib/urlguard.php');
r135_check('商店主机快速拒绝正则定界符已修复（# 移入字符组不再失效）',
	strpos($urlguard, "preg_match('~[/\\\\\\\\?#@\\s]~', \$host)") !== false);
r135_check('urlguard 显式拒绝 192.0.2/198.18/224 等特殊网段与 IPv6 组播/文档前缀',
	strpos($urlguard, 'array(0xFFFFFF00, 0xC0000200)') !== false
	&& strpos($urlguard, 'array(0xFFFE0000, 0xC6120000)') !== false
	&& strpos($urlguard, 'array(0xF0000000, 0xE0000000)') !== false
	&& strpos($urlguard, '$bin[0] === "\\xff"') !== false
	&& strpos($urlguard, 'substr($bin, 0, 4) === "\\x20\\x01\\x0d\\xb8"') !== false);

/* ── 3. 请求 Host 严格校验（端口范围 / IPv6 字面量） ───────────── */
$runtime = (string) @file_get_contents($web . '/framework/runtime.php');
$fnHost = r135_extract_fn($runtime, 'ep_request_host');

if ($fnHost !== '') {
	eval($fnHost);

	$host_cases = array(
		array('panel.example.com:3312', 'panel.example.com:3312'),
		array('panel.example.com', 'panel.example.com'),
		array('[::1]:3312', '[::1]:3312'),
		array('127.0.0.1:3312', '127.0.0.1:3312'),
		array('panel.example.com:99999', ''),
		array('panel.example.com:0', ''),
		array('[::::]', ''),
		array('[::1]:70000', ''),
		array('evil<script>', ''),
	);

	foreach ($host_cases as $case) {
		$_SERVER['HTTP_HOST'] = $case[0];
		r135_reset_warnings();
		$got = ep_request_host();
		r135_check('ep_request_host(' . $case[0] . ') => ' . var_export($case[1], true),
			$got === $case[1] && r135_no_warnings());
	}
}
else {
	r135_check('runtime 提供 ep_request_host()', false);
}

/* ── 4. webapp::install 并发会话锁优化 ─────────────────────────── */
$webapp = (string) @file_get_contents($web . '/vhost/control/webapp.ctl.php');
$inst_start = strpos($webapp, 'public function install()');
$inst_body = $inst_start !== false ? substr($webapp, $inst_start, 12000) : '';
$p_post = strpos($inst_body, '$this->require_post()');
$p_rel = strpos($inst_body, 'ep_session_release_lock()');
$p_get = strpos($inst_body, "apicall('vhost', 'getNode'");
$p_reopen = strpos($inst_body, "function_exists('ep_session_start') && ep_session_start()");
$p_write = strpos($inst_body, "\$_SESSION['webapp_download'][getRole('vhost')");
$p_close = strpos($inst_body, 'session_write_close();');
r135_check('webapp::install step>=1 远程调用前释放会话锁、写下载标记前重开并写后关闭',
	$p_post !== false && $p_rel !== false && $p_get !== false
	&& $p_rel > $p_post && $p_rel < $p_get
	&& $p_reopen !== false && $p_write !== false && $p_close !== false
	&& $p_reopen < $p_write && $p_write < $p_close);

/* ── 5. UI：主题脚本 localStorage 容错与无障碍标签 ─────────────── */
foreach (array('admin/view/default/common/head.html', 'vhost/view/default/common/head.html') as $rel) {
	$t = (string) @file_get_contents($web . '/' . $rel);
	r135_check($rel . ' 首屏主题脚本对 localStorage 异常兜底',
		preg_match('/try\s*\{\s*theme\s*=\s*localStorage\.getItem\(\'ep-theme\'\)\s*\|\|\s*\'auto\';\s*\}\s*catch\s*\(e\)\s*\{\s*\}/', $t) === 1);
	r135_check($rel . ' 主题读写统一走 epThemeGet/epThemeSet 且更新 aria-label',
		strpos($t, 'function epThemeGet(){') !== false
		&& strpos($t, 'function epThemeSet(theme){') !== false
		&& strpos($t, "btn.setAttribute('aria-label', btnLabel);") !== false
		&& substr_count($t, 'localStorage.getItem') <= 2
		&& substr_count($t, 'localStorage.setItem') <= 1);
}

/* ── 6. 测试注册 ───────────────────────────────────────────────── */
$mk = (string) @file_get_contents($root . '/Makefile');
r135_check('第 135 轮测试已注册到 Makefile',
	strpos($mk, 'php tests/php/round135_audit_hardening_test.php') !== false);

restore_error_handler();
echo 'PHP round135_audit_hardening_test: PASS=' . $pass . ' FAIL=' . $fail . "\n";
exit($fail > 0 ? 1 : 0);
