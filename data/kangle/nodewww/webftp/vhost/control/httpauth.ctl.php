<?php
needRole('vhost');
class HttpauthControl extends Control
{
	public function __construct()
	{
		parent::__construct();
	}

	private function lastError()
	{
		if (!isset($GLOBALS['last_error']) || !is_scalar($GLOBALS['last_error'])) {
			return '';
		}

		return !empty($GLOBALS['last_error']) ? strval($GLOBALS['last_error']) : '';
	}

	public function index()
	{
		$raw_users = daocall('httpauth', 'getAll', array(getRole('vhost')));
		$httpusers = array();

		// DAO 失败返回 false，模板 foreach(false) 在 PHP 8 告警；脏行/数组 user 也直接跳过，
		// 否则模板 $httpuser.user|escape 会告警。
		if (is_array($raw_users)) {
			foreach ($raw_users as $row) {
				if (!is_array($row) || !isset($row['user']) || !is_scalar($row['user'])) {
					continue;
				}

				$httpusers[] = array('user' => strval($row['user']));
			}
		}

		$this->assign('httpusers', $httpusers);
		return $this->_tpl->fetch('httpauth/index.html');
	}

	public function add()
	{
		$this->require_post();
		// 写 .htpasswd 需落盘（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$user = filterParam(isset($_REQUEST['httpuser']) ? $_REQUEST['httpuser'] : '');
		$passwd = filterParam(isset($_REQUEST['passwd']) ? $_REQUEST['passwd'] : '');

		/* 用户名会按 `user:hash` 写进 htpasswd：若含 ':' 会被解析成另一个用户名，
		 * 含 '#' 则整行被当注释；这里按单段可见字符收敛，密码另有长度上限。 */
		if (!$this->validUser($user) || strlen($passwd) < 8 || 128 < strlen($passwd)) {
			exit('用户名或密码不合法（密码至少 8 位）');
		}

		$GLOBALS['last_error'] = '';
		$ok = apicall('httpauth', 'add', array(getRole('vhost'), $user, $passwd));

		if (!$ok) {
			$err = $this->lastError();
			$this->assign('msg', '添加 HTTP 认证用户失败：' . ($err !== '' ? $err : '请检查输入或 .htpasswd 写入权限'));
		}

		return $this->index();
	}

	public function del()
	{
		$this->require_post();
		// 删除后需重写 .htpasswd（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$user = filterParam(isset($_REQUEST['httpuser']) ? $_REQUEST['httpuser'] : '');

		if (!$this->validUser($user)) {
			exit('用户名不合法');
		}

		$GLOBALS['last_error'] = '';
		$ok = apicall('httpauth', 'del', array(getRole('vhost'), $user));

		if (!$ok) {
			$err = $this->lastError();
			$this->assign('msg', '删除 HTTP 认证用户失败：' . ($err !== '' ? $err : '请检查 .htpasswd 写入权限'));
		}

		return $this->index();
	}

	public function changePassword()
	{
		$this->require_post();
		// 修改口令需重写 .htpasswd（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$user = filterParam(isset($_REQUEST['httpuser']) ? $_REQUEST['httpuser'] : '');
		$passwd = filterParam(isset($_REQUEST['passwd']) ? $_REQUEST['passwd'] : '');

		if (!$this->validUser($user) || strlen($passwd) < 8 || 128 < strlen($passwd)) {
			exit('用户名或密码不合法（密码至少 8 位）');
		}

		$GLOBALS['last_error'] = '';
		$ok = apicall('httpauth', 'changePassword', array(getRole('vhost'), $user, $passwd));

		if (!$ok) {
			$err = $this->lastError();
			$this->assign('msg', '修改 HTTP 认证密码失败：' . ($err !== '' ? $err : '请检查 .htpasswd 写入权限'));
		}

		return $this->index();
	}

	/**
	 * htpasswd 用户名白名单：任意语言字母/数字/下划线/点/@/短横线，1~32 位。
	 * 不允许 ':'（字段分隔）、'#'（注释行）与空白/控制字符。
	 */
	private function validUser($user)
	{
		return is_string($user) && preg_match('/^[\p{L}\p{N}_.@\-]{1,32}$/u', $user);
	}

	public function sync()
	{
		$this->require_post();
		// 重建 .htpasswd（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$GLOBALS['last_error'] = '';
		$ok = apicall('httpauth', 'sync', array(getRole('vhost')));

		if (!$ok) {
			$err = $this->lastError();
			$this->assign('msg', '重建 HTTP 认证文件失败：' . ($err !== '' ? $err : '请检查 .htpasswd 写入权限'));
		}

		return $this->index();
	}
}

?>