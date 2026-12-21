<?php
class NodesAPI extends API
{
	private $MAP_ARR;

	public function __construct()
	{
	}

	public function __destruct()
	{
		parent::__destruct();
	}

	public function getFullKey()
	{
		$key = @apicall('utils', 'getEntKey', array());
		$key .= @apicall('server', 'getEntKey', array());
		$product = apicall('product', 'newProduct', array('vhost'));
		$key .= $product->getEntKey();
		$key .= 'a2w7ZmFzbGQnYXNka2Zwb2FrandlcGtqLTIzNGstMjM0LTIzLTQya';
		return $key;
	}

	public function delMysqlTestDatabase($node)
	{
		$db = $this->makeDbProduct($node, 'mysql');

		if (!$db) {
			return false;
		}

		return $db->delTestDatabase();
	}

	public function getInfo($node)
	{
		// $GLOBALS['node_cfg'] 未定义（尚未安装 / node.cfg.php 缺失）时直接取下标会报
		// "Undefined global variable" + "Trying to access array offset on null"。
		$node_cfg = isset($GLOBALS['node_cfg'][$node]) && is_array($GLOBALS['node_cfg'][$node]) ? $GLOBALS['node_cfg'][$node] : null;

		if (!is_array($node_cfg)) {
			trigger_error('没有节点' . $node . '的配置文件，请更新配置文件');
			// trigger_error() 返回 bool true，旧实现让调用方把 true 当节点数组使用
			// （$info['host'] 告警 / if (!$node) 失效）。缺失配置必须回 false。
			return false;
		}

		return $node_cfg;
	}

	public function whmCall($package, $callName, $params)
	{
		$whm = $this->makeWhm('localhost');

		if (!$whm) {
			return false;
		}

		$call = new WhmCall($package, $callName);

		foreach ($params as $k => $v) {
			$call->addParam($k, $v);
		}

		return $whm->call($call, 10);
	}

	public function listTemplete($node)
	{
		$whm = $this->makeWhm($node);

		if (!$whm) {
			return false;
		}

		$call = new WhmCall('core.whm', 'list_gtvh');
		$result = $whm->call($call, 5);

		if (!$result) {
			return false;
		}

		return $result->getAll('name');
	}

	public function listSubTemplete($node, $templete)
	{
		$whm = $this->makeWhm($node);

		if (!$whm) {
			return false;
		}

		$call = new WhmCall('core.whm', 'list_tvh');
		$call->addParam('name', $templete);
		$result = $whm->call($call, 5);

		if (!$result) {
			return false;
		}

		return $result->getAll('name');
	}

	public function makeWhm2($host, $port, $user, $passwd)
	{
		load_lib('pub:whm');
		$whm = new WhmClient();

		if ($host == 'localhost') {
			$host = '127.0.0.1';
		}

		$whmUrl = 'http://' . $host . ':' . $port . '/';
		$whm->setUrl($whmUrl);
		$whm->setAuth($user, $passwd);
		return $whm;
	}

	/**
	 * 
	 * Enter description here ...
	 * @param  $host
	 * @param  $port
	 * @param  $skey
	 */
	public function makeEpanelWhm($host, $port, $skey)
	{
		load_lib('pub:whm');

		/* 防御纵深：host 会直接拼进 http://<host>:<port>/，空白/斜杠/@/引号
		 * 等可改变 URL 目标或让节点连接永久失败；与
		 * CdnPrimaryAPI::nodeHosts() 同口径白名单（允许域名/IPv4/裸 IPv6 的冒号）。 */
		$host = is_scalar($host) ? trim(strval($host)) : '';

		if ($host === '' || !preg_match('/^[A-Za-z0-9_.\-:]{1,253}$/', $host)) {
			trigger_error('makeEpanelWhm invalid host');
			return false;
		}

		$port = intval($port);

		if ($port <= 0 || $port > 65535) {
			$port = 3312;
		}

		$whm = new WhmClient();

		if ($host == 'localhost') {
			$host = '127.0.0.1';
		}

		/* IPv6 直连地址必须加方括号，否则 http://::1:3312/ 无法解析。
		 * 备用 IP 功能允许填 IPv6，这里统一收敛。 */
		if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			$host = '[' . $host . ']';
		}

		$whmUrl = 'http://' . $host . ':' . $port . '/';
		$whm->setUrl($whmUrl);
		$whm->setSecurityKey($skey);
		return $whm;
	}

	public function makeLocalWhm($user, $passwd)
	{
		load_lib('pub:whm');
		$whm = new WhmClient();
		$port = 3311;

		if (isset($GLOBALS['node_cfg']['localhost']['port'])) {
			$port = $GLOBALS['node_cfg']['localhost']['port'];
		}

		$whmUrl = 'http://127.0.0.1:' . $port . '/';
		$whm->setUrl($whmUrl);
		$whm->setAuth($user, $passwd);
		return $whm;
	}

	public function changeAdminInfo($node, $user, $passwd)
	{
		$whm = $this->makeWhm($node);

		if (!$whm) {
			return false;
		}

		/* 引擎管理口 :3311 是 root 级接口（可改全局配置、执行内核命令），
		 * 且只走明文 HTTP。历史上这里硬编码 admin_ips='*'，管理员改一次
		 * 面板口令就会把整台节点的管理口开放给任意来源，互联网上的攻击者
		 * 可对 root 接口做口令爆破/明文嗅探。面板与内核同机，固定回环地址
		 * 即可满足调用；需要远程管理时由部署方显式调整节点配置。 */
		$whmCall = new WhmCall('core.whm', 'change_admin_password');
		$whmCall->addParam('admin_user', $user);
		$whmCall->addParam('admin_passwd', $passwd);
		$whmCall->addParam('admin_ips', '127.0.0.1');
		$result = $whm->call($whmCall, 10);

		if (!$result) {
			return false;
		}

		return $result->getCode() == 200;
	}

	public function getKangleInfo($node)
	{
		$whm = $this->makeWhm($node);

		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'info');
		return $whm->call($whmCall, 10);
	}

	public function getWhmInfo($user, $passwd)
	{
		$whm = $this->makeLocalWhm($user, $passwd);
		$whmCall = new WhmCall('core.whm', 'info');
		return $whm->call($whmCall, 10);
	}

	public function makeDbProduct($node, $db_type = 'mysql')
	{
		$node_cfg = isset($GLOBALS['node_cfg'][$node]) && is_array($GLOBALS['node_cfg'][$node]) ? $GLOBALS['node_cfg'][$node] : null;

		if (!is_array($node_cfg)) {
			trigger_error('没有节点' . $node . '的配置文件，请更新配置文件');
			// 返回 true 会被 delMysqlTestDatabase() 的 if (!$db) 放过，随后 ->delTestDatabase() 致命。
			return false;
		}

		load_lib('pub:dbProduct');

		if (!$db_type) {
			$db_type = 'mysql';
		}

		$className = $db_type . 'DbProduct';

		/* 当前仓库只提供 mysql / sqlsrv 两套库产品实现。load_lib() 在文件缺失时
		 * 返回 false（并记一条 warning），原实现忽略返回值继续 `new $className()`，
		 * PHP 8 抛 Error「Class sqliteDbProduct not found」，把一次可降级为
		 * 「无数据库支持」的请求变成 500：建站、删站（db_quota>0）等都会中断。
		 * 调用方均以 is_object($db) 判断可用性，这里直接返回 false。 */
		if (!is_file(SYS_ROOT . '/lib/' . $className . '.php') || !load_lib('pub:' . $className)) {
			return false;
		}

		$className[0] = strtoupper($className[0]);

		if (!class_exists($className)) {
			trigger_error('数据库产品类未定义: ' . $className);
			return false;
		}

		$db = new $className();

		if (!$db->connect($node_cfg)) {
			return false;
		}

		return $db;
	}

	public function makeWhm($node = 'localhost')
	{
		$node_cfg = isset($GLOBALS['node_cfg'][$node]) && is_array($GLOBALS['node_cfg'][$node]) ? $GLOBALS['node_cfg'][$node] : null;

		if (!is_array($node_cfg)) {
			trigger_error('没有节点' . $node . '的配置文件，请更新配置文件');
			// 全项目有 30+ 处 if (!$whm) 守卫，均假定缺失配置返回 false。
			return false;
		}

		return $this->makeWhm2($node_cfg['host'], $node_cfg['port'], $node_cfg['user'], $node_cfg['passwd']);
	}

	public function isWindows($node)
	{
		$node_cfg = isset($GLOBALS['node_cfg'][$node]) && is_array($GLOBALS['node_cfg'][$node]) ? $GLOBALS['node_cfg'][$node] : null;

		if (!is_array($node_cfg)) {
			trigger_error('没有节点' . $node . '的配置文件，请更新配置文件');
			// 返回 true 会让缺失配置被误判成 Windows 节点，走错路径/用户列分支。
			return false;
		}

		return isset($node_cfg['win']) && $node_cfg['win'] == 1;
	}

	public function reboot($node)
	{
		$whm = $this->makeWhm($node);

		/* 节点配置缺失时 makeWhm() 返回 false，原实现直接 ->call() 在 PHP 8
		 * 抛「Call to a member function call() on bool」，重启请求变 500。 */
		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'reboot');
		// 返回真实结果：调用方原先拿不到失败信号，只能无条件提示「保存成功」。
		return $whm->call($whmCall);
	}

	/**
	 *
	 * 初始化一个节点
	 * @param $node 节点名称
	 * @param $level 初始化级别
	 * 0   全部(首次初始化开始)
	 * 1  除首次初始化全部
	 */
	public function init($node, $config_flag, $init_flag, $reboot_flag)
	{
		$node_cfg = isset($GLOBALS['node_cfg'][$node]) && is_array($GLOBALS['node_cfg'][$node]) ? $GLOBALS['node_cfg'][$node] : array();
		$whm = $this->makeWhm($node);

		// 同 reboot()：节点配置缺失时 makeWhm() 返回 false，后续 ->call() 会致命。
		if (!$whm) {
			return false;
		}

		$result = true;
		// 生成的关键配置文件（vh_db / 模板 / 数据库连接 / FTP 启动脚本）
		// 写失败时不能继续宣称节点初始化成功。
		$cfg_ok = true;

		if ($config_flag == 1) {
			$driver = 'bin/vhs_';

			if ($GLOBALS['node_db'] == 'sqlite') {
				$driver .= 'sqlite';
			}
			else {
				$driver .= 'mysql';
			}

			if (is_win()) {
				$driver .= '.dll';
				$dso_ext = 'dll';
			}
			else {
				$driver .= '.so';
				$dso_ext = 'so';
			}

			$tpl = tpl::template_config(APPLICATON_ROOT . '/template_config/');
			$tpl->assign('win', is_win());

			/* 配置模板生成的是 PHP 源码 / kangle XML / 启动配置：
			 *   - PHP 单引号字面量统一转义 \ 与 '；
			 *   - dev、logs_day、db 凭据等先收敛，阻断引号/换行/尖括号注入。 */
			$php_escape = function ($v) {
				$s = is_scalar($v) ? strval($v) : '';
				return str_replace(array('\\', "'"), array('\\\\', "\\'"), $s);
			};

			$dev_safe = ep_node_dev_normalize(isset($node_cfg['dev']) ? $node_cfg['dev'] : '');
			$skey_val = isset($GLOBALS['skey']) && is_scalar($GLOBALS['skey']) ? strval($GLOBALS['skey']) : '';

			$tpl->assign('skey', $skey_val);
			$tpl->assign('skey_php', $php_escape($skey_val));
			$tpl->assign('node', $node);
			$tpl->assign('driver', $driver);
			$tpl->assign('dso_ext', $dso_ext);
			$tpl->assign('node_db', $GLOBALS['node_db']);
			$setting = daocall('setting', 'getAll');
			// getAll 只含已配置键；params/ftp_pasv_port/ftp_port 为可选配置，缺失时
			// 直接取值 PHP 8 报缺键告警。补齐 null 默认：取值仍为 null，行为与旧代码一致。
			$setting = array_merge(array('params' => null, 'ftp_pasv_port' => null, 'ftp_port' => null), is_array($setting) ? $setting : array());
			// logs_day 进入 XML 属性，历史脏数据可能含引号/尖括号：强制取整。
			$setting['logs_day'] = intval(isset($setting['logs_day']) ? $setting['logs_day'] : 60);
			$tpl->assign('setting', $setting);

			$db_php = array('host' => '', 'port' => 0, 'user' => '', 'passwd' => '', 'dbname' => '');
			$db_safe = array('host' => '', 'port' => 0, 'user' => '', 'passwd' => '', 'dbname' => '');

			if ($GLOBALS['node_db'] != 'sqlite') {
				$tpl->assign('col_map', daocall('vhost', 'getColMap', array($node)));
				$tpl->assign('load_sql', daocall('vhost', 'getLoadSql', array($node)));
				$tpl->assign('flush_sql', daocall('vhost', 'getFlushSql', array(null)));
				$tpl->assign('table', daocall('vhost', 'getTable'));
				$tpl->assign('col', daocall('vhost', 'getCols'));
				global $db_cfg;

				if ($db_cfg['ftp']) {
					$db = $db_cfg['ftp'];
				}
				else {
					$db = $db_cfg['default'];
				}

				$db_local = $this->isLocalHost(isset($db['host']) ? $db['host'] : '');
				$node_local = $this->isLocalHost(isset($node_cfg['host']) ? $node_cfg['host'] : '');
				if ($db_local && !$node_local) {
					$host = $_SERVER['SERVER_ADDR'];

					if ($host == '') {
						$host = $_SERVER['SERVER_NAME'];
					}

					if ($host == '' || $this->isLocalHost($host)) {
						trigger_error('Cann\'t init node,I Cann\'t translate the db host.');
						return false;
					}

					$db['host'] = $host;
				}

				foreach (array('host', 'port', 'user', 'passwd', 'dbname') as $k) {
					$v = isset($db[$k]) ? $db[$k] : '';

					if ($k === 'port') {
						$db_php[$k] = intval($v);
						$db_safe[$k] = intval($v);
					}
					else {
						$db_php[$k] = $php_escape($v);
						// linxftp.conf 为逐行配置：剔除换行/控制字符防止注入额外配置行。
						$db_safe[$k] = str_replace(array("\r", "\n", "\0"), '', is_scalar($v) ? strval($v) : '');
					}
				}

				$tpl->assign('db', $db_safe);
			}

			$tpl->assign('db_php', $db_php);

			$os = substr(php_uname('s'), 0, 3);
			$params = $setting['params'];
			$tpl->assign('dev', $dev_safe);
			$tpl->assign('dev_php', $php_escape($dev_safe));
			$content = $tpl->fetch('vh_db.xml');
			$filename = $GLOBALS['safe_dir'] . 'vh_db.xml';

			if (!$this->writeCfgFile($filename, $content)) {
				$cfg_ok = false;
			}

			$content = $tpl->fetch('templete.xml');
			$filename = $GLOBALS['safe_dir'] . '../ext/templete.xml';

			if (!$this->writeCfgFile($filename, $content)) {
				$cfg_ok = false;
			}

			/* ftp_port / ftp_pasv_port 会拼进 pureftpd 启动脚本与 linxftp.conf：
			 * 先归一化为合法数字端口/范围（历史脏数据与手工改库同样适用），
			 * 非法值不写入，阻断换行与 shell/config 元字符注入。 */
			$ftp_port_raw = isset($setting['ftp_port']) && is_scalar($setting['ftp_port'])
				? trim(strval($setting['ftp_port'])) : '';
			$ftp_port_safe = $ftp_port_raw !== '' ? ep_ftp_normalize_port($ftp_port_raw, 21) : 0;
			$ftp_pasv_safe = ep_ftp_normalize_pasv_range(
				isset($setting['ftp_pasv_port']) ? $setting['ftp_pasv_port'] : ''
			);

			if (is_win()) {
				//@unlink($GLOBALS['safe_dir'] . '../ext/dbadmin.xml');
				$ftp_configs = '';

				if ($ftp_pasv_safe !== '') {
					$ftp_configs .= 'pasv_port ' . $ftp_pasv_safe . "\r\n";
				}

				if ($ftp_port_safe > 0) {
					$ftp_configs .= 'port ' . $ftp_port_safe . "\r\n";
				}

				$tpl->assign('ftp_configs', $ftp_configs);
				$content = $tpl->fetch('linxftp.conf');
				$filename = $GLOBALS['safe_dir'] . 'linxftp.conf';

				if (!$this->writeCfgFile($filename, $content)) {
					$cfg_ok = false;
				}

				$whmCall = new WhmCall('vhost.whm', 'reboot_ftp');
				$result = $whm->call($whmCall);
			}
			else {
				$ftp_configs = '';
				if ($ftp_pasv_safe !== '') {
					$ftp_configs .= ' --passiveportrange ' . $ftp_pasv_safe;
				}

				if ($ftp_port_safe > 0) {
					$ftp_configs .= ' --bind *,' . $ftp_port_safe;
				}

				$tpl->assign('ftp_configs', $ftp_configs);
				$content = $tpl->fetch('pureftpd');

				if ($this->writeCfgFile('/etc/init.d/pureftpd', $content)) {
					$cmd = '/etc/init.d/pureftpd restart';

					/* FTP 初始化脚本异常时可能阻塞，加 OS 级超时避免占用保存请求。 */
					if (function_exists('ep_cmd_timeout')) {
						$cmd = ep_cmd_timeout($cmd, 30, 'EP_FTP_TIMEOUT');
					}

					exec($cmd);
				}
				else {
					$cfg_ok = false;
				}
			}

			$content = $tpl->fetch('db_config.conf');
			$filename = $GLOBALS['safe_dir'] . 'db_config.php';

			if (!$this->writeCfgFile($filename, $content)) {
				$cfg_ok = false;
			}
		}

		if ($init_flag == 1) {
			$whmCall = new WhmCall('vhost.whm', 'init_node');
			$whmCall->addParam('dev', ep_node_dev_normalize(isset($node_cfg['dev']) ? $node_cfg['dev'] : ''));
			$whmCall->addParam('prefix', apicall('vhost', 'getPrefix'));
			$result = $whm->call($whmCall);
		}

		if ($reboot_flag == 1) {
		}

		if (!$result) {
			trigger_error($whmCall->getCallName() . ' ' . $whm->err_msg);
			return false;
		}

		// 配置文件短写/写不进去时，节点实际未初始化完成；原先仍返回 true，
		// 管理端显示成功，后续站点与数据库连接才会以奇怪方式失败。
		if (!$cfg_ok) {
			trigger_error('cann\'t write node config files');
			return false;
		}

		return true;
	}

	/**
	 * 写节点配置文件并校验完整写入（磁盘满/只读时返回 false）
	 *
	 * @param string $filename
	 * @param string $content
	 * @return bool
	 */
	private function writeCfgFile($filename, $content)
	{
		/* 节点配置文件由 config.php 每请求 include：先写临时文件再 rename，
		 * 避免短写/中断把旧配置截断成无法解析的 PHP。临时名带随机后缀并
		 * 独占创建，拒绝预置软链诱导 root 写穿任意路径。 */
		$tmp = $filename . '.tmp.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));

		if (is_link($tmp)) {
			return false;
		}

		$fp = @fopen($tmp, 'xb');

		if (!$fp) {
			return false;
		}

		$len = strlen($content);
		$written = 0;
		$ok = true;

		while ($written < $len) {
			$n = @fwrite($fp, substr($content, $written, 8192));

			if ($n === false || $n === 0) {
				$ok = false;
				break;
			}

			$written += $n;
		}

		$flushed = @fflush($fp);
		$closed = @fclose($fp);

		if (!$ok || $written !== $len || !$flushed || !$closed || !@rename($tmp, $filename)) {
			@unlink($tmp);
			return false;
		}

		return true;
	}

	/**
	 *
	 * 重建节点配置文件
	 */
	public function flush()
	{
		/* 节点配置以 node.cfg.php 为准（运行时已载入 $GLOBALS['node_cfg']），
		 * 不存在 nodes DAO；直接回写内存中的配置，避免 Class not found。 */
		$nodes = (isset($GLOBALS['node_cfg']) && is_array($GLOBALS['node_cfg'])) ? $GLOBALS['node_cfg'] : array();
		return apicall('utils', 'writeConfig', array($nodes, 'name', 'node', $GLOBALS['safe_dir']));
	}

	public function isLocalHost($host)
	{
		if (strcasecmp($host, 'localhost') == 0) {
			return true;
		}

		if (strncmp($host, '127.0.0.', 8) == 0) {
			return true;
		}

		if ($host == '::1') {
			return true;
		}

		return false;
	}

	public function checkNode($node = 'localhost')
	{
		$whm = $this->makeWhm($node);
		$ret = array();
		$ret['whm'] = 0;

		if ($whm) {
			$whmCall = new WhmCall('core.whm', 'check_vh_db');
			$result = $whm->call($whmCall, 5);
			if ($result && intval($result->get('status')) == 1) {
				$ret['whm'] = 1;
			}
		}

		$node_cfg = isset($GLOBALS['node_cfg'][$node]) && is_array($GLOBALS['node_cfg'][$node]) ? $GLOBALS['node_cfg'][$node] : array();

		if (isset($node_cfg['db_user']) && $node_cfg['db_user'] != '') {
			$db = $this->makeDbProduct($node, 'mysql');

			if ($db) {
				$ret['db'] = 1;
			}
			else {
				$ret['db'] = 0;
			}
		}
		else {
			$ret['db'] = 2;
		}

		if (!empty($node_cfg['sqlsrv_user'])) {
			$db = $this->makeDbProduct($node, 'sqlsrv');

			if ($db) {
				$ret['sqlsrv'] = 1;
			}
			else {
				$ret['sqlsrv'] = 0;
			}
		}
		else {
			$ret['sqlsrv'] = 2;
		}

		return $ret;
	}

	public function checkNodes()
	{
		$node_cfgs = isset($GLOBALS['node_cfg']) && is_array($GLOBALS['node_cfg']) ? $GLOBALS['node_cfg'] : array();
		$nodes = array();
		$keys = array_keys($node_cfgs);
		$i = 0;

		while ($i < count($keys)) {
			$nodes[$keys[$i]] = $this->checkNode($keys[$i]);
			++$i;
		}

		return $nodes;
	}
}

?>