<?php
needRole('admin');
class ViewsControl extends Control
{
	public function viewsAddFrom()
	{
		return $this->_tpl->fetch('views/from.html');
	}

	// 处理「增加 DNS 线路」表单：views 表的 id 为 UNIQUE NOT NULL 且非自增，
	// 手工新增需自行分配一个未占用的 id，否则 SQLite 会因 NOT NULL 拒绝写入。
	public function viewsAdd()
	{
		$this->require_post();
		$name = ep_request_str('name');
		$desc = ep_request_str('desc');
		$key = ep_request_str('key');

		if (!ep_dns_view_name_valid($name)) {
			exit('线路名称只能包含字母、数字或下划线');
		}

		// key 会写进 named.conf 的 secret 字符串；只接受标准 Base64，
		// 同时避免数组参数在 PHP 8 的 trim() 中触发 TypeError。
		if (!ep_dns_view_key_valid($key)) {
			exit('key 必须是 16-512 位 Base64 字符');
		}

		/* 高并发/可靠性：主键由数据库在单条 INSERT ... SELECT 内原子分配。
		 * 原实现先全表算 MAX(id)+1 再 INSERT OR REPLACE，并发添加同一 id 时
		 * 后提交者会静默覆盖前者已保存的线路。 */
		if (!daocall('views', 'viewsAddNext', array(array('name' => $name, 'desc' => $desc, 'key' => $key)))) {
			exit('添加失败');
		}

		exit('成功');
	}

	public function getViewVersion()
	{
		$json = apicall('dnssync', 'getVersion', array());
		exit(json_encode($json));
	}

	public function viewsSync()
	{
		$this->require_post();
		// 线路同步会重写 BIND 配置并重建解析，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$step = intval(ep_request_str('step'));
		$bind_dir = apicall('bind', 'getBindDir', array());
		// 取不到安装目录时 false 会被拼成相对路径 'sbin/named'，检测结果不可信；
		// 非标量返回值同样回落空串，避免 strval(array) 告警。
		$bind_dir = is_scalar($bind_dir) ? strval($bind_dir) : '';

		if ($bind_dir === '' || !file_exists($bind_dir . 'sbin/named')) {
			exit('请先安装bind');
		}

		$server = daocall('servers', 'serverGet', array());
		// DAO 失败返回 false，count(false) 在 PHP 8 抛 TypeError，同步入口直接 500。
		$server = is_array($server) ? $server : array();

		if (count($server) <= 0) {
			exit('未添加DNS服务器');
		}

		switch ($step) {
		case 1:
			if (@!apicall('dnssync', 'syncViewAndIp', array())) {
				exit('失败');
			}

			break;

		case 2:
			if (@!apicall('bind', 'bindInit', array(false))) {
				exit('失败');
			}

			break;

		case 3:
			if (@!apicall('dnssync', 'syncAllInit', array())) {
				exit('失败');
			}

			break;

		default:
			/* 非法 step 不再默认返回成功：原实现会让同步向导误以为该步完成。 */
			exit('参数错误');
		}

		exit('成功');
	}

	public function viewsPageList()
	{
		$page = intval(filterParam(isset($_REQUEST['page']) ? $_REQUEST['page'] : '', 'int'));

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$count = 0;
		$list = daocall('views', 'viewsPageList', array($page, $page_count, &$count));
		$list = is_array($list) ? $list : array();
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
		return $this->_tpl->fetch('views/pagelist.html');
	}
}

?>