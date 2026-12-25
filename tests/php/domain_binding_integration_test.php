<?php
// Run all three POST actions against the installer schema, without network or disk I/O for writes.
$web = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp';
function load_lib($lib) {}
function load_conf($name) {}
function needRole($role) {}
function getRole($role) { return $role === 'vhost' ? 'shop' : ($role === 'admin' && $GLOBALS['admin']); }
function ep_request_str($key, $default = '', $source = null) {
	$source = $source ?? $_REQUEST;
	return isset($source[$key]) && is_scalar($source[$key]) ? trim((string) $source[$key]) : $default;
}
function ep_vhost_user($name) { return daocall('vhost', 'getVhost', array($name)); }
function ep_session_release_lock() { $GLOBALS['order'][] = 'unlock'; }
function checkIp($ip) { return filter_var($ip, FILTER_VALIDATE_IP) !== false; }
function checkDomain($name) {
	if (strncmp($name, '*.', 2) === 0) $name = substr($name, 2);
	return strpos($name, '.') !== false && filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
}
function notice_cdn_changed($name = null) { $GLOBALS['events'][] = 'cdn:' . ($name ?? getRole('vhost')); }
class Control {
	public function __construct() {}
	public function __destruct() {}
	public function require_post() { $GLOBALS['order'][] = 'post'; }
}
require $web . '/framework/lib/db.lib.php';
require $web . '/framework/lib/pathguard.php';
require $web . '/framework/lib/urlguard.php';
require $web . '/framework/dao.php';
require $web . '/framework/dao/vhostinfo.dao.php';
require $web . '/framework/api.php';
require $web . '/framework/api/vhost.api.php';
// Capture the exit value without replacing any controller methods.
class BindingResponse extends Exception {}
$path = $web . '/vhost/control/domain.ctl.php';
$source = str_replace(array('__FILE__', 'exit('), array(var_export($path, true), 'throw new BindingResponse('), file_get_contents($path));
eval('?>' . $source);
class BindingVhost extends VhostAPI {
	public function noticeChange($node = 'localhost', $name = null, $init = 0) {
		if ($GLOBALS['db']->inTransaction()) throw new LogicException('Reload preceded commit');
		$GLOBALS['events'][] = 'reload:' . $name;
		return false; // Missing daemon must not turn committed writes into failed requests.
	}
}
function daocall($module, $method, $args = array()) {
	global $db, $dao, $settings;
	if ($module === 'setting' && $method === 'get') return $settings[$args[0]] ?? false;
	if ($module === 'vhostinfo') return $dao->$method(...$args);
	if ($module === 'vhost' && $method === 'getVhost') {
		$q = $db->prepare('SELECT name, status, domain, cdn, subdir, subdir_flag, max_subdir, recordid FROM vhost WHERE name = ?');
		$q->execute(array($args[0]));
		return $q->fetch(PDO::FETCH_ASSOC);
	}
	throw new LogicException("Unexpected $module::$method");
}
function apicall($module, $method, $args = array()) {
	global $api, $events, $db;
	if (in_array("$module::$method", array('record::addDnsdunRecord', 'record::delDnsdunRecord', 'secpreset::refreshHostGuard', 'vhost::copyIndexForUser'), true)) {
		if ($db->inTransaction()) throw new LogicException('Side effect preceded commit');
		$events[] = $method . ':' . $args[0];
		return true;
	}
	if ($module === 'vhost') return $api->$method(...$args);
	throw new LogicException("Unexpected $module::$method");
}
function submitBinding($action, array $request) {
	global $events, $order;
	$events = $order = array();
	$_REQUEST = $request;
	try { (new DomainControl())->$action(); }
	catch (BindingResponse $response) {
		if ($order !== array('post', 'unlock')) throw new LogicException('Missing POST check or lock release');
		return $action === 'addBatch' ? json_decode($response->getMessage(), true) : $response->getMessage();
	}
	throw new LogicException('Missing response');
}
function saveBinding($domain, $subdir, $replace = 1, $proto = 'http') {
	return submitBinding('add', compact('domain', 'subdir', 'replace', 'proto'));
}
function bindingRows() {
	return $GLOBALS['db']->query('SELECT rowid, * FROM vhost_info ORDER BY rowid')->fetchAll(PDO::FETCH_ASSOC);
}
function verifyBinding($label, $value) {
	global $failed;
	if (!$value) ++$failed;
	echo ($value ? '[PASS] ' : '[FAIL] ') . $label . "\n";
}
function rejectedBinding($domain, $subdir, $replace = 1) {
	$before = bindingRows();
	return saveBinding($domain, $subdir, $replace) !== '成功' && !$GLOBALS['events'] && $before === bindingRows();
}
$failed = 0;
$admin = true;
$settings = array('domain_bind' => 1, 'vhost_domain' => '.Gift.Test.');
$reserv_domain = array('reserved.test');
$db = $dbs['vhs'] = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$schema = file_get_contents($web . '/admin/control/kangle.sql');
foreach (array('vhost', 'vhost_info') as $name) {
	if (!preg_match('/CREATE TABLE `' . $name . '`\s*\([^;]+\);/i', $schema, $sql)) throw new LogicException($name);
	$db->exec($sql[0]);
}
$db->exec("INSERT INTO vhost(name,uid,status,cdn,domain,recordid) VALUES ('shop','10',0,1,1,91), ('archive','11',1,1,3,0)");
$db->exec("INSERT INTO vhost_info(vhost,type,name,value,id) VALUES ('archive',0,'move.test','before',42), ('archive',5,'move.test','mime',43)");
$dao = new VhostinfoDAO();
$api = new BindingVhost();
$ip = '8.8.8.8';
$before = bindingRows();
foreach (array('0', '65536', '2e1', '10.5') as $badPort) {
	verifyBinding('invalid port: ' . $badPort, rejectedBinding('move.test', $ip . ':' . $badPort));
}
$result = submitBinding('addBatch', array('rows' => 'move.test ' . $ip, 'replace' => 1));
verifyBinding('batch never transfers another site', array_column($result['items'], 'ok') === array(false) && !$events && $before === bindingRows());
$db->exec("UPDATE vhost SET status=0 WHERE name='archive'");
verifyBinding('active owner stays in place', rejectedBinding('move.test', $ip));
$db->exec("UPDATE vhost SET status=1 WHERE name='archive'");
$db->exec("CREATE TRIGGER stop_write BEFORE UPDATE ON vhost_info BEGIN SELECT RAISE(ABORT,'expected test failure'); END");
verifyBinding('failed transfer preserves rows and emits no effects', rejectedBinding('move.test', $ip) && !$db->inTransaction());
$db->exec('DROP TRIGGER stop_write');
$before[0]['vhost'] = 'shop';
$before[0]['value'] = 'server://nodes=8.8.8.8:80:0:1';
verifyBinding('transfer keeps rowid, id and same-name MIME', saveBinding('move.test', $ip) === '成功' && bindingRows() === $before);
verifyBinding('both sites refreshed after commit', $events === array('reload:archive','reload:shop','refreshHostGuard:archive','cdn:archive','refreshHostGuard:shop','cdn:shop'));
verifyBinding('explicit overwrite required', rejectedBinding('move.test', $ip . ':8080', 0));
verifyBinding('quota limits new bindings only', rejectedBinding('second.test', $ip) && saveBinding('move.test', $ip . ':8080') === '成功' && $dao->getDomainCount('shop') == 1);
$db->exec("UPDATE vhost_info SET value=value||';move.test.crt|move.test.key' WHERE type=0");
$result = submitBinding('addBatch', array('rows' => array(array('domain'=>'MOVE.TEST','subdir'=>$ip,'proto'=>'https')), 'replace'=>1));
verifyBinding('batch edit at capacity preserves TLS', $result['items'][0]['ok'] && bindingRows()[0]['value'] === 'server://proto=https/nodes=8.8.8.8:443s:0:1;move.test.crt|move.test.key');
$db->exec("UPDATE vhost SET domain=-1 WHERE name='shop'");
$admin = false;
foreach (array('gift.test','other.gift.test','deep.shop.gift.test','reserved.test') as $name) {
	verifyBinding('protected name: ' . $name, rejectedBinding($name, $ip));
}
$result = submitBinding('addBatch', array('rows' => "notgift.test $ip\r\nreserved.test 9.9.9.9\ngift.test.example\nother.gift.test $ip\nlocal.test 127.0.0.1\nurl.test http://8.8.8.8\nshop.gift.test $ip\nnotgift.test 9.9.9.9", 'replace'=>0));
verifyBinding('partial import and exact gifted suffix', array_column($result['items'], 'ok') === array(true,false,true,false,false,false,true,false));
verifyBinding('inherit only last successful value', $dao->getInfo('shop', 0, 'gift.test.example')[0]['value'] === 'server://nodes=8.8.8.8:80:0:1');
verifyBinding('one DNS creation and one batch refresh', $events === array('addDnsdunRecord:shop','reload:shop','refreshHostGuard:shop','cdn:shop'));
verifyBinding('gift edit retains DNS', saveBinding('shop.gift.test', $ip . ':81') === '成功' && !in_array('addDnsdunRecord:shop', $events, true));
verifyBinding('unrelated suffix deletion keeps DNS', submitBinding('del', array('domain'=>'notgift.test')) === '成功' && !in_array('delDnsdunRecord:91', $events, true));
$db->exec("CREATE TRIGGER stop_delete BEFORE DELETE ON vhost_info BEGIN SELECT RAISE(IGNORE); END");
verifyBinding('failed delete keeps DNS', submitBinding('del', array('domain'=>'shop.gift.test')) !== '成功' && !$events);
$db->exec('DROP TRIGGER stop_delete');
verifyBinding('delete follows successful write', submitBinding('del', array('domain'=>'shop.gift.test')) === '成功' && $events === array('reload:shop','delDnsdunRecord:91','refreshHostGuard:shop','cdn:shop'));
verifyBinding('missing binding has no side effects', submitBinding('del', array('domain'=>'shop.gift.test')) !== '成功' && !$events);
$result = submitBinding('addBatch', array('rows'=>str_repeat("mass.test $ip\n", 201)));
verifyBinding('batch capped at 200', $result['code'] === 400 && !$events);
$db->exec("INSERT INTO vhost_info(vhost,type,name,value) VALUES ('archive',0,'*.archive.test','old')");
$result = submitBinding('addBatch', array('rows'=>"a.b.archive.test $ip\n*.net.test $ip\nnet.test $ip\n*.net.test $ip"));
verifyBinding('ancestor ownership and in-batch wildcard apex', array_column($result['items'], 'ok') === array(false,false,true,true));
$db->exec("DELETE FROM vhost_info WHERE vhost='shop'");
$db->exec("UPDATE vhost SET cdn=0,subdir_flag=1,max_subdir=1,domain=2 WHERE name='shop'");
verifyBinding('sole directory can be renamed at capacity', saveBinding('one.test','www') === '成功' && saveBinding('one.test','other') === '成功');
verifyBinding('shared directory still counted', saveBinding('two.test','other') === '成功' && rejectedBinding('one.test','third'));
verifyBinding('reusing directory at both limits', saveBinding('two.test','other') === '成功');
// Structured callers align the result with the input row, including malformed rows.
$invalid = array(null, array(), 'not a row', array('domain' => ''), array('domain' => array('bad')));
$snapshot = bindingRows();
$result = submitBinding('addBatch', array('rows' => $invalid));
verifyBinding('structured: every invalid row gets a result', $result['code'] === 200 && count($result['items']) === count($invalid));
verifyBinding('structured: no writes or reloads for invalid rows', !$events && $snapshot === bindingRows());
verifyBinding('structured: every error has a reason', array_column($result['items'], 'ok') === array_fill(0, 5, false)
    && array_column($result['items'], 'domain') === array_fill(0, 5, '')
    && count(array_filter(array_column($result['items'], 'msg'), function ($msg) { return is_string($msg) && trim($msg) !== ''; })) === 5);
$mixed = array(null, array('domain' => 'ONE.TEST', 'subdir' => 'other'), array(), array('domain' => 'two.test'));
$result = submitBinding('addBatch', array('rows' => $mixed, 'replace' => 1));
verifyBinding('structured: errors retain positions and do not discard last successful directory',
    array_column($result['items'], 'domain') === array('', 'one.test', '', 'two.test')
    && array_column($result['items'], 'ok') === array(false, true, false, true));
$db->exec("UPDATE vhost SET domain=0 WHERE name='shop'");
verifyBinding('disabled plan still forbids edits', rejectedBinding('one.test','other'));
echo "domain_binding_integration_test: FAIL=$failed\n";
exit($failed === 0 ? 0 : 1);
