<?php
/** 公网 HTTP(S) 客户端：解析、校验和连接共用同一次 IP 结果。 */
require_once __DIR__ . '/urlguard.php';

/**
 * @param mixed       $url
 * @param bool        $https_only 应用元数据/软件包等完整性敏感请求传 true
 * @param string|null $curl       测试可注入伪客户端，生产使用系统绝对路径
 * @param array|null  $resolved_ips 仅供离线测试注入解析结果
 * @param array       $options      可选 method/body/headers/timeout；POST 正文走 stdin
 * @return array code/body/error；code=2 表示在启动客户端前拒绝
 */
function ep_safe_http_request($url, $https_only = false, $curl = null, $resolved_ips = null, $options = array())
{
	if ($https_only && (!is_string($url) || strtolower(strval(parse_url($url, PHP_URL_SCHEME))) !== 'https')) {
		return array('code' => 2, 'body' => '', 'error' => 'refused: HTTPS is required');
	}

	$target = ep_http_target($url, true, $resolved_ips);

	if ($curl === null) {
		$curl = DIRECTORY_SEPARATOR === '\\' ? 'C:\\Windows\\System32\\curl.exe' : '/usr/bin/curl';
	}

	if ($target === false || !is_string($curl) || $curl === '' || !preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $curl)) {
		return array('code' => 2, 'body' => '', 'error' => 'refused: URL must resolve only to public HTTP(S) addresses');
	}

	$method = 'GET';
	$body = null;
	$headers = array();
	$timeout = 300;

	if (!is_array($options)) {
		return array('code' => 2, 'body' => '', 'error' => 'refused: invalid request options');
	}

	if (isset($options['method'])) {
		$method = is_string($options['method']) ? strtoupper($options['method']) : '';
	}

	if (!in_array($method, array('GET', 'POST'), true)) {
		return array('code' => 2, 'body' => '', 'error' => 'refused: unsupported HTTP method');
	}

	if (array_key_exists('body', $options)) {
		if (!is_string($options['body'])) {
			return array('code' => 2, 'body' => '', 'error' => 'refused: invalid request body');
		}
		$body = $options['body'];
	}

	if (isset($options['headers'])) {
		if (!is_array($options['headers'])) {
			return array('code' => 2, 'body' => '', 'error' => 'refused: invalid request headers');
		}
		foreach ($options['headers'] as $header) {
			if (!is_string($header) || preg_match('/[\r\n\0]/', $header)) {
				return array('code' => 2, 'body' => '', 'error' => 'refused: invalid request header');
			}
			$headers[] = $header;
		}
	}

	if (isset($options['timeout'])) {
		if (!is_numeric($options['timeout']) || intval($options['timeout']) < 1 || intval($options['timeout']) > 300) {
			return array('code' => 2, 'body' => '', 'error' => 'refused: invalid timeout');
		}
		$timeout = intval($options['timeout']);
	}

	$protocols = $https_only ? '=https' : '=http,https';
	$command = array(
		$curl,
		'--fail', '--silent', '--show-error',
		'--proto', $protocols, '--proto-redir', $protocols,
		'--noproxy', '*',
		'--max-redirs', '0',
		'--connect-timeout', strval(min(10, $timeout)),
		'--max-time', strval($timeout),
	);

	if ($method !== 'GET') {
		$command[] = '--request';
		$command[] = $method;
	}

	foreach ($headers as $header) {
		$command[] = '--header';
		$command[] = $header;
	}

	if ($body !== null) {
		$command[] = '--data-binary';
		$command[] = '@-';
	}

	$command[] = '--resolve';
	$command[] = $target['resolve'];
	$command[] = '--';
	$command[] = $target['url'];
	$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
	$process = @proc_open($command, $spec, $pipes);

	if (!is_resource($process)) {
		return array('code' => 1, 'body' => '', 'error' => 'fetch failed: cannot start curl');
	}

	$write_ok = true;

	if ($body !== null) {
		$written = 0;
		$length = strlen($body);
		while ($written < $length) {
			$n = @fwrite($pipes[0], substr($body, $written));
			if ($n === false || $n === 0) {
				$write_ok = false;
				break;
			}
			$written += $n;
		}
	}

	if (isset($pipes[0]) && is_resource($pipes[0])) {
		fclose($pipes[0]);
	}

	/* 可靠性与低负载：stdout/stderr 必须并发排空并限制总量。
	 *   - 先读 stdout 到 EOF 再读 stderr 时，子进程若先写满 stderr（管道缓冲
	 *     约 64KB）会阻塞在写端，而父进程阻塞在等 stdout EOF，双方死锁到超时；
	 *   - 远端（或劫持的镜像）返回超大响应时，stream_get_contents 会整包读入
	 *     PHP 内存，单个请求即可打爆 FPM 内存上限；
	 *   - 进程超时后必须回收，不能把 curl 卡死变成 worker 永久占用。
	 * 因此用非阻塞 + stream_select 同时排空两路，响应体超 4MiB 直接终止并
	 * fail-closed 返回失败（元数据/同步配置都属于安全敏感输入，绝不截断后继续
	 * 当成功数据解析）；stderr 只保留末尾 64KiB 供排障。 */
	$max_out = 4194304;
	$max_err = 65536;
	$out = '';
	$err = '';
	$too_large = false;
	$read_error = false;
	$deadline = microtime(true) + $timeout + 5;
	$open = array();

	foreach (array(1, 2) as $idx) {
		if (isset($pipes[$idx]) && is_resource($pipes[$idx])) {
			stream_set_blocking($pipes[$idx], false);
			$open[$idx] = $pipes[$idx];
		}
	}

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
					$too_large = true;
					break 2;
				}
				$out .= $chunk;
			}
			else {
				$err .= $chunk;
				if (strlen($err) > $max_err) {
					$err = substr($err, -$max_err);
				}
			}
		}
	}

	if ($too_large || $read_error || !$write_ok) {
		@proc_terminate($process, 9);
	}

	foreach ($open as $fh) {
		if (is_resource($fh)) {
			fclose($fh);
		}
	}

	if ($too_large) {
		@proc_close($process);
		return array('code' => 1, 'body' => '', 'error' => 'refused: response exceeds ' . $max_out . ' bytes');
	}

	if (!$write_ok) {
		@proc_close($process);
		return array('code' => 1, 'body' => '', 'error' => 'fetch failed: cannot send request body');
	}

	if ($read_error) {
		@proc_close($process);
		return array('code' => 1, 'body' => '', 'error' => 'fetch failed: pipe read error');
	}

	/* 管道 EOF 不等于进程已退出（curl 可能在写完响应后继续收尾）；按同一
	 * deadline 轮询状态，超时先 SIGKILL 再回收，避免 proc_close 无界阻塞。 */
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
		return array('code' => 124, 'body' => '', 'error' => 'fetch failed: timed out');
	}

	return array('code' => intval($code), 'body' => $out, 'error' => $err);
}
