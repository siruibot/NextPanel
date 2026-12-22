<?php
/**
 * 第 147 轮：
 * 1) 管理员配置类 URL 校验（urlguard 新增 ep_admin_http_target / ep_is_admin_http_url，
 *    允许内网自建服务、拒绝云元数据 169.254.169.254 / fd00:ec2::254 与 userinfo）；
 * 2) whmshell 命令注入汇聚点加固（call 模板名白名单、vh/attr 拒绝可逃逸引号元字符）；
 * 3) restore 目录穿越入口校验、wgetFtpfile 目录/文件名校验、锁文件与 shell 结果方法存在性；
 * 4) 远端存储 SFTP 协议白名单（无 CURLPROTO_ALL 回退）、响应体 16MiB 上限、saveRecord 事务、
 *    FTP/SFTP 主机字符校验、私钥路径不回显、WebDAV/S3 端点元数据拒绝、safePath 折叠 `..`；
 * 5) 通知 checkUrl 元数据拒绝；DNS API PDNS_Url 校验 / http 逐跳 ep_is_admin_http_url /
 *    TXT 引号转义 / 阿里云 SignatureNonce 随机 / apilog 软链拒绝；
 * 6) ACME 节流 last_error 脱敏、clear() 空域保护、admin restore.ctl 空目录与占位清理、
 *    cert 自定义 ACME directory 元数据拒绝、certtask docFile 拒绝软链与 cron 行转义、
 *    backup 通配符/列表文件转义与锁文件软链拒绝、admincron appendLog 软链拒绝。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r147_check($label, $actual, $expected = true)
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

function r147_src($path)
{
	return str_replace("\r\n", "\n", (string) @file_get_contents($path));
}

/* ── 1. urlguard：管理员目标校验纯函数 ─────────────────────────── */
require_once $web . '/framework/lib/urlguard.php';

r147_check('urlguard 定义 ep_admin_http_target 与 ep_is_admin_http_url',
	function_exists('ep_admin_http_target') && function_exists('ep_is_admin_http_url'));

$meta_ips = array('169.254.169.254', 'fd00:ec2::254');
foreach ($meta_ips as $mip) {
	$t = ep_admin_http_target('http://' . $mip . '/latest/meta-data/', array($mip));
	r147_check('ep_admin_http_target 拒绝云元数据地址 ' . $mip, $t === false);
}

$lan = ep_admin_http_target('http://192.168.1.10:8080/backup', array('192.168.1.10'));
r147_check('ep_admin_http_target 允许内网自建服务地址',
	is_array($lan) && $lan['host'] === '192.168.1.10' && $lan['port'] === 8080
	&& strpos($lan['resolve'], '192.168.1.10:8080:192.168.1.10') !== false);

$loop = ep_admin_http_target('http://127.0.0.1:9000', array('127.0.0.1'));
r147_check('ep_admin_http_target 允许回环地址（本机 MinIO 等）', is_array($loop));

r147_check('ep_admin_http_target 拒绝 userinfo / 非 http(s) / 非法端口',
	ep_admin_http_target('http://user:pass@192.168.1.1/', array('192.168.1.1')) === false
	&& ep_admin_http_target('ftp://192.168.1.1/', array('192.168.1.1')) === false
	&& ep_admin_http_target('http://evil;id/') === false
	&& ep_is_admin_http_url('file:///etc/passwd') === false);

r147_check('ep_http_target 公网模式仍拒绝内网地址（与管理员模式区分）',
	ep_http_target('http://192.168.1.10/', true, array('192.168.1.10')) === false
	&& ep_http_target('https://1.1.1.1/', true, array('1.1.1.1')) !== false);

/* ── 2. whmshell 命令注入汇聚点 ─────────────────────────────────── */
$shell = r147_src($web . '/framework/api/shell.api.php');

$whm_pos = strpos($shell, 'public function whmshell($call, $vh, $attr = array())');
$whm_chunk = $whm_pos === false ? '' : substr($shell, $whm_pos, 3200);

r147_check('whmshell 校验 $call 模板名白名单',
	$whm_pos !== false
	&& strpos($whm_chunk, "if (\$call === '') {") !== false
	&& strpos($whm_chunk, "preg_match('/^[a-z0-9_]{1,32}$/', \$call)") !== false);

/* 注意：这里用单引号正则在文件里是「反斜杠双写」的字面文本，断言也必须双写。 */
r147_check('whmshell 校验 $vh 拒绝控制字符/引号/$/反引号/反斜杠/分号/管道/..',
	strpos($whm_chunk, "strpos(\$vh, '..') !== false") !== false
	&& strpos($whm_chunk, "preg_match('/[\\x00-\\x20\\x7f\\'\"`\$\\\\\\\\;&|<>]/', \$vh)") !== false);

r147_check('whmshell 校验属性键名与属性值元字符',
	strpos($whm_chunk, "preg_match('/^[a-z0-9_]{1,32}$/', \$k)") !== false
	&& strpos($whm_chunk, "preg_match('/[\\x00-\\x1f\\x7f\\'\"`\$\\\\\\\\]/', \$v)") !== false);

r147_check('sync_host_flow 日志输出签名 URL 已脱敏（不再打印 r/s/s2）',
	strpos($shell, "echo 'url=' . \$scheme . '://' . \$host . ':'") !== false
	&& strpos($shell, '" (signed)\r\n"') !== false
	&& strpos($shell, 'echo $url . "\r\n"') === false);

r147_check('sync_host_flow 仍保留 follow_location=0 与主机字符白名单',
	strpos($shell, "'follow_location' => 0,") !== false
	&& strpos($shell, "preg_match('/^(\\[[0-9A-Fa-f:.]+\\]|[A-Za-z0-9._-]+)$/', \$host)") !== false);

/* ── 3. restore 路径穿越 / 可靠性 ───────────────────────────────── */
$restore = r147_src($web . '/framework/api/restore.api.php');

r147_check('restore() 入口校验 dir 白名单（拦截 ../ 穿越）',
	strpos($restore, "preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', \$dir)") !== false
	&& strpos($restore, "strpos(\$dir, '..') !== false") !== false
	&& strpos($restore, 'restore dir is invalid') !== false);

r147_check('wgetFtpfile 拒绝 dir/file 含 .. 与路径分隔符',
	strpos($restore, "strpos(\$dir, '..') !== false || strpos(\$dir, '/') !== false || strpos(\$dir, '\\\\') !== false") !== false
	&& strpos($restore, "strpos(\$file, '..') !== false || strpos(\$file, '/') !== false || strpos(\$file, '\\\\') !== false") !== false
	&& strpos($restore, 'invalid backup dir/file') !== false);

r147_check('restore acquireLock 拒绝软链锁文件',
	strpos($restore, "if (@is_link(\$dir . 'ep_backup.lock')) {") !== false);

r147_check('restore shellResult 调用 getCode 前校验 method_exists',
	strpos($restore, "if (!is_object(\$result) || !method_exists(\$result, 'getCode')) {") !== false);

/* ── 4. 远端存储 ────────────────────────────────────────────────── */
$remote = r147_src($web . '/framework/api/remotestorage.api.php');

/* 只检查代码行（注释里提到 CURLPROTO_ALL 是在解释历史，不算回退）。 */
$remote_code = preg_replace('~/\*.*?\*/~s', '', $remote);
$remote_code = preg_replace('~//[^\n]*~', '', $remote_code);
r147_check('remotestorage SFTP 不再回退 CURLPROTO_ALL',
	strpos($remote_code, 'CURLPROTO_ALL') === false
	&& substr_count($remote_code, "curl_setopt(\$ch, CURLOPT_PROTOCOLS, CURLPROTO_SFTP);") >= 1
	&& strpos($remote_code, '当前 curl 不支持 SFTP 协议') !== false);

r147_check('remotestorage SFTP 非下载响应分块累积并设 16MiB 上限',
	strpos($remote, "\$sftp_buf = '';") !== false
	&& strpos($remote, '$sftp_overflow = false;') !== false
	&& strpos($remote, 'CURLOPT_RETURNTRANSFER, false') !== false
	&& strpos($remote, 'CURLOPT_WRITEFUNCTION') !== false
	&& strpos($remote, '16777216') !== false
	&& strpos($remote, 'SFTP 响应超过 16MiB 上限') !== false
	&& strpos($remote, 'SFTP 传输失败（curl errno=') !== false);

r147_check('remotestorage saveRecord 使用事务包裹 active=0 与 INSERT',
	strpos($remote, '$own_tx = !$pdo->inTransaction();') !== false
	&& strpos($remote, '$pdo->beginTransaction();') !== false
	&& strpos($remote, '$ok ? $pdo->commit() : $pdo->rollBack();') !== false
	&& strpos($remote, 'UPDATE remote_storage SET active=0') !== false);

r147_check('remotestorage FTP/SFTP 主机地址字符白名单',
	strpos($remote, "preg_match('/^([A-Za-z0-9._-]+|\\[[0-9A-Fa-f:.]+\\])$/', \$this->host)") !== false
	&& substr_count($remote, 'FTP 主机地址含非法字符') >= 1
	&& substr_count($remote, '主机地址含非法字符') >= 2);

r147_check('remotestorage SFTP 私钥校验拒绝 .. 与软链且不回显路径',
	strpos($remote, "strpos(\$this->key, '..') !== false || @is_link(\$this->key)") !== false
	&& strpos($remote, '私钥文件不存在') !== false
	&& preg_match('/私钥文件不存在[^\n]*\$this->key/', $remote) === 0);

r147_check('remotestorage WebDAV / S3 端点拒绝元数据与 userinfo',
	strpos($remote, 'WebDAV 地址不被允许（含用户信息、非法主机或云元数据地址）') !== false
	&& strpos($remote, 'S3 Endpoint 不被允许（含用户信息、非法主机或云元数据地址）') !== false
	&& substr_count($remote, 'ep_is_admin_http_url(') >= 2);

r147_check('remotestorage safePath 折叠 .. 段不得越过根',
	strpos($remote, "if (\$seg === '..') {") !== false
	&& strpos($remote, 'array_pop($segs);') !== false);

/* ── 5. 通知 / DNS API ─────────────────────────────────────────── */
$notify = r147_src($web . '/framework/api/notify.api.php');

r147_check('notify checkUrl 拒绝云元数据地址与非法 URL',
	strpos($notify, "\$check_host === '169.254.169.254'") !== false
	&& strpos($notify, "strtolower(\$check_host) === 'fd00:ec2::254'") !== false
	&& strpos($notify, 'ep_is_admin_http_url($url)') !== false
	&& strpos($notify, '不允许使用元数据地址') !== false);

$dnsapi = r147_src($web . '/framework/api/dnsapi.api.php');

r147_check('dnsapi pdns_api 校验 PDNS_Url 拒绝元数据与非法地址',
	strpos($dnsapi, 'ep_is_admin_http_url($base)') !== false
	&& strpos($dnsapi, 'PDNS_Url 不被允许（含用户信息、非法主机或云元数据地址）') !== false);

r147_check('dnsapi http() 逐跳校验重定向目标（拒绝元数据/userinfo/非 http(s)）',
	strpos($dnsapi, "ep_is_admin_http_url(\$url)") !== false
	&& strpos($dnsapi, '目标地址不被允许（含用户信息、非法协议或云元数据地址）') !== false
	&& strpos($dnsapi, "if (substr(\$location, 0, 2) === '//') {") !== false
	&& strpos($dnsapi, "return strtolower(\$b['scheme']) . ':' . \$location;") !== false);

r147_check('dnsapi pdns_txt 对 TXT 内容转义反斜杠与双引号后加引号',
	strpos($dnsapi, "str_replace(array('\\\\', '\"'), array('\\\\\\\\', '\\\\\"'), strval(\$rec['value']))") !== false
	&& strpos($dnsapi, "str_replace(array('\\\\', '\"'), array('\\\\\\\\', '\\\\\"'), strval(\$txtvalue))") !== false
	&& strpos($dnsapi, "'content' => '\"' . \$rec['value'] . '\"'") === false);

r147_check('dnsapi 阿里云 SignatureNonce 改为 random_bytes 生成（ali_nonce）',
	strpos($dnsapi, 'private function ali_nonce()') !== false
	&& strpos($dnsapi, "random_bytes(16)") !== false
	&& strpos($dnsapi, "'SignatureNonce' => \$this->ali_nonce(),") !== false);

r147_check('dnsapi apilog 写日志前拒绝软链',
	preg_match('/\$f = \$dir \. \'\/dnsapi\.log\';\s*\n\s*if \(@is_link\(\$f\)\) \{\s*\n\s*return;/', $dnsapi) === 1);

/* ── 6. 节流 / 控制面 / 备份 ────────────────────────────────────── */
$throttle = r147_src($web . '/framework/api/acmethrottle.api.php');

r147_check('acmethrottle recordFail 落库前脱敏凭据/签名',
	strpos($throttle, '$err = $this->maskErrorText($err);') !== false
	&& strpos($throttle, 'private function maskErrorText($text)') !== false
	&& strpos($throttle, '$m[1] . \'***@\'') !== false
	&& strpos($throttle, '$m[1] . $m[2] . \'=***\'') !== false);

r147_check('acmethrottle clear() 空域需显式 $all=true 才清空全部',
	strpos($throttle, 'public function clear($domain = \'\', $all = false)') !== false
	&& strpos($throttle, "if (!\$all) {\n\t\t\t\treturn array('code' => 1, 'msg' => '缺少域名，拒绝清空全部节流记录');") !== false);

$restoreCtl = r147_src($web . '/admin/control/restore.ctl.php');

r147_check('admin restore.ctl 空目录不写 setting 且移除 aaaa 占位',
	strpos($restoreCtl, "if (\$dir !== '') {") !== false
	&& strpos($restoreCtl, "daocall('setting', 'add', array('backup_now_dir', \$dir));") !== false
	&& strpos($restoreCtl, "请先选择要恢复的备份目录") !== false
	&& strpos($restoreCtl, "\$str = 'aaaa';") === false);

$certCtl = r147_src($web . '/api/control/cert.ctl.php');

r147_check('cert.ctl 自定义 ACME directory 经 ep_is_admin_http_url 驳回元数据地址',
	strpos($certCtl, "if (function_exists('ep_is_admin_http_url') && !ep_is_admin_http_url(\$ca)) {") !== false);

$certtask = r147_src($web . '/framework/api/certtask.api.php');

r147_check('certtask docFile 拒绝 docRoot 软链',
	strpos($certtask, "if (@is_link(\$docRoot)) {") !== false
	&& strpos($certtask, "if (\$base === false || @is_link(\$base)) {") !== false);

r147_check('certtask install_cron 对 php 与 runner 路径 escapeshellarg',
	strpos($certtask, "\$line = \"* * * * * root \" . escapeshellarg(\$php) . \" \" . escapeshellarg(\$runner) . \" > /dev/null 2>&1\\n\";") !== false);

$backup = r147_src($web . '/framework/api/backup.api.php');

r147_check('backup.api 列表文件参数转义、etc 通配符引号外转义',
	strpos($backup, "\$cmd .= ' ' . escapeshellarg('@mysql.nb.txt');") !== false
	&& strpos($backup, "escapeshellarg(\$etc_real) . '*';") !== false
	&& strpos($backup, "escapeshellarg(\$this->kangle_etc_dir) . '*';") === false
	&& strpos($backup, "escapeshellarg(\$this->filesavedir . \$filename) . ' ' . escapeshellarg(\$etc_real) . '*';") !== false);

r147_check('backup acquireLock 拒绝软链锁文件',
	strpos($backup, "if (@is_link(\$dir . 'ep_backup.lock')) {") !== false);

$admincron = r147_src($web . '/framework/api/admincron.api.php');

r147_check('admincron appendLog 拒绝软链日志文件',
	preg_match('/appendLog.*?\n.*?if \(@is_link\(\$file\)\) \{\s*\n\s*return;\s*\n\s*\}/s', $admincron) === 1
	|| strpos($admincron, "if (@is_link(\$file)) {\n\t\t\treturn;\n\t\t}") !== false);

/* ── 7. 测试注册 ─────────────────────────────────────────────────── */
$mk = (string) @file_get_contents($root . '/Makefile');
r147_check('第 147 轮测试已注册到 Makefile', strpos($mk, 'php tests/php/round147_audit_hardening_test.php') !== false);

echo "\nResult: {$pass} PASS, {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
