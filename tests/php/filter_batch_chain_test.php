<?php
/**
 * 响应过滤关键词批量化 / 链失败恢复 / DAO 事务回归（安全 / 可靠性 / 高并发 / 低负载）。
 *
 * 1) access.ctl.php readFile() 原逐行调用 insertResponse()：每行 1 次全表查询 +
 *    2 次 WHM 调用，N 行 O(N²) 链字符串构建，导入大文件会超时并占住配置写入。
 *    现 applyFilterChanges() 去重后单次 addMany 写库，只重建一次过滤链。
 * 2) 原 insertResponse() 先 delChain 再 addChain，addChain 失败时旧过滤链已被删空
 *    且新关键词已入库。现链失败恢复旧关键词表（replaceAll）并用旧关键词恢复旧链。
 * 3) FilterDAO 新增 addMany()/replaceAll()：单事务批量写入/整体替换，任一步失败
 *    整体回滚，避免逐条自动提交放大 SQLite 写锁与 WAL sync。
 */
if (!defined('DBPRE')) {
	define('DBPRE', '');
}
error_reporting(E_ALL & ~E_USER_NOTICE);

$web = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp';

if (!function_exists('needRole')) {
	function needRole($role)
	{
	}
}
if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}
if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
	}
}
if (!function_exists('filterParam')) {
	function filterParam($value, $type = null)
	{
		return $value;
	}
}
if (!class_exists('Control')) {
	class Control
	{
		public function __construct()
		{
		}
	}
}

$GLOBALS['fb_rows'] = array();
$GLOBALS['fb_add_ok'] = true;
$GLOBALS['fb_added'] = array();
$GLOBALS['fb_replaced'] = array();
$GLOBALS['fb_calls'] = array();
$GLOBALS['fb_merge_calls'] = 0;
$GLOBALS['fb_chains'] = array();
$GLOBALS['fb_chain_calls'] = 0;
$GLOBALS['fb_chains_ok'] = true;
$GLOBALS['fb_fail_add_chain_at'] = 0;

class Access
{
	public function __construct($vh = null, $access = 'request')
	{
	}

	public function delChain($table, $id)
	{
		$GLOBALS['fb_calls'][] = 'delChain:' . $table . ':' . $id;
		return true;
	}

	public function addChain($table, $arr, $models = null)
	{
		++$GLOBALS['fb_chain_calls'];
		$GLOBALS['fb_calls'][] = 'addChain:' . $table;
		$GLOBALS['fb_chains'][] = isset($models['mark_content']['content'])
			? $models['mark_content']['content'] : null;

		if ($GLOBALS['fb_fail_add_chain_at'] === $GLOBALS['fb_chain_calls']) {
			return false;
		}

		return $GLOBALS['fb_chains_ok'];
	}
}

function daocall($mod, $func, $args = array())
{
	$GLOBALS['fb_calls'][] = 'dao:' . $mod . ':' . $func;

	if ($mod !== 'filter') {
		return true;
	}

	switch ($func) {
		case 'listFilter':
			return $GLOBALS['fb_rows'];

		case 'addMany':
			$GLOBALS['fb_added'][] = $args[0];

			if (!$GLOBALS['fb_add_ok']) {
				return false;
			}

			foreach ($args[0] as $v) {
				$GLOBALS['fb_rows'][] = array('value' => $v);
			}

			return true;

		case 'replaceAll':
			$GLOBALS['fb_replaced'][] = $args[0];

			if (!$GLOBALS['fb_replace_ok']) {
				return false;
			}

			$GLOBALS['fb_rows'] = array();

			foreach ($args[0] as $v) {
				$GLOBALS['fb_rows'][] = array('value' => $v);
			}

			return true;
	}

	return true;
}

function apicall($mod, $func, $args = array())
{
	$GLOBALS['fb_calls'][] = 'api:' . $mod . ':' . $func;

	if ($mod === 'utils' && $func === 'mergeKeyword') {
		++$GLOBALS['fb_merge_calls'];
		$out = '';

		foreach ($args[0] as $row) {
			$out = '(' . $row['value'] . ')|' . $out;
		}

		return trim($out, '|');
	}

	return true;
}

require_once $web . '/admin/control/access.ctl.php';

$GLOBALS['fb_replace_ok'] = true;

$pass = 0;
$fail = 0;
function fb_check($label, $actual, $expected = true)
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

function fb_count($needle)
{
	$n = 0;

	foreach ($GLOBALS['fb_calls'] as $call) {
		if ($call === $needle) {
			++$n;
		}
	}

	return $n;
}

function fb_reset()
{
	$GLOBALS['fb_add_ok'] = true;
	$GLOBALS['fb_replace_ok'] = true;
	$GLOBALS['fb_added'] = array();
	$GLOBALS['fb_replaced'] = array();
	$GLOBALS['fb_calls'] = array();
	$GLOBALS['fb_merge_calls'] = 0;
	$GLOBALS['fb_chains'] = array();
	$GLOBALS['fb_chain_calls'] = 0;
	$GLOBALS['fb_chains_ok'] = true;
	$GLOBALS['fb_fail_add_chain_at'] = 0;
}

$ctl = new AccessControl();
$ref = new ReflectionObject($ctl);
$mApply = $ref->getMethod('applyFilterChanges');
$mInsert = $ref->getMethod('insertResponse');

// PHP 8.1+ 反射可直接调用私有方法；8.5 起 setAccessible() 已弃用。
if (PHP_VERSION_ID < 80100) {
	$mApply->setAccessible(true);
	$mInsert->setAccessible(true);
}

/* 1. 首次批量导入：去重/去空白/只写库一次/只重建一次链 */
fb_reset();
$GLOBALS['fb_rows'] = array();
$ret = $mApply->invoke($ctl, array('badword1', ' badword2 ', 'badword1', '', '   ', 'badword3', 'badword2'));
$added = isset($GLOBALS['fb_added'][0]) ? $GLOBALS['fb_added'][0] : null;
fb_check('批量导入去重后单次 addMany 写入',
	$ret === true && count($GLOBALS['fb_added']) === 1
	&& $added === array('badword1', 'badword2', 'badword3'));
fb_check('批量导入只调用一次 mergeKeyword',
	$GLOBALS['fb_merge_calls'] === 1);
fb_check('批量导入只执行一次 delChain + addChain',
	fb_count('delChain:!deny_filter:0') === 1
	&& fb_count('addChain:!deny_filter') === 1);
$content = isset($GLOBALS['fb_chains'][0]) ? $GLOBALS['fb_chains'][0] : '';
fb_check('过滤链内容包含全部去重关键词',
	is_string($content) && strpos($content, '(badword1)') !== false
	&& strpos($content, '(badword2)') !== false
	&& strpos($content, '(badword3)') !== false);

/* 2. 已有旧关键词时合并旧值 + 新值重建 */
fb_reset();
$GLOBALS['fb_rows'] = array(array('value' => 'old1'), array('value' => 'old2'));
$ret = $mApply->invoke($ctl, array('old2', 'new1', 'new2'));
$added = isset($GLOBALS['fb_added'][0]) ? $GLOBALS['fb_added'][0] : null;
fb_check('已有旧关键词仅追加新增项',
	$ret === true && $added === array('new1', 'new2')
	&& fb_count('addChain:!deny_filter') === 1);
$content = isset($GLOBALS['fb_chains'][0]) ? $GLOBALS['fb_chains'][0] : '';
fb_check('重建链包含旧值与新值',
	is_string($content) && strpos($content, '(old1)') !== false
	&& strpos($content, '(old2)') !== false
	&& strpos($content, '(new1)') !== false
	&& strpos($content, '(new2)') !== false);

/* 3. 全部重复/空白：幂等成功，不写库不调用 WHM */
fb_reset();
$GLOBALS['fb_rows'] = array(array('value' => 'dup'));
$ret = $mApply->invoke($ctl, array('dup', ' dup ', ''));
fb_check('重复关键词幂等成功且零写库/零 WHM 调用',
	$ret === true && count($GLOBALS['fb_added']) === 0
	&& $GLOBALS['fb_merge_calls'] === 0 && $GLOBALS['fb_chain_calls'] === 0);

/* 4. 空关键词拒绝：insertResponse 空串直接 false；仅空白数组无副作用 */
fb_reset();
$ret1 = $mInsert->invoke($ctl, '   ');
$ret2 = $mApply->invoke($ctl, array('', '  '));
fb_check('空关键词不写库也不重建链',
	$ret1 === false && $ret2 === true
	&& count($GLOBALS['fb_added']) === 0 && $GLOBALS['fb_chain_calls'] === 0);

/* 5. 批量写库失败：不重建链、不误报成功 */
fb_reset();
$GLOBALS['fb_rows'] = array(array('value' => 'old1'));
$GLOBALS['fb_add_ok'] = false;
$ret = $mApply->invoke($ctl, array('new1'));
fb_check('addMany 失败返回 false 且不触碰过滤链',
	$ret === false && count($GLOBALS['fb_added']) === 1
	&& $GLOBALS['fb_merge_calls'] === 0 && $GLOBALS['fb_chain_calls'] === 0
	&& fb_count('dao:filter:replaceAll') === 0);

/* 6. 链重建失败：恢复旧关键词表并用旧关键词恢复原链 */
fb_reset();
$GLOBALS['fb_rows'] = array(array('value' => 'old1'));
$GLOBALS['fb_fail_add_chain_at'] = 1;
$ret = $mApply->invoke($ctl, array('new1'));
fb_check('链重建失败时事务回滚旧关键词并重建旧链',
	$ret === false
	&& isset($GLOBALS['fb_replaced'][0]) && $GLOBALS['fb_replaced'][0] === array('old1')
	&& $GLOBALS['fb_merge_calls'] === 2
	&& count($GLOBALS['fb_chains']) === 2
	&& strpos($GLOBALS['fb_chains'][0], '(new1)') !== false
	&& strpos($GLOBALS['fb_chains'][1], '(new1)') === false
	&& strpos($GLOBALS['fb_chains'][1], '(old1)') !== false);

/* 7. 旧关键词为空且链失败：恢复只删链，不写入空 content 链 */
fb_reset();
$GLOBALS['fb_rows'] = array();
$GLOBALS['fb_fail_add_chain_at'] = 1;
$ret = $mApply->invoke($ctl, array('new1'));
fb_check('无旧关键词时链失败恢复只删链不写空 content',
	$ret === false
	&& isset($GLOBALS['fb_replaced'][0]) && $GLOBALS['fb_replaced'][0] === array()
	&& count($GLOBALS['fb_chains']) === 1
	&& fb_count('delChain:!deny_filter:0') === 2);

/* 8. 单条 insertResponse 委托批量通道 */
fb_reset();
$GLOBALS['fb_rows'] = array();
$ret = $mInsert->invoke($ctl, 'singleword');
fb_check('单条 insertResponse 走批量/去重/单次重建通道',
	$ret === true && count($GLOBALS['fb_added']) === 1
	&& $GLOBALS['fb_added'][0] === array('singleword')
	&& $GLOBALS['fb_chain_calls'] === 1);

/* 9. FilterDAO 单事务批量写入与失败回滚 */
require_once $web . '/framework/dao.php';
require_once $web . '/framework/dao/filter.dao.php';

class FilterDaoProbe extends FilterDAO
{
	public $calls = array();
	public $begin_ok = true;
	public $commit_ok = true;
	public $del_ok = true;
	public $fail_insert_at = -1;
	private $insert_n = 0;

	public function resetProbe()
	{
		$this->calls = array();
		$this->begin_ok = true;
		$this->commit_ok = true;
		$this->del_ok = true;
		$this->fail_insert_at = -1;
		$this->insert_n = 0;
	}

	public function begin()
	{
		$this->calls[] = 'begin';
		return $this->begin_ok;
	}

	public function commit()
	{
		$this->calls[] = 'commit';
		return $this->commit_ok;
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

	public function insert($arr, $cmd = 'INSERT')
	{
		$i = $this->insert_n++;
		$this->calls[] = 'insert:' . $arr['value'];

		if ($i === $this->fail_insert_at) {
			return false;
		}

		return true;
	}
}

$dao = new FilterDaoProbe();

$dao->resetProbe();
$ret = $dao->addMany(array('kw1', 'kw2'));
fb_check('FilterDAO.addMany 单事务写入并提交',
	$ret === true && $dao->calls === array('begin', 'insert:kw1', 'insert:kw2', 'commit'));

$dao->resetProbe();
$dao->fail_insert_at = 1;
$ret = $dao->addMany(array('kw1', 'kw2', 'kw3'));
fb_check('FilterDAO.addMany 中途失败整体回滚',
	$ret === false && $dao->calls === array('begin', 'insert:kw1', 'insert:kw2', 'rollback'));

$dao->resetProbe();
$dao->commit_ok = false;
$ret = $dao->addMany(array('kw1', 'kw2'));
fb_check('FilterDAO.addMany 提交失败回滚',
	$ret === false && $dao->calls === array('begin', 'insert:kw1', 'insert:kw2', 'commit', 'rollback'));

$dao->resetProbe();
$dao->begin_ok = false;
$ret = $dao->addMany(array('kw1'));
fb_check('FilterDAO.addMany 事务无法开启时拒绝写入',
	$ret === false && $dao->calls === array('begin'));

$dao->resetProbe();
$ret = $dao->addMany(array('kw1', 123));
fb_check('FilterDAO.addMany 拒绝非字符串并回滚',
	$ret === false && $dao->calls === array('begin', 'insert:kw1', 'rollback'));

$dao->resetProbe();
$ret = $dao->replaceAll(array('old1', 'old2'));
fb_check('FilterDAO.replaceAll 单事务清空并恢复旧值',
	$ret === true && $dao->calls === array('begin', 'del', 'insert:old1', 'insert:old2', 'commit'));

$dao->resetProbe();
$dao->del_ok = false;
$ret = $dao->replaceAll(array('old1'));
fb_check('FilterDAO.replaceAll 清空失败回滚',
	$ret === false && $dao->calls === array('begin', 'del', 'rollback'));

$dao->resetProbe();
$ret = $dao->replaceAll(array());
fb_check('FilterDAO.replaceAll 空数组表示清空旧表',
	$ret === true && $dao->calls === array('begin', 'del', 'commit'));

printf("\nPHP filter_batch_chain_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);

?>
