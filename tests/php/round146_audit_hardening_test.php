<?php
/**
 * 第 146 轮：
 * 1) 管理端 / 站点端 SSO 验签失败同样作废会话密钥（一次性交接，防重放猜测）；
 * 2) 远端存储 SFTP/WebDAV/S3 与通知 httpRequest 总超时兜底（0 不再等于永不超时）；
 * 3) 带凭据 / 签名的服务端请求禁止跟随 30x，跨主机不得携带认证信息；
 * 4) 产品售卖页用户名可用性检查对查询串参数做 URL 编码。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r146_check($label, $actual, $expected = true)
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

function r146_section_after($src, $needle, $length = 320)
{
	$pos = strpos($src, $needle);

	if ($pos === false) {
		return '';
	}

	return substr($src, $pos, $length);
}

/* ── 1. SSO 失败即作废会话密钥 ─────────────────────────────────── */
foreach (array('admin' => 'sess_key_admin', 'vhost' => 'sess_key_vhost') as $side => $key) {
	$src = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/' . $side . '/control/sso.ctl.php'));
	/* 成功分支 unset 与 registerRole 之间只隔着注释块（正则任意字符需 dotall） */
	$success_unset = preg_match(
		"/unset\(\\\$_SESSION\['" . $key . "'\]\);(?:.|\n)*?registerRole\('/",
		$src
	) === 1;
	/* 失败分支：bad_sign audit 之前必须出现 unset，且位于成功分支之后 */
	$deny_pos = strpos($src, "'reason' => 'bad_sign'");
	$fail_unset = strpos($src, "unset(\$_SESSION['" . $key . "']);");

	r146_check($side . ' 端 SSO 成功分支仍作废 ' . $key, $success_unset !== false);
	r146_check(
		$side . ' 端 SSO 验签失败同样作废 ' . $key . '（位于 bad_sign 审计之前）',
		$deny_pos !== false
		&& $fail_unset !== false
		&& $fail_unset < $deny_pos
		&& substr_count($src, "unset(\$_SESSION['" . $key . "']);") >= 2
	);
}

/* ── 2. 远端存储 / 通知 总超时兜底 ─────────────────────────────── */
$remote = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/framework/api/remotestorage.api.php'));
$notify = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/framework/api/notify.api.php'));

r146_check('remotestorage SFTP/WebDAV/S3 三处均对 0/非法超时兜底为 300s',
	substr_count($remote, "if (!is_numeric(\$timeout) || \$timeout <= 0) {\n\t\t\t\$timeout = 300;") >= 2
	&& substr_count($remote, '$timeout = 300;') >= 3);

$webdav_pos = strpos($remote, 'private function request($method, $url, $timeout, $upload = null');
$webdav_chunk = $webdav_pos === false ? '' : substr($remote, $webdav_pos, 2200);
/* 第 148 轮起 WebDAV 的 curl 设置拆入单跳执行器 requestOnce()，
 * UNRESTRICTED_AUTH / REDIR_PROTOCOLS 落在 requestOnce 内，request() 负责逐跳校验；
 * 这里同时断言两个方法体。 */
$webdav_once_pos = strpos($remote, 'private function requestOnce(');
$webdav_once_chunk = $webdav_once_pos === false ? '' : substr($remote, $webdav_once_pos, 2200);
r146_check('WebDAV 请求显式禁止跨主机重定向携带认证（UNRESTRICTED_AUTH=false）',
	$webdav_pos !== false
	&& $webdav_once_pos !== false
	&& strpos($webdav_chunk, '$max_redirs = 3;') !== false
	&& strpos($webdav_once_chunk, 'curl_setopt($ch, CURLOPT_UNRESTRICTED_AUTH, false);') !== false
	&& strpos($webdav_once_chunk, 'curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS') !== false);

r146_check('notify httpRequest 总超时收敛到 10s 下限 / 60s 上限',
	strpos($notify, "\$timeout = 10;") !== false
	&& strpos($notify, "\$timeout = 60;") !== false
	&& strpos($notify, 'if (!is_numeric($timeout) || $timeout <= 0) {') !== false);

$notify_curl_pos = strpos($notify, "\$timeout = 60;");
/* 第 148 轮起 curl_setopt 全部落在单跳执行器 httpOnce()，其位于 httpRequest()
 * 之前；单独抽取 httpOnce 方法体断言 UNRESTRICTED_AUTH=false。 */
$notify_once_pos = strpos($notify, 'private function httpOnce(');
$notify_once_chunk = $notify_once_pos === false ? '' : substr($notify, $notify_once_pos, 3600);
r146_check('notify curl 分支禁止跨主机重定向携带认证头',
	$notify_curl_pos !== false
	&& $notify_once_pos !== false
	&& strpos($notify_once_chunk, 'curl_setopt($ch, CURLOPT_UNRESTRICTED_AUTH, false);') !== false);

/* 退路分支（allow_url_fopen）不得跟随 30x，且保留 max_redirects 字面约束 */
r146_check('notify 与 healthprobe 流封装退路分支均关闭 follow_location 且保留 max_redirects',
	substr($notify, strpos($notify, '退路：allow_url_fopen') !== false ? strpos($notify, '退路：allow_url_fopen') : 0, 900)
		!== '' && preg_match("/'follow_location' => 0,\s*\n\s*'max_redirects' => 3,/", $notify) === 1);
$hp = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/framework/api/healthprobe.api.php'));
r146_check('healthprobe 流封装分支 follow_location=0 且保留 max_redirects=3',
	preg_match("/'follow_location' => 0,\s*\n\s*'max_redirects' => 3,/", $hp) === 1);

/* ── 3. 带凭据 / 签名的请求禁止跟随 30x ─────────────────────────── */
$whm = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/framework/lib/whm.lib.php'));
$whmdom = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/framework/lib/whmdom.lib.php'));
$shell = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/framework/api/shell.api.php'));
$cdn = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/framework/api/cdn.api.php'));

r146_check('WhmClient::call 在请求前强制 follow_location=0（Authorization 不外泄）',
	strpos($whm, "\$opts['http']['follow_location'] = 0;") !== false
	&& strpos($whm, "'max_redirects' => 3") !== false
	&& strpos($whm, "define('EP_WHM_DEFAULT_TIMEOUT', 60)") !== false);

r146_check('WhmdomClient 不再以 follow_location=1 携带 Basic 凭据',
	strpos($whmdom, "'follow_location' => 0,") !== false
	&& strpos($whmdom, "'follow_location' => 1") === false
	&& strpos($whmdom, "'max_redirects' => 3") !== false);

r146_check('shell.api sync_host_flow 与 cdn.api sync 均改为 follow_location=0',
	strpos($shell, "'follow_location' => 0,") !== false
	&& strpos($cdn, "'follow_location' => 0,") !== false
	&& strpos($cdn, "'max_redirects' => 3") !== false);

r146_check('webftp 内已无 follow_location=1 的鉴权/签名服务端请求',
	substr_count($whm, "'follow_location' => 1") === 2 /* 仅 whm.lib 两处初始化，call() 内覆盖为 0 */
	&& strpos($remote, "'follow_location' => 1") === false
	&& strpos($shell, "'follow_location' => 1") === false
	&& strpos($cdn, "'follow_location' => 1") === false
	&& strpos($hp, "'follow_location' => 1") === false);

/* ── 4. 产品售卖页用户名检查 URL 编码 ───────────────────────────── */
$sell = (string) @file_get_contents($web . '/admin/view/default/vhostproduct/sell.html');
r146_check('sell.html 用户名检查查询串已 encodeURIComponent',
	strpos($sell, "var url='?c=vhostproduct&a=ajaxCheckUser&name='+encodeURIComponent(name);") !== false
	&& strpos($sell, "a=ajaxCheckUser&name='+name;") === false);

echo "\nResult: {$pass} PASS, {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
