<?php
class HttpauthAPI extends API
{
	public function add($vhost, $user, $passwd)
	{
		if (!$this->validVhost($vhost) || !$this->validUser($user) || !$this->validPassword($passwd)) {
			$GLOBALS['last_error'] = 'HTTP 认证用户名或密码不合法';
			return false;
		}

		if (daocall('httpauth', 'add', array($vhost, $user, $passwd))) {
			return $this->sync($vhost);
		}

		return false;
	}

	public function del($vhost, $user)
	{
		if (!$this->validVhost($vhost) || !$this->validUser($user)) {
			$GLOBALS['last_error'] = 'HTTP 认证用户名不合法';
			return false;
		}

		if (daocall('httpauth', 'del', array($vhost, $user))) {
			return $this->sync($vhost);
		}

		return false;
	}

	public function changePassword($vhost, $user, $passwd)
	{
		if (!$this->validVhost($vhost) || !$this->validUser($user) || !$this->validPassword($passwd)) {
			$GLOBALS['last_error'] = 'HTTP 认证用户名或密码不合法';
			return false;
		}

		if (daocall('httpauth', 'changePassword', array($vhost, $user, $passwd))) {
			return $this->sync($vhost);
		}

		return false;
	}

	public function delAll($vhost)
	{
		if (!$this->validVhost($vhost)) {
			$GLOBALS['last_error'] = 'HTTP 认证站点名不合法';
			return false;
		}

		// 数据库删除失败 / 文件删不掉时都必须如实返回失败：残留的 .txt 会让
		// 已删除站点的认证继续生效，残留的数据库行会在同名站点重建后复活。
		$db_ok = daocall('httpauth', 'delAll', array($vhost));
		$filename = $this->getFileName($vhost);
		$file_ok = true;

		if ($filename === false) {
			$file_ok = false;
		}
		elseif (file_exists($filename) || is_link($filename)) {
			$file_ok = @unlink($filename);
		}

		if ($db_ok === false || !$file_ok) {
			$GLOBALS['last_error'] = '删除 HTTP 认证用户失败：' . strval($filename);
			return false;
		}

		return true;
	}

	public function sync($vhost)
	{
		if (!$this->validVhost($vhost)) {
			$GLOBALS['last_error'] = 'HTTP 认证站点名不合法';
			return false;
		}

		$users = daocall('httpauth', 'getAll', array($vhost));

		// 查询失败返回 false：若继续写成空文件，会把该站点全部认证用户清空。
		if (!is_array($users)) {
			$GLOBALS['last_error'] = '读取 HTTP 认证用户失败';
			return false;
		}

		$str = '';

		foreach ($users as $user) {
			/* 脏行（非数组/缺键/数组值）跳过；用户名与口令都挡换行，避免历史脏数据
			 * 把一行拆成两个账号或把数组拼进 .htpasswd。 */
			if (!is_array($user) || !isset($user['user'], $user['passwd'])
				|| !is_scalar($user['user']) || !is_scalar($user['passwd'])) {
				continue;
			}

			$u = strval($user['user']);
			$pw = strval($user['passwd']);

			if (strpos($u, "\n") !== false || strpos($u, "\r") !== false
				|| strpos($pw, "\n") !== false || strpos($pw, "\r") !== false) {
				continue;
			}

			$str .= $u . ':' . $pw . "\r\n";
		}

		$filename = $this->getFileName($vhost);

		if ($filename === false) {
			$GLOBALS['last_error'] = 'HTTP 认证站点名不合法';
			return false;
		}

		$dir = dirname($filename);

		if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
			$GLOBALS['last_error'] = '无法创建 HTTP 认证目录';
			return false;
		}

		/* 临时文件 + rename：直接 fopen('wb') 会先截断旧文件，写入中途失败
		 * （磁盘满 / 进程被杀）会让该站点全部认证用户被锁在门外。
		 * 临时文件使用随机后缀并以 'xb' 独占创建，且创建前把 umask 收紧为 0077，
		 * 避免口令内容在写入窗口内以默认 0644 落到可预测路径或被预置软链劫持。 */
		try {
			$suffix = function_exists('random_bytes')
				? bin2hex(random_bytes(8))
				: str_replace('.', '', uniqid('', true));
		}
		catch (Throwable $e) {
			$suffix = str_replace('.', '', uniqid('', true));
		}

		$tmp = $filename . '.tmp.' . getmypid() . '.' . $suffix;

		if (is_link($tmp)) {
			$GLOBALS['last_error'] = '无法写入 ' . $filename;
			return false;
		}

		$old_umask = umask(0077);
		$fp = @fopen($tmp, 'xb');
		umask($old_umask);

		if ($fp === false) {
			$GLOBALS['last_error'] = '无法写入 ' . $filename;
			return false;
		}

		$len = strlen($str);
		$written = 0;
		$ok = true;

		while ($written < $len) {
			$n = @fwrite($fp, substr($str, $written, 8192));

			if ($n === false || $n === 0) {
				$ok = false;
				break;
			}

			$written += $n;
		}

		$flushed = @fflush($fp);
		$closed = @fclose($fp);

		// 磁盘满时 fwrite 会短写但不会返回 false；必须校验完整写入。
		if (!$ok || $written !== $len || !$flushed || !$closed) {
			@unlink($tmp);
			$GLOBALS['last_error'] = '写入 ' . $filename . ' 不完整';
			return false;
		}

		/* 0644 与 Kangle 模块的读取权限保持一致；写入窗口内以 umask 0077 独占创建
		 * （0600），这里在 rename 前显式放开到 0644，既避免口令文件对 Kangle worker
		 * 不可读，也不存在默认权限过大导致的泄露窗口。 */
		@chmod($tmp, 0644);

		if (!@rename($tmp, $filename)) {
			@unlink($tmp);
			$GLOBALS['last_error'] = '替换 ' . $filename . ' 失败';
			return false;
		}

		return true;
	}

	public function getFileName($vhost)
	{
		if (!$this->validVhost($vhost)) {
			return false;
		}

		/* safe_dir 未初始化/非标量时不能拼相对路径：否则会写到当前工作目录。 */
		if (!isset($GLOBALS['safe_dir']) || !is_scalar($GLOBALS['safe_dir'])) {
			return false;
		}

		$base = rtrim(strval($GLOBALS['safe_dir']), '/\\');

		if ($base === '') {
			return false;
		}

		return $base . '/httpauth/' . $vhost . '.txt';
	}

	/**
	 * 站点名白名单：允许 CDN 前缀 `@`，禁止路径分隔符与 `..`。
	 */
	private function validVhost($vhost)
	{
		$vhost = is_scalar($vhost) ? strval($vhost) : '';

		if ($vhost === '' || strlen($vhost) > 100 || strpos($vhost, '..') !== false) {
			return false;
		}

		return preg_match('/^[\p{L}\p{N}@][\p{L}\p{N}@._-]*$/u', $vhost) === 1;
	}

	/**
	 * 用户名白名单：与 vhost/control/httpauth.ctl.php 的 validUser() 一致。
	 */
	private function validUser($user)
	{
		return is_string($user)
			&& preg_match('/^[\p{L}\p{N}_.@\-]{1,32}$/u', $user) === 1;
	}

	/**
	 * 弱口令约束：至少 8 位、至多 128 位。
	 *
	 * 存储格式由外部 Kangle 模块决定，无法改用 password_hash；提高口令熵
	 * 是当前兼容前提下最有效的缓解。
	 */
	private function validPassword($passwd)
	{
		if (!is_string($passwd) || strlen($passwd) < 8 || strlen($passwd) > 128) {
			return false;
		}

		/* 强度约束：至少包含两种字符类别（小写/大写/数字/符号），并排除
		 * 仅由同一字符重复组成的弱口令（如 aaaaaaaa）。存储为明文 htpasswd
		 * 使其代价更高，必须尽量避免被离线爆破或在线撞库。 */
		if (preg_match('/^(.)\1+$/s', $passwd)) {
			return false;
		}

		$classes = 0;

		foreach (array('/[a-z]/', '/[A-Z]/', '/[0-9]/', '/[^A-Za-z0-9]/') as $re) {
			if (preg_match($re, $passwd)) {
				++$classes;
			}
		}

		return $classes >= 2;
	}
}

?>