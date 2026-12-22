<?php
class RecordAPI extends API
{
	public function recordAdd($arr)
	{
		$arr = $this->normalizeRecord($arr);

		if ($arr === false) {
			return false;
		}

		$id = daocall('records', 'recordAddGetId', array($arr));

		if (!$id) {
			return false;
		}

		if (apicall('bind', 'writeZoneFile', array($arr['domain']))) {
			return true;
		}

		/* 库已插入但 zone 发布失败：删除本次新行再返回失败，避免 API 报错
		 * 却留下记录、客户端重试后重复写入与配额误计。 */
		daocall('records', 'recordDel', array('id' => intval($id), 'domain' => $arr['domain']));
		return false;
	}

	/**
	 * arr['domain']一定要有
	 * Enter description here ...
	 * @param unknown_type $arr
	 */
	public function recordDel($arr)
	{
		if (!is_array($arr)) {
			return false;
		}

		if (empty($arr['domain']) && !empty($arr['id'])) {
			$arr = daocall('records', 'recordGet', array($arr));

			// 查询失败时原实现继续把 false 当数组删除，既可能告警也无法确定
			// 应该重写哪个 zone；必须中止而不是继续构造删除条件。
			if (!is_array($arr)) {
				return false;
			}
		}

		if (!isset($arr['domain']) || !$this->validRecordDomain($arr['domain'])) {
			return false;
		}

		if (isset($arr['id']) && !is_scalar($arr['id'])) {
			return false;
		}

		if (isset($arr['name']) && !is_string($arr['name'])) {
			return false;
		}

		/* 删除前先取快照：zone 发布失败时按原 id 恢复，避免删记录报错但记录消失。 */
		$snap = $this->snapshotRecords($arr);

		if (!daocall('records', 'recordDel', array($arr))) {
			return false;
		}

		if (apicall('bind', 'writeZoneFile', array($arr['domain']))) {
			return true;
		}

		foreach ($snap as $row) {
			daocall('records', 'recordRestore', array($row));
		}

		@apicall('bind', 'writeZoneFile', array($arr['domain']));
		return false;
	}

	public function recordUpdate($id, $arr)
	{
		if (!is_scalar($id) || intval($id) <= 0) {
			return false;
		}

		$arr = $this->normalizeRecord($arr);

		if ($arr === false) {
			return false;
		}

		$id = intval($id);
		$old = daocall('records', 'recordGet', array(array('id' => $id)));

		if (daocall('records', 'recordUpdate', array($id, $arr))) {
			if (apicall('bind', 'writeZoneFile', array($arr['domain']))) {
				return true;
			}

			/* 库已更新但 zone 发布失败：恢复更新前快照并尽力重写 zone。 */
			if (is_array($old) && !empty($old['id'])) {
				daocall('records', 'recordUpdate', array($id, $old));
			}

			@apicall('bind', 'writeZoneFile', array($arr['domain']));
			return false;
		}

		return false;
	}

	/**
	 * recordDel 的删除前快照：用于 zone 发布失败时按原 id 恢复。
	 * @param array $arr
	 * @return array
	 */
	private function snapshotRecords($arr)
	{
		if (!is_array($arr)) {
			return array();
		}

		if (!empty($arr['id'])) {
			$row = daocall('records', 'recordGet', array($arr));
			return (is_array($row) && !empty($row['id'])) ? array($row) : array();
		}

		if (empty($arr['domain'])) {
			return array();
		}

		$rows = daocall('records', 'recordList', array(array('domain' => $arr['domain'])));

		if (!is_array($rows)) {
			return array();
		}

		$out = array();

		foreach ($rows as $row) {
			if (!is_array($row) || empty($row['id'])) {
				continue;
			}

			if (isset($arr['name']) && $arr['name'] !== '' && strval($row['name']) !== strval($arr['name'])) {
				continue;
			}

			$out[] = $row;
		}

		return $out;
	}

	/**
	 * 记录最终会原样拼进 zone 文件。原实现只依赖入口的 checkParam，换行、
	 * 制表符和数组参数均可进入 name/value/view：换行可新增任意 zone 指令，
	 * view 中的 ../ 还会穿越 zone 目录。这里在业务 API 边界统一校验。
	 * @return array|false
	 */
	private function normalizeRecord($arr)
	{
		if (!is_array($arr) || !$this->validRecordDomain(isset($arr['domain']) ? $arr['domain'] : null)) {
			return false;
		}

		$arr['domain'] = trim($arr['domain']);
		$arr['name'] = isset($arr['name']) && is_string($arr['name']) ? trim($arr['name']) : '@';
		$arr['type'] = isset($arr['type']) && is_string($arr['type']) ? strtoupper(trim($arr['type'])) : 'A';
		$arr['value'] = isset($arr['value']) && is_string($arr['value']) ? trim($arr['value']) : '';
		$arr['view'] = isset($arr['view']) && is_string($arr['view']) ? trim($arr['view']) : 'any';

		if ($arr['name'] === '' || strlen($arr['name']) > 253
			|| preg_match('/[\s\x00-\x1F\x7F"\'\\\\\/;]/', $arr['name'])) {
			return false;
		}

		if (!in_array($arr['type'], array('A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS'), true)) {
			return false;
		}

		// TXT 允许可打印空格和引号，但所有控制字符都可能破坏按行生成的
		// zone 结构；具体记录语义继续交给 named-checkzone 校验。
		if ($arr['value'] === '' || strlen($arr['value']) > 65535
			|| preg_match('/[\x00-\x1F\x7F]/', $arr['value'])) {
			return false;
		}

		if ($arr['view'] === '' || strlen($arr['view']) > 128
			|| preg_match('/[\s\x00-\x1F\x7F"\'\\\\\/;]/', $arr['view'])) {
			return false;
		}

		/* 记录值按类型做语义校验（抗投毒）：
		 *   A/AAAA 必须是合法 IP 字面量（含空白/主机名会被 named 误解析或
		 *          在 zone 文件中拆出多余字段）；
		 *   CNAME/MX/NS 必须是合法主机名（MX/NS 允许结尾点）；
		 *   TXT 已按可打印/控制字符过滤，具体语法交 named-checkzone。
		 * 清洗数据/批量接口若绕过前端表单，这里是最后一道关卡。 */
		$rtype = $arr['type'];
		$rvalue = $arr['value'];
		$rvalue_norm = in_array($rtype, array('CNAME', 'MX', 'NS'), true) ? rtrim($rvalue, '.') : $rvalue;

		if ($rtype === 'A' && !filter_var($rvalue, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			return false;
		}

		if ($rtype === 'AAAA' && !filter_var($rvalue, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			return false;
		}

		if (in_array($rtype, array('CNAME', 'MX', 'NS'), true)) {
			$host_ok = function_exists('ep_dns_hostname_valid')
				? ep_dns_hostname_valid($rvalue_norm)
				: (bool) preg_match('/^[A-Za-z0-9]([A-Za-z0-9\-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)*$/', $rvalue_norm);

			if (!$host_ok) {
				return false;
			}

			$arr['value'] = $rvalue;
		}

		if (isset($arr['ttl']) && !is_scalar($arr['ttl'])) {
			return false;
		}

		/* 先按十进制整数校验再 intval：原实现 'abc'→0 被当合法 TTL，
		 * 也会把 '1e3'、' 60' 等松散字符串静默转成别的值，导致预期外
		 * 缓存时间（污染/劫持窗口拉长）。 */
		if (isset($arr['ttl']) && !preg_match('/^\d{1,10}$/', strval($arr['ttl']))) {
			return false;
		}

		$arr['ttl'] = isset($arr['ttl']) ? intval($arr['ttl']) : 3600;

		if ($arr['ttl'] < 0 || $arr['ttl'] > 2147483647) {
			return false;
		}

		if (isset($arr['prio']) && !is_scalar($arr['prio'])) {
			return false;
		}

		if (isset($arr['prio']) && !preg_match('/^\d{1,5}$/', strval($arr['prio']))) {
			return false;
		}

		$arr['prio'] = isset($arr['prio']) ? intval($arr['prio']) : 0;

		if ($arr['prio'] < 0 || $arr['prio'] > 65535) {
			return false;
		}

		return $arr;
	}

	private function validRecordDomain($domain)
	{
		return is_string($domain) && trim($domain) !== '' && strlen(trim($domain)) <= 253
			&& !preg_match('/[\s\x00-\x1F\x7F"\'\\\\\/;]/', $domain);
	}

	/**
	 * 向dnsdun添加赠送域名的解析。
	 * @param unknown $name
	 * @param string $value
	 * @param string $view
	 * @param string $type
	 * @param number $ttl
	 * @return boolean
	 */
	public function addDnsdunRecord($name, $value = null, $view = '默认', $type = 'CNAME', $ttl = 600)
	{
		load_lib('pub:dnsdun');
		$setting = daocall('setting', 'getAll', array());
		// getAll 只含已配置的键；dnsdundomain 等为可选配置，缺键时 PHP 8 每次
		// 调用都报 "Undefined array key"，用默认空串补齐避免告警。
		$setting = array_merge(array('dnsdundomain' => '', 'dnsdundomainkey' => '', 'vhost_domain' => '', 'cname_host' => ''), is_array($setting) ? $setting : array());
		$domain = $setting['dnsdundomain'] ? $setting['dnsdundomain'] : $setting['vhost_domain'];
		$domainkey = $setting['dnsdundomainkey'];
		$vhost_domain = $setting['vhost_domain'];
		$value = $value ? $value : $setting['cname_host'];
		$subname = $name;

		if ($type == 'CNAME') {
			if (!$value) {
				setLastError('CNAME 记录解析值未设置');
				return false;
			}

			if ($domain != $vhost_domain) {
				$len = strlen($domain);
				$vlen = strlen($vhost_domain);
				$domainname = substr($vhost_domain, 0, $vlen - $len - 1);
				$subname .= '.' . $domainname;
			}

			if (substr($value, 0 - 1) != '.') {
				$value .= '.';
			}
		}
		else {
			$value = $value ? $value : gethostbyname($_SERVER['SERVER_NAME']);
		}

		if (!$domainkey || !$domain) {
			setLastError('域名或域名api密钥未设置');
			return false;
		}

		$dnsdun = new Dnsdun($domain, $domainkey);
		$recordid = $dnsdun->addRecord($subname, $value, $view, $type, $ttl);

		if ($recordid !== false) {
			daocall('vhost', 'setRecordid', array($name, $recordid));
			return true;
		}

		return false;
	}

	/**
	 * 删除dnsdun的赠送域名解析，recordid保存在vhost表
	 * @param unknown $recordid
	 * @return boolean
	 */
	public function delDnsdunRecord($recordid)
	{
		load_lib('pub:dnsdun');
		$setting = daocall('setting', 'getAll', array());
		// 缺键告警补齐（同 addDnsdunRecord）：getAll 只含已配置键。
		$setting = array_merge(array('dnsdundomain' => '', 'dnsdundomainkey' => '', 'vhost_domain' => '', 'cname_host' => ''), is_array($setting) ? $setting : array());
		$domain = $setting['dnsdundomain'] ? $setting['dnsdundomain'] : $setting['vhost_domain'];
		$domainkey = $setting['dnsdundomainkey'];
		if (!$domainkey || !$domain) {
			setLastError('域名或域名api密钥未设置');
			return false;
		}

		$dnsdun = new Dnsdun($domain, $domainkey);
		return $dnsdun->delRecord($recordid);
	}

	public function test($domain = null, $domainkey = null)
	{
		load_lib('pub:dnsdun');
		$setting = daocall('setting', 'getAll', array());
		// 缺键告警补齐（同 addDnsdunRecord）：getAll 只含已配置键。
		$setting = array_merge(array('dnsdundomain' => '', 'dnsdundomainkey' => '', 'vhost_domain' => '', 'cname_host' => ''), is_array($setting) ? $setting : array());
		$domain = $domain ? $domain : $setting['dnsdundomain'];
		$domainkey = $domainkey ? $domainkey : $setting['dnsdundomainkey'];
		if (!$domainkey || !$domain) {
			setLastError('域名或域名api密钥未设置');
			return false;
		}

		$dnsdun = new Dnsdun($domain, $domainkey);
		return $dnsdun->test();
	}
}

?>