<?php
needRole('vhost');
define('BEGIN', 'BEGIN');
define('CACHE_TABLE', '!cache_control');
define('ACTION', 'table:!cache_control');
class CacheControl extends Control
{
	/**
	 * 缓存优先模式默认缓存的静态资源后缀（对齐 CDNBEST：开启缓存即自动缓存
	 * 静态文件，默认 3600 秒）。html 不放入默认集合：动态页面一旦被默认缓存，
	 * 用户很难第一时间发现内容不更新；需要缓存 html 时按规则显式添加。
	 */
	const DEFAULT_STATIC_EXTS = 'jpg|jpeg|png|gif|bmp|webp|svg|ico|css|js|woff|woff2|ttf|otf|eot|mp4|mp3|flv|txt|xml|pdf';

	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	private function cacheGetChain(&$file, &$url, &$header)
	{
		$this->cacheAddTable();
		$result = $this->access->listChain(CACHE_TABLE, 1);
		$id = 0;

		if ($result) {
			foreach ($result->children() as $k => $chain) {
				foreach ($chain->children() as $key => $ch) {
					/* kangle 把缓存条件写在元素属性里（acl_header 的 val、
					 * acl_url 的 url、acl_file_ext 的 v），原实现统一用
					 * (string)$ch 取文本，属性节点没有文本，列表里条件值恒为空。 */
					switch ($key) {
					case 'acl_header':
						$header[$id]['name'] = 'header';
						$header[$id]['val'] = (string) $ch['val'];
						break;

					case 'acl_url':
						$header[$id]['name'] = 'url';
						$header[$id]['val'] = (string) $ch['url'];
						break;

					case 'acl_file_ext':
						$header[$id]['name'] = 'file_ext';
						$header[$id]['val'] = (string) $ch['v'];
						break;

					case 'mark_cache_control':
						$header[$id]['max_age'] = (string) $ch['max_age'];
						$header[$id]['static'] = (string) $ch['static'];
						break;
					}
				}

				if (isset($header[$id])) {
					$header[$id]['id'] = $id;
				}

				++$id;
			}
		}
	}

	public function cacheFrom()
	{
		// 读取缓存链需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		/* 引用参数必须先初始化：没有缓存链时 $header 保持 null，
		 * 模板 foreach 未赋值变量会产生 PHP 8 告警。 */
		$file = array();
		$url = array();
		$header = array();
		$this->cacheGetChain($file, $url, $header);
		if ($file && 0 < count($file)) {
			$this->_tpl->assign('file', $file);
		}

		if ($url && 0 < count($url)) {
			$this->_tpl->assign('url', $url);
		}

		$this->_tpl->assign('header', $header);

		if ($this->access->findChain(BEGIN, CACHE_TABLE)) {
			$this->_tpl->assign('at', 1);
		}

		return $this->_tpl->fetch('cache/cachefrom.html');
	}

	/**
	 * ajax
	 * Enter description here ...
	 */
	public function cacheAdd()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$mode = ep_request_str('mode');
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$cache_value = ep_request_str('cache_value');

		if ($cache_value == '') {
			exit('值不能为空');
		}

		/* 这些值会经 Access/WhmCall 写进站点根下由 kangle（root）加载的 access.xml。
		 * 真实 kangle 3.5.21.16 把 acl_file_ext 的 v 以「元素文本」原样落盘
		 * （<acl_file_ext split='|'>V</acl_file_ext>），不转义 < > &；
		 * v 里带 </acl_file_ext></chain><chain action='proxy'> 即可闭合当前节点、
		 * 注入代理链，把节点回源指向 127.0.0.1 或内网服务。acl_url / acl_header
		 * 走 CDATA（由 Access 的 ]]> 终止符检查兜底），只有文件后缀是裸文本，
		 * 因此在这里按「后缀字符 + | 分隔符」白名单收口。 */
		switch ($mode) {
		case 'content-type':
			$mode = 'header';
			$acl_mode = array('header' => 'content-Type', 'val' => $cache_value, 'regex' => 1);
			break;

		case 'url':
			$mode = 'url';
			$acl_mode = array('url' => $cache_value);
			break;

		case 'file_ext':
			$mode = 'file_ext';
			$cache_value = $this->filterCacheValue($cache_value);

			if ($cache_value === '') {
				exit('文件后缀不合法：只能包含字母、数字与 . _ + ~ -，多个后缀用 | 分隔');
			}

			$acl_mode = array('v' => $cache_value);
			break;

		default:
			exit('error');
		}

		/* max_age/static 会作为 mark_cache_control 的 XML 属性值写入 access.xml：
		 * kangle 对单引号属性值不做转义，允许引号/尖括号即可闭合属性注入其它
		 * 节点；这里按数字与 0/1 收口（空值回落默认 3600）。 */
		$max_age = ep_request_str('max_age');

		if ($max_age === '') {
			$max_age = '3600';
		}

		if (!preg_match('/^\d{1,9}$/', $max_age)) {
			exit('缓存时长不合法');
		}

		$static = ep_request_str('static') === '1' ? '1' : '0';

		/* 表不存在时 addChain 必然失败；直接接口调用（未先打开列表页）也能
		 * 自建表，避免返回含糊的「失败」或在开启流程里留下无效挂载。 */
		if (!$this->cacheAddTable()) {
			exit('增加失败：不能创建缓存规则表');
		}

		$arr['action'] = 'continue';
		$modeles['acl_' . $mode] = $acl_mode;
		$modeles['mark_cache_control'] = array('max_age' => $max_age, 'static' => $static);

		if ($this->access->addChain(CACHE_TABLE, $arr, $modeles)) {
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}

		exit('失败');
	}

	/**
	 * 收敛文件后缀规则值。
	 *
	 * 后缀会作为 acl_file_ext 的元素文本原样写入 kangle 配置，只接受后缀字符
	 * （字母数字与 . _ + ~ -）及 | 分隔符；空串表示不合法，调用方必须拒绝。
	 *
	 * @param mixed $value
	 * @return string
	 */
	private function filterCacheValue($value)
	{
		$value = trim(strval($value));

		return preg_match('/^[A-Za-z0-9._+~-]{1,32}(?:\|[A-Za-z0-9._+~-]{1,32})*$/', $value) ? $value : '';
	}

	public function cacheCheckOn()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$status = intval(ep_request_str('status'));

		if ($status === 2) {
			// 原实现忽略删链结果直接提示成功：删除失败时缓存链仍挂在 BEGIN 上，
			// 用户以为已关闭，实际仍在按旧规则缓存响应。
			if (!$this->access->delChainByName(BEGIN, CACHE_TABLE)) {
				exit('关闭失败：访问链删除异常');
			}

			exit('成功');
		}

		/* 只接受 1/2：原实现除 2 外一律按开启处理，status=0 或非法值反而会把
		 * 缓存打开，前端/接口语义完全相反。 */
		if ($status !== 1) {
			exit('参数错误');
		}

		/* 顺序：建表 → 写默认静态规则 → 挂 BEGIN。原实现先挂 BEGIN 再建默认规则，
		 * 后者失败时站点已挂上空规则表（接口报失败但访问链残留无效引用）。 */
		if (!$this->cacheAddTable()) {
			exit('开启失败：不能增加表');
		}

		if (!$this->cacheAddDefaultRule(true)) {
			exit('开启失败：默认静态缓存规则写入失败');
		}

		// addChain 失败（表不存在 / 写配置失败）时原实现仍提示「成功」，
		// 缓存实际未启用。同步到其它节点的结果不作判据：单机部署下
		// updateVhostSyncseq 本就会返回 false。
		if (!$this->cacheAddChain()) {
			exit('开启失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function cacheDel()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$id = intval(ep_request_str('id'));

		if ($this->access->delChain(CACHE_TABLE, $id)) {
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}

		exit('删除失败');
	}

	/**
	 * 在BEGIN表里启用,增加链
	 * Enter description here ...
	 */
	private function cacheAddChain()
	{
		if ($this->access->findChain(BEGIN, CACHE_TABLE)) {
			return true;
		}

		$arr = array('action' => ACTION, 'name' => CACHE_TABLE);
		return $this->access->addChain(BEGIN, $arr);
	}

	/**
	 * 规则为空时写入默认静态缓存规则（CDNBEST 缓存优先：常见静态资源 3600 秒）。
	 * 已有任意规则时不改动，避免覆盖用户配置。
	 */
	private function cacheAddDefaultRule($table_ready = false)
	{
		if (!$table_ready && !$this->cacheAddTable()) {
			return false;
		}

		$result = $this->access->listChain(CACHE_TABLE, 1);

		if ($result && count($result->children()) > 0) {
			return true;
		}

		$arr = array('action' => 'continue');
		$models = array(
			// split='|' 明确按竖线拆分多个后缀，不依赖内核默认值。
			'acl_file_ext' => array('v' => self::DEFAULT_STATIC_EXTS, 'split' => '|', 'icase' => 1),
			'mark_cache_control' => array('max_age' => '3600', 'static' => '1'),
		);

		return $this->access->addChain(CACHE_TABLE, $arr, $models);
	}

	/**
	 * 创建表
	 * Enter description here ...
	 */
	private function cacheAddTable()
	{
		$tables = $this->access->listTable();
		$table_finded = false;

		if (is_array($tables)) {
			foreach ($tables as $table) {
				/* listTable() 返回 SimpleXMLElement 节点，按字符串比对。 */
				if ((string) $table === CACHE_TABLE) {
					$table_finded = true;
					break;
				}
			}
		}

		if (!$table_finded) {
			/* 严格布尔：原实现失败返回 show_msg 渲染后的 HTML 字符串（恒为真），
			 * 调用方忽略返回值时误以为建表成功继续写链。 */
			return (bool) $this->access->addTable(CACHE_TABLE);
		}

		return true;
	}

	private function show_msg($msg)
	{
		$msg = is_scalar($msg) ? strval($msg) : '操作失败，请重试';
		$this->_tpl->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}
}

?>
