<?php
class FileAccess
{
	private $vhost;
	private $doc_root;
	private $pdo;

	/**
	 * 站点权限库（access.xml.db）的安全落点。
	 *
	 * 该文件位于站点 doc_root 内，而 doc_root 对该站点用户完全可写：站点用户
	 * 可以删掉面板建好的库，再把同名路径换成一个指向任意 SQLite 文件的软链
	 * （其它租户的 access.xml.db、root 级库……）。面板以 root 打开后紧接着执行
	 * CREATE TABLE / DELETE / INSERT，等于靠一条租户可控的软链换到了 root 对
	 * 任意 SQLite 库的写权限：既能把别人的文件权限表整表清空（跨租户破坏），
	 * 也能往 root 库里写表。
	 *
	 * 因此落点必须满足：doc_root 为绝对路径、无反斜杠/NUL/`..`；库文件存在时
	 * 必须是普通文件（不是软链、目录、FIFO、设备），且 realpath 之后仍在该
	 * 站点目录内。任一条件不满足返回空串，调用方按「无权限库」降级，绝不打开。
	 *
	 * @param mixed $doc_root
	 * @return string 可安全打开的库路径；不安全返回空串
	 */
	public static function safeDbFile($doc_root)
	{
		$base = is_scalar($doc_root) ? rtrim(strval($doc_root), '/') : '';

		if ($base === '' || $base[0] !== '/' || strpos($base, "\0") !== false
			|| strpos($base, '\\') !== false || preg_match('#(^|/)\.\.(/|$)#', $base)) {
			return '';
		}

		$real = realpath($base);

		if ($real === false || !is_dir($real)) {
			return '';
		}

		$db = $base . '/access.xml.db';

		/* 必须在 file_exists()/is_file() 之前判定：这两个函数都会跟随软链，
		 * 软链指向的普通文件会被当成「合法的库」放行。 */
		if (is_link($db)) {
			return '';
		}

		if (file_exists($db)) {
			if (!is_file($db)) {
				return '';
			}

			$db_real = realpath($db);

			if ($db_real === false || strpos($db_real, $real . '/') !== 0) {
				return '';
			}

			$db = $db_real;
		}

		return $db;
	}

	public function __construct($is_write = true)
	{
		$user = $GLOBALS['user'];
		$this->doc_root = isset($user['doc_root']) ? $user['doc_root'] : '';

		if (!$this->doc_root) {
			exit('doc_root is missing');
		}

		$this->vhost = isset($user['name']) ? $user['name'] : '';
		load_lib('pub:access');
		$db = self::safeDbFile($this->doc_root);

		/* 站点把 access.xml.db 换成软链（或目录/FIFO）时按「无权限库」降级：
		 * 后续 add()/del()/sync() 因 $this->pdo 为空直接返回，文件管理器继续
		 * 可用，只是不再读写站点权限表。 */
		if ($db === '') {
			$this->pdo = null;
			return NULL;
		}

		$exsit = file_exists($db);
		if (!$exsit && !$is_write) {
			$this->pdo = null;
			return NULL;
		}

		$dsn = 'sqlite:' . $db;

		/* access.xml.db 位于站点目录内，站点用户可 chmod/改坏它。PDO 打开
		 * 失败会抛 PDOException，面板以 root 运行时报 500；这里降级为
		 * 「无权限库」继续浏览文件，不因为一个统计库拖垮整个文件管理器。 */
		try {
			$this->pdo = new PDO($dsn);
			/* 本类所有 query/prepare 都按「失败返回 false」判错（$stmt === false /
			 * is_object($result)）。PHP 8 默认 ERRMODE_EXCEPTION 下，站点用户把
			 * access.xml.db 清空/写坏（文件仍存在，不会走上面的打开失败分支）后，
			 * 查询会抛 PDOException 把文件管理器整页打成 500。显式改为静默模式，
			 * 缺表/坏库时按无权限库降级。 */
			$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
			// 文件管理器与站点同步会并发读写 access.xml.db，退避 5s 避免瞬时锁失败。
			$this->pdo->exec('PRAGMA busy_timeout = 5000');
		}
		catch (Exception $e) {
			$this->pdo = null;
			error_log('NextPanel: 无法打开文件权限库 ' . $db . ': ' . $e->getMessage());
			return NULL;
		}

		if (!$exsit) {
			$this->init();
		}
	}

	public function list_files()
	{
		if ($this->pdo == null) {
			return null;
		}

		$sql = 'SELECT file,action FROM file_access';
		$result = $this->pdo->query($sql);

		if (!$result) {
			return null;
		}

		$rows = $result->fetchAll(PDO::FETCH_ASSOC);
		/* 表为空时 $files 从未赋值，return 会读取未定义变量（PHP 8 告警）
		 * 并返回 null，调用方按数组使用会再触发一次告警。 */
		$files = array();

		foreach ($rows as $row) {
			$files[$row['file']] = $row['action'];
		}

		return $files;
	}

	/* kangle 3.5.21 写 XML 单引号属性时不转义引号与尖括号。 */
	private function validXmlAttribute($value)
	{
		return is_string($value) && !preg_match('/[\'"<>&\x00-\x1F\x7F]/', $value);
	}

	/**
	 * 文件权限动作与路径最终进入 chain name、mark_auth/acl_src、acl_file/acl_dir
	 * 的 XML 属性，必须在入库前拒绝可闭合属性的值；认证正则保留 ^()|$ 与
	 * 反斜杠，IP 列表逐项按 IPv4/IPv6/CIDR 校验。
	 */
	private function validAction($action)
	{
		if (!is_string($action)) {
			return false;
		}

		if ($action === 'deny' || $action === 'static') {
			return true;
		}

		if (strncasecmp($action, 'auth:', 5) === 0) {
			$require = substr($action, 5);
			return strlen($require) <= 512 && $this->validXmlAttribute($require);
		}

		if (strncasecmp($action, 'ip:', 3) !== 0) {
			return false;
		}

		$list = substr($action, 3);

		if ($list === '') {
			return false;
		}

		$ips = explode(',', $list);

		if (count($ips) > 100) {
			return false;
		}

		foreach ($ips as $ip) {
			if (!apicall('whitelist', 'validateIp', array($ip))) {
				return false;
			}
		}

		return true;
	}

	public function add($file, $is_dir, $action)
	{
		if (!$this->pdo || !$this->validAction($action)
			|| $file === '' || !$this->validXmlAttribute($file)) {
			return false;
		}

		$this->del($file);
		/* 文件名与动作都来自站点用户的请求（file / auth 用户名 / ip），
		 * 用预处理绑定参数，避免单引号闭合 SQL。站点用户虽可改写自己的
		 * access.xml.db，但请求级注入会直接 500 且绕过后续校验，必须堵住。 */
		$stmt = $this->pdo->prepare('INSERT INTO file_access (file,is_dir,action) VALUES (?,?,?)');

		if ($stmt === false) {
			return false;
		}

		$result = $stmt->execute(array($file, intval($is_dir), $action));
		$this->sync_access($is_dir, $action);
		return $result;
	}

	public function del($file)
	{
		if (!$this->pdo) {
			return false;
		}

		$stmt = $this->pdo->prepare('SELECT is_dir,action FROM file_access WHERE file=?');

		if ($stmt === false || !$stmt->execute(array($file))) {
			return false;
		}

		$rs = $stmt->fetch(PDO::FETCH_ASSOC);

		if (!$rs) {
			return false;
		}

		$stmt = $this->pdo->prepare('DELETE FROM file_access WHERE file=?');

		if ($stmt === false) {
			return false;
		}

		$result = $stmt->execute(array($file));
		$this->sync_access($rs['is_dir'], $rs['action']);
		return $result;
	}

	public function sync_access($is_dir, $action)
	{
		/* access.xml.db 位于站点可写目录，入口校验不能替代这里的渲染边界；
		 * 历史残留或被直接篡改的 action 同样不得进入 root 读取的 XML。 */
		if (!$this->pdo || !$this->validAction($action)
			|| !$this->validXmlAttribute($this->doc_root)) {
			return false;
		}

		$is_dir = intval($is_dir);
		$stmt = $this->pdo->prepare('SELECT file FROM file_access WHERE is_dir=? AND action=?');
		$result = ($stmt !== false && $stmt->execute(array($is_dir, $action))) ? $stmt : false;
		$chain_name = $action . $is_dir;
		$access = new Access($this->vhost, 'response');

		if (!$result) {
			$access->delChainByName(FILE_ACCESS_TABLE, $chain_name);
			return false;
		}

		$rows = $result->fetchAll(PDO::FETCH_ASSOC);

		if (count($rows) == 0) {
			$access->delChainByName(FILE_ACCESS_TABLE, $chain_name);
			return true;
		}

		$arr = array('name' => $chain_name);
		$file = '';

		foreach ($rows as $row) {
			/* access.xml.db 位于站点目录内，站点用户可直接改写。这里再次归一化
			 * 每条记录：弹掉 '..' 并拒绝 XML 属性字符，避免被篡改的库把 ACL
			 * 指向站点外，或闭合 acl_file/acl_dir 的 v 属性注入新链。 */
			$rel = strval($row['file']);

			if (!$this->validXmlAttribute($rel)) {
				continue;
			}

			// 记录为 '/' 表示整站；trimdir('/') 返回空串，需单独保留
			if ($rel === '/') {
				$file .= '|' . $this->doc_root;
				continue;
			}

			$rel = trimdir($rel);

			if ($rel === '') {
				continue;
			}

			$file .= '|' . $this->doc_root . $rel;
		}

		// 所有记录均非法时失败关闭，不能写入空 ACL 或沿用攻击者构造的路径。
		if ($file === '') {
			return false;
		}

		if ($is_dir) {
			$models['acl_dir'] = array('v' => $file);
		}
		else {
			$models['acl_file'] = array('v' => $file);
		}

		if ($action == 'deny') {
			$arr['action'] = 'deny';
		}
		else if ($action == 'static') {
			$arr['action'] = 'continue';
			$models['mark_extend_flag'] = array('no_extend' => 1);
		}
		else if (strncasecmp($action, 'auth:', 5) == 0) {
			$arr['action'] = 'continue';
			$require = substr($action, 5);

			if (0 < strlen($require)) {
				$require = '~' . $require;
			}
			else {
				$require = '*';
			}

			$models['mark_auth'] = array('realm' => 'kangle', 'file' => apicall('httpauth', 'getFileName', array($this->vhost)), 'failed_deny' => 0, 'require' => $require, 'auth_type' => 'Basic', 'crypt_type' => 'smd5');
			$models['mark_cache_control'] = array('must_revalidate' => 1);
		}
		else if (strncasecmp($action, 'ip:', 3) == 0) {
			$arr['action'] = 'deny';
			$ips = explode(',', substr($action, 3));

			foreach ($ips as $ip) {
				$models['acl_src'][] = array('ip' => $ip, 'revers' => 1);
			}

			$models['mark_cache_control'] = array('must_revalidate' => 1);
		}
		else {
			return false;
		}

		return $access->editChain(FILE_ACCESS_TABLE, $arr, $models);
	}

	public function sync()
	{
		$this->init_access();

		if (!$this->pdo) {
			return false;
		}

		$sql = 'SELECT is_dir,action FROM file_access group by is_dir,action';
		$result = $this->pdo->query($sql);

		if (is_object($result)) {
			$actions = $result->fetchAll(PDO::FETCH_ASSOC);

			foreach ($actions as $action) {
				$this->sync_access($action['is_dir'], $action['action']);
			}
		}
	}

	private function init()
	{
		$this->init_access();
		$init_sql = array("CREATE TABLE [file_access] (\r\n\t\t\t\t[file] text  NULL,\r\n\t\t\t\t[is_dir] INTEGER  NULL,\r\n\t\t\t\t[action] text  NULL,\r\n\t\t\t\tPRIMARY KEY ([file])\r\n\t\t);");

		foreach ($init_sql as $sql) {
			$this->pdo->exec($sql);
		}

		return true;
	}

	private function init_access()
	{
		$access = new Access($this->vhost, 'response');
		$access->addTable('POSTMAP');
		$access->addTable(FILE_ACCESS_TABLE);
		$access->emptyTable(FILE_ACCESS_TABLE);
		$access->editChain('POSTMAP', array('action' => 'table:' . FILE_ACCESS_TABLE, 'name' => 'file_access'));
	}
}

function mycopydir($src, $dst, &$count)
{
	// 复制落点本身也不能是软链接；顶层检查之外，递归目标仍需逐层拦截。
	if (is_link($dst)) {
		return false;
	}

	$rd = opendir($src);

	if (!$rd) {
		return false;
	}

	$ok = true;

	while (($file = readdir($rd)) !== false) {
		if ($file == '.' || $file == '..') {
			continue;
		}

		$src_file = $src . '/' . $file;

		// 不跟随符号链接：copy() 会读取链接目标内容，站点用户可预置
		// link -> /etc/shadow 把目标内容复制到自己的可读目录。
		if (is_link($src_file)) {
			continue;
		}

		if (is_dir($src_file)) {
			$dst_dir = $dst . '/' . $file;

			if (is_link($dst_dir)) {
				$ok = false;
				continue;
			}

			// mkdir 失败（权限/磁盘）时继续递归只会让所有子项都失败，
			// 原实现忽略返回值并最终仍报告复制成功。
			if (!is_dir($dst_dir) && !@mkdir($dst_dir) && !is_dir($dst_dir)) {
				$ok = false;
				continue;
			}

			if (!mycopydir($src_file, $dst_dir, $count)) {
				$ok = false;
			}
		}
		else {
			$dst_file = $dst . '/' . $file;

			// copy() 会跟随已有目标软链接并覆盖其指向的文件。
			if (is_link($dst_file)) {
				$ok = false;
				continue;
			}

			if (@copy($src_file, $dst_file)) {
				++$count;
			}
			else {
				$ok = false;
			}
		}
	}

	closedir($rd);

	if ($ok) {
		++$count;
	}

	return $ok;
}

function myrmdir($dir, &$count)
{
	$rd = opendir($dir);

	if (!$rd) {
		return false;
	}

	$ok = true;

	while (($file = readdir($rd)) !== false) {
		if ($file == '.' || $file == '..') {
			continue;
		}

		$file = $dir . '/' . $file;

		// 必须先判符号链接：is_dir() 会跟随链接，站点用户预置
		// evil -> /etc 时，面板（root）删除站点目录会递归清空 /etc。
		// 删除链接本身即可，绝不进入链接目标。
		if (is_link($file)) {
			if (@unlink($file)) {
				++$count;
			}
			else {
				$ok = false;
			}
		}
		else if (is_dir($file)) {
			// 子目录删除失败必须向上传播：原实现无条件返回 true，
			// 父目录 rmdir 失败（仍非空）也会被当成「已删除」。
			if (!myrmdir($file, $count)) {
				$ok = false;
			}
		}
		else {
			if (@unlink($file)) {
				++$count;
			}
			else {
				$ok = false;
			}
		}
	}

	closedir($rd);

	if (@rmdir($dir)) {
		++$count;
	}
	else {
		$ok = false;
	}

	return $ok;
}

function toutf8($str, $encoding = null)
{
	if($encoding == 'gbk'){
		return mb_convert_encoding($str, 'UTF-8', 'GBK');
	}
	return $str;
}

function tolocal($str, $encoding = null)
{
	if($encoding == 'gbk'){
		return mb_convert_encoding($str, 'GBK', 'UTF-8');
	}
	return $str;
}

function getfileicon($file)
{
	$exts = [
		'exe' => ['exe', 'com', 'apk', 'ipa', 'dmg', 'deb', 'rpm'],
		'zip' => ['zip', '7z', 'tar', 'gz', 'tgz', 'bz2', 'rar', 'iso', 'cab', 'xz'],
		'txt' => ['txt', 'ini', 'conf', 'md', 'log'],
		'image' => ['gif', 'jpg', 'jpeg', 'bmp', 'png', 'ico', 'tiff', 'tif', 'webp', 'heic']
	];
	$ext = strrchr($file, '.');

	// 无扩展名或扩展名不在映射表内（如 .php/.css/.js）时也必须给出确定值：
	// 旧实现只在命中时赋值 $file_type，随后 if (!$file_type) 会读取未定义变量，
	// PHP 8 下每个普通文件都触发一条告警，目录一多就把错误日志刷满。
	$file_type = 'unknown';

	if (!$ext) {
		return $file_type;
	}

	$ext = strtolower(substr($ext, 1));
	foreach($exts as $key=>$value){
		if(in_array($ext, $value)){
			$file_type = $key;
			break;
		}
	}

	return $file_type;
}

function ls($dir, $cwd, $file_access = null, $encoding = null, $limit = 0)
{
	$rd = @opendir($dir);

	if (!$rd) {
		return false;
	}

	$dirs = array();
	$files = array();
	$count = 0;

	while (($file = readdir($rd)) !== false) {
		if ($file == '.' || $file == '..') {
			continue;
		}

		/* 调用方只需要前 N 条时提前停止：大目录（数十万文件）先全量 stat +
		 * 逐个探测可写性会把 FPM worker 拖到超时/OOM，事后截断没有意义。 */
		if ($limit > 0 && $count >= $limit) {
			break;
		}

		++$count;

		$info = @stat($dir . '/' . $file);

		// stat 会跟随符号链接，损坏的链接返回 false。此时退回 lstat
		// （取链接自身信息）；两者都失败则跳过，避免 $info[2] 读取布尔下标。
		if ($info === false) {
			$info = @lstat($dir . '/' . $file);
		}

		if ($info === false) {
			continue;
		}

		if ($info[2] & S_IFDIR) {
			$type = 'folder';
		}
		else {
			$type = getfileicon($file);
		}

		$filename = toutf8($file, $encoding);
		$propty = '';

		if ($file_access) {
			/* 只有被单独设置过权限的文件才存在于映射表；直接取下标会让每个
			 * 未设置的条目都触发一条 "Undefined array key" 告警（PHP 8）。 */
			$key = $cwd . '/' . $filename;
			$propty = isset($file_access[$key]) ? $file_access[$key] : '';
		}

		$file_info = array('codename' => rawurlencode($filename), 'filename' => $filename, 'info' => $info, 'dir' => $info[2] & S_IFDIR, 'type' => $type, 'propty' => $propty);

		/* is_writable 只做权限检查，不会像 fopen('a+') 那样为每个目录创建
		 * 探测文件、为每个文件建立写句柄（大目录下等于双倍系统调用）。 */
		$file_info['writable'] = @is_writable($dir . '/' . $file) ? 1 : 0;

		if ($info[2] & S_IFDIR) {
			$dirs[] = $file_info;
		}
		else {
			$files[] = $file_info;
		}
	}

	closedir($rd);
	return array_merge($dirs, $files);
}

function splitdir($dir)
{
	// 必须用整段精确匹配：路径段解析统一收敛到 path_segments()（零依赖纯函数，
	// 由 tests/php/path_test.php 覆盖），此处仅为兼容旧调用方的薄封装。
	return path_segments($dir);
}

function unescape($str)
{
	preg_match_all('/%u.{4}|&#x.{4};|&#\\d+;|.+/sU', $str, $r);
	$ar = $r[0];

	foreach ($ar as $k => $v) {
		if (substr($v, 0, 2) == '%u') {
			$ar[$k] = mb_convert_encoding(pack('H4', substr($v, 0 - 4)), 'UTF-8', 'UCS-2');
		}
		else if (substr($v, 0, 3) == '&#x') {
			$ar[$k] = mb_convert_encoding(pack('H4', substr($v, 3, 0 - 1)), 'UTF-8', 'UCS-2');
		}
		else {
			if (substr($v, 0, 2) == '&#') {
				$ar[$k] = mb_convert_encoding(pack('n', substr($v, 2, 0 - 1)), 'UTF-8', 'UCS-2');
			}
		}
	}

	return join('', $ar);
}

function trimdir($dir)
{
	$ndir = splitdir($dir);
	$str = '';

	foreach ($ndir as $dir) {
		$str .= '/' . $dir;
	}

	return $str;
}

function addClip($clip)
{
	$_SESSION['webftp_clip'] = $clip;
}

function getClip()
{
	$clip = isset($_SESSION['webftp_clip']) ? $_SESSION['webftp_clip'] : '';
	$_SESSION['webftp_clip'] = '';
	return $clip;
}

function my_copy_upfile($src, $dest)
{
	change_to_super();
	$fp = fopen($src, 'rb');
	change_to_user($_SESSION['webftp_user'], $_SESSION['webftp_group']);

	if (!$fp) {
		return false;
	}

	/* 可靠性：原实现直接 fopen($dest,'wb') 截断目标再拷贝，磁盘满/配额超限/
	 * 进程中断时旧文件已被清空，只剩半截内容（虽然后来改成按字节判定失败，但
	 * 破坏已发生）。改为同目录随机临时文件写满校验后再原子 rename：
	 *   - 失败只删临时文件，原目标文件保持完整可用；
	 *   - 站点目录对站点用户可写，可预测的 tempnam 名会被预置符号链接，
	 *     诱导 root 面板把上传内容写到宿主任意路径；改为随机名 + is_link
	 *     拒绝 + 'xb' 独占创建，调用方已保证 $dest 所在目录非软链；
	 *   - 临时文件为 0600，成功后恢复原文件权限（新文件默认 0644）。 */
	$dir = dirname($dest);
	$tmp = $dir . '/.epup.' . basename($dest) . '.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
	$tmp_dir = @is_link($tmp) ? false : realpath($dir);
	$real_dir = realpath($dir);

	if ($tmp_dir === false || $real_dir === false) {
		fclose($fp);
		return false;
	}

	$fp2 = @fopen($tmp, 'xb');

	if (!$fp2) {
		@unlink($tmp);
		fclose($fp);
		return false;
	}

	/* 原实现遇到 fwrite 失败只 break，随后仍 return true：磁盘满 / 配额超限时
	 * 站点上传被静默截断，面板仍提示成功且上报完整大小。这里逐次核对写入
	 * 字节数，任何一次未写满都视为失败。 */
	$ok = true;

	while (!feof($fp)) {
		$str = fread($fp, 8192);

		if ($str === false) {
			$ok = false;
			break;
		}

		if ($str === '') {
			break;
		}

		$n = @fwrite($fp2, $str);

		if ($n === false || $n === 0) {
			$ok = false;
			break;
		}

		/* 磁盘满时 fwrite 可能只写一部分：把剩余字节补写完，补不完才算失败。 */
		$wlen = strlen($str);
		$woff = $n;

		while ($woff < $wlen) {
			$n = @fwrite($fp2, substr($str, $woff, 8192));

			if ($n === false || $n === 0) {
				$ok = false;
				break 2;
			}

			$woff += $n;
		}
	}

	$flushed = @fflush($fp2);
	$closed = fclose($fp2);
	fclose($fp);

	if (!$ok || !$flushed || !$closed) {
		@unlink($tmp);
		return false;
	}

	$mode = @fileperms($dest);
	@chmod($tmp, $mode !== false ? ($mode & 0777) : 0644);

	if (!@rename($tmp, $dest)) {
		@unlink($tmp);
		return false;
	}

	return true;
}

/* runtime.php 已定义 S_IFDIR；本文件可由 filemanager.api 单独加载，保留
 * 兜底定义，但必须判重：重复 define 在 PHP 8 会告警、PHP 9 将致命。 */
if (!defined('S_IFDIR')) {
	define('S_IFDIR', 16384);
}
define('S_IWRITE', 512);
define('FILE_ACCESS_TABLE', '!file_access');

?>