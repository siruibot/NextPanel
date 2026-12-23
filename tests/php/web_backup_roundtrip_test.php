<?php
// 独立 CLI 测试；仅运行站点备份和恢复，不启动面板或加载实际 shell 服务。
if (PHP_SAPI !== 'cli') {
    exit(1);
}

function checkRoundtrip($ok, $message)
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

class API
{
    public function __destruct() {}
}

// 保留 runtime.php 的 apicall 分派和归档检查，只替换 whmshell 服务边界。
class Container
{
    public static function getinstance()
    {
        static $instance;
        return $instance ?? ($instance = new self());
    }

    public function newObj($module, $class, $multiple)
    {
        checkRoundtrip($module === 'api' && strtolower($class) === 'shellapi', '非预期服务调用');
        return $this;
    }

    public function whmshell($action, $name, $attr)
    {
        $file = SYS_ROOT . '/full/site.web.7z.001';
        $dest = SYS_ROOT . '/restored';
        checkRoundtrip($action === 'restore' && $name === 'site' && $attr['file'] === $file
            && $attr['out_dir'] === $dest && $attr['mode'] === '-aos', '恢复参数不符');
        checkRoundtrip(file_get_contents($dest . '/site.txt') === "资料/中文 文件.txt\n", '归档清单不符');
        exec(SEVEN_ZIP_DIR . '7z x -y -aos -o' . escapeshellarg($dest) . ' ' . escapeshellarg($file), $out, $status);
        checkRoundtrip($status === 0, '7z 解包失败: ' . implode("\n", $out));
        return $this;
    }

    public function get($key)
    {
        checkRoundtrip($key === 'session', '非预期结果字段');
        return 'local';
    }

    public function query($session, $name)
    {
        checkRoundtrip($session === 'local' && $name === 'site', '非预期查询');
        return $this;
    }

    public function getCode() { return '200'; }
}

function invokeWeb($class, $method, $properties, $root)
{
    $ref = new ReflectionClass($class);
    $api = $ref->newInstanceWithoutConstructor();
    foreach ($properties + ['os' => 'lin', 'kangle_bin_dir' => SEVEN_ZIP_DIR] as $key => $value) {
        $ref->getProperty($key)->setValue($api, $value);
    }
    return $ref->getMethod($method)->invoke($api, ['name' => 'site', 'doc_root' => $root]);
}

putenv('LC_ALL=C.UTF-8');
exec('command -v 7z', $bin, $status);
checkRoundtrip($status === 0 && preg_match('~^/[a-zA-Z0-9_./+-]+/7z$~D', $bin[0]), '需要 PATH 中有可直接调用的 7z');
define('SEVEN_ZIP_DIR', dirname($bin[0]) . '/');
$cwd = getcwd();
$tmp = exec('mktemp -d /tmp/nextpanel-web.XXXXXXXXXX', $output, $status);
checkRoundtrip($status === 0 && preg_match('~^/tmp/nextpanel-web\.[a-zA-Z0-9]{10}$~D', $tmp), 'mktemp 失败');
try {
    define('SYS_ROOT', $tmp);
    define('S_IFDIR', 0040000);
    $__core_env = ['DEBUG' => false];
    checkRoundtrip(chdir($tmp) && mkdir('api') && touch('api/shell.api.php'), '初始化隔离目录失败');
    $framework = dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp/framework';
    require $framework . '/runtime.php';
    restore_exception_handler();
    require $framework . '/api/backup.api.php';
    // 两个 API 均定义了相同的 MYSQL_LIST_FILE。
    set_error_handler(static function ($level, $message) {
        return $level === E_WARNING && $message === 'Constant MYSQL_LIST_FILE already defined';
    });
    try {
        require $framework . '/api/restore.api.php';
    } finally {
        restore_error_handler();
    }

    $source = $tmp . '/source';
    $dest = $tmp . '/restored';
    $path = '资料/中文 文件.txt';
    $content = "站点备份与恢复\n第二行\r\n";
    checkRoundtrip(mkdir('full') && mkdir($dest) && mkdir($source . '/资料', 0700, true), '创建目录失败');
    checkRoundtrip(file_put_contents($source . '/' . $path, $content) === strlen($content), '写入样本失败');
    $archive = invokeWeb(BackupAPI::class, 'backupWeb', [
        'key' => 'all', 'filesavedir' => $tmp . '/full/',
        'setting' => ['last_all_time' => 0, 'backup_last_time' => 0, 'backup_passwd' => '', 'showCmd' => ''],
    ], $source);
    checkRoundtrip($archive === $tmp . '/full/site.web.7z' && is_file($archive . '.001')
        && filesize($archive . '.001') > 0, '未生成预期归档分卷');
    checkRoundtrip(chdir($tmp) && unlink($source . '/' . $path), '移除源文件失败');
    $restore = [
        'backup_dir' => $tmp . '/', 'restore_dir' => ['full'],
        'setting' => ['backup_passwd' => '', 'outcmd' => ''],
    ];
    $ok = invokeWeb(RestoreAPI::class, 'restoreWeb', $restore, $dest);
    checkRoundtrip($ok === true && !file_exists($dest . '/site.txt'), '站点恢复或清单清理失败');
    checkRoundtrip(is_file($dest . '/' . $path) && file_get_contents($dest . '/' . $path) === $content,
        '恢复后的中文路径或文件内容不符');
    $changed = "本地更新\n";
    checkRoundtrip(file_put_contents($dest . '/' . $path, $changed) === strlen($changed), '更新文件失败');
    $ok = invokeWeb(RestoreAPI::class, 'restoreWeb', $restore, $dest);
    checkRoundtrip($ok === true && !file_exists($dest . '/site.txt')
        && file_get_contents($dest . '/' . $path) === $changed, '重复恢复未保留本地修改或清理清单');
} finally {
    chdir($cwd);
    exec('rm -rf -- ' . escapeshellarg($tmp), $cleanup, $status);
    checkRoundtrip($status === 0, '清理临时目录失败');
}
echo "web_backup_roundtrip_test: OK\n";
