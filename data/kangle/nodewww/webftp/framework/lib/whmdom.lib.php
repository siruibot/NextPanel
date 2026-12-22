<?php
/* 与 whm.lib.php 同口径：未指定超时时默认 60 秒，防止远端失联永久占死 FPM worker。 */
if (!defined('EP_WHM_DEFAULT_TIMEOUT')) {
	define('EP_WHM_DEFAULT_TIMEOUT', 60);
}

class WhmdomCall
{
	private $callName = '';
	private $package = '';
	private $params = array();

	public function __construct($package, $callName)
	{
		$this->package = $package;
		$this->callName = $callName;
	}

	/* 兼容旧式显式调用：类名是 WhmdomCall，旧方法名不会被 PHP 当作构造函数，
	 * 历史上 `new WhmdomCall(...)` 得到的 callName/package 恒为空。 */
	public function WhmCall($package, $callName)
	{
		$this->__construct($package, $callName);
	}

	public function addParam($name, $value)
	{
		/* 参数最终经 urlencode() 拼进请求体：数组/对象在 PHP 8 抛 TypeError，
		 * 统一降级为空串，与 WhmCall::addParam() 同口径。 */
		if (!is_scalar($value)) {
			$value = '';
		}

		$this->params[$name] = $value;
	}

	public function getCallName()
	{
		return $this->callName;
	}

	public function buildUrl()
	{
		$url = $this->package . '?whm_call=' . $this->callName;
		return $url;
	}

	public function buildPostData()
	{
		$url = '';

		foreach ($this->params as $name => $val) {
			if ($url != '') {
				$url .= '&';
			}

			if (!is_scalar($val)) {
				$val = '';
			}

			$url .= $name . '=' . urlencode($val);
		}

		return $url;
	}
}

class WhmdomResult
{
	public $status = '';
	private $result = array();

	public function add($name, $value)
	{
		$this->result[$name][] = $value;
	}

	public function get($name, $index = 0)
	{
		// 缺失节点不能直接取下标的到 false 上，PHP 8 会先报 Undefined key
		// 再对非数组执行 count()/下标访问。
		if (!isset($this->result[$name]) || !isset($this->result[$name][$index])) {
			return false;
		}

		return $this->result[$name][$index];
	}

	public function getAll($name)
	{
		return isset($this->result[$name]) ? $this->result[$name] : array();
	}

	public function getCode()
	{
		return intval($this->status);
	}
}

class WhmdomClient
{
	public $auth = '';
	public $whm_url = '';
	public $err_msg = '';
	private $result;

	public function setAuth($user, $password)
	{
		$this->auth = 'Basic ' . base64_encode($user . ':' . $password);
	}

	public function setUrl($url)
	{
		$this->whm_url = $url;
	}

	public function call(WhmCall $call, $tmo = 0)
	{
		$this->result = array();
		$opts = array(
			'http' => array(
				'method' => WHM_CALL_METHOD,
				'header' => 'Authorization: ' . str_replace(array("\r", "\n"), '', strval($this->auth)) . "\r\n",
				/* 与 whm.lib.php 一致：WHM 管理端口请求携带 Basic 凭据，
				 * 节点被控/中间人返回 30x 到外部地址时，PHP 流封装不保证
				 * 跨主机剥离 Authorization，关闭跟随避免凭据外泄。 */
				'follow_location' => 0,
				'max_redirects' => 3,
			),
			'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
		);

		if (WHM_CALL_METHOD == 'POST') {
			$opts['http']['content'] = $call->buildPostData();
		}

		if (!is_numeric($tmo) || intval($tmo) <= 0) {
			$tmo = EP_WHM_DEFAULT_TIMEOUT;
		}

		$opts['http']['timeout'] = intval($tmo);
		$url = $this->whm_url . $call->buildUrl();

		if (WHM_CALL_METHOD != 'POST') {
			$url .= '&' . $call->buildPostData();
		}

		// 响应体最多读取 32MiB：异常/被控节点返回超大 XML 时不再整包读入内存。
		$msg = @file_get_contents($url, false, stream_context_create($opts), 0, 33554432);

		if ($msg === FALSE) {
			$this->err_msg = 'cann\'t connect to host';
			return false;
		}

		$whm = new DOMDocument();

		/* LIBXML_NONET：禁止解析外部 DTD/实体时发起任何网络请求（XXE/SSRF 纵深防御），
		 * 同时关闭 libxml 警告避免畸形响应污染面板日志与输出。 */
		if (!$whm->loadXML($msg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
			$this->err_msg = 'cann\'t parse whm xml';
			return false;
		}

		$result_node = $whm->getElementsByTagName('result')->item(0);

		/* 合法 XML 不一定带 <result>（例如网关返回的错误页），item(0) 为
		 * null 时直接 ->attributes 在 PHP 8 是致命错误。 */
		if (!$result_node) {
			$this->err_msg = 'no result node';
			return false;
		}

		$status_node = $result_node->attributes->getNamedItem('status');
		$status = $status_node ? $status_node->nodeValue : '';
		$nodes = $result_node->childNodes;
		$result = new WhmResult();
		$result->status = $status;
		$i = 0;

		while (true) {
			$node = $nodes->item($i);

			if (!$node) {
				break;
			}

			/* 先自增再判断：文本/空白节点不是元素，原实现在 continue 分支
			 * 不推进 $i，循环永远停在同一节点上（请求挂死）。 */
			++$i;

			if ($node->nodeType != 1) {
				continue;
			}

			$result->add($node->nodeName, $node->nodeValue);
		}

		return $result;
	}

	public function get($name, $index = 0)
	{
		/* 连接/解析失败时 result 为空或 null，缺节点也属常态：直接取下标会在
		 * PHP 8 触发 Undefined array key / count(null) TypeError。 */
		if (!is_array($this->result) || !isset($this->result[$name]) || !is_array($this->result[$name])) {
			return false;
		}

		$value = $this->result[$name];

		if (count($value) <= $index) {
			return false;
		}

		return $value[$index];
	}

	public function setParam($name, $value)
	{
	}

	public function getLastError()
	{
		return $this->err_msg;
	}
}

// whm.lib.php 已定义同名常量（POST）；同时加载两个库时重复 define 会告警。
if (!defined('WHM_CALL_METHOD')) {
	define('WHM_CALL_METHOD', 'GET');
}

?>