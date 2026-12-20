<?php
needRole('vhost');
define('BEGIN', 'BEGIN');
define('TABLENAME', '!rewrite');
define('ACTION', 'table:!rewrite');
class RewriteControl extends Control
{
	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	public function rewriteFrom()
	{
		// 读取访问链需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$this->rewriteAddTable();
		$result = $this->access->listChain(TABLENAME);
		/* rewritefrom.html 的 {{if $at==0}} 与 {{foreach from=$res}} 在站点
		 * 尚无伪静态规则时无对应赋值，PHP 8 会告警。先给空集合/0 兜底。 */
		$res = array();

		if ($result) {
			$id = 0;

			foreach ($result->children() as $chain) {
				$res[$id] = array();

				foreach ($chain->children() as $name=>$ch) {
					if($name == 'acl_host'){
						$res[$id]['host'] = (string)$ch;
					}elseif($name == 'acl_wide_host'){
						$res[$id]['host'] = (string)$ch['v'];
					}elseif($name == 'mark_rewrite'){
						$res[$id]['dst'] = substr((string) $ch['dst'], 7, 0 - 2);
						$res[$id]['code'] = (string) $ch['code'] . '跳转';
						$res[$id]['id'] = $id;
					}elseif($name == 'mark_host'){
						$res[$id]['dst'] = (string) $ch['host'];
						$res[$id]['code'] = '域名改写';
						$res[$id]['id'] = $id;
					}elseif($name == 'mark_host_rewrite'){
						$res[$id]['dst'] = str_replace('$1','*',(string) $ch['host']);
						$res[$id]['code'] = '域名改写';
						$res[$id]['id'] = $id;
					}
				}

				++$id;
			}
		}

		$this->_tpl->assign('res', $res);
		$this->_tpl->assign('at', $this->access->findChain(BEGIN, TABLENAME) ? 1 : 0);

		return $this->_tpl->fetch('rewrite/rewritefrom.html');
	}

	public function rewriteAdd()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$src_host = trim((isset($_POST['host']) && is_scalar($_POST['host'])) ? strval($_POST['host']) : '');
		$dst_host = trim((isset($_POST['dst']) && is_scalar($_POST['dst'])) ? strval($_POST['dst']) : '');
		$code = intval(ep_request_str('code'));
		/* 跳转方式只接受前端提供的 301/302/0（API 兼容 303/307/308）：
		 * 任意/负值会写进 kangle mark_rewrite code 并绕过下方跳转域名校验。 */
		if (!in_array($code, array(0, 301, 302, 303, 307, 308), true)) {
			exit('跳转方式不合法');
		}
		/* 两个域名都会作为 kangle 配置属性（acl_host v / mark_host host /
		 * mark_rewrite dst）下发：剥离引号/尖括号/反斜杠/控制字符，避免闭合
		 * 属性注入其他配置节点（与 cron 时间字段同一类注入面）。 */
		$src_host = ep_strip_html_chars($src_host);
		$dst_host = ep_strip_html_chars($dst_host);
		/* 域名/URL 目标不允许内嵌空白：空白会同时绕过 code>0 仅查点号的
		 * 弱校验并写入永远匹配不到的错误 kangle 配置。 */
		if (preg_match('/\s/', $src_host)) {
			exit('域名输入错误');
		}
		if (preg_match('/\s/', $dst_host)) {
			exit('跳转域名输入错误');
		}
		if ($src_host == '' || $dst_host == '') {
			exit('域名不能为空');
		}

		if (!checkDomain($src_host) && $src_host!='*') {
			exit('域名输入错误');
		}

		if ($code>0 && substr_count($dst_host, '.') < 1 || $code==0 && !checkDomain($dst_host)) {
			exit('跳转域名输入错误');
		}

		if (substr($dst_host, 0, 4) == 'http') {
			$dst = $dst_host . '$1';
		}
		else {
			$dst = 'http://' . $dst_host . '$1';
		}

		$wide = false;
		if(substr($src_host,0,2)=='*.' || $src_host=='*')$wide = true;

		$arr['action'] = 'continue';
		if($code == 0){
			if($wide){
				$modeles['mark_host_rewrite'] = array('reg_host' => str_replace(array('.','*'),array('\\.','(.*)'),$src_host), 'host' => str_replace('*','$1',$dst_host), 'port' => '0', 'life_time' => '0', 'proxy' => '0', 'rewrite' => '1');
			}else{
				$modeles['mark_host'] = array('host' => $dst_host, 'port' => '0', 'rewrite' => '1', 'life_time' => '0');
			}
		}else{
			$modeles['mark_rewrite'] = array('path' => '(.*)', 'dst' => $dst, 'code' => $code, 'nc' => '1', 'internal' => '0', 'qsa' => '1');
		}
		if($wide){
			$modeles['acl_wide_host'] = array('v' => $src_host);
		}else{
			$modeles['acl_host'] = array('v' => $src_host);
		}

		if ($this->access->addChain(TABLENAME, $arr, $modeles)) {
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}

		exit('添加失败');
	}

	public function rewriteDel()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$id = intval(ep_request_str('id'));

		if ($this->access->delChain(TABLENAME, $id)) {
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}

		exit('删除失败');
	}

	public function rewriteCheckOn()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$status = intval(ep_request_str('status'));

		switch ($status) {
		case '2':
			// 删除挂载链失败时原实现仍跳回列表，用户以为已关闭重写，规则实际继续生效。
			if ($this->access->findChain(BEGIN, TABLENAME)
				&& !$this->access->delChainByName(BEGIN, TABLENAME)) {
				exit('关闭伪静态失败：不能删除链');
			}

			break;

		case '1':
			$find_result = $this->access->findChain('BEGIN', '!ssl_rewrite');
			$ssl_chain_removed = true;

			if ($find_result) {
				$ssl_chain_removed = $this->access->delChainByName('BEGIN', '!ssl_rewrite');
			}

			$arr = array('action' => ACTION, 'name' => TABLENAME);

			// addChain 失败时原实现仍跳回列表，伪静态规则实际未生效。
			if (!$this->access->addChain(BEGIN, $arr)) {
				exit('开启伪静态失败：不能增加链');
			}

			if ($find_result && $ssl_chain_removed) {
				$arr['action'] = 'continue';
				$arr['name'] = '!ssl_rewrite';
				$models['mark_url_rewrite'] = array('url' => '^http://(.*)$', 'dst' => 'https://$1', 'nc' => '1', 'code' => '301');

				// 旧跳转链已摘除却没能重新挂上，站点会失去 80→443 跳转，不能静默成功。
				if (!$this->access->addChain('BEGIN', $arr, $models)) {
					exit('开启伪静态成功，但恢复 HTTPS 跳转失败，请重试');
				}
			}

			break;

		default:
			break;
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));

		header('Location:?c=rewrite&a=rewriteFrom');
		exit();
	}

	private function rewriteAddTable()
	{
		$tables = $this->access->listTable();
		$table_finded = false;

		foreach ($tables as $table) {
			if ($table == TABLENAME) {
				$table_finded = true;
				break;
			}
		}

		if (!$table_finded) {
			if (!$this->access->addTable(TABLENAME)) {
				return $this->show_msg('不能增加表');
			}
		}
	}

	private function show_msg($msg)
	{
		$msg = is_scalar($msg) ? strval($msg) : '操作失败，请重试';
		$this->_tpl->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}
}

?>