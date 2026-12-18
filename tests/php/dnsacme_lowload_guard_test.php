<?php
/**
 * DNS 凭据 / ACME 节流低负载与健壮性回归（低负载 / 高并发 / 稳定性）。
 *
 * 覆盖：
 *  1. DnsapiApi::ensureTables() 增加 sqlite_master 只读快路径（schemaReady）：
 *     两表一索引齐全时跳过 3 条 DDL，减少 DNS 凭据/签发回调高频调用时的写锁竞争；
 *  2. DnsapiApi::providers() 静态缓存 11 家平台描述表；
 *  3. dnsapi http() curl_init 返回 false 守卫、apilog() 单行化（防日志行注入）；
 *  4. dns_cred.key：存量密钥权限收敛 0600；稳定损坏的短密钥立即失败（不再每次
 *     请求空等 200ms）；首次并发创建的短暂重试保留；
 *  5. AcmethrottleApi::ensureTable() 同样走 sqlite_master 快路径；recordFail()
 *     对非法 UTF-8 错误文本不再让 preg_replace('/.../u') 返回 null / 产生弃用告警；
 *     status() 默认输出补齐 provider/ca 键。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
	}
}

/* ── 子进程：验证损坏主密钥提速 / 存量密钥权限收敛 ─────────────────── */
if (isset($argv[1]) && ($argv[1] === '--child-credkey' || $argv[1] === '--child-credkey-ok')) {
	require_once $web . '/framework/api.php';
	require_once $web . '/framework/api/dnsapi.api.php';
	$GLOBALS['safe_dir'] = rtrim($argv[2], '/') . '/';
	$api = new DnsapiApi();

	if ($argv[1] === '--child-credkey-ok') {
		$enc = $api->encryptSecret('x');
		$f = $GLOBALS['safe_dir'] . 'dns_cred.key';
		/* PHP 7.4 的 stat 缓存不会因 chmod 自动失效：显式清一次再取权限位。 */
		clearstatcache(true, $f);
		echo json_encode(array(
			'ok' => is_string($enc) && $api->decryptSecret($enc) === 'x',
			'perms' => is_file($f) ? (fileperms($f) & 0777) : -1,
		));
		exit(0);
	}

	$t0 = microtime(true);
	$r = $api->encryptSecret('x');
	$ms = (microtime(true) - $t0) * 1000;
	echo json_encode(array('failed' => ($r === false), 'ms' => round($ms, 1)));
	exit(0);
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/dnsapi.api.php';
require_once $web . '/framework/api/acmethrottle.api.php';

$pass = 0;
$fail = 0;
function dnl_check($label, $actual, $expected = true)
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

function dnl_rmdir($dir)
{
	if (!is_dir($dir)) {
		return;
	}

	$items = @scandir($dir);

	if (is_array($items)) {
		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}

			$path = $dir . '/' . $item;

			if (is_dir($path)) {
				dnl_rmdir($path);
			}
			else {
				@unlink($path);
			}
		}
	}

	@rmdir($dir);
}

function dnl_private($class, $method)
{
	$m = new ReflectionMethod($class, $method);

	if (PHP_VERSION_ID < 80100) {
		$m->setAccessible(true);
	}

	return $m;
}

$tmp = sys_get_temp_dir() . '/ep_dnl_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);
$GLOBALS['safe_dir'] = $tmp . '/';
ini_set('error_log', '/dev/null');

/* ── 1. DnsapiApi：ensureTables 快路径判定 ─────────────────────────── */
$api = new DnsapiApi();
$schema = dnl_private('DnsapiApi', 'schemaReady');
$pdo = new PDO('sqlite:' . $tmp . '/vhs.db');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

dnl_check('空库 schemaReady 返回 false（走建表流程）', $schema->invoke($api, $pdo) === false);
dnl_check('ensureTables() 首次建表成功', $api->ensureTables() === true);

$n = $pdo->query("SELECT COUNT(*) AS c FROM sqlite_master WHERE (type='table' AND name IN ('dns_credential','acme_hook_token')) OR (type='index' AND name='IDX_DNS_CRED_PROVIDER')")->fetch(PDO::FETCH_ASSOC);
dnl_check('建表后两表一索引齐全', is_array($n) && intval($n['c']) === 3);
dnl_check('结构齐全时 schemaReady 返回 true（跳过 DDL）', $schema->invoke($api, $pdo) === true);

$pdo->exec('DROP INDEX IDX_DNS_CRED_PROVIDER');
dnl_check('索引缺失时 schemaReady 返回 false（会补齐）', $schema->invoke($api, $pdo) === false);

/* ── 2. providers() 缓存与元数据 ───────────────────────────────────── */
$p1 = $api->providers();
$p2 = $api->providers();
dnl_check('providers() 返回 11 家平台且两次结果一致',
	is_array($p1) && count($p1) === 11 && $p1 === $p2);
dnl_check('isProvider/pluginOf 行为正确',
	$api->isProvider('aliyun') === true && $api->isProvider('nope') === false
	&& $api->pluginOf('cloudflare') === 'dns_cf');

/* ── 3. apilog 单行化 ──────────────────────────────────────────────── */
$apilog = dnl_private('DnsapiApi', 'apilog');
$apilog->invoke($api, "line1\nline2\r\nline3");
$log_file = $tmp . '/dnsapi.log';
$log = is_file($log_file) ? (string) @file_get_contents($log_file) : '';
dnl_check('apilog 将多行消息压成单行（防日志行注入）',
	$log !== '' && substr_count($log, "\n") === 1 && substr($log, -1) === "\n"
	&& strpos($log, 'line1 line2 line3') !== false
	&& strpos($log, "line1\nline2") === false);

/* ── 4. credKey：正常生成 / 权限 0600 / 存量权限收敛 / 损坏快速失败 ── */
$enc = $api->encryptSecret('secret-value');
$key_file = $tmp . '/dns_cred.key';
dnl_check('首次加密生成主密钥并正确加解密',
	is_string($enc) && strpos($enc, 'enc:') === 0
	&& $api->decryptSecret($enc) === 'secret-value'
	&& is_file($key_file) && (fileperms($key_file) & 0777) === 0600);

/* 存量主密钥权限被放宽后，新进程加载时应收敛回 0600 */
@chmod($key_file, 0644);
$out = array();
$rc = 1;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --child-credkey-ok ' . escapeshellarg($tmp) . ' 2>/dev/null', $out, $rc);
$j = is_array($out) && count($out) > 0 ? json_decode((string) end($out), true) : null;
dnl_check('存量主密钥权限自动收敛为 0600 且仍可解密',
	$rc === 0 && is_array($j) && !empty($j['ok']) && intval($j['perms']) === 0600);

/* 已稳定损坏的短密钥：应快速失败，不再每次请求空等 200ms */
$tmp2 = sys_get_temp_dir() . '/ep_dnl_bad_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp2, 0700, true);
file_put_contents($tmp2 . '/dns_cred.key', 'short');
@touch($tmp2 . '/dns_cred.key', time() - 3600);
$out2 = array();
$rc2 = 1;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --child-credkey ' . escapeshellarg($tmp2) . ' 2>/dev/null', $out2, $rc2);
$j2 = is_array($out2) && count($out2) > 0 ? json_decode((string) end($out2), true) : null;
dnl_check('损坏的存量主密钥立即失败（不空等重试）',
	$rc2 === 0 && is_array($j2) && !empty($j2['failed']) && isset($j2['ms']) && $j2['ms'] < 150);

/* ── 5. AcmethrottleApi：快路径 / 非法 UTF-8 / 节流语义 ────────────── */
$tmp3 = sys_get_temp_dir() . '/ep_dnl_mt_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp3, 0700, true);
$GLOBALS['safe_dir'] = $tmp3 . '/';

$mt = new AcmethrottleApi();
$mt_schema = dnl_private('AcmethrottleApi', 'schemaReady');
$pdo3 = new PDO('sqlite:' . $tmp3 . '/vhs.db');
$pdo3->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

dnl_check('空库 acmethrottle schemaReady 返回 false', $mt_schema->invoke($mt, $pdo3) === false);
dnl_check('ensureTable() 建表成功', $mt->ensureTable() === true);
dnl_check('建表后 acmethrottle schemaReady 返回 true（跳过 DDL）',
	$mt_schema->invoke($mt, $pdo3) === true);

$empty_status = $mt->status('not-created.example');
dnl_check('status() 空记录含 provider/ca 默认键',
	is_array($empty_status) && array_key_exists('provider', $empty_status)
	&& array_key_exists('ca', $empty_status) && $empty_status['provider'] === '');

$r1 = $mt->recordFail('Bad.Domain', "\xFF bad\nline");
$s1 = $mt->status('bad.domain');
dnl_check('recordFail 对非法 UTF-8 错误文本安全处理（单行字符串）',
	$r1 === true && is_array($s1) && intval($s1['fail_count']) === 1
	&& is_string($s1['last_error']) && strpos($s1['last_error'], "\n") === false);

dnl_check('一次失败不触发节流', $mt->guard('bad.domain') === true);
$mt->recordFail('bad.domain', 'second');
$mt->recordFail('bad.domain', 'third');
$g = $mt->guard('bad.domain');
dnl_check('连续 3 次失败触发 throttle 拦截', is_array($g) && isset($g['code']) && $g['code'] === 'throttle');
$clr = $mt->clear('bad.domain');
dnl_check('clear 后恢复放行', is_array($clr) && $clr['code'] === 0 && $mt->guard('bad.domain') === true);

$mt->recordFail('ok.example', 'boom');
$mt->recordSuccess('ok.example');
$s_ok = $mt->status('ok.example');
dnl_check('recordSuccess 清空失败记录', intval($s_ok['fail_count']) === 0 && $s_ok['row_exists'] === false);

/* ── 6. 源码接线断言 ───────────────────────────────────────────────── */
$src = (string) @file_get_contents($web . '/framework/api/dnsapi.api.php');
$msrc = (string) @file_get_contents($web . '/framework/api/acmethrottle.api.php');

dnl_check('dnsapi ensureTables 先走 schemaReady 快路径再 DDL',
	strpos($src, 'private function schemaReady($pdo)') !== false
	&& strpos($src, "SELECT COUNT(*) AS c FROM sqlite_master WHERE (type='table' AND name IN ('dns_credential','acme_hook_token')) OR (type='index' AND name='IDX_DNS_CRED_PROVIDER')") !== false
	&& strpos($src, "if (\$this->schemaReady(\$pdo)) {") !== false
	&& strpos($src, "if (\$this->schemaReady(\$pdo)) {") < strpos($src, 'CREATE TABLE IF NOT EXISTS [dns_credential]'));

dnl_check('dnsapi providers() 使用静态缓存', strpos($src, "static \$cache = null;") !== false
	&& strpos($src, "\$cache = array(") !== false
	&& strpos($src, "return \$cache;") !== false);

dnl_check('dnsapi http curl_init 失败转结构化 neterr 且 apilog 单行化',
	strpos($src, "if (\$ch === false) {") !== false
	&& strpos($src, "'无法初始化请求'") !== false
	&& strpos($src, 'str_replace(array("\\r\\n", "\\r", "\\n"), \' \', strval($msg))') !== false);

dnl_check('dns_cred.key 权限收敛与损坏文件快速失败接线',
	strpos($src, "/* 存量主密钥可能因历史 umask 过宽（0644）：每次加载收敛回 0600。 */") !== false
	&& strpos($src, "\$mtime = @filemtime(\$f);") !== false
	&& strpos($src, "(time() - \$mtime) > 2") !== false
	&& strpos($src, 'usleep(10000)') !== false);

dnl_check('acmethrottle ensureTable 快路径与非法 UTF-8 处理接线',
	strpos($msrc, 'private function schemaReady($pdo)') !== false
	&& strpos($msrc, "SELECT COUNT(*) AS c FROM sqlite_master WHERE type='table' AND name='acme_order_guard'") !== false
	&& strpos($msrc, "if (\$this->schemaReady(\$pdo)) {") !== false
	&& strpos($msrc, "if (\$this->schemaReady(\$pdo)) {") < strpos($msrc, 'CREATE TABLE IF NOT EXISTS [acme_order_guard]')
	&& strpos($msrc, "preg_replace('/\\s+/u'") === false
	&& strpos($msrc, "\$clean = preg_replace('/\\s+/', ' ', strval(\$err));") !== false);

dnl_rmdir($tmp);
dnl_rmdir($tmp2);
dnl_rmdir($tmp3);

printf("\nPHP dnsacme_lowload_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
