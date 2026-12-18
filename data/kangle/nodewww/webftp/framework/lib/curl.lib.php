<?php
/**
 * 轻量 curl 封装。
 *
 * 加固点：
 *   - 端口按 scheme 自动推导（https=443），不再硬编码 80；
 *   - 连接超时有上限，避免面板请求被黑洞地址挂死；
 *   - 仅允许 HTTP/HTTPS、禁止跟随重定向、HTTPS 强制校验证书；
 *   - curl_exec 失败/非法 JSON 统一落到 getError()，调用方可判断。
 */
class Curl
{
	private $port;
	private $url;
	private $post;
	private $param;
	private $timeout;
	private $obj;
	private $error;
	private $result;
	private $body = '';

	public function __construct($url, $port = null, $post = 1, $timeout = 15)
	{
		$this->url = $url;
		$this->port = $port;
		$this->post = $post;
		$this->timeout = $timeout;
	}

	public function getObj()
	{
		return $this->obj;
	}

	public function addParam($key, $value)
	{
		curl_setopt($this->obj, $key, $value);
	}

	public function init()
	{
		$this->obj = curl_init($this->url);

		if ($this->obj === false) {
			$this->error = 'curl_init failed';
			return false;
		}

		$port = $this->port;
		$is_https = (strncasecmp($this->url, 'https://', 8) === 0);

		if ($port === null) {
			$port = $is_https ? 443 : 80;
		}

		curl_setopt($this->obj, CURLOPT_URL, $this->url);
		curl_setopt($this->obj, CURLOPT_PORT, $port);

		if ($this->post) {
			curl_setopt($this->obj, CURLOPT_POST, $this->post);
		}

		curl_setopt($this->obj, CURLOPT_TIMEOUT, $this->timeout);
		curl_setopt($this->obj, CURLOPT_CONNECTTIMEOUT, max(1, min(5, intval($this->timeout))));
		/* 响应体最多保留 4MiB：远端返回超大 JSON 时不再整包读入 FPM 内存。
		 * WRITEFUNCTION 截断保留前 4MiB，仍返回 chunk 长度让传输正常结束。 */
		$this->body = '';
		$cap = 4194304;
		curl_setopt($this->obj, CURLOPT_RETURNTRANSFER, false);
		curl_setopt($this->obj, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use ($cap) {
			$len = strlen($chunk);

			if (strlen($this->body) < $cap) {
				$this->body .= substr($chunk, 0, $cap - strlen($this->body));
			}

			return $len;
		});
		curl_setopt($this->obj, CURLOPT_FOLLOWLOCATION, false);

		if (defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
			curl_setopt($this->obj, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
			curl_setopt($this->obj, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
		}

		if ($is_https) {
			curl_setopt($this->obj, CURLOPT_SSL_VERIFYPEER, true);
			curl_setopt($this->obj, CURLOPT_SSL_VERIFYHOST, 2);
		}

		if ($this->param) {
			curl_setopt($this->obj, CURLOPT_POSTFIELDS, $this->param);
		}

		return true;
	}

	public function getError()
	{
		return $this->error;
	}

	public function call()
	{
		$exec_ok = curl_exec($this->obj);

		if ($exec_ok === false) {
			$this->error = 'curl: ' . curl_error($this->obj);
			// curl_close() 自 PHP 8.0 起为空操作、8.5 起已弃用；句柄随作用域释放。
			return false;
		}

		$this->result = $this->body;

		$http_code = intval(curl_getinfo($this->obj, CURLINFO_HTTP_CODE));
		$this->error = '';

		if ($http_code >= 400) {
			$this->error = 'HTTP ' . $http_code;
			return false;
		}

		$json = json_decode($this->result, true);

		if (!is_array($json)) {
			$this->error = 'invalid json response';
			return false;
		}

		return $json;
	}
}

?>
