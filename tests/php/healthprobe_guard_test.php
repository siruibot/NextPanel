<?php
/**
 * 健康探测执行边界与运行锁回归（安全 / 可靠性 / 可用性）。
 *
 * 1) probePing 原先允许 host 以 '-' 开头（正则含 '-' 且未查首字符）：即使
 *    escapeshellarg 包成单参数，ping 的 getopt 仍会把它当选项解析（如 -f）。
 *    现 normalize 与 probePing/probeTcp/probeHttp 执行边界统一拒绝 '-' 开头与
 *    非法字符 host。
 * 2) probeHttp 原先只检查长度：历史数据/直接改库中的换行/空白 URL、file://、
 *    ftp:// 等显式非 http(s) 协议、空主机 URL 会直接进入 curl/fopen。现执行前
 *    拒绝控制字符/空白，显式 scheme 仅允许 http/https，且必须带主机。
 * 3) run() 原在多个分支手动 flock 解锁，改为 try/finally 统一释放（提前返回/
 *    单目标异常均不会漏放锁）。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$src = (string) @file_get_contents($root . '/data/kangle/nodewww/webftp/framework/api/healthprobe.api.php');

if (!function_exists('setLastError')) {
	function setLastError($msg)
	{
		$GLOBALS['hp_last_error'] = strval($msg);
	}
}

$GLOBALS['hp_last_error'] = '';
$GLOBALS['hp_enabled_setting'] = null;
$GLOBALS['hp_targets'] = array();
$GLOBALS['hp_dao_calls'] = array();

if (!function_exists('daocall')) {
	function daocall($mod, $func, $args = array())
	{
		$GLOBALS['hp_dao_calls'][] = $mod . ':' . $func;

		if ($mod === 'healthnode' && $func === 'listEnabled') {
			return $GLOBALS['hp_targets'];
		}
		if ($mod === 'setting' && $func === 'get') {
			return $GLOBALS['hp_enabled_setting'];
		}

		return true;
	}
}

function hp_extract($src, $needle)
{
	$start = strpos($src, $needle);

	if ($start === false) {
		return '';
	}

	$open = strpos($src, '{', $start);
	$depth = 0;
	$len = strlen($src);

	for ($i = $open; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		elseif ($src[$i] === '}') {
			--$depth;

			if ($depth === 0) {
				return substr($src, $start, $i - $start + 1);
			}
		}
	}

	return '';
}

$pass = 0;
$fail = 0;
function hp_check($label, $actual, $expected = true)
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

function hp_cleanup($dir)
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
				hp_cleanup($p);
			}
		}

		closedir($dh);
	}

	@rmdir($dir);
}

$tmp = sys_get_temp_dir() . '/ep_hpguard_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp . '/log', 0700, true);
$lock_file = $tmp . '/log/healthprobe.lock';

$methods = '';
$wanted = array('run', 'acquireRunLock', 'enabled', 'probeHttp', 'probePing', 'probeTcp', 'normalize', 'targetHost', 'targetPort', 'bracketedHost');

foreach ($wanted as $name) {
	$body = hp_extract($src, 'function ' . $name . '(');

	if ($body === '') {
		hp_check('提取方法 ' . $name, false);
		continue;
	}

	$body = preg_replace('/private\s+function/', 'public function', $body, 1);
	$methods .= $body . "\n";
}

$class_code = 'class HPGuardProbe {' . "\n"
	. 'const LOCK_FILE = ' . var_export($lock_file, true) . ';' . "\n"
	. 'const TYPES = array("tcp", "http", "ping");' . "\n"
	. 'const DEFAULT_TIMEOUT = 3; const MAX_TIMEOUT = 15;' . "\n"
	. 'const DEFAULT_CYCLE = 1; const MAX_CYCLE = 10; const MAX_EVENT_KEEP = 5000;' . "\n"
	. 'public $check_calls = 0; public $apply_calls = 0; public $apply_throw = false;' . "\n"
	. 'public function checkTarget($t) {' . "\n"
	. '  ++$this->check_calls;' . "\n"
	. '  if (!empty($t["throw"])) { throw new RuntimeException("probe boom"); }' . "\n"
	. '  return array("ok" => !empty($t["ok"]), "latency" => 1, "reason" => "mock");' . "\n"
	. '}' . "\n"
	. 'public function applyResult($t, $result) {' . "\n"
	. '  ++$this->apply_calls;' . "\n"
	. '  if ($this->apply_throw) { throw new RuntimeException("apply boom"); }' . "\n"
	. '  return !empty($t["flip"]);' . "\n"
	. '}' . "\n"
	. $methods
	. '}';

eval($class_code);
$probe = new HPGuardProbe();

function hp_lock_released($lock_file)
{
	$fp = @fopen($lock_file, 'c');

	if ($fp === false) {
		return false;
	}

	$got = @flock($fp, LOCK_EX | LOCK_NB);

	if ($got) {
		@flock($fp, LOCK_UN);
	}

	@fclose($fp);
	return $got;
}

/* 1. run(): 关闭/无目标分支均释放在 finally 中 */
$GLOBALS['hp_enabled_setting'] = '0';
$GLOBALS['hp_targets'] = array(array('name' => 'a'));
hp_check('enabled=0 时 run 返回 disabled', $probe->run() === 'disabled');
hp_check('disabled 提前返回后运行锁已释放', hp_lock_released($lock_file));

$GLOBALS['hp_enabled_setting'] = null;
$GLOBALS['hp_targets'] = array();
hp_check('无目标时 run 返回 no target', $probe->run() === 'no target');
hp_check('no target 提前返回后运行锁已释放', hp_lock_released($lock_file));

/* 2. 正常一轮：单目标探测异常被捕获计入 errors，其余继续，锁释放 */
$GLOBALS['hp_targets'] = array(
	array('name' => 'ok1', 'ok' => true, 'flip' => true),
	array('name' => 'boom1', 'throw' => true),
	array('name' => 'down1', 'ok' => false, 'flip' => false),
);
$ret = $probe->run();
hp_check('一轮探测汇总 checked/up/down/events/errors',
	is_array($ret) && $ret['checked'] === 3 && $ret['up'] === 1 && $ret['down'] === 2
	&& $ret['events'] === 1 && $ret['errors'] === 1);
hp_check('正常轮次结束后运行锁已释放', hp_lock_released($lock_file));

/* 3. applyResult 抛异常也被捕获，不中断整轮且释放锁 */
$probe->apply_throw = true;
$GLOBALS['hp_targets'] = array(array('name' => 'a', 'ok' => true, 'flip' => true));
$ret2 = $probe->run();
$probe->apply_throw = false;
hp_check('applyResult 异常被捕获计入 errors',
	is_array($ret2) && $ret2['checked'] === 1 && $ret2['errors'] === 1);
hp_check('applyResult 异常后运行锁已释放', hp_lock_released($lock_file));

/* 4. probeHttp 执行边界：拒绝控制字符/空白/非 http(s)/空主机/超长，不发请求 */
$bad_urls = array(
	"http://example.com/a\nb",
	"http://example.com/a\rb",
	'http://example.com/a b',
	'http://',
	'file:///etc/passwd',
	'ftp://example.com/x',
	'php://filter/resource=/etc/passwd',
	'http://example.com/' . str_repeat('a', 600),
);

$all_bad = true;

foreach ($bad_urls as $u) {
	$r = $probe->probeHttp(array('url' => $u), 1);

	if (!empty($r['ok']) || stripos(isset($r['reason']) ? $r['reason'] : '', 'invalid') === false) {
		$all_bad = false;
	}
}

hp_check('probeHttp 拒绝非法 URL 且不发起请求', $all_bad);

$r_host1 = $probe->probeHttp(array('url' => '', 'host' => '-f', 'port' => 80), 1);
$r_host2 = $probe->probeHttp(array('url' => '', 'host' => 'bad host', 'port' => 80), 1);
hp_check('probeHttp 拒绝 - 开头/含空白 host',
	empty($r_host1['ok']) && isset($r_host1['reason']) && $r_host1['reason'] === 'invalid host'
	&& empty($r_host2['ok']) && isset($r_host2['reason']) && $r_host2['reason'] === 'invalid host');

/* 5. probePing / probeTcp 拒绝选项注入 host 与非法字符，不执行外部命令/连接 */
$rp1 = $probe->probePing(array('host' => '-f'), 1);
$rp2 = $probe->probePing(array('host' => 'example.com;id'), 1);
$rp3 = $probe->probePing(array('host' => 'bad host'), 1);
hp_check('probePing 拒绝 - 开头/元字符/空白 host',
	empty($rp1['ok']) && $rp1['reason'] === 'invalid host chars'
	&& empty($rp2['ok']) && $rp2['reason'] === 'invalid host chars'
	&& empty($rp3['ok']) && $rp3['reason'] === 'invalid host chars');

$rt1 = $probe->probeTcp(array('host' => '-f', 'port' => 80), 1);
$rt2 = $probe->probeTcp(array('host' => 'bad host', 'port' => 80), 1);
hp_check('probeTcp 拒绝 - 开头/含空白 host',
	empty($rt1['ok']) && $rt1['reason'] === 'invalid host'
	&& empty($rt2['ok']) && $rt2['reason'] === 'invalid host');

/* 6. normalize：合法 URL/host 通过；危险 URL/host 被入库边界拒绝 */
$base = array('name' => 'svc-1', 'type' => 'http', 'url' => 'https://example.com/health', 'host' => '', 'port' => 443, 'cycle' => 2, 'timeout' => 3);

$ok = $probe->normalize($base);
hp_check('normalize 接受合法 https URL', is_array($ok) && $ok['url'] === 'https://example.com/health');

$ok2 = $probe->normalize(array_merge($base, array('url' => 'example.com/health')));
hp_check('normalize 接受无 scheme 的主机路径形式', is_array($ok2) && $ok2['url'] === 'example.com/health');

$ok3 = $probe->normalize(array('name' => 'tcp6', 'type' => 'tcp', 'host' => '::1', 'port' => 80, 'url' => ''));
hp_check('normalize 接受 IPv6 字面量 host', is_array($ok3) && $ok3['host'] === '::1');

$bad_norms = array(
	array_merge($base, array('url' => 'file:///etc/passwd')),
	array_merge($base, array('url' => 'ftp://example.com/x')),
	array_merge($base, array('url' => "https://example.com/a\nb")),
	array_merge($base, array('url' => 'https://example.com/a b')),
	array_merge($base, array('url' => 'http://')),
	array('name' => 'tcp1', 'type' => 'tcp', 'host' => '-f', 'port' => 80, 'url' => ''),
	array('name' => 'tcp2', 'type' => 'tcp', 'host' => 'bad host', 'port' => 80, 'url' => ''),
);

$rejected = true;

foreach ($bad_norms as $case) {
	$GLOBALS['hp_last_error'] = '';

	if ($probe->normalize($case) !== false) {
		$rejected = false;
	}
}

hp_check('normalize 拒绝非 http(s)/含空白/空主机 URL 与非法 host', $rejected);

hp_cleanup($tmp);

printf("\nPHP healthprobe_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
