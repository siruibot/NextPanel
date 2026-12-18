<?php
/**
 * CDN 辅节点接收端。
 *
 * 主节点通过 WhmCall('api/', 'sync') 推送三段 JSON：sync/del/url。
 * 本文件是该协议唯一落库 + 落盘入口，加固约束：
 *   - nodename / vhost 名 / 证书文件名全部白名单校验，阻断目录穿越；
 *   - 所有文件写入采用「同目录临时文件 + rename」原子替换，权限 0600；
 *   - base64 严格解码，解码失败/超大载荷拒绝单个条目而不污染事务；
 *   - 返回聚合结果，主节点与 cdn_ctl 可据此展示失败节点。
 */
class CdnSlaveAPI extends API
{
	private $acess_dir;
	/** 单次同步最多处理的虚拟主机数 */
	const MAX_ITEMS = 5000;
	/** 单个 xml/crt/key 解码后的最大字节数 */
	const MAX_FILE_BYTES = 8388608;
	/** 名称长度上限 */
	const MAX_NAME_LEN = 64;

	/**
	 * @param string $nodename 主节点标识
	 * @param array  $sync     待创建/更新的站点
	 * @param array  $del      待删除的站点名
	 * @param array  $url      待清理缓存的 URL
	 * @return array
	 */
	public function sync($nodename, $sync, $del, $url)
	{
		$this->acess_dir = $GLOBALS['safe_dir'] . '../cdn/';

		if (!is_dir($this->acess_dir) && !@mkdir($this->acess_dir, 0700, true)) {
			return $this->result(false, 0, 0, array('无法创建 CDN 目录: ' . $this->acess_dir));
		}

		if (!is_writable($this->acess_dir)) {
			return $this->result(false, 0, 0, array('CDN 目录不可写: ' . $this->acess_dir));
		}

		$nodename = $this->safe_name($nodename);

		if ($nodename === false) {
			return $this->result(false, 0, 0, array('非法的节点名称'));
		}

		$sync = is_array($sync) ? $sync : array();
		$del = is_array($del) ? $del : array();
		$url = is_array($url) ? $url : array();
		$errors = array();

		if (count($sync) + count($del) > self::MAX_ITEMS) {
			$sync = array_slice($sync, 0, self::MAX_ITEMS);
			$del = array();
			$errors[] = '单次同步超过上限 ' . self::MAX_ITEMS . '，仅处理前 ' . self::MAX_ITEMS . ' 个站点';
		}

		$del_count = 0;
		$sync_count = 0;
		$names = '';

		if (count($del) > 0 || count($sync) > 0) {
			try {
				/* begin 也放入 try：事务开启失败同样要归并到事务失败返回，
				 * 不再让 PDOException 冒泡成未捕获 500。 */
				if (daocall('vhost', 'begin') === false) {
					return $this->result(false, 0, 0, array('数据库事务开启失败'));
				}

				foreach ($del as $vh) {
					$name = $this->safe_name($vh);

					if ($name === false) {
						$errors[] = '忽略非法删除名';
						continue;
					}

					$vh_name = '@' . $nodename . '_' . $name;
					$names .= $vh_name . ',';
					daocall('vhostinfo', 'delAllInfo', array($vh_name));
					daocall('vhost', 'delVhost', array($vh_name));
					$this->unlink_cdn_files($nodename, $name);
					$del_count++;
				}

				foreach ($sync as $vh) {
					$ret = $this->sync_vhost($nodename, $vh, $names);

					if (!empty($ret['ok'])) {
						$sync_count++;
					}
					else {
						$errors[] = isset($ret['error']) ? $ret['error'] : '同步站点失败';
					}
				}

				if (daocall('vhost', 'commit') === false) {
					throw new Exception('提交事务失败');
				}
			}
			catch (Throwable $e) {
				try {
					daocall('vhost', 'rollback');
				}
				catch (Throwable $e2) {
				}
				return $this->result(false, 0, 0, array('数据库事务失败: ' . $e->getMessage()));
			}

			if ($names !== '' && !$this->noticeKangle($names)) {
				$errors[] = '引擎核心重载失败，配置可能延迟生效';
			}
		}

		$url_count = 0;

		if (count($url) > 0) {
			foreach ($url as $u) {
				if (!is_string($u) || trim($u) === '' || strlen($u) > 2048) {
					$errors[] = '忽略非法缓存清理 URL';
					continue;
				}

				$result = apicall('vhost', 'cleanCache', array(trim($u), null, false));

				if ($result === false) {
					$errors[] = '缓存清理失败: ' . trim($u);
				}
				else {
					$url_count++;
				}
			}
		}

		return $this->result(count($errors) === 0, $sync_count, $del_count, $errors, $url_count);
	}

	/**
	 * 同步单个站点。
	 * @return array('ok'=>bool,'error'=>string)
	 */
	private function sync_vhost($nodename, $vh, &$names)
	{
		if (!is_array($vh) || !isset($vh['v']) || !is_array($vh['v'])
			|| !isset($vh['v']['name'])) {
			return array('ok' => false, 'error' => '站点载荷不完整');
		}

		$v = $vh['v'];
		$name = $this->safe_name($v['name']);

		if ($name === false) {
			return array('ok' => false, 'error' => '非法站点名');
		}

		$vh_name = '@' . $nodename . '_' . $name;
		$infos = isset($vh['info']) && is_array($vh['info']) ? $vh['info'] : array();
		$certs = isset($vh['certs']) && is_array($vh['certs']) ? $vh['certs'] : array();
		$access = isset($vh['access']) ? $vh['access'] : null;
		$certificate = isset($vh['certificate']) ? $vh['certificate'] : null;
		$certificate_key = isset($vh['certificate_key']) ? $vh['certificate_key'] : null;
		$access_file = '';
		$certificate_file = '';
		$certificate_key_file = '';

		if ($access !== null && $access !== '') {
			$access_file = $this->get_access_file($nodename, $name);
			$data = $this->decode_payload($access);

			if ($data === false || !$this->write_file_atomic($access_file, $data)) {
				return array('ok' => false, 'error' => '写入 access 文件失败: ' . $access_file);
			}
		}

		if ($certificate !== null && $certificate !== '') {
			$certificate_file = $this->get_certificate_file($nodename, $name);
			$data = $this->decode_payload($certificate);

			if ($data === false || !$this->write_file_atomic($certificate_file, $data)) {
				return array('ok' => false, 'error' => '写入证书失败: ' . $certificate_file);
			}
		}

		if ($certificate_key !== null && $certificate_key !== '') {
			$certificate_key_file = $this->get_certificate_key_file($nodename, $name);
			$data = $this->decode_payload($certificate_key);

			if ($data === false || !$this->write_file_atomic($certificate_key_file, $data)) {
				return array('ok' => false, 'error' => '写入证书私钥失败: ' . $certificate_key_file);
			}
		}

		foreach ($certs as $filename => $filedata) {
			$filename = $this->extra_cert_name($filename);

			if ($filename === false) {
				return array('ok' => false, 'error' => '附加证书文件名非法');
			}

			$data = $this->decode_payload($filedata);

			if ($data === false || !$this->write_file_atomic($filename, $data)) {
				return array('ok' => false, 'error' => '写入附加证书失败: ' . $filename);
			}
		}

		$v['uid'] = 'cdn' . $nodename . '_' . (isset($v['uid']) ? $v['uid'] : '0');
		$arr = $v;
		$arr['name'] = $vh_name;
		$arr['log_file'] = '/nolog';
		$arr['web_quota'] = 0;
		$arr['db_quota'] = 0;
		$arr['cdn'] = 1;
		$arr['access'] = $access_file;
		$arr['db_name'] = null;
		$arr['ftp'] = 0;
		$arr['templete'] = 'html';
		$arr['subtemplete'] = null;
		$arr['product_id'] = 0;
		$arr['doc_root'] = 'cdn';
		$arr['certificate'] = $certificate_file;
		$arr['certificate_key'] = $certificate_key_file;

		/* 主节点下发的载荷经 json_decode 得到，ip/port 若被构造成数组，
		 * 拼 URL / 写库时会触发 Array to string conversion 甚至 TypeError。
		 * ip 只接受单行标量，含空白或路径分隔符时回退到连接来源地址。 */
		$ip = '';

		if (isset($arr['ip']) && is_scalar($arr['ip'])) {
			$ip = trim(strval($arr['ip']));
		}

		if ($ip === '' || preg_match('/[\x00-\x20\x7F\/\\\\]/', $ip)) {
			$ip = (isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']))
				? $_SERVER['REMOTE_ADDR'] : '';
		}

		if ($ip === '') {
			$ip = '127.0.0.1';
		}

		$arr['ip'] = $ip;
		$arr['port'] = intval(isset($arr['port']) ? $arr['port'] : 0);

		$names .= $vh_name . ',';
		daocall('vhost', 'insertVhost', array($arr));

		/* insertVhost 无论 REPLACE 是否成功都返回 uid，必须回查确认站点真的落库，
		 * 否则主节点收到“成功”但本站点实际不存在。 */
		if (!daocall('vhost', 'getVhost', array($vh_name))) {
			return array('ok' => false, 'error' => '写入站点失败: ' . $vh_name);
		}

		daocall('vhostinfo', 'delAllInfo', array($vh_name));

		foreach ($infos as $info) {
			if (!is_array($info) || !isset($info['name'], $info['type'])
				|| !is_scalar($info['name']) || !is_scalar($info['type'])) {
				continue;
			}

			$infovalue = isset($info['value']) && is_scalar($info['value']) ? strval($info['value']) : '';

			if (intval($info['type']) == 0
				&& is_string($infovalue)
				&& strncasecmp($infovalue, 'http://', 7) != 0
				&& strncasecmp($infovalue, 'https://', 8) != 0
				&& strncasecmp($infovalue, 'server://', 9) != 0) {
				$infovalue = 'http://' . $ip . ':0/';
			}

			$multi = isset($info['multi']) ? (bool) $info['multi'] : true;
			$id = isset($info['id']) ? intval($info['id']) : 1000;

			/* 写入失败时清掉本站点已写入的半套域名，避免返回失败但事务提交后
			 * 留下残缺站点信息。 */
			if (!daocall('vhostinfo', 'addInfo', array($vh_name, strval($info['name']), intval($info['type']), $infovalue, $multi, $id))) {
				daocall('vhostinfo', 'delAllInfo', array($vh_name));
				return array('ok' => false, 'error' => '写入站点域名失败: ' . $vh_name);
			}
		}

		if (!empty($arr['port'])) {
			if (!daocall('vhostinfo', 'addBind', array($vh_name, '', intval($arr['port'])))) {
				daocall('vhostinfo', 'delAllInfo', array($vh_name));
				return array('ok' => false, 'error' => '写入站点端口失败: ' . $vh_name);
			}
		}

		return array('ok' => true, 'error' => '');
	}

	/**
	 * 原子写入：同目录 tempnam(0600) → 写满 → rename 覆盖。
	 * 文件名必须是白名单内的单段文件名（xml/crt/key）。
	 */
	private function write_file_atomic($filename, $data)
	{
		$filename = basename(strval($filename));

		if (!$this->safe_filename($filename)) {
			return false;
		}

		if (!is_string($data) || strlen($data) > self::MAX_FILE_BYTES) {
			return false;
		}

		$target = $this->acess_dir . $filename;
		$tmp = @tempnam($this->acess_dir, '.cdn-');

		if ($tmp === false) {
			return false;
		}

		$fp = @fopen($tmp, 'wb');

		if ($fp === false) {
			@unlink($tmp);
			return false;
		}

		$len = strlen($data);
		$written = 0;

		while ($written < $len) {
			$n = @fwrite($fp, substr($data, $written));

			if ($n === false || $n === 0) {
				break;
			}

			$written += $n;
		}

		@fflush($fp);
		@fclose($fp);

		if ($written !== $len) {
			@unlink($tmp);
			return false;
		}

		@chmod($tmp, 0600);

		if (!@rename($tmp, $target)) {
			@unlink($tmp);
			return false;
		}

		return true;
	}

	private function decode_payload($value)
	{
		if (!is_string($value) || $value === '') {
			return false;
		}

		$data = base64_decode($value, true);

		if ($data === false || strlen($data) > self::MAX_FILE_BYTES) {
			return false;
		}

		return $data;
	}

	private function unlink_cdn_files($nodename, $name)
	{
		$files = array(
			$this->get_access_file($nodename, $name),
			$this->get_certificate_file($nodename, $name),
			$this->get_certificate_key_file($nodename, $name),
		);

		foreach ($files as $f) {
			$path = $this->acess_dir . $f;

			if (is_file($path)) {
				@unlink($path);
			}
		}
	}

	private function noticeKangle($vhs)
	{
		if ($vhs === '') {
			return true;
		}

		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'reload_vh');
		$whmCall->addParam('names', $vhs);

		if (!$whm->call($whmCall)) {
			return false;
		}

		return true;
	}

	private function result($success, $synced, $deleted, $errors, $purged = 0)
	{
		return array(
			'success' => $success,
			'synced' => $synced,
			'deleted' => $deleted,
			'purged' => $purged,
			'errors' => $errors,
		);
	}

	/**
	 * 站点名白名单：字母数字开头，仅 [A-Za-z0-9._-]，≤64。
	 * @return string|false
	 */
	private function safe_name($name)
	{
		$name = trim(is_scalar($name) ? strval($name) : '');

		if ($name === '' || strlen($name) > self::MAX_NAME_LEN) {
			return false;
		}

		if (strpos($name, '..') !== false || strpos($name, "\0") !== false) {
			return false;
		}

		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
			return false;
		}

		return $name;
	}

	/**
	 * 附加证书文件名：与站点无关的全局文件名（<域名>.crt/.key）
	 *
	 * 载荷里的 `certs` 是 server:// 绑定引用的证书（主节点按域名取名）。'@' 开头
	 * 属于 `@<节点>_<站点>` 的 access/cert/key 命名空间，允许写入就等于让对端
	 * 覆盖任意站点的接入配置或证书（流量劫持 / 串证书），因此直接拒绝。
	 */
	private function extra_cert_name($name)
	{
		$name = basename(str_replace('\\', '/', strval($name)));

		if ($name === '' || $name[0] === '@' || !$this->safe_filename($name)) {
			return false;
		}

		return $name;
	}

	/** CDN 目录内的文件名：单段 + 扩展名白名单 */
	private function safe_filename($filename)
	{
		// 下方扩展名白名单已限定单段文件名，'..' 本身无后缀不会通过；不再用 strpos
		// 子串匹配，否则 a..b.xml 等合法证书文件名会被误伤。
		if (strlen($filename) > 128
			|| strpos($filename, '/') !== false || strpos($filename, '\\') !== false
			|| strpos($filename, "\0") !== false) {
			return false;
		}

		return (bool) preg_match('/^[A-Za-z0-9@][A-Za-z0-9@._-]*\.(xml|crt|key)$/i', $filename);
	}

	private function get_access_file($nodename, $name)
	{
		return '@' . $nodename . '_' . $name . '.xml';
	}

	private function get_certificate_file($nodename, $name)
	{
		return '@' . $nodename . '_' . $name . '.crt';
	}

	private function get_certificate_key_file($nodename, $name)
	{
		return '@' . $nodename . '_' . $name . '.key';
	}
}

?>
