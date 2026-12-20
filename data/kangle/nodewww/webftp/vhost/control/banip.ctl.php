<?php
needRole('vhost');
define('DENY_BANIP_TABLE', '!deny_vhost_ip');
define('DENY_BANURL_TABLE', '!deny_url');
define('ACTION', 'table:!deny_vhost_ip');
define('ACTION2', 'table:!deny_url');
define('BEGIN', 'BEGIN');
class BanipControl extends Control
{
	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	public function addTableFrom()
	{
		// 读取封禁规则链需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$check_result = apicall('access', 'checkAccess', array());

		if ($check_result !== true) {
			return $this->show_msg($check_result);
		}

		if (!$this->addTable(DENY_BANIP_TABLE) || !$this->addTable(DENY_BANURL_TABLE)) {
			return $this->show_msg('初始化 IP/URL 封禁规则表失败，请稍后重试');
		}

		$result = $this->access->listChain(DENY_BANIP_TABLE, 1);
		$result2 = $this->access->listChain(DENY_BANURL_TABLE, 1);

		if ($this->access->findChain(BEGIN, DENY_BANIP_TABLE) != false) {
			$this->assign('banip', 1);
		}

		if ($this->access->findChain(BEGIN, DENY_BANURL_TABLE) != false) {
			$this->assign('banurl', 1);
		}

		$id = 0;
		// 查询失败返回 false：原实现直接 ->children() 会整页 500，且 $ips 未初始化。
		$ips = array();

		if ($result) {
			foreach ($result->children() as $chain) {
				$ips[] = array('expire' => $chain['expire'], 'ip' => (string) $chain->children(), 'id' => $id++);
			}
		}

		$this->assign('ips', $ips);

		$id = 0;
		$urls = array();

		if ($result2) {
			foreach ($result2->children() as $chain) {
				$meth = '全部';
				$url = null;
				foreach ($chain->children() as $name=>$ch) {
					if($name == 'acl_url'){
						$url = $ch;
					}elseif($name == 'acl_meth'){
						$meth = $ch[0];
						if((string)$ch['revers'] == '1')$meth = '!'.$meth;
					}
				}
				if($url){
					$urls[] = array('url' => $url, 'meth' => $meth, 'id' => $id++);
				}
			}
		}

		$this->assign('urls', $urls);
		return $this->_tpl->fetch('banip/addFrom.html');
	}

	private function addTable($tablename)
	{
		$tables = $this->access->listTable();

		if (is_array($tables)) {
			foreach ($tables as $table) {
				/* listTable() 返回的是 SimpleXMLElement 节点：统一转字符串再比对，
				 * 与 webwaf/geoip/whitelist 同口径。 */
				if ((string) $table === (string) $tablename) {
					return true;
				}
			}
		}

		/* 失败只返回 false，由调用方决定错误页/提示：原实现返回渲染后的 HTML
		 * 字符串（恒为真），调用方忽略返回值时误以为建表成功继续写链。 */
		return (bool) $this->access->addTable($tablename);
	}

	public function switchIp()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$status = intval(ep_request_str('status'));

		switch ($status) {
		case 1:
			if (!$this->addTable(DENY_BANIP_TABLE) || !$this->addTable(BEGIN)) {
				return $this->show_msg('开启IP封禁失败：规则表创建异常');
			}

			if ($this->access->findChain(BEGIN, DENY_BANIP_TABLE) == false) {
				$arr['action'] = ACTION;
				$arr['name'] = DENY_BANIP_TABLE;

				if (!$this->access->addChain(BEGIN, $arr)) {
					return $this->show_msg('不能增加链');
				}
			}

			break;

		case 2:
			// 链仍挂着却删除失败时，原实现直接报「成功」，用户以为已关闭封禁但规则继续生效。
			if ($this->access->findChain(BEGIN, DENY_BANIP_TABLE)
				&& !$this->access->delChainByName(BEGIN, DENY_BANIP_TABLE)) {
				return $this->show_msg('取消IP封禁失败：不能删除链');
			}

			break;

		default:
			/* 非法状态直接报错：原实现落到默认分支仍返回「成功」，调用方
			 * 误以为开关已切换而实际规则未变化。 */
			exit('参数错误');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function addBanip()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$ip = ep_request_str('ip');

		if (!$ip) {
			exit('IP地址不能为空');
		}

		if (!$this->checkIp($ip)) {
			exit('IP格式错误：请输入 192.168.0.1 或 192.168.0.1/24 形式');
		}

		$lifetime = intval(ep_request_str('life_time'));
		$expire = 0;

		if (0 < $lifetime) {
			$expire = time() + $lifetime * 60;
		}

		$models['acl_src'] = array('ip' => $ip);
		$arr['action'] = 'deny';
		$arr['expire'] = 0 < $expire ? $expire : 0;

		if (!$this->access->addChain(DENY_BANIP_TABLE, $arr, $models)) {
			exit('增加失败');
		}

		/* 新增规则后必须让 kangle 重新加载 access 链，否则面板显示已拉黑但实际不生效 */
		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	/**
	 * 一键批量导入 IP / 网段到黑名单。
	 *
	 * 支持换行、逗号、分号、空格分隔；自动去重并跳过非法项，单次上限 500 条，
	 * 避免粘贴大段日志/情报列表时产生过多链导致 引擎核心重载超时。
	 * 导入即自动启用黑名单表（BEGIN 挂载），无需再点开关。
	 */
	public function addBanipBatch()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$raw = ep_request_str('ips', '', null, false);
		$items = preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);

		if (empty($items)) {
			exit('请粘贴至少一个 IP 或网段');
		}

		if (count($items) > 500) {
			exit('单次最多导入 500 条，请分批操作');
		}

		if (!$this->addTable(DENY_BANIP_TABLE) || !$this->addTable(BEGIN)) {
			audit('banip', 'addBanipBatch', getRole('vhost'), 'error', array('reason' => '不能增加表'));
			exit('启用IP黑名单失败：创建规则表失败，未导入任何规则');
		}

		if ($this->access->findChain(BEGIN, DENY_BANIP_TABLE) == false) {
			// BEGIN 挂载失败时规则只写进表、永不生效，原实现继续导入并谎报「成功导入 N 条」。
			if (!$this->access->addChain(BEGIN, array('action' => ACTION, 'name' => DENY_BANIP_TABLE))) {
				audit('banip', 'addBanipBatch', getRole('vhost'), 'error', array('reason' => '不能增加链'));
				exit('启用IP黑名单失败：不能增加链，未导入任何规则');
			}
		}

		$ok = 0;
		$bad = array();
		$seen = array();

		foreach ($items as $ip) {
			if (isset($seen[$ip])) {
				continue;
			}
			$seen[$ip] = true;

			if (!$this->checkIp($ip)) {
				$bad[] = $ip;
				continue;
			}

			$models = array('acl_src' => array('ip' => $ip));
			$arr = array('action' => 'deny', 'expire' => 0);

			if ($this->access->addChain(DENY_BANIP_TABLE, $arr, $models)) {
				$ok++;
			}
			else {
				$bad[] = $ip;
			}
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		audit('banip', 'addBanipBatch', getRole('vhost'), $ok > 0 ? 'success' : 'error', array(
			'ok' => $ok,
			'bad' => count($bad),
		));

		$msg = '成功导入 ' . $ok . ' 条';

		if (!empty($bad)) {
			$msg .= '，失败 ' . count($bad) . ' 条：' . implode(' ', array_slice($bad, 0, 10));

			if (count($bad) > 10) {
				$msg .= ' ...';
			}
		}

		exit($msg);
	}

	public function delBanip()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$id = intval(ep_request_str('id'));

		if (!$this->access->delChain(DENY_BANIP_TABLE, $id)) {
			exit('删除失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function delBanipAll()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		if (!$this->access->emptyTable(DENY_BANIP_TABLE)) {
			exit('删除失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function switchUrl()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$status = intval(ep_request_str('status'));

		switch ($status) {
		case 1:
			if (!$this->addTable(DENY_BANURL_TABLE) || !$this->addTable(BEGIN)) {
				return $this->show_msg('开启URL封禁失败：规则表创建异常');
			}

			if ($this->access->findChain(BEGIN, DENY_BANURL_TABLE) == false) {
				$arr['action'] = ACTION2;
				$arr['name'] = DENY_BANURL_TABLE;

				if (!$this->access->addChain(BEGIN, $arr)) {
					return $this->show_msg('不能增加链');
				}
			}

			break;

		case 2:
			// 同 IP 封禁：删除挂载链失败却提示成功，URL 封禁规则实际仍在拦截。
			if ($this->access->findChain(BEGIN, DENY_BANURL_TABLE)
				&& !$this->access->delChainByName(BEGIN, DENY_BANURL_TABLE)) {
				return $this->show_msg('取消URL封禁失败：不能删除链');
			}

			break;

		default:
			exit('参数错误');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function addBanurl()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$url = ep_request_str('url');
		$meth = ep_request_str('meth');

		if (!$url) {
			exit('URL不能为空');
		}

		/* 与 whitelist.addBanurl() 同源的规则入口，旧副本丢了这两道校验：
		 * 任意方法名会被原样交给 acl_meth，真实 kangle 3.5.21.16 把非法
		 * token 清成 <acl_meth ></acl_meth>，实测 GET/POST 都不再命中，用户
		 * 以为已封禁实际规则静默失效；URL 也没有 2048 上限，超大规则会把
		 * 节点上所有站点共用的 access.xml 撑大并拖慢重载。 */
		if (!apicall('whitelist', 'validateUrl', array($url))) {
			exit('URL过长或无效');
		}

		if ($meth !== '' && !apicall('whitelist', 'validateMeth', array($meth))) {
			exit('请求方法错误');
		}
		if(!empty($meth)){
			if(substr($meth,0,1)=='!'){
				$meth = substr($meth,1);
				$models['acl_meth'] = array('revers' => 1, 'meth' => $meth);
			}else{
				$models['acl_meth'] = array('meth' => $meth);
			}
		}
		$models['acl_url'] = array('url' => $url, 'nc' => 1);
		$arr['action'] = 'deny';

		if (!$this->access->addChain(DENY_BANURL_TABLE, $arr, $models)) {
			exit('增加失败');
		}

		/* 同 IP 黑名单：新增 URL 规则后立即让 引擎核心重载 */
		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function delBanurl()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$id = intval(ep_request_str('id'));

		if (!$this->access->delChain(DENY_BANURL_TABLE, $id)) {
			exit('删除失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function delBanurlAll()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		if (!$this->access->emptyTable(DENY_BANURL_TABLE)) {
			exit('删除失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	private function checkIp($ip)
	{
		$parts = explode('/', trim(strval($ip)), 2);
		$flag = (strpos($parts[0], ':') !== false) ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;
		$max = ($flag === FILTER_FLAG_IPV6) ? 128 : 32;

		if (isset($parts[1]) && (!ctype_digit($parts[1]) || intval($parts[1]) > $max)) {
			return false;
		}

		return filter_var($parts[0], FILTER_VALIDATE_IP, $flag) !== false;
	}

	private function show_msg($msg)
	{
		$msg = is_scalar($msg) ? strval($msg) : '操作失败，请重试';
		$this->_tpl->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}
}

?>