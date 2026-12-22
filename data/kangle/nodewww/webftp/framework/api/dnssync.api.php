<?php
class DnssyncAPI extends API
{
	private $bind_dir = '/vhs/bind/';
	private $ip_file = '/vhs/bind/etc/ip.conf';
	private $sync_host = 'https://www.kanglesoft.com/dns';

	public function syncViewAndIp()
	{
		$url = $this->sync_host . '/sync_ep_dns.php';
		$dns_sync_number = daocall('setting', 'get', array('dns_sync_number'));

		if (!$dns_sync_number) {
			$dns_sync_number = 0;
		}

		$post_arr['number'] = $dns_sync_number;
		$post_arr['ep_version'] = NEXPANEL_VERSION;
		$response = ep_safe_http_request($url, true, null, null, array(
			'method' => 'POST',
			'timeout' => 8,
			'headers' => array('Content-Type: application/x-www-form-urlencoded'),
			'body' => http_build_query($post_arr),
		));
		$result = is_array($response) && $response['code'] === 0 ? $response['body'] : false;

		if ($result === false) {
			trigger_error('网络错误 ' . $url);
			return false;
		}

		if (trim($result) == '') {
			trigger_error('DNS 同步返回空响应');
			return false;
		}

		$json = json_decode($result, true);

		if (!is_array($json)) {
			trigger_error('DNS 同步返回非法 JSON');
			return false;
		}

		if (intval(isset($json['status']) ? $json['status'] : 0) == 200) {
			if (!empty($json['view'])) {
				/* 外部同步数据的 name/key 会进入 named.conf 与 zone 路径。
				 * 必须在删除旧线路之前整体校验：原实现先 viewsDel()
				 * 再逐条 viewsAdd()，一条非法数据或一次写库失败就会把本机全部
				 * DNS 线路清空，且非法 name/key 落库后让 bindInit 永久失败。 */
				$views = $this->filterSyncViews($json['view']);

				if ($views === false) {
					trigger_error('DNS view 数据非法，已拒绝导入');
					return false;
				}

				/* 单事务原子替换：delete 与逐条 insert 任一步失败整体回滚，
				 * 不再出现「旧线路已清空/只导入一半」的半套 DNS 配置。 */
				if (!daocall('views', 'viewsReplace', array($views))) {
					trigger_error('数据库无法原子更新 view');
					return false;
				}
			}

			if (!empty($json['ip'])) {
				if (!is_string($json['ip'])) {
					trigger_error('DNS ip 字段格式错误');
					return false;
				}

				if (!$this->write_ip_conf($json['ip'])) {
					return false;
				}
			}
		}

		if (isset($json['number']) && is_numeric($json['number'])) {
			// 原实现忽略写入结果仍返回成功：同步序号未落库，下次仍带旧序号
			// 重复拉取同一批记录，外部同步状态与本地记录脱节。
			if (!daocall('setting', 'add', array('dns_sync_number', intval($json['number'])))) {
				trigger_error('无法保存 DNS 同步序号');
				return false;
			}
		}

		return true;
	}

	/**
	 * 校验并规范化外部同步的线路列表
	 *
	 * name 必填且符合线路名白名单；key 允许为空（由 rundViewKey 后续生成），
	 * 非空时必须是标准 Base64。任一字段非法即整体拒绝，绝不部分导入。
	 *
	 * @param  mixed $views
	 * @return array|false
	 */
	private function filterSyncViews($views)
	{
		if (!is_array($views)) {
			return false;
		}

		$out = array();

		foreach ($views as $view) {
			if (!is_array($view)) {
				return false;
			}

			$name = isset($view['name']) && is_string($view['name']) ? $view['name'] : '';
			$key = isset($view['key']) && is_string($view['key']) ? $view['key'] : '';

			if (!ep_dns_view_name_valid($name)) {
				return false;
			}

			if ($key !== '' && !ep_dns_view_key_valid($key)) {
				return false;
			}

			$view['name'] = $name;
			$view['key'] = $key;
			$out[] = $view;
		}

		return $out;
	}

	/**
	 * 原子写入 ip.conf：临时文件 → checkConf 校验 → rename。
	 */
	private function write_ip_conf($content)
	{
		$content = strval($content);

		if (strlen($content) > 2097152) {
			trigger_error('ip.conf 内容过大，已拒绝');
			return false;
		}

		$dir = dirname($this->ip_file);

		if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
			trigger_error('无法创建 bind 配置目录: ' . $dir);
			return false;
		}

		/* 原子写：随机临时名 + 拒绝预置软链 + 'xb' 独占创建 + 分块写满校验，
		 * 再经 checkConf 语法校验后 rename。tempnam() 不拒绝软链，也不独占；
		 * 单次 file_put_contents 短写（磁盘满）会被当成写成功继续发布残缺 ip.conf。 */
		$rand = (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
		$tmp = $dir . '/.ipconf.' . getmypid() . '.' . $rand;

		if (@is_link($tmp)) {
			trigger_error('ip.conf 临时文件为符号链接，已拒绝写入');
			return false;
		}

		$fp = @fopen($tmp, 'xb');

		if ($fp === false) {
			trigger_error('无法创建 ip.conf 临时文件');
			return false;
		}

		$len = strlen($content);
		$off = 0;

		while ($off < $len) {
			$n = @fwrite($fp, substr($content, $off, 8192));

			if ($n === false || $n === 0) {
				break;
			}

			$off += $n;
		}

		$flushed = @fflush($fp);
		$closed = @fclose($fp);

		if ($off !== $len || !$flushed || !$closed) {
			@unlink($tmp);
			trigger_error('无法写入 ip.conf 临时文件');
			return false;
		}

		@chmod($tmp, 0644);
		$check = apicall('bind', 'checkConf', array($tmp));

		if ($check !== true) {
			@unlink($tmp);

			if (is_array($check)) {
				trigger_error(@implode(' ', $check));
			}
			else if ($check !== false) {
				trigger_error(strval($check));
			}

			return false;
		}

		if (!@rename($tmp, $this->ip_file)) {
			@unlink($tmp);
			trigger_error('无法替换 ip.conf');
			return false;
		}

		return true;
	}

	public function getVersion()
	{
		$url = $this->sync_host . '/get_version.php';
		$response = ep_safe_http_request($url, true, null, null, array('timeout' => 8));
		$result = is_array($response) && $response['code'] === 0 ? $response['body'] : false;

		if ($result === false) {
			$json['code'] = 500;
			$json['error'] = '查询同步版本信息出错';
			return $json;
		}

		$result = json_decode($result, true);

		if (!is_array($result) || !isset($result['version']) || !is_numeric($result['version'])) {
			$json['code'] = 500;
			$json['error'] = '同步服务返回格式错误';
			return $json;
		}

		if (intval($result['version']) == 0) {
			$json['code'] = 200;
			return $json;
		}

		$local_ver = daocall('setting', 'get', array('dns_sync_number'));

		if (!$local_ver || $local_ver < $result['version']) {
			$json['code'] = 200;
			return $json;
		}

		if ($local_ver == $result['version']) {
			$json['code'] = 400;
			$json['error'] = '已经是最新版本，不再需要更新';
		}
		else {
			$json['code'] = 400;
			$json['error'] = '本地版本高于远端';
		}

		return $json;
	}

	public function syncAllNOdeDns()
	{
		$nodes = daocall('slaves', 'slavesGet', array());

		if (!is_array($nodes) || count($nodes) <= 0) {
			return true;
		}

		/* 多节点逐个同步并收集失败：原实现首个失败即 return，后面节点全被
		 * 跳过，集群部分节点长期停留旧记录（高并发下缩扩容更易触发）。
		 * 全部尝试完，任一失败返回 false 供上层告警。 */
		$ok = true;

		foreach ($nodes as $node) {
			if (!$this->syncNodeDns($node)) {
				$ok = false;
			}
		}

		return $ok;
	}

	public function syncNodeDns($node)
	{
		$whm = apicall('nodes', 'makeEpanelWhm', array($node['slave'], '3312', $node['skey']));

		if (!$whm) {
			trigger_error('make whm faile:' . $node['slave']);
			return false;
		}

		$a = 'sync_record';
		$whmCall = $this->getWhmUrl($a);
		$info['domains'] = daocall('domains', 'domainList', array());

		if (!is_array($info['domains'])) {
			trigger_error('读取域名列表失败，终止从节点同步');
			return false;
		}

		/* 空数组也必须下发：主节点删除最后一个域名后，从节点需要把 named.conf
		 * 重写为不含 zone 的配置并 reload，否则已删除域名在从节点继续解析。 */
		$info = base64_encode(json_encode($info));
		$whmCall->addParam('info', $info);
		$result = $whm->callEpanel($whmCall, 5);
		if (!$result || $result->getCode() != 200) {
			if ($result) {
				/* WhmResult 是对象而非数组：PHP 8 下 implode(' ', $object)
				 * 抛 TypeError（@ 抑制不了），从节点返回非 200 时本应
				 * 「记录日志并返回 false」的分支会把整个请求打成 500。 */
				trigger_error('dnssync sync_record failed: '
					. $this->resultLogText($result) . ' line ' . 145);
			}

			return false;
		}

		return true;
	}

	public function syncAllInit()
	{
		$views = daocall('views', 'viewsList', array());
		$nodes = daocall('slaves', 'slavesGet', array());

		if (!is_array($views)) {
			$views = array();
		}

		if (!is_array($nodes) || count($nodes) <= 0) {
			return true;
		}

		$ok = true;

		foreach ($nodes as $node) {
			if (!$this->syncNodeInit($node, $views)) {
				$ok = false;
			}
		}

		return $ok;
	}

	private function syncNodeInit($node, $views)
	{
		$whm = apicall('nodes', 'makeEpanelWhm', array($node['slave'], '3312', $node['skey']));

		if (!$whm) {
			trigger_error('whm is make failed line ' . 169);
			return false;
		}

		$a = 'sync_init';
		$whmCall = $this->getWhmUrl($a);
		$info['views'] = $views;

		if (file_exists($this->ip_file)) {
			/* ip.conf 只应下发「本机公网 IP 文本」：原实现把整份文件原样
			 * 发给从节点，若文件被追加注释/配置指令或超大内容，会污染
			 * 从节点的 ip.conf 并导致 named 重载失败。这里只取首个合法
			 * IP 字面量，非法/空则不下发。 */
			$ip_raw = @file_get_contents($this->ip_file);
			$ip_lines = is_string($ip_raw) ? preg_split('/[\r\n]+/', $ip_raw) : array();
			$ip_pick = '';

			foreach ((array) $ip_lines as $line) {
				$line = trim((string) $line);

				if ($line !== '' && filter_var($line, FILTER_VALIDATE_IP)) {
					$ip_pick = $line;
					break;
				}
			}

			if ($ip_pick !== '') {
				$info['ip'] = $ip_pick;
			}
		}

		$info = base64_encode(json_encode($info));
		$whmCall->addParam('info', $info);
		$result = $whm->callEpanel($whmCall, 10);

		if (!$result) {
			trigger_error('make epanel call is false');
			return false;
		}

		if ($result->getCode() != 200) {
			trigger_error('dnssync sync_init failed: ' . $this->resultLogText($result));
			return false;
		}

		return true;
	}

	/**
	 * 把 WHM 结果安全地转成日志文本。
	 *
	 * WhmResult 是对象（内部 result 为嵌套数组/SimpleXMLElement），不能直接
	 * 交给 implode()。这里统一取 getResult() 再 JSON 化，取不到时退回状态码，
	 * 任何情况下都只产生字符串，不会因日志分支抛 TypeError。
	 *
	 * @param mixed $result
	 * @return string
	 */
	private function resultLogText($result)
	{
		if (!is_object($result) || !method_exists($result, 'getResult')) {
			return is_scalar($result) ? strval($result) : '';
		}

		$dump = json_encode($result->getResult(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

		if ($dump === false) {
			return 'status=' . (method_exists($result, 'getCode') ? $result->getCode() : '');
		}

		return $dump;
	}

	private function getWhmUrl($a)
	{
		$whmCall = new WhmCall('api/', $a);
		$whmCall->addParam('c', 'dns');
		$whmCall->addParam('t', time());
		return $whmCall;
	}

	public function test_dns($node)
	{
		/* 节点主机白名单：test_dns 会用 host 拼 WHM 地址并发带 skey 的请求。
		 * 调用方应已收敛，这里兜底拒绝路径/空白/云元数据地址，防止任意
		 * 主机被拼进 URL。同时兼容 host/slave 两种调用键（syncNodeDns 用
		 * slave，list 页用 host），统一取其一。 */
		if (is_array($node)) {
			$raw_host = isset($node['host']) ? $node['host'] : (isset($node['slave']) ? $node['slave'] : '');
			$h = is_scalar($raw_host) ? trim(strval($raw_host)) : '';
			$h = trim($h, '[]');

			if ($h === '' || !preg_match('/^[A-Za-z0-9._:-]+$/', $h) || strpos($h, '..') !== false
				|| (function_exists('ep_is_admin_http_url') && !ep_is_admin_http_url('http://' . $h . '/'))) {
				trigger_error('test_dns host invalid');
				return false;
			}

			$node['host'] = $h;
		}

		$a = 'test_dns';
		$whm = apicall('nodes', 'makeEpanelWhm', array($node['host'], 3312, $node['skey']));

		if (!$whm) {
			trigger_error('make whm is failed');
			return false;
		}

		$whmCall = $this->getWhmUrl($a);

		if ($whmCall === false) {
			trigger_error('whmcall is make error');
			return false;
		}

		$result = $whm->callEpanel($whmCall, 10);

		if ($result === false) {
			trigger_error('make epanel call is false');
			return false;
		}

		return $result;
	}
}

?>