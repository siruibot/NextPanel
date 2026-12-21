<?php
/**
 * 第 138 轮审计加固回归：CSRF 轮换、php.ini/DNS 主密钥写入、Azure/Vouch 身份头与渲染优化。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
function r138_check($label, $actual)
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

function r138_extract($src, $name)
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

$tmp = rtrim(sys_get_temp_dir(), '/') . '/ep_r138_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);

/* 1. registerRole：权限提升轮换 CSRF token */
$runtime_src = (string) @file_get_contents($web . '/framework/runtime.php');
$role_fn = r138_extract($runtime_src, 'registerRole');
r138_check('registerRole 在权限提升时轮换 CSRF token 并保留会话 ID 轮换',
	$role_fn !== ''
	&& strpos($role_fn, 'session_regenerate_id(true)') !== false
	&& strpos($role_fn, 'unset($_SESSION[CSRF_SESSION_KEY]);') !== false
	&& strpos($role_fn, 'csrf_token();') !== false);

$role_ok = false;
if ($role_fn !== '' && !defined('CSRF_SESSION_KEY')) {
	define('CSRF_SESSION_KEY', '_csrf_token');

	if (!function_exists('csrf_token')) {
		function csrf_token()
		{
			if (!isset($_SESSION['_csrf_token']) || !is_string($_SESSION['_csrf_token'])) {
				$_SESSION['_csrf_token'] = str_repeat('b', 64);
			}
			return $_SESSION['_csrf_token'];
		}
	}

	if (!function_exists('isRole')) {
		function isRole($role)
		{
			return isset($_SESSION['janbao_role'][$role]) && $_SESSION['janbao_role'][$role] !== '';
		}
	}

	eval($role_fn);
	$oldToken = str_repeat('a', 64);
	$_SESSION = array('_csrf_token' => $oldToken);
	$_SERVER['REMOTE_ADDR'] = '203.0.113.138';
	registerRole('admin', 'root');
	$role_ok = isset($_SESSION['janbao_role']['admin'])
		&& $_SESSION['janbao_role']['admin'] === 'root'
		&& isset($_SESSION['_csrf_token'])
		&& strlen($_SESSION['_csrf_token']) === 64
		&& $_SESSION['_csrf_token'] !== $oldToken;
}
r138_check('registerRole 真实执行后新 token 生效且旧 token 失效', $role_ok);

/* 2. PHP CLI 路径请求级缓存 */
$cli_bin = r138_extract($runtime_src, 'ep_php_cli_binary');
$cli_ini = r138_extract($runtime_src, 'ep_php_cli_ini');
r138_check('ep_php_cli_binary / ep_php_cli_ini 按请求静态缓存探测结果',
	$cli_bin !== '' && $cli_ini !== ''
	&& strpos($cli_bin, 'static $bin = null;') !== false
	&& strpos($cli_ini, 'static $ini = null;') !== false
	&& strpos($cli_bin, "if (\$bin !== null) {") !== false
	&& strpos($cli_ini, "if (\$ini !== null) {") !== false);

/* 3. np_ini_write：软链拒绝、umask、独占创建、分块写入 */
$ini_lib = $web . '/framework/lib/phpini.lib.php';
$ini_src = (string) @file_get_contents($ini_lib);
r138_check('np_ini_write 临时文件拒绝软链、umask 收紧并独占创建',
	strpos($ini_src, 'if (@is_link($tmp)) {') !== false
	&& strpos($ini_src, '$old_umask = umask(0077);') !== false
	&& strpos($ini_src, "\$fp = @fopen(\$tmp, 'xb');") !== false
	&& strpos($ini_src, 'while ($written < $len) {') !== false
	&& strpos($ini_src, '@fflush($fp)') !== false);

$ini_ok = false;
if (is_file($ini_lib) && is_dir($tmp)) {
	require_once $ini_lib;
	$ini = $tmp . '/php-test.ini';
	$ret = np_ini_write($ini, "open_basedir = /tmp\n");
	clearstatcache();
	$ini_ok = $ret === true
		&& @file_get_contents($ini) === "open_basedir = /tmp\n"
		&& ((fileperms($ini) & 0777) === 0644)
		&& count(glob($ini . '.tmp.*')) === 0;
}
r138_check('np_ini_write 实际落盘内容完整、最终权限 0644 且无临时文件残留', $ini_ok);

/* 4. DNS 凭据主密钥：拒绝目标软链、保留 umask 独占与分块写入 */
$dns_src = (string) @file_get_contents($web . '/framework/api/dnsapi.api.php');
r138_check('DNS 凭据主密钥拒绝软链并分块校验写入（保持 0177 umask 独占创建）',
	strpos($dns_src, "dns_cred.key';") !== false
	&& strpos($dns_src, 'if (@is_link($f)) {') !== false
	&& strpos($dns_src, 'while ($written < $slen) {') !== false
	&& strpos($dns_src, 'old_umask = @umask(0177)') !== false
	&& strpos($dns_src, "fopen(\$f, 'x')") !== false
	&& strpos($dns_src, '@fflush($fh)') !== false);

/* 5. 安全预设：Azure EasyAuth 令牌存储头 + Vouch Proxy 身份头（Web/CDN 镜像） */
$sec_src = (string) @file_get_contents($web . '/framework/api/secpreset.api.php');
$cdn_src = (string) @file_get_contents($web . '/framework/api/cdnpreset.api.php');
$r138_headers = array(
	'X-MS-TOKEN-AAD-ACCESS-TOKEN' => array('xmstokenaadaccess', 'XMSTOKENAADACCESS'),
	'X-MS-TOKEN-AAD-ID-TOKEN' => array('xmstokenaadid', 'XMSTOKENAADID'),
	'X-MS-TOKEN-AAD-REFRESH-TOKEN' => array('xmstokenaadrefresh', 'XMSTOKENAADREFRESH'),
	'X-MS-TOKEN-AAD-EXPIRES-ON' => array('xmstokenaadexpires', 'XMSTOKENAADEXPIRES'),
	'X-Vouch-User' => array('xvouchuser', 'XVOUCHUSER'),
	'X-Vouch-IdP-Email' => array('xvouchemail', 'XVOUCHEMAIL'),
	'X-Vouch-IdP-Groups' => array('xvouchgroups', 'XVOUCHGROUPS'),
	'X-Vouch-IdP-AccessToken' => array('xvouchaccess', 'XVOUCHACCESS'),
	'X-Vouch-IdP-IdToken' => array('xvouchid', 'XVOUCHID'),
);
$web_ok = true;
$cdn_ok = true;
foreach ($r138_headers as $header => $keys) {
	if (strpos($sec_src, "self::CHAIN_POISON_" . $keys[1] . " => '$header'") === false
		|| strpos($sec_src, "const CHAIN_POISON_" . $keys[1] . " = 'secpreset_poison_" . $keys[0] . "_v1';") === false) {
		$web_ok = false;
	}
	if (strpos($cdn_src, "'" . $keys[0] . "' => array('secpreset_cdn_poison_" . $keys[0] . "_v1', '$header', 'xorig')") === false
		|| strpos($cdn_src, "const CHAIN_POISON_" . $keys[1] . " = 'secpreset_cdn_poison_" . $keys[0] . "_v1';") === false) {
		$cdn_ok = false;
	}
}
r138_check('Web 预设接入 Azure 令牌存储头与 Vouch Proxy 身份头拦截链', $web_ok);
r138_check('CDN 预设镜像接入 Azure 令牌存储头与 Vouch Proxy 身份头拦截链', $cdn_ok);

$add_src = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
r138_check('安全页三处文案同步 Azure 令牌存储头与 Vouch Proxy 身份头',
	substr_count($add_src, 'X-MS-TOKEN-AAD-ACCESS-TOKEN/X-MS-TOKEN-AAD-ID-TOKEN') === 3
	&& substr_count($add_src, 'X-Vouch-IdP-AccessToken/X-Vouch-IdP-IdToken') === 3);

/* 6. UI：主题切换局部重绘图标 + 弹层关闭归还焦点 */
$admin_head = (string) @file_get_contents($web . '/admin/view/default/common/head.html');
$vhost_head = (string) @file_get_contents($web . '/vhost/view/default/common/head.html');
$dialog_src = (string) @file_get_contents($web . '/style/dialog.js');
r138_check('主题按钮仅局部重绘自身图标，弹层销毁时按条件归还打开前焦点',
	strpos($admin_head, 'lucide.createIcons(btn ? { root: btn } : undefined);') !== false
	&& strpos($vhost_head, 'lucide.createIcons(btn ? { root: btn } : undefined);') !== false
	&& strpos($dialog_src, 'this._returnFocus = opener;') !== false
	&& strpos($dialog_src, 'canRestore && returnFocus') !== false
	&& strpos($dialog_src, 'returnFocus.focus({ preventScroll: true });') !== false);

/* 7. 代码质量：webapp 控制器注释无双重编码乱码 */
$webapp_src = (string) @file_get_contents($web . '/vhost/control/webapp.ctl.php');
r138_check('webapp 控制器中文注释编码正常（无 Latin-1 乱码）',
	strpos($webapp_src, '远程调用期间会话已关闭') !== false
	&& preg_match('/[\x{0080}-\x{00ff}]{2,}/u', $webapp_src) !== 1);

/* 清理临时目录 */
foreach ((array) glob($tmp . '/*') as $f) {
	@unlink($f);
}
@rmdir($tmp);

printf("\nPHP round138_audit_hardening_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
