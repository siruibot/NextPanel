<?php
class VhostDAO extends DAO
{
	private $vh_col_map = array('name', 'doc_root', 'user', 'group', 'templete', 'status');

	public function __construct()
	{
		parent::__construct();
		$this->MAP_ARR = array('name' => 'name', 'passwd' => 'passwd', 'doc_root' => 'doc_root', 'uid' => 'uid', 'gid' => 'gid', 'module' => 'module', 'templete' => 'templete', 'subtemplete' => 'subtemplete', 'create_time' => 'create_time', 'expire_time2' => 'expire_time2', 'status' => 'status', 'subdir_flag' => 'subdir_flag', 'subdir' => 'subdir', 'web_quota' => 'web_quota', 'db_quota' => 'db_quota', 'domain' => 'domain', 'htaccess' => 'htaccess', 'max_connect' => 'max_connect', 'max_worker' => 'max_worker', 'max_queue' => 'max_queue', 'ftp' => 'ftp', 'log_file' => 'log_file', 'access' => 'access', 'db_name' => 'db_name', 'speed_limit' => 'speed_limit', 'product_id' => 'product_id', 'envs' => 'envs', 'cs' => 'cs', 'cdn' => 'cdn', 'ext_passwd' => 'ext_passwd', 'db_type' => 'db_type', 'log_handle' => 'log_handle', 'max_subdir' => 'max_subdir', 'flow' => 'flow', 'sync_seq' => 'sync_seq', 'flow_limit' => 'flow_limit', 'ftp_connect' => 'ftp_connect', 'ftp_usl' => 'ftp_usl', 'ftp_dsl' => 'ftp_dsl', 'ip' => 'ip', 'port' => 'port', 'certificate' => 'certificate', 'certificate_key' => 'certificate_key', 'ftp_subdir' => 'ftp_subdir', 'last_password_error' => 'last_password_error', 'password_error_count' => 'password_error_count', 'password_security' => 'password_security', 'ssi' => 'ssi', 'ignore_backup' => 'ignore_backup', 'cron' => 'cron', 'recordid' => 'recordid', 'http2' => 'http2');
		/* FIELD_TYPE_MD5 是站点 FTP 口令的存储格式：pureftp_auth 二进制直接
		 * 比对 md5(明文)，改成 password_hash 会导致既有 FTP 账号全部无法登录。
		 * 加固只能落在入口：随机生成足够长的口令、限制错误次数。 */
		$this->MAP_TYPE = array('passwd' => FIELD_TYPE_MD5, 'status' => FIELD_TYPE_INT, 'subdir_flag' => FIELD_TYPE_INT, 'web_quota' => FIELD_TYPE_INT, 'db_quota' => FIELD_TYPE_INT, 'domain' => FIELD_TYPE_INT, 'max_connect' => FIELD_TYPE_INT, 'max_worker' => FIELD_TYPE_INT, 'max_queue' => FIELD_TYPE_INT, 'cs' => FIELD_TYPE_INT, 'ext_passwd' => FIELD_TYPE_INT, 'ftp' => FIELD_TYPE_INT, 'speed_limit' => FIELD_TYPE_INT, 'product_id' => FIELD_TYPE_INT, 'cdn' => FIELD_TYPE_INT, 'log_handle' => FIELD_TYPE_INT, 'max_subdir' => FIELD_TYPE_INT, 'expire_time2' => FIELD_TYPE_INT, 'create_time' => FIELD_TYPE_INT, 'flow_limit' => FIELD_TYPE_INT, 'sync_seq' => FIELD_TYPE_INT, 'ftp_connect' => FIELD_TYPE_INT, 'ftp_usl' => FIELD_TYPE_INT, 'ftp_dsl' => FIELD_TYPE_INT, 'ssi' => FIELD_TYPE_INT, 'ignore_backup' => FIELD_TYPE_INT, 'cron' => FIELD_TYPE_INT, 'recordid' => FIELD_TYPE_INT, 'http2' => FIELD_TYPE_INT);
		$this->_TABLE = DBPRE . 'vhost';
	}

	/**
	 * 取出不是cdn的账号，因cdn是@打头，所以取出不是@打头的。
	 * @param $prefix string
	 * @param $fields array
	 */
	public function listVhostNotcdn($prefix = '@', $fields = null)
	{
		$prefix = (string) $prefix;
		$len = strlen($prefix);
		// 前缀参与 SQL 字符串条件：统一转义，避免调用方传入引号截断查询。
		$where = 'substr(`name`,0,' . $len . ')!=\'' . $this->daddslashes($prefix) . '\'';
		return $this->select($fields, $where);
	}

	/**
	 * 仅返回配置了证书与私钥的非 CDN 站点名（证书分发页候选项）。
	 *
	 * 低负载：旧调用 listVhostNotcdn() 会把整个 vhost 表（含 doc_root、passwd
	 * 哈希、配额等全部列）读进 PHP 再过滤；这里在 SQL 侧只取 name 列并过滤
	 * 空证书，大站点量下列表页不再传输/分配无关行与列。
	 *
	 * @return array 站点名列表；查询失败返回空数组
	 */
	public function listCertVhostNames()
	{
		$sql = 'SELECT `name` AS `name` FROM ' . $this->_TABLE
			. " WHERE substr(`name`,0,1)!='@'"
			. " AND `certificate` IS NOT NULL AND `certificate` <> ''"
			. " AND `certificate_key` IS NOT NULL AND `certificate_key` <> ''";
		$rows = $this->executex($sql, 'rows');

		if (!is_array($rows)) {
			return array();
		}

		$names = array();

		foreach ($rows as $row) {
			if (is_array($row) && isset($row['name']) && $row['name'] !== '') {
				$names[] = strval($row['name']);
			}
		}

		return $names;
	}

	/**
	 * 删除CDN辅节点的所有CDN。
	 * @param string $prefix=nodename.'_'
	 */
	public function delNodeCdn($prefix)
	{
		$len = strlen($prefix)+1;
		// 前缀来自节点名，参与 SQL 字符串，统一转义防止引号截断。
		$sql = 'delete from ' . $this->_TABLE . ' where substr(`name`,0,' . $len . ')=\''
			. $this->daddslashes((string) $prefix) . '\'';
		return $this->executex($sql);
	}

	/**
	 * 域名，access.xml自定义控制每操作一次，sync_seq加1，用于同步
	 * Enter description here ...
	 * @param unknown_type $name
	 * @param unknown_type $sync_seq
	 */
	public function updateSyncseq($name)
	{
		// 站点名参与 SQL 字符串条件，必须转义；同文件其它方法均已统一处理。
		$sql = 'update ' . $this->_TABLE . ' set `sync_seq`=`sync_seq`+1 where name=\''
			. $this->daddslashes((string) $name) . '\'';
		return $this->executex($sql);
	}

	/**
	 * @param unknown $name
	 * @param unknown $recordid
	 * @return Ambigous <boolean, PDOStatement>
	 */
	public function setRecordid($name, $recordid)
	{
		$arr['recordid'] = $recordid;
		return $this->update($arr, $this->getFieldValue2('name', $name));
	}

	public function setPasswd($name, $passwd)
	{
		// 迁移数据里的账号/口令含单引号会截断 SQL；此处按字符串转义，
		// 注意 passwd 已是 MD5 存储值，不能再走 FIELD_TYPE_MD5 的二次哈希。
		$sql = 'UPDATE ' . $this->_TABLE . ' SET `passwd`=\'' . $this->daddslashes((string) $passwd)
			. '\' where `name`=\'' . $this->daddslashes((string) $name) . '\'';
		return $this->executex($sql);
	}

	public function ListByExpiretime($status = 0)
	{
		$time = time();
		$sql = 'SELECT `name` AS `name` FROM ';
		$sql .= $this->_TABLE . ' WHERE  expire_time2 < ' . $time . ' and expire_time2 > 0';

		if (0 <= $status) {
			$sql .= ' and ' . $this->getFieldValue2('status', $status);
		}

		return $this->executex($sql, 'rows');
	}

	public function getExpireTime($month)
	{
		$month = intval($month);

		if ($month == 1) {
			return $month * 1.013952 * 2592000;
		}

		return $month * 1.01389 * 2592000;
	}

	/**
	 * type=db_use 查寻数据库使用数所用
	 * type=flow_limit 查寻流量的限制所用.
	 * Enter description here ...
	 * @param unknown_type $type
	 */
	public function getListvhost($type = null)
	{
		// 原实现把 $fields 拼成 $fieids（拼写错误）：两个分支都读取未定义变量，
		// PHP 8 每次调用都产生告警，且 select(null) 退化为全字段查询。
		$fields = null;
		$where = '';

		if ($type == 'db_use') {
			$fields = array('name', 'db_name', 'db_quota', 'status');
			$where = 'db_quota > 0';
		}
		else if ($type == 'flow_limit') {
			$fields = array('name', 'flow_limit', 'status');
			$where = 'flow_limit > 0';
		}

		return $this->select($fields, $where);
	}

	/**
	 * 增加时间。
	 * @param  $name
	 * @param  $expire_time2 int
	 */
	public function addMonth($name, $month)
	{
		$where_name = $this->getFieldValue2('name', $name);

		if($month == 0){
			$sql = 'UPDATE vhost SET `expire_time2`=0 WHERE ' . $where_name;
		}else{
		$expire_time = intval($this->getExpireTime($month));
		$result = $this->select(array('name', 'expire_time2'), $where_name, 'row');

		if (is_array($result) && 0 < intval($result['expire_time2'])) {
			$sql = 'UPDATE vhost SET `expire_time2`=`expire_time2`+' . $expire_time . ' WHERE ' . $where_name;
		}
		else {
			$sql = 'UPDATE vhost SET `expire_time2`=' . (time() + $expire_time) . ' WHERE ' . $where_name;
		}
		}

		return $this->executex($sql);
	}

	public function updateDbname($name, $uid)
	{
		$arr['db_name'] = $uid;
		return $this->update($arr, $this->getFieldValue2('name', $name));
	}

	public function pageVhost($search, $page, $page_count, &$count)
	{
		$where = null;

		if ($search) {
			if (is_array($search)) {
				$name = isset($search['name']) ? strval($search['name']) : '';

				/* 搜索词来自管理员输入，原实现直接拼进 LIKE，`x%' OR '1'='1`
				 * 即可闭合引号注入。统一走 daddslashes；数字搜索的 uid 比较
				 * 强制 intval，避免同一处既当 LIKE 又当整数用。 */
				if (is_numeric($name)) {
					$where = 'name like \'%' . $this->daddslashes($name) . '%\' or uid=' . intval($name);
				} else {
					$where = 'name like \'%' . $this->daddslashes($name) . '%\'';
				}
			}
			else {
				$where = $this->getFieldValue2('name', $search);
			}
		}

		return $this->selectPage(null, $where, 'create_time', true, $page, $page_count, $count);
	}

	public function check($user)
	{
		$sql = 'SELECT 1 FROM ' . $this->_TABLE . ' WHERE ' . $this->getFieldValue2('name', $user);
		return $this->executex($sql, 'row');
	}

	/**
	 * 插入用户信息信息
	 */
	public function maxuid()
	{
		if (strtoupper(substr(PHP_OS, 0, 3)) == 'WIN') {
			$sql = 'SELECT max(abs(substr(uid ,2,255))) AS uid FROM  ' . $this->_TABLE;
		}
		else {
			$sql = 'SELECT max(abs(substr(uid ,1,255))) AS uid FROM  ' . $this->_TABLE;
		}

		$uids = $this->executex($sql, 'row');
		if (!$uids) {
			return false;
		}

		foreach ($uids as $uid) {
			if (1000 <= intval($uid)) {
				return $uid;
			}
		}

		return false;
	}

	/**
	 * 可能的情况。
	 * 自定义uid,重建空间带uid进来。
	 * 由程序指定uid
	 * 所以:
	 * 用户传进来的uid不能为数字型，否则数据库中取最大uid会出现问题。
	 *
	 * @param  $arr array
	 */
	public function insertVhost($arr)
	{
		// uid 由 DA API 等入口可能未提交：缺失时走自动分配（与 null 判定一致），
		// 但直接取下标会在 PHP 8 报 Undefined array key。
		if (!isset($arr['uid']) || $arr['uid'] == '') {
			$uida = '';

			if (strtoupper(substr(PHP_OS, 0, 3)) == 'WIN') {
				$uida = 'a';
			}

			$uid = $this->maxuid();

			if ($uid) {
				$uid = intval($uid) + 1;
			}
			else {
				$uid = '1000';
			}

			$arr['uid'] = $uida . $uid;
		}

		$this->insert($arr, 'REPLACE');
		return $arr['uid'];
	}

	public function updatePassword($username, $passwd)
	{
		$sql = 'UPDATE ' . $this->_TABLE . ' SET ' . $this->getFieldValue2('passwd', $passwd) . ' WHERE ' . $this->getFieldValue2('name', $username);
		return $this->executex($sql);
	}

	public function updateFtp($vhost, $arr)
	{
		return $this->update($arr, $this->getFieldValue2('name', $vhost) . ' AND ftp>0');
	}

	/**
	 * 更新用户信息
	 */
	public function updateVhost($vhostName, $arr)
	{
		return $this->update($arr, $this->getFieldValue2('name', $vhostName));
	}

	public function updateAll($arr, $where_arr = null)
	{
		$where = '';

		if ($where_arr) {
			if (is_array($where_arr)) {
				foreach ($where_arr as $key => $value) {
					if (!array_key_exists($key, $this->MAP_ARR)) {
						continue;
					}

					if ($where != '') {
						$where .= ' and ';
					}

					$where .= $this->getFieldValue2($key, $value);
				}
			}
			else {
				$where .= $where_arr;
			}
		}

		return $this->update($arr, $where);
	}

	/**
	 * 删除用户信息
	 */
	public function delVhost($vhostName)
	{
		$where = $this->getFieldValue2('name', $vhostName);

		if (!$vhostName) {
			$where = 'name IS NULL';
		}

		return $this->delData($where);
	}

	public function listVhostByUid($uid, $result = 'rows')
	{
		$where = $this->getFieldValue2('uid', $uid);
		return $this->getData($where, $result);
	}

	public function listVhostByName($name, $result = 'rows')
	{
		$where = $this->getFieldValue2('name', $name);
		return $this->getData($where, $result);
	}

	/**
	 * CDN 同步所覆盖的全部非 @ 普通站点名（单列查询，低负载）。
	 *
	 * 与 CdnPrimaryAPI::load_local_vhs() 的 listVhostNotcdn 口径一致：
	 * name 不以 @ 开头的站点都会被同步到辅节点，CDN 预设据此逐站套用
	 * 安全防护，不再把整张 vhost 表读进 PHP。
	 *
	 * @return array 查询失败返回空数组
	 */
	public function listCdnSyncSiteNames()
	{
		$sql = 'SELECT `name` AS `name` FROM ' . $this->_TABLE . " WHERE substr(`name`,0,1)!='@'";
		$rows = $this->executex($sql, 'rows');

		if (!is_array($rows)) {
			return array();
		}

		$names = array();

		foreach ($rows as $row) {
			if (is_array($row) && isset($row['name']) && is_scalar($row['name'])) {
				$name = trim(strval($row['name']));

				if ($name !== '') {
					$names[] = $name;
				}
			}
		}

		return $names;
	}

	public function listCdnVhost($prefix = null, $fields = null)
	{
		$where = '';

		if ($prefix != null) {
			$len = strlen($prefix);
			$where = ' substr(`name`,0,' . $len . ')=\'' . $this->daddslashes((string) $prefix) . '\'';
		}

		return $this->select($fields, $where, 'rows');
	}

	public function listVhost($username = null, $result = 'rows', $fields = null)
	{
		$where = '';

		if ($username) {
			$where = $this->getFieldValue2('username', $username);
		}

		return $this->getData2($fields, $where, $result);
	}

	/**
	 * 仅统计站点总数，不把全部站点名读进内存（管理首页概览用）。
	 *
	 * @return int 查询失败返回 0
	 */
	public function countVhost()
	{
		$row = $this->executex('SELECT COUNT(*) AS count FROM ' . $this->_TABLE, 'row');

		return (is_array($row) && isset($row['count'])) ? intval($row['count']) : 0;
	}

	/**
	 * 统计 CDN 站点（@ 前缀）数量：单行 SQL COUNT(*) 聚合（低负载）。
	 * @param string $prefix
	 * @return int 查询失败返回 0
	 */
	public function countCdnVhost($prefix = '@')
	{
		$prefix = (string) $prefix;
		$sql = 'SELECT COUNT(*) AS `count` FROM ' . $this->_TABLE
			. ' WHERE substr(`name`,0,' . strlen($prefix) . ')=\''
			. $this->daddslashes($prefix) . '\'';
		$row = $this->executex($sql, 'row');

		return (is_array($row) && isset($row['count'])) ? intval($row['count']) : 0;
	}

	/**
	 * 统计非 CDN（非 @ 前缀）站点数量（CDN 同步范围）：单行 COUNT(*) 聚合。
	 * @param string $prefix
	 * @return int 查询失败返回 0
	 */
	public function countVhostNotCdn($prefix = '@')
	{
		$prefix = (string) $prefix;
		$sql = 'SELECT COUNT(*) AS `count` FROM ' . $this->_TABLE
			. ' WHERE substr(`name`,0,' . strlen($prefix) . ')!=\''
			. $this->daddslashes($prefix) . '\'';
		$row = $this->executex($sql, 'row');

		return (is_array($row) && isset($row['count'])) ? intval($row['count']) : 0;
	}

	public function listMyVhost($username, $result = 'rows')
	{
		if ($username == '' || $username == null) {
			return false;
		}

		return $this->listVhost($username, $result);
	}

	/**
	 * @deprecated
	 */
	public function getFlushSql()
	{
		return ' AND ' . $this->MAP_ARR['name'] . '=\'%s\'';
	}

	/**
	 * @deprecated
	 */
	public function getLoadSql($node)
	{
		$sql = 'SELECT ';
		$i = 0;

		while ($i < count($this->vh_col_map)) {
			if (0 < $i) {
				$sql .= ',';
			}

			$col_name = $this->vh_col_map[$i];

			if ($col_name == 'user') {
				$col_name = $this->getUserColName($node);
			}
			else if ($col_name == 'group') {
				$col_name = $this->getGroupColName($node);
			}
			else if ($col_name == 'doc_root') {
				$col_name = $this->getDocRootColName($node);
			}
			else if ($col_name == 'templete') {
				$col_name = 'CONCAT(' . $this->MAP_ARR['templete'] . ',\':\',' . $this->MAP_ARR['subtemplete'] . ') AS templete';
			}
			else {
				$col_name = $this->MAP_ARR[$col_name];
			}

			$sql .= $col_name;
			++$i;
		}

		$sql .= ' FROM ' . $this->_TABLE . ' WHERE ';
		$sql .= $this->getFieldValue2('node', $node);
		return $sql;
	}

	public function getColMap($node)
	{
		$i = 0;
		$col_map = '';

		while ($i < count($this->vh_col_map)) {
			if (0 < $i) {
				$col_map .= ',';
			}

			if ($this->vh_col_map[$i] == 'group') {
				$col_map .= $this->getGroupKangleName($node);
			}
			else {
				$col_map .= $this->vh_col_map[$i];
			}

			++$i;
		}

		return $col_map;
	}

	private function getGroupColName($node)
	{
		if (apicall('nodes', 'isWindows', array($node))) {
			return $this->MAP_ARR['gid'] . ' AS `group`';
		}

		return 'CONCAT(\'#\',' . $this->MAP_ARR['gid'] . ') AS `group`';
	}

	private function getDocRootColName($node)
	{
		$node_cfg = $GLOBALS['node_cfg'][$node];
		if (is_array($node_cfg) && $node_cfg['win'] == 1) {
			return 'CONCAT(\'' . $node_cfg['dev'] . '\'' . ',' . $this->MAP_ARR['doc_root'] . ') AS doc_root';
		}

		return $this->MAP_ARR['doc_root'];
	}

	private function getUserColName($node)
	{
		if (apicall('nodes', 'isWindows', array($node))) {
			return 'CONCAT(\'a\',' . $this->MAP_ARR['uid'] . ') AS user';
		}

		return 'CONCAT(\'#\',' . $this->MAP_ARR['uid'] . ') AS user';
	}

	public function getVhost($name, $fields = null)
	{
		$where = $this->getFieldValue2('name', $name);

		if (!$name) {
			$where = 'name IS NULL';
		}

		return $this->getData2($fields, $where, 'row');
	}

	public function getNode($name)
	{
		return 'localhost';
	}

	public function getGroupKangleName($node)
	{
		if (apicall('nodes', 'isWindows', array($node))) {
			return 'password';
		}

		return 'group';
	}

	public function expireUser()
	{
		// expire_time2 存的是 unix 时间戳（addMonth/ListByExpiretime 同口径），
		// 原实现拿它与 NOW() 比较：SQLite 没有 NOW() 函数，整条 UPDATE 直接失败，
		// 到期站点永远不会被关停；MySQL 下则是「整数 vs 日期串」的隐式转换。
		$sql = 'UPDATE ' . $this->_TABLE . ' SET ' . $this->getFieldValue2('status', 9)
			. ' WHERE `expire_time2` > 0 AND `expire_time2` < ' . time();
		return $this->executex($sql, 'result');
	}

	/**
	 * 统计引用指定产品的站点数（产品删除前引用检查）。
	 *
	 * 低负载：旧调用 getAllVhostByProduct_id() 把该产品下全部站点完整行取回 PHP
	 * 再 count()；这里用单条 COUNT(*) 只回传 1 行。查询失败返回 false 而不是 0，
	 * 由调用方中止删除，避免数据库异常时误删仍被引用的产品（fail-closed）。
	 *
	 * @param int $product_id
	 * @return int|false
	 */
	public function countVhostByProduct($product_id)
	{
		$sql = 'SELECT COUNT(*) AS `count` FROM ' . $this->_TABLE
			. ' WHERE ' . $this->getFieldValue2('product_id', intval($product_id));
		$row = $this->executex($sql, 'row');

		if (!is_array($row) || !isset($row['count'])) {
			return false;
		}

		return intval($row['count']);
	}

	public function getAllVhostByProduct_id($product_id = null)
	{
		$where = '';

		if ($product_id) {
			$where .= $this->getFieldValue2('product_id', $product_id);
		}

		return $this->select(null, $where);
	}

	public function get($where_arr, $type, $fields, $where)
	{
		if (!$where && $where_arr) {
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