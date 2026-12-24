<?php
needRole('vhost');
class DomainControl extends Control
{
	public function __construct()
	{
		parent::__construct();
	}

	public function __destruct()
	{
		parent::__destruct();
	}

	public function show()
	{
		// 域名页可能触发 DNS 解析与数据库查询，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$vhost = getRole('vhost');
		/* 用户可能直接打开域名页（未先经过首页），缺失会话时回落数据库。 */
		$user = ep_vhost_user($vhost);
		/* 历史脏行/精简行可能缺字段或字段为数组：补标量默认值，
		 * 避免下方 str_replace/strpos/assign 对数组产生 TypeError 或告警。 */
		if (!is_array($user)) {
			$user = array();
		}

		$user_defaults = array('name' => '', 'cdn' => 0, 'port' => '', 'subdir_flag' => 0, 'subdir' => '');

		foreach ($user_defaults as $uk => $uv) {
			if (!isset($user[$uk]) || !is_scalar($user[$uk])) {
				$user[$uk] = $uv;
			}
		}

		$cname_host = daocall('setting', 'get', array('cname_host'));

		if ($cname_host) {
			$domain_note = 'CNAME解析到：' . str_replace('*', isset($user['name']) ? $user['name'] : '', $cname_host);
		}
		else {
			// Host 头不可信：不能解析时回退为提示文案，而不是把原始 Host
			// 直接写进页面。统一按 A + AAAA 解析，IPv6 字面量/方括号 Host
			// 也能显示成真实 IP（gethostbyname('[::1]') 只会原样返回）。
			$request_host = ep_request_host();
			$resolve_ips = ep_resolve_host_ips($request_host);

			if (!empty($resolve_ips)) {
				$resolve_ip = implode(', ', $resolve_ips);
			}
			else {
				$resolve_ip = $request_host === '' ? '服务器IP' : $request_host;
			}

			$domain_note = 'A记录到IP：' . $resolve_ip;
		}

		$this->_tpl->assign('domain_note', $domain_note);
		/* 模板的「增加域名」输入框读取 $domain.domain；直接深链打开本页时该变量
		 * 未定义，{{$domain.domain}} 会在 PHP 8 告警并渲染空值。 */
		$this->_tpl->assign('domain', array('domain' => ''));
		/* CDN 站点会用到 $ssl 决定是否展示 SSL 入口；非 CDN 站点模板因短路
		 * 不会读，但 CDN 且端口不带 s 时此前取未定义变量。统一先给 0。 */
		$this->_tpl->assign('ssl', 0);
		$pageSize = 50;
		$sum = max(0, intval(daocall('vhostinfo', 'getDomainCount', array($vhost))));
		$totalPage = max(1, (int) ceil($sum / $pageSize));
		$input = isset($_REQUEST['page']) ? $_REQUEST['page'] : 1;
		$page = is_scalar($input) && preg_match('/^[0-9]+$/D', (string) $input) ? (int) $input : 1;
		$page = min($totalPage, max(1, $page));
		$list = $sum ? daocall('vhostinfo', 'getDomainPage', array($vhost, ($page - 1) * $pageSize, $pageSize)) : array();
		if (!is_array($list)) {
			$list = array();
		}

		if (!empty($user['cdn'])) {
			$domains = array();
			$id = 0;

			foreach ($list as $domain) {
				/* 脏行（非数组）直接跳过：$domain['value'] 赋值在 PHP 8 对字符串/标量
				 * 会抛「Cannot use a scalar value as an array」致命错误。 */
				if (!is_array($domain)) {
					continue;
				}

				$isSsl = 0;
				$proto = null;
				$value = (isset($domain['value']) && is_scalar($domain['value'])) ? strval($domain['value']) : '';

				if(substr($value, 0, 9) == 'server://'){
					$npos = strpos($value, 'nodes=');
					$start = $npos === false ? false : $npos + 6;
					$end = $start === false ? false : strpos($value, ':', $start);
					$end2 = $end === false ? false : strpos($value, ':', $end + 1);

					/* 回源串不完整（如 server://nodes=1.2.3.4 缺端口）时 $end / $end2
					 * 为 false，原实现用它们算 substr 长度会得到空子目录并把端口
					 * 拼成「:」；此时直接展示原始值。 */
					if ($start === false || $end === false || $end2 === false) {
						$dir = $value;
					} else {
						$dir = substr($value, $start, $end - $start);
						$port = substr($value, $end+1, $end2 - $end - 1);

						if($port != '443s' && $port != '80'){
							$dir .= ':' . $port;
						}
					}

					if(strpos($value, 'proto=tcp')){
						$proto = 'tcp';
					}elseif(strpos($value, 'proto=https')){
						$proto = 'https';
					}elseif(strpos($value, '|') && strpos($value, ':443s:')){
						$proto = 'follow';
					}
					if(strpos($value,';') && strpos($value,'.crt') && strpos($value,'.key')){
						$isSsl = 1;
					}
				}else{
					$dir = substr($value, 7, strlen($value));
					$dir = trim($dir, '/');
				}
				$domain['value'] = $dir;
				$domain['id'] = $id;
				$domain['ssl'] = $isSsl;
				$domain['proto'] = $proto;
				$domains[] = $domain;
				++$id;
			}

			$list = $domains;
			$this->_tpl->assign('subdir_flag', 1);
		}
		else {
			$id = 0;
			$li = array();

			foreach ($list as $domain) {
				// 同上：脏 vhostinfo 行非数组时直接写下标会抛 TypeError。
				if (!is_array($domain)) {
					continue;
				}

				$domain['id'] = $id;
				// 普通站点没有 CDN 的 ssl/proto 字段，模板对两者均有直接取值。
				$domain['ssl'] = 0;
				$domain['proto'] = '';
				$li[] = $domain;
				++$id;
			}

			$list = $li;
			$this->_tpl->assign('subdir_flag', isset($user['subdir_flag']) ? $user['subdir_flag'] : 0);
			$this->_tpl->assign('default_subdir', isset($user['subdir']) ? $user['subdir'] : '');
		}

		if (isset($user['port']) && strpos($user['port'], 's') !== false) {
			$this->_tpl->assign('ssl', 1);
		}

		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('total_page', $totalPage);
		$this->_tpl->assign('sum', $sum);
		$this->_tpl->assign('list', $list);
		return $this->fetch('domain/show.html');
	}

	public function addForm()
	{
		$vhost = getRole('vhost');
		$this->_tpl->assign('action', 'add');
		/* 同 show()：会话缺少 user 行时回落数据库，避免未定义下标。 */
		$user = ep_vhost_user($vhost);
		$this->_tpl->assign('subdir_flag', isset($user['subdir_flag']) ? $user['subdir_flag'] : 0);
		$this->_tpl->assign('default_subdir', isset($user['subdir']) ? $user['subdir'] : '');
		$this->_tpl->assign('domain', array('domain' => ''));
		return $this->_tpl->fetch('domain/add.html');
	}

	private function get_main_domain($domain){
		if(!strpos($domain,'.')) return null;
		if(filter_var($domain, FILTER_VALIDATE_IP))return $domain;
		$top_domain_list = @file_get_contents(dirname(__FILE__) . '/domain_root.txt');

		// 文件缺失/不可读时原实现 explode(false) 在 PHP 8 触发 TypeError，
		// 整个「添加域名」流程直接 500；降级为空列表仍按普通域名解析。
		if ($top_domain_list === false) {
			$top_domain_list = '';
		}

		$top_domain_list = explode("\n", $top_domain_list);
		$data = explode('.', $domain);
		$co_ta = count($data);
		$domain_name = $data[$co_ta-2].'.'.$data[$co_ta-1];
		if(in_array('.'.$domain_name, $top_domain_list)){
			// 形如 a.cn（仅两段）时不存在 $data[-1]；原实现读取未定义下标并
			// 与 null 比较，PHP 8 下告警且返回错误的主域。
			if ($co_ta < 3) return null;
			if($data[$co_ta-3] === '' || $data[$co_ta-3] === null) return null;
			$domain_name = $data[$co_ta-3].'.'.$domain_name;
		}
		return $domain_name;
	}

	public function info()
	{
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$domain = strtolower(ep_request_str('domain'));
		$ret = daocall('vhostinfo', 'getInfo', array($vhost, 0, $domain));
		/* 查询失败返回 false / 无记录时为空数组，$ret[0] 在 PHP 8 会告警。 */
		if (is_array($ret) && !empty($ret[0])) {
			$result['code'] = 0;
			$value = isset($ret[0]['value']) ? strval($ret[0]['value']) : '';
			if (!empty($user['cdn'])) {
				$result['cdn'] = 1;
				$proto = 'http';
				if(substr($value, 0, 9) == 'server://'){
					/* 与 show() 同口径：回源串不完整（如 server://nodes=1.2.3.4
					 * 缺端口）时 strpos 返回 false，直接参与 substr 长度会把
					 * 编辑框填充成「:erver」之类的乱码；此时回显原始值。 */
					$npos = strpos($value, 'nodes=');
					$start = $npos === false ? false : $npos + 6;
					$end = $start === false ? false : strpos($value, ':', $start);
					$end2 = $end === false ? false : strpos($value, ':', $end + 1);

					if($start === false || $end === false || $end2 === false){
						$dir = $value;
					}else{
						$dir = substr($value, $start, $end - $start);
						$port = substr($value, $end+1, $end2 - $end - 1);
						if($port != '443s' && $port != '80'){
							$port = rtrim($port, 's');
							$dir .= ':' . $port;
						}
					}
					if(strpos($value, 'proto=tcp')){
						if(!getRole('admin')){
							exit(json_encode(array('code'=>-1, 'msg'=>'tcp回源协议只能由管理员修改')));
						}
						$proto = 'tcp';
					}elseif(strpos($value, 'proto=https')){
						$proto = 'https';
					}elseif(strpos($value, '|') && strpos($value, ':443s:')){
						$proto = 'follow';
					}
				}else{
					$dir = substr($value, 7, strlen($value));
					$dir = trim($dir, '/');
				}
				$result['proto'] = $proto;
				$result['subdir'] = $dir;
			}else{
				$result['cdn'] = 0;
				$result['subdir'] = $value;
			}
			exit(json_encode($result));
		}else{
			exit(json_encode(array('code'=>-1, 'msg'=>'该域名不存在')));
		}
	}

	/**
	 * 释放其它站点占用的域名。
	 *
	 * 暂停只表示账号暂时停用，不代表域名所有权转移。普通站点用户绝不能
	 * 借 `status=1` 解绑他人域名后立刻绑到自己名下；只有管理员可以释放
	 * 已暂停账号的占用，且必须精确删除本次冲突的域名/泛域名。
	 *
	 * @param mixed $owner 当前绑定站点
	 * @param mixed $domain 冲突域名
	 * @param mixed $current 当前操作站点
	 * @return bool 无需释放或释放成功返回 true
	 */
	private function releaseForeignDomain($owner, $domain, $current)
	{
		/* 历史脏 vhostinfo 行的 vhost 字段可能缺失或为数组，统一标量化后再比较/传参，
		 * 避免 strval(array) 告警或数组与字符串松散比较绕过归属校验。 */
		$owner = is_scalar($owner) ? strval($owner) : '';
		$domain = is_scalar($domain) ? strval($domain) : '';
		$current = is_scalar($current) ? strval($current) : '';

		if (strval($owner) === strval($current)) {
			return true;
		}

		if (!getRole('admin')) {
			return false;
		}

		$info = daocall('vhost', 'getVhost', array($owner));

		if (!is_array($info) || !isset($info['status']) || intval($info['status']) !== 1) {
			return false;
		}

		return apicall('vhost', 'delInfo', array($owner, $domain, 0, null)) ? true : false;
	}

	public function add()
	{
		$this->require_post();
		// 绑定域名可能调用远端 DNS API（慢动作），只读会话：先释放会话锁。
		ep_session_release_lock();
		$domain = strtolower(ep_request_str('domain'));
		$subdir = ep_request_str('subdir');
		$proto = ep_request_str('proto');
		$vhost = getRole('vhost');
		$replace = intval(ep_request_str('replace'));
		$isreplace = false;
		if(!$domain)exit('域名不能为空');
		$domain_bind = daocall('setting', 'get', array('domain_bind'));

		if ($domain != '*') {
			$ret = daocall('vhostinfo', 'findDomain', array($domain));

			if ($ret) {
				/* findDomain 可能返回缺 vhost 键/非标量的脏行：按未知归属 fail-closed 处理，
				 * 不允许借空 owner 绕过占用校验。 */
				$owner = (is_array($ret) && isset($ret['vhost']) && is_scalar($ret['vhost'])) ? strval($ret['vhost']) : '';

				if ($owner !== strval($vhost)) {
					if (!$this->releaseForeignDomain($owner, $domain, $vhost)) {
						exit('该域名已被他人绑定，请联系管理员');
					}
					$isreplace = false;
				}else{
					$isreplace = true;
				}
			}
			
			/* 普通租户的泛域名必须锚定在自己已绑定的主域名下：findDomain 只按
			 * 完整记录名比对，查得出 `*.victim.com` 是否被占用，却查不出
			 * `victim.com` 归谁。旧逻辑在「允许泛绑定域名」开启后，任一租户
			 * 都能提交 `*.victim.com` 抢占他人主域下所有未显式绑定的子域：
			 * 受害者的 www/api/mail 等子域流量被指向攻击者站点，可窃取
			 * Domain=.victim.com 的子域 Cookie、架设钓鱼页，并为这些子域
			 * 申请 ACME HTTP-01 证书。管理员保留跨域泛绑定能力。 */
			if (!getRole('admin') && strncmp($domain, '*.', 2) === 0) {
				$apex = daocall('vhostinfo', 'findDomain', array(substr($domain, 2)));

				if (!$apex || !isset($apex['vhost']) || $apex['vhost'] != $vhost) {
					exit('泛域名只能绑定在自己已绑定的主域名下，如需为其他域名开启泛解析请联系管理员');
				}
			}

			//当绑定xx.www.com的时候判断各级父域是否被别的用户泛绑定
			if(strpos($domain, '.')!=strrpos($domain, '.') && substr($domain, 0 ,1)!='*' && !getRole('admin')){
				/* 逐级上溯：原实现只检查最左侧标签替换后的 `*.www.com`，
				 * 于是他人持有 `*.com` 级父域（如 `*.a.com`）时，绑定
				 * `x.b.a.com` 会绕过占用校验落进对方的泛解析范围。 */
				$labels = explode('.', $domain);

				for($i = 1; $i < count($labels) - 1; ++$i){
					$domain2 = '*.' . implode('.', array_slice($labels, $i));
					$ret = daocall('vhostinfo', 'findDomain', array($domain2));

					if (is_array($ret) && isset($ret['vhost']) && !is_scalar($ret['vhost'])) {
						$ret['vhost'] = '';
					}

					if ($ret && (!isset($ret['vhost']) || $ret['vhost'] != $vhost)) {
						if (!$this->releaseForeignDomain($ret['vhost'], $domain2, $vhost)) {
							exit('该域名已被他人绑定，请联系管理员');
						}
						$isreplace = false;
					}
				}
			}
		}

		$is_vhost_domain = false;

		if ($vhost_domain = daocall('setting', 'get', array('vhost_domain'))) {
			$find_vhost_domain = strstr($domain, $vhost_domain);

			if ($find_vhost_domain) {
				$is_vhost_domain = true;

				if ($domain != $vhost . '.' . $vhost_domain) {
					exit('该域名为赠送域名,不能绑定其他的二级域名');
				}
			}
		}

		if($domain_bind == 1){ //允许泛绑定域名
			$maindomain = $this->get_main_domain($domain);
			if ($domain == '*' || $domain == '*.' || $maindomain==null || strpos($maindomain,'*')!==false) {
				if (!getRole('admin')) {
					exit('域名不合法');
				}
			}elseif (!checkDomain($domain)) {
				exit('域名不合法');
			}
		}else{
			if ($domain == '*' || strpos($domain, '*') !== false) {
				if (!getRole('admin')) {
					exit('域名不合法,泛绑定只能由管理员添加');
				}
			}elseif (!checkDomain($domain)) {
				exit('域名不合法');
			}
		}

		@load_conf('pub:reserv_domain');

		// 保留域名配置文件在全新安装时不存在，直接读取全局变量会触发未定义变量告警。
		if (isset($GLOBALS['reserv_domain']) && is_array($GLOBALS['reserv_domain'])) {
			$i = 0;

			while ($i < count($GLOBALS['reserv_domain'])) {
				if (strcasecmp($domain, $GLOBALS['reserv_domain'][$i]) == 0) {
					exit('该域名为保留域名,不允许绑定,请联系管理员');
				}

				++$i;
			}
		}

		$user = ep_vhost_user($vhost);
		/* 普通租户的界面契约是“源站 IP[:端口]”，不能提交预格式化 URL /
		 * server:// 串绕过下面的 IP 校验；否则可把节点变成访问内网服务的代理。 */
		if (!empty($user['cdn']) && !getRole('admin') && preg_match('#^(?:https?|server)://#i', $subdir)) {
			exit('普通站点只能填写公网源站 IP，不能填写完整回源串');
		}
		if (!empty($user['cdn']) && strncasecmp($subdir, 'http://', 7) != 0 && strncasecmp($subdir, 'https://', 8) != 0 && strncasecmp($subdir, 'server://', 9) != 0) {
			if(strpos($subdir,':')!==false){
				$port = substr($subdir, strpos($subdir,':')+1);
				$subdir = substr($subdir, 0, strpos($subdir,':'));
			}else{
				$port = $proto == 'https' ? '443' : '80';
			}
			if(checkIp($subdir)==false || strpos($subdir,'.')==false){
				exit('源站IP填写错误');
			}
			/* CDN 回源由节点发起，普通租户若可填私网地址，就能读取回环、
			 * 内网 HTTP 服务或云元数据；管理员仍可显式配置私有回源。 */
			if (!getRole('admin') && !ep_ip_is_public($subdir)) {
				exit('普通站点的源站 IP 必须是公网地址');
			}
			if(!is_numeric($port) || $port<0 || $port>65535){
				exit('源站端口填写错误');
			}
			if($proto == 'tcp'){
				$subdir = 'server://nodes=' . $subdir . ':' . $port . ':0:1/proto=tcp/error_count=1/error_try_time=30';
			}elseif($proto == 'https'){
				$subdir = 'server://proto=https/nodes=' . $subdir . ':' . $port . 's:0:1';
			}elseif($proto == 'follow'){
				$subdir = 'server://nodes=' . $subdir . ':' . $port . ':0:1|/nodes=' . $subdir . ':443s:0:1';
			}else{
				$subdir = 'server://nodes=' . $subdir . ':' . $port . ':0:1';
			}
			if($isreplace){
				$ret = daocall('vhostinfo', 'getInfo', array($vhost, 0, $domain));
				// 查询失败返回 false / 空数组：`$ret[0]` 与 `['value']` 都需判空。
				if(is_array($ret) && !empty($ret[0]) && isset($ret[0]['value'])){
					if (strncasecmp($ret[0]['value'], 'server://', 9) == 0 && strpos($ret[0]['value'], ';' . $domain . '.crt|' . $domain . '.key')!==false){
						$subdir .= ';' . $domain . '.crt|' . $domain . '.key';
					}
				}
			}
		}

		if (!isset($user['domain']) || $user['domain'] == 0) {
			exit('该空间不允许绑定域名');
		}

		if (0 < intval($user['domain'])) {
			$count = daocall('vhostinfo', 'getDomainCount', array($vhost));
			if ($count && $user['domain'] <= $count) {
				exit('该空间绑定域名数限制为:' . $user['domain'] . '个');
			}
		}

		if (!empty($user['cdn'])){
			if(($proto=='tcp' || strpos($subdir, 'proto=tcp')) && !getRole('admin')){
				exit('tcp回源协议只能由管理员添加');
			}
		}
		elseif (isset($user['subdir_flag']) && $user['subdir_flag'] == 1) {
			if (!daocall('vhostinfo', 'checkDomainSubdir', array($vhost, $subdir, isset($user['max_subdir']) ? $user['max_subdir'] : 0))) {
				exit('最多绑定子目录限制为:' . (isset($user['max_subdir']) ? $user['max_subdir'] : 0));
			}
		}
		else {
			$subdir = (isset($user['subdir']) && is_scalar($user['subdir'])) ? strval($user['subdir']) : '';
		}

		/* 非 CDN 站点的子目录会参与 doc_root 拼接（copyIndexForUser、伪静态
		 * .htaccess 的读写删）。此前只校验数量，`..` 可把落点带出站点根目录；
		 * 统一走 path_is_safe_subpath() 收敛。 */
		if (!$user['cdn'] && !path_is_safe_subpath(strval($subdir))) {
			exit('子目录不合法');
		}

		if (!$isreplace) {
			$ret = apicall('vhost', 'addInfo', array($vhost, $domain, 0, $subdir));
		}
		else {
			$arr['value'] = $subdir;
			$ret = apicall('vhost', 'updateInfo', array($vhost, $domain, $arr));
		}

		if (!$ret) {
			exit('绑定域名失败');
		}

		if ($is_vhost_domain && !$isreplace) {
			apicall('record', 'addDnsdunRecord', array($vhost));
		}

		if (!$user['cdn']) {
			apicall('vhost', 'copyIndexForUser', array($vhost, $subdir));
		}

		// 若 Web 安全预设已启用，立即刷新 Host 白名单链，防 Host 头缓存污染。
		apicall('secpreset', 'refreshHostGuard', array($vhost));

		notice_cdn_changed();
		exit('成功');
	}

	/**
	 * 批量绑定域名：前端一次提交多行，在请求内循环执行绑定，
	 * 避免逐个 AJAX 串行（N+1 请求、页面卡顿）。逐行结果以 JSON 返回。
	 */
	public function addBatch()
	{
		$this->require_post();
		// 批量绑定可能调用远端 DNS API（慢动作），只读会话：先释放会话锁。
		ep_session_release_lock();
		$rows = array();
		$raw = isset($_REQUEST['rows']) ? $_REQUEST['rows'] : null;

		$limit = 200;
		if (is_array($raw)) {
			$rows = $raw;
		}
		else if (is_string($raw)) {
			// 只解析到第一个超限行，不为整份输入分配行数组。
			for ($line = strtok($raw, "\r\n"); $line !== false; $line = strtok("\r\n")) {
				$line = trim($line);

				if ($line === '') {
					continue;
				}

				$parts = explode(' ', $line, 2);
				$rows[] = array(
					'domain' => isset($parts[0]) ? $parts[0] : '',
					'subdir' => isset($parts[1]) ? trim($parts[1]) : '',
					'proto' => 'http',
				);
				if (count($rows) > $limit) {
					break;
				}
			}
		}

		if (count($rows) > $limit) {
			exit(json_encode(array('code' => 400, 'msg' => "每次最多导入 {$limit} 行，请分批提交", 'items' => array())));
		}

		$replace = intval(ep_request_str('replace'));
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);
		$out = array('code' => 200, 'items' => array());

		if (!is_array($user)) {
			$user = array();
		}

		/* 批量导入沿用「省略 IP 继承上一行 IP」的旧交互：维护 $last_ip。 */
		$last_ip = '';

		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}

			$d = strtolower(ep_request_str('domain', '', $row));
			$subdir = ep_request_str('subdir', '', $row);
			$proto = ep_request_str('proto', '', $row);
			$proto = $proto === '' ? 'http' : $proto;

			if ($d === '') {
				continue;
			}

			if ($subdir === '') {
				if ($last_ip === '') {
					$out['items'][] = array('domain' => $d, 'ok' => false, 'msg' => '没有值,增加失败');
					continue;
				}

				$subdir = $last_ip;
			}

			$res = $this->addOneRow($vhost, $user, $d, $subdir, $proto, $replace);

			if ($res === '成功') {
				$last_ip = $subdir;
			}

			$out['items'][] = array('domain' => $d, 'ok' => $res === '成功', 'msg' => $res);
		}

		exit(json_encode($out));
	}

	/**
	 * 批量导入的单条执行体：复用绑定的核心安全校验链，失败返回原因文案，
	 * 保证一行失败不影响其余行。
	 */
	private function addOneRow($vhost, $user, $domain, $subdir, $proto, $replace)
	{
		if ($domain === '') {
			return '域名不能为空';
		}

		if (!checkDomain($domain)) {
			return '域名不合法';
		}

		if (!isset($user['domain']) || $user['domain'] == 0) {
			return '该空间不允许绑定域名';
		}
		if (intval($user['domain']) > 0) {
			$count = daocall('vhostinfo', 'getDomainCount', array($vhost));
			if ($count && $user['domain'] <= $count) {
				return '该空间绑定域名数限制为:' . $user['domain'] . '个';
			}
		}

		if (strpos($subdir, ':') !== false && strncasecmp($subdir, 'http://', 7) != 0 && strncasecmp($subdir, 'https://', 8) != 0 && strncasecmp($subdir, 'server://', 9) != 0) {
			$host = substr($subdir, 0, strpos($subdir, ':'));
			$port = substr($subdir, strpos($subdir, ':') + 1);

			if (checkIp($host) == false || strpos($host, '.') == false) {
				return '源站IP填写错误';
			}

			if (!getRole('admin') && !ep_ip_is_public($host)) {
				return '普通站点的源站 IP 必须是公网地址';
			}

			if (!is_numeric($port) || $port < 0 || $port > 65535) {
				return '源站端口填写错误';
			}
		}

		if (!empty($user['cdn'])) {
			if (($proto == 'tcp' || strpos($subdir, 'proto=tcp')) && !getRole('admin')) {
				return 'tcp回源协议只能由管理员添加';
			}
		}
		else {
			if (isset($user['subdir_flag']) && $user['subdir_flag'] == 1) {
				if (!daocall('vhostinfo', 'checkDomainSubdir', array($vhost, $subdir, isset($user['max_subdir']) ? $user['max_subdir'] : 0))) {
					return '最多绑定子目录限制为:' . (isset($user['max_subdir']) ? $user['max_subdir'] : 0);
				}
			}
			else {
				$subdir = (isset($user['subdir']) && is_scalar($user['subdir'])) ? strval($user['subdir']) : '';
			}

			if (!path_is_safe_subpath(strval($subdir))) {
				return '子目录不合法';
			}
		}

		$ret = apicall('vhost', 'addInfo', array($vhost, $domain, 0, $subdir));

		if (!$ret) {
			return '绑定域名失败';
		}

		if (!$user['cdn']) {
			apicall('vhost', 'copyIndexForUser', array($vhost, $subdir));
		}

		apicall('secpreset', 'refreshHostGuard', array($vhost));
		return '成功';
	}

	public function del()
	{
		$this->require_post();
		// 解绑域名可能调用远端 DNS API（慢动作），只读会话：先释放会话锁。
		ep_session_release_lock();
		/* domain 会拼进 doc_root 下的证书文件名并 unlink，必须与绑定时的校验口径
		 * 一致：否则 ?domain=../../xxx 可让 CDN 站点用户删除站点目录外、以
		 * .crt/.key 结尾的任意文件。'*' 为管理员可绑定的通配符占位，单独放行。 */
		$domain = strtolower(ep_request_str('domain'));

		if ($domain === '' || ($domain !== '*' && !checkDomain($domain))) {
			exit('域名不合法');
		}

		$vhost = getRole('vhost');

		if ($vhost_domain = daocall('setting', 'get', array('vhost_domain'))) {
			$find_vhost_domain = strstr($domain, $vhost_domain);

			if ($find_vhost_domain) {
				$vhostinfo = daocall('vhost', 'getVhost', array($vhost));

				// 脏行可能缺 recordid 或为数组：先归一为整数，避免未定义下标/数组比较告警。
				if (is_array($vhostinfo) && (!isset($vhostinfo['recordid']) || !is_scalar($vhostinfo['recordid']))) {
					$vhostinfo['recordid'] = 0;
				}

				// getVhost 失败返回 false，取 ['recordid'] 在 PHP 8 告警。
				if (is_array($vhostinfo) && 0 < $vhostinfo['recordid']) {
					@apicall('record', 'delDnsdunRecord', array(intval($vhostinfo['recordid'])));
				}
			}
		}

		if (!apicall('vhost', 'delInfo', array($vhost, $domain, 0, null))) {
			exit('删除域名失败');
		}

		$user = ep_vhost_user($vhost);
		if (!empty($user['cdn'])){
			$doc_root = isset($user['doc_root']) ? strval($user['doc_root']) : '';
			$file = $doc_root . '/' . $domain . '.crt';
			$keyfile = $doc_root . '/' . $domain . '.key';
			if(file_exists($file)){
				unlink($file);
			}
			if(file_exists($keyfile)){
				unlink($keyfile);
			}
		}

		// 解绑域名后刷新 Host 白名单（无域名/仅通配时自动移除旧链避免误封）。
		apicall('secpreset', 'refreshHostGuard', array($vhost));

		notice_cdn_changed();
		exit('成功');
	}

}

?>