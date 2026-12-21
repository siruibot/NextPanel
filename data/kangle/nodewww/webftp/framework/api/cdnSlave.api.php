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
	/**
	 * 事务内暂存的落盘操作（commit 成功后按序执行；回滚/失败则丢弃临时文件）。
	 * 每项：array('type'=>'rename','from'=>tmp,'to'=>target) 或
	 *       array('type'=>'unlink','path'=>file)。
	 */
	private $pending_ops = array();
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
		$this->pending_ops = array();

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

					if (daocall('vhostinfo', 'delAllInfo', array($vh_name)) === false) {
						throw new Exception('删除站点域名信息失败: ' . $vh_name);
					}

					if (daocall('vhost', 'delVhost', array($vh_name)) === false) {
						throw new Exception('删除站点失败: ' . $vh_name);
					}

					/* 文件删除延迟到事务提交成功后：commit 失败回滚时数据库里的
					 * 站点仍然存在，提前 unlink 会让 access/证书永久丢失。 */
					$this->unlink_cdn_files($nodename, $name);
					$names .= $vh_name . ',';
					$del_count++;
				}

				foreach ($sync as $vh) {
					$mark = count($this->pending_ops);
					$ret = $this->sync_vhost($nodename, $vh, $names);

					if (!empty($ret['ok'])) {
						$sync_count++;
					}
					else {
						/* 失败站点丢弃自己暂存的落盘操作，避免 commit 后把未入库
						 * 站点的 access/证书发布到 CDN 目录。 */
						$this->discardPendingOpsSince($mark);
						$errors[] = isset($ret['error']) ? $ret['error'] : '同步站点失败';
					}
				}

				if (daocall('vhost', 'commit') === false) {
					throw new Exception('提交事务失败');
				}
			}
			catch (Throwable $e) {
				$this->discardPendingOps();
				try {
					daocall('vhost', 'rollback');
				}
				catch (Throwable $e2) {
				}
				return $this->result(false, 0, 0, array('数据库事务失败: ' . $e->getMessage()));
			}

			/* 事务已提交，现在才落盘。单条 rename/unlink 失败不回滚已提交的
			 * 数据库（主节点重试幂等），但必须在结果里显式报错让主节点重试。 */
			foreach ($this->flushPendingOps() as $flush_error) {
				$errors[] = $flush_error;
			}

			if ($names !== '' && !$this->noticeKangle($names)) {
				$errors[] = '引擎核心重载失败，配置可能延迟生效';
			}
		}

		$url_count = 0;

		if (count($url) > 0) {
			/* 低负载：同步协议允许批量清缓存，但每个 URL 都会触发一次 WHM
			 * clean_cache 往返；单请求 URL 数不设上限时一个 32MiB 载荷即可
			 * 放大成数十万次串行调用。与站点同步同样按 MAX_ITEMS 截断。 */
			if (count($url) > self::MAX_ITEMS) {
				$url = array_slice($url, 0, self::MAX_ITEMS);
				$errors[] = '单次缓存清理超过上限 ' . self::MAX_ITEMS . '，仅处理前 ' . self::MAX_ITEMS . ' 个 URL';
			}

			foreach ($url as $u) {
				/* 控制字符会进入错误消息并随 WHM XML 响应回传：XML 1.0 不允许
				 * \x00-\x1F，一个坏 URL 就会让整份同步响应解析失败。与
				 * cleanCacheUrlAllowed() 同口径提前拒绝（空白含空格）。 */
				if (!is_string($u) || trim($u) === '' || strlen($u) > 2048
					|| preg_match('/[\x00-\x20\x7f]/', $u)) {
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

		/* 附加证书逐文件落盘（临时文件 + 延迟 rename）；限制单站点数量，避免
		 * 一个载荷塞入海量证书文件拖垮临时文件与落盘队列。 */
		if (count($certs) > 128) {
			return array('ok' => false, 'error' => '附加证书数量超过上限');
		}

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

		/* uid 会被拼进 kangle/系统用户名：非标量直接拼接触发 Array to string
		 * conversion，任意字符（空白/引号/斜杠）还会污染账号名；只保留安全字符。 */
		$uid = '';

		if (isset($v['uid']) && is_scalar($v['uid'])) {
			$uid = preg_replace('/[^A-Za-z0-9_.-]/', '', strval($v['uid']));
			$uid = substr($uid, 0, 64);
		}

		if ($uid === '') {
			$uid = '0';
		}

		$v['uid'] = 'cdn' . $nodename . '_' . $uid;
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

		daocall('vhost', 'insertVhost', array($arr));

		/* insertVhost 无论 REPLACE 是否成功都返回 uid，必须回查确认站点真的落库，
		 * 否则主节点收到“成功”但本站点实际不存在。 */
		if (!daocall('vhost', 'getVhost', array($vh_name))) {
			$this->cleanupFailedVhost($vh_name);
			return array('ok' => false, 'error' => '写入站点失败: ' . $vh_name);
		}

		/* 旧域名清理失败时不能继续追加：残留旧记录会与新站点信息混在一起，
		 * 主节点却收到同步成功。 */
		if (daocall('vhostinfo', 'delAllInfo', array($vh_name)) === false) {
			$this->cleanupFailedVhost($vh_name);
			return array('ok' => false, 'error' => '清理站点旧域名失败: ' . $vh_name);
		}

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

			/* 写入失败时清掉本站点已写入的半套域名/主行，避免返回失败但事务提交后
			 * 留下残缺站点信息。 */
			if (!daocall('vhostinfo', 'addInfo', array($vh_name, strval($info['name']), intval($info['type']), $infovalue, $multi, $id))) {
				$this->cleanupFailedVhost($vh_name);
				return array('ok' => false, 'error' => '写入站点域名失败: ' . $vh_name);
			}
		}

		if (!empty($arr['port'])) {
			if (!daocall('vhostinfo', 'addBind', array($vh_name, '', intval($arr['port'])))) {
				$this->cleanupFailedVhost($vh_name);
				return array('ok' => false, 'error' => '写入站点端口失败: ' . $vh_name);
			}
		}

		/* 只有完整落库的站点才进入 reload_vh 名单。 */
		$names .= $vh_name . ',';
		return array('ok' => true, 'error' => '');
	}

	/**
	 * 清理同步失败站点的半套数据（vhostinfo + vhost 主行）。
	 * 仅清理失败站点自身，不牵连同事务中其它已成功站点。
	 */
	private function cleanupFailedVhost($vh_name)
	{
		daocall('vhostinfo', 'delAllInfo', array($vh_name));
		daocall('vhost', 'delVhost', array($vh_name));
	}

	/**
	 * 准备原子写入：同目录 tempnam(0600) → 写满 → 暂存 rename（事务提交后
	 * 由 flushPendingOps() 覆盖目标）。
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
		/* 随机临时名 + 拒绝预置软链 + 'xb' 独占创建：acess_dir 是站点可写目录，
		 * 可预测的 tempnam 文件名可被同机低权进程预置符号链接，诱导 root 面板
		 * 把同步来的 access/证书内容写到任意路径；并发同步也不能共用临时文件。 */
		$rand = (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
		$tmp = $target . '.tmp.' . getmypid() . '.' . $rand;

		if (@is_link($tmp)) {
			return false;
		}

		$fp = @fopen($tmp, 'xb');

		if ($fp === false) {
			return false;
		}

		$len = strlen($data);
		$written = 0;

		while ($written < $len) {
			$n = @fwrite($fp, substr($data, $written, 8192));

			if ($n === false || $n === 0) {
				break;
			}

			$written += $n;
		}

		$flushed = @fflush($fp);
		$closed = @fclose($fp);

		if ($written !== $len || !$flushed || !$closed) {
			@unlink($tmp);
			return false;
		}

		@chmod($tmp, 0600);

		/* 只暂存 rename，等数据库事务提交成功后再执行（flushPendingOps）：
		 * 事务回滚时只丢弃临时文件，线上正在使用的 access/证书原样保留；失败
		 * 站点则通过 discardPendingOpsSince() 回收。 */
		$this->pending_ops[] = array('type' => 'rename', 'from' => $tmp, 'to' => $target);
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

		/* 删除同样延迟到事务提交成功后，防止回滚时数据库站点仍在而文件已被删。 */
		foreach ($files as $f) {
			$this->pending_ops[] = array('type' => 'unlink', 'path' => $this->acess_dir . $f);
		}
	}

	/** 丢弃全部暂存操作（事务回滚/提交失败）：只清理临时文件，不触碰目标文件。 */
	private function discardPendingOps()
	{
		$this->discardPendingOpsSince(0);
	}

	/** 丢弃从 $mark 起的暂存操作（单站点同步失败时回收该站点自己的临时文件）。 */
	private function discardPendingOpsSince($mark)
	{
		$mark = intval($mark);

		while (count($this->pending_ops) > $mark) {
			$op = array_pop($this->pending_ops);

			if (isset($op['type'], $op['from']) && $op['type'] === 'rename') {
				@unlink($op['from']);
			}
		}
	}

	/**
	 * 事务提交后按入队顺序真正落盘：rename 覆盖或 unlink。
	 * @return array 失败描述列表（非空 = 本次同步部分落盘失败，需主节点重试）
	 */
	private function flushPendingOps()
	{
		$errors = array();
		$ops = $this->pending_ops;
		$this->pending_ops = array();

		foreach ($ops as $op) {
			if (!isset($op['type'])) {
				continue;
			}

			if ($op['type'] === 'rename') {
				if (!isset($op['from'], $op['to']) || !@rename($op['from'], $op['to'])) {
					if (isset($op['from'])) {
						@unlink($op['from']);
					}

					$errors[] = '替换文件失败: ' . basename(isset($op['to']) ? strval($op['to']) : '');
				}
			}
			else if ($op['type'] === 'unlink') {
				$path = isset($op['path']) ? strval($op['path']) : '';

				if ($path !== '' && is_file($path) && !@unlink($path)) {
					$errors[] = '删除文件失败: ' . basename($path);
				}
			}
		}

		return $errors;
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

		$result = $whm->call($whmCall);

		/* 兼容测试桩直接返回 true；生产 WhmClient 返回 WhmResult|false|null，
		 * 原实现只做真值判断会把内核 status=500 的结果当成重载成功，主节点
		 * 因而误判节点已同步。 */
		if ($result === true) {
			return true;
		}

		return is_object($result) && method_exists($result, 'getCode') && $result->getCode() == 200;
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
