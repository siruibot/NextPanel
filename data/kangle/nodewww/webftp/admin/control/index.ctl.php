<?php
needRole('admin');
class IndexControl extends Control
{
	public function __construct()
	{
		parent::__construct();
	}

	public function __destruct()
	{
		parent::__destruct();
	}

	public function index()
	{
		$this->main();
	}

	public function foot()
	{
		$this->assign('NEXPANEL_VERSION', NEXPANEL_VERSION);
		return $this->display('common/foot.html');
	}

	public function top()
	{
		return $this->display('top.html');
	}

	public function controltop()
	{
		$this->display('controltop.html');
	}

	public function left()
	{
		$php_ini = urlencode($GLOBALS['safe_dir'] . '../ext/tpl_php74/php-templete.ini');

		/* 管理面板入口带 pma_admin=1，强制 phpMyAdmin 走自带登录页（详见 index.php 注释）。
		   仅当组件实体存在时才给入口：cdn 模式未装 phpMyAdmin，留下 :3313 死链无意义。 */
		$dbadmin_url = '';

		if (ep_phpmyadmin_available()) {
			// 下面固定拼 :3313/:4413，Host 若自带面板端口（host:3312）会拼出
			// 非法地址，故先剥离端口。
			$request_host = ep_request_hostname();

			if ($request_host === '') {
				$request_host = 'localhost';
			}

			$dbadmin_url = 'http://' . $request_host . ':3313/?pma_admin=1';
			if(is_https()) $dbadmin_url = 'https://' . $request_host . ':4413/?pma_admin=1';
		}

		$this->_tpl->assign('dbadmin_url', $dbadmin_url);

		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			$os = 'win';
		}
		else {
			$os = 'lin';
		}

		$this->assign('node', $GLOBALS['node_cfg']['localhost']);
		$this->assign('os', $os);
		$this->assign('php_ini', $php_ini);
		$this->display('left.html');
	}

	public function controlleft()
	{
		$this->display('controlleft.html');
	}

	public function rebootSystem()
	{
		$this->require_post();
		// 重启主机可能长时间无响应，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		apicall('utils', 'reboot_system', array());
	}

	public function getSysInfo()
	{
		// 只读会话的高频 AJAX：先释放文件会话锁，避免阻塞同浏览器其它请求。
		ep_session_release_lock();
		load_lib('pub:sysinfo');
		$sysinfo = sys_info();

		/* sys_info() 在 /proc 不可读或未知平台会返回 false，直接写 ['os']
		 * 在 PHP 8 触发「Cannot use a scalar value as an array」致命错误。 */
		if (!is_array($sysinfo)) {
			$sysinfo = array();
		}

		$sysinfo['os'] = is_win() ? 'windows' : 'linux';
		exit(json_encode($sysinfo));
	}

	public function checkBind()
	{
		// 绑定状态探测可能等待 BIND/WHM 返回，只读会话先释放锁。
		ep_session_release_lock();
		$json['code'] = 201;
		$bind_dir = apicall('bind', 'getBindDir', array());

		/* getBindDir 失败返回 false/空串：file_exists(false) 会触发类型告警，
		 * 直接按未安装处理给出 400。 */
		if (is_win() || !is_string($bind_dir) || $bind_dir === '' || !file_exists($bind_dir)) {
			$json['code'] = 400;
			exit(json_encode($json));
		}

		if (apicall('bind', 'checkBind', array())) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	public function main()
	{
		if (!empty($_SESSION['setup_wizard'])) {
			header('Location: ?c=nodes&a=editForm&name=localhost');
			exit();
		}

		// 数据库巡检、Kangle 信息与系统信息采集可能较慢，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		/* 低负载：首页每次刷新都跑 PRAGMA integrity_check(1) 会全量读库；
		 * 正常结果缓存 60 秒（safe_dir/.ep-cache 私有目录），多标签页/高频刷新
		 * 不再重复扫库；缓存缺失/损坏/过期时立即重新巡检。 */
		$db_health = '';
		$cache_dir = isset($GLOBALS['safe_dir']) ? rtrim($GLOBALS['safe_dir'], '/\\') . '/.ep-cache' : '';
		$cache_file = $cache_dir !== '' ? $cache_dir . '/db_integrity.cache' : '';
		$now = time();

		if ($cache_file !== '' && is_file($cache_file)) {
			$mtime = @filemtime($cache_file);

			if ($mtime !== false && $mtime >= $now - 60) {
				$cached = @file_get_contents($cache_file);

				if (is_string($cached) && $cached !== '') {
					$db_health = $cached;
				}
			}
		}

		if ($db_health === '') {
			$dbisok = daocall('vhost', 'isok', null);
			// 数据库巡检失败返回 false，直接取 ['integrity_check'] 在 PHP 8 告警。
			$db_health = (is_array($dbisok) && isset($dbisok['integrity_check'])) ? strval($dbisok['integrity_check']) : '';

			if ($cache_file !== '' && $db_health !== '') {
				if (is_dir($cache_dir) || @mkdir($cache_dir, 0700, true) || is_dir($cache_dir)) {
					if (function_exists('ep_write_file_atomic')) {
						@ep_write_file_atomic($cache_file, $db_health, 0600);
					}
				}
			}
		}

		$this->assign('dbisok', $db_health);
		/* 低负载：首页每次刷新都调用 core.whm info（本机 HTTP 往返）；版本/类型
		 * 极少变化，按 60 秒文件缓存复用（与 db_integrity 同目录），多标签页/高频
		 * 刷新不再重复请求 WHM；缓存缺失/损坏/过期时回退真实调用。 */
		$kangle_cache_file = $cache_dir !== '' ? $cache_dir . '/kangle_info.cache' : '';
		$kangle_version = '';
		$kangle_type = '';
		$info = null;
		$kangle_hit = false;

		if ($kangle_cache_file !== '' && is_file($kangle_cache_file)) {
			$kmtime = @filemtime($kangle_cache_file);

			if ($kmtime !== false && $kmtime >= $now - 60) {
				$kraw = @file_get_contents($kangle_cache_file);
				$kdata = is_string($kraw) ? @json_decode($kraw, true) : null;

				if (is_array($kdata) && isset($kdata['version'], $kdata['type'])
					&& is_scalar($kdata['version']) && is_scalar($kdata['type'])) {
					$kangle_version = strval($kdata['version']);
					$kangle_type = strval($kdata['type']);
					$kangle_hit = true;
				}
			}
		}

		if (!$kangle_hit) {
			$info = apicall('nodes', 'getKangleInfo', array('localhost'));

			// Kangle 控制台暂时不可达时 apicall 会返回 false；模板直接调用
			// $info->get() 会在 PHP 8 下抛「Call to a member function get() on bool」，
			// 导致整个管理首页 500，这里改为读取结果并给出空字符串兜底。
			if (is_object($info) && method_exists($info, 'get')) {
				$kv = $info->get('version');
				$kt = $info->get('type');
				$kangle_version = is_scalar($kv) ? strval($kv) : '';
				$kangle_type = is_scalar($kt) ? strval($kt) : '';

				if ($kangle_cache_file !== '' && ($kangle_version !== '' || $kangle_type !== '')) {
					$kdir = dirname($kangle_cache_file);

					if (is_dir($kdir) || @mkdir($kdir, 0700, true) || is_dir($kdir)) {
						$kpayload = json_encode(array('version' => $kangle_version, 'type' => $kangle_type));

						if (is_string($kpayload)) {
							if (function_exists('ep_write_file_atomic')) {
								@ep_write_file_atomic($kangle_cache_file, $kpayload, 0600);
							}
							else {
								@file_put_contents($kangle_cache_file, $kpayload, LOCK_EX);
							}
						}
					}
				}
			}
		}

		$this->assign('info', $info);
		$this->assign('kangle_version', $kangle_version);
		$this->assign('kangle_type', $kangle_type);
		$this->assign('NEXPANEL_VERSION', NEXPANEL_VERSION);
		$request_host = ep_request_hostname();
		$kangle_console_url = 'http://' . ($request_host === '' ? 'localhost' : $request_host) . ':3311/';
		$this->assign('kangle_console_url', $kangle_console_url);
		$this->assign('server_ip', ep_server_ip_for_display());

		load_lib('pub:sysinfo');
		$sysinfo = sys_info();
		if (!$sysinfo) {
			$sysinfo = array();
		}
		$sysinfo['os'] = is_win() ? 'windows' : 'linux';
		$this->assign('sysinfo', $sysinfo);

		$memPct = 0;
		if (!empty($sysinfo['memTotal']) && $sysinfo['memTotal'] > 0) {
			if (!empty($sysinfo['os']) && $sysinfo['os'] == 'windows') {
				$memPct = round(100 * ($sysinfo['memUsed'] / $sysinfo['memTotal']));
			}
			else {
				$memPct = round(100 * (($sysinfo['memRealUsed'] + $sysinfo['memCached']) / $sysinfo['memTotal']));
			}
		}
		$memPct = max(0, min(100, $memPct));
		$this->assign('memPct', $memPct);

		$diskPct = 0;
		if (!empty($sysinfo['diskPct'])) {
			$diskPct = round($sysinfo['diskPct']);
		}
		elseif (!empty($sysinfo['diskTotal']) && $sysinfo['diskTotal'] > 0 && isset($sysinfo['diskUsed'])) {
			$diskPct = round(100 * $sysinfo['diskUsed'] / $sysinfo['diskTotal']);
		}
		$diskPct = max(0, min(100, $diskPct));
		$this->assign('diskPct', $diskPct);

		/* 聚合页概览：站点数、CDN 节点数与同步失败数。
		 * 站点数只取 COUNT(*) 一行，避免站点多时每次打开首页传输/分配全部站点名。
		 * 全部容错为 0，避免单个 DAO 异常导致首页白屏。 */
		$vhostCount = intval(daocall('vhost', 'countVhost', array()));
		$nodeCount = 0;
		$nodeFailed = 0;
		$nodes = daocall('manynode', 'get', array(null));

		if (is_array($nodes)) {
			foreach ($nodes as $node) {
				if (!is_array($node) || empty($node['host'])) {
					continue;
				}

				$nodeCount++;

				if (isset($node['syncstatus']) && intval($node['syncstatus']) === 2) {
					$nodeFailed++;
				}
			}
		}

		$this->assign('vhost_count', $vhostCount);
		$this->assign('cdn_nodes', $nodeCount);
		$this->assign('cdn_failed', $nodeFailed);

		$this->display('main.html');
	}
}

?>