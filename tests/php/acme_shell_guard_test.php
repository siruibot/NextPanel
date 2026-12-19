<?php
/**
 * 第 101 轮：acme 证书部署域名映射缓存/数据库更新失败告警与 shell CLI argc 兜底回归。
 */
$root = dirname(__DIR__, 2);

$pass = 0;
$fail = 0;

function t101_check($label, $actual, $expected = true)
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

$GLOBALS['t101_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t101_warnings'][] = $errstr;
	return true;
});

function t101_extract_function($src, $name)
{
	$pos = strpos($src, 'function ' . $name . '(');

	if ($pos === false) {
		return '';
	}

	$open = strpos($src, '{', $pos);

	if ($open === false) {
		return '';
	}

	$depth = 0;
	$len = strlen($src);

	for ($i = $open; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		elseif ($src[$i] === '}') {
			--$depth;

			if ($depth === 0) {
				return substr($src, $pos, $i - $pos + 1);
			}
		}
	}

	return '';
}

$GLOBALS['t101_calls'] = array();

function daocall($mod, $func, $args = array())
{
	$GLOBALS['t101_calls'][] = $mod . ':' . $func;

	if ($mod === 'vhost' && $func === 'listVhostNotcdn') {
		return array(
			array('name' => 'v1', 'uid' => 1001),
			array('name' => 'v2', 'uid' => 1002),
			array('name' => 'v3', 'uid' => 1003),
			'bad-row',
			array('name' => array('x')),
		);
	}

	if ($mod === 'vhostinfo' && $func === 'getDomain') {
		$vhost = $args[0];

		if ($vhost === 'v1') {
			return array(array('name' => 'a.com'), array('name' => 'A.COM'));
		}

		if ($vhost === 'v2') {
			return array(array('name' => ' b.com '), array('name' => array('bad')));
		}

		return false;
	}

	return true;
}

$acme_src = (string) @file_get_contents($root . '/data/kangle/bin/apply_all_acme_certs.php');
$fn = t101_extract_function($acme_src, 'findVhostByDomain');

if ($fn !== '') {
	eval($fn);
}

$r_a = function_exists('findVhostByDomain') ? findVhostByDomain('A.COM') : null;
$r_b = function_exists('findVhostByDomain') ? findVhostByDomain(' b.com ') : null;
$r_miss = function_exists('findVhostByDomain') ? findVhostByDomain('missing.com') : 'x';
$r_arr = function_exists('findVhostByDomain') ? findVhostByDomain(array('x')) : 'x';

$list_calls = count(array_keys($GLOBALS['t101_calls'], 'vhost:listVhostNotcdn', true));
$domain_calls = count(array_keys($GLOBALS['t101_calls'], 'vhostinfo:getDomain', true));

t101_check('findVhostByDomain 单次构建映射并复用（list 1 次 / 每站点 1 次）',
	is_array($r_a) && isset($r_a['name']) && $r_a['name'] === 'v1'
	&& is_array($r_b) && isset($r_b['name']) && $r_b['name'] === 'v2'
	&& $r_miss === null && $r_arr === null
	&& $list_calls === 1 && $domain_calls === 3);

t101_check('acme 证书部署校验 vhost 数据库更新结果并通知失败',
	strpos($acme_src, "\$upd_ok = daocall('vhost', 'updateVhost', array(\$user['name'], \$arr));") !== false
	&& strpos($acme_src, 'if (!$upd_ok) {') !== false
	&& strpos($acme_src, '证书已替换但更新 vhost 配置失败') !== false
	&& strpos($acme_src, 'WARN: {$domain}: update vhost db failed') !== false);

$shell_src = (string) @file_get_contents($root . '/data/kangle/nodewww/webftp/framework/shell.php');
t101_check('shell CLI 入口对 argc/argv 缺失做标量判空',
	strpos($shell_src, "!isset(\$_SERVER['argc']) || !is_scalar(\$_SERVER['argc']) || intval(\$_SERVER['argc']) < 2") !== false
	&& strpos($shell_src, "\$self = isset(\$_SERVER['argv'][0]) && is_scalar(\$_SERVER['argv'][0])") !== false);

t101_check('本轮测试无 PHP 告警', count($GLOBALS['t101_warnings']) === 0);

restore_error_handler();
printf("\nPHP acme_shell_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
