<?php
/**
 * DNS zone 生成与节点配置加固回归（低负载 / 安全 / 可靠性）。
 *
 * 覆盖：
 *  1. BindAPI::getDomainZones() 合并两次 recordListByDomain SQL 为单次 recordList
 *     查询后按 view 分组（每次记录增删都会经 writeZoneFile 调用），并保持原
 *     「非 any 行在前、any 行补充不覆盖自定义同名记录」的分组语义；
 *  2. BindAPI::domainWriteConf() 在拼 zone 前校验每条记录：历史脏数据/恢复导入
 *     可绕过 RecordAPI 校验，name/value 控制字符可注入额外记录或 zone 指令；
 *     非法记录整份 zone 拒绝发布（不静默丢记录），合法记录正常落盘；
 *  3. BindAPI checkBind()/getBindSkey() 的 strripos/stripos 真值判断改为 !== false
 *     （命中位置 0 时不再误判）；
 *  4. DomainAPI::validDomainName() 与 BindAPI::validDomain() 对齐拒绝 `..`；
 *  5. api/control/dns.ctl.php::sync_record() 缺失 REMOTE_ADDR 时 400 拒绝（不降级为
 *     主节点配置生成）；admin/control/nodes.ctl.php 节点名/端口白名单归一。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/bind.api.php';
require_once $web . '/framework/api/domain.api.php';

/* 从 runtime 提取真实的 DNS 主机名/地址校验函数（与生产同口径） */
$runtime = (string) @file_get_contents($web . '/framework/runtime.php');

foreach (array('ep_dns_hostname_valid', 'ep_dns_address_valid') as $fnName) {
	if (function_exists($fnName)) {
		continue;
	}

	$start = strpos($runtime, 'function ' . $fnName . '(');

	if ($start === false) {
		continue;
	}

	$open = strpos($runtime, '{', $start);
	$depth = 0;
	$len = strlen($runtime);

	for ($i = $open; $i < $len; ++$i) {
		if ($runtime[$i] === '{') {
			++$depth;
		}
		else if ($runtime[$i] === '}' && --$depth === 0) {
			eval(substr($runtime, $start, $i - $start + 1));
			break;
		}
	}
}

$GLOBALS['dbg_calls'] = array();
$GLOBALS['dbg_records'] = array();

function daocall($mod, $func, $args = array())
{
	$GLOBALS['dbg_calls'][] = $mod . ':' . $func;

	if ($mod === 'records' && $func === 'recordList') {
		return $GLOBALS['dbg_records'];
	}
	if ($mod === 'records' && $func === 'recordListByDomain') {
		return array();
	}
	if ($mod === 'domains' && $func === 'getDomain') {
		return array('server' => 'srv1');
	}
	if ($mod === 'servers' && $func === 'serverGet') {
		return array('ns' => 'ns1.example.');
	}
	if ($mod === 'slaves' && $func === 'slavesGet') {
		return array();
	}
	if ($mod === 'views' && $func === 'viewsList') {
		return array(array('name' => 'any', 'key' => 'a2V5MDE='));
	}

	return true;
}

function apicall($mod, $func, $args = array())
{
	return true;
}

class BindGuardProbe extends BindAPI
{
	public $check_calls = array();
	public $check_ret = true;

	public function checkZone($domain, $filename)
	{
		$this->check_calls[] = array(
			'domain' => $domain,
			'file' => $filename,
			'body' => is_file($filename) ? (string) @file_get_contents($filename) : null,
		);

		return $this->check_ret;
	}
}

$pass = 0;
$fail = 0;
function dbg_check($label, $actual, $expected = true)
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

function dbg_private($class, $method)
{
	$m = new ReflectionMethod($class, $method);

	if (PHP_VERSION_ID < 80100) {
		$m->setAccessible(true);
	}

	return $m;
}

function dbg_set_prop($object, $class, $prop, $value)
{
	$p = new ReflectionProperty($class, $prop);

	if (PHP_VERSION_ID < 80100) {
		$p->setAccessible(true);
	}

	$p->setValue($object, $value);
}

function dbg_rmdir($dir)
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
				dbg_rmdir($path);
			}
			else {
				@unlink($path);
			}
		}
	}

	@rmdir($dir);
}

$tmp = sys_get_temp_dir() . '/ep_dbg_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);

$probe = new BindGuardProbe();
dbg_set_prop($probe, 'BindAPI', 'zonedir', $tmp . '/zone/');

/* ── 1. getDomainZones：单次 SQL + view 分组语义 ───────────────────── */
$getZones = dbg_private('BindAPI', 'getDomainZones');
$GLOBALS['dbg_records'] = array(
	array('id' => 1, 'view' => 'any', 'name' => '@', 'type' => 'A', 'value' => '1.2.3.4', 'ttl' => 600),
	array('id' => 2, 'view' => 'viewA', 'name' => 'www', 'type' => 'A', 'value' => '2.2.2.2', 'ttl' => 600),
	array('id' => 3, 'view' => 'any', 'name' => 'www', 'type' => 'A', 'value' => '3.3.3.3', 'ttl' => 600),
	array('id' => 4, 'view' => 'viewB', 'name' => '@', 'type' => 'MX', 'value' => 'mail.example.', 'prio' => 10, 'ttl' => 600),
);
$GLOBALS['dbg_calls'] = array();
$zones = $getZones->invoke($probe, 'example.test');

$cnt_list = 0;
$cnt_by_domain = 0;

foreach ($GLOBALS['dbg_calls'] as $c) {
	if ($c === 'records:recordList') {
		++$cnt_list;
	}
	if ($c === 'records:recordListByDomain') {
		++$cnt_by_domain;
	}
}

dbg_check('getDomainZones 合并为单次 recordList 查询（不再两次 recordListByDomain）',
	$cnt_list === 1 && $cnt_by_domain === 0);
dbg_check('getDomainZones any 视图含全部 any 记录',
	is_array($zones) && isset($zones['any']['@'][0]['id']) && $zones['any']['@'][0]['id'] == 1
	&& isset($zones['any']['www'][0]['id']) && $zones['any']['www'][0]['id'] == 3);
dbg_check('getDomainZones 自定义 view 同名记录不被 any 覆盖、缺失名以 any 补齐',
	isset($zones['viewA']['www'][0]['id'], $zones['viewA']['www'][0]['id'])
	&& $zones['viewA']['www'][0]['id'] == 2 && count($zones['viewA']['www']) === 1
	&& isset($zones['viewA']['@'][0]['id']) && $zones['viewA']['@'][0]['id'] == 1
	&& isset($zones['viewB']['@'][0]['id']) && $zones['viewB']['@'][0]['id'] == 4
	&& isset($zones['viewB']['www'][0]['id']) && $zones['viewB']['www'][0]['id'] == 3);

/* ── 2. domainWriteConf 记录校验 ───────────────────────────────────── */
$writeConf = dbg_private('BindAPI', 'domainWriteConf');

function dbg_write($writeConf, $probe, $domain, $records)
{
	$GLOBALS['bind_error_msg'] = '';
	$probe->check_calls = array();
	return $writeConf->invoke($probe, $domain, 'any', array('' => $records));
}

$bad_cases = array(
	'name 换行注入' => array(array('name' => "x\n@ IN A 6.6.6.6", 'type' => 'A', 'value' => '1.1.1.1', 'ttl' => 600)),
	'name 空格非法' => array(array('name' => 'a b', 'type' => 'A', 'value' => '1.1.1.1', 'ttl' => 600)),
	'type 夹带空格' => array(array('name' => 'www', 'type' => 'A IN A', 'value' => '1.1.1.1', 'ttl' => 600)),
	'value 控制字符' => array(array('name' => 'www', 'type' => 'TXT', 'value' => "abc\x01def", 'ttl' => 600)),
	'ttl 负数' => array(array('name' => 'www', 'type' => 'A', 'value' => '1.1.1.1', 'ttl' => -5)),
	'name 为数组' => array(array('name' => array('x'), 'type' => 'A', 'value' => '1.1.1.1', 'ttl' => 600)),
	'type 为空' => array(array('name' => 'www', 'type' => '', 'value' => '1.1.1.1', 'ttl' => 600)),
);

foreach ($bad_cases as $label => $recs) {
	$ret = dbg_write($writeConf, $probe, 'evil.test', $recs);
	$err = isset($GLOBALS['bind_error_msg']) ? (string) $GLOBALS['bind_error_msg'] : '';
	dbg_check('domainWriteConf 拒绝非法记录（' . $label . '）',
		$ret === false && strpos($err, '解析记录格式非法') !== false
		&& count($probe->check_calls) === 0);
}

$zone_dir = $tmp . '/zone/' . substr(md5('evil.test'), 0, 2) . '/evil.test';
dbg_check('非法记录不会生成 zone 文件', !is_file($zone_dir . '/any'));

$good = array(
	array('name' => '@', 'type' => 'A', 'value' => '1.2.3.4', 'ttl' => 600),
	array('name' => 'www', 'type' => 'MX', 'value' => 'mail.example.', 'prio' => 10, 'ttl' => 600),
	array('name' => '_dmarc', 'type' => 'TXT', 'value' => '"v=DMARC1; p=none"', 'ttl' => 300),
);
$ret = dbg_write($writeConf, $probe, 'good.test', $good);
$body = (count($probe->check_calls) > 0 && is_string($probe->check_calls[0]['body'])) ? $probe->check_calls[0]['body'] : '';
$good_dir = $tmp . '/zone/' . substr(md5('good.test'), 0, 2) . '/good.test';
$leftovers = glob($good_dir . '/any.tmp.*');

dbg_check('合法记录通过校验并写出包含 A/MX/TXT 的 zone 文件',
	$ret === true && $body !== ''
	&& strpos($body, "@\t600\tA\t1.2.3.4") !== false
	&& strpos($body, "www\t600\tMX\t10\tmail.example.") !== false
	&& strpos($body, "_dmarc\t300\tTXT\t\"v=DMARC1; p=none\"") !== false
	&& is_file($good_dir . '/any')
	&& (!is_array($leftovers) || count($leftovers) === 0));

/* 畸形 zone 数组结构（非数组行）不崩溃且被忽略 */
$GLOBALS['bind_error_msg'] = '';
$probe->check_calls = array();
$ret = $writeConf->invoke($probe, 'weird.test', 'any', array('' => array('not-an-array')));
dbg_check('domainWriteConf 忽略畸形记录行且不崩溃', $ret === true);

/* ── 3. DomainAPI::validDomainName 拒绝 `..` ────────────────────────── */
$domProbe = new DomainAPI();
$validName = dbg_private('DomainAPI', 'validDomainName');
dbg_check('validDomainName 拒绝 .. 段且保留正常域名',
	$validName->invoke($domProbe, 'example.com') === 'example.com'
	&& $validName->invoke($domProbe, '*.example.com') === '*.example.com'
	&& $validName->invoke($domProbe, 'a..b.com') === false
	&& $validName->invoke($domProbe, '..') === false
	&& $validName->invoke($domProbe, '../etc/passwd') === false
	&& $validName->invoke($domProbe, "evil\n.test.com") === false);

/* ── 4. 源码接线断言 ───────────────────────────────────────────────── */
$bind_src = (string) @file_get_contents($web . '/framework/api/bind.api.php');
$dns_src = (string) @file_get_contents($web . '/api/control/dns.ctl.php');
$nodes_src = (string) @file_get_contents($web . '/admin/control/nodes.ctl.php');
$dom_src = (string) @file_get_contents($web . '/framework/api/domain.api.php');

dbg_check('bind.api getDomainZones 单查询接线与记录校验接线',
	strpos($bind_src, 'daocall("records", "recordList", array(array("domain" => $domain)))') !== false
	&& strpos($bind_src, 'recordListByDomain') === false
	&& strpos($bind_src, '解析记录格式非法') !== false
	&& strpos($bind_src, 'strripos(trim($o), "running") !== false') !== false
	&& strpos($bind_src, 'stripos($o, "secret") !== false') !== false);

dbg_check('sync_record 缺失 REMOTE_ADDR 返回 400 且不降级为主配置',
	strpos($dns_src, "\$remote = isset(\$_SERVER['REMOTE_ADDR']) && is_string(\$_SERVER['REMOTE_ADDR'])") !== false
	&& strpos($dns_src, "if (\$remote === '') {") !== false
	&& strpos($dns_src, "writeDomainConfig', array(\$remote, \$domains)") !== false
	&& strpos($dns_src, "writeDomainConfig', array(\$_SERVER['REMOTE_ADDR'], \$domains)") === false);

dbg_check('domain.api validDomainName 拒绝 ..',
	strpos($dom_src, "if (strpos(\$name, '..') !== false) {") !== false);

dbg_check('nodes.ctl 节点名白名单与四个端口归一化',
	strpos($nodes_src, "preg_match('/^[A-Za-z0-9_.\\-]{1,64}$/', \$name)") !== false
	&& strpos($nodes_src, "(\$ep_port > 0 && \$ep_port <= 65535) ? strval(\$ep_port) : '3312'") !== false
	&& strpos($nodes_src, "(\$port > 0 && \$port <= 65535) ? strval(\$port) : '3311'") !== false
	&& strpos($nodes_src, "(\$db_port > 0 && \$db_port <= 65535) ? strval(\$db_port) : '3306'") !== false
	&& strpos($nodes_src, "(\$sqlsrv_port > 0 && \$sqlsrv_port <= 65535) ? strval(\$sqlsrv_port) : '1433'") !== false);

dbg_rmdir($tmp);

printf("\nPHP dns_bind_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
