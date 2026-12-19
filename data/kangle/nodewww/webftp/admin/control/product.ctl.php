<?php
needRole('admin');
class ProductControl extends Control
{
	public function __construct()
	{
		parent::__construct();
	}

	public function __destruct()
	{
		parent::__destruct();
	}

	public function test()
	{
		$this->require_post();
		// shell 自检需执行外部进程（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		apicall('shell', 'check_flow', array());
	}

	public function sellForm()
	{
		if (getRole('admin') == '') {
			return '您还没有登录，请先登录';
		}

		$edit = ep_request_str('edit');

		if ($edit) {
			$vhost = daocall('vhost', 'getVhost', array(ep_request_str('name'), null));
			$this->assign('vhost', $vhost);
			$this->assign('edit', 1);
			/* 站点不存在/查询失败返回 false，直接取 product_id 在 PHP 8 告警。 */
			$product_id = (is_array($vhost) && isset($vhost['product_id'])) ? $vhost['product_id'] : '';
		}
		else {
			$product_id = ep_request_str('product_id');
			// sell.html 读取 $edit 判断当前是否编辑态；新增时未赋值会告警。
			$this->assign('edit', 0);
		}

		$products = daocall('product', 'getProducts');

		if (!$edit) {
			$setting = daocall('setting', 'getAll', array());
			$this->_tpl->assign('setting', $setting);
		}

		$this->assign('product_id', $product_id);
		$this->assign('products', $products);
		$this->_tpl->assign('modules', modlist());
		return $this->fetch('vhostproduct/sell.html');
	}

	public function check()
	{
		$product_type = ep_request_str('product_type');
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$name = ep_request_str('name');
		$this->_tpl->assign('product_type', $product_type);
		$this->_tpl->assign('param', $name);
		// 非 vhost 类型不进入分支：不初始化 $result 时 PHP 8 会对未定义变量告警。
		$result = false;

		switch ($product_type) {
		case 'vhost':
			$result = daocall('vhost', 'check', array($name));
			break;
		}

		if ($result) {
			$this->_tpl->assign('result', 1);
		}
		else {
			$this->_tpl->assign('result', 0);
		}

		$this->_tpl->display('product/product_check_result.html');
		exit();
	}

	/**
	 * 开通站点的控制入口
	 */
	public function sell()
	{
		$this->require_post();
		// 开通/修改站点需建库建目录并重载引擎（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$_REQUEST['double_name_as_error'] = 1;
		$name = ep_request_str('name');

		if (!$name) {
			return $this->displayMyMsg('账号不能为空');
		}

		$msg = apicall('vhost', 'addVhost', array($_REQUEST));
		$is_edit = intval(ep_request_str('edit')) === 1;

		/* 严格用 !== true 判定成功：原实现 $msg != true 在 $msg 为非空错误字符串时
		 * 会被 PHP 弱比较转成 false，把失败提示误报为「创建网站成功」；false 直接
		 * 拼接则只剩「失败 」丢掉操作名。 */
		if ($msg !== true) {
			if (is_string($msg) && $msg !== '') {
				$msg = $msg;
			}
			else {
				$msg = ($is_edit ? '修改网站' : '创建网站') . '失败';
			}

			if (isset($GLOBALS['last_error']) && $GLOBALS['last_error']) {
				$msg .= '：' . $GLOBALS['last_error'];
			}
		}
		else {
			$msg = ($is_edit ? '修改网站' : '创建网站') . '成功';
		}

		return $this->displayMyMsg($msg);
	}

	public function syncCdn()
	{
		$this->require_post();
		// 触发 CDN 同步需等待远端/计划任务写入（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		notice_cdn_changed(ep_request_str('name'));
	}

	private function displayMyMsg($msg)
	{
		$this->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}

	/**
	 * 
	 * Enter description here ...
	 */
	public function addExpireTime()
	{
		$this->require_post();
		needRole('admin');
		$user = getRole('admin');
		$product_type = ep_request_str('product_type') ?: 'vhost';
		$product = apicall('product', 'newProduct', array('vhost'));

		if (!is_object($product) || !method_exists($product, 'addExpireTime')) {
			exit('延时失败：产品类型不可用');
		}

		if ($product->addExpireTime(ep_request_str('name'), ep_request_str('month'))) {
			exit('延时成功');
		}

		exit('延时失败');
	}

	/**
	 * @deprecated 未使用
	 * Enter description here ...
	 */
	public function upgrade()
	{
		$this->require_post();
		needRole('admin');
		$user = getRole('admin');
		/* newProduct() 按传入类型拼类名并 new：空类型会实例化抽象类 Product，
		 * 任意未知类型则命中不存在的类，两者都是未捕获的 Error（整页 500）。
		 * 该动作历史上只服务 vhost 产品，这里收敛为固定类型并兜底。 */
		$product_type = 'vhost';

		try {
			$product = apicall('product', 'newProduct', array($product_type));
		}
		catch (Throwable $e) {
			$product = false;
		}

		$ok = is_object($product) && method_exists($product, 'upgrade')
			&& $product->upgrade($user, ep_request_str('name'), ep_request_str('product_id'));

		if ($ok) {
			$this->_tpl->assign('msg', '升级成功');
		}
		else {
			$this->_tpl->assign('msg', '升级失败');
		}

		return $this->_tpl->fetch('msg.html');
	}

	/**
	 * @deprecated 暂停使用
	 * Enter description here ...
	 */
	public function syncProductAllVhost()
	{
		$this->require_post();
		// 批量重建全部站点可能耗时较长，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		set_time_limit(0);
		$product_id = intval(ep_request_str('product_id'));
		$product_info = daocall('product', 'getProduct', array($product_id));
		$vhosts = daocall('vhost', 'getAllVhostByProduct_id', array($product_id));

		if (!is_array($vhosts) || count($vhosts) === 0) {
			exit('该产品没有被使用,不需要重建');
		}

		foreach ($vhosts as $vh) {
			echo '请等待，正在同步中...';

			if (!daocall('vhost', 'updateVhost', array($vh['name'], $product_info))) {
				// 原实现失败后仍继续打印「同步成功」，同一行前后矛盾，管理员会
				// 误以为该站点已按新产品重建。失败时单独输出并跳过成功提示。
				echo $vh['name'] . '更新数据失败<br>';
				continue;
			}

			echo $vh['name'] . '同步成功<br>';
		}

		echo '同步完成，<a href=\'?c=vhostproduct&a=pageListProduct\'>返回</a>';
		exit();
	}

	public function left()
	{
	}
}

?>