<?php
/* 兜底默认超时（秒）：部分调用方未传 $tmo，原实现不设置 http.timeout，
 * 远端/本地 WHM 卡死时 file_get_contents() 会无限阻塞 FPM worker；
 * 慢操作仍可显式传 120/300 覆盖。 */
if (!defined('EP_WHM_DEFAULT_TIMEOUT')) {
	define('EP_WHM_DEFAULT_TIMEOUT', 60);
}

class WhmCall
{
	public $multi_param = false;
	private $url = '';
	private $callName = '';
	private $package = '';
	private $c = false;
	private $params = array();

	public function __construct($package, $callName)
	{
		$this->package = $package;
		$this->callName = $callName;
	}

	public function addParam($name, $value)
	{
		/* 参数最终会经 urlencode() 拼进请求体：数组/对象在 PHP 8 会抛
		 * TypeError。这里统一把非标量降级为空串，让所有调用方都不会因
		 * 误传数组而 500（调用方仍需自行决定是否跳过该参数）。 */
		if (!is_scalar($value)) {
			$value = '';
		}

		if ($name == 'c') {
			$this->c = true;
		}

		if ($this->multi_param) {
			if ($this->url != '') {
				$this->url .= '&';
			}

			$this->url .= $name . '=' . urlencode($value);
			return NULL;
		}

		$this->params[$name] = $value;
	}

	public function getCallName()
	{
		return $this->callName;
	}

	public function buildUrl()
	{
		return $this->package . '?whm_call=' . $this->callName;
	}

	public function buildEpanelUrl($skey)
	{
		/* 请求 ID = 10 位时间戳 + 随机串：
		 * 服务端据此做 5 分钟新鲜度校验与一次性判重（防重放），
		 * 时间戳同时参与签名，攻击者无法改写。随机部分用 CSPRNG，老环境回退。 */
		$r = time() . (function_exists('random_int') ? random_int(100000, 999999) : rand(100000, 999999));
		$src = $this->callName . $skey . $r;
		$s = md5($src);
		$url = $this->package . '?a=' . $this->callName . '&r=' . $r . '&s=' . $s;

		/* v2 签名：把控制器与全部业务参数纳入 HMAC。旧节点会忽略 s2、继续校验 s，
		 * 因此滚动升级期间新主控可以同时兼容新旧节点。 */
		$c = 'whm';
		$sig_params = $this->params;

		if (isset($sig_params['c'])) {
			$c = strval($sig_params['c']);
			unset($sig_params['c']);
		}
		elseif ($this->multi_param && $this->url !== '') {
			$extra = array();
			parse_str($this->url, $extra);

			if (isset($extra['c'])) {
				$c = strval($extra['c']);
				unset($extra['c']);
			}

			foreach ($extra as $k => $v) {
				if (is_scalar($v)) {
					$sig_params[$k] = strval($v);
				}
			}
		}

		if (function_exists('ep_api_sig2')) {
			$method = defined('WHM_CALL_METHOD') ? WHM_CALL_METHOD : 'POST';
			$s2 = ep_api_sig2($skey, $this->callName, $c, $r, $method, $sig_params);

			if ($s2 !== '') {
				$url .= '&s2=' . $s2;
			}
		}

		if (!$this->c) {
			$url .= '&c=whm';
		}

		return $url;
	}

	public function buildPostData()
	{
		$str = $this->url;

		foreach ($this->params as $name => $value) {
			if ($str != '') {
				$str .= '&';
			}

			$str .= $name . '=' . urlencode($value);
		}

		return $str;
	}
}

class WhmResult
{
	public $status = '';
	private $result = array();

	public function add($name, $value)
	{
		$this->result[$name][] = $value;
	}

	public function getJson($name, $index = 0)
	{
		$str = $this->get($name, $index);
		return json_decode($str, true);
	}

	public function get($name, $index = 0)
	{
		/* WHM 响应缺少该节点是常态（例如失败时只有 status），直接取下标会
		 * 在 PHP 8 触发 "Undefined array key" 告警并可能返回 null。 */
		if (!isset($this->result[$name]) || !is_array($this->result[$name])) {
			return false;
		}

		$value = $this->result[$name];

		if (count($value) <= $index) {
			return false;
		}

		return $value[$index];
	}

	public function getAll($name)
	{
		return isset($this->result[$name]) ? $this->result[$name] : array();
	}

	public function getCode()
	{
		return intval($this->status);
	}

	public function getResult()
	{
		return $this->result;
	}

	public function setResult($result)
	{
		$this->result = $result;
	}

	private function stdClassToArray($arr)
	{
		// 空结果时不能返回未定义变量：PHP 8 会告警，调用方按数组使用还会出错。
		$ar = array();

		foreach ($arr as $a) {
			$ar[] = (array) $a;
		}

		return $ar;
	}
}

class WhmClient
{
	public $auth = '';
	public $whm_url = '';
	public $err_msg = '';
	private $result;

	public function setSecurityKey($skey)
	{
		$this->auth = $skey;
	}

	public function setAuth($user, $password)
	{
		$this->auth = 'Basic ' . base64_encode($user . ':' . $password);
	}

	public function setUrl($url)
	{
		$this->whm_url = $url;
	}

	public function callEpanel(WhmCall $call, $tmo = 0)
	{
		$this->result = array();
		$opts = array(
			'http' => array(
				'method' => WHM_CALL_METHOD,
				'follow_location' => 1,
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
		$url = $this->whm_url . $call->buildEpanelUrl($this->auth);
		return $this->callWhm($call, $url, $opts);
	}

	public function call(WhmCall $call, $tmo = 0)
	{
		$this->result = array();
		$opts = array(
			'http' => array(
				'method' => WHM_CALL_METHOD,
				'header' => 'Authorization: ' . str_replace(array("\r", "\n"), '', strval($this->auth)) . "\r\n",
				'follow_location' => 1,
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
		/* 禁止跟随重定向：call() 会带 Authorization 头调用 WHM 管理端口，
		 * 若节点被攻陷/中间人返回 302 到外部地址，跟随跳转会把 Basic 凭据
		 * 发给第三方主机（PHP 流封装对 header 的处理不保证跨主机剥离）。
		 * kangle WHM 接口本身不返回 30x，关闭跟随无兼容性影响。 */
		$opts['http']['follow_location'] = 0;
		return $this->callWhm($call, $url, $opts);
	}

	public function get($name, $index = 0)
	{
		$value = isset($this->result[$name]) ? $this->result[$name] : false;

		if (!$value || !is_array($value)) {
			return false;
		}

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

	private function callWhm(WhmCall $call, $url, $opts)
	{
		if (WHM_CALL_METHOD != 'POST') {
			$url .= '&' . $call->buildPostData();
		}

		$msg = false;
		$status_line = '';
		$fp = @fopen($url, 'rb', false, stream_context_create($opts));

		if ($fp !== false) {
			$meta = stream_get_meta_data($fp);
			// 响应体最多读取 32MiB：被控/异常节点返回超大 XML 时不再整包读入内存。
			$msg = stream_get_contents($fp, 33554432);
			fclose($fp);

			/* 响应头从 stream 元数据读取（PHP 8.5 已弃用 $http_response_header）。
			 * 跟随重定向时 wrapper_data 可能含多段状态行：取最后一段，才能
			 * 正确识别最终响应的 401/403，而不是只看首个 301/302。 */
			if (isset($meta['wrapper_data']) && is_array($meta['wrapper_data'])) {
				foreach ($meta['wrapper_data'] as $hdr) {
					if (is_string($hdr) && preg_match('/^HTTP\/\d(?:\.\d)?\s+(\d{3})/', trim($hdr))) {
						$status_line = trim($hdr);
					}
				}
			}
		}

		if ($msg === FALSE) {
			/* 只记录节点根地址，不把 $url 拼进错误：URL 含 s/s2 签名参数，
			 * 会随 last_error 进入页面/日志造成不必要的信息暴露。 */
			$this->err_msg = 'cann\'t connect to host ' . $this->whm_url . "\n";
			setLastError($this->err_msg);
			return false;
		}

		// 识别 HTTP 401/403 等认证错误，便于上层给出准确提示
		if ($status_line !== '' && preg_match('/^HTTP\/\d(?:\.\d)?\s+(\d{3})/', $status_line, $m)) {
			$http_code = intval($m[1]);
			if ($http_code == 401 || $http_code == 403) {
				$this->err_msg = 'WHM authentication failed (' . $http_code . ')';
				setLastError($this->err_msg);
				return false;
			}
		}

		/* LIBXML_NONET + 关闭 libxml 错误输出：禁止 XML 响应触发外部 DTD/实体
		 * 网络访问（XXE/SSRF 纵深防御），畸形响应走下方 catch 降级而不刷日志。 */
		try {
			$xml = new SimpleXMLElement($msg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		}
		catch (Exception $e) {
			try {
				$msg = mb_convert_encoding($msg, 'UTF-8', 'GBK');
				$xml = new SimpleXMLElement($msg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
			}
			catch (Exception $e) {
				setLastError('callwhm error msg =' . $msg);
				return null;
			}
		}

		$result = new WhmResult();

		foreach ($xml->children() as $child) {
			if ($child->getName() == 'result') {
				$result->status = $child['status'];

				foreach ($child->children() as $node) {
					$result->add($node->getName(), $node[0]);
				}

				break;
			}
		}

		return $result;
	}
}

function parseWhmNode($result_node, $level)
{
	if (100 < $level) {
		return false;
	}

	$result = new WhmValue();
	$result->setName($result_node->nodeName);
	$nodes = $result_node->childNodes;
	$i = 0;

	while ($i < $nodes->length) {
		$node = $nodes->item($i);
		/* 下标必须先自增：XML 里的空白/文本节点 nodeType 不是 1，原实现
		 * 在这类节点上 continue 而不推进 $i，while 会原地空转把 PHP 进程
		 * 挂死（面板请求一直转圈直到超时）。 */
		++$i;

		if (!$node || $node->nodeType != 1) {
			continue;
		}

		$cn = $node->childNodes;
		if ($cn && (1 < $cn->length || $cn->length == 1 && $cn->item(0)->nodeType != 3)) {
			$value = parseWhmNode($node, $level + 1);
		}
		else {
			$value = new WhmValue();
			$value->setCharacter($node->nodeValue);
			$value->setName($node->nodeName);
		}

		$value->addDomAttribute($node->attributes);
		$result->add($value);
	}

	return $result;
}

define('WHM_CALL_METHOD', 'POST');
class WhmValue extends ArrayObject
{
	private $name;
	private $childs = array();

	public function children()
	{
		return $this->childs;
	}

	public function add($value)
	{
		$this->childs[] = $value;
	}

	#[\ReturnTypeWillChange]
	public function offsetGet($name)
	{
		// 子节点下标可能不存在（响应结构随 kangle 版本变化），直接取会
		// 触发 Undefined array key 告警并返回 null 给调用方。
		return isset($this->childs[$name]) ? $this->childs[$name] : null;
	}

	#[\ReturnTypeWillChange]
	public function count()
	{
		return count($this->childs);
	}

	public function setCharacter($character)
	{
		$this->childs[] = $character;
	}

	public function addDomAttribute($dom_attr)
	{
		$i = 0;

		while ($i < $dom_attr->length) {
			$node = $dom_attr->item($i);
			$this->childs[$node->name] = $node->value;
			++$i;
		}
	}

	public function __toString()
	{
		return isset($this->childs[0]) ? (string) $this->childs[0] : '';
	}

	public function getName()
	{
		return $this->name;
	}

	public function setName($name)
	{
		$this->name = $name;
	}
}

?>