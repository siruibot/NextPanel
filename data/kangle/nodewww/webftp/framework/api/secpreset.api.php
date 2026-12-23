<?php
/**
 * secpreset.api.php —— 一键安全预设（默认严格防御 DDoS/CC/注入/上传/敏感路径）
 *
 * 通过现有 Kangle 访问控制链（Access）把验证过的防护规则原子地下发到站点：
 *   - 防 CC：!anticc 表挂 mark_anti_cc（严格 20 次/10 秒，均衡 50 次/10 秒）
 *            + 静态资源后缀白名单，JS 跳转挑战页，不直接误杀正常访客；
 *   - 防注入：!anti_sql 表挂 mark_param（union select / outfile / sleep 等）；
 *   - 防木马：!anti_up_inject 表挂 mark_post_file（php/phtml/jsp/asp 等后缀）；
 *   - 敏感路径：!sec_preset_deny 表按 acl_reg_path 拒绝 .git/.svn/.hg/.env
 *               与备份后缀（严格档）访问。
 *
 * 设计原则：
 *   - 幂等且非破坏：已存在的用户自定义链不覆盖；预设链使用固定唯一名称，
 *     重复应用只补缺失项，零新增写链、零引擎同步；
 *   - 失败可观测：单个表/链写入失败不抛出致命错误，返回 failed 特性与错误说明；
 *   - fail-closed：未知模式/非法站点名拒绝执行；后台按设置决定是否对新站自动套用。
 */
class SecpresetAPI extends API
{
	const MODE_STRICT = 'strict';
	const MODE_BALANCED = 'balanced';
	const MODE_OFF = 'off';

	const TABLE_BEGIN = 'BEGIN';
	const TABLE_CC = '!anticc';
	const TABLE_SQL = '!anti_sql';
	const TABLE_UPLOAD = '!anti_up_inject';
	const TABLE_DENY = '!sec_preset_deny';
	const TABLE_LIMIT = '!sec_preset_limit';
	const TABLE_EXPLOIT = '!sec_preset_exploit';
	const TABLE_META = '!sec_preset_meta';

	const CHAIN_SQL = 'secpreset_sql_v1';
	const CHAIN_UPLOAD = 'secpreset_upload_v1';
	const CHAIN_VCS = 'secpreset_vcs_v1';
	const CHAIN_ENV = 'secpreset_env_v1';
	const CHAIN_BACKUP = 'secpreset_backup_v1';
	const CHAIN_IP_RATE = 'secpreset_ip_rate_v1';
	const CHAIN_SCANNER = 'secpreset_scanner_v1';
	const CHAIN_METHOD_PREFIX = 'secpreset_method_';
	const CHAIN_CC_PATHINFO = 'secpreset_cc_pathinfo_v1';
	const CHAIN_HOST_GUARD = 'secpreset_host_guard_v1';
	const CHAIN_HOST_SYNTAX = 'secpreset_host_syntax_v1';
	const CHAIN_POISON_XORIG = 'secpreset_poison_xorig_v1';
	const CHAIN_POISON_XREWRITE = 'secpreset_poison_xrewrite_v1';
	const CHAIN_POISON_XMETHOD = 'secpreset_poison_xmethod_v1';
	const CHAIN_POISON_XMETHOD2 = 'secpreset_poison_xmethod2_v1';
	const CHAIN_POISON_XHTTPMETHOD = 'secpreset_poison_xhttpmethod_v1';
	const CHAIN_POISON_XORIGHOST = 'secpreset_poison_xorighost_v1';
	const CHAIN_POISON_XORIGURI = 'secpreset_poison_xoriguri_v1';
	const CHAIN_POISON_XFWDPROTO = 'secpreset_poison_xfwdproto_v1';
	const CHAIN_POISON_XFWDHOST = 'secpreset_poison_xfwdhost_v1';
	const CHAIN_POISON_XFWDPORT = 'secpreset_poison_xfwdport_v1';
	const CHAIN_POISON_XFWDSSCHEME = 'secpreset_poison_xfwdscheme_v1';
	const CHAIN_POISON_XFWDSSL = 'secpreset_poison_xfwdssl_v1';
	const CHAIN_POISON_XORIGPROTO = 'secpreset_poison_xorigproto_v1';
	const CHAIN_POISON_XFWDPREFIX = 'secpreset_poison_xfwdprefix_v1';
	const CHAIN_POISON_XFWDPROTOCOL = 'secpreset_poison_xfwdprotocol_v1';
	const CHAIN_POISON_FRONTENDHTTPS = 'secpreset_poison_frontendhttps_v1';
	const CHAIN_POISON_XORIGMETHOD = 'secpreset_poison_xorigmethod_v1';
	const CHAIN_POISON_XORIGSCHEME = 'secpreset_poison_xorigscheme_v1';
	const CHAIN_POISON_XORIGQUERY = 'secpreset_poison_xorigquery_v1';
	const CHAIN_POISON_XORIGPATH = 'secpreset_poison_xorigpath_v1';
	const CHAIN_POISON_XORIGDOMAIN = 'secpreset_poison_xorigdomain_v1';
	const CHAIN_POISON_XFWDUI = 'secpreset_poison_xfwdui_v1';
	const CHAIN_POISON_XENVOYORIG = 'secpreset_poison_xenvoyorig_v1';
	const CHAIN_POISON_XORIGREQURI = 'secpreset_poison_xorigrequri_v1';
	const CHAIN_POISON_XFWDMETHOD = 'secpreset_poison_xfwdmethod_v1';
	const CHAIN_POISON_XFWDCONTEXT = 'secpreset_poison_xfwdcontext_v1';
	const CHAIN_POISON_XSCRIPTNAME = 'secpreset_poison_xscriptname_v1';
	const CHAIN_POISON_XFWDPATH = 'secpreset_poison_xfwdpath_v1';
	const CHAIN_POISON_XREALIP = 'secpreset_poison_xrealip_v1';
	const CHAIN_POISON_XFWDSRV = 'secpreset_poison_xfwdsrv_v1';
	const CHAIN_POISON_XFF = 'secpreset_poison_xff_v1';
	const CHAIN_POISON_FORWARDED = 'secpreset_poison_forwarded_v1';
	const CHAIN_POISON_XFORWARDED = 'secpreset_poison_xforwarded_v1';
	const CHAIN_POISON_XCLIENTIP = 'secpreset_poison_xclientip_v1';
	const CHAIN_POISON_CLIENTIP = 'secpreset_poison_clientip_v1';
	const CHAIN_POISON_XFWDUSER = 'secpreset_poison_xfwduser_v1';
	const CHAIN_POISON_XREMOTEUSER = 'secpreset_poison_xremoteuser_v1';
	const CHAIN_POISON_XAUTHUSER = 'secpreset_poison_xauthuser_v1';
	const CHAIN_POISON_XWEBAUTH = 'secpreset_poison_xwebauth_v1';
	const CHAIN_POISON_XCLIENTCERT = 'secpreset_poison_xclientcert_v1';
	const CHAIN_POISON_XSSLCLIENT = 'secpreset_poison_xsslclient_v1';
	const CHAIN_POISON_XAUTHUSERHDR = 'secpreset_poison_xauthuserhdr_v1';
	const CHAIN_POISON_XAUTHREQUSER = 'secpreset_poison_xauthrequser_v1';
	const CHAIN_POISON_XFWDEMAIL = 'secpreset_poison_xfwdemail_v1';
	const CHAIN_POISON_XFWDPREF = 'secpreset_poison_xfwdpref_v1';
	const CHAIN_POISON_XORIGINIP = 'secpreset_poison_xoriginip_v1';
	const CHAIN_POISON_XREMOTEIP = 'secpreset_poison_xremoteip_v1';
	const CHAIN_POISON_XREMOTEADDR = 'secpreset_poison_xremoteaddr_v1';
	const CHAIN_POISON_XPROXYUSERIP = 'secpreset_poison_xproxyuserip_v1';
	const CHAIN_POISON_XORIGFWD = 'secpreset_poison_xorigfwd_v1';
	const CHAIN_POISON_PROXY = 'secpreset_poison_proxy_v1';
	const CHAIN_POISON_XHOSTHDR = 'secpreset_poison_xhosthdr_v1';
	const CHAIN_POISON_XHTTPHOSTOVERRIDE = 'secpreset_poison_xhttphostoverride_v1';
	const CHAIN_POISON_XORIGCOOKIE = 'secpreset_poison_xorigcookie_v1';
	const CHAIN_POISON_XFWDCOOKIE = 'secpreset_poison_xfwdcookie_v1';
	const CHAIN_POISON_XURLSCHEME = 'secpreset_poison_xurlscheme_v1';
	const CHAIN_POISON_XAUTHREQEMAIL = 'secpreset_poison_xauthreqemail_v1';
	const CHAIN_POISON_XAUTHREQGROUPS = 'secpreset_poison_xauthreqgroups_v1';
	const CHAIN_POISON_XFWDGROUPS = 'secpreset_poison_xfwdgroups_v1';
	const CHAIN_POISON_XFWDROLES = 'secpreset_poison_xfwdroles_v1';
	const CHAIN_POISON_XMSPRINCIPAL = 'secpreset_poison_xmsprincipal_v1';
	const CHAIN_POISON_XMSPRINCIPALID = 'secpreset_poison_xmsprincipalid_v1';
	const CHAIN_POISON_XAMZNOIDC = 'secpreset_poison_xamznoidc_v1';
	const CHAIN_POISON_XAMZNTOKEN = 'secpreset_poison_xamzntoken_v1';
	const CHAIN_POISON_XGOOGIAP = 'secpreset_poison_xgoogiap_v1';
	const CHAIN_POISON_XGOOGAUTHUSER = 'secpreset_poison_xgoogauthuser_v1';
	const CHAIN_POISON_PROXYAUTH = 'secpreset_poison_proxyauth_v1';
	const CHAIN_POISON_XSSLCLIENTCERT = 'secpreset_poison_xsslclientcert_v1';
	const CHAIN_POISON_XSSLCLIENTVERIFY = 'secpreset_poison_xsslclientverify_v1';
	const CHAIN_POISON_XSSLCLIENTDN = 'secpreset_poison_xsslclientdn_v1';
	const CHAIN_POISON_XFWDTLSCLIENTCERT = 'secpreset_poison_xfwdtlsclientcert_v1';
	const CHAIN_POISON_XCLIENTCERTHDR = 'secpreset_poison_xclientcerthdr_v1';
	const CHAIN_POISON_SSLCLIENTCERT = 'secpreset_poison_sslclientcert_v1';
	const CHAIN_POISON_SSLCLIENTDN = 'secpreset_poison_sslclientdn_v1';
	const CHAIN_POISON_XMSPRINCIPALNAME = 'secpreset_poison_xmsprincipalname_v1';
	const CHAIN_POISON_XAMZNOIDCIDENTITY = 'secpreset_poison_xamznoidcidentity_v1';
	const CHAIN_POISON_XGOOGAUTHUSERID = 'secpreset_poison_xgoogauthuserid_v1';
	const CHAIN_POISON_XAUTHREQPREF = 'secpreset_poison_xauthreqpref_v1';
	const CHAIN_POISON_XREMOTEGROUPS = 'secpreset_poison_xremotegroups_v1';
	const CHAIN_POISON_XAUTHREQROLES = 'secpreset_poison_xauthreqroles_v1';
	const CHAIN_POISON_XAUTHREQTOKEN = 'secpreset_poison_xauthreqtoken_v1';
	const CHAIN_POISON_XAUTHREQIDTOKEN = 'secpreset_poison_xauthreqidtoken_v1';
	const CHAIN_POISON_XFWDTOKEN = 'secpreset_poison_xfwdtoken_v1';
	const CHAIN_POISON_XFWDIDTOKEN = 'secpreset_poison_xfwdidtoken_v1';
	const CHAIN_POISON_XSSLCLIENTSERIAL = 'secpreset_poison_xsslclientserial_v1';
	const CHAIN_POISON_XSSLCLIENTIDN = 'secpreset_poison_xsslclientidn_v1';
	const CHAIN_POISON_XFWDCERTCHAIN = 'secpreset_poison_xfwdcertchain_v1';
	const CHAIN_POISON_XORIGEMAIL = 'secpreset_poison_xorigemail_v1';
	const CHAIN_POISON_XREMOTEEMAIL = 'secpreset_poison_xremoteemail_v1';
	const CHAIN_POISON_XSSLCLIENTFPR = 'secpreset_poison_xsslclientfpr_v1';
	const CHAIN_POISON_XSSLCLIENTCERTFPR = 'secpreset_poison_xsslclientcertfpr_v1';
	const CHAIN_POISON_XCLIENTCERTFPR = 'secpreset_poison_xclientcertfpr_v1';
	const CHAIN_POISON_XFWDCERTFPR = 'secpreset_poison_xfwdcertfpr_v1';
	const CHAIN_POISON_XSSLCLIENTSAN = 'secpreset_poison_xsslclientsan_v1';
	const CHAIN_POISON_XCLIENTCERTDN = 'secpreset_poison_xclientcertdn_v1';
	const CHAIN_POISON_REMOTEUSER = 'secpreset_poison_remoteuser_v1';
	const CHAIN_POISON_REMOTEEMAIL = 'secpreset_poison_remoteemail_v1';
	const CHAIN_POISON_REMOTEGROUPS = 'secpreset_poison_remotegroups_v1';
	const CHAIN_POISON_XAUTHREQREFRESH = 'secpreset_poison_xauthreqrefresh_v1';
	const CHAIN_POISON_XFWDREFRESH = 'secpreset_poison_xfwdrefresh_v1';
	const CHAIN_POISON_TRUECLIENTIP = 'secpreset_poison_trueclientip_v1';
	const CHAIN_POISON_CFCONNECTINGIP = 'secpreset_poison_cfconnectingip_v1';
	const CHAIN_POISON_FASTLYCLIENTIP = 'secpreset_poison_fastlyclientip_v1';
	const CHAIN_POISON_XCLUSTERCLIENTIP = 'secpreset_poison_xclusterclientip_v1';
	const CHAIN_POISON_XAZURECLIENTIP = 'secpreset_poison_xazureclientip_v1';
	const CHAIN_POISON_XARRCLIENTCERT = 'secpreset_poison_xarrclientcert_v1';
	const CHAIN_POISON_XARRCLIENTCERTCHAIN = 'secpreset_poison_xarrclientcertchain_v1';
	const CHAIN_POISON_CFACCESSEMAIL = 'secpreset_poison_cfaccessemail_v1';
	const CHAIN_POISON_CFACCESSUSERID = 'secpreset_poison_cfaccessuserid_v1';
	const CHAIN_POISON_CFACCESSJWT = 'secpreset_poison_cfaccessjwt_v1';
	const CHAIN_POISON_XAPPENGINEEMAIL = 'secpreset_poison_xappengineemail_v1';
	const CHAIN_POISON_XAPPENGINEUSERID = 'secpreset_poison_xappengineuserid_v1';
	const CHAIN_POISON_XAPPENGINECRON = 'secpreset_poison_xappenginecron_v1';
	const CHAIN_POISON_XAPPENGINEQUEUE = 'secpreset_poison_xappenginequeue_v1';
	const CHAIN_POISON_XMSPRINCIPALIDP = 'secpreset_poison_xmsprincipalidp_v1';
	const CHAIN_POISON_XMSPRINCIPALAUTHTYP = 'secpreset_poison_xmsprincipalauthtyp_v1';
	const CHAIN_POISON_XMSPRINCIPALAUTHCLASS = 'secpreset_poison_xmsprincipalauthclass_v1';
	const CHAIN_POISON_XMSPRINCIPALCLAIMS = 'secpreset_poison_xmsprincipalclaims_v1';
	const CHAIN_POISON_XENVOYEXTERNALADDR = 'secpreset_poison_xenvoyexternaladdr_v1';
	const CHAIN_POISON_CFCONNECTINGIPV6 = 'secpreset_poison_cfconnectingipv6_v1';
	const CHAIN_POISON_XCONSUMERUSERNAME = 'secpreset_poison_xconsumerusername_v1';
	const CHAIN_POISON_XCONSUMERID = 'secpreset_poison_xconsumerid_v1';
	const CHAIN_POISON_XCONSUMERCUSTOMID = 'secpreset_poison_xconsumercustomid_v1';
	const CHAIN_POISON_XCREDENTIALUSERNAME = 'secpreset_poison_xcredentialusername_v1';
	const CHAIN_POISON_XCREDENTIALIDENTIFIER = 'secpreset_poison_xcredentialidentifier_v1';
	const CHAIN_POISON_XANONYMOUSCONSUMER = 'secpreset_poison_xanonymousconsumer_v1';
	const CHAIN_POISON_XMSTOKENAADACCESS = 'secpreset_poison_xmstokenaadaccess_v1';
	const CHAIN_POISON_XMSTOKENAADID = 'secpreset_poison_xmstokenaadid_v1';
	const CHAIN_POISON_XMSTOKENAADREFRESH = 'secpreset_poison_xmstokenaadrefresh_v1';
	const CHAIN_POISON_XMSTOKENAADEXPIRES = 'secpreset_poison_xmstokenaadexpires_v1';
	const CHAIN_POISON_XVOUCHUSER = 'secpreset_poison_xvouchuser_v1';
	const CHAIN_POISON_XVOUCHEMAIL = 'secpreset_poison_xvouchemail_v1';
	const CHAIN_POISON_XVOUCHGROUPS = 'secpreset_poison_xvouchgroups_v1';
	const CHAIN_POISON_XVOUCHACCESS = 'secpreset_poison_xvouchaccess_v1';
	const CHAIN_POISON_XVOUCHID = 'secpreset_poison_xvouchid_v1';
	const CHAIN_POISON_XMSTOKENFACEBOOKACCESS = 'secpreset_poison_xmstokenfacebookaccess_v1';
	const CHAIN_POISON_XMSTOKENGOOGLEACCESS = 'secpreset_poison_xmstokengoogleaccess_v1';
	const CHAIN_POISON_XMSTOKENTWITTERACCESS = 'secpreset_poison_xmstokentwitteraccess_v1';
	const CHAIN_POISON_XMSTOKENTWITTERSECRET = 'secpreset_poison_xmstokentwittersecret_v1';
	const CHAIN_POISON_XMSTOKENMSAACCESS = 'secpreset_poison_xmstokenmsaaccess_v1';
	const CHAIN_POISON_XMSTOKENMSAREFRESH = 'secpreset_poison_xmstokenmsarefresh_v1';
	const CHAIN_POISON_XAUTHENTIKUSERNAME = 'secpreset_poison_xauthentikusername_v1';
	const CHAIN_POISON_XAUTHENTIKEMAIL = 'secpreset_poison_xauthentikemail_v1';
	const CHAIN_POISON_XAUTHENTIKGROUPS = 'secpreset_poison_xauthentikgroups_v1';
	const CHAIN_POISON_XAUTHENTIKUID = 'secpreset_poison_xauthentikuid_v1';
	const CHAIN_POISON_XAUTHENTIKJWT = 'secpreset_poison_xauthentikjwt_v1';
	const CHAIN_POISON_XAUTHENTIKNAME = 'secpreset_poison_xauthentikname_v1';
	const CHAIN_POISON_XPOMERIUMEMAIL = 'secpreset_poison_xpomeriumemail_v1';
	const CHAIN_POISON_XPOMERIUMGROUPS = 'secpreset_poison_xpomeriumgroups_v1';
	const CHAIN_POISON_XPOMERIUMID = 'secpreset_poison_xpomeriumid_v1';
	const CHAIN_POISON_XPOMERIUMJWT = 'secpreset_poison_xpomeriumjwt_v1';
	/* 内部重定向/路径重写头：nginx X-Accel-Redirect、Apache mod_xsendfile X-Sendfile
	 * 会让前端服务器把响应体换成内部文件或触发任意跳转，直连客户端伪造即可读取
	 * 内部受保护路径（如 .php 源码、备份文件）。X-Lighttpd-Scheme 可伪造协议。 */
	const CHAIN_POISON_XACCELREDIRECT = 'secpreset_poison_xaccelredirect_v1';
	const CHAIN_POISON_XSENDFILE = 'secpreset_poison_xsendfile_v1';
	const CHAIN_POISON_XLIGHTTPDSCHEME = 'secpreset_poison_xlighttpdscheme_v1';
	/* 其余代理/平台转发客户端 IP 与协议头：与已拦截的 X-Forwarded-For 系列同类，
	 * 应用按这些头取客户端地址或协议即可被伪造绕过限流与安全判断。 */
	const CHAIN_POISON_XVERCELFORWARDED = 'secpreset_poison_xvercelforwarded_v1';
	const CHAIN_POISON_XVERCELPROXIED = 'secpreset_poison_xvercelproxied_v1';
	const CHAIN_POISON_XFWDFORORIGINAL = 'secpreset_poison_xfwdfororiginal_v1';
	const CHAIN_POISON_XFWDPROXY = 'secpreset_poison_xfwdproxy_v1';
	const CHAIN_POISON_XFWDBY = 'secpreset_poison_xfwdby_v1';
	const CHAIN_POISON_XFWDIP = 'secpreset_poison_xfwdip_v1';
	const CHAIN_POISON_XFWDSCRIPTNAME = 'secpreset_poison_xfwdscriptname_v1';
	const CHAIN_POISON_XFWDSERVERNAME = 'secpreset_poison_xfwdservername_v1';
	const CHAIN_POISON_XISTIOATTRS = 'secpreset_poison_xistioattrs_v1';
	const CHAIN_PARAM_COUNT = 'secpreset_param_count_v1';
	const CHAIN_PARAM_NAME = 'secpreset_sql_name_v1';
	const CHAIN_SQL_COOKIE = 'secpreset_sql_cookie_v1';
	const CHAIN_SQL_REFERER = 'secpreset_sql_referer_v1';
	const CHAIN_SQL_UA = 'secpreset_sql_ua_v1';
	const CHAIN_SQL_XFF = 'secpreset_sql_xff_v1';
	const CHAIN_SQL_PATH = 'secpreset_sql_path_v1';
	const CHAIN_REQ_COOKIE_NOCACHE = 'secpreset_req_cookie_nocache_v1';
	const CHAIN_REQ_AUTH_NOCACHE = 'secpreset_req_auth_nocache_v1';
	const CHAIN_CACHE_GUARD = 'secpreset_resp_nocache_v1';
	const CHAIN_PATH_GUARD = 'secpreset_path_guard_v1';
	const CHAIN_EXPOSE_GUARD = 'secpreset_expose_guard_v1';
	const CHAIN_EXPLOIT_PARAM = 'secpreset_exploit_param_v1';
	const CHAIN_EXPLOIT_NAME = 'secpreset_exploit_name_v1';
	const CHAIN_EXPLOIT_PATH = 'secpreset_exploit_path_v1';
	const CHAIN_EXPLOIT_COOKIE = 'secpreset_exploit_cookie_v1';
	const CHAIN_EXPLOIT_REFERER = 'secpreset_exploit_referer_v1';
	const CHAIN_EXPLOIT_UA = 'secpreset_exploit_ua_v1';
	const CHAIN_EXPLOIT_XFF = 'secpreset_exploit_xff_v1';
	const CHAIN_RESP_HSTS = 'secpreset_resp_hsts_v1';
	const CHAIN_RESP_HARDENING = 'secpreset_resp_hardening_v1';
	const CHAIN_HTTPS_REDIRECT = 'secpreset_https_redirect_v1';
	const META_STRICT = 'secpreset_mode_strict_v1';
	const META_BALANCED = 'secpreset_mode_balanced_v1';
	/* 版本号固定为 V1 不再随迭代递增；规则升级通过 rulesFingerprint() 识别。 */
	const META_VERSION = 'secpreset_version_v1';

	const STATIC_EXTS = 'css|js|jpg|jpeg|png|gif|ico|svg|webp|avif|bmp|woff|woff2|ttf|otf|eot|map|webm|mp4|mp3|ogg|wav';

	/**
	 * 规则内容指纹：版本号固定 V1，用当前预设实现文件摘要识别规则变化，
	 * 以便旧站在无需变更版本号的情况下通过 editChain 自动刷新。
	 */
	public function rulesFingerprint()
	{
		static $cached = null;

		if ($cached !== null) {
			return $cached;
		}

		$raw = @file_get_contents(__FILE__);
		if (!is_string($raw)) {
			$raw = self::META_VERSION . ':' . serialize($this->presets());
		}
		$cached = substr(sha1($raw), 0, 16);
		return $cached;
	}

	public function rulesMetaName()
	{
		return 'secpreset_rules_' . $this->rulesFingerprint();
	}

	/**
	 * 预设档位定义（strict 为默认严格档）。
	 *
	 * @return array
	 */
	public function presets()
	{
		return array(
			self::MODE_STRICT => array(
				'label' => '严格防御',
				'cc' => array('request' => 20, 'second' => 10, 'mode' => 'redirect'),
				'sql' => true,
				'upload' => array(
					'php', 'phtml', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phar',
					'pht', 'phtm', 'phps', 'jsp', 'jspx', 'jspf', 'asp', 'aspx', 'cer', 'asa', 'cdx',
					'shtml', 'shtm', 'cgi', 'sh', 'bash', 'pl', 'py', 'exe', 'bat', 'cmd', 'ps1', 'war',
					'cfm', 'cfc', 'ashx', 'asmx', 'jspa', 'jsw', 'jsv', 'svc', 'axd',
				),
				'sensitive' => array('vcs', 'env', 'backup'),
				'ip_rate' => array('request' => 600, 'second' => 10),
				'param_guard' => array('max_count' => 128),
				'block_methods' => array('TRACE', 'TRACK', 'CONNECT', 'PROPFIND', 'PROPPATCH', 'MKCOL', 'LOCK', 'UNLOCK', 'COPY', 'MOVE', 'MKACTIVITY', 'CHECKOUT', 'MERGE', 'REPORT', 'SEARCH', 'ACL', 'PURGE', 'BAN'),
				'scanners' => 'sqlmap|nikto|nmap|masscan|acunetix|nessus|openvas|wpscan|dirbuster|gobuster|zgrab|whatweb|nuclei|jaeles|feroxbuster|ffuf|w3af|skipfish|joomscan|droopescan|dalfox|arjun|xray|burp|zaproxy|netsparker|appscan|dirsearch|wfuzz|subfinder|amass|shodan|censys|zoomeye|httrack|katana|httpx|naabu|dnsx|gau|waybackurls|assetfinder|shuffledns|theharvester|metasploit|dirb|fierce|sublist3r|dnsrecon|dnsenum|httprobe|hakrawler|gospider|kiterunner|commix|xsstrike|wafw00f|paramspider|fscan|afrog|goby|yakit|vulmap|rustscan',
			),
			self::MODE_BALANCED => array(
				'label' => '均衡防护',
				'cc' => array('request' => 50, 'second' => 10, 'mode' => 'redirect'),
				'sql' => true,
				'upload' => array('php', 'phtml', 'phar', 'pht', 'phtm', 'phps', 'jsp', 'jspx', 'jspf', 'asp', 'aspx', 'shtml', 'cgi', 'sh', 'cfm', 'ashx', 'asmx'),
				'sensitive' => array('vcs', 'env'),
				'ip_rate' => array('request' => 1200, 'second' => 10),
				'param_guard' => array('max_count' => 256),
				'block_methods' => array('TRACE', 'TRACK', 'CONNECT', 'PROPFIND', 'PROPPATCH', 'MKCOL', 'LOCK', 'UNLOCK', 'COPY', 'MOVE', 'MKACTIVITY', 'CHECKOUT', 'MERGE', 'REPORT', 'SEARCH', 'ACL', 'PURGE', 'BAN'),
				'scanners' => 'sqlmap|nikto|nmap|masscan|acunetix|nessus|openvas|wpscan|dirbuster|gobuster|zgrab|whatweb|nuclei|jaeles|feroxbuster|ffuf|w3af|skipfish|joomscan|droopescan|dalfox|arjun|xray|burp|zaproxy|netsparker|appscan|dirsearch|wfuzz|subfinder|amass|shodan|censys|zoomeye|httrack|katana|httpx|naabu|dnsx|gau|waybackurls|assetfinder|shuffledns|theharvester|metasploit|dirb|fierce|sublist3r|dnsrecon|dnsenum|httprobe|hakrawler|gospider|kiterunner|commix|xsstrike|wafw00f|paramspider|fscan|afrog|goby|yakit|vulmap|rustscan',
			),
		);
	}

	/**
	 * 防 CC 挑战页（与 anticc.ctl.php redirect 模式同款）。
	 * 刻意不含 ]]>，可安全经过 Access 的 CDATA 终止符检查。
	 */
	public function challengeHtml()
	{
		return "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nX-Content-Type-Options: nosniff\r\nX-Frame-Options: SAMEORIGIN\r\nReferrer-Policy: no-referrer\r\nX-Robots-Tag: noindex, nofollow\r\nX-Permitted-Cross-Domain-Policies: none\r\nPermissions-Policy: geolocation=(), microphone=(), camera=(), payment=(), usb=(), magnetometer=(), gyroscope=(), accelerometer=(), interest-cohort=(), browsing-topics=(), attribution-reporting=(), join-ad-interest-group=(), run-ad-auction=(), private-state-token-issuance=(), private-state-token-redemption=()\r\nCross-Origin-Opener-Policy: same-origin-allow-popups\r\nCross-Origin-Resource-Policy: same-origin\r\nX-DNS-Prefetch-Control: off\r\nOrigin-Agent-Cluster: ?1\r\nX-Download-Options: noopen\r\nContent-Security-Policy: default-src 'none'; script-src 'unsafe-inline'; frame-ancestors 'self'; base-uri 'none'; object-src 'none'; frame-src 'none'; form-action 'none'\r\nConnection: keep-alive\r\nCache-Control: no-cache,no-store\r\n\r\n<html id='anticc_redirect'><body><script language='javascript'>{{revert:cbk_var}};cbk_defender_{{session_key}}=cbk_var;cbk_var='';window.location=cbk_defender_{{session_key}};</script></body></html>";
	}

	/**
	 * SQL 注入参数正则（由 mark_param 对 GET/POST 参数值匹配）。
	 * 属性值不含引号/尖括号/&/]]>，可安全经 Access 写入 XML。
	 */
	public function sqlPattern()
	{
		static $cached = null;

		if ($cached !== null) {
			return $cached;
		}

		$sep = '(?:[[:space:]]|/\*[^*]{0,64}\*/)';
		$alts = array(
			'union([[:space:]]+(?:all|distinct))?[[:space:]]+select',
			'select[[:space:]].{0,120}[[:space:]]+from[[:space:]]',
			'insert[[:space:]]+into',
			'update[[:space:]].{0,80}[[:space:]]+set[[:space:]]',
			'delete[[:space:]]+from',
			'drop[[:space:]]+table',
			'alter[[:space:]]+table',
			'truncate[[:space:]]+table',
			'information_schema',
			'load_file[[:space:]]*\(',
			'into[[:space:]]+outfile',
			'sleep[[:space:]]*\([0-9]',
			'benchmark[[:space:]]*\(',
			'xp_cmdshell',
			'waitfor[[:space:]]+delay',
			'pg_sleep[[:space:]]*\(',
			'floor[[:space:]]*\([[:space:]]*rand[[:space:]]*\(',
			'exp[[:space:]]*\([[:space:]]*\x7e',
			'gtid_subset[[:space:]]*\(',
			'pg_terminate_backend[[:space:]]*\(',
			'extractvalue[[:space:]]*\(',
			'updatexml[[:space:]]*\(',
			'(or|and)[[:space:]]+[0-9]+[[:space:]]*=[[:space:]]*[0-9]+',
			'(or|and)[[:space:]]+[\x27\x22]?[0-9]+[\x27\x22]?[[:space:]]*=[[:space:]]*[\x27\x22]?[0-9]+',
			'(or|and)[[:space:]]+[\x27\x22][^\x27\x22]{1,20}[\x27\x22][[:space:]]*=[[:space:]]*[\x27\x22]',
			'order[[:space:]]+by[[:space:]]+[0-9]+',
			'group[[:space:]]+by[[:space:]]+[0-9]+',
			'into[[:space:]]+dumpfile',
			'load[[:space:]]+data[[:space:]]+local',
			'@@version',
			'procedure[[:space:]]+analyse',
			'utl_http',
			'dbms_pipe',
			'sys_eval',
			'group_concat[[:space:]]*\(',
			'@@datadir',
			'@@hostname',
			'@@basedir',
			'@@(?:sql_mode|version_compile_os|tmpdir|port)',
			'pg_catalog',
			'sys\.dm_[a-z_]+',
			'sqlite_master',
			'pragma[[:space:]]+table_info',
			'pg_read_file[[:space:]]*\(',
			'pg_(?:read_binary_file|ls_dir|stat_file|execute_server_program)[[:space:]]*\(',
			'load_extension[[:space:]]*\(',
			'xp_reg(?:read|write)',
			'sp_addextendedproc',
			'dbms_java',
			'utl_smtp',
			'lo_import[[:space:]]*\(',
			'dbms_lock',
			'openrowset',
			'if[[:space:]]*\([[:space:]]*[0-9]+[[:space:]]*=[[:space:]]*[0-9]+',
			'case[[:space:]]+when[[:space:]].{0,80}[[:space:]]+then',
			'(or|and)[[:space:]]+0x[0-9a-f]+[[:space:]]*=[[:space:]]*0x[0-9a-f]+',
			'copy[[:space:]].{0,80}[[:space:]]+(?:from|to)[[:space:]]+program',
			'dblink[[:space:]]*\(',
			'dblink_[a-z]+[[:space:]]*\(',
			'opendatasource',
			'openquery[[:space:]]*\(',
			'sp_executesql',
			'(?:sysobjects|all_tables|dba_users)',
			'(?:mysql\.user|pg_shadow|pg_authid)',
			'xp_dirtree',
			'sp_oacreate',
			'utl_file',
			'utl_inaddr',
			'union' . $sep . '+(?:all|distinct)?' . $sep . '*select',
			'select' . $sep . '.{0,120}' . $sep . 'from' . $sep,
			'insert' . $sep . '+into',
			'update' . $sep . '.{0,80}' . $sep . 'set' . $sep,
			'delete' . $sep . '+from',
			'drop' . $sep . '+table',
			'order' . $sep . '+by' . $sep . '+[0-9]+',
			'sleep' . $sep . '*\([0-9]',
			'pg_sleep' . $sep . '*\(',
			'benchmark' . $sep . '*\(',
			'(or|and)' . $sep . '+[0-9]+' . $sep . '*=' . $sep . '*[0-9]+',
			'into' . $sep . '+outfile',
			'into' . $sep . '+dumpfile',
			'load' . $sep . '+data' . $sep . '+local',
			'group' . $sep . '+by' . $sep . '+[0-9]+',
			'waitfor' . $sep . '+delay',
			'waitfor[[:space:]]+time',
			'extractvalue' . $sep . '*\(',
			'updatexml' . $sep . '*\(',
			'/\*![0-9]{0,5}[[:space:]]*(?:union|select|from|where|or|and|sleep|benchmark)',
		);

		$cached = '.*(' . implode('|', $alts) . ').*';
		return $cached;
	}

	/**
	 * 漏洞利用/污染载荷正则（JNDI/Log4Shell 混淆、PHP/数据封装器、
	 * 命令注入、敏感文件读取等）。
	 *
	 * 与 SQL 正则同口径：属性值不含引号/尖括号/&/]]>，可安全经 Access
	 * 写入 XML，并对 GET/POST 参数值/参数名/部分切片/常见请求头统一匹配。
	 */
	public function exploitPattern()
	{
		static $cached = null;

		if ($cached !== null) {
			return $cached;
		}

		$alts = array(
			'\$\{[^}]{0,120}(?:jndi|lower:j|upper:j|env:|sys:|date:|ctx:|main:|marker:|java:|docker:|kubernetes:|spring:|log4j:)',
			'\$\{[^}]{0,120}(?:script:|url:|dns:|file:)',
			'\$\{jndi',
			'jndi:(?:ldap|ldaps|rmi|iiop|dns):',
			'php://(?:filter|input|expect|fd)',
			/* PHP-CGI 查询串参数注入（CVE-2012-1823 / CVE-2024-4577 变体）：
			 * `?-d+allow_url_include=1+-d+auto_prepend_file=php://input`
			 * 及软连字符 %AD 伪装 `%ADd+...` 形式，直接改写 PHP 运行配置。 */
			'(?:allow_url_include|auto_prepend_file|auto_append_file)[[:space:]]*(?:=|%3d|%3D)',
			'(?:^|[?\x26])(?:-[dD]|%2[dD][dD]?|%[aA][dD][dD]?)[+[:space:]]*(?:allow_url_include|auto_prepend_file|auto_append_file|include_path|open_basedir|disable_functions)',
			'(?:expect|phar|zip|data)://[^/]',
			'(?:glob|compress\.zlib|zlib|ogg|rar)://',
			'(?:^|/)etc/(?:passwd|shadow|hosts|group|sudoers|crontab|ld\.so\.preload|resolv\.conf|hostname)',
			'(?:^|/)etc/ssh/ssh_host_(?:rsa|ecdsa|ed25519)_key',
			'(?:^|/)etc/ssl/private/',
			'(?:^|/)etc/ssh/sshd_config',
			'(?:^|/)etc/(?:nginx/nginx\.conf|apache2/apache2\.conf|httpd/conf/httpd\.conf|mysql/debian\.cnf|redis/redis\.conf|postgresql/(?:[^/]{1,32}/){0,3}pg_hba\.conf)',
			'(?:^|/)etc/(?:gshadow|passwd-|shadow-)',
			'(?:^|/)etc/(?:docker/daemon\.json|containerd/config\.toml)',
			'(?:^|/)etc/cron\.(?:d|daily|hourly|weekly|monthly)/',
			'(?:^|/)var/log/(?:nginx|apache2|httpd)/(?:access|error)\.log',
			'(?:^|/)var/log/(?:auth\.log|secure|syslog)',
			'\.ssh/config',
			'(?:^|/)etc/kubernetes/(?:admin\.conf|kubelet\.conf|pki)',
			'(?:^|/)run/secrets/',
			'\.(?:bash|zsh|mysql|psql|python)_history',
			'win\.ini',
			'WEB-INF/web\.xml',
			'META-INF/context\.xml',
			'(?:^|/)\.ssh/id_rsa',
			'(?:^|/)\.ssh/id_(?:dsa|ecdsa|ed25519)',
			'\.ssh/authorized_keys',
			'(?:^|/)\.aws/credentials',
			'(?:^|/)\.aws/config',
			'(?:^|/)\.kube/config',
			'(?:^|/)\.docker/config\.json',
			'(?:^|/)\.git/config',
			'kubernetes\.default\.svc',
			'H4sIA',
			'class\.module\.classLoader',
			'\$\{pageContext\.',
			'\$\$BCEL\$\$',
			'%\{#',
			'#_memberAccess',
			'\(\)[[:space:]]*\{[[:space:]]*:[[:space:]]*;',
			'169\.254\.169\.254',
			'(?:https?|ftp)://(?:localhost|127\.0\.0\.1|0\.0\.0\.0|\[::1\])',
			'100\.100\.100\.200',
			'metadata\.google\.internal',
			'metadata\.azure\.internal',
			'(?:;|\|\|?)[[:space:]]*(?:wget|curl|nc|netcat|bash|sh|powershell|cmd|python|perl)[[:space:]]',
			'\$\((?:id|whoami|uname|hostname|cat|ls|pwd|wget|curl|nc|bash|sh)\b',
			'`[[:space:]]*(?:id|whoami|uname|cat|ls|pwd|wget|curl|nc|bash|sh)\b',
			'\$\{IFS\}',
			'ENTITY[[:space:]]+[a-z0-9%]+[[:space:]]+SYSTEM[[:space:]]+[^a-z]{0,4}(?:file|expect|php)://',
			'SYSTEM[[:space:]]+[^a-z]{0,4}(?:file|expect|php)://',
			'SYSTEM[[:space:]]+[^a-z]{0,4}https?://',
			'rO0AB',
			'O:[0-9]+:.{0,2}\x22[^\x22]{1,80}.{0,2}\x22:[0-9]+:\{',
			'C:[0-9]+:.{0,2}\x22[^\x22]{1,80}.{0,2}\x22:[0-9]+:\{',
			'(?:iex|invoke-expression)[[:space:]]*\(',
			'\$\{[0-9]+[*+][0-9]+\}',
			'\$\{T[[:space:]]*\(',
			'#\s*\([^)]{0,40}(?:exec|getRuntime|class|forName)',
			'(?:#|\*)\{[^}]{0,160}(?:T[[:space:]]*\(|java\.lang\.|@java\.lang\.)',
			'(?:#|\*)\{[0-9]+[*+][0-9]+\}',
			'[aA][cC][eE][dD]0005',
			'\{\{[[:space:]]*[0-9]+[[:space:]]*[*+][[:space:]]*[0-9]+[[:space:]]*\}\}',
			'\x3c%=[[:space:]]*[0-9]+[[:space:]]*[*+][[:space:]]*[0-9]+',
			'secrets/kubernetes\.io/serviceaccount',
			'(?:^|/)\.config/gcloud/(?:credentials|application_default_credentials\.json)',
			'(?:^|/)\.config/(?:gh|rclone|filezilla)/',
			'(?:^|/)\.azure/(?:accessTokens\.json|accounts)',
			'metadata\.tencentyun\.com',
			'proc/sysrq-trigger',
			'@java\.lang\.[A-Za-z]+@',
			'(?:gopher|dict)://',
			'(?:tftp|netdoc|telnet)://',
			'jar:(?:https?|file):',
			'\x3c#(?:assign|include|import|list|map|macro|nested)',
			'\x3c%(?:[=!@-]|[[:space:]]|[A-Za-z_$])',
			'\$\{[^}]{0,120}(?:lower:[a-z]|upper:[a-z]|::-j)',
			'(?:ldap|ldaps|rmi|iiop|dns|nis)://',
			'corbaname:',
			'(?:powershell|pwsh)[[:space:]]+-(?:e|ec|enc|encodedcommand)[[:space:]]+[[:alnum:]+/=]{16,}',
			'(?:powershell|pwsh)(?:[[:space:]]+[a-z0-9-]{1,32}){0,8}[[:space:]]+-(?:e|ec|enc|encodedcommand)[[:space:]]+[[:alnum:]+/=]{16,}',
			'(?:certutil[[:space:]]+-(?:urlcache|decode|decodehex)|bitsadmin[[:space:]]+/transfer)',
			'freemarker\.template\.utility|\$class\.inspect\(',
			'!!(?:javax|java)\.',
			'(?:Runtime\.getRuntime\(\)\.exec|new[[:space:]]+java\.lang\.ProcessBuilder)',
			'AAEAAAD/////',
			'(?:TemplatesImpl|JdbcRowSetImpl)',
			'(?:JRMPClient|JRMPListener)',
			'ScriptEngineManager',
			'(?:BeanComparator|LazyMap|ChainedTransformer|InvokerTransformer)',
			'(?:AnnotationInvocationHandler|TiedMapEntry|MethodClosure)',
			'(?:ConvertedClosure|SerializableTypeWrapper)',
			'(?:BadAttributeValueExpException|SignedObject|ToStringBean|EqualsBean|PoolBackedDataSource|WrapperConnectionPoolDataSource|JtaTransactionManager|UnicastRemoteObject|PropertysetItem|TypedValue|XThis)',
			'(?:TypeConfuseDelegate|ObjectStateFormatter|TextFormattingRunProperties)',
			'\x3cdynamic-proxy\x3e|\x3cjava\.util\.PriorityQueue[^\x3e]{0,80}\x3e',
			'(?:__proto__|constructor[^a-z0-9]{0,4}prototype)',
			'preg_replace[[:space:]]*\([^)]{0,120}\x2fe[^)]{0,40}\)',
			'@type[^a-z0-9]{0,6}(?:java\.|com\.sun\.|org\.apache\.)',
			'proc/1/(?:environ|cmdline|root|fd)',
			'proc/self/(?:mountinfo|cgroup)',
			'proc/self/cwd',
			'proc/net/(?:arp|route|tcp|udp|if_inet6)',
			'proc/(?:kallsyms|modules|keys|kcore)',
			'windows/system32/config/(?:sam|system|security)',
			'windows/system32/drivers/etc/hosts',
			'proc/version',
			'sys/fs/cgroup',
			'docker\.sock',
			'containerd\.sock',
			'crio\.sock',
			'fd00:ec2::254',
			'cmd(?:\.exe)?[[:space:]]+/[ck][[:space:]]',
			'(?:eval|assert|system|passthru|shell_exec|popen|proc_open)[[:space:]]*\([^)]{0,120}\$_(?:GET|POST|REQUEST|COOKIE|SERVER)',
			'create_function[[:space:]]*\(',
			'(?:include|include_once|require|require_once)[[:space:]]*\(?[[:space:]]*\$_(?:GET|POST|REQUEST|COOKIE|SERVER)',
			'(?:call_user_func|call_user_func_array)[[:space:]]*\([^)]{0,120}\$_(?:GET|POST|REQUEST|COOKIE|SERVER)',
			'(?:base64_decode|gzinflate|gzuncompress|str_rot13)[[:space:]]*\([^)]{0,80}\$_(?:GET|POST|REQUEST|COOKIE)',
			'(?:unserialize)[[:space:]]*\([^)]{0,120}\$_(?:GET|POST|REQUEST|COOKIE)',
			'(?:eval|assert)[[:space:]]*\([[:space:]]*(?:base64_decode|gzinflate|gzuncompress|str_rot13)[[:space:]]*\(',
			'(?:file_put_contents|fwrite|fputs)[[:space:]]*\([^)]{0,100}\$_(?:GET|POST|REQUEST|COOKIE)',
			'(?:lua|luajit)[[:space:]]+-e[[:space:]]+',
			'__\$\{[^}]{0,160}\}',
			'mb_ereg_replace[[:space:]]*\([^)]{0,120}\x2fe',
			'\$\{[A-Za-z_][A-Za-z0-9_]*:[0-9]+:[0-9]+\}',
			'%80%0[45]%95',
			'\.(?:php[0-9]?|phtml|phtm|pht|phps|phar|jsp|jspx|jspf|asp|aspx|cer|asa|cfm|cfc|cgi|pl|py|sh)(?:\x00|%00)',
			'(?:^|/)(?:ba|z|k|da)?sh[[:space:]]+-c[[:space:]]',
			'(?:^|/)(?:ba|z|k|da)?sh[[:space:]]+-i[[:space:]]',
			'(?:nc|netcat|ncat)[[:space:]]+(?:-[a-z]{1,6}[[:space:]]+){0,3}-e[[:space:]]',
			'(?:curl|wget)[^|]{0,120}\|[[:space:]]*(?:ba|z|k)?sh\b',
			'socat[[:space:]][^;|]{0,120}(?:exec:|system:|tcp:)',
			'mkfifo[[:space:]]+(?:/tmp|/dev/shm)/',
			'(?:php|python|perl|ruby|node)[[:space:]]+-(?:r|c|e)[[:space:]]+',
			'os\.system[[:space:]]*\(',
			'subprocess\.(?:Popen|call|run|check_output)[[:space:]]*\(',
			'child_process\.(?:exec|execSync|spawn|fork)',
			'require[^a-z0-9]{0,4}child_process',
			'(?:mshta|rundll32|regsvr32|wscript|cscript|installutil|msiexec|forfiles)(?:\.exe)?[[:space:]]+',
			'wmic[[:space:]]+process[[:space:]]+call[[:space:]]+create',
			'%0[da](?:set-cookie|location|content-type|refresh):',
			'(?:powershell|pwsh)(?:[[:space:]]+[a-z0-9-]{1,32}){0,8}[[:space:]]+-(?:c|command)[[:space:]]+',
			'(?:powershell|pwsh)[^|;]{0,120}-w(?:indowstyle)?[[:space:]]+hidden',
			'\{\{[^}]{0,80}__class__',
			'file:///(?:etc|proc|var|home|root|www)',
			'file://localhost/(?:etc|proc|var|home|root|www)',
			'file://(?:etc|proc|var|home|root|www)',
			'(?:;|\|\|?)[[:space:]]*(?:id|whoami|uname|hostname|cat|ls|pwd)(?:[[:space:];|]|$)',
			'(?:base64[[:space:]]+(?:-d|--decode)|xxd[[:space:]]+-r)[^|]{0,40}\|',
			'/dev/(?:tcp|udp)/',
			'169\.254\.170\.2',
			'boot\.ini',
			'proc/self/(?:environ|cmdline|fd|maps|root|status)',
			'%0d%0a',
			'\$where[^a-z0-9]{0,4}:',
			'\$function[^a-z0-9]{0,4}:',
		);

		$cached = '.*(' . implode('|', $alts) . ').*';
		return $cached;
	}

	private function validVhost($vhost)
	{
		if (!is_string($vhost)) {
			return false;
		}

		$vhost = trim($vhost);

		if ($vhost === '' || strlen($vhost) > 100 || strpos($vhost, '..') !== false
			|| strpos($vhost, '/') !== false || strpos($vhost, '\\') !== false
			|| strpos($vhost, "\0") !== false) {
			return false;
		}

		return preg_match('/^[A-Za-z0-9_@.\-]+$/', $vhost) === 1;
	}

	private function failResult($vhost, $mode, $error)
	{
		return array(
			'ok' => false,
			'changed' => false,
			'vhost' => is_scalar($vhost) ? strval($vhost) : '',
			'mode' => is_scalar($mode) ? strval($mode) : '',
			'features' => array(),
			'errors' => array($error),
		);
	}

	private function ensureTable($access, &$tableMap, $table, &$errors)
	{
		if (isset($tableMap[$table])) {
			return true;
		}

		if (!$access->addTable($table)) {
			$errors[] = '创建访问表失败: ' . $table;
			return false;
		}

		$tableMap[$table] = true;
		return true;
	}

	/**
	 * 挂载某表到 BEGIN，返回状态：
	 *   'exists' 已挂载；'added' 本次新增；false 失败（已写入 errors）。
	 */
	private function ensureMount($access, $table, &$errors)
	{
		if ($access->findChain(self::TABLE_BEGIN, $table)) {
			return 'exists';
		}

		$ok = $access->addChain(self::TABLE_BEGIN, array(
			'action' => 'table:' . $table,
			'name' => $table,
		));

		if (!$ok) {
			$errors[] = '挂载访问表失败: ' . $table;
			return false;
		}

		return 'added';
	}

	private function applyFeatureState(&$res, $feature, $state)
	{
		$res['features'][$feature] = $state;

		if ($state === 'applied') {
			$res['changed'] = true;
		}
		else if ($state === 'failed') {
			$res['ok'] = false;
		}
	}

	/**
	 * 读取当前站点由预设写入的模式标记。
	 *
	 * 标记链放在独立的 !sec_preset_meta 表（不挂 BEGIN，不参与请求匹配），
	 * 仅用于识别预设档位切换（balanced→strict / strict→balanced），
	 * 以便原子更新预设管理的链阈值而不是误以为「链已存在」而跳过。
	 *
	 * @return string strict|balanced|conflict|''（无标记）
	 */
	private function currentPresetMarker($access, $tableMap)
	{
		if (!isset($tableMap[self::TABLE_META])) {
			return '';
		}

		$strict = $access->findChain(self::TABLE_META, self::META_STRICT);
		$balanced = $access->findChain(self::TABLE_META, self::META_BALANCED);

		if ($strict && !$balanced) {
			return self::MODE_STRICT;
		}

		if ($balanced && !$strict) {
			return self::MODE_BALANCED;
		}

		if ($strict && $balanced) {
			return 'conflict';
		}

		return '';
	}

	/**
	 * 全部功能成功后写入/切换模式标记并清理旧标记。
	 */
	private function updateModeMarker($access, &$tableMap, $mode, &$res)
	{
		$errors = array();

		if (!$this->ensureTable($access, $tableMap, self::TABLE_META, $errors)) {
			$res['errors'] = array_merge($res['errors'], $errors);
			$res['ok'] = false;
			return;
		}

		$target = $mode === self::MODE_STRICT ? self::META_STRICT : self::META_BALANCED;
		$other = $mode === self::MODE_STRICT ? self::META_BALANCED : self::META_STRICT;

		if (!$access->findChain(self::TABLE_META, $target)) {
			if ($access->addChain(self::TABLE_META, array(
				'action' => 'continue',
				'name' => $target,
			))) {
				$res['changed'] = true;
			}
			else {
				$errors[] = '记录预设模式标记失败';
			}
		}

		if (empty($errors) && $access->findChain(self::TABLE_META, $other)) {
			if ($access->delChainByName(self::TABLE_META, $other)) {
				$res['changed'] = true;
			}
			else {
				$errors[] = '清理旧预设模式标记失败';
			}
		}

		if (empty($errors) && !$access->findChain(self::TABLE_META, self::META_VERSION)) {
			if ($access->addChain(self::TABLE_META, array(
				'action' => 'continue',
				'name' => self::META_VERSION,
			))) {
				$res['changed'] = true;
			}
			else {
				$errors[] = '记录预设版本标记失败';
			}
		}

		$rulesName = $this->rulesMetaName();
		if (empty($errors) && !$access->findChain(self::TABLE_META, $rulesName)) {
			if ($access->addChain(self::TABLE_META, array(
				'action' => 'continue',
				'name' => $rulesName,
			))) {
				$res['changed'] = true;
			}
			else {
				$errors[] = '记录预设规则指纹失败';
			}
		}

		if (!empty($errors)) {
			$res['errors'] = array_merge($res['errors'], $errors);
			$res['ok'] = false;
		}
	}

	/**
	 * 依据站点已绑定域名生成 Host 白名单正则（防 Host 头缓存污染）。
	 *
	 * 无域名、通配 '*' 或超大规模域名列表返回空串（跳过 Host 限制，
	 * 避免误封）；普通域名与 *.example.com 泛域名转为精确/子域正则，
	 * 允许带 :port 后缀，大小写不敏感由链模型 nc=1 控制。
	 */
	private function hostAllowPattern($vhost, &$error = null)
	{
		$error = '读取绑定域名失败，保留原有防护';
		if (!function_exists('daocall')) {
			return '';
		}

		$rows = daocall('vhostinfo', 'getInfo', array($vhost, 0));

		// 查询失败不能按解绑全部域名处理，否则会删除仍有效的防护链。
		if (!is_array($rows)) {
			return false;
		}

		$alts = array();
		$seen = array();

		foreach ($rows as $row) {
			if (!is_array($row) || !isset($row['name']) || !is_string($row['name']) || trim($row['name']) === '') {
				$error = '绑定域名记录不完整，保留原有防护';
				return false;
			}

			if (isset($row['type']) && intval($row['type']) !== 0) {
				continue;
			}

			$name = strtolower(trim(strval($row['name'])));

			if ($name === '' || $name === '*' || $name === '*.' || strlen($name) > 253) {
				/* 泛域名站点本身正确配置了 Host 白名单也应防止劫持；『通配 Host 放行全部』
				 * 反而会让任意 Host 命中缓存键导致污染/投毒。* 与 *.仅代表站点未绑定
				 * 固定域名，若同行存在明确域名仍按明确域名生成白名单；若全部为泛配置
				 * 则返回空走 Host 语法兜底链。 */
				continue;
			}

			$base = '';

			if (strpos($name, '*.') === 0) {
				$base = substr($name, 2);

				if ($base === '' || strpos($base, '*') !== false) {
					continue;
				}
			}
			else if (strpos($name, '*') !== false) {
				continue;
			}

			/* 域名标签严格校验：拒绝连续点、首尾连字符等畸形 Host，避免白名单
			 * 正则接受可被上游路由误解的 Host。 */
			$hostToCheck = $base !== '' ? $base : $name;

			if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $hostToCheck)) {
				continue;
			}

			if ($base !== '') {
				$pat = '(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+' . preg_quote($base, '/');
			}
			else {
				$pat = preg_quote($name, '/');
			}

			if (!isset($seen[$pat])) {
				// 超限不是解绑，停止生成并保留已生效的两条防护链。
				if (count($alts) >= 200) {
					$error = '绑定域名超过 200 个，保留原有防护';
					return false;
				}
				$seen[$pat] = true;
				$alts[] = $pat;
			}
		}

		if (empty($alts)) {
			return '';
		}

		/* 端口仅允许 1-65535，拒绝 :0 / :65536+ 等非法端口。 */
		return '^(?:' . implode('|', $alts) . ')(?::(?:[1-9][0-9]{0,3}|[1-5][0-9]{4}|6[0-4][0-9]{3}|65[0-4][0-9]{2}|655[0-2][0-9]|6553[0-5]))?$';
	}

	/**
	 * 站点是否启用 SSL 端口（用于判断能否安全写入 HTTP→HTTPS 强制跳转）。
	 * 仅对含 's' 的端口配置强制跳转，避免纯 HTTP 站点被跳到不可达的 443。
	 */
	private function siteHasSsl($vhost)
	{
		if (!function_exists('daocall')) {
			return false;
		}

		$row = daocall('vhost', 'getVhost', array($vhost));

		if (!is_array($row) || !isset($row['port']) || !is_scalar($row['port'])) {
			return false;
		}

		return strpos(strval($row['port']), 's') !== false;
	}

	/**
	 * 域名绑定/解绑后刷新站点 Host 白名单链（仅当 Web 预设启用时生效）。
	 * 通过与 applyToVhost 相同的 !sec_preset_deny 表写入，并同步 CDN。
	 */
	public function refreshHostGuard($vhost)
	{
		$vhost = is_string($vhost) ? trim($vhost) : '';

		if (!$this->validVhost($vhost)) {
			return array('ok' => false, 'skipped' => false, 'changed' => false, 'vhost' => $vhost, 'errors' => array('非法站点名'));
		}

		$mode = function_exists('daocall') ? daocall('setting', 'get', array('security_preset_mode')) : '';
		$mode = strtolower(trim(is_scalar($mode) ? strval($mode) : ''));

		if (!in_array($mode, array(self::MODE_STRICT, self::MODE_BALANCED), true)) {
			// 仅启用 CDN 预设时也会向站点下发 Web 防护，域名变化同样需要刷新 Host 白名单。
			$mode = function_exists('daocall') ? daocall('setting', 'get', array('cdn_preset_mode')) : '';
			$mode = strtolower(trim(is_scalar($mode) ? strval($mode) : ''));
		}

		if (!in_array($mode, array(self::MODE_STRICT, self::MODE_BALANCED), true)) {
			return array('ok' => true, 'skipped' => true, 'changed' => false, 'vhost' => $vhost, 'errors' => array());
		}

		$pattern = $this->hostAllowPattern($vhost, $hostError);
		if ($pattern === false) {
			return array('skipped' => false) + $this->failResult($vhost, $mode, $hostError);
		}
		load_lib('pub:access');
		$access = new Access($vhost);
		$tables = $access->listTable(true);
		if (!is_array($tables)) {
			return array('skipped' => false) + $this->failResult($vhost, $mode, '读取防护表失败，保留原有防护');
		}
		$tableMap = array_fill_keys($tables, true);

		$errors = array();
		$changed = false;
		$denyTableExists = isset($tableMap[self::TABLE_DENY]);
		$exists = $denyTableExists && $access->findChain(self::TABLE_DENY, self::CHAIN_HOST_GUARD);
		$xfwdExists = $denyTableExists && $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFWDHOST);

		if ($pattern === '') {
			/* 通配域名/无绑定域名：移除旧 Host 白名单与 X-Forwarded-Host 校验，避免误封。 */
			if ($denyTableExists) {
				foreach (array(self::CHAIN_HOST_GUARD => 'Host 白名单', self::CHAIN_POISON_XFWDHOST => 'X-Forwarded-Host 校验') as $chainName => $label) {
					if ($access->findChain(self::TABLE_DENY, $chainName)) {
						if ($access->delChainByName(self::TABLE_DENY, $chainName)) {
							$changed = true;
						}
						else {
							$errors[] = '移除' . $label . '失败';
						}
					}
				}
			}
		}
		else if ($this->ensureTable($access, $tableMap, self::TABLE_DENY, $errors)) {
			$arr = array('action' => 'deny', 'name' => self::CHAIN_HOST_GUARD);
			$models = array('acl_header' => array(
				'header' => 'Host',
				'revers' => 1,
				'regex' => 1,
				'nc' => 1,
				'val' => $pattern,
			));

			if ($exists) {
				if ($access->editChain(self::TABLE_DENY, $arr, $models)) {
					$changed = true;
				}
				else {
					$errors[] = '更新 Host 白名单失败';
				}
			}
			else {
				if ($access->addChain(self::TABLE_DENY, $arr, $models)) {
					$changed = true;
				}
				else {
					$errors[] = '写入 Host 白名单失败';
				}
			}

			if (empty($errors)) {
				$xfwdArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XFWDHOST);
				$xfwdModels = array(
					'acl_header#present' => array(
						'header' => 'X-Forwarded-Host',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Forwarded-Host',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => $pattern,
					),
				);

				if ($xfwdExists) {
					if ($access->editChain(self::TABLE_DENY, $xfwdArr, $xfwdModels)) {
						$changed = true;
					}
					else {
						$errors[] = '更新 X-Forwarded-Host 校验失败';
					}
				}
				else {
					if ($access->addChain(self::TABLE_DENY, $xfwdArr, $xfwdModels)) {
						$changed = true;
					}
					else {
						$errors[] = '写入 X-Forwarded-Host 校验失败';
					}
				}
			}

			if (empty($errors)) {
				$mount = $this->ensureMount($access, self::TABLE_DENY, $errors);

				if ($mount === 'added') {
					$changed = true;
				}
				else if ($mount === false && empty($errors)) {
					$errors[] = '挂载 Host 白名单表失败';
				}
			}
		}

		if (!empty($errors)) {
			return array('ok' => false, 'skipped' => false, 'changed' => $changed, 'vhost' => $vhost, 'errors' => $errors);
		}

		if ($changed) {
			apicall('vhost', 'updateVhostSyncseq', array($vhost));
		}

		return array('ok' => true, 'skipped' => false, 'changed' => $changed, 'vhost' => $vhost, 'errors' => array());
	}

	/**
	 * 为单个站点应用安全预设（幂等）。
	 *
	 * @param string $vhost 站点名
	 * @param string $mode  strict|balanced
	 * @return array ok/changed/vhost/mode/features/errors
	 */
	public function applyToVhost($vhost, $mode = self::MODE_STRICT)
	{
		$vhost = is_string($vhost) ? trim($vhost) : '';
		$mode = strtolower(trim(is_scalar($mode) ? strval($mode) : ''));

		if (!$this->validVhost($vhost)) {
			return $this->failResult($vhost, $mode, '非法站点名');
		}

		$presets = $this->presets();

		if (!isset($presets[$mode])) {
			return $this->failResult($vhost, $mode, '未知预设模式: ' . $mode);
		}

		$cfg = $presets[$mode];
		$res = array(
			'ok' => true,
			'changed' => false,
			'vhost' => $vhost,
			'mode' => $mode,
			'features' => array(),
			'errors' => array(),
		);

		load_lib('pub:access');
		$access = new Access($vhost);
		$tables = $access->listTable(true);
		if (!is_array($tables)) {
			return array('skipped' => false) + $this->failResult($vhost, $mode, '读取防护表失败，保留原有防护');
		}
		$tableMap = array_fill_keys($tables, true);

		$currentMarker = $this->currentPresetMarker($access, $tableMap);
		$modeChanged = ($currentMarker !== $mode);
		/* 版本标记或规则指纹缺失说明站点由旧版预设下发（或从未应用）：需要将
		 * 既有预设链通过 editChain 刷新到当前规则内容，否则新增/调整规则不会生效。 */
		$hasVersion = isset($tableMap[self::TABLE_META])
			&& $access->findChain(self::TABLE_META, self::META_VERSION);
		$hasRules = isset($tableMap[self::TABLE_META])
			&& $access->findChain(self::TABLE_META, $this->rulesMetaName());
		$needRefresh = !$hasVersion || !$hasRules;
		// 模式切换或版本升级时预设管理的独立链（上传/频控等）必须原子更新；
		// !anticc 与用户面板共用同名链，仅在确有预设标记时更新，
		// 避免首次应用覆盖站点既有的自定义 CC 配置。
		$updateManaged = $modeChanged || $needRefresh;
		$updateCC = ($currentMarker !== '' && ($currentMarker !== $mode || $needRefresh));
		$hostPattern = $this->hostAllowPattern($vhost, $hostError);
		if ($hostPattern === false) {
			return $this->failResult($vhost, $mode, $hostError);
		}

		/* ── 1. 防 CC ─────────────────────────────────────────── */
		$ccErrors = array();
		$ccAdded = false;
		$ccModels = array(
			'mark_anti_cc' => array(
				'request' => intval($cfg['cc']['request']),
				'second' => intval($cfg['cc']['second']),
				'wl' => 1,
				'fix_url' => 1,
				'skip_cache' => 1,
				'msg' => $this->challengeHtml(),
			),
			'acl_file_ext' => array(
				'revers' => 1,
				'icase' => 1,
				'split' => '|',
				'v' => self::STATIC_EXTS,
			),
		);
		/* 防 CC 静态白名单绕过补洞：/index.php/foo.css 这类 PATH_INFO 伪静态
		 * 路径会被 acl_file_ext 命中而跳过主防 CC 链。这里追加仅匹配
		 * 「静态后缀 + 路径中含动态脚本」的链，仍执行同等 mark_anti_cc 挑战。 */
		$ccPathModels = $ccModels;
		$ccPathModels['acl_file_ext'] = array(
			'icase' => 1,
			'split' => '|',
			'v' => self::STATIC_EXTS,
		);
		$ccPathModels['acl_reg_path'] = array(
			'path' => '(?:\\.|%2e|%252e|%u002e|%uff0e)(php[0-9]?|phtml|phtm|pht|phps|phar|jsp|jspx|jspf|asp|aspx|asa|cer|cdx|shtml|shtm|cgi|pl|py|sh|bash|exe|bat|cmd|ps1|war|cfm|cfc|ashx|asmx|jspa|jsw|jsv|svc|axd)(?:/|%2f|%5c|%252f|%255c|;|%3b|%3f|%23|%2e|%00|\\.|\\\\|$)',
			'nc' => 1,
		);
		$ccExists = $access->findChain(self::TABLE_CC, self::TABLE_CC);
		$ccPathExists = $access->findChain(self::TABLE_CC, self::CHAIN_CC_PATHINFO);

		if (!$ccExists) {
			if ($this->ensureTable($access, $tableMap, self::TABLE_CC, $ccErrors)) {
				if ($access->addChain(self::TABLE_CC, array('action' => 'continue', 'name' => self::TABLE_CC), $ccModels)) {
					$ccAdded = true;
				}
				else {
					$ccErrors[] = '防CC规则写入失败';
				}
			}
		}
		else if ($updateCC) {
			/* 预设档位切换：用 edit_chain 按名原子更新阈值与防 CC 配置。 */
			if ($access->editChain(self::TABLE_CC, array('action' => 'continue', 'name' => self::TABLE_CC), $ccModels)) {
				$ccAdded = true;
			}
			else {
				$ccErrors[] = '防CC规则更新失败';
			}
		}
		else {
			$ccAdded = false;
		}

		if (empty($ccErrors)) {
			if (!$ccPathExists) {
				if ($this->ensureTable($access, $tableMap, self::TABLE_CC, $ccErrors)) {
					if ($access->addChain(self::TABLE_CC, array(
						'action' => 'continue',
						'name' => self::CHAIN_CC_PATHINFO,
					), $ccPathModels)) {
						$ccAdded = true;
					}
					else {
						$ccErrors[] = '防CC伪静态绕过补丁链写入失败';
					}
				}
			}
			else if ($updateCC) {
				if ($access->editChain(self::TABLE_CC, array(
					'action' => 'continue',
					'name' => self::CHAIN_CC_PATHINFO,
				), $ccPathModels)) {
					$ccAdded = true;
				}
				else {
					$ccErrors[] = '防CC伪静态绕过补丁链更新失败';
				}
			}
		}

		$ccOk = empty($ccErrors);

		if ($ccOk) {
			$mount = $this->ensureMount($access, self::TABLE_CC, $ccErrors);

			if ($mount === false) {
				$ccOk = false;
			}
			else if ($mount === 'added') {
				$ccAdded = true;
			}
		}

		if (!$ccOk) {
			$res['errors'] = array_merge($res['errors'], $ccErrors);
			$this->applyFeatureState($res, 'anticc', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'anticc', $ccAdded ? 'applied' : 'skipped');
		}

		/* ── 2. 防 SQL 注入（mark_param）───────────────────────── */
		$sqlErrors = array();
		$sqlAdded = false;

		if (!empty($cfg['sql'])) {
			if ($this->ensureTable($access, $tableMap, self::TABLE_SQL, $sqlErrors)) {
				$sqlPid = $this->sqlPattern();
				$sqlModels = array(
					'mark_param' => array(
						'value' => $sqlPid,
						'charset' => 'utf-8',
						'get' => 1,
						'post' => 1,
						'icase' => 1,
					),
				);
				$sqlNameModels = array('acl_reg_param' => array(
					'param' => $sqlPid,
					'nc' => 1,
				));
				$sqlCookieModels = array('acl_header' => array(
					'header' => 'Cookie',
					'regex' => 1,
					'nc' => 1,
					'val' => $sqlPid,
				));

				if (!$access->findChain(self::TABLE_SQL, self::CHAIN_SQL)) {
					if ($access->addChain(self::TABLE_SQL, array(
						'action' => 'deny',
						'name' => self::CHAIN_SQL,
					), $sqlModels)) {
						$sqlAdded = true;
					}
					else {
						$sqlErrors[] = 'SQL 注入拦截规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_SQL, array(
						'action' => 'deny',
						'name' => self::CHAIN_SQL,
					), $sqlModels)) {
						$sqlAdded = true;
					}
					else {
						$sqlErrors[] = 'SQL 注入拦截规则更新失败';
					}
				}

				/* 参数名注入（HTTP 参数污染 HPP）：mark_param 只校验参数值，
				 * 参数名中拼接 SQL 语法会被常规值过滤漏掉。 */
				if (empty($sqlErrors) && !$access->findChain(self::TABLE_SQL, self::CHAIN_PARAM_NAME)) {
					if ($access->addChain(self::TABLE_SQL, array(
						'action' => 'deny',
						'name' => self::CHAIN_PARAM_NAME,
					), $sqlNameModels)) {
						$sqlAdded = true;
					}
					else {
						$sqlErrors[] = 'SQL 参数名注入拦截规则写入失败';
					}
				}
				else if (empty($sqlErrors) && $needRefresh) {
					if ($access->editChain(self::TABLE_SQL, array(
						'action' => 'deny',
						'name' => self::CHAIN_PARAM_NAME,
					), $sqlNameModels)) {
						$sqlAdded = true;
					}
					else {
						$sqlErrors[] = 'SQL 参数名注入拦截规则更新失败';
					}
				}

				/* Cookie 头同样可能被应用拼入查询/日志，需与 GET/POST 值同口径扫描。 */
				if (empty($sqlErrors) && !$access->findChain(self::TABLE_SQL, self::CHAIN_SQL_COOKIE)) {
					if ($access->addChain(self::TABLE_SQL, array(
						'action' => 'deny',
						'name' => self::CHAIN_SQL_COOKIE,
					), $sqlCookieModels)) {
						$sqlAdded = true;
					}
					else {
						$sqlErrors[] = 'Cookie SQL 注入拦截规则写入失败';
					}
				}
				else if (empty($sqlErrors) && $needRefresh) {
					if ($access->editChain(self::TABLE_SQL, array(
						'action' => 'deny',
						'name' => self::CHAIN_SQL_COOKIE,
					), $sqlCookieModels)) {
						$sqlAdded = true;
					}
					else {
						$sqlErrors[] = 'Cookie SQL 注入拦截规则更新失败';
					}
				}

				/* 其余常见被应用/日志/统计使用的请求头同样扫描 SQL 注入。 */
				$sqlHeaderRules = array(
					self::CHAIN_SQL_REFERER => 'Referer',
					self::CHAIN_SQL_UA => 'User-Agent',
					self::CHAIN_SQL_XFF => 'X-Forwarded-For',
				);

				if (empty($sqlErrors)) {
					foreach ($sqlHeaderRules as $chainName => $headerName) {
						$headerModels = array('acl_header' => array(
							'header' => $headerName,
							'regex' => 1,
							'nc' => 1,
							'val' => $sqlPid,
						));

						if (!$access->findChain(self::TABLE_SQL, $chainName)) {
							if ($access->addChain(self::TABLE_SQL, array(
								'action' => 'deny',
								'name' => $chainName,
							), $headerModels)) {
								$sqlAdded = true;
							}
							else {
								$sqlErrors[] = $headerName . ' SQL 注入拦截规则写入失败';
								break;
							}
						}
						else if ($needRefresh) {
							if ($access->editChain(self::TABLE_SQL, array(
								'action' => 'deny',
								'name' => $chainName,
							), $headerModels)) {
								$sqlAdded = true;
							}
							else {
								$sqlErrors[] = $headerName . ' SQL 注入拦截规则更新失败';
								break;
							}
						}
					}
				}

				/* URL 路径同样扫描 SQL 注入特征，覆盖直接拼入路径的注入探测。 */
				if (empty($sqlErrors)) {
					$pathSqlModels = array('acl_reg_path' => array(
						'path' => $sqlPid,
						'nc' => 1,
					));

					if (!$access->findChain(self::TABLE_SQL, self::CHAIN_SQL_PATH)) {
						if ($access->addChain(self::TABLE_SQL, array(
							'action' => 'deny',
							'name' => self::CHAIN_SQL_PATH,
						), $pathSqlModels)) {
							$sqlAdded = true;
						}
						else {
							$sqlErrors[] = '路径 SQL 注入拦截规则写入失败';
						}
					}
					else if ($needRefresh) {
						if ($access->editChain(self::TABLE_SQL, array(
							'action' => 'deny',
							'name' => self::CHAIN_SQL_PATH,
						), $pathSqlModels)) {
							$sqlAdded = true;
						}
						else {
							$sqlErrors[] = '路径 SQL 注入拦截规则更新失败';
						}
					}
				}

				if (empty($sqlErrors)) {
					$mount = $this->ensureMount($access, self::TABLE_SQL, $sqlErrors);

					if ($mount === false) {
						$sqlErrors[] = '挂载 SQL 注入拦截表失败';
					}
					else if ($mount === 'added') {
						$sqlAdded = true;
					}
				}
			}
		}

		if (!empty($sqlErrors)) {
			$res['errors'] = array_merge($res['errors'], $sqlErrors);
			$this->applyFeatureState($res, 'sql', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'sql', $sqlAdded ? 'applied' : 'skipped');
		}

		/* ── 3. 防木马上传（mark_post_file）────────────────────── */
		$upErrors = array();
		$upAdded = false;

		if ($this->ensureTable($access, $tableMap, self::TABLE_UPLOAD, $upErrors)) {
			$exts = isset($cfg['upload']) && is_array($cfg['upload']) ? $cfg['upload'] : array();
			$pattern = '\\.(' . implode('|', array_map('strval', $exts)) . ')(?:[. %;:].*)?$|\\.(?:htaccess|htpasswd|user\\.ini|vimrc|bashrc|profile|env)(?:[. %;:].*)?$|php\\.ini(?:[. %;:].*)?$|web\\.config(?:[. %;:].*)?$';
			$upModels = array('mark_post_file' => array('filename' => $pattern, 'icase' => 1));
			$upExists = $access->findChain(self::TABLE_UPLOAD, self::CHAIN_UPLOAD);

			if (!$upExists) {
				if ($access->addChain(self::TABLE_UPLOAD, array(
					'action' => 'deny',
					'name' => self::CHAIN_UPLOAD,
				), $upModels)) {
					$upAdded = true;
				}
				else {
					$upErrors[] = '危险上传拦截规则写入失败';
				}
			}
			else if ($updateManaged) {
				if ($access->editChain(self::TABLE_UPLOAD, array(
					'action' => 'deny',
					'name' => self::CHAIN_UPLOAD,
				), $upModels)) {
					$upAdded = true;
				}
				else {
					$upErrors[] = '危险上传拦截规则更新失败';
				}
			}

			if (empty($upErrors)) {
				$mount = $this->ensureMount($access, self::TABLE_UPLOAD, $upErrors);

				if ($mount === false) {
					$upErrors[] = '挂载上传拦截表失败';
				}
				else if ($mount === 'added') {
					$upAdded = true;
				}
			}
		}

		if (!empty($upErrors)) {
			$res['errors'] = array_merge($res['errors'], $upErrors);
			$this->applyFeatureState($res, 'upload', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'upload', $upAdded ? 'applied' : 'skipped');
		}

		/* ── 4. 敏感路径拒绝（.git/.svn/.hg/.env/备份后缀）──────── */
		$denyRules = array(
			'vcs' => array('chain' => self::CHAIN_VCS, 'feature' => 'vcs', 'path' => '(^|/)\\.git(/|$)|(^|/)\\.svn(/|$)|(^|/)\\.hg(/|$)|(^|/)\\.bzr(/|$)|(^|/)CVS(/|$)'),
			'env' => array('chain' => self::CHAIN_ENV, 'feature' => 'env', 'path' => '(^|/)\\.env(\\.|$)'),
			'backup' => array('chain' => self::CHAIN_BACKUP, 'feature' => 'backup', 'path' => '\\.(bak|old|orig|save|swp|swo|sql|dump|db)$|\\x7e$|\\.(bak|old|orig|save|swp|sql|dump|db)\\.(gz|zip|tar|tgz|rar|7z|bz2|xz|tar[.]gz|tar[.]bz2|tar[.]xz)$|(^|/)(backup|backups|dump|db|database|www|web|site|htdocs|public_html|wwwroot)[.](zip|tar|tgz|rar|7z|gz|bz2|xz|tar[.]gz|tar[.]bz2|tar[.]xz)$'),
		);
		$enabledSensitive = isset($cfg['sensitive']) && is_array($cfg['sensitive']) ? $cfg['sensitive'] : array();

		if (!empty($enabledSensitive)) {
			$denyErrors = array();

			if (!$this->ensureTable($access, $tableMap, self::TABLE_DENY, $denyErrors)) {
				foreach ($enabledSensitive as $key) {
					if (isset($denyRules[$key])) {
						$res['features'][$denyRules[$key]['feature']] = 'failed';
						$res['ok'] = false;
					}
				}
				$res['errors'] = array_merge($res['errors'], $denyErrors);
			}
			else {
				foreach ($enabledSensitive as $key) {
					if (!isset($denyRules[$key])) {
						continue;
					}

					$rule = $denyRules[$key];
					$oneErrors = array();
					$oneAdded = false;
					$pathModels = array('acl_reg_path' => array('path' => $rule['path'], 'nc' => 1));

					if (!$access->findChain(self::TABLE_DENY, $rule['chain'])) {
						if ($access->addChain(self::TABLE_DENY, array(
							'action' => 'deny',
							'name' => $rule['chain'],
						), $pathModels)) {
							$oneAdded = true;
						}
						else {
							$oneErrors[] = '敏感路径规则写入失败: ' . $rule['feature'];
						}
					}
					else if ($needRefresh) {
						if ($access->editChain(self::TABLE_DENY, array(
							'action' => 'deny',
							'name' => $rule['chain'],
						), $pathModels)) {
							$oneAdded = true;
						}
						else {
							$oneErrors[] = '敏感路径规则更新失败: ' . $rule['feature'];
						}
					}

					if (empty($oneErrors)) {
						$mount = $this->ensureMount($access, self::TABLE_DENY, $oneErrors);

						if ($mount === false) {
							$oneErrors[] = '挂载敏感路径拦截表失败';
						}
						else if ($mount === 'added') {
							$oneAdded = true;
						}
					}

					if (!empty($oneErrors)) {
						$res['errors'] = array_merge($res['errors'], $oneErrors);
						$this->applyFeatureState($res, $rule['feature'], 'failed');
					}
					else {
						$this->applyFeatureState($res, $rule['feature'], $oneAdded ? 'applied' : 'skipped');
					}
				}
			}
		}

		/* 严格档独有的备份后缀拦截链：切换到均衡档时必须清理，
		 * 否则界面显示均衡但严格规则仍生效（策略与实际不一致）。 */
		if ($modeChanged && !in_array('backup', $enabledSensitive, true)) {
			if ($access->findChain(self::TABLE_DENY, self::CHAIN_BACKUP)) {
				if ($access->delChainByName(self::TABLE_DENY, self::CHAIN_BACKUP)) {
					$res['changed'] = true;
				}
				else {
					$res['errors'][] = '清理备份后缀拦截规则失败';
					$res['ok'] = false;
				}
			}
		}

		/* ── 4b. 路径穿越/空字节污染拒绝 ───────────────────────────
		 * 攻击者用 /a/../admin、%2e%2e 或 %00 构造路径，绕过按明文路径
		 * 匹配的防护链或触发上游路径解析差异（路径污染/穿越）。 */
		$pathErrors = array();
		$pathAdded = false;

		if ($this->ensureTable($access, $tableMap, self::TABLE_DENY, $pathErrors)) {
			$passModels = array('acl_reg_path' => array(
				'path' => '(^|/)(?:\.|%2e){2}(/|$)|(?:\.|%2e){2}%2f|(?:\.|%2e){2}%5c|%2e%2e|%252e|%2e%2f|%2e%5c|%2f%2e|%5c%2e|%00|%0d|%0a|%09|%0b|%0c|%5c|%252f|%255c|%c0%ae|%c0%af|%e0%80%ae|%ef%bc%8e|%ef%bc%8f|%e2%88%95|%c1%9c|%e0%80%af|%u002e|%u002f|%u005c|%u0000|%uff0e|%u2215|%u2044|%u2216|%u29f8|%u29f9|%e2%81%84|%e3%80%82|%ef%bd%a1|%e2%80%a4|%ef%b9%92|%ef%bc%bc|\x5c|\.{3,}(?:/|\x5c)|%c0%80|%e0%80%80|%25%32%65|%25%32%66|%25%35%63|%2525(?:2e|2f|5c)|%c0%2f|%c1%1c|%c0%2e|%e0%80%2e|%f0%80%80%ae|%f0%80%80%af|%f0%80%80%2e|%f0%80%80%2f',
				'nc' => 1,
			));

			if (!$access->findChain(self::TABLE_DENY, self::CHAIN_PATH_GUARD)) {
				if ($access->addChain(self::TABLE_DENY, array(
					'action' => 'deny',
					'name' => self::CHAIN_PATH_GUARD,
				), $passModels)) {
					$pathAdded = true;
				}
				else {
					$pathErrors[] = '路径穿越污染拦截规则写入失败';
				}
			}
			else if ($needRefresh) {
				if ($access->editChain(self::TABLE_DENY, array(
					'action' => 'deny',
					'name' => self::CHAIN_PATH_GUARD,
				), $passModels)) {
					$pathAdded = true;
				}
				else {
					$pathErrors[] = '路径穿越污染拦截规则更新失败';
				}
			}

			if (empty($pathErrors)) {
				$mount = $this->ensureMount($access, self::TABLE_DENY, $pathErrors);

				if ($mount === false) {
					$pathErrors[] = '挂载路径穿越拦截表失败';
				}
				else if ($mount === 'added') {
					$pathAdded = true;
				}
			}
		}

		if (!empty($pathErrors)) {
			$res['errors'] = array_merge($res['errors'], $pathErrors);
			$this->applyFeatureState($res, 'path_guard', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'path_guard', $pathAdded ? 'applied' : 'skipped');
		}

		/* ── 4c. 部署/配置文件暴露拒绝 ───────────────────────────
		 * 阻止 .htaccess/.user.ini/.DS_Store/Thumbs.db、composer/package 清单、
		 * Dockerfile/docker-compose 等部署元数据被直接下载，减少依赖与配置泄露。 */
		$exposeErrors = array();
		$exposeAdded = false;

		if ($this->ensureTable($access, $tableMap, self::TABLE_DENY, $exposeErrors)) {
			$exposeModels = array('acl_reg_path' => array(
				'path' => '(^|/)(\.DS_Store|Thumbs\.db|\.htaccess|\.htpasswd|\.user\.ini|\.dockerignore|\.editorconfig|\.gitignore|\.gitattributes|\.npmrc|\.pypirc|\.bash_history|\.zsh_history|\.python_history|\.mysql_history|\.psql_history|\.bashrc|\.zshrc|\.profile|\.vimrc|\.ftpconfig|sftp\.json|remote-sync\.json|\.gitconfig|known_hosts|my[.]cnf|my[.]ini|redis[.]conf|sshd_config|ssh_config|apache2[.]conf|pg_hba[.]conf|mongodb[.]conf|eval-stdin[.]php|pearcmd[.]php|peclcmd[.]php|\.git-credentials|\.netrc|\.pgpass|\.my\.cnf|id_dsa|id_ecdsa|id_ed25519|requirements\.txt|go\.(?:mod|sum)|Pipfile(?:\.lock)?|Gemfile(?:\.lock)?|phpunit\.xml(?:\.dist)?|\.phpunit\.result\.cache|phpinfo\.php|wp-config\.php(?:\.(?:bak|old|orig|save|swp|txt))?|configuration\.php(?:\.(?:bak|old|orig|save|swp|txt))?|settings\.py|local_settings\.py|composer\.(?:json|lock|phar)(?:\.(?:bak|old|orig|save|swp|txt))?|package(?:-lock)?\.json|pnpm-lock\.yaml|bun\.lockb|Jenkinsfile|\.gitlab-ci\.yml|\.travis\.yml|azure-pipelines\.yml|bitbucket-pipelines\.yml|yarn\.lock|web\.config(?:\.(?:bak|old|orig|save|swp|txt|dist|sample|example))?|Dockerfile(?:\..*)?|docker-compose(?:\.override)?\.ya?ml|compose\.ya?ml|id_rsa|\.aws/(?:credentials|config)|\.kube/config|\.docker/config\.json|terraform\.tfstate(?:\.backup)?|error_log|php_errorlog|php_errors\.log|debug\.log|laravel\.log|application\.log|php\.ini|nginx\.conf|httpd\.conf|access\.log|error\.log)$|(^|/)(\.idea|\.vscode|__pycache__|\.ssh|\.github|\.gitlab|\.circleci|\.terraform|\.gnupg|\.kube|\.docker|\.azure|\.config|storage/logs|runtime/log|WEB-INF|META-INF)(/|$)|(^|/)(actuator/(?:env|heapdump|beans|configprops|mappings|jolokia|autoconfig|dump|gateway|refresh|restart|shutdown|threaddump|logfile|caches|scheduledtasks|httptrace|metrics|prometheus)|server-status|server-info|nginx_status|fpm-status|php-fpm-status|_profiler/phpinfo|_ignition/execute-solution|_debugbar/(?:open|assets)|__clockwork)(/|$)|(^|/)[^/]+\.(?:sqlite3?|db|sql)$|(^|/)[^/]+\.(?:key|pem|p12|pfx|jks|keystore|kdbx|ovpn|ppk|mobileconfig)$',
				'nc' => 1,
			));

			if (!$access->findChain(self::TABLE_DENY, self::CHAIN_EXPOSE_GUARD)) {
				if ($access->addChain(self::TABLE_DENY, array(
					'action' => 'deny',
					'name' => self::CHAIN_EXPOSE_GUARD,
				), $exposeModels)) {
					$exposeAdded = true;
				}
				else {
					$exposeErrors[] = '部署配置文件暴露防护规则写入失败';
				}
			}
			else if ($needRefresh) {
				if ($access->editChain(self::TABLE_DENY, array(
					'action' => 'deny',
					'name' => self::CHAIN_EXPOSE_GUARD,
				), $exposeModels)) {
					$exposeAdded = true;
				}
				else {
					$exposeErrors[] = '部署配置文件暴露防护规则更新失败';
				}
			}

			if (empty($exposeErrors)) {
				$mount = $this->ensureMount($access, self::TABLE_DENY, $exposeErrors);

				if ($mount === false) {
					$exposeErrors[] = '挂载部署配置暴露防护表失败';
				}
				else if ($mount === 'added') {
					$exposeAdded = true;
				}
			}
		}

		if (!empty($exposeErrors)) {
			$res['errors'] = array_merge($res['errors'], $exposeErrors);
			$this->applyFeatureState($res, 'expose_guard', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'expose_guard', $exposeAdded ? 'applied' : 'skipped');
		}

		/* ── 4d. 漏洞利用/污染载荷拦截 ─────────────────────────────
		 * 对参数值/参数名/URL 路径与常见请求头扫描 JNDI(Log4Shell)、
		 * PHP/数据封装器、命令注入、敏感文件读取等高危载荷，阻断
		 * 注入/反序列化探测与污染流量进入后端。 */
		$exploitErrors = array();
		$exploitAdded = false;

		if ($this->ensureTable($access, $tableMap, self::TABLE_EXPLOIT, $exploitErrors)) {
			$exploitPid = $this->exploitPattern();
			$exploitRules = array(
				self::CHAIN_EXPLOIT_PARAM => array('models' => array('mark_param' => array(
					'value' => $exploitPid,
					'charset' => 'utf-8',
					'get' => 1,
					'post' => 1,
					'icase' => 1,
				))),
				self::CHAIN_EXPLOIT_NAME => array('models' => array('acl_reg_param' => array(
					'param' => $exploitPid,
					'nc' => 1,
				))),
				self::CHAIN_EXPLOIT_PATH => array('models' => array('acl_reg_path' => array(
					'path' => $exploitPid,
					'nc' => 1,
				))),
				self::CHAIN_EXPLOIT_COOKIE => array('models' => array('acl_header' => array(
					'header' => 'Cookie',
					'regex' => 1,
					'nc' => 1,
					'val' => $exploitPid,
				))),
				self::CHAIN_EXPLOIT_REFERER => array('models' => array('acl_header' => array(
					'header' => 'Referer',
					'regex' => 1,
					'nc' => 1,
					'val' => $exploitPid,
				))),
				self::CHAIN_EXPLOIT_UA => array('models' => array('acl_header' => array(
					'header' => 'User-Agent',
					'regex' => 1,
					'nc' => 1,
					'val' => $exploitPid,
				))),
				self::CHAIN_EXPLOIT_XFF => array('models' => array('acl_header' => array(
					'header' => 'X-Forwarded-For',
					'regex' => 1,
					'nc' => 1,
					'val' => $exploitPid,
				))),
			);
			$exploitLabels = array(
				self::CHAIN_EXPLOIT_PARAM => '参数值',
				self::CHAIN_EXPLOIT_NAME => '参数名',
				self::CHAIN_EXPLOIT_PATH => 'URL 路径',
				self::CHAIN_EXPLOIT_COOKIE => 'Cookie 头',
				self::CHAIN_EXPLOIT_REFERER => 'Referer 头',
				self::CHAIN_EXPLOIT_UA => 'User-Agent 头',
				self::CHAIN_EXPLOIT_XFF => 'X-Forwarded-For 头',
			);

			foreach ($exploitRules as $chainName => $rule) {
				$arr = array('action' => 'deny', 'name' => $chainName);

				if (!$access->findChain(self::TABLE_EXPLOIT, $chainName)) {
					if ($access->addChain(self::TABLE_EXPLOIT, $arr, $rule['models'])) {
						$exploitAdded = true;
					}
					else {
						$exploitErrors[] = '漏洞利用载荷拦截规则写入失败: ' . $exploitLabels[$chainName];
						break;
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_EXPLOIT, $arr, $rule['models'])) {
						$exploitAdded = true;
					}
					else {
						$exploitErrors[] = '漏洞利用载荷拦截规则更新失败: ' . $exploitLabels[$chainName];
						break;
					}
				}
			}

			if (empty($exploitErrors)) {
				$mount = $this->ensureMount($access, self::TABLE_EXPLOIT, $exploitErrors);

				if ($mount === false) {
					$exploitErrors[] = '挂载漏洞利用载荷拦截表失败';
				}
				else if ($mount === 'added') {
					$exploitAdded = true;
				}
			}
		}

		if (!empty($exploitErrors)) {
			$res['errors'] = array_merge($res['errors'], $exploitErrors);
			$this->applyFeatureState($res, 'exploit_guard', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'exploit_guard', $exploitAdded ? 'applied' : 'skipped');
		}

		/* ── 5. DDoS 连接层频率上限（排除静态资源，避免误杀正常静态访问）── */
		$rateErrors = array();
		$rateAdded = false;

		if (!empty($cfg['ip_rate']) && is_array($cfg['ip_rate'])) {
			if ($this->ensureTable($access, $tableMap, self::TABLE_LIMIT, $rateErrors)) {
				$rateModels = array(
					'acl_file_ext' => array(
						'revers' => 1,
						'icase' => 1,
						'split' => '|',
						'v' => self::STATIC_EXTS,
					),
					'acl_ip_rate' => array(
						'request' => intval($cfg['ip_rate']['request']),
						'second' => intval($cfg['ip_rate']['second']),
					),
				);
				$rateExists = $access->findChain(self::TABLE_LIMIT, self::CHAIN_IP_RATE);

				if (!$rateExists) {
					if ($access->addChain(self::TABLE_LIMIT, array(
						'action' => 'deny',
						'name' => self::CHAIN_IP_RATE,
					), $rateModels)) {
						$rateAdded = true;
					}
					else {
						$rateErrors[] = 'DDoS 频率限制规则写入失败';
					}
				}
				else if ($updateManaged) {
					if ($access->editChain(self::TABLE_LIMIT, array(
						'action' => 'deny',
						'name' => self::CHAIN_IP_RATE,
					), $rateModels)) {
						$rateAdded = true;
					}
					else {
						$rateErrors[] = 'DDoS 频率限制规则更新失败';
					}
				}

				if (empty($rateErrors)) {
					$mount = $this->ensureMount($access, self::TABLE_LIMIT, $rateErrors);

					if ($mount === false) {
						$rateErrors[] = '挂载 DDoS 频率限制表失败';
					}
					else if ($mount === 'added') {
						$rateAdded = true;
					}
				}
			}
		}

		if (!empty($rateErrors)) {
			$res['errors'] = array_merge($res['errors'], $rateErrors);
			$this->applyFeatureState($res, 'ip_rate', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'ip_rate', $rateAdded ? 'applied' : 'skipped');
		}

		/* ── 5b. HTTP 参数污染（HPP）/参数炸弹上限（mark_param_count）── */
		$paramErrors = array();
		$paramAdded = false;
		$maxParams = isset($cfg['param_guard']['max_count']) ? intval($cfg['param_guard']['max_count']) : 0;

		if ($maxParams > 0) {
			if ($this->ensureTable($access, $tableMap, self::TABLE_LIMIT, $paramErrors)) {
				$paramModels = array(
					'mark_param_count' => array(
						'max_count' => $maxParams,
						'get' => 1,
						'post' => 1,
					),
				);
				$paramExists = $access->findChain(self::TABLE_LIMIT, self::CHAIN_PARAM_COUNT);

				if (!$paramExists) {
					if ($access->addChain(self::TABLE_LIMIT, array(
						'action' => 'deny',
						'name' => self::CHAIN_PARAM_COUNT,
					), $paramModels)) {
						$paramAdded = true;
					}
					else {
						$paramErrors[] = '参数数量上限规则写入失败';
					}
				}
				else if ($updateManaged) {
					if ($access->editChain(self::TABLE_LIMIT, array(
						'action' => 'deny',
						'name' => self::CHAIN_PARAM_COUNT,
					), $paramModels)) {
						$paramAdded = true;
					}
					else {
						$paramErrors[] = '参数数量上限规则更新失败';
					}
				}

				if (empty($paramErrors)) {
					$mount = $this->ensureMount($access, self::TABLE_LIMIT, $paramErrors);

					if ($mount === false) {
						$paramErrors[] = '挂载参数污染防护表失败';
					}
					else if ($mount === 'added') {
						$paramAdded = true;
					}
				}
			}
		}

		if (!empty($paramErrors)) {
			$res['errors'] = array_merge($res['errors'], $paramErrors);
			$this->applyFeatureState($res, 'param_guard', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'param_guard', $paramAdded ? 'applied' : 'skipped');
		}

		/* ── 6. 危险 HTTP 方法拦截（TRACE/TRACK/CONNECT）──────────── */
		$methodErrors = array();
		$methodAdded = false;
		$methods = isset($cfg['block_methods']) && is_array($cfg['block_methods']) ? $cfg['block_methods'] : array();

		if (!empty($methods)) {
			if ($this->ensureTable($access, $tableMap, self::TABLE_DENY, $methodErrors)) {
				foreach ($methods as $meth) {
					$meth = strtoupper(trim(strval($meth)));

					if (!in_array($meth, array('TRACE', 'TRACK', 'CONNECT', 'PROPFIND', 'PROPPATCH', 'MKCOL', 'LOCK', 'UNLOCK', 'COPY', 'MOVE', 'MKACTIVITY', 'CHECKOUT', 'MERGE', 'REPORT', 'SEARCH', 'ACL', 'PURGE', 'BAN'), true)) {
						continue;
					}

					$chainName = self::CHAIN_METHOD_PREFIX . strtolower($meth) . '_v1';

					$methModels = array('acl_meth' => array('meth' => $meth));

					if (!$access->findChain(self::TABLE_DENY, $chainName)) {
						if ($access->addChain(self::TABLE_DENY, array(
							'action' => 'deny',
							'name' => $chainName,
						), $methModels)) {
							$methodAdded = true;
						}
						else {
							$methodErrors[] = '危险方法拦截规则写入失败: ' . $meth;
						}
					}
					else if ($needRefresh) {
						if ($access->editChain(self::TABLE_DENY, array(
							'action' => 'deny',
							'name' => $chainName,
						), $methModels)) {
							$methodAdded = true;
						}
						else {
							$methodErrors[] = '危险方法拦截规则更新失败: ' . $meth;
						}
					}
				}

				if (empty($methodErrors)) {
					$mount = $this->ensureMount($access, self::TABLE_DENY, $methodErrors);

					if ($mount === false) {
						$methodErrors[] = '挂载危险方法拦截表失败';
					}
					else if ($mount === 'added') {
						$methodAdded = true;
					}
				}
			}
		}

		if (!empty($methodErrors)) {
			$res['errors'] = array_merge($res['errors'], $methodErrors);
			$this->applyFeatureState($res, 'methods', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'methods', $methodAdded ? 'applied' : 'skipped');
		}

		/* ── 7. 扫描器 User-Agent 拦截（sqlmap/nikto/nuclei 等）──── */
		$scanErrors = array();
		$scanAdded = false;
		$scanners = isset($cfg['scanners']) && is_scalar($cfg['scanners']) ? trim(strval($cfg['scanners'])) : '';

		if ($scanners !== '') {
			if ($this->ensureTable($access, $tableMap, self::TABLE_DENY, $scanErrors)) {
				$scanModels = array('acl_header' => array(
					'header' => 'User-Agent',
					'regex' => 1,
					'nc' => 1,
					'val' => $scanners,
				));

				if (!$access->findChain(self::TABLE_DENY, self::CHAIN_SCANNER)) {
					if ($access->addChain(self::TABLE_DENY, array(
						'action' => 'deny',
						'name' => self::CHAIN_SCANNER,
					), $scanModels)) {
						$scanAdded = true;
					}
					else {
						$scanErrors[] = '扫描器 User-Agent 拦截规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, array(
						'action' => 'deny',
						'name' => self::CHAIN_SCANNER,
					), $scanModels)) {
						$scanAdded = true;
					}
					else {
						$scanErrors[] = '扫描器 User-Agent 拦截规则更新失败';
					}
				}

				if (empty($scanErrors)) {
					$mount = $this->ensureMount($access, self::TABLE_DENY, $scanErrors);

					if ($mount === false) {
						$scanErrors[] = '挂载扫描器拦截表失败';
					}
					else if ($mount === 'added') {
						$scanAdded = true;
					}
				}
			}
		}

		if (!empty($scanErrors)) {
			$res['errors'] = array_merge($res['errors'], $scanErrors);
			$this->applyFeatureState($res, 'scanners', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'scanners', $scanAdded ? 'applied' : 'skipped');
		}

		/* ── 8. Host 头白名单（防 Host 头缓存污染/域名投毒）──────── */
		$hostErrors = array();
		$hostAdded = false;
		$hostExists = $access->findChain(self::TABLE_DENY, self::CHAIN_HOST_GUARD);

		if ($hostPattern !== '') {
			if ($this->ensureTable($access, $tableMap, self::TABLE_DENY, $hostErrors)) {
				$hostModels = array('acl_header' => array(
					'header' => 'Host',
					'revers' => 1,
					'regex' => 1,
					'nc' => 1,
					'val' => $hostPattern,
				));

				if (!$hostExists) {
					if ($access->addChain(self::TABLE_DENY, array(
						'action' => 'deny',
						'name' => self::CHAIN_HOST_GUARD,
					), $hostModels)) {
						$hostAdded = true;
					}
					else {
						$hostErrors[] = 'Host 白名单规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, array(
						'action' => 'deny',
						'name' => self::CHAIN_HOST_GUARD,
					), $hostModels)) {
						$hostAdded = true;
					}
					else {
						$hostErrors[] = 'Host 白名单规则更新失败';
					}
				}

				if (empty($hostErrors)) {
					$mount = $this->ensureMount($access, self::TABLE_DENY, $hostErrors);

					if ($mount === false) {
						$hostErrors[] = '挂载 Host 白名单表失败';
					}
					else if ($mount === 'added') {
						$hostAdded = true;
					}
				}
			}
		}
		else if ($hostExists) {
			if ($access->delChainByName(self::TABLE_DENY, self::CHAIN_HOST_GUARD)) {
				$res['changed'] = true;
			}
			else {
				$hostErrors[] = '移除旧 Host 白名单失败';
			}
		}

		/* Host 语法兜底校验：即使站点为泛域名/未绑定域名而跳过白名单，
		 * 仍拒绝带路径/空白/分号/协议或畸形端口的 Host，降低缓存键与路由污染。 */
		$hostSyntaxExists = $access->findChain(self::TABLE_DENY, self::CHAIN_HOST_SYNTAX);

		if (empty($hostErrors) && $this->ensureTable($access, $tableMap, self::TABLE_DENY, $hostErrors)) {
			$hostSyntaxPort = '(?:[1-9][0-9]{0,3}|[1-5][0-9]{4}|6[0-4][0-9]{3}|65[0-4][0-9]{2}|655[0-2][0-9]|6553[0-5])';
			$hostSyntaxLabel = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';
			$hostSyntaxName = '(?:' . $hostSyntaxLabel . '[.]){0,126}' . $hostSyntaxLabel;
			$hostSyntaxItem = '(?:' . $hostSyntaxName . '(?::' . $hostSyntaxPort . ')?|\[[0-9A-Fa-f:]+\](?::' . $hostSyntaxPort . ')?)';
			$hostSyntaxArr = array('action' => 'deny', 'name' => self::CHAIN_HOST_SYNTAX);
			$hostSyntaxModels = array(
				'acl_header#present' => array(
					'header' => 'Host',
					'regex' => 1,
					'nc' => 1,
					'val' => '.*',
				),
				'acl_header#allow' => array(
					'header' => 'Host',
					'revers' => 1,
					'regex' => 1,
					'nc' => 1,
					'val' => '^' . $hostSyntaxItem . '$',
				),
			);

			if (!$hostSyntaxExists) {
				if ($access->addChain(self::TABLE_DENY, $hostSyntaxArr, $hostSyntaxModels)) {
					$hostAdded = true;
				}
				else {
					$hostErrors[] = 'Host 语法校验规则写入失败';
				}
			}
			else if ($needRefresh) {
				if ($access->editChain(self::TABLE_DENY, $hostSyntaxArr, $hostSyntaxModels)) {
					$hostAdded = true;
				}
				else {
					$hostErrors[] = 'Host 语法校验规则更新失败';
				}
			}

			if (empty($hostErrors)) {
				$mount = $this->ensureMount($access, self::TABLE_DENY, $hostErrors);

				if ($mount === false) {
					$hostErrors[] = '挂载 Host 语法校验表失败';
				}
				else if ($mount === 'added') {
					$hostAdded = true;
				}
			}
		}

		if (!empty($hostErrors)) {
			$res['errors'] = array_merge($res['errors'], $hostErrors);
			$this->applyFeatureState($res, 'host_guard', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'host_guard', $hostAdded ? 'applied' : 'skipped');
		}

		/* ── 9. 污染型重写/覆盖头拦截 ─────────────────────────────
		 * X-Original-URL / X-Rewrite-URL 可污染路由与缓存；方法覆盖头
		 * （X-HTTP-Method-Override 等）可绕过按方法下发的防护；X-Original-Host
		 * 可污染 Host 路由。全部拒绝，避免请求语义被代理/框架二次改写。 */
		$poisonErrors = array();
		$poisonAdded = false;
		$poisonRules = array(
			self::CHAIN_POISON_XORIG => 'X-Original-URL',
			self::CHAIN_POISON_XREWRITE => 'X-Rewrite-URL',
			self::CHAIN_POISON_XMETHOD => 'X-HTTP-Method-Override',
			self::CHAIN_POISON_XMETHOD2 => 'X-Method-Override',
			self::CHAIN_POISON_XHTTPMETHOD => 'X-HTTP-Method',
			self::CHAIN_POISON_XORIGHOST => 'X-Original-Host',
			self::CHAIN_POISON_XORIGURI => 'X-Original-URI',
			self::CHAIN_POISON_XORIGPROTO => 'X-Original-Proto',
			self::CHAIN_POISON_XORIGMETHOD => 'X-Original-Method',
			self::CHAIN_POISON_XORIGSCHEME => 'X-Original-Scheme',
			self::CHAIN_POISON_XORIGQUERY => 'X-Original-Query',
			self::CHAIN_POISON_XORIGPATH => 'X-Original-Path',
			self::CHAIN_POISON_XORIGDOMAIN => 'X-Original-Domain',
			self::CHAIN_POISON_XENVOYORIG => 'X-Envoy-Original-Path',
			self::CHAIN_POISON_XORIGREQURI => 'X-Original-Request-URI',
			self::CHAIN_POISON_XFWDMETHOD => 'X-Forwarded-Method',
			self::CHAIN_POISON_XFWDCONTEXT => 'X-Forwarded-Context',
			self::CHAIN_POISON_XSCRIPTNAME => 'X-Script-Name',
			self::CHAIN_POISON_XFWDUI => 'X-Forwarded-Uri',
			self::CHAIN_POISON_XFWDUSER => 'X-Forwarded-User',
			self::CHAIN_POISON_XREMOTEUSER => 'X-Remote-User',
			self::CHAIN_POISON_XAUTHUSER => 'X-Authenticated-User',
			self::CHAIN_POISON_XWEBAUTH => 'X-WEBAUTH-USER',
			self::CHAIN_POISON_XCLIENTCERT => 'X-Forwarded-Client-Cert',
			self::CHAIN_POISON_XSSLCLIENT => 'X-SSL-Client-S-DN',
			self::CHAIN_POISON_XAUTHUSERHDR => 'X-Auth-User',
			self::CHAIN_POISON_XAUTHREQUSER => 'X-Auth-Request-User',
			self::CHAIN_POISON_XFWDEMAIL => 'X-Forwarded-Email',
			self::CHAIN_POISON_XFWDPREF => 'X-Forwarded-Preferred-Username',
			self::CHAIN_POISON_XORIGINIP => 'X-Originating-IP',
			self::CHAIN_POISON_XREMOTEIP => 'X-Remote-IP',
			self::CHAIN_POISON_XREMOTEADDR => 'X-Remote-Addr',
			self::CHAIN_POISON_XPROXYUSERIP => 'X-ProxyUser-Ip',
			self::CHAIN_POISON_XORIGFWD => 'X-Original-Forwarded-For',
			/* HTTPoxy：CGI/FastCGI 会把请求头 Proxy 映射成 HTTP_PROXY 环境变量，
			 * 让后端出站请求被攻击者代理劫持；按非标准头直接拒绝。 */
			self::CHAIN_POISON_PROXY => 'Proxy',
			self::CHAIN_POISON_XHOSTHDR => 'X-Host',
			self::CHAIN_POISON_XHTTPHOSTOVERRIDE => 'X-HTTP-Host-Override',
			self::CHAIN_POISON_XORIGCOOKIE => 'X-Original-Cookie',
			self::CHAIN_POISON_XFWDCOOKIE => 'X-Forwarded-Cookie',
			self::CHAIN_POISON_XURLSCHEME => 'X-Url-Scheme',
			/* 认证代理/云网关身份头伪造：应用信任这些头时会直接造成越权登录。 */
			self::CHAIN_POISON_XAUTHREQEMAIL => 'X-Auth-Request-Email',
			self::CHAIN_POISON_XAUTHREQGROUPS => 'X-Auth-Request-Groups',
			self::CHAIN_POISON_XFWDGROUPS => 'X-Forwarded-Groups',
			self::CHAIN_POISON_XFWDROLES => 'X-Forwarded-Roles',
			self::CHAIN_POISON_XMSPRINCIPAL => 'X-MS-CLIENT-PRINCIPAL',
			self::CHAIN_POISON_XMSPRINCIPALID => 'X-MS-CLIENT-PRINCIPAL-ID',
			self::CHAIN_POISON_XAMZNOIDC => 'X-Amzn-Oidc-Data',
			self::CHAIN_POISON_XAMZNTOKEN => 'X-Amzn-Oidc-Access-Token',
			self::CHAIN_POISON_XGOOGIAP => 'X-Goog-IAP-JWT-Assertion',
			self::CHAIN_POISON_XGOOGAUTHUSER => 'X-Goog-Authenticated-User-Email',
			/* 代理凭据头与 mTLS 客户端证书头：应用信任这些头做认证/授权时可被伪造绕过；
			 * 云网关身份补充头同理直接拒绝。 */
			self::CHAIN_POISON_PROXYAUTH => 'Proxy-Authorization',
			self::CHAIN_POISON_XSSLCLIENTCERT => 'X-SSL-Client-Cert',
			self::CHAIN_POISON_XSSLCLIENTVERIFY => 'X-SSL-Client-Verify',
			self::CHAIN_POISON_XSSLCLIENTDN => 'X-SSL-Client-DN',
			self::CHAIN_POISON_XFWDTLSCLIENTCERT => 'X-Forwarded-Tls-Client-Cert',
			self::CHAIN_POISON_XCLIENTCERTHDR => 'X-Client-Cert',
			self::CHAIN_POISON_SSLCLIENTCERT => 'SSL_CLIENT_CERT',
			self::CHAIN_POISON_SSLCLIENTDN => 'SSL_CLIENT_S_DN',
			self::CHAIN_POISON_XMSPRINCIPALNAME => 'X-MS-CLIENT-PRINCIPAL-NAME',
			self::CHAIN_POISON_XAMZNOIDCIDENTITY => 'X-Amzn-Oidc-Identity',
			self::CHAIN_POISON_XGOOGAUTHUSERID => 'X-Goog-Authenticated-User-Id',
			self::CHAIN_POISON_XAUTHREQPREF => 'X-Auth-Request-Preferred-Username',
			self::CHAIN_POISON_XREMOTEGROUPS => 'X-Remote-Groups',
			self::CHAIN_POISON_XAUTHREQROLES => 'X-Auth-Request-Roles',
			self::CHAIN_POISON_XAUTHREQTOKEN => 'X-Auth-Request-Access-Token',
			self::CHAIN_POISON_XAUTHREQIDTOKEN => 'X-Auth-Request-Id-Token',
			self::CHAIN_POISON_XFWDTOKEN => 'X-Forwarded-Access-Token',
			self::CHAIN_POISON_XFWDIDTOKEN => 'X-Forwarded-Id-Token',
			self::CHAIN_POISON_XSSLCLIENTSERIAL => 'X-SSL-Client-Serial',
			self::CHAIN_POISON_XSSLCLIENTIDN => 'X-SSL-Client-I-DN',
			self::CHAIN_POISON_XFWDCERTCHAIN => 'X-Forwarded-Client-Cert-Chain',
			self::CHAIN_POISON_XORIGEMAIL => 'X-Original-Email',
			self::CHAIN_POISON_XREMOTEEMAIL => 'X-Remote-Email',
			/* mTLS 证书指纹/SAN/DN 头同样可被客户端直接伪造，若应用按指纹做
			 * 白名单或按 SAN 做授权即可绕过，统一拒绝。 */
			self::CHAIN_POISON_XSSLCLIENTFPR => 'X-SSL-Client-Fingerprint',
			self::CHAIN_POISON_XSSLCLIENTCERTFPR => 'X-SSL-Client-Cert-Fingerprint',
			self::CHAIN_POISON_XCLIENTCERTFPR => 'X-Client-Cert-Fingerprint',
			self::CHAIN_POISON_XFWDCERTFPR => 'X-Forwarded-Client-Cert-Fingerprint',
			self::CHAIN_POISON_XSSLCLIENTSAN => 'X-SSL-Client-San',
			self::CHAIN_POISON_XCLIENTCERTDN => 'X-Client-Cert-DN',
			/* 认证代理身份头（Authelia/oauth2-proxy 体系）与刷新令牌头：应用若信任这些头
			 * 即可伪造登录身份或续期令牌，统一拒绝。 */
			self::CHAIN_POISON_REMOTEUSER => 'Remote-User',
			self::CHAIN_POISON_REMOTEEMAIL => 'Remote-Email',
			self::CHAIN_POISON_REMOTEGROUPS => 'Remote-Groups',
			self::CHAIN_POISON_XAUTHREQREFRESH => 'X-Auth-Request-Refresh-Token',
			self::CHAIN_POISON_XFWDREFRESH => 'X-Forwarded-Refresh-Token',
			/* 云平台/网关身份与证书头（IIS ARR / Cloudflare Access / GAE）：这些头在
			 * 对应平台由边缘写入，应用信任它们即可绕过认证或被伪造 cron 调用，直连
			 * 站点时客户端可任意伪造，统一拒绝。 */
			self::CHAIN_POISON_XARRCLIENTCERT => 'X-ARR-ClientCert',
			self::CHAIN_POISON_XARRCLIENTCERTCHAIN => 'X-ARR-ClientCertChain',
			self::CHAIN_POISON_CFACCESSEMAIL => 'Cf-Access-Authenticated-User-Email',
			self::CHAIN_POISON_CFACCESSUSERID => 'Cf-Access-Authenticated-User-Id',
			self::CHAIN_POISON_CFACCESSJWT => 'Cf-Access-Jwt-Assertion',
			self::CHAIN_POISON_XAPPENGINEEMAIL => 'X-Appengine-User-Email',
			self::CHAIN_POISON_XAPPENGINEUSERID => 'X-Appengine-User-Id',
			self::CHAIN_POISON_XAPPENGINECRON => 'X-Appengine-Cron',
			self::CHAIN_POISON_XAPPENGINEQUEUE => 'X-Appengine-QueueName',
			/* Azure App Service EasyAuth 其余身份头同样可被直连客户端伪造。 */
			self::CHAIN_POISON_XMSPRINCIPALIDP => 'X-MS-CLIENT-PRINCIPAL-IDP',
			self::CHAIN_POISON_XMSPRINCIPALAUTHTYP => 'X-MS-CLIENT-PRINCIPAL-AUTH-TYP',
			self::CHAIN_POISON_XMSPRINCIPALAUTHCLASS => 'X-MS-CLIENT-PRINCIPAL-AUTH-CLASS',
			self::CHAIN_POISON_XMSPRINCIPALCLAIMS => 'X-MS-CLIENT-PRINCIPAL-CLAIMS',
			/* Kong / API 网关消费者身份头：网关会按消费者写入这些头，后端应用若
			 * 信任它们做认证或限流，直连站点的客户端伪造即可越权，统一拒绝。 */
			self::CHAIN_POISON_XCONSUMERUSERNAME => 'X-Consumer-Username',
			self::CHAIN_POISON_XCONSUMERID => 'X-Consumer-ID',
			self::CHAIN_POISON_XCONSUMERCUSTOMID => 'X-Consumer-Custom-ID',
			self::CHAIN_POISON_XCREDENTIALUSERNAME => 'X-Credential-Username',
			self::CHAIN_POISON_XCREDENTIALIDENTIFIER => 'X-Credential-Identifier',
			self::CHAIN_POISON_XANONYMOUSCONSUMER => 'X-Anonymous-Consumer',
			/* Azure App Service EasyAuth 令牌存储头：平台会把第三方身份提供方
			 * 的 access/id/refresh token 通过请求头交给应用，直连客户端可任意
			 * 伪造，后端若据此调用上游 API 或校验身份即可越权，统一拒绝。 */
			self::CHAIN_POISON_XMSTOKENAADACCESS => 'X-MS-TOKEN-AAD-ACCESS-TOKEN',
			self::CHAIN_POISON_XMSTOKENAADID => 'X-MS-TOKEN-AAD-ID-TOKEN',
			self::CHAIN_POISON_XMSTOKENAADREFRESH => 'X-MS-TOKEN-AAD-REFRESH-TOKEN',
			self::CHAIN_POISON_XMSTOKENAADEXPIRES => 'X-MS-TOKEN-AAD-EXPIRES-ON',
			/* Vouch Proxy（oauth2 反向代理）身份头：应用信任 X-Vouch-User /
			 * X-Vouch-IdP-Email / groups 时直连伪造即可冒充已登录用户。 */
			self::CHAIN_POISON_XVOUCHUSER => 'X-Vouch-User',
			self::CHAIN_POISON_XVOUCHEMAIL => 'X-Vouch-IdP-Email',
			self::CHAIN_POISON_XVOUCHGROUPS => 'X-Vouch-IdP-Groups',
			self::CHAIN_POISON_XVOUCHACCESS => 'X-Vouch-IdP-AccessToken',
			self::CHAIN_POISON_XVOUCHID => 'X-Vouch-IdP-IdToken',
			/* Azure EasyAuth 其它身份提供方令牌存储头：与 AAD 令牌头同源，直连伪造
			 * 即可把伪造的第三方访问/刷新令牌交给后端。 */
			self::CHAIN_POISON_XMSTOKENFACEBOOKACCESS => 'X-MS-TOKEN-FACEBOOK-ACCESS-TOKEN',
			self::CHAIN_POISON_XMSTOKENGOOGLEACCESS => 'X-MS-TOKEN-GOOGLE-ACCESS-TOKEN',
			self::CHAIN_POISON_XMSTOKENTWITTERACCESS => 'X-MS-TOKEN-TWITTER-ACCESS-TOKEN',
			self::CHAIN_POISON_XMSTOKENTWITTERSECRET => 'X-MS-TOKEN-TWITTER-ACCESS-TOKEN-SECRET',
			self::CHAIN_POISON_XMSTOKENMSAACCESS => 'X-MS-TOKEN-MICROSOFTACCOUNT-ACCESS-TOKEN',
			self::CHAIN_POISON_XMSTOKENMSAREFRESH => 'X-MS-TOKEN-MICROSOFTACCOUNT-REFRESH-TOKEN',
			/* authentik 代理提供方身份头：应用信任这些头做 SSO 时直连伪造即可越权。 */
			self::CHAIN_POISON_XAUTHENTIKUSERNAME => 'X-Authentik-Username',
			self::CHAIN_POISON_XAUTHENTIKEMAIL => 'X-Authentik-Email',
			self::CHAIN_POISON_XAUTHENTIKGROUPS => 'X-Authentik-Groups',
			self::CHAIN_POISON_XAUTHENTIKUID => 'X-Authentik-Uid',
			self::CHAIN_POISON_XAUTHENTIKJWT => 'X-Authentik-Jwt',
			self::CHAIN_POISON_XAUTHENTIKNAME => 'X-Authentik-Name',
			/* Pomerium 代理身份与 JWT 断言头：同理拒绝直连伪造。 */
			self::CHAIN_POISON_XPOMERIUMEMAIL => 'X-Pomerium-Authenticated-User-Email',
			self::CHAIN_POISON_XPOMERIUMGROUPS => 'X-Pomerium-Authenticated-User-Groups',
			self::CHAIN_POISON_XPOMERIUMID => 'X-Pomerium-Authenticated-User-Id',
			self::CHAIN_POISON_XPOMERIUMJWT => 'X-Pomerium-Jwt-Assertion',
			/* 内部重定向/发送文件头：前端 nginx/Apache/lighttpd 会据此替换响应体或
			 * 重定向，客户端直连站点伪造即可绕过路径保护读取内部文件。 */
			self::CHAIN_POISON_XACCELREDIRECT => 'X-Accel-Redirect',
			self::CHAIN_POISON_XSENDFILE => 'X-Sendfile',
			self::CHAIN_POISON_XLIGHTTPDSCHEME => 'X-Lighttpd-Scheme',
			/* 其余代理/平台转发客户端地址与脚本路径头：伪造即可绕过 IP 限流与安全判定。 */
			self::CHAIN_POISON_XVERCELFORWARDED => 'X-Vercel-Forwarded-For',
			self::CHAIN_POISON_XVERCELPROXIED => 'X-Vercel-Proxied-For',
			self::CHAIN_POISON_XFWDFORORIGINAL => 'X-Forwarded-For-Original',
			self::CHAIN_POISON_XFWDPROXY => 'X-Forwarded-Proxy',
			self::CHAIN_POISON_XFWDBY => 'X-Forwarded-By',
			self::CHAIN_POISON_XFWDIP => 'X-Forwarded-IP',
			self::CHAIN_POISON_XFWDSCRIPTNAME => 'X-Forwarded-Script-Name',
			self::CHAIN_POISON_XFWDSERVERNAME => 'X-Forwarded-Server-Name',
			self::CHAIN_POISON_XISTIOATTRS => 'X-Istio-Attributes',
		);

		if ($this->ensureTable($access, $tableMap, self::TABLE_DENY, $poisonErrors)) {
			foreach ($poisonRules as $chainName => $headerName) {
				$poisonModels = array('acl_header' => array(
					'header' => $headerName,
					'regex' => 1,
					'nc' => 1,
					'val' => '.*',
				));

				if (!$access->findChain(self::TABLE_DENY, $chainName)) {
					if ($access->addChain(self::TABLE_DENY, array(
						'action' => 'deny',
						'name' => $chainName,
					), $poisonModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = '污染头拦截规则写入失败: ' . $headerName;
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, array(
						'action' => 'deny',
						'name' => $chainName,
					), $poisonModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = '污染头拦截规则更新失败: ' . $headerName;
					}
				}
			}

			/* X-Forwarded-Host 污染校验：请求头缺席时放行；存在时必须匹配绑定域名
			 * 白名单（与 Host 白名单同口径），否则拒绝，防止伪造转发 Host 污染
			 * 绝对 URL/缓存键/路由。无域名或泛域名站点跳过以避免误封。 */
			if (empty($poisonErrors) && $hostPattern !== '') {
				$xfwdArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XFWDHOST);
				$xfwdModels = array(
					'acl_header#present' => array(
						'header' => 'X-Forwarded-Host',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Forwarded-Host',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => $hostPattern,
					),
				);
				$xfwdExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFWDHOST);

				if (!$xfwdExists) {
					if ($access->addChain(self::TABLE_DENY, $xfwdArr, $xfwdModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Host 污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $xfwdArr, $xfwdModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Host 污染校验规则更新失败';
					}
				}
			}
			else if (empty($poisonErrors) && $hostPattern === ''
				&& isset($tableMap[self::TABLE_DENY])
				&& $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFWDHOST)) {
				if ($access->delChainByName(self::TABLE_DENY, self::CHAIN_POISON_XFWDHOST)) {
					$poisonAdded = true;
				}
				else {
					$poisonErrors[] = '移除旧 X-Forwarded-Host 污染校验失败';
				}
			}

			/* X-Forwarded-Proto 协议污染校验：头部缺席放行；存在时仅允许
			 * http/https/ws/wss（支持代理逗号列表），防止伪造协议影响绝对 URL、
			 * Secure Cookie、HTTPS 跳转或缓存键。 */
			if (empty($poisonErrors)) {
				$protoArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XFWDPROTO);
				$protoModels = array(
					'acl_header#present' => array(
						'header' => 'X-Forwarded-Proto',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Forwarded-Proto',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^(?:https?|wss?)(?:[[:space:]]*,[[:space:]]*(?:https?|wss?))*$',
					),
				);
				$protoExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFWDPROTO);

				if (!$protoExists) {
					if ($access->addChain(self::TABLE_DENY, $protoArr, $protoModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Proto 污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $protoArr, $protoModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Proto 污染校验规则更新失败';
					}
				}
			}

			/* X-Forwarded-Port 端口污染校验：头部缺席放行；存在时仅允许
			 * 1-65535 合法端口（支持代理逗号列表），防止伪造端口污染绝对 URL、
			 * 跳转地址或缓存键。 */
			if (empty($poisonErrors)) {
				$portNum = '(?:[1-9][0-9]{0,3}|[1-5][0-9]{4}|6[0-4][0-9]{3}|65[0-4][0-9]{2}|655[0-2][0-9]|6553[0-5])';
				$portArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XFWDPORT);
				$portModels = array(
					'acl_header#present' => array(
						'header' => 'X-Forwarded-Port',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Forwarded-Port',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^' . $portNum . '(?:[[:space:]]*,[[:space:]]*' . $portNum . ')*$',
					),
				);
				$portExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFWDPORT);

				if (!$portExists) {
					if ($access->addChain(self::TABLE_DENY, $portArr, $portModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Port 污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $portArr, $portModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Port 污染校验规则更新失败';
					}
				}
			}

			/* X-Forwarded-Scheme 协议污染校验：与 X-Forwarded-Proto 同口径，
			 * 头部缺席放行，存在时仅允许 http/https/ws/wss 及代理逗号列表。 */
			if (empty($poisonErrors)) {
				$schemeArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XFWDSSCHEME);
				$schemeModels = array(
					'acl_header#present' => array(
						'header' => 'X-Forwarded-Scheme',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Forwarded-Scheme',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^(?:https?|wss?)(?:[[:space:]]*,[[:space:]]*(?:https?|wss?))*$',
					),
				);
				$schemeExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFWDSSCHEME);

				if (!$schemeExists) {
					if ($access->addChain(self::TABLE_DENY, $schemeArr, $schemeModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Scheme 污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $schemeArr, $schemeModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Scheme 污染校验规则更新失败';
					}
				}
			}

			/* X-Forwarded-Ssl 布尔值污染校验：部分框架按该头判定 HTTPS，
			 * 仅允许 on/off/true/false/1/0，拒绝拼接值污染 TLS 判定。 */
			if (empty($poisonErrors)) {
				$sslArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XFWDSSL);
				$sslModels = array(
					'acl_header#present' => array(
						'header' => 'X-Forwarded-Ssl',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Forwarded-Ssl',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^(?:on|off|true|false|1|0)$',
					),
				);
				$sslExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFWDSSL);

				if (!$sslExists) {
					if ($access->addChain(self::TABLE_DENY, $sslArr, $sslModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Ssl 污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $sslArr, $sslModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Ssl 污染校验规则更新失败';
					}
				}
			}

			/* X-Forwarded-Prefix 前缀污染校验：部分框架按该头重写基础路径，
			 * 仅允许以 / 开头、无点段/编码/查询串的纯路径前缀，拒绝 //host、
			 * ../ 穿越、%2e%2e 编码与查询串拼接污染跳转或缓存键。 */
			if (empty($poisonErrors)) {
				$prefixSeg = '(?:[A-Za-z0-9_:@-][A-Za-z0-9._:@-]*|\.[A-Za-z0-9_:@-][A-Za-z0-9._:@-]*)';
				$prefixArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XFWDPREFIX);
				$prefixModels = array(
					'acl_header#present' => array(
						'header' => 'X-Forwarded-Prefix',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Forwarded-Prefix',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^(?:/' . $prefixSeg . ')*/?$',
					),
				);
				$prefixExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFWDPREFIX);

				if (!$prefixExists) {
					if ($access->addChain(self::TABLE_DENY, $prefixArr, $prefixModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Prefix 污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $prefixArr, $prefixModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Prefix 污染校验规则更新失败';
					}
				}
			}

			/* X-Forwarded-Protocol 协议污染校验：部分代理使用该别名头传递协议，
			 * 与 X-Forwarded-Proto 同口径，缺头放行、仅允许 http/https/ws/wss 列表。 */
			if (empty($poisonErrors)) {
				$protocolArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XFWDPROTOCOL);
				$protocolModels = array(
					'acl_header#present' => array(
						'header' => 'X-Forwarded-Protocol',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Forwarded-Protocol',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^(?:https?|wss?)(?:[[:space:]]*,[[:space:]]*(?:https?|wss?))*$',
					),
				);
				$protocolExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFWDPROTOCOL);

				if (!$protocolExists) {
					if ($access->addChain(self::TABLE_DENY, $protocolArr, $protocolModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Protocol 污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $protocolArr, $protocolModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Protocol 污染校验规则更新失败';
					}
				}
			}

			/* Front-End-Https 布尔值污染校验：部分反向代理/框架按该头判定 HTTPS，
			 * 仅允许 on/off/true/false/1/0，拒绝拼接值污染 TLS 判定。 */
			if (empty($poisonErrors)) {
				$fehArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_FRONTENDHTTPS);
				$fehModels = array(
					'acl_header#present' => array(
						'header' => 'Front-End-Https',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'Front-End-Https',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^(?:on|off|true|false|1|0)$',
					),
				);
				$fehExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_FRONTENDHTTPS);

				if (!$fehExists) {
					if ($access->addChain(self::TABLE_DENY, $fehArr, $fehModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'Front-End-Https 污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $fehArr, $fehModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'Front-End-Https 污染校验规则更新失败';
					}
				}
			}

			/* X-Forwarded-Path 路径前缀污染校验：部分框架/网关按该头重写请求路径，
			 * 与 X-Forwarded-Prefix 同口径，缺头放行，仅允许无点段/编码/查询串的安全路径。 */
			if (empty($poisonErrors)) {
				$fwdPathSeg = '(?:[A-Za-z0-9_:@-][A-Za-z0-9._:@-]*|\.[A-Za-z0-9_:@-][A-Za-z0-9._:@-]*)';
				$fwdPathArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XFWDPATH);
				$fwdPathModels = array(
					'acl_header#present' => array(
						'header' => 'X-Forwarded-Path',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Forwarded-Path',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^(?:/' . $fwdPathSeg . ')*/?$',
					),
				);
				$fwdPathExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFWDPATH);

				if (!$fwdPathExists) {
					if ($access->addChain(self::TABLE_DENY, $fwdPathArr, $fwdPathModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Path 污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $fwdPathArr, $fwdPathModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Path 污染校验规则更新失败';
					}
				}
			}

			/* X-Real-IP 地址污染校验：仅允许合法 IPv4/IPv6（支持代理逗号列表），
			 * 拒绝任意字符串污染日志、ACL 与限速键。 */
			if (empty($poisonErrors)) {
				$realOct = '(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])';
				$realIpv4 = $realOct . '(?:\.' . $realOct . '){3}';
				$realIpv6 = '(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}|\[[0-9A-Fa-f:]{2,39}\]';
				$realIpItem = '(?:' . $realIpv4 . '|' . $realIpv6 . ')';
				$realIpArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XREALIP);
				$realIpModels = array(
					'acl_header#present' => array(
						'header' => 'X-Real-IP',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Real-IP',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^' . $realIpItem . '(?:[[:space:]]*,[[:space:]]*' . $realIpItem . ')*$',
					),
				);
				$realIpExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XREALIP);

				if (!$realIpExists) {
					if ($access->addChain(self::TABLE_DENY, $realIpArr, $realIpModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Real-IP 污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $realIpArr, $realIpModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Real-IP 污染校验规则更新失败';
					}
				}
			}

			/* X-Forwarded-Server 主机语法污染校验：仅允许合法主机名/IP 与 1-65535 端口
			 * 及代理逗号列表，拒绝路径、空白、分号或协议拼接污染路由与日志。 */
			if (empty($poisonErrors)) {
				$srvPort = '(?:[1-9][0-9]{0,3}|[1-5][0-9]{4}|6[0-4][0-9]{3}|65[0-4][0-9]{2}|655[0-2][0-9]|6553[0-5])';
				$srvItem = '(?:[A-Za-z0-9](?:[A-Za-z0-9._-]{0,251}[A-Za-z0-9])?(?::' . $srvPort . ')?|\[[0-9A-Fa-f:]+\](?::' . $srvPort . ')?)';
				$srvArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XFWDSRV);
				$srvModels = array(
					'acl_header#present' => array(
						'header' => 'X-Forwarded-Server',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Forwarded-Server',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^' . $srvItem . '(?:[[:space:]]*,[[:space:]]*' . $srvItem . ')*$',
					),
				);
				$srvExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFWDSRV);

				if (!$srvExists) {
					if ($access->addChain(self::TABLE_DENY, $srvArr, $srvModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Server 污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $srvArr, $srvModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-Server 污染校验规则更新失败';
					}
				}
			}

			/* X-Forwarded-For 地址列表污染校验：仅允许合法 IPv4/IPv6（可带 1-65535 端口）、
			 * 代理逗号列表与 unknown，拒绝任意字符串污染日志、ACL 与限速键。 */
			if (empty($poisonErrors)) {
				$xffOct = '(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])';
				$xffIpv4 = $xffOct . '(?:\.' . $xffOct . '){3}';
				$xffIpv6 = '(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}|\[[0-9A-Fa-f:]{2,39}\]';
				$xffPortNum = '(?:[1-9][0-9]{0,3}|[1-5][0-9]{4}|6[0-4][0-9]{3}|65[0-4][0-9]{2}|655[0-2][0-9]|6553[0-5])';
				$xffItem = '(?:unknown|(?:' . $xffIpv4 . '|' . $xffIpv6 . ')(?::' . $xffPortNum . ')?)';
				$xffArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XFF);
				$xffModels = array(
					'acl_header#present' => array(
						'header' => 'X-Forwarded-For',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Forwarded-For',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^' . $xffItem . '(?:[[:space:]]*,[[:space:]]*' . $xffItem . ')*$',
					),
				);
				$xffExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFF);

				if (!$xffExists) {
					if ($access->addChain(self::TABLE_DENY, $xffArr, $xffModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-For 污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $xffArr, $xffModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded-For 污染校验规则更新失败';
					}
				}
			}

			/* X-Client-IP / Client-IP 客户端地址头污染校验：部分框架/代理按这两个
			 * 别名头判定来源 IP，仅允许合法 IPv4/IPv6（可带端口）、逗号列表与 unknown，
			 * 拒绝任意字符串污染日志、IP 白名单与限速键。 */
			$clientIpHeaders = array(
				self::CHAIN_POISON_XCLIENTIP => 'X-Client-IP',
				self::CHAIN_POISON_CLIENTIP => 'Client-IP',
			);

			if (empty($poisonErrors)) {
				$cipOct = '(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])';
				$cipIpv4 = $cipOct . '(?:\.' . $cipOct . '){3}';
				$cipIpv6 = '(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}|\[[0-9A-Fa-f:]{2,39}\]';
				$cipPort = '(?:[1-9][0-9]{0,3}|[1-5][0-9]{4}|6[0-4][0-9]{3}|65[0-4][0-9]{2}|655[0-2][0-9]|6553[0-5])';
				$cipItem = '(?:unknown|(?:' . $cipIpv4 . '|' . $cipIpv6 . ')(?::' . $cipPort . ')?)';
				$cipVal = '^' . $cipItem . '(?:[[:space:]]*,[[:space:]]*' . $cipItem . ')*$';

				foreach ($clientIpHeaders as $chainName => $headerName) {
					$cipArr = array('action' => 'deny', 'name' => $chainName);
					$cipModels = array(
						'acl_header#present' => array(
							'header' => $headerName,
							'regex' => 1,
							'nc' => 1,
							'val' => '.*',
						),
						'acl_header#allow' => array(
							'header' => $headerName,
							'revers' => 1,
							'regex' => 1,
							'nc' => 1,
							'val' => $cipVal,
						),
					);
					$cipExists = $access->findChain(self::TABLE_DENY, $chainName);

					if (!$cipExists) {
						if ($access->addChain(self::TABLE_DENY, $cipArr, $cipModels)) {
							$poisonAdded = true;
						}
						else {
							$poisonErrors[] = $headerName . ' 污染校验规则写入失败';
							break;
						}
					}
					else if ($needRefresh) {
						if ($access->editChain(self::TABLE_DENY, $cipArr, $cipModels)) {
							$poisonAdded = true;
						}
						else {
							$poisonErrors[] = $headerName . ' 污染校验规则更新失败';
							break;
						}
					}
				}
			}

			/* CDN/云网关客户端 IP 头污染校验：True-Client-IP / CF-Connecting-IP /
			 * Fastly-Client-IP / X-Cluster-Client-IP 常被应用用于来源 IP 判定，
			 * 缺头放行，存在时仅允许合法 IPv4/IPv6（支持代理逗号列表），拒绝任意
			 * 字符串污染日志、ACL、限速键与缓存键。 */
			$cdnIpHeaders = array(
				self::CHAIN_POISON_TRUECLIENTIP => 'True-Client-IP',
				self::CHAIN_POISON_CFCONNECTINGIP => 'CF-Connecting-IP',
				self::CHAIN_POISON_FASTLYCLIENTIP => 'Fastly-Client-IP',
				self::CHAIN_POISON_XCLUSTERCLIENTIP => 'X-Cluster-Client-IP',
				self::CHAIN_POISON_XAZURECLIENTIP => 'X-Azure-ClientIP',
				self::CHAIN_POISON_XENVOYEXTERNALADDR => 'X-Envoy-External-Address',
				self::CHAIN_POISON_CFCONNECTINGIPV6 => 'CF-Connecting-IPv6',
			);

			if (empty($poisonErrors)) {
				$cdnIpItem = '(?:' . $cipIpv4 . '|' . $cipIpv6 . ')';
				$cdnIpVal = '^' . $cdnIpItem . '(?:[[:space:]]*,[[:space:]]*' . $cdnIpItem . ')*$';

				foreach ($cdnIpHeaders as $cdnChain => $cdnHeader) {
					$cdnArr = array('action' => 'deny', 'name' => $cdnChain);
					$cdnModels = array(
						'acl_header#present' => array(
							'header' => $cdnHeader,
							'regex' => 1,
							'nc' => 1,
							'val' => '.*',
						),
						'acl_header#allow' => array(
							'header' => $cdnHeader,
							'revers' => 1,
							'regex' => 1,
							'nc' => 1,
							'val' => $cdnIpVal,
						),
					);
					$cdnExists = $access->findChain(self::TABLE_DENY, $cdnChain);

					if (!$cdnExists) {
						if ($access->addChain(self::TABLE_DENY, $cdnArr, $cdnModels)) {
							$poisonAdded = true;
						}
						else {
							$poisonErrors[] = $cdnHeader . ' 污染校验规则写入失败';
							break;
						}
					}
					else if ($needRefresh) {
						if ($access->editChain(self::TABLE_DENY, $cdnArr, $cdnModels)) {
							$poisonAdded = true;
						}
						else {
							$poisonErrors[] = $cdnHeader . ' 污染校验规则更新失败';
							break;
						}
					}
				}
			}

			/* Forwarded（RFC 7239）转发头污染校验：仅允许标准主机/协议/IPv6/端口与
			 * 引号包裹值的字符集，拒绝尖括号、斜杠、花括号、百分号编码等载荷污染
			 * 路由、绝对 URL 与缓存键。 */
			if (empty($poisonErrors)) {
				$fwdArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_FORWARDED);
				$fwdModels = array(
					'acl_header#present' => array(
						'header' => 'Forwarded',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'Forwarded',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^[A-Za-z0-9._:\[\],;=\x22 -]{1,512}$',
					),
				);
				$fwdExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_FORWARDED);

				if (!$fwdExists) {
					if ($access->addChain(self::TABLE_DENY, $fwdArr, $fwdModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'Forwarded 转发头污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $fwdArr, $fwdModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'Forwarded 转发头污染校验规则更新失败';
					}
				}
			}

			/* X-Forwarded（RFC 7239 的旧别名，部分代理/框架拼写不标准）污染校验：
			 * 与 Forwarded 同口径，仅允许主机/协议/IPv6/端口与引号包裹值字符集，
			 * 拒绝尖括号、斜杠、花括号、百分号编码等载荷污染路由、绝对 URL 与缓存键。 */
			if (empty($poisonErrors)) {
				$xfwdArr = array('action' => 'deny', 'name' => self::CHAIN_POISON_XFORWARDED);
				$xfwdModels = array(
					'acl_header#present' => array(
						'header' => 'X-Forwarded',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => 'X-Forwarded',
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^[A-Za-z0-9._:\[\],;=\x22 -]{1,512}$',
					),
				);
				$xfwdExists = $access->findChain(self::TABLE_DENY, self::CHAIN_POISON_XFORWARDED);

				if (!$xfwdExists) {
					if ($access->addChain(self::TABLE_DENY, $xfwdArr, $xfwdModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded 转发头污染校验规则写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_DENY, $xfwdArr, $xfwdModels)) {
						$poisonAdded = true;
					}
					else {
						$poisonErrors[] = 'X-Forwarded 转发头污染校验规则更新失败';
					}
				}
			}

			if (empty($poisonErrors)) {
				$mount = $this->ensureMount($access, self::TABLE_DENY, $poisonErrors);

				if ($mount === false) {
					$poisonErrors[] = '挂载污染头拦截表失败';
				}
				else if ($mount === 'added') {
					$poisonAdded = true;
				}
			}
		}

		if (!empty($poisonErrors)) {
			$res['errors'] = array_merge($res['errors'], $poisonErrors);
			$this->applyFeatureState($res, 'poison_headers', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'poison_headers', $poisonAdded ? 'applied' : 'skipped');
		}

		/* ── 10. 响应/请求缓存防污染 ──────────────────────────────
		 * 响应带 Set-Cookie 禁止共享缓存；请求携带 Cookie 的动态访问同样
		 * 绕过共享缓存（静态资源后缀除外），防止个性化响应写入共享缓存后
		 * 被其他访客读取（缓存投毒/用户数据串号）。 */
		$cacheErrors = array();
		$cacheAdded = false;
		$respAccess = new Access($vhost, 'response');
		$cacheModels = array(
			'acl_header' => array(
				'header' => 'Set-Cookie',
				'regex' => 1,
				'nc' => 1,
				'val' => '.*',
			),
			'mark_response_flag' => array('flagvalue' => 'nocache,nodiskcache,'),
		);

		if (!$respAccess->findChain('BEGIN', self::CHAIN_CACHE_GUARD)) {
			if ($respAccess->addChain('BEGIN', array(
				'action' => 'continue',
				'name' => self::CHAIN_CACHE_GUARD,
			), $cacheModels)) {
				$cacheAdded = true;
			}
			else {
				$cacheErrors[] = 'Set-Cookie 防缓存响应链写入失败';
			}
		}
		else if ($needRefresh) {
			if ($respAccess->editChain('BEGIN', array(
				'action' => 'continue',
				'name' => self::CHAIN_CACHE_GUARD,
			), $cacheModels)) {
				$cacheAdded = true;
			}
			else {
				$cacheErrors[] = 'Set-Cookie 防缓存响应链更新失败';
			}
		}

		if (empty($cacheErrors)) {
			if ($this->ensureTable($access, $tableMap, self::TABLE_LIMIT, $cacheErrors)) {
				$reqCacheModels = array(
					'acl_header' => array(
						'header' => 'Cookie',
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_file_ext' => array(
						'revers' => 1,
						'icase' => 1,
						'split' => '|',
						'v' => self::STATIC_EXTS,
					),
					'mark_flag' => array('no_cache' => 1, 'no_disk_cache' => 1),
				);

				if (!$access->findChain(self::TABLE_LIMIT, self::CHAIN_REQ_COOKIE_NOCACHE)) {
					if ($access->addChain(self::TABLE_LIMIT, array(
						'action' => 'continue',
						'name' => self::CHAIN_REQ_COOKIE_NOCACHE,
					), $reqCacheModels)) {
						$cacheAdded = true;
					}
					else {
						$cacheErrors[] = 'Cookie 防缓存污染请求链写入失败';
					}
				}
				else if ($needRefresh) {
					if ($access->editChain(self::TABLE_LIMIT, array(
						'action' => 'continue',
						'name' => self::CHAIN_REQ_COOKIE_NOCACHE,
					), $reqCacheModels)) {
						$cacheAdded = true;
					}
					else {
						$cacheErrors[] = 'Cookie 防缓存污染请求链更新失败';
					}
				}

				if (empty($cacheErrors)) {
					$authCacheModels = array(
						'acl_header' => array(
							'header' => 'Authorization',
							'regex' => 1,
							'nc' => 1,
							'val' => '.*',
						),
						'acl_file_ext' => array(
							'revers' => 1,
							'icase' => 1,
							'split' => '|',
							'v' => self::STATIC_EXTS,
						),
						'mark_flag' => array('no_cache' => 1, 'no_disk_cache' => 1),
					);

					if (!$access->findChain(self::TABLE_LIMIT, self::CHAIN_REQ_AUTH_NOCACHE)) {
						if ($access->addChain(self::TABLE_LIMIT, array(
							'action' => 'continue',
							'name' => self::CHAIN_REQ_AUTH_NOCACHE,
						), $authCacheModels)) {
							$cacheAdded = true;
						}
						else {
							$cacheErrors[] = 'Authorization 防缓存污染请求链写入失败';
						}
					}
					else if ($needRefresh) {
						if ($access->editChain(self::TABLE_LIMIT, array(
							'action' => 'continue',
							'name' => self::CHAIN_REQ_AUTH_NOCACHE,
						), $authCacheModels)) {
							$cacheAdded = true;
						}
						else {
							$cacheErrors[] = 'Authorization 防缓存污染请求链更新失败';
						}
					}
				}

				if (empty($cacheErrors)) {
					$mount = $this->ensureMount($access, self::TABLE_LIMIT, $cacheErrors);

					if ($mount === false) {
						$cacheErrors[] = '挂载 Cookie 防缓存污染表失败';
					}
					else if ($mount === 'added') {
						$cacheAdded = true;
					}
				}
			}
		}

		if (!empty($cacheErrors)) {
			$res['errors'] = array_merge($res['errors'], $cacheErrors);
			$this->applyFeatureState($res, 'cache_guard', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'cache_guard', $cacheAdded ? 'applied' : 'skipped');
		}

		/* ── 11. 防国内屏蔽/抗劫持（HSTS + 隐藏指纹 + 安全响应头 + 可选 HTTPS 跳转）──
		 * 明文 HTTP 易被运营商/中间链路劫持插广告、按 URL 关键词阻断；HSTS 与
		 * HTTP→HTTPS 跳转让浏览器后续只走加密信道。移除 Server/X-Powered-By
		 * 降低版本指纹定位；补充 nosniff/Referrer-Policy 防 MIME 嗅探与跨站泄露。 */
		$blockErrors = array();
		$blockAdded = false;
		$hstsModels = array(
			'mark_add_header' => array(
				'attr' => 'Strict-Transport-Security',
				'val' => 'max-age=31536000',
				'force' => 0,
			),
		);

		if (!$respAccess->findChain('BEGIN', self::CHAIN_RESP_HSTS)) {
			if ($respAccess->addChain('BEGIN', array(
				'action' => 'continue',
				'name' => self::CHAIN_RESP_HSTS,
			), $hstsModels)) {
				$blockAdded = true;
			}
			else {
				$blockErrors[] = 'HSTS 防劫持响应链写入失败';
			}
		}
		else if ($needRefresh) {
			if ($respAccess->editChain('BEGIN', array(
				'action' => 'continue',
				'name' => self::CHAIN_RESP_HSTS,
			), $hstsModels)) {
				$blockAdded = true;
			}
			else {
				$blockErrors[] = 'HSTS 防劫持响应链更新失败';
			}
		}

		$hardModels = array(
			'mark_remove_header#server' => array('attr' => 'Server', 'val' => '.*'),
			'mark_remove_header#xpowered' => array('attr' => 'X-Powered-By', 'val' => '.*'),
			'mark_remove_header#aspnet' => array('attr' => 'X-AspNet-Version', 'val' => '.*'),
			'mark_remove_header#aspnetmvc' => array('attr' => 'X-AspNetMvc-Version', 'val' => '.*'),
			'mark_remove_header#generator' => array('attr' => 'X-Generator', 'val' => '.*'),
			'mark_remove_header#runtime' => array('attr' => 'X-Runtime', 'val' => '.*'),
			'mark_remove_header#xdebugtoken' => array('attr' => 'X-Debug-Token', 'val' => '.*'),
			'mark_remove_header#xdebugtokenlink' => array('attr' => 'X-Debug-Token-Link', 'val' => '.*'),
			'mark_remove_header#backendserver' => array('attr' => 'X-Backend-Server', 'val' => '.*'),
			'mark_remove_header#servedby' => array('attr' => 'X-Served-By', 'val' => '.*'),
			'mark_remove_header#varnish' => array('attr' => 'X-Varnish', 'val' => '.*'),
			'mark_remove_header#drupalcache' => array('attr' => 'X-Drupal-Cache', 'val' => '.*'),
			'mark_remove_header#pingback' => array('attr' => 'X-Pingback', 'val' => '.*'),
			'mark_remove_header#xcache' => array('attr' => 'X-Cache', 'val' => '.*'),
			'mark_remove_header#xcachelookup' => array('attr' => 'X-Cache-Lookup', 'val' => '.*'),
			'mark_remove_header#proxycache' => array('attr' => 'X-Proxy-Cache', 'val' => '.*'),
			'mark_remove_header#fastcgicache' => array('attr' => 'X-FastCGI-Cache', 'val' => '.*'),
			'mark_remove_header#xcachestatus' => array('attr' => 'X-Cache-Status', 'val' => '.*'),
			'mark_remove_header#xcachekey' => array('attr' => 'X-Cache-Key', 'val' => '.*'),
			'mark_remove_header#xcachehits' => array('attr' => 'X-Cache-Hits', 'val' => '.*'),
			'mark_remove_header#xupstream' => array('attr' => 'X-Upstream', 'val' => '.*'),
			'mark_remove_header#xupstreamaddr' => array('attr' => 'X-Upstream-Addr', 'val' => '.*'),
			'mark_add_header#nosniff' => array(
				'attr' => 'X-Content-Type-Options',
				'val' => 'nosniff',
				'force' => 0,
			),
			'mark_add_header#referrer' => array(
				'attr' => 'Referrer-Policy',
				'val' => 'strict-origin-when-cross-origin',
				'force' => 0,
			),
			'mark_add_header#frame' => array(
				'attr' => 'X-Frame-Options',
				'val' => 'SAMEORIGIN',
				'force' => 0,
			),
			'mark_add_header#xss' => array(
				'attr' => 'X-XSS-Protection',
				'val' => '0',
				'force' => 0,
			),
			'mark_add_header#crossdomain' => array(
				'attr' => 'X-Permitted-Cross-Domain-Policies',
				'val' => 'none',
				'force' => 0,
			),
			'mark_add_header#permissions' => array(
				'attr' => 'Permissions-Policy',
				'val' => 'geolocation=(), microphone=(), camera=(), payment=(), usb=(), magnetometer=(), gyroscope=(), accelerometer=(), interest-cohort=(), browsing-topics=(), attribution-reporting=(), join-ad-interest-group=(), run-ad-auction=(), private-state-token-issuance=(), private-state-token-redemption=(), serial=(), bluetooth=(), nfc=(), identity-credentials-get=(), otp-credentials=()',
				'force' => 0,
			),
			'mark_add_header#csp' => array(
				'attr' => 'Content-Security-Policy',
				'val' => "frame-ancestors 'self'; base-uri 'self'; object-src 'none'; upgrade-insecure-requests; block-all-mixed-content",
				'force' => 0,
			),
			'mark_add_header#coop' => array(
				'attr' => 'Cross-Origin-Opener-Policy',
				'val' => 'same-origin-allow-popups',
				'force' => 0,
			),
			'mark_add_header#dnsprefetch' => array(
				'attr' => 'X-DNS-Prefetch-Control',
				'val' => 'off',
				'force' => 0,
			),
			'mark_add_header#oac' => array(
				'attr' => 'Origin-Agent-Cluster',
				'val' => '?1',
				'force' => 0,
			),
			'mark_add_header#download' => array(
				'attr' => 'X-Download-Options',
				'val' => 'noopen',
				'force' => 0,
			),
			'mark_remove_header#via' => array('attr' => 'Via', 'val' => '.*'),
			'mark_remove_header#appctx' => array('attr' => 'X-Application-Context', 'val' => '.*'),
			'mark_remove_header#envoytime' => array('attr' => 'X-Envoy-Upstream-Service-Time', 'val' => '.*'),
			'mark_add_header#corp' => array(
				'attr' => 'Cross-Origin-Resource-Policy',
				'val' => 'same-site',
				'force' => 0,
			),
			'mark_remove_header#pagespeed' => array('attr' => 'X-Page-Speed', 'val' => '.*'),
			'mark_remove_header#modpagespeed' => array('attr' => 'X-Mod-Pagespeed', 'val' => '.*'),
			'mark_remove_header#backend' => array('attr' => 'X-Backend', 'val' => '.*'),
			'mark_remove_header#sourcefiles' => array('attr' => 'X-SourceFiles', 'val' => '.*'),
			'mark_remove_header#servertiming' => array('attr' => 'Server-Timing', 'val' => '.*'),
			'mark_remove_header#xexception' => array('attr' => 'X-Exception', 'val' => '.*'),
			'mark_remove_header#xexceptionmsg' => array('attr' => 'X-Exception-Message', 'val' => '.*'),
			'mark_remove_header#xstacktrace' => array('attr' => 'X-Stacktrace', 'val' => '.*'),
			'mark_remove_header#xstacktrace2' => array('attr' => 'X-Stack-Trace', 'val' => '.*'),
			'mark_remove_header#xdebug' => array('attr' => 'X-Debug', 'val' => '.*'),
			'mark_remove_header#xdebugmsg' => array('attr' => 'X-Debug-Message', 'val' => '.*'),
			'mark_remove_header#xdebugexception' => array('attr' => 'X-Debug-Exception', 'val' => '.*'),
			'mark_remove_header#xexceptionclass' => array('attr' => 'X-Exception-Class', 'val' => '.*'),
			'mark_remove_header#xerrormessage' => array('attr' => 'X-Error-Message', 'val' => '.*'),
			'mark_remove_header#xphpoblevel' => array('attr' => 'X-Php-Ob-Level', 'val' => '.*'),
			'mark_remove_header#xdebugtrace' => array('attr' => 'X-Debug-Trace', 'val' => '.*'),
			'mark_remove_header#xexceptiontrace' => array('attr' => 'X-Exception-Trace', 'val' => '.*'),
			'mark_remove_header#xerrorstack' => array('attr' => 'X-Error-Stack', 'val' => '.*'),
			'mark_remove_header#xphperror' => array('attr' => 'X-Php-Error', 'val' => '.*'),
			'mark_remove_header#xphperrormsg' => array('attr' => 'X-Php-Error-Message', 'val' => '.*'),
			'mark_remove_header#xphperrorfile' => array('attr' => 'X-Php-Error-File', 'val' => '.*'),
			'mark_remove_header#xphperrorline' => array('attr' => 'X-Php-Error-Line', 'val' => '.*'),
			'mark_remove_header#xdebuginfo' => array('attr' => 'X-Debug-Info', 'val' => '.*'),
			'mark_remove_header#xdebugid' => array('attr' => 'X-Debug-Id', 'val' => '.*'),
			'mark_remove_header#xdebugdata' => array('attr' => 'X-Debug-Data', 'val' => '.*'),
			'mark_remove_header#xphpversion' => array('attr' => 'X-Php-Version', 'val' => '.*'),
			'mark_remove_header#xphpsapi' => array('attr' => 'X-Php-Sapi', 'val' => '.*'),
			'mark_remove_header#xexceptionfile' => array('attr' => 'X-Exception-File', 'val' => '.*'),
			'mark_remove_header#xexceptionline' => array('attr' => 'X-Exception-Line', 'val' => '.*'),
		);

		if (empty($blockErrors) && !$respAccess->findChain('BEGIN', self::CHAIN_RESP_HARDENING)) {
			if ($respAccess->addChain('BEGIN', array(
				'action' => 'continue',
				'name' => self::CHAIN_RESP_HARDENING,
			), $hardModels)) {
				$blockAdded = true;
			}
			else {
				$blockErrors[] = '隐藏服务器指纹/安全响应头链写入失败';
			}
		}
		else if (empty($blockErrors) && $needRefresh) {
			if ($respAccess->editChain('BEGIN', array(
				'action' => 'continue',
				'name' => self::CHAIN_RESP_HARDENING,
			), $hardModels)) {
				$blockAdded = true;
			}
			else {
				$blockErrors[] = '隐藏服务器指纹/安全响应头链更新失败';
			}
		}

		if (empty($blockErrors)) {
			$hasSsl = $this->siteHasSsl($vhost);
			$redirExists = $access->findChain(self::TABLE_BEGIN, self::CHAIN_HTTPS_REDIRECT);
			$redirModels = array('mark_url_rewrite' => array(
				'url' => '^http://(.*)$',
				'dst' => 'https://$1',
				'nc' => '1',
				'code' => '301',
			));

			if ($hasSsl && !$redirExists) {
				if ($access->addChain(self::TABLE_BEGIN, array(
					'action' => 'continue',
					'name' => self::CHAIN_HTTPS_REDIRECT,
				), $redirModels)) {
					$blockAdded = true;
				}
				else {
					$blockErrors[] = 'HTTP→HTTPS 强制跳转链写入失败';
				}
			}
			else if ($hasSsl && $needRefresh && $redirExists) {
				if ($access->editChain(self::TABLE_BEGIN, array(
					'action' => 'continue',
					'name' => self::CHAIN_HTTPS_REDIRECT,
				), $redirModels)) {
					$blockAdded = true;
				}
				else {
					$blockErrors[] = 'HTTP→HTTPS 强制跳转链更新失败';
				}
			}
			else if (!$hasSsl && $redirExists) {
				/* 站点关闭 SSL 端口后移除旧强制跳转，避免 HTTP 访客被跳到不可达的 443。 */
				if ($access->delChainByName(self::TABLE_BEGIN, self::CHAIN_HTTPS_REDIRECT)) {
					$blockAdded = true;
				}
				else {
					$blockErrors[] = '清理失效 HTTP→HTTPS 强制跳转链失败';
				}
			}
		}

		if (!empty($blockErrors)) {
			$res['errors'] = array_merge($res['errors'], $blockErrors);
			$this->applyFeatureState($res, 'anti_block', 'failed');
		}
		else {
			$this->applyFeatureState($res, 'anti_block', $blockAdded ? 'applied' : 'skipped');
		}

		if ($res['ok']) {
			$this->updateModeMarker($access, $tableMap, $mode, $res);
		}

		if ($res['changed']) {
			apicall('vhost', 'updateVhostSyncseq', array($vhost));
		}

		return $res;
	}

	/**
	 * 对全部非 CDN 站点应用预设并汇总结果。
	 *
	 * @param string $mode strict|balanced
	 * @return array success/mode/total/sites_ok/sites_failed/features_applied/features_skipped/errors
	 */
	public function applyAll($mode = self::MODE_STRICT)
	{
		$mode = strtolower(trim(is_scalar($mode) ? strval($mode) : ''));
		$presets = $this->presets();

		if (!isset($presets[$mode])) {
			return array(
				'success' => false, 'mode' => $mode, 'total' => 0,
				'sites_ok' => 0, 'sites_failed' => 0,
				'features_applied' => 0, 'features_skipped' => 0,
				'errors' => array('未知预设模式: ' . $mode),
			);
		}

		$rows = daocall('vhost', 'listVhostNotcdn', array('@', array('name')));

		if (!is_array($rows)) {
			return array(
				'success' => false, 'mode' => $mode, 'total' => 0,
				'sites_ok' => 0, 'sites_failed' => 0,
				'features_applied' => 0, 'features_skipped' => 0,
				'errors' => array('读取站点列表失败'),
			);
		}

		$names = array();

		foreach ($rows as $row) {
			if (!is_array($row) || !isset($row['name']) || !is_scalar($row['name'])) {
				continue;
			}

			$name = trim(strval($row['name']));

			if ($name === '' || substr($name, 0, 1) === '@' || isset($names[$name])) {
				continue;
			}

			$names[$name] = true;
		}

		$total = count($names);
		$sitesOk = 0;
		$sitesFailed = 0;
		$applied = 0;
		$skipped = 0;
		$failedFeatures = 0;
		$errors = array();

		foreach (array_keys($names) as $name) {
			$one = $this->applyToVhost($name, $mode);

			if (!empty($one['ok'])) {
				++$sitesOk;
			}
			else {
				++$sitesFailed;
				$errors[] = $name . ': ' . implode('; ', isset($one['errors']) && is_array($one['errors']) ? $one['errors'] : array());
			}

			if (isset($one['features']) && is_array($one['features'])) {
				foreach ($one['features'] as $state) {
					if ($state === 'applied') {
						++$applied;
					}
					else if ($state === 'skipped') {
						++$skipped;
					}
					else if ($state === 'failed') {
						/* 单项功能写链失败此前被静默吞掉：站点层 ok 可能仍为真，
						 * 汇总却报 success，用户误以为防护已完整生效。 */
						++$failedFeatures;
					}
				}
			}
		}

		return array(
			'success' => $sitesFailed === 0 && $failedFeatures === 0,
			'mode' => $mode,
			'total' => $total,
			'sites_ok' => $sitesOk,
			'sites_failed' => $sitesFailed,
			'features_applied' => $applied,
			'features_skipped' => $skipped,
			'features_failed' => $failedFeatures,
			'errors' => $errors,
		);
	}

	/**
	 * 新建站点后调用：后台已启用 strict/balanced 预设则自动套用。
	 * 失败返回 enabled=true、ok=false，由调用方记录告警但不阻断建站。
	 */
	public function applyForNewVhost($vhost)
	{
		$mode = daocall('setting', 'get', array('security_preset_mode'));
		$mode = strtolower(trim(is_scalar($mode) ? strval($mode) : ''));
		$presets = $this->presets();

		if (!isset($presets[$mode])) {
			return array(
				'enabled' => false,
				'ok' => true,
				'changed' => false,
				'vhost' => is_scalar($vhost) ? strval($vhost) : '',
				'mode' => $mode,
				'features' => array(),
				'errors' => array(),
			);
		}

		$res = $this->applyToVhost($vhost, $mode);
		$res['enabled'] = true;
		/* 建站钩子高频触发（每个新建站点一次）：应用成功后主动刷新同步序号，
		 * 让 kangle worker 尽快加载新防护链；失败不改变返回语义。 */
		if (!empty($res['ok']) && !empty($res['changed']) && function_exists('apicall')) {
			@apicall('vhost', 'updateVhostSyncseq', array($vhost));
		}
		return $res;
	}
}
