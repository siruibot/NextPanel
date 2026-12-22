<?php
class CronAPI extends API
{
	public function add($vhost, $params)
	{
		$max_cron = 0 - 1;
		$user = null;

		if (!is_array($params)) {
			return false;
		}

		if ($vhost) {
			$user = daocall('vhost', 'getVhost', array($vhost));

			if (!is_array($user) || !$user) {
				trigger_error('cannot get vhost');
				return false;
			}

			// 脏站点行缺 cron 字段/为数组时按不支持计划任务处理（与旧 null==0 语义一致且不告警）
			$max_cron = (isset($user['cron']) && is_scalar($user['cron'])) ? intval($user['cron']) : 0;
		}

		if ($max_cron == 0) {
			trigger_error('vhost not support cron');
			return false;
		}

		if (isset($params['t'])) {
			if (!is_scalar($params['t'])) {
				trigger_error('time format is error(like crontab)');
				return false;
			}

			$t = preg_split('/\\s+/', trim(strval($params['t'])));

			if (count($t) != 5) {
				trigger_error('time format is error(like crontab)');
				return false;
			}

			$params['min'] = $t[0];
			$params['hour'] = $t[1];
			$params['day'] = $t[2];
			$params['month'] = $t[3];
			$params['mday'] = $t[4];
		}

		if (!isset($params['min']) || !isset($params['hour']) || !isset($params['day']) || !isset($params['month']) || !isset($params['mday'])) {
			trigger_error('min hour day month mday is missing');
			return false;
		}

		// 每一段都必须能安全地写进 time='...' 这个 XML 属性。
		// 不加校验时，站点用户提交 min="*' runas='system" 即可闭合属性，
		// 向 kangle 的 cron XML 注入 runas='system'（以 root 执行），
		// 从普通站点用户越权到系统命令执行。
		foreach (array('min', 'hour', 'day', 'month', 'mday') as $field) {
			if (!$this->validCronField($params[$field])) {
				trigger_error('time format is error(like crontab)');
				return false;
			}

			$params[$field] = trim(strval($params[$field]));
		}

		if (!isset($params['cmd']) || !is_scalar($params['cmd'])) {
			trigger_error('cron command is missing');
			return false;
		}

		// cmd 是 cron 模板里的「网址」，sync() 会把它拼进 kangle cron XML 的
		// <command>$wget <cmd></command>，由 kangle 以节点服务账号拉取并把响应
		// 追加到站点 doc_root/logs/cron.log。此前只校验 is_scalar，没有协议与
		// 目标主机校验：租户填 file:///etc/shadow 即可读节点任意文件，填
		// http://169.254.169.254/ 或 http://127.0.0.1:3312/ 即可 SSRF 云元数据
		// / 面板 / 内部服务，响应落回自己可读的 cron.log。这里复用与
		// shell.ctl.php 同一公网 http(s) 白名单（urlguard），只允许发起公网请求。
		$params['cmd'] = trim(strval($params['cmd']));

		if (!ep_is_public_http_url($params['cmd'])) {
			trigger_error('cron command must be a public http(s) url');
			return false;
		}

		if (daocall('cron', 'add', array($vhost, $params, $max_cron))) {
			return $this->sync($user);
		}

		return false;
	}

	/**
	 * 校验单个 crontab 字段（分/时/日/月/周）
	 *
	 * 只放行 crontab 语法会用到的字符：数字、* , - / ? 与英文月/周缩写。
	 * 单引号、空格、尖括号等一律拒绝，避免闭合 XML 属性或注入新节点。
	 *
	 * @param mixed $v
	 * @return bool
	 */
	private function validCronField($v)
	{
		if (!is_scalar($v)) {
			return false;
		}

		$v = trim(strval($v));

		if ($v === '' || strlen($v) > 32) {
			return false;
		}

		return (bool) preg_match('/^[0-9A-Za-z*,\/?\-]+$/', $v);
	}

	public function del($vhost, $id)
	{
		if (daocall('cron', 'del', array($vhost, $id))) {
			return $this->sync($vhost);
		}

		return false;
	}

	public function delAll($vhost)
	{
		// 先校验站点名再删库：非法名若先执行 DELETE 再在定位文件时失败，
		// 会留下「库已清空、XML 未删」的半完成状态。
		$file = $this->getFilename($vhost);

		if ($file === '') {
			setLastError('站点名非法，无法定位计划任务文件');
			return false;
		}

		// 数据库删行失败（连接异常/只读）时仍删除 cron XML 会造成「XML 已删
		// 但库里残留」，重建站点后旧任务复活或配额继续占用；先校验结果。
		if (daocall('cron', 'delAll', array($vhost)) === false) {
			setLastError('数据库删除站点计划任务失败');
			return false;
		}

		return $this->unlinkCronFile($vhost);
	}

	/**
	 * 删除站点 cron XML 并回读：只读挂载 / 权限异常时 unlink 会静默失败，
	 * 残留文件会让「已删除」的计划任务继续被 kangle 执行。
	 */
	private function unlinkCronFile($vhost)
	{
		$file = $this->getFilename($vhost);

		if ($file === '') {
			setLastError('站点名非法，无法定位计划任务文件');
			return false;
		}

		if (is_file($file)) {
			@unlink($file);

			if (is_file($file)) {
				setLastError('无法删除计划任务文件 ' . $file);
				return false;
			}
		}

		return true;
	}

	/**
	 * 同步计划任务
	 * @param  $vhost 可以为数组，也可以为网站名
	 * @return boolean
	 */
	public function sync($vhost)
	{
		if (is_array($vhost)) {
			$user = $vhost;
			$vhost = (isset($user['name']) && is_scalar($user['name'])) ? strval($user['name']) : '';

			if ($vhost === '') {
				setLastError('站点名非法，无法同步计划任务');
				return false;
			}
		}
		else {
			$user = daocall('vhost', 'getVhost', array($vhost));

			if (!$user) {
				return $this->unlinkCronFile($vhost);
			}

			if (!is_array($user)) {
				setLastError('站点信息异常，无法同步计划任务');
				return false;
			}
		}

		$file = $this->getFilename($vhost);

		if ($file === '') {
			setLastError('站点名非法，无法写入计划任务文件');
			return false;
		}

		$crons = daocall('cron', 'get', array($vhost));

		// 查询失败返回 false，必须与「确实没有任务」区分：否则数据库短暂异常
		// 就会把磁盘上的 cron XML 删掉，导致该站点所有计划任务停摆。
		if ($crons === false) {
			setLastError('读取计划任务失败（数据库异常）');
			return false;
		}

		if (!$crons) {
			return $this->unlinkCronFile($vhost);
		}

		$str = "<config>\r\n";
		/* cron 是延迟执行：不能把建站/保存时的 IP 永久写死，也不能让 wget 每次
		 * 自行重解析。safe_cron.php 在每次触发时重新做公网校验，并用同一次解析
		 * 结果驱动 curl --resolve，兼顾正常 DNS 变更与重绑定防护。 */
		$kangle_home = dirname($GLOBALS['safe_dir']);
		$safe_fetch = $kangle_home . '/nodewww/webftp/framework/safe_cron.php';
		$php = ep_php_cli_binary();
		$fetch_cmd = escapeshellarg($php) . ' ' . escapeshellarg($safe_fetch);

		// 属性值统一做 XML 转义：$vhost / doc_root 来自数据库，历史脏数据
		// 仍可能带引号；转义后即便被篡改也只会成为字面量，无法闭合属性。
		$runas = apicall('utils', 'xmlencode', array(strval($vhost)));
		$user_doc_root = (isset($user['doc_root']) && is_scalar($user['doc_root'])) ? strval($user['doc_root']) : '';
		$stdout = apicall('utils', 'xmlencode', array($user_doc_root . '/logs/cron.log'));

		foreach ($crons as $cron) {
			if (!is_array($cron)) {
				continue;
			}

			$cmd_type = (isset($cron['cmd_type']) && is_scalar($cron['cmd_type'])) ? intval($cron['cmd_type']) : -1;

			switch ($cmd_type) {
			case 0:
				// 老数据可能是在校验上线前写入的，渲染时再兜一层：
				// 任一时间字段非法就跳过该行，绝不把可疑内容写进 kangle XML。
				$ok = true;

				foreach (array('min', 'hour', 'day', 'month', 'mday') as $field) {
					if (!isset($cron[$field]) || !$this->validCronField($cron[$field])) {
						$ok = false;
						break;
					}
				}

				// 渲染时再兜一层 cmd 安全：修复上线前入库的 file:// / 内网地址
				// 等脏数据，绝不能继续写进 kangle XML 被执行；合法公网 URL 保留。
				if (!$ok || !isset($cron['cmd']) || !is_scalar($cron['cmd'])
					|| !ep_is_public_http_url(trim(strval($cron['cmd'])))) {
					$cron_id = (isset($cron['id']) && is_scalar($cron['id'])) ? intval($cron['id']) : 0;
					trigger_error('skip invalid cron row id=' . $cron_id);
					break;
				}

				$str .= '	<cron time=\'';
				$str .= trim(strval($cron['min'])) . ' ';
				$str .= trim(strval($cron['hour'])) . ' ';
				$str .= trim(strval($cron['day'])) . ' ';
				$str .= trim(strval($cron['month'])) . ' ';
				$str .= trim(strval($cron['mday']));
				$str .= '\' stdout=\'+';
				$str .= $stdout;
				$str .= '\' runas=\'' . $runas . "'>\r\n";
				$str .= '		<command stderr_as_out=\'1\'>' . apicall('utils', 'xmlencode', array($fetch_cmd . ' ' . escapeshellarg($cron['cmd']))) . "</command>\r\n";
				$str .= "\t</cron>\r\n";
			default:
			}
		}

		$str .= "</config>\r\n<!--cron_file_is_ok-->";
		/* 临时名带随机后缀并独占创建：cron.d 目录对站点用户可写，可预测的
		 * pid 命名可被预置同名软链，诱导 kangle（root）把内容写穿到任意路径；
		 * 写失败保留旧文件，避免该站点全部计划任务停摆。 */
		$tmpfile = $file . '.tmp.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));

		if (is_link($tmpfile)) {
			setLastError('计划任务临时文件是符号链接 ' . $tmpfile);
			return false;
		}

		$fp = @fopen($tmpfile, 'xb');

		if ($fp === false) {
			@mkdir($GLOBALS['safe_dir'] . 'cron.d');
			$fp = @fopen($tmpfile, 'xb');
		}

		if ($fp === false) {
			// 写不进去时任务不会生效；原实现仍返回 true，面板显示保存成功。
			setLastError('无法写入计划任务文件 ' . $file);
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

		// 短写（磁盘满）时 fwrite 返回字节数而非 false，必须比对长度。
		if (!$ok || $written !== $len || !$flushed || !$closed || !@rename($tmpfile, $file)) {
			@unlink($tmpfile);
			setLastError('计划任务文件写入不完整 ' . $file);
			return false;
		}

		return true;
	}

	/**
	 * 安装系统计划任务
	 */
	public function install_system_cron()
	{
		$cron = array('circle' => 'min', 'step' => 5, 'type' => 'php', 'cmd' => SYS_ROOT . '/shell.php sync_flow');
		return $this->system_add('ep_sync_flow', null, $cron);
	}

	/**
	 * 增加 系统计划任务
	 * @param string $name 计划任务名称
	 * @param array $vh 运行身份(null为系统身份)
	 * @param array $commands 命令 array('type'=>'php|cmd',command=>'command',circle=>'min|hour|day|week',step=>'step','start_time'=>'start_time')
	 */
	public function system_add($name, $vh, $cron)
	{
		/* name 会拼进 /etc/cron.d/<name> 与 Windows schtasks /TN 参数：只允许
		 * 字母数字开头与 ._-，防止 ../ 路径穿越写任意 root 文件或命令注入；
		 * circle/step/cmd/type 必须是标量且 circle 走白名单枚举。 */
		if (!$this->validSystemCronName($name)
			|| !is_array($cron)
			|| !isset($cron['circle'], $cron['step'], $cron['cmd'], $cron['type'])
			|| !is_scalar($cron['circle']) || !is_scalar($cron['step'])
			|| !is_scalar($cron['cmd']) || !is_scalar($cron['type'])
			|| !in_array(strval($cron['circle']), array('min', 'hour', 'day', 'week'), true)) {
			setLastError('系统计划任务参数非法');
			return false;
		}

		if ($vh !== null && (!is_array($vh) || !isset($vh['uid'], $vh['gid'])
			|| !is_numeric($vh['uid']) || !is_numeric($vh['gid']))) {
			setLastError('系统计划任务运行身份非法');
			return false;
		}

		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			return $this->winadd($name, $vh, $cron);
		}

		return $this->unixadd($name, $vh, $cron);
	}

	/**
	 * 删除系统计划任务
	 * @param string $name 计划任务名称
	 */
	public function system_del($name)
	{
		if (!$this->validSystemCronName($name)) {
			setLastError('系统计划任务名称非法');
			return false;
		}

		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			return $this->windel($name);
		}

		return $this->unixdel($name);
	}

	/**
	 * 系统计划任务名白名单：文件名 / schtasks 任务名共用，拒绝 / \ .. 与空格。
	 */
	private function validSystemCronName($name)
	{
		return is_string($name) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D', $name) === 1;
	}

	private function getFilename($vhost)
	{
		/* vhost 会直接拼进 cron.d 文件名：站点名异常（数组/空/含 ../ 等）
		 * 时拒绝落盘，防止写出 cron.d 目录或覆盖其它任务文件。 */
		$vhost = is_scalar($vhost) ? strval($vhost) : '';

		if ($vhost === '' || !preg_match('/^[A-Za-z0-9_.-]+$/D', $vhost)) {
			return '';
		}

		return $GLOBALS['safe_dir'] . 'cron.d/cron_' . $vhost . '.xml';
	}

	private function winadd($name, $vh, $cron)
	{
		$map_circle = array('min' => 'MINUTE', 'hour' => 'HOURLY', 'day' => 'DAILY', 'week' => 'WEEKLY');
		$cmd = 'schtasks /create /RU ';

		$step = intval($cron['step']);

		if ($step <= 0) {
			setLastError('系统计划任务间隔非法');
			return false;
		}

		if (!$vh) {
			$cmd .= 'SYSTEM';
		}
		else {
			$cmd .= intval($vh['uid']) . ' /RP ' . intval($vh['gid']);
		}

		$cmd .= ' /TN ' . $name;
		$cmd .= ' /SC ' . $map_circle[$cron['circle']];
		$cmd .= ' /MO ' . $step;
		$cmd .= ' /TR "';

		if ($cron['type'] == 'php') {
			$cmd .= '\\"' . $GLOBALS['safe_dir'] . '../bin/phpcron.bat\\"';
		}

		$cmd .= '"';
		exec($cmd, $out, $status);
		if ($status != 0 && $status != 0 - 1) {
			$GLOBALS['cmd_run_error'] = 'cmd=' . $cmd . ' exec status=' . $status;
			return false;
		}

		return true;
	}

	private function unixadd($name, $vh, $cron)
	{
		/* T05-M4：cron 行文注入防护。$step 必须为纯数字；$cmd 禁止换行，
		 * 否则攻击者可写入额外 cron 行以 root 执行任意命令。 */
		$step = preg_replace('/[^0-9]/', '', strval($cron['step']));
		$cmd = strval($cron['cmd']);

		/* cron 行文注入防护：step 归一并限制分钟字段 1-59；cmd 不允许控制字符
		 * （换行/制表等）与 %（cron 会把未转义 % 当换行并截断后续命令）。 */
		if ($step === '' || intval($step) < 1 || intval($step) > 59
			|| $cmd === '' || preg_match('/[\x00-\x1F\x7F%]/', $cmd)) {
			setLastError('系统计划任务时间或命令非法');
			return false;
		}

		$cron['step'] = strval(intval($step));
		$cron['cmd'] = $cmd;

		$cron_dir = '/etc/cron.d/';

		if (!file_exists($cron_dir)) {
			mkdir($cron_dir);
		}

		$cronfile = $cron_dir . $name;
		/* 先写同目录临时文件再 rename：直接 'wt' 截断后若短写，/etc/cron.d
		 * 会留下半截文件，cron 仍可能按残缺行执行或漏执行。临时名带随机
		 * 后缀并拒绝预置软链，避免 /etc 下被写穿到任意路径。 */
		$tmpfile = $cronfile . '.tmp.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));

		if (is_link($tmpfile)) {
			setLastError('系统计划任务临时文件是符号链接 ' . $tmpfile);
			return false;
		}

		$fp = @fopen($tmpfile, 'xb');

		if ($fp === false) {
			setLastError('无法写入系统计划任务 ' . $cronfile);
			return false;
		}

		$msg = "SHELL=/bin/bash\n";
		$msg .= "PATH=/sbin:/bin:/usr/sbin:/usr/bin\n";
		$msg .= "HOME=/\n";
		$php_cmd = escapeshellarg(ep_php_cli_binary());
		$ini = ep_php_cli_ini();

		if ($ini !== '') {
			$php_cmd .= ' -c ' . escapeshellarg($ini);
		}

		$msg .= '*/' . $cron['step'] . ' * * * * root ' . $php_cmd . ' ' . $cron['cmd'];
		$msg .= "\n";
		// 短写同样要让调用方知道：残缺的 cron 行不会执行任务。
		$len = strlen($msg);
		$written = 0;
		$ok = true;

		while ($written < $len) {
			$n = @fwrite($fp, substr($msg, $written, 8192));

			if ($n === false || $n === 0) {
				$ok = false;
				break;
			}

			$written += $n;
		}

		$flushed = @fflush($fp);
		$closed = @fclose($fp);

		if (!$ok || $written !== $len || !$flushed || !$closed || !@rename($tmpfile, $cronfile)) {
			@unlink($tmpfile);
			setLastError('系统计划任务写入不完整 ' . $cronfile);
			return false;
		}

		@chmod($cronfile, 0644);
		return true;
	}

	private function windel($name)
	{
		$cmd = 'schtasks /delete ';
		$cmd .= '/tn ' . $name;
		$cmd .= ' /f';
		exec($cmd);
	}

	private function unixdel($name)
	{
		$file = '/etc/cron.d/ep_sync_flow';

		if (is_file($file)) {
			@unlink($file);

			// 回读：残留的 ep_sync_flow 会继续按 5 分钟周期执行流量同步。
			if (is_file($file)) {
				setLastError('无法删除系统计划任务 ' . $file);
				return false;
			}
		}

		return true;
	}
}

?>