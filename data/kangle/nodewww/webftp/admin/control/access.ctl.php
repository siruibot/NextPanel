<?php
needRole('admin');
define('DENY_IP_TABLE', '!deny_ip_table');
define('DENY_FILTER_TABLE', '!deny_filter');
define('ACTION', 'table:!deny_filter');
define('BEGIN', 'BEGIN');
define('PROT', '80|443');
class AccessControl extends Control
{
	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
	}

	public function saveFile()
	{
		header('Content-Disposition: attachment; filename=filter.txt');
		header('Content-Type: application/octet-stream');
		$list = daocall('filter', 'listFilter', array());
		// DAO 失败返回 false，foreach(false) 在 PHP 8 告警且下载到空文件。
		$list = is_array($list) ? $list : array();

		foreach ($list as $key) {
			// 脏行（非数组/缺 value/非标量）跳过，避免导出下载时 strval(array) 告警。
			if (is_array($key) && isset($key['value']) && is_scalar($key['value'])) {
				echo strval($key['value']) . "\r\n";
			}
		}

		exit();
	}

	public function readFile()
	{
		$this->require_post();
		/* upfile[] 会让 tmp_name 变成数组，is_uploaded_file()/file() 在 PHP 8
		 * 直接抛 TypeError。先限定为字符串。 */
		if (!isset($_FILES['upfile']['tmp_name']) || !is_string($_FILES['upfile']['tmp_name'])
			|| !is_uploaded_file($_FILES['upfile']['tmp_name'])) {
			exit('非法的上传来源');
		}

		$upload_tmp = $_FILES['upfile']['tmp_name'];
		$upload_size = @filesize($upload_tmp);

		/* 限制导入体积与行数：file() 会把整文件读入内存，超大文件再经
		 * applyFilterChanges 拼成一条正则会同时耗尽 PHP 内存与 kangle 配置体积，
		 * 页面长时间占用 FPM worker。 */
		if ($upload_size === false || $upload_size > 2097152) {
			exit('导入失败：文件过大（最多 2MB）');
		}

		$lines = file($upload_tmp);

		if (!$lines) {
			exit('导入失败');
		}

		if (count($lines) > 20000) {
			exit('导入失败：文件行数过多（最多 20000 行）');
		}

		// 导入会重建访问链（WHM 调用可能耗时），只读会话：先释放文件会话锁。
		ep_session_release_lock();

		$values = array();
		$total = 0;

		foreach ($lines as $key) {
			$key = trim($key);

			/* 文件末尾换行/空行 trim 后为空串。空关键词会被 mergeKeyword 拼成
			 * `()|(kw)`，空分支匹配所有响应内容，过滤链会对全站生效；必须跳过。 */
			if ($key === '') {
				continue;
			}

			$values[] = $key;
			++$total;

			if ($total > 5000) {
				exit('导入失败：关键词数量过多（最多 5000 条）');
			}
		}

		if ($total === 0) {
			header('Location: ?c=access&a=filterFrom');
			exit();
		}

		// 建表/建链只需一次；批量写入并只重建一次过滤链，避免 O(N²) 次 WHM 调用。
		$this->filterr();

		/* 批量新增与链重建作为一个整体：全部写库成功后只重建一次链；任一步失败
		 * 回滚数据库并恢复旧链，不再出现前 N 条已生效、后续失败却提示部分成功。 */
		if ($this->applyFilterChanges($values)) {
			header('Location: ?c=access&a=filterFrom');
			exit();
		}

		$this->assign('msg', '导入失败：共 ' . $total . ' 条关键词未生效（数据库或访问链写入异常，已恢复原过滤规则）');
		$this->assign('jump_url', '?c=access&a=filterFrom');
		return $this->fetch('msg.html');
	}

	public function emptyFilter()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		// 清空关键字失败时原实现仍删除访问链并跳转，用户以为已清空，但旧关键字
		// 仍在库中，下次编辑会重建过滤链；delData 返回 0 表示本来就没有记录，不算失败。
		if (daocall('filter', 'clear') === false) {
			$this->assign('msg', '清空失败：过滤关键字删除异常');
			return $this->fetch('msg.html');
		}

		$access = new Access(null, 'response');
		$access->emptyTable(BEGIN);
		$access->emptyTable(DENY_FILTER_TABLE);

		if (!$access->delTable(DENY_FILTER_TABLE)) {
			$this->assign('msg', '清空失败');
			return $this->fetch('msg.html');
		}

		header('Location: ?c=access&a=filterFrom');
		exit();
	}

	public function startFilter()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$access = new Access(null, 'response');
		$chain = $access->findChain(BEGIN, DENY_FILTER_TABLE);
		$status = intval(ep_request_str('status'));

		switch ($status) {
		case 0:
			// 原实现忽略删链结果：删除失败仍跳回列表，用户以为已关闭，
			// 过滤链实际仍在生效、继续拦截响应。
			if (!$access->delChainByName(BEGIN, DENY_FILTER_TABLE)) {
				$this->assign('msg', '关闭过滤失败：访问链删除异常');
				return $this->fetch('msg.html');
			}

			header('Location: ?c=access&a=filterFrom');
			exit();
		case 1:
			if ($chain == false) {
				if (!$access->addTable(DENY_FILTER_TABLE)) {
					$this->assign('msg', '开启过滤失败：过滤表创建异常');
					return $this->fetch('msg.html');
				}

				$models['acl_self_ports'] = array('v' => PROT, 'split'=>'|');

				// 原实现忽略 addChain 结果，链未写入仍跳回列表，过滤实际未开启。
				if (!$access->addChain(BEGIN, array('action' => ACTION, 'name' => DENY_FILTER_TABLE), $models)) {
					$this->assign('msg', '开启过滤失败：访问链写入异常');
					return $this->fetch('msg.html');
				}

				header('Location: ?c=access&a=filterFrom');
				exit();
			}
		default:
			header('Location: ?c=access&a=filterFrom');
			exit();
		}
	}

	private function insertResponse($filter)
	{
		/* 空关键词入库后 mergeKeyword 会拼出 `()|(kw)`：空分支匹配任意响应，
		 * 过滤链等于对全站生效。空串/纯空白直接拒绝，不写库也不重建链。 */
		$filter = is_string($filter) ? $filter : '';

		if (trim($filter) === '') {
			return false;
		}

		// 原实现忽略关键字入库与访问链写入结果，addfilter 仍跳回列表：用户以为
		// 关键字已添加，实际库/链未变，过滤规则不生效。
		return $this->applyFilterChanges(array($filter));
	}

	/**
	 * 新增关键词并重建过滤链：去重、单事务写库、只重建一次链。
	 *
	 * 原 readFile() 对每一行都调用 insertResponse()：写入 1 条 → 查全表 →
	 * 重建整条过滤链（每行 2 次 WHM 调用，且链内容/正则随行数线性增长），
	 * N 行即 N 次全表查询 + 2N 次 WHM 调用、传输字符串总量 O(N²)，大文件导入
	 * 直接超时并长时间占住 kangle 配置写入。现改为一次去重批量写入 + 单次
	 * 重建（1 次 mergeKeyword、1 次 delChain、1 次 addChain）。
	 *
	 * 数据库写入成功但链重建失败时，先恢复旧关键词表再用旧关键词恢复原链，
	 * 避免“返回失败但关键词已入库、过滤链却被删空”的静默失效。
	 *
	 * @param array $values 待新增关键词（可含重复/空白/前后空格）
	 * @return bool
	 */
	private function applyFilterChanges($values)
	{
		if (!is_array($values)) {
			return false;
		}

		if (count($values) > 5000) {
			return false;
		}

		$old_rows = daocall('filter', 'listFilter', array());

		if (!is_array($old_rows)) {
			return false;
		}

		$old_values = array();
		$existing = array();

		foreach ($old_rows as $row) {
			if (!is_array($row) || !isset($row['value']) || !is_string($row['value'])) {
				continue;
			}

			$v = trim($row['value']);

			if ($v === '') {
				continue;
			}

			$old_values[] = $v;
			$existing[$v] = true;
		}

		$add = array();

		foreach ($values as $value) {
			if (!is_string($value)) {
				continue;
			}

			$v = trim($value);

			if ($v === '' || isset($existing[$v])) {
				continue;
			}

			$existing[$v] = true;
			$add[] = $v;
		}

		// 全部为空或已存在：幂等成功，不重复写库也不额外调用 WHM。
		if (count($add) === 0) {
			return true;
		}

		if (!daocall('filter', 'addMany', array($add))) {
			return false;
		}

		if ($this->writeFilterChain(array_merge($old_values, $add))) {
			return true;
		}

		/* 链写入失败：先恢复数据库旧值，再用旧关键词恢复原链（失败恢复本身也
		 * 是尽力而为，但至少不会让已报失败的新关键词残留在库中）。 */
		daocall('filter', 'replaceAll', array($old_values));
		$this->writeFilterChain($old_values);
		return false;
	}

	/**
	 * 用给定关键词集合重建响应过滤链（单次 delChain + addChain）。
	 *
	 * @param array $values 已去重/去空的关键词列表
	 * @return bool
	 */
	private function writeFilterChain($values)
	{
		$access = new Access(null, 'response');

		if (count($values) === 0) {
			// 旧状态没有关键词：只需确保链不存在，绝不能写入空 content（匹配全部）。
			$access->delChain(DENY_FILTER_TABLE, 0);
			return true;
		}

		$keyword = array();

		foreach ($values as $value) {
			$keyword[] = array('value' => $value);
		}

		$content = apicall('utils', 'mergeKeyword', array($keyword));

		/* 合并失败/空内容绝不能写入 mark_content：空 content 在 kangle 中
		 * 匹配所有 text/* 响应，等于把整站文本内容清空。 */
		if (!is_string($content) || trim($content) === '') {
			return false;
		}

		$arr = array('action' => 'deny');
		$models['acl_header'] = array('header' => 'content-type', 'val' => 'text/*', 'regex' => 1);
		$models['mark_content'] = array('content' => $content, 'charset' => 'utf-8');
		$access->delChain(DENY_FILTER_TABLE, 0);
		return (bool) $access->addChain(DENY_FILTER_TABLE, $arr, $models);
	}

	public function addfilter()
	{
		$this->require_post();
		// 重建过滤链需多次调用本机 WHM，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$this->filterr();
		$filter = ep_request_str('filter', '', null, false);
		$filter = trim($filter, '(');
		$filter = trim($filter, ')');

		/* 空关键词会被拼成匹配全部内容的空分支；显式拒绝并给出可读提示，
		 * 而不是落到通用的「数据库或访问链写入异常」。 */
		if (trim($filter) === '') {
			$this->assign('msg', '关键词不能为空');
			return $this->fetch('msg.html');
		}

		if (!$this->insertResponse($filter)) {
			$this->assign('msg', '添加过滤关键字失败：数据库或访问链写入异常');
			return $this->fetch('msg.html');
		}

		header('Location: ?c=access&a=filterFrom');
		exit();
	}

	public function filterFrom()
	{
		// 读取过滤链需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$access = new Access(null, 'response');
		$keywords = daocall('filter', 'listFilter', array());
		$keywords = is_array($keywords) ? $keywords : array();
		$keyword = apicall('utils', 'mergeKeyword', array($keywords));
		$chain = $access->findChain(BEGIN, DENY_FILTER_TABLE);
		// 链不存在时模板仍引用 $name，未初始化会告警并输出空值。
		$name = '';

		if ($chain) {
			foreach ($chain->children() as $ch) {
				if (!empty($ch['name'])) {
					$name = $ch['name'];
				}
			}
		}

		$this->assign('key', $keyword);
		$this->assign('name', $name);
		return $this->fetch('filter/filter.html');
	}

	private function filterr()
	{
		$access = new Access(null, 'response');
		$tables = $access->listTable();
		// 内核表列表读取失败返回 false，foreach(false) 在 PHP 8 告警。
		$tables = is_array($tables) ? $tables : array();
		$table_finded = false;

		foreach ($tables as $table) {
			if ($table == DENY_FILTER_TABLE) {
				$table_finded = true;
				break;
			}
		}

		if (!$table_finded) {
			if (!$access->addTable(DENY_FILTER_TABLE)) {
				exit('不能增加表');
			}

			$models['acl_self_ports'] = array('v' => PROT, 'split'=>'|');

			if (!$access->addChain(BEGIN, array('action' => ACTION, 'name' => DENY_FILTER_TABLE), $models)) {
				exit('不能增加链');
			}
		}
	}

	public function ip()
	{
		// 建表/读取 IP 封禁链需等待 WHM 返回（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$access = new Access();
		$tables = $access->listTable();
		$tables = is_array($tables) ? $tables : array();
		$table_finded = false;
		// 首次进入（表刚建好）不会走 else 分支，$ips 未初始化会让模板遍历告警。
		$ips = array();

		foreach ($tables as $table) {
			if ($table == DENY_IP_TABLE) {
				$table_finded = true;
				break;
			}
		}

		if (!$table_finded) {
			if (!$access->addTable(DENY_IP_TABLE)) {
				exit('不能增加表');
			}

			if (!$access->addChain('BEGIN', array('action' => 'table:' . DENY_IP_TABLE, 'name' => DENY_IP_TABLE))) {
				exit('不能增加链');
			}
		}
		else {
			$result = $access->listChain(DENY_IP_TABLE, 1);
			$id = 0;
			// 列表读取失败返回 false，直接 ->children() 会在 PHP 8 整页 500。

			if ($result) {
				foreach ($result->children() as $chain) {
					$ips[] = array('expire' => $chain['expire'], 'ip' => (string) $chain->children(), 'id' => $id++);
				}
			}
		}

		// 无论表是否刚创建都要赋值，模板可能直接遍历 $ips。
		$this->assign('ips', $ips);
		return $this->fetch('access/ip.html');
	}

	public function addip()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$ip = ep_request_str('ip');

		// ACL 目标是 kangle 的源地址表，必须只接受合法 IP / CIDR；
		// 否则任意文本会原样进入访问控制配置，既可能破坏解析也可能误封。
		if (!$this->validIpOrCidr($ip)) {
			$this->_tpl->assign('msg', 'IP 地址格式不正确（示例：192.168.0.1 或 192.168.0.1/24）');
			return $this->fetch('msg.html');
		}

		$arr['begin_sub_form'] = 'acl_src';
		$arr['ip'] = $ip;
		$arr['end_sub_form'] = 1;
		$life_time = intval(ep_request_str('life_time'));

		if (0 < $life_time) {
			$arr['expire'] = time() + $life_time * 60;
		}

		$arr['action'] = 'deny';
		$access = new Access();

		// 原实现忽略 addChain 结果直接跳回列表：链写入失败时该 IP 并未被封禁，
		// 用户却以为已生效。
		if (!$access->addChain(DENY_IP_TABLE, $arr)) {
			$this->_tpl->assign('msg', '添加 IP 封禁失败：访问链写入异常');
			return $this->fetch('msg.html');
		}

		header('Location: ?c=access&a=ip');
		exit();
	}

	/**
	 * 校验单个 IP 或 CIDR（IPv4 / IPv6）
	 *
	 * @param string $ip
	 * @return bool
	 */
	private function validIpOrCidr($ip)
	{
		if ($ip === '') {
			return false;
		}

		$parts = explode('/', $ip);

		if (count($parts) > 2 || !filter_var($parts[0], FILTER_VALIDATE_IP)) {
			return false;
		}

		if (count($parts) === 2) {
			if (!preg_match('/^[0-9]{1,3}$/', $parts[1])) {
				return false;
			}

			$max = strpos($parts[0], ':') !== false ? 128 : 32;

			if (intval($parts[1]) > $max) {
				return false;
			}
		}

		return true;
	}

	public function delip()
	{
		$this->require_post();
		// 访问控制/站点配置变更会调用 WHM 或远端（慢动作），只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$access = new Access();
		$id = intval(ep_request_str('id'));

		if (!$access->delChain(DENY_IP_TABLE, $id)) {
			$this->_tpl->assign('msg', '删除失败!');
			return $this->fetch('msg.html');
		}

		header('Location: ?c=access&a=ip');
		exit();
	}
}

?>