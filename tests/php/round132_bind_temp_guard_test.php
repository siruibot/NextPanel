<?php
/**
 * 第 132 轮：PECL 命令敏感路径拦截与 BIND/phpMyAdmin/DNS 配置临时文件加固回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r132_check($label, $actual, $expected = true)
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
r132_check('Web/CDN 敏感路径规则拒绝 pearcmd.php 与 peclcmd.php',
	strpos($sec, 'eval-stdin[.]php|pearcmd[.]php|peclcmd[.]php') !== false
	&& substr_count($cdn, 'eval-stdin[.]php|pearcmd[.]php|peclcmd[.]php') >= 2);

$nodes = (string) @file_get_contents($web . '/admin/control/nodes.ctl.php');
r132_check('phpMyAdmin 配置写入临时名随机化并拒绝符号链接预置',
	strpos($nodes, "\$phpmyadmin_tmp = \$phpmyadmin_cfg . '.tmp.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));") !== false
	&& strpos($nodes, 'if (is_link($phpmyadmin_tmp))') !== false
	&& strpos($nodes, '临时配置文件为符号链接，已拒绝写入') !== false);

$bind = (string) @file_get_contents($web . '/framework/api/bind.api.php');
r132_check('BIND zone/record/rndc 临时文件随机化并拒绝软链',
	strpos($bind, "\$view_tmp_file .= '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));") !== false
	&& strpos($bind, 'if (is_link($view_tmp_file))') !== false
	&& strpos($bind, "\$tmp_file .= '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));") !== false
	&& strpos($bind, 'if (is_link($tmp_file))') !== false
	&& strpos($bind, "\$tmp .= '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));") !== false
	&& strpos($bind, 'if (is_link($tmp))') !== false);

$dns = (string) @file_get_contents($web . '/api/control/dns.ctl.php');
r132_check('DNS ip.conf 临时文件随机化并拒绝软链',
	strpos($dns, "\$ip_tmp_file .= '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));") !== false
	&& strpos($dns, 'if (is_link($ip_tmp_file))') !== false);

echo 'PHP round132_bind_temp_guard_test: PASS=' . $pass . ' FAIL=' . $fail . "\n";
exit($fail > 0 ? 1 : 0);
