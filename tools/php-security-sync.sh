#!/usr/bin/env bash
#
# tools/php-security-sync.sh — PHP 官方安全版本审计与自动同步
#
# 背景：PHP 官方 2026-12-17 安全发布修复 15 个漏洞（5 critical），最低修复版本：
#   8.2.37 / 8.3.38 / 8.4.29 / 8.5.14 / 8.6.1
# 同时覆盖 2026-11-19（CVE-2026-129289 PHP-FPM 请求走私、CVE-2026-115560/126714
# 会话反序列化、FPM 状态页 XSS、epoll UAF 等）与 2026-10-21（CVE-2026-109618/
# 109619 PHP2Shell）的修复基线。主容器内置 PHP 7.4.33 已 EOL，官方不再提供修复，
# 脚本会持续标记为 EOL 并提示迁移受支持 PHP 8.x。
#
# 用法：
#   ./tools/php-security-sync.sh --check     # 审计（默认）：低于基线或 EOL 返回非 0
#   ./tools/php-security-sync.sh --apply     # 自动重建低于基线的受支持 PHP-FPM 容器
#   ./tools/php-security-sync.sh --policy    # 打印官方安全基线表
#   ./tools/php-security-sync.sh --selftest  # 自检版本比较与基线表（不依赖 Docker）
#   ./tools/php-security-sync.sh --quiet ... # 仅输出告警/错误
#
# 环境变量：
#   NP_DOCKER_BIN=docker             指定 docker 可执行文件（容器/测试环境）
#   NP_PHP_SECURITY_SYNC_DRY_RUN=1   --apply 时仅打印将重建的服务，不执行
#   NP_PHP_SECURITY_SYNC_OFFLINE=1   不查询 php.net，仅按内置安全基线表判断
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DOCKER_BIN="${NP_DOCKER_BIN:-docker}"
ACTION="check"
QUIET=0

log()  { [[ "$QUIET" -eq 1 ]] || printf '%s\n' "$*"; }
warn() { printf '[warn] %s\n' "$*" >&2; }
err()  { printf '[error] %s\n' "$*" >&2; }

usage() {
  cat <<'EOF'
用法: tools/php-security-sync.sh [--check|--apply|--policy|--selftest] [--quiet]

  --check     审计运行中的 nextpanel / phpfpm-phpXX 容器 PHP 版本（默认）
  --apply     自动重建低于官方安全基线的受支持 PHP-FPM 容器
  --policy    打印当前 PHP 官方安全修复基线表
  --selftest  校验版本比较与基线表逻辑（不依赖 Docker）
  --quiet     仅输出告警/错误

环境变量:
  NP_DOCKER_BIN=docker             指定 docker 可执行文件
  NP_PHP_SECURITY_SYNC_DRY_RUN=1   --apply 时仅打印将重建的服务
  NP_PHP_SECURITY_SYNC_OFFLINE=1   不查询 php.net，仅按内置安全基线判断
EOF
}

for arg in "$@"; do
  case "$arg" in
    --check) ACTION="check" ;;
    --apply) ACTION="apply" ;;
    --policy) ACTION="policy" ;;
    --selftest) ACTION="selftest" ;;
    --quiet) QUIET=1 ;;
    -h|--help) usage; exit 0 ;;
    *) err "未知参数: $arg"; usage >&2; exit 2 ;;
  esac
done

# 受支持分支的最低安全修复版本（与 php-fpm/Dockerfile 构建门禁保持同一基线）。
min_for_branch() {
  case "$1" in
    8.2) printf '8.2.37' ;;
    8.3) printf '8.3.38' ;;
    8.4) printf '8.4.29' ;;
    8.5) printf '8.5.14' ;;
    8.6) printf '8.6.1' ;;
    *) return 1 ;;
  esac
}

branch_of() {
  local major minor _rest
  IFS=. read -r major minor _rest <<< "${1:-}"
  [[ -n "${major:-}" && -n "${minor:-}" ]] || return 1
  printf '%s.%s' "$major" "$minor"
}

# version_ge <installed> <minimum>：逐段数值比较，支持 8.4 / 8.4.29 等长度。
version_ge() {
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
    x=$((10#$x))
    y=$((10#$y))
    if (( x > y )); then return 0; fi
    if (( x < y )); then return 1; fi
  done
  return 0
}

print_policy() {
  cat <<'EOF'
PHP 官方安全修复基线（2026-12-17 安全发布，含 2026-11-19 / 2026-10-21 修复）：
branch  minimum_fixed
8.2     8.2.37
8.3     8.3.38
8.4     8.4.29
8.5     8.5.14
8.6     8.6.1
EOL     <8.2（含主容器内置 PHP 7.4.33：官方不再提供安全修复，需迁移 PHP 8.x）
重点修复：CVE-2026-151070 MySQL gb18030 转义绕过 SQLi、CVE-2026-128988 shell
多字节转义绕过、CVE-2026-129289 FPM 请求走私、CVE-2026-129292 FPM 状态页 XSS、
CVE-2026-115560/126714 会话反序列化、CVE-2026-109618/109619 PHP2Shell 等。
自动同步目标：在线查询 https://www.php.net/releases/index.php?json&version=<branch>
获取该分支最新官方版本，取「最新版本/内置安全基线」较高者；网络不可达或
NP_PHP_SECURITY_SYNC_OFFLINE=1 时回落到上表安全基线。
EOF
}

# 从 php.net release JSON 提取版本号（纯字符串解析，不依赖 jq/python）。
extract_latest_version() {
  local body="${1:-}" ver
  ver="$(printf '%s' "$body" | tr -d '\n' | sed -n 's/.*"version"[[:space:]]*:[[:space:]]*"\([0-9][0-9.]*\)".*/\1/p')"
  [[ "$ver" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || return 1
  printf '%s' "$ver"
}

fetch_latest_version() {
  local branch="$1" body=""
  if command -v curl >/dev/null 2>&1; then
    body="$(curl -fsSL --connect-timeout 5 --max-time 15 \
      "https://www.php.net/releases/index.php?json&version=${branch}" 2>/dev/null || true)"
  elif command -v wget >/dev/null 2>&1; then
    body="$(wget -qO- --timeout=15 \
      "https://www.php.net/releases/index.php?json&version=${branch}" 2>/dev/null || true)"
  else
    return 1
  fi
  extract_latest_version "$body"
}

declare -A LATEST_CACHE=()
# 目标版本 = max(内置安全基线, php.net 该分支最新官方版本)；首次查询后缓存。
target_version_for_branch() {
  local branch="$1" min latest=""
  min="$(min_for_branch "$branch")" || return 1
  if [[ -n "${LATEST_CACHE[$branch]:-}" ]]; then
    printf '%s' "${LATEST_CACHE[$branch]}"
    return 0
  fi
  if [[ "${NP_PHP_SECURITY_SYNC_OFFLINE:-0}" != "1" ]]; then
    latest="$(fetch_latest_version "$branch" || true)"
  fi
  if [[ -n "$latest" ]] && version_ge "$latest" "$min" && [[ "$(branch_of "$latest" 2>/dev/null || true)" == "$branch" ]]; then
    min="$latest"
  fi
  LATEST_CACHE[$branch]="$min"
  printf '%s' "$min"
}

selftest() {
  local fail=0
  if ! version_ge 8.4.29 8.4.29; then err "version_ge 等号失败"; fail=1; fi
  if ! version_ge 8.5.2 8.4.29; then err "version_ge 主版本比较失败"; fail=1; fi
  if version_ge 8.4.28 8.4.29; then err "version_ge 未识别 8.4.28 < 8.4.29"; fail=1; fi
  if version_ge 8.5.13 8.5.14; then err "version_ge 未识别 8.5.13 < 8.5.14"; fail=1; fi
  if [[ "$(min_for_branch 8.2)" != "8.2.37" || "$(min_for_branch 8.4)" != "8.4.29" || "$(min_for_branch 8.6)" != "8.6.1" ]]; then
    err "安全基线表异常"
    fail=1
  fi
  if min_for_branch 7.4 >/dev/null 2>&1; then
    err "7.4 不应被列为受支持分支"
    fail=1
  fi
  if [[ "$(branch_of 8.4.29)" != "8.4" ]]; then
    err "branch_of 解析异常"
    fail=1
  fi
  if [[ "$(extract_latest_version '{"version":"8.4.30","tags":["security"]}' 2>/dev/null || true)" != "8.4.30" ]]; then
    err "php.net release JSON 版本解析异常"
    fail=1
  fi
  if extract_latest_version '{"version":"evil;8.4.30"}' >/dev/null 2>&1; then
    err "php.net release JSON 解析未拒绝非法版本号"
    fail=1
  fi
  [[ "$fail" -eq 0 ]] && log "selftest ok"
  return "$fail"
}

docker_ready() {
  command -v "$DOCKER_BIN" >/dev/null 2>&1 || return 1
  "$DOCKER_BIN" ps --format '{{.Names}}' >/dev/null 2>&1
}

list_containers() {
  "$DOCKER_BIN" ps --format '{{.Names}}' 2>/dev/null \
    | grep -E '^(nextpanel|phpfpm-php[0-9]+)$' || true
}

container_php_version() {
  local name="$1"
  case "$name" in
    nextpanel)
      "$DOCKER_BIN" exec "$name" sh -c 'if command -v php74 >/dev/null 2>&1; then php74 -r "echo PHP_VERSION;"; elif command -v php >/dev/null 2>&1; then php -r "echo PHP_VERSION;"; fi' 2>/dev/null | tr -d '[:space:]'
      ;;
    phpfpm-php*)
      "$DOCKER_BIN" exec "$name" php -r 'echo PHP_VERSION;' 2>/dev/null | tr -d '[:space:]'
      ;;
  esac
}

OUTDATED=()
EOL_RUNTIMES=()

scan_containers() {
  OUTDATED=()
  EOL_RUNTIMES=()
  local name ver branch min found=0
  while IFS= read -r name; do
    [[ -n "$name" ]] || continue
    found=1
    ver="$(container_php_version "$name")"
    if [[ -z "$ver" ]]; then
      warn "无法读取 $name 的 PHP 版本"
      EOL_RUNTIMES+=("$name")
      continue
    fi
    if ! branch="$(branch_of "$ver")"; then
      warn "[EOL] $name PHP $ver（版本格式异常/不受支持）"
      EOL_RUNTIMES+=("$name")
      continue
    fi
    if ! min="$(min_for_branch "$branch")"; then
      if [[ "$name" == "nextpanel" && "$branch" == "7.4" ]]; then
        warn "[EOL] nextpanel 内置 PHP $ver（PHP 7.4 已 EOL，官方不再修复 2026-10/11/12 安全漏洞；需迁移受支持 PHP 8.x）"
      else
        warn "[EOL] $name PHP $ver（分支 $branch 无官方安全修复）"
      fi
      EOL_RUNTIMES+=("$name")
      continue
    fi
    # 在线跟随 php.net 该分支最新版本；离线/网络失败则用内置安全基线。
    min="$(target_version_for_branch "$branch" 2>/dev/null || printf '%s' "$min")"
    if version_ge "$ver" "$min"; then
      log "[OK] $name PHP $ver >= 目标版本 $min"
    else
      warn "[OUTDATED] $name PHP $ver < 目标版本 $min（官方安全基线/最新发布）"
      OUTDATED+=("$name")
    fi
  done < <(list_containers)
  if [[ "$found" -eq 0 ]]; then
    log "未发现运行中的 nextpanel / phpfpm-phpXX 容器"
  fi
}

wait_version() {
  local name="$1" min="$2" i ver
  for i in $(seq 1 30); do
    ver="$(container_php_version "$name")"
    if [[ -n "$ver" ]] && version_ge "$ver" "$min"; then
      return 0
    fi
    sleep 2
  done
  return 1
}

apply_updates() {
  if ! docker_ready; then
    err "Docker 不可用（${DOCKER_BIN}），无法自动同步 PHP 安全补丁"
    return 2
  fi
  scan_containers
  local rc=0

  if [[ ${#OUTDATED[@]} -gt 0 ]]; then
    local -a DC=() files=()
    if "$DOCKER_BIN" compose version >/dev/null 2>&1; then
      DC=("$DOCKER_BIN" compose)
    elif command -v docker-compose >/dev/null 2>&1; then
      DC=(docker-compose)
    else
      err "未找到 docker compose，无法自动重建 PHP-FPM 容器"
      return 2
    fi
    files=(-f "$ROOT/docker-compose.yml")
    if [[ -f "$ROOT/docker-compose.override.yml" ]]; then
      files+=(-f "$ROOT/docker-compose.override.yml")
    fi

    local name service ver branch min
    for name in "${OUTDATED[@]}"; do
      service="${name#phpfpm-}"
      ver="$(container_php_version "$name")"
      branch="$(branch_of "$ver" || true)"
      min="$(target_version_for_branch "$branch" 2>/dev/null || true)"
      if [[ -z "$min" ]]; then
        warn "[SKIP] $name PHP $ver 不受支持，无法自动升级"
        rc=2
        continue
      fi
      if [[ "${NP_PHP_SECURITY_SYNC_DRY_RUN:-0}" == "1" ]]; then
        log "[DRY-RUN] 将重建服务 $service（$name $ver -> >= $min）"
        continue
      fi
      log "同步 $name（服务 $service）：$ver -> 官方安全基线 $min ..."
      # 先 build --pull 拉取最新官方基础镜像；失败时旧容器保持运行，不中断站点。
      if ! (cd "$ROOT" && "${DC[@]}" "${files[@]}" build --pull "$service"); then
        err "重建 $service 镜像失败（docker compose build --pull）"
        rc=2
        continue
      fi
      if ! (cd "$ROOT" && "${DC[@]}" "${files[@]}" up -d --no-deps "$service"); then
        err "重建 $service 容器失败（docker compose up -d --no-deps）"
        rc=2
        continue
      fi
      if wait_version "$name" "$min"; then
        log "[OK] $service 已同步到安全基线 $min"
      else
        err "$service 重建后未在 60s 内达到安全基线 $min"
        rc=2
      fi
    done
  fi

  # 复检：确认没有受支持分支仍低于基线，EOL 运行时明确告警。
  scan_containers
  if [[ ${#OUTDATED[@]} -gt 0 ]]; then
    err "仍有 PHP-FPM 容器低于安全基线：${OUTDATED[*]}"
    rc=2
  fi
  if [[ ${#EOL_RUNTIMES[@]} -gt 0 ]]; then
    warn "存在 EOL/无法自动升级的 PHP 运行时：${EOL_RUNTIMES[*]}（内置 PHP 7.4 需迁移受支持 PHP 8.x）"
    rc=2
  fi
  return "$rc"
}

case "$ACTION" in
  policy)
    print_policy
    ;;
  selftest)
    selftest
    exit $?
    ;;
  check)
    if ! docker_ready; then
      err "Docker 不可用（${DOCKER_BIN}），无法审计 PHP 运行时安全版本"
      exit 2
    fi
    scan_containers
    if [[ ${#OUTDATED[@]} -gt 0 || ${#EOL_RUNTIMES[@]} -gt 0 ]]; then
      [[ ${#OUTDATED[@]} -gt 0 ]] && warn "存在 ${#OUTDATED[@]} 个低于官方安全基线的 PHP-FPM 容器"
      [[ ${#EOL_RUNTIMES[@]} -gt 0 ]] && warn "存在 ${#EOL_RUNTIMES[@]} 个 EOL/不可自动升级的 PHP 运行时"
      exit 1
    fi
    log "全部 PHP 运行时满足官方安全基线"
    ;;
  apply)
    apply_updates
    exit $?
    ;;
esac
