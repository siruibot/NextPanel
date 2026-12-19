<?php
needRole('vhost');
define('SSI_MAP', '1,ssi,*');
class SsiControl extends Control
{
	public function add()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$kind = intval(ep_request_str('file_ext')) === 1 ? 1 : 0;
		$value = trim(ep_strip_html_chars(filterParam(ep_request_str('value', '', null, false))));

		if ($value === '') {
			exit('映射值不能为空');
		}

		$name = $kind . ',' . $value;
		$id = intval(ep_request_str('id'));

		if ($id <= 0 || $id > 9999) {
			$id = 100;
		}

		if (!apicall('vhost', 'addInfo', array(getRole('vhost'), $name, 3, SSI_MAP, true, $id))) {
			exit('添加失败');
		}

		return $this->show();
	}

	public function del()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		apicall('vhost', 'delInfo', array(getRole('vhost'), filterParam(ep_request_str('name')), 3));
		return $this->show();
	}

	public function show()
	{
		$maps = daocall('vhostinfo', 'getMap', array(getRole('vhost'), SSI_MAP));
		/* 查询失败时 select(...,'rows') 返回 false，控制器内 foreach(false)
		 * 在 PHP 8 会告警，整页 SSI 规则列表变成空白。 */
		if (!is_array($maps)) {
			$maps = array();
		}
		$path_map = array();
		$file_map = array();

		foreach ($maps as $map) {
			$map_name = (is_array($map) && isset($map['name'])) ? strval($map['name']) : '';
			$name = substr($map_name, 2);

			if (substr($map_name, 0, 1) == '1') {
				$file_map[] = array('id' => $map['id'], 'name' => addslashes($name), 'rawname' => $name);
			}
			else {
				$path_map[] = array('id' => $map['id'], 'name' => addslashes($name), 'rawname' => $name);
			}
		}

		$this->_tpl->assign('file_map', $file_map);
		$this->_tpl->assign('path_map', $path_map);
		return $this->_tpl->fetch('ssi.html');
	}
}

?>