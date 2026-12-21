<?php
needRole('admin');
class SecurityControl extends Control
{
	/** @var string|null applyPreset() 传入的页面提示（避免释放会话锁后再写 $_SESSION） */
	private $panelMsg = null;

	/**
	 *2013-5-21
	 */
	public function addFrom()
	{
		$msg = '';

		if (ep_request_str('success') === '1') {
			$msg = '更新设置成功';
		}
		else if (!empty($_REQUEST['error'])) {
			$msg = '保存安全设置失败：' . htmlspecialchars(ep_request_str('error')) . '（数据库写入异常）';
		}

		if ($this->panelMsg !== null) {
			$msg = $this->panelMsg;
		}

		if (!function_exists('imageCreate') && $msg === '') {
			$msg = 'php的gd扩展未打开,不能使用图片码验证功能';
		}

		$this->_tpl->assign('msg', $msg);

		$setting = daocall('setting', 'getAll', array());

		if (!is_array($setting)) {
			$setting = array();
		}

		$this->_tpl->assign('setting', $setting);

		$mode = (isset($setting['security_preset_mode']) && is_scalar($setting['security_preset_mode']))
			? strtolower(trim(strval($setting['security_preset_mode']))) : '';

		if (!in_array($mode, array('strict', 'balanced', 'off'), true)) {
			$mode = '';
		}

		$presetTime = (isset($setting['security_preset_time']) && is_scalar($setting['security_preset_time']))
			? intval($setting['security_preset_time']) : 0;
		$this->_tpl->assign('preset_mode', $mode);
		$this->_tpl->assign('preset_label', $mode === 'strict' ? '严格防御（默认）' : ($mode === 'balanced' ? '均衡防护' : ''));
		$this->_tpl->assign('preset_recommended', 'strict');
		$this->_tpl->assign('preset_applied', ($mode === 'strict' || $mode === 'balanced') ? 1 : 0);
		$this->_tpl->assign('preset_time', $presetTime);
		$this->_tpl->assign('preset_time_text', $presetTime > 0 ? date('Y-m-d H:i:s', $presetTime) : '');

		$cdnMode = (isset($setting['cdn_preset_mode']) && is_scalar($setting['cdn_preset_mode']))
			? strtolower(trim(strval($setting['cdn_preset_mode']))) : '';

		if (!in_array($cdnMode, array('strict', 'balanced', 'off'), true)) {
			$cdnMode = '';
		}

		$cdnTime = (isset($setting['cdn_preset_time']) && is_scalar($setting['cdn_preset_time']))
			? intval($setting['cdn_preset_time']) : 0;
		$this->_tpl->assign('cdn_preset_mode', $cdnMode);
		$this->_tpl->assign('cdn_preset_label', $cdnMode === 'strict' ? '严格防御（默认）' : ($cdnMode === 'balanced' ? '均衡防护' : ''));
		$this->_tpl->assign('cdn_preset_applied', ($cdnMode === 'strict' || $cdnMode === 'balanced') ? 1 : 0);
		$this->_tpl->assign('cdn_preset_time', $cdnTime);
		$this->_tpl->assign('cdn_preset_time_text', $cdnTime > 0 ? date('Y-m-d H:i:s', $cdnTime) : '');

		$dnsMode = (isset($setting['dns_preset_mode']) && is_scalar($setting['dns_preset_mode']))
			? strtolower(trim(strval($setting['dns_preset_mode']))) : '';

		if (!in_array($dnsMode, array('strict', 'balanced', 'off'), true)) {
			$dnsMode = '';
		}

		$dnsTime = (isset($setting['dns_preset_time']) && is_scalar($setting['dns_preset_time']))
			? intval($setting['dns_preset_time']) : 0;
		$this->_tpl->assign('dns_preset_mode', $dnsMode);
		$this->_tpl->assign('dns_preset_label', $dnsMode === 'strict' ? '严格防御（默认）' : ($dnsMode === 'balanced' ? '均衡防护' : ''));
		$this->_tpl->assign('dns_preset_applied', ($dnsMode === 'strict' || $dnsMode === 'balanced') ? 1 : 0);
		$this->_tpl->assign('dns_preset_time', $dnsTime);
		$this->_tpl->assign('dns_preset_time_text', $dnsTime > 0 ? date('Y-m-d H:i:s', $dnsTime) : '');

		/* 官方安全补丁自动同步状态（PHP / MySQL / phpMyAdmin，默认开启）：
		 * 直接读取宿主脚本写入的共享状态缓存，不阻塞调用宿主命令。 */
		$autoPatch = function_exists('ep_security_patch_status') ? ep_security_patch_status() : array();

		if (!is_array($autoPatch)) {
			$autoPatch = array();
		}

		$apStr = function ($key, $default = '') use ($autoPatch) {
			if (!isset($autoPatch[$key]) || !is_scalar($autoPatch[$key])) {
				return $default;
			}
			$v = trim(strval($autoPatch[$key]));
			return $v === '' ? $default : $v;
		};
		$apEnabled = array_key_exists('enabled', $autoPatch) ? !empty($autoPatch['enabled']) : true;
		$apPhp = array_key_exists('php', $autoPatch) ? !empty($autoPatch['php']) : true;
		$apMysql = array_key_exists('mysql', $autoPatch) ? !empty($autoPatch['mysql']) : true;
		$apPma = array_key_exists('phpmyadmin', $autoPatch) ? !empty($autoPatch['phpmyadmin']) : true;
		$apScheduleRaw = $apStr('schedule', 'unknown');
		$apScheduleMap = array(
			'systemd' => 'systemd timer',
			'cron' => 'cron 定时任务',
			'cron-nod' => 'cron 文件已写入（未检测到 cron 守护）',
			'systemd-stopped' => 'systemd timer（未激活）',
			'missing' => '未安装定时任务',
			'unknown' => '待首次同步确认',
		);
		$apStateMap = array(
			'ok' => '正常',
			'updated' => '已更新',
			'warning' => '告警',
			'failed' => '失败',
			'skipped' => '跳过',
			'disabled' => '已关闭',
			'never' => '尚未执行',
			'success' => '成功',
		);
		$apStateText = function ($v) use ($apStateMap) {
			return isset($apStateMap[$v]) ? $apStateMap[$v] : $v;
		};
		$this->_tpl->assign('auto_patch_enabled', $apEnabled ? 1 : 0);
		$this->_tpl->assign('auto_patch_php', $apPhp ? 1 : 0);
		$this->_tpl->assign('auto_patch_mysql', $apMysql ? 1 : 0);
		$this->_tpl->assign('auto_patch_phpmyadmin', $apPma ? 1 : 0);
		$this->_tpl->assign('auto_patch_schedule', isset($apScheduleMap[$apScheduleRaw]) ? $apScheduleMap[$apScheduleRaw] : $apScheduleRaw);
		$this->_tpl->assign('auto_patch_time', $apStr('schedule_time', '04:45'));
		$this->_tpl->assign('auto_patch_last_state', $apStateText($apStr('last_state', 'never')));
		$this->_tpl->assign('auto_patch_last_time', $apStr('last_time', ''));
		$this->_tpl->assign('auto_patch_last_message', $apStr('last_message', ''));
		$this->_tpl->assign('auto_patch_php_state', $apStateText($apStr('php_state', '')));
		$this->_tpl->assign('auto_patch_php_version', $apStr('php_version', ''));
		$this->_tpl->assign('auto_patch_php_message', $apStr('php_message', ''));
		$this->_tpl->assign('auto_patch_mysql_state', $apStateText($apStr('mysql_state', '')));
		$this->_tpl->assign('auto_patch_mysql_version', $apStr('mysql_version', ''));
		$this->_tpl->assign('auto_patch_mysql_message', $apStr('mysql_message', ''));
		$this->_tpl->assign('auto_patch_pma_state', $apStateText($apStr('pma_state', '')));
		$this->_tpl->assign('auto_patch_pma_version', $apStr('pma_version', ''));
		$this->_tpl->assign('auto_patch_pma_message', $apStr('pma_message', ''));

		return $this->_tpl->fetch('security/add.html');
	}

	/**
	 * 一键开关官方安全补丁自动同步（PHP / MySQL / phpMyAdmin）。
	 *
	 * 宿主脚本会原子更新 .env 中 SECURITY_PATCH_SYNC 与三组件开关，
	 * 并安装/移除每日 systemd timer 或 cron；状态写入共享缓存后页面立即回显。
	 */
	public function toggleAutoPatch()
	{
		$this->require_post();
		ep_session_release_lock();
		@set_time_limit(0);

		$enabled = ep_request_str('enabled', '0') === '1';
		$res = apicall('host', 'setAutoPatch', array($enabled));
		$ok = is_array($res) && !empty($res['success']);
		$msg = '';

		if (is_array($res) && isset($res['msg']) && is_scalar($res['msg'])) {
			$msg = trim(strval($res['msg']));
		}
		if ($ok) {
			$msg = $enabled
				? '官方安全补丁自动同步已开启（PHP / MySQL / phpMyAdmin 每日自动同步）'
				: '官方安全补丁自动同步已关闭';
		}
		else if ($msg === '') {
			$msg = '切换失败：宿主接口不可用或权限不足';
		}

		$this->panelMsg = $msg;
		audit('security', 'toggleAutoPatch', $enabled ? 'on' : 'off', $ok ? 'success' : 'error', array('msg' => $msg));
		return $this->addFrom();
	}

	/**
	 * 一键预设安全保护（默认严格防御 DDoS/CC/注入/上传/敏感路径）。
	 *
	 * 应用严格/均衡档时逐个非 CDN 站点写入访问控制链，并将档位保存到
	 * setting 表让后续新建站点自动套用；off 仅关闭“新站点自动套用”，
	 * 不破坏已有站点规则（避免误删管理员手工调过的防护链）。
	 */
	public function applyPreset()
	{
		$this->require_post();
		// 逐站点调用 WHM 写入访问链可能较慢，只读会话：先释放文件会话锁。
		ep_session_release_lock();

		$mode = strtolower(ep_request_str('mode', 'strict'));

		if (!in_array($mode, array('strict', 'balanced', 'off'), true)) {
			$mode = 'strict';
		}

		$now = time();

		if ($mode === 'off') {
			$failed = daocall('setting', 'addMany', array(array(
				'security_preset_mode' => 'off',
				'security_preset_time' => $now,
			)));

			audit('security', 'preset', 'off', $failed === true ? 'success' : 'error', array());

			if ($failed !== true) {
				$this->panelMsg = '关闭预设安全保护失败：数据库写入异常';
				return $this->addFrom();
			}

			$this->panelMsg = '已关闭预设安全保护：新站点不再自动应用预设，既有站点规则保持不变。';
			return $this->addFrom();
		}

		@set_time_limit(0);
		$res = apicall('secpreset', 'applyAll', array($mode));

		if (!is_array($res) || !array_key_exists('success', $res)) {
			audit('security', 'preset', $mode, 'error', array('reason' => 'api_unavailable'));
			$this->panelMsg = '应用安全预设失败：预设服务不可用或站点列表读取失败';
			return $this->addFrom();
		}

		$failed = daocall('setting', 'addMany', array(array(
			'security_preset_mode' => $mode,
			'security_preset_time' => $now,
		)));

		$sitesOk = isset($res['sites_ok']) ? intval($res['sites_ok']) : 0;
		$sitesFailed = isset($res['sites_failed']) ? intval($res['sites_failed']) : 0;
		$applied = isset($res['features_applied']) ? intval($res['features_applied']) : 0;
		$skipped = isset($res['features_skipped']) ? intval($res['features_skipped']) : 0;
		$errors = isset($res['errors']) && is_array($res['errors']) ? $res['errors'] : array();
		$success = !empty($res['success']) && $failed === true;

		audit('security', 'preset', $mode, $success ? 'success' : 'error', array(
			'sites_ok' => $sitesOk,
			'sites_failed' => $sitesFailed,
			'features_applied' => $applied,
			'features_skipped' => $skipped,
		));

		if ($failed !== true) {
			$this->panelMsg = '预设规则已下发，但策略保存失败（数据库写入异常），新站点不会自动套用。';
			return $this->addFrom();
		}

		$label = $mode === 'strict' ? '严格防御' : '均衡防护';
		$msg = '已应用“' . $label . '”安全预设：' . $sitesOk . ' 个站点成功';

		if ($sitesFailed > 0) {
			$msg .= $sitesOk === 0 ? '，' . $sitesFailed . ' 个站点全部失败' : '，' . $sitesFailed . ' 个站点部分失败';
		}

		$msg .= '（新增防护链 ' . $applied . ' 项，已存在跳过 ' . $skipped . ' 项），后续新建站点自动套用。';

		if (!empty($errors)) {
			$msg .= ' 失败详情：' . implode('；', $this->scalarErrors($errors));
		}

		$this->panelMsg = $msg;
		return $this->addFrom();
	}

	/**
	 * 把接口错误数组收敛为最多 5 条标量文本：脏响应中的数组/对象元素直接跳过，
	 * 避免 implode() 触发 Array to string conversion 告警或输出 "Array"。
	 */
	private function scalarErrors($errors)
	{
		$out = array();

		if (!is_array($errors)) {
			return $out;
		}

		foreach ($errors as $e) {
			if (is_scalar($e)) {
				$s = strval($e);

				if ($s !== '') {
					$out[] = $s;

					if (count($out) >= 5) {
						break;
					}
				}
			}
		}

		return $out;
	}

	/**
	 *2013-5-21
	 */
	public function add()
	{
		$this->require_post();
		$settings = array(
			// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
			'allow_login_ip' => ep_request_str('allow_login_ip'),
			'allow_login_time' => ep_request_str('allow_login_time'),
			'admin_login_img' => ep_request_str('admin_login_img'),
			'admin_login_img_sum' => ep_request_str('admin_login_img_sum'),
			'vhost_login_img' => ep_request_str('vhost_login_img'),
			'vhost_login_img_sum' => ep_request_str('vhost_login_img_sum'),
		);

		// 单事务写入全部安全设置：任一项失败整批回滚，避免只生效部分登录白名单
		// / 验证码开关；数据库不支持事务时 addMany 自动退回逐项写入。
		$failed = daocall('setting', 'addMany', array($settings));

		if ($failed !== true) {
			$name = is_string($failed) && $failed !== '__commit__' ? $failed : '事务提交失败';
			header('Location:?c=security&a=addFrom&error=' . rawurlencode($name));
			exit();
		}

		header('Location:?c=security&a=addFrom&success=1');
		exit();
	}

	/**
	 * CDN 预设安全保护：Web 防护覆盖全部 CDN 同步站点 + 边缘防护 + 节点同步。
	 */
	public function applyCdnPreset()
	{
		$this->require_post();
		ep_session_release_lock();
		$mode = strtolower(ep_request_str('mode', 'strict'));

		if (!in_array($mode, array('strict', 'balanced', 'off'), true)) {
			$mode = 'strict';
		}

		$now = time();
		@set_time_limit(0);
		$res = apicall('cdnpreset', 'apply', array($mode));

		if (!is_array($res) || !array_key_exists('ok', $res)) {
			audit('security', 'cdn_preset', $mode, 'error', array('reason' => 'api_unavailable'));
			$this->panelMsg = 'CDN 预设失败：服务不可用或站点列表读取失败';
			return $this->addFrom();
		}

		$errors = isset($res['errors']) && is_array($res['errors']) ? $res['errors'] : array();
		$failed = daocall('setting', 'addMany', array(array(
			'cdn_preset_mode' => $mode,
			'cdn_preset_time' => $now,
		)));

		if ($mode === 'off') {
			$ok = !empty($res['ok']) && $failed === true;
			audit('security', 'cdn_preset', 'off', $ok ? 'success' : 'error', array());

			if ($failed !== true) {
				$this->panelMsg = '关闭 CDN 预设失败：数据库写入异常';
				return $this->addFrom();
			}

			$this->panelMsg = !empty($res['ok'])
				? '已关闭 CDN 预设：既有站点与节点规则保留，新站点不再自动套用。'
				: '关闭 CDN 预设失败：' . implode('；', $this->scalarErrors($errors));
			return $this->addFrom();
		}

		$sitesOk = isset($res['sites_ok']) ? intval($res['sites_ok']) : 0;
		$sitesFailed = isset($res['sites_failed']) ? intval($res['sites_failed']) : 0;
		$applied = isset($res['features_applied']) ? intval($res['features_applied']) : 0;
		$skipped = isset($res['features_skipped']) ? intval($res['features_skipped']) : 0;
		$success = !empty($res['ok']) && $failed === true;

		audit('security', 'cdn_preset', $mode, $success ? 'success' : 'error', array(
			'sites_ok' => $sitesOk,
			'sites_failed' => $sitesFailed,
			'features_applied' => $applied,
			'features_skipped' => $skipped,
		));

		if ($failed !== true) {
			$this->panelMsg = 'CDN 预设规则已下发，但策略保存失败（数据库写入异常），新站点不会自动套用。';
			return $this->addFrom();
		}

		$label = $mode === 'strict' ? '严格防御' : '均衡防护';
		$msg = '已应用“' . $label . '”CDN 预设：' . $sitesOk . ' 个站点成功';

		if ($sitesFailed > 0) {
			$msg .= $sitesOk === 0 ? '，' . $sitesFailed . ' 个站点全部失败' : '，' . $sitesFailed . ' 个站点部分失败';
		}

		$msg .= '（防护规则 ' . $applied . ' 项生效，跳过 ' . $skipped . ' 项）';

		if (!empty($res['sync'])) {
			$msg .= '，已触发节点同步';
		}

		if (!empty($errors)) {
			$msg .= ' 失败详情：' . implode('；', $this->scalarErrors($errors));
		}

		$this->panelMsg = $msg;
		return $this->addFrom();
	}

	/**
	 * DNS（BIND）预设安全保护：防递归/AXFR/版本泄露/最小响应 + 严格档 RRL 限速。
	 */
	public function applyDnsPreset()
	{
		$this->require_post();
		ep_session_release_lock();
		$mode = strtolower(ep_request_str('mode', 'strict'));

		if (!in_array($mode, array('strict', 'balanced', 'off'), true)) {
			$mode = 'strict';
		}

		$now = time();
		@set_time_limit(0);
		$res = apicall('dnspreset', 'apply', array($mode));

		if (!is_array($res) || !array_key_exists('ok', $res)) {
			audit('security', 'dns_preset', $mode, 'error', array('reason' => 'api_unavailable'));
			$this->panelMsg = 'DNS 预设失败：服务不可用';
			return $this->addFrom();
		}

		$errors = isset($res['errors']) && is_array($res['errors']) ? $res['errors'] : array();

		if (empty($res['ok'])) {
			audit('security', 'dns_preset', $mode, 'error', array('errors' => $errors));
			$this->panelMsg = 'DNS 预设失败：' . (!empty($errors)
				? implode('；', $this->scalarErrors($errors))
				: 'BIND 配置校验或重载失败');
			return $this->addFrom();
		}

		$failed = daocall('setting', 'addMany', array(array(
			'dns_preset_mode' => $mode,
			'dns_preset_time' => $now,
		)));

		audit('security', 'dns_preset', $mode, $failed === true ? 'success' : 'error', array(
			'skipped' => !empty($res['skipped']),
		));

		if ($failed !== true) {
			$this->panelMsg = 'DNS 预设已处理，但策略保存失败（数据库写入异常），后续初始化可能不生效。';
			return $this->addFrom();
		}

		if ($mode === 'off') {
			$this->panelMsg = '已关闭 DNS 预设：BIND 配置已恢复基础基线（未安装/未初始化时将在初始化后生效）。';
			return $this->addFrom();
		}

		if (!empty($res['skipped']) && !empty($res['message'])) {
			$this->panelMsg = 'DNS 预设策略已保存：' . $res['message'];
			return $this->addFrom();
		}

		$label = $mode === 'strict' ? '严格防御' : '均衡防护';
		$msg = '已应用“' . $label . '”DNS 预设';

		if (!empty($res['message'])) {
			$msg .= '：' . $res['message'];
		}

		if (!empty($res['features']) && is_array($res['features'])) {
			$msg .= '（' . count($res['features']) . ' 项防护）';
		}

		$this->panelMsg = $msg;
		return $this->addFrom();
	}

	/**
	 * 一键开启 Web + CDN + DNS 全套严格防御。
	 */
	public function applyFullPreset()
	{
		$this->require_post();
		ep_session_release_lock();
		@set_time_limit(0);
		$now = time();

		$web = apicall('secpreset', 'applyAll', array('strict'));
		$cdn = apicall('cdnpreset', 'apply', array('strict'));
		$dns = apicall('dnspreset', 'apply', array('strict'));

		$settings = array();
		$parts = array();
		$errors = array();
		$allOk = true;

		if (is_array($web) && array_key_exists('success', $web)) {
			$settings['security_preset_mode'] = 'strict';
			$settings['security_preset_time'] = $now;
			$okSites = isset($web['sites_ok']) ? intval($web['sites_ok']) : 0;
			$badSites = isset($web['sites_failed']) ? intval($web['sites_failed']) : 0;
			$parts[] = 'Web：' . $okSites . ' 个站点成功' . ($badSites > 0 ? '，' . $badSites . ' 个站点部分失败' : '');

			if (empty($web['success']) || $badSites > 0) {
				$allOk = false;
			}

			if (!empty($web['errors']) && is_array($web['errors'])) {
				$errors = array_merge($errors, array_slice($web['errors'], 0, 5));
			}
		}
		else {
			$allOk = false;
			$parts[] = 'Web：服务不可用';
			$errors[] = 'Web 安全预设服务不可用';
		}

		if (is_array($cdn) && array_key_exists('ok', $cdn)) {
			$settings['cdn_preset_mode'] = 'strict';
			$settings['cdn_preset_time'] = $now;
			$okSites = isset($cdn['sites_ok']) ? intval($cdn['sites_ok']) : 0;
			$badSites = isset($cdn['sites_failed']) ? intval($cdn['sites_failed']) : 0;
			$parts[] = 'CDN：' . $okSites . ' 个站点成功' . ($badSites > 0 ? '，' . $badSites . ' 个站点部分失败' : '');

			if (empty($cdn['ok']) || $badSites > 0) {
				$allOk = false;
			}

			if (!empty($cdn['errors']) && is_array($cdn['errors'])) {
				$errors = array_merge($errors, array_slice($cdn['errors'], 0, 5));
			}
		}
		else {
			$allOk = false;
			$parts[] = 'CDN：服务不可用';
			$errors[] = 'CDN 预设服务不可用';
		}

		if (is_array($dns) && array_key_exists('ok', $dns)) {
			$dnsOk = !empty($dns['ok']);
			$dnsSkip = !empty($dns['skipped']);
			$parts[] = 'DNS：' . ($dnsOk ? ($dnsSkip ? '待初始化生效' : '已应用') : '失败');

			if ($dnsOk) {
				$settings['dns_preset_mode'] = 'strict';
				$settings['dns_preset_time'] = $now;
			}
			else {
				$allOk = false;
			}

			if (!empty($dns['errors']) && is_array($dns['errors'])) {
				$errors = array_merge($errors, array_slice($dns['errors'], 0, 5));
			}
		}
		else {
			$allOk = false;
			$parts[] = 'DNS：服务不可用';
			$errors[] = 'DNS 预设服务不可用';
		}

		if (!empty($settings)) {
			$saved = daocall('setting', 'addMany', array($settings));

			if ($saved !== true) {
				$allOk = false;
				$errors[] = '策略保存失败（数据库写入异常）';
			}
		}
		else {
			$allOk = false;
		}

		audit('security', 'full_preset', 'strict', $allOk ? 'success' : 'error', array(
			'web' => is_array($web),
			'cdn' => is_array($cdn),
			'dns' => is_array($dns),
			'saved' => count($settings),
		));

		if (empty($settings) && $errors !== array()) {
			$msg = '全套严格防御失败：' . implode('；', $this->scalarErrors($errors));
		}
		else {
			$msg = '全套严格防御已执行：' . implode('；', $parts);

			if (!empty($errors)) {
				$msg .= ' 失败详情：' . implode('；', $this->scalarErrors($errors));
			}
		}

		$this->panelMsg = $msg;
		return $this->addFrom();
	}

	public function sslForm()
	{
		/* safe_dir 未初始化/非标量时不再直接拼接：避免未定义全局告警与相对路径读文件。 */
		$safe_dir = (isset($GLOBALS['safe_dir']) && is_scalar($GLOBALS['safe_dir']))
			? rtrim(strval($GLOBALS['safe_dir']), '/') . '/' : '';
		$crtfile = $safe_dir !== '' ? $safe_dir . 'server.crt' : '';
		$keyfile = $safe_dir !== '' ? $safe_dir . 'server.key' : '';
		$crt = file_exists($crtfile) ? file_get_contents($crtfile) : '';
		$key = file_exists($keyfile) ? file_get_contents($keyfile) : '';

		$ssl = 0;
		if($crt && $key) {
			$ssl = 1;
		}
		$this->_tpl->assign('ssl', $ssl);
		$this->_tpl->assign('crt', $crt);
		$this->_tpl->assign('key', $key);
		// 模板末尾的已签发证书列表与提示区无条件读取 $list / $msg，
		// 未赋值会在 PHP 8 产生空属性/数组下标告警。
		$this->_tpl->assign('list', array());
		$this->_tpl->assign('msg', '');

		return $this->_tpl->fetch('security/ssl.html');
	}

	public function ssl()
	{
		$this->require_post();
		// 保存后需调用 nodes::reboot 重启面板容器（慢动作），只读会话：先释放会话锁。
		ep_session_release_lock();
		// 证书/私钥为 PEM 原文，保持不 trim，避免破坏首尾换行。
		$crt = ep_request_str('crt', '', null, false);
		$key = ep_request_str('key', '', null, false);

		if(empty($crt) || empty($key)){
			exit("<script language='javascript'>alert('SSL证书不能为空');history.go(-1);</script>");
		}

		/* 与站点侧 SSL 表单读取上限一致：单份 PEM 不超过 1 MiB，避免超大请求体
		 * 被整段写入 safe_dir 并拖慢 openssl 解析。 */
		if (strlen($crt) > 1048576 || strlen($key) > 1048576) {
			exit("<script language='javascript'>alert('SSL证书或私钥内容过大');history.go(-1);</script>");
		}

		$check = $this->check_cert($crt, $key);
		if($check !== true){
			exit("<script language='javascript'>alert('{$check}');history.go(-1);</script>");
		}

		$safe_dir = (isset($GLOBALS['safe_dir']) && is_scalar($GLOBALS['safe_dir']))
			? rtrim(strval($GLOBALS['safe_dir']), '/') . '/' : '';

		if ($safe_dir === '') {
			exit("<script language='javascript'>alert('安全目录未初始化，无法保存证书');history.go(-1);</script>");
		}

		$crtfile = $safe_dir . 'server.crt';
		$keyfile = $safe_dir . 'server.key';
		/* 先写同目录临时文件再 rename：直接覆盖会先截断旧证书，写入中途
		 * 失败会让面板 TLS 失效；rename 在 POSIX 上是原子替换。 */
		$crt_tmp = $crtfile . '.tmp.' . getmypid() . '.' . random_int(1000, 999999);
		$key_tmp = $keyfile . '.tmp.' . getmypid() . '.' . random_int(1000, 999999);

		if (is_link($crt_tmp) || is_link($key_tmp)) {
			exit("<script language='javascript'>alert('证书临时文件异常，已取消保存');history.go(-1);</script>");
		}

		/* 独占创建（xb）封住 is_link 检查与写入之间的软链替换窗口，按块循环写满并
		 * 校验 flush/close，避免磁盘满短写把残缺证书发布上线。
		 * 私钥临时文件创建瞬间即收紧为属主可读：先 umask(0077) 再创建，避免
		 * 默认 0644 到 chmod 之间的窗口被同机其它站点用户读取。 */
		$old_umask = umask(0077);
		$crt_fp = @fopen($crt_tmp, 'xb');
		$key_fp = @fopen($key_tmp, 'xb');
		umask($old_umask);
		$crt_ok = false;
		$key_ok = false;

		if ($crt_fp) {
			$len = strlen($crt);
			$written = 0;

			while ($written < $len) {
				$n = @fwrite($crt_fp, substr($crt, $written));

				if ($n === false || $n === 0) {
					break;
				}

				$written += $n;
			}

			$flushed = @fflush($crt_fp);
			$closed = @fclose($crt_fp);
			$crt_ok = ($written === $len && $flushed && $closed);
		}

		if ($key_fp) {
			$len = strlen($key);
			$written = 0;

			while ($written < $len) {
				$n = @fwrite($key_fp, substr($key, $written));

				if ($n === false || $n === 0) {
					break;
				}

				$written += $n;
			}

			$flushed = @fflush($key_fp);
			$closed = @fclose($key_fp);
			$key_ok = ($written === $len && $flushed && $closed);
		}

		if (!$crt_ok || !$key_ok) {
			@unlink($crt_tmp);
			@unlink($key_tmp);
			exit("<script language='javascript'>alert('证书写入失败，请检查目录权限或磁盘空间');history.go(-1);</script>");
		}
		/* 面板级私钥收紧为 0600：safe_dir 默认 755，0644 会被同机站点用户读取；
		 * chmod 失败必须中止替换，否则新私钥仍以宽权限落盘。 */
		@chmod($crt_tmp, 0644);
		if (!@chmod($key_tmp, 0600)) {
			@unlink($crt_tmp);
			@unlink($key_tmp);
			exit("<script language='javascript'>alert('设置私钥权限失败，已取消保存');history.go(-1);</script>");
		}

		/* 证书与私钥必须成对切换：原实现先 rename 证书再 rename 私钥，后者失败时
		 * 新证书配旧私钥直接导致面板 TLS 握手失败且旧证书已被覆盖。先把旧文件移到
		 * 随机备份名，任一步失败按逆序恢复旧证书/私钥，成功后清理备份。 */
		$bak_suffix = '.' . getmypid() . '.' . random_int(1000, 999999);
		$crt_bak = $crtfile . '.bak' . $bak_suffix;
		$key_bak = $keyfile . '.bak' . $bak_suffix;
		$has_crt = is_file($crtfile);
		$has_key = is_file($keyfile);
		$pair_ok = true;

		if ($has_crt && !@rename($crtfile, $crt_bak)) {
			$pair_ok = false;
		}
		else if ($has_key && !@rename($keyfile, $key_bak)) {
			if ($has_crt) {
				@rename($crt_bak, $crtfile);
			}
			$pair_ok = false;
		}

		if ($pair_ok && (!@rename($crt_tmp, $crtfile) || !@rename($key_tmp, $keyfile))) {
			@unlink($crtfile);
			@unlink($key_tmp);
			if ($has_crt) {
				@rename($crt_bak, $crtfile);
			}
			if ($has_key) {
				@rename($key_bak, $keyfile);
			}
			$pair_ok = false;
		}

		if (!$pair_ok) {
			@unlink($crt_tmp);
			@unlink($key_tmp);
			exit("<script language='javascript'>alert('证书替换失败，已恢复原证书，请检查目录权限');history.go(-1);</script>");
		}

		@unlink($crt_bak);
		@unlink($key_bak);

		// 证书已落盘但 kangle 没重启时，新证书不会生效；原实现无条件提示保存成功。
		$reboot_ok = apicall('nodes', 'reboot', array('localhost'));

		if ($reboot_ok === false) {
			exit("<script language='javascript'>alert('证书已保存，但面板重启失败，请手动重启容器使新证书生效');history.go(-1);</script>");
		}

		exit("<script language='javascript'>alert('保存成功');history.go(-1);</script>");
	}

	private function check_cert($cert, $key){
		// 非法 PEM 会触发 openssl 扩展 E_WARNING，抑制后按统一提示返回，避免污染输出/日志。
		if(!@openssl_x509_read($cert)) return 'SSL证书填写错误，请检查！';
		if(!@openssl_get_privatekey($key)) return 'SSL证书密钥填写错误，请检查！';
		if(!@openssl_x509_check_private_key($cert, $key)) return 'SSL证书与密钥不匹配！';
		return true;
	}
}

?>