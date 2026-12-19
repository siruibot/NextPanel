<?php
needRole('admin');
class RestoreControl extends Control
{
	public function restoreForm()
	{
		// 页面本身允许 GET 打开，但只有 POST 才允许写入 backup_now_dir，
		// 避免 <img src="…&dir=…"> 借管理员会话修改恢复目录。
		$dir = isset($_POST['dir']) && is_scalar($_POST['dir'])
			? filterParam(ep_strip_html_chars($_POST['dir']), 'path') : '';

		if ($dir !== '') {
			daocall('setting', 'add', array('backup_now_dir', $dir));
			$this->_tpl->assign('cmd', '');
		}

		$ftp_dir = daocall('setting', 'get', array('ftp_dir'));
		$ftp_dir = is_scalar($ftp_dir) ? strval($ftp_dir) : '';
		// 远程恢复目录列举需等待 FTP 连接/列表返回，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$listdir = apicall('restore', 'listFtpDirFile', array($ftp_dir));

		// 模板对每个条目做 escape/substr：数组/对象条目会告警，过滤为标量列表。
		if (is_array($listdir)) {
			$clean = array();

			foreach ($listdir as $row) {
				if (is_scalar($row)) {
					$clean[] = strval($row);
				}
			}

			$listdir = $clean;
		}

		$this->_tpl->assign('listdir', $listdir);
		return $this->_tpl->fetch('restore/index.html');
	}

	public function restore()
	{
		$this->require_post();
		$dir = filterParam(ep_strip_html_chars(isset($_REQUEST['dir']) ? $_REQUEST['dir'] : ''), 'path');
		daocall('setting', 'add', array('backup_now_dir', $dir));
		$str = 'aaaa';
		$this->_tpl->assign('cmd', $str);
		return $this->display('restore/index.html');
	}
}

?>