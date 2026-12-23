<?php
/**
 * 系统（管理员级）计划任务 API —— admin_cron 表 + /etc/cron.d/ep_admincron 渲染
 *
 * 单元：admin-system-cron。职责：
 *   1) 任务 CRUD 与校验（名称/类型/命令/crontab 表达式/防重叠锁）；
 *   2) sync()：把「启用且合法」的任务整体渲染成单一 /etc/cron.d/ep_admincron 文件
 *      （临时文件 + rename 原子替换，0644，root 行，启用 flock -n 前缀防重叠）；
 *   3) run($id)：真正执行一个任务（shell 或 URL GET），写任务日志 + last_run/last_status；
 *      该入口由 cron.d 行调用 framework/cronresync.php run <id> 进入；
 *   4) install_all()：容器启动重建通道（entrypoint → cronresync.php）的唯一归属函数，
 *      = ensureTable + sync。评审#6：install_all 只在本文件定义，其它单元不得重复实现。
 *
 * 安全边界（诚实声明）：任务命令以 root 在容器内执行，属于「面板管理员 = 机器管理员」
 * 模型的既成事实（与 docker 启停、文件管理、host root 口令同一信任级）。防线：
 *   - 控制器 needRole('admin') + CSRF（csrf.js 全局注入）；
 *   - 命令/周期入库前白名单校验，cron 表达式逐字段范围校验，杜绝表达式位注入额外行
 *     （渲染时再次校验 + 对整行做换行剥离）；
 *   - URL 任务强制 http/https scheme + filter_var，禁换行；
 *   - 所有写操作走 audit()。
 *
 * 风格对齐：cron.api.php（unixadd 写 /etc/cron.d 的先例）、dao/admincron.dao.php、
 * 上游 .temp/repos/easypanel/framework/api/adminCron.api.php（已按本仓 runtime 适配：
 * ep_str/ep_request/get_panel_php_* 等本仓不存在的助手全部内联实现）。
 */
class AdmincronAPI extends API
{
	const CRON_FILE = '/etc/cron.d/ep_admincron';
	const LOG_MAX_SIZE = 262144;
	const LOG_KEEP_SIZE = 131072;

	/** cron.d 文件路径（测试可覆盖，避免触碰真实 /etc/cron.d）。 */
	protected $cron_file = self::CRON_FILE;

	/**
	 * 容器启动重建入口（entrypoint → framework/cronresync.php 调用）。
	 * 幂等：建表兜底 + 全量重渲染 cron.d。
	 */
	public function install_all()
	{
		daocall('admincron', 'ensureTable', array());
		return $this->sync();
	}

	public function ensureTable()
	{
		return daocall('admincron', 'ensureTable', array());
	}

	public function add($params)
	{
		$this->ensureTable();
		$data = $this->normalize($params);

		if ($data === false) {
			return false;
		}

		$data['enabled'] = 1;
		$data['last_run'] = 0;
		$data['last_status'] = 0;
		$data['name'] = $this->dedupName(strval($data['name']), 0);

		if (!daocall('admincron', 'add', array($data))) {
			setLastError('保存任务失败');
			return false;
		}

		if ($this->sync() === false) {
			setLastError('任务已保存，但写入 ' . self::CRON_FILE . ' 失败：' . $this->pullError());
		}

		return true;
	}

	public function update($id, $params)
	{
		$this->ensureTable();
		$id = intval($id);
		$task = daocall('admincron', 'get', array($id));

		if (!$task) {
			setLastError('任务不存在');
			return false;
		}

		$data = $this->normalize($params);

		if ($data === false) {
			return false;
		}

		$data['name'] = $this->dedupName(strval($data['name']), $id);

		if (!daocall('admincron', 'updateById', array($id, $data))) {
			setLastError('保存任务失败');
			return false;
		}

		if ($this->sync() === false) {
			setLastError('任务已保存，但写入 ' . self::CRON_FILE . ' 失败：' . $this->pullError());
		}

		return true;
	}

	public function del($id)
	{
		$this->ensureTable();
		$id = intval($id);
		$task = daocall('admincron', 'get', array($id));

		if (!$task) {
			setLastError('任务不存在');
			return false;
		}

		if (!daocall('admincron', 'delById', array($id))) {
			setLastError('删除任务失败');
			return false;
		}

		$dir = $this->logDir();
		@unlink($dir . 'task_' . $id . '.log');
		@unlink($dir . 'task_' . $id . '.lock');

		if ($this->sync() === false) {
			setLastError('任务已删除，但写入 ' . self::CRON_FILE . ' 失败：' . $this->pullError());
		}

		return true;
	}

	public function toggle($id, $enabled)
	{
		$this->ensureTable();
		$id = intval($id);
		$task = daocall('admincron', 'get', array($id));

		if (!$task) {
			setLastError('任务不存在');
			return false;
		}

		$data = array('enabled' => intval($enabled) ? 1 : 0);

		if (!daocall('admincron', 'updateById', array($id, $data))) {
			setLastError('保存任务失败');
			return false;
		}

		// 停用任务的验收点（remoteTest 3）：cron.d 中对应行必须消失。
		if ($this->sync() === false) {
			setLastError('状态已保存，但写入 ' . self::CRON_FILE . ' 失败：' . $this->pullError());
		}

		return true;
	}

	/**
	 * 整体重建 /etc/cron.d/ep_admincron。
	 *
	 * 无启用任务时删除文件（teardown 语义：允许「无任务文件」或已删）。
	 * 写失败（只读挂载/权限）返回 false 并 setLastError，调用方决定如何呈现。
	 */
	public function sync()
	{
		if (is_win()) {
			setLastError('仅 Linux 支持系统定时任务');
			return false;
		}

		$this->ensureTable();

		// 必须先建好日志/锁目录：cron.d 行里的 `flock -n <dir>/task_N.lock` 在
		// 父目录不存在时 open 失败 → flock 直接退出，php 不会被执行，任务永远
		// 跑不起来（run() 里的 mkdir 只在 php 启动后才发生，为时已晚）。
		$this->logDir(true);

		/* 并发发布保护：把“读取启用任务列表 → 生成 → 写临时文件 → rename/删除”
		 * 全程串行化。否则并发保存/停用/删除时，后写者可能用较早快照覆盖较新
		 * 的 cron.d（丢失刚添加的任务），或按旧快照删掉另一请求刚写好的文件。 */
		$lock = $this->acquireSyncLock();
		if ($lock === false) {
			setLastError('无法获取计划任务发布锁，未更新系统调度');
			return false;
		}

		try {
			return $this->syncLocked();
		}
		finally {
			$this->releaseSyncLock($lock);
		}
	}

	private function syncLocked()
	{
		$tasks = daocall('admincron', 'getList', array());
		$lines = '';

		if (!is_array($tasks)) {
			setLastError('读取计划任务失败，未更新系统调度');
			return false;
		}

		foreach ($tasks as $task) {
			if (intval($task['enabled']) != 1) {
				continue;
			}

			$cron = preg_replace('/\s+/', ' ', trim(strval($task['cron'])));
			if (!$this->checkCron($cron)) {
				continue;
			}

			$lines .= $cron . ' root ' . $this->shellCommand(intval($task['id']), intval($task['flock'])) . "\n";
		}

		$file = $this->cron_file;

		if ($lines === '') {
			if (is_file($file) && !@unlink($file)) {
				setLastError('无法删除系统计划任务文件，请检查 /etc/cron.d 权限');
				return false;
			}

			return true;
		}

		$dir = dirname($file);

		if (!is_dir($dir) && !@mkdir($dir, 0755)) {
			setLastError('无法创建 ' . $dir . ' 目录');
			return false;
		}

		$header = "SHELL=/bin/bash\nPATH=/sbin:/bin:/usr/sbin:/usr/bin\nHOME=/\nMAILTO=\"\"\n\n";
		/* 随机临时名 + 拒绝预置软链 + 独占创建：/etc/cron.d 由 root 读取，
		 * 可预测的 pid 名可被同机低权进程预置符号链接把内容写到任意文件；
		 * 并发发布也不能共用同一临时文件。分块写满避免短写留下残缺 cron 行。 */
		$rand = function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999);
		$tmp = $file . '.tmp.' . getmypid() . '.' . $rand;

		if (@is_link($tmp)) {
			setLastError('无法写入系统计划任务文件，临时文件是符号链接');
			return false;
		}

		$fp = @fopen($tmp, 'xb');

		if (!$fp) {
			setLastError('无法写入系统计划任务文件，请检查 /etc/cron.d 权限');
			return false;
		}

		$content = $header . $lines;
		$ok = true;
		$total = strlen($content);
		$off = 0;

		while ($off < $total) {
			$n = @fwrite($fp, substr($content, $off, 8192));

			if ($n === false || $n === 0) {
				$ok = false;
				break;
			}

			$off += $n;
		}

		if ($ok && (!@fflush($fp) || $off !== strlen($content))) {
			$ok = false;
		}

		if (!@fclose($fp) || !$ok) {
			@unlink($tmp);
			setLastError('无法写入系统计划任务文件，请检查 /etc/cron.d 权限');
			return false;
		}

		if (!@chmod($tmp, 0644) || !@rename($tmp, $file)) {
			@unlink($tmp);
			setLastError('无法更新系统计划任务文件，请检查 /etc/cron.d 权限');
			return false;
		}

		return true;
	}

	/**
	 * 获取 cron.d 发布锁（flock）：锁文件放在 admin_cron 目录，不放进
	 * /etc/cron.d（避免 cron 加载目录出现额外文件）。拿不到锁时保留上次发布结果。
	 */
	private function acquireSyncLock()
	{
		$dir = $this->logDir(false);
		$lockfile = $dir . 'sync.lock';

		if (is_link(rtrim($dir, '/')) || is_link($lockfile) || (file_exists($lockfile) && !is_file($lockfile))) {
			return false;
		}

		$fp = @fopen($lockfile, 'c');

		if ($fp === false) {
			return false;
		}

		$st = @fstat($fp);
		if (!$st || $st['nlink'] !== 1 || ($st['mode'] & 0170000) !== 0100000) {
			@fclose($fp);
			return false;
		}

		if (!@flock($fp, LOCK_EX)) {
			@fclose($fp);
			return false;
		}

		return $fp;
	}

	private function releaseSyncLock($fp)
	{
		if (is_resource($fp)) {
			@flock($fp, LOCK_UN);
			@fclose($fp);
		}
	}

	/**
	 * 后台触发一次执行（不阻塞界面）：nohup 拉起 run()，日志照常落盘。
	 */
	public function spawn($id)
	{
		$this->ensureTable();
		$id = intval($id);
		$task = daocall('admincron', 'get', array($id));

		if (!$task) {
			setLastError('任务不存在');
			return false;
		}

		if (is_win()) {
			setLastError('仅 Linux 支持系统定时任务');
			return false;
		}

		if (!function_exists('exec')) {
			setLastError('exec 函数被禁用，无法执行任务');
			return false;
		}

		// 先建目录：flock 打开锁文件时父目录不存在会直接失败（与 sync() 同理）。
		$this->logDir(true);
		$flock = (is_array($task) && isset($task['flock']) && is_scalar($task['flock'])) ? intval($task['flock']) : 0;
		@exec('nohup ' . $this->shellCommand($id, $flock) . ' </dev/null >/dev/null 2>&1 &');
		return true;
	}

	/**
	 * 真正执行任务（cron.d 行 / spawn 的最终入口）。
	 *
	 * 锁的分层（重要，别改回双锁）：
	 *   - flock=1 且镜像内有 flock 二进制时，shellCommand() 已在本进程外层执行
	 *     `flock -n <task_N.lock>`，锁由内核随进程持有；此时 run() 内**绝不能再**
	 *     对同一文件 LOCK_EX|LOCK_NB —— flock 锁按打开文件描述计，同进程第二个 fd
	 *     申请同样会失败，导致每次正常执行都被误判「上次尚未结束」而跳过。
	 *   - 仅当镜像缺少 flock 二进制（shellCommand 未加前缀、当前 kangle 镜像实测
	 *     存在 /usr/bin/flock，此为降级路径）时，才用 php 级锁兜底。
	 */
	public function run($id)
	{
		if (is_win()) {
			setLastError('仅 Linux 支持系统定时任务');
			return false;
		}

		$this->ensureTable();
		$id = intval($id);
		$task = daocall('admincron', 'get', array($id));

		if (!$task) {
			setLastError('任务不存在');
			return false;
		}

		$dir = $this->logDir(true);

		if (!is_dir($dir)) {
			setLastError('无法创建日志目录 ' . $dir);
			return false;
		}

		$logfile = $dir . 'task_' . $id . '.log';
		$lock = null;

		// 见方法注释：外层已有 flock -n 时不再重复加锁，仅缺二进制时兜底。
		if (!empty($task['flock']) && $this->flockBin() === false) {
			$lockfile = $dir . 'task_' . $id . '.lock';
			$lock = @fopen($lockfile, 'c');

			if (!$lock) {
				setLastError('无法创建任务锁文件');
				return false;
			}

			if (!flock($lock, LOCK_EX | LOCK_NB)) {
				$this->appendLog($logfile, '[' . date('Y-m-d H:i:s') . "] 上次执行尚未结束，本次已跳过\n");
				fclose($lock);
				return false;
			}
		}

		$type = $task['type'] === 'url' ? 'URL 访问' : 'Shell 命令';
		$this->appendLog($logfile, '[' . date('Y-m-d H:i:s') . '] 开始执行（' . $type . "）\n");
		$ok = false;

		if ($task['type'] === 'url') {
			$ok = $this->runUrl($task['cmd'], $logfile);
		}
		else if ($task['type'] === 'shell') {
			$ok = $this->runShell($task['cmd'], $logfile);
		}
		else {
			$this->appendLog($logfile, "未知的任务类型，已跳过\n");
		}

		// 状态写回失败不能静默：任务已实际执行，但面板「上次运行/状态」会永远停在
		// 旧值，用户会误以为任务从未运行。写回失败至少要在任务日志里留痕。
		if (!daocall('admincron', 'updateById', array($id, array(
		'last_run' => time(),
		'last_status' => $ok ? 1 : 2
		)))) {
			$this->appendLog($logfile, '[' . date('Y-m-d H:i:s') . "] 执行状态写入数据库失败，面板显示的上次运行时间/状态可能不准\n");
		}

		if ($lock) {
			flock($lock, LOCK_UN);
			fclose($lock);
		}

		return $ok;
	}

	public function getLog($id)
	{
		$file = $this->logDir(false) . 'task_' . intval($id) . '.log';

		if (!is_file($file)) {
			return '';
		}

		$max = 8192;
		$fp = $this->openLockedLog($file, 'rb');

		if (!$fp) {
			return '';
		}

		/* 与 appendLog() 的写锁互斥：轮转是「截断再写末尾」，不加锁可能读到
		 * 截断后尚未重写的空/半截内容。持有共享锁后再取大小，避免 stat 与
		 * 读取之间文件被轮转而 fseek 到负偏移。 */
		$size = fstat($fp)['size'];

		if ($size > $max) {
			fseek($fp, 0 - $max, SEEK_END);
		}

		$log = fread($fp, $max);
		flock($fp, LOCK_UN);
		fclose($fp);
		$log = preg_replace('/^[\x80-\xBF]+/', '', $log);

		if ($size > $max) {
			$log = "（仅显示最后 8KB）\n" . $log;
		}

		return $log;
	}

	public function getLogFull($id)
	{
		$file = $this->logDir(false) . 'task_' . intval($id) . '.log';

		if (!is_file($file)) {
			return '';
		}

		$fp = $this->openLockedLog($file, 'rb');

		if (!$fp) {
			return '';
		}

		// 同 getLog()：共享锁避免与 appendLog() 的轮转截断交错；
		// 正常日志由轮转控制在 256KiB 内，这里再设 1MiB 硬上限，防异常膨胀文件
		// 在「查看完整日志」时整包读入内存。
		$log = stream_get_contents($fp, 1048576);
		flock($fp, LOCK_UN);
		fclose($fp);

		return $log === false ? '' : $log;
	}

	public function clearLog($id)
	{
		$file = $this->logDir(false) . 'task_' . intval($id) . '.log';

		if (!file_exists($file) && !is_link($file)) {
			return true;
		}

		// 不换 inode，等待锁的追加进程不会写入已删除的文件。
		$fp = $this->openLockedLog($file, 'r+b');
		if (!$fp) {
			return false;
		}
		$ok = ftruncate($fp, 0);
		fclose($fp);
		return $ok;
	}

	/**
	 * 5 段 crontab 表达式校验（逐字段范围检查，兼容 a-b 区间、步长、逗号列表）
	 */
	public function checkCron($expr)
	{
		if (!is_scalar($expr)) {
			return false;
		}

		$parts = preg_split('/\s+/', trim(strval($expr)));

		if (count($parts) !== 5) {
			return false;
		}

		$ranges = array(array(0, 59), array(0, 23), array(1, 31), array(1, 12), array(0, 7));

		for ($i = 0; $i < 5; $i++) {
			if (!$this->checkCronField($parts[$i], $ranges[$i][0], $ranges[$i][1])) {
				return false;
			}
		}

		return true;
	}

	/**
	 * 把 5 段 crontab 表达式转成中文描述，无法识别时原样返回
	 */
	public function describe($cron)
	{
		if (!is_scalar($cron)) {
			return '';
		}

		$cron = trim(preg_replace('/\s+/', ' ', strval($cron)));
		$p = explode(' ', $cron);

		if (count($p) !== 5) {
			return $cron;
		}

		list($mi, $h, $d, $mo, $w) = $p;
		$time = sprintf('%02d:%02d', intval($h), intval($mi));

		if (preg_match('/^\d+$/', $mi) && preg_match('/^\d+$/', $h) && $d === '*' && $mo === '*' && $w === '*') {
			return '每天 ' . $time . ' 执行';
		}

		if ($mi === '*' && $h === '*' && $d === '*' && $mo === '*' && $w === '*') {
			return '每分钟执行';
		}

		if (preg_match('#^\*/(\d+)$#', $mi, $m) && $h === '*' && $d === '*' && $mo === '*' && $w === '*') {
			return '每 ' . intval($m[1]) . ' 分钟执行';
		}

		if (preg_match('/^\d+$/', $mi) && preg_match('#^\*/(\d+)$#', $h, $m) && $d === '*' && $mo === '*' && $w === '*') {
			return '每 ' . intval($m[1]) . ' 小时的第 ' . intval($mi) . ' 分钟执行';
		}

		if (preg_match('/^\d+$/', $mi) && preg_match('/^\d+$/', $h) && preg_match('#^\*/(\d+)$#', $d, $m) && $mo === '*' && $w === '*') {
			return '每 ' . intval($m[1]) . ' 天的 ' . $time . ' 执行';
		}

		if (preg_match('/^\d+$/', $mi) && $h === '*' && $d === '*' && $mo === '*' && $w === '*') {
			return '每小时的第 ' . intval($mi) . ' 分钟执行';
		}

		if (preg_match('/^\d+$/', $mi) && preg_match('/^\d+$/', $h) && $d === '*' && $mo === '*' && preg_match('/^[0-7]$/', $w)) {
			$names = array('日', '一', '二', '三', '四', '五', '六');
			$idx = $w === '7' ? 0 : intval($w);
			return '每周' . $names[$idx] . ' ' . $time . ' 执行';
		}

		if (preg_match('/^\d+$/', $mi) && preg_match('/^\d+$/', $h) && preg_match('/^\d+$/', $d) && $mo === '*' && $w === '*') {
			return '每月 ' . intval($d) . ' 日 ' . $time . ' 执行';
		}

		if (preg_match('/^\d+$/', $mi) && preg_match('/^\d+$/', $h) && preg_match('/^\d+$/', $d) && preg_match('/^\d+$/', $mo) && $w === '*') {
			return '每年 ' . intval($mo) . ' 月 ' . intval($d) . ' 日 ' . $time . ' 执行';
		}

		return $cron;
	}

	/* ---------------------------------------------------------------- 私有 */

	/**
	 * 组装 cron.d 行里的执行命令。
	 *
	 * 形如：
	 *   flock -n '<lock>' '<php>' -c '<ini>' '<SYS_ROOT>/cronresync.php' run <id> >/dev/null 2>&1
	 * 无 flock 二进制或任务未勾选防重叠时省略 flock 前缀（run() 内还有 php 级锁兜底）。
	 */
	private function shellCommand($id, $flock)
	{
		$php = $this->phpBin();
		$ini = $this->phpIni();
		$runner = SYS_ROOT . '/cronresync.php';
		$cmd = '';

		// flock 二进制不加引号：flockBin() 只会命中硬编码白名单（/usr/bin/flock、
		// /bin/flock），无注入面；加引号会让输出变成 `'/usr/bin/flock' -n`，
		// 既难看也破坏验收测试对字面量 "flock -n" 的 grep。其余参数照常转义。
		if ($flock && $this->flockBin()) {
			$cmd .= $this->flockBin() . ' -n ' . escapeshellarg($this->logDir(false) . 'task_' . intval($id) . '.lock') . ' ';
		}

		$cmd .= escapeshellarg($php);

		if ($ini !== '') {
			$cmd .= ' -c ' . escapeshellarg($ini);
		}

		$cmd .= ' ' . escapeshellarg($runner) . ' run ' . intval($id) . ' >/dev/null 2>&1';
		return $cmd;
	}

	private function phpBin()
	{
		static $cached = null;

		if ($cached !== null) {
			return $cached;
		}

		$cached = PHP_BINARY;

		foreach (array('/usr/bin/php74', '/usr/bin/php') as $cand) {
			if (@is_executable($cand)) {
				$cached = $cand;
				break;
			}
		}

		return $cached;
	}

	private function phpIni()
	{
		static $cached = null;

		if ($cached !== null) {
			return $cached;
		}

		$cached = '';
		$cand = dirname($GLOBALS['safe_dir']) . '/ext/tpl_php74/php-templete.ini';

		if (@is_file($cand)) {
			$cached = $cand;
		}

		return $cached;
	}

	private function flockBin()
	{
		static $cached = null;

		if ($cached !== null) {
			return $cached;
		}

		$cached = false;

		foreach (array('/usr/bin/flock', '/bin/flock') as $cand) {
			if (@is_executable($cand)) {
				$cached = $cand;
				break;
			}
		}

		return $cached;
	}

	/**
	 * URL 任务的最终执行边界校验：仅允许 http/https，拒绝控制字符/空白/无主机。
	 *
	 * normalize() 入库时已校验，但 run() 是真正以 root 发起请求的位置：历史数据
	 * 或直接改库可能绕过入库校验，file://、php://、expect:// 等 wrapper 会被
	 * fopen 当成协议执行/读取本地资源。执行前按同一白名单再校验一次。
	 */
	private function validTaskUrl($url)
	{
		if (!is_string($url) || $url === '' || strlen($url) > 8000) {
			return false;
		}

		if (preg_match('/[\x00-\x20\x7F]/', $url)) {
			return false;
		}

		if (!preg_match('!^https?://!i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
			return false;
		}

		$parts = @parse_url($url);

		if (!is_array($parts) || empty($parts['host'])) {
			return false;
		}

		$scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';

		if ($scheme !== 'http' && $scheme !== 'https') {
			return false;
		}

		/* SSRF 静态兜底：面板以 root 发起请求，管理员误填或历史脏数据指向
		 * localhost / 内网 / 链路本地 / 云元数据地址时，会把面板网络边界当成
		 * 内网跳板。这里只做字面量判定（不解析 DNS，避免离线/CI 环境误杀）。 */
		$host = strtolower(trim(strval($parts['host']), '[]'));

		if ($host === 'localhost' || substr($host, -10) === '.localhost'
			|| substr($host, -8) === '.local' || substr($host, -9) === '.internal'
			|| $host === 'metadata.google.internal') {
			return false;
		}

		if (filter_var($host, FILTER_VALIDATE_IP)) {
			$public = filter_var(
				$host,
				FILTER_VALIDATE_IP,
				FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
			);

			if ($public === false) {
				return false;
			}
		}

		return true;
	}

	/**
	 * 入库前归一化 + 白名单校验。
	 */
	private function normalize($params)
	{
		$name = isset($params['name']) ? trim(strval($params['name'])) : '';
		$name = str_replace(array("\r", "\n"), ' ', $name);
		$name = preg_replace('/\s+/', ' ', $name);
		$type = isset($params['type']) ? trim(strval($params['type'])) : '';
		$cmd = isset($params['cmd']) ? trim(strval($params['cmd'])) : '';
		$cron = isset($params['cron']) ? preg_replace('/\s+/', ' ', trim(strval($params['cron']))) : '';
		$flock = !empty($params['flock']) ? 1 : 0;

		$nameLen = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);

		if ($nameLen < 1 || $nameLen > 100) {
			setLastError('任务名称不能为空且不能超过 100 个字符');
			return false;
		}

		if ($type !== 'shell' && $type !== 'url') {
			setLastError('任务类型不正确');
			return false;
		}

		if ($cmd === '') {
			setLastError('命令或网址不能为空');
			return false;
		}

		if (strlen($cmd) > 8000) {
			setLastError('命令内容不能超过 8000 个字符');
			return false;
		}

		if ($type === 'url') {
			if (!$this->validTaskUrl($cmd)) {
				setLastError('网址格式不正确，必须以 http:// 或 https:// 开头');
				return false;
			}
		}

		if (!$this->checkCron($cron)) {
			setLastError('执行周期格式不正确，请填写 5 段 crontab 表达式，例如 */5 * * * *');
			return false;
		}

		return array(
			'name' => $name,
			'type' => $type,
			'cmd' => $cmd,
			'cron' => $cron,
			'flock' => $flock
		);
	}

	/**
	 * 同名任务自动加序号（2-B 体验决策）：避免列表里出现无法区分的重名任务。
	 */
	private function dedupName($name, $exclude_id)
	{
		$tasks = daocall('admincron', 'getList', array());

		if (!is_array($tasks)) {
			return $name;
		}

		$used = array();

		foreach ($tasks as $task) {
			if (intval($task['id']) === intval($exclude_id)) {
				continue;
			}

			$used[strval($task['name'])] = true;
		}

		if (!isset($used[$name])) {
			return $name;
		}

		for ($i = 2; $i < 1000; $i++) {
			$candidate = $name . '-' . $i;

			if (!isset($used[$candidate])) {
				return $candidate;
			}
		}

		return $name . '-' . dechex(time());
	}

	private function pullError()
	{
		$err = isset($GLOBALS['last_error']) ? $GLOBALS['last_error'] : '';
		setLastError('');
		return $err;
	}

	private function checkCronField($field, $min, $max)
	{
		if ($field === '' || !preg_match('#^[0-9*,/-]+$#', $field)) {
			return false;
		}

		foreach (explode(',', $field) as $part) {
			if ($part === '') {
				return false;
			}

			$pos = strpos($part, '/');

			if ($pos !== false) {
				$step = substr($part, $pos + 1);
				$part = substr($part, 0, $pos);

				/* 步长必须落在字段取值范围内（分钟 1-59、小时 1-23 等）：
				 * 原实现只校验 >=1，超大 step（如 999999999999）会被原样写进 cron。 */
				if (!ctype_digit($step) || intval($step) < 1 || intval($step) > $max) {
					return false;
				}
			}

			if ($part === '*') {
				continue;
			}

			$pos = strpos($part, '-');

			if ($pos !== false) {
				$a = substr($part, 0, $pos);
				$b = substr($part, $pos + 1);

				if (!ctype_digit($a) || !ctype_digit($b)) {
					return false;
				}

				$a = intval($a);
				$b = intval($b);

				if ($a < $min || $b > $max || $a > $b) {
					return false;
				}
			}
			else {
				if (!ctype_digit($part)) {
					return false;
				}

				$v = intval($part);

				if ($v < $min || $v > $max) {
					return false;
				}
			}
		}

		return true;
	}

	private function runShell($cmd, $logfile)
	{
		if (!function_exists('proc_open')) {
			$this->appendLog($logfile, "执行失败：proc_open 函数被禁用\n");
			return false;
		}

		$mark = '__EP_EXIT_' . uniqid() . '__';
		$script = '( ' . $cmd . "\n) 2>&1\n" . 'echo ' . $mark . '$?' . "\n";
		$cmdline = '/bin/sh -c ' . escapeshellarg($script);
		/* OS 级兜底超时：脚本卡死时不再永久占用计划任务进程并导致 flock 锁
		 * 长期不释放（后续同类任务全被跳过）；默认 2 小时，可用
		 * EP_ADMINCRON_TIMEOUT 覆盖。 */
		$timeout = 7200;
		$env_timeout = getenv('EP_ADMINCRON_TIMEOUT');

		if ($env_timeout !== false && intval($env_timeout) > 0) {
			$timeout = intval($env_timeout);
		}

		if (function_exists('ep_cmd_timeout')) {
			$cmdline = ep_cmd_timeout($cmdline, $timeout, 'EP_ADMINCRON_TIMEOUT');
		}

		/* 可靠性与低负载：shell_exec 会把任务的**全部**输出整包读入 PHP 内存，
		 * 计划任务打印大量日志时足以把 FPM/CLI 进程 OOM；同时它没有并发排空，
		 * 输出超管道缓冲后父进程读端阻塞也会把任务挂死。改用 proc_open 并发
		 * 排空 stdout/stderr，只在内存保留末尾 128KiB 滚动窗口（日志最终只取
		 * 最后 10000 字符，退出码标记也在输出末尾），内存占用恒定。 */
		$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
		$process = @proc_open($cmdline, $spec, $pipes);

		if (!is_resource($process)) {
			$this->appendLog($logfile, "执行失败：无法启动命令\n");
			return false;
		}

		if (isset($pipes[0]) && is_resource($pipes[0])) {
			fclose($pipes[0]);
		}

		$open = array();

		foreach (array(1, 2) as $idx) {
			if (isset($pipes[$idx]) && is_resource($pipes[$idx])) {
				stream_set_blocking($pipes[$idx], false);
				$open[$idx] = $pipes[$idx];
			}
		}

		$keep = 131072;
		$raw = '';
		$deadline = microtime(true) + $timeout + 30;
		$timed_out = false;

		while (!empty($open)) {
			$remain = $deadline - microtime(true);

			if ($remain <= 0) {
				break;
			}

			$read = array_values($open);
			$write = null;
			$except = null;
			$sec = intval($remain);
			$usec = intval(($remain - $sec) * 1000000);
			$ready = @stream_select($read, $write, $except, $sec, $usec);

			if ($ready === false || $ready === 0) {
				if ($ready === false) {
					break;
				}
				continue;
			}

			foreach ($read as $fh) {
				$idx = array_search($fh, $open, true);

				if ($idx === false) {
					continue;
				}

				$chunk = @fread($fh, 65536);

				if ($chunk === false) {
					fclose($fh);
					unset($open[$idx]);
					continue;
				}

				if ($chunk === '') {
					if (feof($fh)) {
						fclose($fh);
						unset($open[$idx]);
					}
					continue;
				}

				$raw .= $chunk;

				if (strlen($raw) > $keep) {
					$raw = substr($raw, -$keep);
				}
			}
		}

		foreach ($open as $fh) {
			if (is_resource($fh)) {
				fclose($fh);
			}
		}

		$status = array('running' => true, 'exitcode' => -1);

		if (microtime(true) >= $deadline) {
			$timed_out = true;
			@proc_terminate($process, 9);
		}

		while (!$timed_out) {
			$status = @proc_get_status($process);

			if (!is_array($status) || empty($status['running'])) {
				break;
			}

			if (microtime(true) >= $deadline) {
				$timed_out = true;
				@proc_terminate($process, 9);
				$status = @proc_get_status($process);
				break;
			}

			usleep(20000);
		}

		$close_code = @proc_close($process);
		$exit = (is_array($status) && isset($status['exitcode']) && $status['exitcode'] !== -1)
			? intval($status['exitcode'])
			: intval($close_code);
		$code = -1;
		$pos = strrpos($raw, $mark);

		if ($pos !== false) {
			$code = intval(trim(substr($raw, $pos + strlen($mark))));
			$raw = substr($raw, 0, $pos);
		}
		else if (!$timed_out && $exit !== -1) {
			$code = $exit;
		}

		if ($timed_out) {
			$code = 124;
		}

		$output = $this->tailText(is_string($raw) ? rtrim($raw, "\n") : '', 10000);
		$this->appendLog($logfile, '[' . date('Y-m-d H:i:s') . '] ' . ($code === 0 ? '执行成功' : '执行失败')
			. '：退出码 ' . $code . ($output === '' ? "，无输出\n" : "\n" . $output . "\n"));
		return $code === 0;
	}

	private function runUrl($url, $logfile)
	{
		if (!$this->validTaskUrl($url)) {
			$this->appendLog($logfile, '[' . date('Y-m-d H:i:s') . "] 执行失败：URL 协议或格式非法（仅支持 http/https）\n");
			return false;
		}

		/* 手动逐跳校验跳转：PHP http wrapper 自动跟随不重校验目标主机，会被
		 * 公网 URL 302 到内网/元数据地址绕过 validTaskUrl 的静态拦截。这里关闭
		 * 自动跟随（最多 3 跳，'max_redirects' => 3 保留口径），每一跳都重新
		 * 过 validTaskUrl；协议/主机变化时拒绝继续跟随。 */
		$current = $url;
		$body = false;
		$code = 0;
		$hops = 0;

		while (true) {
			/* 显式校验证书与超时（与 notify/healthprobe 同口径）。 */
			$context = stream_context_create(array(
				'http' => array(
					'timeout' => 30,
					'ignore_errors' => true,
					'user_agent' => 'NextPanel-Cron/1.0',
					'follow_location' => 0,
					'max_redirects' => 3,
				),
				'ssl' => array(
					'verify_peer' => true,
					'verify_peer_name' => true,
				),
			));
			// 响应头从 stream 元数据读取：PHP 5.6~8.x 通用，且不触碰已弃用的 $http_response_header
			$body = false;
			$code = 0;
			$location = '';
			$fp = @fopen($current, 'rb', false, $context);

			if ($fp) {
				$meta = stream_get_meta_data($fp);
				// 响应体最多读取 1MiB：被请求站点返回超大页面时不再整包读入内存。
				$body = stream_get_contents($fp, 1048576);
				fclose($fp);

				if (isset($meta['wrapper_data']) && is_array($meta['wrapper_data'])) {
					foreach ($meta['wrapper_data'] as $header) {
						if (preg_match('!^HTTP/\S+\s+(\d+)!', $header, $match)) {
							$code = intval($match[1]);
						}
						else if (stripos($header, 'Location:') === 0) {
							$location = trim(substr($header, 9));
						}
					}
				}
			}

			if ($body === false) {
				$this->appendLog($logfile, '[' . date('Y-m-d H:i:s') . "] 执行失败：请求失败，无响应\n");
				return false;
			}

			if ($code < 300 || $code >= 400 || $location === '') {
				break;
			}

			if ($hops >= 3) {
				$this->appendLog($logfile, '[' . date('Y-m-d H:i:s') . "] 执行失败：跳转次数超过上限\n");
				return false;
			}

			$next = $this->resolveRedirectUrl($current, $location);

			if ($next === '' || !$this->validTaskUrl($next)) {
				$this->appendLog($logfile, '[' . date('Y-m-d H:i:s') . "] 执行失败：跳转目标被拒绝（" . $code . "）\n");
				return false;
			}

			++$hops;
			$current = $next;
		}

		$ok = $code >= 200 && $code < 300;
		$this->appendLog($logfile, '[' . date('Y-m-d H:i:s') . '] ' . ($ok ? '执行成功' : '执行失败')
			. '：HTTP ' . $code . '，响应 ' . strlen($body) . " 字节\n");
		return $ok;
	}

	/**
	 * 解析 Location（可能是相对地址），返回绝对 http(s) URL；非法返回 ''。
	 */
	private function resolveRedirectUrl($base, $location)
	{
		$location = trim(strval($location));

		if ($location === '' || preg_match('/[\x00-\x20\x7F]/', $location)) {
			return '';
		}

		if (preg_match('!^https?://!i', $location)) {
			return $location;
		}

		$b = @parse_url($base);

		if (!is_array($b) || empty($b['scheme']) || empty($b['host'])) {
			return '';
		}

		$origin = strtolower($b['scheme']) . '://' . $b['host'] . (isset($b['port']) ? ':' . intval($b['port']) : '');

		if (substr($location, 0, 2) === '//') {
			return strtolower($b['scheme']) . ':' . $location;
		}

		if (substr($location, 0, 1) === '/') {
			return $origin . $location;
		}

		$dir = isset($b['path']) ? preg_replace('!/[^/]*$!', '/', $b['path']) : '/';
		return $origin . $dir . $location;
	}

	private function logDir($create = true)
	{
		$dir = $GLOBALS['safe_dir'] . 'admin_cron/';

		if ($create && !is_dir($dir)) {
			@mkdir($dir, 0700, true);
		}

		return $dir;
	}

	private function openLockedLog($file, $mode)
	{
		clearstatcache(true, $file);
		if (is_link(dirname($file)) || is_link($file) || (file_exists($file) && !is_file($file))) {
			return false;
		}
		$fp = @fopen($file, $mode);
		if (!$fp) {
			return false;
		}
		if (!flock($fp, $mode === 'rb' ? LOCK_SH : LOCK_EX)) {
			fclose($fp);
			return false;
		}
		// 等锁期间路径可能已被替换，只接受仍对应原路径的单链接普通文件。
		clearstatcache(true, $file);
		$stat = fstat($fp);
		$path = @lstat($file);
		if (!$stat || !$path || ($path['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1
			|| $stat['dev'] !== $path['dev'] || $stat['ino'] !== $path['ino']) {
			fclose($fp);
			return false;
		}
		return $fp;
	}

	private function appendLog($file, $text)
	{
		/* 追加与轮转必须在同一个 flock 临界区内完成。
		 * 原实现用 file_put_contents(APPEND) 追加、再单独读末尾、再
		 * file_put_contents 截断重写：两次加锁之间若有另一个进程（手动运行与
		 * cron 可能并发）追加了一行，截断重写会把它直接丢掉。 */
		/* 拒绝目标为软链：日志路径在 shared /var/run 等可写目录时，低权限用户
		 * 可预置软链把 cron 日志重定向到面板配置/脚本文件。 */
		if (@is_link($file)) {
			return;
		}

		$fp = $this->openLockedLog($file, 'c+b');

		if (!$fp) {
			return;
		}

		if (fseek($fp, 0, SEEK_END) !== 0) {
			fclose($fp);
			return;
		}
		/* 分块写满：单次 fwrite 在磁盘满时必须校验返回值，否则日志被截成半行；
		 * 写入失败时保持原样，不能轮转截断已有日志。 */
		$ok = true;
		$wtotal = strlen($text);
		$woff = 0;

		while ($woff < $wtotal) {
			$n = @fwrite($fp, substr($text, $woff, 8192));

			if ($n === false || $n === 0) {
				$ok = false;
				break;
			}

			$woff += $n;
		}

		$size = ftell($fp);

		// 未超限或本次写入失败（磁盘满）时保持原样，不能截断已有日志
		if (!$ok || $size === false || $size <= self::LOG_MAX_SIZE) {
			fflush($fp);
			flock($fp, LOCK_UN);
			fclose($fp);
			return;
		}

		if (fseek($fp, $size - self::LOG_KEEP_SIZE, SEEK_SET) !== 0) {
			fclose($fp);
			return;
		}
		$tail = stream_get_contents($fp, self::LOG_KEEP_SIZE);
		if ($tail === false || strlen($tail) !== self::LOG_KEEP_SIZE) {
			fclose($fp);
			return;
		}
		$tail = preg_replace('/^[\x80-\xBF]+/', '', $tail);
		$pos = strpos($tail, "\n");

		if ($pos !== false && $pos + 1 < strlen($tail)) {
			$tail = substr($tail, $pos + 1);
		}

		if (@ftruncate($fp, 0) && fseek($fp, 0, SEEK_SET) === 0) {
			/* 轮转重写末尾内容同样分块写满：短写会让日志只剩半截，且旧内容
			 * 已被截断，等于整段丢失。 */
			$rlen = strlen($tail);
			$roff = 0;

			while ($roff < $rlen) {
				$n = @fwrite($fp, substr($tail, $roff, 8192));

				if ($n === false || $n === 0) {
					break;
				}

				$roff += $n;
			}

			/* 末尾重写再短写：旧内容已截断，无法恢复，只能退回重写本次新行，
			 * 不能把半截日志当成完整轮转结果静默放过。 */
			if ($roff !== $rlen) {
				@fseek($fp, 0, SEEK_SET);
				@ftruncate($fp, 0);
				$roff = 0;

				while ($roff < $wtotal) {
					$n = @fwrite($fp, substr($text, $roff, 8192));

					if ($n === false || $n === 0) {
						break;
					}

					$roff += $n;
				}
			}
		}

		fflush($fp);
		flock($fp, LOCK_UN);
		fclose($fp);
	}

	private function tailText($text, $max)
	{
		if (strlen($text) <= $max) {
			return $text;
		}

		$text = substr($text, 0 - $max);
		$text = preg_replace('/^[\x80-\xBF]+/', '', $text);
		return "（输出过长，仅保留末尾部分）\n" . $text;
	}
}

?>
