<?php
class Access
{
	private $vh;
	private $access;
	private $whm;

	public function __construct($vh = null, $access = 'request')
	{
		$this->vh = $vh;
		$this->access = $access;
		$this->whm = apicall('nodes', 'makeWhm', array('localhost'));
	}

	public function listTable($strict = false)
	{
		$result = $this->call('list_table', null);
		if (!$result || $result->getCode() != 200) {
			return $strict ? false : array();
		}

		$tables = $result->getAll('table');
		if (!$strict) {
			return is_array($tables) ? $tables : array();
		}
		if (!is_array($tables)) {
			return false;
		}
		// 预设依赖完整表名判断是否建表，不能把异常响应当作首次安装。
		foreach ($tables as $key => $table) {
			if ((!is_string($table) && !($table instanceof SimpleXMLElement)) || trim((string)$table) === '') {
				return false;
			}
			$tables[$key] = (string)$table;
		}
		return $tables;
	}

	public function addTable($table)
	{
		$result = $this->call('add_table', array('table_name' => $table));
		if (!$result || $result->getCode() != 200) {
			return false;
		}

		return true;
	}

	public function emptyTable($table)
	{
		$result = $this->call('empty_table', array('table_name' => $table));
		if (!$result || $result->getCode() != 200) {
			return false;
		}

		return true;
	}

	public function delTable($table)
	{
		$result = $this->call('del_table', array('table_name' => $table));
		if (!$result || $result->getCode() != 200) {
			return false;
		}

		return true;
	}

	public function findChain($table, $name)
	{
		$result = $this->call('list_chain', array('table_name' => $table, 'name' => $name, 'detail' => 1));
		if (!$result || $result->getCode() != 200) {
			return false;
		}

		return $this->chainNodes($result);
	}

	/**
	 * $detail为1时得到的是详细的信息，否则为概要
	 * Enter description here ...
	 * @param  $table
	 * @param  $detail
	 */
	public function listChain($table, $detail = 1)
	{
		$result = $this->call('list_chain', array('table_name' => $table, 'detail' => $detail));
		if (!$result || $result->getCode() != 200) {
			return false;
		}

		return $this->chainNodes($result);
	}

	/**
	 * 读取 <result> 下的 <table_info> 链集合。
	 *
	 * status=200 并不保证一定带 table_info（节点版本差异 / 反向代理截断的
	 * 半截响应都可能只回 200）。WhmResult::get() 缺节点时返回 false，直接
	 * `false->children()` 在 PHP 7/8 都是致命错误，会把 SSL、防盗链、地区
	 * 封禁等所有访问控制页面打成 500。这里按「链不存在」统一返回 false，
	 * 与既有的 getCode()!=200 分支同口径。
	 *
	 * @param WhmResult $result
	 * @return SimpleXMLElement|array|false
	 */
	private function chainNodes($result)
	{
		$info = $result->get('table_info');

		if (!is_object($info) || !method_exists($info, 'children')) {
			return false;
		}

		return $info->children();
	}

	public function editChain($table, $arr, $models = null)
	{
		return $this->replaceChain('edit_chain', $table, $arr, $models);
	}

	public function addChain($table, $arr, $models = null)
	{
		return $this->replaceChain('add_chain', $table, $arr, $models);
	}

	private function replaceChain($callName, $table, $arr, $models = null)
	{
		if (!$this->whm) {
			return false;
		}

		$arr['table_name'] = $table;
		/* kangle 会把 acl_url 等文本模型原样序列化进 CDATA。]]> 能闭合该段，
		 * 在站点 access.xml 中注入新的 chain/mark 模型（例如节点侧代理），而文件
		 * 管理器本来禁止租户修改这份 root 配置。该终止符无法作为文本安全表示，
		 * 必须在发起 WHM 写链前拒绝；普通 HTML 与 URL 不受影响。 */
		if ($this->hasCdataTerminator($arr) || $this->hasCdataTerminator($models)) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', $callName);
		$whmCall->multi_param = true;
		$whmCall->addParam('access', $this->access);

		if ($this->vh) {
			$whmCall->addParam('vh', $this->vh);
		}

		foreach ($arr as $k => $v) {
			$whmCall->addParam($k, $v);
		}

		if ($models) {
			foreach ($models as $name => $val) {
				if(strpos($name, '#')) $name = explode('#',$name)[0];
				if (isset($val[0])) {
					foreach ($val as $v) {
						$this->setModel($whmCall, $name, $v);
					}
				}
				else {
					$this->setModel($whmCall, $name, $val);
				}
			}
		}

		$result = $this->whm->call($whmCall);
		if (!$result || $result->getCode() != 200) {
			return false;
		}

		return true;
	}

	private function hasCdataTerminator($value)
	{
		if (is_array($value)) {
			foreach ($value as $item) {
				if ($this->hasCdataTerminator($item)) {
					return true;
				}
			}

			return false;
		}

		return is_string($value) && strpos($value, ']]>') !== false;
	}

	private function setModel(&$whmCall, $name, $val)
	{
		$whmCall->addParam('begin_sub_form', $name);

		foreach ($val as $k => $v) {
			$whmCall->addParam($k, $v);
		}

		$whmCall->addParam('end_sub_form', 1);
	}

	public function delChainByName($table, $name)
	{
		$result = $this->call('del_chain', array('table_name' => $table, 'name' => $name));
		if (!$result || $result->getCode() != 200) {
			return false;
		}

		return true;
	}

	public function delChain($table, $id)
	{
		$result = $this->call('del_chain', array('table_name' => $table, 'id' => $id));
		if (!$result || $result->getCode() != 200) {
			return false;
		}

		return true;
	}

	private function call($callname, $arr)
	{
		// makeWhm() 在节点配置缺失时返回 false；原实现直接 ->call() 在 PHP 8
		// 抛致命错误，所有访问控制表操作（防火墙/防盗链）都会 500。
		if (!$this->whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', $callname);
		$whmCall->multi_param = true;
		$whmCall->addParam('access', $this->access);

		if ($this->vh) {
			$whmCall->addParam('vh', $this->vh);
		}

		if ($arr) {
			foreach ($arr as $k => $v) {
				$whmCall->addParam($k, $v);
			}
		}

		return $this->whm->call($whmCall);
	}
}


?>