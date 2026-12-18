<?php
/** 应用商店安全下载：钉址、摘要、归档与 WHM 路由回归。 */
$root = dirname(__DIR__, 2);
$pass = 0;
$fail = 0;

function webapp_check($label, $actual, $expected = true)
{
	global $pass, $fail;

	if ($actual === $expected) {
		++$pass;
		echo "[PASS] $label\n";
	}
	else {
		++$fail;
		echo "[FAIL] $label\n  expected: " . var_export($expected, true)
			. "\n  actual:   " . var_export($actual, true) . "\n";
	}
}

function webapp_rm($path)
{
	if (is_link($path) || is_file($path)) {
		@unlink($path);
		return;
	}
	if (!is_dir($path)) {
		return;
	}
	foreach (scandir($path) as $name) {
		if ($name !== '.' && $name !== '..') {
			webapp_rm($path . '/' . $name);
		}
	}
	@rmdir($path);
}

$base = sys_get_temp_dir() . '/ep_webapp_' . bin2hex(random_bytes(6));
mkdir($base, 0700, true);
$fake_curl = $base . '/curl';
$fake_7z = $base . '/7z';
$payload = 'verified-package';
$md5 = md5($payload);

file_put_contents($fake_curl, <<<'PHP'
#!/usr/bin/env php
<?php
file_put_contents(getenv('WEBAPP_ARGV'), implode("\0", $argv));
$out = '';
foreach ($argv as $i => $arg) {
	if ($arg === '--output' && isset($argv[$i + 1])) $out = $argv[$i + 1];
}
if ($out === '') exit(9);
$payload_file = getenv('WEBAPP_PAYLOAD_FILE');
if (is_string($payload_file) && $payload_file !== '') {
	if (!copy($payload_file, $out)) exit(10);
}
else {
	file_put_contents($out, getenv('WEBAPP_PAYLOAD'));
}
PHP
);
file_put_contents($fake_7z, <<<'PHP'
#!/usr/bin/env php
<?php
file_put_contents(getenv('WEBAPP_7Z_ARGV'), implode("\0", $argv) . "\n", FILE_APPEND);
if ($argv[1] === 'l') {
	echo "Path = package.zip\n----------\n";
	foreach (explode("\n", trim(getenv('WEBAPP_ENTRIES'))) as $entry) {
		if ($entry !== '') echo "Path = $entry\nAttributes = A -rw-r--r--\n\n";
	}
	exit(0);
}
if ($argv[1] === 'x') {
	file_put_contents(getenv('WEBAPP_EXTRACT_MARK'), 'called');
	$dest = '';
	foreach ($argv as $arg) if (strpos($arg, '-o') === 0) $dest = substr($arg, 2);
	if ($dest === '') exit(8);
	mkdir($dest, 0700, true);
	file_put_contents($dest . '/index.php', 'ok');
	exit(0);
}
exit(7);
PHP
);
chmod($fake_curl, 0700);
chmod($fake_7z, 0700);

$helper = $root . '/data/kangle/nodewww/webftp/framework/safe_webapp.php';
webapp_check('安全应用下载器存在', is_file($helper));

if (is_file($helper)) {
	require_once $helper;
	$home = $base . '/kangle';
	mkdir($home, 0700);
	$url = 'https://rebind.invalid/app.zip?literal=1;touch-should-not-run';
	$target = $base . '/should-not-exist';
	putenv('WEBAPP_ARGV=' . $base . '/curl.argv');
	putenv('WEBAPP_7Z_ARGV=' . $base . '/7z.argv');
	putenv('WEBAPP_PAYLOAD=' . $payload);
	putenv('WEBAPP_ENTRIES=index.php');
	putenv('WEBAPP_EXTRACT_MARK=' . $base . '/extracted.mark');

	$rc = ep_safe_webapp_download('demo', base64_encode($url), $md5, $home,
		$fake_curl, $fake_7z, array('8.8.8.8'));
	webapp_check('合法 HTTPS 包完成下载、校验与解压', $rc, 0);
	webapp_check('解压目录保持原生安装器约定', file_get_contents($home . '/webapp/demo.dir/index.php'), 'ok');
	$args = explode("\0", file_get_contents($base . '/curl.argv'));
	webapp_check('curl 使用本次解析 IP 钉址', in_array('rebind.invalid:443:8.8.8.8', $args, true));
	webapp_check('curl 禁止代理接管', in_array('--noproxy', $args, true) && in_array('*', $args, true));
	webapp_check('curl 禁止重定向和协议降级', in_array('--max-redirs', $args, true)
		&& in_array('=https', $args, true));
	webapp_check('URL 作为单个 argv 原样传递', in_array($url, $args, true));
	webapp_check('URL 中 shell 分隔符未执行', file_exists($target), false);
	webapp_check('下载临时文件已清理', count(glob($home . '/webapp/.*.download')), 0);

	@unlink($base . '/7z.argv');
	$rc = ep_safe_webapp_download('badmd5', base64_encode($url), str_repeat('0', 32), $home,
		$fake_curl, $fake_7z, array('8.8.8.8'));
	webapp_check('MD5 不符拒绝安装', $rc !== 0);
	webapp_check('MD5 不符时不启动解压', file_exists($base . '/7z.argv'), false);

	putenv('WEBAPP_ENTRIES=../outside.php');
	$rc = ep_safe_webapp_download('traversal', base64_encode($url), $md5, $home,
		$fake_curl, $fake_7z, array('8.8.8.8'));
	webapp_check('归档路径穿越在解压前拒绝', $rc !== 0);
	webapp_check('穿越包未落到目标外', file_exists($home . '/webapp/outside.php'), false);
	$extract_calls = @file_get_contents($base . '/7z.argv');
	webapp_check('危险归档未调用 7z x', is_string($extract_calls) && strpos($extract_calls, "\0x\0") === false);

	$rc = ep_safe_webapp_download('badid', base64_encode('http://8.8.8.8/app.zip'), $md5, $home,
		$fake_curl, $fake_7z, array('8.8.8.8'));
	webapp_check('明文 HTTP 包在启动 curl 前拒绝', $rc !== 0);
	$rc = ep_safe_webapp_download('../escape', base64_encode($url), $md5, $home,
		$fake_curl, $fake_7z, array('8.8.8.8'));
	webapp_check('appid 路径穿越被拒绝', $rc !== 0);
	webapp_check('appid 未写出 webapp 根', file_exists($home . '/escape.dir'), false);

	/* 第 58 轮：外部命令有界并发排空（防 stderr 管道死锁 / OOM / 超时挂死），
	 * 并且安全敏感的归档清单超限必须 fail-closed。 */
	if (is_executable('/bin/sh')) {
		$rc = ep_webapp_exec(array('/bin/sh', '-c', '{ yes E | head -c 200000; } >&2; printf WEBAPP_NOISY'),
			$noisy_out, $noisy_err, 1024, 65536, 5, false);
		webapp_check('大量 stderr 与 stdout 并发排空不阻塞', $rc, 0);
		webapp_check('并发排空后 stdout 完整', $noisy_out, 'WEBAPP_NOISY');
		webapp_check('stderr 仅保留末尾上限', strlen($noisy_err) > 0 && strlen($noisy_err) <= 65536);

		$rc = ep_webapp_exec(array('/bin/sh', '-c', 'yes A | head -c 200000'),
			$cap_out, $cap_err, 1024, 1024, 5, false);
		webapp_check('过程输出超上限截断但继续排空不阻塞', $rc, 0);
		webapp_check('过程输出保留前 1KiB 上限', strlen($cap_out), 1024);

		$rc = ep_webapp_exec(array('/bin/sh', '-c', 'yes A | head -c 200000'),
			$ovf_out, $ovf_err, 1024, 1024, 5, true);
		webapp_check('清单类输出超上限 fail-closed 返回失败', $rc, 1);
		webapp_check('清单超限时不保留半截输出', $ovf_out, '');
		webapp_check('清单超限错误可诊断', strpos($ovf_err, 'output exceeds') !== false);

		$t0 = microtime(true);
		$rc = ep_webapp_exec(array('/bin/sh', '-c', 'sleep 5'), $to_out, $to_err, 1024, 1024, 1, false);
		$elapsed = microtime(true) - $t0;
		webapp_check('命令超时被终止并返回 124', $rc, 124);
		webapp_check('超时回收及时（未等满子进程 sleep）', $elapsed < 4.0);

		$huge_7z = $base . '/7z_huge';
		file_put_contents($huge_7z, "#!/bin/sh\nprintf 'Path = package.zip\\n----------\\n'\nyes 'Path = a.txt' | head -c 9000000\n");
		chmod($huge_7z, 0700);
		webapp_check('归档清单超 8MiB fail-closed 拒绝', ep_webapp_archive_safe($huge_7z, $base . '/whatever.zip'), false);

		$noisy_7z = $base . '/7z_noisy';
		file_put_contents($noisy_7z, "#!/bin/sh\n{ yes E | head -c 200000; } >&2\nprintf 'Path = package.zip\\n----------\\nPath = index.php\\nAttributes = A -rw-r--r--\\n'\n");
		chmod($noisy_7z, 0700);
		webapp_check('归档清单校验可承受子进程大量 stderr 输出',
			ep_webapp_archive_safe($noisy_7z, $base . '/whatever.zip'), true);
	}

	/* 伪 7z 只验证 argv 与拒绝顺序；再用真实归档引擎验证清单格式、
	 * 正常解包和恶意 ZIP 条目名，避免测试替身与生产 7z 输出不一致。 */
	$real_7z = '/usr/bin/7z';
	if (is_executable($real_7z) && class_exists('ZipArchive')) {
		$real_archive = $base . '/real-package.zip';
		$zip = new ZipArchive();
		$opened = $zip->open($real_archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true;
		webapp_check('真实 7z 正常包夹具创建成功', $opened);
		if ($opened) {
			$zip->addFromString('index.php', 'real-7z-index');
			$zip->addFromString('assets/app.txt', 'real-7z-asset');
			$zip->close();
			$real_home = $base . '/real-kangle';
			mkdir($real_home, 0700);
			putenv('WEBAPP_PAYLOAD_FILE=' . $real_archive);
			$rc = ep_safe_webapp_download('real7z', base64_encode($url), md5_file($real_archive), $real_home,
				$fake_curl, $real_7z, array('8.8.8.8'));
			webapp_check('真实 7z 正常包通过清单校验并解压', $rc, 0);
			webapp_check('真实 7z 解包内容完整',
				@file_get_contents($real_home . '/webapp/real7z.dir/assets/app.txt'), 'real-7z-asset');
		}

		$traversal_archive = $base . '/real-traversal.zip';
		$zip = new ZipArchive();
		$opened = $zip->open($traversal_archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true;
		webapp_check('真实 7z 穿越包夹具创建成功', $opened);
		if ($opened) {
			$zip->addFromString('../outside.php', 'must-not-extract');
			$zip->close();
			putenv('WEBAPP_PAYLOAD_FILE=' . $traversal_archive);
			$rc = ep_safe_webapp_download('realtraversal', base64_encode($url), md5_file($traversal_archive), $real_home,
				$fake_curl, $real_7z, array('8.8.8.8'));
			webapp_check('真实 7z 穿越包在解压前被拒绝', $rc !== 0);
			webapp_check('真实 7z 穿越条目未写出暂存目录',
				file_exists($real_home . '/webapp/outside.php'), false);
		}
		putenv('WEBAPP_PAYLOAD_FILE');
	}
	else {
		echo "[SKIP] 真实 7z 归档测试（需要 /usr/bin/7z 与 PHP ZipArchive）\n";
	}
}

$whm = file_get_contents($root . '/data/kangle/webadmin/webapp.whm');
$ctl = file_get_contents($root . '/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php');
webapp_check('download 不再路由到原生 webapp.so', strpos($whm, "<call name='download' extend='webapp'>") === false);
webapp_check('webapp.whm 使用安全 shell 下载器', strpos($whm, "name='safe_download'") !== false
	&& strpos($whm, 'safe_webapp.php') !== false);
webapp_check('URL 经 base64 单参数传递而非直接拼 shell', strpos($ctl, "base64_encode(\$appinfo['url'])") !== false);
webapp_check('下载会话绑定当前站点会话', strpos($ctl, "\$_SESSION['webapp_download']") !== false);
webapp_check('下载进度改查安全 shell 会话', strpos($ctl, "new WhmCall('shell.whm', 'query')") !== false);

webapp_rm($base);
printf("\nPHP safe_webapp_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
