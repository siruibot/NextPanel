<?php
needRole('vhost');
class ConnectionControl extends Control
{
	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'), null);
	}

	public function connectionFrom()
	{
		$check_result = apicall('access', 'checkAccess', array('ent', '2.9.6'));

		if ($check_result !== true) {
			return $this->showMsg($check_result);
		}

		$result = $this->connectionGet();

		if (!is_object($result) || !method_exists($result, 'get')) {
			return $this->showMsg('获取连接信息失败，请联系管理员');
		}

		$con = $result->get('connection');

		/* WHM 响应缺少 connection 节点时 get() 返回 false，直接 assign 给模板
		 * 在 PHP 8 转字符串会产生告警；统一归一为空串。 */
		if (!is_scalar($con)) {
			$con = '';
		}

		$this->_tpl->assign('con', $con);
		return $this->_tpl->fetch('connection/connectionfrom.html');
	}

	public function connectionGet()
	{
		// 连接信息需等待远端 WHM 返回，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		if (!$whm) {
			/* 返回 false 而不是 exit：connectionFrom() 内部调用时由它渲染
			 * showMsg 友好提示页，不再在控制器中途输出裸文本中断页面。 */
			setLastError('make whm error');
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'get_connection');
		$whmCall->addParam('vh', getRole('vhost'));
		return $whm->call($whmCall);
	}

	private function showMsg($msg)
	{
		$msg = is_scalar($msg) ? strval($msg) : '操作失败，请重试';
		$this->_tpl->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}
}

?>