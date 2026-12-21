<?php
define('NOT_RELOAD', '201');
define('SUCCESS', '200');
define('RECORD_EMPTY', '404');
define('DATA_ERROR', '501');
define('RUN_ERROR', '500');
class DnsControl extends Control
{
	private $bind_dir = '/vhs/bind/';
	private $ip_file = '/vhs/bind/etc/ip.conf';

	public function sync_record()
	{
		$raw = base64_decode(ep_request_str('info', '', null, false), true);
		$info = is_string($raw) ? json_decode($raw, true) : null;
		$domains = is_array($info) && isset($info['domains']) && is_array($info['domains'])
			? $info['domains'] : null;

		// 原实现直接 base64_decode/访问 domains，数组参数或畸形 JSON 会在
		// PHP 8 触发 TypeError，非法域名列表也可能进入 named.conf 生成链路。
		if (!is_array($domains)) {
			whm_return(400);
		}

		/* 主节点地址是 named.conf 的 server 指令来源：缺失/非字符串时不能在
		 * writeDomainConfig 中归一为 null（会把从节点降级按主节点配置生成）。 */
		$remote = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
			? trim($_SERVER['REMOTE_ADDR']) : '';

		if ($remote === '') {
			whm_return(400);
		}

		if (!apicall('bind', 'writeDomainConfig', array($remote, $domains))) {
			whm_return(500);
		}

		whm_return(200);
	}

	public function test_dns()
	{
		$bind_dir = apicall('bind', 'getBindDir', array());
		// 缺少 t 或 t 为非数字时，'' - int 在 PHP 8 直接抛 TypeError 变成 500；
		// 统一转 int 后由下面的时间窗判断给出「时间相差过大」。
		$t = intval(ep_request_str('t'));
		$lt = time();

		if (300 < abs($t - $lt)) {
			$json['error'] = '服务器时间相差超过5分钟';
			whm_return(200, $json);
		}

		$json = null;

		if (file_exists($bind_dir)) {
			if (!apicall('bind', 'checkBind', array())) {
				$json['error'] = 'named没启动';
				whm_return(200, $json);
			}

			whm_return(200);
		}

		$json['error'] = 'bind没有安装';
		whm_return(200, $json);
	}

	public function domain_update()
	{
		$json['status'] = 400;
		$name = ep_request_str('name');

		if (!$name) {
			$json['msg'] = 'params(name) empty';
			exit(json_encode($json));
		}

		unset($_REQUEST['c']);
		unset($_REQUEST['a']);
		unset($_REQUEST['r']);
		unset($_REQUEST['s']);
		unset($_REQUEST['PHPSESSID']);
		unset($_REQUEST['name']);

		/* 只转发 domains 表白名单中的标量字段：原实现把整个 $_REQUEST 交给
		 * DAO，畸形数组参数/无关键会进入 SQL 构造链（非标量被 DAO 静默归一为
		 * 空串），可能把 passwd/salt 意外清空或触发告警。 */
		$allowed = array('passwd', 'salt', 'status', 'max_record', 'server');
		$update = array();

		foreach ($allowed as $field) {
			if (!isset($_REQUEST[$field])) {
				continue;
			}

			$val = $_REQUEST[$field];

			if (!is_scalar($val)) {
				$json['msg'] = 'params(' . $field . ') invalid';
				exit(json_encode($json));
			}

			$update[$field] = strval($val);
		}

		if (empty($update)) {
			$json['msg'] = 'nothing to update';
			exit(json_encode($json));
		}

		if (daocall('domains', 'domainUpdate', array($name, $update))) {
			$json['status'] = 200;
		}

		exit(json_encode($json));
	}

	/**
	 * name,server不能为空
	 * 其他可为空
	 * name ,server为空会返回错误信息，
	 * 200为成功,400为参数错误,500为程序创建错误
	 */
	public function domain_add()
	{
		$json['status'] = 400;
		$arr['name'] = ep_request_str('name');

		if (!$arr['name']) {
			$json['msg'] = 'name 域名不能为空';
			exit(json_encode($json));
		}

		$passwd = ep_request_str('passwd');
		$arr['passwd'] = $passwd !== '' ? $passwd : $this->get_salt(6);
		$max_record = ep_request_str('max_record');
		$domain_status = ep_request_str('status');
		$arr['max_record'] = !empty($max_record) ? intval($max_record) : 10;
		$arr['status'] = !empty($domain_status) ? intval($domain_status) : '0';
		$arr['server'] = ep_request_str('server');

		if (!$arr['server']) {
			$json['msg'] = 'server 解析服务器不能为空';
			exit(json_encode($json));
		}

		$salt = ep_request_str('salt');
		$arr['salt'] = $salt !== '' ? $salt : $this->get_salt();
		$result = apicall('domain', 'domainAdd', array($arr));

		if ($result) {
			$json['status'] = 200;
			exit(json_encode($json));
		}

		$json['status'] = 500;
		exit(json_encode($json));
	}

	private function get_salt($leng = 8)
	{
		$str = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
		$str_len = strlen($str);
		$salt = '';
		$i = 0;

		/* 本方法的输出会作为新域名的默认管理口令与 salt 下发，属于凭据。
		 * rand() 是可预测的进程级伪随机序列：srand() 固定种子即可完整复现，
		 * 攻击者可据此推测客户的默认 DNS 管理口令。改用 CSPRNG（random_int，
		 * PHP 7.0+ 内置），不保留 rand() 回退——凭据不允许降级为可预测实现。 */
		while ($i < $leng) {
			$salt .= $str[random_int(0, $str_len - 1)];
			++$i;
		}

		return $salt;
	}

	/**
	 * 400有返回信息，500没有返回信息
	 * 200为成功
	 */
	public function domain_del()
	{
		$name = ep_request_str('name');
		$json['status'] = 400;

		if (!$name) {
			$json['msg'] = 'name 域名不能为空';
			exit(json_encode($json));
		}

		$result = apicall('domain', 'domainDel', array($name));

		if ($result) {
			$json['status'] = 200;
			exit(json_encode($json));
		}

		$json['status'] = 500;
		exit(json_encode($json));
	}

	public function view_list()
	{
		$view = daocall('views', 'viewsList', array());

		if ($view) {
			$json['status'] = 200;
			$json['view'] = $view;
			exit(json_encode($json));
		}

		$json['status'] = 500;
		exit(json_encode($json));
	}

	/**
	 * 400有返回信息，500没有返回信息
	 * 200为成功
	 */
	public function record_get()
	{
		$json['status'] = 400;
		$arr = array();

		foreach (array('id', 'domain', 'name') as $field) {
			// 非法数组必须显式拒绝，不能在删除接口里忽略 domain 后退化成
			// 仅按 id 删除，否则畸形参数会扩大操作范围。
			if (isset($_REQUEST[$field]) && !is_scalar($_REQUEST[$field])) {
				exit(json_encode($json));
			}
		}

		$id = ep_request_str('id');
		$domain = ep_request_str('domain');
		$name = ep_request_str('name');

		if ($id !== '') {
			$arr['id'] = intval($id);
		}

		if ($domain !== '') {
			$arr['domain'] = $domain;
		}

		if ($name !== '') {
			$arr['name'] = $name;
		}

		if (!$arr) {
			exit(json_encode($json));
		}

		$result = daocall('records', 'recordGet', array($arr));

		if (!$result) {
			$json['status'] = 500;
			exit(json_encode($json));
		}

		$json['status'] = 200;
		$json['record'] = $result;
		exit(json_encode($json));
	}

	/**
	 *
	 * Enter description here ...
	 */
	public function record_del()
	{
		$json['status'] = 400;
		$arr = array();

		foreach (array('id', 'domain', 'name') as $field) {
			// 非法数组必须显式拒绝，不能在删除接口里忽略 domain 后退化成
			// 仅按 id 删除，否则畸形参数会扩大操作范围。
			if (isset($_REQUEST[$field]) && !is_scalar($_REQUEST[$field])) {
				exit(json_encode($json));
			}
		}

		$id = ep_request_str('id');
		$domain = ep_request_str('domain');
		$name = ep_request_str('name');

		if ($id !== '') {
			$arr['id'] = intval($id);
		}

		if ($domain !== '') {
			$arr['domain'] = $domain;
		}

		if ($name !== '') {
			$arr['name'] = $name;
		}

		if (!$arr) {
			exit(json_encode($json));
		}

		$result = apicall('record', 'recordDel', array($arr));

		if (!$result) {
			$json['status'] = 500;
			exit(json_encode($json));
		}

		$json['status'] = 200;
		exit(json_encode($json));
	}

	/**
	 * 400为参数或者其他错误
	 * 500为执行错误
	 * 200为成功
	 * Enter description here ...
	 */
	public function record_add()
	{
		$json['status'] = 400;
		$arr['domain'] = ep_request_str('domain');

		if (!$arr['domain']) {
			$json['msg'] = 'domain 域名不能为空';
			exit(json_encode($json));
		}

		$rec_name = ep_request_str('name');
		$rec_type = ep_request_str('type');
		$arr['name'] = $rec_name !== '' ? $rec_name : '@';
		$arr['type'] = $rec_type !== '' ? $rec_type : 'A';
		$arr['value'] = ep_request_str('value');

		if (!$arr['value']) {
			$json['msg'] = 'value 解析值不能为空';
			exit(json_encode($json));
		}

		$ttl = ep_request_str('ttl');
		$arr['ttl'] = !empty($ttl) ? intval($ttl) : 3600;
		$rec_view = ep_request_str('view');
		$arr['view'] = $rec_view !== '' ? $rec_view : 'any';

		$prio = ep_request_str('prio');

		if (!empty($prio)) {
			$arr['prio'] = intval($prio);
		}

		$attr['name'] = $arr['domain'];
		$fields = array('max_record');
		$max = daocall('domains', 'getDomain', array($attr, $fields));

		// 原实现把 getDomain 的 false 当成 max_record=0（不限条数）：域名不存在时
		// 配额校验被跳过，随后仍可写入解析记录。这里直接拒绝未知域名。
		if (!is_array($max)) {
			$json['msg'] = '域名不存在';
			exit(json_encode($json));
		}

		if (intval($max['max_record']) != 0) {
			$max_re = daocall('records', 'recordGetCount', array($arr['domain']));

			// 计数查询失败时不能当作 0 条：否则达到上限的域名仍可继续添加记录。
			if (!is_array($max_re)) {
				$json['status'] = 500;
				exit(json_encode($json));
			}

			if ($max['max_record'] <= $max_re['max_record']) {
				$json['msg'] = '已达到最多解析条数';
				exit(json_encode($json));
			}
		}

		$result = apicall('record', 'recordAdd', array($arr));

		if (!$result) {
			$json['status'] = 500;
			exit(json_encode($json));
		}

		$json['status'] = 200;
		exit(json_encode($json));
	}

	public function sync_init()
	{
		$info_b64 = base64_decode(ep_request_str('info', '', null, false));
		$info = is_string($info_b64) ? (array) json_decode($info_b64) : array();
		// views 缺失时原实现直接 count(null)（PHP 8 TypeError）且 $info['ip'] 未定义告警。
		// json_decode 未带 true 时元素是 stdClass：统一转成数组后再校验/写库，
		// 否则 is_array($view) 恒 false 会把合法同步数据全部误判为非法。
		$views = array();

		if (isset($info['views']) && is_array($info['views'])) {
			foreach ($info['views'] as $view) {
				if (is_object($view)) {
					$view = (array) $view;
				}

				$views[] = $view;
			}
		}

		if (0 < count($views)) {
			/* 先整体校验再写库：name/key 会进入 named.conf 与 zone 路径，
			 * 非法值落库后 bindInit 会永久失败；原实现还忽略了 viewsAdd
			 * 的返回值，写库失败也照常返回 200。 */
			foreach ($views as $view) {
				if (!is_array($view)) {
					whm_return(500);
				}

				$vname = isset($view['name']) && is_string($view['name']) ? $view['name'] : '';
				$vkey = isset($view['key']) && is_string($view['key']) ? $view['key'] : '';

				if (!ep_dns_view_name_valid($vname) || ($vkey !== '' && !ep_dns_view_key_valid($vkey))) {
					whm_return(500);
				}
			}

			/* 单事务批量写入：任一条失败整体回滚，避免只导入半套线路导致本机
			 * named.conf 与主节点不一致。 */
			if (!daocall('views', 'viewsAddMany', array($views))) {
				whm_return(500);
			}
		}

		// $info['ip'] 缺失时原实现会告警且跳过 IP 配置同步，这里显式判空。
		$ip = isset($info['ip']) && is_scalar($info['ip']) ? strval($info['ip']) : '';

		if ($ip !== '') {
			/* 唯一临时名（pid + 随机串）：并发 sync_init 不再共用固定 ip.conf.tmp
			 * 互相覆盖；首次写入同样先写临时文件、经 checkConf 校验后再 rename，
			 * 短写/语法错误配置不会直接落成线上 ip.conf。软件随机数不可预测，
			 * 拒绝预置软链 + 独占创建（'xb'）。 */
			$ip_tmp_file = $this->ip_file . '.tmp.' . getmypid();
			$ip_tmp_file .= '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
			if (is_link($ip_tmp_file)) {
				whm_return(500);
			}
			$fp = @fopen($ip_tmp_file, 'xb');

			if (!$fp) {
				whm_return(500);
			}

			// 磁盘满时 fwrite 返回已写字节数而非 false；原实现忽略返回值，
			// 残缺 IP 配置经 rename 上位后仍报同步成功，解析记录指向错误地址。
			$ipltmp_len = strlen($ip);
			$ipoff = 0;

			while ($ipoff < $ipltmp_len) {
				$n = @fwrite($fp, substr($ip, $ipoff, 8192));

				if ($n === false || $n === 0) {
					break;
				}

				$ipoff += $n;
			}

			$itext_flushed = @fflush($fp);
			$closed = @fclose($fp);

			if ($ipoff !== $ipltmp_len || !$itext_flushed || !$closed) {
				@unlink($ip_tmp_file);
				whm_return(500);
			}

			$check = apicall('bind', 'checkConf', array($ip_tmp_file));

			if ($check !== true) {
				@unlink($ip_tmp_file);
				whm_return(500);
			}

			// 不能先删旧配置再 rename：中途失败会留下「旧 IP 配置已消失、新配置
			// 未上位」的空窗，named 重载/重启直接失败。rename 覆盖是原子的，
			// 失败时原文件原样保留，解析仍可用。
			if (!@rename($ip_tmp_file, $this->ip_file)) {
				@unlink($ip_tmp_file);
				whm_return(500);
			}
		}

		if (apicall('bind', 'bindInit', array(false, false))) {
			whm_return(200);
		}

		whm_return(500);
	}
}

?>