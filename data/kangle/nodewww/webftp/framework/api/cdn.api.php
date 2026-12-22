<?php
class CdnAPI extends API
{
	private $setting;
	private $cdn_prefix = '@';
	private $cdndir = 'cdn';
	/** 单个站点文件（access/cert）读取上限：8 MiB，防止超大文件拖垮同步进程 */
	const MAX_DOC_FILE_BYTES = 8388608;

	public function __construct()
	{
		// getAll 只含已配置键；local_cdn_name 为可选配置（多节点设置中写入），
		// 缺失时直接取值 PHP 8 报 "Undefined array key"。补齐 null 默认：取值仍为
		// null，!$x / 拼接等行为与旧代码一致。
		$setting = daocall('setting', 'getAll', array());
		$this->setting = array_merge(array('local_cdn_name' => null), is_array($setting) ? $setting : array());
	}

	/**
	 * 读取已通过 ep_doc_file() 解析的站点文件并 base64。
	 * 软链/非普通文件/不可读/超过 MAX_DOC_FILE_BYTES 一律返回 null，
	 * 避免站点用户用超大文件或竞态替换把 root 同步进程拖垮（OOM）。
	 *
	 * @param mixed $path ep_doc_file() 返回的站点内真实路径
	 * @return string|null
	 */
	private function read_doc_file_b64($path)
	{
		if (!is_string($path) || $path === '' || is_link($path) || !is_file($path) || !is_readable($path)) {
			return null;
		}

		$size = @filesize($path);

		if ($size === false || $size > self::MAX_DOC_FILE_BYTES) {
			return null;
		}

		// 限长读取并复核：文件在 filesize() 与读取之间可能被站点用户写大。
		$data = @file_get_contents($path, false, null, 0, self::MAX_DOC_FILE_BYTES + 1);

		if ($data === false || strlen($data) > self::MAX_DOC_FILE_BYTES) {
			return null;
		}

		return base64_encode($data);
	}

	/**
	 * 删了作辅节点的同步自定义控制文件
	 * @param unknown_type $vhostname
	 *2013-5-21
	 */
	public function delCdnAccessFile($vhostname)
	{
		/* B5（上游 cdn.api.php:19-25 ep_safe_name 差集对齐）：$vhostname 直接拼进
		 * unlink 路径，含 '/'、'\'、'..'、NUL 即目录穿越删任意 .xml。
		 * 本仓库 runtime.php 无 ep_* 系列（共享文件不动），等价逻辑就地实现：
		 * 非法名直接 return false。调用方 vhost.ctl.php 为 @apicall(...)，
		 * 返回值不影响主流程，行为兼容。 */
		$vhostname = trim(is_scalar($vhostname) ? strval($vhostname) : '');

		if ($vhostname === '' || $vhostname === '.' || $vhostname === '..'
			|| strpos($vhostname, '/') !== false || strpos($vhostname, '\\') !== false
			|| strpos($vhostname, "\0") !== false) {
			return false;
		}

		$file = $GLOBALS['safe_dir'] . '../' . $this->cdndir . '/' . $vhostname . '.xml';

		// 返回真实删除结果：文件本就不存在视为成功，删除失败（只读/权限）返回 false，
		// 原实现恒返回 NULL，调用方无法区分「已清理」与「残留配置」。
		if (!file_exists($file)) {
			return true;
		}

		return @unlink($file);
	}

	/**
	 *
	 * Enter description here ...
	 * @param string $vhostname
	 */
	public function sync_vhost_all($vhostname = null)
	{
		$nodes = daocall('manynode', 'get');

		if (!is_array($nodes) || count($nodes) <= 0) {
			// 5.1.2：未配置辅节点属正常跳过，不应与「同步失败」混淆。
			// 返回结构化结果，调用方据此展示「未启用多节点」而非无反馈。
			return array('success' => true, 'skipped' => true, 'reason' => '未配置辅节点');
		}

		$vhost = $vhostname ? $vhostname : getRole('vhost');

		if (!$vhost) {
			return false;
		}

		$vhostinfo = daocall('vhost', 'getVhost', array($vhost));

		if (!is_array($vhostinfo)) {
			return false;
		}

		$poststr['info'] = base64_encode(json_encode($vhostinfo));
		$domains = daocall('vhostinfo', 'getAll', array($vhost));

		if (is_array($domains) && 0 < count($domains)) {
			$poststr['domain'] = base64_encode(json_encode($domains));
		}

		/* 站点文件由站点用户掌控：解析路径统一走 ep_doc_file()，拒绝软链与
		 * 越界路径，避免同步进程以 root 把站点外文件读进 CDN 载荷。 */
		$xmlfile = ep_doc_file(isset($vhostinfo['doc_root']) ? $vhostinfo['doc_root'] : '',
			isset($vhostinfo['access']) ? $vhostinfo['access'] : '');

		if ($xmlfile !== false) {
			$access_data = $this->read_doc_file_b64($xmlfile);

			if ($access_data !== null) {
				$poststr['access'] = $access_data;
			}
		}

		$ok = 0;

		foreach ($nodes as $node) {
			if ($this->sync_cdn($node, $poststr)) {
				$ok++;
			}
		}

		return array('success' => $ok === count($nodes), 'ok' => $ok, 'total' => count($nodes));
	}

	public function sync_old_node($node, $vhostname = null)
	{
		$vhost = $vhostname ? $vhostname : getRole('vhost');

		if (!$vhost) {
			return false;
		}

		$vhostinfo = daocall('vhost', 'getVhost', array($vhost));

		if (!is_array($vhostinfo)) {
			return false;
		}

		$poststr['info'] = base64_encode(json_encode($vhostinfo));
		$domains = daocall('vhostinfo', 'getAll', array($vhost));

		if (is_array($domains) && 0 < count($domains)) {
			$domains = base64_encode(json_encode($domains));
			$poststr['domain'] = $domains;
		}

		/* 站点文件由站点用户掌控：解析路径统一走 ep_doc_file()，拒绝软链与
		 * 越界路径，避免同步进程以 root 把站点外文件读进 CDN 载荷。 */
		$xmlfile = ep_doc_file(isset($vhostinfo['doc_root']) ? $vhostinfo['doc_root'] : '',
			isset($vhostinfo['access']) ? $vhostinfo['access'] : '');

		if ($xmlfile !== false) {
			$access_data = $this->read_doc_file_b64($xmlfile);

			if ($access_data !== null) {
				$poststr['access'] = $access_data;
			}
		}

		return $this->sync_cdn($node, $poststr);
	}

	public function test_node($node)
	{
		$a = 'test';
		$whm = apicall('nodes', 'makeEpanelWhm', array($node['host'], $node['port'], $node['skey']));

		if (!$whm) {
			trigger_error('make whm is failed');
			return false;
		}

		$whmCall = $this->getWhmUrl($node, $a);

		if ($whmCall === false) {
			trigger_error('whmcall is make error');
			return false;
		}

		$result = $whm->callEpanel($whmCall, 10);
		// callEpanel 失败可能是 false/null/错误字符串：非对象直接判失败，避免 ->getCode() 致命。
		if (is_object($result) && method_exists($result, 'getCode') && $result->getCode() == 200) {
			return true;
		}

		return false;
	}

	/**
	 *
	 * @param array $nodes
	 * @param string $vhost
	 */
	public function sync_vhost_cdn($node, $vhostname, $skip_test = false)
	{
		if (!is_array($node) || empty($node['host'])) {
			return false;
		}

		$vhost = is_scalar($vhostname) ? trim(strval($vhostname)) : '';

		if ($vhost === '') {
			$vhost = getRole('vhost');
		}

		if (!is_string($vhost) || $vhost === '') {
			return false;
		}

		$vhostinfo = daocall('vhost', 'getVhost', array($vhost));

		if (!is_array($vhostinfo)) {
			return false;
		}

		/* CDN 节点上该站点账号的口令：由节点密钥 + 站点名派生，替代仓库内
		 * 公开常量（旧值等于把节点站点口令公开，任何人可据此登录该站点面板）。
		 * 缺少节点密钥时中止同步，避免回落到任何可预测口令。 */
		$cdnPass = $this->cdn_sync_pass($node, $vhost);

		if ($cdnPass === '') {
			$GLOBALS['sync_cdn_result'] = 'cdn.api.sync_vhost_cdn: missing node skey';
			return false;
		}

		$vhostinfo['passwd'] = $cdnPass;
		$poststr['info'] = base64_encode(json_encode($vhostinfo));
		$domains = daocall('vhostinfo', 'getAll', array($vhost));

		if (is_array($domains) && 0 < count($domains)) {
			$domains = base64_encode(json_encode($domains));
			$poststr['domain'] = $domains;
		}

		/* 站点文件由站点用户掌控：解析路径统一走 ep_doc_file()，拒绝软链与
		 * 越界路径，避免同步进程以 root 把站点外文件读进 CDN 载荷。 */
		$xmlfile = ep_doc_file(isset($vhostinfo['doc_root']) ? $vhostinfo['doc_root'] : '',
			isset($vhostinfo['access']) ? $vhostinfo['access'] : '');

		if ($xmlfile !== false) {
			$access_data = $this->read_doc_file_b64($xmlfile);

			if ($access_data !== null) {
				$poststr['access'] = $access_data;
			}
		}

		/* sync_host_flow() 入口已探测过节点连通性，批量同步时传 true 跳过
		 * 每站点一次重复 test 往返（N 个站点由 N 次额外请求降为 0 次）。 */
		if (!$skip_test && !$this->test_node($node)) {
			return false;
		}

		return $this->sync_cdn($node, $poststr);
	}

	/**
	 * 删除一个辅节点的所有CDN
	 * @param array $node
	 */
	public function del_node($node)
	{
		$a = 'del_all_cdn';
		$whm = apicall('nodes', 'makeEpanelWhm', array($node['host'], $node['port'], $node['skey']));

		if (!$whm) {
			return false;
		}

		$whmCall = $this->getWhmUrl($node, $a);

		// getWhmUrl 在主节点名称未配置时返回 false；callEpanel 形参有 WhmCall
		// 类型约束，传 false 在 PHP 8 直接 TypeError，删除流程会 500。
		if (!$whmCall) {
			return false;
		}

		$result = $whm->callEpanel($whmCall, 10);
		// callEpanel 失败可能是 false/null/错误字符串：非对象直接判失败，避免 ->getCode() 致命。
		if (is_object($result) && method_exists($result, 'getCode') && $result->getCode() == 200) {
			return true;
		}

		return false;
	}

	/**
	 * 删除一个CDN，所有辅节点
	 * Enter description here ...
	 * @param  $vhost
	 * @param  $nodes
	 */
	public function del_cdn($vhost, $nodes = array())
	{
		$nodes = $nodes ? $nodes : daocall('manynode', 'get', array());

		if (!is_array($nodes) || count($nodes) <= 0) {
			// 5.1.2：未配置辅节点属正常跳过，不应与「同步失败」混淆。
			// 返回结构化结果，调用方据此展示「未启用多节点」而非无反馈。
			return array('success' => true, 'skipped' => true, 'reason' => '未配置辅节点');
		}

		$ok = 0;
		$errors = array();
		$total = count($nodes);

		foreach ($nodes as $node) {
			if ($this->del_node_cdn($node, $vhost)) {
				$ok++;
			}
			else {
				$label = (is_array($node) && !empty($node['name'])) ? $node['name']
					: ((is_array($node) && !empty($node['host'])) ? $node['host'] : 'unknown');
				$errors[] = $label . ': 删除失败';
			}
		}

		// 原实现忽略每个节点的删除结果恒返回 true，全部节点失败也向上报成功。
		return array(
			'success' => $ok === $total,
			'ok' => $ok,
			'total' => $total,
			'errors' => $errors,
		);
	}

	/**
	 * 删除一台服务器，一个CDN
	 * @param array $node
	 * @param string $vhost
	 */
	public function del_node_cdn($node, $vhost)
	{
		$a = 'del_cdn';
		$whm = apicall('nodes', 'makeEpanelWhm', array($node['host'], $node['port'], $node['skey']));

		if (!$whm) {
			return false;
		}

		$whmCall = $this->getWhmUrl($node, $a);

		if (!$whmCall) {
			return false;
		}

		$whmCall->addParam('vhost', $vhost);
		$result = $whm->callEpanel($whmCall, 10);
		// callEpanel 失败可能是 false/null/错误字符串：非对象直接判失败，避免 ->getCode() 致命。
		if (is_object($result) && method_exists($result, 'getCode') && $result->getCode() == 200) {
			return true;
		}

		return false;
	}

	/**
	 * 派生 CDN 节点上站点账号的口令：md5('cdn_sync:' . 节点密钥 . ':' . 站点名)。
	 * 节点密钥每节点不同且仅管理员可见，因此不同部署 / 节点 / 站点的口令互不
	 * 相同；节点侧只按收到的口令建号，不需要两侧共享常量。
	 *
	 * @param array  $node
	 * @param string $vhost
	 * @return string 空串表示缺少节点密钥（调用方应中止同步）
	 */
	private function cdn_sync_pass($node, $vhost)
	{
		$skey = (is_array($node) && isset($node['skey']) && is_scalar($node['skey']))
			? trim(strval($node['skey'])) : '';
		$vhost = is_scalar($vhost) ? trim(strval($vhost)) : '';

		if ($skey === '' || $vhost === '') {
			return '';
		}

		return md5('cdn_sync:' . $skey . ':' . $vhost);
	}

	/**
	 * ajax
	 * @param array $node
	 * @param array $poststr $poststr['access'],$poststr['info'],$poststr['domain']
	 */
	public function sync_cdn($node = array(), $poststr = array())
	{
		$a = 'sync_vhost_cdn';
		$whm = apicall('nodes', 'makeEpanelWhm', array($node['host'], $node['port'], $node['skey']));

		if (!$whm) {
			/* 不在错误文本里拼 skey：该字符串可能被上层日志/页面输出，
			 * 节点密钥一旦泄露等于把辅节点管理权限交出去。 */
			$GLOBALS['sync_cdn_result'] = 'cdn.api.sync_cdn makeEpanelWhm failed:host=' . (isset($node['host']) ? $node['host'] : '');
			return false;
		}

		$whmCall = $this->getWhmUrl($node, $a);

		if (!$whmCall) {
			/* 原实现对 false/null 做 implode()，PHP 8 直接 TypeError。 */
			$GLOBALS['sync_cdn_result'] = 'cdn.api.sync_cdn getWhmUrl failed';
			return false;
		}

		$whmCall->addParam('access', isset($poststr['access']) ? $poststr['access'] : '');
		$whmCall->addParam('info', isset($poststr['info']) ? $poststr['info'] : '');
		$whmCall->addParam('domain', isset($poststr['domain']) ? $poststr['domain'] : '');
		$result = $whm->callEpanel($whmCall, 10);
		if ($result && $result->getCode() == 200) {
			return true;
		}

		/* $result 可能是 WhmResult 对象或错误字符串，统一转成可安全拼接的文本。 */
		$GLOBALS['sync_cdn_result'] = is_array($result) ? implode(' ', $result)
			: (is_object($result) && method_exists($result, 'getCode') ? 'code=' . $result->getCode() : 'cdn.api.sync_cdn callEpanel failed');
		return false;
	}

	/**
	 * v2.0.5
	 * 流程:发送api到辅节点，得到流量，并且辅节点的数据。
	 * 将流量插入数据库
	 *
	 */
	public function sync_host_flow($node, $t, $month, $day, $hour)
	{
		if (!is_array($node) || empty($node['host'])) {
			return false;
		}

		if (!$this->test_node($node)) {
			return false;
		}

		$fields = array('name', 'doc_root', 'uid', 'status', 'subdir', 'web_quota', 'log_file', 'access', 'speed_limit', 'cdn', 'sync_seq');
		$lvhs = daocall('vhost', 'listVhostNotcdn', array($this->cdn_prefix, $fields));

		if (!is_array($lvhs) || count($lvhs) < 1) {
			return false;
		}

		$sync_failed = 0;
		$flow_success = 1;
		$post_failed = 2;
		$node_name = isset($node['name']) ? $node['name'] : '';
		$this->updateSyncStatus($node_name, $sync_failed);
		$whm = apicall('nodes', 'makeEpanelWhm', array($node['host'], $node['port'], $node['skey']));

		if (!$whm) {
			setLastError('make whm is error');
			return false;
		}

		$a = 'getflow2';
		$whmCall = $this->getWhmUrl($node, $a);

		if (!$whmCall) {
			setLastError('whmcall get whmurl is error');
			return false;
		}

		$result = $whm->callEpanel($whmCall, 10);

		/* callEpanel 失败可能是 false/null/错误字符串：只判 !$result 会让非对象结果
		 * 落到 ->get()/->getCode()，PHP 8 直接致命，整轮流量同步中断。 */
		if (!is_object($result) || !method_exists($result, 'get') || !method_exists($result, 'getCode')) {
			setLastError("callepanel is false\r\n");
			return false;
		}

		$ret = array('nvhs' => array(), 'dvhs' => array());
		// getflow2 在没有 CDN 站点时返回 404（无 vhs 字段），据此走「同步全部本地站点」。
		$raw_vhs = ($result->getCode() == 200) ? $result->get('vhs') : '';
		$vhs = (is_string($raw_vhs) && $raw_vhs !== '' && strlen($raw_vhs) <= self::MAX_DOC_FILE_BYTES)
			? json_decode($raw_vhs, true) : null;

		if (is_array($vhs) && 0 < count($vhs)) {
			$this->updateSyncStatus($node_name, $flow_success);
			$vhs = $this->delPrefix($this->stdClassToArray($vhs), $this->cdn_prefix . $this->setting['local_cdn_name'] . '_');
			$this->insert_flow($vhs, $hour, $day, $month, 'global.db');
			$r = $this->getNvhs($lvhs, $vhs);

			if (is_array($r)) {
				$ret = $r;
			}

			$nvhs = $ret['nvhs'];
		}
		else {
			$nvhs = $lvhs;
		}

		if (0 < count($nvhs)) {
			foreach ($nvhs as $vh) {
				/* 远端返回的 name 可能是数组/空值：校验后跳过，避免非法下标/类型错误。
				 * 入口已 test_node，这里跳过每站点的重复探测（低负载）。 */
				if (!is_array($vh) || !isset($vh['name']) || !is_string($vh['name'])
					|| trim($vh['name']) === '') {
					continue;
				}

				$this->sync_vhost_cdn($node, $vh['name'], true);
			}
		}

		if (0 < count($ret['dvhs'])) {
			foreach ($ret['dvhs'] as $d) {
				if (!is_array($d) || !isset($d['name']) || !is_string($d['name'])
					|| trim($d['name']) === '') {
					continue;
				}

				$this->del_node_cdn($node, $d['name']);
			}
		}

		return true;
	}

	/**
	 * 流量插入数据库
	 * @param $vhs array()
	 * @param $hour
	 * @param $day
	 * @param $month
	 * @param $db_name global.db || flow.db
	 */
	private function insert_flow($vhs, $hour, $day, $month, $db_name)
	{
		if (!is_array($vhs) || count($vhs) === 0) {
			return true;
		}

		load_lib('pub:flow');
		$flowobj = new flow($db_name);
		$pdo = $flowobj->getPdo();

		/* 流量批量写入同一事务：站点多时每个 addFlow 单独提交会反复刷 WAL；
		 * 夹进一个事务显著降低锁持有与 IO，并保证同一轮统计要么全写要么不写。 */
		$in_tx = false;

		if (is_object($pdo)) {
			try {
				$in_tx = (bool) $pdo->beginTransaction();
			}
			catch (Throwable $e) {
				$in_tx = false;
			}
		}

		$ok = true;

		try {
			foreach ($vhs as $vh) {
				if (is_object($vh)) {
					$vh = (array) $vh;
				}

				if (!is_array($vh) || !isset($vh['flow_limit']) || intval($vh['flow_limit']) <= 0) {
					continue;
				}

				if (!isset($vh['name'])) {
					continue;
				}

				if ($flowobj->addFlow('flow_hour', $vh['name'], $hour, $vh['flow_limit']) === false
					|| $flowobj->addFlow('flow_day', $vh['name'], $day, $vh['flow_limit']) === false
					|| $flowobj->addFlow('flow_month', $vh['name'], $month, $vh['flow_limit']) === false) {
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

	public function delPrefix($vhs, $prefix = null)
	{
		$prefix = $prefix ? $prefix : $this->cdn_prefix . $this->setting['local_cdn_name'] . '_';
		$len = strlen($prefix);
		$dv = array();

		if (!is_array($vhs)) {
			return $dv;
		}

		foreach ($vhs as $vh) {
			/* name 来自远端节点 JSON，正常为字符串。若被改写成数组，
			 * strlen()/substr() 在 PHP 8 抛 TypeError，整轮同步中断。
			 * 同时必须精确以本节点前缀开头：否则异常/被控辅节点返回任意
			 * 名称会被截断后当成站点名，进而误删本地同名站点。 */
			if (!is_array($vh) || !isset($vh['name']) || !is_string($vh['name'])
				|| strlen($vh['name']) <= $len
				|| strncmp($vh['name'], $prefix, $len) !== 0) {
				continue;
			}

			$vh['name'] = substr($vh['name'], $len);
			$dv[] = $vh;
		}

		return $dv;
	}

	/**
	 * 取得差集，和同步码不相同的虚拟主机名称。
	 * @param array $l_vhs 主节点
	 * @param array $r_vhs 辅节点 已经去除了prefix前缀
	 * @return array('nvhs'=>array(),'dvhs'=>array())
	 */
	public function getNvhs($l_vhs, $r_vhs)
	{
		$ret = array('nvhs' => array(), 'dvhs' => array());
		$l_vhs = is_array($l_vhs) ? $l_vhs : array();
		$r_vhs = is_array($r_vhs) ? $r_vhs : array();
		$rvhs_1 = $this->arr2ToArr1($r_vhs, 'name');
		$lvhs_1 = $this->arr2ToArr1($l_vhs, 'name');
		$r2 = array();
		$l2 = array();

		foreach ($r_vhs as $r) {
			/* 数组/对象不能作数组键：PHP 8 直接抛 Illegal offset type。 */
			if (is_array($r) && isset($r['name']) && is_string($r['name'])) {
				$r2[$r['name']] = $r;
			}
		}

		foreach ($l_vhs as $ll) {
			if (is_array($ll) && isset($ll['name']) && is_string($ll['name'])) {
				$l2[$ll['name']] = $ll;
			}
		}

		$sect = array_intersect($rvhs_1, $lvhs_1);

		if (0 < count($sect)) {
			foreach ($sect as $s) {
				$local_seq = isset($l2[$s]['sync_seq']) ? $l2[$s]['sync_seq'] : 0;
				$remote_seq = isset($r2[$s]['sync_seq']) ? $r2[$s]['sync_seq'] : 0;

				if ($local_seq == 0 || $local_seq != $remote_seq) {
					$ret['nvhs'][] = $l2[$s];
				}
			}
		}

		$diff_l = array_diff($lvhs_1, $rvhs_1);
		$diff_r = array_diff($rvhs_1, $lvhs_1);

		if (0 < count($diff_l)) {
			foreach ($diff_l as $dl) {
				if (isset($l2[$dl])) {
					$ret['nvhs'][] = $l2[$dl];
				}
			}
		}

		if (0 < count($diff_r)) {
			foreach ($diff_r as $dr) {
				if (isset($r2[$dr])) {
					$ret['dvhs'][] = $r2[$dr];
				}
			}
		}

		return $ret;
	}

	/**
	 *
	 * @param array $node
	 * @param string $a
	 */
	public function getWhmUrl($node, $a)
	{
		if (!$this->setting['local_cdn_name']) {
			return false;
		}

		/* 注意：WhmCall::addParam 的值统一由 buildPostData()/multi_param 分支在
		 * 构建时 urlencode（framework/lib/whm.lib.php:27,65），此处传入原文即可，
		 * 严禁再 rawurlencode —— 会造成 %20→%2520 双重编码，辅节点解出的
		 * nodename 与主节点 setting 不相等，同步/鉴权直接坏掉（本轮实测核对该
		 * 路径后撤回了一次错误改法）。cdn.api 内真正的 URL 拼接点在 sync()。 */
		$whmCall = new WhmCall('api/', $a);
		$whmCall->addParam('c', 'cdn');
		$whmCall->addParam('nodename', $this->setting['local_cdn_name']);
		return $whmCall;
	}

	public function updateSyncStatus($host, $status)
	{
		daocall('manynode', 'updateManynode', array(
	$host,
	array('synctime' => time(), 'syncstatus' => $status)
	));
	}

	/**
	 * 通过c_arr(一维,某个字段),从s_arr中得到二维数据
	 * @param array $s_arr
	 * @param array $c_arr
	 */
	public function getDiffArr($s_arr, $c_arr)
	{
		$v = array();

		if (!is_array($s_arr) || !is_array($c_arr) || count($c_arr) < 1) {
			return $v;
		}

		/* 低负载：原实现 O(n*m) 双层遍历（站点多时同步/列表接口放大成平方级）；
		 * 先建 name 哈希索引，再按 c_arr 顺序取回，语义与逐项比较一致。 */
		$index = array();

		foreach ($s_arr as $s) {
			if (!is_array($s) || !isset($s['name']) || !is_scalar($s['name'])) {
				continue;
			}

			$index[strval($s['name'])][] = $s;
		}

		foreach ($c_arr as $c) {
			if (!is_scalar($c)) {
				continue;
			}

			$key = strval($c);

			if (!isset($index[$key])) {
				continue;
			}

			foreach ($index[$key] as $row) {
				$v[] = $row;
			}
		}

		return $v;
	}

	/**
	 *二维数组抽出某一个字段，得到一维数组
	 * @param arr2 $arr
	 * @param int $len;
	 */
	public function arr2ToArr1($arr, $filed = 'name')
	{
		$a = array();

		if (!is_array($arr)) {
			return $a;
		}

		foreach ($arr as $ar) {
			/* 嵌套数组/对象参与 array_intersect 会触发 Array to string
			 * conversion；这里只收标量字段，非标量直接跳过。 */
			if (is_array($ar) && isset($ar[$filed]) && is_scalar($ar[$filed])) {
				$a[] = $ar[$filed];
			}
		}

		return $a;
	}

	/**
	 * 将stdclass转为数组
	 * Enter description here ...
	 * @param array $arr
	 */
	public function stdClassToArray($arr)
	{
		$ar = array();

		if (!is_array($arr)) {
			return $ar;
		}

		foreach ($arr as $a) {
			$ar[] = (array) $a;
		}

		return $ar;
	}

	/**
	 * api本节点同步流量接口，取得流量
	 */
	public function getflow($prefix = '', $revers = 0)
	{
		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'dump_flow');
		$whmCall->addParam('prefix', $prefix);
		$whmCall->addParam('revers', $revers);
		return $whm->call($whmCall, 300);
	}

	/**
	 * 将需要同步的虚拟主机，生成字符串
	 * 域名，access.xml，vhost三项
	 * access.xml内容base64编码$v['access_str']
	 * 域名则是数组$v['info']
	 * @param array $vhs
	 * @deprecated
	 */
	public function getCdnStr($vhs)
	{
		$str = '';
		$v = array();

		if (!is_array($vhs)) {
			return $v;
		}

		$info_all = daocall('vhostinfo', 'getAll', array());
		// 数据库异常时 getAll 返回 false，foreach(false) 在 PHP 8 产生告警。
		$info_all = is_array($info_all) ? $info_all : array();

		foreach ($vhs as $vh) {
			if (!is_array($vh) || !isset($vh['doc_root'], $vh['access'])) {
				continue;
			}

			$access_path = ep_doc_file($vh['doc_root'], $vh['access']);

			if ($access_path === false) {
				continue;
			}

			$access = $this->read_doc_file_b64($access_path);

			if ($access === null) {
				continue;
			}

			$vh['access_str'] = $access;

			foreach ($info_all as $info) {
				if (is_array($info) && isset($info['vhost'], $vh['name']) && $info['vhost'] == $vh['name']) {
					$vh['info'][] = $info;
				}
			}

			$v[] = $vh;
		}

		return $v;
	}

	/**
	 * 得到cdn设置
	 * host
	 * @deprecated
	 */
	public function sync($host)
	{
		/* B5（URL 差集加固）：$host 来自 crontab 参数/调用方，含空白符时
		 * 拼出的 URL 会被截断或造成请求走私，直接拒绝。
		 * 本方法剩余拼接段（?c=cdn&a=list_vh、r、s=md5）均为常量/数字/摘要，
		 * 无自由文本，无需 rawurlencode；node 参数类 URL 统一走
		 * WhmCall::addParam→buildPostData 的 urlencode（见 getWhmUrl 注释）。 */
		$host = is_scalar($host) ? strval($host) : '';

		if ($host === '' || preg_match('/\s/', $host)) {
			trigger_error('cdn.api.sync invalid host');
			return false;
		}

		if (strncasecmp($host, 'http://', 7) == 0 || strncasecmp($host, 'https://', 8) == 0) {
			$url = $host;
			$filename = 'cdn.xml';
		}
		else {
			/* $s[0] 会拼成落盘文件名（safe_dir/vh.d/<name>.xml），
			 * '/'、'\'、'..'、':'（除端口分隔）之外的字符一律拒绝，防目录穿越写出 */
			$s = explode(':', $host);

			if ($s[0] === '' || $s[0] === '.' || $s[0] === '..'
				|| preg_match('/[^A-Za-z0-9._-]/', $s[0])) {
				trigger_error('cdn.api.sync invalid host name: ' . $s[0]);
				return false;
			}

			$filename = $s[0] . '.xml';
			$scheme = (function_exists('ep_api_https_required') && ep_api_https_required()) ? 'https' : 'http';
			$url = $scheme . '://' . $host . '/api/';
		}

		$opts = array(
			'http' => array(
				'timeout' => 120,
				'header' => "Connection: close\r\n",
				/* 不跟随 30x：请求 URL 的查询串里带着 v2 签名（s/s2，按当前时间 r 计算），
				 * 若辅节点（或中间人）返回 302 到外部地址，PHP 流封装会把整条带签名
				 * 的 Location 之外的原始请求头/地址暴露给第三方（签名 = 节点 API 凭据，
				 * 可被重放），且目标主机不能被本端校验。list_vh 是固定接口，不跳转。 */
				'follow_location' => 0,
				'max_redirects' => 3,
			),
			'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
		);
		$url .= '?c=cdn&a=list_vh';
		$skey = daocall('setting', 'get', array('skey'));
		$r = time() . random_int(100000, 999999);
		$s = md5('list_vh' . $skey . $r);
		$url .= '&r=' . $r . '&s=' . $s;
		/* 手工拼接的 API 请求同样要带 v2 签名：新节点默认只接受 v2。 */
		$s2 = function_exists('ep_api_sig2') ? ep_api_sig2($skey, 'list_vh', 'cdn', $r, 'GET', array()) : '';

		if ($s2 !== '') {
			$url .= '&s2=' . $s2;
		}
		/* 最多读取 8MiB+1：被控/异常辅节点返回超大响应时不再整包读入内存；
		 * 超过上限视为非法响应直接拒绝，不回写残缺 XML。 */
		$msg = @file_get_contents($url, false, stream_context_create($opts), 0, 8388609);

		if ($msg === false || strlen($msg) > 8388608) {
			trigger_error('list_vh response too large or unreadable');
			return false;
		}

		/* 该响应会被原样写成 safe_dir/vh.d/<host>.xml 并交给 kangle 加载，
		 * 只认一个公开注释标记等于把「远端返回什么」当成可信配置：任何中间人
		 * 或被控辅节点都能附带该标记下发任意 <vh>（改 doc_root 指向 /、把域名
		 * 指到别的后端、插入 DOCTYPE 实体）。这里按结构白名单校验后再落盘。 */
		if (!$this->validateListVhResponse($msg)) {
			trigger_error('list_vh response rejected: unexpected structure');
			return false;
		}

		$md5str = md5($msg);
		$dir = $GLOBALS['safe_dir'] . 'vh.d/';

		if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
			trigger_error('cann\'t create directory ' . $dir);
			return false;
		}

		$file = $dir . $filename;

		/* 不能先删旧配置再 rename：rename 失败会让节点 vh.d 配置直接消失，
		 * 后续 kangle 重载可能整节点站点丢失。改用 ep_write_file_atomic()
		 *（唯一随机临时名 + 完整写入 + rename）：并发 sync 同一节点时不再
		 * 共用固定 <file>.tmp 互相覆盖；失败时旧配置原样保留。 */
		if (!ep_write_file_atomic($file, $msg, 0644)) {
			trigger_error('write ' . $file . ' failed');
			return false;
		}

		return true;
	}

	/**
	 * 校验辅节点返回的 vh 列表结构（白名单）。
	 *
	 * 合法形态：<vhs> 下只允许 <vh name= doc_root= status= inherit=>，
	 * <vh> 内只允许 <host dir='...'>文本</host>，根之后允许注释（标记行）。
	 * 拒绝 DOCTYPE/ENTITY：kangle 直接加载该文件，实体展开与自定义 DTD 都不该
	 * 出现在这里。结构不符即整份丢弃，旧配置文件原样保留。
	 *
	 * @param mixed $msg
	 * @return bool
	 */
	private function validateListVhResponse($msg)
	{
		if (!is_string($msg) || $msg === '' || strlen($msg) > 8388608) {
			return false;
		}

		if (strpos($msg, '<!--configfileisok-->') === false) {
			return false;
		}

		if (stripos($msg, '<!DOCTYPE') !== false || stripos($msg, '<!ENTITY') !== false) {
			return false;
		}

		$prev = libxml_use_internal_errors(true);
		$doc = new DOMDocument();
		$ok = $doc->loadXML($msg, LIBXML_NONET);
		libxml_clear_errors();
		libxml_use_internal_errors($prev);

		if (!$ok || !$doc->documentElement || $doc->documentElement->nodeName !== 'vhs') {
			return false;
		}

		$allowed = array('name', 'doc_root', 'status', 'inherit');

		foreach ($doc->documentElement->childNodes as $node) {
			if ($node->nodeType === XML_COMMENT_NODE) {
				continue;
			}

			if ($node->nodeType === XML_TEXT_NODE && trim($node->nodeValue) === '') {
				continue;
			}

			if ($node->nodeType !== XML_ELEMENT_NODE || $node->nodeName !== 'vh') {
				return false;
			}

			foreach ($node->attributes as $attr) {
				if (!in_array($attr->nodeName, $allowed, true)) {
					return false;
				}
			}

			/* 语义白名单：doc_root 必须是站点目录下的相对子目录（build_vh 恒为
			 * www），绝对路径会让 kangle 以配置里的目录为站点根对外提供文件，
			 * 例如 doc_root='/' 直接把主节点文件系统挂成站点。status/inherit
			 * 也只接受内核实际使用的取值。 */
			$docRoot = $node->getAttribute('doc_root');

			if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', $docRoot)
				|| $docRoot === '.' || $docRoot === '..') {
				return false;
			}

			if (!in_array($node->getAttribute('status'), array('0', '1'), true)) {
				return false;
			}

			if (!in_array($node->getAttribute('inherit'), array('off', 'on'), true)) {
				return false;
			}

			if (!preg_match('/^@[^\s\'"<>\\\\]{1,200}$/', $node->getAttribute('name'))) {
				return false;
			}

			foreach ($node->childNodes as $child) {
				if ($child->nodeType === XML_TEXT_NODE && trim($child->nodeValue) === '') {
					continue;
				}

				if ($child->nodeType !== XML_ELEMENT_NODE || $child->nodeName !== 'host') {
					return false;
				}

				foreach ($child->attributes as $a) {
					if ($a->nodeName !== 'dir') {
						return false;
					}
				}

				$dir = $child->getAttribute('dir');

				if (!preg_match('#^https?://#i', $dir) || strlen($dir) > 2048
					|| preg_match('/[\x00-\x20\x7f]/', $dir)) {
					return false;
				}

				$label = '';

				foreach ($child->childNodes as $t) {
					if ($t->nodeType !== XML_TEXT_NODE) {
						return false;
					}

					$label .= $t->nodeValue;
				}

				/* 域名标签必须单段合法字符：被控/异常辅节点塞入空白、引号、
				 * 换行或任意文本会被 kangle 当作额外 host 语法解析。 */
				$label = trim($label);

				if ($label === '' || strlen($label) > 255
					|| !preg_match('/^[\p{L}\p{N}*._:\[\]-]+$/uD', $label)) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 *@deprecated
	 * @param array $domain name type value
	 * @param string $mode add or del
	 */
	public function sync_vhost_domain($domain, $mode)
	{
		$nodes = daocall('manynode', 'get');

		if (!is_array($nodes) || count($nodes) <= 0) {
			// 5.1.2：未配置辅节点属正常跳过，不应与「同步失败」混淆。
			// 返回结构化结果，调用方据此展示「未启用多节点」而非无反馈。
			return array('success' => true, 'skipped' => true, 'reason' => '未配置辅节点');
		}

		$a = 'sync_cdn_domain';
		$poststr['vhost'] = getRole('vhost');
		$poststr['info'] = json_encode($domain);
		$poststr['mode'] = $mode;
		$ok = 0;
		$errors = array();

		foreach ($nodes as $node) {
			$whm = apicall('nodes', 'makeEpanelWhm', array($node['host'], $node['port'], $node['skey']));

			if (!$whm) {
				continue;
			}

			$whmCall = $this->getWhmUrl($node, $a);

			/* 配置缺失时直接 exit 会打断调用方脚本/事务并把原始文本当响应输出，
			 * 改为记录错误并中止（返回结构与成功路径一致）。 */
			if ($whmCall === false) {
				$errors[] = '本地节点名称未设置，请联系管理员';
				break;
			}

			foreach ($poststr as $k => $v) {
				$whmCall->addParam($k, $v);
			}

			$result = $whm->callEpanel($whmCall, 120);

			if (is_object($result) && method_exists($result, 'getCode') && $result->getCode() == 200) {
				$ok++;
			}
		}

		return array(
			'success' => $ok === count($nodes) && count($errors) === 0,
			'ok' => $ok,
			'total' => count($nodes),
			'errors' => $errors,
		);
	}

	/**
	 *@deprecated
	 * @param array $node
	 * @param string $vhost
	 */
	public function sync_vhost_access()
	{
		$nodes = daocall('manynode', 'get');

		if (!is_array($nodes) || count($nodes) <= 0) {
			// 5.1.2：未配置辅节点属正常跳过，不应与「同步失败」混淆。
			// 返回结构化结果，调用方据此展示「未启用多节点」而非无反馈。
			return array('success' => true, 'skipped' => true, 'reason' => '未配置辅节点');
		}

		$vhost = getRole('vhost');
		$vhost_info = daocall('vhost', 'getVhost', array($vhost));

		if (!is_array($vhost_info) || empty($vhost_info['access'])) {
			return false;
		}

		$access_file = ep_doc_file(isset($vhost_info['doc_root']) ? $vhost_info['doc_root'] : '',
			$vhost_info['access']);
		$access_b64 = ($access_file === false) ? null : $this->read_doc_file_b64($access_file);

		if ($access_b64 === null) {
			return false;
		}

		$poststr['access'] = $access_b64;
		$poststr['vhost'] = $vhost;
		$a = 'sync_cdn_access';
		$ok = 0;
		$errors = array();

		foreach ($nodes as $node) {
			$whm = apicall('nodes', 'makeEpanelWhm', array($node['host'], $node['port'], $node['skey']));

			if (!$whm) {
				continue;
			}

			$whmCall = $this->getWhmUrl($node, $a);

			if ($whmCall === false) {
				$errors[] = '本地节点名称未设置，请联系管理员';
				break;
			}

			foreach ($poststr as $k => $v) {
				$whmCall->addParam($k, $v);
			}

			$result = $whm->callEpanel($whmCall, 120);

			if (is_object($result) && method_exists($result, 'getCode') && $result->getCode() == 200) {
				$ok++;
			}
		}

		return array(
			'success' => $ok === count($nodes) && count($errors) === 0,
			'ok' => $ok,
			'total' => count($nodes),
			'errors' => $errors,
		);
	}
}

?>