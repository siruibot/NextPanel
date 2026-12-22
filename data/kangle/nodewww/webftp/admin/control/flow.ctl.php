<?php
needRole('admin');
load_lib('pub:flow');
class FlowControl extends control
{
	public function flowSort()
	{
		// 流量排行读取 SQLite 流量库，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$flowobj = new flow('global.db');

		if (!is_object($flowobj)) {
			trigger_error('没有这个库文件');
			return false;
		}

		$time = date('YmdH', time());
		$t_type = filterParam(isset($_REQUEST['t']) ? $_REQUEST['t'] : '', 'word');

		switch ($t_type) {
		case 'day':
			$t = substr($time, 0, 8);
			$table = 'flow_day';
			$data = '当天';
			break;

		case 'month':
			$t = substr($time, 0, 6);
			$table = 'flow_month';
			$data = '当月';
			break;

		default:
			$t_type = 'day';
			$t = substr($time, 0, 8);
			$table = 'flow_day';
			$data = '当天';
			break;
		}

		$page = max(1, intval(ep_request_str('page')));
		$count = intval(filterParam(isset($_REQUEST['count']) ? $_REQUEST['count'] : '', 'int'));

		if ($count < 1) {
			$count = 25;
		}

		/* 单页条数上限，防止 count=100000 一次拉全表拖垮 PHP 内存与 SQLite。 */
		if ($count > 500) {
			$count = 500;
		}

		/* 分页优先走 countAll + 带 offset 的 getAll；旧版 Flow 桩类只有三参
		 * getAll 时降级为原三参调用，保持向后兼容。 */
		$total = 0;
		$total_page = 1;

		if (method_exists($flowobj, 'countAll')) {
			$total = intval($flowobj->countAll($table, intval($t)));
			$total_page = (int) ceil($total / $count);
			$total_page = $total_page < 1 ? 1 : $total_page;
		}

		if ($total_page > 1 && $page > $total_page) {
			$page = $total_page;
		}

		if ($total_page > 1) {
			$flows = $flowobj->getAll($table, intval($t), $count, ($page - 1) * $count);
		}
		else {
			$flows = $flowobj->getAll($table, intval($t), $count);
		}

		if (!is_array($flows)) {
			$flows = array();
		}

		/* 流量库历史脏行（非数组/缺 t）直接跳过，避免模板逐行下标访问告警。 */
		$clean_flows = array();

		foreach ($flows as $flow) {
			if (is_array($flow)) {
				$clean_flows[] = $flow;
			}
		}

		$flows = $clean_flows;
		$date_val = (isset($flows[0]['t']) && is_scalar($flows[0]['t'])) ? strval($flows[0]['t']) : '';

		$this->_tpl->assign('data', $data);
		$this->_tpl->assign('t', $t_type);
		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('total', $total);
		$this->_tpl->assign('flows', $flows);
		$this->_tpl->assign('date', $date_val);
		return $this->_tpl->display('flow/sort.html');
	}
}

?>