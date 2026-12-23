<?php
needRole('vhost');
class IndexControl extends Control
{
	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	public function __destruct()
	{
		parent::__destruct();
	}

	public function tt()
	{
	}

	/**
	 * sync前,ajax取得多节点CDN节点数。
	 */
	public function getNode()
	{
		$nodes = daocall('manynode', 'get', array());

		if ($nodes) {
			exit('200');
			return NULL;
		}

		exit('404');
	}

	public function module()
	{
		$vhost = getRole('vhost');
		/* 直接打开该动作时会话里可能还没有 user 行（未经过首页初始化），
		 * 未加 isset 会触发 PHP 8 未定义下标，并把 null 传给 modcall。 */
		$user = ep_vhost_user($vhost);
		$module = isset($user['module']) ? $user['module'] : '';

		if (!$module) {
			$this->_tpl->assign('msg', 'module错误');
			return $this->main();
		}

		$msg = modcall($module, $module . '_call', array($user));

		if ($msg) {
			$this->_tpl->assign('msg', $msg);
		}

		return $this->main();
	}

	public function phpset()
	{
		$vhost = getRole('vhost');
		$versions = modcall('php', 'php_get_version');
		/* 扩展目录不可读时 php_get_version() 返回 false，array_key_exists()
		 * 在 PHP 8 会抛 TypeError，切换版本的请求直接 500。 */
		if (!is_array($versions)) {
			$versions = array();
		}
		if (ep_request_str('op') === 'change') {
			// 页面本身允许 GET 打开，但切换版本是写操作，必须走 POST。
			$this->require_post();
			// 写库 + 通知节点重载可能较慢，只读会话：先释放文件会话锁。
			ep_session_release_lock();
			// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
			$v = ep_request_str('v');
			if(empty($v) || !array_key_exists($v, $versions))exit('参数错误');

			/* 目标版本可能是独立 phpXX-fpm 容器（server: 前缀），写死 cmd:
			 * 会让站点指到不存在的本地 CGI；与 phpset.ctl / module php_call
			 * 同口径按扩展配置推导 handler 前缀。 */
			$prefix = modcall('php', 'php_get_handler_prefix', array($v));
			if ($prefix !== 'server:' && $prefix !== 'cmd:') {
				$prefix = 'cmd:';
			}
			$arr['value'] = '1,' . $prefix . $v . ',*';

			if (!apicall('vhost', 'updateInfo', array($vhost, '1,php', $arr, 3))) {
				exit('修改失败');
			}

			if (!apicall('vhostinfo', 'set2', array($vhost, 'moduleversion', 101, $v))) {
				exit('修改失败');
			}
			exit('修改成功');
		}

		$vhostinfo = apicall('vhostinfo', 'get2', array(getRole('vhost'), 'moduleversion', 101));
		/* 站点未设置过 PHP 版本时 get2 返回 false，直接取 value 会告警，
		 * 且 substr('') 会拼出 "PHP-." 的伪版本号。 */
		$value = (is_array($vhostinfo) && isset($vhostinfo['value'])) ? strval($vhostinfo['value']) : '';
		$value = ($value !== '') ? 'PHP-' . substr($value, -2, 1) . '.' . substr($value, -1, 1) : '';

		$this->_tpl->assign('versions', $versions);
		$this->_tpl->assign('version', $value);
		return $this->_tpl->fetch('phpset.html');
	}

	public function index()
	{
		$this->main();
	}

	public function rebootProcess()
	{
		$this->require_post();
		// 重启站点进程需等待引擎返回（慢动作），只读会话：先释放会话锁。
		ep_session_release_lock();
		$vh = getRole('vhost');
		$result = apicall('vhost', 'rebootProcess', array($vh));

		if ($result) {
			exit('重启成功');
		}

		exit('重启失败');
	}

	public function sync()
	{
		$this->require_post();
		//apicall('cdn', 'sync_vhost_all', array());
		exit();
	}

	public function top()
	{
		// 顶部栏每次页面加载都会读取站点/模板环境，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$vhost = getRole('vhost');
		$this->assign('vhost', $vhost);
		/* 用户可能直接打开子页面（未先经过首页），此时会话里还没有 user/quota，
		 * 直接下标访问在 PHP 8 会告警；缺失时回落到数据库 / 空数组。 */
		$user = ep_vhost_user($vhost);

		if (!is_array($user)) {
			$user = array();
		}

		$node = isset($user['node']) ? $user['node'] : 'localhost';
		$hasEnv = apicall('tplenv', 'hasEnv', array(isset($user['templete']) ? $user['templete'] : '', isset($user['subtemplete']) ? $user['subtemplete'] : ''));
		$this->_tpl->assign('hasEnv', $hasEnv);
		$webftp_url = '?c=index&a=webftp';
		$this->assign('webftp_url', $webftp_url);
		$quota = isset($_SESSION['quota'][$vhost]) ? $_SESSION['quota'][$vhost] : array();
		$ssl = 0;
		if (isset($user['port']) && strchr($user['port'], 's')) {
			$ssl = 1;
		}
		$this->_tpl->assign('ssl', $ssl);
		return $this->_tpl->fetch('top.html');
	}

	public function left()
	{
		$this->_tpl->display('left.html');
	}

	public function main()
	{
		$vhost = getRole('vhost');
		$admin = getRole('admin');
		$user = daocall('vhost', 'getVhost', array($vhost));
		$vhost_domain = daocall('setting', 'get', array('vhost_domain'));
		$quota = array();
		/* 站点行缺失（已被删除但会话仍存活）时下面的 if 不会执行，
		 * 而 kfinfo.html 直接调用 count($subtempletes)；未赋值在 PHP 8
		 * 会抛 TypeError 让用户首页 500。先给空数组兜底。 */
		$subtempletes = array();

		if ($vhost_domain) {
			$this->_tpl->assign('vhost_domain', $vhost_domain);
		}

		$webftp_url = '?c=index&a=webftp';
		$this->assign('webftp_url', $webftp_url);

		/* 站点已被删除但会话仍在时 getVhost 返回 false；对 false 写 ['node']
		 * 在 PHP 8.1+ 会报「Automatic conversion of false to array」弃用，
		 * 随后 if ($user) 又因自动转化出的数组为真而继续执行，把
		 * array('node'=>'localhost') 写回会话，污染后续请求。 */
		if (is_array($user)) {
			$user['node'] = 'localhost';
			/* 历史脏行/精简行可能缺字段或字段为数组：补标量默认值，避免首页
			 * 直接下标/strchr/字符串拼接产生 PHP 8 告警与 TypeError。 */
			$defaults = array('db_quota' => 0, 'db_type' => '', 'port' => '', 'module' => '');

			foreach ($defaults as $key => $default) {
				if (!isset($user[$key]) || !is_scalar($user[$key])) {
					$user[$key] = $default;
				}
			}
		}

		if (is_array($user) && $user) {
			// 低负载/可用性：kangle 版本与模板列表缓存到会话，同一用户短时间
			// 刷新首页不再每次串行等待多次 WHM 往返；WHM 异常时回退旧缓存。
			$this->kangleInfoCached();
			if (0 < $user['db_quota'] && $user['db_type'] != 'sqlsrv') {
				/*
				 * 统一走面板内的 SSO 入口（?c=index&a=dbadmin），不再直连 :3313。
				 *
				 * 原实现直接给出 http://host:3313/?db=xxx，跳过了 dbadmin() 里的
				 * 「授权 PMA 专用账号 + 签发 pma_sso_token」两步。结果是：只有在
				 * 用户此前恰好点过一次 SSO 入口、cookie 尚未过期的情况下才免密；
				 * 首次点击或 token 过期后会掉到 phpMyAdmin 自带登录页，而空间用户
				 * 并不知道 PMA 专用账号的密码，等于入口失效。
				 *
				 * 改为相对地址后，端口/协议(4413)与令牌签发全部由 dbadmin() 统一
				 * 决定，避免此处再维护一份 http/https 分支。
				 */
				$this->_tpl->assign('dbadmin_url', '?c=index&a=dbadmin');
			}

			$_SESSION['user'][$vhost] = $user;
			$node_info = apicall('nodes', 'getInfo', array($user['node']));

			if (is_array($node_info) && isset($node_info['host']) && is_scalar($node_info['host'])) {
				$this->_tpl->assign('node_host', strval($node_info['host']));
			}

			$this->_tpl->assign('node', $node_info);
			$this->_tpl->assign('product', $user);
			//$user['product_name'] = $product_info['name'];
			$quota = apicall('vhost', 'getQuota', array($user));

			if ($quota) {
				$_SESSION['quota'][$vhost] = $quota;
				$this->_tpl->assign('quota', $quota);
			}

			$flow = apicall('flow', 'getCurrentMonthFlow', array($vhost));
			// 流量服务不可达时返回 false；kfinfo.html 直接做算术与下标访问，
			// false 会触发「Trying to access array offset on false」。默认 0 显示。
			$flow = is_array($flow) ? $flow : array();
			$flow += array('flow' => 0, 'flow_cache' => 0);
			$this->_tpl->assign('flow', $flow);
			$subtempletes = $this->subTempleteListCached(
				$user['node'],
				isset($user['templete']) ? $user['templete'] : ''
			);
			// 节点调用失败会返回空数组；模板里 count($subtempletes) 在 PHP 8 下会抛
			// TypeError 导致主机信息页 500，这里统一降级为空数组。
			$subtempletes = is_array($subtempletes) ? $subtempletes : array();
			$ssl = 0;

			if (strchr(strval($user['port']), 's')) {
				$ssl = 1;
			}

			$this->_tpl->assign('ssl', $ssl);
			$module = $user['module'];
			// kfinfo.html 无条件读取该键；站点未绑定模块时补空串避免告警。
			$this->_tpl->assign('module_link', '');

			if ($module) {
				$module_link = modcall($module, $module . '_link', $user);

				if ($module_link) {
					$this->_tpl->assign('module_link', $module_link);
				}
			}
		}

		if ($admin) {
			$this->_tpl->assign('admin', $admin);
		}

		$this->_tpl->assign('subtempletes', $subtempletes);
		// kfinfo.html 无条件读取 $quota.*；配额查询失败/为 0 时上面不会赋值，
		// 未定义会导致模板逐项告警且配额卡片空白，这里统一兜底为空值。
		$quota = is_array($quota) ? $quota : array();
		$quota += array('web_limit' => 0, 'web_used' => 0, 'db_limit' => 0, 'db_used' => 0);
		$this->_tpl->assign('quota', $quota);
		$this->_tpl->assign('msg', '');
		$this->_tpl->assign('user', is_array($user) ? $user : array('name' => $vhost));
		/* 会话数据已全部写入，模板渲染只读：提前释放文件会话锁，避免
		 * 渲染/输出阶段继续阻塞同浏览器其它标签页请求。 */
		ep_session_release_lock();
		return $this->_tpl->fetch('kfinfo.html');
	}

	/**
	 * 缓存 kangle 版本信息（默认 60 秒）。
	 *
	 * 首页每次刷新都会调用 core.whm info（本机 HTTP 往返）；版本信息极少变化，
	 * 缓存 60 秒可显著减少高频刷新/多标签页下的 WHM 压力。WHM 失败时若已有
	 * 旧缓存继续使用并把时间戳前移（约 10 秒后再试），避免控制台抖动拖慢首页。
	 *
	 * @param int $ttl 秒
	 * @return array array('kangle_version'=>string,'kangle_type'=>string)
	 */
	private function kangleInfoCached($ttl = 60)
	{
		$cached = isset($_SESSION['kangle_info']) && is_array($_SESSION['kangle_info'])
			? $_SESSION['kangle_info'] : array();
		$ts = isset($cached['ts']) ? intval($cached['ts']) : 0;

		if ($ts > 0 && (time() - $ts) <= $ttl
			&& isset($cached['kangle_version'], $cached['kangle_type'])) {
			return array(
				'kangle_version' => $cached['kangle_version'],
				'kangle_type' => $cached['kangle_type'],
			);
		}

		$info = apicall('nodes', 'getKangleInfo', array('localhost'));

		if (is_object($info) && method_exists($info, 'get')) {
			$version = (string) $info->get('version');
			$type = (string) $info->get('type');
			$_SESSION['kangle_info'] = array(
				'kangle_version' => $version,
				'kangle_type' => $type,
				'ts' => time(),
			);
			return array('kangle_version' => $version, 'kangle_type' => $type);
		}

		if (isset($cached['kangle_version'])) {
			$_SESSION['kangle_info']['ts'] = time() - max(0, intval($ttl) - 10);
			return array(
				'kangle_version' => $cached['kangle_version'],
				'kangle_type' => isset($cached['kangle_type']) ? $cached['kangle_type'] : '',
			);
		}

		return array('kangle_version' => '', 'kangle_type' => '');
	}

	/**
	 * 缓存节点子模板列表（默认 300 秒）。
	 *
	 * listSubTemplete 走 core.whm list_tvh（本机 HTTP 往返，5s 超时）；模板集合
	 * 仅在管理员安装模板时变化，按「节点:主模板」缓存可消除首页刷新的大量 WHM
	 * 请求。查询失败时回退旧缓存并推迟约 10 秒重试；无缓存返回空数组（与旧行为
	 * 一致，模板 count() 不会收到 null）。
	 *
	 * @return array
	 */
	private function subTempleteListCached($node, $templete, $ttl = 300)
	{
		$node = is_scalar($node) ? strval($node) : '';
		$templete = is_scalar($templete) ? strval($templete) : '';
		$key = $node . ':' . $templete;
		$cache = isset($_SESSION['subtempletes_cache']) && is_array($_SESSION['subtempletes_cache'])
			? $_SESSION['subtempletes_cache'] : array();
		$entry = isset($cache[$key]) && is_array($cache[$key]) ? $cache[$key] : null;

		if (is_array($entry) && isset($entry['ts'], $entry['list'])
			&& is_array($entry['list']) && (time() - intval($entry['ts'])) <= $ttl) {
			return $entry['list'];
		}

		$list = apicall('nodes', 'listSubTemplete', array($node, $templete));

		if (is_array($list)) {
			$_SESSION['subtempletes_cache'][$key] = array('ts' => time(), 'list' => $list);
			return $list;
		}

		if (is_array($entry) && isset($entry['list']) && is_array($entry['list'])) {
			$_SESSION['subtempletes_cache'][$key]['ts'] = time() - max(0, intval($ttl) - 10);
			return $entry['list'];
		}

		return array();
	}

	public function changeSubtemplete()
	{
		$this->require_post();
		$vhost = getRole('vhost');
		// 写库并通知节点重载可能较慢，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		apicall('vhost', 'changeSubtemplete', array('localhost', $vhost, filterParam(ep_request_str('subtemplete'))));
		return $this->main();
	}

	public function webftp()
	{
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);
		$root = ep_normalize_docroot(isset($user['doc_root']) ? $user['doc_root'] : '');

		if ($root === '') {
			exit('站点目录配置非法');
		}

		$_SESSION['webftp_docroot'] = $root;
		$_SESSION['webftp_user'] = isset($user['uid']) ? $user['uid'] : '';
		$_SESSION['webftp_group'] = isset($user['gid']) ? $user['gid'] : '';
		ob_clean();
		header('Location: ?c=webftp&a=enter');
	}

	public function dbadmin()
	{
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);
		$dbName = isset($user['db_name']) ? $user['db_name'] : '';
		/* 授权/回收 phpMyAdmin 专用账号需连接 MySQL（慢动作），只读会话：
		 * 先释放文件会话锁，避免阻塞同浏览器其它标签页的并发请求。 */
		ep_session_release_lock();

		$ssoConfig = '/vhs/kangle/nodewww/dbadmin_sso_config.php';
		$ssoLib = '/vhs/kangle/nodewww/dbadmin_sso_lib.php';

		if (!file_exists($ssoConfig) || !file_exists($ssoLib)) {
			echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>MySQL 管理</title>'
			     . '<style>body{font-family:Arial,sans-serif;padding:40px;text-align:center;background:#f5f5f5}'
			     . 'h2{color:#333}.err{color:#e74c3c;font-size:16px;margin:20px 0}'
			     . 'a{color:#3498db;text-decoration:none;border:1px solid #3498db;padding:8px 20px;border-radius:4px;display:inline-block;margin-top:15px}'
			     . 'a:hover{background:#3498db;color:#fff}</style></head>'
			     . '<body><h2>MySQL 数据库管理</h2>'
			     . '<p class="err">phpMyAdmin 未安装或未配置，无法使用在线 MySQL 管理功能。</p>'
			     . '<p>请联系管理员安装 phpMyAdmin 后再试。</p>'
			     . '<a href="?c=index&a=main">返回主机信息</a></body></html>';
			exit();
		}

		/* 确保 phpMyAdmin 单点登录账号已获得该 vhost 数据库的授权（幂等） */
		$ok = $this->ensurePmaSso($dbName);
		if (!$ok) {
			echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>MySQL 管理</title>'
			     . '<style>body{font-family:Arial,sans-serif;padding:40px;text-align:center;background:#f5f5f5}'
			     . 'h2{color:#333}.err{color:#e74c3c;font-size:16px;margin:20px 0}'
			     . 'a{color:#3498db;text-decoration:none;border:1px solid #3498db;padding:8px 20px;border-radius:4px;display:inline-block;margin-top:15px}'
			     . 'a:hover{background:#3498db;color:#fff}</style></head>'
			     . '<body><h2>MySQL 数据库管理</h2>'
			     . '<p class="err">phpMyAdmin 授权失败，无法使用在线 MySQL 管理功能。</p>'
			     . '<p>请确认 MySQL 服务正常运行后重试。</p>'
			     . '<a href="?c=index&a=main">返回主机信息</a></body></html>';
			exit();
		}

		/* 生成带签名、短时效的登录令牌（仅含 db 名与过期时间，密码不下发） */
		$token = $this->makePmaToken($dbName);

		/*
		 * 将令牌写入 HttpOnly Cookie（同主机、跨端口共享：vhost 面板 :3312 与
		 * phpMyAdmin :3313 同属一个主机名）。phpMyAdmin 内部 reload 重定向会剥离
		 * 查询参数，故令牌走 Cookie 才能在自动登录时存活。
		 */
		setcookie('pma_sso_token', $token, array(
			'path' => '/',
			'httponly' => true,
			'samesite' => 'Lax',
			// HTTPS 下禁止浏览器通过明文连接回传令牌。
			'secure' => is_https(),
		));

		$proto = is_https() ? 'https' : 'http';
		$port = is_https() ? '4413' : '3313';
		$request_host = ep_request_hostname();
		$dbadmin_url = $proto . '://' . ($request_host === '' ? 'localhost' : $request_host) . ':' . $port
			. '/?db=' . urlencode($dbName);

		ob_clean();
		header('Location: ' . $dbadmin_url);
		exit();
	}

	/**
	 * 为 phpMyAdmin 单点登录准备专用账号，并授予该 vhost 数据库的完整权限。
	 * 使用 easypanel 节点特权 MySQL 连接（root），幂等、可重复调用。
	 *
	 * @param string $dbName vhost 数据库名
	 * @return bool
	 */
	private function ensurePmaSso($dbName)
	{
		if (!$dbName || $dbName === 'mysql' || $dbName === 'root') {
			return false;
		}
		$ssoConfig = '/vhs/kangle/nodewww/dbadmin_sso_config.php';
		$ssoLib = '/vhs/kangle/nodewww/dbadmin_sso_lib.php';
		if (!file_exists($ssoConfig) || !file_exists($ssoLib)) {
			return false;
		}
		include_once $ssoConfig;
		include_once $ssoLib;

		$db = apicall('nodes', 'makeDbProduct', array('localhost'));
		if (!$db) {
			return false;
		}
		/* NP-03：改用每库派生的独立账号授权（仅本库权限），替代共享账号，
		 * 跨租户越权在 MySQL 权限层被根治。 */
		$ok = $db->grantPma($dbName, pma_sso_db_user($dbName), pma_sso_db_pass($dbName));
		/* 回收旧共享账号 easypanel_pma 的历史累积授权（幂等；账号不存在或
		 * 已无权限时 REVOKE 报错属预期，不影响本次派生账号授权结果）。 */
		@$db->revokePma(PMA_SSO_USER);
		return $ok;
	}

	/**
	 * 生成 phpMyAdmin 单点登录令牌（HMAC 签名，含 db 名与过期时间）。
	 *
	 * @param string $dbName vhost 数据库名
	 * @return string
	 */
	private function makePmaToken($dbName)
	{
		$ssoConfig = '/vhs/kangle/nodewww/dbadmin_sso_config.php';
		$ssoLib = '/vhs/kangle/nodewww/dbadmin_sso_lib.php';
		if (!file_exists($ssoConfig) || !file_exists($ssoLib)) {
			return '';
		}
		include_once $ssoConfig;
		include_once $ssoLib;
		return pma_sso_sign($dbName);
	}

	public function ftp()
	{
		$this->require_post();
		$vhost = getRole('vhost');
		// 写库并可能触发节点同步，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$ftp_subdir = ep_request_str('ftp_subdir', '', null, false);

		// 按路径段精确拒绝 '..'：strstr 子串匹配会误伤 .../..x 等合法目录名，
		// 导致用户无法设置含两个点的合法 ftp 子目录。
		if (path_has_traversal(strval($ftp_subdir))) {
			exit('ftp目录设置错误');
		}

		$ftp_subdir = str_replace('\\', '/', $ftp_subdir);
		daocall('vhost', 'updateFtp', array(
	$vhost,
	array('ftp' => intval(ep_request_str('ftp')), 'ftp_subdir' => filterParam($ftp_subdir))
	));
		return $this->ftpForm();
	}

	public function ftpForm()
	{
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);
		$this->_tpl->assign('user', $user);
		$this->_tpl->assign('server_ip', ep_server_ip_for_display());
		return $this->_tpl->fetch('ftp.html');
	}

	public function refreshDbUsed()
	{
		$this->require_post();
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);
		$status = isset($user['status']) ? intval($user['status']) : 0;
		$db_quota = isset($user['db_quota']) ? intval($user['db_quota']) : 0;

		if($status != 3 || $db_quota == 0) exit('无需刷新');

		// 查询 MySQL 用量并可能解封站点（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$db = apicall('nodes', 'makeDbProduct', array('localhost'));

		if (!$db) {
			exit('数据库连接失败，请稍后重试');
		}

		$db_used = $db->used($vhost, true);

		if($db_used!==false){
			if($db_used < $db_quota){
				// changeStatus 失败时站点仍处于暂停状态，原实现仍提示「恢复成功」。
				if (!apicall('vhost', 'changeStatus', array('localhost', $vhost, 0))) {
					exit('数据库容量已恢复，但自动解封失败，请联系管理员');
				}

				exit('网站状态恢复成功');
			}else{
				exit('请先清理数据或升级容量后再刷新');
			}
		}
		exit('刷新失败');
	}
}

?>