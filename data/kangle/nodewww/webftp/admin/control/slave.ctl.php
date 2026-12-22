<?php
needRole('admin');
class SlaveControl extends Control
{
	public function checkSlave()
	{
		// 远端 DNS 连通测试含网络等待，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$arr['slave'] = ep_request_str('slave');
		$arr['server'] = ep_request_str('server');
		$slave = daocall('slaves', 'slavesGet', array($arr));
		$json['code'] = 400;

		if (!is_array($slave) || !$slave) {
			$json['msg'] = '该节点不存在';
			exit(json_encode($json));
		}

		/* 主机取库中已登记的 $slave['slave']，而非请求串 $arr['slave']：
		 * 原实现把请求参数直接拼进 WHM URL，选中节点后仍可传任意 host
		 * 让面板向任意地址发带 skey 的请求（SSRF/凭据外泄）。 */
		$node['host'] = isset($slave['slave']) && is_scalar($slave['slave']) ? trim(strval($slave['slave'])) : '';
		$node['skey'] = isset($slave['skey']) && is_scalar($slave['skey']) ? strval($slave['skey']) : '';

		/* 历史 DAO 行可能只有 skey 没有 slave 列（早期版本由节点表回填 host），
		 * 此处沿用原语义：缺省 host 时以请求串 $arr['slave'] 作为主机（已过下述白名单校验，
		 * 且 daocall 已按 server+slave 精确命中记录，不存在任意主机注入）。 */
		if ($arr['slave'] !== '' && $node['host'] === '') {
			$node['host'] = trim($arr['slave']);
		}
		if (!$node['host'] || !$node['skey']) {
			$json['msg'] = '主节和安全码不能为空';
			exit(json_encode($json));
		}

		/* 库中历史数据也需过一遍主机白名单：节点同步走 HTTP(S) WHM，主机
		 * 含路径/空白/元数据地址时直接拒绝，不进入 test_dns。 */
		$bare_host = trim($node['host'], '[]');

		if (!preg_match('/^[A-Za-z0-9._:-]+$/', $bare_host)
			|| strpos($bare_host, '..') !== false
			|| (function_exists('ep_is_admin_http_url') && !ep_is_admin_http_url('http://' . $bare_host . '/'))) {
			$json['msg'] = '主节点地址不合法';
			exit(json_encode($json));
		}

		/* test_dns 返回 WhmResult|false|null：原实现仅判真值后直接调用
		 * getCode()，若上游返回非对象会致命 500；false/null 时又只回
		 * code=400 而无 msg，排障困难。 */
		$check_result = apicall('dnssync', 'test_dns', array($node));

		if (is_object($check_result) && method_exists($check_result, 'getCode')) {
			$json['code'] = intval($check_result->getCode());
			$json['msg'] = method_exists($check_result, 'get') ? (string) $check_result->get('error') : '';
		}
		else {
			$json['msg'] = '主节点连通性检测失败';
		}

		exit(json_encode($json));
	}

	public function checkSlaveBatch()
	{
		$this->require_post();
		// 批量状态检测含网络等待，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$server = ep_request_str('server');
		$json = array('code' => 400, 'items' => array());
		$arr['server'] = $server;
		$rows = $server === '' ? array() : daocall('slaves', 'slavesGet', array($arr));

		if (!is_array($rows)) {
			$rows = array();
		}

		// 单次请求内串行检测并限制数量，避免前端每行一个 AJAX 造成 N+1 请求。
		$rows = array_slice($rows, 0, 50);

		foreach ($rows as $slave) {
			if (!is_array($slave) || !isset($slave['slave']) || !is_scalar($slave['slave'])) {
				continue;
			}

			$name = strval($slave['slave']);
			$item = array('slave' => $name, 'code' => 400, 'msg' => '');
			$node = array(
				'host' => isset($slave['slave']) && is_scalar($slave['slave']) ? trim(strval($slave['slave'])) : '',
				'skey' => isset($slave['skey']) && is_scalar($slave['skey']) ? strval($slave['skey']) : '',
			);

			if (!$node['host'] || !$node['skey']) {
				$item['msg'] = '主节和安全码不能为空';
				$json['items'][] = $item;
				continue;
			}

			$bare_host = trim($node['host'], '[]');

			if (!preg_match('/^[A-Za-z0-9._:-]+$/', $bare_host)
				|| strpos($bare_host, '..') !== false
				|| (function_exists('ep_is_admin_http_url') && !ep_is_admin_http_url('http://' . $bare_host . '/'))) {
				$item['msg'] = '主节点地址不合法';
				$json['items'][] = $item;
				continue;
			}

			$check_result = apicall('dnssync', 'test_dns', array($node));

			if (is_object($check_result) && method_exists($check_result, 'getCode')) {
				$item['code'] = intval($check_result->getCode());
				$item['msg'] = method_exists($check_result, 'get') ? (string) $check_result->get('error') : '';
			}
			else {
				$item['msg'] = '主节点连通性检测失败';
			}

			$json['items'][] = $item;
		}

		$json['code'] = 200;
		exit(json_encode($json));
	}

	public function slaveGetAll()
	{
		$slaves = daocall('slaves', 'slavesGet', array());

		// 查询失败时 DAO 可能返回 false：原实现 count(false) 在 PHP 8 抛 TypeError，
		// 联动下拉直接 500。降级为空列表并保持统一 JSON 结构。
		if (!is_array($slaves)) {
			$slaves = array();
		}

		/* 脏行先过滤/归一：非数组或缺列行直接下标会告警，且响应仍只按白名单
		 * 输出 server/slave，不得携带 DAO 行里的 skey。 */
		$clean = array();

		foreach ($slaves as $slave) {
			if (is_array($slave) && isset($slave['server'], $slave['slave'])
				&& is_scalar($slave['server']) && is_scalar($slave['slave'])) {
				$clean[] = array('server' => strval($slave['server']), 'slave' => strval($slave['slave']));
			}
		}

		$json['count'] = count($clean);
		/* 页面只按 server/slave 发起状态检查，响应不得携带 DAO 行里的 skey。 */
		$json['slaves'] = array_map(function ($slave) {
			return array('server' => $slave['server'], 'slave' => $slave['slave']);
		}, $clean);
		exit(json_encode($json));
	}

	public function slaveAdd()
	{
		$this->require_post();
		$arr['server'] = ep_request_str('server');
		$arr['slave'] = ep_request_str('slave');
		$arr['ns'] = ep_request_str('ns');
		$arr['skey'] = ep_request_str('skey');
		if ($arr['server'] == '' || $arr['slave'] == '' || $arr['ns'] == '' || $arr['skey'] == '') {
			exit('参数错误');
		}

		if (substr($arr['ns'], 0 - 1) != '.') {
			exit('域名服务器最后需要加上.(点),如ns.kanglesoft.com.');
		}

		// ns 进 zone，slave 进 named.conf 的 server 指令，两者都必须拒绝
		// 换行/分号等可改写语法的字符。
		if (!ep_dns_hostname_valid($arr['ns']) || !ep_dns_address_valid($arr['slave'])) {
			exit('NS 或从服务器地址格式不合法');
		}

		if (!daocall('slaves', 'slaveAdd', array($arr))) {
			exit('添加失败');
		}

		exit('成功');
	}

	public function slavePageList()
	{
		$page = intval(filterParam(isset($_REQUEST['page']) ? $_REQUEST['page'] : '', 'int'));

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$count = 0;
		$server = ep_strip_html_chars(filterParam(isset($_REQUEST['server']) ? $_REQUEST['server'] : '', 'param'));

		if ($server === '') {
			exit('请先添加主服务器');
		}

		$where_arr['server'] = $server;
		$list = daocall('slaves', 'slavePageList', array($page, $page_count, &$count, $where_arr));
		$list = is_array($list) ? $list : array();
		/* 脏行/缺列行直接跳过并归一字段，避免模板直接读取 row.server/slave/ns 时
		 * 产生 PHP 8 未定义下标告警。 */
		$clean_list = array();

		foreach ($list as $row) {
			if (!is_array($row) || !isset($row['server'], $row['slave'])
				|| !is_scalar($row['server']) || !is_scalar($row['slave'])) {
				continue;
			}

			$row['ns'] = isset($row['ns']) && is_scalar($row['ns']) ? strval($row['ns']) : '';
			$row['skey'] = isset($row['skey']) && is_scalar($row['skey']) ? strval($row['skey']) : '';
			$clean_list[] = $row;
		}

		$list = $clean_list;
		$total_page = (int)ceil($count / $page_count);

		if ($total_page < 1) {
			$total_page = 1;
		}

		if ($page > $total_page) {
			$page = $total_page;
		}

		$this->_tpl->assign('server', $server);
		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('list', $list);
		return $this->_tpl->fetch('slave/pagelist.html');
	}

	public function slaveDel()
	{
		$this->require_post();
		$server = ep_request_str('server');
		$slave = ep_request_str('slave');
		if ($server == '' || $slave == '') {
			exit('值不能为空');
		}

		if (!daocall('slaves', 'slaveDel', array($server, $slave))) {
			exit('删除失败');
		}

		exit('成功');
	}

	public function slaveUpdate()
	{
		$this->require_post();
		// 更新从服务器可能重建 BIND 配置并 reload（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$arr['server'] = ep_request_str('server');
		$arr['slave'] = ep_request_str('slave');
		$arr['ns'] = ep_request_str('ns');
		$arr['skey'] = ep_request_str('skey');
		$oldslave = ep_request_str('oldslave');

		if (!$oldslave) {
			exit('参数错误');
		}

		/* 编辑时 skey 留空表示不修改，由 SlaveAPI 从旧记录回填并拒绝空密钥。 */
		if ($arr['server'] == '' || $arr['slave'] == '' || $arr['ns'] == '') {
			exit('参数错误');
		}

		if (substr($arr['ns'], 0 - 1) != '.') {
			exit('域名服务器最后需要加上.(点),如ns.kanglesoft.com.');
		}

		if (!ep_dns_hostname_valid($arr['ns']) || !ep_dns_address_valid($arr['slave'])) {
			exit('NS 或从服务器地址格式不合法');
		}

		if (apicall('slave', 'slaveUpdate', array($arr['server'], $oldslave, $arr))) {
			exit('成功');
		}

		exit('修改失败');
	}

	/**
	 * ajax
	 * Enter description here ...
	 */
	public function slaveGet()
	{
		$arr['server'] = ep_request_str('server');

		if (!$arr['server']) {
			exit('请输入服务器名称');
		}

		$slaves = daocall('slaves', 'slavesGet', array($arr));
		// DAO 失败返回 false，count(false) 在 PHP 8 抛 TypeError。
		$json['count'] = is_array($slaves) ? count($slaves) : 0;
		exit(json_encode($json));
	}
}

?>