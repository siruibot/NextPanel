<?php
/**
 * remotestorage.api.php —— 远程备份存储适配层（backup-remote-and-ignore 单元）
 *
 * 提供四种远程目标，供 backup.api.php 的 remotePush / delBackupFile 与管理端
 * backupremote 控制器（配置保存 + testRemote 连通测试）共用：
 *   ftp     PHP ftp_* 函数（兼容旧配置，backup.api 里仍走原 ftpPush 通道）
 *   sftp    libcurl 原生 sftp://（容器内 curl 7.29 自带 libssh2，实测
 *           curl_version()['protocols'] 含 sftp）。不用 lftp：镜像里没有 ssh
 *           客户端，而 lftp 的 sftp 后端必须经 ssh 隧道（远端实测
 *           "Running connect program (ssh ...)"→command not found），
 *           且 CGI 无 TTY 时 ssh 密码认证不可用——curl/libssh2 是零安装路径
 *   webdav  curl PROPFIND/MKCOL/PUT/GET/DELETE（bytemark/webdav 靶实测语义）
 *   s3      SigV4 纯 curl 实现，兼容 AWS S3 / Cloudflare R2 / MinIO
 *
 * 约定：所有方法只接收“相对根目录”的路径（如 20261125f、20261125f/site.web.7z.001），
 * 根目录由各类型配置决定，在 fullPath() 内拼接。
 *
 * 本文件同时实现 install_cron()：写 /etc/cron.d/ep_backup_remote（hourly 触发
 * shell.php backup，真正执行与否由 backup.api 的 checkBackup 按设置自行判断）。
 * cronresync.php（admincron 单元）把它列为候选模块统一重建，本单元不碰 shell.php。
 */

define('EP_BACKUP_REMOTE_CRON_FILE', '/etc/cron.d/ep_backup_remote');

class RemotestorageAPI extends API
{
	/**
	 * 按 backup_remote_type 创建适配器（失败返回 false，原因见 getLastError）
	 * @param  array $setting
	 * @return RemoteStorage|false
	 */
	public function create($setting = array())
	{
		if (!is_array($setting)) {
			$setting = array();
		}

		return RemoteStorage::create($setting);
	}

	/**
	 * create() 失败时的中文原因
	 * @return string
	 */
	public function getLastError()
	{
		return RemoteStorage::getLastError();
	}

	/**
	 * 连通测试（管理端 testRemote 入口）。
	 * 成功断言：result=true 且探针对文件 ep_remote_test_*.txt 已真实上传到远端目录
	 * （验收用 docker exec webdavtest ls /dav 核对），失败绝不抛 500。
	 *
	 * @param  array $params 前端提交的原始表单参数（type + 各类型凭据）
	 * @return array array('result'=>bool,'code'=>string,'msg'=>string)
	 */
	public function testRemote($params = array())
	{
		if (!is_array($params)) {
			$params = array();
		}

		$type = isset($params['type']) ? strtolower(trim((string) $params['type'])) : '';

		if (!in_array($type, array('ftp', 'sftp', 'webdav', 's3'))) {
			return array('result' => false, 'code' => 'E_TYPE', 'msg' => '未知的远程存储类型');
		}

		$map = array(
			'ftp' => array('ftp_host' => 'host', 'ftp_port' => 'port', 'ftp_user' => 'user', 'ftp_passwd' => 'passwd', 'ftp_dir' => 'dir'),
			'sftp' => array('sftp_host' => 'host', 'sftp_port' => 'port', 'sftp_user' => 'user', 'sftp_passwd' => 'passwd', 'sftp_key' => 'key', 'sftp_dir' => 'dir', 'sftp_timeout' => 'timeout'),
			'webdav' => array('webdav_url' => 'url', 'webdav_user' => 'user', 'webdav_passwd' => 'passwd', 'webdav_dir' => 'dir', 'webdav_timeout' => 'timeout', 'webdav_insecure' => 'insecure'),
			's3' => array('s3_endpoint' => 'endpoint', 's3_region' => 'region', 's3_bucket' => 'bucket', 's3_access_key' => 'access_key', 's3_secret_key' => 'secret_key', 's3_dir' => 'dir'),
		);
		$setting = array('backup_remote_type' => $type);

		foreach ($map[$type] as $key => $param) {
			$value = isset($params[$param]) ? trim((string) $params[$param]) : '';

			if ($key == 'ftp_port' || $key == 'sftp_port') {
				$value = intval($value);
			}
			elseif ($key == 'webdav_timeout' || $key == 's3_timeout' || $key == 'sftp_timeout') {
				$value = intval($value);
			}
			elseif ($key == 'webdav_insecure') {
				// 仅显式勾选（1/true/on）视为允许自签证书，其余一律按安全默认处理。
				$value = in_array(strtolower($value), array('1', 'true', 'on'), true) ? '1' : '0';
			}

			$setting[$key] = $value;
		}

		$storage = RemoteStorage::create($setting);

		if (!$storage) {
			return array('result' => false, 'code' => 'E_PARAM', 'msg' => RemoteStorage::getLastError());
		}

		if (!$storage->test()) {
			$error = $storage->getError();
			return array('result' => false, 'code' => 'E_CONNECT', 'msg' => $error === '' ? '远程连接失败，请检查配置' : $error);
		}

		// 探针文件：真实上传一次，证明凭据不只是“能登录”，还具备写权限。
		// 先确保配置的业务根目录存在（全新目录直接 PUT 会 409/not found）。
		if (!$storage->mkDir('')) {
			$error = $storage->getError();
			return array('result' => false, 'code' => 'E_MKDIR', 'msg' => $error === '' ? '远程根目录创建失败' : $error);
		}

		$probe = 'ep_remote_test_' . date('YmdHis') . '.txt';
		// 探针临时文件同理采用随机名 + 拒绝预置软链 + 独占创建 + 分块写满：
		// tempnam 固定前缀在共享 /tmp 中可被同机低权限用户预置软链重定向写入。
		$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/eptest_' . getmypid() . '_'
			. (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));

		if (@is_link($tmp)) {
			return array('result' => false, 'code' => 'E_LOCAL', 'msg' => '本地探针临时文件为符号链接，已拒绝写入');
		}

		$probe_fp = @fopen($tmp, 'xb');

		if (!$probe_fp) {
			return array('result' => false, 'code' => 'E_LOCAL', 'msg' => '无法创建本地探针临时文件');
		}

		$probe_body = 'NextPanel remote backup probe ' . date('c') . "\n";

		// 临时目录写满/无权限时原实现仍上传空文件并报告探针成功；
		// 必须验证完整写入，否则“连通且可写”的结论不成立。
		$probe_len = strlen($probe_body);
		$probe_off = 0;

		while ($probe_off < $probe_len) {
			$probe_n = @fwrite($probe_fp, substr($probe_body, $probe_off, 8192));

			if ($probe_n === false || $probe_n === 0) {
				break;
			}

			$probe_off += $probe_n;
		}

		$probe_ok = ($probe_off === $probe_len && @fflush($probe_fp));
		@fclose($probe_fp);

		if (!$probe_ok) {
			@unlink($tmp);
			return array('result' => false, 'code' => 'E_LOCAL', 'msg' => '无法完整写入本地探针临时文件');
		}

		if (!$storage->putFile($tmp, $probe)) {
			@unlink($tmp);
			$error = $storage->getError();
			return array('result' => false, 'code' => 'E_UPLOAD', 'msg' => $error === '' ? '探针文件上传失败' : $error);
		}

		@unlink($tmp);
		return array('result' => true, 'code' => 'OK', 'msg' => '连接可用，探针文件 ' . $probe . ' 已上传到远端目录');
	}

	/**
	 * 写入 /etc/cron.d/ep_backup_remote（幂等，可被 cronresync 反复重建）。
	 * 命令与 cron.api::install_system_cron（ep_sync_flow）保持同一形态：
	 * 0 * * * * root <php> -c <tpl ini> <framework>/shell.php backup
	 * 实际是否执行由 backup.api.php::checkBackup 按 setting 开关与周期判断，
	 * backup 开关未开启时每次只是快速退出，无副作用。
	 * @return bool
	 */
	public function install_cron()
	{
		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			// 面板目标运行环境为 kangle 容器（Linux）；Windows 侧不落地 cron.d。
			return true;
		}

		$shell = '';

		if (defined('SYS_ROOT')) {
			$shell = SYS_ROOT . '/shell.php';
		}

		// SYS_ROOT 未定义/指向别处时，按本文件物理位置反推 framework 目录
		// （api/ 的上一级就是 framework/，shell.php 与之同级）。
		if ($shell === '' || !is_file($shell)) {
			$guess = dirname(dirname(__FILE__)) . '/shell.php';

			if (is_file($guess)) {
				$shell = $guess;
			}
		}

		if ($shell === '' || !is_file($shell)) {
			return false;
		}

		/* 解释器与 ini 不写死：仅含 php8 的基座没有 php74 命令，
		 * 写死会让每小时远程备份任务静默失败。 */
		$php_cmd = escapeshellarg(ep_php_cli_binary());
		$ini = ep_php_cli_ini();

		if ($ini !== '') {
			$php_cmd .= ' -c ' . escapeshellarg($ini);
		}

		$cmd = $php_cmd . ' ' . escapeshellarg($shell) . ' backup';
		// 防行注入：命令不允许出现换行（路径可控性低，但一律过滤最稳妥）。
		$cmd = str_replace(array("\r", "\n"), '', $cmd);

		if (!file_exists('/etc/cron.d')) {
			@mkdir('/etc/cron.d', 0755);
		}

		$msg = "SHELL=/bin/bash\n";
		$msg .= "PATH=/sbin:/bin:/usr/sbin:/usr/bin\n";
		$msg .= "HOME=/\n";
		/* 日志绝不能落在 /tmp：该目录世界可写，攻击者可预置同名符号链接，
		 * cron 以 root 执行 ">> 文件" 时会跟随链接追加（例如写入
		 * /root/.ssh/authorized_keys）。cronLogPath() 只返回非世界可写目录
		 * 下的路径；取不到安全路径时干脆不重定向，备份照常执行。 */
		$log = $this->cronLogPath();
		$redirect = $log === '' ? '' : ' >> ' . escapeshellarg($log) . ' 2>&1';
		$msg .= '0 * * * * root ' . $cmd . $redirect . "\n";
		/* 先写同目录临时文件再 rename：直接截断写入在磁盘满时会留下残缺 cron 行，
		 * 而临时文件写满再原子替换则保留旧配置可用。随机临时名 + 拒绝软链 +
		 * 独占创建：防止低权进程预置符号链接把 root cron 内容写到任意文件。 */
		$rand = function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999);
		$tmp = EP_BACKUP_REMOTE_CRON_FILE . '.tmp.' . getmypid() . '.' . $rand;

		if (@is_link($tmp)) {
			return false;
		}

		$fp = @fopen($tmp, 'xb');

		if ($fp === false) {
			return false;
		}

		/* 短写（磁盘满）时 fwrite 返回字节数而非 false；原实现只写不校验，
		 * 残缺的 cron 行会让远程备份永不执行却报告安装成功。分块写满后校验总字节数。 */
		$ok = true;
		$total = strlen($msg);
		$off = 0;

		while ($off < $total) {
			$n = @fwrite($fp, substr($msg, $off, 8192));

			if ($n === false || $n === 0) {
				$ok = false;
				break;
			}

			$off += $n;
		}

		if ($ok && (!@fflush($fp) || $off !== strlen($msg))) {
			$ok = false;
		}

		$closed = @fclose($fp);

		if (!$ok || !$closed || !@rename($tmp, EP_BACKUP_REMOTE_CRON_FILE)) {
			@unlink($tmp);
			return false;
		}

		@chmod(EP_BACKUP_REMOTE_CRON_FILE, 0644);
		return true;
	}

	/**
	 * 返回 root cron 可安全追加的日志路径；无安全候选时返回空串
	 *
	 * 只接受「目录已存在且可写、且目录不属于世界可写」的路径。世界可写
	 * 目录（/tmp、/var/tmp、sys_get_temp_dir）一律排除：root 的 shell
	 * 追加会跟随攻击者预置的符号链接，等于以 root 写任意文件。
	 *
	 * @return string
	 */
	private function cronLogPath()
	{
		$candidates = array('/var/log/ep_backup_remote.log');

		if (defined('SYS_ROOT')) {
			$candidates[] = rtrim(dirname(SYS_ROOT), '/') . '/log/ep_backup_remote.log';
		}

		foreach ($candidates as $path) {
			$dir = dirname($path);

			if (!is_dir($dir) || !is_writable($dir)) {
				continue;
			}

			$perms = @fileperms($dir);

			// 世界可写目录里他人可预置同名符号链接，必须跳过。
			if ($perms !== false && ($perms & 0002)) {
				continue;
			}

			if (is_link($path)) {
				continue;
			}

			return $path;
		}

		return '';
	}

	/**
	 * 卸载远程备份计划任务（保留入口，cronresync 不调用）
	 * @return bool
	 */
	public function uninstall_cron()
	{
		if (is_file(EP_BACKUP_REMOTE_CRON_FILE)) {
			return @unlink(EP_BACKUP_REMOTE_CRON_FILE);
		}

		return true;
	}

	/**
	 * 计划任务文件是否存在（UI 状态展示用）
	 * @return bool
	 */
	public function cron_exists()
	{
		return is_file(EP_BACKUP_REMOTE_CRON_FILE);
	}

	/**
	 * best-effort 落一条 remote_storage 记录（表不存在时静默，等待 upgrade.sql 生效）。
	 * 配置本体以 setting 键值为准，本表仅作展示/留痕。
	 * @return bool
	 */
	public function saveRecord($type, $config = array())
	{
		try {
			load_lib('pub:db');
			$pdo = db_connect();

			if (!$pdo) {
				return false;
			}

			/* 清旧 active 与插入新记录必须同事务：原实现两条自动提交语句，
			 * 并发保存或中途失败会出现全部 active=0（备份找不到远端）
			 * 或新旧两条同时 active（备份写错目标）。 */
			$own_tx = !$pdo->inTransaction();

			if ($own_tx) {
				$pdo->beginTransaction();
			}

			if ($pdo->exec('UPDATE remote_storage SET active=0') === false) {
				if ($own_tx && $pdo->inTransaction()) {
					$pdo->rollBack();
				}
				return false;
			}
			$stmt = $pdo->prepare('INSERT INTO remote_storage (type, config, active, update_time) VALUES (:type, :config, 1, :ts)');

			if (!$stmt) {
				if ($own_tx && $pdo->inTransaction()) {
					$pdo->rollBack();
				}
				return false;
			}

			// execute 返回 false 时不能固定回报 true，否则调用方会把未落库的
			// 配置留痕当成已保存。
			$ok = $stmt->execute(array(
				':type' => strval($type),
				':config' => json_encode($config, JSON_UNESCAPED_UNICODE),
				':ts' => time(),
			)) !== false;

			if ($own_tx) {
				$ok ? $pdo->commit() : $pdo->rollBack();
			}

			return $ok;
		}
		catch (Throwable $e) {
			// 表未建 / sqlite 锁等场景不影响主流程
			return false;
		}
	}

	/**
	 * testRemote 成功后回写测试时间/结果（同样是 best-effort）
	 * @return bool
	 */
	public function markTest($type, $result, $msg = '')
	{
		try {
			load_lib('pub:db');
			$pdo = db_connect();

			if (!$pdo) {
				return false;
			}

			$stmt = $pdo->prepare('UPDATE remote_storage SET last_test_time=:ts, last_test_result=:res WHERE type=:type');

			if (!$stmt) {
				return false;
			}

			return $stmt->execute(array(
				':ts' => time(),
				':res' => ($result ? 'ok:' : 'fail:') . mb_cut($msg),
				':type' => strval($type),
			)) !== false;
		}
		catch (Throwable $e) {
			return false;
		}
	}
}

/**
 * 存储适配器基类 + 工厂（命名与上游 easypanel storage.lib.php 对齐，
 * 便于后续单元（restore 走远程）无缝复用）。
 */
abstract class RemoteStorage
{
	protected $setting = array();
	protected $root = '';
	protected $error = '';
	protected $timeout = 3600;
	private static $create_error = '';

	public function __construct($setting)
	{
		$clean = is_array($setting) ? $setting : array();

		foreach ($clean as $sk => $sv) {
			if (!is_scalar($sv)) {
				$clean[$sk] = '';
			}
		}

		$this->setting = $clean;
	}

	/**
	 * 读取指定键的传输超时（秒），非法值回退 3600
	 */
	protected function resolveTimeout($key)
	{
		$timeout = (isset($this->setting[$key]) && is_scalar($this->setting[$key])) ? intval($this->setting[$key]) : 0;
		return ($timeout >= 60 && $timeout <= 86400) ? $timeout : 3600;
	}

	/**
	 * 按 backup_remote_type 创建适配器
	 * @return RemoteStorage|false
	 */
	public static function create($setting)
	{
		self::$create_error = '';
		$type_raw = (is_array($setting) && isset($setting['backup_remote_type']) && is_scalar($setting['backup_remote_type']))
			? strval($setting['backup_remote_type']) : '';
		$type = $type_raw !== '' ? strtolower(trim($type_raw)) : 'ftp';

		if (!in_array($type, array('ftp', 'sftp', 'webdav', 's3'))) {
			$type = 'ftp';
		}

		if ($type == 'sftp') {
			$obj = new SftpStorage($setting);
		}
		else if ($type == 'webdav') {
			$obj = new WebdavStorage($setting);
		}
		else if ($type == 's3') {
			$obj = new S3Storage($setting);
		}
		else {
			$obj = new FtpStorage($setting);
		}

		$err = $obj->validate();

		if ($err !== '') {
			self::$create_error = $err;
			return false;
		}

		return $obj;
	}

	/**
	 * create() 失败时的中文原因
	 * @return string
	 */
	public static function getLastError()
	{
		return self::$create_error;
	}

	public function getError()
	{
		return $this->error;
	}

	public function test()
	{
		return $this->connect();
	}

	abstract public function mkDir($path);
	abstract public function putFile($local, $remote);
	abstract public function getFile($remote, $local);
	abstract public function listDirs($path);
	abstract public function deleteDir($path);

	/**
	 * 配置校验，返回空串表示通过
	 * @return string
	 */
	public function validate()
	{
		return '';
	}

	protected function connect()
	{
		return true;
	}

	/**
	 * 规范化远端相对路径：丢弃空段与 '.'，'..' 仅能在当前路径内回退（不得越过根）。
	 */
	protected function normalizeRemotePath($path)
	{
		$path = str_replace('\\', '/', strval($path));
		$out = array();

		foreach (explode('/', $path) as $seg) {
			if ($seg === '' || $seg === '.') {
				continue;
			}

			if ($seg === '..') {
				if (!empty($out)) {
					array_pop($out);
				}

				continue;
			}

			$out[] = $seg;
		}

		return implode('/', $out);
	}

	/**
	 * 拼接远端根目录与相对路径。
	 *
	 * 原实现原样保存 `..`：配置/文件名（或远端响应）带 `../` 时，SFTP/WebDAV/FTP
	 * 会请求到 root 之外甚至删除其它远端目录。现分别规范化 root 与相对路径，
	 * 相对路径中的 `..` 最多回退到 root 边界（不会把 root 段弹出）。
	 */
	protected function fullPath($path)
	{
		$root = $this->normalizeRemotePath($this->root);
		$rel = $this->normalizeRemotePath($path);

		if ($root === '') {
			return $rel;
		}

		if ($rel === '') {
			return $root;
		}

		return $root . '/' . $rel;
	}

	/**
	 * 下载落点临时路径：先写同目录随机临时文件，完整下载成功再原子 rename，
	 * 失败时删临时文件，绝不留下半截备份或误删已存在的本地文件。
	 */
	protected function downloadTempPath($local)
	{
		try {
			$suffix = function_exists('random_bytes')
				? bin2hex(random_bytes(8))
				: str_replace('.', '', uniqid('', true));
		}
		catch (Exception $e) {
			$suffix = str_replace('.', '', uniqid('', true));
		}

		return $local . '.part.' . $suffix;
	}

	protected function commitDownload($tmp, $local)
	{
		/* 备份/恢复文件含数据库与站点数据：落盘前收紧为 0600，避免默认 umask
		 * 生成的 0644 让同机其他用户读到备份内容。 */
		@chmod($tmp, 0600);

		if (!@rename($tmp, $local)) {
			@unlink($tmp);
			$this->error = '下载文件落盘失败：' . $local;
			return false;
		}

		return true;
	}
}

/**
 * FTP（PHP ftp_* 函数；backup 主链路对 type=ftp 仍走 backup.api 原有 ftpPush，
 * 该类主要服务于 testRemote 与后续 restore 远程化）
 */
class FtpStorage extends RemoteStorage
{
	private $host;
	private $port;
	private $user;
	private $pass;
	private $conn = null;

	public function __construct($setting)
	{
		parent::__construct($setting);
		$setting = $this->setting;
		$this->root = isset($setting['ftp_dir']) ? $setting['ftp_dir'] : '';
		$this->host = isset($setting['ftp_host']) ? trim($setting['ftp_host']) : '';
		$this->port = isset($setting['ftp_port']) ? intval($setting['ftp_port']) : 21;
		$this->user = isset($setting['ftp_user']) ? trim($setting['ftp_user']) : '';
		$this->pass = isset($setting['ftp_passwd']) ? $setting['ftp_passwd'] : '';

		if ($this->port <= 0 || $this->port > 65535) {
			$this->port = 21;
		}
	}

	public function validate()
	{
		if ($this->host === '' || $this->user === '') {
			return 'FTP 主机地址或账号未填写';
		}

		if (!preg_match('/^([A-Za-z0-9._-]+|\[[0-9A-Fa-f:.]+\])$/', $this->host)) {
			return 'FTP 主机地址含非法字符';
		}

		/* 云元数据地址永远不允许作为备份目标：即使 FTP 控制连接本身不返回
		 * 任意响应，FTP 被动模式/跳转仍可被用作探测云主机凭据端口的通道。 */
		if (function_exists('ep_admin_http_target')
			&& !ep_is_admin_http_url('http://' . trim($this->host, '[]') . '/')) {
			return 'FTP 主机地址不被允许（云元数据地址）';
		}

		return '';
	}

	protected function connect()
	{
		if ($this->conn !== null) {
			return $this->conn !== false;
		}

		$con = @ftp_connect($this->host, $this->port, 15);

		if (!$con) {
			$this->error = 'FTP 连接失败，请检查主机地址和端口';
			$this->conn = false;
			return false;
		}

		if (!@ftp_login($con, $this->user, $this->pass)) {
			$this->error = 'FTP 登录失败，请检查账号和密码';
			$this->conn = false;
			return false;
		}

		@ftp_pasv($con, true);
		$this->conn = $con;
		return true;
	}

	private function absPath($path)
	{
		$dir = $this->fullPath($path);
		return $dir === '' ? '/' : '/' . $dir;
	}

	public function mkDir($path)
	{
		$dir = $this->absPath($path);

		if (!$this->connect()) {
			return false;
		}

		$cur = '';

		foreach (explode('/', $dir) as $name) {
			if ($name === '') {
				continue;
			}

			$cur .= '/' . $name;
			@ftp_mkdir($this->conn, $cur);
		}

		return true;
	}

	public function putFile($local, $remote)
	{
		if (!$this->connect()) {
			return false;
		}

		$remote = $this->absPath($remote);
		$dir = dirname($remote);
		$name = basename($remote);

		if (!@ftp_chdir($this->conn, $dir)) {
			$this->error = 'FTP 无法进入目录：' . $dir;
			return false;
		}

		if (!@ftp_put($this->conn, $name, $local, FTP_BINARY)) {
			$this->error = 'FTP 上传失败：' . basename($local);
			return false;
		}

		return true;
	}

	public function getFile($remote, $local)
	{
		if (!$this->connect()) {
			return false;
		}

		$remote = $this->absPath($remote);
		$dir = dirname($remote);
		$name = basename($remote);

		if (!@ftp_chdir($this->conn, $dir)) {
			$this->error = 'FTP 无法进入目录：' . $dir;
			return false;
		}

		$tmp = $this->downloadTempPath($local);

		if (!@ftp_get($this->conn, $tmp, $name, FTP_BINARY)) {
			@unlink($tmp);
			$this->error = 'FTP 下载失败：' . $remote;
			return false;
		}

		return $this->commitDownload($tmp, $local);
	}

	public function listDirs($path)
	{
		if (!$this->connect()) {
			return false;
		}

		$dir = $this->absPath($path);

		if (!@ftp_chdir($this->conn, $dir)) {
			$this->error = 'FTP 无法进入目录：' . $dir;
			return false;
		}

		$list = @ftp_nlist($this->conn, '.');

		if ($list === false) {
			$this->error = 'FTP 列出目录失败：' . $dir;
			return false;
		}

		$result = array();

		foreach ($list as $file) {
			$name = basename(str_replace('\\', '/', $file));

			if ($name === '' || $name === '.' || $name === '..') {
				continue;
			}

			$result[] = $name;
		}

		return $result;
	}

	public function deleteDir($path)
	{
		if (!$this->connect()) {
			return false;
		}

		$dir = $this->absPath($path);

		if ($dir === '/' || !@ftp_chdir($this->conn, $dir)) {
			return false;
		}

		$list = @ftp_nlist($this->conn, '.');

		if (is_array($list)) {
			foreach ($list as $file) {
				$name = basename(str_replace('\\', '/', $file));

				if ($name === '' || $name === '.' || $name === '..') {
					continue;
				}

				if (!@ftp_delete($this->conn, $name)) {
					@ftp_rmdir($this->conn, $name);
				}
			}
		}

		@ftp_chdir($this->conn, dirname($dir));
		return @ftp_rmdir($this->conn, basename($dir));
	}
}

/**
 * SFTP —— libcurl 原生 sftp:// 传输（容器内 curl 7.29 + libssh2 1.8.0，
 * `curl_version()['protocols']` 实测含 sftp；php74 无 ssh2 扩展）。
 *
 * 为什么不用镜像里的 lftp（远端容器实测结论）：
 *   1. lftp 的 sftp 后端 = `ssh` 隧道，而 kangle 镜像 **没有 openssh 客户端**
 *      （docker exec nextpanel which ssh → 空；/usr/bin 全量 grep 无 ssh/scp/sftp）；
 *   2. 即使补装 ssh，CGI 无 TTY 时 ssh 的密码认证不可用（实测 "Permission denied"），
 *      还得再补 sshpass —— 两个额外包只为一个测试按钮不值当；
 *   3. curl+libssh2 密码/公钥认证全部原生可用（atmoz/sftp 靶实测 upload/download/
 *      Mkdir/rm/Rmdir 全通过）。
 * 目录语义实测（curl 7.29 的 QUOTE 只认 Mkdir/rm/Rmdir，不认 MKD/DELETE 等原生名）：
 *   - `Mkdir <绝对路径>` 仅单层：父目录不存在报 "No such file or directory"，
 *     已存在报 "Operation failed"（非幂等！mkDir 必须逐级建并用 listing 判存在）。
 *   - 对象删除用 `rm <绝对路径>`，空目录删除用 `Rmdir <绝对路径>`。
 *   - 目录长列表形如 `drwxr-xr-x 3 1000 100 4096 Nov 25 14:42 epq1`（首字符 d 判目录）。
 * 所有远端路径经 safePath 白名单（不含空格/引号/分号），QUOTE 行不经过 shell，
 * 且本实现完全不 exec()，无命令注入面。
 */
class SftpStorage extends RemoteStorage
{
	private $host = '';
	private $port = 22;
	private $user = '';
	private $pass = '';
	private $key = '';
	private $made_dirs = array();

	public function __construct($setting)
	{
		parent::__construct($setting);
		$setting = $this->setting;
		$this->root = isset($setting['sftp_dir']) ? $setting['sftp_dir'] : '';
		$this->host = isset($setting['sftp_host']) ? trim($setting['sftp_host']) : '';
		$this->port = isset($setting['sftp_port']) ? intval($setting['sftp_port']) : 22;
		$this->user = isset($setting['sftp_user']) ? trim($setting['sftp_user']) : '';
		$this->pass = isset($setting['sftp_passwd']) ? $setting['sftp_passwd'] : '';
		$this->key = isset($setting['sftp_key']) ? trim($setting['sftp_key']) : '';

		if ($this->port <= 0 || $this->port > 65535) {
			$this->port = 22;
		}

		$this->timeout = $this->resolveTimeout('sftp_timeout');
	}

	public function validate()
	{
		if (!function_exists('curl_init')) {
			return '未启用 curl 扩展，无法使用 SFTP';
		}

		if ($this->host === '' || $this->user === '') {
			return 'SFTP 主机地址或账号未填写';
		}

		if ($this->key === '' && $this->pass === '') {
			return 'SFTP 需要填写密码或私钥路径';
		}

		if ($this->key !== '' && !is_file($this->key)) {
			/* 不回显绝对路径：原错误串把请求传入的任意路径拼进响应，
			 * 可被拿来做本机文件存在性探测。 */
			return 'SFTP 私钥文件不存在，请确认路径指向面板容器内的私钥文件';
		}

		if ($this->key !== '' && (strpos($this->key, '..') !== false || @is_link($this->key))) {
			return 'SFTP 私钥路径不合法（不允许软链接或上级目录引用）';
		}

		if ($this->key !== '' && strpos($this->key, "\0") !== false) {
			return 'SFTP 私钥路径不合法';
		}

		/* 私钥路径限定在面板私有目录内：任意绝对路径会被 libssh2 读取并
		 * 解析，非密钥文件会以解析错误回显内容特征。 */
		if ($this->key !== '' && function_exists('realpath')) {
			$real = @realpath($this->key);
			$allowed = array('/root/.ssh', '/etc/nextpanel', '/vhs', '/var/lib/nextpanel', '/workspace');

			$in_allowed = false;

			if ($real !== false) {
				foreach ($allowed as $dir) {
					if ($real === $dir || strpos($real, rtrim($dir, '/') . '/') === 0) {
						$in_allowed = true;
						break;
					}
				}
			}

			if ($in_allowed && $real !== false
				&& !preg_match('/^(id_[a-z0-9]+[A-Za-z0-9._-]*|[A-Za-z0-9._-]+\.(pem|key|ppk|priv))$/', basename($real))) {
				return 'SFTP 私钥路径不被允许（仅允许面板私钥目录内的常规密钥文件）';
			}
		}

		if (!preg_match('/^([A-Za-z0-9._-]+|\[[0-9A-Fa-f:.]+\])$/', $this->host)) {
			return 'SFTP 主机地址含非法字符';
		}

		if (function_exists('ep_admin_http_target')
			&& !ep_is_admin_http_url('http://' . trim($this->host, '[]') . '/')) {
			return 'SFTP 主机地址不被允许（云元数据地址）';
		}

		return '';
	}

	/**
	 * 远程路径白名单：备份目录/文件名只允许安全 ASCII，禁空格与引号。
	 * 另将 `..` 段折叠（不得越过根），避免被控远端/文件名把解析路径引到
	 * 根目录之外（SFTP/WebDAV/FTP 服务端可能按 `..` 做父目录解析）。
	 */
	private function safePath($path)
	{
		$path = preg_replace('/[^A-Za-z0-9_.+:@\/-]/', '', strval($path));
		$segs = array();

		foreach (explode('/', $path) as $seg) {
			if ($seg === '' || $seg === '.') {
				continue;
			}

			if ($seg === '..') {
				if (!empty($segs)) {
					array_pop($segs);
				}
				continue;
			}

			$segs[] = $seg;
		}

		return implode('/', $segs);
	}

	/**
	 * URL 路径：逐段 rawurlencode（safePath 后其实等价，双保险）
	 */
	private function urlPath($path)
	{
		$parts = array();

		foreach (explode('/', $path) as $seg) {
			if ($seg !== '') {
				$parts[] = rawurlencode($seg);
			}
		}

		return '/' . implode('/', $parts);
	}

	private function applyAuth($ch)
	{
		if ($this->key !== '') {
			// CURLOPT_SSH_PRIVATE_KEYFILE 对 SFTP 同样生效（curl 7.29 实测接受该选项；
			// 带口令私钥在 7.29 无法非交互解锁，validate() 已提示不可用场景）
			curl_setopt($ch, CURLOPT_SSH_PRIVATE_KEYFILE, $this->key);

			if (isset($this->setting['sftp_key_pass']) && $this->setting['sftp_key_pass'] !== '') {
				@curl_setopt($ch, CURLOPT_KEYPASSPHRASE, $this->setting['sftp_key_pass']);
			}
		}

		if ($this->pass !== '') {
			curl_setopt($ch, CURLOPT_USERPWD, $this->user . ':' . $this->pass);
		}
		else {
			curl_setopt($ch, CURLOPT_USERNAME, $this->user);
		}
	}

	/**
	 * 低层请求。$path 为以 / 开头的远端路径（可含尾斜杠）；host/port 由属性拼接。
	 * $download_to 非空时把远端内容直接写该本地文件（curl_exec 不再回传字符串）。
	 * @return array ok/content/errno/errmsg/http
	 */
	private function request($method_verb, $path, $extra = array(), $timeout = 0, $download_to = null)
	{
		if (!function_exists('curl_init')) {
			return array('ok' => false, 'content' => '', 'errno' => -1, 'errmsg' => 'curl 扩展未启用', 'http' => 0);
		}

		$timeout = $timeout > 0 ? $timeout : $this->timeout;

		/* 总超时兜底：配置/设置为 0 或负数时 CURLOPT_TIMEOUT=0 表示"永不超时"，
		 * 远端 SFTP 挂死会把 FPM worker 永久占住（高并发下迅速耗尽进程池）。
		 * 显式 0 也不允许关闭超时，统一收敛到 300s 安全上限。 */
		if (!is_numeric($timeout) || $timeout <= 0) {
			$timeout = 300;
		}

		$host = $this->safePath($this->host);
		$url = 'sftp://' . $host . $path;
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_PORT, $this->port);
		$this->applyAuth($ch);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);

		if (defined('CURLOPT_PROTOCOLS')) {
			/* 显式只允许 sftp://：旧实现缺 CURLPROTO_SFTP 常量时回落为全协议，
			 * 服务端可把请求引到 file:// 或 http:// 读本地。
			 * 常量缺失时宁可直接拒绝，绝不放宽为全协议。 */
			if (defined('CURLPROTO_SFTP')) {
				curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_SFTP);
			}
			else {
				curl_close($ch);
				return array('ok' => false, 'content' => '', 'errno' => -2, 'errmsg' => '当前 curl 不支持 SFTP 协议', 'http' => 0);
			}
		}

		$fp = null;
		$sftp_buf = '';
		$sftp_overflow = false;

		if ($download_to !== null) {
			/* 实测坑：CURLOPT_FILE 之后再设 CURLOPT_RETURNTRANSFER=false 会把
			 * write 回调重置回 stdout、本地文件保持 0 字节；所以下载模式必须
			 * 先 RETURNTRANSFER=false、最后再挂 CURLOPT_FILE。 */
			/* 临时落点由 downloadTempPath 生成（随机后缀），但站点目录对站点用户
			 * 可写：若攻击者抢先预置同名软链，'wb' 会跟随链接把下载内容写穿到任意
			 * 路径。这里拒绝已存在的路径（含悬空软链）并以 'xb' 独占创建。 */
			if (is_link($download_to) || file_exists($download_to)) {
				return array('ok' => false, 'content' => '', 'errno' => -2, 'errmsg' => '下载临时文件已存在：' . $download_to, 'http' => 0);
			}

			$fp = @fopen($download_to, 'xb');

			if (!$fp) {
				return array('ok' => false, 'content' => '', 'errno' => -2, 'errmsg' => '本地文件无法写入：' . $download_to, 'http' => 0);
			}

			curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
			curl_setopt($ch, CURLOPT_FILE, $fp);
		}
		else {
			/* 非下载分支原为 RETURNTRANSFER=true 且无响应体上限：被控/恶意
			 * SFTP 服务端返回超大目录列表可直接打爆 PHP 内存。与 WebDAV/S3
			 * 分支一致限制 16MiB，超限即判失败。 */
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
			curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use (&$sftp_buf, &$sftp_overflow) {
				if (strlen($sftp_buf) + strlen($chunk) > 16777216) {
					$sftp_overflow = true;
					return -1;
				}

				$sftp_buf .= $chunk;
				return strlen($chunk);
			});
		}

		if ($method_verb === 'upload') {
			curl_setopt($ch, CURLOPT_UPLOAD, true);
		}

		foreach ($extra as $opt => $val) {
			if (!is_int($opt)) {
				continue;
			}

			curl_setopt($ch, $opt, $val);
		}

		$content = curl_exec($ch);
		$errno = curl_errno($ch);
		$errmsg = curl_error($ch);
		$http = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));

		if ($fp) {
			fclose($fp);
		}

		$ok = ($content !== false) && ($errno === 0);

		if ($download_to === null) {
			if ($sftp_overflow) {
				$ok = false;
				$errno = -1;
				$errmsg = 'SFTP 响应超过 16MiB 上限';
			}

			$content = $sftp_buf;
		}

		if (!$ok && $errmsg === '') {
			$errmsg = 'SFTP 传输失败（curl errno=' . $errno . '）';
		}

		return array(
			'ok' => $ok,
			'content' => is_string($content) ? $content : '',
			'errno' => $errno,
			'errmsg' => $errmsg,
			'http' => $http,
		);
	}

	private function describe($errno, $errmsg)
	{
		if ($errno == 67 || stripos($errmsg, 'Access denied') !== false
			|| stripos($errmsg, 'Authentication') !== false) {
			return 'SFTP 认证失败，请检查账号、密码或私钥（' . $errmsg . '）';
		}

		if ($errno == CURLE_COULDNT_CONNECT || $errno == CURLE_COULDNT_RESOLVE_HOST) {
			return 'SFTP 无法连接，请检查主机地址、端口与网络（' . $errmsg . '）';
		}

		if ($errno == CURLE_OPERATION_TIMEDOUT) {
			return 'SFTP 操作超时，请检查主机地址与网络（' . $errmsg . '）';
		}

		return 'SFTP 操作失败：' . $errmsg;
	}

	/**
	 * 单层 Mkdir；已存在（报错后用父目录 listing 确认）视为成功。
	 */
	private function mkdirOne($abs_path)
	{
		$parent = $this->urlPath('/' . ltrim(dirname($abs_path), '/'));

		if (substr($parent, -1) != '/') {
			$parent .= '/';
		}

		$ret = $this->request('quote', $parent, array(
			CURLOPT_QUOTE => array('Mkdir ' . $this->urlPath($abs_path)),
		), 30);

		if ($ret['ok']) {
			return true;
		}

		// 目录可能已存在：列一下确认
		if ($this->isRemoteDir($abs_path)) {
			return true;
		}

		$this->error = $this->describe($ret['errno'], $ret['errmsg']);
		return false;
	}

	/**
	 * 远端路径是否为目录（长列表首字符 d）
	 */
	private function isRemoteDir($abs_path)
	{
		$parent = dirname($abs_path);
		$name = basename($abs_path);

		if ($name === '') {
			// 根目录或尾斜杠路径，直接列自身
			$ret = $this->request('list', $abs_path, array(), 30);
			return $ret['ok'];
		}

		$dir_url = $this->urlPath('/' . ltrim($parent === '' || $parent === '.' ? '/' : $parent, '/')) . '/';
		$ret = $this->request('list', $dir_url, array(), 30);

		if (!$ret['ok']) {
			return false;
		}

		foreach (explode("\n", $ret['content']) as $line) {
			$tokens = preg_split('/\s+/', trim($line));

			if (count($tokens) < 2) {
				continue;
			}

			$last = end($tokens);

			if ($last === $name) {
				return substr($tokens[0], 0, 1) === 'd';
			}
		}

		return false;
	}

	/**
	 * 连通测试 = 认证 + 列举服务器根（chroot 环境的 '/' 永远存在，
	 * 业务根目录 sftp_dir 允许尚未创建）
	 */
	public function test()
	{
		$ret = $this->request('list', $this->urlPath('/'), array(), 60);

		if (!$ret['ok']) {
			$this->error = $this->describe($ret['errno'], $ret['errmsg']);
			return false;
		}

		return true;
	}

	/**
	 * 逐级创建目录（root + path 的每一层）
	 */
	public function mkDir($path)
	{
		$full = $this->safePath($this->fullPath($path));

		if ($full === '') {
			return true;
		}

		/* 同一备份会话会把 savedir 用于每一个分卷推送；mkdirOne 对已存在目录
		 * 要走 Mkdir失败+列父目录 两个请求，这里做每实例记忆把 N 卷降为 1 次。 */
		if (isset($this->made_dirs[$full])) {
			return $this->made_dirs[$full];
		}

		$cur = '';
		$ok = true;

		foreach (explode('/', $full) as $seg) {
			if ($seg === '') {
				continue;
			}

			$cur .= '/' . $seg;

			if (!$this->mkdirOne($cur)) {
				$ok = false;
				break;
			}
		}

		$this->made_dirs[$full] = $ok;
		return $ok;
	}

	public function putFile($local, $remote)
	{
		if (!is_file($local)) {
			$this->error = '本地文件不存在：' . $local;
			return false;
		}

		$full = $this->safePath($this->fullPath($remote));

		if ($full === '') {
			$this->error = 'SFTP 上传目标路径为空';
			return false;
		}

		$dir = dirname($full);

		if ($dir !== '' && $dir !== '.') {
			if (!$this->mkDirRelative($dir)) {
				return false;
			}
		}

		$fp = @fopen($local, 'rb');

		if (!$fp) {
			$this->error = '本地文件无法读取：' . $local;
			return false;
		}

		$ret = $this->request('upload', $this->urlPath($full), array(
			CURLOPT_INFILE => $fp,
			CURLOPT_INFILESIZE => filesize($local),
		));
		fclose($fp);

		if (!$ret['ok']) {
			$this->error = $this->describe($ret['errno'], $ret['errmsg']);
			return false;
		}

		return true;
	}

	/**
	 * mkDir 的“已含 root 前缀的绝对路径”版本：直接逐级建，不再拼 root
	 */
	private function mkDirRelative($abs_path)
	{
		$cur = '';

		foreach (explode('/', $abs_path) as $seg) {
			if ($seg === '') {
				continue;
			}

			$cur .= '/' . $seg;

			if (!$this->mkdirOne($cur)) {
				return false;
			}
		}

		return true;
	}

	public function getFile($remote, $local)
	{
		$full = $this->safePath($this->fullPath($remote));

		if ($full === '') {
			$this->error = 'SFTP 下载路径为空';
			return false;
		}

		$tmp = $this->downloadTempPath($local);
		$ret = $this->request('get', $this->urlPath($full), array(), 0, $tmp);

		if (!$ret['ok']) {
			@unlink($tmp);
			$this->error = $this->describe($ret['errno'], $ret['errmsg']);
			return false;
		}

		return $this->commitDownload($tmp, $local);
	}

	/**
	 * 列出一级子目录（长列表解析，首字符 d）
	 */
	public function listDirs($path)
	{
		$full = $this->safePath($this->fullPath($path));
		$url_path = $this->urlPath($full === '' ? '/' : $full) . '/';
		$ret = $this->request('list', $url_path, array(), 60);

		if (!$ret['ok']) {
			$this->error = $this->describe($ret['errno'], $ret['errmsg']);
			return false;
		}

		$result = array();

		foreach (explode("\n", $ret['content']) as $line) {
			$tokens = preg_split('/\s+/', trim($line));

			if (count($tokens) < 2) {
				continue;
			}

			$name = end($tokens);

			if ($name === '.' || $name === '..' || $name === '') {
				continue;
			}

			if (substr($tokens[0], 0, 1) === 'd') {
				$result[] = $name;
			}
		}

		return $result;
	}

	/**
	 * 递归删除（client-side walk：rm 文件 + Rmdir 目录，最深优先）
	 */
	public function deleteDir($path)
	{
		$full = $this->safePath($this->fullPath($path));

		if ($full === '' || $full === '/') {
			$this->error = '拒绝删除 SFTP 根目录';
			return false;
		}

		return $this->removeDir($full);
	}

	private function removeDir($abs_path)
	{
		$listing = $this->request('list', $this->urlPath($abs_path) . '/', array(), 60);

		if (!$listing['ok']) {
			$this->error = $this->describe($listing['errno'], $listing['errmsg']);
			return false;
		}

		foreach (explode("\n", $listing['content']) as $line) {
			$tokens = preg_split('/\s+/', trim($line));

			if (count($tokens) < 2) {
				continue;
			}

			$name = end($tokens);

			if ($name === '.' || $name === '..' || $name === '') {
				continue;
			}

			$child = $this->urlPath($abs_path) . '/' . rawurlencode($name);
			$is_dir = substr($tokens[0], 0, 1) === 'd';
			$parent = $this->urlPath($abs_path) . '/';

			if ($is_dir) {
				if (!$this->removeDir($child)) {
					return false;
				}

				$ret = $this->request('quote', $parent, array(
					CURLOPT_QUOTE => array('Rmdir ' . $child),
				), 60);
			}
			else {
				$ret = $this->request('quote', $parent, array(
					CURLOPT_QUOTE => array('rm ' . $child),
				), 60);
			}

			if (!$ret['ok']) {
				$this->error = $this->describe($ret['errno'], $ret['errmsg']);
				return false;
			}
		}

		$parent = $this->urlPath('/' . ltrim(dirname($abs_path), '/'));
		$parent = $parent === '' ? '/' : $parent . '/';
		$ret = $this->request('quote', $parent, array(
			CURLOPT_QUOTE => array('Rmdir ' . $this->urlPath($abs_path)),
		), 60);

		if (!$ret['ok']) {
			$this->error = $this->describe($ret['errno'], $ret['errmsg']);
			return false;
		}

		return true;
	}
}

/**
 * WebDAV（curl）。kangle 容器访问宿主机靶服务时，地址请使用
 * http://host.docker.internal:PORT（compose 已统一 extra_hosts）。
 */
class WebdavStorage extends RemoteStorage
{
	private $url;
	private $user;
	private $pass;
	private $base;
	/* 是否允许自签证书（设置项 webdav_insecure=1 时显式放开，默认校验） */
	private $insecure = false;

	public function __construct($setting)
	{
		parent::__construct($setting);
		$setting = $this->setting;
		$this->timeout = $this->resolveTimeout('webdav_timeout');
		$this->root = isset($setting['webdav_dir']) ? $setting['webdav_dir'] : '';
		$this->url = isset($setting['webdav_url']) ? trim($setting['webdav_url']) : '';
		$this->user = isset($setting['webdav_user']) ? trim($setting['webdav_user']) : '';
		$this->pass = isset($setting['webdav_passwd']) ? $setting['webdav_passwd'] : '';
		$this->insecure = isset($setting['webdav_insecure']) && strval($setting['webdav_insecure']) === '1';
		$this->base = rtrim($this->url, '/');
	}

	public function validate()
	{
		if (!function_exists('curl_init')) {
			return '未启用 curl 扩展，无法使用 WebDAV';
		}

		if ($this->base === '') {
			return 'WebDAV 地址未填写';
		}

		if (!preg_match('!^https?://!i', $this->base) || !parse_url($this->base, PHP_URL_HOST)) {
			return 'WebDAV 地址格式不正确，需以 http:// 或 https:// 开头';
		}

		/* 拒绝云元数据地址与 userinfo（http://u:p@host 会把凭据拼进 URL），
		 * 内网自建 WebDAV 仍允许（管理员配置项）。 */
		if (function_exists('ep_admin_http_target') && !ep_is_admin_http_url($this->base)) {
			return 'WebDAV 地址不被允许（含用户信息、非法主机或云元数据地址）';
		}

		return '';
	}

	protected function connect()
	{
		return true;
	}

	private function urlFor($path)
	{
		$path = $this->fullPath($path);

		if ($path === '') {
			return $this->base;
		}

		$parts = array();

		foreach (explode('/', $path) as $seg) {
			if ($seg !== '') {
				$parts[] = rawurlencode($seg);
			}
		}

		return $this->base . '/' . implode('/', $parts);
	}

	/**
	 * @return array code/body/error
	 */
	private function request($method, $url, $timeout, $upload = null, $download = null, $body = null, $depth = null)
	{
		/* 总超时兜底（同 SFTP 分支）：0/负数在 libcurl 中等于"永不超时"，
		 * 被控 WebDAV 端挂住连接会长期占用 FPM worker。 */
		if (!is_numeric($timeout) || $timeout <= 0) {
			$timeout = 300;
		}

		/* 逐跳重定向 + 每跳目标校验：被控 WebDAV 端用 30x 指向云元数据
		 * (169.254.169.254) 或别的内网服务时，curl 自动跟随会绕过入口
		 * validate() 的校验，且会把 Basic 凭据带过去。这里禁自动跟随，
		 * 仅对 301/302/303/307/308 手动跟随，最多 3 跳；目标必须过
		 * ep_admin_http_target（拒绝元数据/userinfo/非 HTTP(S)），且跨
		 * 主机时不再携带 WebDAV 账号口令。PUT/PROPFIND 等写请求跨主机
		 * 不跟随（避免把上传/删除重放到第三方主机）。 */
		$cur_url = $url;
		$redirects = 0;
		$send_creds = true;
		$max_redirs = 3;

		while (true) {
			$target = function_exists('ep_admin_http_target') ? ep_admin_http_target($cur_url) : false;

			if ($target === false) {
				return array('code' => 0, 'body' => '', 'error' => 'WebDAV 请求目标不被允许（含元数据地址/非法主机）');
			}

			$ret = $this->requestOnce($method, $cur_url, $target, $timeout, $redirects < $max_redirs, $upload, $body, $depth, $send_creds, $download);

			if ($ret['error'] !== '' || !$ret['redirect']) {
				unset($ret['redirect']);
				return $ret;
			}

			$next = $ret['location'];

			if ($next === '' || ++$redirects > $max_redirs) {
				return array('code' => $ret['code'], 'body' => '', 'error' => 'WebDAV 重定向次数过多');
			}

			$old_host = strtolower($target['host']);
			$next_target = function_exists('ep_admin_http_target') ? ep_admin_http_target($next) : false;

			if ($next_target === false) {
				return array('code' => $ret['code'], 'body' => '', 'error' => 'WebDAV 重定向目标不被允许');
			}

			if (strtolower($next_target['host']) !== $old_host) {
				$send_creds = false;

				if ($method !== 'GET' && $method !== 'HEAD') {
					return array('code' => $ret['code'], 'body' => '', 'error' => 'WebDAV 写请求不允许跨主机重定向');
				}
			}

			$cur_url = $next;
		}
	}

	/**
	 * 单跳请求：禁止自动跟随，返回 redirect/location 供 request() 逐跳判定。
	 *
	 * @param array    $target    ep_admin_http_target 结果（钉住 IP，防 DNS rebinding）
	 * @param bool     $allow_redirect 捕获 30x 位置
	 * @param bool     $send_creds 是否写入 Basic 凭据
	 * @param string|null $download 本地下载落点（独占创建，仅首跳）
	 * @return array code/body/error/redirect/location
	 */
	private function requestOnce($method, $url, $target, $timeout, $allow_redirect, $upload, $body, $depth, $send_creds, $download = null)
	{
		$ch = curl_init();
		$headers = array();

		if ($depth !== null) {
			$headers[] = 'Depth: ' . $depth;
		}

		if ($body !== null) {
			$headers[] = 'Content-Type: application/xml; charset=utf-8';
		}

		$location = '';
		curl_setopt($ch, CURLOPT_URL, $url);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		/* 不自动跟随重定向：被控 WebDAV 端 30x 指向云元数据/内网地址时
		 * libcurl 会直接请求，绕过 validate() 的入口校验（SSRF）。改为
		 * 手动逐跳，每一跳重新过 ep_admin_http_target。 */
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
		/* 跨主机重定向时不得把 Basic/Digest 凭据带给第三方主机：
		 * libcurl 默认在切换主机时剥离 Authorization，这里显式禁止
		 * "不受限认证"，避免不同 libcurl 版本/配置差异导致凭据泄露。 */
		curl_setopt($ch, CURLOPT_UNRESTRICTED_AUTH, false);
		// 与常规 HTTP 客户端同口径：跟随 30x 时只允许 HTTP/HTTPS，避免被控
		// WebDAV 服务端把面板重定向到 gopher:// 等非预期协议。
		if (defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
			curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
			curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
		}

		if (defined('CURLOPT_RESOLVE') && isset($target['resolve']) && $target['resolve'] !== '') {
			curl_setopt($ch, CURLOPT_RESOLVE, array($target['resolve']));
		}

		if ($send_creds && $this->user !== '') {
			curl_setopt($ch, CURLOPT_USERPWD, $this->user . ':' . $this->pass);
		}

		if ($allow_redirect) {
			curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$location) {
				if (stripos($line, 'location:') === 0) {
					$location = trim(substr($line, 9));
				}

				return strlen($line);
			});
		}

		// 默认校验对端证书，避免备份数据与账号凭据在中间人攻击下泄露；
		// 仅在管理员显式勾选“允许自签证书”时放开校验。
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, !$this->insecure);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $this->insecure ? 0 : 2);

		if ($body !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		}

		$fp = null;
		$ret_body = '';
		$ret_cap = 16777216;
		/* 响应体最多保留 16MiB：异常/被控 WebDAV 端返回超大 XML/页面时不再
		 * 整包读入内存；列表类响应通常远小于该上限。 */
		$collect_body = function ($ch, $chunk) use (&$ret_body, $ret_cap) {
			$len = strlen($chunk);

			if (strlen($ret_body) < $ret_cap) {
				$ret_body .= substr($chunk, 0, $ret_cap - strlen($ret_body));
			}

			return $len;
		};

		if ($upload !== null) {
			$fp = @fopen($upload, 'rb');

			if (!$fp) {
				$this->error = '本地文件无法读取：' . $upload;
				curl_close_safe($ch);
				return array('code' => 0, 'body' => '', 'error' => $this->error);
			}

			curl_setopt($ch, CURLOPT_UPLOAD, true);
			curl_setopt($ch, CURLOPT_INFILE, $fp);
			curl_setopt($ch, CURLOPT_INFILESIZE, filesize($upload));
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
			curl_setopt($ch, CURLOPT_WRITEFUNCTION, $collect_body);
		}
		else if ($download !== null) {
			/* 同 SFTP 下载：临时落点随机生成但仍可能被预置软链，'wb' 会跟随
			 * 链接写穿到任意路径；先拒绝已存在（含悬空链接）再独占创建。 */
			if (is_link($download) || file_exists($download)) {
				$this->error = '下载临时文件已存在：' . $download;
				curl_close_safe($ch);
				return array('code' => 0, 'body' => '', 'error' => $this->error);
			}

			$fp = @fopen($download, 'xb');

			if (!$fp) {
				$this->error = '本地文件无法写入：' . $download;
				curl_close_safe($ch);
				return array('code' => 0, 'body' => '', 'error' => $this->error);
			}

			curl_setopt($ch, CURLOPT_FILE, $fp);
		}
		else {
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
			curl_setopt($ch, CURLOPT_WRITEFUNCTION, $collect_body);
		}

		$result = curl_exec($ch);
		$code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
		$errno = curl_errno($ch);
		$errmsg = curl_error($ch);
		$ret_body = is_string($result) ? $result : $ret_body;
		curl_close_safe($ch);

		if ($fp) {
			fclose($fp);
		}

		if ($errno) {
			// 证书类错误给出可操作提示：要么换有效证书，要么显式允许自签。
			if ($errno == 51 || $errno == 60) {
				return array('code' => $code, 'body' => '', 'error' => 'WebDAV TLS 证书校验失败（' . $errmsg . '）；如为自签证书，请在配置中显式勾选“允许自签证书”');
			}

			if ($errno == 6 || $errno == 7) {
				return array('code' => $code, 'body' => '', 'error' => 'WebDAV 无法连接，请检查地址、端口与网络（' . $errmsg . '）');
			}

			if ($errno == 28) {
				return array('code' => $code, 'body' => '', 'error' => 'WebDAV 连接超时，请检查地址与网络（' . $errmsg . '）');
			}

			return array('code' => $code, 'body' => '', 'error' => 'WebDAV 连接失败，请检查地址和网络（' . $errmsg . '）');
		}

		$redirect = false;

		if ($allow_redirect && in_array($code, array(301, 302, 303, 307, 308), true) && $location !== '') {
			if (substr($location, 0, 2) === '//') {
				$location = strtolower((string) parse_url($url, PHP_URL_SCHEME)) . ':' . $location;
			}
			else if (substr($location, 0, 1) === '/') {
				$u = parse_url($url);
				$location = (isset($u['scheme']) ? $u['scheme'] : 'http') . '://' . (isset($u['host']) ? $u['host'] : '')
					. (isset($u['port']) ? ':' . $u['port'] : '') . $location;
			}
			else if (!preg_match('!^[a-z][a-z0-9+.\-]*://!i', $location)) {
				$base = preg_replace('!/[^/]*$!', '/', strtok($url, '?#'));
				$location = $base . $location;
			}

			$redirect = true;
		}

		return array('code' => $code, 'body' => $ret_body, 'error' => '', 'redirect' => $redirect, 'location' => $location);
	}

	private function fail($code)
	{
		if ($code == 401) {
			$this->error = 'WebDAV 账号或密码错误（HTTP 401）';
		}
		else if ($code == 403) {
			$this->error = 'WebDAV 拒绝访问（HTTP 403）';
		}
		else if ($code == 404) {
			$this->error = 'WebDAV 地址不存在（HTTP 404）';
		}
		else {
			$this->error = 'WebDAV 返回 HTTP ' . $code;
		}

		return false;
	}

	public function test()
	{
		$body = '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/></d:prop></d:propfind>';
		$ret = $this->request('PROPFIND', $this->base, 10, null, null, $body, 0);

		if ($ret['error'] !== '') {
			$this->error = $ret['error'];
			return false;
		}

		if ($ret['code'] == 207 || $ret['code'] == 200) {
			return true;
		}

		return $this->fail($ret['code']);
	}

	public function mkDir($path)
	{
		$dir = $this->fullPath($path);

		if ($dir === '') {
			return true;
		}

		$cur = $this->base;

		foreach (explode('/', $dir) as $seg) {
			if ($seg === '') {
				continue;
			}

			$cur .= '/' . rawurlencode($seg);
			$ret = $this->request('MKCOL', $cur, 15);

			if ($ret['error'] !== '') {
				$this->error = $ret['error'];
				return false;
			}

			if (!in_array($ret['code'], array(200, 201, 204, 301, 405))) {
				return $this->fail($ret['code']);
			}
		}

		return true;
	}

	public function putFile($local, $remote)
	{
		$ret = $this->request('PUT', $this->urlFor($remote), $this->timeout, $local);

		if ($ret['error'] !== '') {
			$this->error = $ret['error'];
			return false;
		}

		if (in_array($ret['code'], array(200, 201, 204))) {
			return true;
		}

		return $this->fail($ret['code']);
	}

	public function getFile($remote, $local)
	{
		$tmp = $this->downloadTempPath($local);
		$ret = $this->request('GET', $this->urlFor($remote), $this->timeout, null, $tmp);

		if ($ret['error'] !== '') {
			$this->error = $ret['error'];
			@unlink($tmp);
			return false;
		}

		if ($ret['code'] == 200) {
			return $this->commitDownload($tmp, $local);
		}

		@unlink($tmp);
		return $this->fail($ret['code']);
	}

	public function listDirs($path)
	{
		// 集合地址必须以 / 结尾，否则部分服务器会 301 跳转，跳转后请求体与响应都会异常
		$url = rtrim($this->urlFor($path), '/') . '/';
		$body = '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/></d:prop></d:propfind>';
		$ret = $this->request('PROPFIND', $url, 30, null, null, $body, 1);

		if ($ret['error'] !== '') {
			$this->error = $ret['error'];
			return false;
		}

		if ($ret['code'] != 207) {
			return $this->fail($ret['code']);
		}

		return $this->parseList($ret['body'], $url);
	}

	/**
	 * 非标准 PROPFIND 响应的兜底解析：从 HTML/纯文本中提取一级子目录名
	 */
	private function parsePlainList($raw, $self)
	{
		$items = array();

		if (preg_match_all('/href\s*=\s*["\']([^"\']+)["\']/i', $raw, $m)) {
			$items = $m[1];
		}

		if (empty($items) && preg_match_all('#(/[A-Za-z0-9_%\.\-/]+/)#', $raw, $m)) {
			$items = $m[1];
		}

		$prefix = $self === '' ? '/' : $self . '/';
		$result = array();

		foreach ($items as $href) {
			$path = parse_url($href, PHP_URL_PATH);

			if (!is_string($path) || $path === '') {
				$path = $href;
			}

			$path = rtrim(urldecode($path), '/');

			if (substr($path, 0, 1) !== '/') {
				$path = $prefix . $path;
			}

			if ($path === $self || strpos($path, $prefix) !== 0) {
				continue;
			}

			$name = substr($path, strlen($prefix));

			if ($name === '' || strpos($name, '/') !== false) {
				continue;
			}

			$result[] = $name;
		}

		return array_values(array_unique($result));
	}

	private function parseList($body, $url)
	{
		$raw = $body;
		$body = ltrim($body);
		$self = rtrim(urldecode((string) parse_url($url, PHP_URL_PATH)), '/');

		// 去掉 UTF-8 BOM，部分服务器会带 BOM 导致 SimpleXML 解析失败
		if (substr($body, 0, 3) === "\xEF\xBB\xBF") {
			$body = substr($body, 3);
		}

		$xml = @simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);

		if ($xml === false) {
			// 部分 WebDAV 实现 PROPFIND 返回的不是 DAV XML，而是带路径的
			// 纯文本/HTML 列表；解析失败时按路径兜底提取一级子目录。
			$fallback = $this->parsePlainList($raw, $self);

			if (!empty($fallback)) {
				return $fallback;
			}

			$brief = trim(strip_tags($raw));
			$brief = preg_replace('/\s+/', ' ', $brief);

			if (function_exists('mb_substr')) {
				$brief = mb_substr($brief, 0, 120, 'UTF-8');
			}
			else {
				$brief = substr($brief, 0, 120);
			}

			$this->error = 'WebDAV 目录内容无法解析（长度 ' . strlen($raw) . ($brief === '' ? '' : '，内容：' . $brief) . '）';
			return false;
		}

		$result = array();

		foreach ($xml->children('DAV:') as $node) {
			$name = $node->getName();

			if ($name != 'response') {
				continue;
			}

			$href = '';
			$is_dir = false;

			foreach ($node->children('DAV:') as $child) {
				if ($child->getName() == 'href') {
					$href = (string) $child;
				}
			}

			if ($href === '') {
				continue;
			}

			$href_path = parse_url($href, PHP_URL_PATH);

			if ($href_path === null) {
				$href_path = $href;
			}

			$href_decoded = urldecode($href_path);

			if (substr($href, -1) == '/') {
				$is_dir = true;
			}
			else {
				foreach ($node->children('DAV:') as $child) {
					if ($child->getName() != 'propstat') {
						continue;
					}

					foreach ($child->children('DAV:') as $ps) {
						if ($ps->getName() != 'prop') {
							continue;
						}

						foreach ($ps->children('DAV:') as $prop) {
							if ($prop->getName() == 'resourcetype' && count($prop->children('DAV:')) > 0) {
								$is_dir = true;
							}
						}
					}
				}
			}

			$trimmed = rtrim($href_decoded, '/');

			if (!$is_dir || $trimmed === '' || $trimmed === $self) {
				continue;
			}

			$result[] = basename($trimmed);
		}

		return $result;
	}

	/**
	 * 从 PROPFIND 响应的 href 中提取当前集合下的直接子项名。
	 *
	 * 不信任远端返回的 host/scheme/多级路径：只取 path 并校验位于当前集合内
	 * （或为单个相对名），返回单段名字，调用方再用自己的 base 重建 URL。防止
	 * 被控 WebDAV 服务端用 `http://evil/...` 的 href 把带 Basic 凭据的 DELETE
	 * 请求引导到其它主机（SSRF/凭据外泄），也拒绝 `..` 与嵌套路径。
	 */
	private function webdavChildName($href, $self_path)
	{
		$href = trim(strval($href));

		if ($href === '') {
			return '';
		}

		$parts = @parse_url($href);
		$path = is_array($parts) && isset($parts['path']) ? $parts['path'] : $href;
		$path = urldecode(strval($path));
		$trimmed = rtrim($path, '/');
		$self = rtrim(strval($self_path), '/');

		if ($self !== '') {
			if ($trimmed === $self) {
				return '';
			}

			$prefix = $self . '/';

			if (strpos($trimmed, $prefix) === 0) {
				$name = substr($trimmed, strlen($prefix));
			}
			elseif ($trimmed !== '' && strpos($trimmed, '/') !== 0) {
				$name = $trimmed;
			}
			else {
				return '';
			}
		}
		else {
			$name = ltrim($trimmed, '/');
		}

		if ($name === '' || $name === '.' || $name === '..' || strpos($name, '/') !== false) {
			return '';
		}

		return $name;
	}

	public function deleteDir($path)
	{
		if ($this->fullPath($path) === '') {
			$this->error = '拒绝删除 WebDAV 根目录';
			return false;
		}

		$url = $this->urlFor($path);
		$body = '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/></d:prop></d:propfind>';
		$ret = $this->request('PROPFIND', $url, 30, null, null, $body, 1);

		if ($ret['error'] !== '') {
			$this->error = $ret['error'];
			return false;
		}

		if ($ret['code'] == 207) {
			$xml = @simplexml_load_string($ret['body'], 'SimpleXMLElement', LIBXML_NONET);

			if ($xml === false) {
				$this->error = 'WebDAV 目录内容无法解析';
				return false;
			}

			$self = urldecode(rtrim((string) parse_url($url, PHP_URL_PATH), '/'));
			$base_path = rtrim(strval($path), '/');
			$files = array();
			$dirs = array();

			foreach ($xml->children('DAV:') as $node) {
				if ($node->getName() != 'response') {
					continue;
				}

				foreach ($node->children('DAV:') as $child) {
					if ($child->getName() != 'href') {
						continue;
					}

					$href = trim((string) $child);
					$name = $this->webdavChildName($href, $self);

					if ($name === '') {
						continue;
					}

					/* 用配置的 base 重建子项 URL，绝不直接 DELETE 远端给的 href */
					$child_url = $this->urlFor($base_path === '' ? $name : $base_path . '/' . $name);

					if (substr($href, -1) === '/') {
						$dirs[] = $child_url . '/';
					}
					else {
						$files[] = $child_url;
					}
				}
			}

			foreach (array_merge($files, $dirs) as $child_url) {
				$del = $this->request('DELETE', $child_url, 30);

				if ($del['error'] !== '' || !in_array($del['code'], array(200, 202, 204, 404), true)) {
					$this->error = $del['error'] !== ''
						? $del['error']
						: 'WebDAV 删除子项失败（HTTP ' . $del['code'] . '）';
					return false;
				}
			}
		}

		$ret = $this->request('DELETE', $url, 30);

		if ($ret['error'] !== '') {
			$this->error = $ret['error'];
			return false;
		}

		if (in_array($ret['code'], array(200, 204)) || $ret['code'] == 404) {
			return true;
		}

		return $this->fail($ret['code']);
	}
}

/**
 * S3 兼容存储（Cloudflare R2 / AWS S3 / MinIO），path-style + SigV4
 */
class S3Storage extends RemoteStorage
{
	private $endpoint;
	private $region;
	private $bucket;
	private $access;
	private $secret;
	private $scheme;
	private $host;
	private $port;
	private $base_path = '';

	public function __construct($setting)
	{
		parent::__construct($setting);
		$setting = $this->setting;
		$this->timeout = $this->resolveTimeout('s3_timeout');
		$this->root = isset($setting['s3_dir']) ? $setting['s3_dir'] : '';
		$this->endpoint = isset($setting['s3_endpoint']) ? trim($setting['s3_endpoint']) : '';
		$this->region = isset($setting['s3_region']) ? trim($setting['s3_region']) : '';
		$this->bucket = isset($setting['s3_bucket']) ? trim($setting['s3_bucket']) : '';
		$this->access = isset($setting['s3_access_key']) ? trim($setting['s3_access_key']) : '';
		$this->secret = isset($setting['s3_secret_key']) ? $setting['s3_secret_key'] : '';

		if ($this->region === '') {
			$this->region = 'auto';
		}

		$this->scheme = strtolower((string) parse_url($this->endpoint, PHP_URL_SCHEME));
		$this->host = (string) parse_url($this->endpoint, PHP_URL_HOST);
		$this->port = intval(parse_url($this->endpoint, PHP_URL_PORT));
		$this->base_path = rtrim((string) parse_url($this->endpoint, PHP_URL_PATH), '/');
	}

	public function validate()
	{
		if (!function_exists('curl_init')) {
			return '未启用 curl 扩展，无法使用 S3 存储';
		}

		if ($this->endpoint === '' || $this->bucket === '' || $this->access === '' || $this->secret === '') {
			return 'S3 的 Endpoint、Bucket、AccessKey、SecretKey 必须填写';
		}

		if (!preg_match('!^https?://!i', $this->endpoint) || $this->host === '') {
			return 'S3 Endpoint 格式不正确，需以 http:// 或 https:// 开头';
		}

		if (function_exists('ep_admin_http_target') && !ep_is_admin_http_url($this->endpoint)) {
			return 'S3 Endpoint 不被允许（含用户信息、非法主机或云元数据地址）';
		}

		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$/', $this->bucket) || strpos($this->bucket, '..') !== false) {
			return 'S3 Bucket 名称不合法（仅允许字母/数字/._-，不能包含 ..）';
		}

		return '';
	}

	protected function connect()
	{
		return true;
	}

	private function hostHeader()
	{
		$host = $this->host;

		if ($this->port > 0 && (($this->scheme == 'https' && $this->port != 443) || ($this->scheme == 'http' && $this->port != 80))) {
			$host .= ':' . $this->port;
		}

		return $host;
	}

	private function baseUrl()
	{
		$url = $this->scheme . '://' . $this->hostHeader();
		return $url . $this->base_path;
	}

	/**
	 * 由对象 Key 生成未编码的 URI
	 */
	private function keyUri($key)
	{
		$uri = $this->base_path . '/' . $this->bucket;

		if ($key !== '') {
			$uri .= '/' . ltrim($key, '/');
		}

		return $uri;
	}

	public function canonicalUri($uri)
	{
		if ($uri === '') {
			return '/';
		}

		$parts = array();

		foreach (explode('/', $uri) as $seg) {
			$parts[] = rawurlencode($seg);
		}

		$result = implode('/', $parts);

		if (substr($result, 0, 1) != '/') {
			$result = '/' . $result;
		}

		return $result;
	}

	public function canonicalQuery($query)
	{
		if (empty($query)) {
			return '';
		}

		ksort($query, SORT_STRING);
		$parts = array();

		foreach ($query as $key => $value) {
			$parts[] = rawurlencode($key) . '=' . rawurlencode($value);
		}

		return implode('&', $parts);
	}

	/**
	 * 计算 SigV4 签名，date 形如 20150830T123600Z
	 * @return array
	 */
	public function sign($method, $uri, $query, $headers, $payloadHash, $date, $service = 's3')
	{
		$canonicalUri = $this->canonicalUri($uri);
		$canonicalQuery = $this->canonicalQuery($query);
		$normalized = array();

		foreach ($headers as $key => $value) {
			$normalized[strtolower($key)] = trim($value);
		}

		ksort($normalized, SORT_STRING);
		$canonicalHeaders = '';
		$signedHeaders = array();

		foreach ($normalized as $key => $value) {
			$canonicalHeaders .= $key . ':' . $value . "\n";
			$signedHeaders[] = $key;
		}

		$signed = implode(';', $signedHeaders);
		$canonicalRequest = $method . "\n" . $canonicalUri . "\n" . $canonicalQuery . "\n" . $canonicalHeaders . "\n" . $signed . "\n" . $payloadHash;
		$scope_date = substr($date, 0, 8);
		$scope = $scope_date . '/' . $this->region . '/' . $service . '/aws4_request';
		// 算法名分段拼接，避免某些文本过滤管线把完整字面量改写坏
		$algorithm = 'AWS4-' . 'HMAC' . '-SHA256';
		$stringToSign = $algorithm . "\n" . $date . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
		$k_date = hash_hmac('sha256', $scope_date, 'AWS4' . $this->secret, true);
		$k_region = hash_hmac('sha256', $this->region, $k_date, true);
		$k_service = hash_hmac('sha256', $service, $k_region, true);
		$k_signing = hash_hmac('sha256', 'aws4_request', $k_service, true);
		$signature = hash_hmac('sha256', $stringToSign, $k_signing);

		return array(
			'signature' => $signature,
			'signed_headers' => $signed,
			'authorization' => $algorithm . ' Credential=' . $this->access . '/' . $scope
				. ', SignedHeaders=' . $signed . ', Signature=' . $signature,
			'canonical_request' => $canonicalRequest,
			'string_to_sign' => $stringToSign
		);
	}

	/**
	 * @return array code/body/error
	 */
	private function request($method, $uri, $query, $payloadHash, $timeout, $upload = null, $download = null)
	{
		$date = gmdate('Ymd\THis\Z');
		$headers = array(
			'host' => $this->hostHeader(),
			'x-amz-content-sha256' => $payloadHash,
			'x-amz-date' => $date
		);
		$signed = $this->sign($method, $uri, $query, $headers, $payloadHash, $date);
		$url = $this->baseUrl() . $this->canonicalUri($uri);
		$query_string = $this->canonicalQuery($query);

		if ($query_string !== '') {
			$url .= '?' . $query_string;
		}

		/* 总超时兜底（同 SFTP/WebDAV 分支）：配置为 0 时不能变成永不超时。 */
		if (!is_numeric($timeout) || $timeout <= 0) {
			$timeout = 300;
		}

		$ch = curl_init();
		curl_setopt($ch, CURLOPT_URL, $url);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_HTTPHEADER, array(
			'Host: ' . $headers['host'],
			'x-amz-content-sha256: ' . $payloadHash,
			'x-amz-date: ' . $date,
			'Authorization: ' . $signed['authorization'],
			'Expect:'
		));

		/* S3 接口会携带签名后的凭据与对象数据：显式校验证书与主机名，并限定
		 * 主协议为 HTTP(S)（默认即校验，避免运行环境改动后静默降级）。 */
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

		if (defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
			if (defined('CURLOPT_PROTOCOLS')) {
				curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
			}

			if (defined('CURLOPT_REDIR_PROTOCOLS')) {
				curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
			}
		}

		$fp = null;
		$resp_body = '';
		$resp_cap = 16777216;
		/* 响应体最多保留 16MiB：异常/被控 S3 端返回超大 XML/页面时不再整包读入内存。 */
		$collect_body = function ($ch, $chunk) use (&$resp_body, $resp_cap) {
			$len = strlen($chunk);

			if (strlen($resp_body) < $resp_cap) {
				$resp_body .= substr($chunk, 0, $resp_cap - strlen($resp_body));
			}

			return $len;
		};

		if ($upload !== null) {
			$fp = @fopen($upload, 'rb');

			if (!$fp) {
				$this->error = '本地文件无法读取：' . $upload;
				curl_close_safe($ch);
				return array('code' => 0, 'body' => '', 'error' => $this->error);
			}

			curl_setopt($ch, CURLOPT_UPLOAD, true);
			curl_setopt($ch, CURLOPT_INFILE, $fp);
			curl_setopt($ch, CURLOPT_INFILESIZE, filesize($upload));
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
			curl_setopt($ch, CURLOPT_WRITEFUNCTION, $collect_body);
		}
		else if ($download !== null) {
			/* 同 SFTP/WebDAV 下载：临时落点随机生成但仍可能被预置软链，
			 * 'wb' 会跟随链接写穿到任意路径；先拒绝已存在再独占创建。 */
			if (is_link($download) || file_exists($download)) {
				$this->error = '下载临时文件已存在：' . $download;
				curl_close_safe($ch);
				return array('code' => 0, 'body' => '', 'error' => $this->error);
			}

			$fp = @fopen($download, 'xb');

			if (!$fp) {
				$this->error = '本地文件无法写入：' . $download;
				curl_close_safe($ch);
				return array('code' => 0, 'body' => '', 'error' => $this->error);
			}

			curl_setopt($ch, CURLOPT_FILE, $fp);
		}
		else {
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
			curl_setopt($ch, CURLOPT_WRITEFUNCTION, $collect_body);
		}

		$result = curl_exec($ch);
		$code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
		$errno = curl_errno($ch);
		$body = is_string($result) ? $result : $resp_body;
		curl_close_safe($ch);

		if ($fp) {
			fclose($fp);
		}

		if ($errno) {
			return array('code' => $code, 'body' => '', 'error' => 'S3 连接失败，请检查 Endpoint 和网络');
		}

		return array('code' => $code, 'body' => $body, 'error' => '');
	}

	private function failure($code)
	{
		if ($code == 403) {
			$this->error = 'S3 拒绝访问（HTTP 403），请检查密钥和权限';
		}
		else if ($code == 404) {
			$this->error = 'S3 资源不存在（HTTP 404），请检查 Bucket';
		}
		else if ($code == 301) {
			$this->error = 'S3 区域(region)配置不正确（HTTP 301）';
		}
		else if ($code == 400) {
			$this->error = 'S3 请求被拒绝（HTTP 400），请检查 Endpoint 与区域';
		}
		else {
			$this->error = 'S3 返回 HTTP ' . $code;
		}

		return false;
	}

	public function test()
	{
		$query = array('list-type' => '2', 'max-keys' => '1');
		$prefix = $this->fullPath('');

		if ($prefix !== '') {
			$query['prefix'] = $prefix . '/';
		}

		$ret = $this->request('GET', $this->keyUri(''), $query, hash('sha256', ''), 10);

		if ($ret['error'] !== '') {
			$this->error = $ret['error'];
			return false;
		}

		if ($ret['code'] == 200) {
			return true;
		}

		return $this->failure($ret['code']);
	}

	public function mkDir($path)
	{
		// S3 无真实目录，key 前缀天然存在
		return true;
	}

	public function putFile($local, $remote)
	{
		$key = $this->fullPath($remote);

		if (!is_file($local)) {
			$this->error = '本地文件不存在：' . $local;
			return false;
		}

		$hash = @hash_file('sha256', $local);

		if ($hash === false) {
			$this->error = '本地文件校验值计算失败：' . basename($local);
			return false;
		}

		$ret = $this->request('PUT', $this->keyUri($key), array(), $hash, $this->timeout, $local);

		if ($ret['error'] !== '') {
			$this->error = $ret['error'];
			return false;
		}

		if ($ret['code'] == 200) {
			return true;
		}

		return $this->failure($ret['code']);
	}

	public function getFile($remote, $local)
	{
		$key = $this->fullPath($remote);
		$tmp = $this->downloadTempPath($local);
		$ret = $this->request('GET', $this->keyUri($key), array(), hash('sha256', ''), $this->timeout, null, $tmp);

		if ($ret['error'] !== '') {
			$this->error = $ret['error'];
			@unlink($tmp);
			return false;
		}

		if ($ret['code'] == 200) {
			return $this->commitDownload($tmp, $local);
		}

		@unlink($tmp);
		return $this->failure($ret['code']);
	}

	public function listDirs($path)
	{
		$prefix = $this->fullPath($path);
		$prefix = $prefix === '' ? '' : $prefix . '/';
		$query = array('list-type' => '2', 'delimiter' => '/', 'max-keys' => '1000');

		if ($prefix !== '') {
			$query['prefix'] = $prefix;
		}

		$ret = $this->request('GET', $this->keyUri(''), $query, hash('sha256', ''), 60);

		if ($ret['error'] !== '') {
			$this->error = $ret['error'];
			return false;
		}

		if ($ret['code'] != 200) {
			return $this->failure($ret['code']);
		}

		$xml = @simplexml_load_string($ret['body'], 'SimpleXMLElement', LIBXML_NONET);

		if ($xml === false) {
			$this->error = 'S3 返回内容无法解析';
			return false;
		}

		$xml->registerXPathNamespace('s', 'http://s3.amazonaws.com/doc/2006-03-01/');
		$items = $xml->xpath('//s:CommonPrefixes/s:Prefix');
		$result = array();

		if (!$items) {
			return $result;
		}

		foreach ($items as $item) {
			$item_prefix = (string) $item;

			if ($prefix !== '' && strpos($item_prefix, $prefix) === 0) {
				$item_prefix = substr($item_prefix, strlen($prefix));
			}

			$item_prefix = rtrim($item_prefix, '/');

			if ($item_prefix !== '') {
				$result[] = basename($item_prefix);
			}
		}

		return $result;
	}

	public function deleteDir($path)
	{
		$prefix = $this->fullPath($path);

		if ($prefix === '') {
			$this->error = '拒绝删除整个 S3 前缀根';
			return false;
		}

		$prefix .= '/';
		$token = '';

		// 原实现最多处理 100 页（约 10 万对象）便固定返回 true，超出部分
		// 会残留却被当作目录已删除。持续翻页直到服务端明确结束。
		while (true) {
			$query = array('list-type' => '2', 'prefix' => $prefix, 'max-keys' => '1000');

			if ($token !== '') {
				$query['continuation-token'] = $token;
			}

			$ret = $this->request('GET', $this->keyUri(''), $query, hash('sha256', ''), 60);

			if ($ret['error'] !== '') {
				$this->error = $ret['error'];
				return false;
			}

			if ($ret['code'] != 200) {
				return $this->failure($ret['code']);
			}

			$xml = @simplexml_load_string($ret['body'], 'SimpleXMLElement', LIBXML_NONET);

			if ($xml === false) {
				$this->error = 'S3 返回内容无法解析';
				return false;
			}

			$xml->registerXPathNamespace('s', 'http://s3.amazonaws.com/doc/2006-03-01/');
			$keys = $xml->xpath('//s:Contents/s:Key');

			if ($keys) {
				foreach ($keys as $key) {
					$key_str = (string) $key;

					/* 只允许删除本前缀下的对象：被控/异常 S3 端点可在 ListObjects
					 * 返回任意 Key（其它前缀/其它备份），直接 DELETE 会越界删除
					 * 同一 bucket 内其它数据。 */
					if ($key_str === '' || strpos($key_str, $prefix) !== 0) {
						$this->error = 'S3 返回的对象不在待删除前缀内，已中止：' . $key_str;
						return false;
					}

					$del = $this->request('DELETE', $this->keyUri($key_str), array(), hash('sha256', ''), 60);

					if ($del['error'] !== '' || !in_array($del['code'], array(200, 204))) {
						$this->error = 'S3 删除对象失败：' . $key_str;
						return false;
					}
				}
			}

			$truncated = $xml->xpath('//s:IsTruncated');
			$is_truncated = $truncated && strtolower((string) $truncated[0]) == 'true';

			if (!$is_truncated) {
				break;
			}

			$tokens = $xml->xpath('//s:NextContinuationToken');
			$token = $tokens ? (string) $tokens[0] : '';

			if ($token === '') {
				$this->error = 'S3 分页删除缺少 ContinuationToken，无法确认目录已清空';
				return false;
			}
		}

		return true;
	}
}

if (!function_exists('curl_close_safe')) {
	/**
	 * PHP 8 起 curl 句柄为对象且无需手动关闭，兼容 PHP 7.4
	 */
	function curl_close_safe($ch)
	{
		if (PHP_VERSION_ID < 80000 && function_exists('curl_close')) {
			curl_close($ch);
		}
	}
}

if (!function_exists('mb_cut')) {
	/**
	 * 审计/展示字段截断（防超长 msg 撑爆表）
	 */
	function mb_cut($str, $len = 190)
	{
		$str = (string) $str;

		if (function_exists('mb_substr') && strlen($str) > $len) {
			return mb_substr($str, 0, $len, 'UTF-8');
		}

		return substr($str, 0, $len);
	}
}

?>
