<?php
/**
 * 第 119 轮：通知 API/DAO 脏渠道行与数组配置守卫、渠道选择过滤与
 * notify_channel.ensureTable() 单次只读预检低负载回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t119_check($label, $actual, $expected = true)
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

$GLOBALS['t119_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t119_warnings'][] = $errstr;
	return true;
});

function t119_reset_warnings()
{
	$GLOBALS['t119_warnings'] = array();
}

function t119_no_warnings()
{
	return count($GLOBALS['t119_warnings']) === 0;
}

if (!function_exists('ep_brand')) {
	function ep_brand()
	{
		return 'NextPanel';
	}
}

if (!function_exists('ep_brand_full')) {
	function ep_brand_full()
	{
		return 'NextPanel Admin';
	}
}

if (!function_exists('load_lib')) {
	function load_lib($name)
	{
	}
}

if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$GLOBALS['t119_dao_calls'][] = array($module, $method, $args);
		$key = $module . '::' . $method;

		if (isset($GLOBALS['t119_dao']) && array_key_exists($key, $GLOBALS['t119_dao'])) {
			return $GLOBALS['t119_dao'][$key];
		}

		return false;
	}
}

if (!defined('DBPRE')) {
	define('DBPRE', '');
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/notify.api.php';
require_once $web . '/framework/dao.php';
require_once $web . '/framework/dao/notifychannel.dao.php';

/* ── 1. NotifyAPI::validate 数组类型/数组配置守卫 ─────────────────── */
$api = new NotifyAPI();
$GLOBALS['t119_dao'] = array();
$GLOBALS['t119_dao_calls'] = array();

t119_reset_warnings();
$r = $api->validate(array('x'), array());
t119_check('validate 非标量 type 安全拒绝且无数组转字符串告警',
	is_array($r) && empty($r['ok']) && $r['msg'] === '不支持的渠道类型' && t119_no_warnings());

$r = $api->validate('smtp', array(
	'host' => array('bad'), 'port' => array('p'), 'secure' => array('s'),
	'from' => array('f'), 'to' => array('t'), 'user' => array('u'),
	'pass' => array('p'), 'from_name' => array('n'), 'timeout' => array('t'),
));
t119_check('validate smtp 数组配置字段统一降级且无告警',
	is_array($r) && empty($r['ok']) && t119_no_warnings());

$r = $api->validate('telegram', array(
	'token' => array('bad'), 'chat_id' => array('c'), 'api_base' => array('b'),
	'parse_mode' => array('m'), 'thread_id' => array('i'), 'timeout' => array('t'),
));
t119_check('validate telegram 数组配置字段统一降级且无告警',
	is_array($r) && empty($r['ok']) && t119_no_warnings());

$r = $api->validate('webhook', array(
	'url' => array('u'), 'method' => array('m'), 'body_type' => array('b'),
	'body_template' => array('t'), 'headers' => array('X-A' => array('v')),
	'sign_key' => array('s'), 'timeout' => array('t'),
));
t119_check('validate webhook 数组配置字段统一降级且无告警',
	is_array($r) && empty($r['ok']) && t119_no_warnings());

t119_reset_warnings();
$r = $api->validate('webhook', array(
	'url' => 'https://example.com/hook',
	'headers' => array('X-Test' => '1'),
	'body_template' => '{"m":"{content_json}"}',
));
t119_check('validate 保留已规范化数组 headers 幂等',
	is_array($r) && !empty($r['ok']) && isset($r['cfg']['headers'])
	&& $r['cfg']['headers'] === array('X-Test' => '1') && t119_no_warnings());

t119_reset_warnings();
$ps = $api->secretKeys(array('x'));
t119_check('secretKeys 非标量 type 返回空数组且无告警',
	$ps === array() && t119_no_warnings());
t119_check('secretKeys 正常类型保持', $api->secretKeys('smtp') === array('pass'));

t119_reset_warnings();
t119_check('decodeConfig 数组 config 字段安全返回空数组',
	$api->decodeConfig(array('config' => array('bad'))) === array() && t119_no_warnings());
t119_check('decodeConfig 合法 JSON 保持解析',
	$api->decodeConfig(array('config' => '{"a":"b"}')) === array('a' => 'b'));

/* ── 2. 渠道选择/发送脏行守卫 ─────────────────────────────────────── */
$GLOBALS['t119_dao'] = array(
	'notifychannel::ensureTable' => true,
	'notifychannel::getEnabled' => array(
		'dirty-row',
		array(
			'id' => array('bad'), 'name' => array('n'), 'type' => 'bogus',
			'enabled' => 1, 'config' => array('bad'),
		),
		array(
			'id' => 5, 'name' => 'off', 'type' => 'webhook',
			'enabled' => '0', 'config' => '{"url":"https://example.com/hook"}',
		),
	),
	'notifychannel::markResult' => true,
);
$GLOBALS['t119_dao_calls'] = array();
t119_reset_warnings();
$res = $api->send('T', 'X', 'not-array');
$results = isset($res['results']) && is_array($res['results']) ? $res['results'] : array();
t119_check('send 非数组 opts 安全归一，跳过非数组脏行并正确处理非法/停用渠道',
	is_array($res) && $res['success'] === false
	&& $res['count'] === 2 && $res['sent'] === 0 && $res['failed'] === 2
	&& isset($results[0], $results[1])
	&& $results[0]['status'] === 'failed'
	&& $results[1]['status'] === 'skipped'
	&& t119_no_warnings());

$GLOBALS['t119_dao'] = array(
	'notifychannel::ensureTable' => true,
	'notifychannel::get' => 'dirty-string',
);
t119_reset_warnings();
$res2 = $api->send('T', 'X', array('channel_id' => 5));
t119_check('send 指定 channel_id 遇到非数组行按无匹配处理且无告警',
	is_array($res2) && empty($res2['success']) && isset($res2['error'])
	&& $res2['error'] === 'no channel matched' && t119_no_warnings());

$GLOBALS['t119_dao'] = array(
	'notifychannel::ensureTable' => true,
	'notifychannel::get' => array(
		'name' => array('n'), 'type' => array('t'),
		'enabled' => array('e'), 'config' => array('c'),
	),
	'notifychannel::markResult' => true,
);
t119_reset_warnings();
$one = $api->testSend(5);
t119_check('testSend 脏渠道字段数组安全失败且无告警',
	is_array($one) && empty($one['success']) && isset($one['msg'])
	&& strpos($one['msg'], '发送失败') !== false && t119_no_warnings());

$GLOBALS['t119_dao'] = array(
	'notifychannel::get' => 'dirty-string',
);
t119_reset_warnings();
$one2 = $api->testSend(9);
t119_check('testSend 非数组渠道行返回明确不存在且无告警',
	is_array($one2) && empty($one2['success'])
	&& isset($one2['error']) && strpos($one2['error'], '渠道不存在') !== false
	&& t119_no_warnings());

$mSend = new ReflectionMethod($api, 'sendChannel');

if (PHP_VERSION_ID < 80100) {
	$mSend->setAccessible(true);
}

t119_reset_warnings();
$one3 = $mSend->invoke($api, 'dirty-channel', 'T', 'X');
t119_check('sendChannel 非数组渠道直接返回渠道数据异常且无告警',
	is_array($one3) && empty($one3['success'])
	&& isset($one3['error']) && $one3['error'] === '渠道数据异常'
	&& t119_no_warnings());

/* ── 3. NotifychannelDAO 脏入参守卫与 ensureTable 预检 ────────────── */
class T119Stmt
{
	public function execute($wanted = null)
	{
		$GLOBALS['t119_wanted'] = $wanted;
		return true;
	}

	public function fetchAll($mode = null, $col = 0)
	{
		return isset($GLOBALS['t119_found']) ? $GLOBALS['t119_found'] : array();
	}
}

class T119Pdo
{
	public $prepared = 0;

	public function prepare($sql)
	{
		++$this->prepared;
		return new T119Stmt();
	}

	public function lastInsertId()
	{
		return 7;
	}
}

class T119NotifyDaoProbe extends NotifychannelDAO
{
	public $inserted = null;
	public $updated = null;
	public $exec_calls = array();
	public $exec_return = 0;
	public $pdoStub = null;

	protected function connect()
	{
		if ($this->pdoStub !== null) {
			return $this->pdoStub;
		}

		return parent::connect();
	}

	public function insert($arr, $cmd = 'INSERT')
	{
		$this->inserted = $arr;
		return true;
	}

	public function update($arr, $where)
	{
		$this->updated = $arr;
		return true;
	}

	protected function executex($sql, $type = 'result')
	{
		$this->exec_calls[] = $sql;
		return $this->exec_return;
	}
}

$dao = new T119NotifyDaoProbe();
$fakePdo = new T119Pdo();
$dao->pdoStub = $fakePdo;
$GLOBALS['t119_found'] = array('notify_channel', 'idx_notify_channel_name', 'idx_notify_channel_enabled');
$GLOBALS['t119_wanted'] = array();
t119_reset_warnings();
$ok = $dao->ensureTable();
t119_check('ensureTable 表与索引齐全时仅 1 次只读预检，不执行 DDL',
	$ok === true && $fakePdo->prepared === 1 && count($dao->exec_calls) === 0
	&& is_array($GLOBALS['t119_wanted']) && count($GLOBALS['t119_wanted']) === 3
	&& t119_no_warnings());

t119_reset_warnings();
t119_check('NotifychannelDAO::add 非数组入参安全返回 false 且无告警',
	$dao->add('not-array') === false && t119_no_warnings());

$dao->inserted = null;
t119_reset_warnings();
$newId = $dao->add(array('name' => 'ch', 'createtime' => array('bad')));
t119_check('NotifychannelDAO::add 数组 createtime 归一为当前时间且无告警',
	$newId === 7 && is_array($dao->inserted)
	&& isset($dao->inserted['createtime']) && is_int($dao->inserted['createtime'])
	&& $dao->inserted['createtime'] > 0 && t119_no_warnings());

$dao->updated = null;
t119_reset_warnings();
t119_check('updateChannel 非数组入参安全返回 false 且无告警',
	$dao->updateChannel(1, 'bad') === false && t119_no_warnings());

$dao->updated = null;
$okUp = $dao->updateChannel(1, array('name' => 'x'));
t119_check('updateChannel 正常数组继续写入', $okUp === true && is_array($dao->updated)
	&& $dao->updated['name'] === 'x' && t119_no_warnings());

$dao->updated = null;
t119_reset_warnings();
$okMark = $dao->markResult(1, 2, array('bad'));
t119_check('markResult 数组错误文本归为空串且无告警',
	$okMark === true && is_array($dao->updated)
	&& $dao->updated['last_status'] === 2 && $dao->updated['last_error'] === ''
	&& t119_no_warnings());

$dao->updated = null;
$okMark2 = $dao->markResult(1, 1, 'oops');
t119_check('markResult 正常字符串错误文本保留',
	$okMark2 === true && is_array($dao->updated) && $dao->updated['last_error'] === 'oops');

$dao->exec_return = false;
t119_reset_warnings();
t119_check('getCount 查询失败返回 0 且无告警', $dao->getCount() === 0 && t119_no_warnings());
$dao->exec_return = array('no_c');
t119_check('getCount 缺 count 字段返回 0 且无告警', $dao->getCount() === 0 && t119_no_warnings());
$dao->exec_return = array('c' => '12');
t119_check('getCount 正常返回计数值', $dao->getCount() === 12 && t119_no_warnings());

restore_error_handler();
printf("\nPHP notify_dirty_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
