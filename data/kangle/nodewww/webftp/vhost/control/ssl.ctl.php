<?php
needRole('vhost');
class SslControl extends Control
{
	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	public function sslForm()
	{
		$vhost = getRole('vhost');
		/* getVhost 查询失败返回 false，下标访问会告警并误报「账号不支持 SSL」。 */
		$user = ep_vhost_user($vhost);

		if (empty($user)) {
			exit("<script language='javascript'>alert('站点信息读取失败，请刷新后重试');history.go(-1);</script>");
		}

		if (!isset($user['port']) || strpos(strval($user['port']), 's') === false) {
			exit("<script language='javascript'>alert('您的账号不支持设置SSL证书');history.go(-1);</script>");
		}
		change_to_user($user['uid'], $user['gid']);

		// ssl.html 的证书/私钥 textarea 无条件输出；站点尚未设置时上面不会赋值，
		// 未定义会触发空属性告警（并让 textarea 显示 null）。
		$this->_tpl->assign('certificate', '');
		$this->_tpl->assign('certificate_key', '');

		$user += array('certificate' => '', 'certificate_key' => '', 'http2' => 0);
		/* 证书/私钥文件名同样参与 doc_root 拼接：历史脏数据若带 `../`，即使已
		 * 降到站点用户也会越界读取/删除站点目录外文件；非法名直接按未设置处理。 */
		if (!empty($user['certificate']) && !ep_cert_filename_valid($user['certificate'])) {
			$user['certificate'] = '';
		}

		if (!empty($user['certificate_key']) && !ep_cert_filename_valid($user['certificate_key'])) {
			$user['certificate_key'] = '';
		}

		if ($user['certificate']) {
			$file = $user['doc_root'] . '/' . $user['certificate'];

			if (is_link($file)) {
				unlink($file);
			}
			else {
				$fp = @fopen($file, 'rb');

				if ($fp) {
					$certificate = fread($fp, 1024000);
					fclose($fp);
					$this->_tpl->assign('certificate', $certificate);
				}
			}
		}

		if ($user['certificate_key']) {
			$keyfile = $user['doc_root'] . '/' . $user['certificate_key'];

			if (is_link($keyfile)) {
				unlink($keyfile);
			}
			else {
				$fp = @fopen($keyfile, 'rb');

				if ($fp) {
					$certificate_key = fread($fp, 1024000);
					fclose($fp);
					$this->_tpl->assign('certificate_key', $certificate_key);
				}
			}
		}

		// 查询 SSL 链状态与后续访问链维护均需等待远端 WHM，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$ssl = apicall('vhost', 'check_ssl', array($vhost));
		$this->_tpl->assign('ssl', $ssl);
		// ssl.html 在条件里直接比较 $ssl_rewrite / $http2；未开启 SSL 时
		// 两者不会被赋值，补 0 与原「未开启」分支一致。
		$this->_tpl->assign('ssl_rewrite', 0);
		$this->_tpl->assign('http2', 0);
		if($ssl){
			$this->_tpl->assign('http2', $user['http2']);
		}

		$find_result = $this->access->findChain('BEGIN', '!ssl_rewrite');
		if ($find_result) {
			// check_ssl 在 kangle 不可达时返回 null：既不能当作“已关闭 SSL”
			// 删除跳转链，也不能当作“已开启”显示跳转状态，保持原状最安全。
			if ($ssl !== null && $ssl == 0) {
				$this->access->delChainByName('BEGIN', '!ssl_rewrite');
			}
			else if ($ssl) {
				$this->_tpl->assign('ssl_rewrite', 1);
			}
		}

		change_to_super();
		return $this->_tpl->fetch('ssl.html');
	}

	public function ssl()
	{
		$this->require_post();
		// 证书写入与引擎核心重载（noticeChange）可能等待远端/磁盘，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$certificate = ep_request_str('certificate', '', null, false);
		$certificate_key = ep_request_str('certificate_key', '', null, false);
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);

		/* 站点已被删除或数据库异常时 ep_vhost_user() 返回空数组：后续直接取
		 * uid/gid 传进 posix_seteuid() 在 PHP 8 会抛 TypeError，且提示不明确。 */
		if (empty($user)) {
			exit("<script language='javascript'>alert('站点信息读取失败，请刷新后重试');history.go(-1);</script>");
		}

		if (!empty($certificate) && !empty($certificate_key)){
			$check = $this->check_cert($certificate, $certificate_key);
			if($check !== true){
				exit("<script language='javascript'>alert('{$check}');history.go(-1);</script>");
			}
		}

		// 证书与私钥必须同时填写或同时留空，否则会写入半套文件却仍提示成功。
		if (empty($certificate) !== empty($certificate_key)) {
			exit("<script language='javascript'>alert('证书与私钥需要同时填写或同时留空');history.go(-1);</script>");
		}

		if (empty($certificate) && empty($certificate_key) && ($user['certificate'] || $user['certificate_key'])){
			$arr = array('certificate' => null, 'certificate_key' => null);
			// 清空证书必须先确认配置已解绑：写库失败仍删除站点文件时，vhost 会
			// 继续指向已不存在的 .crt/.key，443 端口直接握手失败且无法回滚。
			if (!daocall('vhost', 'updateVhost', array($vhost, $arr))) {
				exit("<script language='javascript'>alert('更新虚拟主机证书配置失败（数据库写入异常），证书未改动');history.go(-1);</script>");
			}
		}
		// 仅在上传新证书时绑定默认文件名；两者都留空表示清空证书，不能反过来
		// 把 ssl.crt / ssl.key 绑到一个不存在的文件上（443 会直接握手失败）。
		elseif ((!empty($certificate) || !empty($certificate_key)) && (!$user['certificate'] || !$user['certificate_key'])) {
			$user['certificate'] = 'ssl.crt';
			$user['certificate_key'] = 'ssl.key';
			$arr = array('certificate' => $user['certificate'], 'certificate_key' => $user['certificate_key']);
			if (!daocall('vhost', 'updateVhost', array($vhost, $arr))) {
				exit("<script language='javascript'>alert('更新虚拟主机证书配置失败（数据库写入异常），证书未改动');history.go(-1);</script>");
			}
		}

		// 证书/私钥文件名会拼进 doc_root 并参与 unlink/rename；vhost 表脏数据
		// 或未来调用方写入 `../` 时，会以站点身份删改站点目录之外的文件。
		if ((!empty($user['certificate']) && !ep_cert_filename_valid($user['certificate']))
			|| (!empty($user['certificate_key']) && !ep_cert_filename_valid($user['certificate_key']))) {
			exit("<script language='javascript'>alert('证书文件名非法，已拒绝操作');history.go(-1);</script>");
		}

		change_to_user($user['uid'], $user['gid']);
		$crt_file = !empty($user['certificate']) ? $user['doc_root'] . '/' . $user['certificate'] : '';
		$key_file = !empty($user['certificate_key']) ? $user['doc_root'] . '/' . $user['certificate_key'] : '';

		if ($crt_file !== '' && is_link($crt_file)) {
			unlink($crt_file);
		}

		if ($key_file !== '' && is_link($key_file)) {
			unlink($key_file);
		}

		if (empty($certificate) && empty($certificate_key)){
			if ($crt_file !== '') {
				@unlink($crt_file);
			}

			if ($key_file !== '') {
				@unlink($key_file);
			}
		}else{
			// 临时文件 + 成对替换：写入/替换中途失败时旧证书仍可用，
			// 不再先截断线上 ssl.crt / ssl.key。
			$err = $this->replaceCertPair($crt_file, $key_file, $certificate, $certificate_key);

			if ($err !== '') {
				change_to_super();
				exit("<script language='javascript'>alert('" . $err . "');history.go(-1);</script>");
			}

			apicall('vhost', 'setSystemFile', array(
		$vhost,
		$user['doc_root'],
		array($user['certificate'], $user['certificate_key'])
		));
		}
		change_to_super();

		// 引擎核心重载失败时新证书尚未生效，原实现仍提示「保存成功」。
		if (apicall('vhost', 'noticeChange', array('localhost', $vhost)) === false) {
			exit("<script language='javascript'>alert('证书已保存，但 引擎核心重载失败，请稍后重试或重启引擎核心');history.go(-1);</script>");
		}
		notice_cdn_changed();
		exit("<script language='javascript'>alert('保存成功');history.go(-1);</script>");
	}

	public function sslRewrite()
	{
		$this->require_post();
		// 读写访问链需等待引擎返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$find_result = $this->access->findChain('BEGIN', '!ssl_rewrite');
		$status = intval(ep_request_str('status'));

		// 原 switch 的 break 写在 if 内部：status=1 且跳转链已存在时会贯穿到 case 2，
		// 把刚被判定「已开启」的 !ssl_rewrite 链删掉——再次点击开启反而关闭了跳转。
		// $result 预置 true 表示「已是目标状态」无需变更。
		$result = true;
		switch ($status) {
		case 1:
			if ($find_result == false) {
				$arr['action'] = 'continue';
				$arr['name'] = '!ssl_rewrite';
				$models['mark_url_rewrite'] = array('url' => '^http://(.*)$', 'dst' => 'https://$1', 'nc' => '1', 'code' => '301');
				$result = $this->access->addChain('BEGIN', $arr, $models);
			}
			break;
		case 2:
			if ($find_result != null) {
				$result = $this->access->delChainByName('BEGIN', '!ssl_rewrite');
			}
			break;
		default:
			break;
		}
		if($result){
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}else{
			exit('失败');
		}
	}

	public function domainSslForm()
	{
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$domain = strtolower(trim((isset($_GET['domain']) && is_scalar($_GET['domain'])) ? strval($_GET['domain']) : ''));

		/* 域名会参与 vhostinfo 查询与证书文件名推导：拒绝 ../、斜杠、空白等
		 * 非法字符，避免脏输入把后续文件操作带出站点目录。 */
		if ($domain === '' || !ep_cert_filename_valid($domain)) {
			exit("<script language='javascript'>alert('域名不合法');history.go(-1);</script>");
		}

		$vhost = getRole('vhost');
		$info = daocall('vhostinfo', 'getInfo', array($vhost, 0, $domain));

		if (!is_array($info) || empty($info[0]) || !is_array($info[0])
			|| !isset($info[0]['name'], $info[0]['value']) || !is_scalar($info[0]['name']) || !is_scalar($info[0]['value'])) {
			exit("<script language='javascript'>alert('域名不存在');history.go(-1);</script>");
		}

		$info = $info[0];
		/* 站点已被删除或数据库异常时 getVhost 返回 false，直接下标访问在 PHP 8
		 * 会告警，且 strpos(null,'s') 会把「读取失败」误报成「账号不支持设置SSL」。
		 * 统一走 ep_vhost_user 归一为数组（与 domainSsl() 同口径）。 */
		$user = ep_vhost_user($vhost);

		if (empty($user)) {
			exit("<script language='javascript'>alert('站点信息读取失败，请刷新后重试');history.go(-1);</script>");
		}

		if (!isset($user['port']) || strpos(strval($user['port']), 's') === false) {
			exit("<script language='javascript'>alert('您的账号不支持设置SSL证书');history.go(-1);</script>");
		}
		if (empty($user['cdn'])) {
			exit("<script language='javascript'>alert('虚拟主机不支持设置单域名SSL证书');history.go(-1);</script>");
		}

		$doc_root = isset($user['doc_root']) ? strval($user['doc_root']) : '';

		/* $info['name'] 会拼成 docroot 下的证书路径，并以面板进程（通常是 root）
		 * 读取/删除。这里过去没有像 ssl()/domainSsl() 那样做文件名校验：历史库
		 * 或导入的脏数据若带 `/`、`..`，读取与 unlink 就会跑到站点目录之外。 */
		if (!ep_cert_filename_valid($info['name'])) {
			exit("<script language='javascript'>alert('域名信息异常，无法读取证书');history.go(-1);</script>");
		}

		if(strpos($info['value'], 'proto=tcp')){
			exit("<script language='javascript'>alert('TCP回源协议的不支持设置SSL证书');history.go(-1);</script>");
		}
		$this->_tpl->assign('domain', $domain);

		$ssl = 0;

		if (strncasecmp($info['value'], 'server://', 9) == 0 && strpos($info['value'],';') && strpos($info['value'],'.crt') && strpos($info['value'],'.key')){
			$ssl = 1;

			/* 证书/私钥位于站点用户可写目录，读取却由面板进程（root）执行：
			 * 站点用户可在 is_link() 与 fopen() 之间把文件换成指向 /etc 或其它
			 * 租户私钥的软链，借一次表单访问完成 root 级任意文件读取。这里先降权
			 * 到站点用户再读，与 ssl() 的读取路径保持同一权限边界。 */
			change_to_user($user['uid'], $user['gid']);

			$file = $doc_root . '/' . $info['name'] . '.crt';

			if (is_link($file)) {
				unlink($file);
			}
			else {
				$fp = @fopen($file, 'rb');

				if ($fp) {
					$certificate = fread($fp, 1024000);
					fclose($fp);
					$this->_tpl->assign('certificate', $certificate);
				} else {
					$ssl = 0;
				}
			}

			$keyfile = $doc_root . '/' . $info['name'] . '.key';

			if (is_link($keyfile)) {
				unlink($keyfile);
			}
			else {
				$fp = @fopen($keyfile, 'rb');

				if ($fp) {
					$certificate_key = fread($fp, 1024000);
					fclose($fp);
					$this->_tpl->assign('certificate_key', $certificate_key);
				} else {
					$ssl = 0;
				}
			}

			change_to_super();
		}

		$this->_tpl->assign('ssl', $ssl);
		if($ssl){
			$this->_tpl->assign('http2', isset($user['http2']) ? $user['http2'] : 0);
		}

		$table_name = '!ssl_rewrite_'.substr(md5($domain),0,6);

		$find_result = $this->access->findChain('BEGIN', $table_name);
		if ($find_result) {
			if($ssl==0){
				$this->access->delChainByName('BEGIN', $table_name);
			}else{
				$this->_tpl->assign('ssl_rewrite', 1);
			}
		}

		return $this->_tpl->fetch('domainSsl.html');
	}

	public function domainSsl()
	{
		$this->require_post();
		// 保存后重载引擎并等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$domain = strtolower(trim((isset($_POST['domain']) && is_scalar($_POST['domain'])) ? strval($_POST['domain']) : ''));

		if ($domain === '' || !ep_cert_filename_valid($domain)) {
			exit("<script language='javascript'>alert('域名不合法');history.go(-1);</script>");
		}

		$vhost = getRole('vhost');
		$info = daocall('vhostinfo', 'getInfo', array($vhost, 0, $domain));

		if (!is_array($info) || empty($info[0]) || !is_array($info[0])
			|| !isset($info[0]['name'], $info[0]['value']) || !is_scalar($info[0]['name']) || !is_scalar($info[0]['value'])) {
			exit("<script language='javascript'>alert('域名不存在');history.go(-1);</script>");
		}

		$info = $info[0];
		$certificate = ep_request_str('certificate', '', null, false);
		$certificate_key = ep_request_str('certificate_key', '', null, false);
		$user = ep_vhost_user($vhost);

		/* 同 ssl()：站点行缺失时先明确拒绝，避免后续降权调用传入空 uid/gid
		 * 在 PHP 8 抛 TypeError 且已执行前面基于 $info 的写库动作。 */
		if (empty($user)) {
			exit("<script language='javascript'>alert('站点信息读取失败，请刷新后重试');history.go(-1);</script>");
		}

		if (!empty($certificate) && !empty($certificate_key)){
			$check = $this->check_cert($certificate, $certificate_key);
			if($check !== true){
				exit("<script language='javascript'>alert('{$check}');history.go(-1);</script>");
			}
		}

		// 证书与私钥必须同时填写或同时留空：只填一项时若继续写入，会留下空的
		// .key / .crt 并仍提示「保存成功」，站点 HTTPS 实际已不可用且难以排查。
		if (empty($certificate) !== empty($certificate_key)) {
			exit("<script language='javascript'>alert('证书与私钥需要同时填写或同时留空');history.go(-1);</script>");
		}
		
		// 只有真正上传证书时才需要把域名绑定到 .crt/.key；清空证书时不能新建
		// 绑定，否则会留下指向已删除文件（或从未写入文件）的证书配置。
		$saving = !empty($certificate) && !empty($certificate_key);

		if (!$saving && strncasecmp($info['value'], 'server://', 9) == 0 && strpos($info['value'],';') && strpos($info['value'],'.crt') && strpos($info['value'],'.key')){
			$temp = explode(';',$info['value']);
			$arr['value'] = $temp[0];
			apicall('vhost', 'updateInfo', array($vhost, $domain, $arr));
		}
		elseif ($saving && strncasecmp($info['value'], 'server://', 9) == 0 && strpos($info['value'],';')===false && strpos($info['value'],'.crt')===false && strpos($info['value'],'.key')===false) {
			$arr['value'] = $info['value'] . ';' . $domain . '.crt|' . $domain . '.key';
			apicall('vhost', 'updateInfo', array($vhost, $domain, $arr));
		}
		elseif ($saving && strncasecmp($info['value'], 'server://', 9) != 0 && strncasecmp($info['value'], 'http://', 7) == 0) {
			$ip = substr($info['value'], 7);
			$ip = trim($ip, '/');
			$arr['value'] = 'server://proto=http/nodes=' . $ip . ':80:0:1' . ';' . $domain . '.crt|' . $domain . '.key';
			apicall('vhost', 'updateInfo', array($vhost, $domain, $arr));
		}

		// $info['name'] 会作为 .crt/.key 的文件名拼进 doc_root；历史脏数据带 `../`
		// 时私钥会被写到站点目录之外，甚至覆盖其他站点文件。
		if (!ep_cert_filename_valid(isset($info['name']) ? $info['name'] : null)) {
			exit("<script language='javascript'>alert('证书文件名非法，已拒绝操作');history.go(-1);</script>");
		}

		change_to_user($user['uid'], $user['gid']);
		$crt_file = $user['doc_root'] . '/' . $info['name'] . '.crt';
		$key_file = $user['doc_root'] . '/' . $info['name'] . '.key';

		if (is_link($crt_file)) {
			unlink($crt_file);
		}

		if (is_link($key_file)) {
			unlink($key_file);
		}

		if (empty($certificate) && empty($certificate_key)){
			@unlink($crt_file);
			@unlink($key_file);
		}else{
			// 临时文件 + 成对替换：写入/替换中途失败时旧证书仍可用，
			// 不再先截断线上 .crt / .key。
			$err = $this->replaceCertPair($crt_file, $key_file, $certificate, $certificate_key);

			if ($err !== '') {
				change_to_super();
				exit("<script language='javascript'>alert('" . $err . "');history.go(-1);</script>");
			}

			apicall('vhost', 'setSystemFile', array(
		$vhost,
		$user['doc_root'],
		array($info['name'] . '.crt', $info['name'] . '.key')
		));
		}
		change_to_super();

		// 单域名证书保存同样要确认 kangle 已重载，否则页面显示已保存、443 仍在用旧证书。
		if (apicall('vhost', 'noticeChange', array('localhost', $vhost)) === false) {
			exit("<script language='javascript'>alert('证书已保存，但 引擎核心重载失败，请稍后重试或重启引擎核心');history.go(-1);</script>");
		}
		notice_cdn_changed();
		exit("<script language='javascript'>alert('保存成功');history.go(-1);</script>");
	}

	public function domainSslRewrite()
	{
		$this->require_post();
		// 读写访问链需等待引擎返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$domain = strtolower(trim((isset($_POST['domain']) && is_scalar($_POST['domain'])) ? strval($_POST['domain']) : ''));

		if ($domain === '' || !ep_cert_filename_valid($domain)) {
			exit('域名不合法');
		}

		$vhost = getRole('vhost');
		$info = daocall('vhostinfo', 'getInfo', array($vhost, 0, $domain));

		if (!is_array($info) || empty($info[0]) || !is_array($info[0])) {
			exit('域名不存在');
		}
		$table_name = '!ssl_rewrite_'.substr(md5($domain),0,6);
		$find_result = $this->access->findChain('BEGIN', $table_name);
		$status = intval(ep_request_str('status'));

		// 与 sslRewrite 同类贯穿问题：break 写在 if 内部，status=1 且单域名跳转链
		// 已存在时会落入 case 2 将其删除——重复点击「开启」反而关闭跳转。
		$result = true;
		switch ($status) {
		case 1:
			if ($find_result == false) {
				$arr['action'] = 'continue';
				$arr['name'] = $table_name;
				$models['acl_wide_host'] = array('v' => $domain.'|');
				$models['mark_url_rewrite'] = array('url' => '^http://(.*)$', 'dst' => 'https://$1', 'nc' => '1', 'code' => '301');
				$result = $this->access->addChain('BEGIN', $arr, $models);
			}
			break;
		case 2:
			if ($find_result != null) {
				$result = $this->access->delChainByName('BEGIN', $table_name);
			}
			break;
		default:
			break;
		}
		if($result){
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}else{
			exit('失败');
		}
	}

	public function http2()
	{
		$this->require_post();
		// 保存后重载引擎并等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// 仅接受 1/0：原实现任意整数直接写库，引擎配置出现非 0/1 值行为未定义。
		$status = intval(ep_request_str('status')) === 1 ? 1 : 0;

		$vhost = getRole('vhost');
		$arr = array('http2' => $status);
		$result = daocall('vhost', 'updateVhost', array($vhost, $arr));

		if($result){
			// 与证书保存一致：重载失败时 HTTP/2 开关并未真正生效，不能提示成功。
			if (apicall('vhost', 'noticeChange', array('localhost', $vhost)) === false) {
				exit('配置已保存，但 引擎核心重载失败，请稍后重试');
			}
			notice_cdn_changed();
			exit('成功');
		}else{
			exit('失败');
		}
	}

	/**
	 * 成对原子写入证书与私钥（调用方已 change_to_user）。
	 *
	 * 先在目标同目录写临时文件并校验长度/权限，再把旧文件挪到 .bak 后成对
	 * rename；任一步失败立即恢复旧证书对。原实现直接 'wb' 截断线上文件，
	 * 磁盘满或目录不可写时旧证书已丢、新证书不完整，443 直接中断。
	 *
	 * @param string $crt_file 证书绝对路径
	 * @param string $key_file 私钥绝对路径
	 * @param string $certificate 证书 PEM
	 * @param string $certificate_key 私钥 PEM
	 * @return string '' = 成功；其余为可展示的错误信息
	 */
	private function replaceCertPair($crt_file, $key_file, $certificate, $certificate_key)
	{
		/* 成对原子写入证书与私钥（调用方已 change_to_user）。
		 * 统一交给 ep_replace_cert_pair()：同目录随机临时文件写满校验 + 权限收紧，
		 * 先随机备份旧文件对，任一步失败立即恢复旧证书对并清理临时/备份；原实现
		 * 直接 'wb' 截断线上文件，磁盘满或目录不可写时旧证书已丢、新证书不完整。 */
		$err = ep_replace_cert_pair($crt_file, $key_file, $certificate, $certificate_key);

		if ($err === '') {
			return '';
		}

		if ($err === 'write_crt') {
			return '证书写入失败（目录权限或磁盘空间不足），原证书已保留';
		}

		if ($err === 'write_key') {
			return '私钥写入失败（目录权限或磁盘空间不足），原证书已保留';
		}

		if ($err === 'chmod_key') {
			return '设置私钥权限失败（私钥可能被其他用户读取），原证书已保留';
		}

		return '替换证书文件失败（目录权限或磁盘空间不足），已恢复原证书';
	}

	private function check_cert($cert, $key){
		// 非法 PEM 会触发 openssl 扩展 E_WARNING，抑制后按统一提示返回，避免污染输出/日志。
		if(!@openssl_x509_read($cert)) return 'SSL证书填写错误，请检查！';
		if(!@openssl_get_privatekey($key)) return 'SSL证书密钥填写错误，请检查！';
		if(!@openssl_x509_check_private_key($cert, $key)) return 'SSL证书与密钥不匹配！';
		return true;
	}
}

?>