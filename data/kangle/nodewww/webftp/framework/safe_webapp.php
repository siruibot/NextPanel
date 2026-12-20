<?php
/**
 * 应用商店安装包下载器：节点执行时重新解析并钉址，校验 MD5 后才解压。
 * 只负责生成 webapp/<appid>.dir，后续复制仍由现有 appinstall 完成。
 */
require_once __DIR__ . '/lib/urlguard.php';

/**
 * 运行外部命令并并发排空 stdout/stderr。
 *
 * 与旧实现的差别：
 *   - 顺序读 stdout→stderr 在子进程先写满 stderr（管道约 64KB）时双方死锁；
 * 这里改为非阻塞 + stream_select 同时读取，并带 deadline 超时回收（超时返回 124）。
 *   - stdout/stderr 均设上限，避免 7z 清单/解压日志或恶意归档输出撑爆 PHP 内存；
 * $fail_on_out_overflow=true 时 stdout 超限直接杀进程并返回非零（清单校验必须
 * fail-closed，不能把截断后的清单当成完整归档放行）；false 时保留前 $max_out
 * 字节并继续排空（curl/解压的过程输出不影响结论）。
 *
 * @param array $command            参数数组（不经过 shell）
 * @param string|null $out          出参：stdout
 * @param string|null $err          出参：stderr 末尾（最多 $max_err 字节）
 * @param int   $max_out            stdout 上限字节
 * @param int   $max_err            stderr 保留上限字节
 * @param int   $timeout            超时秒数
 * @param bool  $fail_on_out_overflow stdout 超限是否按失败返回
 * @return int 进程退出码；超时 124；溢出/读取错误 1
 */
function ep_webapp_exec(array $command, &$out = null, &$err = null, $max_out = 4194304, $max_err = 65536, $timeout = 300, $fail_on_out_overflow = false)
{
	$out = '';
	$err = '';
	$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
	$process = @proc_open($command, $spec, $pipes);

	if (!is_resource($process)) {
		$err = 'cannot start process';
		return 1;
	}

	if (isset($pipes[0]) && is_resource($pipes[0])) {
		fclose($pipes[0]);
	}

	$max_out = max(1, intval($max_out));
	$max_err = max(1, intval($max_err));
	$timeout = max(1, intval($timeout));
	$deadline = microtime(true) + $timeout;
	$open = array();

	foreach (array(1, 2) as $idx) {
		if (isset($pipes[$idx]) && is_resource($pipes[$idx])) {
			stream_set_blocking($pipes[$idx], false);
			$open[$idx] = $pipes[$idx];
		}
	}

	$overflow = false;
	$read_error = false;

	while (!empty($open)) {
		$remain = $deadline - microtime(true);

		if ($remain <= 0) {
			break;
		}

		$read = array_values($open);
		$write = null;
		$except = null;
		$sec = intval($remain);
		$usec = intval(($remain - $sec) * 1000000);
		$ready = @stream_select($read, $write, $except, $sec, $usec);

		if ($ready === false) {
			$read_error = true;
			break;
		}

		if ($ready === 0) {
			continue;
		}

		foreach ($read as $fh) {
			$idx = array_search($fh, $open, true);

			if ($idx === false) {
				continue;
			}

			$chunk = @fread($fh, 65536);

			if ($chunk === false) {
				fclose($fh);
				unset($open[$idx]);
				continue;
			}

			if ($chunk === '') {
				if (feof($fh)) {
					fclose($fh);
					unset($open[$idx]);
				}
				continue;
			}

			if ($idx === 1) {
				if (strlen($out) + strlen($chunk) > $max_out) {
					if ($fail_on_out_overflow) {
						$overflow = true;
						break 2;
					}

					$out .= substr($chunk, 0, $max_out - strlen($out));
				}
				else {
					$out .= $chunk;
				}
			}
			else {
				$err .= $chunk;
				if (strlen($err) > $max_err) {
					$err = substr($err, -$max_err);
				}
			}
		}
	}

	if ($overflow || $read_error) {
		@proc_terminate($process, 9);
	}

	foreach ($open as $fh) {
		if (is_resource($fh)) {
			fclose($fh);
		}
	}

	if ($overflow) {
		@proc_close($process);
		$out = '';
		$err = 'output exceeds ' . $max_out . ' bytes';
		return 1;
	}

	if ($read_error) {
		@proc_close($process);
		$err = 'pipe read error';
		return 1;
	}

	$status = array('running' => true, 'exitcode' => -1);
	$timed_out = false;

	while (true) {
		$status = @proc_get_status($process);

		if (!is_array($status) || empty($status['running'])) {
			break;
		}

		if (microtime(true) >= $deadline) {
			$timed_out = true;
			@proc_terminate($process, 9);
			$status = @proc_get_status($process);
			break;
		}

		usleep(20000);
	}

	$close_code = @proc_close($process);
	$code = (is_array($status) && isset($status['exitcode']) && $status['exitcode'] !== -1)
		? intval($status['exitcode'])
		: intval($close_code);

	if ($timed_out) {
		$err = trim($err . "\ncommand timed out after " . $timeout . 's');
		return 124;
	}

	return $code;
}

function ep_webapp_remove_tree($path)
{
	if (is_link($path) || is_file($path)) {
		return @unlink($path);
	}

	if (!is_dir($path)) {
		return true;
	}

	$items = @scandir($path);

	if (!is_array($items)) {
		return false;
	}

	$ok = true;

	foreach ($items as $name) {
		if ($name !== '.' && $name !== '..' && !ep_webapp_remove_tree($path . '/' . $name)) {
			$ok = false;
		}
	}

	return @rmdir($path) && $ok;
}

/** 7z -slt 清单 fail-closed 校验，禁止穿越、绝对路径和符号链接。 */
function ep_webapp_archive_safe($seven_zip, $archive)
{
	/* 清单输出超过 8MiB 时 fail-closed（返回非零→按不安全归档拒绝），
	 * 绝不允许截断清单后只校验前若干条目就放行解压。 */
	$rc = ep_webapp_exec(array($seven_zip, 'l', '-slt', '--', $archive), $out, $err, 8388608, 65536, 120, true);

	if ($rc !== 0) {
		return false;
	}

	$in_entries = false;
	$count = 0;

	foreach (preg_split('/\r?\n/', $out) as $line) {
		if (!$in_entries) {
			if (strpos($line, '----------') === 0) {
				$in_entries = true;
			}
			continue;
		}

		if (strpos($line, 'Attributes = ') === 0) {
			$attr = trim(substr($line, 13));

			if ($attr !== '' && preg_match('/(^|\s)[lL][rwxstST-]{9}($|\s)/', $attr)) {
				return false;
			}
			continue;
		}

		if (strpos($line, 'Path = ') !== 0) {
			continue;
		}

		$path = str_replace('\\', '/', substr($line, 7));

		if ($path === '' || $path[0] === '/' || preg_match('/^[A-Za-z]:/', $path)
			|| preg_match('#(^|/)\.\.(/|$)#', $path)
			|| preg_match('/[\x00-\x1f\x7f]/', $path)) {
			return false;
		}

		++$count;
	}

	return $in_entries && $count > 0;
}

/**
 * @param string     $appid        单段应用 ID
 * @param string     $url64        base64(URL)，避免 URL 经 WHM shell 模板拼接
 * @param string     $md5          商店提供的包摘要
 * @param string     $home         kangle 根目录
 * @param string|null $curl        测试可注入伪客户端
 * @param string|null $seven_zip   测试可注入伪 7z
 * @param array|null  $resolved_ips 仅供离线测试注入 DNS 结果
 * @return int 0=成功，其它=失败
 */
function ep_safe_webapp_download($appid, $url64, $md5, $home, $curl = null, $seven_zip = null, $resolved_ips = null)
{
	if (!is_string($appid) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,80}$/D', $appid)
		|| !is_string($url64) || !is_string($md5) || !preg_match('/^[a-f0-9]{32}$/iD', $md5)
		|| !is_string($home) || $home === ''
		|| ($home[0] !== '/' && !preg_match('/^[A-Za-z]:[\\\\\/]/', $home)) || !is_dir($home)) {
		return 2;
	}

	$home = rtrim($home, '/\\');

	if (realpath($home) !== $home) {
		return 2;
	}

	$url = base64_decode($url64, true);

	if (!is_string($url) || strtolower(strval(parse_url($url, PHP_URL_SCHEME))) !== 'https') {
		return 2;
	}

	$target = ep_http_target($url, true, $resolved_ips);

	if ($target === false) {
		return 2;
	}

	$webapp = $home . '/webapp';

	if (!is_dir($webapp) && !@mkdir($webapp, 0700)) {
		return 1;
	}

	if (realpath($webapp) !== $webapp || is_link($webapp)) {
		return 1;
	}

	$mode = @fileperms($webapp);
	$owner = @fileowner($webapp);

	if ($mode === false || ($mode & 0022) !== 0
		|| (function_exists('posix_geteuid') && ($owner === false || $owner !== posix_geteuid()))) {
		return 1;
	}
	if (($mode & 07777) !== 0700) {
		@chmod($webapp, 0700);
	}

	if ($curl === null) {
		$curl = DIRECTORY_SEPARATOR === '\\' ? 'C:\\Windows\\System32\\curl.exe' : '/usr/bin/curl';
	}
	if ($seven_zip === null) {
		$seven_zip = $home . '/bin/7z' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
	}

	foreach (array($curl, $seven_zip) as $binary) {
		if (!is_string($binary) || $binary === '' || !is_file($binary) || !is_executable($binary)) {
			return 1;
		}
	}

	try {
		$token = bin2hex(random_bytes(8));
	}
	catch (Exception $e) {
		return 1;
	}

	$package = $webapp . '/.' . $appid . '.' . $token . '.download';
	$staging = $webapp . '/.' . $appid . '.' . $token . '.dir';
	$destination = $webapp . '/' . $appid . '.dir';
	$command = array(
		$curl, '--fail', '--silent', '--show-error',
		'--proto', '=https', '--proto-redir', '=https',
		'--noproxy', '*', '--max-redirs', '0',
		'--connect-timeout', '10', '--max-time', '1800',
		'--resolve', $target['resolve'], '--output', $package, '--', $target['url'],
	);
	$rc = ep_webapp_exec($command, $out, $err, 65536, 65536, 1830, false);

	if ($rc !== 0 || !is_file($package) || is_link($package)) {
		@unlink($package);
		fwrite(STDERR, "webapp: secure download failed\n");
		return 1;
	}

	$actual_md5 = @hash_file('md5', $package);

	if (!is_string($actual_md5) || !hash_equals(strtolower($md5), strtolower($actual_md5))) {
		@unlink($package);
		fwrite(STDERR, "webapp: package digest mismatch\n");
		return 1;
	}

	if (!ep_webapp_archive_safe($seven_zip, $package)) {
		@unlink($package);
		fwrite(STDERR, "webapp: unsafe or unreadable archive\n");
		return 1;
	}

	$rc = ep_webapp_exec(array($seven_zip, 'x', '-y', '-o' . $staging, '--', $package), $out, $err, 1048576, 65536, 1800, false);
	@unlink($package);

	if ($rc !== 0 || !is_dir($staging) || is_link($staging)) {
		ep_webapp_remove_tree($staging);
		fwrite(STDERR, "webapp: archive extraction failed\n");
		return 1;
	}

	if (!ep_webapp_remove_tree($destination) || !@rename($staging, $destination)) {
		ep_webapp_remove_tree($staging);
		fwrite(STDERR, "webapp: cannot activate extracted package\n");
		return 1;
	}

	return 0;
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME'])
	&& realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
	$home = dirname(dirname(dirname(__DIR__)));
	exit(ep_safe_webapp_download(
		isset($argv[1]) ? $argv[1] : '',
		isset($argv[2]) ? $argv[2] : '',
		isset($argv[3]) ? $argv[3] : '',
		$home
	));
}
