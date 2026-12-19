<?php
class ViewsDAO extends DAO
{
	public function __construct()
	{
		parent::__construct();
		$this->MAP_ARR = array('id' => 'id', 'name' => 'name', 'desc' => 'desc', 'key' => 'key');
		$this->MAP_TYPE = array();
		$this->_TABLE = 'views';
		$this->_DBFILE = 'dns';
	}

	public function getView($name)
	{
		return $this->select(null, $this->getFieldValue2('name', $name), 'row');
	}

	public function viewsAdd($arr)
	{
		return $this->insert($arr, 'replace');
	}

	/**
	 * 原子分配主键并新增线路（高并发安全）。
	 *
	 * 控制器原实现先读取全部线路算出 MAX(id)+1，再调用 INSERT OR REPLACE：
	 * 两个管理员并发添加时会算出同一个 next_id，后提交者把先提交者的线路
	 * 静默覆盖（线路数据丢失）。这里改为单条 INSERT ... SELECT，由数据库在
	 * 写锁内计算下一个 id；name 唯一冲突时返回 false 而非覆盖。
	 *
	 * @param array $arr 至少包含 name，可选 desc/key
	 * @return bool
	 */
	public function viewsAddNext($arr)
	{
		if (!is_array($arr)) {
			return false;
		}

		$name = isset($arr['name']) && is_scalar($arr['name']) ? strval($arr['name']) : '';
		$desc = isset($arr['desc']) && is_scalar($arr['desc']) ? strval($arr['desc']) : '';
		$key = isset($arr['key']) && is_scalar($arr['key']) ? strval($arr['key']) : '';

		if ($name === '') {
			return false;
		}

		$sql = 'INSERT INTO ' . $this->_TABLE . ' (`id`,`name`,`desc`,`key`) SELECT '
			. 'COALESCE(MAX(`id`),0)+1,'
			. '\'' . $this->daddslashes($name) . '\','
			. '\'' . $this->daddslashes($desc) . '\','
			. '\'' . $this->daddslashes($key) . '\' FROM ' . $this->_TABLE;

		return $this->executex($sql) !== false;
	}

	public function viewsDel($name = null)
	{
		$where = null;

		if ($name != null) {
			$where = $this->getFieldValue2('name', $name);
		}

		return $this->delData($where);
	}

	/**
	 * 批量新增/替换 DNS 线路（单事务原子提交）。
	 *
	 * sync_init 从主节点同步线路时原逐条 viewsAdd() 自动提交：中途写库失败或
	 * 校验遗漏会让前几条已入库，bindInit 生成的 named.conf 与主节点不一致。
	 * 这里把全部 insert 放进一个事务，任一条失败/异常整体回滚并返回 false；
	 * 事务无法开启时拒绝执行，避免退回无事务的半套写入。
	 *
	 * @param array $views 已校验的线路数组
	 * @return bool
	 */
	public function viewsAddMany($views)
	{
		if (!is_array($views)) {
			return false;
		}

		if (empty($views)) {
			return true;
		}

		try {
			if (!$this->begin()) {
				return false;
			}
		}
		catch (Throwable $e) {
			return false;
		}

		$ok = true;

		try {
			foreach ($views as $view) {
				if (!is_array($view) || $this->viewsAdd($view) === false) {
					$ok = false;
					break;
				}
			}

			if ($ok && $this->commit() === false) {
				$ok = false;
			}
		}
		catch (Throwable $e) {
			$ok = false;
		}

		if (!$ok) {
			try {
				$this->rollback();
			}
			catch (Throwable $e) {
			}
		}

		return $ok;
	}

	/**
	 * 原子替换全部 DNS 线路（外部同步导入用）。
	 *
	 * 原实现先 viewsDel() 再逐条 viewsAdd() 自动提交：中途写库失败会留下空表或
	 * 半套线路，bindInit 随之生成残缺 named.conf。这里放进单事务，delete/任一条
	 * insert/commit 任一步失败都整体回滚并返回 false；事务无法开启时拒绝执行，
	 * 避免退回无事务的「删旧写新」。调用方需先完成数据校验。
	 *
	 * @param array $views 已校验的线路数组
	 * @return bool
	 */
	public function viewsReplace($views)
	{
		if (!is_array($views)) {
			return false;
		}

		try {
			if (!$this->begin()) {
				return false;
			}
		}
		catch (Throwable $e) {
			return false;
		}

		$ok = true;

		try {
			if ($this->viewsDel() === false) {
				$ok = false;
			}

			if ($ok) {
				foreach ($views as $view) {
					if ($this->viewsAdd($view) === false) {
						$ok = false;
						break;
					}
				}
			}

			if ($ok && $this->commit() === false) {
				$ok = false;
			}
		}
		catch (Throwable $e) {
			$ok = false;
		}

		if (!$ok) {
			try {
				$this->rollback();
			}
			catch (Throwable $e) {
			}
		}

		return $ok;
	}

	public function viewsList($where_arr = null, $fields = null)
	{
		$where = '1=1 order by id desc';
		return $this->select($fields, $where, 'rows');
	}

	public function viewChange($name, $arr)
	{
		return $this->update($arr, $this->getFieldValue2('name', $name));
	}

	public function viewUpdate($name, $arr)
	{
		return $this->update($arr, $this->getFieldValue2('name', $name));
	}

	public function viewsPageList($page, $page_count, &$count)
	{
		$fields = array('id', 'name', 'desc', 'key');
		$where = null;
		$order_field = 'name';
		$desc = true;
		return $this->selectPage($fields, $where, $order_field, $desc, $page, $page_count, $count);
	}
}

?>