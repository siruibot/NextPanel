<?php
/**
 * healthprobe.api.php —— 源站/辅节点健康探测 + 故障摘除 + 通知事件（1 分钟 cron）
 *
 * 单元：origin-node-health-probe。模型照抄 dnsmgr app/service/TaskRunner.php:45-147
 * 的 dmtask 判抖逻辑（errcount 连续计数 + cycle 阈值翻转 + 翻转才写事件/发通知），
 * 落到本面板的 SQLite health_node/health_event 两张表上。
 *
 * 调用通道：
 *   1) cron：/etc/cron.d/ep_healthprobe 每分钟直接执行本文件（CLI 自举块，见文件头），
 *      不经过 shell.api.php（该文件无主，禁止改动），也不依赖 http 入口的会话。
 *   2) web：admin/control/health.ctl.php 通过 apicall('healthprobe', ...) 调用。
 *   3) 容器重建后由 framework/cronresync.php（admin-system-cron 单元）调 install_cron() 重建。
 *
 * 通知联动是旁路：apicall('notify','send',...) 一律 try/catch，失败不影响
 * health_event 落行（notify.api 缺失时 class_exists 兜底直接跳过）。
 */

/* ── CLI 自举：cron 直接跑本文件时，先搭 runtime 再走 apicall('healthprobe','run') ──
 * 为什么要放在类声明之前：`class HealthprobeApi extends API` 依赖 runtime.php 里
 * __load_core('core:api') 载入的 API 基类；用户态父类在 PHP 7 是运行到声明处才绑定，
 * 类体之后的自举代码永远执行不到（第一步就 fatal "Class 'API' not found"）。
 * 因此：先定义常量→include runtime→再 require 本文件（此时 BOOT 已定义，第二次
 * 进入直接落到类声明），类可用后再调 run()。
 * include_once/require_once 对「入口脚本自身」会判重跳过，所以必须用裸 require。
 * 与 shell.php / crontab.php 同样的 SYS_ROOT/APPLICATON_ROOT 口径。 */
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0])
	&& realpath(strval($_SERVER['argv'][0])) === realpath(__FILE__)
	&& !defined('EP_HEALTHPROBE_BOOT')) {
	define('EP_HEALTHPROBE_BOOT', 1);
	@set_time_limit(0);
	date_default_timezone_set('Asia/Shanghai');
	define('SYS_ROOT', dirname(dirname(__FILE__)));
	define('APPLICATON_ROOT', '');
	include_once SYS_ROOT . '/runtime.php';
	require __FILE__;

	$ret = apicall('healthprobe', 'run', array());

	if (is_array($ret) || is_object($ret)) {
		$ret = json_encode($ret, JSON_UNESCAPED_UNICODE);
	}

	echo '[healthprobe] ' . strval($ret) . "\n";
	exit(0);
}

class HealthprobeApi extends API
{
	const CRON_FILE = '/etc/cron.d/ep_healthprobe';
	const LOCK_FILE = '/vhs/kangle/var/log/healthprobe.lock';
	const LOG_DIR = '/vhs/kangle/var/log';
	const LOG_FILE = '/vhs/kangle/var/log/healthprobe.log';
	/* 类型白名单与范围钳制 */
	const TYPES = array('tcp', 'http', 'ping');
	const DEFAULT_TIMEOUT = 3;
	const MAX_TIMEOUT = 15;
	const DEFAULT_CYCLE = 1;
	const MAX_CYCLE = 10;
	const MAX_EVENT_KEEP = 5000;

	/**
	 * 总开关是否打开（setting.healthprobe_enabled，缺省视为开）
	 */
	public function enabled()
	{
		$v = daocall('setting', 'get', array('healthprobe_enabled'));
		return $v === null || $v === '' ? true : (intval($v) === 1);
	}

	/**
	 * 设置总开关并同步 cron 文件。
	 * 关闭 = 停 cron + （可选）把因探测被摘除联动关闭；探测数据保留。
	 *
	 * @param bool $on
	 * @return bool cron 文件落盘是否成功
	 */
	public function setEnabled($on)
	{
		$on = $on ? 1 : 0;
		// 原实现忽略开关写入结果：数据库异常时 cron 仍会被装/删并返回成功，
		// 但容器重建后 cronresync 按旧 setting 恢复，总开关静默回退。
		if (!daocall('setting', 'add', array('healthprobe_enabled', $on))) {
			setLastError('健康探测开关写入失败（数据库异常）');
			return false;
		}

		return $this->install_cron($on === 1);
	}

	/**
	 * 写/删 /etc/cron.d/ep_healthprobe。$on 为 null 时按当前总开关决定。
	 * 该方法是 admin-system-cron 单元的 cronresync.php 在每次容器启动后调用的
	 * 重建入口（entrypoint.sh 已预留 healthprobe.api.php install_cron 钩子）。
	 *
	 * @param bool|null $on
	 * @return bool
	 */
	public function install_cron($on = null)
	{
		if (is_win()) {
			setLastError('健康探测 cron 仅支持 Linux');
			return false;
		}

		if ($on === null) {
			$on = $this->enabled();
		}

		if (!$on) {
			if (is_file(self::CRON_FILE)) {
				if (!@unlink(self::CRON_FILE)) {
					setLastError('无法删除 ' . self::CRON_FILE);
					return false;
				}
			}

			return true;
		}

		$php = $this->phpBin();

		if (!$php) {
			setLastError('容器内未找到 php74/php，无法安装健康探测 cron');
			return false;
		}

		$script = realpath(__FILE__);

		if (!$script) {
			$script = SYS_ROOT . '/api/healthprobe.api.php';
		}

		/* 每分钟一次；mkdir 兜底日志目录；输出落 healthprobe.log 便于面板外排查。
		 * 路径全部 escapeshellarg；本行内容由面板生成，不含用户输入。 */
		$line = '* * * * * root mkdir -p ' . self::LOG_DIR . ' && ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' >> ' . self::LOG_FILE . " 2>&1\n";
		$msg = "SHELL=/bin/bash\nPATH=/sbin:/bin:/usr/sbin:/usr/bin\nHOME=/\nMAILTO=\"\"\n" . $line;

		if (!is_dir('/etc/cron.d') && !@mkdir('/etc/cron.d', 0755)) {
			setLastError('无法创建 /etc/cron.d 目录');
			return false;
		}

		$tmp = self::CRON_FILE . '.tmp.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));

		if (@is_link($tmp)) {
			setLastError('无法写入 ' . self::CRON_FILE);
			return false;
		}

		/* 独占创建（xb）+ 分块写满并校验 flush/close：既封住 is_link 检查与写入
		 * 之间的软链替换窗口，也避免磁盘满时残缺 cron 行在 rename 后发布。 */
		$written = 0;
		$fp = @fopen($tmp, 'xb');
		$ok = false;

		if ($fp) {
			$len = strlen($msg);

			while ($written < $len) {
				$n = @fwrite($fp, substr($msg, $written));

				if ($n === false || $n === 0) {
					break;
				}

				$written += $n;
			}

			$flushed = @fflush($fp);
			$closed = @fclose($fp);
			$ok = ($flushed && $closed);
		}

		if (!$ok || $written !== strlen($msg)) {
			@unlink($tmp);
			setLastError('无法写入 ' . self::CRON_FILE);
			return false;
		}

		@chmod($tmp, 0644);

		if (!@rename($tmp, self::CRON_FILE)) {
			@unlink($tmp);
			setLastError('无法更新 ' . self::CRON_FILE);
			return false;
		}

		return true;
	}

	/**
	 * cron.d 文件当前是否存在（管理页展示用）
	 */
	public function cronInstalled()
	{
		return is_file(self::CRON_FILE);
	}

	/**
	 * 获取本轮探测的互斥锁；任何一步失败都返回 false（失败关闭）
	 *
	 * 锁目录必须由 root 拥有且非世界可写，否则本地用户可预置文件/符号链接
	 * 并长期持有 flock，使探测被永久跳过。锁文件创建后收紧为 0600。
	 *
	 * @return resource|false
	 */
	private function acquireRunLock()
	{
		$dir = dirname(self::LOCK_FILE);

		if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
			return false;
		}

		/* 锁目录属性校验：日志目录不能是符号链接、不能被其它用户写入，
		 * 且必须属于当前运行用户（cron 下为 root）。此前注释承诺了该校验
		 * 但代码未落地——本地用户可预置同名软链/长期持有 flock 让探测永久跳过。 */
		clearstatcache(true, $dir);
		$dst = @stat($dir);

		if (!is_array($dst) || @is_link($dir)) {
			return false;
		}

		if (($dst['mode'] & 0002) !== 0) {
			return false;
		}

		if (function_exists('posix_geteuid') && intval($dst['uid']) !== intval(posix_geteuid())) {
			return false;
		}

		clearstatcache(true, self::LOCK_FILE);

		if (@is_link(self::LOCK_FILE)) {
			return false;
		}

		$fp = @fopen(self::LOCK_FILE, 'c');

		if ($fp === false) {
			return false;
		}

		/* 硬链接/多重链接的锁文件可能指向别处，拒绝复用。 */
		$fst = @fstat($fp);

		if (!is_array($fst) || intval($fst['nlink']) !== 1) {
			fclose($fp);
			return false;
		}

		@chmod(self::LOCK_FILE, 0600);

		if (!flock($fp, LOCK_EX | LOCK_NB)) {
			fclose($fp);
			return false;
		}

		return $fp;
	}

	/**
	 * 一轮完整探测（cron 与「立即全部探测」共用）。
	 * 单目标异常绝不影响其余目标；返回汇总数组。
	 *
	 * @return array|string
	 */
	public function run()
	{
		/* 防重入：上一轮还在超时等待时本轮直接跳过（1 分钟粒度必备）。
		 * 锁文件放在 root 拥有的日志目录（不能是 /tmp：世界可写目录里
		 * 本地用户可预置同名文件并长期持有 flock，让探测永久跳过），
		 * 且获取失败时失败关闭——原实现 fopen 失败仍继续执行，等于并发探测。 */
		$lock = $this->acquireRunLock();

		if ($lock === false) {
			return 'skipped: lock unavailable or previous run still in progress';
		}

		try {
			if (!$this->enabled()) {
				return 'disabled';
			}

			$targets = daocall('healthnode', 'listEnabled', array());

			if (!is_array($targets) || empty($targets)) {
				return 'no target';
			}

			$sum = array('checked' => 0, 'down' => 0, 'up' => 0, 'events' => 0, 'errors' => 0);

			foreach ($targets as $t) {
				if (!is_array($t) || !isset($t['name']) || $t['name'] === '') {
					continue;
				}

				++$sum['checked'];
				$result = null;

				try {
					$result = $this->checkTarget($t);
				}
				catch (Throwable $e) {
					$result = array('ok' => false, 'latency' => 0, 'reason' => 'exception: ' . $e->getMessage());
					++$sum['errors'];
				}

				try {
					$flipped = $this->applyResult($t, $result);
				}
				catch (Throwable $e) {
					$flipped = false;
					++$sum['errors'];
				}

				if ($result['ok']) {
					++$sum['up'];
				}
				else {
					++$sum['down'];
				}

				if ($flipped) {
					++$sum['events'];
				}
			}

			// 事件表规模控制：抽样裁剪，与 audit.api 同一思路
			if (mt_rand(1, 100) === 1) {
				try {
					daocall('healthnode', 'pruneEvents', array(self::MAX_EVENT_KEEP));
				}
				catch (Throwable $e) {
				}
			}

			return $sum;
		}
		finally {
			/* 统一在 finally 释放：提前返回、循环异常或后续新增分支都不会漏放锁。 */
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	/**
	 * 探测单个目标（不改状态）。
	 * 返回 array('ok'=>bool, 'latency'=>int ms, 'reason'=>string, 'detail'=>string)
	 *
	 * @param array $t health_node 行
	 * @return array
	 */
	public function checkTarget($t)
	{
		$type = isset($t['type']) ? strtolower(trim(strval($t['type']))) : 'tcp';

		if (!in_array($type, self::TYPES)) {
			$type = 'tcp';
		}

		$timeout = intval(isset($t['timeout']) ? $t['timeout'] : self::DEFAULT_TIMEOUT);

		if ($timeout < 1) {
			$timeout = self::DEFAULT_TIMEOUT;
		}

		if ($timeout > self::MAX_TIMEOUT) {
			$timeout = self::MAX_TIMEOUT;
		}

		if ($type === 'http') {
			return $this->probeHttp($t, $timeout);
		}

		if ($type === 'ping') {
			return $this->probePing($t, $timeout);
		}

		return $this->probeTcp($t, $timeout);
	}

	/**
	 * 按探测结果推进状态机：判抖计数、翻转时写 health_event + 摘除/回补联动 + 通知。
	 *
	 * @param array $t     health_node 行（检查前读到的快照）
	 * @param array $result checkTarget 的返回
	 * @return bool 本次是否发生状态翻转（即新写了一条事件）
	 */
	public function applyResult($t, $result)
	{
		$now = time();
		$ok = !empty($result['ok']);
		$latency = intval(isset($result['latency']) ? $result['latency'] : 0);
		$reason = isset($result['reason']) ? strval($result['reason']) : '';
		$status = intval(isset($t['status']) ? $t['status'] : 1);
		$errcount = intval(isset($t['errcount']) ? $t['errcount'] : 0);
		$cycle = intval(isset($t['cycle']) ? $t['cycle'] : self::DEFAULT_CYCLE);

		if ($cycle < 1) {
			$cycle = 1;
		}

		if ($cycle > self::MAX_CYCLE) {
			$cycle = self::MAX_CYCLE;
		}

		$save = array(
			'lastcheck' => $now,
			'latency' => $latency,
		);
		$flipped = false;

		if ($ok) {
			if ($status === 0) {
				// 目前 down：连续成功计数到阈值才回补，单次成功不翻转
				if ($errcount + 1 >= $cycle) {
					$status = 1;
					$errcount = 0;
					$flipped = true;
					$save['status'] = 1;
					$save['errcount'] = 0;
					$save['lastswitch'] = $now;
					$save['lasterr'] = '';
				}
				else {
					++$errcount;
					$save['errcount'] = $errcount;
				}
			}
			else {
				// up 且探测成功：清零反向计数即可
				if ($errcount > 0) {
					$save['errcount'] = 0;
				}

				$save['lasterr'] = '';
			}
		}
		else {
			$save['lasterr'] = $reason;

			if ($status === 1) {
				// 目前 up：连续失败到阈值才摘除，单次失败不翻转
				if ($errcount + 1 >= $cycle) {
					$status = 0;
					$errcount = 0;
					$flipped = true;
					$save['status'] = 0;
					$save['errcount'] = 0;
					$save['lastswitch'] = $now;
				}
				else {
					++$errcount;
					$save['errcount'] = $errcount;
				}
			}
			else {
				if ($errcount > 0) {
					$save['errcount'] = 0;
				}
			}
		}

		/* 状态必须先成功落库再写事件/发通知：save() 失败（库锁/磁盘满/表不可写）
		 * 时若仍按“已翻转”处理，下一轮读到的还是旧 errcount，同样的翻转会
		 * 每分钟重复一次，事件表与通知渠道被持续刷屏。 */
		if (daocall('healthnode', 'save', array($t['name'], $save)) === false) {
			return false;
		}

		if ($flipped) {
			$ejected = 0;

			// 状态机联动：down 尝试摘除，up 尝试回补。失败只影响 ejected 标记，绝不回滚事件。
			if ($status === 0) {
				$ejected = $this->eject($t);
			}
			else {
				$ejected = $this->restore($t) ? 2 : 0;
			}

			$event = array(
				'node' => $t['name'],
				'action' => $status === 0 ? 'down' : 'up',
				'reason' => $reason,
				'detail' => $this->describeTarget($t) . ' latency=' . $latency . 'ms',
				'ejected' => $ejected,
				'ts' => $now,
			);
			daocall('healthnode', 'addEvent', array($event));
			$this->notify($t, $status, $reason, $ejected);
		}

		return $flipped;
	}

	/**
	 * 摘除：把故障目标移出上游池。
	 *  - 关联了辅节点（node 列）时先尽力通知该节点清掉自己的 CDN（节点若真死会失败，无妨）；
	 *  - 若 setting.healthprobe_auto_del=1，再把该辅节点从 manynode 表移除——此后
	 *    cdnPrimary 的全量同步不会再推向它，这就是本架构下「移出上游池」的实际开关。
	 *    默认 0（不删数据），回补靠面板手动重新同步，避免自动删除造成配置丢失。
	 *
	 * @return int 0=未摘除 1=del_node 成功 3=已从 manynode 移除
	 */
	private function eject($t)
	{
		$nodename = isset($t['node']) ? trim(strval($t['node'])) : '';

		if ($nodename === '') {
			return 0;
		}

		$node = daocall('manynode', 'get', array($nodename));

		if (!$node) {
			return 0;
		}

		$ejected = 0;

		try {
			if (apicall('cdn', 'del_node', array($node))) {
				$ejected = 1;
			}
		}
		catch (Throwable $e) {
		}

		$auto = daocall('setting', 'get', array('healthprobe_auto_del'));

		if (intval($auto) === 1) {
			try {
				if (daocall('manynode', 'del', array($nodename))) {
					$ejected = 3;
				}
			}
			catch (Throwable $e) {
			}
		}

		return $ejected;
	}

	/**
	 * 回补：节点恢复后把全量 CDN 重新推给它（节点仍在 manynode 表时）。
	 *
	 * @return bool
	 */
	private function restore($t)
	{
		$nodename = isset($t['node']) ? trim(strval($t['node'])) : '';

		if ($nodename === '') {
			return false;
		}

		$node = daocall('manynode', 'get', array($nodename));

		if (!$node) {
			return false;
		}

		try {
			return (bool) apicall('cdnPrimary', 'sync_node', array($nodename));
		}
		catch (Throwable $e) {
			return false;
		}
	}

	/**
	 * 翻转通知。notify.api 属 notification-channels 单元；不存在或发送失败
	 * 一律静默（事件已经先落库，通知只是旁路）。
	 */
	private function notify($t, $status, $reason, $ejected)
	{
		$v = daocall('setting', 'get', array('healthprobe_notify'));

		if ($v !== null && $v !== '' && intval($v) === 0) {
			return;
		}

		try {
			load_api('notify');

			if (!class_exists('NotifyApi')) {
				return;
			}

			$name = strval($t['name']);
			$desc = $this->describeTarget($t);

			if ($status === 0) {
				$title = ep_brand() . ' 健康探测：节点摘除 ' . $name;
				$text = '探测目标 ' . $name . '（' . $desc . '）连续失败，判定 down。原因：' . $reason . ($ejected > 0 ? '；已执行摘除联动(ejected=' . $ejected . ')' : '；未执行摘除联动。');
			}
			else {
				$title = ep_brand() . ' 健康探测：节点恢复 ' . $name;
				$text = '探测目标 ' . $name . '（' . $desc . '）恢复，判定 up。' . ($ejected === 2 ? '已尝试重新同步回补。' : '');
			}

			apicall('notify', 'send', array($title, $text));
		}
		catch (Throwable $e) {
		}
	}

	/* ---------- 三种探测实现 ---------- */

	private function probeTcp($t, $timeout)
	{
		$host = $this->targetHost($t);
		$port = $this->targetPort($t);

		if ($host === '') {
			return array('ok' => false, 'latency' => 0, 'reason' => 'empty host');
		}

		if ($host[0] === '-' || !preg_match('/^[A-Za-z0-9_.\-:]+$/', $host)) {
			return array('ok' => false, 'latency' => 0, 'reason' => 'invalid host');
		}

		/* 拒绝云元数据端点（169.254.169.254 / fd00:ec2::254）：探针配置可由
		 * 低权限入口写入，不应成为读取云主机凭据的 TCP 探测通道。 */
		$bare_host = strtolower(trim($host, '[]'));

		if ($bare_host === '169.254.169.254' || $bare_host === 'fd00:ec2::254') {
			return array('ok' => false, 'latency' => 0, 'reason' => 'metadata host not allowed');
		}

		$err_no = 0;
		$err_str = '';
		$start = microtime(true);
		$fp = @fsockopen($this->bracketedHost($host), $port, $err_no, $err_str, $timeout);
		$ms = intval((microtime(true) - $start) * 1000);

		if (!$fp) {
			return array('ok' => false, 'latency' => $ms, 'reason' => 'tcp connect failed: [' . $err_no . '] ' . ($err_str !== '' ? $err_str : 'timeout/unreachable'));
		}

		@fclose($fp);
		return array('ok' => true, 'latency' => $ms, 'reason' => 'tcp ok');
	}

	/**
	 * 把 30x 的 Location 解析为绝对 URL（只允许 http/https）。
	 *
	 * @param string $base
	 * @param string $location
	 * @return string|false
	 */
	private function resolveRedirect($base, $location)
	{
		$location = trim($location);

		if ($location === '' || preg_match('/[\x00-\x20\x7F]/', $location)) {
			return false;
		}

		if (substr($location, 0, 2) === '//') {
			$scheme = strtolower((string) parse_url($base, PHP_URL_SCHEME));
			$location = ($scheme === 'https' ? 'https:' : 'http:') . $location;
		}
		else if (substr($location, 0, 1) === '/') {
			$u = parse_url($base);

			if (!is_array($u)) {
				return false;
			}

			$location = (isset($u['scheme']) ? $u['scheme'] : 'http') . '://' . (isset($u['host']) ? $u['host'] : '')
				. (isset($u['port']) ? ':' . $u['port'] : '') . $location;
		}
		else if (!preg_match('#^[a-z][a-z0-9+.\-]*://#i', $location)) {
			$path = strtok($base, '?#');
			$location = preg_replace('#/[^/]*$#', '/', $path) . $location;
		}

		if (!preg_match('#^https?://#i', $location)) {
			return false;
		}

		return $location;
	}

	private function probeHttp($t, $timeout)
	{
		$url = isset($t['url']) ? trim(strval($t['url'])) : '';

		if ($url === '') {
			$host = $this->targetHost($t);
			$port = $this->targetPort($t);

			if ($host === '') {
				return array('ok' => false, 'latency' => 0, 'reason' => 'empty url/host');
			}

			if ($host[0] === '-' || !preg_match('/^[A-Za-z0-9_.\-:]+$/', $host)) {
				return array('ok' => false, 'latency' => 0, 'reason' => 'invalid host');
			}

			$scheme = ($port === 443) ? 'https' : 'http';
			$url = $scheme . '://' . $this->bracketedHost($host) . ':' . $port . '/';
		}

		/* 执行边界校验：历史数据/直接改库可能绕过 normalize()，必须在 curl/fopen
		 * 前拒绝空白与控制字符，并确保最终 URL 只有 http/https 且带主机。 */
		if ($url === '' || strlen($url) > 512 || preg_match('/[\x00-\x20\x7F]/', $url)) {
			return array('ok' => false, 'latency' => 0, 'reason' => 'invalid url');
		}

		if (preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*://#', $url) && !preg_match('#^https?://#i', $url)) {
			return array('ok' => false, 'latency' => 0, 'reason' => 'invalid url');
		}

		if (!preg_match('#^https?://#i', $url)) {
			$url = 'http://' . $url;
		}

		if (strlen($url) > 512) {
			return array('ok' => false, 'latency' => 0, 'reason' => 'url too long');
		}

		if (!preg_match('#^https?://[^/?\#\s]+#i', $url)) {
			return array('ok' => false, 'latency' => 0, 'reason' => 'invalid url');
		}

		/* 执行边界主机强校验（与 notify::checkUrl 同口径）：历史数据/直接改库可绕过
		 * normalize，拒绝 `-` 开头主机、畸形标签、非 IPv6 方括号字面量；私有网段
		 * 仍允许（探测常见于内网/回环服务）。 */
		$hp_url_host = parse_url($url, PHP_URL_HOST);

		if (!is_string($hp_url_host) || $hp_url_host === '') {
			return array('ok' => false, 'latency' => 0, 'reason' => 'invalid url');
		}

		if (substr($hp_url_host, 0, 1) === '[' || substr($hp_url_host, -1) === ']') {
			$hp_bare = trim($hp_url_host, '[]');

			if (!preg_match('/^[0-9A-Fa-f:.]+$/', $hp_bare)
				|| filter_var($hp_bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
				return array('ok' => false, 'latency' => 0, 'reason' => 'invalid url');
			}
		}
		else if (filter_var($hp_url_host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
			if (strlen($hp_url_host) > 253
				|| !preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $hp_url_host)) {
				return array('ok' => false, 'latency' => 0, 'reason' => 'invalid url');
			}
		}

		$expect = isset($t['expect']) ? trim(strval($t['expect'])) : '';
		$start = microtime(true);
		$code = 0;
		$body = '';
		$err = '';

		/* 逐跳上限 3：与旧 CURLOPT_MAXREDIRS 语义一致；每跳重新校验目标，
		 * 元数据地址/跨主机/非 HTTP(S) 立即失败（被探测站被劫持时不能用 30x
		 * 把探针引向云元数据或其它内网服务）。 */
		$max_hops = 3;

		for ($hop = 0; $hop <= $max_hops; ++$hop) {
			$code = 0;
			$body = '';
			$err = '';
			$location = '';

			if (function_exists('curl_init')) {
				$ch = curl_init();
				curl_setopt($ch, CURLOPT_URL, $url);
				/* 用 WRITEFUNCTION 截断响应体：被探测站返回超大页面时不再整包
				 * 读入内存（探针每分钟并发运行，放大后会挤压 FPM 内存）；
				 * 只保留前 1MiB 供 expect 匹配，HTTP 状态码照常判定。 */
				$body_cap = 1048576;
				curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
				curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use (&$body, $body_cap) {
					$len = strlen($chunk);

					if (strlen($body) < $body_cap) {
						$body .= substr($chunk, 0, $body_cap - strlen($body));
					}

					return $len;
				});
				curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$location) {
					if (stripos($line, 'location:') === 0) {
						$location = trim(substr($line, 9));
					}

					return strlen($line);
				});
				curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
				curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
				/* 不自动跟随 30x：被探测站（或被劫持的响应）可把探针 30x 到
				 * 169.254.169.254 等云元数据地址，自动跟随会绕过入参校验形成
				 * SSRF。改由 probeHttp 手动逐跳；旧 libcurl 仍保留协议限制兜底。 */
				if (defined('CURLOPT_PROTOCOLS')
					&& defined('CURLPROTO_HTTP')
					&& defined('CURLPROTO_HTTPS')) {
					curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
					if (defined('CURLOPT_REDIR_PROTOCOLS')) {
						curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
					}
				}
				curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeout);
				curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
				/* 探测结论决定「线上站点是否健康」，必须校验证书与主机名：
				 * 关闭校验时，任何能插入流量的位置（DNS 污染、代理劫持、
				 * 错误的回源）都能用自签证书冒充目标并返回 200，把宕机
				 * 报成健康。目标证书本身有问题时按探测失败处理，由管理员
				 * 修复证书，不提供降级开关。 */
				curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
				curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
				curl_setopt($ch, CURLOPT_USERAGENT, 'NextPanel-HealthProbe/1.0');
				$exec_ok = curl_exec($ch);

				if ($exec_ok === false) {
					$body = false;
					$err = curl_error($ch);
				}

				$code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
				/* 不显式调用 curl_close()：PHP 8.5 已弃用；句柄随作用域自动释放。 */
			}
			else {
				$ctx = stream_context_create(array(
					'http' => array(
						'method' => 'GET',
						'timeout' => $timeout,
						/* 流封装无协议白名单且被探测站不可控：不跟随 30x，避免被探测
						 * 端点把探针引向内网/回环地址（SSRF 跳转绕过）；目标 URL 已在
						 * 上方边界强校验为 http(s)。保留 max_redirects 字面约束。 */
						'follow_location' => 0,
						'max_redirects' => 3,
						'user_agent' => 'NextPanel-HealthProbe/1.0',
						'ignore_errors' => true,
					),
					'ssl' => array(
						// 与 curl 分支保持同一策略：不校验证书就等于允许冒充。
						'verify_peer' => true,
						'verify_peer_name' => true,
					),
				));
				$fp = @fopen($url, 'rb', false, $ctx);

				if ($fp === false) {
					$body = false;
					$err = 'request failed';
				}
				else {
					$meta = stream_get_meta_data($fp);
					// 与 curl 分支同口径：响应体最多读取 1MiB，防止超大响应打爆内存。
					$body = stream_get_contents($fp, 1048576);
					fclose($fp);

					// 响应头从 stream 元数据读取：PHP 8.5 已弃用预定义局部变量
					// $http_response_header，继续使用每次加载本文件都会产生 Deprecated。
					if (isset($meta['wrapper_data']) && is_array($meta['wrapper_data'])) {
						foreach ($meta['wrapper_data'] as $h) {
							if (is_string($h) && preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
								$code = intval($m[1]);
							}
							if (is_string($h) && stripos($h, 'location:') === 0) {
								$location = trim(substr($h, 9));
							}
						}
					}
				}
			}

			if ($err !== '' || $location === ''
				|| !in_array($code, array(301, 302, 303, 307, 308), true)) {
				break;
			}

			if ($hop >= $max_hops) {
				$err = 'too many redirects';
				break;
			}

			$next = $this->resolveRedirect($url, $location);

			if ($next === false) {
				$err = 'invalid redirect target';
				break;
			}

			$next_host = strtolower((string) parse_url($next, PHP_URL_HOST));
			$cur_host = strtolower((string) parse_url($url, PHP_URL_HOST));
			$next_scheme = strtolower((string) parse_url($next, PHP_URL_SCHEME));

			/* 跨主机/跨端口跳转会让被探测站把探针引到任意内网服务
			 * （如 127.0.0.1 管理端口），只允许同源跳转。 */
			if ($next_host === '' || $next_host !== $cur_host
				|| (string) parse_url($next, PHP_URL_PORT) !== (string) parse_url($url, PHP_URL_PORT)
				|| !in_array($next_scheme, array('http', 'https'), true)) {
				$err = 'redirect to another host not allowed';
				break;
			}

			$meta_host = trim($next_host, '[]');

			if ($meta_host === '169.254.169.254' || strtolower($meta_host) === 'fd00:ec2::254') {
				$err = 'redirect to metadata address not allowed';
				break;
			}

			if (strlen($next) > 512 || preg_match('/[\x00-\x20\x7F]/', $next)) {
				$err = 'invalid redirect target';
				break;
			}

			$url = $next;
		}

		$ms = intval((microtime(true) - $start) * 1000);

		if ($err !== '') {
			return array('ok' => false, 'latency' => $ms, 'reason' => 'http failed: ' . $err);
		}

		if ($code < 200 || $code >= 400) {
			return array('ok' => false, 'latency' => $ms, 'reason' => 'http code=' . $code);
		}

		if ($expect !== '' && (stripos($body, $expect) === false)) {
			return array('ok' => false, 'latency' => $ms, 'reason' => 'body missing expect "' . $expect . '"');
		}

		return array('ok' => true, 'latency' => $ms, 'reason' => 'http code=' . $code);
	}

	private function probePing($t, $timeout)
	{
		$host = $this->targetHost($t);

		if ($host === '') {
			return array('ok' => false, 'latency' => 0, 'reason' => 'empty host');
		}

		/* 拒绝以 '-' 开头的 host（即使 escapeshellarg 包成单参数，ping 的 getopt
		 * 仍会把 '-' 开头参数当选项解析，如 -f 泛洪/改变行为），其余字符集仍
		 * 仅放行字母/数字/._-:，非法字符一律从字符边界挡掉。 */
		if ($host[0] === '-' || !preg_match('/^[A-Za-z0-9_.:\-]+$/', $host)) {
			return array('ok' => false, 'latency' => 0, 'reason' => 'invalid host chars');
		}

		if (!function_exists('exec')) {
			return array('ok' => false, 'latency' => 0, 'reason' => 'exec disabled, ping not available');
		}

		$cmd = 'ping -n -c 1 -W ' . intval($timeout) . ' ' . escapeshellarg($host) . ' >/dev/null 2>&1';

		/* DNS 解析卡顿或 ping 异常时，仅靠 -W 不保证 exec 及时返回；
		 * 用 OS 级 timeout 兜底，避免探测 cron 长期占锁。 */
		if (function_exists('ep_cmd_timeout')) {
			$cmd = ep_cmd_timeout($cmd, intval($timeout) + 2, 'EP_PROBE_TIMEOUT');
		}

		$start = microtime(true);
		$status = -1;
		@exec($cmd, $out, $status);
		$ms = intval((microtime(true) - $start) * 1000);

		if ($status === 0) {
			return array('ok' => true, 'latency' => $ms, 'reason' => 'ping ok');
		}

		return array('ok' => false, 'latency' => $ms, 'reason' => 'ping failed status=' . $status);
	}

	/* ---------- 校验与工具（add 表单与 cron 共用口径） ---------- */

	/**
	 * 校验/归一化一条 health_node 记录。返回归一化后的行；非法返回 false
	 * 并 setLastError。$old 传入既有时用于保留状态字段。
	 */
	public function normalize($row, $old = null)
	{
		$out = array();
		$name = isset($row['name']) ? trim(strval($row['name'])) : '';

		if (!preg_match('/^[0-9a-zA-Z_.\-]{2,64}$/', $name)) {
			setLastError('探测名称限 2-64 位字母/数字/._-');
			return false;
		}

		$out['name'] = $name;

		$type = isset($row['type']) ? strtolower(trim(strval($row['type']))) : 'tcp';

		if (!in_array($type, self::TYPES)) {
			setLastError('探测类型仅支持 tcp/http/ping');
			return false;
		}

		$out['type'] = $type;

		$host = isset($row['host']) ? trim(strval($row['host'])) : '';

		if ($type !== 'http' && $host === '') {
			setLastError('tcp/ping 探测必须填写主机');
			return false;
		}

		if ($host !== '' && ($host[0] === '-' || !preg_match('/^[A-Za-z0-9_.\-:]+$/', $host))) {
			setLastError('主机地址字符非法');
			return false;
		}

		if (strlen($host) > 255) {
			setLastError('主机地址过长');
			return false;
		}

		$out['host'] = $host;

		$port = intval(isset($row['port']) ? $row['port'] : 80);

		if ($port < 1 || $port > 65535) {
			$port = 80;
		}

		$out['port'] = $port;

		$url = isset($row['url']) ? trim(strval($row['url'])) : '';

		if (strlen($url) > 512) {
			setLastError('url 过长（>512）');
			return false;
		}

		if ($type === 'http' && $url === '' && $host === '') {
			setLastError('http 探测需填写 url 或主机');
			return false;
		}

		if ($type === 'http' && $url !== '') {
			if (preg_match('/[\x00-\x20\x7F]/', $url)) {
				setLastError('url 不能包含空白或控制字符');
				return false;
			}

			if (preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*://#', $url) && !preg_match('#^https?://#i', $url)) {
				setLastError('url 仅支持 http/https 协议');
				return false;
			}

			$check_url = preg_match('#^https?://#i', $url) ? $url : 'http://' . $url;

			if (!preg_match('#^https?://[^/?\#\s]+#i', $check_url)) {
				setLastError('url 格式非法（仅支持 http/https 且需包含主机）');
				return false;
			}

			/* 入库边界同样强校验主机（与 probeHttp 执行边界一致）：拒绝 '-'
			 * 开头主机、畸形域名标签、非 IPv6 方括号字面量，避免入库后被
			 * 探针直接使用。私有网段仍允许（内网/回环健康检查是常见用法）。 */
			$check_host = parse_url($check_url, PHP_URL_HOST);

			if (!is_string($check_host) || $check_host === '') {
				setLastError('url 主机非法');
				return false;
			}

			if (substr($check_host, 0, 1) === '[' || substr($check_host, -1) === ']') {
				$check_bare = trim($check_host, '[]');

				if (!preg_match('/^[0-9A-Fa-f:.]+$/', $check_bare)
					|| filter_var($check_bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
					setLastError('url 主机非法');
					return false;
				}
			}
			else if (filter_var($check_host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
				if (strlen($check_host) > 253
					|| !preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)*[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $check_host)) {
					setLastError('url 主机非法');
					return false;
				}
			}
		}

		$out['url'] = $url;

		$expect = isset($row['expect']) ? trim(strval($row['expect'])) : '';

		if (strlen($expect) > 128) {
			$expect = substr($expect, 0, 128);
		}

		$out['expect'] = $expect;

		$node = isset($row['node']) ? trim(strval($row['node'])) : '';

		if ($node !== '' && !preg_match('/^[0-9a-z]{2,15}$/', $node)) {
			setLastError('关联节点名称非法');
			return false;
		}

		$out['node'] = $node;

		$cycle = intval(isset($row['cycle']) ? $row['cycle'] : self::DEFAULT_CYCLE);
		$out['cycle'] = max(1, min(self::MAX_CYCLE, $cycle));

		$timeout = intval(isset($row['timeout']) ? $row['timeout'] : self::DEFAULT_TIMEOUT);
		$out['timeout'] = max(1, min(self::MAX_TIMEOUT, $timeout));

		$out['enabled'] = (isset($row['enabled']) && intval($row['enabled']) === 0) ? 0 : 1;

		// 状态字段：新建默认 up/0；编辑保留原值（编辑目标不该洗掉判抖历史）
		if (is_array($old)) {
			$out['status'] = intval(isset($old['status']) ? $old['status'] : 1);
			$out['errcount'] = intval(isset($old['errcount']) ? $old['errcount'] : 0);
			$out['latency'] = intval(isset($old['latency']) ? $old['latency'] : 0);
			$out['lasterr'] = isset($old['lasterr']) ? strval($old['lasterr']) : '';
			$out['lastcheck'] = intval(isset($old['lastcheck']) ? $old['lastcheck'] : 0);
			$out['lastswitch'] = intval(isset($old['lastswitch']) ? $old['lastswitch'] : 0);
		}
		else {
			$out['status'] = 1;
			$out['errcount'] = 0;
			$out['latency'] = 0;
			$out['lasterr'] = '';
			$out['lastcheck'] = 0;
			$out['lastswitch'] = 0;
		}

		return $out;
	}

	/**
	 * 保存一条探测目标（面板 addFrom 表单入口共用）
	 */
	public function saveTarget($row)
	{
		$old = null;
		$name = isset($row['name']) ? trim(strval($row['name'])) : '';

		if ($name !== '') {
			$found = daocall('healthnode', 'get', array($name));

			if (is_array($found) && isset($found['name'])) {
				$old = $found;
			}
		}

		$data = $this->normalize($row, $old);

		if ($data === false) {
			return false;
		}

		if (!daocall('healthnode', 'add', array($data))) {
			setLastError('保存探测目标失败（health_node 表不可写？）');
			return false;
		}

		return true;
	}

	private function targetHost($t)
	{
		return isset($t['host']) ? trim(strval($t['host'])) : '';
	}

	/**
	 * IPv6 字面量在 fsockopen / URL 中必须加方括号：`fsockopen('::1', ...)`
	 * 会走 getaddrinfo 失败（errno=0, "Name or service not known"），
	 * `http://::1:80/` 也不是合法 URL。IPv4 / 域名原样返回。
	 *
	 * @param mixed $host
	 * @return string
	 */
	private function bracketedHost($host)
	{
		$host = is_scalar($host) ? trim(strval($host)) : '';

		if ($host === '' || $host[0] === '[') {
			return $host;
		}

		if (strpos($host, ':') !== false && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			return '[' . $host . ']';
		}

		return $host;
	}

	private function targetPort($t)
	{
		$port = intval(isset($t['port']) ? $t['port'] : 80);

		if ($port < 1 || $port > 65535) {
			$port = 80;
		}

		return $port;
	}

	private function describeTarget($t)
	{
		$bits = array();
		$bits[] = isset($t['type']) ? strval($t['type']) : 'tcp';

		if (isset($t['url']) && $t['url'] !== '') {
			$bits[] = strval($t['url']);
		}
		else if (isset($t['host']) && $t['host'] !== '') {
			$bits[] = strval($t['host']) . ':' . $this->targetPort($t);
		}

		return implode(' ', $bits);
	}

	private function phpBin()
	{
		foreach (array('/usr/bin/php74', '/usr/bin/php') as $cand) {
			if (is_executable($cand)) {
				return $cand;
			}
		}

		return null;
	}
}

?>
