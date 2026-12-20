<?php
/**
 * geoip.ctl.php —— 按地区封禁/放行（vhost 侧）
 *
 * 链路（与 framework/api/geo.api.php 头部注释一致）：
 *   全局 request BEGIN 链 <mark_geo file='...' name='_geo'/>（config.xml 级，
 *   随仓 data/kangle/etc/config.xml 已预置；KGeoMark::supportRuntime()=0，
 *   WHM 管理面 editHtml 实测回 502，故只经配置文件挂载 + kangle -r 生效）
 *   → 内核查文本库给请求打地区标签（伪 header `_geo`，层级各段一行）
 *   → vhost BEGIN 链引用本空间表 !deny_geo / !allow_geo，
 *     表内链 = acl_header('_geo') + deny / allow。
 *
 * 降级（主验收路径）：IP 文本库缺失/格式不对或全局链未挂 mark_geo，
 * apicall('geo','isSupported') 恒 false → 本页显示「地区数据库未就绪」，
 * 导航链接由 head.html 的 {{if $geo_supported}} 隐藏；所有写操作 403 拒绝。
 *
 * 风格对齐 banip.ctl.php：needRole('vhost') + Access(getRole('vhost')) +
 * checkAccess + updateVhostSyncseq；写操作额外走 audit() 与 JSON 响应
 * （对齐上游 easypanel banip.ctl.php 的 geoJson 约定，便于前端统一处理）。
 */
needRole('vhost');

class GeoipControl extends Control
{
	/** 地区封禁表（! 前缀 = per-vhost access 表，同 !deny_vhost_ip 约定） */
	const DENY_TABLE = '!deny_geo';

	/** 地区放行表 */
	const ALLOW_TABLE = '!allow_geo';

	const BEGIN = 'BEGIN';

	private $access;

	/** 最近一次探测结果缓存（本请求内） */
	private $geo_status = null;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	/**
	 * 页面入口（验收锚点：不可用时必须含「地区数据库未就绪」）
	 */
	public function show()
	{
		// 能力探测与地区链读取需等待内核/WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$check_result = apicall('access', 'checkAccess', array());

		if ($check_result !== true) {
			return $this->show_msg($check_result);
		}

		$status = $this->status(false);
		$supported = !empty($status['available']);
		$this->assign('geo_supported', $supported);
		$this->assign('breadcrumb', '地区封禁');

		if (!$supported) {
			$this->assign('geo_hint', $this->hint($status));
			$this->assign('geo_status', $status);
			return $this->_tpl->fetch('geoip/form.html');
		}

		$this->assign('geo_hint', '');
		$this->assign('geo_status', $status);
		$this->assign('deny_on', $this->access->findChain(self::BEGIN, self::DENY_TABLE) != false ? 1 : 0);
		$this->assign('allow_on', $this->access->findChain(self::BEGIN, self::ALLOW_TABLE) != false ? 1 : 0);
		$this->assign('deny_regions', $this->regionRules(self::DENY_TABLE));
		$this->assign('allow_regions', $this->regionRules(self::ALLOW_TABLE));

		// 地区树内联进模板：仅含 CJK/字母，json_encode 的 HEX_* 旗标兜底 HTML 安全
		$tree = apicall('geo', 'regions', array());
		$this->assign('regions_json', json_encode(
			is_array($tree) ? $tree : array(),
			JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		));

		return $this->_tpl->fetch('geoip/form.html');
	}

	/**
	 * ajax：数据源/能力探测（验收锚点：a=checkSource 返回 JSON，
	 * 降级态含 "available":false 与 "hint":"geo_mark_download"）
	 *
	 * GET 即可，只读不写。refresh=1 强制重探（重探入口按钮使用）。
	 */
	public function checkSource()
	{
		$refresh = isset($_REQUEST['refresh']) && $_REQUEST['refresh'] == '1';
		if ($refresh) {
			// 强制重探会 grep 内核并写设置缓存：必须 POST（CSRF token 保护）。
			$this->require_post();
		}
		// 探测可能访问内核/WHM（缓存未命中或强制刷新），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$status = $this->status($refresh);

		$ret = array(
			'code' => 200,
			'available' => !empty($status['available']) ? true : false,
			'kernel' => !empty($status['kernel']) ? true : false,
			'chain' => !empty($status['chain']) ? true : false,
			'data' => !empty($status['data']) ? true : false,
			'hint' => isset($status['hint']) ? strval($status['hint']) : '',
			'checked_at' => isset($status['checked_at']) ? intval($status['checked_at']) : 0,
		);

		$this->json_exit($ret);
	}

	/**
	 * ajax：开/关 地区封禁(deny) 或 地区放行(allow) 的 BEGIN 链
	 */
	public function switchGeo()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$this->requireGeo();
		$mode = $this->modeParam();
		$table = $this->tableOf($mode);
		$status = intval(ep_request_str('status', '-1', null, false));

		if ($status !== 1 && $status !== 2) {
			$this->json_exit(array('code' => 400, 'msg' => '参数错误'));
		}

		$exists = $this->access->findChain(self::BEGIN, $table);
		$vhost = getRole('vhost');

		if ($status === 1) {
			$ok = $this->ensureTables(array($table, self::BEGIN));

			if ($ok && $exists == false) {
				$arr = array('action' => 'table:' . $table, 'name' => $table);
				$ok = $this->access->addChain(self::BEGIN, $arr);

				if ($ok && $mode === 'allow') {
					// allow 必须排在 deny 前才有一票放行语义（见类头链路注释）：
					// 重新入链把 !allow_geo 提到 !deny_geo 之前
					$ok = $this->moveBeforeDeny();
				}
			}
		}
		else {
			$ok = ($exists == false) || $this->access->delChainByName(self::BEGIN, $table);
		}

		if (!$ok) {
			audit('geoip', 'switchGeo', $vhost, 'error', array('mode' => $mode, 'status' => $status));
			$this->json_exit(array('code' => 500, 'msg' => '保存地区' . $this->labelOf($mode) . '开关失败'));
		}

		apicall('vhost', 'updateVhostSyncseq', array($vhost));
		audit('geoip', 'switchGeo', $vhost, 'success', array('mode' => $mode, 'status' => $status));
		$this->json_exit(array('code' => 200, 'msg' => '成功'));
	}

	/**
	 * ajax：增加一条地区规则
	 */
	public function addRegion()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$this->requireGeo();
		$mode = $this->modeParam();
		$table = $this->tableOf($mode);
		$vhost = getRole('vhost');

		$path = apicall('geo', 'selection', array(
			isset($_REQUEST['continent']) ? filterParam($_REQUEST['continent']) : '',
			isset($_REQUEST['country']) ? filterParam($_REQUEST['country']) : '',
			isset($_REQUEST['province']) ? filterParam($_REQUEST['province']) : '',
		));

		if ($path === false) {
			audit('geoip', 'addRegion', $vhost, 'deny', array('mode' => $mode, 'reason' => 'invalid_selection'));
			$this->json_exit(array('code' => 400, 'msg' => '请选择有效的大洲、国家和省份'));
		}

		$name = implode(' / ', $path);

		foreach ($this->regionRules($table) as $rule) {
			if ($rule['region'] === $name) {
				$this->json_exit(array('code' => 400, 'msg' => '该地区已在' . $this->labelOf($mode) . '中'));
			}
		}

		// acl_header 匹配 mark_geo 打上的伪头 _geo。
		// 内核实测（kangle 3.5.21 企业版，远端容器）：mark_geo 的数据文件为
		// 文本格式（*地区标签行 + IP范围行 交替），标签串是层级各段按行存储
		//（如 *亚洲*中国大陆*北京 → "亚洲\n中国大陆\n北京"），且内核匹配
		// 开启 PCRE 多行模式（^德国$ 可命中标签中的某一行；跨行 .* 不可达）。
		// 因此不能把整条路径拼成单一正则（'^欧洲 \/ 德国$' 恒不命中，即
		// 验收报告所述"真实拦截被阻塞"的第二层根因），而是每段生成一个
		// 锚定 ^段$ 的 acl_header 模型，内核同链多模型为 AND 语义（实测：
		// 两个模型同时存在才 403）——段集完全包含 ⇔ 层级精确匹配：
		//   洲级 [欧洲]：所有欧洲标签都含该行 → 拦；
		//   国家级 [欧洲,德国]：须同含两行 → 精确到国；
		//   省级 [亚洲,中国大陆,北京]：同含三行 → 精确到市，且不会误伤
		//   他国同名段（如 '美国*加利福尼亚' 不含 '北京' 行）。
		if (!$this->addRegionRule($table, $mode, $path, $name)) {
			audit('geoip', 'addRegion', $name, 'error', array('mode' => $mode));
			$this->json_exit(array('code' => 500, 'msg' => '增加地区' . $this->labelOf($mode) . '失败'));
		}

		apicall('vhost', 'updateVhostSyncseq', array($vhost));
		audit('geoip', 'addRegion', $name, 'success', array('mode' => $mode));
		$this->json_exit(array('code' => 200, 'msg' => '成功'));
	}

	/**
	 * 一键添加「屏蔽全部境外」预设：除亚洲外每个大洲各加一条封禁规则。
	 *
	 * 对应「一键屏蔽洲域 IP」：用户无需逐个大洲下拉选择，点一次即可封禁
	 * 欧洲 / 非洲 / 北美洲 / 南美洲 / 大洋洲 / 南极洲；亚洲保持放行，
	 * 后续可逐条删除或再单独封禁某个国家。幂等：已存在的规则自动跳过。
	 */
	public function addPreset()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$this->requireGeo();
		$preset = isset($_REQUEST['preset']) ? strtolower(filterParam($_REQUEST['preset'])) : '';

		if ($preset !== 'overseas') {
			$this->json_exit(array('code' => 400, 'msg' => '未知的一键预设'));
		}

		$tree = apicall('geo', 'regions', array());

		if (!is_array($tree) || count($tree) === 0) {
			$this->json_exit(array('code' => 500, 'msg' => '无法读取地区树'));
		}

		$existing = array();

		foreach ($this->regionRules(self::DENY_TABLE) as $rule) {
			$existing[$rule['region']] = true;
		}

		$added = 0;
		$skipped = 0;
		$failed = 0;
		$targets = array();

		foreach ($tree as $continent => $countries) {
			// 亚洲不封禁：一键预设面向「屏蔽境外访问」的常见场景
			if ($continent === '亚洲') {
				continue;
			}

			if (isset($existing[$continent])) {
				$skipped++;
				continue;
			}

			$targets[] = $continent;
		}

		if (!empty($targets)) {
			/* 低负载：一条批量预设最多 6 个大洲，原实现每条规则都 ensureTable()
			 * 拉一次完整表列表（6 次 WHM 往返）；整批只确保一次表存在。 */
			if (!$this->ensureTable(self::DENY_TABLE)) {
				audit('geoip', 'addPreset', 'overseas', 'error', array('reason' => 'cannot_create_table'));
				$this->json_exit(array('code' => 500, 'msg' => '无法创建地区封禁规则表'));
			}

			foreach ($targets as $continent) {
				if ($this->addRegionRule(self::DENY_TABLE, 'deny', array($continent), $continent, true)) {
					$added++;
				}
				else {
					$failed++;
				}
			}
		}

		// 有规则就必须把封禁表挂到 BEGIN，否则规则不生效
		if ($added > 0) {
			$begin = $this->ensureTable(self::BEGIN);

			if ($begin && $this->access->findChain(self::BEGIN, self::DENY_TABLE) == false) {
				$begin = $this->access->addChain(self::BEGIN, array(
					'action' => 'table:' . self::DENY_TABLE,
					'name' => self::DENY_TABLE,
				));
			}

			if (!$begin) {
				audit('geoip', 'addPreset', 'overseas', 'error', array('added' => $added, 'failed' => $failed));
				$this->json_exit(array('code' => 500, 'msg' => '规则已写入但启用封禁表失败'));
			}

			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		}

		audit('geoip', 'addPreset', 'overseas', $failed === 0 ? 'success' : 'error', array(
			'added' => $added,
			'skipped' => $skipped,
			'failed' => $failed,
		));

		if ($failed > 0) {
			$this->json_exit(array('code' => 500, 'msg' => '部分大洲封禁失败（成功 ' . $added . ' / 失败 ' . $failed . '）'));
		}

		$this->json_exit(array(
			'code' => 200,
			'msg' => '已封禁境外 ' . $added . ' 个大洲' . ($skipped > 0 ? '，已存在 ' . $skipped . ' 个' : ''),
		));
	}

	/**
	 * ajax：删除一条地区规则（按表内序号，与列表渲染同源）
	 */
	public function delRegion()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$this->requireGeo();
		$mode = $this->modeParam();
		$table = $this->tableOf($mode);
		$id = intval(ep_request_str('id', '-1', null, false));

		if ($id < 0) {
			$this->json_exit(array('code' => 400, 'msg' => '地区规则不存在'));
		}

		if (!$this->access->delChain($table, $id)) {
			audit('geoip', 'delRegion', $table, 'error', array('mode' => $mode, 'id' => $id));
			$this->json_exit(array('code' => 500, 'msg' => '删除失败'));
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		audit('geoip', 'delRegion', $table, 'success', array('mode' => $mode, 'id' => $id));
		$this->json_exit(array('code' => 200, 'msg' => '成功'));
	}

	/**
	 * ajax：清空某张地区表的全部规则（不动 BEGIN 开关链）
	 */
	public function delRegionAll()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$this->requireGeo();
		$mode = $this->modeParam();
		$table = $this->tableOf($mode);

		if (!$this->access->emptyTable($table)) {
			audit('geoip', 'delRegionAll', $table, 'error', array('mode' => $mode));
			$this->json_exit(array('code' => 500, 'msg' => '清空失败'));
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		audit('geoip', 'delRegionAll', $table, 'success', array('mode' => $mode));
		$this->json_exit(array('code' => 200, 'msg' => '成功'));
	}

	/* ---------------- 私有辅助 ---------------- */

	/**
	 * 写入一条地区规则（addRegion / addPreset 共用）。
	 *
	 * 每段生成一个 acl_header('_geo') + ^段$ 模型，同链多模型为 AND 语义，
	 * 实现层级精确匹配；详见 addRegion 内的内核实测注释。
	 *
	 * @param string $table 目标表
	 * @param string $mode  deny|allow
	 * @param array  $path   地区路径段
	 * @param string $name   规则显示名
	 * @param bool   $table_ready 调用方已确保目标表存在（批量调用省去重复 listTable）
	 * @return bool
	 */
	private function addRegionRule($table, $mode, $path, $name, $table_ready = false)
	{
		// 参数形态对齐 response.ctl.php addGzip 的 header/val/regex。
		$models = array('acl_header' => array());

		foreach ($path as $seg) {
			$models['acl_header'][] = array(
				'header' => '_geo',
				'val' => '^' . preg_quote($seg, '/') . '$',
				'regex' => 1,
			);
		}

		$arr = array('action' => $mode === 'allow' ? 'allow' : 'deny', 'name' => $name);

		return ($table_ready || $this->ensureTable($table)) && $this->access->addChain($table, $arr, $models);
	}

	/**
	 * 探测状态（本请求内 memo；refresh=true 穿透 API 层缓存）
	 */
	private function status($refresh = false)
	{
		if ($this->geo_status === null || $refresh === true) {
			$status = apicall('geo', 'checkSource', array($refresh));
			$this->geo_status = is_array($status) ? $status : array('available' => false, 'hint' => 'kernel_missing');
		}

		return $this->geo_status;
	}

	private function hint($status)
	{
		$msg = apicall('geo', 'hintText', array($status));
		return is_scalar($msg) && $msg !== '' ? $msg : '地区数据库未就绪。';
	}

	/**
	 * 写操作统一门槛：vhost 权限 + 地区能力可用。
	 * 不可用时 JSON 403（降级路径下前端也不会出这些按钮，双保险）。
	 */
	private function requireGeo()
	{
		$permission = apicall('access', 'checkAccess', array());

		if ($permission !== true) {
			$reason = is_scalar($permission) ? strval($permission) : '';
			audit('geoip', 'denied', getRole('vhost'), 'deny', array('reason' => $reason));
			$this->json_exit(array('code' => 403, 'msg' => $reason));
		}

		if (empty($this->status(false)['available'])) {
			$this->json_exit(array('code' => 403, 'msg' => '地区数据库未就绪：' . $this->hint($this->status(false))));
		}
	}

	/**
	 * mode 参数：deny=封禁（缺省）| allow=放行
	 */
	private function modeParam()
	{
		$mode = isset($_REQUEST['mode']) ? strtolower(filterParam($_REQUEST['mode'])) : 'deny';

		if ($mode !== 'allow') {
			$mode = 'deny';
		}

		return $mode;
	}

	private function tableOf($mode)
	{
		return $mode === 'allow' ? self::ALLOW_TABLE : self::DENY_TABLE;
	}

	private function labelOf($mode)
	{
		return $mode === 'allow' ? '放行' : '封禁';
	}

	/**
	 * 表存在则跳过，否则创建（同 banip addTable 语义，返回 bool 不渲染错误页）
	 *
	 * 修复（geo-region-blocking 500 缺陷根因）：Access::listTable() 经
	 * WhmResult::add($node->getName(), $node[0]) 返回的是 SimpleXMLElement
	 * 节点数组，不是字符串数组。此前用严格比较 in_array($name, $tables, true)
	 * 判存在，恒为 false → 已存在的表（如内核预置的 BEGIN、首次创建后残留的
	 * !deny_geo）被误判为缺失 → 再次 addTable → 内核回 status="500 表名称重名
	 * 错误" → switchGeo / addRegion 整体报 500。上游 banip / whitelist 对
	 * listTable 一律按字符串松比较，这里统一先 (string) 转型再比对。
	 */
	private function ensureTable($name)
	{
		return $this->ensureTables(array($name));
	}

	/**
	 * 一次 WHM list_table 调用确保多张表存在（缺失项逐个创建）。
	 *
	 * switchGeo 原先分别调用两次 ensureTable()，每次都会拉一遍完整表列表；
	 * 多张表一并收敛到一次往返，降低 WHM 压力。
	 *
	 * @param array $names
	 * @return bool
	 */
	private function ensureTables($names)
	{
		$tables = $this->access->listTable();

		if ($tables === false) {
			return false;
		}

		$existing = array();

		foreach ($tables as $table) {
			$existing[(string) $table] = true;
		}

		foreach ($names as $name) {
			if (isset($existing[$name])) {
				continue;
			}

			if (!$this->access->addTable($name)) {
				return false;
			}

			$existing[$name] = true;
		}

		return true;
	}

	/**
	 * 读某地区表规则列表：[{id, region}]（region 取链 name，同上游 geoRules）
	 */
	private function regionRules($table)
	{
		$rows = array();
		$chains = $this->access->listChain($table, 1);
		$id = 0;

		foreach ($chains ? $chains->children() : array() as $chain) {
			$rows[] = array('id' => $id++, 'region' => (string) $chain['name']);
		}

		return $rows;
	}

	/**
	 * 把 BEGIN 里的 !allow_geo 链提到 !deny_geo 之前：
	 * kangle 按链序求值，allow 短路后 deny 表不再命中。实现为「删后重加入」——
	 * addChain 恒追加到表尾，所以先删 deny 链再补回，让 allow 落在前面。
	 * 若当前没有 deny 链则无事可做。
	 *
	 * @return bool
	 */
	private function moveBeforeDeny()
	{
		$deny_exists = $this->access->findChain(self::BEGIN, self::DENY_TABLE);

		if ($deny_exists == false) {
			return true;
		}

		$ok = $this->access->delChainByName(self::BEGIN, self::DENY_TABLE);

		if ($ok) {
			$ok = $this->access->addChain(self::BEGIN, array(
				'action' => 'table:' . self::DENY_TABLE,
				'name' => self::DENY_TABLE,
			));
		}

		return $ok;
	}

	private function json_exit($arr)
	{
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		exit(json_encode($arr));
	}

	private function show_msg($msg)
	{
		$msg = is_scalar($msg) ? strval($msg) : '操作失败，请重试';
		$this->_tpl->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}
}

?>
