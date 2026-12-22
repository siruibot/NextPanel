<?php
/**
 * login_guard.php —— 按来源 IP 的登录节流（管理端 / 用户端共用）
 *
 * 会话级失败计数可被「丢弃 Cookie 重新开始」绕过；本实现把计数落到
 * safe_dir/login_guard/<sha1(scope|ip)>，用 flock 串行更新，成功登录或窗口
 * 过期后自动解除。文件权限 0600，目录 0700，不记录明文 IP。
 */
if (!defined('EP_LOGIN_GUARD_LOADED')) {
	define('EP_LOGIN_GUARD_LOADED', 1);

	function ep_login_guard_dir()
	{
		$uid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
		$base = !empty($GLOBALS['safe_dir']) ? rtrim($GLOBALS['safe_dir'], '/\\') : '';

		/* safe_dir 缺失时退到「按进程 uid 隔离」的私有目录，而不是直接用
		 * 全局可写的 /tmp：后者的目录名可预测，站点用户可预置同名目录/符号
		 * 链接来锁死管理员或重置失败计数。 */
		if ($base === '') {
			$base = rtrim(sys_get_temp_dir(), '/\\') . '/ep-login-guard-' . $uid;

			if (!is_dir($base) && !@mkdir($base, 0700, true) && !is_dir($base)) {
				return '';
			}

			/* 父目录同样要校验属主：站点用户可抢先创建同名父目录并保持可写，
			 * 再把子目录替换掉。 */
			$owner = @fileowner($base);
			if ($owner === false || $owner !== $uid) {
				return '';
			}

			$base_perms = @fileperms($base);
			if ($base_perms === false || ($base_perms & 07777) !== 0700) {
				@chmod($base, 0700);
			}
		}

		$dir = $base . '/login_guard';

		if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
			return '';
		}

		/* 目录必须属于当前进程用户：/tmp 下站点用户可抢先创建同名目录，
		 * 否则计数文件会被其读写（伪造锁定 / 清零失败次数）。 */
		$owner = @fileowner($dir);
		if ($owner === false || $owner !== $uid) {
			return '';
		}

		$dir_perms = @fileperms($dir);
		if ($dir_perms === false || ($dir_perms & 07777) !== 0700) {
			@chmod($dir, 0700);
		}
		return $dir;
	}

	function ep_login_guard_file($scope)
	{
		$dir = ep_login_guard_dir();

		if ($dir === '') {
			return '';
		}

		$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';

		/* 1% 概率清理 24 小时前的记录，避免长期运行后文件数量无限增长。 */
		if (mt_rand(1, 100) === 1) {
			foreach ((array) @glob($dir . '/*') as $old) {
				if (@filemtime($old) < time() - 86400) {
					@unlink($old);
				}
			}
		}

		return $dir . '/' . sha1($scope . '|' . $ip);
	}

	/**
	 * 返回剩余锁定秒数；0 表示未锁定。
	 */
	function ep_login_guard_check($scope, $limit = 15, $window = 300)
	{
		$file = ep_login_guard_file($scope);

		if ($file === '' || !is_file($file)) {
			return 0;
		}

		$fp = @fopen($file, 'r');

		if (!$fp) {
			return 0;
		}

		@flock($fp, LOCK_SH);
		$raw = stream_get_contents($fp, 8192);
		@flock($fp, LOCK_UN);
		fclose($fp);

		$data = json_decode((string) $raw, true);

		if (!is_array($data)) {
			return 0;
		}

		$count = isset($data['n']) ? intval($data['n']) : 0;
		$last = isset($data['t']) ? intval($data['t']) : 0;

		if ($count >= $limit && $last > 0 && (time() - $last) < $window) {
			return $window - (time() - $last);
		}

		return 0;
	}

	function ep_login_guard_fail($scope, $window = 300)
	{
		$file = ep_login_guard_file($scope);

		if ($file === '') {
			return;
		}

		/* 计数文件在 /tmp 等共享可写场景可能被预置软链：拒绝跟随；创建时
		 * umask(0077) 让文件从诞生起即 0600，消除先 0644 再 chmod 的窗口。 */
		if (@is_link($file)) {
			return;
		}

		$old_umask = umask(0077);
		$fp = @fopen($file, 'c+');
		umask($old_umask);

		if (!$fp) {
			return;
		}

		@chmod($file, 0600);
		@flock($fp, LOCK_EX);
		$raw = stream_get_contents($fp, 8192);
		$data = json_decode((string) $raw, true);
		$count = is_array($data) && isset($data['n']) ? intval($data['n']) : 0;
		$last = is_array($data) && isset($data['t']) ? intval($data['t']) : 0;

		/* 窗口过期后重新计数，避免旧失败累积导致正常用户被永久锁定。 */
		if ($last <= 0 || (time() - $last) >= $window) {
			$count = 0;
		}

		$count++;
		ftruncate($fp, 0);
		rewind($fp);
		$payload = json_encode(array('n' => $count, 't' => time()));
		$written = 0;
		$plen = strlen($payload);

		while ($written < $plen) {
			$n = @fwrite($fp, substr($payload, $written, 8192));

			if ($n === false || $n === 0) {
				break;
			}

			$written += $n;
		}

		fflush($fp);
		@flock($fp, LOCK_UN);
		fclose($fp);
	}

	function ep_login_guard_clear($scope)
	{
		$file = ep_login_guard_file($scope);

		if ($file !== '' && is_file($file)) {
			@unlink($file);
		}
	}
}
