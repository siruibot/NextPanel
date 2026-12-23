<?php
needRole('admin');
class VhostControl extends Control
{
	/**
	 * @param unknown_type $user
	 * @param unknown_type $call
	 * @return boolean
	 */
	private function getUser($user, $call)
	{
		$list = daocall('vhost', $call, array($user, 'row'));

		if ($list) {
			$product_info = apicall('product', 'getVhostProduct', array($list['product_id']));
			// 产品被删除后 getVhostProduct 返回 false，直接取 ['name'] 在 PHP 8 告警。
			$list['product_name'] = (is_array($product_info) && isset($product_info['name'])) ? $product_info['name'] : '';
			$list += [
				'space_pct'=>'', 'space_used'=>'', 'space_total'=>'',
				'flow_pct'=>'', 'flow_used'=>'', 'flow_total'=>'',
				'disk_pct'=>'', 'disk_used'=>'', 'disk_total'=>''
			];
			$this->_tpl->assign('row', $list);
			$list = daocall('vhostinfo', 'getDomain', array($list['name']));
			$this->_tpl->assign('list', $list);
			return true;
		}

		return false;
	}

	/**
	 * name 如果为域名,则为单个搜索,传入string $search_key
	 * 如果不是域名,则为like搜索.传入数组$search_key
	 */
	public function pageVhost()
	{
		$search_key = null;

		$name = ep_request_str('name');

		if ($name !== '') {
			// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。

			if (strchr($name, '.')) {
				$domain = daocall('vhostinfo', 'findDomain', array($name));

				if ($domain) {
					$search_key = $domain['vhost'];
				}
			}
			else {
				$search_key['name'] = $name;
			}
		}

		$page = intval(ep_request_str('page'));

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = daocall('setting', 'get', array('page_count'));
		/* 设置项是自由文本，可能被改成非数字：直接参与 ceil($count / $page_count)
		 * 在 PHP 8 会抛「Unsupported operand types: int / string」或
		 * DivisionByZeroError，站点列表整页 500。统一收敛为正整数。 */
		$page_count = intval($page_count);

		if ($page_count <= 0) {
			$page_count = 15;
		}
		$count = 0;
		$list = daocall('vhost', 'pageVhost', array($search_key, $page, $page_count, &$count));
		// 数据库异常时 pageVhost 返回 false，原实现 count(false) 在 PHP 8 抛 TypeError，
		// 站点列表整页 500；降级为空列表仍能渲染框架与分页信息。
		$list = is_array($list) ? $list : array();
		@load_conf('pub:vhostproduct');
		$i = 0;

		while ($i < count($list)) {
			/* 脏行/缺 product_id 或产品配置非数组时不再触发未定义下标告警。 */
			if (!is_array($list[$i])) {
				$list[$i] = array('product_name' => '');
				++$i;
				continue;
			}
			$pid = (isset($list[$i]['product_id']) && is_scalar($list[$i]['product_id']))
				? strval($list[$i]['product_id']) : '';
			$list[$i]['product_name'] = ($pid !== '' && isset($GLOBALS['vhostproduct_cfg'][$pid]['name'])
				&& is_scalar($GLOBALS['vhostproduct_cfg'][$pid]['name']))
				? strval($GLOBALS['vhostproduct_cfg'][$pid]['name']) : '';
			++$i;
		}

		/* count 为 0 时 ceil(...) 得 0，原逻辑会把 page 回写成 0（分页显示
		 * 0/0 且下一次请求又被夹回 1）；总页数至少为 1，越界页夹到末页。 */
		$total_page = max(1, (int) ceil($count / $page_count));

		if ($page > $total_page) {
			$page = $total_page;
		}

		$products = daocall('product', 'getProducts');
		$counts = is_array($products) ? count($products) : 0;
		$this->_tpl->assign('count', $count);

		if (is_array($products)) {
			foreach ($products as $product) {
				if (is_array($product) && isset($product['id']) && is_scalar($product['id'])) {
					$p[strval($product['id'])] = $product;
				}
			}
		}

		$p[0] = array('product_name' => '自由类型');
		$this->_tpl->assign('product', $p);
		$this->_tpl->assign('username', getRole('user'));
		$this->_tpl->assign('name', $name);
		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('list', $list);
		$this->_tpl->display('vhostproduct/listVhost.html');
	}

	/**
	 * 保存「每页显示行数」
	 *
	 * 页面上的下拉框一直调用 set_pagecount()，但该函数与后端动作都不存在，
	 * 选择后既不落库也不刷新，属于死控件。这里补上写入动作：pageVhost()
	 * 读取的正是 setting 表的 page_count。值统一钳制到 5-100，避免被构造成
	 * 0 或极大值导致分页计算异常 / 一次查询整表。
	 */
	public function setPageCount()
	{
		$this->require_post();
		$page_count = intval(ep_request_str('pagecount'));

		if ($page_count < 5) {
			$page_count = 5;
		}

		if ($page_count > 100) {
			$page_count = 100;
		}

		daocall('setting', 'add', array('page_count', $page_count));
		exit('成功');
	}

	/**
	 * 查找虚拟主机（管理员按 FTP 用户名 / #uid / 域名检索）
	 *
	 * 上游只保留了视图与调用点，方法体缺失：SSO 免密登录后跳转到这里会白屏，
	 * randDbPassword 成功后调用它直接触发 fatal。此处按模板字段补齐。
	 */
	public function showVhost()
	{
		$user = ep_request_str('user');
		$name = ep_request_str('name');

		// SSO 回跳与 randDbPassword 只带 name；搜索框提交 user。
		if ($user === '') {
			$user = $name;
		}

		$user = ep_strip_html_chars($user);
		/* showVhost.html 无条件渲染 {{if $msg}} 与 {{if $row}}；命中站点时
		 * 才由 getUser() 赋值 row，失败分支才赋值 msg，另一项仍会告警。 */
		$this->assign('msg', '');
		$this->assign('row', array());

		$this->assign('user', $user);
		$this->assign('server_ip', ep_server_ip_for_display());

		if ($user === '') {
			$this->assign('msg', '请输入 FTP 用户名、#uid 或域名');
		}
		elseif (substr($user, 0, 1) === '#') {
			if (!$this->getUser(substr($user, 1), 'listVhostByUid')) {
				$this->assign('msg', '没有找到该 uid 对应的站点');
			}
		}
		elseif (strchr($user, '.')) {
			$domain = daocall('vhostinfo', 'findDomain', array($user));

			if (!$domain || !$this->getUser($domain['vhost'], 'listVhostByName')) {
				$this->assign('msg', '没有找到该域名对应的站点');
			}
		}
		elseif (!$this->getUser($user, 'listVhostByName')) {
			$this->assign('msg', '没有找到该站点');
		}

		return $this->fetch('vhostproduct/showVhost.html');
	}

	/**
	 * 删除无用域名
	 */
	public function delExpireDomain()
	{
		$this->require_post();
		$vhosts = daocall('vhostinfo', 'selectExpireDomain', array('vhost', 'name'));

		$deleted = 0;
		$failed = 0;

		if (is_array($vhosts)) {
			foreach ($vhosts as $vhost) {
				echo '正在删除' . $vhost['vhost'] . '域名信息 <br>';

				// 过期域名清理失败时不能仍然只输出「删除完成」，否则运维会以为
				// 已经清理干净。
				if (daocall('vhostinfo', 'delAllInfo', array($vhost['vhost']))) {
					++$deleted;
				}
				else {
					++$failed;
				}
			}
		}

		if ($failed > 0) {
			exit('删除完成：成功 ' . $deleted . ' 个，失败 ' . $failed . ' 个');
		}

		exit('删除完成');
	}

	/**
	 * 删除主机
	 */
	public function del()
	{
		$this->require_post();
		// 删除站点需清理数据并重载引擎（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$vhost = ep_request_str('name');
		$json['code'] = 400;

		if (@apicall('vhost', 'del', array('localhost', $vhost))) {
			$json['code'] = 200;

			// 站点确实删除后再清理 CDN 同步配置：原实现先删 CDN 配置，
			// 若 vhost 删除失败，辅节点会先丢掉该站点而本地站点仍在。
			if (!apicall('cdn', 'delCdnAccessFile', array($vhost))) {
				trigger_error('删除 CDN 同步配置失败: ' . $vhost);
			}
		}
		else {
			if (isset($GLOBALS['last_error']) && $GLOBALS['last_error']) {
				$json['msg'] = $GLOBALS['last_error'];
			}
		}

		exit(json_encode($json));
	}

	/**
	 * 暂停主机或开通
	 */
	public function setStatus()
	{
		$this->require_post();
		// 暂停/开通站点需同步配置并重载引擎（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$vhost = ep_request_str('name');
		$json['code'] = 400;

		if (!$vhost) {
			$json['msg'] = '参数name不能为空';
			exit(json_encode($json));
		}

		$node = daocall('vhost', 'getNode', array($vhost));

		if (!$node) {
			$json['msg'] = '获取节点信息失败';
			exit(json_encode($json));
		}

		if (apicall('vhost', 'changeStatus', array($node, $vhost, intval(ep_request_str('status'))))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	/**
	 * 重建虚拟主机
	 */
	public function resync()
	{
		$this->require_post();
		// 重建虚拟主机需等待远端/引擎重载返回（慢动作），只读会话：先释放会话锁。
		ep_session_release_lock();
		$vhost = ep_request_str('name');
		$json['code'] = 400;

		if (!$vhost) {
			$json['msg'] = '参数name不能为空';
			exit(json_encode($json));
		}

		if (apicall('vhost', 'resync', array($vhost))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	/**
	 * 重设密码
	 */
	public function randPassword()
	{
		$this->require_post();
		// 改密会同步节点并重载引擎（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$vhost = ep_request_str('name');
		$passwd = getRandPasswd();
		$node = daocall('vhost', 'getVhost', array($vhost));
		// getVhost 失败返回 false，对 false 写下标在 PHP 8.1 报
		// 「Automatic conversion of false to array」弃用；这里只需要节点名。
		$node = is_array($node) ? $node : array();
		$node['node'] = 'localhost';

		if (apicall('vhost', 'changePassword', array($node['node'], $vhost, $passwd))) {
			exit('成功,新密码: ' . $passwd);
			return NULL;
		}

		exit('重设密码出错');
	}

	/**
	 * 重设数据库密码
	 */
	public function randDbPassword()
	{
		$this->require_post();
		// 修改 MySQL 密码需等待数据库返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$vhost = ep_request_str('name');
		$node = daocall('vhost', 'getVhost', array(
	$vhost,
	array('db_quota', 'uid', 'db_name', 'db_type')
	));
		// 与 randPassword() 同款：getVhost 失败返回 false，避免 false→array 弃用。
		$node = is_array($node) ? $node : array();
		$node['node'] = 'localhost';
		/* 原条件 `!$node && $node['db_quota'] == 0` 恒不成立（数组为真短路后取
		 * 到 db_quota；false 短路后却又去读 false 的下标），结果 getVhost 失败
		 * 被误报成「没有数据库」，而真无库的站点却走进了重置分支。应为「查询
		 * 失败 或 无数据库配额」。 */
		if (!isset($node['db_quota']) || intval($node['db_quota']) == 0) {
			$msg = '重设数据库密码出错，该产品没有数据库。';
		}
		else {
			$passwd = getRandPasswd();
			$db_type = isset($node['db_type']) && $node['db_type'] ? $node['db_type'] : 'mysql';
			$db = apicall('nodes', 'makeDbProduct', array($node['node'], $db_type));
			/* 必须用 db_name：uid 是站点系统用户 ID，拿它当库账号会执行
			 * ALTER USER '<数字>'@'%' 而失败（或误改同名账号），重设永远不成功。 */
			$db_name = isset($node['db_name']) ? strval($node['db_name']) : '';
			if ($db && $db_name !== '' && $db->password($db_name, $passwd)) {
				$msg = '新数据库密码是: ' . $passwd;
			}
			else {
				$msg = '重设数据库密码出错，请联系管理员。';
			}
		}

		$this->_tpl->assign('msg', $msg);
		return $this->showVhost();
	}

	/**
	 * 模拟登陆
	 */
	public function impLogin()
	{
		// 模拟登录会写入站点角色，必须走 POST + 中央 CSRF 校验，不能由跨站 GET 触发。
		$this->require_post();
		$name = ep_request_str('name');

		if ($name === '') {
			exit('参数错误');
		}

		registerRole('vhost', $name);
		header('Location: /vhost/');
		exit();
	}
}

?>