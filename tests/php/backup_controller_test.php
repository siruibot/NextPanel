<?php
// CLI-only fixtures: no panel bootstrap, FTP, database, backup or restore process.
$web = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp';
$settings = [];
$dirs = ['20260101f', '20260102.01'];
$shell = "'php' -f '/panel files/framework/shell.php'";
$listing = '';
$mode = $argv[1] ?? '';

function needRole($role) {}
function ep_session_release_lock() {}
function ep_request_str($key, $default = '') {
    return is_scalar($_REQUEST[$key] ?? null) ? trim((string) $_REQUEST[$key]) : $default;
}

function daocall($dao, $method, $args) {
    global $settings;
    if ($dao === 'setting' && $method === 'getAll') return $settings;
    if ($dao === 'setting' && $method === 'get') return $settings[$args[0]] ?? null;
    throw new LogicException("Unexpected DAO: $dao.$method");
}
function apicall($api, $method, $args = []) {
    global $dirs, $shell, $listing, $mode;
    switch ("$api.$method") {
        case 'restore.listLocalDirFile':
        case 'restore.listFtpDirFile':
            $listing = [$method, $args];
            if ($dirs instanceof Exception) throw $dirs;
            return $dirs;
        case 'process.get_easypanel_shell':
            return $shell;
        case 'vhost.get':
            if ($mode === 'exception') throw new RuntimeException('fixture lookup failed');
            if ($mode === 'empty') return [];
            if ($mode === 'duplicate') return [['name'=>'a'], ['name'=>'a'], ['name'=>'2'], ['name'=>'a']];
            return $mode === 'none' ? false : [
                5 => ['name' => 'site-1'], null, ['bad' => 'row'], ['name' => ['nested']],
                ['name' => ''], ['name' => 'site two'], ['name' => '0'], ['name' => 'site.3'],
            ];
    }
    throw new LogicException("Unexpected API: $api.$method");
}
class Control {
    public $_tpl;
    public $vars = [];
    public function __construct() { $this->_tpl = $this; }
    public function assign($key, $value) { $this->vars[$key] = $value; }
    public function fetch($view) { return $this->vars; }
    public function require_post() {}
}
require $web . '/admin/control/backup.ctl.php';
$ctl = new BackupControl();
set_error_handler(function ($level, $message, $file, $line) {
    if (error_reporting() & $level) throw new ErrorException($message, 0, $level, $file, $line);
});

// Invoke the real exit(json_encode(...)) endpoints in a fresh PHP CLI process.
if ($mode !== '') {
    if (in_array($mode, ['vhosts', 'none', 'empty', 'exception', 'duplicate'], true)) $ctl->getVhosts();
    if ($mode === 'missing') $shell = false;
    if ($mode === 'blank') $shell = '   ';
    if ($mode === 'encoding') $shell = "php\xff";
    $ctl->backupNow();
    throw new RuntimeException('Endpoint did not return a JSON response');
}
function endpoint($mode) {
    $p = proc_open([PHP_BINARY, __FILE__, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!$p) throw new RuntimeException('Could not launch PHP CLI fixture');
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($p) !== 0 || $err !== '') throw new RuntimeException("$mode: $err $out");
    return json_decode($out, true);
}
$checks = $failures = 0;
function checkBackup($label, $ok) {
    global $checks, $failures;
    ++$checks;
    if (!$ok) {
        ++$failures;
        fwrite(STDERR, "FAIL: $label\n");
    }
}

// Test both PDO error modes without opening a database connection.
$probe = new ReflectionMethod(BackupControl::class, 'binlogStatus');
if (PHP_VERSION_ID < 80100) $probe->setAccessible(true);
$fake = new class {
    public $value;
    public function query($sql) {
        if ($sql !== 'SELECT @@GLOBAL.log_bin') throw new LogicException('expected one scalar setting');
        if ($this->value === 'query-error') throw new PDOException('query error');
        return $this->value === 'no-statement' ? false : $this;
    }
    public function fetchColumn() {
        if ($this->value === 'fetch-error') throw new PDOException('read error');
        return $this->value;
    }
};
foreach (['success' => [1, '1', 'ON', ' on '], 'disabled' => [0, '0', 'OFF', ' off '],
          'unknown' => [false, null, '', 'other', 2, [], 'no-statement', 'query-error', 'fetch-error']] as $status => $values) {
    foreach ($values as $i => $value) {
        $fake->value = $value;
        checkBackup("binlog $status case $i", $probe->invoke(null, $fake) === $status);
    }
}

$dir = sys_get_temp_dir() . '/np-backup-test-' . bin2hex(random_bytes(8));
$settings = ['backup_dir' => $dir, 'backup_save_place' => 'l'];
try {
    $_REQUEST = [];
    $v = $ctl->restore();
    checkBackup('GET does not create a missing backup directory', !file_exists($dir));
    checkBackup('local listing', $listing === ['listLocalDirFile', [$dir]] && $v['cmd'] === '');
    $_REQUEST = ['dir' => '20260101f'];
    $v = $ctl->restore();
    $prefix = DIRECTORY_SEPARATOR === '\\' ? '' : 'nohup ';
    $full = $prefix . $shell . ' restore ' . escapeshellarg('20260101f');
    checkBackup('full restore uses the panel CLI command', $v['cmd'] === $full && $v['dir'] === '20260101f');
    checkBackup('full scope is explicit', ($v['restore_site'] ?? null) === '' && ($v['restore_error'] ?? null) === '');
    $settings['backup_save_place'] = 'r';
    $settings['ftp_dir'] = 'archives';
    $_REQUEST['vhost'] = 'shop-1.test';
    $v = $ctl->restore();
    checkBackup('remote listing', $listing === ['listFtpDirFile', ['archives']]);
    checkBackup('single restore retains target', $v['cmd'] === $full . ' ' . escapeshellarg('shop-1.test'));
    checkBackup('selected single site is explicit', ($v['restore_site'] ?? null) === 'shop-1.test');
    $_REQUEST = ['vhost' => 'shop-1.test'];
    $v = $ctl->restore();
    checkBackup('a site can be selected before an archive', $v['cmd'] === '' && $v['restore_site'] === 'shop-1.test');
    $_REQUEST['dir'] = 'expired';
    $v = $ctl->restore();
    checkBackup('expired archive retains site but no command', $v['cmd'] === '' && $v['restore_site'] === 'shop-1.test' && $v['restore_error'] !== '');
    $_REQUEST['dir'] = '20260102.01';
    $v = $ctl->restore();
    checkBackup('new backup still targets the same site', $v['cmd'] === $prefix . $shell . ' restore '
        . escapeshellarg('20260102.01') . ' ' . escapeshellarg('shop-1.test'));
    $savedShell = $shell;
    $shell = false;
    $v = $ctl->restore();
    checkBackup('missing CLI does not change scope', $v['cmd'] === '' && $v['restore_site'] === 'shop-1.test');
    $shell = $savedShell;
    foreach ([true, 1, null, [], '0', ''] as $target) {
        $_REQUEST['vhost'] = $target;
        $v = $ctl->restore();
        checkBackup('invalid scope blocks archive navigation', $v['cmd'] === '' && !empty($v['restore_invalid_site']) && $v['restore_site'] === '');
    }
    $_REQUEST = [];
    $v = $ctl->restore();
    checkBackup('reset drops scope without generating a command', $v['cmd'] === '' && $v['restore_site'] === '' && empty($v['restore_invalid_site']));
    $_REQUEST = ['dir' => '20260101f'];
    checkBackup('full restore still requires an archive', $ctl->restore()['cmd'] === $full);
    foreach (['', '0', 'not a site', ['site']] as $i => $invalid) {
        $_REQUEST['vhost'] = $invalid;
        checkBackup("invalid target $i never becomes a full restore", $ctl->restore()['cmd'] === '');
    }
    $_REQUEST = ['dir' => 'absent'];
    checkBackup('stale selection', $ctl->restore()['cmd'] === '');
    $_REQUEST = ['dir' => '20260101f'];
    $dirs = false;
    $v = $ctl->restore();
    checkBackup('listing failed', $v['cmd'] === '' && $v['listdir'] === []);
    checkBackup('failed directory listing is not empty success', !empty($v['restore_error']) && ($v['restore_site'] ?? null) === '');
    foreach (['l', 'r'] as $place) {
        $settings['backup_save_place'] = $place;
        $dirs = new RuntimeException('offline listing fixture');
        $result = null;
        try {
            $result = $ctl->restore();
        } catch (RuntimeException $e) {
            // A storage outage must render a retryable state rather than abort the request.
        }
        checkBackup("$place: failed listing cannot retain a previous command", is_array($result)
            && $result['dir'] === '' && $result['cmd'] === '' && $result['restore_site'] === ''
            && !empty($result['restore_error']) && $result['listdir'] === []);
    }
    $dirs = ['nested/archive'];
    $_REQUEST = ['dir' => 'nested/archive'];
    checkBackup('CLI accepts single-level names only', $ctl->restore()['cmd'] === '');
    $dirs = ['20260101f'];
    $_REQUEST = ['dir' => '20260101f'];
    $shell = false;
    checkBackup('missing restore command', $ctl->restore()['cmd'] === '');
    checkBackup('missing command reports a configuration error', !empty($ctl->restore()['restore_error']));
    $_REQUEST = [];
    $dirs = [];
    $v = $ctl->restore();
    checkBackup('fresh empty view clears previous errors', ($v['restore_error'] ?? null) === '' && $v['cmd'] === '');
    $shell = "'php' -f '/panel files/framework/shell.php'";
    unset($GLOBALS['node_cfg']);
    $v = $ctl->addForm();
    checkBackup('default local target on fresh install', $v['dir'] === '/backup/');
} finally {
    if (is_dir($dir)) rmdir($dir);
}

$r = endpoint('command');
$expected = $shell . ' backup all' . (DIRECTORY_SEPARATOR === '\\' ? '' : ' &');
checkBackup('command suitable for text() copying', ($r['result'] ?? null) === true && $r['code'] === 'OK'
    && strpos($r['msg'], "\n" . $expected) !== false && strpos($r['msg'], '<pre>') === false);
foreach (['missing', 'blank', 'encoding'] as $mode) {
    $r = endpoint($mode);
    checkBackup("$mode command reports failure", ($r['result'] ?? null) === false && !empty($r['msg']) && $r['code'] !== 'OK');
}
$r = endpoint('vhosts');
checkBackup('valid contiguous vhost list', $r === ['vhs' => [['name' => 'site-1'], ['name' => 'site.3']], 'count' => 2]);
foreach (['none', 'exception'] as $mode) {
    $r = endpoint($mode);
    checkBackup("$mode: preserve empty list contract and identify failure",
        $r === ['vhs' => [], 'count' => 0, 'error' => 'LIST_UNAVAILABLE']);
}
checkBackup('empty vhost list is not a query failure', endpoint('empty') === ['vhs'=>[], 'count'=>0]);
checkBackup('unique vhosts in original order', endpoint('duplicate') === ['vhs'=>[['name'=>'a'],['name'=>'2']], 'count'=>2]);
// Use only a local fixture when WMI is unavailable; never query the host's real WMI service.
require $web . '/framework/lib/sysinfo.lib.php';
if (!class_exists('COM', false)) {
    checkBackup('Windows without com_dotnet', sys_windows() === false);
    class COM {
        public static $mode = 'down';
        public function ConnectServer() {
            if (self::$mode === 'down') throw new RuntimeException('WMI unavailable');
            return $this;
        }
        public function Get($name) {
            $data = $name === 'Win32_Processor' ? ['LoadPercentage' => '32'] : [
                'LastBootUpTime' => gmdate('YmdHis', time() - 3700) . '.000000+000',
                'TotalVisibleMemorySize' => '4096', 'FreePhysicalMemory' => '1024',
            ];
            if (self::$mode === 'missing') $data = [];
            return new class($data) {
                public $Properties_ = [];
                private $row;
                public function __construct($data) {
                    $this->row = (object) $data;
                    foreach (array_keys($data) as $key) $this->Properties_[] = (object) ['Name' => $key];
                    $this->Properties_[] = (object) ['Name' => 'UnusedProperty'];
                }
                public function Instances_() { return [$this->row]; }
            };
        }
    }
    checkBackup('WMI service unavailable', sys_windows() === false);
    COM::$mode = 'missing';
    checkBackup('incomplete WMI data', sys_windows() === false);
    COM::$mode = 'ready';
    $r = sys_windows();
    checkBackup('WMI memory and load', is_array($r) && $r['memPercent'] == 75 && $r['loadAvg'] === '32%');
}
echo "backup controller and Windows fallback: " . ($checks - $failures) . "/$checks passed\n";
exit($failures ? 1 : 0);
