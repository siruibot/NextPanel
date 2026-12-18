<?php
/**
 * tests/php/migrate_php_guard_test.php —— 迁移账号名 / PHP 模块路径参数白名单回归
 *
 * 迁移账号名会进入 root 侧 shell.whm 文本替换命令（system_wget /
 * backup_web_system / mysql_dumpout_sql_system），PHP 版本名会拼进
 * ext/tpl_<version> 与 per-site ini 路径。这里直接提取真实方法/函数验证：
 *   - 单引号、空格、$()、反引号、分号、斜杠、.. 等必须被拒绝；
 *   - 正常站点名（字母数字/下划线/点/连字符）保持放行；
 *   - 非法 PHP 版本名不得进入 tpl_ 路径（回退 cmd:）。
 */
$root = dirname(__DIR__, 2);
$webroot = $root . '/data/kangle/nodewww/webftp';
require_once $webroot . '/framework/lib/pathguard.php';

$pass = 0;
$fail = 0;

function mpg_check($label, $cond, $detail = '')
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

/**
 * 从 PHP 源文件按大括号配对提取指定函数/方法方法体并 eval 到包装类中。
 */
function mpg_extract_method($file, $signature, $class_name)
{
	$src = @file_get_contents($file);
	if (!is_string($src)) {
		return null;
	}

	$start = strpos($src, $signature);
	if ($start === false) {
		return null;
	}

	$open = strpos($src, '{', $start);
	if ($open === false) {
		return null;
	}

	$depth = 0;
	$end = -1;
	$len = strlen($src);

	for ($i = $open; $i < $len; $i++) {
		if ($src[$i] === '{') {
			$depth++;
		}
		elseif ($src[$i] === '}') {
			$depth--;
			if ($depth === 0) {
				$end = $i;
				break;
			}
		}
	}

	if ($end < 0) {
		return null;
	}

	$method = substr($src, $start, $end - $start + 1);
	$method = str_replace('private function', 'public function', $method);
	eval('class ' . $class_name . ' { ' . $method . ' }');
	return $class_name;
}

$valid = array('abc', 'abc_1', 'site-1.example');
$invalid = array("x';id", 'x;id', 'x$(id)', 'x y', '../x', 'x`id`', 'x"y', '', '.hidden', 'a/b', "a\\b", 'a..b');

$ctl = $webroot . '/admin/control/migrate.ctl.php';
$cls = mpg_extract_method($ctl, 'private function _safeMigrateName(', 'MigrateCtlNameProbe');
mpg_check('migrate.ctl 提取 _safeMigrateName 方法', $cls !== null);
if ($cls !== null) {
	$obj = new $cls();
	$ok_valid = true;
	foreach ($valid as $n) {
		if ($obj->_safeMigrateName($n) !== $n) {
			$ok_valid = false;
		}
	}
	mpg_check('migrate.ctl 放行正常账号名', $ok_valid);
	$bad_left = array();
	foreach ($invalid as $n) {
		if ($obj->_safeMigrateName($n) !== '') {
			$bad_left[] = $n;
		}
	}
	mpg_check('migrate.ctl 拒绝 shell 元字符/穿越账号名', count($bad_left) === 0, implode(', ', $bad_left));
}

$api = $webroot . '/framework/api/migrate.api.php';
$cls2 = mpg_extract_method($api, 'private function safeVhostName(', 'MigrateApiNameProbe');
mpg_check('migrate.api 提取 safeVhostName 方法', $cls2 !== null);
if ($cls2 !== null) {
	$obj2 = new $cls2();
	$ok_valid = true;
	foreach ($valid as $n) {
		if ($obj2->safeVhostName($n) !== $n) {
			$ok_valid = false;
		}
	}
	mpg_check('migrate.api 放行正常账号名', $ok_valid);
	$bad_left = array();
	foreach ($invalid as $n) {
		if ($obj2->safeVhostName($n) !== '') {
			$bad_left[] = $n;
		}
	}
	mpg_check('migrate.api 拒绝 shell 元字符/穿越账号名', count($bad_left) === 0, implode(', ', $bad_left));
}

require_once $webroot . '/modules/php/php.php';

mpg_check('php 模块提供版本/站点名校验函数',
	function_exists('php_valid_version_name') && function_exists('php_valid_site_name'));
mpg_check('php 版本名放行 php74/php84',
	php_valid_version_name('php74') && php_valid_version_name('php84') && php_valid_version_name('php100'));
mpg_check('php 版本名拒绝路径/引号/空白',
	!php_valid_version_name('../x') && !php_valid_version_name("php'84")
	&& !php_valid_version_name('php 84') && !php_valid_version_name(''));
mpg_check('php 站点名放行正常名称',
	php_valid_site_name('abc_1') && php_valid_site_name('site-1.example'));
mpg_check('php 站点名拒绝穿越/引号/首点',
	!php_valid_site_name('../x') && !php_valid_site_name("a'b")
	&& !php_valid_site_name('..') && !php_valid_site_name('.hidden') && !php_valid_site_name('a/b'));
$GLOBALS['safe_dir'] = $webroot . '/etc/';
mpg_check('非法 PHP 版本名不进入 tpl_ 路径（回退 cmd:）',
	php_get_handler_prefix('../x') === 'cmd:' && php_get_handler_prefix("php'84") === 'cmd:');

printf("\n----------------------------------------------\n");
printf("PHP migrate_php_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
