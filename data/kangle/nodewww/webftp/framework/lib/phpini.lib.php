<?php
/**
 * per-site PHP ini 的「面板强制项」统一生成器（内置 php74 站点使用）。
 *
 * 背景：内置 php74 以 cmd: 模式运行，kangle 用 PHPRC 把
 * /vhs/kangle/phpini/php-<vhost>.ini 作为该站点的 php.ini。站点 ini 既是用户的
 * 自定义入口，也是面板落实安全基线的唯一位置，因此把「托管键」（open_basedir、
 * disable_functions、allow_url_fopen、user_ini.filename）统一在写入前剥离再按需
 * 追加，避免用户配置与面板策略相互覆盖。
 *
 * user_ini.filename 恒定置空：站点目录对站点用户可写，`.user.ini` 属于
 * PHP_INI_PERDIR，可覆盖 auto_prepend_file，使请求级隔离脚本整段不执行；
 * 共享 phpXX 容器下这等于把 open_basedir 隔离关掉，跨站读写重新打开。
 * 它不是可选项，必须与其他托管键一起剥离并强制禁用。
 *
 * 开关（环境变量，来自 .env / compose；默认全部关闭，行为与升级前一致）：
 *   NP_PHP_DISABLE_EXEC=1     写 disable_functions（禁 exec 家族，open_basedir
 *                             只约束 PHP 文件 API，不约束子进程）
 *   NP_PHP_URL_FOPEN=0        写 allow_url_fopen = Off（收敛 SSRF 面）
 *
 * 独立 phpXX-fpm 容器不走本文件（没有 per-site ini 通道），其同类加固见
 * php-fpm/90-np-opt.sh 与 php-fpm/np-isolate.php。
 */

if (!function_exists('np_ini_env_true')) {
	/** 环境变量是否显式为真（1/true/yes/on）。 */
	function np_ini_env_true($name)
	{
		$v = getenv($name);

		if ($v === false) {
			return false;
		}

		return in_array(strtolower(trim($v)), array('1', 'true', 'yes', 'on'), true);
	}
}

if (!function_exists('np_ini_env_false')) {
	/** 环境变量是否显式为假（0/false/no/off）；未设置返回 false（保持默认）。 */
	function np_ini_env_false($name)
	{
		$v = getenv($name);

		if ($v === false) {
			return false;
		}

		return in_array(strtolower(trim($v)), array('0', 'false', 'no', 'off'), true);
	}
}

if (!function_exists('np_ini_forced_lines')) {
	/** 返回需要强制写入的 ini 行（open_basedir 由调用方按站点计算后并入）。 */
	function np_ini_forced_lines()
	{
		/* 站点目录可写：.user.ini 能覆盖 auto_prepend_file，令隔离脚本不执行。
		 * 与 NP_* 开关无关，恒定为空值（空 = 禁用该特性）。 */
		$lines = array('user_ini.filename =');

		if (np_ini_env_true('NP_PHP_DISABLE_EXEC')) {
			$lines[] = 'disable_functions = exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec';
		}

		if (np_ini_env_false('NP_PHP_URL_FOPEN')) {
			$lines[] = 'allow_url_fopen = Off';
		}

		return $lines;
	}
}

if (!function_exists('np_ini_apply')) {
	/**
	 * 剥离面板托管的键后追加强制行，返回最终 ini 内容。
	 * 输出是确定的：同一输入 + 同一开关必然得到同一结果，调用方可用「内容是否
	 * 变化」判断是否需要写盘（幂等）。
	 */
	function np_ini_apply($cur, $forced_lines)
	{
		$filtered = trim((string) preg_replace(
			'/^(open_basedir|disable_functions|allow_url_fopen|user_ini\.filename)\s*=.*$/mi',
			'',
			(string) $cur
		));

		$add = array();

		foreach ((array) $forced_lines as $line) {
			if (is_string($line) && trim($line) !== '') {
				$add[] = rtrim($line);
			}
		}

		$out = ($filtered === '' ? '' : $filtered."\n");

		if (count($add) > 0) {
			$out .= implode("\n", $add)."\n";
		}

		return $out;
	}
}

if (!function_exists('np_ini_basedir_line')) {
	/** 按站点 doc_root 生成强制 open_basedir 行；异常输入返回空串（不启用）。 */
	function np_ini_basedir_line($doc)
	{
		$doc = trim((string) $doc);

		if ($doc === '' || $doc[0] !== '/') {
			return '';
		}

		/* 防注入：控制字符 / 换行 / 冒号（ini 多值分隔符）与 .. 段一律拒绝。 */
		if (preg_match('/[\x00-\x1F\x7F:]/', $doc) || preg_match('#(^|/)\.\.(/|$)#', $doc)) {
			return '';
		}

		$doc = rtrim($doc, '/');

		/* /tmp：PHP 上传临时文件与 session 默认落点，必须保留。 */
		return ($doc === '') ? '' : 'open_basedir = '.$doc.':/tmp';
	}
}

if (!function_exists('np_ini_write')) {
	/** 原子写 ini（临时文件 + rename）；成功返回 true。 */
	function np_ini_write($file, $content)
	{
		if (!is_string($file) || $file === '' || !is_scalar($content)) {
			return false;
		}

		$content = strval($content);

		/* 目标被替换成软链时拒绝写入，避免 root 面板把 ini 内容写到链接目标。 */
		if (is_link($file)) {
			return false;
		}

		$rand = function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 999999);
		$tmp = $file.'.tmp.'.getmypid().'.'.$rand;

		/* 临时文件同样拒绝预置软链；创建时 umask(0077) 收紧到 0600，写满后再设 0644。 */
		if (@is_link($tmp)) {
			return false;
		}

		$old_umask = umask(0077);
		$fp = @fopen($tmp, 'xb');
		umask($old_umask);

		if (!$fp) {
			return false;
		}

		$written = 0;
		$len = strlen($content);
		$ok = true;

		while ($written < $len) {
			$n = @fwrite($fp, substr($content, $written, 8192));

			if ($n === false || $n === 0) {
				$ok = false;
				break;
			}

			$written += $n;
		}

		if ($ok && !@fflush($fp)) {
			$ok = false;
		}

		if (!@fclose($fp)) {
			@unlink($tmp);
			return false;
		}

		if (!$ok || !@chmod($tmp, 0644) || !@rename($tmp, $file)) {
			@unlink($tmp);
			return false;
		}

		return true;
	}
}

if (!function_exists('np_ini_match_value')) {
	/**
	 * 从 ini 文本中按「配置键」字面匹配取值。
	 *
	 * 键必须经 preg_quote 转义后再进正则：像 opcache.enable 的 "."、未来含
	 * "+" "(" "[" 的键若直接拼接，会被当成正则元字符，误匹配其它行甚至使
	 * preg_match 返回 false，导致面板读到错误的「当前值」。
	 *
	 * @param string $data  ini 全文
	 * @param string $name  配置键（字面）
	 * @return string|null 命中返回行内等号右侧的值，未命中返回 null
	 */
	function np_ini_match_value($data, $name)
	{
		if (!is_scalar($name)) {
			return null;
		}

		$name = (string)$name;
		$esc = preg_quote($name, '/');

		/* 行首锚定 + 允许键/值前后空白：旧实现 /key = (.*)/ 会先命中被分号
		 * 注释掉的历史行（; memory_limit = 256M），把注释值当成当前生效配置
		 * 回显并可能在下次保存时回写；\r? 同时兼容 CRLF 的 ini 文件。 */
		if (preg_match('/^[ \t]*' . $esc . '[ \t]*=[ \t]*(.*?)[ \t]*\r?$/m', $data, $m)) {
			return $m[1];
		}

		return null;
	}
}
