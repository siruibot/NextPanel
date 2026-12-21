<?php
/**
 * 第 134 轮：UI/模板 XSS 收口、运行时低负载缓存、CSRF 同源端口归一化、
 * 下载轮询会话锁释放、HSTS 失败回滚与无障碍文案本地化回归。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;
$GLOBALS['r134_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}
	$GLOBALS['r134_warnings'][] = $errstr;
	return true;
});

function r134_reset_warnings()
{
	$GLOBALS['r134_warnings'] = array();
}

function r134_no_warnings()
{
	return count($GLOBALS['r134_warnings']) === 0;
}

function r134_check($label, $actual, $expected = true)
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

/* 从 runtime.php 源码截取指定函数（与 sso_redirect_test 同款，避免引入整份
 * 运行时的会话/引导副作用），供纯函数行为验证。 */
function r134_extract_fn($src, $name)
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

$runtime = (string) @file_get_contents($web . '/framework/runtime.php');

/* ── 1. 模板 XSS 收口：Host 头/管理员名不再原样回显 ─────────────── */
$mainTpl = (string) @file_get_contents($web . '/admin/view/default/main.html');
$showTpl = (string) @file_get_contents($web . '/admin/view/default/vhostproduct/showVhost.html');
$ftpTpl = (string) @file_get_contents($web . '/vhost/view/default/ftp.html');
r134_check('主页面/站点详情/FTP 页移除 gethostbyname($smarty.server.SERVER_NAME) 裸输出',
	strpos($mainTpl, 'gethostbyname($smarty.server.SERVER_NAME)') === false
	&& strpos($showTpl, 'gethostbyname($smarty.server.SERVER_NAME)') === false
	&& strpos($ftpTpl, 'gethostbyname($smarty.server.SERVER_NAME)') === false
	&& strpos($mainTpl, '{{$server_ip|escape}}') !== false
	&& strpos($showTpl, '{{$server_ip|escape}}') !== false
	&& strpos($ftpTpl, '{{$server_ip|escape}}') !== false);
r134_check('主页面管理员名输出补 escape（防存储型/反射型 XSS）',
	strpos($mainTpl, '{{$role.admin|escape}}') !== false
	&& strpos($mainTpl, '{{$role.admin}}</span>') === false);
$indexCtl = (string) @file_get_contents($web . '/admin/control/index.ctl.php');
$vhostCtl = (string) @file_get_contents($web . '/admin/control/vhost.ctl.php');
$vhIndexCtl = (string) @file_get_contents($web . '/vhost/control/index.ctl.php');
r134_check('控制器统一通过 ep_server_ip_for_display() 赋值 server_ip',
	strpos($indexCtl, "assign('server_ip', ep_server_ip_for_display())") !== false
	&& strpos($vhostCtl, "assign('server_ip', ep_server_ip_for_display())") !== false
	&& strpos($vhIndexCtl, "assign('server_ip', ep_server_ip_for_display())") !== false
	&& strpos($runtime, 'function ep_server_ip_for_display()') !== false);
r134_check('控制器不再直接读取 SERVER_NAME（Host 头不可信）',
	strpos($indexCtl, 'SERVER_NAME') === false
	&& strpos($vhostCtl, 'SERVER_NAME') === false
	&& strpos($vhIndexCtl, 'SERVER_NAME') === false);

/* 行为：ep_server_ip_for_display 对恶意 Host 不产生 HTML 危险字符 */
$fnHost = r134_extract_fn($runtime, 'ep_request_host');
$fnHostname = r134_extract_fn($runtime, 'ep_request_hostname');
$fnServerIp = r134_extract_fn($runtime, 'ep_server_ip_for_display');

if ($fnHost !== '' && $fnHostname !== '' && $fnServerIp !== '') {
	eval($fnHost);
	eval($fnHostname);
	eval($fnServerIp);

	$_SERVER['HTTP_HOST'] = '127.0.0.1:3312';
	$_SERVER['SERVER_NAME'] = '127.0.0.1';
	r134_reset_warnings();
	$ipv4 = ep_server_ip_for_display();
	r134_check('服务器 IP 显示：IPv4 Host 剥离端口后输出', $ipv4 === '127.0.0.1' && r134_no_warnings());

	$_SERVER['HTTP_HOST'] = '[::1]:3312';
	$ipv6 = ep_server_ip_for_display();
	r134_check('服务器 IP 显示：IPv6 字面量保留方括号', $ipv6 === '[::1]');

	/* 同一个 PHP 进程内 static 缓存已命中，验证缓存语义：第二次调用返回一致结果 */
	r134_check('服务器 IP 显示：结果进程内缓存一致', ep_server_ip_for_display() === '[::1]');

	/* Host 过滤器本身直接拒绝含尖括号/引号/空格的恶意 Host（上游第一道闸） */
	$_SERVER['HTTP_HOST'] = '"><script>alert(1)</script>';
	$_SERVER['SERVER_NAME'] = '"><script>alert(1)</script>';
	r134_reset_warnings();
	r134_check('恶意 Host 头（含尖括号/引号）被 ep_request_host 过滤为空',
		ep_request_host() === '' && ep_request_hostname() === '' && r134_no_warnings());
}
else {
	r134_check('runtime 提供 ep_server_ip_for_display 纯函数', false);
}

/* ── 2. 恢复页命令输出：不再拼接 HTML 标签，模板转义展示 ───────────── */
$backupCtl = (string) @file_get_contents($web . '/admin/control/backup.ctl.php');
$restoreTpl = (string) @file_get_contents($web . '/admin/view/default/backup/restore.html');
r134_check('备份恢复命令不再由控制器拼接 HTML（含未闭合 span/font）',
	strpos($backupCtl, "\$cmd = '<span class=\"ep-text-danger\">") === false
	&& strpos($backupCtl, "\$cmd .= '</font>';") === false
	&& strpos($backupCtl, 'escapeshellarg($dir)') !== false
	&& strpos($backupCtl, "\$this->_tpl->assign('cmd', '');") !== false);
r134_check('恢复页由模板输出提示/按钮并以 |escape 展示命令',
	strpos($restoreTpl, '{{$cmd|escape}}') !== false
	&& strpos($restoreTpl, '{{$cmd}}') === false
	&& strpos($restoreTpl, 'data-ep-call="show_vhost"') !== false
	&& strpos($restoreTpl, 'ep-code-panel') !== false
	&& strpos($restoreTpl, '{{if $cmd}}') !== false);

/* ── 3. CSRF 同源校验：默认端口归一化 ──────────────────────────── */
$fnIsHttps = r134_extract_fn($runtime, 'is_https');
$fnOriginHost = r134_extract_fn($runtime, 'csrf_origin_host');
$fnSameOrigin = r134_extract_fn($runtime, 'csrf_same_origin');

if ($fnIsHttps !== '' && $fnOriginHost !== '' && $fnSameOrigin !== '') {
	eval($fnIsHttps);
	eval($fnOriginHost);
	eval($fnSameOrigin);

	function r134_same_origin_case($https, $host, $origin, $referer = '')
	{
		$_SERVER['HTTPS'] = $https ? 'on' : 'off';
		$_SERVER['HTTP_HOST'] = $host;
		unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER']);

		if ($origin !== '') {
			$_SERVER['HTTP_ORIGIN'] = $origin;
		}

		if ($referer !== '') {
			$_SERVER['HTTP_REFERER'] = $referer;
		}

		return csrf_same_origin();
	}

	r134_check('CSRF 同源：HTTP Host 带默认 :80、Origin 不带端口仍判定同源',
		r134_same_origin_case(false, 'panel.example.com:80', 'http://panel.example.com') === true);
	r134_check('CSRF 同源：HTTPS Host 带默认 :443、Origin 不带端口仍判定同源',
		r134_same_origin_case(true, 'panel.example.com:443', 'https://panel.example.com') === true);
	r134_check('CSRF 同源：非默认端口一致放行、不一致拒绝',
		r134_same_origin_case(false, 'panel.example.com:8080', 'http://panel.example.com:8080') === true
		&& r134_same_origin_case(false, 'panel.example.com:8080', 'http://panel.example.com:9090') === false);
	r134_check('CSRF 同源：跨站 Origin 继续拒绝',
		r134_same_origin_case(false, 'panel.example.com', 'https://evil.example') === false);
}
else {
	r134_check('runtime 提供 CSRF 同源判定函数', false);
}

/* ── 4. 低负载缓存：语言链接/选项、移动端 UA 与日志权限 ──────────── */
$fnNormalize = r134_extract_fn($runtime, 'ep_locale_normalize');
$fnSwitch = r134_extract_fn($runtime, 'ep_lang_switch_url');
if ($fnNormalize !== '' && $fnSwitch !== '') {
	eval($fnNormalize);
	eval($fnSwitch);

	$_SERVER['REQUEST_URI'] = '/admin?lang=zh&c=index&a=main';
	$u1 = ep_lang_switch_url('en');
	$u1b = ep_lang_switch_url('zh');
	$_SERVER['REQUEST_URI'] = '/vhost';
	$u2 = ep_lang_switch_url('en');
	r134_check('语言切换链接：保留其它参数、切换语言且请求 URI 缓存按输入隔离',
		$u1 === '/admin?c=index&a=main&lang=en'
		&& $u1b === '/admin?c=index&a=main&lang=zh'
		&& $u2 === '/vhost?lang=en');
}

r134_check('ep_lang_options() 按当前语言+URI 缓存，避免构造/fetch 重复拼接',
	strpos($runtime, "static \$cache = array();") !== false
	&& strpos($runtime, "\$key = \$current . '|' . \$raw_uri;") !== false);

$fnMobile = r134_extract_fn($runtime, 'is_mobile_request');
if ($fnMobile !== '') {
	eval($fnMobile);
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)';
	$_SERVER['HTTP_ACCEPT'] = 'text/html';
	unset($_SERVER['HTTP_X_WAP_PROFILE'], $_SERVER['HTTP_PROFILE'], $_SERVER['ALL_HTTP']);
	r134_reset_warnings();
	$m1 = is_mobile_request();
	$m2 = is_mobile_request();
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)';
	$m3 = is_mobile_request();
	r134_check('is_mobile_request 结果缓存、iPhone 判定与 Windows 排除一致',
		$m1 === true && $m2 === true && $m3 === false && r134_no_warnings());
}

r134_check('ep_log_dir 进程内缓存且 ep_log_error 权限已收敛时不再重复 chmod',
	strpos($runtime, 'function ep_log_dir()') !== false
	&& strpos($runtime, "\$cached = is_dir(\$dir) ? \$dir : '';") !== false
	&& strpos($runtime, "\$log_perms = @fileperms(\$file);") !== false
	&& strpos($runtime, "if (\$log_perms === false || (\$log_perms & 07777) !== 0600) {") !== false
	&& strpos($runtime, 'chmod($file, 0600)') !== false);

r134_check('registerRole 写入客户端 IP 前做 REMOTE_ADDR 存在性/标量守卫',
	strpos($runtime, "\$_SESSION['janbao_role_ip'][\$role] = isset(\$_SERVER['REMOTE_ADDR']) && is_scalar(\$_SERVER['REMOTE_ADDR']) ? strval(\$_SERVER['REMOTE_ADDR']) : '';") !== false);

/* ── 5. 高并发：应用下载轮询释放会话锁 ─────────────────────────── */
$webappCtl = (string) @file_get_contents($web . '/vhost/control/webapp.ctl.php');
r134_check('应用下载状态轮询在远程 WHM 查询前释放文件会话锁并在完成后恢复清理',
	strpos($webappCtl, 'ep_session_release_lock();') !== false
	&& strpos($webappCtl, "if (function_exists('ep_session_start') && ep_session_start()) {") !== false
	&& strpos($webappCtl, "unset(\$_SESSION['webapp_download'][\$key]);") !== false
	&& strpos($webappCtl, 'session_write_close();') !== false);

/* ── 6. HSTS 修改失败回滚 ──────────────────────────────────────── */
$hsts = (string) @file_get_contents($web . '/framework/api/hsts.api.php');
r134_check('HSTS 修改既有策略时新链写入失败按原值回滚，避免静默丢失保护',
	strpos($hsts, "\$old_nodes = \$this->chainNodes(\$found_raw);") !== false
	&& strpos($hsts, "\$old_value = count(\$old_nodes) > 0 ? \$this->chainMarkValue(\$old_nodes[0]) : '';") !== false
	&& strpos($hsts, "\$restore['mark_add_header'] = array('attr' => self::HEADER_NAME, 'val' => \$old_value);") !== false
	&& strpos($hsts, '已回滚原 HSTS 配置') !== false);

/* 行为：用假 Access 模拟「旧链存在 → 删旧成功 → 新链写入失败 → 回滚旧值」 */
if (!function_exists('getRole')) {
	function getRole($role)
	{
		return '';
	}
}

if (!function_exists('load_lib')) {
	function load_lib($file)
	{
		return true;
	}
}

if (!function_exists('notice_cdn_changed')) {
	function notice_cdn_changed($vh = null)
	{
		return true;
	}
}

class R134HstsNode implements ArrayAccess
{
	private $val;

	public function __construct($val)
	{
		$this->val = $val;
	}

	public function offsetExists($k)
	{
		return $k === 'attr' || $k === 'val';
	}

	public function offsetGet($k)
	{
		if ($k === 'attr') {
			return 'Strict-Transport-Security';
		}

		return $k === 'val' ? $this->val : null;
	}

	public function offsetSet($k, $v)
	{
	}

	public function offsetUnset($k)
	{
	}
}

class R134HstsChain
{
	private $val;

	public function __construct($val)
	{
		$this->val = $val;
	}

	public function children()
	{
		return array('mark_add_header' => new R134HstsNode($this->val));
	}
}

if (!class_exists('Access')) {
	class Access
	{
		public static $found = false;
		public static $addResults = array();
		public static $calls = array();

		public function __construct($vh = null, $chain = null)
		{
		}

		public function findChain($table, $name)
		{
			return self::$found;
		}

		public function delChainByName($table, $name)
		{
			self::$calls[] = array('del', $name, '');
			return true;
		}

		public function addChain($table, $arr, $models = array())
		{
			$val = isset($models['mark_add_header']['val']) ? $models['mark_add_header']['val'] : '';
			self::$calls[] = array('add', isset($arr['name']) ? $arr['name'] : '', $val);
			return array_shift(self::$addResults) === true;
		}
	}
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/hsts.api.php';

Access::$found = array(new R134HstsChain('max-age=123'));
Access::$addResults = array(false, true);
Access::$calls = array();
$hstsObj = new HstsAPI();
$resRollback = $hstsObj->toggle(true, array('max_age' => 31536000));
$restored = false;

foreach (Access::$calls as $call) {
	if ($call[0] === 'add' && $call[2] === 'max-age=123') {
		$restored = true;
	}
}

r134_check('HSTS 修改失败：新链写入失败后按原头值回滚并如实返回失败',
	is_array($resRollback) && $resRollback['success'] === false
	&& strpos($resRollback['msg'], '已回滚原 HSTS 配置') !== false
	&& $restored === true);

Access::$found = false;
Access::$addResults = array(false);
Access::$calls = array();
$resFirstFail = $hstsObj->toggle(true, array('max_age' => 31536000));
r134_check('HSTS 首次开启失败：不伪造回滚提示、不虚报成功',
	is_array($resFirstFail) && $resFirstFail['success'] === false
	&& strpos($resFirstFail['msg'], '已回滚') === false
	&& count(Access::$calls) === 2);

/* ── 7. UI 无障碍文案本地化（10 语种键集一致且被模板使用）───────── */
foreach (array('admin/view/default/common/head.html', 'vhost/view/default/common/head.html') as $rel) {
	$t = (string) @file_get_contents($web . '/' . $rel);
	r134_check($rel . ' 在 <html> 注入无障碍文案数据属性',
		strpos($t, 'data-a11y-skip="{{$lang.a11y_skip|') !== false
		&& strpos($t, 'data-a11y-table="{{$lang.a11y_table_scroll|') !== false
		&& strpos($t, 'data-a11y-backtop="{{$lang.a11y_backtop|') !== false);
}

$pubJs = (string) @file_get_contents($web . '/style/public.js');
r134_check('public.js 无障碍文本改为读取 data-a11y-* 并保留中文兜底',
	strpos($pubJs, 'function epA11yLabel(attr, fallback)') !== false
	&& strpos($pubJs, "epA11yLabel('data-a11y-skip', '跳到主要内容')") !== false
	&& strpos($pubJs, "epA11yLabel('data-a11y-table', '数据表格，可左右滚动查看')") !== false
	&& strpos($pubJs, "epA11yLabel('data-a11y-backtop', '返回顶部')") !== false);

$lngOk = true;

foreach (array('en', 'zh', 'zh-TW', 'ja', 'ko', 'es', 'fr', 'de', 'pt', 'ru') as $code) {
	$pack = (string) @file_get_contents($web . '/framework/lng/' . $code . '.lng.php');

	if (strpos($pack, "'a11y_skip' => ") === false
		|| strpos($pack, "'a11y_table_scroll' => ") === false
		|| strpos($pack, "'a11y_backtop' => ") === false) {
		$lngOk = false;
	}
}

r134_check('10 个语言包均提供 a11y_skip / a11y_table_scroll / a11y_backtop', $lngOk);

$mk = (string) @file_get_contents($root . '/Makefile');
r134_check('第 134 轮测试已注册到 Makefile',
	strpos($mk, 'php tests/php/round134_ui_security_runtime_test.php') !== false);

restore_error_handler();
echo 'PHP round134_ui_security_runtime_test: PASS=' . $pass . ' FAIL=' . $fail . "\n";
exit($fail > 0 ? 1 : 0);
