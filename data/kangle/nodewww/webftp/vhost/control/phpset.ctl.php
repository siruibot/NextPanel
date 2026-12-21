<?php
needRole('vhost');
require_once dirname(dirname(dirname(__FILE__))).'/framework/lib/phpini.lib.php';
class PhpsetControl extends Control
{
	private $ini_dir = '/vhs/kangle/phpini';
	// 面板「PHP 扩展开关」落点根目录：kangle 容器内路径 = 宿主 ./data/kangle/etc/php-fpm-ini/。
	// add_php.sh 把其中【按版本划分的子目录】<phpXX>/ 以只读绑定挂载进对应 fpm 容器的
	// /usr/local/etc/php/conf.d/zz-panel（镜像 PHP_INI_SCAN_DIR 已含该子目录，且 PHP
	// 扫描不递归，故必须整版目录挂载而非共用一层）。写 enable-<ext>.ini = 开，删除 = 关，
	// 重启容器后 php -m 立即反映。开关为容器级（该 PHP 版本所有站点共享）。
	private $fpm_ini_dir = '/vhs/kangle/etc/php-fpm-ini';
	private $fpm_container_prefix = 'phpfpm-';
	// 面板所在 kangle 镜像内置 docker CLI（kangle/Dockerfile:122），配合 docker.sock 只读挂载
	private $docker_bin = '/usr/bin/docker';
	private $php_name;

	private $php_extension_dir = [
		'5.2' => '/lib/php/extensions/no-debug-non-zts-20060613',
		'5.3' => '/lib/php/extensions/no-debug-non-zts-20090626',
		'5.4' => '/lib/php/extensions/no-debug-non-zts-20100525',
		'5.5' => '/lib/php/extensions/no-debug-non-zts-20121212',
		'5.6' => '/lib/php/extensions/no-debug-non-zts-20131226',
		'7.0' => '/lib/php/extensions/no-debug-non-zts-20151012',
		'7.1' => '/lib/php/extensions/no-debug-non-zts-20160303',
		'7.2' => '/lib/php/extensions/no-debug-non-zts-20170718',
		'7.3' => '/lib/php/extensions/no-debug-non-zts-20180731',
		'7.4' => '/lib/php/extensions/no-debug-non-zts-20190902',
		'8.0' => '/lib/php/extensions/no-debug-non-zts-20200930',
		'8.1' => '/lib/php/extensions/no-debug-non-zts-20210902',
		'8.2' => '/lib/php/extensions/no-debug-non-zts-20220829',
		'8.3' => '/lib/php/extensions/no-debug-non-zts-20230831',
		'8.4' => '/lib/php/extensions/no-debug-non-zts-20240924',
	];

	// 本地 CGI（php74 内置）专用 Zend/加密加载器开关，走旧的 per-site ini 机制
	private $php_extensions = [
		'opcache' => [
			'name' => 'Opcache',
			'description' => '用于缓存并加速PHP脚本，开发模式请勿开启',
			'file' => 'opcache.so',
			'data' => "zend_extension={file}\nopcache.enable=1\nopcache.memory_consumption=128\nopcache.interned_strings_buffer=8\nopcache.max_accelerated_files=4000\nopcache.revalidate_freq=60\nopcache.fast_shutdown=1",
			'sort' => 2
			],
		'ioncube' => [
			'name' => 'ionCube Loader',
			'description' => '用于解密ionCube Encoder加密的PHP脚本',
			'file' => 'ioncube_loader',
			'data' => "zend_extension={file}",
			'sort' => 1
			],
		'sourceguardian' => [
			'name' => 'SourceGuardian',
			'description' => '用于解密SourceGuardian加密的PHP脚本',
			'file' => 'ixed',
			'data' => "extension={file}",
			'sort' => 6
			],
		'swooleloader2' => [
			'name' => 'Swoole Loader 2',
			'description' => '用于解密Swoole Compiler v2加密的PHP脚本',
			'file' => 'swoole_loader22',
			'data' => "extension={file}",
			'sort' => 4
			],
		'swooleloader3' => [
			'name' => 'Swoole Loader 3',
			'description' => '用于解密Swoole Compiler v3加密的PHP脚本',
			'file' => 'swoole_loader31',
			'data' => "extension={file}",
			'sort' => 5
			],
		'zend' => [
			'name' => 'ZendGuardLoader',
			'description' => '用于解密ZendGuard加密的PHP脚本',
			'file' => 'ZendGuardLoader',
			'data' => "zend_extension={file}",
			'sort' => 3
			],
	];

	// fpm 容器动态扩展的中文说明（未命中的扩展名回落通用说明）
	private $fpm_ext_hints = [
		'exif' => '读取 JPG/TIFF 等图片的 EXIF 元数据',
		'redis' => 'Redis 数据库客户端扩展',
		'memcached' => 'Memcached 客户端扩展',
		'soap' => 'SOAP Web Service 支持',
		'xdebug' => 'PHP 调试与分析扩展，生产环境请勿开启',
		'intl' => '国际化（ICU）支持',
		'zip' => 'ZIP 压缩包读写支持',
		'gd' => 'GD 图像库（验证码/缩略图常用）',
		'opcache' => 'PHP 脚本字节码缓存加速',
	];

	private $php_configs = [
		'display_errors' => [
			'description' => '是否输出详细错误信息',
			'type' => 'switch',
			'value' => 'Off'
		],
		'short_open_tag' => [
			'description' => '是否开启短标签',
			'type' => 'switch',
			'value' => 'On'
		],
		'max_execution_time' => [
			'description' => '脚本超时时间',
			'type' => 'number',
			'minlimit' => 10,
			'maxlimit' => 300,
			'value' => '30'
		],
		'default_socket_timeout' => [
			'description' => 'socket超时时间',
			'type' => 'number',
			'minlimit' => 10,
			'maxlimit' => 300,
			'value' => '60'
		],
		'memory_limit' => [
			'description' => 'PHP运行内存限制',
			'type' => 'number-M',
			'minlimit' => 16,
			'maxlimit' => 512,
			'value' => '128M'
		],
		'post_max_size' => [
			'description' => 'POST数据最大限制',
			'type' => 'number-M',
			'minlimit' => 10,
			'maxlimit' => 100,
			'value' => '100M'
		],
		'file_uploads' => [
			'description' => '是否允许上传文件',
			'type' => 'switch',
			'value' => 'On'
		],
		'upload_max_filesize' => [
			'description' => '上传文件最大限制',
			'type' => 'number-M',
			'minlimit' => 10,
			'maxlimit' => 100,
			'value' => '100M'
		],
		'max_file_uploads' => [
			'description' => '上传文件个数限制',
			'type' => 'number',
			'minlimit' => 1,
			'maxlimit' => 50,
			'value' => '20'
		],
	];

	public function __construct()
	{
		parent::__construct();
		if(!is_dir($this->ini_dir)) mkdir($this->ini_dir);

		$vhostinfo = apicall('vhostinfo', 'get2', array(getRole('vhost'), 'moduleversion', 101));
		// 站点未绑定 PHP 或查询失败时返回 false/空行：原实现直接取 ['value'] 会告警，
		// 并把后文的 ext 路径拼成 /vhs/kangle/ext//... 读到错误文件。
		$this->php_name = (is_array($vhostinfo) && isset($vhostinfo['value'])) ? strval($vhostinfo['value']) : '';
	}

	private function getCurrentExtensions($ini_data)
	{
		$phpver = substr($this->php_name,-2,1).'.'.substr($this->php_name,-1,1);
		if(!isset($this->php_extension_dir[$phpver])) return [];
		$extension_dir = '/vhs/kangle/ext/'.$this->php_name.$this->php_extension_dir[$phpver];
		if(!is_dir($extension_dir)) return [];

		$file_list = [];
		$files = scandir($extension_dir);
		// 目录存在但不可读时 scandir 返回 false，foreach(false) 在 PHP 8 告警。
		if (!is_array($files)) return [];
		foreach($files as $file){
            if($file == '.' || $file == '..') continue;
			$file_list[] = $file;
		}

		$list = [];
		foreach($this->php_extensions as $name=>$row){
			$file_name = null;
			foreach($file_list as $file){
				if(strpos($file, $row['file'])!==false){
					$file_name=$file;
					break;
				}
			}
			if($file_name){
				$row['file'] = $file_name;
				$row['data'] = str_replace('{file}', $file_name, $row['data']);
				$row['value'] = strpos($ini_data, $row['file'])!==false ? 1 : 0;
				$list[$name] = $row;
			}
		}
		return $list;
	}

	private function getCurrentConfigs($ini_data)
	{
		$templete_file = $this->php_name === '' ? '' : '/vhs/kangle/ext/'.$this->php_name.'/php-templete.ini';
		$templete_data = $templete_file === '' ? false : @file_get_contents($templete_file);
		if($templete_data === false) $templete_data = '';

		$list = [];
		foreach($this->php_configs as $name=>$row){
			// fpm 版本没有 php-templete.ini（页面自带默认值即基线），先兜底防止未定义索引
			$row['dvalue'] = $row['value'];
			// 键必须字面匹配（preg_quote）：含 "." "+" 等元字符的键直接拼接正则会
			// 误匹配其它行（opcache.enable 中 "." 通配）甚至让 preg_match 返回 false。
			$tpl_val = np_ini_match_value($templete_data, $name);
			if ($tpl_val !== null) {
				$row['dvalue'] = $tpl_val;
			}
			$ini_val = np_ini_match_value($ini_data, $name);
			if ($ini_val !== null) {
				$row['value'] = $ini_val;
			}else{
				$row['value'] = $row['dvalue'];
			}
			if($row['type'] == 'switch'){
				$row['value'] = $row['value']=='On'?1:0;
				$row['dvalue'] = $row['dvalue']=='On'?1:0;
			}elseif($row['type'] == 'number'){
				$row['value'] = intval($row['value']);
				$row['dvalue'] = intval($row['dvalue']);
			}elseif($row['type'] == 'number-M'){
				$row['value'] = intval(substr($row['value'],0,-1));
				$row['dvalue'] = intval(substr($row['dvalue'],0,-1));
			}
			$list[$name] = $row;
		}
		return $list;
	}

	/* ────────────────────── fpm 容器扩展开关（挂载目录方案） ────────────────────── */

	/**
	 * 由 PHP 版本标识推导 fpm 容器名；非法/内置版本返回 null。
	 * 与 add_php.sh 的 container_name=phpfpm-<phpXX> 约定一致。
	 */
	private function containerNameFor($php_name)
	{
		if(!preg_match('/^php[0-9]+$/', (string)$php_name)){
			return null;
		}
		return $this->fpm_container_prefix.$php_name;
	}

	/**
	 * 当前站点 PHP 运行时是否为独立 fpm 容器（远程 fastcgi），
	 * 区别于主容器内置 php74（local cmd:，走旧 per-site ini 机制）。
	 */
	private function isFpmRuntime()
	{
		static $is = null;
		if($is !== null) return $is;

		$is = false;
		$container = $this->containerNameFor($this->php_name);
		if($container){
			$prefix = modcall('php', 'php_get_handler_prefix', array($this->php_name));
			$is = ($prefix === 'server:');
		}
		return $is;
	}

	/**
	 * 当前 PHP 版本的开关目录（与 add_php.sh 挂载的按版本子目录一致）。
	 * 仅在 isFpmRuntime() 为真时调用；php_name 已通过 ^php[0-9]+$ 校验。
	 */
	private function fpmIniDir()
	{
		return $this->fpm_ini_dir.'/'.$this->php_name;
	}

	/* ────────────────────── NP-05：per-site open_basedir 强制隔离 ──────────────────────
	 * 所有站点共享 phpXX 容器与 /home/ftp 挂载，默认无 open_basedir 时站点 A 的 PHP
	 * 可直接读取站点 B 的文件（跨租户数据泄露）。kangle 引擎支持 per-site ini
	 * （/vhs/kangle/phpini/php-<vhost>.ini）中的 open_basedir，面板在写 ini 时强制
	 * 附加该指令（用户配置白名单不含此项，且写入前过滤旧行防篡改）。
	 * 注意：open_basedir 是 PHP 层约束而非绝对沙箱，但可阻断常规跨站读写。 */

	/**
	 * 计算当前站点的强制 open_basedir 行；doc_root 异常时返回空串（不启用，
	 * 宁可保持原状也不能设错路径导致整站 500）。
	 */
	private function openBasedirLine($vhost)
	{
		$user = ep_vhost_user($vhost);
		$doc = (is_array($user) && isset($user['doc_root'])) ? strval($user['doc_root']) : '';
		/* 校验与拼接统一在 phpini.lib：doc_root 异常返回空串（不启用），
		 * 正常时返回 "open_basedir = <doc>:/tmp"（/tmp 供上传与 session）。 */
		return np_ini_basedir_line($doc);
	}

	/**
	 * 生成站点 ini 的最终内容：剥离既有托管键（open_basedir / disable_functions /
	 * allow_url_fopen，含用户可能注入的），末尾追加面板强制行——open_basedir 恒有，
	 * exec 禁用与 URL 开关按环境变量可选（见 phpini.lib.php）。返回 false 表示
	 * doc_root 异常（调用方保持旧行为，不设错路径导致整站 500）。
	 */
	private function iniWithBasedir($vhost, $ini_data)
	{
		$line = $this->openBasedirLine($vhost);
		if($line === '') return false;
		$forced = array_merge(array($line), np_ini_forced_lines());
		return np_ini_apply($ini_data, $forced);
	}

	/** NP-06：检测本次 fpm 扩展提交与磁盘现状是否存在实际差异（用于权限门槛）。 */
	private function fpmExtChangeRequested($pending_on, $pending_off)
	{
		foreach((array)$pending_on as $name){
			if(!file_exists($this->fpmIniDir().'/enable-'.$name.'.ini')) return true;
		}
		foreach((array)$pending_off as $name){
			if(file_exists($this->fpmIniDir().'/enable-'.$name.'.ini')) return true;
		}
		return false;
	}

	/**
	 * 面板私有缓存目录（0700），位于 safe_dir 下。
	 * 不使用 /tmp 下的可预测文件名：站点用户在 /tmp 可写，能预置符号链接，
	 * 诱导面板（root）把缓存内容写到链接目标，造成越权覆盖。
	 */
	private function cacheDir()
	{
		$base = isset($GLOBALS['safe_dir']) ? rtrim($GLOBALS['safe_dir'], '/\\') : '';
		if($base === '') return '';

		$dir = $base.'/.ep-cache';
		if(!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return '';
		@chmod($dir, 0700);
		return $dir;
	}

	/** 当前 fpm 容器的扩展探测缓存文件；缓存目录不可用时返回空串（跳过缓存）。 */
	private function fpmExtCacheFile($container)
	{
		$dir = $this->cacheDir();
		if($dir === '') return '';
		$name = preg_replace('/[^A-Za-z0-9_.-]/', '_', (string)$container);
		return $dir.'/fpm_exts_'.$name.'.cache';
	}

	/**
	 * 一次性探测容器内「已加载模块」与「扩展目录里的 .so」。
	 * 返回 ['loaded'=>[..], 'sos'=>[name=>path], 'ok'=>bool]；docker 不可用/容器未跑时 ok=false。
	 */
	private function probeFpmContainer($container)
	{
		$fail = ['loaded'=>[], 'sos'=>[], 'ok'=>false];
		if(!$container || !is_executable($this->docker_bin)) return $fail;

		$script = 'php -m 2>/dev/null | tr "\n" ","; echo "|"; '
			.'find /usr/local/lib/php/extensions -name "*.so" 2>/dev/null | tr "\n" ","';
		// timeout 兜底：docker daemon 异常时不拖死页面（容器内 /usr/bin/timeout 实测存在）
		$cmd = 'timeout 10 '.escapeshellarg($this->docker_bin).' exec '.escapeshellarg($container)
			.' sh -c '.escapeshellarg($script).' 2>/dev/null';
		exec($cmd, $out, $code);
		if($code !== 0) return $fail;

		$line = trim(implode('', (array)$out));
		$pos = strpos($line, '|');
		if($pos === false) return $fail;

		$loaded = [];
		foreach(explode(',', substr($line, 0, $pos)) as $m){
			$m = strtolower(trim($m));
			if($m !== '') $loaded[] = $m;
		}
		$sos = [];
		foreach(explode(',', substr($line, $pos + 1)) as $path){
			$path = trim($path);
			if($path === '' || strtolower(substr($path, -3)) !== '.so') continue;
			$name = strtolower(substr(basename($path), 0, -3));
			// 只接受安全扩展名，防止异常文件名注入后续路径拼接
			if(preg_match('/^[a-z0-9_]{1,32}$/', $name)) $sos[$name] = $path;
		}
		return ['loaded'=>$loaded, 'sos'=>$sos, 'ok'=>true];
	}

	/**
	 * fpm 容器面板可开关扩展列表（探测结果缓存 300s；写入开关后立即失效）。
	 * 候选规则：
	 *  - 容器内存在 <ext>.so 且当前未加载（= 镜像预装但出厂未启用，如 soap/redis）；
	 *  - 已被镜像级 ini 启用（php -m 已含，如 exif/intl）的不展示——面板无法关它，
	 *    展示了只会造成“开了个假开关”的错觉；
	 *  - 已存在面板 enable-<ext>.ini 的恒展示（保证能再次关掉，即使探测暂时失败）。
	 */
	private function getFpmExtensions()
	{
		$container = $this->containerNameFor($this->php_name);
		if(!$container) return [];

		$cache_file = $this->fpmExtCacheFile($container);
		$probe = null;
		$cache_mtime = $cache_file !== '' ? @filemtime($cache_file) : false;
		if($cache_file !== '' && $cache_mtime !== false && (time() - $cache_mtime) < 300){
			$cache_raw = @file_get_contents($cache_file);
			$data = is_string($cache_raw) ? @json_decode($cache_raw, true) : null;
			if(is_array($data) && !empty($data['ok'])) $probe = $data;
		}
		if($probe === null){
			$probe = $this->probeFpmContainer($container);
			if($probe['ok'] && $cache_file !== ''){
				/* 随机临时名 + 拒绝预置软链 + 独占创建 + 分块写满：并发保存/短写
				 * 不会互相覆盖或留下半截 ini（FPM 加载失败导致站点 500）。 */
				$payload = json_encode($probe);
				if($payload !== false){
					$tmp = $cache_file.'.tmp.'.getmypid().'.'.(function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
					$c_written = false;
					if(!@is_link($tmp)){
						$c_fp = @fopen($tmp, 'xb');
						if($c_fp){
							$c_len = strlen($payload);
							$c_off = 0;
							while($c_off < $c_len){
								$c_n = @fwrite($c_fp, substr($payload, $c_off, 8192));
								if($c_n === false || $c_n === 0) break;
								$c_off += $c_n;
							}
							$c_written = ($c_off === $c_len && @fflush($c_fp) && @fclose($c_fp));
						}
					}
					if($c_written){
						@chmod($tmp, 0600);
						if(@rename($tmp, $cache_file)) $tmp = '';
					}
					if($tmp !== '') @unlink($tmp);
				}
			}
		}

		// 面板已接管的扩展（enable 文件存在 = 开）
		$list = [];
		$panel_files = glob($this->fpmIniDir().'/enable-*.ini');
		if(is_array($panel_files)){
			foreach($panel_files as $f){
				if(preg_match('/enable-([a-z0-9_]{1,32})\.ini$/', $f, $m)){
					$list[$m[1]] = $this->fpmExtRow($m[1], 1);
				}
			}
		}

		// 镜像内可用但出厂未启用的 .so（探测成功才追加，探测失败时保守只显示已接管的）
		if(!empty($probe['ok'])){
			$loaded = array_flip($probe['loaded']);
			foreach($probe['sos'] as $name=>$path){
				if(isset($list[$name]) || isset($loaded[$name])) continue;
				$list[$name] = $this->fpmExtRow($name, 0);
			}
		}
		ksort($list);
		return $list;
	}

	private function fpmExtRow($name, $value)
	{
		$hint = isset($this->fpm_ext_hints[$name])
			? $this->fpm_ext_hints[$name]
			: $name.' 扩展（由 fpm 镜像提供）';
		$hint .= '。容器级开关，对该 PHP 版本的所有站点生效，保存后自动重启 fpm 容器';
		return [
			'name' => ucfirst($name),
			'description' => $hint,
			'file' => $name.'.so',
			'data' => 'extension='.$name.'.so',
			'value' => $value,
			'sort' => 99,
		];
	}

	private function fpmExtIniFile($name)
	{
		// $name 来源恒为服务端生成的候选键（^[a-z0-9_]{1,32}$），此处再兜底一次
		if(!preg_match('/^[a-z0-9_]{1,32}$/', $name)) return null;
		return $this->fpmIniDir().'/enable-'.$name.'.ini';
	}

	/**
	 * 应用扩展开关（写/删 enable-*.ini），返回是否发生实际变更。
	 */
	private function applyFpmExtChanges($pending_on, $pending_off)
	{
		$changed = false;
		if($pending_on || $pending_off){
			$dir = $this->fpmIniDir();
			if(!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)){
				exit('修改失败：无法创建扩展开关目录');
			}
		}
		foreach($pending_on as $name){
			$file = $this->fpmExtIniFile($name);
			if(!$file) continue;
			if(!file_exists($file)){
				// 短写会留下残缺 ini，FPM 加载时该扩展直接失效，原实现只判 false。
				/* 随机临时名 + 软链拒绝 + 独占创建 + 分块写满后原子 rename：
				 * 半截 enable-*.ini 不会留在挂载目录里被 FPM 加载。 */
				$line = "extension=".$name.".so\n";
				$line_tmp = $file.'.tmp.'.getmypid().'.'.(function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
				$line_ok = false;
				if(!@is_link($line_tmp)){
					$line_fp = @fopen($line_tmp, 'xb');
					if($line_fp){
						$line_len = strlen($line);
						$line_off = 0;
						while($line_off < $line_len){
							$line_n = @fwrite($line_fp, substr($line, $line_off, 8192));
							if($line_n === false || $line_n === 0) break;
							$line_off += $line_n;
						}
						$line_ok = ($line_off === $line_len && @fflush($line_fp) && @fclose($line_fp));
					}
				}
				if(!$line_ok || !@rename($line_tmp, $file)){
					if($line_tmp !== '') @unlink($line_tmp);
					exit('修改失败：无法完整写入 '.$file);
				}
				$changed = true;
			}
		}
		foreach($pending_off as $name){
			$file = $this->fpmExtIniFile($name);
			if(!$file) continue;
			if(file_exists($file)){
				if(!@unlink($file)){
					exit('修改失败：无法删除 '.$file);
				}
				$changed = true;
			}
		}
		if($changed){
			$container = $this->containerNameFor($this->php_name);
			$cache_file = $this->fpmExtCacheFile($container);
			if($cache_file !== '') @unlink($cache_file);
		}
		return $changed;
	}

	/**
	 * 重启前确认目标确实是 add_php.sh 生成的 PHP-FPM 容器。
	 *
	 * 只校验名字格式（phpfpm-phpXX）是「当前恰好安全」，不是「永远安全」：
	 * 将来若出现名字相近但用途不同的容器，单靠正则仍可能误重启。这里再用
	 * docker inspect 核对 compose 服务名与 infra 标签，要求二者与容器名一致，
	 * 把可操作范围收敛到 Compose 管理的 PHP-FPM 服务。
	 */
	private function isPhpFpmContainer($container)
	{
		if(!is_string($container) || !preg_match('/^phpfpm-php[0-9]{2,3}$/', $container)){
			return false;
		}

		if(!is_executable($this->docker_bin)){
			return false;
		}

		$fmt = '{{index .Config.Labels "com.nextpanel.role"}}|{{index .Config.Labels "com.docker.compose.service"}}|{{.Config.Image}}';
		$out = [];
		$code = 1;
		exec('timeout 10 '.escapeshellarg($this->docker_bin).' inspect --format '.escapeshellarg($fmt)
			.' '.escapeshellarg($container).' 2>/dev/null', $out, $code);

		if($code !== 0 || !isset($out[0])){
			return false;
		}

		$parts = explode('|', trim($out[0]));
		$role = isset($parts[0]) ? trim($parts[0]) : '';
		$service = isset($parts[1]) ? trim($parts[1]) : '';
		$image = isset($parts[2]) ? trim($parts[2]) : '';

		// 容器名必须与 compose 服务名严格对应（phpfpm-php74 ⇔ php74），
		// 且必须带 infra 标签；服务名或镜像至少一项能证明它是 PHP 运行时。
		$name_ok = (substr($container, strlen($this->fpm_container_prefix)) === $service);
		$service_ok = preg_match('/^php[0-9]{2,3}$/', $service) === 1;
		$image_ok = (stripos($image, 'php') !== false);

		return $role === 'infra' && $name_ok && ($service_ok || $image_ok);
	}

	private function restartFpmContainer($container)
	{
		if(!$this->isPhpFpmContainer($container)) return false;
		exec('timeout 30 '.escapeshellarg($this->docker_bin).' restart '.escapeshellarg($container).' 2>/dev/null', $out, $code);
		return $code === 0;
	}

	/* ───────────────────────────────── 页面与动作 ───────────────────────────────── */

	/**
	 * 当前登录站点名：仅用于拼接 per-site ini 路径，拒绝路径分隔符与 ..
	 */
	private function currentVhost()
	{
		$vhost = getRole('vhost');

		if(!is_string($vhost) || $vhost === '' || strpos($vhost, '/') !== false
			|| strpos($vhost, '\\') !== false || strpos($vhost, '..') !== false){
			exit('invalid vhost');
		}

		return $vhost;
	}

	/**
	 * 目标站点必须等于当前登录站点。
	 *
	 * 本控制器的所有写操作只认会话里的 vhost，绝不从请求参数取站点。这里仍显式
	 * 拒绝任何提交了 vhost/site 且与当前站点不一致的请求：既挡住越权访问其它
	 * 站点，也防止后续有人把「取站点」改成请求参数时悄悄引入提权。
	 */
	private function assertTargetIsSelf()
	{
		$current = $this->currentVhost();

		foreach(array('vhost', 'site') as $key){
			if(isset($_REQUEST[$key]) && is_scalar($_REQUEST[$key])
				&& strval($_REQUEST[$key]) !== '' && strval($_REQUEST[$key]) !== $current){
				exit('无权操作其他站点');
			}
		}

		if($current !== getRole('vhost')){
			exit('无权操作其他站点');
		}

		return $current;
	}

	private function parse_php_ini()
	{
		$vhost = $this->currentVhost();
		$ini_data = '';
		$ini_file = $this->ini_dir.'/php-'.$vhost.'.ini';
		if(file_exists($ini_file)){
			$data = @file_get_contents($ini_file);
			// 读失败（权限/IO）时原实现把 false 传给 getCurrentExtensions，
			// PHP 8 下会因类型不匹配告警，PHP 扩展列表整页异常。
			$ini_data = $data === false ? '' : $data;
		}
		$extlist = $this->getCurrentExtensions($ini_data);
		// fpm 运行时追加容器级动态扩展开关（本地 php74 场景 $extlist 仍为 Zend 加载器列表）
		if($this->isFpmRuntime()){
			foreach($this->getFpmExtensions() as $name=>$row){
				if(!isset($extlist[$name])) $extlist[$name] = $row;
			}
		}
		$configlist = $this->getCurrentConfigs($ini_data);
		return [$extlist, $configlist];
	}

	public function phpset()
	{
		$vhost = $this->currentVhost();

		/* NP-05 惰性迁移：存量站点 ini 可能缺失或缺少强制 open_basedir，
		 * 打开本页即补齐（幂等，仅在需要时写盘）。 */
		$ini_file = $this->ini_dir.'/php-'.$vhost.'.ini';
		$cur = file_exists($ini_file) ? (string)@file_get_contents($ini_file) : '';
		$bd = $this->openBasedirLine($vhost);
		if($bd !== ''){
			$final = $this->iniWithBasedir($vhost, $cur);
			/* 与磁盘现状逐字比较：既补齐缺失的强制项，也在开关变更后收敛；
			 * 内容一致时不写盘（幂等，不产生无谓 IO 与 mtime 抖动）。 */
			if($final !== false && $final !== $cur){
				$tmp = $ini_file.'.tmp.'.getmypid().'.'.(function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
				$ini_ok = false;
				if(!@is_link($tmp)){
					$ini_fp = @fopen($tmp, 'xb');
					if($ini_fp){
						$ini_len = strlen($final);
						$ini_off = 0;
						while($ini_off < $ini_len){
							$ini_n = @fwrite($ini_fp, substr($final, $ini_off, 8192));
							if($ini_n === false || $ini_n === 0) break;
							$ini_off += $ini_n;
						}
						$ini_ok = ($ini_off === $ini_len && @fflush($ini_fp) && @fclose($ini_fp));
					}
				}
				if($ini_ok && @rename($tmp, $ini_file)) $tmp = '';
				if($tmp !== '') @unlink($tmp);
			}
		}

		// 解析 fpm 扩展可能探测容器（最长 10s），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$versions = modcall('php', 'php_get_version');
		$version = 'PHP-'.substr($this->php_name,-2,1).'.'.substr($this->php_name,-1,1);

		list($extlist, $configlist) = $this->parse_php_ini();

		$this->_tpl->assign('versions', $versions);
		$this->_tpl->assign('version', $version);
		$this->_tpl->assign('extlist', $extlist);
		$this->_tpl->assign('configlist', $configlist);
		$this->_tpl->assign('is_fpm', $this->isFpmRuntime() ? 1 : 0);
		return $this->_tpl->fetch('phpset.html');
	}

	public function change()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$vhost = $this->assertTargetIsSelf();
		$versions = modcall('php', 'php_get_version');
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$v = ep_request_str('v');

		/* 目标版本必须是「该站点可选且已安装」的版本：
		 *  - 严格限制为 php<数字>，避免异常值流入容器名 / ini 目录拼接；
		 *  - 必须存在于 php_get_version()（本机已安装版本）中，不能提交任意字符串。 */
		if($v === '' || !preg_match('/^php[0-9]{2,3}$/', $v)
			|| !is_array($versions) || !array_key_exists($v, $versions)){
			exit('参数错误');
		}

		// 先切换版本再清理旧 ini：原实现先 @unlink 且不看结果，updateInfo 失败时
		// 站点配置已经丢了；unlink 失败（目录只读 / 文件被占用）时旧版本的
		// disable_functions、open_basedir 等会静默套用到新版本，而界面仍提示成功。
		// 远程 fpm 容器版本的 handler 前缀是 server:（与 modules/php/php.php 同款推导），
		// 写死 cmd: 会把站点指到不存在的本地 CGI。
		$prefix = modcall('php', 'php_get_handler_prefix', array($v));
		if($prefix !== 'server:' && $prefix !== 'cmd:') $prefix = 'cmd:';
		$arr['value'] = '1,' . $prefix . $v . ',*';

		if (!apicall('vhost', 'updateInfo', array($vhost, '1,php', $arr, 3))) {
			exit('修改失败');
		}

		if (!apicall('vhostinfo', 'set2', array($vhost, 'moduleversion', 101, $v))) {
			exit('修改失败');
		}

		$ini_file = $this->ini_dir.'/php-'.$vhost.'.ini';
		if (file_exists($ini_file) && !@unlink($ini_file)) {
			exit('PHP 版本已切换，但站点旧版 PHP 配置删除失败，请手动删除 ' . $ini_file);
		}

		/* NP-05：切换版本清空旧配置后，重建仅含强制 open_basedir 的默认 ini，
		 * 避免隔离随配置一起被清除。doc_root 异常时跳过（保持原行为）。 */
		$final = $this->iniWithBasedir($vhost, '');
		if($final !== false){
			$tmp = $ini_file.'.tmp.'.getmypid().'.'.(function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
			$ini_ok = false;
			if(!@is_link($tmp)){
				$ini_fp = @fopen($tmp, 'xb');
				if($ini_fp){
					$ini_len = strlen($final);
					$ini_off = 0;
					while($ini_off < $ini_len){
						$ini_n = @fwrite($ini_fp, substr($final, $ini_off, 8192));
						if($ini_n === false || $ini_n === 0) break;
						$ini_off += $ini_n;
					}
					$ini_ok = ($ini_off === $ini_len && @fflush($ini_fp) && @fclose($ini_fp));
				}
			}
			if($ini_ok && @rename($tmp, $ini_file)) $tmp = '';
			if($tmp !== '') @unlink($tmp);
		}

		exit('修改成功');
	}

	public function edit()
	{
		$this->require_post();
		$vhost = $this->assertTargetIsSelf();
		// 解析扩展可能探测 fpm 容器、保存扩展后还会重启容器（最长 30s），只读会话：先释放会话锁。
		ep_session_release_lock();

		/* 当前站点的 PHP 版本必须来自本机已安装列表：
		 * moduleversion 可能是历史遗留值（版本已被卸载），继续按它去写 phpXX
		 * 目录或重启 phpfpm-phpXX 会对不存在的运行时做操作。 */
		$versions = modcall('php', 'php_get_version');
		if(!is_array($versions) || !isset($versions[$this->php_name])){
			exit('当前站点的 PHP 版本未安装或无效，请先切换版本');
		}

		$ext = isset($_POST['ext']) ? $_POST['ext'] : array();
		$config = isset($_POST['config']) ? $_POST['config'] : array();
		if(($ext && !is_array($ext)) || !is_array($config)) exit('参数不能为空');
		$ini_file = $this->ini_dir.'/php-'.$vhost.'.ini';

		list($extlist, $configlist) = $this->parse_php_ini();
		$is_fpm = $this->isFpmRuntime();

		$pending_on = [];
		$pending_off = [];
		if($ext && !$is_fpm){
			uksort($ext, function($a, $b) use($extlist){
				$sa = isset($extlist[$a]['sort']) ? $extlist[$a]['sort'] : 0;
				$sb = isset($extlist[$b]['sort']) ? $extlist[$b]['sort'] : 0;
				if($sa > $sb) return 1;
				elseif($sa < $sb) return -1;
				else return 0;
			});
		}

		$save = false;
		$ini_data = '';
		if($ext){
			if($is_fpm){
				// fpm：开关 = 挂载目录内 enable-<ext>.ini 的写/删，容器级
				foreach($ext as $name=>$value){
					if(!array_key_exists($name, $extlist)) continue;
					// ext[name][] 这类嵌套数组不是有效开关，跳过而不是当成「开」
					if(!is_scalar($value)) continue;
					$value = intval($value);
					if($value == 1){
						$pending_on[] = $name;
					}else{
						$pending_off[] = $name;
					}
				}
			}else{
				if(!empty($ext['swooleloader2']) && !empty($ext['swooleloader3'])) exit('Swoole Loader组件只能开启一个版本');
				if((!empty($ext['swooleloader2']) || !empty($ext['swooleloader3'])) && !empty($ext['ioncube'])) exit('Swoole Loader与ionCube组件冲突');
				foreach($ext as $name=>$value){
					if(!array_key_exists($name, $extlist)) continue;
					// ext[name][] 这类嵌套数组不是有效开关，跳过而不是当成「开」
					if(!is_scalar($value)) continue;
					$current = $extlist[$name];
					$value = intval($value);
					if($value == 1){
						$ini_data .= $current['data']."\n";
						$save = true;
					}
				}
			}
		}
		/* NP-06：fpm 容器扩展开关为容器级（同 PHP 版本全部站点共享），普通站点
		 * 用户变更会跨租户影响其他站点（关掉他人依赖的扩展 = DoS）。仅管理员
		 * 可变更；无实际差异的提交（仅保存 per-site 参数）不受影响。
		 * 拦截点必须在 per-site ini 落盘之前，避免出现"参数已存、扩展被拒"的半提交。 */
		if($is_fpm && !getRole('admin') && $this->fpmExtChangeRequested($pending_on, $pending_off)){
			exit('PHP 容器扩展开关影响同版本全部站点，仅管理员可变更。请恢复扩展选择后重试（其他 PHP 参数本次未保存）。');
		}

		$ini_data .= "[PHP]\n";
		foreach($config as $name=>$value){
			if(!array_key_exists($name, $configlist)) continue;
			// config[name][] 这类嵌套数组不是有效数值，跳过避免被 intval 当成 1
			if(!is_scalar($value)) continue;
			$current = $configlist[$name];
			$value = intval($value);
			if($value != $current['dvalue']){
				if(!getRole('admin')){
					if($current['minlimit'] && $value<$current['minlimit']) exit($name.' 不能小于 '.$current['minlimit']);
					if($current['maxlimit'] && $value>$current['maxlimit']) exit($name.' 不能大于 '.$current['maxlimit']);
				}
				if($current['type'] == 'switch'){
					$ini_data .= $name.' = '.($value==1?'On':'Off')."\n";
				}elseif($current['type'] == 'number'){
					$ini_data .= $name.' = '.$value."\n";
				}elseif($current['type'] == 'number-M'){
					$ini_data .= $name.' = '.$value.'M'."\n";
				}
				$save = true;
			}
		}

		if($save){
			// 临时文件 + rename 原子替换：避免写入中断留下半截 ini 导致该站点 PHP 启动失败。
			$tmp = $ini_file.'.tmp.'.getmypid().'.'.(function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
			/* NP-05：写入前剥离旧 open_basedir 并追加面板强制行（doc_root:/tmp）。
			 * doc_root 异常时 iniWithBasedir 返回 false，退化为原数据不强制。 */
			$final = $this->iniWithBasedir($vhost, $ini_data);
			if($final !== false) $ini_data = $final;

			$ini_ok = false;
			if(!@is_link($tmp)){
				$ini_fp = @fopen($tmp, 'xb');
				if($ini_fp){
					$ini_len = strlen($ini_data);
					$ini_off = 0;
					while($ini_off < $ini_len){
						$ini_n = @fwrite($ini_fp, substr($ini_data, $ini_off, 8192));
						if($ini_n === false || $ini_n === 0) break;
						$ini_off += $ini_n;
					}
					$ini_ok = ($ini_off === $ini_len && @fflush($ini_fp) && @fclose($ini_fp));
				}
			}
			if(!$ini_ok || !@rename($tmp, $ini_file)){
				@unlink($tmp);
				exit('保存失败，请重试');
			}
		}else{
			/* NP-05：无自定义项时不再简单删除 ini（会把强制 open_basedir 一并删除），
			 * 改为写入仅含强制 open_basedir 的默认 ini；doc_root 异常才退化为删除。 */
			$final = $this->iniWithBasedir($vhost, '');
			if($final !== false){
				$tmp = $ini_file.'.tmp.'.getmypid().'.'.(function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
				$ini_ok = false;
				if(!@is_link($tmp)){
					$ini_fp = @fopen($tmp, 'xb');
					if($ini_fp){
						$ini_len = strlen($final);
						$ini_off = 0;
						while($ini_off < $ini_len){
							$ini_n = @fwrite($ini_fp, substr($final, $ini_off, 8192));
							if($ini_n === false || $ini_n === 0) break;
							$ini_off += $ini_n;
						}
						$ini_ok = ($ini_off === $ini_len && @fflush($ini_fp) && @fclose($ini_fp));
					}
				}
				if(!$ini_ok || !@rename($tmp, $ini_file)){
					@unlink($tmp);
					exit('保存失败，请重试');
				}
			}elseif(file_exists($ini_file) && !@unlink($ini_file)){
				// 没有需要保存的项时必须确保旧 ini 被移除，否则用户以为恢复默认，
				// 实际仍沿用上一次的自定义参数。
				exit('保存失败：无法删除旧的 '.$ini_file);
			}
		}

		// fpm 扩展开关落盘 + 容器重启（挂载文件删除在容器重启后即不再被扫描加载）
		$ext_changed = $is_fpm ? $this->applyFpmExtChanges($pending_on, $pending_off) : false;
		$container = $is_fpm ? $this->containerNameFor($this->php_name) : null;
		if($ext_changed){
			$restart_ok = $this->restartFpmContainer($container);
			if(function_exists('audit')){
				audit('docker', 'restart', $container, $restart_ok ? 'success' : 'error',
					array('reason' => 'php extension switch', 'vhost' => $vhost));
				audit('vhost', 'phpext', $vhost, $restart_ok ? 'success' : 'error',
					array('php' => $this->php_name, 'on' => $pending_on, 'off' => $pending_off));
			}
			if(!$restart_ok){
				exit('扩展开关已保存，但重启 PHP 容器 '.$container.' 失败，请手动重启该容器后生效');
			}
		}

		if($is_fpm){
			// fpm 站点无 per-vhost 本地 CGI 进程，开关生效依赖上面的容器重启；
			// rebootProcess 对 server: 版本结果无意义，不作为失败依据
			@apicall('vhost', 'rebootProcess', array($vhost));
			exit('修改成功');
		}

		$result = apicall('vhost', 'rebootProcess', array($vhost));
		if ($result) {
			exit('修改成功');
		}
		exit('修改失败');
	}

	public function reset()
	{
		$this->require_post();
		$vhost = $this->assertTargetIsSelf();
		// 重置可能删除容器扩展开关并重启 fpm 容器/站点进程（最长 30s），只读会话：先释放会话锁。
		ep_session_release_lock();
		$ini_file = $this->ini_dir.'/php-'.$vhost.'.ini';

		// 删除失败会让站点继续沿用旧的自定义参数，不能仍提示「重置成功」。
		if(file_exists($ini_file) && !@unlink($ini_file)){
			exit('重置失败：无法删除 '.$ini_file);
		}

		/* NP-05：per-site ini 删除后重建仅含强制 open_basedir 的默认文件。 */
		$final = $this->iniWithBasedir($vhost, '');
		if($final !== false){
			$tmp = $ini_file.'.tmp.'.getmypid().'.'.(function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));
			$ini_ok = false;
			if(!@is_link($tmp)){
				$ini_fp = @fopen($tmp, 'xb');
				if($ini_fp){
					$ini_len = strlen($final);
					$ini_off = 0;
					while($ini_off < $ini_len){
						$ini_n = @fwrite($ini_fp, substr($final, $ini_off, 8192));
						if($ini_n === false || $ini_n === 0) break;
						$ini_off += $ini_n;
					}
					$ini_ok = ($ini_off === $ini_len && @fflush($ini_fp) && @fclose($ini_fp));
				}
			}
			if($ini_ok && @rename($tmp, $ini_file)) $tmp = '';
			if($tmp !== '') @unlink($tmp);
		}

		// fpm 运行时同步重置：删除当前 PHP 版本开关目录内的全部 enable-*.ini。
		// 目录本身按版本划分（与 add_php.sh 挂载的 <phpXX>/ 子目录一致），
		// 因此不会误清其它 PHP 版本的开关；影响同版本其它站点，UI 已提示。
		if($this->isFpmRuntime()){
			$files = glob($this->fpmIniDir().'/enable-*.ini');
			/* NP-06：清空容器级扩展开关影响同版本全部站点，仅管理员可执行；
			 * 目录本就无开关文件时无实际影响，普通用户可继续 per-site 重置。 */
			if(!getRole('admin') && is_array($files) && count($files) > 0){
				exit('重置容器级 PHP 扩展开关影响同版本全部站点，仅管理员可操作。站点参数已重置，扩展开关保持原状。');
			}
			$deleted = false;
			$failed = array();
			if(is_array($files)){
				foreach($files as $f){
					if(@unlink($f)) $deleted = true;
					else $failed[] = basename($f);
				}
			}
			// 部分开关文件删不掉时，对应扩展仍会加载，与界面显示不一致。
			if(!empty($failed)){
				exit('重置失败：无法删除 '.implode(', ', $failed));
			}
			if($deleted){
				$container = $this->containerNameFor($this->php_name);
				$cache_file = $this->fpmExtCacheFile($container);
				if($cache_file !== '') @unlink($cache_file);
				$ok = $this->restartFpmContainer($container);
				if(function_exists('audit')){
					audit('docker', 'restart', $container, $ok ? 'success' : 'error',
						array('reason' => 'php extension reset', 'vhost' => $vhost));
					audit('vhost', 'phpextreset', $vhost, $ok ? 'success' : 'error',
						array('php' => $this->php_name, 'files' => $files));
				}
				if(!$ok){
					exit('扩展开关文件已删除，但重启 PHP 容器 '.$container.' 失败，请手动重启后生效');
				}
			}
		}

		$result = apicall('vhost', 'rebootProcess', array($vhost));
		if ($result || $this->isFpmRuntime()) {
			exit('重置成功');
		}
		exit('重置失败');
	}

}

?>
