<?php
/**
 * cdn_ctl.php — CDN 运维 CLI（容器内执行）
 *
 * 用法：
 *   php cdn_ctl.php status [--json]     主/辅节点状态、同步时间、失败计数
 *   php cdn_ctl.php nodes  [--json]     列出辅节点
 *   php cdn_ctl.php sync [节点名]        全量同步；带节点名则只同步该节点
 *   php cdn_ctl.php purge <url> [...]   清理各节点缓存
 *   php cdn_ctl.php health [节点名]      探测节点连通性
 *   php cdn_ctl.php autosync [on|off]   查看 / 开关每 10 分钟自动同步
 *   php cdn_ctl.php version            面板与 CDN 节点标识
 *
 * 宿主侧请用 ./cdn.sh 包装，避免直接记忆容器路径。
 */
if (php_sapi_name() !== 'cli' || !isset($_SERVER['argv'])) {
	exit('cdn_ctl.php 仅支持 CLI 运行');
}

date_default_timezone_set('Asia/Shanghai');
define('APPLICATON_ROOT', dirname(__FILE__));
define('SYS_ROOT', dirname(dirname(__FILE__)) . '/framework');
define('DEFAULT_CONTROL', 'index');
include SYS_ROOT . '/runtime.php';

$args = array_slice($_SERVER['argv'], 1);
$json = false;
$only_if_enabled = false;
$rest = array();

foreach ($args as $a) {
	if ($a === '--json') {
		$json = true;
	}
	else if ($a === '--if-enabled') {
		// 仅 cron 使用：开关已关或没有辅节点时静默跳过，防止残留任务继续推送。
		$only_if_enabled = true;
	}
	else if ($a !== '' && $a[0] === '-' && $a !== '-h' && $a !== '--help') {
		// 未知选项必须报错：`status --jsn` 这类拼写错误若被静默略过，会打印文本
		// 并退出 0，监控按 JSON 解析时才失败，却看不到真正原因。
		fwrite(STDERR, "未知参数: " . $a . "\n");
		cdn_ctl_usage();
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

function cdn_ctl_emit($data, $json)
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
			foreach ($v as $item) {
				if (is_array($item)) {
					$parts = array();
					foreach ($item as $ik => $iv) {
						$parts[] = $ik . '=' . $iv;
					}
					echo '  ' . implode(' ', $parts) . "\n";
				}
				else {
					echo '  ' . $item . "\n";
				}
			}
		}
		else {
			echo $k . ': ' . $v . "\n";
		}
	}
}

function cdn_ctl_nodes()
{
	$nodes = daocall('manynode', 'get');
	$out = array();

	if (!is_array($nodes)) {
		return $out;
	}

	foreach ($nodes as $n) {
		if (!is_array($n)) {
			continue;
		}

		$out[] = array(
			'name' => isset($n['name']) ? $n['name'] : '',
			'host' => isset($n['host']) ? $n['host'] : '',
			'port' => isset($n['port']) ? $n['port'] : '',
			'status' => isset($n['syncstatus']) ? intval($n['syncstatus']) : 0,
			'synctime' => !empty($n['synctime']) ? date('Y-m-d H:i:s', intval($n['synctime'])) : '从未同步',
		);
	}

	return $out;
}

function cdn_ctl_find_node($name)
{
	$node = daocall('manynode', 'get', array($name));
	return is_array($node) ? $node : false;
}

function cdn_ctl_usage()
{
	echo "用法: cdn_ctl.php <status|nodes|sync|purge|health|version> [--json] [参数]\n";
	echo "  status [--json]     节点状态与同步时间\n";
	echo "  nodes  [--json]     列出辅节点\n";
	echo "  sync [节点名]        全量同步（或仅指定节点）\n";
	echo "  purge <url> [...]   各节点清理缓存\n";
	echo "  health [节点名]      节点连通性探测\n";
	echo "  autosync [on|off]   查看 / 开关自动同步（默认每 10 分钟）\n";
	echo "  version            版本与节点标识\n";
}

switch ($cmd) {
case 'status':
	$nodes = cdn_ctl_nodes();
	$local = daocall('setting', 'get', array('local_cdn_name'));
	/* 低负载：只统计可同步的本地站点数，不再读取全部站点名仅做 count()。 */
	$local_vhosts = 0;

	try {
		$local_vhosts = intval(daocall('vhost', 'countVhostNotCdn', array('@')));
	}
	catch (Throwable $e) {
		$local_vhosts = 0;
	}

	$failed = 0;

	foreach ($nodes as $n) {
		if ($n['status'] == 2) {
			$failed++;
		}
	}

	$data = array(
		'local_cdn_name' => $local ? $local : '(未设置)',
		'version' => defined('NEXPANEL_VERSION') ? NEXPANEL_VERSION : '',
		'local_vhosts' => $local_vhosts,
		'nodes_total' => count($nodes),
		'nodes_failed' => $failed,
		'nodes' => $nodes,
	);

	cdn_ctl_emit($data, $json);

	if (!$json && count($nodes) === 0) {
		echo "未配置辅节点（CDN 主节点单机运行）。\n";
	}

	exit(0);

case 'nodes':
	cdn_ctl_emit(cdn_ctl_nodes(), $json);
	exit(0);

case 'sync':
	if ($only_if_enabled) {
		$st = apicall('cdnPrimary', 'autoSyncStatus', array());

		if (!is_array($st) || empty($st['enabled']) || empty($st['nodes'])) {
			exit(0);
		}
	}

	$name = isset($rest[1]) ? $rest[1] : '';

	if ($name !== '') {
		$node = cdn_ctl_find_node($name);

		if (!$node) {
			cdn_ctl_emit(array('success' => false, 'error' => '节点不存在: ' . $name), $json);
			exit(1);
		}

		$ok = apicall('cdnPrimary', 'sync_node', array($node));
		cdn_ctl_emit(array('success' => (bool) $ok, 'node' => $name), $json);
		exit($ok ? 0 : 1);
	}

	$result = apicall('cdnPrimary', 'sync_all');

	if (!is_array($result)) {
		$result = array('success' => (bool) $result);
	}

	cdn_ctl_emit($result, $json);
	exit(empty($result['success']) ? 1 : 0);

case 'purge':
	$urls = array_slice($rest, 1);

	if (count($urls) === 0) {
		cdn_ctl_emit(array('success' => false, 'error' => '缺少 URL'), $json);
		exit(2);
	}

	$names = array();

	foreach ($urls as $u) {
		$names[] = '~' . $u;
	}

	$result = apicall('cdnPrimary', 'sync', array($names));

	// 与 sync 子命令保持一致的归一化：apicall 失败时可能返回 false，
	// 历史实现只对数组结果判失败，false 会被当成成功（退出码 0），
	// 让宿主 cdn.sh purge 在清理失败时误报成功。
	if (!is_array($result)) {
		$result = array('success' => (bool) $result);
	}

	cdn_ctl_emit($result, $json);
	exit(empty($result['success']) ? 1 : 0);

case 'health':
	$name = isset($rest[1]) ? $rest[1] : '';

	if ($name !== '') {
		$node = cdn_ctl_find_node($name);

		if (!$node) {
			cdn_ctl_emit(array('success' => false, 'error' => '节点不存在: ' . $name), $json);
			exit(1);
		}

		$nodes = array(array('name' => isset($node['name']) ? $node['name'] : $name));
	}
	else {
		$nodes = cdn_ctl_nodes();
	}

	$results = array();
	$failed = 0;

	foreach ($nodes as $n) {
		if (!is_array($n) || empty($n['name'])) {
			continue;
		}

		$node = cdn_ctl_find_node($n['name']);

		if (!$node) {
			$results[] = array('name' => $n['name'], 'ok' => false, 'error' => '节点不存在');
			$failed++;
			continue;
		}

		$ok = apicall('cdn', 'test_node', array($node));
		$results[] = array('name' => $n['name'], 'ok' => (bool) $ok);

		if (!$ok) {
			$failed++;
		}
	}

	cdn_ctl_emit(array('success' => $failed === 0, 'failed' => $failed, 'nodes' => $results), $json);
	exit($failed === 0 ? 0 : 1);

case 'autosync':
	$action = isset($rest[1]) ? strtolower($rest[1]) : 'status';

	if ($action === 'on' || $action === 'off') {
		daocall('setting', 'add', array('cdn_auto_sync', $action === 'on' ? '1' : '0'));
		$ok = $action === 'on'
			? apicall('cdnPrimary', 'install_cron', array())
			: apicall('cdnPrimary', 'uninstall_cron', array());
		$status = apicall('cdnPrimary', 'autoSyncStatus', array());
		// 回读持久化状态：setting 写入失败 / install_cron 只装了任务却没落盘时，
		// 只看 $ok 会报成功，但容器重启后开关又回到原值（每天静默少一次同步）。
		$want = ($action === 'on');
		$enabled = is_array($status) && !empty($status['enabled']);
		$applied = is_array($status) && ($enabled === $want);
		cdn_ctl_emit(array(
			'success' => (bool) $ok && $applied,
			'action' => $action,
			'status' => is_array($status) ? $status : array(),
		), $json);
		exit(((bool) $ok && $applied) ? 0 : 1);
	}

	if ($action !== 'status') {
		cdn_ctl_emit(array('success' => false, 'error' => '用法: autosync [on|off|status]'), $json);
		exit(2);
	}

	$status = apicall('cdnPrimary', 'autoSyncStatus', array());
	cdn_ctl_emit(is_array($status) ? $status : array('success' => false), $json);
	exit(0);

case 'version':
	cdn_ctl_emit(array(
		'version' => defined('NEXPANEL_VERSION') ? NEXPANEL_VERSION : '',
		'local_cdn_name' => daocall('setting', 'get', array('local_cdn_name')),
		'php' => PHP_VERSION,
	), $json);
	exit(0);

case 'help':
default:
	cdn_ctl_usage();
	exit(2);
}

?>
