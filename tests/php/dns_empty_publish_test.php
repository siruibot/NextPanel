<?php
/**
 * DNS 空域名发布 / 主从清空 / 并发锁 / zone 清理回归（可靠性 / 可用性 / 高并发）。
 *
 * 1) BindAPI::writeDomainConfig() 原在域名列表为空时提前 return true：删除最后
 *    一个域名后 record.conf 仍引用刚被删掉的 zone，BIND reload/重启失败。现
 *    空列表也生成仅含 key/view 的合法配置并 reload、同步从节点。
 * 2) $domains == null 会把显式空数组当成“未传”回读本地域名表：从节点收到主节点
 *    空列表时可能重新写入本地旧域名。现用 === null 区分，且 $master 空串归一。
 * 3) DnssyncAPI::syncNodeDns() 原在域名列表为空时直接跳过，从节点保留已删域名。
 *    现查询失败才终止，空数组仍下发以清空从节点 named.conf。
 * 4) writeZoneFile/writeDomainConfig 增加发布锁（flock）串行化读快照到 rename，
 *    避免并发请求用旧快照覆盖新配置。
 * 5) BindAPI::domainDel() 原删除路径 domain_config_dir/<hash>/<domain>/<domain>
 *    与真实 zone 路径 zonedir/<hash>/<domain>/<view> 不一致，文件从未删掉。
 *    现清理真实 zone 目录且不跟随软链/异常子目录。
 */
if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!ini_get('error_log')) {
	@ini_set('error_log', sys_get_temp_dir() . '/ep_bindpub_error.log');
}
error_reporting(E_ALL & ~E_USER_NOTICE);

$web = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp';
require_once $web . '/framework/api.php';
require_once $web . '/framework/api/bind.api.php';
require_once $web . '/framework/api/dnssync.api.php';

function ep_dns_address_valid($value)
{
	return is_string($value) && $value !== '' && preg_match('/^[0-9a-fA-F:.]+$/', $value) === 1;
}

function ep_dns_view_name_valid($value)
{
	return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $value) === 1;
}

function ep_dns_view_key_valid($value)
{
	return is_string($value) && $value !== '' && preg_match('/^[A-Za-z0-9+\/=]+$/', $value) === 1;
}

function ep_dns_hostname_valid($value)
{
	return is_string($value) && $value !== '' && preg_match('/^[A-Za-z0-9.-]+$/', $value) === 1;
}

class WhmCall
{
	public $path;
	public $action;
	public $params = array();

	public function __construct($path, $action)
	{
		$this->path = $path;
		$this->action = $action;
	}

	public function addParam($key, $value)
	{
		$this->params[$key] = $value;
	}
}

class FakeWhmResult
{
	private $code;
	private $result;

	public function __construct($code, $result)
	{
		$this->code = $code;
		$this->result = $result;
	}

	public function getCode()
	{
		return $this->code;
	}

	public function getResult()
	{
		return $this->result;
	}
}

class FakeWhm
{
	public $calls = array();
	public $code = 200;

	public function callEpanel($call, $timeout = 0)
	{
		$this->calls[] = $call;
		return new FakeWhmResult($this->code, array());
	}
}

$GLOBALS['bp_views'] = array(array('name' => 'any', 'key' => 'a2V5MDE='));
$GLOBALS['bp_domains'] = array();
$GLOBALS['bp_slaves'] = array();
$GLOBALS['bp_domain_info'] = array('server' => '');
$GLOBALS['bp_records'] = array();
$GLOBALS['bp_calls'] = array();
$GLOBALS['bp_domain_list_fail'] = false;
$GLOBALS['bp_sync_ok'] = true;
$GLOBALS['bp_whm'] = null;

function daocall($mod, $func, $args = array())
{
	$GLOBALS['bp_calls'][] = 'dao:' . $mod . ':' . $func;

	if ($mod === 'domains' && $func === 'domainList') {
		return $GLOBALS['bp_domain_list_fail'] ? false : $GLOBALS['bp_domains'];
	}
	if ($mod === 'views' && $func === 'viewsList') {
		return $GLOBALS['bp_views'];
	}
	if ($mod === 'slaves' && $func === 'slavesGet') {
		return $GLOBALS['bp_slaves'];
	}
	if ($mod === 'domains' && $func === 'getDomain') {
		return $GLOBALS['bp_domain_info'];
	}
	if ($mod === 'records' && ($func === 'recordListByDomain' || $func === 'recordList')) {
		return $GLOBALS['bp_records'];
	}
	if ($mod === 'servers' && $func === 'serverGet') {
		return array('ns' => '');
	}

	return true;
}

function apicall($mod, $func, $args = array())
{
	$GLOBALS['bp_calls'][] = 'api:' . $mod . ':' . $func;

	if ($mod === 'dnssync' && $func === 'syncAllNOdeDns') {
		return $GLOBALS['bp_sync_ok'];
	}
	if ($mod === 'nodes' && $func === 'makeEpanelWhm') {
		return $GLOBALS['bp_whm'];
	}

	return true;
}

class BindPublishProbe extends BindAPI
{
	public $reload_calls = 0;
	public $check_conf_ok = true;
	public $check_zone_calls = 0;
	public $skip_write_domain_config = false;

	public function checkConf($filename)
	{
		return $this->check_conf_ok;
	}

	public function checkZone($domain, $filename)
	{
		++$this->check_zone_calls;
		return true;
	}

	public function rndcReload($zone = null, $view = null)
	{
		++$this->reload_calls;
		return true;
	}

	public function writeDomainConfig($master = null, $domains = null)
	{
		if ($this->skip_write_domain_config) {
			return true;
		}

		return parent::writeDomainConfig($master, $domains);
	}
}

$pass = 0;
$fail = 0;
function bp_check($label, $actual, $expected = true)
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

function bp_count($entry)
{
	$n = 0;

	foreach ($GLOBALS['bp_calls'] as $call) {
		if ($call === $entry) {
			++$n;
		}
	}

	return $n;
}

function bp_set_paths($api, $etc, $zone)
{
	foreach (array('domain_config_dir' => $etc, 'zonedir' => $zone) as $name => $value) {
		$prop = new ReflectionProperty('BindAPI', $name);
		$prop->setAccessible(true);
		$prop->setValue($api, $value);
	}
}

function bp_cleanup($dir)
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

			if (is_link($p) || is_file($p)) {
				@unlink($p);
			}
			elseif (is_dir($p)) {
				bp_cleanup($p);
			}
		}

		closedir($dh);
	}

	@rmdir($dir);
}

$tmp = sys_get_temp_dir() . '/ep_bindpub_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp . '/etc/zone', 0700, true);
@mkdir($tmp . '/etc/.publish_locks', 0700, true);
@mkdir($tmp . '/outside', 0700, true);
$outside_file = $tmp . '/outside/sentinel.txt';
file_put_contents($outside_file, 'keep');

$api = new BindPublishProbe();
bp_set_paths($api, $tmp . '/etc/', $tmp . '/etc/zone/');

function bp_reset()
{
	$GLOBALS['bp_calls'] = array();
	$GLOBALS['bp_domain_list_fail'] = false;
	$GLOBALS['bp_sync_ok'] = true;
}

$record_file = $tmp . '/etc/record.conf';

/* 1. 空域名列表仍需生成合法空配置并 reload + 同步从节点 */
bp_reset();
$api->reload_calls = 0;
$GLOBALS['bp_domains'] = array();
$ret = $api->writeDomainConfig();
$record = @file_get_contents($record_file);
bp_check('空域名列表发布返回 true（不再提前 return）', $ret === true);
bp_check('空域名 record.conf 保留线路定义且无 zone 引用',
	is_string($record) && strpos($record, 'view "any"') !== false && strpos($record, 'zone "') === false);
bp_check('空域名发布执行了 rndc reload 与从节点同步',
	$api->reload_calls === 1 && bp_count('api:dnssync:syncAllNOdeDns') === 1);

/* 2. 显式空数组不得回读本地域名表 */
bp_reset();
$api->reload_calls = 0;
$GLOBALS['bp_domains'] = array(array('name' => 'stale.example.com'));
$ret = $api->writeDomainConfig(null, array());
$record = @file_get_contents($record_file);
bp_check('显式空数组不读取本地域名表且写出空配置',
	$ret === true && bp_count('dao:domains:domainList') === 0
	&& is_string($record) && strpos($record, 'zone "') === false);

/* 3. 从节点显式空数组：slave 模式、不读本地 domainList、不反向同步 */
bp_reset();
$api->reload_calls = 0;
$GLOBALS['bp_slaves'] = array(array('slave' => '10.0.0.2', 'skey' => 'k'));
$ret = $api->writeDomainConfig('10.0.0.9', array());
$record = @file_get_contents($record_file);
bp_check('从节点空域名写出 slave 配置且不回读主节点域名/不反向同步',
	$ret === true && bp_count('dao:domains:domainList') === 0
	&& bp_count('dao:slaves:slavesGet') === 0
	&& bp_count('api:dnssync:syncAllNOdeDns') === 0
	&& is_string($record) && strpos($record, 'zone "') === false
	&& strpos($record, 'server 10.0.0.9') !== false);

/* 4. 非空域名正常发布 */
bp_reset();
$api->reload_calls = 0;
$GLOBALS['bp_domains'] = array(array('name' => 'example.com'));
$ret = $api->writeDomainConfig();
$record = @file_get_contents($record_file);
bp_check('非空域名写入 master zone 并 reload/sync',
	$ret === true && is_string($record)
	&& strpos($record, 'zone "example.com" IN') !== false
	&& strpos($record, 'type master;') !== false
	&& $api->reload_calls === 1 && bp_count('api:dnssync:syncAllNOdeDns') === 1);

/* 5. 域名查询失败：拒绝发布、保留旧文件、不 reload/同步 */
$before = file_get_contents($record_file);
bp_reset();
$api->reload_calls = 0;
$GLOBALS['bp_domain_list_fail'] = true;
$ret = $api->writeDomainConfig();
bp_check('域名列表查询失败保留旧配置且不 reload/同步',
	$ret === false && file_get_contents($record_file) === $before
	&& $api->reload_calls === 0 && bp_count('api:dnssync:syncAllNOdeDns') === 0);

/* 6. 发布后记录锁已释放（同一文件可立即非阻塞取锁） */
$record_lock = $tmp . '/etc/.publish_locks/' . md5('record.conf') . '.lock';
$lfp = @fopen($record_lock, 'c');
$got = ($lfp !== false) && @flock($lfp, LOCK_EX | LOCK_NB);

if ($lfp !== false) {
	if ($got) {
		@flock($lfp, LOCK_UN);
	}

	@fclose($lfp);
}

bp_check('record.conf 发布后锁文件存在且锁已释放', is_file($record_lock) && $got);

/* 7. writeZoneFile 写出真实 zone 路径并创建域名级锁文件 */
bp_reset();
$api->reload_calls = 0;
$GLOBALS['bp_records'] = array();
$GLOBALS['bp_domain_info'] = array('server' => '');
$ret = $api->writeZoneFile('example.com', false);
$zone_dir = $tmp . '/etc/zone/' . substr(md5('example.com'), 0, 2) . '/example.com';
$zone_file = $zone_dir . '/any';
$zone_lock = $tmp . '/etc/.publish_locks/' . md5('zone:example.com') . '.lock';
bp_check('writeZoneFile 写出 zone 文件并自建域名目录',
	$ret === true && is_file($zone_file)
	&& strpos(file_get_contents($zone_file), '$ORIGIN example.com.') !== false);
bp_check('writeZoneFile reload=false 不触发 rndc', $api->reload_calls === 0);
bp_check('域名级发布锁文件已创建', is_file($zone_lock));

$lfp2 = @fopen($zone_lock, 'c');
$got2 = ($lfp2 !== false) && @flock($lfp2, LOCK_EX | LOCK_NB);

if ($lfp2 !== false) {
	if ($got2) {
		@flock($lfp2, LOCK_UN);
	}

	@fclose($lfp2);
}

bp_check('域名级发布锁在写 zone 后已释放', $got2);

/* 8. reload=true 触发 rndc；非法域名拒绝且不越界建目录 */
bp_reset();
$api->reload_calls = 0;
$ret = $api->writeZoneFile('example.com', true);
bp_check('writeZoneFile reload=true 触发 rndc reload', $ret === true && $api->reload_calls === 1);
bp_reset();
$ret = $api->writeZoneFile('../evil', false);
bp_check('非法域名写 zone 被拒绝', $ret === false);

/* 9. domainDel 清理真实 zone 目录（含不跟随软链） */
$api->skip_write_domain_config = true;
@mkdir($zone_dir, 0700, true);
file_put_contents($zone_file, "old-zone\n");
@unlink($zone_dir . '/evil');

if (@symlink($outside_file, $zone_dir . '/evil')) {
	$linked = true;
}
else {
	$linked = false;
}

bp_reset();
$ret = $api->domainDel('example.com');
bp_check('domainDel 清理真实 zone 目录（原路径写错导致残留）',
	$ret === true && !file_exists($zone_dir));
bp_check('domainDel 清理不跟随软链删除外部文件',
	!$linked || (is_file($outside_file) && !is_link($zone_dir . '/evil')));

/* 10. 异常子目录不递归清理，删除配置本身仍成功 */
@mkdir($zone_dir . '/sub', 0700, true);
file_put_contents($zone_dir . '/sub/keep.txt', 'keep');
file_put_contents($zone_file, "old-zone\n");
bp_reset();
$ret = $api->domainDel('example.com');
bp_check('zone 目录含异常子目录时不递归删除且不阻断删除',
	$ret === true && is_dir($zone_dir) && is_file($zone_dir . '/sub/keep.txt')
	&& !file_exists($zone_dir . '/any'));

/* 11. 主节点空域名列表仍向从节点下发清空配置 */
require_once $web . '/framework/api/dnssync.api.php';
$whm = new FakeWhm();
$GLOBALS['bp_whm'] = $whm;
$sync = new DnssyncAPI();
bp_reset();
$GLOBALS['bp_domains'] = array();
$ret = $sync->syncNodeDns(array('slave' => '10.0.0.2', 'skey' => 'k'));
$call = isset($whm->calls[0]) ? $whm->calls[0] : null;
$decoded = $call ? json_decode(base64_decode($call->params['info']), true) : null;
bp_check('主节点空域名列表仍向从节点下发清空配置',
	$ret === true && count($whm->calls) === 1
	&& is_array($decoded) && $decoded['domains'] === array());

/* 12. 域名列表查询失败时不误发清空配置 */
$whm2 = new FakeWhm();
$GLOBALS['bp_whm'] = $whm2;
bp_reset();
$GLOBALS['bp_domain_list_fail'] = true;
$ret = $sync->syncNodeDns(array('slave' => '10.0.0.2', 'skey' => 'k'));
bp_check('域名列表查询失败时不向从节点发送空配置',
	$ret === false && count($whm2->calls) === 0);

bp_cleanup($tmp);

echo "\nPHP dns_empty_publish_test: PASS=$pass FAIL=$fail\n";
exit($fail > 0 ? 1 : 0);

?>
