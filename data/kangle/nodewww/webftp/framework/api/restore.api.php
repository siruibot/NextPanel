<?php
define('ALL_BACKUP_LEN', 9);
define('MYSQL_LIST_FILE', 'backupmysql.txt');
class RestoreAPI extends API
{
	private $setting;
	private $key;
	private $dir;
	private $restore_dir;
	private $mysql_bin_dir;
	private $os;
	private $bin_log_start;
	private $vhs;
	private $backup_mysql_single;
	private $filesavedir;
	private $db_user;
	private $db_passwd;
	private $db_port;
	private $db_host;
	private $backup_dir;
	private $kangle_dir;
	private $kangle_bin_dir;
	private $kangle_etc_dir;
	private $fopen;
	private $databases;
	private $ftpconnect = null;
	private $vh;
	private $vhinfo;
	private $pdo;
	private $z7outtmpdir;
	private $z7outtmpdirname = 'tmp';
	private $error;
	private $process;
	private $lockfp = null;
	/* 构造时的进程工作目录，析构时恢复，避免 chdir 泄漏到后续请求/任务 */
	private $orig_cwd = null;

	public function __construct()
	{
		$setting = daocall('setting', 'getAll', array());
		// getAll 只含已配置键；恢复配置均为运行时写入，缺失时 PHP 8 报 "Undefined
		// array key"。补齐 null 默认：键存在即静默，取值仍为 null，行为与旧代码一致。
		$this->setting = array_merge(array(
			'backup_dir' => null, 'backup_mysql' => null, 'backup_mysql_single' => null,
			'backup_passwd' => null, 'backup_save_place' => null, 'ftp_dir' => null,
			'ftp_host' => null, 'ftp_passwd' => null, 'ftp_port' => null, 'ftp_user' => null,
			'outcmd' => null,
		), is_array($setting) ? $setting : array());

		if (is_win()) {
			$this->os = 'win';
		}
		else {
			$this->os = 'lin';
		}

		$this->kangle_etc_dir = $GLOBALS['safe_dir'];
		$this->kangle_dir = dirname(dirname(dirname(dirname(dirname(__FILE__)))));
		$this->kangle_bin_dir = $this->kangle_dir;

		if ($this->os == 'win') {
			$this->kangle_bin_dir .= '\\bin\\';
		}
		else {
			$this->kangle_bin_dir .= '/bin/';
		}

		$this->backup_mysql_single = $this->setting['backup_mysql_single'];
		$this->backup_dir = $this->setting['backup_dir'];
		$this->z7outtmpdir = $this->backup_dir . $this->z7outtmpdirname . '/';
		load_lib('pub:process');
		/* 恢复过程会多次 chdir（mysqlbinlog / 7z / mysql 客户端），
		 * 记录进入时的工作目录，析构时还原。 */
		$this->orig_cwd = @getcwd();
	}

	public function __destruct()
	{
		/* 释放恢复/备份共用的互斥锁：正常退出时进程退出会释放，但显式解锁
		 * 可避免常驻进程/对象复用场景下锁句柄悬挂。 */
		if ($this->lockfp) {
			@flock($this->lockfp, LOCK_UN);
			@fclose($this->lockfp);
			$this->lockfp = null;
		}

		/* mysqlEnv() 把数据库口令写进进程环境变量（避免出现在 exec/ps 的 argv）。
		 * PHP-FPM 工作进程的 environ 会在请求之间复用，不清理就会让口令残留在
		 * 后续请求里；请求结束（对象析构）时立即清除。 */
		@putenv('MYSQL_PWD');

		/* 还原工作目录：chdir 是进程级状态，PHP-FPM 工作进程跨请求复用，
		 * 不还原会让后续请求/任务在错误目录下解析相对路径。 */
		if ($this->orig_cwd && is_dir($this->orig_cwd)) {
			@chdir($this->orig_cwd);
		}

		parent::__destruct();
	}

	public function restore($dir, $vhname = null)
	{
		/* 与 BackupAPI 共用 ep_backup.lock：恢复会覆盖站点文件 / 解压 etc / 回放
		 * MySQL binlog，若与另一路恢复或正在进行的备份并发，会互相踩踏造成数据
		 * 损坏。非阻塞抢锁失败（或 flock 不可用）一律 fail-closed 跳过本轮。 */
		if ($this->os == 'lin' && !$this->acquireLock()) {
			$this->showMsg("restore lock unavailable or backup/restore already running, skip this round\n");
			return false;
		}

		/* 备份目录名来自请求（shell.ctl restore）：只允许单层安全目录名。
		 * 含 ../ 或斜杠会让下面的 listFtpDirFile('ftp_dir/dir') 与本地
		 * backup_dir.$dir 越出备份根，进而把任意目录内容当备份解压覆盖站点。 */
		$dir = is_scalar($dir) ? trim(strval($dir)) : '';

		if ($dir !== '' && (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $dir) || strpos($dir, '..') !== false)) {
			$this->showMsg("restore dir is invalid\n");
			return false;
		}

		$this->dir = $dir;

		if (!$this->dir) {
			$this->showMsg("restore dir is empty\n");
			return false;
		}

		if ($vhname) {
			if ($this->setting['backup_mysql'] && !$this->backup_mysql_single) {
				$this->showMsg("mysql backup mode no select Independent backup\n");
				return false;
			}

			$vh = apicall('vhost', 'getByName', array($vhname));

			if ($vh) {
				$this->vh = $vh;
			}
			else {
				$this->showMsg($vhname . ' vhost not found ,you must create the ' . $vhname . " vhost\n");
				return false;
			}
		}

		if ($this->os != 'win') {
			putenv('LANG=en_US');
		}

		echo 'now restore dir=' . $dir . "\n";
		$ftp_dirs = $this->listFtpDirFile($this->setting['ftp_dir']);

		/* listFtpDirFile()/listLocalDirFile() 在 FTP 连接失败、目录不存在时返回
		 * false，ftp_nlist() 失败还可能返回 null。PHP 8 下 count(false|null) 是
		 * TypeError，恢复进程会直接致命退出，用户看不到「备份目录不可读」。 */
		if (!is_array($ftp_dirs)) {
			$this->showMsg("backup dir is not readable\n");
			return false;
		}

		$count = count($ftp_dirs);

		if ($count <= 0) {
			$this->showMsg("count ftp_dir min 1\n");
			return false;
		}

		$this->restore_dir = $this->getRestorDir($ftp_dirs);

		if (!$this->restore_dir) {
			exit("restore_dir is not set\n");
		}

		if (substr($this->restore_dir[0], 0 - 1) != 'f') {
			array_multisort($this->restore_dir, SORT_ASC);
		}

		if (!$this->vh) {
			$this->showMsg("restore etc .........\n");
			// 原实现忽略 etc.7z 恢复结果：vhost/证书/kangle 配置解压失败时
			// 仍继续逐站恢复并最终报成功，站点配置实际仍是旧值且无从察觉。
			if (!$this->restoreEtc()) {
				$this->showMsg("restore etc FAILED\n");
				return false;
			}
			$this->showMsg("restore etc .........done\n");
			$vhs = daocall('vhost', 'listVhost', array());

			if (!is_array($vhs)) {
				$vhs = array();
			}

			/* 初始化：所有站点都带 ignore_backup=1 时循环一次都不进，
			 * 原实现随后 count($v) 会因未定义变量在 PHP 8 触发 TypeError。 */
			$v = array();

			foreach ($vhs as $vh) {
				if ($vh['ignore_backup'] == 1) {
					continue;
				}

				$v[] = $vh;
			}

			$this->vhs = $v;
			$count = count($this->vhs);

			if ($count <= 0) {
				$this->showMsg("nothing vhost need restore\n");
				return false;
			}

			$this->showMsg($count . " vh need restore...\n");
			sleep(4);
		}

		// 数据库恢复失败必须计入整体结果，否则站点文件恢复成功即报「完成」，
		// 用户拿到的是文件与数据版本不一致的站点。
		$mysql_failed = false;

		if (!$this->backup_mysql_single && $this->setting['backup_mysql'] == 1) {
			$this->showMsg("restore mysql .........\n");

			if ($this->restoreMysql() === false) {
				$this->showMsg("restore mysql FAILED\n");
				$mysql_failed = true;
			}
			else {
				$this->showMsg("restore mysql .........done\n");
			}
		}

		$i = 0;
		$restore_failed = 0;
		$createdatabase = false;
		$this->changeCompetence();

		if (!$this->vh) {
			foreach ($this->vhs as $vh) {
				++$i;
				$this->showMsg('restoreing vh ' . $vh['name'] . ' (' . $i . '/' . $count . ").........\n");

				if (!apicall('vhost', 'resync', array($vh['name']))) {
					// resync 在站点行缺失时直接返回 false，不会写 last_error。
					$err = isset($GLOBALS['last_error']) ? strval($GLOBALS['last_error']) : 'unknown';
					$this->showMsg('resync vhost ' . $vh['name'] . ' failed error=' . $err . ", retry\n");
					/* 重试结果必须检查：vhost 未重建时站点不会被 kangle 加载，
					 * 原实现忽略重试结果仍打印 done，等于宣称恢复成功。 */
					if (!apicall('vhost', 'resync', array($vh['name']))) {
						$this->showMsg('resync vhost ' . $vh['name'] . " still failed, skip this site\n");
						++$restore_failed;
						continue;
					}
				}

				if (!file_exists($vh['doc_root'])) {
					$this->showMsg($vh['doc_root'] . " not found\n");
					++$restore_failed;
					continue;
				}

				if ($this->restoreWeb($vh) === false) {
					$this->showMsg('restore vh ' . $vh['name'] . " FAILED\n");
					++$restore_failed;
					continue;
				}
				$this->showMsg('restoreing vh ' . $vh['name'] . " .........done\n");
			}
		}
		else {
			apicall('vhost', 'resync', array($this->vh, $createdatabase));
			if ($this->restoreWeb($this->vh) === false) {
				$this->showMsg('restore vh ' . $this->vh['name'] . " FAILED\n");
				++$restore_failed;
			}
		}

		$this->restoreCompetence();
		if ($this->backup_mysql_single && $this->setting['backup_mysql'] == 1) {
			$this->showMsg("restore mysql .........\n");

			if ($this->restoreMysql() === false) {
				$this->showMsg("restore mysql FAILED\n");
				$mysql_failed = true;
			}
			else {
				$this->showMsg("restore mysql .........done\n");
			}
		}

		/* 有站点或数据库失败时不能静默收尾：cron/面板日志必须能看到失败。 */
		if ($restore_failed > 0 || $mysql_failed) {
			$this->showMsg("restore finished, {$restore_failed} site(s) failed"
				. ($mysql_failed ? ', mysql restore failed' : '') . "\n");
			return false;
		}

		return true;
	}

	private function restoreMysql()
	{
		if (count($this->restore_dir) <= 0) {
			$this->showMsg("restore_dir not found for restoremysql\n");
			return false;
		}

		$G = $GLOBALS['node_cfg']['localhost'];
		$this->db_user = $G['db_user'];
		$this->db_passwd = $G['db_passwd'];
		$this->db_port = $G['db_port'];
		if (!$this->db_user || !$this->db_passwd) {
			$this->showMsg("mysql user or passwd not set\n");
			return false;
		}

		$this->db_host = $G['db_host'] ? $G['db_host'] : 'localhost';
		/* 与 backupMysql 同口径：db_port 在本项目部署里可能为空串（远端
		 * node.cfg.php 实测），拼成 `;port=` 会让 PDO 抛 invalid specifier，
		 * 整轮恢复在连接阶段就失败。只在有值时拼接。 */
		$db_port = intval($this->db_port);
		$dsn = 'mysql:host=' . $this->db_host;

		if ($db_port > 0) {
			$dsn .= ';port=' . $db_port;
		}
		/* CVE-2026-151070：连接固定 utf8mb4，规避 gb18030 等字符集下 mysqlnd 转义绕过。 */
		$dsn .= ';charset=utf8mb4';

		// 原实现忽略 db_host 且未捕获连接异常：PHP 8 下 PDO 构造失败直接抛
		// PDOException，cron 恢复进程致命中断，后面的「done」提示都不会出现。
		try {
			/* 恢复流程逐库 CREATE DATABASE / flush privileges 均按 query() 返回
			 * false 判错。PHP 8 的 PDO 默认 ERRMODE_EXCEPTION，建库失败（重名、
			 * 权限不足）会抛 PDOException 中断整轮恢复，显式静默以走既有分支。 */
			$this->pdo = new PDO($dsn, $this->db_user, $this->db_passwd, array(
				PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT,
				PDO::ATTR_TIMEOUT => 10,
			));
		}
		catch (PDOException $e) {
			$this->showMsg("connect to mysql failed for restoremysql: " . $e->getMessage() . "\n");
			return false;
		}

		$result = $this->pdo->query('SHOW VARIABLES');

		if ($result === false) {
			$this->showMsg("query SHOW VARIABLES failed for restoremysql\n");
			return false;
		}

		foreach ($result as $r) {
			if ($r['Variable_name'] == 'basedir') {
				$this->mysql_bin_dir = $r['Value'] . '/bin/';
			}

			if ($r['Variable_name'] == 'log_bin') {
				if (strtolower($r['Value']) != 'on') {
					$this->bin_log_start = 'off';
				}
			}
		}

		$i = 0;
		// 原实现丢弃每个分卷/增量的恢复结果并最终无返回值：任一目录恢复失败，
		// 调用方仍会打印「restore mysql done」，数据库实际处于不一致状态。
		$ok = true;

		while ($i < count($this->restore_dir)) {
			// 'tmp' 是 Web 恢复使用的临时目录，不属于备份目录。原实现只 continue
			// 未自增 $i，restore_dir 一旦包含 tmp 就会死循环卡住整个恢复流程。
			if ($this->restore_dir[$i] == $this->z7outtmpdirname) {
				++$i;
				continue;
			}

			if (substr($this->restore_dir[$i], 0 - 1) == 'f') {
				if ($i != 0) {
					$this->showMsg("BUG! you may catch  a bug\n");
				}

				if ($this->backup_mysql_single) {
					if ($this->restoreMysqlSingleFull($this->restore_dir[$i]) === false) {
						$ok = false;
					}
				}
				else {
					if ($this->restoreMysqlFull($this->restore_dir[$i]) === false) {
						$ok = false;
					}
				}
			}
			else if ($this->backup_mysql_single) {
				if ($this->restoreMysqlSingleInc($this->restore_dir[$i]) === false) {
					$ok = false;
				}
			}
			else {
				if ($this->restoreMysqlInc($this->restore_dir[$i]) === false) {
					$ok = false;
				}
			}

			++$i;
		}

		return $ok;
	}

	private function restoreMysqlInc($dir)
	{
		if ($this->bin_log_start === 'off') {
			$this->showMsg("mysql bin_log not start\n");
			return false;
		}

		if ($this->mysql_bin_dir == '') {
			$this->showMsg("mysql_bin_dir not found\n");
			return false;
		}

		$filename = 'mysql.sql.7z.001';

		// 清理旧分卷失败时必须中止：残留的旧 .002/.003 会被 7z 当成
		// 本次备份的一部分，恢复结果直接损坏。
		if (file_exists($this->backup_dir . $filename)
			&& !$this->delLocalFile($this->backup_dir . $filename)) {
			$this->showMsg('restore error: 无法清理旧分卷 ' . $this->backup_dir . $filename . "\n");
			return false;
		}

		if (file_exists($this->backup_dir . MYSQL_LIST_FILE)
			&& !$this->delLocalFile($this->backup_dir . MYSQL_LIST_FILE)) {
			$this->showMsg('restore error: 无法清理旧清单 ' . $this->backup_dir . MYSQL_LIST_FILE . "\n");
			return false;
		}

		$wget_file = $this->wgetFtpfile($filename, $dir);

		if (!$wget_file) {
			$this->showMsg('restore: get file ' . $filename . " failed\n");
			return false;
		}

		if (!$this->assertArchiveSafe($wget_file)) {
			$this->delLocalFile($wget_file);
			return false;
		}

		if ($this->os == 'win') {
			$mcmd = $this->getMysqlChCmd();
		}
		else {
			$mcmd = $this->getMysqlCmd();
		}

		$zcmd = $this->get7zCmd();
		$zzcmd = $zcmd;
		/* T05-M6：备份文件名与目录参与拼命令，转义防注入。 */
		$zzcmd .= escapeshellarg($wget_file) . ' -o' . escapeshellarg($this->backup_dir) . ' -aoa';
		$this->outCmd("restore mysqlinc cmd=\n");
		$this->outCmd($zzcmd);
		$this->outCmd("\n");
		exec($this->withTimeout($zzcmd), $out, $status);
		if ($status != 0 && $status != 0 - 1) {
			$this->showMsg('restore error : zip file ' . $wget_file . " failed\n");
			$this->delLocalFile($wget_file);
			return false;
		}

		if (!file_exists($this->backup_dir . MYSQL_LIST_FILE)) {
			$this->showMsg('restore error: file ' . $this->backup_dir . MYSQL_LIST_FILE . ' not found\\n');
			$this->delLocalFile($wget_file);
			return false;
		}

		$files = @file_get_contents($this->backup_dir . MYSQL_LIST_FILE);

		// 清单缺失/不可读时原实现 explode(false) 产生空串数组并通过 count 检查，
		// 最终仍报成功；这里直接判失败，避免「没有回放任何 binlog 也算恢复完成」。
		if ($files === false || trim($files) === '') {
			$this->showMsg('restore error: binlog list empty or unreadable' . "\n");
			return false;
		}

		$files = explode("\n", $files);

		if (count($files) <= 0) {
			return false;
		}

		if ($this->os == 'win') {
			if (!chdir($this->mysql_bin_dir)) {
				$this->showMsg("not chdir to mysql_bin_dir\n");
				return false;
			}

			$logcmd = 'mysqlbinlog';
		}
		else {
			$logcmd = $this->mysql_bin_dir . '/mysqlbinlog';
		}

		if ($this->os == 'win') {
			$logcmd .= '.exe';
		}

		$binlog_failed = false;

		foreach ($files as $f) {
			/* 清单可能由旧版本/手工编辑产生 CRLF；尾部 \r 会让文件名不匹配，
			 * 导致 mysqlbinlog 打不开而整段增量恢复失败。 */
			$f = trim($f);

			if ($f === '') {
				continue;
			}

			/* binlog 清单只应包含裸文件名。带 / 或 \ 的条目会把 mysqlbinlog
			 * 指向备份目录之外；含 .. 的条目同理。属于损坏/被篡改的清单，
			 * 直接计为失败而不是尝试执行。 */
			if (strpbrk($f, "/\\") !== false || strpos($f, '..') !== false) {
				$this->showMsg('restore error: invalid binlog entry ' . $f . "\n");
				$binlog_failed = true;
				continue;
			}

			/* T05-M6：binlog 列表项来自备份文件，转义后作为单个参数。 */
			$acmd = $logcmd . ' ' . escapeshellarg($this->backup_dir . $f) . ' | ';
			$bcmd = $acmd . $mcmd;
			exec($this->withTimeout($bcmd), $out, $status);
			$this->outCmd("restore mysqlinc cmd=\n");
			$this->outCmd($bcmd);
			$this->outCmd("\n");
			if ($status != 0 && $status != 0 - 1) {
				$this->showMsg('restor: ' . $f . " failed for restore restoremysqlinc\n");
				$this->delLocalFile($this->backup_dir . $f);
				// 原实现失败仅 continue，最终仍 return true：缺失一段 binlog 的
				// 数据库被当作恢复成功，后续业务读到错误数据也无从告警。
				$binlog_failed = true;
				continue;
			}

			$this->delLocalFile($this->backup_dir . $f);
		}

		$this->delLocalFile($wget_file);
		$this->delLocalFile($this->backup_dir . MYSQL_LIST_FILE);
		return !$binlog_failed;
	}

	private function restoreMysqlFull($dir)
	{
		$file = $this->backup_dir . $dir . '/mysql.sql.7z.001';

		if (!file_exists($file)) {
			return false;
		}

		if (!chdir($this->kangle_bin_dir)) {
			$this->showMsg('chdir to ' . $this->kangle_bin_dir . " failed\n");
			return false;
		}

		$cmd = $this->get7zCmdArray($file);
		$cmd2 = $this->getMysqlCmdArray();
		$process = new Process();
		$processhandle = $process->run(array($cmd, $cmd2), null, $pipes);
		$result = $process->result($processhandle, $pipes, null, null, '-', $stderr);
		if ($result != 0 && $result != 0 - 1) {
			$status = $this->runCmd($cmd, $cmd2);
			if ($status != 0 && $status != 0 - 1) {
				$this->showMsg('restore mysql full failed result=' . $result . "\n");
				return false;
			}
		}

		return true;
	}

	/**
	 * 依据vh['db_name']来恢复，如果没有，略过
	 * @param unknown_type $dir
	 */
	private function restoreMysqlSingleFull($dir)
	{
		if (!chdir($this->kangle_bin_dir)) {
			$this->showMsg('not chdir to ' . $this->kangle_bin_dir . "\n");
			return false;
		}

		$this->process = new Process();

		/* 原实现丢弃每个库的恢复结果，失败分支也只打印不返回，方法恒以 null
		 * 结束；调用方按 `=== false` 判定，等于任何库恢复失败都算成功。 */
		$ok = true;

		if ($this->vh) {
			if ($this->vh['db_name']) {
				if ($this->mysqlFullOne($this->vh, $dir) === false) {
					$ok = false;
				}
			}
		}
		else {
			$file = $this->backup_dir . $dir . '/' . 'mysql.sql.7z.001';

			if (!file_exists($file)) {
				$this->showMsg($file . " not found\n");
				return false;
			}

			$cmd = $this->get7zCmdArray($file);
			$cmd2 = $this->getMysqlCmdArray('mysql');
			$processhandle = $this->process->run(array($cmd, $cmd2), null, $pipes);
			$result = $this->process->result($processhandle, $pipes, null, null, '-', $stderr);
			if ($result != 0 && $result != 0 - 1) {
				$status = $this->runCmd($cmd, $cmd2);
				if ($status != 0 && $status != 0 - 1) {
					echo 'stderr=' . $stderr . "\n";
					$this->showMsg('error:restoreMysqlSingleFull mysql failed result=' . $result . "\n");
					$ok = false;
				}
			}

			foreach ($this->vhs as $vh) {
				if (!$vh['db_name']) {
					continue;
				}

				/* db_name 来自 vhost 表；即使正常只由站点名生成，落库值仍可能
				 * 被历史脏数据污染。标识符内反引号加倍转义后再拼接，避免
				 * `...` 闭合后注入任意 SQL（该连接以 root 执行）。 */
				$db_name = str_replace('`', '``', strval($vh['db_name']));
				if ($this->pdo->query('CREATE DATABASE IF NOT EXISTS `' . $db_name . '`') === false) {
					$this->showMsg('create database `' . $vh['db_name'] . "` failed\n");
					$ok = false;
				}
				if ($this->mysqlFullOne($vh, $dir) === false) {
					$ok = false;
				}
			}
		}

		$this->pdo->query('flush privileges');
		return $ok;
	}

	private function mysqlFullOne($vh, $dir)
	{
		$this->showMsg('restore ' . $vh['name'] . '.sql...');
		$file = $this->backup_dir . $dir . '/' . $vh['db_name'] . '.sql.7z.001';

		if (!file_exists($file)) {
			$this->showMsg($file . " not found\n");
			return false;
		}

		$this->showMsg($file . " is find\n");
		$cmd = $this->get7zCmdArray($file);
		$cmd2 = $this->getMysqlCmdArray($vh['db_name']);

		if (!$this->process) {
			$this->process = new Process();
		}

		$processhandle = $this->process->run(array($cmd, $cmd2), null, $pipes);
		$result = $this->process->result($processhandle, $pipes, null, null, '-', $stderr);
		$this->showMsg('result=' . $result . "\n");
		if ($result != 0 && $result != 0 - 1) {
			$status = $this->runCmd($cmd, $cmd2);
			if ($status != 0 && $status != 0 - 1) {
				echo 'stderr=' . $stderr . "\n";
				$this->showMsg('error:restoreMysqlSingleFull ' . $vh['db_name'] . (' failed result=' . $result . "\n"));
				return false;
			}
		}

		$this->pdo->query('flush privileges');
		$this->showMsg("+++done\n");
		return true;
	}

	/**
	 * 单独恢复binlog
	 * @param unknown_type $dir
	 */
	private function restoreMysqlSingleInc($dir)
	{
		$this->showMsg("restore(single) mysql inc ...\n");

		if ($this->bin_log_start == 'off') {
			$this->showMsg("bin-log not start\n");
			return false;
		}

		if (!chdir($this->kangle_bin_dir)) {
			$this->showMsg('chdir to ' . $this->kangle_bin_dir . " failed\n");
			return false;
		}

		if ($this->vh) {
			if ($this->vh['db_name']) {
				return $this->mysqlIncOne($this->vh, $dir);
			}

			// 指定站点但没有数据库：无需恢复，属于成功。
			return true;
		}

		/* 原实现丢弃每个库的结果并返回 null；调用方按 `=== false` 判定，
		 * 任何 binlog 恢复失败都会被当成成功。 */
		$ok = true;

		foreach ($this->vhs as $vh) {
			if (!$vh['db_name']) {
				continue;
			}

			if ($this->mysqlIncOne($vh, $dir) === false) {
				$ok = false;
			}
		}

		return $ok;
	}

	/**
	 * 恢复一个数据库。
	 * @param unknown_type $vh
	 * @return boolean
	 */
	private function mysqlIncOne($vh, $dir)
	{
		$this->showMsg('restore ' . $vh['db_name'] . '...');
		$file = $this->backup_dir . $dir . '/' . $vh['db_name'] . '.sql.7z.001';

		if (!file_exists($file)) {
			$this->showMsg("+++++failed\n");
			$this->showMsg($file . " not found\n");
			return false;
		}

		$cmd = $this->get7zCmdArray($file);
		$cmd2 = $this->getMysqlCmdArray($vh['db_name']);
		$process = new Process();
		$processhandle = $process->run(array($cmd, $cmd2), null, $pipes);
		/* 原先第 5 个实参传的是未定义变量 $stderr（值为 null），第 6 个 $err
		 * 缺失：可选参数在必填参数之前的写法会让 PHP 7.1+ 认定只给了 5 个实参，
		 * 抛 ArgumentCountError。补成与同文件其它调用一致的 `'-', $stderr`。 */
		$result = $process->result($processhandle, $pipes, null, null, '-', $stderr);
		if ($result != 0 && $result != 0 - 1) {
			$status = $this->runCmd($cmd, $cmd2);
			if ($status != 0 && $status != 0 - 1) {
				$this->showMsg('error:restoreMysqlSingleInc ' . $vh['db_name'] . (' failed result=' . $result . "\n"));
				return false;
			}
		}

		$this->showMsg("...done\n");
		return true;
	}

	/**
	 * Windows 下 cmd.exe 没有可靠的"只转义一个参数"函数：双引号内 %VAR% 仍会
	 * 展开，引号本身也无法用反斜杠/双写安全转义。恢复命令的参数来自备份元数据、
	 * 站点名与路径，正常不会含这些字符，因此直接拒绝而不是尝试拼接。
	 * @return string|false
	 */
	private function winQuote($val)
	{
		$val = (string) $val;

		if (strpbrk($val, "\"%\r\n\0") !== false) {
			return false;
		}

		return '"' . $val . '"';
	}

	/**
	 * 
	 */
	private function runCmd($cmd, $cmd2 = null)
	{
		$command0 = '';
		$command2 = '';

		foreach ($cmd as $val) {
			if ($command0 != '') {
				$command0 .= ' ';
			}

			if ($this->os == 'win') {
				$quoted = $this->winQuote($val);

				if ($quoted === false) {
					$this->showMsg("restore error: 非法的 Windows 命令行参数\n");
					return 0 - 2;
				}

				$command0 .= $quoted;
			}
			else {
				$command0 .= escapeshellarg($val);
			}
		}

		if ($cmd2) {
			$command0 .= '|';
			$command2 = '';

			foreach ($cmd2 as $val) {
				if ($command2 != '') {
					$command2 .= ' ';
				}

				if ($this->os == 'win') {
					$quoted = $this->winQuote($val);

					if ($quoted === false) {
						$this->showMsg("restore error: 非法的 Windows 命令行参数\n");
						return 0 - 2;
					}

					$command2 .= $quoted;
				}
				else {
					$command2 .= escapeshellarg($val);
				}
			}
		}

		$command = $command0 . $command2;
		exec($this->withTimeout($command), $out, $status);
		$this->outCmd($command . "\n");
		if ($status != 0 && $status != 0 - 1) {
			print_r($out);
		}

		return $status;
	}

	private function delLocalFile($file)
	{
		$suffix_file = substr($file, 0 - 4);

		if ($suffix_file == '.001') {
			$base_file = substr($file, 0, strlen($file) - 4);
			$i = 1;
			$ok = true;

			while ($i < 1000) {
				$new_file = $base_file . sprintf('.%03d', $i);

				if (!file_exists($new_file)) {
					break;
				}

				// 旧分卷删不掉时必须让调用方知道：残留的 .002/.003 会与
				// 新下载的 .001 混在一起被 7z 解压，恢复出损坏的数据。
				if (!@unlink($new_file)) {
					$ok = false;
				}

				++$i;
			}

			return $ok;
		}

		if (!file_exists($file) && !is_link($file)) {
			return true;
		}

		return @unlink($file);
	}

	private function get7zCmdArray($file = null, $outdir = null, $outfile = null)
	{
		$z7exe = $this->kangle_bin_dir . '7z';

		if ($this->os == 'win') {
			$z7exe .= '.exe';
		}

		$cmd = array($z7exe, 'x');

		if ($file) {
			$cmd[] = $file;
		}

		$cmd[] = '-aoa';

		if ($outfile) {
			$cmd[] = '-o' . $outfile;
		}
		else {
			$cmd[] = '-so';
		}

		if ($outdir) {
			$cmd[] = '-o' . $outdir;
		}

		if ($this->setting['backup_passwd']) {
			$cmd[] = '-p' . $this->setting['backup_passwd'];
		}

		return $cmd;
	}

	private function mysqlEnv()
	{
		// mysql 在 Linux 与 Windows 均支持 MYSQL_PWD，口令不进入 argv。
		@putenv('MYSQL_PWD=' . $this->db_passwd);
	}

	private function getMysqlCmdArray($database = null)
	{
		$mysqlexe = $this->kangle_bin_dir . 'mysql';

		if ($this->os == 'win') {
			$mysqlexe .= '.exe';
		}

		$this->mysqlEnv();
		$cmd = array($mysqlexe, '-f', '-u', $this->db_user);

		$cmd[] = '-h';
		$cmd[] = $this->db_host;

		if ($database) {
			$cmd[] = $database;
		}

		return $cmd;
	}

	private function get7zCmd()
	{
		$cmd = '"';
		$cmd .= $this->kangle_bin_dir . '7z';

		if ($this->os == 'win') {
			$cmd .= '.exe';
		}

		$cmd .= '" x ';

		if ($this->setting['backup_passwd']) {
			// 备份密码来自设置页，可能含空格、$() 或引号：作为单个 shell 参数
			// 传递，避免 restore 时被 shell 拆分或注入额外命令。
			$cmd .= ' -p' . escapeshellarg($this->setting['backup_passwd']) . ' ';
		}

		return $cmd;
	}

	/**
	 * 解压前校验归档条目：拒绝绝对路径、`..` 穿越与符号链接条目
	 *
	 * 恢复以 root 把归档解到 kangle etc / 备份目录 / 站点根，7z 不会限制条目
	 * 路径，一条 `../../` 或软链条目即可把文件写到目标目录之外。
	 *
	 * @param string      $archive 归档路径（支持 .001 分卷）
	 * @param string|null $dest    解压目标目录；站点根等可被站点用户改写时必传
	 * @return bool true=可以解压
	 */
	private function assertArchiveSafe($archive, $dest = null)
	{
		$bin = $this->kangle_bin_dir . '7z';

		if ($this->os == 'win') {
			$bin .= '.exe';
		}

		if (ep_archive_list_safe($bin, $archive, $dest)) {
			return true;
		}

		$this->showMsg('restore error: 归档包含非法路径、符号链接条目或目标路径含软链，已拒绝: ' . basename($archive) . "\n");

		return false;
	}

	private function getMysqlChCmd()
	{
		$cmd = 'mysql';

		if ($this->os == 'win') {
			$cmd .= '.exe';
		}

		$this->mysqlEnv();
		$cmd .= ' -h ' . escapeshellarg($this->db_host) . '  -f -u ' . escapeshellarg($this->db_user);

		return $cmd;
	}

	private function getMysqlCmd()
	{
		$cmd = '"';
		$cmd .= $this->kangle_bin_dir . 'mysql';

		if ($this->os == 'win') {
			$cmd .= '.exe';
		}

		$cmd .= '"';
		$this->mysqlEnv();
		$cmd .= ' -h ' . escapeshellarg($this->db_host) . '  -f -u ' . escapeshellarg($this->db_user);

		return $cmd;
	}

	/**
	 * 只恢复一次
	 * 因为需要恢复最新的数据，所以只恢复最后的一次
	 * Enter description here ...
	 */
	/**
	 * 非阻塞获取恢复/备份互斥锁（fail-closed：无法确认互斥就拒绝开跑）。
	 * 锁文件与 BackupAPI 一致（tmp/ep_backup.lock），保证备份与恢复串行。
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
		/* 锁文件被预置为软链时 fopen 会跟到目标（可能是面板配置或脚本），
		 * 同机低权限用户借此可让恢复流程锁/改到任意文件。 */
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

	private function restoreEtc()
	{
		close_all_db();
		$wget_file = $this->wgetFtpfile('etc.7z.001', $this->dir);

		if (!$wget_file) {
			$this->showMsg('wget file etc.7z.001 to ' . $this->dir . " failed\n");
			return false;
		}

		/* etc.7z 会以 root 解到 kangle 配置目录：先确认条目都在目标目录内。 */
		if (!$this->assertArchiveSafe($wget_file)) {
			$this->delLocalFile($wget_file);
			return false;
		}

		$cmd = '"';
		$cmd .= $this->kangle_bin_dir . '7z';

		if ($this->os == 'win') {
			$cmd .= '.exe';
		}

		$cmd .= '"';
		$cmd .= ' x ';

		if ($this->setting['backup_passwd']) {
			// 与 get7zCmd() 保持一致：恢复 etc.7z 时同样把密码转义为单个
			// shell 参数，否则含空格 / $() / 引号的口令会被拆分或注入命令。
			$cmd .= ' -p' . escapeshellarg($this->setting['backup_passwd']) . ' ';
		}

		/* T05-M6：备份文件名与 kangle 配置目录参与拼命令，转义防注入。 */
		$cmd .= escapeshellarg($wget_file);
		$cmd .= ' -o' . escapeshellarg($this->kangle_etc_dir);
		$cmd .= ' -aoa';

		if ($this->os == 'win') {
			$this->netstopCmd('kangle');
			$this->netstopCmd('linxftp');
		}
		else {
			$this->outCmd("/vhs/kangle/bin/kangle -q\n");
			exec($this->withTimeout('/vhs/kangle/bin/kangle -q', 30));
		}

		exec($this->withTimeout($cmd), $out, $status);
		$this->outCmd("restore etc cmd=\n" . $cmd . "\n");
		if ($status != 0 && $status != 0 - 1) {
			print_r($out);

			if ($this->os == 'win') {
				$this->netstartCmd('kangle');
				$this->netstartCmd('linxftp');
			}
			else {
				$this->outCmd("/vhs/kangle/bin/kangle\n");
				exec($this->withTimeout('/vhs/kangle/bin/kangle', 60));
			}

			$this->delLocalFile($wget_file);
			$this->showMsg("restore etc failed\n");
			return false;
		}

		if ($this->os == 'win') {
			$this->netstartCmd('kangle');
			$this->netstartCmd('linxftp');
		}
		else {
			$this->outCmd("/vhs/kangle/bin/kangle\n");
			exec($this->withTimeout('/vhs/kangle/bin/kangle', 60));
		}

		$this->delLocalFile($wget_file);
		return true;
	}

	private function netstartCmd($server_name)
	{
		$this->outCmd('net start ' . $server_name . "\n");
		exec($this->withTimeout('net start ' . $server_name, 60));
	}

	private function netstopCmd($server_name)
	{
		$this->outCmd('net stop ' . $server_name . "\n");
		exec($this->withTimeout('net stop ' . $server_name, 60));
	}

	private function restoreWeb($vh)
	{
		$is_first = true;
		$failed = 0;
		$list_file = $vh['doc_root'] . '/' . $vh['name'] . '.txt';

		foreach ($this->restore_dir as $d) {
			if ($d == $this->z7outtmpdirname) {
				continue;
			}

			$this->showMsg('restore dir ' . $d . " ...\n");
			$file = $this->backup_dir . $d . '/' . $vh['name'] . '.web.7z.001';

			if (!file_exists($file)) {
				$this->showMsg($file . " not found\n");
				continue;
			}

			/* 站点归档解到 doc_root：先拒绝越界/软链条目，再由 whmshell 解包。
			 * doc_root 由站点用户掌控（可建软链、也可整目录换成软链），必须把
			 * 目标目录一并交给守卫，否则 7z 会以 root 顺着软链写到站点外。 */
			if (!$this->assertArchiveSafe($file, $vh['doc_root'])) {
				++$failed;
				continue;
			}

			/* T05-M6：备份文件路径、doc_root、vhost 名均来自 DB，转义防注入。 */
			$cmd = $this->get7zCmd();
			$cmd .= ' ' . escapeshellarg($file);
			$cmd .= ' -o' . escapeshellarg($vh['doc_root']) . ' ' . escapeshellarg($vh['name'] . '.txt');
			$cmd .= ' -aoa';
			exec($this->withTimeout($cmd), $out, $status);
			$this->outCmd("restoreweb cmd=\n");
			$this->outCmd($cmd);
			$this->outCmd("\n");

			/* 先解出清单文件；解包失败时后续 whmshell 必然找不到清单。
			 * 原实现完全忽略该状态，站点随后被静默跳过且不计失败。 */
			if ($status != 0 && $status != 0 - 1) {
				print_r($out);
				$this->showMsg('extract list file failed result=' . $status . "\n");
				++$failed;
				continue;
			}

			$call = 'restore';
			$attr['file'] = $file;
			$attr['out_dir'] = $vh['doc_root'];
			$attr['mode'] = '-aos';

			if ($this->setting['backup_passwd']) {
				$attr['passwd'] = '-p' . $this->setting['backup_passwd'];
			}

			if (!$is_first) {
				$attr['listfile'] = '@' . $list_file;
			}

			$is_first = false;

			if (!file_exists($list_file)) {
				// 清单缺失意味着本次恢复没有执行，不能当作成功跳过。
				$this->showMsg($list_file . " not found\n");
				++$failed;
				continue;
			}

			$result = apicall('shell', 'whmshell', array($call, $vh['name'], $attr));

			/* whmshell() 在 makeWhm/WhmCall 失败时返回 false（shell.api.php:494），
			 * 原实现直接 ->get() 会在 PHP 8 抛「Call to a member function get()
			 * on bool」致命错误：整轮恢复中断，后续站点不再处理，且
			 * restoreCompetence() 不会执行，已恢复文件的属主停留在 root。 */
			if (!is_object($result)) {
				$this->showMsg('shell call ' . $call . " returned no result\n");
				++$failed;
				continue;
			}

			$session = $result->get('session');
			$code = $this->shellResult($session, $vh['name']);

			if ($code == '201') {
				$this->showMsg("restore In progress Please wait.....(201)\n");
				sleep(2);
				$code = $this->shellResult($session, $vh['name']);
			}

			if ($code == '200') {
				$this->showMsg("restore in progress result code=200\n");
				$this->delLocalFile($list_file);
			}
			else {
				$this->showMsg('shell call ' . $call . ' result ' . $code . "\n");
				++$failed;
				continue;
			}

			$this->showMsg('restore dir ' . $d . "...done\n");
		}

		return $failed === 0;
	}

	private function shellResult($session, $vh)
	{
		$result = apicall('shell', 'query', array($session, $vh));

		/* shell.query() 连接失败返回 false，XML 解析失败返回 null；只判 false
		 * 会让 null 落到 $result->getCode()，PHP 8 抛「Call to a member function
		 * getCode() on null」致命错误，整轮恢复中断。 */
		if (!is_object($result) || !method_exists($result, 'getCode')) {
			return false;
		}

		$code = $result->getCode();
		return $code;
	}

	/**
	 * 需要设置下载文件临时存放目录
	 * Enter description here ...
	 * @param  $vh
	 * @param  $dir ftp下载目录
	 */
	private function wgetFtpfile($file, $dir)
	{
		/* $dir 来自请求/设置拼接进本地读取路径与 FTP 路径：拒绝 `..` 与路径分隔符，
		 * 防止读到 backup_dir 之外的文件或切到 FTP 根目录之外。 */
		if (!is_scalar($file) || !is_scalar($dir)
			|| $dir === '' || strpos($dir, '..') !== false || strpos($dir, '/') !== false || strpos($dir, '\\') !== false
			|| strpos($file, '..') !== false || strpos($file, '/') !== false || strpos($file, '\\') !== false) {
			$this->showMsg("invalid backup dir/file\n");
			return false;
		}

		if ($this->setting['backup_save_place'] != 'r') {
			// 本地目录拷贝失败（磁盘满/权限）时原先仍返回目标路径，后续解压
			// 拿到的是不存在或半截的备份文件，错误信息与真实原因无关。
			if (!@copy($this->setting['backup_dir'] . $dir . '/' . $file, $this->setting['backup_dir'] . '/' . $file)) {
				$this->showMsg('cann\'t copy backup file ' . $file . "\n");
				return false;
			}

			return $this->setting['backup_dir'] . '/' . $file;
		}

		$suffix_file = substr($file, 0 - 4);
		$base_file = substr($file, 0, strlen($file) - 4);

		// 同 restoreMysqlInc：旧分卷清理不掉就不要再下载，否则新旧分卷混用。
		if (!$this->delLocalFile($this->setting['backup_dir'] . $file)) {
			$this->showMsg('cann\'t clean old backup parts ' . $file . "\n");
			return false;
		}

		$i = 1;

		while ($i < 1000) {
			$new_file = $base_file . sprintf('.%03d', $i);

			if ($this->setting['backup_save_place'] == 'r') {
				$ftpcon = $this->getFtpCon();

				if (!$ftpcon) {
					$this->showMsg("cann't connect ftp server for wgetftpfile\n");
					return false;
				}

				/* chdir 失败时 ftp_get 会在登录根目录取同名文件：可能下载到
				 * 与备份无关的内容，或直接失败留下半截本地文件。 */
				if (!@ftp_chdir($ftpcon, '/' . $this->setting['ftp_dir'] . '/' . $dir)) {
					$this->showMsg('cann\'t chdir to ftp dir ' . $dir . " for wgetftpfile\n");
					$this->closeFtp($ftpcon);
					return false;
				}

				$get_result = ftp_get($ftpcon, $this->setting['backup_dir'] . $new_file, $new_file, FTP_BINARY);
				$this->closeFtp($ftpcon);

				if (!$get_result) {
					// 失败的下载可能已经生成了 0 字节/半截文件，必须清掉，
					// 否则后续 7z 会把它当成有效分卷。
					@unlink($this->setting['backup_dir'] . $new_file);

					if ($i == 1) {
						$this->showMsg('cann\'t get file ' . $new_file . " for wgetftpfile\n");
						return false;
					}

					break;
				}
			}
			else {
				if (!file_exists($this->setting['backup_dir'] . $dir . '/' . $new_file)) {
					break;
				}

				if (!copy($this->setting['backup_dir'] . $dir . '/' . $new_file, $this->setting['backup_dir'] . $new_file)) {
					return false;
				}
			}

			++$i;
		}

		return $this->setting['backup_dir'] . $file;
	}

	private function getRestorDir($ftp_dirs)
	{
		array_multisort($ftp_dirs, SORT_DESC);
		$count = count($ftp_dirs);
		$start_index = false;
		$i = 0;
		$restore_dir = array();

		while ($i < $count) {
			if ($ftp_dirs[$i] == $this->dir) {
				$start_index = $i;
				break;
			}

			++$i;
		}

		if ($start_index === false) {
			return false;
		}

		$i = $start_index;

		while ($i < $count) {
			$dir = $ftp_dirs[$i];
			$restore_dir[] = $dir;

			if (substr($dir, 0 - 1, 1) == 'f') {
				break;
			}

			++$i;
		}

		return $restore_dir;
	}

	/**
	 * 获取保存目录下的所有备份目录
	 * @param unknown_type $ftp_dir
	 * @return Ambigous <boolean, multitype:string >|boolean|multitype:
	 */
	public function listFtpDirFile($ftp_dir)
	{
		if ($this->setting['backup_save_place'] != 'r') {
			return $this->listLocalDirFile($this->setting['backup_dir']);
		}

		if (!($ftpcon = $this->getFtpCon())) {
			$this->showMsg("not ftpcon\n");
			return false;
		}

		if (!@ftp_chdir($ftpcon, $ftp_dir)) {
			return false;
		}

		$listfile = ftp_nlist($ftpcon, '.');
		$this->closeFtp($ftpcon);
		return $listfile;
	}

	public function listLocalDirFile($dir)
	{
		$rd = @opendir($dir);

		if (!$rd) {
			return false;
		}

		$result = array();

		while (($file = readdir($rd)) !== false) {
			if ($file == '.' || $file == '..' || $file == 'tmp') {
				continue;
			}

			if (is_dir($dir . '/' . $file)) {
				$result[] = $file;
			}
		}

		return $result;
	}

	private function getFtpCon()
	{
		/* 仅当缓存句柄仍是有效连接时才复用：各处关闭连接后必须清空属性，
		 * 否则下一轮会把已关闭句柄当成连接返回（PHP 8 报 supplied resource is
		 * not a valid FTP Stream），分卷下载第二轮起必崩。 */
		if (ep_ftp_connection_valid($this->ftpconnect)) {
			return $this->ftpconnect;
		}

		if (empty($this->setting['ftp_host']) || empty($this->setting['ftp_user']) || empty($this->setting['ftp_passwd'])) {
			$this->showMsg("get: not ftp connect parameter\n");
			return false;
		}

		// setting 表的 ftp_port 是字符串，空串/非法值直接传给 int 形参在 PHP 8 会抛
		// TypeError；同时显式给 15s 连接超时，避免不可达 FTP 按默认 90s 阻塞恢复进程。
		$port = ep_ftp_normalize_port($this->setting['ftp_port']);
		$ftpcon = ftp_connect($this->setting['ftp_host'], $port, 15);

		if (!$ftpcon) {
			$this->showMsg('can\'t connect this ftp host ' . $this->setting['ftp_host'] . " for getftpcon\n");
			return false;
		}

		$ftplogin = ftp_login($ftpcon, $this->setting['ftp_user'], $this->setting['ftp_passwd']);

		if (!$ftplogin) {
			$this->showMsg('can\'t login this ftp ' . $this->setting['ftp_host'] . " for getftpcon\n");
			$this->closeFtp($ftpcon);
			return false;
		}

		$this->ftpconnect = $ftpcon;
		ftp_pasv($ftpcon, true);
		return $ftpcon;
	}

	/**
	 * 关闭 FTP 连接并清空缓存句柄，避免后续复用已关闭资源。
	 */
	private function closeFtp($ftpcon)
	{
		if (ep_ftp_connection_valid($ftpcon)) {
			@ftp_close($ftpcon);
		}

		$this->ftpconnect = null;
	}

	/**
	 * 恢复流程 OS 级超时（与备份 withTimeout 同口径）：7z/MySQL/kangle/权限
	 * 命令异常挂起时不永久占用恢复锁与 FPM worker；默认 2 小时，可用
	 * EP_RESTORE_TIMEOUT 覆盖。
	 */
	private function withTimeout($cmd, $seconds = 7200)
	{
		return ep_cmd_timeout($cmd, $seconds, 'EP_RESTORE_TIMEOUT');
	}

	private function showMsg($msg)
	{
		echo $msg;
	}

	private function maskCmd($cmd)
	{
		$cmd = preg_replace('/MYSQL_PWD=(\'[^\']*\'|"[^"]*"|\S+)/', 'MYSQL_PWD=***', $cmd);
		$cmd = preg_replace('/(^|\s)-p(\S+)/', '$1-p***', $cmd);
		$cmd = preg_replace('/(--password=)(\S+)/', '$1***', $cmd);
		return $cmd;
	}

	private function outCmd($cmd)
	{
		if ($this->setting['outcmd'] == 'out') {
			echo $this->maskCmd($cmd);
		}
	}

	private function restoreCompetence()
	{
		if ($this->os == 'lin') {
			/* 原写法 `chmod 700 <dir> -R *` 会递归修改「当前工作目录」下所有文件；
			 * 备份目录路径含空格时还会被拆成多个参数。现只对备份目录本身递归收紧。 */
			$cmd = 'chmod -R 700 ' . escapeshellarg($this->backup_dir);
		}
		else {
			$cmd = 'cacls ' . escapeshellarg($this->backup_dir) . ' /E /D users';
		}

		exec($this->withTimeout($cmd, 600));
	}

	private function changeCompetence()
	{
		if ($this->os != 'win') {
			$cmd = 'chmod -R 755 ' . escapeshellarg($this->backup_dir);
		}
		else {
			$cmd = 'cacls ' . escapeshellarg($this->backup_dir) . ' /t /E /g users:r';
		}

		exec($this->withTimeout($cmd, 600));
	}
}

?>