<?php
/**
 * 第 141 轮：站点可写目录临时文件防软链/独占创建/分块写满、日志原子追加、UI DOM 防 XSS 回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r141_check($label, $actual, $expected = true)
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

function r141_file($path)
{
	return (string) @file_get_contents($path);
}

$dnssync = r141_file($web . '/framework/api/dnssync.api.php');
$cdnSlave = r141_file($web . '/framework/api/cdnSlave.api.php');
$dnsapi = r141_file($web . '/framework/api/dnsapi.api.php');
$admincron = r141_file($web . '/framework/api/admincron.api.php');
$process = r141_file($web . '/framework/api/process.api.php');
$webctl = r141_file($web . '/vhost/control/webftp.ctl.php');
$weblib = r141_file($web . '/framework/lib/webftp.lib.php');
$acmessl = r141_file($web . '/admin/control/acmessl.ctl.php');
$fm = r141_file($web . '/framework/api/filemanager.api.php');
$utils = r141_file($web . '/framework/api/utils.api.php');
$cdnctl = r141_file($web . '/api/control/cdn.ctl.php');
$dnsctl = r141_file($web . '/api/control/dns.ctl.php');
$remote = r141_file($web . '/framework/api/remotestorage.api.php');
$bind = r141_file($web . '/framework/api/bind.api.php');
$cdnPrimary = r141_file($web . '/framework/api/cdnPrimary.api.php');
$php = r141_file($web . '/modules/php/php.php');
$phpset = r141_file($web . '/vhost/control/phpset.ctl.php');
$domainctl = r141_file($web . '/admin/control/domain.ctl.php');

/* ---------- 站点可写目录：dnssync ip.conf ---------- */
r141_check('ip.conf 临时名随机化', strpos($dnssync, "\$dir . '/.ipconf.' . getmypid() . '.' . \$rand") !== false);
r141_check('ip.conf 拒绝预置软链', strpos($dnssync, 'if (@is_link($tmp)) {') !== false && strpos($dnssync, "trigger_error('ip.conf 临时文件为符号链接，已拒绝写入');") !== false);
r141_check('ip.conf 独占创建', strpos($dnssync, "fopen(\$tmp, 'xb')") !== false);
r141_check('ip.conf 分块写满并校验 flush/close', strpos($dnssync, 'while ($off < $len)') !== false && strpos($dnssync, 'if ($off !== $len || !$flushed || !$closed)') !== false);
r141_check('ip.conf 不再调用 tempnam/file_put_contents', strpos($dnssync, '= tempnam(') === false && strpos($dnssync, '@tempnam(') === false && strpos($dnssync, '@file_put_contents(') === false && strpos($dnssync, 'file_put_contents($tmp') === false);

/* ---------- 站点可写目录：cdnSlave access 同步 ---------- */
r141_check('cdnSlave 临时名随机化', strpos($cdnSlave, "\$target . '.tmp.' . getmypid() . '.' . \$rand") !== false);
r141_check('cdnSlave 拒绝预置软链', strpos($cdnSlave, "if (@is_link(\$tmp)) {\n\t\t\treturn false;") !== false);
r141_check('cdnSlave 独占创建', strpos($cdnSlave, "fopen(\$tmp, 'xb')") !== false);
r141_check('cdnSlave 分块写满并校验', strpos($cdnSlave, 'while ($written < $len)') !== false && strpos($cdnSlave, 'if ($written !== $len || !$flushed || !$closed)') !== false);
r141_check('cdnSlave 不再调用 tempnam', strpos($cdnSlave, '= tempnam(') === false && strpos($cdnSlave, '@tempnam(') === false);

/* ---------- 站点可写目录：webftp.ctl 在线编辑 / webftp.lib 上传 ---------- */
r141_check('在线编辑临时名随机化', strpos($webctl, "\$file . '.epedit.' . getmypid() . '.' . (function_exists('random_int')") !== false);
r141_check('在线编辑拒绝预置软链', strpos($webctl, '$tmp_dir = @is_link($tmp) ? false : realpath($dir);') !== false && strpos($webctl, "exit('无法创建编辑临时文件');") !== false);
r141_check('在线编辑独占创建与分块写满', strpos($webctl, "@fopen(\$tmp, 'xb')") !== false && strpos($webctl, 'while ($written < $len)') !== false && strpos($webctl, 'if ($written !== $len || !$flushed || !$closed)') !== false);
r141_check('站点上传临时名随机化', strpos($weblib, "'/.epup.' . basename(\$dest) . '.' . getmypid()") !== false);
r141_check('站点上传拒绝预置软链与独占创建', strpos($weblib, '$tmp_dir = @is_link($tmp) ? false : realpath($dir);') !== false && strpos($weblib, "@fopen(\$tmp, 'xb')") !== false);
r141_check('站点上传拷贝短写补写', strpos($weblib, 'while ($woff < $wlen)') !== false && strpos($weblib, '@fflush($fp2)') !== false && strpos($weblib, 'if (!$ok || !$flushed || !$closed)') !== false);

/* ---------- 日志/配置原子追加与短写 ---------- */
r141_check('dnsapi 日志截断重写分块', strpos($dnsapi, 'while ($k_off < $k_len)') !== false && strpos($dnsapi, 'while ($l_off < $l_len)') !== false);
r141_check('admincron 轮转退路重写', strpos($admincron, 'if ($roff !== $rlen)') !== false && strpos($admincron, 'while ($roff < $wtotal)') !== false);
r141_check('process.api whm 配置分块写满', strpos($process, 'while ($soff < $slen)') !== false && strpos($process, '$ok = ($soff === $slen) && @fflush($fp);') !== false);
r141_check('acmessl 诊断日志走原子写', substr_count($acmessl, 'ep_write_file_atomic($f,') >= 2 && strpos($acmessl, 'FILE_APPEND | LOCK_EX') !== false);
r141_check('filemanager 扫描标记走原子写', strpos($fm, '@ep_write_file_atomic($marker, strval($now), 0644);') !== false);

/* ---------- 第 141 轮前置已有加固保持 ---------- */
r141_check('utils writeConfig/writeDomainConfig 保留独占与分块', strpos($utils, "fopen(\$tmp, 'xb')") !== false && strpos($utils, 'return ($d_off === $d_len && $d_flushed);') !== false);
r141_check('cdn.ctl access 配置拒绝软链', strpos($cdnctl, 'CDN 访问配置临时文件为符号链接') !== false && strpos($cdnctl, "@fopen(\$access_tmp, 'xb')") !== false);
r141_check('dns.ctl ip 临时名随机化', strpos($dnsctl, '$ip_tmp_file .= \'.\' . (function_exists(\'random_int\')') !== false);
r141_check('remotestorage 探针拒绝软链与短写', strpos($remote, "'本地探针临时文件为符号链接，已拒绝写入'") !== false && strpos($remote, "'无法完整写入本地探针临时文件'") !== false);
r141_check('bind zone 临时文件拒绝软链', strpos($bind, "'临时 zone 文件为符号链接，已拒绝写入'") !== false && strpos($bind, "@fopen(\$view_tmp_file, 'xb')") !== false);
r141_check('cdnPrimary cron 拒绝软链', strpos($cdnPrimary, "if (@is_link(\$tmp)) {\n\t\t\ttrigger_error('CDN 主节点 cron 临时文件为符号链接')") !== false || strpos($cdnPrimary, '@is_link($tmp)') !== false);
r141_check('php 模块 ini/缓存独占写满', substr_count($php, "'xb'") >= 2 && strpos($php, '$poff !== strlen($payload)') !== false);
r141_check('phpset 独占创建与短写校验', strpos($phpset, '$c_off === $c_len') !== false && strpos($phpset, "fopen(\$line_tmp, 'xb')") !== false);
r141_check('domain.ctl umask 收紧', strpos($domainctl, '$old_umask = umask(0077);') !== false);

/* ---------- UI DOM XSS 与一次性密码 ---------- */
$addfrom = r141_file($web . '/admin/view/default/migrate/addfrom.html');
$product = r141_file($web . '/admin/view/default/migrate/product.html');
$rewrite = r141_file($web . '/vhost/view/default/rewrite.html');
$vhostjs = r141_file($web . '/admin/view/default/scripts/vhost.js');
$utilsjs = r141_file($web . '/vhost/view/default/webftp/utils.js');

r141_check('迁移进度用 text()', strpos($addfrom, "\$('#progress').text(progress);") !== false && strpos($addfrom, "\$('#progress').html(progress)") === false);
r141_check('迁移结果用 $(\'<p>\').text()', strpos($product, "\$('#status').append(\$('<p>').text('产品ID ' + p + ' ' + msg));") !== false && strpos($product, "\$('#status').append('<p>产品ID") === false);
r141_check('伪静态编辑回填用 val()', strpos($rewrite, '$("#content").val(data.content);') !== false && strpos($rewrite, '$("#content").html(data.content)') === false);
r141_check('charset 隐藏域用 val() 赋值', strpos($utilsjs, "div.find('#charset').val(charset);") !== false && strpos($utilsjs, "value=\"' + charset + '\"") === false);
r141_check('随机密码用 text() 且 60s 清除', strpos($vhostjs, '$r.text(data);') !== false && strpos($vhostjs, '$("#result").html(data)') === false && strpos($vhostjs, "\$r.data('_epPwTimer', setTimeout(function() { \$r.text(''); }, 60000));") !== false && strpos($vhostjs, "clearTimeout(\$r.data('_epPwTimer'));") !== false);

/* ---------- 真实行为探针：xb 对预置软链失败关闭 ---------- */
$probeDir = sys_get_temp_dir() . '/r141_probe_' . getmypid();
@mkdir($probeDir, 0700, true);
$victim = $probeDir . '/victim.txt';
file_put_contents($victim, 'KEEP141');
$link = $probeDir . '/.ipconf.' . getmypid() . '.123';
@symlink($victim, $link);
r141_check('预置软链被 is_link 识别', is_link($link) === true);
$fp = @fopen($link, 'xb');
r141_check('预置软链无法被 xb 打开', $fp === false);
r141_check('受害文件未被写穿', file_get_contents($victim) === 'KEEP141');
@unlink($link);
@unlink($victim);
@rmdir($probeDir);

echo "\n----------------------------------------------\n";
echo "PASS={$pass} FAIL={$fail}\n";
exit($fail === 0 ? 0 : 1);
