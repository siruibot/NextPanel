<?php
needRole('vhost');
define('BEGIN', 'BEGIN');
define('TABLENAME', '!speed_limit');
define('ACTION', 'table:!speed_limit');
class SpeedControl extends Control
{
	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	public function speedFrom()
	{
		// 建表/读取限速链需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		if (!$this->speedAddTable()) {
			$this->_tpl->assign('msg', '初始化限速规则表失败，请稍后重试');
			return $this->_tpl->fetch('msg.html');
		}

		$result = $this->access->listChain(TABLENAME);
		/* 无规则（$result 为 false/空）时模板仍会 foreach $sp，未初始化即是
		 * PHP 8 未定义变量告警；统一初始化并始终赋值。 */
		$sp = array();

		if ($result) {
			$id = 0;

			foreach ($result->children() as $chain) {
				foreach ($chain->children() as $ch) {
					if ($ch->getName() == 'mark_speed_limit') {
						$sp[$id]['mode'] = 's';
					}

					if ($ch->getName() == 'mark_ip_speed_limit') {
						$sp[$id]['mode'] = 'i';
					}

					if ($ch->getName() == 'mark_gspeed_limit') {
						$sp[$id]['mode'] = 'g';
					}

					if ($ch['path']) {
						$sp[$id]['path'] = (string) $ch['path'];
					}

					if ((string) $ch['limit']) {
						$sp[$id]['limit'] = apicall('utils', 'get_size', array((string) $ch['limit']));
					}

					if ((string) $ch['speed_limit']) {
						$sp[$id]['limit'] = apicall('utils', 'get_size', array((string) $ch['speed_limit']));
					}

					if ((string) $ch['min_size']) {
						$sp[$id]['min_size'] = apicall('utils', 'get_size', array((string) $ch['min_size']));
					}

					$sp[$id]['id'] = $id;
				}

				++$id;
			}
		}

		$this->_tpl->assign('sp', $sp);

		if ($this->access->findChain(BEGIN, TABLENAME)) {
			$this->_tpl->assign('at', 1);
		}

		return $this->_tpl->fetch('speed/speedfrom.html');
	}

	public function speedAdd()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$path = filterParam(ep_request_str('path'), 'dir');
		$limit = intval(ep_request_str('limit'));

		// 0 或负数会被写进 kangle 形成「0 KB/s」限速，可能直接掐断站点；
		// 前端虽已校验，服务端仍需拦截直接构造的请求。
		if ($limit <= 0) {
			exit('带宽值必须是大于 0 的数字');
		}

		$limit *= 1024;

		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		switch (ep_request_str('mode')) {
		case 'speed_limit':
			if (ep_request_str('min_size') !== '') {
				$min_size = intval(ep_request_str('min_size'));
			}
			else {
				$min_size = 0;
			}

			/* 负 min_size 会作为 XML 属性原样写入 access.xml，归一到 0。 */
			$min_size = max(0, $min_size) * 1024;
			$models['mark_speed_limit'] = array('min_size' => $min_size, 'limit' => $limit);
			break;

		case 'ip_speed_limit':
			$models['mark_ip_speed_limit'] = array('speed_limit' => $limit);
			break;

		case 'gspeed_limit':
			if ($path == '') {
				exit('目录不能为空');
			}

			$models['mark_gspeed_limit'] = array('limit' => $limit);
			break;

		default:
			exit('error');
		}

		if ($path != '') {
			$models['acl_path'] = array('path' => $path);
		}

		$arr['action'] = 'continue';

		// 表不存在时 addChain 必然失败；提前建表并给出准确错误。
		if (!$this->speedAddTable()) {
			exit('添加失败：不能创建限速规则表');
		}

		if ($this->access->addChain(TABLENAME, $arr, $models)) {
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}

		exit('添加失败');
	}

	public function speedDel()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$id = intval(ep_request_str('id'));

		if ($this->access->delChain(TABLENAME, $id)) {
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}

		exit('删除失败');
	}

	public function speedCheckOn()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$status = intval(ep_request_str('status'));
		$chain_ok = true;

		switch ($status) {
		case '1':
			if (!$this->speedAddTable()) {
				exit('设置失败：不能增加表');
			}

			/* 已挂载时不重复 addChain：原实现重复点击「开启」会向 BEGIN
			 * 追加同名链，导致 access.xml 膨胀与规则重复匹配。 */
			if ($this->access->findChain(BEGIN, TABLENAME) == false) {
				$arr = array('action' => ACTION, 'name' => TABLENAME);
				// addChain 失败时原实现仍提示「成功」，限速实际未启用。
				$chain_ok = $this->access->addChain(BEGIN, $arr);
			}
			break;

		case '2':
			$chain_ok = $this->access->delChainByName(BEGIN, TABLENAME);
			break;

		default:
			/* 非法状态不再默认返回成功（原实现落在 default 后仍报成功）。 */
			exit('参数错误');
		}

		if (!$chain_ok) {
			exit('设置失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	private function speedAddTable()
	{
		$tables = $this->access->listTable();
		$table_finded = false;

		if (is_array($tables)) {
			foreach ($tables as $table) {
				/* listTable() 返回 SimpleXMLElement 节点，按字符串比对。 */
				if ((string) $table === TABLENAME) {
					$table_finded = true;
					break;
				}
			}
		}

		if (!$table_finded) {
			return (bool) $this->access->addTable(TABLENAME);
		}

		return true;
	}
}

?>