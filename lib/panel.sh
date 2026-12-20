#!/usr/bin/env bash
#
# lib/panel.sh — NextPanel 面板侧安装步骤（口令生成 / 初始化 / 凭据落盘）
#
# 从 install.sh 下沉的「面板自身」能力：
#   - genpass                    —— 生成 16 位字母数字随机口令
#   - panel_vendor_check         —— phpMyAdmin vendor cache 自愈
#   - panel_login_check          —— 首次登录 NextPanel，校验后台会话与 CSRF
#   - panel_persist_credentials  —— 安全写回 config.xml / node.cfg.php 并软重载
#
# 设计约束：
#   - 被 source，不直接执行副作用
#   - 兼容 bash 4.2（CentOS 7）
#   - 口令一律经 stdin 传入容器，绝不进入 argv / ps / URL
#   - 依赖 lib/common.sh 的 log/ok/warn/die；缺失时由调用方提供
#
# shellcheck shell=bash

[[ -n "${_KANGLE_PANEL_LOADED:-}" ]] && return 0
_KANGLE_PANEL_LOADED=1

# ───────────────────────── 口令生成 ─────────────────────────
# 不用 `tr | head`：pipefail 下 head 提前关闭会让 tr 收到 SIGPIPE（141），
# 在不同 bash/发行版组合上偶发失败。这里分块读取并截断，行为稳定。
genpass() {
  local out="" chunk tries=0
  while (( ${#out} < 16 )); do
    tries=$((tries + 1))
    chunk="$(LC_ALL=C tr -dc 'A-Za-z0-9' < /dev/urandom 2>/dev/null | head -c 32 || true)"
    out+="$chunk"
    # /dev/urandom 不可读（只读设备 / 权限受限）时循环永远凑不满 16 位，
    # 一键安装会直接卡死且没有任何输出；限制尝试次数后改用 openssl 兜底，
    # 两者都不可用时 fail-closed，绝不返回空 / 弱口令。
    if (( tries >= 10 )); then
      break
    fi
  done
  if (( ${#out} < 16 )); then
    out="$(openssl rand -hex 16 2>/dev/null || true)"
    (( ${#out} >= 16 )) || die "无法生成随机口令（/dev/urandom 与 openssl 均不可用）"
  fi
  printf '%s' "${out:0:16}"
}

# ───────────────────────── phpMyAdmin vendor 自检 ─────────────────────────
# Composer vendor 内含若干名为 "cache" 的源码目录，历史上曾被 .gitignore 误伤，
# 导致 phpMyAdmin 登录页 500（Class ... InMemoryCache not found）。这里做一次自愈。
panel_vendor_check() {
  local root="${1:-${PROJECT_DIR:-$PWD}}"
  local pma_dir="data/kangle/nodewww/dbadmin/mysql"
  if [[ -f "$root/data/kangle/nodewww/dbadmin/runtime/index.php" \
        && -f "$root/data/kangle/nodewww/dbadmin/runtime/libraries/classes/Version.php" ]]; then
    pma_dir="data/kangle/nodewww/dbadmin/runtime"
  fi
  local rel="${pma_dir}/vendor"
  local needed=(
    "$rel/phpmyadmin/motranslator/src/Cache/InMemoryCache.php"
    "$rel/psr/cache"
    "$rel/symfony/cache"
    "$rel/twig/twig/src/Cache"
  )
  local f missing=0
  for f in "${needed[@]}"; do
    [[ -e "$root/$f" ]] || { missing=1; break; }
  done
  [[ "$missing" -eq 0 ]] && return 0

  if [[ "$pma_dir" == *"/runtime" ]]; then
    die "phpMyAdmin 运行目录 vendor 缺失必要组件: $f（请运行 tools/security-patch-sync.sh --apply 重新同步）"
  fi

  warn "检测到 phpMyAdmin vendor 缺失 cache 组件，尝试从仓库还原…"
  if git -C "$root" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    git -C "$root" checkout -- "${needed[@]}" 2>/dev/null \
      || git -C "$root" checkout HEAD -- "${needed[@]}" 2>/dev/null \
      || true
  fi
  for f in "${needed[@]}"; do
    [[ -e "$root/$f" ]] || die "phpMyAdmin vendor 仍缺失必要组件: $f（请确认已提交 vendor cache 目录）"
  done
  ok "phpMyAdmin vendor cache 组件已就绪"
}

# ───────────────────────── 首次登录 / 初始化 ─────────────────────────
# 判定口径（远端部署实测修正，勿改回）：
#   login() 成功返回 302 → 跟随重定向后落地后台（200 + csrf-token）；
#   失败渲染 login_error.html（200 但不含 csrf-token）。
# 因此必须在同一 curl 内 -c/-b 传递 cookie 并 -L 跟随，再检查落地页特征。
#
# 结果写入全局：
#   PANEL_LOGIN_OK     0/1
#   PANEL_LOGIN_HTTP   最终 HTTP 状态码
#   PANEL_LOGIN_REASON 失败文案（如有）
#   PANEL_LOGIN_BODY   响应体路径（便于失败后人工排查）
# 不能使用固定路径（如 /tmp 下写死的文件名）：文件含后台页面与 CSRF token，
# 固定名 + 默认 0644 会让同机其它用户读取；预置同名符号链接还会把内容写到别处。
# 由 panel_login_check 首次调用时用 mktemp 生成（0600）。
PANEL_LOGIN_BODY="${PANEL_LOGIN_BODY:-}"
panel_login_check() {
  local pass="$1" port="${2:-3312}" container="${3:-nextpanel}"
  local jar http
  PANEL_LOGIN_OK=0
  PANEL_LOGIN_HTTP="000"
  PANEL_LOGIN_REASON=""

  # 临时文件创建失败时直接判定登录检查失败：绝不能回落到固定路径
  # （固定名 + 默认权限会让同机用户读到会话 cookie / CSRF 页面，
  #  预置符号链接还会把 root 的写入重定向到任意文件）。
  jar="$(mktemp "${TMPDIR:-/tmp}/ep_login_cookie.XXXXXX" 2>/dev/null)" \
    || { PANEL_LOGIN_REASON="无法创建临时 cookie 文件"; return 1; }
  if [[ -z "$PANEL_LOGIN_BODY" ]]; then
    PANEL_LOGIN_BODY="$(mktemp "${TMPDIR:-/tmp}/ep_login_body.XXXXXX" 2>/dev/null)" \
      || { rm -f "$jar"; PANEL_LOGIN_BODY=""; PANEL_LOGIN_REASON="无法创建临时响应文件"; return 1; }
  fi
  : >"$PANEL_LOGIN_BODY" 2>/dev/null || true

  # 口令经 stdin 交给 curl 编码，不写进命令行参数（同机用户 ps 可见）。
  http="$(printf '%s' "$pass" | curl -s -L -c "$jar" -b "$jar" \
    -o "$PANEL_LOGIN_BODY" -w '%{http_code}' -m 30 \
    -X POST "http://localhost:${port}/admin/index.php?c=session&a=login" \
    --data-urlencode "username=admin" \
    --data-urlencode 'passwd@-' 2>/dev/null || echo 000)"
  rm -f "$jar" 2>/dev/null || true

  PANEL_LOGIN_HTTP="$http"
  PANEL_LOGIN_REASON="$(grep -oE '用户名或密码错误|验证码错误|登录尝试过于频繁' \
    "$PANEL_LOGIN_BODY" 2>/dev/null | head -1 || true)"

  if [[ "$http" == "200" ]] \
     && grep -q 'name="csrf-token"' "$PANEL_LOGIN_BODY" 2>/dev/null \
     && [[ -z "$PANEL_LOGIN_REASON" ]]; then
    PANEL_LOGIN_OK=1
    return 0
  fi
  return 1
}

# ───────────────────────── 凭据落盘 ─────────────────────────
# 口令经 stdin 传入容器内 PHP，由 preg_replace_callback + var_export 安全替换：
#   支持 & ' < > $ \ 等任意字符，且不会把口令写进 argv / ps / 临时明文文件。
# $1=模式(kangle|admin|db) $2=容器内文件 $3=口令 [$4=容器名]
panel_inject_secret() {
  local mode="$1" file="$2" value="$3" container="${4:-nextpanel}"
  [[ -n "$value" ]] || return 0

  # 镜像内 PHP 运行时是 /usr/bin/php74（或 /usr/bin/php），不存在通用 `php` 命令
  local php_bin="" cand
  for cand in /usr/bin/php74 /usr/bin/php; do
    if docker exec "$container" test -x "$cand" 2>/dev/null; then
      php_bin="$cand"
      break
    fi
  done
  [[ -n "$php_bin" ]] || { warn "容器内未找到 PHP 运行时，无法写入口令"; return 1; }

  printf '%s' "$value" | docker exec -i "$container" "$php_bin" -r '
    $mode = $argv[1];
    $file = $argv[2];
    $value = stream_get_contents(STDIN);
    if ($value === false || $value === "") { exit(1); }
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
    $w = @file_put_contents($tmp, $new, LOCK_EX);
    if ($w === false || $w !== strlen($new)) { @unlink($tmp); exit(3); }
    // fileperms 失败会返回 false，false & 0777 等于 0：chmod 0000 后 kangle 读不到
    // 配置，面板直接起不来。权限位异常时回落到 0644（entrypoint 启动时会再收紧到 0600）。
    $perms = @fileperms($file);
    $mode = ($perms === false) ? 0644 : ($perms & 0777);
    if ($mode === 0) { $mode = 0644; }
    @chmod($tmp, $mode);
    if (!@rename($tmp, $file)) { @unlink($tmp); exit(4); }
  ' "$mode" "$file" 2>/dev/null
}

# 将安装口令写回磁盘并 SIGHUP 软重载，最后验证强口令生效、弱口令被拒绝。
# $1=管理员口令 $2=MySQL 口令 [$3=容器名]
panel_persist_credentials() {
  local admin="$1" dbpass="$2" container="${3:-nextpanel}"
  local good bad rc=0 _nrf=""

  if ! docker exec "$container" test -f /vhs/kangle/etc/config.xml 2>/dev/null; then
    warn "未找到引擎核心 config.xml，跳过口令持久化（容器可能未正常启动）"
    return 1
  fi

  log "强制将强口令持久化到磁盘（config.xml / node.cfg.php）..."
  if panel_inject_secret kangle /vhs/kangle/etc/config.xml "$admin" "$container"; then
    ok "config.xml 已写入强口令"
  else
    warn "config.xml 口令写入失败（保留原配置）"
    rc=1
  fi

  if docker exec "$container" test -f /vhs/kangle/etc/node.cfg.php 2>/dev/null; then
    panel_inject_secret admin /vhs/kangle/etc/node.cfg.php "$admin" "$container" \
      && ok "node.cfg.php 管理员口令已写入" \
      || { warn "node.cfg.php 管理员口令写入失败"; rc=1; }
    if [[ -n "$dbpass" ]]; then
      panel_inject_secret db /vhs/kangle/etc/node.cfg.php "$dbpass" "$container" \
        && ok "node.cfg.php 数据库口令已写入" \
        || { warn "node.cfg.php 数据库口令写入失败"; rc=1; }
    fi
  fi

  # SIGHUP 软重载（此时磁盘已是强口令，重载不会回退）
  # 镜像不保证有 pgrep（精简镜像常缺 procps），与 entrypoint 口径一致：直接扫 /proc 取 pid，
  # 否则 SIGHUP 永远失败，新口令要等容器重启才生效，安装摘要却已提示「已生效」。
  local kpid=""
  kpid="$(docker exec "$container" sh -c '
    for f in /proc/[0-9]*/comm; do
      IFS= read -r comm 2>/dev/null < "$f" || continue
      [ "$comm" = kangle ] && { p=${f#/proc/}; echo "${p%/comm}"; break; }
    done' 2>/dev/null || true)"
  if [[ -n "$kpid" ]] && docker exec "$container" kill -HUP "$kpid" 2>/dev/null; then
    sleep 2
    ok "引擎核心已软重载，磁盘强口令已生效"
  else
    warn "引擎核心 SIGHUP 失败（可忽略，容器下次重启会自动生效）"
  fi

  # Basic Auth 无法表达含冒号的口令；仅在简洁字符集下做强弱口令探测
  if [[ "$admin" =~ ^[A-Za-z0-9._~+-]+$ ]]; then
    if docker exec "$container" sh -c 'command -v curl >/dev/null 2>&1' 2>/dev/null; then
      # 3311 只允许回环来源：主机侧经 Docker 端口映射访问会被内核看成网关地址
      # 而被拒绝，必须进容器从 127.0.0.1 探测。强口令经 -K - 从 stdin 读取，
      # 不进入 argv / ps / URL。
      good="$(printf 'user = "admin:%s"\n' "$admin" \
        | docker exec -i "$container" curl -s -o /dev/null -m5 -w '%{http_code}' -K - http://127.0.0.1:3311/ 2>/dev/null || echo 000)"
      bad="$(docker exec "$container" curl -s -o /dev/null -m5 -w '%{http_code}' \
        -u "admin:kangle" http://127.0.0.1:3311/ 2>/dev/null || echo 000)"
    elif ! command -v curl >/dev/null 2>&1; then
      # 缺 curl 时两次探测都得到 000，会把「无法验证」误报成「验证异常」。
      info "未找到 curl，跳过 Basic Auth 强弱口令探测"
    else
      # 强口令经 0600 netrc 临时文件交给 curl：`--user` 会把明文放进 argv，
      # 同机用户 ps 可读；该探测在安装与每次 reconcile 都会执行，不止一次。
      _nrf="$(mktemp "${TMPDIR:-/tmp}/ep_curl_netrc.XXXXXX" 2>/dev/null || true)"
      if [[ -z "$_nrf" ]]; then
        info "无法创建临时 netrc，跳过 Basic Auth 强弱口令探测"
      else
        chmod 600 "$_nrf" 2>/dev/null || true
        printf 'machine localhost login admin password %s\n' "$admin" >"$_nrf" 2>/dev/null || true
        good="$(curl -s -o /dev/null -m5 -w '%{http_code}' \
          --netrc-file "$_nrf" http://localhost:3311/ 2>/dev/null || echo 000)"
        rm -f "$_nrf" 2>/dev/null || true
        bad="$(curl -s -o /dev/null -m5 -w '%{http_code}' \
          -u "admin:kangle" http://localhost:3311/ 2>/dev/null || echo 000)"
      fi
    fi
    if [[ -n "$good" || -n "$bad" ]]; then
      if [[ "$good" == "200" && "$bad" != "200" ]]; then
        ok "验证通过：强口令生效，弱口令 'kangle' 已被拒绝"
      else
        # 弱口令仍被接受是明确的失败：磁盘强口令没有真正生效（或 Basic Auth 仍读旧值），
        # 历史实现只打一行告警仍返回成功，调用方会把打印的强口令当成已验证的有效凭证。
        [[ "$bad" == "200" ]] && rc=1
        warn "验证异常：强口令HTTP=$good 弱口令HTTP=$bad（请手动检查 /vhs/kangle/etc/config.xml）"
      fi
    fi
  else
    info "管理员口令含特殊字符，跳过 Basic Auth 强弱口令探测"
  fi

  return "$rc"
}
