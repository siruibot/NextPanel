<?php
/**
 * filemanager.api.php —— 管理端全局文件管理（需求 3 / FM-01~FM-13）
 *
 * 与用户侧 webftp 的本质区别（决定了本文件所有的额外防护）：
 *   用户侧（webftp.ctl.php）以**站点用户**身份运行（change_to_user），
 *   即使路径校验被绕过，进程权限本身就是最后一道兜底。
 *   管理端是 needRole('admin') 且容器内为 **root**，那道兜底完全失效——
 *   路径校验是唯一防线。因此本类把 realpath 前缀校验、symlink 逐段检查、
 *   禁区黑名单做成**不可绕过的私有方法**，任何公开方法都必须先过一遍。
 *
 * 根锚点固定为 /home/ftp（决策 1）：不挂载宿主根、不提供 /hostroot。
 */

class FilemanagerApi extends API
{
	/** 默认根锚点：容器内站点家目录（所有网站的根路径都在其下） */
	const ROOT_SITE = '/home/ftp';

	/** 全盘根锚点：整个容器文件系统（含 bind mount 进来的宿主目录） */
	const ROOT_SYSTEM = '/';

	/** 兼容保留：历史代码与错误文案仍引用 ROOT 表示默认站点根 */
	const ROOT = '/home/ftp';

	/** 打包用的 7z（容器内的绝对路径，随 data/kangle bind mount 进来） */
	const BIN_7Z = '/vhs/kangle/bin/7z';

	/** 浏览范围在 session 中的键名 */
	const SCOPE_KEY = '__fm_scope';

	/**
	 * 禁区：目录前缀（FM-07）—— 仅在**站点范围（site）**下生效
	 *
	 * 站点范围内这些前缀本就在 /home/ftp 之外，前缀校验即可挡住；
	 * 保留它们是纵深防御：symlink 逃逸时前缀校验的对象是 realpath，黑名单是第二道。
	 */
	private static $DENY_PREFIX = array(
		'/vhs/kangle', '/root/.acme.sh', '/vhs', '/etc', '/var', '/proc', '/sys',
		'/dev', '/run', '/boot', '/bin', '/sbin', '/usr', '/lib', '/lib64',
		'/opt', '/srv', '/tmp', '/root', '/home/ftp/..',
	);

	/**
	 * 全盘范围（system）下**禁止写入/删除**的系统关键前缀。
	 *
	 * 需求要求「可以查看服务器上任意目录」，重点在「查看」。因此全盘范围采取
	 * 「读放开、写设限」：这些目录可以浏览与下载，但不允许改名/删除/覆盖/改权限。
	 * 理由是这些路径一旦被误删，容器立刻失去可用性且不可逆——而管理员真正需要
	 * 在面板里写入的场景（站点、备份、/opt 自建程序）都不在此列。
	 * 需要动系统文件的场景应当走 SSH，那里有 shell 的确认与回滚手段。
	 */
	private static $SYSTEM_READONLY_PREFIX = array(
		'/proc', '/sys', '/dev', '/boot', '/bin', '/sbin',
		'/lib', '/lib64', '/lib32', '/libx32', '/usr', '/etc',
		'/vhs/kangle/bin', '/vhs/kangle/etc',
	);

	/** 禁区：精确文件名（落到哪里都不允许被读改删） */
	private static $DENY_NAME = array(
		'node.cfg.php', '.env', 'db_config.php', 'config.xml', 'vh_db.xml',
	);

	/** 单次列举的条目上限，避免超大目录把内存与页面一起拖垮 */
	const MAX_LIST = 2000;

	/** 单文件大小上限：超过则拒绝读取（防止把几个 GB 的日志读进内存） */
	const MAX_READ = 2097152;

	public function __construct()
	{
		// webftp.lib.php 提供了 ls() / trimdir() / toutf8() 等复用函数。
		//
		// 必须带 'pub:' 标签（远端部署实测修复）：__load_core() 的 default 分支会把
		// $dir 与文件名**无分隔符**直接拼接，且基准目录是 APPLICATON_ROOT：
		//   load_lib('webftp')     -> APPLICATON_ROOT . '/libwebftp.lib.php'  ✗ 不存在
		//   load_lib('pub:webftp') -> SYS_ROOT . '/lib/webftp.lib.php'        ✓
		// 漏写前缀时 load_lib 静默失败（trigger_error + return false），
		// ls() / trimdir() 始终未定义，首个调用点（ls() 内 `ls($path, $path)`）
		// 抛 Fatal error，表现为 kangle 返回 500 且响应体为空。
		// 全项目其余 load_lib 调用点均带 'pub:'，此处保持一致。
		if (!function_exists('trimdir')) {
			load_lib('pub:webftp');
		}

		// 加载断言：load_lib() 在文件缺失时只 trigger_error + return false，
		// 不会中断，故障会延迟到首个调用点才以 Fatal error 形式爆发（且生产环境
		// display_errors=Off 时表现为 kangle 返回 500、响应体为空，极难定位）。
		// 这里在构造期就把缺失讲清楚，把「静默延迟崩溃」变成「即时可读的告警」。
		foreach (array('trimdir', 'splitdir', 'ls', 'toutf8') as $fn) {
			if (!function_exists($fn)) {
				trigger_error(
					'FilemanagerApi: 依赖函数 ' . $fn . '() 未定义，'
					. 'webftp.lib.php 未加载成功（应解析为 SYS_ROOT/lib/webftp.lib.php）',
					E_USER_WARNING
				);
			}
		}
	}

	/* ==================================================================
	 * 浏览范围（scope）：site = 站点根 / system = 整个服务器
	 * ================================================================ */

	/**
	 * 当前浏览范围。
	 *
	 * 存 session 而非请求参数：若由请求参数决定，攻击者只要诱导管理员点一个
	 * 带 scope=system 的链接就能把作用域拉到全盘，等于绕过了二次确认。
	 * 放在 session 里则必须先经过 setScope（STRICT 二次密码确认）才能切换。
	 *
	 * @return string 'site'|'system'
	 */
	private function scope()
	{
		if (isset($_SESSION[self::SCOPE_KEY]) && $_SESSION[self::SCOPE_KEY] === 'system') {
			return 'system';
		}

		return 'site';
	}

	/**
	 * 当前范围对应的根锚点
	 *
	 * @return string
	 */
	private function root()
	{
		// 安全收敛：全盘范围（system）当前没有任何入口调用 setScope()，
		// $_SESSION 标记也无人设置；一旦接通，写操作会以 root 身份作用于
		// 整个容器。入口与审计就绪前，根锚点写死为站点目录，杜绝越权写系统盘。
		return self::ROOT_SITE;
	}

	/**
	 * 切换浏览范围（对外 API）
	 *
	 * 调用方 FilemanagerControl::setScope() 已登记为 CSRF_REAUTH_STRICT，
	 * 即切到全盘必须重新输入管理员密码。
	 *
	 * @param string $scope 'site'|'system'
	 * @return array
	 */
	public function setScope($scope)
	{
		$s = ($scope === 'system') ? 'system' : 'site';

		$_SESSION[self::SCOPE_KEY] = $s;

		$this->auditFile('setScope', $s, 'success', array('root' => $this->root()));

		return array(
			'success' => true,
			'scope'   => $s,
			'root'    => $this->root(),
			'msg'     => ($s === 'system')
				? '已切换到「整个服务器」范围。该范围下系统关键目录（/etc、/usr、/bin 等）只读，可浏览下载但不可修改删除。'
				: '已切回「站点目录」范围（' . self::ROOT_SITE . '）。',
		);
	}

	/**
	 * 查询当前浏览范围（对外 API，供页面初始化）
	 *
	 * @return array
	 */
	public function getScope()
	{
		return array(
			'success'     => true,
			'scope'       => $this->scope(),
			'root'        => $this->root(),
			'siteRoot'    => self::ROOT_SITE,
			'systemRoot'  => self::ROOT_SYSTEM,
		);
	}

	/* ==================================================================
	 * 路径安全：四层防护的 L2 / L3 全部收口在这里
	 * ================================================================ */

	/**
	 * 把用户传入的相对路径解析成 ROOT 下的绝对路径
	 *
	 * 三步走，缺一不可：
	 *   1. trimdir() + splitdir() 归一化（弹掉 '..'，复用既有实现）
	 *   2. 拼到 ROOT 下，确保起点恒定
	 *   3. realpath() 解析符号链接后的真实位置
	 *
	 * @param string $dir  相对 ROOT 的目录
	 * @param string $name 可选的子项名
	 * @return array|null array('abs'=>拼接结果, 'real'=>realpath 或 false)；非法时返回 null
	 */
	private function resolve($dir, $name = '')
	{
		$dir = $this->normalize($dir);

		if ($name !== '' && $name !== null) {
			$name = $this->normalize('/' . $name);
			$dir = $dir . ($name === '/' ? '' : $name);
		}

		if ($dir === '') {
			$dir = '/';
		}

		$abs = rtrim(self::ROOT . $dir, '/');

		if ($abs === '') {
			$abs = self::ROOT;
		}

		// realpath 对不存在的路径返回 false——调用方据此区分「读」与「新建」
		return array('abs' => $abs, 'real' => @realpath($abs));
	}

	/**
	 * 归一化：去空段、弹掉 '..'。
	 *
	 * 复用 webftp.lib.php 的 trimdir()（内部走 splitdir()），
	 * 保持与用户侧一致的口径，避免两套实现各自漂移。
	 *
	 * @param string $dir
	 * @return string 以 '/' 开头的路径；空输入返回 '/'
	 */
	private function normalize($dir)
	{
		$dir = trim(strval($dir));

		if ($dir === '') {
			return '/';
		}

		// 反斜杠统一成正斜杠：Windows 客户端可能传过来
		$dir = str_replace('\\', '/', $dir);

		if (function_exists('trimdir')) {
			$dir = trimdir($dir);
		}

		if ($dir === '' || $dir === '/') {
			return '/';
		}

		return '/' . ltrim($dir, '/');
	}

	/**
	 * L2：路径必须落在 ROOT 之内
	 *
	 * @param string $real realpath 结果
	 * @return bool
	 */
	private function assertInside($real)
	{
		if (!is_string($real) || $real === '') {
			return false;
		}

		return $real === self::ROOT || strpos($real, self::ROOT . '/') === 0;
	}

	/**
	 * L2：逐段检查符号链接，拒绝从 ROOT 内「链接」到 ROOT 外的逃逸
	 *
	 * 为什么必须逐段：只对最终路径做一次 realpath，中间某一段是 symlink 时
	 * 最终 realpath 仍在 ROOT 内也可能被利用（例如 ROOT/a -> /etc，
	 * 访问 ROOT/a/passwd 时 realpath 是 /etc/passwd，会被前缀校验挡住；
	 * 但 ROOT/a 本身作为目录被列举时，内容其实是 /etc 的内容，
	 * 而它的 realpath 前缀校验却是通过的）。逐段检查才能堵住这一类。
	 *
	 * @param string $abs 拼接后的绝对路径（未 realpath）
	 * @return bool true 表示未发现逃逸
	 */
	private function assertNoSymlink($abs)
	{
		$rel = substr($abs, strlen(self::ROOT));

		if ($rel === '' || $rel === false) {
			return true;
		}

		$cur = self::ROOT;

		foreach (explode('/', trim($rel, '/')) as $seg) {
			if ($seg === '' || $seg === '.' || $seg === '..') {
				continue;
			}

			$cur .= '/' . $seg;

			// 当前段是符号链接 → 拒绝，不论它指向哪里。
			// 保守但正确：合法站点极少依赖 symlink 跨出家目录，
			// 而管理员误删宿主文件的代价是不可逆的。
			if (is_link($cur)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * 递归检查目录树中是否存在符号链接。
	 *
	 * RecursiveDirectoryIterator 默认不跟随软链（只有显式 FOLLOW_SYMLINKS 才跟随），
	 * 因此能把链接本身作为叶子节点枚举出来。遍历失败时按「存在风险」处理，
	 * 由调用方拒绝操作（fail-closed）。
	 */
	private function treeHasSymlink($dir)
	{
		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::SELF_FIRST
			);
		}
		catch (Exception $e) {
			return true;
		}

		foreach ($it as $file) {
			if ($file->isLink()) {
				return true;
			}
		}

		return false;
	}

	/**
	 * L3：禁区黑名单（服务端硬校验）
	 *
	 * @param string $abs 待判定的绝对路径
	 * @return bool true 表示允许
	 */
	private function assertNotDenied($abs)
	{
		$check = $abs;

		// 按路径段精确判定 '..'：strpos 子串匹配会误伤 .../..x 等合法目录名，
		// 导致用户在站点里建了这类目录后文件管理器直接拒绝访问。
		if (path_has_traversal($check)) {
			return false;
		}

		$base = basename($check);

		foreach (self::$DENY_NAME as $name) {
			if ($base === $name) {
				return false;
			}
		}

		foreach (self::$DENY_PREFIX as $prefix) {
			if ($check === $prefix || strpos($check, $prefix . '/') === 0) {
				return false;
			}
		}

		return true;
	}

	/**
	 * 读类操作的统一入口：解析 + 四层校验
	 *
	 * @param string $dir
	 * @param string $name
	 * @return array|string 成功返回 realpath 字符串；失败返回 array('success'=>false,...)
	 */
	private function guardRead($dir, $name = '')
	{
		$r = $this->resolve($dir, $name);

		if ($r === null) {
			return $this->fail('非法的路径');
		}

		if (!$this->assertNoSymlink($r['abs'])) {
			return $this->fail('拒绝访问：路径中存在符号链接');
		}

		if ($r['real'] === false) {
			return $this->fail('路径不存在');
		}

		if (!$this->assertInside($r['real'])) {
			return $this->fail('路径越界：只能访问 ' . self::ROOT . ' 之内的文件');
		}

		if (!$this->assertNotDenied($r['real'])) {
			return $this->fail('该路径属于受保护区域，禁止访问');
		}

		return $r['real'];
	}

	/**
	 * 写类操作的统一入口
	 *
	 * 与读的区别：目标文件**尚不存在**，realpath 必然失败。
	 * 因此改为校验「父目录」，再把合法的文件名拼回去——
	 * 这样既不放宽边界，也不会让新建操作永远失败。
	 *
	 * @param string $dir
	 * @param string $name 目标名（必须是纯文件名，不得含路径分隔符）
	 * @return array|string 成功返回目标绝对路径；失败返回错误数组
	 */
	private function guardWrite($dir, $name)
	{
		$name = $this->safeName($name);

		if ($name === '') {
			return $this->fail('非法的文件名');
		}

		$r = $this->resolve($dir);

		if ($r === null || $r['real'] === false) {
			return $this->fail('目标目录不存在');
		}

		if (!$this->assertInside($r['real'])) {
			return $this->fail('路径越界：只能在 ' . self::ROOT . ' 之内操作');
		}

		if (!$this->assertNoSymlink($r['abs'])) {
			return $this->fail('拒绝操作：路径中存在符号链接');
		}

		$target = $r['real'] . '/' . $name;

		/* 目标名已存在且是符号链接时拒绝：guardWrite 只校验了父目录，
		 * 若直接在目标上 file_put_contents / fopen('wb') 会跟随 symlink，
		 * 站点用户可在自己目录预置指向 ROOT 外的链接，诱导面板（root）写穿。 */
		if (is_link($target)) {
			return $this->fail('拒绝操作：目标路径是符号链接');
		}

		if (!$this->assertNotDenied($target)) {
			return $this->fail('该路径属于受保护区域，禁止操作');
		}

		return $target;
	}

	/**
	 * 清洗文件名：只保留 basename，剔除分隔符与控制字符
	 *
	 * @param string $name
	 * @return string 清洗后的名字；非法返回空串
	 */
	private function safeName($name)
	{
		if (!is_string($name)) {
			return '';
		}

		/* 剔除全部 C0 控制字符与 DEL（不只是 NUL）：换行会把一条审计记录拆成
		 * 两行、ESC 可在终端/7z 输出里伪造内容，DEL 在部分文件系统上非法。
		 * 清洗后为空（例如名字只有换行）则由下面的空值判断拒绝。 */
		$name = preg_replace('/[\x00-\x1F\x7F]/', '', $name);

		if (!is_string($name)) {
			return '';
		}

		$name = str_replace('\\', '/', $name);
		$name = basename($name);

		if ($name === '' || $name === '.' || $name === '..') {
			return '';
		}

		// 注意：basename() 已把 $name 折叠为单段，上面精确匹配 '..' 即可拦住穿越；
		// 不再用 strpos 子串匹配，否则 .../..x/a..b 等合法文件名会被误伤。

		return $name;
	}

	/* ==================================================================
	 * 公开接口（返回结构与 host.api.php / docker.api.php 完全一致）
	 * ================================================================ */

	/**
	 * 列举目录
	 *
	 * @param string $dir 相对 ROOT 的路径
	 * @return array
	 */
	public function ls($dir)
	{
		$path = $this->guardRead($dir);

		if (is_array($path)) {
			return $path;
		}

		if (!is_dir($path)) {
			return $this->fail('不是一个目录');
		}

		// 复用用户侧 ls()：它自带类型判定、图标、写权限探测与编码转换。
		// 传入 MAX_LIST + 1 让 ls() 提前停止，避免大目录全量列举后才截断。
		$items = ls($path, $path, null, null, self::MAX_LIST + 1);

		if (!is_array($items)) {
			return $this->fail('目录无法读取（权限不足或已被移除）');
		}

		$list = array();
		$total = 0;

		foreach ($items as $it) {
			if (++$total > self::MAX_LIST) {
				break;
			}

			// ls() 返回的 info 是 stat() 数组：2=mode, 7=size, 9=mtime
			$info = isset($it['info']) ? $it['info'] : array();
			$name = isset($it['filename']) ? $it['filename'] : '';

			$list[] = array(
				'name'     => $name,
				'type'     => isset($it['type']) ? $it['type'] : 'unknown',
				'dir'      => !empty($it['dir']),
				'size'     => isset($info[7]) ? intval($info[7]) : 0,
				'mtime'    => isset($info[9]) ? intval($info[9]) : 0,
				'mode'     => isset($info[2]) ? substr(decoct($info[2]), -4) : '',
				'writable' => !empty($it['writable']),
				'icon'     => isset($it['type']) ? $it['type'] : 'unknown',
			);
		}

		$rel = substr($path, strlen(self::ROOT));

		if ($rel === '' || $rel === false) {
			$rel = '/';
		}

		return array(
			'success'  => true,
			'msg'      => '',
			'list'     => $list,
			'cwd'      => $rel,
			'parent'   => $this->parentOf($rel),
			'truncated'=> $total > self::MAX_LIST,
			'root'     => self::ROOT,
		);
	}

	/**
	 * 读取文本文件内容
	 *
	 * @param string $dir
	 * @param string $name
	 * @return array
	 */
	public function readFile($dir, $name)
	{
		$path = $this->guardRead($dir, $name);

		if (is_array($path)) {
			return $path;
		}

		if (is_dir($path)) {
			return $this->fail('不能读取目录');
		}

		$size = @filesize($path);

		if ($size !== false && $size > self::MAX_READ) {
			return $this->fail('文件过大（' . $this->humanSize($size) . '），超过 '
				. $this->humanSize(self::MAX_READ) . ' 上限，请改用下载');
		}

		/* filesize() 与读取之间存在竞态：站点用户可在校验后把文件迅速写大，
		 * 使 root 把数 GB 内容读进内存（面板 OOM）。读取时直接限长，
		 * 多读 1 字节用于判定是否超限，不依赖先前的 filesize 结果。 */
		$content = @file_get_contents($path, false, null, 0, self::MAX_READ + 1);

		if ($content === false) {
			return $this->fail('文件读取失败（权限不足）');
		}

		if (strlen($content) > self::MAX_READ) {
			return $this->fail('文件过大（超过 ' . $this->humanSize(self::MAX_READ)
				. ' 上限），请改用下载');
		}

		/* 后台编辑器没有编码选择：非 UTF-8（GBK/BIG5）或二进制内容被浏览器
		 * 解码后会带上替换字符，用户一旦点保存就会把原文件写坏。读取阶段直接
		 * 拒绝，提示改用下载后编辑。 */
		$valid_utf8 = function_exists('mb_check_encoding')
			? mb_check_encoding($content, 'UTF-8')
			: (preg_match('//u', $content) === 1);

		if (!$valid_utf8) {
			return $this->fail('文件不是有效的 UTF-8 文本（可能为 GBK 或二进制），为避免保存时损坏原文件，请下载后编辑');
		}

		return array('success' => true, 'msg' => '', 'content' => $content, 'encoding' => 'utf-8');
	}

	/**
	 * 写入文本文件
	 *
	 * @param string $dir
	 * @param string $name
	 * @param string $content
	 * @return array
	 */
	public function writeFile($dir, $name, $content)
	{
		$target = $this->guardWrite($dir, $name);

		if (is_array($target)) {
			return $target;
		}

		if (file_exists($target) && is_dir($target)) {
			return $this->fail('同名目录已存在');
		}

		/* 直接 file_put_contents 会先截断旧文件；磁盘满/配额超限时虽然返回
		 * 实际字节数，但旧内容已经丢失。先写同目录临时文件，校验长度后
		 * 原子替换，失败时保留原文件。 */
		$expect = strlen(strval($content));
		/* 临时名必须随机且独占创建（'xb'）：站点目录对站点用户可写，若沿用
		 * 可预测的 pid 命名，用户可预置同名符号链接，诱导面板（root）把内容
		 * 写穿到 /etc 等目录。O_EXCL 在目标已存在（含悬空链接）时直接失败。 */
		$tmp = $target . '.ep-tmp.' . $this->randToken();
		$fp = @fopen($tmp, 'xb');

		if (!$fp) {
			return $this->fail('写入失败：' . $this->lastError());
		}

		$written = 0;
		$write_ok = true;

		while ($written < $expect) {
			$n = @fwrite($fp, substr($content, $written, 8192));

			if ($n === false || $n === 0) {
				$write_ok = false;
				break;
			}

			$written += $n;
		}

		$flushed = @fflush($fp);
		$closed = @fclose($fp);

		// 磁盘满 / 配额超限时 fwrite/fflush 可能短写或失败，原实现只判 false，
		// 截断的文件仍报「已保存」，面板编辑器随后读到残缺内容。
		if (!$write_ok || !$flushed || !$closed || $written !== $expect) {
			@unlink($tmp);
			$this->auditFile('writeFile', $target, 'error', array('bytes' => $written, 'expected' => $expect));
			return $this->fail('写入不完整（' . intval($written) . '/' . $expect . ' 字节），请检查磁盘空间');
		}

		$old_mode = 0644;
		$meta_ref = dirname($target);

		if (file_exists($target)) {
			$meta_ref = $target;
			$perms = @fileperms($target);

			if ($perms !== false) {
				$old_mode = $perms & 0777;
			}
		}

		/* 面板常以 root 运行，rename 会把文件属主变成 root，导致站点进程
		 * 随后无法读写：覆盖时沿用旧文件属主/权限，新建时继承父目录属主。 */
		$this->adoptMeta($tmp, $meta_ref, $old_mode);

		if (!@rename($tmp, $target)) {
			@unlink($tmp);
			return $this->fail('保存失败：无法替换目标文件');
		}

		$this->auditFile('writeFile', $target, 'success', array('bytes' => $expect));

		return array('success' => true, 'msg' => '已保存', 'bytes' => $expect);
	}

	/**
	 * 上传（支持分片）
	 *
	 * 分片策略：每片先落到系统临时目录的独立子目录，收到最后一片时按序号
	 * 顺序合并到目标文件，然后清理临时目录。中途失败不会污染目标文件。
	 *
	 * @param string $dir         目标目录
	 * @param string $name        文件名
	 * @param int    $chunkIndex  当前片序号，从 0 开始
	 * @param int    $totalChunks 总片数
	 * @return array
	 */
	public function upload($dir, $name, $chunkIndex = 0, $totalChunks = 1)
	{
		$target = $this->guardWrite($dir, $name);

		if (is_array($target)) {
			return $target;
		}

		if (!isset($_FILES['file'])) {
			return $this->fail('没有收到上传内容');
		}

		$f = $_FILES['file'];

		/* 上传字段被构造成 file[] 时 $_FILES['file']['tmp_name'] 是数组：
		 * is_uploaded_file()/move_uploaded_file() 在 PHP 8 会抛 TypeError。
		 * 必须要求 tmp_name 是字符串，而不仅仅是非空。 */
		if (!is_array($f) || !isset($f['tmp_name']) || !is_string($f['tmp_name'])
			|| $f['tmp_name'] === '' || !is_uploaded_file($f['tmp_name'])) {
			return $this->fail('非法的上传来源');
		}

		/* UPLOAD_ERR_PARTIAL 时 tmp_name 仍是有效的上传文件，is_uploaded_file()
		 * 会放行，但内容只有半截；单分片路径随后 rename 覆盖原文件并回报成功，
		 * 原有文件被无声截断。其它非 0 错误码同理（超限 / 无临时目录等）。 */
		if (isset($f['error']) && (!is_scalar($f['error']) || intval($f['error']) !== UPLOAD_ERR_OK)) {
			$code = is_scalar($f['error']) ? intval($f['error']) : -1;
			return $this->fail('上传未完成（错误码 ' . $code . '）');
		}

		$totalChunks = intval($totalChunks);
		$chunkIndex = intval($chunkIndex);

		if ($totalChunks < 1) {
			$totalChunks = 1;
		}

		// 上限保护：分片数过大会让合并循环长时间占用 PHP-FPM 工作进程
		if ($totalChunks > 100000) {
			return $this->fail('分片数量过多');
		}

		if ($chunkIndex < 0 || $chunkIndex >= $totalChunks) {
			return $this->fail('非法的分片序号');
		}

		// 单分片：直接落盘，无需临时目录中转
		if ($totalChunks === 1) {
			$meta_ref = dirname($target);
			$meta_mode = 0644;

			if (file_exists($target)) {
				$meta_ref = $target;
				$perms = @fileperms($target);

				if ($perms !== false) {
					$meta_mode = $perms & 0777;
				}
			}

			if (!@move_uploaded_file($f['tmp_name'], $target)) {
				return $this->fail('保存失败：' . $this->lastError());
			}

			/* PHP 上传临时文件属主为 root 且常为 0600：直接 move 会让站点
			 * 用户读不到/改不了上传文件，落盘后立即继承旧文件或父目录属主。 */
			$this->adoptMeta($target, $meta_ref, $meta_mode);
			$size = @filesize($target);
			$this->auditFile('upload', $target, 'success', array('bytes' => $size));

			return array('success' => true, 'msg' => '上传完成', 'saved' => basename($target), 'bytes' => $size);
		}

		// 多分片：写入以目标路径哈希命名的临时目录，避免并发上传互相覆盖。
		// 目录放在 safe_dir 私有缓存区（0700）而非 /tmp：站点用户可写 /tmp，
		// 预置同名目录/符号链接可读取或篡改分片内容。
		$tmpDir = $this->chunkDir($target);

		if ($tmpDir === '') {
			return $this->fail('无法创建分片临时目录');
		}

		if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0700, true)) {
			return $this->fail('无法创建分片临时目录');
		}

		$part = $tmpDir . '/' . str_pad((string)$chunkIndex, 6, '0', STR_PAD_LEFT);

		if (!@move_uploaded_file($f['tmp_name'], $part)) {
			return $this->fail('分片 ' . ($chunkIndex + 1) . ' 保存失败');
		}

		// 只有当最后一片到达时才合并；前端可能乱序，故按最后一片的序号判定
		if ($chunkIndex !== $totalChunks - 1) {
			return array('success' => true, 'msg' => '分片 ' . ($chunkIndex + 1) . '/' . $totalChunks . ' 已接收',
				'done' => false, 'bytes' => 0);
		}

		// 先合并到同目录临时文件，全部成功后再 rename 覆盖目标：
		// 旧实现直接 fopen($target,'wb')，只要分片缺失/中途失败，目标文件已被
		// 截断成半截且不会回滚（原有同名文件永久丢失）。临时名用随机串，
		// 避免站点用户预置符号链接诱导 root 写穿。
		$tmpOut = $target . '.ep_upload_' . $this->randToken();

		if (file_exists($tmpOut) || is_link($tmpOut)) {
			$this->cleanupDir($tmpDir);
			return $this->fail('目标目录存在同名临时文件，请稍后重试');
		}

		$out = @fopen($tmpOut, 'xb');

		if (!$out) {
			$this->cleanupDir($tmpDir);
			return $this->fail('无法写入目标文件：' . $this->lastError());
		}

		$bytes = 0;

		for ($i = 0; $i < $totalChunks; ++$i) {
			$p = $tmpDir . '/' . str_pad((string)$i, 6, '0', STR_PAD_LEFT);
			$in = @fopen($p, 'rb');

			if (!$in) {
				fclose($out);
				@unlink($tmpOut);
				$this->cleanupDir($tmpDir);
				return $this->fail('分片 ' . ($i + 1) . ' 缺失，合并中止');
			}

			while (!feof($in)) {
				$buf = fread($in, 8192);

				if ($buf === false) {
					fclose($in);
					fclose($out);
					@unlink($tmpOut);
					$this->cleanupDir($tmpDir);
					return $this->fail('分片读取失败');
				}

				// 磁盘满时 fwrite 返回已写字节数而非 false，原实现只判 false，
				// 合并出的文件被静默截断，rename 后仍提示「上传完成」。
				$off = 0;
				$blen = strlen($buf);
				$write_failed = false;

				while ($off < $blen) {
					$n = @fwrite($out, $off === 0 ? $buf : substr($buf, $off, 8192));

					if ($n === false || $n === 0) {
						$write_failed = true;
						break;
					}

					$off += $n;
				}

				if ($write_failed || $off !== $blen) {
					fclose($in);
					fclose($out);
					@unlink($tmpOut);
					$this->cleanupDir($tmpDir);
					return $this->fail('分片合并写入失败（磁盘空间不足？）');
				}

				$bytes += $off;
			}

			fclose($in);
		}

		// fclose 失败通常意味着缓冲区落盘失败（磁盘满），此时合并结果不可信。
		if (!fclose($out)) {
			@unlink($tmpOut);
			$this->cleanupDir($tmpDir);
			return $this->fail('合并文件落盘失败（磁盘空间不足？）');
		}

		$meta_ref = dirname($target);
		$meta_mode = 0644;

		if (file_exists($target)) {
			$meta_ref = $target;
			$perms = @fileperms($target);

			if ($perms !== false) {
				$meta_mode = $perms & 0777;
			}
		}

		if (!@rename($tmpOut, $target)) {
			@unlink($tmpOut);
			$this->cleanupDir($tmpDir);
			return $this->fail('合并完成但写入目标失败：' . $this->lastError());
		}

		$this->adoptMeta($target, $meta_ref, $meta_mode);
		$this->cleanupDir($tmpDir);

		$this->auditFile('upload', $target, 'success', array('bytes' => $bytes, 'chunks' => $totalChunks));

		return array('success' => true, 'msg' => '上传完成', 'saved' => basename($target), 'bytes' => $bytes);
	}

	/**
	 * 下载（流式输出，不走 JSON）
	 *
	 * 必须流式：一次性 file_get_contents + echo 会把整个文件读进内存，
	 * 大文件直接撑爆 PHP memory_limit。同时支持 HTTP Range 以实现断点续传。
	 *
	 * @param string $dir
	 * @param string $name
	 * @param string $range HTTP Range 头
	 * @return void 本方法直接输出并 exit
	 */
	public function download($dir, $name, $range = '')
	{
		$path = $this->guardRead($dir, $name);

		if (is_array($path)) {
			$this->auditFile('download', is_string($dir) ? $dir : '-', 'error', array('msg' => $path['msg']));
			header('Content-Type: application/json; charset=utf-8');
			exit(json_encode($path));
		}

		if (is_dir($path)) {
			header('Content-Type: application/json; charset=utf-8');
			exit(json_encode($this->fail('目录不支持下载，请先打包')));
		}

		$size = @filesize($path);

		/* guardRead 到 filesize 之间文件可能被删除/替换（站点用户可写自己的目录）。
		 * filesize 返回 false 时 $size - 1 = -1，会先发出 Content-Length: 0 再读文件。 */
		if ($size === false || $size < 0) {
			header('Content-Type: application/json; charset=utf-8');
			exit(json_encode($this->fail('文件信息读取失败，可能已被移动或删除')));
		}

		$start = 0;
		$end = $size - 1;
		$is_range = false;

		// Range: bytes=start-end / bytes=start- / bytes=-suffix
		if (is_string($range) && preg_match('/bytes=(\d*)-(\d*)/', $range, $m)) {
			$has_start = ($m[1] !== '');
			$has_end = ($m[2] !== '');

			if ($has_start) {
				$start = intval($m[1]);

				if ($has_end) {
					$end = intval($m[2]);
				}
			}
			else if ($has_end) {
				/* 后缀范围 bytes=-N 表示最后 N 字节。此处不能把 N 当作 end：
				 * 原实现先算 start=size-N，随后又无条件把 end 设为 N，大小文件
				 * 都会触发 start>end 被重置为整文件，断点续传取回错误内容。 */
				$start = max(0, $size - intval($m[2]));
				$end = $size - 1;
			}

			if ($start > $end || $start >= $size) {
				$start = 0;
				$end = $size - 1;
			}

			if ($end >= $size) {
				$end = $size - 1;
			}

			$is_range = true;
		}

		/* 必须先成功打开并定位文件再发 Content-Length/206：否则 fopen 失败时
		 * 已声明的长度与实际 JSON 错误体不一致，客户端会一直等待剩余字节。 */
		$fp = @fopen($path, 'rb');

		if (!$fp) {
			header('Content-Type: application/json; charset=utf-8');
			exit(json_encode($this->fail('文件无法打开')));
		}

		if ($start > 0 && fseek($fp, $start) !== 0) {
			fclose($fp);
			header('Content-Type: application/json; charset=utf-8');
			exit(json_encode($this->fail('文件定位失败，请重试')));
		}

		$length = $end - $start + 1;

		// 文件名里的引号与换行会破坏 Content-Disposition，必须清掉
		$safe = str_replace(array('"', "\r", "\n"), '', basename($path));

		if ($is_range) {
			header('HTTP/1.1 206 Partial Content');
			header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
		}

		header('Content-Type: application/octet-stream');
		header('Content-Disposition: attachment; filename="' . $safe . '"; filename*=UTF-8\'\'' . rawurlencode(basename($path)));
		header('Content-Length: ' . $length);
		header('Accept-Ranges: bytes');
		header('X-Content-Type-Options: nosniff');

		// 释放会话锁：下载可能持续很久，不释放会阻塞该用户后续所有请求
		if (function_exists('session_write_close')) {
			@session_write_close();
		}

		$sent = 0;

		while ($sent < $length) {
			$read = min(8192, $length - $sent);
			$buf = fread($fp, $read);

			// 文件在传输中被截断/删除时 fread 会返回 false 或空串；继续按
			// 请求长度累加会让 Content-Length 与实际输出不一致。
			if ($buf === false || $buf === '') {
				break;
			}

			echo $buf;
			$sent += strlen($buf);
			flush();
		}

		fclose($fp);
		$this->auditFile('download', $path, 'success', array('bytes' => $sent));
		exit;
	}

	/**
	 * 新建目录
	 *
	 * @param string $dir  父目录
	 * @param string $name 新目录名
	 * @return array
	 */
	public function mkdir($dir, $name)
	{
		$target = $this->guardWrite($dir, $name);

		if (is_array($target)) {
			return $target;
		}

		if (file_exists($target)) {
			return $this->fail('同名文件或目录已存在');
		}

		if (!@mkdir($target, 0755, true)) {
			return $this->fail('创建失败：' . $this->lastError());
		}

		// root 新建目录默认属主 root 0755，站点用户无法在其中建文件：继承父目录属主。
		$this->adoptMeta($target, dirname($target));
		$this->auditFile('mkdir', $target, 'success', array());

		return array('success' => true, 'msg' => '目录已创建', 'path' => $this->relOf($target));
	}

	/**
	 * 重命名
	 *
	 * @param string $dir
	 * @param string $srcName
	 * @param string $dstName
	 * @return array
	 */
	public function rename($dir, $srcName, $dstName)
	{
		$src = $this->guardRead($dir, $srcName);

		if (is_array($src)) {
			return $src;
		}

		if ($src === self::ROOT) {
			return $this->fail('根目录不可重命名');
		}

		$dst = $this->guardWrite($dir, $dstName);

		if (is_array($dst)) {
			return $dst;
		}

		if (file_exists($dst)) {
			return $this->fail('目标名称已存在');
		}

		if (!@rename($src, $dst)) {
			return $this->fail('重命名失败：' . $this->lastError());
		}

		$this->auditFile('rename', $src, 'success', array('to' => $dst));

		return array('success' => true, 'msg' => '已重命名', 'path' => $this->relOf($dst));
	}

	/**
	 * 复制（文件与目录均可）
	 *
	 * @param string $dir
	 * @param string $srcName
	 * @param string $dstName
	 * @return array
	 */
	public function copy($dir, $srcName, $dstName)
	{
		$src = $this->guardRead($dir, $srcName);

		if (is_array($src)) {
			return $src;
		}

		$dst = $this->guardWrite($dir, $dstName);

		if (is_array($dst)) {
			return $dst;
		}

		if (file_exists($dst)) {
			return $this->fail('目标名称已存在');
		}

		$count = 0;

		if (is_dir($src)) {
			if (!@mkdir($dst, 0755, true)) {
				return $this->fail('无法创建目标目录');
			}

			// mycopydir 的 $count 是引用传递，必须传变量不能直接传字面量
			$ok = mycopydir($src, $dst, $count);
		}
		else {
			$ok = @copy($src, $dst);
			$count = 1;
		}

		if (!$ok) {
			// 复制目录中途失败时目标目录已建好、只复制了一部分；清理掉，
			// 避免用户看到「复制失败」但目录里留下难以辨认的半成品。
			if (is_dir($dst) && function_exists('myrmdir')) {
				$cleaned = 0;
				@myrmdir($dst, $cleaned);
			}

			return $this->fail('复制失败：' . $this->lastError());
		}

		/* root 复制出的文件/目录默认属主 root：继承源文件属主与权限，
		 * 否则站点用户无法修改复制出来的文件。 */
		if (is_dir($src)) {
			$this->adoptTreeMeta($dst, $src);
		}
		else {
			$perms = @fileperms($src);
			$this->adoptMeta($dst, $src, $perms !== false ? ($perms & 0777) : 0644);
		}

		$this->auditFile('copy', $src, 'success', array('to' => $dst, 'count' => $count));

		return array('success' => true, 'msg' => '已复制', 'count' => $count);
	}

	/**
	 * 移动
	 *
	 * @param string $dir
	 * @param string $srcName
	 * @param string $dstDir 目标目录（相对 ROOT）
	 * @return array
	 */
	public function move($dir, $srcName, $dstDir)
	{
		$src = $this->guardRead($dir, $srcName);

		if (is_array($src)) {
			return $src;
		}

		if ($src === self::ROOT) {
			return $this->fail('根目录不可移动');
		}

		$dstBase = $this->guardRead($dstDir);

		if (is_array($dstBase)) {
			return $dstBase;
		}

		if (!is_dir($dstBase)) {
			return $this->fail('目标不是一个目录');
		}

		$dst = $dstBase . '/' . basename($src);

		if (!$this->assertNotDenied($dst)) {
			return $this->fail('目标路径属于受保护区域');
		}

		if (file_exists($dst)) {
			return $this->fail('目标已存在同名项');
		}

		if (!@rename($src, $dst)) {
			return $this->fail('移动失败：' . $this->lastError());
		}

		$this->auditFile('move', $src, 'success', array('to' => $dst));

		return array('success' => true, 'msg' => '已移动', 'path' => $this->relOf($dst));
	}

	/**
	 * 删除（单个）
	 *
	 * @param string $dir
	 * @param string $name
	 * @return array
	 */
	public function delete($dir, $name)
	{
		$path = $this->guardRead($dir, $name);

		if (is_array($path)) {
			return $path;
		}

		if ($path === self::ROOT) {
			return $this->fail('根目录不可删除');
		}

		$count = 0;

		if (is_dir($path)) {
			$ok = myrmdir($path, $count);
		}
		else {
			$ok = @unlink($path);
			$count = 1;
		}

		if (!$ok) {
			$this->auditFile('delete', $path, 'error', array('msg' => '删除失败'));
			return $this->fail('删除失败：' . $this->lastError());
		}

		$this->auditFile('delete', $path, 'success', array('count' => $count));

		return array('success' => true, 'msg' => '已删除', 'count' => $count);
	}

	/**
	 * 批量删除（部分失败不整体回滚，逐项记录）
	 *
	 * @param string $dir
	 * @param array  $names
	 * @return array
	 */
	public function batchDelete($dir, $names)
	{
		if (!is_array($names)) {
			return $this->fail('没有选择任何文件');
		}

		/* names[] 可被构造为嵌套数组（如 names[0][]=x）：元素参与路径拼接时
		 * 会被 PHP 转成字符串 "Array"，从而误命中名为 Array 的真实文件。
		 * 批量删除只接受非空字符串元素。 */
		$list = array();

		foreach ($names as $name) {
			if (is_string($name) && $name !== '') {
				$list[] = $name;
			}
		}

		if (empty($list)) {
			return $this->fail('没有选择任何文件');
		}

		$count = 0;
		$failed = array();

		foreach ($list as $name) {
			$r = $this->delete($dir, $name);

			if (is_array($r) && !empty($r['success'])) {
				$count += isset($r['count']) ? intval($r['count']) : 1;
			}
			else {
				$failed[] = array('name' => strval($name), 'msg' => is_array($r) ? $r['msg'] : '未知错误');
			}
		}

		return array(
			'success' => true,
			'msg'     => empty($failed) ? ('已删除 ' . $count . ' 项') : ('已删除 ' . $count . ' 项，' . count($failed) . ' 项失败'),
			'count'   => $count,
			'failed'  => $failed,
		);
	}

	/**
	 * 修改权限
	 *
	 * @param string $dir
	 * @param string $name
	 * @param string $mode 八进制字符串，如 '0755'
	 * @return array
	 */
	public function chmod($dir, $name, $mode)
	{
		$path = $this->guardRead($dir, $name);

		if (is_array($path)) {
			return $path;
		}

		if ($path === self::ROOT) {
			return $this->fail('根目录不允许修改权限');
		}

		// 只接受 3-4 位八进制，杜绝 '; rm -rf /' 之类被拼进命令
		$mode = trim(strval($mode));

		if (!preg_match('/^0?[0-7]{3}$/', $mode)) {
			return $this->fail('权限格式应为三位八进制，如 755');
		}

		$oct = octdec(ltrim($mode, '0'));

		if ($oct < 0 || $oct > 07777) {
			return $this->fail('权限值超出范围');
		}

		if (!@chmod($path, $oct)) {
			return $this->fail('修改权限失败：' . $this->lastError());
		}

		$this->auditFile('chmod', $path, 'success', array('mode' => $mode));

		return array('success' => true, 'msg' => '权限已修改', 'mode' => $mode);
	}

	/**
	 * 打包为 zip（批量下载）
	 *
	 * @param string $dir
	 * @param array  $names
	 * @param string $zipName 输出的包名（不含扩展名）
	 * @return array
	 */
	public function compress($dir, $names, $zipName = '')
	{
		if (!is_array($names) || empty($names)) {
			return $this->fail('没有选择任何文件');
		}

		$base = $this->guardRead($dir);

		if (is_array($base)) {
			return $base;
		}

		if (!is_file(self::BIN_7Z)) {
			return $this->fail('打包工具不可用：' . self::BIN_7Z);
		}

		// 白名单清洗：包名只允许中英文、数字、下划线、连字符与点
		$defaultName = 'archive-' . date('Ymd-His');
		$zipName = trim(strval($zipName));

		if ($zipName === '') {
			$zipName = $defaultName;
		}

		$clean = preg_replace('/[^A-Za-z0-9_\-\.\x{4e00}-\x{9fa5}]/u', '_', $zipName);

		// 输入不是合法 UTF-8 时 preg_replace 返回 null，不能让它继续参与路径拼接
		if (!is_string($clean)) {
			$clean = $defaultName;
		}

		// 去掉首尾的点/连字符：避免归档名被 7z 当成开关（如 -o/-tzip），也避免生成隐藏文件
		$zipName = trim($clean, '.-');

		if ($zipName === '' || $zipName === '.' || $zipName === '..') {
			$zipName = $defaultName;
		}

		$out = $this->guardWrite($dir, $zipName . '.zip');

		if (is_array($out)) {
			return $out;
		}

		// 7z 的 a 子命令会向已存在的归档追加/更新而不是重建：
		// 同名包会把本次选择之外的历史内容留在包里，必须拒绝。
		if (file_exists($out) || is_link($out)) {
			return $this->fail('同名压缩包已存在，请更换名称后重试');
		}

		$args = array();

		foreach ($names as $name) {
			$safe = $this->safeName($name);

			if ($safe === '') {
				continue;
			}

			// 逐个校验，避免混入越界项
			$chk = $this->guardRead($dir, $safe);

			if (is_array($chk)) {
				continue;
			}

			// guardRead 只检查目标自身及其路径段。若选中的是真实目录，其内部仍可能
			// 含指向 /etc 或其他站点的软链子目录，7z 递归打包时会跟进去以 root 读取。
			// 打包前整棵树扫描一遍，发现软链直接拒绝。
			if (is_dir($chk) && $this->treeHasSymlink($chk)) {
				return $this->fail('目录中包含符号链接，已拒绝打包：' . $safe);
			}

			$args[] = escapeshellarg($safe);
		}

		if (empty($args)) {
			return $this->fail('没有可打包的有效文件');
		}

		// 在目标目录内执行，7z 只接收文件名（不含路径），避免路径被当作参数解析；
		// `--` 终止开关解析，防止以 '-' 开头的文件名被 7z 当成选项（如 -o 输出目录）
		$cmd = 'cd ' . escapeshellarg($base) . ' && ' . escapeshellarg(self::BIN_7Z)
			. ' a -tzip -y ' . escapeshellarg(basename($out)) . ' -- ' . implode(' ', $args) . ' 2>&1';

		$lines = array();
		$code = 0;
		@exec(ep_cmd_timeout($cmd, 1800, 'EP_FILE_TIMEOUT'), $lines, $code);

		if ($code !== 0 || !is_file($out)) {
			return $this->fail('打包失败：' . implode(' ', array_slice($lines, -3)));
		}

		// 7z 以 root 创建的压缩包继承目标目录属主，站点用户可正常管理/删除。
		$this->adoptMeta($out, dirname($out), 0644);
		$size = @filesize($out);
		$this->auditFile('compress', $out, 'success', array('items' => count($args), 'bytes' => $size));

		return array(
			'success' => true,
			'msg'     => '打包完成',
			'file'    => $this->relOf($out),
			'name'    => basename($out),
			'size'    => $size,
		);
	}

	/**
	 * 校验 zip 条目路径：拒绝绝对路径、Windows 盘符与 .. 穿越。
	 * 解析失败或格式异常时按不安全处理（fail-closed）。
	 */
	private function zipEntriesSafe($zip)
	{
		$cmd = escapeshellarg(self::BIN_7Z) . ' l -slt ' . escapeshellarg($zip) . ' 2>&1';
		$cmd = ep_cmd_timeout($cmd, 600, 'EP_FILE_TIMEOUT');
		/* 海量条目 ZIP（每条 Path 行仅十余字节）可把 exec() 的 $lines 撑到数百 MB：
		 * 经 head 限制 8MiB/20 万行，并用 pipefail 保留 7z/超时退出码；超限时
		 * 上游收到 SIGPIPE 得到非零状态 → fail-closed 拒绝解压。 */
		if (DIRECTORY_SEPARATOR !== '\\' && is_executable('/bin/bash')) {
			$cmd = 'bash -o pipefail -c ' . escapeshellarg($cmd . ' | head -c 8388609 | head -n 200001');
		}
		$lines = array();
		$code = 0;
		@exec($cmd, $lines, $code);

		if ($code !== 0) {
			return false;
		}

		$inEntries = false;
		foreach ($lines as $line) {
			if (strpos($line, '----------') === 0) {
				$inEntries = true;
				continue;
			}
			if (!$inEntries) {
				continue;
			}
			// 解压软链会以 root 在目标目录创建链接，后续文件可能借它写到目录外，
			// 因此整包拒绝。7z 会把 DOS 属性与 Unix 模式一起输出（如
			// "A lrwxrwxrwx"），不能只看首字符；与 ep_archive_list_safe 同口径
			// 按独立 token 匹配软链权限位，避免带前缀时漏检。
			if (strpos($line, 'Attributes = ') === 0) {
				$attr = trim(substr($line, 13));

				if ($attr !== '' && preg_match('/(^|\s)[lL][rwxstST-]{9}($|\s)/', $attr)) {
					return false;
				}
			}
			if (strpos($line, 'Path = ') !== 0) {
				continue;
			}
			$p = str_replace('\\', '/', substr($line, 7));
			if ($p === '' || $p[0] === '/' || preg_match('#^[A-Za-z]:#', $p) || preg_match('#(^|/)\.\.(/|$)#', $p)) {
				return false;
			}
		}

		// 必须有条目区；否则说明输出格式不可识别，不能放行
		return $inEntries;
	}

	/**
	 * 递归检测目录中是否存在符号链接；无法判定时按不安全处理。
	 */
	private function containsSymlink($dir)
	{
		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ($it as $f) {
				if ($f->isLink()) {
					return true;
				}
			}
		}
		catch (Exception $e) {
			return true;
		}

		return false;
	}

	/**
	 * 解压 zip 到目标目录（仅支持 zip；目标目录必须在 ROOT 内）。
	 * 解压前做条目路径校验，解压后做符号链接校验。
	 *
	 * @param string $dir   压缩包所在目录
	 * @param string $name  压缩包文件名
	 * @param string $dest  目标目录（相对 ROOT），可选
	 * @return array
	 */
	public function extract($dir, $name, $dest = '')
	{
		$src = $this->guardRead($dir, $name);

		if (is_array($src)) {
			return $src;
		}

		if (is_dir($src)) {
			return $this->fail('只能解压文件');
		}

		if (strtolower(substr($src, -4)) !== '.zip') {
			return $this->fail('仅支持解压 .zip 文件');
		}

		if (!is_file(self::BIN_7Z)) {
			return $this->fail('解压工具不可用：' . self::BIN_7Z);
		}

		// 目标目录：默认与压缩包同目录
		if ($dest !== '' && $dest !== null) {
			$dstBase = $this->guardRead($dest);

			if (is_array($dstBase)) {
				return $dstBase;
			}

			if (!is_dir($dstBase)) {
				return $this->fail('目标目录不存在');
			}

			$outDir = $dstBase;
		}
		else {
			$outDir = dirname($src);
		}

		if (!$this->assertInside($outDir)) {
			return $this->fail('目标目录越界');
		}

		if (!$this->assertNotDenied($outDir)) {
			return $this->fail('目标目录属于受保护区域');
		}

		// zip-slip 防护：先解析条目，拒绝绝对路径 / 盘符 / .. 穿越
		if (!$this->zipEntriesSafe($src)) {
			return $this->fail('压缩包包含非法路径（疑似路径穿越），已拒绝解压');
		}

		// 临时目录名用随机串并先 mkdir 占位：旧实现是 md5(路径+微秒)，站点用户
		// 可在自己目录预置同名符号链接，诱导 root 把解压内容写到目标目录之外。
		// mkdir 在目标已存在（含符号链接）时失败 → 直接拒绝，不做任何解压。
		// 优先建在站点根锚点 ROOT（/home/ftp，root 拥有且站点用户不可写）：
		// 临时目录若落在站点用户可写目录内，用户可在 7z 解压后把目录改名并换成
		// 指向 /etc 的符号链接，诱导 root 列出并搬走系统文件。ROOT 权限异常
		// （组/其他可写）或不可写时回退目标目录，保证功能仍可用。
		$stage_base = self::ROOT;
		$root_perms = @fileperms($stage_base);

		if ($root_perms === false || ($root_perms & 0022) !== 0 || !is_writable($stage_base)) {
			$stage_base = $outDir;
		}

		$tmp = $stage_base . '/.ep_extract_' . $this->randToken();

		if (file_exists($tmp) || is_link($tmp) || !@mkdir($tmp, 0700, true)) {
			return $this->fail('无法创建解压临时目录');
		}

		$cmd = escapeshellarg(self::BIN_7Z) . ' x -y -o' . escapeshellarg($tmp) . ' ' . escapeshellarg($src) . ' 2>&1';
		$lines = array();
		$code = 0;
		@exec(ep_cmd_timeout($cmd, 1800, 'EP_FILE_TIMEOUT'), $lines, $code);

		if ($code !== 0 || !is_dir($tmp)) {
			$this->cleanupDir($tmp);
			return $this->fail('解压失败：' . implode(' ', array_slice($lines, -3)));
		}

		// 符号链接防护：解压产物含软链时可能被用于越界读取，直接拒绝
		if ($this->containsSymlink($tmp)) {
			$this->cleanupDir($tmp);
			return $this->fail('压缩包包含符号链接，已拒绝解压');
		}

		/* 逐项搬移到目标目录：先把已有同名目标挪进临时备份目录再放新产物，
		 * 任一步失败按逆序删除已放入的新项并恢复旧项（避免半个包覆盖到一半、
		 * 旧文件已被删却无法还原）；全部成功后 cleanupDir($tmp) 一并清掉备份。
		 * 同时把 root 解压产物属主继承为旧目标或目标目录属主，站点用户可读写。 */
		$ok = true;
		$dh = @opendir($tmp);

		if (!$dh) {
			$this->cleanupDir($tmp);
			return $this->fail('解压产物无法读取');
		}

		$moved = array();
		$prevDir = $tmp . '/.ep_prev_' . $this->randToken();
		$have_prev = false;

		while (($f = readdir($dh)) !== false) {
			if ($f === '.' || $f === '..') {
				continue;
			}

			$from = $tmp . '/' . $f;
			$to = $outDir . '/' . $f;
			$had_prev = false;
			$prev_path = $prevDir . '/' . $f;

			if (file_exists($to) || is_link($to)) {
				if (!$have_prev) {
					if (!@mkdir($prevDir, 0700, true)) {
						$ok = false;
						break;
					}
					$have_prev = true;
				}

				if (!@rename($to, $prev_path)) {
					$ok = false;
					break;
				}

				$had_prev = true;
			}

			if (!@rename($from, $to)) {
				if ($had_prev) {
					@rename($prev_path, $to);
				}

				$ok = false;
				break;
			}

			$meta_ref = ($had_prev && !is_link($prev_path)) ? $prev_path : $outDir;
			$this->adoptTreeMeta($to, $meta_ref);

			$moved[] = array('to' => $to, 'prev' => $had_prev ? $prev_path : '');
		}

		closedir($dh);

		if (!$ok) {
			for ($i = count($moved) - 1; $i >= 0; --$i) {
				$m = $moved[$i];
				$this->removeEntry($m['to']);

				if ($m['prev'] !== '') {
					@rename($m['prev'], $m['to']);
				}
			}

			$this->cleanupDir($tmp);
			return $this->fail('解压产物写入目标目录失败');
		}

		$this->cleanupDir($tmp);

		$this->auditFile('extract', $src, 'success', array('to' => $this->relOf($outDir)));

		return array('success' => true, 'msg' => '解压完成', 'dir' => $this->relOf($outDir));
	}

	/* ==================================================================
	 * 内部辅助
	 * ================================================================ */

	/**
	 * 统一失败返回（与 host.api.php / docker.api.php 口径一致）
	 *
	 * @param string $msg
	 * @return array
	 */
	private function fail($msg)
	{
		return array('success' => false, 'msg' => $msg);
	}

	/**
	 * 让 root 创建/替换的文件继承站点属主与权限。
	 *
	 * 面板文件管理以 root 运行，move_uploaded_file / fopen / 7z 解压 / mkdir
	 * 产生的新文件默认属主 root（临时上传文件还常是 0600），站点 PHP-FPM/FTP
	 * 以站点 uid 运行会读不到或改不了。覆盖已有文件时沿用旧文件属主与权限；
	 * 新建时继承父目录属主（即站点用户），避免上传/建目录/复制/解压后站点失效。
	 *
	 * @param string   $path      目标路径
	 * @param string   $reference 属主参考（旧目标或父目录）
	 * @param int|null $mode      可选权限
	 * @return void
	 */
	private function adoptMeta($path, $reference, $mode = null)
	{
		if (!is_string($path) || $path === '' || is_link($path)) {
			return;
		}

		if (!file_exists($path)) {
			return;
		}

		if (is_string($reference) && $reference !== '') {
			$uid = @fileowner($reference);
			$gid = @filegroup($reference);

			if ($uid !== false) {
				@chown($path, intval($uid));
			}

			if ($gid !== false) {
				@chgrp($path, intval($gid));
			}
		}

		if ($mode !== null) {
			$m = intval($mode) & 0777;

			if ($m > 0) {
				@chmod($path, $m);
			}
		}
	}

	/**
	 * 目录树逐项继承属主（解压/复制目录用，不跟随符号链接）。
	 */
	private function adoptTreeMeta($path, $reference, $mode = null)
	{
		if (!is_string($path) || $path === '') {
			return;
		}

		$this->adoptMeta($path, $reference, $mode);

		if (!is_dir($path) || is_link($path)) {
			return;
		}

		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ($it as $f) {
				if ($f->isLink()) {
					continue;
				}

				$this->adoptMeta($f->getPathname(), $reference);
			}
		}
		catch (Exception $e) {
		}
	}

	/**
	 * 删除单个文件/目录（解压失败回滚用；不跟随符号链接）。
	 */
	private function removeEntry($path)
	{
		if (!is_string($path) || $path === '') {
			return;
		}

		if (is_link($path) || is_file($path)) {
			@unlink($path);
			return;
		}

		if (is_dir($path)) {
			if (function_exists('myrmdir')) {
				$count = 0;
				@myrmdir($path, $count);
			}
			else {
				$this->cleanupDir($path);
			}
		}
	}

	/**
	 * 审计（FM-23 / L4）。失败静默，绝不阻断业务。
	 *
	 * @param string $action
	 * @param string $target
	 * @param string $result
	 * @param array  $detail
	 * @return void
	 */
	private function auditFile($action, $target, $result, $detail = array())
	{
		if (!function_exists('audit')) {
			return;
		}

		audit('filemanager', $action, $target, $result, $detail);
	}

	/**
	 * 取相对 ROOT 的路径（供前端回显）
	 *
	 * @param string $abs
	 * @return string
	 */
	private function relOf($abs)
	{
		if (strpos($abs, self::ROOT) === 0) {
			$rel = substr($abs, strlen(self::ROOT));
			return $rel === '' ? '/' : $rel;
		}

		return $abs;
	}

	/**
	 * 取上级目录（不会越过 ROOT）
	 *
	 * @param string $rel
	 * @return string
	 */
	private function parentOf($rel)
	{
		$rel = trim(strval($rel));

		if ($rel === '' || $rel === '/') {
			return '';
		}

		$pos = strrpos(rtrim($rel, '/'), '/');

		if ($pos === false || $pos === 0) {
			return '/';
		}

		return substr($rel, 0, $pos);
	}

	/**
	 * 人类可读的文件大小
	 *
	 * @param int $bytes
	 * @return string
	 */
	private function humanSize($bytes)
	{
		$bytes = floatval($bytes);
		$units = array('B', 'KB', 'MB', 'GB', 'TB');
		$i = 0;

		while ($bytes >= 1024 && $i < count($units) - 1) {
			$bytes /= 1024;
			++$i;
		}

		return ($i === 0 ? intval($bytes) : number_format($bytes, 1)) . ' ' . $units[$i];
	}

	/**
	 * 取最后一次 PHP 文件操作错误
	 *
	 * @return string
	 */
	private function lastError()
	{
		$err = error_get_last();
		if (!is_array($err) || !isset($err['message'])) {
			return '未知错误';
		}
		$msg = $err['message'];
		// 脱敏：PHP 文件操作错误原文带绝对路径（如 file_get_contents(/home/ftp/...)），
		// 经 fail()/json_encode 回显浏览器即泄露服务器目录结构。剥掉站点根前缀，
		// 保留错误语义（哪个文件、什么错误）但不暴露绝对路径。
		$msg = preg_replace('#' . preg_quote(self::ROOT, '#') . '(?=/|$)#', '', $msg);
		return $msg;
	}

	/**
	 * 随机 token（临时文件/目录名用，避免可预测名被预置符号链接）
	 *
	 * @return string 十六进制串
	 */
	private function randToken()
	{
		if (function_exists('random_bytes')) {
			try {
				return bin2hex(random_bytes(8));
			}
			catch (Exception $e) {
				// 退回 uniqid（仅在 CSPRNG 不可用时）
			}
		}

		return str_replace('.', '', uniqid('', true)) . mt_rand(1000, 9999);
	}

	/**
	 * 分片上传的私有临时目录（safe_dir/.ep-cache/fm_uploads/<hash>）
	 *
	 * 不使用系统 /tmp：站点用户对 /tmp 可写，可预置同名目录或符号链接读取/篡改
	 * 分片。safe_dir 由面板独占写入（站点用户仅可读），无法预置链接。
	 *
	 * @param string $target 目标文件绝对路径
	 * @return string 目录路径；不可用时返回空串
	 */
	private function chunkDir($target)
	{
		$base = isset($GLOBALS['safe_dir']) ? rtrim($GLOBALS['safe_dir'], '/\\') : '';

		if ($base === '') {
			return '';
		}

		$dir = $base . '/.ep-cache/fm_uploads';

		if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
			return '';
		}

		@chmod($dir, 0700);

		$current = $dir . '/' . md5(strval($target));
		$this->sweepChunkDirs($dir, $current);

		return $current;
	}

	/**
	 * 清理中断的分片上传残留目录
	 *
	 * 分片流程只在「最后一片到达」时清理临时目录：浏览器中途关闭、网络中断或
	 * PHP-FPM 进程被杀后，已落盘的分片会永久留在 safe_dir 下。一次中断的大文件
	 * 上传可能留下数 GB 残片，长期运行足以把面板所在磁盘写满。
	 *
	 * 这里在每次分片上传时顺带清掉 24 小时内没有更新的同级目录。活跃上传会在
	 * 收到分片时刷新目录 mtime，不会被误删；正在使用的目录另外显式排除。
	 *
	 * @param string $base 分片根目录
	 * @param string $keep 当前上传正在使用的目录
	 * @return void
	 */
	private function sweepChunkDirs($base, $keep)
	{
		/* 低负载：大文件分片上传每片都会调用 chunkDir()，若每次都 glob 整个
		 * 分片根目录，数千分片即数千次全量目录枚举。清理的是 24 小时前的
		 * 残留目录，无需每片扫描：用标记文件把清理频率限制为最多每小时一次。 */
		$marker = $base . '/.last_sweep';
		$now = time();

		if (is_file($marker)) {
			$last = @filemtime($marker);

			if ($last !== false && ($now - $last) < 3600) {
				return;
			}
		}

		if (function_exists('ep_write_file_atomic')) {
			@ep_write_file_atomic($marker, strval($now), 0644);
		}
		else {
			@file_put_contents($marker, strval($now));
		}

		$dirs = @glob($base . '/*', GLOB_ONLYDIR);

		if (!is_array($dirs)) {
			return;
		}

		$expire = $now - 86400;

		foreach ($dirs as $d) {
			if ($d === $keep) {
				continue;
			}

			$mtime = @filemtime($d);

			if ($mtime !== false && $mtime < $expire) {
				$this->cleanupDir($d);
			}
		}
	}

	/**
	 * 递归清理临时目录（分片上传用后即焚）
	 *
	 * @param string $dir
	 * @return void
	 */
	private function cleanupDir($dir)
	{
		if (!is_dir($dir)) {
			return;
		}

		$count = 0;

		if (function_exists('myrmdir')) {
			myrmdir($dir, $count);
			return;
		}

		$files = @glob($dir . '/*');

		if (is_array($files)) {
			foreach ($files as $f) {
				@unlink($f);
			}
		}

		@rmdir($dir);
	}
}

?>
