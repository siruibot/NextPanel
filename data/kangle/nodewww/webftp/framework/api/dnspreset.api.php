<?php
/**
 * dnspreset.api.php —— DNS（BIND）预设安全保护。
 *
 * 通过 BindAPI 生成/在线重写 named.conf 实现：
 *   - strict：关闭递归与任意区域传送、隐藏版本、最小响应，并启用 BIND RRL
 *             响应限速（抗 DNS 放大/反射与水刑攻击）；
 *   - balanced：基础加固（防递归/AXFR/版本泄露/最小响应），不启用 RRL；
 *   - off：恢复历史基础配置（allow-transfer 127.0.0.1）。
 *
 * BIND 未安装或尚未初始化时返回 skipped（策略由后台保存，初始化生成
 * named.conf 时自动读取 dns_preset_mode 生效），不虚报已应用。
 */
class DnspresetAPI extends API
{
	const MODE_STRICT = 'strict';
	const MODE_BALANCED = 'balanced';
	const MODE_OFF = 'off';

	public function presets()
	{
		return array(
			self::MODE_STRICT => array(
				'label' => '严格防御',
				'features' => array(
					'recursion_off', 'transfer_restrict', 'update_restrict', 'query_acl',
					'hide_version', 'minimal_responses', 'cache_pollution_guard',
					'nxdomain_aa_guard', 'dnssec_validation_off',
					'amplification_guard', 'cache_ttl_cap', 'rate_limit',
				),
			),
			self::MODE_BALANCED => array(
				'label' => '均衡防护',
				'features' => array(
					'recursion_off', 'transfer_restrict', 'update_restrict', 'query_acl',
					'hide_version', 'minimal_responses', 'cache_pollution_guard',
					'nxdomain_aa_guard', 'dnssec_validation_off',
					'amplification_guard',
				),
			),
		);
	}

	/**
	 * 应用 DNS 预设（strict|balanced|off）。
	 *
	 * @return array ok/changed/skipped/mode/features/message/errors
	 */
	public function apply($mode = self::MODE_STRICT)
	{
		$mode = strtolower(trim(is_scalar($mode) ? strval($mode) : ''));

		if (!in_array($mode, array(self::MODE_STRICT, self::MODE_BALANCED, self::MODE_OFF), true)) {
			return array(
				'ok' => false, 'changed' => false, 'skipped' => false, 'mode' => $mode,
				'features' => array(), 'message' => '',
				'errors' => array('未知 DNS 预设模式: ' . $mode),
			);
		}

		$res = apicall('bind', 'applySecurityPreset', array($mode));

		if (!is_array($res)) {
			return array(
				'ok' => false, 'changed' => false, 'skipped' => false, 'mode' => $mode,
				'features' => array(), 'message' => '',
				'errors' => array('BIND 服务不可用'),
			);
		}

		$presets = $this->presets();
		$features = array();

		if ($mode !== self::MODE_OFF && isset($presets[$mode]['features'])) {
			$features = $presets[$mode]['features'];
		}

		$errors = array();

		if (isset($res['errors'])) {
			if (is_array($res['errors'])) {
				foreach ($res['errors'] as $e) {
					if (is_scalar($e) && trim(strval($e)) !== '') {
						$errors[] = trim(strval($e));
					}
				}
			}
			else if (is_scalar($res['errors']) && trim(strval($res['errors'])) !== '') {
				$errors[] = trim(strval($res['errors']));
			}
		}

		if (empty($res['ok']) && empty($errors)) {
			$errors[] = 'BIND 安全预设应用失败';
		}

		return array(
			'ok' => !empty($res['ok']),
			'changed' => !empty($res['changed']),
			'skipped' => !empty($res['skipped']),
			'mode' => $mode,
			'features' => $features,
			'message' => isset($res['message']) && is_scalar($res['message']) ? strval($res['message']) : '',
			'errors' => $errors,
		);
	}
}
