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
		static $top_domain_list = null;
		if ($top_domain_list === null) {
			// 批量绑定只读一次后缀表，兼容 CRLF 和未安装后缀表。
			$lines = @file(dirname(__FILE__) . '/domain_root.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
			$top_domain_list = $lines === false ? array() : array_fill_keys($lines, true);
		}
		$data = explode('.', $domain);
		$co_ta = count($data);
		$domain_name = $data[$co_ta-2].'.'.$data[$co_ta-1];
		if(isset($top_domain_list['.'.$domain_name])){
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

	private $bindingRules;

	private function giftSuffix()
	{
		$value = daocall('setting', 'get', array('vhost_domain'));
		return is_scalar($value) ? trim(strtolower(trim(strval($value))), '.') : '';
	}

	private function bindingRules()
	{
		if ($this->bindingRules === null) {
			@load_conf('pub:reserv_domain');
			$reserved = array();
			if (isset($GLOBALS['reserv_domain']) && is_array($GLOBALS['reserv_domain'])) {
				foreach ($GLOBALS['reserv_domain'] as $name) {
					if (is_scalar($name)) $reserved[strtolower(trim(strval($name)))] = true;
				}
			}
			$this->bindingRules = array('gift' => $this->giftSuffix(), 'reserved' => $reserved,
				'wildcard' => daocall('setting', 'get', array('domain_bind')) == 1);
		}
		return $this->bindingRules;
	}

	public function add()
	{
		$this->require_post();
		ep_session_release_lock();
		$vhost = getRole('vhost');
		$result = $this->addOneRow($vhost, ep_vhost_user($vhost), strtolower(ep_request_str('domain')),
			ep_request_str('subdir'), ep_request_str('proto'), ep_request_str('replace') === '1');
		if ($result === '成功') {
			$this->refreshBinding($vhost);
		}
		exit($result);
	}

	private function refreshBinding($vhost)
	{
		apicall('secpreset', 'refreshHostGuard', array($vhost));
		notice_cdn_changed($vhost);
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

				$parts = preg_split('/[ \t]+/', $line, 2);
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

		$replace = ep_request_str('replace') === '1';
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);
		$out = array('code' => 200, 'items' => array());

		if (!is_array($user)) {
			$user = array();
		}

		/* 批量导入沿用「省略 IP 继承上一行 IP」的旧交互：维护 $last_ip。 */
		$last_ip = '';

		foreach ($rows as $row) {
			// Structured clients correlate results by position, including invalid rows.
			if (!is_array($row)) {
				$out['items'][] = array('domain' => '', 'ok' => false, 'msg' => '绑定行格式错误');
				continue;
			}

			$d = strtolower(ep_request_str('domain', '', $row));
			$subdir = ep_request_str('subdir', '', $row);
			$proto = ep_request_str('proto', '', $row);
			$proto = $proto === '' ? 'http' : $proto;

			if ($d === '') {
				$out['items'][] = array('domain' => '', 'ok' => false, 'msg' => '域名不能为空');
				continue;
			}

			if ($subdir === '') {
				if ($last_ip === '') {
					$out['items'][] = array('domain' => $d, 'ok' => false, 'msg' => '没有值,增加失败');
					continue;
				}

				$subdir = $last_ip;
			}

			$res = $this->addOneRow($vhost, $user, $d, $subdir, $proto, $replace, true);

			if ($res === '成功') {
				$last_ip = $subdir;
			}

			$out['items'][] = array('domain' => $d, 'ok' => $res === '成功', 'msg' => $res);
		}

		if ($last_ip !== '') {
			apicall('vhost', 'reloadDomainBindings', array($vhost));
			$this->refreshBinding($vhost);
		}
		exit(json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE));
	}

	/** 两个入口使用同一回源格式，仅管理员可提交预格式化回源或 TCP。 */
	private function prepareOrigin(&$value, $proto, $admin)
	{
		if (preg_match('#^(?:https?|server)://#i', $value)) {
			return $admin ? null : '普通站点只能填写公网源站 IP，不能填写完整回源串';
		}
		if ($proto === 'tcp' && !$admin) return 'tcp回源协议只能由管理员添加';
		$parts = explode(':', $value, 2);
		$host = $parts[0];
		$port = isset($parts[1]) ? $parts[1] : ($proto === 'https' ? '443' : '80');
		if (!checkIp($host) || strpos($host, '.') === false) return '源站IP填写错误';
		if (!$admin && !ep_ip_is_public($host)) return '普通站点的源站 IP 必须是公网地址';
		if (!preg_match('/^[0-9]{1,5}$/D', $port) || intval($port) < 1 || intval($port) > 65535) {
			return '源站端口填写错误';
		}
		$node = $host . ':' . intval($port);
		$value = 'server://nodes=' . $node . ':0:1';
		if ($proto === 'tcp') {
			$value .= '/proto=tcp/error_count=1/error_try_time=30';
		} elseif ($proto === 'https') {
			$value = 'server://proto=https/nodes=' . $node . 's:0:1';
		} elseif ($proto === 'follow') {
			$value .= '|/nodes=' . $host . ':443s:0:1';
		}
		return null;
	}

	/** 读取确切归属；普通站点须持有泛域对应主域，且不能落在别人的泛域下。 */
	private function checkBindingOwner($vhost, $domain, $admin, $batch, $replace, &$existing)
	{
		$rows = daocall('vhostinfo', 'getDomainBindings', array($vhost, $domain, $admin));
		if (!is_array($rows)) return '绑定域名失败';
		$conflict = '该域名已被他人绑定，请联系管理员';
		$needsApex = !$admin && strncmp($domain, '*.', 2) === 0;
		foreach ($rows as $row) {
			if (!is_array($row) || !isset($row['name'], $row['vhost']) || !is_scalar($row['vhost']) || strval($row['vhost']) === '') {
				return $conflict;
			}
			$owner = strval($row['vhost']);
			if ($row['name'] !== $domain) {
				if ($owner !== $vhost) return $conflict;
				if ($row['name'] === substr($domain, 2)) $needsApex = false;
				continue;
			}
			// 多条同名记录归属不唯一时不能整组改写。
			if ($existing !== null) return $conflict;
			if ($owner !== $vhost) {
				if (!$admin || $batch || !$replace) return $conflict;
				$old = daocall('vhost', 'getVhost', array($owner));
				if (!isset($old['status']) || !is_scalar($old['status']) || strval($old['status']) !== '1') return $conflict;
			} elseif (!$replace) {
				return '该域名已绑定，请选择覆盖同名记录';
			}
			$existing = $row;
		}
		return $needsApex ? '泛域名只能绑定在自己已绑定的主域名下，如需为其他域名开启泛解析请联系管理员' : null;
	}

	/** 每行单独事务：归属、实时配额与写入同一快照，失败不影响其它行。 */
	private function addOneRow($vhost, $user, $domain, $subdir, $proto, $replace, $batch = false)
	{
		if ($domain === '') return '域名不能为空';
		$vhost = strval($vhost);
		$admin = (bool) getRole('admin');
		if (($domain !== '*' || !$admin) && (!checkDomain($domain) || strpos($domain, '..') !== false)) return '域名不合法';
		$rules = $this->bindingRules();
		if (!$admin && $rules['wildcard']) {
			$main = $this->get_main_domain($domain);
			if ($main === null || strpos($main, '*') !== false) return '域名不合法';
		} elseif (!$admin && strpos($domain, '*') !== false) {
			return '域名不合法,泛绑定只能由管理员添加';
		}
		if (isset($rules['reserved'][$domain])) return '该域名为保留域名,不允许绑定,请联系管理员';
		$suffix = $rules['gift'];
		$gift = $suffix !== '' && $domain === strtolower($vhost) . '.' . $suffix;
		if (!$gift && $suffix !== '' && ($domain === $suffix || substr($domain, -strlen($suffix) - 1) === '.' . $suffix)) {
			return '该域名为赠送域名,不能绑定其他的二级域名';
		}
		$cdn = !empty($user['cdn']);
		if ($cdn) {
			$error = $this->prepareOrigin($subdir, $proto, $admin);
			if ($error !== null) return $error;
		}

		$started = false;
		try {
			$started = daocall('vhostinfo', 'begin', array());
			if (!$started) return '绑定域名失败';
			$existing = null;
			$error = $this->checkBindingOwner($vhost, $domain, $admin, $batch, $replace, $existing);
			if ($error !== null) return $error;
			$owner = $existing === null ? null : strval($existing['vhost']);
			$editing = $owner === $vhost;
			// 登录时缓存的方案可能已经变更，按当前方案判断新增/替换后的占用。
			$plan = daocall('vhost', 'getVhost', array($vhost));
			if (!isset($plan['domain']) || !is_numeric($plan['domain']) || intval($plan['domain']) === 0) return '该空间不允许绑定域名';
			if ($cdn !== !empty($plan['cdn'])) return '站点配置已变更，请刷新页面';
			$limit = intval($plan['domain']);
			if (!$editing && $limit > 0) {
				$count = daocall('vhostinfo', 'getDomainCount', array($vhost));
				if (!is_numeric($count)) return '绑定域名失败';
				if ($count >= $limit) return '该空间绑定域名数限制为:' . $limit . '个';
			}
			if (!$cdn) {
				if (isset($plan['subdir_flag']) && $plan['subdir_flag'] == 1) {
					$max = isset($plan['max_subdir']) ? intval($plan['max_subdir']) : 0;
					if ($max > 0 && !daocall('vhostinfo', 'checkDomainSubdir', array($vhost, $subdir, $max, $editing ? $domain : null))) {
						return '最多绑定子目录限制为:' . $max;
					}
				} else {
					$subdir = isset($plan['subdir']) && is_scalar($plan['subdir']) ? strval($plan['subdir']) : '';
				}
				if (!path_is_safe_subpath($subdir)) return '子目录不合法';
			} elseif ($editing && isset($existing['value']) && is_string($existing['value'])) {
				$old = $existing['value'];
				if (!$admin && strpos($old, 'proto=tcp') !== false) return 'tcp回源协议只能由管理员修改';
				$cert = ';' . $domain . '.crt|' . $domain . '.key';
				if (strncasecmp($old, 'server://', 9) === 0 && strpos($old, $cert) !== false
					&& strncasecmp($subdir, 'server://', 9) === 0 && strpos($subdir, ';') === false) {
					$subdir .= $cert;
				}
			}
			if ($owner === null) {
				$written = daocall('vhostinfo', 'addInfo', array($vhost, $domain, 0, $subdir));
			} else {
				// 原位更新，失败保留旧绑定及排序 id，同名其它类型不受影响。
				$changes = array('value' => $subdir);
				if (!$editing) $changes['vhost'] = $vhost;
				$written = daocall('vhostinfo', 'updateInfo', array($owner, $domain, $changes, 0));
			}
			if ($written !== 1 || !daocall('vhostinfo', 'commit', array())) return '绑定域名失败';
			$started = false;
		} catch (PDOException $e) {
			return '绑定域名失败';
		} finally {
			if ($started) daocall('vhostinfo', 'rollback', array());
		}

		if (!$batch) {
			apicall('vhost', 'reloadDomainBindings', array($vhost, $owner));
			if ($owner !== null && !$editing) $this->refreshBinding($owner);
		}
		if ($gift && !$editing) apicall('record', 'addDnsdunRecord', array($vhost));
		if (!$cdn) apicall('vhost', 'copyIndexForUser', array($vhost, $subdir));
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

		if (!apicall('vhost', 'delInfo', array($vhost, $domain, 0, null))) {
			exit('删除域名失败');
		}

		// 仅本站赠送域名确实解绑后，才删除对应的远端记录。
		$suffix = $this->giftSuffix();
		if ($suffix !== '' && $domain === strtolower(strval($vhost)) . '.' . $suffix) {
			$vhostinfo = daocall('vhost', 'getVhost', array($vhost));
			if (isset($vhostinfo['recordid']) && is_scalar($vhostinfo['recordid'])
				&& preg_match('/^[0-9]+$/D', strval($vhostinfo['recordid'])) && intval($vhostinfo['recordid']) > 0) {
				@apicall('record', 'delDnsdunRecord', array(intval($vhostinfo['recordid'])));
			}
		}

		$user = ep_vhost_user($vhost);
		if (!empty($user['cdn']) && !empty($user['doc_root']) && is_string($user['doc_root'])) {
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

		notice_cdn_changed($vhost);
		exit('成功');
	}

}

?>