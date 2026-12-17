<?php
/**
 * 原子文件写入帮助函数与关键配置文件接线回归（可靠性 / 高并发）。
 *
 * 首次登录写 config.php / all_in_one.xml、证书分发 cron 引导脚本与 /etc/cron.d
 * 文件、DNS ACME bridge 插件脚本、长效续签 token、install.lock 版本文件此前都是
 * 直接 fopen('w')/file_put_contents 覆盖：进程被杀/磁盘满会留下半截文件，短写
 * 失败时某些实现还会 unlink 目标，反而删掉并发请求刚写好的有效文件。
 * 新增 ep_write_file_atomic()：同目录随机临时文件 + 完整写入 + 权限设置 + rename
 * 原子替换，失败只清理临时文件并保留旧目标。本探针提取 runtime 真实函数执行并
 * 检查 5 个调用点已接入。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';
$runtime = (string) @file_get_contents($web . '/framework/runtime.php');

$pass = 0;
$fail = 0;
function aw_check($label, $actual, $expected = true)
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

function aw_extract($src, $name)
{
	$start = strpos($src, 'function ' . $name . '(');
	if ($start === false) {
		return '';
	}
	$open = strpos($src, '{', $start);
	if ($open === false) {
		return '';
	}
	$depth = 0;
	$len = strlen($src);
	for ($i = $open; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		else if ($src[$i] === '}') {
			--$depth;
			if ($depth === 0) {
				return substr($src, $start, $i - $start + 1);
			}
		}
	}
	return '';
}

$fn = aw_extract($runtime, 'ep_write_file_atomic');
aw_check('runtime.php 定义 ep_write_file_atomic()', $fn !== '');

$tmpdir = rtrim(sys_get_temp_dir(), '/') . '/ep_atomic_' . getmypid() . '_' . substr(md5(uniqid('', true)), 0, 8);
@mkdir($tmpdir, 0700, true);

if ($fn !== '' && is_dir($tmpdir)) {
	eval($fn);
	aw_check('函数已加载', function_exists('ep_write_file_atomic'));

	/* 1. 新建文件：内容完整、默认权限 0644、无临时文件残留 */
	$f1 = $tmpdir . '/a.conf';
	$ret = ep_write_file_atomic($f1, "hello\nworld\n");
	aw_check('新建文件返回 true', $ret === true);
	aw_check('新建文件内容完整', @file_get_contents($f1) === "hello\nworld\n");
	aw_check('新建文件默认权限 0644', (fileperms($f1) & 0777) === 0644);
	aw_check('新建后无临时文件残留', count(glob($tmpdir . '/a.conf.tmp.*')) === 0);

	/* 2. 显式权限：0600 令牌文件 */
	$f2 = $tmpdir . '/token';
	$ret = ep_write_file_atomic($f2, 'secret-token', 0600);
	aw_check('显式模式写入返回 true', $ret === true);
	aw_check('显式模式权限 0600', (fileperms($f2) & 0777) === 0600);
	aw_check('显式模式内容完整', @file_get_contents($f2) === 'secret-token');

	/* 3. 覆盖已有文件：保留原权限（mode=null） */
	$f3 = $tmpdir . '/keeper.conf';
	@file_put_contents($f3, 'old');
	@chmod($f3, 0640);
	$ret = ep_write_file_atomic($f3, 'new-content');
	aw_check('覆盖已有文件返回 true', $ret === true);
	aw_check('覆盖后内容更新', @file_get_contents($f3) === 'new-content');
	aw_check('未指定模式时保留原权限 0640', (fileperms($f3) & 0777) === 0640);

	/* 4. 目标父目录不存在：返回 false 且不抛异常 */
	$ret = ep_write_file_atomic($tmpdir . '/no/such/dir/file', 'x');
	aw_check('父目录不存在返回 false', $ret === false);

	/* 5. rename 失败（目标是目录）：返回 false 且清理临时文件 */
	$dir_target = $tmpdir . '/is_dir';
	@mkdir($dir_target, 0700);
	$ret = ep_write_file_atomic($dir_target, 'cannot-replace-dir');
	aw_check('目标是目录时返回 false', $ret === false);
	aw_check('失败后不残留临时文件', count(glob($tmpdir . '/is_dir.tmp.*')) === 0);
	aw_check('失败后原目录仍存在', is_dir($dir_target));

	/* 6. 非法输入 */
	aw_check('空路径返回 false', ep_write_file_atomic('', 'x') === false);
	aw_check('非字符串内容返回 false', ep_write_file_atomic($tmpdir . '/x', array('a')) === false);

	/* 清理本探针创建的文件 */
	foreach (glob($tmpdir . '/*') as $p) {
		if (is_dir($p)) {
			@rmdir($p);
		}
		else {
			@unlink($p);
		}
	}
	@rmdir($tmpdir);
}

/* 7. 关键写入点接线：改用原子帮助函数，不再直接截断目标 */
$targets = array(
	'admin/control/session.ctl.php' => 2,
	'framework/api/certtask.api.php' => 2,
	'framework/api/dnsapi.api.php' => 1,
	'admin/control/acmessl.ctl.php' => 1,
	'framework/api/install.api.php' => 1,
	'framework/api/cdn.api.php' => 1,
	'api/control/cdn.ctl.php' => 1,
);
foreach ($targets as $rel => $min) {
	$src = (string) @file_get_contents($web . '/' . $rel);
	aw_check($rel . ' 接入 ep_write_file_atomic（至少 ' . $min . ' 处）',
		substr_count($src, 'ep_write_file_atomic(') >= $min);
}

$certtask = (string) @file_get_contents($web . '/framework/api/certtask.api.php');
aw_check('certtask 不再直接 file_put_contents 覆盖 runner/cron',
	strpos($certtask, 'file_put_contents($runner') === false
	&& strpos($certtask, 'file_put_contents($cronFile') === false);
$dnsapi = (string) @file_get_contents($web . '/framework/api/dnsapi.api.php');
aw_check('dnsapi bridge 插件不再直接 file_put_contents 覆盖',
	strpos($dnsapi, "file_put_contents(\$dir . '/' . \$name . '.sh'") === false);
$acme = (string) @file_get_contents($web . '/admin/control/acmessl.ctl.php');
aw_check('acmessl 续签 token 不再直接 file_put_contents 覆盖',
	strpos($acme, 'file_put_contents($f, $pt)') === false);
$session = (string) @file_get_contents($web . '/admin/control/session.ctl.php');
aw_check('session 不再用 fopen(w) 直接写 config.php',
	strpos($session, "fopen(\$config_file, 'w')") === false
	&& strpos($session, "fopen(\$file, 'wb')") === false);

printf("\nPHP atomic_write_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
