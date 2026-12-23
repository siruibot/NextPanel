<?php
/**
 * cdnpreset.api.php —— CDN 预设安全保护。
 *
 * CDN 边缘节点的站点配置来自主控同步的 access 文件。本预设：
 *   1. 对全部 CDN 同步站点（非 @ 主机）按对应档位套用 Web 安全预设
 *      （防 CC/DDoS 频控/注入/上传/敏感路径/危险方法/扫描器），
 *      随后触发 cdnPrimary::sync_all 立即下发到各辅节点；
 *   2. 在本机 host 级访问控制链写入 CDN 边缘防护表 !sec_cdn_edge：
 *      拒绝 TRACE/TRACK/CONNECT、扫描器 User-Agent 与 .git/.env 等敏感路径；
 *   3. 幂等：链已存在时跳过，不改动既有用户自定义规则；单站失败如实汇总。
 *
 * 新建站点时由 VhostAPI::addVhost 调用 applyForNewVhost()，按 cdn_preset_mode
 * 自动套用（失败仅告警不阻断建站）。
 */
class CdnpresetAPI extends API
{
	const MODE_STRICT = 'strict';
	const MODE_BALANCED = 'balanced';
	const MODE_OFF = 'off';

	const TABLE_EDGE = '!sec_cdn_edge';
	const TABLE_EDGE_RESP = '!sec_cdn_edge_resp';
	const TABLE_EDGE_META = '!sec_cdn_edge_meta';
	/* 版本号固定为 V1 不再随迭代递增；规则升级通过 rulesFingerprint() 识别。 */
	const META_VERSION = 'secpreset_cdn_version_v1';
	const CHAIN_METHOD_PREFIX = 'secpreset_cdn_method_';
	const CHAIN_SCANNER = 'secpreset_cdn_scanner_v1';
	const CHAIN_PATHS = 'secpreset_cdn_paths_v1';
	const CHAIN_UPLOAD = 'secpreset_cdn_upload_v1';
	const CHAIN_REQ_COOKIE_NOCACHE = 'secpreset_cdn_req_cookie_nocache_v1';
	const CHAIN_REQ_AUTH_NOCACHE = 'secpreset_cdn_req_auth_nocache_v1';
	const CHAIN_EXPLOIT_PARAM = 'secpreset_cdn_exploit_param_v1';
	const CHAIN_EXPLOIT_PATH = 'secpreset_cdn_exploit_path_v1';
	const CHAIN_EXPLOIT_COOKIE = 'secpreset_cdn_exploit_cookie_v1';
	const CHAIN_EXPLOIT_REFERER = 'secpreset_cdn_exploit_referer_v1';
	const CHAIN_EXPLOIT_UA = 'secpreset_cdn_exploit_ua_v1';
	const CHAIN_EXPLOIT_NAME = 'secpreset_cdn_exploit_name_v1';
	const CHAIN_EXPLOIT_XFF = 'secpreset_cdn_exploit_xff_v1';
	const CHAIN_SQL_PARAM = 'secpreset_cdn_sql_param_v1';
	const CHAIN_SQL_NAME = 'secpreset_cdn_sql_name_v1';
	const CHAIN_SQL_PATH = 'secpreset_cdn_sql_path_v1';
	const CHAIN_SQL_COOKIE = 'secpreset_cdn_sql_cookie_v1';
	const CHAIN_SQL_REFERER = 'secpreset_cdn_sql_referer_v1';
	const CHAIN_SQL_UA = 'secpreset_cdn_sql_ua_v1';
	const CHAIN_SQL_XFF = 'secpreset_cdn_sql_xff_v1';
	const CHAIN_RESP_NOCACHE = 'secpreset_cdn_resp_nocache_v1';
	const CHAIN_RESP_HARDENING = 'secpreset_cdn_resp_hardening_v1';
	const CHAIN_POISON_XPROTO = 'secpreset_cdn_poison_xproto_v1';
	const CHAIN_POISON_XPORT = 'secpreset_cdn_poison_xport_v1';
	const CHAIN_POISON_XSCHEME = 'secpreset_cdn_poison_xscheme_v1';
	const CHAIN_POISON_XSSL = 'secpreset_cdn_poison_xssl_v1';
	const CHAIN_POISON_XPREFIX = 'secpreset_cdn_poison_xprefix_v1';
	const CHAIN_POISON_XPROTOCOL = 'secpreset_cdn_poison_xprotocol_v1';
	const CHAIN_POISON_FRONTENDHTTPS = 'secpreset_cdn_poison_frontendhttps_v1';
	const CHAIN_POISON_XHOST = 'secpreset_cdn_poison_xhost_v1';
	const CHAIN_POISON_XPATH = 'secpreset_cdn_poison_xpath_v1';
	const CHAIN_POISON_XREALIP = 'secpreset_cdn_poison_xrealip_v1';
	const CHAIN_POISON_XSERVER = 'secpreset_cdn_poison_xserver_v1';
	const CHAIN_POISON_XFF = 'secpreset_cdn_poison_xff_v1';
	const CHAIN_POISON_FORWARDED = 'secpreset_cdn_poison_forwarded_v1';
	const CHAIN_POISON_HOST = 'secpreset_cdn_poison_host_v1';
	const CHAIN_POISON_XCLIENTIP = 'secpreset_cdn_poison_xclientip_v1';
	const CHAIN_POISON_CLIENTIP = 'secpreset_cdn_poison_clientip_v1';
	const CHAIN_POISON_XORIGPATH = 'secpreset_cdn_poison_xorigpath_v1';
	const CHAIN_POISON_XORIGDOMAIN = 'secpreset_cdn_poison_xorigdomain_v1';
	const CHAIN_POISON_XENVOYORIG = 'secpreset_cdn_poison_xenvoyorig_v1';
	const CHAIN_POISON_XORIGREQURI = 'secpreset_cdn_poison_xorigrequri_v1';
	const CHAIN_POISON_XFWDMETHOD = 'secpreset_cdn_poison_xfwdmethod_v1';
	const CHAIN_POISON_XFWDCONTEXT = 'secpreset_cdn_poison_xfwdcontext_v1';
	const CHAIN_POISON_XSCRIPTNAME = 'secpreset_cdn_poison_xscriptname_v1';
	const CHAIN_POISON_XFWDUI = 'secpreset_cdn_poison_xfwdui_v1';
	const CHAIN_POISON_XFWDUSER = 'secpreset_cdn_poison_xfwduser_v1';
	const CHAIN_POISON_XREMOTEUSER = 'secpreset_cdn_poison_xremoteuser_v1';
	const CHAIN_POISON_XAUTHUSER = 'secpreset_cdn_poison_xauthuser_v1';
	const CHAIN_POISON_XWEBAUTH = 'secpreset_cdn_poison_xwebauth_v1';
	const CHAIN_POISON_XCLIENTCERT = 'secpreset_cdn_poison_xclientcert_v1';
	const CHAIN_POISON_XSSLCLIENT = 'secpreset_cdn_poison_xsslclient_v1';
	const CHAIN_POISON_XAUTHUSERHDR = 'secpreset_cdn_poison_xauthuserhdr_v1';
	const CHAIN_POISON_XAUTHREQUSER = 'secpreset_cdn_poison_xauthrequser_v1';
	const CHAIN_POISON_XFWDEMAIL = 'secpreset_cdn_poison_xfwdemail_v1';
	const CHAIN_POISON_XFWDPREF = 'secpreset_cdn_poison_xfwdpref_v1';
	const CHAIN_POISON_XORIGINIP = 'secpreset_cdn_poison_xoriginip_v1';
	const CHAIN_POISON_XREMOTEIP = 'secpreset_cdn_poison_xremoteip_v1';
	const CHAIN_POISON_XREMOTEADDR = 'secpreset_cdn_poison_xremoteaddr_v1';
	const CHAIN_POISON_XPROXYUSERIP = 'secpreset_cdn_poison_xproxyuserip_v1';
	const CHAIN_POISON_XORIGFWD = 'secpreset_cdn_poison_xorigfwd_v1';
	const CHAIN_POISON_PROXY = 'secpreset_cdn_poison_proxy_v1';
	const CHAIN_POISON_XHOSTHDR = 'secpreset_cdn_poison_xhosthdr_v1';
	const CHAIN_POISON_XHTTPHOSTOVERRIDE = 'secpreset_cdn_poison_xhttphostoverride_v1';
	const CHAIN_POISON_XORIGCOOKIE = 'secpreset_cdn_poison_xorigcookie_v1';
	const CHAIN_POISON_XFWDCOOKIE = 'secpreset_cdn_poison_xfwdcookie_v1';
	const CHAIN_POISON_XURLSCHEME = 'secpreset_cdn_poison_xurlscheme_v1';
	const CHAIN_POISON_XAUTHREQEMAIL = 'secpreset_cdn_poison_xauthreqemail_v1';
	const CHAIN_POISON_XAUTHREQGROUPS = 'secpreset_cdn_poison_xauthreqgroups_v1';
	const CHAIN_POISON_XFWDGROUPS = 'secpreset_cdn_poison_xfwdgroups_v1';
	const CHAIN_POISON_XFWDROLES = 'secpreset_cdn_poison_xfwdroles_v1';
	const CHAIN_POISON_XMSPRINCIPAL = 'secpreset_cdn_poison_xmsprincipal_v1';
	const CHAIN_POISON_XMSPRINCIPALID = 'secpreset_cdn_poison_xmsprincipalid_v1';
	const CHAIN_POISON_XAMZNOIDC = 'secpreset_cdn_poison_xamznoidc_v1';
	const CHAIN_POISON_XAMZNTOKEN = 'secpreset_cdn_poison_xamzntoken_v1';
	const CHAIN_POISON_XGOOGIAP = 'secpreset_cdn_poison_xgoogiap_v1';
	const CHAIN_POISON_XGOOGAUTHUSER = 'secpreset_cdn_poison_xgoogauthuser_v1';
	const CHAIN_POISON_PROXYAUTH = 'secpreset_cdn_poison_proxyauth_v1';
	const CHAIN_POISON_XSSLCLIENTCERT = 'secpreset_cdn_poison_xsslclientcert_v1';
	const CHAIN_POISON_XSSLCLIENTVERIFY = 'secpreset_cdn_poison_xsslclientverify_v1';
	const CHAIN_POISON_XSSLCLIENTDN = 'secpreset_cdn_poison_xsslclientdn_v1';
	const CHAIN_POISON_XFWDTLSCLIENTCERT = 'secpreset_cdn_poison_xfwdtlsclientcert_v1';
	const CHAIN_POISON_XCLIENTCERTHDR = 'secpreset_cdn_poison_xclientcerthdr_v1';
	const CHAIN_POISON_SSLCLIENTCERT = 'secpreset_cdn_poison_sslclientcert_v1';
	const CHAIN_POISON_SSLCLIENTDN = 'secpreset_cdn_poison_sslclientdn_v1';
	const CHAIN_POISON_XMSPRINCIPALNAME = 'secpreset_cdn_poison_xmsprincipalname_v1';
	const CHAIN_POISON_XAMZNOIDCIDENTITY = 'secpreset_cdn_poison_xamznoidcidentity_v1';
	const CHAIN_POISON_XGOOGAUTHUSERID = 'secpreset_cdn_poison_xgoogauthuserid_v1';
	const CHAIN_POISON_XAUTHREQPREF = 'secpreset_cdn_poison_xauthreqpref_v1';
	const CHAIN_POISON_XREMOTEGROUPS = 'secpreset_cdn_poison_xremotegroups_v1';
	const CHAIN_POISON_XAUTHREQROLES = 'secpreset_cdn_poison_xauthreqroles_v1';
	const CHAIN_POISON_XAUTHREQTOKEN = 'secpreset_cdn_poison_xauthreqtoken_v1';
	const CHAIN_POISON_XAUTHREQIDTOKEN = 'secpreset_cdn_poison_xauthreqidtoken_v1';
	const CHAIN_POISON_XFWDTOKEN = 'secpreset_cdn_poison_xfwdtoken_v1';
	const CHAIN_POISON_XFWDIDTOKEN = 'secpreset_cdn_poison_xfwdidtoken_v1';
	const CHAIN_POISON_XSSLCLIENTSERIAL = 'secpreset_cdn_poison_xsslclientserial_v1';
	const CHAIN_POISON_XSSLCLIENTIDN = 'secpreset_cdn_poison_xsslclientidn_v1';
	const CHAIN_POISON_XFWDCERTCHAIN = 'secpreset_cdn_poison_xfwdcertchain_v1';
	const CHAIN_POISON_XORIGEMAIL = 'secpreset_cdn_poison_xorigemail_v1';
	const CHAIN_POISON_XREMOTEEMAIL = 'secpreset_cdn_poison_xremoteemail_v1';
	const CHAIN_POISON_XCONSUMERUSERNAME = 'secpreset_cdn_poison_xconsumerusername_v1';
	const CHAIN_POISON_XCONSUMERID = 'secpreset_cdn_poison_xconsumerid_v1';
	const CHAIN_POISON_XCONSUMERCUSTOMID = 'secpreset_cdn_poison_xconsumercustomid_v1';
	const CHAIN_POISON_XCREDENTIALUSERNAME = 'secpreset_cdn_poison_xcredentialusername_v1';
	const CHAIN_POISON_XCREDENTIALIDENTIFIER = 'secpreset_cdn_poison_xcredentialidentifier_v1';
	const CHAIN_POISON_XANONYMOUSCONSUMER = 'secpreset_cdn_poison_xanonymousconsumer_v1';
	const CHAIN_POISON_XMSTOKENAADACCESS = 'secpreset_cdn_poison_xmstokenaadaccess_v1';
	const CHAIN_POISON_XMSTOKENAADID = 'secpreset_cdn_poison_xmstokenaadid_v1';
	const CHAIN_POISON_XMSTOKENAADREFRESH = 'secpreset_cdn_poison_xmstokenaadrefresh_v1';
	const CHAIN_POISON_XMSTOKENAADEXPIRES = 'secpreset_cdn_poison_xmstokenaadexpires_v1';
	const CHAIN_POISON_XVOUCHUSER = 'secpreset_cdn_poison_xvouchuser_v1';
	const CHAIN_POISON_XVOUCHEMAIL = 'secpreset_cdn_poison_xvouchemail_v1';
	const CHAIN_POISON_XVOUCHGROUPS = 'secpreset_cdn_poison_xvouchgroups_v1';
	const CHAIN_POISON_XVOUCHACCESS = 'secpreset_cdn_poison_xvouchaccess_v1';
	const CHAIN_POISON_XVOUCHID = 'secpreset_cdn_poison_xvouchid_v1';
	const CHAIN_POISON_XMSTOKENFACEBOOKACCESS = 'secpreset_cdn_poison_xmstokenfacebookaccess_v1';
	const CHAIN_POISON_XMSTOKENGOOGLEACCESS = 'secpreset_cdn_poison_xmstokengoogleaccess_v1';
	const CHAIN_POISON_XMSTOKENTWITTERACCESS = 'secpreset_cdn_poison_xmstokentwitteraccess_v1';
	const CHAIN_POISON_XMSTOKENTWITTERSECRET = 'secpreset_cdn_poison_xmstokentwittersecret_v1';
	const CHAIN_POISON_XMSTOKENMSAACCESS = 'secpreset_cdn_poison_xmstokenmsaaccess_v1';
	const CHAIN_POISON_XMSTOKENMSAREFRESH = 'secpreset_cdn_poison_xmstokenmsarefresh_v1';
	const CHAIN_POISON_XAUTHENTIKUSERNAME = 'secpreset_cdn_poison_xauthentikusername_v1';
	const CHAIN_POISON_XAUTHENTIKEMAIL = 'secpreset_cdn_poison_xauthentikemail_v1';
	const CHAIN_POISON_XAUTHENTIKGROUPS = 'secpreset_cdn_poison_xauthentikgroups_v1';
	const CHAIN_POISON_XAUTHENTIKUID = 'secpreset_cdn_poison_xauthentikuid_v1';
	const CHAIN_POISON_XAUTHENTIKJWT = 'secpreset_cdn_poison_xauthentikjwt_v1';
	const CHAIN_POISON_XAUTHENTIKNAME = 'secpreset_cdn_poison_xauthentikname_v1';
	const CHAIN_POISON_XPOMERIUMEMAIL = 'secpreset_cdn_poison_xpomeriumemail_v1';
	const CHAIN_POISON_XPOMERIUMGROUPS = 'secpreset_cdn_poison_xpomeriumgroups_v1';
	const CHAIN_POISON_XPOMERIUMID = 'secpreset_cdn_poison_xpomeriumid_v1';
	const CHAIN_POISON_XPOMERIUMJWT = 'secpreset_cdn_poison_xpomeriumjwt_v1';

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
		return 'secpreset_cdn_rules_' . $this->rulesFingerprint();
	}

	public function presets()
	{
		return array(
			self::MODE_STRICT => array(
				'label' => '严格防御',
				'web_mode' => 'strict',
				'block_methods' => array('TRACE', 'TRACK', 'CONNECT', 'PROPFIND', 'PROPPATCH', 'MKCOL', 'LOCK', 'UNLOCK', 'COPY', 'MOVE', 'MKACTIVITY', 'CHECKOUT', 'MERGE', 'REPORT', 'SEARCH', 'ACL', 'PURGE', 'BAN'),
				'scanners' => 'sqlmap|nikto|nmap|masscan|acunetix|nessus|openvas|wpscan|dirbuster|gobuster|zgrab|whatweb|nuclei|jaeles|feroxbuster|ffuf|w3af|skipfish|joomscan|droopescan|dalfox|arjun|xray|burp|zaproxy|netsparker|appscan|dirsearch|wfuzz|subfinder|amass|shodan|censys|zoomeye|httrack|katana|httpx|naabu|dnsx|gau|waybackurls|assetfinder|shuffledns|theharvester|metasploit|dirb|fierce|sublist3r|dnsrecon|dnsenum|httprobe|hakrawler|gospider|kiterunner|commix|xsstrike|wafw00f|paramspider|fscan|afrog|goby|yakit|vulmap|rustscan',
				'paths' => '^/(\\.git|\\.svn|\\.hg|\\.bzr|CVS)(/|$)|(^|/)\\.env(\\.|$)|(^|/)(?:\\.|%2e){2}(/|$)|(?:\\.|%2e){2}%2f|(?:\\.|%2e){2}%5c|%2e%2e|%252e|%2e%2f|%2e%5c|%2f%2e|%5c%2e|%00|%0d|%0a|%09|%0b|%0c|%5c|%252f|%255c|%c0%ae|%c0%af|%e0%80%ae|%ef%bc%8e|%ef%bc%8f|%e2%88%95|%c1%9c|%e0%80%af|%u002e|%u002f|%u005c|%u0000|%uff0e|%u2215|%u2044|%u2216|%u29f8|%u29f9|%e2%81%84|%e3%80%82|%ef%bd%a1|%e2%80%a4|%ef%b9%92|%ef%bc%bc|\x5c|\.{3,}(?:/|\x5c)|%c0%80|%e0%80%80|%25%32%65|%25%32%66|%25%35%63|%2525(?:2e|2f|5c)|%c0%2f|%c1%1c|%c0%2e|%e0%80%2e|%f0%80%80%ae|%f0%80%80%af|%f0%80%80%2e|%f0%80%80%2f|(^|/)(\\.DS_Store|Thumbs\\.db|\\.htaccess|\\.htpasswd|\\.user\\.ini|\\.dockerignore|\\.editorconfig|\.gitignore|\.gitattributes|\\.npmrc|\\.pypirc|\\.bash_history|\\.zsh_history|\\.python_history|\\.mysql_history|\\.psql_history|\\.bashrc|\\.zshrc|\\.profile|\\.vimrc|\\.ftpconfig|sftp\\.json|remote-sync\\.json|\\.gitconfig|known_hosts|my[.]cnf|my[.]ini|redis[.]conf|sshd_config|ssh_config|apache2[.]conf|pg_hba[.]conf|mongodb[.]conf|eval-stdin[.]php|pearcmd[.]php|peclcmd[.]php|\\.git-credentials|\\.netrc|\\.pgpass|\\.my\\.cnf|id_dsa|id_ecdsa|id_ed25519|requirements\.txt|go\.(?:mod|sum)|Pipfile(?:\.lock)?|Gemfile(?:\.lock)?|phpunit\.xml(?:\.dist)?|\.phpunit\.result\.cache|phpinfo\.php|wp-config\.php(?:\.(?:bak|old|orig|save|swp|txt))?|configuration\.php(?:\.(?:bak|old|orig|save|swp|txt))?|settings\.py|local_settings\.py|composer\\.(?:json|lock|phar)(?:\\.(?:bak|old|orig|save|swp|txt))?|package(?:-lock)?\\.json|pnpm-lock\\.yaml|bun\\.lockb|Jenkinsfile|\\.gitlab-ci\\.yml|\\.travis\\.yml|azure-pipelines\\.yml|bitbucket-pipelines\\.yml|yarn\\.lock|web\\.config(?:\\.(?:bak|old|orig|save|swp|txt|dist|sample|example))?|Dockerfile(?:\\..*)?|docker-compose(?:\\.override)?\\.ya?ml|compose\\.ya?ml|id_rsa|\\.aws/(?:credentials|config)|\\.kube/config|\\.docker/config\\.json|terraform\\.tfstate(?:\\.backup)?|error_log|php_errorlog|php_errors\\.log|debug\\.log|laravel\\.log|application\\.log|php\\.ini|nginx\\.conf|httpd\\.conf|access\\.log|error\\.log)$|(^|/)(\\.idea|\\.vscode|__pycache__|\\.ssh|\\.github|\\.gitlab|\\.circleci|\\.terraform|\\.gnupg|\\.kube|\\.docker|\\.azure|\\.config|storage/logs|runtime/log|WEB-INF|META-INF)(/|$)|(^|/)(actuator/(?:env|heapdump|beans|configprops|mappings|jolokia|autoconfig|dump|gateway|refresh|restart|shutdown|threaddump|logfile|caches|scheduledtasks|httptrace|metrics|prometheus)|server-status|server-info|nginx_status|fpm-status|php-fpm-status|_profiler/phpinfo|_ignition/execute-solution|_debugbar/(?:open|assets)|__clockwork)(/|$)|(^|/)[^/]+\.(?:sqlite3?|db|sql)$|[.](?:bak|old|orig|save|swp|swo|sql|dump|db)(?:[.](?:gz|zip|tar|tgz|rar|7z|bz2|xz|tar[.]gz|tar[.]bz2|tar[.]xz))?$|\x7e$|(^|/)(?:backup|backups|dump|db|database|www|web|site|htdocs|public_html|wwwroot)[.](?:zip|tar|tgz|rar|7z|gz|bz2|xz|tar[.]gz|tar[.]bz2|tar[.]xz)$|(^|/)[^/]+\.(?:key|pem|p12|pfx|jks|keystore|kdbx|ovpn|ppk|mobileconfig)$',
			),
			self::MODE_BALANCED => array(
				'label' => '均衡防护',
				'web_mode' => 'balanced',
				'block_methods' => array('TRACE', 'TRACK', 'CONNECT', 'PROPFIND', 'PROPPATCH', 'MKCOL', 'LOCK', 'UNLOCK', 'COPY', 'MOVE', 'MKACTIVITY', 'CHECKOUT', 'MERGE', 'REPORT', 'SEARCH', 'ACL', 'PURGE', 'BAN'),
				'scanners' => 'sqlmap|nikto|nmap|masscan|acunetix|nessus|openvas|wpscan|dirbuster|gobuster|zgrab|whatweb|nuclei|jaeles|feroxbuster|ffuf|w3af|skipfish|joomscan|droopescan|dalfox|arjun|xray|burp|zaproxy|netsparker|appscan|dirsearch|wfuzz|subfinder|amass|shodan|censys|zoomeye|httrack|katana|httpx|naabu|dnsx|gau|waybackurls|assetfinder|shuffledns|theharvester|metasploit|dirb|fierce|sublist3r|dnsrecon|dnsenum|httprobe|hakrawler|gospider|kiterunner|commix|xsstrike|wafw00f|paramspider|fscan|afrog|goby|yakit|vulmap|rustscan',
				'paths' => '^/(\\.git|\\.svn|\\.hg|\\.bzr|CVS)(/|$)|(^|/)\\.env(\\.|$)|(^|/)(?:\\.|%2e){2}(/|$)|(?:\\.|%2e){2}%2f|(?:\\.|%2e){2}%5c|%2e%2e|%252e|%2e%2f|%2e%5c|%2f%2e|%5c%2e|%00|%0d|%0a|%09|%0b|%0c|%5c|%252f|%255c|%c0%ae|%c0%af|%e0%80%ae|%ef%bc%8e|%ef%bc%8f|%e2%88%95|%c1%9c|%e0%80%af|%u002e|%u002f|%u005c|%u0000|%uff0e|%u2215|%u2044|%u2216|%u29f8|%u29f9|%e2%81%84|%e3%80%82|%ef%bd%a1|%e2%80%a4|%ef%b9%92|%ef%bc%bc|\x5c|\.{3,}(?:/|\x5c)|%c0%80|%e0%80%80|%25%32%65|%25%32%66|%25%35%63|%2525(?:2e|2f|5c)|%c0%2f|%c1%1c|%c0%2e|%e0%80%2e|%f0%80%80%ae|%f0%80%80%af|%f0%80%80%2e|%f0%80%80%2f|(^|/)(\\.DS_Store|Thumbs\\.db|\\.htaccess|\\.htpasswd|\\.user\\.ini|\\.dockerignore|\\.editorconfig|\.gitignore|\.gitattributes|\\.npmrc|\\.pypirc|\\.bash_history|\\.zsh_history|\\.python_history|\\.mysql_history|\\.psql_history|\\.bashrc|\\.zshrc|\\.profile|\\.vimrc|\\.ftpconfig|sftp\\.json|remote-sync\\.json|\\.gitconfig|known_hosts|my[.]cnf|my[.]ini|redis[.]conf|sshd_config|ssh_config|apache2[.]conf|pg_hba[.]conf|mongodb[.]conf|eval-stdin[.]php|pearcmd[.]php|peclcmd[.]php|\\.git-credentials|\\.netrc|\\.pgpass|\\.my\\.cnf|id_dsa|id_ecdsa|id_ed25519|requirements\.txt|go\.(?:mod|sum)|Pipfile(?:\.lock)?|Gemfile(?:\.lock)?|phpunit\.xml(?:\.dist)?|\.phpunit\.result\.cache|phpinfo\.php|wp-config\.php(?:\.(?:bak|old|orig|save|swp|txt))?|configuration\.php(?:\.(?:bak|old|orig|save|swp|txt))?|settings\.py|local_settings\.py|composer\\.(?:json|lock|phar)(?:\\.(?:bak|old|orig|save|swp|txt))?|package(?:-lock)?\\.json|pnpm-lock\\.yaml|bun\\.lockb|Jenkinsfile|\\.gitlab-ci\\.yml|\\.travis\\.yml|azure-pipelines\\.yml|bitbucket-pipelines\\.yml|yarn\\.lock|web\\.config(?:\\.(?:bak|old|orig|save|swp|txt|dist|sample|example))?|Dockerfile(?:\\..*)?|docker-compose(?:\\.override)?\\.ya?ml|compose\\.ya?ml|id_rsa|\\.aws/(?:credentials|config)|\\.kube/config|\\.docker/config\\.json|terraform\\.tfstate(?:\\.backup)?|error_log|php_errorlog|php_errors\\.log|debug\\.log|laravel\\.log|application\\.log|php\\.ini|nginx\\.conf|httpd\\.conf|access\\.log|error\\.log)$|(^|/)(\\.idea|\\.vscode|__pycache__|\\.ssh|\\.github|\\.gitlab|\\.circleci|\\.terraform|\\.gnupg|\\.kube|\\.docker|\\.azure|\\.config|storage/logs|runtime/log|WEB-INF|META-INF)(/|$)|(^|/)(actuator/(?:env|heapdump|beans|configprops|mappings|jolokia|autoconfig|dump|gateway|refresh|restart|shutdown|threaddump|logfile|caches|scheduledtasks|httptrace|metrics|prometheus)|server-status|server-info|nginx_status|fpm-status|php-fpm-status|_profiler/phpinfo|_ignition/execute-solution|_debugbar/(?:open|assets)|__clockwork)(/|$)|(^|/)[^/]+\.(?:sqlite3?|db|sql)$|[.](?:bak|old|orig|save|swp|swo|sql|dump|db)(?:[.](?:gz|zip|tar|tgz|rar|7z|bz2|xz|tar[.]gz|tar[.]bz2|tar[.]xz))?$|\x7e$|(^|/)(?:backup|backups|dump|db|database|www|web|site|htdocs|public_html|wwwroot)[.](?:zip|tar|tgz|rar|7z|gz|bz2|xz|tar[.]gz|tar[.]bz2|tar[.]xz)$|(^|/)[^/]+\.(?:key|pem|p12|pfx|jks|keystore|kdbx|ovpn|ppk|mobileconfig)$',
			),
		);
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

	private function ensureTable($access, &$tableMap, $table, &$errors)
	{
		if (isset($tableMap[$table])) {
			return true;
		}

		if (!$access->addTable($table)) {
			$errors[] = '创建 CDN 边缘防护表失败: ' . $table;
			return false;
		}

		$tableMap[$table] = true;
		return true;
	}

	private function ensureMount($access, $table, &$errors)
	{
		if ($access->findChain('BEGIN', $table)) {
			return 'exists';
		}

		$ok = $access->addChain('BEGIN', array(
			'action' => 'table:' . $table,
			'name' => $table,
		));

		if (!$ok) {
			$errors[] = '挂载 CDN 边缘防护表失败: ' . $table;
			return false;
		}

		return 'added';
	}

	/**
	 * 本机 host 级 CDN 边缘防护：
	 *   - 请求侧 !sec_cdn_edge：方法/扫描器/敏感路径/污染与覆盖头拒绝；
	 *   - 响应侧 !sec_cdn_edge_resp：Set-Cookie 响应打 nocache,nodiskcache，
	 *     并隐藏 Server/X-Powered-By 指纹、补充安全响应头，降低缓存污染与
	 *     按版本指纹阻断/劫持风险。
	 */
	private function uploadPattern()
	{
		static $cached = null;

		if ($cached !== null) {
			return $cached;
		}

		$exts = array(
			'php', 'phtml', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phar',
			'pht', 'phtm', 'phps', 'jsp', 'jspx', 'jspf', 'asp', 'aspx', 'cer', 'asa', 'cdx',
			'shtml', 'shtm', 'cgi', 'sh', 'bash', 'pl', 'py', 'exe', 'bat', 'cmd', 'ps1', 'war',
			'cfm', 'cfc', 'ashx', 'asmx', 'jspa', 'jsw', 'jsv', 'svc', 'axd',
		);

		$cached = '\\.(' . implode('|', $exts) . ')(?:[. %;:].*)?$|\\.(?:htaccess|htpasswd|user\\.ini|vimrc|bashrc|profile|env)(?:[. %;:].*)?$|php\\.ini(?:[. %;:].*)?$|web\\.config(?:[. %;:].*)?$';
		return $cached;
	}

	/**
	 * SQL 注入参数正则（CDN 边缘参数/路径/请求头扫描）。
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
			 * `?-d+allow_url_include=1` / `%ADd+auto_prepend_file=php://input`。 */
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

	private function applyEdgeGuard($cfg)
	{
		$featureKeys = array(
			'trace', 'track', 'connect', 'scanner', 'paths',
			'xorig', 'xrewrite', 'xmethod', 'xmethod2', 'xhttpmethod', 'xorighost',
			'upload', 'req_nocache', 'exploit',
			'resp_nocache', 'resp_hardening',
		);
		$out = array(
			'ok' => true,
			'changed' => false,
			'features' => array(),
			'errors' => array(),
		);

		load_lib('pub:access');
		$access = new Access();
		// 写入前同时确认请求和响应表，避免读取失败后只更新一侧。
		$respAccess = new Access(null, 'response');
		$tables = $access->listTable(true);
		$respTables = $respAccess->listTable(true);
		if (!is_array($tables) || !is_array($respTables)) {
			$out['ok'] = false;
			$out['features'] = array_fill_keys($featureKeys, 'failed');
			$out['errors'][] = '读取 CDN 防护表失败，未修改边缘规则';
			return $out;
		}
		$tableMap = array_fill_keys($tables, true);

		$errors = array();

		if (!$this->ensureTable($access, $tableMap, self::TABLE_EDGE, $errors)) {
			foreach ($featureKeys as $f) {
				$out['features'][$f] = 'failed';
			}
			$out['ok'] = false;
			$out['errors'] = $errors;
			return $out;
		}

		/* 版本标记表不挂 BEGIN，仅用于升级时识别旧版边缘链并 editChain 刷新。 */
		$metaErrors = array();
		$metaOk = $this->ensureTable($access, $tableMap, self::TABLE_EDGE_META, $metaErrors);
		$edgeNeedRefresh = $metaOk && (
			!$access->findChain(self::TABLE_EDGE_META, self::META_VERSION)
			|| !$access->findChain(self::TABLE_EDGE_META, $this->rulesMetaName())
		);

		$rules = array();

		foreach ($cfg['block_methods'] as $meth) {
			$meth = strtoupper(trim(strval($meth)));

			if (!in_array($meth, array('TRACE', 'TRACK', 'CONNECT', 'PROPFIND', 'PROPPATCH', 'MKCOL', 'LOCK', 'UNLOCK', 'COPY', 'MOVE', 'MKACTIVITY', 'CHECKOUT', 'MERGE', 'REPORT', 'SEARCH', 'ACL', 'PURGE', 'BAN'), true)) {
				continue;
			}

			$methodRule = array(
				'chain' => self::CHAIN_METHOD_PREFIX . strtolower($meth) . '_v1',
				'models' => array('acl_meth' => array('meth' => $meth)),
			);

			/* 新增 WebDAV 方法聚合到已有 trace 特性，保持边缘特性计数与展示稳定。 */
			if (!in_array($meth, array('TRACE', 'TRACK', 'CONNECT'), true)) {
				$methodRule['feature'] = 'trace';
			}

			$rules[strtolower($meth)] = $methodRule;
		}

		$rules['scanner'] = array(
			'chain' => self::CHAIN_SCANNER,
			'models' => array('acl_header' => array(
				'header' => 'User-Agent',
				'regex' => 1,
				'nc' => 1,
				'val' => $cfg['scanners'],
			)),
		);
		$rules['paths'] = array(
			'chain' => self::CHAIN_PATHS,
			'models' => array('acl_reg_path' => array('path' => $cfg['paths'], 'nc' => 1)),
		);
		$poisonHeaders = array(
			'xorig' => array('secpreset_cdn_poison_xorig_v1', 'X-Original-URL'),
			'xoriguri' => array('secpreset_cdn_poison_xoriguri_v1', 'X-Original-URI', 'xorig'),
			'xrewrite' => array('secpreset_cdn_poison_xrewrite_v1', 'X-Rewrite-URL'),
			'xmethod' => array('secpreset_cdn_poison_xmethod_v1', 'X-HTTP-Method-Override'),
			'xmethod2' => array('secpreset_cdn_poison_xmethod2_v1', 'X-Method-Override'),
			'xhttpmethod' => array('secpreset_cdn_poison_xhttpmethod_v1', 'X-HTTP-Method'),
			'xorighost' => array('secpreset_cdn_poison_xorighost_v1', 'X-Original-Host'),
			'xorigproto' => array('secpreset_cdn_poison_xorigproto_v1', 'X-Original-Proto', 'xorig'),
			'xorigmethod' => array('secpreset_cdn_poison_xorigmethod_v1', 'X-Original-Method', 'xorig'),
			'xorigscheme' => array('secpreset_cdn_poison_xorigscheme_v1', 'X-Original-Scheme', 'xorig'),
			'xorigquery' => array('secpreset_cdn_poison_xorigquery_v1', 'X-Original-Query', 'xorig'),
			'xorigpath' => array('secpreset_cdn_poison_xorigpath_v1', 'X-Original-Path', 'xorig'),
			'xorigdomain' => array('secpreset_cdn_poison_xorigdomain_v1', 'X-Original-Domain', 'xorig'),
			'xenvoyorig' => array('secpreset_cdn_poison_xenvoyorig_v1', 'X-Envoy-Original-Path', 'xorig'),
			'xorigrequri' => array('secpreset_cdn_poison_xorigrequri_v1', 'X-Original-Request-URI', 'xorig'),
			'xfwdmethod' => array('secpreset_cdn_poison_xfwdmethod_v1', 'X-Forwarded-Method', 'xorig'),
			'xfwdcontext' => array('secpreset_cdn_poison_xfwdcontext_v1', 'X-Forwarded-Context', 'xorig'),
			'xscriptname' => array('secpreset_cdn_poison_xscriptname_v1', 'X-Script-Name', 'xorig'),
			'xfwdui' => array('secpreset_cdn_poison_xfwdui_v1', 'X-Forwarded-Uri', 'xorig'),
			'xfwduser' => array('secpreset_cdn_poison_xfwduser_v1', 'X-Forwarded-User', 'xorig'),
			'xremoteuser' => array('secpreset_cdn_poison_xremoteuser_v1', 'X-Remote-User', 'xorig'),
			'xauthuser' => array('secpreset_cdn_poison_xauthuser_v1', 'X-Authenticated-User', 'xorig'),
			'xwebauth' => array('secpreset_cdn_poison_xwebauth_v1', 'X-WEBAUTH-USER', 'xorig'),
			'xclientcert' => array('secpreset_cdn_poison_xclientcert_v1', 'X-Forwarded-Client-Cert', 'xorig'),
			'xsslclient' => array('secpreset_cdn_poison_xsslclient_v1', 'X-SSL-Client-S-DN', 'xorig'),
			'xauthuserhdr' => array('secpreset_cdn_poison_xauthuserhdr_v1', 'X-Auth-User', 'xorig'),
			'xauthrequser' => array('secpreset_cdn_poison_xauthrequser_v1', 'X-Auth-Request-User', 'xorig'),
			'xfwdemail' => array('secpreset_cdn_poison_xfwdemail_v1', 'X-Forwarded-Email', 'xorig'),
			'xfwdpref' => array('secpreset_cdn_poison_xfwdpref_v1', 'X-Forwarded-Preferred-Username', 'xorig'),
			'xoriginip' => array('secpreset_cdn_poison_xoriginip_v1', 'X-Originating-IP', 'xorig'),
			'xremoteip' => array('secpreset_cdn_poison_xremoteip_v1', 'X-Remote-IP', 'xorig'),
			'xremoteaddr' => array('secpreset_cdn_poison_xremoteaddr_v1', 'X-Remote-Addr', 'xorig'),
			'xproxyuserip' => array('secpreset_cdn_poison_xproxyuserip_v1', 'X-ProxyUser-Ip', 'xorig'),
			'xorigfwd' => array('secpreset_cdn_poison_xorigfwd_v1', 'X-Original-Forwarded-For', 'xorig'),
			'proxy' => array('secpreset_cdn_poison_proxy_v1', 'Proxy', 'xorig'),
			'xhostheader' => array('secpreset_cdn_poison_xhosthdr_v1', 'X-Host', 'xorig'),
			'xhttphostoverride' => array('secpreset_cdn_poison_xhttphostoverride_v1', 'X-HTTP-Host-Override', 'xorig'),
			'xorigcookie' => array('secpreset_cdn_poison_xorigcookie_v1', 'X-Original-Cookie', 'xorig'),
			'xfwdcookie' => array('secpreset_cdn_poison_xfwdcookie_v1', 'X-Forwarded-Cookie', 'xorig'),
			'xurlscheme' => array('secpreset_cdn_poison_xurlscheme_v1', 'X-Url-Scheme', 'xorig'),
			'xauthreqemail' => array('secpreset_cdn_poison_xauthreqemail_v1', 'X-Auth-Request-Email', 'xorig'),
			'xauthreqgroups' => array('secpreset_cdn_poison_xauthreqgroups_v1', 'X-Auth-Request-Groups', 'xorig'),
			'xfwdgroups' => array('secpreset_cdn_poison_xfwdgroups_v1', 'X-Forwarded-Groups', 'xorig'),
			'xfwdroles' => array('secpreset_cdn_poison_xfwdroles_v1', 'X-Forwarded-Roles', 'xorig'),
			'xmsprincipal' => array('secpreset_cdn_poison_xmsprincipal_v1', 'X-MS-CLIENT-PRINCIPAL', 'xorig'),
			'xmsprincipalid' => array('secpreset_cdn_poison_xmsprincipalid_v1', 'X-MS-CLIENT-PRINCIPAL-ID', 'xorig'),
			'xamznoidc' => array('secpreset_cdn_poison_xamznoidc_v1', 'X-Amzn-Oidc-Data', 'xorig'),
			'xamzntoken' => array('secpreset_cdn_poison_xamzntoken_v1', 'X-Amzn-Oidc-Access-Token', 'xorig'),
			'xgoogiap' => array('secpreset_cdn_poison_xgoogiap_v1', 'X-Goog-IAP-JWT-Assertion', 'xorig'),
			'xgoogauthuser' => array('secpreset_cdn_poison_xgoogauthuser_v1', 'X-Goog-Authenticated-User-Email', 'xorig'),
			'proxyauth' => array('secpreset_cdn_poison_proxyauth_v1', 'Proxy-Authorization', 'xorig'),
			'xsslclientcert' => array('secpreset_cdn_poison_xsslclientcert_v1', 'X-SSL-Client-Cert', 'xorig'),
			'xsslclientverify' => array('secpreset_cdn_poison_xsslclientverify_v1', 'X-SSL-Client-Verify', 'xorig'),
			'xsslclientdn' => array('secpreset_cdn_poison_xsslclientdn_v1', 'X-SSL-Client-DN', 'xorig'),
			'xfwdtlsclientcert' => array('secpreset_cdn_poison_xfwdtlsclientcert_v1', 'X-Forwarded-Tls-Client-Cert', 'xorig'),
			'xclientcerthdr' => array('secpreset_cdn_poison_xclientcerthdr_v1', 'X-Client-Cert', 'xorig'),
			'sslclientcert' => array('secpreset_cdn_poison_sslclientcert_v1', 'SSL_CLIENT_CERT', 'xorig'),
			'sslclientdn' => array('secpreset_cdn_poison_sslclientdn_v1', 'SSL_CLIENT_S_DN', 'xorig'),
			'xmsprincipalname' => array('secpreset_cdn_poison_xmsprincipalname_v1', 'X-MS-CLIENT-PRINCIPAL-NAME', 'xorig'),
			'xamznoidcidentity' => array('secpreset_cdn_poison_xamznoidcidentity_v1', 'X-Amzn-Oidc-Identity', 'xorig'),
			'xgoogauthuserid' => array('secpreset_cdn_poison_xgoogauthuserid_v1', 'X-Goog-Authenticated-User-Id', 'xorig'),
			'xauthreqpref' => array('secpreset_cdn_poison_xauthreqpref_v1', 'X-Auth-Request-Preferred-Username', 'xorig'),
			'xremotegroups' => array('secpreset_cdn_poison_xremotegroups_v1', 'X-Remote-Groups', 'xorig'),
			'xauthreqroles' => array('secpreset_cdn_poison_xauthreqroles_v1', 'X-Auth-Request-Roles', 'xorig'),
			'xauthreqtoken' => array('secpreset_cdn_poison_xauthreqtoken_v1', 'X-Auth-Request-Access-Token', 'xorig'),
			'xauthreqidtoken' => array('secpreset_cdn_poison_xauthreqidtoken_v1', 'X-Auth-Request-Id-Token', 'xorig'),
			'xfwdtoken' => array('secpreset_cdn_poison_xfwdtoken_v1', 'X-Forwarded-Access-Token', 'xorig'),
			'xfwdidtoken' => array('secpreset_cdn_poison_xfwdidtoken_v1', 'X-Forwarded-Id-Token', 'xorig'),
			'xsslclientserial' => array('secpreset_cdn_poison_xsslclientserial_v1', 'X-SSL-Client-Serial', 'xorig'),
			'xsslclientidn' => array('secpreset_cdn_poison_xsslclientidn_v1', 'X-SSL-Client-I-DN', 'xorig'),
			'xfwdcertchain' => array('secpreset_cdn_poison_xfwdcertchain_v1', 'X-Forwarded-Client-Cert-Chain', 'xorig'),
			'xorigemail' => array('secpreset_cdn_poison_xorigemail_v1', 'X-Original-Email', 'xorig'),
			'xremoteemail' => array('secpreset_cdn_poison_xremoteemail_v1', 'X-Remote-Email', 'xorig'),
			'xsslclientfpr' => array('secpreset_cdn_poison_xsslclientfpr_v1', 'X-SSL-Client-Fingerprint', 'xorig'),
			'xsslclientcertfpr' => array('secpreset_cdn_poison_xsslclientcertfpr_v1', 'X-SSL-Client-Cert-Fingerprint', 'xorig'),
			'xclientcertfpr' => array('secpreset_cdn_poison_xclientcertfpr_v1', 'X-Client-Cert-Fingerprint', 'xorig'),
			'xfwdcertfpr' => array('secpreset_cdn_poison_xfwdcertfpr_v1', 'X-Forwarded-Client-Cert-Fingerprint', 'xorig'),
			'xsslclientsan' => array('secpreset_cdn_poison_xsslclientsan_v1', 'X-SSL-Client-San', 'xorig'),
			'xclientcertdn' => array('secpreset_cdn_poison_xclientcertdn_v1', 'X-Client-Cert-DN', 'xorig'),
			'remoteuser' => array('secpreset_cdn_poison_remoteuser_v1', 'Remote-User', 'xorig'),
			'remoteemail' => array('secpreset_cdn_poison_remoteemail_v1', 'Remote-Email', 'xorig'),
			'remotegroups' => array('secpreset_cdn_poison_remotegroups_v1', 'Remote-Groups', 'xorig'),
			'xauthreqrefresh' => array('secpreset_cdn_poison_xauthreqrefresh_v1', 'X-Auth-Request-Refresh-Token', 'xorig'),
			'xfwdrefresh' => array('secpreset_cdn_poison_xfwdrefresh_v1', 'X-Forwarded-Refresh-Token', 'xorig'),
			'xarrclientcert' => array('secpreset_cdn_poison_xarrclientcert_v1', 'X-ARR-ClientCert', 'xorig'),
			'xarrclientcertchain' => array('secpreset_cdn_poison_xarrclientcertchain_v1', 'X-ARR-ClientCertChain', 'xorig'),
			'cfaccessemail' => array('secpreset_cdn_poison_cfaccessemail_v1', 'Cf-Access-Authenticated-User-Email', 'xorig'),
			'cfaccessuserid' => array('secpreset_cdn_poison_cfaccessuserid_v1', 'Cf-Access-Authenticated-User-Id', 'xorig'),
			'cfaccessjwt' => array('secpreset_cdn_poison_cfaccessjwt_v1', 'Cf-Access-Jwt-Assertion', 'xorig'),
			'xappengineemail' => array('secpreset_cdn_poison_xappengineemail_v1', 'X-Appengine-User-Email', 'xorig'),
			'xappengineuserid' => array('secpreset_cdn_poison_xappengineuserid_v1', 'X-Appengine-User-Id', 'xorig'),
			'xappenginecron' => array('secpreset_cdn_poison_xappenginecron_v1', 'X-Appengine-Cron', 'xorig'),
			'xappenginequeue' => array('secpreset_cdn_poison_xappenginequeue_v1', 'X-Appengine-QueueName', 'xorig'),
			'xmsprincipalidp' => array('secpreset_cdn_poison_xmsprincipalidp_v1', 'X-MS-CLIENT-PRINCIPAL-IDP', 'xorig'),
			'xmsprincipalauthtyp' => array('secpreset_cdn_poison_xmsprincipalauthtyp_v1', 'X-MS-CLIENT-PRINCIPAL-AUTH-TYP', 'xorig'),
			'xmsprincipalauthclass' => array('secpreset_cdn_poison_xmsprincipalauthclass_v1', 'X-MS-CLIENT-PRINCIPAL-AUTH-CLASS', 'xorig'),
			'xmsprincipalclaims' => array('secpreset_cdn_poison_xmsprincipalclaims_v1', 'X-MS-CLIENT-PRINCIPAL-CLAIMS', 'xorig'),
			'xconsumerusername' => array('secpreset_cdn_poison_xconsumerusername_v1', 'X-Consumer-Username', 'xorig'),
			'xconsumerid' => array('secpreset_cdn_poison_xconsumerid_v1', 'X-Consumer-ID', 'xorig'),
			'xconsumercustomid' => array('secpreset_cdn_poison_xconsumercustomid_v1', 'X-Consumer-Custom-ID', 'xorig'),
			'xcredentialusername' => array('secpreset_cdn_poison_xcredentialusername_v1', 'X-Credential-Username', 'xorig'),
			'xcredentialidentifier' => array('secpreset_cdn_poison_xcredentialidentifier_v1', 'X-Credential-Identifier', 'xorig'),
			'xanonymousconsumer' => array('secpreset_cdn_poison_xanonymousconsumer_v1', 'X-Anonymous-Consumer', 'xorig'),
			'xmstokenaadaccess' => array('secpreset_cdn_poison_xmstokenaadaccess_v1', 'X-MS-TOKEN-AAD-ACCESS-TOKEN', 'xorig'),
			'xmstokenaadid' => array('secpreset_cdn_poison_xmstokenaadid_v1', 'X-MS-TOKEN-AAD-ID-TOKEN', 'xorig'),
			'xmstokenaadrefresh' => array('secpreset_cdn_poison_xmstokenaadrefresh_v1', 'X-MS-TOKEN-AAD-REFRESH-TOKEN', 'xorig'),
			'xmstokenaadexpires' => array('secpreset_cdn_poison_xmstokenaadexpires_v1', 'X-MS-TOKEN-AAD-EXPIRES-ON', 'xorig'),
			'xvouchuser' => array('secpreset_cdn_poison_xvouchuser_v1', 'X-Vouch-User', 'xorig'),
			'xvouchemail' => array('secpreset_cdn_poison_xvouchemail_v1', 'X-Vouch-IdP-Email', 'xorig'),
			'xvouchgroups' => array('secpreset_cdn_poison_xvouchgroups_v1', 'X-Vouch-IdP-Groups', 'xorig'),
			'xvouchaccess' => array('secpreset_cdn_poison_xvouchaccess_v1', 'X-Vouch-IdP-AccessToken', 'xorig'),
			'xvouchid' => array('secpreset_cdn_poison_xvouchid_v1', 'X-Vouch-IdP-IdToken', 'xorig'),
			'xmstokenfacebookaccess' => array('secpreset_cdn_poison_xmstokenfacebookaccess_v1', 'X-MS-TOKEN-FACEBOOK-ACCESS-TOKEN', 'xorig'),
			'xmstokengoogleaccess' => array('secpreset_cdn_poison_xmstokengoogleaccess_v1', 'X-MS-TOKEN-GOOGLE-ACCESS-TOKEN', 'xorig'),
			'xmstokentwitteraccess' => array('secpreset_cdn_poison_xmstokentwitteraccess_v1', 'X-MS-TOKEN-TWITTER-ACCESS-TOKEN', 'xorig'),
			'xmstokentwittersecret' => array('secpreset_cdn_poison_xmstokentwittersecret_v1', 'X-MS-TOKEN-TWITTER-ACCESS-TOKEN-SECRET', 'xorig'),
			'xmstokenmsaaccess' => array('secpreset_cdn_poison_xmstokenmsaaccess_v1', 'X-MS-TOKEN-MICROSOFTACCOUNT-ACCESS-TOKEN', 'xorig'),
			'xmstokenmsarefresh' => array('secpreset_cdn_poison_xmstokenmsarefresh_v1', 'X-MS-TOKEN-MICROSOFTACCOUNT-REFRESH-TOKEN', 'xorig'),
			'xauthentikusername' => array('secpreset_cdn_poison_xauthentikusername_v1', 'X-Authentik-Username', 'xorig'),
			'xauthentikemail' => array('secpreset_cdn_poison_xauthentikemail_v1', 'X-Authentik-Email', 'xorig'),
			'xauthentikgroups' => array('secpreset_cdn_poison_xauthentikgroups_v1', 'X-Authentik-Groups', 'xorig'),
			'xauthentikuid' => array('secpreset_cdn_poison_xauthentikuid_v1', 'X-Authentik-Uid', 'xorig'),
			'xauthentikjwt' => array('secpreset_cdn_poison_xauthentikjwt_v1', 'X-Authentik-Jwt', 'xorig'),
			'xauthentikname' => array('secpreset_cdn_poison_xauthentikname_v1', 'X-Authentik-Name', 'xorig'),
			'xpomeriumemail' => array('secpreset_cdn_poison_xpomeriumemail_v1', 'X-Pomerium-Authenticated-User-Email', 'xorig'),
			'xpomeriumgroups' => array('secpreset_cdn_poison_xpomeriumgroups_v1', 'X-Pomerium-Authenticated-User-Groups', 'xorig'),
			'xpomeriumid' => array('secpreset_cdn_poison_xpomeriumid_v1', 'X-Pomerium-Authenticated-User-Id', 'xorig'),
			'xpomeriumjwt' => array('secpreset_cdn_poison_xpomeriumjwt_v1', 'X-Pomerium-Jwt-Assertion', 'xorig'),
			'xaccelredirect' => array('secpreset_cdn_poison_xaccelredirect_v1', 'X-Accel-Redirect', 'xorig'),
			'xsendfile' => array('secpreset_cdn_poison_xsendfile_v1', 'X-Sendfile', 'xorig'),
			'xlighttpdscheme' => array('secpreset_cdn_poison_xlighttpdscheme_v1', 'X-Lighttpd-Scheme', 'xorig'),
			'xvercelforwarded' => array('secpreset_cdn_poison_xvercelforwarded_v1', 'X-Vercel-Forwarded-For', 'xorig'),
			'xvercelproxied' => array('secpreset_cdn_poison_xvercelproxied_v1', 'X-Vercel-Proxied-For', 'xorig'),
			'xfwdfororiginal' => array('secpreset_cdn_poison_xfwdfororiginal_v1', 'X-Forwarded-For-Original', 'xorig'),
			'xfwdproxy' => array('secpreset_cdn_poison_xfwdproxy_v1', 'X-Forwarded-Proxy', 'xorig'),
			'xfwdby' => array('secpreset_cdn_poison_xfwdby_v1', 'X-Forwarded-By', 'xorig'),
			'xfwdip' => array('secpreset_cdn_poison_xfwdip_v1', 'X-Forwarded-IP', 'xorig'),
			'xfwdscriptname' => array('secpreset_cdn_poison_xfwdscriptname_v1', 'X-Forwarded-Script-Name', 'xorig'),
			'xfwdservername' => array('secpreset_cdn_poison_xfwdservername_v1', 'X-Forwarded-Server-Name', 'xorig'),
			'xistioattrs' => array('secpreset_cdn_poison_xistioattrs_v1', 'X-Istio-Attributes', 'xorig'),
		);

		foreach ($poisonHeaders as $feature => $def) {
			$rule = array(
				'chain' => $def[0],
				'models' => array('acl_header' => array(
					'header' => $def[1],
					'regex' => 1,
					'nc' => 1,
					'val' => '.*',
				)),
			);

			if (isset($def[2])) {
				$rule['feature'] = $def[2];
			}

			$rules[$feature] = $rule;
		}

		$rules['xproto'] = array(
			'chain' => self::CHAIN_POISON_XPROTO,
			'feature' => 'xorig',
			'models' => array(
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
			),
		);
		$cdnPortNum = '(?:[1-9][0-9]{0,3}|[1-5][0-9]{4}|6[0-4][0-9]{3}|65[0-4][0-9]{2}|655[0-2][0-9]|6553[0-5])';
		$rules['xport'] = array(
			'chain' => self::CHAIN_POISON_XPORT,
			'feature' => 'xorig',
			'models' => array(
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
					'val' => '^' . $cdnPortNum . '(?:[[:space:]]*,[[:space:]]*' . $cdnPortNum . ')*$',
				),
			),
		);
		$rules['xscheme'] = array(
			'chain' => self::CHAIN_POISON_XSCHEME,
			'feature' => 'xorig',
			'models' => array(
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
			),
		);
		$rules['xssl'] = array(
			'chain' => self::CHAIN_POISON_XSSL,
			'feature' => 'xorig',
			'models' => array(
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
			),
		);
		$cdnPrefixSeg = '(?:[A-Za-z0-9_:@-][A-Za-z0-9._:@-]*|\.[A-Za-z0-9_:@-][A-Za-z0-9._:@-]*)';
		$rules['xprefix'] = array(
			'chain' => self::CHAIN_POISON_XPREFIX,
			'feature' => 'xorig',
			'models' => array(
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
					'val' => '^(?:/' . $cdnPrefixSeg . ')*/?$',
				),
			),
		);
		$rules['xprotocol'] = array(
			'chain' => self::CHAIN_POISON_XPROTOCOL,
			'feature' => 'xorig',
			'models' => array(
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
			),
		);
		$rules['frontendhttps'] = array(
			'chain' => self::CHAIN_POISON_FRONTENDHTTPS,
			'feature' => 'xorig',
			'models' => array(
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
			),
		);
		/* 主机名标签严格校验（与 Web 预设对齐）：拒绝连续点、首尾连字符、超长标签等畸形
		 * Host；端口仅允许 1-65535，拒绝 :0 / :65536+ 等非法端口（防止伪造端口污染
		 * 绝对 URL / 缓存键 / Host 白名单判定）。 */
		$cdnHostLabel = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';
		$cdnHostName = '(?:' . $cdnHostLabel . '\.)*' . $cdnHostLabel;
		$cdnHostItem = '(?:' . $cdnHostName . '(?::' . $cdnPortNum . ')?|\[[0-9A-Fa-f:]+\](?::' . $cdnPortNum . ')?)';
		$rules['xhost'] = array(
			'chain' => self::CHAIN_POISON_XHOST,
			'feature' => 'xorig',
			'models' => array(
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
					'val' => '^' . $cdnHostItem . '(?:[[:space:]]*,[[:space:]]*' . $cdnHostItem . ')*$',
				),
			),
		);
		$rules['host'] = array(
			'chain' => self::CHAIN_POISON_HOST,
			'feature' => 'xorig',
			'models' => array(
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
					'val' => '^' . $cdnHostItem . '$',
				),
			),
		);
		$cdnPathSeg = '(?:[A-Za-z0-9_:@-][A-Za-z0-9._:@-]*|\.[A-Za-z0-9_:@-][A-Za-z0-9._:@-]*)';
		$rules['xpath'] = array(
			'chain' => self::CHAIN_POISON_XPATH,
			'feature' => 'xorig',
			'models' => array(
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
					'val' => '^(?:/' . $cdnPathSeg . ')*/?$',
				),
			),
		);
		$cdnRealOct = '(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])';
		$cdnRealIpv4 = $cdnRealOct . '(?:\.' . $cdnRealOct . '){3}';
		$cdnRealIpv6 = '(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}|\[[0-9A-Fa-f:]{2,39}\]';
		$cdnRealIpItem = '(?:' . $cdnRealIpv4 . '|' . $cdnRealIpv6 . ')';
		$rules['xrealip'] = array(
			'chain' => self::CHAIN_POISON_XREALIP,
			'feature' => 'xorig',
			'models' => array(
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
					'val' => '^' . $cdnRealIpItem . '(?:[[:space:]]*,[[:space:]]*' . $cdnRealIpItem . ')*$',
				),
			),
		);
		$cdnSrvItem = '(?:' . $cdnHostName . '(?::' . $cdnPortNum . ')?|\[[0-9A-Fa-f:]+\](?::' . $cdnPortNum . ')?)';
		$rules['xserver'] = array(
			'chain' => self::CHAIN_POISON_XSERVER,
			'feature' => 'xorig',
			'models' => array(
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
					'val' => '^' . $cdnSrvItem . '(?:[[:space:]]*,[[:space:]]*' . $cdnSrvItem . ')*$',
				),
			),
		);
		$cdnXffOct = '(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])';
		$cdnXffIpv4 = $cdnXffOct . '(?:\.' . $cdnXffOct . '){3}';
		$cdnXffIpv6 = '(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}|\[[0-9A-Fa-f:]{2,39}\]';
		$cdnXffItem = '(?:unknown|(?:' . $cdnXffIpv4 . '|' . $cdnXffIpv6 . ')(?::' . $cdnPortNum . ')?)';
		$rules['xff'] = array(
			'chain' => self::CHAIN_POISON_XFF,
			'feature' => 'xorig',
			'models' => array(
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
					'val' => '^' . $cdnXffItem . '(?:[[:space:]]*,[[:space:]]*' . $cdnXffItem . ')*$',
				),
			),
		);
		$cdnClientIpHeaders = array(
			'xclientip' => array(self::CHAIN_POISON_XCLIENTIP, 'X-Client-IP'),
			'clientip' => array(self::CHAIN_POISON_CLIENTIP, 'Client-IP'),
		);

		foreach ($cdnClientIpHeaders as $ruleKey => $def) {
			$rules[$ruleKey] = array(
				'chain' => $def[0],
				'feature' => 'xorig',
				'models' => array(
					'acl_header#present' => array(
						'header' => $def[1],
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => $def[1],
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^' . $cdnXffItem . '(?:[[:space:]]*,[[:space:]]*' . $cdnXffItem . ')*$',
					),
				),
			);
		}

		$cdnTrustedIpHeaders = array(
			'trueclientip' => array('secpreset_cdn_poison_trueclientip_v1', 'True-Client-IP'),
			'xforwarded' => array('secpreset_cdn_poison_xforwarded_v1', 'X-Forwarded'),
			'cfconnectingip' => array('secpreset_cdn_poison_cfconnectingip_v1', 'CF-Connecting-IP'),
			'fastlyclientip' => array('secpreset_cdn_poison_fastlyclientip_v1', 'Fastly-Client-IP'),
			'xclusterclientip' => array('secpreset_cdn_poison_xclusterclientip_v1', 'X-Cluster-Client-IP'),
			'xazureclientip' => array('secpreset_cdn_poison_xazureclientip_v1', 'X-Azure-ClientIP'),
			'xenvoyexternaladdr' => array('secpreset_cdn_poison_xenvoyexternaladdr_v1', 'X-Envoy-External-Address'),
			'cfconnectingipv6' => array('secpreset_cdn_poison_cfconnectingipv6_v1', 'CF-Connecting-IPv6'),
		);

		foreach ($cdnTrustedIpHeaders as $ruleKey => $def) {
			$rules[$ruleKey] = array(
				'chain' => $def[0],
				'feature' => 'xorig',
				'models' => array(
					'acl_header#present' => array(
						'header' => $def[1],
						'regex' => 1,
						'nc' => 1,
						'val' => '.*',
					),
					'acl_header#allow' => array(
						'header' => $def[1],
						'revers' => 1,
						'regex' => 1,
						'nc' => 1,
						'val' => '^' . $cdnRealIpItem . '(?:[[:space:]]*,[[:space:]]*' . $cdnRealIpItem . ')*$',
					),
				),
			);
		}

		$rules['forwarded'] = array(
			'chain' => self::CHAIN_POISON_FORWARDED,
			'feature' => 'xorig',
			'models' => array(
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
			),
		);
		$rules['upload'] = array(
			'chain' => self::CHAIN_UPLOAD,
			'models' => array('mark_post_file' => array(
				'filename' => $this->uploadPattern(),
				'icase' => 1,
			)),
		);
		$rules['req_nocache'] = array(
			'chain' => self::CHAIN_REQ_COOKIE_NOCACHE,
			'action' => 'continue',
			'models' => array(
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
					'v' => 'css|js|jpg|jpeg|png|gif|ico|svg|webp|avif|bmp|woff|woff2|ttf|otf|eot|map|webm|mp4|mp3|ogg|wav',
				),
				'mark_flag' => array('no_cache' => 1, 'no_disk_cache' => 1),
			),
		);
		$rules['req_auth_nocache'] = array(
			'chain' => self::CHAIN_REQ_AUTH_NOCACHE,
			'action' => 'continue',
			'feature' => 'req_nocache',
			'models' => array(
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
					'v' => 'css|js|jpg|jpeg|png|gif|ico|svg|webp|avif|bmp|woff|woff2|ttf|otf|eot|map|webm|mp4|mp3|ogg|wav',
				),
				'mark_flag' => array('no_cache' => 1, 'no_disk_cache' => 1),
			),
		);
		$cdnExploitPid = $this->exploitPattern();
		$rules['exploit_param'] = array(
			'chain' => self::CHAIN_EXPLOIT_PARAM,
			'feature' => 'exploit',
			'models' => array('mark_param' => array(
				'value' => $cdnExploitPid,
				'charset' => 'utf-8',
				'get' => 1,
				'post' => 1,
				'icase' => 1,
			)),
		);
		$rules['exploit_name'] = array(
			'chain' => self::CHAIN_EXPLOIT_NAME,
			'feature' => 'exploit',
			'models' => array('acl_reg_param' => array(
				'param' => $cdnExploitPid,
				'nc' => 1,
			)),
		);
		$rules['exploit_path'] = array(
			'chain' => self::CHAIN_EXPLOIT_PATH,
			'feature' => 'exploit',
			'models' => array('acl_reg_path' => array(
				'path' => $cdnExploitPid,
				'nc' => 1,
			)),
		);
		$cdnExploitHeaders = array(
			'exploit_cookie' => array(self::CHAIN_EXPLOIT_COOKIE, 'Cookie'),
			'exploit_referer' => array(self::CHAIN_EXPLOIT_REFERER, 'Referer'),
			'exploit_ua' => array(self::CHAIN_EXPLOIT_UA, 'User-Agent'),
			'exploit_xff' => array(self::CHAIN_EXPLOIT_XFF, 'X-Forwarded-For'),
		);

		foreach ($cdnExploitHeaders as $ruleKey => $def) {
			$rules[$ruleKey] = array(
				'chain' => $def[0],
				'feature' => 'exploit',
				'models' => array('acl_header' => array(
					'header' => $def[1],
					'regex' => 1,
					'nc' => 1,
					'val' => $cdnExploitPid,
				)),
			);
		}

		$cdnSqlPid = $this->sqlPattern();
		$rules['sql_param'] = array(
			'chain' => self::CHAIN_SQL_PARAM,
			'feature' => 'exploit',
			'models' => array('mark_param' => array(
				'value' => $cdnSqlPid,
				'charset' => 'utf-8',
				'get' => 1,
				'post' => 1,
				'icase' => 1,
			)),
		);
		$rules['sql_name'] = array(
			'chain' => self::CHAIN_SQL_NAME,
			'feature' => 'exploit',
			'models' => array('acl_reg_param' => array(
				'param' => $cdnSqlPid,
				'nc' => 1,
			)),
		);
		$rules['sql_path'] = array(
			'chain' => self::CHAIN_SQL_PATH,
			'feature' => 'exploit',
			'models' => array('acl_reg_path' => array(
				'path' => $cdnSqlPid,
				'nc' => 1,
			)),
		);
		$cdnSqlHeaders = array(
			'sql_cookie' => array(self::CHAIN_SQL_COOKIE, 'Cookie'),
			'sql_referer' => array(self::CHAIN_SQL_REFERER, 'Referer'),
			'sql_ua' => array(self::CHAIN_SQL_UA, 'User-Agent'),
			'sql_xff' => array(self::CHAIN_SQL_XFF, 'X-Forwarded-For'),
		);

		foreach ($cdnSqlHeaders as $ruleKey => $def) {
			$rules[$ruleKey] = array(
				'chain' => $def[0],
				'feature' => 'exploit',
				'models' => array('acl_header' => array(
					'header' => $def[1],
					'regex' => 1,
					'nc' => 1,
					'val' => $cdnSqlPid,
				)),
			);
		}

		$states = array();
		$failed = false;

		if (!$metaOk) {
			$errors = array_merge($errors, $metaErrors);
			$failed = true;
		}

		foreach ($rules as $ruleKey => $rule) {
			$feature = isset($rule['feature']) ? $rule['feature'] : $ruleKey;
			$oneErrors = array();
			$added = false;
			$ruleArr = array(
				'action' => isset($rule['action']) ? $rule['action'] : 'deny',
				'name' => $rule['chain'],
			);

			if (!$access->findChain(self::TABLE_EDGE, $rule['chain'])) {
				if ($access->addChain(self::TABLE_EDGE, $ruleArr, $rule['models'])) {
					$added = true;
					$out['changed'] = true;
				}
				else {
					$oneErrors[] = 'CDN 边缘规则写入失败: ' . $ruleKey;
				}
			}
			else if ($edgeNeedRefresh) {
				if ($access->editChain(self::TABLE_EDGE, $ruleArr, $rule['models'])) {
					$added = true;
					$out['changed'] = true;
				}
				else {
					$oneErrors[] = 'CDN 边缘规则更新失败: ' . $ruleKey;
				}
			}

			if (!empty($oneErrors)) {
				$errors = array_merge($errors, $oneErrors);
				$states[$feature] = 'failed';
				$failed = true;
			}
			else {
				$ruleState = $added ? 'applied' : 'skipped';

				if (!isset($states[$feature])) {
					$states[$feature] = $ruleState;
				}
				else if ($states[$feature] !== 'failed' && $ruleState === 'applied') {
					$states[$feature] = 'applied';
				}
			}
		}

		$mount = $this->ensureMount($access, self::TABLE_EDGE, $errors);

		if ($mount === false) {
			$failed = true;

			foreach ($states as $f => $st) {
				if ($st !== 'failed') {
					$states[$f] = 'failed';
				}
			}
		}
		else if ($mount === 'added') {
			$out['changed'] = true;

			foreach ($states as $f => $st) {
				if ($st === 'skipped') {
					$states[$f] = 'applied';
				}
			}
		}

		/* 全局响应防缓存污染：即使站点尚未同步到 CDN，带 Set-Cookie 的响应
		 * 也不得进入共享缓存。 */
		$respMap = array_fill_keys($respTables, true);

		$respErrors = array();

		if (!$this->ensureTable($respAccess, $respMap, self::TABLE_EDGE_RESP, $respErrors)) {
			$states['resp_nocache'] = 'failed';
			$states['resp_hardening'] = 'failed';
			$failed = true;
			$errors = array_merge($errors, $respErrors);
		}
		else {
			$respRules = array(
				'resp_nocache' => array(
					'chain' => self::CHAIN_RESP_NOCACHE,
					'models' => array(
						'acl_header' => array(
							'header' => 'Set-Cookie',
							'regex' => 1,
							'nc' => 1,
							'val' => '.*',
						),
						'mark_response_flag' => array('flagvalue' => 'nocache,nodiskcache,'),
					),
				),
				'resp_hardening' => array(
					'chain' => self::CHAIN_RESP_HARDENING,
					'models' => array(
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
						'mark_add_header#hsts' => array(
							'attr' => 'Strict-Transport-Security',
							'val' => 'max-age=31536000',
							'force' => 0,
						),
					),
				),
			);
			$respStates = array();

			foreach ($respRules as $feature => $rule) {
				$added = false;
				$ruleArr = array('action' => 'continue', 'name' => $rule['chain']);

				if (!$respAccess->findChain(self::TABLE_EDGE_RESP, $rule['chain'])) {
					if ($respAccess->addChain(self::TABLE_EDGE_RESP, $ruleArr, $rule['models'])) {
						$added = true;
						$out['changed'] = true;
					}
					else {
						$respErrors[] = 'CDN 全局响应规则写入失败: ' . $feature;
						$respStates[$feature] = 'failed';
					}
				}
				else if ($edgeNeedRefresh) {
					if ($respAccess->editChain(self::TABLE_EDGE_RESP, $ruleArr, $rule['models'])) {
						$added = true;
						$out['changed'] = true;
					}
					else {
						$respErrors[] = 'CDN 全局响应规则更新失败: ' . $feature;
						$respStates[$feature] = 'failed';
					}
				}

				if (!isset($respStates[$feature])) {
					$respStates[$feature] = $added ? 'applied' : 'skipped';
				}
			}

			if (empty($respErrors)) {
				$respMount = $this->ensureMount($respAccess, self::TABLE_EDGE_RESP, $respErrors);

				if ($respMount === false) {
					$respErrors[] = '挂载 CDN 全局响应防护表失败';

					foreach ($respStates as $f => $st) {
						if ($st !== 'failed') {
							$respStates[$f] = 'failed';
						}
					}
				}
				else if ($respMount === 'added') {
					$out['changed'] = true;

					foreach ($respStates as $f => $st) {
						if ($st === 'skipped') {
							$respStates[$f] = 'applied';
						}
					}
				}
			}
			else {
				foreach ($respStates as $f => $st) {
					if ($st !== 'failed') {
						$respStates[$f] = 'failed';
					}
				}
			}

			foreach ($respStates as $f => $st) {
				$states[$f] = $st;

				if ($st === 'failed') {
					$failed = true;
				}
			}

			if (!empty($respErrors)) {
				$errors = array_merge($errors, $respErrors);
			}
		}

		if (!$failed && $metaOk && !$access->findChain(self::TABLE_EDGE_META, self::META_VERSION)) {
			if ($access->addChain(self::TABLE_EDGE_META, array(
				'action' => 'continue',
				'name' => self::META_VERSION,
			))) {
				$out['changed'] = true;
			}
			else {
				$errors[] = '记录 CDN 预设版本标记失败';
				$failed = true;
			}
		}

		$rulesName = $this->rulesMetaName();
		if (!$failed && $metaOk && !$access->findChain(self::TABLE_EDGE_META, $rulesName)) {
			if ($access->addChain(self::TABLE_EDGE_META, array(
				'action' => 'continue',
				'name' => $rulesName,
			))) {
				$out['changed'] = true;
			}
			else {
				$errors[] = '记录 CDN 预设规则指纹失败';
				$failed = true;
			}
		}

		$out['features'] = $states;
		$out['ok'] = !$failed;
		$out['errors'] = $errors;
		return $out;
	}

	/**
	 * 应用 CDN 预设：逐站套用 Web 预设 + 本机边缘防护 + 触发节点同步。
	 *
	 * @return array ok/changed/mode/sites_ok/sites_failed/features_applied/features_skipped/edge/sync/errors
	 */
	public function apply($mode = self::MODE_STRICT)
	{
		$mode = strtolower(trim(is_scalar($mode) ? strval($mode) : ''));
		$presets = $this->presets();

		if ($mode === self::MODE_OFF) {
			return array(
				'ok' => true, 'changed' => false, 'mode' => $mode,
				'sites_ok' => 0, 'sites_failed' => 0,
				'features_applied' => 0, 'features_skipped' => 0,
				'edge' => array(), 'sync' => false, 'errors' => array(),
			);
		}

		if (!isset($presets[$mode])) {
			return array(
				'ok' => false, 'changed' => false, 'mode' => $mode,
				'sites_ok' => 0, 'sites_failed' => 0,
				'features_applied' => 0, 'features_skipped' => 0,
				'edge' => array(), 'sync' => false,
				'errors' => array('未知 CDN 预设模式: ' . $mode),
			);
		}

		$cfg = $presets[$mode];
		$rows = daocall('vhost', 'listCdnSyncSiteNames', array());

		if (!is_array($rows)) {
			return array(
				'ok' => false, 'changed' => false, 'mode' => $mode,
				'sites_ok' => 0, 'sites_failed' => 0,
				'features_applied' => 0, 'features_skipped' => 0,
				'edge' => array(), 'sync' => false,
				'errors' => array('读取 CDN 同步站点失败'),
			);
		}

		$names = array();

		foreach ($rows as $row) {
			$name = is_scalar($row) ? trim(strval($row)) : '';

			if ($name !== '' && substr($name, 0, 1) !== '@' && !isset($names[$name])) {
				$names[$name] = true;
			}
		}

		$res = array(
			'ok' => true, 'changed' => false, 'mode' => $mode,
			'sites_ok' => 0, 'sites_failed' => 0,
			'features_applied' => 0, 'features_skipped' => 0,
			'edge' => array(), 'sync' => false, 'errors' => array(),
		);

		foreach (array_keys($names) as $name) {
			$one = apicall('secpreset', 'applyToVhost', array($name, $cfg['web_mode']));

			if (!is_array($one)) {
				++$res['sites_failed'];
				$res['ok'] = false;
				$res['errors'][] = $name . ': Web 安全预设服务不可用';
				continue;
			}

			if (!empty($one['ok'])) {
				++$res['sites_ok'];
			}
			else {
				++$res['sites_failed'];
				$res['ok'] = false;
				$errs = isset($one['errors']) && is_array($one['errors']) ? $one['errors'] : array();
				$res['errors'][] = $name . ': ' . implode('; ', $errs);
			}

			if (!empty($one['changed'])) {
				$res['changed'] = true;
			}

			if (isset($one['features']) && is_array($one['features'])) {
				foreach ($one['features'] as $state) {
					if ($state === 'applied') {
						++$res['features_applied'];
					}
					else if ($state === 'skipped') {
						++$res['features_skipped'];
					}
				}
			}
		}

		$edge = $this->applyEdgeGuard($cfg);

		if (!$edge['ok']) {
			$res['ok'] = false;
			$res['errors'] = array_merge($res['errors'], $edge['errors']);
		}

		if (!empty($edge['changed'])) {
			$res['changed'] = true;
		}

		$res['edge'] = $edge['features'];

		foreach ($edge['features'] as $state) {
			if ($state === 'applied') {
				++$res['features_applied'];
			}
			else if ($state === 'skipped') {
				++$res['features_skipped'];
			}
		}

		if ($res['changed']) {
			$sync = apicall('cdnPrimary', 'sync_all', array());

			if ($sync === false) {
				$res['ok'] = false;
				$res['errors'][] = '触发 CDN 节点全量同步失败';
			}
			else if (is_array($sync) && array_key_exists('success', $sync) && empty($sync['success'])) {
				$res['ok'] = false;
				$res['errors'][] = '触发 CDN 节点全量同步失败（部分节点未同步）';
			}
			else {
				$res['sync'] = true;
			}
		}

		return $res;
	}

	/**
	 * 新建站点自动套用 CDN 预设（对应设置 cdn_preset_mode）。
	 */
	public function applyForNewVhost($vhost)
	{
		$vhost = is_string($vhost) ? trim($vhost) : '';
		$mode = daocall('setting', 'get', array('cdn_preset_mode'));
		$mode = strtolower(trim(is_scalar($mode) ? strval($mode) : ''));
		$presets = $this->presets();

		if (!isset($presets[$mode]) || !$this->validVhost($vhost)) {
			return array(
				'enabled' => false, 'ok' => true, 'changed' => false,
				'vhost' => $vhost, 'mode' => $mode,
				'features' => array(), 'errors' => array(),
			);
		}

		$one = apicall('secpreset', 'applyToVhost', array($vhost, $presets[$mode]['web_mode']));

		if (!is_array($one)) {
			return array(
				'enabled' => true, 'ok' => false, 'changed' => false,
				'vhost' => $vhost, 'mode' => $mode,
				'features' => array(), 'errors' => array('Web 安全预设服务不可用'),
			);
		}

		$errors = isset($one['errors']) && is_array($one['errors']) ? $one['errors'] : array();
		$ok = !empty($one['ok']);
		$changed = !empty($one['changed']);

		if (!$ok && empty($errors)) {
			$errors[] = 'CDN 安全预设应用失败';
		}

		/* 新建站点同样补齐本机边缘防护表（方法/扫描器/敏感路径），旧实现只在
		 * 全量 apply() 时写边缘表，建站自动套用后边缘规则缺失直到下次手动应用。
		 * 边缘表写失败只并入 errors，不反转 Web 预设的 ok（调用方按需告警）。 */
		$edge = $this->applyEdgeGuard($presets[$mode]);

		if (!empty($edge['changed'])) {
			$changed = true;
		}

		if (!empty($edge['errors'])) {
			$errors = array_merge($errors, $edge['errors']);
		}

		if ($changed) {
			$sync = apicall('cdnPrimary', 'sync_all', array());

			if ($sync === false) {
				$ok = false;
				$errors[] = '触发 CDN 节点全量同步失败';
			}
			else if (is_array($sync) && array_key_exists('success', $sync) && empty($sync['success'])) {
				$ok = false;
				$errors[] = '触发 CDN 节点全量同步失败（部分节点未同步）';
			}
		}

		return array(
			'enabled' => true,
			'ok' => $ok,
			'changed' => $changed,
			'vhost' => $vhost,
			'mode' => $mode,
			'features' => isset($one['features']) && is_array($one['features']) ? $one['features'] : array(),
			'errors' => $errors,
		);
	}
}
