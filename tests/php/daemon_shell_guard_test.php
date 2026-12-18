<?php
/**
 * 特权 shell 参数注入与缓存清理 URL 边界回归（安全 / 可靠性）。
 *
 * 1) process.api.php::daemon() 生成的 easypanel_shell.whm 模板把
 *    ${arg1}..${arg5} 原样替换进 <command> 由节点 shell 解析。
 *    cdnPrimary::daemon_sync() 会传入站点名或 '~'+清理 URL（站点用户在
 *    cacheclean 入口可控），旧实现原样 addParam：URL 路径中的 ;、$()、
 *    反引号可在 system 权限下执行任意命令。现只接受 arg1..arg5 并统一
 *    escapeshellarg，shell 解析后 shell.php 仍收到原始参数值。
 * 2) vhost.api.php::cleanCacheUrlAllowed() 在 $vh 为空时提前返回 true，
 *    跳过 is_scalar/空白/控制字符校验；现先校验标量与空白再放行内部调用。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function dsg_check($label, $actual, $expected = true)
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

function dsg_extract_function($src, $name)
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

function dsg_cleanup($dir)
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
				dsg_cleanup($p);
			}
		}

		closedir($dh);
	}

	@rmdir($dir);
}

/* 捕获 trigger_error，避免预期拒绝分支污染输出 */
$GLOBALS['dsg_errors'] = array();
set_error_handler(function ($no, $str) {
	$GLOBALS['dsg_errors'][] = strval($str);
	return true;
});

$tmp = sys_get_temp_dir() . '/ep_dsg_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp . '/safe', 0700, true);
@mkdir($tmp . '/webadmin', 0700, true);
@file_put_contents($tmp . '/webadmin/easypanel_shell.whm', '<whm/>');
$GLOBALS['safe_dir'] = $tmp . '/safe/';

class WhmCall
{
	public $package = '';
	public $callName = '';
	public $params = array();

	public function __construct($package = '', $callName = '')
	{
		$this->package = $package;
		$this->callName = $callName;
	}

	public function addParam($name, $value)
	{
		$this->params[$name] = $value;
	}

	public function getCallName()
	{
		return $this->callName;
	}
}

class DsgWhmRecorder
{
	public $calls = array();

	public function call($call)
	{
		$this->calls[] = $call;
		return true;
	}
}

$GLOBALS['dsg_whm'] = new DsgWhmRecorder();

function apicall($mod, $func, $args = array())
{
	if ($mod === 'nodes' && $func === 'makeWhm') {
		return $GLOBALS['dsg_whm'];
	}

	return true;
}

function daocall($mod, $func, $args = array())
{
	if ($mod === 'vhostinfo' && $func === 'getDomain') {
		return $GLOBALS['dsg_domains'];
	}

	return true;
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/process.api.php';

$proc = new ProcessApi();

/* 1. shell_call 白名单仍生效，非法调用不创建 WhmCall */
$GLOBALS['dsg_whm']->calls = array();
$r = $proc->daemon('evil_sh', array('arg1' => 'x'));

dsg_check('daemon 拒绝白名单外 shell_call 且不触发 WHM',
	$r === false && count($GLOBALS['dsg_whm']->calls) === 0
	&& in_array('shell_call not allowed: evil_sh', $GLOBALS['dsg_errors'], true));

/* 2. 注入载荷经 escapeshellarg 包裹，非标量/未知键被丢弃 */
$payload1 = '~example.com/;touch ' . escapeshellarg($tmp . '/pwned');
$payload2 = '$(touch ' . escapeshellarg($tmp . '/pwned2') . ')';
$payload3 = "a'b\"c d";
$stdin = "~example.com/;echo hi\n";
$GLOBALS['dsg_whm']->calls = array();

$ret = $proc->daemon('cdn_sync', array(
	'arg1' => $payload1,
	'arg2' => $payload2,
	'arg3' => $payload3,
	'arg4' => array('nested'),
	'arg6' => 'dropped_key',
	0 => 'int_key',
), $stdin);

$call = isset($GLOBALS['dsg_whm']->calls[0]) ? $GLOBALS['dsg_whm']->calls[0] : null;
dsg_check('daemon 正常创建 merge WhmCall（带 stdin 时走 merge）',
	$ret === true && $call !== null && $call->callName === 'merge'
	&& isset($call->params['shell_call']) && $call->params['shell_call'] === 'cdn_sync'
	&& isset($call->params['-']) && $call->params['-'] === $stdin);

dsg_check('daemon 注入载荷参数全部 escapeshellarg 包裹，非标量降级为空串',
	$call !== null
	&& isset($call->params['arg1'])
	&& $call->params['arg1'] === escapeshellarg($payload1)
	&& isset($call->params['arg2'])
	&& $call->params['arg2'] === escapeshellarg($payload2)
	&& isset($call->params['arg3'])
	&& $call->params['arg3'] === escapeshellarg($payload3)
	&& isset($call->params['arg4'])
	&& $call->params['arg4'] === escapeshellarg(''));

dsg_check('daemon 丢弃 arg1..arg5 之外的参数键（含整型键）',
	$call !== null && !isset($call->params['arg6']) && !array_key_exists(0, $call->params));

/* 3. 用真实 /bin/sh 解析拼出的命令片段：参数保持原值且不执行注入命令 */
$shell_platform_ok = is_executable('/bin/sh');
$shell_out = '';
$shell_code = 1;

if ($shell_platform_ok && $call !== null) {
	$cmd = 'printf "%s|%s|" ' . $call->params['arg1'] . ' ' . $call->params['arg2'];
	$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
	$p = @proc_open(array('/bin/sh', '-c', $cmd), $spec, $pipes);

	if (is_resource($p)) {
		fclose($pipes[0]);
		$shell_out = stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$shell_code = proc_close($p);
	}
}

dsg_check('escapeshellarg 参数经真实 shell 解析后仍还原原值且不执行注入命令',
	!$shell_platform_ok
	|| ($shell_code === 0 && $shell_out === $payload1 . '|' . $payload2 . '|'
		&& !file_exists($tmp . '/pwned') && !file_exists($tmp . '/pwned2')));

/* 4. 无 stdin 时仍走 daemon 模板且站点名参数被转义 */
$GLOBALS['dsg_whm']->calls = array();
$proc->daemon('cdn_sync', array('arg1' => '+site;id'));
$call2 = isset($GLOBALS['dsg_whm']->calls[0]) ? $GLOBALS['dsg_whm']->calls[0] : null;

dsg_check('daemon 无 stdin 走 daemon 模板且站点名参数被转义',
	$call2 !== null && $call2->callName === 'daemon'
	&& isset($call2->params['arg1']) && $call2->params['arg1'] === escapeshellarg('+site;id'));

/* 5. 源码断言：参数白名单与转义接线仍在 */
$proc_src = (string) @file_get_contents($web . '/framework/api/process.api.php');

dsg_check('process.api 模板参数白名单 + escapeshellarg 接线',
	strpos($proc_src, "static \$arg_keys = array('arg1', 'arg2', 'arg3', 'arg4', 'arg5');") !== false
	&& strpos($proc_src, "escapeshellarg(is_scalar(\$v) ? strval(\$v) : '')") !== false
	&& strpos($proc_src, '${shell_call} ${arg1} ${arg2} ${arg3} ${arg4} ${arg5}') !== false);

/* 6. cleanCacheUrlAllowed 内部调用也先做标量/空白校验 */
$vhost_src = (string) @file_get_contents($web . '/framework/api/vhost.api.php');
$cc_code = dsg_extract_function($vhost_src, 'cleanCacheUrlAllowed');

if ($cc_code !== '') {
	eval('class DsgCleanCacheProbe { public ' . $cc_code . ' }');
}

$cc = class_exists('DsgCleanCacheProbe', false) ? new DsgCleanCacheProbe() : null;
$GLOBALS['dsg_domains'] = array(
	array('name' => 'example.com'),
	array('name' => '*.wild.com'),
);

dsg_check('提取 cleanCacheUrlAllowed 方法体', $cc !== null);

if ($cc !== null) {
	dsg_check('cleanCacheUrlAllowed 正常域名/相对主机/通配域名放行',
		$cc->cleanCacheUrlAllowed('https://example.com/a?x=1&y=2', 'demo') === true
		&& $cc->cleanCacheUrlAllowed('example.com/path', 'demo') === true
		&& $cc->cleanCacheUrlAllowed('https://other.wild.com/x', 'demo') === true);

	dsg_check('cleanCacheUrlAllowed 拒绝其它站点域名/通配后缀欺骗',
		$cc->cleanCacheUrlAllowed('https://evil.com/x', 'demo') === false
		&& $cc->cleanCacheUrlAllowed('https://wild.com/x', 'demo') === false
		&& $cc->cleanCacheUrlAllowed('https://other.wild.com.evil/x', 'demo') === false);

	dsg_check('cleanCacheUrlAllowed 非标量/空白/控制字符在 vh=null 时同样拒绝',
		$cc->cleanCacheUrlAllowed('https://anything/x', null) === true
		&& $cc->cleanCacheUrlAllowed('', null) === false
		&& $cc->cleanCacheUrlAllowed('   ', null) === false
		&& $cc->cleanCacheUrlAllowed("https://a/b\nc", null) === false
		&& $cc->cleanCacheUrlAllowed(array('x'), null) === false
		&& $cc->cleanCacheUrlAllowed(null, null) === false);

	dsg_check('cleanCacheUrlAllowed 用户侧拒绝数组/空白 URL',
		$cc->cleanCacheUrlAllowed(array('x'), 'demo') === false
		&& $cc->cleanCacheUrlAllowed('https://example.com/a b', 'demo') === false);
}

$pos_scalar = strpos($vhost_src, "if (!is_scalar(\$url)) {\r\n\t\t\treturn false;\r\n\t\t}");
$pos_nulls = strpos($vhost_src, "if (\$vh === null || \$vh === '') {");

dsg_check('源码中 cleanCacheUrlAllowed 先校验 is_scalar 再判断空 vh',
	$pos_scalar !== false && $pos_nulls !== false && $pos_scalar < $pos_nulls);

restore_error_handler();
dsg_cleanup($tmp);

printf("\nPHP daemon_shell_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
