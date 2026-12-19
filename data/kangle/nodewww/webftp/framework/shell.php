<?php
function Usage()
{
	$self = isset($_SERVER['argv'][0]) && is_scalar($_SERVER['argv'][0])
		? strval($_SERVER['argv'][0]) : 'shell.php';
	exit('Usage: ' . $self . " <sync>\n");
}

@set_time_limit(0);
date_default_timezone_set('Asia/Shanghai');
/* 先于 runtime.php 拒绝 Web SAPI：不依赖 register_argc_argv / $_REQUEST 语义。 */
if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit('crontab cann\'t run in web model.please run in cli.');
}
$dir = dirname(__FILE__);
define('SYS_ROOT', $dir);
define('APPLICATON_ROOT', '');
include SYS_ROOT . '/runtime.php';
if ($_SERVER['argv'] == null || $_REQUEST != null) {
	exit('crontab cann\'t run in web model.please run in cli.');
}

/* register_argc_argv=0 的 CLI 环境可能缺失 argc；与上面 argv 判空保持同口径，
 * 缺失时按用法错误退出而不是触发未定义下标告警。 */
if (!isset($_SERVER['argc']) || !is_scalar($_SERVER['argc']) || intval($_SERVER['argc']) < 2) {
	usage();
}

$argv = $_SERVER['argv'];
$program = array_shift($argv);
$action = array_shift($argv);
$result = @apicall('shell', $action, array($argv));

/* 退出码必须反映执行结果：restore / backup / sync_all_vhost 等返回 false 时，
 * 调用方（cron、renew_ssl.sh、apply_all_acme_certs.php）若看到 0 会把失败当成功。
 * 返回 null/其他值的动作保持原语义（视为成功）。 */
exit($result === false ? 1 : 0);

?>