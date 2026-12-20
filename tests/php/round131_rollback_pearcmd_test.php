<?php
/**
 * 第 131 轮：PEAR 命令敏感路径拦截、开关失败回滚与首页缓存兜底加锁回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r131_check($label, $actual, $expected = true)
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

$sec = (string) @file_get_contents($web . '/framework/api/secpreset.api.php');
$cdn = (string) @file_get_contents($web . '/framework/api/cdnpreset.api.php');
r131_check('Web/CDN 敏感路径规则拒绝 pearcmd.php',
	strpos($sec, 'eval-stdin[.]php|pearcmd[.]php') !== false
	&& substr_count($cdn, 'eval-stdin[.]php|pearcmd[.]php') >= 2);

$tool = (string) @file_get_contents($root . '/tools/security-patch-sync.sh');
r131_check('安全补丁开关失败回滚 .env 四开关并刷新状态缓存',
	strpos($tool, 'old_master="$(dotenv_get SECURITY_PATCH_SYNC "$ENV_FILE"') !== false
	&& strpos($tool, 'old_php="$(dotenv_get PHP_SECURITY_SYNC "$ENV_FILE"') !== false
	&& strpos($tool, 'old_mysql="$(dotenv_get MYSQL_SECURITY_SYNC "$ENV_FILE"') !== false
	&& strpos($tool, 'old_pma="$(dotenv_get PHPMYADMIN_SECURITY_SYNC "$ENV_FILE"') !== false
	&& strpos($tool, '定时任务安装失败，已回滚开启操作') !== false
	&& strpos($tool, '定时任务移除失败，已回滚关闭操作') !== false
	&& strpos($tool, 'dotenv_set PHP_SECURITY_SYNC "${old_php:-1}" "$ENV_FILE"') !== false);

$idx = (string) @file_get_contents($web . '/admin/control/index.ctl.php');
r131_check('首页 Kangle 信息缓存兜底写入加 LOCK_EX',
	strpos($idx, '@file_put_contents($kangle_cache_file, $kpayload, LOCK_EX);') !== false);

echo 'PHP round131_rollback_pearcmd_test: PASS=' . $pass . ' FAIL=' . $fail . "\n";
exit($fail > 0 ? 1 : 0);
