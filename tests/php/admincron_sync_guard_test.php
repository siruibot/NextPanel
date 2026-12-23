<?php
/**
 * 系统计划任务发布锁与 URL 任务执行边界回归（安全 / 可靠性 / 高并发）。
 *
 * 1) AdmincronAPI::sync() 原先无并发锁：并发保存/停用/删除时，后写者可能基于
 *    较早 getList 快照覆盖新 cron.d（丢失刚添加的任务），或按旧快照删掉另一
 *    请求刚写好的文件。现用 admin_cron/sync.lock 的 flock 串行化读快照到 rename。
 * 2) runUrl() 原先直接 fopen($task['cmd'])：历史数据/直接改库写入 file://、
 *    php://、expect:// 等 wrapper 时，cron 以 root 执行会读取本地资源或触发
 *    扩展命令。现 normalize() 与 runUrl() 共用 validTaskUrl()，仅允许 http/https
 *    且拒绝控制字符/空白/无主机；执行前再校验一次，失败不发起请求。
 */
if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!defined('SYS_ROOT')) {
	define('SYS_ROOT', '/app');
}
error_reporting(E_ALL & ~E_USER_NOTICE);

$web = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp';

if (!function_exists('is_win')) {
	function is_win()
	{
		return false;
	}
}
if (!function_exists('setLastError')) {
	function setLastError($msg)
	{
		$GLOBALS['ac_last_error'] = strval($msg);
	}
}

$GLOBALS['ac_last_error'] = '';
$GLOBALS['ac_tasks'] = array();
$GLOBALS['ac_dao_calls'] = array();

function daocall($mod, $func, $args = array())
{
	$GLOBALS['ac_dao_calls'][] = $mod . ':' . $func;

	if ($mod === 'admincron' && $func === 'getList') {
		return $GLOBALS['ac_tasks'];
	}

	return true;
}

function apicall($mod, $func, $args = array())
{
	return true;
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/admincron.api.php';

class AdmincronSyncProbe extends AdmincronAPI
{
	public function setCronFile($file)
	{
		$this->cron_file = $file;
	}
}

$pass = 0;
$fail = 0;
function ac_check($label, $actual, $expected = true)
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

function ac_task($id, $enabled, $cron, $type = 'shell', $cmd = 'echo hi', $flock = 1)
{
	return array(
		'id' => $id,
		'name' => 'task-' . $id,
		'type' => $type,
		'cmd' => $cmd,
		'cron' => $cron,
		'flock' => $flock,
		'enabled' => $enabled
	);
}

function ac_cleanup($dir)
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
				ac_cleanup($p);
			}
		}

		closedir($dh);
	}

	@rmdir($dir);
}

$tmp = sys_get_temp_dir() . '/ep_admincron_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp . '/cron.d', 0700, true);
$GLOBALS['safe_dir'] = $tmp . '/';
$cron_file = $tmp . '/cron.d/ep_admincron';

$api = new AdmincronSyncProbe();
$api->setCronFile($cron_file);

/* 1. 启用且合法的任务写入 cron.d；停用与非法 cron 不写入 */
$GLOBALS['ac_tasks'] = array(
	ac_task(1, 1, '*/5 * * * *'),
	ac_task(2, 0, '0 1 * * *'),
	ac_task(3, 1, 'bad cron expr'),
);
$ret = $api->sync();
$content = @file_get_contents($cron_file);
ac_check('sync 仅渲染启用且合法的任务',
	$ret === true && is_string($content)
	&& strpos($content, 'SHELL=/bin/bash') !== false
	&& strpos($content, '*/5 * * * * root ') !== false
	&& strpos($content, ' run 1 >/dev/null 2>&1') !== false
	&& strpos($content, 'run 2') === false
	&& strpos($content, 'run 3') === false);

$GLOBALS['ac_tasks'] = false;
ac_check('查询失败不撤销现有调度', $api->sync() === false
	&& @file_get_contents($cron_file) === $content && $GLOBALS['ac_last_error'] !== '');
$lock_file = $tmp . '/admin_cron/sync.lock';
rename($lock_file, $lock_file . '.old');
symlink($lock_file . '.old', $lock_file);
$GLOBALS['ac_tasks'] = array();
$GLOBALS['ac_last_error'] = '';
ac_check('发布锁不可用时禁止无锁删除', $api->sync() === false
	&& @file_get_contents($cron_file) === $content && $GLOBALS['ac_last_error'] !== '');
unlink($lock_file);
rename($lock_file . '.old', $lock_file);

/* 2. 无启用任务时删除文件，且同步锁已释放 */
$GLOBALS['ac_tasks'] = array(ac_task(4, 0, '* * * * *'));
$ret = $api->sync();
$lock_file = $tmp . '/admin_cron/sync.lock';
ac_check('无启用任务时删除 cron.d 文件', $ret === true && !file_exists($cron_file));
$lfp = @fopen($lock_file, 'c');
$got = ($lfp !== false) && @flock($lfp, LOCK_EX | LOCK_NB);

if ($lfp !== false) {
	if ($got) {
		@flock($lfp, LOCK_UN);
	}

	@fclose($lfp);
}

ac_check('sync 后锁文件存在且锁已释放', is_file($lock_file) && $got);

/* 3. 无启用任务且文件不存在：幂等成功 */
$ret = $api->sync();
ac_check('无任务且无文件时 sync 幂等返回 true', $ret === true);

/* 4. 目标目录不可建（父路径是普通文件）：返回 false 并说明原因 */
file_put_contents($tmp . '/notadir', 'x');
$api->setCronFile($tmp . '/notadir/ep_admincron');
$GLOBALS['ac_last_error'] = '';
$GLOBALS['ac_tasks'] = array(ac_task(5, 1, '* * * * *'));
$ret = $api->sync();
ac_check('cron.d 目录无法创建时失败并给出错误',
	$ret === false && strpos($GLOBALS['ac_last_error'], '无法创建') !== false);
$api->setCronFile($cron_file);

/* 5. URL 任务最终边界校验 */
$ref = new ReflectionObject($api);
$mUrl = $ref->getMethod('validTaskUrl');
$mRun = $ref->getMethod('runUrl');
$mNorm = $ref->getMethod('normalize');

if (PHP_VERSION_ID < 80100) {
	$mUrl->setAccessible(true);
	$mRun->setAccessible(true);
	$mNorm->setAccessible(true);
}

ac_check('validTaskUrl 接受合法 http/https URL',
	$mUrl->invoke($api, 'http://example.com/path?x=1') === true
	&& $mUrl->invoke($api, 'https://example.com/') === true);

ac_check('validTaskUrl 拒绝 file/ftp/php/expect/javascript 包装器',
	$mUrl->invoke($api, 'file:///etc/passwd') === false
	&& $mUrl->invoke($api, 'ftp://example.com/x') === false
	&& $mUrl->invoke($api, 'php://filter/resource=/etc/passwd') === false
	&& $mUrl->invoke($api, 'expect://id') === false
	&& $mUrl->invoke($api, 'javascript:alert(1)') === false);

ac_check('validTaskUrl 拒绝控制字符/换行/空白/无主机/超长',
	$mUrl->invoke($api, "http://example.com/a\nb") === false
	&& $mUrl->invoke($api, "http://example.com/a\rb") === false
	&& $mUrl->invoke($api, 'http://example.com/a b') === false
	&& $mUrl->invoke($api, 'http://') === false
	&& $mUrl->invoke($api, 'http://example.com/' . str_repeat('a', 8100)) === false);

/* 6. runUrl 执行前拒绝非 http(s) 协议，不发起 fopen */
$runlog = $tmp . '/runurl.log';
@unlink($runlog);
$ret = $mRun->invoke($api, 'file:///etc/passwd', $runlog);
$logtext = @file_get_contents($runlog);
ac_check('runUrl 拒绝非 http(s) URL 且不发起请求',
	$ret === false && is_string($logtext)
	&& strpos($logtext, 'URL 协议或格式非法') !== false);

/* 7. normalize 与执行边界同口径 */
$GLOBALS['ac_last_error'] = '';
$base = array('name' => 't', 'type' => 'url', 'cmd' => 'https://example.com/x', 'cron' => '* * * * *', 'flock' => 1);
$ok = $mNorm->invoke($api, $base);
ac_check('normalize 接受合法 https URL',
	is_array($ok) && $ok['cmd'] === 'https://example.com/x');

$bad = $base;
$bad['cmd'] = 'file:///etc/passwd';
$GLOBALS['ac_last_error'] = '';
ac_check('normalize 拒绝非 http(s) URL',
	$mNorm->invoke($api, $bad) === false
	&& strpos($GLOBALS['ac_last_error'], '网址格式不正确') !== false);

$bad2 = $base;
$bad2['cmd'] = "https://example.com/a\nb";
ac_check('normalize 拒绝含换行的 URL', $mNorm->invoke($api, $bad2) === false);

$log = $tmp . '/admin_cron/task_9.log';
$append = $ref->getMethod('appendLog');
if (PHP_VERSION_ID < 80100) {
	$append->setAccessible(true);
}
file_put_contents($log, '旧记录');
$reader = fopen($log, 'rb');
ac_check('清空时保留并发句柄对应的文件', $api->clearLog(9) && is_file($log)
	&& fstat($reader)['size'] === 0 && $api->getLogFull(9) === '');
fclose($reader);
$append->invoke($api, $log, str_repeat('a', 270000) . "结束\n");
ac_check('单行过长轮转仍保留最新行尾', substr($api->getLog(9), -7) === "结束\n"
	&& strlen($api->getLogFull(9)) <= AdmincronAPI::LOG_KEEP_SIZE);
unlink($log);
$other = $tmp . '/other';
file_put_contents($other, 'original');
foreach (array('symlink', 'link') as $create) {
	$create($other, $log);
	$append->invoke($api, $log, 'new');
	ac_check($create . ' 日志拒绝读取、追加和清空', $api->getLog(9) === '' && $api->getLogFull(9) === ''
		&& !$api->clearLog(9) && file_get_contents($other) === 'original');
	if (file_exists($log)) unlink($log);
}
if (function_exists('pcntl_fork')) {
	$children = array();
	for ($i = 0; $i < 8; $i++) {
		$pid = pcntl_fork();
		if ($pid === 0) {
			for ($j = 0; $j < 100; $j++) {
				$append->invoke($api, $log, "$i:$j\n");
			}
			exit(0);
		}
		$children[] = $pid;
	}
	foreach ($children as $pid) pcntl_waitpid($pid, $status);
	$lines = explode("\n", trim($api->getLogFull(9)));
	ac_check('8 个进程并发追加 800 条记录无重复或缺失', count(array_unique($lines)) === 800 && count($lines) === 800);
}
ac_cleanup($tmp);

printf("\nPHP admincron_sync_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
