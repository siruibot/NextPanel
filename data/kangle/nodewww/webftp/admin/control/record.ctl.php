<?php
needRole('admin');
class RecordControl extends Control
{
	public function recordDel()
	{
		$this->require_post();
		// 删除解析记录会调用远端 DNS 平台 API（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$arr['id'] = intval(filterParam(isset($_REQUEST['id']) ? $_REQUEST['id'] : '', 'int'));
		$arr['domain'] = filterParam(isset($_REQUEST['domain']) ? $_REQUEST['domain'] : '', 'param');
		$arr['name'] = filterParam(isset($_REQUEST['name']) ? $_REQUEST['name'] : '', 'param');

		if (!$arr['name']) {
			$arr['name'] = '@';
		}

		if (!apicall('record', 'recordDel', array($arr))) {
			exit('删除失败');
		}

		exit('成功');
	}

	public function domainDig()
	{
		$name = filterParam(isset($_REQUEST['name']) ? $_REQUEST['name'] : '', 'param');
		$domain = filterParam(isset($_REQUEST['domain']) ? $_REQUEST['domain'] : '', 'param');
		$json['code'] = 404;

		// 原实现用拼接结果判断空值，'.' 永远为真；改为校验域名主体。
		if ($domain === '') {
			exit(json_encode($json));
		}

		// dig 需等待 DNS 查询返回，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$dig = apicall('bind', 'domainDig', array($name . '.' . $domain));

		if ($dig === false) {
			$json['code'] = 400;
			exit(json_encode($json));
		}

		$json['code'] = 200;
		$json['dig'] = $dig;
		exit(json_encode($json));
	}

	public function recordPageList()
	{
		$page = intval(filterParam(isset($_REQUEST['page']) ? $_REQUEST['page'] : '', 'int'));

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$count = 0;
		$where = null;
		$mode = filterParam(isset($_REQUEST['mode']) ? $_REQUEST['mode'] : '', 'word');
		$mode_value = isset($_REQUEST['mode_value']) ? $_REQUEST['mode_value'] : '';

		if ($mode) {
			switch ($mode) {
			case 'id':
				$where['id'] = intval(filterParam($mode_value, 'int'));
				break;

			case 'domain':
				$where['domain'] = filterParam($mode_value, 'param');
				break;

			case 'view':
				$where['view'] = filterParam($mode_value, 'param');
				break;

			default:
				break;
			}
		}

		// 参数名为 order（与模板分页链接一致）；历史拼写 roder 从未被任何页面提交。
		$order = filterParam(isset($_REQUEST['order']) ? $_REQUEST['order'] : '', 'word');
		$list = daocall('records', 'recordPageList', array($page, $page_count, &$count, $where, $order !== '' ? $order : null));
		/* DAO 失败可能返回 false，脏行直接下标会让模板告警；统一归一为空数组并剔除非数组行。 */
		$list = is_array($list) ? $list : array();
		$clean_list = array();

		foreach ($list as $row) {
			if (is_array($row)) {
				$clean_list[] = $row;
			}
		}

		$list = $clean_list;
		$total_page = (int)ceil($count / $page_count);

		if ($total_page < 1) {
			$total_page = 1;
		}

		if ($page > $total_page) {
			$page = $total_page;
		}

		$this->_tpl->assign('order', $order);

		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('list', $list);
		return $this->_tpl->fetch('record/pagelist.html');
	}
}

?>