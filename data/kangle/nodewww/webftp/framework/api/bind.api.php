<?php
class BindAPI extends API
{
	private $domain_config_dir = "/vhs/bind/etc/";
	private $zonedir = "/vhs/bind/etc/zone/";
	private $os = true;
	private $include_file = "record.conf";
	private $rndc_config = "rndc.conf";
	private $named_config = "named.conf";
	private $bind_dir = "/vhs/bind/";
	private $views;
	private $key_host = "cnc-key";
	public function __construct()
	{
	}
	/**
	 * example www.kanglesoft.com
	 * @param $domain
	 */
	public function domainDig($domain, $host = "localhost", $view = "any")
	{
		if ($host == "localhost") {
			$host = "127.0.0.1";
		}
		$v = daocall("views", "getView", array($view));
		if (!$v) {
			$this->setErrorMsg("cann't find view: " . $view);
			return false;
		}
		$key = $view . "_key:" . $v["key"];
		// domainDig 的域名来自管理端请求，checkParam 不会移除 $() 或反引号；
		// 原实现直接拼接 exec 会形成命令注入。所有动态参数作为独立 shell 参数转义。
		$cmd = escapeshellarg($this->bind_dir . "bin/dig") . " @" . escapeshellarg($host) . " -y " . escapeshellarg($key) . " " . escapeshellarg($domain);
		exec($this->withTimeout($cmd, 10), $out, $status);
		if ($status != 0 && $status != 0 - 1) {
			$this->setErrorMsg("dig cmd run error");
			return false;
		}
		return implode("\n", $out);
	}
	public function checkBind()
	{
		if (file_exists($this->bind_dir . "sbin/named")) {
			$cmd = escapeshellarg($this->bind_dir . "sbin/rndc") . " status";
			exec($this->withTimeout($cmd, 10), $out, $status);
			if ($status != 0 && $status != 0 - 1) {
				$this->setErrorMsg("rndc status cmd run failed status:" . $status);
				return false;
			}
			if (count($out) === 0) {
				$this->setErrorMsg("rndc status return empty ");
				return false;
			}
			foreach ($out as $o) {
				if (strripos(trim($o), "running") !== false) {
					return true;
				}
			}
		}
		return false;
	}
	/**
	 * 校验 named 配置语法。
	 *
	 * dnssync / DNS 控制器会先写临时文件，校验通过后才 rename 覆盖 ip.conf。
	 * 原实现恒返回 true，畸形内容可直接替换线上配置导致 named 重载失败。
	 *
	 * @param string $filename
	 * @return bool
	 */
	public function checkConf($filename)
	{
		if (!is_string($filename) || $filename === '' || !is_file($filename)) {
			$this->setErrorMsg('named 配置文件不存在');
			return false;
		}

		$bin = $this->bind_dir . 'sbin/named-checkconf';

		if (is_executable($bin)) {
			$cmd = $bin . ' ' . escapeshellarg($filename);
			exec($this->withTimeout($cmd, 15), $out, $status);

			if ($status !== 0) {
				$this->setErrorMsg('named-checkconf 校验失败: ' . implode(' ', $out));
				return false;
			}

			return true;
		}

		/* 未安装 bind 时退化为基础完整性检查：空文件或花括号不配对的配置
		 * 不应覆盖现有 ip.conf。 */
		$content = @file_get_contents($filename);

		if ($content === false || trim($content) === '') {
			$this->setErrorMsg('named 配置内容为空');
			return false;
		}

		if (substr_count($content, '{') !== substr_count($content, '}')) {
			$this->setErrorMsg('named 配置花括号不匹配');
			return false;
		}

		return true;
	}
	public function checkZone($domain, $filename)
	{
		// 历史数据库中的域名也可能含有 shell 元字符，不能把校验责任只放在新入口。
		$cmd = $this->bind_dir . "sbin/named-checkzone " . escapeshellarg($domain) . " " . escapeshellarg($filename);
		exec($this->withTimeout($cmd, 30), $out, $status);
		if ($status != 0 && $status != 0 - 1) {
			$this->setErrorMsg("checkzone cmd result status=" . $status);
			return false;
		}
		if (count($out) <= 0) {
			$this->setErrorMsg("checkzone cmd out min 0 cmd=" . $cmd);
			return false;
		}
		foreach ($out as $o) {
			if (strtolower(trim($o)) == "ok") {
				return true;
			}
		}
		$this->setErrorMsg(implode(" ", $out));
		return false;
	}
	private function setErrorMsg($msg)
	{
		trigger_error($msg);
		$GLOBALS["bind_error_msg"] = $msg;
	}
	public function mk_dir()
	{
		if (!file_exists($this->zonedir) && !@mkdir($this->zonedir, 0700, true) && !is_dir($this->zonedir)) {
			$this->setErrorMsg("无法创建 zone 目录:" . $this->zonedir);
			return false;
		}

		return $this->mkdirAllHash();
	}
	public function generateConf()
	{
		if (!file_exists($this->domain_config_dir . $this->named_config)) {
			$key = $this->getBindSkey();
			if ($key === false) {
				$this->setErrorMsg("bindkey is empty line " . 134);
				return false;
			}
			if (!$this->generateRndcConf($key) || !$this->generateNamedConf($key)) {
				return false;
			}
		}
		return true;
	}
	public function namedRestart()
	{
		exec($this->withTimeout("killall named", 10), $out, $status);
		/* killall 成功只代表信号已发出，旧进程未必立刻退出。立即启动新 named 时
		 * 53/953 端口仍被占用，新进程会启动失败而 exec 仍可能返回 0，表现为
		 * 「重启成功」但 DNS 实际已停。最多等 5 秒，仍存活则强杀后再启动。 */
		$probe_status = 0;

		if ($status === 0) {
			for ($i = 0; $i < 50; ++$i) {
				exec($this->withTimeout("killall -0 named", 3), $probe, $probe_status);

				if ($probe_status !== 0) {
					break;
				}

				usleep(100000);
			}

			if ($probe_status === 0) {
				exec($this->withTimeout("killall -9 named", 10), $force_out, $force_status);
				sleep(1);
			}
		}

		exec($this->withTimeout("/vhs/bind/sbin/named", 30), $out, $status);
		if ($status != 0 && $status != 0 - 1) {
			$this->setErrorMsg(implode(" ", $out));
			return false;
		}
		daocall("setting", "add", array("dns_init", 1));
		return true;
	}
	/**
	 * bind初始化
	 * Enter description here ...
	 */
	public function bindInit($sync = true, $master = true)
	{
		$views = daocall("views", "viewsList", array());
		if (!is_array($views) || count($views) <= 0) {
			$this->setErrorMsg("DNS线路读取失败或为空，请先同步DNS线路 line " . 166);
			return false;
		}
		if ($master) {
			if (!$this->rundViewKey()) {
				return false;
			}
		}
		if (!$this->mk_dir()) {
			return false;
		}
		if (!$this->generateConf()) {
			return false;
		}
		if ($master) {
			if (!$this->writeAllDomainConf()) {
				return false;
			}
		}
		if ($sync) {
			if (!apicall("dnssync", "syncAllInit", array())) {
				return false;
			}
		}
		if (!$this->writeDomainConfig()) {
			$this->setErrorMsg("write domain conf is failed");
			return false;
		}
		if (!$this->namedRestart()) {
			return false;
		}
		return true;
	}
	/**
	 * 重写所有域名的配置文件
	 */
	public function writeAllDomainConf()
	{
		$domains = daocall("domains", "domainList", array());
		if (!is_array($domains)) {
			$this->setErrorMsg("读取域名列表失败");
			return false;
		}
		if (count($domains) <= 0) {
			return true;
		}
		foreach ($domains as $domain) {
			if (!$this->writeZoneFile($domain["name"], false)) {
				$this->setErrorMsg("writezonefile failed " . $domain["name"] . " line:" . 212);
				return false;
			}
		}
		return $this->rndcReload();
	}
	/**
	 * 重写一个域名的配置文件
	 * @param unknown_type $domain array
	 */
	public function writeZoneFile($domain, $reload = true)
	{
		/* $domain 会经 getHashDir() 拼进 zonedir，并作为 $ORIGIN 写入 zone。
		 * domainInit() 等入口直接把请求参数透传进来，若含 `../` 可在 zone 目录
		 * 之外递归建目录，换行还会注入 zone 指令。与 domainAdd/domainDel 共用
		 * 同一份白名单。 */
		$domain = $this->validDomain($domain);

		if ($domain === false) {
			$this->setErrorMsg("域名格式非法");
			return false;
		}

		$domain_dir = $this->zonedir . $this->getHashDir($domain);

		if (!is_dir($domain_dir) && !@mkdir($domain_dir, 0700, true) && !is_dir($domain_dir)) {
			$this->setErrorMsg("无法创建域名 zone 目录:" . $domain_dir);
			return false;
		}

		/* 并发发布保护：从读取解析记录到写出各 view 的 zone 文件全程持有域名级
		 * 排他锁。并发保存同一域名时，后写者若基于较早的数据库快照生成 zone，
		 * 会把先写者的新记录覆盖回去；锁内重读保证总是以最新已提交数据生成。
		 * reload 放在锁外，避免 rndc 慢/超时拖住同域名其它请求。 */
		$lock = $this->acquirePublishLock('zone:' . strtolower($domain));

		try {
			$views = daocall("views", "viewsList", array());
			$this->views = $views;
			if (!is_array($views) || count($views) <= 0) {
				$this->setErrorMsg("views 读取失败或为空 line " . 227);
				return false;
			}
			$zones = $this->getDomainZones($domain);
			if (!is_array($zones)) {
				$this->setErrorMsg("读取域名解析记录失败:" . $domain);
				return false;
			}
			foreach ($views as $v) {
				// view 同时作为 zone 文件名，必须与管理端白名单同口径，防止
				// 外部同步数据通过 ../ 穿越目录。
				if (!ep_dns_view_name_valid(isset($v["name"]) ? $v["name"] : null)) {
					$this->setErrorMsg("DNS 线路名称非法");
					return false;
				}
				$zone = isset($zones[$v["name"]]) && is_array($zones[$v["name"]]) ? $zones[$v["name"]] : array();
				if (!$zone) {
					$zone = $zones["any"];
				}
				if (!$this->domainWriteConf($domain, $v["name"], $zone)) {
					$this->setErrorMsg("write domain conf failed line:" . 237);
					return false;
				}
			}
		}
		finally {
			$this->releasePublishLock($lock);
		}

		if ($reload) {
			return $this->rndcReload();
		}
		return true;
	}
	/**
	 * 重写域名的解析文件
	 * @param  $domain
	 * @param  $view
	 * @param  $zone
	 */
	private function domainWriteConf($domain, $view, $zone)
	{
		$hash_dir = $this->getHashDir($domain);
		$domain_dir = $this->zonedir . $hash_dir;
		if (!file_exists($domain_dir)) {
			if (!@mkdir($domain_dir, 0700, true) && !is_dir($domain_dir)) {
				$this->setErrorMsg("无法创建域名 zone 目录:" . $domain_dir);
				return false;
			}
		}
		$ns = "root.kanglesoft.com.";
		$email = "www.kanglesoft.com.";
		$str = "\$TTL    3600" . "\n";
		$str .= "\$ORIGIN " . $domain . ".\n";
		$str .= "@\tSOA      " . $ns . " " . $email . " (\n";
		$str .= "\t\t" . (time() - 1000000000) . "\n";
		$str .= "\t\t86400\n";
		$str .= "\t\t15M;\n";
		$str .= "\t\t1W;\n";
		$str .= "\t\t10 )\n";
		$arr["name"] = $domain;
		$fileds = array("server");
		$info = daocall("domains", "getDomain", array($arr, $fileds));
		if (!is_array($info)) {
			$this->setErrorMsg("读取域名配置失败:" . $domain);
			return false;
		}
		if (!empty($info["server"])) {
			$server = daocall("servers", "serverGet", array($info));
			if (!is_array($server)) {
				$this->setErrorMsg("读取 DNS 服务器配置失败:" . $info["server"]);
				return false;
			}
			if (!empty($server["ns"])) {
				// NS 值直接拼进 zone：历史脏数据或绕过表单的写入都可能带换行，
				// 一条 NS 后接任意记录即可通过 named-checkzone 并对外发布。
				if (!ep_dns_hostname_valid($server["ns"])) {
					$this->setErrorMsg("DNS 服务器 NS 格式非法");
					return false;
				}
				$str .= "\t\tNS\t\t" . $server["ns"] . "\n";
			}
			$slaves = daocall("slaves", "slavesGet", array($info));
			if (!is_array($slaves)) {
				$this->setErrorMsg("读取从 DNS 服务器列表失败");
				return false;
			}
			if (0 < count($slaves)) {
				foreach ($slaves as $slave) {
					if (!isset($slave["ns"]) || !ep_dns_hostname_valid($slave["ns"])) {
						$this->setErrorMsg("从 DNS 服务器 NS 格式非法");
						return false;
					}
					$str .= "\t\tNS\t\t" . $slave["ns"] . "\n";
				}
			}
		}
		if (0 < count($zone)) {
			foreach ($zone as $zon) {
				if (!is_array($zon)) {
					continue;
				}

				foreach ($zon as $z) {
					if (!is_array($z)) {
						continue;
					}

					/* 记录会原样拼进 zone 文件。正常写入经 RecordAPI::normalizeRecord()
					 * 校验，但历史脏数据/备份恢复/直接写库可能绕过：换行或控制字符能注入
					 * 额外记录/zone 指令，空白/引号/分号/斜杠会破坏 zone 语法。此处按同
					 * 口径再校验，命中非法记录整份 zone 拒绝发布（不静默丢弃记录）。 */
					$z_name = isset($z["name"]) && is_scalar($z["name"]) ? trim(strval($z["name"])) : "";
					$z_type = isset($z["type"]) && is_scalar($z["type"]) ? strtoupper(trim(strval($z["type"]))) : "";
					$z_value = isset($z["value"]) && is_scalar($z["value"]) ? strval($z["value"]) : "";
					$z_ttl = isset($z["ttl"]) && is_scalar($z["ttl"]) ? intval($z["ttl"]) : 3600;

					if ($z_name === "" || strlen($z_name) > 253
						|| preg_match('/[\s\x00-\x1F\x7F"\'\\\\\/;]/', $z_name)
						|| $z_type === "" || !preg_match('/^[A-Z0-9]{1,16}$/', $z_type)
						|| preg_match('/[\x00-\x1F\x7F]/', $z_value)
						|| $z_ttl < 0) {
						$this->setErrorMsg("解析记录格式非法:" . $domain);
						return false;
					}

					$str .= $z_name . "\t" . $z_ttl . "\t" . $z_type;

					if ($z_type == "MX") {
						$prio = isset($z["prio"]) && is_scalar($z["prio"]) ? intval($z["prio"]) : 0;
						$str .= "\t" . $prio;
					}

					$str .= "\t" . $z_value . "\n";
				}
			}
		}
		$view_file = $domain_dir . "/" . $view;
		/* 新建分支此前不执行 named-checkzone，非法记录会直接随 named.conf 发布；
		 * 现在新建与覆盖统一走同目录唯一临时文件（pid + 随机串）：并发保存/定时刷新
		 * 同一 zone 时不再共用固定 <view>.tmp 互相覆盖出半截配置，且都先写临时文件并
		 * 通过 named-checkzone 校验后再 rename，失败时旧 zone 原样保留。 */
		$view_tmp_file = $view_file . '.tmp.' . getmypid() . '.';
		$view_tmp_file .= (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
		$view_tmp_file .= '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
		if (is_link($view_tmp_file)) {
			$this->setErrorMsg('临时 zone 文件为符号链接，已拒绝写入');
			return false;
		}
		/* 独占创建（xb）封住 is_link 检查与写入之间的软链替换窗口。 */
		$fp = @fopen($view_tmp_file, 'xb');
		if (!$fp) {
			$this->setErrorMsg("打开文件失败:" . $view_tmp_file . " line " . 301);
			return false;
		}
		// 磁盘满时 fwrite 会短写，截断的 zone 若恰好停在记录边界，
		// checkZone 仍会通过并发布出去；分块写满并校验 flush/close。
		$len = strlen($str);
		$written = 0;
		while ($written < $len) {
			$n = @fwrite($fp, substr($str, $written));
			if ($n === false || $n === 0) {
				break;
			}
			$written += $n;
		}
		$flushed = @fflush($fp);
		$closed = fclose($fp);
		if ($written !== $len || !$flushed || !$closed) {
			@unlink($view_tmp_file);
			$this->setErrorMsg("写入 zone 文件不完整:" . $view_tmp_file . " line " . 301);
			return false;
		}
		$check = $this->checkZone($domain, $view_tmp_file);
		if ($check !== true) {
			@unlink($view_tmp_file);
			if ($check === false) {
				$this->setErrorMsg("check zone file failed line:" . 308);
			}
			else {
				$this->setErrorMsg(implode(" ", $check));
			}
			return false;
		}
		// Linux 下 rename 可原子替换目标；原实现先 unlink 旧 zone，一旦
		// rename 失败会把最后一份可解析配置也删掉。
		if (!@rename($view_tmp_file, $view_file)) {
			@unlink($view_tmp_file);
			$this->setErrorMsg("无法重命名文件" . $view_tmp_file . " line " . 314);
			return false;
		}
		if (!file_exists($view_file)) {
			$this->setErrorMsg("file not found " . $view_file . " line:" . 318);
			return false;
		}
		return true;
	}
	/**
	 * 重写所有域名的解析包含文件record.conf
	 */
	public function writeDomainConfig($master = null, $domains = null)
	{
		// 空串按「未指定主节点」归一，避免与 === null 判定不一致。
		if ($master === '') {
			$master = null;
		}

		// $master 会拼进 named.conf 的 server 指令（同步时取自远端地址）；
		// 非 null 时必须是 IP 或合法主机名，避免闭合语句注入配置。
		if ($master !== null && !ep_dns_address_valid($master)) {
			$this->setErrorMsg("主 DNS 服务器地址非法");
			return false;
		}

		$record_file = $this->domain_config_dir . $this->include_file;

		/* 并发发布保护：从数据库取域名/线路快照到生成并原子替换 record.conf
		 * 全程持有记录级排他锁，避免并发请求用较早快照覆盖较新配置（丢失刚
		 * 添加/删除的域名）。锁在 rename 后、reload 前释放，重载与从节点同步
		 * 不占用锁。 */
		$lock = $this->acquirePublishLock('record.conf');

		try {
			$renamed = $this->writeDomainConfigBody($master, $domains, $record_file);
		}
		finally {
			$this->releasePublishLock($lock);
		}

		if ($renamed !== true) {
			return false;
		}

		// 配置已改写但 reload 失败时，named 仍按旧配置运行，界面却提示成功。
		if (!$this->rndcReload()) {
			return false;
		}

		if ($master === null) {
			// 主节点配置成功但下发从节点失败时，从节点解析长期停留在旧记录。
			if (!apicall("dnssync", "syncAllNOdeDns", array())) {
				$this->setErrorMsg("主节点配置已更新，但从节点同步失败");
				return false;
			}
		}

		return true;
	}

	/**
	 * 生成并原子替换 record.conf（调用方已持发布锁）。
	 * @return bool 写文件并 rename 成功返回 true
	 */
	private function writeDomainConfigBody($master, $domains, $record_file)
	{
		if ($domains === null) {
			$domains = daocall("domains", "domainList", array());
			if (!is_array($domains)) {
				$this->setErrorMsg("读取域名列表失败");
				return false;
			}
			/* 空域名列表不能提前 return true：删除最后一个域名后必须把
			 * record.conf 重写为不含任何 zone 的合法配置并 reload，否则旧
			 * include 仍引用已删 zone，BIND reload/重启失败。 */
		}
		if (!is_array($domains)) {
			$this->setErrorMsg("待同步域名列表格式错误");
			return false;
		}
		$views = daocall("views", "viewsList", array());
		if (!is_array($views) || count($views) <= 0) {
			$this->setErrorMsg("读取 DNS 线路失败或线路为空");
			return false;
		}
		if ($master === null) {
			$slaves = daocall("slaves", "slavesGet", array());
			if (!is_array($slaves)) {
				$this->setErrorMsg("读取从 DNS 服务器列表失败");
				return false;
			}
		}
		$string = "";
		foreach ($views as $view) {
			// name 会同时进入引号字符串和 key 指令，secret 也会进入引号字符串；
			// 外部 DNS 同步不走管理端表单，必须在这里拒绝换行、引号和路径字符。
			if (!isset($view["name"], $view["key"])
				|| !ep_dns_view_name_valid($view["name"])
				|| !ep_dns_view_key_valid($view["key"])) {
				$this->setErrorMsg("DNS 线路名称或 TSIG key 非法");
				return false;
			}
			/* TSIG 算法改 hmac-sha256：hmac-md5 已被 RFC 8945 列为不应使用，
			 * 密钥可被离线爆破后伪造 AXFR/动态更新响应（DNS 缓存投毒）。
			 * 与 rndc 配置同口径；views 表的 key 仍作为共享密钥原样写入。 */
			$string .= "key\t\"" . $view["name"] . "_key\" {\n";
			$string .= "\t\talgorithm hmac-sha256;\n";
			$string .= "\t\tsecret \"" . $view["key"] . "\";\n";
			$string .= "};\n";
		}
		foreach ($views as $view) {
			$match_key = "";
			foreach ($views as $view2) {
				if ($view["name"] == $view2["name"]) {
					$match_key .= "key " . $view2["name"] . "_key; ";
				} else {
					$match_key .= "!key " . $view2["name"] . "_key; ";
				}
			}
			$string .= "view \"" . $view["name"] . "\" {\n";
			$string .= "\tmatch-clients { " . $match_key . $view["name"] . ";};\n";
			if ($master === null) {
				$string .= "\tserver 127.0.0.1 {\n";
				$string .= "\t\tkeys { " . $view["name"] . "_key; };\n";
				$string .= "\t};\n";
				if (0 < count($slaves)) {
					foreach ($slaves as $slave) {
						// 从服务器地址是 named.conf 的 server <addr> 指令参数，
						// 换行/分号可注入任意配置段。
						if (!isset($slave["slave"]) || !ep_dns_address_valid($slave["slave"])) {
							$this->setErrorMsg("从 DNS 服务器地址非法");
							return false;
						}
						$string .= "\tserver " . $slave["slave"] . " {\n";
						$string .= "\t\tkeys { " . $view["name"] . "_key; };\n";
						$string .= "\t};\n";
					}
				}
				$string .= "\tallow-transfer { key \"" . $view["name"] . "_key\";};\n";
			} else {
				$string .= "\tserver " . $master . " {\n";
				$string .= "\t\tkeys { " . $view["name"] . "_key; };\n";
				$string .= "\t};\n";
			}
			foreach ($domains as $do) {
				if (!is_array($do)) {
					$do = (array) $do;
				}
				// 同步接口可绕过 domain API，故 named.conf 写入边界仍需校验；
				// 否则 name 中的换行/引号会注入任意 BIND 配置段。
				if (!isset($do["name"]) || !is_string($do["name"]) || trim($do["name"]) === ''
					|| strlen($do["name"]) > 253 || preg_match('/[\s\x00-\x1F\x7F"\'\\\\\/;]/', $do["name"])) {
					$this->setErrorMsg("同步域名名称非法");
					return false;
				}
				$string .= "\tzone \"" . $do["name"] . "\" IN {\n";
				if ($master === null) {
					$string .= "\t\ttype master;\n";
					$string .= "\t\tfile \"" . $this->getDoaminFile($do["name"]) . "/" . $view["name"] . "\";\n";
				} else {
					$string .= "\t\ttype slave;\n";
					$string .= "\t\tfile \"" . $this->getSlaveFileName($do["name"], $view["name"]) . "\";\n";
					$string .= "\t\tmasters  {\n";
					$string .= "\t\t\t" . $master . ";\n";
					$string .= "\t\t};\n";
				}
				$string .= "\t};\n";
			}
			$string .= "};\n";
		}
		/* 先写同目录临时文件并做语法校验，通过后再 rename 覆盖：原实现直接
		 * 截断目标文件，写入中途失败/进程被杀会留下半截 record.conf，named
		 * 重启时整份配置不可解析，DNS 将无法启动。 */
		$tmp_file = $record_file . '.tmp.' . getmypid();
		$tmp_file .= '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
		if (is_link($tmp_file)) {
			$this->setErrorMsg('临时 zone 配置为符号链接，已拒绝写入');
			return false;
		}
		/* 独占创建（xb）封住 is_link 检查与写入之间的软链替换窗口。 */
		$fp = @fopen($tmp_file, 'xb');
		if (!$fp) {
			$this->setErrorMsg("打开文件失败" . $tmp_file . " line " . 429);
			return false;
		}
		// 短写的 include 文件会让 named 拒绝加载整份配置，原实现直接提示成功。
		$len = strlen($string);
		$written = 0;
		while ($written < $len) {
			$n = @fwrite($fp, substr($string, $written));
			if ($n === false || $n === 0) {
				break;
			}
			$written += $n;
		}
		$flushed = @fflush($fp);
		$closed = @fclose($fp);
		if ($written !== $len || !$flushed || !$closed) {
			@unlink($tmp_file);
			$this->setErrorMsg("写入 zone 配置不完整" . $tmp_file . " line " . 429);
			return false;
		}

		if (!$this->checkConf($tmp_file)) {
			@unlink($tmp_file);
			return false;
		}

		if (!@rename($tmp_file, $record_file)) {
			@unlink($tmp_file);
			$this->setErrorMsg("替换 zone 配置失败" . $record_file . " line " . 429);
			return false;
		}

		return true;
	}
	public function getBindDir()
	{
		return $this->bind_dir;
	}
	private function getSlaveFileName($domain, $view)
	{
		return $this->getHashDir($domain) . "." . $view;
	}
	public function rundViewKey()
	{
		$views = daocall("views", "viewsList", array());
		if (!is_array($views) || count($views) <= 0) {
			return false;
		}
		foreach ($views as $view) {
			if (0 < strlen($view["key"])) {
				continue;
			}
			$arr["key"] = $this->getDnsKey();
			if (!$arr["key"]) {
				$this->setErrorMsg("Dnskey is empty line " . 462);
				return false;
			}
			// 密钥写库失败时继续会用空 key 生成 named 配置，界面却显示初始化成功。
			if (!daocall("views", "viewUpdate", array($view["name"], $arr))) {
				$this->setErrorMsg("保存 DNS 线路密钥失败:" . $view["name"]);
				return false;
			}
		}
		return true;
	}
	public function mkdirAllHash()
	{
		$i = 0;
		while ($i <= 255) {
			$str = sprintf("%02x", $i);
			$dir = $this->zonedir . $str;
			// 原实现目录已存在时 continue 却没有递增 $i，00 hash 目录
			// 一旦存在，bindInit 就永久卡死；且 mkdir 失败仍报成功。
			if (!file_exists($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
				$this->setErrorMsg("无法创建 zone hash 目录:" . $dir);
				return false;
			}
			++$i;
		}
		return true;
	}
	private function getDomainZones($domain)
	{
		$zones = array("any" => array());
		/* 低负载：原实现用 view!='any' 与 view='any' 两次 SQL 取回同一域名的记录，
		 * 而每次记录增删/域名变更都会经 writeZoneFile() 调用本方法。这里合并为一次
		 * recordList 查询再按 view 分组，结果顺序与原两段查询一致（先非 any 行、
		 * 后 any 行），同时消除两次查询之间并发写入造成的快照不一致。 */
		$records = daocall("records", "recordList", array(array("domain" => $domain)));

		if (!is_array($records)) {
			return false;
		}

		$other = array();
		$any_rows = array();

		foreach ($records as $re) {
			if (!is_array($re) || !isset($re["view"], $re["name"])) {
				continue;
			}

			if (strval($re["view"]) === "any") {
				$any_rows[] = $re;
			}
			else {
				$other[] = $re;
			}
		}

		foreach ($other as $re) {
			$zones[$re["view"]][$re["name"]][] = $re;
		}

		foreach ($any_rows as $re) {
			foreach ($zones as $view => &$v) {
				if ($view == "any" || empty($v[$re["name"]])) {
					$v[$re["name"]][] = $re;
				}
			}
			unset($v);
		}

		return $zones;
	}
	/**
	 * 取得域名哈稀目录
	 * Enter description here ...
	 * @param unknown_type $domain
	 */
	private function getHashDir($domain)
	{
		$domain_md5 = strtolower(md5($domain));
		$hash_dir = substr($domain_md5, 0, 2);
		return $hash_dir . "/" . strtolower($domain);
	}
	/**
	 * 域名白名单：域名会经 getHashDir() 拼进 zone 路径并参与 mkdir/unlink。
	 *
	 * DomainAPI 已做同样校验，但管理端重建、定时任务等调用方可能直接进入
	 * 本类；路径拼接前必须在最底层再校验一次，否则 `../` 可在 zone 目录
	 * 之外建目录，或让 domainDel 的 unlink 删掉任意文件。
	 *
	 * @param mixed $domain
	 * @return string|false 规范化后的域名，非法时返回 false
	 */
	private function validDomain($domain)
	{
		if (!is_string($domain)) {
			return false;
		}

		$domain = trim($domain);

		if ($domain === '' || strlen($domain) > 253) {
			return false;
		}

		if (preg_match('/[\s\x00-\x1F\x7F"\'\\\\\/;]/', $domain)) {
			return false;
		}

		// 拒绝 `..` 段：即使没有斜杠，也不允许它进入路径字符串。
		if (strpos($domain, '..') !== false) {
			return false;
		}

		return $domain;
	}

	/**
	 * 获取发布排他锁（flock）。
	 *
	 * 锁文件统一放在 domain_config_dir/.publish_locks/ 下（以 md5 命名）：
	 * 不随域名 zone 目录清理而消失，避免持锁期间删除锁文件造成两把锁
	 * 指向不同 inode。目录不可建/无法加锁时返回 false，调用方按无锁
	 * 降级继续，不让锁基础设施异常阻断 DNS 发布本身。
	 *
	 * @param string $name 锁标识（如 record.conf / zone:<domain>）
	 * @return resource|false
	 */
	private function acquirePublishLock($name)
	{
		/* 路径必须带尾斜杠：domain_config_dir 默认 /vhs/bind/etc/ 但可被
		 * 测试改写为无尾斜杠的目录，拼成 .../etc.publish_locks 会与预期
		 * 锁目录不一致（并发保存时拿到不同路径的两把锁，等于无锁）。 */
		$dir = rtrim($this->domain_config_dir, '/') . '/.publish_locks';

		if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
			return false;
		}

		$fp = @fopen($dir . '/' . md5(strval($name)) . '.lock', 'c');

		if ($fp === false) {
			return false;
		}

		if (!@flock($fp, LOCK_EX)) {
			@fclose($fp);
			return false;
		}

		return $fp;
	}

	private function releasePublishLock($fp)
	{
		if (is_resource($fp)) {
			@flock($fp, LOCK_UN);
			@fclose($fp);
		}
	}

	/**
	 * 删除域名 zone 目录（真实 zone 文件位于 zonedir/<hash>/<domain>/<view>）。
	 *
	 * 不跟随软链与子目录：只 unlink 目录内的直接文件/软链本身，最后尝试
	 * rmdir。返回 false 仅表示有残留未清理，不影响已完成的 named.conf
	 * 删除结果（由调用方记录，不据此回滚数据库）。
	 *
	 * @param string $domain 已通过 validDomain() 的域名
	 * @return bool
	 */
	private function removeZoneDir($domain)
	{
		$dir = $this->zonedir . $this->getHashDir($domain);

		if (!file_exists($dir) && !is_link($dir)) {
			return true;
		}

		if (is_link($dir) || !is_dir($dir)) {
			return @unlink($dir);
		}

		$ok = true;
		$dh = @opendir($dir);

		if ($dh === false) {
			return false;
		}

		while (($file = readdir($dh)) !== false) {
			if ($file === '.' || $file === '..') {
				continue;
			}

			$path = $dir . '/' . $file;

			if (is_link($path) || is_file($path)) {
				if (!@unlink($path)) {
					$ok = false;
				}
			}
			else {
				// 异常子目录保留不递归，避免被目录结构诱导越界清理
				$ok = false;
			}
		}

		closedir($dh);

		if ($ok && !@rmdir($dir)) {
			$ok = false;
		}

		return $ok;
	}

	public function domainAdd($domain)
	{
		$domain = $this->validDomain($domain);

		if ($domain === false) {
			$this->setErrorMsg("域名格式非法");
			return false;
		}

		$domain_dir = $this->domain_config_dir . $this->getHashDir($domain);
		if (!file_exists($domain_dir)) {
			if (!@mkdir($domain_dir, 0700, true) && !is_dir($domain_dir)) {
				$this->setErrorMsg("无法创建域名配置目录:" . $domain_dir);
				return false;
			}
		}
		// zone 文件写入失败时仍继续写配置会返回成功，域名已入库但解析记录缺失。
		if (!$this->writeZoneFile($domain, false)) {
			return false;
		}
		return $this->writeDomainConfig();
	}
	/**
	 * 删除哈唏目录下的域名解析文件，通知重写named.conf
	 * @param unknown_type $domain
	 */
	public function domainDel($domain)
	{
		$domain = $this->validDomain($domain);

		if ($domain === false) {
			$this->setErrorMsg("域名格式非法");
			return false;
		}

		/* 先重写 named.conf（域已从库删除，新配置不再引用该 zone）再清理 zone：
		 * 原顺序先 unlink 后写配置，配置写入失败时 named.conf 仍引用刚被删掉的
		 * zone，BIND reload 直接失败；反过来失败时旧 zone 仍在、旧配置仍可用。 */
		if (!$this->writeDomainConfig()) {
			return false;
		}

		/* 真实 zone 文件位于 zonedir/<hash>/<domain>/<view>（每条线路一个文件）。
		 * 原实现按 domain_config_dir/<hash>/<domain>/<domain> 删除，路径与文件名
		 * 都不存在，域名删除后 zone 文件长期残留。清理失败只记录不回滚配置：
		 * 数据库与 named.conf 已完成删除，反向回滚反而会让缺文件的 zone 重新
		 * 被引用。 */
		if (!$this->removeZoneDir($domain)) {
			error_log('NextPanel: 清理域名 zone 目录不完整 ' . $this->zonedir . $this->getHashDir($domain));
		}

		// 兼容清理旧版本 domainAdd 在 domain_config_dir 下创建的空占位目录
		$legacy_dir = $this->domain_config_dir . $this->getHashDir($domain);

		if (is_dir($legacy_dir) && !is_link($legacy_dir)) {
			@rmdir($legacy_dir);
		}

		return true;
	}
	public function rndcReload($zone = null, $view = null)
	{
		exec($this->withTimeout("/vhs/bind/sbin/rndc reload", 15), $out, $status);
		if ($status != 0 && $status != 0 - 1) {
			$this->setErrorMsg("重新加载失败 状态 " . $status . " line " . 535);
			return false;
		}
		return true;
	}
	/**
	 * 取得域名哈唏的文件名，
	 * @param unknown_type $domain
	 */
	private function getDoaminFile($domain)
	{
		return $this->getHashDir($domain);
	}
	private function displayMsg($msg)
	{
		if (is_array($msg)) {
			print_r($msg);
			return NULL;
		}
		echo "msg=" . $msg . "\r\n";
	}
	private function getBindSkey()
	{
		$cmd = "/vhs/bind/sbin/rndc-confgen -r /dev/urandom|grep 'secret'";
		$out = $this->runCmd($cmd);
		if ($out === false) {
			$this->setErrorMsg("rndc-confgen cmd is exec failed line " . 562);
			return false;
		}
		if (count($out) === 0) {
			$this->setErrorMsg("getBindSkey cmd out is empty line " . 566);
			return false;
		}
		foreach ($out as $o) {
			if (stripos($o, "secret") !== false) {
				return $o;
			}
		}
		return false;
	}
	private function getDnsKey()
	{
		/* 临时目录必须是随机名 + 0700：旧实现把 -K 指到 /tmp，dnssec-keygen
		 * 生成的 .key/.private（含 TSIG 密钥材料）落在全局可写目录，同机用户可
		 * 窥探或预置同名文件/软链干扰生成。改为私有随机目录，读完即清理。 */
		$dir = '';
		for ($i = 0; $i < 3; $i++) {
			try {
				$suffix = function_exists('random_bytes')
					? bin2hex(random_bytes(8))
					: str_replace('.', '', uniqid('', true));
			}
			catch (Exception $e) {
				$suffix = str_replace('.', '', uniqid('', true));
			}
			$cand = rtrim(sys_get_temp_dir(), '/\\') . '/ep-dnskey-' . $suffix;
			if (@mkdir($cand, 0700)) {
				$dir = $cand;
				break;
			}
		}
		if ($dir === '') {
			$this->setErrorMsg("无法创建 DNS 密钥临时目录");
			return false;
		}
		@chmod($dir, 0700);
		$cmd = "/vhs/bind/sbin/dnssec-keygen -r /dev/urandom -K " . escapeshellarg($dir)
			. " -a hmac-md5 -b 256 -n HOST " . escapeshellarg($this->key_host);
		$out = $this->runCmd($cmd);
		$value = false;
		$reported = false;
		if ($out === false || count($out) === 0) {
			$this->setErrorMsg("rndc-confgen cmd is exec failed line " . 583);
			$reported = true;
		}
		else {
			foreach ($out as $o) {
				$o = trim(strval($o));
				if (substr($o, 0, 1) != "K" || !preg_match('/^K[A-Za-z0-9+._-]{1,120}$/', $o)) {
					continue;
				}
				$file_text = @file_get_contents($dir . '/' . $o . ".key");
				if ($file_text === false) {
					$this->setErrorMsg("file_get_contents file is failed line " . 590);
					$reported = true;
					break;
				}
				$file_arr = explode(" ", $file_text);
				if (!isset($file_arr[6]) || trim($file_arr[6]) === '') {
					$this->setErrorMsg("DNS 密钥内容格式异常");
					$reported = true;
					break;
				}
				$value = trim($file_arr[6]);
				break;
			}
			if ($value === false && !$reported) {
				$this->setErrorMsg("dnssec-keygen 未生成有效密钥");
			}
		}
		@chmod($dir, 0700);
		$leftovers = @glob($dir . '/*');
		if (is_array($leftovers)) {
			foreach ($leftovers as $left) {
				@unlink($left);
			}
		}
		@rmdir($dir);
		return $value;
	}
	private function runCmd($cmd)
	{
		exec($this->withTimeout($cmd, 30), $out, $status);
		if ($status != 0 && $status != 0 - 1) {
			$this->setErrorMsg("runcmd failed status=" . $status . " line " . 605);
			return false;
		}
		return $out;
	}

	/**
	 * BIND 外部命令统一 OS 级超时：rndc/named-check 系列/dig 卡死时不永久占死
	 * 后台请求或 cron；可用 EP_BIND_TIMEOUT 覆盖默认值。
	 */
	private function withTimeout($cmd, $seconds = 30)
	{
		if (function_exists('ep_cmd_timeout')) {
			return ep_cmd_timeout($cmd, $seconds, 'EP_BIND_TIMEOUT');
		}

		return $cmd;
	}
	private function generateRndcConf($key)
	{
		if (!is_dir($this->domain_config_dir) && !@mkdir($this->domain_config_dir, 0700, true) && !is_dir($this->domain_config_dir)) {
			$this->setErrorMsg("打开文件失败:" . $this->domain_config_dir . "/" . $this->rndc_config . " line " . 626);
			return false;
		}
		$str = "key \"rndc-key\" {\r\n\t\t\t\talgorithm hmac-sha256;\r\n        \t\t" . $key . "\r\n\t\t\t\t};\r\n        \t\toptions {\r\n        \t\t\tdefault-key \"rndc-key\";\r\n        \t\t\tdefault-server 127.0.0.1;\r\n        \t\t\tdefault-port 953;\r\n\t\t\t\t};";
		$file = rtrim($this->domain_config_dir, "/\\") . "/" . $this->rndc_config;
		/* 含 TSIG 密钥：写同目录唯一临时文件并收紧到 0600 后原子替换，
		 * 短写/中断不再留下半截 rndc.conf 导致 rndc 控制通道失联。 */
		$tmp = $file . '.tmp.' . getmypid() . '.';
		$tmp .= (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
		$tmp .= '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
		if (is_link($tmp)) {
			$this->setErrorMsg('临时 rndc 配置为符号链接，已拒绝写入');
			return false;
		}
		/* 独占创建（xb）+ 创建即 0600（umask 0077）：TSIG 密钥不出现可读窗口。 */
		$old_umask = @umask(0077);
		$fp = @fopen($tmp, 'xb');
		@umask($old_umask);
		if (!$fp) {
			$this->setErrorMsg("打开文件失败:" . $file . " line " . 626);
			return false;
		}
		$len = strlen($str);
		$written = 0;
		while ($written < $len) {
			$n = @fwrite($fp, substr($str, $written));
			if ($n === false || $n === 0) {
				break;
			}
			$written += $n;
		}
		$flushed = @fflush($fp);
		$closed = @fclose($fp);
		if ($written !== $len || !$flushed || !$closed) {
			@unlink($tmp);
			$this->setErrorMsg("写入 rndc 配置不完整:" . $file . " line " . 626);
			return false;
		}
		@chmod($tmp, 0600);
		if (!@rename($tmp, $file)) {
			@unlink($tmp);
			$this->setErrorMsg("替换 rndc 配置失败:" . $file);
			return false;
		}
		return true;
	}
	/**
	 * 用于
	 * Enter description here ...
	 * @param unknown_type $key
	 */
	/**
	 * 读取现有 rndc.conf 的 TSIG 算法；文件缺失时新配置默认 hmac-sha256，
	 * 文件存在但无法识别时保守沿用 hmac-md5，避免与既有 rndc 客户端失联。
	 */
	private function rndcAlgorithm()
	{
		$path = rtrim($this->domain_config_dir, '/\\') . '/' . $this->rndc_config;
		if (!is_file($path) || !is_readable($path)) {
			return 'hmac-sha256';
		}
		$content = @file_get_contents($path);
		if (!is_string($content) || $content === '') {
			return 'hmac-md5';
		}
		if (preg_match('/algorithm\s+(hmac-(?:md5|sha1|sha224|sha256|sha384|sha512))\s*;/i', $content, $m)) {
			return strtolower($m[1]);
		}
		return 'hmac-md5';
	}
	/**
	 * 按 DNS 安全预设渲染 named.conf 内容。
	 *
	 * strict/balanced 加固：关闭递归与任意 AXFR、隐藏版本、最小响应、
	 * 压缩 ANY 响应并限制 UDP 报文大小（缓解 DNS 反射/放大）；
	 * strict 额外限制缓存 TTL 并启用 BIND RRL 响应限速。
	 * off/'' 保持历史基线（allow-transfer 127.0.0.1）。
	 */
	public function renderNamedConf($key, $mode = '')
	{
		$mode = strtolower(trim(is_scalar($mode) ? strval($mode) : ''));

		if (!in_array($mode, array('strict', 'balanced', 'off'), true)) {
			$mode = '';
		}

		$string = "options {\n";
		$string .= "\t\tdirectory \"" . $this->zonedir . "\";\n";
		$string .= " \t    notify  yes;\n";
		$string .= "\t\trecursion no;\n";

		if ($mode === 'strict' || $mode === 'balanced') {
			$string .= "\t\tallow-query { any; };\n";
			/* 纯权威服务器不需要查询缓存：关闭 allow-query-cache 并禁止把
			 * 缓存/权威附加段带入响应，降低缓存污染与附加段放大风险。 */
			$string .= "\t\tallow-query-cache { none; };\n";
			$string .= "\t\tallow-recursion { none; };\n";
			$string .= "\t\tallow-transfer { none; };\n";
			$string .= "\t\tallow-update { none; };\n";
			$string .= "\t\tallow-new-zones no;\n";
			$string .= "\t\tallow-notify { none; };\n";
			$string .= "\t\tauth-nxdomain no;\n";
			$string .= "\t\tdnssec-validation no;\n";
			$string .= "\t\tempty-zones-enable yes;\n";
			$string .= "\t\tversion none;\n";
			$string .= "\t\tserver-id none;\n";
			$string .= "\t\tminimal-responses yes;\n";
			$string .= "\t\tadditional-from-auth no;\n";
			$string .= "\t\tadditional-from-cache no;\n";
			$string .= "\t\tminimal-any yes;\n";
			$string .= "\t\tmax-udp-size 1232;\n";
			$string .= "\t\tedns-udp-size 1232;\n";

			if ($mode === 'strict') {
				$string .= "\t\tmax-cache-ttl 3600;\n";
				$string .= "\t\tmax-ncache-ttl 3600;\n";
				$string .= "\t\trate-limit {\n";
				$string .= "\t\t\tresponses-per-second 5;\n";
				$string .= "\t\t\tnxdomains-per-second 5;\n";
				$string .= "\t\t\terrors-per-second 5;\n";
				$string .= "\t\t\treferrals-per-second 5;\n";
				$string .= "\t\t\tslip 2;\n";
				$string .= "\t\t};\n";
			}
		}
		else {
			$string .= "\t\tallow-transfer  { 127.0.0.1; };\n";
		}

		$string .= "};\n";
		$string .= "key \"rndc-key\" {\n";
		$string .= "\t\talgorithm " . $this->rndcAlgorithm() . ";\n";
		$string .= "\t\t" . $key . "\n";
		$string .= "};\n";
		$string .= "controls {\n";
		$string .= "\t\tinet 127.0.0.1 port 953\n";
		$string .= "   \t\tallow { 127.0.0.1; } keys { \"rndc-key\"; };\n";
		$string .= "};\n";
		$string .= "include \"/vhs/bind/etc/ip.conf\";\n";
		$string .= "include \"" . $this->domain_config_dir . $this->include_file . "\";\n";
		return $string;
	}

	private function currentPresetMode()
	{
		if (!function_exists('daocall')) {
			return '';
		}

		$mode = daocall('setting', 'get', array('dns_preset_mode'));
		$mode = strtolower(trim(is_scalar($mode) ? strval($mode) : ''));

		return in_array($mode, array('strict', 'balanced', 'off'), true) ? $mode : '';
	}

	/**
	 * 在线应用 DNS 安全预设：保留现有 rndc key，原子替换 named.conf，
	 * 经 named-checkconf 校验后执行 rndc reconfig；BIND 未安装/未初始化时
	 * 返回 skipped（设置仍由调用方保存，待初始化生成时自动使用）。
	 */
	public function applySecurityPreset($mode = 'strict')
	{
		$mode = strtolower(trim(is_scalar($mode) ? strval($mode) : ''));

		if (!in_array($mode, array('strict', 'balanced', 'off'), true)) {
			return array('ok' => false, 'changed' => false, 'skipped' => false, 'errors' => array('未知 DNS 预设模式'));
		}

		if (!is_file($this->bind_dir . 'sbin/named')) {
			return array(
				'ok' => true, 'changed' => false, 'skipped' => true, 'mode' => $mode,
				'message' => '未安装 BIND，预设策略已保存，安装/初始化时生效',
				'errors' => array(),
			);
		}

		$name_file = $this->domain_config_dir . '/' . $this->named_config;

		if (!is_file($name_file)) {
			return array(
				'ok' => true, 'changed' => false, 'skipped' => true, 'mode' => $mode,
				'message' => 'BIND 尚未初始化，预设策略将在初始化时生效',
				'errors' => array(),
			);
		}

		$old = @file_get_contents($name_file);

		if ($old === false) {
			return array('ok' => false, 'changed' => false, 'skipped' => false, 'mode' => $mode, 'errors' => array('无法读取 named.conf'));
		}

		if (!preg_match('/^[ \t]*(secret\s+"[A-Za-z0-9+\/=]+";?)[ \t]*$/mi', $old, $m)) {
			return array('ok' => false, 'changed' => false, 'skipped' => false, 'mode' => $mode, 'errors' => array('named.conf 缺少 rndc secret，拒绝覆盖'));
		}

		$new = $this->renderNamedConf(trim($m[1]), $mode);

		if ($new === $old) {
			return array(
				'ok' => true, 'changed' => false, 'skipped' => false, 'mode' => $mode,
				'message' => 'DNS 安全预设已生效，无需重复写入',
				'errors' => array(),
			);
		}

		if (!file_exists($this->domain_config_dir)) {
			@mkdir($this->domain_config_dir, 0700, true);
		}

		/* named.conf 由 BIND 以 root 读取，tempnam() 只保证目录内唯一文件，
		 * 不拒绝预置软链/硬链，也不独占创建。改为随机名 + 拒绝软链 + 'xb'
		 * 独占创建 + 分块写满，写入/校验失败保留旧配置。 */
		$rand = function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999);
		$tmp = $this->domain_config_dir . '/.namedconf-' . getmypid() . '-' . $rand;

		if (is_link($tmp)) {
			return array('ok' => false, 'changed' => false, 'skipped' => false, 'mode' => $mode, 'errors' => array('named.conf 临时文件为符号链接，已拒绝写入'));
		}

		$fp = @fopen($tmp, 'xb');

		if ($fp === false) {
			return array('ok' => false, 'changed' => false, 'skipped' => false, 'mode' => $mode, 'errors' => array('无法创建 named.conf 临时文件'));
		}

		$len = strlen($new);
		$off = 0;

		while ($off < $len) {
			$n = @fwrite($fp, substr($new, $off, 8192));

			if ($n === false || $n === 0) {
				break;
			}

			$off += $n;
		}

		$flushed = @fflush($fp);
		$closed = @fclose($fp);

		if ($off !== $len || !$flushed || !$closed) {
			@unlink($tmp);
			return array('ok' => false, 'changed' => false, 'skipped' => false, 'mode' => $mode, 'errors' => array('写入 named.conf 临时文件不完整'));
		}

		@chmod($tmp, 0644);

		if (!$this->checkConf($tmp)) {
			$msg = isset($GLOBALS['bind_error_msg']) && $GLOBALS['bind_error_msg'] ? $GLOBALS['bind_error_msg'] : 'named-checkconf 校验失败';
			@unlink($tmp);
			return array('ok' => false, 'changed' => false, 'skipped' => false, 'mode' => $mode, 'errors' => array($msg));
		}

		if (!@rename($tmp, $name_file)) {
			@unlink($tmp);
			return array('ok' => false, 'changed' => false, 'skipped' => false, 'mode' => $mode, 'errors' => array('替换 named.conf 失败'));
		}

		unset($GLOBALS['bind_error_msg']);
		$out = array();
		$status = 1;
		@exec($this->withTimeout($this->bind_dir . 'sbin/rndc reconfig 2>&1', 15), $out, $status);

		if ($status !== 0 && $status !== -1) {
			if (!$this->rndcReload()) {
				$msg = 'named.conf 已更新但重载失败：' . trim(implode(' ', array_slice($out, 0, 3)));
				return array('ok' => false, 'changed' => true, 'skipped' => false, 'mode' => $mode, 'errors' => array($msg));
			}
		}

		return array(
			'ok' => true, 'changed' => true, 'skipped' => false, 'mode' => $mode,
			'message' => $mode === 'off' ? '已恢复 DNS 基础配置' : 'DNS 安全预设已应用并重载 BIND',
			'errors' => array(),
		);
	}

	private function generateNamedConf($key)
	{
		if (!file_exists($this->domain_config_dir)) {
			mkdir($this->domain_config_dir, 448, true);
		}

		$string = $this->renderNamedConf($key, $this->currentPresetMode());
		$name_file = $this->domain_config_dir . "/" . $this->named_config;

		/* 原子写入：随机临时名 + 拒绝软链 + 独占创建 + 分块写满并语法校验
		 * （环境已具备 include 时）后 rename，避免半截 named.conf 让 named 重启直接失败。 */
		$rand = function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999);
		$tmp = $this->domain_config_dir . '/.namedconf-' . getmypid() . '-' . $rand;

		if (is_link($tmp)) {
			$this->setErrorMsg("named 配置临时文件为符号链接，已拒绝写入" . $name_file . " line " . 669);
			return false;
		}

		$fp = @fopen($tmp, 'xb');

		if ($fp === false) {
			$this->setErrorMsg("不能创建文件" . $name_file . " line " . 669);
			return false;
		}

		$len = strlen($string);
		$off = 0;

		while ($off < $len) {
			$n = @fwrite($fp, substr($string, $off, 8192));

			if ($n === false || $n === 0) {
				break;
			}

			$off += $n;
		}

		$flushed = @fflush($fp);
		$closed = @fclose($fp);

		if ($off !== $len || !$flushed || !$closed) {
			@unlink($tmp);
			$this->setErrorMsg("写入 named 配置不完整" . $name_file . " line " . 669);
			return false;
		}

		@chmod($tmp, 0644);
		$can_check = is_executable($this->bind_dir . 'sbin/named-checkconf')
			&& is_file('/vhs/bind/etc/ip.conf')
			&& is_file($this->domain_config_dir . $this->include_file);

		if ($can_check && !$this->checkConf($tmp)) {
			$msg = isset($GLOBALS['bind_error_msg']) && $GLOBALS['bind_error_msg'] ? $GLOBALS['bind_error_msg'] : 'named-checkconf 校验失败';
			@unlink($tmp);
			$this->setErrorMsg($msg);
			return false;
		}

		if (!@rename($tmp, $name_file)) {
			@unlink($tmp);
			$this->setErrorMsg("不能写入文件" . $name_file . " line " . 669);
			return false;
		}

		return true;
	}
}