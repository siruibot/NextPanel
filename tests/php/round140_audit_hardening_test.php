<?php
/**
 * 第 140 轮：远程下载/缓存/计划任务/节点配置临时文件独占写入、分片合并短写校验与新增防污染头回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r140_check($label, $actual, $expected = true)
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

function r140_file($path)
{
	return (string) @file_get_contents($path);
}

$remote = r140_file($web . '/framework/api/remotestorage.api.php');
$asset = r140_file($web . '/framework/lib/assetver.php');
$cron = r140_file($web . '/framework/api/cron.api.php');
$nodes = r140_file($web . '/framework/api/nodes.api.php');
$fm = r140_file($web . '/framework/api/filemanager.api.php');
$sec = r140_file($web . '/framework/api/secpreset.api.php');
$cdn = r140_file($web . '/framework/api/cdnpreset.api.php');
$add = r140_file($web . '/admin/view/default/security/add.html');
$dlg = r140_file($web . '/style/dialog.js');

/* ---------- 远程存储下载：拒绝预置软链并独占创建 ---------- */
r140_check('SFTP 下载拒绝已存在/软链路径', strpos($remote, "if (is_link(\$download_to) || file_exists(\$download_to))") !== false);
r140_check('SFTP 下载以 xb 独占创建', strpos($remote, "fopen(\$download_to, 'xb')") !== false);
r140_check('SFTP 下载临时文件已存在报错', strpos($remote, "'下载临时文件已存在：'") !== false);
r140_check('SFTP 下载落盘前收紧 0600', strpos($remote, "@chmod(\$tmp, 0600)") !== false);
r140_check('S3 下载拒绝已存在/软链路径', strpos($remote, "if (is_link(\$download) || file_exists(\$download))") !== false);
r140_check('S3 下载以 xb 独占创建', substr_count($remote, "'xb'") >= 3);
r140_check('SFTP 临时落点不再用 wb 截断', strpos($remote, ", 'wb')") === false);

/* ---------- assetver 缓存：独占创建 + 分块写满 + 0600 ---------- */
r140_check('资产版本缓存拒绝软链', strpos($asset, 'if (is_link($tmp))') !== false);
r140_check('资产版本缓存以 xb 独占创建', strpos($asset, "fopen(\$tmp, 'xb')") !== false);
r140_check('资产版本缓存创建前 umask 077', strpos($asset, '@umask(0077)') !== false);
r140_check('资产版本缓存分块写满校验', strpos($asset, 'while ($written < $len)') !== false && strpos($asset, '$written !== $len') !== false);
r140_check('资产版本缓存保留 0600 与原子替换', strpos($asset, '@chmod($tmp, 0600)') !== false && strpos($asset, '@rename($tmp, $cache_file)') !== false);
r140_check('资产版本缓存不再 file_put_contents', strpos($asset, 'file_put_contents') === false);

/* ---------- cron：站点 XML 与 /etc/cron.d 独占分块写入 ---------- */
r140_check('站点 cron 临时名随机化', strpos($cron, "'.tmp.' . getmypid() . '.' . (function_exists('random_int')") !== false);
r140_check('站点 cron 拒绝预置软链', strpos($cron, "if (is_link(\$tmpfile))") !== false);
r140_check('站点 cron 独占创建', strpos($cron, "fopen(\$tmpfile, 'xb')") !== false);
r140_check('站点 cron 分块写满并校验 flush/close', strpos($cron, '$written !== $len || !$flushed || !$closed') !== false);
r140_check('系统 cron 临时名随机化与独占创建', strpos($cron, "fopen(\$tmpfile, 'xb')") !== false && strpos($cron, '(function_exists(\'random_int\') ? random_int(1000, 999999)') !== false);
r140_check('系统 cron 不再直接 wb 截断', strpos($cron, "'wb'") === false);

/* ---------- 节点配置 writeCfgFile ---------- */
r140_check('节点配置写临时名随机化', strpos($nodes, "'.tmp.' . getmypid() . '.' . (function_exists('random_int')") !== false);
r140_check('节点配置拒绝预置软链', strpos($nodes, 'if (is_link($tmp))') !== false);
r140_check('节点配置独占创建', strpos($nodes, "fopen(\$tmp, 'xb')") !== false);
r140_check('节点配置分块写满并校验', strpos($nodes, '$written !== $len || !$flushed || !$closed') !== false);
r140_check('节点配置不再 wb 截断', strpos($nodes, "'wb'") === false);

/* ---------- 分片合并短写 ---------- */
r140_check('分片合并按偏移分块写满', strpos($fm, 'while ($off < $blen)') !== false && strpos($fm, '$off !== $blen') !== false);
r140_check('分片合并短写中止上传', strpos($fm, '分片合并写入失败（磁盘空间不足？）') !== false);

/* ---------- 新增防污染头 Web/CDN 一致 ---------- */
$newHeaders = array(
	'X-Accel-Redirect', 'X-Sendfile', 'X-Lighttpd-Scheme',
	'X-Vercel-Forwarded-For', 'X-Vercel-Proxied-For', 'X-Forwarded-For-Original',
	'X-Forwarded-Proxy', 'X-Forwarded-By', 'X-Forwarded-IP',
	'X-Forwarded-Script-Name', 'X-Forwarded-Server-Name', 'X-Istio-Attributes',
);

foreach ($newHeaders as $h)
{
	r140_check("Web 预设拦截 $h", strpos($sec, "=> '$h'") !== false);
	r140_check("CDN 预设拦截 $h", strpos($cdn, "', '$h', 'xorig')") !== false);
}

/* 每条 Web 规则常量必须存在且唯一，且 CDN 侧 feature key 不重复 */
r140_check('Web 新增常量 XACCELREDIRECT', strpos($sec, "CHAIN_POISON_XACCELREDIRECT = 'secpreset_poison_xaccelredirect_v1'") !== false);
r140_check('Web 新增常量 XISTIOATTRS', strpos($sec, "CHAIN_POISON_XISTIOATTRS = 'secpreset_poison_xistioattrs_v1'") !== false);
r140_check('CDN 新增键唯一', substr_count($cdn, "secpreset_cdn_poison_xaccelredirect_v1") === 1 && substr_count($cdn, "secpreset_cdn_poison_xistioattrs_v1") === 1);
r140_check('安全页文案补充内部重定向头', substr_count($add, 'X-Accel-Redirect/X-Sendfile/X-Lighttpd-Scheme') === 3);
r140_check('安全页文案补充 Vercel/Istio 转发头', substr_count($add, 'X-Vercel-Forwarded-For/X-Vercel-Proxied-For') === 3);

/* ---------- 真实行为探针：独占创建拒绝预置软链 ---------- */
$probeDir = sys_get_temp_dir() . '/r140_probe_' . getmypid();
@mkdir($probeDir, 0700, true);
$victim = $probeDir . '/victim.txt';
file_put_contents($victim, 'KEEP');
$link = $probeDir . '/preplaced.tmp';
@symlink($victim, $link);
$fp = @fopen($link, 'xb');
r140_check('预置软链无法被 xb 打开', $fp === false);
r140_check('受害文件未被写穿', file_get_contents($victim) === 'KEEP');
@unlink($link);

/* xb 对已存在普通文件同样拒绝，避免覆盖他人占位文件 */
$exists = $probeDir . '/exists.tmp';
file_put_contents($exists, 'OLD');
$fp2 = @fopen($exists, 'xb');
r140_check('已存在文件无法被 xb 覆盖', $fp2 === false && file_get_contents($exists) === 'OLD');
@unlink($exists);

/* xb 对不存在的路径正常创建，且 umask 077 后权限为 0600 */
$fresh = $probeDir . '/fresh.tmp';
$oldUmask = umask(0077);
$fp3 = @fopen($fresh, 'xb');
umask($oldUmask);
r140_check('xb 正常创建新文件', is_resource($fp3));
if (is_resource($fp3))
{
	fwrite($fp3, str_repeat('A', 5000));
	fclose($fp3);
	$perm = fileperms($fresh) & 0777;
	r140_check('umask 077 下新文件权限为 0600', $perm === 0600, true);
	r140_check('分块写入内容完整', strlen(file_get_contents($fresh)) === 5000);
	@unlink($fresh);
}

@unlink($victim);
@rmdir($probeDir);

/* ---------- 弹层 showModal 失败回退 ---------- */
r140_check('showModal 抛错时撤回滚动锁', strpos($dlg, "doc.documentElement.classList.remove('ep-dialog-open')") !== false);
r140_check('showModal 失败回退到 show()', strpos($dlg, "this.el.show();") !== false);
r140_check('showModal 包在 try/catch', strpos($dlg, 'try {') !== false && strpos($dlg, '} catch (e) {') !== false);

echo "\n----------------------------------------------\n";
echo "PASS={$pass} FAIL={$fail}\n";
exit($fail === 0 ? 0 : 1);
