<?php
/**
 * 第 148 轮：
 * 1) 远端存储/通知/健康探测逐跳重定向校验与云元数据拒止、跨主机丢凭据、禁跨主机写重定向；
 * 2) 备份/从属 DNS/BIND 安装脚本主机与权限校验、SFTP 私钥路径白名单、S3 Bucket 格式；
 * 3) 记录校验按类型、bind TSIG 升为 hmac-sha256、cron delAll 先校验再删库、httpauth 口令强度、
 *    whitelist validateUrl scheme 仅 http(s)、hsts 监听端口拆分解析、bind/geo 可靠性；
 * 4) 安全预设泛域名不再清空 Host 白名单；
 * 5) 高并发/低负载：slave 批量检测、domain 批量绑定、vhost 批量 POST、flow/webapp 分页、
 *    webftp/filemanager 大目录截断提示；
 * 6) UI/渲染：原生 alert 改 toast、批量操作 POST、csrf.js 双副本一致、head 模板转义、主题补充类。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r148_check($label, $actual, $expected = true)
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

function r148_src($path)
{
	return str_replace("\r\n", "\n", (string) @file_get_contents($path));
}

/* ── 1. 远端存储 / 通知 / 健康探测 ─────────────────────────────── */
$remote = r148_src($web . '/framework/api/remotestorage.api.php');

r148_check('remotestorage WebDAV 逐跳重定向：禁自动跟随、最多 3 跳、逐跳 ep_admin_http_target',
	strpos($remote, '$max_redirs = 3;') !== false
	&& strpos($remote, '$redirects < $max_redirs') !== false
	&& strpos($remote, 'WebDAV 重定向次数过多') !== false
	&& strpos($remote, 'WebDAV 重定向目标不被允许') !== false
	&& strpos($remote, 'WebDAV 请求目标不被允许（含元数据地址/非法主机）') !== false);

r148_check('remotestorage WebDAV 跨主机不再携带凭据且写请求不跨主机跟随',
	strpos($remote, '$send_creds = true;') !== false
	&& strpos($remote, '$send_creds = false;') !== false
	&& strpos($remote, 'WebDAV 写请求不允许跨主机重定向') !== false);

r148_check('remotestorage requestOnce 使用 CURLOPT_RESOLVE 固定解析结果',
	strpos($remote, "defined('CURLOPT_RESOLVE')") !== false
	&& strpos($remote, 'CURLOPT_RESOLVE') !== false);

r148_check('remotestorage FTP/SFTP 拒绝云元数据主机',
	strpos($remote, 'FTP 主机地址不被允许（云元数据地址）') !== false
	&& strpos($remote, 'SFTP 主机地址不被允许（云元数据地址）') !== false);

r148_check('remotestorage SFTP 私钥路径限定面板私有目录（拒绝 .. 与软链，且不回显路径）',
	strpos($remote, "strpos(\$this->key, '..') !== false || @is_link(\$this->key)") !== false
	&& strpos($remote, '/root/.ssh') !== false
	&& strpos($remote, 'SFTP 私钥路径不被允许（仅允许面板私钥目录内的常规密钥文件）') !== false);

$remote_code = preg_replace('~/\*.*?\*/~s', '', $remote);
$remote_code = preg_replace('~//[^\n]*~', '', $remote_code);
r148_check('remotestorage 仍不含 CURLPROTO_ALL 字面量', strpos($remote_code, 'CURLPROTO_ALL') === false);

$notify = r148_src($web . '/framework/api/notify.api.php');

r148_check('notify httpOnce/httpRequest 逐跳重定向校验（最多 3 跳、跨主机写拒绝、跨主机丢凭据）',
	substr_count($notify, 'private function httpOnce(') === 1
	&& strpos($notify, '通知重定向目标不被允许') !== false
	&& strpos($notify, '通知重定向次数过多') !== false
	&& strpos($notify, '通知写请求不允许跨主机重定向') !== false
	&& strpos($notify, "stripos(\$h, 'authorization:') !== 0 && stripos(\$h, 'cookie:') !== 0") !== false);

r148_check('notify 保留 follow_location=0 / max_redirects=3 / 协议白名单',
	strpos($notify, "'follow_location' => 0,") !== false
	&& strpos($notify, "'max_redirects' => 3,") !== false
	&& strpos($notify, 'CURLOPT_PROTOCOLS') !== false
	&& strpos($notify, 'CURLOPT_REDIR_PROTOCOLS') !== false
	&& strpos($notify, 'CURLOPT_SSL_VERIFYPEER, true') !== false);

$probe = r148_src($web . '/framework/api/healthprobe.api.php');

r148_check('healthprobe resolveRedirect 同主机同端口校验 + 元数据拒止',
	strpos($probe, 'private function resolveRedirect($base, $location)') !== false
	&& strpos($probe, '$next_host === \'\' || $next_host !== $cur_host') !== false
	&& strpos($probe, "'169.254.169.254'") !== false
	&& strpos($probe, "'fd00:ec2::254'") !== false);

r148_check('healthprobe 读取响应体与重定向有上限（WRITEFUNCTION/HEADERFUNCTION + 512 长度）',
	strpos($probe, 'CURLOPT_WRITEFUNCTION') !== false
	&& strpos($probe, 'CURLOPT_HEADERFUNCTION') !== false
	&& strpos($probe, 'strlen($next) > 512') !== false);

/* ── 2. 控制面入口主机校验 / BIND 安装脚本 / 备份 ─────────────── */
$bindCtl = r148_src($web . '/admin/control/bind.ctl.php');

r148_check('bindInstall 校验脚本 realpath/属主 root/权限不可写/非软链，且保留 @exec($cmd, $out, $code)',
	strpos($bindCtl, 'is_link($script) ? false : realpath($script)') !== false
	&& strpos($bindCtl, '#^/vhs/kangle/bind_install\.sh$#') !== false
	&& strpos($bindCtl, '$owner !== 0 || (@fileperms($real) & 0022)') !== false
	&& strpos($bindCtl, '@exec($cmd, $out, $code)') !== false);

$backupCtl = r148_src($web . '/admin/control/backup.ctl.php');

r148_check('backup.ctl 测试 FTP 主机白名单 + 元数据拒止',
	strpos($backupCtl, 'ep_is_admin_http_url') !== false
	&& strpos($backupCtl, "preg_match('/^[A-Za-z0-9._:-]+$/', \$bare_host)") !== false
	&& strpos($backupCtl, '$host_ok ? @ftp_connect($host, $port, 10) : false') !== false);

$backupremote = r148_src($web . '/admin/control/backupremote.ctl.php');

r148_check('backupremote 探测前先做入口目标校验（ep_is_admin_http_url + validSftpKeyPath + S3 Bucket 正则）',
	strpos($backupremote, '$probe_ok = true;') !== false
	&& strpos($backupremote, 'WebDAV 地址不被允许（含用户信息、非法主机或云元数据地址）') !== false
	&& strpos($backupremote, 'S3 Endpoint 不被允许（含用户信息、非法主机或云元数据地址）') !== false
	&& strpos($backupremote, 'private function validSftpKeyPath($path)') !== false
	&& strpos($backupremote, "preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$/', strval(\$s3_bucket))") !== false
	&& strpos($backupremote, '$guard_err !== \'\'') !== false);

$slaveCtl = r148_src($web . '/admin/control/slave.ctl.php');

r148_check('slave.ctl 新增批量检测 checkSlaveBatch（POST、释放会话锁、50 条上限）',
	strpos($slaveCtl, 'public function checkSlaveBatch()') !== false
	&& strpos($slaveCtl, 'ep_session_release_lock();') !== false
	&& strpos($slaveCtl, 'ep_is_admin_http_url') !== false
	&& strpos($slaveCtl, '50') !== false);

$dnsSync = r148_src($web . '/framework/api/dnssync.api.php');

r148_check('dnssync 多节点同步汇总失败、syncNodeInit 取首个合法 IP',
	strpos($dnsSync, 'syncNodeInit') !== false
	&& strpos($dnsSync, 'filter_var') !== false);

/* ── 3. 记录 / BIND / cron / httpauth / whitelist / hsts / geo ── */
$record = r148_src($web . '/framework/api/record.api.php');

r148_check('record normalizeRecord 按类型校验值（A/AAAA/CNAME 正则）与 ttl/prio 严格数字',
	strpos($record, "if (\$rtype === 'A' && !filter_var(\$rvalue, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {") !== false
	&& strpos($record, "if (\$rtype === 'AAAA' && !filter_var(\$rvalue, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {") !== false
	&& strpos($record, "if (isset(\$arr['ttl']) && !preg_match('/^\\d{1,10}$/', strval(\$arr['ttl']))) {") !== false
	&& strpos($record, "if (isset(\$arr['prio']) && !preg_match('/^\\d{1,5}$/', strval(\$arr['prio']))) {") !== false);

$bindApi = r148_src($web . '/framework/api/bind.api.php');

r148_check('bind.api TSIG 算法升级 hmac-sha256、publish_locks 路径带尾斜杠、dig/rndc 参数 escapeshellarg',
	strpos($bindApi, 'algorithm hmac-sha256;') !== false
	&& strpos($bindApi, 'algorithm hmac-md5;') === false
	&& strpos($bindApi, "rtrim(\$this->domain_config_dir, '/') . '/.publish_locks'") !== false
	&& strpos($bindApi, "escapeshellarg(\$this->bind_dir . \"bin/dig\")") !== false
	&& strpos($bindApi, "escapeshellarg(\$this->bind_dir . \"sbin/rndc\")") !== false);

$cron = r148_src($web . '/framework/api/cron.api.php');

r148_check('cron delAll 先校验站点名再删库，删库失败保留 XML，末尾 return unlinkCronFile',
	strpos($cron, '$file = $this->getFilename($vhost);') !== false
	&& strpos($cron, '站点名非法，无法定位计划任务文件') !== false
	&& strpos($cron, "daocall('cron', 'delAll', array(\$vhost)) === false") !== false
	&& strpos($cron, '数据库删除站点计划任务失败') !== false
	&& strpos($cron, 'return $this->unlinkCronFile($vhost);') !== false);

$httpauth = r148_src($web . '/framework/api/httpauth.api.php');

r148_check('httpauth 口令至少 8-128 位、两类字符且拒绝重复单一字符',
	strpos($httpauth, 'strlen($passwd) < 8 || strlen($passwd) > 128') !== false
	&& strpos($httpauth, "preg_match('/^(.)\\1+$/s', \$passwd)") !== false
	&& strpos($httpauth, 'return $classes >= 2;') !== false);

$whitelist = r148_src($web . '/framework/api/whitelist.api.php');

r148_check('whitelist validateUrl 仅允许 http/https scheme，validateIp 保持 CIDR 主机位兼容',
	strpos($whitelist, "if (\$scheme !== 'http' && \$scheme !== 'https') {") !== false
	&& strpos($whitelist, '$prefix <= ($is_v4 ? 32 : 128)') === false
	&& strpos($whitelist, 'if ($prefix > ($is_v4 ? 32 : 128)) {') !== false);

$hsts = r148_src($web . '/framework/api/hsts.api.php');

r148_check('hsts checkSslPort 按逗号拆分并要求 数字+s 形式',
	strpos($hsts, "preg_match('/^\\d{1,5}s$/', trim(\$item))") !== false
	&& strpos($hsts, "if (strpos(\$port, 's') === false) {") === false
	&& strpos($hsts, '$has_ssl = true;') !== false);

$geo = r148_src($web . '/framework/api/geo.api.php');

r148_check('geo checkDataFile 读取上限提升 65536', strpos($geo, '65536') !== false);

/* ── 4. 安全预设泛域名白名单 ───────────────────────────────────── */
$secpreset = r148_src($web . '/framework/api/secpreset.api.php');

r148_check('secpreset hostAllowPattern 泛域名不再清空白名单（continue 保留明确域名）',
	strpos($secpreset, "if (\$name === '' || \$name === '*' || \$name === '*.' || strlen(\$name) > 253) {") !== false
	&& strpos($secpreset, '$blockedByWildcard') === false
	&& strpos($secpreset, '若同行存在明确域名仍按明确域名生成白名单') !== false
	&& strpos($secpreset, 'return $prefix <= ($is_v4 ? 32 : 128);') === false);

/* ── 5. 高并发/低负载与分页 ────────────────────────────────────── */
$domainCtl = r148_src($web . '/vhost/control/domain.ctl.php');

$batchStart = strpos($domainCtl, 'public function addBatch()');
$batchEnd = $batchStart === false ? false : strpos($domainCtl, "\n\t}", $batchStart);
$batchBody = $batchEnd === false ? '' : substr($domainCtl, $batchStart, $batchEnd - $batchStart);

r148_check('domain.ctl 单条与批量绑定共享 addOneRow（批量显式传 true）',
	strpos($domainCtl, 'private function addOneRow($vhost, $user, $domain, $subdir, $proto, $replace, $batch = false)') !== false
	&& strpos($batchBody, '$this->addOneRow($vhost, $user, $d, $subdir, $proto, $replace, true)') !== false);
r148_check('domain.ctl addBatch 批量绑定（POST、200 行上限、逐行汇总 items）',
	strpos($batchBody, '$this->require_post();') !== false
	&& strpos($batchBody, 'ep_session_release_lock();') !== false
	&& strpos($batchBody, '$limit = 200;') !== false && strpos($batchBody, 'count($rows) > $limit') !== false
	&& strpos($batchBody, "'items' => array()") !== false
	&& strpos($batchBody, "\$out['items'][]") !== false);

$webappCtl = r148_src($web . '/vhost/control/webapp.ctl.php');
$webappDao = r148_src($web . '/framework/dao/vhostwebapp.dao.php');

r148_check('webapp 改为服务端分页（dao getPage + ctl 分页参数）',
	strpos($webappDao, 'public function getPage($user, $page, $page_count, &$count)') !== false
	&& strpos($webappCtl, "daocall('vhostwebapp', 'getPage'") !== false
	&& strpos($webappCtl, '$total_page') !== false);

$flowLib = r148_src($web . '/framework/lib/flow.lib.php');
$flowCtl = r148_src($web . '/admin/control/flow.ctl.php');

r148_check('flow 分页：lib getAll 支持 offset + countAll，ctl flowSort 兼容三参桩类',
	strpos($flowLib, 'public function getAll($table, $t, $count, $offset = 0)') !== false
	&& strpos($flowLib, 'public function countAll($table, $t)') !== false
	&& strpos($flowCtl, "method_exists(\$flowobj, 'countAll')") !== false
	&& strpos($flowCtl, "if (\$total_page > 1) {") !== false
	&& strpos($flowCtl, '$flowobj->getAll($table, intval($t), $count);') !== false);

$webftpCtl = r148_src($web . '/vhost/control/webftp.ctl.php');

r148_check('webftp ls 限制 1000 条并标记 truncated',
	strpos($webftpCtl, '$page_size = 1000;') !== false
	&& strpos($webftpCtl, '$page_size + 1') !== false
	&& strpos($webftpCtl, "assign('truncated'") !== false);

/* ── 6. UI / 渲染 ──────────────────────────────────────────────── */
$funcJs = r148_src($web . '/admin/view/default/scripts/func.js');

r148_check('func.js ep_alert 统一走 epToast，dlog.content 使用安全文本节点',
	strpos($funcJs, 'function ep_alert(msg, type)') !== false
	&& strpos($funcJs, 'return window.epToast(m, type') !== false
	&& strpos($funcJs, 'return alert(m);') === false
	&& strpos($funcJs, 'box.textContent = String(message == null ? \'\' : message);') !== false
	&& strpos($funcJs, 'dlog.content(box);') !== false);

$vhostJs = r148_src($web . '/admin/view/default/scripts/vhost.js');

r148_check('vhost.js 批量操作走 POST 帮助函数 _ep_batch_run',
	strpos($vhostJs, 'function _ep_batch_run(') !== false
	&& strpos($vhostJs, 'function _ep_checked_names()') !== false
	&& strpos($vhostJs, "type : 'post'") !== false
	&& strpos($vhostJs, "url : '?c=vhost&a=' + action") !== false);

$dnsdomainJs = r148_src($web . '/admin/view/default/scripts/dnsdomain.js');

r148_check('dnsdomain.js 删除/初始化改 POST 且失败停在 dialog 不 reload',
	strpos($dnsdomainJs, '?c=dnsdomain&a=domainDel') !== false
	&& strpos($dnsdomainJs, '?c=dnsdomain&a=domainInit') !== false
	&& substr_count($dnsdomainJs, "type:'post'") >= 2
	&& strpos($dnsdomainJs, 'function domain_add()') !== false
	&& strpos($dnsdomainJs, 'function ep_domain_add()') !== false);

$domainJs = r148_src($web . '/vhost/view/default/js/domain.js');

r148_check('domain.js 批量导入走 addBatch 单次 POST 并逐行渲染结果（文本转义）',
	strpos($domainJs, '?c=domain&a=addBatch') !== false
	&& strpos($domainJs, '?c=domain&a=add') !== false
	&& strpos($domainJs, "text(text).html()") !== false
	&& strpos($domainJs, 'timeout: 120000') !== false);

$reward = r148_src($web . '/vhost/view/default/js/rewrite.js');

r148_check('rewrite.js rewriteAdd 使用 encodeURIComponent 并修复 msg 声明顺序',
	strpos($reward, "data:'host=' + encodeURIComponent(host)") !== false
	&& strpos($reward, "window.epToast(String(msg), 'danger')") !== false
	&& preg_match('/\n\tvar msg = "可以将一个域名[^\n]*\n\tvar ddlog = art\.dialog/', $reward) === 1);

$csrfA = r148_src($web . '/style/csrf.js');
$csrfB = r148_src($web . '/admin/view/default/common/csrf.js');

r148_check('csrf.js 双副本一致且保留 submit 代理与 15000 超时',
	$csrfA === $csrfB
	&& strpos($csrfA, 'HTMLFormElement.prototype.submit') !== false
	&& strpos($csrfA, 'if (!options.timeout) {') !== false
	&& strpos($csrfA, 'options.timeout = 15000;') !== false);

$head = r148_src($web . '/admin/view/default/common/head.html');

r148_check('head.html 输出 csrf-token meta 与转义后的 title',
	strpos($head, '<meta name="csrf-token" content="{{$csrf_token|escape|default:' . "''" . '}}">') !== false
	&& strpos($head, '<title>{{$title|escape|default:' . "'NextPanel Admin'" . '}}</title>') !== false);

$pagelist = r148_src($web . '/admin/view/default/servers/pagelist.html');

r148_check('pagelist 初始状态批量检测 checkSlaveBatch 且保留防 DOM XSS 文本节点渲染',
	strpos($pagelist, '?c=slave&a=checkSlaveBatch') !== false
	&& strpos($pagelist, 'function check_slave(server, slave, items)') !== false
	&& strpos($pagelist, "var badge = \$('<span>')") !== false
	&& strpos($pagelist, "badge.attr('title', String(payload.msg));") !== false
	&& strpos($pagelist, '.empty().append(badge)') !== false
	&& strpos($pagelist, '.html(img)') === false);

$gzip = r148_src($web . '/admin/view/default/response/gzip.html');

r148_check('gzip.html 提示改 epToast 不再 alert(data)', strpos($gzip, 'alert(data)') === false
	&& strpos($gzip, 'epToast') !== false);

$fmUtils = r148_src($web . '/admin/view/default/filemanager/utils.js');
$lsHtml = r148_src($web . '/vhost/view/default/webftp/ls.html');

r148_check('filemanager / webftp 大目录截断有可见提示',
	strpos($fmUtils, 'if (r.truncated)') !== false
	&& strpos($fmUtils, '目录条目过多') !== false
	&& strpos($lsHtml, '{{if $truncated}}') !== false
	&& strpos($lsHtml, '仅显示前 1000 条') !== false);

$theme = r148_src($web . '/style/ep-theme.css');

r148_check('主题补充 .ep-text-warn 与 .ep-page-info 类',
	strpos($theme, '.ep-text-warn {') !== false
	&& strpos($theme, '.ep-page-info {') !== false);

$flowTpl = r148_src($web . '/admin/view/default/flow/sort.html');
$webappTpl = r148_src($web . '/vhost/view/default/webapp/show.html');

r148_check('flow/sort.html 与 webapp/show.html 渲染分页块',
	strpos($flowTpl, '{{if $total_page>1}}') !== false
	&& strpos($flowTpl, 'ep-pagination') !== false
	&& strpos($webappTpl, '{{if $total_page>1}}') !== false
	&& strpos($webappTpl, 'ep-pagination') !== false);

/* ── 7. 测试注册 ───────────────────────────────────────────────── */
$mk = (string) @file_get_contents($root . '/Makefile');
r148_check('第 148 轮测试已注册到 Makefile', strpos($mk, 'php tests/php/round148_audit_hardening_test.php') !== false);

echo "\nResult: {$pass} PASS, {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
