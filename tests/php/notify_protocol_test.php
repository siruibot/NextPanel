<?php
/**
 * 通知 / 远程备份 HTTP 重定向协议收敛回归（安全）。
 *
 * notify.api::httpRequest() 与 remotestorage.api WebDAV::request() 都启用
 * CURLOPT_FOLLOWLOCATION + 最多 3 次跳转，但未限定跟随协议。若管理员配置的
 * Webhook / WebDAV 地址（或被控远端）返回 30x 到 gopher://、dict:// 等协议，
 * libcurl 可能替面板发起非预期协议请求。现与 framework/lib/curl.lib.php 同口径
 * 显式把 CURLOPT_PROTOCOLS / CURLOPT_REDIR_PROTOCOLS 收紧到 HTTP|HTTPS。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';
$notify = (string) @file_get_contents($web . '/framework/api/notify.api.php');
$remote = (string) @file_get_contents($web . '/framework/api/remotestorage.api.php');

function proto_extract($src, $needle)
{
	$start = strpos($src, $needle);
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

$pass = 0;
$fail = 0;
function proto_check($label, $actual, $expected = true)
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

/* 第 148 轮起 httpRequest() 拆出单跳执行器 httpOnce() 并改为逐跳手动校验重定向：
 * 协议/响应体/跳数约束落在 httpOnce 与 httpRequest 方法体内，这里按两者合并结果断言。 */
$notifyHttp = proto_extract($notify, 'private function httpRequest(');
$notifyOnce = proto_extract($notify, 'private function httpOnce(');
proto_check('notify::httpRequest 方法存在', $notifyHttp !== '' && $notifyOnce !== '');
proto_check('notify::httpRequest 仍限制最多 3 次跳转',
	strpos($notifyHttp, '$max_redirs = 3;') !== false
	&& strpos($notifyOnce, 'CURLOPT_MAXREDIRS') !== false
	&& strpos($notifyOnce, 'CURLOPT_FOLLOWLOCATION, false') !== false);
proto_check('notify::httpRequest 限制主请求协议为 HTTP/HTTPS',
	strpos($notifyOnce, 'CURLOPT_PROTOCOLS') !== false
	&& strpos($notifyOnce, 'CURLPROTO_HTTP | CURLPROTO_HTTPS') !== false);
proto_check('notify::httpRequest 限制重定向协议为 HTTP/HTTPS',
	strpos($notifyOnce, 'CURLOPT_REDIR_PROTOCOLS') !== false
	&& strpos($notifyOnce, 'CURLOPT_FOLLOWLOCATION, false') !== false);
proto_check('notify::httpRequest 响应体截断为 1MiB（curl 与 stream 回退）',
	strpos($notifyOnce, 'CURLOPT_WRITEFUNCTION') !== false
	&& strpos($notifyOnce, '$resp_cap = 1048576;') !== false
	&& strpos($notifyHttp, 'stream_get_contents($fp, 1048576)') !== false);
proto_check('notify::httpRequest stream 回退限制最多 3 次跳转',
	strpos($notifyHttp, "'max_redirects' => 3") !== false
	&& strpos($notifyHttp, "'follow_location' => 0,") !== false);

$remoteReq = proto_extract($remote, 'private function request($method, $url');
$remoteOnce = proto_extract($remote, 'private function requestOnce(');
proto_check('remotestorage WebDAV::request 方法存在', $remoteReq !== '' && $remoteOnce !== '');
proto_check('remotestorage WebDAV 请求限制主协议与重定向协议为 HTTP/HTTPS',
	strpos($remoteOnce, 'CURLOPT_PROTOCOLS') !== false
	&& strpos($remoteOnce, 'CURLOPT_REDIR_PROTOCOLS') !== false
	&& strpos($remoteOnce, 'CURLPROTO_HTTP | CURLPROTO_HTTPS') !== false
	&& strpos($remoteOnce, 'CURLOPT_FOLLOWLOCATION, false') !== false
	&& strpos($remoteReq, '$max_redirs = 3;') !== false);
proto_check('remotestorage WebDAV/S3 响应体均限制 16MiB',
	substr_count($remote, '16777216') >= 2
	&& substr_count($remote, 'CURLOPT_WRITEFUNCTION') >= 2);
proto_check('remotestorage S3 显式校验对端证书与主机名',
	strpos($remote, 'curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true)') !== false
	&& strpos($remote, 'curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2)') !== false);

/* 第 61 轮：SMTP 应答读取必须有界（防恶意/异常服务器无限续行或超长行拖死 worker）。 */
$readlineSrc = proto_extract($notify, 'private function smtpReadLine(');
proto_check('notify::smtpReadLine 方法存在', $readlineSrc !== '');
if ($readlineSrc !== '') {
	$readlineSrc = str_replace('private function', 'public function', $readlineSrc);
	eval('class NotifySmtpReadProbe { ' . $readlineSrc . ' }');
	$probe = new NotifySmtpReadProbe();

	$fp = fopen('php://temp', 'w+b');
	fwrite($fp, "250-mail.example\r\n250-AUTH LOGIN PLAIN\r\n250 STARTTLS\r\n");
	rewind($fp);
	$normal = $probe->smtpReadLine($fp);
	fclose($fp);
	proto_check('多行 SMTP 应答（含 AUTH/STARTTLS）解析完整',
		is_array($normal) && $normal['code'] === 250 && count($normal['lines']) === 3);

	$fp = fopen('php://temp', 'w+b');
	fwrite($fp, str_repeat('250-' . str_repeat('A', 100) . "\r\n", 2000));
	rewind($fp);
	$t0 = microtime(true);
	$flood = $probe->smtpReadLine($fp);
	$elapsed = microtime(true) - $t0;
	fclose($fp);
	proto_check('超多行/超大 SMTP 应答有界拒绝（不无限累积内存）',
		$flood === false && $elapsed < 2.0);

	$fp = fopen('php://temp', 'w+b');
	fwrite($fp, '250-' . str_repeat('B', 200000));
	rewind($fp);
	$longline = $probe->smtpReadLine($fp);
	fclose($fp);
	proto_check('无换行超长 SMTP 应答行拒绝（不截断伪装合法应答）', $longline === false);

	$fp = fopen('php://temp', 'w+b');
	fwrite($fp, str_repeat('250-AUTH LOGIN PLAIN' . "\r\n", 130) . "250 OK\r\n");
	rewind($fp);
	$manylines = $probe->smtpReadLine($fp);
	fclose($fp);
	proto_check('续行数超上限（>128）拒绝', $manylines === false);
}

printf("\nPHP notify_protocol_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
