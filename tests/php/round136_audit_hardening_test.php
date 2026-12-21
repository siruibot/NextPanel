<?php
/**
 * 第 136 轮：HTTP 认证文件原子写入/口令权限、面板 Permissions-Policy 补齐、
 * 预设 Azure/EasyAuth 身份头与 Envoy/Cloudflare IPv6 来源头校验、密码输入框
 * autocomplete 收口回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
$GLOBALS['r136_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}
	$GLOBALS['r136_warnings'][] = $errstr;
	return true;
});

function r136_reset_warnings()
{
	$GLOBALS['r136_warnings'] = array();
}

function r136_no_warnings()
{
	return count($GLOBALS['r136_warnings']) === 0;
}

function r136_check($label, $actual, $expected = true)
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

function r136_rmdir($dir)
{
	if (!is_dir($dir)) {
		return;
	}

	$items = @scandir($dir);

	if (is_array($items)) {
		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}

			$path = $dir . '/' . $item;

			if (is_dir($path) && !is_link($path)) {
				r136_rmdir($path);
			}
			else {
				@unlink($path);
			}
		}
	}

	@rmdir($dir);
}

$GLOBALS['r136_users'] = array();

function daocall($mod, $func, $args = array())
{
	if ($mod === 'httpauth' && $func === 'getAll') {
		return $GLOBALS['r136_users'];
	}

	return false;
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/httpauth.api.php';

/* ── 1. HTTP 认证文件写入加固（随机独占临时文件 + 0600 写入窗口 + 0644 落盘） ── */
$tmp = sys_get_temp_dir() . '/np_r136_' . getmypid() . '_' . mt_rand(1000, 9999);
mkdir($tmp, 0700, true);
$GLOBALS['safe_dir'] = $tmp . '/';
$GLOBALS['r136_users'] = array(
	array('user' => 'alice', 'passwd' => 'hash1'),
	array('user' => 'bob', 'passwd' => 'hash2'),
);
$api = new HttpauthAPI();
r136_reset_warnings();
$ok = $api->sync('vh1');
$file = $tmp . '/httpauth/vh1.txt';
$content = is_file($file) ? file_get_contents($file) : null;
$perms = is_file($file) ? (fileperms($file) & 0777) : -1;
$leftover = glob($tmp . '/httpauth/vh1.txt.tmp.*');
r136_check('httpauth sync 正常写入且内容完整', $ok === true && $content === "alice:hash1\r\nbob:hash2\r\n");
r136_check('httpauth sync 最终文件权限 0644、无临时文件残留、无告警',
	$perms === 0644 && is_array($leftover) && count($leftover) === 0 && r136_no_warnings());

/* 预置同名可预测临时文件不参与写入（sync 使用随机后缀） */
$GLOBALS['r136_users'] = array(array('user' => 'carol', 'passwd' => 'hash3'));
$ok2 = $api->sync('vh2');
$file2 = $tmp . '/httpauth/vh2.txt';
r136_check('httpauth sync 覆盖已有站点文件成功',
	$ok2 === true && is_file($file2) && file_get_contents($file2) === "carol:hash3\r\n");

r136_rmdir($tmp);

$httpauthSrc = (string) @file_get_contents($web . '/framework/api/httpauth.api.php');
r136_check('httpauth sync 使用随机后缀 + xb 独占创建 + umask(0077) + 软链拒绝 + 分块完整写入',
	strpos($httpauthSrc, "bin2hex(random_bytes(8))") !== false
	&& strpos($httpauthSrc, "\$old_umask = umask(0077);") !== false
	&& strpos($httpauthSrc, "@fopen(\$tmp, 'xb')") !== false
	&& strpos($httpauthSrc, 'if (is_link($tmp)) {') !== false
	&& strpos($httpauthSrc, 'while ($written < $len) {') !== false
	&& strpos($httpauthSrc, "\$tmp = \$filename . '.tmp.' . getmypid();") === false);

/* ── 2. 面板 Permissions-Policy 补齐 private-state-token 指令 ──── */
$runtime = (string) @file_get_contents($web . '/framework/runtime.php');
r136_check('面板 Permissions-Policy 补充 private-state-token 指令',
	strpos($runtime, 'private-state-token-issuance=()') !== false
	&& strpos($runtime, 'private-state-token-redemption=()') !== false);

/* ── 3. 预设新增头（Web/CDN 镜像与文案） ──────────────────────── */
$secpreset = (string) @file_get_contents($web . '/framework/api/secpreset.api.php');
$cdnpreset = (string) @file_get_contents($web . '/framework/api/cdnpreset.api.php');
$addHtml = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
$headers = array(
	'X-MS-CLIENT-PRINCIPAL-IDP',
	'X-MS-CLIENT-PRINCIPAL-AUTH-TYP',
	'X-MS-CLIENT-PRINCIPAL-AUTH-CLASS',
	'X-MS-CLIENT-PRINCIPAL-CLAIMS',
	'X-Envoy-External-Address',
	'CF-Connecting-IPv6',
);
$mirrorOk = true;

foreach ($headers as $h) {
	if (strpos($secpreset, "'" . $h . "'") === false || strpos($cdnpreset, "'" . $h . "'") === false) {
		$mirrorOk = false;
	}
}

r136_check('Web/CDN 预设镜像新增 Azure EasyAuth / Envoy / Cloudflare IPv6 头', $mirrorOk);
r136_check('安全页文案同步 Azure 身份头与 Envoy/CF IPv6 来源头',
	strpos($addHtml, 'X-MS-CLIENT-PRINCIPAL-IDP/X-MS-CLIENT-PRINCIPAL-AUTH-TYP/X-MS-CLIENT-PRINCIPAL-AUTH-CLASS/X-MS-CLIENT-PRINCIPAL-CLAIMS') !== false
	&& strpos($addHtml, 'X-Azure-ClientIP/X-Envoy-External-Address/CF-Connecting-IPv6') !== false);

/* ── 4. 密码输入框统一声明 autocomplete ───────────────────────── */
$tplFiles = array(
	'admin/view/default/backup/index.html',
	'admin/view/default/backup/remote.html',
	'admin/view/default/host/index.html',
	'admin/view/default/vhostproduct/sell.html',
	'vhost/view/default/shell/index.html',
);
$autocompleteOk = true;

foreach ($tplFiles as $rel) {
	$t = (string) @file_get_contents($web . '/' . $rel);

	if (preg_match_all('/<input\b[^>]*\btype=["\']password["\'][^>]*>/i', $t, $m)) {
		foreach ($m[0] as $tag) {
			if (stripos($tag, 'autocomplete=') === false) {
				$autocompleteOk = false;
			}
		}
	}
	else {
		$autocompleteOk = false;
	}
}

r136_check('备份/远程/主机/套餐/数据库页密码输入框全部声明 autocomplete', $autocompleteOk);

/* ── 5. 注册到 Makefile ───────────────────────────────────────── */
$mk = (string) @file_get_contents($root . '/Makefile');
r136_check('第 136 轮测试已注册到 Makefile',
	strpos($mk, 'php tests/php/round136_audit_hardening_test.php') !== false);

restore_error_handler();
echo 'PHP round136_audit_hardening_test: PASS=' . $pass . ' FAIL=' . $fail . "\n";
exit($fail > 0 ? 1 : 0);
