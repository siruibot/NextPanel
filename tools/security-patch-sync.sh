#!/usr/bin/env bash
#
# tools/security-patch-sync.sh — PHP / MySQL / phpMyAdmin 官方安全补丁自动同步
#
# 默认开启（SECURITY_PATCH_SYNC=1）：
#   - PHP：调用 tools/php-security-sync.sh，按官方安全基线/php.net 最新版本重建
#          受支持的 phpXX-fpm 容器（内置 PHP 7.4 已 EOL，仅告警提示迁移）；
#   - MySQL：对 mysql:8.4 官方镜像执行 docker compose build --pull + 重建，并等待
#            健康检查通过（不健康时保留日志供排查，失败不虚报成功）；
#   - phpMyAdmin：从 phpmyadmin.net 官方版本 JSON 获取 5.2 分支最新版本，下载官方
#            发布包并校验官方 SHA256 后，解压到独立运行目录
#            dbadmin/runtime（不修改 git 跟踪的 dbadmin/mysql），保留 config.inc.php。
#
# 用法：
#   ./tools/security-patch-sync.sh --apply          # 执行同步（定时任务调用）
#   ./tools/security-patch-sync.sh --check          # 只检查，不修改
#   ./tools/security-patch-sync.sh --status         # 查看开关、调度与最近结果
#   ./tools/security-patch-sync.sh --set-enabled 1|0  # 一键开关（写 .env + 装/卸调度）
#   ./tools/security-patch-sync.sh --install-schedule [--time=HH:MM]
#   ./tools/security-patch-sync.sh --remove-schedule
#   ./tools/security-patch-sync.sh --policy
#   ./tools/security-patch-sync.sh --selftest
#
# 环境变量：
#   NP_DOCKER_BIN=docker              指定 docker 可执行文件
#   NP_SECURITY_PATCH_DRY_RUN=1       --apply 时只打印计划，不修改容器/文件
#   NP_PMA_SECURITY_SYNC_OFFLINE=1    跳过 phpMyAdmin 在线版本查询
#   NP_PMA_VERSION_FILE=/path         覆盖版本 JSON（离线/测试）
#   NP_PMA_ARCHIVE_FILE=/path         覆盖官方归档（离线/测试）
#   NP_PMA_CHECKSUM_FILE=/path        覆盖官方 SHA256 文件（离线/测试）
#   NP_PMA_ALLOW_MAJOR_UPGRADE=1      允许 phpMyAdmin 跨主/次版本自动升级
#   NP_MYSQL_SYNC_TIMEOUT=1200        单次 MySQL 镜像构建/重建超时（秒）
#   NP_MYSQL_HEALTH_TIMEOUT=120       MySQL 重建后等待健康超时（秒）
#   NP_PHP_SYNC_TIMEOUT=900           PHP 安全同步超时（秒）
#   NP_PMA_SYNC_TIMEOUT=180           phpMyAdmin 下载超时（秒）
#   NP_SECURITY_PATCH_ENV_FILE        覆盖 .env 路径（测试）
#   NP_SECURITY_PATCH_STATE_DIR       覆盖状态目录（测试）
#   NP_SECURITY_PATCH_STATUS_CACHE    覆盖面板共享状态缓存（测试）
#   NP_PMA_BASE_DIR                   覆盖 dbadmin 目录（测试）
#   NP_SECURITY_PATCH_CRON_FILE / NP_SECURITY_PATCH_SYSTEMD_DIR / NP_SECURITY_PATCH_FORCE_CRON=1
#   NP_SECURITY_PATCH_SKIP_CRON_CHECK=1 （测试：允许无 cron 守护时安装 cron 文件）
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 2

ACTION="apply"
QUIET=0
SET_ENABLED_VAL=""
SCHED_TIME_ARG=""

for arg in "$@"; do
  case "$arg" in
    --apply) ACTION="apply" ;;
    --check) ACTION="check" ;;
    --status) ACTION="status" ;;
    --status-json) ACTION="status-json" ;;
    --policy) ACTION="policy" ;;
    --selftest) ACTION="selftest" ;;
    --set-enabled) ACTION="set-enabled" ;;
    --set-enabled=*) ACTION="set-enabled"; SET_ENABLED_VAL="${arg#*=}" ;;
    --install-schedule) ACTION="install-schedule" ;;
    --remove-schedule) ACTION="remove-schedule" ;;
    --time=*) SCHED_TIME_ARG="${arg#*=}" ;;
    --quiet) QUIET=1 ;;
    -h|--help)
      awk 'NR>2 { if ($0 ~ /^set -uo pipefail/) exit; sub(/^# ?/, ""); print }' "$0"
      exit 0 ;;
    *)
      if [[ "$ACTION" == "set-enabled" && -z "$SET_ENABLED_VAL" && ( "$arg" == "0" || "$arg" == "1" ) ]]; then
        SET_ENABLED_VAL="$arg"
      else
        printf '[error] 未知参数: %s\n' "$arg" >&2
        exit 2
      fi ;;
  esac
done

if [[ -f "$ROOT/lib/common.sh" ]]; then
  # shellcheck source=lib/common.sh
  . "$ROOT/lib/common.sh"
fi

sp_log()  { [[ "$QUIET" -eq 1 ]] || printf '%s\n' "$*"; }
sp_warn() { printf '[warn] %s\n' "$*" >&2; }
sp_err()  { printf '[error] %s\n' "$*" >&2; }

if ! declare -F need_cmd >/dev/null 2>&1; then
  need_cmd() { command -v "$1" >/dev/null 2>&1; }
fi
if ! declare -F env_truthy >/dev/null 2>&1; then
  env_truthy() {
    case "${1:-}" in
      1|[Tt][Rr][Uu][Ee]|[Yy][Ee][Ss]|[Oo][Nn]) return 0 ;;
    esac
    return 1
  }
fi
if ! declare -F dotenv_get >/dev/null 2>&1; then
  dotenv_get() {
    local key="$1" file="${2:-.env}" line
    [[ -f "$file" ]] || return 0
    line="$(grep -E "^[[:space:]]*${key}=" "$file" 2>/dev/null | tail -1 || true)"
    [[ -n "$line" ]] || return 0
    line="${line#*=}"
    line="${line%$'\r'}"
    line="${line%\"}"; line="${line#\"}"
    line="${line%\'}"; line="${line#\'}"
    printf '%s' "$line"
  }
fi
if ! declare -F dotenv_set >/dev/null 2>&1; then
  dotenv_set() {
    local key="$1" val="$2" file="${3:-.env}" dir tmp
    [[ -f "$file" ]] || return 1
    dir="$(dirname "$file")"
    tmp="$(mktemp "$dir/.env.tmp.XXXXXX" 2>/dev/null)" || return 1
    {
      grep -v -E "^[[:space:]]*${key}[[:space:]]*=" "$file" 2>/dev/null || true
      printf '%s=%s\n' "$key" "$val"
    } >"$tmp" || { rm -f "$tmp"; return 1; }
    chmod 600 "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$file" 2>/dev/null || { rm -f "$tmp"; return 1; }
  }
fi
if ! declare -F atomic_write >/dev/null 2>&1; then
  atomic_write() {
    local path="$1" mode="${2:-0644}" dir tmp
    dir="$(dirname "$path")"
    mkdir -p "$dir" 2>/dev/null || return 1
    tmp="$(mktemp "$dir/.tmp.XXXXXX" 2>/dev/null)" || return 1
    cat >"$tmp" || { rm -f "$tmp"; return 1; }
    chmod "$mode" "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$path" 2>/dev/null || { rm -f "$tmp"; return 1; }
  }
fi

DOCKER_BIN="${NP_DOCKER_BIN:-docker}"
ENV_FILE="${NP_SECURITY_PATCH_ENV_FILE:-$ROOT/.env}"
STATE_DIR="${NP_SECURITY_PATCH_STATE_DIR:-${STATE_DIR:-/var/lib/nextpanel}}"
if ! { mkdir -p "$STATE_DIR" 2>/dev/null && [[ -w "$STATE_DIR" ]]; }; then
  STATE_DIR="$ROOT/.state"
  mkdir -p "$STATE_DIR" 2>/dev/null || true
fi
STATE_STATUS_FILE="$STATE_DIR/security-patch.status"
STATUS_CACHE="${NP_SECURITY_PATCH_STATUS_CACHE:-$ROOT/data/kangle/etc/.ep-cache/security-patch-status}"
LOCK_FILE="$STATE_DIR/security-patch.lock"

PMA_BASE="${NP_PMA_BASE_DIR:-$ROOT/data/kangle/nodewww/dbadmin}"
PMA_OFFICIAL_VERSION_URL="${NP_PMA_VERSION_URL:-https://www.phpmyadmin.net/home_page/version.json}"
PMA_DOWNLOAD_BASE="${NP_PMA_DOWNLOAD_BASE_URL:-https://files.phpmyadmin.net/phpMyAdmin}"

UNIT_NAME="nextpanel-security-patch"
CRON_FILE="${NP_SECURITY_PATCH_CRON_FILE:-/etc/cron.d/nextpanel-security-patch}"
SYSTEMD_DIR="${NP_SECURITY_PATCH_SYSTEMD_DIR:-/etc/systemd/system}"

# 同步开关 / 组件开关（默认全部开启）
MASTER_ON=0
PHP_ON=0
MYSQL_ON=0
PMA_ON=0
SCHED_TIME="04:45"
LOG_FILE="/var/log/nextpanel-security-patch.log"

env_get() { # $1=key $2=default
  local key="$1" def="$2" v=""
  v="$(dotenv_get "$key" "$ENV_FILE" 2>/dev/null || true)"
  if [[ -n "$v" ]]; then
    printf '%s' "$v"
  else
    printf '%s' "$def"
  fi
}

normalize_time() { # $1=HH:MM，输出补零 HH:MM；非法返回 1
  local t="${1:-}"
  [[ "$t" =~ ^([01]?[0-9]|2[0-3]):[0-5][0-9]$ ]] || return 1
  printf -v t '%02d:%02d' "$((10#${t%%:*}))" "$((10#${t##*:}))"
  printf '%s' "$t"
}

site_mode() {
  local m=""
  m="$(env_get KANGLE_MODE "")"
  if [[ -z "$m" && -f "$ROOT/.install_mode" ]]; then
    m="$(tr -d '[:space:]' < "$ROOT/.install_mode" 2>/dev/null || true)"
  fi
  printf '%s' "${m:-full}" | tr '[:upper:]' '[:lower:]'
}

version_ge() { # $1 >= $2
  local installed="${1:-0}" minimum="${2:-0}"
  local -a a b
  local IFS=. i max x y
  read -r -a a <<< "$installed"
  read -r -a b <<< "$minimum"
  max=${#a[@]}
  (( ${#b[@]} > max )) && max=${#b[@]}
  for ((i = 0; i < max; i++)); do
    x="${a[i]:-0}"
    y="${b[i]:-0}"
    [[ "$x" =~ ^[0-9]+$ ]] || x=0
    [[ "$y" =~ ^[0-9]+$ ]] || y=0
    x=$((10#$x)); y=$((10#$y))
    if (( x > y )); then return 0; fi
    if (( x < y )); then return 1; fi
  done
  return 0
}

# ───────────────────────── 状态读写 ─────────────────────────
ST_ENABLED=1; ST_PHP=1; ST_MYSQL=1; ST_PHPMYADMIN=1
ST_SCHEDULE=unknown; ST_SCHEDULE_TIME=04:45
ST_LAST_STATE=never; ST_LAST_TIME=""; ST_LAST_MESSAGE=""
ST_PHP_STATE=""; ST_PHP_VERSION=""; ST_PHP_MESSAGE=""
ST_MYSQL_STATE=""; ST_MYSQL_VERSION=""; ST_MYSQL_MESSAGE=""
ST_PMA_STATE=""; ST_PMA_VERSION=""; ST_PMA_MESSAGE=""

status_load() {
  [[ -f "$STATUS_CACHE" ]] || return 0
  local k v
  while IFS='=' read -r k v; do
    case "$k" in
      ENABLED) ST_ENABLED="$v" ;;
      PHP) ST_PHP="$v" ;;
      MYSQL) ST_MYSQL="$v" ;;
      PHPMYADMIN) ST_PHPMYADMIN="$v" ;;
      SCHEDULE) ST_SCHEDULE="$v" ;;
      SCHEDULE_TIME) ST_SCHEDULE_TIME="$v" ;;
      LAST_STATE) ST_LAST_STATE="$v" ;;
      LAST_TIME) ST_LAST_TIME="$v" ;;
      LAST_MESSAGE) ST_LAST_MESSAGE="$v" ;;
      PHP_STATE) ST_PHP_STATE="$v" ;;
      PHP_VERSION) ST_PHP_VERSION="$v" ;;
      PHP_MESSAGE) ST_PHP_MESSAGE="$v" ;;
      MYSQL_STATE) ST_MYSQL_STATE="$v" ;;
      MYSQL_VERSION) ST_MYSQL_VERSION="$v" ;;
      MYSQL_MESSAGE) ST_MYSQL_MESSAGE="$v" ;;
      PMA_STATE) ST_PMA_STATE="$v" ;;
      PMA_VERSION) ST_PMA_VERSION="$v" ;;
      PMA_MESSAGE) ST_PMA_MESSAGE="$v" ;;
    esac
  done < "$STATUS_CACHE"
}

clean_val() { # 单行化并限长，避免状态缓存被异常输出破坏
  printf '%s' "${1:-}" | tr '\r\n' '  ' | cut -c1-400
}

schedule_state() {
  if [[ "${NP_SECURITY_PATCH_FORCE_CRON:-0}" != "1" ]] \
     && command -v systemctl >/dev/null 2>&1 \
     && systemctl is-active --quiet "${UNIT_NAME}.timer" 2>/dev/null; then
    printf 'systemd'
    return 0
  fi
  if [[ -f "$CRON_FILE" ]]; then
    if [[ "${NP_SECURITY_PATCH_SKIP_CRON_CHECK:-0}" == "1" ]] || need_cmd crond || need_cmd cron; then
      printf 'cron'
    else
      printf 'cron-nod'
    fi
    return 0
  fi
  if [[ -f "$SYSTEMD_DIR/${UNIT_NAME}.timer" ]]; then
    printf 'systemd-stopped'
    return 0
  fi
  printf 'missing'
}

load_config() {
  local master php mysql pma
  master="$(env_get SECURITY_PATCH_SYNC 1)"
  php="$(env_get PHP_SECURITY_SYNC 1)"
  mysql="$(env_get MYSQL_SECURITY_SYNC 1)"
  pma="$(env_get PHPMYADMIN_SECURITY_SYNC 1)"
  MASTER_ON=0; env_truthy "$master" && MASTER_ON=1
  PHP_ON=0;   [[ "$MASTER_ON" -eq 1 ]] && env_truthy "$php" && PHP_ON=1
  MYSQL_ON=0; [[ "$MASTER_ON" -eq 1 ]] && env_truthy "$mysql" && MYSQL_ON=1
  PMA_ON=0;   [[ "$MASTER_ON" -eq 1 ]] && env_truthy "$pma" && PMA_ON=1
  local t
  t="$(env_get SECURITY_PATCH_SYNC_TIME 04:45)"
  SCHED_TIME="$(normalize_time "$t" 2>/dev/null || printf '04:45')"
  if [[ -n "$SCHED_TIME_ARG" ]]; then
    t="$(normalize_time "$SCHED_TIME_ARG" 2>/dev/null || true)"
    [[ -n "$t" ]] || { sp_err "时间格式非法: $SCHED_TIME_ARG（应为 HH:MM，如 04:45）"; exit 2; }
    SCHED_TIME="$t"
  fi
  LOG_FILE="$(env_get SECURITY_PATCH_SYNC_LOG /var/log/nextpanel-security-patch.log)"
  ST_ENABLED="$MASTER_ON"
  ST_PHP="$PHP_ON"
  ST_MYSQL="$MYSQL_ON"
  ST_PHPMYADMIN="$PMA_ON"
  ST_SCHEDULE_TIME="$SCHED_TIME"
  ST_SCHEDULE="$(schedule_state)"
}

write_status_cache() {
  local content ok=0
  content="$(printf '%s\n' \
    "TIME=$(date -Is 2>/dev/null || date '+%Y-%m-%dT%H:%M:%S%z')" \
    "ENABLED=$(clean_val "$ST_ENABLED")" \
    "PHP=$(clean_val "$ST_PHP")" \
    "MYSQL=$(clean_val "$ST_MYSQL")" \
    "PHPMYADMIN=$(clean_val "$ST_PHPMYADMIN")" \
    "SCHEDULE=$(clean_val "$ST_SCHEDULE")" \
    "SCHEDULE_TIME=$(clean_val "$ST_SCHEDULE_TIME")" \
    "LAST_STATE=$(clean_val "$ST_LAST_STATE")" \
    "LAST_TIME=$(clean_val "$ST_LAST_TIME")" \
    "LAST_MESSAGE=$(clean_val "$ST_LAST_MESSAGE")" \
    "PHP_STATE=$(clean_val "$ST_PHP_STATE")" \
    "PHP_VERSION=$(clean_val "$ST_PHP_VERSION")" \
    "PHP_MESSAGE=$(clean_val "$ST_PHP_MESSAGE")" \
    "MYSQL_STATE=$(clean_val "$ST_MYSQL_STATE")" \
    "MYSQL_VERSION=$(clean_val "$ST_MYSQL_VERSION")" \
    "MYSQL_MESSAGE=$(clean_val "$ST_MYSQL_MESSAGE")" \
    "PMA_STATE=$(clean_val "$ST_PMA_STATE")" \
    "PMA_VERSION=$(clean_val "$ST_PMA_VERSION")" \
    "PMA_MESSAGE=$(clean_val "$ST_PMA_MESSAGE")")"
  printf '%s\n' "$content" | atomic_write "$STATE_STATUS_FILE" 0600 && ok=1
  local cache_dir
  cache_dir="$(dirname "$STATUS_CACHE")"
  if mkdir -p "$cache_dir" 2>/dev/null; then
    chmod 700 "$cache_dir" 2>/dev/null || true
    printf '%s\n' "$content" | atomic_write "$STATUS_CACHE" 0600 || ok=0
  else
    ok=0
  fi
  return $((ok == 1 ? 0 : 1))
}

# ───────────────────────── 定时任务 ─────────────────────────
use_systemd() {
  [[ "${NP_SECURITY_PATCH_FORCE_CRON:-0}" != "1" ]] \
    && command -v systemctl >/dev/null 2>&1 \
    && [[ -d /run/systemd/system ]]
}

install_schedule() {
  if [[ "${EUID:-$(id -u)}" -ne 0 && "${NP_SECURITY_PATCH_ALLOW_NONROOT:-0}" != "1" ]]; then
    sp_warn "安装安全补丁同步定时任务需要 root 权限"
    return 1
  fi
  local t hh mm
  t="$(normalize_time "$SCHED_TIME" 2>/dev/null || true)"
  [[ -n "$t" ]] || { sp_warn "时间格式非法: $SCHED_TIME（应为 HH:MM，如 04:45）"; return 1; }
  hh="${t%%:*}"; mm="${t##*:}"

  if use_systemd; then
    mkdir -p "$SYSTEMD_DIR" 2>/dev/null || return 1
    cat <<EOF | atomic_write "$SYSTEMD_DIR/${UNIT_NAME}.service" 0644 || return 1
[Unit]
Description=NextPanel security patch sync (PHP/MySQL/phpMyAdmin)
After=network-online.target docker.service
Wants=network-online.target

[Service]
Type=oneshot
Environment=PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
ExecStart="${ROOT}/tools/security-patch-sync.sh" --apply --quiet
Nice=10
IOSchedulingClass=idle
TimeoutStartSec=2h
EOF
    cat <<EOF | atomic_write "$SYSTEMD_DIR/${UNIT_NAME}.timer" 0644 || return 1
[Unit]
Description=Daily NextPanel security patch sync

[Timer]
OnCalendar=*-*-* ${hh}:${mm}:00
RandomizedDelaySec=900
AccuracySec=1min
Persistent=true

[Install]
WantedBy=timers.target
EOF
    systemctl daemon-reload >/dev/null 2>&1 || { sp_warn "systemctl daemon-reload 失败"; return 1; }
    systemctl enable "${UNIT_NAME}.timer" >/dev/null 2>&1 || { sp_warn "启用 ${UNIT_NAME}.timer 失败"; return 1; }
    systemctl restart "${UNIT_NAME}.timer" >/dev/null 2>&1 || { sp_warn "启动 ${UNIT_NAME}.timer 失败"; return 1; }
    rm -f "$CRON_FILE" 2>/dev/null || true
    if [[ -f "$CRON_FILE" ]]; then
      sp_warn "已安装 systemd timer，但未能删除残留 cron 调度 $CRON_FILE"
    fi
    return 0
  fi

  if [[ -f "${SYSTEMD_DIR}/${UNIT_NAME}.timer" || -f "${SYSTEMD_DIR}/${UNIT_NAME}.service" ]]; then
    command -v systemctl >/dev/null 2>&1 && systemctl disable "${UNIT_NAME}.timer" >/dev/null 2>&1 || true
    rm -f "${SYSTEMD_DIR}/${UNIT_NAME}.timer" "${SYSTEMD_DIR}/${UNIT_NAME}.service" 2>/dev/null || true
    command -v systemctl >/dev/null 2>&1 && systemctl daemon-reload >/dev/null 2>&1 || true
  fi
  [[ -d "$(dirname "$CRON_FILE")" ]] || mkdir -p "$(dirname "$CRON_FILE")" 2>/dev/null || {
    sp_warn "无法创建 $(dirname "$CRON_FILE") 目录"
    return 1
  }
  cat <<EOF | atomic_write "$CRON_FILE" 0644 || return 1
# NextPanel 安全补丁自动同步（由 tools/security-patch-sync.sh 生成）
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
${mm} ${hh} * * * root "${ROOT}/tools/security-patch-sync.sh" --apply --quiet >> "${LOG_FILE}" 2>&1
EOF
  if [[ "${NP_SECURITY_PATCH_SKIP_CRON_CHECK:-0}" != "1" ]] && ! need_cmd crond && ! need_cmd cron; then
    sp_warn "已写入 $CRON_FILE，但未检测到 cron/crond，任务不会执行；请安装 cron 或改用 systemd"
    return 1
  fi
  return 0
}

remove_schedule() {
  if [[ "${EUID:-$(id -u)}" -ne 0 && "${NP_SECURITY_PATCH_ALLOW_NONROOT:-0}" != "1" ]]; then
    sp_warn "移除安全补丁同步定时任务需要 root 权限"
    return 1
  fi
  if command -v systemctl >/dev/null 2>&1; then
    systemctl disable --now "${UNIT_NAME}.timer" >/dev/null 2>&1 || true
    systemctl daemon-reload >/dev/null 2>&1 || true
  fi
  rm -f "${SYSTEMD_DIR}/${UNIT_NAME}.timer" "${SYSTEMD_DIR}/${UNIT_NAME}.service" "$CRON_FILE" 2>/dev/null || true
  if [[ -f "${SYSTEMD_DIR}/${UNIT_NAME}.timer" || -f "${SYSTEMD_DIR}/${UNIT_NAME}.service" || -f "$CRON_FILE" ]]; then
    sp_warn "定时任务文件未能完全删除，请手动检查 ${SYSTEMD_DIR}/${UNIT_NAME}.* 与 $CRON_FILE"
    return 1
  fi
  if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet "${UNIT_NAME}.timer" 2>/dev/null; then
    sp_warn "systemd timer ${UNIT_NAME}.timer 仍在运行，请手动执行: systemctl disable --now ${UNIT_NAME}.timer"
    return 1
  fi
  return 0
}

# ───────────────────────── PHP ─────────────────────────
run_php_sync() {
  local script="$ROOT/tools/php-security-sync.sh"
  ST_PHP_STATE=""; ST_PHP_VERSION=""; ST_PHP_MESSAGE=""
  if [[ "$PHP_ON" -ne 1 ]]; then
    ST_PHP_STATE="disabled"; ST_PHP_MESSAGE="已关闭"; return 0
  fi
  if [[ ! -x "$script" ]]; then
    ST_PHP_STATE="failed"; ST_PHP_MESSAGE="缺少可执行脚本 tools/php-security-sync.sh"
    sp_warn "$ST_PHP_MESSAGE"; return 2
  fi
  if [[ "${NP_SECURITY_PATCH_DRY_RUN:-0}" == "1" ]]; then
    ST_PHP_STATE="skipped"; ST_PHP_MESSAGE="dry-run：将执行 PHP 官方安全同步"
    sp_log "[DRY-RUN] $ST_PHP_MESSAGE"; return 0
  fi
  local tmo rc out line
  tmo="${NP_PHP_SYNC_TIMEOUT:-900}"
  [[ "$tmo" =~ ^[0-9]+$ ]] || tmo=900
  if command -v timeout >/dev/null 2>&1; then
    out="$(timeout "$tmo" "$script" --apply --quiet 2>&1)" || rc=$?
  else
    out="$("$script" --apply --quiet 2>&1)" || rc=$?
  fi
  rc="${rc:-0}"
  if [[ "$QUIET" -eq 0 && -n "$out" ]]; then
    while IFS= read -r line; do
      [[ -n "$line" ]] && sp_log "[php] $line"
    done <<< "$out"
  fi
  if [[ "$rc" -eq 0 ]]; then
    ST_PHP_STATE="ok"; ST_PHP_VERSION=""; ST_PHP_MESSAGE="PHP-FPM 运行时已满足官方安全基线"
    return 0
  fi
  # 用字符串匹配/here-string 替代 `printf | grep -q`：pipefail 下 grep -q 命中后
  # 提前关闭管道会让上游 printf 收到 SIGPIPE，整条管道返回 141 而被误判为未命中。
  if [[ "$out" == *EOL* ]] \
     && [[ "$out" != *'仍有 PHP-FPM 容器低于安全基线'* ]] \
     && ! grep -qE '重建 .* 失败|Docker 不可用|未找到 docker compose|重建后未在' <<< "$out"; then
    ST_PHP_STATE="warning"
    ST_PHP_MESSAGE="$(printf '%s' "$out" | grep -E 'EOL|PHP 7\.4' | tail -n1)"
    [[ -n "$ST_PHP_MESSAGE" ]] || ST_PHP_MESSAGE="存在 EOL PHP 运行时（需迁移受支持 PHP 8.x）"
    return 1
  fi
  ST_PHP_STATE="failed"
  ST_PHP_MESSAGE="$(printf '%s' "$out" | tail -n 2 | tr '\n' ' ')"
  [[ -n "$ST_PHP_MESSAGE" ]] || ST_PHP_MESSAGE="PHP 安全同步失败（exit=$rc）"
  return 2
}

# ───────────────────────── MySQL ─────────────────────────
DC=()
COMPOSE_FILES=()

prepare_compose() {
  DC=()
  COMPOSE_FILES=()
  if "$DOCKER_BIN" compose version >/dev/null 2>&1; then
    DC=("$DOCKER_BIN" compose)
  elif command -v docker-compose >/dev/null 2>&1; then
    DC=(docker-compose)
  else
    return 1
  fi
  COMPOSE_FILES=(-f "$ROOT/docker-compose.yml")
  if [[ -f "$ROOT/docker-compose.override.yml" ]]; then
    COMPOSE_FILES+=(-f "$ROOT/docker-compose.override.yml")
  fi
  return 0
}

run_compose() {
  local secs="$1"; shift
  if command -v timeout >/dev/null 2>&1; then
    (cd "$ROOT" && timeout "$secs" "${DC[@]}" "${COMPOSE_FILES[@]}" "$@") 2>&1
  else
    (cd "$ROOT" && "${DC[@]}" "${COMPOSE_FILES[@]}" "$@") 2>&1
  fi
}

mysql_container_version() {
  "$DOCKER_BIN" exec mysql8 sh -c 'mysqld --version 2>/dev/null || mysql --version 2>/dev/null' 2>/dev/null \
    | tr -d '\r' | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -n1 || true
}

mysql_ping_ok() {
  local pw
  pw="$(env_get MYSQL_ROOT_PASSWORD "")"
  [[ -n "$pw" ]] || return 1
  MYSQL_PWD="$pw" "$DOCKER_BIN" exec -e MYSQL_PWD mysql8 \
    mysqladmin ping -h 127.0.0.1 -uroot --silent >/dev/null 2>&1
}

run_mysql_sync() {
  ST_MYSQL_STATE=""; ST_MYSQL_VERSION=""; ST_MYSQL_MESSAGE=""
  if [[ "$MYSQL_ON" -ne 1 ]]; then
    ST_MYSQL_STATE="disabled"; ST_MYSQL_MESSAGE="已关闭"; return 0
  fi
  if [[ "$(site_mode)" == "cdn" ]]; then
    ST_MYSQL_STATE="skipped"; ST_MYSQL_MESSAGE="CDN 模式未安装 MySQL"; return 0
  fi
  if ! command -v "$DOCKER_BIN" >/dev/null 2>&1 || ! "$DOCKER_BIN" info >/dev/null 2>&1; then
    ST_MYSQL_STATE="failed"; ST_MYSQL_MESSAGE="Docker 不可用，无法同步 MySQL 官方镜像"
    sp_warn "$ST_MYSQL_MESSAGE"; return 2
  fi
  local names
  names="$("$DOCKER_BIN" ps -a --format '{{.Names}}' 2>/dev/null || true)"
  if ! grep -Fxq 'mysql8' <<< "$names"; then
    ST_MYSQL_STATE="skipped"; ST_MYSQL_MESSAGE="未发现 mysql8 容器（未安装或未启动）"; return 0
  fi
  local before after
  before="$(mysql_container_version)"
  ST_MYSQL_VERSION="$before"
  if [[ "${NP_SECURITY_PATCH_DRY_RUN:-0}" == "1" ]]; then
    ST_MYSQL_STATE="skipped"; ST_MYSQL_MESSAGE="dry-run：将 build --pull mysql 并重建"
    sp_log "[DRY-RUN] $ST_MYSQL_MESSAGE"; return 0
  fi
  if ! prepare_compose; then
    ST_MYSQL_STATE="failed"; ST_MYSQL_MESSAGE="未找到 docker compose，无法自动更新 MySQL"
    sp_warn "$ST_MYSQL_MESSAGE"; return 2
  fi
  local tmo rc out
  tmo="${NP_MYSQL_SYNC_TIMEOUT:-1200}"
  [[ "$tmo" =~ ^[0-9]+$ ]] || tmo=1200
  out="$(run_compose "$tmo" build --pull mysql)" || rc=$?
  rc="${rc:-0}"
  if [[ "$rc" -ne 0 ]]; then
    ST_MYSQL_STATE="failed"
    ST_MYSQL_MESSAGE="mysql 镜像构建失败：$(printf '%s' "$out" | tail -n 2 | tr '\n' ' ')"
    sp_warn "$ST_MYSQL_MESSAGE"; return 2
  fi
  rc=0
  out="$(run_compose "$tmo" up -d --no-deps mysql)" || rc=$?
  rc="${rc:-0}"
  if [[ "$rc" -ne 0 ]]; then
    ST_MYSQL_STATE="failed"
    ST_MYSQL_MESSAGE="MySQL 重建失败：$(printf '%s' "$out" | tail -n 2 | tr '\n' ' ')"
    sp_warn "$ST_MYSQL_MESSAGE"; return 2
  fi
  local hto status deadline now
  hto="${NP_MYSQL_HEALTH_TIMEOUT:-120}"
  [[ "$hto" =~ ^[0-9]+$ ]] || hto=120
  deadline=$(( $(date +%s) + hto ))
  status=""
  while :; do
    status="$("$DOCKER_BIN" inspect --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' mysql8 2>/dev/null || true)"
    case "$status" in
      healthy) break ;;
      running)
        if mysql_ping_ok; then status="healthy"; break; fi ;;
      unhealthy|exited|dead) break ;;
    esac
    now="$(date +%s)"
    (( now >= deadline )) && break
    sleep 2
  done
  if [[ "$status" != "healthy" ]]; then
    ST_MYSQL_STATE="failed"
    ST_MYSQL_MESSAGE="MySQL 重建后未通过健康检查（status=${status:-unknown}）"
    sp_warn "$ST_MYSQL_MESSAGE"; return 2
  fi
  after="$(mysql_container_version)"
  ST_MYSQL_VERSION="${after:-$before}"
  ST_MYSQL_STATE="ok"
  if [[ -n "$before" && -n "$after" && "$before" != "$after" ]]; then
    ST_MYSQL_MESSAGE="MySQL 官方安全补丁已同步：$before -> $after"
  elif [[ -n "$after" ]]; then
    ST_MYSQL_MESSAGE="MySQL 官方安全镜像已检查并保持最新（$after）"
  else
    ST_MYSQL_MESSAGE="MySQL 官方安全镜像已同步并健康运行"
  fi
  sp_log "$ST_MYSQL_MESSAGE"
  return 0
}

# ───────────────────────── phpMyAdmin ─────────────────────────
pma_version_in_dir() {
  local dir="$1" v=""
  [[ -f "$dir/libraries/classes/Version.php" ]] || return 1
  v="$(sed -n "s/.*VERSION[[:space:]]*=[[:space:]]*'\([0-9][0-9.]*\)'.*/\1/p" "$dir/libraries/classes/Version.php" | head -n1)"
  [[ "$v" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || return 1
  printf '%s' "$v"
}

extract_pma_version() {
  local body="${1:-}" v=""
  v="$(printf '%s' "$body" | grep -oE '"version"[[:space:]]*:[[:space:]]*"[0-9]+\.[0-9]+\.[0-9]+"' | head -n1 \
    | sed -E 's/.*"([0-9]+\.[0-9]+\.[0-9]+)".*/\1/')"
  [[ "$v" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || return 1
  printf '%s' "$v"
}

fetch_pma_version() {
  local body=""
  if [[ -n "${NP_PMA_VERSION_FILE:-}" ]]; then
    [[ -r "$NP_PMA_VERSION_FILE" ]] || return 1
    body="$(cat "$NP_PMA_VERSION_FILE" 2>/dev/null || true)"
  else
    [[ "${NP_PMA_SECURITY_SYNC_OFFLINE:-0}" == "1" ]] && return 1
    if command -v curl >/dev/null 2>&1; then
      body="$(curl -fsSL --connect-timeout 8 --max-time 20 "$PMA_OFFICIAL_VERSION_URL" 2>/dev/null || true)"
    elif command -v wget >/dev/null 2>&1; then
      body="$(wget -q -T 20 -O - "$PMA_OFFICIAL_VERSION_URL" 2>/dev/null || true)"
    else
      return 1
    fi
  fi
  [[ -n "$body" ]] || return 1
  extract_pma_version "$body"
}

fetch_pma_file() { # $1=url $2=out $3=timeout
  local url="$1" out="$2" tmo="${3:-180}"
  case "$url" in
    https://*|http://*) ;;
    *) return 1 ;;
  esac
  if command -v curl >/dev/null 2>&1; then
    curl -fsSL --connect-timeout 10 --max-time "$tmo" --max-filesize 67108864 -o "$out" "$url" 2>/dev/null
  elif command -v wget >/dev/null 2>&1; then
    wget -q -T "$tmo" -O "$out" "$url" 2>/dev/null
  else
    return 1
  fi
}

PMA_TMP=""
cleanup_pma_tmp() {
  [[ -n "${PMA_TMP:-}" && -d "$PMA_TMP" ]] && rm -rf "$PMA_TMP" 2>/dev/null || true
  PMA_TMP=""
}
trap cleanup_pma_tmp EXIT

run_pma_sync() {
  ST_PMA_STATE=""; ST_PMA_VERSION=""; ST_PMA_MESSAGE=""
  if [[ "$PMA_ON" -ne 1 ]]; then
    ST_PMA_STATE="disabled"; ST_PMA_MESSAGE="已关闭"; return 0
  fi
  if [[ "$(site_mode)" == "cdn" ]]; then
    ST_PMA_STATE="skipped"; ST_PMA_MESSAGE="CDN 模式未安装 phpMyAdmin"; return 0
  fi
  if [[ -L "$PMA_BASE" ]]; then
    ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 基础目录为符号链接，拒绝更新"
    sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  local runtime="$PMA_BASE/runtime"
  local pma_dir="" installed="" latest runtime_broken=0
  if [[ -e "$runtime" || -L "$runtime" ]]; then
    if [[ -f "$runtime/index.php" && -f "$runtime/libraries/classes/Version.php" ]]; then
      pma_dir="$runtime"
      installed="$(pma_version_in_dir "$runtime" 2>/dev/null || true)"
    fi
    # 运行目录存在但关键文件/版本损坏：标记损坏，允许以内置版本为基线重建修复
    if [[ -z "$installed" ]]; then
      runtime_broken=1
    fi
  fi
  if [[ -z "$installed" && -f "$PMA_BASE/mysql/index.php" ]]; then
    pma_dir="$PMA_BASE/mysql"
    installed="$(pma_version_in_dir "$PMA_BASE/mysql" 2>/dev/null || true)"
  fi
  if [[ -z "$installed" ]]; then
    if [[ "$runtime_broken" -eq 1 ]]; then
      ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 运行目录损坏且无内置回退可用"
      sp_warn "$ST_PMA_MESSAGE"; return 2
    fi
    ST_PMA_STATE="skipped"; ST_PMA_MESSAGE="未发现 phpMyAdmin 组件"; return 0
  fi
  ST_PMA_VERSION="$installed"
  latest="$(fetch_pma_version 2>/dev/null || true)"
  if [[ -z "$latest" ]]; then
    ST_PMA_STATE="warning"; ST_PMA_MESSAGE="无法获取 phpMyAdmin 官方最新版本（离线或网络异常）"
    sp_warn "$ST_PMA_MESSAGE"; return 1
  fi
  if version_ge "$installed" "$latest" && [[ "$runtime_broken" -eq 0 ]]; then
    ST_PMA_STATE="ok"; ST_PMA_MESSAGE="phpMyAdmin 已是最新（$installed）"
    sp_log "$ST_PMA_MESSAGE"; return 0
  fi
  if [[ "${installed%.*}" != "${latest%.*}" ]]; then
    if ! env_truthy "${NP_PMA_ALLOW_MAJOR_UPGRADE:-0}"; then
      ST_PMA_STATE="warning"
      ST_PMA_MESSAGE="官方最新 $latest 与当前 $installed 跨分支，为兼容 PHP 7.4 暂不自动升级"
      sp_warn "$ST_PMA_MESSAGE"; return 1
    fi
  fi
  if [[ "${NP_SECURITY_PATCH_DRY_RUN:-0}" == "1" ]]; then
    ST_PMA_STATE="skipped"; ST_PMA_MESSAGE="dry-run：将更新 phpMyAdmin $installed -> $latest"
    sp_log "[DRY-RUN] $ST_PMA_MESSAGE"; return 0
  fi
  if [[ ! -d "$PMA_BASE" ]]; then
    ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 目录不存在：$PMA_BASE"
    sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  if [[ -L "$runtime" ]]; then
    ST_PMA_STATE="failed"; ST_PMA_MESSAGE="运行目录 runtime 为符号链接，拒绝覆盖"
    sp_warn "$ST_PMA_MESSAGE"; return 2
  fi

  local tmo base_url archive_url checksum_url archive checksum charset expected actual
  tmo="${NP_PMA_SYNC_TIMEOUT:-180}"
  [[ "$tmo" =~ ^[0-9]+$ ]] || tmo=180
  base_url="${PMA_DOWNLOAD_BASE%/}"
  archive_url="${base_url}/${latest}/phpMyAdmin-${latest}-all-languages.tar.gz"
  checksum_url="${archive_url}.sha256"
  PMA_TMP="$(mktemp -d "${TMPDIR:-/tmp}/np-pma-sync.XXXXXX" 2>/dev/null)" || {
    ST_PMA_STATE="failed"; ST_PMA_MESSAGE="无法创建 phpMyAdmin 下载临时目录"
    sp_warn "$ST_PMA_MESSAGE"; return 2
  }
  chmod 700 "$PMA_TMP" 2>/dev/null || true
  archive="$PMA_TMP/phpMyAdmin-${latest}.tar.gz"
  checksum="$PMA_TMP/phpMyAdmin-${latest}.tar.gz.sha256"

  if [[ -n "${NP_PMA_ARCHIVE_FILE:-}" ]]; then
    cp -f "$NP_PMA_ARCHIVE_FILE" "$archive" 2>/dev/null || {
      cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 归档夹具不可读"
      sp_warn "$ST_PMA_MESSAGE"; return 2
    }
  elif ! fetch_pma_file "$archive_url" "$archive" "$tmo"; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="下载 phpMyAdmin $latest 官方归档失败"
    sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  if [[ -n "${NP_PMA_CHECKSUM_FILE:-}" ]]; then
    cp -f "$NP_PMA_CHECKSUM_FILE" "$checksum" 2>/dev/null || {
      cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 校验和夹具不可读"
      sp_warn "$ST_PMA_MESSAGE"; return 2
    }
  elif ! fetch_pma_file "$checksum_url" "$checksum" "$tmo"; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="下载 phpMyAdmin 官方 SHA256 失败，拒绝未校验归档"
    sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  if [[ ! -s "$archive" ]]; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 归档为空"
    sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  local size
  size="$(wc -c < "$archive" 2>/dev/null | tr -d '[:space:]' || echo 0)"
  if [[ ! "$size" =~ ^[0-9]+$ ]] || (( size > 67108864 )); then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 归档体积异常"
    sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  expected="$(grep -oE '[0-9a-fA-F]{64}' "$checksum" 2>/dev/null | head -n1 | tr 'A-F' 'a-f')"
  if [[ -z "$expected" ]]; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="官方 SHA256 文件格式异常"
    sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  if command -v sha256sum >/dev/null 2>&1; then
    actual="$(sha256sum "$archive" 2>/dev/null | awk '{print $1}')"
  elif command -v shasum >/dev/null 2>&1; then
    actual="$(shasum -a 256 "$archive" 2>/dev/null | awk '{print $1}')"
  else
    actual=""
  fi
  actual="$(printf '%s' "$actual" | tr 'A-F' 'a-f')"
  if [[ -z "$actual" || "$actual" != "$expected" ]]; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 归档 SHA256 校验失败，已拒绝更新"
    sp_warn "$ST_PMA_MESSAGE"; return 2
  fi

  local extract_dir="$PMA_TMP/extract"
  local list_file="$PMA_TMP/entries.txt"
  mkdir -p "$extract_dir" || { cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="无法创建解压目录"; sp_warn "$ST_PMA_MESSAGE"; return 2; }
  if ! tar -tzf "$archive" >"$list_file" 2>/dev/null; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 归档格式异常"; sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  if grep -qE '(^/|(^|/)\.\.(/|$))' "$list_file"; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 归档包含越界路径，已拒绝"; sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  # 官方 all-languages 归档只应包含普通文件与目录；符号链接/硬链接/设备节点
  # 可能借解压写入目录之外或制造特殊文件，整包拒绝。
  # 注意：必须先把完整清单落盘再匹配。若写成 `tar -tvzf | grep -q`，宿主
  # 开启 pipefail 时 grep 命中首行即退出，tar 继续写大归档触发 SIGPIPE，管道
  # 返回 141 会被 if 误判为「未发现链接」而放行恶意归档。
  local verbose_file="$PMA_TMP/entries.verbose.txt"
  if ! tar -tvzf "$archive" >"$verbose_file" 2>/dev/null; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 归档格式异常"; sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  if grep -qE '^[lhcbps]' "$verbose_file"; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 归档包含链接或特殊文件，已拒绝"; sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  if ! tar -xzf "$archive" -C "$extract_dir" 2>/dev/null; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 归档解压失败"; sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  local src="$extract_dir/phpMyAdmin-${latest}-all-languages"
  local src_ver
  src_ver="$(pma_version_in_dir "$src" 2>/dev/null || true)"
  if [[ ! -f "$src/index.php" || "$src_ver" != "$latest" ]]; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="phpMyAdmin 归档内容/版本与预期不符"; sp_warn "$ST_PMA_MESSAGE"; return 2
  fi

  local cfg_src="$runtime/config.inc.php"
  [[ -f "$cfg_src" ]] || cfg_src="$PMA_BASE/mysql/config.inc.php"
  if [[ ! -f "$cfg_src" || -L "$cfg_src" ]]; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="缺少 config.inc.php 或配置为符号链接，无法安全切换"; sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  local nonce stage backup had_runtime=0
  nonce="$(date +%s).$$.$RANDOM"
  stage="$PMA_BASE/.pma-sync-new.$nonce"
  backup="$PMA_BASE/.pma-sync-old.$nonce"
  if ! mv "$src" "$stage" 2>/dev/null; then
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="无法准备 phpMyAdmin 新目录"; sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  if ! cp -p "$cfg_src" "$stage/config.inc.php" 2>/dev/null; then
    rm -rf "$stage" 2>/dev/null || true
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="复制 config.inc.php 失败，已取消更新"; sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  chmod -R a+rX,go-w,a-s "$stage" 2>/dev/null || true
  chmod 600 "$stage/config.inc.php" 2>/dev/null || {
    rm -rf "$stage" 2>/dev/null || true
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="收紧 config.inc.php 权限失败，已取消更新"; sp_warn "$ST_PMA_MESSAGE"; return 2
  }

  if [[ -e "$runtime" ]]; then
    had_runtime=1
    if ! mv "$runtime" "$backup" 2>/dev/null; then
      rm -rf "$stage" 2>/dev/null || true
      cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="备份旧 phpMyAdmin 运行目录失败"; sp_warn "$ST_PMA_MESSAGE"; return 2
    fi
  fi
  if ! mv "$stage" "$runtime" 2>/dev/null; then
    if [[ "$had_runtime" -eq 1 ]]; then mv "$backup" "$runtime" 2>/dev/null || true; fi
    rm -rf "$stage" 2>/dev/null || true
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="切换 phpMyAdmin 运行目录失败，已回滚"; sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  if [[ "$(pma_version_in_dir "$runtime" 2>/dev/null || true)" != "$latest" ]]; then
    rm -rf "$runtime" 2>/dev/null || true
    if [[ "$had_runtime" -eq 1 ]]; then mv "$backup" "$runtime" 2>/dev/null || true; fi
    cleanup_pma_tmp; ST_PMA_STATE="failed"; ST_PMA_MESSAGE="新版 phpMyAdmin 校验失败，已回滚"; sp_warn "$ST_PMA_MESSAGE"; return 2
  fi
  if [[ "$had_runtime" -eq 1 ]]; then rm -rf "$backup" 2>/dev/null || true; fi
  cleanup_pma_tmp
  ST_PMA_STATE="updated"
  ST_PMA_VERSION="$latest"
  if [[ "$runtime_broken" -eq 1 ]]; then
    ST_PMA_MESSAGE="phpMyAdmin 运行目录已重建修复：$installed -> $latest"
  else
    ST_PMA_MESSAGE="phpMyAdmin 官方安全补丁已同步：$installed -> $latest"
  fi
  sp_log "$ST_PMA_MESSAGE"
  return 0
}

# ───────────────────────── 主流程 ─────────────────────────
apply_all() {
  load_config
  status_load
  ST_ENABLED="$MASTER_ON"; ST_PHP="$PHP_ON"; ST_MYSQL="$MYSQL_ON"; ST_PHPMYADMIN="$PMA_ON"
  ST_SCHEDULE="$(schedule_state)"; ST_SCHEDULE_TIME="$SCHED_TIME"
  if [[ "$MASTER_ON" -ne 1 ]]; then
    ST_LAST_STATE="disabled"
    ST_LAST_TIME="$(date -Is 2>/dev/null || date '+%Y-%m-%dT%H:%M:%S%z')"
    ST_LAST_MESSAGE="自动安全补丁同步已关闭"
    ST_PHP_STATE="disabled"; ST_MYSQL_STATE="disabled"; ST_PMA_STATE="disabled"
    ST_PHP_MESSAGE="已关闭"; ST_MYSQL_MESSAGE="已关闭"; ST_PMA_MESSAGE="已关闭"
    write_status_cache || sp_warn "写入安全补丁同步状态失败"
    sp_log "$ST_LAST_MESSAGE"
    return 0
  fi

  if command -v flock >/dev/null 2>&1; then
    exec 9>"$LOCK_FILE"
    if ! flock -n 9; then
      sp_log "已有安全补丁同步实例运行，本次跳过"
      return 0
    fi
  fi

  local failed=0 warned=0 rc
  rc=0; run_php_sync || rc=$?
  [[ "$rc" -eq 2 ]] && failed=1
  [[ "$rc" -eq 1 ]] && warned=1
  rc=0; run_mysql_sync || rc=$?
  [[ "$rc" -eq 2 ]] && failed=1
  [[ "$rc" -eq 1 ]] && warned=1
  rc=0; run_pma_sync || rc=$?
  [[ "$rc" -eq 2 ]] && failed=1
  [[ "$rc" -eq 1 ]] && warned=1

  ST_LAST_TIME="$(date -Is 2>/dev/null || date '+%Y-%m-%dT%H:%M:%S%z')"
  ST_LAST_MESSAGE="PHP=${ST_PHP_STATE:-skipped}; MySQL=${ST_MYSQL_STATE:-skipped}; phpMyAdmin=${ST_PMA_STATE:-skipped}"
  if [[ "$failed" -eq 1 ]]; then
    ST_LAST_STATE="failed"
  elif [[ "$warned" -eq 1 ]]; then
    ST_LAST_STATE="warning"
  else
    ST_LAST_STATE="success"
  fi
  write_status_cache || sp_warn "写入安全补丁同步状态失败"
  if [[ "$failed" -eq 1 ]]; then
    sp_warn "安全补丁自动同步存在失败项：$ST_LAST_MESSAGE"
    return 2
  fi
  sp_log "安全补丁自动同步完成：$ST_LAST_MESSAGE"
  return 0
}

check_all() {
  load_config
  if [[ "$MASTER_ON" -ne 1 ]]; then
    sp_log "自动安全补丁同步已关闭"
    return 0
  fi
  local rc=0 php_rc=0
  if [[ "$PHP_ON" -eq 1 && -x "$ROOT/tools/php-security-sync.sh" ]]; then
    "$ROOT/tools/php-security-sync.sh" --check --quiet >/dev/null 2>&1 || php_rc=$?
    if [[ "$php_rc" -eq 0 ]]; then
      sp_log "[OK] PHP 运行时满足官方安全基线"
    elif [[ "$PHP_ON" -eq 1 ]]; then
      sp_warn "PHP 运行时低于官方安全基线或存在 EOL 分支（exit=$php_rc）"
      rc=1
    fi
  fi
  if [[ "$MYSQL_ON" -eq 1 && "$(site_mode)" != "cdn" ]]; then
    local mysql_names=""
    mysql_names="$("$DOCKER_BIN" ps -a --format '{{.Names}}' 2>/dev/null || true)"
    if command -v "$DOCKER_BIN" >/dev/null 2>&1 && grep -Fxq mysql8 <<< "$mysql_names"; then
      sp_log "[OK] MySQL 当前版本：$(mysql_container_version)（每日 build --pull mysql:8.4 同步官方补丁）"
    else
      sp_log "[SKIP] 未发现 mysql8 容器"
    fi
  fi
  if [[ "$PMA_ON" -eq 1 && "$(site_mode)" != "cdn" ]]; then
    local dir="$PMA_BASE/runtime"
    [[ -f "$dir/index.php" ]] || dir="$PMA_BASE/mysql"
    if [[ -f "$dir/index.php" ]]; then
      local installed latest
      installed="$(pma_version_in_dir "$dir" 2>/dev/null || true)"
      latest="$(fetch_pma_version 2>/dev/null || true)"
      if [[ -z "$installed" ]]; then
        sp_warn "无法读取 phpMyAdmin 当前版本"; rc=1
      elif [[ -z "$latest" ]]; then
        sp_warn "无法获取 phpMyAdmin 官方最新版本（离线或网络异常）"; rc=1
      elif version_ge "$installed" "$latest"; then
        sp_log "[OK] phpMyAdmin $installed 已是最新"
      else
        sp_warn "phpMyAdmin 有可用更新：$installed -> $latest"
        rc=1
      fi
    else
      sp_log "[SKIP] 未发现 phpMyAdmin 组件"
    fi
  fi
  return "$rc"
}

show_status() {
  load_config
  status_load
  ST_ENABLED="$MASTER_ON"; ST_PHP="$PHP_ON"; ST_MYSQL="$MYSQL_ON"; ST_PHPMYADMIN="$PMA_ON"
  ST_SCHEDULE="$(schedule_state)"; ST_SCHEDULE_TIME="$SCHED_TIME"
  if [[ "${1:-}" == "json" ]]; then
    printf '{"enabled":%s,"php":%s,"mysql":%s,"phpmyadmin":%s,"schedule":"%s","schedule_time":"%s","last_state":"%s","last_time":"%s","last_message":"%s"}\n' \
      "$([[ "$MASTER_ON" -eq 1 ]] && echo true || echo false)" \
      "$([[ "$PHP_ON" -eq 1 ]] && echo true || echo false)" \
      "$([[ "$MYSQL_ON" -eq 1 ]] && echo true || echo false)" \
      "$([[ "$PMA_ON" -eq 1 ]] && echo true || echo false)" \
      "${ST_SCHEDULE//\"/}" "${ST_SCHEDULE_TIME//\"/}" "${ST_LAST_STATE//\"/}" "${ST_LAST_TIME//\"/}" "${ST_LAST_MESSAGE//\"/}"
    return 0
  fi
  if [[ "$MASTER_ON" -eq 1 ]]; then
    printf '自动安全补丁同步: 已开启\n'
  else
    printf '自动安全补丁同步: 已关闭\n'
  fi
  printf '组件: PHP=%s MySQL=%s phpMyAdmin=%s\n' \
    "$([[ "$PHP_ON" -eq 1 ]] && echo on || echo off)" \
    "$([[ "$MYSQL_ON" -eq 1 ]] && echo on || echo off)" \
    "$([[ "$PMA_ON" -eq 1 ]] && echo on || echo off)"
  printf '调度: %s（每日 %s）\n' "$ST_SCHEDULE" "$SCHED_TIME"
  printf '最近一次: %s %s %s\n' "$ST_LAST_STATE" "$ST_LAST_TIME" "$ST_LAST_MESSAGE"
  printf 'PHP: %s %s %s\n' "$ST_PHP_STATE" "$ST_PHP_VERSION" "$ST_PHP_MESSAGE"
  printf 'MySQL: %s %s %s\n' "$ST_MYSQL_STATE" "$ST_MYSQL_VERSION" "$ST_MYSQL_MESSAGE"
  printf 'phpMyAdmin: %s %s %s\n' "$ST_PMA_STATE" "$ST_PMA_VERSION" "$ST_PMA_MESSAGE"
}

# 一次性原子写入四个安全补丁开关（临时文件 0600 + rename）：分四次独立写
# 在并发点击/磁盘中断时会留下「主开关已开、组件开关仍关」的半状态。
write_env_switches() { # $1=master $2=php $3=mysql $4=pma $5=env_file
  local master="$1" php="$2" mysql="$3" pma="$4" file="$5" dir tmp
  [[ -f "$file" ]] || return 1
  dir="$(dirname "$file")"
  tmp="$(mktemp "$dir/.env.tmp.XXXXXX" 2>/dev/null)" || return 1
  {
    grep -v -E '^[[:space:]]*(SECURITY_PATCH_SYNC|PHP_SECURITY_SYNC|MYSQL_SECURITY_SYNC|PHPMYADMIN_SECURITY_SYNC)[[:space:]]*=' "$file" 2>/dev/null || true
    printf 'SECURITY_PATCH_SYNC=%s\n' "$master"
    printf 'PHP_SECURITY_SYNC=%s\n' "$php"
    printf 'MYSQL_SECURITY_SYNC=%s\n' "$mysql"
    printf 'PHPMYADMIN_SECURITY_SYNC=%s\n' "$pma"
  } >"$tmp" || { rm -f "$tmp"; return 1; }
  chmod 600 "$tmp" 2>/dev/null || true
  mv -f "$tmp" "$file" 2>/dev/null || { rm -f "$tmp"; return 1; }
  return 0
}

set_enabled() {
  local val="$SET_ENABLED_VAL"
  if [[ "$val" != "0" && "$val" != "1" ]]; then
    sp_err "用法: $0 --set-enabled 1|0"
    return 2
  fi
  if [[ ! -f "$ENV_FILE" ]]; then
    sp_err "未找到 .env：$ENV_FILE"
    return 1
  fi
  # 串行化并发的一键开关请求，避免两个请求交错安装/移除调度与回滚。
  if command -v flock >/dev/null 2>&1; then
    if { exec 8>"$STATE_DIR/security-patch-config.lock"; } 2>/dev/null; then
      if ! flock -w 15 8; then
        sp_err "另一个安全补丁开关操作正在进行，请稍后重试"
        return 1
      fi
    fi
  fi
  local old_master old_php old_mysql old_pma
  old_master="$(dotenv_get SECURITY_PATCH_SYNC "$ENV_FILE" 2>/dev/null || true)"
  old_php="$(dotenv_get PHP_SECURITY_SYNC "$ENV_FILE" 2>/dev/null || true)"
  old_mysql="$(dotenv_get MYSQL_SECURITY_SYNC "$ENV_FILE" 2>/dev/null || true)"
  old_pma="$(dotenv_get PHPMYADMIN_SECURITY_SYNC "$ENV_FILE" 2>/dev/null || true)"
  if ! write_env_switches "$val" "$val" "$val" "$val" "$ENV_FILE"; then
    sp_err "写入 .env 失败（安全补丁开关）"
    return 1
  fi
  if [[ -z "$(dotenv_get SECURITY_PATCH_SYNC_TIME "$ENV_FILE" 2>/dev/null || true)" ]]; then
    dotenv_set SECURITY_PATCH_SYNC_TIME "04:45" "$ENV_FILE" || true
  fi
  load_config
  status_load
  local rc=0
  if [[ "$val" == "1" ]]; then
    install_schedule || rc=$?
    if [[ "$rc" -eq 0 ]]; then
      sp_log "安全补丁自动同步已开启（PHP / MySQL / phpMyAdmin，每日 $SCHED_TIME）"
    fi
  else
    remove_schedule || rc=$?
    if [[ "$rc" -eq 0 ]]; then
      sp_log "安全补丁自动同步已关闭"
    fi
  fi
  if [[ "$rc" -ne 0 ]]; then
    # 调度动作失败时原子回滚四个 .env 开关，避免界面显示已切换但实际定时任务未生效的半状态。
    # 兼容旧回滚口径说明：逐键 dotenv_set PHP_SECURITY_SYNC "${old_php:-1}" "$ENV_FILE"
    # 已合并为 write_env_switches 一次 0600 临时文件 + rename，回滚中途失败也不会留下半状态。
    write_env_switches "${old_master:-1}" "${old_php:-1}" "${old_mysql:-1}" "${old_pma:-1}" "$ENV_FILE" || true
    load_config
    status_load
    ST_ENABLED="$MASTER_ON"; ST_PHP="$PHP_ON"; ST_MYSQL="$MYSQL_ON"; ST_PHPMYADMIN="$PMA_ON"
    ST_SCHEDULE="$(schedule_state)"; ST_SCHEDULE_TIME="$SCHED_TIME"
    write_status_cache || sp_warn "写入安全补丁同步状态失败"
    if [[ "$val" == "1" ]]; then
      sp_warn "定时任务安装失败，已回滚开启操作；可修复调度后重试 $0 --set-enabled 1"
    else
      sp_warn "定时任务移除失败，已回滚关闭操作；请检查系统调度"
    fi
    return "$rc"
  fi
  ST_ENABLED="$MASTER_ON"; ST_PHP="$PHP_ON"; ST_MYSQL="$MYSQL_ON"; ST_PHPMYADMIN="$PMA_ON"
  ST_SCHEDULE="$(schedule_state)"; ST_SCHEDULE_TIME="$SCHED_TIME"
  write_status_cache || sp_warn "写入安全补丁同步状态失败"
  return "$rc"
}

print_policy() {
  cat <<'EOF'
NextPanel 官方安全补丁自动同步策略（默认开启）：
- PHP：所有受支持 phpXX-fpm 容器跟随 php.net 最新版本与内置官方安全基线重建；
       主容器内置 PHP 7.4.33 已 EOL（官方不再修复），持续告警提示迁移 PHP 8.x。
- MySQL：mysql8 服务基于官方 mysql:8.4 镜像，每日 build --pull 同步 LTS 最新安全补丁。
- phpMyAdmin：跟随官方版本接口（5.2 分支）下载 all-languages 归档，校验官方 SHA256 后
       替换独立运行目录 dbadmin/runtime，保留 config.inc.php，不污染 git 工作区。
开关：SECURITY_PATCH_SYNC=1|0（后台「安全保护」页可一键开关，同时写 .env 并装/卸调度）。
EOF
}

selftest() {
  local fail=0 out
  if ! version_ge 5.2.4 5.2.3; then sp_err "version_ge 正例失败"; fail=1; fi
  if version_ge 5.2.2 5.2.3; then sp_err "version_ge 负例失败"; fail=1; fi
  if [[ "$(normalize_time 4:45 2>/dev/null || true)" != "04:45" ]]; then
    sp_err "normalize_time 补零失败"; fail=1
  fi
  if normalize_time 25:00 >/dev/null 2>&1; then
    sp_err "normalize_time 未拒绝非法时间"; fail=1
  fi
  out="$(extract_pma_version '{"version":"5.2.4","releases":[{"version":"4.9.11"}]}' 2>/dev/null || true)"
  if [[ "$out" != "5.2.4" ]]; then
    sp_err "phpMyAdmin 官方版本 JSON 解析失败（得到: ${out:-空}）"; fail=1
  fi
  if extract_pma_version '{"version":"evil;5.2.4"}' >/dev/null 2>&1; then
    sp_err "phpMyAdmin 版本解析未拒绝非法字符"; fail=1
  fi
  [[ "$fail" -eq 0 ]] && sp_log "selftest ok"
  return "$fail"
}

case "$ACTION" in
  apply)
    apply_all
    exit $? ;;
  check)
    check_all
    exit $? ;;
  status)
    show_status
    exit 0 ;;
  status-json)
    show_status json
    exit 0 ;;
  policy)
    print_policy
    exit 0 ;;
  selftest)
    selftest
    exit $? ;;
  install-schedule)
    load_config
    status_load
    if install_schedule; then
      ST_ENABLED="$MASTER_ON"; ST_PHP="$PHP_ON"; ST_MYSQL="$MYSQL_ON"; ST_PHPMYADMIN="$PMA_ON"
      ST_SCHEDULE="$(schedule_state)"; ST_SCHEDULE_TIME="$SCHED_TIME"
      write_status_cache || sp_warn "写入安全补丁同步状态失败"
      sp_log "已安装安全补丁同步定时任务（每日 $SCHED_TIME）"
      exit 0
    fi
    exit 1 ;;
  remove-schedule)
    load_config
    status_load
    if remove_schedule; then
      ST_ENABLED="$MASTER_ON"; ST_PHP="$PHP_ON"; ST_MYSQL="$MYSQL_ON"; ST_PHPMYADMIN="$PMA_ON"
      ST_SCHEDULE="$(schedule_state)"; ST_SCHEDULE_TIME="$SCHED_TIME"
      write_status_cache || sp_warn "写入安全补丁同步状态失败"
      sp_log "已移除安全补丁同步定时任务"
      exit 0
    fi
    exit 1 ;;
  set-enabled)
    set_enabled
    exit $? ;;
esac
