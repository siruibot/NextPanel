<?php
/**
 * 第 142 轮：CDN 边缘 Host/伪造 Host 黑名单严格化、模板未定义索引消除、
 * CSS 过渡属性收敛与顶部进度条 rAF 合帧回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r142_check($label, $actual, $expected = true)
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

function r142_file($path)
{
	return (string) @file_get_contents($path);
}

$cdn = r142_file($web . '/framework/api/cdnpreset.api.php');
$head = r142_file($web . '/admin/view/default/common/head.html');
$css = r142_file($web . '/style/ep-theme.css');
$pub = r142_file($web . '/style/public.js');

/* ---------- CDN 边缘：Host / X-Forwarded-Host / X-Forwarded-Server 严格化 ---------- */
r142_check(
	'cdnpreset 定义严格主机名标签正则',
	strpos($cdn, '$cdnHostLabel = \'[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\';') !== false
);
r142_check(
	'cdnpreset 主机名拼接不使用宽松点号字符集',
	strpos($cdn, "\$cdnHostName = '(?:' . \$cdnHostLabel . '\\.)*' . \$cdnHostLabel;") !== false
);
r142_check(
	'cdnpreset Host 头黑名单限制端口为 1-65535',
	strpos($cdn, "\$cdnHostItem = '(?:' . \$cdnHostName . '(?::' . \$cdnPortNum . ')?|\\[[0-9A-Fa-f:]+\\](?::' . \$cdnPortNum . ')?)';") !== false
);
r142_check(
	'cdnpreset X-Forwarded-Server 黑名单限制端口',
	strpos($cdn, "\$cdnSrvItem = '(?:' . \$cdnHostName . '(?::' . \$cdnPortNum . ')?|\\[[0-9A-Fa-f:]+\\](?::' . \$cdnPortNum . ')?)';") !== false
);
r142_check(
	'cdnpreset 不再保留旧宽松主机/端口正则',
	strpos($cdn, '[A-Za-z0-9._-]{0,251}') === false
		&& strpos($cdn, '(?::[0-9]{1,5})?') === false
);

/* ---------- 模板：$smarty.get 访问必须带 default，杜绝 PHP 8 未定义索引告警 ---------- */
r142_check(
	'head.html 查询参数读取带 default 兜底',
	strpos($head, "(\$smarty.get.c|default:'' == 'session'") !== false
		&& strpos($head, "(\$smarty.get.a|default:'' == 'loginForm' || \$smarty.get.a|default:'' == 'login')") !== false
);
r142_check(
	'head.html 不再直接比较 $smarty.get.c',
	strpos($head, "(\$smarty.get.c == 'session'") === false
);

/* ---------- CSS：过渡收敛到具体属性，避免 transition: all 触发全属性重算 ---------- */
r142_check('ep-theme.css 无 transition: all', preg_match('/transition:\s*all\b/', $css) === 0);
r142_check(
	'.sidebar-close / .ep-sidebar-nav / 按钮 / 表单 / checkbox / .ep-switch / .quick-action-btn 使用具体属性过渡',
	strpos($css, 'transition: background-color 0.15s ease, color 0.15s ease;') !== false
		&& strpos($css, 'transition: color 0.15s ease, background-color 0.15s ease, border-color 0.15s ease;') !== false
		&& strpos($css, 'transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, box-shadow 0.15s ease;') !== false
		&& strpos($css, 'transition: border-color 0.15s ease, box-shadow 0.15s ease, background-color 0.15s ease;') !== false
		&& strpos($css, 'transition: border-color 0.15s ease, background-color 0.15s ease;') !== false
);

/* ---------- 进度条：setInterval 改 requestAnimationFrame 合帧 + 隐藏页暂停 ---------- */
$pubN = str_replace("\r\n", "\n", $pub);
r142_check('public.js 进度条使用 requestAnimationFrame', strpos($pubN, 'progressRaf = window.requestAnimationFrame(tick);') !== false);
r142_check('public.js 进度条不再用 setInterval 驱动', strpos($pubN, 'progressTimer') === false && strpos($pubN, 'window.setInterval(function () {') === false);
r142_check('public.js 进度条在隐藏页跳过样式更新并保留 rAF 链', strpos($pubN, 'if (!progressEl || !document.body.contains(progressEl) || document.hidden) {') !== false);
r142_check('public.js 进度条收尾取消 rAF', strpos($pubN, "function finishProgress() {\n\t\tif (progressRaf) {\n\t\t\twindow.cancelAnimationFrame(progressRaf);\n\t\t\tprogressRaf = null;\n\t\t}") !== false);

echo "\nResult: {$pass} PASS, {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
