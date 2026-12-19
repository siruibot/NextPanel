<?php
needRole('vhost');
define('VHOST_INFO_ENV_TYPE', 100);
class TplenvControl extends Control
{
	public function index($msg = '')
	{
		$vhost = getRole('vhost');
		/* 直接打开该页时会话里可能还没有 user 行；缺失时回落数据库，
		 * 避免未定义下标与 getEnv(null, null)。 */
		$user = ep_vhost_user($vhost);
		$this->assign('env', apicall('tplenv', 'getEnv', array(
			isset($user['templete']) ? $user['templete'] : '',
			isset($user['subtemplete']) ? $user['subtemplete'] : ''
		)));
		$info = daocall('vhostinfo', 'getInfo', array($vhost, VHOST_INFO_ENV_TYPE));
		$i = 0;
		$val = array();

		if (!is_array($info)) {
			$info = array();
		}

		while ($i < count($info)) {
			$row = $info[$i];

			// 历史脏行缺 name/value 或为数组时跳过，避免未定义下标/数组键告警。
			if (is_array($row) && isset($row['name'], $row['value'])
				&& is_scalar($row['name']) && is_scalar($row['value'])) {
				$val[strval($row['name'])] = strval($row['value']);
			}

			++$i;
		}

		$this->assign('val', $val);
		/* tplenv.html 首屏 {{if $msg}} 读取提示信息；index() 不赋值时 PHP 8 告警。 */
		$this->assign('msg', '');

		// 保留空串赋值以消除模板未赋值告警；setEnv() 传入的提示语不再被覆盖。
		if ($msg !== '') {
			$this->assign('msg', $msg);
		}

		return $this->fetch('tplenv.html');
	}

	public function setEnv()
	{
		$this->require_post();
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);
		// 写库会触发节点同步（可能较慢），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// name 既作为环境变量键，又作为取值字段名；必须是标量字符串，
		// 否则数组形式的 name 会造成「Illegal offset type」并把请求打挂。
		$name = isset($_REQUEST['name']) && is_string($_REQUEST['name']) ? trim($_REQUEST['name']) : '';

		if ($name === '') {
			return $this->index('参数错误');
		}

		$value = isset($_REQUEST[$name]) && !is_array($_REQUEST[$name]) ? strval($_REQUEST[$name]) : '';
		$ret = apicall('tplenv', 'setEnv', array(
			$vhost,
			isset($user['templete']) ? $user['templete'] : '',
			isset($user['subtemplete']) ? $user['subtemplete'] : '',
			$name,
			$value
		));

		if ($ret) {
			return $this->index('设置成功');
		}

		return $this->index('设置失败');
	}
}

?>