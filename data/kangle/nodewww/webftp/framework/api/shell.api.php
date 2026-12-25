<?php
class ShellAPI extends API
{
	private $setting;

	public function cdn_sync($argv)
	{
		$fp = fopen('php://stdin', 'r');
		$stdin = $fp ? trim(stream_get_contents($fp, 1048576)) : '';

		if ($fp) {
			fclose($fp);
		}

		if (0 < strlen($stdin)) {
			$argv = preg_split('/\r?\n/', $stdin);
		}

		if (!is_array($argv)) {
			$argv = array();
		}

		$result = apicall('cdnPrimary', 'sync', array($argv));
		print_r($result);
	}

	/**
	 * 20120710
	 * 修改linux下,升级商业版本,会变更/vhs/kangle/etc目录权限为755的问题.这将导致php木马可以下载etc下的任何文件
	 * 该项问题已在商业版的install.sh安装中修复.为防以前版本的问题,特加此函数重新将权限改为700
	 * Enter description here ...
	 */
	public function changeEtcPermissions()
	{
		if (strncasecmp(PHP_OS, 'lin', 3) == 0) {
			if (file_exists('/vhs/kangle/etc')) {
				if (isset($this->setting['cron_count']) && $this->setting['cron_count']) {
					if ($this->setting['cron_count'] % 12 == 0) {
						exec('chmod 700 /vhs/kangle/etc');
						return NULL;
					}
				}
				else {
					exec('chmod 700 /vhs/kangle/etc');
				}
			}
		}
	}

	/**
	 *  20120710
	 * 查询数据库使用情况开关.
	 * 每天执行一次 check_db_used
	 * Enter description here ...
	 */
	public function check_db_run()
	{
		$setting = $this->setting ? $this->setting : daocall('setting', 'getAll', array());
		// getAll 只含已配置键；cron_count 首次运行前缺失，直接取值 PHP 8 报缺键告警。
		// 缺省按 null 处理：!null 为真会初始化计数，null % 288 为 0，与旧代码一致。
		$cron_count = isset($setting['cron_count']) ? $setting['cron_count'] : null;

		if (!$cron_count) {
			daocall('setting', '_setStackValue', array('cron_count', 1));
		}

		if ($cron_count % 288 == 0) {
			daocall('setting', 'add', array('check_db_count', $cron_count));
			$this->check_db_used();
		}
	}

	/**
	 * 20120710
	 * 查询数据库的使用情况,及关停空间.
	 * Enter description here ...
	 */
	public function check_db_used()
	{
		$db_status = 3;
		$dbs = daocall('vhost', 'getListvhost', array('db_use'));
		if (!is_array($dbs)) {
			return false;
		}
		if (!$dbs) {
			return true;
		}
		$dbobj = apicall('nodes', 'makeDbProduct', array('localhost'));
		if (!$dbobj || !is_array($uses = $dbobj->getAllUsed())) {
			return false;
		}

		// 重复库名不能依赖返回顺序决定站点状态，保留空值标记。
		$sizes = array();
		foreach ($uses as $row) {
			if (!isset($row['name']) || !is_string($row['name']) || $row['name'] === '') {
				continue;
			}
			$key = $row['name'];
			$sizes[$key] = !array_key_exists($key, $sizes) && isset($row['size']) ? $row['size'] : null;
		}
		unset($uses);
		foreach ($dbs as $db) {
			if (!isset($db['name'], $db['status'], $db['db_quota']) || !is_string($db['name']) || $db['name'] === ''
				|| !in_array($db['status'], array(0, '0', 3, '3'), true)
				|| !is_numeric($db['db_quota']) || !is_finite((float)$db['db_quota']) || $db['db_quota'] < 0) {
				continue;
			}
			$name = isset($db['db_name']) && $db['db_name'] !== '' ? $db['db_name'] : $db['name'];
			if (!is_string($name) || !isset($sizes[$name]) || !is_numeric($sizes[$name])
				|| !is_finite((float)$sizes[$name]) || $sizes[$name] < 0) {
				continue;
			}

			$used = $sizes[$name] / 1048576;
			if ($used > $db['db_quota']) {
				echo $db['db_quota'] . '<' . $used . '<br>';
				if ((string)$db['status'] !== '0') {
					continue;
				}
				$target = $db_status;
				$message = 'Pause vhost =';
			}
			elseif ((string)$db['status'] === (string)$db_status) {
				$target = 0;
				$message = 'Reopen vhost = ';
			}
			else {
				continue;
			}

			// 写库失败仍打印成功时，运维日志会误以为站点已按配额关停。
			$ok = apicall('vhost', 'changeStatus', array('localhost', $db['name'], $target));
			echo $message . $db['name'] . ($ok ? '' : ' failed') . '<br>';
		}
	}

	private function build_vh($vh)
	{
		// CLI（framework/shell.php 由 cron 拉起）没有 SERVER_NAME：原实现直接读取
		// 产生 Undefined array key 告警，并把 null 传给 gethostbyname（PHP 8.1 起弃用）。
		$self_host = isset($_SERVER['SERVER_NAME']) ? strval($_SERVER['SERVER_NAME']) : strval(gethostname());

		if ($self_host === '') {
			$self_host = 'localhost';
		}

		$self_ip = gethostbyname($self_host);
		// local_cdn_name 为可选配置，getAll 缺键时直接取值 PHP 8 告警；缺省空串，
		// 后续 !$local_name 回退到本机 IP，与旧代码 null 行为一致。
		$local_name = isset($this->setting['local_cdn_name']) ? $this->setting['local_cdn_name'] : '';

		if (!$local_name) {
			$local_name = $self_ip;
		}

		$domains = daocall('vhostinfo', 'getDomain', array($vh['name']));
		// 节点名 / 站点名 / 域名 / 目录都会拼进 kangle XML：历史脏数据或未来
		// 放宽的命名规则可能带引号，未转义即可闭合属性注入额外配置。
		$node_name = apicall('utils', 'xmlencode', array(strval($local_name)));
		$vh_name = apicall('utils', 'xmlencode', array(strval($vh['name'])));
		$vh_status = intval($vh['status']);
		$str = '<vh name=\'@' . $node_name . ':' . $vh_name . '\' doc_root=\'www\' status=\'' . $vh_status . "' inherit='off'>\n";

		if (is_array($domains)) {
			foreach ($domains as $domain) {
				$value = $domain['value'];

				if (strncasecmp($value, 'http://', 7) != 0) {
					$value = 'http://' . $self_ip . '/';
				}

				$str .= '	<host dir=\'' . apicall('utils', 'xmlencode', array(strval($value)))
					. '\'>' . apicall('utils', 'xmlencode', array(strval($domain['name']))) . "</host>\n";
			}
		}

		$str .= "</vh>\n";
		return $str;
	}

	public function list_cdn_vh()
	{
		$vhs = daocall('vhost', 'listVhost', array(null));
		$str = "<vhs>\n";

		// listVhost 查询失败返回 false，foreach(false) 在 PHP 8 告警。
		$vhs = is_array($vhs) ? $vhs : array();
		foreach ($vhs as $vh) {
			$result_str = $this->build_vh($vh);
			$str .= $result_str;
		}

		$str .= "</vhs>\n";
		$str .= "<!--configfileisok-->\n";
		$cdnstr['msg'] = $str;
		return $cdnstr;
	}

	public function sync_expire()
	{
		$vhosts = daocall('vhost', 'ListByExpiretime', array(0));

		if ($vhosts) {
			foreach ($vhosts as $vhost) {
				if (!($return = apicall('vhost', 'changeStatus', array('localhost', $vhost['name'], 1)))) {
					echo 'sync_expire ';
					echo $vhost['name'] . " failed<---sync failed--->\r\n";
					continue;
				}

				echo 'sync_expire ';
				echo $vhost['name'] . " success\r\n";
			}
		}

		echo "nothing vhost need sync_expire\r\n";
	}

	/**
	 * 超流量关停
	 * Enter description here ...
	 */
	public function check_flow()
	{
		echo "check flow start......\r\n";

		if ($this->setting == null) {
			$this->setting = daocall('setting', 'getAll', array());
		}

		// kangle_type 仅在登录时写入，全新安装/CLI 定时任务首次运行前缺失，直接
		// 取值 PHP 8 告警；缺省视为非商业版直接返回，与旧代码 null != 'enterprise' 一致。
		if (!isset($this->setting['kangle_type']) || $this->setting['kangle_type'] != 'enterprise') {
			return true;
		}

		$list_vhosts = daocall('vhost', 'getListvhost', array('flow_limit'));

		if (!is_array($list_vhosts) || !$list_vhosts) {
			return true;
		}

		$t = date('Ym');
		$list_flows = apicall('flow', 'getListflow', array('flow_month', $t));

		if (!is_array($list_flows)) {
			return true;
		}

		/* 低负载：上面已一次取出本月全部站点流量，且字段口径与
		 * getMonthFlow() 相同（flow 均为 flow/1024）。原实现又在循环内逐站点
		 * 调 getMonthFlow()，造成 N 次 SQLite 查询并让本次已取结果闲置。
		 * 先按 name 建索引，循环内 O(1) 查表，查询次数从 N+1 降为 1。 */
		$flow_by_name = array();

		foreach ($list_flows as $rate_row) {
			if (is_array($rate_row) && isset($rate_row['name']) && is_scalar($rate_row['name'])) {
				$flow_by_name[strval($rate_row['name'])] = array_key_exists('flow', $rate_row) ? $rate_row['flow'] : 0;
			}
		}

		$flow_stop_status = 2;

		foreach ($list_vhosts as $list_vhost) {
			if (!is_array($list_vhost)) {
				continue;
			}

			$vh_name = isset($list_vhost['name']) && is_scalar($list_vhost['name'])
				? strval($list_vhost['name']) : '';
			if (!isset($list_vhost['status'], $list_vhost['flow_limit'])
				|| !in_array($list_vhost['status'], array(0, '0', 2, '2'), true)) {
				continue;
			}
			$limit = $list_vhost['flow_limit'];
			if ((!is_int($limit) && !is_string($limit)) || (string)(int)$limit !== (string)$limit || (int)$limit < 0) {
				continue;
			}
			$vh_status = (int)$list_vhost['status'];
			$flow_limit = (int)$limit;

			// 流量查询失败/无该站点记录时跳过：原实现把非数组按 0 流量走
			// 「恢复」分支，会把因超流量被关停的站点重新放开。
			if ($vh_name === '' || !isset($flow_by_name[$vh_name])) {
				echo 'getMonthFlow ' . $vh_name . " failed, skip\r\n";
				continue;
			}

			$flow = $flow_by_name[$vh_name];
			if (!is_numeric($flow) || !is_finite((float)$flow) || $flow < 0) {
				echo 'getMonthFlow ' . $vh_name . " failed, skip\r\n";
				continue;
			}
			$month_flow = $flow / 1024;

			if (0 < $flow_limit && $flow_limit * 1024 <= $month_flow) {
				if ($vh_status == 0) {
					// 关停失败仍输出 successfuly，日志会掩盖超流量站点未关停的事实。
					if (apicall('vhost', 'changeStatus', array('localhost', $vh_name, $flow_stop_status))) {
						echo 'change ' . $vh_name . " status successfuly\r\n";
					}
					else {
						echo 'change ' . $vh_name . " status failed\r\n";
					}
				}
			}
			else {
				if ($vh_status == $flow_stop_status) {
					if (!apicall('vhost', 'changeStatus', array('localhost', $vh_name, 0))) {
						echo 'reopen ' . $vh_name . " failed\r\n";
					}
				}
			}
		}

		echo "check flow stop......\r\n";
	}

	/**
	 * 远程调用
	 * 将本节点的cdn设置在取得辅节点流量时，post过去。
	 * 主节点同步所有主机的流量,后台shell执行流量统计
	 */
	public function sync_flow()
	{
		daocall('setting', '_setStackValue', array('cron_count', 1));
		$setting = daocall('setting', 'getAll', array());
		$this->setting = $setting;
		$t = date('YmdH', time());
		$month = substr($t, 0, 6);
		$day = substr($t, 0, 8);
		$hour = $t;
		$nodes = daocall('manynode', 'get');
		$dbname = 'global.db';
		apicall('cdnPrimary', 'sync_all');
		$this->sync_expire();
		$this->check_flow();
		$this->check_db_run();
		$this->backup();
		$this->changeEtcPermissions();
	}

	/**
	 * 主节点远程调用辅节点,得到辅节点流量
	 * $node ip
	 * @param  $node
	 * @param  $t
	 *
	 */
	public function sync_host_flow($node, $t, $month, $day, $hour, $poststr)
	{
		$opts = array(
			'http' => array(
				'timeout' => 120,
				'method' => 'POST',
				'content' => http_build_query($poststr, '', '&'),
				/* 不跟随 30x：请求 URL 带 v2 签名（s/s2），被控辅节点或中间人
				 * 返回 302 到外部地址时不应把签名请求转发/暴露给第三方主机。 */
				'follow_location' => 0,
				'max_redirects' => 3,
			),
			'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
		);
		$node_name = (is_array($node) && isset($node['name']) && is_scalar($node['name']))
			? strval($node['name']) : '';
		daocall('manynode', 'updateManynode', array(
	$node_name,
	array('synctime' => time(), 'syncstatus' => 0)
	));
		$scheme = (function_exists('ep_api_https_required') && ep_api_https_required()) ? 'https' : 'http';
		/* IPv6 节点必须包成 [addr]，否则 http://2001:db8::1:3312/ 无法解析，
		 * 整轮流量同步会静默失败（与 makeEpanelWhm() 同口径）。 */
		$host = isset($node['host']) ? strval($node['host']) : '';

		if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			$host = '[' . $host . ']';
		}

		/* 节点 host 来自管理端/数据库，会拼进 URL 主机位；拒绝空白、路径、
		 * 用户信息等可造成 URL 注入的字符（IPv4/域名与 [IPv6] 字面量放行）。 */
		if (!preg_match('/^(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._-]+)$/', $host)) {
			echo "sync_host_flow invalid host\r\n";
			return false;
		}

		$url = $scheme . '://' . $host . ':' . intval(isset($node['port']) ? $node['port'] : 0) . '/api/?c=cdn&a=getflow';
		$setting = daocall('setting', 'getAll', array());
		$skey = (is_array($node) && isset($node['skey']) && is_scalar($node['skey'])) ? strval($node['skey']) : '';

		if (!$skey) {
			// skey 为可选配置，getAll 缺键时直接取值 PHP 8 告警；缺省空串参与 md5，
			// 与旧代码 null 拼接为空串的结果一致。
			$skey = isset($this->setting['skey']) ? $this->setting['skey'] : '';
		}

		// getAll 只含已配置键，local_cdn_name 未配置时 PHP 8 报缺键告警。
		$nodename = isset($setting['local_cdn_name']) ? $setting['local_cdn_name'] : '';
		// 节点名可能含空格/&/#，不编码会截断查询串或改变参数。
		$url .= '&nodename=' . urlencode(strval($nodename));
		$r = time() . (function_exists('random_int') ? random_int(100000, 999999) : rand());
		$s = md5('getflow' . $skey . $r);
		$url .= '&r=' . $r . '&s=' . $s;
		/* 新节点默认只接受 v2：手工拼接的 URL 也要签上参数。 */
		$s2 = function_exists('ep_api_sig2')
			? ep_api_sig2($skey, 'getflow', 'cdn', $r, 'GET', array('nodename' => strval($nodename)))
			: '';

		if ($s2 !== '') {
			$url .= '&s2=' . $s2;
		}
		/* 不再把带 r/s/s2 签名参数的完整 URL 打到 cron/日志 stdout：
		 * 读到日志的人可据此重放 getflow 请求。只输出脱敏后的主机与节点。 */
		echo 'url=' . $scheme . '://' . $host . ':' . intval(isset($node['port']) ? $node['port'] : 0) . " (signed)\r\n";
		/* 最多读取 8MiB+1：异常/被控辅节点返回超大响应时不再整包读入内存。 */
		$result = @file_get_contents($url, false, stream_context_create($opts), 0, 8388609);

		if (!$result || strlen($result) > 8388608) {
			echo "sync_host_flow not result\r\n";
			return false;
		}

		daocall('manynode', 'updateManynode', array(
	$node_name,
	array('synctime' => time(), 'syncstatus' => 1)
	));
		$flow = explode('=200|', $result);

		if (!isset($flow[1])) {
			echo "sync_host_flow not flow payload\r\n";
			return false;
		}

		$lines = explode("\n", $flow[1]);

		if (count($lines) === 0) {
			echo "sync_host_flow not flow to lines\r\n";
			return false;
		}

		$this->insert_flow($lines, $hour, $day, $month, 'global.db');
		return true;
	}

	/**
	 * 由于一个节点可能是多个主节点的辅节点，并且它还可能是主节点
	 * 本节点作辅节点时，主机名字同步过来是@打头，所以传入@查询辅节点的账号名。存储本地的流量，用于辅节点的流量查询
	 * 主节点存储一份流量global.db，辅节点自已再存储一份flow.db。
	 * @param $db_name
	 * 如果是主节点，则写入到global.db，如果辅节点，则写入到flow.db
	 * @param #db_name2
	 * @param $prefix
	 * 如果是作主节点，主节点的虚拟主机名字没有@打头，则为空，如果是辅节点，则要传入@
	 * @param $revers 0翻转prefix,1为翻转不是prefix,1为取本机时使用
	 */
	public function sync_localhost_flow($db_name, $db_name2, $prefix, $revers = 0)
	{
		$t = date('YmdH', time());
		$month = substr($t, 0, 6);
		$day = substr($t, 0, 8);
		$hour = $t;
		$result = apicall('cdn', 'getFlow', array($prefix, $revers));

		if (!$result) {
			echo "sync_host_flow not result\r\n";
			return false;
		}

		$flows = (string) $result->get('flow', 0);
		$lines = explode("\n", $flows);
		$this->insert_flow($lines, $hour, $day, $month, $db_name);

		if ($db_name2) {
			$this->insert_flow($lines, $hour, $day, $month, $db_name2);
		}

		return true;
	}

	/**
	 * 插入数据库
	 * @param $lines array() dump_flow 输出：name\tflow\tcount
	 * @param $hour
	 * @param $day
	 * @param $month
	 * @param $db_name global.db || flow.db
	 */
	private function insert_flow($lines, $hour, $day, $month, $db_name)
	{
		if (!is_array($lines) || count($lines) === 0) {
			return true;
		}

		load_lib('pub:flow');
		$flowobj = new flow($db_name);
		$pdo = $flowobj->getPdo();

		/* 流量批量写入同一事务：避免每行/每表单独提交反复刷 WAL 与占写锁，
		 * 同一轮统计失败时整体回滚，不再留下半轮计数。 */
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

				if ($name[0] === '@' && strpos($name, ':') !== false) {
					$s = explode(':', $name, 2);
					$name = trim($s[1]);
				}

				if ($name === '') {
					continue;
				}

				$flow = intval($item[1]);
				echo $name . ' flow=' . $flow . ' db_name=' . $db_name . "\n";

				if ($flowobj->addFlow('flow_hour', $name, $hour, $flow) === false
					|| $flowobj->addFlow('flow_day', $name, $day, $flow) === false
					|| $flowobj->addFlow('flow_month', $name, $month, $flow) === false) {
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
	 * 重建本节点所有网站
	 */
	public function sync_all_vhost()
	{
		$vhs = daocall('vhost', 'listVhost', array());

		if (!is_array($vhs)) {
			echo "Nothing vhosts need sync\r\n";
			return false;
		}

		/* 汇总结果：任一站点同步失败都必须反映到返回值，否则 shell.php 以 0
		 * 退出，证书续期脚本会误判 kangle 已重载成功。 */
		$ok = true;

		foreach ($vhs as $vh) {
			if (apicall('vhost', 'resync', array($vh['name']))) {
				echo 'sync  ' . $vh['name'] . "  success\n";
			}
			else {
				echo 'sync  ' . $vh['name'] . "  failed\n";
				$ok = false;
			}
		}

		return $ok;
	}

	public function restore($params)
	{
		// Only an omitted site selects a full restore; never widen a malformed request.
		if (!is_array($params) || !isset($params[0]) || !is_string($params[0]) || trim($params[0]) === '') {
			return false;
		}
		$site = null;
		if (count($params) !== 1) {
			if (count($params) !== 2 || !isset($params[1]) || !is_string($params[1])
				|| trim($params[1]) === '' || trim($params[1]) === '0') {
				return false;
			}
			$site = $params[1];
		}
		return apicall('restore', 'restore', array($params[0], $site));
	}

	public function backup($argv = null)
	{
		return apicall('backup', 'backup', array($argv));
	}

	public function cron_add()
	{
		return apicall('cron', 'install_system_cron', array());
	}

	/**
	 * whm shell调用
	 * @param $call
	 * @param $attr
	 * @return WhmResult
	 */
	public function whmshell($call, $vh, $attr = array())
	{
		/* $call 会进入 shell.whm 模板名、$vh 与 $attr 值都是 ${url:...} 文本替换，
		 * 含单引号/空格/$() 等元字符即可逃逸引号在节点上以 root 执行命令。
		 * 收敛到已知模板名与安全站点名，并对属性键名/字符做白名单校验。 */
		$call = is_scalar($call) ? strval($call) : '';

		if ($call === '') {
			return false;
		}

		if (!preg_match('/^[a-z0-9_]{1,32}$/', $call)) {
			return false;
		}

		if ($vh !== null && $vh !== '') {
			/* 站点名来自数据库/请求，可能含 Unicode、@ 等（面板允许的合法站点名
			 * 不止 ASCII）；只拒绝「显然会被 shell 模板当作语法」的字符：控制
			 * 字符、空白、引号、$、反引号、反斜杠、; & | < > 与 .. 路径穿越，
			 * 不收紧到 ASCII 白名单，避免误拒合法站点。 */
			$vh = is_scalar($vh) ? strval($vh) : '';

			if ($vh === '' || strlen($vh) > 255 || strpos($vh, '..') !== false
				|| preg_match('/[\x00-\x20\x7f\'"`$\\\\;&|<>]/', $vh)) {
				return false;
			}
		}

		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('shell.whm', $call);

		if ($vh) {
			$whmCall->addParam('vh', $vh);
		}

		if (is_array($attr)) {
			foreach ($attr as $k => $v) {
				/* 键名只允许 [a-z0-9_]；值允许路径/密码等可打印 ASCII，
				 * 但拒绝可闭合单引号的元字符（$ ' " ` 换行 等）。
				 * 数组/对象值降级为空串（与 WhmCall::addParam 原口径一致）。 */
				if (!is_string($k) || !preg_match('/^[a-z0-9_]{1,32}$/', $k)) {
					return false;
				}

				if (is_scalar($v)) {
					$v = strval($v);

					if (preg_match('/[\x00-\x1f\x7f\'"`$\\\\]/', $v)) {
						return false;
					}
				}

				$whmCall->addParam($k, $v);
			}
		}

		return $whm->call($whmCall);
	}

	/**
	 *
	 * 查询whm shell
	 * @param  $session
	 * @param  $vh
	 */
	public function query($session, $vh)
	{
		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('shell.whm', 'query');

		if ($vh) {
			$whmCall->addParam('vh', $vh);
		}

		$whmCall->addParam('session', $session);
		return $whm->call($whmCall);
	}

	/**
	 * 中止一个 WHM shell 会话
	 * @param $session
	 * @param $vhost
	 */
	public function terminate($session, $vh)
	{
		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('shell.whm', 'terminate');

		if ($vh) {
			$whmCall->addParam('vh', $vh);
		}

		$whmCall->addParam('session', $session);
		return $whm->call($whmCall);
	}
}

?>