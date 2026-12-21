<?php
/**
 * 第 129 轮：访问令牌/mTLS 补充伪造头预设与临时缓存原子写可靠性回归。
 *
 * 覆盖：
 *   - Web/CDN 预设新增 X-Auth-Request-Access-Token/Id-Token、X-Forwarded-Access-Token/
 *     Id-Token、X-SSL-Client-Serial/I-DN、X-Forwarded-Client-Cert-Chain、X-Original-Email/
 *     X-Remote-Email 及安全页文案；
 *   - ep_asset_version_cached() 使用随机临时名 + LOCK_EX + 0600 写入且无残留；
 *   - phpset 站点 ini 临时名随机化/rename 失败清理/mtime 竞态降级；
 *   - modules/php 版本缓存 mtime/读取守卫与 LOCK_EX；certpair 拒绝临时路径符号链接。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r129_check($label, $actual, $expected = true)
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

$sec_src = (string) @file_get_contents($web . '/framework/api/secpreset.api.php');
$cdn_src = (string) @file_get_contents($web . '/framework/api/cdnpreset.api.php');
$tpl_src = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
$hosts = array(
	'X-Auth-Request-Access-Token' => 'xauthreqtoken',
	'X-Auth-Request-Id-Token' => 'xauthreqidtoken',
	'X-Forwarded-Access-Token' => 'xfwdtoken',
	'X-Forwarded-Id-Token' => 'xfwdidtoken',
	'X-SSL-Client-Serial' => 'xsslclientserial',
	'X-SSL-Client-I-DN' => 'xsslclientidn',
	'X-Forwarded-Client-Cert-Chain' => 'xfwdcertchain',
	'X-Original-Email' => 'xorigemail',
	'X-Remote-Email' => 'xremoteemail',
);
$ok = true;

foreach ($hosts as $header => $key) {
	if (strpos($sec_src, "=> '$header'") === false
		|| strpos($cdn_src, "'secpreset_cdn_poison_${key}_v1', '$header', 'xorig'") === false
		|| strpos($tpl_src, $header) === false) {
		$ok = false;
	}
}

r129_check('Web/CDN 预设与模板覆盖访问令牌/mTLS 补充/邮箱身份头', $ok);

require_once $web . '/framework/lib/assetver.php';

$tmp = rtrim(sys_get_temp_dir(), '/') . '/np_r129_' . getmypid() . '_' . mt_rand(1000, 9999);
@mkdir($tmp . '/js', 0777, true);
@file_put_contents($tmp . '/js/app.js', 'x');
@touch($tmp . '/js/app.js', 1700000000);
$cache = $tmp . '/assetver.cache';
$ver = ep_asset_version_cached($cache, array($tmp . '/js'), array(), 'tag', 60);
r129_check('ep_asset_version_cached 计算正确并落盘缓存',
	$ver === 1700000000 && is_file($cache) && substr_count((string) @file_get_contents($cache), '"ver"') === 1);
r129_check('资源缓存文件权限 0600 且无临时文件残留',
	(@fileperms($cache) & 0777) === 0600 && count(glob($tmp . '/assetver.cache.tmp.*')) === 0);
@unlink($cache);
@unlink($tmp . '/js/app.js');
@rmdir($tmp . '/js');
@rmdir($tmp);

$phpset_src = (string) @file_get_contents($web . '/vhost/control/phpset.ctl.php');
r129_check('phpset 站点 ini 临时名随机化并在 rename 失败时清理',
	substr_count($phpset_src, "getmypid().'.'.(function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999))") >= 5
	&& strpos($phpset_src, "if(\$ini_ok && @rename(\$tmp, \$ini_file)) \$tmp = '';") !== false
	&& strpos($phpset_src, "\$ini_file.'.tmp.'.getmypid();") === false);
r129_check('phpset FPM 扩展缓存读取对 mtime/读取失败安全降级',
	strpos($phpset_src, '$cache_mtime = $cache_file !== \'\' ? @filemtime($cache_file) : false;') !== false
	&& strpos($phpset_src, '$data = is_string($cache_raw) ? @json_decode($cache_raw, true) : null;') !== false);

$php_src = (string) @file_get_contents($web . '/modules/php/php.php');
r129_check('php 模块版本缓存 mtime/读取守卫与 LOCK_EX',
	strpos($php_src, '$cache_mtime = $cache_file !== \'\' ? @filemtime($cache_file) : false;') !== false
	&& strpos($php_src, '$data = is_string($cache_raw) ? @json_decode($cache_raw, true) : null;') !== false
	&& strpos($php_src, "fopen(\$tmp, 'xb')") !== false
	&& strpos($php_src, '$poff !== strlen($payload)') !== false);

$certpair_src = (string) @file_get_contents($web . '/framework/lib/certpair.php');
r129_check('certpair 写入前拒绝临时路径符号链接',
	strpos($certpair_src, 'if (is_link($crt_tmp) || is_link($key_tmp))') !== false
	&& strpos($certpair_src, "return 'write_crt';") !== false);

$assetver_src = (string) @file_get_contents($web . '/framework/lib/assetver.php');
r129_check('assetver 缓存随机临时名 + 独占创建分块写满 + 0600',
	strpos($assetver_src, "function_exists('random_int') ? random_int(1000, 999999)") !== false
	&& strpos($assetver_src, "fopen(\$tmp, 'xb')") !== false
	&& strpos($assetver_src, '$written !== $len') !== false
	&& strpos($assetver_src, '@chmod($tmp, 0600)') !== false);

echo 'PHP round129_temp_cache_test: PASS=' . $pass . ' FAIL=' . $fail . "\n";
exit($fail > 0 ? 1 : 0);
