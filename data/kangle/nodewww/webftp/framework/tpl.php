<?php
include_once SYS_ROOT . '/smarty/libs/Smarty.class.php';

use Smarty\Smarty;

class TPL
{
	static private $instance;

	/**
	 * Smarty 4 会对模板表达式里的 PHP 函数报告弃用；只注册现有模板实际
	 * 使用的固定白名单，不开放任意函数调用。ep_json_for_script 与
	 * 表达式中的 is_https 也统一经 modifier 注册表解析。
	 */
	static private function register_functions($tpl)
	{
		$functions = array(
			'basename', 'ceil', 'date', 'gethostbyname', 'implode', 'intval',
			'md5', 'number_format', 'strncasecmp', 'time', 'urlencode',
			'ep_json_for_script', 'ep_js_source', 'is_https'
		);
		foreach ($functions as $function) {
			$tpl->registerPlugin('modifier', $function, $function);
		}
	}

	static public function template_config($dir)
	{
		$tpl = new Smarty();
		$tpl->setCompileDir(SYS_ROOT . '/templates_c/');
		$tpl->setCaching(false);
		// 模板随版本发布，编译缓存由 upgrade.sh / 面板「清理模板缓存」统一失效；
		// 关闭每次请求的模板 mtime 校验，省去大量 stat。
		$tpl->setCompileCheck(false);
		$tpl->setLeftDelimiter('{{');
		$tpl->setRightDelimiter('}}');
		$tpl->setTemplateDir($dir);
		self::register_functions($tpl);
		return $tpl;
	}

	static public function singleton()
	{
		if (!(self::$instance instanceof Smarty)) {
			self::$instance = new Smarty();
			self::register_functions(self::$instance);
			self::$instance->setUseSubDirs(true);
			$view_dir = daocall('setting', 'get', array('view_dir'));

			if (!$view_dir) {
				$view_dir = 'default';
			}

			if (defined('VHOST_PATH')) {
				if (is_mobile_request()) {
					$view_dir = 'ws';

					if (!file_exists(APPLICATON_ROOT . '/view/' . $view_dir)) {
						$view_dir = 'default';
					}
				}
			}
			else {
				$view_dir = 'default';
			}

			// view_dir 来自数据库设置（管理端「视图目录」）；只接受单段目录名且必须
			// 真实存在，避免被写入 ../ 之类内容后把模板 / 编译目录指向仓库外部。
			if (!is_string($view_dir) || !preg_match('/^[A-Za-z0-9_-]+$/', $view_dir)
				|| !is_dir(APPLICATON_ROOT . '/view/' . $view_dir)) {
				$view_dir = 'default';
			}

			self::$instance->setTemplateDir(APPLICATON_ROOT . '/view/' . $view_dir);
			self::$instance->setCompileDir(SYS_ROOT . '/templates_c/' . $view_dir);

			if (!defined('TPL_ROOT')) {
				// STATIC 会被拼进 <script src> / <link href>；PHP_SELF 受请求路径影响，
				// 改用 SCRIPT_NAME 并做字符白名单，避免畸形路径污染资源地址。
				$script_name = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '';
				$script_name = preg_replace('#[^A-Za-z0-9_./-]#', '', $script_name);
				$tpl_root = dirname($script_name);

				if ($tpl_root === '/' || $tpl_root === '\\' || $tpl_root === '.') {
					$tpl_root = '';
				}

				define('TPL_ROOT', $tpl_root);
			}

			$static = TPL_ROOT;

			if (substr($static, 0 - 1) != '/') {
				$static .= '/';
			}

			$static .= 'view/' . $view_dir . '/';
			self::$instance->assign('STATIC', $static);
			self::$instance->assign('role', getRoles());
			self::$instance->setLeftDelimiter('{{');
			self::$instance->setRightDelimiter('}}');
			// 同 template_config()：模板变更由升级流程/手动清缓存触发重编译。
			self::$instance->setCompileCheck(false);

			// 主题只保留一份：webftp/style/ep-theme.css。
			// admin / vhost 共用，避免两份 58KB CSS 漂移；自定义视图仍可放
			// view/<dir>/common/ep-theme.css 覆盖。
			$shared_theme = dirname(APPLICATON_ROOT) . '/style/ep-theme.css';
			$local_theme = APPLICATON_ROOT . '/view/' . $view_dir . '/common/ep-theme.css';
			$theme_url = '';

			if (file_exists($shared_theme)) {
				$theme_ver = @filemtime($shared_theme);
				$theme_base = dirname(TPL_ROOT);
				if ($theme_base === '/' || $theme_base === '\\' || $theme_base === '.') {
					$theme_base = '';
				}
				$theme_url = rtrim($theme_base, '/') . '/style/ep-theme.css' . ($theme_ver ? '?v=' . $theme_ver : '');
			}
			else if (file_exists($local_theme)) {
				$theme_ver = @filemtime($local_theme);
				$theme_url = $static . 'common/ep-theme.css' . ($theme_ver ? '?v=' . $theme_ver : '');
			}

			if ($theme_url) {
				// 以静态资源 + mtime 版本号输出，交给浏览器/CDN 缓存：
				// 之前把整份 CSS 内联进每个页面（约 50KB/请求），既无法缓存也拖慢首屏。
				self::$instance->assign('ep_theme_url', $theme_url);
			}

			// 静态资源统一版本号。Kangle 对 css/js 设置 1 年 max-age，没有版本号
			// 时升级后浏览器会长期使用旧脚本（表现为「已修复但行为没变」）。
			// 除固定文件外，还要扫描当前视图的 js/scripts/common 目录：面板自身的
			// 脚本（如 vhost/js/speed.js）不在固定清单里，新增后必须自动纳入，
			// 否则维护者每次都要记得手改列表。
			require_once SYS_ROOT . '/lib/assetver.php';
			$asset_files = array(
				$shared_theme,
				APPLICATON_ROOT . '/view/' . $view_dir . '/common/csrf.js',
				APPLICATON_ROOT . '/view/' . $view_dir . '/common/reauth.js'
			);
			$asset_dirs = array(
				dirname(APPLICATON_ROOT) . '/style',
				dirname(APPLICATON_ROOT) . '/style/js',
				APPLICATON_ROOT . '/view/' . $view_dir . '/js',
				APPLICATON_ROOT . '/view/' . $view_dir . '/scripts',
				APPLICATON_ROOT . '/view/' . $view_dir . '/common'
			);
			/* 低负载：高频 AJAX 轮询也会走到这里，资源目录扫描结果按「面板版本 + 视图目录」
			 * 落 safe_dir/.ep-cache 短期缓存（30s），TTL 内不再重复 scandir/stat；升级换版本号
			 * 立即失效，避免旧资源版本号被长期沿用。 */
			$asset_cache = '';
			$asset_cache_base = isset($GLOBALS['safe_dir']) ? rtrim(strval($GLOBALS['safe_dir']), '/\\') : '';

			if ($asset_cache_base !== '') {
				$asset_cache_dir = $asset_cache_base . '/.ep-cache';

				if (!is_dir($asset_cache_dir) && !@mkdir($asset_cache_dir, 0700, true) && !is_dir($asset_cache_dir)) {
					$asset_cache_dir = '';
				}

				if ($asset_cache_dir !== '') {
					/* 低负载：权限已是 0700 时不再每请求 chmod（修改 inode 的 syscall）。 */
					$asset_cache_perms = @fileperms($asset_cache_dir);
					if ($asset_cache_perms === false || ($asset_cache_perms & 07777) !== 0700) {
						@chmod($asset_cache_dir, 0700);
					}
					$asset_cache = $asset_cache_dir . '/assetver_' . $view_dir . '.cache';
				}
			}

			$asset_tag = (defined('NEXPANEL_VERSION') ? NEXPANEL_VERSION : '') . '|' . $view_dir;
			$asset_ver = ep_asset_version_cached($asset_cache, $asset_dirs, $asset_files, $asset_tag, 30);
			self::$instance->assign('ep_asset_ver', $asset_ver ? $asset_ver : '1');
		}

		return self::$instance;
	}
}

?>