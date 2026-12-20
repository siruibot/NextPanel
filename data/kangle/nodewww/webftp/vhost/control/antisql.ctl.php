<?php
needRole('vhost');
define('SQL_TABLE_NAME', '!anti_sql');
define('BEGIN', 'BEGIN');
define('ACTION', 'table:!anti_sql');
class AntisqlControl extends Control
{
	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	public function antisqlFrom()
	{
		// 访问链读取/建表需等待 WHM 返回，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$this->antisqlAddTable();
		$result = $this->access->listChain(SQL_TABLE_NAME);
		// 无规则或内核读取失败时模板仍 foreach $sql，未初始化会告警。
		$sql = array();

		if ($result) {
			$id = 0;

			foreach ($result->children() as $chain) {
				foreach ($chain->children() as $ch) {
					$sql[$id] = array('value' => (string) $ch['value'], 'charset' => (string) $ch['charset'], 'get' => (string) $ch['get'], 'post' => (string) $ch['post'], 'id' => $id);
				}

				++$id;
			}
		}

		$this->_tpl->assign('sql', $sql);

		if ($this->access->findChain(BEGIN, SQL_TABLE_NAME)) {
			$this->_tpl->assign('at', 1);
		}

		return $this->_tpl->fetch('antisql/antisqlfrom.html');
	}

	public function antisqlAdd()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$check_result = apicall('access', 'checkAccess', array('free', '2.9.6'));

		if ($check_result !== true) {
			$msg = (is_scalar($check_result) && strval($check_result) !== '') ? strval($check_result) : '无权限操作';
			$this->_tpl->assign('msg', $msg);
			return $this->_tpl->fetch('msg.html');
		}

		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$param_value = ep_request_str('param_value');
		/* 空正则/超长或含控制字符的规则不可用：空值在 kangle 中匹配全部参数，
		 * 超长正则会撑大站点配置并带来匹配开销；value 由内核转义写入属性，
		 * 这里不禁止引号以保留合法 SQL 注入正则（与既有探针口径一致）。 */
		if ($param_value === '' || strlen($param_value) > 4096 || preg_match('/[\x00-\x1F\x7F]/', $param_value)) {
			exit('参数值正则不合法');
		}
		$charset = ep_request_str('charset') ?: 'utf-8';
		// charset 会被真实 kangle 原样写入 mark_param 的单引号 XML 属性；
		// 只接受标准编码标识符，非法值必须在发起 WHM 写链前拒绝。
		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/', $charset)) {
			exit('编码不合法');
		}
		$param_get = 1;
		$param_post = 1;
		$arr['action'] = 'deny';
		$models['mark_param'] = array('value' => $param_value, 'charset' => $charset, 'get' => $param_get, 'post' => $param_post);

		if ($this->access->addChain(SQL_TABLE_NAME, $arr, $models)) {
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}

		exit('添加失败');
	}

	private function antisqlAddTable()
	{
		$tables = $this->access->listTable();
		$table_finded = false;

		foreach ($tables as $table) {
			if ($table == SQL_TABLE_NAME) {
				$table_finded = true;
				break;
			}
		}

		if (!$table_finded) {
			if (!$this->access->addTable(SQL_TABLE_NAME)) {
				exit('不能增加表');
			}
		}
	}

	/**
	 * 清除设置，包括begin和sql表
	 * ajax
	 */
	public function antisqlDel()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$id = intval(ep_request_str('id'));

		if ($this->access->delChain(SQL_TABLE_NAME, $id)) {
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}

		exit('删除失败');
	}

	/**
	 * ajax
	 *
	 */
	public function antisqlCheckOn()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$status = intval(ep_request_str('status'));
		$chain_ok = true;
		$find_result = $this->access->findChain(BEGIN, SQL_TABLE_NAME);

		switch ($status) {
		case 1:
			/* 已挂载时重复开启不再 addChain：追加重复过滤链会扩大站点配置并
			 * 叠加无意义匹配节点。 */
			if ($find_result == false) {
				$arr = array('action' => ACTION, 'name' => SQL_TABLE_NAME);
				// addChain 失败时原实现仍提示「成功」，防注入规则实际未生效。
				$chain_ok = $this->access->addChain(BEGIN, $arr);
			}
			break;

		case 2:
			if ($find_result != null) {
				$chain_ok = $this->access->delChainByName(BEGIN, SQL_TABLE_NAME);
			}
			break;

		default:
			exit('参数错误');
		}

		if (!$chain_ok) {
			exit('设置失败');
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