<?php
needRole('admin');
class SettingControl extends Control
{
	public function setFrom()
	{
		// 只读表单页：渲染前先释放文件会话锁，避免阻塞同浏览器并发请求。
		ep_session_release_lock();
		return $this->fetch('setting/setFrom.html');
	}

	public function index()
	{
		// 系统设置页读取配置与磁盘统计，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		@load_conf('pub:settingrule');
		@load_conf('pub:setting');

		$settingrule = (isset($GLOBALS['settingrule']) && is_array($GLOBALS['settingrule']))
			? $GLOBALS['settingrule'] : array();
		$setting_cfg = (isset($GLOBALS['setting_cfg']) && is_array($GLOBALS['setting_cfg']))
			? $GLOBALS['setting_cfg'] : array();

		$sub = ep_request_str('sub');

		// B1：系统资源卡片依赖的三个磁盘变量必须在任何返回分支之前赋值；
		// 原实现只在正常分支赋值，settingrule 缺失的提示页会因未定义键告警。
		list($disk_pct, $disk_used, $disk_total) = $this->diskInfo('/home/ftp');
		$this->assign('disk_pct', $disk_pct);
		$this->assign('disk_used', $disk_used);
		$this->assign('disk_total', $disk_total);

		// 配置文件（settingrule）缺失时优雅提示，避免裸 500 / 空白页
		if (empty($settingrule)) {
			$this->assign('msg', '系统设置规则未配置（settingrule 配置文件缺失），请联系管理员或完成安装初始化。');
			$this->assign('env', array());
			$this->assign('val', $setting_cfg);
			$this->assign('sub', $sub);
			return $this->fetch('setting/show.html');
		}

		// 未指定 sub 或指定的分组不存在时，默认取第一个分组
		if ($sub === '' || !isset($settingrule[$sub])) {
			$keys = array_keys($settingrule);
			$sub = $keys[0];
		}

		$info = $settingrule[$sub];
		$this->assign('env', $info);
		$this->assign('val', $setting_cfg);
		$this->assign('sub', $sub);

		return $this->fetch('setting/show.html');
	}

	/**
	 * 计算指定挂载点的磁盘占用（B1）
	 *
	 * 取不到时返回 0 / '-'，保证模板不会因为除零或空值而报错。
	 *
	 * @param string $path
	 * @return array [pct(int), used(string), total(string)]
	 */
	private function diskInfo($path)
	{
		$total = @disk_total_space($path);
		$free = @disk_free_space($path);

		if (!is_float($total) && !is_int($total) && !is_string($total)) {
			$total = 0;
		}
		$total = floatval($total);
		$free = floatval($free);

		if ($total <= 0) {
			return array(0, '-', '-');
		}

		$used = max(0, $total - $free);
		$pct = intval(round($used / $total * 100));

		return array($pct, $this->humanSize($used), $this->humanSize($total));
	}

	/**
	 * 人类可读的文件大小（与 filemanager.api.php 同口径）
	 */
	private function humanSize($bytes)
	{
		$bytes = floatval($bytes);
		$units = array('B', 'KB', 'MB', 'GB', 'TB');
		$i = 0;

		while ($bytes >= 1024 && $i < count($units) - 1) {
			$bytes /= 1024;
			++$i;
		}

		return ($i === 0 ? intval($bytes) : number_format($bytes, 1)) . ' ' . $units[$i];
	}

	public function add()
	{
		$this->require_post();
		// 写入单项设置前释放文件会话锁（后续无需再写会话）。
		ep_session_release_lock();
		$name = ep_request_str('name', '', null, false);
		$value = ep_request_str('value', '', null, false);

		if ($name === '') {
			return;
		}

		daocall('setting', 'add', array($name, $value));
	}

	public function set()
	{
		$this->require_post();
		@load_conf('pub:settingrule');

		$names = isset($_REQUEST['name']) ? $_REQUEST['name'] : array();
		$sub = ep_request_str('sub', '', null, false);

		// 请求体可能被构造为 name[]=... 或 sub=不存在的分组。
		// 这里先做结构校验，避免 foreach 非数组、读取未定义分组键，
		// 以及把数组值写进只接受字符串的配置表。
		if (!is_array($names) || !isset($GLOBALS['settingrule'][$sub]) || !is_array($GLOBALS['settingrule'][$sub])) {
			$this->_tpl->assign('msg', '参数错误');
			return $this->index();
		}

		$save_failed = '';
		/* 可靠性 + 低负载：整批设置在单个事务内写入。中途某项校验/写库失败时
		 * 回滚已写入的前几项，避免「界面提示保存失败、配置已半生效」；全部成功
		 * 只提交一次，减少多次 SQLite 自动提交开销。数据库不支持事务时退回旧行为。 */
		$in_tx = false;

		try {
			$in_tx = (bool) daocall('setting', 'begin', array());
		}
		catch (Throwable $e) {
			$in_tx = false;
		}

		foreach ($names as $name) {
			if (!is_string($name) || !isset($GLOBALS['settingrule'][$sub][$name]) || !is_array($GLOBALS['settingrule'][$sub][$name])) {
				continue;
			}

			$value = isset($_REQUEST[$name]) ? $_REQUEST[$name] : '';

			if (!is_scalar($value)) {
				continue;
			}

			$value = strval($value);

			if (!empty($GLOBALS['settingrule'][$sub][$name]['password']) && $value === '') {
				continue;
			}

			$ret = apicall('tplenv', 'checkEnv', array($name, $value, $GLOBALS['settingrule'][$sub]));

			if ($ret != ENV_CHECK_SUCCESS) {
				if ($in_tx) {
					try {
						daocall('setting', 'rollBack', array());
					}
					catch (Throwable $e) {
					}
					$in_tx = false;
				}

				// 语言包可选，缺失时回退为配置键名，避免提示里出现空标签。
				$locale = ep_locale();
				$label = isset($GLOBALS['lang'][$locale][$name]) ? $GLOBALS['lang'][$locale][$name] : $name;
				$this->_tpl->assign('msg', '设置:' . $label . ' 失败');
				$list = daocall('setting', 'getAll');
				apicall('utils', 'writeConfig', array($list, 'name', 'setting'));
				return $this->index();
			}

			// 数据库写入失败时原实现继续循环并最终提示成功，设置实际仍是旧值。
			if (!daocall('setting', 'add', array($name, $value))) {
				$save_failed = $name;

				if ($in_tx) {
					try {
						daocall('setting', 'rollBack', array());
					}
					catch (Throwable $e) {
					}
					$in_tx = false;
				}

				break;
			}
		}

		if ($in_tx) {
			try {
				if (daocall('setting', 'commit', array()) === false) {
					if ($save_failed === '') {
						$save_failed = '事务提交失败';
					}

					try {
						daocall('setting', 'rollBack', array());
					}
					catch (Throwable $e) {
					}
				}
			}
			catch (Throwable $e) {
				if ($save_failed === '') {
					$save_failed = '事务提交失败';
				}

				try {
					daocall('setting', 'rollBack', array());
				}
				catch (Throwable $e2) {
				}
			}
		}

		$list = daocall('setting', 'getAll');

		if ($save_failed !== '') {
			apicall('utils', 'writeConfig', array($list, 'name', 'setting'));
			$this->_tpl->assign('msg', '设置保存失败：' . $save_failed . '（数据库写入异常）');
			return $this->index();
		}

		// writeConfig 失败（只读 / 磁盘满）时数据库已更新但 setting.cfg.php 仍旧，
		// 面板实际读的还是旧配置；原实现忽略返回值，用户以为设置已生效。
		if (apicall('utils', 'writeConfig', array($list, 'name', 'setting')) === false) {
			$this->_tpl->assign('msg', '设置已写入数据库，但配置文件保存失败（权限或磁盘空间），重启后可能回退旧值');
		}

		return $this->index();
	}
}

?>