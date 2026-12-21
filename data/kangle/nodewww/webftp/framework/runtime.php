<?php
// 路径段安全解析：全站 require，零依赖纯函数，统一收敛 '..' 穿越判定，
// 供 PHP 单元测试直接覆盖（见 tests/php/path_test.php）。
require_once __DIR__ . '/lib/pathguard.php';
// 远程 URL 安全校验：零依赖纯函数，统一收敛 SSRF 判定，
// 供 PHP 单元测试直接覆盖（见 tests/php/url_test.php）。
require_once __DIR__ . '/lib/urlguard.php';
// MySQL 口令经 0600 option file 传递，避免进入 sh/客户端 argv。
require_once __DIR__ . '/lib/mysqlcnf.php';
// 证书/私钥成对原子替换（随机临时/备份名 + 失败恢复旧证书对）。
require_once __DIR__ . '/lib/certpair.php';
require_once __DIR__ . '/lib/httpclient.php';

/**
 * 语言注册表：代码 => 元数据。
 *
 * en / zh 为历史代码，保持向后兼容（cookie、链接、模板判断）；
 * zh-TW 及其它语言为国际化扩展项。任何新增语言只需在此登记，
 * 再放一个同名 .lng.php 语言包即可被自动加载。
 *
 * @return array
 */
function ep_locale_registry()
{
	static $registry = null;

	if ($registry !== null) {
		return $registry;
	}

	$registry = array(
		'en'    => array('native' => 'English',    'label' => 'English',    'short' => 'EN', 'html' => 'en',    'dir' => 'ltr'),
		'zh'    => array('native' => '简体中文',   'label' => '简体中文',   'short' => '简', 'html' => 'zh-CN', 'dir' => 'ltr'),
		'zh-TW' => array('native' => '繁體中文',   'label' => '繁體中文',   'short' => '繁', 'html' => 'zh-TW', 'dir' => 'ltr'),
		'ja'    => array('native' => '日本語',     'label' => '日本語',     'short' => 'JA', 'html' => 'ja',    'dir' => 'ltr'),
		'ko'    => array('native' => '한국어',     'label' => '한국어',     'short' => 'KO', 'html' => 'ko',    'dir' => 'ltr'),
		'es'    => array('native' => 'Español',    'label' => 'Español',    'short' => 'ES', 'html' => 'es',    'dir' => 'ltr'),
		'fr'    => array('native' => 'Français',   'label' => 'Français',   'short' => 'FR', 'html' => 'fr',    'dir' => 'ltr'),
		'de'    => array('native' => 'Deutsch',    'label' => 'Deutsch',    'short' => 'DE', 'html' => 'de',    'dir' => 'ltr'),
		'pt'    => array('native' => 'Português',  'label' => 'Português',  'short' => 'PT', 'html' => 'pt',    'dir' => 'ltr'),
		'ru'    => array('native' => 'Русский',    'label' => 'Русский',    'short' => 'RU', 'html' => 'ru',    'dir' => 'ltr'),
	);

	return $registry;
}

/**
 * 把任意语言标签归一到注册表代码。
 *
 * 兼容 zh-CN / zh_CN / zh-Hant-TW / en-US / pt-BR 等写法；
 * 无法识别时返回空串，由调用方决定是否继续回退。
 *
 * @param mixed $tag
 * @return string
 */
function ep_locale_normalize($tag)
{
	if (!is_scalar($tag)) {
		return '';
	}

	$tag = strtolower(trim(strval($tag)));
	$tag = str_replace('_', '-', $tag);

	if ($tag === '') {
		return '';
	}

	if (strpos($tag, 'zh') === 0) {
		/* 繁体优先：hant / tw / hk / mo 均视为繁体中文。 */
		if (preg_match('/(hant|tw|hk|mo)/', $tag)) {
			return 'zh-TW';
		}

		return 'zh';
	}

	foreach (array('en', 'ja', 'ko', 'es', 'fr', 'de', 'pt', 'ru') as $code) {
		if (strpos($tag, $code) === 0) {
			return $code;
		}
	}

	return '';
}

/**
 * 当前界面语言。
 *
 * 优先级：?lang= → cookie ep_lang → Accept-Language → 默认 en。
 * 通过查询串显式切换时写回 cookie，后续请求无需重复带参数。
 *
 * @return string 语言注册表中的代码
 */
function ep_locale()
{
	static $locale = null;

	if ($locale !== null) {
		return $locale;
	}

	$registry = ep_locale_registry();

	if (isset($_GET['lang'])) {
		$want = ep_locale_normalize($_GET['lang']);

		if ($want !== '' && isset($registry[$want])) {
			$locale = $want;

			if (!headers_sent()) {
				$secure = function_exists('is_https') && is_https();

				if (PHP_VERSION_ID >= 70300) {
					setcookie('ep_lang', $want, array(
						'expires' => time() + 31536000,
						'path' => '/',
						'httponly' => true,
						'samesite' => 'Lax',
						'secure' => $secure,
					));
				}
				else {
					/* PHP 5.x / 7.0-7.2 不支持数组式选项，退回经典签名。 */
					setcookie('ep_lang', $want, time() + 31536000, '/', '', $secure, true);
				}
			}

			return $locale;
		}
	}

	if (isset($_COOKIE['ep_lang'])) {
		$want = ep_locale_normalize($_COOKIE['ep_lang']);

		if ($want !== '' && isset($registry[$want])) {
			return $locale = $want;
		}
	}

	/* Accept-Language 只自动匹配英文与中文（简/繁）：默认始终落在英文或中文，
	 * 其余语言由顶栏菜单或 ?lang= 显式选择，避免部分翻译的语言被静默启用。 */
	$accept = isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? strval($_SERVER['HTTP_ACCEPT_LANGUAGE']) : '';

	if ($accept !== '') {
		foreach (explode(',', $accept) as $part) {
			$part = trim($part);
			$semi = strpos($part, ';');

			if ($semi !== false) {
				$part = substr($part, 0, $semi);
			}

			$want = ep_locale_normalize($part);

			if ($want !== '' && isset($registry[$want]) && ($want === 'en' || strpos($want, 'zh') === 0)) {
				return $locale = $want;
			}
		}
	}

	return $locale = 'en';
}

/**
 * 当前语言是否属于中文（简体 / 繁体）。
 *
 * @return bool
 */
function ep_locale_is_zh()
{
	return strpos(ep_locale(), 'zh') === 0;
}

/**
 * 当前语言的元数据。
 *
 * @return array
 */
function ep_locale_meta()
{
	$registry = ep_locale_registry();
	$locale = ep_locale();

	return isset($registry[$locale]) ? $registry[$locale] : $registry['en'];
}

/**
 * 读取当前语言包文案。
 *
 * @param string $key     语言键
 * @param string $default 缺失时的兜底文案；传空则兜底为键名
 * @return string
 */
function ep_t($key, $default = '')
{
	/* get_lang() 已把英文基底与当前语言包合并，新增语言缺词条时自动回退英文。 */
	$pack = get_lang();

	if (isset($pack[$key]) && $pack[$key] !== '') {
		return $pack[$key];
	}

	return $default !== '' ? $default : $key;
}

/**
 * 按当前语言返回品牌短名。
 *
 * @return string
 */
function ep_brand()
{
	return ep_locale_is_zh() ? EP_BRAND_NAME_ZH : EP_BRAND_NAME;
}

/**
 * 按当前语言返回品牌全称。
 *
 * @return string
 */
function ep_brand_full()
{
	return ep_locale_is_zh() ? EP_BRAND_NAME_ZH : EP_BRAND_FULL;
}

/**
 * CDN 子模块品牌名。
 *
 * @return string
 */
function ep_brand_cdn()
{
	return ep_locale_is_zh() ? EP_BRAND_CDN_ZH : EP_BRAND_CDN;
}

/**
 * DNS 子模块品牌名。
 *
 * @return string
 */
function ep_brand_dns()
{
	return ep_locale_is_zh() ? EP_BRAND_DNS_ZH : EP_BRAND_DNS;
}

/**
 * 引擎核心（原 Kangle）品牌名。
 *
 * @return string
 */
function ep_brand_core()
{
	return ep_locale_is_zh() ? EP_BRAND_CORE_ZH : EP_BRAND_CORE;
}

/**
 * 虚拟化容器（Docker）子模块品牌名。
 *
 * @return string
 */
function ep_brand_docker()
{
	return ep_locale_is_zh() ? EP_BRAND_DOCKER_ZH : EP_BRAND_DOCKER;
}

/**
 * 生成保留当前路径、仅替换 lang 参数的切换链接。
 *
 * @param string $locale 语言注册表代码
 * @return string
 */
function ep_lang_switch_url($locale)
{
	$want = ep_locale_normalize($locale);

	if ($want === '') {
		$want = 'en';
	}

	/* 低负载：ep_lang_options() 每次渲染会为 10 种语言各拼一次切换链接，
	 * 同一请求内 REQUEST_URI 不变，参数清理只做一次并按键缓存。 */
	static $base_cache = array();
	$raw_uri = isset($_SERVER['REQUEST_URI']) && is_scalar($_SERVER['REQUEST_URI']) ? strval($_SERVER['REQUEST_URI']) : '/';

	if (!isset($base_cache[$raw_uri])) {
		$uri = preg_replace('/([?&])lang=[^&]*&?/', '$1', $raw_uri);
		$base_cache[$raw_uri] = rtrim($uri, '?&');
	}

	$base = $base_cache[$raw_uri];
	$sep = (strpos($base, '?') === false) ? '?' : '&';

	return $base . $sep . 'lang=' . $want;
}

/**
 * 供模板渲染的语言选项列表。
 *
 * @return array
 */
function ep_lang_options()
{
	/* 低负载：Control 构造函数与 fetch() 会对同一请求各取一次语言选项；
	 * 当前语言与 REQUEST_URI 相同时复用上次结果，避免重复拼 10 个切换链接。 */
	static $cache = array();
	$current = ep_locale();
	$raw_uri = isset($_SERVER['REQUEST_URI']) && is_scalar($_SERVER['REQUEST_URI']) ? strval($_SERVER['REQUEST_URI']) : '';
	$key = $current . '|' . $raw_uri;

	if (isset($cache[$key])) {
		return $cache[$key];
	}

	$options = array();

	foreach (ep_locale_registry() as $code => $meta) {
		$options[] = array(
			'code' => $code,
			'native' => $meta['native'],
			'label' => $meta['label'],
			'short' => $meta['short'],
			'html' => $meta['html'],
			'dir' => $meta['dir'],
			'url' => ep_lang_switch_url($code),
			'active' => $code === $current,
		);
	}

	$cache[$key] = $options;

	return $options;
}

/**
 * 语言包读取入口（兼容旧调用）。
 *
 * 以英文包为基底合并当前语言包：新增语言只需翻译关心的词条，
 * 未翻译的部分自动回退英文，避免界面出现裸键名。
 *
 * @return array
 */
function get_lang()
{
	/* 低负载：get_lang() 会在 Control 构造/fetch/loadSetting/ep_t 中被多次调用，
	 * 每次都 array_merge 整份语言包（约 250 条）属于重复计算。语言包在运行期
	 * 只加载一次且 ep_locale() 固定，按 locale 进程内缓存合并结果即可。 */
	static $cache = array();

	$locale = ep_locale();

	if (isset($cache[$locale])) {
		return $cache[$locale];
	}

	$base = isset($GLOBALS['lang']['en']) && is_array($GLOBALS['lang']['en'])
		? $GLOBALS['lang']['en'] : array();
	$pack = isset($GLOBALS['lang'][$locale]) && is_array($GLOBALS['lang'][$locale])
		? $GLOBALS['lang'][$locale] : array();

	$cache[$locale] = array_merge($base, $pack);

	return $cache[$locale];
}

function get_number_version()
{
	$versions = explode('.', NEXPANEL_VERSION);
	return intval($versions[0] * 10000 + $versions[1] * 100 + $versions[2]);
}

function is_mobile_request()
{
	/* 低负载：UA / Accept / WAP 头在同一请求内不变，原实现每次调用都重复
	 * strtolower 与正则、并在 tpl::singleton() 等路径多次触发。按输入缓存结果。 */
	static $cache = array();
	$_SERVER['ALL_HTTP'] = isset($_SERVER['ALL_HTTP']) && is_scalar($_SERVER['ALL_HTTP']) ? strval($_SERVER['ALL_HTTP']) : '';
	/* CLI / 内部调用可能没有 UA，统一兜底为空串，避免未定义索引告警 */
	$_SERVER['HTTP_USER_AGENT'] = isset($_SERVER['HTTP_USER_AGENT']) && is_scalar($_SERVER['HTTP_USER_AGENT']) ? strval($_SERVER['HTTP_USER_AGENT']) : '';
	$ua = $_SERVER['HTTP_USER_AGENT'];
	$accept = isset($_SERVER['HTTP_ACCEPT']) && is_scalar($_SERVER['HTTP_ACCEPT']) ? strval($_SERVER['HTTP_ACCEPT']) : '';
	$all_http = $_SERVER['ALL_HTTP'];
	$wap = isset($_SERVER['HTTP_X_WAP_PROFILE']) ? 1 : 0;
	$profile = isset($_SERVER['HTTP_PROFILE']) ? 1 : 0;
	$key = $ua . "\n" . $accept . "\n" . $all_http . '|' . $wap . $profile;

	if (isset($cache[$key])) {
		return $cache[$key];
	}

	$ua_lower = strtolower($ua);
	$accept_lower = strtolower($accept);
	$mobile_browser = 0;

	if (preg_match('/(up.browser|up.link|mmp|symbian|smartphone|midp|wap|phone|iphone|ipad|ipod|android|xoom)/i', $ua_lower)) {
		++$mobile_browser;
	}

	if (strpos($accept_lower, 'application/vnd.wap.xhtml+xml') !== false) {
		++$mobile_browser;
	}

	if ($wap) {
		++$mobile_browser;
	}

	if ($profile) {
		++$mobile_browser;
	}

	$mobile_ua = substr($ua_lower, 0, 4);
	$mobile_agents = array('w3c ', 'acs-', 'alav', 'alca', 'amoi', 'audi', 'avan', 'benq', 'bird', 'blac', 'blaz', 'brew', 'cell', 'cldc', 'cmd-', 'dang', 'doco', 'eric', 'hipt', 'inno', 'ipaq', 'java', 'jigs', 'kddi', 'keji', 'leno', 'lg-c', 'lg-d', 'lg-g', 'lge-', 'maui', 'maxo', 'midp', 'mits', 'mmef', 'mobi', 'mot-', 'moto', 'mwbp', 'nec-', 'newt', 'noki', 'oper', 'palm', 'pana', 'pant', 'phil', 'play', 'port', 'prox', 'qwap', 'sage', 'sams', 'sany', 'sch-', 'sec-', 'send', 'seri', 'sgh-', 'shar', 'sie-', 'siem', 'smal', 'smar', 'sony', 'sph-', 'symb', 't-mo', 'teli', 'tim-', 'tosh', 'tsm-', 'upg1', 'upsi', 'vk-v', 'voda', 'wap-', 'wapa', 'wapi', 'wapp', 'wapr', 'webc', 'winw', 'winw', 'xda', 'xda-');

	if (in_array($mobile_ua, $mobile_agents)) {
		++$mobile_browser;
	}

	if (strpos(strtolower($all_http), 'operamini') !== false) {
		++$mobile_browser;
	}

	if (strpos($ua_lower, 'windows') !== false) {
		$mobile_browser = 0;
	}

	if (strpos($ua_lower, 'windows phone') !== false) {
		++$mobile_browser;
	}

	$cache[$key] = (0 < $mobile_browser);

	return $cache[$key];
}

/**
 * 读取数据库中记录的面板版本号。
 *
 * 3.0 更名后主键由 EASYPANEL_VERSION 迁移为 NEXPANEL_VERSION。老站点首次读取
 * 时把旧键值复制到新键，避免因键名变化被误判为「全新安装」而重跑建表流程。
 *
 * @return string|null
 */
function ep_db_version()
{
	static $version = null;

	if ($version !== null) {
		return $version;
	}

	$version = daocall('setting', 'get', array('NEXPANEL_VERSION'));

	if (!$version) {
		$legacy = daocall('setting', 'get', array('EASYPANEL_VERSION'));

		if ($legacy) {
			daocall('setting', 'add', array('NEXPANEL_VERSION', $legacy));
			$version = $legacy;
		}
	}

	return $version;
}

function loadSetting($tpl)
{
	$locale_meta = ep_locale_meta();

	$tpl->assign('NEXPANEL_VERSION', NEXPANEL_VERSION);
	$tpl->assign('ep_locale', ep_locale());
	$tpl->assign('ep_locale_html', $locale_meta['html']);
	$tpl->assign('ep_locale_dir', $locale_meta['dir']);
	$tpl->assign('ep_locale_short', $locale_meta['short']);
	$tpl->assign('ep_locale_label', $locale_meta['native']);
	$tpl->assign('ep_locale_zh', ep_locale_is_zh());
	$tpl->assign('ep_brand', ep_brand());
	$tpl->assign('ep_brand_full', ep_brand_full());
	$tpl->assign('ep_brand_cdn', ep_brand_cdn());
	$tpl->assign('ep_brand_dns', ep_brand_dns());
	$tpl->assign('ep_brand_core', ep_brand_core());
	$tpl->assign('ep_brand_docker', ep_brand_docker());
	$tpl->assign('lang', get_lang());
	$tpl->assign('ep_lang_options', ep_lang_options());
	$tpl->assign('ep_lang_url_en', ep_lang_switch_url('en'));
	$tpl->assign('ep_lang_url_zh', ep_lang_switch_url('zh'));
	$partner_file = dirname(dirname(__FILE__)) . '/partner.txt';
	// 低负载优化：partner.txt 极少变更，按 mtime 进程内缓存，避免每请求 file() 读盘。
	static $partner_cache = null;
	$partner_mtime = @filemtime($partner_file);
	if ($partner_cache !== null && $partner_mtime !== false && $partner_cache['mtime'] === $partner_mtime) {
		$partner_id = $partner_cache['id'];
	} else {
		$partner_id = '';
		if ($partner_mtime !== false) {
			$line = @file($partner_file);
			// 空文件或不可读时 file() 返回 false/空数组，直接取 [0] 会触发 PHP 8 告警。
			$partner_id = (is_array($line) && isset($line[0])) ? trim((string) $line[0]) : '';
		}
		$partner_cache = array('mtime' => $partner_mtime, 'id' => $partner_id);
	}

	if ($partner_id != '') {
		$tpl->assign('partner_id', $partner_id);
	}
}

/* PHP 8 数组参数兜底：PHP 8 起把数组传给 trim()/strval()/md5()/base64_decode()
 * 等字符串函数会抛 TypeError，直接 500。历史上控制器里大量 `$_REQUEST['x']`
 * 直接当字符串用，逐个补 is_scalar 难以穷尽。这里在入口统一把「非白名单键」
 * 的数组型请求参数归一为空串，从根上消除这一类 500；同时保留确实以数组提交的
 * files（文件管理多选）与 fields（证书字段），业务层显式校验仍原样保留。 */
function ep_normalize_request_arrays()
{
	static $done = false;

	if ($done) {
		return;
	}

	$done = true;

	/* 白名单只放行「业务确实以数组提交」的字段：
	 *   files  —— 站点文件管理多选（vhost/control/webftp.ctl.php）
	 *   fields —— DNS 凭据表单（admin/control/acmessl.ctl.php）
	 *   name   —— 系统设置页每个配置项一个 `name[]`（admin/view/default/setting/show.html）
	 *   names  —— 后台文件管理批量删除/压缩（admin/view/default/filemanager/utils.js）
	 *   content —— 在线编辑正文（读取方均先做 is_string 校验，数组不能被归空以免误清空文件）
	 * 其余键保留「数组归一为空串」的兜底，避免任意 `?x[]=y` 把字符串函数打崩。
	 * 读取这些键的标量入口必须走 ep_request_str()（数组会自动退化为默认值）。 */
	$allow = array('files' => true, 'fields' => true, 'name' => true, 'names' => true, 'content' => true);

	foreach (array('_GET', '_POST', '_REQUEST', '_COOKIE') as $name) {
		if (!isset($GLOBALS[$name]) || !is_array($GLOBALS[$name])) {
			continue;
		}

		foreach (array_keys($GLOBALS[$name]) as $key) {
			if (is_array($GLOBALS[$name][$key]) && !isset($allow[$key])) {
				$GLOBALS[$name][$key] = '';
			}
		}
	}
}

ep_normalize_request_arrays();

/**
 * 剥离会破坏 HTML 属性 / JS 字符串的字符（用于把请求参数回显到模板）。
 *
 * 为什么需要：Smarty 未开启全局 escape_html（开启会破坏 {{$csrf_field}} 等
 * 刻意输出 HTML 的变量），模板里的 {{$var}} 是原样输出。请求参数若含引号、
 * 尖括号、反斜杠，就能在 `attr='{{$v}}'` 或 `var x='{{$v}}'` 中闭合上下文，
 * 形成反射型 XSS。这里统一去掉危险字符，保留其余可见内容。
 *
 * @param mixed $v
 * @return string
 */
function ep_strip_html_chars($v)
{
	if (!is_scalar($v)) {
		return '';
	}

	return preg_replace('/[<>"\'`\\\\\x00-\x1F\x7F]/', '', strval($v));
}

/**
 * 校验 DNS 主机名（NS 记录与 named.conf 的 server 地址）
 *
 * 这类值会被原样拼进 BIND zone 文件与 named.conf：换行可追加任意 zone 指令，
 * 空格/分号/引号/斜杠可闭合语法或穿越路径。只放行标准域名标签（字母数字与
 * 连字符，不以连字符开头/结尾），末尾点可有可无。
 *
 * @param mixed $name
 * @return bool
 */
function ep_dns_hostname_valid($name)
{
	if (!is_string($name)) {
		return false;
	}

	$name = rtrim($name, '.');

	if ($name === '' || strlen($name) > 253) {
		return false;
	}

	foreach (explode('.', $name) as $label) {
		if ($label === '' || strlen($label) > 63
			|| !preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?$/', $label)) {
			return false;
		}
	}

	return true;
}

/**
 * 校验 DNS 服务器地址：IPv4/IPv6 或合法主机名
 * @param mixed $addr
 * @return bool
 */
function ep_dns_address_valid($addr)
{
	if (!is_string($addr) || $addr === '') {
		return false;
	}

	if (filter_var($addr, FILTER_VALIDATE_IP) !== false) {
		return true;
	}

	return ep_dns_hostname_valid($addr);
}

/**
 * 归一化 FTP 端口设置/请求值。
 *
 * setting 表的 ftp_port 以字符串保存，表单请求也可能是空串或非数字；直接
 * 传给 ftp_connect() 的 int 形参在 PHP 8 会抛 TypeError。这里统一收敛到
 * 1..65535 的整数，非法或缺省时回落 $default（$default 非法再兜底 21）。
 *
 * @param mixed $port
 * @param int   $default
 * @return int
 */
function ep_ftp_normalize_port($port, $default = 21)
{
	$default = intval($default);

	if ($default < 1 || $default > 65535) {
		$default = 21;
	}

	if (!is_scalar($port)) {
		return $default;
	}

	$port = trim(strval($port));

	if ($port === '' || !preg_match('/^[0-9]+$/', $port)) {
		return $default;
	}

	$port = intval($port);

	if ($port < 1 || $port > 65535) {
		return $default;
	}

	return $port;
}

/**
 * 归一化 FTP 被动端口范围（"min:max" 或单端口），用于生成 pureftpd 启动脚本。
 *
 * 该值会拼进 /etc/init.d/pureftpd 的命令行；原实现直接取 setting 原文，
 * 换行或 `;`/`$()` 等元字符可注入 root 启动脚本。这里只允许数字与可选冒号，
 * 并校验两端都在 1..65535 且 min<=max；非法值返回 $default（默认空串=不写入）。
 *
 * @param mixed  $raw
 * @param string $default
 * @return string
 */
function ep_ftp_normalize_pasv_range($raw, $default = '')
{
	if (!is_scalar($raw)) {
		return $default;
	}

	$raw = trim(strval($raw));

	if ($raw === '') {
		return $default;
	}

	if (!preg_match('/^([0-9]{1,5})(?::([0-9]{1,5}))?$/', $raw, $m)) {
		return $default;
	}

	$min = intval($m[1]);

	if ($min < 1 || $min > 65535) {
		return $default;
	}

	if (isset($m[2]) && $m[2] !== '') {
		$max = intval($m[2]);

		if ($max < 1 || $max > 65535 || $max < $min) {
			return $default;
		}

		return $min . ':' . $max;
	}

	return strval($min);
}

/**
 * 归一化备份分卷大小（MB）。
 *
 * 该值拼进 7z 命令行 `-v<N>m`；原实现直接取 setting 原文，后台表单可被
 * 注入 `200;id` 之类的 shell 片段。只接受 1..102400 的纯数字，非法回落 200。
 *
 * @param mixed $raw
 * @param int   $default
 * @return string
 */
function ep_backup_volume_size($raw, $default = 200)
{
	$default = intval($default);

	if ($default < 1 || $default > 102400) {
		$default = 200;
	}

	if (!is_scalar($raw)) {
		return strval($default);
	}

	$raw = trim(strval($raw));

	if (!preg_match('/^[1-9][0-9]{0,5}$/', $raw)) {
		return strval($default);
	}

	$value = intval($raw);

	if ($value < 1 || $value > 102400) {
		return strval($default);
	}

	return strval($value);
}

/**
 * 校验/归一化站点名（用于拼路径/文件名前的安全白名单）。
 *
 * 站点名会进入 /vhs/kangle/phpini/php-<name>.ini 等路径：与 whm_safe_vhost_name
 * 同口径只允许字母数字开头、字母数字/._-，且禁止 `..` 穿越；非法返回空串。
 *
 * @param mixed $name
 * @return string
 */
function ep_vhost_safe_name($name)
{
	if (!is_scalar($name)) {
		return '';
	}

	$name = trim(strval($name));

	if ($name === '' || strlen($name) > 64 || strpos($name, '..') !== false) {
		return '';
	}

	if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
		return '';
	}

	return $name;
}

/**
 * 归一化节点物理盘/站点根前缀（node_cfg.dev）。
 *
 * 该值会进入 kangle XML 属性（templete.xml）、Windows linxftp.conf 以及
 * db_config.php 生成的 SQL 字符串：原实现只判非空，引号/换行/尖括号可破坏
 * 配置文件甚至注入额外配置或 PHP 代码。只允许路径安全字符并拒绝 `..`。
 *
 * @param mixed $raw
 * @return string 合法路径前缀；非法/空返回空串
 */
function ep_node_dev_normalize($raw)
{
	if (!is_scalar($raw)) {
		return '';
	}

	$dev = trim(strval($raw));

	if ($dev === '' || strlen($dev) > 255) {
		return '';
	}

	if (strpos($dev, '..') !== false) {
		return '';
	}

	if (!preg_match('#^[A-Za-z0-9_.:/\-\\\\ ]+$#', $dev)) {
		return '';
	}

	return $dev;
}

/**
 * 判断 FTP 连接句柄是否仍有效。
 *
 * 兼容 PHP 7.4 的 resource 与 PHP 8.1+ 的 FTP\Connection 对象：只检查
 * is_resource() 会在 PHP 8 上把成功连接误判为无效（每次重连、关闭时漏关）。
 *
 * @param mixed $conn
 * @return bool
 */
function ep_ftp_connection_valid($conn)
{
	if (is_resource($conn)) {
		return true;
	}

	if (is_object($conn) && class_exists('FTP\Connection', false)) {
		return $conn instanceof \FTP\Connection;
	}

	return false;
}

/**
 * 校验证书 / 私钥文件名（相对站点根目录）
 *
 * 这些名字会被拼进 doc_root 并参与 unlink/rename/写入；含斜杠或 `..`
 * 时会以站点身份删改站点目录之外的文件。只允许单层普通文件名。
 *
 * @param mixed $name
 * @return bool
 */
function ep_cert_filename_valid($name)
{
	if (!is_string($name) || $name === '' || strlen($name) > 128) {
		return false;
	}

	// 隐藏文件（含 `.` / `..`）不作为证书路径。
	if ($name[0] === '.') {
		return false;
	}

	if (preg_match('/[\s\x00-\x1F\x7F"\'\\\\\/;]/', $name)) {
		return false;
	}

	return strpos($name, '..') === false;
}

/**
 * 校验 DNS 线路（view）名称
 *
 * 线路名会作为 zone 文件名、named.conf 的 view/match-clients 标识与 TSIG key 名，
 * 只允许字母数字下划线；换行/引号/斜杠可改写 named.conf 或穿越 zone 目录。
 *
 * @param mixed $name
 * @return bool
 */
function ep_dns_view_name_valid($name)
{
	return is_string($name) && preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) === 1;
}

/**
 * 校验 DNS 线路的 TSIG 密钥（标准 Base64，16-512 位）
 *
 * 密钥会原样写进 named.conf 的 secret "..."，引号/换行可闭合字符串注入配置。
 *
 * @param mixed $key
 * @return bool
 */
function ep_dns_view_key_valid($key)
{
	return is_string($key) && preg_match('/^[A-Za-z0-9+\/=]{16,512}$/', $key) === 1;
}

/**
 * 归一化站点根目录（写入会话前调用）
 *
 * 为什么需要：站点文件管理的逐段软链校验以 $_SESSION['webftp_docroot'] 为起点。
 * 若该值含 `..`、反斜杠或末尾斜杠，起点本身就可能不是预期的真实目录，
 * 使逐段校验的基准失效。这里统一转为 POSIX 风格绝对路径并去掉多余分隔符；
 * 含目录穿越或非绝对路径时返回空串，由调用方拒绝进入文件管理。
 *
 * @param mixed $root
 * @return string 合法返回以 / 开头的规范化路径，非法返回 ''
 */
function ep_normalize_docroot($root)
{
	if (!is_scalar($root)) {
		return '';
	}

	$root = str_replace('\\', '/', trim(strval($root)));

	if ($root === '' || substr($root, 0, 1) !== '/') {
		return '';
	}

	// 逐段拒绝 '..'：/a/b/../c 这类写法会让后续 realpath 与 lstat 的基准不一致
	if (path_has_traversal($root)) {
		return '';
	}

	$root = '/' . trim($root, '/');

	return $root;
}

/**
 * 统一读取请求参数为字符串（请求层收敛）
 *
 * 为什么需要：控制器里大量重复 `isset($_REQUEST['x']) && is_scalar(...) ? trim(strval(...)) : ''`
 * 的三元表达式，写法冗长且极易漏掉 is_scalar —— PHP 8 下数组参数进入 trim()/strval()
 * 会抛 TypeError 直接 500。集中到这里后，调用点只表达「取哪个键、缺省值是什么」。
 *
 * 安全边界说明：本函数只做「类型与缺省值归一」，**不做 HTML/SQL/shell 转义**。
 * 需要回显到模板、拼进路径、写入响应头或命令的调用方，仍需分别使用
 * ep_strip_html_chars() / path_is_safe_subpath() / escapeshellarg() 等收紧。
 * 口令、签名等机密字段传 $trim = false，避免空格被悄悄改写导致校验失败。
 *
 * @param string     $key     参数名
 * @param string     $default 缺失或非标量（数组/对象）时返回的默认值
 * @param array|null $src     来源数组，默认 $_REQUEST；也可显式传 $_GET / $_POST
 * @param bool       $trim    是否去掉首尾空白，默认 true
 * @return string
 */
function ep_request_str($key, $default = '', $src = null, $trim = true)
{
	if ($src === null) {
		$src = isset($_REQUEST) ? $_REQUEST : array();
	}

	if (!is_array($src) || !isset($src[$key]) || !is_scalar($src[$key])) {
		return $default;
	}

	$value = strval($src[$key]);

	return $trim ? trim($value) : $value;
}

/**
 * 当前登录站点的用户行：优先会话缓存，缺失时回落数据库并归一为数组。
 *
 * 站点的 user 行只在 index::main() 里写入会话；用户直接打开某个子页面
 * （收藏的 URL、刷新过期的会话等）时该键不存在。各控制器原先直接
 * `$_SESSION['user'][$vhost]['doc_root']` 取值，PHP 8 下既产生未定义下标
 * 告警，又会让 doc_root 退化成空串——伪静态编辑等按 `'' . 路径` 拼出的
 * 落点会跑到站点目录之外。统一走本函数可同时消除告警与路径退化。
 *
 * @param string $vhost
 * @return array
 */
function ep_vhost_user($vhost)
{
	$vhost = is_scalar($vhost) ? strval($vhost) : '';

	if ($vhost !== '' && isset($_SESSION['user'][$vhost]) && is_array($_SESSION['user'][$vhost])) {
		return $_SESSION['user'][$vhost];
	}

	if ($vhost === '') {
		return array();
	}

	$user = daocall('vhost', 'getVhost', array($vhost));
	return is_array($user) ? $user : array();
}

/**
 * 按类型白名单过滤外部入参（H2 / HARD-01）
 *
 * 为什么必须修：原实现只有 `return trim($param);`，名为「过滤」实为空实现，
 * 所有历史调用点都误以为自己拿到了安全值。此处改为按 $type 走白名单正则，
 * 校验不通过统一返回空字符串，由调用方决定「拒绝」还是「取默认值」。
 *
 * 重要（SH-2）：本函数只做「入参合法性收敛」，**不是 shell 安全边界**。
 * 任何要拼进 shell 命令的变量，必须另外用 escapeshellarg() 包裹。
 *
 * 兼容说明：既有调用点实际用到的 $type 为 param / dir / url / mime / path，
 * 本实现覆盖了这些类型，并补充 int / alnum / word / domain 供新增代码使用。
 * 未知 $type 一律降级为 param（拒绝控制字符），绝不降级为「原样放行」。
 *
 * @param mixed  $param 待过滤的值；数组/null 一律返回空字符串
 * @param string $type  白名单类型：param|int|alnum|word|dir|path|url|mime|domain
 * @return string 校验通过返回 trim 后的原值；否则返回空字符串
 */
function filterParam($param, $type = 'param')
{
	if ($param === null || is_array($param) || is_object($param)) {
		return '';
	}

	$param = trim(strval($param));

	switch ($type) {
	case 'int':
		// 十进制整数，允许负号，禁止前导空白以外的一切字符
		return preg_match('/^-?[0-9]+$/', $param) ? $param : '';

	case 'alnum':
		// 纯字母数字：账号、标识类短字段
		return preg_match('/^[A-Za-z0-9]+$/', $param) ? $param : '';

	case 'word':
		// 字母数字下划线：控制器名、action 名、配置项键名
		return preg_match('/^[A-Za-z0-9_]+$/', $param) ? $param : '';

	case 'dir':
	case 'path':
		// 目录/路径：允许中英文、数字、常见文件名符号与空格；
		// 显式拒绝 '..'（目录穿越）与 shell 元字符（; | & $ ` " ' < > \ * ?）。
		// 用白名单而非黑名单：文件名的字符空间是开放的，但危险字符集是封闭的。
		if ($param === '') {
			return '';
		}

		// 按路径段精确拒绝 '..'：strpos 子串匹配会误伤含 '..' 的合法目录名
		// （如 ..x/a..b），导致整条路径参数被丢弃。
		if (path_has_traversal($param)) {
			return '';
		}

		return preg_match('/^[\\/\\p{L}\\p{N} ._+\\-@%(),=\\[\\]{}!]+$/u', $param) ? $param : '';

	case 'url':
		// URL：优先用 PHP 内置校验（自动拒绝空格、控制字符、非法 scheme）；
		// 另允许以 / 开头的站内相对路径。二者皆不满足则返回空。
		if ($param === '') {
			return '';
		}

		if (substr($param, 0, 1) === '/') {
			return preg_match('/^[\\/\\p{L}\\p{N}._~:\\/?#\\[\\]@!$&\'()*+,;=%\\-]+$/u', $param) ? $param : '';
		}

		return filter_var($param, FILTER_VALIDATE_URL) ? $param : '';

	case 'mime':
		// MIME 类型，形如 text/html、application/x-javascript
		return preg_match('/^[A-Za-z0-9!#$&^_.+\\-]+\\/[A-Za-z0-9!#$&^_.+\\-]+$/', $param) ? $param : '';

	case 'domain':
		// 复用既有域名校验，保证与 checkDomain() 判定口径一致
		return checkDomain($param) ? $param : '';

	case 'param':
	default:
		// 通用单行参数：只拒绝控制字符与换行（口令等自由文本仍需原样保留）
		if (preg_match('/[\\x00-\\x1F\\x7F]/', $param)) {
			return '';
		}

		return $param;
	}
}

function is_win()
{
	if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
		return true;
	}

	return false;
}

/**
 * 给外部命令加 OS 级超时（coreutils timeout），避免守护进程假死或网络
 * 异常时 exec() 永久阻塞一个 FPM worker。
 *
 * 仅在 Linux 且能找到 timeout 时生效；Windows/macOS 或未安装 timeout
 * 时原样返回命令，不改变既有行为。$env 指定可覆盖秒数的环境变量名。
 *
 * @param string $cmd     已转义好的完整命令
 * @param int    $seconds 默认超时秒数
 * @param string $env     可选，环境变量名
 * @return string
 */
function ep_cmd_timeout($cmd, $seconds, $env = '')
{
	if (is_win()) {
		return $cmd;
	}

	$seconds = intval($seconds);

	if ($env !== '') {
		$v = getenv($env);

		if ($v !== false && intval($v) > 0) {
			$seconds = intval($v);
		}
	}

	if ($seconds <= 0) {
		return $cmd;
	}

	foreach (array('/usr/bin/timeout', '/bin/timeout') as $bin) {
		if (is_executable($bin)) {
			return escapeshellarg($bin) . ' ' . $seconds . ' ' . $cmd;
		}
	}

	return $cmd;
}

/**
 * 页面标题：根据路由控制器返回当前语言的标题，供全站统一的大标题层级使用。
 *
 * 仅作为模板的兜底文案；控制器显式 assign('breadcrumb', ...) 时优先使用
 * 更具体的文案（如「编辑通知渠道」）。未知控制器回退为「控制面板」。
 *
 * @param string $c 控制器名
 * @param string $a 动作名（保留，便于未来按动作细分）
 * @return string
 */
function ep_page_title($c, $a = '')
{
	$c = strtolower(trim(is_scalar($c) ? strval($c) : ''));

	if ($c === '') {
		$c = 'index';
	}

	$key = 'page_' . $c;
	$title = ep_t($key, '');

	if ($title !== '' && $title !== $key) {
		return $title;
	}

	return ep_t('page_unknown', ep_locale_is_zh() ? '控制面板' : 'Control Panel');
}

/**
 * 面板 CLI PHP 路径：优先内置 php74，缺失时回退到 php。
 *
 * 兼容性：旧实现把 /usr/bin/php74 写死在 cron 与 shell 命令里，升级到
 * 仅含 php8 的基座后计划任务会因解释器不存在而静默失败。这里与
 * entrypoint / healthprobe 的探测顺序保持一致。
 *
 * @return string
 */
function ep_php_cli_binary()
{
	/* 低负载：同一请求内 cron / cert / backup 多处重复探测 PHP CLI，结果按请求缓存。 */
	static $bin = null;

	if ($bin !== null) {
		return $bin;
	}

	foreach (array('/usr/bin/php74', '/usr/bin/php') as $candidate) {
		if (is_file($candidate) && is_executable($candidate)) {
			$bin = $candidate;
			return $bin;
		}
	}

	$bin = 'php';
	return $bin;
}

/**
 * 内置 php74 的 ini 模板；不存在时返回空串，由调用方省略 -c。
 *
 * @return string
 */
function ep_php_cli_ini()
{
	static $ini = null;

	if ($ini !== null) {
		return $ini;
	}

	$path = '/vhs/kangle/ext/tpl_php74/php-templete.ini';
	$ini = is_file($path) ? $path : '';

	return $ini;
}

function isEnt()
{
	return defined('EP_ENT_KEYS') && defined('EP_ENT_EXPIRE') && defined('EP_ENT_HOST');
}

function setLastError($errormsg)
{
	$GLOBALS['last_error'] = $errormsg;
}

function __load_core($file, $dir = '', $return = false)
{
	global $__core_env;
	static $resolved = array();

	$tag = '';
	$pos = strpos($file, ':');

	if ($pos !== false) {
		$tag = substr($file, 0, $pos);
		$file = substr($file, $pos + 1);
	}

	/* 一次请求内 load_lib/load_dao/load_ctl 会反复解析同一批文件，原实现每次
	 * 都做一次 file_exists 系统调用。这里按「tag + 目录 + 文件」缓存已确认存在
	 * 的绝对路径；未命中（文件不存在）不缓存，运行期新增的模块仍可被发现。 */
	$cache_key = $tag . ':' . $dir . ':' . $file;

	if (isset($resolved[$cache_key])) {
		$target = $resolved[$cache_key];
	}
	else {
		if (!preg_match('/^[A-Za-z0-9_.-]+$/', $file, $ret)) {
			exit('incorrect file include');
		}

		if (!in_array(substr($file, 0, 1), array('/', '\\'))) {
			$file = '/' . $file;
		}

		$target = $dir . $file . '.php';

		if (substr($target, 0, 1) == '/') {
			$target = substr($target, 1);
		}

		switch ($tag) {
		case 'core':
			$target = SYS_ROOT . '/' . $target;
			break;

		case 'pub':
			$target = SYS_ROOT . '/' . $target;
			break;

		case 'app':
		default:
			$target = APPLICATON_ROOT . '/' . $target;
			break;
		}

		if (!file_exists($target)) {
			trigger_error('文件不存在: ' . $target, E_USER_WARNING);
			return false;
		}

		$resolved[$cache_key] = $target;
	}

	$__core_env['last_load_file'] = $target;

	if ($return) {
		return $target;
	}

	include_once $target;
	return true;
}

function change_to_super()
{
	if (strtoupper(substr(PHP_OS, 0, 3)) != 'WIN') {
		if (function_exists('posix_seteuid')) {
			@posix_seteuid(0);
			@posix_setegid(0);
			return NULL;
		}
	}
	else {
		if (function_exists('win32_logout')) {
			win32_logout();
		}
	}
}

function change_to_user($user, $group)
{
	if (strtoupper(substr(PHP_OS, 0, 3)) != 'WIN') {
		if (function_exists('posix_seteuid')) {
			$ret = @posix_getgrnam($group);

			if (is_array($ret)) {
				$group = $ret['gid'];
			}

			$ret = @posix_getpwnam($user);

			if (is_array($ret)) {
				$user = $ret['uid'];
			}

			posix_setegid($group);
			posix_seteuid($user);

			if (posix_geteuid() != $user) {
				exit('程序指行出错,请联系管理员');
				return NULL;
			}
		}
	}
	else {
		if (!function_exists('win32_logon')) {
			return NULL;
		}

		if (!win32_logon($user, $group)) {
			exit('logon failed');
		}
	}
}

function __get_last_load()
{
	global $__core_env;
	return $__core_env['last_load_file'];
}

function load_lib($file)
{
	__load_core($file . '.lib', 'lib');
}

function load_conf($file)
{
	__load_core($file . '.cfg', 'configs');
}

function load_ctl($file)
{
	__load_core($file . '.ctl', 'control');
}

function load_api($file)
{
	__load_core('pub:' . $file . '.api', 'api');
}

function load_lng($file)
{
	__load_core('pub:' . $file . '.lng', 'lng');
}

function load_dao($file)
{
	__load_core('pub:' . $file . '.dao', 'dao');
}

function load_mod($name)
{
	// 模块名来自会话/数据库，必须是单段标识符：禁止路径分隔符与 ..，
	// 防止被污染的 module 值 include 任意文件。
	if (!is_string($name) || !preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
		trigger_error('非法模块名', E_USER_WARNING);
		return false;
	}

	$model_dir = defined('MODULE_DIR') == true ? MODULE_DIR : dirname(dirname(__FILE__)) . '/modules/';
	$model_dir .= '/' . $name;
	$model_file = $model_dir . '/' . $name . '.php';

	if (!is_file($model_file)) {
		// 不回显磁盘路径，避免通过错误页泄露部署结构
		trigger_error('模块不存在: ' . $name, E_USER_WARNING);
		return false;
	}

	include_once $model_file;
	return true;
}

function ctlcall($module, $method, $args = array())
{
	$module = str_replace(array('-'), array('/'), $module);
	load_ctl($module);
	$pos = strrpos($module, '/');
	$class = $module;

	if (false !== $pos) {
		$class = substr($class, $pos + 1, 100);
	}

	$class[0] = strtoupper($class[0]);
	$className = $class . 'Control';
	return BaseCall('ctl', $className, $method, $args);
}

function getListDir($dir)
{
	// 用数组初始化：原 `$list = false` 后 `$list[] =` 在 PHP 8.1+ 触发
	// 「Automatic conversion of false to array is deprecated」。
	$list = array();
	$op = opendir($dir);

	if (!$op) {
		trigger_error('不能打开目录 ' . $dir . ' 请检查');
		return false;
	}

	while ($read = readdir($op)) {
		if ($read == '.' || $read == '..') {
			continue;
		}

		if (substr($dir, 0 - 1) != '/') {
			$dir .= '/';
		}

		if (is_dir($dir . $read)) {
			$list[] = $read;
		}
	}

	closedir($op);
	// 保持原契约：空目录仍返回 false，由调用方按「无内容」处理。
	return $list ? $list : false;
}

function modlist()
{
	$model_dir = defined('MODULE_DIR') == true ? MODULE_DIR : dirname(dirname(__FILE__)) . '/modules/';
	return getlistdir($model_dir);
}

function modcall($module, $function, $args = array())
{
	if (!load_mod($module)) {
		return false;
	}

	// 函数名必须是合法标识符，避免 call_user_func_array 被字符串拼接带偏
	if (!is_string($function) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $function)) {
		return false;
	}

	if (function_exists($function)) {
		return call_user_func_array($function, $args);
	}

	return false;
}

function apicall($module, $method, $args = null)
{
	load_api($module);
	$className = exportClass($module, 'API');
	return BaseCall('api', $className, $method, $args);
}

function newapi($module)
{
	load_api($module);
	$className = exportClass($module, 'API');
	return Container::getinstance()->newObj($module, $className, true);
}

function daocall($module, $method, $args = null, $is_stat = true)
{
	load_dao($module);
	$className = exportClass($module, 'DAO');
	return BaseCall('dao', $className, $method, $args, false, $is_stat);
}

function newdao($module)
{
	load_dao($module);
	$className = exportClass($module, 'DAO');
	return Container::getinstance()->newObj($module, $className, true);
}

function exportClass($module, $lay)
{
	$module_clips = explode('_', $module);
	$className = '';

	foreach ($module_clips as $clip) {
		$clip[0] = strtoupper($clip[0]);
		$className .= $clip;
	}

	$className .= $lay;
	return $className;
}

function BaseCall($module, $className, $method, $args, $mul_mod = false, $is_stat = true)
{
	$start = 0;
	global $__core_env;
	$__core_env['DEBUG'] === true && $__core_env['STRACE'][$module . '/' . $className . '/' . $method]['start'] = microtime_float();
	$object = Container::getinstance()->newObj($module, $className, $mul_mod);

	if (method_exists($object, $method)) {
		if ($args && !is_array($args)) {
			// 编程错误：apicall/daocall 传了非数组参数。原 debug_print_backtrace()
			// 会把调用栈（含绝对路径、文件、参数）直接输出到 HTTP 响应，即使
			// display_errors=Off 也拦不住（直接写输出流），泄露服务器目录结构；
			// 改记错误日志，不再向客户端回显。
			error_log('BaseCall: non-array args for ' . $module . '/' . $className . '::' . $method);
		}

		$result = call_user_func_array(array($object, $method), $args == null ? array() : $args);
		return $result;
	}

	return false;
}

function getRoles()
{
	global $_SESSION;

	if (!isset($_SESSION['janbao_role']) || !is_array($_SESSION['janbao_role'])) {
		return array();
	}

	return $_SESSION['janbao_role'];
}

function getRole($role)
{
	global $_SESSION;

	if (!isset($_SESSION['janbao_role']) || !is_array($_SESSION['janbao_role'])) {
		return null;
	}

	return isset($_SESSION['janbao_role'][$role]) ? $_SESSION['janbao_role'][$role] : null;
}

function unregisterRole($role)
{
	global $_SESSION;
	unset($_SESSION['janbao_role_ip'][$role]);
	unset($_SESSION['janbao_role'][$role]);
}

function registerRole($role, $user)
{
	global $_SESSION;

	/* T05-H4 / HARD-26：任何角色授权（登录 / SSO / 模拟登录 / API 登录）都在此
	 * 统一轮换会话 ID，避免新增入口时遗漏 Session Fixation 防护。响应已开始或
	 * 会话未激活时跳过，由 session.use_strict_mode=1 兜底。 */
	if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
		@session_regenerate_id(true);
	}

	/* 权限提升（登录 / SSO / 模拟登录）同步轮换 CSRF token：预认证阶段下发的
	 * token 在角色写入后立即失效，防止 token 固定/预取后被复用。 */
	if (defined('CSRF_SESSION_KEY')) {
		unset($_SESSION[CSRF_SESSION_KEY]);

		if (function_exists('csrf_token')) {
			csrf_token();
		}
	}

	$_SESSION['janbao_role_ip'][$role] = isset($_SERVER['REMOTE_ADDR']) && is_scalar($_SERVER['REMOTE_ADDR']) ? strval($_SERVER['REMOTE_ADDR']) : '';
	$_SESSION['janbao_role'][$role] = $user;

	// M5 / HARD-25：原实现为 `assert(isRole($role))`。
	// PHP 7 起 assert() 的行为由 zend.assertions 控制，生产环境默认值为 -1，
	// 断言会被完全跳过（零成本、不执行），该自检在生产环境形同虚设。
	// 改为显式判断 + 抛异常：会话写入结果一定被校验，且失败时不会被静默吞掉。
	// 清理半写入状态，避免留下「有 role 无 ip」的不一致会话。
	if (!isRole($role)) {
		unset($_SESSION['janbao_role'][$role]);
		unset($_SESSION['janbao_role_ip'][$role]);
		throw new Exception('registerRole 失败：会话写入后角色校验不通过（role=' . $role . '）');
	}
}

function isRole($role)
{
	$user = getrole($role);
	if ($user == null || $user == '') {
		return false;
	}

	return true;
}

function notice_cdn_changed($vh = null)
{
	// cert-renewal-cdn-distribution：站点/证书变更事件 → 分发任务表
	// Throwable 非 Exception：PHP8 fatal 兼容；失败静默，绝不断主流程
	try { apicall('certtask', 'onCertOrCdnChanged', array($vh)); } catch (Throwable $e) {}

	if (!$vh) {
		$vh = getrole('vhost');
	}

	if (!$vh) {
		return false;
	}

	return apicall('vhost', 'updateVhostSyncseq', array($vh));
}

function setTitle($title)
{
	global $__core_env;
	$__core_env['title'] = $title;
}

function getTitle()
{
	global $__core_env;

	if (!isset($__core_env['title']) || $__core_env['title'] == '') {
		$title = '';
		if (file_exists('../config.php')) {
			$title = daocall('setting', 'get', array('title'));
		}

		$__core_env['title'] = $title ? $title : ep_brand_full() . ' - ' . ep_t('title_default', 'Virtual Host Control Panel');
	}

	// 原实现把标题重复拼了两次（"标题 - Powered by 标题"），这里修正为固定署名。
	return $__core_env['title'] . ' - ' . ep_brand_full();
}

function getRandPasswd($len = 8)
{
	$base_passwd = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_-0123456789';
	$base_len = strlen($base_passwd);

	if ($len < 8) {
		$len = 8;
	}

	$passwd = 'K~w';

	// 使用 CSPRNG（random_int）生成口令。原实现 srand()/rand() 是可预测的
	// 伪随机序列，且 srand() 会污染进程级随机种子，不适合生成任何凭据。
	// PHP 7+ 均内置 random_int；极老环境回退到旧实现，保证可用性不劣化。
	if (function_exists('random_int')) {
		for ($i = 0; $i < $len; ++$i) {
			$passwd .= $base_passwd[random_int(0, $base_len - 1)];
		}

		return $passwd;
	}

	$i = 0;

	while ($i < $len) {
		$passwd .= $base_passwd[rand() % $base_len];
		++$i;
	}

	return $passwd;
}

/**
 * 当前请求是否为 AJAX / 期望 JSON 响应。
 *
 * 老框架对未授权请求一律回一段「JS 跳转登录页」的 HTML 且 HTTP 200，
 * 这对页面请求可行，但对 $.post(...,'json') 这类调用有两个后果：
 *   1) 状态码 200 让调用方误判为成功；
 *   2) 返回 HTML 导致 JSON 解析失败，前端只能报「未知错误」，
 *      用户无法得知真实原因是「会话已过期」。
 * 因此按请求类型分流：AJAX 回 401 + JSON，页面请求保持原行为不变。
 *
 * @return bool
 */
function isAjaxRequest()
{
	if (isset($_SERVER['HTTP_X_REQUESTED_WITH'])
		&& strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
		return true;
	}

	// fetch() 默认不带 X-Requested-With，退而依据 Accept 判断
	if (isset($_SERVER['HTTP_ACCEPT'])
		&& stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false
		&& stripos($_SERVER['HTTP_ACCEPT'], 'text/html') === false) {
		return true;
	}

	return false;
}

/**
 * 站点会话是否仍然可用（站点存在且未被管理员暂停）。
 *
 * 管理端「暂停」此前只写 vhost.status 并重载引擎；站点面板既不校验登录状态，
 * 也不校验既有会话，被暂停的租户刷新页面仍可改密、绑域名、上传文件，并通过
 * phpMyAdmin 单点登录导出数据库，暂停这一处置措施形同虚设。
 *
 * 只把「暂停」(status=1) 视为必须立即断开的处置；2/3 是超流量、数据库超限等
 * 自动配额状态，站点面板自带自助恢复入口（如 refreshDbUsed），在此拦截会让
 * 用户无法自助恢复。
 *
 * 这里必须直接查库：ep_vhost_user() 会优先返回登录时缓存的会话副本，站点在
 * 登录后被暂停时该副本仍是旧状态，用它会漏掉暂停。
 *
 * @param mixed $name 站点名
 * @return bool
 */
function ep_vhost_session_alive($name)
{
	if (!is_scalar($name) || strval($name) === '') {
		return false;
	}

	if (!function_exists('daocall')) {
		return true;
	}

	$row = daocall('vhost', 'getVhost', array(strval($name)));

	if (!is_array($row) || !$row) {
		return false;
	}

	return !isset($row['status']) || intval($row['status']) !== 1;
}

function needRole($role)
{
	/* 站点被暂停或删除后，既有会话必须立即失效；管理员会话（含模拟登录）
	   不受此限，以便运维处理被暂停的站点。 */
	if (strtolower(strval($role)) === 'vhost' && isrole('vhost') && !getrole('admin')
		&& !ep_vhost_session_alive(getrole('vhost'))) {
		unregisterRole('vhost');
	}

	if (!isrole($role)) {
		/* 登录页豁免：按解析后的 c/a 判定，而不是整串 QUERY_STRING 全等。
		   原实现要求 QUERY_STRING 一字不差等于 'c=session&a=loginForm'，
		   登录页只要带上任何附加参数（?c=session&a=loginForm&from=...），
		   就不命中豁免，未登录访问会不断自我跳转，登录表单永远打不开。 */
		$req_c = isset($_REQUEST['c']) && is_string($_REQUEST['c']) ? strtolower($_REQUEST['c']) : '';
		$req_a = isset($_REQUEST['a']) && is_string($_REQUEST['a']) ? strtolower($_REQUEST['a']) : '';

		if ($req_c === 'session' && $req_a === 'loginform') {
			exit('');
		}

		if (isAjaxRequest()) {
			if (!headers_sent()) {
				header('HTTP/1.1 401 Unauthorized');
				header('Content-Type: application/json; charset=utf-8');
			}

			exit(json_encode(array(
				'success'  => false,
				'code'     => 401,
				'msg'      => '会话已过期或无权访问，请重新登录后再试。',
				'relogin'  => true,
				'loginUrl' => '?c=session&a=loginForm',
			)));
		}

		exit('<html><body><script language="javascript">window.top.location.href="?c=session&a=loginForm";</script></body></html>');
	}
}

function microtime_float()
{
	list($usec, $sec) = explode(' ', microtime());
	// PHP 8.5 弃用非规范类型转换名：(double) 每次请求都会触发 Deprecated 告警。
	// (float) 与 (double) 在 PHP 中同为 float 类型，结果完全一致。
	return (float) $usec + (float) $sec;
}

function startFramework()
{
	if (!defined('CORE_DAEMON')) {
		__dispatch_init();
		echo __dispatch_start();
	}
}

function checkIfActive($string) {
	$array=explode(',',$string);
	$c = isset($_GET['c']) ? $_GET['c'] : '';
	$a = isset($_GET['a']) ? $_GET['a'] : '';
	if (in_array($c,$array)){
		return 'active';
	}elseif ($c=='index' && in_array($a,$array)){
		return 'active';
	}else
		return null;
}

function checkIfIn($string) {
	$array=explode(',',$string);
	$c = isset($_GET['c']) ? $_GET['c'] : '';
	$a = isset($_GET['a']) ? $_GET['a'] : '';
	if (in_array($c,$array)){
		return 'in';
	}elseif ($c=='index' && in_array($a,$array)){
		return 'in';
	}else
		return null;
}

function checkDomain($domain){
	if(empty($domain) || !preg_match('/^[-a-z0-9_*.]{2,512}$/i', $domain) || (stripos($domain, '.') === false) || substr($domain, -1) == '.' || substr($domain, 0 ,1) == '.' || substr_count($domain, '*')>1) return false;
	// 通配符只允许出现在最左侧且必须形如 `*.example.com`；此前 `a*b.com`
	// 这类中间带 * 的字符串也会通过校验，写进站点配置后无法解析。
	if (strpos($domain, '*') !== false && strncmp($domain, '*.', 2) !== 0) return false;
	return true;
}

function checkIp($ip)
{
	if (empty($ip) || !filter_var($ip, FILTER_VALIDATE_IP) && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
		return false;
	}

	return true;
}

function is_https(){
	if(isset($_SERVER['HTTPS']) && (strtolower($_SERVER['HTTPS']) == 'on' || $_SERVER['HTTPS'] === '1')){
		return true;
	}elseif(isset($_SERVER['HTTP_X_CLIENT_SCHEME']) && $_SERVER['HTTP_X_CLIENT_SCHEME'] == 'https'){
		return true;
	}elseif(isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] == 'https'){
		return true;
	}
	return false;
}

/**
 * 取当前请求的主机名（可带端口），并做严格白名单过滤。
 *
 * SERVER_NAME / HTTP_HOST 均可被请求头影响，直接拼进 `href` 或 `gethostbyname()`
 * 会被 Host 头注入利用（污染链接、产生外部 DNS 查询）。这里只允许常规主机名、
 * IPv4 或 [IPv6]，其余返回空串，由调用方回退到 localhost。
 */
/**
 * phpMyAdmin 是否随镜像安装（full 模式内置，cdn 模式不装）。
 *
 * 供管理端「mysql管理」入口按组件实体决定是否存在，避免组件缺失时留下打不开的
 * :3313 死链 / 空白页。
 */
function ep_phpmyadmin_available()
{
	static $available = null;

	if ($available !== null) {
		return $available;
	}

	// SYS_ROOT = <nodewww>/webftp/framework；nodewww = dirname(dirname(SYS_ROOT))
	$dbadmin_base = dirname(dirname(SYS_ROOT)) . '/dbadmin';
	$mysql_ok = is_file($dbadmin_base . '/mysql/index.php');
	$runtime_ok = is_file($dbadmin_base . '/runtime/index.php')
		&& is_file($dbadmin_base . '/runtime/libraries/classes/Version.php');
	$available = $mysql_ok || $runtime_ok;

	return $available;
}

/**
 * 读取 PHP / MySQL / phpMyAdmin 官方安全补丁自动同步状态。
 *
 * 宿主脚本 tools/security-patch-sync.sh 会把状态写入共享的
 * safe_dir/.ep-cache/security-patch-status；缓存缺失时回落到容器环境变量
 * （compose env_file 来自 .env），缺省按「已开启」处理（与默认值一致）。
 *
 * @return array 归一化后的状态字段
 */
function ep_security_patch_status()
{
	$status = array(
		'enabled' => true, 'php' => true, 'mysql' => true, 'phpmyadmin' => true,
		'schedule' => 'unknown', 'schedule_time' => '04:45',
		'last_state' => 'never', 'last_time' => '', 'last_message' => '',
		'php_state' => '', 'php_version' => '', 'php_message' => '',
		'mysql_state' => '', 'mysql_version' => '', 'mysql_message' => '',
		'pma_state' => '', 'pma_version' => '', 'pma_message' => '',
	);
	$safe = (isset($GLOBALS['safe_dir']) && is_scalar($GLOBALS['safe_dir']))
		? rtrim(strval($GLOBALS['safe_dir']), '/\\') : '';
	$file = $safe !== '' ? $safe . '/.ep-cache/security-patch-status' : '';
	$read = false;

	if ($file !== '' && is_file($file) && is_readable($file)) {
		$raw = @file_get_contents($file, false, null, 0, 65536);

		if (is_string($raw) && $raw !== '') {
			$map = array(
				'ENABLED' => 'enabled', 'PHP' => 'php', 'MYSQL' => 'mysql',
				'PHPMYADMIN' => 'phpmyadmin', 'SCHEDULE' => 'schedule',
				'SCHEDULE_TIME' => 'schedule_time', 'LAST_STATE' => 'last_state',
				'LAST_TIME' => 'last_time', 'LAST_MESSAGE' => 'last_message',
				'PHP_STATE' => 'php_state', 'PHP_VERSION' => 'php_version',
				'PHP_MESSAGE' => 'php_message', 'MYSQL_STATE' => 'mysql_state',
				'MYSQL_VERSION' => 'mysql_version', 'MYSQL_MESSAGE' => 'mysql_message',
				'PMA_STATE' => 'pma_state', 'PMA_VERSION' => 'pma_version',
				'PMA_MESSAGE' => 'pma_message',
			);

			foreach (preg_split('/\r?\n/', $raw) as $line) {
				$pos = strpos($line, '=');
				if ($pos === false) {
					continue;
				}
				$key = trim(substr($line, 0, $pos));
				if (!isset($map[$key])) {
					continue;
				}
				$val = trim(substr($line, $pos + 1));
				$field = $map[$key];

				if (in_array($field, array('enabled', 'php', 'mysql', 'phpmyadmin'), true)) {
					$status[$field] = in_array(strtolower($val), array('1', 'true', 'yes', 'on'), true);
					$read = true;
				}
				else if (is_scalar($val)) {
					$status[$field] = substr(strval($val), 0, 400);
					$read = true;
				}
			}
		}
	}

	if (!$read) {
		$flag = function ($key) {
			$v = getenv($key);
			if ($v === false && isset($_SERVER[$key])) {
				$v = $_SERVER[$key];
			}
			if ($v === false && isset($_ENV[$key])) {
				$v = $_ENV[$key];
			}
			if ($v === false || $v === null || $v === '') {
				return true;
			}
			return in_array(strtolower(trim(strval($v))), array('1', 'true', 'yes', 'on'), true);
		};
		$master = $flag('SECURITY_PATCH_SYNC');
		$status['enabled'] = $master;
		$status['php'] = $master && $flag('PHP_SECURITY_SYNC');
		$status['mysql'] = $master && $flag('MYSQL_SECURITY_SYNC');
		$status['phpmyadmin'] = $master && $flag('PHPMYADMIN_SECURITY_SYNC');
	}

	return $status;
}

/**
 * 机器对机器 API 是否强制 HTTPS（S-API-01）。
 *
 * 默认关闭：面板与节点之间目前仍可能通过内网 HTTP 直连，贸然强制会中断同步。
 * 部署了 TLS 终结（或节点间走 HTTPS）后，在 kangle 容器设置环境变量
 * EP_API_REQUIRE_HTTPS=1 即可让 api/index.php 拒绝所有明文请求。
 *
 * @return bool
 */
function ep_api_https_required()
{
	static $required = null;

	if ($required !== null) {
		return $required;
	}

	// PHP-FPM 默认 clear_env=1 会清掉容器环境变量，故再兜底读 $_SERVER / $_ENV。
	$v = getenv('EP_API_REQUIRE_HTTPS');

	if ($v === false && isset($_SERVER['EP_API_REQUIRE_HTTPS'])) {
		$v = $_SERVER['EP_API_REQUIRE_HTTPS'];
	}

	if ($v === false && isset($_ENV['EP_API_REQUIRE_HTTPS'])) {
		$v = $_ENV['EP_API_REQUIRE_HTTPS'];
	}

	$required = ($v === '1' || strtolower((string) $v) === 'true');

	return $required;
}

/**
 * 当前请求是否经由 HTTPS（含直接在 443 端口终结 TLS 的情况）。
 *
 * 不信任 X-Forwarded-Proto：该头可被客户端伪造，只有在反向代理已被显式
 * 配置为覆盖时才有意义，不能作为安全判据。
 *
 * @return bool
 */
function ep_api_is_https()
{
	if (!empty($_SERVER['HTTPS']) && strtolower(strval($_SERVER['HTTPS'])) !== 'off') {
		return true;
	}

	if (isset($_SERVER['SERVER_PORT']) && intval($_SERVER['SERVER_PORT']) === 443) {
		return true;
	}

	return false;
}

/**
 * API 签名 v2 的规范化载荷。
 *
 * v1（legacy）只签 `a + skey + r`，控制器 `c` 与全部业务参数都不在签名内，
 * 截获一条合法请求后即可改参重放。v2 用 HMAC-SHA256 覆盖请求方法、控制器、
 * 动作、请求 ID 与排序后的全部参数：
 *   - 参数按键名排序，值经 rawurlencode，避免拼接歧义；
 *   - 数组/对象参数直接返回空载荷，调用方据此拒绝；
 *   - 不含 `s` / `s2`，签名自身不能参与签名。
 *
 * @param string $a      动作
 * @param string $c      控制器
 * @param string $r      请求 ID（时间戳 + 随机串）
 * @param string $method HTTP 方法
 * @param array  $params 业务参数
 * @return string 规范化载荷；参数非法时为空串
 */
function ep_api_sig2_payload($a, $c, $r, $method, $params)
{
	if (!is_array($params)) {
		return '';
	}

	ksort($params, SORT_STRING);
	$pairs = array();

	foreach ($params as $k => $v) {
		if (!is_scalar($v)) {
			return '';
		}

		$pairs[] = rawurlencode(strval($k)) . '=' . rawurlencode(strval($v));
	}

	return "EPAPI2\n" . strtoupper(strval($method)) . "\n"
		. strval($a) . "\n" . strval($c) . "\n" . strval($r) . "\n"
		. implode('&', $pairs);
}

/**
 * 生成 API 签名 v2（HMAC-SHA256）。
 *
 * @return string 小写十六进制签名；参数非法时为空串
 */
function ep_api_sig2($skey, $a, $c, $r, $method, $params)
{
	$payload = ep_api_sig2_payload($a, $c, $r, $method, $params);

	if ($payload === '') {
		return '';
	}

	return hash_hmac('sha256', $payload, strval($skey));
}

/**
 * 是否允许仍使用 v1 签名（仅用于滚动升级的兼容窗口）。
 *
 * 默认关闭：新节点只接受 v2，截获旧请求改参的路径被关闭。集群滚动升级时
 * 先升级主控、再升级节点，新主控会同时携带 v1 + v2，旧节点仍能校验通过；
 * 若必须先升级节点，可在新节点设置 EP_API_ALLOW_LEGACY_SIG=1（或
 * setting.api_allow_legacy_sig=1）临时放行，完成后立即关闭。
 *
 * @return bool
 */
function ep_api_legacy_sig_allowed()
{
	static $allowed = null;

	if ($allowed !== null) {
		return $allowed;
	}

	$v = getenv('EP_API_ALLOW_LEGACY_SIG');

	if ($v === false && isset($_SERVER['EP_API_ALLOW_LEGACY_SIG'])) {
		$v = $_SERVER['EP_API_ALLOW_LEGACY_SIG'];
	}

	if ($v === false && isset($_ENV['EP_API_ALLOW_LEGACY_SIG'])) {
		$v = $_ENV['EP_API_ALLOW_LEGACY_SIG'];
	}

	if ($v === false) {
		$dbv = daocall('setting', 'get', array('api_allow_legacy_sig'));
		$v = is_scalar($dbv) ? strval($dbv) : '0';
	}

	$allowed = ($v === '1' || strtolower(strval($v)) === 'true');

	return $allowed;
}

/**
 * API 请求防重放：把请求 ID 写入共享业务库，返回消费结果。
 *
 * 为什么需要数据库这一层：文件缓存只在单机内有效。多台面板共用同一套数据
 * （同一 MySQL / 共享 SQLite）时，同一个请求 ID 在另一台机器上仍能再消费一次。
 * 业务库是这类部署下唯一天然共享的存储，故优先用唯一键做原子判重。
 *
 * @param string $nonce 请求 ID（参与签名的 r）
 * @param int    $ttl   保留窗口（秒）
 * @return bool|null true = 已使用过；false = 首次；null = 库不可用，由调用方回退
 */
function ep_api_nonce_db_consume($nonce, $ttl)
{
	static $table_ready = false;

	if (!function_exists('db_connectx')) {
		return null;
	}

	$dsn = isset($GLOBALS['db_cfg']['default']['dsn']) ? $GLOBALS['db_cfg']['default']['dsn'] : '';

	if (!is_string($dsn) || $dsn === '') {
		return null;
	}

	try {
		/* 低负载优化：复用 DAO 已建立的默认库连接。api/index.php 在验签前会先读
		 * setting 表并建好 $GLOBALS['dbs']['vhs']；旧实现这里再 db_connectx() 新开
		 * 一条 PDO，并重复执行 busy_timeout / WAL / secure_delete 与文件权限保护。
		 * 仅当 DSN 与 DAO 的 vhs.db 完全一致且当前不在事务中时复用，否则仍走
		 * db_connectx() 兜底。复用时不修改共享连接的 ERRMODE，下面同时兼容
		 * SILENT（PHP 7.4 默认）与 EXCEPTION（PHP 8 默认）两种错误模式。 */
		$db = null;
		$safe_dir = isset($GLOBALS['safe_dir']) ? strval($GLOBALS['safe_dir']) : '';
		$shared = isset($GLOBALS['dbs']['vhs']) ? $GLOBALS['dbs']['vhs'] : null;

		if ($shared instanceof PDO
			&& $safe_dir !== ''
			&& $dsn === 'sqlite:' . $safe_dir . 'vhs.db'
			&& !$shared->inTransaction()) {
			$db = $shared;
		}
		else {
			$db = db_connectx($dsn);
		}

		if (!$db) {
			return null;
		}

		// 建表失败（只读库 / 无 DDL 权限）时回退到本地缓存，
		// 不因为「防重放基础设施不可用」而拒绝所有合法 API 请求。
		if (!$table_ready) {
			/* 低负载/高并发：PHP-FPM 每请求静态复位，旧实现每个签名 API 请求都会
			 * 执行一次 CREATE TABLE IF NOT EXISTS（DDL/schema 写锁）。先只读查
			 * sqlite_master，表已存在直接复用，仅缺失时才建表。 */
			$exists = false;

			try {
				$st = $db->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'ep_api_nonce'");

				if ($st !== false && $st->execute() !== false) {
					$exists = ($st->fetchColumn() === 'ep_api_nonce');
				}
			}
			catch (PDOException $e) {
				$exists = false;
			}

			if (!$exists) {
				$ok = true;

				try {
					$ok = $db->exec('CREATE TABLE IF NOT EXISTS ep_api_nonce (nonce_hash CHAR(64) NOT NULL PRIMARY KEY, created_at BIGINT NOT NULL)');
				}
				catch (PDOException $e) {
					$ok = false;
				}

				if ($ok === false) {
					return null;
				}
			}

			$table_ready = true;
		}

		$now = time();

		/* 低频清理，避免判重表无限增长。原实现用 time()%17===0：那一整秒内的
		 * 并发 API 请求会同时执行 DELETE，形成无谓的 SQLite 写锁争用；改为
		 * 同进程至少间隔 60s 且 5% 概率触发，既保持清理又削峰。 */
		static $last_prune = 0;

		if ($now - $last_prune >= 60 && mt_rand(1, 20) === 1) {
			$last_prune = $now;
			$st = $db->prepare('DELETE FROM ep_api_nonce WHERE created_at < ?');

			if ($st === false || $st->execute(array($now - $ttl)) === false) {
				return null;
			}
		}

		$st = $db->prepare('INSERT INTO ep_api_nonce (nonce_hash, created_at) VALUES (?, ?)');

		if ($st === false) {
			return null;
		}

		$ok = $st->execute(array(hash('sha256', $nonce), $now));

		if ($ok === false) {
			$info = $st->errorInfo();
			$sqlstate = is_array($info) && isset($info[0]) ? strval($info[0]) : '';
			$driver = is_array($info) && isset($info[1]) ? intval($info[1]) : 0;

			// 唯一键冲突：SQLite driver code 19（SQLSTATE 23000）；MySQL 1062 同为 23000。
			if ($sqlstate === '23000' || $driver === 19) {
				return true;
			}

			return null;
		}

		return false;
	}
	catch (PDOException $e) {
		// 唯一键冲突（SQLSTATE 23000）即「该请求 ID 已被消费」，按重放拒绝。
		if ((string) $e->getCode() === '23000') {
			return true;
		}

		return null;
	}
	catch (Exception $e) {
		return null;
	}
}

/**
 * API 请求防重放：同一随机串（请求 ID）在有效期内只能消费一次。
 *
 * @param string $nonce 请求 ID（参与签名的 r）
 * @param int    $ttl   保留窗口（秒），应不小于时间戳窗口
 * @return bool true = 已使用过（重放，应拒绝）；false = 首次出现
 */
function ep_api_nonce_consume($nonce, $ttl = 600)
{
	static $seen = array();

	$nonce = (string) $nonce;

	// 空请求 ID 无法区分重放，按「已消费」处理，由调用方拒绝。
	if ($nonce === '') {
		return true;
	}

	if (isset($seen[$nonce])) {
		return true;
	}

	$seen[$nonce] = true;

	// 多机部署：共享业务库里的唯一键才是全局判重依据。
	$db_result = ep_api_nonce_db_consume($nonce, $ttl);

	if ($db_result !== null) {
		return $db_result;
	}

	$base = isset($GLOBALS['safe_dir']) ? rtrim($GLOBALS['safe_dir'], '/\\') : '';

	// 无法持久化判重时若仍放行，同一签名请求可在时间窗内任意重放，必须失败关闭。
	if ($base === '') {
		return true;
	}

	$dir = $base . '/.ep-cache/api-nonce';

	if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
		return true;
	}

	@chmod($dir, 0700);

	$file = $dir . '/' . hash('sha256', $nonce);
	$now = time();
	$existed = is_file($file);
	$fp = @fopen($file, 'c+b');

	if (!$fp) {
		return true;
	}

	@chmod($file, 0600);

	// is_file + touch 之间存在并发窗口：多个进程可同时判定首次并放行。
	// 在独占锁内重新读取状态并写入时间戳，保证同一 nonce 只有一个消费者。
	if (!@flock($fp, LOCK_EX)) {
		fclose($fp);
		return true;
	}

	$stat = fstat($fp);
	$mtime = is_array($stat) && isset($stat['mtime']) ? intval($stat['mtime']) : 0;
	$size = is_array($stat) && isset($stat['size']) ? intval($stat['size']) : 0;

	if (($existed || $size > 0) && $mtime > 0 && ($now - $mtime) < $ttl) {
		@flock($fp, LOCK_UN);
		fclose($fp);
		return true;
	}

	$stamp = (string) $now;
	$ok = @ftruncate($fp, 0);

	if ($ok) {
		rewind($fp);
		$written = @fwrite($fp, $stamp);
		$ok = ($written === strlen($stamp));
	}

	if ($ok) {
		$ok = @fflush($fp);
	}

	@flock($fp, LOCK_UN);
	fclose($fp);

	if (!$ok) {
		return true;
	}

	/* 低频清理，避免判重目录无限增长。原实现用 time()%17===0：那一整秒内的
	 * 并发 API 请求会同时 glob/unlink 整个目录，形成无谓的文件系统扫描与
	 * 目录项争用；与 DB 判重路径同口径改为进程内至少间隔 60s 且 5% 概率错峰。 */
	static $last_prune = 0;

	if ($now - $last_prune >= 60 && mt_rand(1, 20) === 1) {
		$last_prune = $now;
		$files = @glob($dir . '/*');

		if (is_array($files)) {
			foreach ($files as $f) {
				$m = @filemtime($f);

				if ($m !== false && ($now - $m) > $ttl) {
					@unlink($f);
				}
			}
		}
	}

	return false;
}

function ep_request_host()
{
	$host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST']
		: (isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : '');
	$host = is_string($host) ? trim($host) : '';

	if ($host === '') {
		return '';
	}

	if (!preg_match('/^(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9.-]+)(:[0-9]{1,5})?$/', $host, $m)) {
		return '';
	}

	/* Host 头是外部输入：端口必须在合法范围，IPv6 字面量必须能通过
	 * filter_var 校验，避免把 host:99999 / [::::] 这类畸形 Host 拼进重定向
	 * 链接或用于生成访问地址。 */
	if (isset($m[2]) && $m[2] !== '') {
		$port = intval(substr($m[2], 1));

		if ($port < 1 || $port > 65535) {
			return '';
		}
	}

	if ($host[0] === '[') {
		$end = strpos($host, ']');

		if ($end === false || !filter_var(substr($host, 1, $end - 1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			return '';
		}
	}

	return $host;
}

/**
 * 取当前请求的主机名但剥离端口，IPv6 字面量保留方括号。
 *
 * 面板常直接以 `host:3312` 访问，HTTP_HOST 自带 `:3312`；调用方再拼接
 * `:3313` 之类的面板端口会得到 `host:3312:3313` 这种非法地址，链接打不开。
 * 需要拼接固定端口的场景一律先经本函数去掉原端口。
 *
 * @return string 形如 `example.com` / `1.2.3.4` / `[::1]`；无 Host 时为空串
 */
function ep_request_hostname()
{
	$host = ep_request_host();

	if ($host === '') {
		return '';
	}

	if (strncmp($host, '[', 1) === 0) {
		$end = strpos($host, ']');

		return $end === false ? $host : substr($host, 0, $end + 1);
	}

	$pos = strrpos($host, ':');

	return $pos === false ? $host : substr($host, 0, $pos);
}

/**
 * 面板显示用的服务器地址：基于已过滤的 Host 推导，避免模板直接调用
 * gethostbyname($smarty.server.SERVER_NAME) 把任意 Host 头原样回显成 XSS。
 *
 * 解析失败时 gethostbyname() 会原样返回输入，因此输入必须先经
 * ep_request_hostname() 白名单过滤；最终结果再做一次字符集合收敛。
 *
 * @return string
 */
function ep_server_ip_for_display()
{
	static $cache = array();

	$host = ep_request_hostname();

	if ($host === '') {
		return '';
	}

	if (isset($cache[$host])) {
		return $cache[$host];
	}

	if ($host[0] === '[') {
		$cache[$host] = $host;
		return $cache[$host];
	}

	$resolved = gethostbyname($host);
	$cache[$host] = preg_replace('/[^A-Za-z0-9.:-]/', '', is_string($resolved) ? $resolved : '');

	return $cache[$host];
}

/**
 * 解析主机名为全部 IP（A + AAAA），IP 字面量归一后原样返回。
 *
 * 为什么不用 gethostbyname()：解析失败时它会把输入原样返回，IPv6 字面量、
 * AAAA-only 域名和多 IP 主机都会被误判成「解析到了别的地址」。这里统一返回
 * 集合，调用方用 ep_host_ips_match() 求交，而不是拿单个字符串比相等。
 *
 * 入参允许 Host 头形式（`[::1]:8080` / `example.com:80`），先剥方括号与端口。
 *
 * @param mixed $host
 * @return array 解析成功返回 IP 列表；失败返回空数组
 */
function ep_resolve_host_ips($host)
{
	$host = is_scalar($host) ? trim(strval($host)) : '';

	if ($host === '') {
		return array();
	}

	if (strncmp($host, '[', 1) === 0) {
		$end = strpos($host, ']');

		if ($end !== false) {
			$host = substr($host, 1, $end - 1);
		}
	}
	elseif (preg_match('/^([^:]+):[0-9]{1,5}$/', $host, $m)) {
		$host = $m[1];
	}

	if ($host === '') {
		return array();
	}

	if (filter_var($host, FILTER_VALIDATE_IP)) {
		return array($host);
	}

	$ips = array();
	$resolved = @gethostbynamel($host);

	if (is_array($resolved)) {
		$ips = $resolved;
	}

	if (function_exists('dns_get_record')) {
		$aaaa = @dns_get_record($host, DNS_AAAA);

		if (is_array($aaaa)) {
			foreach ($aaaa as $record) {
				if (is_array($record) && isset($record['ipv6']) && $record['ipv6'] !== '') {
					$ips[] = $record['ipv6'];
				}
			}
		}
	}

	return array_values(array_unique($ips));
}

/**
 * 判断两个主机（域名 / IP / Host 头）是否解析到至少一个相同 IP。
 *
 * 用于「域名是否解析到本节点」校验：IPv6 节点、AAAA-only 域名、多 IP 节点
 * 都必须能匹配上，不能用 gethostbyname() 的单值相等比较。
 *
 * @param mixed $a
 * @param mixed $b
 * @return bool
 */
function ep_host_ips_match($a, $b)
{
	$ips_a = ep_resolve_host_ips($a);
	$ips_b = ep_resolve_host_ips($b);

	if (empty($ips_a) || empty($ips_b)) {
		return false;
	}

	$norm = array();

	foreach ($ips_a as $ip) {
		$bin = @inet_pton($ip);
		$norm[$bin === false ? strtolower($ip) : bin2hex($bin)] = true;
	}

	foreach ($ips_b as $ip) {
		$bin = @inet_pton($ip);
		$key = $bin === false ? strtolower($ip) : bin2hex($bin);

		if (isset($norm[$key])) {
			return true;
		}
	}

	return false;
}

/* ==========================================================================
 * 安全内核（T01）：CSRF 防护 / 审计日志 / 凭据读取
 *
 * 落点为什么是 runtime.php（AD-1）：本文件被所有入口（admin/index.php、
 * vhost/index.php、api/index.php…）无条件 include，且所有函数定义都排在
 * 末尾的引导段之前。因此这里新增的函数：
 *   ① 零加载风险，不需要引入新的 load_lib 约定；
 *   ② 在 runtime.php:551 加载 config.php 之前就已经全部定义完毕，
 *      故 config.php 与 node.cfg.php 中可以安全调用本文件的函数。
 * ========================================================================== */

/* --------------------------------------------------------------------------
 * CSRF 常量（SK-3：常量定义在 runtime.php）
 * ------------------------------------------------------------------------ */
if (!defined('CSRF_SESSION_KEY')) {
	/** session 中存放 token 的键名 */
	define('CSRF_SESSION_KEY', '_csrf_token');
}
if (!defined('CSRF_FIELD_NAME')) {
	/** token 的提交字段名（POST 字段 / 表单隐藏域） */
	define('CSRF_FIELD_NAME', '_csrf');
}
if (!defined('CSRF_HEADER_NAME')) {
	/** token 的请求头名，供 curl / 自动化验收使用（SEC-10/11） */
	define('CSRF_HEADER_NAME', 'X-CSRF-Token');
}
if (!defined('CSRF_REAUTH_PARAM')) {
	/** 二次密码确认的默认提交字段名 */
	define('CSRF_REAUTH_PARAM', 'reauth_pass');
}

if (!defined('CSRF_REAUTH_NONE')) {
	/** 二次密码确认强度：不需要 */
	define('CSRF_REAUTH_NONE', 0);
}
if (!defined('CSRF_REAUTH_STRICT')) {
	/** 二次密码确认强度：需要且强制，未提供或错误一律 403 */
	define('CSRF_REAUTH_STRICT', 2);
}

/**
 * 生成或读取当前会话的 CSRF token（SEC-06）
 *
 * 幂等：同一会话内多次调用返回同一个值，不会每次刷新。
 *
 * @return string 64 位十六进制 token
 */
function csrf_token()
{
	global $_SESSION;

	// 长度校验一并做掉：历史会话里若存在被截断/非法的值，直接重建，
	// 避免用一个弱 token 去和攻击者可控的值做比较。
	if (isset($_SESSION[CSRF_SESSION_KEY])
		&& is_string($_SESSION[CSRF_SESSION_KEY])
		&& strlen($_SESSION[CSRF_SESSION_KEY]) >= 32) {
		return $_SESSION[CSRF_SESSION_KEY];
	}

	if (function_exists('random_bytes')) {
		try {
			$_SESSION[CSRF_SESSION_KEY] = bin2hex(random_bytes(32));
		}
		catch (Exception $e) {
			// CSPRNG 不可用时退化为多重熵源拼接（仍远强于 rand()）
			$_SESSION[CSRF_SESSION_KEY] = md5(uniqid('', true) . microtime(true) . mt_rand() . serialize($_SERVER));
		}
	}
	else {
		$_SESSION[CSRF_SESSION_KEY] = md5(uniqid('', true) . microtime(true) . mt_rand() . serialize($_SERVER));
	}

	return $_SESSION[CSRF_SESSION_KEY];
}

/**
 * 判断本次请求进入前，会话里是否已经存在 token。
 *
 * 用途：登录场景需要区分「客户端根本没拿到过 token」与「客户端丢弃了 token」。
 * 必须在 csrf_token() 之前调用——csrf_token() 会就地创建，调用后就再也问不出来了。
 *
 * @return bool true 表示此前已下发过 token
 */
function csrf_token_existed()
{
	global $_SESSION;
	return isset($_SESSION[CSRF_SESSION_KEY]) && is_string($_SESSION[CSRF_SESSION_KEY]);
}

/**
 * 生成供原生 <form method="post"> 使用的隐藏域（AD-4）
 *
 * @return string 形如 <input type="hidden" name="_csrf" value="..." />
 */
function csrf_field()
{
	return '<input type="hidden" name="' . CSRF_FIELD_NAME . '" value="'
		. htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '" />';
}

/**
 * 把数组编码成可安全内联进 <script> 的 JSON（模板修饰器）。
 *
 * json_encode() 默认不转义 `<`，字符串里的 `</script>` 会提前闭合脚本块，
 * 使 AJAX 返回的凭据标签、证书域名等成为存储型 XSS。这里强制 HEX 标记，
 * 把 < > & ' " 全部编码成 \uXXXX，JSON 语义不变但无法跳出脚本上下文。
 *
 * @param mixed $value
 * @return string
 */
function ep_json_for_script($value)
{
	$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

	if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
		$flags |= JSON_INVALID_UTF8_SUBSTITUTE;
	}

	$json = json_encode($value, $flags);

	return $json === false ? 'null' : $json;
}

/**
 * 把引擎返回的 JS 源码安全内联进 <script>（模板修饰器）。
 *
 * Kangle 的 core.whm / get_connection 直接返回一段 JS 数组字面量，元素是
 * 当前连接的源地址、请求 URI、Host 与 Referer——全部由任意访客控制。
 * 这段文本被原样写进页面 <script> 里，HTML 解析器只认字面量 "</script"，
 * 与 JS 的字符串边界无关：访客请求 `/?x=</script><script>…` 就能闭合脚本块，
 * 把面板变成挂马页面。这里把 "</" 改写成 "<\/"：在 JS 字符串与正则字面量里
 * 语义完全等价（`\/` 就是 `/`），但 HTML 解析器再也看不到结束标签。
 *
 * @param mixed $value JS 源码文本
 * @return string 可安全内联的 JS 源码
 */
function ep_js_source($value)
{
	return str_replace('</', '<\\/', (string) $value);
}

/**
 * 校验 7z 归档条目是否可以安全解压（zip-slip / 符号链接逃逸）
 *
 * 恢复流程以 root 把归档解到 /vhs/kangle/etc、备份目录与站点根：归档里一条
 * `../../etc/...`、绝对路径、盘符路径或软链条目，都会把内容写到目标目录之外。
 * 7z 解压本身不限制条目路径，因此必须在 exec 之前先用 `7z l -slt` 读出清单，
 * 拒绝非法条目；无法解析或读取时按不安全处理。
 *
 * @param string      $seven_zip 7z 可执行文件路径
 * @param string      $archive   归档路径（支持 .001 分卷）
 * @param string|null $base_dir  解压目标目录；给出时还要求条目沿路任一段不是软链
 * @return bool true=全部条目安全；false=非法条目/无法解析/文件不可读/目标被软链
 */
function ep_archive_list_safe($seven_zip, $archive, $base_dir = null)
{
	if (!is_string($seven_zip) || $seven_zip === '' || !is_file($seven_zip)) {
		return false;
	}

	if (!is_string($archive) || $archive === '' || (!is_file($archive) && !is_link($archive))) {
		return false;
	}

	$lines = array();
	$status = 1;
	$cmd = escapeshellarg($seven_zip) . ' l -slt -- ' . escapeshellarg($archive) . ' 2>&1';

	/* 异常归档/损坏分卷可能让 7z 长时间阻塞并占死一个 FPM worker；用 OS 级
	 * 超时兜底（超时退出码 124 按不安全处理）。测试/受限环境无 helper 时保持原命令。 */
	if (function_exists('ep_cmd_timeout')) {
		$cmd = ep_cmd_timeout($cmd, 300, 'EP_ARCHIVE_TIMEOUT');
	}

	/* 低负载/安全：恶意归档可包含海量条目，exec() 会把 stdout 全部装进 $lines
	 * 数组（8MiB 短行即可放大成数百 MB PHP 数组）。经 head 限制 8MiB 且 20 万行，
	 * 并用 bash pipefail 保留 7z/超时退出码：任一上游失败或输出被截断（SIGPIPE）
	 * 都会得到非零状态 → 这里按不安全 fail-closed 拒绝。 */
	if (DIRECTORY_SEPARATOR !== '\\' && is_executable('/bin/bash')) {
		$cmd = 'bash -o pipefail -c ' . escapeshellarg($cmd . ' | head -c 8388609 | head -n 200001');
	}

	@exec($cmd, $lines, $status);

	if ($status !== 0) {
		return false;
	}

	$in_entries = false;
	$count = 0;

	foreach ($lines as $line) {
		if (!$in_entries) {
			/* 条目区以连续短横线分隔；之前的 Path 是归档自身。 */
			if (strpos($line, '----------') === 0) {
				$in_entries = true;
			}

			continue;
		}

		if (strpos($line, 'Attributes = ') === 0) {
			$attr = trim(substr($line, 13));

			/* 7z 会把 DOS 属性与 Unix 模式一起输出（如 "A lrwxrwxrwx"），
			 * 因此不能只看首字符：按「独立 token」匹配 l 开头的 Unix 模式。
			 * 解压软链会先建链，后续条目借它写出目标目录。 */
			if ($attr !== '' && preg_match('/(^|\s)[lL][rwxstST-]{9}($|\s)/', $attr)) {
				return false;
			}

			continue;
		}

		if (strpos($line, 'Path = ') !== 0) {
			continue;
		}

		$path = str_replace('\\', '/', substr($line, 7));

		if ($path === '' || $path[0] === '/' || preg_match('#^[A-Za-z]:#', $path)
			|| preg_match('#(^|/)\.\.(/|$)#', $path)) {
			return false;
		}

		/* 条目本身合法不代表落盘安全：站点根由站点用户掌控（站点 PHP/FTP 可建
		 * 软链、也可把 doc_root 换成软链），恢复时 7z 以 root 打开目标路径会
		 * 跟随软链写到 /etc/cron.d 之类。给出目标目录时，从 / 起逐段 lstat，
		 * 条目沿路任一段是软链就按不安全处理。 */
		if (is_string($base_dir) && $base_dir !== '') {
			$walk = '';

			foreach (explode('/', rtrim($base_dir, '/') . '/' . $path) as $seg) {
				if ($seg === '' || $seg === '.') {
					continue;
				}

				$walk .= '/' . $seg;

				if (is_link($walk)) {
					return false;
				}
			}
		}

		++$count;
	}

	return $in_entries && $count > 0;
}

/**
 * 把站点内相对文件名解析成可安全读取的真实路径
 *
 * 站点根与其中的文件名（`access`、`certificate`、域名 `.crt/.key`）都来自
 * 数据库，但文件本身由站点用户掌控：可把文件或中间目录换成软链，之后以 root
 * 运行的同步/打包进程 `file_get_contents()` 就会把站点外文件（`/root/.ssh/id_rsa`、
 * `/etc/shadow`）读进载荷。这里拒绝绝对路径与 `..` 段、拒绝最后一段软链，并要求
 * `realpath()` 仍落在 `realpath(doc_root)` 内；任一不满足返回 false。
 *
 * @param string $doc_root 站点根
 * @param string $rel      相对文件名（可含子目录）
 * @return string|false 可安全读取的真实路径
 */
function ep_doc_file($doc_root, $rel)
{
	$doc_root = rtrim(strval($doc_root), '/\\');
	$rel = str_replace('\\', '/', strval($rel));

	if ($doc_root === '' || $rel === '' || $rel[0] === '/' || strpos($rel, "\0") !== false) {
		return false;
	}

	foreach (explode('/', $rel) as $seg) {
		if ($seg === '..') {
			return false;
		}
	}

	$base = realpath($doc_root);

	if ($base === false || !is_dir($base)) {
		return false;
	}

	$path = $base . '/' . ltrim($rel, '/');

	/* 最后一段是软链时 realpath() 会解析到站点外，但悬空软链的 realpath()
	 * 返回 false、file_exists() 也返回 false，而 file_get_contents() /
	 * fopen() 仍会跟随，因此必须显式 lstat 判链。 */
	if (is_link($path)) {
		return false;
	}

	$real = realpath($path);

	if ($real === false) {
		return false;
	}

	$base_n = rtrim(str_replace('\\', '/', $base), '/');
	$real_n = str_replace('\\', '/', $real);

	if ($real_n !== $base_n && strpos($real_n, $base_n . '/') !== 0) {
		return false;
	}

	return $real;
}

/**
 * 目录本身与它的每一段父路径都不是软链（且真实存在）
 *
 * 迁移/恢复这类 root 写入会直接用字面路径落盘：站点用户把自己站点目录改名再
 * 建一条同名软链后，root 的 `wget -O`、`7z -o` 就会顺着软链写到 `/etc` 之类
 * 位置。这里从 `/` 起逐段 lstat，任一段是软链即返回 false；不满足 fail-closed。
 *
 * @param string $dir 绝对目录路径
 * @return string|false 真实路径
 */
function ep_dir_no_symlink($dir)
{
	$dir = rtrim(strval($dir), '/\\');

	if ($dir === '' || $dir[0] !== '/') {
		return false;
	}

	$walk = '';

	foreach (explode('/', $dir) as $seg) {
		if ($seg === '' || $seg === '.') {
			continue;
		}

		$walk .= '/' . $seg;

		if (is_link($walk)) {
			return false;
		}
	}

	$real = realpath($dir);

	return ($real !== false && is_dir($real)) ? $real : false;
}

/**
 * 从当前请求中提取客户端提交的 token
 *
 * 只接受 POST 字段与请求头，**不接受 GET 查询串**：
 * token 出现在 URL 里会随 Referer 外泄，等于放弃防护。
 *
 * @return string 未提交或类型异常时返回空字符串
 */
function csrf_request_token()
{
	$token = '';

	if (isset($_POST[CSRF_FIELD_NAME])) {
		$token = $_POST[CSRF_FIELD_NAME];
	}
	else if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
		$token = $_SERVER['HTTP_X_CSRF_TOKEN'];
	}

	// 数组（形如 ?_csrf[]=x）属于攻击性输入，直接判为「未提供」
	if (!is_string($token)) {
		return '';
	}

	return trim($token);
}

/**
 * 校验 SSO 跳转目标，防开放重定向（与 sso 控制器同源口径）
 *
 * 只允许：同源相对路径（以 ? / # / 单斜杠开头），或 http(s) 绝对地址且与当前请求
 * 同源（scheme + host + port 全等），或主机命中 setting sso_allowed_hosts
 * （换行分隔，裸主机仅默认端口，host:port 需端口一致）。控制字符、反斜杠、
 * URL 内嵌 user:pass 一律拒绝。不安全时返回空字符串，由调用方拒绝请求。
 *
 * 为什么需要它：vhost session.sso() 会把带签名（ep_sso_sign() 生成的 HMAC）的
 * 登录参数拼进 Location 头；目标若可指向任意站点，攻击者可诱导已登录用户跳转，
 * 把签名泄露到自己的站点（开放重定向 + 签名外泄）。admin / vhost 的 sso 控制器
 * 早已用同一白名单，这里把散落在 session.sso() 的「仅校验 http(s)」补齐为真正的
 * 主机白名单。
 *
 * @param mixed $url
 * @return string 安全地址；不安全返回 ''
 */
function ep_sso_safe_redirect($url)
{
	if (!is_string($url) || $url === '') {
		return '';
	}

	// 控制字符可截断响应头；反斜杠在部分浏览器等价于斜杠，可绕过前缀判断
	if (preg_match('#[\x00-\x1F\x7F]#', $url) || strpos($url, '\\') !== false) {
		return '';
	}

	// 仅放行 ? / # 相对路径与单斜杠路径；//host 是协议相对绝对 URL，必须走主机白名单
	if (preg_match('/^[?#]/', $url) || preg_match('#^/(?!/)#', $url)) {
		return $url;
	}

	$parts = parse_url($url);

	if ($parts === false || !is_array($parts)) {
		return '';
	}

	// 含非 http/https 协议（javascript:/data:/mailto: 等）一律拒绝
	if (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), array('http', 'https'), true)) {
		return '';
	}

	// user:pass@host 会把真实主机藏在 @ 之后，一律拒绝
	if (isset($parts['user']) || isset($parts['pass'])) {
		return '';
	}

	if (empty($parts['host'])) {
		// 无 host：仅允许无协议的相对路径；http:/evil.com 这类畸形绝对 URL 拒绝
		return isset($parts['scheme']) ? '' : $url;
	}

	$host = strtolower($parts['host']);
	$scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
	$port = isset($parts['port']) ? intval($parts['port']) : 0;

	/* 当前请求口径。带签名的绝对跳转只允许「同源」——方案、主机、端口三者全等；
	 * 旧实现只比对主机名，于是 https://panel.local:8443/ 这类同机的另一个服务、
	 * 以及 HTTPS 页面里的 http:// 明文地址都会通过，等于把 SSO 签名交出去一次
	 * （同机服务可记录，明文链路可被嗅探）。 */
	$cur_scheme = 'http';

	if (isset($_SERVER['HTTPS']) && is_string($_SERVER['HTTPS'])
		&& $_SERVER['HTTPS'] !== '' && strtolower($_SERVER['HTTPS']) !== 'off') {
		$cur_scheme = 'https';
	}

	$cur_host = '';
	$cur_port = 0;

	if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== '') {
		/* 必须用当前请求的 scheme 解析 Host：旧实现固定按 http:// 解析，Host 不带
		 * 端口时默认得到 80，HTTPS 标准部署（实际端口 443）下同源绝对地址会被
		 * 判成端口不等而拒绝，SSO 交接链接只能退回 index.php。 */
		$cur = @parse_url(($cur_scheme === 'https' ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST']);

		if (is_array($cur) && isset($cur['host'])) {
			$cur_host = strtolower($cur['host']);
			$cur_port = isset($cur['port']) ? intval($cur['port']) : ($cur_scheme === 'https' ? 443 : 80);
		}
	}

	// 协议相对地址（//host/x）继承当前协议
	if ($scheme === '') {
		$scheme = $cur_scheme;
	}

	$eff_port = $port > 0 ? $port : ($scheme === 'https' ? 443 : 80);

	// HTTPS 页面不得把签名送到明文地址（含降级到 http 的同源地址）
	if ($cur_scheme === 'https' && $scheme === 'http') {
		return '';
	}

	if ($cur_host !== '' && $host === $cur_host && $eff_port === $cur_port) {
		return $url;
	}

	$allowed = array();

	if (function_exists('daocall')) {
		$cfg = daocall('setting', 'get', array('sso_allowed_hosts'));

		if (is_string($cfg)) {
			foreach (explode("\n", $cfg) as $h) {
				$h = strtolower(trim($h));

				if ($h !== '') {
					$allowed[] = $h;
				}
			}
		}
	}

	/* 配置项允许两种写法：裸主机名（只放行该主机，且仅默认端口）
	 * 与 host:port（端口必须与之相同）。 */
	foreach ($allowed as $entry) {
		$entry_host = $entry;
		$entry_port = 0;
		$parsed = @parse_url('http://' . $entry);

		if (is_array($parsed) && isset($parsed['host'])) {
			$entry_host = strtolower($parsed['host']);
			$entry_port = isset($parsed['port']) ? intval($parsed['port']) : 0;
		}

		if ($entry_host !== $host) {
			continue;
		}

		if ($entry_port > 0) {
			if ($eff_port === $entry_port) {
				return $url;
			}

			continue;
		}

		if ($eff_port === 80 || $eff_port === 443) {
			return $url;
		}
	}

	return '';
}

/**
 * 生成 SSO 交接签名（域分离，HMAC-SHA256）
 *
 * 旧实现用裸 md5(name . r . skey) 给 vhost 端签发交接链接，而 admin/vhost
 * 登录校验用的是 md5(r . name . sess_key . skey)。两者共用同一个全局 skey，
 * 且 vhost 端的 r 完全由调用方控制：普通站点用户可先取到 admin 的 sess_key，
 * 再让 vhost 端把该 sess_key 当作 r 签名，得到与 admin 登录完全相同的
 * md5 串，从而直接 registerRole('admin') 提权。这里把用途（scope）与每个
 * 字段的长度固定进 HMAC 输入，不同端点签出的值在密码学上不可互换。
 *
 * @param string $scope    用途标识，如 vhost-out
 * @param string $name     参与签名的站点/账号名
 * @param string $r        调用方提供的随机串
 * @param string $sess_key 当前端会话临时密钥（无则传空串）
 * @param string $skey     节点全局 skey
 * @return string 小写十六进制签名；skey 为空时返回空串
 */
function ep_sso_sign($scope, $name, $r, $sess_key, $skey)
{
	$scope = is_scalar($scope) ? strval($scope) : '';
	$name = is_scalar($name) ? strval($name) : '';
	$r = is_scalar($r) ? strval($r) : '';
	$sess_key = is_scalar($sess_key) ? strval($sess_key) : '';
	$skey = is_scalar($skey) ? strval($skey) : '';

	if ($skey === '') {
		return '';
	}

	/* 长度前缀：即使 r 里带分隔符，也无法把字段边界挪到另一用途上。 */
	$payload = 'nextpanel-sso:v1:'
		. strlen($scope) . ':' . $scope
		. ':' . strlen($name) . ':' . $name
		. ':' . strlen($r) . ':' . $r
		. ':' . strlen($sess_key) . ':' . $sess_key;

	return hash_hmac('sha256', $payload, $skey);
}

/**
 * 归一化「host[:port]」用于同源比对
 *
 * 为什么要剥掉默认端口：浏览器对 http://a.com/ 的 Origin 头不带 :80，
 * 而对 http://a.com:80/ 会带；不归一化会造成误判。
 *
 * @param string $url 绝对 URL
 * @return string 形如 example.com:3312；解析失败返回空字符串
 */
function csrf_origin_host($url)
{
	if (!is_string($url) || $url === '') {
		return '';
	}

	$parts = @parse_url($url);

	if (!is_array($parts) || !isset($parts['host']) || $parts['host'] === '') {
		return '';
	}

	$scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : 'http';
	$host = strtolower($parts['host']);
	$port = isset($parts['port']) ? intval($parts['port']) : 0;

	if ($port > 0 && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
		$host .= ':' . $port;
	}

	return $host;
}

/**
 * 同源判定（Origin / Referer 兜底）
 *
 * 只在「CSRF token 缺失或不可用」的放行路径上作为补充判据使用：
 * token 才是主防线，同源检查用来堵住「攻击者页面发起的跨站 POST」。
 * 浏览器对跨站 POST 一定会带 Origin（较老浏览器至少带 Referer），
 * 因此这里足以识别出来自第三方页面的请求。
 *
 * @return bool true 表示同源、或无法判定（交由调用方决定放行）
 */
function csrf_same_origin()
{
	$host_raw = isset($_SERVER['HTTP_HOST']) && is_scalar($_SERVER['HTTP_HOST']) ? trim(strval($_SERVER['HTTP_HOST'])) : '';

	// 拿不到 Host（CLI / 内部调用）时不额外收紧，避免误伤
	if ($host_raw === '') {
		return true;
	}

	/* 归一化当前 Host：浏览器 Origin 对默认端口不带 :80/:443，而 Host 可能带，
	 * 直接用原始 Host 比较会把同源请求误判为跨源。 */
	$host = csrf_origin_host((is_https() ? 'https' : 'http') . '://' . $host_raw);
	if ($host === '') {
		$host = strtolower($host_raw);
	}

	// Origin 优先：规范上跨站与同站的 POST 都会带
	if (isset($_SERVER['HTTP_ORIGIN']) && is_scalar($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== '') {
		return csrf_origin_host(strval($_SERVER['HTTP_ORIGIN'])) === $host;
	}

	if (isset($_SERVER['HTTP_REFERER']) && is_scalar($_SERVER['HTTP_REFERER']) && $_SERVER['HTTP_REFERER'] !== '') {
		return csrf_origin_host(strval($_SERVER['HTTP_REFERER'])) === $host;
	}

	// 两者都不带：多为 curl 等自动化客户端，放行（它们本来也能直接带 token）
	return true;
}

/**
 * 校验本次请求携带的 CSRF token（SEC-08）
 *
 * 比较一律走 hash_equals()：普通 ==/=== 在字符串比较时会逐字节短路返回，
 * 耗时差异可被用于逐字节爆破 token；hash_equals() 是恒定时间比较。
 *
 * @param bool $silent true = 只返回布尔值，不做任何阻断动作（供 csrf_guard 分档决策）；
 *                     false = 校验失败时直接 403 + 审计 + 终止请求
 * @return bool 校验通过返回 true
 */
function csrf_check($silent = false)
{
	$token = csrf_token();
	$given = csrf_request_token();

	$ok = ($given !== '') && hash_equals($token, $given);

	if (!$ok && !$silent) {
		csrf_deny('CSRF 校验失败', 'token');
	}

	return $ok;
}

/**
 * 拒绝本次请求：403 + 统一 JSON + 审计，然后终止（5.4 统一返回结构）
 *
 * @param string $msg    返回给前端的提示
 * @param string $reason 写入审计 detail 的原因代码
 * @return void 本函数不返回（exit）
 */
function csrf_deny($msg, $reason = '')
{
	$detail = array('reason' => $reason, 'c' => csrf_current_control(), 'a' => csrf_current_action());

	if (!headers_sent()) {
		header('HTTP/1.1 403 Forbidden');
		header('Content-Type: application/json; charset=utf-8');
	}

	csrf_audit_result('deny', $detail);
	exit(json_encode(array('success' => false, 'msg' => $msg)));
}

/**
 * 取当前请求的控制器名（已归一化为「末段 + 小写」）
 *
 * dispatch 允许 `c=foo/bar` 与 `c=foo-bar`（ '-' 会被替换成 '/'），
 * 类名取最后一段；PHP 类名/方法名不区分大小写，故统一小写后比对更稳妥，
 * 也不会因为大小写变形（如 c=HOST）被绕过强制清单。
 *
 * @return string
 */
function csrf_current_control()
{
	global $__core_env;

	$c = isset($__core_env['control']) ? $__core_env['control'] : (isset($_REQUEST['c']) ? $_REQUEST['c'] : '');

	if (!is_string($c)) {
		return '';
	}

	$pos = strrpos($c, '/');

	if ($pos !== false) {
		$c = substr($c, $pos + 1);
	}

	return strtolower($c);
}

/**
 * 取当前请求的 action 名（小写）
 *
 * @return string
 */
function csrf_current_action()
{
	global $__core_env;

	$a = isset($__core_env['action']) ? $__core_env['action'] : (isset($_REQUEST['a']) ? $_REQUEST['a'] : '');

	if (!is_string($a)) {
		return '';
	}

	return strtolower($a);
}

/**
 * 查询某个 c/a 在强制清单中的「二次密码确认强度」
 *
 * 强制清单以静态数组形式定义在函数体内（5.3：不新建配置文件、不引入新加载约定）。
 * key 保持与控制器方法同名的驼峰写法以便检索比对；比对时统一转小写，
 * 因为 PHP 的方法名不区分大小写，`a=setsshport` 同样能命中 setSshPort()。
 *
 * @param string $c 控制器名（大小写不敏感）
 * @param string $a action 名（大小写不敏感）
 * @return int|null 命中返回 CSRF_REAUTH_* 之一；未命中（即不属于强制清单）返回 null
 */
function csrf_enforce_level($c, $a)
{
	// ENFORCE 强制清单（2.3.3）：value = 二次密码确认强度
	static $enforce = array(
		'host' => array(
			'setSshPort'         => CSRF_REAUTH_STRICT, // 宿主级；改错即失联
			'toggleSsh'          => CSRF_REAUTH_STRICT, // 宿主级；关闭即彻底失联
			'changeRootPassword' => CSRF_REAUTH_STRICT, // 宿主 root 凭据
		),
		'docker' => array(
			'start'   => CSRF_REAUTH_NONE,   // 宿主级（经 docker.sock）
			'stop'    => CSRF_REAUTH_STRICT, // 宿主级；可致业务中断
			'restart' => CSRF_REAUTH_STRICT, // 宿主级（本轮新增 action）
		),
		'filemanager' => array(
			'upload'      => CSRF_REAUTH_NONE,  // 写站点根，root 权限
			'writeFile'   => CSRF_REAUTH_NONE,  // 写站点根
			'mkdir'       => CSRF_REAUTH_NONE,  // 写站点根
			'rename'      => CSRF_REAUTH_NONE,  // 写站点根
			'copy'        => CSRF_REAUTH_NONE,  // 写站点根
			'move'        => CSRF_REAUTH_NONE,  // 写站点根
			'chmod'       => CSRF_REAUTH_NONE,  // 写站点根
			'compress'    => CSRF_REAUTH_NONE,  // 触发 7z 子进程
			'delete'      => CSRF_REAUTH_STRICT, // 不可逆删除（前端已接入口令弹层）
			'batchDelete' => CSRF_REAUTH_STRICT, // 不可逆批量删除（前端已接入口令弹层）
			'extract'     => CSRF_REAUTH_STRICT, // 解压可覆盖既有文件（前端已接入口令弹层）
		),
		'session' => array(
			'login'          => CSRF_REAUTH_NONE,   // 防登录 CSRF（攻击者以自己账号劫持管理员会话）
			'logout'         => CSRF_REAUTH_NONE,   // 防强制登出骚扰
			'changePassword' => CSRF_REAUTH_STRICT, // 管理员凭据（用既有 oldpasswd 字段）
		),
		'acmessl' => array(
			'apply'              => CSRF_REAUTH_NONE,  // 触发外部 CA 请求（有配额/频率风险）
			'applyToVhost'       => CSRF_REAUTH_NONE,  // 写宿主证书 + 重载 kangle
			'deployCertToDomain' => CSRF_REAUTH_NONE,  // 写宿主证书（本轮新增）
			'renew'              => CSRF_REAUTH_NONE,  // DNS-01 续签（同 apply，有 CA 配额风险）
			'dnsconfigSave'      => CSRF_REAUTH_NONE,  // 写 DNS API 凭据
			'dnsconfigDelete'    => CSRF_REAUTH_STRICT, // 删凭据（不可逆）
			'dnsconfigTest'      => CSRF_REAUTH_NONE,  // 只读探测（出网请求）
			'dnsconfigDefault'   => CSRF_REAUTH_NONE,  // 切默认凭据
			'dnsRecordDel'       => CSRF_REAUTH_STRICT, // 直删服务商真实解析记录
			'throttleClear'      => CSRF_REAUTH_NONE,  // 解除节流（解除后仍受 fail 计数自然复封）
			'remove'             => CSRF_REAUTH_STRICT, // 删除证书
		),
		'manynode' => array(
			'add'          => CSRF_REAUTH_NONE,   // 变更全网同步拓扑
			'setLocalName' => CSRF_REAUTH_NONE,   // 变更主节点标识
			'del'          => CSRF_REAUTH_STRICT, // 变更全网同步拓扑
			'toggle'       => CSRF_REAUTH_STRICT, // 停用/启用多节点
		),
		// cert-renewal-cdn-distribution：证书分发写动作入强制清单
		'certdeploy' => array(
			'create'      => CSRF_REAUTH_NONE,
			'retry'       => CSRF_REAUTH_NONE,
			'runNow'      => CSRF_REAUTH_NONE,
			'installCron' => CSRF_REAUTH_NONE,
			'del'         => CSRF_REAUTH_STRICT,
		),
		// admin-system-cron：计划任务写动作入强制清单
		// 官方安全补丁自动同步一键开关（写宿主 .env 与定时调度）
		'security' => array(
			'toggleAutoPatch' => CSRF_REAUTH_NONE,
		),
		'admincron' => array(
			/* NP-07：save/run 可写入并执行任意 shell 命令（容器内 root），
			 * 与 changeRootPassword/docker.restart 同为最高危操作，必须二次密码；
			 * 否则会话劫持/CSRF 可绕过 reauth 防线直接 RCE。 */
			'save'      => CSRF_REAUTH_STRICT, // 创建/修改任务（可写 shell 命令）
			'del'       => CSRF_REAUTH_STRICT, // 不可逆删除任务+日志
			'toggle'    => CSRF_REAUTH_NONE,
			'run'       => CSRF_REAUTH_STRICT, // 立即执行任意命令
			'sync'      => CSRF_REAUTH_NONE,
			'clearLog'  => CSRF_REAUTH_NONE,
		),
	);

	/**
	 * action 名别名表：把「代码里真实存在的 action」映射到「设计文档登记的 action」。
	 *
	 * 已核实：manynode 控制器里真正的方法是 addLocalname()（小写 n），
	 * 设计文档登记的 setLocalName 在当前代码库中不存在。这里登记别名，
	 * 使真实 action 同样纳入强制清单，同时不改动文档登记的 28 项清单本身。
	 */
	static $alias = array(
		'manynode' => array('addLocalname' => 'setLocalName'),
	);

	$cl = strtolower($c);
	$al = strtolower($a);

	if ($cl === '' || $al === '' || !isset($enforce[$cl])) {
		return null;
	}

	// 直接命中：把清单 key 统一小写后比对，取回对应强度
	$lower_map = array_change_key_case($enforce[$cl], CASE_LOWER);

	if (isset($lower_map[$al])) {
		return $lower_map[$al];
	}

	if (isset($alias[$cl])) {
		foreach ($alias[$cl] as $real => $canonical) {
			if (strtolower($real) === $al) {
				return $enforce[$cl][$canonical];
			}
		}
	}

	return null;
}

/**
 * 判定 c/a 的 CSRF 策略档位（AD-3）
 *
 * @param string $c 控制器名
 * @param string $a action 名
 * @return string 'enforce' | 'observe' | 'skip'
 */
function csrf_policy($c, $a)
{
	/*
	 * 空间用户侧（vhost/index.php 定义 VHOST_PATH）：所有写请求一律 enforce token。
	 *
	 * 前端覆盖：vhost 每个页面（含 common/head.html）都输出 <meta name="csrf-token">
	 * 并加载 style/csrf.js，$.ajaxPrefilter + submit 捕获给所有 $.ajax 与原生 POST
	 * 表单注入 _csrf；登录页虽不加载 csrf.js，但 login.html 已内置 {{$csrf_field}}。
	 *
	 * 唯一豁免 sso 控制器：vhost/sso/login 是跨站免密登录入口，浏览器不持有本面板
	 * token，它用 md5(r.name.sess_key.skey) + hash_equals 做恒定时间签名校验
	 * （强度等价于共享密钥 HMAC，高于 CSRF token），与 api 入口的处理同理。
	 *
	 * 二次密码确认（reauth）不适用于 vhost：见 csrf_reauth_level() 的 VHOST 特例——
	 * 站点用户改密不收集管理员旧口令，若沿用共享清单的 STRICT 档会直接 403。
	 */
	if (defined('VHOST_PATH')) {
		return strtolower($c) === 'sso' ? 'skip' : 'enforce';
	}

	/* API 入口（api/index.php）用通信安全码 verificationskey() 做请求签名校验，
	   不依赖浏览器会话，也没有可注入的 CSRF token，必须整入口跳过。 */
	if (defined('API_PATH')) {
		return 'skip';
	}

	/* 管理端（admin/index.php）：所有写请求一律 enforce token。
	   前端覆盖：73 个管理页均引入 common/head.html（输出 meta 并加载 csrf.js），
	   仅 common.html 这个纯布局页不引 head 且无 POST 表单；
	   管理端不存在原生 XHR / fetch 的 POST（已全量检索）。历史实现只对
	   csrf_enforce_level() 清单内的 c/a enforce，清单外的写操作落到 observe
	   （仅审计不阻断），是剩余的 CSRF 缺口。 */
	if (defined('ADMIN_PATH')) {
		return 'enforce';
	}

	return csrf_enforce_level($c, $a) === null ? 'observe' : 'enforce';
}

/**
 * 该 c/a 是否需要二次密码确认
 *
 * @param string $c 控制器名
 * @param string $a action 名
 * @return bool
 */
function csrf_need_reauth($c, $a)
{
	// vhost 不做二次密码确认（站点用户改密不收集管理员旧口令）
	if (defined('VHOST_PATH')) {
		return false;
	}

	$level = csrf_enforce_level($c, $a);
	return $level !== null && $level > CSRF_REAUTH_NONE;
}

/**
 * 取该 c/a 的二次密码确认强度（未命中强制清单时返回 CSRF_REAUTH_NONE）
 *
 * @param string $c 控制器名
 * @param string $a action 名
 * @return int CSRF_REAUTH_* 之一
 */
function csrf_reauth_level($c, $a)
{
	// vhost 一律不做二次密码确认：站点用户改密表单只有 passwd，没有管理员旧口令；
	// 若沿用共享强制清单里 session.changePassword 的 STRICT 档，会把 vhost 改密 403。
	// 写请求的 CSRF token 仍由 csrf_policy() 的 enforce 档保证，防护不打折。
	if (defined('VHOST_PATH')) {
		return CSRF_REAUTH_NONE;
	}

	$level = csrf_enforce_level($c, $a);
	return $level === null ? CSRF_REAUTH_NONE : $level;
}

/**
 * 该 c/a 的二次密码确认凭据从哪个请求参数读取
 *
 * 为什么需要它：session.changePassword 的表单早已存在，且提交的旧密码字段名是
 * `oldpasswd`（见 admin/control/session.ctl.php:51）。若守卫另要求一个
 * reauth_pass 字段，改密功能会立刻 403——而这个功能本轮没有任何任务改前端。
 * 这里复用既有字段，既满足「改密必须验证旧口令」，又不需要动前端。
 *
 * @param string $c 控制器名
 * @param string $a action 名
 * @return string 请求参数名
 */
function csrf_reauth_param($c, $a)
{
	if (strtolower($c) === 'session' && strtolower($a) === 'changepassword') {
		return 'oldpasswd';
	}

	return CSRF_REAUTH_PARAM;
}

/**
 * 取面板当前管理员口令，用于二次密码确认比对
 *
 * 说明（A3）：该口令在 node.cfg.php 中是明文，因为 kangle 是闭源二进制，
 * WHM 鉴权必须拿到明文口令，结构上无法改为 password_hash()。
 * 因此二次确认只能做明文恒定时间比对，口令本体靠 C3（不入库 + chmod 600 +
 * 安装期强随机 + 环境变量注入）保护。
 *
 * @return string|null 取不到时返回 null（表示无法校验）
 */
function csrf_admin_password()
{
	if (!isset($GLOBALS['node_cfg']['localhost']['passwd'])) {
		return null;
	}

	$passwd = $GLOBALS['node_cfg']['localhost']['passwd'];

	if (!is_string($passwd) || $passwd === '') {
		return null;
	}

	return $passwd;
}

/**
 * 执行二次密码确认校验
 *
 * @param string $c 控制器名
 * @param string $a action 名
 * @return int 1 = 通过；0 = 提供了但错误；2 = 未提供（或面板口令不可知，无法校验）
 */
function csrf_reauth_check($c, $a)
{
	$param = csrf_reauth_param($c, $a);

	if (!isset($_REQUEST[$param])) {
		return 2;
	}

	$given = $_REQUEST[$param];

	// 数组型输入（?reauth_pass[]=x）按「错误」处理，不按「未提供」放行
	if (!is_string($given)) {
		return 0;
	}

	$expected = csrf_admin_password();

	if ($expected === null) {
		// 面板口令尚未初始化（首次安装流程），无从比对，交给业务层自行处理
		return 2;
	}

	return hash_equals($expected, $given) ? 1 : 0;
}

/**
 * 写一条 CSRF 维度的审计（5.5：module='csrf'，失败静默）
 *
 * @param string $result success | deny | error | observe
 * @param array  $detail 附加信息
 * @return bool
 */
function csrf_audit_result($result, $detail = array())
{
	return audit('csrf', csrf_current_action(), csrf_current_control() . '/' . csrf_current_action(), $result, $detail);
}

/**
 * CSRF 中央守卫（AD-2 / D1）
 *
 * 由 Control::__construct() 调用。选择这里作为唯一挂载点，是因为所有控制器
 * 都继承 Control 且构造函数被无条件调用（dispatch 里 `new $class()`），
 * 一处改动即可覆盖全部 31 个 ctl 文件，不需要逐个改造。
 *
 * 执行顺序（2.3.3）：
 *   1. 非 HTTP（CLI / 守护进程）→ SKIP
 *   2. 空间用户侧 VHOST_PATH → enforce token（sso 控制器因自带签名校验而豁免）
 *   3. 非 POST → 只确保 token 已生成（供视图输出 meta），放行
 *   4. 查策略表：enforce → 校验失败 403 + 审计 deny；observe → 审计 + 响应头，放行
 *   5. 需要二次密码确认 → 按强度档位校验
 *
 * @return void
 */
function csrf_guard()
{
	// 一个请求只守一次：控制器之间可能通过 ctlcall/dispatch 互相嵌套实例化，
	// 重复守卫会造成重复审计与不必要的开销。c/a 取自请求本身，与具体实例无关。
	static $done = false;

	if ($done) {
		return;
	}

	$done = true;

	// 1) 命令行与守护进程没有「跨站请求」的概念
	if (PHP_SAPI === 'cli' || defined('CORE_DAEMON')) {
		return;
	}

	// 2) 空间用户侧（VHOST_PATH）不再早退：走 csrf_policy() 的 enforce 档，
	//    校验 token（sso 控制器自带签名校验而豁免；二次密码确认对 vhost 关闭）。

	/*
	 * 3) 机器对机器通道（webftp/api/index.php、webftp/api/da.php）跳过。
	 *
	 * 为什么：api/index.php 在 dispatch 之前由 verificationSkey() 完成签名校验：
	 * v2 用 HMAC-SHA256 覆盖方法 / 控制器 / 动作 / 请求 ID / 全部业务参数；
	 * v1（md5(action + skey + r)）仅在显式兼容窗口内接受，默认关闭。
	 * api/da.php 不签 skey，但每个动作进入后都会由 checkAuth() 或站点
	 * Basic 凭据校验，未鉴权动作无法到达业务逻辑。
	 * r 内嵌 10 位时间戳并做 5 分钟窗口 + 一次性判重（防重放），
	 * 其认证强度高于浏览器 CSRF token；它们是 kangle ↔ 面板的服务端通道，
	 * 既没有浏览器环境，也不存在可被第三方页面借用的会话凭据。
	 * 对它们加 CSRF 没有安全收益，却会被 kangle 自身的同步流量刷满审计表。
	 *
	 * 判定方式：只有 api 入口会把 APPLICATON_ROOT 指向 .../webftp/api，
	 * admin / vhost 入口分别指向 .../webftp/admin 与 .../webftp/vhost。
	 * （shell.php / crontab.php 把该常量置为空串，不受影响。）
	 */
	if (defined('APPLICATON_ROOT')) {
		$entry_dir = basename(rtrim(strval(APPLICATON_ROOT), '/'));

		if ($entry_dir === 'api') {
			return;
		}
	}

	$c = csrf_current_control();
	$a = csrf_current_action();
	$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';

	// 3) 非写操作：仅确保 token 存在，使视图能输出 <meta name="csrf-token">
	if ($method !== 'POST' && $method !== 'PUT' && $method !== 'DELETE' && $method !== 'PATCH') {
		csrf_token();
		return;
	}

	$policy = csrf_policy($c, $a);

	if ($policy === 'enforce') {
		// 必须在 csrf_token() 之前取：csrf_token() 会就地创建 token，
		// 之后就无法区分「客户端没收到过 token」与「客户端丢弃了 token」了。
		$had_token = csrf_token_existed();
		$token = csrf_token();
		$given = csrf_request_token();

		/**
		 * 登录特例（session/login）：
		 * 若本次请求之前会话里根本没有 token，说明客户端从未从我们这里拿到过
		 * token——此时若直接拒绝，管理员会被彻底锁在门外（没有任何页面还能
		 * 再生成 token），属于不可接受的自伤。
		 *
		 * 放行条件因此收紧为三条同时成立：
		 *   ① 会话此前从未下发过 token（排除「已登录会话被劫持」这一登录 CSRF 前提）；
		 *   ② 客户端完全没提交 token（一旦提交，哪怕是错的，也回到严格比较）；
		 *   ③ 请求同源 —— 补上 token 缺席时的判据，挡住来自攻击者页面的跨站 POST。
		 * 放行一律写审计 result='observe'，去向可度量。
		 */
		if (!$had_token && $given === '' && $c === 'session' && $a === 'login') {
			if (!csrf_same_origin()) {
				csrf_deny('CSRF 校验失败', 'cross-origin-login');
			}

			csrf_audit_result('observe', array('reason' => 'login-fresh-session'));

			if (!headers_sent()) {
				header('X-EP-CSRF: observe');
			}

			return;
		}

		if ($given === '' || !hash_equals($token, $given)) {
			csrf_deny('CSRF 校验失败', 'token');
		}

		// token 通过后再看二次密码确认。强制清单内一律要求：未提供与错误都拒绝，
		// 不再保留「未提供也放行」的宽限档——那等于把口令弹层当成可选装饰。
		$level = csrf_reauth_level($c, $a);

		if ($level > CSRF_REAUTH_NONE) {
			$ret = csrf_reauth_check($c, $a);

			if ($ret !== 1) {
				csrf_deny('二次密码确认失败', $ret === 2 ? 'reauth-missing' : 'reauth');
			}
		}

		return;
	}

	if ($policy === 'observe') {
		// OBSERVE：不阻断，只量化敞口。
		// 因为 csrf.js 的 $.ajaxPrefilter 是全局注入，绝大多数管理端 POST 会自动
		// 带上 token，命中量预计很低——命中清单就是下一轮提升到 ENFORCE 的排序依据。
		$had_token = csrf_token_existed();
		$token = csrf_token();
		$given = csrf_request_token();

		if ($given === '' || !hash_equals($token, $given)) {
			csrf_audit_result('observe', array(
				'reason' => 'missing-or-invalid-token',
				'c'      => $c,
				'a'      => $a,
				'had'    => $had_token ? 1 : 0,
			));

			if (!headers_sent()) {
				header('X-EP-CSRF: observe');
			}
		}

		return;
	}
}

/* --------------------------------------------------------------------------
 * 凭据读取（C3 / AD-6）
 * ------------------------------------------------------------------------ */

/**
 * 环境变量 → node.cfg.php 字段的映射表
 *
 * 命名统一 EP_ 前缀（5.2）。映射集中在此，避免散落到各调用点后口径漂移。
 *
 * @return array array(array(环境变量, 节点名, 字段名), ...)
 */
function node_cfg_env_map()
{
	static $map = array(
		array('EP_ADMIN_USER', 'user'),
		array('EP_ADMIN_PASS', 'passwd'),
		array('EP_DB_HOST', 'db_host'),
		array('EP_DB_USER', 'db_user'),
		array('EP_DB_PASS', 'db_passwd'),
		array('EP_WHM_PORT', 'port'),
	);

	return $map;
}

/**
 * 用环境变量覆盖 node.cfg.php 中的凭据（C3 / SEC-17）
 *
 * 优先级链：环境变量 → node.cfg.php 既有值 → （安装期）.example 模板默认值。
 *
 * 注入点为什么是 config.php：config.php 是 node.cfg.php 的唯一加载点，
 * 且由 runtime.php 在所有 runtime 函数定义完成之后加载，所以这里可以安全地
 * 调用本文件的函数。这样「已部署环境」与「全新安装」两条路径共用同一段逻辑。
 *
 * 只覆盖 localhost 节点：node.cfg.php 只在安装期/首次登录时被读取与回写，
 * 其余节点信息由面板业务库承载，不涉及仓库内的明文凭据。
 *
 * @return int 实际被环境变量覆盖的字段数量
 */
function node_cfg_apply_env()
{
	// 节点尚未载入（未安装）时无从覆盖，交给安装流程自行生成
	if (!isset($GLOBALS['node_cfg']) || !is_array($GLOBALS['node_cfg'])) {
		return 0;
	}

	$map = node_cfg_env_map();
	$applied = 0;

	foreach ($map as $item) {
		$env_name = $item[0];
		$field = $item[1];
		$value = getenv($env_name);

		// getenv 在变量不存在时返回 false；空字符串视为「未配置」，
		// 否则 `EP_ADMIN_PASS=` 会把口令清成空，导致面板再也登不进去。
		if ($value === false || $value === '') {
			continue;
		}

		if (!isset($GLOBALS['node_cfg']['localhost']) || !is_array($GLOBALS['node_cfg']['localhost'])) {
			$GLOBALS['node_cfg']['localhost'] = array();
		}

		$GLOBALS['node_cfg']['localhost'][$field] = $value;
		++$applied;
	}

	return $applied;
}

/**
 * 读取节点配置项的统一入口
 *
 * 供后续任务（T02+）取值使用，避免各处直接访问 $GLOBALS 导致口径分散。
 *
 * @param string $field 字段名，如 user / passwd / db_host
 * @param string $node  节点名，默认 localhost
 * @param mixed  $default 取不到时的默认值
 * @return mixed
 */
function node_cfg_get($field, $node = 'localhost', $default = null)
{
	if (!isset($GLOBALS['node_cfg'][$node]) || !is_array($GLOBALS['node_cfg'][$node])) {
		return $default;
	}

	if (!array_key_exists($field, $GLOBALS['node_cfg'][$node])) {
		return $default;
	}

	return $GLOBALS['node_cfg'][$node][$field];
}

/* --------------------------------------------------------------------------
 * 审计日志便捷入口（FM-23 / HARD-07 的载体）
 * ------------------------------------------------------------------------ */

/**
 * 写一条审计日志
 *
 * 这是全项目推荐的审计写入方式（5.5）。**必须失败静默**：
 * 审计是旁路设施，绝不允许因为写审计失败而阻断业务。
 *
 * 做了三层防护保证不阻断业务：
 *   ① 无法加载 audit.api.php 时直接返回 false（避免 new 一个不存在的类导致致命错误）；
 *   ② 整个调用包在 try/catch(Throwable) 里，任何异常都吞掉；
 *   ③ AuditApi::write() 内部还会再做一次兜底。
 *
 * @param string $module host|docker|filemanager|session|ssl|cdn|csrf|vhost|acmessl|manynode
 * @param string $action 操作名，与 csrf_policy 的 a 保持一致
 * @param string $target 操作对象：路径 / 容器 ID / 域名 / 账号名 / '-'
 * @param string $result success|deny|error|observe
 * @param array  $detail 附加信息，会被 json_encode
 * @return bool 写入成功返回 true；任何失败返回 false
 */
function audit($module, $action, $target, $result, $detail = array())
{
	if (!defined('SYS_ROOT') || !function_exists('apicall')) {
		return false;
	}

	// 静态缓存「审计模块是否可用」，避免每次写入都做一次文件存在性判断
	static $available = null;

	if ($available === null) {
		load_api('audit');
		$available = class_exists('AuditApi', false);
	}

	if (!$available) {
		return false;
	}

	try {
		$ret = apicall('audit', 'write', array($module, $action, $target, $result, $detail));
		return $ret ? true : false;
	}
	catch (Throwable $e) {
		return false;
	}
}

error_reporting(E_ERROR | E_PARSE | E_COMPILE_ERROR);

/* ─────────────────────────────────────────────────────────────────────────
 * 运行时可观测性 / 崩溃兜底（EP-KERNEL）
 *
 * 旧行为：display_errors 关闭后，未捕获异常与 fatal error 只留下 PHP 默认
 * 错误日志（位置随 SAPI 变化，容器里经常根本没有），后台表现为白屏。
 * 这里统一：
 *   - 生成短 request id，写入日志并回传 X-Request-Id，便于按请求串联；
 *   - 错误落到 /vhs/kangle/var/log/php-error.log（不可写则退回系统 error_log）；
 *   - 未捕获异常返回 500 泛化页面，绝不把堆栈/路径回显给浏览器；
 *   - shutdown 时补记 fatal（E_ERROR/E_PARSE 等 set_exception_handler 接不到的）。
 * ───────────────────────────────────────────────────────────────────────── */
function ep_request_id()
{
	static $id = null;

	if ($id !== null) {
		return $id;
	}

	try {
		if (function_exists('random_bytes')) {
			$id = bin2hex(random_bytes(8));
		}
	}
	catch (Throwable $e) {
		$id = null;
	}

	if ($id === null) {
		$id = substr(md5(uniqid('', true) . mt_rand()), 0, 16);
	}

	return $id;
}

function ep_log_dir()
{
	static $cached = null;

	if ($cached !== null) {
		return $cached === '' ? null : $cached;
	}

	$dir = dirname(SYS_ROOT) . '/../../var/log';

	if (!is_dir($dir)) {
		@mkdir($dir, 0700, true);
	}

	$cached = is_dir($dir) ? $dir : '';

	return $cached === '' ? null : $cached;
}

/**
 * 低负载优化：仅在目录权限与期望值不一致时才执行 chmod。
 *
 * 目录刚 is_dir() 过时 fileperms() 命中 PHP stat 缓存，不产生新 syscall；
 * 权限已正确时跳过 chmod，避免每请求刷新计划目录 ctime/inode 元数据。
 * 外部把权限放宽后仍会在下一次调用收紧回来，安全语义不变。
 *
 * @param string $dir  目录路径
 * @param int    $mode 期望权限位（含 sticky，如 0700 / 01777）
 * @return bool chmod 后（或本来就）满足期望权限返回 true
 */
function ep_ensure_dir_mode($dir, $mode)
{
	$mode = intval($mode) & 07777;
	$perms = @fileperms($dir);

	if ($perms !== false && ($perms & 07777) === $mode) {
		return true;
	}

	if (!@chmod($dir, $mode)) {
		return false;
	}

	// PHP 7.4 的 chmod 不会自动清 stat 缓存，必须清掉才能读到新权限。
	clearstatcache(true, $dir);
	$perms = @fileperms($dir);
	return $perms !== false && ($perms & 07777) === $mode;
}

function ep_log_error($message)
{
	$line = '[' . date('Y-m-d H:i:s') . '][' . ep_request_id() . '] ' . $message . PHP_EOL;
	$dir = ep_log_dir();

	if ($dir !== null && is_writable($dir)) {
		$file = $dir . '/php-error.log';
		@error_log($line, 3, $file);
		// 日志可能含文件路径/请求参数，只允许属主读取；权限已收紧时不再重复 chmod。
		$log_perms = @fileperms($file);
		if ($log_perms === false || ($log_perms & 07777) !== 0600) {
			@chmod($file, 0600);
		}
		return;
	}

	@error_log(rtrim($line));
}

$__ep_log_dir = ep_log_dir();

if ($__ep_log_dir !== null) {
	@ini_set('error_log', $__ep_log_dir . '/php-error.log');
}

@ini_set('log_errors', '1');

if (PHP_SAPI !== 'cli') {
	@ini_set('display_errors', '0');
}

set_exception_handler(function ($e) {
	ep_log_error('UNCAUGHT ' . get_class($e) . ': ' . $e->getMessage()
		. ' in ' . $e->getFile() . ':' . $e->getLine()
		. "\n" . $e->getTraceAsString());

	if (PHP_SAPI === 'cli') {
		fwrite(STDERR, "Internal error (request " . ep_request_id() . ")\n");
		exit(1);
	}

	if (!headers_sent()) {
		http_response_code(500);
		header('Content-Type: text/plain; charset=utf-8');
		header('X-Request-Id: ' . ep_request_id());
	}

	echo "服务暂时不可用，请稍后重试（request " . ep_request_id() . "）\n";
});

register_shutdown_function(function () {
	$err = error_get_last();

	if (!is_array($err)) {
		return;
	}

	$fatal = array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR);

	if (in_array($err['type'], $fatal, true)) {
		ep_log_error('FATAL [' . $err['type'] . '] ' . $err['message']
			. ' in ' . $err['file'] . ':' . $err['line']);
	}
});

define('NEXPANEL_VERSION', '3.3.0');
/* 品牌标识：英文短名 / 中文短名 / 英文全称。模板与 PHP 文案统一引用，
 * 避免版本更名后再次散落硬编码。 */
define('EP_BRAND_NAME', 'NextPanel');
define('EP_BRAND_NAME_ZH', '下一代智能面板');
define('EP_BRAND_FULL', 'Next-Generation Intelligent Panel');
/* 子模块品牌：CDN / DNS / 引擎核心（原 Kangle）/ 虚拟化容器（Docker）。
 * PHP、MySQL、phpMyAdmin 属于通用基础设施，不做品牌化。 */
define('EP_BRAND_CDN', 'Next-Gen Intelligent CDN');
define('EP_BRAND_CDN_ZH', '下一代智能CDN');
define('EP_BRAND_DNS', 'Next-Gen Intelligent DNS');
define('EP_BRAND_DNS_ZH', '下一代智能DNS');
define('EP_BRAND_CORE', 'Next-Gen Engine Core');
define('EP_BRAND_CORE_ZH', '下一代智能引擎核心');
define('EP_BRAND_DOCKER', 'Next-Gen Virtualized Containers');
define('EP_BRAND_DOCKER_ZH', '下一代智能虚拟化容器');
define('PHP_DEFAULT_VERSION', 'php74');
define('IIS_DEFAULT_VERSION', 'v2.0.50727');
define('ASDF_10_BVCX', 'ZHNhZmRqb2ozbzBqZmQwb2p1WzA0LTIzOT0yMy09aWUtZmpvc2lkZ');
/* S_IFDIR 在部分 SAPI/扩展下已是内置常量，无条件 define 会触发
 * 「Constant S_IFDIR already defined，PHP 9 将报错」告警；webftp.lib.php
 * 也有同名定义，两处都需判重。 */
if (!defined('S_IFDIR')) {
	define('S_IFDIR', 16384);
}
@set_time_limit(0);

if (!defined('SYS_ROOT')) {
	// PHP 8.4 起 trigger_error(..., E_USER_ERROR) 已弃用；直接终止并输出原因。
	exit('未定义常量 SYS_ROOT.');
}

/**
 * 修复 CGI SAPI 下 exec()/system()/proc_close() 退出码恒为 -1 的问题。
 *
 * 现象（远端部署实测，本地静态排查与 CLI 复现均无法发现）：
 *   kangle 派生 php74-cgi（FastCGI worker）时会把 **SIGCHLD 置为 SIG_IGN**
 *   ——实测 /proc/<php74-cgi>/status 的 SigIgn=0x11000，即 SIGPIPE(13) + SIGCHLD(17)。
 *   按 POSIX 语义，SIGCHLD 为 SIG_IGN 时子进程退出状态被内核**直接丢弃**，
 *   PHP 的 waitpid() 随即返回 -1/ECHILD。
 *
 * 影响面（比表象严重得多——它不是「某个功能失效」，而是「所有依赖退出码的判断全部失效」）：
 *   - HostApi::hostOk()   → 恒 false ⇒ SSH 端口/状态/root 密码/一键开关 全部不可用
 *   - DockerApi           → `$r['code'] !== 0` 恒真 ⇒ 容器启停永远报失败
 *   - backup/restore、process.lib.php 等凡用 exec 退出码判成败的路径同样受影响
 *   注意：CLI SAPI（php74 命令行）下 SIGCHLD 处置正常，退出码无误，
 *   因此只在「容器内 Web 请求」路径暴露，本地跑 CLI 自测会得出「没问题」的错误结论。
 *
 * 对策：在公共引导层把 SIGCHLD 恢复为默认处置，让 waitpid() 重新可拿到状态。
 *   这是**根因修复**，一次生效覆盖全部 exec 调用点，无需逐一改造调用方。
 *   实测：调用后 exec("true")/exec("false")/exec("exit 42") 分别返回 0/1/42。
 *
 * 安全性：仅重置信号处置为默认，不安装任何处理器；PHP 的 exec/system/proc_open
 *   自身会 waitpid 回收子进程，因此不会产生僵尸进程。
 * 兜底：pcntl 不可用时静默跳过（退出码问题依旧存在，但不引入新的致命错误）。
 */
if (function_exists('pcntl_signal') && defined('SIGCHLD')) {
	@pcntl_signal(SIGCHLD, SIG_DFL);
}

global $__core_env;
change_to_super();
/* 会话目录兜底：容器 entrypoint 已创建 1777 目录；源码部署或目录被清理时
 * 这里再确保一次，避免 session_start() 因路径不可写而白屏/登录态丢失。 */
$__ep_session_dir = SYS_ROOT . '/../../tmp';
if (!is_dir($__ep_session_dir)) {
	@mkdir($__ep_session_dir, 01777, true);
}
/* 面板以 root 运行时把会话目录收紧到 0700：01777 允许同机站点用户预置
 * sess_<id> 文件，use_strict_mode 会把“已存在”的文件当成合法会话，进而
 * 伪造管理员会话。非 root 部署保持 1777 以兼容多用户 php-fpm，sticky 位
 * 至少阻止其他用户删除/替换已有会话文件。
 * 低负载：仅在权限不一致时才 chmod（见 ep_ensure_dir_mode）。 */
$__ep_session_mode = (function_exists('posix_geteuid') && posix_geteuid() === 0) ? 0700 : 01777;
ep_ensure_dir_mode($__ep_session_dir, $__ep_session_mode);
unset($__ep_session_mode);
session_save_path($__ep_session_dir . '/');
/* T05-M1：会话 Cookie 安全属性。secure 跟随 is_https()（已识别代理的
 * X-Forwarded-Proto / X-Client-Scheme）HTTPS 终止于反向代理时也能正确标记；
 * httponly 阻断 JS 读取；samesite=Strict 阻断跨站 GET（含 <a>/location 顶层跳转）
 * 携带会话 Cookie，从根上封堵「GET 写操作」型 CSRF。必须在 session_start 之前设置。 */
/* 会话固定（session fixation）防护：use_strict_mode=1 拒绝未经服务端初始化的
 * session id，攻击者无法预置一个已知 id 诱导管理员登录后复用同一会话。 */
@ini_set('session.use_strict_mode', '1');
@ini_set('session.use_only_cookies', '1');
@ini_set('session.use_trans_sid', '0');
/* 提升会话 ID 随机性：48 字符 × 6 bit/字符（288 bit），降低暴力猜测与会话固定风险。 */
@ini_set('session.sid_length', '48');
@ini_set('session.sid_bits_per_character', '6');
/* 服务端空闲超时：默认 2 小时，可用 EP_SESSION_IDLE 覆盖（秒；<=0 或未设置时回落到默认 2 小时，并不会关闭超时）。
 * 超时后清空会话并轮换 id，下一次受保护请求会自然回到登录页。 */
$__ep_idle = intval(getenv('EP_SESSION_IDLE'));

if ($__ep_idle <= 0) {
	$__ep_idle = 7200;
}

@ini_set('session.gc_maxlifetime', (string) ($__ep_idle + 3600));
session_set_cookie_params(array(
	'lifetime' => 0,
	'path' => '/',
	'domain' => '',
	'secure' => is_https(),
	'httponly' => true,
	'samesite' => 'Strict'
));
session_start();

/* 控制器内如需确保会话可用，统一走此函数：runtime 入口已启动会话，
 * 重复 session_start() 会触发「A session had already been started」notice。 */
function ep_session_start()
{
	if (session_status() === PHP_SESSION_NONE) {
		@session_start();
	}

	return session_status() === PHP_SESSION_ACTIVE;
}

/* 高并发优化：提前释放会话文件锁。
 *
 * 文件型会话从 session_start 起持有独占锁直到请求结束，同一浏览器的并发请求
 * （多标签页 / AJAX 轮询 / 大文件下载）会被串行排队。对只读取会话、后续不再写
 * 入的慢动作（文件下载、日志轮询），读完会话后立即调用本函数释放锁，可让同会话
 * 其它请求立即并行。幂等：无活动会话时返回 false，不报错；数据先落盘再关锁。 */
/**
 * 原子写入文件：同目录随机临时文件 + 完整写入 + 权限设置 + rename 替换。
 *
 * 直接 fopen('w')/file_put_contents() 覆盖会先截断目标：写入中途进程被杀或磁盘满
 * 会留下半截配置；某些旧实现短写失败后 unlink 目标，反而删掉并发请求刚写好的
 * 有效文件。这里失败时只清理临时文件，旧目标保持原样。
 *
 * @param string $file    目标绝对路径（父目录必须已存在）
 * @param string $content 文件内容
 * @param int|null $mode  显式权限（如 0600/0700）；null 表示保留旧权限，新文件 0644
 * @return bool
 */
function ep_write_file_atomic($file, $content, $mode = null)
{
	if (!is_string($file) || $file === '' || !is_string($content)) {
		return false;
	}

	$dir = dirname($file);

	if ($dir === '' || !is_dir($dir)) {
		return false;
	}

	if ($mode === null) {
		$perm = is_file($file) ? @fileperms($file) : false;
		$mode = ($perm !== false) ? ($perm & 0777) : 0644;

		if ($mode === 0) {
			$mode = 0644;
		}
	}

	$mode = intval($mode) & 0777;
	$suffix = '';

	if (function_exists('random_bytes')) {
		try {
			$suffix = bin2hex(random_bytes(6));
		}
		catch (Throwable $e) {
			$suffix = '';
		}
	}

	if ($suffix === '') {
		$suffix = str_replace('.', '', uniqid('', true));
	}

	$tmp = $file . '.tmp.' . getmypid() . '.' . $suffix;

	/* 随机临时名也要先挡预置软链；创建时 umask(0077) 让临时文件从诞生起最多 0600，
	 * 避免默认 umask 下先落成 0644 再 chmod 的短暂暴露窗口。 */
	if (@is_link($tmp)) {
		return false;
	}

	$old_umask = umask(0077);
	$fp = @fopen($tmp, 'xb');
	umask($old_umask);

	if ($fp === false) {
		return false;
	}

	/* 创建后、写内容前先收紧权限：0600 令牌/凭据临时文件不再有默认 0644
	 * 的暴露窗口（最终落盘前仍会再校验一次 chmod 结果）。 */
	@chmod($tmp, $mode);

	$len = strlen($content);
	$written = 0;
	$ok = true;

	while ($written < $len) {
		$n = @fwrite($fp, substr($content, $written, 8192));

		if ($n === false || $n === 0) {
			$ok = false;
			break;
		}

		$written += $n;
	}

	if ($ok && !@fflush($fp)) {
		$ok = false;
	}

	/* PHP 8.1+ 提供 fsync：rename 前尽量刷到稳定存储，避免掉电/内核崩溃后
	 * 原子替换出的配置是 0 字节；旧版本或平台不支持时静默跳过。 */
	if ($ok && function_exists('fsync')) {
		@fsync($fp);
	}

	if (!@fclose($fp)) {
		@unlink($tmp);
		return false;
	}

	if (!$ok || !@chmod($tmp, $mode) || !@rename($tmp, $file)) {
		@unlink($tmp);
		return false;
	}

	return true;
}

function ep_session_release_lock()
{
	if (session_status() !== PHP_SESSION_ACTIVE) {
		return false;
	}

	session_write_close();

	return session_status() === PHP_SESSION_NONE;
}

if (!empty($_SESSION['janbao_role'])) {
	$__ep_last = isset($_SESSION['ep_last_activity']) ? intval($_SESSION['ep_last_activity']) : 0;

	if ($__ep_last > 0 && (time() - $__ep_last) > $__ep_idle) {
		$_SESSION = array();
		@session_regenerate_id(true);

		if (function_exists('ep_log_error')) {
			ep_log_error('SESSION idle timeout: roles cleared');
		}
	}

	$_SESSION['ep_last_activity'] = time();
}

unset($__ep_idle, $__ep_last);
register_shutdown_function('session_write_close');
/* 基础安全响应头（低风险、全局生效）：
 * - nosniff：阻止浏览器把声明类型之外的内容当脚本/样式执行
 * - SAMEORIGIN：禁止第三方站点通过 frame 嵌套面板（面板自身未使用 iframe）
 * - Referrer-Policy：跨站跳转不泄露完整面板 URL
 * 具体接口若需覆盖，可在输出前自行 header()，同值重复设置不影响。 */
if (PHP_SAPI !== 'cli' && !headers_sent()) {
	/* 隐藏 PHP 版本指纹，降低按版本针对性攻击面。 */
	@header_remove('X-Powered-By');
	header('X-Content-Type-Options: nosniff');
	header('X-Frame-Options: SAMEORIGIN');
	header('X-XSS-Protection: 0');
	header('X-Permitted-Cross-Domain-Policies: none');
	header('X-Robots-Tag: noindex, nofollow, noarchive');
	/* CSP 仍不限制内联脚本/样式——面板大量使用内联 <script>，限死会整站失效。
	   在 frame-ancestors（防点击劫持）之外补三条「即便 HTML 被注入也兜底」的指令：
	   - object-src 'none'：禁 <object>/<embed> 插件，注入的恶意插件不加载；
	   - base-uri 'self'：注入的 <base href=外站> 失效，相对 URL 不被劫持；
	   - form-action 'self'：注入的 <form action=外站> 无法把数据提交出本 origin。
	   面板全部表单均为同站提交、无 <base>/<object>/<iframe>，故不影响现有功能。 */
	header("Content-Security-Policy: frame-ancestors 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-src 'none'");
	header('Referrer-Policy: same-origin');
	header('Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=(), usb=(), magnetometer=(), gyroscope=(), accelerometer=(), interest-cohort=(), browsing-topics=(), attribution-reporting=(), join-ad-interest-group=(), run-ad-auction=(), private-state-token-issuance=(), private-state-token-redemption=()');
	header('Cross-Origin-Opener-Policy: same-origin-allow-popups');
	header('X-DNS-Prefetch-Control: off');
	header('Origin-Agent-Cluster: ?1');
	header('X-Download-Options: noopen');
	header('Cross-Origin-Resource-Policy: same-origin');
	header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
	header('Pragma: no-cache');
	header('X-Request-Id: ' . ep_request_id());

	/* 仅在 HTTPS 下发送 HSTS，避免 HTTP 部署把浏览器永久锁到不可达的 https。 */
	if (is_https()) {
		header('Strict-Transport-Security: max-age=31536000');
	}
}
@include_once SYS_ROOT . '/../config.php';
/* EP_KEY_FILE 依赖 config.php 写入的 safe_dir。原定义在 include 之前，每次请求
 * 都会报「Undefined global variable $safe_dir」，常量也会退化成相对路径。 */
define('EP_KEY_FILE', (isset($GLOBALS['safe_dir']) ? $GLOBALS['safe_dir'] : '') . '../ep_license.txt');
$__core_env['DEBUG'] = false;
/* 只加载英文基底与当前语言：get_lang() 负责把当前语言合并到英文之上。
 * 新增语言只需在 ep_locale_registry() 登记并放同名 .lng.php，无需改这里。 */
load_lng('en');
$__ep_lng_current = ep_locale();

if ($__ep_lng_current !== 'en') {
	load_lng($__ep_lng_current);
}

unset($__ep_lng_current);
__load_core('core:control');
__load_core('core:model');
__load_core('core:dao');
__load_core('core:api');
__load_core('core:tpl');
__load_core('core:container');
__load_core('core:dispatch');

?>