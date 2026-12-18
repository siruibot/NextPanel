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

$notifyHttp = proto_extract($notify, 'private function httpRequest(');
proto_check('notify::httpRequest 方法存在', $notifyHttp !== '');
proto_check('notify::httpRequest 仍限制最多 3 次跳转',
	strpos($notifyHttp, 'CURLOPT_MAXREDIRS') !== false && strpos($notifyHttp, 'FOLLOWLOCATION') !== false);
proto_check('notify::httpRequest 限制主请求协议为 HTTP/HTTPS',
	strpos($notifyHttp, 'CURLOPT_PROTOCOLS') !== false
	&& strpos($notifyHttp, 'CURLPROTO_HTTP | CURLPROTO_HTTPS') !== false);
proto_check('notify::httpRequest 限制重定向协议为 HTTP/HTTPS',
	strpos($notifyHttp, 'CURLOPT_REDIR_PROTOCOLS') !== false);
proto_check('notify::httpRequest 响应体截断为 1MiB（curl 与 stream 回退）',
	strpos($notifyHttp, 'CURLOPT_WRITEFUNCTION') !== false
	&& strpos($notifyHttp, 'stream_get_contents($fp, 1048576)') !== false);
proto_check('notify::httpRequest stream 回退限制最多 3 次跳转',
	strpos($notifyHttp, "'max_redirects' => 3") !== false);

$remoteReq = proto_extract($remote, 'private function request($method, $url');
proto_check('remotestorage WebDAV::request 方法存在', $remoteReq !== '');
proto_check('remotestorage WebDAV 请求限制主协议与重定向协议为 HTTP/HTTPS',
	strpos($remoteReq, 'CURLOPT_PROTOCOLS') !== false
	&& strpos($remoteReq, 'CURLOPT_REDIR_PROTOCOLS') !== false
	&& strpos($remoteReq, 'CURLPROTO_HTTP | CURLPROTO_HTTPS') !== false);
proto_check('remotestorage WebDAV/S3 响应体均限制 16MiB',
	substr_count($remote, '16777216') >= 2
	&& substr_count($remote, 'CURLOPT_WRITEFUNCTION') >= 2);
proto_check('remotestorage S3 显式校验对端证书与主机名',
	strpos($remote, 'curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true)') !== false
	&& strpos($remote, 'curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2)') !== false);

printf("\nPHP notify_protocol_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
