<?php
/**
 * DNS 域名删除回滚与 named.conf/zone 顺序回归（可靠性 / 可用性）。
 *
 * 1) BindAPI::domainDel 原先先 unlink zone 再 writeDomainConfig()：配置写入失败时
 *    named.conf 仍引用已被删掉的 zone，reload 失败。现先写配置再删 zone。
 * 2) DomainAPI::domainDel 原先删库（域名+全部解析记录）后调用 bind；bind 失败
 *    （配置写不进去）时直接返回 false，域名与记录已从库消失且接口报失败。
 *    现删库两步同事务，并在 bind 失败时事务化恢复域名行（保留原 passwd 哈希）
 *    与原解析记录（保留原 id），最后尽力重写配置。
 */
class API {}
$GLOBALS['dd_log'] = array();
$GLOBALS['dd_bind_del'] = true;
$GLOBALS['dd_db_del'] = true;
$GLOBALS['dd_rec_del'] = true;
$GLOBALS['dd_old'] = array('name' => 'example.com', 'passwd' => 'hashvalue', 'salt' => 's1', 'status' => 1, 'max_record' => 50, 'server' => 'ns1');
$GLOBALS['dd_rows'] = array(
	array('id' => 11, 'domain' => 'example.com', 'name' => 'www', 'type' => 'A', 'value' => '192.0.2.1', 'view' => 'any', 'ttl' => 600),
	array('id' => 12, 'domain' => 'example.com', 'name' => '@', 'type' => 'MX', 'value' => 'mail.example.com', 'view' => 'any', 'ttl' => 600, 'prio' => 10),
);

function daocall($mod, $func, $args = array())
{
	$GLOBALS['dd_log'][] = 'dao:' . $mod . ':' . $func;

	switch ($func) {
		case 'getDomain':
			return $GLOBALS['dd_old'];

		case 'recordList':
			return $GLOBALS['dd_rows'];

		case 'domainDel':
			return $GLOBALS['dd_db_del'];

		case 'recordDel':
			return $GLOBALS['dd_rec_del'];

		case 'begin':
		case 'commit':
		case 'rollback':
		case 'domainRestore':
		case 'recordRestore':
			return true;
	}

	return false;
}

function apicall($mod, $func, $args = array())
{
	$GLOBALS['dd_log'][] = 'api:' . $mod . ':' . $func;

	if ($func === 'domainDel') {
		return $GLOBALS['dd_bind_del'];
	}

	return true;
}

$web = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp';
require_once $web . '/framework/api/domain.api.php';

$pass = 0;
$fail = 0;
function dd_check($label, $actual, $expected = true)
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

function dd_reset()
{
	$GLOBALS['dd_log'] = array();
	$GLOBALS['dd_bind_del'] = true;
	$GLOBALS['dd_db_del'] = true;
	$GLOBALS['dd_rec_del'] = true;
}

function dd_count($entry)
{
	$n = 0;
	foreach ($GLOBALS['dd_log'] as $v) {
		if ($v === $entry) {
			++$n;
		}
	}
	return $n;
}

function dd_index($entry)
{
	$i = array_search($entry, $GLOBALS['dd_log'], true);
	return $i === false ? -1 : $i;
}

$api = new DomainAPI();

/* 1. 成功路径：先取快照，再事务删库，再调用 bind */
dd_reset();
$ret = $api->domainDel('example.com');
dd_check('domainDel 成功返回 true', $ret === true);
dd_check('domainDel 快照读取先于删除',
	dd_index('dao:records:recordList') >= 0
	&& dd_index('dao:records:recordList') < dd_index('dao:records:recordDel'));
dd_check('domainDel 使用事务并提交', dd_count('dao:domains:begin') === 1 && dd_count('dao:domains:commit') === 1);
dd_check('domainDel 成功不恢复旧记录', dd_count('dao:domains:domainRestore') === 0 && dd_count('dao:records:recordRestore') === 0);

/* 2. bind 失败：恢复域名行与全部记录并重试写配置 */
dd_reset();
$GLOBALS['dd_bind_del'] = false;
$ret = $api->domainDel('example.com');
dd_check('bind domainDel 失败返回 false', $ret === false);
dd_check('bind 失败恢复域名行与两条记录',
	dd_count('dao:domains:domainRestore') === 1
	&& dd_count('dao:records:recordRestore') === 2);
dd_check('恢复阶段同样使用事务并提交',
	dd_count('dao:domains:begin') === 2 && dd_count('dao:domains:commit') === 2);
dd_check('bind 失败后尽力重写 named.conf',
	dd_count('api:bind:writeDomainConfig') === 1);

/* 3. 域名删库失败：回滚且不删记录、不触碰 bind */
dd_reset();
$GLOBALS['dd_db_del'] = false;
$ret = $api->domainDel('example.com');
dd_check('域名删库失败返回 false', $ret === false);
dd_check('域名删库失败回滚事务',
	dd_count('dao:domains:rollback') === 1 && dd_count('dao:domains:commit') === 0);
dd_check('域名删库失败不删记录也不调用 bind',
	dd_count('dao:records:recordDel') === 0 && dd_count('api:bind:domainDel') === 0);

/* 4. 记录删库失败：回滚且不触碰 bind */
dd_reset();
$GLOBALS['dd_rec_del'] = false;
$ret = $api->domainDel('example.com');
dd_check('记录删库失败返回 false 并回滚',
	$ret === false && dd_count('dao:domains:rollback') === 1 && dd_count('api:bind:domainDel') === 0);

/* 5. 静态接线：bind 先写配置后删 zone；DAO 原样恢复 passwd 哈希不二次 md5 */
$bind = (string) @file_get_contents($web . '/framework/api/bind.api.php');
$del = '';
$p = strpos($bind, 'public function domainDel(');
if ($p !== false) {
	$o = strpos($bind, '{', $p);
	$d = 0;
	for ($i = $o; $i < strlen($bind); ++$i) {
		if ($bind[$i] === '{') ++$d;
		else if ($bind[$i] === '}' && --$d === 0) { $del = substr($bind, $p, $i - $p + 1); break; }
	}
}
$wpos = strpos($del, '$this->writeDomainConfig()');
$upos = strpos($del, 'removeZoneDir(');
dd_check('bind.domainDel 先写 named.conf 再清理 zone 目录',
	$wpos !== false && $upos !== false && $wpos < $upos);

$dao = (string) @file_get_contents($web . '/framework/dao/domains.dao.php');
dd_check('DomainsDAO.domainRestore 原样写回 passwd 哈希（不二次 md5）',
	strpos($dao, 'public function domainRestore(') !== false
	&& strpos($dao, "'REPLACE INTO '") !== false
	&& strpos($dao, '$this->daddslashes(is_scalar($row[$f])') !== false);

printf("\nPHP domain_delete_rollback_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
