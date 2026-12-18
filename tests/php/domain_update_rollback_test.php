<?php
/**
 * DNS 域名更新 zone 失败回滚与入口校验回归（可靠性 / 安全）。
 *
 * DomainAPI::domainUpdate 原先写库成功后调用 writeZoneFile，zone 重写失败直接
 * 返回 false，但库中 status/max_record/passwd/server 已经变成新值（接口报失败
 * 实际已生效）。现更新前取旧行快照，zone 失败按旧行恢复并尽力重写 zone。
 * 同时：更新数组中的主键 name 被剔除（防止改名后按旧 name 写 zone 错位）；
 * changePasswd 校验域名白名单与标量口令；非数组更新直接拒绝。
 */
class API {}
$GLOBALS['du_log'] = array();
$GLOBALS['du_zone_ok'] = true;
$GLOBALS['du_update_ok'] = true;
$GLOBALS['du_old'] = array('name' => 'example.com', 'passwd' => 'oldhash', 'salt' => 's1', 'status' => 1, 'max_record' => 20, 'server' => 'ns1');
$GLOBALS['du_update_args'] = null;

function daocall($mod, $func, $args = array())
{
	$GLOBALS['du_log'][] = 'dao:' . $mod . ':' . $func;

	switch ($func) {
		case 'getDomain':
			return $GLOBALS['du_old'];

		case 'domainUpdate':
			$GLOBALS['du_update_args'] = $args;
			return $GLOBALS['du_update_ok'];

		case 'domainRestore':
			return true;
	}

	return false;
}

function apicall($mod, $func, $args = array())
{
	$GLOBALS['du_log'][] = 'api:' . $mod . ':' . $func;
	return $GLOBALS['du_zone_ok'];
}

$web = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp';
require_once $web . '/framework/api/domain.api.php';

$pass = 0;
$fail = 0;
function du_check($label, $actual, $expected = true)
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

function du_reset()
{
	$GLOBALS['du_log'] = array();
	$GLOBALS['du_zone_ok'] = true;
	$GLOBALS['du_update_ok'] = true;
	$GLOBALS['du_update_args'] = null;
}

function du_count($entry)
{
	$n = 0;
	foreach ($GLOBALS['du_log'] as $v) {
		if ($v === $entry) {
			++$n;
		}
	}
	return $n;
}

$api = new DomainAPI();

/* 1. 成功路径 + 剔除 name 主键 */
du_reset();
$ret = $api->domainUpdate('example.com', array('name' => 'evil.com', 'status' => 0, 'max_record' => '99'));
du_check('domainUpdate 成功返回 true', $ret === true);
du_check('更新数组中的 name 主键被剔除',
	is_array($GLOBALS['du_update_args'])
	&& !array_key_exists('name', $GLOBALS['du_update_args'][1])
	&& $GLOBALS['du_update_args'][1]['max_record'] === '99');
du_check('成功路径不恢复旧行', du_count('dao:domains:domainRestore') === 0);

/* 2. zone 失败：恢复旧行并重试 zone */
du_reset();
$GLOBALS['du_zone_ok'] = false;
$ret = $api->domainUpdate('example.com', array('status' => 0));
du_check('zone 失败返回 false', $ret === false);
du_check('zone 失败恢复更新前域名行', du_count('dao:domains:domainRestore') === 1);
du_check('zone 失败后尽力重写 zone 两次', du_count('api:bind:writeZoneFile') === 2);
du_check('失败路径先更新后恢复',
	array_search('dao:domains:domainUpdate', $GLOBALS['du_log'], true)
	< array_search('dao:domains:domainRestore', $GLOBALS['du_log'], true));

/* 3. 写库失败：不改数据库、不写 zone、不恢复 */
du_reset();
$GLOBALS['du_update_ok'] = false;
$ret = $api->domainUpdate('example.com', array('status' => 0));
du_check('写库失败返回 false 且不写 zone/不恢复',
	$ret === false && du_count('api:bind:writeZoneFile') === 0 && du_count('dao:domains:domainRestore') === 0);

/* 4. 入口校验：非法域名/非数组更新/数组口令 */
du_reset();
du_check('非法域名更新被拒', $api->domainUpdate('../evil', array('status' => 0)) === false);
du_check('非数组更新被拒', $api->domainUpdate('example.com', 'status=0') === false);
du_check('非法域名改密被拒', $api->changePasswd('../evil', 'newpass') === false);
du_check('数组口令改密被拒', $api->changePasswd('example.com', array('x')) === false);

/* 5. changePasswd 正常路径 */
du_reset();
$ret = $api->changePasswd('example.com', 'newpass');
du_check('changePasswd 正常返回 true 且写 passwd',
	$ret === true && is_array($GLOBALS['du_update_args']) && $GLOBALS['du_update_args'][1]['passwd'] === 'newpass');

printf("\nPHP domain_update_rollback_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
