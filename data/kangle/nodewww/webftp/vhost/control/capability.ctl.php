<?php
needRole('vhost');
class CapabilityControl extends Control
{
	private $whm;

	public function __construct()
	{
		parent::__construct();
		$this->whm = apicall('nodes', 'makeWhm', array('localhost'));
	}

	public function capabilityFrom()
	{
		$check_result = apicall('access', 'checkAccess', array('ent'));

		if ($check_result !== true) {
			$msg = (is_scalar($check_result) && strval($check_result) !== '') ? strval($check_result) : '无权限操作';
			$this->_tpl->assign('msg', $msg);
			return $this->_tpl->fetch('msg.html');
		}

		return $this->_tpl->fetch('capability/capabilityfrom.html');
	}

	public function capabilityGet()
	{
		/* 与 capabilityFrom() 同口径校验产品权限：构造期只做了 needRole('vhost')，
		 * 未开通该功能的产品可直接构造本 AJAX 请求读取连接与负载数据。 */
		if (apicall('access', 'checkAccess', array('ent')) !== true) {
			header('Content-Type: application/json; charset=utf-8');
			exit(json_encode(array('error' => 1, 'code' => 403)));
		}

		// 高频轮询（5s）：鉴权完成，后续只读会话。先释放文件会话锁，
		// 避免等待 WHM 返回期间阻塞同浏览器其它标签页的并发请求。
		ep_session_release_lock();
		header('Content-Type: application/json; charset=utf-8');

		if (!$this->whm) {
			exit(json_encode(array('error' => 1)));
		}

		$whmCall = new WhmCall('core.whm', 'get_load');
		$whmCall->addParam('vh', getRole('vhost'));
		$result = $this->whm->call($whmCall);

		// Kangle 短暂不可达时 call() 返回 false；直接 ->getCode() 会致命 500，
		// 前端 AJAX 拿到 HTML 错误页导致图表静默停更。这里统一返回 JSON。
		if (!is_object($result) || $result->getCode() != '200') {
			exit(json_encode(array('error' => 1)));
		}

		$speed = (string) $result->get('speed');
		$connect = (string) $result->get('connect');

		$ret = array('speed' => intval($speed), 'connect' => intval($connect));
		exit(json_encode($ret));
	}
}

?>