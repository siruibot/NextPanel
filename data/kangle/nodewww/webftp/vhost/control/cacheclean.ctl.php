<?php
needRole('vhost');
class CachecleanControl extends Control
{
	public function cachecleanFrom()
	{
		$list = daocall('vhostinfo', 'getDomain', array(getRole('vhost')));
		$li = array();

		// getDomain 在无记录或查询失败时返回 false / null，直接 foreach 在 PHP 8
		// 会告警，且未初始化的 $li 传给模板触发未定义变量。
		if (is_array($list)) {
			foreach ($list as $domain) {
				/* 脏行（非数组/缺 name/非标量）直接跳过：原实现直接取下标，
				 * PHP 8 下会告警，name 为数组时 strpos() 抛 TypeError 把整页
				 * 缓存清理入口打成 500。 */
				if (!is_array($domain) || !isset($domain['name']) || !is_scalar($domain['name'])) {
					continue;
				}

				$name = strval($domain['name']);

				if (strpos($name, '.') && strpos($name, '*') === false) {
					$li[] = $name;
				}
			}
		}

		$this->_tpl->assign('list', $li);
		return $this->_tpl->fetch('cacheclean/cachecleanfrom.html');
	}

	public function cacheclean()
	{
		$this->require_post();
		// 清理缓存需等待引擎返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$url = ep_request_str('url');
		$url = rtrim($url, ',');

		if ($url == '') {
			exit('url不能为空');
		}

		$result = apicall('vhost', 'cleanCache', array($url, getRole('vhost'), true));

		if (!is_object($result) || !method_exists($result, 'get')) {
			exit('清除失败');
		}

		$raw_count = $result->get('count');
		$count = is_scalar($raw_count) ? intval($raw_count) : 0;

		if ($count < 0) {
			$count = 0;
		}

		exit('成功:清除缓存数 ' . $count);
	}
}

?>