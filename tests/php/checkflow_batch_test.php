<?php
/**
 * 超流量巡检批量查询回归（低负载 / 高性能）。
 *
 * ShellAPI::check_flow() 原先先取一次 getListflow('flow_month', $t)（全部
 * 站点当月流量），随后在站点循环里又对每个站点调用 getMonthFlow($name,$t)，
 * 既闲置了前一次结果，又产生 N 次额外的 SQLite 查询（站点多时每分钟巡检会
 * 放大为数百/数千次查询）。现按 name 把 getListflow 结果建索引后在循环内
 * 直接查表，总查询次数从 N+1 降为 1，同时保持原判定/日志/恢复语义，并对
 * 缺字段行做安全兜底。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function cfb_check($label, $actual, $expected = true)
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

$GLOBALS['cfb_vhosts'] = array();
$GLOBALS['cfb_flows'] = array();
$GLOBALS['cfb_apicalls'] = array();
$GLOBALS['cfb_status_changes'] = array();
$GLOBALS['cfb_monthflow_calls'] = 0;

function apicall($mod, $func, $args = array())
{
	$GLOBALS['cfb_apicalls'][] = $mod . ':' . $func;

	if ($mod === 'flow' && $func === 'getListflow') {
		return $GLOBALS['cfb_flows'];
	}

	if ($mod === 'flow' && $func === 'getMonthFlow') {
		++$GLOBALS['cfb_monthflow_calls'];
		return false;
	}

	if ($mod === 'vhost' && $func === 'changeStatus') {
		$GLOBALS['cfb_status_changes'][] = $args;
		return true;
	}

	return true;
}

function daocall($mod, $func, $args = array())
{
	if ($mod === 'setting' && $func === 'getAll') {
		return array('kangle_type' => 'enterprise');
	}

	if ($mod === 'vhost' && $func === 'getListvhost') {
		return $GLOBALS['cfb_vhosts'];
	}

	return true;
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/shell.api.php';

function cfb_run($vhosts, $flows)
{
	$GLOBALS['cfb_vhosts'] = $vhosts;
	$GLOBALS['cfb_flows'] = $flows;
	$GLOBALS['cfb_apicalls'] = array();
	$GLOBALS['cfb_status_changes'] = array();
	$GLOBALS['cfb_monthflow_calls'] = 0;

	$api = new ShellAPI();
	ob_start();
	$api->check_flow();
	$out = ob_get_clean();

	return array(
		'out' => $out,
		'apicalls' => $GLOBALS['cfb_apicalls'],
		'changes' => $GLOBALS['cfb_status_changes'],
		'monthflow' => $GLOBALS['cfb_monthflow_calls'],
	);
}

/* 1. 批量判定：超流量关停 / 未超流量恢复 / 无记录跳过 / 不限流量恢复 */
$vhosts = array(
	array('name' => 'a', 'flow_limit' => 10, 'status' => 0),
	array('name' => 'b', 'flow_limit' => 10, 'status' => 2),
	array('name' => 'c', 'flow_limit' => 10, 'status' => 2),
	array('name' => 'd', 'flow_limit' => 0, 'status' => 2),
);
$flows = array(
	array('name' => 'a', 'flow' => 10 * 1024 * 1024),
	array('name' => 'b', 'flow' => 1024),
	array('name' => 'd', 'flow' => 0),
	array('name' => 'extra', 'flow' => 123),
);

$r = cfb_run($vhosts, $flows);
$flow_list_calls = count(array_filter($r['apicalls'], function ($v) {
	return $v === 'flow:getListflow';
}));

cfb_check('check_flow 仅调用 1 次 getListflow、0 次 getMonthFlow（消除 N+1）',
	$flow_list_calls === 1 && $r['monthflow'] === 0);

cfb_check('超流量站点关停、未超流量/不限流量站点恢复、无记录站点跳过',
	$r['changes'] === array(
		array('localhost', 'a', 2),
		array('localhost', 'b', 0),
		array('localhost', 'd', 0),
	)
	&& strpos($r['out'], 'change a status successfuly') !== false
	&& strpos($r['out'], 'reopen b failed') === false
	&& strpos($r['out'], 'getMonthFlow c failed, skip') !== false
	&& strpos($r['out'], 'getMonthFlow a failed, skip') === false);

/* 2. 流量行缺 flow 字段按 0 处理，不产生告警/不误关停 */
$r2 = cfb_run(
	array(array('name' => 'b', 'flow_limit' => 10, 'status' => 2)),
	array(array('name' => 'b'))
);

cfb_check('流量行缺 flow 字段安全按 0 处理（恢复而非误判超流量）',
	$r2['changes'] === array(array('localhost', 'b', 0)) && $r2['monthflow'] === 0);

$invalid = cfb_run(array(
	array('name' => 'a', 'flow_limit' => 'bad', 'status' => 2),
	array('name' => 'b', 'flow_limit' => 1, 'status' => 'unknown'),
	array('name' => 'c', 'status' => 2),
	array('name' => 'd', 'flow_limit' => '0', 'status' => '2'),
), array(
	array('name' => 'a', 'flow' => 0), array('name' => 'b', 'flow' => 1048576),
	array('name' => 'c', 'flow' => 0), array('name' => 'd', 'flow' => 0),
));
cfb_check('异常配额或状态不切换站点，明确零配额仍恢复', $invalid['changes'] === array(array('localhost', 'd', 0)));

/* 3. getListflow 查询失败时不误放开任何站点 */
$r3 = cfb_run($vhosts, false);

cfb_check('getListflow 失败时不改变任何站点状态',
	$r3['changes'] === array() && $r3['monthflow'] === 0
	&& in_array('flow:getListflow', $r3['apicalls'], true));

/* 4. getListvhost 失败时提前返回，不发起流量查询 */
$GLOBALS['cfb_vhosts'] = false;
$GLOBALS['cfb_apicalls'] = array();
$api = new ShellAPI();
ob_start();
$api->check_flow();
ob_end_clean();

$has_flow_call = false;

foreach ($GLOBALS['cfb_apicalls'] as $c) {
	if (strpos($c, 'flow:') === 0) {
		$has_flow_call = true;
	}
}

cfb_check('站点列表查询失败时提前返回且不查询流量表', !$has_flow_call);

$empty = cfb_run(array(), $flows);
cfb_check('无待巡检站点时不查询月流量表', !in_array('flow:getListflow', $empty['apicalls'], true));
foreach (array(-1, 'invalid', '1e999', null) as $bad) {
	$r = cfb_run($vhosts, array(array('name' => 'b', 'flow' => $bad), array('name' => 'a', 'flow' => $bad)));
	cfb_check('异常流量读数不改变站点状态：' . var_export($bad, true), !$r['changes']);
}

/* 5. 源码断言：批量索引与移除逐站点查询 */
$src = (string) @file_get_contents($web . '/framework/api/shell.api.php');
$pos = strpos($src, 'public function check_flow(');
$end = $pos === false ? false : strpos($src, 'public function sync_flow(', $pos);
$body = ($pos !== false && $end !== false) ? substr($src, $pos, $end - $pos) : '';

cfb_check('check_flow 源码按 name 预建索引且不再逐站点 getMonthFlow',
	$body !== ''
	&& strpos($body, '$flow_by_name') !== false
	&& strpos($body, "apicall('flow', 'getListflow'") !== false
	&& strpos($body, "apicall('flow', 'getMonthFlow'") === false
	&& strpos($body, "apicall('flow', 'getListflow'") < strpos($body, '$flow_by_name'));

printf("\nPHP checkflow_batch_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
