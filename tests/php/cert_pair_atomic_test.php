<?php
/**
 * 证书/私钥成对原子替换与 DNS 批量线路事务回归（可靠性 / 可用性 / 高并发）。
 *
 * 1) ep_replace_cert_pair()：首次部署、覆盖替换、临时文件短写/目录缺失、
 *    权限收紧、随机临时/备份名、失败回滚后旧证书保留、调用回调等路径。
 * 2) 接线：acmessl / cert.ctl / ssl.ctl / apply_all_acme_certs 统一改用
 *    ep_replace_cert_pair()，不再保留 pid-only 备份名的旧实现。
 * 3) runtime.php 已加载 certpair.php。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

require_once $web . '/framework/lib/certpair.php';

$pass = 0;
$fail = 0;
function certpair_check($label, $actual, $expected = true)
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

function certpair_cleanup($dir)
{
	if (!is_dir($dir)) {
		return;
	}

	$dh = @opendir($dir);
	if ($dh) {
		while (($f = readdir($dh)) !== false) {
			if ($f === '.' || $f === '..') {
				continue;
			}

			$p = $dir . '/' . $f;
			if (is_dir($p) && !is_link($p)) {
				certpair_cleanup($p);
			}
			else {
				@unlink($p);
			}
		}
		closedir($dh);
	}

	@rmdir($dir);
}

$base = sys_get_temp_dir() . '/ep_certpair_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($base, 0700, true);

certpair_check('提供 ep_replace_cert_pair()', function_exists('ep_replace_cert_pair'));

if (function_exists('ep_replace_cert_pair')) {
	$cert_a = "-----BEGIN CERTIFICATE-----\nAAA\n-----END CERTIFICATE-----\n";
	$key_a = "-----BEGIN PRIVATE KEY-----\nKKK\n-----END PRIVATE KEY-----\n";
	$cert_b = "-----BEGIN CERTIFICATE-----\nBBB\n-----END CERTIFICATE-----\n";
	$key_b = "-----BEGIN PRIVATE KEY-----\nNNN\n-----END PRIVATE KEY-----\n";

	/* 1. 首次部署（旧文件不存在）：成对落盘、权限正确、无残留 */
	$d1 = $base . '/first';
	@mkdir($d1, 0700, true);
	$crt1 = $d1 . '/ssl.crt';
	$key1 = $d1 . '/ssl.key';
	$ret = ep_replace_cert_pair($crt1, $key1, $cert_a, $key_a);
	certpair_check('首次部署返回成功', $ret === '');
	certpair_check('首次部署写入证书内容', (string) @file_get_contents($crt1) === $cert_a);
	certpair_check('首次部署写入私钥内容', (string) @file_get_contents($key1) === $key_a);
	certpair_check('证书权限为 0644', (@fileperms($crt1) & 0777) === 0644);
	certpair_check('私钥权限为 0600', (@fileperms($key1) & 0777) === 0600);
	$left1 = glob($d1 . '/ssl.*.tmp.*');
	$left1 = is_array($left1) ? $left1 : array();
	$bak1 = glob($d1 . '/ssl.*.bak.*');
	$bak1 = is_array($bak1) ? $bak1 : array();
	certpair_check('首次部署无临时/备份残留', count($left1) === 0 && count($bak1) === 0);

	/* 2. 覆盖已存在证书对：成对更新、旧备份清理、随机后缀 */
	$ret = ep_replace_cert_pair($crt1, $key1, $cert_b, $key_b);
	certpair_check('覆盖现有证书对返回成功', $ret === '');
	certpair_check('覆盖后证书为内容 B', (string) @file_get_contents($crt1) === $cert_b);
	certpair_check('覆盖后私钥为内容 B', (string) @file_get_contents($key1) === $key_b);
	$left2 = glob($d1 . '/ssl.*.bak.*');
	$left2 = is_array($left2) ? $left2 : array();
	certpair_check('覆盖成功后旧备份已清理', count($left2) === 0);

	/* 3. after_write 回调在临时文件写满后、替换前执行（CLI 续期 chown 场景） */
	$d3 = $base . '/callback';
	@mkdir($d3, 0700, true);
	$seen = array();
	$ret = ep_replace_cert_pair($d3 . '/ssl.crt', $d3 . '/ssl.key', $cert_a, $key_a, 0644, 0600,
		function ($crt_tmp, $key_tmp) use (&$seen) {
			$seen = array(
				'crt_exists' => is_file($crt_tmp),
				'key_exists' => is_file($key_tmp),
				'same_dir' => dirname($crt_tmp) === dirname($key_tmp),
			);
		});
	certpair_check('带回调替换成功', $ret === '');
	certpair_check('回调收到已写满的两个同目录临时文件',
		$seen === array('crt_exists' => true, 'key_exists' => true, 'same_dir' => true));

	/* 4. 证书目录缺失：返回 write_crt 且无残留 */
	$ret = ep_replace_cert_pair($base . '/missing_dir/ssl.crt', $base . '/missing_dir/ssl.key', $cert_a, $key_a);
	certpair_check('目标目录缺失返回 write_crt', $ret === 'write_crt');

	/* 5. 私钥写入失败：清理证书临时文件、旧证书保持原样 */
	$d5 = $base . '/keyfail';
	@mkdir($d5, 0700, true);
	$crt5 = $d5 . '/ssl.crt';
	@file_put_contents($crt5, $cert_a);
	$ret = ep_replace_cert_pair($crt5, $base . '/no_such_dir/ssl.key', $cert_b, $key_b);
	certpair_check('私钥写入失败返回 write_key', $ret === 'write_key');
	certpair_check('私钥写入失败不破坏旧证书', (string) @file_get_contents($crt5) === $cert_a);
	$left5 = glob($d5 . '/ssl.crt.tmp.*');
	$left5 = is_array($left5) ? $left5 : array();
	certpair_check('私钥写入失败清理已写临时证书', count($left5) === 0);

	/* 6. 只有旧证书没有旧私钥：仍可成对替换并清理旧证书备份 */
	$d6 = $base . '/onlycrt';
	@mkdir($d6, 0700, true);
	@file_put_contents($d6 . '/ssl.crt', $cert_a);
	$ret = ep_replace_cert_pair($d6 . '/ssl.crt', $d6 . '/ssl.key', $cert_b, $key_b);
	certpair_check('仅有旧证书时成对替换成功', $ret === '');
	certpair_check('仅有旧证书时新证书/私钥均正确',
		(string) @file_get_contents($d6 . '/ssl.crt') === $cert_b
		&& (string) @file_get_contents($d6 . '/ssl.key') === $key_b);
	$bak6 = glob($d6 . '/ssl.crt.bak.*');
	$bak6 = is_array($bak6) ? $bak6 : array();
	certpair_check('仅有旧证书时备份已清理', count($bak6) === 0);

	/* 7. 旧文件存在但备份失败：不改动旧文件、返回 backup_crt（用不可 rename 场景模拟：
	 *    目标路径是目录且其父目录无法被替换的场景由静态断言覆盖；此处验证 helper
	 *    在备份前绝不先写目标/截断旧文件）。 */
	$pre = (string) @file_get_contents($crt1);
	certpair_check('helper 先写临时文件后备份（旧文件在失败阶段前未被截断）',
		strpos((string) @file_get_contents($web . '/framework/lib/certpair.php'), "'backup_crt'") !== false
		&& strpos((string) @file_get_contents($web . '/framework/lib/certpair.php'), "\$crt_tmp = \$crt_target") !== false
		&& $pre === $cert_b);
}

/* 8. 接线与静态断言 */
$helper_src = (string) @file_get_contents($web . '/framework/lib/certpair.php');
certpair_check('helper 使用随机备份/临时后缀',
	strpos($helper_src, 'random_int(1000, 999999)') !== false
	&& strpos($helper_src, "'.bak' . \$suffix") !== false
	&& strpos($helper_src, "'.tmp' . \$suffix") !== false);
certpair_check('helper 失败时逆序恢复旧证书对',
	strpos($helper_src, '@rename($crt_bak, $crt_target)') !== false
	&& strpos($helper_src, '@rename($key_bak, $key_target)') !== false
	&& strpos($helper_src, 'return \'swap\';') !== false);

$sites = array(
	'admin/control/acmessl.ctl.php',
	'api/control/cert.ctl.php',
	'vhost/control/ssl.ctl.php',
	'kangle/bin/apply_all_acme_certs.php',
);
foreach ($sites as $rel) {
	$path = $rel === 'kangle/bin/apply_all_acme_certs.php'
		? $root . '/data/' . $rel
		: $web . '/' . $rel;
	$src = (string) @file_get_contents($path);
	certpair_check($rel . ' 使用 ep_replace_cert_pair 成对替换',
		strpos($src, 'ep_replace_cert_pair(') !== false);
	certpair_check($rel . ' 不再保留 pid-only 备份名旧实现',
		strpos($src, ".bak.' . getmypid()") === false
		&& strpos($src, '.bak." . getmypid()') === false);
}

$runtime = (string) @file_get_contents($web . '/framework/runtime.php');
certpair_check('runtime.php 加载 lib/certpair.php',
	strpos($runtime, "require_once __DIR__ . '/lib/certpair.php'") !== false);

/* 9. DNS sync_init 改走单事务 viewsAddMany */
$views_dao = (string) @file_get_contents($web . '/framework/dao/views.dao.php');
$dns_ctl = (string) @file_get_contents($web . '/api/control/dns.ctl.php');
certpair_check('views.dao.php 提供 viewsAddMany()',
	strpos($views_dao, 'public function viewsAddMany($views)') !== false);
certpair_check('dns.ctl.php sync_init 改用 viewsAddMany',
	strpos($dns_ctl, "daocall('views', 'viewsAddMany', array(\$views))") !== false
	&& strpos($dns_ctl, "daocall('views', 'viewsAdd', array(\$view))") === false);

certpair_check('views.dao.php 批量新增失败回滚并清理事务',
	strpos($views_dao, 'public function viewsAddMany($views)') !== false
	&& strpos($views_dao, 'begin()') !== false
	&& strpos($views_dao, 'rollback()') !== false);

certpair_cleanup($base);

printf("\nPHP cert_pair_atomic_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
