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
$id = $dao->insertTask(['vhost'=>'sample', 'node'=>'edge', 'status'=>'pending', 'next_run'=>100]);
checkQueue($id > 0 && count($dao->getDue(100)) === 1, '创建并查询到期任务');
checkQueue(!$dao->claimTask($id, 99) && $dao->claimTask($id, 100) && !$dao->claimTask($id, 101), '只允许按时领取一次');
$dao->updateTask($id, ['status'=>'failed', 'retry'=>1, 'next_run'=>200]);
checkQueue(!$dao->claimTask($id, 199) && $dao->claimTask($id, 200), '失败后按计划重试');
foreach (['success', 'abandoned'] as $status) {
    $dao->updateTask($id, ['status' => $status, 'next_run' => 0]);
    checkQueue($dao->get($id)['status'] === $status && !$dao->getDue(300)
        && !$dao->claimTask($id, 300), "终态 $status 不再入队或领取");
}
$dao->addLog($id, 'info', '队列重试');
checkQueue($dao->getLogs($id)[0]['msg'] === '队列重试', '读取任务日志');
checkQueue($dao->delTask($id) && !$dao->get($id) && $dao->getLogs($id) === [], '任务及其日志一并删除');
