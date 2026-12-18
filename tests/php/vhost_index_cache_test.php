<?php
/**
 * 用户首页 kangle 信息 / 子模板列表会话缓存回归（低负载 / 高可用 / 流畅性）。
 *
 * vhost/control/index.ctl.php::main() 每次刷新都串行调用 core.whm info 与
 * core.whm list_tvh（本机 HTTP 往返，后者 5s 超时）以及 get_quota。现：
 *   - kangleInfoCached() 60 秒会话缓存版本信息，WHM 失败时回退旧值并约 10s
 *     后再试；
 *   - subTempleteListCached() 按「节点:主模板」缓存 300 秒，失败回退旧值，
 *     无缓存返回空数组；
 *   - main() 在模板渲染前释放文件会话锁。
 * 本探针用桩 apicall 验证缓存命中/过期刷新/失败回退/节流以及源码接线。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function vic_check($label, $actual, $expected = true)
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

class VicInfo
{
	private $data;

	public function __construct($data)
	{
		$this->data = $data;
	}

	public function get($key)
	{
		return isset($this->data[$key]) ? $this->data[$key] : false;
	}
}

$GLOBALS['vic_kangle_calls'] = 0;
$GLOBALS['vic_sub_calls'] = 0;
$GLOBALS['vic_kangle_return'] = false;
$GLOBALS['vic_sub_return'] = false;
$GLOBALS['vic_release_calls'] = 0;

function apicall($mod, $func, $args = array())
{
	if ($mod === 'nodes' && $func === 'getKangleInfo') {
		++$GLOBALS['vic_kangle_calls'];
		return $GLOBALS['vic_kangle_return'];
	}

	if ($mod === 'nodes' && $func === 'listSubTemplete') {
		++$GLOBALS['vic_sub_calls'];
		return $GLOBALS['vic_sub_return'];
	}

	return true;
}

function needRole($role)
{
}

function load_lib($module)
{
}

function getRole($role)
{
	return $role === 'vhost' ? 'demo' : '';
}

function ep_session_release_lock()
{
	++$GLOBALS['vic_release_calls'];
	return true;
}

if (!class_exists('Control')) {
	class Control
	{
		public function __construct()
		{
		}

		public function __destruct()
		{
		}
	}
}

if (!class_exists('Access')) {
	class Access
	{
		public function __construct($vh = null, $access = 'request')
		{
		}
	}
}

require_once $web . '/vhost/control/index.ctl.php';

$ctl = new IndexControl();
$rm_k = new ReflectionMethod('IndexControl', 'kangleInfoCached');
$rm_s = new ReflectionMethod('IndexControl', 'subTempleteListCached');

if (PHP_VERSION_ID < 80100) {
	$rm_k->setAccessible(true);
	$rm_s->setAccessible(true);
}

/* 1. kangle 信息：首次请求 WHM，随后命中会话缓存 */
$_SESSION = array();
$GLOBALS['vic_kangle_calls'] = 0;
$GLOBALS['vic_kangle_return'] = new VicInfo(array('version' => '3.5.21', 'type' => 'enterprise'));
$r1 = $rm_k->invoke($ctl, 60);

vic_check('kangleInfoCached 首次调用返回版本/类型并写入会话缓存',
	is_array($r1) && $r1['kangle_version'] === '3.5.21' && $r1['kangle_type'] === 'enterprise'
	&& $GLOBALS['vic_kangle_calls'] === 1
	&& isset($_SESSION['kangle_info']['ts'])
	&& $_SESSION['kangle_info']['kangle_version'] === '3.5.21');

$r2 = $rm_k->invoke($ctl, 60);

vic_check('kangleInfoCached TTL 内命中缓存不再请求 WHM',
	$r2 === $r1 && $GLOBALS['vic_kangle_calls'] === 1);

/* 2. 缓存过期后刷新 */
$_SESSION['kangle_info']['ts'] = time() - 120;
$GLOBALS['vic_kangle_return'] = new VicInfo(array('version' => '3.6.0', 'type' => 'cdn'));
$r3 = $rm_k->invoke($ctl, 60);

vic_check('kangleInfoCached 过期后重新请求并刷新缓存',
	$r3['kangle_version'] === '3.6.0' && $r3['kangle_type'] === 'cdn'
	&& $GLOBALS['vic_kangle_calls'] === 2
	&& $_SESSION['kangle_info']['kangle_version'] === '3.6.0'
	&& (time() - intval($_SESSION['kangle_info']['ts'])) <= 1);

/* 3. WHM 失败：回退旧缓存并把时间戳前移（约 10s 后重试） */
$_SESSION['kangle_info']['ts'] = time() - 120;
$GLOBALS['vic_kangle_return'] = false;
$r4 = $rm_k->invoke($ctl, 60);
$age = time() - intval($_SESSION['kangle_info']['ts']);

vic_check('kangleInfoCached WHM 失败时回退旧缓存并节流重试',
	is_array($r4) && $r4['kangle_version'] === '3.6.0' && $r4['kangle_type'] === 'cdn'
	&& $GLOBALS['vic_kangle_calls'] === 3
	&& $age >= 38 && $age <= 60);

/* 4. 无缓存且 WHM 失败：返回空，不产生致命错误 */
$_SESSION = array();
$GLOBALS['vic_kangle_return'] = false;
$r5 = $rm_k->invoke($ctl, 60);

vic_check('kangleInfoCached 无缓存且失败返回空值',
	$r5 === array('kangle_version' => '', 'kangle_type' => '')
	&& $GLOBALS['vic_kangle_calls'] === 4);

/* 5. 子模板列表：首次请求 + TTL 命中 + 过期刷新 */
$_SESSION = array();
$GLOBALS['vic_sub_calls'] = 0;
$GLOBALS['vic_sub_return'] = array('t1.html', 't2.html');
$s1 = $rm_s->invoke($ctl, 'localhost', 'php', 300);

vic_check('subTempleteListCached 首次调用写入按 节点:模板 的会话缓存',
	$s1 === array('t1.html', 't2.html') && $GLOBALS['vic_sub_calls'] === 1
	&& isset($_SESSION['subtempletes_cache']['localhost:php']['list']));

$s2 = $rm_s->invoke($ctl, 'localhost', 'php', 300);

vic_check('subTempleteListCached TTL 内命中缓存不再请求 WHM',
	$s2 === $s1 && $GLOBALS['vic_sub_calls'] === 1);

$_SESSION['subtempletes_cache']['localhost:php']['ts'] = time() - 500;
$GLOBALS['vic_sub_return'] = array('t3.html');
$s3 = $rm_s->invoke($ctl, 'localhost', 'php', 300);

vic_check('subTempleteListCached 过期后重新请求并刷新列表',
	$s3 === array('t3.html') && $GLOBALS['vic_sub_calls'] === 2
	&& $_SESSION['subtempletes_cache']['localhost:php']['list'] === array('t3.html'));

/* 6. WHM 失败：回退旧列表并节流；无缓存返回空数组 */
$_SESSION['subtempletes_cache']['localhost:php']['ts'] = time() - 500;
$GLOBALS['vic_sub_return'] = false;
$s4 = $rm_s->invoke($ctl, 'localhost', 'php', 300);
$sub_age = time() - intval($_SESSION['subtempletes_cache']['localhost:php']['ts']);

vic_check('subTempleteListCached 失败时回退旧列表并节流重试',
	$s4 === array('t3.html') && $GLOBALS['vic_sub_calls'] === 3
	&& $sub_age >= 278 && $sub_age <= 300);

$GLOBALS['vic_sub_return'] = false;
$s5 = $rm_s->invoke($ctl, 'localhost', 'html', 300);

vic_check('subTempleteListCached 无缓存且失败返回空数组',
	$s5 === array() && $GLOBALS['vic_sub_calls'] === 4);

/* 7. 源码接线：main() 使用缓存方法并在渲染前释放会话锁 */
function vic_extract_method($src, $name)
{
	$needle = 'function ' . $name . '(';
	$pos = strpos($src, $needle);

	if ($pos === false) {
		return '';
	}

	$open = strpos($src, '{', $pos);
	$depth = 0;
	$len = strlen($src);

	for ($i = $open; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		else if ($src[$i] === '}') {
			--$depth;

			if ($depth === 0) {
				return substr($src, $pos, $i - $pos + 1);
			}
		}
	}

	return '';
}

$src = (string) @file_get_contents($web . '/vhost/control/index.ctl.php');
$main = vic_extract_method($src, 'main');
$kpos = strpos($main, 'kangleInfoCached()');
$spos = strpos($main, 'subTempleteListCached(');
$rpos = strpos($main, 'ep_session_release_lock();');
$fpos = strpos($main, "fetch('kfinfo.html')");

vic_check('main() 改用缓存方法且模板渲染前释放会话锁',
	$main !== ''
	&& $kpos !== false && $spos !== false
	&& strpos($main, "apicall('nodes', 'getKangleInfo'") === false
	&& strpos($main, "apicall('nodes', 'listSubTemplete'") === false
	&& $rpos !== false && $fpos !== false && $rpos < $fpos);

vic_check('kangleInfoCached/subTempleteListCached 方法已定义',
	strpos($src, 'private function kangleInfoCached($ttl = 60)') !== false
	&& strpos($src, 'private function subTempleteListCached($node, $templete, $ttl = 300)') !== false);

printf("\nPHP vhost_index_cache_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
