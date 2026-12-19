<?php
needRole('admin');
define('CDN_TABLE', '!cdn_table');
define('ACTION', 'table:!cdn_table');
define('BEGIN', 'BEGIN');
define('PROT', '80');
class HostcdnControl extends control
{
	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
	}

	public function hostcdn()
	{
		// 建表/读取 CDN 规则链需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$this->addTable();
		$access = new Access();
		$result = $access->listChain(CDN_TABLE, 1);
		$id = 0;
		// listChain 失败会返回 false，原实现直接 ->children() 在 PHP 8 抛
		// 「Call to a member function children() on bool」整页 500。
		$cdns = array();

		if ($result) {
			foreach ($result->children() as $chain) {
				$c = $chain->children();
				// 残链可能缺少 acl_src 子节点，直接取 $c[1]['host'] 会告警。
				$cdns[] = array(
					'v' => trim((string) (isset($c[0]) ? $c[0] : ''), '|'),
					'host' => (string) (isset($c[1]['host']) ? $c[1]['host'] : ''),
					'port' => (string) (isset($c[1]['port']) ? $c[1]['port'] : ''),
					'id' => $id++
				);
			}
		}

		$this->assign('cdns', $cdns);
		return $this->_tpl->display('hostcdn/hostcdn.html');
	}

	public function addHostcdn()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$arr['action'] = 'continue';
		$v = ep_request_str('v');
		$host = ep_request_str('host');
		$port = ep_request_str('port') ?: '80';
		if (!$host || !$v) {
			return header('Location: ?c=hostcdn&a=hostcdn');
		}

		/* CDN 反向代理规则直接写入 host 级访问控制链（acl_host / mark_host），
		 * 必须校验域名/目标/端口，阻止引号/尖括号/空白/路径分隔符破坏 XML
		 * 或构造畸形回源目标（历史实现原样落配置）。 */
		$v = ep_strip_html_chars(trim($v));
		$host = ep_strip_html_chars(trim($host));
		$port = trim(strval($port));

		if ($v === '' || strlen($v) > 253 || preg_match('/[\s\x00-\x1F\x7F\'"<>\\\\\/;]/', $v)) {
			exit('匹配域名格式不正确');
		}

		if ($host === '' || strlen($host) > 253 || preg_match('/[\s\x00-\x1F\x7F\'"<>\\\\\/;]/', $host)
			|| (!filter_var($host, FILTER_VALIDATE_IP)
				&& !preg_match('/^[A-Za-z0-9]([A-Za-z0-9._-]{0,251}[A-Za-z0-9])?$/', $host))) {
			exit('目标地址格式不正确');
		}

		if (!preg_match('/^[0-9]{1,5}$/', $port) || intval($port) < 1 || intval($port) > 65535) {
			exit('端口格式不正确（1-65535）');
		}

		$port = strval(intval($port));
		$models['acl_host'] = array('v' => $v);
		$models['mark_host'] = array('host' => $host, 'port' => $port, 'proxy' => 1);
		$access = new Access();

		if ($access->addChain(CDN_TABLE, $arr, $models)) {
			if (!$access->findChain(BEGIN, CDN_TABLE)) {
				$access->addChain(BEGIN, array('action' => ACTION, 'name' => CDN_TABLE)) || exit('不能增加链，请重试');
			}

			return header('Location: ?c=hostcdn&a=hostcdn');
		}

		exit('增加失败');
	}

	public function delHostcdn()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$access = new Access();
		$id = intval(ep_request_str('id'));

		if ($id < 0 || !$access->delChain(CDN_TABLE, $id)) {
			$this->_tpl->assign('msg', '删除失败!');
			return $this->fetch('msg.html');
		}

		return header('Location: ?c=hostcdn&a=hostcdn');
	}

	private function addTable()
	{
		$access = new Access();
		$tables = $access->listTable();
		// 内核表列表读取失败返回 false：foreach(false) 在 PHP 8 告警，
		// 且会导致每次都尝试 addTable。
		$tables = is_array($tables) ? $tables : array();
		$table_finded = false;

		foreach ($tables as $table) {
			if ($table == CDN_TABLE) {
				$table_finded = true;
				break;
			}
		}

		if (!$table_finded) {
			if (!$access->addTable(CDN_TABLE)) {
				exit('不能增加表,请重试');
			}
		}
	}
}

?>