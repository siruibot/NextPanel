<?php
needRole('vhost');
class WebappControl extends Control
{
	public function index()
	{
		// 已装应用按页读取：列表数量随安装次数增长，全量读取会拖慢页面与内存。
		$page = max(1, intval(ep_request_str('page')));
		$page_count = 20;
		$count = 0;
		$list = daocall('vhostwebapp', 'getPage', array(getRole('vhost'), $page, $page_count, &$count));
		// DAO 失败返回 false：count(false) 在 PHP 8 抛 TypeError，应用列表页 500。
		$list = is_array($list) ? $list : array();
		$total_page = (int) ceil($count / $page_count);

		if ($total_page < 1) {
			$total_page = 1;
		}

		if ($page > $total_page) {
			$page = $total_page;
		}

		$this->_tpl->assign('sum', $count);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('list', $list);
		return $this->_tpl->fetch('webapp/show.html');
	}

	public function browse()
	{
		// 应用商店跳转前需等待远端 WHM 域名信息（最长 10s），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$result = apicall('webapp', 'getDomainInfo', array(getRole('vhost')));

		if (!$result) {
			exit('不能连接节点，请联系管理员');
		}

		$https = isset($_SERVER['HTTPS']) ? strval($_SERVER['HTTPS']) : '';
		$url = strcasecmp($https, 'ON') == 0 ? 'https://' : 'http://';
		$url .= ep_request_host();
		$url .= $_SERVER['PHP_SELF'];
		$url .= '?c=webapp';
		/* 商店地址与 API 侧共用同一归一化：只接受 host[:port]，且固定走
		 * HTTPS——明文页面允许中间人在跳转前篡改商店内容与下载链接。 */
		$store = ep_webapp_store_host(daocall('setting', 'get', array('webapp_url')));

		if ($store === '') {
			exit('应用商店地址配置不合法（只允许主机名，且必须使用 HTTPS），请检查 webapp_url 设置');
		}

		$gourl = 'https://' . $store . '/admin/?c=webapp&a=pageApp';
		$gourl .= '&url=' . urlencode($url);
		$file_exts = $result->getAll('file_ext');

		foreach ((array) $file_exts as $file_ext) {
			// file_ext 来自节点响应，含 CR/LF 会截断 Location 头（响应头注入）。
			$gourl .= '&file_ext[]=' . rawurlencode(str_replace(array("\r", "\n"), '', strval($file_ext)));
		}

		// 配置中的主机名同样不允许控制字符进入响应头。
		$gourl = str_replace(array("\r", "\n"), '', $gourl);
		header('Location: ' . $gourl);
		exit();
	}

	public function install()
	{
		$step = intval(ep_request_str('step'));

		// step=0 只展示域名选择表单（允许 GET）；step>=1 会复制文件/写库，
		// 必须 POST，避免 <img src="…a=install&step=1…"> 借会话安装应用。
		if ($step !== 0) {
			$this->require_post();
			/* 安装/下载步骤会先访问应用商店元数据、再等待远端 WHM（最长 10s），
			 * 只读会话：先释放文件会话锁，避免阻塞同浏览器其它请求；真正写入
			 * webapp_download 标记前再短暂重开会话。 */
			ep_session_release_lock();
		}
		$this->_tpl->assign('id', filterParam(isset($_REQUEST['id']) ? $_REQUEST['id'] : '', 'int'));

		/* 这些值会回显到模板的 HTML 属性与 JS 字符串里；先剥离引号/尖括号/
		   反斜杠/控制字符，避免 ?appname=';alert(1)// 之类的反射型 XSS。 */
		$appid = ep_strip_html_chars(isset($_REQUEST['appid']) ? $_REQUEST['appid'] : '');
		$appname = ep_strip_html_chars(isset($_REQUEST['appname']) ? $_REQUEST['appname'] : '');
		$appver = ep_strip_html_chars(isset($_REQUEST['appver']) ? $_REQUEST['appver'] : '');
		$req_dir = ep_strip_html_chars(isset($_REQUEST['dir']) ? $_REQUEST['dir'] : '');
		$req_domain = ep_strip_html_chars(isset($_REQUEST['domain']) ? $_REQUEST['domain'] : '');

		if ($step == 0) {
			// 仅展示域名选择表单：读取远端域名信息（最长 10s）前释放会话锁；
			// step>=1 仍会写 $_SESSION['webapp_download']，不能在该分支外释放。
			ep_session_release_lock();
			$this->_tpl->assign('appid', $appid);
			$this->_tpl->assign('appname', $appname);
			$this->_tpl->assign('appver', $appver);
			$this->_tpl->assign('dir', $req_dir);
			$result = apicall('webapp', 'getDomainInfo', array(getRole('vhost')));

			if (!$result) {
				exit('不能连接节点，请联系管理员');
			}

			$this->_tpl->assign('domain', $result->getAll('domain'));
			return $this->_tpl->fetch('webapp/step0.html');
		}

		$node_name = apicall('vhost', 'getNode', array(getRole('vhost')));
		$node = apicall('nodes', 'getInfo', array($node_name));

		if (!$node) {
			exit('得到节点信息错误，请联系管理员');
		}

		if ($step == 1) {
			$this->require_post();
			$domain = $req_domain;
			$dir = $req_dir;
			$force = intval(ep_request_str('force'));

			// 仅当某一路径段精确等于 '..' 才拒绝：strstr 子串匹配会误伤
			// .../..x/a..b 等合法目录名，反而让正常安装失败。
			if (path_has_traversal($dir)) {
				exit('安装目录不合法');
			}

			$this->_tpl->assign('appid', $appid);
			$this->_tpl->assign('appname', $appname);
			$this->_tpl->assign('appver', $appver);
			$this->_tpl->assign('dir', $dir);
			$this->_tpl->assign('domain', $domain);

			if ($force == 0) {
				/* 节点地址可能是 IPv6 字面量或多 IP 主机，gethostbyname() 在
				 * 解析失败时原样返回输入，拿单个值跟域名比较会把「域名确实
				 * 解析到本节点」误判成 wrongdomain。这里按 A + AAAA 集合求交。 */
				$node_host = $node['host'] == 'localhost' ? ep_request_host() : $node['host'];
				$node_ips = ep_resolve_host_ips($node_host);
				$this->_tpl->assign('node_ip', empty($node_ips) ? strval($node_host) : implode(', ', $node_ips));

				if (!ep_host_ips_match($node_host, $domain)) {
					return $this->_tpl->fetch('webapp/wrongdomain.html');
				}
			}

			$appinfo = $this->fetchAppInfo($appid);

			if (!$appinfo) {
				exit('不能得到程序信息，请联系管理员。');
			}

			// appid 同时是节点 webapp/ 下的路径段，必须排除分隔符与穿越。
			if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,80}$/D', $appid)) {
				exit('程序编号不合法');
			}

			// 面板先拒绝明显的非 HTTPS 地址；节点守门程序会在实际执行时重新
			// 解析、校验并钉址，避免校验与连接之间发生 DNS 重绑定。
			if (!ep_is_public_https_url(isset($appinfo['url']) ? $appinfo['url'] : '')
				|| !preg_match('/^[a-f0-9]{32}$/iD', $appinfo['md5'])) {
				exit('程序下载地址或摘要不合法，请联系管理员。');
			}

			$whm = apicall('nodes', 'makeWhm', array($node_name));

			if (!$whm) {
				exit('不能连接节点，请联系管理员。');
			}

			$whmcall = new WhmCall('webapp.whm', 'download');
			$whmcall->addParam('php', ep_php_cli_binary());
			$whmcall->addParam('appid', $appid);
			$whmcall->addParam('url64', base64_encode($appinfo['url']));
			$whmcall->addParam('md5', $appinfo['md5']);
			$result = $whm->call($whmcall, 10);
			$code = $result ? intval($result->getCode()) : 500;
			$session = $result ? $result->get('session') : false;

			if (($code != 200 && $code != 201) || !is_scalar($session) || strval($session) === '') {
				exit('不能下载程序，请联系管理员。');
			}

			/* 远程调用期间会话已关闭：写入下载标记前重开会话，写后立即关闭，
			 * 兼顾状态持久化与并发不阻塞。重开失败（会话过期/目录不可写）时
			 * 明确报错，避免页面继续轮询一个永远查不到的下载任务。 */
			if (function_exists('ep_session_start') && ep_session_start()) {
				if (!isset($_SESSION['webapp_download']) || !is_array($_SESSION['webapp_download'])) {
					$_SESSION['webapp_download'] = array();
				}
				$_SESSION['webapp_download'][getRole('vhost') . ':' . $appid] = array(
					'session' => strval($session), 'node' => strval($node_name),
				);
				session_write_close();
			}
			else {
				exit('下载已启动，但保存下载状态失败，请重新登录后重试。');
			}

			return $this->_tpl->fetch('webapp/downinstall.html');
		}
	}

	public function uninstall()
	{
		$this->require_post();
		// 卸载需等待远端 WHM 执行完成（慢动作），只读会话：先释放会话锁。
		ep_session_release_lock();
		$id = filterParam(isset($_REQUEST['id']) ? $_REQUEST['id'] : '', 'int');
		$app = daocall('vhostwebapp', 'getapp', array($id, getRole('vhost')));

		if (!$app) {
			exit('没有该程序');
		}

		$appinfo = $this->fetchAppInfo($app['appid']);

		if (!$appinfo) {
			exit('不能得到程序信息，请联系管理员');
		}

		$node_name = apicall('vhost', 'getNode', array(getRole('vhost')));
		$whm = apicall('nodes', 'makeWhm', array($node_name));

		if (!$whm) {
			exit('不能连接节点，请联系管理员。');
		}

		$whmcall = new WhmCall('webapp.whm', 'uninstall');
		$whmcall->addParam('appid', $app['appid']);
		$whmcall->addParam('appdir', $appinfo['appdir']);
		$whmcall->addParam('vh', getRole('vhost'));
		$whmcall->addParam('phy_dir', $app['phy_dir']);
		$result = $whm->call($whmcall);
		if (!$result || $result->getCode() != 200) {
			exit('删除程序错误，请联系管理员.');
		}

		$this->_tpl->assign('app', $app);
		$this->_tpl->assign('appinfo', $appinfo);
		return $this->_tpl->fetch('webapp/uninstall.html');
	}

	public function ajaxInstall()
	{
		$this->require_post();
		// 安装需等待远端 WHM 执行完成（慢动作），只读会话：先释放会话锁。
		ep_session_release_lock();
		/* 请求层统一取参：?appid[]=x 这类数组直接 strval() 会触发
		 * 「Array to string conversion」告警，告警文本混进响应会破坏 JSON。 */
		$appid = ep_request_str('appid');
		$appname = ep_request_str('appname');
		$appver = ep_request_str('appver');
		$domain = ep_request_str('domain');
		$dir = ep_request_str('dir');

		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,80}$/D', $appid)) {
			$this->exitJson(array('code' => 400, 'msg' => '程序编号不合法'));
		}

		// 与 install() 的 step=1 保持同一约束：仅当某一路径段精确等于 '..'
		// 才拒绝；strstr 子串匹配会误伤 .../..x/a..b 等合法目录名，而真正
		// 的穿越（../）靠段匹配同样能拦住，getPhyDir() 不会越出站点根。
		if (path_has_traversal($dir)) {
			$this->exitJson(array('code' => 400, 'msg' => '安装目录不合法'));
		}

		$phy_dir = apicall('webapp', 'getPhyDir', array(getRole('vhost'), $domain, $dir));

		if (!$phy_dir) {
			$this->exitJson(array('code' => 500, 'msg' => '不能得到物理路径'));
		}

		$appinfo = $this->fetchAppInfo($appid);

		if (!$appinfo) {
			$this->exitJson(array('code' => 500, 'msg' => '不能得到程序信息，请联系管理员'));
		}

		if (path_has_traversal($appinfo['appdir'])) {
			$this->exitJson(array('code' => 400, 'msg' => '程序数据目录不合法'));
		}

		$node_name = apicall('vhost', 'getNode', array(getRole('vhost')));
		$whm = apicall('nodes', 'makeWhm', array($node_name));

		/* makeWhm 在节点配置缺失/握手失败时返回 false，原实现随后直接
		 * $whm->call() 会在 PHP 8 抛致命错误，前端只得到截断的响应。 */
		if (!$whm) {
			$this->exitJson(array('code' => 500, 'msg' => '节点连接失败'));
		}

		$whmcall = new WhmCall('webapp.whm', 'install');
		$whmcall->addParam('appid', $appid);
		$whmcall->addParam('appdir', $appinfo['appdir']);
		$whmcall->addParam('vh', getRole('vhost'));
		$whmcall->addParam('phy_dir', $phy_dir);
		$id = intval(ep_request_str('id'));
		$created = false;

		if ($id == 0) {
			$id = daocall('vhostwebapp', 'add', array(getRole('vhost'), $appid, $appname, $appver, $domain, $dir, $phy_dir));

			/* 安装记录写入失败时不能继续在节点落地代码：否则站点文件已安装但
			 * 面板无记录可管理/卸载；直接失败返回。 */
			if (!$id) {
				$this->exitJson(array('code' => 500, 'msg' => '保存安装记录失败'));
			}

			$created = true;
		}

		$result = $whm->call($whmcall);

		// call() 连接失败返回 false，原实现直接 ->getCode() 致命。
		if (!$result) {
			/* 新建记录 + 远端失败时回滚记录，避免列表残留一直处于未完成状态。 */
			if ($created) {
				daocall('vhostwebapp', 'remove', array($id, getRole('vhost')));
			}

			$this->exitJson(array('code' => 500, 'msg' => '节点未响应'));
		}

		$result_code = intval($result->getCode());

		if ($created && ($result_code < 200 || $result_code >= 300)) {
			daocall('vhostwebapp', 'remove', array($id, getRole('vhost')));
		}

		$ret = array(
			'code' => $result_code,
			'id' => intval($id),
			'phy_dir' => $phy_dir,
		);
		$install = $appinfo['install'];

		if ($install != '') {
			// 面板本身走 HTTPS 时不能给出 http:// 的安装入口：明文页面会让
			// 后续登录/表单提交降级，也容易被中间人替换。
			$url = (is_https() ? 'https://' : 'http://') . $domain;

			if ($dir === '' || $dir[0] !== '/') {
				$url .= '/';
			}

			$url .= $dir;
			$url .= $install;
			$ret['install'] = $url;
		}

		$this->exitJson($ret);
	}

	/**
	 * 取应用信息并补全可选字段。
	 *
	 * 远端应用商店的 XML 可能缺少 appdir/install/md5/url 中的任意节点，
	 * 调用方直接索引会触发 PHP 8 未定义下标告警；告警文本混进 JSON
	 * 响应还会让前端 JSON.parse 失败。这里统一补空串。
	 *
	 * @param string $appid
	 * @return array|false
	 */
	private function fetchAppInfo($appid)
	{
		$appinfo = apicall('webapp', 'getInfo', array($appid));

		if (!is_array($appinfo)) {
			return false;
		}

		return array_merge(array('appdir' => '', 'install' => '', 'md5' => '', 'url' => ''), $appinfo);
	}

	/**
	 * 统一以 JSON 输出并结束请求。
	 *
	 * 应用安装 / 下载 / 卸载状态轮询此前各自拼 `<result .../>`，前端再用
	 * responseXML 解析：属性转义漏一处就是把请求参数拼进标记，节点返回的
	 * 错误信息里只要出现未转义的尖括号，整段响应就不可解析。JSON 由
	 * json_encode 负责转义，前端直接读字段。
	 */
	private function exitJson(array $data)
	{
		header('Content-Type: application/json; charset=utf-8');
		exit(json_encode($data));
	}

	public function ajaxCheckAppinstall()
	{
		// 安装/卸载状态轮询（2-3s）：只读会话，先释放文件会话锁再等远端 WHM 返回。
		ep_session_release_lock();
		$node_name = apicall('vhost', 'getNode', array(getRole('vhost')));
		$whm = apicall('nodes', 'makeWhm', array($node_name));

		if (!$whm) {
			$this->exitJson(array('code' => 500));
		}

		$op = isset($_REQUEST['op']) && $_REQUEST['op'] === 'install' ? 'install' : 'uninstall';
		$phy_dir = ep_request_str('phy_dir', '', null, false);

		/* phy_dir 来自轮询请求并转交节点查询：限制长度/控制字符与 .. 穿越，
		 * 避免向节点传入畸形路径或构造异常 WHM 查询参数。 */
		if ($phy_dir === '' || strlen($phy_dir) > 4096 || path_has_traversal($phy_dir)
			|| preg_match('/[\x00-\x1F\x7F]/', $phy_dir)) {
			$this->exitJson(array('code' => 400, 'op' => $op));
		}

		$whmcall = new WhmCall('webapp.whm', $op == 'install' ? 'query_install' : 'query_uninstall');
		$whmcall->addParam('vh', getRole('vhost'));
		$whmcall->addParam('phy_dir', $phy_dir);
		$result = $whm->call($whmcall, 10);

		$this->exitJson(array(
			'code' => $result ? intval($result->getCode()) : 500,
			'op' => $op,
		));
	}

	public function ajaxCheckDownload()
	{
		$appid = ep_request_str('appid');
		$node_name = apicall('vhost', 'getNode', array(getRole('vhost')));
		$whm = apicall('nodes', 'makeWhm', array($node_name));

		if (!$whm) {
			$this->exitJson(array('code' => 500, 'appid' => $appid));
		}

		$key = getRole('vhost') . ':' . $appid;
		$download = isset($_SESSION['webapp_download'][$key]) && is_array($_SESSION['webapp_download'][$key])
			? $_SESSION['webapp_download'][$key] : null;

		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,80}$/D', $appid)
			|| !$download || !isset($download['session'], $download['node'])
			|| !hash_equals(strval($node_name), strval($download['node']))) {
			$this->exitJson(array('code' => 500, 'appid' => $appid));
		}

		/* 高并发：该接口在下载期间每 2 秒轮询一次，WHM 查询最长 10 秒。
		 * 先释放文件会话锁，避免慢响应期间阻塞同一浏览器其它标签页/请求；
		 * 仅在确认结束后短暂重开会话清理下载标记。 */
		ep_session_release_lock();

		$whmcall = new WhmCall('shell.whm', 'query');
		$whmcall->addParam('session', $download['session']);
		$result = $whm->call($whmcall, 10);
		$code = $result ? intval($result->getCode()) : 500;
		$ret = array('code' => $code, 'appid' => $appid);

		if ($code === 201) {
			// shell 会话没有原生 total/finished 字段，前端据此显示进行中状态。
			$ret['total'] = 0;
			$ret['finished'] = 0;
		}
		elseif ($code === 200) {
			if (function_exists('ep_session_start') && ep_session_start()) {
				if (isset($_SESSION['webapp_download'][$key])) {
					unset($_SESSION['webapp_download'][$key]);
				}
				session_write_close();
			}
		}

		$this->exitJson($ret);
	}

	public function installComplete()
	{
		$this->require_post();
		daocall('vhostwebapp', 'updateApp', array(intval(ep_request_str('id')), getRole('vhost')));
		return $this->index();
	}

	public function uninstallComplete()
	{
		$this->require_post();
		daocall('vhostwebapp', 'remove', array(intval(ep_request_str('id')), getRole('vhost')));
		return $this->index();
	}
}

?>