<?php
/**
 * 第 126 轮：预设 PHP-CGI/HTTPoxy/云认证头加固与 PHP 可靠性回归。
 *
 * 覆盖：
 *   - Web/CDN 预设新增 HTTPoxy Proxy、主机/Cookie 覆盖与云网关认证伪造头拦截；
 *   - Web/CDN 漏洞利用规则拦截 PHP-CGI 查询串参数注入（含 %ADd 变体）且不误伤普通参数；
 *   - ACME/证书目录 .conf 数组、glob 失败、软链与脏字段守卫；
 *   - 文件清理 glob、迁移节点配置、站点列表脏行与通知 Message-ID CSPRNG；
 *   - 后台安全页文案同步。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

$pass = 0;
$fail = 0;

function r126_check($label, $actual, $expected = true)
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

if (!function_exists('load_lib')) {
	function load_lib($name)
	{
	}
}

if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		return false;
	}
}

require_once $web . '/framework/api.php';
require_once $web . '/framework/lib/whm.lib.php';
require_once $web . '/framework/lib/access.lib.php';

function apicall($module, $method, $args = null)
{
	return $GLOBALS['r126_whm'];
}

$GLOBALS['r126_whm'] = new class {
	public $result = false;
	public function call($call) { return $this->result; }
};
$access = new Access();
r126_check('表列表请求失败默认兼容空数组，严格读取返回失败',
	$access->listTable() === array() && $access->listTable(true) === false);
$reply = $GLOBALS['r126_whm']->result = new WhmResult();
$reply->status = 503;
r126_check('表列表非成功状态不能当作空表', $access->listTable(true) === false);
$reply->status = 200;
r126_check('成功空列表允许首次建表', $access->listTable(true) === array());
$node = new SimpleXMLElement('<table>!sec_preset_deny</table>');
$reply->add('table', $node);
r126_check('严格读取识别 WHM 表名，默认保留原节点',
	$access->listTable(true) === array('!sec_preset_deny') && $access->listTable() === array($node));
$reply->add('table', array());
r126_check('部分表名异常时拒绝使用不完整列表', $access->listTable(true) === false);
$reply->setResult(array('table' => false));
r126_check('列表非数组时严格读取失败', $access->listTable(true) === false);
require_once $web . '/framework/api/secpreset.api.php';
require_once $web . '/framework/api/cdnpreset.api.php';

$sec_src = (string) @file_get_contents($web . '/framework/api/secpreset.api.php');
$cdn_src = (string) @file_get_contents($web . '/framework/api/cdnpreset.api.php');
$tpl_src = (string) @file_get_contents($web . '/admin/view/default/security/add.html');

$newHeaders = array(
	'CHAIN_POISON_PROXY' => array('Proxy', 'secpreset_poison_proxy_v1', 'secpreset_cdn_poison_proxy_v1'),
	'CHAIN_POISON_XHOSTHDR' => array('X-Host', 'secpreset_poison_xhosthdr_v1', 'secpreset_cdn_poison_xhosthdr_v1'),
	'CHAIN_POISON_XHTTPHOSTOVERRIDE' => array('X-HTTP-Host-Override', 'secpreset_poison_xhttphostoverride_v1', 'secpreset_cdn_poison_xhttphostoverride_v1'),
	'CHAIN_POISON_XORIGCOOKIE' => array('X-Original-Cookie', 'secpreset_poison_xorigcookie_v1', 'secpreset_cdn_poison_xorigcookie_v1'),
	'CHAIN_POISON_XFWDCOOKIE' => array('X-Forwarded-Cookie', 'secpreset_poison_xfwdcookie_v1', 'secpreset_cdn_poison_xfwdcookie_v1'),
	'CHAIN_POISON_XURLSCHEME' => array('X-Url-Scheme', 'secpreset_poison_xurlscheme_v1', 'secpreset_cdn_poison_xurlscheme_v1'),
	'CHAIN_POISON_XAUTHREQEMAIL' => array('X-Auth-Request-Email', 'secpreset_poison_xauthreqemail_v1', 'secpreset_cdn_poison_xauthreqemail_v1'),
	'CHAIN_POISON_XAUTHREQGROUPS' => array('X-Auth-Request-Groups', 'secpreset_poison_xauthreqgroups_v1', 'secpreset_cdn_poison_xauthreqgroups_v1'),
	'CHAIN_POISON_XFWDGROUPS' => array('X-Forwarded-Groups', 'secpreset_poison_xfwdgroups_v1', 'secpreset_cdn_poison_xfwdgroups_v1'),
	'CHAIN_POISON_XFWDROLES' => array('X-Forwarded-Roles', 'secpreset_poison_xfwdroles_v1', 'secpreset_cdn_poison_xfwdroles_v1'),
	'CHAIN_POISON_XMSPRINCIPAL' => array('X-MS-CLIENT-PRINCIPAL', 'secpreset_poison_xmsprincipal_v1', 'secpreset_cdn_poison_xmsprincipal_v1'),
	'CHAIN_POISON_XMSPRINCIPALID' => array('X-MS-CLIENT-PRINCIPAL-ID', 'secpreset_poison_xmsprincipalid_v1', 'secpreset_cdn_poison_xmsprincipalid_v1'),
	'CHAIN_POISON_XAMZNOIDC' => array('X-Amzn-Oidc-Data', 'secpreset_poison_xamznoidc_v1', 'secpreset_cdn_poison_xamznoidc_v1'),
	'CHAIN_POISON_XAMZNTOKEN' => array('X-Amzn-Oidc-Access-Token', 'secpreset_poison_xamzntoken_v1', 'secpreset_cdn_poison_xamzntoken_v1'),
	'CHAIN_POISON_XGOOGIAP' => array('X-Goog-IAP-JWT-Assertion', 'secpreset_poison_xgoogiap_v1', 'secpreset_cdn_poison_xgoogiap_v1'),
	'CHAIN_POISON_XGOOGAUTHUSER' => array('X-Goog-Authenticated-User-Email', 'secpreset_poison_xgoogauthuser_v1', 'secpreset_cdn_poison_xgoogauthuser_v1'),
);
$headersOk = true;

foreach ($newHeaders as $const => $def) {
	if (strpos($sec_src, "const $const = '" . $def[1] . "';") === false
		|| strpos($cdn_src, "const $const = '" . $def[2] . "';") === false
		|| strpos($sec_src, "=> '" . $def[0] . "'") === false
		|| strpos($cdn_src, "'" . $def[2] . "', '" . $def[0] . "'") === false) {
		$headersOk = false;
	}
}

r126_check('Web/CDN 预设新增 HTTPoxy/主机/Cookie/云认证伪造头常量与规则', $headersOk);

$sec = new SecpresetAPI();
$cdn = new CdnpresetAPI();
$webRe = '~' . $sec->exploitPattern() . '~i';
$cdnRe = '~' . $cdn->exploitPattern() . '~i';

$phpCgiCases = array(
	'?-d+allow_url_include%3d1+-d+auto_prepend_file%3dphp://input',
	'%ADd+auto_prepend_file=php://input',
	'%2Dd+auto_prepend_file%3Dphp://input',
	'allow_url_include=1',
	'auto_append_file=php://input',
);
$phpCgiMiss = array();
$cdnMiss = array();

foreach ($phpCgiCases as $payload) {
	if (preg_match($webRe, $payload) !== 1) {
		$phpCgiMiss[] = $payload;
	}
	if (preg_match($cdnRe, $payload) !== 1) {
		$cdnMiss[] = $payload;
	}
}

r126_check('Web 预设漏洞利用规则拦截 PHP-CGI 查询串参数注入', empty($phpCgiMiss));
r126_check('CDN 预设漏洞利用规则拦截 PHP-CGI 查询串参数注入', empty($cdnMiss));

$benign = array('hello world', 'color=blue', 'order_id=12345', 'normal-value', 'auto_prepend_file', '?d=1&allow=on');
$falsePositives = array();

foreach ($benign as $value) {
	if (preg_match($webRe, $value) === 1 || preg_match($cdnRe, $value) === 1) {
		$falsePositives[] = $value;
	}
}

r126_check('新增 PHP-CGI 规则不误伤普通参数与正文', empty($falsePositives));
r126_check('安全页文案同步 HTTPoxy 与 PHP-CGI 参数注入能力',
	strpos($tpl_src, 'Proxy（HTTPoxy）') !== false
	&& strpos($tpl_src, 'PHP-CGI 查询串参数注入') !== false
	&& strpos($tpl_src, 'X-MS-CLIENT-PRINCIPAL') !== false
	&& strpos($tpl_src, 'X-Goog-IAP-JWT-Assertion') !== false);

/* ── PHP 可靠性守卫 ─────────────────────────────────────────────── */
$acme_src = (string) @file_get_contents($web . '/admin/control/acmessl.ctl.php');
$cert_src = (string) @file_get_contents($web . '/api/control/cert.ctl.php');
$fm_src = (string) @file_get_contents($web . '/framework/api/filemanager.api.php');
$mig_src = (string) @file_get_contents($web . '/admin/control/migrate.ctl.php');
$vh_src = (string) @file_get_contents($web . '/admin/control/vhost.ctl.php');
$notify_src = (string) @file_get_contents($web . '/framework/api/notify.api.php');

r126_check('ACME 证书目录解析防范 glob 失败/数组 conf/软链/非法域名',
	strpos($acme_src, 'if (is_array($confs))') !== false
	&& strpos($acme_src, "!is_array(\$conf) || !isset(\$conf['Le_Domain']) || !is_scalar(\$conf['Le_Domain'])") !== false
	&& strpos($acme_src, 'if (is_link($domainDir) || !is_dir($domainDir))') !== false
	&& strpos($acme_src, "preg_match('/^(\\*\\.)?[A-Za-z0-9]") !== false
	&& strpos($acme_src, "is_scalar(\$conf['Le_API'])") !== false
	&& strpos($acme_src, "is_scalar(\$conf['Le_CertCreateTimeStr'])") !== false);
r126_check('证书 API 目录扫描跳过软链并标量化配置字段',
	strpos($cert_src, 'if (is_array($confs))') !== false
	&& strpos($cert_src, 'if (is_link($certDir) || !is_dir($certDir))') !== false
	&& strpos($cert_src, "is_scalar(\$conf['Le_CertCreateTimeStr'])") !== false
	&& strpos($cert_src, "is_scalar(\$conf['Le_NextRenewTimeStr'])") !== false);
r126_check('文件管理器清理临时目录对 glob 失败降级',
	strpos($fm_src, '$files = @glob($dir . \'/*\');') !== false
	&& strpos($fm_src, 'if (is_array($files))') !== false);
r126_check('迁移 SQL 恢复对缺失/数组 node_cfg 与脏 db_quota 守卫',
	strpos($mig_src, "isset(\$GLOBALS['node_cfg']['localhost']) && is_array(\$GLOBALS['node_cfg']['localhost'])") !== false
	&& strpos($mig_src, '$db_passwd_cfg') !== false
	&& strpos($mig_src, '$db_user_cfg') !== false
	&& strpos($mig_src, "!isset(\$vh_info['db_quota'])") !== false);
r126_check('站点列表对脏行/缺失 product_id 与产品配置守卫',
	strpos($vh_src, "isset(\$list[\$i]['product_id']) && is_scalar(\$list[\$i]['product_id'])") !== false
	&& strpos($vh_src, "is_array(\$product) && isset(\$product['id']) && is_scalar(\$product['id'])") !== false);
r126_check('通知 Message-ID 使用 CSPRNG 生成',
	strpos($notify_src, "bin2hex(random_bytes(16)) . '.ep@' . \$host") !== false
	&& strpos($notify_src, 'md5(uniqid(strval(rand()), true))') === false);

echo 'PHP preset_phpcgi_proxy_reliability_test: PASS=' . $pass . ' FAIL=' . $fail . "\n";
exit($fail > 0 ? 1 : 0);
