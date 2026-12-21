<?php
require_once dirname(dirname(dirname(__FILE__))) . '/framework/login_guard.php';

class SessionControl extends Control
{
	public function __construct()
	{
		parent::__construct();
	}

	public function __destruct()
	{
		parent::__destruct();
	}

	/**
	 * 管理员登陆界面
	 * @return Ambigous <string, void, unknown>
	 *2013-5-21
	 */
	public function loginForm()
	{
		// login.html 读取 $img 决定是否展示验证码；未配置时未赋值会产生告警。
		$this->_tpl->assign('img', 0);

		if (daocall('setting', 'get', array('admin_login_img')) || !empty($_SESSION['login_force_captcha'])) {
			$this->_tpl->assign('img', 1);
		}

		/* 验证码图片的固有尺寸（与 initImg 的 number*25 x 40 保持一致），
		 * 模板输出 width/height 预留布局，避免图片到达时输入框横向跳动（CLS）。 */
		$img_sum = daocall('setting', 'get', array('admin_login_img_sum'));
		$img_number = !empty($img_sum) ? intval($img_sum) : 6;
		if ($img_number < 1 || $img_number > 20) {
			$img_number = 6;
		}
		$this->_tpl->assign('captcha_width', $img_number * 25);
		$this->_tpl->assign('captcha_height', 40);

		return $this->fetch('login.html');
	}

	/**
	 * 管理员修改密码界面
	 *
	 *2013-5-21
	 */
	public function changePasswordForm()
	{
		needRole('admin');
		$this->_tpl->display('changePassword.html');
	}

	/**
	 * Enter description here ...
	 */
	public function changePassword()
	{
		$this->require_post();
		needRole('admin');
		// 修改 kangle 管理口令并写本地配置可能较慢，只读会话：先释放文件会话锁。
		ep_session_release_lock();

		if ($GLOBALS['demo']) {
			$this->_tpl->assign('msg', '密码不能修改');
			return $this->_tpl->display('msg.html');
		}

		// 服务端校验：原实现对 oldpasswd 用 != 松散比较，且不校验新账号/口令。
		// ?oldpasswd[]=x 会触发数组比较告警；空账号写进 kangle 后管理员将无法登录。
		$old = ep_request_str('oldpasswd', '', null, false);
		$admin = ep_request_str('admin');
		$passwd = ep_request_str('passwd', '', null, false);
		$expect = (isset($GLOBALS['node_cfg']['localhost']['passwd']) && is_scalar($GLOBALS['node_cfg']['localhost']['passwd']))
			? strval($GLOBALS['node_cfg']['localhost']['passwd']) : '';

		if ($admin === '' || preg_match('/[\x00-\x1F\x7F]/', $admin)) {
			$this->_tpl->assign('msg', '管理员账号不能为空且不能包含控制字符');
		}
		else if (strlen($passwd) < 6 || strlen($passwd) > 128) {
			$this->_tpl->assign('msg', '新密码长度需在 6-128 个字符之间');
		}
		else if ($expect === '' || !hash_equals($expect, $old)) {
			$this->_tpl->assign('msg', '原密码不对!');
		}
		else {
			$ret = apicall('nodes', 'changeAdminInfo', array('localhost', $admin, $passwd));

			if ($ret) {
				// 本地 node.cfg.php 写失败时 kangle 侧口令已改、面板配置仍是旧口令，
				// 重启后管理信息会回退；不能仍提示「修改成功」。
				if ($this->resetAdminInfo($admin, $passwd)) {
					$this->_tpl->assign('msg', '修改管理信息成功');
				}
				else {
					$this->_tpl->assign('msg', '管理信息已生效，但本地配置写入失败（权限或磁盘空间不足），重启后可能恢复旧密码');
				}
			}
			else {
				$this->_tpl->assign('msg', '修改管理信息失败');
			}
		}

		return $this->_tpl->display('msg.html');
	}

	/**
	 *2013-5-21
	 *生成验证图片
	 */
	public function initImg()
	{
		$img_height = 40;
		$setting = daocall('setting', 'getAll', array());
		/* 该值来自安全设置页的文本框，未做数字校验。直接参与 `* 25` 时，
		 * 非数字字符串在 PHP 8 抛 TypeError（500），0/负数会让 imageCreate()
		 * 抛 ValueError。统一转 int 并夹到 1-20（宽度 25-500px）。
		 * GD 未安装时 imageCreate() 是未定义函数，同样会 500，先明确退出。 */
		$number = !empty($setting['admin_login_img_sum']) ? intval($setting['admin_login_img_sum']) : 6;

		if ($number < 1 || $number > 20) {
			$number = 6;
		}

		$img_width = $number * 25;
		$display_str = '123456789abcdefghijkmnpqrstuvwxyz';

		if (ep_request_str('action') === 'init') {
			if (!function_exists('imageCreate')) {
				exit();
			}

			$i = 0;
			$str = '';

			while ($i < $number) {
				// 验证码字符同样使用 CSPRNG，避免可预测随机序列
				$str .= $display_str[function_exists('random_int') ? random_int(0, strlen($display_str) - 1) : rand() % strlen($display_str)];
				++$i;
			}

			$_SESSION['admin_img_number'] = $str;
			$aimg = imageCreate($img_width, $img_height);
			$i = 1;

			while ($i <= 100) {
				imageString($aimg, 1, mt_rand(1, $img_width), mt_rand(1, $img_height), '*', imageColorAllocate($aimg, mt_rand(200, 255), mt_rand(200, 255), mt_rand(200, 255)));
				++$i;
			}

			$i = 0;

			while ($i < $number) {
				imageString($aimg, mt_rand(3, 5), $i * $img_width / $number + mt_rand(1, 10), mt_rand(1, $img_height / 2), $_SESSION['admin_img_number'][$i], imageColorAllocate($aimg, mt_rand(0, 100), mt_rand(0, 150), mt_rand(0, 200)));
				++$i;
			}

			Header('Content-type: image/png');
			ImagePng($aimg);
		}
	}

	public function upgrade()
	{
		/* 禁止匿名 GET 触发库结构升级：登录流程（login()）会在口令验证通过后
		 * 自动执行 upgrade_sql()；该动作只保留给已登录管理员的显式 POST，
		 * 匿名请求不得进入写库/装计划任务路径。 */
		$this->require_post();
		needRole('admin');
		$config_file = dirname(dirname(dirname(__FILE__))) . '/config.php';

		if (!file_exists($config_file)) {
			return $this->loginForm();
		}

		$easypanel = ep_db_version();

		if (!$easypanel) {
			return $this->loginForm();
		}

		$installVersion = apicall('install', 'getInstallVersion');

		if ($easypanel != NEXPANEL_VERSION) {
			$default_db = db_connect(null);

			if (!$default_db) {
				exit('不能打开数据库,请联系管理员');
			}

			if ($this->upgrade_sql($default_db)) {
				if (!apicall('install', 'writeVersion')) {
					exit('未能写入版本信息');
				}

				daocall('setting', 'add', array('NEXPANEL_VERSION', NEXPANEL_VERSION));
			}
			else {
				/* upgrade_sql() 返回 false 表示 upgrade.sql 里有非「重复列/表已存在」
				 * 的真实失败。原实现不区分结果，一律提示「升级完成」，用户会以为
				 * 已升级并继续使用旧库结构；版本号也未写入，下次请求重放。 */
				$this->_tpl->assign('msg', '升级失败：执行数据库升级脚本出错，版本未更新，请检查数据库权限或联系管理员');
				return $this->display('msg.html');
			}

			$this->_tpl->assign('msg', '升级完成,<a href=\'?c=session&a=loginForm\'>点这里登录</a>');
			return $this->display('msg.html');
		}

		return $this->loginForm();
	}

	public function login()
	{
		/* 只接受 POST：避免口令出现在 URL/访问日志，并阻断跨站 GET 触发登录（登录 CSRF）。 */
		$this->require_post();
		global $default_db;
		$setting = daocall('setting', 'getAll', array());

		/* 失败重答页同样展示验证码，先按配置输出固有宽高用于预留布局。 */
		$img_number = !empty($setting['admin_login_img_sum']) ? intval($setting['admin_login_img_sum']) : 6;
		if ($img_number < 1 || $img_number > 20) {
			$img_number = 6;
		}
		$this->_tpl->assign('captcha_width', $img_number * 25);
		$this->_tpl->assign('captcha_height', 40);

		/* T05-H3：登录防暴破。连续失败 10 次且在 60s 窗口内则临时锁定。 */
		if (!empty($_SESSION['login_fail']) && $_SESSION['login_fail'] >= 10 && (time() - (isset($_SESSION['login_fail_time']) ? $_SESSION['login_fail_time'] : 0)) < 60) {
			$this->_tpl->assign('msg', '登录尝试过于频繁，请 60 秒后再试');
			return $this->_tpl->display('login_error.html');
		}

		/* 会话级计数可被丢弃 Cookie 绕过，这里再按来源 IP 做一层落盘节流：
		 * 15 次失败 / 5 分钟窗口，成功登录或窗口过期后自动解除。 */
		$guard_wait = ep_login_guard_check('admin');

		if ($guard_wait > 0) {
			$this->_tpl->assign('msg', '登录尝试过于频繁，请 ' . $guard_wait . ' 秒后再试');
			return $this->_tpl->display('login_error.html');
		}

		/* 验证码：开启 admin_login_img，或触发暴破防护时强制校验（避免验证码“裸奔”可被绕过）。 */
		$need_captcha = !empty($setting['admin_login_img']) || !empty($_SESSION['login_force_captcha']);
		if ($need_captcha) {
			/* 严格字符串比较：避免 "0123" == "123" 的数值比较与数组入参告警。 */
			$img_input = ep_request_str('imgnumber', '', null, false);
			$img_expected = isset($_SESSION['admin_img_number']) ? (string) $_SESSION['admin_img_number'] : '';
			/* 一次性使用：无论校验成败都作废，避免解出一次验证码后被反复重放。 */
			unset($_SESSION['admin_img_number']);
			if ($img_expected === '' || $img_input === '' || $img_input !== $img_expected) {
				/* 验证码错误也计入失败节流：否则可无限刷新验证码刷登录接口，且
				 * 单字符验证码可被穷举而不消耗 IP/会话失败次数。 */
				$this->_noteLoginFail();
				ep_login_guard_fail('admin');
				$this->_tpl->assign('msg', '验证码错误');
				return $this->_tpl->display('login_error.html');
			}
		}

		load_lib('pub:db');

		/* 预认证路径：只接收标量。用户名 trim；口令保留原文（可能含首尾空格，
		 * trim 会改掉真实口令导致本可登录的账号失败）。 */
		$login_user = ep_request_str('username');
		$login_passwd = ep_request_str('passwd', '', null, false);

		if ($login_user === '' || $login_passwd === '') {
			$this->_noteLoginFail();
			ep_login_guard_fail('admin');
			$this->_tpl->assign('msg', '用户名或密码错误');
			return $this->_tpl->display('login_error.html');
		}

		$info = apicall('nodes', 'getWhmInfo', array($login_user, $login_passwd));

		if (!$info) {
			// 登录失败统一提示账号或密码错误，避免“kangle 通信失败”误导
			$this->_noteLoginFail();
			ep_login_guard_fail('admin');
			$this->_tpl->assign('msg', '用户名或密码错误');
			return $this->_tpl->display('login_error.html');
		}

		$kangle_type = $info->get('type');
		$kangle_home = $info->get('kangle_home');
		$config_file = dirname(dirname(dirname(__FILE__))) . '/config.php';

		if (!file_exists($config_file)) {
			$str = "<?php\r\n";
			$str .= '$GLOBALS[\'safe_dir\'] = ';

			if ($kangle_home) {
				/* kangle_home 来自远端 kangle 的握手响应，会拼进单引号 PHP 字符串：
				 * 含 `'` 或 `\` 时会闭合字符串并注入任意 PHP 代码到 config.php。
				 * 先做单引号字符串转义（反斜杠必须先处理）；非标量按空串处理。 */
				$kangle_home = is_scalar($kangle_home) ? strval($kangle_home) : '';
				$kangle_home_php = str_replace(array('\\', "'"), array('\\\\', "\\'"), $kangle_home);
				$str .= '\'' . $kangle_home_php . 'etc/\'';
			}
			else {
				$str .= 'dirname(__FILE__).\'/../../etc/\'';
			}

			$str .= ";\r\n";
			$str .= "\$GLOBALS['db_cfg']['default']=array('dsn'=>'sqlite:'.\$GLOBALS['safe_dir'].'vhs.db');\r\n";
			$str .= "\$GLOBALS['node_db']='sqlite';\r\n";
			$str .= "define('DAO_SQLITE_DRIVER',1);\r\n";
			$str .= "@include_once \$GLOBALS['safe_dir'].'node.cfg.php';\r\n";
			// 原子写入：临时文件完整写入并设权限后再 rename。旧实现直接 fopen('w')
			// 截断，并发首次登录/短写失败时可能留下半截 config.php，或 unlink 掉
			// 另一请求刚写好的有效配置，后续所有请求白屏。
			if (!ep_write_file_atomic($config_file, $str, 0644)) {
				trigger_error('配置文件写入不完整:' . $config_file);
				$this->_tpl->assign('msg', '无法生成 config.php，请检查面板目录权限与磁盘空间后重试');
				return $this->_tpl->display('login_error.html');
			}

			include $config_file;
		}

		$easypanel = ep_db_version();

		// 全新安装时 node.cfg.php 尚未生成，$GLOBALS['node_cfg'] 未定义；
		// 直接 is_array($GLOBALS['node_cfg']['localhost']) 会先报 "Undefined global
		// variable" 再报 "array offset on null"，首次登录必经此路径。先 isset 归一。
		if (!isset($GLOBALS['node_cfg']['localhost']) || !is_array($GLOBALS['node_cfg']['localhost'])) {
			$GLOBALS['node_cfg'] = null;
			$GLOBALS['node_cfg']['localhost'] = array('name' => 'localhost', 'host' => 'localhost', 'port' => '3311', 'user' => '', 'passwd' => '', 'db_type' => 'mysql', 'db_user' => '', 'db_passwd' => '', 'win' => '', 'dev' => '');
			$_SESSION['setup_wizard'] = 1;
		}

		/* 严格字符串比较：原实现用 `!=`，两个形如 "0e123" 的字符串会被当作
		 * 数字相等，存在类型混淆（魔术哈希）绕过风险；这里统一强转字符串。 */
		$cfg_user = isset($GLOBALS['node_cfg']['localhost']['user']) && is_scalar($GLOBALS['node_cfg']['localhost']['user'])
			? strval($GLOBALS['node_cfg']['localhost']['user']) : '';
		$cfg_passwd = isset($GLOBALS['node_cfg']['localhost']['passwd']) && is_scalar($GLOBALS['node_cfg']['localhost']['passwd'])
			? strval($GLOBALS['node_cfg']['localhost']['passwd']) : '';

		if ($login_user !== $cfg_user || $login_passwd !== $cfg_passwd) {
			$GLOBALS['node_cfg']['localhost']['win'] = strcasecmp($info->get('os'), 'windows') == 0 ? 1 : 0;

			// 首次登录会生成 node.cfg.php；写失败仍继续安装，重启后管理员
			// 账号口令会丢失，用户却看不到任何提示。
			if (!$this->resetAdminInfo($login_user, $login_passwd)) {
				exit('无法写入节点配置文件（目录权限或磁盘空间不足），请修复后重试');
			}
		}

		$default_db = db_connect();

		if (!$default_db) {
			exit('不能打开数据库,请联系管理员');
		}

		if (!$easypanel) {
			// 原实现忽略 install_sql 结果：建表 SQL 失败仍写版本并登录，面板会因
			// 缺表无法使用，且版本已写入导致不会再次初始化。
			if (!$this->install_sql($default_db)) {
				exit('初始化失败：导入数据库结构失败，请检查数据库连接与权限');
			}

			if (!apicall('install', 'writeVersion')) {
				exit('未能写入版本信息');
			}

			/* 全新安装同样要跑一遍增量升级脚本；真实失败时若继续写版本号，
			 * 缺列的库会被永久标记为「已是最新」，之后不再重试。 */
			if (!$this->upgrade_sql($default_db)) {
				exit('初始化失败：数据库升级脚本执行失败，请检查数据库权限');
			}
		}
		else {
			if ($easypanel != NEXPANEL_VERSION) {
				if (!$this->upgrade_sql($default_db)) {
					/* 原实现失败时跳过 writeVersion，却在下方无条件写入
					 * NEXPANEL_VERSION，等于把未升级的库标记成最新版；
					 * 之后登录走 else 分支，升级永远不会重试。 */
					exit('升级失败：数据库升级脚本执行失败，版本未更新，请检查数据库权限');
				}

				if (!apicall('install', 'writeVersion')) {
					exit('未能写入版本信息');
				}
			}
		}

		daocall('setting', 'add', array('kangle_type', $kangle_type));
		if (!$easypanel || $easypanel != NEXPANEL_VERSION) {
			daocall('setting', 'add', array('NEXPANEL_VERSION', NEXPANEL_VERSION));
		}

		/* T05-H4：登录成功即轮换会话 ID（registerRole 内统一执行），消除 Session Fixation。 */
		ep_login_guard_clear('admin');
		registerRole('admin', $login_user);
		unset($_SESSION['login_fail'], $_SESSION['login_force_captcha'], $_SESSION['login_fail_time']);
		session_write_close();
		header('Location: index.php');
		exit();
	}

	public function logout()
	{
		$this->require_post();
		ep_session_start();
		session_unset();
		/* 清空数据并轮换会话 ID（旧会话文件被删除），而不是仅 session_destroy()：
		 * 销毁后会话状态为 PHP_SESSION_NONE，紧接着渲染登录页时 csrf_token() 生成的
		 * 隐藏域 token 只写进内存数组、不会落盘；用户提交登录表单时新会话里没有
		 * 该 token，会被 CSRF 守卫 403 拒绝。保持 ACTIVE 让登录页 token 可持久化，
		 * 旧角色/数据已清空且旧会话 ID 失效，退出登录语义不变。 */
		if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
			@session_regenerate_id(true);
		}
		else {
			@session_destroy();
		}

		return $this->loginForm();
	}

	private function _noteLoginFail()
	{
		if (empty($_SESSION['login_fail'])) {
			$_SESSION['login_fail'] = 0;
		}

		$_SESSION['login_fail'] = (int) $_SESSION['login_fail'] + 1;
		/* 滑动窗口：每次失败都刷新计时，使“10 次失败且 60s 内”始终指最近一次失败，
		 * 避免锁定在首次失败后 60s 即永久失效。停止尝试 60s 后自动解锁，不会误锁正常用户。 */
		$_SESSION['login_fail_time'] = time();
		/* 连续失败 5 次后强制开启验证码，避免无验证码时被暴力破解。 */
		if ($_SESSION['login_fail'] >= 5) {
			$_SESSION['login_force_captcha'] = 1;
		}
	}

	private function upgrade_sql($pdo)
	{
		apicall('cron', 'install_system_cron');
		$file = dirname(__FILE__) . '/upgrade.sql';
		apicall('utils', 'createDnsDb', array());
		return apicall('install', 'executeSql', array($pdo, $file));
	}

	private function install_sql($pdo)
	{
		// all_in_one.xml 是 kangle 的站点模板配置，写不进去时继续初始化只会
		// 得到一台「面板能开、站点起不来」的机器；此处必须中止并明确报错。
		if (!$this->writeAllInOne()) {
			exit('初始化失败：无法写入 all_in_one.xml（权限或磁盘空间不足）');
		}
		apicall('cron', 'install_system_cron');
		$file = dirname(__FILE__) . '/kangle.sql';
		apicall('utils', 'createDnsDb', array());
		return apicall('install', 'executeSql', array($pdo, $file));
	}

	private function resetAdminInfo($user, $passwd)
	{
		$GLOBALS['node_cfg']['localhost']['user'] = $user;
		$GLOBALS['node_cfg']['localhost']['passwd'] = $passwd;
		return apicall('utils', 'writeConfig', array($GLOBALS['node_cfg'], 'name', 'node', $GLOBALS['safe_dir']));
	}

	private function writeAllInOne()
	{
		$str = "<!--#start 10 merge-->\r\n<config><vhs><vh_templete name='all_in_one' inherit='1' fflow='1' log_mkdir='1' logs_day='60' log_rotate_time='0 0 * * *' log_file='/nolog' app_share='0'>";
		$str .= '<init_event event=\'vhost.whm:init_vh\' />';
		$str .= '<destroy_event event=\'vhost.whm:destroy_vh\'/>';
		$str .= '</vh_templete></vhs></config>';
		$file = $GLOBALS['safe_dir'] . '../ext/all_in_one.xml';
		// 原子写入：短写/崩溃不会留下半截 XML；失败保留旧文件并明确报错，
		// 调用方 install_sql() 据此中止初始化而非继续留下坏模板。
		if (!ep_write_file_atomic($file, $str, 0644)) {
			trigger_error('all_in_one.xml incomplete');
			return false;
		}

		return true;
	}
}

?>