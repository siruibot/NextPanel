<?php
/**
 * 第 137 轮审计加固回归：写文件窗口收紧、登录节流、SSO 片段保留、预设 Kong 头与模板转义。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r137_check($label, $actual)
{
	global $pass, $fail;
	if ($actual === true) {
		++$pass;
		echo '[PASS] ' . $label . "\n";
	}
	else {
		++$fail;
		echo '[FAIL] ' . $label . "\n";
	}
}

function r137_extract($src, $name)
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

$tmp = rtrim(sys_get_temp_dir(), '/') . '/ep_r137_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);

/* 1. ep_write_file_atomic：软链拒绝 + umask 收紧 + 调用后恢复原 umask */
$runtime_src = (string) @file_get_contents($web . '/framework/runtime.php');
$aw_fn = r137_extract($runtime_src, 'ep_write_file_atomic');
r137_check('ep_write_file_atomic 创建前检查软链并以 umask(0077) 独占打开、随后恢复',
	$aw_fn !== ''
	&& strpos($aw_fn, 'if (@is_link($tmp)) {') !== false
	&& strpos($aw_fn, '$old_umask = umask(0077);') !== false
	&& strpos($aw_fn, "\$fp = @fopen(\$tmp, 'xb');") !== false
	&& strpos($aw_fn, 'umask($old_umask);') !== false);

if ($aw_fn !== '' && !function_exists('ep_write_file_atomic')) {
	eval($aw_fn);
}

$aw_ok = false;
if (function_exists('ep_write_file_atomic') && is_dir($tmp)) {
	$saved_umask = umask(0022);
	$target = $tmp . '/secret.conf';
	$ret = ep_write_file_atomic($target, 'round137-secret', 0600);
	$after = umask($saved_umask);
	clearstatcache();
	$aw_ok = $ret === true
		&& @file_get_contents($target) === 'round137-secret'
		&& ((fileperms($target) & 0777) === 0600)
		&& $after === 0022
		&& count(glob($tmp . '/secret.conf.tmp.*')) === 0;
}
r137_check('ep_write_file_atomic 写入 0600 内容完整且恢复调用前 umask', $aw_ok);

/* 2. UtilsAPI::writeConfig：随机临时名 + 软链拒绝 + 创建即 0600 */
if (!class_exists('API')) {
	class API
	{
	}
}

require_once $web . '/framework/api/utils.api.php';
$utils_src = (string) @file_get_contents($web . '/framework/api/utils.api.php');
r137_check('writeConfig 临时文件拒绝软链、umask 收紧并独占创建',
	strpos($utils_src, 'if (@is_link($tmp)) {') !== false
	&& strpos($utils_src, '$old_umask = umask(0077);') !== false
	&& strpos($utils_src, "\$fp = @fopen(\$tmp, 'xb');") !== false
	&& strpos($utils_src, 'umask($old_umask);') !== false);

$wc_ok = false;
if (is_dir($tmp)) {
	$utils = new UtilsAPI();
	$ok_write = $utils->writeConfig(array(array('name' => 'alpha', 'v' => '1')), 'name', 'r137', $tmp . '/');
	$file = $tmp . '/r137.cfg.php';
	clearstatcache();
	$content = @file_get_contents($file);
	$wc_ok = $ok_write === true && is_string($content)
		&& strpos($content, "\$GLOBALS['r137_cfg']['alpha']") !== false
		&& ((fileperms($file) & 0777) === 0600)
		&& count(glob($tmp . '/r137.cfg.php.tmp.*')) === 0;
}
r137_check('writeConfig 正常写入 0600 配置且无临时文件残留', $wc_ok);

/* 3. 登录节流：软链拒绝、umask、分块写入 + 真实计数生效 */
$guard_src = (string) @file_get_contents($web . '/framework/login_guard.php');
r137_check('login_guard 计数文件拒绝软链、umask 收紧并分块写入',
	strpos($guard_src, 'if (@is_link($file)) {') !== false
	&& strpos($guard_src, '$old_umask = umask(0077);') !== false
	&& strpos($guard_src, "\$fp = @fopen(\$file, 'c+');") !== false
	&& strpos($guard_src, 'while ($written < $plen) {') !== false);

$guard_lib = $web . '/framework/login_guard.php';
$guard_ok = false;
if (is_dir($tmp) && is_file($guard_lib)) {
	$GLOBALS['safe_dir'] = $tmp . '/';
	$_SERVER['REMOTE_ADDR'] = '203.0.113.137';
	require_once $guard_lib;
	for ($i = 0; $i < 3; ++$i) {
		ep_login_guard_fail('round137');
	}
	$blocked = ep_login_guard_check('round137', 3, 300);
	$gfile = $tmp . '/login_guard/' . sha1('round137|203.0.113.137');
	$gperm = is_file($gfile) ? (fileperms($gfile) & 0777) : -1;
	ep_login_guard_clear('round137');
	$cleared = ep_login_guard_check('round137', 3, 300);
	$guard_ok = $blocked > 0 && $cleared === 0 && $gperm === 0600;
}
r137_check('login_guard 真实计数触发锁定、清除后解锁且文件权限为 0600', $guard_ok);

/* 4. 验证码错误计入登录节流、登录成功及时释放会话锁并结束请求 */
$admin_sess = (string) @file_get_contents($web . '/admin/control/session.ctl.php');
$vhost_sess = (string) @file_get_contents($web . '/vhost/control/session.ctl.php');
$admin_cap = strpos($admin_sess, "if (\$img_expected === '' || \$img_input === '' || \$img_input !== \$img_expected) {");
$admin_cap_body = $admin_cap !== false ? substr($admin_sess, $admin_cap, 400) : '';
$vhost_cap = strpos($vhost_sess, "if (\$img_expected === '' || \$img_input === '' || \$img_input !== \$img_expected) {");
$vhost_cap_body = $vhost_cap !== false ? substr($vhost_sess, $vhost_cap, 400) : '';
r137_check('管理端与站点端验证码失败均计入 ep_login_guard_fail',
	strpos($admin_cap_body, "ep_login_guard_fail('admin');") !== false
	&& strpos($admin_cap_body, '$this->_noteLoginFail();') !== false
	&& strpos($vhost_cap_body, "ep_login_guard_fail('vhost');") !== false);

$vhost_login_pos = strpos($vhost_sess, "public function login()");
$vhost_login_body = $vhost_login_pos !== false ? substr($vhost_sess, $vhost_login_pos, 5000) : '';
$v_sw = strpos($vhost_login_body, 'session_write_close();');
$v_loc = strpos($vhost_login_body, "header('Location: index.php');");
$v_exit = strpos($vhost_login_body, 'exit();', $v_loc !== false ? $v_loc : 0);
$admin_loc = strrpos($admin_sess, "header('Location: index.php');");
$admin_exit = $admin_loc !== false ? strpos($admin_sess, 'exit();', $admin_loc) : false;
r137_check('站点/管理端登录成功后落盘释放会话锁并 exit 结束请求',
	$v_sw !== false && $v_loc !== false && $v_exit !== false && $v_sw < $v_loc
	&& $admin_loc !== false && $admin_exit !== false && ($admin_exit - $admin_loc) < 60);

/* 5. SSO #fragment 参数保留与禁 Referer */
$admin_sso = (string) @file_get_contents($web . '/admin/control/sso.ctl.php');
$vhost_sso = (string) @file_get_contents($web . '/vhost/control/sso.ctl.php');
r137_check('SSO 跳转把一次性密钥插在 #fragment 之前并显式禁止缓存/Referer',
	strpos($admin_sso, "\$hash = strpos(\$safe, '#');") !== false
	&& strpos($vhost_sso, "\$hash = strpos(\$safe, '#');") !== false
	&& strpos($vhost_sess, "\$hash = strpos(\$url, '#');") !== false
	&& strpos($admin_sso, "rawurlencode(\$sess_key) . \$frag") !== false
	&& strpos($admin_sso, "header('Referrer-Policy: no-referrer');") !== false
	&& strpos($vhost_sso, "header('Referrer-Policy: no-referrer');") !== false);

/* 6. 安全预设：Web/CDN 镜像新增 Kong 网关身份头 + 文案同步 */
$sec_src = (string) @file_get_contents($web . '/framework/api/secpreset.api.php');
$cdn_src = (string) @file_get_contents($web . '/framework/api/cdnpreset.api.php');
$add_src = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
$kong = array(
	'X-Consumer-Username' => array('xconsumerusername', 'XCONSUMERUSERNAME'),
	'X-Consumer-ID' => array('xconsumerid', 'XCONSUMERID'),
	'X-Consumer-Custom-ID' => array('xconsumercustomid', 'XCONSUMERCUSTOMID'),
	'X-Credential-Username' => array('xcredentialusername', 'XCREDENTIALUSERNAME'),
	'X-Credential-Identifier' => array('xcredentialidentifier', 'XCREDENTIALIDENTIFIER'),
	'X-Anonymous-Consumer' => array('xanonymousconsumer', 'XANONYMOUSCONSUMER'),
);
$web_kong_ok = true;
$cdn_kong_ok = true;
foreach ($kong as $header => $keys) {
	if (strpos($sec_src, "self::CHAIN_POISON_" . $keys[1] . " => '$header'") === false
		|| strpos($sec_src, "const CHAIN_POISON_" . $keys[1] . " = 'secpreset_poison_" . $keys[0] . "_v1';") === false) {
		$web_kong_ok = false;
	}
	$cdn_needle = "'" . $keys[0] . "' => array('secpreset_cdn_poison_" . $keys[0] . "_v1', '$header', 'xorig')";
	if (strpos($cdn_src, $cdn_needle) === false
		|| strpos($cdn_src, "const CHAIN_POISON_" . $keys[1] . " = 'secpreset_cdn_poison_" . $keys[0] . "_v1';") === false) {
		$cdn_kong_ok = false;
	}
}
r137_check('Web 预设接入 Kong 消费者身份头拦截链并聚合 xorig 特性', $web_kong_ok);
r137_check('CDN 预设镜像接入 Kong 消费者身份头拦截链',
	$cdn_kong_ok
	&& substr_count($add_src, 'X-Consumer-Username/X-Consumer-ID/X-Consumer-Custom-ID') === 3);

/* 7. 模板剩余未转义输出收口 + 站点下载会话锁 */
$rec_src = (string) @file_get_contents($web . '/admin/view/default/record/pagelist.html');
$cert_src = (string) @file_get_contents($web . '/admin/view/default/certdeploy/list.html');
$kf_src = (string) @file_get_contents($web . '/vhost/view/default/kfinfo.html');
r137_check('分页排序/证书状态/模板版本输出全部 escape 且无裸输出',
	strpos($rec_src, '{{$order|escape}}') !== false
	&& strpos($rec_src, '{{$order}}') === false
	&& strpos($cert_src, '{{$status|escape}}') !== false
	&& strpos($cert_src, '{{$status}}') === false
	&& strpos($kf_src, '{{$subtemplete|escape}}') !== false
	&& strpos($kf_src, '{{$subtemplete}}') === false);

$shell_src = (string) @file_get_contents($web . '/vhost/control/shell.ctl.php');
$wget_pos = strpos($shell_src, 'public function wget()');
$wget_body = $wget_pos !== false ? substr($shell_src, $wget_pos, 3000) : '';
$w_rel = strpos($wget_body, 'ep_session_release_lock();');
$w_call = strpos($wget_body, '$this->whmshell(');
r137_check('站点 wget 在公网解析/远程调用前释放会话锁，下载期间不阻塞同浏览器请求',
	$w_rel !== false && $w_call !== false && $w_rel < $w_call);

/* 清理临时目录 */
if (is_dir($tmp)) {
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($tmp, RecursiveDirectoryIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ($it as $f) {
		if ($f->isDir()) {
			@rmdir($f->getPathname());
		}
		else {
			@unlink($f->getPathname());
		}
	}
	@rmdir($tmp);
}

printf("\nPHP round137_audit_hardening_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
