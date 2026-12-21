<?php
needRole('admin');
@load_conf('pub:reserv_domain');
// 全新安装尚无 configs/reserv_domain.cfg.php，load_conf 不会设置该全局变量。
// 此时直接 array_unique($GLOBALS['reserv_domain']) 会因 null 入参在 PHP 8 抛
// TypeError；模板 assign 与 is_array 判断也会报未定义变量告警。缺省归一为空数组。
if (!isset($GLOBALS['reserv_domain']) || !is_array($GLOBALS['reserv_domain'])) {
	$GLOBALS['reserv_domain'] = array();
}
class DomainControl extends Control
{
	public function domainFrom()
	{
		$this->_tpl->assign('domains', $GLOBALS['reserv_domain']);
		return $this->_tpl->fetch('domain/domainfrom.html');
	}

	/**
	 * 原子写回保留域名配置。
	 *
	 * 原实现直接 fopen('wt') 截断正式文件，接着忽略 writeDomainConfig 的写入
	 * 结果并无条件跳转：磁盘满 / 权限异常时保留域名表被清空或截断，管理端却
	 * 显示操作成功，用户随后可以注册本该被禁止的保留域名。现先写临时文件，
	 * 校验完整后再 rename 覆盖，失败时保留旧配置并明确报错。
	 *
	 * @return bool
	 */
	private function persistDomains($domains, $delDomain = null)
	{
		$file = SYS_ROOT . '/configs/reserv_domain.cfg.php';
		/* 随机临时名 + 独占创建 + 拒绝软链：并发保存不会共用同一临时文件，
		 * 预置软链也无法把配置写到其它路径。 */
		$rand = function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999);
		$tmp = $file . '.tmp.' . getmypid() . '.' . $rand;

		if (@is_link($tmp)) {
			return false;
		}

		$old_umask = umask(0077);
		$fp = @fopen($tmp, 'xb');
		umask($old_umask);

		if (!$fp) {
			return false;
		}

		// 写错时绝不能把临时文件重命名上线；校验 flush/close 后才允许替换。
		$ok = apicall('utils', 'writeDomainConfig', array($fp, $domains, $delDomain));
		$closed = @fclose($fp);
		$ok = ($ok !== false) && $closed && @rename($tmp, $file);

		if (!$ok) {
			@unlink($tmp);
		}

		return $ok;
	}

	public function domainAdd()
	{
		$this->require_post();
		// 写保留域名配置文件可能受磁盘/权限影响，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$domain_name = ep_request_str('domain_name');

		// 保留域名按原样写入 PHP 配置文件并参与页面回显：只接受域名允许的字符，
		// 从入口排除引号/尖括号/反斜杠等可闭合字符串或 HTML 上下文的字符。
		if ($domain_name === '' || !preg_match('/^[A-Za-z0-9*._-]+$/', $domain_name)) {
			exit('域名格式不正确');
		}

		if (is_array($GLOBALS['reserv_domain'])) {
			$GLOBALS['reserv_domain'][] = $domain_name;
		}

		if (!$this->persistDomains(array_unique($GLOBALS['reserv_domain']))) {
			exit('保存保留域名失败：配置文件不可写或磁盘空间不足');
		}

		header('Location: ?c=domain&a=domainFrom');
		exit();
	}

	public function domainDel()
	{
		$this->require_post();
		// 写保留域名配置文件可能受磁盘/权限影响，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$del_domain_name = ep_request_str('domain_name');

		if ($del_domain_name === '' || !preg_match('/^[A-Za-z0-9*._-]+$/', $del_domain_name)) {
			exit('域名格式不正确');
		}

		if (!$this->persistDomains(array_unique($GLOBALS['reserv_domain']), $del_domain_name)) {
			exit('保存保留域名失败：配置文件不可写或磁盘空间不足');
		}

		header('Location: ?c=domain&a=domainFrom');
		exit();
	}
}

?>