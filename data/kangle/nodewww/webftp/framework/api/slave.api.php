<?php
class SlaveAPI extends API
{
	public function slaveUpdate($server, $oldslave, $arr)
	{
		// ns 进 zone 的 NS 记录，slave 进 named.conf 的 server 指令；两者都不得
		// 携带换行/分号。API 边界统一校验，避免绕过表单直达 DAO。
		if (!is_array($arr) || !isset($arr['ns'], $arr['slave'])
			|| !ep_dns_hostname_valid($arr['ns']) || !ep_dns_address_valid($arr['slave'])) {
			trigger_error('NS 或从服务器地址格式非法');
			return false;
		}

		/* skey 可能缺失（修改提交未带该字段）：缺失时直接取下标会在 PHP 8 告警，
		 * 按空串处理后再走「留空沿用旧值」分支。 */
		if (!isset($arr['skey']) || !is_scalar($arr['skey'])) {
			$arr['skey'] = '';
		}

		/* slavesGet() 只接受关联数组（server/slave 两个条件）；原实现传了
		 * 「字符串 + 字符串」两个位置参数，DAO 会忽略并返回全部行的列表，
		 * 随后 $slave['ns'] 读不到、比较恒为不等，每次保存都白跑一次 named 重建。
		 * 现按 DAO 契约取单条旧记录，记录不存在时降级为空数组。 */
		$slave = daocall('slaves', 'slavesGet', array(array('server' => $server, 'slave' => $oldslave)));

		if (!is_array($slave)) {
			$slave = array();
		}

		/* 编辑表单不再回显 skey；留空沿用旧记录，记录不存在或旧值为空时拒绝写入。 */
		if ($arr['skey'] === '') {
			if (!isset($slave['skey']) || $slave['skey'] === '') {
				return false;
			}
			$arr['skey'] = $slave['skey'];
		}

		if (!daocall('slaves', 'slaveUpdate', array($arr['server'], $oldslave, $arr))) {
			trigger_error('更新数据库失败');
			return false;
		}

		$old_ns = isset($slave['ns']) ? $slave['ns'] : '';
		$old_name = isset($slave['slave']) ? $slave['slave'] : $oldslave;

		if ($old_ns != $arr['ns'] || $old_name != $arr['slave']) {
			return apicall('bind', 'bindInit', array());
		}

		return true;
	}
}

?>