<?php
/**
 * 第 127 轮：PHP / MySQL / phpMyAdmin 官方安全补丁自动同步后台一键开关回归。
 *
 * 覆盖：
 *   - runtime ep_security_patch_status() 读取共享状态缓存、默认开启与 env 回落；
 *   - HostApi getAutoPatchStatus()/setAutoPatch()/resolveProjectDir() 安全接线；
 *   - SecurityControl addFrom() 状态回显与 toggleAutoPatch() POST/锁释放/审计/参数净化；
 *   - 安全页视图一键开关表单与 escaping；
 *   - phpMyAdmin 独立运行目录（runtime/）入口、配置写入与 .gitignore；
 *   - 默认开启策略：.env.example、install/upgrade/np/uninstall 调度接线；
 *   - CSRF 强制清单纳入 security.toggleAutoPatch。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function sap_check($label, $actual, $expected = true)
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

function sap_extract_fn($src, $name)
{
	$start = strpos($src, 'function ' . $name . '(');
	if ($start === false) {
		return '';
	}
	$open = strpos($src, '{', $start);
	if ($open === false) {
		return '';
	}
	$depth = 0;
	$len = strlen($src);
	for ($i = $open; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		else if ($src[$i] === '}') {
			--$depth;
			if ($depth === 0) {
				return substr($src, $start, $i - $start + 1);
			}
		}
	}
	return '';
}

$tmp = rtrim(sys_get_temp_dir(), '/') . '/np_autopatch_' . getmypid() . '_' . substr(md5(uniqid('', true)), 0, 8);
@mkdir($tmp, 0700, true);

/* ── 1. runtime 状态读取函数 ───────────────────────────────── */
$runtime_src = (string) @file_get_contents($web . '/framework/runtime.php');
$fn = sap_extract_fn($runtime_src, 'ep_security_patch_status');
sap_check('runtime.php 定义 ep_security_patch_status()', $fn !== '');
if ($fn !== '') {
	eval($fn);
}

$GLOBALS['safe_dir'] = $tmp . '/safe-empty';
@mkdir($GLOBALS['safe_dir'], 0700, true);
putenv('SECURITY_PATCH_SYNC');
putenv('PHP_SECURITY_SYNC');
putenv('MYSQL_SECURITY_SYNC');
putenv('PHPMYADMIN_SECURITY_SYNC');
$st = ep_security_patch_status();
sap_check('无状态缓存且无 env 时默认全部开启',
	$st['enabled'] === true && $st['php'] === true && $st['mysql'] === true
	&& $st['phpmyadmin'] === true && $st['schedule'] === 'unknown'
	&& $st['last_state'] === 'never');

putenv('SECURITY_PATCH_SYNC=0');
$st = ep_security_patch_status();
sap_check('容器 env SECURITY_PATCH_SYNC=0 时回落为关闭',
	$st['enabled'] === false && $st['php'] === false && $st['mysql'] === false && $st['phpmyadmin'] === false);
putenv('SECURITY_PATCH_SYNC=1');
putenv('PHP_SECURITY_SYNC=0');
$st = ep_security_patch_status();
sap_check('组件 env PHP_SECURITY_SYNC=0 时仅 PHP 关闭',
	$st['enabled'] === true && $st['php'] === false && $st['mysql'] === true && $st['phpmyadmin'] === true);
putenv('SECURITY_PATCH_SYNC');
putenv('PHP_SECURITY_SYNC');
putenv('MYSQL_SECURITY_SYNC');
putenv('PHPMYADMIN_SECURITY_SYNC');

@mkdir($GLOBALS['safe_dir'] . '/.ep-cache', 0700, true);
$cache = $GLOBALS['safe_dir'] . '/.ep-cache/security-patch-status';
@file_put_contents($cache, implode("\n", array(
	'TIME=2026-12-20T04:45:01+08:00',
	'ENABLED=1',
	'PHP=1',
	'MYSQL=1',
	'PHPMYADMIN=1',
	'SCHEDULE=cron',
	'SCHEDULE_TIME=04:45',
	'LAST_STATE=success',
	'LAST_TIME=2026-12-20T04:45:01+08:00',
	'LAST_MESSAGE=PHP=ok; MySQL=ok; phpMyAdmin=updated 5.2.3 -> 5.2.4',
	'PHP_STATE=ok',
	'PHP_MESSAGE=PHP-FPM 运行时已满足官方安全基线',
	'MYSQL_STATE=ok',
	'MYSQL_VERSION=8.4.13',
	'MYSQL_MESSAGE=MySQL 官方安全镜像已检查并保持最新（8.4.13）',
	'PMA_STATE=updated',
	'PMA_VERSION=5.2.4',
	'PMA_MESSAGE=phpMyAdmin 官方安全补丁已同步：5.2.3 -> 5.2.4',
	'EVIL_KEY=ignored',
	'BROKEN_LINE',
)) . "\n");
$st = ep_security_patch_status();
sap_check('读取共享状态缓存字段与版本/消息',
	$st['enabled'] === true && $st['schedule'] === 'cron' && $st['schedule_time'] === '04:45'
	&& $st['last_state'] === 'success' && $st['mysql_version'] === '8.4.13'
	&& $st['pma_state'] === 'updated' && $st['pma_version'] === '5.2.4'
	&& strpos($st['pma_message'], '5.2.3 -> 5.2.4') !== false);

@file_put_contents($cache, "ENABLED=0\nPHP=0\nMYSQL=1\nPHPMYADMIN=0\nSCHEDULE=missing\nLAST_STATE=failed\nLAST_MESSAGE=错误信息\n");
$st = ep_security_patch_status();
sap_check('缓存显示关闭与失败状态可正确解析',
	$st['enabled'] === false && $st['php'] === false && $st['mysql'] === true
	&& $st['phpmyadmin'] === false && $st['schedule'] === 'missing'
	&& $st['last_state'] === 'failed');

/* ── 2. 控制器与视图 ───────────────────────────────────────── */
if (!function_exists('needRole')) {
	function needRole($role)
	{
	}
}
if (!class_exists('Control')) {
	class Control
	{
		public $_tpl;

		public function __construct()
		{
		}

		public function require_post()
		{
			$GLOBALS['sap_post'] = isset($GLOBALS['sap_post']) ? $GLOBALS['sap_post'] + 1 : 1;
		}
	}
}
if (!function_exists('imageCreate')) {
	function imageCreate()
	{
	}
}
if (!function_exists('ep_request_str')) {
	function ep_request_str($key, $default = '', $src = null, $trim = true)
	{
		if ($src === null) {
			$src = $_REQUEST;
		}
		if (!is_array($src) || !isset($src[$key]) || !is_scalar($src[$key])) {
			return $default;
		}
		$v = strval($src[$key]);
		return $trim ? trim($v) : $v;
	}
}
if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['sap_lock'] = isset($GLOBALS['sap_lock']) ? $GLOBALS['sap_lock'] + 1 : 1;
		return true;
	}
}
if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
		$GLOBALS['sap_audit'][] = array($module, $action, $target, $result, $detail);
		return true;
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		if ($module === 'setting' && $method === 'getAll') {
			return array();
		}
		return true;
	}
}
if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['sap_apicalls'][] = array($module, $method, $args);
		$mode = isset($GLOBALS['sap_api_mode']) ? $GLOBALS['sap_api_mode'] : 'ok';

		if ($mode === 'fail') {
			return array('success' => false, 'msg' => '宿主脚本执行失败：权限不足');
		}
		if ($mode === 'false') {
			return false;
		}
		return array('success' => true, 'enabled' => !empty($args[0]), 'msg' => 'ok');
	}
}

require_once $web . '/admin/control/security.ctl.php';

class SapStubTpl
{
	public $vars = array();

	public function assign($name, $value = null)
	{
		$this->vars[$name] = $value;
		return true;
	}

	public function fetch($name)
	{
		return 'TPL:' . $name;
	}
}

@file_put_contents($cache, implode("\n", array(
	'ENABLED=1', 'PHP=1', 'MYSQL=1', 'PHPMYADMIN=1', 'SCHEDULE=cron', 'SCHEDULE_TIME=04:45',
	'LAST_STATE=success', 'LAST_TIME=2026-12-20T04:45:01+08:00', 'LAST_MESSAGE=完成',
	'PHP_STATE=ok', 'PHP_MESSAGE=基线通过',
	'MYSQL_STATE=ok', 'MYSQL_VERSION=8.4.13', 'MYSQL_MESSAGE=已是最新',
	'PMA_STATE=updated', 'PMA_VERSION=5.2.4', 'PMA_MESSAGE=已同步 5.2.3 -> 5.2.4',
)) . "\n");
$ctl = new SecurityControl();
$ctl->_tpl = new SapStubTpl();
$ret = $ctl->addFrom();
$v = $ctl->_tpl->vars;
sap_check('addFrom 回显自动补丁开关/调度/状态/组件版本',
	$ret === 'TPL:security/add.html'
	&& $v['auto_patch_enabled'] === 1 && $v['auto_patch_php'] === 1
	&& $v['auto_patch_mysql'] === 1 && $v['auto_patch_phpmyadmin'] === 1
	&& $v['auto_patch_schedule'] === 'cron 定时任务'
	&& $v['auto_patch_time'] === '04:45'
	&& $v['auto_patch_last_state'] === '成功'
	&& $v['auto_patch_mysql_version'] === '8.4.13'
	&& $v['auto_patch_pma_state'] === '已更新'
	&& $v['auto_patch_pma_version'] === '5.2.4');

/* toggle 开启 */
$GLOBALS['sap_apicalls'] = array();
$GLOBALS['sap_audit'] = array();
$GLOBALS['sap_post'] = 0;
$GLOBALS['sap_lock'] = 0;
$GLOBALS['sap_api_mode'] = 'ok';
$_REQUEST = array('enabled' => '1');
$ctl = new SecurityControl();
$ctl->_tpl = new SapStubTpl();
$ret = $ctl->toggleAutoPatch();
sap_check('toggleAutoPatch 开启：POST/释放锁/调用 host.setAutoPatch(true)/审计 success',
	$ret === 'TPL:security/add.html'
	&& $GLOBALS['sap_post'] === 1 && $GLOBALS['sap_lock'] === 1
	&& count($GLOBALS['sap_apicalls']) === 1
	&& $GLOBALS['sap_apicalls'][0][0] === 'host'
	&& $GLOBALS['sap_apicalls'][0][1] === 'setAutoPatch'
	&& $GLOBALS['sap_apicalls'][0][2] === array(true)
	&& $GLOBALS['sap_audit'][0][1] === 'toggleAutoPatch'
	&& $GLOBALS['sap_audit'][0][2] === 'on'
	&& $GLOBALS['sap_audit'][0][3] === 'success'
	&& strpos($ctl->_tpl->vars['msg'], '已开启') !== false);

/* toggle 关闭 */
$GLOBALS['sap_apicalls'] = array();
$GLOBALS['sap_audit'] = array();
$GLOBALS['sap_post'] = 0;
$GLOBALS['sap_lock'] = 0;
$_REQUEST = array('enabled' => '0');
$ctl = new SecurityControl();
$ctl->_tpl = new SapStubTpl();
$ctl->toggleAutoPatch();
sap_check('toggleAutoPatch 关闭：参数为 false 且审计 target=off',
	$GLOBALS['sap_apicalls'][0][2] === array(false)
	&& $GLOBALS['sap_audit'][0][2] === 'off'
	&& $GLOBALS['sap_audit'][0][3] === 'success'
	&& strpos($ctl->_tpl->vars['msg'], '已关闭') !== false);

/* 数组入参不得误判为开启 */
$GLOBALS['sap_apicalls'] = array();
$_REQUEST = array('enabled' => array('1'));
$ctl = new SecurityControl();
$ctl->_tpl = new SapStubTpl();
$ctl->toggleAutoPatch();
sap_check('enabled[] 数组入参按关闭处理，不会误开启',
	$GLOBALS['sap_apicalls'][0][2] === array(false));

/* 宿主接口失败 */
$GLOBALS['sap_apicalls'] = array();
$GLOBALS['sap_audit'] = array();
$GLOBALS['sap_api_mode'] = 'fail';
$_REQUEST = array('enabled' => '1');
$ctl = new SecurityControl();
$ctl->_tpl = new SapStubTpl();
$ctl->toggleAutoPatch();
sap_check('宿主接口失败时返回错误提示并记 error 审计',
	$GLOBALS['sap_audit'][0][3] === 'error'
	&& strpos($ctl->_tpl->vars['msg'], '宿主脚本执行失败') !== false);

/* 视图与 API 源码断言 */
$view_src = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
sap_check('安全页视图包含一键开关表单、隐藏 enabled、CSRF 与转义输出',
	strpos($view_src, 'a=toggleAutoPatch') !== false
	&& strpos($view_src, 'name="enabled"') !== false
	&& strpos($view_src, '一键关闭自动同步') !== false
	&& strpos($view_src, '一键开启自动同步') !== false
	&& strpos($view_src, '{{$csrf_field}}') !== false
	&& strpos($view_src, '{{$auto_patch_last_message|escape}}') !== false
	&& strpos($view_src, '官方安全补丁自动同步（PHP / MySQL / phpMyAdmin）') !== false);

$host_src = (string) @file_get_contents($web . '/framework/api/host.api.php');
sap_check('HostApi 实现状态读取/一键开关/项目目录安全解析',
	strpos($host_src, 'public function getAutoPatchStatus()') !== false
	&& strpos($host_src, 'public function setAutoPatch($enabled)') !== false
	&& strpos($host_src, 'private function resolveProjectDir()') !== false
	&& strpos($host_src, 'com.docker.compose.project.working_dir') !== false
	&& strpos($host_src, "'#^/[A-Za-z0-9._/-]+$#'") !== false
	&& strpos($host_src, "'cd ' . escapeshellarg(\$dir)") !== false
	&& strpos($host_src, '--set-enabled') !== false
	&& strpos($host_src, "auditHost('setAutoPatch'") !== false);

$ctl_src = (string) @file_get_contents($web . '/admin/control/security.ctl.php');
sap_check('安全控制器接入状态回显与 toggleAutoPatch 动作',
	strpos($ctl_src, "ep_security_patch_status()") !== false
	&& strpos($ctl_src, 'public function toggleAutoPatch()') !== false
	&& strpos($ctl_src, "apicall('host', 'setAutoPatch'") !== false);

sap_check('CSRF 强制清单纳入 security.toggleAutoPatch',
	strpos($runtime_src, "'toggleAutoPatch' => CSRF_REAUTH_NONE") !== false);

/* ── 3. phpMyAdmin 独立运行目录接线 ─────────────────────────── */
$index_src = (string) @file_get_contents($root . '/data/kangle/nodewww/dbadmin/index.php');
sap_check('dbadmin 入口优先跳转 runtime/ 并回退 mysql/',
	strpos($index_src, "is_file(__DIR__ . '/runtime/index.php') ? 'runtime/' : 'mysql/'") !== false);

$nodes_src = (string) @file_get_contents($web . '/admin/control/nodes.ctl.php');
sap_check('nodes.ctl 配置写入当前生效 phpMyAdmin 目录（runtime 优先）',
	strpos($nodes_src, "is_file(\$phpmyadmin_base . '/runtime/index.php') ? \$phpmyadmin_base . '/runtime' : \$phpmyadmin_base . '/mysql'") !== false);

sap_check('ep_phpmyadmin_available 同时识别 runtime/（含版本文件校验）与内置 mysql/',
	strpos($runtime_src, "\$mysql_ok = is_file(\$dbadmin_base . '/mysql/index.php');") !== false
	&& strpos($runtime_src, "\$runtime_ok = is_file(\$dbadmin_base . '/runtime/index.php')") !== false
	&& strpos($runtime_src, "&& is_file(\$dbadmin_base . '/runtime/libraries/classes/Version.php');") !== false
	&& strpos($runtime_src, "\$available = \$mysql_ok || \$runtime_ok;") !== false);

$gitignore = (string) @file_get_contents($root . '/.gitignore');
sap_check('.gitignore 忽略 phpMyAdmin 运行期目录 runtime/',
	strpos($gitignore, 'data/kangle/nodewww/dbadmin/runtime/') !== false);

$panel_src = (string) @file_get_contents($root . '/lib/panel.sh');
sap_check('panel_vendor_check 能识别 runtime/ 并给出重新同步提示',
	strpos($panel_src, 'data/kangle/nodewww/dbadmin/runtime') !== false
	&& strpos($panel_src, 'tools/security-patch-sync.sh --apply') !== false);

/* ── 4. 默认开启策略与安装/升级/巡检/卸载接线 ───────────────── */
$env_example = (string) @file_get_contents($root . '/.env.example');
sap_check('.env.example 默认开启三组件安全补丁同步',
	strpos($env_example, 'SECURITY_PATCH_SYNC=1') !== false
	&& strpos($env_example, 'PHP_SECURITY_SYNC=1') !== false
	&& strpos($env_example, 'MYSQL_SECURITY_SYNC=1') !== false
	&& strpos($env_example, 'PHPMYADMIN_SECURITY_SYNC=1') !== false
	&& strpos($env_example, 'SECURITY_PATCH_SYNC_TIME=04:45') !== false);

$install_src = (string) @file_get_contents($root . '/install.sh');
sap_check('install.sh 默认开启并安装安全补丁同步调度',
	strpos($install_src, 'SECURITY_PATCH_SYNC_ON=1') !== false
	&& strpos($install_src, 'tools/security-patch-sync.sh --install-schedule') !== false
	&& strpos($install_src, 'SECURITY_PATCH_SYNC=$SECURITY_PATCH_SYNC_ON') !== false);

$upgrade_src = (string) @file_get_contents($root . '/upgrade.sh');
$np_src = (string) @file_get_contents($root . '/np.sh');
$uninstall_src = (string) @file_get_contents($root . '/uninstall.sh');
sap_check('upgrade/np/uninstall 均接线安全补丁同步调度',
	strpos($upgrade_src, 'tools/security-patch-sync.sh --install-schedule') !== false
	&& strpos($np_src, 'tools/security-patch-sync.sh" --install-schedule') !== false
	&& strpos($uninstall_src, 'nextpanel-security-patch.timer') !== false
	&& strpos($uninstall_src, 'tools/security-patch-sync.sh --remove-schedule') !== false);

$tool_src = (string) @file_get_contents($root . '/tools/security-patch-sync.sh');
sap_check('统一同步脚本实现 PHP/MySQL/phpMyAdmin 与调度开关',
	strpos($tool_src, 'tools/php-security-sync.sh') !== false
	&& strpos($tool_src, 'build --pull mysql') !== false
	&& strpos($tool_src, 'phpMyAdmin-${latest}-all-languages.tar.gz') !== false
	&& strpos($tool_src, 'sha256sum') !== false
	&& strpos($tool_src, '--set-enabled') !== false
	&& strpos($tool_src, '--install-schedule') !== false
	&& strpos($tool_src, 'runtime') !== false);

@unlink($cache);
@rmdir($GLOBALS['safe_dir'] . '/.ep-cache');
@rmdir($GLOBALS['safe_dir']);
@rmdir($tmp);

echo 'PHP security_auto_patch_test: PASS=' . $pass . ' FAIL=' . $fail . "\n";
exit($fail > 0 ? 1 : 0);
