<?php
/**
 * health.ctl.php —— 源站/辅节点健康探测管理页（单元 origin-node-health-probe）
 *
 * 列表 + 新增/编辑探测目标 + 最近事件流水 + 总开关/选项。
 * 业务全部下沉 framework/api/healthprobe.api.php 与 framework/dao/healthnode.dao.php；
 * 本文件只做参数整理、审计（audit()）与模板渲染。
 *
 * 风格对齐 admin/control/manynode.ctl.php 与 host.ctl.php：needRole('admin') 于文件头、
 * $this->_tpl->assign + fetch、写操作走 POST（CSRF 由 Control::__construct 中央守卫 +
 * common/csrf.js 全局注入，视图无需逐表单带 token）。
 */
needRole('admin');
class HealthControl extends Control
{
	/**
	 * 探测目标列表 + 最近事件 + 全局状态
	 */
	public function index()
	{
		if (isset($_REQUEST['success']) && $_REQUEST['success'] == 1) {
			$this->_tpl->assign('msg', '操作成功');
		}
		else if (isset($_REQUEST['error']) && $_REQUEST['error'] == 1) {
			$this->_tpl->assign('msg', '保存失败：数据库写入异常，设置未生效');
		}

		$list = daocall('healthnode', 'listAll', array());
		$events = daocall('healthnode', 'listEvents', array(30));
		$nodes = daocall('manynode', 'get', array());

		if (!is_array($list)) {
			$list = array();
		}

		if (!is_array($events)) {
			$events = array();
		}

		if (!is_array($nodes)) {
			$nodes = array();
		}

		$enabled = apicall('healthprobe', 'enabled', array());
		$cron_installed = apicall('healthprobe', 'cronInstalled', array());
		$auto_del = intval(daocall('setting', 'get', array('healthprobe_auto_del')));
		$notify = daocall('setting', 'get', array('healthprobe_notify'));

		$this->_tpl->assign('list', $list);
		$this->_tpl->assign('events', $events);
		$this->_tpl->assign('nodes', $nodes);
		$this->_tpl->assign('hp_enabled', $enabled ? 1 : 0);
		$this->_tpl->assign('cron_installed', $cron_installed ? 1 : 0);
		$this->_tpl->assign('auto_del', $auto_del);
		$this->_tpl->assign('notify_on', ($notify === null || $notify === '') ? 1 : intval($notify));
		$this->_tpl->assign('breadcrumb', '健康探测');
		return $this->_tpl->fetch('health/list.html');
	}

	/**
	 * 新增/编辑探测目标（保存后回到列表）
	 */
	public function add()
	{
		$this->require_post();
		/* name 现在允许以数组提交（系统设置页共用该键），标量入口必须走
		 * ep_request_str()：数组会自动退化为默认值，避免 trim/preg_match 收到数组。 */
		$row = array(
			'name' => ep_request_str('name', '', null, false),
			'type' => ep_request_str('type', 'tcp'),
			'host' => ep_request_str('host'),
			'port' => ep_request_str('port', '80'),
			'url' => ep_request_str('url'),
			'expect' => ep_request_str('expect'),
			'node' => ep_request_str('node'),
			'cycle' => ep_request_str('cycle', '1'),
			'timeout' => ep_request_str('timeout', '3'),
			'enabled' => ep_request_str('enabled') !== '' ? intval(ep_request_str('enabled')) : 1,
		);

		$return = apicall('healthprobe', 'saveTarget', array($row));
		$name = trim(strval($row['name']));

		if (!$return) {
			$err = isset($GLOBALS['last_error']) && $GLOBALS['last_error'] ? $GLOBALS['last_error'] : '保存失败';
			audit('health', 'add', $name, 'error', array('reason' => strval($err)));
			$this->_tpl->assign('msg', $err);
			return $this->index();
		}

		audit('health', 'add', $name, 'success', array(
			'type' => $row['type'],
			'host' => $row['host'],
			'port' => intval($row['port']),
			'node' => $row['node'],
		));
		header('Location:?c=health&a=index&success=1');
		exit();
	}

	/**
	 * 删除探测目标（事件历史保留，名称可对不上号也不影响检索）
	 */
	public function del()
	{
		$this->require_post();
		$name = ep_request_str('name');

		if ($name === '') {
			$this->_tpl->assign('msg', '缺少名称');
			return $this->index();
		}

		$return = daocall('healthnode', 'del', array($name));
		audit('health', 'del', $name, $return ? 'success' : 'error');
		$this->_tpl->assign('msg', $return ? ('已删除探测目标 ' . $name) : '删除失败');
		return $this->index();
	}

	/**
	 * 单目标启用/停用
	 */
	public function toggleTarget()
	{
		$this->require_post();
		$name = ep_request_str('name');
		$enabled = intval(ep_request_str('enabled')) === 1 ? 1 : 0;

		if ($name === '') {
			exit(json_encode(array('success' => false, 'msg' => '缺少名称')));
		}

		$return = daocall('healthnode', 'save', array($name, array('enabled' => $enabled)));
		audit('health', 'toggleTarget', $name, $return ? 'success' : 'error', array('enabled' => $enabled));
		exit(json_encode(array('success' => $return ? true : false)));
	}

	/**
	 * 立即探测单个目标（只看结果，不改状态、不写事件）
	 */
	public function testOne()
	{
		$this->require_post();
		// 单目标探测受超时约束，只读会话：先释放文件会话锁避免阻塞同浏览器其它请求。
		ep_session_release_lock();
		$name = ep_request_str('name');
		$target = $name === '' ? false : daocall('healthnode', 'get', array($name));

		if (!is_array($target) || !isset($target['name'])) {
			exit(json_encode(array('success' => false, 'msg' => '目标不存在')));
		}

		$result = apicall('healthprobe', 'checkTarget', array($target));
		audit('health', 'testOne', $name, !empty($result['ok']) ? 'success' : 'error', array(
			'reason' => isset($result['reason']) ? $result['reason'] : '',
			'latency' => isset($result['latency']) ? $result['latency'] : 0,
		));
		exit(json_encode(array(
			'success' => true,
			'ok' => !empty($result['ok']),
			'latency' => isset($result['latency']) ? $result['latency'] : 0,
			'reason' => isset($result['reason']) ? $result['reason'] : '',
		)));
	}

	/**
	 * 立即全量探测一轮（等价于手动触发一次 cron，会正常推进状态机/写事件）
	 */
	public function checkNow()
	{
		$this->require_post();
		// 全量探测可能持续数十秒（逐个目标等超时）：只读会话，先释放锁。
		ep_session_release_lock();
		/* run() 在 down/up 翻转时会走摘除/回补联动（cdn.del_node / cdnPrimary.sync_node），
		 * 这些旧路径在失败分支直接 echo 警告文本（cdnPrimary.api.php 的 get_version/sync_node）。
		 * 不缓冲会把警告混进本响应的 JSON 前面，前端 $.post 解析失败。 */
		ob_start();
		$ret = apicall('healthprobe', 'run', array());
		$noise = ob_get_clean();
		audit('health', 'checkNow', '-', 'success', array(
			'result' => is_array($ret) ? $ret : strval($ret),
			'noise' => strlen($noise) > 512 ? substr($noise, 0, 512) : $noise,
		));
		exit(json_encode(array('success' => true, 'result' => $ret)));
	}

	/**
	 * 总开关：开=安装 /etc/cron.d/ep_healthprobe，关=删除该文件（teardown 入口之一）
	 */
	public function setEnabled()
	{
		$this->require_post();
		$on = intval(ep_request_str('enabled')) === 1 ? 1 : 0;
		$return = apicall('healthprobe', 'setEnabled', array($on));
		audit('health', 'setEnabled', 'global', $return ? 'success' : 'error', array('enabled' => $on));
		$this->_tpl->assign('msg', $return ? ($on ? '健康探测已开启（cron 已安装）' : '健康探测已禁用（cron 文件已删除）') : ('设置失败：' . (isset($GLOBALS['last_error']) && $GLOBALS['last_error'] ? $GLOBALS['last_error'] : 'cron 文件写入异常')));
		return $this->index();
	}

	/**
	 * 选项：故障自动移除辅节点(healthprobe_auto_del)、翻转通知(healthprobe_notify)
	 */
	public function saveSettings()
	{
		$this->require_post();
		$auto = intval(ep_request_str('auto_del')) === 1 ? 1 : 0;
		$notify = intval(ep_request_str('notify', '1')) === 0 ? 0 : 1;

		// 原实现不检查写入结果，数据库异常时仍跳转 success=1，健康探测选项实际未保存；
		// 两项选项单事务写入，避免只保存其中一项导致「自动移除」与通知开关错配。
		if (daocall('setting', 'addMany', array(array(
			'healthprobe_auto_del' => $auto,
			'healthprobe_notify' => $notify,
		))) !== true) {
			audit('health', 'saveSettings', '-', 'error', array('auto_del' => $auto, 'notify' => $notify));
			header('Location:?c=health&a=index&error=1');
			exit();
		}

		audit('health', 'saveSettings', '-', 'success', array('auto_del' => $auto, 'notify' => $notify));
		header('Location:?c=health&a=index&success=1');
		exit();
	}
}

?>
