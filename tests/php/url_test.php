<?php
/**
 * tests/php/url_test.php —— 远程 URL 安全校验（urlguard）单元测试
 *
 * 零依赖：只 require 被测纯函数库本身，不引入框架 / Smarty / 数据库。
 * 运行：php tests/php/url_test.php   （失败时退出码非 0，供 Makefile / CI 捕获）
 *
 * 为什么需要这层单测：仓库原有测试以静态 grep 断言为主，只能证明「代码里有
 * 校验函数」，抓不到语义回归——例如有人把内网段判断里的 FILTER_FLAG_*
 * 删掉，静态断言仍可能通过。这里直接用真实返回值锁死行为。
 *
 * 用例全部使用 IP 字面量或畸形 URL，不依赖 DNS，离线 / CI 均可稳定运行。
 */

$root = dirname(__DIR__, 2);
require_once $root . '/data/kangle/nodewww/webftp/framework/lib/urlguard.php';

$pass = 0;
$fail = 0;

function check($label, $actual, $expected)
{
	global $pass, $fail;
	if ($actual === $expected) {
		$pass++;
		printf("[PASS] %s\n", $label);
	} else {
		$fail++;
		printf("[FAIL] %s\n  expected: %s\n  actual:   %s\n",
			$label,
			var_export($expected, true),
			var_export($actual, true));
	}
}

/* ── 应拒绝：非 HTTP(S) 协议 / 畸形地址 / 非字符串 ───────────── */
foreach (array(
	'',
	'file:///etc/passwd',
	'ftp://8.8.8.8/x',
	'gopher://8.8.8.8/',
	'//8.8.8.8/x',
	'http://',
	'not a url',
	'8.8.8.8',
) as $u) {
	check('ep_is_public_http_url(' . var_export($u, true) . ') === false',
		ep_is_public_http_url($u), false);
}
check('ep_is_public_http_url(null) === false', ep_is_public_http_url(null), false);
check('ep_is_public_http_url(array()) === false', ep_is_public_http_url(array()), false);

/* ── 应拒绝：user:pass@ 混淆写法 ────────────────────────────── */
check('userinfo 混淆被拒绝', ep_is_public_http_url('http://user:pass@8.8.8.8/'), false);

/* ── 应拒绝：私有 / 保留 / 回环 / 链路本地 / CGNAT / 0.0.0.0 ── */
foreach (array(
	'http://127.0.0.1/',
	'http://127.1.2.3/',
	'http://10.1.2.3/',
	'http://172.16.0.1/',
	'http://172.31.255.254/',
	'http://192.168.1.1/',
	'http://169.254.169.254/latest/meta-data/',
	'http://100.64.0.1/',
	'http://100.127.255.255/',
	'http://0.0.0.0/',
	'http://0.1.2.3/',
	'http://[::1]/',
	'http://[fe80::1]/',
	'http://[fc00::1]/',
	'http://[::ffff:127.0.0.1]/',
	// 内嵌私网 IPv4 的过渡前缀：PHP 过滤器不解析，需由 urlguard 复核。
	'http://[64:ff9b::a00:1]/',
	'http://[64:ff9b::c0a8:101]/',
	'http://[64:ff9b:1::a00:1]/',
	'http://[::7f00:1]/',
	'http://[::a00:1]/',
	'http://[2002:c0a8:101::1]/',
	'http://[2001:0:4136:e378:8000:63bf:7f00:1]/',
) as $u) {
	check('内网/保留地址被拒绝: ' . $u, ep_is_public_http_url($u), false);
}

/* ── 应放行：公网 IP 字面量，http / https / 大小写混合 ───────── */
foreach (array(
	'http://8.8.8.8/',
	'https://1.1.1.1/x',
	'HTTP://8.8.8.8/',
	'https://8.8.4.4:8443/path?q=1',
	'https://[2606:4700:4700::1111]/',
	'http://[2001:4860:4860::8888]/x',
	// 内嵌公网 IPv4 的过渡前缀应放行（只拒绝内嵌私网）。
	'http://[64:ff9b::808:808]/',
	'http://[2002:808:808::1]/',
	'http://[::808:808]/',
) as $u) {
	check('公网地址放行: ' . $u, ep_is_public_http_url($u), true);
}

/* ── 解析结果集校验：A/AAAA 混合时必须全部为公网 ─────────────── */
/* 真实 DNS 无法离线构造「公网 A + 私网 AAAA」的域名，这里直接覆盖被抽出的
 * 纯函数，锁死「任一结果非公网即拒绝」的语义，防止将来又改回「A 为空才查
 * AAAA」。 */
check('解析结果为空被拒绝', ep_url_ips_are_public(array()), false);
check('公网 IPv4 结果放行', ep_url_ips_are_public(array('8.8.8.8')), true);
check('公网 IPv6 结果放行', ep_url_ips_are_public(array('2606:4700:4700::1111')), true);
check('公网 IPv4 + 私网 IPv4 混合被拒绝',
	ep_url_ips_are_public(array('8.8.8.8', '10.0.0.1')), false);
check('公网 IPv4 + 私网 IPv6 混合被拒绝（SSRF 绕过）',
	ep_url_ips_are_public(array('8.8.8.8', 'fc00::1')), false);
check('公网 IPv6 + 回环 IPv6 混合被拒绝',
	ep_url_ips_are_public(array('2606:4700:4700::1111', '::1')), false);
check('CGNAT 地址被拒绝', ep_url_ips_are_public(array('100.64.0.1')), false);
check('0.0.0.0/8 地址被拒绝', ep_url_ips_are_public(array('0.1.2.3')), false);
check('NAT64 内嵌私网 IPv4 被拒绝',
	ep_url_ips_are_public(array('64:ff9b::a00:1')), false);
check('NAT64 内嵌公网 IPv4 放行',
	ep_url_ips_are_public(array('64:ff9b::808:808')), true);
check('6to4 内嵌私网 IPv4 被拒绝',
	ep_url_ips_are_public(array('2002:c0a8:101::1')), false);
check('IPv4-compatible 回环被拒绝',
	ep_url_ips_are_public(array('::7f00:1')), false);
check('本地 NAT64 前缀整体拒绝',
	ep_url_ips_are_public(array('64:ff9b:1::808:808')), false);
check('Teredo 前缀整体拒绝',
	ep_url_ips_are_public(array('2001:0:4136:e378:8000:63bf:3fff:fdd2')), false);

/* ── DNS 钉址：校验与连接必须共用同一份解析结果 ─────────────── */
$t = ep_http_target('https://example.com:8443/a', true, array('8.8.8.8', '1.1.1.1'));
check('公网域名生成 curl --resolve 目标', is_array($t) ? $t['resolve'] : false, 'example.com:8443:8.8.8.8');
check('钉址保留原 URL（SNI/证书主机名不变）', is_array($t) ? $t['url'] : false, 'https://example.com:8443/a');
check('钉址默认 HTTPS 端口', ep_http_target('https://example.com/', true, array('8.8.8.8'))['resolve'], 'example.com:443:8.8.8.8');
check('IPv6 钉址加方括号，避免 curl 参数歧义',
	ep_http_target('http://[2606:4700:4700::1111]/', true)['resolve'],
	'2606:4700:4700::1111:80:[2606:4700:4700::1111]');
check('公网 A + 私网 AAAA 整体拒绝，不挑公网结果连接',
	ep_http_target('http://example.com/', true, array('8.8.8.8', '::1')), false);
check('解析结果为空拒绝', ep_http_target('http://example.com/', true, array()), false);
check('伪造的非法解析结果拒绝', ep_http_target('http://example.com/', true, array('not-an-ip')), false);
check('节点迁移可显式允许内网，但仍生成钉址',
	ep_http_target('http://node.internal:3312/api/', false, array('10.0.0.8'))['resolve'],
	'node.internal:3312:10.0.0.8');
check('非公网模式仍拒绝非 HTTP 协议', ep_http_target('file:///etc/passwd', false, array('10.0.0.8')), false);
check('非公网模式仍拒绝 userinfo', ep_http_target('http://u:p@node.internal/', false, array('10.0.0.8')), false);

/* ── 第 135 轮：补齐 IETF 特殊用途网段，避免 SSRF 校验放行非公网地址 ── */
foreach (array(
	'224.0.0.1',
	'239.255.255.250',
	'198.18.0.1',
	'198.19.255.255',
	'192.0.0.9',
	'192.0.2.1',
	'192.88.99.1',
	'198.51.100.1',
	'203.0.113.1',
	'ff02::1',
	'ff05::1',
	'ff0e::1',
	'2001:db8::1',
	'100::1',
	'64:ff9b::e000:1',
	'2002:e000:1::1',
) as $ip) {
	check('特殊用途地址被拒绝: ' . $ip, ep_ip_is_public($ip), false);
}
check('公网 IPv4 仍放行', ep_ip_is_public('8.8.8.8'), true);
check('公网 IPv6 仍放行', ep_ip_is_public('2606:4700:4700::1111'), true);

/* ── 第 135 轮：应用商店主机校验（端口范围/主机标签/无告警） ───────── */
$store_warnings = array();
set_error_handler(function ($no, $str) use (&$store_warnings) {
	$store_warnings[] = $str;
	return true;
});
check('商店主机：正常域名放行', ep_webapp_store_host('mirror.example.com'), 'mirror.example.com');
check('商店主机：域名+端口放行', ep_webapp_store_host('mirror.example.com:8443'), 'mirror.example.com:8443');
check('商店主机：localhost 带端口放行', ep_webapp_store_host('localhost:3311'), 'localhost:3311');
check('商店主机：空串回落默认', ep_webapp_store_host(''), 'webapp.kanglesoft.com');
check('商店主机：端口越界拒绝', ep_webapp_store_host('mirror.example.com:99999'), '');
check('商店主机：端口 0 拒绝', ep_webapp_store_host('mirror.example.com:0'), '');
check('商店主机：非法标签拒绝', ep_webapp_store_host('-bad.example.com'), '');
check('商店主机：连续点拒绝', ep_webapp_store_host('a..b.example.com'), '');
check('商店主机：协议/路径拒绝', ep_webapp_store_host('http://evil.example'), '');
check('商店主机：含 @ 用户信息拒绝', ep_webapp_store_host('user@evil.example'), '');
restore_error_handler();
check('商店主机校验全程不产生 PHP 警告（修复定界符未转义）', count($store_warnings), 0);

/* ── 汇总 ─────────────────────────────────────────────────── */
printf("\n----------------------------------------------\n");
printf("PHP url_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
