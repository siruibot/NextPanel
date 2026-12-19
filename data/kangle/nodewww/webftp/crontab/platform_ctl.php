<?php
/**
 * platform_ctl.php — 平台级状态 CLI（容器内执行）
 *
 * 把 Kangle / 面板 / CDN / 证书 / DNS / 计划任务的状态收敛成一个 JSON，
 * 供宿主 ./np.sh status 聚合，避免运维分别进容器查多套数据。
 *
 * 用法：
 *   php platform_ctl.php status [--json]
 *   php platform_ctl.php health [--json]    # 退出码 0=健康，1=有失败项
 *   php platform_ctl.php version [--json]
 */
if (php_sapi_name() !== 'cli' || !isset($_SERVER['argv'])) {
	exit('platform_ctl.php 仅支持 CLI 运行');
}

date_default_timezone_set('Asia/Shanghai');
define('APPLICATON_ROOT', dirname(__FILE__));
define('SYS_ROOT', dirname(dirname(__FILE__)) . '/framework');
define('DEFAULT_CONTROL', 'index');
include SYS_ROOT . '/runtime.php';

$args = array_slice($_SERVER['argv'], 1);
$json = false;
$rest = array();

foreach ($args as $a) {
	if ($a === '--json') {
		$json = true;
	}
	else if ($a !== '' && $a[0] === '-' && $a !== '-h' && $a !== '--help') {
		// 与 cdn_ctl.php 一致：未知选项必须报错。`status --jsn` 若被静默略过，
		// 只会输出文本并退出 0，监控按 JSON 解析时才失败却看不到真正原因。
		fwrite(STDERR, "未知参数: " . $a . "\n");
		echo "用法: platform_ctl.php <status|health|version> [--json]\n";
		exit(2);
	}
	else if ($a === '-h' || $a === '--help') {
		$rest[] = 'help';
	}
	else {
		$rest[] = $a;
	}
}

$cmd = count($rest) > 0 ? $rest[0] : 'status';

function platform_emit($data, $json)
{
	if ($json) {
		echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
		return;
	}

	if (!is_array($data)) {
		echo $data . "\n";
		return;
	}

	foreach ($data as $k => $v) {
		if (is_array($v)) {
			echo $k . ":\n";

			foreach ($v as $ik => $iv) {
				if (is_array($iv)) {
					echo '  ' . $ik . ': ' . json_encode($iv, JSON_UNESCAPED_UNICODE) . "\n";
				}
				else {
					echo '  ' . $ik . ': ' . $iv . "\n";
				}
			}
		}
		else {
			echo $k . ': ' . $v . "\n";
		}
	}
}

/** 防御式 COUNT 聚合：DA0 不可用 / 查询失败 / 非数字时返回 0 */
function platform_count($dao, $method, $args = array())
{
	try {
		$ret = daocall($dao, $method, $args);
		return is_numeric($ret) ? intval($ret) : 0;
	}
	catch (Throwable $e) {
		return 0;
	}
}

/** 防御式计数：DAO 不可用 / 表不存在时返回 0，而不是把 CLI 打崩 */
function platform_rows($dao, $method, $args = array())
{
	try {
		$ret = daocall($dao, $method, $args);
		return is_array($ret) ? $ret : array();
	}
	catch (Throwable $e) {
		return array();
	}
}

function platform_status()
{
	$setting = platform_rows('setting', 'getAll');
	/* 低负载：原实现把 vhost 全行、DNS 全表域名/解析记录读进 PHP 只为 count()。
	 * status/health 会被 np.sh reconcile/监控周期调用，DNS 记录量大的部署内存与
	 * IO 放大明显；改为单行 SQL COUNT(*) 聚合（DAO 不可用时计数为 0 不崩）。 */
	$vhost_total = platform_count('vhost', 'countVhost');
	$cdn_vhost_total = platform_count('vhost', 'countCdnVhost', array('@'));
	$nodes = platform_rows('manynode', 'get');
	$cron = platform_rows('admincron', 'getList');
	$cert = platform_rows('certtask', 'countByStatus');

	// DNS 使用独立 dns.db；文件不存在时不要用 DAO 触发建库副作用。
	$dns_db = isset($GLOBALS['safe_dir']) ? $GLOBALS['safe_dir'] . 'dns.db' : '';
	$domain_total = ($dns_db !== '' && is_file($dns_db)) ? platform_count('domains', 'domainCount') : 0;
	$record_total = ($dns_db !== '' && is_file($dns_db)) ? platform_count('records', 'recordCount') : 0;

	$node_failed = 0;
	$last_sync = 0;

	foreach ($nodes as $n) {
		if (isset($n['syncstatus']) && intval($n['syncstatus']) === 2) {
			$node_failed++;
		}

		if (!empty($n['synctime']) && intval($n['synctime']) > $last_sync) {
			$last_sync = intval($n['synctime']);
		}
	}

	$cron_enabled = 0;
	$cron_failed = 0;

	foreach ($cron as $c) {
		if (empty($c['enabled'])) {
			continue;
		}

		$cron_enabled++;

		// last_status 语义由 admincron.api::run 写入：1=成功、2=失败、0=从未执行。
		// 历史实现写成 "!== 0"，会把每天正常运行成功的任务全部计为失败，
		// 导致 np.sh status / platform health 长期误报 cron 故障。
		if (!empty($c['last_run']) && intval($c['last_status']) === 2) {
			$cron_failed++;
		}
	}

	$log = '/vhs/kangle/var/log/php-error.log';
	$log_size = is_file($log) ? intval(@filesize($log)) : 0;
	$log_mtime = is_file($log) ? intval(@filemtime($log)) : 0;

	return array(
		'version' => defined('NEXPANEL_VERSION') ? NEXPANEL_VERSION : '',
		'php' => PHP_VERSION,
		'mode' => (getenv('CDN_ONLY') === '1' || (isset($setting['KANGLE_MODE']) && $setting['KANGLE_MODE'] === 'cdn')) ? 'cdn' : 'full',
		'local_cdn_name' => isset($setting['local_cdn_name']) ? $setting['local_cdn_name'] : '',
		'vhosts' => array('total' => $vhost_total, 'cdn' => $cdn_vhost_total),
		'cdn' => array(
			'nodes_total' => count($nodes),
			'nodes_failed' => $node_failed,
			'last_sync' => $last_sync > 0 ? date('Y-m-d H:i:s', $last_sync) : '',
		),
		'cert' => is_array($cert) ? $cert : array(),
		'cron' => array('enabled' => $cron_enabled, 'failed' => $cron_failed),
		'dns' => array('domains' => $domain_total, 'records' => $record_total),
		'log' => array(
			'php_error_bytes' => $log_size,
			'php_error_mtime' => $log_mtime > 0 ? date('Y-m-d H:i:s', $log_mtime) : '',
		),
		'disk' => array(
			'free_bytes' => @disk_free_space('/vhs/kangle'),
			'total_bytes' => @disk_total_space('/vhs/kangle'),
		),
	);
}

function platform_health()
{
	$checks = array();
	$ok = true;

	$db = null;

	if (!function_exists('db_connectx')) {
		load_lib('pub:db');
	}

	if (!empty($GLOBALS['db_cfg']['default']['dsn']) && function_exists('db_connectx')) {
		$db = db_connectx($GLOBALS['db_cfg']['default']['dsn']);
	}

	$db_ok = false;

	if ($db) {
		try {
			$db_ok = $db->query('SELECT 1') !== false;
		}
		catch (Throwable $e) {
			$db_ok = false;
		}
	}

	$checks['db'] = $db_ok;
	$ok = $ok && $db_ok;

	$dirs = array('/vhs/kangle/nodewww/tmp', '/vhs/kangle/var/log');
	$writable = true;

	foreach ($dirs as $d) {
		if (!is_dir($d) || !is_writable($d)) {
			$writable = false;
		}
	}

	$checks['writable'] = $writable;
	$ok = $ok && $writable;

	$status = platform_status();
	$checks['cron_failed'] = $status['cron']['failed'];
	$checks['cdn_nodes_failed'] = $status['cdn']['nodes_failed'];

	// 计划任务执行失败、CDN 辅节点同步失败都属于「有失败项」，必须反映到退出码。
	// 历史实现只把数据库与目录可写计入 ok，导致 np.sh reconcile 在 cron 已损坏时
	// 仍报告「面板健康」，故障被长期掩盖。
	if ($status['cron']['failed'] > 0 || $status['cdn']['nodes_failed'] > 0) {
		$ok = false;
	}

	$checks['ok'] = $ok;

	return $checks;
}

switch ($cmd) {
case 'status':
	platform_emit(platform_status(), $json);
	exit(0);

case 'health':
	$h = platform_health();
	platform_emit($h, $json);
	exit(!empty($h['ok']) ? 0 : 1);

case 'version':
	platform_emit(array('version' => defined('NEXPANEL_VERSION') ? NEXPANEL_VERSION : '', 'php' => PHP_VERSION), $json);
	exit(0);

default:
	echo "用法: platform_ctl.php <status|health|version> [--json]\n";
	exit(2);
}
