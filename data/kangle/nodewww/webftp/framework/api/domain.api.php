<?php
class DomainAPI extends API
{
	public function checkPasswd($name, $passwd)
	{
		$arr['name'] = $name;
		$domain = daocall('domains', 'getDomain', array($arr));

		if (!$domain) {
			return false;
		}

		// 恒定时间比较：`!=` 的逐字节短路会泄露前缀匹配长度，且 0e 魔术哈希在
		// 松散比较下可能被绕过。与 vhost.api.php 的口令校验保持同一口径。
		$stored = isset($domain['passwd']) && is_string($domain['passwd']) ? $domain['passwd'] : '';

		if ($stored === '' || !hash_equals($stored, md5((string) $passwd))) {
			return false;
		}

		return true;
	}

	public function domainAdd($arr)
	{
		// 域名会拼进 zone 文件名与 named.conf，必须拒绝空白/控制字符/引号/斜杠，
		// 否则换行可注入配置指令、斜杠可造成文件路径穿越。
		$arr['name'] = isset($arr['name']) ? $this->validDomainName($arr['name']) : false;

		if ($arr['name'] === false) {
			return false;
		}

		// 原实现忽略数据库写入结果：插入失败仍写 zone 并返回成功，面板里看不到
		// 该域名但 DNS 已存在区域，之后无从管理。
		if (!daocall('domains', 'domainAdd', array($arr))) {
			return false;
		}

		if (!apicall('bind', 'domainAdd', array($arr['name']))) {
			// 区域文件失败时回滚数据库记录，避免面板出现一个永远不解析的域名。
			daocall('domains', 'domainDel', array($arr['name']));
			return false;
		}

		return true;
	}

	/**
	 * 严格校验域名：允许通配符、点、连字符与 IDN 字符，但禁止空白/控制字符、
	 * 引号、反斜杠、斜杠和分号——这些字符会破坏 zone/named.conf 结构或穿越路径。
	 * @return string|false 合法时返回原域名，否则 false
	 */
	private function validDomainName($name)
	{
		if (!is_string($name)) {
			return false;
		}

		$name = trim($name);

		if ($name === '' || strlen($name) > 253) {
			return false;
		}

		if (preg_match('/[\s\x00-\x1F\x7F"\'\\\\\/;]/', $name)) {
			return false;
		}

		/* 与 BindAPI::validDomain() 对齐：`..` 会让 zone 目录/文件名异常。
		 * 提前在 API 层拒绝，避免「先写库后被 bind 拒绝再回滚」的无效写入窗口。 */
		if (strpos($name, '..') !== false) {
			return false;
		}

		return $name;
	}

	public function domainDel($name)
	{
		// checkParam 不会去掉斜杠/换行，domain 含 ../ 时 bind::domainDel 的
		// unlink 会穿越到 zone 目录之外；统一走严格校验。
		$name = $this->validDomainName($name);

		if ($name === false) {
			return false;
		}

		/* 删除前快照域名行与解析记录：下面先删库再删 zone，任何一步失败都要能恢复，
		 * 否则「面板删除失败」却已丢失域名/解析或 named.conf 引用被删 zone。 */
		$old = daocall('domains', 'getDomain', array(array('name' => $name)));
		$rows = daocall('records', 'recordList', array(array('domain' => $name)));

		$in_tx = false;

		try {
			$in_tx = (bool) daocall('domains', 'begin', array());
		}
		catch (Throwable $e) {
			$in_tx = false;
		}

		$del_ok = true;

		try {
			if (daocall('domains', 'domainDel', array($name)) === false) {
				$del_ok = false;
			}

			if ($del_ok) {
				$arr['domain'] = $name;

				if (daocall('records', 'recordDel', array($arr)) === false) {
					$del_ok = false;
				}
			}

			if ($in_tx && $del_ok && daocall('domains', 'commit', array()) === false) {
				$del_ok = false;
			}
		}
		catch (Throwable $e) {
			$del_ok = false;
		}

		if (!$del_ok) {
			if ($in_tx) {
				try {
					daocall('domains', 'rollback', array());
				}
				catch (Throwable $e) {
				}
			}

			return false;
		}

		if (apicall('bind', 'domainDel', array($name))) {
			return true;
		}

		/* named.conf 重写失败（zone 文件未被 bind 删除）：恢复域名行与原解析记录，
		 * 再尽力重写一次配置；全部恢复放同一事务避免只回来一半。 */
		$restore_ok = true;
		$in_tx2 = false;

		try {
			$in_tx2 = (bool) daocall('domains', 'begin', array());

			if (is_array($old) && !empty($old['name'])
				&& daocall('domains', 'domainRestore', array($old)) === false) {
				$restore_ok = false;
			}

			if ($restore_ok && is_array($rows)) {
				foreach ($rows as $row) {
					if (!is_array($row) || empty($row['id']) && empty($row['domain'])) {
						continue;
					}

					if (daocall('records', 'recordRestore', array($row)) === false) {
						$restore_ok = false;
						break;
					}
				}
			}

			if ($in_tx2 && $restore_ok && daocall('domains', 'commit', array()) === false) {
				$restore_ok = false;
			}
		}
		catch (Throwable $e) {
			$restore_ok = false;
		}

		if (!$restore_ok && $in_tx2) {
			try {
				daocall('domains', 'rollback', array());
			}
			catch (Throwable $e) {
			}
		}

		@apicall('bind', 'writeDomainConfig', array());
		return false;
	}

	public function domainUpdate($name, $arr)
	{
		// name 参与 zone 路径/内容，更新前同样做严格校验。
		$name = $this->validDomainName($name);

		if ($name === false) {
			return false;
		}

		if (!is_array($arr)) {
			return false;
		}

		/* 主键 name 不允许通过更新数组被顺手改名：改掉库中域名后，后续
		 * writeZoneFile 仍按旧 $name 写 zone，库与 zone/记录立刻错位。 */
		unset($arr['name']);

		// 原实现忽略数据库更新结果，写库失败仍按旧数据重写 zone 并返回成功，
		// 界面显示已保存但配置实际未变。
		$old = daocall('domains', 'getDomain', array(array('name' => $name)));

		if (!daocall('domains', 'domainUpdate', array($name, $arr))) {
			return false;
		}

		if (apicall('bind', 'writeZoneFile', array($name))) {
			return true;
		}

		/* 库已更新但 zone 重写失败：恢复更新前的域名行（保留原 passwd 哈希与
		 * salt），再尽力重写一次 zone，避免返回失败却已改掉状态/配额/口令。 */
		if (is_array($old) && !empty($old['name'])) {
			daocall('domains', 'domainRestore', array($old));
		}

		@apicall('bind', 'writeZoneFile', array($name));
		return false;
	}

	public function changePasswd($domain, $passwd)
	{
		$domain = $this->validDomainName($domain);

		if ($domain === false || !is_scalar($passwd)) {
			return false;
		}

		$arr['passwd'] = strval($passwd);
		return daocall('domains', 'domainUpdate', array($domain, $arr));
	}
}

?>