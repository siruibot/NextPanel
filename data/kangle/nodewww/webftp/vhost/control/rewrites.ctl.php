<?php
needRole('vhost');
class RewritesControl extends Control
{
	private $paths = array();

	public function __construct()
	{
		parent::__construct();
	}

	private function getPathList($vhost)
	{
		$list = daocall('vhostinfo', 'getDomain', array($vhost));

		if (!is_array($list)) {
			$list = array();
		}

		$i = 0;
		$paths = array();
		foreach ($list as $domain) {
			$value = (is_array($domain) && isset($domain['value']) && is_scalar($domain['value'])) ? strval($domain['value']) : '';

			// 子目录直接拼到 doc_root 后读写 .htaccess：历史脏数据若含 `..`
			// 会把落点带出站点目录，这里跳过这类记录（与绑定时的校验同口径）。
			if (!path_is_safe_subpath($value)) {
				continue;
			}

			$path = '/' . trim($value, '/');
			if(!in_array($path,$paths)){
				$paths[$i++] = $path;
			}
		}
		if(count($paths)==0) $paths[$i] = '/wwwroot';
		return $paths;
	}

	public function show()
	{
		$vhost = getRole('vhost');
		/* 会话里没有 user 行时回落数据库：否则 doc_root 为空，下面拼出的
		 * .htaccess 路径会落到站点目录之外。 */
		$user = ep_vhost_user($vhost);
		if (!empty($user['cdn']))exit("not support");
		$doc_root = isset($user['doc_root']) ? strval($user['doc_root']) : '';

		if ($doc_root === '') {
			exit('站点目录配置非法');
		}

		$id = intval(ep_request_str('id', '0', $_GET));
		$paths = $this->getPathList($vhost);
		if(isset($paths[$id])){
			if($paths[$id] == '/'){
				$file = $doc_root . '/.htaccess';
			}else{
				$file = $doc_root . $paths[$id] . '/.htaccess';
			}

			change_to_user($user['uid'], $user['gid']);
			if (file_exists($file)) {
				$content = @file_get_contents($file);
				$this->_tpl->assign('content', $content === false ? '' : $content);
			}
			change_to_super();
		}

		$rules = $this->getRuleList();

		$this->assign('paths', $paths);
		$this->assign('rules', $rules);
		$this->assign('pathid', $id);
		return $this->_tpl->fetch('rewrite.html');
	}

	public function edit()
	{
		$this->require_post();
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);
		if (!empty($user['cdn']))exit("not support");
		$doc_root = isset($user['doc_root']) ? strval($user['doc_root']) : '';

		if ($doc_root === '') {
			exit('站点目录配置非法');
		}

		$raw_id = ep_request_str('id', '', $_POST);

		if ($raw_id === '') {
			exit('请选择目录');
		}

		$id = intval($raw_id);
		// content[] 数组会让 file_put_contents() 在 PHP 8 抛 TypeError；只接受字符串。
		$content = (isset($_POST['content']) && is_string($_POST['content'])) ? $_POST['content'] : exit('请填写伪静态规则');
		$paths = $this->getPathList($vhost);

		// 原实现在目录不存在时也会直接输出「成功」，用户以为规则已保存。
		if(!isset($paths[$id])){
			exit('目录不存在，规则未保存');
		}

		if($paths[$id] == '/'){
			$dir = $doc_root;
		}else{
			$dir = $doc_root . $paths[$id];
		}

		change_to_user($user['uid'], $user['gid']);

		if(!is_dir($dir)){
			change_to_super();
			exit('目录不存在，规则未保存');
		}

		$file = $dir . '/.htaccess';

		if(empty($content)){
			// 规则清空后删除失败会让旧规则继续生效，不能静默提示成功。
			if(file_exists($file) && !@unlink($file)){
				change_to_super();
				exit('删除 .htaccess 失败，请检查目录权限');
			}
		}else{
			// 直接写 .htaccess 在短写或中途失败时会留下半截规则，导致重写规则生效不完整。
			// 先写同目录随机临时文件（独占创建，拒绝预置软链），分块写满并校验后原子 rename 覆盖；失败时旧规则保持可用。
			$tmp = $file . '.tmp.' . getmypid() . '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));

			if(@is_link($tmp)){
				change_to_super();
				exit('伪静态规则保存失败（磁盘空间或目录权限）');
			}

			$write_ok = false;
			$fp = @fopen($tmp, 'xb');

			if($fp){
				$len = strlen($content);
				$written = 0;

				while($written < $len){
					$n = @fwrite($fp, substr($content, $written));

					if($n === false || $n === 0){
						break;
					}

					$written += $n;
				}

				$flushed = @fflush($fp);
				$closed = @fclose($fp);
				$write_ok = ($written === $len && $flushed && $closed);
			}

			if(!$write_ok || !@rename($tmp, $file)){
				@unlink($tmp);
				change_to_super();
				exit('伪静态规则保存失败（磁盘空间或目录权限）');
			}
		}

		change_to_super();
		exit('成功');
	}

	public function del()
	{
		$this->require_post();
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);
		if (!empty($user['cdn']))exit("not support");
		$doc_root = isset($user['doc_root']) ? strval($user['doc_root']) : '';

		if ($doc_root === '') {
			exit('站点目录配置非法');
		}

		$raw_id = ep_request_str('id', '', $_POST);

		if ($raw_id === '') {
			exit('请选择目录');
		}

		$id = intval($raw_id);
		$paths = $this->getPathList($vhost);

		if(!isset($paths[$id])){
			exit('目录不存在，规则未删除');
		}

		if($paths[$id] == '/'){
			$file = $doc_root . '/.htaccess';
		}else{
			$file = $doc_root . $paths[$id] . '/.htaccess';
		}

		change_to_user($user['uid'], $user['gid']);

		if(file_exists($file) && !@unlink($file)){
			change_to_super();
			exit('删除 .htaccess 失败，请检查目录权限');
		}

		change_to_super();

		exit('成功');
	}

	public function getRule()
	{
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$name = ep_request_str('name');
		if($name == '0')exit('{"code":-1}');

		if (!preg_match('/^[a-zA-Z0-9]+$/',$name)) exit('{"code":-1}');

		$file = dirname(__FILE__) . '/rewrite/'.$name.'.conf';

		if(file_exists($file)){
			$content = @file_get_contents($file);
			$result = ['code'=>0, 'content'=>$content === false ? '' : $content];
			echo json_encode($result);
			exit;
		}else{
			$result = ['code'=>0, 'content'=>''];
			echo json_encode($result);
			exit;
		}
	}

	private function getRuleList()
	{
		$dir = dirname(__FILE__) . '/rewrite/';
		$opdir = opendir($dir);

		if (!$opdir) {
			/* 返回空数组而不是 false：show() 直接把返回值交给模板 foreach，
			 * PHP 8 对 bool 做 foreach 会告警。 */
			return array();
		}
		$rules = array();

		while (($file = readdir($opdir)) !== false) {

			if ($file == '.' || $file == '..') {
				continue;
			}

			if (is_dir($dir . $file) || !strstr($file, '.conf')) {
				continue;
			}

			$file = substr($file, 0, strpos($file,'.'));
			$rules[$file] = $file;
		}
		sort($rules);

		return $rules;
	}

}

?>