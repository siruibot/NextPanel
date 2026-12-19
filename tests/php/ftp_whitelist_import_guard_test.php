<?php
/**
 * 第 95 轮：白名单 URL 注入收敛 / FTP 认证路径边界 / 过滤导入限额 /
 * 系统信息与首页健壮性 / PHP 模块参数兜底 / MIME 与首页文件校验回归。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function t95_check($label, $actual, $expected = true)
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

$GLOBALS['t95_warnings'] = array();
set_error_handler(function ($errno, $errstr) {
	if (!(error_reporting() & $errno)) {
		return false;
	}

	$GLOBALS['t95_warnings'][] = $errstr;
	return true;
});

function t95_reset_warnings()
{
	$GLOBALS['t95_warnings'] = array();
}

function t95_no_warnings()
{
	return count($GLOBALS['t95_warnings']) === 0;
}

function t95_extract_block($src, $needle)
{
	$pos = strpos($src, $needle);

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

/* ── 1. whitelist.api.php ───────────────────────────────────────── */
require_once $web . '/framework/api.php';
require_once $web . '/framework/api/whitelist.api.php';

$wl = new WhitelistAPI();
$valid_ips = array('1.2.3.4', '203.0.113.7/24', '0.0.0.0/0', '10.0.0.1/32', '2001:db8::1', '2001:db8::/64', '::1/128');
$ip_ok = true;

foreach ($valid_ips as $ip) {
	if ($wl->validateIp($ip) !== true) {
		$ip_ok = false;
	}
}

t95_check('白名单 validateIp 接受合法 IPv4/IPv6/CIDR', $ip_ok);

$bad_ips = array('1.2.3.4/33', '1.2.3.4/-1', '1.2.3.4/abc', '1.2.3', '1.2.3.4;id', '2001:db8::/129', '256.0.0.1', '');
$ip_bad_ok = true;

foreach ($bad_ips as $ip) {
	if ($wl->validateIp($ip) !== false) {
		$ip_bad_ok = false;
	}
}

t95_check('白名单 validateIp 拒绝越界/非法值与注入字符', $ip_bad_ok);

t95_reset_warnings();
t95_check('白名单非标量入参返回 false 且不产生告警',
	$wl->validateIp(array('1.2.3.4')) === false
	&& $wl->validateIp(null) === false
	&& $wl->validateMeth(array('GET')) === false
	&& $wl->validateUrl(array('/x')) === false
	&& t95_no_warnings());

t95_check('白名单 validateMeth 允许方法与反向前缀',
	$wl->validateMeth('GET') === true
	&& $wl->validateMeth('!post') === true
	&& $wl->validateMeth('bad') === false
	&& $wl->validateMeth('') === true);

$url_ok = $wl->validateUrl('/admin') === true
	&& $wl->validateUrl('^/static/.*\.(js|css)$') === true
	&& $wl->validateUrl('/api/v1/') === true
	&& $wl->validateUrl('/foo?x=1') === true;
t95_check('白名单 validateUrl 接受常见路径/正则规则', $url_ok);

$url_bad = $wl->validateUrl('') === false
	&& $wl->validateUrl(str_repeat('a', 2049)) === false
	&& $wl->validateUrl("/a'b") === false
	&& $wl->validateUrl('/a"b') === false
	&& $wl->validateUrl('/a<b') === false
	&& $wl->validateUrl('/a>b') === false
	&& $wl->validateUrl('/a&b') === false
	&& $wl->validateUrl("/a\nb") === false
	&& $wl->validateUrl('/a]]><chain') === false;
t95_check('白名单 validateUrl 拒绝引号/尖括号/&/换行/终止符', $url_bad);

/* ── 2. 公共桩与真实 filterParam ────────────────────────────────── */
if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!function_exists('needRole')) {
	function needRole($role)
	{
	}
}
if (!function_exists('load_lib')) {
	function load_lib($name)
	{
	}
}
if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		return true;
	}
}
if (!function_exists('getRole')) {
	function getRole($role)
	{
		return '';
	}
}
if (!class_exists('Control')) {
	class Control
	{
		public function __construct()
		{
		}

		public function assign($name, $value)
		{
		}

		public function fetch($tpl)
		{
			return '';
		}

		public function display($tpl)
		{
			return '';
		}
	}
}

$runtime_src = (string) @file_get_contents($web . '/framework/runtime.php');
$fp_fn = t95_extract_block($runtime_src, 'function filterParam(');
$strip_fn = t95_extract_block($runtime_src, 'function ep_strip_html_chars(');

if ($fp_fn !== '' && !function_exists('filterParam')) {
	eval($fp_fn);
}

if ($strip_fn !== '' && !function_exists('ep_strip_html_chars')) {
	eval($strip_fn);
}

t95_check('提取并加载真实 filterParam / ep_strip_html_chars', function_exists('filterParam') && function_exists('ep_strip_html_chars'));

$GLOBALS['t95_calls'] = array();
$GLOBALS['t95_merge_ret'] = '(kw)';
$GLOBALS['t95_filter_rows'] = array();
$GLOBALS['t95_chain_content'] = null;
$GLOBALS['t95_add_chain_ok'] = true;
$GLOBALS['t95_setting_get'] = 'php82';
$GLOBALS['t95_sysinfo'] = array();
$GLOBALS['t95_bind_dir'] = false;
$GLOBALS['t95_bind_ok'] = false;

function t95_reset_state()
{
	$GLOBALS['t95_calls'] = array();
	$GLOBALS['t95_merge_ret'] = '(kw)';
	$GLOBALS['t95_filter_rows'] = array();
	$GLOBALS['t95_chain_content'] = null;
	$GLOBALS['t95_add_chain_ok'] = true;
}

function apicall($mod, $func, $args = array())
{
	$GLOBALS['t95_calls'][] = 'api:' . $mod . ':' . $func;

	if ($mod === 'utils' && $func === 'mergeKeyword') {
		return $GLOBALS['t95_merge_ret'];
	}

	if ($mod === 'bind' && $func === 'getBindDir') {
		return $GLOBALS['t95_bind_dir'];
	}

	if ($mod === 'bind' && $func === 'checkBind') {
		return $GLOBALS['t95_bind_ok'];
	}

	return true;
}

function daocall($mod, $func, $args = array())
{
	$GLOBALS['t95_calls'][] = 'dao:' . $mod . ':' . $func;

	if ($mod === 'filter') {
		if ($func === 'listFilter') {
			return $GLOBALS['t95_filter_rows'];
		}

		if ($func === 'addMany' || $func === 'replaceAll') {
			return true;
		}
	}

	if ($mod === 'setting' && $func === 'get') {
		return $GLOBALS['t95_setting_get'];
	}

	return true;
}

if (!class_exists('Access')) {
	class Access
	{
		public function __construct($vh = null, $access = 'request')
		{
		}

		public function delChain($table, $id)
		{
			$GLOBALS['t95_calls'][] = 'delChain:' . $table;
			return true;
		}

		public function addChain($table, $arr, $models = null)
		{
			$GLOBALS['t95_calls'][] = 'addChain:' . $table;
			$GLOBALS['t95_chain_content'] = isset($models['mark_content']['content'])
				? $models['mark_content']['content'] : null;
			return $GLOBALS['t95_add_chain_ok'];
		}
	}
}

function sys_info()
{
	return $GLOBALS['t95_sysinfo'];
}

function is_win()
{
	return false;
}

/* ── 3. admin/control/access.ctl.php ────────────────────────────── */
require_once $web . '/admin/control/access.ctl.php';

$accessRef = new ReflectionClass('AccessControl');
$accessCtl = $accessRef->newInstanceWithoutConstructor();
$mWrite = $accessRef->getMethod('writeFilterChain');
$mApply = $accessRef->getMethod('applyFilterChanges');

if (PHP_VERSION_ID < 80100) {
	$mWrite->setAccessible(true);
	$mApply->setAccessible(true);
}

t95_reset_state();
$GLOBALS['t95_merge_ret'] = '';
$ret_empty = $mWrite->invoke($accessCtl, array('bad'));
t95_check('过滤链 mergeKeyword 空结果 fail-closed 不写空 content',
	$ret_empty === false && $GLOBALS['t95_chain_content'] === null
	&& !in_array('addChain:!deny_filter', $GLOBALS['t95_calls'], true));

t95_reset_state();
$GLOBALS['t95_merge_ret'] = '(bad)';
$ret_ok = $mWrite->invoke($accessCtl, array('bad'));
t95_check('过滤链正常内容写入 mark_content',
	$ret_ok === true && $GLOBALS['t95_chain_content'] === '(bad)'
	&& in_array('addChain:!deny_filter', $GLOBALS['t95_calls'], true));

t95_reset_state();
$big = array();

for ($i = 0; $i < 5001; ++$i) {
	$big[] = 'kw' . $i;
}

$ret_big = $mApply->invoke($accessCtl, $big);
t95_check('过滤导入超过 5000 条直接拒绝且不触库/WHM',
	$ret_big === false && count($GLOBALS['t95_calls']) === 0);

$access_src = (string) @file_get_contents($web . '/admin/control/access.ctl.php');
t95_check('access readFile 限制上传体积/行数/关键词数',
	strpos($access_src, "exit('导入失败：文件过大（最多 2MB）')") !== false
	&& strpos($access_src, "exit('导入失败：文件行数过多（最多 20000 行）')") !== false
	&& strpos($access_src, "exit('导入失败：关键词数量过多（最多 5000 条）')") !== false
	&& strpos($access_src, 'count($lines) > 20000') !== false);
t95_check('access filterFrom 对 DAO 返回 false 兜底为空数组',
	strpos($access_src, "\$keywords = is_array(\$keywords) ? \$keywords : array();") !== false);

/* ── 4. admin/control/index.ctl.php ─────────────────────────────── */
$idx_src = (string) @file_get_contents($web . '/admin/control/index.ctl.php');
$m_sys = t95_extract_block($idx_src, 'public function getSysInfo()');
$m_bind = t95_extract_block($idx_src, 'public function checkBind()');
$m_sys = str_replace('exit(json_encode($sysinfo));', 'return json_encode($sysinfo);', $m_sys);
$m_bind = str_replace('exit(json_encode($json));', 'return json_encode($json);', $m_bind);

if ($m_sys !== '' && $m_bind !== '') {
	eval('class T95AdminIndexControl { ' . $m_sys . ' ' . $m_bind . ' }');
}

t95_reset_warnings();
$GLOBALS['t95_sysinfo'] = false;
$idxOut = class_exists('T95AdminIndexControl') ? (new T95AdminIndexControl())->getSysInfo() : '';
t95_check('admin getSysInfo 在 sys_info 返回 false 时仍输出合法 JSON',
	$idxOut === '{"os":"linux"}' && t95_no_warnings());

t95_reset_warnings();
$GLOBALS['t95_bind_dir'] = false;
$bindOut = class_exists('T95AdminIndexControl') ? (new T95AdminIndexControl())->checkBind() : '';
t95_check('admin checkBind 对 getBindDir 返回 false 干净降级为 400',
	$bindOut === '{"code":400}' && t95_no_warnings());

/* ── 5. modules/php/php.php ─────────────────────────────────────── */
$GLOBALS['safe_dir'] = sys_get_temp_dir() . '/ep_t95_safe/';
require_once $web . '/modules/php/php.php';

t95_reset_warnings();
$GLOBALS['t95_setting_get'] = 'php82';
$GLOBALS['t95_calls'] = array();
php_precreate(array('name' => 'sitepre95'));
t95_check('php_precreate 缺少 resync/default_index 键不产生未定义下标告警',
	t95_no_warnings()
	&& in_array('api:vhost:addInfo', $GLOBALS['t95_calls'], true)
	&& in_array('api:vhost:addInfos', $GLOBALS['t95_calls'], true));

/* ── 6. vhost/control/mime.ctl.php ──────────────────────────────── */
require_once $web . '/vhost/control/mime.ctl.php';

$mimeRef = new ReflectionClass('MimeControl');
$mimeCtl = $mimeRef->newInstanceWithoutConstructor();
$mExt = $mimeRef->getMethod('normalizeExt');
$mType = $mimeRef->getMethod('normalizeMimeType');
$mCache = $mimeRef->getMethod('normalizeCacheTime');

if (PHP_VERSION_ID < 80100) {
	$mExt->setAccessible(true);
	$mType->setAccessible(true);
	$mCache->setAccessible(true);
}

t95_reset_warnings();
$extChecks = $mExt->invoke($mimeCtl, 'php') === 'php'
	&& $mExt->invoke($mimeCtl, 'tar.gz') === 'tar.gz'
	&& $mExt->invoke($mimeCtl, 'a+b-c_d') === 'a+b-c_d'
	&& $mExt->invoke($mimeCtl, 'a,b') === ''
	&& $mExt->invoke($mimeCtl, 'a b') === ''
	&& $mExt->invoke($mimeCtl, 'a/b') === ''
	&& $mExt->invoke($mimeCtl, str_repeat('a', 13)) === ''
	&& $mExt->invoke($mimeCtl, '') === ''
	&& $mExt->invoke($mimeCtl, '..') === '';
t95_check('MIME normalizeExt 校验字符集/长度并拒绝逗号空格斜杠', $extChecks && t95_no_warnings());

$typeChecks = $mType->invoke($mimeCtl, 'text/html') === 'text/html'
	&& $mType->invoke($mimeCtl, 'application/x-javascript') === 'application/x-javascript'
	&& $mType->invoke($mimeCtl, 'text/html&x') === ''
	&& $mType->invoke($mimeCtl, 'text/html"><script>') === ''
	&& $mType->invoke($mimeCtl, str_repeat('a', 65)) === ''
	&& $mType->invoke($mimeCtl, 'invalid') === '';
t95_check('MIME normalizeMimeType 拒绝 &/引号/尖括号/超长/非法值', $typeChecks);

$cacheChecks = $mCache->invoke($mimeCtl, '-5') === 0
	&& $mCache->invoke($mimeCtl, '0') === 0
	&& $mCache->invoke($mimeCtl, '3600') === 3600
	&& $mCache->invoke($mimeCtl, '999999999') === 31536000
	&& $mCache->invoke($mimeCtl, 'abc') === 0;
t95_check('MIME normalizeCacheTime 负数归零并截断到 1 年', $cacheChecks);

$mime_src = (string) @file_get_contents($web . '/vhost/control/mime.ctl.php');
t95_check('MIME mimeAdd/mimeUpdate 共用校验并归一 gzip',
	strpos($mime_src, '$this->normalizeExt(ep_request_str(\'file_ext\'))') !== false
	&& substr_count($mime_src, '$this->normalizeMimeType(ep_request_str(\'mime_type\'))') >= 2
	&& strpos($mime_src, "intval(ep_request_str('gzip')) === 1 ? 1 : 0") !== false);

/* ── 7. pureftp_auth.php 子进程验收 ─────────────────────────────── */
$tmp = rtrim(sys_get_temp_dir(), '/') . '/ep_t95_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);
$db = $tmp . '/vhs.db';

try {
	$pdo = new PDO('sqlite:' . $db);
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$pdo->exec('CREATE TABLE vhost (name TEXT, passwd TEXT, doc_root TEXT, uid INTEGER, gid INTEGER, ftp_connect INTEGER, ftp_usl INTEGER, ftp_dsl INTEGER, ftp_subdir TEXT, ftp INTEGER)');
	$ins = $pdo->prepare('INSERT INTO vhost (name, passwd, doc_root, uid, gid, ftp_connect, ftp_usl, ftp_dsl, ftp_subdir, ftp) VALUES (?,?,?,?,?,?,?,?,?,?)');
	$pwd = md5('pass123');
	$ins->execute(array('site_ok', $pwd, '/home/ftp/s/site_ok/', 1001, 1001, 10, 100, 200, 'wwwroot/sub', 1));
	$ins->execute(array('site_dotdot', $pwd, '/home/ftp/s/site_dotdot', 1002, 1002, 10, 100, 200, '../etc', 1));
	$ins->execute(array('site_nl', $pwd, '/home/ftp/s/site_nl', 1003, 1003, 10, 100, 200, "wwwroot\nend", 1));
	$ins->execute(array('site_rootbad', $pwd, 'relative/root', 1004, 1004, 10, 100, 200, '', 1));
	$ins->execute(array('site_off', $pwd, '/home/ftp/s/site_off', 1005, 1005, 10, 100, 200, '', 0));
}
catch (Throwable $e) {
	$pdo = false;
}

function t95_run_ftp($script, $db, $account, $password)
{
	$spec = array(
		0 => array('pipe', 'r'),
		1 => array('pipe', 'w'),
		2 => array('pipe', 'w'),
	);
	$env = array(
		'AUTHD_ACCOUNT' => $account,
		'AUTHD_PASSWORD' => $password,
		'NEXPANEL_VHS_DB' => $db,
		'PATH' => getenv('PATH') ? getenv('PATH') : '/usr/local/bin:/usr/bin:/bin',
	);
	$proc = @proc_open(array(PHP_BINARY, $script), $spec, $pipes, null, $env);

	if (!is_resource($proc)) {
		return '';
	}

	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]);
	stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($proc);
	return $out;
}

$ftp_script = $root . '/data/kangle/bin/pureftp_auth.php';
$out_ok = $pdo ? t95_run_ftp($ftp_script, $db, 'site_ok', 'pass123') : '';
t95_check('pureftp_auth 合法账号输出正确 dir/uid 并归一化尾斜杠',
	strpos($out_ok, "auth_ok:1\n") === 0
	&& strpos($out_ok, "dir:/home/ftp/s/site_ok/wwwroot/sub/./\n") !== false
	&& strpos($out_ok, "uid:1001\n") !== false
	&& strpos($out_ok, "end\n") !== false);

$out_badpwd = $pdo ? t95_run_ftp($ftp_script, $db, 'site_ok', 'wrong') : '';
t95_check('pureftp_auth 错误口令拒绝', $out_badpwd === "auth_ok:0\nend\n");

$out_dotdot = $pdo ? t95_run_ftp($ftp_script, $db, 'site_dotdot', 'pass123') : '';
$out_nl = $pdo ? t95_run_ftp($ftp_script, $db, 'site_nl', 'pass123') : '';
$out_rootbad = $pdo ? t95_run_ftp($ftp_script, $db, 'site_rootbad', 'pass123') : '';
$out_off = $pdo ? t95_run_ftp($ftp_script, $db, 'site_off', 'pass123') : '';
t95_check('pureftp_auth 拒绝 .. 穿越/换行协议注入/非法 doc_root/停用账号',
	$out_dotdot === "auth_ok:0\nend\n"
	&& $out_nl === "auth_ok:0\nend\n"
	&& $out_rootbad === "auth_ok:0\nend\n"
	&& $out_off === "auth_ok:0\nend\n");

/* ── 8. 其它控制器静态回归 ──────────────────────────────────────── */
$ssi_src = (string) @file_get_contents($web . '/vhost/control/ssi.ctl.php');
t95_check('SSI add 校验空值/顺序号并检查 addInfo 结果',
	strpos($ssi_src, "exit('映射值不能为空')") !== false
	&& strpos($ssi_src, "if (!apicall('vhost', 'addInfo', array(getRole('vhost'), \$name, 3, SSI_MAP, true, \$id)))") !== false
	&& strpos($ssi_src, '$id <= 0 || $id > 9999') !== false);

$idxfile_src = (string) @file_get_contents($web . '/vhost/control/indexfile.ctl.php');
t95_check('indexfile getInfo 判空且首页顺序号限制 1-1000',
	strpos($idxfile_src, '$in = is_array($in) ? $in : array();') !== false
	&& strpos($idxfile_src, '$id <= 0 || $id > 1000') !== false);

$flow_src = (string) @file_get_contents($web . '/vhost/control/flow.ctl.php');
t95_check('vhost flow 对非数组行/t 字段判空，不直接下标访问',
	strpos($flow_src, 'if (!is_array($f)) {') !== false
	&& strpos($flow_src, "isset(\$f['t']) && is_scalar(\$f['t'])") !== false);

/* 清理临时目录 */
if (is_dir($tmp)) {
	foreach (glob($tmp . '/*') as $f) {
		if (is_file($f) || is_link($f)) {
			@unlink($f);
		}
	}

	@rmdir($tmp);
}

restore_error_handler();
printf("\nPHP ftp_whitelist_import_guard_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
