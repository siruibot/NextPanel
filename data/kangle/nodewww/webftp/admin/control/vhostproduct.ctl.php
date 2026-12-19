<?php
needRole('admin');
class VhostproductControl extends Control
{
	public function __construct()
	{
		parent::__construct();
	}

	public function __destruct()
	{
		parent::__destruct();
	}

	public function pageListProduct()
	{
		$page = intval(ep_request_str('page'));

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$count = 0;
		$list = daocall('product', 'pageListProduct', array($page, $page_count, &$count));
		// 查询失败返回 false：模板 foreach(false) 在 PHP 8 告警，统一降级空列表。
		$list = is_array($list) ? $list : array();
		/* count 为 0 时总页数保持 1，越界页夹到末页，避免 page 被回写成 0。 */
		$total_page = max(1, (int) ceil($count / $page_count));

		if ($page > $total_page) {
			$page = $total_page;
		}

		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('list', $list);

		$success = ep_request_str('success');

		if ($success !== '') {
			// 产品名会拼进成功提示并回显到页面：去掉可闭合 JS/HTML 上下文的字符，
			// 避免 `?success=add&name=</script><script>…` 这类反射型 XSS。
			$show_name = ep_strip_html_chars(ep_request_str('name'));
			switch ($success) {
			case 'add':
				$this->_tpl->assign('msg', '添加产品 ' . $show_name . ' 成功');
				break;

			case 'del':
				$this->_tpl->assign('msg', '删除产品 ' . $show_name . ' 成功');
				break;

			case 'edit':
				$this->_tpl->assign('msg', '修改产品 ' . $show_name . ' 成功');
				break;

			default:
				break;
			}

			$this->_tpl->assign('success', 1);
		}

		if (isset($_REQUEST['error']) && $_REQUEST['error'] && isset($_SESSION['last_error'])) {
			$this->_tpl->assign('msg', $_SESSION['last_error']);
		}

		return $this->_tpl->fetch('vhostproduct/pageListProduct.html');
	}

	public function refreshTemplete()
	{
		$this->require_post();
		// 刷新节点模板需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// name 来自请求：必须标量，否则会以数组进入 DAO 的字符串拼接。
		$name = ep_request_str('name');

		if ($name === '' || !apicall('whm', 'refreshTemplete', array($name))) {
			trigger_error('刷新模板失败');
		}

		/* 上游只留下刷新后展示模板的调用，方法体与视图均已不存在，
		 * 直接调用会 fatal。刷新后回到产品列表，避免白屏。 */
		header('Location: ?c=vhostproduct&a=pageListProduct');
		exit();
	}

	public function ajaxListSubTemplete()
	{
		// 读取节点模板列表需等待远端 WHM（超时 5s），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$node = ep_request_str('node');
		$tpl_name = ep_request_str('templete');
		$templete = apicall('nodes', 'listSubTemplete', array($node, $tpl_name));
		$templete = is_array($templete) ? $templete : array();
		header('Content-Type: application/json; charset=utf-8');
		/* 返回 JSON 列表：前端按 DOM 接口生成 <option>。旧实现把节点上的模板名
		 * 拼进 XML 再被前端写进 innerHTML，模板名里带引号或标签时会被当成
		 * HTML 执行，且 XML 属性转义一旦漏掉整段响应就解析失败。 */
		return json_encode(array(
			'code' => 0,
			'node' => $node,
			'items' => array_map('strval', array_values($templete)),
		));
	}

	public function ajaxListTemplete()
	{
		// 读取节点模板列表需等待远端 WHM（超时 5s），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$node = ep_request_str('node');
		$templete = apicall('nodes', 'listTemplete', array($node));
		$templete = is_array($templete) ? $templete : array();
		header('Content-Type: application/json; charset=utf-8');
		/* 同 ajaxListSubTemplete：统一 JSON，前端不再解析 XML。 */
		return json_encode(array(
			'code' => 0,
			'node' => $node,
			'items' => array_map('strval', array_values($templete)),
		));
	}

	public function ajaxCheckUser()
	{
		// 数组参数进 checkName 的 preg_match 会抛 TypeError；空值按不可用处理。
		$name = ep_request_str('name');

		if ($name === '' || apicall('vhost', 'checkName', array($name)) !== true) {
			exit('1');
		}

		exit('0');
	}

	public function editProductForm()
	{
		$vhostproduct = daocall('product', 'getProduct', array(intval(ep_request_str('id'))));

		if (!$vhostproduct) {
			// trigger_error 返回 true，原 return trigger_error(...) 会让调度层当成
			// 成功并输出空白页；失败分支应回到提示页。
			$this->_tpl->assign('msg', '不能找到该产品');
			return $this->_tpl->fetch('msg.html');
		}

		$this->_tpl->assign('vhost', $vhostproduct);
		$this->_tpl->assign('action', 'editProduct');
		$this->_tpl->assign('modules', modlist());
		return $this->_tpl->display('vhostproduct/addProduct.html');
	}

	public function addProductFrom()
	{
		$vhostproduct = array('product_name' => 'defaultProduct', 'web_quota' => 1000, 'db_quota' => 1000, 'domain' => 0 - 1, 'subdir' => '/wwwroot');
		$vhostproduct['htaccess'] = 1;
		$vhostproduct['ftp'] = 1;
		$vhostproduct['log_file'] = 1;
		$vhostproduct['access'] = 1;
		$vhostproduct['max_connect'] = 0;
		$vhostproduct['max_worker'] = 8;
		$webalizer = daocall('setting', 'get', array('webalizer'));
		$this->_tpl->assign('webalizer', $webalizer);
		$this->_tpl->assign('action', 'addProduct');
		$this->assign('vhost', $vhostproduct);
		$this->_tpl->assign('modules', modlist());

		if (ep_request_str('error') !== '') {
			// 新增失败时若 apicall 未写 last_error，上面的会话键就不会存在；
			// 直接读取在 PHP 8 告警，表单顶部还会显示一条空错误。
			// 错误文案会经 art.dialog 当 HTML 渲染，先做实体编码，避免其中
			// 混入产品名等用户输入时被当作标签执行。
			$msg = isset($_SESSION['last_error']) ? $_SESSION['last_error'] : '保存失败';
			$this->_tpl->assign('error', htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'));
		}

		return $this->_tpl->display('vhostproduct/addProduct.html');
	}

	public function addProduct()
	{
		$this->require_post();
		if (intval(ep_request_str('cdn')) == 1) {
			$_REQUEST['subdir_flag'] = 1;
			$_REQUEST['templete'] = 'html';
			$_REQUEST['web_quota'] = 0;
			$_REQUEST['db_quota'] = 0;
			$_REQUEST['max_worker'] = 0;
		}

		unset($_REQUEST['c']);
		unset($_REQUEST['a']);
		unset($_REQUEST['PHPSESSID']);
		$url = '?c=vhostproduct';
		unset($GLOBALS['last_error']);

		if (!apicall('vhostproduct', 'add', array($_REQUEST))) {
			// 上面刚 unset 了该全局，失败分支直接读取在 PHP 8 告警，
			// 且会把一条「Undefined array key」写进会话错误区。
			if (isset($GLOBALS['last_error']) && $GLOBALS['last_error']) {
				$_SESSION['last_error'] = $GLOBALS['last_error'];
			}

			$url .= '&a=addProductFrom&error=1';
		}
		else {
			$url .= '&a=pageListProduct&success=add&name=' . rawurlencode(ep_request_str('product_name'));
		}

		header('Location:' . $url);
		exit();
	}

	public function editProduct()
	{
		$this->require_post();
		if (intval(ep_request_str('cdn')) == 1) {
			$_REQUEST['subdir_flag'] = 1;
			$_REQUEST['templete'] = 'html';
			$_REQUEST['max_worker'] = 0;
			$_REQUEST['db_quota'] = 0;
		}

		if (!daocall('product', 'addProduct', array($_REQUEST, intval(ep_request_str('id'))))) {
			trigger_error('更新失败');
			return false;
		}

		return $this->pageListProduct();
	}

	public function delProduct()
	{
		$this->require_post();
		$productinfo = daocall('product', 'getProduct', array(intval(ep_request_str('id'))));

		if (!$productinfo) {
			trigger_error('没有该产品');
			return false;
		}

		// 低负载：只需知道是否有站点引用，用单条 SELECT COUNT(*) 代替取回该产品
		// 下全部站点完整行再 count()；查询失败返回 false 必须中止删除（不得当 0）。
		$ref_count = daocall('vhost', 'countVhostByProduct', array(intval(ep_request_str('id'))));

		if ($ref_count === false) {
			$_SESSION['last_error'] = '查询产品引用失败，已中止删除';
			header('Location:?c=vhostproduct&a=pageListProduct&error=1');
			exit();
		}

		if (0 < $ref_count) {
			$_SESSION['last_error'] = '该产品已有引用，不能删除,引用数 ' . $ref_count;
			header('Location:?c=vhostproduct&a=pageListProduct&error=1');
			exit();
		}

		if (!daocall('product', 'delProduct', array(intval(ep_request_str('id'))))) {
			$_SESSION['last_error'] = '删除失败';
			header('Location:?c=vhostproduct&a=pageListProduct&error=1');
			exit();
		}

		header('Location:?c=vhostproduct&a=pageListProduct&success=del&name=' . rawurlencode(strval($productinfo['product_name'])));
		exit();
	}

	public function left()
	{
		/* 管理端没有 user 控制器；原 dispatch('user','left') 每次请求都会触发
		 * 「文件不存在: admin/control/user.ctl.php」告警并直接中断输出。
		 * 该动作未被任何视图引用，保持空实现（与 product.ctl.php::left 一致）。 */
	}
}

?>