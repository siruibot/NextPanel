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
	private $overflow = false;

	public function __construct($url, $port = null, $post = 1, $timeout = 15)
	{
		$this->url = is_string($url) ? trim($url) : '';

		/* 端口/超时全部归一化：非数字/越界值在 PHP 8 传入 curl_setopt 会抛
		 * TypeError；timeout=0 更会让 libcurl 无限等待，永久占死一个 FPM worker。 */
		$port_int = is_numeric($port) ? intval($port) : 0;
		$this->port = ($port_int >= 1 && $port_int <= 65535) ? $port_int : null;
		$this->post = intval($post);
		$timeout = is_numeric($timeout) ? intval($timeout) : 15;

		if ($timeout > 300) {
			$timeout = 300;
		}
		elseif ($timeout < 1) {
			$timeout = 15;
		}

		$this->timeout = $timeout;
	}

	public function getObj()
	{
		return $this->obj;
	}

	public function addParam($key, $value)
	{
		if (!$this->obj) {
			$this->error = 'curl not initialized';
			return false;
		}

		return curl_setopt($this->obj, $key, $value);
	}

	public function init()
	{
		/* 仅允许 http/https 且必须有主机名：file://、gopher:// 等协议即使在
		 * CURLOPT_PROTOCOLS 里被再次限制，也应在这里 fail-fast 并给出明确错误。 */
		$scheme = strtolower(strval(parse_url($this->url, PHP_URL_SCHEME)));
		$host = parse_url($this->url, PHP_URL_HOST);

		if (!in_array($scheme, array('http', 'https'), true) || !is_string($host) || $host === '') {
			$this->error = 'unsupported or invalid url (http/https only)';
			return false;
		}

		$this->obj = curl_init($this->url);

		if ($this->obj === false) {
			$this->error = 'curl_init failed';
			return false;
		}

		$port = $this->port;
		$is_https = ($scheme === 'https');

		if ($port === null) {
			/* URL 自带 :port 时优先取 URL 端口：无条件按 scheme 写 80/443 会
			 * 通过 CURLOPT_PORT 覆盖显式端口，把 http://host:8080 连到 80。 */
			$url_port = parse_url($this->url, PHP_URL_PORT);

			if (is_int($url_port) && $url_port >= 1 && $url_port <= 65535) {
				$port = $url_port;
			}
			else {
				$port = $is_https ? 443 : 80;
			}
		}

		curl_setopt($this->obj, CURLOPT_URL, $this->url);
		curl_setopt($this->obj, CURLOPT_PORT, $port);

		if ($this->post) {
			curl_setopt($this->obj, CURLOPT_POST, $this->post);
		}

		curl_setopt($this->obj, CURLOPT_TIMEOUT, $this->timeout);
		curl_setopt($this->obj, CURLOPT_CONNECTTIMEOUT, max(1, min(5, intval($this->timeout))));

		/* 不用 SIGALRM 实现超时：多线程/信号被占用的运行环境下信号超时可能被
		 * 打断或无法触发，NOSIGNAL 让 libcurl 用 poll 计时，超时更可靠。 */
		if (defined('CURLOPT_NOSIGNAL')) {
			curl_setopt($this->obj, CURLOPT_NOSIGNAL, true);
		}

		/* 响应体最多保留 4MiB：远端返回超大 JSON 时不再整包读入 FPM 内存。
		 * WRITEFUNCTION 截断保留前 4MiB 并标记 overflow，call() 按失败关闭处理，
		 * 绝不把截断后的半截 JSON 继续交给业务解析。 */
		$this->body = '';
		$this->overflow = false;
		$cap = 4194304;
		curl_setopt($this->obj, CURLOPT_RETURNTRANSFER, false);
		curl_setopt($this->obj, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use ($cap) {
			$len = strlen($chunk);
			$room = $cap - strlen($this->body);

			if ($room <= 0) {
				$this->overflow = true;
			}
			else {
				$this->body .= substr($chunk, 0, $room);

				if ($len > $room) {
					$this->overflow = true;
				}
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
		if (!$this->obj) {
			$this->error = 'curl not initialized';
			return false;
		}

		$exec_ok = curl_exec($this->obj);

		if ($exec_ok === false) {
			$this->error = 'curl: ' . curl_error($this->obj);
			// curl_close() 自 PHP 8.0 起为空操作、8.5 起已弃用；句柄随作用域释放。
			return false;
		}

		if ($this->overflow) {
			$this->error = 'response exceeds 4194304 bytes';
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
