<?php
$web = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp';
define('SYS_ROOT', $web . '/framework');
require SYS_ROOT . '/tpl.php';

function needRole($role) {}
function ep_json_for_script($value) { return json_encode($value, JSON_HEX_TAG); }
function ep_js_source($value) { return (string) $value; }
class Control
{
    public $_tpl;
    public function __construct($tpl) { $this->_tpl = $tpl; }
    public function fetch($file) { return $this->_tpl->fetch($file); }
}
foreach (['backup', 'backupremote', 'notify', 'admincron'] as $module) {
    require $web . '/admin/control/' . $module . '.ctl.php';
}
function ep_request_str($key, $default = '') { return $_REQUEST[$key] ?? $default; }
function is_https() { return false; }
function daocall($dao, $method, $args)
{
    global $settings;
    switch ("$dao.$method") {
        case 'setting.getAll': return $settings;
        case 'setting.get': return $settings[$args[0]] ?? null;
        case 'notifychannel.ensureTable': return true;
        case 'notifychannel.get': return ['id' => $args[0], 'name' => 'Ops & QA', 'type' => 'smtp', 'enabled' => 1];
        case 'admincron.get': return ['id' => $args[0], 'name' => 'daily', 'cmd' => 'echo A & B',
            'type' => 'shell', 'cron' => '15 2 * * *', 'flock' => 0];
    }
    throw new LogicException("Unexpected DAO $dao.$method");
}
function apicall($api, $method, $args)
{
    switch ("$api.$method") {
        case 'admincron.ensureTable': return true;
        case 'remotestorage.cron_exists': return !empty($GLOBALS['settings']);
        case 'notify.decodeConfig': return ['host' => 'mail.example.test', 'secure' => 'tls', 'pass' => 'fixture-secret'];
    }
    throw new LogicException("Unexpected API $api.$method");
}
function checkForm($html, $expected, $absent = [])
{
    foreach ($expected as $text) {
        if (strpos($html, $text) === false) {
            throw new RuntimeException("Missing field: $text");
        }
    }
    foreach (array_merge(['fixture-secret'], $absent) as $text) {
        if (strpos($html, $text) !== false) {
            throw new RuntimeException("Unexpected output: $text");
        }
    }
}

$compile = sys_get_temp_dir() . '/np-operations-' . bin2hex(random_bytes(8));
mkdir($compile, 0700);
$errors = [];
set_error_handler(function ($level, $message, $file, $line) use (&$errors) {
    $errors[] = basename($file) . ":$line $message";
}, E_ALL);
try {
    $tpl = TPL::template_config($web . '/admin/view/default');
    $tpl->setCompileDir($compile);
    foreach (['backup/index.html', 'backup/remote.html', 'notify/from.html', 'admincron/from.html'] as $file) {
        $tpl->clearAllAssign();
        $tpl->assign('role', ['admin' => 'demo']);
        $tpl->assign('setting', []);
        checkForm($tpl->fetch($file), ['<form']);
    }
    foreach ([false, true] as $edit) {
        $_REQUEST = $edit ? ['id' => '42'] : [];
        $settings = $edit ? ['backup' => 1, 'backup_hour' => 9, 'backup_dir' => '/data/a&b',
            'backup_save_place' => 'lr', 'backup_remote_type' => 's3', 's3_bucket' => 'ops-bucket',
            's3_secret_key' => 'fixture-secret', 'ftp_passwd' => 'fixture-secret', 'backup_date' => 12] : [];
        $tpl->clearAllAssign();
        $tpl->assign('role', ['admin' => 'demo']);
        checkForm((new BackupControl($tpl))->addForm(), $edit ? [
            'name="backup_dir" value="/data/a&amp;b"', "value='9' selected", 'value="lr" checked', 'name="backup_date" value="12"',
        ] : ["value='0' selected", 'name="backup_date" value="24"', 'name="backup_save_day" value="30"']);
        $tpl->clearAllAssign();
        $tpl->assign('role', ['admin' => 'demo']);
        checkForm((new BackupremoteControl($tpl))->addForm(), $edit ? [
            'value="s3" selected', 'id="s3_bucket" size="18" value="ops-bucket"', '已保存（留空表示不修改）',
        ] : ['value="ftp" selected', 'id="sftp_port" size="5" value="22"', 'id="s3_region" size="16" value="auto"']);
        $tpl->clearAllAssign();
        $tpl->assign('role', ['admin' => 'demo']);
        checkForm((new NotifyControl($tpl))->addFrom(), $edit ? [
            '编辑通知渠道 #42', 'value="Ops &amp; QA"', 'name="smtp_host" value="mail.example.test"', 'value="tls" selected',
        ] : ['新增通知渠道', 'value="webhook" selected', 'value="POST" selected']);
        $tpl->clearAllAssign();
        $tpl->assign('role', ['admin' => 'demo']);
        $cron = new AdmincronControl($tpl);
        $lock = 'name="flock" value="1" checked';
        checkForm($edit ? $cron->editForm() : $cron->addForm(), $edit ? [
            'id="task_id" value="42"', 'value="shell" selected', 'echo A &amp; B', "parseCron('15 2 * * *')",
        ] : ['value="url" selected', $lock, "parseCron('*/5 * * * *')"], $edit ? [$lock] : []);
    }
} finally {
    restore_error_handler();
    foreach (glob($compile . '/*') as $file) { unlink($file); }
    rmdir($compile);
}
if ($errors) {
    throw new RuntimeException(implode("\n", array_unique($errors)));
}
echo "operations_render_test: OK\n";
