<?php
/**
 * 系统计划任务管理（admincron）
 *
 * 单元：admin-system-cron。页面：
 *   ?c=admincron                列表（搜索/分页/启停/立即执行/删除/重建 cron.d/看日志）
 *   ?c=admincron&a=addForm      新增任务表单（from.html）
 *   ?c=admincron&a=editForm&id= 编辑任务表单（复用 from.html）
 *
 * 约定：
 *   - 写操作（save/del/toggle/run/sync）一律 POST，token 由 common/csrf.js 全局注入；
 *   - 每个写操作都落审计 audit('cron', ...)（runtime.php 的 audit() 助手，失败静默）；
 *   - 页面级错误用 msg.html / 表单回填呈现，ajax 类（run/toggle/del/sync）回 JSON，
 *     与 docker.ctl.php 口径一致。
 */
needRole('admin');

class AdmincronControl extends Control
{
	/**
	 * 列表页
	 */
	public function index()
	{
		apicall('admincron', 'ensureTable', array());
		$keyword = ep_request_str('keyword');
		$all = daocall('admincron', 'getList', array());
		$all = is_array($all) ? $all : array();
		$clean = array();

		/* DAO 返回的脏行/数组字段会让模板与关键词检索产生 Array to string 告警；
		 * 统一归一为标量默认值后再排序/分页。 */
		foreach ($all as $task) {
			$task = $this->cleanTask($task);

			if ($task !== null) {
				$clean[] = $task;
			}
		}

		$all = $clean;

		if ($keyword !== '') {
			$matched = array();

			foreach ($all as $task) {
				if (stripos($task['name'], $keyword) !== false
					|| stripos($task['cmd'], $keyword) !== false
					|| stripos($task['cron'], $keyword) !== false) {
					$matched[] = $task;
				}
			}

			$all = $matched;
		}

		$count = count($all);

		foreach ($all as $key => $task) {
			$desc = apicall('admincron', 'describe', array($task['cron']));
			$all[$key]['cron_desc'] = is_scalar($desc) ? strval($desc) : $task['cron'];
			$all[$key]['last_run_text'] = $task['last_run'] > 0 ? date('Y-m-d H:i:s', $task['last_run']) : '—';
			$st = $task['last_status'];
			$all[$key]['status_text'] = ($st === 1) ? '成功' : (($st === 2) ? '失败' : '未执行');
		}

		$page_count = 15;
		$total_page = max(1, (int) ceil($count / $page_count));
		$page = intval(ep_request_str('page', '1'));

		if ($page < 1) {
			$page = 1;
		}

		if ($page > $total_page) {
			$page = $total_page;
		}

		// cron.d 现状（供列表页提示「系统文件与库不一致」场景自行刷新）
		$this->_tpl->assign('tasks', array_slice($all, ($page - 1) * $page_count, $page_count));
		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('keyword', $keyword);
		$this->_tpl->assign('msg', ep_request_str('msg'));
		$this->_tpl->assign('breadcrumb', '计划任务');
		return $this->_tpl->fetch('admincron/list.html');
	}

	/**
	 * 新增表单
	 */
	public function addForm()
	{
		$this->_tpl->assign('task', array('id' => 0, 'name' => '', 'type' => 'url', 'cmd' => '', 'cron' => '*/5 * * * *', 'flock' => 1));
		$this->_tpl->assign('action', 'save');
		$this->_tpl->assign('form_title', '添加计划任务');
		$this->_tpl->assign('msg', '');
		$this->_tpl->assign('breadcrumb', '计划任务');
		return $this->_tpl->fetch('admincron/from.html');
	}

	/**
	 * 编辑表单
	 */
	public function editForm()
	{
		apicall('admincron', 'ensureTable', array());
		$id = $this->requestId();
		$task = $this->cleanTask(daocall('admincron', 'get', array($id)));

		if ($task === null) {
			$this->_tpl->assign('msg', '任务不存在');
			$this->_tpl->assign('jump_url', '?c=admincron');
			$this->_tpl->assign('button_text', '返回列表');
			return $this->_tpl->fetch('msg.html');
		}

		$this->_tpl->assign('task', $task);
		$this->_tpl->assign('action', 'save');
		$this->_tpl->assign('form_title', '编辑计划任务');
		$this->_tpl->assign('msg', '');
		$this->_tpl->assign('breadcrumb', '计划任务');
		return $this->_tpl->fetch('admincron/from.html');
	}

	/**
	 * 保存（新增/编辑共用，POST）
	 */
	public function save()
	{
		$this->requirePost();
		/* 表单字段一律按标量读取：ep_normalize_request_arrays() 会放行
		 * name（系统设置页按 name[] 提交），因此本控制器可能收到数组。
		 * 原实现原样塞进 $params，保存失败回填表单时 from.html 对
		 * $task.name 调 htmlspecialchars()，PHP 8 下数组入参直接抛
		 * TypeError，整个请求 500（即使只是一次失败的输入）。 */
		$params = array(
			'name' => ep_request_str('name', '', $_POST),
			'type' => ep_request_str('type', '', $_POST),
			'cmd' => ep_request_str('cmd', '', $_POST),
			'cron' => ep_request_str('cron', '', $_POST),
			'flock' => (ep_request_str('flock', '', $_POST) === '1') ? 1 : 0
		);
		$id = intval(ep_request_str('id', '0', $_POST));

		if ($id > 0) {
			$ok = apicall('admincron', 'update', array($id, $params));
			$action = 'update';
		}
		else {
			$ok = apicall('admincron', 'add', array($params));
			$action = 'add';
		}

		if ($ok === false) {
			$err = $this->lastError();
			audit('cron', $action, isset($params['name']) ? strval($params['name']) : '-', 'error', array('reason' => $err));
			// 回填表单，避免输入丢失
			$task = array_merge($params, array('id' => $id, 'flock' => $params['flock']));
			$this->_tpl->assign('task', $task);
			$this->_tpl->assign('action', 'save');
			$this->_tpl->assign('form_title', $id > 0 ? '编辑计划任务' : '添加计划任务');
			$this->_tpl->assign('msg', '保存失败：' . $err);
			$this->_tpl->assign('breadcrumb', '计划任务');
			return $this->_tpl->fetch('admincron/from.html');
		}

		$warn = $this->lastError();
		audit('cron', $action, strval($params['name']), 'success', array('cron' => strval($params['cron']), 'type' => strval($params['type'])));
		$msg = $id > 0 ? '保存成功' : '添加成功';

		if ($warn !== '') {
			$msg .= '（注意：' . $warn . '）';
		}

		$this->back($msg);
	}

	/**
	 * 删除（POST ajax）
	 */
	public function del()
	{
		$this->requirePost();
		$id = $this->requestId();
		$ok = apicall('admincron', 'del', array($id));
		audit('cron', 'del', strval($id), $ok === false ? 'error' : 'success', array('error' => $ok === false ? $this->lastError() : ''));

		if ($ok === false) {
			exit(json_encode(array('success' => false, 'msg' => '删除失败：' . $this->lastError())));
		}

		$msg = '任务已删除';
		$warn = $this->lastError();

		if ($warn !== '') {
			$msg .= '（注意：' . $warn . '）';
		}

		exit(json_encode(array('success' => true, 'msg' => $msg)));
	}

	/**
	 * 启用/停用（POST ajax）——停用后 cron.d 对应行必须消失（sync 重渲染）
	 */
	public function toggle()
	{
		$this->requirePost();
		$id = $this->requestId();
		$enabled = ep_request_str('enabled', '0') === '1' ? 1 : 0;
		$ok = apicall('admincron', 'toggle', array($id, $enabled));
		audit('cron', 'toggle', strval($id), $ok === false ? 'error' : 'success', array('enabled' => $enabled));
		$msg = $ok === false ? '操作失败：' . $this->lastError() : ($enabled ? '任务已启用' : '任务已停用');

		if ($ok !== false) {
			$warn = $this->lastError();

			if ($warn !== '') {
				$msg .= '（注意：' . $warn . '）';
			}
		}

		exit(json_encode(array('success' => $ok !== false, 'msg' => $msg)));
	}

	/**
	 * 立即后台执行一次（POST ajax）
	 */
	public function run()
	{
		$this->requirePost();
		$id = $this->requestId();
		$ok = apicall('admincron', 'spawn', array($id));
		audit('cron', 'run', strval($id), $ok === false ? 'error' : 'success', array('error' => $ok === false ? $this->lastError() : ''));
		exit(json_encode(array(
			'success' => $ok !== false,
			'msg' => $ok === false ? '执行失败：' . $this->lastError() : '已触发执行，请稍后查看日志'
		)));
	}

	/**
	 * 手动重建 /etc/cron.d/ep_admincron（POST ajax）
	 */
	public function sync()
	{
		$this->requirePost();
		$ok = apicall('admincron', 'sync', array());
		audit('cron', 'sync', '-', $ok === false ? 'error' : 'success', array('error' => $ok === false ? $this->lastError() : ''));
		exit(json_encode(array(
			'success' => $ok !== false,
			'msg' => $ok === false ? '重建失败：' . $this->lastError() : '系统计划任务已重建'
		)));
	}

	/**
	 * 任务日志尾部（GET，只读；页面内 ajax 拉取）
	 */
	public function logdata()
	{
		// 日志轮询：会话在构造期鉴权时已读完，提前释放文件锁，避免 ajax 轮询
		// 阻塞同浏览器其它标签页的并发请求。
		ep_session_release_lock();

		$id = $this->requestId();
		$log = apicall('admincron', 'getLog', array($id));
		$log = is_scalar($log) ? strval($log) : '';
		header('Content-Type: text/plain; charset=UTF-8');
		header('Cache-Control: no-cache');
		echo $log === '' ? '暂无执行日志' : $log;
		exit();
	}

	/**
	 * 清空任务日志（POST ajax）
	 */
	public function clearLog()
	{
		$this->requirePost();
		$id = $this->requestId();
		$task = daocall('admincron', 'get', array($id));

		if (!is_array($task)) {
			exit(json_encode(array('success' => false, 'msg' => '任务不存在')));
		}

		$ok = apicall('admincron', 'clearLog', array($id));
		audit('cron', 'clearLog', strval($id), $ok === false ? 'error' : 'success');
		exit(json_encode(array('success' => $ok !== false, 'msg' => $ok === false ? '清空失败，请检查日志目录权限' : '日志已清空')));
	}

	/**
	 * 任务详情（GET JSON，编辑弹窗预填用，当前编辑走独立页面，保留兼容 ajax 调用）
	 */
	public function get()
	{
		$task = $this->cleanTask(daocall('admincron', 'get', array($this->requestId())));
		header('Content-Type: application/json; charset=UTF-8');

		if ($task === null) {
			echo '{}';
			exit();
		}

		echo json_encode(array(
			'id' => $task['id'],
			'name' => $task['name'],
			'type' => $task['type'],
			'cmd' => $task['cmd'],
			'cron' => $task['cron'],
			'flock' => $task['flock']
		));
		exit();
	}

	/**
	 * 取 API 层错误/警告文本；无则返回空串（调用方自行兜底措辞）。
	 */
	private function lastError()
	{
		$err = isset($GLOBALS['last_error']) ? $GLOBALS['last_error'] : '';
		return is_scalar($err) ? strval($err) : '';
	}

	/**
	 * 读取任务 id：数组参数（id[]=x）在 PHP 8 会让 intval() 变成 1，
	 * 可能误操作 id=1 的任务；非标量一律按 0（不存在）处理。
	 */
	private function requestId()
	{
		return intval(ep_request_str('id', '0'));
	}

	/**
	 * 归一计划任务行：非数组返回 null，缺字段/数组字段回落标量默认值。
	 */
	private function cleanTask($task)
	{
		if (!is_array($task)) {
			return null;
		}

		foreach (array('name', 'type', 'cmd', 'cron') as $field) {
			$task[$field] = (isset($task[$field]) && is_scalar($task[$field])) ? strval($task[$field]) : '';
		}

		foreach (array('id', 'flock', 'enabled', 'last_run', 'last_status') as $field) {
			$task[$field] = (isset($task[$field]) && is_scalar($task[$field])) ? intval($task[$field]) : 0;
		}

		return $task;
	}

	/**
	 * 写操作只接受 POST（GET 直接访问一律拒绝，配合 csrf.js 的 token 注入）。
	 */
	private function requirePost()
	{
		$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';

		if ($method !== 'POST') {
			exit(json_encode(array('success' => false, 'msg' => '该操作必须以 POST 提交')));
		}
	}

	private function back($msg)
	{
		$url = '?c=admincron&msg=' . urlencode($msg);
		$keyword = ep_request_str('keyword');

		if ($keyword !== '') {
			$url .= '&keyword=' . urlencode($keyword);
		}

		$page = intval(ep_request_str('page', '1'));

		if ($page > 1) {
			$url .= '&page=' . $page;
		}

		header('Location: ' . $url);
		exit();
	}
}

?>
