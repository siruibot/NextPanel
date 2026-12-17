<?php
class SettingDAO extends DAO
{
	/* 请求级缓存：登录页、备份页等一次请求内会多次 getAll()/get()，原实现每次
	 * 都重新 SELECT 整张设置表。静态属性只在当前 PHP 请求内有效，不会跨请求
	 * 串数据；所有写入都会清空缓存，保证同一请求内「写后读」一致。 */
	private static $all_cache = null;

	public function __construct()
	{
		parent::__construct();
		$this->MAP_ARR = array('name' => 'name', 'value' => 'value');
		$this->MAP_TYPE = array();
		$this->_TABLE = DBPRE . 'setting';
	}

	public function add($name, $value)
	{
		$arr['name'] = $name;
		$arr['value'] = $value;
		self::$all_cache = null;
		return $this->insert($arr, 'REPLACE');
	}

	/**
	 * 批量写入设置（单事务原子提交）。
	 *
	 * 备份/远程备份/安全/健康探测/节点设置页会一次写多项配置；旧实现逐项
	 * add() 自动提交，第 N 项失败时前 N-1 项已生效形成半套配置，且每项一次
	 * SQLite 提交。这里整批放入一个事务：任一项失败回滚全部；数据库不支持
	 * 事务时退回逐项写入。
	 *
	 * @param array $settings name => value
	 * @return true|string true 表示全部成功；失败返回失败项键名；提交失败返回 '__commit__'
	 */
	public function addMany($settings)
	{
		if (!is_array($settings) || empty($settings)) {
			return true;
		}

		$in_tx = false;

		try {
			$in_tx = (bool) $this->begin();
		}
		catch (Throwable $e) {
			$in_tx = false;
		}

		$failed = '';

		foreach ($settings as $name => $value) {
			if (!$this->add($name, $value)) {
				$failed = strval($name);
				break;
			}
		}

		if ($in_tx) {
			if ($failed === '') {
				try {
					if ($this->commit() === false) {
						$failed = '__commit__';
					}
				}
				catch (Throwable $e) {
					$failed = '__commit__';
				}
			}

			if ($failed !== '') {
				try {
					$this->rollback();
				}
				catch (Throwable $e) {
				}
			}
		}

		return $failed === '' ? true : $failed;
	}

	public function get($name)
	{
		/* 低负载优化：首次 get() 就把整张小表读入请求级缓存，后续同请求内
		 * view_dir / title / geo 缓存 / 登录开关等多次 get() 不再逐条 SELECT。
		 * 设置表规模很小（数十行以内），一次全表读取比多次单行查询更省。 */
		if (self::$all_cache === null) {
			$this->getAll();
		}

		return isset(self::$all_cache[$name]) ? self::$all_cache[$name] : null;
	}

	/**
	 * 插入值需要叠加的字段
	 * $value int
	 * @param string $name
	 * @param int $value
	 */
	public function _setStackValue($name, $value)
	{
		// value 语义是整数增量；name 拼入字符串条件，统一转义/取整，避免调用方
		// 传入未过滤数据形成注入或把非数字写入计数列。
		$value = intval($value);
		self::$all_cache = null;
		$name_sql = '\'' . $this->daddslashes((string) $name) . '\'';
		/* 高并发原子自增：先 INSERT OR IGNORE 确保行存在，再执行 value=value+N。
		 * 旧实现先 SELECT 再决定 INSERT/UPDATE，两个并发请求同时看到“行不存在”会
		 * 同时 INSERT，触发唯一约束失败并丢失一次累加。SQLite 下两条语句均为原子
		 * 写操作，UPDATE 自身累加不依赖读出的旧值，天然避免丢更新。 */
		$sql = 'insert or ignore into ' . $this->_TABLE . ' (`name`,`value`) values (' . $name_sql . ',0)';
		if ($this->executex($sql) === false) {
			return false;
		}

		$sql = 'update ' . $this->_TABLE . ' set `value`=`value`+' . $value . ' where name=' . $name_sql;
		return $this->executex($sql) !== false;
	}

	public function getAll()
	{
		if (self::$all_cache !== null) {
			return self::$all_cache;
		}

		$list = $this->getData();
		$arr = array();

		/* 设置表为空（全新安装、升级首次请求）时返回空数组而不是 null：
		 * 29 处调用方都直接 $setting['x'] 取值，null 会在 PHP 8 触发
		 * "Trying to access array offset on null"，登录页/备份页等入口白屏告警。 */
		if (!$list) {
			self::$all_cache = $arr;
			return $arr;
		}

		foreach ($list as $item) {
			$arr[$item['name']] = $item['value'];
		}

		self::$all_cache = $arr;
		return $arr;
	}
}

?>