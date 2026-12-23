<?php
error_reporting(E_ALL);
$web = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp';
define('SYS_ROOT', $web . '/framework');
require SYS_ROOT . '/tpl.php';

function needRole($role) {}
function getRole($role) { return 'admin'; }
function ep_request_str($key) { return $_REQUEST[$key] ?? ''; }
function ep_strip_html_chars($str) { return strip_tags($str); }
function ep_server_ip_for_display() { return '192.0.2.1'; }
function node_cfg_get($key, $name, $default) { return $GLOBALS['node_cfg'][$name][$key] ?? $default; }
function ep_json_for_script($value) { return json_encode($value, JSON_HEX_TAG); }
function ep_js_source($value) { return (string)$value; }
function is_https() { return false; }
function modlist() { return ['php']; }
function modcall($mod, $method) { return $method === 'php_get_version' ? ['php74'=>'PHP 7.4'] : 'php74'; }
function daocall($dao, $method, $args = []) {
    global $settings, $site, $product, $remote;
    switch ("$dao.$method") {
        case 'setting.get': return $settings[$args[0]] ?? false;
        case 'setting.getAll': return $settings;
        case 'product.getProduct': return $product;
        case 'product.getProducts': return $product ? [$product] : [];
        case 'vhost.getVhost':
        case 'vhost.listVhostByName': return $site;
        case 'vhostinfo.getDomain': return [['name'=>'site.example', 'value'=>'/public']];
        case 'manynode.get': return $remote;
    }
    throw new LogicException("Unexpected DAO $dao.$method");
}
function apicall($api, $method, $args) {
    if ("$api.$method" === 'nodes.makeWhm') return false;
    if ("$api.$method" === 'product.getVhostProduct') return ['name'=>'Basic'];
    throw new LogicException("Unexpected API $api.$method");
}

class Control {
    protected $_tpl;
    public function __construct() {
        global $web, $compile;
        $this->_tpl = TPL::template_config($web . '/admin/view/default');
        $this->_tpl->setCompileDir($compile);
        $this->_tpl->assign(['ep_asset_ver'=>1, 'role'=>['admin'=>'admin'], 'STATIC'=>'/admin/view/default/', 'ep_theme_url'=>'/style/ep-theme.css']);
    }
    public function __destruct() {}
    public function assign($key, $value) { $this->_tpl->assign($key, $value); }
    public function fetch($path) { return $this->_tpl->fetch($path); }
    public function display($path) { $this->_tpl->display($path); }
}
foreach (['product','vhostproduct','vhost','nodes','manynode'] as $file) {
    require $web . '/admin/control/' . $file . '.ctl.php';
}

function checkPage($class, $action, $params, $expected, $absent = []) {
    global $errors, $page, $count;
    $page = "$class::$action #" . ++$count;
    $_GET = $_REQUEST = $params + ['c'=>strtolower(substr($class, 0, -7))];
    ob_start();
    try {
        $result = (new $class())->$action();
        $html = ob_get_contents() . $result;
    } finally {
        ob_end_clean();
    }
    foreach ($expected as $field) {
        if (strpos($html, $field) === false) $errors[] = "$page missing: $field";
    }
    foreach ($absent as $field) {
        if (strpos($html, $field) !== false) $errors[] = "$page unexpected: $field";
    }
}

$compile = sys_get_temp_dir() . '/np-product-' . bin2hex(random_bytes(8));
mkdir($compile, 0700);
$errors = [];
$count = 0;
set_error_handler(function ($level, $message, $file, $line) {
    global $errors, $page;
    $errors[] = "$page $message " . basename($file) . ":$line";
    return true;
});
try {
    $_SESSION = $settings = $node_cfg = $product = [];
    $site = $remote = false;
    checkPage('VhostproductControl', 'addProductFrom', [], ['a=addProduct&id="', 'value="defaultProduct"', 'id=\'db_quota\' value="1000"', 'id=\'subdir\' value="/wwwroot"']);
    checkPage('ProductControl', 'sellForm', [], ['新增网站', 'id=\'db_quota\' value="0"', 'id=\'port\' value="80,443s"', 'id=\'subdir\' value="wwwroot"']);
    checkPage('ProductControl', 'sellForm', ['edit'=>'1'], ['修改网站', 'id=\'web_quota\' value="1000"']);
    checkPage('VhostControl', 'showVhost', [], ['请输入 FTP 用户名'], ['删除空间']);
    checkPage('NodesControl', 'editForm', [], ['请选择要编辑的节点', 'name=\'port\' value="3311"', 'name=\'ftp_port\' value="21"']);
    checkPage('NodesControl', 'initForm', [], ['id="init_flag" value="1" checked'], ['ep_keep_checked']);
    $settings = ['local_cdn_name'=>'primary'];
    checkPage('ManynodeControl', 'addFrom', [], ["name='name' type='text'", 'name=\'port\' type=\'text\' value="3312"']);

    $product = ['id'=>17, 'product_name'=>'A&B', 'default_index'=>'start.htm', 'web_quota'=>456, 'speed_limit'=>3072];
    checkPage('VhostproductControl', 'editProductForm', ['id'=>'17'], ['a=editProduct&id=17', 'value="A&amp;B"', 'value="start.htm"', 'id=\'web_quota\' value="456"', 'name="speed_limit" class="ep-w-80" value="3"']);
    $site = ['name'=>'demo', 'product_id'=>17, 'uid'=>501, 'gid'=>502, 'doc_root'=>'/srv/demo', 'templete'=>'php', 'subtemplete'=>'php74', 'status'=>0, 'create_time'=>1700000000, 'cdn'=>1, 'web_quota'=>0];
    checkPage('ProductControl', 'sellForm', ['edit'=>'1','name'=>'demo'], ['value="demo"', 'value="17"  selected', 'A&amp;B', 'id=\'web_quota\' value="0"', "id='cdncheck' value='1'  checked"]);
    checkPage('VhostControl', 'showVhost', ['user'=>'demo'], ['php:php74', '/srv/demo', 'site.example', '/public', '192.0.2.1']);
    $node_cfg['localhost'] = ['dev'=>'/home', 'port'=>4401, 'db_host'=>'db.example'];
    $settings += ['title'=>'Test & Co', 'ftp_port'=>2121, 'logs_day'=>30, 'webalizer'=>1];
    checkPage('NodesControl', 'editForm', ['name'=>'localhost'], ['value="Test &amp; Co"', 'value="db.example"', 'name=\'ftp_port\' value="2121"', 'value="4401"']);
    $_SESSION['setup_wizard'] = 1;
    checkPage('NodesControl', 'initForm', ['name'=>'localhost'], ['a=init&name=localhost', 'ep_keep_checked'], ['id="init_flag" value="1" checked']);
    $remote = ['name'=>'edge', 'host'=>'edge.example', 'port'=>7788, 'region'=>'A&B', 'skey'=>'private-test-key'];
    checkPage('ManynodeControl', 'addFrom', ['name'=>'edge'], ['a=add&name=edge', 'value="edge.example"', 'value="7788"', 'value="A&amp;B"', '已保存'], ['private-test-key']);
} finally {
    restore_error_handler();
    foreach (glob($compile . '/*') as $path) unlink($path);
    rmdir($compile);
}
if ($errors) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}
echo "product_render_test: $count passed\n";
