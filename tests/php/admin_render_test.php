<?php
// 真实控制器与 Smarty；只替换框架入口和外部服务，避免调用宿主机。
define('SYS_ROOT', dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp/framework');
define('APPLICATON_ROOT', dirname(SYS_ROOT) . '/admin');
define('NEXPANEL_VERSION', 'test');
require SYS_ROOT . '/tpl.php';
function needRole($role) {}
function ep_session_release_lock() {}
function ep_request_str($key) { return $_REQUEST[$key] ?? ''; }
function ep_request_hostname() { return 'panel.example'; }
function ep_server_ip_for_display() { return '192.0.2.11'; }
function is_win() { return false; }
function is_https() { return false; }
function load_lib($lib) {}
function sys_info() { return ['diskPct' => 57]; }
function ep_json_for_script($v) { return json_encode($v, JSON_HEX_TAG); }
function ep_js_source($v) { return (string)$v; }
class API {}
require SYS_ROOT . '/api/certtask.api.php';
function daocall($module, $method, $args) {
    if ($module === 'certtask' && isset($GLOBALS['data']['db'])) {
        $db = $GLOBALS['data']['db'];
        switch ($method) {
            case 'pageList':
                $args[3] = (int)$db->query('SELECT COUNT(*) FROM cert_task')->fetchColumn();
                return $db->query('SELECT * FROM cert_task')->fetchAll(PDO::FETCH_ASSOC);
            case 'countByStatus':
                return $db->query('SELECT status, COUNT(*) FROM cert_task GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
            case 'get':
                return $db->query('SELECT * FROM cert_task WHERE id=' . intval($args[0]))->fetch(PDO::FETCH_ASSOC);
            case 'getLogs':
                return $db->query('SELECT * FROM cert_task_log WHERE task_id=' . intval($args[0]))->fetchAll(PDO::FETCH_ASSOC);
        }
    }
    return $GLOBALS['data'][$module . '.' . $method] ?? false;
}
function apicall($module, $method, $args) {
    if ($module === 'certtask' && isset($GLOBALS['data']['db'])) {
        return (new CerttaskAPI())->$method(...$args);
    }
    return $GLOBALS['data'][$module . '.' . $method] ?? false;
}
class Control {
    public function __destruct() {}
    protected $_tpl;
    public function __construct() {
        $this->_tpl = TPL::template_config(APPLICATON_ROOT . '/view/default/');
        $this->_tpl->setCompileDir($GLOBALS['tmp']);
        $this->_tpl->assign(['role' => ['admin' => 'demo'], 'STATIC' => '/view/default/']);
    }
    public function assign($key, $value) { $this->_tpl->assign($key, $value); }
    public function display($file) { $this->html = $this->_tpl->fetch($file); }
    public $html;
}
foreach (['certdeploy','docker','index','security','migrate'] as $module) {
    require APPLICATON_ROOT . '/control/' . $module . '.ctl.php';
}
$tmp = sys_get_temp_dir() . '/panel-view-' . bin2hex(random_bytes(8));
mkdir($tmp, 0700);
register_shutdown_function(function () use ($tmp) {
    foreach (glob($tmp . '/*') as $path) { unlink($path); }
    rmdir($tmp);
});
$fail = 0;
function renderCheck($label, $class, $action, $data, $expected, $session = []) {
    global $fail;
    $_SESSION = $session;
    $_REQUEST = ['id' => '42'];
    $GLOBALS['data'] = $data;
    $issues = [];
    set_error_handler(function ($level, $message) use (&$issues) { $issues[] = $message; return true; });
    try {
        $controller = new $class();
        $html = $controller->$action() ?? $controller->html;
        foreach ($expected as $text) {
            if (strpos($html, $text) === false) { $issues[] = '缺少 ' . $text; }
        }
    } catch (Throwable $e) {
        $issues[] = $e->getMessage();
    } finally {
        restore_error_handler();
    }
    if ($issues) { $fail++; }
    echo ($issues ? '[FAIL] ' : '[PASS] ') . $label . ' ' . implode('; ', array_unique($issues)) . "\n";
}
renderCheck('首次迁移', MigrateControl::class, 'index', [], ['3312']);
renderCheck('已有迁移配置', MigrateControl::class, 'index', [], ['old.example', '4321'], ['migrate_host'=>'old.example','migrate_port'=>4321]);
renderCheck('安全配置为空', SecurityControl::class, 'addFrom', ['setting.getAll'=>[]], ['value="6"']);
renderCheck('自定义验证码', SecurityControl::class, 'addFrom', ['setting.getAll'=>['admin_login_img'=>1,'vhost_login_img'=>0,'admin_login_img_sum'=>8]], ['name="admin_login_img" value="1" checked','value="8"']);
renderCheck('首页资源', IndexControl::class, 'main', ['vhost.countVhost'=>71], ['aria-valuenow="57"', '192.0.2.11']);
renderCheck('容器服务失败', DockerControl::class, 'pageList', [], ['获取容器列表失败']);
$container = ['id'=>'abc123','name'=>'demo-worker','image'=>'demo:v2','created'=>'today','state'=>'running','status'=>'Up'];
renderCheck('容器列表', DockerControl::class, 'pageList', ['docker.listContainers'=>['success'=>true,'list'=>[$container]]], ['demo-worker','demo:v2']);
renderCheck('证书读取失败', CertdeployControl::class, 'pageList', [], ['证书分发任务读取失败']);
renderCheck('证书列表空统计', CertdeployControl::class, 'pageList', ['certtask.listTasks'=>['success'=>true,'total'=>0,'list'=>[], 'counts'=>[]]], ['全部(0)']);
$task = ['id'=>42,'vhost'=>'site.example','node'=>'edge-test','status'=>'pending','retry'=>1,'error'=>'','next_run'=>0,'ctime'=>1700000000,'mtime'=>1700000000];
renderCheck('证书任务', CertdeployControl::class, 'pageList', ['certtask.listTasks'=>['success'=>true,'total'=>1,'list'=>[$task],'counts'=>['pending'=>1]]], ['全部(1)','site.example','edge-test']);
renderCheck('证书日志', CertdeployControl::class, 'log', ['certtask.taskDetail'=>['success'=>true,'task'=>$task,'logs'=>[['ts'=>1700000000,'level'=>'info','msg'=>'日志 <demo>']]]], ['site.example','日志 &lt;demo&gt;']);
renderCheck('任务不存在', CertdeployControl::class, 'log', [], ['任务不存在']);
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE cert_task (id INTEGER PRIMARY KEY, vhost TEXT, node TEXT, status TEXT, retry INTEGER, error TEXT, next_run INTEGER, ctime INTEGER, mtime INTEGER)');
$db->exec('CREATE TABLE cert_task_log (task_id INTEGER, ts INTEGER, level TEXT, msg TEXT)');
renderCheck('SQLite 空任务列表', CertdeployControl::class, 'pageList', ['db'=>$db], ['全部(0)']);
$db->exec("INSERT INTO cert_task VALUES (42,'db-site.example','db-edge','pending',1,'',0,1700000000,1700000000)");
$db->exec("INSERT INTO cert_task_log VALUES (42,1700000000,'info','SQLite <demo>')");
renderCheck('SQLite 任务计数', CertdeployControl::class, 'pageList', ['db'=>$db], ['全部(1)','db-site.example','db-edge']);
renderCheck('SQLite 任务日志', CertdeployControl::class, 'log', ['db'=>$db], ['db-site.example','SQLite &lt;demo&gt;']);
$tpl = TPL::template_config(APPLICATON_ROOT . '/template_config/');
$tpl->setCompileDir($tmp);
$tpl->assign('db_skey', 'test-only');
foreach ([[[], 'localhost', 3306], [['db_host'=>'db.example','db_port'=>'4306'], 'db.example', 4306]] as $case) {
    list($node, $host, $port) = $case;
    $tpl->assign('node', $node);
    set_error_handler(function ($level, $message) { throw new RuntimeException($message); });
    try {
        $source = $tpl->fetch('phpmyadmin_config.html');
        token_get_all($source, TOKEN_PARSE);
        if (strpos($source, "['host'] = '$host';") === false || strpos($source, "['port'] = $port;") === false) {
            throw new RuntimeException('数据库连接配置不匹配');
        }
        echo "[PASS] 数据库配置 $host:$port\n";
    } finally {
        restore_error_handler();
    }
}
exit($fail ? 1 : 0);
