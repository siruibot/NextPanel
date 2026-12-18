<?php
/**
 * 远程存储路径归一化与 WebDAV/S3 响应边界回归（安全 / 可靠性）。
 *
 * 1) RemoteStorage::fullPath() 原先不处理 `..`：配置/文件名/远端响应带 `../`
 *    时，SFTP/WebDAV/FTP 会请求到配置根目录之外甚至删除其它目录。现规范化
 *    路径段，`..` 最多回退到 root 边界（不会弹出 root 段）。
 * 2) WebdavStorage::deleteDir() 原先直接 DELETE PROPFIND 响应里的 href：
 *    被控/异常 WebDAV 服务端返回 http://evil/... 的绝对 href 时，面板会带着
 *    Basic 凭据向其它主机发 DELETE（SSRF/凭据外泄）。现只提取当前集合下的
 *    单段子项名并用配置的 base 重建 URL，拒绝越界/绝对其它路径与嵌套路径；
 *    子项删除失败也不再静默。
 * 3) S3Storage::deleteDir() 原先直接 DELETE ListObjects 返回的任意 Key：异常
 *    端点可返回待删前缀之外的 Key 造成越界删除。现要求每个 Key 必须以当前
 *    删除前缀开头，否则中止并报错；同时校验 bucket 字符并归一化 scheme 小写。
 */
if (!defined('DBPRE')) {
	define('DBPRE', '');
}
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';
$file = $web . '/framework/api/remotestorage.api.php';
$src = (string) @file_get_contents($file);

require_once $web . '/framework/api.php';
require_once $file;

$pass = 0;
$fail = 0;
function rs_check($label, $actual, $expected = true)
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

function rs_private($obj, $name)
{
	$m = new ReflectionMethod($obj, $name);

	if (PHP_VERSION_ID < 80100) {
		$m->setAccessible(true);
	}

	return $m;
}

$wd = new WebdavStorage(array(
	'webdav_url' => 'https://dav.example.com/remote.php/dav',
	'webdav_dir' => 'backup',
	'webdav_user' => 'u',
	'webdav_passwd' => 'p',
	'webdav_timeout' => 60,
));

$mFull = rs_private($wd, 'fullPath');
$mUrlFor = rs_private($wd, 'urlFor');
$mChild = rs_private($wd, 'webdavChildName');

/* 1. fullPath 归一化：正常拼接、内部回退、不越出 root */
rs_check('fullPath 正常拼接 root 与相对路径',
	$mFull->invoke($wd, '20260101/site.7z') === 'backup/20260101/site.7z');
rs_check('fullPath 处理内部 . 与 .. 段',
	$mFull->invoke($wd, 'a/./b/../c') === 'backup/a/c');
rs_check('fullPath 的 .. 不能越出 root 边界',
	$mFull->invoke($wd, '../../etc/passwd') === 'backup/etc/passwd'
	&& strpos($mFull->invoke($wd, '../../etc/passwd'), '..') === false
	&& $mFull->invoke($wd, '../../a/../b') === 'backup/b');
rs_check('fullPath 空路径与纯 .. 停留在 root',
	$mFull->invoke($wd, '') === 'backup' && $mFull->invoke($wd, '..') === 'backup');

$wd_rootless = new WebdavStorage(array(
	'webdav_url' => 'https://dav.example.com',
	'webdav_dir' => '',
	'webdav_user' => '',
	'webdav_passwd' => '',
));
$mFull2 = rs_private($wd_rootless, 'fullPath');
rs_check('root 为空时相对路径 .. 被忽略（不产生上位路径）',
	$mFull2->invoke($wd_rootless, '../../x') === 'x'
	&& $mFull2->invoke($wd_rootless, '') === '');

/* 2. urlFor 基于归一化路径拼 URL，不保留 ../ */
$url = $mUrlFor->invoke($wd, '../../etc/passwd');
rs_check('urlFor 不保留上级路径段',
	$url === 'https://dav.example.com/remote.php/dav/backup/etc/passwd'
	&& strpos($url, '..') === false);
rs_check('urlFor 空路径返回 root 集合，root 为空时返回 base',
	$mUrlFor->invoke($wd, '') === 'https://dav.example.com/remote.php/dav/backup'
	&& $mUrlFor->invoke($wd_rootless, '') === 'https://dav.example.com');

/* 3. webdavChildName：仅接受当前集合内的单段子项名 */
$self = '/remote.php/dav/backup';
rs_check('webdavChildName 提取直接子目录/文件名',
	$mChild->invoke($wd, '/remote.php/dav/backup/20260101/', $self) === '20260101'
	&& $mChild->invoke($wd, '/remote.php/dav/backup/site.7z', $self) === 'site.7z');
rs_check('webdavChildName 对绝对其它主机的同路径 href 只取子项名',
	$mChild->invoke($wd, 'http://evil.example/remote.php/dav/backup/sub/', $self) === 'sub');
rs_check('webdavChildName 拒绝其它绝对路径',
	$mChild->invoke($wd, 'http://evil.example/other/x/', $self) === ''
	&& $mChild->invoke($wd, '/other/x/', $self) === '');
rs_check('webdavChildName 拒绝 ..、嵌套路径与自身 href',
	$mChild->invoke($wd, '/remote.php/dav/backup/../secret', $self) === ''
	&& $mChild->invoke($wd, '/remote.php/dav/backup/a/b/', $self) === ''
	&& $mChild->invoke($wd, '/remote.php/dav/backup/', $self) === '');
rs_check('webdavChildName 支持 URL 编码子项与相对 href',
	$mChild->invoke($wd, '/remote.php/dav/backup/sub%20dir/', $self) === 'sub dir'
	&& $mChild->invoke($wd, 'sub/', $self) === 'sub');
rs_check('webdavChildName 根集合下处理绝对/嵌套 href',
	$mChild->invoke($wd, '/sub/', '') === 'sub'
	&& $mChild->invoke($wd, '/', '') === ''
	&& $mChild->invoke($wd, '/a/b/', '') === '');

/* 4. S3 scheme 归一化与 bucket 校验 */
$s3_up = new S3Storage(array(
	's3_endpoint' => 'HTTPS://S3.Example.com',
	's3_bucket' => 'good-bucket.1',
	's3_access_key' => 'ak',
	's3_secret_key' => 'sk',
));
$mBase = rs_private($s3_up, 'baseUrl');
$base = $mBase->invoke($s3_up);
rs_check('S3 scheme 归一化为小写', is_string($base) && strpos($base, 'https://') === 0);

if (function_exists('curl_init')) {
	$s3_ok = new S3Storage(array(
		's3_endpoint' => 'https://s3.example.com',
		's3_bucket' => 'good-bucket.1',
		's3_access_key' => 'ak',
		's3_secret_key' => 'sk',
	));
	rs_check('S3 validate 接受合法 bucket', $s3_ok->validate() === '');

	$s3_bad1 = new S3Storage(array(
		's3_endpoint' => 'https://s3.example.com',
		's3_bucket' => '../other',
		's3_access_key' => 'ak',
		's3_secret_key' => 'sk',
	));
	rs_check('S3 validate 拒绝含 .. 的 bucket', strpos($s3_bad1->validate(), 'Bucket') !== false);

	$s3_bad2 = new S3Storage(array(
		's3_endpoint' => 'https://s3.example.com',
		's3_bucket' => 'bad bucket',
		's3_access_key' => 'ak',
		's3_secret_key' => 'sk',
	));
	rs_check('S3 validate 拒绝含空格的 bucket', strpos($s3_bad2->validate(), 'Bucket') !== false);
}
else {
	rs_check('无 curl 环境 S3 validate 给出扩展未启用提示',
		strpos($s3_up->validate(), 'curl') !== false);
}

/* 5. 静态接线：WebDAV 不再直接 DELETE 远端 href；S3 删除前校验前缀 */
rs_check('WebDAV deleteDir 不再直接 DELETE 远端 href 且重建子项 URL',
	strpos($src, "\$this->request('DELETE', \$href") === false
	&& strpos($src, 'webdavChildName(') !== false
	&& strpos($src, '$child_url = $this->urlFor(') !== false);
rs_check('S3 deleteDir 删除前校验 Key 必须以当前前缀开头',
	strpos($src, 'strpos($key_str, $prefix) !== 0') !== false);
rs_check('fullPath 使用路径段归一化 helper',
	strpos($src, '$this->normalizeRemotePath(') !== false);

printf("\nPHP remotestorage_path_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
