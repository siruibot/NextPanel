<?php
needRole('admin');

/**
 * acme.sh 免费 SSL 证书管理（HTTP-01 + DNS-01 泛域名 + 多 CA + 失败节流）
 *
 * 通过 acme.sh（已随 install.sh 集成在 kangle 容器 /root/.acme.sh）：
 *   - HTTP-01：webroot 验证，签单域名证书（历史行为，保留）；
 *   - DNS-01：经 framework/api/dnsapi.api.php 的 11 家 DNS 平台适配
 *     （aliyun/dnspod/huaweicloud/baidu/xinnet/volcengine/dnsla/
 *      cloudflare/route53/namesilo/powerdns）自动加/删 _acme-challenge
 *     TXT 记录，支持 *.example.com 泛域名；
 *   - 多 CA：letsencrypt / zerossl / google / letsencrypt-staging
 *     （即 acme.sh --server）；
 *   - 节流：framework/api/acmethrottle.api.php，同域名连续失败 3 次
 *     后在冷却窗口内拒绝再次发起（防 Let's Encrypt 速率限制封禁）。
 */
class AcmesslControl extends control
{
	private $acmeHome = '/root/.acme.sh';
	private $acmeBin;

	/** 允许选择的 CA（acme.sh --server 取值；staging 用完整 URL 便于联调） */
	private $caList = array(
		'letsencrypt' => 'Let\'s Encrypt（默认）',
		'zerossl'     => 'ZeroSSL（需账户邮箱）',
		'google'      => 'Google Trust Services',
		'staging'     => 'LE Staging（测试专用，不计生产配额）',
	);

	public function __construct()
	{
		parent::__construct();
		$this->acmeBin = $this->acmeHome . '/acme.sh';
		if (ep_request_str('a') === 'apply') {
			$this->ctllog('boot a=apply');
			@register_shutdown_function(array($this, 'logShutdown'));
		}
	}

	/** 诊断：请求结束时打点（区分“代码跑完但响应没送出”与“代码卡住”） */
	public function logShutdown()
	{
		$this->ctllog('shutdown');
	}

	// ───────────────────────── 基础工具 ─────────────────────────

	/**
	 * 执行 acme.sh 命令并返回输出
	 * @param string|array $args 命令参数（字符串为历史兼容写法；数组形式逐项转义，杜绝拼接注入）
	 * @param array  $env  额外注入的环境变量（DNS 凭据 / bridge token）
	 */
	private function execAcme($args, $env = array())
	{
		if (!file_exists($this->acmeBin)) {
			return array('code' => -1, 'output' => 'acme.sh 未安装，请检查 install.sh 是否执行成功。');
		}
		if (is_array($args)) {
			$parts = array();
			foreach ($args as $a) {
				if (!is_scalar($a)) {
					continue;
				}
				$parts[] = escapeshellarg(strval($a));
			}
			$args = implode(' ', $parts);
		}
		// shell 前置赋值形式：VAR='esc'，变量名先经白名单校验，值 escapeshellarg
		$envstr = '';
		foreach ($env as $k => $v) {
			if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $k)) {
				continue;
			}
			$envstr .= $k . '=' . escapeshellarg(strval($v)) . ' ';
		}
		$cmd = 'HOME=' . escapeshellarg($this->acmeHome) . ' ' . $envstr
			. escapeshellcmd($this->acmeBin) . ' ' . $args . ' 2>&1';

		/* DNS / CA 网络异常时 acme.sh 可能无限等待；用 coreutils timeout 兜底，
		 * 避免长期占用一个 FPM worker。未安装 timeout 时保持原行为。 */
		$secs = intval(getenv('EP_ACME_TIMEOUT')) > 0 ? intval(getenv('EP_ACME_TIMEOUT')) : 900;

		foreach (array('/usr/bin/timeout', '/bin/timeout') as $bin) {
			if (is_executable($bin)) {
				$cmd = escapeshellarg($bin) . ' ' . $secs . ' ' . $cmd;
				break;
			}
		}

		@set_time_limit(3600);

		/* 签发/续期是分钟级操作（上限 900s）。PHP 会话默认整请求持有文件锁，
		 * 不释放会让同一管理员打开的其他面板页面（包括状态轮询）全部排队，
		 * 表现为「点签发后整个后台卡住」。鉴权与 CSRF 校验都已完成，这里
		 * 可以安全关闭会话写锁；$_SESSION 数组仍可读，不影响后续逻辑。 */
		if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
			@session_write_close();
		}

		exec($cmd, $output, $code);

		if ($code === 124) {
			$output[] = 'acme.sh 执行超时（' . $secs . ' 秒）';
		}

		return array('code' => $code, 'output' => implode("\n", $output));
	}

	/**
	 * 查找 acme.sh 为某个域名生成的证书目录（兼容 ECC 后缀 _ecc）
	 */
	private function getCertDir($domain)
	{
		$domain = trim($domain);

		/* 域名直接参与拼接证书目录：只接受普通域名或 *.domain 形式，
		 * 杜绝 `../../` 之类穿越到 acmeHome 之外读取其他目录的证书。 */
		if (!preg_match('/^(\*\.)?[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/', $domain)
			|| strpos($domain, '..') !== false) {
			return false;
		}

		$candidates = array(
			$this->acmeHome . '/' . $domain,
			$this->acmeHome . '/' . $domain . '_ecc',
		);
		foreach ($candidates as $dir) {
			if (!is_link($dir) && is_dir($dir) && file_exists($dir . '/fullchain.cer')) {
				return $dir;
			}
		}
		return false;
	}

	/**
	 * 统一解析证书目录（兼容 ECC 后缀 _ecc）下的真实域名与证书文件。
	 * acme.sh 的 ECC 目录名为 <domain>_ecc，但目录内 conf/key 文件名是真实域名（不带 _ecc）。
	 */
	private function getRealDomainFromCertDir($certDir)
	{
		$dirName = basename(rtrim(strval($certDir), '/'));
		$realDomain = preg_replace('/_ecc$/', '', $dirName);
		$candidates = array();
		$confFile = $certDir . '/' . $realDomain . '.conf';

		if (file_exists($confFile)) {
			$candidates[] = $confFile;
		}

		/* glob 在目录不可读/被删除时返回 false，直接 foreach 在 PHP 8 告警；
		 * .conf 可能被异常版本写坏或写成 key[] 数组，逐项要求标量合法域名，
		 * 防止数组参与路径拼接或 ../ 穿越证书目录。 */
		$confs = @glob($certDir . '/*.conf');

		if (is_array($confs)) {
			foreach ($confs as $cf) {
				$candidates[] = $cf;
			}
		}

		foreach ($candidates as $cf) {
			$conf = @parse_ini_file($cf);

			if (!is_array($conf) || !isset($conf['Le_Domain']) || !is_scalar($conf['Le_Domain'])) {
				continue;
			}

			$d = trim(strval($conf['Le_Domain']));

			if ($d !== '' && strpos($d, '..') === false
				&& preg_match('/^(\*\.)?[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/', $d)) {
				return $d;
			}
		}

		return is_string($realDomain) ? $realDomain : '';
	}

	/**
	 * 获取所有 acme.sh 已申请证书列表
	 */
	private function getCertList()
	{
		$certs = array();
		$dir = $this->acmeHome;
		if (!is_dir($dir)) {
			return $certs;
		}
		$dh = opendir($dir);
		if (!$dh) {
			return $certs;
		}
		while (($entry = readdir($dh)) !== false) {
			if ($entry == '.' || $entry == '..' || $entry == 'account.conf' || $entry == 'ca') {
				continue;
			}
			if (in_array($entry, array('dnsapi', 'deploy', 'notify', 'log', 'src'), true)) {
				continue;
			}
			$domainDir = $dir . '/' . $entry;
			if (is_link($domainDir) || !is_dir($domainDir)) {
				continue;
			}
			$realDomain = $this->getRealDomainFromCertDir($domainDir);
			if ($realDomain === '') {
				continue;
			}
			$confFile   = $domainDir . '/' . $realDomain . '.conf';
			$crtFile    = $domainDir . '/fullchain.cer';
			$keyFile    = $domainDir . '/' . $realDomain . '.key';
			if (!file_exists($confFile) || !file_exists($crtFile) || !file_exists($keyFile)) {
				continue;
			}
			$conf = @parse_ini_file($confFile);
			$conf = is_array($conf) ? $conf : array();
			$domain = $realDomain;
			$api_raw = isset($conf['Le_API']) && is_scalar($conf['Le_API']) ? strval($conf['Le_API']) : '';
			$certs[] = array(
				'domain'    => $domain,
				'base_domain' => preg_replace('/^\*\./', '', $domain),
				'is_wildcard' => strpos($domain, '*') === 0 ? 1 : 0,
				'crt_file'  => $crtFile,
				'key_file'  => $keyFile,
				'server'    => $api_raw !== '' ? $this->caLabelFromApi($api_raw) : '',
				'dns_plugin' => isset($conf['Le_DNS']) && is_scalar($conf['Le_DNS']) ? strval($conf['Le_DNS']) : '',
				'Le_CertCreateTimeStr' => isset($conf['Le_CertCreateTimeStr']) && is_scalar($conf['Le_CertCreateTimeStr']) ? strval($conf['Le_CertCreateTimeStr']) : '',
				'Le_NextRenewTimeStr'  => isset($conf['Le_NextRenewTimeStr']) && is_scalar($conf['Le_NextRenewTimeStr']) ? strval($conf['Le_NextRenewTimeStr']) : '',
			);
		}
		closedir($dh);
		return $certs;
	}

	private function caLabelFromApi($api)
	{
		if (!is_scalar($api)) {
			return '';
		}

		$api = strval($api);

		if (strpos($api, 'letsencrypt.org') !== false) {
			return strpos($api, 'acme-staging') !== false ? 'LE Staging' : 'Let\'s Encrypt';
		}
		if (strpos($api, 'zerossl.com') !== false) {
			return 'ZeroSSL';
		}
		if (strpos($api, 'pki.goog') !== false) {
			return 'Google';
		}
		if (strpos($api, 'ssl.com') !== false) {
			return 'SSL.com';
		}
		return $api;
	}

	/**
	 * 获取虚拟主机列表（含绑定的域名），用于前端选择
	 */
	private function getVhostList()
	{
		$vhosts = daocall('vhost', 'listVhostNotcdn', array());
		if (empty($vhosts) || !is_array($vhosts)) {
			return array();
		}

		/* 一次取回全部站点的域名，避免「每个站点一次查询」的 N+1。 */
		$names = array();
		foreach ($vhosts as $v) {
			if (is_array($v) && isset($v['name'])) {
				$names[] = strval($v['name']);
			}
		}

		$domain_map = count($names) > 0
			? daocall('vhostinfo', 'getDomainMap', array($names))
			: array();
		$domain_map = is_array($domain_map) ? $domain_map : array();

		foreach ($vhosts as $k => $v) {
			$domainNames = array();
			$name = (is_array($v) && isset($v['name'])) ? strval($v['name']) : '';

			if ($name !== '' && isset($domain_map[$name]) && is_array($domain_map[$name])) {
				foreach ($domain_map[$name] as $d) {
					if (is_array($d) && isset($d['name'])) {
						$domainNames[] = $d['name'];
					}
				}
			}
			$vhosts[$k]['domains'] = $domainNames;
		}
		return $vhosts;
	}

	/**
	 * 根据域名查找绑定的 vhost
	 */
	private function findVhostByDomain($domain)
	{
		$domain = strtolower(trim($domain));
		$vhosts = $this->getVhostList();
		if (empty($vhosts)) {
			return null;
		}
		foreach ($vhosts as $v) {
			if (in_array($domain, $v['domains'])) {
				return $v;
			}
		}
		return null;
	}

	/** 期望 JSON 响应？（AJAX 或显式 format=json；节流拦截必须回结构化 JSON） */
	private function wantJson()
	{
		return (function_exists('isAjaxRequest') && isAjaxRequest())
			|| ep_request_str('format') === 'json';
	}

	private function outJson($arr)
	{
		if (!headers_sent()) {
			header('Content-Type: application/json; charset=utf-8');
		}
		exit(json_encode($arr));
	}

	/** alert 风格回显（保留旧交互），消息与跳转地址按 JavaScript 字符串编码 */
	private function alertGo($msg, $goto)
	{
		$safeMsg = ep_json_for_script(strval($msg));
		if ($goto === 'back') {
			exit("<script>alert({$safeMsg});history.go(-1);</script>");
		}
		$safeGoto = ep_json_for_script(strval($goto));
		exit("<script>alert({$safeMsg});location.href={$safeGoto};</script>");
	}

	/** 桥接平台长效续签 token 落盘（root 私有文件；失败静默） */
	private function writePermToken($credId)
	{
		$pt = apicall('dnsapi', 'permHookToken', array(intval($credId)));
		if (!$pt) {
			return;
		}
		$f = $this->acmeHome . '/dnsapi/ep_renew_token';
		// token 含 DNS API 权限：原子写入并在 rename 前收紧为 chmod 0600；
		// 失败保留旧 token，不让 0644 文件或半截 token 出现在目标路径。
		if (!ep_write_file_atomic($f, $pt, 0600)) {
			$this->ctllog('writePermToken failed (disk/permission)');
			return;
		}
	}

	/** 控制器诊断日志（写 safe_dir/dnsapi.log，与 dnsapi.apilog 同文件；静默失败） */
	private function ctllog($msg)
	{
		$f = rtrim($GLOBALS['safe_dir'], '/') . '/dnsapi.log';
		/* 诊断日志用原子写入：并发签发/续签同时追加时 FILE_APPEND 仍可能交错，
		 * 且无长度校验短写会截断行；有 ep_write_file_atomic 时走随机临时文件。 */
		$line = date('Y-m-d H:i:s') . ' acmessl[' . $msg . "]\n";

		if (function_exists('ep_write_file_atomic') && is_file($f)) {
			$old = @file_get_contents($f);

			if ($old !== false && strlen($old) > 131072) {
				$old = substr($old, -65536);
			}

			@ep_write_file_atomic($f, ($old === false ? '' : $old) . $line, 0644);
			return;
		}

		@file_put_contents($f, $line, FILE_APPEND | LOCK_EX);
	}

	/** 域名/泛域名格式校验 */
	private function checkDomainInput($domain)
	{
		return (bool) preg_match('/^(\*\.)?[a-z0-9\-\.\x80-\xff]+\.[a-z]{2,}$/iu', strtolower(trim($domain, '.')));
	}

	// ───────────────────────── 页面 ─────────────────────────

	/**
	 * 证书列表页（含 DNS 凭据入口与节流状态横幅）
	 */
	public function index()
	{
		$blocked = apicall('acmethrottle', 'listBlocked', array());
		$creds = apicall('dnsapi', 'listCredentials', array());
		$this->_tpl->assign('certs', $this->getCertList());
		$this->_tpl->assign('blocked', is_array($blocked) ? $blocked : array());
		// listCredentials 失败返回 false，count(false) 在 PHP 8 抛 TypeError。
		$this->_tpl->assign('cred_count', is_array($creds) ? count($creds) : 0);
		return $this->_tpl->fetch('acmessl/list.html');
	}

	/**
	 * 申请证书表单页（HTTP-01 旧入口，保留）
	 */
	public function applyForm()
	{
		$this->_tpl->assign('vhosts', $this->getVhostList());
		return $this->_tpl->fetch('acmessl/apply.html');
	}

	/**
	 * DNS 凭据管理页：11 家 provider 表单 + 凭据列表 + 节流解除
	 */
	public function dnsconfig()
	{
		$providers = apicall('dnsapi', 'providers', array());
		$creds = apicall('dnsapi', 'listCredentials', array());
		$blocked = apicall('acmethrottle', 'listBlocked', array());
		$fail_limit = apicall('acmethrottle', 'failLimit', array());
		$this->_tpl->assign('providers', is_array($providers) ? $providers : array());
		$this->_tpl->assign('creds', is_array($creds) ? $creds : array());
		$this->_tpl->assign('blocked', is_array($blocked) ? $blocked : array());
		$this->_tpl->assign('fail_limit', intval(is_scalar($fail_limit) ? $fail_limit : 0));
		$this->_tpl->assign('vhosts', $this->getVhostList());
		return $this->_tpl->fetch('acmessl/dnsconfig.html');
	}

	/**
	 * DNS TXT 记录管理页
	 */
	public function dns()
	{
		$creds = apicall('dnsapi', 'listCredentials', array());
		$this->_tpl->assign('creds', is_array($creds) ? $creds : array());
		return $this->_tpl->fetch('acmessl/dns.html');
	}

	// ───────────────────────── DNS 凭据 AJAX ─────────────────────────

	public function dnsconfigSave()
	{
		$this->require_post();
		$data = array(
			'id'         => intval(ep_request_str('id')),
			'provider'   => ep_request_str('provider'),
			'name'       => ep_request_str('name'),
			'domain'     => ep_request_str('domain'),
			'remark'     => ep_request_str('remark'),
			'credential' => isset($_REQUEST['fields']) && is_array($_REQUEST['fields']) ? $_REQUEST['fields'] : array(),
		);
		$ret = apicall('dnsapi', 'saveCredential', array($data));
		if ($ret['code'] == 0) {
			audit('acmessl', 'dnsconfigSave', $data['provider'] . ':' . $data['name'], 'success', array('id' => $ret['id'], 'edit' => $data['id'] > 0));
		}
		$this->outJson($ret);
	}

	public function dnsconfigDelete()
	{
		$this->require_post();
		$ret = apicall('dnsapi', 'deleteCredential', array(intval(ep_request_str('id'))));
		$this->outJson($ret);
	}

	public function dnsconfigTest()
	{
		$this->require_post();
		// 凭据探测会真实请求外部 DNS 平台，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$ret = apicall('dnsapi', 'testCredential', array(intval(ep_request_str('id'))));
		$this->outJson($ret);
	}

	public function dnsconfigDefault()
	{
		$this->require_post();
		$ret = apicall('dnsapi', 'setDefault', array(intval(ep_request_str('id'))));
		$this->outJson($ret);
	}

	/** provider 表单字段定义（JSON，供前端动态渲染） */
	public function dnsconfigProviders()
	{
		$this->outJson(array('code' => 0, 'providers' => apicall('dnsapi', 'providers', array())));
	}

	// ───────────────────────── TXT 管理 AJAX ─────────────────────────

	public function dnsList()
	{
		// 记录列表会真实请求外部 DNS 平台，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$cred = intval(ep_request_str('cred'));
		$domain = ep_request_str('domain');
		$filter = ep_request_str('host');
		if ($cred <= 0) {
			$this->outJson(array('code' => 1, 'msg' => '请选择 DNS 凭据', 'rows' => array()));
		}
		$ret = apicall('dnsapi', 'listRecords', array($cred, $domain, $filter));
		$this->outJson($ret);
	}

	public function dnsRecordDel()
	{
		$this->require_post();
		// 删除远端解析记录会等待外部 DNS 平台响应，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$cred = intval(ep_request_str('cred'));
		$zone = ep_request_str('zone');
		$rid = ep_request_str('record_id');
		$ret = apicall('dnsapi', 'deleteRecord', array($cred, $zone, $rid));

		if (!is_array($ret)) {
			$ret = array('code' => 1, 'msg' => '删除 DNS 记录失败');
		}

		if (isset($ret['code']) && is_scalar($ret['code']) && intval($ret['code']) === 0) {
			audit('acmessl', 'dnsRecordDel', $zone . '#' . $rid, 'success', array('cred' => $cred));
		}

		$this->outJson($ret);
	}

	// ───────────────────────── 节流 AJAX ─────────────────────────

	public function throttleStatus()
	{
		$domain = ep_request_str('domain');
		if ($domain === '') {
			$this->outJson(array('code' => 0, 'blocked' => apicall('acmethrottle', 'listBlocked', array())));
		}
		$s = apicall('acmethrottle', 'status', array($domain));

		if (!is_array($s)) {
			$s = array();
		}

		$s['code'] = 0;
		$this->outJson($s);
	}

	public function throttleClear()
	{
		$this->require_post();
		$domain = ep_request_str('domain');
		$ret = apicall('acmethrottle', 'clear', array($domain));
		$this->outJson($ret);
	}

	// ───────────────────────── 申请 / 续签 ─────────────────────────

	/**
	 * CA 参数解析：白名单值直接进 --server，staging 映射为测试目录 URL
	 */
	private function caServerArg($ca)
	{
		$ca = strtolower(trim($ca));
		switch ($ca) {
		case 'zerossl': return 'zerossl';
		case 'google':  return 'google';
		case 'staging': return 'https://acme-staging-v02.api.letsencrypt.org/directory';
		case 'letsencrypt':
		case '':
		default:        return 'letsencrypt';
		}
	}

	/**
	 * 执行证书申请
	 *
	 * 模式：
	 *   mode=http（默认，兼容旧行为）：webroot HTTP-01，单域名；
	 *   mode=dns：DNS-01，支持 *.泛域名；凭据来自 dns_credential；
	 *             签发前先做 DNS 连通性预检（防把 CA 配额烧在坏凭据上），
	 *             同域连续失败 3 次触发 acme_order_guard 节流。
	 */
	public function apply()
	{
		$this->require_post();
		// 签发预检与 CA 请求可能为分钟级操作，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$this->ctllog('apply enter');
		$domain = strtolower(ep_request_str('domain'));
		$vhostName = ep_request_str('vhost');
		$mode = ep_request_str('mode') === 'dns' ? 'dns' : 'http';
		$ca = $this->caServerArg(ep_request_str('ca'));
		$email = ep_request_str('email');
		$keytype = ep_request_str('keytype') === 'rsa' ? 'rsa' : 'ecc';
		$include_root = ep_request_str('no_root') !== '1';
		$cred_id = intval(ep_request_str('cred'));

		if (empty($domain) || !$this->checkDomainInput($domain)) {
			$this->failOut('域名格式不正确（支持 *.example.com 泛域名）');
		}
		if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$this->failOut('邮箱格式不正确');
		}

		// 节流判定（泛域名按裸域计，与 guard 行主键一致）
		$guard_domain = preg_replace('/^\*\./', '', $domain);
		$this->ctllog('guard-check ' . $guard_domain);
		$gate = apicall('acmethrottle', 'guard', array($guard_domain));
		if ($gate !== true) {
			audit('acmessl', 'applyThrottled', $guard_domain, 'deny', array('fail_count' => $gate['fail_count'], 'wait' => $gate['wait']));
			$this->outJson($gate); // 验收点：第 4 次 apply 返回 throttle JSON
		}

		if ($mode === 'http') {
			$this->applyHttp($domain, $vhostName, $ca, $keytype, $email);
			return; // 不会到达
		}

		$this->applyDns($domain, $vhostName, $ca, $keytype, $email, $cred_id, $include_root, $guard_domain);
	}

	private function failOut($msg)
	{
		if ($this->wantJson()) {
			$this->outJson(array('code' => 1, 'msg' => $msg));
		}
		$this->alertGo($msg, 'back');
	}

	/** 失败记录（申请未完成 CA 流程也算一次失败尝试，进入节流计数） */
	private function failAttempt($guard_domain, $msg, $provider = '', $ca = '')
	{
		apicall('acmethrottle', 'recordFail', array($guard_domain, $msg, $provider, $ca));
		$s = apicall('acmethrottle', 'status', array($guard_domain));
		if ($this->wantJson()) {
			$this->outJson(array(
				'code' => 1,
				'msg' => $msg,
				'fail_count' => intval($s['fail_count']),
				'limit' => apicall('acmethrottle', 'failLimit', array()),
				'blocked' => !empty($s['blocked']),
			));
		}
		$this->alertGo($msg, 'back');
	}

	/**
	 * HTTP-01 申请（历史路径，行为对齐旧版；补齐节流计数）
	 */
	private function applyHttp($domain, $vhostName, $ca, $keytype, $email)
	{
		$guard_domain = preg_replace('/^\*\./', '', $domain);
		if (strpos($domain, '*') !== false) {
			$this->failAttempt($guard_domain, 'HTTP-01 不支持泛域名，请改用 DNS-01 验证');
		}
		$user = array();
		if (!empty($vhostName)) {
			$user = daocall('vhost', 'getVhost', array($vhostName));
		}
		if (empty($user) || empty($user['doc_root'])) {
			$user = $this->findVhostByDomain($domain);
		}
		if (empty($user) || empty($user['doc_root'])) {
			$this->failAttempt($guard_domain, '未找到该域名绑定的虚拟主机，请先在域名绑定中添加该域名。', 'http', $ca);
		}

		// HTTP-01 webroot 必须是站点实际托管的 web 根目录：doc_root + subdir（默认 /wwwroot）。
		// 否则 acme.sh 会把 challenge 写到 doc_root/.well-known/acme-challenge，
		// 而 :80 虚拟主机实际托管的是 doc_root/wwwroot，Let's Encrypt 去取时返回 404。
		$subdir = (!empty($user['subdir'])) ? $user['subdir'] : '/wwwroot';
		$webroot = rtrim($user['doc_root'], '/') . '/' . ltrim($subdir, '/');
		if (!$this->ensureDocRoot($webroot, $user['uid'], $user['gid'])) {
			$this->failAttempt($guard_domain, '无法创建网站目录：' . $webroot, 'http', $ca);
		}

		$args = array('--issue', '-d', $domain, '--webroot', $webroot, '--home', $this->acmeHome, '--server', $ca);
		if ($keytype === 'ecc') {
			$args[] = '--keylength';
			$args[] = 'ec-256';
		}
		if ($email !== '') {
			$args[] = '--accountemail';
			$args[] = $email;
		}
		$result = $this->execAcme($args);
		$certDir = $this->getCertDir($domain);
		if (empty($certDir)) {
			$this->failAttempt($guard_domain, '证书申请失败：' . substr(preg_replace('/\s+/u', ' ', $result['output']), -300), 'http', $ca);
		}
		apicall('acmethrottle', 'recordSuccess', array($guard_domain));
		$deployMsg = '';
		if (!empty($vhostName)) {
			$dr = $this->deployCertToVhost($domain, $vhostName);
			$deployMsg = ($dr === true) ? '，并已自动应用到网站 ' . $vhostName : '，但自动部署失败：' . $dr;
		}
		audit('acmessl', 'apply', $domain, 'success', array('mode' => 'http', 'ca' => $ca));
		if ($this->wantJson()) {
			$this->outJson(array('code' => 0, 'msg' => '证书申请成功' . $deployMsg, 'domain' => $domain));
		}
		$this->alertGo('证书申请成功' . $deployMsg, '?c=acmessl&a=index');
	}

	/**
	 * DNS-01 申请（含泛域名）
	 */
	private function applyDns($domain, $vhostName, $ca, $keytype, $email, $cred_id, $include_root, $guard_domain)
	{
		$provider = '';
		$t_all = microtime(true);
		$step = function ($name) use (&$t_all) {
			$n = round((microtime(true) - $t_all) * 1000);
			@error_log("acmessl[applyDns] {$name} +{$n}ms");
			$f = rtrim($GLOBALS['safe_dir'], '/') . '/dnsapi.log';
			if (function_exists('ep_write_file_atomic')) {
				$old = is_file($f) ? @file_get_contents($f) : '';
				$old = ($old === false) ? '' : $old;

				if (strlen($old) > 262144) {
					$old = substr($old, -131072);
				}

				@ep_write_file_atomic($f, $old . date('Y-m-d H:i:s') . " acmessl[applyDns] {$name} +{$n}ms\n", 0644);
			}
			else {
				@file_put_contents($f, date('Y-m-d H:i:s') . " acmessl[applyDns] {$name} +{$n}ms\n", FILE_APPEND | LOCK_EX);
			}
		};
		$step('enter');
		// 1) 选凭据
		$cred = apicall('dnsapi', 'pickCredentialForDomain', array($guard_domain, $cred_id));
		if (!$cred) {
			$this->failAttempt($guard_domain, '未找到可用的 DNS 凭据，请先在「DNS 凭据」页添加（' . $guard_domain . ' 无匹配且无默认凭据）。', '', $ca);
		}
		$step('pickCredential');
		$provider = $cred['provider'];

		// 2) DNS 连通性预检：坏凭据直接失败，不消耗 CA 订单配额。
		//    这一步会真实组装并发起服务商 API 签名请求（面板日志可见端点），
		//    假 key 时返回结构化失败（验收点）。
		$probe = apicall('dnsapi', 'testCredential', array(intval($cred['id'])));
		$step('probe');
		if ($probe['code'] != 0) {
			$this->failAttempt($guard_domain, 'DNS 预检失败：' . $probe['msg'], $provider, $ca);
		}

		// 3) 组装 --dns 插件与环境变量
		$providers = apicall('dnsapi', 'providers', array());
		if (!isset($providers[$provider])) {
			$this->failAttempt($guard_domain, '凭据平台不受支持：' . $provider, $provider, $ca);
		}
		$plugin = $providers[$provider]['plugin'];
		$env = array();
		$bridge = in_array($provider, array('xinnet', 'dnsla'), true) || !$providers[$provider]['env'];
		if ($bridge) {
			// acme.sh 3.1.8 无 dns_xinnet / dns_dnsla 原生插件（远端容器实测），
			// 用面板 bridge：写插件脚本 + 一次性 hook token 回调 dnsapi.api.php
			if (!apicall('dnsapi', 'installBridgePlugins', array($this->acmeHome))) {
				$this->failAttempt($guard_domain, '无法写入 acme.sh bridge 插件目录（' . $this->acmeHome . '/dnsapi）', $provider, $ca);
			}
			$token = apicall('dnsapi', 'issueHookToken', array(intval($cred['id']), $guard_domain));
			if (!$token) {
				$this->failAttempt($guard_domain, '无法生成 DNS hook token', $provider, $ca);
			}
			// 长效续签 token 落盘（供 acme.sh 每日 cron --cron 桥接续签，
			// 等价原生插件把 key 持久化进 account.conf）
			$this->writePermToken($cred['id']);
			$env = array(
				'EP_ACME_API'   => $this->dnsapiFile(),
				'EP_ACME_PHP'   => ep_php_cli_binary(),
				'EP_ACME_HOOK_TOKEN' => $token,
				'EP_ACME_HOOK_LOG'   => $this->acmeHome . '/acme_hook.log',
			);
		}
		else {
			$nenv = apicall('dnsapi', 'credentialEnv', array(intval($cred['id'])));
			if ($nenv === false) {
				$this->failAttempt($guard_domain, '凭据解密失败或必填项缺失', $provider, $ca);
			}
			$env = $nenv;
		}

		// 4) issue 命令（泛域名：*.x 为主 + 可选裸域 SAN；TXT 都落在 _acme-challenge.x）
		$args = array('--issue', '-d', $domain);
		$root = preg_replace('/^\*\./', '', $domain);
		if ($root !== $domain && $include_root) {
			$args[] = '-d';
			$args[] = $root;
		}
		$args[] = '--dns';
		$args[] = $plugin;
		$args[] = '--home';
		$args[] = $this->acmeHome;
		$args[] = '--server';
		$args[] = $ca;
		if ($keytype === 'ecc') {
			$args[] = '--keylength';
			$args[] = 'ec-256';
		}
		if ($email !== '') {
			$args[] = '--accountemail';
			$args[] = $email;
		}
		$result = $this->execAcme($args, $env);

		// 5) 判定与善后
		$certDir = $this->getCertDir($domain);
		if ($certDir === false && $root !== $domain && $include_root) {
			$certDir = $this->getCertDir($root);
		}
		if (empty($certDir)) {
			// bridge 场景收尾丢弃 token
			if ($bridge && !empty($env['EP_ACME_HOOK_TOKEN'])) {
				apicall('dnsapi', 'dropHookToken', array($env['EP_ACME_HOOK_TOKEN']));
			}
			$this->failAttempt($guard_domain, 'DNS-01 证书申请失败（' . $provider . '）：'
				. substr(preg_replace('/\s+/u', ' ', $result['output']), -300), $provider, $ca);
		}
		if ($bridge && !empty($env['EP_ACME_HOOK_TOKEN'])) {
			apicall('dnsapi', 'dropHookToken', array($env['EP_ACME_HOOK_TOKEN']));
		}
		apicall('acmethrottle', 'recordSuccess', array($guard_domain));
		$issued_domain = $this->getRealDomainFromCertDir($certDir);

		$deployMsg = '';
		$deploy_target = $vhostName != '' ? $vhostName : '';
		if ($deploy_target === '') {
			// 泛域名自动匹配裸域 vhost
			$uv = $this->findVhostByDomain($root);
			if ($uv) {
				$deploy_target = $uv['name'];
			}
		}
		if ($deploy_target !== '') {
			$dr = $this->deployCertToVhost($issued_domain, $deploy_target);
			$deployMsg = ($dr === true) ? '，并已自动应用到网站 ' . $deploy_target : '，但自动部署失败：' . $dr;
		}
		audit('acmessl', 'apply', $issued_domain, 'success', array('mode' => 'dns', 'ca' => $ca, 'provider' => $provider, 'cred' => intval($cred['id'])));
		if ($this->wantJson()) {
			$this->outJson(array('code' => 0, 'msg' => '证书申请成功' . $deployMsg, 'domain' => $issued_domain));
		}
		$this->alertGo('证书申请成功' . $deployMsg, '?c=acmessl&a=index');
	}

	private function dnsapiFile()
	{
		// 容器内绝对路径：framework/api/dnsapi.api.php（SYS_ROOT=admin 入口定义）
		if (defined('SYS_ROOT')) {
			return SYS_ROOT . '/api/dnsapi.api.php';
		}
		return '/vhs/kangle/nodewww/webftp/framework/api/dnsapi.api.php';
	}

	/**
	 * 续签（列表页按钮）：优先按证书目录里记录的 DNS 插件走 DNS-01，
	 * 凭据按域名重新选取；HTTP-01 证书则 --renew 用旧 webroot。
	 */
	public function renew()
	{
		$this->require_post();
		// 续签含 DNS 预检与 CA 请求（分钟级），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$domain = strtolower(ep_request_str('domain'));
		if (empty($domain) || !$this->checkDomainInput($domain)) {
			$this->failOut('参数错误');
		}
		$guard_domain = preg_replace('/^\*\./', '', $domain);
		$this->ctllog('guard-check ' . $guard_domain);
		$gate = apicall('acmethrottle', 'guard', array($guard_domain));
		if ($gate !== true) {
			$this->outJson($gate);
		}
		$certDir = $this->getCertDir($domain);
		if (!$certDir) {
			$this->failOut('证书不存在：' . $domain);
		}
		$real = $this->getRealDomainFromCertDir($certDir);
		$conf = @parse_ini_file($certDir . '/' . $real . '.conf');
		$api = (is_array($conf) && isset($conf['Le_API']) && is_scalar($conf['Le_API'])
			&& trim(strval($conf['Le_API'])) !== '') ? trim(strval($conf['Le_API'])) : 'letsencrypt';
		$server = $api;
		$args = array('--renew', '-d', $real, '--home', $this->acmeHome, '--server', $server, '--force');
		$env = array();
		// DNS-01 证书（目录存在且曾以 --dns 签发）需要重新注入凭据环境；
		// 原生插件的 key 已存 acme.sh account.conf，但面板仍注入最新凭据防轮换失效。
		$cred = apicall('dnsapi', 'pickCredentialForDomain', array($guard_domain, intval(ep_request_str('cred'))));
		if ($cred) {
			$providers = apicall('dnsapi', 'providers', array());
			$p = $cred['provider'];
			$bridge = !isset($providers[$p]) || empty($providers[$p]['env']);
			if ($bridge) {
				apicall('dnsapi', 'installBridgePlugins', array($this->acmeHome));
				$token = apicall('dnsapi', 'issueHookToken', array(intval($cred['id']), $guard_domain));
				$this->writePermToken($cred['id']);
				if ($token) {
					$env = array(
						'EP_ACME_API' => $this->dnsapiFile(),
						'EP_ACME_PHP' => ep_php_cli_binary(),
						'EP_ACME_HOOK_TOKEN' => $token,
						'EP_ACME_HOOK_LOG' => $this->acmeHome . '/acme_hook.log',
					);
				}
			}
			else {
				$nenv = apicall('dnsapi', 'credentialEnv', array(intval($cred['id'])));
				if (is_array($nenv)) {
					$env = $nenv;
				}
			}
		}
		$result = $this->execAcme($args, $env);
		if ($result['code'] !== 0) {
			if (!empty($env['EP_ACME_HOOK_TOKEN'])) {
				apicall('dnsapi', 'dropHookToken', array($env['EP_ACME_HOOK_TOKEN']));
			}
			$this->failAttempt($guard_domain, '续签失败：' . substr(preg_replace('/\s+/u', ' ', $result['output']), -300), $cred ? $cred['provider'] : '', $api);
		}
		if (!empty($env['EP_ACME_HOOK_TOKEN'])) {
			apicall('dnsapi', 'dropHookToken', array($env['EP_ACME_HOOK_TOKEN']));
		}
		apicall('acmethrottle', 'recordSuccess', array($guard_domain));
		// 续签成功后重新部署到原绑定 vhost（若有）
		$msg = '续签成功';
		$uv = $this->findVhostByDomain(preg_replace('/^\*\./', '', $real));
		if ($uv) {
			$dr = $this->deployCertToVhost($real, $uv['name']);
			$msg .= ($dr === true) ? '，已重新部署到 ' . $uv['name'] : '，但部署失败：' . $dr;
		}
		audit('acmessl', 'renew', $real, 'success', array('ca' => $api));
		if ($this->wantJson()) {
			$this->outJson(array('code' => 0, 'msg' => $msg));
		}
		$this->alertGo($msg, '?c=acmessl&a=index');
	}

	/**
	 * 查看证书详情（可复制公钥/私钥）
	 */
	public function view()
	{
		$domain = trim((isset($_GET['domain']) && is_scalar($_GET['domain'])) ? strval($_GET['domain']) : '');
		$certDir = $this->getCertDir($domain);
		if (!$certDir) {
			$this->alertGo('证书不存在', '?c=acmessl&a=index');
		}

		$realDomain = $this->getRealDomainFromCertDir($certDir);
		if ($realDomain === '' || strpos($realDomain, '..') !== false) {
			$this->alertGo('证书目录配置异常', '?c=acmessl&a=index');
		}
		$crtFile = $certDir . '/fullchain.cer';
		$keyFile = $certDir . '/' . $realDomain . '.key';

		$crt = @file_get_contents($crtFile);
		$key = @file_get_contents($keyFile);
		if ($crt === false || $key === false || $crt === '' || $key === '') {
			$this->alertGo('证书或私钥文件不可读', '?c=acmessl&a=index');
		}

		$this->_tpl->assign('domain', $realDomain);
		$this->_tpl->assign('certificate', $crt);
		$this->_tpl->assign('certificate_key', $key);
		$this->_tpl->assign('vhosts', $this->getVhostList());
		return $this->_tpl->fetch('acmessl/view.html');
	}

	/**
	 * 确保网站目录存在并拥有正确属主
	 */
	private function ensureDocRoot($docRoot, $uid, $gid)
	{
		$uid = intval($uid);
		$gid = intval($gid);
		$docRoot = rtrim(strval($docRoot), '/');

		if ($docRoot === '' || $docRoot[0] !== '/') {
			return false;
		}

		/* doc_root 通常位于站点用户可写的 vhost 主目录下，站点用户可以替换
		 * 其中任意一段（不只是最后一段）：例如把 doc_root/wwwroot 的父级换成
		 * 软链后，is_dir() 会跟随软链，随后 mkdir()/chown()/chgrp() 也以 root
		 * 身份作用到软链目标（在 /etc 下建目录、把目标属主改成站点 uid），
		 * 签/续证书这种常规后台动作即可被用来提权。这里从 / 开始逐段检查，
		 * 任一段是软链就失败关闭；缺失的段用单层 mkdir 逐级创建。 */
		$parts = explode('/', trim($docRoot, '/'));

		if (empty($parts)) {
			return false;
		}

		$walk = '';

		foreach ($parts as $part) {
			if ($part === '' || $part === '.') {
				continue;
			}

			$walk .= '/' . $part;

			if (is_link($walk)) {
				return false;
			}

			if (!file_exists($walk)) {
				if (!@mkdir($walk, 0750)) {
					return false;
				}
			}
			elseif (!is_dir($walk)) {
				return false;
			}
		}

		if (is_link($docRoot) || !is_dir($docRoot)) {
			return false;
		}

		@chown($docRoot, $uid);
		@chgrp($docRoot, $gid);
		return true;
	}

	/**
	 * 将证书部署到指定 vhost（写 ssl.crt/ssl.key、登记数据库、重载 kangle）
	 *
	 * @return bool|string 成功返回 true，失败返回错误描述字符串
	 */
	private function deployCertToVhost($domain, $vhostName)
	{
		$user = daocall('vhost', 'getVhost', array($vhostName));
		if (empty($user) || empty($user['doc_root'])) {
			return '虚拟主机不存在';
		}
		$certDir = $this->getCertDir($domain);
		if (!$certDir) {
			// 泛域名证书按裸域再找一次目录
			$alt = preg_replace('/^\*\./', '', $domain);
			$certDir = $alt !== $domain ? $this->getCertDir($alt) : false;
			if (!$certDir) {
				return '证书文件不存在';
			}
		}
		$realDomain = $this->getRealDomainFromCertDir($certDir);
		$crtFile = $certDir . '/fullchain.cer';
		$keyFile = $certDir . '/' . $realDomain . '.key';
		$certificate = @file_get_contents($crtFile);
		$certificate_key = @file_get_contents($keyFile);
		if (!$certificate || !$certificate_key) {
			return '读取证书失败';
		}
		if (!@openssl_x509_read($certificate)) {
			return '证书文件无效';
		}
		if (!@openssl_get_privatekey($certificate_key)) {
			return '证书密钥无效';
		}
		if (!@openssl_x509_check_private_key($certificate, $certificate_key)) {
			return '证书与密钥不匹配';
		}
		$docRoot = rtrim($user['doc_root'], '/');
		if (!$this->ensureDocRoot($docRoot, $user['uid'], $user['gid'])) {
			return '无法创建网站目录：' . $docRoot;
		}
		change_to_user($user['uid'], $user['gid']);
		$crt_target = $docRoot . '/ssl.crt';
		$key_target = $docRoot . '/ssl.key';

		/* 成对切换：证书与私钥必须同时生效。逐个 rename 时若第二次失败（磁盘 / 权限），
		 * 会留下「新证书 + 旧私钥」，TLS 握手直接失败直到下一次续期。统一交给
		 * ep_replace_cert_pair()：同目录随机临时名写入并校验长度/权限，先随机备份
		 * 旧文件对，任一步失败立即恢复原证书对并清理临时/备份，绝不留下半套文件。 */
		$pair_err = ep_replace_cert_pair($crt_target, $key_target, $certificate, $certificate_key);

		if ($pair_err !== '') {
			change_to_super();

			if ($pair_err === 'write_crt' || $pair_err === 'write_key') {
				return '写入证书文件不完整（磁盘空间不足？）';
			}

			if ($pair_err === 'chmod_key') {
				return '设置证书文件权限失败（私钥可能被其他用户读取）';
			}

			return '替换证书文件失败，请检查目录权限';
		}

		/* setSystemFile 的 chmod 失败不再删除刚部署的证书对：临时文件写入时私钥
		 * 已是 0600（rename 保留权限），删除只会让在线站点 HTTPS 立刻中断。 */
		if (apicall('vhost', 'setSystemFile', array($vhostName, $docRoot, array('ssl.crt', 'ssl.key'))) === false) {
			change_to_super();
			return '设置证书文件权限失败，请检查目录权限';
		}
		change_to_super();
		$arr = array('certificate' => 'ssl.crt', 'certificate_key' => 'ssl.key');
		$port = isset($user['port']) ? trim(strval($user['port'])) : '';

		if ($port === '') {
			$arr['port'] = '80,443s';
		}
		else {
			/* 按逗号分词：站点端口里若有普通 "443"（未带 s），直接追加 ",443s"
			 * 会生成 "80,443,443s" 两个 443 条目，kangle 可能绑定失败或只认明文
			 * 监听。这里把已有的 443 原地升级为 443s，缺失时才追加。 */
			$parts = array_map('trim', explode(',', $port));
			$has443 = false;

			foreach ($parts as $i => $p) {
				if ($p === '443' || $p === '443s') {
					$parts[$i] = '443s';
					$has443 = true;
				}
			}

			if (!$has443) {
				$parts[] = '443s';
			}

			$arr['port'] = implode(',', $parts);
		}
		// 原实现忽略写库结果：证书已落盘但 vhost 未指向新证书/未启用 443s，
		// 面板仍提示申请成功，站点实际未启用 HTTPS。
		if (!daocall('vhost', 'updateVhost', array($vhostName, $arr))) {
			return '更新虚拟主机证书配置失败（数据库写入异常）';
		}
		apicall('vhost', 'noticeChange', array('localhost', $vhostName));
		notice_cdn_changed();
		return true;
	}

	/**
	 * 应用证书到指定 vhost（使用系统现有 SSL 机制：ssl.crt / ssl.key）
	 */
	public function applyToVhost()
	{
		$this->require_post();
		// 部署证书需写站点文件并重载引擎，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$domain = ep_request_str('domain');
		$vhostName = ep_request_str('vhost');

		// domain 会参与拼出 acme.sh 证书目录（$acmeHome/$domain）并读取私钥，
		// 必须与申请/续期入口使用同一套域名白名单，禁止 ../ 之类的路径穿越。
		if (empty($domain) || empty($vhostName) || !$this->checkDomainInput($domain)) {
			$this->failOut('参数错误');
		}
		$dr = $this->deployCertToVhost($domain, $vhostName);
		if ($dr !== true) {
			$this->failOut('部署失败：' . $dr);
		}
		audit('acmessl', 'applyToVhost', $domain, 'success', array('vhost' => $vhostName));
		if ($this->wantJson()) {
			$this->outJson(array('code' => 0, 'msg' => '证书已应用到网站 ' . $vhostName));
		}
		$this->alertGo('证书已应用到网站 ' . $vhostName, '?c=acmessl&a=index');
	}

	/**
	 * 删除证书（同时清理节流 guard 行）
	 */
	public function remove()
	{
		$this->require_post();
		// 删除证书需执行 acme.sh（可能等待外部/磁盘），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$domain = ep_request_str('domain');
		if (empty($domain) || !$this->checkDomainInput($domain)) {
			$this->failOut('参数错误');
		}
		// 同时尝试删除 ECC 与普通目录
		$result = $this->execAcme(array('--remove', '-d', $domain, '--home', $this->acmeHome));
		if ($result['code'] !== 0) {
			$this->execAcme(array('--remove', '-d', $domain . '_ecc', '--home', $this->acmeHome));
		}

		// 原实现不看删除结果，acme 失败也记「删除成功」：以证书目录是否真的消失
		// 作为可验证判据，目录仍在说明 --remove 未生效，必须如实报错。
		if (is_dir($this->acmeHome . '/' . $domain) || is_dir($this->acmeHome . '/' . $domain . '_ecc')) {
			$this->failOut('删除失败：证书目录仍存在（' . $domain . '），请检查 acme.sh 权限');
		}

		$guard_domain = preg_replace('/^\*\./', '', strtolower($domain));
		apicall('acmethrottle', 'clear', array($guard_domain));
		audit('acmessl', 'remove', $domain, 'success', array());
		if ($this->wantJson()) {
			$this->outJson(array('code' => 0, 'msg' => '删除成功'));
		}
		$this->alertGo('删除成功', '?c=acmessl&a=index');
	}

	/**
	 * 获取 vhost 列表（JSON，用于前端联动）
	 */
	public function getVhosts()
	{
		$vhosts = $this->getVhostList();
		exit(json_encode(array('vhosts' => $vhosts ? $vhosts : array())));
	}
}
