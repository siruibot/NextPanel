<?php
define('EASYPANEL_SHELL_WHM', 'easypanel_shell');
class ProcessApi extends API
{
	/**
	 * 通过whmshell以daemon的方式异步执行。
	 * 支持合并执行模式，合并执行模式特点:
	 * 1.后台最多执行一个php进程。
	 * 2.参数由stdin传入。
	 * 3.多个执行请求将会合并stdin数据，只执行一个调用。
	 * @param shell_call shell调用名字,最后对应到shell.api.php的函数名
	 * @param array $args(arg1,arg2,arg3,arg4)
	 * @param $stdin 输入数据，此参数设置了，将以合并执行模式。
	 * @param $worker 保留,工作队列，格式(队列名称:最大工作者)
	 */
	public function daemon($shell_call, ?array $args = null, $stdin = null, $worker = null)
	{
		// whm 配置文件写不出来时继续执行只会在 fwrite(false) 上触发 TypeError，
		// 把一次可恢复的配置问题变成 500；此处改为显式失败。
		if (!$this->check_whm_file()) {
			trigger_error('cann\'t write easypanel_shell.whm');
			return false;
		}

		$whm = apicall('nodes', 'makeWhm');

		if (!$whm) {
			trigger_error('cann\'t makeWhm');
			return false;
		}

		if (!$shell_call) {
			trigger_error('shell_call is not set');
			return false;
		}

		/* T05-H6：shell_call 白名单。daemon() 经 framework/shell.php 派发到
		 * shell.api.php 的同名函数，必须限制在已知函数集合内，拒绝任意调用。 */
		static $shell_whitelist = array(
			'cdn_sync', 'changeEtcPermissions', 'check_db_run', 'check_db_used',
			'list_cdn_vh', 'sync_expire', 'check_flow', 'sync_flow',
			'sync_host_flow', 'sync_localhost_flow', 'sync_all_vhost',
			'restore', 'backup', 'cron_add', 'whmshell', 'query', 'terminate'
		);
		if (!in_array($shell_call, $shell_whitelist, true)) {
			trigger_error('shell_call not allowed: ' . $shell_call);
			return false;
		}

		$call = 'daemon';

		if ($stdin) {
			$call = 'merge';
		}

		$whmCall = new WhmCall(EASYPANEL_SHELL_WHM . '.whm', $call);
		$whmCall->addParam('shell_call', $shell_call);

		if ($stdin) {
			$whmCall->addParam('-', $stdin);
		}

		if (is_array($args)) {
			/* 安全：easypanel_shell.whm 模板把 ${arg1}..${arg5} 原样替换进
			 * <command>，由节点 shell 解析；旧实现原样传入，调用方（如 cacheclean
			 * 的清理 URL、站点名）含 ;、$()、反引号等即可在 system 权限下注入命令。
			 * 这里只接受 arg1..arg5 并统一 escapeshellarg：shell 解析后 shell.php
			 * 仍收到未加引号的原值，功能不变。 */
			static $arg_keys = array('arg1', 'arg2', 'arg3', 'arg4', 'arg5');

			foreach ($args as $k => $v) {
				if (!is_string($k) || !in_array($k, $arg_keys, true)) {
					continue;
				}

				$whmCall->addParam($k, escapeshellarg(is_scalar($v) ? strval($v) : ''));
			}
		}

		return $whm->call($whmCall);
	}

	/**
	 * 得到easypanel的shell命令
	 * @return string
	 */
	public function get_easypanel_shell()
	{
		/* 兼容仅含 php8 的基座：php74 不存在时回退到 php，ini 模板也仅在
		 * 实际存在时追加，避免 -c 指向不存在的文件导致解释器启动失败。 */
		$cmd = escapeshellarg(ep_php_cli_binary());
		$ini = ep_php_cli_ini();

		if ($ini !== '') {
			$cmd .= ' -c ' . escapeshellarg($ini);
		}

		$cmd .= ' -f ';
		$cmd .= escapeshellarg(dirname(dirname(dirname(__FILE__))) . '/framework/shell.php');
		return $cmd;
	}

	private function check_whm_file()
	{
		$whm_file_name = $GLOBALS['safe_dir'] . '../webadmin/' . EASYPANEL_SHELL_WHM . '.whm';

		if (!file_exists($whm_file_name)) {
			$cmd = $this->get_easypanel_shell();
			$str = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\r\n";
			$str .= "<whm version=\"1.0\">\r\n";
			$str .= "<extend type='shell' name='daemon' async='1' merge='0'>\r\n";
			$str .= "<commands runas='system'>\r\n";
			$str .= '<command>' . $cmd . ' ${shell_call} ${arg1} ${arg2} ${arg3} ${arg4} ${arg5}';
			$str .= "</command>\r\n</commands>\r\n</extend>\r\n";
			$str .= "<extend type='shell' name='merge' async='1' merge='1'>\r\n";
			$str .= "<commands runas='system'>\r\n";
			$str .= '<command>' . $cmd . ' ${shell_call} ${arg1} ${arg2} ${arg3} ${arg4} ${arg5}';
			$str .= "</command>\r\n</commands>\r\n</extend>\r\n";
			$str .= "<call name='daemon' extend='daemon'></call>\r\n";
			$str .= "<call name='merge' extend='merge'></call>\r\n";
			$str .= '</whm>';

			/* 高并发：首次后台调用可能多个请求同时发现文件不存在；旧实现直接
			 * fopen('wb') 并发截断写同一路径，读到半截 XML 的请求会解析失败。
			 * 有 ep_write_file_atomic() 时走「随机临时名 + 完整写入 + rename」；
			 * 并发场景下即使本进程失败，只要文件已被对端写好就按成功返回。 */
			if (function_exists('ep_write_file_atomic')) {
				if (!ep_write_file_atomic($whm_file_name, $str, 0644) && !file_exists($whm_file_name)) {
					return false;
				}

				return file_exists($whm_file_name);
			}

			$fp = @fopen($whm_file_name, 'wb');

			if (!$fp) {
				return false;
			}

			// 短写会留下无法解析的 whm 配置，之后每次后台调用都失败；
			// 校验长度并回读文件存在性，失败时删掉残片以便下次重建。
			// 分块写满：大配置一次 fwrite 可能只写入一部分（磁盘满/大页）。
			$slen = strlen($str);
			$soff = 0;

			while ($soff < $slen) {
				$n = @fwrite($fp, substr($str, $soff, 8192));

				if ($n === false || $n === 0) {
					break;
				}

				$soff += $n;
			}

			$ok = ($soff === $slen) && @fflush($fp);

			if (!@fclose($fp) || !$ok || !file_exists($whm_file_name)) {
				@unlink($whm_file_name);
				return false;
			}
		}

		return true;
	}
}

?>