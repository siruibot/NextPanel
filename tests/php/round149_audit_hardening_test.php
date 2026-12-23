<?php
/**
 * 第149轮：有界输入、日志读取、批量接口和 UI 安全/可靠性回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';
$pass = 0;
$fail = 0;

function r149_src($path)
{
	return str_replace("\r\n", "\n", (string) @file_get_contents($path));
}

function r149_check($label, $actual, $expected = true)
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

$shell = r149_src($web . '/framework/api/shell.api.php');
r149_check('shell.cdn_sync 限制标准输入最大 1MiB',
	strpos($shell, 'stream_get_contents($fp, 1048576)') !== false);
r149_check('shell.cdn_sync 读取后关闭标准输入句柄',
	strpos($shell, 'fclose($fp)') !== false);

$cron = r149_src($web . '/framework/api/admincron.api.php');
r149_check('admincron 日志尾部读取限制为保留区大小',
	strpos($cron, 'stream_get_contents($fp, self::LOG_KEEP_SIZE)') !== false);
r149_check('admincron 日志尾部先定位再读取',
	strpos($cron, 'fseek($fp, $size - self::LOG_KEEP_SIZE, SEEK_SET)') !== false);

$remote = r149_src($web . '/framework/api/remotestorage.api.php');
r149_check('远程存储仍禁止自动跟随重定向',
	strpos($remote, 'CURLOPT_FOLLOWLOCATION, false') !== false
	&& strpos($remote, '$max_redirs = 3;') !== false);

$notify = r149_src($web . '/framework/api/notify.api.php');
r149_check('通知请求限制协议与响应体',
	strpos($notify, 'CURLOPT_PROTOCOLS') !== false
	&& strpos($notify, 'CURLOPT_WRITEFUNCTION') !== false
	&& strpos($notify, '$resp_cap = 1048576;') !== false);

$slave = r149_src($web . '/admin/control/slave.ctl.php');
r149_check('辅节点批量检测限制数量并使用 POST',
	strpos($slave, 'array_slice($rows, 0, 50)') !== false
	&& strpos($slave, '$this->require_post();') !== false
	&& strpos($slave, 'public function checkSlaveBatch()') !== false);

$domain = r149_src($web . '/vhost/control/domain.ctl.php');
r149_check('域名批量绑定限制数量并释放会话锁',
	strpos($domain, 'array_slice($rows, 0, 200)') === false && strpos($domain, '行，请分批提交') !== false
	&& strpos($domain, 'ep_session_release_lock();') !== false
	&& strpos($domain, 'public function addBatch()') !== false);

$pagelist = r149_src($web . '/admin/view/default/servers/pagelist.html');
r149_check('辅 DNS 状态使用 DOM 文本/属性 API',
	strpos($pagelist, ".text('状态')") !== false
	&& strpos($pagelist, ".attr('title', String(") !== false
	&& strpos($pagelist, '.empty().append(badge)') !== false
	&& strpos($pagelist, '.html(img)') === false);

$theme = r149_src($web . '/style/ep-theme.css');
r149_check('主题保留离屏渲染优化与减少动画适配',
	strpos($theme, 'content-visibility: auto') !== false
	&& strpos($theme, 'prefers-reduced-motion: reduce') !== false);

$func = r149_src($web . '/admin/view/default/scripts/func.js');
r149_check('管理端提示统一复用 ep_alert/epToast',
	strpos($func, 'function ep_alert(msg, type)') !== false
	&& strpos($func, 'window.epToast') !== false);

printf("\nResult: %d PASS, %d FAIL\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
