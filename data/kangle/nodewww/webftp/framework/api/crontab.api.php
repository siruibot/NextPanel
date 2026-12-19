<?php
class CrontabAPI extends API
{
	/**
	 * 每日运行
	 */
	public function runDay()
	{
		daocall('vhost', 'expireUser', array());
		/* 节点清单来自 node.cfg.php（$GLOBALS['node_cfg']），本仓库没有 nodes DAO；
		 * 原 daocall 会因 Class not found 让每日任务整体致命退出。 */
		$nodes = (isset($GLOBALS['node_cfg']) && is_array($GLOBALS['node_cfg'])) ? $GLOBALS['node_cfg'] : array();
		$ok = true;

		foreach ($nodes as $node) {
			// 单个节点失败不应中断其余节点，但必须让 cron 看到失败。
			if (!$this->reloadNode($node)) {
				$ok = false;
			}
		}

		return $ok;
	}

	public function runHour()
	{
		return true;
	}

	/**
	 * 触发单个节点重载全部站点。
	 *
	 * 返回严格布尔：原实现直接返回 WhmResult|null|false，调用方只判 `=== false`，
	 * 节点 XML 解析失败（null）与内核返回非 200（如 500）都会被当成成功，
	 * 每日重载失败对 cron 与监控完全不可见。节点配置缺字段同样按失败处理。
	 *
	 * @param mixed $node
	 * @return bool
	 */
	private function reloadNode($node)
	{
		if (!is_array($node)) {
			return false;
		}

		$host = isset($node['host']) && is_scalar($node['host']) ? trim(strval($node['host'])) : '';
		$port = isset($node['port']) && is_scalar($node['port']) ? intval($node['port']) : 0;
		$user = isset($node['user']) && is_scalar($node['user']) ? strval($node['user']) : '';
		$passwd = isset($node['passwd']) && is_scalar($node['passwd']) ? strval($node['passwd']) : '';

		if ($host === '' || !preg_match('/^[A-Za-z0-9_.\-:]{1,253}$/', $host) || $port <= 0 || $port > 65535) {
			return false;
		}

		$whm = apicall('nodes', 'makeWhm2', array($host, $port, $user, $passwd));

		if (!is_object($whm)) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'reload_all_vh');
		$result = $whm->call($whmCall, 10);

		return is_object($result) && method_exists($result, 'getCode') && $result->getCode() == 200;
	}
}

?>