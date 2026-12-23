<?php
class API {}
require_once __DIR__ . '/../../data/kangle/nodewww/webftp/framework/api/shell.api.php';
class QuotaUsage {
    public function getAllUsed() { return $GLOBALS['usage']; }
}
function daocall($class, $method, $args) { return $GLOBALS['sites']; }
function apicall($class, $method, $args) {
    if ($method === 'makeDbProduct') return new QuotaUsage();
    if ($method !== 'changeStatus') throw new Exception($method);
    $GLOBALS['changes'][] = $args;
    return $args[1] !== 'legacy';
}
$sites = array();
foreach (array(
    array('shop', 'inventory', '0'), array('blog', 'posts', '3'),
    array('paused', 'posts', 1), array('traffic', 'posts', 2),
    array('missing', 'absent', 3), array('unknown', 'unknown', 3),
    array('numeric', '001', 0), array('legacy', '', 0), array('zero', 'zero', 3)
) as $row) {
    $sites[] = array('name'=>$row[0], 'db_name'=>$row[1], 'status'=>$row[2], 'db_quota'=>'1');
}
$usage = array();
foreach (array('shop'=>0, 'inventory'=>1048577, 'posts'=>'1048576', 'unknown'=>null, '1'=>2000000, 'legacy'=>2000000, 'zero'=>0) as $name=>$size) {
    $usage[] = array('name'=>(string)$name, 'size'=>$size);
}
$changes = array();
$api = new ShellAPI();
ob_start();
$api->check_db_used();
$log = ob_get_clean();
if ($changes !== array(array('localhost','shop',3), array('localhost','blog',0), array('localhost','legacy',3), array('localhost','zero',0)) || strpos($log, 'Pause vhost =legacy failed') === false) {
    throw new Exception('配额状态变更异常：'.json_encode($changes));
}
$usage = false;
$changes = array();
if ($api->check_db_used() !== false || $changes) throw new Exception('用量查询失败时应跳过');
$sites = array();
if ($api->check_db_used() === false) throw new Exception('无站点时不应查询失败的用量服务');
$usage = array();
foreach (array('duplicate'=>0, 'overflow'=>'1e999', 'badquota'=>0, 'valid'=>0) as $name=>$size) {
    $sites[] = array('name'=>$name, 'status'=>$name === 'overflow' ? 0 : 3, 'db_quota'=>$name === 'badquota' ? 'bad' : 1);
    $usage[] = array('name'=>$name, 'size'=>$size);
}
array_unshift($usage, array('name'=>'duplicate', 'size'=>2000000));
$usage[] = array('name'=>array(), 'size'=>0);
ob_start();
$api->check_db_used();
ob_end_clean();
if ($changes !== array(array('localhost','valid',0))) throw new Exception('不可靠读数不得改变状态');
echo "配额巡检行为验证通过\n";
