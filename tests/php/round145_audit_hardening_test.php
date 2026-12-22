<?php
/**
 * 第 145 轮：全局 AJAX/fetch 超时兜底（防挂死占满浏览器并发连接）、
 * 产品售卖表单属性注入转义、防 CC 挑战页跨源资源策略补齐。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r145_check($label, $actual, $expected = true)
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

$csrf = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/style/csrf.js'));
$csrf2 = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/admin/view/default/common/csrf.js'));
$common = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/style/common.js'));
$sell = (string) @file_get_contents($web . '/admin/view/default/vhostproduct/sell.html');
$sec = (string) @file_get_contents($web . '/framework/api/secpreset.api.php');

/* ── 1. 全局 AJAX 超时兜底（可用性/流畅性） ─────────────────── */
r145_check('csrf.js 全局 ajaxPrefilter 为未声明 timeout 的请求补 15s 默认超时',
	strpos($csrf, 'window.jQuery.ajaxPrefilter(function (options, originalOptions, jqXHR)') !== false
	&& strpos($csrf, 'if (!options.timeout) {') !== false
	&& strpos($csrf, 'options.timeout = 15000;') !== false);
r145_check('admin 端副本 csrf.js 同步具备默认超时兜底',
	strpos($csrf2, 'if (!options.timeout) {') !== false
	&& strpos($csrf2, 'options.timeout = 15000;') !== false);
r145_check('csrf.js 仍保留原生 form.submit() 注入与 HTMLFormElement 字面',
	strpos($csrf, 'HTMLFormElement.prototype.submit') !== false
	&& strpos($csrf2, 'HTMLFormElement.prototype.submit') !== false);
r145_check('common.js ep_post_json 用 AbortController 15s 超时并区分超时文案',
	preg_match('/function ep_post_json\(url, fields, done\)/', $common) === 1
	&& strpos($common, 'new AbortController()') !== false
	&& strpos($common, 'controller.abort();') !== false
	&& strpos($common, "setTimeout(function () {") !== false
	&& strpos($common, '请求超时，请刷新后重试') !== false
	&& strpos($common, 'AbortError') !== false);
r145_check('common.js fetch 携带 signal 且成功/失败都清理定时器',
	strpos($common, 'signal: controller ? controller.signal : undefined') !== false
	&& strpos($common, 'clearTimeout(timer);') !== false);

/* ── 2. UI：产品售卖表单属性注入转义 ────────────────────────── */
r145_check('sell.html 运行用户/组输入框转义（防属性注入 XSS）',
	strpos($sell, "value='{{\$vhost.uid|escape}}'") !== false
	&& strpos($sell, "value='{{\$vhost.gid|escape}}'") !== false);
r145_check('sell.html 网站路径保持原有转义口径',
	strpos($sell, "value='{{\$vhost.doc_root|escape}}'") !== false);

/* ── 3. 安全预设：防 CC 挑战页抗跨源资源嵌入 ─────────────────── */
$challenge = '';

if (preg_match('/public function challengeHtml\(\)\s*\{\s*return "([^"]*)";/s', $sec, $m)) {
	$challenge = $m[1];
}

r145_check('challengeHtml 补齐 Cross-Origin-Resource-Policy',
	$challenge !== ''
	&& strpos($challenge, 'Cross-Origin-Resource-Policy: same-origin') !== false);
r145_check('challengeHtml 保持 CDATA 安全（不含 ]]>）且保留挑战脚本与既有安全头',
	$challenge !== ''
	&& strpos($challenge, ']]>') === false
	&& strpos($challenge, 'cbk_defender_') !== false
	&& strpos($challenge, 'X-Frame-Options: SAMEORIGIN') !== false
	&& strpos($challenge, "Content-Security-Policy: default-src 'none'") !== false);

echo "\nResult: {$pass} PASS, {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
