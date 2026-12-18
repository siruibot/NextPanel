<?php
/**
 * 站点删除事务化与 phpini 清理路径白名单回归（安全性 / 可靠性）。
 *
 * 1) vhost.api::del() 原忽略 delAllInfo/delVhost 返回值：数据库异常时仍销毁
 *    kangle 配置/phpini 并返回成功，留下引擎已删但库仍在的不一致站点。现两步
 *    删除放同一事务，失败回滚中止。
 * 2) 删除后 unlink /vhs/kangle/phpini/php-<name>.ini 直接用 $name 拼路径：
 *    DA/API 直传含 `../` 的站点名可让 root 删除目录外 .ini 文件。现经
 *    ep_vhost_safe_name() 白名单校验后才拼路径。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';
$runtime = (string) @file_get_contents($web . '/framework/runtime.php');
$api = (string) @file_get_contents($web . '/framework/api/vhost.api.php');

$pass = 0;
$fail = 0;
function vdg_check($label, $actual, $expected = true)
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

$fn = '';
$start = strpos($runtime, 'function ep_vhost_safe_name(');

if ($start !== false) {
	$open = strpos($runtime, '{', $start);

	if ($open !== false) {
		$depth = 0;
		$len = strlen($runtime);

		for ($i = $open; $i < $len; ++$i) {
			if ($runtime[$i] === '{') {
				++$depth;
			}
			else if ($runtime[$i] === '}') {
				--$depth;

				if ($depth === 0) {
					$fn = substr($runtime, $start, $i - $start + 1);
					break;
				}
			}
		}
	}
}

vdg_check('runtime 定义 ep_vhost_safe_name()', $fn !== '');

if ($fn !== '') {
	eval($fn);
	vdg_check('普通站点名保留', ep_vhost_safe_name('site123') === 'site123');
	vdg_check('含大写/点/下划线/短横线保留', ep_vhost_safe_name('Site_1.a-b') === 'Site_1.a-b');
	vdg_check('前后空白 trim', ep_vhost_safe_name(' site1 ') === 'site1');
	vdg_check('穿越/斜杠/引号/数组被拒',
		ep_vhost_safe_name('../etc') === ''
		&& ep_vhost_safe_name('a/b') === ''
		&& ep_vhost_safe_name("a'b") === ''
		&& ep_vhost_safe_name("a\nb") === ''
		&& ep_vhost_safe_name(array('site')) === '');
	vdg_check('空/超长/点开头被拒',
		ep_vhost_safe_name('') === ''
		&& ep_vhost_safe_name(str_repeat('a', 65)) === ''
		&& ep_vhost_safe_name('.hidden') === '');
}

vdg_check('vhost.api 站点信息与站点行删除走事务并检查失败',
	strpos($api, "daocall('vhostinfo', 'delAllInfo', array(\$name)) === false") !== false
	&& strpos($api, "daocall('vhost', 'delVhost', array(\$name)) === false") !== false
	&& strpos($api, "daocall('vhost', 'commit', array()) === false") !== false
	&& strpos($api, "daocall('vhost', 'rollback', array())") !== false);
vdg_check('vhost.api 删除 phpini 前经 ep_vhost_safe_name 白名单',
	strpos($api, '$safe_name = ep_vhost_safe_name($name);') !== false
	&& strpos($api, "@unlink('/vhs/kangle/phpini/php-'.\$safe_name.'.ini');") !== false
	&& strpos($api, "@unlink('/vhs/kangle/phpini/php-'.\$name.'.ini');") === false);

printf("\nPHP vhost_delete_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
