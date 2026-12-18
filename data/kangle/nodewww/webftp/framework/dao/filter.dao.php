<?php
class FilterDAO extends DAO
{
	public function __construct()
	{
		parent::__construct();
		$this->MAP_ARR = array('value' => 'value');
		$this->_TABLE = DBPRE . 'filter';
	}

	public function add($value)
	{
		$arr['value'] = $value;
		return $this->insert($arr);
	}

	/**
	 * 单事务批量写入关键词。
	 *
	 * 批量导入原先逐条 insert 自动提交：N 条关键词产生 N 次 SQLite 写事务与
	 * WAL sync，高并发下长时间占用写锁。合并为一次事务后要么全部成功要么整体
	 * 回滚；任一条非字符串或写入失败都返回 false。
	 */
	public function addMany($values)
	{
		if (!is_array($values) || count($values) === 0) {
			return false;
		}

		$in_tx = false;

		try {
			$in_tx = (bool) $this->begin();

			if (!$in_tx) {
				return false;
			}

			foreach ($values as $value) {
				if (!is_string($value) || !$this->insert(array('value' => $value))) {
					$this->safeRollback($in_tx);
					return false;
				}
			}

			if (!$this->commit()) {
				$this->safeRollback($in_tx);
				return false;
			}

			return true;
		}
		catch (Throwable $e) {
			$this->safeRollback($in_tx);
			return false;
		}
	}

	/**
	 * 单事务用 $values 整体替换过滤表（失败回滚恢复旧关键词用）。
	 * 允许空数组：表示旧状态没有任何关键词，需清空表。
	 */
	public function replaceAll($values)
	{
		if (!is_array($values)) {
			return false;
		}

		$in_tx = false;

		try {
			$in_tx = (bool) $this->begin();

			if (!$in_tx) {
				return false;
			}

			if ($this->delData(null) === false) {
				$this->safeRollback($in_tx);
				return false;
			}

			foreach ($values as $value) {
				if (!is_string($value) || !$this->insert(array('value' => $value))) {
					$this->safeRollback($in_tx);
					return false;
				}
			}

			if (!$this->commit()) {
				$this->safeRollback($in_tx);
				return false;
			}

			return true;
		}
		catch (Throwable $e) {
			$this->safeRollback($in_tx);
			return false;
		}
	}

	private function safeRollback($in_tx)
	{
		if (!$in_tx) {
			return;
		}

		try {
			$this->rollback();
		}
		catch (Throwable $e) {
		}
	}

	public function clear()
	{
		return $this->delData(null);
	}

	public function listFilter()
	{
		return $this->select(null);
	}
}

?>