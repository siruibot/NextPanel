<?php
class DomainsDAO extends DAO
{
	public function __construct()
	{
		parent::__construct();
		$this->MAP_ARR = array('name' => 'name', 'passwd' => 'passwd', 'salt' => 'salt', 'status' => 'status', 'max_record' => 'max_record', 'server' => 'server');
		$this->MAP_TYPE = array('status' => FIELD_TYPE_INT, 'max_record' => FIELD_TYPE_INT, 'passwd' => FIELD_TYPE_MD5);
		$this->_TABLE = 'domains';
		$this->_DBFILE = 'dns';
	}

	public function domainAdd($arr)
	{
		return $this->insert($arr);
	}

	public function domainDel($name)
	{
		return $this->delData($this->getFieldValue2('name', $name));
	}

	public function domainUpdate($name, $arr)
	{
		return $this->update($arr, $this->getFieldValue2('name', $name));
	}

	/**
	 * 恢复被删除的域名行（保留原 passwd 哈希与 salt，zone 发布失败回滚用）。
	 * passwd 已是数据库中的 MD5 哈希，不能走 getFieldValue 的 MD5 分支二次哈希，
	 * 这里按原值转义写回；字段固定白名单。
	 * @param array $row
	 * @return bool
	 */
	public function domainRestore($row)
	{
		if (!is_array($row) || empty($row['name'])) {
			return false;
		}

		$fields = array('name', 'passwd', 'salt', 'status', 'max_record', 'server');
		$cols = array();
		$vals = array();

		foreach ($fields as $f) {
			if (!array_key_exists($f, $row)) {
				continue;
			}

			$cols[] = '`' . $f . '`';

			if ($f === 'status' || $f === 'max_record') {
				$vals[] = intval($row[$f]);
			}
			else {
				$vals[] = '\'' . $this->daddslashes(is_scalar($row[$f]) ? strval($row[$f]) : '') . '\'';
			}
		}

		if (empty($cols)) {
			return false;
		}

		$sql = 'REPLACE INTO ' . $this->_TABLE . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ')';
		return $this->executex($sql) !== false;
	}

	public function domainList($where = null, $fields = null)
	{
		return $this->select($fields, $where);
	}

	/**
	 * 统计域名总数：单行 SQL COUNT(*) 聚合（低负载；查询失败返回 false）。
	 * @return int|false
	 */
	public function domainCount()
	{
		$row = $this->executex('SELECT COUNT(*) AS `count` FROM ' . $this->_TABLE, 'row');

		if (!is_array($row) || !isset($row['count'])) {
			return false;
		}

		return intval($row['count']);
	}

	public function getDomain($arr = array(), $fields = null)
	{
		$where = '';
		$type = 'rows';
		$arr = is_array($arr) ? $arr : array();

		if (!empty($arr['name'])) {
			$where = $this->getFieldValue2('name', $arr['name']);
			$type = 'row';
		}

		return $this->select($fields, $where, $type);
	}

	public function domainPageList($page, $page_count, &$count, $where_arr = null, $order_field = null)
	{
		/* 低负载/安全：域名列表模板只用 name/max_record/server/status，
		 * 旧实现把 passwd 哈希与 salt 也选进 PHP 并赋给模板变量；这里只取必要列。 */
		$fields = array('name', 'status', 'max_record', 'server');

		$where_arr = is_array($where_arr) ? $where_arr : array();

		if (!$order_field) {
			$order_field = 'name';
		}

		/* 多条件用 AND 组合：旧实现后一个条件直接覆盖前一个，同时传 server+name
		 * 时只剩 name 条件。 */
		$conds = array();

		if (isset($where_arr['server']) && $where_arr['server']) {
			$conds[] = $this->getFieldValue2('server', $where_arr['server']);
		}

		if (isset($where_arr['name']) && $where_arr['name']) {
			$conds[] = $this->getFieldValue2('name', $where_arr['name']);
		}

		$where = empty($conds) ? null : implode(' AND ', $conds);

		return $this->selectPage($fields, $where, $order_field, false, $page, $page_count, $count);
	}
}

?>