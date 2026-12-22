<?php
class SsoControl extends Control
{
	public function hello()
	{
		header('p3p: CP="CAO DSP COR CUR ADM DEV TAI PSA PSD IVAi IVDi CONi TELo OTPi OUR DELi SAMi OTRi UNRi PUBi IND PHY ONL UNI PUR FIN COM NAV INT DEM CNT STA POL HEA PRE GOV"');
		ep_session_start();
		/* 仅替换本端 sess_key，不得清空整个会话：该入口允许匿名 GET，
		 * session_unset() 会误删现有角色、另一端 SSO 状态与 CSRF 数据。 */
		/* 轮换会话 ID：SSO 入口是新的认证上下文，避免被预先固定的会话续用。 */
		if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
			@session_regenerate_id(true);
		}
		$base_passwd = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_0123456789';
		$base_len = strlen($base_passwd);
		$len = 32;
		$sess_key = '';
		$i = 0;

		/* rand() 可预测，SSO 临时密钥必须用 CSPRNG 生成（与 admin 端一致）。 */
		while ($i < $len) {
			$sess_key .= $base_passwd[random_int(0, $base_len - 1)];
			++$i;
		}

		/* T05-M3：开放重定向防护。$_REQUEST['url'] 直接进 Location 头，必须白名单校验。 */
		$safe = $this->_safeSsoRedirect(ep_request_str('url', '', null, false));
		/* 一次性密钥必须插在 #fragment 之前，否则片段会吞掉 r 参数；同时显式禁止
		 * 缓存与 Referer，避免带密钥的跳转地址被缓存或随同源请求留痕。 */
		$frag = '';
		$hash = strpos($safe, '#');

		if ($hash !== false) {
			$frag = substr($safe, $hash);
			$safe = substr($safe, 0, $hash);
		}

		$sep = (strpos($safe, '?') !== false) ? '&' : '?';
		$url = $safe . $sep . 'r=' . rawurlencode($sess_key) . $frag;
		/* NP-01：sess_key 分端存储（vhost 端专用键）。与 admin 端共用同一 PHP 会话
		 * （同 PHPSESSID / save_path），若沿用通用 'sess_key' 键，vhost 签发的签名
		 * 可在 admin 端复用提权；分键后 admin login 读不到 vhost 的 sess_key，
		 * 跨端重放直接以 'sess_key is empty' 拒绝。签名公式不变，外部系统零改动。 */
		$_SESSION['sess_key_vhost'] = $sess_key;
		header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
		header('Referrer-Policy: no-referrer');
		header('Location: ' . $url);
		exit();
	}

	public function login()
	{
		$sess_key = isset($_SESSION['sess_key_vhost']) && is_string($_SESSION['sess_key_vhost']) ? $_SESSION['sess_key_vhost'] : '';

		if ($sess_key === '') {
			exit('error,sess_key is empty');
		}

		$name = ep_request_str('name');

		if ($name === '') {
			exit('param error');
		}

		$skey = daocall('setting', 'get', array('skey'));

		if (!$skey) {
			exit('skey error');
		}

		$r = ep_request_str('r', '', null, false);
		$str = $r . $name . $sess_key . $skey;
		$md5str = md5($str);
		/* B6（上游 vhost/control/sso.ctl.php:59 对齐）：签名比较改用 hash_equals 恒定时间，
		 * 原 `===` 逐字节短路，耗时差可用于时序爆破 s。dnsmgr 侧 kangle.php:148 仍按
		 * md5(r.name.sess_key.skey) 小写签名，协议不变，兼容不受影响。
		 * 强转字符串防 ?s[]= 数组注进比较；两侧统一 strtolower。 */
		$sign = ep_request_str('s', '', null, false);
		if ($sign !== '' && hash_equals(strtolower($md5str), strtolower($sign))) {
			/* 一次性令牌：与 admin 端一致，验签成功/失败均作废 sess_key，
			 * 避免同一签名链接或同一会话密钥在存活期内被反复使用。 */
			unset($_SESSION['sess_key_vhost']);
			/* 注册名与参与签名的 $name（已 trim）保持一致，防尾空格造成签名主体与会话主体错位 */
			registerRole('vhost', $name);
			$_SESSION['login_from'] = 'vhost';
			/* 审计入口：SSO 免密登录成功（target 用 rawurlencode 归一，防伪造日志换行） */
			audit('sso', 'login', rawurlencode($name), 'success', array('entry' => 'vhost'));
			header('Location: index.php');
			exit();
		}

		/* 验签失败同样作废本端 SSO 密钥（与 admin 端一致）。 */
		unset($_SESSION['sess_key_vhost']);
		audit('sso', 'login', rawurlencode($name), 'deny', array('entry' => 'vhost', 'reason' => 'bad_sign'));
		exit('login failed');
	}

	private function _safeSsoRedirect($url)
	{
		/* 与 admin/control/sso.ctl.php 一致：直接复用 runtime 的
		 * ep_sso_safe_redirect()，同源按 scheme+host+port 严格比对、
		 * sso_allowed_hosts 裸主机名只放行默认端口。
		 *
		 * 原先这里维护一份「只比主机名」的副本，与共享函数口径漂移：裸主机名
		 * 配置下同机其他端口和 HTTPS 页面里的明文地址都会被放行，而交接 URL
		 * 随后会拼上 md5(r.name.sess_key.skey) 登录签名。 */
		$safe = ep_sso_safe_redirect(is_string($url) ? $url : '');

		return $safe === '' ? 'index.php' : $safe;
	}
}

?>