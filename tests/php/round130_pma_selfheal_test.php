<?php
/**
 * 第 130 轮：phpMyAdmin 运行目录损坏自愈、响应调试头剥离与 writeConfig 临时名随机化回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r130_check($label, $actual, $expected = true)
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

$idx = (string) @file_get_contents($root . '/data/kangle/nodewww/dbadmin/index.php');
$nodes = (string) @file_get_contents($web . '/admin/control/nodes.ctl.php');
$runtime = (string) @file_get_contents($web . '/framework/runtime.php');
$panel = (string) @file_get_contents($root . '/lib/panel.sh');

r130_check('phpMyAdmin 入口/配置/运行时可用性检查包含 runtime 版本文件完整性',
	strpos($idx, "is_file(__DIR__ . '/runtime/libraries/classes/Version.php')") !== false
	&& strpos($nodes, "is_file(\$phpmyadmin_base . '/runtime/libraries/classes/Version.php')") !== false
	&& strpos($runtime, "\$runtime_ok = is_file(\$dbadmin_base . '/runtime/index.php')") !== false
	&& strpos($runtime, "is_file(\$dbadmin_base . '/runtime/libraries/classes/Version.php')") !== false
	&& strpos($panel, 'runtime/libraries/classes/Version.php') !== false);

$tool = (string) @file_get_contents($root . '/tools/security-patch-sync.sh');
r130_check('安全补丁脚本识别损坏 runtime 并回退内置版本重建修复',
	strpos($tool, 'runtime_broken=1') !== false
	&& strpos($tool, 'if [[ -z "$installed" && -f "$PMA_BASE/mysql/index.php" ]]; then') !== false
	&& strpos($tool, 'local cfg_src="$runtime/config.inc.php"') !== false
	&& strpos($tool, 'if version_ge "$installed" "$latest" && [[ "$runtime_broken" -eq 0 ]]; then') !== false
	&& strpos($tool, 'phpMyAdmin 运行目录已重建修复') !== false);

$sec = (string) @file_get_contents($web . '/framework/api/secpreset.api.php');
$cdn = (string) @file_get_contents($web . '/framework/api/cdnpreset.api.php');
$tpl = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
$headers = array('X-Debug-Exception', 'X-Exception-Class', 'X-Error-Message', 'X-Php-Ob-Level');
$okHeaders = true;

foreach ($headers as $h) {
	if (strpos($sec, "'$h'") === false || strpos($cdn, "'$h'") === false || strpos($tpl, $h) === false) {
		$okHeaders = false;
	}
}

r130_check('Web/CDN 响应加固新增异常类/错误消息/PHP 输出层级头剥离并同步文案', $okHeaders);

$utils = (string) @file_get_contents($web . '/framework/api/utils.api.php');
r130_check('writeConfig 临时文件名随机化且保留失败清理与原子替换',
	strpos($utils, "\$tmp = \$file . '.tmp.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));") !== false
	&& strpos($utils, '@chmod($tmp, 384);') !== false
	&& strpos($utils, '@unlink($tmp);') !== false);

echo 'PHP round130_pma_selfheal_test: PASS=' . $pass . ' FAIL=' . $fail . "\n";
exit($fail > 0 ? 1 : 0);
