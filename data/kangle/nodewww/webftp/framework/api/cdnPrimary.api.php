<?php
/**
 * CDN 主节点同步核心。
 *
 * 本文件是「主节点 → 各辅节点」推送的唯一入口，协议字段被 slave 端、
 * certtask / http3 等模块引用，修改时只允许做**向后兼容**的加固：
 *   - 保持 sync/del/url 三段 JSON 载荷结构不变；
 *   - 保持 WhmCall('api/', 'sync') 与 nodename/c/sync/del/url 参数名不变；
 *   - 所有失败不再静默为 true，而是在返回值中聚合，便于 CLI/后台展示。
 *
 * 契约：$sync_vhost_fields 必须与 cdn.api.php、certtask.api.php 的同步口径一致。
 */
class CdnPrimaryAPI extends API
{
	private $setting;
	private $cdn_prefix = '@';
	private $t;
	private $month;
	private $day;
	private $hour;
	private $local_vhs = array();
	private $local_vhs_loaded = false;
	private $loaded_vhs_info = array();
	/** 节点主/备 IP 解析结果（按请求缓存，避免一次同步反复探测） */
	private $resolved_node_cache = array();
	private $acess_dir = '/vhs/kangle/cdn/';
	/** 单个证书/access 文件读取上限：8 MiB，防止异常大文件拖垮同步 */
	const MAX_FILE_BYTES = 8388608;
	/** 单次同步的虚拟主机/URL 上限，避免恶意请求构造超大 JSON */
	const MAX_ITEMS = 5000;
	/** 单个批次推送给辅节点的站点/删除/URL 条目上限（分片推送，降低单请求峰值） */
	const MAX_SYNC_BATCH_ITEMS = 100;
	/** 单批 JSON 载荷字节上限：留在 PHP post_max_size（常见 8M）以内 */
	const MAX_SYNC_BATCH_BYTES = 4194304;
	/** 虚拟主机名允许的最大长度 */
	const MAX_NAME_LEN = 64;
	/** 自动同步定时任务（容器重建后由 cronresync 重建） */
	const CRON_FILE = '/etc/cron.d/ep_cdn_sync';
	/** 定时任务调用的 CLI 入口（仓库固定挂载路径） */
	const CTL_SCRIPT = '/vhs/kangle/nodewww/webftp/crontab/cdn_ctl.php';
	/** 自动同步开关（setting 表；缺省视为开启，仅在有辅节点时生效） */
	const AUTO_SYNC_KEY = 'cdn_auto_sync';
	/** 自动同步周期（分钟） */
	const AUTO_SYNC_INTERVAL = 10;
	static private $sync_vhost_fields = array('name', 'doc_root', 'uid', 'status', 'subdir', 'web_quota', 'log_file', 'access', 'speed_limit', 'max_connect', 'cdn', 'sync_seq', 'ip', 'port', 'certificate', 'certificate_key', 'http2');

	public function __construct()
	{
		load_lib('pub:whm');
		load_lib('pub:flow');
		$this->setting = daocall('setting', 'getAll', array());
		$this->t = date('YmdH', time());
		$this->month = substr($this->t, 0, 6);
		$this->day = substr($this->t, 0, 8);
		$this->hour = $this->t;
		parent::__construct();
	}

	/**
	 * 后台的方式同步一个虚拟主机
	 * 注意:不要直接用此方法，此方法由vhost.api.php里面调用。
	 * 直接用notice_cdn_changed()方法。
	 * @param $name name可以用(+-开头)
	 */
	public function daemon_sync($name)
	{
		return apicall('process', 'daemon', array(
	'cdn_sync',
	array('arg1' => $name),
	$name . "\n"
		));
	}

	/**
	 * 同步任意个操作,注意，不要直接使用此方法，此方法应该由shell.api.php调用
	 * @param $names 操作列表，如果以+开头，则sync,以-开头，则删除
	 * 以~开头，表示清理url缓存
	 * @return array 汇总结果（success/nodes/ok/failed/errors/invalid）
	 */
	public function sync(array $names)
	{
		$nodes = daocall('manynode', 'get');

		if (!is_array($nodes) || count($nodes) === 0) {
			return array(
				'success' => true,
				'skipped' => true,
				'reason' => '未配置辅节点',
				'nodes' => 0,
				'ok' => 0,
				'failed' => 0,
				'errors' => array(),
				'invalid' => array(),
			);
		}

		$sync_vhost = array();
		$del_vhost = array();
		$url = array();
		$invalid = array();
		$count = 0;

		foreach ($names as $name) {
			if (!is_scalar($name)) {
				continue;
			}

			$name = trim(strval($name));

			if ($name === '') {
				continue;
			}

			if (++$count > self::MAX_ITEMS) {
				$invalid[] = '超过单次同步上限 ' . self::MAX_ITEMS;
				break;
			}

			$op = substr($name, 0, 1);

			if ($op === '-' || $op === '+') {
				$safe = $this->safe_vhost_name(substr($name, 1));

				if ($safe === false) {
					$invalid[] = $name;
					continue;
				}

				if ($op === '-') {
					$del_vhost[$safe] = $safe;
				}
				else {
					$sync_vhost[$safe] = $safe;
				}
			}
			else if ($op === '~') {
				$target = trim(substr($name, 1));

				/* 控制字符/空白与 cleanCacheUrlAllowed() 同口径拒绝：不进入
				 * 载荷，避免辅节点错误消息回传 XML 非法字符导致整份响应解析失败。 */
				if ($target === '' || strlen($target) > 2048
					|| preg_match('/[\x00-\x20\x7f]/', $target)) {
					$invalid[] = $name;
					continue;
				}

				$url[] = $target;
			}
			else {
				$safe = $this->safe_vhost_name($name);

				if ($safe === false) {
					$invalid[] = $name;
					continue;
				}

				$sync_vhost[$safe] = $safe;
			}
		}

		$sync_vhost = array_values($sync_vhost);
		$del_vhost = array_values($del_vhost);

		/* 同一批里既 sync 又 del 时以删除为准，避免 slave 先建后删产生脏主机 */
		if (count($del_vhost) > 0) {
			$sync_vhost = array_values(array_diff($sync_vhost, $del_vhost));
		}

		$lvhs = array();

		if (count($sync_vhost) > 0) {
			$lvhs = $this->load_local_vhs();
		}

		$result = array(
			'success' => true,
			'skipped' => false,
			'nodes' => 0,
			'ok' => 0,
			'failed' => 0,
			'errors' => array(),
			'invalid' => $invalid,
			'synced' => count($sync_vhost),
			'deleted' => count($del_vhost),
			'purged' => count($url),
		);

		/* 没有任何待办时不探测节点，保持原「空同步零网络请求」的行为。 */
		if (count($sync_vhost) === 0 && count($del_vhost) === 0 && count($url) === 0) {
			return $result;
		}

		foreach ($nodes as $node) {
			if (!is_array($node) || empty($node['host'])) {
				$result['failed']++;
				$result['errors'][] = '节点配置不完整（缺少 host）';
				continue;
			}

			$result['nodes']++;
			$resolved = $this->resolveNode($node);

			if ($resolved === false) {
				$result['failed']++;
				$result['errors'][] = $this->node_label($node) . ': 所有节点 IP 均不可达';
				continue;
			}

			$r = $this->sync_node_vhost($resolved, $lvhs, $sync_vhost, $del_vhost, $url);

			if (!empty($r['ok'])) {
				$result['ok']++;
			}
			else {
				$result['failed']++;
				$result['errors'][] = $this->node_label($node) . ': ' . $r['error'];
			}
		}

		$result['success'] = ($result['failed'] === 0);
		return $result;
	}

	/**
	 * 同步一个节点
	 * @return bool
	 */
	public function sync_node($node)
	{
		if (!is_array($node)) {
			$node = daocall('manynode', 'get', array($node));

			if (!$node) {
				return false;
			}
		}

		if (empty($node['host'])) {
			return false;
		}

		/* 主 IP 失败时自动尝试备用 IP（CDNBEST 节点主/辅 IP 语义）。 */
		$label = $this->node_label($node);
		$node = $this->resolveNode($node);

		if ($node === false) {
			echo 'warning: node ' . $label . " request failed!\n";
			return false;
		}

		$version = isset($node['_version']) ? intval($node['_version']) : 0;

		if ($version < 20402) {
			echo 'warning: node ' . $this->node_label($node) . " is old. please upgrade.\nnow use old function to sync\n";
			return apicall('cdn', 'sync_old_node', array($node));
		}

		$vhs = $this->get_vhost_info($node);

		if (is_array($vhs)) {
			$this->insert_flow($vhs, 'global.db');
		}

		$lvhs = $this->load_local_vhs();
		$sync_vhs = $this->getSyncVhostResult($lvhs, $vhs);
		$ret = $this->sync_node_vhost($node, $lvhs, $sync_vhs['sync'], $sync_vhs['del']);

		return !empty($ret['ok']);
	}

	/**
	 * 同步所有节点所有虚拟主机
	 * @return array 汇总结果
	 */
	public function sync_all()
	{
		$this->sync_localhost_flow('global.db');
		$nodes = daocall('manynode', 'get');

		if (!is_array($nodes) || count($nodes) === 0) {
			return array('success' => true, 'skipped' => true, 'reason' => '未配置辅节点');
		}

		return $this->syncNodeList($nodes);
	}

	/**
	 * 按区域同步：只推送指定 region 的辅节点（CDNBEST 区域分组）。
	 * @return array 汇总结果
	 */
	public function sync_region($region)
	{
		$region = trim(is_scalar($region) ? strval($region) : '');

		if ($region === '') {
			return array('success' => false, 'skipped' => true, 'reason' => '区域不能为空');
		}

		$nodes = daocall('manynode', 'get');
		$matched = array();

		if (is_array($nodes)) {
			foreach ($nodes as $node) {
				if (is_array($node) && isset($node['region']) && strval($node['region']) === $region) {
					$matched[] = $node;
				}
			}
		}

		if (count($matched) === 0) {
			return array('success' => true, 'skipped' => true, 'reason' => '该区域下没有辅节点');
		}

		$this->sync_localhost_flow('global.db');
		$result = $this->syncNodeList($matched);
		$result['region'] = $region;
		return $result;
	}

	/**
	 * 批量同步节点（sync_all / sync_region 共用）
	 * @param array $nodes
	 * @return array
	 */
	private function syncNodeList($nodes)
	{
		$result = array('success' => true, 'total' => 0, 'ok' => 0, 'failed' => 0, 'errors' => array());

		foreach ($nodes as $node) {
			if (!is_array($node) || empty($node['host'])) {
				$result['failed']++;
				$result['errors'][] = '节点配置不完整（缺少 host）';
				continue;
			}

			$result['total']++;

			if ($this->sync_node($node)) {
				$result['ok']++;
			}
			else {
				$result['failed']++;
				$result['errors'][] = $this->node_label($node) . ': 同步失败';
			}
		}

		$result['success'] = ($result['failed'] === 0);
		return $result;
	}

	/**
	 * 检查全部辅节点版本（自动尝试主/备 IP）。
	 * @return array
	 */
	public function check_versions()
	{
		$nodes = daocall('manynode', 'get');
		$want = get_number_version();
		$result = array('success' => true, 'total' => 0, 'ok' => 0, 'failed' => 0, 'outdated' => 0, 'errors' => array(), 'version' => $want);

		if (!is_array($nodes) || count($nodes) === 0) {
			$result['skipped'] = true;
			return $result;
		}

		foreach ($nodes as $node) {
			if (!is_array($node) || empty($node['host'])) {
				continue;
			}

			$result['total']++;
			$version = $this->getNodeVersion($node);

			if ($version === false) {
				$result['failed']++;
				$result['errors'][] = $this->node_label($node) . ': 不可达';
				continue;
			}

			$result['ok']++;

			if ($version < $want) {
				$result['outdated']++;
			}
		}

		$result['success'] = ($result['failed'] === 0);
		return $result;
	}

	/**
	 * 一键升级：调用各节点的升级接口（数据库结构升级 + 版本刷新）。
	 * 节点代码本身随镜像更新；此动作补齐 CDNBEST 的集中升级闭环。
	 * @return array
	 */
	public function upgrade_nodes()
	{
		$nodes = daocall('manynode', 'get');

		if (!is_array($nodes) || count($nodes) === 0) {
			return array('success' => true, 'skipped' => true, 'reason' => '未配置辅节点');
		}

		$result = array('success' => true, 'total' => 0, 'ok' => 0, 'failed' => 0, 'upgraded' => 0, 'errors' => array());

		foreach ($nodes as $node) {
			if (!is_array($node) || empty($node['host'])) {
				continue;
			}

			$result['total']++;
			$one = $this->upgrade_node($node);

			if (!empty($one['ok'])) {
				$result['ok']++;
				$result['upgraded'] += isset($one['upgraded']) ? intval($one['upgraded']) : 0;
			}
			else {
				$result['failed']++;
				$result['errors'][] = $this->node_label($node) . ': ' . $one['error'];
			}
		}

		$result['success'] = ($result['failed'] === 0);
		return $result;
	}

	/**
	 * 升级单个节点（后台行内「升级」与一键升级共用）。
	 * @param array|string $node 节点行或节点名
	 * @return array('ok'=>bool,'upgraded'=>int,'version'=>int,'error'=>string)
	 */
	public function upgrade_node($node)
	{
		if (!is_array($node)) {
			$node = daocall('manynode', 'get', array($node));
		}

		if (!is_array($node) || empty($node['host'])) {
			return array('ok' => false, 'upgraded' => 0, 'version' => 0, 'error' => '节点不存在');
		}

		$resolved = $this->resolveNode($node);

		if ($resolved === false) {
			return array('ok' => false, 'upgraded' => 0, 'version' => 0, 'error' => '所有节点 IP 均不可达');
		}

		$whm = apicall('nodes', 'makeEpanelWhm', array($resolved['host'], $resolved['port'], $resolved['skey']));

		if (!$whm) {
			return array('ok' => false, 'upgraded' => 0, 'version' => 0, 'error' => '无法建立连接');
		}

		$whmCall = $this->newCdnCall('upgrade');

		if (!$whmCall) {
			return array('ok' => false, 'upgraded' => 0, 'version' => 0, 'error' => '本地节点名称未设置');
		}

		$r = $whm->callEpanel($whmCall, 300);

		if (!is_object($r) || $r->getCode() != 200) {
			$code = is_object($r) ? $r->getCode() : '连接失败';

			return array('ok' => false, 'upgraded' => 0, 'version' => 0, 'error' => '升级请求失败（' . $code . '）');
		}

		$new_version = $r->get('version');

		if (is_numeric($new_version) && !empty($node['name'])) {
			$this->updateNodeVersion($node['name'], intval($new_version));
		}

		return array(
			'ok' => true,
			'upgraded' => intval($r->get('upgraded')),
			'version' => is_numeric($new_version) ? intval($new_version) : 0,
			'error' => '',
		);
	}

	/**
	 * 读取单个节点版本并落库（供后台版本检查）。
	 * @return int|false
	 */
	public function getNodeVersion($node)
	{
		if (!is_array($node)) {
			$node = daocall('manynode', 'get', array($node));
		}

		if (!is_array($node) || empty($node['host'])) {
			return false;
		}

		$resolved = $this->resolveNode($node);

		if ($resolved === false) {
			return false;
		}

		return isset($resolved['_version']) ? intval($resolved['_version']) : 0;
	}

	/**
	 * 节点可用主机列表：主 IP 在前，备用 IP 按配置顺序。
	 * 历史数据可能含空格/非法字符，这里只保留可安全拼进 URL 的项。
	 * @return array
	 */
	private function nodeHosts($node)
	{
		$hosts = array();

		if (is_array($node) && isset($node['host'])) {
			$primary = trim(strval($node['host']));

			if ($primary !== '') {
				$hosts[] = $primary;
			}
		}

		if (is_array($node) && !empty($node['backup_host'])) {
			$parts = explode(',', strval($node['backup_host']));

			foreach ($parts as $part) {
				$part = trim($part);

				if ($part !== '' && !in_array($part, $hosts, true)) {
					$hosts[] = $part;
				}
			}
		}

		$safe = array();

		foreach ($hosts as $host) {
			if (strlen($host) <= 255 && preg_match('/^[A-Za-z0-9_.\-:]+$/', $host)) {
				$safe[] = $host;
			}
		}

		return $safe;
	}

	/**
	 * 选择可用节点 IP：依次探测主 IP/备用 IP，返回带 _version 的节点行。
	 * 结果按节点名缓存，避免一次同步内反复请求。
	 * @return array|false
	 */
	private function resolveNode($node)
	{
		if (!is_array($node)) {
			return false;
		}

		$key = !empty($node['name']) ? strval($node['name']) : (isset($node['host']) ? strval($node['host']) : '');

		if ($key === '') {
			return false;
		}

		if (array_key_exists($key, $this->resolved_node_cache)) {
			return $this->resolved_node_cache[$key];
		}

		$hosts = $this->nodeHosts($node);

		foreach ($hosts as $host) {
			$candidate = $node;
			$candidate['host'] = $host;
			$version = $this->get_version($candidate);

			if ($version === false) {
				continue;
			}

			$candidate['_version'] = intval($version);

			if (!empty($node['name'])) {
				$this->updateNodeVersion($node['name'], intval($version));
			}

			$this->resolved_node_cache[$key] = $candidate;
			return $candidate;
		}

		$this->resolved_node_cache[$key] = false;
		return false;
	}

	private function updateNodeVersion($name, $version)
	{
		if (empty($name)) {
			return false;
		}

		return daocall('manynode', 'updateManynode', array($name, array('version' => intval($version))));
	}

	private function get_version($node)
	{
		$whm = apicall('nodes', 'makeEpanelWhm', array($node['host'], $node['port'], $node['skey']));

		if (!$whm) {
			echo 'cann\'t makeEpanelWhm for node: ' . $this->node_label($node) . "\n";
			return false;
		}

		$whmCall = $this->newCdnCall('get_version');

		if (!$whmCall) {
			return false;
		}

		$result = $whm->callEpanel($whmCall, 60);

		/* callEpanel 有两种失败：连接失败返回 false，响应体无法解析为 XML
		 * （节点重启/反代返回 200 的纯文本或 HTML）返回 null。只判 === false
		 * 会让 null 落到 $result->getCode()，PHP 8 抛致命 Error，cron 全量
		 * 同步被单个异常节点打断。 */
		if (!is_object($result)) {
			return false;
		}

		if ($result->getCode() != 200) {
			return false;
		}

		return $result->get('version');
	}

	private function get_vhost_info($node)
	{
		$whm = apicall('nodes', 'makeEpanelWhm', array($node['host'], $node['port'], $node['skey']));

		if (!$whm) {
			echo 'cann\'t makeEpanelWhm for node: ' . $this->node_label($node) . "\n";
			return false;
		}

		$whmCall = $this->newCdnCall('get_vhost_info');

		if (!$whmCall) {
			return false;
		}

		$result = $whm->callEpanel($whmCall, 120);

		// 同 get_version()：XML 解析失败时返回 null，必须先判对象再取 code。
		if (!is_object($result)) {
			return false;
		}

		if ($result->getCode() != 200) {
			return false;
		}

		$json = $result->get('vhs');

		if (!is_string($json) || $json === '') {
			return array();
		}

		$vhs = json_decode($json, true);

		if (!is_array($vhs)) {
			trigger_error('node ' . $this->node_label($node) . ' 返回的 vhs 不是合法 JSON');
			return false;
		}

		return $vhs;
	}

	private function newCdnCall($a)
	{
		if (empty($this->setting['local_cdn_name'])) {
			echo "no setting local_cdn_name\n";
			return false;
		}

		$whmCall = new WhmCall('api/', $a);
		$whmCall->addParam('c', 'cdn');
		$whmCall->addParam('nodename', $this->setting['local_cdn_name']);
		return $whmCall;
	}

	/**
	 * 插入流量
	 * @param $vhs
	 * @param $db_name
	 * @return bool
	 */
	private function insert_flow($vhs, $db_name)
	{
		if (!is_array($vhs) || count($vhs) === 0) {
			return true;
		}

		load_lib('pub:flow');
		$flowobj = new flow($db_name);
		$pdo = $flowobj->getPdo();

		/* flow.db 打不开时 getPdo() 返回 false，后续 clean()/beginTransaction()
		 * 都是对 false 调方法，PHP 8 抛 Error，且 catch (Exception) 接不住，
		 * CDN 同步整页 500。这里按「本轮无流量可写」直接跳过。 */
		if (!is_object($pdo)) {
			return false;
		}

		if (empty($GLOBALS['clean_flow_flag'])) {
			$flowobj->clean();
			$GLOBALS['clean_flow_flag'] = 1;
		}

		/* 高并发/可靠性：与 cdn.api 同口径，批量写合并单事务；PDO 抛的是
		 * Error/PDOException（Throwable），只 catch (Exception) 接不住。
		 * 任一步失败回滚并显式失败，不再把半写批次当成功。 */
		$in_tx = false;

		try {
			$in_tx = (bool) $pdo->beginTransaction();
		}
		catch (Throwable $e) {
			$in_tx = false;
		}

		$ok = true;

		try {
			foreach ($vhs as $name => $vh) {
				if (!is_array($vh) || !isset($vh['flow_limit']) || intval($vh['flow_limit']) <= 0) {
					continue;
				}

				$flow_cache = isset($vh['flow_cache']) ? $vh['flow_cache'] : 0;

				if ($flowobj->addFlow('flow_hour', $name, $this->hour, $vh['flow_limit'], $flow_cache) === false
					|| $flowobj->addFlow('flow_day', $name, $this->day, $vh['flow_limit'], $flow_cache) === false
					|| $flowobj->addFlow('flow_month', $name, $this->month, $vh['flow_limit'], $flow_cache) === false) {
					$ok = false;
				}
			}
		}
		catch (Throwable $e) {
			if ($in_tx) {
				try {
					$pdo->rollBack();
				}
				catch (Throwable $e2) {
				}
			}

			trigger_error('insert_flow 失败: ' . $e->getMessage());
			return false;
		}

		if ($in_tx) {
			if (!$ok) {
				try {
					$pdo->rollBack();
				}
				catch (Throwable $e) {
				}

				return false;
			}

			try {
				if ($pdo->commit() === false) {
					$ok = false;
				}
			}
			catch (Throwable $e) {
				try {
					$pdo->rollBack();
				}
				catch (Throwable $e2) {
				}

				$ok = false;
			}
		}

		return $ok;
	}

	/**
	 * 处理本地流量
	 * @param unknown_type $db_name
	 * @return boolean
	 */
	private function sync_localhost_flow($db_name)
	{
		$result = apicall('vhost', 'getFlow', array('@', 1));

		// kangle 不可达时 apicall 可能返回 false/错误字符串：非对象直接失败，避免 ->get() 致命。
		if (!is_object($result) || !method_exists($result, 'get')) {
			echo "sync_host_flow not result\r\n";
			return false;
		}

		$flows = (string) $result->get('flow', 0);
		$lines = explode("\n", $flows);
		$vhs = array();

		foreach ($lines as $line) {
			$line = trim($line);

			if ($line === '') {
				continue;
			}

			$item = explode('	', $line);

			if (count($item) < 2) {
				continue;
			}

			$name = trim($item[0]);

			if ($name === '') {
				continue;
			}

			/* 辅节点账号形如 @nodename:user，取冒号后的主机名 */
			if ($name[0] === '@' && strpos($name, ':') !== false) {
				$s = explode(':', $name, 2);
				$name = trim($s[1]);
			}

			if ($name === '') {
				continue;
			}

			$flow = intval($item[1]);
			$flow_cache = isset($item[2]) ? intval($item[2]) : 0;
			$vhs[$name] = array('flow_limit' => $flow, 'flow_cache' => $flow_cache);
		}

		return $this->insert_flow($vhs, $db_name);
	}

	/**
	 * 加载本地虚拟主机
	 * @return array
	 */
	private function load_local_vhs()
	{
		if ($this->local_vhs_loaded) {
			return $this->local_vhs;
		}

		$this->local_vhs_loaded = true;
		$this->local_vhs = array();
		$vhs = daocall('vhost', 'listVhostNotcdn', array($this->cdn_prefix, CdnPrimaryAPI::$sync_vhost_fields));

		if (is_array($vhs)) {
			foreach ($vhs as $vh) {
				if (is_array($vh) && isset($vh['name'])) {
					$this->local_vhs[$vh['name']] = $vh;
				}
			}
		}

		return $this->local_vhs;
	}

	/**
	 * 得到同步信息
	 * @param $local_vhs 本地vhs
	 * @param $remote_vhs 远程vhs
	 * @return array('sync'=>需同步列表,'del'=>需删除列表);
	 */
	private function getSyncVhostResult($local_vhs, $remote_vhs)
	{
		$sync = array();
		$del = array();

		if (is_array($local_vhs)) {
			foreach ($local_vhs as $vh) {
				if (!is_array($vh) || !isset($vh['name'])) {
					continue;
				}

				if (is_array($remote_vhs) && isset($remote_vhs[$vh['name']])) {
					$local_seq = isset($vh['sync_seq']) ? intval($vh['sync_seq']) : 0;
					$remote = $remote_vhs[$vh['name']];
					$remote_seq = is_array($remote) && isset($remote['sync_seq']) ? intval($remote['sync_seq']) : 0;

					if ($local_seq != $remote_seq) {
						$sync[] = $vh['name'];
					}
				}
				else {
					$sync[] = $vh['name'];
				}
			}
		}

		if (is_array($remote_vhs)) {
			foreach ($remote_vhs as $vh) {
				if (!is_array($vh) || !isset($vh['name'])) {
					continue;
				}

				if (!is_array($local_vhs) || !isset($local_vhs[$vh['name']])) {
					$del[] = $vh['name'];
				}
			}
		}

		return array('sync' => $sync, 'del' => $del);
	}

	/**
	 * 加载虚拟主机附加信息
	 * @param  $name     虚拟主机名称
	 * @param  $vhs      虚拟主机列表
	 * @param  $info_map 可选的批量预取 vhostinfo 映射（[vhost => rows]），
	 *                   传入后不再逐站点查询（消除全量同步 N+1）
	 * @return array|false
	 */
	private function load_vhost_info($name, $vhs, $info_map = null)
	{
		if (isset($this->loaded_vhs_info[$name])) {
			return $this->loaded_vhs_info[$name];
		}

		if (!is_array($vhs) || !isset($vhs[$name]) || !is_array($vhs[$name])) {
			return false;
		}

		$vh = $vhs[$name];

		if (is_array($info_map)) {
			$infos = isset($info_map[$name]) && is_array($info_map[$name]) ? $info_map[$name] : array();
		}
		else {
			$infos = daocall('vhostinfo', 'getAll', array($name));

			if (!is_array($infos)) {
				$infos = array();
			}
		}

		$info2 = array();
		$certs = array();

		foreach ($infos as $info) {
			if (!is_array($info) || !isset($info['type'])) {
				continue;
			}

			$type = intval($info['type']);

			if ($type == 2 || $type == 3 || $type == 4 || $type == 5 || $type == 7) {
				continue;
			}

			if ($type == 0 && isset($info['name'], $info['value'])
				&& strncasecmp($info['value'], 'server://', 9) == 0
				&& strpos($info['value'], ';') !== false
				&& strpos($info['value'], '.crt') !== false
				&& strpos($info['value'], '.key') !== false) {
				$certificate_file = $info['name'] . '.crt';
				$data = $this->read_file_b64($vh['doc_root'], $certificate_file);

				if ($data !== null) {
					$certs[$certificate_file] = $data;
				}

				$certificate_key_file = $info['name'] . '.key';
				$data = $this->read_file_b64($vh['doc_root'], $certificate_key_file);

				if ($data !== null) {
					$certs[$certificate_key_file] = $data;
				}
			}

			$info2[] = $info;
		}

		$this->loaded_vhs_info[$name] = array('info' => $info2);

		if (count($certs) > 0) {
			$this->loaded_vhs_info[$name]['certs'] = $certs;
		}

		if (!empty($vh['access'])) {
			$data = $this->read_file_b64($vh['doc_root'], $vh['access']);

			if ($data !== null) {
				$this->loaded_vhs_info[$name]['access'] = $data;
			}
		}

		if (!empty($vh['certificate'])) {
			$data = $this->read_file_b64($vh['doc_root'], $vh['certificate']);

			if ($data !== null) {
				$this->loaded_vhs_info[$name]['certificate'] = $data;
			}
		}

		if (!empty($vh['certificate_key'])) {
			$data = $this->read_file_b64($vh['doc_root'], $vh['certificate_key']);

			if ($data !== null) {
				$this->loaded_vhs_info[$name]['certificate_key'] = $data;
			}
		}

		return $this->loaded_vhs_info[$name];
	}

	/**
	 * 读取 doc_root 下单个文件并 base64；非法名/超大/不可读一律返回 null。
	 * 只接受 basename，阻断 vhostinfo 被篡改后通过 ../ 读取任意文件。
	 */
	private function read_file_b64($doc_root, $filename)
	{
		$filename = basename(trim(strval($filename)));

		// basename() 已折叠为单段，精确匹配 '..' 即可拦住穿越；不再用 strpos 子串
		// 匹配，否则 ..x/a..b.xml 等合法文件名会被误伤。
		if ($filename === '' || $filename === '.' || $filename === '..'
			|| strpos($filename, "\0") !== false) {
			return null;
		}

		/* doc_root 位于站点用户可写的 home 下：证书 / access / 单域名 .crt 都可被
		 * 站点用户换成指向 /etc/shadow、/root/.ssh/id_rsa 的软链（或把中间目录
		 * 换成软链），is_file()/file_get_contents() 会跟随，把这些内容以 root 身份
		 * 读进 CDN 载荷发往各节点。先拒绝最后一段软链，并要求 realpath 仍落在
		 * realpath(doc_root) 内，中间目录软链因此同样被挡。 */
		$base = realpath(rtrim(strval($doc_root), '/'));

		if ($base === false) {
			return null;
		}

		$path = $base . '/' . $filename;

		if (is_link($path)) {
			return null;
		}

		$real = realpath($path);

		if ($real === false || strpos($real, $base . '/') !== 0) {
			return null;
		}

		$path = $real;

		if (!is_file($path) || !is_readable($path)) {
			return null;
		}

		$size = filesize($path);

		if ($size === false || $size > self::MAX_FILE_BYTES) {
			return null;
		}

		$data = @file_get_contents($path);

		if ($data === false) {
			return null;
		}

		return base64_encode($data);
	}

	/**
	 * cdn同步核心函数
	 * @param  $node 节点数组
	 * @param  $vhs  虚拟主机列表 array('name'=>vh)形式
	 * @param  $sync_vhost 需要同步的列表
	 * @param  $del_vhost  需要删除的列表
	 * @param  $remove_cache_url 需要清理缓存的 URL
	 * @return array('ok'=>bool,'error'=>string)
	 */
	private function sync_node_vhost($node, $vhs, $sync_vhost, $del_vhost, $remove_cache_url = null)
	{
		$sync = array();
		$del = array();
		$url = array();

		if (is_array($sync_vhost)) {
			/* 低负载：先一次性取回本批站点的 vhostinfo（500/片 IN 查询），
			 * 循环内不再逐站点 getAll，全量同步时 SQL 次数 N → ceil(N/500)。 */
			$info_map = null;

			if (is_array($vhs) && count($sync_vhost) > 1) {
				$wanted = array();

				foreach ($sync_vhost as $wname) {
					$wname = trim(strval($wname));

					if ($wname !== '' && strpos($wname, '@') === false && isset($vhs[$wname])) {
						$wanted[] = $wname;
					}
				}

				if (count($wanted) > 1) {
					$loaded = daocall('vhostinfo', 'getAllMap', array($wanted));
					$info_map = is_array($loaded) ? $loaded : array();
				}
			}

			foreach ($sync_vhost as $name) {
				$name = trim(strval($name));

				if ($name === '' || strpos($name, '@') !== false) {
					continue;
				}

				/* 本地已删除/改名的主机不再推送，避免 slave 端出现幽灵站点 */
				if (!is_array($vhs) || !isset($vhs[$name])) {
					continue;
				}

				$vh = $this->load_vhost_info($name, $vhs, $info_map);

				if (!is_array($vh)) {
					continue;
				}

				$vh['v'] = $vhs[$name];
				$sync[] = $vh;
			}
		}

		if (is_array($del_vhost)) {
			foreach ($del_vhost as $name) {
				$name = trim(strval($name));

				if ($name !== '' && strpos($name, '@') === false) {
					$del[] = $name;
				}
			}
		}

		if (is_array($remove_cache_url)) {
			foreach ($remove_cache_url as $u) {
				$u = trim(strval($u));

				if ($u !== '' && strlen($u) <= 2048 && !preg_match('/[\x00-\x20\x7f]/', $u)) {
					$url[] = $u;
				}
			}
		}

		if (count($sync) === 0 && count($del) === 0 && count($url) === 0) {
			return array('ok' => true, 'error' => '');
		}

		$whm = apicall('nodes', 'makeEpanelWhm', array($node['host'], $node['port'], $node['skey']));

		if (!$whm) {
			$this->updateNodeStatus($node['name'], 2);
			return array('ok' => false, 'error' => '无法建立节点连接');
		}

		/* 大数据量（大量站点/证书）时单次 HTTP 请求体可能超过辅节点 PHP
		 * post_max_size 被整包丢弃，主节点只看到 400 而永远无法完成同步。
		 * 按条目数与 JSON 字节数分片多次推送，协议不变、辅节点幂等。 */
		$sync_batches = $this->splitJsonBatches($sync, self::MAX_SYNC_BATCH_ITEMS, self::MAX_SYNC_BATCH_BYTES);
		$del_batches = $this->splitJsonBatches($del, self::MAX_SYNC_BATCH_ITEMS, self::MAX_SYNC_BATCH_BYTES);
		$url_batches = $this->splitJsonBatches($url, self::MAX_SYNC_BATCH_ITEMS, self::MAX_SYNC_BATCH_BYTES);

		if ($sync_batches === false || $del_batches === false || $url_batches === false) {
			$this->updateNodeStatus($node['name'], 2);
			return array('ok' => false, 'error' => '同步载荷 JSON 编码失败');
		}

		$work = array();

		foreach ($sync_batches as $batch) {
			$work[] = array($batch, '[]', '[]');
		}

		foreach ($del_batches as $batch) {
			$work[] = array('[]', $batch, '[]');
		}

		foreach ($url_batches as $batch) {
			$work[] = array('[]', '[]', $batch);
		}

		foreach ($work as $batch) {
			$whmCall = $this->newCdnCall('sync');

			if (!$whmCall) {
				$this->updateNodeStatus($node['name'], 2);
				return array('ok' => false, 'error' => '本地节点名称未设置');
			}

			$whmCall->addParam('sync', $batch[0]);
			$whmCall->addParam('del', $batch[1]);
			$whmCall->addParam('url', $batch[2]);
			$result = $whm->callEpanel($whmCall, 120);

			if (!is_object($result) || $result->getCode() != 200) {
				$this->updateNodeStatus($node['name'], 2);
				$code = is_object($result) ? $result->getCode() : '连接失败';
				return array('ok' => false, 'error' => '同步请求失败（' . $code . '）');
			}
		}

		$this->updateNodeStatus($node['name'], 1);
		return array('ok' => true, 'error' => '');
	}

	/**
	 * 把条目数组编码并按条数/字节上限分片为多个 JSON 数组字符串。
	 * 单条超过字节上限时仍单独成批（不拆单条，保证协议字段完整）。
	 *
	 * @param array $entries
	 * @param int   $max_items
	 * @param int   $max_bytes
	 * @return array|false 编码失败返回 false
	 */
	private function splitJsonBatches($entries, $max_items, $max_bytes)
	{
		$batches = array();
		$cur = array();
		$cur_bytes = 0;
		$max_items = max(1, intval($max_items));
		$max_bytes = max(1, intval($max_bytes));

		foreach ($entries as $entry) {
			$part = json_encode($entry);

			if ($part === false) {
				return false;
			}

			$len = strlen($part) + 1;

			if (count($cur) > 0 && ($cur_bytes + $len > $max_bytes || count($cur) >= $max_items)) {
				$batches[] = '[' . implode(',', $cur) . ']';
				$cur = array();
				$cur_bytes = 0;
			}

			$cur[] = $part;
			$cur_bytes += $len;
		}

		if (count($cur) > 0) {
			$batches[] = '[' . implode(',', $cur) . ']';
		}

		return $batches;
	}

	private function updateNodeStatus($name, $status)
	{
		if (empty($name)) {
			return false;
		}

		return daocall('manynode', 'updateManynode', array(
	$name,
	array('synctime' => time(), 'syncstatus' => $status)
		));
	}

	/** 节点展示名：优先 name，退化到 host */
	private function node_label($node)
	{
		if (!is_array($node)) {
			return 'unknown';
		}

		if (!empty($node['name'])) {
			return $node['name'];
		}

		return !empty($node['host']) ? $node['host'] : 'unknown';
	}

	/**
	 * 虚拟主机名白名单：字母数字开头，仅允许字母数字 . _ -，长度 ≤64。
	 * @return string|false
	 */
	private function safe_vhost_name($name)
	{
		$name = trim(is_scalar($name) ? strval($name) : '');

		if ($name === '' || strlen($name) > self::MAX_NAME_LEN) {
			return false;
		}

		if (strpos($name, '..') !== false || strpos($name, "\0") !== false) {
			return false;
		}

		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
			return false;
		}

		return $name;
	}

	/* ───────────── CDN 自动调度（主节点 → 辅节点定期推送）─────────────
	 * 历史实现只在「新增 / 修改站点」「手动 cdn.sh sync」时推送，辅节点长时间
	 * 不收新配置会在主节点故障时提供过期缓存；容器重建又会清空 /etc/cron.d。
	 * 这里把同步任务持久化为 setting 开关 + cron 文件，并由 cronresync 在每次
	 * 容器启动时重建，实现「配置一次、长期自愈」。
	 * 默认开启；未配置任何辅节点时自动不写 cron（不产生空转）。
	 */

	/**
	 * 自动同步开关（缺省开启）
	 * @return bool
	 */
	public function autoSyncEnabled()
	{
		$v = daocall('setting', 'get', array(self::AUTO_SYNC_KEY));
		return !($v === '0' || $v === 0 || $v === false);
	}

	/**
	 * 可用辅节点数量（仅统计 host 非空的行）
	 * @return int
	 */
	private function autoSyncNodeCount()
	{
		$nodes = daocall('manynode', 'get');

		if (!is_array($nodes)) {
			return 0;
		}

		$n = 0;

		foreach ($nodes as $node) {
			if (is_array($node) && !empty($node['host'])) {
				$n++;
			}
		}

		return $n;
	}

	/**
	 * 当前是否应写 cron：开关开启且至少一个辅节点
	 * @return bool
	 */
	private function autoSyncEligible()
	{
		return $this->autoSyncEnabled() && $this->autoSyncNodeCount() > 0;
	}

	/**
	 * 写 /etc/cron.d/ep_cdn_sync（幂等；条件不满足时删除）
	 * @return bool
	 */
	public function install_cron()
	{
		if (!$this->autoSyncEligible()) {
			return $this->uninstall_cron();
		}

		// 镜像内 PHP 为 /usr/bin/php74；PHP_BINARY 在 Web SAPI 下可能是
		// php-cgi / php-fpm，直接写进 cron 会执行失败，因此优先固定候选。
		$php = PHP_BINDIR . '/php74';

		if (!is_file($php)) {
			$php = PHP_BINARY;
		}

		$content = "# 由 NextPanel CdnPrimaryAPI::install_cron() 生成（请勿手改）\n"
			. "# 每 " . self::AUTO_SYNC_INTERVAL . " 分钟把主节点站点 / 证书 / 缓存策略推送到辅节点\n"
			. "SHELL=/bin/sh\n"
			. "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\n"
			. '*/' . self::AUTO_SYNC_INTERVAL . ' * * * * root '
			. escapeshellarg($php) . ' ' . escapeshellarg(self::CTL_SCRIPT)
			// --if-enabled：即使关闭时 unlink 失败（只读挂载 / 文件被占用），
			// 残留任务也会先读 setting 再决定是否同步，避免开关关了仍在推送。
			. " sync --if-enabled >/dev/null 2>&1\n";

		/* 随机临时名 + 拒绝预置软链 + 独占创建（'xb'）：cron 文件位于 root 可写的
		 * /etc/cron.d，可预测的 pid 名可被同机低权进程预置符号链接把内容写到
		 * 任意文件；并发安装/卸载也不能共用同一临时文件。 */
		$rand = function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999);
		$tmp = self::CRON_FILE . '.tmp.' . getmypid() . '.' . $rand;

		if (@is_link($tmp)) {
			return false;
		}

		$fp = @fopen($tmp, 'xb');

		if (!$fp) {
			return false;
		}

		// 磁盘满时 fwrite 返回已写入字节数而非 false，截断的 cron 行
		// 会被 cron 静默忽略；分块写满并校验返回值，写完整再原子 rename。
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
			return false;
		}

		@chmod($tmp, 0644);

		if (!@rename($tmp, self::CRON_FILE)) {
			@unlink($tmp);
			return false;
		}

		return true;
	}

	/**
	 * 删除 cron 文件（不存在视为成功）
	 * @return bool
	 */
	public function uninstall_cron()
	{
		if (is_file(self::CRON_FILE) && !@unlink(self::CRON_FILE)) {
			return false;
		}

		return true;
	}

	/**
	 * 自动同步状态（供 cdn_ctl.php autosync status / 宿主 cdn.sh 展示）
	 * @return array
	 */
	public function autoSyncStatus()
	{
		return array(
			'enabled' => $this->autoSyncEnabled(),
			'nodes' => $this->autoSyncNodeCount(),
			'interval_minutes' => self::AUTO_SYNC_INTERVAL,
			'cron_file' => self::CRON_FILE,
			'cron_installed' => is_file(self::CRON_FILE),
		);
	}
}

?>
