<?php
/**
 * acme.sh 证书自动部署脚本
 *
 * 遍历 /root/.acme.sh 下所有证书，把每个证书同步到绑定该域名的 vhost 站点目录，
 * 并更新 vhost 表的 certificate / certificate_key / port 字段，最后 reload kangle。
 *
 * 推荐通过 crond 每天调用一次：
 *   /vhs/kangle/bin/renew_ssl.sh
 */
if (php_sapi_name() !== 'cli') {
    exit('CLI only');
}

define('SYS_ROOT', '/vhs/kangle/nodewww/webftp/framework');
require_once SYS_ROOT . '/runtime.php';

$acmeHome = '/root/.acme.sh';
$changed = false;
/* 部署失败会写入这里，脚本结束前统一通知；同一错误 24 小时内只发一次，
 * 避免每日 cron 反复刷屏。 */
$notify_failures = array();

/**
 * 发送证书部署失败通知（按消息内容去重 24 小时）。
 * 状态文件存放在 safe_dir（/vhs/kangle/etc），随面板数据持久化。
 */
function cert_notify_failures($failures)
{
    if (empty($failures) || !is_array($failures)) {
        return;
    }

    $base = isset($GLOBALS['safe_dir']) ? rtrim($GLOBALS['safe_dir'], '/\\') : '';
    if ($base === '') {
        return;
    }

    $state_file = $base . '/cert_notify_state.json';
    $state = array();

    if (is_file($state_file)) {
        $raw = @file_get_contents($state_file);
        $tmp = json_decode((string) $raw, true);
        if (is_array($tmp)) {
            $state = $tmp;
        }
    }

    $now = time();
    $fresh = array();

    foreach ($failures as $msg) {
        $msg = (string) $msg;
        $key = md5($msg);
        $last = isset($state[$key]) ? intval($state[$key]) : 0;

        if ($last > 0 && $now - $last >= 86400) {
            unset($state[$key]);
            $last = 0;
        }

        if ($last === 0) {
            $fresh[$key] = $msg;
        }
    }

    if (empty($fresh)) {
        return;
    }

    $ret = apicall('notify', 'send', array('证书续期部署失败', implode("\n", $fresh)));
    $sent = is_array($ret) && !empty($ret['success']);

    /* 发送成功才记时间：渠道暂时不可用时下一次 cron 仍会重试；
     * 未配置渠道时也保持每次尝试，开销仅为查询渠道表。 */
    if ($sent) {
        foreach ($fresh as $key => $msg) {
            $state[$key] = $now;
        }

        // 顺手清理 7 天前的旧状态，避免文件无限增长。
        foreach ($state as $key => $ts) {
            if ($now - intval($ts) > 7 * 86400) {
                unset($state[$key]);
            }
        }

        @file_put_contents($state_file, json_encode($state), LOCK_EX);
        @chmod($state_file, 0600);
    }
}

if (!is_dir($acmeHome)) {
    echo "[apply_all_acme_certs] acme.sh home not found: {$acmeHome}\n";
    exit(0);
}

$dh = opendir($acmeHome);
if (!$dh) {
    echo "[apply_all_acme_certs] cannot open acme home\n";
    exit(1);
}

function getDomainFromConf($confFile)
{
    $conf = @parse_ini_file($confFile);
    if (!empty($conf['Le_Domain'])) {
        return $conf['Le_Domain'];
    }
    return basename(dirname($confFile));
}

function findVhostByDomain($domain)
{
    /* 每个证书都重新遍历全部站点并逐站点查 vhostinfo，是 O(证书数 × 站点数)
     * 的数据库查询；同一次 cron 运行内站点/绑定域名不会变化，构建一次
     * domain => vhost 映射后复用，避免大量证书续期时拖慢面板数据库。 */
    static $map = null;

    if ($map === null) {
        $map = array();
        $vhosts = daocall('vhost', 'listVhostNotcdn', array());

        if (is_array($vhosts)) {
            foreach ($vhosts as $v) {
                if (!is_array($v) || empty($v['name']) || !is_scalar($v['name'])) {
                    continue;
                }

                $domains = daocall('vhostinfo', 'getDomain', array(strval($v['name'])));

                if (!is_array($domains)) {
                    continue;
                }

                foreach ($domains as $d) {
                    if (!is_array($d) || !isset($d['name']) || !is_scalar($d['name'])) {
                        continue;
                    }

                    $key = strtolower(trim(strval($d['name'])));

                    if ($key !== '' && !isset($map[$key])) {
                        $map[$key] = $v;
                    }
                }
            }
        }
    }

    $domain = is_scalar($domain) ? strtolower(trim(strval($domain))) : '';
    return ($domain !== '' && isset($map[$domain])) ? $map[$domain] : null;
}

function ensureDocRoot($docRoot, $uid, $gid)
{
    $uid = intval($uid);
    $gid = intval($gid);
    if (!is_dir($docRoot)) {
        if (!@mkdir($docRoot, 0750, true)) {
            return false;
        }
    }
    @chown($docRoot, $uid);
    @chgrp($docRoot, $gid);
    return true;
}

while (($entry = readdir($dh)) !== false) {
    if ($entry === '.' || $entry === '..' || $entry === 'account.conf' || $entry === 'ca') {
        continue;
    }
    $domainDir = $acmeHome . '/' . $entry;
    if (!is_dir($domainDir)) {
        continue;
    }
    $confFile = $domainDir . '/' . $entry . '.conf';
    $crtFile  = $domainDir . '/fullchain.cer';
    $keyFile  = $domainDir . '/' . $entry . '.key';
    if (!file_exists($confFile) || !file_exists($crtFile) || !file_exists($keyFile)) {
        continue;
    }

    $domain = getDomainFromConf($confFile);
    $user = findVhostByDomain($domain);
    if (empty($user) || empty($user['doc_root'])) {
        echo "[apply_all_acme_certs] skip {$domain}: no matching vhost\n";
        continue;
    }

    $certificate = @file_get_contents($crtFile);
    $certificate_key = @file_get_contents($keyFile);
    if (!$certificate || !$certificate_key) {
        echo "[apply_all_acme_certs] skip {$domain}: cannot read cert/key\n";
        $notify_failures[] = "{$domain}: 无法读取 acme 证书/私钥文件";
        continue;
    }

    $docRoot = rtrim($user['doc_root'], '/');
    if (!ensureDocRoot($docRoot, $user['uid'], $user['gid'])) {
        echo "[apply_all_acme_certs] skip {$domain}: cannot ensure doc_root\n";
        $notify_failures[] = "{$domain}: 无法准备站点目录 {$docRoot}";
        continue;
    }

    $crt_target = $docRoot . '/ssl.crt';
    $key_target = $docRoot . '/ssl.key';

    // 成对切换：证书与私钥必须同时生效。逐个 rename 时若第二次失败（磁盘 / 权限），
    // 会留下「新私钥 + 旧证书」，TLS 握手直接失败直到下一次续期。统一交给
    // ep_replace_cert_pair()：随机临时名写满校验 + 随机备份旧文件对，任一步失败
    // 立即恢复原证书对；旧文件不存在（首次部署）时直接放入新证书对。
    // 临时文件归属通过回调 chown/chgrp 给站点用户；私钥权限固定 0600，
    // 与面板侧部署（vhost.api::setSystemFile 的 0600）保持一致。
    $pair_err = ep_replace_cert_pair($crt_target, $key_target, $certificate, $certificate_key, 0644, 0600,
        function ($crt_tmp, $key_tmp) use ($user) {
            @chown($crt_tmp, intval($user['uid']));
            @chgrp($crt_tmp, intval($user['gid']));
            @chown($key_tmp, intval($user['uid']));
            @chgrp($key_tmp, intval($user['gid']));
        });

    if ($pair_err !== '') {
        echo "[apply_all_acme_certs] skip {$domain}: replace cert/key failed ({$pair_err})\n";
        $notify_failures[] = "{$domain}: 替换证书/私钥失败（已回滚旧证书）";
        continue;
    }

    $arr = array('certificate' => 'ssl.crt', 'certificate_key' => 'ssl.key');
    $port = isset($user['port']) ? trim($user['port']) : '';
    if ($port === '') {
        $arr['port'] = '80,443s';
    } else {
        // 按逗号分词：站点端口里若有普通 "443"（未带 s），直接追加 ",443s" 会生成
        // "80,443,443s" 两个 443 条目，kangle 可能绑定失败或只认明文监听。
        // 这里把已有的 443 原地升级为 443s，缺失时才追加。
        $parts = array_map('trim', explode(',', $port));
        $has443 = false;
        foreach ($parts as $i => $p) {
            if ($p === '443' || $p === '443s') {
                $parts[$i] = '443s';
                $has443 = true;
            }
        }
        if (!$has443) {
            $parts[] = '443s';
        }
        $arr['port'] = implode(',', $parts);
    }
    /* 证书文件已原子替换成功，但 vhost 记录里的 certificate/certificate_key/port
     * 更新失败必须显式告警：否则脚本静默继续，数据库仍指向旧配置或未启用 443s，
     * 站点实际未切到新证书。 */
    $upd_ok = daocall('vhost', 'updateVhost', array($user['name'], $arr));

    if (!$upd_ok) {
        echo "[apply_all_acme_certs] WARN: {$domain}: update vhost db failed\n";
        $notify_failures[] = "{$domain}: 证书已替换但更新 vhost 配置失败";
        // 文件已变更，保持重载以让已有证书路径的站点生效，同时保留失败通知。
        $changed = true;
        continue;
    }

    echo "[apply_all_acme_certs] applied {$domain} -> {$user['name']}\n";
    $changed = true;
}
closedir($dh);

if ($changed) {
    echo "[apply_all_acme_certs] reloading kangle...\n";
    // 必须回读 sync_all_vhost 的结果：历史实现忽略返回值，reload 失败时脚本仍
    // 以 0 退出，cron 日志看起来一切正常，实际新证书没有加载、站点继续用旧证书。
    $reload_out = array();
    $reload_rc = 0;
    exec('/vhs/kangle/bin/sync_all_vhost.sh 2>&1', $reload_out, $reload_rc);
    if ($reload_rc !== 0) {
        echo "[apply_all_acme_certs] WARN: sync_all_vhost 失败(rc={$reload_rc})，证书已写入但 kangle 未重载：\n";
        echo implode("\n", array_slice($reload_out, -20)) . "\n";
        $notify_failures[] = 'kangle 重载失败（rc=' . $reload_rc . '）：新证书已写入但未生效';
        cert_notify_failures($notify_failures);
        exit(1);
    }
    echo "[apply_all_acme_certs] kangle reloaded\n";
} else {
    echo "[apply_all_acme_certs] no cert changed\n";
}

cert_notify_failures($notify_failures);
exit(0);
