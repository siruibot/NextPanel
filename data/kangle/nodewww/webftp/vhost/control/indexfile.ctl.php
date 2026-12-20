<?php
needRole('vhost');
class IndexfileControl extends Control
{
	private $whm;

	public function __construct()
	{
		parent::__construct();
		$this->whm = apicall('nodes', 'makeWhm', array('localhost'));
	}

	public function indexfileFrom()
	{
		// list_index 需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$result = $this->indexfileList();
		$in = daocall('vhostinfo', 'getInfo', array(getRole('vhost'), 2));
		// getInfo 查询失败返回 false，模板 foreach(false) 在 PHP 8 告警。
		$in = is_array($in) ? $in : array();
		$this->_tpl->assign('in', $in);
		return $this->_tpl->fetch('indexfile/indexfilefrom.html');
	}

	/**
	 * 文件名必需有个.
	 * Enter description here ...
	 */
	public function indexfileAdd()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// id[] 数组经 intval() 会误算为 1；统一标量读取。
		$id = intval(ep_request_str('id', '0'));
		$file = filterParam(isset($_REQUEST['file']) ? $_REQUEST['file'] : '', 'dir');

		// 顺序号写入 vhostinfo.id 并参与首页文件排序：限制到正整数区间。
		if ($id <= 0 || $id > 1000) {
			$id = 100;
		}

		// 首页文件名是单个文件名，不允许带路径分隔符（'..' 已被 dir 过滤拦下）。
		if ($file == '' || strpos($file, '/') !== false || strpos($file, '\\') !== false) {
			exit('文件名不合法');
		}

		if (apicall('vhost', 'addInfo', array(getRole('vhost'), $file, 2, $id))) {
			exit('成功');
		}

		exit('添加失败');
	}

	public function indexfileDel()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$file = filterParam(isset($_REQUEST['file']) ? $_REQUEST['file'] : '', 'dir');

		if ($file == '' || strpos($file, '/') !== false || strpos($file, '\\') !== false) {
			exit('文件名不合法');
		}

		if (apicall('vhost', 'delInfo', array(getRole('vhost'), $file, 2, null))) {
			exit('成功');
		}

		exit('删除失败');
	}

	private function indexfileList()
	{
		if (!$this->whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'list_index');
		$whmCall->addParam('vh', getRole('vhost'));
		return $this->whm->call($whmCall);
	}
}

?>