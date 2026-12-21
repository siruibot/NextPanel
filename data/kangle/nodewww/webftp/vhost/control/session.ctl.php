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

	public function loginForm()
	{
		// login.html 读取 $img 决定是否展示验证码；未配置时未赋值会产生告警。
		$this->_tpl->assign('img', 0);

		if (daocall('setting', 'get', array('vhost_login_img'))) {
			$this->_tpl->assign('img', 1);
		}

		/* 与 initImg 的 number*25 x 40 一致，模板用宽高属性预留位置减少 CLS。 */
		$img_sum = daocall('setting', 'get', array('vhost_login_img_sum'));
		$img_number = !empty($img_sum) ? intval($img_sum) : 6;
		if ($img_number < 1 || $img_number > 20) {
			$img_number = 6;
		}
		$this->_tpl->assign('captcha_width', $img_number * 25);
		$this->_tpl->assign('captcha_height', 40);

		return $this->_tpl->fetch('login.html');
	}

	public function sso()
	{
		$name = getRole('vhost');

		if ($name) {
			$r = ep_request_str('r', '', null, false);
			$raw = ep_request_str('url');

			/* 目标地址来自查询串：必须限定为同源相对路径或 setting sso_allowed_hosts
			 * 配置的受信主机。原实现只校验「是 http(s) 绝对地址」，任意主机都能通过，
			 * 等于开放重定向——会把带签名的登录参数送到攻击者站点。
			 * 统一走 ep_sso_safe_redirect()，与 admin/vhost 的 sso 控制器同一白名单口径。 */
			$url = ep_sso_safe_redirect($raw);

			if ($url === '') {
				exit('invalid url');
			}

			$sign_key = daocall('setting', 'get', array('skey'));

			if (!is_scalar($sign_key) || strval($sign_key) === '') {
				exit('skey error');
			}

			/* 旧实现是 md5(name . r . skey)，与 admin/vhost 登录校验的
			 * md5(r . name . sess_key . skey) 共用同一个 skey，且 r 完全由调用方
			 * 控制：普通站点用户把 admin 的 sess_key 当作 r 提交，就能拿到一条
			 * 与 admin 登录串相同的签名，进而在 sso.login 里 registerRole('admin')。
			 * 改用带用途与长度前缀的 HMAC-SHA256，vhost 端签出的值不可能被
			 * admin 登录校验接受。外部消费方需按 ep_sso_sign() 同步升级。 */
			$sign = ep_sso_sign('vhost-out', $name, $r, '', strval($sign_key));

			/* 目标 URL 可能带 #fragment：登录参数必须插在片段之前，否则会被片段
			 * 吞掉导致目标页收不到 action/name/s。 */
			$frag = '';
			$hash = strpos($url, '#');

			if ($hash !== false) {
				$frag = substr($url, $hash);
				$url = substr($url, 0, $hash);
			}

			if (strchr($url, '?')) {
				$url .= '&';
			}
			else {
				$url .= '?';
			}

			$url .= 'action=login&name=' . rawurlencode($name) . '&s=' . $sign . $frag;
			header('Location: ' . $url);
			exit();
		}

		exit('no login');
	}

	/**
	 *2013-5-21
	 *生成验证图片
	 */
	public function initImg()
	{
		$img_height = 40;
		$setting = daocall('setting', 'getAll', array());
		/* 与管理员端同样收敛：非数字字符串参与 `* 25` 在 PHP 8 抛 TypeError，
		 * 0/负数会让 imageCreate() 抛 ValueError，过大则耗尽内存。 */
		$number = !empty($setting['vhost_login_img_sum']) ? intval($setting['vhost_login_img_sum']) : 6;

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

			$_SESSION['vhost_img_number'] = $str;
			$aimg = imageCreate($img_width, $img_height);
			$i = 1;

			while ($i <= 100) {
				imageString($aimg, 1, mt_rand(1, $img_width), mt_rand(1, $img_height), '*', imageColorAllocate($aimg, mt_rand(200, 255), mt_rand(200, 255), mt_rand(200, 255)));
				++$i;
			}

			$i = 0;

			while ($i < $number) {
				imageString($aimg, mt_rand(3, 5), $i * $img_width / $number + mt_rand(1, 10), mt_rand(1, $img_height / 2), $_SESSION['vhost_img_number'][$i], imageColorAllocate($aimg, mt_rand(0, 100), mt_rand(0, 150), mt_rand(0, 200)));
				++$i;
			}

			Header('Content-type: image/png');
			ImagePng($aimg);
		}
	}

	public function login()
	{
		/* 只接受 POST：避免口令出现在 URL/访问日志，并阻断跨站 GET 触发登录（登录 CSRF）。 */
		$this->require_post();
		ep_session_start();
		$setting = daocall('setting', 'getAll', array());

		/* 用户端同样按来源 IP 节流，防会话丢弃绕过与撞库。 */
		$guard_wait = ep_login_guard_check('vhost');

		if ($guard_wait > 0) {
			$tpl = tpl::singleton();
			$tpl->assign('errormsg', '登录尝试过于频繁，请 ' . $guard_wait . ' 秒后再试');
			exit($tpl->fetch('loginerror.html'));
		}

		if (!empty($setting['vhost_login_img'])) {
			/* 严格字符串比较：避免 "0123" == "123" 的数值比较与数组入参告警。 */
			$img_input = ep_request_str('imgnumber', '', null, false);
			$img_expected = isset($_SESSION['vhost_img_number']) ? (string) $_SESSION['vhost_img_number'] : '';
			/* 一次性使用：无论校验成败都作废，避免解出一次验证码后被反复重放。 */
			unset($_SESSION['vhost_img_number']);
			if ($img_expected === '' || $img_input === '' || $img_input !== $img_expected) {
				/* 与密码错误共用 IP 节流：验证码错误不再是不计数的免费尝试。 */
				ep_login_guard_fail('vhost');
				$tpl = tpl::singleton();
				$tpl->assign('errormsg', '验证码错误');
				$html = $tpl->fetch('loginerror.html');
				exit($html);
			}
		}

		$user = apicall('vhost', 'checkPassword', array(
			filterParam(ep_request_str('username')),
			filterParam(ep_request_str('passwd', '', null, false))
		));

		if (!$user) {
			ep_login_guard_fail('vhost');
			$tpl = tpl::singleton();
			$tpl->assign('errormsg', '账号密码错误');
			$html = $tpl->fetch('loginerror.html');
			exit($html);
		}

		ep_login_guard_clear('vhost');
		registerRole('vhost', $user['name']);
		$_SESSION['login_from'] = 'vhost';
		/* 登录完成立即落盘并释放会话文件锁，响应头发出后不再继续执行。 */
		session_write_close();
		header('Location: index.php');
		exit();
	}

	public function foot2()
	{
		// 底部栏每次页面加载都会读取设置，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$setting = daocall('setting', 'getAll', array());
		$this->assign('setting', $setting);
		return $this->_tpl->fetch('common/foot.html');
	}

	public function logout()
	{
		$this->require_post();
		ep_session_start();
		session_unset();
		/* 与 admin 端一致：清空数据并轮换会话 ID，保持会话 ACTIVE，让随后
		 * 登录页现场生成的 CSRF token 能够落盘并被下一次 POST 登录校验接受
		 * （仅 session_destroy() 会让 token 只留在内存、登录表单提交即 403）。 */
		if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
			@session_regenerate_id(true);
		}
		else {
			@session_destroy();
		}

		return $this->loginForm();
	}

	public function changePasswordForm()
	{
		// 改密表单只读渲染，先释放文件会话锁。
		ep_session_release_lock();
		needRole('vhost');
		$vhost = getRole('vhost');
		// 直接打开该页时会话里可能还没有 quota（未先经过首页），避免未定义索引告警
		$db_limit = isset($_SESSION['quota'][$vhost]['db_limit']) ? $_SESSION['quota'][$vhost]['db_limit'] : 0;
		$this->_tpl->assign('db_limit', $db_limit);
		return $this->_tpl->fetch('changePassword.html');
	}

	/**
	 * 敏感操作再认证：必须提供当前登录密码。
	 *
	 * 管理员改密早已强制 oldpasswd，站点侧此前只要会话有效就能直接改
	 * 面板/FTP 密码与数据库密码——会话被 XSS、共享电脑或劫持利用时，
	 * 攻击者可立即把临时访问变成长期凭据。这里统一要求旧口令，并复用
	 * 登录节流，避免把改密接口当成在线爆破旧口令的 oracle。
	 */
	private function requireCurrentPassword()
	{
		$wait = ep_login_guard_check('vhost');

		if ($wait > 0) {
			exit('尝试过于频繁，请 ' . $wait . ' 秒后再试');
		}

		$old = ep_request_str('oldpasswd', '', null, false);

		if ($old === '') {
			exit('请输入当前登录密码');
		}

		if (!apicall('vhost', 'checkPassword', array(getRole('vhost'), $old))) {
			ep_login_guard_fail('vhost');
			exit('当前登录密码错误');
		}

		ep_login_guard_clear('vhost');
	}

	public function changePassword()
	{
		$this->require_post();
		needRole('vhost');
		$this->requireCurrentPassword();
		$passwd = filterParam(ep_request_str('passwd', '', null, false));
		$strlen = strlen($passwd);
		if (16 < $strlen || $strlen < 4) {
			exit('失败:密码长度不对，4-16');
		}

		if (apicall('vhost', 'changePassword', array('localhost', getRole('vhost'), $passwd))) {
			// 不在响应里回显新密码：它会被浏览器历史/代理日志留存，且直接访问该
			// URL 时明文口令会以 HTML 呈现。
			exit('修改密码成功');
			return NULL;
		}

		exit('修改密码失败');
	}

	public function changeDbPassword()
	{
		$this->require_post();
		needRole('vhost');
		/* 数据库密码与面板密码不同，用户未必记得当前库密；这里校验的是
		 * 面板登录密码，确认操作者就是账号本人。 */
		$this->requireCurrentPassword();
		$vhost = getRole('vhost');
		// 会话缺失（直接请求 / 会话被裁剪）时回落到数据库，避免 null 下标告警
		$user = isset($_SESSION['user'][$vhost]) && is_array($_SESSION['user'][$vhost])
			? $_SESSION['user'][$vhost] : daocall('vhost', 'getVhost', array($vhost));

		if (!is_array($user) || empty($user['db_quota'])) {
			exit('该产品没有数据库');
			return NULL;
		}

		/* 脏站点行可能缺 db_type/db_name 或为数组：直接拼进数组下标与数据库
		 * 密码调用在 PHP 8 会告警/TypeError，先按标量归一并在缺失时拒绝。 */
		$db_type = isset($user['db_type']) && is_scalar($user['db_type']) ? strval($user['db_type']) : '';
		$db_name = isset($user['db_name']) && is_scalar($user['db_name']) ? strval($user['db_name']) : '';

		if ($db_type === '' || $db_name === '') {
			exit('数据库配置缺失，请联系管理员');
			return NULL;
		}

		$passwd = filterParam(ep_request_str('passwd', '', null, false));
		$strlen = strlen($passwd);
		if ($strlen < 4 || 16 < $strlen) {
			exit('密码长度不对，长度4-16');
		}

		$db = apicall('nodes', 'makeDbProduct', array('localhost', $db_type));
		if (is_object($db) && method_exists($db, 'password') && $db->password($db_name, $passwd)) {
			exit('修改数据库密码成功');
			return NULL;
		}

		exit('修改数据库密码失败');
	}
}

?>