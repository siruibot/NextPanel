<?php
/**
 * 静态资源版本号计算。
 *
 * 面板站点对所有 css/js 设置了 1 年 max-age（见 kangle etc/config.xml 的
 * mark_cache_control）。模板里的资源地址若不带版本号，升级后浏览器会继续
 * 使用缓存里的旧脚本，表现为「代码已修复、页面行为仍旧」。
 *
 * 因此把「可能被模板引用的资源目录」整体纳入版本号：目录中的
 * .js / .css 取最大 mtime，任文件更新都会让所有资源地址换新，
 * 无需在每次新增脚本时同步维护白名单。
 */
function ep_asset_version(array $dirs, array $files = array())
{
	$ver = 0;

	foreach ($files as $file) {
		if (!is_string($file) || $file === '' || !is_file($file)) {
			continue;
		}

		$mtime = @filemtime($file);

		if ($mtime !== false && (int) $mtime > $ver) {
			$ver = (int) $mtime;
		}
	}

	foreach ($dirs as $dir) {
		if (!is_string($dir) || $dir === '' || !is_dir($dir)) {
			continue;
		}

		$entries = @scandir($dir);

		if (!is_array($entries)) {
			continue;
		}

		foreach ($entries as $name) {
			if ($name === '.' || $name === '..' || !preg_match('/\.(js|css)$/i', $name)) {
				continue;
			}

			$path = $dir . '/' . $name;

			// 同名目录（如 x.js/）也会命中扩展名规则，filemtime 对目录同样
			// 返回时间戳；不排除会让「新建资源目录」意外改变全局版本号。
			if (!is_file($path)) {
				continue;
			}

			$mtime = @filemtime($path);

			if ($mtime !== false && (int) $mtime > $ver) {
				$ver = (int) $mtime;
			}
		}
	}

	return $ver;
}

/**
 * 带短期文件缓存的资源版本号计算（低负载）。
 *
 * 每个控制器实例化都会触发 tpl::singleton() 计算资源版本；高频 AJAX 轮询
 * （2-5s 一次）每次都 scandir + stat 全部 js/css 并不划算。这里把结果按
 * 版本标签写入 safe_dir/.ep-cache（0700 私有目录）短期缓存：
 *   - TTL 内且标签一致直接返回缓存值，跳过目录扫描；
 *   - 标签（面板版本号 + 视图目录）变化立即失效，升级后不会继续用旧版本号；
 *   - 缓存文件损坏/不可读时自动回退到 ep_asset_version() 重算并覆盖；
 *   - 原子写入（临时文件 + rename），并发请求不会读到半截 JSON。
 *
 * @param string $cache_file 缓存文件路径；空串表示不缓存
 * @param array  $dirs       资源目录
 * @param array  $files      显式资源文件
 * @param string $tag        失效标签（如版本号）
 * @param int    $ttl        缓存有效期（秒），<=0 表示不缓存
 * @return int
 */
function ep_asset_version_cached($cache_file, array $dirs, array $files = array(), $tag = '', $ttl = 30)
{
	$ttl = intval($ttl);
	$tag = strval($tag);
	$cache_file = is_string($cache_file) ? $cache_file : '';

	if ($cache_file !== '' && $ttl > 0 && is_file($cache_file)) {
		$raw = @file_get_contents($cache_file);
		$data = ($raw === false || $raw === '') ? null : @json_decode($raw, true);

		if (is_array($data) && isset($data['ver'], $data['ts'], $data['tag'])
			&& intval($data['ts']) > 0
			&& (time() - intval($data['ts'])) < $ttl
			&& (string) $data['tag'] === $tag) {
			return intval($data['ver']);
		}
	}

	$ver = ep_asset_version($dirs, $files);

	if ($cache_file !== '' && $ttl > 0) {
		$payload = @json_encode(array('ver' => $ver, 'ts' => time(), 'tag' => $tag));

		if ($payload !== false) {
			$rand = function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999);
			$tmp = $cache_file . '.tmp.' . getmypid() . '.' . $rand;
			/* 缓存目录可能被站点用户写入：预置同名软链可诱导面板把内容写穿到
			 * 任意路径，且默认权限会让版本缓存可被他人构造。拒绝软链并独占
			 * 创建、收紧到 0600。 */
			if (is_link($tmp)) {
				return $ver;
			}

			$old_umask = @umask(0077);
			$fp = @fopen($tmp, 'xb');
			@umask($old_umask);

			if (!$fp) {
				return $ver;
			}

			$len = strlen($payload);
			$written = 0;

			while ($written < $len) {
				$n = @fwrite($fp, substr($payload, $written, 4096));

				if ($n === false || $n === 0) {
					break;
				}

				$written += $n;
			}

			$flushed = @fflush($fp);
			$closed = @fclose($fp);

			if ($written !== $len || !$flushed || !$closed) {
				@unlink($tmp);
			}
			else {
				@chmod($tmp, 0600);

				if (!@rename($tmp, $cache_file)) {
					@unlink($tmp);
				}
			}
		}
	}

	return $ver;
}

?>
