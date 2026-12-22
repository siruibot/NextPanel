<?php
/**
 * 第 143 轮：通知/健康探测执行边界主机强校验、流回退与 curl 协议收敛、
 * UI 渲染降级与滚动监听合帧回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r143_check($label, $actual, $expected = true)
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

function r143_extract($src, $needle)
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
		elseif ($src[$i] === '}') {
			--$depth;

			if ($depth === 0) {
				return substr($src, $start, $i - $start + 1);
			}
		}
	}

	return '';
}

$notify = (string) @file_get_contents($web . '/framework/api/notify.api.php');
$hp = (string) @file_get_contents($web . '/framework/api/healthprobe.api.php');
$css = (string) @file_get_contents($web . '/style/ep-theme.css');
$pub = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/style/public.js'));

$notifyCheck = r143_extract($notify, 'private function checkUrl(');
r143_check('notify checkUrl 方法存在', $notifyCheck !== '');
r143_check('notify checkUrl 拒绝畸形方括号主机字面量',
	strpos($notifyCheck, 'FILTER_VALIDATE_IP, FILTER_FLAG_IPV6') !== false
	&& strpos($notifyCheck, '主机名含非法字符') !== false);
r143_check('notify checkUrl 使用 RFC1123 域名标签校验',
	strpos($notifyCheck, '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?') !== false
	&& strpos($notifyCheck, 'strlen($host) > 253') !== false);

$notifyHttp = r143_extract($notify, 'private function httpRequest(');
$notifyOnce = r143_extract($notify, 'private function httpOnce(');
r143_check('notify httpRequest 主协议/跳转协议收紧为 HTTP|HTTPS',
	strpos($notifyOnce, 'CURLOPT_PROTOCOLS') !== false
	&& strpos($notifyOnce, 'CURLOPT_REDIR_PROTOCOLS') !== false
	&& strpos($notifyOnce, 'CURLPROTO_HTTP | CURLPROTO_HTTPS') !== false
	&& strpos($notifyOnce, 'CURLOPT_FOLLOWLOCATION, false') !== false);
r143_check('notify httpRequest 旧 libcurl 缺 REDIR_PROTOCOLS 时关闭跟随',
	strpos($notifyOnce, "defined('CURLOPT_REDIR_PROTOCOLS')") !== false
	&& strpos($notifyOnce, 'curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false)') !== false
	&& strpos($notifyOnce, 'CURLOPT_REDIR_PROTOCOLS') !== false);
r143_check('notify httpRequest 不直接调用已弃用的 curl_close',
	strpos($notify, 'curl_close($ch)') === false);

$probeHttp = r143_extract($hp, 'private function probeHttp(');
$probeHttpOne = r143_extract($hp, 'private function probeHttpOne(');
r143_check('healthprobe probeHttp 执行边界校验主机标签与 IPv6 字面量',
	strpos($probeHttp, 'FILTER_VALIDATE_IP, FILTER_FLAG_IPV6') !== false
	&& strpos($probeHttp, '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?') !== false);
r143_check('healthprobe probeHttp 主协议/跳转协议收紧为 HTTP|HTTPS',
	strpos($probeHttp, 'CURLOPT_PROTOCOLS') !== false
	&& strpos($probeHttp, 'CURLOPT_REDIR_PROTOCOLS') !== false
	&& strpos($probeHttp, 'CURLPROTO_HTTP | CURLPROTO_HTTPS') !== false
	&& strpos($probeHttp, 'CURLOPT_FOLLOWLOCATION, false') !== false);
r143_check('healthprobe probeHttp 保留证书/主机名校验',
	strpos($probeHttp, 'CURLOPT_SSL_VERIFYPEER, true') !== false
	&& strpos($probeHttp, 'CURLOPT_SSL_VERIFYHOST, 2') !== false);

$normalize = r143_extract($hp, 'public function normalize(');
r143_check('healthprobe normalize 入库边界强校验 URL 主机',
	strpos($normalize, 'parse_url($check_url, PHP_URL_HOST)') !== false
	&& strpos($normalize, 'FILTER_VALIDATE_IP, FILTER_FLAG_IPV6') !== false);

/* UI 渲染：减少毛玻璃合成成本 + 离屏卡片跳过渲染 + 滚动监听 rAF 合批 */
r143_check('主题含离屏渲染跳过（content-visibility）',
	strpos($css, 'content-visibility: auto') !== false);
r143_check('减少动画偏好下关闭毛玻璃 backdrop-filter',
	preg_match('/@media\s*\(prefers-reduced-motion:\s*reduce\)[\s\S]{0,1600}backdrop-filter:\s*none/', $css) === 1);
r143_check('public.js 滚动同步使用 rAF 合批并带可见态缓存',
	strpos($pub, 'syncQueued') !== false
	&& strpos($pub, 'applyScrollVisible') !== false
	&& strpos($pub, 'syncVisible') !== false
	&& strpos($pub, 'window.requestAnimationFrame(function () {') !== false);

echo "\nResult: {$pass} PASS, {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
