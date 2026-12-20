<?php
/**
 * 第 120 轮：DNS 凭据脏行/数组字段守卫与远程备份设置标量化回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t120_check($label, $actual, $expected = true)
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

$GLOBALS['t120_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t120_warnings'][] = $errstr;
	return true;
});

function t120_reset_warnings()
{
	$GLOBALS['t120_warnings'] = array();
}

function t120_no_warnings()
{
	return count($GLOBALS['t120_warnings']) === 0;
}

if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
		$GLOBALS['t120_audit'][] = array($module, $action, $target, $result, $detail);
		return true;
	}
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/dnsapi.api.php';
require_once $web . '/framework/api/remotestorage.api.php';

class T120DnsProbe extends DnsapiApi
{
	public function ensureTables()
	{
		return true;
	}

	public function getCredential($id)
	{
		return isset($GLOBALS['t120_cred']) ? $GLOBALS['t120_cred'] : false;
	}

	public function credentialEnv($credId)
	{
		if (array_key_exists('t120_env', $GLOBALS)) {
			return $GLOBALS['t120_env'];
		}

		return parent::credentialEnv($credId);
	}

	public function checkHookToken($token)
	{
		return isset($GLOBALS['t120_meta']) ? $GLOBALS['t120_meta'] : false;
	}
}

$api = new T120DnsProbe();
$tmp = sys_get_temp_dir() . '/t120_dns_' . getmypid() . '_' . mt_rand(1000, 9999);
@mkdir($tmp, 0700, true);
$GLOBALS['safe_dir'] = $tmp . '/';

/* ── 1. normalizeDomain / credentialEnv / 凭据公开入口脏数据 ──────── */
t120_reset_warnings();
t120_check('normalizeDomain 非标量入参返回空串且无告警',
	$api->normalizeDomain(array('x')) === '' && t120_no_warnings());
t120_check('normalizeDomain 标量域名归一保持',
	$api->normalizeDomain('Example.COM.') === 'example.com');

$GLOBALS['t120_cred'] = 'dirty-row';
t120_reset_warnings();
t120_check('credentialEnv 非数组凭据行返回 false 且无告警',
	$api->credentialEnv(1) === false && t120_no_warnings());

$GLOBALS['t120_cred'] = array('provider' => array('bad'), 'credential' => '{}');
t120_reset_warnings();
t120_check('credentialEnv 数组 provider 返回 false 且无告警',
	$api->credentialEnv(1) === false && t120_no_warnings());

$GLOBALS['t120_cred'] = array('provider' => 'cloudflare', 'credential' => array('bad'));
t120_reset_warnings();
t120_check('credentialEnv 数组 credential 返回 false 且无告警',
	$api->credentialEnv(1) === false && t120_no_warnings());

$GLOBALS['t120_cred'] = array(
	'provider' => 'cloudflare',
	'credential' => '{"api_token":"tok-1"}',
);
t120_reset_warnings();
$env = $api->credentialEnv(1);
t120_check('credentialEnv 正常云flare配置返回环境变量且无告警',
	is_array($env) && isset($env['CF_Token']) && $env['CF_Token'] === 'tok-1'
	&& t120_no_warnings());

unset($GLOBALS['t120_env']);
$GLOBALS['t120_cred'] = array(
	'id' => array('bad'), 'provider' => array('p'), 'name' => array('n'),
	'domain' => array('d'), 'credential' => '{}',
);
$GLOBALS['t120_env'] = array('X' => 'y');
$GLOBALS['t120_audit'] = array();
t120_reset_warnings();
$r = $api->testCredential(1);
t120_check('testCredential 数组 id/provider/name/domain 安全失败且无告警',
	is_array($r) && $r['code'] === 1 && strpos($r['msg'], '未知平台') !== false
	&& t120_no_warnings());

$GLOBALS['t120_cred'] = 'dirty';
t120_reset_warnings();
$r = $api->testCredential(1);
t120_check('testCredential 非数组凭据行返回凭据不存在且无告警',
	is_array($r) && $r['code'] === 1 && $r['msg'] === '凭据不存在'
	&& t120_no_warnings());

$GLOBALS['t120_cred'] = 'dirty';
t120_reset_warnings();
$r = $api->addTxt(1, '_acme-challenge.example.com', 'v');
t120_check('addTxt 非数组凭据行返回凭据不存在且无告警',
	is_array($r) && $r['code'] === 1 && $r['msg'] === '凭据不存在'
	&& t120_no_warnings());
$r = $api->removeTxt(1, '_acme-challenge.example.com', 'v');
t120_check('removeTxt 非数组凭据行返回凭据不存在且无告警',
	is_array($r) && $r['code'] === 1 && $r['msg'] === '凭据不存在'
	&& t120_no_warnings());

$GLOBALS['t120_cred'] = array('provider' => array('bad'), 'domain' => array('d'));
t120_reset_warnings();
$r = $api->addTxt(1, '_acme-challenge.example.com', 'v');
t120_check('addTxt 数组 provider/domain 未知平台失败且无告警',
	is_array($r) && $r['code'] === 1 && strpos($r['msg'], '未知平台') !== false
	&& t120_no_warnings());

$GLOBALS['t120_cred'] = 'dirty';
t120_reset_warnings();
$r = $api->listRecords(1, 'example.com', '');
t120_check('listRecords 非数组凭据行返回凭据不存在且无告警',
	is_array($r) && $r['code'] === 1 && $r['msg'] === '凭据不存在'
	&& isset($r['rows']) && $r['rows'] === array() && t120_no_warnings());

$GLOBALS['t120_cred'] = array('provider' => array('p'), 'domain' => array('d'));
t120_reset_warnings();
$r = $api->listRecords(1, array('h'), array('f'));
t120_check('listRecords 数组域名提示/过滤与脏行安全处理且无告警',
	is_array($r) && $r['code'] === 1 && strpos($r['msg'], '请先填写域名') !== false
	&& t120_no_warnings());

$GLOBALS['t120_cred'] = 'dirty';
t120_reset_warnings();
$r = $api->deleteRecord(1, 'example.com', '1');
t120_check('deleteRecord 非数组凭据行返回凭据不存在且无告警',
	is_array($r) && $r['code'] === 1 && $r['msg'] === '凭据不存在'
	&& t120_no_warnings());

$GLOBALS['t120_cred'] = array('provider' => array('p'));
t120_reset_warnings();
$r = $api->deleteRecord(1, 'example.com', array('rid'));
t120_check('deleteRecord 数组 recordId 归一为空并拒绝且无告警',
	is_array($r) && $r['code'] === 1 && $r['msg'] === '参数错误'
	&& t120_no_warnings());

/* saveCredential 入参守卫（ensureTables 由桩短路，不触库） */
t120_reset_warnings();
$r = $api->saveCredential('bad');
t120_check('saveCredential 非数组 data 返回参数错误且无告警',
	is_array($r) && $r['code'] === 1 && $r['msg'] === '参数错误'
	&& t120_no_warnings());
$r = $api->saveCredential(array('provider' => array('bad')));
t120_check('saveCredential 数组 provider 按不支持平台拒绝且无告警',
	is_array($r) && $r['code'] === 1 && strpos($r['msg'], '不支持的 DNS 平台') !== false
	&& t120_no_warnings());

/* hookHandle：非数组 meta 与非标量参数安全失败 */
$GLOBALS['t120_meta'] = 'bad-meta';
t120_reset_warnings();
$hok = $api->hookHandle('token', 'add', '_acme-challenge.example.com', 'v');
t120_check('hookHandle 非数组 token meta 拒绝且无告警', $hok === false && t120_no_warnings());

$GLOBALS['t120_meta'] = array('cred' => 42, 'domain' => 'example.com');
t120_reset_warnings();
$hok = $api->hookHandle('token', 'add', array('_acme-challenge.example.com'), 'v');
t120_check('hookHandle 数组 fulldomain 拒绝且无告警', $hok === false && t120_no_warnings());

/* ── 2. RemoteStorage 设置标量化与构造守卫 ───────────────────────── */
t120_reset_warnings();
$ftp = new FtpStorage(array(
	'ftp_host' => array('h'), 'ftp_user' => array('u'), 'ftp_passwd' => array('p'),
	'ftp_dir' => array('d'), 'ftp_port' => array('21'), 'ftp_timeout' => array('t'),
));
$err = $ftp->validate();
t120_check('FtpStorage 构造对数组设置字段标量化且无告警',
	is_string($err) && strpos($err, 'FTP 主机地址或账号未填写') !== false
	&& t120_no_warnings());

$sftp = new SftpStorage(array(
	'sftp_host' => array('h'), 'sftp_user' => array('u'), 'sftp_passwd' => array('p'),
	'sftp_key' => array('k'), 'sftp_dir' => array('d'), 'sftp_port' => array('22'),
	'sftp_key_pass' => array('kp'), 'sftp_timeout' => array('t'),
));
$err2 = $sftp->validate();
t120_check('SftpStorage 构造对数组设置字段标量化且无告警', is_string($err2) && t120_no_warnings());

$webdav = new WebdavStorage(array(
	'webdav_url' => array('u'), 'webdav_user' => array('u'), 'webdav_passwd' => array('p'),
	'webdav_dir' => array('d'), 'webdav_timeout' => array('t'), 'webdav_insecure' => array('1'),
));
$err3 = $webdav->validate();
t120_check('WebdavStorage 构造对数组设置字段标量化且无告警', is_string($err3) && t120_no_warnings());

$s3 = new S3Storage(array(
	's3_endpoint' => array('e'), 's3_region' => array('r'), 's3_bucket' => array('b'),
	's3_access_key' => array('a'), 's3_secret_key' => array('s'), 's3_dir' => array('d'),
	's3_timeout' => array('t'),
));
$err4 = $s3->validate();
t120_check('S3Storage 构造对数组设置字段标量化且无告警', is_string($err4) && t120_no_warnings());

t120_reset_warnings();
$created = RemoteStorage::create(array('backup_remote_type' => array('bad')));
t120_check('RemoteStorage::create 数组类型回落 ftp 并安全失败无告警',
	$created === false && is_string(RemoteStorage::getLastError())
	&& strpos(RemoteStorage::getLastError(), 'FTP 主机地址或账号未填写') !== false
	&& t120_no_warnings());

t120_reset_warnings();
$created2 = RemoteStorage::create('not-array');
t120_check('RemoteStorage::create 非数组设置安全回落 ftp 无告警',
	$created2 === false && t120_no_warnings());

@rmdir($tmp);

restore_error_handler();
printf("\nPHP dns_cred_remote_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
