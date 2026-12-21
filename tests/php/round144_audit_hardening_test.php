<?php
/**
 * 第 144 轮：DNS 凭据加密升级(GCM/CBC 兼容)与对外请求安全、计划任务 URL SSRF 防护、
 * 安全/CDN 预设收尾同步、污染头补齐与前端渲染/可用性回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r144_check($label, $actual, $expected = true)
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

function r144_extract($src, $needle)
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

$dns = (string) @file_get_contents($web . '/framework/api/dnsapi.api.php');
$cron = (string) @file_get_contents($web . '/framework/api/admincron.api.php');
$sec = (string) @file_get_contents($web . '/framework/api/secpreset.api.php');
$cdn = (string) @file_get_contents($web . '/framework/api/cdnpreset.api.php');
$dialog = (string) @file_get_contents($web . '/style/dialog.js');
$pubjs = str_replace("\r\n", "\n", (string) @file_get_contents($web . '/style/public.js'));
$many = (string) @file_get_contents($web . '/admin/view/default/scripts/manynode.js');
$fm = (string) @file_get_contents($web . '/admin/view/default/filemanager/utils.js');
$mainH = (string) @file_get_contents($web . '/admin/view/default/main.html');
$cronH = (string) @file_get_contents($web . '/admin/view/default/admincron/list.html');
$migrateH = (string) @file_get_contents($web . '/admin/view/default/migrate/addfrom.html');
$css = (string) @file_get_contents($web . '/style/ep-theme.css');

/* ── 1. DNS 凭据加密与对外请求安全 ─────────────────────────── */
$enc = r144_extract($dns, 'function encryptSecret(');
$dec = r144_extract($dns, 'function decryptSecret(');
r144_check('dnsapi encryptSecret/decryptSecret 存在', $enc !== '' && $dec !== '');
r144_check('encryptSecret 优先 AES-256-GCM 且保留 enc: 前缀',
	strpos($enc, "aes-256-gcm") !== false
	&& strpos($enc, "random_bytes(12)") !== false
	&& strpos($enc, "return 'enc:' . base64_encode(\$iv . \$tag . \$cipher);") !== false);
r144_check('decryptSecret 篡改回退失败返回空串且兼容旧 CBC/encg 前缀',
	strpos($dec, 'strlen($raw) <= 12') !== false
	&& strpos($dec, "return '';") !== false
	&& strpos($dec, "'aes-256-cbc'") !== false
	&& strpos($dec, "strpos(\$stored, 'encg:') === 0") !== false);

$httpFn = r144_extract($dns, 'private function http(');
r144_check('dnsapi http 手工重定向且每次跳转重校验目标',
	$httpFn !== ''
	&& strpos($httpFn, 'CURLOPT_FOLLOWLOCATION => false') !== false
	&& strpos($dns, '$this->resolveDnsRedirect($url, $resp_headers[\'location\'])') !== false
	&& strpos($dns, '$this->dnsSameOrigin($url, $next)') !== false);
r144_check('dnsapi 跨源跳转剥离敏感请求头',
	strpos($dns, "preg_match('/^(authorization|x-api-key|x-auth-token|cookie|proxy-authorization)\\s*:/i', \$h)") !== false);
r144_check('dnsapi http 限制响应体 4MiB 与重定向上限 3',
	strpos($httpFn, '4194304') !== false
	&& strpos($httpFn, 'CURLOPT_MAXREDIRS => 3') !== false
	&& strpos($httpFn, 'CURLOPT_WRITEFUNCTION') !== false);
r144_check('dnsapi hw_endpoint 校验 region 合法格式并回退默认区',
	strpos(r144_extract($dns, 'function hw_endpoint('), '[a-z]{2}-[a-z0-9]+-\d+') !== false
	&& strpos(r144_extract($dns, 'function hw_endpoint('), 'ap-southeast-1') !== false);
$nsApi = r144_extract($dns, 'function ns_api(');
r144_check('dnsapi ns_api 使用 POST 与 urlencoded 编码',
	$nsApi !== ''
	&& strpos($nsApi, 'http_build_query') !== false
	&& strpos($nsApi, 'x-www-form-urlencoded') !== false
	&& strpos($nsApi, "'https://www.namesilo.com/api/' . rawurlencode(\$action), 'POST', http_build_query(\$q)") !== false);
r144_check('dnsapi saveCredential 校验 PDNS URL 与 server_id/region 白名单',
	strpos(r144_extract($dns, 'function saveCredential('), 'PowerDNS 的 API URL 必须是合法的 http:// 或 https:// 地址') !== false
	&& strpos(r144_extract($dns, 'function saveCredential('), 'PowerDNS 的 Server ID 仅允许字母数字、下划线与连字符') !== false
	&& strpos($dns, 'PDNS_Url 非法') !== false
	&& strpos($dns, '/^[A-Za-z0-9_-]{1,64}$/') !== false);

/* ── 2. 计划任务 URL SSRF 防护 ─────────────────────────────── */
$valid = r144_extract($cron, 'private function validTaskUrl(');
r144_check('admincron validTaskUrl 存在并拦截内网/本地/元数据主机',
	$valid !== ''
	&& strpos($valid, 'metadata.google.internal') !== false
	&& strpos($valid, "'localhost'") !== false
	&& strpos($valid, 'FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE') !== false
	&& strpos($valid, "'http'") !== false
	&& strpos($valid, "'https'") !== false);
$runUrl = r144_extract($cron, 'private function runUrl(');
r144_check('admincron runUrl 手动跳转逐跳校验且限 3 跳/1MiB',
	$runUrl !== ''
	&& strpos($runUrl, '$this->validTaskUrl($url)') !== false
	&& strpos($runUrl, '$this->validTaskUrl($next)') !== false
	&& strpos($runUrl, "'max_redirects' => 3") !== false
	&& strpos($runUrl, "'follow_location' => 0") !== false
	&& strpos($runUrl, 'stream_get_contents($fp, 1048576)') !== false);
r144_check('admincron runUrl 仅 2xx 视为成功且提供跳转解析',
	strpos($runUrl, '$ok = $code >= 200 && $code < 300;') !== false
	&& r144_extract($cron, 'private function resolveRedirectUrl(') !== '');

/* ── 3. 安全预设 / CDN 预设收尾同步与污染头补齐 ─────────────── */
$applyAll = r144_extract($sec, 'public function applyAll(');
r144_check('secpreset applyAll 统计失败功能并纳入 success 判定',
	$applyAll !== ''
	&& strpos($applyAll, 'features_failed') !== false
	&& strpos($applyAll, '$failedFeatures') !== false
	&& strpos($applyAll, '=== 0 && $failedFeatures === 0') !== false);
$secNew = r144_extract($sec, 'public function applyForNewVhost(');
r144_check('secpreset applyForNewVhost 生效后触发站点同步序号更新',
	$secNew !== ''
	&& strpos($secNew, "apicall('vhost', 'updateVhostSyncseq', array(\$vhost))") !== false);
$cdnNew = r144_extract($cdn, 'public function applyForNewVhost(');
r144_check('cdnpreset applyForNewVhost 合并边缘防护并触发节点全量同步',
	$cdnNew !== ''
	&& strpos($cdnNew, 'applyEdgeGuard') !== false
	&& strpos($cdnNew, "apicall('cdnPrimary', 'sync_all', array())") !== false
	&& strpos($cdnNew, '触发 CDN 节点全量同步失败') !== false);

r144_check('secpreset 新增 X-Forwarded 旧别名污染头拦截链',
	strpos($sec, "const CHAIN_POISON_XFORWARDED = 'secpreset_poison_xforwarded_v1';") !== false
	&& strpos($sec, "'header' => 'X-Forwarded',") !== false
	&& strpos($sec, "'val' => '^[A-Za-z0-9._:\[\],;=\\x22 -]{1,512}$',") !== false);
r144_check('cdnpreset 边缘污染头补齐 X-Forwarded',
	strpos($cdn, "'xforwarded' => array('secpreset_cdn_poison_xforwarded_v1', 'X-Forwarded'),") !== false);

/* ── 4. 前端安全/渲染/可用性 ──────────────────────────────── */
r144_check('dialog content 采用 template 惰性解析并净化脏标签/事件属性',
	strpos($dialog, 'function sanitizeHtml(markup)') !== false
	&& strpos($dialog, "doc.createElement('template')") !== false
	&& strpos($dialog, 'javascript|vbscript|data\\s*:\\s*text\\/html') !== false
	&& strpos($dialog, 'appendChild(doc.importNode(sanitizeHtml(html), true))') !== false);
r144_check('dialog html/text 统一经 content 与 textContent，保留焦点回归字面',
	strpos($dialog, 'Dialog.prototype.html = function (html)') !== false
	&& strpos($dialog, 'Dialog.prototype.text = function (text)') !== false
	&& strpos($dialog, 'this._returnFocus = opener;') !== false
	&& strpos($dialog, 'returnFocus.focus({ preventScroll: true });') !== false);
r144_check('public.js 提供超时兜底 function_checkon 与旧拼写别名',
	preg_match('/function function_checkon\(url,\s*data\)/', $pubjs) === 1
	&& strpos($pubjs, 'function functoin_checkon(url, data)') !== false
	&& strpos($pubjs, 'timeout: 15000') !== false);
r144_check('manynode 异步队列分批检测且 testNode 走 POST',
	strpos($many, 'manynodeQueue') !== false
	&& strpos($many, "type:'post',url:'?c=manynode&a=testNode'") !== false
	&& strpos($many, "attr('data-node')") !== false
	&& strpos($many, 'timeout: 15000') !== false);
r144_check('filemanager 写请求统一 postJson 超时兜底并新增路径样式类',
	strpos($fm, 'function postJson(url, data, onOk)') !== false
	&& strpos($fm, '请求超时，请重试') !== false
	&& strpos($fm, 'ep-path-link') !== false
	&& strpos($css, '.ep-path-sep') !== false
	&& strpos($css, '.ep-path-link') !== false);
r144_check('main.html 进度条合成层缩放与请求超时中止',
	strpos($mainH, "'scaleX('") !== false
	&& strpos($mainH, 'transform:scaleX(') !== false
	&& strpos($mainH, 'AbortController') !== false);
r144_check('admincron 日志弹层可访问性/竞态中止与关闭清理',
	strpos($cronH, 'aria-hidden="true"') !== false
	&& strpos($cronH, 'ep:modal-open') !== false
	&& strpos($cronH, 'ep:modal-close') !== false
	&& strpos($cronH, 'logReq.abort') !== false);
r144_check('migrate 轮询退避且错误分支不再调用未定义 showMsg',
	strpos($migrateH, 'migrateRetryDelay') !== false
	&& strpos($migrateH, "console.warn('migrate whmQuery failed: ' + status)") !== false
	&& strpos($migrateH, 'showMsg(') === false);
r144_check('主题毛玻璃仅在弹层可见时启用 + 进度动画走 transform + 静音降载背景',
	preg_match('/@supports[^{]*\{[\s\S]{0,300}backdrop-filter:\s*blur\(4px\)/', $css) === 1
	&& strpos($css, ':not([style*="display: none"]):not([style*="display:none"])') !== false
	&& strpos($css, 'transition: transform 0.3s ease') !== false
	&& preg_match('/@media\s*\(prefers-reduced-motion:\s*reduce\)[\s\S]{0,2400}background-attachment:\s*scroll/', $css) === 1);

echo "\nResult: {$pass} PASS, {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
