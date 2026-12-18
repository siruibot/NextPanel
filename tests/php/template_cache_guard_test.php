<?php
/**
 * 模板缓存清理路径穿越/软链删除防护回归（安全性 / 可靠性）。
 *
 * 1) UtilsAPI::delTempleteFile() 读取 setting.view_dir 拼 templates_c/<view_dir>/
 *    并递归删除；view_dir 由节点设置表单直接入库，原实现未校验，`../../..`
 *    可让 root 清理任意目录。现与 tpl.php 同口径收敛为单段 [A-Za-z0-9_-]+。
 * 2) 递归时若缓存目录内存在指向外部目录的符号链接，旧实现 is_dir() 跟随进入
 *    目标目录递归删除；现先判 is_link() 只删链接本身，绝不跟随。
 * 3) nodes.ctl.php 保存 view_dir 前先做同样的白名单归一化。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/utils.api.php';

$pass = 0;
$fail = 0;
function tcg_check($label, $actual, $expected = true)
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

$base = sys_get_temp_dir() . '/ep_tplcache_' . getmypid() . '_' . bin2hex(random_bytes(4));
$cache = $base . '/cache';
$sub = $cache . '/sub';
$outside = $base . '/outside';
@mkdir($sub, 0700, true);
@mkdir($outside, 0700, true);
@file_put_contents($cache . '/a.txt', 'a');
@file_put_contents($sub . '/b.txt', 'b');
@file_put_contents($outside . '/keep.txt', 'keep');
@symlink($outside, $cache . '/evil');

$api = new UtilsAPI();
tcg_check('UtilsAPI 提供 delTempleteFile()', method_exists($api, 'delTempleteFile'));
$ret = $api->delTempleteFile($cache . '/');
tcg_check('含软链的模板缓存目录清理返回 true', $ret === true);
tcg_check('缓存目录及其普通文件/子目录已清除', !file_exists($cache));
tcg_check('符号链接指向的外部目录未被跟随删除', is_file($outside . '/keep.txt'));
tcg_check('不存在的缓存目录视为成功', $api->delTempleteFile($base . '/nope/') === true);

$src = (string) @file_get_contents($web . '/framework/api/utils.api.php');
$ctl = (string) @file_get_contents($web . '/admin/control/nodes.ctl.php');

tcg_check('utils.api 对 view_dir 做单段目录名白名单校验',
	strpos($src, "preg_match('/^[A-Za-z0-9_-]+$/', \$view_dir)") !== false
	&& strpos($src, "\$view_dir = 'default';") !== false);
$link_pos = strpos($src, 'if (is_link($path)) {');
$dir_pos = strpos($src, 'if (is_dir($path)) {');
tcg_check('递归清理先判符号链接再判目录',
	$link_pos !== false && $dir_pos !== false && $link_pos < $dir_pos
	&& strpos($src, 'if (!@unlink($path))') !== false);
tcg_check('nodes.ctl 保存 view_dir 前归一化为安全目录名',
	strpos($ctl, "\$view_dir = ep_request_str('view_dir');") !== false
	&& strpos($ctl, "preg_match('/^[A-Za-z0-9_-]+$/', \$view_dir)") !== false
	&& strpos($ctl, "'view_dir' => \$view_dir,") !== false);

/* 清理临时目录 */
@unlink($cache . '/evil');
@unlink($cache . '/a.txt');
@unlink($sub . '/b.txt');
@unlink($outside . '/keep.txt');
@rmdir($sub);
@rmdir($cache);
@rmdir($outside);
@rmdir($base);

printf("\nPHP template_cache_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
