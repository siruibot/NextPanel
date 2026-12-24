<?php
// Run separately: anticc and rewrite declare conflicting global constants.
error_reporting(E_ALL);
set_error_handler(static function ($level, $message, $file, $line) {
    throw new ErrorException($message, 0, $level, $file, $line);
});
$web = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp';
define('SYS_ROOT', $web . '/framework');
require SYS_ROOT . '/tpl.php';

function needRole($role) {}
function getRole($role) { return $role === 'vhost' ? 'demo' : false; }
function load_lib($lib) {}
function load_api($api) {}
function ep_session_release_lock() {}
function ep_server_ip_for_display() { return '192.0.2.1'; }
function ep_vhost_user($name) { return $GLOBALS['user']; }
function ep_json_for_script($v) { return json_encode($v, JSON_HEX_TAG); }
function ep_js_source($v) { return (string)$v; }
function is_https() { return false; }
function change_to_user($uid, $gid) {}
function change_to_super() {}
function filterParam($value, $type) { return (int)$value; }

class Control {
    protected $_tpl;
    function __construct() { $this->_tpl = $GLOBALS['tpl']; }
    function assign($key, $value) { $this->_tpl->assign($key, $value); }
    function fetch($path) { return $this->_tpl->fetch($path); }
    function __destruct() {}
    function require_post() {}
}
class WhmCall {
    function addParam($name, $value) {}
}
class FakeNode {
    function call($request) { return $this; }
    function getCode() { return 200; }
}
class Access {
    function listTable() { return ['!anticc', '!rewrite']; }
    function findChain($from, $to) { return $GLOBALS['full']; }
    function listChain($table, $flag = null) {
        if (!$GLOBALS['full']) return false;
        $rules = [
            '!anticc' => '<mark_anti_cc request="37" second="9"/><acl_srcs>192.0.2.9</acl_srcs>',
            '!rewrite' => '<acl_host>old.test</acl_host><mark_host host="new.test"/>',
            '!deny_geo' => '', '!allow_geo' => '',
        ];
        return simplexml_load_string('<rules><chain name="华东">' . $rules[$table] . '</chain></rules>');
    }
}
function daocall($dao, $method, $args) {
    global $full, $user;
    switch ("$dao.$method") {
        case 'vhost.getVhost': return $full ? $user : false;
        case 'setting.get': return $args[0] === 'cname_host' ? '*.edge.test' : '';
        case 'vhostinfo.getDomainCount':
        case 'vhostinfo.getDomainPage': return $GLOBALS['domainDao']->$method(...$args);
        case 'vhostinfo.getInfo': return $full ? [['name'=>'404', 'value'=>'/missing.htm']] : false;
        case 'vhostwebapp.getapp': return ['id'=>17, 'appid'=>'blog', 'phy_dir'=>'site'];
        default: throw new LogicException("$dao.$method");
    }
}
function apicall($api, $method, $args) {
    global $full;
    switch ("$api.$method") {
        case 'access.checkAccess': return true;
        case 'geo.checkSource': return $full ? ['available'=>true] : false;
        case 'geo.hintText': return '数据源缺失';
        case 'geo.regions': return ['华东'];
        case 'realip.getStatus': return $full ? ['success'=>true, 'enabled'=>true, 'custom'=>true, 'header'=>'X-Demo'] : ['success'=>true];
        case 'realip.knownHeaders': return ['X-Real-IP'];
        case 'nodes.getKangleInfo': return false;
        case 'nodes.listSubTemplete': return ['php81', 'php82'];
        case 'nodes.getInfo': return ['db_host'=>'db.test', 'db_port'=>3306];
        case 'vhost.getQuota': return ['web_used'=>123, 'db_limit'=>256, 'db_used'=>8];
        case 'flow.getCurrentMonthFlow': return ['flow'=>2048, 'flow_cache'=>512];
        case 'vhost.check_ssl': return $full;
        case 'webapp.getInfo': return $full ? ['uninstall'=>'remove.php'] : [];
        case 'vhost.getNode': return 'localhost';
        case 'nodes.makeWhm': return new FakeNode();
        default: throw new LogicException("$api.$method");
    }
}

// Template => controller, method, expected empty and populated fragments.
$cases = [
    'anticc/anticcfrom' => ['anticc','anticcFrom',["data-request=''"],["data-request='37' data-second='9'", '192.0.2.9','删除设置']],
    'domain/add' => ['domain','addForm',['增加域名绑定'],['/www/demo']],
    'domain/show' => ['domain','show',['demo.edge.test'],['bound.test','/www/site']],
    'ftp' => ['index','ftpForm',['192.0.2.1'],['/ftp/demo']],
    'geoip/form' => ['geoip','show',['数据源缺失','kernel_missing'],['华东','geo_del']],
    'info/addErrorPage' => ['info','addErrorPageForm',["name='name' value=\"\""],["name='value' value=\"\""]],
    'info/showErrorPage' => ['info','showErrorPage',["name='name' value=\"\""],['404','/missing.htm']],
    'kfinfo' => ['index','main',['0.00M'],['2.00M','25.00%','php82','db.test']],
    'realip/form' => ['realip','realipForm',['未开启'],['已开启','<b>X-Demo</b>']],
    'rewrite/rewritefrom' => ['rewrite','rewriteFrom',['rewrite.js'],['old.test','new.test']],
    'shell/index' => ['shell','index',['网站备份'],['数据库备份']],
    'ssl' => ['ssl','sslForm',['状态失败'],['状态成功']],
    'webapp/uninstall' => ['webapp','uninstall',["var uninstall_url = '';"],['remove.php','appid=blog&phy_dir=site','uninstallComplete&id=17']],
];
if (!isset($argv[1])) {
    $failed = 0;
    foreach (array_keys($cases) as $page) {
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($page), $output, $status);
        if ($status !== 0 || array_pop($output) !== 'ok') {
            fwrite(STDERR, "Failed: $page\n");
            $failed++;
        }
    }
    if ($failed) exit(1);
    echo count($cases)." vhost templates OK (empty, populated, preview)\n";
    exit;
}
$page = $argv[1];
[$controller, $method, $empty, $populated] = $cases[$page];
require "$web/vhost/control/$controller.ctl.php";
$class = ucfirst($controller).'Control';
$dir = sys_get_temp_dir().'/np-vhost-'.bin2hex(random_bytes(8));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
});
$failed = false;
if ($page === 'domain/show') {
    define('DBPRE', '');
    require SYS_ROOT.'/dao.php';
    require SYS_ROOT.'/dao/vhostinfo.dao.php';
    $db = new PDO('sqlite::memory:');
    $db->exec('CREATE TABLE vhost_info(vhost TEXT,type INTEGER,name TEXT,value TEXT,id INTEGER DEFAULT 1000)');
    $domainDao = new class extends VhostinfoDAO {
        protected function executex($sql, $type = 'result') {
            $st = $GLOBALS['db']->query($sql);
            return $type === 'row' ? $st->fetch(PDO::FETCH_ASSOC) : $st->fetchAll(PDO::FETCH_ASSOC);
        }
    };
}
foreach (['empty','populated','preview'] as $mode) {
    $_SESSION = [];
    $_REQUEST = ['id'=>17];
    $full = $mode === 'populated';
    $user = ['name'=>'demo'];
    if ($page === 'ssl') $user += ['port'=>'443s','uid'=>1000,'gid'=>1000];
    if ($full) $user += [
        'subdir_flag'=>1,'subdir'=>'/www/demo','ftp'=>1,'ftp_subdir'=>'/ftp/demo',
        'db_quota'=>256,'db_type'=>'mysql','db_name'=>'demo_db','web_quota'=>1024,
        'templete'=>'php','subtemplete'=>'php82','cs'=>1,'create_time'=>1700000000,
        'status'=>1,'domain'=>-1,'http2'=>1,'cdn'=>0,
    ];
    $tpl = TPL::template_config("$web/vhost/view/default");
    $tpl->setCompileDir($dir);
    $tpl->assign(['user'=>$user,'role'=>['admin'=>'demo'],'STATIC'=>'/vhost/view/default/',
        'ep_asset_ver'=>1,'ep_theme_url'=>'/style/ep-theme.css','vhost'=>'demo']);
    try {
        if ($mode === 'preview') {
            $tpl->assign(['domain'=>['name'=>'example.com'],'list'=>[],'msg'=>'preview']);
            $html = $tpl->fetch($page.'.html');
            $expected = ['<'];
        } else {
            if ($page === 'domain/show' && $full) {
                $db->exec("INSERT INTO vhost_info VALUES ('other',0,'foreign.test','/',1000),('demo',5,'mime','/',1000),('demo',0,'bound.test','/www/site',1000)");
                $db->exec("WITH RECURSIVE seq(i) AS (VALUES(2) UNION ALL SELECT i+1 FROM seq WHERE i<50003)
                    INSERT INTO vhost_info SELECT 'demo',0,i||'.test','server://nodes=192.0.2.1:443s:1;proto=https;x.crt;x.key',1000 FROM seq");
            }
            $html = (new $class())->$method();
            if ($page === 'domain/show' && !$full) $empty[] = '还没有绑定域名';
            if ($page === 'domain/show' && $full) {
                $populated[] = '共 50003 个域名';
                $user['cdn'] = 1;
                $user['port'] = '443s';
                $tpl->assign('user', $user);
                foreach ([[2,51,50],[2,51,50],[1001,50001,3],[str_repeat('9',40),50001,3],[0,1,50],[-1,1,50],[[],1,50]] as [$input,$first,$size]) {
                    $_REQUEST['page'] = $input;
                    $result = (new DomainControl())->show();
                    preg_match_all('/data-ep-call="domain_del" data-ep-arg0="([^"]+)"/', $result, $matches);
                    $names = array_map(fn($i) => $i === 1 ? 'bound.test' : "$i.test", range($first,$first+$size-1));
                    if ($matches[1] !== $names || strpos($result,'192.0.2.1') === false || strpos($result,'(https)') === false
                        || strpos($result,'SSL证书') === false || strpos($result,'data-lucide="lock"') === false
                        || (strpos($result,'上一页') !== false) !== ($first > 1)
                        || (strpos($result,'下一页') !== false) !== ($size === 50)) throw new RuntimeException("domain page starting $first");
                }
            }
            $expected = $full ? $populated : $empty;
            if (!$full && in_array($page, ['shell/index','anticc/anticcfrom'], true)
                && strpos($html, $populated[count($populated)-1]) !== false) {
                throw new RuntimeException('unexpected enabled action');
            }
        }
        foreach ($expected as $text) {
            if (strpos($html, $text) === false) throw new RuntimeException("missing $text");
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "$page $mode: ".$e->getMessage().' '.basename($e->getFile()).':'.$e->getLine()."\n");
        $failed = true;
    }
}
if ($failed) exit(1);
echo "ok\n";
