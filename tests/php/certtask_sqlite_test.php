<?php
// 只验证分发队列的本地状态，不调用外部节点。
$framework = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp/framework';
function load_lib($module) {}
require $framework . '/lib/db.lib.php';
require $framework . '/dao.php';
require $framework . '/dao/certtask.dao.php';
$dbs = ['vhs' => new PDO('sqlite::memory:')];
$dao = new CerttaskDAO();
function checkQueue($ok, $label) {
    if (!$ok) {
        throw new RuntimeException($label);
    }
    echo "[PASS] $label\n";
}
checkQueue($dao->getScanIndex() === [], '真实 SQLite 空表是可用的空快照');
$id = $dao->insertTask(['vhost'=>'sample', 'node'=>'edge', 'status'=>'pending', 'next_run'=>100]);
$pair = "sample\x1fedge";
$index = $dao->getScanIndex();
checkQueue(count($index) === 1 && $index[$pair]['status'] === 'pending', '新任务在下一次扫描可见');
checkQueue($id > 0 && count($dao->getDue(100)) === 1, '创建并查询到期任务');
checkQueue(!$dao->claimTask($id, 99) && $dao->claimTask($id, 100) && !$dao->claimTask($id, 101), '只允许按时领取一次');
$dao->updateTask($id, ['status'=>'failed', 'retry'=>1, 'next_run'=>200]);
$before = $dao->get($id);
$index = $dao->getScanIndex();
checkQueue($index[$pair]['status'] === 'failed' && $before === $dao->get($id), '只读扫描不改写退避中的任务或重试时间');
checkQueue(!$dao->claimTask($id, 199) && $dao->claimTask($id, 200), '失败后按计划重试');
foreach (['success', 'abandoned'] as $status) {
    $dao->updateTask($id, ['status' => $status, 'next_run' => 0]);
    checkQueue($dao->get($id)['status'] === $status && !$dao->getDue(300)
        && !$dao->claimTask($id, 300), "终态 $status 不再入队或领取");
}
checkQueue($dao->getScanIndex()[$pair]['status'] === 'abandoned', '扫描快照不复用过期终态');
$dao->addLog($id, 'info', '队列重试');
checkQueue($dao->getLogs($id)[0]['msg'] === '队列重试', '读取任务日志');
checkQueue($dao->delTask($id) && !$dao->get($id) && $dao->getLogs($id) === [], '任务及其日志一并删除');
checkQueue($dao->getScanIndex() === [], '删除最后一个任务后仍是空表而不是查询失败');

// Exercise two writers in a deterministic order, without a real worker or a sleep.
require $framework . '/api.php';
require $framework . '/api/certtask.api.php';
$taskApi = (new ReflectionClass('CerttaskAPI'))->newInstanceWithoutConstructor();
$beforeWrite = null;
$events = array();
function daocall($module, $method, $args = array()) {
    global $dao, $beforeWrite, $events;
    if ($module === 'manynode' && $method === 'get') return array();
    if ($module !== 'certtask') throw new RuntimeException('unexpected module: ' . $module);
    // Never send to a node in this fixture, even when testing the old implementation.
    if ($method === 'claimTask' && isset($GLOBALS['observedClaims'])) {
        $GLOBALS['observedClaims'][] = $args;
        return false;
    }
    if ($method === 'addLog') $events[] = $args[0];
    if ($method === 'updateTask' && $beforeWrite !== null) {
        $other = $beforeWrite;
        $beforeWrite = null;
        $other();
    }
    return $dao->$method(...$args);
}
$id = $dao->insertTask(['vhost'=>'sample', 'node'=>'edge', 'status'=>'pending', 'next_run'=>1, 'mtime'=>1]);
$beforeWrite = function () use ($dao, $id) {
    checkQueue($dao->claimTask($id, 100), 'worker claimed task before reset');
};
$reset = $taskApi->upsertTask('sample', 'edge', true);
checkQueue($beforeWrite === null && $reset === false && $dao->get($id)['status'] === 'running'
    && !$events && !$dao->claimTask($id, 100), 'stale reset preserves worker claim and emits no reset log');
$dao->updateTask($id, ['status'=>'failed', 'next_run'=>250, 'retry'=>1, 'mtime'=>50]);
$beforeWrite = function () use ($dao, $id) {
    $dao->updateTask($id, ['status'=>'failed', 'next_run'=>500, 'retry'=>2, 'mtime'=>51]);
};
$reset = $taskApi->upsertTask('sample', 'edge');
$current = $dao->get($id);
checkQueue($reset === false && $current['status'] === 'failed' && (int)$current['next_run'] === 500
    && (int)$current['retry'] === 2 && !$events, 'newer backoff wins even when status stays failed');
$beforeWrite = function () use ($dao, $id) {
    $dao->updateTask($id, ['next_run'=>700, 'retry'=>3, 'mtime'=>51]);
};
$reset = $taskApi->upsertTask('sample', 'edge');
$current = $dao->get($id);
checkQueue($reset === false && (int)$current['retry'] === 3 && (int)$current['next_run'] === 700
    && !$events, 'same-second backoff change is not lost');
checkQueue((int)$taskApi->upsertTask('sample', 'edge') === (int)$id && count($events) === 1,
    'current snapshot allows a genuine new event and logs it once');
$current = $dao->get($id);
checkQueue($current['status'] === 'pending' && (int)$current['retry'] === 0, 'new event resets retry');
checkQueue((int)$taskApi->upsertTask('sample', 'edge') === (int)$id && count($events) === 1,
    'debounced pending event does not log another reset');
$beforeWrite = function () use ($dao, $id) { $dao->delTask($id); };
checkQueue($taskApi->upsertTask('sample', 'edge', true) === false && !$dao->get($id)
    && count($events) === 1, 'deleted task is neither recreated nor logged as reset');

// Manual retry used to perform an unconditional reset after reading the task.
$observedClaims = array();
$events = array();
$id = $dao->insertTask(['vhost'=>'manual', 'node'=>'edge', 'status'=>'pending', 'next_run'=>1, 'mtime'=>1]);
$beforeWrite = function () use ($dao, $id) {
    checkQueue($dao->claimTask($id, 100), 'worker takes manual retry candidate first');
};
$ret = $taskApi->manualRetry($id);
checkQueue(!$ret['success'] && $dao->get($id)['status'] === 'running' && !$events && !$observedClaims,
    'stale manual retry cannot steal a live claim or append a reset log');
$dao->updateTask($id, ['status'=>'running', 'mtime'=>1]);
$beforeWrite = function () use ($dao, $id) {
    $dao->updateTask($id, ['status'=>'running', 'mtime'=>time()]);
};
$ret = $taskApi->manualRetry($id);
checkQueue(!$ret['success'] && $dao->get($id)['status'] === 'running' && !$events && !$observedClaims,
    'refreshed worker wins over a stale takeover');
$dao->updateTask($id, ['status'=>'running', 'mtime'=>1]);
$stale = $dao->get($id);
checkQueue($dao->updateTask($id, ['status'=>'pending'], $stale) === false,
    'ordinary change events cannot take over running tasks');
checkQueue($dao->updateTask($id, ['status'=>'pending'], $stale, 1) === false,
    'a running task exactly at the cutoff is not expired');
$ret = $taskApi->manualRetry($id);
checkQueue(!$ret['success'] && count($observedClaims) === 1 && count($events) === 1
    && $dao->get($id)['status'] === 'pending', 'unchanged expired worker can be reset and offered for claim');
checkQueue(isset($observedClaims[0][2]['id']) && (int)$observedClaims[0][2]['id'] === (int)$id
    && $observedClaims[0][2]['status'] === 'pending', 'manual execution checks the pending snapshot at claim time');
$observedClaims = array();
$events = array();
$dao->updateTask($id, ['status'=>'failed', 'mtime'=>100, 'retry'=>1, 'next_run'=>100]);
$beforeWrite = function () use ($dao, $id) {
    $dao->updateTask($id, ['retry'=>2, 'next_run'=>200]);
};
$ret = $taskApi->manualRetry($id);
$current = $dao->get($id);
checkQueue(!$ret['success'] && (int)$current['retry'] === 2 && (int)$current['next_run'] === 200
    && !$observedClaims && !$events, 'manual retry preserves same-second rescheduling');
$oldDue = $dao->getDue(300)[0];
$dao->updateTask($id, ['retry'=>3, 'next_run'=>250]);
checkQueue(!$dao->claimTask($id, 300, $oldDue) && $dao->get($id)['status'] === 'failed',
    'an outdated due list cannot consume a newer retry even after it becomes due');
$newDue = $dao->getDue(300)[0];
checkQueue(!$dao->claimTask($id, 249, $newDue) && $dao->claimTask($id, 300, $newDue)
    && !$dao->claimTask($id, 300, $newDue), 'fresh snapshot still respects time and single claim');
$dao->updateTask($id, ['status'=>'pending', 'mtime'=>300, 'retry'=>0, 'next_run'=>1]);
$line = $taskApi->runOnce();
checkQueue(count($observedClaims) === 1 && isset($observedClaims[0][2]['id'])
    && (int)$observedClaims[0][2]['id'] === (int)$id && strpos($line, 'unclaimed=1') !== false
    && strpos($line, 'deferred=') === false, 'cron passes the selected snapshot and separates claim misses');
$beforeWrite = function () use ($dao, $id) { $dao->delTask($id); };
$observedClaims = array();
$ret = $taskApi->manualRetry($id);
checkQueue(!$ret['success'] && !$dao->get($id) && !$events && !$observedClaims,
    'concurrent deletion causes neither a retry nor a log entry');

// Exercise result writeback with an expired worker, without contacting a node.
$id = $dao->insertTask(['vhost'=>'lease', 'node'=>'edge', 'status'=>'pending', 'next_run'=>10, 'mtime'=>5, 'retry'=>0]);
$pending = $dao->get($id);
checkQueue($dao->claimTask($id, 100, $pending), 'first worker owns the row');
$first = $dao->get($id);
checkQueue((int)$first['mtime'] === 100 && $dao->reclaimStuckRunning(101) === 1, 'reclaim exactly the expired attempt');
checkQueue(!$dao->finishClaim($id, ['status'=>'success'], $first), 'expired worker cannot undo recovery');
$recovered = $dao->get($id);
checkQueue($dao->claimTask($id, 200, $recovered), 'new worker takes recovered row');
$second = $dao->get($id);
foreach (['success', 'failed', 'abandoned'] as $outcome) {
    checkQueue(!$dao->finishClaim($id, ['status'=>$outcome], $first) && $dao->get($id) === $second,
        'stale completion cannot replace a newer worker: ' . $outcome);
}
checkQueue(!$dao->finishClaim($id, ['status'=>'pending'], $second), 'completion is not a reset');
checkQueue(!$dao->finishClaim($id, ['status'=>'success'], $pending), 'only a running snapshot can finish');
checkQueue($dao->finishClaim($id, ['status'=>'failed', 'retry'=>1, 'next_run'=>500, 'mtime'=>250], $second)
    && !$dao->finishClaim($id, ['status'=>'success'], $second), 'one writeback per attempt');
$retry = $dao->get($id);
checkQueue((int)$retry['next_run'] === 500 && !$dao->claimTask($id, 499, $retry)
    && $dao->claimTask($id, 500, $retry), 'failed completion keeps its backoff');
$third = $dao->get($id);
checkQueue($dao->finishClaim($id, ['status'=>'success','mtime'=>501], $third)
    && $dao->get($id)['status'] === 'success', 'current worker can complete');

// An older failed task must not starve behind pending tasks with the same deadline.
$expected = [];
foreach (['failed', 'pending', 'failed', 'pending'] as $i => $status) {
    $expected[] = $dao->insertTask(['vhost'=>'ties-' . $i, 'node'=>'edge', 'status'=>$status, 'next_run'=>800]);
}
$earlier = $dao->insertTask(['vhost'=>'first', 'node'=>'edge', 'status'=>'pending', 'next_run'=>700]);
$dao->insertTask(['vhost'=>'later', 'node'=>'edge', 'status'=>'failed', 'next_run'=>801]);
$dao->insertTask(['vhost'=>'active', 'node'=>'edge', 'status'=>'running', 'next_run'=>600, 'mtime'=>10]);
$dueIds = static function ($now, $limit) use ($dao) {
    return array_map('intval', array_column($dao->getDue($now, $limit), 'id'));
};
$expected = array_map('intval', $expected);
array_unshift($expected, (int)$earlier);
checkQueue($dueIds(699, 8) === [], 'running tasks and future deadlines are excluded');
checkQueue($dueIds(800, 0) === [(int)$earlier], 'nonpositive limit still selects the first due task');
checkQueue($dueIds(800, 3) === array_slice($expected, 0, 3), 'equal deadlines use id order across pending and failed');
checkQueue($dueIds(800, 8) === $expected, 'both states returned exactly once with an inclusive cutoff');
checkQueue($dao->claimTask($expected[1], 800) && $dueIds(800, 3) === [$expected[0], $expected[2], $expected[3]],
    'claiming a tied task advances the same ordered queue');

// Count actual writes, not elapsed wall time. A second writer may finish a task
// after the idle check but before the conditional recovery statement.
class RecoveryProbeDAO extends CerttaskDAO
{
    public $reads = 0;
    public $writes = 0;
    public $afterRead;

    protected function executex($sql, $type = 'result')
    {
        if (stripos($sql, 'SELECT ') === 0) ++$this->reads;
        if (stripos($sql, 'UPDATE ') === 0) ++$this->writes;
        $result = parent::executex($sql, $type);
        if ($this->afterRead && stripos($sql, 'SELECT ') === 0) {
            $callback = $this->afterRead;
            $this->afterRead = null;
            $callback();
        }
        return $result;
    }
}
$probe = new RecoveryProbeDAO();
checkQueue($probe->reclaimStuckRunning(0) === 0 && $probe->writes === 0, 'idle sweep issues no update');
$expired = $dao->insertTask(['vhost'=>'recover', 'node'=>'edge', 'status'=>'running', 'mtime'=>4]);
$boundary = $dao->insertTask(['vhost'=>'boundary', 'node'=>'edge', 'status'=>'running', 'mtime'=>5]);
$probe->afterRead = static function () use ($dao, $expired) {
    $dao->updateTask($expired, ['status'=>'success', 'mtime'=>9]);
};
checkQueue($probe->reclaimStuckRunning(5) === 0 && $probe->writes === 1
    && $dao->get($expired)['status'] === 'success', 'recovery rechecks state after the read');
checkQueue($dao->get($boundary)['status'] === 'running', 'exact cutoff is not expired');
checkQueue($probe->reclaimStuckRunning(6) === 1 && $probe->writes === 2
    && $dao->get($boundary)['status'] === 'failed', 'recover an expired worker exactly once');
checkQueue($probe->reclaimStuckRunning(6) === 0 && $probe->writes === 2, 'repeat sweep returns to read-only mode');

// A worker that picked the same batch should not queue behind another writer
// merely to discover that the selected snapshot is already obsolete.
$claimProbe = new RecoveryProbeDAO();
$candidate = $dao->insertTask(['vhost'=>'claim-probe', 'node'=>'edge', 'status'=>'failed',
    'retry'=>1, 'next_run'=>30, 'mtime'=>20]);
$snapshot = $dao->get($candidate);
$dao->updateTask($candidate, ['retry'=>2]);
checkQueue(!$claimProbe->claimTask($candidate, 30, $snapshot) && $claimProbe->writes === 0,
    'stale same-second retry skips the claim update');
$snapshot = $dao->get($candidate);
checkQueue(!$claimProbe->claimTask($candidate, 29, $snapshot) && $claimProbe->writes === 0,
    'an early snapshot does not request a write lock');
$claimProbe->afterRead = static function () use ($dao, $candidate) {
    $dao->updateTask($candidate, ['next_run'=>31]);
};
checkQueue(!$claimProbe->claimTask($candidate, 32, $snapshot) && $claimProbe->afterRead === null
    && $claimProbe->writes === 1 && (int)$dao->get($candidate)['next_run'] === 31,
    'even an already due reschedule between probe and update wins');
$snapshot = $dao->get($candidate);
checkQueue($claimProbe->claimTask($candidate, 31, $snapshot) && $claimProbe->writes === 2
    && (int)$dao->get($candidate)['mtime'] === 31, 'a fresh snapshot takes one conditional write');
checkQueue(!$claimProbe->claimTask($candidate, 32, $snapshot) && $claimProbe->writes === 2,
    'a second worker skips the update for a row already claimed');
$dao->delTask($candidate);
checkQueue(!$claimProbe->claimTask($candidate, 32, $snapshot) && $claimProbe->writes === 2,
    'deletion also discards the stale snapshot without a write');

// Ineligible snapshots need no SQL. Use actual matching rows so a missing
// eligibility check cannot hide behind a stale-snapshot mismatch.
$guard = new RecoveryProbeDAO();
$id = $dao->insertTask(['vhost'=>'claim-guard', 'node'=>'edge', 'status'=>'pending', 'next_run'=>50]);
$snapshot = $dao->get($id);
checkQueue(!$guard->claimTask($id, 49, $snapshot) && !$guard->reads && !$guard->writes,
    'a future pending snapshot skips both SQL statements');
foreach (['running', 'success', 'abandoned', 'unknown'] as $status) {
    $dao->updateTask($id, ['status'=>$status]);
    $snapshot = $dao->get($id);
    checkQueue(!$guard->claimTask($id, 50, $snapshot) && !$guard->reads && !$guard->writes
        && $dao->get($id) === $snapshot, 'ineligible state skips both SQL statements: ' . $status);
}
$dao->updateTask($id, ['status'=>'pending']);
$snapshot = $dao->get($id);
$guard->afterRead = static function () use ($dao, $id) {
    $dao->updateTask($id, ['status'=>'failed']);
};
checkQueue(!$guard->claimTask($id, 50, $snapshot) && $guard->afterRead === null
    && $guard->writes === 1 && $dao->get($id)['status'] === 'failed',
    'switching between two eligible states after the probe invalidates the claim');
$snapshot = $dao->get($id);
$snapshot['next_run'] = '50';
checkQueue($guard->claimTask($id, 50, $snapshot) && $guard->writes === 2
    && (int)$dao->get($id)['mtime'] === 50, 'numeric-string deadline remains inclusive');
$dao->delTask($id);

// A missing optional index and an engine without likely() must still return due work.
$due = $dueIds(800, 8);
$queueDb = $dbs['vhs'];
$ddl = $queueDb->query("SELECT sql FROM sqlite_master WHERE name = 'IDX_CERTTASK_DUE'")->fetchColumn();
checkQueue(is_string($ddl) && stripos($ddl, ' WHERE ') !== false, 'partial index exists');
$queueDb->exec('DROP INDEX IDX_CERTTASK_DUE');
checkQueue(count($due) > 0 && $dueIds(800, 8) === $due, 'index removal does not change results');
class LegacyQueueProbe extends CerttaskDAO
{
    public $calls = 0;
    protected function executex($sql, $type = 'result')
    {
        if (stripos($sql, 'SELECT ') === 0) {
            ++$this->calls;
            if (stripos($sql, 'likely(') !== false) throw new PDOException('legacy function');
        }
        return parent::executex($sql, $type);
    }
}
$legacy = new LegacyQueueProbe();
checkQueue(array_map('intval', array_column($legacy->getDue(800, 8), 'id')) === $due && $legacy->calls === 2,
    'legacy planner fallback returns the same ordered ids');
$queueDb->exec($ddl);
