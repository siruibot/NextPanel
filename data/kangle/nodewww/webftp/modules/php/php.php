<?php
require_once dirname(dirname(dirname(__FILE__))).'/framework/lib/phpini.lib.php';

/**
 * 合法 PHP 版本标识（如 php74/php84）：会拼进 ext/tpl_<version>/config.xml 路径与
 * vhost handler 配置值，只允许短字母数字下划线。
 */
function php_valid_version_name($version)
{
	return is_string($version) && preg_match('/^[A-Za-z0-9_]{2,32}$/', $version) === 1;
}

/**
 * 合法站点名（用于拼 /vhs/kangle/phpini/php-<name>.ini 与 per-site ini 路径）：
 * 字母数字开头，仅允许字母数字与 ._-，禁止 .. 穿越，避免删写站点目录外的 ini。
 */
function php_valid_site_name($name)
{
	return is_string($name) && $name !== '' && strpos($name, '..') === false
		&& preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $name) === 1;
}

function php_precreate($params)
{
	$default_version = daocall('setting', 'get', array('default_version'));
	/* default_version / vhostinfo.moduleversion 可能来自历史脏数据或外部迁移：
	 * 校验失败一律回落内置 php74，避免非法版本串拼进 tpl_<version> 路径或
	 * handler 值污染站点配置。 */
	if (!php_valid_version_name($default_version)) $default_version = 'php74';

	if (isset($params['resync']) && $params['resync'] == 1) {

		$vhostinfo = apicall('vhostinfo', 'get2', array($params['name'], 'moduleversion', 101));
		/* 站点未设置过 PHP 版本或查询失败时 get2 返回 false，直接取 value 在
		 * PHP 8 会告警；与 index.phpset 同口径判空，缺省回落默认版本。 */
		$value = (is_array($vhostinfo) && isset($vhostinfo['value'])) ? strval($vhostinfo['value']) : '';
		if($value === '' || !php_valid_version_name($value)) $value = $default_version;
		$prefix = php_get_handler_prefix($value);
		apicall('vhost', 'addInfo', array($params['name'], '1,php', 3, '1,'.$prefix.$value.',*', false));
		apicall('vhost', 'addInfo', array($params['name'], 'moduleversion', 101, $value, false));

	}else{

		if (!is_win() && php_valid_site_name(isset($params['name']) ? $params['name'] : '')) {
			// 同名站点重建时旧 per-site ini 若残留，会被新站点继承（含
			// disable_functions/open_basedir 等）。删不掉时清空内容退化为默认配置，
			// 避免旧配置静默套用；仍失败则留下日志便于排查。
			$ini_file = '/vhs/kangle/phpini/php-'.$params['name'].'.ini';

			if (file_exists($ini_file) && !@unlink($ini_file) && @file_put_contents($ini_file, '') === false) {
				error_log('NextPanel: 无法清理旧 PHP 站点配置 ' . $ini_file);
			}
		}

		$prefix = php_get_handler_prefix($default_version);
		apicall('vhost', 'addInfo', array($params['name'], '1,php', 3, '1,'.$prefix.$default_version.',*', false));
		apicall('vhost', 'addInfo', array($params['name'], 'moduleversion', 101, $default_version, false));

		if (!empty($params['default_index'])) {
			$default_indexs = explode(',', $params['default_index']);
			$indexs = array();
			$i = 100;

			foreach ($default_indexs as $index) {
				$indexs[] = array($index, 2, $i++, false);
			}
		}
		else {
			$indexs = array(
				array('index.htm', 2, '100', false),
				array('index.html', 2, '101', false),
				array('index.php', 2, '102', false)
				);
		}

		apicall('vhost', 'addInfos', array($params['name'], $indexs));
	}
}

function php_postcreate($params)
{
	// 让独立 fpm 容器（phpXX）能进入站点家目录读取 wwwroot 下文件。
	// kangle 创建 vhost 目录时通常为 700；对额外 PHP 版本需要组（GID 1100）可读，
	// 因此将站点根目录设置为 750，fpm worker 以同组运行即可访问。
	if (!is_win()) {
		// getDocRoot() 属于 vhostProduct，不是 vhost API 的方法；原调用恒返回 false，
		// 导致目录权限从未收紧、独立 fpm 容器无法读取站点文件。
		$doc_root = isset($params['doc_root']) && is_string($params['doc_root']) ? $params['doc_root'] : '';

		if ($doc_root === '') {
			$product = apicall('product', 'newProduct', array('vhost'));
			$doc_root = $product ? $product->getDocRoot($params['name']) : '';
		}

		if ($doc_root && is_dir($doc_root)) {
			@chmod($doc_root, 0750);
		}

		/* NP-05：站点创建即写入强制 open_basedir = doc_root:/tmp（per-site ini），
		 * 消灭「创建后、entrypoint 迁移前、未打开设置页」的隔离空窗。
		 * 已有 ini 时仅刷新 open_basedir 行，保留站点其他自定义配置；
		 * doc_root/站名异常时跳过（不设错路径导致整站 500）。 */
		$name = isset($params['name']) ? strval($params['name']) : '';
		if (php_valid_site_name($name)
			&& is_string($doc_root) && $doc_root !== '' && $doc_root[0] === '/'
			&& !preg_match('#[\x00-\x1F\x7F:]#', $doc_root)
			&& !preg_match('#(^|/)\.\.(/|$)#', $doc_root)) {
			$doc = rtrim($doc_root, '/');
			if ($doc !== '') {
				$ini_file = '/vhs/kangle/phpini/php-'.$name.'.ini';
				$cur = file_exists($ini_file) ? (string)@file_get_contents($ini_file) : '';
				/* 与 phpset 控制器同口径：open_basedir 恒强制，exec 禁用 / URL 开关
				 * 按环境变量可选（phpini.lib.php），内容不变则不写盘。 */
				$forced = array_merge(array('open_basedir = '.$doc.':/tmp'), np_ini_forced_lines());
				$final = np_ini_apply($cur, $forced);
				if ($final !== $cur) {
					/* 随机临时名 + 拒绝软链 + 独占创建 + 分块写满：站点 ini 位于
					 * root 可写目录，可预测的 pid 临时名可被同机低权进程预置符号
					 * 链接把配置写到任意文件，并发创建/修改也会互相覆盖。 */
					$rand = function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999);
					$tmp = $ini_file.'.tmp.'.getmypid().'.'.$rand;
					if (!@is_link($tmp)) {
						$fp = @fopen($tmp, 'xb');
						if ($fp) {
							$ok = true;
							$len = strlen($final);
							$off = 0;
							while ($off < $len) {
								$n = @fwrite($fp, substr($final, $off, 8192));
								if ($n === false || $n === 0) {
									$ok = false;
									break;
								}
								$off += $n;
							}
							if ($ok && (!@fflush($fp) || $off !== strlen($final))) {
								$ok = false;
							}
							if (!@fclose($fp) || !$ok) {
								@unlink($tmp);
							} else if (!@rename($tmp, $ini_file)) {
								@unlink($tmp);
							}
						}
					}
				}
			}
		}
	}
}

function php_get_version()
{
	static $cached = null;
	if ($cached !== null) {
		return $cached;
	}

	// cache detection result for 5 minutes to avoid repeated fsockopen/exec
	// 缓存放在 safe_dir 私有目录（0700）而非 /tmp：/tmp 可预测文件名可被站点用户
	// 预置符号链接，诱导面板（root）写入链接目标。缓存目录不可用时直接跳过缓存。
	$cache_file = '';
	$cache_base = isset($GLOBALS['safe_dir']) ? rtrim($GLOBALS['safe_dir'], '/\\') : '';
	if ($cache_base !== '') {
		$cache_dir = $cache_base . '/.ep-cache';
		if (!is_dir($cache_dir) && !@mkdir($cache_dir, 0700, true) && !is_dir($cache_dir)) {
			$cache_dir = '';
		}
		if ($cache_dir !== '') {
			/* 低负载：权限已收紧时跳过每请求 chmod。 */
			$cache_dir_perms = @fileperms($cache_dir);
			if ($cache_dir_perms === false || ($cache_dir_perms & 07777) !== 0700) {
				@chmod($cache_dir, 0700);
			}
			$cache_file = $cache_dir . '/php_versions.cache';
		}
	}
	$cache_ttl = 300;
	$cache_mtime = $cache_file !== '' ? @filemtime($cache_file) : false;
	if ($cache_file !== '' && $cache_mtime !== false && (time() - $cache_mtime) < $cache_ttl) {
		$cache_raw = @file_get_contents($cache_file);
		$data = is_string($cache_raw) ? @json_decode($cache_raw, true) : null;
		if (is_array($data)) {
			$cached = $data;
			return $data;
		}
	}

	$extdir = $GLOBALS['safe_dir'] . '../ext/';
	$opdir = @opendir($extdir);

	if (!$opdir) {
		$cached = false;
		return false;
	}

	$versions = array();
	while (($file = readdir($opdir)) !== false) {
		if ($file == '.' || $file == '..') {
			continue;
		}

		if (!is_dir($extdir . $file) || strpos($file, 'php') === false || substr($file, -4) === '.bak') {
			continue;
		}

		if (substr($file, 0, 4) == 'tpl_') {
			$name = substr($file, 4);
			if (is_win() && $name == 'php5217') {
				$name = 'php52';
			}
		}
		else {
			$name = $file;
		}

		if (!php_valid_version_name($name)) {
			continue;
		}

		if (!php_version_available($extdir . $file, $name)) {
			continue;
		}

		$versions[$name] = 'PHP-' . substr($name, -2, 1) . '.' . substr($name, -1, 1);
	}

	@closedir($opdir);
	ksort($versions);

	if ($cache_file !== '') {
		/* 并发请求同时刷新缓存时直接覆盖会读到半截 JSON 并触发重复探测；
		 * 写同目录随机临时文件后 rename 原子替换。 */
		$payload = json_encode($versions);

		if ($payload !== false) {
			/* 随机临时名 + 拒绝软链 + 独占创建 + 分块写满：缓存目录虽已 0700，
			 * 仍防止低权进程预置符号链接与并发写入共用同一临时文件。 */
			$rand = function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999);
			$tmp = $cache_file . '.tmp.' . getmypid() . '.' . $rand;

			if (!@is_link($tmp)) {
				$fp = @fopen($tmp, 'xb');
				if ($fp) {
					$ok = true;
					$plen = strlen($payload);
					$poff = 0;
					while ($poff < $plen) {
						$n = @fwrite($fp, substr($payload, $poff, 8192));
						if ($n === false || $n === 0) {
							$ok = false;
							break;
						}
						$poff += $n;
					}
					if ($ok && (!@fflush($fp) || $poff !== strlen($payload))) {
						$ok = false;
					}
					if (!@fclose($fp) || !$ok) {
						@unlink($tmp);
					} else {
						@chmod($tmp, 0600);
						if (!@rename($tmp, $cache_file)) {
							@unlink($tmp);
						}
					}
				}
			}
		}
	}
	$cached = $versions;
	return $versions;
}

function php_version_available($dir, $name)
{
	// PHP 5.2 runtime libraries are missing on modern systems, force exclude
	if ($name == 'php52') {
		return false;
	}

	$config = $dir . '/config.xml';
	if (!file_exists($config)) {
		return false;
	}

	$content = @file_get_contents($config);
	if ($content === false) {
		return false;
	}

	// resolve %{config_dir} placeholder to the actual extension directory
	$content = str_replace('%{config_dir}', $dir, $content);

	// remote fastcgi via <server> (e.g. php82 container), short timeout to avoid 504
	/* 两种属性顺序的正则捕获组顺序相反：host 在前时 [1]=host、[2]=port；port 在前时
	 * [1]=port、[2]=host。原实现两种都按 [1]=host/[2]=port 取值，port 写在前面时
	 * host 被赋成端口号、port 被 intval('主机名') 变成 0，函数误报该 PHP 版本不可用。 */
	$host = '';
	$port = 0;
	$has_server = false;

	if (preg_match("/<server[^>]*host=['\"]([^'\"]+)['\"][^>]*port=['\"]([^'\"]+)['\"]/i", $content, $matches)) {
		$host = $matches[1];
		$port = intval($matches[2]);
		$has_server = true;
	}
	else if (preg_match("/<server[^>]*port=['\"]([^'\"]+)['\"][^>]*host=['\"]([^'\"]+)['\"]/i", $content, $matches)) {
		$port = intval($matches[1]);
		$host = $matches[2];
		$has_server = true;
	}

	if ($has_server) {
		if ($port <= 0) {
			return false;
		}
		$fp = @fsockopen($host, $port, $errno, $errstr, 0.5);
		if ($fp) {
			@fclose($fp);
			return true;
		}
		return false;
	}

	// remote fastcgi via <cmd listen='host:port'> (兼容旧配置)
	if (preg_match("/<cmd[^>]*listen=['\"]([^'\"]+)['\"]/i", $content, $matches)) {
		$listen = $matches[1];
		if ($listen !== 'local') {
			if (strpos($listen, ':') === false) {
				return false;
			}
			list($host, $port) = explode(':', $listen);
			$port = intval($port);
			if ($port <= 0) {
				return false;
			}
			$fp = @fsockopen($host, $port, $errno, $errstr, 0.5);
			if ($fp) {
				@fclose($fp);
				return true;
			}
			return false;
		}
	}

	// local binary (e.g. php74 built into kangle container)
	if (preg_match("/<cmd[^>]*file=['\"]([^'\"]+)['\"]/i", $content, $matches)) {
		$bin = $matches[1];
		return file_exists($bin) && is_executable($bin);
	}

	return false;
}

/**
 * 根据 ext 配置判断该 PHP 版本是本地 CGI（cmd:）还是远程 FPM（server:）
 */
function php_get_handler_prefix($version)
{
	if (!php_valid_version_name($version)) {
		return 'cmd:';
	}
	$cfg = $GLOBALS['safe_dir'] . '../ext/tpl_' . $version . '/config.xml';
	if (!file_exists($cfg)) {
		return 'cmd:';
	}
	$content = @file_get_contents($cfg);
	if ($content === false) {
		return 'cmd:';
	}
	if (stripos($content, '<server') !== false) {
		return 'server:';
	}
	return 'cmd:';
}

function php_destroy($params)
{
}

function php_link($params)
{
	$versions = php_get_version();
	/* 扩展目录不可读时 php_get_version() 返回 false：count(false) 在 PHP 8
	 * 抛 TypeError，主机信息（含该模块链接）整页 500。 */
	$versions = is_array($versions) ? $versions : array();
	$str = '';

	if (1 < count($versions)) {
		$vhostinfo = apicall('vhostinfo', 'get2', array(getRole('vhost'), 'moduleversion', 101));
		/* 站点未设置过 PHP 版本时 get2 返回 false，直接取 value 会告警。 */
		$value = (is_array($vhostinfo) && isset($vhostinfo['value'])) ? strval($vhostinfo['value']) : '';
		$str = '<form action=\'?c=index&a=module&op=php_version\' method=\'POST\'>切换php版本:<select name=v>';

		foreach ($versions as $k => $v) {
			$str .= '<option value=\'' . $k . '\' ';

			if ($value == $k) {
				$str .= 'selected';
			}

			$str .= '>' . $v . '</option>';
		}

		$str .= '</select><input value=\'确定\' type=\'submit\'></form>';
	}

	return $str;
}

function php_update($params)
{
}

function php_cron($params)
{
}

function php_call($params)
{
	if (ep_request_str('op') === 'php_version') {
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$v = ep_request_str('v');
		if(empty($v))return false;
		$vhost = getRole('vhost');
		$ver = php_get_version();
		/* 扩展目录不可读时返回 false，array_key_exists(false) 在 PHP 8 抛 TypeError。 */
		if(!is_array($ver) || !array_key_exists($v, $ver)) return;

		$prefix = php_get_handler_prefix($v);
		$arr['value'] = '1,' . $prefix . $v . ',*';

		// 先落库新版本，再清理旧自定义 ini：原实现先删 ini 且忽略两个 apicall
		// 的结果，升级失败时旧配置已经丢失、旧 handler 仍生效，状态与界面不一致。
		if (!apicall('vhost', 'updateInfo', array($vhost, '1,php', $arr, 3))) {
			return false;
		}

		if (!apicall('vhostinfo', 'set2', array($vhost, 'moduleversion', 101, $v))) {
			return false;
		}

		if (!is_win()) {
			// 旧版本自定义 ini 删不掉时若继续切换，它会被套用到新版本（含
			// disable_functions/open_basedir 等），配置与界面不一致；直接中止切换。
			$ini = '/vhs/kangle/phpini/php-' . $vhost . '.ini';

			if (file_exists($ini) && !@unlink($ini)) {
				return false;
			}

			/* 清空旧自定义配置后立刻落回仅含强制项的默认 ini：切回内置 php74
			 * （cmd:）时 open_basedir 只由 per-site ini 提供，不重建会留下
			 * 「切版本后、到下次启动迁移前」的无隔离窗口。doc_root 异常时跳过。 */
			$user = function_exists('ep_vhost_user') ? ep_vhost_user($vhost) : array();
			$doc = (is_array($user) && isset($user['doc_root'])) ? $user['doc_root'] : '';
			$line = np_ini_basedir_line($doc);

			if ($line !== '') {
				$forced = array_merge(array($line), np_ini_forced_lines());
				np_ini_write($ini, np_ini_apply('', $forced));
			}
		}
	}
}

function php_get_cli_version()
{
	// 主容器仅内置 php7.4 CLI；额外 PHP 版本在独立容器，无容器内 CLI
	if (file_exists('/usr/bin/php74')) {
		return 'php74';
	}
	return null;
}

function php_set_cli_version($version)
{
	// 仅允许设置 php74；空值时删除 /usr/bin/php 软链
	if (empty($version) || $version == 'php74') {
		if (empty($version)) {
			shell_exec('rm -f /usr/bin/php');
			// rm -f 在 /usr/bin 只读时也会返回成功状态，必须回读确认软链已消失。
			return !file_exists('/usr/bin/php') && !is_link('/usr/bin/php');
		}

		shell_exec('ln -sf /usr/bin/php74 /usr/bin/php');
		// ln -sf 失败不会抛错给调用方；回读真实指向，避免界面显示已切换但 CLI 仍是旧版本。
		return is_link('/usr/bin/php') && readlink('/usr/bin/php') === '/usr/bin/php74';
	}

	return false;
}