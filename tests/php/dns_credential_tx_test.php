<?php
/**
 * DNS 凭据默认值/主密钥并发事务回归（可靠性 / 高并发 / 可用性）。
 *
 * 1) 首个凭据「计数→插入」改为 BEGIN IMMEDIATE 事务，避免并发首次保存写入
 *    多个 is_default=1；json_encode 失败返回结构化错误而不是写 false。
 * 2) setDefault 清零旧默认 + 设置新默认在同一事务内，失败回滚保持原默认不变。
 * 3) deleteCredential 删除后若无默认凭据自动提升最早一条为默认，避免自动签发
 *    选不到凭据全部失败。
 * 4) credKey 首次并发生成时短暂重试等待创建方写满密钥文件。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
	}
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/dnsapi.api.php';

$pass = 0;
$fail = 0;
function dnstx_check($label, $actual, $expected = true)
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

function dnstx_cleanup($dir)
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
				dnstx_cleanup($p);
			}
			else {
				@unlink($p);
			}
		}

		closedir($dh);
	}

	@rmdir($dir);
}

$tmp = sys_get_temp_dir() . '/ep_dnstx_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);
$GLOBALS['safe_dir'] = $tmp . '/';

$api = new DnsapiApi();
dnstx_check('DnsapiApi 提供 saveCredential/setDefault/deleteCredential',
	method_exists($api, 'saveCredential')
	&& method_exists($api, 'setDefault')
	&& method_exists($api, 'deleteCredential'));
dnstx_check('ensureTables() 建表成功', $api->ensureTables());

$r1 = $api->saveCredential(array(
	'provider' => 'cloudflare',
	'name' => 'one',
	'domain' => '',
	'remark' => '',
	'credential' => array('api_token' => 'tok-one-secret'),
));
dnstx_check('首个凭据保存成功', is_array($r1) && isset($r1['code']) && $r1['code'] === 0 && intval($r1['id']) > 0);
$id1 = isset($r1['id']) ? intval($r1['id']) : 0;
$c1 = $id1 > 0 ? $api->getCredential($id1) : false;
dnstx_check('首个凭据自动成为默认', is_array($c1) && intval($c1['is_default']) === 1);
$raw1 = is_array($c1) ? json_decode($c1['credential'], true) : array();
dnstx_check('secret 字段加密存储且可解密',
	is_array($raw1) && isset($raw1['api_token'])
	&& strpos($raw1['api_token'], 'enc:') === 0
	&& $api->decryptSecret($raw1['api_token']) === 'tok-one-secret');
$env1 = $id1 > 0 ? $api->credentialEnv($id1) : false;
dnstx_check('credentialEnv 解密为 CF_Token',
	is_array($env1) && isset($env1['CF_Token']) && $env1['CF_Token'] === 'tok-one-secret');

$r2 = $api->saveCredential(array(
	'provider' => 'cloudflare',
	'name' => 'two',
	'domain' => '',
	'remark' => '',
	'credential' => array('api_token' => 'tok-two-secret'),
));
$id2 = isset($r2['id']) ? intval($r2['id']) : 0;
$c2 = $id2 > 0 ? $api->getCredential($id2) : false;
dnstx_check('第二个凭据不抢占默认', is_array($c2) && intval($c2['is_default']) === 0);

/* 编辑留空沿用旧密文 */
$r3 = $api->saveCredential(array(
	'id' => $id1,
	'provider' => 'cloudflare',
	'name' => 'one-renamed',
	'domain' => '',
	'remark' => '',
	'credential' => array('api_token' => ''),
));
$c1b = $api->getCredential($id1);
$raw1b = is_array($c1b) ? json_decode($c1b['credential'], true) : array();
dnstx_check('编辑凭据：改名成功且留空 secret 沿用旧密文',
	$r3['code'] === 0 && $c1b['name'] === 'one-renamed'
	&& $api->decryptSecret($raw1b['api_token']) === 'tok-one-secret');

/* json_encode 失败应返回结构化错误而非写入 false */
$bad = $api->saveCredential(array(
	'provider' => 'cloudflare',
	'name' => 'badutf8',
	'domain' => '',
	'remark' => '',
	'credential' => array('api_token' => 'tok-x', 'email' => "\xFF"),
));
$after_bad = $api->listCredentials();
dnstx_check('非法 UTF-8 凭据返回结构化失败且不落库',
	is_array($bad) && $bad['code'] === 1 && count($after_bad) === 2);

/* 默认切换 */
$d1 = $api->setDefault($id2);
$c1c = $api->getCredential($id1);
$c2b = $api->getCredential($id2);
dnstx_check('setDefault 切换成功且仅剩新默认',
	$d1['code'] === 0 && intval($c1c['is_default']) === 0 && intval($c2b['is_default']) === 1);

$d2 = $api->setDefault(99999);
$c2c = $api->getCredential($id2);
dnstx_check('setDefault 目标不存在返回失败且原默认不变',
	$d2['code'] === 1 && intval($c2c['is_default']) === 1);

/* 删除默认凭据后应回填剩余最早一条为默认 */
$del = $api->deleteCredential($id2);
$rows = $api->listCredentials();
$c1d = $api->getCredential($id1);
dnstx_check('删除默认凭据后自动提升剩余最早凭据为默认',
	$del['code'] === 0 && count($rows) === 1 && intval($c1d['is_default']) === 1);

$del_bad = $api->deleteCredential(99999);
dnstx_check('删除不存在凭据返回失败', $del_bad['code'] === 1);

/* 静态接线：事务、回滚、主密钥重试 */
$src = (string) @file_get_contents($web . '/framework/api/dnsapi.api.php');
dnstx_check('dnsapi 首个凭据计数/插入走 BEGIN IMMEDIATE 事务',
	substr_count($src, 'BEGIN IMMEDIATE') >= 4
	&& strpos($src, 'is_default = (is_array($row) && intval($row[\'c\']) > 0) ? 0 : 1;') !== false);
dnstx_check('dnsapi 默认切换/删除带事务回滚与默认回填',
	strpos($src, '设置默认凭据失败：数据库异常') !== false
	&& strpos($src, '删除凭据失败：数据库异常') !== false
	&& strpos($src, 'SELECT id FROM dns_credential ORDER BY id ASC LIMIT 1') !== false);
dnstx_check('credKey 首次并发生成带短暂重试与 fflush',
	strpos($src, '@fflush($fh)') !== false
	&& strpos($src, 'usleep(10000)') !== false);

dnstx_cleanup($tmp);

printf("\nPHP dns_credential_tx_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
