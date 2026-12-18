<?php
needRole('admin');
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
		return $this->_tpl->fetch('response/gzip.html');
	}

	public function addGzip()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		/* 该值作为 kangle 配置属性 acl_header val 下发，且节点生成 XML 时不
		 * 转义单引号/尖括号：必须与 vhost/control/response.ctl.php 同口径剥离
		 * 危险字符，否则可闭合属性注入其它配置节点或破坏 access.xml 解析。 */
		$val = ep_strip_html_chars(filterParam(ep_request_str('gzip')));

		if ($val === '') {
			exit('增加失败');
		}

		$arr['action'] = 'continue';
		$arr['name'] = GZIPNAME;
		$header = 'Content-Type';
		$models['acl_header'] = array('header' => $header, 'val' => $val, 'regex' => 1);
		$models['mark_response_flag'] = array('flagvalue' => 'gzip');
		$access = new Access(null, 'response');

		if (!$access->findChain('BEGIN', GZIPNAME)) {
			if ($access->addChain('BEGIN', $arr, $models)) {
				exit('增加成功');
			}

			exit('增加失败');
		}

		exit('该功能已经存在，不可重复添加');
	}

	public function delGzip()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$access = new Access(null, 'response');

		if (!$access->delChainByName('BEGIN', GZIPNAME)) {
			exit('删除失败');
		}

		exit('删除成功');
	}
}

?>