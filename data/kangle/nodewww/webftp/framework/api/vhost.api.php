<?php
class VhostAPI extends API
{
	public function __construct()
	{
	}

	/**
	 * 20130106新增入口
	 * @param arr $where_arr
	 * @param string $type
	 * @param arr $fields
	 * @param string $wherestr
	 * @return Ambigous <Mixed, boolean, mixed>
	 */
	public function get($where_arr = null, $type = 'rows', $fields = null, $wherestr = null)
	{
		return daocall('vhost', 'get', array($where_arr, $type, $fields, $wherestr));
	}

	public function getByName($name)
	{
		$arr['name'] = $name;
		$type = 'row';
		return $this->get($arr, $type);
	}

	public function set($where, $arr)
	{
		return daocall('vhost', 'set', array($where, $arr));
	}

	public function setByName($name, $arr)
	{
		$where['name'] = $name;
		return $this->set($where, $arr);
	}

	/**
	 * api本节点同步流量接口，取得流量
	 */
	public function getflow($prefix = '', $revers = 0)
	{
		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		// 节点配置缺失时 makeWhm() 返回 false，直接 ->call() 在 PHP 8 致命，
		// 流量统计 / 站点同步任务都会中断。
		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'dump_flow');
		$whmCall->addParam('prefix', $prefix);
		$whmCall->addParam('revers', $revers);
		return $whm->call($whmCall, 300);
	}

	/**
	 * 增加或修改站点
	 * @param $params
	 */
	public function addVhost($params)
	{
		if (!is_array($params)) {
			setLastError('参数错误');
			return false;
		}

		/* 控制器与 DA API 会把整个 $_REQUEST/$_POST 传进来：数组型字段（如
		 * name[]=x）在 trim()/explode()/modcall() 中会抛 TypeError 或拼出
		 * "Array"；入口统一把非标量值降级为空串，与下游 WhmCall/DAO 容错一致。 */
		foreach ($params as $pk => $pv) {
			if (!is_scalar($pv)) {
				$params[$pk] = '';
			}
		}

		// 集成步修复（上游同款，.temp/repos/easypanel/framework/api/vhost.api.php:59）：
		// 原 `$arr = ''` 在 PHP 7.4 下后续 $arr[...] 写入全部静默失效，
		// 字符串传入 Product::sell() 触发 "Cannot unset string offsets" fatal，
		// 站点创建（?c=product&a=sell）必 500。
		$arr = array();

		/* DA API 等入口只提交部分字段（如 CMD_API_ACCOUNT_USER 仅给
		 * username/package/domain），下游却按完整表单读取 cdn/edit/uid 等键。
		 * 缺失下标在 PHP 8 会逐条告警，trim(null) 还是弃用调用。
		 * 入口处统一归一为历史隐式值（null 的等价取值），判定结果不变。 */
		$is_edit = isset($params['edit']) ? $params['edit'] : 0;

		if (isset($params['cdn']) && $params['cdn'] == 1) {
			$params['subdir_flag'] = 1;
			$params['templete'] = 'html';
			$params['web_quota'] = 0;
			$params['db_quota'] = 0;
			$params['module'] = '';
			$params['max_worker'] = 0;
		}

		$product_id = isset($params['product_id']) && is_scalar($params['product_id']) ? $params['product_id'] : 0;
		$product_name = isset($params['product_name']) && is_scalar($params['product_name']) ? $params['product_name'] : '';

		if (!$is_edit) {
			$vhost_name = isset($params['name']) && is_scalar($params['name']) ? trim(strval($params['name'])) : '';
			$msg = apicall('vhost', 'checkName', array($vhost_name, true));

			if ($msg !== true) {
				if ($msg === false) {
					setLastError('站点名称非法');
					return false;
				}

				setLastError('站点名称错误' . $msg);
				return false;
			}
		}

		if (0 < intval($product_id) || $product_name) {
			if ($product_name) {
				$product_info = daocall('product', 'getProductByName', array($product_name));

				if (!is_array($product_info) || !$product_info) {
					setLastError('产品没找到');
					return false;
				}

				$product_id = (isset($product_info['id']) && is_scalar($product_info['id'])) ? intval($product_info['id']) : 0;
			}
			else {
				$product_info = daocall('product', 'getProduct', array($product_id));

				if (!is_array($product_info) || !$product_info) {
					setLastError('产品没找到');
					return false;
				}
			}

			$arr['product_id'] = $product_id;
			$arr['edit'] = $is_edit;
			$domain_dir_value = (isset($product_info['subdir']) && is_scalar($product_info['subdir'])) ? strval($product_info['subdir']) : '';

			foreach ($product_info as $key => $value) {
				$arr[$key] = is_scalar($value) ? $value : '';
			}
		}
		else {
			$arr = $params;
			$arr['speed_limit'] = intval(isset($params['speed_limit']) ? $params['speed_limit'] : 0) * 1024;
			$arr['ftp_connect'] = intval(isset($params['ftp_connect']) ? $params['ftp_connect'] : 0);
			$arr['ftp_usl'] = intval(isset($params['ftp_usl']) ? $params['ftp_usl'] : 0);
			$arr['ftp_dsl'] = intval(isset($params['ftp_dsl']) ? $params['ftp_dsl'] : 0);
			$arr['htaccess'] = isset($params['htaccess']) ? $params['htaccess'] : '';
			$arr['ssi'] = isset($params['ssi']) ? $params['ssi'] : '';
			$arr['ftp'] = isset($params['ftp']) ? $params['ftp'] : '';
			$arr['access'] = isset($params['access']) ? $params['access'] : '';
			$arr['log_file'] = isset($params['log_file']) ? $params['log_file'] : '';
			$arr['log_handle'] = isset($params['log_handle']) ? $params['log_handle'] : '';
			$arr['ignore_backup'] = isset($params['ignore_backup']) ? $params['ignore_backup'] : '';
			$arr['module'] = isset($params['module']) ? $params['module'] : '';
		}

		$arr['name'] = trim(isset($params['name']) && is_scalar($params['name']) ? strval($params['name']) : '');
		$arr['month'] = intval(isset($params['month']) ? $params['month'] : 0);

		if ($is_edit) {
			$arr['uid'] = trim(isset($params['uid']) && is_scalar($params['uid']) ? strval($params['uid']) : '');
			unset($arr['passwd']);
		}
		else {
			$arr['init'] = 1;
			$arr['passwd'] = trim(isset($params['passwd']) && is_scalar($params['passwd']) ? strval($params['passwd']) : '');
		}

		if (!empty($params['gid']) && is_scalar($params['gid'])) {
			$arr['gid'] = trim(strval($params['gid']));
		}

		if (!empty($params['doc_root']) && is_scalar($params['doc_root'])) {
			$arr['doc_root'] = trim(strval($params['doc_root']));
		}

		if (!empty($params['vhost_domains']) && is_scalar($params['vhost_domains'])) {
			$arr['vhost_domains'] = trim(strval($params['vhost_domains']));
		}

		$product = apicall('product', 'newProduct', array('vhost'));

		if (!is_object($product) || !method_exists($product, 'sell')) {
			setLastError('产品服务不可用');
			return false;
		}

		if ($product->sell($arr['name'], $product_id, $arr)) {
			if (!empty($arr['module'])) {
				$value = $arr['module'] == 'php' ? PHP_DEFAULT_VERSION : IIS_DEFAULT_VERSION;
				apicall('vhostinfo', 'add2', array($arr['name'], 'moduleversion', $value, 101));
			}

			// 预设安全保护：后台已启用 strict/balanced 时新站自动套用严格防护；
			// 预设下发失败只记录告警，绝不阻断建站主流程。
			if (empty($is_edit) && !empty($arr['name'])) {
				try {
					$preset = apicall('secpreset', 'applyForNewVhost', array($arr['name']));

					if (is_array($preset) && !empty($preset['enabled']) && empty($preset['ok'])) {
						$errs = isset($preset['errors']) && is_array($preset['errors']) ? $preset['errors'] : array();
						trigger_error('安全预设应用到新站点失败: ' . $arr['name'] . ' ' . implode('; ', $errs));
					}
				}
				catch (Throwable $e) {
					trigger_error('安全预设应用到新站点异常: ' . $arr['name'] . ' ' . $e->getMessage());
				}

				try {
					$cdnPreset = apicall('cdnpreset', 'applyForNewVhost', array($arr['name']));

					if (is_array($cdnPreset) && !empty($cdnPreset['enabled']) && empty($cdnPreset['ok'])) {
						$errs = isset($cdnPreset['errors']) && is_array($cdnPreset['errors']) ? $cdnPreset['errors'] : array();
						trigger_error('CDN 预设应用到新站点失败: ' . $arr['name'] . ' ' . implode('; ', $errs));
					}
				}
				catch (Throwable $e) {
					trigger_error('CDN 预设应用到新站点异常: ' . $arr['name'] . ' ' . $e->getMessage());
				}
			}

			return true;
		}

		return false;
	}

	/**
	 * 不要直接用这个，而应该用更简单的notice_cdn_changed
	 * @param  $vhostname
	 * 每次加一,并调用后台同步到各节点。
	 */
	public function updateVhostSyncseq($vhostname)
	{
		if (daocall('manynode', 'getCount') <= 0) {
			return false;
		}

		daocall('vhost', 'updateSyncseq', array($vhostname));
		return apicall('cdnPrimary', 'daemon_sync', array('+' . $vhostname));
	}

	/**
	 * 保留账号设置
	 * 防止数据库账号冲掉，设置root,mysql,kangle
	 * 防域名赠送时，无法绑定www的域名，因为这是主域名
	 * @param  $vhostname
	 */
	public function checkVhostname($vhostname)
	{
		$arr = array('mysql', 'root');

		if (in_array($vhostname, $arr)) {
			return false;
		}

		return true;
	}

	public function checkName($name, $checkExsit = true)
	{
		if (!is_scalar($name)) {
			return false;
		}

		$name = strval($name);
		$arr = array('mysql', 'root');

		if (in_array($name, $arr)) {
			return false;
		}

		if (!preg_match('/^[0-9a-z_]{2,16}$/', $name)) {
			return '注册失败：账号只支持英文字母加数字，且不超过16个';
		}

		if ($checkExsit && daocall('vhost', 'getVhost', array($name))) {
			return '该用户名已使用';
		}

		return true;
	}

	public function rebootProcess($vh)
	{
		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'kill_process');
		$whmCall->addParam('vh', $vh);
		return $whm->call($whmCall, 10);
	}

	public function noticeChange($node = 'localhost', $name = null, $init = 0)
	{
		$whm = apicall('nodes', 'makeWhm', array($node));

		// 节点配置缺失时 makeWhm() 返回 false，直接 ->call() 在 PHP 8 致命。
		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'reload_vh');

		if ($name) {
			$whmCall->addParam('name', $name);
		}

		if ($init == 1) {
			$whmCall->addParam('init', 1);
		}

		if (!$whm->call($whmCall)) {
			return false;
		}

		$vhost = daocall('vhost', 'getVhost', array($name));

		if (is_array($vhost) && isset($vhost['module']) && is_scalar($vhost['module']) && $vhost['module'] !== '') {
			$module = strval($vhost['module']);
			modcall($module, $module . '_update', array($vhost));
		}

		return true;
	}

	public function getQuota($user)
	{
		if (!is_array($user)) {
			return false;
		}

		$name = (isset($user['name']) && is_scalar($user['name'])) ? strval($user['name']) : '';

		if ($name === '') {
			return false;
		}

		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		// 与 check_ssl 相同：kangle 不可达时 makeWhm 为 false，直接 ->call 会
		// 触发 PHP 8 Error 使配额/概览页 500。调用方已按 false 处理查询失败。
		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('vhost.whm', 'get_quota', 5);
		$whmCall->addParam('vh', $name);
		$result = $whm->call($whmCall, 5);

		if (!$result) {
			return false;
		}

		$web_limit = $result->get('quota_limit');
		$web_used = $result->get('quota_used');
		$ret['web_limit'] = is_scalar($web_limit) ? strval($web_limit) : '';
		$ret['web_used'] = is_scalar($web_used) ? strval($web_used) : '';
		$db_quota = (isset($user['db_quota']) && is_scalar($user['db_quota'])) ? intval($user['db_quota']) : 0;

		if (0 < $db_quota) {
			$db_type = (isset($user['db_type']) && is_scalar($user['db_type'])) ? strval($user['db_type']) : '';
			$db_name = (isset($user['db_name']) && is_scalar($user['db_name'])) ? strval($user['db_name']) : '';
			$db = apicall('nodes', 'makeDbProduct', array('localhost', $db_type));

			if (is_object($db)) {
				$used = $db->used($db_name);
				$ret['db_limit'] = $user['db_quota'];
				$ret['db_used'] = $used;
			}
		}

		return $ret;
	}

	public function getProduct($name)
	{
		return $_SESSION['product_id'][$name];
	}

	public function getNode($name)
	{
		return 'localhost';
	}

	public function getPrefix()
	{
		return '/home/ftp/';
	}

	public function changeSubtemplete($node, $name, $subtemplete)
	{
		if ($node == null) {
			$node = $this->getNode($name);
		}

		$arr2 = array('subtemplete' => $subtemplete);

		if (daocall('vhost', 'updateVhost', array($name, $arr2))) {
			return $this->noticeChange($node, $name, 1);
		}

		return false;
	}

	public function changeStatus($node, $name, $status)
	{
		$attr = array('status' => $status);

		if (daocall('vhost', 'updateVhost', array($name, $attr))) {
			// 原实现忽略 noticeChange 返回值：数据库已改启停状态但 引擎核心重载
			// 失败时仍返回成功，界面显示已变更而实际流量未切换。必须如实返回失败。
			if (!$this->noticeChange($node, $name)) {
				return false;
			}

			// 单节点部署时 updateVhostSyncseq 正常返回 false（无 manynode），
			// 不能当作失败；只有重载 noticeChange 失败才中止。
			$this->updateVhostSyncseq($name);
			return true;
		}

		return false;
	}

	/**
	 * 判断清理缓存的 URL 是否属于该站点自己的域名。
	 *
	 * 站点面板把用户提交的 url 直接转发给 kangle 与全部 CDN 节点，原实现完全不
	 * 校验归属：任一站点用户都能清掉其它站点的缓存（配合回源放大做拒绝服务，
	 * 或在缓存穿透窗口做投毒）。这里只接受站点已绑定域名（含 * 通配）作为 host，
	 * 带协议/端口/路径/查询的写法都能正确取 host；`demo.com.evil.com`、
	 * `evildemo.com`、`demo.com@evil.com` 这类后缀与用户信息伪装一律不匹配。
	 *
	 * @param mixed $url 用户提交的待清理 URL
	 * @param mixed $vh 站点名；为 null 表示节点侧内部调用（通道已验签）
	 * @return bool
	 */
	public function cleanCacheUrlAllowed($url, $vh)
	{
		if (!is_scalar($url)) {
			return false;
		}

		$url = trim(strval($url));

		// 控制字符与空白会破坏后续匹配语义（例如换行后接另一行 URL）。
		// 即使 $vh 为空（管理员/节点内部调用）也必须先做这一步，避免数组/
		// 空白 URL 进入后续 daemon_sync 拼接触发 TypeError 或异常参数。
		if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url)) {
			return false;
		}

		if ($vh === null || $vh === '') {
			return true;
		}

		// daemon_sync 用 '~' 前缀广播清理，取主机名时先剥掉。
		$url = ltrim($url, '~');
		$host = '';

		if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $url)) {
			$parts = @parse_url($url);
			$host = is_array($parts) && isset($parts['host']) ? $parts['host'] : '';
		}
		else {
			$host = preg_replace('#[/?].*$#', '', $url);
			$host = preg_replace('#:[0-9]+$#', '', $host);
		}

		$host = strtolower(trim(strval($host)));

		if ($host === '' || strpos($host, '/') !== false) {
			return false;
		}

		$domains = daocall('vhostinfo', 'getDomain', array($vh));

		// 查不到域名记录时按「不属于本站」处理，避免库异常时放开。
		if (!is_array($domains) || !$domains) {
			return false;
		}

		foreach ($domains as $domain) {
			$name = isset($domain['name']) ? strtolower(trim(strval($domain['name']))) : '';

			if ($name === '') {
				continue;
			}

			if ($name[0] === '*') {
				$suffix = substr($name, 1);

				if ($suffix !== '' && substr($host, -strlen($suffix)) === $suffix) {
					return true;
				}

				continue;
			}

			if ($host === $name) {
				return true;
			}
		}

		return false;
	}

	public function cleanCache($url, $vh = null, $need_sync = true)
	{
		/* 先校验归属再转发：kangle 与 CDN 都不认识「站点」这个概念，一旦把
		 * 跨站 URL 发出去就再也无法收回。 */
		if (!$this->cleanCacheUrlAllowed($url, $vh)) {
			setLastError('只能清理本站域名下的缓存');
			return false;
		}

		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		if (!$whm) {
			setLastError('清除缓存失败,请联系管理员');
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'clean_cache');
		$whmCall->addParam('url', $url);
		$result = $whm->call($whmCall);

		if ($need_sync) {
			if (0 < daocall('manynode', 'getCount')) {
				apicall('cdnPrimary', 'daemon_sync', array('~' . $url));
			}
		}

		return $result;
	}

	/**
	 *
	 * 更改虚拟主机的ftp密码，
	 * @param  $node 节点，可为null
	 * @param  $user ftp名
	 * @param  $passwd 密码
	 */
	public function changePassword($node, $name, $passwd)
	{
		return daocall('vhost', 'updatePassword', array($name, $passwd));
	}

	/** 域名事务提交后再重载；批量导入只需一次，迁移时先释放原站点配置。 */
	public function reloadDomainBindings($user, $previous = null)
	{
		if ($previous !== null && $previous !== $user) {
			$this->noticeChange($this->getNode($previous), $previous);
		}
		$this->noticeChange($this->getNode($user), $user);
	}

	public function delInfo($user, $name, $type, $value = null)
	{
		$node = $this->getNode($user);

		if (!daocall('vhostinfo', 'delInfo', array($user, $name, $type, $value))) {
			return false;
		}

		/* 记录已从库中删除。noticeChange() 在节点配置缺失或 reload_vh 失败时
		 * 返回 false，若把它当成删除失败，调用方会提示「删除域名失败」并跳过
		 * 证书清理，用户重试时又找不到记录。reload 属于尽力而为的副作用，
		 * 不应反转已完成的删除结果。 */
		$this->noticeChange($node, $user);

		return true;
	}

	public function addInfos($user, $infos)
	{
		foreach ($infos as $info) {
			daocall('vhostinfo', 'addInfo', array($user, $info[0], $info[1], $info[2], $info[3]));
		}
	}

	/**
	 *
	 * Enter description here ...
	 * @param  $user
	 * @param  $name
	 * @param  $type
	 * @param  $value
	 * @param  $multi false为不许重复，true为允许重复。
	 */
	public function addInfo($user, $name, $type, $value, $multi = true, $id = 1000)
	{
		$node = $this->getNode($user);

		if (daocall('vhostinfo', 'addInfo', array($user, $name, $type, $value, $multi, $id))) {
			/* 记录已写入库。noticeChange() 在节点配置缺失或 reload_vh 失败时返回
			 * false，若把它当成添加失败，调用方会提示「绑定失败」并跳过后续步骤，
			 * 而记录实际已存在；reload 属尽力而为的副作用，不应反转写入结果。 */
			$this->noticeChange($node, $user);
			return true;
		}

		return false;
	}

	public function updateInfo($user, $name, $arr, $type = 0)
	{
		$node = $this->getNode($user);

		if (daocall('vhostinfo', 'updateInfo', array($user, $name, $arr, $type))) {
			/* 同 delInfo()/addInfo()：以库写入结果为准。PHP 版本切换（index.ctl.php
			 * 与 modules/php/php.php::php_call）依赖本方法返回 true 才继续写
			 * moduleversion；reload 失败时若返回 false，handler 已是新版本而
			 * moduleversion 仍是旧值，界面显示与实际运行版本不一致。 */
			$this->noticeChange($node, $user);
			return true;
		}

		return false;
	}

	public function updateAll($arr, $where_arr)
	{
		if (daocall('vhost', 'updateAll', array($arr, $where_arr))) {
			return $this->noticeChange();
		}

		return false;
	}

	public function check_ssl($vhost)
	{
		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		// kangle 不可达时 makeWhm 返回 false；原实现直接 ->call 会触发 PHP 8
		// Error，导致 SSL 配置页 500。这里降级返回 null，由调用方区分“查询失败”。
		if (!$whm) {
			return null;
		}

		$whmCall = new WhmCall('core.whm', 'check_ssl');
		$whmCall->addParam('vh', $vhost);
		$result = $whm->call($whmCall);

		if (!$result) {
			return null;
		}

		return $result->get('ssl');
	}

	/**
	 *
	 * Enter description here ...
	 * @param unknown_type $node
	 * @param unknown_type $name
	 * @param unknown_type $attr
	 * @deprecated 使用noticeChange
	 */
	private function sqliteUpdateVirtualHost($node, $name, $attr)
	{
		$whm = apicall('nodes', 'makeWhm', array($node));

		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'reload_vh');
		$whmCall->addParam('name', $name);
		$key = array_keys($attr);
		$i = 0;

		while ($i < count($key)) {
			$whmCall->addParam($key[$i], $attr[$key[$i]]);
			++$i;
		}

		return $whm->call($whmCall);
	}

	public function resync($vh, $sync_db = true, $init = true)
	{
		if (!is_array($vh)) {
			$attr = daocall('vhost', 'getVhost', array($vh, null));
		}
		else {
			$attr = $vh;
		}

		// 站点已删除/查询失败时 getVhost 返回 false：继续对 false 写下标会触发
		// PHP 8.1 的 false→array 弃用，且 sync() 拿到缺 name 的残缺数组只会
		// 制造一次空转/半失败的重建。直接失败，由调用方拿到明确的 false。
		if (!is_array($attr)) {
			return false;
		}

		$attr['node'] = 'localhost';
		return $this->sync($attr, $sync_db, $init);
	}

	public function sync($attr, $sync_db = true, $init = true)
	{
		$attr['resync'] = '1';

		if ($init) {
			$attr['init'] = '1';
		}

		if (!$sync_db) {
			$attr['db_quota'] = 0;
		}

		$product = apicall('product', 'newProduct', array('vhost'));

		if (!$product->sync($attr['name'], $attr, $attr)) {
			return false;
		}

		apicall('cron', 'sync', array($attr));
		return $product->syncExtraInfo($attr['name'], $attr['node']);
	}

	public function del($node, $name)
	{
		$name = is_scalar($name) ? strval($name) : '';

		if ($name === '') {
			return false;
		}

		$vhost = daocall('vhost', 'getVhost', array($name));
		/* 站点行读取失败时 getVhost 返回 false，直接取 module/cron 下标在 PHP 8
		 * 会告警；这里只据原值清理模块与计划任务，行缺失时本就无内容需清理。 */
		$vhost = is_array($vhost) ? $vhost : array();

		/* 站点信息与站点行必须原子删除：原实现忽略两步 DAO 返回值，数据库异常时
		 * 仍继续销毁 kangle 配置/phpini 并返回成功，留下「引擎已删、库仍在」的
		 * 不一致站点（同名重建撞唯一键/无法管理）。单事务内完成，失败回滚中止。 */
		$in_tx = false;

		try {
			$in_tx = (bool) daocall('vhost', 'begin', array());
		}
		catch (Throwable $e) {
			$in_tx = false;
		}

		$del_ok = true;

		try {
			if (daocall('vhostinfo', 'delAllInfo', array($name)) === false) {
				$del_ok = false;
			}

			if ($del_ok && daocall('vhost', 'delVhost', array($name)) === false) {
				$del_ok = false;
			}

			if ($in_tx && $del_ok && daocall('vhost', 'commit', array()) === false) {
				$del_ok = false;
			}
		}
		catch (Throwable $e) {
			$del_ok = false;
		}

		if (!$del_ok) {
			if ($in_tx) {
				try {
					daocall('vhost', 'rollback', array());
				}
				catch (Throwable $e) {
				}
			}

			return false;
		}

		if (0 < daocall('manynode', 'getCount')) {
			apicall('cdnPrimary', 'daemon_sync', array('-' . $name));
		}

		$module = isset($vhost['module']) ? $vhost['module'] : '';

		if (isset($vhost['cron']) && 0 < $vhost['cron']) {
			apicall('cron', 'delAll', array($name));
		}

		if ($module) {
			@modcall($module, $module . '_destroy', array($vhost));
		}

		apicall('httpauth', 'delAll', array($name));
		$no_del_data = daocall('setting', 'get', array('no_del_data'));

		if (!$no_del_data) {
			/* 站点行缺失（重复删除 / DA 删除不存在的账号）时上面已归一为
			 * array()，继续直取下标的字段一律用 empty/isset 判定，避免 PHP 8
			 * 的 Undefined array key 告警。 */
			if (!empty($vhost['db_quota'])) {
				$db = apicall('nodes', 'makeDbProduct', array(
					'localhost',
					isset($vhost['db_type']) ? $vhost['db_type'] : ''
				));

				if (is_object($db)) {
					$db->remove($vhost['db_name']);
				}
			}

			$whm = apicall('nodes', 'makeWhm', array($node));

			// 节点配置缺失时 makeWhm() 返回 false，后续 @$whm->call() 在 PHP 8
			// 依旧是致命错误（@ 只抑制告警，不拦 Error）。此时数据库记录已删，
			// 必须返回失败让上层感知「站点未从 kangle 摘除」。
			if (!$whm) {
				return false;
			}

			if (!(isset($vhost['cdn']) && $vhost['cdn'] == 1
				&& isset($vhost['doc_root']) && $vhost['doc_root'] == 'cdn')) {
				$whmCall = new WhmCall('vhost.whm', 'destroy_vh');
				$whmCall->addParam('vh', $name);
				$whmCall->addParam('name', $name);
				@$whm->call($whmCall);
			}
			$whmCall = new WhmCall('core.whm', 'del_vh');
			$whmCall->addParam('name', $name);
			$whmCall->addParam('destroy', 1);
			@$whm->call($whmCall);
			$whmCall = new WhmCall('core.whm', 'reload_vh');
			$whmCall->addParam('name', $name);

			if (!$whm->call($whmCall)) {
				return false;
			}
		}

		if (!empty($vhost['recordid'])) {
			@apicall('record', 'delDnsdunRecord', array($vhost['recordid']));
		}

		if (!is_win()) {
			/* $name 可能来自 DA/API 直传：拼进文件路径前按站点名白名单收口，
			 * 防止 `../../` 等字符让 root unlink 越出 phpini 目录。 */
			$safe_name = ep_vhost_safe_name($name);

			if ($safe_name !== '') {
				@unlink('/vhs/kangle/phpini/php-'.$safe_name.'.ini');
			}
		}

		return true;
	}

	public function checkPassword($username, $passwd)
	{
		$user = daocall('vhost', 'getVhost', array($username));

		if (!$user) {
			return false;
		}

		$stored = (isset($user['passwd']) && is_scalar($user['passwd'])) ? strtolower((string) $user['passwd']) : '';

		if ($stored === '' || !hash_equals($stored, strtolower(md5((string) $passwd)))) {
			return false;
		}

		/* 被管理员暂停的站点不允许再登录面板。此前登录只看口令不看状态，
		 * 被暂停的租户仍可重新登录、改密、绑域名并经 phpMyAdmin 导出数据库，
		 * 暂停只停了引擎侧的网站，管理面照常可用。
		 * 超流量/数据库超限（status=2/3）保留面板内自助恢复入口，不在此拦截。 */
		if (isset($user['status']) && intval($user['status']) === 1) {
			return false;
		}

		return $user;
	}

	public function setSystemFile($vhost, $doc_root, $files)
	{
		if (is_win()) {
			$whm = apicall('nodes', 'makeWhm', array('localhost'));

			// 节点配置缺失时 makeWhm() 返回 false，直接 ->call() 在 PHP 8 致命。
			if (!$whm) {
				return false;
			}

			$whmCall = new WhmCall('vhost.whm', 'acl');
			$i = 0;

			foreach ($files as $file) {
				$whmCall->addParam('file' . $i, $file);
				++$i;
			}

			$whmCall->addParam('subdir', '0');
			$whmCall->addParam('vh', getRole('vhost'));
			$whmCall->addParam('ur', 'Administrators:rw,system:rw');
			$whm->call($whmCall, 60);
		}
		else {
			/* 解析站点根真实路径：后续每个落点都必须留在其中（中间目录也可能
			 * 被站点用户换成指向站点外的软链，仅拒绝最后一段 is_link 不够）。 */
			$base = realpath(rtrim(strval($doc_root), '/\\'));

			if ($base === false || !is_dir($base)) {
				return false;
			}

			$base_n = rtrim(str_replace('\\', '/', $base), '/');

			foreach ($files as $file) {
				// chmod 失败时私钥仍保持 fopen 默认权限（通常 0644），同机其它站点
				// 用户可直接读取；原实现忽略返回值，调用方仍以为已收紧到 0600。
				$file = is_scalar($file) ? trim(strval($file)) : '';

				if ($file === '' || $file === '.' || $file === '..'
					|| basename($file) !== $file || strpos($file, "\0") !== false) {
					return false;
				}

				/* chmod 会跟随软链：站点用户可在两次调用之间把 ssl.key 换成指向
				 * /etc/passwd 之类的链接，root 的 chmod 就改掉了站点外文件的权限
				 * （0644 的 passwd 被改成 0600 后系统登录直接失败）。软链与
				 * 非普通文件一律拒绝，避免以 root 改站点外文件属性。 */
				$path = $base . '/' . $file;
				clearstatcache(true, $path);

				if (is_link($path) || !is_file($path)) {
					return false;
				}

				$real = realpath($path);

				if ($real === false) {
					return false;
				}

				$real_n = str_replace('\\', '/', $real);

				if (strpos($real_n, $base_n . '/') !== 0) {
					return false;
				}

				if (!@chmod($real, 384)) {
					return false;
				}

				// 刷新进程内 stat 缓存，后续权限检查读到收紧后的真实模式。
				clearstatcache(true, $real);
			}
		}

		return true;
	}

	public function copyIndexForUser($name, $dir)
	{
		/*if (!isEnt()) {
			return false;
		}

		if (!apicall('access', 'checkEntAccess', array())) {
			return false;
		}*/

		// $dir 来自绑定域名时的子目录（历史数据可能已含 `..`），落点必须留在
		// docroot 内，否则会以站点用户身份往站点外复制 index.html。
		if (!path_is_safe_subpath($dir)) {
			return false;
		}

		$product = apicall('product', 'newProduct', array('vhost'));
		$docroot = $product->getDocRoot($name);
		$file = $GLOBALS['safe_dir'] . '/index.html';

		if (!file_exists($file)) {
			return false;
		}

		$filename = $docroot . '/' . $dir . '/index.html';
		/* path_is_safe_subpath() 只挡词法穿越；站点用户仍可把子目录或
		 * index.html 换成软链。悬空软链在 file_exists() 下返回 false，
		 * copy() 却会跟随链接，以 root 覆盖宿主文件。这里要求落点父目录
		 * 的真实路径仍在 docroot 内，且目标本身不是链接（含悬空）。 */
		$base = realpath($docroot);
		$parent = realpath($docroot . '/' . $dir);

		if ($base === false || $parent === false) {
			return false;
		}

		$base_n = rtrim(str_replace('\\', '/', $base), '/');
		$parent_n = rtrim(str_replace('\\', '/', $parent), '/');

		if ($parent_n !== $base_n && strpos($parent_n . '/', $base_n . '/') !== 0) {
			return false;
		}

		if (is_link($filename) || file_exists($filename)) {
			return false;
		}

		// 修复：copy() 返回 bool，原 @exec(copy(...)) 把布尔值当 shell 命令执行，恒返回空串（falsy），
		// 导致复制成功也被判定为失败；直接返回 copy() 的布尔结果。
		return copy($file, $filename);
	}
}

?>