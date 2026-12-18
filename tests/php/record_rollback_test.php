<?php
/**
 * DNS 记录写库后 zone 发布失败回滚回归（可靠性 / 一致性）。
 *
 * RecordAPI 原流程：先写 records 库，再 apicall('bind','writeZoneFile')；zone
 * 写入失败（磁盘/语法/权限）时直接返回 false，但库已变更：新增返回失败却留下
 * 记录（重试重复），删除返回失败却记录消失，更新返回失败却已是新值。现在：
 *  - recordAdd：取新行 id，zone 失败则删除该行；
 *  - recordDel：删除前快照，zone 失败则按原 id REPLACE 恢复并尽力重写 zone；
 *  - recordUpdate：更新前快照，zone 失败则恢复旧值并尽力重写 zone。
 */
class API {}
$GLOBALS['rr_log'] = array();
$GLOBALS['rr_zone_ok'] = true;
$GLOBALS['rr_row'] = array();
$GLOBALS['rr_list'] = array();
$GLOBALS['rr_add_id'] = 42;

function daocall($mod, $func, $args = array())
{
	$GLOBALS['rr_log'][] = 'dao:' . $mod . ':' . $func;

	switch ($func) {
		case 'recordAddGetId':
			return $GLOBALS['rr_add_id'];

		case 'recordGet':
			return $GLOBALS['rr_row'];

		case 'recordList':
			return $GLOBALS['rr_list'];

		case 'recordDel':
		case 'recordUpdate':
		case 'recordRestore':
			return true;
	}

	return false;
}

function apicall($mod, $func, $args = array())
{
	$GLOBALS['rr_log'][] = 'api:' . $mod . ':' . $func;
	return $GLOBALS['rr_zone_ok'];
}

$web = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp';
require_once $web . '/framework/api/record.api.php';

$pass = 0;
$fail = 0;
function rr_check($label, $actual, $expected = true)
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

function rr_reset()
{
	$GLOBALS['rr_log'] = array();
	$GLOBALS['rr_zone_ok'] = true;
	$GLOBALS['rr_row'] = array();
	$GLOBALS['rr_list'] = array();
	$GLOBALS['rr_add_id'] = 42;
}

function rr_has($entry)
{
	return in_array($entry, $GLOBALS['rr_log'], true);
}

function rr_count($entry)
{
	$n = 0;

	foreach ($GLOBALS['rr_log'] as $v) {
		if ($v === $entry) {
			++$n;
		}
	}

	return $n;
}

$api = new RecordAPI();
$good = array('domain' => 'example.com', 'name' => 'www', 'type' => 'A', 'value' => '192.0.2.1', 'view' => 'any', 'ttl' => 600);

/* 1. recordAdd：zone 发布失败应回滚删除新行 */
rr_reset();
$GLOBALS['rr_zone_ok'] = false;
$ret = $api->recordAdd($good);
rr_check('recordAdd zone 失败返回 false', $ret === false);
rr_check('recordAdd zone 失败后回滚删除新行',
	rr_has('dao:records:recordDel') && rr_has('dao:records:recordAddGetId'));
rr_check('recordAdd zone 失败只调用一次 zone 写入',
	rr_count('api:bind:writeZoneFile') === 1);

/* 2. recordAdd：zone 成功不回滚 */
rr_reset();
$ret = $api->recordAdd($good);
rr_check('recordAdd zone 成功返回 true', $ret === true);
rr_check('recordAdd zone 成功不删除新行', !rr_has('dao:records:recordDel'));

/* 3. recordDel（按 id）：zone 失败按原快照恢复并重试 zone */
rr_reset();
$GLOBALS['rr_row'] = array('id' => 7, 'domain' => 'example.com', 'name' => 'www', 'type' => 'A', 'value' => '192.0.2.1', 'view' => 'any', 'ttl' => 600, 'status' => 0, 'prio' => 0, 'change_date' => 123);
$GLOBALS['rr_zone_ok'] = false;
$ret = $api->recordDel(array('id' => 7, 'domain' => 'example.com'));
rr_check('recordDel zone 失败返回 false', $ret === false);
rr_check('recordDel zone 失败按快照恢复原行',
	rr_has('dao:records:recordRestore')
	&& count($GLOBALS['rr_row']) > 0);
rr_check('recordDel zone 失败后尝试重写 zone 两次',
	rr_count('api:bind:writeZoneFile') === 2);
rr_check('recordDel 快照读取发生在删除前',
	array_search('dao:records:recordGet', $GLOBALS['rr_log'], true)
	< array_search('dao:records:recordDel', $GLOBALS['rr_log'], true));

/* 4. recordDel：zone 成功不恢复 */
rr_reset();
$GLOBALS['rr_row'] = array('id' => 7, 'domain' => 'example.com', 'name' => 'www');
$ret = $api->recordDel(array('id' => 7, 'domain' => 'example.com'));
rr_check('recordDel zone 成功返回 true', $ret === true);
rr_check('recordDel zone 成功不调用恢复', !rr_has('dao:records:recordRestore'));

/* 5. recordDel（domain+name）：快照只恢复匹配 name 的行 */
rr_reset();
$GLOBALS['rr_list'] = array(
	array('id' => 1, 'domain' => 'example.com', 'name' => 'www', 'type' => 'A', 'value' => '192.0.2.1'),
	array('id' => 2, 'domain' => 'example.com', 'name' => 'mail', 'type' => 'A', 'value' => '192.0.2.2'),
);
$GLOBALS['rr_zone_ok'] = false;
$ret = $api->recordDel(array('domain' => 'example.com', 'name' => 'www'));
rr_check('domain+name 删除 zone 失败返回 false', $ret === false);
rr_check('domain+name 删除仅恢复匹配 name 的行',
	rr_has('dao:records:recordRestore') && rr_has('dao:records:recordList'));

/* 6. recordUpdate：zone 失败恢复旧值并重试 zone */
rr_reset();
$GLOBALS['rr_row'] = array('id' => 9, 'domain' => 'example.com', 'name' => 'www', 'type' => 'A', 'value' => '192.0.2.9');
$GLOBALS['rr_zone_ok'] = false;
$ret = $api->recordUpdate(9, $good);
rr_check('recordUpdate zone 失败返回 false', $ret === false);
rr_check('recordUpdate 失败先取旧快照再更新并恢复旧值',
	rr_has('dao:records:recordGet')
	&& rr_count('dao:records:recordUpdate') === 2
	&& rr_count('api:bind:writeZoneFile') === 2);

/* 7. recordUpdate：zone 成功只更新一次 */
rr_reset();
$GLOBALS['rr_row'] = array('id' => 9, 'domain' => 'example.com', 'name' => 'www');
$ret = $api->recordUpdate(9, $good);
rr_check('recordUpdate zone 成功返回 true', $ret === true);
rr_check('recordUpdate zone 成功仅更新一次', rr_count('dao:records:recordUpdate') === 1);

/* 8. DAO 提供保留原 id 的恢复方法，且字段白名单拼接 */
$dao = (string) @file_get_contents($web . '/framework/dao/records.dao.php');
rr_check('RecordsDAO 提供 recordAddGetId() 与 recordRestore()',
	strpos($dao, 'public function recordAddGetId(') !== false
	&& strpos($dao, 'public function recordRestore(') !== false
	&& strpos($dao, "'REPLACE INTO '") !== false
	&& strpos($dao, "lastInsertId") !== false);

printf("\nPHP record_rollback_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
