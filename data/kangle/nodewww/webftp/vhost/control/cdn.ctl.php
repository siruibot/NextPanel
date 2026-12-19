<?php
needRole('vhost');
define('DENY_BANIP_TABLE', '!cdn');
define('ACTION', 'table:!cdn');
define('BEGIN', 'BEGIN');
class CdnControl extends Control
{
	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
	}

	public function addTableFrom()
	{
		// 建表/读取 CDN 规则链需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$this->addTable(DENY_BANIP_TABLE);
		$access = new Access(getRole('vhost'));
		$result = $access->listChain(DENY_BANIP_TABLE, 1);

		if ($access->findChain(BEGIN, DENY_BANIP_TABLE) != null) {
			$at = 1;
		}
		else {
			$at = 0;
		}

		$id = 0;
		// 内核列表读取失败时返回 false，原实现直接 ->children() 整页 500。
		$ips = array();

		if ($result) {
			foreach ($result->children() as $chain) {
				$ips[] = array('expire' => $chain['expire'], 'ip' => (string) $chain->children(), 'id' => $id++);
			}
		}

		$this->assign('at', $at);
		$this->assign('ips', $ips);
		return $this->_tpl->fetch('cdn/addFrom.html');
	}

	private function addTable($tablename)
	{
		$access = new Access(getRole('vhost'));
		$tables = $access->listTable();
		$table_finded = false;

		if (is_array($tables)) {
			foreach ($tables as $table) {
				if ((string) $table === (string) $tablename) {
					$table_finded = true;
					break;
				}
			}
		}

		if ($table_finded === false) {
			if (!$access->addTable($tablename)) {
				exit('不能增加表');
			}
		}

		return true;
	}

	public function switchIp()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$status = intval(ep_request_str('status'));
		$access = new Access(getRole('vhost'));

		if (empty($status)) {
			return false;
		}

		if ($status == 1) {
			$this->addTable(DENY_BANIP_TABLE);
			$this->addTable(BEGIN);

			if ($access->findChain(BEGIN, DENY_BANIP_TABLE) == null) {
				$arr['action'] = ACTION;
				$arr['name'] = DENY_BANIP_TABLE;

				if (!$access->addChain(BEGIN, $arr)) {
					exit('不能增加链');
				}
			}

			return header('Location: ?c=cdn&a=addTableFrom');
		}

		if ($status == 2) {
			// 原实现忽略删链结果直接跳回列表：删除失败时 CDN 节点仍挂着 IP 封禁链，
			// 用户以为已关闭，封禁实际继续生效。
			if ($access->findChain(BEGIN, DENY_BANIP_TABLE)
				&& !$access->delChainByName(BEGIN, DENY_BANIP_TABLE)) {
				$this->_tpl->assign('msg', '关闭 IP 封禁失败：访问链删除异常');
				return $this->fetch('msg.html');
			}

			return header('Location: ?c=cdn&a=addTableFrom');
		}

		return false;
	}

	public function addBanip()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$ip = ep_request_str('ip');

		if (!$this->checkIp($ip)) {
			exit('请输入正确的IP地址');
		}

		$lifetime = intval(ep_request_str('life_time'));
		// 0 表示永久封禁：未赋值时下面 $arr['expire'] 在 PHP 8 会告警。
		$expire = 0;

		if (0 < $lifetime) {
			$expire = time() + $lifetime * 60;
		}

		$models['acl_src'] = array('ip' => $ip);
		$arr['action'] = 'deny';
		$arr['expire'] = $expire;
		$access = new Access(getRole('vhost'));

		if (!$access->addChain(DENY_BANIP_TABLE, $arr, $models)) {
			return false;
		}

		return $this->addTableFrom();
	}

	public function delBanip()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$id = intval(ep_request_str('id'));
		$access = new Access(getRole('vhost'));

		if (!$access->delChain(DENY_BANIP_TABLE, $id)) {
			$this->_tpl->assign('msg', '删除失败');
			// 原实现方法名拼写错误（fecth），删除失败分支直接抛
			// Call to undefined method，用户只看到 500 而不是错误提示。
			return $this->fetch('msg.html');
		}

		return $this->addTableFrom();
	}

	/**
	 * IP/CIDR 合法性校验：复用 whitelist.api 的统一口径（IPv4/IPv6 +
	 * prefix 范围），与 banip.ctl.php 的严格校验保持一致。旧实现用
	 * is_numeric 逐段判断，会放行 1e9.2.3.4、999.1.1.1、1.2.3.4/+1 等
	 * 非法值进入 kangle acl_src，导致规则静默失效或配置异常。
	 */
	private function checkIp($str)
	{
		if (!is_scalar($str)) {
			return false;
		}

		return (bool) apicall('whitelist', 'validateIp', array(strval($str)));
	}
}

?>