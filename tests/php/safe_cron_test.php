<?php
/** tests/php/safe_cron_test.php —— cron 运行时 DNS 钉址与 argv 边界。 */
$root = dirname(__DIR__, 2);
require_once $root . '/data/kangle/nodewww/webftp/framework/safe_cron.php';

$pass = 0;
$fail = 0;

function cron_fetch_check($label, $condition)
{
	global $pass, $fail;

	if ($condition) {
		$pass++;
		printf("[PASS] %s\n", $label);
	}
	else {
		$fail++;
		printf("[FAIL] %s\n", $label);
	}
}

$tmp = sys_get_temp_dir() . '/ep_safe_cron_' . bin2hex(random_bytes(5));
mkdir($tmp, 0700, true);
$fake = $tmp . '/curl';
$capture = $tmp . '/argv.bin';
file_put_contents($fake, "#!/bin/sh\nprintf '%s\\0' \"\$@\" > \"\$NP_CRON_ARGV\"\nif [ -n \"\${NP_CRON_STDIN:-}\" ]; then cat > \"\$NP_CRON_STDIN\"; fi\nprintf 'CRON_FETCH_OK'\n");
chmod($fake, 0700);
putenv('NP_CRON_ARGV=' . $capture);

$url = 'http://8.8.8.8/download?q=1&x=2';
ob_start();
$rc = ep_safe_cron_fetch($url, $fake);
$out = ob_get_clean();
$args = is_file($capture) ? explode("\0", trim(file_get_contents($capture), "\0")) : array();

cron_fetch_check('公网 URL 正常执行并保留响应（写入 cron.log）', $rc === 0 && $out === 'CRON_FETCH_OK');
cron_fetch_check('执行参数包含 --resolve 与本次校验 IP',
	in_array('--resolve', $args, true) && in_array('8.8.8.8:80:8.8.8.8', $args, true));
cron_fetch_check('禁止环境代理接管', in_array('--noproxy', $args, true) && in_array('*', $args, true));
cron_fetch_check('禁止重定向', in_array('--max-redirs', $args, true) && in_array('0', $args, true));
cron_fetch_check('URL 作为单个 argv 原样传递', in_array($url, $args, true));
cron_fetch_check('使用 -- 终止选项解析', in_array('--', $args, true));

/* URL 中的 shell 分隔符只能作为一个 argv；proc_open(array) 不经过 sh。 */
@unlink($capture);
$marker = $tmp . '/injected';
$hostile = 'http://8.8.8.8/;touch ' . $marker . ';#';
ob_start();
$rc2 = ep_safe_cron_fetch($hostile, $fake);
$out2 = ob_get_clean();
$args2 = is_file($capture) ? explode("\0", trim(file_get_contents($capture), "\0")) : array();
cron_fetch_check('含 shell 分隔符的 URL 不执行额外命令', $rc2 === 0 && !file_exists($marker));
cron_fetch_check('含分隔符的 URL 仍是单个字面参数', in_array($hostile, $args2, true));

foreach (array('http://127.0.0.1/', 'http://169.254.169.254/latest/meta-data', 'file:///etc/passwd') as $i => $bad_url) {
	@unlink($capture);
	ob_start();
	$bad_rc = ep_safe_cron_fetch($bad_url, $fake);
	ob_end_clean();
	cron_fetch_check('危险 URL 在启动客户端前拒绝 #' . $i, $bad_rc === 2 && !file_exists($capture));
}

/* 应用商店元数据复用同一传输层，但必须额外锁定 HTTPS 并返回响应体。 */
cron_fetch_check('提供通用安全 HTTP 请求入口', function_exists('ep_safe_http_request'));
if (function_exists('ep_safe_http_request')) {
	@unlink($capture);
	$meta_url = 'https://8.8.8.8/meta?appid=demo';
	$response = ep_safe_http_request($meta_url, true, $fake);
	$meta_args = is_file($capture) ? explode("\0", trim(file_get_contents($capture), "\0")) : array();
	cron_fetch_check('HTTPS 元数据请求返回响应体', is_array($response) && $response['code'] === 0 && $response['body'] === 'CRON_FETCH_OK');
	cron_fetch_check('元数据请求钉址且锁定 HTTPS', in_array('8.8.8.8:443:8.8.8.8', $meta_args, true) && in_array('=https', $meta_args, true));
	@unlink($capture);
	$plain = ep_safe_http_request('http://8.8.8.8/meta', true, $fake);
	cron_fetch_check('HTTPS-only 请求在启动客户端前拒绝 HTTP', is_array($plain) && $plain['code'] === 2 && !file_exists($capture));

	$stdin_capture = $tmp . '/stdin.txt';
	putenv('NP_CRON_STDIN=' . $stdin_capture);
	@unlink($capture);
	$post_body = 'number=7&ep_version=test';
	$post = ep_safe_http_request('https://8.8.8.8/dns/sync', true, $fake, null, array(
		'method' => 'POST', 'body' => $post_body, 'timeout' => 8,
		'headers' => array('Content-Type: application/x-www-form-urlencoded'),
	));
	$post_args = is_file($capture) ? explode("\0", trim(file_get_contents($capture), "\0")) : array();
	cron_fetch_check('HTTPS POST 使用数组 argv 且带请求头/超时', is_array($post) && $post['code'] === 0
		&& in_array('POST', $post_args, true) && in_array('--header', $post_args, true)
		&& in_array('Content-Type: application/x-www-form-urlencoded', $post_args, true)
		&& in_array('8', $post_args, true));
	cron_fetch_check('POST 正文经 stdin 而非命令行传递', @file_get_contents($stdin_capture) === $post_body
		&& !in_array($post_body, $post_args, true));
	putenv('NP_CRON_STDIN');

	/* 第 58 轮：响应体上限、stderr 并发排空（防管道死锁）与子进程退出码回传。 */
	$big_curl = $tmp . '/curl_big';
	file_put_contents($big_curl, "#!/bin/sh\nyes A | head -c 4300000\n");
	chmod($big_curl, 0700);
	$big = ep_safe_http_request('https://8.8.8.8/big', true, $big_curl, array('8.8.8.8'));
	cron_fetch_check('响应体超 4MiB 时 fail-closed 拒绝（不整包读入内存）',
		is_array($big) && $big['code'] === 1 && $big['body'] === ''
		&& stripos($big['error'], 'exceeds') !== false);

	$noisy_curl = $tmp . '/curl_noisy';
	file_put_contents($noisy_curl, "#!/bin/sh\n{ yes E | head -c 200000; } >&2\nprintf 'NOISY_OK'\n");
	chmod($noisy_curl, 0700);
	$t0 = microtime(true);
	$noisy = ep_safe_http_request('https://8.8.8.8/noisy', true, $noisy_curl, array('8.8.8.8'), array('timeout' => 5));
	$elapsed = microtime(true) - $t0;
	cron_fetch_check('stderr 大量输出与 stdout 并发排空不阻塞且响应体完整',
		is_array($noisy) && $noisy['code'] === 0 && $noisy['body'] === 'NOISY_OK' && $elapsed < 4.0);
	cron_fetch_check('stderr 仅保留末尾上限（内存有界）',
		is_array($noisy) && strlen($noisy['error']) > 0 && strlen($noisy['error']) <= 65536);

	$fail_curl = $tmp . '/curl_fail';
	file_put_contents($fail_curl, "#!/bin/sh\nprintf 'boom' >&2\nexit 7\n");
	chmod($fail_curl, 0700);
	$failed = ep_safe_http_request('https://8.8.8.8/fail', true, $fail_curl, array('8.8.8.8'));
	cron_fetch_check('子进程非零退出码原样回传且 stderr 保留',
		is_array($failed) && $failed['code'] === 7 && $failed['body'] === '' && $failed['error'] === 'boom');
}

$webapp_api = file_get_contents($root . '/data/kangle/nodewww/webftp/framework/api/webapp.api.php');
cron_fetch_check('应用商店不再使用未钉址 PHP 流', strpos($webapp_api, 'file_get_contents($url') === false);
cron_fetch_check('应用商店使用 HTTPS-only 钉址客户端', strpos($webapp_api, 'ep_safe_http_request($url, true)') !== false);

$dns_sync = file_get_contents($root . '/data/kangle/nodewww/webftp/framework/api/dnssync.api.php');
cron_fetch_check('DNS 官方同步强制 HTTPS', strpos($dns_sync, "private \$sync_host = 'https://www.kanglesoft.com/dns';") !== false);
cron_fetch_check('DNS 同步不再使用未钉址 PHP 流', strpos($dns_sync, 'file_get_contents($url') === false);
cron_fetch_check('DNS 版本检查与配置下载复用安全客户端', substr_count($dns_sync, 'ep_safe_http_request($url, true') === 2);

putenv('NP_CRON_ARGV');
@unlink($capture);
@unlink($tmp . '/stdin.txt');
@unlink($fake);
foreach (array('curl_big', 'curl_noisy', 'curl_fail') as $extra) {
	@unlink($tmp . '/' . $extra);
}
@rmdir($tmp);

printf("\n----------------------------------------------\n");
printf("PHP safe_cron_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
