#!/usr/bin/env bash
#
# np-auto-update.sh — NextPanel 自动同步仓库最新代码
#
# 设计目标：零操作、可预期、失败不升级。
#   - 定时检查 origin 当前分支；仅在本地落后且可快进（fast-forward）时升级。
#   - 工作区有未提交改动、分支分叉、远端不可达、上一次同版本升级失败时，一律跳过。
#   - 真正的升级动作完全复用 upgrade.sh（停机备份 -> 重建 -> 健康检查 -> 失败回滚），
#     本脚本只负责「何时升级」，不重复实现升级逻辑。
#   - 同一时间只允许一个实例运行；不会与手动 `upgrade.sh` 并发。
#
# 用法：
#   ./np-auto-update.sh                     # 检查并升级（systemd timer / cron 调用）
#   ./np-auto-update.sh --check             # 只检查是否有更新，不改动代码
#   ./np-auto-update.sh --force             # 即使版本相同也执行一次 upgrade.sh
#   ./np-auto-update.sh --status            # 查看最近一次结果与调度状态
#   ./np-auto-update.sh --install-schedule  # 安装每日定时任务（systemd timer，缺失时用 cron）
#   ./np-auto-update.sh --remove-schedule   # 移除定时任务
#   ./np-auto-update.sh --time=04:30        # 配合 --install-schedule 指定执行时间
#
# 配置（写在项目 .env，已被 .gitignore 排除）：
#   AUTO_UPDATE=1            # 1 开启 / 0 关闭（默认 0）
#   AUTO_UPDATE_TIME=04:30   # 每日检查时间（安装定时任务时读取）
#   AUTO_UPDATE_LOG=/var/log/nextpanel-auto-update.log
#   PHP_SECURITY_SYNC=1      # 每次自动同步同时更新官方 PHP-FPM 安全补丁（默认 1）
#   PHP_SECURITY_SYNC_TIMEOUT=900  # 单次 PHP-FPM 安全重建超时秒数
#
set -euo pipefail

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$PROJECT_DIR"

# 日志统一走 lib/common.sh（stderr，避免被调用方 $() 捕获）；库缺失时退化为最小实现。
LOG_TAG="auto-update"
if [[ -f lib/common.sh ]]; then
  # shellcheck source=lib/common.sh
  . lib/common.sh
else
  log()  { echo -e "\033[1;36m[$LOG_TAG]\033[0m $*" >&2; }
  ok()   { echo -e "\033[1;32m[ ok ]\033[0m $*" >&2; }
  warn() { echo -e "\033[1;33m[warn]\033[0m $*" >&2; }
  die()  { echo -e "\033[1;31m[error]\033[0m $*" >&2; exit 1; }
  help_header() { awk 'NR>2 { if ($0 ~ /^set -euo pipefail/) exit; sub(/^# ?/, ""); print }' "${1:-$0}"; }
  git_fetch_timeout() {
    local secs="${GIT_FETCH_TIMEOUT:-180}"
    [[ "$secs" =~ ^[0-9]+$ ]] || secs=180
    if command -v timeout >/dev/null 2>&1; then timeout "$secs" git fetch "$@"; else git fetch "$@"; fi
  }
fi
# GitHub 国内加速：直连失败时用镜像临时改写 origin 再 fetch（不修改 origin 配置）。
if [[ -f lib/github_mirror.sh ]]; then
  # shellcheck source=lib/github_mirror.sh
  . lib/github_mirror.sh
fi
STATE_DIR="${STATE_DIR:-/var/lib/nextpanel}"
# 递归创建失败（非 root / 只读 /var/lib）时回落到项目内 .state，并确保目录存在；
# 否则下面的锁文件重定向会因父目录缺失而失败，非 root 调用会得到无解释的退出。
if ! { mkdir -p "$STATE_DIR" 2>/dev/null && [[ -w "$STATE_DIR" ]]; }; then
  STATE_DIR="$PROJECT_DIR/.state"
  mkdir -p "$STATE_DIR" 2>/dev/null || true
fi

LOCK_FILE="$STATE_DIR/auto-update.lock"
STATUS_FILE="$STATE_DIR/auto-update.status"
FAILED_FILE="$STATE_DIR/auto-update.failed"
UNIT_NAME="nextpanel-auto-update"
CRON_FILE="/etc/cron.d/nextpanel-auto-update"

# 同一提交的自动升级最多尝试次数。首次失败多半是网络/临时资源问题，次日允许再试一次；
# 连续失败后再暂停，避免一个无法运行的提交每天都把服务停掉重建。
MAX_FAILED_RETRIES="${MAX_FAILED_RETRIES:-2}"
[[ "$MAX_FAILED_RETRIES" =~ ^[0-9]+$ ]] && (( MAX_FAILED_RETRIES > 0 )) || MAX_FAILED_RETRIES=2

ACTION="update"
FORCE=0
SCHED_TIME=""
for a in "$@"; do
  case "$a" in
    --check)            ACTION="check" ;;
    --force)            FORCE=1 ;;
    --status)           ACTION="status" ;;
    --install-schedule) ACTION="install-schedule" ;;
    --remove-schedule)  ACTION="remove-schedule" ;;
    --time=*)           SCHED_TIME="${a#*=}" ;;
    --yes|-y)           : ;;   # 兼容：自动模式本身就是非交互
    -h|--help)          help_header "$0"; exit 0 ;;
    *) die "未知参数: $a（可用 --help 查看全部参数）" ;;
  esac
done

# 从 .env 读取配置项；不 source，避免执行任意内容
env_get() {   # $1=key $2=default
  local key="$1" def="$2" v=""
  if declare -F dotenv_get >/dev/null 2>&1; then
    v="$(dotenv_get "$key" "$PROJECT_DIR/.env")"
  elif [[ -f "$PROJECT_DIR/.env" ]]; then
    v="$(sed -n "s/^[[:space:]]*${key}[[:space:]]*=[[:space:]]*//p" "$PROJECT_DIR/.env" | tail -1)"
    v="${v%$'\r'}"; v="${v%\"}"; v="${v#\"}"; v="${v%\'}"; v="${v#\'}"
  fi
  [[ -n "$v" ]] && printf '%s' "$v" || printf '%s' "$def"
}

AUTO_UPDATE="$(env_get AUTO_UPDATE 0)"
# 统一开关口径：1/true/yes/on 才算开启；0/false/no/off 一律视为关闭，
# 避免用户写 AUTO_UPDATE=false 时定时任务仍每天升级。
AUTO_UPDATE_ON=0
if declare -F env_truthy >/dev/null 2>&1; then
  env_truthy "$AUTO_UPDATE" && AUTO_UPDATE_ON=1
else
  case "$AUTO_UPDATE" in
    1|[Tt][Rr][Uu][Ee]|[Yy][Ee][Ss]|[Oo][Nn]) AUTO_UPDATE_ON=1 ;;
  esac
fi
SCHED_TIME="${SCHED_TIME:-$(env_get AUTO_UPDATE_TIME 04:30)}"
LOG_FILE="$(env_get AUTO_UPDATE_LOG /var/log/nextpanel-auto-update.log)"

write_status() {   # $1=state $2=head $3=message
  local tmp="$STATUS_FILE.tmp.$$"
  {
    echo "TIME=$(date -Is 2>/dev/null || date '+%Y-%m-%dT%H:%M:%S%z')"
    echo "STATE=$1"
    echo "HEAD=${2:-}"
    echo "MESSAGE=$3"
  } > "$tmp" 2>/dev/null && mv -f "$tmp" "$STATUS_FILE" 2>/dev/null || rm -f "$tmp" 2>/dev/null
}

rotate_log() {
  [[ -f "$LOG_FILE" ]] || return 0
  local size
  size="$(wc -c < "$LOG_FILE" 2>/dev/null || echo 0)"
  if [[ "$size" =~ ^[0-9]+$ ]] && (( size > 5242880 )); then
    mv -f "$LOG_FILE" "$LOG_FILE.1" 2>/dev/null || true
  fi
}

setup_log() {
  local dir; dir="$(dirname "$LOG_FILE")"
  mkdir -p "$dir" 2>/dev/null || { LOG_FILE="$STATE_DIR/auto-update.log"; dir="$STATE_DIR"; }
  rotate_log
  # 日志可能包含远端 URL / 提交信息，限制为仅属主可读
  touch "$LOG_FILE" 2>/dev/null && chmod 600 "$LOG_FILE" 2>/dev/null || true
  if command -v tee >/dev/null 2>&1; then
    exec > >(tee -a "$LOG_FILE") 2>&1
  else
    exec >> "$LOG_FILE" 2>&1
  fi
  echo "────────────────────────────────────────"
  echo "[$(date '+%Y-%m-%d %H:%M:%S')] auto-update start"
}

# PHP 官方安全补丁自动同步（默认开启）：即使仓库代码已是最新，也检查运行中的
# PHP-FPM 容器是否低于官方安全基线（如 2026-12-17 发布的 8.2.37/8.3.38/8.4.29/
# 8.5.14/8.6.1），过期则自动 build --pull 并重建。失败只告警不阻断仓库更新，
# 旧容器继续提供服务；设置 PHP_SECURITY_SYNC=0 可关闭。
sync_php_security() {
  local flag script rc=0 out line tmo
  flag="$(env_get PHP_SECURITY_SYNC 1)"
  if declare -F env_truthy >/dev/null 2>&1; then
    if ! env_truthy "$flag"; then
      log "PHP 安全补丁自动同步已关闭（PHP_SECURITY_SYNC=$flag）。"
      return 0
    fi
  else
    case "$flag" in
      1|[Tt][Rr][Uu][Ee]|[Yy][Ee][Ss]|[Oo][Nn]) : ;;
      *) log "PHP 安全补丁自动同步已关闭（PHP_SECURITY_SYNC=$flag）。"; return 0 ;;
    esac
  fi
  script="$PROJECT_DIR/tools/php-security-sync.sh"
  if [[ ! -x "$script" ]]; then
    warn "未找到可执行的 tools/php-security-sync.sh，跳过 PHP 安全补丁同步。"
    return 0
  fi
  tmo="${PHP_SECURITY_SYNC_TIMEOUT:-900}"
  [[ "$tmo" =~ ^[0-9]+$ ]] || tmo=900
  if command -v timeout >/dev/null 2>&1; then
    out="$(timeout "$tmo" "$script" --apply --quiet 2>&1)" || rc=$?
  else
    out="$("$script" --apply --quiet 2>&1)" || rc=$?
  fi
  if [[ -n "$out" ]]; then
    while IFS= read -r line; do
      if [[ -n "$line" ]]; then
        log "php-security: $line"
      fi
    done <<< "$out"
  fi
  if [[ "$rc" -eq 0 ]]; then
    ok "PHP 运行时安全版本已同步（官方最新修复基线）。"
  else
    warn "PHP 运行时安全同步未完全成功（exit=$rc）；请运行: $script --check 查看详情。"
  fi
  return 0
}

# 官网发布：代码已最新时也执行一次，用于修复上一次发布失败后的自愈。
sync_site() {
  [[ -x ./site-sync.sh ]] || return 0
  [[ -n "$(env_get SITE_SYNC_TARGET "")" ]] || return 0
  [[ "$(env_get SITE_SYNC_ENABLED 1)" != "0" ]] || return 0
  ./site-sync.sh --quiet || warn "站点发布失败，请运行 ./site-sync.sh 查看详情"
}

# ───────────────────────── 定时任务 ─────────────────────────
# 接受 4:30 与 04:30 两种写法；安装时统一补零为 HH:MM。
# 用户在 .env 写 4:30 很自然，旧实现只认两位小时，会让每次安装 / reconcile 都报格式非法。
valid_time() {
  [[ "$1" =~ ^([0-9]|1[0-9]|2[0-3]):[0-5][0-9]$ ]]
}

use_systemd() {
  command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]
}

install_schedule() {
  [[ "$EUID" -eq 0 ]] || die "安装定时任务需要 root 权限。"
  valid_time "$SCHED_TIME" || die "时间格式非法: $SCHED_TIME（应为 HH:MM，如 04:30）"
  # 10# 前缀避免 "08" 被当成八进制；补零后 systemd OnCalendar 与 cron 都能正确解析。
  local hh mm
  printf -v hh '%02d' "$((10#${SCHED_TIME%%:*}))"
  printf -v mm '%02d' "$((10#${SCHED_TIME##*:}))"

  if use_systemd; then
    cat > "/etc/systemd/system/${UNIT_NAME}.service" <<EOF
[Unit]
Description=NextPanel auto update (${PROJECT_DIR})
After=network-online.target docker.service
Wants=network-online.target

[Service]
Type=oneshot
ExecStart="${PROJECT_DIR}/np-auto-update.sh"
Nice=10
IOSchedulingClass=idle
TimeoutStartSec=2h
EOF
    cat > "/etc/systemd/system/${UNIT_NAME}.timer" <<EOF
[Unit]
Description=Daily NextPanel auto update check

[Timer]
OnCalendar=*-*-* ${hh}:${mm}:00
RandomizedDelaySec=600
AccuracySec=1min
Persistent=true

[Install]
WantedBy=timers.target
EOF
    systemctl daemon-reload || die "systemctl daemon-reload 失败"
    # enable --now 对已在运行的 timer 不会重新读取 OnCalendar：修改 AUTO_UPDATE_TIME
    # 后重跑安装 / reconcile 时，新时间必须靠 restart 才会生效（否则要等重启）。
    systemctl enable "${UNIT_NAME}.timer" >/dev/null 2>&1 \
      || die "启用 ${UNIT_NAME}.timer 失败"
    systemctl restart "${UNIT_NAME}.timer" >/dev/null 2>&1 \
      || die "启动 ${UNIT_NAME}.timer 失败"
    rm -f "$CRON_FILE" 2>/dev/null || true
    # 回读 cron 删除结果：/etc/cron.d 只读或权限异常时 rm 会静默失败，残留 cron 与
    # systemd timer 会在 systemd 恢复后同时触发，同一天执行两次升级。
    if [[ -f "$CRON_FILE" ]]; then
      warn "已安装 systemd timer，但未能删除残留 cron 调度 $CRON_FILE，可能重复执行；请手动删除"
    fi
    ok "已安装 systemd 定时器：每日 ${SCHED_TIME}（±10 分钟随机延迟，开机补跑）"
  else
    # systemd 不可用（容器 / 非 systemd 启动）时，之前可能装过 systemd 单元。
    # 只写 cron 会让两者在 systemd 恢复后同时生效：同一天按两个时间各升级一次。
    # 因此回退 cron 前清理旧单元（systemd 分支本就已清 cron，口径对称）。
    if [[ -f "/etc/systemd/system/${UNIT_NAME}.timer" || -f "/etc/systemd/system/${UNIT_NAME}.service" ]]; then
      command -v systemctl >/dev/null 2>&1 && systemctl disable "${UNIT_NAME}.timer" >/dev/null 2>&1 || true
      rm -f "/etc/systemd/system/${UNIT_NAME}.timer" "/etc/systemd/system/${UNIT_NAME}.service" 2>/dev/null || true
      command -v systemctl >/dev/null 2>&1 && systemctl daemon-reload >/dev/null 2>&1 || true
    fi
    # 部分最小化系统（容器 / 精简镜像）没有 /etc/cron.d，先补齐目录，
    # 否则下面的重定向在 set -e 下直接失败，表现为「安装失败」却无明确原因。
    [[ -d /etc/cron.d ]] || mkdir -p /etc/cron.d 2>/dev/null \
      || die "无法创建 /etc/cron.d 目录"
    cat > "$CRON_FILE" <<EOF
# NextPanel 自动更新（由 np-auto-update.sh --install-schedule 生成）
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
${mm} ${hh} * * * root "${PROJECT_DIR}/np-auto-update.sh" >/dev/null 2>&1
EOF
    chmod 644 "$CRON_FILE"
    # 配置写进去不等于会执行：没有 cron 守护进程时任务永远不会跑。
    # 与 dns.sh 守护安装同一口径，返回失败，让 install.sh / reconcile 明确告警，
    # 而不是报「已安装」后每天静默不更新。
    if ! need_cmd crond && ! need_cmd cron; then
      warn "已写入 $CRON_FILE，但未检测到 cron/crond，任务不会执行；请安装 cron 或改用 systemd"
      return 1
    fi
    ok "已安装 cron 定时任务：每日 ${SCHED_TIME}"
  fi
  write_status "schedule" "$(git rev-parse --short HEAD 2>/dev/null || echo '')" "schedule installed at ${SCHED_TIME}"
}

remove_schedule() {
  [[ "$EUID" -eq 0 ]] || die "移除定时任务需要 root 权限。"
  if command -v systemctl >/dev/null 2>&1; then
    systemctl disable --now "${UNIT_NAME}.timer" >/dev/null 2>&1 || true
    # 本脚本是 set -e：rm 失败（/etc 只读挂载）若不加 `|| true` 会直接中止，
    # 下面「回读并告警」的分支根本执行不到，用户只看到一个晦涩的 rm 错误。
    rm -f "/etc/systemd/system/${UNIT_NAME}.timer" "/etc/systemd/system/${UNIT_NAME}.service" 2>/dev/null || true
    systemctl daemon-reload >/dev/null 2>&1 || true
  fi
  rm -f "$CRON_FILE" 2>/dev/null || true
  # 删除失败（/etc 只读挂载、权限异常）时不能报「已移除」：np.sh autoupdate off
  # 会据此认为已关闭，实际每天仍在跑。回读确认后再给结论。
  if [[ -f "/etc/systemd/system/${UNIT_NAME}.timer" || -f "/etc/systemd/system/${UNIT_NAME}.service" || -f "$CRON_FILE" ]]; then
    warn "定时任务文件未能完全删除，请手动检查 /etc/systemd/system/${UNIT_NAME}.* 与 $CRON_FILE"
    return 1
  fi
  # 回读 timer 是否仍在运行：disable --now 失败时即使文件已删，内存中的 timer
  # 仍会按旧计划触发升级，报「已移除」会让用户以为彻底关掉了。
  if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet "${UNIT_NAME}.timer" 2>/dev/null; then
    warn "systemd timer ${UNIT_NAME}.timer 仍在运行（disable 未生效），请手动执行: systemctl disable --now ${UNIT_NAME}.timer"
    return 1
  fi
  ok "已移除自动更新定时任务（手动执行 ./np-auto-update.sh 仍可用）"
}

show_status() {
  local sched="未安装"
  # 逐项探测，兼容「systemd timer 已装但未运行」「已迁移到 cron」等中间状态
  if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet "${UNIT_NAME}.timer" 2>/dev/null; then
    sched="systemd timer 运行中"
  elif [[ -f "$CRON_FILE" ]]; then
    # 文件存在不等于会执行：最小化系统可能没有 cron 守护进程，
    # 与 install_schedule 的校验口径保持一致，避免巡检误判「已计划」。
    if need_cmd crond || need_cmd cron; then
      sched="cron（$CRON_FILE）"
    else
      sched="cron 配置存在，但未检测到 cron/crond（任务不会执行）"
    fi
  elif command -v systemctl >/dev/null 2>&1 && [[ -f "/etc/systemd/system/${UNIT_NAME}.timer" ]]; then
    sched="systemd timer 未运行"
  fi

  echo "自动更新：$([[ "$AUTO_UPDATE_ON" -eq 1 ]] && echo 开启 || echo 关闭)   计划时间：$SCHED_TIME"
  echo "调度器：$sched"
  if [[ "$sched" == "systemd timer 运行中" ]]; then
    systemctl list-timers "${UNIT_NAME}.timer" --no-pager 2>/dev/null | head -2 || true
  fi
  # 状态必须与实际调度一致：只读 .env 会给出「开启/关闭」的假象。
  if [[ "$AUTO_UPDATE_ON" -eq 1 ]]; then
    case "$sched" in
      未安装)
        warn "自动更新已开启但未安装调度，请运行 ./np-auto-update.sh --install-schedule 或 ./np.sh reconcile" ;;
      "systemd timer 未运行")
        # timer 单元存在但未激活（被 stop / 启动失败 / systemd 未运行）：
        # 只显示「未运行」不足以让巡检发现，任务实际永远不会执行。
        warn "自动更新已开启，但 systemd timer 存在却未运行，任务不会执行；请运行 systemctl start ${UNIT_NAME}.timer" ;;
    esac
  elif [[ "$AUTO_UPDATE_ON" -eq 0 && "$sched" != "未安装" ]]; then
    warn "自动更新已关闭（AUTO_UPDATE=0），但检测到残留调度：$sched"
  fi
  if [[ -f "$STATUS_FILE" ]]; then
    echo "最近一次结果："
    sed 's/^/  /' "$STATUS_FILE"
  else
    echo "最近一次结果：无记录"
  fi
}

# 运行期会被容器改写的受版本控制文件：它们变脏属于正常现象（启动即注入管理员口令），
# 不应让自动更新永久跳过；其余未提交改动仍一律跳过，避免覆盖管理员手工修改。
runtime_managed_file() {
  case "$1" in
    data/kangle/etc/config.xml|data/kangle/etc/geo-ipdata.txt) return 0 ;;
  esac
  return 1
}

blocking_dirty_files() {
  local p
  git diff --name-only HEAD -- 2>/dev/null | while IFS= read -r p; do
    runtime_managed_file "$p" || printf '%s\n' "$p"
  done
}

# ───────────────────────── 升级检查 ─────────────────────────
# 返回值：0=有更新 10=已最新 11=分叉 12=状态不可用 13=跳过（脏工作区/失败抑制）
check_remote() {
  local branch remote local_head dirty
  [[ -d .git ]] || { warn "当前目录不是 git 仓库，无法自动同步。"; return 12; }
  branch="$(git rev-parse --abbrev-ref HEAD 2>/dev/null || echo HEAD)"
  [[ "$branch" != "HEAD" ]] || { warn "处于 detached HEAD，跳过自动更新。"; return 12; }
  git remote get-url origin >/dev/null 2>&1 || { warn "未配置 origin，跳过自动更新。"; return 12; }

  dirty="$(blocking_dirty_files)"
  if [[ -n "$dirty" ]]; then
    warn "工作区存在未提交改动，跳过自动更新（请手动 commit/stash 或运行 upgrade.sh）：$(printf '%s' "$dirty" | tr '\n' ' ')"
    return 13
  fi
  if [[ -n "$(git diff --name-only HEAD 2>/dev/null)" ]]; then
    log "检测到运行期配置改动（config.xml / geo-ipdata.txt），升级时由 upgrade.sh 自动 stash 并在完成后恢复。"
  fi

  export GIT_TERMINAL_PROMPT=0
  # 先直连 origin，失败后自动尝试 NP_GIT_MIRRORS 中的镜像前缀（国内网络兜底）。
  if declare -F np_git_fetch >/dev/null 2>&1; then
    if ! np_git_fetch origin "$branch"; then
      warn "git fetch 失败（网络异常/超时或远端分支不存在），本次跳过。"
      return 12
    fi
  elif ! git_fetch_timeout --prune --quiet origin "$branch" 2>/dev/null; then
    warn "git fetch 失败（网络异常/超时或远端分支不存在），本次跳过。"
    return 12
  fi

  remote="$(git rev-parse "origin/$branch" 2>/dev/null || true)"
  local_head="$(git rev-parse HEAD)"
  [[ -n "$remote" ]] || { warn "无法解析 origin/$branch。"; return 12; }
  REMOTE_HEAD="$remote"; LOCAL_HEAD="$local_head"; BRANCH="$branch"

  if [[ "$remote" == "$local_head" ]]; then
    [[ "$FORCE" -eq 1 ]] && return 0
    return 10
  fi
  # 本地已包含远端（本地领先）无需更新
  if git merge-base --is-ancestor "$remote" "$local_head" 2>/dev/null; then
    return 10
  fi
  if git merge-base --is-ancestor "$local_head" "$remote" 2>/dev/null; then
    return 0
  fi
  warn "本地与 origin/$branch 已分叉，拒绝自动合并。"
  return 11
}

run_update() {
  local rc=0
  set +e
  check_remote
  rc=$?
  set -e

  case "$rc" in
    10)
      ok "已是最新版本（$(git rev-parse --short HEAD)），无需更新。"
      write_status "up-to-date" "$(git rev-parse --short HEAD)" "already latest"
      sync_site
      sync_php_security
      return 0 ;;
    11)
      # 分叉需要人工介入（rebase / 合并），返回非 0 让 systemd/cron 的失败状态可见；
      # 原实现返回 0，仓库分叉后每天「成功」却永不再更新。
      warn "本地与远端已分叉，自动更新已停止；请手动 git pull --rebase 处理后重试"
      write_status "diverged" "$(git rev-parse --short HEAD)" "local and remote diverged, manual action required"
      return 2 ;;
    12)
      write_status "error" "" "cannot check remote"
      return 2 ;;
    13)
      write_status "skipped" "" "dirty working tree"
      return 0 ;;
  esac

  # 同一版本连续失败达到上限后暂停；未达上限允许次日重试，网络等临时失败可自愈。
  FAILED_ATTEMPTS=0

  if [[ -f "$FAILED_FILE" ]]; then
    read -r _failed_head _failed_count < "$FAILED_FILE" || true

    if [[ "${_failed_head:-}" == "$REMOTE_HEAD" && "${_failed_count:-0}" =~ ^[0-9]+$ ]]; then
      FAILED_ATTEMPTS="${_failed_count}"
    fi
  fi

  if [[ "$FAILED_ATTEMPTS" -ge "$MAX_FAILED_RETRIES" ]]; then
    warn "版本 ${REMOTE_HEAD:0:7} 已连续失败 ${FAILED_ATTEMPTS} 次，等待远端新提交后再试。"
    write_status "failed-skip" "${REMOTE_HEAD:0:7}" "same failed commit after ${FAILED_ATTEMPTS} attempts"
    return 0
  fi

  [[ "$EUID" -eq 0 ]] || die "自动升级需要 root 权限（需要操作 Docker）。"

  # 不与手动升级并发：探测 upgrade.sh 的 flock，缺失时退回进程扫描。
  # 注意必须「持有」锁直到升级结束：历史实现探测后立即关闭 fd，flock 随之释放，
  # 两个自动更新（cron 与手动）可同时通过检测，随后 upgrade.sh 自身加锁失败，
  # 被误计为一次升级失败，最终耗尽 MAX_FAILED_RETRIES 而停更。
  UPGRADE_LOCK="$STATE_DIR/upgrade.lock"
  if command -v flock >/dev/null 2>&1; then
    exec 8>"$UPGRADE_LOCK"
    if ! flock -n 8; then
      exec 8>&-
      warn "检测到 upgrade.sh 正在运行，本次跳过。"
      write_status "skipped" "" "upgrade already running"
      return 0
    fi
    # 锁已由本进程持有，告知 upgrade.sh 跳过重复加锁（但仍需正常拉取）
    export UPGRADE_LOCK_HELD=1
  elif command -v pgrep >/dev/null 2>&1 && pgrep -f '(^|/)upgrade\.sh( |$)' >/dev/null 2>&1; then
    warn "检测到 upgrade.sh 正在运行，本次跳过。"
    write_status "skipped" "" "upgrade already running"
    return 0
  fi

  log "发现新提交：$(git rev-parse --short "$LOCAL_HEAD") -> $(git rev-parse --short "$REMOTE_HEAD")，开始升级..."
  local up_rc=0
  ./upgrade.sh --yes || up_rc=$?
  # 升级结束即释放共享锁，后续 sync_site 不再占用 upgrade.lock
  exec 8>&- 2>/dev/null || true
  if [[ "$up_rc" -eq 0 ]]; then
    rm -f "$FAILED_FILE"
    ok "自动更新完成：$(git rev-parse --short HEAD)"
    write_status "success" "$(git rev-parse --short HEAD)" "updated from $(git rev-parse --short "$LOCAL_HEAD")"
    # 仓库更新后同步发布官网静态页（未配置 SITE_SYNC_TARGET 时自动跳过）
    sync_site
    sync_php_security
    return 0
  else
    local code="$up_rc"
    local attempts=$((FAILED_ATTEMPTS + 1))
    local head_after=""
    head_after="$(git rev-parse HEAD 2>/dev/null || true)"
    printf '%s %s\n' "$REMOTE_HEAD" "$attempts" > "$FAILED_FILE" 2>/dev/null || true
    # HEAD 只反映代码位置，不能证明容器已重建或服务可用。
    local service rollback
    service=$(docker inspect --format '{{.State.Status}}:{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' nextpanel 2>/dev/null) || service=unknown
    warn "自动更新失败（exit=$code，第 ${attempts}/${MAX_FAILED_RETRIES} 次），nextpanel=${service}。"
    if [[ -n "$head_after" && "$head_after" == "$LOCAL_HEAD" ]]; then
      warn "代码 HEAD 与升级前提交 ${LOCAL_HEAD:0:7} 一致。"
      rollback="HEAD matches pre-upgrade ${LOCAL_HEAD:0:7}"
    else
      warn "当前 HEAD=${head_after:0:7}，自动回滚可能未完成，请手动检查 git status。"
      rollback="rollback may be incomplete"
    fi
    [[ $service == running:healthy ]] || warn "无法确认 nextpanel 健康，服务可能未恢复，请检查 docker ps -a 和 docker logs nextpanel。"
    write_status "failed" "${head_after:0:7}" "upgrade failed (attempt ${attempts}/${MAX_FAILED_RETRIES}), $rollback, nextpanel=$service"
    return 3
  fi
}

# ───────────────────────── 主流程 ─────────────────────────
case "$ACTION" in
  status)
    show_status ;;
  install-schedule)
    install_schedule ;;
  remove-schedule)
    remove_schedule ;;
  check)
    rc=0; set +e; check_remote; rc=$?; set -e
    case "$rc" in
      0)  echo "有更新：$(git rev-parse --short "$LOCAL_HEAD") -> $(git rev-parse --short "$REMOTE_HEAD")" ;;
      10) echo "已是最新：$(git rev-parse --short HEAD)" ;;
      11) echo "本地与远端分叉，需手动处理" ;;
      13) echo "工作区有未提交改动，跳过" ;;
      *)  echo "无法检查远端更新" ;;
    esac
    [[ "$rc" -eq 0 || "$rc" -eq 10 || "$rc" -eq 13 ]] || exit 2 ;;
  update)
    if [[ "$AUTO_UPDATE_ON" -eq 0 && "$FORCE" -eq 0 ]]; then
      log "AUTO_UPDATE=0，自动更新已关闭。"
      exit 0
    fi
    setup_log
    # 单实例锁（flock 不可用时退化为目录锁）
    if command -v flock >/dev/null 2>&1; then
      exec 9>"$LOCK_FILE"
      if ! flock -n 9; then
        warn "已有自动更新实例在运行，本次跳过。"
        exit 0
      fi
    else
      LOCK_DIR="$LOCK_FILE.d"
      if ! mkdir "$LOCK_DIR" 2>/dev/null; then
        # mkdir 锁在进程被 kill -9 后目录会残留；5 分钟以上视为 stale 并清理重试，
        # 避免一次 crash 让后续所有定时任务永久跳过（crontab 调起时不会有人手动清理）。
        # 注意：此处不在函数作用域，变量用顶层作用域即可（脚本整体是 set -e）。
        _lock_age=0
        if [[ -d "$LOCK_DIR" ]] && command -v stat >/dev/null 2>&1; then
          _lock_age="$(( $(date +%s) - $(stat -c %Y "$LOCK_DIR" 2>/dev/null || echo 0) ))"
        fi
        if (( _lock_age > 300 )); then
          warn "发现过期锁目录（${_lock_age}s 前创建），清理后继续..."
          rmdir "$LOCK_DIR" 2>/dev/null || rm -rf "$LOCK_DIR" 2>/dev/null || true
          if mkdir "$LOCK_DIR" 2>/dev/null; then
            trap 'rmdir "$LOCK_DIR" 2>/dev/null || true' EXIT
          else
            warn "清理过期锁后仍无法获取锁，本次跳过。"
            exit 0
          fi
        else
          warn "已有自动更新实例在运行，本次跳过。"
          exit 0
        fi
      else
        trap 'rmdir "$LOCK_DIR" 2>/dev/null || true' EXIT
      fi
    fi
    run_update ;;
  *)
    die "未知动作: $ACTION" ;;
esac
