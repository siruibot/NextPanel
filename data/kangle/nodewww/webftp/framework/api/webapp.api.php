<?php
class WebappAPI extends API
{
	// 远端 Whm 交互失败时写入错误信息。未声明会在 PHP 8.2+ 触发
	// "Creation of dynamic property" 弃用告警（getInfo 的失败分支必走）。
	public $err_msg = '';

	public function getDomainInfo($vhost)
	{
		$node = apicall('vhost', 'getNode', array($vhost));

		if (!$node) {
			return false;
		}

		$whm = apicall('nodes', 'makeWhm', array($node));

		// 节点配置缺失时 makeWhm() 返回 false，直接 ->call() 在 PHP 8 致命。
		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'info_domain');
		$whmCall->addParam('name', $vhost);
		return $whm->call($whmCall, 10);
	}

	public function getPhyDir($vhost, $domain, $dir)
	{
		$domain = is_scalar($domain) ? strval($domain) : '';
		$dir = is_scalar($dir) ? strval($dir) : '';
		$node = apicall('vhost', 'getNode', array($vhost));

		if (!$node) {
			return false;
		}

		$whm = apicall('nodes', 'makeWhm', array($node));

		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'info_vh');
		$whmCall->addParam('name', $vhost);
		$result = $whm->call($whmCall, 10);

		if (!$result) {
			return false;
		}

		$add_dir = $result->get('add_dir');
		$add_dir = is_scalar($add_dir) ? strval($add_dir) : '';
		// get() 在节点缺失时返回 false，直接 explode() 会拿到 bool；
		// 统一转成字符串再拆分，避免 PHP 8 类型告警污染 JSON/XML 响应。
		$hosts = (string) $result->get('host');
		$host = explode("\n", $hosts);
		$finded = false;

		foreach ($host as $h) {
			$hi = explode('|', $h);

			// 远端 host 行格式为「域名|目录」；缺分隔符时 $hi[1] 未定义，
			// PHP 8 读未定义下标会告警，且 $subdir 为空会让安装目录算错。
			if (isset($hi[0]) && trim($hi[0]) !== '' && trim($hi[0]) == $domain) {
				$finded = true;
				$subdir = isset($hi[1]) ? $hi[1] : '';
				break;
			}
		}

		if (!$finded) {
			return false;
		}

		$phy_dir = $subdir . $add_dir;

		// $dir 可能为空串：$dir[0] 在 PHP 8 会告警「Uninitialized string offset」。
		if ($dir !== '' && substr($dir, 0, 1) != '/') {
			$phy_dir .= '/';
		}

		$phy_dir .= $dir;
		return $phy_dir;
	}

	public function getInfo($appid)
	{
		/* 该元数据决定「下载哪个包、用哪个 md5 校验」，必须走 TLS：明文 HTTP 下
		 * 中间人可同时替换 url 与 md5，节点拿被篡改的摘要校验被篡改的包，等于
		 * 没有校验。地址统一由 ep_webapp_store_host() 归一化，含协议/路径的
		 * 配置直接判非法，不退回明文。 */
		$store = ep_webapp_store_host(daocall('setting', 'get', array('webapp_url')));

		if ($store === '') {
			$this->err_msg = 'invalid webapp store host';
			return false;
		}

		// appid 来自请求：不编码时 & / # 会截断查询串，请求到错误的远端动作。
		$appid = is_scalar($appid) ? strval($appid) : '';
		$url = 'https://' . $store . '/admin/?c=webapp&a=info&appid=' . urlencode($appid);
		// 普通 PHP 流会在校验后自行重解析 DNS，并可能受运行时代理配置影响；
		// 与安装包下载统一走 curl 钉址，且元数据始终 HTTPS-only。
		$response = ep_safe_http_request($url, true);

		if (!is_array($response) || !isset($response['code']) || !is_scalar($response['code'])
			|| intval($response['code']) !== 0) {
			$this->err_msg = 'cann\'t connect to host';
			return false;
		}
		$msg = (isset($response['body']) && is_scalar($response['body'])) ? strval($response['body']) : '';

		$whm = new DOMDocument();

		/* LIBXML_NONET：远端元数据 XML 禁止加载外部 DTD/实体网络资源；
		 * 关闭 libxml 警告避免恶意响应污染 JSON/HTML 输出。 */
		if (!$whm->loadXML($msg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
			$this->err_msg = 'cann\'t parse whm xml';
			return false;
		}

		$result_node = $whm->getElementsByTagName('result')->item(0);

		// 远端返回缺少 <result> 时直接解引用会致命错误，改为明确失败。
		if (!$result_node) {
			$this->err_msg = 'invalid whm xml: no result node';
			return false;
		}

		$status_node = $result_node->attributes->getNamedItem('status');

		if (!$status_node) {
			$this->err_msg = 'invalid whm xml: no status';
			return false;
		}

		$status = $status_node->nodeValue;

		if (intval($status) != 200) {
			$this->err_msg = $status;
			return false;
		}

		$nodes = $result_node->childNodes;
		$result = array();
		$i = 0;

		while (true) {
			$node = $nodes->item($i);
			// 先自增：下方遇到空白文本节点会 continue，原实现不推进下标，
			// 带格式化的 XML 会让本接口在 while(true) 中无限循环。
			++$i;

			if (!$node) {
				break;
			}

			if ($node->nodeType != 1) {
				continue;
			}

			$result[$node->nodeName] = $node->nodeValue;
		}

		return $result;
	}
}

?>