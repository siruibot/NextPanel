<?php
// pure-authd extauth 协议：认证失败也必须完整返回 auth_ok:0 与 end。
function pureftp_auth_deny()
{
    echo "auth_ok:0\nend\n";
    exit(0);
}

$account = getenv('AUTHD_ACCOUNT');
$password = getenv('AUTHD_PASSWORD');
if ($account === false || $password === false) {
    pureftp_auth_deny();
}

// 测试与隔离部署可显式改库路径；生产默认仍是面板唯一的 vhs.db。
$db_path = getenv('NEXPANEL_VHS_DB');
if ($db_path === false || $db_path === '') {
    $db_path = '/vhs/kangle/etc/vhs.db';
}

try {
    $pdo = new PDO('sqlite:' . $db_path, null, null, array(
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ));
    $stmt = $pdo->prepare('SELECT passwd, doc_root, uid, gid, ftp_connect, ftp_usl, ftp_dsl, ftp_subdir FROM vhost WHERE name = ? AND ftp = 1 LIMIT 1');
    $stmt->execute(array($account));
    $row = $stmt->fetch(PDO::FETCH_NUM);
} catch (Throwable $e) {
    pureftp_auth_deny();
}

if (!is_array($row) || !is_scalar($row[0])) {
    pureftp_auth_deny();
}

$stored = strtolower((string) $row[0]);
if (strlen($stored) !== 32 || !hash_equals($stored, md5($password))) {
    pureftp_auth_deny();
}

/* doc_root / ftp_subdir 来自 vhs.db，但历史脏数据或越权写入仍可能带
 * `..`、反斜杠或控制字符：extauth 协议按行解析，换行可伪造 auth_ok/dir
 * 字段。这里在输出前归一化，越界/控制字符一律拒绝该账号。 */
$doc_root = is_scalar($row[1]) ? rtrim(strval($row[1]), '/') : '';
$ftp_subdir = is_scalar($row[7]) ? strval($row[7]) : '';

if ($doc_root === '' || $doc_root[0] !== '/'
    || strpos($doc_root, '\\') !== false
    || preg_match('/[\x00-\x1F\x7F]/', $doc_root)
    || preg_match('#(^|/)\.\.(/|$)#', $doc_root)) {
    pureftp_auth_deny();
}

$sub = str_replace('\\', '/', $ftp_subdir);

if (preg_match('/[\x00-\x1F\x7F]/', $sub)) {
    pureftp_auth_deny();
}

$parts = array();

foreach (explode('/', $sub) as $seg) {
    if ($seg === '' || $seg === '.') {
        continue;
    }

    if ($seg === '..') {
        pureftp_auth_deny();
    }

    $parts[] = $seg;
}

$dir = $doc_root;

if (count($parts) > 0) {
    $dir .= '/' . implode('/', $parts);
}

$dir .= '/./';
printf(
    "auth_ok:1\ndir:%s\nuid:%d\ngid:%d\nper_user_max:%d\nthrottling_bandwidth_ul:%d\nthrottling_bandwidth_dl:%d\nend\n",
    $dir,
    intval($row[2]),
    intval($row[3]),
    intval($row[4]),
    intval($row[5]) * 1024,
    intval($row[6]) * 1024
);
