<?php
/**
 * 通知 Webhook 模板/请求头/SMTP IPv6 边界回归（安全 / 可靠性 / 可用性）。
 *
 * 1) validate() 原先只认 {title}/{content} 占位符，code 又支持 {title_json}/
 *    {content_json}：只用 _json 占位符的合法 JSON 模板会被拒绝保存。
 * 2) buildWebhookBody() 原用顺序 str_replace 且 JSON 模板中裸 {title}/{content}
 *    不转义：正文含引号会拼出非法 JSON 回退默认；正文含构造串可注入额外 JSON
 *    字段；标题含 {content} 字样会被二次展开。现 strtr 一次替换且 JSON 模板统一
 *    jsonString 转义。
 * 3) parseHeaders() 原只清洗 CR/LF：NUL 等控制字符可进入请求头；数组路径（DB
 *    已存 headers）的值含换行会按行拆成额外请求头。现统一清理控制字符并保留
 *    TAB。
 * 4) sendSmtp() 原直接拼 ssl://::1:465，validate() 允许的 IPv6 字面量无法连接；
 *    现由 smtpRemote() 自动加方括号。
 * 5) sendChannel() 入口统一 utf8Safe()，防止非法 UTF-8 让 json_encode 返回 false。
 * 6) GET Webhook 的查询串插在 #fragment 之前。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';
$src = (string) @file_get_contents($web . '/framework/api/notify.api.php');

if (!function_exists('ep_brand')) {
	function ep_brand()
	{
		return 'NextPanel';
	}
}
if (!function_exists('ep_brand_full')) {
	function ep_brand_full()
	{
		return 'NextPanel Admin';
	}
}
if (!function_exists('daocall')) {
	function daocall($mod, $func, $args = array())
	{
		return true;
	}
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/notify.api.php';

$pass = 0;
$fail = 0;
function nt_check($label, $actual, $expected = true)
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

function nt_private($obj, $name)
{
	$m = new ReflectionMethod($obj, $name);

	if (PHP_VERSION_ID < 80100) {
		$m->setAccessible(true);
	}

	return $m;
}

$api = new NotifyApi();
$mBuild = nt_private($api, 'buildWebhookBody');
$mHeaders = nt_private($api, 'parseHeaders');
$mSmtpRemote = nt_private($api, 'smtpRemote');
$mUtf8 = nt_private($api, 'utf8Safe');

$hook = array(
	'url' => 'https://example.com/hook',
	'method' => 'POST',
	'body_type' => 'json',
	'body_template' => '',
	'headers' => '',
	'sign_key' => '',
	'timeout' => 5,
);

/* 1. validate 占位符校验 */
$cfg_json_only = $hook;
$cfg_json_only['body_template'] = '{"msg":"{content_json}"}';
$r = $api->validate('webhook', $cfg_json_only);
nt_check('validate 接受仅含 {content_json} 的 JSON 模板', !empty($r['ok']));

$cfg_title_json = $hook;
$cfg_title_json['body_template'] = '{"title":"{title_json}"}';
$r = $api->validate('webhook', $cfg_title_json);
nt_check('validate 接受仅含 {title_json} 的 JSON 模板', !empty($r['ok']));

$cfg_no_ph = $hook;
$cfg_no_ph['body_template'] = '{"msg":"static"}';
$r = $api->validate('webhook', $cfg_no_ph);
nt_check('validate 拒绝无任何占位符的模板', empty($r['ok']));

/* 2. JSON 模板裸占位符自动转义，防非法 JSON 与字段注入 */
$title = 'T" , "injected": "yes';
$text = "line1\n\"k\":1";
$cfg = array('body_type' => 'json', 'body_template' => '{"title":"{title}","content":"{content}"}');
$out = $mBuild->invoke($api, $cfg, $title, $text);
$decoded = json_decode($out, true);
nt_check('JSON 模板裸 {title}/{content} 自动转义为合法 JSON',
	is_array($decoded) && isset($decoded['title'], $decoded['content'])
	&& $decoded['title'] === $title && $decoded['content'] === $text
	&& count($decoded) === 2 && !isset($decoded['injected']));

/* 3. _json 变体同样正确 */
$text2 = 'hello "x" \\ y';
$cfg = array('body_type' => 'json', 'body_template' => '{"msg":"{content_json}","t":"{title_json}"}');
$out = $mBuild->invoke($api, $cfg, 'T"1', $text2);
$decoded = json_decode($out, true);
nt_check('JSON 模板 _json 变体正确嵌入引号与反斜杠',
	is_array($decoded) && $decoded['msg'] === $text2 && $decoded['t'] === 'T"1');

/* 4. 标题含占位符字样不会被二次展开 */
$cfg = array('body_type' => 'json', 'body_template' => '{"t":"{title}","c":"{content}"}');
$out = $mBuild->invoke($api, $cfg, 'A{content}B', 'REAL');
$decoded = json_decode($out, true);
nt_check('替换结果含占位符字样不会被二次展开',
	is_array($decoded) && $decoded['t'] === 'A{content}B' && $decoded['c'] === 'REAL');

/* 5. 非法 JSON 模板回退默认载荷 */
$cfg = array('body_type' => 'json', 'body_template' => '{"bad": "{content}"');
$out = $mBuild->invoke($api, $cfg, 'T', 'C');
$decoded = json_decode($out, true);
nt_check('非法 JSON 模板回退默认载荷',
	is_array($decoded) && $decoded['title'] === 'T' && $decoded['content'] === 'C'
	&& isset($decoded['source'], $decoded['time']));

/* 6. form/text 模板正确且不二次展开 */
$cfg = array('body_type' => 'form', 'body_template' => 'prefix-{title}');
$out = $mBuild->invoke($api, $cfg, 'a&b=c', 'BODY');
parse_str($out, $q);
nt_check('form 模板经 http_build_query 编码后原值还原',
	isset($q['title'], $q['content']) && $q['title'] === 'prefix-a&b=c' && $q['content'] === 'BODY');

$cfg = array('body_type' => 'text', 'body_template' => 'T={title} C={content}');
$out = $mBuild->invoke($api, $cfg, '{content}', 'X');
nt_check('text 模板占位符一次替换不二次展开', $out === 'T={content} C=X');

/* 7. parseHeaders 文本输入：去控制字符/受保护头/非法 key，保留 TAB */
$raw = "X-Test: ok\r\nX-Nul: a\x00b\r\nContent-Length: 5\r\nHost: evil\r\n"
	. "Connection: close\r\nContent-Type: text\r\nX-Ep-Signature: fake\r\n"
	. "X-Ep-Timestamp: 1\r\nBad Key: v\r\nX-Ok:  v\tw  \r\n";
$parsed = $mHeaders->invoke($api, $raw);
nt_check('parseHeaders 清理控制字符并丢弃受保护/非法头',
	is_array($parsed) && isset($parsed['X-Test'], $parsed['X-Nul'], $parsed['X-Ok'])
	&& $parsed['X-Test'] === 'ok' && $parsed['X-Nul'] === 'ab' && $parsed['X-Ok'] === "v\tw"
	&& !isset($parsed['Content-Length']) && !isset($parsed['Host'])
	&& !isset($parsed['Connection']) && !isset($parsed['Content-Type'])
	&& !isset($parsed['X-Ep-Signature']) && !isset($parsed['X-Ep-Timestamp'])
	&& !isset($parsed['Bad Key']));

/* 8. parseHeaders 数组输入不拆行注入，且已规范化数组幂等 */
$arr = array(
	'X-A' => "v\r\nX-Evil: pwn",
	"X-B\r\nX-Inj" => 'v',
	'Content-Type' => 'text/plain',
	'X-C' => "ok\x00",
);
$parsed_arr = $mHeaders->invoke($api, $arr);
$again = $mHeaders->invoke($api, $parsed_arr);
nt_check('parseHeaders 数组值含换行不会拆出额外请求头',
	is_array($parsed_arr) && !isset($parsed_arr['X-Evil']) && !isset($parsed_arr['X-Inj'])
	&& isset($parsed_arr['X-A']) && $parsed_arr['X-A'] === 'vX-Evil: pwn'
	&& isset($parsed_arr['X-C']) && $parsed_arr['X-C'] === 'ok'
	&& !isset($parsed_arr['Content-Type'])
	&& $again === $parsed_arr);

$cfg_h = $hook;
$cfg_h['headers'] = $parsed_arr;
$v = $api->validate('webhook', $cfg_h);
nt_check('validate 对已规范化 headers 幂等保留', !empty($v['ok']) && $v['cfg']['headers'] === $parsed_arr);

/* 9. SMTP IPv6 字面量自动加方括号 */
$sm_dom = $mSmtpRemote->invoke($api, array('host' => 'smtp.example.com', 'port' => 587, 'secure' => 'tls'));
$sm_v6 = $mSmtpRemote->invoke($api, array('host' => '::1', 'port' => 465, 'secure' => 'ssl'));
$sm_v4 = $mSmtpRemote->invoke($api, array('host' => '192.0.2.1', 'port' => 25, 'secure' => 'none'));
nt_check('smtpRemote 正确组装域名/IPv4 与 IPv6 方括号地址',
	$sm_dom === 'tcp://smtp.example.com:587'
	&& $sm_v6 === 'ssl://[::1]:465'
	&& $sm_v4 === 'tcp://192.0.2.1:25');

$smtp = $api->validate('smtp', array(
	'host' => '::1',
	'port' => 465,
	'secure' => 'ssl',
	'from' => 'a@example.com',
	'to' => 'b@example.com',
	'user' => '',
	'pass' => '',
	'timeout' => 3,
));
nt_check('validate 接受 IPv6 SMTP 主机并与 smtpRemote 一致',
	!empty($smtp['ok']) && $smtp['cfg']['host'] === '::1'
	&& $mSmtpRemote->invoke($api, $smtp['cfg']) === 'ssl://[::1]:465');

/* 10. utf8Safe 清洗非法字节，合法内容原样返回 */
$bad_utf8 = "ERR-\xB2\xE2-End";
$safe = $mUtf8->invoke($api, $bad_utf8);
nt_check('utf8Safe 将非法 UTF-8 洗成合法 UTF-8',
	is_string($safe) && $safe !== '' && preg_match('//u', $safe) === 1);
$cn = '中文通知';
nt_check('utf8Safe 对合法中文原样返回', $mUtf8->invoke($api, $cn) === $cn);

/* 11. 静态接线：sendChannel 入口 UTF-8 清洗、GET 查询串在 fragment 前、smtpRemote 已接线 */
nt_check('sendChannel 入口调用 utf8Safe 清洗标题与正文',
	strpos($src, '$title = $this->utf8Safe($title);') !== false
	&& strpos($src, '$text = $this->utf8Safe($text);') !== false);
nt_check('sendSmtp 使用 smtpRemote 且 GET 模式处理 fragment',
	strpos($src, '$remote = $this->smtpRemote($cfg);') !== false
	&& strpos($src, '$fragment = substr($url, $hash);') !== false
	&& strpos($src, "http_build_query(array('title' => \$title, 'content' => \$text)) . \$fragment") !== false);

printf("\nPHP notify_template_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
