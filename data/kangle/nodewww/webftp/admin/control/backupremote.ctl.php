<?php
/**
 * backupremote.ctl.php —— 远程备份存储配置与连通测试（backup-remote-and-ignore 单元）
 *
 * 职责边界：
 *   - 本页只负责「远程类型 + SFTP/WebDAV/S3 凭据」的读写与 testRemote；
 *     FTP 四个字段（ftp_host/ftp_port/ftp_user/ftp_passwd/ftp_dir）沿用
 *     「备份恢复」页（backup.ctl.php，本单元不改），此处只读展示并提供测试。
 *   - 配置落 setting 表（与 backup.api.php 读取的键一致，见其 remotePush/getRemoteType），
 *     同时 best-effort 写 remote_storage 表（DDL 见 .temp/integration 文档，由集成步进 upgrade.sql）。
 *   - 保存后立即 apicall('remotestorage','install_cron') 生成 /etc/cron.d/ep_backup_remote；
 *     容器重建后由 framework/cronresync.php（admincron 单元）重新调用同一入口，本单元不碰 shell.php。
 *
 * testRemote 输出约定（验收断言口径）：
 *   HTTP 200 + {"result":true|false,"code":"...","msg":"..."}；
 *   假凭据/黑洞主机一律 result:false 且 code 非空，绝不 500。
 */
needRole('admin');
class BackupremoteControl extends Control
{
	/**
	 * 配置表单页
	 */
	public function index()
	{
		return $this->addForm();
	}

	/**
	 * 渲染表单（save 成功后也回到这里，带 $msg 提示）
	 */
	public function addForm($msg = '')
	{
		$setting = daocall('setting', 'getAll', array());

		/* getAll() 只返回已配置键，remote.html 的输入框会直接读取这些键；
		 * 未配置时补空串（与原 null 的输入框渲染一致），避免逐项 Undefined array key。 */
		if (!is_array($setting)) {
			$setting = array();
		}

		$setting += array(
			'ftp_host' => '', 'ftp_port' => '', 'ftp_user' => '', 'ftp_passwd' => '', 'ftp_dir' => '',
			'sftp_host' => '', 'sftp_port' => '', 'sftp_user' => '', 'sftp_passwd' => '',
			'sftp_key' => '', 'sftp_dir' => '', 'sftp_timeout' => '',
			'webdav_url' => '', 'webdav_user' => '', 'webdav_passwd' => '', 'webdav_dir' => '',
			'webdav_timeout' => '', 'webdav_insecure' => 0,
			's3_endpoint' => '', 's3_region' => '', 's3_bucket' => '', 's3_access_key' => '',
			's3_secret_key' => '', 's3_dir' => '', 's3_timeout' => ''
		);

		$type = isset($setting['backup_remote_type']) && is_scalar($setting['backup_remote_type'])
			? strtolower(trim(strval($setting['backup_remote_type']))) : 'ftp';

		if (!in_array($type, array('ftp', 'sftp', 'webdav', 's3'))) {
			$type = 'ftp';
		}

		$cron_installed = apicall('remotestorage', 'cron_exists', array());
		$this->_tpl->assign('setting', $setting);
		$this->_tpl->assign('remote_type', $type);
		$this->_tpl->assign('backup_save_place', isset($setting['backup_save_place']) ? $setting['backup_save_place'] : 'l');
		$this->_tpl->assign('cron_installed', $cron_installed ? 1 : 0);
		$this->_tpl->assign('msg', $msg);
		$this->_tpl->assign('breadcrumb', '远程备份');
		return $this->fetch('backup/remote.html');
	}

	/**
	 * 保存远程备份配置
	 */
	public function save()
	{
		$this->require_post();
		// 写库后还会执行 saveRecord/install_cron（写 /etc/cron.d，慢动作），先释放会话锁。
		ep_session_release_lock();
		$type = strtolower(trim($this->req('backup_remote_type')));

		if (!in_array($type, array('ftp', 'sftp', 'webdav', 's3'))) {
			$type = 'ftp';
		}

		// ---- FTP：仅端口做兜底修正，其余字段以备份恢复页为准 ----
		$ftp_port = intval($this->req('ftp_port'));

		if ($ftp_port <= 0 || $ftp_port > 65535) {
			$ftp_port = 21;
		}

		// ---- SFTP ----
		$sftp_host = trim($this->req('sftp_host'));
		$sftp_port = intval($this->req('sftp_port'));

		if ($sftp_port <= 0 || $sftp_port > 65535) {
			$sftp_port = 22;
		}

		$sftp_user = trim($this->req('sftp_user'));
		$sftp_passwd = trim($this->req('sftp_passwd'));
		$sftp_key = trim($this->req('sftp_key'));
		$sftp_dir = $this->cleanDir('sftp_dir', $err);

		if ($err !== '') {
			return $this->addForm($err);
		}

		$sftp_timeout = $this->cleanTimeout('sftp_timeout');

		// ---- WebDAV ----
		$webdav_url = rtrim(trim($this->req('webdav_url')), '/');
		$webdav_user = trim($this->req('webdav_user'));
		$webdav_passwd = trim($this->req('webdav_passwd'));
		$webdav_dir = $this->cleanDir('webdav_dir', $err);

		if ($err !== '') {
			return $this->addForm($err);
		}

		$webdav_timeout = $this->cleanTimeout('webdav_timeout');
		// 默认校验证书；仅在明确提交 insecure=1 时允许自签证书。
		$webdav_insecure = (string) $this->req('webdav_insecure') === '1' ? '1' : '0';

		// ---- S3 ----
		$s3_endpoint = rtrim(trim($this->req('s3_endpoint')), '/');
		$s3_region = trim($this->req('s3_region'));

		if ($s3_region === '') {
			$s3_region = 'auto';
		}

		$s3_bucket = trim($this->req('s3_bucket'));
		$s3_access_key = trim($this->req('s3_access_key'));
		$s3_secret_key = trim($this->req('s3_secret_key'));
		$s3_dir = $this->cleanDir('s3_dir', $err);

		if ($err !== '') {
			return $this->addForm($err);
		}

		$s3_timeout = $this->cleanTimeout('s3_timeout');

		// 表单留空表示不修改：机密字段沿用库里已保存的值，避免偶发保存清空凭据。
		// 必须在 validateType() 之前回填，否则编辑已有 sftp/s3 配置时留空会触发必填校验失败。
		$sftp_passwd = $this->preserveSecret($sftp_passwd, 'sftp_passwd');
		$webdav_passwd = $this->preserveSecret($webdav_passwd, 'webdav_passwd');
		$s3_access_key = $this->preserveSecret($s3_access_key, 's3_access_key');
		$s3_secret_key = $this->preserveSecret($s3_secret_key, 's3_secret_key');

		// ---- 按类型做必填校验（仅当备份会用到远程时才强制，本地保存允许留空） ----
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$save_place = ep_request_str('backup_save_place');

		if ($save_place === 'l' || $save_place === 'r' || $save_place === 'lr') {
			$need_remote = ($save_place !== 'l');
		}
		else {
			// 未提交该项时沿用库里现值（保存位置本体归备份恢复页管）
			$cur = daocall('setting', 'get', array('backup_save_place'));
			$need_remote = ($cur !== 'l');
		}

		if ($need_remote) {
			$err = $this->validateType($type, $ftp_port, $sftp_host, $sftp_user, $sftp_passwd, $sftp_key, $webdav_url, $s3_endpoint, $s3_bucket, $s3_access_key, $s3_secret_key);

			if ($err !== '') {
				audit('backupremote', 'save', $type, 'deny', array('reason' => $err));
				return $this->addForm($err);
			}
		}

		// 逐项检查写入结果：数据库异常时原实现仍提示「已保存」，实际类型 / 凭据
		// 仍是旧值，后续每小时备份会继续连旧存储。
		$settings = array(
			'backup_remote_type' => $type,
			'ftp_port' => $ftp_port,
			'sftp_host' => $sftp_host,
			'sftp_port' => $sftp_port,
			'sftp_user' => $sftp_user,
			'sftp_passwd' => $sftp_passwd,
			'sftp_key' => $sftp_key,
			'sftp_dir' => $sftp_dir,
			'sftp_timeout' => $sftp_timeout,
			'webdav_url' => $webdav_url,
			'webdav_user' => $webdav_user,
			'webdav_passwd' => $webdav_passwd,
			'webdav_dir' => $webdav_dir,
			'webdav_timeout' => $webdav_timeout,
			'webdav_insecure' => $webdav_insecure,
			's3_endpoint' => $s3_endpoint,
			's3_region' => $s3_region,
			's3_bucket' => $s3_bucket,
			's3_access_key' => $s3_access_key,
			's3_secret_key' => $s3_secret_key,
			's3_dir' => $s3_dir,
			's3_timeout' => $s3_timeout,
		);

		// 22 项远程备份配置单事务原子写入：任一项失败全部回滚，避免只保存了
		// 一部分凭据/类型导致后续定时备份连到旧存储或半套配置。
		$failed = daocall('setting', 'addMany', array($settings));

		if ($failed !== true) {
			$setting_name = is_string($failed) && $failed !== '__commit__' ? $failed : '事务提交';
			audit('backupremote', 'save', $type, 'error', array('setting' => $setting_name));
			return $this->addForm('保存远程备份配置失败：' . $setting_name . ' 写入异常，请检查数据库');
		}

		// remote_storage 留痕（表未建时静默）
		apicall('remotestorage', 'saveRecord', array($type, array(
			'sftp_host' => $sftp_host,
			'sftp_port' => $sftp_port,
			'sftp_user' => $sftp_user,
			'sftp_dir' => $sftp_dir,
			'webdav_url' => $webdav_url,
			'webdav_user' => $webdav_user,
			'webdav_dir' => $webdav_dir,
			's3_endpoint' => $s3_endpoint,
			's3_region' => $s3_region,
			's3_bucket' => $s3_bucket,
			's3_dir' => $s3_dir,
		)));

		// 计划任务：立即生效；容器重建后由 cronresync.php 统一重建
		$cron_ok = apicall('remotestorage', 'install_cron', array());
		audit('backupremote', 'save', $type, 'success', array(
			'cron' => $cron_ok === false ? 'FAILED' : 'ok',
		));

		$msg = '远程备份配置已保存。';

		if ($cron_ok === false) {
			$msg .= ' 计划任务 /etc/cron.d/ep_backup_remote 写入失败（权限或只读目录），请检查容器内 /etc/cron.d 是否可写。';
		}
		else {
			$msg .= ' 已注册每小时远程备份检查任务（/etc/cron.d/ep_backup_remote）。';
		}

		return $this->addForm($msg);
	}

	/**
	 * 连通测试（AJAX，JSON 输出）
	 */
	public function testRemote()
	{
		$this->require_post();
		// 连通测试要等远端 FTP/SFTP/WebDAV/S3 响应（可能数十秒）、且只读会话：
		// 先释放文件会话锁，避免同一管理员其它标签页/请求被串行阻塞。
		ep_session_release_lock();
		$params = array(
			'type' => $this->req('type'),
			'host' => $this->req('host'),
			'port' => $this->req('port'),
			'user' => $this->req('user'),
			'passwd' => $this->req('passwd'),
			'dir' => $this->req('dir'),
			'key' => $this->req('key'),
			'url' => $this->req('url'),
			'endpoint' => $this->req('endpoint'),
			'region' => $this->req('region'),
			'bucket' => $this->req('bucket'),
			'access_key' => $this->req('access_key'),
			'secret_key' => $this->req('secret_key'),
			'timeout' => $this->req('timeout'),
			'insecure' => $this->req('insecure'),
		);

		// 表单未带凭据时回退用库里已保存的值，便于「保存后复测」
		$fallback = array(
			'ftp' => array('host' => 'ftp_host', 'port' => 'ftp_port', 'user' => 'ftp_user', 'passwd' => 'ftp_passwd', 'dir' => 'ftp_dir'),
			'sftp' => array('host' => 'sftp_host', 'port' => 'sftp_port', 'user' => 'sftp_user', 'passwd' => 'sftp_passwd', 'key' => 'sftp_key', 'dir' => 'sftp_dir', 'timeout' => 'sftp_timeout'),
			'webdav' => array('url' => 'webdav_url', 'user' => 'webdav_user', 'passwd' => 'webdav_passwd', 'dir' => 'webdav_dir', 'timeout' => 'webdav_timeout', 'insecure' => 'webdav_insecure'),
			's3' => array('endpoint' => 's3_endpoint', 'region' => 's3_region', 'bucket' => 's3_bucket', 'access_key' => 's3_access_key', 'secret_key' => 's3_secret_key', 'dir' => 's3_dir'),
		);
		$type = strtolower(trim($params['type']));

		if (isset($fallback[$type])) {
			foreach ($fallback[$type] as $param => $key) {
				if ($params[$param] === '') {
					$saved = daocall('setting', 'get', array($key));
					$params[$param] = $saved === null ? '' : $saved;
				}
			}
		}

		/* 连接测试会真实发起网络请求：入口先做目标约束，云元数据地址
		 * （169.254.169.254 / fd00:ec2::254）与非 HTTP(S) 协议在此直接拒绝，
		 * 不依赖 API 内部校验，避免测试接口成为探测云主机凭据的通道。 */
		$guard_err = '';
		$probe_host = trim(strval(isset($params['host']) ? $params['host'] : ''), '[]');
		$probe_url = (string) (isset($params['url']) ? $params['url'] : '');
		$probe_endpoint = (string) (isset($params['endpoint']) ? $params['endpoint'] : '');
		$probe_ok = true;

		if (function_exists('ep_is_admin_http_url')) {
			if ($type === 'webdav') {
				$probe_host = trim((string) parse_url($probe_url, PHP_URL_HOST), '[]');
				$probe_ok = $probe_host !== '' && ep_is_admin_http_url('http://' . $probe_host . '/')
					&& ($probe_url === '' || ep_is_admin_http_url($probe_url));
			}
			else if ($type === 's3') {
				$probe_ok = $probe_endpoint === '' || ep_is_admin_http_url($probe_endpoint);
			}
			else if ($type === 'ftp' || $type === 'sftp') {
				$probe_ok = $probe_host === '' || ep_is_admin_http_url('http://' . $probe_host . '/');
			}

			if (!$probe_ok) {
				$guard_err = $type === 'webdav' ? 'WebDAV 地址不被允许（含用户信息、非法主机或云元数据地址）'
					: ($type === 's3' ? 'S3 Endpoint 不被允许（含用户信息、非法主机或云元数据地址）'
					: ($type === 'ftp' ? 'FTP' : 'SFTP') . ' 主机地址不被允许（云元数据地址或非法主机）');
			}
		}

		if ($guard_err !== '') {
			$ret = array('result' => false, 'code' => 'E_PARAM', 'msg' => $guard_err);
		}
		else {
			$ret = apicall('remotestorage', 'testRemote', array($params));
		}

		if (!is_array($ret)) {
			$ret = array('result' => false, 'code' => 'E_INTERNAL', 'msg' => '远程测试未能执行');
		}
		else {
			/* API 可能返回缺键/非标量字段：补全后再落 markTest/audit，避免
			 * Undefined array key 告警混进 JSON 响应或审计出现数组。 */
			$ret += array('result' => false, 'code' => 'E_INTERNAL', 'msg' => '远程测试未返回完整结果');
			$ret['result'] = !empty($ret['result']);
			$ret['code'] = is_scalar($ret['code']) ? strval($ret['code']) : 'E_INTERNAL';
			$ret['msg'] = is_scalar($ret['msg']) ? strval($ret['msg']) : '';
		}

		$ret['type'] = $type;
		apicall('remotestorage', 'markTest', array($type, $ret['result'], isset($ret['msg']) ? $ret['msg'] : ''));
		audit('backupremote', 'testRemote', $type, $ret['result'] ? 'success' : 'error', array(
			'code' => $ret['code'],
			'msg' => $ret['msg'],
		));
		header('Content-Type: application/json; charset=utf-8');
		exit(json_encode($ret));
	}

	/**
	 * 手动触发一次备份（沿用备份恢复页的命令行提示形态，不阻塞请求）
	 */
	public function backupNow()
	{
		$this->require_post();
		$cmd = apicall('process', 'get_easypanel_shell');
		$cmd .= ' backup all';
		$cmd .= ' &';
		exit(json_encode(array(
			'result' => true,
			'code' => 'OK',
			'msg' => '请在容器内命令行执行以下命令开始一次全量备份：<pre>' . htmlspecialchars($cmd) . '</pre>',
		)));
	}

	/**
	 * 按类型必填校验，返回空串表示通过
	 */
	private function validateType($type, $ftp_port, $sftp_host, $sftp_user, $sftp_passwd, $sftp_key, $webdav_url, $s3_endpoint, $s3_bucket, $s3_access_key, $s3_secret_key)
	{
		if ($type == 'ftp') {
			$host = trim($this->req('ftp_host'));
			$user = trim($this->req('ftp_user'));

			if ($host === '') {
				$saved_host = daocall('setting', 'get', array('ftp_host'));
				$host = is_scalar($saved_host) ? strval($saved_host) : '';
			}

			if ($user === '') {
				$saved_user = daocall('setting', 'get', array('ftp_user'));
				$user = is_scalar($saved_user) ? strval($saved_user) : '';
			}

			if ($host === '' || $user === '' || $host === null || $user === null) {
				return 'FTP 主机地址和账号不能为空（请在「备份恢复」页填写 FTP 配置）';
			}

			if (function_exists('ep_is_admin_http_url')
				&& !ep_is_admin_http_url('http://' . trim(strval($host), '[]') . '/')) {
				return 'FTP 主机地址不被允许（云元数据地址或非法主机）';
			}

			return '';
		}

		if ($type == 'sftp') {
			if ($sftp_host === '' || $sftp_user === '') {
				return 'SFTP 主机地址和账号不能为空';
			}

			if ($sftp_key === '' && $sftp_passwd === '') {
				return 'SFTP 需要填写密码或私钥路径';
			}

			if (function_exists('ep_is_admin_http_url')
				&& !ep_is_admin_http_url('http://' . trim(strval($sftp_host), '[]') . '/')) {
				return 'SFTP 主机地址不被允许（云元数据地址或非法主机）';
			}

			if ($sftp_key !== '' && !$this->validSftpKeyPath($sftp_key)) {
				return 'SFTP 私钥文件不存在或路径不被允许（仅允许面板私钥目录内的常规文件）';
			}

			return '';
		}

		if ($type == 'webdav') {
			if ($webdav_url === '') {
				return 'WebDAV 地址不能为空';
			}

			if (!preg_match('!^https?://!i', $webdav_url)) {
				return 'WebDAV 地址需以 http:// 或 https:// 开头';
			}

			/* 拒绝 userinfo、非法端口与云元数据地址：WebDAV 测试会带着
			 * 管理员填写的账号口令发请求，元数据地址是云主机凭据端点。 */
			if (function_exists('ep_is_admin_http_url') && !ep_is_admin_http_url($webdav_url)) {
				return 'WebDAV 地址不被允许（含用户信息、非法主机或云元数据地址）';
			}

			return '';
		}

		if ($type == 's3') {
			if ($s3_endpoint === '' || $s3_bucket === '' || $s3_access_key === '' || $s3_secret_key === '') {
				return 'S3 的 Endpoint、Bucket、AccessKey、SecretKey 必须填写';
			}

			if (!preg_match('!^https?://!i', $s3_endpoint)) {
				return 'S3 Endpoint 需以 http:// 或 https:// 开头';
			}

			if (function_exists('ep_is_admin_http_url') && !ep_is_admin_http_url($s3_endpoint)) {
				return 'S3 Endpoint 不被允许（含用户信息、非法主机或云元数据地址）';
			}

			if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$/', strval($s3_bucket))) {
				return 'S3 Bucket 名称格式不正确';
			}

			return '';
		}

		return '未知的远程存储类型';
	}

	/**
	 * SFTP 私钥路径校验：必须是常规文件（非软链接）、位于面板私有目录。
	 *
	 * 原实现只判 is_file()：任何绝对路径都会被 libssh2 读取，若被诱导填
	 * /etc/shadow 之类路径，SSH 握手阶段可能把文件内容特征回显到错误信息。
	 * 这里限定在 /root/.ssh、面板数据目录、/etc/nextpanel 下，并要求无
	 * `..`、无软链接，且扩展名/文件名符合密钥命名习惯（拒绝任意文件）。
	 *
	 * @param string $path
	 * @return bool
	 */
	private function validSftpKeyPath($path)
	{
		if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
			return false;
		}

		if (strpos($path, '..') !== false || @is_link($path)) {
			return false;
		}

		if (!is_file($path) || !is_readable($path)) {
			return false;
		}

		$real = @realpath($path);

		if ($real === false) {
			return false;
		}

		$allowed = array('/root/.ssh', '/etc/nextpanel', '/vhs', '/var/lib/nextpanel', '/workspace');

		$in_allowed = false;

		foreach ($allowed as $dir) {
			if ($real === $dir || strpos($real, rtrim($dir, '/') . '/') === 0) {
				$in_allowed = true;
				break;
			}
		}

		if (!$in_allowed) {
			return false;
		}

		/* 仅允许常见私钥文件名/扩展名，避免把任意系统文件当过 SSH 私钥
		 * 交给 libssh2 解析。 */
		$base = basename($real);

		return (bool) preg_match('/^(id_[a-z0-9]+[A-Za-z0-9._-]*|[A-Za-z0-9._-]+\.(pem|key|ppk|priv))$/', $base);
	}

	/**
	 * 机密字段留空时沿用库中已保存的值（表单不再回显口令，留空即不修改）
	 * @param string $value 表单提交值
	 * @param string $key   setting 表键名
	 * @return string
	 */
	private function preserveSecret($value, $key)
	{
		if ($value === '') {
			$saved = daocall('setting', 'get', array($key));

			if (is_scalar($saved) && $saved !== '') {
				return strval($saved);
			}
		}

		return $value;
	}

	/**
	 * 目录配置归一：去首尾斜杠，禁止空格
	 * @param string $key   请求参数名
	 * @param string $err   出参：错误信息（空串表示通过）
	 * @return string
	 */
	private function cleanDir($key, &$err)
	{
		$err = '';
		$dir = trim($this->req($key));
		$dir = trim($dir, '/');
		$dir = trim($dir, '\\');

		if (stripos($dir, ' ') !== false) {
			$err = '目录中不能包含空格（' . $key . '）';
			return '';
		}

		return $dir;
	}

	/**
	 * 超时归一：60~86400 秒，非法回退 3600
	 * @return int
	 */
	private function cleanTimeout($key)
	{
		$timeout = intval($this->req($key));

		if ($timeout < 60 || $timeout > 86400) {
			$timeout = 3600;
		}

		return $timeout;
	}

	/**
	 * 统一取参：数组型输入（?x[]=y）按空串处理，绝不拼进命令/URL
	 * @return string
	 */
	private function req($key)
	{
		if (!isset($_REQUEST[$key])) {
			return '';
		}

		$value = $_REQUEST[$key];

		if (is_array($value)) {
			return '';
		}

		return strval($value);
	}
}

?>
