<?php
class SsoControl extends Control
{
	public function hello()
	{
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

		/* rand() 可预测，SSO 临时密钥必须用 CSPRNG 生成。 */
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
		/* NP-01：sess_key 分端存储（admin 端专用键），与 vhost 端的 sess_key_vhost
		 * 隔离。两端共享同一 PHP 会话，若沿用通用键，vhost 签名可在本端复用，
		 * 验签通过后 registerRole('admin') 造成普通站点用户越权提权。
		 * 分键后跨端重放读不到本端 sess_key，直接拒绝。签名公式不变。 */
		$_SESSION['sess_key_admin'] = $sess_key;
		header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
		header('Referrer-Policy: no-referrer');
		header('Location: ' . $url);
		exit();
	}

	public function login()
	{
		$sess_key = isset($_SESSION['sess_key_admin']) && is_string($_SESSION['sess_key_admin']) ? $_SESSION['sess_key_admin'] : '';

		if ($sess_key === '') {
			exit('error,sess_key is empty');
		}

		/* 仅强转标量、不 trim：admin 端历史上签名用原始 $_REQUEST['name']，
		 * 保持签名语义不变（vhost 端本就 trim，维持其原语义） */
		$name = ep_request_str('name', '', null, false);
		$skey = daocall('setting', 'get', array('skey'));

		if (!$skey) {
			exit('skey error');
		}

		$r = ep_request_str('r', '', null, false);
		$str = $r . $name . $sess_key . $skey;
		$md5str = md5($str);
		/* B6（上游 sso.ctl.php:52 对齐）：签名比较改用 hash_equals 恒定时间，
		 * 原 `===` 逐字节短路返回，耗时差可被时序侧信道利用逐字节爆破 s。
		 * 容器 PHP 7.4 原生带 hash_equals（>=5.6），无需 ep_hash_equals 回退壳；
		 * 签名/参数强转字符串，防 ?s[]= 数组注进比较造成类型错误。
		 * 两侧统一 strtolower：上游与 dnsmgr 客户端均产小写 md5，兼容不变。 */
		$sign = ep_request_str('s', '', null, false);
		if ($sign !== '' && hash_equals(strtolower($md5str), strtolower($sign))) {
			/* 一次性令牌：原实现验签后保留 sess_key，同一签名链接在会话存活期内
			 * 可反复登录（日志/Referer 泄露即等于长期免密凭据）；成功即作废；
			 * 验签失败同样作废（见下方），一次交接只允许一次尝试。 */
			unset($_SESSION['sess_key_admin']);
			registerRole('admin', 'admin');
			/* 审计入口：SSO 免密登录成功（target 用 rawurlencode 归一，防伪造日志换行） */
			audit('sso', 'login', rawurlencode($name), 'success', array('entry' => 'admin'));
			/* B5 同款：跳转参数 rawurlencode，防空格/&/# 截断 Location 查询串与头注入 */
			header('Location: ?c=vhost&a=showVhost&name=' . rawurlencode($name));
			exit();
			return NULL;
		}

		/* 验签失败同样作废本次会话的 SSO 密钥：一次交接机会只允许一次尝试，
		 * 成功或失败后都必须重新走 hello() 领取新密钥。 */
		unset($_SESSION['sess_key_admin']);
		audit('sso', 'login', rawurlencode($name), 'deny', array('entry' => 'admin', 'reason' => 'bad_sign'));
		exit('login failed');
	}

	private function _safeSsoRedirect($url)
	{
		/* 统一走 runtime 的 ep_sso_safe_redirect()：同源按 scheme+host+port 严格比对，
		 * sso_allowed_hosts 裸主机名只放行默认端口。
		 *
		 * 本方法此前与 vhost 端各自维护一份「只比主机名」的副本，与共享函数口径漂移：
		 * 只要配置里是裸主机名，同机的其他端口（https://panel:8443/）与 HTTPS 页面
		 * 里的明文地址都会被放行，而交接 URL 随后会拼上 md5(r.name.sess_key.skey)。
		 * 只保留唯一实现，避免下次收紧时再漏一端。 */
		$safe = ep_sso_safe_redirect(is_string($url) ? $url : '');

		return $safe === '' ? 'index.php' : $safe;
	}
}

?>