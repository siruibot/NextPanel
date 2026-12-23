<?php
needRole('admin');

/**
 * certdeploy.ctl.php —— 证书分发（续签 → CDN 辅节点）管理界面
 *
 * 页面：
 *   pageList  任务列表（状态过滤 + 分页 + 状态计数）
 *   log       单任务执行日志
 * 动作（POST，csrf.js 自动带 token；强制清单由集成步加 4 行）：
 *   create        手动新建分发任务
 *   retry         立即重试（跳过退避，就地推送并返回结果）
 *   del           删除任务及日志
 *   installCron   重装 ep_certtask 计划任务（镜像重建后 cron.d 丢失时用）
 *   runNow        手动跑一轮 runOnce
 * JSON：
 *   pageListJson  验收/前端轮询用（curl ?c=certdeploy&a=pageList 为 HTML，
 *                 pageListJson 为同一数据的 JSON 形态）
 */
class CertdeployControl extends control
{
	/**
	 * 任务列表页
	 */
	public function pageList()
	{
		$status = isset($_REQUEST['status']) ? filterParam($_REQUEST['status'], 'word') : '';
		$valid = array('', 'pending', 'running', 'failed', 'success', 'abandoned');

		if (!in_array($status, $valid, true)) {
			$status = '';
		}

		$page = intval(ep_request_str('page'));

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$defaults = array('total' => 0, 'list' => null, 'counts' => null);
		$ret = $this->normalizeResult(apicall('certtask', 'listTasks', array($status, $page, $page_count)), $defaults);
		$count = intval($ret['total']);
		$total_page = ceil($count / $page_count);

		if ($total_page < 1) {
			$total_page = 1;
		}

		if ($page > $total_page) {
			$page = $total_page;
			$ret = $this->normalizeResult(apicall('certtask', 'listTasks', array($status, $page, $page_count)), $defaults);
		}

		if ((isset($ret['success']) && !$ret['success']) || !is_array($ret['counts']) || !is_array($ret['list'])) {
			$this->_tpl->assign('msg', '证书分发任务读取失败，请稍后重试。');
			return $this->_tpl->fetch('msg.html');
		}
		$ret['counts'] += array_fill_keys(array_slice($valid, 1), 0);

		// 新建表单的候选项：持证站点 × 辅节点（只查 name 列，避免加载整张 vhost 表）
		$vhosts = daocall('vhost', 'listCertVhostNames', array());

		if (!is_array($vhosts)) {
			$vhosts = array();
		}

		$nodes = daocall('manynode', 'get', array());
		$nodeNames = array();

		if (is_array($nodes)) {
			foreach ($nodes as $n) {
				// 脏节点行跳过：缺 name/非标量会让下拉框构建产生告警。
				if (is_array($n) && isset($n['name']) && is_scalar($n['name'])) {
					$nodeNames[] = strval($n['name']);
				}
			}
		}

		$this->_tpl->assign('status', $status);
		$this->_tpl->assign('list', $ret['list']);
		$this->_tpl->assign('counts', $ret['counts']);
		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('vhosts', $vhosts);
		$this->_tpl->assign('nodes', $nodeNames);
		$this->_tpl->assign('cron_installed', daocall('setting', 'get', array('certtask_cron_installed')));
		return $this->_tpl->fetch('certdeploy/list.html');
	}

	/**
	 * 任务执行日志页
	 */
	public function log()
	{
		$id = intval(ep_request_str('id'));
		$ret = $this->normalizeResult(apicall('certtask', 'taskDetail', array($id, 500)),
			array('success' => false, 'task' => array(), 'logs' => array()));

		if (empty($ret['success'])) {
			$this->_tpl->assign('msg', '任务不存在（id=' . $id . '），可能已被删除。');
			$this->_tpl->assign('jump_url', '?c=certdeploy&a=pageList');
			return $this->_tpl->fetch('msg.html');
		}

		$this->_tpl->assign('task', $ret['task']);
		$this->_tpl->assign('logs', $ret['logs']);
		return $this->_tpl->fetch('certdeploy/log.html');
	}

	/**
	 * JSON：任务列表（验收断言 & 前端轮询）
	 */
	public function pageListJson()
	{
		$status = isset($_REQUEST['status']) ? filterParam($_REQUEST['status'], 'word') : '';
		$valid = array('', 'pending', 'running', 'failed', 'success', 'abandoned');

		if (!in_array($status, $valid, true)) {
			$status = '';
		}

		$page = max(1, intval(ep_request_str('page')));
		$size = max(1, intval(ep_request_str('size')) ?: 20);
		$ret = $this->normalizeResult(apicall('certtask', 'listTasks', array($status, $page, $size)),
			array('total' => 0, 'list' => array(), 'counts' => array()));

		if (!headers_sent()) {
			header('Content-Type: application/json; charset=utf-8');
		}

		echo json_encode($ret);
		return;
	}

	/**
	 * 手动新建任务
	 */
	public function create()
	{
		$this->require_post();
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$vhost = ep_request_str('vhost');
		$node = ep_request_str('node');
		$ret = $this->normalizeResult(apicall('certtask', 'createTask', array($vhost, $node)),
			array('success' => false, 'msg' => '证书任务服务不可用'));
		audit('certdeploy', 'create', $vhost . '@' . $node, !empty($ret['success']) ? 'success' : 'error', array('msg' => $ret['msg']));
		$this->_tpl->assign('msg', $ret['msg']);
		$this->_tpl->assign('jump_url', '?c=certdeploy&a=pageList');
		return $this->_tpl->fetch('msg.html');
	}

	/**
	 * 立即重试（就地推送并展示结果）
	 */
	public function retry()
	{
		$this->require_post();
		// 立即重试会同步推送证书到辅节点（等待远端 WHM），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$id = intval(ep_request_str('id'));
		$ret = $this->normalizeResult(apicall('certtask', 'manualRetry', array($id)),
			array('success' => false, 'msg' => '证书任务服务不可用'));
		audit('certdeploy', 'retry', 'task#' . $id, !empty($ret['success']) ? 'success' : 'error', array('msg' => $ret['msg']));

		if (ep_request_str('ajax') !== '') {
			if (!headers_sent()) {
				header('Content-Type: application/json; charset=utf-8');
			}

			echo json_encode($ret);
			return;
		}

		$this->_tpl->assign('msg', $ret['msg']);
		$this->_tpl->assign('jump_url', '?c=certdeploy&a=log&id=' . $id);
		return $this->_tpl->fetch('msg.html');
	}

	/**
	 * 删除任务
	 */
	public function del()
	{
		$this->require_post();
		$id = intval(ep_request_str('id'));
		$task = daocall('certtask', 'get', array($id));
		$ok = apicall('certtask', 'deleteTask', array($id));
		$target = 'task#' . $id;

		if (is_array($task) && isset($task['vhost'], $task['node']) && is_scalar($task['vhost']) && is_scalar($task['node'])) {
			$target = strval($task['vhost']) . '@' . strval($task['node']);
		}

		audit('certdeploy', 'del', $target, $ok ? 'success' : 'error', array('task_id' => $id));
		$this->_tpl->assign('msg', $ok ? '任务已删除。' : '删除失败。');
		$this->_tpl->assign('jump_url', '?c=certdeploy&a=pageList');
		return $this->_tpl->fetch('msg.html');
	}

	/**
	 * 重装计划任务（容器 recreate 后 /etc/cron.d 丢失时的一键恢复）
	 */
	public function installCron()
	{
		$this->require_post();
		$ret = $this->normalizeResult(apicall('certtask', 'install_cron', array()),
			array('success' => false, 'msg' => '证书任务服务不可用'));
		audit('certdeploy', 'installCron', 'ep_certtask', !empty($ret['success']) ? 'success' : 'error', array('msg' => $ret['msg']));
		$this->_tpl->assign('msg', !empty($ret['success']) ? ('计划任务已安装：' . $ret['msg']) : ('安装失败：' . $ret['msg']));
		$this->_tpl->assign('jump_url', '?c=certdeploy&a=pageList');
		return $this->_tpl->fetch('msg.html');
	}

	/**
	 * 手动跑一轮（等价 cron 一次触发，验收「立即同步」入口）
	 */
	public function runNow()
	{
		$this->require_post();
		// 立即跑一轮会遍历站点/节点并可能触发网络分发，先释放文件会话锁。
		ep_session_release_lock();
		$line = apicall('certtask', 'runOnce', array());
		audit('certdeploy', 'runNow', '-', 'success', array('summary' => strval($line)));

		if (ep_request_str('ajax') !== '') {
			if (!headers_sent()) {
				header('Content-Type: application/json; charset=utf-8');
			}

			echo json_encode(array('success' => true, 'summary' => strval($line)));
			return;
		}

		$this->_tpl->assign('msg', '已执行一轮：' . nl2br(htmlspecialchars(strval($line), ENT_QUOTES, 'UTF-8')));
		$this->_tpl->assign('jump_url', '?c=certdeploy&a=pageList');
		return $this->_tpl->fetch('msg.html');
	}

	/**
	 * 归一 certtask API 返回值：API 不可用（false/null）时不再对 false 取下标
	 * 产生 PHP 8 警告与空白列表，统一回落为结构完整的空结果。
	 *
	 * @param mixed $ret
	 * @param array $defaults
	 * @return array
	 */
	private function normalizeResult($ret, $defaults)
	{
		if (!is_array($ret)) {
			return $defaults;
		}

		return $ret + $defaults;
	}
}

?>
