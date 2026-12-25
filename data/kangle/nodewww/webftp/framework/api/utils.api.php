<?php
class UtilsAPI extends API
{
	public function createDnsDb()
	{
		$dns_file = $GLOBALS['safe_dir'] . 'dns.db';

		/* 原实现只在文件不存在时建表：DAO 首次连接 sqlite 时会先创建一个空
		 * dns.db，或上次初始化中途失败留下空/半套库，此后本函数永远跳过，
		 * domains/records/servers/slaves/views 全部缺失，DNS 页面持续 500。
		 * 改为每次用 IF NOT EXISTS 补齐，已有表与数据不受影响。 */
		// safe_dir 不可写或未启用 sqlite 扩展时 new PDO 抛异常；
		// 该函数在登录/初始化流程里调用，不能让它把整个请求打成 500。
		try {
			// 登录/升级并发初始化 dns.db 时给写锁 5s 退避，避免瞬时 database is locked。
			$pdo = new PDO('sqlite:' . $dns_file, null, null, array(PDO::ATTR_TIMEOUT => 5));
			$pdo->exec('PRAGMA busy_timeout = 5000');
		}
		catch (Exception $e) {
			setLastError('创建 DNS 数据库失败：' . $e->getMessage());
			return false;
		}

		$sqls = array("CREATE TABLE IF NOT EXISTS [domains] (\r\n\t\t\t\t\t[name] VARCHAR(255)  PRIMARY KEY NULL,\r\n\t\t\t\t\t[passwd] VARCHAR(255)  NULL,\r\n\t\t\t\t\t[salt] VARCHAR(255)  NULL,\r\n\t\t\t\t\t[status] INTEGER  NULL,\r\n\t\t\t\t\t[max_record] INTEGER  NULL,\r\n\t\t\t\t\t[server] VARCHAR(255)  NULL\r\n\t\t\t)", "CREATE TABLE IF NOT EXISTS [records] (\r\n\t\t\t\t\t[id] INTEGER  PRIMARY KEY AUTOINCREMENT NOT NULL,\r\n\t\t\t\t\t[domain] VARCHAR(255)  NULL,\r\n\t\t\t\t\t[name] VARCHAR(255)  NULL,\r\n\t\t\t\t\t[type] VARCHAR(16)  NULL,\r\n\t\t\t\t\t[value] TEXT  NULL,\r\n\t\t\t\t\t[view] VARCHAR(255)  NULL,\r\n\t\t\t\t\t[ttl] INTEGER  NULL,\r\n\t\t\t\t\t[status] INTEGER DEFAULT '0' NULL,\r\n\t\t\t\t\t[prio] INTEGER  NULL,\r\n\t\t\t\t\t[change_date] TIMESTAMP  NULL\r\n\t\t\t)", "CREATE TABLE IF NOT EXISTS [servers] (\r\n\t\t\t\t\t[server] VARCHAR(255)  PRIMARY KEY NOT NULL,\r\n\t\t\t\t\t[ns] VARCHAR(255)  NULL\r\n\t\t\t\t)", "CREATE TABLE IF NOT EXISTS [slaves] (\r\n\t\t\t\t\t[server] VARCHAR(255)  NULL,\r\n\t\t\t\t\t[slave] VARCHAR(255)  NULL,\r\n\t\t\t\t\t[ns] VARCHAR(255)  NULL,\r\n\t\t\t\t\t[skey] VARCHAR(255)  NULL,\r\n\t\t\t\t\tPRIMARY KEY ([server],[slave])\r\n\t\t\t\t)", "CREATE TABLE IF NOT EXISTS [views] (\r\n\t\t\t\t\t[name] VARCHAR(255)  PRIMARY KEY NULL,\r\n\t\t\t\t\t[desc] VARCHAR(255)  NULL,\r\n\t\t\t\t\t[key] VARCHAR(255)  NULL,\r\n\t\t\t\t\t[id] INTEGER  UNIQUE NOT NULL\r\n\t\t\t\t)");

		/* 低负载/高并发：解析记录与域名表的列表、配额计数、按 view 生成 zone
		 * 都按 domain/server 过滤；原表只有主键，记录多后每条查询全表扫描。
		 * IF NOT EXISTS 幂等，已有库初始化/升级时自动补齐。 */
		$sqls[] = 'CREATE INDEX IF NOT EXISTS [idx_records_domain_view] ON [records] ([domain] ASC, [view] ASC)';
		$sqls[] = 'CREATE INDEX IF NOT EXISTS [idx_domains_server] ON [domains] ([server] ASC)';

		/* 低负载/高并发：登录/初始化每次都会调用本函数；先用一条只读 sqlite_master
		 * 查询确认 5 表 2 索引齐全，齐全直接跳过 7 条 DDL，避免并发登录/初始化时
		 * 反复拿 SQLite schema 写锁。 */
		$schema_ready = false;

		try {
			$st = $pdo->prepare("SELECT name FROM sqlite_master WHERE type IN ('table', 'index') AND name IN ('domains', 'records', 'servers', 'slaves', 'views', 'idx_records_domain_view', 'idx_domains_server')");

			if ($st !== false && $st->execute() !== false) {
				$found = $st->fetchAll(PDO::FETCH_COLUMN);
				$schema_ready = is_array($found) && count(array_unique($found)) === 7;
			}
		}
		catch (Exception $e) {
			$schema_ready = false;
		}
		catch (Throwable $e) {
			$schema_ready = false;
		}

		if (!$schema_ready) {
			foreach ($sqls as $sql) {
			/* exec() 失败时必须中止并回报：损坏/只读的 dns.db 在 PHP 8 默认
			 * ERRMODE_EXCEPTION 下会抛 PDOException，未捕获会击穿登录/升级流程；
			 * 若连接被设为 SILENT，exec() 则返回 false，原实现仍返回 true，
			 * 留下缺表半套库。两种模式都要在这里拦住。 */
			try {
				$ok = $pdo->exec($sql);
			}
			catch (PDOException $e) {
				setLastError('创建 DNS 数据库失败：' . $e->getMessage());
				return false;
			}

			if ($ok === false) {
				$info = $pdo->errorInfo();
				setLastError('创建 DNS 数据库失败：' . (isset($info[2]) ? $info[2] : '未知错误'));
				return false;
			}
			}
		}

		// dns.db 含域名账号口令与 TSIG 密钥，建库后立即收紧为仅属主可读写。
		if (!function_exists('ep_sqlite_protect_files') && function_exists('load_lib')) {
			load_lib('pub:db');
		}
		if (function_exists('ep_sqlite_protect_files')) {
			ep_sqlite_protect_files($dns_file);
		}

		return true;
	}

	public function getEntKey()
	{
		if (defined('ASDF_10_BVCX')) {
			return ASDF_10_BVCX . 'nBvc2tkZnBhc2tkLWYwaTIzPS1pbzIzNC0yNGtzcC0wZGZrYXNwLT';
		}

		return '';
	}

	public function checkEnt($domain)
	{
		$ent_check_file = '';

		if (!file_exists($ent_check_file)) {
			return false;
		}

		$f = file_get_contents($ent_check_file);

		if (!$f) {
			return false;
		}
	}

	public function checkInput($str)
	{
		$str = str_replace('"', '', $str);
		$str = str_replace('\'', '', $str);
		$str = str_replace('\\', '', $str);
		$str = str_replace('{', '', $str);
		return $str;
	}

	/**
	 * ipv4验证
	 * @param unknown_type $str
	 * @return boolean
	 */
	public function is_ipv4($str)
	{
		preg_match('/^http\\:\\/\\/\\d+?[.]\\d+?[.]\\d+?[.]\\d+?[\\/]?$|\\d+?[.]\\d+?[.]\\d+?[.]\\d+?/', $str, $p);
		return $p ? true : false;
	}

	/**
	 * 获取mac地址
	 * @return unknown
	 */
	public function getMac()
	{
		if (is_win()) {
			$macarray = $this->getMacForWin();
		}
		else {
			$macarray = $this->getMacForLin();
		}

		$temp_array = array();
		// 未匹配到任何 MAC 时返回空串，避免 PHP 8 未定义变量告警。
		$macaddr = '';

		foreach ($macarray as $value) {
			if (preg_match('/[0-9a-f][0-9a-f][:-]' . '[0-9a-f][0-9a-f][:-]' . '[0-9a-f][0-9a-f][:-]' . '[0-9a-f][0-9a-f][:-]' . '[0-9a-f][0-9a-f][:-]' . '[0-9a-f][0-9a-f]/i', $value, $temp_array)) {
				$macaddr = $temp_array[0];
				break;
			}
		}

		unset($temp_array);
		return $macaddr;
	}

	/**
	 * 获取windows的mac地址
	 * @return unknown
	 */
	private function getMacForWin()
	{
		$cmd = 'ipconfig /all';

		if (function_exists('ep_cmd_timeout')) {
			$cmd = ep_cmd_timeout($cmd, 5, 'EP_NET_TIMEOUT');
		}

		@exec($cmd, $macarr);

		if (!$macarr) {
			// WINDIR 虽来自宿主环境，仍统一 escapeshellarg，避免环境被污染时拼接出额外参数
			$windir = isset($_SERVER['WINDIR']) ? $_SERVER['WINDIR'] : '';
			if ($windir !== '') {
				$ipconfig = $windir . '\\system32\\ipconfig.exe';

				if (is_file($ipconfig)) {
					$cmd = escapeshellarg($ipconfig) . ' /all';
				}
				else {
					$cmd = escapeshellarg($windir . '\\system\\ipconfig.exe') . ' /all';
				}

				if (function_exists('ep_cmd_timeout')) {
					$cmd = ep_cmd_timeout($cmd, 5, 'EP_NET_TIMEOUT');
				}

				@exec($cmd, $macarr);
			}
		}

		return $macarr;
	}

	/**
	 * 获取linux的mac地址
	 * @return unknown
	 */
	private function getMacForLin()
	{
		$cmd = 'ifconfig -a';

		/* 网络栈异常/ifconfig 卡死时加 OS 级超时兜底，避免取 MAC 拖死登录/首页请求。 */
		if (function_exists('ep_cmd_timeout')) {
			$cmd = ep_cmd_timeout($cmd, 5, 'EP_NET_TIMEOUT');
		}

		@exec($cmd, $macarr);
		return $macarr;
	}

	/**
	 * 删除smarty缓存目录
	 * Enter description here ...
	 * @param dir $temp_dir
	 */
	public function delTempleteFile($temp_dir = null)
	{
		if (!$temp_dir) {
			$view_dir = daocall('setting', 'get', array('view_dir'));
			$view_dir = is_string($view_dir) ? $view_dir : '';

			/* view_dir 来自数据库设置（节点设置表单直接入库）：必须与 tpl.php
			 * 同口径限定为单段目录名，否则 `../../../../etc` 会被拼进
			 * templates_c 路径并在「清理缓存」时被 root 递归删除。 */
			if ($view_dir === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $view_dir)) {
				$view_dir = 'default';
			}

			$temp_dir = dirname(__FILE__) . '/../templates_c/' . $view_dir . '/';
		}

		// 目录本就不存在（从未编译过模板）视为已清理成功。
		if (!is_dir($temp_dir)) {
			return true;
		}

		$op = opendir($temp_dir);

		if (!$op) {
			return false;
		}

		$ok = true;

		while (($file = readdir($op)) !== false) {
			if ($file == '.' || $file == '..') {
				continue;
			}

			$path = $temp_dir . $file;

			/* 符号链接只删除链接本身，绝不 is_dir() 跟随进入目标目录：
			 * 编译缓存目录若被放入指向 /etc 的软链，root 递归清理会删穿系统。 */
			if (is_link($path)) {
				// Windows 目录链接需要 rmdir；仅移除链接本身，不递归进入目标。
				$removed = @unlink($path);
				if (!$removed && DIRECTORY_SEPARATOR === '\\' && is_link($path)) {
					$removed = @rmdir($path);
				}
				if (!$removed) {
					$ok = false;
				}
				continue;
			}

			if (is_dir($path)) {
				$dir_r = (substr($path, 0 - 1) != '/' && substr($path, 0 - 1) != '\\') ? '/' : '';

				if (!$this->delTempleteFile($path . $dir_r)) {
					$ok = false;
				}
			}
			// 原实现先对所有条目 rmdir 再 unlink：对普通文件 rmdir 必然失败并刷
			// 警告日志；删除结果也从未返回，面板「清理缓存」因此永远显示成功。
			else if (!@unlink($path)) {
				$ok = false;
			}
		}

		closedir($op);

		// 顶层目录清空后一并删除；删除失败但已无残留时不影响本次清理结果。
		@rmdir($temp_dir);

		return $ok;
	}

	/**
	 * speed.ctl
	 * 由于在限速时limit，和speed_limit项在kangle:3311里会自动转换单位，所以ep取回数据需要对数据识别
	 * Enter description here ...
	 * @param string or int $size
	 */
	public function get_size($size)
	{
		$last_str = substr($size, 0 - 1);

		if (strcasecmp($last_str, 'k') == 0) {
			return substr($size, 0, 0 - 1) * 1024;
		}

		if (strcasecmp($last_str, 'm') == 0) {
			return substr($size, 0, 0 - 1) * 1024 * 1024;
		}

		if (strcasecmp($last_str, 'g') == 0) {
			return substr($size, 0, 0 - 1) * 1024 * 1024 * 1024;
		}

		return intval($size);
	}

	public function reboot_system()
	{
		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('vhost.whm', 'reboot_system');
		return $whm->call($whmCall, 10);
	}

	/**
	 * 安装vhms时，为防数据冲突<重名>将本节点数据同步到vhms数据库，
	 * Enter description here ...
	 * @param $db_host
	 * @param $db_user
	 * @param $db_passwd
	 * @param $db_name
	 * @param $user
	 * @param $db_port
	 */
	public function syncVhost($db_host, $db_user, $db_passwd, $db_name, $user, $db_port = '3306')
	{
		/* host/dbname/port 会直接拼进 PDO DSN：空白、分号、斜杠、引号可注入额外
		 * DSN 参数或指向本地 socket；入口统一白名单收敛，非法直接失败。 */
		$db_host = is_scalar($db_host) ? trim(strval($db_host)) : '';
		$db_name = is_scalar($db_name) ? trim(strval($db_name)) : '';
		$db_port = intval($db_port);

		if ($db_host === '' || $db_name === ''
			|| !preg_match('/^[A-Za-z0-9_.\-:]{1,253}$/', $db_host)
			|| !preg_match('/^[A-Za-z0-9_.$\-]{1,64}$/', $db_name)
			|| $db_port <= 0 || $db_port > 65535) {
			return false;
		}

		$vhs = daocall('vhost', 'getAllVhostByProduct_id', array());

		if (!is_array($vhs)) {
			return true;
		}

		// 目标库不可达 / 账号错误 / 缺少驱动时 PDO 会抛异常，原实现没有捕获，
		// 首次安装的导入页直接 500，用户看不到任何可操作的错误信息。
		try {
			// PHP 2026-12-17 安全修复背景（CVE-2026-151070）：mysqlnd 在 gb18030
			// 等连接字符集下转义可被多字节尾字节绕过；连接显式固定 utf8mb4，避免
			// 继承服务器默认字符集后在后续转义/拼接路径产生 SQL 注入。
			$dsn = 'mysql:host=' . $db_host . ';port=' . $db_port . ';dbname=' . $db_name . ';charset=utf8mb4';
			$pdo = new PDO($dsn, $db_user, $db_passwd, array(
				PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
				PDO::ATTR_TIMEOUT => 10,
			));
		}
		catch (PDOException $e) {
			echo '<font color=red>同步失败：无法连接目标数据库（' . htmlspecialchars($e->getMessage()) . '）</font><br>';
			return false;
		}

		$ok = true;

		foreach ($vhs as $vh) {
			$name = $vh['name'];
			$safe_name = htmlspecialchars(is_scalar($name) ? strval($name) : '', ENT_QUOTES, 'UTF-8');
			$doc_root = $vh['doc_root'];
			$gid = '1100';
			$templete = $vh['templete'];
			$subtemplete = $vh['subtemplete'];
			$create_time = date('Y-m-d H:i:s', $vh['create_time']);
			$expire_time = date('Y-m-d H:i:s', $vh['create_time'] + 31536000);
			$status = $vh['status'];
			$node = '';
			$product_id = '0';
			$username = $user;
			$flow = $vh['flow_limit'] ? $vh['flow_limit'] : '0';
			// $user 映射为 username 来自安装表单，其余字段虽来自本地库，仍统一用
			// PDO quote 包裹字符串、intval 处理数值，避免任何字段中的引号闭合 SQL。
			$sql = 'insert into vhost(name,passwd,doc_root,gid,templete,subtemplete,create_time,expire_time,status,node,product_id,username,flow) values(';
			$sql .= $pdo->quote($name) . ',NULL,' . $pdo->quote($doc_root) . ',' . intval($gid) . ',';
			$sql .= $pdo->quote($templete) . ',' . $pdo->quote($subtemplete) . ',' . $pdo->quote($create_time) . ',' . $pdo->quote($expire_time) . ',';
			$sql .= intval($status) . ',' . $pdo->quote($node) . ',' . intval($product_id) . ',' . $pdo->quote($username) . ',' . intval($flow) . ')';

			try {
				$pdo->query($sql);
				echo 'sync ';
				echo $safe_name;
				echo ' success<br>';
			}
			catch (PDOException $e) {
				$ok = false;
				echo '<font color=red>sync ';
				echo $safe_name;
				echo ' failed（' . htmlspecialchars($e->getMessage()) . '）</font><br>';
			}
		}

		return $ok;
	}

	public function fixPriv($db_host, $db_user, $old_passwd, $db_passwd)
	{
		/* db_host 进入 mysqli_connect（支持 host:port / 本地 socket 路径）：空白、
		 * 分号、斜杠、引号可改变连接目标；非 IPv4/IPv6/域名/安全字符一律拒绝。 */
		$db_host = is_scalar($db_host) ? trim(strval($db_host)) : '';

		if ($db_host === '') {
			$db_host = 'localhost';
		}
		else if (!preg_match('/^[A-Za-z0-9_.\-:]{1,253}$/', $db_host)) {
			return false;
		}

		if ($db_user != '') {
			$connect = mysqli_connect($db_host, $db_user, $db_passwd);

			if (!$connect) {
				$connect = mysqli_connect($db_host, $db_user, $old_passwd);

				if (!$connect) {
					return false;
				}
			}

			// 强制 utf8mb4 连接字符集：PHP 官方 2026-12-17 修复的 CVE-2026-151070
			// 显示 mysqlnd 在 gb18030 连接下 mysqli_real_escape_string 可被多字节
			// 尾字节绕过（SQL 注入）；设置失败一律 fail-closed 返回 false，绝不
			// 在字符集不确定的状态下继续转义/拼接 SQL（主容器 PHP 7.4 无官方补丁）。
			if (!mysqli_set_charset($connect, 'utf8mb4')) {
				mysqli_close($connect);
				return false;
			}

			// db_user / db_passwd 来自节点编辑表单，直接拼进 SQL 会被单引号闭合注入。
			// 连接成功后统一转义，后续所有拼接点只复用转义后的值。
			$safe_user = mysqli_real_escape_string($connect, $db_user);
			$safe_passwd = mysqli_real_escape_string($connect, $db_passwd);
			mysqli_query($connect, 'delete from `mysql`.`user` where `user`=\'' . $safe_user . '\' and host!=\'%\' and host!=\'localhost\'');
			mysqli_query($connect, 'DELETE FROM `mysql`.`user` where `user`=\'\'');
			/* MySQL 8 已移除 PASSWORD()，mysql.user 也变为只读视图：旧写法静默失败
			 * 却仍返回 true，面板会把本地配置改成新口令、库内仍是旧口令，重启后
			 * 彻底连不上。改用 ALTER USER（5.7.6+/8.x），认证插件交由服务器默认值
			 * （8.4 = caching_sha2_password，native 已弃用）；两条都失败时返回 false，
			 * 避免写入错误口令。 */
			$alter_fmt = 'ALTER USER \'' . $safe_user . '\'@%s IDENTIFIED BY \'' . $safe_passwd . '\'';

			if (!mysqli_query($connect, sprintf($alter_fmt, '\'%\''))) {
				if (!mysqli_query($connect, sprintf($alter_fmt, '\'localhost\''))) {
					mysqli_close($connect);
					return false;
				}
			}
			$roots = array('Create_tablespace_priv', 'Trigger_priv', 'Event_priv', 'Create_user_priv', 'Alter_routine_priv');
			$i = 0;

			while ($i < count($roots)) {
				mysqli_query($connect, 'update mysql.`user` set ' . $roots[$i] . '=\'Y\' where  `user`=\'' . $safe_user . '\'');
				++$i;
			}

			mysqli_query($connect, 'flush privileges');
			mysqli_close($connect);
		}

		return true;
	}

	public function mergeKeyword($keyword)
	{
		// PHP 8 下未初始化的 $va 首次参与拼接会抛 Undefined variable 警告，
		// 污染日志；空列表也应返回空串而不是依赖告警后的 null。
		$va = '';

		if (!is_array($keyword)) {
			return '';
		}

		foreach ($keyword as $key) {
			$va = '(' . $key['value'] . ')' . '|' . $va;
		}

		return trim($va, '|');
	}

	public function writeConfig($nodes, $keyname, $cfg_name, $dir = null)
	{
		if ($dir == null) {
			$dir = dirname(dirname(__FILE__)) . '/configs/';
		}

		@mkdir($dir);
		$file = $dir . $cfg_name . '.cfg.php';
		/* 关键配置不能边写边生效：直接 fopen('wt') 会先截断旧文件，进程在
		 * 写入中途退出/磁盘写满时，下一次 include 得到半截 PHP，整站 500。
		 * 先写同目录临时文件，完整写完后 rename 原子替换。 */
		$tmp = $file . '.tmp.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
		/* 配置文件含节点/数据库凭据：拒绝预置软链，创建时 umask(0077) 收紧到 0600
		 * 并用独占模式打开，消除默认权限暴露窗口与并发覆盖风险。 */
		if (@is_link($tmp)) {
			$GLOBALS['last_error'] = 'cann\'t write ' . $file . ': temp file is a symlink';
			return false;
		}

		$old_umask = umask(0077);
		$fp = @fopen($tmp, 'xb');
		umask($old_umask);

		if (!$fp) {
			// trigger_error 返回 true，原实现 `return trigger_error(...)` 在打开失败
			// 时反而告诉调用方写入成功；改为明确失败。
			$GLOBALS['last_error'] = 'cann\'t open ' . $file . ' to write!Please check right';
			return false;
		}

		// 这是节点 / 设置 / 产品等关键配置文件，短写会留下无法解析的 PHP，
		// 面板重启后直接白屏；原实现忽略 fwrite / fclose 结果仍返回 true。
		$head = "<?php\r\n";
		$ok = true;
		$h_off = 0;
		$h_len = strlen($head);

		while ($h_off < $h_len) {
			$h_n = @fwrite($fp, substr($head, $h_off));
			if ($h_n === false || $h_n === 0) {
				break;
			}
			$h_off += $h_n;
		}

		if ($h_off !== $h_len) {
			$ok = false;
		}

		/* 低负载：原实现每个配置项单独 fwrite 一行，节点/设置字段多时一次保存
		 * 产生数十次系统调用；先拼成单块再一次写入，仍写临时文件后原子 rename。
		 * 脏 $nodes / 非数组行 / 缺键行统一跳过，避免 foreach 与下标告警。 */
		if (!is_array($nodes)) {
			$nodes = array();
		}

		$body = '';

		foreach ($nodes as $node) {
			if (!is_array($node)) {
				continue;
			}

			$body .= $this->formatItemConfig($node, $keyname, $cfg_name);
		}

		if ($body !== '') {
			$b_off = 0;
			$b_len = strlen($body);

			while ($b_off < $b_len) {
				$b_n = @fwrite($fp, substr($body, $b_off));
				if ($b_n === false || $b_n === 0) {
					break;
				}
				$b_off += $b_n;
			}

			if ($b_off !== $b_len) {
				$ok = false;
			}
		}

		$tail = '?>';
		$t_off = 0;
		$t_len = strlen($tail);

		while ($t_off < $t_len) {
			$t_n = @fwrite($fp, substr($tail, $t_off));
			if ($t_n === false || $t_n === 0) {
				break;
			}
			$t_off += $t_n;
		}

		if ($t_off !== $t_len) {
			$ok = false;
		}

		if (!@fflush($fp) || !@fclose($fp) || !$ok) {
			@unlink($tmp);
			$GLOBALS['last_error'] = '写入 ' . $file . ' 不完整';
			return false;
		}

		@chmod($tmp, 384);

		if (!@rename($tmp, $file)) {
			@unlink($tmp);
			$GLOBALS['last_error'] = '替换 ' . $file . ' 失败';
			return false;
		}

		return true;
	}

	private function formatItemConfig($node, $keyname, $cfg_name)
	{
		// 键名/键值都可能来自管理端表单，直接拼进 PHP 源码时含引号即可注入代码。
		// 统一交给 var_export：既保留原值（含 $、反斜杠），又生成合法字面量。
		/* 缺键/数组键安全回落空串字面量，避免 PHP 8 下 Undefined array key 与
		 * Array to string conversion 告警；已有标量键沿用原 var_export 路径。 */
		if (!is_scalar($keyname)) {
			$keyname = '';
		}

		if (isset($node[$keyname]) && is_scalar($node[$keyname])) {
			$node_key = var_export((string) $node[$keyname], true);
		}
		else {
			$node_key = "''";
		}

		$str = '$GLOBALS[' . var_export($cfg_name . '_cfg', true) . ']['
			. $node_key . ']=array(';
		$item = '';
		$keys = array_keys($node);
		$i = 0;

		while ($i < count($keys)) {
			$key = $keys[$i];
			$value = isset($node[$key]) ? $node[$key] : '';

			if ($item != '') {
				$item .= ',';
			}

			$item .= var_export((string) $key, true) . '=>'
				. var_export(is_scalar($value) ? (string) $value : '', true);
			++$i;
		}

		$str .= $item . ");\r\n";
		return $str;
	}

	public function xmlencode($str)
	{
		$len = strlen($str);
		$i = 0;
		$dst = '';

		while ($i < $len) {
			switch ($str[$i]) {
			case '\'':
				$dst .= '&#39;';
				break;

			case '"':
				$dst .= '&#34;';
				break;

			case '&':
				$dst .= '&amp;';
				break;

			case '>':
				$dst .= '&gt;';
				break;

			case '<':
				$dst .= '&lt;';
				break;

			default:
				$dst .= $str[$i];
			}

			++$i;
		}

		return $dst;
	}

	public function klencode($str, $html = false)
	{
		if (!$html) {
			$str = str_replace('<', '&lt;', $str);
			$str = str_replace('>', '&gt;', $str);
		}

		$str = str_replace(chr(34), '&quot;', $str);
		$str = str_replace("\n", '<br>', $str);
		$str = str_replace('  ', ' &nbsp;', $str);
		return $str;
	}

	public function kldecode($msg, $html = false)
	{
		$msg = str_replace('<br />', chr(10), $msg);
		$msg = str_replace('<br>', chr(10), $msg);
		$msg = str_replace('&quot;', chr(34), $msg);
		$msg = str_replace('&nbsp;', ' ', $msg);

		if (!$html) {
			$msg = str_replace('&lt;', '<', $msg);
			$msg = str_replace('&gt;', '>', $msg);
		}

		return $msg;
	}

	public function writeDomainConfig($fp, $domain_array, $del_domain = null)
	{
		$str = "<?php\n";
		$str .= '$GLOBALS[\'reserv_domain\'] = array(';

		foreach ($domain_array as $domain) {
			if (!is_scalar($domain)) {
				continue;
			}

			if ($del_domain != null && $domain == $del_domain) {
				continue;
			}

			// var_export 负责转义单引号/反斜杠：原实现直接拼进 PHP 源码，
			// 域名含 `');` 即可写入任意代码，下次加载配置时执行。
			$str .= var_export((string) $domain, true) . ',';
		}

		$str .= ');';
		$str .= "\n?>";
		// 返回真实写入结果：保留域名表被短写清空后，管理端仍会跳转成功，
		// 用户可继续注册本该被禁止的保留域名。
		/* 磁盘满/配额受限时 fwrite 会短写；逐段写满并校验 flush/close，
		 * 任一失败都明确返回 false，避免半截保留域名配置被当作写入成功。 */
		if (!is_resource($fp)) {
			return false;
		}

		$d_len = strlen($str);
		$d_off = 0;

		while ($d_off < $d_len) {
			$d_n = @fwrite($fp, substr($str, $d_off, 8192));
			if ($d_n === false || $d_n === 0) {
				break;
			}
			$d_off += $d_n;
		}

		$d_flushed = @fflush($fp);
		return ($d_off === $d_len && $d_flushed);
	}
}

?>