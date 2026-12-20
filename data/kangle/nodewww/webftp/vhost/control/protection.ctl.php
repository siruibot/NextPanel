<?php
needRole('vhost');
define('DENY_PATH_TABLE', '!deny_referer');
define('ACTION', 'table:!deny_referer');
define('BEGIN', 'BEGIN');
class ProtectionControl extends Control
{
	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
	}

	public function addProtectionTableFrom()
	{
		// 建表/读取访问链需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$check_result = apicall('access', 'checkAccess', array());

		if ($check_result !== true) {
			return $this->show_msg($check_result);
		}

		/* 建表由 addProtectionTable() 按实际缺失项逐张补齐；此前这里还无条件
		 * 追加一次 addTable(BEGIN)，表已存在时内核回「表名称重名」错误，每次
		 * 打开页面都白等一次 WHM 往返，建表失败也被吞掉。 */
		if (!$this->addProtectionTable()) {
			return $this->show_msg('初始化防盗链规则表失败，请稍后重试');
		}

		$access = new Access(getRole('vhost'));
		$result = $access->listChain(DENY_PATH_TABLE, 1);
		$id = 0;
		/* 无规则或读取失败时模板仍会遍历该变量，未初始化会触发 PHP 8 告警。 */
		$paths = array();

		if ($result) {
			foreach ($result->children() as $chain) {
				foreach ($chain as $ch) {
					if ($ch->getName() == 'acl_reg_path') {
						$paths[] = array('path' => (string) $ch['path'], 'referer' => (string) $ch['referer'], 'id' => $id++);
					}
				}
			}
		}

		$chains = $access->findChain(BEGIN, DENY_PATH_TABLE);

		if ($chains) {
			$this->assign('name', DENY_PATH_TABLE);
		}

		$this->assign('paths', $paths);
		return $this->fetch('protection/add.html');
	}

	/**
	 * 确保防盗链依赖表存在（BEGIN 与本表分别判断，只补缺失项）。
	 *
	 * @return bool 两张表均存在或创建成功返回 true
	 */
	private function addProtectionTable()
	{
		$access = new Access(getRole('vhost'));
		$tables = $access->listTable();
		$begin_found = false;
		$table_found = false;

		if (is_array($tables)) {
			foreach ($tables as $table) {
				$name = (string) $table;

				if ($name === BEGIN) {
					$begin_found = true;
				}
				else if ($name === DENY_PATH_TABLE) {
					$table_found = true;
				}
			}
		}

		if (!$begin_found && !$access->addTable(BEGIN)) {
			return false;
		}

		if (!$table_found && !$access->addTable(DENY_PATH_TABLE)) {
			return false;
		}

		return true;
	}

	public function delPath()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$access = new Access(getRole('vhost'));
		$id = intval(ep_request_str('id'));

		if (!$access->delChain(DENY_PATH_TABLE, $id)) {
			exit('删除规则失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function addPath()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$path = filterParam(ep_request_str('path'), 'path');

		if ($path == '') {
			return $this->show_msg('目录不能为空');
		}

		$models['acl_reg_path'] = array('path' => $path);

		$referer = ep_request_str('referer');
		$redirect = ep_request_str('redirect');
		/* dst 会进入 mark_redirect 的单引号 XML 属性，kangle 不转义引号与
		 * 尖括号，必须在调用 Access 前拒绝属性闭合。referer 走 CDATA，
		 * 由 Access 已有的 ]]> 终止符检查兜底，不在这里误伤合法正则。 */
		if (preg_match('/[\'"<>&\x00-\x1F\x7F]/', $redirect)) {
			exit('规则包含非法字符');
		}

		if ($referer === '') {
			$models['acl_referer'] = array('referer' => 'EqHost', 'revers' => 1);
		}
		else {
			$models['acl_header'] = array('header' => 'Referer', 'val' => $referer, 'regex' => 1, 'revers' => 1);
		}

		if ($redirect !== '') {
			$models['mark_redirect'] = array('dst' => $redirect, 'internal' => 0, 'code' => 302);
		}

		$arr['action'] = 'deny';
		$access = new Access(getRole('vhost'));

		if (!$access->addChain(DENY_PATH_TABLE, $arr, $models)) {
			exit('增加规则失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function emptyAllSettin()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$access = new Access(getRole('vhost'));

		/* 清空规则表与卸下 BEGIN 挂载都必须成功：emptyTable 失败时表内规则
		 * 仍在，重新开启防盗链会旧规则复活，而原实现直接删链并提示成功。 */
		if (!$access->emptyTable(DENY_PATH_TABLE)) {
			exit('清空失败：规则表清空异常');
		}

		// 原实现忽略删链结果直接提示成功：删除失败时防盗链规则仍挂在 BEGIN 上，
		// 「清空」后站点继续拦截外链，用户无从察觉。
		if (!$access->delChainByName(BEGIN, DENY_PATH_TABLE)) {
			exit('清空失败：访问链删除异常');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function startHotlinking()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		if (!$this->addProtectionTable()) {
			exit('初始化防盗链规则表失败，请稍后重试');
		}

		$access = new Access(getRole('vhost'));
		$status = intval(ep_request_str('status'));

		switch ($status) {
		case 0:
			// 同 emptyAllSettin：关闭防盗链时删链失败不能报成功，否则规则继续生效。
			if (!$access->delChainByName(BEGIN, DENY_PATH_TABLE)) {
				exit('关闭防盗链失败：访问链删除异常');
			}

			break;

		case 1:
			if ($access->findChain(BEGIN, DENY_PATH_TABLE) == false) {
				$arr['action'] = ACTION;
				$arr['name'] = DENY_PATH_TABLE;

				if (!$access->addChain(BEGIN, $arr)) {
					exit('不能增加链');
				}

				break;
			}

		default:
			break;
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	private function show_msg($msg)
	{
		$msg = is_scalar($msg) ? strval($msg) : '操作失败，请重试';
		$this->_tpl->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}
}

?>