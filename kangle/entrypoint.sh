#!/bin/bash
# kangle/entrypoint.sh
# 主容器启动脚本（CentOS 7，无 systemd/supervisord）：
#   1) 重建运行时目录（data/kangle 的 tar 已排除 var/tmp）
#   2) 启动依赖服务：memcached + crond
#   3) 可选注入 kangle admin 密码（覆盖默认 'kangle'）
#   4) 注册 NextPanel sync_flow 定时任务（用主容器内置 /usr/bin/php74 执行，自带 mysql 驱动）
#   5) 拉起 kangle，并在进程退出时让容器失败重启
set -e
set -o pipefail

# 强制 C locale：内置 PHP 7.4 已 EOL，无法获得 CVE-2026-128988（遗留多字节
# 字符集下 escapeshellcmd/escapeshellarg 转义绕过）修复；同时避免宿主管辖环境
# 传入 zh_CN.GBK/Big5/SJIS 等 locale 后让 shell 与 PHP 对字节解释不一致。
# 使用 C 而非 C.UTF-8：CentOS 7 最小镜像不保证内置 C.UTF-8，C 一定存在。
export LANG=C
export LC_ALL=C

# 统一日志前缀，便于 docker logs / journald 里按时间线排查
log()  { printf '%s [entrypoint] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }
warn() { printf '%s [entrypoint] WARN: %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >&2; }

# 镜像内置 PHP（Remi 7.4，带 mysqli/sqlite），后面多处复用，先解析一次。
PHP_BIN=""
for cand in /usr/bin/php74 /usr/bin/php; do
    if [ -x "$cand" ]; then PHP_BIN="$cand"; break; fi
done
if [ -z "$PHP_BIN" ]; then
    warn "未找到 PHP 运行时（php74/php），部分初始化将被跳过"
fi

# 运行时目录（tar 包已排除，需重建）
# 注意：NextPanel 框架在 framework/runtime.php 中运行时强制
#   session_save_path(SYS_ROOT . '/../../tmp/')
# 即 /vhs/kangle/nodewww/tmp，该目录必须存在否则会话无法落盘、
# 后台登录后会被踢回登录页。一并预建 /vhs/kangle/sessions 作为通用兜底。
mkdir -p /vhs/kangle/var /vhs/kangle/tmp /vhs/kangle/nodewww/tmp /vhs/kangle/sessions
# 会话目录需要多用户可写，但必须加 sticky（等价 /tmp 语义）：
# 防止其它站点用户删除 / 替换别人的 session 文件（会话劫持 / 篡改）。
chmod 1777 /vhs/kangle/nodewww/tmp /vhs/kangle/sessions 2>/dev/null || true
chown -R root:root /vhs/kangle 2>/dev/null || true
chmod -R u+w /vhs/kangle 2>/dev/null || true

# 面板 fatal/未捕获异常日志：单文件超过 10MiB 时轮转一次，避免长期运行无限增长。
PHP_ERR_LOG="/vhs/kangle/var/log/php-error.log"
if [ -f "$PHP_ERR_LOG" ] && [ "$(stat -c%s "$PHP_ERR_LOG" 2>/dev/null || echo 0)" -gt 10485760 ]; then
    mv -f "$PHP_ERR_LOG" "${PHP_ERR_LOG}.1" 2>/dev/null || true
fi
mkdir -p "$(dirname "$PHP_ERR_LOG")" 2>/dev/null || true
touch "$PHP_ERR_LOG" 2>/dev/null || true
chmod 640 "$PHP_ERR_LOG" 2>/dev/null || true

# ── /vhs/kangle/bin MySQL 客户端与 HTTP 下载工具软链自愈 ──
# data/kangle/bin/{mysqldump,mysql,mysqlbinlog,wget,curl} 是指向 /usr/bin/… 的绝对软链
# （backup/restore/cron/站点下载以 kangle_bin_dir 拼路径调用它们），真实二进制由镜像层
# 提供：MySQL 8.4.10 community client RPM（Dockerfile）+ yum wget/curl。
# 历史镜像未装 mysql 客户端 → 软链悬空 → mysqldump 127 被管道吞 → .sql.7z 全为空壳。
# 此处每次启动按镜像实际存在性重建缺失/悬空的链接（ln 幂等），镜像缺二进制时仅告警，
# 不阻断启动（备份属尽力而为功能）。老部署若 bin/ 目录被手工放过真实文件则不动。
for _bin in mysqldump mysql mysqlbinlog wget curl; do
    _link="/vhs/kangle/bin/${_bin}"
    _target="/usr/bin/${_bin}"
    if [ -e "$_link" ] && [ ! -L "$_link" ]; then
        continue  # 已是真实文件（老镜像遗留），尊重现状不覆盖
    fi
    if [ -x "$_target" ]; then
        if [ ! -x "$_link" ]; then
            rm -f "$_link" 2>/dev/null || true
            if ln -s "$_target" "$_link" 2>/dev/null; then
                echo "[entrypoint] repaired /vhs/kangle/bin/${_bin} -> ${_target}"
            else
                echo "[entrypoint] WARN: cannot repair /vhs/kangle/bin/${_bin} (read-only bind mount?)"
            fi
        fi
    elif [ -L "$_link" ]; then
        echo "[entrypoint] WARN: ${_target} missing in image, /vhs/kangle/bin/${_bin} is dangling"
    fi
done

# 确保 vhs.db 使用 NextPanel 完整表结构。
# kangle 内置的 vhs_sqlite 在发现空库时会创建极简的 vhost/vhost_info 表，
# 缺少 certificate/sync_seq 等 NextPanel 必需字段，导致后台 SSL、同步等功能异常。
# 因此在启动引擎核心前，若检测到 vhost 表缺少 certificate 字段，则备份后重新初始化。
VHS_DB="/vhs/kangle/etc/vhs.db"
VHS_SQL="/vhs/kangle/nodewww/webftp/admin/control/kangle.sql"
if [ -f /usr/bin/sqlite3 ] && [ -f "$VHS_SQL" ]; then
    HAS_CERT=$(sqlite3 "$VHS_DB" "PRAGMA table_info(vhost);" 2>/dev/null | grep -c '|certificate|' || true)
    if [ "${HAS_CERT:-0}" -eq 0 ]; then
        echo "[entrypoint] vhs.db schema incomplete (missing certificate column), reinitializing from kangle.sql..."
        _vhs_backup=""
        _vhs_reinit=1
        if [ -s "$VHS_DB" ]; then
            _vhs_backup="${VHS_DB}.bak.$(date +%s)"
            # 备份失败必须中止重建：vhs.db 含站点 / 用户 / 证书，DROP TABLE 后没有
            # 可用副本就永久丢失。历史实现不检查 cp 结果，磁盘满时 set -e 直接把容器
            # 打成重启循环；这里改为告警并保留现有库，优先保数据。
            if ! cp "$VHS_DB" "$_vhs_backup" 2>/dev/null || [ ! -s "$_vhs_backup" ]; then
                warn "vhs.db backup failed (disk/permission), skip reinitialization to protect existing data"
                _vhs_backup=""
                _vhs_reinit=0
            fi
        fi
        if [ "$_vhs_reinit" -eq 1 ]; then
            if sqlite3 -bail "$VHS_DB" "DROP TABLE IF EXISTS vhost; DROP TABLE IF EXISTS vhost_info;" \
                && sqlite3 -bail "$VHS_DB" < "$VHS_SQL"; then
                log "vhs.db reinitialized (backup: ${_vhs_backup:-none})"
            else
                warn "vhs.db reinitialization failed"
                if [ -n "$_vhs_backup" ] && [ -s "$_vhs_backup" ]; then
                    # 还原也可能失败（磁盘满 / 只读）：必须明确告知，避免用户以为
                    # 「已 restored」而实际数据库仍是空壳。
                    if cp "$_vhs_backup" "$VHS_DB" 2>/dev/null; then
                        warn "vhs.db restored from ${_vhs_backup}"
                    else
                        warn "vhs.db restore from ${_vhs_backup} FAILED, manual recovery required"
                    fi
                fi
            fi
        fi
    fi
fi

# 生成默认 HTTPS 证书，保证 443 监听可以正常建立 TLS（SNI 会替换为各站真实证书）
DEFAULT_SSL_CRT="/vhs/kangle/etc/default_ssl.crt"
DEFAULT_SSL_KEY="/vhs/kangle/etc/default_ssl.key"
if [ ! -s "$DEFAULT_SSL_CRT" ] || [ ! -s "$DEFAULT_SSL_KEY" ]; then
    if command -v openssl >/dev/null 2>&1; then
        # 默认证书属非关键启动项：生成失败（只读挂载/磁盘满/熵不足）只告警，
        # 不能让 set -e 直接终止容器启动。
        if openssl req -x509 -nodes -days 3650 -newkey rsa:2048 \
            -keyout "$DEFAULT_SSL_KEY" -out "$DEFAULT_SSL_CRT" \
            -subj /CN=default.kangle.local 2>/dev/null; then
            echo "[entrypoint] default SSL cert generated"
        else
            rm -f "$DEFAULT_SSL_KEY" "$DEFAULT_SSL_CRT" 2>/dev/null || true
            echo "[entrypoint] WARN: default SSL cert generation failed, continue without it"
        fi
    else
        echo "[entrypoint] WARN: openssl not found, skip default SSL cert generation"
    fi
fi

# 安装 acme.sh（如尚未安装）
#
# 供应链安全：禁止 `curl | sh`。固定版本 + sha256 校验后再执行安装脚本，
# 与 install.sh 的 acme.sh 安装策略保持一致。校验失败即放弃（fail-closed），
# 不阻断容器启动（证书功能可在面板侧稍后重试）。
ACME_VERSION="3.1.8"
ACME_SHA256="86aaff8ad8b4fd1c93a3fd376d2f7a90640d904fd84ccb28fdb60bdd72a1a3a7"
ACME_URL="https://codeload.github.com/acmesh-official/acme.sh/tar.gz/${ACME_VERSION}"
# 国内直连 codeload.github.com 常被重置：失败时依次尝试镜像前缀。
# NP_GIT_MIRRORS（空格分隔；置空 = 仅直连）与 NP_ACME_URL（整体覆盖下载地址）
# 都可经 docker-compose 的 env_file: .env 注入。
ACME_MIRRORS="${NP_GIT_MIRRORS-https://ghfast.top/ https://ghproxy.net/ https://gh-proxy.com/}"
if [ -n "${NP_ACME_URL:-}" ]; then
    ACME_URL="$NP_ACME_URL"
    ACME_MIRRORS=""
fi
acme_url_candidates() {
    printf '%s\n' "$ACME_URL"
    local m
    for m in $ACME_MIRRORS; do
        m="${m%/}"
        [ -n "$m" ] || continue
        printf '%s/%s\n' "$m" "$ACME_URL"
    done
}
install_acme_verified() {
    if ! command -v sha256sum >/dev/null 2>&1; then
        echo "[entrypoint] WARN: sha256sum not found, skip acme.sh install"
        return 1
    fi
    local tmp work got url
    # 容器内以 root 执行：临时路径必须随机。固定名可被站点用户预置符号链接，
    # curl 会跟随链接把文件写到容器内任意位置（如 config.xml），造成配置被覆盖。
    tmp="$(mktemp /tmp/acme.XXXXXX.tar.gz)" || return 1
    work="$(mktemp -d /tmp/acme-src.XXXXXX)" || { rm -f "$tmp"; return 1; }
    # 直连失败 / 校验不通过时依次尝试镜像；只有 sha256 与固定值一致才继续。
    got=""
    for url in $(acme_url_candidates); do
        echo "[entrypoint] downloading $url"
        if ! curl -fsSL --connect-timeout 10 --max-time 180 -o "$tmp" "$url"; then
            echo "[entrypoint] WARN: download failed, try next source"
            continue
        fi
        got="$(sha256sum "$tmp" | cut -d' ' -f1)"
        if [ "$got" = "$ACME_SHA256" ]; then
            break
        fi
        echo "[entrypoint] WARN: sha256 mismatch (got=$got), try next source"
        got=""
    done
    if [ "$got" != "$ACME_SHA256" ]; then
        echo "[entrypoint] WARN: acme.sh download/checksum failed for all sources, abort install"
        # 校验失败也要清掉已建的空工作目录，否则每次启动都会在 /tmp 残留一个目录。
        rm -rf "$work" "$tmp"
        return 1
    fi
    mkdir -p "$work"
    tar xzf "$tmp" -C "$work" || { rm -rf "$work" "$tmp"; return 1; }
    if ( cd "$work/acme.sh-${ACME_VERSION}" && ./acme.sh --install --home /root/.acme.sh --nocron >/dev/null 2>&1 ); then
        rm -rf "$work" "$tmp"
        return 0
    fi
    rm -rf "$work" "$tmp"
    return 1
}
# 以「可执行文件」为判据而不是目录：安装中途失败会留下 /root/.acme.sh 目录但没有
# acme.sh 二进制，旧写法只看目录存在就永不重装，续期脚本每天只能打印 not found。
if [ ! -x /root/.acme.sh/acme.sh ]; then
    if command -v curl >/dev/null 2>&1; then
        echo "[entrypoint] installing acme.sh ${ACME_VERSION} (verified) ..."
        if install_acme_verified; then
            /root/.acme.sh/acme.sh --set-default-ca --server letsencrypt >/dev/null 2>&1 || true
            echo "[entrypoint] acme.sh ${ACME_VERSION} installed"
        else
            echo "[entrypoint] WARN: acme.sh install failed (network/checksum), skip"
        fi
    else
        echo "[entrypoint] WARN: curl not found, skip acme.sh install"
    fi
fi

# 安装 acme.sh 自动续签 cron（容器 crontab 不持久化，每次启动写入一次）
RENEW_SSL_CRON="0 3 * * * /vhs/kangle/bin/renew_ssl.sh >> /vhs/kangle/var/log/renew_ssl.log 2>&1"
# 临界区：读 crontab → 过滤去重 → 写回。entrypoint 每次容器启动都会走到这里，
# 并发启动（recreate 重叠 / 多副本）时两个进程可能都读到「无任务」然后各写一行，
# 导致续期任务重复注册、一天续两次证书。用 flock 把临界区串行化；flock 不可用时
# 退化为无锁写入（单容器场景仍正确）。锁失败 / 写入失败均只告警，不阻断启动。
_install_renew_cron() {
    # 非关键项：crontab 写入失败只告警，不能阻断 kangle 启动。
    # 子 shell 继承 set -e/pipefail：全新容器 crontab 为空时 `crontab -l | grep -v`
    # 返回非 0，会中断后续 echo，最终用空内容覆盖 crontab，续期任务静默丢失。
    # 因此读取与过滤两步都显式兜底。
    # 去重：同时过滤 acme.sh 自注册的原生 --cron 行（含 .acme.sh / acme.sh），
    # 否则已有 acme.sh 续期任务时会被重复写入，一天续两次证书。
    if ( { crontab -l 2>/dev/null || true; } | grep -vE 'acme\.sh|renew_ssl\.sh' || true; echo "$RENEW_SSL_CRON" ) | crontab -; then
        echo "[entrypoint] acme.sh renewal cron installed"
    else
        echo "[entrypoint] WARN: acme.sh renewal cron install failed, skip"
    fi
}
if command -v crontab >/dev/null 2>&1; then
    RENEW_CRON_LOCK="/var/lock/ep-renew-cron.lock"
    mkdir -p /var/lock 2>/dev/null || true
    if command -v flock >/dev/null 2>&1; then
        (
            flock -n 9 || { echo "[entrypoint] WARN: 获取续期 cron 锁失败，跳过本次写入"; exit 0; }
            _install_renew_cron
        ) 9>"$RENEW_CRON_LOCK"
    else
        _install_renew_cron
    fi
else
    echo "[entrypoint] WARN: crontab not found, skip renewal cron"
fi

# 启动依赖服务：memcached + crond（kangle 运行时依赖）
# memcached 仅作本地依赖保留：只监听回环并关闭 UDP，避免同网段其它容器
# 连接/滥用或借 UDP 做反射放大。
memcached -u root -d -m 64 -l 127.0.0.1 -U 0 2>/dev/null || echo "[entrypoint] WARN: memcached start failed"
/usr/sbin/crond 2>/dev/null || echo "[entrypoint] WARN: crond start failed"

# ── 面板/引擎管理口令兜底 ──
# .env 缺失该变量（老部署升级 / 未用 install.sh）或仍是 .env.example 的公开
# 占位值（kangle / admin / 123456 / password）时，3311 会以公开默认口令对外
# 提供服务，等于把引擎核心管理面敞开。install.sh 正常路径写入的是强随机口令，
# 这里只兜底「没配 / 照抄模板」的情况：
#   - 优先复用已持久化的随机口令（bind mount，重启不变）；
#   - 没有则生成 32 位十六进制并落盘 0600；
#   - 输出到 stdout 由调用方赋值，不写日志，避免口令进入 docker logs。
# 另外：若 config.xml 里已是运维手动设置过的自定义口令，则一律不再改写，
# 避免「.env 里留了旧占位值」把线上可用口令改成随机值导致锁死。
panel_admin_password_is_weak()
{
    case "$1" in
        ''|kangle|admin|123456|password) return 0 ;;
    esac
    return 1
}

current_panel_admin_password()
{
    if [ -n "$PHP_BIN" ] && [ -f /vhs/kangle/etc/config.xml ]; then
        "$PHP_BIN" -r '$x=@simplexml_load_file($argv[1]); echo $x ? (string) $x->admin["password"] : "";' \
            /vhs/kangle/etc/config.xml 2>/dev/null || true
    elif [ -f /vhs/kangle/etc/config.xml ]; then
        sed -n "s/.*<admin[^>]*password='\([^']*\)'.*/\1/p" /vhs/kangle/etc/config.xml 2>/dev/null || true
    fi
}

resolve_panel_admin_password()
{
    _rp_pass="$1"

    if ! panel_admin_password_is_weak "$_rp_pass"; then
        printf '%s' "$_rp_pass"
        return 0
    fi

    _rp_file=/vhs/kangle/etc/.panel_admin_pass

    if [ -s "$_rp_file" ]; then
        _rp_saved="$(tr -d '\r\n' < "$_rp_file" 2>/dev/null || true)"

        if [ -n "$_rp_saved" ]; then
            printf '%s' "$_rp_saved"
            return 0
        fi
    fi

    _rp_gen="$(head -c 16 /dev/urandom 2>/dev/null | od -An -tx1 | tr -d ' \n' || true)"

    if [ -z "$_rp_gen" ]; then
        return 1
    fi

    ( umask 077; printf '%s\n' "$_rp_gen" > "$_rp_file" ) 2>/dev/null || true
    printf '%s' "$_rp_gen"
    return 0
}

# ── 凭据注入（原子、不可被特殊字符破坏）──
# 历史实现直接用 sed 替换：口令含 & / \ | 或 ' 时会污染配置，甚至把
# 整个 node.cfg.php 写成语法错误。这里优先用 PHP 做「回调替换 + 临时文件 + rename」：
#   - config.xml：按 XML 属性转义后写入；
#   - node.cfg.php：用 var_export 生成安全单引号字面量；
#   - PHP 不可用时才退回 sed，并对替换串做转义。
inject_secret_php()
{
    local mode="$1" file="$2" value="$3"
    [ -n "$PHP_BIN" ] && [ -f "$file" ] || return 1
    # 口令经 stdin 传入 PHP，绝不放进命令行参数：/proc/<pid>/cmdline 与 ps
    # 对容器内任意进程可见，argv 会短暂泄露面板管理员口令与 MySQL root 口令
    # （与 lib/panel.sh 的注入实现保持同一口径）。
    printf '%s' "$value" | "$PHP_BIN" -r '
        $mode = $argv[1]; $file = $argv[2];
        $value = stream_get_contents(STDIN);
        $data = @file_get_contents($file);
        if ($data === false) { exit(1); }
        $count = 0;
        if ($mode === "kangle") {
            $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_XML1, "UTF-8");
            if ($escaped === "" && $value !== "") { exit(5); }
            $new = preg_replace_callback(
                "/(<admin\b[^>]*\bpassword=\x27)[^\x27]*(\x27)/",
                function ($m) use ($escaped) { return $m[1] . $escaped . $m[2]; },
                $data, 1, $count
            );
        } else {
            $key = ($mode === "db") ? "db_passwd" : "passwd";
            $new = preg_replace_callback(
                "/^(\\s*\\x27" . $key . "\\x27\\s*=>\\s*)\\x27(?:[^\\x27\\\\\\\\]|\\\\\\\\.)*\\x27/m",
                function ($m) use ($value) { return $m[1] . var_export($value, true); },
                $data, -1, $count
            );
        }
        if ($new === null || $count < 1) { exit(2); }
        $tmp = $file . ".tmp." . getmypid();
        // 磁盘满时 file_put_contents 返回已写字节数而非 false；短写后 rename 上位
        // 会留下截断的 config.xml / node.cfg.php，而入口脚本仍记为「已注入」。
        if (@file_put_contents($tmp, $new, LOCK_EX) !== strlen($new)) { @unlink($tmp); exit(3); }
        @chmod($tmp, fileperms($file) & 0777);
        if (!@rename($tmp, $file)) { @unlink($tmp); exit(4); }
        exit(0);
    ' "$mode" "$file" "$value"
}

inject_secret_sed()
{
    local file="$1" mode="$2" value="$3" raw="$3"
    [ -f "$file" ] || return 1
    # 转义 sed 替换串中的 \ & 及分隔符 | #（口令含 # 时未转义会让整条 sed 失效，
    # 配置保留旧口令而入口脚本仍打印「已注入」，用户改密后无法登录）
    value="$(printf '%s' "$value" | sed -e 's/[\\&|#]/\\&/g')"
    if [ "$mode" = "kangle" ]; then
        sed -i -E "s#(<admin [^>]*password=')[^']*(')#\1${value}\2#" "$file" 2>/dev/null || true
    elif [ "$mode" = "db" ]; then
        sed -i -E "s#('db_passwd'[[:space:]]*=>[[:space:]]*')[^']*(')#\1${value}\2#g" "$file" 2>/dev/null || true
    else
        sed -i -E "s#('passwd'[[:space:]]*=>[[:space:]]*')[^']*(')#\1${value}\2#g" "$file" 2>/dev/null || true
    fi
    # 回读：字段缺失 / 属性用双引号时 sed 不会替换但仍返回 0，
    # 原实现据此让调用方打印「已注入」，实际仍是旧口令。
    grep -Fq -- "$raw" "$file" 2>/dev/null
}

inject_secret()
{
    local mode="$1" file="$2" value="$3" rc=0
    [ -n "$value" ] || return 0
    if inject_secret_php "$mode" "$file" "$value"; then
        return 0
    else
        rc=$?
    fi
    if [ "$rc" -eq 1 ] || [ "$rc" -eq 2 ]; then
        # PHP 不存在或未命中（例如老配置没有 admin 节点），才允许 sed 兜底
        if inject_secret_sed "$file" "$mode" "$value"; then
            return 0
        fi
        warn "凭据写入失败（PHP 不可用且 sed 未命中，mode=$mode file=$file），保留原配置"
        return 1
    fi
    warn "凭据写入失败（mode=$mode file=$file rc=$rc），保留原配置"
    return 1
}

if [ -n "$KANGLE_ADMIN_PASSWORD" ]; then
    # 公开弱口令（照抄 .env.example）不得直接生效：替换为持久化随机口令。
    # 但若线上 config.xml 已是自定义口令，说明此前的部署已正常工作，此时
    # 一律保持现状（只提示），避免把运维口令改成随机值导致锁死。
    if panel_admin_password_is_weak "$KANGLE_ADMIN_PASSWORD"; then
        if ! panel_admin_password_is_weak "$(current_panel_admin_password)"; then
            log "KANGLE_ADMIN_PASSWORD 为公开占位值，但 config.xml 已是自定义口令，保持现状"
        else
            _rp_new="$(resolve_panel_admin_password "$KANGLE_ADMIN_PASSWORD" || true)"

            if [ -n "$_rp_new" ] && ! panel_admin_password_is_weak "$_rp_new"; then
                KANGLE_ADMIN_PASSWORD="$_rp_new"
                warn "KANGLE_ADMIN_PASSWORD 为公开弱口令，已改用随机口令（存于 /vhs/kangle/etc/.panel_admin_pass，可用 docker exec nextpanel cat 查看）"
            else
                warn "KANGLE_ADMIN_PASSWORD 仍为弱口令，请修改 .env 后 recreate 容器"
            fi
        fi
    fi

    if panel_admin_password_is_weak "$KANGLE_ADMIN_PASSWORD"; then
        # 未生成替代值（config.xml 已自定义）：不注入，保留配置内口令。
        :
    else
        _inj_ok=1
        inject_secret kangle /vhs/kangle/etc/config.xml "$KANGLE_ADMIN_PASSWORD" || _inj_ok=0
        inject_secret admin /vhs/kangle/etc/node.cfg.php "$KANGLE_ADMIN_PASSWORD" || _inj_ok=0
        # 不能无条件打印「已注入」：配置里没有 admin/passwd 字段（老配置 / 双引号属性）
        # 或写入失败时会保留旧口令，用户会以为新口令生效而登录失败。
        if [ "$_inj_ok" -eq 1 ]; then
            log "admin password injected"
        else
            warn "admin password NOT injected（配置未匹配 admin/passwd 字段或写入失败）；公开默认口令将在最终检查中拒绝启动"
        fi
    fi
fi

# 变量完全缺失（未配置 .env / 老部署升级）时同样兜底：
# 不注入的话 config.xml 会带着仓库默认的 admin/kangle 对外提供 3311。
if [ -z "$KANGLE_ADMIN_PASSWORD" ]; then
    if ! panel_admin_password_is_weak "$(current_panel_admin_password)"; then
        log "config.xml 已使用自定义管理口令，跳过兜底注入"
    else
        _rp_new="$(resolve_panel_admin_password '' || true)"

        if [ -n "$_rp_new" ]; then
            KANGLE_ADMIN_PASSWORD="$_rp_new"
            _inj_ok=1
            inject_secret kangle /vhs/kangle/etc/config.xml "$KANGLE_ADMIN_PASSWORD" || _inj_ok=0
            inject_secret admin /vhs/kangle/etc/node.cfg.php "$KANGLE_ADMIN_PASSWORD" || _inj_ok=0

            if [ "$_inj_ok" -eq 1 ]; then
                warn ".env 未设置 KANGLE_ADMIN_PASSWORD：已生成随机口令并注入（存于 /vhs/kangle/etc/.panel_admin_pass，可用 docker exec nextpanel cat 查看）"
            else
                warn ".env 未设置 KANGLE_ADMIN_PASSWORD：随机口令注入失败，公开默认口令将在最终检查中拒绝启动"
            fi
        else
            warn ".env 未设置 KANGLE_ADMIN_PASSWORD 且随机口令生成失败，公开默认口令将在最终检查中拒绝启动"
        fi
    fi
fi

# 启动前管理口令最终确认：生成或注入失败时不得回落到公开默认口令。
# 已存在自定义口令的部署不受影响；空值/无法读取同样拒绝，避免默认 admin/kangle 暴露 3311。
if panel_admin_password_is_weak "$(current_panel_admin_password)"; then
    warn "管理口令仍为公开默认值或无法读取，拒绝启动 3311"
    exit 1
fi

# 同步更新 NextPanel 节点配置文件中的 MySQL root 密码
if [ -n "$MYSQL_ROOT_PASSWORD" ] && [ -f /vhs/kangle/etc/node.cfg.php ]; then
    if inject_secret db /vhs/kangle/etc/node.cfg.php "$MYSQL_ROOT_PASSWORD"; then
        log "db password injected"
    else
        warn "db password NOT injected（node.cfg.php 未匹配 db_passwd 或写入失败），面板可能连不上 MySQL"
    fi
fi

# config.xml / node.cfg.php 含明文口令，收紧为仅 root 可读写；
# 容器内 Kangle 以 root 运行（config.xml <run user=''/>），不影响服务。
chmod 600 /vhs/kangle/etc/config.xml /vhs/kangle/etc/node.cfg.php 2>/dev/null || true

# 私钥只允许属主读取（历史上传/面板级证书可能落成 0644）。
chmod 600 /vhs/kangle/etc/server.key /vhs/kangle/etc/default_ssl.key 2>/dev/null || true

# vhs.db 含口令哈希、站点与远程备份凭据，连同日志/预写文件一并收紧。
chmod 600 /vhs/kangle/etc/vhs.db* 2>/dev/null || true

# 回读权限：chmod 失败（只读层 / 权限异常）时，config.xml / 私钥 / vhs.db 仍可能
# 被站点进程读取，等于把面板管理员口令与数据库凭据交给租户站点。原实现用 `|| true`
# 吞掉失败且从不回读，日志里看不出来。只告警不阻断启动。
for _perm_f in /vhs/kangle/etc/config.xml /vhs/kangle/etc/node.cfg.php \
               /vhs/kangle/etc/server.key /vhs/kangle/etc/default_ssl.key \
               /vhs/kangle/etc/vhs.db; do
    [ -e "$_perm_f" ] || continue
    _perm_m="$(stat -c '%a' "$_perm_f" 2>/dev/null || echo '?')"
    [ "$_perm_m" = "600" ] || warn "无法收紧 $_perm_f 权限（当前 $_perm_m），站点进程可能读取其中的口令/私钥"
done

# 注册 NextPanel sync_flow 定时任务（内嵌 php，自带 mysql 驱动，可连 mysql 容器）
if [ -n "$PHP_BIN" ] && [ -f /vhs/kangle/nodewww/webftp/framework/shell.php ]; then
    if cat > /etc/cron.d/ep_sync_flow <<EOF
*/5 * * * * root $PHP_BIN /vhs/kangle/nodewww/webftp/framework/shell.php sync_flow
EOF
    then
        chmod 644 /etc/cron.d/ep_sync_flow 2>/dev/null || true
        echo "[entrypoint] sync_flow cron registered ($PHP_BIN)"
    else
        echo "[entrypoint] WARN: sync_flow cron write failed, skip"
    fi
else
    echo "[entrypoint] WARN: skip sync_flow cron (php bin or shell.php not found)"
fi

# ── 系统计划任务重建通道（单元 admin-system-cron）──
# /etc/cron.d 属容器运行时层，镜像重建/容器 recreate 即丢失；面板的「计划任务」
# （admin_cron 表 → /etc/cron.d/ep_admincron）与其他单元的定时任务定义持久化在
# vhs.db（bind 挂载），因此每次启动都要按库重放一次。cronresync.php 依次：
#   1) @apicall('admincron','install_all')（归属单一：admincron.api.php，评审#6）
#   2) framework/api/{healthprobe,certtask,remotestorage}.api.php 存在才调 install_cron
# 只依赖 sqlite（vhs.db），放在 MySQL 等待之前安全；任何失败仅告警不阻断启动
# （entrypoint 处于 set -e 之下，必须 || 兜底）。
CRONRESYNC="/vhs/kangle/nodewww/webftp/framework/cronresync.php"
if [ -n "$PHP_BIN" ] && [ -f "$CRONRESYNC" ]; then
    # set -e 之下必须用 if 保护：cronresync 失败只告警，绝不阻断容器启动。
    # 不用 `php | sed`：管道退出码是 sed 的，php 的失败会被吞掉。
    # 日志仅用于本地排障：mktemp 失败时退回 /dev/null，绝不用固定 /tmp 路径
    # （固定名可被站点用户预置符号链接，root 的 `>` 重定向会覆盖容器内任意文件）。
    # mktemp 失败时用空字符串表示「无日志文件」，绝不能回落到 /dev/null：
    # 结尾的 rm -f 会删掉 /dev/null 这个字符设备节点（root 有权限），
    # 之后容器内所有写 /dev/null 的进程（crond、PHP、脚本重定向）都会报错。
    CRONRESYNC_LOG=$(mktemp 2>/dev/null || true)
    if [ -n "$CRONRESYNC_LOG" ]; then
        CRONRESYNC_DEST="$CRONRESYNC_LOG"
    else
        CRONRESYNC_DEST=/dev/null
    fi
    if "$PHP_BIN" "$CRONRESYNC" >"$CRONRESYNC_DEST" 2>&1; then
        [ -n "$CRONRESYNC_LOG" ] && sed 's/^/[entrypoint][cronresync] /' "$CRONRESYNC_LOG"
        echo "[entrypoint] cronresync done"
    else
        CRONRESYNC_RC=$?
        [ -n "$CRONRESYNC_LOG" ] && sed 's/^/[entrypoint][cronresync] /' "$CRONRESYNC_LOG"
        echo "[entrypoint] WARN: cronresync exited rc=$CRONRESYNC_RC, system crons may be missing until next save"
    fi
    [ -n "$CRONRESYNC_LOG" ] && rm -f "$CRONRESYNC_LOG" 2>/dev/null || true
else
    echo "[entrypoint] WARN: skip cronresync (php bin or cronresync.php not found)"
fi

# ── 健壮的 MySQL 就绪等待（修复问题[1]：避免 引擎核心 / NextPanel 初始化时 MySQL 尚未真正可用，
#    出现 "dependency mysql failed to start" / NextPanel 连库竞态）──
# 说明：docker-compose 的 depends_on: condition: service_healthy 仅保证 mysqladmin ping 通过，
#    但 mysql 在“healthy”后仍需极短时间为 root 应用权限/刷新授权表，此时 NextPanel 立即连库可能瞬时失败。
#    这里用 kangle 内置 php74（带 mysqli）真正连一次库并跑 SELECT 1，连不上就重试最多 N 次（默认 120s），
#    全部失败也只是告警后继续启动（不阻断容器），由 NextPanel 后续自愈重试。
wait_for_mysql()
{
	local max_attempts=60          # 60 * 2s ≈ 120s
	local attempt=0
	local host="${MYSQL_HOST:-mysql}"
	local port="${MYSQL_PORT:-3306}"
	local pass="${MYSQL_ROOT_PASSWORD:-}"
	local php="$PHP_BIN"
	[ -z "$php" ] && php="$(command -v php74 2>/dev/null || command -v php 2>/dev/null || true)"

	# CDN-only 模式：未安装网站环境（无 MySQL 容器），连库等待无意义，直接跳过。
	# 面板自身的数据层是 sqlite（vhs.db），不依赖 MySQL，故不影响面板与 CDN 功能。
	if [ "${CDN_ONLY:-0}" = "1" ]; then
		echo "[entrypoint] CDN_ONLY=1：未安装网站环境，跳过 MySQL 就绪等待"
		return 0
	fi

	if [ -z "$php" ]; then
		echo "[entrypoint] WARN: 未找到 PHP 运行时，跳过 MySQL 就绪等待"
		return 0
	fi
	if [ -z "$pass" ]; then
		echo "[entrypoint] WARN: MYSQL_ROOT_PASSWORD 未设置，跳过 MySQL 就绪等待"
		return 0
	fi

	echo "[entrypoint] 等待 MySQL ($host:$port) 就绪（最多 ${max_attempts} 次）..."
	while [ "$attempt" -lt "$max_attempts" ]; do
		attempt=$((attempt + 1))
		# 口令经环境变量传入，不出现在 argv（/proc/<pid>/cmdline）里；
		# PHP 代码本身也是静态的，避免口令中的引号/反斜杠破坏 -r 脚本。
		if MYSQL_HOST="$host" MYSQL_PORT="$port" MYSQL_PWD="$pass" \
			"$php" -r 'try { $c = new mysqli(getenv("MYSQL_HOST"), "root", getenv("MYSQL_PWD"), "", (int) getenv("MYSQL_PORT")); if ($c->connect_error) exit(1); $c->query("SELECT 1"); exit(0); } catch (Throwable $e) { exit(1); }' >/dev/null 2>&1; then
			echo "[entrypoint] MySQL 已就绪（第 ${attempt} 次尝试）"
			return 0
		fi
		sleep 2
	done
	echo "[entrypoint] WARN: 等待 MySQL 超时，仍尝试启动引擎核心（NextPanel 会自行重试连库）"
	return 0
}
wait_for_mysql

# NP-02：PMA_SSO_SECRET 启动轮换（幂等）。
# 仓库内置值（占位符或历史公开密钥）意味着所有实例共用同一 HMAC 密钥，
# 任何人可据此伪造 pma_token / 推导每库账号密码。这里在容器启动时检测并
# 替换为 /dev/urandom 生成的 64 位十六进制；文件位于 bind mount，替换后
# 宿主持久化，后续重启检测到随机值即跳过，不会反复轮换导致派生密码漂移。
ensure_pma_sso_secret()
{
    local cfg="/vhs/kangle/nodewww/dbadmin_sso_config.php"
    [ -f "$cfg" ] || return 0
    local cur
    cur="$(grep -o "PMA_SSO_SECRET', '[^']*'" "$cfg" 2>/dev/null | head -1 | sed "s/.*', '//; s/'\$//" || true)"
    case "$cur" in
        __PMA_SSO_SECRET_GENERATE_ON_BOOT__|7b690c3de3174bc5ae917c928888c3fc41f7de8da5726837|"")
            ;;
        *)
            # 已是随机值：跳过（重启幂等）
            return 0
            ;;
    esac
    local secret
    secret="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' || true)"
    if [ "${#secret}" -ne 64 ]; then
        echo "[entrypoint] WARN: PMA_SSO_SECRET 随机生成失败，保留原值（请检查 /dev/urandom）"
        return 0
    fi
    if sed -i "s/PMA_SSO_SECRET', '[^']*'/PMA_SSO_SECRET', '$secret'/" "$cfg"; then
        chmod 600 "$cfg" 2>/dev/null || true
        echo "[entrypoint] PMA_SSO_SECRET 已轮换为随机密钥并持久化（每库派生密码同步更新）"
    else
        echo "[entrypoint] WARN: PMA_SSO_SECRET 写入失败（$cfg 不可写？），SSO 仍用旧密钥"
    fi
    return 0
}
ensure_pma_sso_secret

# NP-03 闭环：主动 DROP 旧共享 SSO 账号 easypanel_pma。
# 仅回收权限不够——该账号密码曾是仓库公开值，3313 端口 phpMyAdmin 登录页
# 仍可被手工输入凭据登录；且 ensurePmaSso 的回收只在站点点击"MySQL 管理"
# 时触发，未点击的站点授权会一直残留。启动时 DROP 一步到位（幂等），
# 新流程全部使用每库派生账号，共享账号不再有任何存在必要。
retire_pma_shared_user()
{
    # CDN_ONLY 无 MySQL；无 root 口令或 PHP 时跳过（下一轮启动再试）
    [ "${CDN_ONLY:-0}" = "1" ] && return 0
    local host="${MYSQL_HOST:-mysql}" port="${MYSQL_PORT:-3306}"
    local pass="${MYSQL_ROOT_PASSWORD:-}"
    local php="$PHP_BIN"
    [ -z "$php" ] && php="$(command -v php74 2>/dev/null || command -v php 2>/dev/null || true)"
    if [ -z "$php" ] || [ -z "$pass" ]; then
        return 0
    fi
    # SQL 经环境变量传入，避免 PHP -r 单引号嵌套转义；DROP USER 立即生效无需 FLUSH。
    if PMA_SQL="DROP USER IF EXISTS 'easypanel_pma'@'%'" \
        MYSQL_HOST="$host" MYSQL_PORT="$port" MYSQL_PWD="$pass" \
        "$php" -r 'try { $c = new mysqli(getenv("MYSQL_HOST"), "root", getenv("MYSQL_PWD"), "", (int)getenv("MYSQL_PORT")); if ($c->connect_error) exit(1); $c->query(getenv("PMA_SQL")); exit(0); } catch (Throwable $e) { exit(1); }' >/dev/null 2>&1; then
        echo "[entrypoint] 旧共享 phpMyAdmin SSO 账号 easypanel_pma 已 DROP（NP-03 跨租户隔离）"
    else
        echo "[entrypoint] WARN: easypanel_pma 回收失败（MySQL 未就绪？），面板 dbadmin() 会在下次授权时兜底回收"
    fi
    return 0
}
retire_pma_shared_user

# NP-05 存量迁移：为全部既有站点补齐 per-site open_basedir（幂等）。
# 面板 phpset 页面已做惰性补齐，但从不打开该页的站点需要启动时统一覆盖。
# 直接读 vhs.db 的 vhost 表（name + doc_root），重写 phpini/php-<name>.ini：
# 剥离旧 open_basedir 行（防历史注入），末尾追加 doc_root:/tmp 强制行；
# doc_root 异常的站点跳过（不设错路径导致 500）。
migrate_open_basedir()
{
    local php="$PHP_BIN"
    [ -z "$php" ] && php="$(command -v php74 2>/dev/null || command -v php 2>/dev/null || true)"
    [ -z "$php" ] && return 0
    [ -f /vhs/kangle/etc/vhs.db ] || return 0
    [ "${CDN_ONLY:-0}" = "1" ] && return 0
    "$php" -r '
        $db = @new SQLite3("/vhs/kangle/etc/vhs.db", SQLITE3_OPEN_READONLY);
        if (!$db) exit(0);
        $res = @$db->query("SELECT name, doc_root FROM vhost");
        if (!$res) exit(0);
        $dir = "/vhs/kangle/phpini";
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        /* 与面板 phpset / php_postcreate 共用「托管键」生成器，保证三处口径一致；
         * 面板文件缺失时退回仅 open_basedir 的旧逻辑。 */
        $lib = "/vhs/kangle/nodewww/webftp/framework/lib/phpini.lib.php";
        if (@file_exists($lib)) require_once $lib;
        $fixed = 0;
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $name = isset($row["name"]) ? trim($row["name"]) : "";
            $doc = isset($row["doc_root"]) ? trim($row["doc_root"]) : "";
            if ($name === "" || preg_match("#[^A-Za-z0-9_.-]#", $name)) continue;
            if ($doc === "" || $doc[0] !== "/") continue;
            if (preg_match("#[\x00-\x1F\x7F:]#", $doc)) continue;
            if (preg_match("#(^|/)\.\.(/|$)#", $doc)) continue;
            $doc = rtrim($doc, "/");
            if ($doc === "") continue;
            $line = "open_basedir = " . $doc . ":/tmp";
            $file = $dir . "/php-" . $name . ".ini";
            $cur = file_exists($file) ? (string)@file_get_contents($file) : "";
            if (function_exists("np_ini_apply")) {
                $forced = array($line);
                if (function_exists("np_ini_forced_lines")) $forced = array_merge($forced, np_ini_forced_lines());
                $final = np_ini_apply($cur, $forced);
            } else {
                $filtered = trim((string)preg_replace("/^open_basedir\s*=.*$/m", "", $cur));
                $final = ($filtered === "" ? "" : $filtered . "\n") . $line . "\n";
            }
            if ($final === $cur) continue;
            $tmp = $file . ".tmp." . getmypid();
            if (@file_put_contents($tmp, $final, LOCK_EX) === strlen($final)) {
                if (@rename($tmp, $file)) $fixed++;
            } else {
                @unlink($tmp);
            }
        }
        if ($fixed > 0) echo "[entrypoint] NP-05：已为 {$fixed} 个存量站点补齐 open_basedir 隔离\n";
        exit(0);
    ' 2>/dev/null || true
    return 0
}
migrate_open_basedir

# 按进程名发送信号：镜像不保证有 pgrep/pkill（procps 可能被精简），
# 与 proc_running 同口径改用 /proc 扫描，避免停止 / 清理时只能依赖外部工具。
kill_comm()
{
    local name="$1" sig="${2:-TERM}" f pid comm
    for f in /proc/[0-9]*/comm; do
        IFS= read -r comm 2>/dev/null < "$f" || continue
        [ "$comm" = "$name" ] || continue
        pid="${f#/proc/}"
        pid="${pid%/comm}"
        kill -"$sig" "$pid" 2>/dev/null || true
    done
}

# ── 启动 pure-ftpd（修复 webftp 文件管理白屏问题）──
# webftp 底层通过容器内部 localhost:21 访问 pure-ftpd；NextPanel 的 FTP 认证
# 由 pure-authd 调用 /vhs/kangle/bin/pureftp_auth（从 sqlite vhs.db 按 vhost name
# 校验 md5 密码、返回 doc_root 作为家目录）完成。FTP 服务缺失则 webftp 白屏。
# 镜像内已通过 Dockerfile 预置 /vhs/pure-ftpd/sbin/{pure-ftpd,pure-authd}。
start_ftp()
{
    local FT="${PURE_FTPD_BIN:-/vhs/pure-ftpd/sbin/pure-ftpd}"
    local AUTH="${PURE_AUTH_BIN:-/vhs/pure-ftpd/sbin/pure-authd}"
    local AUTH_SCRIPT="${PUREFTP_AUTH:-/vhs/kangle/bin/pureftp_auth}"
    local SOCK="/var/run/ftpd.sock"

    if [ ! -x "$FT" ] || [ ! -x "$AUTH" ]; then
        echo "[entrypoint] WARN: pure-ftpd 未安装（镜像缺少二进制），跳过 FTP 启动（webftp 将不可用）"
        return 0
    fi
    if [ ! -x "$AUTH_SCRIPT" ]; then
        echo "[entrypoint] WARN: pureftp_auth 验证器缺失（$AUTH_SCRIPT），跳过 FTP 启动"
        return 0
    fi

    # 清理上一次遗留的进程与 socket，避免重建容器后重复拉起 / socket 被占用
    kill_comm pure-ftpd TERM
    kill_comm pure-authd TERM
    sleep 1
    rm -f "$SOCK" 2>/dev/null || true

    # 先拉起认证代理（extauth 后端），再拉起 pure-ftpd 主服务。
    # FTP 属附加能力：启动失败只告警（webftp 不可用），不能让 set -e 终止
    # 容器启动，否则 FTP 端口冲突等问题会连带拖垮 kangle/面板。
    "$AUTH" --daemonize -s "$SOCK" -r "$AUTH_SCRIPT" 2>/dev/null \
        || echo "[entrypoint] WARN: pure-authd start failed"
    # pure-ftpd: -l extauth 走外部认证；-B 后台守护；-H 不解析 DNS；
    # -A 限制用户在家目录（chroot）；-E 禁止匿名登录
    "$FT" --daemonize -l extauth:"$SOCK" -A -E -H -B 2>/dev/null \
        || echo "[entrypoint] WARN: pure-ftpd start failed"

    # 确认 21 端口已就绪（容器内 ss/netstat 常返回空，用 /dev/tcp 探活）
    sleep 1
    if (exec 3<>/dev/tcp/127.0.0.1/21) 2>/dev/null; then
        exec 3>&- 2>/dev/null || true
        echo "[entrypoint] pure-ftpd started (port 21 listening, extauth backend)"
    else
        echo "[entrypoint] WARN: pure-ftpd 启动后 21 端口未监听，webftp 可能不可用"
    fi
}
start_ftp

# ── geo-region-blocking：地区封禁内核侧就位（幂等，每次启动检查）──
# 内核 mark_geo（KGeoMark）数据文件是文本格式：
#   *大洲*国家*省份   ← 标签行（段用 * 分隔，段名须与面板地区树一致）
#   起始IP-结束IP      ← 其后 IP 范围行
# 全局 request BEGIN 链挂 <mark_geo file=... name='_geo'/> 后面板
# 「地区封禁」页（vhost/?c=geoip）才会开放。两处随仓预置：
#   data/kangle/etc/geo-ipdata.txt（种子库）与 config.xml（链）。
# 但既有部署的 /vhs/kangle/etc 是 bind 挂载、面板升级/rsync 从不覆盖
# config.xml 与运行时 etc 内容，所以这里兜底：缺文件补写内联种子库、
# config.xml 无 mark_geo 时在首个 <table name='BEGIN'> 后插入链。
# 全新部署随仓即得，本函数两项探测都会直接跳过。
ensure_geo_mark() {
    GEO_DATA=/vhs/kangle/etc/geo-ipdata.txt
    GEO_CFG=/vhs/kangle/etc/config.xml
    [ -f "$GEO_CFG" ] || return 0

    if [ ! -f "$GEO_DATA" ]; then
        # 注意：内核解析器只认 *标签行 与 IP范围行 两种，注释/空行会被当成
        # 范围行破坏上一条标签的归属，故种子内容不得含任何非数据行。
        if cat > "$GEO_DATA" << 'GEODATA'
*亚洲*中国大陆*北京
1.2.4.0-1.2.4.255
223.5.5.0-223.5.5.255
*亚洲*中国大陆*广东
203.107.1.0-203.107.1.255
*亚洲*中国大陆
114.114.0.0-114.114.255.255
*亚洲*日本
133.11.0.0-133.11.255.255
*北美洲*美国*加利福尼亚
8.8.4.0-8.8.4.255
*北美洲*美国
8.8.8.0-8.8.8.255
*欧洲*德国
78.46.102.0-78.46.102.255
*欧洲*英国
213.171.200.0-213.171.200.255
GEODATA
        then
            echo "[entrypoint] geo seed data written to $GEO_DATA"
        else
            rm -f "$GEO_DATA" 2>/dev/null || true
            echo "[entrypoint] WARN: geo seed data write failed, skip"
        fi
    fi

    if ! grep -q 'mark_geo' "$GEO_CFG"; then
        # 位置硬约束：必须挂在 mark_replace_ip（X-Real-Ip 还原）之后，否则
        # mark_geo 拿连接 IP 查库，反代/伪造头场景下标签全错（远端实测：
        # 挂 BEGIN 首位时 X-Real-Ip  spoof 不生效，挂 mark_replace_ip 后正常）。
        # GNU sed 0,/re/ 只改首个匹配。config 无 mark_replace_ip（老配置）时
        # 回落插入首个 BEGIN 表头。
        _geo_injected=0
        if grep -q 'mark_replace_ip' "$GEO_CFG"; then
            sed -i "0,/<\/mark_replace_ip>/s//<\/mark_replace_ip>\n\t\t\t\t<mark_geo  file='\/vhs\/kangle\/etc\/geo-ipdata.txt'  flush_time='86400' name='_geo' > <\/mark_geo>/" "$GEO_CFG" 2>/dev/null || true
            # 注入后回读确认：配置若写成自闭合 <mark_replace_ip .../>，上面的 sed 不会匹配，
            # 但 sed 仍返回 0。不校验就会打印「已注入」而地区封禁实际从未生效。
            if grep -q 'mark_geo' "$GEO_CFG"; then
                _geo_injected=1
                echo "[entrypoint] mark_geo chain injected after mark_replace_ip"
            fi
        fi
        if [ "$_geo_injected" -eq 0 ]; then
            # 无 mark_replace_ip，或它是自闭合标签导致上面的 sed 无法匹配时，
            # 回落到 BEGIN 表头插入——保证老配置也能启用地区封禁，而不是只告警。
            sed -i "0,/<table name='BEGIN'>/s//<table name='BEGIN'>\n\t\t\t<chain  action='continue' >\n\t\t\t\t<mark_geo  file='\/vhs\/kangle\/etc\/geo-ipdata.txt'  flush_time='86400' name='_geo' > <\/mark_geo>\n\t\t\t<\/chain>/" "$GEO_CFG" 2>/dev/null || true
            if grep -q 'mark_geo' "$GEO_CFG"; then
                echo "[entrypoint] mark_geo chain injected at BEGIN head (no matching </mark_replace_ip>)"
            else
                echo "[entrypoint] WARN: mark_geo injection failed (no matching </mark_replace_ip> or <table name='BEGIN'>)"
            fi
        fi
    fi
}
ensure_geo_mark

# ── 启动前校验：config.xml 必须是良构 XML，坏配置直接拒绝启动 ──
# 过去 sed 注入 / 手工编辑产生半截标签时，kangle 会以模糊错误退出，容器却继续
# tail 存活，表现为「容器 running、端口全不通」。这里改为 fail-fast，让编排层重启。
validate_kangle_config()
{
    local cfg="/vhs/kangle/etc/config.xml"
    [ -s "$cfg" ] || { warn "config.xml 不存在，跳过校验"; return 0; }
    [ -n "$PHP_BIN" ] || { warn "无 PHP，跳过 config.xml 校验"; return 0; }
    # simplexml 扩展缺失时 php -r 会致命中止（非 0），旧逻辑会把它误判成
    # 「config.xml 坏」而拒绝启动，容器便无限重启。缺扩展属镜像环境问题，
    # 应放行启动并告警（与 healthcheck.sh 的口径一致），由 kangle 自行解析配置。
    if ! "$PHP_BIN" -r 'exit(function_exists("simplexml_load_file") ? 0 : 1);' >/dev/null 2>&1; then
        warn "PHP 缺少 simplexml 扩展，跳过 config.xml 校验（kangle 仍会自行解析配置）"
        return 0
    fi
    if ! "$PHP_BIN" -r 'libxml_use_internal_errors(true); $x = simplexml_load_file($argv[1]); if (!$x) { foreach (libxml_get_errors() as $e) { fwrite(STDERR, "  xml: " . trim($e->message) . "\n"); } exit(1); } exit(0);' "$cfg"; then
        return 1
    fi
    return 0
}

if ! validate_kangle_config; then
    warn "config.xml 校验失败，拒绝启动引擎核心（请检查 /vhs/kangle/etc/config.xml 或从备份恢复）"
    exit 1
fi

# ── kangle 进程看护 ──
# kangle 自身会 daemonize，脚本必须盯住它：进程意外退出时让容器退出，
# 由 restart: unless-stopped 触发干净重启，而不是 tail 假活。
# 用 /proc 扫描而不是 pgrep：精简镜像里未必有 procps，扫描零依赖且立即可用。
proc_running()
{
    local name="$1" f comm
    for f in /proc/[0-9]*/comm; do
        IFS= read -r comm 2>/dev/null < "$f" || continue
        [ "$comm" = "$name" ] && return 0
    done
    return 1
}

kangle_running()
{
    proc_running kangle
}

SLEEP_PID=""
stop_stack()
{
    log "收到停止信号，正在收敛服务 ..."
    if [ -n "${SLEEP_PID:-}" ]; then
        kill "$SLEEP_PID" 2>/dev/null || true
        SLEEP_PID=""
    fi
    kill_comm kangle TERM
    kill_comm pure-ftpd TERM
    kill_comm pure-authd TERM
    kill_comm crond TERM
    kill_comm memcached TERM
    sleep 1
    kill_comm kangle KILL
}
trap 'stop_stack; exit 0' TERM INT

log "starting kangle ..."
/vhs/kangle/bin/kangle 2>&1 || warn "kangle launcher exited with code $?"

# 给 daemonize 留出创建监听的时间，再确认进程真的在。
# 低配/高负载主机上 fork/初始化可能超过 2s：轮询最多 10s，避免把慢启动
# 误判成启动失败而让容器陷入重启循环。
kangle_ready=0
_ki=0
while [ "$_ki" -lt 10 ]; do
    sleep 1
    _ki=$((_ki + 1))
    if kangle_running; then
        kangle_ready=1
        break
    fi
done
if [ "$kangle_ready" -ne 1 ]; then
    warn "kangle 未保持运行，容器将退出以便自动重启"
    exit 1
fi
log "kangle is running"

# 主循环：每 10s 检查一次，kangle 掉了就让容器退出。
# crond / memcached 不是容器的 PID 1 职责，崩溃后容器本身不会退出；
# 这里顺带拉起，否则定时任务（备份 / 同步 / 证书续期）与面板会话会静默失效。
# sleep 放后台 + wait：收到 TERM/INT 时信号立即打断 wait 进入 trap，
# 不必等满 10s 才响应停止（原实现最长延迟 10s 才收敛）。
while true; do
    sleep 10 &
    SLEEP_PID=$!
    wait "$SLEEP_PID" 2>/dev/null || true
    SLEEP_PID=""
    if ! kangle_running; then
        warn "检测到 kangle 进程已退出"
        stop_stack
        exit 1
    fi
    if ! proc_running crond; then
        warn "检测到 crond 已退出，尝试重新拉起"
        /usr/sbin/crond 2>/dev/null || warn "crond 重新拉起失败，定时任务将暂停"
    fi
    if ! proc_running memcached; then
        warn "检测到 memcached 已退出，尝试重新拉起"
        memcached -u root -d -m 64 -l 127.0.0.1 -U 0 2>/dev/null || warn "memcached 重新拉起失败，面板会话可能异常"
    fi
done
