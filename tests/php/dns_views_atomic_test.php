<?php
/**
 * DNS 线路原子替换与面板证书成对回滚回归（可靠性 / 一致性 / 可用性）。
 *
 * 1) ViewsDAO::viewsReplace()：原 syncViewAndIp() 先 viewsDel() 再逐条
 *    viewsAdd() 自动提交，中途写库失败会留下空表/半套线路，bindInit 随之
 *    生成残缺 named.conf。现要求整个 delete+逐条 insert+commit 在单事务内，
 *    任一步失败整体回滚并返回 false，事务无法开启时拒绝执行。
 * 2) DnssyncAPI 接线：syncViewAndIp() 改用 viewsReplace()，不再保留独立
 *    viewsDel()/viewsAdd() 调用。
 * 3) security.ctl.php ssl()：证书与私钥必须成对切换，失败逆序恢复旧文件。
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
require_once $web . '/framework/dao/views.dao.php';

class ViewsReplaceProbeDAO extends ViewsDAO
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

	public function viewsDel($name = null)
	{
		$this->calls[] = 'del';
		return $this->del_ok;
	}

	public function viewsAdd($arr)
	{
		$i = $this->add_idx++;
		$label = is_array($arr) && isset($arr['name']) ? strval($arr['name']) : strval($i);
		$this->calls[] = 'add:' . $label;

		if ($i === $this->add_throw_index) {
			throw new RuntimeException('add failed');
		}
		return $i === $this->add_fail_index ? false : true;
	}
}

$pass = 0;
$fail = 0;
function views_atomic_check($label, $actual, $expected = true)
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

$dao = new ViewsReplaceProbeDAO();
views_atomic_check('ViewsDAO 提供 viewsReplace()', method_exists($dao, 'viewsReplace'));

if (method_exists($dao, 'viewsReplace')) {
	$views3 = array(
		array('name' => 'v1', 'key' => 'k1'),
		array('name' => 'v2', 'key' => 'k2'),
		array('name' => 'v3', 'key' => 'k3'),
	);

	/* 1. 非数组直接拒绝，不产生任何事务/写入调用 */
	$dao->reset();
	views_atomic_check('非数组输入返回 false', $dao->viewsReplace('bad') === false);
	views_atomic_check('非数组输入不产生事务/写入调用', count($dao->calls) === 0);

	/* 2. 全部成功：单事务 begin→del→逐条 add→commit，不回滚 */
	$dao->reset();
	$ret = $dao->viewsReplace($views3);
	views_atomic_check('全部成功返回 true', $ret === true);
	views_atomic_check('成功路径调用顺序为 begin→del→逐条 add→commit',
		$dao->calls === array('begin', 'del', 'add:v1', 'add:v2', 'add:v3', 'commit'));
	views_atomic_check('成功路径不回滚',
		count(array_keys($dao->calls, 'rollback', true)) === 0);

	/* 3. 空列表：合法替换为「清空全部线路」，仍须事务化 */
	$dao->reset();
	$ret = $dao->viewsReplace(array());
	views_atomic_check('空列表返回 true', $ret === true);
	views_atomic_check('空列表调用顺序为 begin→del→commit',
		$dao->calls === array('begin', 'del', 'commit'));

	/* 4. 第二条 add 失败：立即停止、回滚且不提交、不继续第三条 */
	$dao->reset();
	$dao->add_fail_index = 1;
	$ret = $dao->viewsReplace($views3);
	views_atomic_check('中途 add 失败返回 false', $ret === false);
	views_atomic_check('中途 add 失败停止后续写入并回滚不提交',
		$dao->calls === array('begin', 'del', 'add:v1', 'add:v2', 'rollback'));

	/* 5. viewsDel 失败：不执行任何 add，回滚不提交 */
	$dao->reset();
	$dao->del_ok = false;
	$ret = $dao->viewsReplace($views3);
	views_atomic_check('删除旧线路失败返回 false', $ret === false);
	views_atomic_check('删除旧线路失败不写入新线路并回滚',
		$dao->calls === array('begin', 'del', 'rollback'));

	/* 6. begin 返回 false：拒绝执行，不删除旧线路 */
	$dao->reset();
	$dao->begin_mode = 'false';
	$ret = $dao->viewsReplace($views3);
	views_atomic_check('事务无法开启返回 false', $ret === false);
	views_atomic_check('事务无法开启时不删旧线路不写入不提交不回滚',
		$dao->calls === array('begin'));

	/* 7. begin 抛异常：安全返回 false */
	$dao->reset();
	$dao->begin_mode = 'throw';
	$ret = $dao->viewsReplace($views3);
	views_atomic_check('开启事务抛异常安全返回 false', $ret === false);
	views_atomic_check('开启事务抛异常后无残留调用',
		$dao->calls === array('begin'));

	/* 8. commit 返回 false：回滚并返回 false */
	$dao->reset();
	$dao->commit_mode = 'false';
	$ret = $dao->viewsReplace($views3);
	views_atomic_check('提交失败返回 false', $ret === false);
	views_atomic_check('提交失败后执行回滚',
		$dao->calls === array('begin', 'del', 'add:v1', 'add:v2', 'add:v3', 'commit', 'rollback'));

	/* 9. viewsAdd 抛异常：回滚并返回 false */
	$dao->reset();
	$dao->add_throw_index = 0;
	$ret = $dao->viewsReplace($views3);
	views_atomic_check('写入抛异常安全返回 false', $ret === false);
	views_atomic_check('写入抛异常后回滚且不提交',
		$dao->calls === array('begin', 'del', 'add:v1', 'rollback'));
}

/* 9b. viewsAddMany()：sync_init 批量导入线路的单事务原子写入 */
views_atomic_check('ViewsDAO 提供 viewsAddMany()', method_exists($dao, 'viewsAddMany'));

if (method_exists($dao, 'viewsAddMany')) {
	$views3 = array(
		array('name' => 'v1', 'key' => 'k1'),
		array('name' => 'v2', 'key' => 'k2'),
		array('name' => 'v3', 'key' => 'k3'),
	);

	$dao->reset();
	views_atomic_check('viewsAddMany 非数组返回 false', $dao->viewsAddMany('bad') === false);
	views_atomic_check('viewsAddMany 非数组不产生事务调用', count($dao->calls) === 0);

	$dao->reset();
	$ret = $dao->viewsAddMany(array());
	views_atomic_check('viewsAddMany 空列表返回 true', $ret === true);
	views_atomic_check('viewsAddMany 空列表不产生事务调用', count($dao->calls) === 0);

	$dao->reset();
	$ret = $dao->viewsAddMany($views3);
	views_atomic_check('viewsAddMany 全部成功返回 true', $ret === true);
	views_atomic_check('viewsAddMany 成功顺序为 begin→逐条 add→commit',
		$dao->calls === array('begin', 'add:v1', 'add:v2', 'add:v3', 'commit'));
	views_atomic_check('viewsAddMany 成功不回滚',
		count(array_keys($dao->calls, 'rollback', true)) === 0);

	$dao->reset();
	$dao->add_fail_index = 1;
	$ret = $dao->viewsAddMany($views3);
	views_atomic_check('viewsAddMany 中途失败返回 false', $ret === false);
	views_atomic_check('viewsAddMany 中途失败停止并回滚不提交',
		$dao->calls === array('begin', 'add:v1', 'add:v2', 'rollback'));

	$dao->reset();
	$dao->begin_mode = 'false';
	$ret = $dao->viewsAddMany($views3);
	views_atomic_check('viewsAddMany 事务无法开启返回 false',
		$ret === false && $dao->calls === array('begin'));

	$dao->reset();
	$dao->begin_mode = 'throw';
	$ret = $dao->viewsAddMany($views3);
	views_atomic_check('viewsAddMany 开启事务抛异常安全返回 false',
		$ret === false && $dao->calls === array('begin'));

	$dao->reset();
	$dao->commit_mode = 'false';
	$ret = $dao->viewsAddMany($views3);
	views_atomic_check('viewsAddMany 提交失败返回 false 并回滚',
		$ret === false
		&& $dao->calls === array('begin', 'add:v1', 'add:v2', 'add:v3', 'commit', 'rollback'));

	$dao->reset();
	$dao->add_throw_index = 0;
	$ret = $dao->viewsAddMany($views3);
	views_atomic_check('viewsAddMany 写入抛异常回滚且返回 false',
		$ret === false && $dao->calls === array('begin', 'add:v1', 'rollback'));

	$dao->reset();
	$ret = $dao->viewsAddMany(array(array('name' => 'ok'), 'not-array'));
	views_atomic_check('viewsAddMany 拒绝非数组元素并回滚',
		$ret === false && $dao->calls === array('begin', 'add:ok', 'rollback'));
}

$dnsctl = (string) @file_get_contents($web . '/api/control/dns.ctl.php');
views_atomic_check('sync_init 改调 viewsAddMany 单事务写入',
	strpos($dnsctl, "daocall('views', 'viewsAddMany', array(\$views))") !== false
	&& strpos($dnsctl, "daocall('views', 'viewsAdd', array(\$view))") === false);
views_atomic_check('sync_init 将 json_decode 的 stdClass 线路转数组',
	strpos($dnsctl, 'if (is_object($view))') !== false);

/* 10. DnssyncAPI 接线：改调 viewsReplace，不残留非事务的 del/add 调用 */
$dnssync = (string) @file_get_contents($web . '/framework/api/dnssync.api.php');
views_atomic_check('dnssync.api.php 调用 viewsReplace',
	strpos($dnssync, "daocall('views', 'viewsReplace', array(\$views))") !== false);
views_atomic_check('dnssync.api.php 不再调用 viewsDel/viewsAdd',
	strpos($dnssync, "daocall('views', 'viewsDel'") === false
	&& strpos($dnssync, "daocall('views', 'viewsAdd'") === false);
views_atomic_check('dnssync.api.php 原子替换失败有显式错误',
	strpos($dnssync, '数据库无法原子更新 view') !== false);

/* 11. security.ctl.php 证书/私钥成对切换与回滚接线 */
$sec = (string) @file_get_contents($web . '/admin/control/security.ctl.php');
views_atomic_check('security.ctl.php 使用随机备份名保存旧证书/私钥',
	strpos($sec, 'random_int(1000, 999999)') !== false
	&& strpos($sec, '$crt_bak') !== false
	&& strpos($sec, '$key_bak') !== false);
views_atomic_check('security.ctl.php 替换失败逆序恢复旧证书/私钥',
	strpos($sec, '@rename($crt_bak, $crtfile)') !== false
	&& strpos($sec, '@rename($key_bak, $keyfile)') !== false
	&& strpos($sec, '@unlink($crt_bak)') !== false
	&& strpos($sec, '@unlink($key_bak)') !== false);
views_atomic_check('security.ctl.php 替换失败提示已恢复原证书',
	strpos($sec, '已恢复原证书') !== false
	&& strpos($sec, '证书替换失败，请检查目录权限') === false);

printf("\nPHP dns_views_atomic_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
