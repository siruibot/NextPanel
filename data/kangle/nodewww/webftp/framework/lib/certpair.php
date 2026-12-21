<?php
/**
 * 证书与私钥成对原子替换（零依赖纯函数，供 PHP 单元测试直接覆盖）。
 *
 * 面板证书保存、ACME 自动下发与续期脚本都要把 ssl.crt / ssl.key 成对落盘：
 *   - 不能先截断线上文件（磁盘满/中断会丢旧证书）；
 *   - 两个文件必须同时切换，第二次 rename 失败时要恢复旧证书对，绝不能留下
 *     「新证书 + 旧私钥」导致站点或面板 TLS 握手直接失败；
 *   - 备份/临时文件名必须带随机串：同进程（FPM worker pid 复用）或并发请求
 *     不能共用同一个 .tmp.<pid> / .bak.<pid> 互相覆盖或误删；
 *   - 旧文件存在但备份失败时必须立即中止，不能在无备份的情况下覆盖/删除旧文件
 *     （原实现把「旧文件不存在」与「备份失败」混为 false，随后失败分支会
 *     unlink 目标，旧证书被永久删除）。
 *
 * @param string        $crt_target       证书目标绝对路径
 * @param string        $key_target       私钥目标绝对路径
 * @param string        $certificate      证书 PEM 内容
 * @param string        $certificate_key  私钥 PEM 内容
 * @param int           $crt_mode         证书权限（默认 0644）
 * @param int           $key_mode         私钥权限（默认 0600）
 * @param callable|null $after_write      临时文件写满后的回调（参数为两个临时文件路径，
 *                                        供 CLI 续期脚本 chown/chgrp 给站点用户）
 * @return string '' 成功；否则返回失败阶段码：
 *                write_crt / write_key / chmod_key / after_write /
 *                backup_crt / backup_key / swap
 */
function ep_replace_cert_pair($crt_target, $key_target, $certificate, $certificate_key, $crt_mode = 0644, $key_mode = 0600, $after_write = null)
{
	$certificate = is_scalar($certificate) ? strval($certificate) : '';
	$certificate_key = is_scalar($certificate_key) ? strval($certificate_key) : '';

	/* 空内容一律 fail-closed：调用方本应先做 openssl 校验，若中间被空值/异常
	 * 路径绕过，继续 rename 会把线上证书或私钥替换成 0 字节文件，TLS 直接中断。 */
	if ($certificate === '') {
		return 'write_crt';
	}

	if ($certificate_key === '') {
		return 'write_key';
	}

	$rand = function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 999999);
	$suffix = '.' . getmypid() . '.' . $rand;

	$crt_tmp = $crt_target . '.tmp' . $suffix;
	$key_tmp = $key_target . '.tmp' . $suffix;

	/* 站点目录对站点用户可写：随机临时名也可能被预置为符号链接，写入前拒绝。 */
	if (is_link($crt_tmp) || is_link($key_tmp)) {
		return 'write_crt';
	}

	/* 独占创建（xb）封住 is_link 检查与写入之间的软链替换窗口；按块循环写满并
	 * 校验 flush/close，磁盘满短写时不发布残缺证书。 */
	$fp = @fopen($crt_tmp, 'xb');

	if (!$fp) {
		return 'write_crt';
	}

	$len = strlen($certificate);
	$written = 0;

	while ($written < $len) {
		$n = @fwrite($fp, substr($certificate, $written));

		if ($n === false || $n === 0) {
			break;
		}

		$written += $n;
	}

	$flushed = @fflush($fp);
	$closed = @fclose($fp);

	if ($written !== $len || !$flushed || !$closed) {
		@unlink($crt_tmp);
		return 'write_crt';
	}

	/* 私钥临时文件从创建瞬间就收紧为属主可读：站点 doc_root 目录本身对
	 * 站点用户可写，默认 umask 下先以 0644 落下再 chmod 存在被同机其他
	 * 用户/并发进程读到的窗口。umask(0077) 让文件创建即 0600。 */
	$old_umask = umask(0077);
	$fp = @fopen($key_tmp, 'xb');
	umask($old_umask);

	if (!$fp) {
		@unlink($crt_tmp);
		return 'write_key';
	}

	$len = strlen($certificate_key);
	$written = 0;

	while ($written < $len) {
		$n = @fwrite($fp, substr($certificate_key, $written));

		if ($n === false || $n === 0) {
			break;
		}

		$written += $n;
	}

	$flushed = @fflush($fp);
	$closed = @fclose($fp);

	if ($written !== $len || !$flushed || !$closed) {
		@unlink($crt_tmp);
		@unlink($key_tmp);
		return 'write_key';
	}

	if ($after_write !== null && is_callable($after_write)) {
		try {
			call_user_func($after_write, $crt_tmp, $key_tmp);
		}
		catch (Throwable $e) {
			@unlink($crt_tmp);
			@unlink($key_tmp);
			return 'after_write';
		}
	}

	@chmod($crt_tmp, intval($crt_mode));

	/* 私钥仅属主可读：默认 umask 下 0644 会让同机其它站点用户读取。 */
	if (!@chmod($key_tmp, intval($key_mode))) {
		@unlink($crt_tmp);
		@unlink($key_tmp);
		return 'chmod_key';
	}

	$crt_bak = $crt_target . '.bak' . $suffix;
	$key_bak = $key_target . '.bak' . $suffix;
	$has_crt = (file_exists($crt_target) || is_link($crt_target));
	$has_key = (file_exists($key_target) || is_link($key_target));
	$have_crt = false;
	$have_key = false;

	/* 先随机备份旧文件对：旧文件存在但备份 rename 失败时直接失败退出，
	 * 目标文件尚未被触碰，旧证书仍完整可用。 */
	if ($has_crt) {
		if (!@rename($crt_target, $crt_bak)) {
			@unlink($crt_tmp);
			@unlink($key_tmp);
			return 'backup_crt';
		}

		$have_crt = true;
	}

	if ($has_key) {
		if (!@rename($key_target, $key_bak)) {
			if ($have_crt) {
				@rename($crt_bak, $crt_target);
			}

			@unlink($crt_tmp);
			@unlink($key_tmp);
			return 'backup_key';
		}

		$have_key = true;
	}

	$ok_crt = @rename($crt_tmp, $crt_target);
	$ok_key = $ok_crt ? @rename($key_tmp, $key_target) : false;

	if ($ok_crt && $ok_key) {
		@unlink($crt_bak);
		@unlink($key_bak);
		return '';
	}

	/* 成对切换失败：移除已上位的新证书、清理临时文件，并按备份逆序恢复旧证书对。 */
	if ($ok_crt) {
		@unlink($crt_target);
	}

	@unlink($crt_tmp);
	@unlink($key_tmp);

	if ($have_crt) {
		@rename($crt_bak, $crt_target);
	}

	if ($have_key) {
		@rename($key_bak, $key_target);
	}

	return 'swap';
}
