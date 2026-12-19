<?php
needRole('admin');
class ServersControl extends Control
{
	public function serverAdd()
	{
		$this->require_post();
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$arr['server'] = ep_request_str('server');
		$arr['master'] = intval(ep_request_str('master'));
		$arr['ns'] = ep_request_str('ns');
		if ($arr['server'] == '' || $arr['ns'] == '') {
			exit('名称,ns/不能为空');
		}
		// 服务器名称会进入管理页弹层与 AJAX 参数：拒绝 HTML/脚本元字符与过长输入，
		// 前端弹层另有 ep_esc_html 转义兜底，防存储型 XSS。
		if (strlen($arr['server']) > 64 || preg_match('/[\x00-\x1F\x7F<>"\'&\\\\]/', $arr['server'])) {
			exit('服务器名称不合法');
		}

		if (substr($arr['ns'], 0 - 1) != '.') {
			exit('NS最后请加上.,如ns.kanglesoft.com.');
		}

		// ns 会原样写入每个 zone 的 NS 记录：换行可追加任意记录。
		if (!ep_dns_hostname_valid($arr['ns'])) {
			exit('NS 格式不合法');
		}

		if (!daocall('servers', 'serverAdd', array($arr))) {
			exit('添加失败');
		}

		exit('成功');
	}

	public function dig()
	{
		// dig 需等待 DNS 查询返回，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$ret = apicall('bind', 'domainDig', array(ep_request_str('domain'), ep_request_str('node'), ep_request_str('view')));
		$this->assign('dig', $ret);
		return $this->tools();
	}

	public function tools()
	{
		/* 这些值会回显到 form action / input value 的 HTML 属性里，先剥离
		   引号、尖括号、反斜杠与控制字符，避免反射型 XSS 与属性注入。 */
		$server = ep_strip_html_chars(isset($_REQUEST['server']) ? $_REQUEST['server'] : '');
		$domain = ep_strip_html_chars(isset($_REQUEST['domain']) ? $_REQUEST['domain'] : '');
		$view = ep_strip_html_chars(isset($_REQUEST['view']) ? $_REQUEST['view'] : '');
		$node = ep_strip_html_chars(isset($_REQUEST['node']) ? $_REQUEST['node'] : '');

		$this->assign('server', $server);
		$this->assign('domain', $domain);
		$views = daocall('views', 'viewsList', array());
		// DAO 失败返回 false，模板 foreach(false) 在 PHP 8 告警且下拉为空。
		$views = is_array($views) ? $views : array();
		$slaves = daocall('slaves', 'slavesGet', array(
	array('server' => $server)
	));
		$nodes = array('localhost');
		// DAO 失败返回 false，foreach(false) 在 PHP 8 触发告警且节点下拉缺失。
		$slaves = is_array($slaves) ? $slaves : array();

		foreach ($slaves as $slave) {
			// 脏行（非数组/缺 slave 键/非标量）跳过，否则写入节点下拉会告警。
			if (is_array($slave) && isset($slave['slave']) && is_scalar($slave['slave'])) {
				$nodes[] = strval($slave['slave']);
			}
		}

		$this->assign('nodes', $nodes);
		$this->assign('views', $views);
		$this->assign('view', $view);
		$this->assign('node', $node);
		return $this->fetch('servers/tools.html');
	}

	public function getServers()
	{
		$servers = daocall('servers', 'serverGet', array());
		// DAO 失败返回 false：count(false) 在 PHP 8 抛 TypeError，DNS 工具页 JS 拿不到数据。
		$servers = is_array($servers) ? $servers : array();
		$count = count($servers);
		$info['count'] = $count;
		$info['servers'] = $servers;
		$info = json_encode($info);
		exit($info);
	}

	public function serverUpdate()
	{
		$this->require_post();
		// 更新 NS 后需重写 zone/reload BIND（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$arr['ns'] = ep_request_str('ns');
		$oldserver = ep_request_str('oldserver');

		$newserver = ep_request_str('newserver');

		if ($newserver !== '') {
			if (strlen($newserver) > 64 || preg_match('/[\x00-\x1F\x7F<>"\'&\\\\]/', $newserver)) {
				exit('服务器名称不合法');
			}
			$arr['server'] = $newserver;
		}

		if (!$arr['ns']) {
			exit('ns不能为空');
		}

		if (!ep_dns_hostname_valid($arr['ns'])) {
			exit('NS 格式不合法');
		}

		if (!$oldserver) {
			exit('服务器名称不能为空');
		}

		if (apicall('server', 'serverUpdate', array($oldserver, $arr))) {
			exit('成功');
		}

		exit('修改失败');
	}

	public function serverPageList()
	{
		$page = intval(filterParam(isset($_REQUEST['page']) ? $_REQUEST['page'] : '', 'int'));

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$count = 0;
		$list = daocall('servers', 'serverPageList', array($page, $page_count, &$count));
		$slaves = daocall('slaves', 'slavesGet', array());

		// 空结果集时 select() 可能返回 false：直接 foreach / count 会触发 PHP 8 告警。
		$list = is_array($list) ? $list : array();
		$slaves = is_array($slaves) ? $slaves : array();

		/* 模板对每行执行 count($row.slaves)；没有辅服务器时该键不存在，
		 * PHP 8 会抛 TypeError 让服务器列表页 500。先剔除非数组脏行并统一补空数组。 */
		$clean_list = array();

		foreach ($list as $li) {
			if (!is_array($li) || !isset($li['server']) || !is_scalar($li['server'])) {
				continue;
			}

			if (!isset($li['ns']) || !is_scalar($li['ns'])) {
				$li['ns'] = '';
			}

			$li['slaves'] = array();
			$clean_list[] = $li;
		}

		$list = $clean_list;

		if (!empty($slaves)) {
			foreach ($list as $k => $li) {
				$server_key = isset($li['server']) && is_scalar($li['server']) ? strval($li['server']) : '';

				if ($server_key === '') {
					continue;
				}

				foreach ($slaves as $sl) {
					if (is_array($sl) && isset($sl['server'], $sl['slave']) && is_scalar($sl['server']) && is_scalar($sl['slave'])
						&& $server_key === strval($sl['server'])) {
						$list[$k]['slaves'][] = $sl;
					}
				}
			}
		}

		$total_page = (int)ceil($count / $page_count);

		if ($total_page < 1) {
			$total_page = 1;
		}

		if ($page > $total_page) {
			$page = $total_page;
		}

		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('list', $list);
		return $this->_tpl->fetch('servers/pagelist.html');
	}

	public function serverDel()
	{
		$this->require_post();
		// 删除服务器需清理配置/reload BIND（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$server = ep_request_str('server');

		if ($server == '') {
			exit('error');
		}

		if (!apicall('server', 'serverDel', array($server))) {
			exit('删除失败');
		}

		exit('成功');
	}
}

?>