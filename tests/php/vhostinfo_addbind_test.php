<?php
/**
 * 站点端口绑定重建（VhostinfoDAO::addBind）事务与返回值回归（可靠性 / 一致性）。
 *
 * 原实现先 delData 再逐条 addInfo 自动提交且没有 return：中途失败会留下缺失/
 * 半套端口绑定；cdnSlave 的 `if (!daocall('vhostinfo','addBind',...))` 更因
 * 恒收 null 而永远判定「写入站点端口失败」并把刚同步的整站信息删掉。
 * 现要求删除+重建在单事务内完成并返回 bool，事务不可用时按真实写入结果返回。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}

require_once $web . '/framework/dao.php';
require_once $web . '/framework/dao/vhostinfo.dao.php';

class AddBindProbeDAO extends VhostinfoDAO
{
	public $calls = array();
	public $begin_mode = 'ok';
	public $commit_mode = 'ok';
	public $del_ok = true;
	public $add_fail_index = -1;
	public $add_throw_index = -1;
	private $add_idx = 0;

	public function reset()
	{
		$this->calls = array();
		$this->begin_mode = 'ok';
		$this->commit_mode = 'ok';
		$this->del_ok = true;
		$this->add_fail_index = -1;
		$this->add_throw_index = -1;
		$this->add_idx = 0;
	}

	public function begin()
	{
		$this->calls[] = 'begin';

		if ($this->begin_mode === 'throw') {
			throw new RuntimeException('begin failed');
		}

		return $this->begin_mode === 'ok';
	}

	public function commit()
	{
		$this->calls[] = 'commit';

		if ($this->commit_mode === 'throw') {
			throw new RuntimeException('commit failed');
		}

		return $this->commit_mode === 'ok';
	}

	public function rollback()
	{
		$this->calls[] = 'rollback';
		return true;
	}

	public function delData($where)
	{
		$this->calls[] = 'del';
		return $this->del_ok;
	}

	public function addInfo($vhost, $name, $type, $value, $multi = true, $id = 1000)
	{
		$i = $this->add_idx++;
		$this->calls[] = 'add:' . $name;

		if ($i === $this->add_throw_index) {
			throw new RuntimeException('add failed');
		}

		return $i === $this->add_fail_index ? false : true;
	}
}

$pass = 0;
$fail = 0;
function addbind_check($label, $actual, $expected = true)
{
	global $pass, $fail;
	if ($actual === $expected) {
		++$pass;
		echo "[PASS] $label\n";
	}
	else {
		++$fail;
		echo '[FAIL] ' . $label . ' expected=' . var_export($expected, true)
			. ' actual=' . var_export($actual, true) . "\n";
	}
}

$dao = new AddBindProbeDAO();
addbind_check('VhostinfoDAO 提供 addBind()', method_exists($dao, 'addBind'));

if (method_exists($dao, 'addBind')) {
	/* 1. 单端口重建成功：单事务 begin→del→add→commit */
	$dao->reset();
	$ret = $dao->addBind('site1', '', '80');
	addbind_check('单端口重建返回 true', $ret === true);
	addbind_check('单端口重建顺序为 begin→del→add:!*:80→commit',
		$dao->calls === array('begin', 'del', 'add:!*:80', 'commit'));

	/* 2. 多端口 + 指定 IP：逐端口绑定并全部提交 */
	$dao->reset();
	$ret = $dao->addBind('site1', '1.2.3.4', '80, 443s');
	addbind_check('多端口重建返回 true', $ret === true);
	addbind_check('多端口绑定格式正确',
		$dao->calls === array('begin', 'del', 'add:!1.2.3.4:80', 'add:!1.2.3.4:443s', 'commit'));

	/* 3. 只给 IP 不给端口：沿用默认 80 */
	$dao->reset();
	$ret = $dao->addBind('site1', '1.2.3.4', '');
	addbind_check('仅 IP 绑定默认 80 端口',
		$ret === true && $dao->calls === array('begin', 'del', 'add:!1.2.3.4:80', 'commit'));

	/* 4. 清空绑定：只删旧记录并提交成功 */
	$dao->reset();
	$ret = $dao->addBind('site1', '', '');
	addbind_check('清空绑定返回 true 且只删除旧记录',
		$ret === true && $dao->calls === array('begin', 'del', 'commit'));

	/* 5. 第二条绑定失败：立即停止、整体回滚且不提交 */
	$dao->reset();
	$dao->add_fail_index = 1;
	$ret = $dao->addBind('site1', '', '80,443s');
	addbind_check('中途写入失败返回 false', $ret === false);
	addbind_check('中途写入失败停止并回滚不提交',
		$dao->calls === array('begin', 'del', 'add:!*:80', 'add:!*:443s', 'rollback'));

	/* 6. 删除旧绑定失败：不写入新绑定并回滚 */
	$dao->reset();
	$dao->del_ok = false;
	$ret = $dao->addBind('site1', '', '80');
	addbind_check('删除旧绑定失败返回 false 且不新增',
		$ret === false && $dao->calls === array('begin', 'del', 'rollback'));

	/* 7. 事务不可用：退回逐条执行并返回真实结果 */
	$dao->reset();
	$dao->begin_mode = 'false';
	$ret = $dao->addBind('site1', '', '80');
	addbind_check('事务不可用仍正确执行并返回 true',
		$ret === true && $dao->calls === array('begin', 'del', 'add:!*:80'));

	$dao->reset();
	$dao->begin_mode = 'false';
	$dao->add_fail_index = 0;
	$ret = $dao->addBind('site1', '', '80');
	addbind_check('事务不可用时写入失败返回 false',
		$ret === false && $dao->calls === array('begin', 'del', 'add:!*:80'));

	/* 8. begin/commit 异常：不致命，回滚并返回 false */
	$dao->reset();
	$dao->begin_mode = 'throw';
	$ret = $dao->addBind('site1', '', '80');
	addbind_check('begin 抛异常退回执行仍按写入结果返回',
		$ret === true && $dao->calls === array('begin', 'del', 'add:!*:80'));

	$dao->reset();
	$dao->commit_mode = 'false';
	$ret = $dao->addBind('site1', '', '80');
	addbind_check('提交失败返回 false 并回滚',
		$ret === false && $dao->calls === array('begin', 'del', 'add:!*:80', 'commit', 'rollback'));

	/* 9. addInfo 抛异常：回滚且返回 false */
	$dao->reset();
	$dao->add_throw_index = 0;
	$ret = $dao->addBind('site1', '', '80');
	addbind_check('写入抛异常回滚并返回 false',
		$ret === false && $dao->calls === array('begin', 'del', 'add:!*:80', 'rollback'));
}

/* 10. 调用方接线：cdnSlave 依赖 addBind 返回值判断端口写入成败 */
$dao_src = (string) @file_get_contents($web . '/framework/dao/vhostinfo.dao.php');
$slave = (string) @file_get_contents($web . '/framework/api/cdnSlave.api.php');
addbind_check('addBind 显式返回 bool 结果',
	strpos($dao_src, 'public function addBind($vhost, $ip, $port)') !== false
	&& strpos($dao_src, 'return $ok;') !== false);
addbind_check('cdnSlave 校验 addBind 返回值并在失败时回滚站点信息',
	strpos($slave, "daocall('vhostinfo', 'addBind'") !== false
	&& strpos($slave, '写入站点端口失败') !== false);

printf("\nPHP vhostinfo_addbind_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
