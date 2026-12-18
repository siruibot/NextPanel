<?php
/**
 * tests/php/webftp_upload_atomic_test.php —— 站点上传原子落盘回归
 *
 * my_copy_upfile() 曾直接 fopen($dest,'wb') 截断目标再拷贝：磁盘满/配额超限/
 * 进程中断会把原文件清空只剩半截。现在改为同目录随机临时文件写满校验后原子
 * rename，失败只删临时文件。这里验证：
 *   - 超过 8KiB 的完整拷贝成功、原文件权限保留、无临时文件残留；
 *   - 目标不可替换（目标为目录）时返回 false 且清理临时文件、不破坏目标；
 *   - 目标目录不存在时拒绝回退到 /tmp，返回 false；
 *   - 空文件可正常覆盖。
 */
$root = dirname(__DIR__, 2);
$webroot = $root . '/data/kangle/nodewww/webftp';

if (!function_exists('change_to_super')) {
	function change_to_super()
	{
	}
}

if (!function_exists('change_to_user')) {
	function change_to_user($user, $group)
	{
	}
}

if (!isset($_SESSION)) {
	$_SESSION = array();
}
$_SESSION['webftp_user'] = 'root';
$_SESSION['webftp_group'] = 'root';

require_once $webroot . '/framework/lib/webftp.lib.php';

$pass = 0;
$fail = 0;

function wup_check($label, $cond, $detail = '')
{
	global $pass, $fail;

	if ($cond) {
		$pass++;
		printf("[PASS] %s\n", $label);
	}
	else {
		$fail++;
		printf("[FAIL] %s%s\n", $label, $detail !== '' ? "\n  " . $detail : '');
	}
}

function wup_rm_tree($dir)
{
	if (is_link($dir) || is_file($dir)) {
		@unlink($dir);
		return;
	}

	if (!is_dir($dir)) {
		return;
	}

	foreach (scandir($dir) as $name) {
		if ($name !== '.' && $name !== '..') {
			wup_rm_tree($dir . '/' . $name);
		}
	}

	@rmdir($dir);
}

$base = sys_get_temp_dir() . '/ep_upload_atomic_' . bin2hex(random_bytes(6));
mkdir($base, 0700, true);

$data = str_repeat("0123456789ABCDEF\n", 4000);
$src = $base . '/src.bin';
file_put_contents($src, $data);

$dest = $base . '/dest.bin';
file_put_contents($dest, 'OLD-CONTENT');
chmod($dest, 0640);
clearstatcache();

$ok = my_copy_upfile($src, $dest);
clearstatcache();
wup_check('大文件（>8KiB）拷贝成功', $ok === true);
wup_check('目标内容完整一致', file_get_contents($dest) === $data);
wup_check('原文件权限（0640）得以保留', (fileperms($dest) & 0777) === 0640, decoct(fileperms($dest) & 0777));
$left = glob($base . '/.epup*');
wup_check('成功后无临时文件残留', is_array($left) && count($left) === 0);

$destdir = $base . '/destdir';
mkdir($destdir, 0755);
$ok2 = my_copy_upfile($src, $destdir);
$left2 = glob($base . '/.epup*');
wup_check('目标为目录（rename 失败）时返回 false', $ok2 === false);
wup_check('rename 失败不破坏目录目标', is_dir($destdir));
wup_check('rename 失败清理临时文件', is_array($left2) && count($left2) === 0);

$ok3 = my_copy_upfile($src, $base . '/no-such-dir/sub/x.bin');
wup_check('目标目录缺失时拒绝回退 /tmp 并返回 false', $ok3 === false && !file_exists($base . '/no-such-dir'));
$left3 = glob($base . '/.epup*');
wup_check('目录缺失失败无临时文件残留', is_array($left3) && count($left3) === 0);

$empty = $base . '/empty.bin';
file_put_contents($empty, '');
$dest3 = $base . '/dest3.bin';
file_put_contents($dest3, 'KEEP-ME');
$ok4 = my_copy_upfile($empty, $dest3);
wup_check('空文件覆盖成功且内容为空', $ok4 === true && file_get_contents($dest3) === '');

wup_rm_tree($base);

printf("\n----------------------------------------------\n");
printf("PHP webftp_upload_atomic_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
