<?php
/**
 * 第 133 轮：补丁同步脚本 pipefail 误判修复、开关原子写入、目录权限低负载优化
 * 与 mTLS 指纹/调试详情头防护回归。
 *
 * 覆盖：
 *   - 安全补丁脚本归档清单先落盘再匹配，避免 `tar | grep -q` 在 pipefail 下因
 *     SIGPIPE 返回 141 而漏判链接/特殊文件；PHP EOL 判定不再用 `printf | grep -q`；
 *   - 安全补丁开关四键一次性原子写入 + 调度失败整体回滚 + 并发操作串行锁；
 *   - tpl/php/login_guard/safe_webapp 高频 chmod 增加权限预检（权限已满足不再
 *     每请求修改 inode）；
 *   - Web/CDN 预设新增 mTLS 指纹/SAN/DN 伪造头拦截与调试堆栈/PHP 错误详情头剥离，
 *     安全页文案同步。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r133_check($label, $actual, $expected = true)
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

$tool = (string) @file_get_contents($root . '/tools/security-patch-sync.sh');
r133_check('补丁归档清单先完整落盘再匹配链接/特殊文件（消除 pipefail SIGPIPE 漏判）',
	strpos($tool, 'local verbose_file="$PMA_TMP/entries.verbose.txt"') !== false
	&& strpos($tool, 'if ! tar -tvzf "$archive" >"$verbose_file" 2>/dev/null; then') !== false
	&& strpos($tool, 'if grep -qE \'^[lhcbps]\' "$verbose_file"; then') !== false
	&& strpos($tool, 'tar -tvzf "$archive" 2>/dev/null | grep -qE') === false);
r133_check('PHP EOL 判定改用字符串匹配与 here-string，不再用 printf | grep -q',
	strpos($tool, 'if [[ "$out" == *EOL* ]]') !== false
	&& strpos($tool, '! grep -qE \'重建 .* 失败|Docker 不可用|未找到 docker compose|重建后未在\' <<< "$out"') !== false
	&& strpos($tool, "printf '%s' \"\$out\" | grep -q") === false);
r133_check('安全补丁开关四键一次性原子写入并保留其余 .env 配置',
	strpos($tool, 'write_env_switches() {') !== false
	&& strpos($tool, 'if ! write_env_switches "$val" "$val" "$val" "$val" "$ENV_FILE"; then') !== false
	&& strpos($tool, 'dotenv_set SECURITY_PATCH_SYNC "$val" "$ENV_FILE"') === false
	&& strpos($tool, 'grep -v -E \'^[[:space:]]*(SECURITY_PATCH_SYNC|PHP_SECURITY_SYNC|MYSQL_SECURITY_SYNC|PHPMYADMIN_SECURITY_SYNC)[[:space:]]*=\'') !== false);
r133_check('调度失败时原子回滚四键并串行化并发开关请求',
	strpos($tool, 'write_env_switches "${old_master:-1}" "${old_php:-1}" "${old_mysql:-1}" "${old_pma:-1}" "$ENV_FILE" || true') !== false
	&& strpos($tool, 'flock -w 15 8') !== false
	&& strpos($tool, 'security-patch-config.lock') !== false);

$tpl_src = (string) @file_get_contents($web . '/framework/tpl.php');
$php_src = (string) @file_get_contents($web . '/modules/php/php.php');
$guard_src = (string) @file_get_contents($web . '/framework/login_guard.php');
$webapp_src = (string) @file_get_contents($web . '/framework/safe_webapp.php');
r133_check('资源缓存目录与 PHP 版本缓存目录权限命中后不再每请求 chmod',
	strpos($tpl_src, '$asset_cache_perms = @fileperms($asset_cache_dir);') !== false
	&& strpos($tpl_src, 'if ($asset_cache_perms === false || ($asset_cache_perms & 07777) !== 0700) {') !== false
	&& strpos($php_src, '$cache_dir_perms = @fileperms($cache_dir);') !== false
	&& strpos($php_src, 'if ($cache_dir_perms === false || ($cache_dir_perms & 07777) !== 0700) {') !== false);
r133_check('登录节流目录与 webapp 目录权限预检（避免高频 chmod syscall）',
	strpos($guard_src, '$base_perms = @fileperms($base);') !== false
	&& strpos($guard_src, '$dir_perms = @fileperms($dir);') !== false
	&& strpos($webapp_src, 'if (($mode & 07777) !== 0700) {') !== false);

$sec_src = (string) @file_get_contents($web . '/framework/api/secpreset.api.php');
$cdn_src = (string) @file_get_contents($web . '/framework/api/cdnpreset.api.php');
$add_src = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
$new_headers = array(
	'X-SSL-Client-Fingerprint' => 'xsslclientfpr',
	'X-SSL-Client-Cert-Fingerprint' => 'xsslclientcertfpr',
	'X-Client-Cert-Fingerprint' => 'xclientcertfpr',
	'X-Forwarded-Client-Cert-Fingerprint' => 'xfwdcertfpr',
	'X-SSL-Client-San' => 'xsslclientsan',
	'X-Client-Cert-DN' => 'xclientcertdn',
);
$poison_ok = true;
foreach ($new_headers as $header => $key) {
	if (strpos($sec_src, "=> '$header'") === false
		|| strpos($cdn_src, "'secpreset_cdn_poison_{$key}_v1', '$header', 'xorig'") === false
		|| strpos($add_src, $header) === false) {
		$poison_ok = false;
	}
}
r133_check('Web/CDN 预设与模板覆盖 mTLS 指纹/SAN/DN 伪造头并聚合到已有特性', $poison_ok);
$new_resp = array(
	'X-Debug-Trace',
	'X-Exception-Trace',
	'X-Error-Stack',
	'X-Php-Error',
	'X-Php-Error-Message',
	'X-Php-Error-File',
	'X-Php-Error-Line',
);
$resp_ok = true;
foreach ($new_resp as $header) {
	if (strpos($sec_src, "'$header'") === false
		|| strpos($cdn_src, "'$header'") === false
		|| strpos($add_src, $header) === false) {
		$resp_ok = false;
	}
}
r133_check('Web/CDN 响应加固与模板覆盖调试堆栈/PHP 错误详情剥离', $resp_ok);
r133_check('新增污染头仍聚合到 poison_headers / xorig 既有特性（不改变功能计数）',
	strpos($sec_src, "\$this->applyFeatureState(\$res, 'poison_headers'") !== false
	&& strpos($cdn_src, "'secpreset_cdn_poison_xsslclientfpr_v1', 'X-SSL-Client-Fingerprint', 'xorig'") !== false);

$mk = (string) @file_get_contents($root . '/Makefile');
r133_check('第 133 轮测试已注册到 Makefile',
	strpos($mk, 'php tests/php/round133_patch_stability_test.php') !== false);

echo 'PHP round133_patch_stability_test: PASS=' . $pass . ' FAIL=' . $fail . "\n";
exit($fail > 0 ? 1 : 0);
