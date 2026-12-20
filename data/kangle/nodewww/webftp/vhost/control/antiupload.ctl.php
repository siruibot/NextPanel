<?php
needRole('vhost');
define('UPLOAD_TABLE_NAME', '!anti_up_inject');
define('BEGIN', 'BEGIN');
define('ACTION', 'table:!anti_up_inject');
class AntiuploadControl extends Control
{
	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	public function antiuploadFrom()
	{
		// 访问链读取/建表需等待 WHM 返回，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$check_result = apicall('access', 'checkAccess', array('free', '2.9.6'));

		if ($check_result !== true) {
			return $this->show_msg($check_result);
		}

		$tables = $this->access->listTable();
		$table_finded = false;

		foreach ($tables as $table) {
			if ($table == UPLOAD_TABLE_NAME) {
				$table_finded = true;
				break;
			}
		}

		if (!$table_finded) {
			if (!$this->access->addTable(UPLOAD_TABLE_NAME)) {
				return $this->show_msg('不能增加表');
			}
		}

		$result = $this->access->listChain(UPLOAD_TABLE_NAME);
		$id = 0;
		// 列表查询失败返回 false，原实现直接 ->children() 在 PHP 8 抛
		// 「Call to a member function children() on bool」，上传防护页整页 500。
		$filenames = array();

		if ($result) {
			foreach ($result->children() as $chain) {
				foreach ($chain->children() as $ch) {
					// 残链可能缺少 filename 属性，直接读取在 PHP 8 会告警。
					$filename_attr = isset($ch['filename']) ? strval($ch['filename']) : '';

					if ($filename_attr == '') {
						continue;
					}

					$filenames[] = array('filename' => $filename_attr, 'id' => $id);
					++$id;
				}
			}
		}

		$find_result = $this->access->findChain(BEGIN, UPLOAD_TABLE_NAME);

		if ($find_result) {
			$this->_tpl->assign('autiupload_start', 1);
		}

		$this->_tpl->assign('filenames', $filenames);
		return $this->_tpl->fetch('antiupload/antiuploadfrom.html');
	}

	public function antiuploadAdd()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$filename_str = ep_request_str('filename');

		if ($filename_str == '') {
			return $this->show_msg('文件名不能为空');
		}

		if (strlen($filename_str) > 255) {
			return $this->show_msg('文件名列表过长');
		}

		if (!$this->check_filename($filename_str)) {
			return $this->show_msg('文件名写入有误，请重新输入');
		}

		$filename = explode(',', $filename_str);
		$f = '\\.';

		foreach ($filename as $file) {
			if ($file == '') {
				continue;
			}

			$f .= '(' . $file . ')|';
		}

		$f = trim($f, '|');
		$f .= '$';
		$arr['action'] = 'deny';
		$models['mark_post_file'] = array('filename' => $f);

		if ($this->access->addChain(UPLOAD_TABLE_NAME, $arr, $models)) {
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}

		exit('增加失败');
	}

	public function antiuploadDel()
	{
		$this->require_post();
		// 删除规则需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$id = intval(ep_request_str('id'));

		if ($this->access->delChain(UPLOAD_TABLE_NAME, $id)) {
			exit('成功');
		}

		exit('删除失败');
	}

	public function antiuploadEmpty()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$find_result = $this->access->findChain(BEGIN, UPLOAD_TABLE_NAME);

		if ($find_result) {
			if (!$this->access->delChainByName(BEGIN, UPLOAD_TABLE_NAME)) {
				exit('清除设置失败');
			}
		}

		if (!$this->access->emptyTable(UPLOAD_TABLE_NAME)) {
			exit('清除设置失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function antiuploadStart()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$find_result = $this->access->findChain(BEGIN, UPLOAD_TABLE_NAME);
		$status = intval(ep_request_str('status'));
		$chain_ok = true;

		// 原 case 0 缺少 break：已开启时再次调用会穿透到 case 1 把链删掉，
		// 开关变成「点两次等于关闭」；同时 add/del 结果被忽略，失败仍提示成功。
		switch ($status) {
		case 0:
			if ($find_result == false) {
				$chain_ok = $this->access->addChain(BEGIN, array('action' => ACTION, 'name' => UPLOAD_TABLE_NAME));
			}
			break;

		case 1:
			if ($find_result != null) {
				$chain_ok = $this->access->delChainByName(BEGIN, UPLOAD_TABLE_NAME);
			}
			break;

		default:
			exit('参数错误');
		}

		if (!$chain_ok) {
			exit('设置失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	private function check_filename($filename_str)
	{
		if (!is_string($filename_str) || strlen($filename_str) > 255) {
			return false;
		}

		if (count(explode(',', $filename_str)) > 50) {
			return false;
		}

		$check_templete = '/^[a-z0-9][,a-z0-9_]+$/';
		return preg_match($check_templete, $filename_str);
	}

	private function show_msg($msg)
	{
		$msg = is_scalar($msg) ? strval($msg) : '操作失败，请重试';
		$this->_tpl->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}
}

?>