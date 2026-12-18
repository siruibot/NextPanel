<?php
/**
 * 证书分发任务删除（CerttaskDAO::delTask）事务与返回值回归（可靠性 / 一致性）。
 *
 * 原实现先删任务再删日志、两步各自自动提交：日志删除失败时任务已消失但调用方
 * 收到 false（界面提示删除失败，重试又报任务不存在，日志残留成孤儿）。现放入
 * 单事务，任一步失败整体回滚并返回 false；事务不可用时按真实结果返回。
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
require_once $web . '/framework/dao/certtask.dao.php';

class DelTaskProbeDAO extends CerttaskDAO
{
	public $calls = array();
	public $begin_mode = 'ok';
	public $commit_mode = 'ok';
	public $del_ok = true;
	public $logs_ok = true;

	public function reset()
	{
		$this->calls = array();
		$this->begin_mode = 'ok';
		$this->commit_mode = 'ok';
		$this->del_ok = true;
		$this->logs_ok = true;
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

	public function delTaskLogs($task_id)
	{
		$this->calls[] = 'delLogs:' . intval($task_id);
		return $this->logs_ok;
	}
}

$pass = 0;
$fail = 0;
function deltask_check($label, $actual, $expected = true)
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

$dao = new DelTaskProbeDAO();
deltask_check('CerttaskDAO 提供 delTask()', method_exists($dao, 'delTask'));

if (method_exists($dao, 'delTask')) {
	$dao->reset();
	$ret = $dao->delTask(0);
	deltask_check('非法 id 返回 false 且无任何调用',
		$ret === false && count($dao->calls) === 0);

	$dao->reset();
	$ret = $dao->delTask(7);
	deltask_check('删除成功返回 true 且顺序为 begin→del→delLogs→commit',
		$ret === true
		&& $dao->calls === array('begin', 'del', 'delLogs:7', 'commit'));

	$dao->reset();
	$dao->del_ok = false;
	$ret = $dao->delTask(7);
	deltask_check('任务删除失败返回 false、跳过日志并回滚',
		$ret === false && $dao->calls === array('begin', 'del', 'rollback'));

	$dao->reset();
	$dao->logs_ok = false;
	$ret = $dao->delTask(7);
	deltask_check('日志删除失败返回 false 并整体回滚',
		$ret === false && $dao->calls === array('begin', 'del', 'delLogs:7', 'rollback'));

	$dao->reset();
	$dao->commit_mode = 'false';
	$ret = $dao->delTask(7);
	deltask_check('提交失败返回 false 并回滚',
		$ret === false
		&& $dao->calls === array('begin', 'del', 'delLogs:7', 'commit', 'rollback'));

	$dao->reset();
	$dao->commit_mode = 'throw';
	$ret = $dao->delTask(7);
	deltask_check('提交抛异常安全返回 false 并回滚',
		$ret === false
		&& $dao->calls === array('begin', 'del', 'delLogs:7', 'commit', 'rollback'));

	$dao->reset();
	$dao->begin_mode = 'false';
	$ret = $dao->delTask(7);
	deltask_check('事务不可用仍完成两步删除并返回 true',
		$ret === true && $dao->calls === array('begin', 'del', 'delLogs:7'));

	$dao->reset();
	$dao->begin_mode = 'false';
	$dao->logs_ok = false;
	$ret = $dao->delTask(7);
	deltask_check('事务不可用且日志删除失败返回 false',
		$ret === false && $dao->calls === array('begin', 'del', 'delLogs:7'));

	$dao->reset();
	$dao->begin_mode = 'throw';
	$ret = $dao->delTask(7);
	deltask_check('开启事务抛异常退回两步执行并返回 true',
		$ret === true && $dao->calls === array('begin', 'del', 'delLogs:7'));
}

$src = (string) @file_get_contents($web . '/framework/dao/certtask.dao.php');
deltask_check('delTask 源文件包含事务回滚与真实结果返回',
	strpos($src, 'public function delTask($id)') !== false
	&& strpos($src, "\$this->delTaskLogs(\$id) === false") !== false
	&& strpos($src, '$this->rollback();') !== false);

printf("\nPHP certtask_deltask_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
