<?php
class Flow
{
	private $pdo;

	public function __construct($db)
	{
		$file = $GLOBALS['safe_dir'] . $db;
		$exsit = file_exists($file);
		$dsn = 'sqlite:' . $file;
		// 流量库损坏 / 目录不可写时 new PDO 抛异常，原实现让统计页直接 500。
		// 本类各方法已按 is_object($this->pdo) 判空，这里降级为「无流量数据」。
		$this->pdo = false;

		try {
			$this->pdo = new PDO($dsn);
			/* 本类 upgrade()/getMonthFlow() 等全按 prepare()/query() 返回 false
			 * 判错（`$st === false`）。PHP 8 的 PDO 默认 ERRMODE_EXCEPTION，
			 * flow.db 内容损坏（file is not a database）或表缺失时，构造函数里的
			 * upgrade() 会先抛 PDOException，统计页/用户首页直接 500，false 分支
			 * 永远走不到。显式静默，按「无流量数据」降级。 */
			$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
			/* 并发/低负载：流量库由站点/后台页面并发读、CDN 同步与流量 cron 高频写。
			 * busy_timeout 避免瞬时写锁直接返回 database is locked；WAL 让读写互不阻塞；
			 * synchronous=NORMAL 在高频计数写入下显著减少 fsync，掉电最多丢最后几秒统计，
			 * 不影响库完整性（流量统计可容忍）。 */
			$this->pdo->exec('PRAGMA busy_timeout = 5000');
			$this->pdo->exec('PRAGMA journal_mode = WAL');
			$this->pdo->exec('PRAGMA synchronous = NORMAL');
		}
		catch (Exception $e) {
			$GLOBALS['last_error'] = '流量数据库不可用：' . $e->getMessage();
			return;
		}

		if (!$exsit) {
			$this->init();
			return NULL;
		}

		$this->upgrade();
	}

	/**
	 * 流量排名
	 * @param  $table
	 * @param  $t
	 * @param $count 查询条数
	 */
	public function getAll($table, $t, $count, $offset = 0)
	{
		/* 表名是 SQL 结构的一部分，不能参数化，必须白名单；其余值取整后拼接。
		 * 旧实现在未知表名时落入 default 留下残缺 SQL（from  = ...）再去查询，
		 * 既产生一次无效查询也掩盖调用方传错表名。 */
		static $tables = array('flow_hour' => true, 'flow_day' => true, 'flow_month' => true);
		$table = (string) $table;

		if (!isset($tables[$table])) {
			return false;
		}

		$t = intval($t);

		if ($t <= 0) {
			trigger_error('时间格式不正确');
			return false;
		}

		$count = intval($count);

		if ($count < 1) {
			$count = 25;
		}

		if (!is_object($this->pdo)) {
			return false;
		}

		$sql = 'SELECT flow/1024 as flow,flow_cache/1024 as flow_cache ,name as name , t as t from '
			. $table . ' where t = ' . $t . ' order by flow desc limit ' . intval($offset) . ',' . $count;

		if ($result = $this->pdo->query($sql)) {
			return $result->fetchAll(PDO::FETCH_ASSOC);
		}

		return false;
	}

	/**
	 * 统计某时间片内的流量条目总数（分页用）。
	 */
	public function countAll($table, $t)
	{
		static $tables = array('flow_hour' => true, 'flow_day' => true, 'flow_month' => true);
		$table = (string) $table;
		$t = intval($t);

		if (!isset($tables[$table]) || $t <= 0 || !is_object($this->pdo)) {
			return 0;
		}

		$result = $this->pdo->query('SELECT count(*) as c from ' . $table . ' where t = ' . $t);

		if ($result) {
			$row = $result->fetch(PDO::FETCH_ASSOC);
			return is_array($row) && isset($row['c']) ? intval($row['c']) : 0;
		}

		return 0;
	}

	/**
	 * 取得流量,流量图
	 * @param  $table (flow_hour,flow_day,flow_month)
	 * @param  $name
	 * @param  $t
	 */
	public function getFlow($table, $name, $t)
	{
		static $tables = array('flow_hour' => true, 'flow_day' => true, 'flow_month' => true);

		if (!isset($tables[$table]) || !is_object($this->pdo)) {
			return false;
		}

		// 表名走白名单（SQL 结构不可参数化），name/t 一律预处理，避免引号注入。
		$sql = 'SELECT flow as flow,flow_cache as flow_cache , t as t from ' . $table . ' WHERE name=?';
		$params = array((string) $name);

		switch ($table) {
		case 'flow_day':
			$sql .= ' AND t>=? order by t desc limit 31';
			$params[] = (string) $t;
			break;

		case 'flow_month':
			$sql .= ' order by t desc limit 12';
			break;

		case 'flow_hour':
			$sql .= ' AND t>=? order by t desc limit 24';
			$params[] = (string) $t;
			break;
		}

		$st = $this->pdo->prepare($sql);

		if ($st === false) {
			return false;
		}

		if (!$st->execute($params)) {
			return false;
		}
		return $st->fetchAll(PDO::FETCH_ASSOC);
	}

	/**
	 * 得到一个虚拟主机的月流量,返回M
	 * @param $name
	 * @param $t
	 * @return mixed|boolean
	 */
	public function getMonthFlow($name, $t)
	{
		if (!is_object($this->pdo)) {
			return false;
		}

		$st = $this->pdo->prepare('select flow/1024 as flow ,flow_cache/1024 as flow_cache,name as name from flow_month where name=? AND t=?');

		if ($st === false) {
			return false;
		}

		$st->execute(array((string) $name, intval($t)));
		return $st->fetch(PDO::FETCH_ASSOC);
	}

	/**
	 * 取得所有时间为本月的流量
	 * Enter description here ...
	 * @param unknown_type $table
	 * @param unknown_type $t
	 */
	public function getListflow($table, $t)
	{
		// 表名是 SQL 结构的一部分，必须白名单；t 统一取整，避免拼接注入。
		static $tables = array('flow_hour' => true, 'flow_day' => true, 'flow_month' => true);
		$table = (string) $table;

		if (!isset($tables[$table])) {
			return false;
		}

		$t = intval($t);
		$sql = 'select flow/1024 as flow ,flow_cache/1024 as flow_cache,name as name from ' . $table . ' where t=' . $t;
		$result = false;

		if (is_object($this->pdo)) {
			$result = $this->pdo->query($sql);
		}

		if ($result) {
			return $result->fetchAll(PDO::FETCH_ASSOC);
		}

		return false;
	}

	/**
	 * 增加流量
	 * @param $table (flow_hour,flow_day,flow_month)
	 * @param $name
	 * @param $t
	 * @param $flow
	 */
	public function addFlow($table, $name, $t, $flow, $flow_cache = 0)
	{
		// 表名是 SQL 结构的一部分，不能参数化，必须白名单；其余值全部走预处理。
		static $tables = array('flow_hour' => true, 'flow_day' => true, 'flow_month' => true);
		$table = (string) $table;

		if (!isset($tables[$table])) {
			return false;
		}

		$flow = intval($flow);
		$flow_cache = intval($flow_cache);

		/* 与本类其它方法同一契约：flow.db 打不开时构造函数把 pdo 置为 false，
		 * 直接解引用会在 PHP 8 抛 Error（Call to a member function prepare()
		 * on false）。addFlow() 由 CDN 同步 / 流量 cron 调用，这类请求不应
		 * 因流量库不可用而 500，按「本轮无流量可写」静默返回。 */
		if (!is_object($this->pdo)) {
			return false;
		}

		/* 并发安全：旧实现先 UPDATE，rowCount=0 再 INSERT；两个并发 cron 同时写入
		 * 同一新 (name,t) 时会同时走 INSERT，一个命中主键冲突丢计数。改为先
		 * INSERT OR IGNORE 保证行存在，再原子累加，两个并发写都能落到同一行。 */
		$st = $this->pdo->prepare('INSERT OR IGNORE INTO ' . $table . ' (name,t,flow,flow_cache) VALUES (?,?,0,0)');
		if ($st === false) {
			return false;
		}
		if (!$st->execute(array((string) $name, (string) $t))) {
			return false;
		}

		$st = $this->pdo->prepare('UPDATE ' . $table . ' SET flow=flow+?,flow_cache=flow_cache+? WHERE name=? AND t=?');
		if ($st === false) {
			return false;
		}

		return $st->execute(array($flow, $flow_cache, (string) $name, (string) $t));
	}

	private function init()
	{
		$init_sql = array("CREATE TABLE [flow_hour] (\r\n\t\t\t\t[name] VARCHAR(255)  NULL,\r\n\t\t\t\t[t] VARCHAR(10)  NULL,\r\n\t\t\t\t[flow] INTEGER  NULL,\r\n\t\t\t\t[flow_cache] INTEGER  NULL,\r\n\t\t\t\tPRIMARY KEY ([name],[t])\r\n\t\t);", "CREATE TABLE [flow_day] (\r\n\t\t\t\t[name] VARCHAR(255)  NULL,\r\n\t\t\t\t[t] VARCHAR(8)  NULL,\r\n\t\t\t\t[flow] INTEGER  NULL,\r\n\t\t\t\t[flow_cache] INTEGER  NULL,\r\n\t\t\t\tPRIMARY KEY ([name],[t])\r\n\t\t);", "CREATE TABLE [flow_month] (\r\n\t\t\t\t[name] VARCHAR(255)  NULL,\r\n\t\t\t\t[t] VARCHAR(6)  NULL,\r\n\t\t\t\t[flow] INTEGER  NULL,\r\n\t\t\t\t[flow_cache] INTEGER  NULL,\r\n\t\t\t\tPRIMARY KEY ([name],[t])\r\n\t\t);");

		$ok = true;

		foreach ($init_sql as $sql) {
			if ($this->pdo->exec($sql) === false) {
				$ok = false;
			}
		}

		$indexes = array('flow_hour' => 'idx_flow_hour_t', 'flow_day' => 'idx_flow_day_t', 'flow_month' => 'idx_flow_month_t');

		foreach ($indexes as $table => $index) {
			if ($this->pdo->exec('CREATE INDEX IF NOT EXISTS ' . $index . ' ON ' . $table . '(t)') === false) {
				$ok = false;
			}
		}

		// 低负载：新建库结构已是最新，写入结构版本避免后续每次打开都跑 3 次 PRAGMA table_info。
		if ($ok) {
			$this->pdo->exec('PRAGMA user_version = 2');
		}

		return true;
	}

	private function upgrade()
	{
		/* 原实现每次构造都无条件 ALTER ADD COLUMN flow_cache：
		 * init() 建表时已经包含该列，第二次打开页面起就会抛
		 * "duplicate column name: flow_cache"（PDO 8.0 起默认抛异常），
		 * 流量统计与用户首页（getCurrentMonthFlow）随之 500。
		 * 这里按 PRAGMA 结果只补真正缺失的列，保持对旧库的升级能力。
		 *
		 * 低负载：先读 PRAGMA user_version（1 次查询），>= 2 说明结构已是
		 * 最新，直接返回，省掉每次打开流量库的 3 次 PRAGMA table_info。
		 * 版本 2：三张流量表按 t 建索引，getAll/getListflow 按时间桶查询
		 * 不再全表扫描（写入侧仅多维护 3 个小索引）。 */
		$ver = 0;
		$st = $this->pdo->query('PRAGMA user_version');

		if ($st !== false) {
			$v = $st->fetchColumn();

			if ($v !== false && $v !== null) {
				$ver = intval($v);
			}
		}

		if ($ver >= 2) {
			return true;
		}

		$tables = array('flow_hour', 'flow_day', 'flow_month');
		$schema_ok = true;

		if ($ver < 1) {
			foreach ($tables as $table) {
				$st = $this->pdo->query('PRAGMA table_info(' . $table . ')');

				if ($st === false) {
					$schema_ok = false;
					continue;
				}

				$has_cache = false;

				foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
					if (isset($row['name']) && $row['name'] === 'flow_cache') {
						$has_cache = true;
						break;
					}
				}

				if (!$has_cache) {
					if ($this->pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN flow_cache INTEGER NULL DEFAULT 0') === false) {
						$schema_ok = false;
					}
				}
			}
		}

		if ($schema_ok) {
			$indexes = array('flow_hour' => 'idx_flow_hour_t', 'flow_day' => 'idx_flow_day_t', 'flow_month' => 'idx_flow_month_t');

			foreach ($indexes as $table => $index) {
				if ($this->pdo->exec('CREATE INDEX IF NOT EXISTS ' . $index . ' ON ' . $table . '(t)') === false) {
					$schema_ok = false;
				}
			}
		}

		if ($schema_ok) {
			$this->pdo->exec('PRAGMA user_version = 2');
		}

		return true;
	}

	/**
	 * 清除60天以前的数据
	 * @return boolean
	 */
	public function clean()
	{
		// 同 addFlow()：pdo=false 时 exec() 解引用会抛 Error，清理旧数据失败
		// 不应中断 CDN 同步/流量写入，按「无可清理数据」降级。
		if (!is_object($this->pdo)) {
			return false;
		}

		$t = date('YmdH', time() - 60 * 86400);
		$month = substr($t, 0, 6);
		$day = substr($t, 0, 8);
		$hour = $t;
		$deletes = array(
			'DELETE FROM flow_hour WHERE t<\'' . $hour . '\'',
			'DELETE FROM flow_day  WHERE t<\'' . $day . '\'',
			'DELETE FROM flow_month WHERE t<\'' . $month . '\'',
		);

		/* 显式事务 + 任一步失败即回滚，避免中途失败留下未提交事务继续占写锁。 */
		try {
			if ($this->pdo->beginTransaction() === false) {
				return false;
			}
		}
		catch (Throwable $e) {
			return false;
		}

		foreach ($deletes as $sql) {
			if ($this->pdo->exec($sql) === false) {
				try {
					$this->pdo->rollBack();
				}
				catch (Throwable $e) {
				}

				return false;
			}
		}

		try {
			if ($this->pdo->commit() === false) {
				$this->pdo->rollBack();
				return false;
			}
		}
		catch (Throwable $e) {
			try {
				$this->pdo->rollBack();
			}
			catch (Throwable $ignored) {
			}

			return false;
		}

		return true;
	}

	public function getPdo()
	{
		return $this->pdo;
	}
}


?>