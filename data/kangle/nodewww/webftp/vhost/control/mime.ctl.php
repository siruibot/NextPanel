<?php
needRole('vhost');
class MimeControl extends Control
{
	public function mimeFrom()
	{
		$mimes = daocall('vhostinfo', 'getInfo', array(getRole('vhost'), 5));
		// DAO 失败返回 false，count(false) 在 PHP 8 抛 TypeError，MIME 页 500。
		$mimes = is_array($mimes) ? $mimes : array();
		/* 没有任何 MIME 规则时模板仍 foreach $mime，未初始化会告警。 */
		$mime = array();

		foreach ($mimes as $m) {
			/* vhostinfo 脏行（非数组/数组 value）不能直接 strval，否则模板渲染告警或 500。 */
			if (!is_array($m)) {
				continue;
			}

			$mime_value = (isset($m['value']) && is_scalar($m['value'])) ? strval($m['value']) : '';
			$mime_name = (isset($m['name']) && is_scalar($m['name'])) ? strval($m['name']) : '';
			$exp = explode(',', $mime_value);
			$mime[] = array(
				'file_ext' => $mime_name,
				'mime_type' => isset($exp[0]) ? $exp[0] : '',
				'cache_time' => isset($exp[2]) ? $exp[2] : '',
				'gzip' => isset($exp[1]) ? $exp[1] : ''
			);
		}

		$this->_tpl->assign('mime', $mime);

		return $this->_tpl->fetch('mime/mimefrom.html');
	}

	/**
	 * 文件扩展名长度不能大于12
	 * mime类型长度不能大于32
	 * Enter description here ...
	 */
	public function mimeAdd()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		/* 扩展名会写进 kangle 的 MIME 配置：filterParam 只挡控制字符，这里再
		 * 剥离引号/尖括号/反斜杠，防止闭合配置属性注入其他节点。 */
		$file_ext = $this->normalizeExt(ep_request_str('file_ext'));
		$mime_type = $this->normalizeMimeType(ep_request_str('mime_type'));

		if ($file_ext === '' || $mime_type === '') {
			exit('文件扩展名或类型不合法');
		}

		$cache_time = $this->normalizeCacheTime(ep_request_str('cache_time'));
		$gzip = intval(ep_request_str('gzip')) === 1 ? 1 : 0;
		$type = 5;
		$value = $mime_type . ',' . $gzip . ',' . $cache_time;
		$result = apicall('vhost', 'addInfo', array(getRole('vhost'), $file_ext, $type, $value, false));

		if (!$result) {
			exit('添加失败');
		}

		exit('成功');
	}

	public function mimeDel()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$vhost = getRole('vhost');
		$type = 5;
		$file_ext = $this->normalizeExt(ep_request_str('file_ext'));

		if ($file_ext === '') {
			exit('错误:文件扩展名不合法');
		}

		if (apicall('vhost', 'delInfo', array($vhost, $file_ext, $type))) {
			exit('成功');
		}

		exit('删除失败');
	}

	public function mimeUpdate()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$type = 5;
		$file_ext = $this->normalizeExt(ep_request_str('file_ext'));
		$mime_type = $this->normalizeMimeType(ep_request_str('mime_type'));
		if ($file_ext === '' || $mime_type === '') {
			exit('文件扩展名或类型不合法');
		}

		$cache_time = $this->normalizeCacheTime(ep_request_str('cache_time'));
		$gzip = intval(ep_request_str('gzip')) === 1 ? 1 : 0;
		$arr['name'] = $file_ext;
		$arr['value'] = $mime_type . ',' . $gzip . ',' . $cache_time;

		if (apicall('vhost', 'updateInfo', array(getRole('vhost'), $file_ext, $arr, $type))) {
			exit('成功');
		}

		exit('更新失败');
	}

	/**
	 * 扩展名归一与校验：add/update/del 共用。
	 * 扩展名会拼进 vhostinfo 的 `mime,gzip,cache` 配置值并进入引擎配置，
	 * 仅靠 ep_strip_html_chars 仍允许逗号/空格/超长等破坏值结构。
	 */
	private function normalizeExt($raw)
	{
		$file_ext = ep_strip_html_chars(filterParam($raw));

		if ($file_ext === '' || strlen($file_ext) > 12
			|| !preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]*$/', $file_ext)) {
			return '';
		}

		return $file_ext;
	}

	/**
	 * MIME 类型归一：沿用白名单字符集并拒绝 &（避免破坏 XML 属性）与超长值。
	 */
	private function normalizeMimeType($raw)
	{
		$mime_type = filterParam($raw, 'mime');

		if ($mime_type === '' || strlen($mime_type) > 64 || strpos($mime_type, '&') !== false) {
			return '';
		}

		return $mime_type;
	}

	/**
	 * 缓存秒数归一：负数归零，超过 1 年截断，避免异常值写入引擎配置。
	 */
	private function normalizeCacheTime($raw)
	{
		$cache_time = intval($raw);

		if ($cache_time < 0) {
			return 0;
		}

		if ($cache_time > 31536000) {
			return 31536000;
		}

		return $cache_time;
	}
}

?>