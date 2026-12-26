<?php
/**
 * certtask.dao.php —— 证书分发任务数据访问层
 *
 * 表：cert_task（任务表，vhost+node 一行，UNIQUE 保幂等）与
 *     cert_task_log（执行日志表，按 task_id 关联）。
 * 库：面板业务库 SQLite（$GLOBALS['safe_dir'].'vhs.db'，_DBFILE 沿用父类 'vhs'）。
 *
 * 表结构正式来源是 admin/control/upgrade.sql（集成步追加，见
 * .temp/integration/cert-renewal-cdn-distribution.md）；这里保留 ensureTable()
 * 运行时 CREATE TABLE IF NOT EXISTS 兜底（与 audit.dao.php 同一模式），
 * 保证「升级 SQL 尚未重放」的窗口内引擎与界面也不至于致命。
 */
class CerttaskDAO extends DAO
{
	private $log_table;

	public function __construct()
	{
		parent::__construct();
		$pre = defined('DBPRE') ? DBPRE : '';
		$this->MAP_ARR = array(
			'id'       => 'id',
			'vhost'    => 'vhost',
			'node'     => 'node',
			'type'     => 'type',
			'status'   => 'status',
			'retry'    => 'retry',
			'next_run' => 'next_run',
			'error'    => 'error',
			'ctime'    => 'ctime',
			'mtime'    => 'mtime',
		);
		$this->MAP_TYPE = array(
			'id'       => FIELD_TYPE_AUTO | FIELD_TYPE_INT,
			'retry'    => FIELD_TYPE_INT,
			'next_run' => FIELD_TYPE_INT,
			'ctime'    => FIELD_TYPE_INT,
			'mtime'    => FIELD_TYPE_INT,
		);
		$this->_TABLE = $pre . 'cert_task';
		$this->log_table = $pre . 'cert_task_log';
	}

	/**
	 * 兜底建表（幂等，每请求最多执行一次）
	 *
	 * @return bool 两张表都可用返回 true
	 */
	public function ensureTable()
	{
		static $done = null;

		if ($done !== null) {
			return $done;
		}

		$done = false;
		$t = $this->_TABLE;
		$lt = $this->log_table;

		/* 低负载：先用只读 PRAGMA 检查两张表列与索引齐全，齐全时零 DDL
		 * 直接返回，避免证书任务扫描/页面每次请求都拿 SQLite schema 写锁。 */
		$schema_ok = true;
		$dueReady = false;

		try {
			$need_cols = array(
				$t => array('id', 'vhost', 'node', 'type', 'status', 'retry', 'next_run', 'error', 'ctime', 'mtime'),
				$lt => array('id', 'task_id', 'ts', 'level', 'msg'),
			);

			foreach ($need_cols as $table => $cols) {
				$info = $this->executex('PRAGMA table_info(' . $table . ')', 'rows');

				if (!is_array($info) || empty($info)) {
					$schema_ok = false;
					break;
				}

				$have = array();

				foreach ($info as $col) {
					if (is_array($col) && isset($col['name']) && is_scalar($col['name'])) {
						$have[strval($col['name'])] = true;
					}
				}

				foreach ($cols as $need) {
					if (!isset($have[$need])) {
						$schema_ok = false;
						break 2;
					}
				}
			}

			if ($schema_ok) {
				$need_idx = array(
					$t => array('idx_certtask_vhost_node', 'idx_certtask_status_run'),
					$lt => array('idx_certtasklog_task'),
				);

				foreach ($need_idx as $table => $wanted) {
					$idx_rows = $this->executex('PRAGMA index_list(' . $table . ')', 'rows');

					if (!is_array($idx_rows)) {
						$schema_ok = false;
						break;
					}

					$idx_names = array();

					foreach ($idx_rows as $row) {
						if (is_array($row) && isset($row['name']) && is_scalar($row['name'])) {
							$idx_names[strtolower(strval($row['name']))] = true;
						}
					}

					if ($table === $t) {
						$dueReady = isset($idx_names['idx_certtask_due']);
					}
					foreach ($wanted as $idx) {
						if (!isset($idx_names[$idx])) {
							$schema_ok = false;
							break 2;
						}
					}
				}
			}
		}
		catch (Throwable $e) {
			$schema_ok = false;
		}

		$sqls = $schema_ok ? array() : array(
			'CREATE TABLE IF NOT EXISTS ' . $t . ' (' .
				'id INTEGER PRIMARY KEY AUTOINCREMENT,' .
				'vhost TEXT NOT NULL,' .
				'node TEXT NOT NULL,' .
				'type TEXT NOT NULL DEFAULT \'cert\',' .
				'status TEXT NOT NULL DEFAULT \'pending\',' .
				'retry INTEGER NOT NULL DEFAULT 0,' .
				'next_run INTEGER NOT NULL DEFAULT 0,' .
				'error TEXT,' .
				'ctime INTEGER NOT NULL DEFAULT 0,' .
				'mtime INTEGER NOT NULL DEFAULT 0' .
				')',
			'CREATE UNIQUE INDEX IF NOT EXISTS IDX_CERTTASK_VHOST_NODE ON ' . $t . '(vhost,node)',
			'CREATE INDEX IF NOT EXISTS IDX_CERTTASK_STATUS_RUN ON ' . $t . '(status,next_run)',
			'CREATE TABLE IF NOT EXISTS ' . $lt . ' (' .
				'id INTEGER PRIMARY KEY AUTOINCREMENT,' .
				'task_id INTEGER NOT NULL,' .
				'ts INTEGER NOT NULL,' .
				'level TEXT NOT NULL DEFAULT \'info\',' .
				'msg TEXT' .
				')',
			'CREATE INDEX IF NOT EXISTS IDX_CERTTASKLOG_TASK ON ' . $lt . '(task_id,ts)',
		);

		foreach ($sqls as $sql) {
			try {
				// PDO 默认静默错误模式：DDL 成功返回 0，失败时 db_query 返回 false，
				// 所以必须用 === false 判定（与 audit.dao.php 同口径）。
				if ($this->executex($sql) === false) {
					return $done;
				}
			}
			catch (Throwable $e) {
				return $done;
			}
		}

		// 存量库只补缺失的部分索引。建索引失败不影响原表的可用性。
		if (!$dueReady) {
			try {
				$this->executex('CREATE INDEX IF NOT EXISTS IDX_CERTTASK_DUE ON ' . $t .
					"(next_run) WHERE status IN ('pending','failed')");
			} catch (Throwable $e) {
				// 只读或旧版 SQLite 仍可使用常规查询。
			}
		}
		$done = true;
		return $done;
	}

	/**
	 * 按 id 取任务
	 */
	public function get($id)
	{
		return $this->select(null, $this->getFieldValue2('id', intval($id)), 'row');
	}

	/**
	 * 按 vhost+node 取任务（UNIQUE 保证最多一行）
	 */
	public function findByVhostNode($vhost, $node)
	{
		$where = $this->getFieldValue2('vhost', $vhost) . ' AND ' . $this->getFieldValue2('node', $node);
		return $this->select(null, $where, 'row');
	}

	/**
	 * 扫描用索引：一次取回全部任务的 (vhost,node,status,mtime)。
	 *
	 * 每分钟 cron 的 scanCertChanges() 需要按「站点 × 节点」判断是否已有任务
	 * 以及是否证书已更新。原实现在双层循环里逐对调用 findByVhostNode，产生
	 * 站点数×节点数 次 SQLite 查询；改为启动时一次全表读取建内存索引，
	 * 只有真正需要 upsert 的组合才再查库。
	 *
	 * @return array|false [ "vhost\x1Fnode" => row ]；查询失败时返回 false，空表返回空数组。
	 */
	public function getScanIndex()
	{
		try {
			if (!$this->ensureTable()) {
				return false;
			}
			$fields = array('vhost', 'node', 'status', 'mtime');
			$rows = $this->select($fields, '', 'rows');
		} catch (PDOException $e) {
			// 保持与 PDO 静默模式一致，由调用方区分空表和读取失败。
			return false;
		}
		if (!is_array($rows)) {
			return false;
		}

		$map = array();

		foreach ($rows as $row) {
			if (!is_array($row) || !isset($row['vhost'], $row['node'])) {
				continue;
			}

			$vhost = strval($row['vhost']);
			$node = strval($row['node']);

			if ($vhost === '' || $node === '') {
				continue;
			}

			$map[$vhost . "\x1f" . $node] = $row;
		}

		return $map;
	}

	/**
	 * 新建任务行
	 *
	 * @param array $arr 键取 MAP_ARR 子集
	 * @return int|false 成功返回新行 id；失败 false
	 */
	public function insertTask($arr)
	{
		if (!$this->ensureTable()) {
			return false;
		}

		if ($this->insert($arr, 'INSERT') === false) {
			return false;
		}

		// 框架没有 lastInsertId 封装，取本 (vhost,node) 行 id 回读，UNIQUE 索引下安全
		$row = $this->findByVhostNode($arr['vhost'], $arr['node']);
		return $row ? intval($row['id']) : false;
	}

	/**
	 * 事件重置传入读取时的快照，避免覆盖并发领取或新的退避计划。
	 * 其他调用保留原来的返回值；条件更新只有匹配一行才算成功。
	 */
	public function updateTask($id, $arr, $expected = null, $stuckBefore = null)
	{
		$id = intval($id);

		if ($id <= 0 || empty($arr)) {
			return false;
		}

		if ($expected === null) {
			return $this->update($arr, $this->getFieldValue2('id', $id));
		}
		$where = $this->snapshotWhere($id, $expected);
		if ($where === false) {
			return false;
		}
		// 仅手动重试可接管已过期的 running；和定时回收使用相同的严格小于条件。
		if ($expected['status'] === 'running' && (!is_int($stuckBefore)
			|| intval($expected['mtime']) >= $stuckBefore || ($arr['status'] ?? null) !== 'pending')) {
			return false;
		}
		return $this->update($arr, $where) === 1;
	}

	/** 领取和重置共享同一份行快照条件，避免用旧的重试次数处理新任务。 */
	private function snapshotWhere($id, $expected)
	{
		if (!is_array($expected) || !isset($expected['id'], $expected['status'])
			|| intval($expected['id']) !== $id || !is_string($expected['status'])) {
			return false;
		}
		$where = $this->getFieldValue2('id', $id);

		// mtime 精度为秒，同一秒内也可能已经被另一个执行器改写。
		$where .= ' AND ' . $this->getFieldValue2('status', $expected['status']);
		foreach (array('mtime', 'retry', 'next_run') as $field) {
			if (!isset($expected[$field]) || !is_numeric($expected[$field])) {
				return false;
			}
			$where .= ' AND ' . $this->getFieldValue2($field, intval($expected[$field]));
		}
		return $where;
	}

	/** 只接收本次领取的结果。超时回收、再领取或删除后，旧进程不再有写入权。 */
	public function finishClaim($id, $arr, $expected)
	{
		$id = intval($id);
		if ($id <= 0 || !is_array($arr) || !is_array($expected)
			|| ($expected['status'] ?? null) !== 'running'
			|| !in_array($arr['status'] ?? null, array('success', 'failed', 'abandoned'), true)) {
			return false;
		}
		$where = $this->snapshotWhere($id, $expected);
		return $where !== false && $this->update($arr, $where) === 1;
	}

	/**
	 * 领取任务：pending/failed → running 的原子抢锁
	 *
	 * 用「带状态条件 + next_run 到期条件」的 UPDATE + 影响行数做锁：
	 *   - 两个 cron 同时 getDue() 拿到同一行时只有一个能领取成功；
	 *   - 先领取者失败后把 next_run 推后（指数退避），后到者因 next_run 已超期
	 *     条件不再满足而领取失败，不会在同一轮重复推送/覆盖 retry 次数。
	 *
	 * @param int      $id
	 * @param int|null $now 到期判定时间（null = 当前时间）
	 * @param array|null $expected 列表查询取得的任务；传入时只领取未变化的任务
	 * @return bool 抢到返回 true
	 */
	public function claimTask($id, $now = null, $expected = null)
	{
		$id = intval($id);
		if ($id <= 0) {
			return false;
		}
		$now = $now === null ? time() : intval($now);
		if ($expected === null) {
			// 旧入口没有快照，只能在写入时判断状态和到期时间。
			$where = '`id`=' . $id . " AND `status` IN ('pending','failed') AND `next_run`<=" . $now;
			$claimedAt = time();
		} else {
			// 读写均精确匹配 status 和 next_run，只需对快照判断一次领取资格。
			$where = $this->snapshotWhere($id, $expected);
			if ($where === false || !in_array($expected['status'], array('pending', 'failed'), true)
				|| intval($expected['next_run']) > $now) {
				return false;
			}
			$claimedAt = $now;
		}

		try {
			// A stale batch should not queue for SQLite's writer lock. This primary-key
			// read is only a hint: the UPDATE must check the same snapshot again.
			if ($expected !== null && $this->executex('SELECT 1 FROM ' . $this->_TABLE .
				' WHERE ' . $where, 'rows') === array()) {
				return false;
			}
			$sql = 'UPDATE ' . $this->_TABLE . " SET `status`='running',`mtime`=" . $claimedAt .
				' WHERE ' . $where;
			$ret = $this->executex($sql);
		}
		catch (Throwable $e) {
			return false;
		}

		return $ret === 1;
	}

	/**
	 * 到期任务列表
	 *
	 * @param int $now   当前时间戳
	 * @param int $limit 上限
	 */
	public function getDue($now, $limit = 10)
	{
		if (!$this->ensureTable()) {
			return array();
		}

		// 部分索引仅含待领取行；相同 next_run 按 INTEGER PRIMARY KEY 稳定排序。
		// likely 只提示规划器，避免强制指定索引导致旧库无法运行。
		$states = "`status` IN ('pending','failed')";
		$tail = ' AND `next_run`<=' . intval($now) .
			' ORDER BY `next_run`, `id` LIMIT ' . max(1, intval($limit));
		foreach (array("likely($states)", $states) as $filter) {
			try {
				$rows = $this->executex('SELECT * FROM ' . $this->_TABLE . ' WHERE ' . $filter . $tail, 'rows');
				if (is_array($rows)) {
					return $rows;
				}
			} catch (Throwable $e) {
				// 旧 SQLite 不识别 likely 时，按同一筛选条件和顺序重试。
			}
		}
		return array();
	}

	/**
	 * 回收卡死的 running（处理进程中途崩溃的残行）
	 *
	 * @param int $before 时间戳阈值，mtime 早于此的 running 视为卡死
	 * @return int 回收行数
	 */
	public function reclaimStuckRunning($before)
	{
		$where = " WHERE `status`='running' AND `mtime`<" . intval($before);
		try {
			// SQLite 对零行 UPDATE 也要申请写锁。空闲轮只读探测，不持锁等待写入。
			if (!$this->executex('SELECT 1 FROM ' . $this->_TABLE . $where . ' LIMIT 1', 'rows')) {
				return 0;
			}
			// 探测后任务可能已经完成，写入时必须重新核对状态和时间。
			return intval($this->executex('UPDATE ' . $this->_TABLE .
				" SET `status`='failed',`mtime`=" . time() . $where));
		} catch (Throwable $e) {
			return 0;
		}
	}

	/**
	 * 管理界面分页列表
	 *
	 * @param string $status 状态过滤，'' 为全部
	 */
	public function pageList($status, $page, $page_count, &$count)
	{
		if (!$this->ensureTable()) {
			$count = 0;
			return array();
		}

		$where = '';

		if ($status !== '' && preg_match('/^[a-z]+$/', $status)) {
			$where = '`status`=\'' . $status . '\'';
		}

		$rows = $this->selectPage(null, $where, 'id', true, intval($page), intval($page_count), $count);

		return is_array($rows) ? $rows : array();
	}

	/**
	 * 各状态计数（列表页汇总徽标）
	 *
	 * @return array array('pending'=>n, 'failed'=>n, ...)
	 */
	public function countByStatus()
	{
		$out = array('pending' => 0, 'running' => 0, 'failed' => 0, 'success' => 0, 'abandoned' => 0);

		if (!$this->ensureTable()) {
			return $out;
		}

		try {
			$rows = $this->executex('SELECT `status`,COUNT(*) AS c FROM ' . $this->_TABLE . ' GROUP BY `status`', 'rows');
		}
		catch (Throwable $e) {
			return $out;
		}

		if (is_array($rows)) {
			foreach ($rows as $r) {
				if (isset($out[$r['status']])) {
					$out[$r['status']] = intval($r['c']);
				}
			}
		}

		return $out;
	}

	/**
	 * 删除任务及其日志
	 *
	 * 任务行与执行日志必须同生共死：原实现先删任务再删日志、两步自动提交，
	 * 日志删除失败时任务已消失但调用方收到 false（界面提示删除失败，重试又
	 * 报任务不存在，日志残留成孤儿）。这里放入单事务，任一步失败整体回滚；
	 * 事务不可用时按两步真实结果返回。
	 */
	public function delTask($id)
	{
		$id = intval($id);

		if ($id <= 0) {
			return false;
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
			if ($this->delData($this->getFieldValue2('id', $id)) === false) {
				$ok = false;
			}

			if ($ok && $this->delTaskLogs($id) === false) {
				$ok = false;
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

	/* ---------- 执行日志 ---------- */

	/**
	 * 写一条任务执行日志
	 *
	 * @param int    $task_id
	 * @param string $level   info|success|error
	 * @param string $msg     日志内容（超长截断、剔除 NUL 与换行，保证单行可读）
	 */
	public function addLog($task_id, $level, $msg)
	{
		if (!$this->ensureTable()) {
			return false;
		}

		$task_id = intval($task_id);

		if ($task_id <= 0) {
			return false;
		}

		if (!in_array($level, array('info', 'success', 'error'), true)) {
			$level = 'info';
		}

		$msg = str_replace(array("\r", "\n", "\0"), array(' ', ' ', ''), strval($msg));

		if (strlen($msg) > 4000) {
			$msg = substr($msg, 0, 4000);
		}

		$sql = 'INSERT INTO ' . $this->log_table . ' (task_id,ts,level,msg) VALUES (' .
			$task_id . ',' . time() . ',\'' . $level . '\',\'' . $this->daddslashes($msg) . '\')';

		try {
			$ret = $this->executex($sql);
		}
		catch (Throwable $e) {
			return false;
		}

		return $ret !== false;
	}

	/**
	 * 某任务的日志（时间倒序，默认最近 200 条）
	 */
	public function getLogs($task_id, $limit = 200)
	{
		if (!$this->ensureTable()) {
			return array();
		}

		$sql = 'SELECT * FROM ' . $this->log_table . ' WHERE task_id=' . intval($task_id) .
			' ORDER BY id DESC LIMIT ' . max(1, intval($limit));

		try {
			$rows = $this->executex($sql, 'rows');
		}
		catch (Throwable $e) {
			return array();
		}

		return is_array($rows) ? $rows : array();
	}

	/**
	 * 某任务日志分页（日志页 UI 用）
	 */
	public function pageLogs($task_id, $page, $page_count, &$count)
	{
		$task_id = intval($task_id);
		$count = 0;

		if (!$this->ensureTable() || $task_id <= 0) {
			return array();
		}

		$row = $this->executex('SELECT COUNT(*) AS c FROM ' . $this->log_table . ' WHERE task_id=' . intval($task_id), 'row');
		$count = is_array($row) ? intval($row['c']) : 0;

		$page = max(1, intval($page));
		$page_count = max(1, intval($page_count));

		$sql = 'SELECT * FROM ' . $this->log_table . ' WHERE task_id=' . intval($task_id) .
			' ORDER BY id DESC LIMIT ' . (($page - 1) * $page_count) . ',' . $page_count;

		try {
			$rows = $this->executex($sql, 'rows');
		}
		catch (Throwable $e) {
			return array();
		}

		return is_array($rows) ? $rows : array();
	}

	public function delTaskLogs($task_id)
	{
		$sql = 'DELETE FROM ' . $this->log_table . ' WHERE task_id=' . intval($task_id);

		try {
			return $this->executex($sql);
		}
		catch (Throwable $e) {
			return false;
		}
	}

	/**
	 * 裁剪日志，保留最近 $keep 条
	 */
	public function pruneLogs($keep = 20000)
	{
		$keep = intval($keep);

		if ($keep <= 0 || !$this->ensureTable()) {
			return 0;
		}

		try {
			$row = $this->executex('SELECT MAX(id) AS max_id FROM ' . $this->log_table, 'row');
		}
		catch (Throwable $e) {
			return 0;
		}

		if (!is_array($row) || !isset($row['max_id'])) {
			return 0;
		}

		$max_id = intval($row['max_id']);

		if ($max_id <= $keep) {
			return 0;
		}

		try {
			$ret = $this->executex('DELETE FROM ' . $this->log_table . ' WHERE id<=' . ($max_id - $keep));
		}
		catch (Throwable $e) {
			return 0;
		}

		return $ret === false ? 0 : intval($ret);
	}
}

?>
