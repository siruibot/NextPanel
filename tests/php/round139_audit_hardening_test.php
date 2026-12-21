<?php
/**
 * 第 139 轮：临时配置独占写入加固、健康探测锁目录属性校验与 UI 弹层无障碍/滚动锁回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r139_check($label, $actual, $expected = true)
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

function r139_extract($src, $needle)
{
	$start = strpos($src, $needle);

	if ($start === false) {
		return '';
	}

	$open = strpos($src, '{', $start);
	$depth = 0;
	$len = strlen($src);

	for ($i = $open; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		elseif ($src[$i] === '}') {
			--$depth;

			if ($depth === 0) {
				return substr($src, $start, $i - $start + 1);
			}
		}
	}

	return '';
}

function r139_rmtree($dir)
{
	if (!is_dir($dir) || is_link($dir)) {
		@unlink($dir);
		return;
	}

	$dh = @opendir($dir);

	if ($dh) {
		while (($f = readdir($dh)) !== false) {
			if ($f === '.' || $f === '..') {
				continue;
			}

			r139_rmtree($dir . '/' . $f);
		}

		closedir($dh);
	}

	@rmdir($dir);
}

/* ── 1. 健康探测运行锁：源码承诺落到代码并保持独占 ─────────────── */
$hp = (string) @file_get_contents($web . '/framework/api/healthprobe.api.php');
r139_check('healthprobe 锁目录校验符号链接/世界可写/属主，锁文件拒绝软链与硬链接',
	strpos($hp, 'if (!is_array($dst) || @is_link($dir))') !== false
	&& strpos($hp, "if ((\$dst['mode'] & 0002) !== 0)") !== false
	&& strpos($hp, 'posix_geteuid()') !== false
	&& strpos($hp, 'if (@is_link(self::LOCK_FILE))') !== false
	&& strpos($hp, "intval(\$fst['nlink']) !== 1") !== false);
r139_check('healthprobe cron 写入随机临时名、独占创建、分块写满并校验 flush/close',
	strpos($hp, "\$tmp = self::CRON_FILE . '.tmp.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));") !== false
	&& strpos($hp, "\$fp = @fopen(\$tmp, 'xb');") !== false
	&& strpos($hp, 'while ($written < $len)') !== false
	&& strpos($hp, '!== strlen($msg)') !== false);

$lockMethod = r139_extract($hp, 'private function acquireRunLock(');
$lockMethod = preg_replace('/^\s*private\s+function/', 'public function', $lockMethod, 1);
$r139Base = sys_get_temp_dir() . '/ep_r139_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($r139Base, 0700, true);

if ($lockMethod !== '') {
	$r139D1 = $r139Base . '/ok';
	@mkdir($r139D1, 0700, true);
	$m1 = str_replace('self::LOCK_FILE', var_export($r139D1 . '/healthprobe.lock', true), $lockMethod);
	eval('class R139LockOk { ' . $m1 . ' }');
	$p1 = new R139LockOk();
	$fp1 = $p1->acquireRunLock();
	r139_check('healthprobe 正常目录获取独占锁且权限 0600',
		is_resource($fp1) && ((@fileperms($r139D1 . '/healthprobe.lock') & 0777) === 0600));
	r139_check('healthprobe 同进程重复获取失败（互斥）', $p1->acquireRunLock() === false);

	if (is_resource($fp1)) {
		@flock($fp1, LOCK_UN);
		@fclose($fp1);
	}

	$r139D2 = $r139Base . '/symlink';
	@mkdir($r139D2, 0700, true);
	@file_put_contents($r139D2 . '/real', 'x');
	@symlink($r139D2 . '/real', $r139D2 . '/healthprobe.lock');
	$m2 = str_replace('self::LOCK_FILE', var_export($r139D2 . '/healthprobe.lock', true), $lockMethod);
	eval('class R139LockSym { ' . $m2 . ' }');
	$p2 = new R139LockSym();
	r139_check('healthprobe 锁文件被预置为软链时失败关闭', $p2->acquireRunLock() === false);

	$r139D3 = $r139Base . '/world';
	@mkdir($r139D3, 0700, true);
	@chmod($r139D3, 0777);
	$m3 = str_replace('self::LOCK_FILE', var_export($r139D3 . '/healthprobe.lock', true), $lockMethod);
	eval('class R139LockWorld { ' . $m3 . ' }');
	$p3 = new R139LockWorld();
	r139_check('healthprobe 锁目录世界可写时失败关闭', $p3->acquireRunLock() === false);
	@chmod($r139D3, 0700);

	$r139D4 = $r139Base . '/hardlink';
	@mkdir($r139D4, 0700, true);
	@file_put_contents($r139D4 . '/healthprobe.lock', 'x');
	@link($r139D4 . '/healthprobe.lock', $r139D4 . '/alias');
	$m4 = str_replace('self::LOCK_FILE', var_export($r139D4 . '/healthprobe.lock', true), $lockMethod);
	eval('class R139LockHard { ' . $m4 . ' }');
	$p4 = new R139LockHard();
	r139_check('healthprobe 锁文件存在硬链接（nlink>1）时失败关闭', $p4->acquireRunLock() === false);
}

/* ── 2. 证书/私钥临时文件独占创建并分块校验 ─────────────────────── */
$cp = (string) @file_get_contents($web . '/framework/lib/certpair.php');
r139_check('certpair 证书与私钥临时文件均独占创建、分块写满并校验 flush/close',
	strpos($cp, "\$fp = @fopen(\$crt_tmp, 'xb');") !== false
	&& strpos($cp, "\$fp = @fopen(\$key_tmp, 'xb');") !== false
	&& strpos($cp, 'while ($written < $len)') !== false
	&& strpos($cp, '@fflush($fp)') !== false);

if (function_exists('ep_replace_cert_pair') || is_file($web . '/framework/lib/certpair.php')) {
	require_once $web . '/framework/lib/certpair.php';
	$r139CertDir = $r139Base . '/cert';
	@mkdir($r139CertDir, 0700, true);
	$ret = ep_replace_cert_pair($r139CertDir . '/ssl.crt', $r139CertDir . '/ssl.key',
		"-----BEGIN CERTIFICATE-----\nZZZ\n-----END CERTIFICATE-----\n",
		"-----BEGIN PRIVATE KEY-----\nPPP\n-----END PRIVATE KEY-----\n");
	r139_check('certpair 独占创建路径功能正常，私钥仍为 0600',
		$ret === '' && (@fileperms($r139CertDir . '/ssl.key') & 0777) === 0600
		&& strpos((string) @file_get_contents($r139CertDir . '/ssl.key'), 'PPP') !== false);
}

$sec = (string) @file_get_contents($web . '/admin/control/security.ctl.php');
r139_check('security ssl 证书/私钥临时文件独占创建并分块校验，保留 umask 与私钥 chmod 门禁',
	strpos($sec, "\$crt_fp = @fopen(\$crt_tmp, 'xb');") !== false
	&& strpos($sec, "\$key_fp = @fopen(\$key_tmp, 'xb');") !== false
	&& strpos($sec, '$old_umask = umask(0077);') !== false
	&& strpos($sec, 'if (!@chmod($key_tmp, 0600))') !== false
	&& strpos($sec, 'while ($written < $len)') !== false);

/* ── 3. phpMyAdmin 配置与 BIND 配置写入加固 ─────────────────────── */
$nodes = (string) @file_get_contents($web . '/admin/control/nodes.ctl.php');
r139_check('phpMyAdmin 配置创建即 0600（umask 0077）、独占创建并分块校验',
	strpos($nodes, "\$old_umask = @umask(0077);") !== false
	&& strpos($nodes, "\$fp = @fopen(\$phpmyadmin_tmp, 'xb');") !== false
	&& strpos($nodes, 'while ($written < $len)') !== false
	&& strpos($nodes, '@fflush($fp)') !== false);

$bind = (string) @file_get_contents($web . '/framework/api/bind.api.php');
r139_check('BIND zone/record.conf 临时文件独占创建并分块校验',
	strpos($bind, "\$fp = @fopen(\$view_tmp_file, 'xb');") !== false
	&& strpos($bind, "\$fp = @fopen(\$tmp_file, 'xb');") !== false
	&& strpos($bind, "\$fp = @fopen(\$tmp, 'xb');") !== false);
r139_check('BIND rndc TSIG 配置创建即 0600 且分块校验',
	strpos($bind, '$old_umask = @umask(0077);') !== false
	&& strpos($bind, '@chmod($tmp, 0600);') !== false
	&& strpos($bind, '写入 rndc 配置不完整') !== false);

$rew = (string) @file_get_contents($web . '/vhost/control/rewrites.ctl.php');
r139_check('伪静态 .htaccess 临时文件随机化、拒绝软链、独占创建并分块校验',
	strpos($rew, "\$tmp = \$file . '.tmp.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));") !== false
	&& strpos($rew, 'if(@is_link($tmp)){') !== false
	&& strpos($rew, "\$fp = @fopen(\$tmp, 'xb');") !== false
	&& strpos($rew, 'rename($tmp, $file)') !== false);

/* ── 4. 预设：Azure 其它 IdP 令牌 + authentik / Pomerium 身份头 ── */
$r139Headers = array(
	'X-MS-TOKEN-FACEBOOK-ACCESS-TOKEN',
	'X-MS-TOKEN-GOOGLE-ACCESS-TOKEN',
	'X-MS-TOKEN-TWITTER-ACCESS-TOKEN',
	'X-MS-TOKEN-TWITTER-ACCESS-TOKEN-SECRET',
	'X-MS-TOKEN-MICROSOFTACCOUNT-ACCESS-TOKEN',
	'X-MS-TOKEN-MICROSOFTACCOUNT-REFRESH-TOKEN',
	'X-Authentik-Username',
	'X-Authentik-Email',
	'X-Authentik-Groups',
	'X-Authentik-Uid',
	'X-Authentik-Jwt',
	'X-Authentik-Name',
	'X-Pomerium-Authenticated-User-Email',
	'X-Pomerium-Authenticated-User-Groups',
	'X-Pomerium-Authenticated-User-Id',
	'X-Pomerium-Jwt-Assertion',
);
$r139Sec = (string) @file_get_contents($web . '/framework/api/secpreset.api.php');
$r139Cdn = (string) @file_get_contents($web . '/framework/api/cdnpreset.api.php');
$r139Missing = array();

foreach ($r139Headers as $h) {
	if (strpos($r139Sec, "=> '" . $h . "'") === false) {
		$r139Missing[] = 'web:' . $h;
	}

	if (strpos($r139Cdn, "'" . $h . "'") === false) {
		$r139Missing[] = 'cdn:' . $h;
	}
}

r139_check('Web/CDN 预设新增 Azure 其它 IdP 令牌与 authentik/Pomerium 身份头拦截'
	. ($r139Missing ? ' 缺失=' . implode(',', $r139Missing) : ''),
	count($r139Missing) === 0);

$tpl = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
r139_check('安全页文案同步 Azure 其它 IdP 令牌与 authentik/Pomerium 身份头',
	strpos($tpl, 'X-MS-TOKEN-FACEBOOK-ACCESS-TOKEN') !== false
	&& strpos($tpl, 'X-Authentik-Username/X-Authentik-Email/X-Authentik-Groups') !== false
	&& strpos($tpl, 'X-Pomerium-Authenticated-User-Email') !== false
	&& substr_count($tpl, 'authentik 代理身份头拦截') >= 3);

/* ── 5. UI：弹层标题关联与模态滚动锁 ───────────────────────────── */
$dlg = (string) @file_get_contents($web . '/style/dialog.js');
$css = (string) @file_get_contents($web . '/style/ep-theme.css');
r139_check('弹层标题与 aria-labelledby 关联，空标题回退 aria-label',
	strpos($dlg, "this.titleId = this.id + '-title';") !== false
	&& strpos($dlg, "this.el.setAttribute('aria-labelledby', this.titleId);") !== false
	&& strpos($dlg, "this.el.setAttribute('aria-label', '消息');") !== false);
r139_check('模态弹层打开锁住底层滚动，全部关闭后恢复',
	strpos($dlg, "doc.documentElement.classList.add('ep-dialog-open');") !== false
	&& strpos($dlg, "doc.querySelector('dialog.epdlg.epdlg-modal[open]')") !== false
	&& strpos($dlg, "doc.documentElement.classList.remove('ep-dialog-open');") !== false
	&& strpos($css, 'html.ep-dialog-open {') !== false
	&& strpos($css, 'overscroll-behavior: contain;') !== false);

r139_check('第 139 轮测试已注册到 Makefile',
	strpos((string) @file_get_contents($root . '/Makefile'), 'php tests/php/round139_audit_hardening_test.php') !== false);

r139_rmtree($r139Base);

printf("\nPHP round139_audit_hardening_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
