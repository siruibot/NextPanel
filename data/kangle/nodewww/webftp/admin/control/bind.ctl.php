<?php
needRole('admin');
class BindControl extends Control
{
	private $bind_dir;

	public function __construct()
	{
		parent::__construct();
		$bind_dir = apicall('bind', 'getBindDir', array());
		// getBindDir 失败返回 false：拼成相对路径会误判安装状态并触发类型告警。
		$this->bind_dir = is_string($bind_dir) ? $bind_dir : '';
	}

	/**
	 * BIND 是否已安装到检测到的 bind_dir（目录缺失/返回 false 统一按未安装处理）。
	 */
	private function bindInstalled()
	{
		return $this->bind_dir !== '' && file_exists($this->bind_dir . 'sbin/named');
	}

	/**
	 * bind 系列 API 在失败分支写入该全局；成功路径上它可能从未被设置，
	 * 初始化流程直接读取会在 PHP 8 报 Undefined array key，把真正的
	 * 「失败」原因吞成一条告警。
	 */
	private function errMsg()
	{
		return (isset($GLOBALS['bind_error_msg']) && $GLOBALS['bind_error_msg'])
			? $GLOBALS['bind_error_msg'] : '失败';
	}

	public function bindInit()
	{
		$this->require_post();

		if (!$this->bindInstalled()) {
			exit('bind未安装');
		}

		$views = daocall('views', 'viewsList', array());
		// DAO 失败返回 false，count(false) 在 PHP 8 抛 TypeError，初始化入口 500。
		$views = is_array($views) ? $views : array();

		if (count($views) <= 0) {
			exit('请先同步线路');
		}

		// BIND 初始化会写配置并重启 named，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		if (apicall('bind', 'bindInit', array())) {
			exit('初始化成功');
			return NULL;
		}

		exit('初始化失败');
	}

	public function bindInstall()
	{
		$this->require_post();
		// 本仓库/容器未随附 bind_install.sh（BIND 属可选子系统，需在容器内自行安装）。
		// 原实现无条件 exec 该路径：文件不存在时退出码 127，前端只看到莫名的「安装失败」。
		$script = '/vhs/kangle/bind_install.sh';

		/* 直接从旧脚本路径 exec 时，如果该目录/文件可被非 root 用户改写
		 *（/vhs 挂载整目录或宿主共享），任一低权进程可植入脚本以 root 执行
		 * 完成提权。只接受 root 拥有、非全局/组可写的常规文件且不可为符号链接。 */
		$real = is_link($script) ? false : realpath($script);

		if (!is_file($script) || $real === false
			|| !preg_match('#^/vhs/kangle/bind_install\.sh$#', $real)
			|| !is_readable($real) || !is_executable($real)) {
			exit('未提供 bind 安装脚本（' . $script . '）。如需域名解析功能，请在容器内自行安装 BIND 后重试。');
		}

		$owner = @fileowner($real);

		if ($owner !== 0 || (@fileperms($real) & 0022)) {
			exit('bind 安装脚本权限不安全（需 root 所有且不可被组/其他用户写）');
		}

		// 安装脚本可能耗时较长，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$out = array();
		$code = 1;
		$cmd = escapeshellarg($real) . ' 2>&1';
		/* 软件源/网络卡顿时安装脚本可能无限等待；OS 级超时兜底，
		 * 避免长期占用一个 FPM worker 与安装入口。 */
		if (function_exists('ep_cmd_timeout')) {
			$cmd = ep_cmd_timeout($cmd, 1800, 'EP_BIND_INSTALL_TIMEOUT');
		}
		@exec($cmd, $out, $code);

		if ($code === 124) {
			exit('bind 安装失败：执行超时（超过 1800 秒），请检查网络与软件源');
		}

		if ($code !== 0 || !$this->bindInstalled()) {
			exit('bind 安装失败（退出码 ' . $code . '）：' . trim(implode("\n", array_slice($out, -10))));
		}

		exit('bind 安装完成');
	}

	public function bindInstallSelect()
	{
		$json['code'] = 400;

		if ($this->bindInstalled()) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	public function getInit()
	{
		$json['init'] = daocall('setting', 'get', array('dns_init'));
		echo json_encode($json);
	}

	public function init()
	{
		$this->require_post();

		if (!$this->bindInstalled()) {
			exit('bind未安装');
		}

		$server = daocall('servers', 'serverGet', array());
		// DAO 失败返回 false，count(false) 在 PHP 8 抛 TypeError。
		$server = is_array($server) ? $server : array();

		if (count($server) <= 0) {
			exit('未添加DNS服务器');
		}

		// 初始化各步会写 BIND 配置/重启 named/同步全部解析，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$step = intval(ep_request_str('step'));

		switch ($step) {
		case '1':
			if (!apicall('bind', 'rundViewKey', array())) {
				exit($this->errMsg());
			}

			break;

		case '2':
			if (!apicall('bind', 'mk_dir', array())) {
				exit($this->errMsg());
			}

			break;

		case '3':
			if (!apicall('bind', 'generateConf', array())) {
				exit($this->errMsg());
			}

			break;

		case '4':
			if (!apicall('bind', 'writeAllDomainConf', array())) {
				exit($this->errMsg());
			}

			break;

		case '5':
			if (!apicall('bind', 'namedRestart', array())) {
				exit($this->errMsg());
			}

			break;

		case '6':
			if (!apicall('dnssync', 'syncAllInit', array())) {
				exit($this->errMsg());
			}

			break;

		case '7':
			if (!apicall('bind', 'writeDomainConfig', array())) {
				exit($this->errMsg());
			}

			break;

		default:
			exit('参数错误');
		}

		exit('成功');
	}
}

?>