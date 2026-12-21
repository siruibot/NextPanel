<?php
class CdnControl extends Control
{
	private $cdn_dir = 'cdn';
	private $cdn_prefix = '@';

	public function get_vhost_info()
	{
		$nodename = ep_request_str('nodename');

		if ($nodename === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $nodename)) {
			whm_return(400, array('error' => 'invalid nodename'));
		}

		$prefix = $this->cdn_prefix . $nodename . '_';
		$result = apicall('vhost', 'getflow', array($prefix, 0));
		$vhs = daocall('vhost', 'listCdnVhost', array(
	$prefix,
	array('name', 'sync_seq')
	));
		$vhs2 = array();

		if (is_array($vhs)) {
			foreach ($vhs as $vh) {
				if (!is_array($vh) || !isset($vh['name']) || !is_scalar($vh['name'])) {
					continue;
				}

				$vh['name'] = substr(strval($vh['name']), strlen($prefix));
				$vh['flow_limit'] = 0;
				$vh['flow_cache'] = 0;
				$vh['sync_seq'] = (isset($vh['sync_seq']) && is_scalar($vh['sync_seq'])) ? intval($vh['sync_seq']) : 0;
				$vhs2[$vh['name']] = $vh;
			}
		}

		if (is_object($result)) {
			$flows = (string) $result->get('flow', 0);

			if ($flows != '') {
				$fls = explode("\n", $flows);

				foreach ($fls as $fl) {
					$f = explode('	', $fl);

					if (1 < count($f)) {
						$vh_name = substr($f[0], strlen($prefix));

						if (!isset($vhs2[$vh_name])) {
							$vhs2[$vh_name] = array('name' => $vh_name, 'sync_seq' => 0);
						}

						$vhs2[$vh_name]['flow_limit'] = $f[1];
						$vhs2[$vh_name]['flow_cache'] = isset($f[2]) ? $f[2] : 0;
					}
				}
			}
		}

		$ret['vhs'] = json_encode($vhs2);
		$ret['ip'] = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
		whm_return(200, $ret);
	}

	/**
	 * v2.0.5
	 * 返回流量，并带本节点的所有虚拟主机,字段:name(虚拟主机名称)，sync_seq(同步版本)
	 * @deprecated use list_vhost
	 * Enter description here ...
	 */
	public function getflow2()
	{
		$nodename = trim(ep_request_str('nodename'));

		if (!$this->validNodeName($nodename)) {
			whm_return(400, array('error' => 'invalid nodename'));
		}

		$prefix = $this->cdn_prefix . $nodename . '_';
		$result = apicall('cdn', 'getflow', array($prefix, 0));
		$vhs = daocall('vhost', 'listCdnVhost', array($prefix, null));

		if (!is_array($vhs) || count($vhs) <= 0) {
			whm_return(404);
		}

		$vhs2 = array();

		foreach ($vhs as $vh) {
			if (!is_array($vh) || !isset($vh['name']) || !is_scalar($vh['name'])) {
				continue;
			}

			$vh['name'] = strval($vh['name']);
			$vh['flow_limit'] = 0;
			$vhs2[$vh['name']] = $vh;
		}

		$flows = is_object($result) ? (string) $result->get('flow', 0) : '';

		if ($flows != '') {
			$fls = explode("\n", $flows);

			foreach ($fls as $fl) {
				$f = explode('	', $fl);

				if (1 < count($f) && isset($vhs2[$f[0]])) {
					$vhs2[$f[0]]['flow_limit'] = $f[1];
				}
			}
		}

		$ret['vhs'] = json_encode($vhs2);
		whm_return(200, $ret);
	}

	public function get_version()
	{
		$ret['version'] = get_number_version();
		whm_return(200, $ret);
	}

	/**
	 * 主节点一键升级调用：执行本节点数据库结构升级并刷新版本号。
	 * 代码文件随节点镜像更新；本接口补齐升级后的库结构/版本收尾，
	 * 与 admin/control/session.ctl.php::upgrade() 的 upgrade_sql 口径一致。
	 * 仅持有 skey 的主节点可调用（api/index.php 统一验签）。
	 */
	public function upgrade()
	{
		$want = NEXPANEL_VERSION;
		$current = ep_db_version();

		if (is_scalar($current) && strval($current) === $want) {
			whm_return(200, array('version' => get_number_version(), 'upgraded' => 0));
		}

		$db = db_connect(null);

		if (!$db) {
			whm_return(500, array('error' => '不能打开节点数据库'));
		}

		apicall('cron', 'install_system_cron');
		apicall('utils', 'createDnsDb', array());
		$sqlfile = dirname(dirname(dirname(__FILE__))) . '/admin/control/upgrade.sql';

		if (!is_file($sqlfile)) {
			whm_return(500, array('error' => '升级脚本不存在'));
		}

		if (!apicall('install', 'executeSql', array($db, $sqlfile))) {
			whm_return(500, array('error' => '执行数据库升级脚本失败'));
		}

		if (!apicall('install', 'writeVersion')) {
			whm_return(500, array('error' => '写入安装版本失败'));
		}

		if (!daocall('setting', 'add', array('NEXPANEL_VERSION', $want))) {
			whm_return(500, array('error' => '写入版本设置失败'));
		}

		whm_return(200, array('version' => get_number_version(), 'upgraded' => 1));
	}

	public function del_cdn()
	{
		$vhost = ep_request_str('vhost');
		$nodename = ep_request_str('nodename');

		if ($vhost === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $vhost)) {
			whm_return(400, array('error' => 'invalid vhost'));
		}

		if ($nodename === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $nodename)) {
			whm_return(400, array('error' => 'invalid nodename'));
		}

		$prefix = $this->cdn_prefix . $nodename . '_';
		$acess_dir = $GLOBALS['safe_dir'] . '../' . $this->cdn_dir . '/';
		daocall('vhost', 'delVhost', array($prefix . $vhost, null));
		daocall('vhostinfo', 'delAllInfo', array($prefix . $vhost));
		@unlink($acess_dir . $prefix . $vhost . '.xml');
		@unlink($acess_dir . $prefix . $vhost . '.crt');
		@unlink($acess_dir . $prefix . $vhost . '.key');
		apicall('vhost', 'noticeChange', array('localhost', $prefix . $vhost));
		whm_return(200);
	}

	/**
	 * 删除
	 * Enter description here ...
	 */
	public function del_all_cdn()
	{
		$nodename = ep_request_str('nodename');

		if ($nodename === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $nodename)) {
			whm_return(400, array('error' => 'invalid nodename'));
		}

		$prefix = $this->cdn_prefix . $nodename . '_';
		$len = strlen($prefix);
		$acess_dir = $GLOBALS['safe_dir'] . '../' . $this->cdn_dir . '/';
		daocall('vhost', 'delNodeCdn', array($prefix));
		daocall('vhostinfo', 'delNodeCdn', array($prefix));

		if (is_dir($acess_dir)) {
			$op = opendir($acess_dir);

			if ($op !== false) {
				while (($file = readdir($op)) !== false) {
					if ($file == '.' || $file == '..') {
						continue;
					}

					if (substr($file, 0, $len) == $prefix) {
						@unlink($acess_dir . $file);
					}
				}

				closedir($op);
			}
		}

		apicall('vhost', 'noticeChange', array('localhost'));
		whm_return(200);
	}

	public function sync()
	{
		$nodename = ep_request_str('nodename');

		if ($nodename === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $nodename)) {
			whm_return(400, array('error' => 'invalid nodename'));
		}

		$sync = $this->json_array('sync');
		$del = $this->json_array('del');
		$url = $this->json_array('url');
		$result = apicall('cdnSlave', 'sync', array($nodename, $sync, $del, $url));

		if (!is_array($result) || empty($result['success'])) {
			$errText = array();

			if (is_array($result) && isset($result['errors']) && is_array($result['errors'])) {
				foreach (array_slice($result['errors'], 0, 5) as $err) {
					if (is_scalar($err) && trim(strval($err)) !== '') {
						$errText[] = trim(strval($err));
					}
				}
			}

			$msg = !empty($errText) ? implode('; ', $errText) : 'cdn sync failed';
			whm_return(500, array('error' => $msg, 'result' => $result));
		}

		whm_return(200, $result);
	}

	/**
	 * 安全解析 JSON 数组参数：缺省为空数组，非法 JSON 直接 400。
	 */
	private function json_array($key)
	{
		if (!isset($_REQUEST[$key]) || $_REQUEST[$key] === '') {
			return array();
		}

		// 数组入参在 PHP 8 下会让 json_decode() 抛 TypeError（500）；这是客户端
		// 构造错误，按无效载荷拒绝，而不是让它打崩入口。
		if (!is_string($_REQUEST[$key])) {
			whm_return(400, array('error' => 'invalid ' . $key . ' payload'));
		}

		$value = json_decode($_REQUEST[$key], true);

		if (!is_array($value)) {
			whm_return(400, array('error' => 'invalid ' . $key . ' payload'));
		}

		return $value;
	}

	/**
	 * @deprecated 请用新接口sync
	 * @return boolean
	 */
	public function sync_vhost_cdn()
	{
		$cdn_dir = 'cdn';
		$acess_dir = $GLOBALS['safe_dir'] . '../' . $this->cdn_dir . '/';

		// 原实现把字符串 '0700' 当十进制 700 解析，且不检查创建结果。
		if (!is_dir($acess_dir) && !@mkdir($acess_dir, 0700, true) && !is_dir($acess_dir)) {
			whm_return(500, array('error' => '无法创建 CDN 配置目录'));
		}

		$nodename = ep_request_str('nodename');
		$info_raw = base64_decode(ep_request_str('info', '', null, false));
		$vhostinfo = is_string($info_raw) ? (array) json_decode($info_raw, true) : array();
		$vhost_name = (isset($vhostinfo['name']) && is_scalar($vhostinfo['name'])) ? trim(strval($vhostinfo['name'])) : '';

		// 节点名/站点名会拼进 access.d 文件名与 vhost 名，含 / 或 .. 即目录穿越。
		if ($nodename === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $nodename)
			|| $vhost_name === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $vhost_name)) {
			whm_return(400, array('error' => 'invalid nodename or vhost name'));
		}

		$prefix = $this->cdn_prefix . $nodename . '_';
		$arr = $vhostinfo;

		/* 口令来自对端下发的明文 md5（32 位十六进制）。缺失或格式异常即拒绝：
		 * 若允许空值落库，该站点面板将出现「空口令」记录，配合 vhost 登录
		 * 校验逻辑属于高危组合。 */
		if (!isset($arr['passwd']) || !is_string($arr['passwd'])
			|| !preg_match('/^[a-f0-9]{32}$/', $arr['passwd'])) {
			whm_return(400, array('error' => 'invalid vhost passwd'));
		}

		$arr['name'] = $prefix . $vhost_name;
		$oldvhost = daocall('vhost', 'getVhost', array($arr['name']));
		/* 站点不存在时 getVhost 返回 false，取 uid 下标在 PHP 8 会告警；
		 * 新建场景没有旧 uid，归一则跳过复用。 */
		$uid = (is_array($oldvhost) && !empty($oldvhost['uid'])) ? $oldvhost['uid'] : null;
		$xmlfilename = $arr['name'] . '.xml';
		$arr['web_quota'] = 0;
		$arr['db_quota'] = 0;
		$arr['uid'] = $uid;
		$arr['cdn'] = 1;
		$arr['access'] = $xmlfilename;
		$arr['db_name'] = null;
		$arr['ftp'] = 0;
		$arr['templete'] = 'html';
		$arr['subtemplete'] = null;
		$arr['product_id'] = 0;
		$arr['doc_root'] = $this->cdn_dir;
		daocall('vhost', 'insertVhost', array($arr));

		// insertVhost 无论 REPLACE 是否成功都返回 uid，必须回查确认站点真的落库，
		// 否则后续 access.xml 已写、DB 却没有站点，CDN 节点会以空配置上线。
		if (!daocall('vhost', 'getVhost', array($arr['name']))) {
			@unlink($acess_dir . $xmlfilename);
			whm_return(500, array('error' => '创建 CDN 站点失败'));
		}

		$domain_b64 = base64_decode(ep_request_str('domain', '', null, false));
		$domain_raw = is_string($domain_b64) ? json_decode($domain_b64) : null;
		// stdClassToArray(null) 会遍历 null 并返回 null，count(null) 在 PHP 8 抛 TypeError。
		$domain = $this->stdClassToArray(is_array($domain_raw) || is_object($domain_raw) ? $domain_raw : array());
		$domain = is_array($domain) ? $domain : array();
		$access = base64_decode(ep_request_str('access', '', null, false));

		if (!is_string($access)) {
			@unlink($acess_dir . $xmlfilename);
			whm_return(400, array('error' => 'invalid access payload'));
		}

		/* 先写临时文件再 rename：直接 'wt' 截断后若短写，旧访问规则已被清空，
		 * 新规则又不完整，kangle 可能按残缺/缺失的 access 文件放行全部请求。
		 * 原子替换失败时旧规则原样保留。 */
		/* 随机临时名 + 拒绝预置软链 + 独占创建：固定 pid 名在并发请求间可互相
		 * 覆盖，也能被预置符号链接把访问规则写到任意文件；随后分块写满再原子替换。 */
		$access_file = $acess_dir . $xmlfilename;
		$rand = function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999);
		$access_tmp = $access_file . '.tmp.' . getmypid() . '.' . $rand;

		if (is_link($access_tmp)) {
			whm_return(500, array('error' => 'CDN 访问配置临时文件为符号链接'));
		}

		$fp = @fopen($access_tmp, 'xb');

		if (!$fp) {
			whm_return(500, array('error' => '无法写入 CDN 访问配置'));
		}

		// 磁盘满时 fwrite 只返回已写字节数；原实现忽略短写，残缺规则照样上线，
		// 本函数继续建库并返回成功，CDN 会以错误策略对外服务。分块写满后校验。
		$alen = strlen($access);
		$aoff = 0;

		while ($aoff < $alen) {
			$n = @fwrite($fp, substr($access, $aoff, 8192));

			if ($n === false || $n === 0) {
				break;
			}

			$aoff += $n;
		}

		$flushed = @fflush($fp);
		$closed = @fclose($fp);

		if ($aoff !== $alen || !$flushed || !$closed) {
			@unlink($access_tmp);
			whm_return(500, array('error' => 'CDN 访问配置写入不完整'));
		}

		if (!@rename($access_tmp, $access_file)) {
			@unlink($access_tmp);
			whm_return(500, array('error' => 'CDN 访问配置替换失败'));
		}

		global $default_db;
		$db = $default_db;

		if (!$db) {
			whm_return(1043);
		}

		try {
			$db->beginTransaction();
		}
		catch (PDOException $e) {
			try {
				$db = $this->getDbLink();
				$db->beginTransaction();
			}
			catch (PDOException $c) {
				$ret['msg'] = $c->getMessage();
				whm_return(500, $ret);
			}
		}

		$result = daocall('vhostinfo', 'delAllInfo', array($arr['name']));

		if (0 < count($domain)) {
			if ($result === false) {
				$db->rollBack();
				apicall('vhost', 'noticeChange', array('localhost', $arr['name']));
				return false;
			}

			$add_failed = false;

			/* 与 sync_cdn_domain 同口径校验：域名条目来自对端 JSON，缺字段/数组值
			 * 会让 is_ipv4() 在 PHP 8 抛 TypeError 或把畸形标量写入 vhostinfo。 */
			foreach ($domain as $in) {
				if (!is_array($in)) {
					$db->rollBack();
					@unlink($acess_dir . $xmlfilename);
					whm_return(500, array('error' => 'invalid domain entry'));
				}

				foreach (array('vhost', 'name', 'type', 'value') as $field) {
					if (!isset($in[$field]) || !is_scalar($in[$field])) {
						$db->rollBack();
						@unlink($acess_dir . $xmlfilename);
						whm_return(500, array('error' => 'invalid domain field'));
					}
				}
			}

			$remote_ip = isset($_SERVER['REMOTE_ADDR']) && is_scalar($_SERVER['REMOTE_ADDR'])
				? strval($_SERVER['REMOTE_ADDR']) : '';

			foreach ($domain as $in) {
				$in_value = strval($in['value']);
				$check_value = apicall('utils', 'is_ipv4', array($in_value));
				$infovalue = $in_value;

				if (!$check_value) {
					$infovalue = 'http://' . $remote_ip . '/';
				}

				if (!daocall('vhostinfo', 'addInfo', array($prefix . strval($in['vhost']), strval($in['name']), strval($in['type']), $infovalue))) {
					$add_failed = true;
					break;
				}
			}

			// 原实现失败后仅 break 并继续 commit：回滚后事务已结束，commit 抛异常，
			// 且外部仍可能收到成功响应；这里明确回滚并返回 500。
			if ($add_failed) {
				$db->rollBack();
				@unlink($acess_dir . $xmlfilename);
				whm_return(500, array('error' => '写入 CDN 域名失败'));
			}
		}

		if (!$db->commit()) {
			$db->rollBack();
			@unlink($acess_dir . $xmlfilename);
			whm_return(500, array('error' => '提交 CDN 站点数据失败'));
		}

		apicall('vhost', 'noticeChange', array('localhost', $arr['name']));
		whm_return(200);
	}

	private function getDbLink()
	{
		global $db_cfg;
		$dsn = $db_cfg['default']['dsn'];
		// 与 DAO 的 db_connectx() 同口径：写锁退避 + WAL，避免 CDN 同步与面板并发写
		// vhs.db 时绕过统一连接配置直接返回 database is locked。
		$pdo = new PDO($dsn, null, null, array(PDO::ATTR_TIMEOUT => 5));
		try {
			$pdo->exec('PRAGMA busy_timeout = 5000');
			$pdo->exec('PRAGMA journal_mode = WAL');
		}
		catch (Throwable $e) {
		}
		return $pdo;
	}

	public function test()
	{
		whm_return(200);
	}

	/**
	 * 将stdclass转为数组
	 * Enter description here ...
	 * @param unknown_type $arr
	 */
	private function stdClassToArray($arr)
	{
		$ar = array();

		if (!is_array($arr) && !is_object($arr)) {
			return $ar;
		}

		foreach ($arr as $a) {
			$ar[] = (array) $a;
		}

		return $ar;
	}

	/**
	 * v2.0.5
	 * @deprecated
	 * 数组，需要用json传送
	 * Enter description here ...
	 */
	public function sync_cdn_domain()
	{
		$raw_info = ep_request_str('info');
		$decoded = is_string($raw_info) && $raw_info !== '' ? json_decode($raw_info, true) : null;
		$info = is_array($decoded) ? $decoded : array();
		$nodename = trim(ep_request_str('nodename'));
		$vhost = trim(ep_request_str('vhost'));

		if (!$info) {
			exit("info is empty\r\n");
		}

		// 节点名/站点名会拼进 vhost 名称前缀；与 sync_vhost_cdn 同口径校验，
		// 避免任意前缀污染其它站点数据或触发异常字符路径。
		if (!$vhost) {
			exit("vhost is empty\r\n");
		}

		if (!$this->validNodeName($nodename)
			|| !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $vhost)) {
			exit("error: invalid vhost or nodename\r\n");
		}

		foreach (array('name', 'type', 'value') as $field) {
			if (!isset($info[$field]) || !is_scalar($info[$field])) {
				exit("error: invalid info field\r\n");
			}
		}

		$prefix = $nodename . '_';
		$mode = ep_request_str('mode');
		$infovalue = strval($info['value']);
		$check_value = apicall('utils', 'is_ipv4', array($infovalue));

		if (!$check_value) {
			$remote_ip = isset($_SERVER['REMOTE_ADDR']) && is_scalar($_SERVER['REMOTE_ADDR'])
				? strval($_SERVER['REMOTE_ADDR']) : '';
			$infovalue = 'http://' . $remote_ip . '/';
		}

		$name = strval($info['name']);
		$type = strval($info['type']);

		switch ($mode) {
		case 'add':
			apicall('vhost', 'addInfo', array($prefix . $vhost, $name, $type, $infovalue));
			break;

		case 'del':
			apicall('vhost', 'delInfo', array($prefix . $vhost, $name, $type, $infovalue));
			break;

		default:
			break;
		}
	}

	/**
	 * 非数组，不用json
	 * $_REQUEST['access'] base64
	 * $_REQUEST['nodename']
	 * $_REQUEST['vhost']
	 * @deprecated
	 */
	public function sync_cdn_access()
	{
		// 修复：$_REQUEST['access'] 可能为数组，PHP 8 下 base64_decode(array) 抛 TypeError；未定义/数组时降级为空串，由下方 !$access 拦截。
		$access = base64_decode(ep_request_str('access', '', null, false));
		$nodename = ep_request_str('nodename');
		$vhost = ep_request_str('vhost', '', null, false);

		// 账号/节点名会直接拼进 access.d 文件名，含 / 或 .. 即目录穿越。
		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $vhost)
			|| !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $nodename)) {
			exit("error: invalid vhost or nodename\r\n");
		}

		$prefix = $nodename . '_';

		if (!$access || !$vhost || !$nodename) {
			exit("error: access or nodename or vhost is empty\r\n");
		}

		if (!daocall('vhost', 'getVhost', array($vhost))) {
			exit('vhost ' . $vhost . ' not found');
		}

		$acess_dir = $GLOBALS['safe_dir'] . 'access.d/';

		// 原实现把字符串 '0700' 传给 mkdir（按十进制 700 解析，落成 01274），
		// 且失败不检查；此处用八进制常量并校验目录创建结果。
		if (!is_dir($acess_dir) && !@mkdir($acess_dir, 0700, true) && !is_dir($acess_dir)) {
			exit("error: create access.d failed\r\n");
		}

		$xmlfilename = $acess_dir . $prefix . $vhost . '.xml';
		$access_file = $xmlfilename;
		$access_tmp = $access_file . '.tmp.' . getmypid() . '.'
			. (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
		$fp = false;

		// 与 sync_cdn_domain 同口径：拒绝预置软链 + 独占创建 + 分块写满 + 原子替换。
		if (!is_link($access_tmp)) {
			$fp = @fopen($access_tmp, 'xb');
		}

		if (!$fp) {
			whm_return(500, array('error' => '无法写入 CDN 访问配置'));
		}

		$alen = strlen($access);
		$aoff = 0;

		while ($aoff < $alen) {
			$n = @fwrite($fp, substr($access, $aoff, 8192));

			if ($n === false || $n === 0) {
				break;
			}

			$aoff += $n;
		}

		$flushed = @fflush($fp);
		$closed = @fclose($fp);

		if ($aoff !== $alen || !$flushed || !$closed) {
			@unlink($access_tmp);
			whm_return(500, array('error' => 'CDN 访问配置写入不完整'));
		}

		if (!@rename($access_tmp, $access_file)) {
			@unlink($access_tmp);
			whm_return(500, array('error' => 'CDN 访问配置替换失败'));
		}

		global $default_db;
	}

	/**
	 * @deprecated
	 * Enter description here ...
	 * @param unknown_type $vh
	 */
	private function build_vh($vh)
	{
		$self_host = isset($_SERVER['SERVER_NAME']) ? strval($_SERVER['SERVER_NAME']) : strval(gethostname());

		if ($self_host === '') {
			$self_host = 'localhost';
		}

		$self_ip = gethostbyname($self_host);
		$vh_name = isset($vh['name']) && is_scalar($vh['name']) ? strval($vh['name']) : '';
		$vh_status = isset($vh['status']) && is_scalar($vh['status']) ? strval($vh['status']) : '0';
		$domains = daocall('vhostinfo', 'getDomain', array($vh_name));
		/* 该输出会被主节点原样落成 kangle vh.d 配置并解析：与 shell.api.php
		 * 的 build_vh 同口径做 XML 转义，历史脏数据/含 & 或引号的值不再破坏 XML
		 * 或闭合属性注入额外节点。 */
		$name_attr = '@' . apicall('utils', 'xmlencode', array($self_ip))
			. ':' . apicall('utils', 'xmlencode', array($vh_name));
		echo '<vh name=\'' . $name_attr . '\' doc_root=\'www\' status=\'' . apicall('utils', 'xmlencode', array($vh_status)) . "' inherit='off'>\n";

		if (is_array($domains)) {
			foreach ($domains as $domain) {
				if (!is_array($domain) || !isset($domain['value'], $domain['name'])) {
					continue;
				}

				$value = strval($domain['value']);

				if (strncasecmp($value, 'http://', 7) != 0) {
					$value = 'http://' . $self_ip . '/';
				}

				echo '\t<host dir=\'' . apicall('utils', 'xmlencode', array($value))
					. '\'>' . apicall('utils', 'xmlencode', array(strval($domain['name']))) . "</host>\n";
			}
		}

		echo "</vh>\n";
	}

	/**
	 * @deprecated
	 * Enter description here ...
	 */
	public function list_vh()
	{
		$vhs = daocall('vhost', 'listVhost', array(null));
		echo "<vhs>\n";

		/* listVhost 查询失败返回 false，foreach(false) 在 PHP 8 会告警。 */
		if (is_array($vhs)) {
			foreach ($vhs as $vh) {
				$this->build_vh($vh);
			}
		}

		echo "</vhs>\n";
		echo "<!--configfileisok-->\n";
	}

	/**
	 * 主节点获取辅节点流量API,同时启动同步主节点的cdn设置
	 * 同步主节点cdn,虚拟主机设置。$_SERVER['REMOTE_ADDR']主节点IP
	 * 为防止其他意外<错误信息等>，在流量信息之前 加上status=200|分割,方便取数据时，以此分割
	 * 之后需要通知kangle 重新加载同步过来的虚拟主机
	 * @deprecated
	 */
	public function getflow()
	{
		$msg = ep_request_str('msg', '', null, false);
		$nodename = trim(ep_request_str('nodename'));

		if ($nodename === '') {
			$nodename = isset($_SERVER['REMOTE_ADDR']) ? strval($_SERVER['REMOTE_ADDR']) : '';
		}

		/* nodename 会拼进 vh.d/<nodename>.xml 路径：原实现直传请求值，
		 * 可借 ../ 把任意 XML 写到目标目录之外。 */
		if (!$this->validNodeName($nodename)) {
			whm_return(400, array('error' => 'invalid nodename'));
		}

		$this->sync_cdn($nodename, $msg);
		$server_name = isset($_SERVER['SERVER_NAME']) && is_scalar($_SERVER['SERVER_NAME'])
			? strval($_SERVER['SERVER_NAME']) : strval(gethostname());
		$ip = gethostbyname($server_name);
		$prefix = '@' . $ip . ':';
		apicall('vhost', 'noticeChange', array('localhost', false));
		$result = apicall('cdn', 'getflow', array($prefix, 0));
		echo 'status=200|';
		/* 节点不可达时 apicall 返回 false，直接 ->get() 在 PHP 8 抛致命 TypeError。 */
		if (!is_object($result)) {
			return '';
		}
		return $result->get('flow', 0);
	}

	/**
	 * 接收post过来的cdn数据，并写入到文件
	 *@deprecated
	 */
	private function sync_cdn($nodename, $msg)
	{
		$nodename = is_scalar($nodename) ? trim(strval($nodename)) : '';
		$msg = is_scalar($msg) ? strval($msg) : '';

		if ($nodename === '' || $msg === '') {
			return true;
		}

		/* 纵深防御：即使调用方漏校验，也不允许节点名带路径穿越字符。 */
		if (!$this->validNodeName($nodename) || strlen($msg) > 8388608) {
			trigger_error('invalid nodename or oversized message');
			return false;
		}

		$filename = $nodename . '.xml';
		$dir = $GLOBALS['safe_dir'] . 'vh.d/';

		if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
			trigger_error('cann\'t create directory ' . $dir);
			return false;
		}

		$file = $dir . $filename;

		/* 不能先删旧配置再 rename：rename 失败会让节点 vh.d 配置直接消失，
		 * 后续 kangle 重载可能整节点站点丢失。改用 ep_write_file_atomic()
		 *（唯一随机临时名 + 完整写入 + rename）：并发同步同一节点时不再
		 * 共用固定 <node>.xml.tmp 互相覆盖出半截 XML，失败时旧配置原样保留。 */
		if (!ep_write_file_atomic($file, $msg, 0644)) {
			trigger_error('write ' . $file . ' failed');
			return false;
		}

		return true;
	}

	/**
	 * 节点名白名单：节点名会拼进 vh.d / access.d 文件名与前缀，必须拒绝
	 * 路径分隔符、.. 与控制字符；兼容 IPv6 字面量（getflow 无参时回落
	 * REMOTE_ADDR，IPv6 地址含冒号，通过 filter_var 校验放行）。
	 */
	private function validNodeName($n)
	{
		if (!is_scalar($n)) {
			return false;
		}

		$n = trim(strval($n));

		if ($n === '' || strlen($n) > 64 || strpos($n, '..') !== false) {
			return false;
		}

		if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $n)) {
			return true;
		}

		return filter_var($n, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
	}
}

?>