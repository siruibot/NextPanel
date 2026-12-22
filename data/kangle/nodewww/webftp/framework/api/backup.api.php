<?php
define('MYSQL_LIST_FILE', 'backupmysql.txt');
class BackupAPI extends API
{
	private $key;
	private $setting;
	private $os;
	private $savedir;
	private $time;
	private $date;
	private $filesavedir;
	private $backup_mysql_single;
	private $vhs;
	private $mysql_bin_dir;
	private $mysql_data_dir;
	private $db_user;
	private $db_passwd;
	private $db_host;
	private $db_port;
	private $kangle_dir;
	private $kangle_bin_dir;
	private $kangle_etc_dir;
	private $fopen;
	private $databases;
	private $ftpconnect = null;
	/* T-BRI ignore_backup：默认空数组，避免 in_array(null) 告警与漏判 */
	private $ignoredatabase = array();
	/* T-BRI 远程存储适配器（ftp/sftp/webdav/s3），null=未初始化，false=创建失败 */
	private $storage = null;
	private $isbackup_web;
	private $isbackup_mysql;
	/* MySQL 二进制日志探测结果（SHOW VARIABLES 的 log_bin）。未声明会在
	 * PHP 8.2+ 写入时触发 "Creation of dynamic property" 弃用告警。 */
	private $log_bin;
	/* T-BRI：并发备份互斥锁句柄（本单元新增 hourly cron 后才可能出现重叠） */
	private $lockfp = null;
	/* 构造时的进程工作目录，析构时恢复，避免 chdir 泄漏到后续请求/任务 */
	private $orig_cwd = null;

	public function __construct()
	{
		$setting = daocall('setting', 'getAll', array());
		// getAll 只含已配置键；备份配置均为运行时写入，全新安装时缺失会在构造/
		// 备份路径触发 PHP 8 "Undefined array key"。补齐 null 默认：键存在即静默，
		// 取值仍为 null，isset/比较/算术结果与旧代码隐式行为完全一致，不改变备份逻辑。
		$this->setting = array_merge(array(
			'backup' => null, 'backup_all_date' => null, 'backup_date' => null,
			'backup_dir' => null, 'backup_hour' => null, 'backup_last_time' => null,
			'backup_lowrun' => null, 'backup_mysql' => null, 'backup_mysql_single' => null,
			'backup_passwd' => null, 'backup_remote_type' => null, 'backup_save_day' => null,
			'backup_save_place' => null, 'backup_web' => null, 'ftp_dir' => null,
			'ftp_host' => null, 'ftp_passwd' => null, 'ftp_port' => null, 'ftp_user' => null,
			'last_all_time' => null, 'showCmd' => null, 'volumn_size' => null,
		), is_array($setting) ? $setting : array());

		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			$this->os = 'win';
		}
		else {
			$this->os = 'lin';
		}

		$this->time = time();
		$this->date = date('Ymd', $this->time);
		$this->backup_mysql_single = $this->setting['backup_mysql_single'];
		$this->kangle_dir = dirname(dirname(dirname(dirname(dirname(__FILE__)))));
		$this->kangle_bin_dir = $this->kangle_dir;

		if ($this->os == 'win') {
			$this->kangle_bin_dir .= '\\bin\\';
		}
		else {
			$this->kangle_bin_dir .= '/bin/';
		}

		$this->kangle_etc_dir = $GLOBALS['safe_dir'];
		$this->isbackup_web = $this->setting['backup_web'];
		$this->isbackup_mysql = $this->setting['backup_mysql'];
		load_lib('pub:process');
		/* T-BRI：远程存储适配器工厂（SFTP/WebDAV/S3），仅远程保存场景使用 */
		load_api('remotestorage');
		/* 备份过程会多次 chdir（7z 清单相对路径、mysql datadir 等），
		 * 记录进入时的工作目录，析构时还原。 */
		$this->orig_cwd = @getcwd();
	}

	public function __destruct()
	{
		/* mysqlEnv() 把数据库口令写进进程环境变量（避免出现在 exec/ps 的 argv）。
		 * PHP-FPM 工作进程的 environ 会在请求之间复用，不清理就会让口令残留在
		 * 后续请求里；请求结束（对象析构）时立即清除。 */
		@putenv('MYSQL_PWD');

		/* 释放并发备份互斥锁：正常退出时由进程回收，但显式解锁可避免
		 * 长生命周期（常驻）环境下锁句柄悬挂。 */
		if ($this->lockfp) {
			@flock($this->lockfp, LOCK_UN);
			@fclose($this->lockfp);
			$this->lockfp = null;
		}

		/* 还原工作目录：chdir 是进程级状态，PHP-FPM 工作进程跨请求复用，
		 * 不还原会让后续请求/任务在错误目录下解析相对路径。 */
		if ($this->orig_cwd && is_dir($this->orig_cwd)) {
			@chdir($this->orig_cwd);
		}

		parent::__destruct();
	}

	public function backup($argv = null)
	{
		/* T-BRI：本单元新增 /etc/cron.d/ep_backup_remote（hourly）后，一次耗时超过
		 * 一小时的备份会与下一轮 cron 重叠：两个进程写同一 filesavedir、互相
		 * purge binlog，会直接损坏备份包。这里用非阻塞 flock 互斥：
		 * 拿不到锁说明另一进程在跑，本轮直接跳过（不是错误，不告警）。
		 * 锁文件随进程退出自动释放，无陈旧锁残留问题。 */
		if ($this->os == 'lin' && !$this->acquireLock()) {
			/* 已有实例在跑，或锁目录/锁文件/flock 不可用：两种情况都不能安全并行备份。 */
			$this->showMsg("backup lock unavailable or already running, skip this round\n");
			return false;
		}

		if (!$this->check_ent()) {
			$this->showMsg("Not Support(Please contact us to buy)\n");
			return false;
		}

		if ($argv && $argv[0] == 'all') {
			$this->key = 'all';
		}
		else {
			if ($argv && $argv[0] == 'inc') {
				$this->key = 'inc';
			}
			else {
				if (!$this->checkBackup($this->time)) {
					return false;
				}
			}
		}

		/* T-BRI：非本地保存时校验远程根目录。FTP 沿用 ftp_dir；
		 * sftp/webdav/s3 的目录允许为空（直接落在各自根/桶前缀下）。 */
		$remote_type = $this->getRemoteType();

		if ($this->setting['backup_save_place'] != 'l' && $remote_type == 'ftp' && !$this->setting['ftp_dir']) {
			$this->showMsg("ftp dir not set\n");
			return false;
		}

		$this->showMsg('backup model ');

		if ($this->key != 'all') {
			$this->savedir = date('YmdfH', time());
			$this->showMsg("inc\n");
		}
		else {
			$this->savedir = date('Ymd', time());
			$this->savedir .= 'f';
			$this->showMsg("full\n");
		}

		if ($this->os != 'win') {
			putenv('LANG=en_US');

			if ($this->setting['backup_lowrun'] && function_exists('pcntl_setpriority')) {
				pcntl_setpriority(20);
			}
		}
		else {
			if ($this->setting['backup_lowrun'] && function_exists('win32_lowrun')) {
				win32_lowrun();
			}
		}

		// 备份时间只能在本轮全部成功后推进；若提前写入，失败的增量区间
		// 会被下一轮直接跳过，造成永久性数据缺口。
		$this->vhs = daocall('vhost', 'listVhost', array());
		// DAO 失败返回 false；原实现先 count(false)，PHP 8 会直接 TypeError，
		// 连后面的空列表判断都无法执行。
		if (!is_array($this->vhs) || count($this->vhs) <= 0) {
			$this->showMsg("vh count is less than 1 or vhost list failed\n");
			return false;
		}
		$count = count($this->vhs);

		/* T-BRI ignore_backup 全路径核对（1/4）：汇总被忽略站点绑定的库名，
		 * 供 backupMysqlFull / backupMysqlSingleInc / backupMysqlSingleFull
		 * 三个数据库路径统一跳过（此前只有 SingleFull 生效）。 */
		foreach ($this->vhs as $vh) {
			if ($vh['ignore_backup'] == 1) {
				if ($vh['db_name']) {
					$this->ignoredatabase[] = $vh['db_name'];
				}
			}
		}

		if (!$this->setting['backup_dir']) {
			$this->showMsg("backup save dir not set\n");
			return false;
		}

		$this->filesavedir = $this->setting['backup_dir'] . $this->savedir . '/';

		if (!file_exists($this->setting['backup_dir'])) {
			if (!@mkdir($this->setting['backup_dir'], 0700) && !is_dir($this->setting['backup_dir'])) {
				$this->showMsg("backup save dir create failed\n");
				return false;
			}
		}

		if (!file_exists($this->filesavedir)) {
			if (!@mkdir($this->filesavedir, 0700) && !is_dir($this->filesavedir)) {
				$this->showMsg("backup task dir create failed\n");
				return false;
			}
		}

		$failed = 0;

		if ($this->isbackup_web) {
			$this->showMsg($count . " vh need backup\n");
			$i = 0;

			foreach ($this->vhs as $vh) {
				++$i;
				$this->showMsg('backuping vh ' . $vh['name'] . ' (' . $i . '/' . $count . ') ...');

				if ($vh['ignore_backup'] == 1) {
					$this->showMsg(" Ignore done\n");
					continue;
				}

				$savefilename = $this->backupWeb($vh);

				if ($savefilename === false) {
					$this->showMsg($vh['name'] . " backupweb savefilename is return false\n");
					/* 单个站点失败不能被随后的 success 掩盖：cron 只看日志，
					 * 原实现继续清理并打印 success，等于宣称「全部备份完成」。 */
					++$failed;
					continue;
				}

				/* 远程上传失败时，save_place=r 的部署没有第二份副本，
				 * 原实现忽略返回值仍按成功收尾。 */
				if ($this->remotePush($savefilename) === false) {
					$this->showMsg($vh['name'] . " remote push failed\n");
					++$failed;
					continue;
				}

				$this->showMsg("done\n");
			}
		}

		$this->showMsg('backuping etc ....');
		if ($this->backupEtc() === false) {
			++$failed;
			$this->showMsg("failed\n");
		}
		else {
			$this->showMsg("done\n");
		}
		$this->showMsg('backuping mysql....');
		if ($this->backupMysql() === false) {
			++$failed;
			$this->showMsg("failed\n");
		}
		else {
			$this->showMsg("done\n");
		}

		if ($failed > 0) {
			// 失败时保留本地文件，禁止继续清理远程历史或删除唯一可重传的副本。
			$this->showMsg("backup finished, {$failed} task(s) failed");
			return false;
		}

		$time_saved = $this->changeBackupTime($this->time);
		$all_time_saved = true;

		if ($this->key == 'all') {
			$all_time_saved = $this->changeLastAllTime($this->time);
		}

		if (!$time_saved || !$all_time_saved) {
			$this->showMsg('backup files created, but backup time metadata update failed');
			return false;
		}

		if ($this->setting['backup_save_place'] != 'l') {
			$this->delBackupFile();
		}

		if ($this->setting['backup_save_place'] != 'r') {
			$this->delLocalDir($this->setting['backup_dir'] . $this->savedir);
		}

		$this->delLocalExDir();
		$this->showMsg('success');
		return true;
	}

	/**
	 * 删除本地备份目录
	 * r为只保存远程
	 */
	private function delLocalDir($dir)
	{
		if ($this->setting['backup_save_place'] == 'r') {
			return @rmdir($dir);
		}

		return true;
	}

	/**
	 * 删除本地备份过期保存文件
	 * 条件取决于备份保存时间
	 * Enter description here ...
	 */
	private function delLocalExDir()
	{
		$rd = opendir($this->setting['backup_dir']);

		if (!$rd) {
			$this->showMsg('opendir ' . $this->setting['backup_dir'] . " failed\n");
			return false;
		}

		$save_day = $this->setting['backup_save_day'];
		$del_time = $this->setting['backup_last_time'] - $save_day * 86400;
		$del_date = date('Ymd', $del_time);

		while (($dir = readdir($rd)) !== false) {
			if ($dir == '.' || $dir == '..') {
				continue;
			}

			$localdir = substr($dir, 0, 8);
			$f = substr($dir, 8, 1);

			if ($f != 'f') {
				echo $dir . " is not backup dir\n";
				continue;
			}

			if (is_dir($this->setting['backup_dir'] . $dir) && $localdir < $del_date) {
				$op = opendir($this->setting['backup_dir'] . $dir);

				while (($file = readdir($op)) !== false) {
					if ($file == '.' || $file == '..') {
						continue;
					}

					unlink($this->setting['backup_dir'] . $dir . '/' . $file);
				}

				closedir($op);
				/* 目录为空且 rmdir 使用绝对路径，无需 chdir（原实现会改变进程工作目录）。 */
				rmdir($this->setting['backup_dir'] . $dir);
			}
		}

		closedir($rd);
	}

	/**
	 * 删除本地压缩文件
	 * ftp上传完以后调用
	 * @param  $file
	 */
	private function delLocalfile($file)
	{
		if ($this->setting['backup_save_place'] == 'r') {
			return unlink($file);
		}

		return true;
	}

	/**
	 * 备份单个的网站,属循环调用.
	 * Enter description here ...
	 * @param  $vh array
	 * @param  $backsavedir
	 * @param  $time
	 * @param  $backupfile
	 */
	private function backupWeb($vh)
	{
		$doc_root = $vh['doc_root'];
		$time = $this->date;
		$end_char = substr($doc_root, 0 - 1);
		if ($end_char == '/' || $end_char == '\\') {
			$doc_root = substr($doc_root, 0, strlen($doc_root) - 1);
		}

		$fdir = $doc_root;
		$txt = $fdir . '/' . $this->getFilename($vh['name']);
		@unlink($txt);
		$nbtxt = $fdir . '/' . $this->getFilename($vh['name'] . '.nb');
		@unlink($nbtxt);
		$result = $this->listBackupfile($doc_root);

		if ($result === false) {
			$this->showMsg("web: enumerate backup files failed\n");
			return false;
		}

		// 完整清单写入失败时不能继续：后续 nb 清单即便写成功，7z 也只会打包
		// 残缺清单里的文件，站点备份被当成成功却缺数据。
		if (!$this->writeListFile($result[0], $txt, $vh)) {
			$this->showMsg("web: writelistfile failed\n");
			return false;
		}
		$result[1][] = $nbtxt;
		$result[1][] = $txt;

		if (!$this->writeListFile($result[1], $nbtxt, $vh)) {
			$this->showMsg("web: writelistfile failed\n");
			return false;
		}

		$filename = $this->getFilename($vh['name'] . '.nb');

		/* 清单里的路径是相对 doc_root 的，7z 必须在站点根下执行。chdir 失败
		 * 时原实现继续用上一个工作目录（甚至是 /），备份会打包错文件或直接
		 * 失败；这里直接中止并清掉刚写的清单。 */
		if (!@chdir($fdir)) {
			$this->showMsg('chdir to ' . $fdir . " failed\n");
			@unlink($txt);
			@unlink($nbtxt);
			return false;
		}
		/* T05-M6：vhost 名参与拼命令，转义后作为单个 7z 参数，防止命令注入。
		 * T-BRI：命令内用转义串，返回值改为未转义的真实路径 —— 此前返回
		 * escapeshellarg() 结果，带引号的路径让分卷探测 file_exists() 永远
		 * 命中不到，远程上传被静默跳过（本会话远端实测：WebDAV 靶收不到
		 * 任何文件；S3 未起靶，按同一机制推断）。 */
		$realfile = $this->filesavedir . $vh['name'] . '.web.7z';
		$savefilename = escapeshellarg($realfile);
		$cmd = $this->get7zcmd();
		$cmd .= $savefilename;

		if ($this->os == 'win') {
			$cmd .= ' -scsWIN';
		}

		$cmd .= ' -y ' . escapeshellarg('@' . $filename);
		$this->showCmd("backupweb cmd=\n");
		$this->showCmd($cmd);
		$this->showCmd("\n");
		exec($this->withTimeout($cmd), $out, $status);
		if ($status != 0 && $status != 0 - 1) {
			print_r($out);
			$this->showMsg('backup ' . $vh['name'] . " not successfuly\n");
			return false;
		}

		unlink($txt);
		unlink($nbtxt);
		return $realfile;
	}

	/**
	 * mysql备份控制函数
	 * @param $key
	 * @param $backsavedir
	 */
	private function backupMysql()
	{
		if ($this->setting['backup_mysql'] != 1) {
			$this->showMsg("mysql: backup_mysql not start\n");
			// 明确关闭数据库备份是正常跳过，不应让整轮网站备份被记为失败。
			return true;
		}

		$G = $GLOBALS['node_cfg']['localhost'];
		$this->db_user = $G['db_user'];
		$this->db_passwd = $G['db_passwd'];
		$this->db_port = $G['db_port'];
		$this->db_host = $G['db_host'] ? $G['db_host'] : 'localhost';
		if (!$this->db_user || !$this->db_passwd) {
			$this->showMsg("mysql:  db user or passwd not set\n");
			return false;
		}

		/* T-BRI：DSN 之前硬编码 host=localhost —— 在 docker 部署里 mysql 是独立
		 * 容器（node.cfg db_host=mysql，无本地 unix socket），PDO 直接 2002 致命
		 * 崩溃；本单元新增 hourly cron 后这会成为每小时一次的 fatal。改为与
		 * mysqldump 命令同口径的 db_host，并把连接失败降级为可诊断的 showMsg。 */
		/* db_port 在本项目部署里可能为空串（远端 node.cfg.php 实测），
		 * 空 port 段会让 PDO 报 invalid specifier，只在有值时拼接。 */
		$db_port = intval($this->db_port);
		$dsn = 'mysql:host=' . $this->db_host;

		if ($db_port > 0) {
			$dsn .= ';port=' . $db_port;
		}
		/* CVE-2026-151070：连接固定 utf8mb4，避免 gb18030 等连接字符集下
		 * mysqlnd 字符串转义可被多字节尾字节绕过。 */
		$dsn .= ';charset=utf8mb4';

		try {
			/* 本类所有 mysql 操作按 query()/exec() 返回 false 判错（如 flush logs、
			 * SHOW DATABASES）。PHP 8 的 PDO 默认 ERRMODE_EXCEPTION，SQL 失败
			 * （缺 RELOAD 权限、binlog 关闭等）会抛异常中断整轮备份，`=== false`
			 * 分支永远走不到，故显式静默。 */
			$pdo = new PDO($dsn, $this->db_user, $this->db_passwd, array(
				PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT,
				PDO::ATTR_TIMEOUT => 10,
			));
		}
		catch (Throwable $e) {
			$this->showMsg('mysql :pdo not connect (' . $e->getMessage() . ")\n");
			return false;
		}

		$result = $pdo->query('SHOW VARIABLES');

		if ($result === false) {
			$this->showMsg("mysql: SHOW VARIABLES failed\n");
			return false;
		}

		$datadir = '';

		foreach ($result as $r) {
			if ($r['Variable_name'] == 'log_bin') {
				$this->log_bin = 'on';
			}

			if ($r['Variable_name'] == 'datadir') {
				$datadir = $r['Value'];
			}
		}

		if (!$datadir) {
			$this->showMsg("mysql: not find mysql datadir\n");
			return false;
		}

		$this->mysql_data_dir = $datadir;

		if ($this->backup_mysql_single) {
			return $this->backupMysqlSingle($pdo);
		}

		if ($this->key != 'all') {
			$file = $this->backupMysqlInc($pdo);
		}
		else {
			$file = $this->backupMysqlFull($pdo);
		}

		// 原实现无论 dump/压缩/上传结果如何都返回 null，外层固定打印 done。
		// 将失败逐层返回，避免数据库没有备份却推进增量时间戳。
		if ($file === false || $this->remotePush($file) === false) {
			return false;
		}

		return true;
	}

	private function backupMysqlSingleInc($pdo)
	{
		$selectresult0 = $pdo->query('show databases');

		if ($selectresult0 === false) {
			$this->showMsg("mysql: show databases failed\n");
			return false;
		}

		$databases = $selectresult0->fetchAll();
		$this->databases = array();

		foreach ($databases as $row) {
			if ($row[0] == 'information_schema' || $row[0] == 'performance_schema') {
				continue;
			}

			$this->databases[] = $row[0];
		}

		/* MySQL 8.4 兼容：见 queryCompat() 注释（SHOW MASTER LOGS 已移除）*/
		$selectresult = $this->queryCompat($pdo, 'show binary logs', 'show master logs');

		if (!$selectresult) {
			$this->showMsg("mysql: show binary/master logs failed (log_bin off?)\n");
			return false;
		}

		$binfile = $selectresult->fetchAll();

		if (count($binfile) <= 0) {
			$this->showMsg("log-bin file count 0\n");
			return false;
		}

		$binfile0 = array();

		foreach ($binfile as $row) {
			$binfile0[] = $row[0];
		}

		if ($pdo->query('flush logs') === false) {
			$this->showMsg("mysql: flush logs before single incremental backup failed\n");
			return false;
		}
		/* MySQL 8.4 兼容：show binary logs 优先，回退 show master logs（5.7/8.0）。 */
		$selectlog = $this->queryCompat($pdo, 'show binary logs', 'show master logs');

		if (!$selectlog) {
			$this->showMsg("mysql: show binary logs after flush failed\n");
			return false;
		}

		$binfile = $selectlog->fetchAll();

		$binfile1 = array();

		foreach ($binfile as $row) {
			$binfile1[] = $row[0];
		}

		$count = count($binfile1);

		if ($count <= 0) {
			$this->showMsg("mysql: no binary logs after flush\n");
			return false;
		}

		$last_log_file = $binfile1[$count - 1];
		$logbin = $this->getBinlogCmd();

		if (!chdir($this->mysql_data_dir)) {
			$this->showMsg('chdir ' . $this->mysql_data_dir . " failed\n");
			return false;
		}

		$filestr = '';
		$filestr = trim($filestr);
		$process = new Process();
		$failed = 0;

		foreach ($this->databases as $database) {
			/* T-BRI ignore_backup 全路径核对（3/4）：独立增量同样要跳过忽略库 */
			if (in_array($database, $this->ignoredatabase)) {
				$this->showMsg($database . " ignore\n");
				continue;
			}

			unset($cmd);
			unset($cmd2);
			$cmd[] = $logbin;

			foreach ($binfile0 as $file) {
				$cmd[] = $this->mysql_data_dir . $file;
			}

			$cmd[] = '--database=' . $database;
			$savefile = $this->filesavedir . $database . '.sql.7z';
			$cmd2 = $this->get7zcmdArray($savefile);
			$cmd2[] = '-si' . $database . '.sql';
			$processhandle = $process->run(array($cmd, $cmd2), null, $pipes);
			/* 补齐全部实参：result() 的可选参数在 $err 之前，PHP 7.1+ 视为必填，
			 * 只传 2 个会抛 ArgumentCountError，独立增量备份每条库都中断。 */
			$result = $process->result($processhandle, $pipes, null, null, '-', $err);
			if ($result != 0 && $result != 0 - 1) {
				$this->showMsg('error:backupMysqlSingleInc ' . $database . ' result=' . $result . "\n");
				++$failed;
				continue;
			}

			if ($this->remotePush($savefile) === false) {
				++$failed;
			}
		}

		// 任一数据库失败就绝不能 purge binlog：原实现 continue 后仍清理日志，
		// 使失败数据库连用于重放恢复的原始增量也被删除。
		if ($failed > 0) {
			$this->showMsg('backupMysqlSingleInc: ' . $failed . " database(s) failed; binlogs preserved\n");
			return false;
		}

		return (bool) $this->purgeMysqlLogs($pdo, $last_log_file);
	}

	/**
	 * mysql增量备份
	 * */
	private function backupMysqlInc($pdo)
	{
		if ($pdo->query('flush logs') === false) {
			$this->showMsg("mysqlInc: flush logs failed\n");
			return false;
		}
		/* MySQL 8.4 兼容：SHOW MASTER LOGS 已被移除（实测 8.4.13 报 1064），
		 * 先试 SHOW BINARY LOGS，失败回退旧写法，保持 5.7/8.0 可用。 */
		$result = $this->queryCompat($pdo, 'SHOW BINARY LOGS', 'SHOW MASTER LOGS');

		if (!$result) {
			$this->showMsg("mysqlInc: show binary/master logs failed\n");
			return false;
		}

		$log_ret = $result->fetchAll();
		$count = count($log_ret);

		if ($count <= 0) {
			$this->showMsg("mysqlInc: show master logs  count is less than 1\n");
			return false;
		}

		$log_list = array();
		$i = 0;

		while ($i < $count - 1) {
			$log_list[] = $log_ret[$i]['Log_name'];
			++$i;
		}

		$max_log_file = $log_ret[$count - 1]['Log_name'];

		/* T-84：原实现把 backupmysql.txt / mysql.nb.txt 写进 datadir 并 chdir 到
		 * datadir 跑 7z。拆分容器部署里 datadir（/var/lib/mysql）对 kangle 只读
		 * 挂载（compose ./data/mysql:/var/lib/mysql:ro，安全考虑不给 web 容器
		 * 写 MySQL 数据文件的权限），写清单必然失败；且 writeListFile 的
		 * “按目录前缀裁剪”逻辑对 Log_name 这种裸文件名会把整行裁成空串，
		 * 清单实际是无效的。改为：把待归档 binlog 复制进 filesavedir 暂存，
		 * 清单文件直接写裸文件名（7z 归档布局与 restore.api.php restoreMysqlInc
		 * 期望的 平铺 binlog.NNNNNN + backupmysql.txt 完全一致），归档后清掉暂存，
		 * 仅保留 mysql.sql.7z。 */
		if (!is_dir($this->filesavedir) && !@mkdir($this->filesavedir, 0700, true)) {
			$this->showMsg('backupMysqlInc: mkdir ' . $this->filesavedir . " failed\n");
			return false;
		}

		foreach ($log_list as $binname) {
			if (!@copy($this->mysql_data_dir . $binname, $this->filesavedir . $binname)) {
				$this->showMsg('backupMysqlInc: copy binlog ' . $binname . ' failed (datadir not mounted?)' . "\n");
				return false;
			}
		}

		if (!$this->writeFlatListFile($log_list, $this->filesavedir . MYSQL_LIST_FILE)) {
			return false;
		}

		$nb_list = $log_list;
		$nb_list[] = MYSQL_LIST_FILE;

		if (!$this->writeFlatListFile($nb_list, $this->filesavedir . 'mysql.nb.txt')) {
			return false;
		}

		$filename = 'mysql.sql.7z';
		$cmd = $this->get7zcmd();
		$cmd .= escapeshellarg($this->filesavedir . $filename);
		$cmd .= ' ' . escapeshellarg('@mysql.nb.txt');

		if (!chdir($this->filesavedir)) {
			$this->showMsg('backupMysqlInc: chdir ' . $this->filesavedir . " failed\n");
			return false;
		}

		$this->showMsg("backupmysqlinc cmd=\n");
		$this->showCmd($cmd);
		$this->showMsg("\n");
		exec($this->withTimeout($cmd), $out, $status);
		if ($status != 0 && $status != 0 - 1) {
			$this->showMsg("backup mysqlinc falied\n");
			return false;
		}

		foreach ($log_list as $binname) {
			@unlink($this->filesavedir . $binname);
		}

		@unlink($this->filesavedir . MYSQL_LIST_FILE);
		@unlink($this->filesavedir . 'mysql.nb.txt');
		$this->purgeMysqlLogs($pdo, $max_log_file);
		return $this->filesavedir . $filename;
	}

	/**
	 * 按行原样写出清单文件（不做路径前缀裁剪），供 backupMysqlInc 暂存清单使用。
	 * @param array  $lines
	 * @param string $filename
	 * @return boolean
	 */
	private function writeFlatListFile($lines, $filename)
	{
		$fp = fopen($filename, 'wt');

		if (!$fp) {
			$this->showMsg('open ' . $filename . " to write failed\n");
			return false;
		}

		// 清单文件短写会让后续 7z/增量备份漏掉文件，而备份流程仍报成功；
		// 原实现忽略 fwrite 结果。现校验每行写入长度与关闭结果。
		$ok = true;

		foreach ($lines as $line) {
			$row = $line . "\n";

			if (@fwrite($fp, $row) !== strlen($row)) {
				$ok = false;
			}
		}

		if (!@fclose($fp) || !$ok) {
			$this->showMsg('write ' . $filename . " failed\n");
			return false;
		}

		return true;
	}

	/**
	 * mysql全备份
	 * */
	private function backupMysqlFull($pdo)
	{
		$filename = 'mysql.sql.7z';

		if ($this->os == 'win') {
			$cmd = $this->getMysqldumpChCmd();
		}
		else {
			$cmd = $this->getMsqldumpCmd();
		}

		/* T-BRI ignore_backup 全路径核对（2/4）：此前一律 --all-databases，
		 * 站点被勾选「忽略备份」时其数据库仍会进入整库包。存在忽略库时
		 * 改为显式 --databases 列表（排除系统库 + ignoredatabase）；
		 * 无忽略库时保持 --all-databases 原语义，零行为变化。 */
		$db_args = '--all-databases';
		$selected = $this->listBackupDatabases($pdo);

		if ($selected !== false) {
			if (count($selected) <= 0) {
				$this->showMsg("mysql: all databases ignored by ignore_backup, skip\n");
				return false;
			}

			$db_args = '--databases';

			foreach ($selected as $database) {
				$db_args .= ' ' . escapeshellarg($database);
			}
		}

		$cmd .= ' --flush-logs --single-transaction --master-data ' . $db_args . ' |';

		if ($this->os == 'win') {
			$cmd .= $this->get7zChCmd();
		}
		else {
			$cmd .= $this->get7zcmd();
		}

		$cmd .= ' ';
		$cmd .= escapeshellarg($this->filesavedir . $filename);
		$cmd .= ' -simysql.sql';

		if (!chdir($this->kangle_bin_dir)) {
			$this->showMsg('chdir to ' . $this->kangle_bin_dir . ' failed' . "\n");
			return false;
		}

		$this->showMsg("backupmysqlfull cmd=\n");
		$this->showCmd($cmd);
		$this->showMsg("\n");
		// 管道原来的退出码只代表 7z；mysqldump 失败时 7z 仍可能以 0 退出，
		// 从而把空包/半包当成功。Linux 下用 bash pipefail 保留任一阶段失败。
		$exec_cmd = $this->os == 'win' ? $cmd : 'bash -o pipefail -c ' . escapeshellarg($cmd);
		exec($this->withTimeout($exec_cmd), $out, $status);
		if ($status != 0 && $status != 0 - 1) {
			$this->showMsg('backupmysqlfull failed status=.' . $status . "\n");
			return false;
		}

		$this->purgeMysqlLogs($pdo);
		return $this->filesavedir . $filename;
	}

	/**
	 * MySQL 8.4 语句兼容：执行 $sql_primary，失败回退 $sql_fallback。
	 *
	 * 根因（远端 MySQL 8.4.13 取证）：`SHOW MASTER LOGS` / `PURGE MASTER LOGS`
	 * 在 8.4 已彻底移除（直接 1064 语法错误），旧代码里 `$pdo->query(...)->fetchAll()`
	 * 对 false 返回值调用 fetchAll() 即 Fatal —— 增量备份路径全灭。
	 * 新式写法 `SHOW BINARY LOGS` / `PURGE BINARY LOGS` 自 MySQL 5.x 起就与
	 * master 版同义并存，因此“新式优先 + 旧式回退”对 5.7/8.0/8.4 全覆盖。
	 *
	 * 注意：本框架的备份 PDO 已显式设为 ERRMODE_SILENT，query() 失败返回 false；
	 * try/catch 仅为防御未来全局改动。
	 * @param  PDO    $pdo
	 * @param  string $sql_primary  现代写法（优先）
	 * @param  string $sql_fallback 旧版写法（回退）
	 * @return PDOStatement|false
	 */
	private function queryCompat($pdo, $sql_primary, $sql_fallback)
	{
		try {
			$result = $pdo->query($sql_primary);

			if ($result !== false) {
				return $result;
			}
		}
		catch (Throwable $e) {
			/* 主语句异常时同样回退旧语句 */
		}

		return $pdo->query($sql_fallback);
	}

	/**
	 * 更新mysql的binlog，如果已备份，则通知mysql重新生成一份新的binlog文件
	 * @param unknown_type $pdo
	 * @param unknown_type $max_log_file
	 * @return boolean
	 */
	/* T-BRI：$max_log_file 改为可选 —— backupMysqlFull 一直按单参调用
	 * （purgeMysqlLogs($pdo)），而函数签名原要求两参，PHP 7.4 下直接
	 * ArgumentCountError 致命（远端实测 RC=255，日志见 purgeMysqlLogs ...
	 * exactly 2 expected）。函数体首行 `if (!$max_log_file)` 本就处理空值
	 * 分支（flush logs → 列 binlog → 取最新），补默认值即恢复设计语义。 */
	private function purgeMysqlLogs($pdo, $max_log_file = null)
	{
		if (!$max_log_file) {
			$pdo->query('flush logs');
			/* MySQL 8.4：SHOW MASTER LOGS 已移除 → 新式优先、旧式回退 */
			$result = $this->queryCompat($pdo, 'SHOW BINARY LOGS', 'SHOW MASTER LOGS');

			if (!$result) {
				$this->showMsg("bin-log not start\n");
				return true;
			}

			$log_ret = $result->fetchAll();

			if (count($log_ret) <= 0) {
				return false;
			}

			foreach ($log_ret as $log) {
				$log_names[] = $log[0];
			}

			$max_log_file = end($log_names);
		}

		/* MySQL 8.4 同样移除了 PURGE MASTER LOGS（远端实测 1064），
		 * 统一走 queryCompat 的新式优先 + 旧式回退。 */
		$purge_sql = 'PURGE BINARY LOGS TO \'' . $max_log_file . '\'';
		$purge_old = 'PURGE master LOGS TO \'' . $max_log_file . '\'';
		return (bool)$this->queryCompat($pdo, $purge_sql, $purge_old);
	}

	/**
	 * 取得指定N个/所在位置
	 * 返回所在长度。
	 * @deprecated
	 * @param $doc_root
	 * @param $str
	 * @param $len
	 */
	private function getFwDirLen($doc_root, $str = '/', $len = 2)
	{
		$doclen = strlen($doc_root);
		$loc = 0;

		if (substr($doc_root, 0 - 1) != $str) {
			--$len;
		}

		$i = $doclen - 1;

		while (0 < $i) {
			if ($doc_root[$i] == $str) {
				++$loc;
			}

			if ($loc == $len) {
				return $i;
			}

			--$i;
		}

		return false;
	}

	/**
	 * 确认是否执行
	 * 已开启验证
	 * 是否已经在备份
	 * 是否为设置的天数
	 * 是否为设置的小时数
	 */
	private function checkBackup($now_time)
	{
		if (intval($this->setting['backup']) != 1) {
			$this->showMsg("backup not start\n");
			return false;
		}

		$all_time = $this->setting['backup_all_date'] * 86400 + $this->setting['last_all_time'] - 300;

		if ($all_time < $now_time) {
			$this->key = 'all';
			$now_hour = date('H', $now_time);

			if (intval($now_hour) != $this->setting['backup_hour']) {
				$this->showMsg($now_hour . '!=' . $this->setting['backup_hour'] . "\n");
				return false;
			}

			// 此处只选择全量模式；last_all_time 由 backup() 在整轮成功后
			// 统一提交，失败的全量备份不能把调度基线向前推进。
		}
		else {
			$this->key = 'inc';
			$set_date = $this->setting['backup_date'] ? $this->setting['backup_date'] : 168;
			$backup_time = $this->setting['backup_last_time'] + $set_date * 3600;

			if ($now_time < $backup_time) {
				$this->showMsg($now_time . '<' . $backup_time . "\n");
				return false;
			}
		}

		return true;
	}

	/**
	 * 非阻塞获取备份互斥锁（fail-closed：无法确认互斥就拒绝开跑）
	 *
	 * 两个备份进程同时写同一 filesavedir 并互相 purge binlog 会产出损坏包，
	 * 而损坏的备份仍会被当成可恢复数据，代价是数据丢失。因此锁目录建不出来、
	 * 锁文件打不开、flock 不可用或抢锁失败，一律视为“不能安全备份”并跳过。
	 *
	 * @return bool true=已持锁可以开跑；false=已有实例在跑或互斥不可用
	 */
	private function acquireLock()
	{
		if (!function_exists('flock')) {
			return false;
		}

		$dir = $this->kangle_dir . '/tmp/';

		if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
			return false;
		}

		/* 锁文件被预置为软链时 fopen 会跟到目标（面板配置/脚本），同机低权限
		 * 用户借此可让备份/恢复流程锁/改任意文件；拒绝软链。 */
		if (@is_link($dir . 'ep_backup.lock')) {
			return false;
		}

		$fp = @fopen($dir . 'ep_backup.lock', 'c');

		if (!$fp) {
			return false;
		}

		if (!@flock($fp, LOCK_EX | LOCK_NB)) {
			@fclose($fp);
			return false;
		}

		$this->lockfp = $fp;
		return true;
	}

	/**
	 * 当前远程存储类型（ftp|sftp|webdav|s3），默认 ftp 兼容旧配置
	 * @return string
	 */
	private function getRemoteType()
	{
		$type = isset($this->setting['backup_remote_type']) ? strtolower(trim($this->setting['backup_remote_type'])) : 'ftp';

		if (!in_array($type, array('ftp', 'sftp', 'webdav', 's3'))) {
			$type = 'ftp';
		}

		return $type;
	}

	/**
	 * 取得远程存储适配器（非 ftp 类型时使用）
	 * @return RemoteStorage|false
	 */
	private function getStorage()
	{
		if ($this->storage !== null) {
			return $this->storage === false ? false : $this->storage;
		}

		$storage = apicall('remotestorage', 'create', array($this->setting));

		if (!$storage) {
			$this->showMsg(apicall('remotestorage', 'getLastError', array()) . "\n");
			$this->storage = false;
			return false;
		}

		$this->storage = $storage;
		return $storage;
	}

	/**
	 * 需要进全量备份包的数据库列表。
	 * 返回 false 表示“无需过滤”（无忽略库，调用方保持 --all-databases 原语义）；
	 * 返回数组（可能为空）表示显式数据库白名单。
	 * @param  PDO $pdo
	 * @return array|false
	 */
	private function listBackupDatabases($pdo)
	{
		if (count($this->ignoredatabase) <= 0) {
			return false;
		}

		$result = $pdo->query('SHOW DATABASES');

		if (!$result) {
			// 查询失败时保守返回 false：保持原 --all-databases 行为，绝不悄悄丢库
			return false;
		}

		$selected = array();

		foreach ($result->fetchAll() as $row) {
			$name = $row[0];

			/* 与 backupMysqlSingleInc 的既有口径一致：只跳 information_schema /
			 * performance_schema（mysqldump 本身也拒绝导这两个）。
			 * mysql / sys 系统库保持进包 —— 原 --all-databases 行为就包含它们，
			 * 只在存在忽略库时才收窄，避免顺带改变恢复语义。 */
			if ($name == 'information_schema' || $name == 'performance_schema') {
				continue;
			}

			if (in_array($name, $this->ignoredatabase)) {
				$this->showMsg($name . " ignore\n");
				continue;
			}

			$selected[] = $name;
		}

		return $selected;
	}

	/**
	 * 远程上传统一入口：ftp 走原 ftp_* 通道（行为零变化），
	 * sftp/webdav/s3 走 remotestorage 适配器。
	 * @param  string $file 本地真实路径（未转义）
	 */
	private function remotePush($file)
	{
		if ($this->setting['backup_save_place'] == 'l') {
			return true;
		}

		/* backupMysqlFull 等路径失败时返回 false，这里统一短路，避免拼出
		 * “false.001” 这类幽灵文件名。 */
		if ($file === false || $file === '' || !is_string($file)) {
			return false;
		}

		if ($this->getRemoteType() == 'ftp') {
			return $this->ftpPush($file);
		}

		$storage = $this->getStorage();

		if (!$storage) {
			return false;
		}

		if (!$storage->mkDir($this->savedir)) {
			$this->showMsg($storage->getError() . "\n");
			return false;
		}

		/* 待推送清单：主包（不分卷时 7z 只产出它）+ 全部分卷 .001/.002/…
		 * 原 ftpPush 循环只探测分卷，单卷场景下主包会被静默漏传。 */
		$pending = array();

		if (is_file($file)) {
			$pending[] = $file;
		}

		for ($i = 1; $i < 1000; $i++) {
			$volume = $file . sprintf('.%03d', $i);

			if (!is_file($volume)) {
				break;
			}

			$pending[] = $volume;
		}

		if (count($pending) <= 0) {
			$this->showMsg('远程推送跳过：本地备份文件不存在 ' . $file . "\n");
			return false;
		}

		foreach ($pending as $new_file) {
			if (!$storage->putFile($new_file, $this->savedir . '/' . basename($new_file))) {
				$this->showMsg($storage->getError() . "\n");
				return false;
			}
		}

		// 必须等所有分卷上传成功后再删本地文件；原实现边传边删，第二卷
		// 失败时第一卷已删除，remote-only 模式会同时失去本地和完整远程副本。
		foreach ($pending as $new_file) {
			if (!$this->delLocalfile($new_file)) {
				$this->showMsg('本地已上传备份清理失败：' . $new_file . "\n");
				return false;
			}
		}

		return true;
	}

	/**
	 * ftp上传，同步模式
	 * @param  $file
	 */
	private function ftpPush($file)
	{
		if ($this->setting['backup_save_place'] == 'l') {
			return true;
		}

		if ($this->ftpconnect === false) {
			return false;
		}

		$ftp_backup_dir = '/' . $this->setting['ftp_dir'] . '/';
		$ftpdir = $ftp_backup_dir . $this->savedir;

		/* 待推送清单与 remotePush 对齐：主包（不分卷时 7z 只产出它）+
		 * 全部分卷 .001/.002/…。原实现只探测分卷，单卷场景下主包被静默漏传，
		 * 函数却返回 true，远程端实际没有任何备份。 */
		$pending = array();

		if (is_file($file)) {
			$pending[] = $file;
		}

		for ($i = 1; $i < 1000; $i++) {
			$volume = $file . sprintf('.%03d', $i);

			if (!file_exists($volume)) {
				break;
			}

			$pending[] = $volume;
		}

		if (count($pending) <= 0) {
			$this->showMsg('FTP 推送跳过：本地备份文件不存在 ' . $file . "\n");
			return false;
		}

		$first = true;

		foreach ($pending as $new_file) {
			$this->ftpconnect = $this->getFtpCon();

			if ($this->ftpconnect === false) {
				return false;
			}

			$ret = ftp_pasv($this->ftpconnect, true);

			if ($first) {
				@ftp_mkdir($this->ftpconnect, $ftp_backup_dir);
				@ftp_mkdir($this->ftpconnect, $ftpdir);
				$first = false;
			}

			if (!ftp_chdir($this->ftpconnect, $ftpdir)) {
				ftp_close($this->ftpconnect);
				return false;
			}

			$len = strrpos($new_file, '/');
			$len = ($len === false) ? strrpos($new_file, '\\') : $len;
			$filename = ($len === false) ? $new_file : substr($new_file, $len + 1);

			if (!ftp_put($this->ftpconnect, $filename, $new_file, FTP_BINARY)) {
				$msg = $new_file . " ftpput failed\n";
				$this->showMsg($msg);
				ftp_close($this->ftpconnect);
				return false;
			}

			ftp_close($this->ftpconnect);
		}

		// FTP 与适配器通道保持同一事务边界：全部分卷成功后才清理本地副本。
		foreach ($pending as $new_file) {
			if (!$this->delLocalfile($new_file)) {
				$this->showMsg('本地已上传备份清理失败：' . $new_file . "\n");
				return false;
			}
		}

		return true;
	}

	private function getFtpCon()
	{
		if (!$this->setting['ftp_host'] || !$this->setting['ftp_user'] || !$this->setting['ftp_passwd']) {
			$this->showMsg("put: not ftp connect parameter\n");
			$this->ftpconnect = false;
			return false;
		}

		// setting 表的 ftp_port 是字符串，空串/非法值直接传给 int 形参在 PHP 8 会抛
		// TypeError；同时显式给 15s 连接超时，避免不可达 FTP 按默认 90s 阻塞备份进程。
		$port = ep_ftp_normalize_port($this->setting['ftp_port']);
		$ftpcon = ftp_connect($this->setting['ftp_host'], $port, 15);

		if (!$ftpcon) {
			$this->ftpconnect = false;
			$this->showMsg("put: ftp not connect\n");
			return false;
		}

		$ftplogin = ftp_login($ftpcon, $this->setting['ftp_user'], $this->setting['ftp_passwd']);

		if (!$ftplogin) {
			$this->ftpconnect = false;
			$this->showMsg("put: ftp not login\n");
			return false;
		}

		$this->ftpconnect = $ftpcon;
		return $ftpcon;
	}

	public function check_ent()
	{
		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		// 节点配置缺失时 makeWhm() 返回 false，原实现直接 ->call() 在 PHP 8
		// 致命，整轮备份在授权检查阶段中断。
		if (!$whm) {
			return true;
		}

		$whmCall = new WhmCall('core.whm', 'info');
		$result = $whm->call($whmCall);

		// 调用失败时 $result 为 false，直接 ->get() 在 PHP 8 会抛
		// 「Call to a member function get() on bool」把整轮备份打成致命错误；
		// 授权判断本身仍保持放行（与原有行为一致）。
		if (!$result) {
			return true;
		}

		$type = $result->get('type');
		return true;
	}

	private function backupEtc()
	{
		$filename = 'etc.7z';

		if ($this->os == 'win') {
			$cmd = $this->get7zChCmd();
		}
		else {
			$cmd = $this->get7zcmd();
		}

		/* 通配符必须在引号外、目录必须整体转义：直接拼 ' . escapeshellarg($dir) . '*'
		 * 会让通配符落在一个未转义的词里，目录含空格/元字符时 shell 会重新解释。
		 * 改为先 chdir 到目录再打包 '.'，彻底绕开通配符与路径拼接。 */
		$etc_dir = rtrim($this->kangle_etc_dir, '/\\');
		$etc_real = realpath($etc_dir);

		if ($etc_real === false) {
			return false;
		}

		/* 通配符不能落在单引号内（7z 只识别自身展开的通配符，shell 不展开引号内 *）。
		 * 目录部分整体 escapeshellarg（空串返回 ''，仍是单个空参数而非未转义词），
		 * 通配符留在引号外；防空格/元字符注入的同时保持递归打包全部 etc 内容。 */
		$cmd .= ' ' . escapeshellarg($this->filesavedir . $filename) . ' ' . escapeshellarg($etc_real) . '*';

		if (!chdir($this->kangle_bin_dir)) {
			return false;
		}

		exec($this->withTimeout($cmd), $out, $status);
		if ($status != 0 && $status != 0 - 1) {
			print_r($out);
			$this->showMsg("backup etc failed\n");
			return false;
		}

		return $this->remotePush($this->filesavedir . $filename);
	}

	private function getBinlogCmd()
	{
		$filename = 'mysqlbinlog';

		if ($this->os == 'win') {
			$filename .= '.exe';
		}

		if (file_exists($this->kangle_bin_dir . $filename)) {
			return $this->kangle_bin_dir . $filename;
		}

		return $this->mysql_bin_dir . $filename;
	}

	private function mysqlEnv()
	{
		// mysql/mysqldump 在 Linux 与 Windows 均支持 MYSQL_PWD，口令不进入 argv。
		@putenv('MYSQL_PWD=' . $this->db_passwd);
	}

	private function getMysqldumpChCmd()
	{
		if ($this->os == 'win') {
			$cmd = 'mysqldump.exe';
		}
		else {
			$cmd = $this->kangle_bin_dir . 'mysqldump';
		}

		$this->mysqlEnv();
		$cmd .= ' -f -h ' . escapeshellarg($this->db_host) . ' -u ' . escapeshellarg($this->db_user);

		return $cmd;
	}

	private function getMsqldumpCmd()
	{
		$cmd = '"';
		$cmd .= $this->kangle_bin_dir . 'mysqldump';

		if ($this->os == 'win') {
			$cmd .= '.exe';
		}

		$this->mysqlEnv();
		$cmd .= '" -f -h ' . escapeshellarg($this->db_host) . ' -u ' . escapeshellarg($this->db_user);

		return $cmd;
	}

	/**
	 * 给外部命令加 OS 级超时，避免 7z / mysqldump 挂起时长期占用备份锁。
	 *
	 * 仅在能找到 coreutils timeout 时生效（Linux）；Windows / macOS 未安装
	 * timeout 时保持原命令，不改变既有行为。可用 EP_BACKUP_TIMEOUT 覆盖秒数。
	 */
	private function withTimeout($cmd, $seconds = 7200)
	{
		return ep_cmd_timeout($cmd, $seconds, 'EP_BACKUP_TIMEOUT');
	}

	private function get7zcmdArray($file)
	{
		$z7exe = $this->kangle_bin_dir . '7z';

		if ($this->os == 'win') {
			$z7exe .= '.exe';
		}

		$cmd[] = $z7exe;
		$cmd[] = 'a';
		$cmd[] = $file;

		if ($this->setting['backup_passwd']) {
			$cmd[] = '-p' . $this->setting['backup_passwd'];
			$cmd[] = '-mhe';
		}

		if ($this->os == 'win') {
			$cmd[] = '-ssw';
		}

		// 历史库/脏数据可能含 shell 元字符：拼进命令前统一归一化为纯数字。
		$cmd[] = '-v' . ep_backup_volume_size(isset($this->setting['volumn_size']) ? $this->setting['volumn_size'] : '') . 'm';
		return $cmd;
	}

	private function get7zcmd()
	{
		$cmd = '';

		if ($this->os == 'win') {
			$cmd = '"';
		}

		$cmd .= $this->kangle_bin_dir . '7z';

		if ($this->os == 'win') {
			$cmd .= '.exe';
			$cmd .= '"';
		}

		$cmd .= '  a';

		if ($this->setting['backup_passwd']) {
			// 加密密码属于用户配置，可能包含空格、$() 或引号；作为单个 shell
			// 参数传递，既防命令注入也避免密码被拆成多个 7z 参数。
			$cmd .= ' -p' . escapeshellarg($this->setting['backup_passwd']) . ' -mhe';
		}

		if ($this->os == 'win') {
			$cmd .= ' -ssw';
		}

		$cmd .= ' -v' . ep_backup_volume_size(isset($this->setting['volumn_size']) ? $this->setting['volumn_size'] : '') . 'm ';
		return $cmd;
	}

	/**
	 *
	 * .' -mhe'防止加密后还可以看到压缩包内文件列表,把头也加密
	 * */
	private function get7zChCmd()
	{
		if ($this->os == 'win') {
			$cmd = '7z.exe';
		}
		else {
			$cmd = $this->kangle_bin_dir . '7z';
		}

		$cmd .= ' a';

		if ($this->setting['backup_passwd']) {
			// 加密密码属于用户配置，可能包含空格、$() 或引号；作为单个 shell
			// 参数传递，既防命令注入也避免密码被拆成多个 7z 参数。
			$cmd .= ' -p' . escapeshellarg($this->setting['backup_passwd']) . ' -mhe';
		}

		if ($this->os == 'win') {
			$cmd .= ' -ssw';
		}

		$cmd .= ' -v' . ep_backup_volume_size(isset($this->setting['volumn_size']) ? $this->setting['volumn_size'] : '') . 'm ';
		return $cmd;
	}

	private function delBackupFile()
	{
		if (intval($this->setting['backup_save_day']) <= 0) {
			return false;
		}

		$del_time = $this->setting['backup_last_time'] - $this->setting['backup_save_day'] * 86400;
		$ddate = date('Ymd', $del_time);

		/* T-BRI：非 FTP 类型改走适配器（listDirs/deleteDir），
		 * FTP 保持原有实现，home 相对目录语义零变化。 */
		if ($this->getRemoteType() != 'ftp') {
			$storage = $this->getStorage();

			if (!$storage) {
				return false;
			}

			$dirlist = $storage->listDirs('');

			if (!is_array($dirlist)) {
				$this->showMsg('远程目录列举失败：' . $storage->getError() . "\n");
				return false;
			}

			if (count($dirlist) <= 0) {
				return false;
			}

			foreach ($dirlist as $d) {
				if (intval($d) <= 0) {
					continue;
				}

				if (substr($d, 0, 8) < $ddate) {
					if (!$storage->deleteDir($d)) {
						$this->showMsg('远程过期目录删除失败：' . $d . ' ' . $storage->getError() . "\n");
					}
				}
			}

			return true;
		}

		$ftpcon = $this->getFtpCon();

		if (!$ftpcon) {
			return false;
		}

		$ret = ftp_pasv($ftpcon, true);

		/* 进入配置的备份根目录失败时必须中止：否则下面枚举的是 FTP 登录根目录，
		 * 后续会按日期前缀删除与备份无关的同名目录。 */
		if (!@ftp_chdir($ftpcon, $this->setting['ftp_dir'])) {
			$this->showMsg('无法进入 FTP 备份目录 ' . $this->setting['ftp_dir'] . "\n");
			ftp_close($ftpcon);
			return false;
		}

		$dirlist = ftp_nlist($ftpcon, '.');

		// ftp_nlist() 失败返回 false，PHP 8 下 count(false) 是 TypeError。
		if (!is_array($dirlist) || count($dirlist) <= 0) {
			ftp_close($ftpcon);
			return false;
		}

		foreach ($dirlist as $d) {
			if (intval($d) <= 0) {
				continue;
			}

			if (substr($d, 0, 8) < $ddate) {
				/* 切换进待删目录失败时绝不能继续：此时工作目录仍是备份根目录，
				 * 枚举后逐个 ftp_delete 会把根目录下的其他备份一并删掉。 */
				if (!@ftp_chdir($ftpcon, $d)) {
					$this->showMsg('无法进入 FTP 目录 ' . $d . "，跳过清理\n");
					continue;
				}

				$dellist = ftp_nlist($ftpcon, '.');

				if (is_array($dellist)) {
					foreach ($dellist as $df) {
						ftp_delete($ftpcon, $df);
					}
				}

				// 回不到备份根目录说明连接异常，后续 rmdir 会对错误目录操作。
				if (!@ftp_chdir($ftpcon, $this->setting['ftp_dir'])) {
					$this->showMsg("FTP 目录回退失败，停止清理\n");
					break;
				}

				ftp_rmdir($ftpcon, $d);
			}
		}

		ftp_close($ftpcon);
	}

	/**
	 * @param array $list_content
	 * @param string $filename
	 * @param array $vh|null=mysql
	 * @return boolean
	 */
	private function writeListFile($list_content, $filename, $vh = null)
	{
		/* $vh 缺省为 null（整库备份清单）：必须先判定再取下标，
		 * 否则 PHP 8 会报 Trying to access array offset on null。 */
		if (!$vh) {
			// mysql_data_dir 在未初始化时是 null，strlen(null) 在 PHP 8.1+ 弃用。
			$dir = strval($this->mysql_data_dir);
			$name = 'backupmysql';
		}
		else {
			$dir = isset($vh['doc_root']) ? strval($vh['doc_root']) : '';
			$name = isset($vh['name']) ? $vh['name'] : '';
		}

		$cut_len = strlen($dir);
		if (substr($dir, 0 - 1) != '\\' && substr($dir, 0 - 1) != '/') {
			$cut_len += 1;
		}

		$this->delLocalfile($filename);
		/* 清单文件写在站点根（站点用户可写），若直接 fopen('wt')，用户可预置
		 * 同名符号链接，诱导面板（root）把清单写进 /etc 等目录。改为同目录
		 * 随机临时文件 + 'xb' 独占创建，最后 rename 原子替换（rename 只替换
		 * 链接本身，不会跟随）。 */
		$tmp = $filename . '.ep-tmp.' . bin2hex(random_bytes(8));
		$fp = @fopen($tmp, 'xb');

		if (!$fp) {
			$this->showMsg('open ' . $filename . " to write failed\n");
			return false;
		}

		if (count($list_content) <= 0) {
			$this->showMsg("list_content count is less than 1 \n");
			@fclose($fp);
			@unlink($tmp);
			return false;
		}

		$ok = true;

		foreach ($list_content as $file) {
			$nbtxt = $this->getFilename($name . '.nb');

			if (strstr($file, $nbtxt)) {
				continue;
			}

			if (0 < $cut_len) {
				$file = substr($file, $cut_len);
			}

			$row = $file . "\n";

			// 磁盘满短写会得到一个不完整的文件清单，7z 只打包清单内的文件，
			// 备份看起来成功但内容缺失；必须校验每行写入长度。
			if (@fwrite($fp, $row) !== strlen($row)) {
				$ok = false;
			}
		}

		$closed = @fclose($fp);

		// Windows 的 rename() 不能覆盖已存在目标，先删旧清单；即使站点用户
		// 在此期间再放一个同名链接，rename 也只替换链接本身，不会跟随写入。
		if ($closed && $ok) {
			@unlink($filename);

			if (@rename($tmp, $filename)) {
				return true;
			}
		}

		@unlink($tmp);
		$this->showMsg('write ' . $filename . " failed\n");
		return false;
	}

	/**
	 * 备份，列出需要备份的文件
	 * 如果有上次备份时间，返回增量备份，否则返回整个目录文件
	 * 返回数组
	 * */
	private function listBackupfile($dir)
	{
		$last_all_time = intval($this->setting['last_all_time']);
		$backuptime = intval($this->setting['backup_last_time']);
		$ctime = 0;

		if ($this->key != 'all') {
			$ctime = $backuptime;
		}

		$result = array(array(), array());

		if ($this->listFileEx($result, $dir, $ctime) === false) {
			return false;
		}

		return $result;
	}

	private function getFilename($vhost)
	{
		return $vhost . '.txt';
	}

	/**
	 *
	 * Enter description here ...
	 * @param unknown_type $result
	 * @param unknown_type $dir
	 * @param unknown_type $ctime
	 */
	public function listFileEx(&$result, $dir, $ctime, $level = 0)
	{
		// 原实现先 opendir 再检查路径，目录不可读时 readdir(false) 在 PHP 8
		// 直接 TypeError；递归失败还会被忽略，生成缺文件的“成功”备份。
		if (!is_dir($dir)) {
			$this->showMsg($dir . " not found\n");
			return false;
		}

		$rd = @opendir($dir);

		if ($rd === false) {
			$this->showMsg($dir . " cannot be read\n");
			return false;
		}

		$ok = true;

		while (($file = readdir($rd)) !== false) {
			if ($file == '.' || $file == '..') {
				continue;
			}

			if ($level == 0) {
				if ($file == 'backup' || $file == 'logs') {
					continue;
				}
			}

			$path = $dir . '/' . $file;

			/* 站点用户对自己目录有写权限，可创建指向 / 或上级目录的软链。
			 * opendir/stat 默认跟随软链，备份进程又以 root 运行，递归会读出
			 * 整个文件系统（软链成环时还会无限循环、撑爆备份盘）。直接跳过
			 * 软链，并明确记录，避免生成「成功但缺内容」的备份。 */
			if (is_link($path)) {
				$this->showMsg('skip symlink ' . $path . "\n");
				continue;
			}

			$info = @stat($path);

			if ($info === false) {
				$ok = false;
				continue;
			}

			if ($info[2] & S_IFDIR) {
				if ($this->listFileEx($result, $path, $ctime, $level + 1) === false) {
					$ok = false;
				}
			}
			else {
				$result[0][] = $path;
				if ($ctime < $info[9] || $ctime < $info[10]) {
					$result[1][] = $path;
				}
			}
		}

		closedir($rd);
		return $ok;
	}

	private function maskCmd($cmd)
	{
		$cmd = preg_replace('/MYSQL_PWD=(\'[^\']*\'|"[^"]*"|\S+)/', 'MYSQL_PWD=***', $cmd);
		$cmd = preg_replace('/(^|\s)-p(\S+)/', '$1-p***', $cmd);
		$cmd = preg_replace('/(--password=)(\S+)/', '$1***', $cmd);
		return $cmd;
	}

	private function showCmd($cmd)
	{
		if ($this->setting['showCmd'] == 'out') {
			echo $this->maskCmd($cmd);
		}
	}

	private function showMsg($msg)
	{
		echo $msg . "\n";
	}

	/**
	 * 全备份时间
	 * */
	private function changeLastAllTime($time)
	{
		return daocall('setting', 'add', array('last_all_time', $time));
	}

	/**
	 * 备份成功后，更改备份时间
	 * */
	private function changeBackupTime($time)
	{
		return daocall('setting', 'add', array('backup_last_time', $time));
	}

	/**
	 * 备份顺序
	 */
	private function changeBackupKey($key)
	{
		return daocall('setting', 'add', array('backup_key', $key));
	}

	private function backupMysqlSingle($pdo)
	{
		if ($this->key != 'all') {
			return $this->backupMysqlSingleInc($pdo);
		}

		return $this->backupMysqlSingleFull($pdo);
	}

	/**
	 * @deprecated
	 * 全备份，每个数据库分别备份
	 * @param $vh
	 * @param $backsavedir
	 * @param $time
	 */
	public function backupMysqlSingleFull($pdo)
	{
		$sql = 'SHOW DATABASES';
		/* 与 backupMysql() 的 PDO 分支同口径：db_port 有值时必须带上。
		 * 原实现硬编码默认端口，数据库跑在非 3306 端口时整库独立备份
		 * 直接连不上并报「不能连接数据库」，而 PDO 路径却是通的。 */
		$db_port = intval($this->db_port);
		$conn = $db_port > 0
			? @mysqli_connect($this->db_host, $this->db_user, $this->db_passwd, '', $db_port)
			: @mysqli_connect($this->db_host, $this->db_user, $this->db_passwd);

		if (!$conn) {
			$this->showMsg('不能连接数据库: ' . mysqli_connect_error());
			return false;
		}
		/* 与 PDO 路径一致固定 utf8mb4，避免服务器默认 gb18030 等字符集触发
		 * CVE-2026-151070 的 mysqlnd 转义/编码边界问题。 */
		if (!mysqli_set_charset($conn, 'utf8mb4')) {
			$this->showMsg('mysql: set charset utf8mb4 failed');
			mysqli_close($conn);
			return false;
		}

		$result = mysqli_query($conn, $sql);

		if ($result === false) {
			$this->showMsg('mysql: SHOW DATABASES failed');
			mysqli_close($conn);
			return false;
		}

		$failed = 0;

		while ($row = mysqli_fetch_row($result)) {
			$databasename = $row[0];

			/* T-BRI ignore_backup 全路径核对（4/4）：SingleFull 沿用既有跳过逻辑，
			 * 推送改走适配器；ignoredatabase 现已默认空数组，in_array 不再对 null 告警。 */
			if (in_array($databasename, $this->ignoredatabase)) {
				$this->showMsg($databasename . " ignore\n");
				continue;
			}

			$filename = $databasename . '.sql.7z';

			if ($this->os == 'win') {
				$cmd = $this->getMysqldumpChCmd();
			}
			else {
				$cmd = $this->getMsqldumpCmd();
			}

			/* T05-M6：库名作为 mysqldump 参数，转义防注入。 */
			$cmd .= ' ' . escapeshellarg($databasename) . ' |';
			$cmd .= $this->get7zcmd();
			$cmd .= escapeshellarg($this->filesavedir . '/' . $filename);
			/* 7z -si 流名同样转义，避免库名含空格时参数被 shell 拆分。 */
			$cmd .= ' -si' . escapeshellarg($databasename . '.sql');
			$exec_cmd = $this->os == 'win' ? $cmd : 'bash -o pipefail -c ' . escapeshellarg($cmd);
			exec($this->withTimeout($exec_cmd), $msg, $status);
			if ($status != 0 && $status != 0 - 1) {
				print_r($msg);
				++$failed;
				continue;
			}

			if ($this->remotePush($this->filesavedir . '/' . $filename) === false) {
				++$failed;
			}
		}

		mysqli_close($conn);
		return $failed === 0;
	}
}

?>