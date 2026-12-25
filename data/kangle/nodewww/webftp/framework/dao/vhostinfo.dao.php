<?php
class VhostinfoDAO extends DAO
{
	/**
	 * type格式:
	 * 	0,域名,
	 * 	1,自定义错误页面，
	 * 	2，默认首页文件，
	 * 	3，扩展映射，
	 * 	4，别名，为别名时 value有三个值,以,号分开，后面两个默认,0,0即可,例/home/ftp,0,0
	 * 	5，mime_type,
	 * 	7,独立IP端口，
	 * 	100，kangle变量
	 * 	101,easypanel变量
	 * name格式:
	 * 	type=3:
	 * 	例:1,php(1是表示按文件扩展名,后面的PHP表示值)
	 * value格式:
	 * 	type=3:
	 * 	例:1,cmd:php5217,* 解释:1是确认文件存在，*表示允许方法
	 *
	 */
	public function __construct()
	{
		parent::__construct();
		$this->MAP_ARR = array('id' => 'id', 'vhost' => 'vhost', 'type' => 'type', 'name' => 'name', 'value' => 'value');
		$this->MAP_TYPE = array('id' => FIELD_TYPE_INT, 'type' => FIELD_TYPE_INT);
		$this->_TABLE = DBPRE . 'vhost_info';
	}

	public function delNodeCdn($prefix)
	{
		$len = strlen($prefix)+1;
		// 节点名前缀拼进 SQL 字符串，转义单引号防注入/误删。
		$sql = 'delete from ' . $this->_TABLE . ' where substr(`vhost`,0,' . $len . ')=\''
			. $this->daddslashes((string) $prefix) . '\'';
		return $this->executex($sql);
	}

	public function getAll($vhost = null)
	{
		$where = '';

		if ($vhost != null) {
			$where = $this->getFieldValue2('vhost', $vhost);
		}

		return $this->select(null, $where);
	}

	/**
	 * 批量取多个站点的全部附加信息（vhost_info），一次 SQL 分片查询。
	 * 供 CDN 全量同步构建证书/域名载荷时替代逐站点 N+1 查询。
	 *
	 * @param array $vhosts 站点名列表
	 * @return array [vhost => array(row, ...)]；查询失败返回空数组
	 */
	public function getAllMap(array $vhosts)
	{
		$map = array();
		$quoted = array();

		foreach ($vhosts as $vhost) {
			$vhost = is_scalar($vhost) ? strval($vhost) : '';

			if ($vhost === '') {
				continue;
			}

			$quoted[$vhost] = '\'' . $this->daddslashes($vhost) . '\'';
		}

		if (count($quoted) === 0) {
			return $map;
		}

		foreach (array_chunk(array_values($quoted), 500) as $chunk) {
			$where = '`vhost` IN (' . implode(',', $chunk) . ')';
			$rows = $this->select(null, $where, 'rows');

			if (!is_array($rows)) {
				continue;
			}

			foreach ($rows as $row) {
				if (!is_array($row) || !isset($row['vhost'])) {
					continue;
				}

				$vn = strval($row['vhost']);

				if (!isset($map[$vn])) {
					$map[$vn] = array();
				}

				$map[$vn][] = $row;
			}
		}

		return $map;
	}

	public function selectExpireDomain($table, $field)
	{
		// $table / $field 会直接拼进 SQL 结构，必须白名单校验（当前唯一调用方传的是
		// 字面量 'vhost'、'name'；这里收口，防止未来把外部输入透传进来）。
		if (!preg_match('/^[A-Za-z0-9_]+$/', (string) $table)
			|| !preg_match('/^[A-Za-z0-9_]+$/', (string) $field)) {
			return false;
		}

		$sql = 'SELECT DISTINCT ' . $this->_TABLE . '.' . 'vhost as vhost from ' . $this->_TABLE . ' left join ' . $table . ' on ';
		$sql .= $this->_TABLE . '.vhost=' . $table . '.' . $field . ' where ' . $table . '.' . $field . ' is null';
		$ret = $this->executex($sql, 'rows');

		if (!$ret) {
			return false;
		}

		return $ret;
	}

	public function getDomainCount($vhost)
	{
		$sql = 'SELECT COUNT(name) as count FROM ' . $this->_TABLE . ' WHERE ' . $this->getFieldValue2('vhost', $vhost) . ' AND ' . $this->getFieldValue2('type', 0);
		$ret = $this->executex($sql, 'row');

		if (!$ret) {
			return false;
		}

		return $ret['count'];
	}

	public function checkDomainSubdir($vhost, $subdir, $max_subdir, $editing = null)
	{
		$limit = intval($max_subdir);
		if ($limit <= 0) {
			return true;
		}

		// 编辑时只排除当前域名；其它域名共享的旧目录仍占一个名额。
		$where = $this->getFieldValue2('vhost', $vhost) . ' AND `type`=0';
		if ($editing !== null) {
			$where .= ' AND `name`<>' . $this->getFieldValue('name', $editing);
		}
		$sql = 'SELECT COUNT(DISTINCT `value`) AS count, MAX(' . $this->getFieldValue2('value', $subdir)
			. ') AS reused FROM ' . $this->_TABLE . ' WHERE ' . $where;
		$row = $this->executex($sql, 'row');
		return isset($row['count']) && (!empty($row['reused']) || intval($row['count']) < $limit);
	}

	/** 一条查询读取确切域名及关联的主域/各级泛域，区分无记录与查询失败。 */
	public function getDomainBindings($vhost, $domain, $admin)
	{
		$names = array($this->getFieldValue('name', $domain));
		if (!$admin && strncmp($domain, '*.', 2) === 0) {
			$names[] = $this->getFieldValue('name', substr($domain, 2));
		} elseif (!$admin) {
			$parent = $domain;
			while (($dot = strpos($parent, '.')) !== false) {
				$parent = substr($parent, $dot + 1);
				if (strpos($parent, '.') === false) break;
				$names[] = $this->getFieldValue('name', '*.' . $parent);
			}
		}
		$where = '`type`=0 AND `name` IN (' . implode(',', $names) . ')';
		// 管理员通配占位只在本站内判断是否已绑定。
		if ($domain === '*') {
			$where .= ' AND ' . $this->getFieldValue2('vhost', $vhost);
		}
		return $this->select(array('name', 'vhost', 'value'), $where, 'rows');
	}

	public function findDomain($domain, $vhost = null)
	{
		$where = $this->getFieldValue2('name', $domain) . ' AND ' . $this->getFieldValue2('type', 0);

		if ($vhost != null) {
			$where .= ' AND ' . $this->getFieldValue2('vhost', $vhost);
		}

		return $this->getData2(array('vhost'), $where, 'row');
	}

	public function delAllInfo($vhost)
	{
		return $this->delData($this->getFieldValue2('vhost', $vhost));
	}

	/**
	 * 重建站点独立 IP/端口绑定（vhost_info type=7）。
	 *
	 * 原实现先删旧绑定再逐条 addInfo 自动提交，且没有任何返回值：中途写库失败
	 * 会留下缺失/半套端口绑定，cdnSlave 等调用方 `if (!daocall(...))` 更是永远
	 * 收到 null 被误判失败（同步完又回滚删除整个站点信息）。这里把删除+重建放入
	 * 单事务，任一步失败回滚并返回 false；事务不可用时退回逐条执行但仍按真实
	 * 写入结果返回 bool。
	 *
	 * @return bool
	 */
	public function addBind($vhost, $ip, $port)
	{
		$ip = trim(strval($ip));
		$port = trim(strval($port));
		$binds = array();

		if ($port != '' || $ip != '') {
			if ($port != '') {
				$ports = explode(',', $port);
			}

			if (empty($ports) || count($ports) == 0) {
				$binds[] = '!' . $ip . ':80';
			}
			else {
				if ($ip == '') {
					$ip = '*';
				}

				foreach ($ports as $p) {
					$p = trim($p);

					if ($p === '') {
						continue;
					}

					$binds[] = '!' . $ip . ':' . $p;
				}
			}
		}

		$in_tx = false;

		try {
			$in_tx = (bool) $this->begin();
		}
		catch (Throwable $e) {
			$in_tx = false;
		}

		$ok = true;

		try {
			if ($this->delData($this->getFieldValue2('vhost', $vhost) . ' AND ' . $this->getFieldValue2('type', 7)) === false) {
				$ok = false;
			}

			if ($ok) {
				foreach ($binds as $bind) {
					if ($this->addInfo($vhost, $bind, 7, '') === false) {
						$ok = false;
						break;
					}
				}
			}

			if ($in_tx && $ok) {
				if ($this->commit() === false) {
					$ok = false;
				}
			}
		}
		catch (Throwable $e) {
			$ok = false;
		}

		if ($in_tx && !$ok) {
			try {
				$this->rollback();
			}
			catch (Throwable $e) {
			}
		}

		return $ok;
	}

	public function delInfo($vhost, $name, $type, $value)
	{
		$where = $this->getFieldValue2('vhost', $vhost);
		$where .= ' AND ' . $this->getFieldValue2('type', $type);
		$where .= ' AND ' . $this->getFieldValue2('name', $name);

		if ($value != null) {
			$where .= ' AND ' . $this->getFieldValue2('value', $value);
		}

		return $this->delData($where);
	}

	public function addInfo($vhost, $name, $type, $value, $multi = true, $id = 1000)
	{
		if (!$multi) {
			$this->delInfo($vhost, $name, $type, null);
		}

		return $this->insert(array('vhost' => $vhost, 'name' => $name, 'type' => $type, 'value' => $value, 'id' => $id));
	}

	public function getInfo($vhost, $type = null, $name = null)
	{
		$where = $this->getFieldValue2('vhost', $vhost);

		// type=0 是「域名绑定」这一合法类型，必须用严格空值判断；
		// 旧实现 `if ($type)` 把 0 当假跳过过滤，传 0 会返回该 vhost 全部类型的同名行。
		if ($name !== null && $name !== '') {
			$where .= ' AND ' . $this->getFieldValue2('name', $name);
		}

		if ($type !== null && $type !== '') {
			$where .= ' AND ' . $this->getFieldValue2('type', $type);
		}

		return $this->getData2(array('name', 'type', 'value'), $where);
	}

	public function getMap($vhost, $value)
	{
		return $this->select('', $this->getFieldValue2('vhost', $vhost) . ' AND ' . $this->getFieldValue2('type', 3) . ' AND ' . $this->getFieldValue2('value', $value), 'rows', 'id');
	}

	public function updateInfo($vhost, $name, $arr, $type = 0)
	{
		$where = $this->getFieldValue2('vhost', $vhost);
		$where .= ' and ' . $this->getFieldValue2('type', $type);
		$where .= ' and ' . $this->getFieldValue2('name', $name);
		return $this->update($arr, $where);
	}

	public function getDomainPage($vhost, $offset, $limit)
	{
		$where = $this->getFieldValue2('vhost', $vhost) . ' AND ' . $this->getFieldValue2('type', 0);
		// vhost_info.id 默认 1000，并不唯一。按 SQLite 行号保持绑定顺序。
		$sql = 'SELECT name, value FROM ' . $this->_TABLE . ' WHERE ' . $where
			. ' ORDER BY rowid ASC LIMIT ' . max(1, min(100, intval($limit))) . ' OFFSET ' . max(0, intval($offset));
		return $this->executex($sql, 'rows');
	}

	public function getDomain($vhost)
	{
		$where = $this->getFieldValue2('vhost', $vhost) . ' AND ' . $this->getFieldValue2('type', 0);
		return $this->getData2(array('name', 'value'), $where);
	}

	/**
	 * 批量取多个站点的域名（type=0），一次 SQL 查询，避免逐站点查询的 N+1。
	 *
	 * @param array $vhosts 站点名列表
	 * @return array [vhost => array(0 => array('vhost'=>..,'name'=>..,'value'=>..), ...)]
	 */
	public function getDomainMap(array $vhosts)
	{
		$map = array();
		$quoted = array();

		foreach ($vhosts as $vhost) {
			$vhost = is_scalar($vhost) ? strval($vhost) : '';

			if ($vhost === '') {
				continue;
			}

			$quoted[$vhost] = '\'' . $this->daddslashes($vhost) . '\'';
		}

		if (count($quoted) === 0) {
			return $map;
		}

		/* 单条 SQL 的变量数有限，按 500 个站点分片，兼顾大集群。 */
		foreach (array_chunk(array_values($quoted), 500) as $chunk) {
			$where = '`vhost` IN (' . implode(',', $chunk) . ') AND ' . $this->getFieldValue2('type', 0);
			$rows = $this->select(array('vhost', 'name', 'value'), $where, 'rows');

			if (!is_array($rows)) {
				continue;
			}

			foreach ($rows as $row) {
				if (!is_array($row) || !isset($row['vhost'])) {
					continue;
				}

				$map[strval($row['vhost'])][] = $row;
			}
		}

		return $map;
	}

	public function delDomain($vhost, $domain)
	{
		$where = $this->getFieldValue2('vhost', $vhost) . ' AND ' . $this->getFieldValue2('type', 0);
		$where .= ' AND ';
		$where .= $this->getFieldValue2('name', $domain);
		return $this->delData($where);
	}

	/**
	 * addtime 2013,4,9
	 * @param unknown_type $arr
	 * @return Ambigous <boolean, PDOStatement>
	 */
	public function add($arr)
	{
		return $this->insert($arr);
	}

	/**
	 * addtime 2013,4,9
	 * @param unknown_type $arr
	 * @return boolean
	 */
	public function del($arr)
	{
		if (!$arr) {
			return false;
		}

		$where = '';

		foreach ($arr as $key => $value) {
			if ($where != '') {
				$where .= ' and ';
			}

			$where .= $this->getFieldValue2($key, $value);
		}

		if (!$where) {
			return false;
		}

		return $this->delData($where);
	}

	/**
	 * addtime 2013,4,9
	 * @param unknown_type $where_arr
	 * @param unknown_type $type
	 * @param unknown_type $fields
	 * @param unknown_type $where
	 * @return Ambigous <boolean, PDOStatement>
	 */
	public function get($where_arr, $type, $fields, $where)
	{
		if (!$where) {
			$where = '';

			foreach ($where_arr as $key => $value) {
				if ($where != '') {
					$where .= ' and ';
				}

				$where .= $this->getFieldValue2($key, $value);
			}
		}

		return $this->select($fields, $where, $type);
	}

	/**
	 * addtime 2013,4,9
	 * @param unknown_type $where
	 * @param unknown_type $arr
	 * @return Ambigous <boolean, PDOStatement>
	 */
	public function set($where, $arr)
	{
		if (is_array($where)) {
			$wherestr = '';

			foreach ($where as $key => $value) {
				if ($wherestr != '') {
					$wherestr .= ' and ';
				}

				$wherestr .= $this->getFieldValue2($key, $value);
			}
		}
		else {
			$wherestr = $where;
		}

		return $this->update($arr, $wherestr);
	}
}

?>