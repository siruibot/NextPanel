<?php
/**
 * 第 128 轮：mTLS/代理凭据伪造头预设加固、补丁同步归档校验与 PHP 可靠性回归。
 *
 * 覆盖：
 *   - Web/CDN 预设新增 Proxy-Authorization、X-SSL-Client-*、X-Forwarded-Tls-Client-Cert、
 *     SSL_CLIENT_*、云身份补充头与安全页文案；
 *   - security-patch-sync.sh 拒绝链接/特殊文件归档、剥离 suid/sgid、拒绝符号链接配置/目录源；
 *   - np_ini_write 随机临时名 + 目标软链拒绝 + 数组内容安全降级；
 *   - ACME 证书目录软链拒绝/视图不可读守卫、phpset 缓存/扩展 ini 加锁、rewrites 读取降级。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r128_check($label, $actual, $expected = true)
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
	'Proxy-Authorization' => 'proxyauth',
	'X-SSL-Client-Cert' => 'xsslclientcert',
	'X-SSL-Client-Verify' => 'xsslclientverify',
	'X-SSL-Client-DN' => 'xsslclientdn',
	'X-Forwarded-Tls-Client-Cert' => 'xfwdtlsclientcert',
	'X-Client-Cert' => 'xclientcerthdr',
	'SSL_CLIENT_CERT' => 'sslclientcert',
	'SSL_CLIENT_S_DN' => 'sslclientdn',
	'X-MS-CLIENT-PRINCIPAL-NAME' => 'xmsprincipalname',
	'X-Amzn-Oidc-Identity' => 'xamznoidcidentity',
	'X-Goog-Authenticated-User-Id' => 'xgoogauthuserid',
	'X-Auth-Request-Preferred-Username' => 'xauthreqpref',
	'X-Remote-Groups' => 'xremotegroups',
	'X-Auth-Request-Roles' => 'xauthreqroles',
);
$hdrOk = true;

foreach ($hosts as $header => $key) {
	if (strpos($sec_src, "=> '$header'") === false
		|| strpos($cdn_src, "'secpreset_cdn_poison_{$key}_v1', '$header', 'xorig'") === false
		|| strpos($tpl_src, $header) === false) {
		$hdrOk = false;
	}
}

r128_check('Web/CDN 预设与安全页文案覆盖 mTLS/代理凭据/云身份补充头', $hdrOk);
r128_check('安全页明确说明 Proxy-Authorization 与 mTLS 证书伪造头拦截',
	strpos($tpl_src, 'Proxy-Authorization 代理凭据头拦截') !== false
	&& strpos($tpl_src, 'mTLS 客户端证书伪造头拦截') !== false);

/* ── php.ini 原子写可靠性 ─────────────────────────────────────── */
require_once $web . '/framework/lib/phpini.lib.php';

$tmp = rtrim(sys_get_temp_dir(), '/') . '/np_r128_' . getmypid() . '_' . mt_rand(1000, 9999);
@mkdir($tmp, 0700, true);
$ini = $tmp . '/php-test.ini';
$okWrite = np_ini_write($ini, "open_basedir = /tmp\n");
r128_check('np_ini_write 原子写入成功且内容完整',
	$okWrite === true && @file_get_contents($ini) === "open_basedir = /tmp\n"
	&& count(glob($ini . '.tmp.*')) === 0);
r128_check('np_ini_write 对数组内容安全返回 false 不抛 TypeError',
	np_ini_write($ini, array('x' => 'y')) === false);

$victim = $tmp . '/victim.ini';
@file_put_contents($victim, "safe\n");
$link = $tmp . '/php-link.ini';
@symlink($victim, $link);
r128_check('np_ini_write 拒绝写入符号链接目标',
	np_ini_write($link, "evil\n") === false && @file_get_contents($victim) === "safe\n");

@unlink($link);
@unlink($ini);
@unlink($victim);
@rmdir($tmp);

/* ── 控制器/脚本源码守卫 ─────────────────────────────────────── */
$acme_src = (string) @file_get_contents($web . '/admin/control/acmessl.ctl.php');
r128_check('ACME 证书目录跳过符号链接，视图校验 realDomain 与证书/私钥可读',
	strpos($acme_src, '!is_link($dir) && is_dir($dir) && file_exists($dir . \'/fullchain.cer\')') !== false
	&& strpos($acme_src, "if (\$realDomain === '' || strpos(\$realDomain, '..') !== false)") !== false
	&& strpos($acme_src, "if (\$crt === false || \$key === false || \$crt === '' || \$key === '')") !== false);

$phpset_src = (string) @file_get_contents($web . '/vhost/control/phpset.ctl.php');
r128_check('phpset FPM 缓存与扩展 ini 写入原子化（独占创建 + 分块写满）',
	strpos($phpset_src, "\$c_fp = @fopen(\$tmp, 'xb');") !== false
	&& strpos($phpset_src, "\$line_fp = @fopen(\$line_tmp, 'xb');") !== false
	&& strpos($phpset_src, '$c_written = ($c_off === $c_len && @fflush($c_fp) && @fclose($c_fp));') !== false
	&& strpos($phpset_src, '$line_ok = ($line_off === $line_len && @fflush($line_fp) && @fclose($line_fp));') !== false);

$rewrite_src = (string) @file_get_contents($web . '/vhost/control/rewrites.ctl.php');
r128_check('rewrites 读取 .htaccess/规则失败降级为空串',
	substr_count($rewrite_src, "\$content === false ? '' : \$content") >= 2);

$tool_src = (string) @file_get_contents($root . '/tools/security-patch-sync.sh');
r128_check('安全补丁脚本拒绝链接/特殊文件归档并剥离 suid/sgid',
	strpos($tool_src, "grep -qE '^[lhcbps]'") !== false
	&& strpos($tool_src, 'chmod -R a+rX,go-w,a-s "$stage"') !== false
	&& strpos($tool_src, '-L "$cfg_src"') !== false
	&& strpos($tool_src, 'if [[ -L "$PMA_BASE" ]]') !== false);
r128_check('安全补丁脚本 --check 不再在 pipefail 下用 grep -q 提前截断 docker ps',
	strpos($tool_src, 'mysql_names="$("$DOCKER_BIN" ps -a --format') !== false
	&& strpos($tool_src, 'grep -Fxq mysql8 <<< "$mysql_names"') !== false);

echo 'PHP mtls_reliability_r128_test: PASS=' . $pass . ' FAIL=' . $fail . "\n";
exit($fail > 0 ? 1 : 0);
