<?php
/**
 * tests/php/geo_cache_test.php —— 地区封禁探测缓存 single-flight 回归
 *
 * vhost/index.php 每个页面都会调用 GeoAPI::isSupported()。缓存过期瞬间若
 * 并发请求同时探测（46MB 内核 grep + WHM list_chain），会产生成倍 CPU/IO
 * 抖动。这里用真实文件锁验证：
 *   - 抢到锁的请求重新探测并写回缓存；
 *   - 锁被占用时复用过期旧缓存（stale-while-revalidate）；
 *   - 冷启动且锁被占用时快速返回 probe_busy 而不阻塞页面；
 *   - 显式 refresh=1 强制重算，不受旧缓存与锁影响。
 */
$root = dirname(__DIR__, 2);

if (!class_exists('API')) {
	class API
	{
	}
}

$GLOBALS['geo_store'] = array();
$GLOBALS['geo_writes'] = 0;

function daocall($module, $method, $args = array())
{
	if ($module === 'setting' && $method === 'get') {
		$key = isset($args[0]) ? $args[0] : '';
		return isset($GLOBALS['geo_store'][$key]) ? $GLOBALS['geo_store'][$key] : null;
	}

	if ($module === 'setting' && $method === 'add') {
		$key = isset($args[0]) ? $args[0] : '';
		$GLOBALS['geo_store'][$key] = isset($args[1]) ? $args[1] : null;
		$GLOBALS['geo_writes']++;
		return true;
	}

	return false;
}

function load_lib($name)
{
	return false;
}

require_once $root . '/data/kangle/nodewww/webftp/framework/api/geo.api.php';

$pass = 0;
$fail = 0;

function geo_check($label, $cond, $detail = '')
{
	global $pass, $fail;

	if ($cond) {
		$pass++;
		printf("[PASS] %s\n", $label);
	}
	else {
		$fail++;
		printf("[FAIL] %s%s\n", $label, $detail !== '' ? "\n  " . $detail : '');
	}
}

function geo_rm_tree($dir)
{
	if (is_link($dir) || is_file($dir)) {
		@unlink($dir);
		return;
	}

	if (!is_dir($dir)) {
		return;
	}

	foreach (scandir($dir) as $name) {
		if ($name !== '.' && $name !== '..') {
			geo_rm_tree($dir . '/' . $name);
		}
	}

	@rmdir($dir);
}

$base = sys_get_temp_dir() . '/ep_geo_cache_' . bin2hex(random_bytes(6));
mkdir($base, 0700, true);
$cache_dir = $base . '/.ep-cache';
mkdir($cache_dir, 0700, true);
$GLOBALS['safe_dir'] = $base . '/';
$lock_file = $cache_dir . '/geo_probe.lock';
$lock_fp = fopen($lock_file, 'c');

geo_check('测试文件锁可初始化', is_resource($lock_fp) && flock($lock_fp, LOCK_EX | LOCK_NB));

$api = new GeoAPI();
$old_ts = time() - 9999;
$GLOBALS['geo_store'][GeoAPI::CACHE_KEY] = $old_ts . ':1:1:1:';
$GLOBALS['geo_writes'] = 0;

/* 1) 锁被其它请求占用 + 有过期旧缓存：直接复用旧值，不触发探测。 */
$stale = $api->checkSource(false);
geo_check('锁被占用时复用过期旧缓存（stale-while-revalidate）',
	is_array($stale) && !empty($stale['available']) && !empty($stale['stale'])
	&& intval($stale['checked_at']) === $old_ts && $GLOBALS['geo_writes'] === 0,
	var_export($stale, true));

/* 2) 冷启动（无缓存）+ 锁被占用：快速返回 probe_busy，不阻塞等待探测。 */
unset($GLOBALS['geo_store'][GeoAPI::CACHE_KEY]);
$t0 = microtime(true);
$busy = $api->checkSource(false);
$elapsed = microtime(true) - $t0;
geo_check('冷启动并发探测返回 probe_busy 且不阻塞',
	is_array($busy) && empty($busy['available']) && isset($busy['hint']) && $busy['hint'] === 'probe_busy'
	&& $elapsed < 2.0, var_export($busy, true));
geo_check('probe_busy 不误写缓存', $GLOBALS['geo_writes'] === 0);

/* 3) 显式 refresh=1 绕过旧缓存与锁占用，强制重算并写回新缓存。 */
$GLOBALS['geo_store'][GeoAPI::CACHE_KEY] = $old_ts . ':1:1:1:';
$GLOBALS['geo_writes'] = 0;
$fresh = $api->checkSource(true);
geo_check('refresh=1 强制探测并写回新缓存',
	is_array($fresh) && !empty($fresh['checked_at']) && intval($fresh['checked_at']) > $old_ts
	&& $GLOBALS['geo_writes'] === 1, var_export($fresh, true));
$cached_raw = isset($GLOBALS['geo_store'][GeoAPI::CACHE_KEY]) ? strval($GLOBALS['geo_store'][GeoAPI::CACHE_KEY]) : '';
geo_check('写回缓存为 5 段格式且带最新时间戳',
	count(explode(':', $cached_raw)) === 5 && intval(strtok($cached_raw, ':')) >= $old_ts + 9000, $cached_raw);

/* 4) 锁释放后新鲜缓存直接命中（不重复探测、不写缓存）。 */
flock($lock_fp, LOCK_UN);
fclose($lock_fp);
$GLOBALS['geo_store'][GeoAPI::CACHE_KEY] = time() . ':1:1:1:';
$GLOBALS['geo_writes'] = 0;
$hit = $api->checkSource(false);
geo_check('新鲜缓存命中且不重复探测',
	is_array($hit) && !empty($hit['available']) && !isset($hit['stale']) && $GLOBALS['geo_writes'] === 0,
	var_export($hit, true));

/* 5) 过期缓存 + 无锁竞争：由本请求重新探测并刷新，之后二次调用命中新缓存。 */
$GLOBALS['geo_store'][GeoAPI::CACHE_KEY] = $old_ts . ':1:1:1:';
$GLOBALS['geo_writes'] = 0;
$refreshed = $api->checkSource(false);
geo_check('无锁竞争时重新探测并刷新缓存',
	is_array($refreshed) && $GLOBALS['geo_writes'] === 1 && !isset($refreshed['stale']),
	var_export($refreshed, true));
$GLOBALS['geo_writes'] = 0;
$second = $api->checkSource(false);
geo_check('刷新后的新缓存可被后续请求直接复用',
	is_array($second) && $GLOBALS['geo_writes'] === 0
	&& intval($second['checked_at']) === intval($refreshed['checked_at']));

geo_rm_tree($base);

printf("\n----------------------------------------------\n");
printf("PHP geo_cache_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
