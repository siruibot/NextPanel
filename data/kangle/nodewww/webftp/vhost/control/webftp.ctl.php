<?php
@set_time_limit(0);
needRole('vhost');
class WebftpControl extends Control
{
	/** 在线编辑单文件上限：超过则提示下载后编辑，避免整文件读入内存 */
	const MAX_EDIT = 2097152;

	private $file_encoding;

	public function __construct()
	{
		// 自愈逻辑（修复问题[5]）：已登录的 vhost 用户应能直接使用网页 FTP。
		// webftp() 通过会话变量建立 webftp 上下文；若因任何原因 webftp_user/webftp_docroot
		// 缺失（会话未建立/丢失），这里从当前 vhost 会话或库记录回退重建，避免 “please login webftp first”。
		$vhost = getRole('vhost');

		// 会话里 webftp 上下文齐全但 user 行缺失时，vhost/index.php 注入的
		// $GLOBALS['user'] 仍为 null；只有上下文缺失才自愈会让第二次深链继续
		// 报 doc_root is missing。把 user 行也纳入缺失判定。
		if (empty($_SESSION['webftp_user']) || empty($_SESSION['webftp_docroot'])
			|| empty($_SESSION['user'][$vhost])) {
			$u = isset($_SESSION['user'][$vhost]) ? $_SESSION['user'][$vhost] : null;
			if (empty($u) || empty($u['doc_root'])) {
				$u = daocall('vhost', 'getVhost', array($vhost));
			}
			if (!empty($u) && !empty($u['doc_root'])) {
				$root = ep_normalize_docroot($u['doc_root']);
				if ($root !== '') {
					/* FileAccess 读的是 $GLOBALS['user']（vhost/index.php 只从
					 * 会话注入）。回填 webftp_docroot 却不回填它时，自愈后仍会
					 * 在 new FileAccess() 处 exit('doc_root is missing')。 */
					$GLOBALS['user'] = $u;
					$_SESSION['user'][$vhost] = $u;
					$_SESSION['webftp_docroot'] = $root;
					$_SESSION['webftp_user']     = $u['uid'];
					$_SESSION['webftp_group']    = $u['gid'];
				}
			}
		}

		// 归一化既有会话值：旧会话可能残留带尾斜杠 / '..' 的原始 doc_root，
		// 会让 getphyfile 的逐段软链校验以错误基准开始。非法值直接清空。
		if (!empty($_SESSION['webftp_docroot'])) {
			$_SESSION['webftp_docroot'] = ep_normalize_docroot($_SESSION['webftp_docroot']);
		}

		if (empty($_SESSION['webftp_user']) || empty($_SESSION['webftp_docroot'])) {
			exit('please login webftp first');
		}

		$this->file_encoding = daocall('setting', 'get', array('file_encoding'));

		change_to_user($_SESSION['webftp_user'], $_SESSION['webftp_group']);
		load_lib('pub:webftp');
		parent::__construct();
	}

	/** 异步接口统一输出 JSON：前端用 fetch 读取，不再拼/解析 XML。 */
	private function exitJson(array $data)
	{
		header('Content-Type: application/json; charset=utf-8');
		exit(json_encode($data));
	}

	/**
	 * 文件编辑
	 * Enter description here ...
	 */
	public function editfrom()
	{
		$json['code'] = 400;

		// 请求参数可能是数组（?file[]=x），直接参与 substr/strrpos 会抛 TypeError。
		// 用 'param' 保留原文件名空间，只剔除非标量与控制字符；路径越界由 getphyfile 兜底。
		$reqfile = filterParam(isset($_REQUEST['file']) ? $_REQUEST['file'] : '', 'param');

		if ($reqfile === '') {
			$json['msg'] = '参数错误';
			exit(json_encode($json));
		}

		$filext = strtolower(pathinfo($reqfile, PATHINFO_EXTENSION));
		$array = array('001', '002', '003', '004', '005', '006', 'exe', 'msi', 'db', 'png', 'jpg', 'zip', '7z', 'bmp', 'gif', 'mov', 'wmv', 'rmvb', 'mpeg', 'avi', 'mp3', 'mp4', 'rm', 'dat', 'asf', 'flv', '3gp', 'divx', 'wmv', 'rar', 'zip', 'cab', 'jar', 'iso', 'gz', 'tar', 'bz2', 'ace', 'arj');

		if (in_array($filext, $array)) {
			$json['msg'] = '此类文件不能打开' . $filext;
			exit(json_encode($json));
		}

		$file = $this->getphyfile($reqfile);
		$fp = @fopen($file, 'rb');

		if (!$fp) {
			$json['msg'] = '不能打开文件:' . $file;
			exit(json_encode($json));
		}

		// 空文件 / stat 失败：fread($fp, 0) 在 PHP 8 会抛 ValueError 导致 500。
		$size = @filesize($file);

		if ($size === false) {
			$size = 0;
		}

		// 编辑器把全文载入内存，大文件既慢又可能撑爆 memory_limit，明确提示改走下载。
		if ($size > self::MAX_EDIT) {
			fclose($fp);
			$json['msg'] = '文件过大（' . round($size / 1048576, 1) . 'MB），请下载后编辑';
			exit(json_encode($json));
		}

		$content = ($size > 0) ? @fread($fp, $size) : '';
		fclose($fp);
		$charset = 'UTF-8';

		if ($content !== '' && !$this->is_utf8($content)) {
			$content = mb_convert_encoding($content, 'UTF-8', 'GBK');
			$charset = 'GBK';
		}

		$content = @rawurlencode($content);
		$json['code'] = 200;
		$json['content'] = $content;
		$json['charset'] = $charset;
		$json['filename'] = $reqfile;
		exit(json_encode($json));
	}

	public function editsave()
	{
		$this->require_post();
		$content = (isset($_REQUEST['content']) && is_string($_REQUEST['content'])) ? $_REQUEST['content'] : '';
		// charset 是 editfrom 回传的编码名（UTF-8 / GBK）：'word' 白名单不含
		// 连字符，会把 UTF-8 直接过滤成空串，随后在下方空值检查里被当成
		// 「编辑失败」，所有 UTF-8 文件都无法保存。改用 'param' 保留编码名，
		// 后续仍会按 UTF-8 / GBK / GB2312 / BIG5 白名单严格校验。
		$charset = filterParam(isset($_REQUEST['charset']) ? $_REQUEST['charset'] : '', 'param');
		$filename = filterParam(isset($_REQUEST['filename']) ? $_REQUEST['filename'] : '', 'param');
		if ($content === '' || $charset === '' || $filename === '') {
			exit('编辑失败,请联系管理员.');
		}

		$content = unescape($content);

		if (strcasecmp($charset, 'UTF-8') != 0) {
			/* 编码值来自 hidden 字段，可被篡改。mb_convert_encoding 对未知编码返回
			 * false，fwrite(false) 写入 0 字节且 strlen(false)===0，会被误判为
			 * 「写入完整」而把文件清空。编辑器只会回传读取时给出的 UTF-8 / GBK。 */
			$allowed = array('GBK', 'GB2312', 'BIG5');

			if (!in_array(strtoupper($charset), $allowed, true)) {
				exit('编辑失败:不支持的字符集');
			}

			$converted = @mb_convert_encoding($content, $charset, 'UTF-8');

			if (!is_string($converted)) {
				exit('编辑失败:字符集转换失败');
			}

			$content = $converted;
		}

		$file = $this->getphyfile($filename);
		$this->denyLogWrite($file);
		$this->denySystemConfig($file);

		/* 先写同目录临时文件再 rename：原实现直接 fopen('wb') 会先截断原文件，
		 * 磁盘满/进程中断时旧内容已丢失且新内容不完整。临时文件必须落在同目录
		 * （同一文件系统）才能原子替换；临时文件不可用必须失败，不能退回直写原文件。 */
		// 写入保留目录/路径符的临时文件（站点编辑器/文件管理/上传路由）：站点目录
		// 对站点用户可写，可猜测的临时名可被预置同名软链。改为随机名 + is_link
		// 拒绝 + 'xb' 独占创建；失败关闭，不退回直写原文件。
		$dir = dirname($file);
		$tmp = $file . '.epedit.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
		$tmp_dir = @is_link($tmp) ? false : realpath($dir);
		$real_dir = realpath($dir);

		if ($tmp_dir === false || $real_dir === false) {
			exit('无法创建编辑临时文件');
		}

		$fp = @fopen($tmp, 'xb');

		if (!$fp) {
			@unlink($tmp);
			exit('不能打开文件:' . $file);
		}

		// 磁盘满/配额超限时单次 fwrite 可能短写，必须分块写满并核对长度。
		$written = 0;
		$len = strlen($content);

		while ($written < $len) {
			$n = fwrite($fp, substr($content, $written, 8192));

			if ($n === false || $n === 0) {
				break;
			}

			$written += $n;
		}

		$flushed = fflush($fp);
		$closed = fclose($fp);

		if ($written !== $len || !$flushed || !$closed) {
			@unlink($tmp);
			exit('编辑失败');
		}

		// 保留原文件权限（站点用户可能手动设过 0640 等），replace 后不继承。
		$mode = @fileperms($file);
		@chmod($tmp, $mode !== false ? ($mode & 0777) : 0644);

		if (!@rename($tmp, $file)) {
			@unlink($tmp);
			exit('编辑失败');
		}

		exit('编辑成功');
	}

	private function is_utf8($liehuo_net)
	{
		if (preg_match('/^([' . chr(228) . '-' . chr(233) . ']{1}[' . chr(128) . '-' . chr(191) . ']{1}[' . chr(128) . '-' . chr(191) . ']{1}){1}/', $liehuo_net) == true || preg_match('/([' . chr(228) . '-' . chr(233) . ']{1}[' . chr(128) . '-' . chr(191) . ']{1}[' . chr(128) . '-' . chr(191) . (']' . '{1}){1}$/'), $liehuo_net) == true || preg_match('/([' . chr(228) . '-' . chr(233) . ']{1}[' . chr(128) . '-' . chr(191) . ']{1}[' . chr(128) . '-' . chr(191) . ']{1}){2,}/', $liehuo_net) == true) {
			return true;
		}

		return false;
	}

	public function enter()
	{
		$this->setcwd('/');
		return $this->index();
	}

	public function index()
	{
		$cwd = $this->getcwd();
		$cwds = splitdir($cwd);

		$wgetdir = '';
		foreach ($cwds as $dir) {
			$wgetdir = $wgetdir . '/' . $dir;
		}

		$this->assign('wgetdir', $wgetdir);
		$this->assign('cwds', $cwds);
		$this->assign('cwd', $cwd);
		/* 模板在成功分支也会读 $msg（用于 JS 弹窗）；仅在失败分支赋值
		 * 会让首次列目录产生未定义变量告警。 */
		$this->assign('msg', '');
		$fa = new FileAccess(false);
		/* 大目录全量列举会 stat 到超时：最多读取上限+1 条用于判断是否截断。
		 * 截断时只展示前上限条并提示用户，避免页面卡死/OOM。 */
		$page_size = 1000;
		$files = ls($this->getphyfile(''), $this->getcwd(), $fa->list_files(), $this->file_encoding, $page_size + 1);
		$truncated = false;
		$this->assign('truncated', false);

		if ($files === false) {
			$this->_tpl->assign('msg', '不能打开目录，请检查权限');
		}
		else {
			if (count($files) > $page_size) {
				$truncated = true;
				$files = array_slice($files, 0, $page_size);
			}

			$dirs = array();
			$newfiles = array();

			foreach ($files as $row) {
				if ($row['dir']) {
					$dirs[] = $row;
				}
				else {
					$newfiles[] = $row;
				}
			}

			sort($dirs);
			sort($newfiles);
			$sortfile = array_merge($dirs, $newfiles);
			$this->assign('files', $sortfile);
			$this->assign('truncated', $truncated);
		}

		return $this->fetch('webftp/ls.html');
	}

	private function getcwd()
	{
		// 直接访问 ?c=webftp&a=index（未先经过 enter）时该键尚未建立：
		// 旧实现读取未定义会话键并把它传给 splitdir/preg_split，触发告警与弃用提示。
		if (!isset($_SESSION['webftp_cwd']) || $_SESSION['webftp_cwd'] === '' || !is_string($_SESSION['webftp_cwd'])) {
			$_SESSION['webftp_cwd'] = '/';
		}

		return $_SESSION['webftp_cwd'];
	}

	private function setcwd($dir)
	{
		// 参数可能是数组（?file[]=x），unescape() 内部的 preg_match_all 会抛 TypeError
		$dir = filterParam($dir, 'param');
		$dir = @unescape($dir);

		if ($dir === '') {
			$dir = '/';
		}

		if ($dir[0] != '/') {
			$dir = $this->getcwd() . '/' . $dir;
		}

		$_SESSION['webftp_cwd'] = trimdir($dir);
		return $_SESSION['webftp_cwd'];
	}

	private function getusrfile($dir, $curdir = null)
	{
		$dir = filterParam($dir, 'param');
		$dir = unescape($dir);

		if ($curdir == null) {
			$curdir = $this->getcwd();
		}

		if ($dir === '') {
			$dir = '/';
		}

		if ($dir[0] != '/') {
			$dir = $curdir . '/' . $dir;
		}

		$dir = tolocal(trimdir($dir), $this->file_encoding);

		// trimdir('/') 返回空串，此处直接归一为站点根，避免空串下标告警
		if ($dir === '') {
			return '/';
		}

		if ($dir[0] == '/') {
			return $dir;
		}

		return '/' . $dir;
	}

	private function getphyfile($dir, $curdir = null)
	{
		$root = rtrim($_SESSION['webftp_docroot'], '/\\');
		$real_root = realpath($root);

		if ($real_root === false) {
			exit('站点目录不存在');
		}

		$segments = path_segments($this->getusrfile($dir, $curdir));

		/* 防符号链接穿越（逐段检查）：
		 * 只在最终目标上做 realpath 是不够的——目标尚不存在（新建/上传/编辑新文件）
		 * 时会退而检查父目录，而父目录本身可能是指向站点外/其他站点的软链，
		 * 随后 fopen($path) 会跟随软链写入。这里从站点根开始逐段 lstat，
		 * 任何一段是软链就直接拒绝；已存在目标再返回 realpath 结果，
		 * 不把原始拼接路径交给文件操作。 */
		$walk = $real_root;

		foreach ($segments as $seg) {
			if ($seg === '' || $seg === '.') {
				continue;
			}

			$walk .= DIRECTORY_SEPARATOR . $seg;

			if (is_link($walk)) {
				exit('非法路径');
			}
		}

		$path = $real_root;

		if (!empty($segments)) {
			$path .= DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
		}

		$real = realpath($path);

		if ($real !== false) {
			if (!$this->samePath($real, $real_root) && !$this->insidePath($real, $real_root)) {
				exit('非法路径');
			}

			return $real;
		}

		// 目标不存在：父目录已逐段确认无软链，返回其真实路径 + 文件名，
		// 让后续写入落在真实目录里，而不是原始拼接路径。
		$parent = realpath(dirname($path));

		if ($parent === false || (!$this->samePath($parent, $real_root) && !$this->insidePath($parent, $real_root))) {
			exit('非法路径');
		}

		return $parent . DIRECTORY_SEPARATOR . basename($path);
	}

	/**
	 * 相对站点根的路径逐段检查软链（供打包/解压这类不经过 getphyfile 的入口复用）。
	 * 任一段是软链即拒绝，避免 WHM 以站点身份跟随链接读写站点外文件。
	 */
	private function assertNoSymlinkRel($rel)
	{
		$root = realpath(rtrim($_SESSION['webftp_docroot'], '/\\'));

		if ($root === false) {
			exit('站点目录不存在');
		}

		$walk = $root;

		foreach (path_segments($rel) as $seg) {
			if ($seg === '' || $seg === '.') {
				continue;
			}

			$walk .= DIRECTORY_SEPARATOR . $seg;

			if (is_link($walk)) {
				exit('非法路径');
			}
		}
	}

	/**
	 * 读取文件操作的文件列表：只接受非空字符串元素。
	 *
	 * files[]=a&files[]=b 是正常用法，但 files[0][]=x 这类嵌套数组会被
	 * filterParam() 归一为空串，再经 getphyfile('') 解析成站点根目录——
	 * 删除/压缩就会作用到整站。这里在入口处直接丢弃非字符串元素。
	 */
	private function requestFileList()
	{
		$raw = isset($_REQUEST['files']) && is_array($_REQUEST['files']) ? $_REQUEST['files'] : array();
		$out = array();

		foreach ($raw as $file) {
			if (is_string($file) && $file !== '') {
				$out[] = $file;
			}
		}

		return $out;
	}

	private function samePath($a, $b)
	{		return is_win() ? (strcasecmp($a, $b) === 0) : ($a === $b);
	}

	private function insidePath($path, $root)
	{
		$prefix = $root . DIRECTORY_SEPARATOR;
		return is_win() ? (stripos($path, $prefix) === 0) : (strpos($path, $prefix) === 0);
	}

	/**
	 * 日志目录只读：<docroot>/logs 是站点访问日志（审计依据），
	 * 面板内允许查看/下载，但禁止编辑、删除、重命名、覆盖与打包解包写入，
	 * 避免站点用户篡改自己的访问日志。
	 */
	private function denyLogWrite($path)
	{
		$logdir = rtrim($_SESSION['webftp_docroot'], '/\\') . DIRECTORY_SEPARATOR . 'logs';
		$real = realpath($path);

		foreach (array($path, $real === false ? '' : $real) as $p) {
			if ($p !== '' && ($this->samePath($p, $logdir) || $this->insidePath($p, $logdir))) {
				exit('日志目录为只读，禁止修改');
			}
		}
	}

	/**
	 * 站点根下的 access.xml 是 kangle（以 root 运行）读取的每站点配置，
	 * 站点用户不得经文件管理器改写：否则可向 kangle 注入任意控制指令，
	 * 越过「站点用户 ↔ root 守护进程」的权限边界。readonly() 早已把它排除
	 * 在 chmod 之外，这里把同一保护扩展到所有写入/覆盖/移动/打包入口。
	 */
	private function denySystemConfig($path)
	{
		$root = rtrim($_SESSION['webftp_docroot'], '/\\');

		if ($root === '' || !is_string($path)) {
			return;
		}

		if ($this->samePath(rtrim($path, '/\\'), $root . DIRECTORY_SEPARATOR . 'access.xml')) {
			exit('系统配置文件受保护，禁止修改');
		}
	}

	public function cd()
	{
		$file = (isset($_REQUEST['file']) && is_scalar($_REQUEST['file'])) ? $_REQUEST['file'] : '/';
		$this->setcwd($file);
		return $this->index();
	}

	public function getfile()
	{
		/* dir 传的是 stat 的模式位与 S_IFDIR 的结果：目录为 16384，文件为 0。
		 * 旧实现用 `$dir !== ''` 判断，字符串 '0' 非空，于是点文件名也被当成
		 * 「进入目录」，文件永远下载不下来。按整数判断才区分得开。 */
		$dir = (isset($_REQUEST['dir']) && is_scalar($_REQUEST['dir'])) ? intval($_REQUEST['dir']) : 0;

		if ($dir > 0) {
			return $this->cd();
		}

		$file = (isset($_REQUEST['file']) && is_scalar($_REQUEST['file'])) ? $_REQUEST['file'] : '';
		return $this->downfile($this->getphyfile($file));
	}

	private function downfile($file_name)
	{
		// 大文件下载可能持续很久：会话在 getphyfile 阶段已读完（docroot 校验），
		// 此处提前释放文件锁，避免阻塞同浏览器其它标签页的并发请求。
		ep_session_release_lock();

		$file = fopen($file_name, 'rb');

		if (!$file) {
			exit('不能下载文件，请联系管理员');
		}

		Header('Content-type:application/octet-stream ');
		/* 文件名来自请求路径：引号会闭合参数，CR/LF 会截断响应头（头注入）。 */
		$safe_name = str_replace(array('"', "\r", "\n"), '', basename($file_name));
		Header('Content-Disposition: attachment; filename="' . $safe_name . '"');

		while (true) {
			$str = fread($file, 8192);

			if ($str == FALSE) {
				break;
			}

			echo $str;
			flush();
		}

		fclose($file);
		exit();
	}

	public function upsave()
	{
		$this->require_post();
		// 大文件上传拷贝可能耗时较长；先初始化 cwd 再释放会话锁，避免阻塞其它请求。
		$this->getcwd();
		ep_session_release_lock();
		$total_size = 0;
		$total_count = 0;

		foreach ($_FILES as $file) {
			/* 多文件字段（myfile[]）会让 tmp_name/name 变成数组，
			 * fopen()/fwrite() 在 PHP 8 收到数组会抛 TypeError；
			 * 只处理真正的单文件上传结构。 */
			if (!is_array($file) || !isset($file['tmp_name'], $file['name'])
				|| !is_string($file['tmp_name']) || !is_string($file['name'])
				|| $file['tmp_name'] === ''
				|| (isset($file['error']) && (!is_scalar($file['error']) || intval($file['error']) !== UPLOAD_ERR_OK))) {
				continue;
			}

			$dest = $this->getphyfile($file['name']);
			$this->denyLogWrite($dest);
			$this->denySystemConfig($dest);

			if (my_copy_upfile($file['tmp_name'], $dest)) {
				$total_size += intval(isset($file['size']) ? $file['size'] : 0);
				++$total_count;
			}
		}

		if (1024 * 1024 * 1024 < $total_size) {
			$size = number_format($total_size / 1024 / 1024 / 1024, 2, '.', '') . 'G';
		}
		else if (1024 * 1024 < $total_size) {
			$size = number_format($total_size / 1024 / 1024, 2, '.', '') . 'M';
		}
		else if (1024 < $total_size) {
			$size = number_format($total_size / 1024, 2, '.', '') . 'KB';
		}
		else {
			$size = $total_size . 'B';
		}

		$this->assign('msg', '成功上传文件数:' . $total_count . ',总大小:' . $size);
		return $this->index();
	}

	public function readonly()
	{
		$this->require_post();
		// 批量 chmod / Windows 下 WHM 调用（最长 60s）可能耗时较长；
		// 先初始化 cwd 再释放文件会话锁，避免阻塞其它标签页。
		$this->getcwd();
		ep_session_release_lock();
		load_lib('pub:whm');
		$ro = isset($_REQUEST['ro']) ? filterParam($_REQUEST['ro'], 'param') : '';
		$success_count = 0;
		$failed = 0;
		$whmCall = new WhmCall('vhost.whm', 'acl');
		$i = 0;

		if (isset($_REQUEST['files']) && is_array($_REQUEST['files'])) {
			foreach ($_REQUEST['files'] as $file) {
				if (!is_string($file)) {
					continue;
				}

				if (strncasecmp($file, '/access.xml', strlen('/access.xml')) == 0) {
					continue;
				}

				if (strncasecmp($file, '/logs/', strlen('/logs/')) == 0) {
					continue;
				}

				if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
					if (strncasecmp($file, '/database/', strlen('/database/')) == 0) {
						continue;
					}

					$whmCall->addParam('file' . $i, $file);
				}
				else {
					$filename = $this->getphyfile($file);

					// chmod 失败时文件仍保持原来的可写权限，原实现完全忽略结果，
					// 用户以为已设为只读（或已恢复可写）。
					if (is_dir($filename)) {
						$mode = $ro ? 320 : 493;
					}
					else if ($ro) {
						$mode = 256;
					}
					else {
						$mode = 420;
					}

					if (!@chmod($filename, $mode)) {
						++$failed;
					}
				}

				++$i;
			}
		}

		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			$whm = apicall('nodes', 'makeWhm', array('localhost'));

			// 节点配置缺失时 makeWhm() 返回 false，原实现直接 ->call() 致命。
			if (!$whm) {
				$this->assign('msg', '权限设置失败');
				return $this->index();
			}

			$whmCall->addParam('subdir', '0');
			$whmCall->addParam('vh', getRole('vhost'));

			if ($ro) {
				$ur = 'Administrators:ro,system:ro,' . $GLOBALS['user']['uid'] . ':ro';
			}
			else {
				$ur = '-';
			}

			$whmCall->addParam('ur', $ur);
			$result = $whm->call($whmCall, 60);
			$this->assign('msg', $result ? '权限设置成功' : '权限设置失败');
		}
		else {
			$this->assign('msg', $failed > 0 ? ('部分文件权限设置失败:' . $failed) : '权限设置成功');
		}

		return $this->index();
	}

	public function rm()
	{
		$this->require_post();
		// 删除大目录可能耗时较长；先初始化 cwd 再释放会话锁，避免阻塞其它请求。
		$this->getcwd();
		ep_session_release_lock();
		$success_count = 0;
		$failed = 0;

		foreach ($this->requestFileList() as $file) {
			$filename = $this->getphyfile($file);
			$this->denyLogWrite($filename);
			$this->denySystemConfig($filename);

			if (is_dir($filename)) {
				if (!myrmdir($filename, $success_count)) {
					++$failed;
				}
			}
			else {
				if (@unlink($filename)) {
					++$success_count;
				}
				else {
					++$failed;
				}
			}
		}

		$msg = '成功删除文件/目录数:' . $success_count;

		if ($failed > 0) {
			$msg .= '，失败:' . $failed . '（请检查文件权限）';
		}

		$this->assign('msg', $msg);
		return $this->index();
	}

	public function mkdir()
	{
		$this->require_post();
		$name = filterParam(isset($_REQUEST['dir']) ? $_REQUEST['dir'] : '', 'dir');

		if ($name === '') {
			$this->assign('msg', '目录名不能为空或包含非法字符');
			return $this->index();
		}

		$dir = $this->getphyfile($name);
		$this->denyLogWrite($dir);

		if (@mkdir($dir)) {
			$this->assign('msg', '成功创建目录');
		}
		else {
			$this->assign('msg', '创建目录失败');
		}

		return $this->index();
	}

	public function copy()
	{
		$this->require_post();
		return $this->clipFiles('copy');
	}

	public function cut()
	{
		$this->require_post();
		return $this->clipFiles('cut');
	}

	private function clipFiles($op)
	{
		$dir = $this->getcwd();

		if ($dir == '') {
			$dir = '/';
		}

		$files = $this->requestFileList();
		$clip = array('dir' => $dir, 'op' => $op, 'files' => $files);
		addClip($clip);
		$this->exitJson(array('code' => 200));
	}

	public function rename()
	{
		$this->require_post();
		$old_raw = ep_request_str('oldname', '', null, false);
		$new_raw = ep_request_str('newname', '', null, false);

		if ($old_raw === '' || filterParam($new_raw, 'param') === '') {
			$this->assign('msg', '文件名不能为空');
			return $this->index();
		}

		$oldname = $this->getphyfile($old_raw);
		$newname = $this->getphyfile($new_raw);

		$this->denyLogWrite($oldname);
		$this->denyLogWrite($newname);
		$this->denySystemConfig($oldname);
		$this->denySystemConfig($newname);

		if (rename($oldname, $newname)) {
			// 原实现 assign('重命名成功') 把文案当变量名，页面拿不到 msg 而静默。
			$this->assign('msg', '重命名成功');
		}
		else {
			$this->assign('msg', '重命名失败');
		}

		return $this->index();
	}

	public function parse()
	{
		$this->require_post();
		$clip = getClip();
		if ($clip == null || $clip['op'] == '') {
			$this->assign('msg', '没有进行复制或剪切');
			return $this->index();
		}

		$op = $clip['op'];
		// 大目录复制/剪切可能耗时较长；先初始化 cwd 再释放会话锁，避免阻塞其它请求。
		$this->getcwd();
		ep_session_release_lock();
		$success_count = 0;
		$failed = 0;

		foreach ((array) $clip['files'] as $file) {
			if (!is_string($file) || $file === '') {
				continue;
			}

			$newfile = $this->getphyfile(basename($file));
			$oldfile = $this->getphyfile($file, $clip['dir']);
			$this->denyLogWrite($newfile);
			$this->denyLogWrite($oldfile);
			$this->denySystemConfig($newfile);
			$this->denySystemConfig($oldfile);

			switch ($op) {
			case 'cut':
				if (rename($oldfile, $newfile)) {
					++$success_count;
				}
				else {
					++$failed;
				}

				break;

			case 'copy':
				/* 只跳过「复制到自身」与「复制进自己的子目录」。
				 * 原实现用 strncmp($oldfile, $newfile, strlen($oldfile))，
				 * 会把 /a 复制到 /ab 这类相邻同前缀目录误判为自身而静默跳过。 */
				$old_prefix = rtrim($oldfile, '/\\') . DIRECTORY_SEPARATOR;

				if ($oldfile === $newfile
					|| strncmp($newfile, $old_prefix, strlen($old_prefix)) === 0) {
					break;
				}

				if (is_dir($oldfile)) {
					if ((!is_dir($newfile) && !@mkdir($newfile) && !is_dir($newfile))
						|| !mycopydir($oldfile, $newfile, $success_count)) {
						++$failed;
					}
				}
				else {
					if (@copy($oldfile, $newfile)) {
						++$success_count;
					}
					else {
						++$failed;
					}
				}
			}
		}

		$msg = '成功' . ($op == 'cut' ? '剪切' : '复制') . '了' . $success_count . '个文件或目录';

		if ($failed > 0) {
			$msg .= '，失败:' . $failed . '（请检查目标目录权限与磁盘空间）';
		}

		$this->assign('msg', $msg);
		return $this->index();
	}

	public function compress()
	{
		$this->require_post();
		// 打包由节点 WHM 执行（可能耗时较长），先初始化 cwd 再释放会话锁。
		$this->getcwd();
		ep_session_release_lock();
		$files = $this->requestFileList();
		$dst = filterParam(isset($_REQUEST['dst']) ? $_REQUEST['dst'] : '', 'param');
		$password = filterParam(isset($_REQUEST['password']) ? $_REQUEST['password'] : '', 'param');
		return $this->whmopfile('compress', $files, $dst, array('password' => $password));
	}

	public function decompress()
	{
		$this->require_post();
		// 解压由节点 WHM 执行（可能耗时较长），先初始化 cwd 再释放会话锁。
		$this->getcwd();
		ep_session_release_lock();
		$files = $this->requestFileList();
		$dst = filterParam(isset($_REQUEST['dst']) ? $_REQUEST['dst'] : '', 'param');
		$password = filterParam(isset($_REQUEST['password']) ? $_REQUEST['password'] : '', 'param');
		return $this->whmopfile('decompress', $files, $dst, array('password' => $password));
	}

	private function whmopfile($op, $files, $dst, $arr = null)
	{
		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		// 节点配置缺失时 makeWhm() 返回 false，直接 ->call() 在 PHP 8 致命；
		// 返回 JSON 失败结果，前端才能提示失败而不是解析到空响应。
		if (!$whm) {
			$this->exitJson(array('code' => 500, 'msg' => '节点连接失败'));
		}

		$whmCall = new WhmCall('webapp.whm', $op);
		$whmCall->addParam('vh', getRole('vhost'));
		$root = rtrim($_SESSION['webftp_docroot'], '/\\');
		$dstRel = $this->getusrfile($dst);
		$this->assertNoSymlinkRel($dstRel);
		$this->denyLogWrite($root . $dstRel);
		$this->denySystemConfig($root . $dstRel);
		$whmCall->addParam('dst', $dstRel);

		if ($arr) {
			foreach ($arr as $k => $v) {
				$whmCall->addParam($k, $v);
			}
		}

		$index = 0;

		foreach ((array) $files as $file) {
			$rel = $this->getusrfile($file);
			$this->assertNoSymlinkRel($rel);
			$this->denyLogWrite($root . $rel);
			$this->denySystemConfig($root . $rel);
			$whmCall->addParam('file' . $index++, $rel);
		}

		$result = $whm->call($whmCall);

		if ($result && $result->getCode() == 200) {
			$this->exitJson(array('code' => 200));
		}

		$this->exitJson(array('code' => 500, 'msg' => '节点操作失败'));
	}

	public function fileaccess()
	{
		$this->require_post();
		// 写访问链需等待本机 WHM 返回（慢动作）；先初始化 cwd 再释放会话锁。
		$this->getcwd();
		ep_session_release_lock();
		$file = filterParam(isset($_REQUEST['file']) ? $_REQUEST['file'] : '', 'param');
		$is_dir_val = ep_request_str('is_dir');
		$is_dir = ($is_dir_val !== '' && $is_dir_val !== '0') ? 1 : 0;
		$action = filterParam(isset($_REQUEST['act']) ? $_REQUEST['act'] : '', 'word');

		if ($file === '') {
			$this->assign('msg', '请指定要设置属性的文件或目录');
			return $this->index();
		}

		/* 该值会被拼进 doc_root 生成 kangle 的 ACL 路径。filterParam('param')
		 * 只拒绝控制字符，不处理 '..'；站点用户可提交 /../../etc/passwd 让
		 * ACL 指向站点外。trimdir() 按整段弹掉回溯段，并与 ls() 的键口径一致。 */
		$file = trimdir($file);

		if ($file === '') {
			$file = '/';
		}

		$fa = new FileAccess();

		if ($action == 'clear') {
			$fa->del($file);
		}
		else {
			if ($action == 'auth') {
				$action = 'auth:' . filterParam(isset($_REQUEST['auth_user']) ? $_REQUEST['auth_user'] : '', 'param');
			}

			if ($action == 'ip') {
				$action = 'ip:' . filterParam(isset($_REQUEST['ip']) ? $_REQUEST['ip'] : '', 'param');
			}

			$fa->add($file, $is_dir, $action);
		}

		return $this->index();
	}

	public function syncaccess()
	{
		$this->require_post();
		// 同步访问链可能逐条调用 WHM（慢动作）；先初始化 cwd 再释放会话锁。
		$this->getcwd();
		ep_session_release_lock();
		$fa = new FileAccess();
		$fa->sync();
		return $this->index();
	}
}

?>