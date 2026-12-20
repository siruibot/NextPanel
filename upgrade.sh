#!/usr/bin/env bash
#
# upgrade.sh — NextPanel Heavy 数据安全升级脚本
#
# 职责（阶段顺序经过安全设计，任何失败路径都不会让服务"停在半路"）：
#   阶段一（不停机）：
#     1) 前置检查（git 仓库 / 分支状态 / Docker / Compose）。
#     2) 本地未提交改动自动 stash，升级成功后恢复；恢复冲突则保留 stash 供手动处理。
#     3) git fetch + git merge --ff-only 拉取新版本（显式 fetch，不依赖上游跟踪配置）；
#        拉取失败直接退出 —— 容器从未停止，服务不受影响。
#     4) 若 upgrade.sh 自身随新版本更新，自动以新脚本重新执行（自更新），
#        并传递升级基线提交与 stash 名称，保证回滚与恢复语义不变。
#   阶段二（停机窗口）：
#     5) 停止容器；离线全量备份业务数据与本地配置 -> backups/upgrade-backup-<时间戳>.tar.gz
#        （先停机再备份保证 MySQL 数据文件一致性；备份失败即恢复原状，fail-closed）。
#   阶段三（重建与验证）：
#     6) docker compose up -d --build 重建 —— bind 挂载的 ./data 全程不动，绝不重写 .env。
#     7) 健康检查（3311 / 3312 / 80 端口 + MySQL 连通；旧版 .env 缺密码变量时降级为跳过）。
#     8) 任一环节失败自动回滚到升级前提交并重建容器，数据卷自始至终未被改动。
#   阶段四（收尾）：
#     9) 恢复 stash、清理 Smarty 编译缓存、输出摘要。
#
# 兼容性设计（可从任意历史版本 / 任意状态的部署升级）：
#   - .env.example / docker-compose.override.yml / templates_c 不存在时自动跳过。
#   - 显式 fetch origin + ff-only merge，不依赖分支上游跟踪配置。
#   - 拒绝 detached HEAD 与进行中的 merge / rebase，避免升级脚本破坏仓库状态。
#   - 容器名（nextpanel / mysql8）与端口（80 / 3311 / 3312）自首个版本起未变，直接依赖。
#
# 用法：
#   ./upgrade.sh                      # 交互式升级（本地有未提交改动时询问处理方式）
#   ./upgrade.sh --yes                # 非交互：自动 stash 本地改动并升级
#   ./upgrade.sh --no-backup          # 跳过升级前备份（不推荐）
#   ./upgrade.sh --no-pull            # 跳过代码拉取，仅备份 + 重建（本地改码后使用）
#   ./upgrade.sh --skip-health-check  # 跳过升级后健康检查（不推荐）
#
set -euo pipefail

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$PROJECT_DIR"

# 日志与公共原语统一由 lib/common.sh 提供；库缺失时退化为最小实现，
# 保证极旧部署（仓库不完整）仍能完成升级自举。
LOG_TAG="upgrade"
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
if [[ -f lib/compose.sh ]]; then
  # shellcheck source=lib/compose.sh
  . lib/compose.sh
fi
# GitHub 国内加速：直连失败时用镜像临时改写 origin 再 fetch（不修改 origin 配置）。
if [[ -f lib/github_mirror.sh ]]; then
  # shellcheck source=lib/github_mirror.sh
  . lib/github_mirror.sh
fi

# ───────────────────────── 参数解析 ─────────────────────────
YES=0
DO_BACKUP=1
DO_PULL=1
DO_HEALTH=1
for a in "$@"; do
  case "$a" in
    --yes) YES=1 ;;
    --no-backup) DO_BACKUP=0 ;;
    --no-pull) DO_PULL=0 ;;
    --skip-health-check) DO_HEALTH=0 ;;
    -h|--help) help_header "$0"; exit 0 ;;
    *) die "未知参数: $a（可用 --help 查看全部参数）" ;;
  esac
done

confirm() {
  [[ "$YES" -eq 1 ]] && return 0
  local ans=""
  # 非交互（stdin 关闭 / CI）时 read 返回非 0；必须兜底为「否」。
  # 否则 set -u 会在下一行读取未赋值的 ans 时报 unbound variable，
  # 表现为带本地改动跑升级时直接异常退出，而不是给出「已取消升级」。
  read -r -p "$1 [y/N]: " ans || true
  [[ "$ans" =~ ^[Yy]$ ]]
}

# ───────────────────────── 前置检查 ─────────────────────────
[[ -f docker-compose.yml ]] || die "请在项目仓库根目录运行本脚本。"
command -v git >/dev/null 2>&1 || die "未检测到 git，请先安装 git。"
git rev-parse --is-inside-work-tree >/dev/null 2>&1 || die "当前目录不是 git 仓库，无法自动升级。"

# 自更新（INNER=1）时基线提交与 stash 名称由外层脚本经环境变量传入
INNER="${UPGRADE_INNER:-0}"
BASE_HEAD="${UPGRADE_BASE_HEAD:-}"
STASH_NAME="${UPGRADE_STASH_NAME:-}"

if [[ "$EUID" -ne 0 ]]; then
  warn "当前非 root 用户，若 Docker 权限不足请改用 root 运行。"
fi

DC=()
if command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
  compose_detect || true
elif command -v docker >/dev/null 2>&1; then
  # 装好但守护进程没起来是常见状态（手工 stop / 重启后未自启），
  # 报「未安装 Docker」会把排查方向引向重装，这里给出可执行的修复命令。
  die "Docker 已安装但守护进程未运行，请先执行 systemctl start docker 后重试。"
fi
(( ${#DC[@]} > 0 )) || die "未检测到可用的 Docker Engine 与 Compose 插件，请先安装并启动 Docker。"
[[ -f .env ]] || die "未找到 .env（compose env_file 依赖它）。请先运行 install.sh 完成安装，或从备份恢复 .env。"

# 升级互斥锁：避免自动更新与手动升级同时停机 / 重建
# 自更新（INNER=1）由外层进程继承同一把锁；自动更新（UPGRADE_LOCK_HELD=1）
# 已在调用前持有同一锁文件，也不重复加锁（重复加锁会让自身被判成「已有任务在运行」）。
if [[ "$INNER" -ne 1 && "${UPGRADE_LOCK_HELD:-0}" != "1" && "$EUID" -eq 0 ]] && command -v flock >/dev/null 2>&1; then
  ensure_state_dir
  exec 8>"$STATE_DIR/upgrade.lock"
  flock -n 8 || die "已有升级或自动更新正在运行，请稍后重试。"
fi

# ───────────────────────── 中断信号处理 ─────────────────────────
# 历史实现缺少 SIGINT/SIGTERM trap：阶段二停机后若用户 Ctrl+C，脚本退出但容器永远停着。
# 按当前阶段决定行为：
#   pre-pull   → 未停机，只需恢复 stash → 安全退出
#   post-pull  → 未停机，只需恢复 stash → 安全退出
#   post-down  → 容器已 down，必须调用 restore_service 回滚重建（可能仍失败，要给出手动指引）
#   post-up    → 容器已 up，恢复 stash 后退出即可
# trap 内部显式 set +e：任何失败都不能让 trap 自身中断退出码打印，
# 也避免 restore_service 内部的非致命错误（如 stash 恢复）直接终止 trap。
# 注意：trap 注册点必须在所有依赖变量（BASE_SHORT / COMPOSE_FILES 等）都定义好之后，
# 否则 trap 触发时 `set -u` 下会因为变量未定义直接 exit。
_STAGE="pre-pull"
_INTERRUPTED=0
cleanup_on_interrupt() {
  local rc=$?
  set +e
  if [[ "$_INTERRUPTED" -eq 1 ]]; then
    # 第二次收到信号：强制退出，避免 trap 内部超时/阻塞
    warn "再次收到中断信号，强制退出（容器状态可能不完整）。请手动执行: ${DC[*]:-} ${COMPOSE_FILES[*]:-} up -d --build"
    exit 130
  fi
  _INTERRUPTED=1
  echo >&2
  warn "收到中断信号（SIGINT/SIGTERM），正在按当前阶段做安全清理..."
  case "${_STAGE:-pre-pull}" in
    pre-pull|post-pull)
      # 尚未停机：只恢复 stash，不需要动容器
      restore_stash_on_abort
      warn "升级已中止（服务未受到任何影响）。"
      ;;
    post-down)
      # 容器已 down：必须回滚重建，否则服务永远停机
      warn "阶段二已停机，正在执行回滚重建...（数据卷全程 bind 挂载，未被改动）"
      restore_service
      local rr=$?
      if [[ "$rr" -eq 0 ]]; then
        warn "已回滚到 ${BASE_SHORT:-？}，容器已重建。"
      else
        warn "⚠ 回滚重建未完成！请立即手动执行: git reset --hard ${BASE_SHORT:-<提交号>}; ${DC[*]:-} ${COMPOSE_FILES[*]:-} up -d --build"
      fi
      if [[ -n "${STASH_NAME:-}" ]]; then
        restore_stash_on_abort
      fi
      ;;
    post-up)
      # 容器已 up：恢复 stash 后退出
      if [[ -n "${STASH_NAME:-}" ]]; then
        restore_stash_on_abort
      fi
      warn "升级已中止（容器已在新版本运行，但本地 stash 可能未恢复）。"
      ;;
  esac
  exit 130
}

# ───────────────────────── git 状态门禁 ─────────────────────────
BRANCH="$(git rev-parse --abbrev-ref HEAD)"
if [[ "$BRANCH" == "HEAD" ]]; then
  die "当前处于 detached HEAD，无法安全升级。请先切回分支（如: git checkout main）后重试。"
fi
GD="$(git rev-parse --git-dir)"
if [[ -f "$GD/MERGE_HEAD" || -d "$GD/rebase-merge" || -d "$GD/rebase-apply" ]]; then
  die "检测到未完成的 merge / rebase，请先处理（git status 查看冲突文件）后重试。"
fi
if [[ "$INNER" -ne 1 && "$DO_PULL" -eq 1 ]]; then
  git remote get-url origin >/dev/null 2>&1 || die "未配置 origin 远程仓库，无法自动拉取新版本。"
fi

OLD_HEAD="$(git rev-parse HEAD)"
if [[ -z "$BASE_HEAD" ]]; then
  BASE_HEAD="$OLD_HEAD"
fi
BASE_SHORT="$(git rev-parse --short "$BASE_HEAD")"
OLD_SHORT="$(git rev-parse --short HEAD)"
TS="$(date '+%Y%m%d-%H%M%S')"

# ── 安装模式识别：按模式选择主编排文件（实现见 lib/compose.sh）──
compose_mode_args
[[ -f "$MAIN_COMPOSE" ]] || die "未找到编排文件 $MAIN_COMPOSE（模式: $INSTALL_MODE），请检查仓库完整性。"
COMPOSE_FILES=("${COMPOSE_ARGS[@]}")

# ───────────────────────── 中断信号 trap 注册 ─────────────────────────
# 必须放在 COMPOSE_FILES (行208) / BASE_SHORT (行201) / DC 全部定义好之后，
# 否则 set -u 下 trap 触发会因变量未定义直接退出。
trap cleanup_on_interrupt INT TERM

# 恢复函数：回退到升级前提交并重建容器（数据卷全程 bind 挂载，不受影响）
restore_service() {
  warn "正在恢复到升级前状态（$BASE_SHORT）..."
  # 保护工作区：--no-pull（本地改码后仅重建）时 BASE_HEAD 就是当前 HEAD，
  # 但工作区可能带着用户未提交的修改；直接 reset --hard 会把它们丢掉。
  # 停机备份失败等路径也走这里，因此必须在 reset 前统一 stash。
  if ! git diff --quiet 2>/dev/null || ! git diff --cached --quiet 2>/dev/null; then
    if git stash push -m "pre-restore-$TS" >/dev/null 2>&1; then
      warn "未提交的本地改动已暂存到 stash（pre-restore-$TS），可用 git stash list 查看后 git stash pop 恢复"
    else
      # stash 失败（如 index.lock 残留 / 存在未合并路径）时不能静默 reset：
      # 先把工作区与索引导成补丁留档，至少让用户能找回改动。
      local rescue="$PROJECT_DIR/backups/pre-restore-$TS.diff"
      mkdir -p "$(dirname "$rescue")" 2>/dev/null || true
      { git diff 2>/dev/null; git diff --cached 2>/dev/null; } > "$rescue" 2>/dev/null || true
      chmod 600 "$rescue" 2>/dev/null || true
      warn "本地改动无法暂存，已导出补丁: $rescue（随后的 reset 会覆盖工作区）"
    fi
  fi
  if ! git reset --hard "$BASE_HEAD" >/dev/null 2>&1; then
    # reset 失败（index.lock 残留 / .git 只读 / 权限）时绝不宣称已恢复：
    # 此时代码仍是新版本，容器却按新代码重建，回滚等于没做。
    warn "git reset --hard $BASE_SHORT 失败（工作区可能仍停留在新版本）"
    warn "请手动执行: git reset --hard $BASE_SHORT; ${DC[*]} ${COMPOSE_FILES[*]} up -d --build"
    return 1
  fi
  if "${DC[@]}" "${COMPOSE_FILES[@]}" up -d --build >/dev/null 2>&1; then
    ok "已恢复到 $BASE_SHORT 并重建容器（数据卷自始至终未被改动）"
    return 0
  fi
  # 返回 2 而不是 0：代码已回退但容器没能起来，服务实际不可用。
  # 历史实现只 warn 后隐式返回 0，调用方会继续打印「已回滚到旧版本」，
  # 用户看到的是回滚成功、实际站点 502 / 面板打不开。
  warn "代码已回退到 $BASE_SHORT，但容器重建失败，服务可能未恢复"
  return 2
}

rollback() {
  echo
  warn "升级失败，开始回滚 ..."
  # 回滚前把当前工作区状态存入 stash，避免 reset --hard 丢弃任何未提交内容
  git stash push -m "pre-rollback-$TS" >/dev/null 2>&1 || true
  local rr=0
  restore_service || rr=$?
  if [[ "$rr" -ne 0 ]]; then
    if [[ -n "$BK_FILE" && -f "$BK_FILE" ]]; then
      warn "升级前的数据备份位于: $BK_FILE"
    fi
    if [[ "$rr" -eq 1 ]]; then
      die "升级失败，且自动回滚未完成：代码可能仍停留在新版本，数据卷未被改动。请手动执行: git reset --hard $BASE_SHORT; ${DC[*]} ${COMPOSE_FILES[*]} up -d --build"
    fi
    die "升级失败，代码已回退到 $BASE_SHORT，但容器重建失败，服务可能未恢复；数据卷未被改动。请手动执行: ${DC[*]} ${COMPOSE_FILES[*]} up -d --build"
  fi
  if [[ -n "$BK_FILE" && -f "$BK_FILE" ]]; then
    warn "如需恢复数据，备份位于: $BK_FILE"
  fi
  if [[ -n "$STASH_NAME" ]]; then
    warn "升级前的本地改动仍保留在 stash 中（git stash list 查看，git stash pop 恢复）。"
  fi
  die "升级失败，已回滚到 $BASE_SHORT。"
}

# 中止时把阶段一弹出的 stash 恢复原状（保证"取消升级 = 一切照旧"）
restore_stash_on_abort() {
  # 先取 stash 列表再 grep：set -o pipefail 下 `... | grep -q` 命中后上游被 SIGPIPE
  # 返回 141，整条管道被判假 → 明明有 stash 却被当成不存在、升级丢失本地改动。
  local stash_top
  stash_top="$(git stash list 2>/dev/null | head -1 || true)"
  if [[ -n "$STASH_NAME" ]] && grep -qF "$STASH_NAME" <<<"$stash_top"; then
    git stash pop >/dev/null 2>&1 || true
  fi
}

# ───────────────────────── 阶段一：拉取代码（不停机）─────────────────────────
_STAGE="post-pull"
# 容器此时仍在运行；拉取失败直接退出，服务不受任何影响。
if [[ "$INNER" -eq 1 ]]; then
  log "自更新模式：代码拉取已由外层完成，跳过"
elif [[ "$DO_PULL" -eq 1 ]]; then
  # 只关心已跟踪文件的改动（untracked / gitignore 的运行期数据不影响 merge）
  if ! git diff --quiet || ! git diff --cached --quiet; then
    if confirm "检测到本地未提交改动，自动 stash 后升级（升级成功后尝试恢复）?"; then
      if git stash push -m "upgrade-auto-stash-$TS" >/dev/null 2>&1; then
        STASH_NAME="upgrade-auto-stash-$TS"
        ok "本地改动已 stash（$STASH_NAME）"
      else
        die "git stash 失败，已中止升级。请手动提交或 stash 本地改动后重试。"
      fi
    else
      die "已取消升级。请先提交或 stash 本地改动后重试。"
    fi
  fi

  log "拉取最新代码（git fetch + merge --ff-only，显式指定 origin/$BRANCH，不依赖上游配置）..."
  # 先直连 origin，失败后自动尝试 NP_GIT_MIRRORS 中的镜像前缀（国内网络兜底）。
  if declare -F np_git_fetch >/dev/null 2>&1; then
    git_fetch_rc=0
    np_git_fetch origin "$BRANCH" 2>&1 | sed 's/^/[git] /' || git_fetch_rc=$?
  else
    git_fetch_rc=0
    git_fetch_timeout origin "$BRANCH" 2>&1 | sed 's/^/[git] /' || git_fetch_rc=$?
  fi
  if [[ "$git_fetch_rc" -ne 0 ]]; then
    restore_stash_on_abort
    die "git fetch 失败（网络异常/超时或远端分支 origin/$BRANCH 不存在）。服务未受影响，请检查后重试。"
  fi
  if ! git merge --ff-only "origin/$BRANCH" 2>&1 | sed 's/^/[git] /'; then
    restore_stash_on_abort
    die "本地提交与远端 origin/$BRANCH 分叉，已拒绝自动合并（服务未受影响）。请手动 git pull --rebase 处理后重试。"
  fi
  ok "代码已就绪"

  # 自更新：若 upgrade.sh 自身随本次拉取被更新，立即切换到新脚本重新执行。
  # 传递：升级基线提交（回滚目标）、stash 名称（收尾恢复）、INNER 标记（跳过重复拉取）。
  if ! git diff --quiet "$OLD_HEAD" HEAD -- upgrade.sh 2>/dev/null; then
    log "检测到 upgrade.sh 已随新版本更新，切换到新脚本重新执行..."
    # 显式 export（VAR=x exec 的导出语义在 POSIX 中未指定，不依赖）
    export UPGRADE_INNER=1
    export UPGRADE_BASE_HEAD="$OLD_HEAD"
    export UPGRADE_STASH_NAME="$STASH_NAME"
    exec bash "$PROJECT_DIR/upgrade.sh" "$@"
  fi
else
  log "已跳过代码拉取（--no-pull）"
fi

NEW_SHORT="$(git rev-parse --short HEAD)"

# ───────────────────── 阶段一·五：磁盘空间预检（仅备份模式）─────────────────────
# 备份体积约等于 data/ 体积；提前校验，避免先停机再因磁盘不足失败。
if [[ "$DO_BACKUP" -eq 1 ]]; then
  DATA_KB=0
  for d in data/kangle data/mysql data/homeftp data/acme; do
    [[ -d "$d" ]] || continue
    # du 失败（权限 / 挂载异常）时输出为空，直接参与算术会让 set -e 下的
    # 升级以「syntax error in expression」中止；按 0 处理并交由后续磁盘检查兜底。
    _kb="$(du -sk "$d" 2>/dev/null | awk '{print $1}' || true)"
    [[ "$_kb" =~ ^[0-9]+$ ]] || _kb=0
    DATA_KB=$((DATA_KB + _kb))
  done
  AVAIL_KB="$(df -Pk . | awk 'NR==2{print $4}')"
  NEED_KB=$((DATA_KB * 12 / 10))
  if [[ "$AVAIL_KB" =~ ^[0-9]+$ && "$AVAIL_KB" -lt "$NEED_KB" ]]; then
    die "磁盘空间不足：数据约 $((DATA_KB / 1024))MB，备份需约 $((NEED_KB / 1024))MB，当前可用 $((AVAIL_KB / 1024))MB。请清理后重试（服务未受影响）。"
  fi
fi

# ───────────────────────── 阶段二：停机与备份 ─────────────────────────
_STAGE="post-down"
log "停止容器（bind 数据卷不受影响）..."
if "${DC[@]}" "${COMPOSE_FILES[@]}" down --remove-orphans >/dev/null 2>&1; then
  ok "容器已停止"
else
  # 停止失败仍继续，但必须让用户知道随后是热备份：MySQL 数据文件可能正在写入，
  # 备份仅能作为尽力而为的兜底，不能当作一致性快照。
  warn "容器停止失败，继续升级；本次备份可能为热拷贝，完整性无法完全保证"
fi

# 停机后备份：MySQL 数据文件离线拷贝，保证一致性（热拷贝可能得到损坏的备份）。
BK_FILE=""
if [[ "$DO_BACKUP" -eq 1 ]]; then
  mkdir -p backups
  chmod 700 backups 2>/dev/null || true
  BK_FILE="backups/upgrade-backup-$TS.tar.gz"
  BACKUP_TARGETS=()
  for d in data/kangle data/mysql data/homeftp data/acme; do
    if [[ -d "$d" ]]; then BACKUP_TARGETS+=("$d"); fi
  done
  if [[ -f .env ]]; then BACKUP_TARGETS+=(".env"); fi
  if [[ -f docker-compose.override.yml ]]; then BACKUP_TARGETS+=("docker-compose.override.yml"); fi
  # 与 make backup / uninstall 口径一致：缺了模式标记，按此备份手工恢复的
  # CDN-only 部署会被 mode_detect 判成全量模式，升级时意外拉起 MySQL。
  if [[ -f .install_mode ]]; then BACKUP_TARGETS+=(".install_mode"); fi

  if [[ ${#BACKUP_TARGETS[@]} -eq 0 ]]; then
    warn "未发现任何业务数据，跳过备份"
    BK_FILE=""
  else
    log "升级前备份业务数据与本地配置 -> $BK_FILE"
    # 备份含 .env / 数据库文件，创建即 0600，避免同机其它用户读取
    if ( umask 077; tar -czf "$BK_FILE" "${BACKUP_TARGETS[@]}" 2>/dev/null ) \
       && tar -tzf "$BK_FILE" >/dev/null 2>&1; then
      chmod 600 "$BK_FILE" 2>/dev/null || true
      # 附带校验和，便于异地留存后确认备份未被截断/篡改
      if command -v sha256sum >/dev/null 2>&1; then
        ( umask 077; sha256sum "$BK_FILE" > "$BK_FILE.sha256" )
      elif command -v shasum >/dev/null 2>&1; then
        ( umask 077; shasum -a 256 "$BK_FILE" > "$BK_FILE.sha256" )
      fi
      ok "备份完成并已校验: $BK_FILE ($(du -h "$BK_FILE" | cut -f1))"
      # 备份保留策略：默认最近 5 份，避免每日自动更新累积占满磁盘。
      BK_KEEP=5
      if declare -F dotenv_get >/dev/null 2>&1; then
        BK_KEEP="$(dotenv_get BACKUP_KEEP "$PROJECT_DIR/.env" 2>/dev/null || true)"
      fi
      [[ "$BK_KEEP" =~ ^[0-9]+$ ]] || BK_KEEP=5
      if declare -F prune_backups >/dev/null 2>&1; then
        prune_backups "backups" "$BK_KEEP"
      fi
    else
      rm -f "$BK_FILE" "$BK_FILE.sha256"
      _restore_rc=0
      restore_service || _restore_rc=$?
      if [[ "$_restore_rc" -ne 0 ]]; then
        if [[ "$_restore_rc" -eq 1 ]]; then
          die "备份失败，且自动恢复未完成：代码可能仍停留在新版本，数据卷未做任何改动。请手动执行: git reset --hard $BASE_SHORT; ${DC[*]} ${COMPOSE_FILES[*]} up -d --build"
        fi
        die "备份失败，代码已回退到 $BASE_SHORT，但容器重建失败，服务可能未恢复；数据卷未做任何改动。请手动执行: ${DC[*]} ${COMPOSE_FILES[*]} up -d --build"
      fi
      if [[ -n "$STASH_NAME" ]]; then
        warn "升级前的本地改动仍保留在 stash 中（$STASH_NAME，git stash list 查看后 git stash pop 恢复）。"
      fi
      die "备份失败或校验不通过，已中止升级并恢复到 $BASE_SHORT（数据未做任何改动）。请检查磁盘空间后重试。"
    fi
  fi
else
  log "已跳过备份（--no-backup，不推荐）"
fi

# .env 变量完整性提示：新版本若新增变量，提醒手动补充（绝不自动改写 .env）。
# 旧部署的 .env 没有新变量属正常现象，只提示、不判失败。
if [[ -f .env.example && -f .env ]]; then
  MISSING_KEYS="$(comm -23 \
    <(grep -oE '^[A-Z_]+=' .env.example | tr -d '=' | sort -u) \
    <(grep -oE '^[A-Z_]+=' .env | tr -d '=' | sort -u) || true)"
  if [[ -n "$MISSING_KEYS" ]]; then
    warn ".env 缺少以下变量（新版可能新增），如需启用相关功能请参考 .env.example 手动补充："
    warn "  $MISSING_KEYS"
  fi
fi

# ───────────────────────── 阶段三：重建与健康检查 ─────────────────────────
_STAGE="post-up"
log "重建镜像并启动容器（bind 数据卷不受影响）..."
if ! "${DC[@]}" "${COMPOSE_FILES[@]}" up -d --build; then
  warn "镜像构建或容器启动失败"
  rollback
fi

# 端口就绪与 .env 读取由 lib/compose.sh 提供（wait_port / read_env_var）

HEALTH_OK=1
if [[ "$DO_HEALTH" -eq 1 ]]; then
  # 优先使用容器 healthcheck（kangle 3311 探活）；旧镜像无 healthcheck 时回退端口探测
  # set -e 下必须用 `|| rc=$?` 捕获：直接 `wait_healthy; rc=$?` 在非 0 时会
  # 立即退出脚本，跳过下面的「无 healthcheck 回退端口探测」与不健康时的 rollback。
  HC_RC=0
  wait_healthy nextpanel 60 || HC_RC=$?
  if [[ "$HC_RC" -eq 0 ]]; then
    ok "引擎核心健康检查通过"
  elif [[ "$HC_RC" -eq 2 ]]; then
    log "未检测到引擎核心 healthcheck，回退端口探测"
  else
    warn "引擎核心未在预期时间内变为 healthy"
    HEALTH_OK=0
  fi
  for p in 3311 3312 80; do
    if wait_port "$p"; then
      ok "端口 $p 已就绪"
    else
      warn "端口 $p 未在预期时间内响应"
      HEALTH_OK=0
    fi
  done
  # CDN-only 模式未安装 MySQL 容器，连通检查不适用（面板数据层为 sqlite，无需数据库）
  if [[ "$INSTALL_MODE" == "cdn" ]]; then
    log "CDN-only 模式：未安装网站环境，跳过 MySQL 连通检查"
  # 兼容旧版本部署：.env 缺 MYSQL_ROOT_PASSWORD 时降级为跳过，不判失败、不触发回滚
  elif [[ -z "$(read_env_var MYSQL_ROOT_PASSWORD || true)" ]]; then
    warn "未在 .env 中找到 MYSQL_ROOT_PASSWORD（旧版本部署），跳过 MySQL 连通检查"
  # 口令通过「客户端环境变量 + docker exec -e VAR」（不带 = 值）转发，
  # 不出现在 docker 命令行 argv / ps 中；只在进程 environ 内可见。
  elif MYSQL_PWD="$(read_env_var MYSQL_ROOT_PASSWORD)" docker exec -e MYSQL_PWD mysql8 mysql -uroot -e "SELECT 1" >/dev/null 2>&1; then
    ok "MySQL 连接正常"
  else
    warn "MySQL 连接失败（mysql8 容器状态或 .env 密码异常）"
    HEALTH_OK=0
  fi
else
  log "已跳过健康检查（--skip-health-check）"
fi

if [[ "$HEALTH_OK" -ne 1 ]]; then
  rollback
fi

# ───────────────────────── 阶段四：收尾 ─────────────────────────
# 恢复升级前的本地改动（含自更新场景：外层 stash 的名称经环境变量传入）
if [[ -n "$STASH_NAME" ]]; then
  log "恢复升级前的本地改动（stash: $STASH_NAME）..."
  # 先取再 grep，避免 pipefail 下 head -1 被 SIGPIPE 判假（同 restore_stash_on_abort）
  _stash_top="$(git stash list 2>/dev/null | head -1 || true)"
  if grep -qF "$STASH_NAME" <<<"$_stash_top"; then
    if git stash pop 2>&1 | sed 's/^/[git] /'; then
      ok "本地改动已恢复"
    else
      warn "stash 恢复存在冲突，改动保留在 stash 中（git stash list 查看），请手动处理。"
    fi
  else
    warn "未在 stash 栈顶找到 $STASH_NAME，请手动执行 git stash list 检查恢复。"
  fi
fi

# 面板模板更新后，旧编译缓存会导致页面未生效（README「常见问题」同款处理；旧部署无此目录时跳过）
if [[ -d data/kangle/nodewww/webftp/framework/templates_c ]]; then
  if find data/kangle/nodewww/webftp/framework/templates_c -mindepth 1 -delete 2>/dev/null; then
    ok "已清理 Smarty 编译缓存（模板更新自动生效）"
  else
    # 权限 / 只读导致删除失败时，旧编译模板会被继续命中，升级后页面仍显示旧内容；
    # 历史实现无条件打印「已清理」，用户会误以为模板已更新而去排查别处。
    warn "未能完全清理 Smarty 编译缓存（权限/只读），升级后模板可能仍用旧版本；请手动执行: rm -rf data/kangle/nodewww/webftp/framework/templates_c/*"
  fi
fi

# ───────────────────── 自动更新调度（仅显式开启时补装）─────────────────────
if [[ -x ./np-auto-update.sh && "$EUID" -eq 0 ]]; then
  # 用 dotenv_get 解析，统一处理引号与 CRLF；旧实现手写 sed，Windows 编辑过的
  # .env（AUTO_UPDATE=0\r）会被判为「未关闭」而重新装上定时任务。
  # 注意：dotenv_get 第二个参数是「文件路径」而不是默认值；历史实现误传 1，
  # 实际去读名为 1 的文件 → 永远为空 → AUTO_UPDATE=0 被当成开启并重新装回定时任务。
  # 默认改为关闭：只有 .env 明确 AUTO_UPDATE=1 才补装，避免升级时静默开启夜间自动更新。
  au_off=""
  if declare -F dotenv_get >/dev/null 2>&1; then
    au_off="$(dotenv_get AUTO_UPDATE "$PROJECT_DIR/.env" 2>/dev/null || true)"
  fi
  AU_OFF="${au_off:-0}"
  if [[ "$AU_OFF" == "1" ]]; then
    if ! systemctl is-enabled --quiet nextpanel-auto-update.timer 2>/dev/null \
       && [[ ! -f /etc/cron.d/nextpanel-auto-update ]] \
       && ! systemctl is-enabled --quiet easypanel-auto-update.timer 2>/dev/null \
       && [[ ! -f /etc/cron.d/easypanel-auto-update ]]; then
      if ./np-auto-update.sh --install-schedule >/dev/null 2>&1; then
        ok "已启用每日自动更新（.env 中 AUTO_UPDATE=0 可关闭）"
      else
        warn "自动更新定时任务安装失败，可手动运行: ./np-auto-update.sh --install-schedule"
      fi
    fi
  fi
fi

# ───────────────────── 官方安全补丁自动同步调度（默认开启）─────────────────────
if [[ -x ./tools/security-patch-sync.sh && "$EUID" -eq 0 ]]; then
  sp_sync=""
  if declare -F dotenv_get >/dev/null 2>&1; then
    sp_sync="$(dotenv_get SECURITY_PATCH_SYNC "$PROJECT_DIR/.env" 2>/dev/null || true)"
  fi
  [[ -n "$sp_sync" ]] || sp_sync=1
  case "$(printf '%s' "$sp_sync" | tr '[:upper:]' '[:lower:]')" in
    1|true|yes|on)
      if ./tools/security-patch-sync.sh --install-schedule >/dev/null 2>&1; then
        ok "官方安全补丁自动同步调度已就绪（PHP/MySQL/phpMyAdmin，默认开启）"
      else
        warn "安全补丁自动同步调度安装失败，可手动运行: ./tools/security-patch-sync.sh --install-schedule"
      fi ;;
    *)
      if ./tools/security-patch-sync.sh --remove-schedule >/dev/null 2>&1; then
        ok "SECURITY_PATCH_SYNC=0，已移除安全补丁自动同步调度"
      else
        warn "移除安全补丁自动同步调度失败，可手动运行: ./tools/security-patch-sync.sh --remove-schedule"
      fi ;;
  esac
fi

# ───────────────────────── 完成摘要 ─────────────────────────
echo
echo "=================================================================="
echo -e "  \033[1;32m升级完成\033[0m"
echo "=================================================================="
if [[ "$NEW_SHORT" == "$BASE_SHORT" ]]; then
  echo "  版本: $BASE_SHORT（无代码更新，仅重建容器）"
else
  echo "  版本: $BASE_SHORT -> $NEW_SHORT"
fi
if [[ -n "$BK_FILE" ]]; then
  echo "  备份: $BK_FILE"
fi
echo "  安装模式: $INSTALL_MODE $( [[ "$INSTALL_MODE" == "cdn" ]] && echo '（仅 CDN，无网站环境）' || echo '（全量：面板 + 网站环境）' )"
echo "  编排文件: $MAIN_COMPOSE"
echo "  数据: ./data 全程未改动（bind 挂载），.env 密码保持不变"
echo
echo "  面板访问："
echo "    引擎核心管理:   http://<服务器IP>:3311/"
echo "    NextPanel 后台: http://<服务器IP>:3312/admin/"
echo "=================================================================="
