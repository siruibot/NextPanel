<?php
needRole('vhost');
class InfoControl extends Control
{
	public function showErrorPage()
	{
		$list = daocall('vhostinfo', 'getInfo', array(getRole('vhost'), 1));
		// DAO 失败返回 false，count(false) 在 PHP 8 抛 TypeError，错误页列表 500。
		$raw = is_array($list) ? $list : array();
		$list = array();

		// 脏行/数组字段会让模板 escape 报 TypeError；统一归一为标量 name/value。
		foreach ($raw as $row) {
			if (!is_array($row)) {
				continue;
			}

			$list[] = array(
				'name' => (isset($row['name']) && is_scalar($row['name'])) ? strval($row['name']) : '',
				'value' => (isset($row['value']) && is_scalar($row['value'])) ? strval($row['value']) : '',
			);
		}

		$sum = count($list);
		$this->_tpl->assign('sum', $sum);
		$this->_tpl->assign('list', $list);
		$this->_tpl->assign('action', 'add');
		/* showErrorPage.html 同时内嵌「新增错误页」表单并直接输出
		 * {{$info.name}} / {{$info.value}}；本方法不会赋值 $info，PHP 8 报
		 * Undefined array key / property on null。与 addErrorPageForm() 同口径兜底。 */
		$this->_tpl->assign('info', array('name' => '', 'value' => ''));
		return $this->_tpl->fetch('info/showErrorPage.html');
	}

	public function addErrorPageForm()
	{
		$this->_tpl->assign('action', 'add');
		// 模板直接输出 $info.name / $info.value（htmlspecialchars 收到 null
		// 在 PHP 8.1+ 弃用）；新增场景没有既有记录，补空串。
		$this->_tpl->assign('info', array('name' => '', 'value' => ''));
		return $this->_tpl->fetch('info/addErrorPage.html');
	}

	public function addErrorPage()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$vhost = getRole('vhost');
		// name[] 数组经 intval() 会误算为 1；统一标量读取。
		$name = intval(ep_request_str('name', '0'));
		// 错误页地址是站点内路径：用 dir 过滤拒绝 '..' 与 shell/XML 元字符，
		// 错误码限定为合法 HTTP 状态码，避免把 0 或任意文本写进 kangle 配置。
		$value = filterParam(isset($_REQUEST['value']) ? $_REQUEST['value'] : '', 'dir');

		if ($name < 100 || $name > 599 || $value === '') {
			trigger_error('错误码或错误页地址不合法');
			return $this->showErrorPage();
		}

		if (!apicall('vhost', 'addInfo', array($vhost, $name, 1, $value, false))) {
			trigger_error('增加自定义错误失败');
		}

		return $this->showErrorPage();
	}

	public function delErrorPage()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		if (!apicall('vhost', 'delInfo', array(getRole('vhost'), filterParam(ep_request_str('name')), 1, null))) {
			trigger_error('删除自定义错误失败');
		}

		return $this->showErrorPage();
	}
}

?>