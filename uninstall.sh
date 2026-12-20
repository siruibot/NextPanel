#!/usr/bin/env bash
#
# uninstall.sh — NextPanel Heavy 干净卸载脚本
#
# 行为：
#   - 停止并移除所有相关容器（nextpanel / mysql / 各 phpX.X-fpm）
#   - 移除自定义网络（compose 项目网络）
#   - 删除由本项目构建的镜像（nextpanel / mysql / phpXX，即 compose 本地构建镜像）
#   - 卸载前默认备份全部业务数据（./data/kangle、./data/mysql、./data/homeftp、./data/acme）
#   - 删除 bind 挂载数据卷为“高危”操作，须显式 --delete-data 并二次确认
#   - 外部基础镜像（mysql:8 / php:X.X-fpm）默认保留；--purge-images 才删除
#   - 可选 --purge-docker 卸载 Docker Engine（仅当确认不再需要时使用）
#
# 用法：
#   ./uninstall.sh                      # 交互式：备份 / 询问是否删数据
#   ./uninstall.sh --yes                # 非交互（仍须 --delete-data 才删数据）
#   ./uninstall.sh --delete-data        # 真正删除 ./data 下所有持久化数据
#   ./uninstall.sh --no-backup          # 跳过卸载前备份
#   ./uninstall.sh --purge-images       # 同时删除外部基础镜像
#   ./uninstall.sh --keep-images        # 连本地构建镜像也保留
#   ./uninstall.sh --purge-docker       # 同时卸载 Docker Engine（高危）
#
set -euo pipefail

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$PROJECT_DIR"

# 日志与公共原语统一由 lib/common.sh 提供；库缺失时退化为最小实现。
LOG_TAG="uninstall"
if [[ -f lib/common.sh ]]; then
  # shellcheck source=lib/common.sh
  . lib/common.sh
else
  log()  { echo -e "\033[1;36m[$LOG_TAG]\033[0m $*" >&2; }
  ok()   { echo -e "\033[1;32m[ ok ]\033[0m $*" >&2; }
  warn() { echo -e "\033[1;33m[warn]\033[0m $*" >&2; }
  die()  { echo -e "\033[1;31m[error]\033[0m $*" >&2; exit 1; }
  help_header() { awk 'NR>2 { if ($0 ~ /^set -euo pipefail/) exit; sub(/^# ?/, ""); print }' "${1:-$0}"; }
fi
if [[ -f lib/compose.sh ]]; then
  # shellcheck source=lib/compose.sh
  . lib/compose.sh
fi

YES=0
DELETE_DATA=0
DO_BACKUP=1
PURGE_IMAGES=0
KEEP_IMAGES=0
PURGE_DOCKER=0
for a in "$@"; do
  case "$a" in
    --yes) YES=1 ;;
    --delete-data) DELETE_DATA=1 ;;
    --no-backup) DO_BACKUP=0 ;;
    --purge-images) PURGE_IMAGES=1 ;;
    --keep-images) KEEP_IMAGES=1 ;;
    --purge-docker) PURGE_DOCKER=1 ;;
    -h|--help) help_header "$0"; exit 0 ;;
    *) die "未知参数: $a（可用 --help 查看全部参数）" ;;
  esac
done

confirm() {
  # $1 = 提示语；返回 0 表示确认。
  # 非交互（stdin 关闭）时 read 会失败，必须兜底为「否」，不能因 set -e 直接退出。
  if [[ "$YES" -eq 1 ]]; then return 0; fi
  local ans=""
  read -r -p "$1 [y/N]: " ans || true
  [[ "${ans:-}" =~ ^[Yy]$ ]]
}

# 检测 compose 命令（优先 plugin，回退独立二进制；无 Docker 时为空并跳过清理）
DC=()
compose_detect || true

# ── 安装模式识别（与 upgrade.sh 同一套逻辑：决定用哪个主编排文件）──
compose_mode_args
# 卸载需清掉本项目全部容器：CDN 模式下即便残留 php-fpm override 也要纳入 down
if [[ -f docker-compose.override.yml ]]; then
  case " ${COMPOSE_ARGS[*]} " in
    *docker-compose.override.yml*) ;;
    *) COMPOSE_ARGS+=(-f docker-compose.override.yml) ;;
  esac
fi

# 需要备份/关注的数据路径
DATA_PATHS=(
  "data/kangle"
  "data/mysql"
  "data/homeftp"
  "data/acme"
)

# ───────────────────────── 0) 移除自动更新任务 ─────────────────────────
# 必须先移除，否则卸载后定时器仍会拉取代码并尝试重建容器
if [[ -x ./np-auto-update.sh ]]; then
  ./np-auto-update.sh --remove-schedule >/dev/null 2>&1 || true
fi
# 兜底清理不依赖 np-auto-update.sh 是否可执行 / 执行成功：脚本缺失、仓库被改坏或
# 非 root 时，systemd timer / cron 仍会残留并在卸载后继续拉代码、尝试重建容器。
if command -v systemctl >/dev/null 2>&1; then
  # 同时清理新名与旧名，保证从 3.2.x 升级后卸载不残留 timer
  for _unit in nextpanel-auto-update easypanel-auto-update; do
    systemctl disable --now "${_unit}.timer" >/dev/null 2>&1 || true
  done
  # /etc 只读时 rm 会失败：必须用 || true 兜底，否则 set -e 会直接中断整个卸载，
  # 下面「回读并告警」的分支根本执行不到。
  rm -f /etc/systemd/system/nextpanel-auto-update.timer /etc/systemd/system/nextpanel-auto-update.service \
        /etc/systemd/system/easypanel-auto-update.timer /etc/systemd/system/easypanel-auto-update.service 2>/dev/null || true
  systemctl daemon-reload >/dev/null 2>&1 || true
fi
rm -f /etc/cron.d/nextpanel-auto-update /etc/cron.d/easypanel-auto-update 2>/dev/null || true
# 回读调度文件删除结果：/etc/systemd 只读或权限异常时 rm 会静默失败，
# 卸载后残留 timer / cron 仍会拉代码并尝试重建容器，而用户已看到「已移除自动更新」。
UPDATE_SCHED_LEFT=0
for _uf in /etc/systemd/system/nextpanel-auto-update.timer \
           /etc/systemd/system/nextpanel-auto-update.service \
           /etc/cron.d/nextpanel-auto-update \
           /etc/systemd/system/easypanel-auto-update.timer \
           /etc/systemd/system/easypanel-auto-update.service \
           /etc/cron.d/easypanel-auto-update; do
  [[ -e "$_uf" ]] && UPDATE_SCHED_LEFT=1
done
# 回读 timer 是否仍在运行：disable --now 失败且 daemon-reload 未生效时，内存中的
# timer 仍会按旧计划触发升级，即使文件已删除也挡不住本机在重启前继续自动更新。
for _unit in nextpanel-auto-update easypanel-auto-update; do
  if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet "${_unit}.timer" 2>/dev/null; then
    UPDATE_SCHED_LEFT=1
  fi
done
if [[ "$UPDATE_SCHED_LEFT" -eq 1 ]]; then
  warn "自动更新调度文件未能完全删除（或 timer 仍在运行），卸载后仍可能触发升级；请手动执行 systemctl disable --now nextpanel-auto-update.timer 并删除 nextpanel-auto-update.* 与 /etc/cron.d/nextpanel-auto-update"
else
  ok "已移除自动更新定时任务"
fi

# ───────────────────────── 官方安全补丁自动同步任务 ─────────────────────────
if [[ -x ./tools/security-patch-sync.sh ]]; then
  ./tools/security-patch-sync.sh --remove-schedule >/dev/null 2>&1 || true
fi
if command -v systemctl >/dev/null 2>&1; then
  systemctl disable --now nextpanel-security-patch.timer >/dev/null 2>&1 || true
  rm -f /etc/systemd/system/nextpanel-security-patch.timer         /etc/systemd/system/nextpanel-security-patch.service 2>/dev/null || true
  systemctl daemon-reload >/dev/null 2>&1 || true
fi
rm -f /etc/cron.d/nextpanel-security-patch 2>/dev/null || true
PATCH_SCHED_LEFT=0
for _pf in /etc/systemd/system/nextpanel-security-patch.timer            /etc/systemd/system/nextpanel-security-patch.service            /etc/cron.d/nextpanel-security-patch; do
  [[ -e "$_pf" ]] && PATCH_SCHED_LEFT=1
done
if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet nextpanel-security-patch.timer 2>/dev/null; then
  PATCH_SCHED_LEFT=1
fi
if [[ "$PATCH_SCHED_LEFT" -eq 1 ]]; then
  warn "安全补丁自动同步调度未能完全删除，请手动检查 /etc/systemd/system/nextpanel-security-patch.* 与 /etc/cron.d/nextpanel-security-patch"
else
  ok "已移除安全补丁自动同步定时任务"
fi

# ───────────────────────── 1) 备份 ─────────────────────────
BK_FILE=""
BK_OK=0
any_data=0
if [[ "$DO_BACKUP" -eq 1 ]]; then
  any_data=0
  for d in "${DATA_PATHS[@]}"; do
    [[ -d "$d" ]] && any_data=1 && break
  done

  if [[ "$any_data" -eq 1 ]]; then
    BK_DIR="backups"
    mkdir -p "$BK_DIR"
    chmod 700 "$BK_DIR" 2>/dev/null || true
    TS="$(date '+%Y%m%d-%H%M%S')"
    BK_FILE="$BK_DIR/uninstall-backup-$TS.tar.gz"
    # 只打包实际存在的目录：CDN-only 模式没有 data/mysql，
    # 直接 tar 一个不存在的路径会让 tar 非零退出，被误判成"备份失败"。
    EXISTING_PATHS=()
    for d in "${DATA_PATHS[@]}"; do
      [[ -d "$d" ]] && EXISTING_PATHS+=("$d")
    done
    log "卸载前备份业务数据 -> $BK_FILE"
    # 与 upgrade.sh 一致：写完立即回读校验，并留存 sha256。
    # 卸载前备份是「删除数据」的最后一道保障，必须 fail-closed。
    if ( umask 077; tar -czf "$BK_FILE" "${EXISTING_PATHS[@]}" 2>/dev/null ) \
       && tar -tzf "$BK_FILE" >/dev/null 2>&1; then
      chmod 600 "$BK_FILE" 2>/dev/null || true
      if command -v sha256sum >/dev/null 2>&1; then
        ( umask 077; sha256sum "$BK_FILE" > "$BK_FILE.sha256" )
      elif command -v shasum >/dev/null 2>&1; then
        ( umask 077; shasum -a 256 "$BK_FILE" > "$BK_FILE.sha256" )
      fi
      BK_OK=1
      ok "备份完成并已校验: $BK_FILE"
    else
      rm -f "$BK_FILE" "$BK_FILE.sha256"
      warn "备份失败或校验不通过: $BK_FILE"
    fi
  else
    log "未发现 ./data 业务数据，跳过备份"
  fi
else
  log "已跳过备份（--no-backup）"
fi

# ───────────────────────── 2) 停止并移除容器 / 网络 ─────────────────────────
# Docker 守护进程未运行时，down / network ls / images 全部失败但退出码被兜底吞掉；
# 若继续按「已移除」收尾，用户会以为容器与网络已清理，实际它们仍在（只是没启动）。
DOCKER_DOWN=0
if (( ${#DC[@]} > 0 )) && ! docker info >/dev/null 2>&1; then
  DOCKER_DOWN=1
  warn "Docker 守护进程未运行，跳过容器 / 网络 / 镜像清理（无法确认当前状态）；请启动 docker 后重试"
fi
if (( ${#DC[@]} > 0 )) && [[ "$DOCKER_DOWN" -eq 0 ]]; then
  log "停止并移除容器、网络（保留 bind 数据卷）..."
  "${DC[@]}" "${COMPOSE_ARGS[@]}" down --remove-orphans >/dev/null 2>&1 \
    || "${DC[@]}" down --remove-orphans >/dev/null 2>&1 \
    || true
  # 兜底：若模式标记与实际部署不符（例如手动换过编排文件），对另一份编排也执行一次 down，
  # 避免残留容器占着 80/443 端口导致重装失败。
  if [[ "$MAIN_COMPOSE" != "docker-compose.yml" ]]; then
    "${DC[@]}" -f docker-compose.yml down --remove-orphans >/dev/null 2>&1 || true
  fi
  # 停止失败不能继续：容器仍挂载着 ./data，此时若继续删数据 / 删镜像，
  # 会得到「提示卸载完成、其实站点还在跑并往已删除目录写」的诡异状态。
  # down 失败通常是 Docker 守护进程不可用（容器本就没跑），此时 ps 为空，可继续。
  if [[ -n "$("${DC[@]}" "${COMPOSE_ARGS[@]}" ps -q 2>/dev/null || true)" ]]; then
    die "容器未能停止，已中止卸载（避免在容器运行中删除数据）。请先手动执行: ${DC[*]} ${COMPOSE_ARGS[*]} down --remove-orphans"
  fi

  # 清理可能残留的旧网络名（项目前缀）
  # compose 项目名取自目录名，可能是任意前缀（如 mypanel_nextpanel_net）；
  # 原正则只匹配 kangle/easypanel 前缀，克隆目录改名后网络会残留。
  # 不用管道 while：子 shell 中的删除失败无法回传给下面的汇总。
  for net in $(docker network ls --format '{{.Name}}' 2>/dev/null \
               | grep -E '(^|_)nextpanel_net$' || true); do
    docker network rm "$net" >/dev/null 2>&1 && ok "移除网络: $net" || true
  done
  # 删除结果必须回读：网络仍被其它容器占用时 rm 会失败；且项目名可能带前缀
  # （<目录名>_nextpanel_net），只 inspect 字面量 nextpanel_net 会漏报并虚报「已移除」。
  _net_left="$(docker network ls --format '{{.Name}}' 2>/dev/null \
    | grep -E '(^|_)nextpanel_net$' || true)"
  if [[ -n "$_net_left" ]]; then
    warn "项目网络仍存在（可能被其它容器占用）: $(printf '%s' "$_net_left" | tr '\n' ' ')"
    warn "请手动检查: docker network rm <名称>"
  else
    ok "容器与项目网络已移除（模式: $INSTALL_MODE）"
  fi

  # ───────────────────────── 3) 删除镜像 ─────────────────────────
  if [[ "$KEEP_IMAGES" -eq 0 ]]; then
    log "删除由本项目本地构建的镜像（nextpanel / mysql / phpXX）..."
    # --rmi local 仅删除 compose 本地构建的镜像，不影响外部拉取的 mysql:8 / php:* 基础镜像
    "${DC[@]}" "${COMPOSE_ARGS[@]}" down --rmi local >/dev/null 2>&1 || true
    if [[ "$MAIN_COMPOSE" != "docker-compose.yml" ]]; then
      "${DC[@]}" -f docker-compose.yml down --rmi local >/dev/null 2>&1 || true
    fi
    # 兜底：显式按项目前缀清除本地构建镜像（不受 compose 状态 / override 缺失影响）。
    # compose 默认项目名取自目录名（如 NextPanel -> nextpanel），构建镜像名为
    # nextpanel-nextpanel / nextpanel-mysql；同时兼容旧版 easypanel-kangle 镜像。
    _proj="$(basename "$PROJECT_DIR" | tr '[:upper:]' '[:lower:]' | sed 's/[^a-z0-9_-]//g')"
    # 先收集再逐个删除：管道里的 while 在子 shell 中执行，失败状态无法回传，
    # 历史实现即使 rmi 全失败也照样打印「本地构建镜像已删除」。
    _local_imgs="$(docker images --format '{{.Repository}}:{{.Tag}}' 2>/dev/null \
      | grep -E "^(kangle-)?easypanel-|^easypanel-|^${_proj}-(nextpanel|kangle|mysql):" || true)"
    _img_fail=0
    while IFS= read -r img; do
      [[ -n "$img" ]] || continue
      if docker rmi -f "$img" >/dev/null 2>&1; then
        ok "删除镜像: $img"
      else
        _img_fail=1
        warn "删除镜像失败: $img（可能仍被容器占用）"
      fi
    done <<< "$_local_imgs"
    if [[ "$_img_fail" -eq 1 ]]; then
      IMAGE_DELETE_OK=0
      warn "部分本地构建镜像未能删除，请手动检查: docker images"
    else
      IMAGE_DELETE_OK=1
      ok "本地构建镜像已删除"
    fi
  else
    log "保留所有镜像（--keep-images）"
  fi
else
  warn "未检测到 docker compose，跳过容器/网络/镜像清理（可能已手动卸载 Docker）"
fi

PURGE_IMG_SUMMARY=""
if [[ "$PURGE_IMAGES" -eq 1 ]] && (( ${#DC[@]} > 0 )); then
  log "删除本项目使用的外部基础镜像（mysql / php-fpm）..."
  # 只删本编排引用的镜像。历史实现按 `mysql:8` / `php:*-fpm` 全局匹配，
  # 会把同机其它项目正在使用的同名基础镜像一并删掉（例如别的面板的 php:8.2-fpm），
  # 那些项目下次启动时才惊觉镜像没了。
  PURGE_LIST="$("${DC[@]}" "${COMPOSE_ARGS[@]}" config --images 2>/dev/null || true)"
  if [[ -z "$PURGE_LIST" ]]; then
    warn "无法从 compose 获取镜像清单，跳过删除外部基础镜像（避免误删其它项目）"
  else
    # 先收集再逐个删除：管道里的 while 在子 shell 执行，失败状态无法回传；
    # 历史实现即使全部 rmi 失败也照样以 0 收尾，用户以为基础镜像已清干净。
    # 这里用 here-string 保证循环在当前 shell，失败可计入汇总与退出码。
    PURGE_IMG_FAIL=0
    PURGE_IMG_ANY=0
    while IFS= read -r img; do
      [[ -n "$img" ]] || continue
      PURGE_IMG_ANY=1
      if docker rmi -f "$img" >/dev/null 2>&1; then
        ok "删除镜像: $img"
      else
        PURGE_IMG_FAIL=1
        warn "删除外部镜像失败: $img（可能仍被其它容器占用）"
      fi
    done <<< "$(printf '%s\n' "$PURGE_LIST" | grep -E '^(mysql:|php:)' | sort -u)"
    if [[ "$PURGE_IMG_FAIL" -eq 1 ]]; then
      PURGE_IMG_SUMMARY="（部分删除失败，请手动检查）"
      EXIT_CODE=1
    elif [[ "$PURGE_IMG_ANY" -eq 1 ]]; then
      PURGE_IMG_SUMMARY="（已删除）"
    else
      PURGE_IMG_SUMMARY="（未找到可删除的外部镜像）"
    fi
  fi
fi

# ───────────────────────── 4) 删除 bind 数据卷（高危）─────────────────────────
if [[ "$DELETE_DATA" -eq 1 ]]; then
  # 备份失败/校验不通过时绝不删数据：否则用户会在「已备份」的错觉下永久丢数据。
  if [[ "$DO_BACKUP" -eq 1 && "$any_data" -eq 1 && "$BK_OK" -ne 1 ]]; then
    die "业务数据备份失败或校验不通过，已拒绝删除 ./data。请修复磁盘/权限后重试；如确认不需要备份，可显式加 --no-backup。"
  fi
  if confirm "⚠️  确认永久删除 ./data 下全部业务数据（不可恢复）?"; then
    DATA_DELETE_OK=1
    for d in "${DATA_PATHS[@]}"; do
      [[ -e "$d" ]] || continue
      rm -rf "$d" 2>/dev/null || true
      # 回读确认：只读挂载 / 权限异常时 rm -rf 会静默失败，若仍按「已删除」收尾，
      # 用户会在「数据已不可恢复」的提示下继续使用残留文件（甚至被再次写入）。
      [[ -e "$d" ]] && { DATA_DELETE_OK=0; warn "未能删除 $d"; }
    done
    # 同时清理 add_php.sh 生成的 override 与扩展配置，以及 v3 新增的安装模式标记
    rm -f docker-compose.override.yml .install_mode 2>/dev/null || true
    # 删除失败不能宣称已清理：残留 override 会在重装时拉起旧 PHP 容器，
    # 残留 .install_mode 会让重装模式判断错误（cdn / full 串味）。
    for _mf in docker-compose.override.yml .install_mode; do
      [[ -e "$_mf" ]] && { DATA_DELETE_OK=0; warn "未能删除 $_mf（只读/权限）"; }
    done
    if [[ "$DATA_DELETE_OK" -eq 1 ]]; then
      ok "数据卷、override 与安装模式标记已删除"
    else
      warn "部分数据未能删除（权限/只读挂载），请手动检查后再清理"
    fi
  else
    # 2 = 用户取消：汇总时要与「删除失败」区分，不能笼统报「已删除」
    DATA_DELETE_OK=2
    warn "已取消删除数据卷，数据保留在 ./data"
  fi
fi

# ───────────────────────── 5) 可选：卸载 Docker Engine（高危）─────────────────────────
if [[ "$PURGE_DOCKER" -eq 1 ]]; then
  warn "即将卸载 Docker Engine。这将影响本机所有 Docker 容器与镜像！"
  if confirm "确认完全卸载 Docker Engine（docker-ce / docker-compose-plugin 等）?"; then
    PURGE_DOCKER_DONE=1
    log "卸载 Docker Engine..."
    # 本项目仅支持 deb + rhel 系：rhel 系的 Fedora / Oracle Linux / Amazon Linux 同样走 dnf，
    # 已在本分支覆盖；未识别包管理器的发行版走 else 仅告警、不致命，无需新增 zypper/apk。
    # 同时覆盖官方仓库包（docker-ce*）与发行版仓库包（docker.io / docker）：
    # 后者是 install.sh 在官方源不可用时的回退安装结果，漏掉会「提示已卸载但 Docker 还在」。
    if command -v dnf >/dev/null 2>&1; then
      dnf remove -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin docker-compose docker docker-compose-plugin 2>/dev/null || true
    elif command -v yum >/dev/null 2>&1; then
      yum remove -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin docker-compose docker 2>/dev/null || true
    elif command -v apt-get >/dev/null 2>&1; then
      apt-get remove -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin docker-compose docker.io docker-compose-v2 2>/dev/null || true
    else
      warn "无法识别包管理器，请手动卸载 Docker。"
    fi
    # 回读真实结果：命令退出 0 不代表已装包都匹配到（发行版包名不同）。
    if command -v docker >/dev/null 2>&1; then
      warn "Docker 命令仍存在（可能由其它包提供），请手动确认卸载结果: command -v docker"
    else
      ok "Docker Engine 已卸载"
    fi
  else
    warn "已取消卸载 Docker Engine。"
  fi
fi

# ───────────────────────── 6) 完成提示（重点提示备份路径）─────────────────────────
DOCKER_SUMMARY="（已保留）"
if [[ "$PURGE_DOCKER" -eq 1 ]]; then
  if [[ "${PURGE_DOCKER_DONE:-0}" -ne 1 ]]; then
    # 用户取消确认时不能沿用「command -v docker 不存在」的推断：
    # 那样会在什么都没做的情况下报告「已卸载」。
    DOCKER_SUMMARY="（已取消）"
  elif command -v docker >/dev/null 2>&1; then
    DOCKER_SUMMARY="（未完全卸载，请手动确认）"
    # 自动化（--yes --purge-docker）依赖退出码判断：命令跑了但 Docker 仍在时
    # 必须返回非 0，否则编排会认为卸载干净并继续下一步。
    EXIT_CODE=1
  else
    DOCKER_SUMMARY="（已卸载）"
  fi
fi
echo
echo "=================================================================="
echo -e "  \033[1;32m卸载完成\033[0m"
echo "=================================================================="
CONTAINER_SUMMARY="已移除"
if (( ${#DC[@]} == 0 )); then
  CONTAINER_SUMMARY="未清理（无 Docker）"
elif [[ "${DOCKER_DOWN:-0}" -eq 1 ]]; then
  CONTAINER_SUMMARY="未清理（Docker 守护进程未运行）"
  EXIT_CODE=1
fi
echo "  容器 / 网络：$CONTAINER_SUMMARY"
# 镜像汇总必须反映真实结果：删除失败 / 无 Docker / Docker 未运行时不能打印「已删除」。
IMAGE_SUMMARY="（已删除）"
if [[ "$KEEP_IMAGES" -eq 1 ]]; then
  IMAGE_SUMMARY="（已保留）"
elif (( ${#DC[@]} == 0 )); then
  IMAGE_SUMMARY="（未清理：无 Docker）"
elif [[ "${DOCKER_DOWN:-0}" -eq 1 ]]; then
  IMAGE_SUMMARY="（未清理：Docker 守护进程未运行）"
elif [[ "${IMAGE_DELETE_OK:-1}" -ne 1 ]]; then
  IMAGE_SUMMARY="（部分删除失败，请手动检查）"
fi
echo "  镜像：本地构建镜像$IMAGE_SUMMARY"
[[ "$PURGE_IMAGES" -eq 1 ]] && echo "  镜像：外部基础镜像${PURGE_IMG_SUMMARY:-（未清理）}"
DATA_SUMMARY="（已保留）"
if [[ "$DELETE_DATA" -eq 1 ]]; then
  case "${DATA_DELETE_OK:-0}" in
    1) DATA_SUMMARY="（已删除）" ;;
    2) DATA_SUMMARY="（已取消，数据保留）" ;;
    *) DATA_SUMMARY="（删除未完成，请手动检查）" ;;
  esac
fi
echo "  数据卷：./data $DATA_SUMMARY"
echo "  Docker Engine：$DOCKER_SUMMARY"
[[ "$DO_BACKUP" -eq 1 && -f "${BK_FILE:-}" ]] && echo "  备份文件: $BK_FILE"
echo
if [[ "$DELETE_DATA" -ne 1 ]]; then
  echo -e "  \033[1;33m重要提示：业务数据仍保留在以下路径，请自行做好备份，否则卸载后若删除目录将无法恢复。\033[0m"
  echo
  echo "    1) PHP 网站程序 / 站点文件："
  echo "       $(pwd)/data/homeftp/"
  echo "       （每个站点对应 data/homeftp/<vhost>/wwwroot/ 下的文件）"
  echo
  if [[ -d data/mysql ]]; then
    echo "    2) MySQL 数据库文件："
    echo "       $(pwd)/data/mysql/"
    echo
  fi
  echo "    3) 引擎核心 / NextPanel 配置与扩展："
  echo "       $(pwd)/data/kangle/"
  echo "       （含站点配置、SSL 证书、ext 扩展模板等）"
  echo
  echo "    4) acme.sh SSL 证书账户与订单数据："
  echo "       $(pwd)/data/acme/"
  echo
  echo "  如需彻底删除这些数据，请执行："
  echo "    ./uninstall.sh --delete-data"
elif [[ "$DELETE_DATA" -eq 1 ]]; then
  if [[ "${DATA_DELETE_OK:-0}" -eq 1 ]]; then
    echo -e "  \033[1;31m./data 下全部业务数据已删除。若未提前备份，数据不可恢复。\033[0m"
  elif [[ "${DATA_DELETE_OK:-0}" -eq 2 ]]; then
    echo -e "  \033[1;33m已取消删除：./data 下数据保持不变。\033[0m"
  else
    # 删除未完成时绝不能说「已删除」：残留目录仍占磁盘，也可能含敏感数据。
    echo -e "  \033[1;31m./data 下仍有数据未能删除（权限/只读挂载），请手动执行: rm -rf data/\033[0m"
    EXIT_CODE=1
  fi
fi
echo "=================================================================="
exit "${EXIT_CODE:-0}"
