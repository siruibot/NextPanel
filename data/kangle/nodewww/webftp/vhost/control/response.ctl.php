<?php
needRole('vhost');
define('GZIPNAME', 'gzip');
class ResponseControl extends control
{
	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
	}

	public function gzipFrom()
	{
		// 访问链能力检查需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$check_result = apicall('access', 'checkAccess', array());

		if ($check_result !== true) {
			return $this->show_msg($check_result);
		}

		return $this->_tpl->fetch('response/gzip.html');
	}

	/**
	 * ajax
	 * Enter description here ...
	 */
	public function addGzip()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		/* 该值作为 kangle 配置属性 acl_header val 下发；filterParam 只挡控制字符，
		 * 仍允许引号/尖括号。与 cron.api.php 的时间字段同一威胁模型：闭合属性
		 * 即可注入其他配置节点，这里再剥离 XML 属性危险字符。 */
		$val = $gzip = ep_request_str('gzip') ? ep_strip_html_chars(filterParam(ep_request_str('gzip'))) : '';

		if ($gzip === '') {
			exit('增加失败');
		}

		$vhost = getRole('vhost');
		$arr['action'] = 'continue';
		$arr['name'] = GZIPNAME;
		$header = 'Content-Type';
		$models['acl_header'] = array('header' => $header, 'val' => $val, 'regex' => 1);
		$models['mark_response_flag'] = array('flagvalue' => 'gzip');
		$access = new Access($vhost, 'response');

		if (!$access->findChain('BEGIN', GZIPNAME)) {
			if ($access->addChain('BEGIN', $arr, $models)) {
				apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
				exit('增加成功');
			}

			exit('增加失败');
		}

		exit('该功能已经存在，不可重复添加');
	}

	/**
	 * ajax
	 * Enter description here ...
	 */
	public function delGzip()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$vhost = getRole('vhost');
		$access = new Access($vhost, 'response');

		if (!$access->delChainByName('BEGIN', GZIPNAME)) {
			exit('删除失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('删除成功');
	}

	private function show_msg($msg)
	{
		$msg = is_scalar($msg) ? strval($msg) : '操作失败，请重试';
		$this->_tpl->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}
}

?>