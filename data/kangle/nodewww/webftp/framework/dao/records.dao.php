<?php
class RecordsDAO extends DAO
{
	public function __construct()
	{
		parent::__construct();
		$this->MAP_ARR = array('id' => 'id', 'domain' => 'domain', 'name' => 'name', 'type' => 'type', 'value' => 'value', 'view' => 'view', 'ttl' => 'ttl', 'status' => 'status', 'prio' => 'prio', 'change_date' => 'change_date');
		$this->MAP_TYPE = array('id' => FIELD_TYPE_AUTO | FIELD_TYPE_INT, 'ttl' => FIELD_TYPE_INT, 'status' => FIELD_TYPE_INT);
		$this->_TABLE = 'records';
		$this->_DBFILE = 'dns';
	}

	public function recordGetCount($domain)
	{
		// domain 来自 DNS API 请求，原实现直接拼进 SQL；改用统一转义函数，
		// 即使上游漏检引号也不会形成注入。
		// 调用方按 max_record 读取计数；原别名 count 与契约不一致，比较时
		// 得到 null，max_record 配额因此永远不会触发。
		$sql = 'select count(domain) as max_record from ' . $this->_TABLE
			. ' where domain=\'' . $this->daddslashes((string) $domain) . '\'';
		return $this->executex($sql, 'row');
	}

	/**
	 * @param array $arr
	 */
	public function recordAdd($arr)
	{
		$arr['change_date'] = time();
		return $this->insert($arr, 'replace');
	}

	/**
	 * 插入解析记录并返回新行 id（写 zone 失败时用于回滚删除）。
	 * @param array $arr
	 * @return int|false
	 */
	public function recordAddGetId($arr)
	{
		$arr['change_date'] = time();

		if (!$this->insert($arr, 'replace')) {
			return false;
		}

		$id = intval($this->getPdo()->lastInsertId());
		return $id > 0 ? $id : false;
	}

	/**
	 * 恢复被删除的解析记录（保留原 id，zone 重写失败回滚用）。
	 * 字段固定白名单取值并通过 getFieldValue 转义，避免拼接注入。
	 * @param array $row
	 * @return bool
	 */
	public function recordRestore($row)
	{
		if (!is_array($row) || empty($row['domain'])) {
			return false;
		}

		$fields = array('id', 'domain', 'name', 'type', 'value', 'view', 'ttl', 'status', 'prio', 'change_date');
		$cols = array();
		$vals = array();

		foreach ($fields as $f) {
			if (!array_key_exists($f, $row)) {
				continue;
			}

			$cols[] = '`' . $f . '`';
			$vals[] = $this->getFieldValue($f, $row[$f]);
		}

		if (empty($cols)) {
			return false;
		}

		$sql = 'REPLACE INTO ' . $this->_TABLE . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ')';
		return $this->executex($sql) !== false;
	}

	/**
	 * @param array $arr
	 */
	public function recordDel($arr = array())
	{
		/* 调用方可能只带 id 或只带 domain，缺键直接读取在 PHP 8 会告警。 */
		$arr = is_array($arr) ? $arr : array();
		// id/domain 均为空时 $where 从未赋值，下面 if ($where) 会告警。
		$where = '';

		if (!empty($arr['id'])) {
			$where = $this->getFieldValue2('id', $arr['id']);

			if (!empty($arr['domain'])) {
				$where .= ' and ' . $this->getFieldValue2('domain', $arr['domain']);
			}
		}
		else {
			if (!empty($arr['domain'])) {
				$where = $this->getFieldValue2('domain', $arr['domain']);

				if (!empty($arr['name'])) {
					$where .= ' and ' . $this->getFieldValue2('name', $arr['name']);
				}
			}
		}

		if ($where) {
			return $this->delData($where);
		}

		return false;
	}

	/**
	 * @param number $id
	 * @param array $arr
	 */
	public function recordUpdate($id, $arr)
	{
		$where = $this->getFieldValue2('id', $id);
		$arr = is_array($arr) ? $arr : array();

		if (!empty($arr['domain'])) {
			$where .= ' and ' . $this->getFieldValue2('domain', $arr['domain']);
		}

		return $this->update($arr, $where);
	}

	/**
	 * 统计解析记录总数：单行 SQL COUNT(*) 聚合（低负载；查询失败返回 false）。
	 * @return int|false
	 */
	public function recordCount()
	{
		$row = $this->executex('SELECT COUNT(*) AS `count` FROM ' . $this->_TABLE, 'row');

		if (!is_array($row) || !isset($row['count'])) {
			return false;
		}

		return intval($row['count']);
	}

	public function recordListByDomain($domain, $any)
	{
		/* 原实现先拼 view，再在 !$any 时插一个 '!'，最终得到
		 * `view!='any'='any'` 这种恒假的链式比较：非 any 视图的解析记录
		 * 永远查不出来，getDomainZones() 生成的 zone 文件因此缺失分视图记录。
		 * 这里按 $any 直接拼完整的比较表达式。 */
		$where = $this->getFieldValue2('domain', $domain);
		$where .= ' AND ' . $this->MAP_ARR['view'] . ($any ? '=\'any\'' : '!=\'any\'');
		return $this->select(null, $where, 'rows');
	}

	/**
	 * @param array $where_arr
	 * @param array $fields
	 */
	public function recordList($where_arr = null, $fields = null)
	{
		$where = null;
		$type = 'rows';
		/* 管理端「重建全部 zone」以 array() 调用，缺 domain 键会告警。 */
		$where_arr = is_array($where_arr) ? $where_arr : array();

		if (!empty($where_arr['domain'])) {
			$where = $this->getFieldValue2('domain', $where_arr['domain']);
			$type = 'rows';
		}

		return $this->select($fields, $where, $type);
	}

	/**
	 * @param array $where_arr
	 */
	public function recordGet($where_arr = array())
	{
		$where = null;
		$type = 'row';
		/* 调用方可能只传 id（recordDel 反查）或只传 domain+name，
		 * 逐项判空避免 PHP 8 未定义下标告警。 */
		$where_arr = is_array($where_arr) ? $where_arr : array();

		if (!empty($where_arr['id'])) {
			$where .= $this->getFieldValue2('id', $where_arr['id']);
		}

		if (!empty($where_arr['domain'])) {
			if ($where) {
				$where .= ' and ';
			}
			else {
				$type = 'rows';
			}

			$where .= $this->getFieldValue2('domain', $where_arr['domain']);

			if (!empty($where_arr['name'])) {
				$where .= ' and ' . $this->getFieldValue2('name', $where_arr['name']);
				$type = 'row';
			}
		}

		return $this->select(null, $where, $type);
	}

	public function recordPageList($page, $page_count, &$count, $where_arr = null, $order_field = null)
	{
		$fields = array('id', 'domain', 'name', 'type', 'value', 'view', 'ttl', 'status', 'prio', 'change_date');

		// count 必须按引用回传给控制器，否则分页总数恒为 0（列表正常但页码显示 0/0）。
		$where_arr = is_array($where_arr) ? $where_arr : array();

		if (!$order_field) {
			$order_field = 'id';
		}

		/* 多条件用 AND 组合：旧实现每个条件都覆盖 $where，同时传 id/domain/view
		 * 时只剩最后一个条件。 */
		$conds = array();

		if (isset($where_arr['id']) && $where_arr['id']) {
			$conds[] = $this->getFieldValue2('id', $where_arr['id']);
		}

		if (isset($where_arr['domain']) && $where_arr['domain']) {
			$conds[] = $this->getFieldValue2('domain', $where_arr['domain']);
		}

		if (isset($where_arr['view']) && $where_arr['view']) {
			$conds[] = $this->getFieldValue2('view', $where_arr['view']);
		}

		$where = empty($conds) ? null : implode(' AND ', $conds);

		return $this->selectPage($fields, $where, $order_field, false, $page, $page_count, $count);
	}
}

?>