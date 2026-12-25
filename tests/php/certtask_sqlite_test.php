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
    if ($module !== 'certtask') throw new RuntimeException('unexpected module: ' . $module);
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
