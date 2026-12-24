#!/usr/bin/env bash
#
# install.sh — NextPanel Heavy 一键安装脚本
#
# 职责：
#   1) 检测 Linux 发行版并自动安装 Docker Engine + Compose 插件（如未安装）。
#   2) 设置密码 —— 引擎核心 / NextPanel 后台管理员（两者共用同一引擎核心 WHM 凭证）、
#      MySQL root。任意一项留空则自动生成 16 位随机强密码。
#   3) 生成 .env（KANGLE_ADMIN_PASSWORD / MYSQL_ROOT_PASSWORD / MIRROR_BASE / KANGLE_MODE）。
#   4) 构建并启动 docker compose 编排（nextpanel + mysql + 可选 phpX.X-fpm）。
#   5) 首次启动自动初始化 NextPanel（写入 node 配置 + 建库 + install.lock）。
#   6) 可选 BBR 自动优化（自动检测内核/模块/虚拟化，自适应队列与缓冲区）。
#   7) 可选服务器安全基线（sysctl 网络加固 + fail2ban + 可选已有防火墙）。
#   8) 集成 acme.sh（SSL 证书申请 / 自动续期底层工具）并注册容器内固定续期任务。
#   9) 安装时可选择额外 PHP-FPM 版本（PHP 7.4 已内置在主容器，无需额外安装）。
#  10) 安装每日自动更新任务（systemd timer；无 systemd 时用 cron），
#      每天检查 origin 当前分支并快进同步，复用 upgrade.sh 的备份/健康检查/回滚。
#
# 系统适配 / 安全能力：
#   A) EOL 老系统换源（mirror.sh）：检测到系统已 EOL 时自动切到可用归档源；
#      非 EOL 系统也可用 --mirror=... 主动换镜像站（国内用户提速）。
#   B) DNS 修改与锁定（dns.sh）：**默认不改**；仅当显式指定 --dns-set 时才修改，
#      且"改必加锁"（chattr +i 或守护进程看护），防止被 dhclient / NetworkManager 还原。
#   C) CDN-only 安装模式（--mode=cdn）：只装面板与 CDN 能力，不装 MySQL / php-fpm / phpMyAdmin。
#      面板自身数据层是 sqlite（vhs.db），故不装数据库不影响面板与 CDN 功能。
#   D) Docker registry 镜像加速：多站三步探测（/v2/ → 取该站自身 token → 拉真实 manifest）
#      后择优写入 daemon.json，避免只探 /v2/ 的"假可达"站点。
#
# 代码结构：本文件只保留流程编排，能力下沉到 lib/
#   lib/common.sh   日志 / daemon.json 合并 / 原子写 / 安装模式
#   lib/os.sh       发行版识别 / Docker 安装 / 预检
#   lib/bbr.sh      BBR 自动检测 / 自适应 / 持久化 / 回滚
#   lib/security.sh 安全基线 / fail2ban / 防火墙 / SSH 风险审计
#   lib/compose.sh  Compose 探测 / 编排选型 / 端口与健康等待
#   lib/panel.sh    随机口令 / phpMyAdmin vendor 自检 / 首次登录 / 凭据落盘
#   lib/mysql.sh    root 口令幂等重置（带数据的重装场景）
#   lib/acme.sh     acme.sh 校验安装 / 续期任务
#
# 非交互环境（无 TTY，例如 CI 或 `curl | bash`）不会卡在 read 上：
# 未显式指定的口令自动随机生成，安装模式默认 full，额外 PHP 为空。
#
# 支持的发行版（deb / rhel / suse / arch / alpine 五类家族，详见 docs/compatibility.md）：
#   deb:    Debian 11/12/13、Ubuntu 20.04/22.04/24.04/26.04 LTS，Deepin / UOS 等衍生
#   rhel:   CentOS Stream、RHEL、AlmaLinux、Rocky、Oracle Linux、Amazon Linux、Fedora
#   国产:   银河麒麟、中标麒麟、OpenCloudOS、Anolis、TencentOS、openEuler、EulerOS、
#           阿里云 Linux、BClinux、HCE（可用未测，走发行版仓库兜底）
#   其他:   openSUSE Leap / SLES、Arch / Manjaro、Alpine 宿主（实验性）
#   低于门槛的版本（如 Debian ≤10、Ubuntu ≤18.04、CentOS 7/8 等）已 EOL：
#   仅告警，并由 mirror.sh 自动换到可用归档源后继续安装。
#   极少数系统（CentOS 6、Debian ≤8、Ubuntu <16.04 等）Docker CE 官方已无对应仓库，
#   命中 UNSUPPORTED 档会**明确说明原因后终止**，不卡在半路让用户猜
#   （确需继续可用 --allow-unsupported 强制，风险自负）。
#   不在清单的发行版若已预装 Docker 也可直接运行（否则会提示手动安装 Docker 后重跑）。
#
# 用法：
#   ./install.sh                              # 交互式（逐项询问，可留空随机）
#   ./install.sh --auto                       # 全自动：随机密码 + 自动启用安全基线与 BBR（能力允许时）
#   注：已存在 .env 时视为重复安装（修复 / 补组件 / 改配置），默认沿用其中的口令、
#       安装模式、自动更新与站点发布配置；显式传入的参数仍然优先。这样不会把已在
#       运行的 MySQL / 面板口令悄悄换掉。如需更换口令请显式传 --nextpanel-pass/--mysql-pass。
#   ./install.sh --nextpanel-pass=XXX --mysql-pass=YYY
#   ./install.sh --php-versions=8.2,8.5       # 非交互安装额外 PHP 版本
#   ./install.sh --enable-bbr                 # 非交互启用 BBR 自动优化
#   ./install.sh --no-security                # 配合 --auto 关闭自动安全基线
#   ./install.sh --no-bbr                     # 配合 --auto 关闭自动 BBR
#   ./install.sh --security                   # 同时应用服务器安全基线（sysctl + fail2ban）
#   ./install.sh --security --security-firewall  # 并用已有 ufw/firewalld 放行面板端口
#   ./install.sh --force-recreate             # 先 down 再 up（干净重建，bind 数据卷不受影响）
#   ./install.sh --mode=cdn                   # CDN-only：只装面板 + CDN，不装网站环境
#   ./install.sh --mirror=alibaba             # 镜像站：auto/keep/official/alibaba/tencent/huawei/tuna/ustc/volces
#   ./install.sh --dns-set=alidns             # 修改并锁定 DNS：alidns/dnspod/cloudflare/google/114/mixed/custom
#   ./install.sh --dns-set=custom --dns-servers=1.1.1.1,9.9.9.9
#   ./install.sh --no-registry-mirror         # 不配置 Docker 镜像加速
#   ./install.sh --auto-update                # 开启每日自动更新（默认关闭）
#   ./install.sh --no-auto-update             # 确认关闭每日自动更新（默认行为，兼容旧参数）
#   ./install.sh --auto-update-time=05:30     # 自定义自动更新时间（默认 04:30）
#   ./install.sh --no-security-patch          # 关闭 PHP/MySQL/phpMyAdmin 官方安全补丁自动同步（默认开启）
#   ./install.sh --security-patch-time=04:45  # 自定义安全补丁同步时间（默认 04:45）
#   ./install.sh --backup-keep=5              # 升级前备份保留份数（0=不自动清理）
#   ./install.sh --allow-unsupported          # 允许在 UNSUPPORTED 系统上强制继续
#   注：一键命令（脚本会自动克隆本仓库后再安装）：
#         curl -fsSL https://cdn.jsdelivr.net/gh/siruibot/NextPanel@main/install.sh | sudo bash -s -- --auto
#       国内 raw 常被重置，可用实测可达的镜像：
#         curl -fsSL https://ghproxy.net/https://raw.githubusercontent.com/siruibot/NextPanel/main/install.sh | sudo bash -s -- --auto
#         curl -fsSL https://gh-proxy.com/https://raw.githubusercontent.com/siruibot/NextPanel/main/install.sh | sudo bash -s -- --auto
#       克隆阶段的镜像加速仍可显式指定：
#         NP_GIT_MIRRORS='https://ghfast.top/'   # 覆盖镜像前缀（空格分隔，置空=只用直连）
#         NP_REPO_URL='<镜像或内网 Git 地址>'     # 覆盖仓库地址
#         NP_CLONE_RETRIES=3                     # 每个源的重试次数（默认 2）
#       镜像候选链会写入 .env 的 NP_GIT_MIRRORS，供自动更新 / acme.sh 下载复用；
#       acme.sh 下载地址另可用 NP_ACME_URL 整体覆盖（自建镜像 / 内网）。
#
set -euo pipefail

# ───────────────────────── 自举：确保在仓库内 ─────────────────────────
# 官网一键脚本（bash <(curl -fsSL .../install.sh)）通常运行于任意目录且不在 git 仓库中，
# 这里自动克隆本仓库并进入后执行；若已克隆或本身就在仓库内，则跳过克隆、绝不重复克隆。
REPO_URL="https://github.com/siruibot/NextPanel.git"
REPO_DIR="NextPanel"
LEGACY_REPO_DIR="EasyPanel"

_in_our_repo() {
  # 仅凭 docker-compose.yml + install.sh 不足以证明是本仓库：在任意其它项目的
  # 目录里运行官网一键命令时会误判「已在仓库内」，随后执行那个项目的 install.sh。
  # 因此要求本仓库特有的文件组合（CDN 编排 + 统一控制面）同时存在。
  [[ -f docker-compose.yml && -f docker-compose.cdn.yml && -f install.sh && -f np.sh ]] && return 0
  git rev-parse --is-inside-work-tree >/dev/null 2>&1 || return 1
  local remote
  remote="$(git remote get-url origin 2>/dev/null || true)"
  if [[ "$remote" == *"siruibot/NextPanel"* || "$remote" == *"siruibot/EasyPanel"* || "$remote" == *"kanglesoft/EasyPanel"* ]]; then return 0; fi
  return 1
}

if ! _in_our_repo; then
  if [[ ! -d "$REPO_DIR/.git" && -d "$LEGACY_REPO_DIR/.git" ]]; then
    REPO_DIR="$LEGACY_REPO_DIR"
  fi
  # 「可用仓库」不能只看 .git：克隆被网络中断会留下有 .git 却没有工作树的半成品，
  # 只看 .git 会把残骸当成可用仓库，随后 exec 一个不存在的 install.sh 而失败。
  _repo_complete() { [[ -d "$1/.git" && -f "$1/install.sh" ]]; }
  if _repo_complete "$REPO_DIR"; then
    echo "[install] 检测到已克隆的仓库，直接进入 $REPO_DIR"
    cd "$REPO_DIR" || { echo "[error] 无法进入 $REPO_DIR" >&2; exit 1; }
  else
    _np_pkgs=""
    command -v git >/dev/null 2>&1  || _np_pkgs="git"
    command -v curl >/dev/null 2>&1 || _np_pkgs="${_np_pkgs:+$_np_pkgs }curl"
    # wget 是 kangle 软链目标（data/kangle/bin/wget → /usr/bin/wget），
    # centos:7 基础镜像不预装；若宿主也没有，面板 cron 调用会悬空。
    # 与 curl 同属「bin/ 软链悬空」缺陷，一起自动安装。
    command -v wget >/dev/null 2>&1 || _np_pkgs="${_np_pkgs:+$_np_pkgs }wget"
    if [[ -n "$_np_pkgs" ]]; then
      # 完全自动化：最小化系统常缺 git/curl/wget；root 下先自动安装，失败再给出明确指引。
      if [[ "$(id -u)" -eq 0 ]]; then
        echo "[install] 缺少 $_np_pkgs，尝试自动安装..."
        _np_installed=0
        if command -v apt-get >/dev/null 2>&1; then
          apt-get update -qq >/dev/null 2>&1 || true
          # shellcheck disable=SC2086
          apt-get install -y -qq $_np_pkgs >/dev/null 2>&1 && _np_installed=1 || true
        elif command -v dnf >/dev/null 2>&1; then
          # shellcheck disable=SC2086
          dnf install -y $_np_pkgs >/dev/null 2>&1 && _np_installed=1 || true
        elif command -v yum >/dev/null 2>&1; then
          # shellcheck disable=SC2086
          yum install -y $_np_pkgs >/dev/null 2>&1 && _np_installed=1 || true
        elif command -v zypper >/dev/null 2>&1; then
          # shellcheck disable=SC2086
          zypper -n install $_np_pkgs >/dev/null 2>&1 && _np_installed=1 || true
        elif command -v apk >/dev/null 2>&1; then
          # shellcheck disable=SC2086
          apk add --no-cache $_np_pkgs >/dev/null 2>&1 && _np_installed=1 || true
        fi
        if [[ "$_np_installed" -eq 1 ]]; then
          echo "[install] $_np_pkgs 安装成功"
        else
          echo "[warn] 自动安装 $_np_pkgs 失败（网络受限或无可用包管理器），将尝试继续..."
        fi
      fi
      command -v git >/dev/null 2>&1 \
        || { echo "[error] 未检测到 git，自动安装失败；请先安装 git 后重试。" >&2
             echo "        Debian/Ubuntu:  apt-get update && apt-get install -y git curl wget" >&2
             echo "        CentOS/RHEL:    yum install -y git curl wget" >&2
             echo "        Fedora:         dnf install -y git curl wget" >&2
             echo "        openSUSE:       zypper install -y git curl wget" >&2
             echo "        Alpine:         apk add --no-cache git curl wget" >&2
             exit 1; }
      command -v curl >/dev/null 2>&1 || echo "[install] 警告：curl 仍不可用，镜像探测能力将受限"
    fi

    # 目标目录已存在时分级处理，绝不动用户已有数据：
    #   空目录              -> 直接清掉（无内容可丢）
    #   有 .git 但无任何提交 -> 判定为上次中断的残留克隆，安全删除
    #   其它（含真实提交）  -> 不动，提示用户自行处理
    if [[ -e "$REPO_DIR" ]]; then
      if [[ -d "$REPO_DIR" && -z "$(ls -A "$REPO_DIR" 2>/dev/null)" ]]; then
        rmdir "$REPO_DIR" 2>/dev/null || true
      elif [[ -d "$REPO_DIR/.git" ]] && ! git -C "$REPO_DIR" rev-parse --verify HEAD >/dev/null 2>&1; then
        echo "[install] 清理上次中断的残留克隆：$REPO_DIR"
        rm -rf "$REPO_DIR"
      else
        echo "[error] 目录 $REPO_DIR 已存在且不是可用的本仓库，请移走后重试（如需删除：rm -rf \"$REPO_DIR\"）" >&2
        exit 1
      fi
    fi

    # ── 网络兜底 ────────────────────────────────────────────────────
    # GitHub 在国内常被重置（curl 56 / Connection reset by peer）。原实现单次
    # git clone 失败即退出，用户直接卡死。这里改为「直连 + 代理镜像」多源、
    # 每源多次重试，并对停滞传输快速判失败后再换下一个源。
    #   NP_REPO_URL      覆盖仓库地址（自建镜像 / 内网 Git）
    #   NP_GIT_MIRRORS   覆盖镜像前缀（空格分隔；置空则只用直连）
    #   NP_CLONE_RETRIES 每个源的重试次数（默认 2）
    _np_url="${NP_REPO_URL:-$REPO_URL}"
    _np_retries="${NP_CLONE_RETRIES:-2}"
    _np_mirrors="${NP_GIT_MIRRORS-https://ghfast.top/ https://ghproxy.net/ https://gh-proxy.com/}"
    # 传输停滞 30s 或速度低于 1KB/s 即判失败，避免在坏链路上长时间空等
    _np_git_opts=(-c http.lowSpeedLimit=1000 -c http.lowSpeedTime=30)
    # 用真实的 git 端点探测（而不是 GitHub 首页）：首页可达但 git 传输被重置很常见。
    _np_direct=1
    case "$_np_url" in
      https://github.com/*)
        if command -v curl >/dev/null 2>&1; then
          _np_code="$(curl -s -o /dev/null -m 5 -w '%{http_code}' \
            "${_np_url%/}/info/refs?service=git-upload-pack" 2>/dev/null || true)"
          [[ "$_np_code" =~ ^[1-4][0-9][0-9]$ ]] || _np_direct=0
        fi
        ;;
    esac
    # 用空格分隔字符串拼接候选源（URL 不含空格）；不用数组迭代可避开
    # bash 4.2 + set -u 下「展开空数组报 unbound variable」的坑。
    _np_candidates=""
    _np_total=0
    if [[ "$_np_direct" -eq 1 ]]; then
      _np_candidates="$_np_url"
      _np_total=1
    fi
    for _np_m in $_np_mirrors; do
      case "$_np_url" in
        https://github.com/*)
          _np_candidates="$_np_candidates ${_np_m%/}/$_np_url"
          _np_total=$((_np_total + 1))
          ;;
      esac
    done
    if [[ "$_np_direct" -ne 1 ]]; then
      _np_candidates="$_np_candidates $_np_url"
      _np_total=$((_np_total + 1))
    fi

    echo "[install] 未处于仓库内，开始克隆（失败会自动重试并尝试镜像加速）"
    _np_cloned=0
    _np_idx=0
    for _np_try in $_np_candidates; do
      _np_idx=$((_np_idx + 1))
      _np_n=1
      while [[ "$_np_n" -le "$_np_retries" ]]; do
        echo "        [$_np_idx/$_np_total] git clone $_np_try（第 $_np_n/$_np_retries 次）"
        if git "${_np_git_opts[@]}" clone "$_np_try" "$REPO_DIR"; then
          _np_cloned=1
          break 2
        fi
        if [[ -e "$REPO_DIR" ]]; then rm -rf "$REPO_DIR"; fi
        _np_n=$((_np_n + 1))
        sleep 2
      done
    done

    if [[ "$_np_cloned" -ne 1 ]]; then
      echo "[error] 克隆仓库失败：直连与所有镜像均不可用（国内访问 GitHub 常被重置）。" >&2
      echo "        排查 / 绕过方式：" >&2
      echo "          · 换镜像前缀重试：NP_GIT_MIRRORS='https://ghfast.top/' bash install.sh" >&2
      echo "          · 指定可达地址：  NP_REPO_URL='<你的镜像或内网 Git 地址>' bash install.sh" >&2
      echo "          · 或在能访问 GitHub 的机器上 git clone $REPO_URL，上传后进入目录执行 ./install.sh" >&2
      exit 1
    fi
    cd "$REPO_DIR" || { echo "[error] 无法进入 $REPO_DIR" >&2; exit 1; }
  fi
  exec bash "./install.sh" "$@"
fi
# ───────────────────────────────────────────────────────────────────

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$PROJECT_DIR"

# ───────────────────────── 日志工具 ─────────────────────────
# 注意：必须定义在 phpMyAdmin vendor 自检之前 —— 自检里用到了 warn / die，
#       若顺序颠倒，缺失组件时会以 "warn: command not found" 中断，掩盖真实原因。
log()  { echo -e "\033[1;36m[install]\033[0m $*" >&2; }
ok()   { echo -e "\033[1;32m[ ok ]\033[0m $*" >&2; }
warn() { echo -e "\033[1;33m[warn]\033[0m $*" >&2; }
info() { echo -e "       $*" >&2; }
die()  { echo -e "\033[1;31m[error]\033[0m $*" >&2; exit 1; }

# ───────────────────────── 共享函数库 ─────────────────────────
# 提供 daemon.json 安全合并、docker 重启单次化、安装模式识别等原语。
# 缺失时降级：mirror.sh / dns.sh 为可选能力，库不在则跳过相关步骤而非中断安装。
COMMON_SH="$PROJECT_DIR/lib/common.sh"
HAVE_COMMON=0
if [[ -f "$COMMON_SH" ]]; then
  # shellcheck source=lib/common.sh
  . "$COMMON_SH" && HAVE_COMMON=1
else
  warn "未找到 lib/common.sh，将跳过换源 / DNS / registry 加速（可选能力）"
fi
# lib/common.sh 缺失时提供最小 --help 实现
if ! declare -F help_header >/dev/null 2>&1; then
  help_header() { awk 'NR>2 { if ($0 ~ /^set -euo pipefail/) exit; sub(/^# ?/, ""); print }' "${1:-$0}"; }
fi

# ───────────────────────── 能力模块 ─────────────────────────
# 发行版识别、Docker 安装、Compose 编排、面板初始化、MySQL 口令与 acme.sh
# 全部下沉到 lib/，install.sh 只保留「流程编排」，便于其他入口脚本复用。
for _lib in github_mirror os compose panel mysql acme bbr security netcheck; do
  if [[ -f "$PROJECT_DIR/lib/${_lib}.sh" ]]; then
    # shellcheck source=/dev/null
    . "$PROJECT_DIR/lib/${_lib}.sh"
  else
    die "缺少 lib/${_lib}.sh，仓库不完整，请重新克隆后再试。"
  fi
done

# ───────────────────────── phpMyAdmin vendor 自检 ─────────────────────────
# 实现见 lib/panel.sh：修复历史上 .gitignore 误伤 vendor cache 目录导致的 500。
panel_vendor_check "$PROJECT_DIR"

# ───────────────────────── 参数解析 ─────────────────────────
AUTO=0
FORCE_RECREATE=0
ENABLE_BBR=0
BBR_ACTIVE=0           # 1 = 本次安装实际启用成功（能力不足/写入失败时为 0）
SECURITY_APPLY=0        # 1 = 同时应用服务器安全基线
SECURITY_FIREWALL=0     # 1 = 用已有 ufw/firewalld 放行面板端口
SECURITY_FAIL2BAN=1     # 0 = 安全基线中跳过 fail2ban
SECURITY_DONE=0         # 1 = 安全基线实际应用成功
SECURITY_DISABLED=0     # 1 = 显式 --no-security（即使 --auto 也不启用）
BBR_DISABLED=0          # 1 = 显式 --no-bbr（即使 --auto 也不启用）
KANGLE_PASS=""
MYSQL_PASS=""
EASYPANEL_PASS=""
PHP_VERSIONS=""   # 逗号分隔，如 8.2,8.5

# ── 系统适配 / 安全能力参数 ──
INSTALL_MODE=""      # full | cdn；留空 = 交互式询问（默认 full）
MIRROR_OPT="auto"    # 传给 mirror.sh：auto|keep|official|alibaba|tencent|huawei|tuna|ustc|volces
DNS_SET=""           # 留空 = **不修改 DNS**（默认行为，遵循"默认不修改"原则）
DNS_SERVERS=""       # --dns-set=custom 时的自定义 DNS，逗号分隔
NO_REGISTRY=0        # 1 = 不配置 Docker registry 镜像加速
ALLOW_UNSUPPORTED=0  # 1 = 允许在 UNSUPPORTED 系统上强制继续
AUTO_UPDATE_ON=0     # 1 = 安装每日自动更新任务（默认关闭，需 --auto-update 显式开启）
AUTO_UPDATE_TIME="04:30"
AUTO_UPDATE_DONE=0   # 1 = 本次已成功安装调度（摘要据此如实反映，避免虚报已启用）
# 官方安全补丁自动同步：PHP/MySQL/phpMyAdmin 默认开启（独立于仓库自动更新）
SECURITY_PATCH_SYNC_ON=1
SECURITY_PATCH_SYNC_TIME="04:45"
SECURITY_PATCH_SYNC_DONE=0
PHP_SECURITY_SYNC_VAL=1
MYSQL_SECURITY_SYNC_VAL=1
PHPMYADMIN_SECURITY_SYNC_VAL=1
BACKUP_KEEP=5        # 升级前备份保留份数（0=不自动清理）
API_REQUIRE_HTTPS=0  # 机器对机器 API 是否强制 HTTPS（1 强制 / 0 兼容内网 HTTP）
SITE_SYNC_TARGET=""  # 官网发布目标目录；留空 = 不自动发布
SITE_SYNC_SOURCE="official-web"  # 仓库内存放官网静态页的目录
SITE_SYNC_KEEP=3     # 站点发布备份保留份数

# 记录「命令行是否显式指定」，供重复安装时决定是否沿用 .env 中的既有配置。
INSTALL_MODE_SET=0
KANGLE_PASS_SET=0
MYSQL_PASS_SET=0
AUTO_UPDATE_SET=0
AUTO_UPDATE_TIME_SET=0
SECURITY_PATCH_SYNC_SET=0
SECURITY_PATCH_SYNC_TIME_SET=0
BACKUP_KEEP_SET=0
SITE_SYNC_TARGET_SET=0
SITE_SYNC_SOURCE_SET=0
SITE_SYNC_KEEP_SET=0

while [[ $# -gt 0 ]]; do
  case "$1" in
    --auto) AUTO=1 ;;
    --enable-bbr) ENABLE_BBR=1 ;;
    --security) SECURITY_APPLY=1 ;;
    --security-firewall) SECURITY_APPLY=1; SECURITY_FIREWALL=1 ;;
    --no-security) SECURITY_APPLY=0; SECURITY_DISABLED=1 ;;
    --no-bbr) ENABLE_BBR=0; BBR_DISABLED=1 ;;
    --no-fail2ban) SECURITY_FAIL2BAN=0 ;;
    --force-recreate) FORCE_RECREATE=1 ;;
    --nextpanel-pass=*|--kangle-pass=*) KANGLE_PASS="${1#*=}"; KANGLE_PASS_SET=1 ;;
    --mysql-pass=*)  MYSQL_PASS="${1#*=}"; MYSQL_PASS_SET=1 ;;
    --panel-pass=*|--easypanel-pass=*) EASYPANEL_PASS="${1#*=}" ;;
    --php-versions=*) PHP_VERSIONS="${1#*=}" ;;
    --mode=*) INSTALL_MODE="${1#*=}"; INSTALL_MODE_SET=1 ;;
    --mirror=*) MIRROR_OPT="${1#*=}" ;;
    --dns-set=*) DNS_SET="${1#*=}" ;;
    --dns-servers=*) DNS_SERVERS="${1#*=}" ;;
    --no-registry-mirror) NO_REGISTRY=1 ;;
    --auto-update) AUTO_UPDATE_ON=1; AUTO_UPDATE_SET=1 ;;
    --no-auto-update) AUTO_UPDATE_ON=0; AUTO_UPDATE_SET=1 ;;
    --auto-update-time=*) AUTO_UPDATE_TIME="${1#*=}"; AUTO_UPDATE_TIME_SET=1 ;;
    --security-patch) SECURITY_PATCH_SYNC_ON=1; SECURITY_PATCH_SYNC_SET=1 ;;
    --no-security-patch) SECURITY_PATCH_SYNC_ON=0; SECURITY_PATCH_SYNC_SET=1 ;;
    --security-patch-time=*) SECURITY_PATCH_SYNC_TIME="${1#*=}"; SECURITY_PATCH_SYNC_TIME_SET=1 ;;
    --backup-keep=*) BACKUP_KEEP="${1#*=}"; BACKUP_KEEP_SET=1 ;;
    --site-sync-target=*) SITE_SYNC_TARGET="${1#*=}"; SITE_SYNC_TARGET_SET=1 ;;
    --site-sync-source=*) SITE_SYNC_SOURCE="${1#*=}"; SITE_SYNC_SOURCE_SET=1 ;;
    --site-sync-keep=*) SITE_SYNC_KEEP="${1#*=}"; SITE_SYNC_KEEP_SET=1 ;;
    --no-site-sync) SITE_SYNC_TARGET=""; SITE_SYNC_TARGET_SET=1 ;;
    --allow-unsupported) ALLOW_UNSUPPORTED=1 ;;
    -h|--help)
      help_header "$0"
      exit 0 ;;
    *) die "未知参数: $1（可用 --help 查看全部参数）" ;;
  esac
  shift
done

# ───────────────────────── 全自动安装：自动加固 ─────────────────────────
# --auto 的语义是「无人值守装完即可用」：除随机口令外，自动启用 BBR 与安全基线。
# BBR 会先经过 bbr_detect 能力门控（容器 / 只读 sysctl 自动跳过），安全基线只做
# sysctl + fail2ban，不自动开防火墙，避免在未知网络环境下锁死 SSH / 面板端口。
# 需要保留手工控制时用 --no-bbr / --no-security 显式关闭。
if [[ "$AUTO" -eq 1 ]]; then
  [[ "$BBR_DISABLED" -eq 1 ]] || ENABLE_BBR=1
  [[ "$SECURITY_DISABLED" -eq 1 ]] || SECURITY_APPLY=1
fi

# ───────────────────────── 重复安装：沿用既有配置 ─────────────────────────
# install.sh 允许重复执行（修复 / 改配置 / 补组件）。但历史实现每次都会重新
# 随机生成口令并覆盖 .env：已有 MySQL 数据目录里仍是旧口令，面板配置也还是旧口令，
# 会造成 phpMyAdmin / 面板连库失败，用户的已知密码也被悄悄替换。
# 因此在生成新口令之前，优先沿用 .env 中的值；命令行显式参数始终优先。
if [[ -f "$PROJECT_DIR/.env" ]] && declare -F dotenv_get >/dev/null 2>&1; then
  ENV_EXISTING="$PROJECT_DIR/.env"
  log "检测到已有 .env：沿用现有口令与自动更新 / 站点发布配置（显式参数优先）"

  # 只沿用看起来是真部署的强口令：历史上 `make lint` 的 compose-config 会把
  # .env.example 复制成 .env（kangle/kangle 占位），若直接沿用会把面板装成弱口令。
  _reuse_pass_ok() {
    local p="$1"
    [[ ${#p} -ge 8 ]] || return 1
    case "$p" in
      kangle|change-me|changeme|password|123456|admin) return 1 ;;
    esac
    return 0
  }
  if [[ "$KANGLE_PASS_SET" -eq 0 ]]; then
    _reuse_p="$(dotenv_get KANGLE_ADMIN_PASSWORD "$ENV_EXISTING" 2>/dev/null || true)"
    if [[ -n "$_reuse_p" ]] && _reuse_pass_ok "$_reuse_p"; then
      KANGLE_PASS="$_reuse_p"
    elif [[ -n "$_reuse_p" ]]; then
      warn "已有 .env 中的面板口令过弱（示例占位或不足 8 位），将重新生成"
    fi
  fi
  if [[ "$MYSQL_PASS_SET" -eq 0 ]]; then
    _reuse_p="$(dotenv_get MYSQL_ROOT_PASSWORD "$ENV_EXISTING" 2>/dev/null || true)"
    if [[ -n "$_reuse_p" ]] && _reuse_pass_ok "$_reuse_p"; then
      MYSQL_PASS="$_reuse_p"
    elif [[ -n "$_reuse_p" ]]; then
      # 重新安装时若 MySQL 数据目录已初始化，库内 root 口令是既成事实。
      # 这里若因「口令过弱」随机换新写进 .env，新口令与库内不一致，
      # 面板 / phpMyAdmin 会直接连库失败，且没有任何自动修复路径。
      # 因此已有数据时保持原口令并明确告警，交由用户显式改密。
      if [[ -d "$PROJECT_DIR/data/mysql/mysql" ]]; then
        MYSQL_PASS="$_reuse_p"
        warn "已有 MySQL 数据目录，沿用现有弱口令以免锁库；建议尽快修改数据库口令"
      else
        warn "已有 .env 中的 MySQL 口令过弱（示例占位或不足 8 位），将重新生成"
      fi
    fi
  fi

  if [[ "$INSTALL_MODE_SET" -eq 0 ]]; then
    _reuse_v="$(dotenv_get KANGLE_MODE "$ENV_EXISTING" 2>/dev/null || true)"
    [[ -n "$_reuse_v" ]] && INSTALL_MODE="$_reuse_v"
  fi
  if [[ "$AUTO_UPDATE_SET" -eq 0 ]]; then
    _reuse_v="$(dotenv_get AUTO_UPDATE "$ENV_EXISTING" 2>/dev/null || true)"
    # 显式开启/关闭都要沿用：默认改为关闭后，若只识别 "0"，重跑安装会把
    # 用户之前显式开启的自动更新悄悄关掉。
    if declare -F env_truthy >/dev/null 2>&1 && env_truthy "$_reuse_v"; then
      AUTO_UPDATE_ON=1
    elif [[ "$_reuse_v" == "0" ]]; then
      AUTO_UPDATE_ON=0
    fi
  fi
  if [[ "$AUTO_UPDATE_TIME_SET" -eq 0 ]]; then
    _reuse_v="$(dotenv_get AUTO_UPDATE_TIME "$ENV_EXISTING" 2>/dev/null || true)"
    [[ -n "$_reuse_v" ]] && AUTO_UPDATE_TIME="$_reuse_v"
  fi
  if [[ "$SECURITY_PATCH_SYNC_SET" -eq 0 ]]; then
    _reuse_v="$(dotenv_get SECURITY_PATCH_SYNC "$ENV_EXISTING" 2>/dev/null || true)"
    if [[ -n "$_reuse_v" ]]; then
      if declare -F env_truthy >/dev/null 2>&1 && env_truthy "$_reuse_v"; then
        SECURITY_PATCH_SYNC_ON=1
      else
        case "$_reuse_v" in
          0|[Ff][Aa][Ll][Ss][Ee]|[Nn][Oo]|[Oo][Ff][Ff]) SECURITY_PATCH_SYNC_ON=0 ;;
        esac
      fi
    fi
  fi
  if [[ "$SECURITY_PATCH_SYNC_TIME_SET" -eq 0 ]]; then
    _reuse_v="$(dotenv_get SECURITY_PATCH_SYNC_TIME "$ENV_EXISTING" 2>/dev/null || true)"
    [[ -n "$_reuse_v" ]] && SECURITY_PATCH_SYNC_TIME="$_reuse_v"
  fi
  for _sp_pair in "PHP_SECURITY_SYNC:PHP_SECURITY_SYNC_VAL" "MYSQL_SECURITY_SYNC:MYSQL_SECURITY_SYNC_VAL" "PHPMYADMIN_SECURITY_SYNC:PHPMYADMIN_SECURITY_SYNC_VAL"; do
    _sp_key="${_sp_pair%%:*}"
    _sp_var="${_sp_pair##*:}"
    _reuse_v="$(dotenv_get "$_sp_key" "$ENV_EXISTING" 2>/dev/null || true)"
    if [[ "$_reuse_v" == "0" || "$_reuse_v" == "1" ]]; then
      printf -v "$_sp_var" '%s' "$_reuse_v"
    fi
  done
  unset _sp_pair _sp_key _sp_var
  if [[ "$BACKUP_KEEP_SET" -eq 0 ]]; then
    _reuse_v="$(dotenv_get BACKUP_KEEP "$ENV_EXISTING" 2>/dev/null || true)"
    [[ "$_reuse_v" =~ ^[0-9]+$ ]] && BACKUP_KEEP="$_reuse_v"
  fi
  _reuse_v="$(dotenv_get EP_API_REQUIRE_HTTPS "$ENV_EXISTING" 2>/dev/null || true)"
  if [[ "$_reuse_v" == "0" || "$_reuse_v" == "1" ]]; then
    API_REQUIRE_HTTPS="$_reuse_v"
  fi
  if [[ "$SITE_SYNC_TARGET_SET" -eq 0 ]]; then
    _reuse_v="$(dotenv_get SITE_SYNC_TARGET "$ENV_EXISTING" 2>/dev/null || true)"
    [[ -n "$_reuse_v" ]] && SITE_SYNC_TARGET="$_reuse_v"
  fi
  if [[ "$SITE_SYNC_SOURCE_SET" -eq 0 ]]; then
    _reuse_v="$(dotenv_get SITE_SYNC_SOURCE "$ENV_EXISTING" 2>/dev/null || true)"
    [[ -n "$_reuse_v" ]] && SITE_SYNC_SOURCE="$_reuse_v"
  fi
  if [[ "$SITE_SYNC_KEEP_SET" -eq 0 ]]; then
    _reuse_v="$(dotenv_get SITE_SYNC_KEEP "$ENV_EXISTING" 2>/dev/null || true)"
    [[ "$_reuse_v" =~ ^[0-9]+$ ]] && SITE_SYNC_KEEP="$_reuse_v"
  fi
  unset _reuse_v _reuse_p
fi

# 与 lib/common.sh / Makefile 口径一致：模式大小写不敏感。复用旧 .env 时若写成
# KANGLE_MODE=CDN，不应在这里误报「模式非法」，否则无法完成一键安装 / 升级收敛。
INSTALL_MODE="$(printf '%s' "$INSTALL_MODE" | tr '[:upper:]' '[:lower:]')"

# --mode 取值校验（越早失败越好，避免装到一半才发现模式非法）
case "$INSTALL_MODE" in
  ""|full|cdn) ;;
    *) die "--mode 只支持 full（全量：面板 + 网站环境）或 cdn（仅 CDN，不装网站环境），当前值: $INSTALL_MODE" ;;
esac

if [[ "$AUTO_UPDATE_ON" -eq 1 ]]; then
  # 接受 4:30 与 04:30 两种写法，统一规范化为 HH:MM 后再写入 .env / 安装调度，
  # 否则下游按两位小时校验会失败，表现为「一键安装成功但自动更新任务装不上」。
  if [[ "$AUTO_UPDATE_TIME" =~ ^([01]?[0-9]|2[0-3]):[0-5][0-9]$ ]]; then
    printf -v _au_hh '%02d' "$((10#${AUTO_UPDATE_TIME%%:*}))"
    printf -v _au_mm '%02d' "$((10#${AUTO_UPDATE_TIME##*:}))"
    AUTO_UPDATE_TIME="${_au_hh}:${_au_mm}"
  else
    die "--auto-update-time 格式非法: $AUTO_UPDATE_TIME（应为 HH:MM，如 04:30）"
  fi
fi
if [[ "$SECURITY_PATCH_SYNC_ON" -eq 1 ]]; then
  if [[ "$SECURITY_PATCH_SYNC_TIME" =~ ^([01]?[0-9]|2[0-3]):[0-5][0-9]$ ]]; then
    printf -v _sp_hh '%02d' "$((10#${SECURITY_PATCH_SYNC_TIME%%:*}))"
    printf -v _sp_mm '%02d' "$((10#${SECURITY_PATCH_SYNC_TIME##*:}))"
    SECURITY_PATCH_SYNC_TIME="${_sp_hh}:${_sp_mm}"
  else
    die "--security-patch-time 格式非法: $SECURITY_PATCH_SYNC_TIME（应为 HH:MM，如 04:45）"
  fi
fi

[[ "$BACKUP_KEEP" =~ ^[0-9]+$ ]] || die "--backup-keep 必须是非负整数：$BACKUP_KEEP"

# --dns-servers 只在 custom 预设下有语义；否则用户显式传了服务器却会被静默忽略，
# 装完发现 DNS 没变，属于最难受的一类「参数被吞」。
if [[ -n "$DNS_SERVERS" && "$DNS_SET" != "custom" ]]; then
  die "--dns-servers 仅在 --dns-set=custom 时可用（当前 --dns-set='${DNS_SET}'）"
fi

if [[ -n "$SITE_SYNC_TARGET" ]]; then
  [[ "$SITE_SYNC_TARGET" == /* ]] || die "--site-sync-target 必须是绝对路径：$SITE_SYNC_TARGET"
  [[ -d "$SITE_SYNC_TARGET" ]] || die "--site-sync-target 目录不存在：$SITE_SYNC_TARGET"
  # 与 site-sync.sh 的解析口径一致：相对路径按项目根解析，绝对路径原样使用，
  # 否则传 --site-sync-source=/abs/path 时会被误判为缺少 index.html。
  _site_src="$PROJECT_DIR/$SITE_SYNC_SOURCE"
  [[ "$SITE_SYNC_SOURCE" == /* ]] && _site_src="$SITE_SYNC_SOURCE"
  [[ -f "$_site_src/index.html" ]] || die "--site-sync-source 缺少 index.html：$_site_src"
  [[ "$SITE_SYNC_KEEP" =~ ^[0-9]+$ ]] || die "--site-sync-keep 必须是非负整数：$SITE_SYNC_KEEP"
fi

# .env 采用双引号值，以下字符会破坏解析或引发命令替换，提前明确拒绝
validate_password() {
  local name="$1" v="$2"
  [[ -n "$v" ]] || return 0
  if [[ "$v" =~ [\"\$\`\\] ]]; then
    die "$name 含非法字符（双引号 / 美元符号 / 反斜杠 / 反引号），会破坏 .env 解析。"
  fi
  if [[ "$v" == *$'\n'* || "$v" == *$'\r'* ]]; then
    die "$name 不能包含换行符。"
  fi
}
validate_password "NextPanel 管理员密码" "$KANGLE_PASS"
validate_password "MySQL root 密码" "$MYSQL_PASS"

# 非交互判定：用于决定子脚本是否自动确认（避免无 TTY 时卡在 read 上）
NONINTERACTIVE=0
if [[ "$AUTO" -eq 1 || ! -t 0 ]]; then
  NONINTERACTIVE=1
fi

# ───────────────────────── 权限检查 ─────────────────────────
if [[ "$EUID" -ne 0 ]]; then
  die "请使用 root 用户运行此脚本（需要安装 Docker 与系统服务）。"
fi

# ───────────────────────── 发行版检测 ─────────────────────────
# 设置 OS_ID / OS_NAME / OS_VERSION / OS_MAJOR（实现见 lib/os.sh）
os_load

# 包管理器 / 版本门禁函数见 lib/os.sh（detect_pkg_manager / check_version_gate）

if [[ -z "$OS_ID" ]]; then
  die "无法识别操作系统，请手动安装 Docker 后重试。"
fi

log "检测到系统: $OS_NAME $OS_VERSION"

# ── 检测包管理器 / 家族 ──
SKIP_DOCKER_INSTALL=0
detect_pkg_manager

if [[ "$FAMILY" == "unknown" ]]; then
  # 未知发行版兜底：若已装且可用的 Docker 则直接进入安装，否则给出文档链接并优雅退出
  if docker_ready; then
    warn "当前发行版不在支持清单，但检测到 Docker 已安装，将直接进入安装"
    SKIP_DOCKER_INSTALL=1
  else
    echo -e "\033[1;31m[error]\033[0m 未识别的发行版，请参考 https://docs.docker.com/engine/install/ 手动安装 Docker Engine 与 Compose 插件后重跑本脚本。"
    exit 1
  fi
else
  # 已知家族：执行版本门禁检查（EOL 仅告警，不阻断安装）
  check_version_gate
  if [[ "$DEPRECATED" -eq 1 ]]; then
    echo -e "\033[1;33m[DEPRECATED]\033[0m 当前系统 $OS_NAME $OS_VERSION 已 EOL，存在安全风险，建议升级到受支持版本"
  fi
  if [[ "$UNTESTED" -eq 1 ]]; then
    warn "当前版本超出本项目测试矩阵，如遇问题请反馈"
  fi
  if [[ "$UNSUPPORTED" -eq 1 ]]; then
    # 明确终止，不要卡在半路让用户猜（见 docs/compatibility.md）
    echo -e "\033[1;31m[UNSUPPORTED]\033[0m $UNSUPPORTED_REASON"
    if [[ "$ALLOW_UNSUPPORTED" -eq 1 ]]; then
      warn "--allow-unsupported 已指定，强制继续（Docker 安装大概率失败，风险自负）"
    elif docker_ready; then
      warn "检测到本机已有可用的 Docker + Compose，跳过 Docker 安装并继续"
      SKIP_DOCKER_INSTALL=1
    else
      die "无法继续安装。可选方案：\n    1) 升级到受支持的发行版（推荐）；\n    2) 手动安装 Docker Engine + Compose 插件后重跑本脚本；\n    3) 确需继续，追加 --allow-unsupported（不保证成功）。"
    fi
  fi
fi

# 宿主预检：架构 / 容器内环境 / 内核 / 内存 / 磁盘 / init / 端口（仅告警，不阻断）
os_preflight

# ───────────────────────── Docker 安装 ─────────────────────────
# 安装实现见 lib/os.sh（install_docker_debian / install_docker_rhel / ensure_docker）

# ───────────────────────── 换源 / DNS / registry 加速 ─────────────────────────
# 顺序要点：
#   1) 换源必须在 ensure_docker **之前** —— Docker 的安装依赖可用的 apt/yum 源；
#   2) DNS 与 registry 加速只写 daemon.json 并"打标记"，不各自重启；
#   3) 统一在 ensure_docker **之后**重启一次（单次重启原则，避免反复中断容器）。
DOCKER_REPO=""
DOCKER_RELEASEVER=""
MIRROR_BASE=""
# 显式指定 --dns-set 时记录真实结果：换源可以「尽力而为」，但用户明确要求
# 设置的 DNS 若失败，必须在安装摘要里如实反映，不能只留一条容易被刷掉的 warn。
DNS_STEP_DONE=0

run_mirror_step() {
  if [[ "$HAVE_COMMON" -ne 1 ]]; then
    warn "跳过换源（缺少 lib/common.sh）"
    return 0
  fi
  if [[ ! -x "$PROJECT_DIR/mirror.sh" ]]; then
    warn "未找到可执行的 mirror.sh，跳过换源"
    return 0
  fi
  local args=(--mirror="$MIRROR_OPT" --no-restart)
  [[ "$NONINTERACTIVE" -eq 1 ]] && args+=(--yes)
  [[ "$NO_REGISTRY" -eq 1 ]] && args+=(--no-registry-mirror)
  log "检测系统源状态并按需换源（mirror: $MIRROR_OPT）..."
  # 换源是"尽力而为"：非 EOL 系统本就无需换源，失败不应阻断安装。
  "$PROJECT_DIR/mirror.sh" "${args[@]}" || warn "mirror.sh 未完全成功，已忽略并继续安装"
  if [[ -f "${STATE_DIR:-/var/lib/nextpanel}/mirror.env" ]]; then
    # shellcheck source=/dev/null
    . "${STATE_DIR:-/var/lib/nextpanel}/mirror.env"
  fi
}

run_dns_step() {
  if [[ -z "$DNS_SET" ]]; then
    log "未指定 --dns-set：保持系统 DNS 不变（默认行为）"
    return 0
  fi
  if [[ "$HAVE_COMMON" -ne 1 ]]; then
    warn "缺少 lib/common.sh，跳过 DNS 设置"
    return 0
  fi
  if [[ ! -x "$PROJECT_DIR/dns.sh" ]]; then
    warn "未找到可执行的 dns.sh，跳过 DNS 设置"
    return 0
  fi
  local args=(--set="$DNS_SET" --no-restart)
  [[ -n "$DNS_SERVERS" ]] && args+=(--servers="$DNS_SERVERS")
  # 非交互，或 stdin 不是终端（curl | bash、CI、</dev/null）：dns.sh 的内网 DNS
  # 二次确认会读不到输入而按默认「否」取消，表现为静默跳过 DNS 设置却报安装成功。
  [[ "$NONINTERACTIVE" -eq 1 || ! -t 0 ]] && args+=(--yes)
  log "设置并锁定 DNS（预设: $DNS_SET）..."
  if "$PROJECT_DIR/dns.sh" "${args[@]}"; then
    DNS_STEP_DONE=1
  else
    warn "dns.sh 未完全成功，DNS 可能未按 --dns-set=$DNS_SET 生效；可手动重跑 ./dns.sh --set=$DNS_SET"
  fi
}

run_mirror_step
run_dns_step

ensure_docker

# 统一消费一次 docker 重启标记：让 DNS / registry-mirrors 真正生效。
# 放在 ensure_docker 之后，确保 docker 已存在、可重启。
if [[ "$HAVE_COMMON" -eq 1 ]]; then
  consume_restart_docker || true
fi

# Compose 命令检测（plugin 优先，v1 回退）——实现见 lib/compose.sh
compose_require

# ───────────────────────── BBR 启用 ─────────────────────────
# BBR 实现见 lib/os.sh（kernel_supports_bbr / enable_bbr）

# ───────────────────────── 密码收集 ─────────────────────────
# 说明：NextPanel 后台管理员与引擎核心管理员是同一凭证（登录时经引擎核心 WHM 校验），
#       因此两者必须一致；若分别指定且不一致，以 kangle 为准并提示。

# ───────────────────────── BBR 自动检测（选项层前置）─────────────────────────
# 自动检查内核版本 / 虚拟化 / sysctl 写权限 / tcp_bbr 模块：
# 任一不满足则隐藏交互提问、关闭 BBR，并明确打印原因（--auto 保持静默）。
bbr_detect
if [[ "$BBR_SUPPORTED" -ne 1 ]]; then
  if [[ "$ENABLE_BBR" -eq 1 ]]; then
    warn "BBR 不可用：${BBR_REASON}；--enable-bbr 已自动跳过"
  elif [[ "$AUTO" -ne 1 ]]; then
    warn "BBR 不可用：${BBR_REASON}；跳过 BBR 优化"
  fi
  ENABLE_BBR=0
fi

if [[ "$NONINTERACTIVE" -eq 1 ]]; then
  # 无 TTY（CI / curl | bash）或 --auto：绝不 read，未显式指定的口令随机生成。
  # 显式传入的 --nextpanel-pass / --mysql-pass 优先保留，不被随机值覆盖。
  [[ -n "$KANGLE_PASS" ]] || KANGLE_PASS="$(genpass)"
  [[ -n "$MYSQL_PASS" ]] || MYSQL_PASS="$(genpass)"
  # 非交互也必须提示：显式传了 --panel-pass 却与引擎核心不同时，
  # 直接覆盖会让用户以为该口令已生效，实际登录仍是 kangle 密码。
  if [[ -n "$EASYPANEL_PASS" && "$EASYPANEL_PASS" != "$KANGLE_PASS" ]]; then
    warn "NextPanel 后台与引擎核心共用同一管理员凭证，--panel-pass 已按引擎核心密码统一。"
  fi
  EASYPANEL_PASS="$KANGLE_PASS"
  if [[ "$AUTO" -eq 1 ]]; then
    log "自动模式：未指定的密码已随机生成"
  else
    log "非交互环境：未指定的密码已随机生成"
  fi
else
  if [[ -z "$KANGLE_PASS" ]]; then
    read -r -p "引擎核心 / NextPanel 管理员密码 [留空随机生成]: " KANGLE_PASS || true
    KANGLE_PASS="${KANGLE_PASS:-$(genpass)}"
  fi
  if [[ -z "$EASYPANEL_PASS" ]]; then
    read -r -p "NextPanel 管理员密码 [留空等同引擎核心]: " EASYPANEL_PASS || true
    EASYPANEL_PASS="${EASYPANEL_PASS:-$KANGLE_PASS}"
  fi
  if [[ "$EASYPANEL_PASS" != "$KANGLE_PASS" ]]; then
    warn "NextPanel 后台与引擎核心共用同一管理员凭证，已统一使用引擎核心密码。"
    EASYPANEL_PASS="$KANGLE_PASS"
  fi
  if [[ -z "$MYSQL_PASS" ]]; then
    read -r -p "MySQL root 密码 [留空随机生成]: " MYSQL_PASS || true
    MYSQL_PASS="${MYSQL_PASS:-$(genpass)}"
  fi

  # ── 额外 PHP 版本选择 ──
  if [[ -z "$PHP_VERSIONS" ]]; then
    echo
    log "PHP 版本选择"
    echo "  - PHP 7.4 将默认安装在主容器（nextpanel）中。"
    echo "  - 其他版本（如 8.2 / 8.5）会以独立 FPM 容器运行，与 add_php.sh 效果相同。"
    echo "  - 版本号可参考 https://www.php.net/supported-versions 或 https://www.php.net/releases"
    read -r -p "请输入需要额外安装的 PHP 版本（多个用逗号分隔，如 8.2,8.5；留空则不安装）: " PHP_VERSIONS || true
  fi

  # ── BBR 选择（能力不足时已由上方门控隐藏选项）──
  if [[ "$BBR_SUPPORTED" -eq 1 && "$ENABLE_BBR" -ne 1 ]]; then
    echo
    read -r -p "是否启用 BBR 自动优化（自动适配队列与缓冲区）？[y/N]: " bbr_ans || true
    [[ "${bbr_ans:-}" =~ ^[Yy]$ ]] && ENABLE_BBR=1
  fi
fi

# 口令在生成后再校验一次（随机值天然合法，显式传入的值可能含破坏性字符）
validate_password "NextPanel 管理员密码" "$KANGLE_PASS"
validate_password "MySQL root 密码" "$MYSQL_PASS"

# 解析并校验额外 PHP 版本
EXTRA_PHP=()
if [[ -n "$PHP_VERSIONS" ]]; then
  IFS=',' read -ra raw_versions <<< "$PHP_VERSIONS"
  for v in "${raw_versions[@]}"; do
    v="$(echo "$v" | tr -d '[:space:]')"
    [[ -z "$v" ]] && continue
    # 与 add_php.sh 的两位标识约束保持一致：8.10 / 10.0 会生成 tpl_php810
    # 却无法被 override 收录，必须在安装期就忽略，而不是装到一半才失败。
    if [[ ! "$v" =~ ^[0-9]\.[0-9]$ ]]; then
      warn "忽略非法版本号: $v（仅支持 X.Y 两位标识，如 8.2）"
      continue
    fi
    if [[ "$v" == "7.4" ]]; then
      warn "PHP 7.4 已内置在主容器，无需额外指定，已跳过。"
      continue
    fi
    EXTRA_PHP+=("$v")
  done
fi

# ───────────────────────── 安装模式解析 ─────────────────────────
#   full：全量 —— 面板 + 网站环境（MySQL / 站点 PHP / phpMyAdmin）
#   cdn ：仅 CDN —— 保留面板与 CDN 全部能力，不装 MySQL / php-fpm / phpMyAdmin
#         可行性：NextPanel 自身数据层是 sqlite，不装 MySQL 不影响面板与 CDN 功能。
resolve_mode() {
  local m="$INSTALL_MODE"
  if [[ -z "$m" ]]; then
    if [[ "$NONINTERACTIVE" -eq 1 ]]; then
      m="full"
    else
      echo
      log "安装模式"
      echo "  - full：全量（面板 + 网站环境：MySQL / 站点 PHP / phpMyAdmin）"
      echo "  - cdn ：仅 CDN（保留面板与 CDN 功能，不装网站环境；适合纯 CDN 用户）"
      echo "    说明：面板自身数据层是 sqlite，不装 MySQL 不影响面板与 CDN。"
      read -r -p "请选择安装模式 [full]: " m || true
      m="${m:-full}"
    fi
  fi
  case "$m" in
    full|cdn) ;;
    *)
      # 显式 --mode=xxx 拼错时必须报错：静默回落 full 会拉起 MySQL 与站点环境，
      # 与用户想要的 CDN-only 完全相反，且覆盖 .install_mode 影响后续升级选型。
      # 仅交互输入允许回落（用户当场看到了提示）。
      if [[ "${INSTALL_MODE_SET:-0}" -eq 1 ]]; then
        die "未知安装模式 '$m'（仅支持 full / cdn）"
      fi
      warn "未知模式 '$m'，回落为 full"; m="full" ;;
  esac
  # cdn 模式与额外 PHP 互斥：额外 php 属于"网站环境"，不应安装
  if [[ "$m" == "cdn" && ${#EXTRA_PHP[@]} -gt 0 ]]; then
    warn "CDN-only 模式不需要网站环境，已忽略额外 PHP 版本: $(IFS=,; echo "${EXTRA_PHP[*]}")"
    EXTRA_PHP=()
  fi
  INSTALL_MODE="$m"
  # 持久化模式标记（供 upgrade.sh / uninstall.sh / add_php.sh 识别，决定用哪个编排文件）
  # 标记一旦写入就会被后续脚本读取；若本次安装随后失败，标记会与实际运行的编排不一致
  # （例如 full 装到一半失败，标记已是 cdn），升级时可能因此停掉 MySQL。故记录原值并
  # 在非成功退出时恢复。
  if [[ "$HAVE_COMMON" -eq 1 ]]; then
    MODE_MARKER_WRITTEN=0
    MODE_MARKER_PREV=""
    # 记录「本次改写 .env 之前」的有效模式：老部署可能没有 .install_mode，
    # 模式只写在 .env 的 KANGLE_MODE 里。若安装随后失败而 .env 已被覆盖为
    # 新模式，仅删除 .install_mode 会让 mode_detect 回落到新值，升级时可能
    # 加载另一套编排（如 full 变 cdn）而停掉 MySQL —— 数据可用性事故。
    MODE_MARKER_PREV_EFFECTIVE="$(mode_detect 2>/dev/null || echo full)"
    ENV_REWRITTEN=0
    [[ -f "$PROJECT_DIR/.install_mode" ]] \
      && MODE_MARKER_PREV="$(tr -d '[:space:]' < "$PROJECT_DIR/.install_mode" 2>/dev/null || true)"
    if mode_write "$m" 2>/dev/null; then
      MODE_MARKER_WRITTEN=1
      restore_mode_marker() {
        [[ "${INSTALL_OK:-0}" -eq 1 ]] && return 0
        [[ "${MODE_MARKER_WRITTEN:-0}" -eq 1 ]] || return 0
        if [[ -n "${MODE_MARKER_PREV:-}" ]]; then
          printf '%s\n' "$MODE_MARKER_PREV" | atomic_write "$PROJECT_DIR/.install_mode" 0644 2>/dev/null || true
        elif [[ "${ENV_REWRITTEN:-0}" -eq 1 ]]; then
          # 原本无标记文件但 .env 已被本次安装覆盖：写回旧有效模式，
          # 让后续 upgrade/uninstall 仍按实际部署的编排行事。
          printf '%s\n' "${MODE_MARKER_PREV_EFFECTIVE:-full}" | atomic_write "$PROJECT_DIR/.install_mode" 0644 2>/dev/null || true
        else
          rm -f "$PROJECT_DIR/.install_mode" 2>/dev/null || true
        fi
      }
      trap restore_mode_marker EXIT
    else
      warn "无法写入 .install_mode（不影响本次安装）"
    fi
  fi
}
resolve_mode

# ───────────────────────── 前置检查 ─────────────────────────
[[ "$(docker info --format '{{.ServerVersion}}' 2>/dev/null)" ]] || die "docker 守护进程未运行。"

# 确保数据目录存在（bind 挂载点）
# CDN-only 模式不安装 MySQL：不创建 data/mysql，避免空目录被卸载脚本误判为"有数据"。
if [[ "$INSTALL_MODE" == "cdn" ]]; then
  mkdir -p data/kangle data/homeftp data/acme
else
  mkdir -p data/kangle data/mysql data/homeftp data/acme
fi

# ───────────────────────── BBR 自动优化（如选择）────────────────────────
if [[ "$ENABLE_BBR" -eq 1 ]]; then
  log "BBR 自动检测与优化..."
  if bbr_optimize; then
    BBR_ACTIVE=1
  else
    warn "BBR 未能启用，安装继续（不影响面板与网站功能）。"
  fi
fi

# ───────────────────────── 服务器安全基线（如选择）────────────────────────
if [[ "$SECURITY_APPLY" -eq 1 ]]; then
  log "应用服务器安全基线（sysctl / fail2ban / 防火墙）..."
  if security_apply "$SECURITY_FIREWALL" "$SECURITY_FAIL2BAN"; then
    SECURITY_DONE=1
  else
    warn "部分安全项未完成，安装继续；可稍后运行 ./security.sh --check 查看。"
  fi
fi

# ───────────────────────── 写 .env ─────────────────────────
# 先写同目录临时文件再原子替换：避免中途失败留下半截 .env 导致 compose 解析异常。
write_env_file() {
  if declare -F atomic_write >/dev/null 2>&1; then
    atomic_write "$PROJECT_DIR/.env" 0600
  else
    cat > "$PROJECT_DIR/.env" && chmod 600 "$PROJECT_DIR/.env"
  fi
}

# 重复安装会按模板整体重写 .env：脚本未识别的自定义变量（如 GIT_FETCH_TIMEOUT、
# EP_SESSION_IDLE 等手工补充项）不会带入新文件。覆盖前留一份 0600 备份，
# 让「重跑安装修配置」不会无声丢掉这些设置；备份已被 .gitignore 的 .env.* 排除。
ENV_BACKUP=""
if [[ -f "$PROJECT_DIR/.env" ]]; then
  ENV_BACKUP="$PROJECT_DIR/.env.bak.$(date '+%Y%m%d-%H%M%S')"
  if ( umask 077; cp -a "$PROJECT_DIR/.env" "$ENV_BACKUP" ) 2>/dev/null; then
    chmod 600 "$ENV_BACKUP" 2>/dev/null || true
    log "已备份原 .env -> $(basename "$ENV_BACKUP")（自定义变量需手动合并回新文件）"
  else
    ENV_BACKUP=""
    warn "无法备份原 .env（继续生成新配置；如有自定义变量请提前另存）"
  fi
fi
write_env_file_status=0
# 记录 GitHub 镜像候选链：供自动更新 / acme.sh 下载在直连失败时回退。
# 显式环境变量优先，其次沿用旧 .env（重装修配置不丢用户自定义），最后用内置默认链。
if [[ -n "${NP_GIT_MIRRORS+set}" ]]; then
  GIT_MIRRORS_SAVE="$NP_GIT_MIRRORS"
elif [[ -f "$PROJECT_DIR/.env" ]] && declare -F dotenv_get >/dev/null 2>&1 \
     && grep -qE '^[[:space:]]*NP_GIT_MIRRORS[[:space:]]*=' "$PROJECT_DIR/.env" 2>/dev/null; then
  GIT_MIRRORS_SAVE="$(dotenv_get NP_GIT_MIRRORS "$PROJECT_DIR/.env" 2>/dev/null || true)"
else
  GIT_MIRRORS_SAVE="${NP_GITHUB_MIRROR_DEFAULT:-}"
fi
write_env_file <<EOF || write_env_file_status=1
# 由 install.sh 生成 — $(date '+%Y-%m-%d %H:%M:%S')
# 引擎核心管理员 / NextPanel 后台管理员（同一凭证）
KANGLE_ADMIN_PASSWORD="$KANGLE_PASS"
# MySQL root（及 NextPanel 专用库用户）密码
MYSQL_ROOT_PASSWORD="$MYSQL_PASS"

# ── 面板节点配置凭据（C3 / SEC-17）────────────────────────────
# 由 webftp/config.php 调用 node_cfg_apply_env() 读取，优先级高于 node.cfg.php
# 中的字面值。有了这一组变量，仓库内的 node.cfg.php 就可以只保留占位符，
# 真实口令只存在于本文件（已被 .gitignore 排除、且权限 600）。
EP_ADMIN_USER="admin"
EP_ADMIN_PASS="$KANGLE_PASS"
EP_DB_HOST="mysql"
EP_DB_USER="root"
EP_DB_PASS="$MYSQL_PASS"
EP_WHM_PORT="3311"

# 机器对机器 API 是否强制 HTTPS（1 强制 / 0 兼容内网 HTTP）
EP_API_REQUIRE_HTTPS="$API_REQUIRE_HTTPS"

# ── 系统适配 / 自动更新 ──
# 安装模式：full（含网站环境）/ cdn（仅 CDN，不装 MySQL / php-fpm / phpMyAdmin）
KANGLE_MODE="$INSTALL_MODE"
# 容器构建与 kangle/Dockerfile 的 yum 源基址（由 mirror.sh 探测得出；缺省回落阿里云）
MIRROR_BASE="$MIRROR_BASE"

# ── GitHub 国内加速 ──
# 自动更新 / acme.sh 下载在直连 GitHub 失败时依次尝试的镜像前缀（空格分隔；置空 = 仅直连）
NP_GIT_MIRRORS="$GIT_MIRRORS_SAVE"

# ── 官方安全补丁自动同步（PHP / MySQL / phpMyAdmin，默认开启）──
# 每日检查并同步官方最新安全补丁与漏洞补丁；独立于仓库代码自动更新
SECURITY_PATCH_SYNC=$SECURITY_PATCH_SYNC_ON
SECURITY_PATCH_SYNC_TIME="$SECURITY_PATCH_SYNC_TIME"
SECURITY_PATCH_SYNC_LOG=/var/log/nextpanel-security-patch.log
PHP_SECURITY_SYNC=$PHP_SECURITY_SYNC_VAL
MYSQL_SECURITY_SYNC=$MYSQL_SECURITY_SYNC_VAL
PHPMYADMIN_SECURITY_SYNC=$PHPMYADMIN_SECURITY_SYNC_VAL

# ── 自动更新 ──
# 每日检查 origin 当前分支并快进同步（1 开启 / 0 关闭）；升级动作复用 upgrade.sh
AUTO_UPDATE=$AUTO_UPDATE_ON
# 每日检查时间（24 小时制 HH:MM，服务器本地时区）
AUTO_UPDATE_TIME="$AUTO_UPDATE_TIME"
# 升级前备份保留份数（0 = 不自动清理，默认 5）
BACKUP_KEEP="$BACKUP_KEEP"

# ── 官网静态页自动发布 ──
# 仓库 auto-update 成功或手动执行 ./site-sync.sh 时，把 SITE_SYNC_SOURCE
# 发布到 SITE_SYNC_TARGET；留空表示不发布。
SITE_SYNC_ENABLED=$([[ -n "$SITE_SYNC_TARGET" ]] && echo 1 || echo 0)
SITE_SYNC_SOURCE="$SITE_SYNC_SOURCE"
SITE_SYNC_TARGET="$SITE_SYNC_TARGET"
SITE_SYNC_KEEP="$SITE_SYNC_KEEP"

# ── 面板会话 ──
# 会话空闲超时（秒，0 = 关闭）；写入默认值是为了让升级 / doctor 的
# 「.env 缺少模板变量」检查不再对全新安装产生永久性误报。
EP_SESSION_IDLE=7200
EOF
# .env 是 compose 的 env_file 来源：写失败（磁盘满 / 权限）时若仍打印「已生成」，
# 随后的 compose up 会因缺少 .env 直接失败，用户拿到的摘要却显示安装完成。
[[ "$write_env_file_status" -eq 0 && -s "$PROJECT_DIR/.env" ]] \
  || die "写入 .env 失败（磁盘空间不足或权限异常），已中止安装"
ok ".env 已生成（权限 600）"
# .env 已被覆盖：失败退出时若原本没有 .install_mode，需据此写回旧有效模式，
# 否则 mode_detect 会读到新 .env 的 KANGLE_MODE，升级时误用另一套编排。
ENV_REWRITTEN=1

# ───────────────────────── 生成 node.cfg.php（C3 / SEC-13/15）────────────────────────
# 为什么必须从模板生成：node.cfg.php 历史上带着真实口令被提交进过 git。
# 现在它只作为「环境变量不可用时的兜底」存在，且在安装期用强随机口令填充，
# 仓库里只保留不含口令的 .example 模板。
if [[ -f data/kangle/etc/node.cfg.php.example ]]; then
  if [[ ! -f data/kangle/etc/node.cfg.php ]]; then
    # cp 失败（磁盘满/权限）时原实现仍打印「已生成」；环境变量不可用时面板会因
    # 缺少兜底配置无法初始化。以复制成功且文件非空作为成功判据。
    if cp data/kangle/etc/node.cfg.php.example data/kangle/etc/node.cfg.php 2>/dev/null \
       && [[ -s data/kangle/etc/node.cfg.php ]]; then
      chmod 600 data/kangle/etc/node.cfg.php 2>/dev/null || true
      ok "node.cfg.php 已由模板生成（权限 600）"
    else
      rm -f data/kangle/etc/node.cfg.php 2>/dev/null || true
      warn "node.cfg.php 生成失败（磁盘或权限），面板将依赖 EP_* 环境变量"
    fi
  else
    # 已存在则保留内容（可能已被初始化向导写入），只校正权限
    chmod 600 data/kangle/etc/node.cfg.php 2>/dev/null || true
    ok "node.cfg.php 已存在，仅校正权限为 600"
  fi
else
  warn "未找到 data/kangle/etc/node.cfg.php.example 模板，跳过生成（面板将依赖 EP_* 环境变量）"
fi

# ───────────────────────── 安装编排选型（模式感知）─────────────────────────
# cdn 模式使用不含 mysql 的独立主文件 docker-compose.cdn.yml：
# compose 对 depends_on 等 map 字段是**合并**语义，无法用 override 删掉主文件里
# kangle 对 mysql 的 depends_on，故必须整体换主文件。
# 选型逻辑统一收敛到 lib/compose.sh，避免与 upgrade / uninstall 两份口径漂移。
compose_mode_args

if [[ "$FORCE_RECREATE" -eq 1 ]]; then
  log "清理旧容器 / 网络（bind 数据卷不受影响）..."
  "${DC[@]}" "${COMPOSE_ARGS[@]}" down --remove-orphans >/dev/null 2>&1 || true
fi

log "构建并启动服务（模式: $INSTALL_MODE；编排: $MAIN_COMPOSE）..."
"${DC[@]}" "${COMPOSE_ARGS[@]}" up -d --build

# ───────────────────────── 等待容器与端口就绪 ─────────────────────────
# 先等 healthcheck，再探端口：healthcheck 覆盖进程 / 配置 / 目录，比端口更可信。
if [[ "$INSTALL_MODE" != "cdn" ]]; then
  if wait_healthy mysql8 90; then
    ok "MySQL 容器健康"
  else
    rc=$?
    [[ "$rc" -eq 2 ]] || warn "MySQL 容器未在预期时间内健康（将继续）"
  fi
fi
if wait_healthy nextpanel 120; then
  ok "nextpanel 容器健康"
else
  rc=$?
  [[ "$rc" -eq 2 ]] || warn "nextpanel 容器未在预期时间内健康（将继续）"
fi
for p in 3311 3312 80; do
  if wait_port "$p"; then ok "端口 $p 已就绪"; else warn "端口 $p 未在预期时间内响应（将继续）"; fi
done

# ───────────────────────── MySQL root 口令幂等处理 ─────────────────────────
# 带 ./data/mysql 重装时，root 口令可能仍是旧值；实现见 lib/mysql.sh：
# 能连上直接通过，连不上则用 --init-file 临时实例重置后恢复常驻容器。
if [[ "$INSTALL_MODE" == "cdn" ]]; then
  log "CDN-only 模式：未安装 MySQL 容器，跳过 MySQL 口令幂等处理"
else
  mysql_ensure_root_password
fi

# ───────────────────────── 初始化 NextPanel ─────────────────────────
# 登录判定口径（302 成功 / 200 失败、cookie 双向传递、CSRF 特征）见 lib/panel.sh，
# 修复历史不要再改回：原实现以 200 判成功恰好相反，且 cookie 未真正携带。
log "初始化 / 登录 NextPanel 以完成首次安装..."
LOCK_EXISTS=$(docker exec nextpanel test -f /vhs/kangle/nodewww/webftp/framework/install.lock 2>/dev/null && echo 存在 || echo 不存在)

if panel_login_check "$KANGLE_PASS" 3312 nextpanel; then
  ok "NextPanel 登录成功（最终 HTTP=$PANEL_LOGIN_HTTP，已取得后台会话与 CSRF token，install.lock=$LOCK_EXISTS）"
else
  warn "NextPanel 登录未成功：最终 HTTP=$PANEL_LOGIN_HTTP，install.lock=$LOCK_EXISTS。可登录后台继续完成初始化向导。"
  [[ -n "$PANEL_LOGIN_REASON" ]] && warn "  失败原因: $PANEL_LOGIN_REASON"
  warn "  请用生成的密码手动登录 http://<服务器IP>:3312/admin/ 确认（响应体已存 $PANEL_LOGIN_BODY）。"
fi

# ───────────────────────── 强制持久化强口令 ─────────────────────────
# 口令持久化失败不能静默：安装摘要会打印本次密码，若磁盘 config.xml 仍是旧口令，
# 重启后密码回退，用户会以为打印的密码就是当前口令。返回非 0 时明确告警。
PANEL_CRED_OK=1
if panel_persist_credentials "$KANGLE_PASS" "$MYSQL_PASS" nextpanel; then
  :
else
  PANEL_CRED_OK=0
  warn "管理员口令未能完全持久化：容器重启后可能回退为 config.xml 中的旧口令，请检查上方告警并用 ./tools/doctor.sh 复核"
fi

# ───────────────────────── 集成 acme.sh（SSL 底层工具）─────────────────────────
# 固定版本 + sha256 校验，绝不 `curl | sh`。实现与版本常量见 lib/acme.sh。
log "安装 / 校验 acme.sh（用于 SSL 证书申请 / 续期）..."
ACME_OK=0
if acme_install nextpanel; then
  ACME_OK=1
fi
# 续期任务注册失败不能静默：acme_install 成功但 crontab 写不进去时，
# 证书会在 90 天后静默过期；这里明确告警，不阻断安装收尾。
acme_register_cron nextpanel || true
acme_report_version nextpanel

# ───────────────────────── 安装额外 PHP 版本 ─────────────────────────
# 注意：CentOS 7 / RHEL 7 自带 bash 4.2，在 `set -u` 下对**空数组**做 "${arr[@]}"
# 展开会触发 "unbound variable" 并使脚本异常退出（bash 4.4+ 才修正该行为）。
# 实测：未装额外 PHP 时 EXTRA_PHP=() 为空，原写法会让 install.sh 在完成摘要
# 打印之前崩溃，用户拿不到生成的密码。改用兼容写法：数组为空时展开为空。
for v in ${EXTRA_PHP[@]+"${EXTRA_PHP[@]}"}; do
  log "安装额外 PHP $v ..."
  if [[ -x ./add_php.sh ]]; then
    ./add_php.sh "$v" || warn "PHP $v 安装失败"
  else
    warn "add_php.sh 不存在或不可执行，跳过 PHP $v"
  fi
done

# ───────────────────────── 自动更新调度 ─────────────────────────
if [[ "$AUTO_UPDATE_ON" -eq 1 ]]; then
  if [[ -x ./np-auto-update.sh ]]; then
    log "安装每日自动更新任务（$AUTO_UPDATE_TIME）..."
    if ./np-auto-update.sh --install-schedule --time="$AUTO_UPDATE_TIME"; then
      AUTO_UPDATE_DONE=1
      ok "自动更新已启用：每天 $AUTO_UPDATE_TIME 检查 origin 当前分支"
    else
      warn "自动更新任务安装失败，可稍后手动运行: ./np-auto-update.sh --install-schedule"
    fi
  else
    warn "np-auto-update.sh 不存在或不可执行，跳过自动更新任务"
  fi
else
  # 关闭自动更新必须同时移除已有定时任务，否则重跑安装无法收敛：
  # 历史实现只打印「跳过」，之前装过的 systemd timer / cron 仍会每天执行。
  log "自动更新为关闭状态（默认关闭 / .env AUTO_UPDATE=0 / --no-auto-update），移除已有定时任务..."
  if [[ -x ./np-auto-update.sh ]]; then
    if ./np-auto-update.sh --remove-schedule >/dev/null 2>&1; then
      ok "已确保自动更新定时任务不存在"
    else
      warn "移除自动更新定时任务失败，可稍后运行: ./np-auto-update.sh --remove-schedule"
    fi
  fi
fi

# ───────────────────────── 安全补丁自动同步调度（默认开启）─────────────────────────
if [[ "$SECURITY_PATCH_SYNC_ON" -eq 1 ]]; then
  if [[ -x ./tools/security-patch-sync.sh ]]; then
    log "安装每日官方安全补丁同步任务（$SECURITY_PATCH_SYNC_TIME）..."
    if ./tools/security-patch-sync.sh --install-schedule --time="$SECURITY_PATCH_SYNC_TIME"; then
      SECURITY_PATCH_SYNC_DONE=1
      ok "安全补丁自动同步已启用：PHP / MySQL / phpMyAdmin 每日 $SECURITY_PATCH_SYNC_TIME"
    else
      warn "安全补丁自动同步任务安装失败，可稍后手动运行: ./tools/security-patch-sync.sh --install-schedule"
    fi
  else
    warn "tools/security-patch-sync.sh 不存在或不可执行，跳过安全补丁自动同步任务"
  fi
else
  log "官方安全补丁自动同步为关闭状态（.env SECURITY_PATCH_SYNC=0 / --no-security-patch），移除已有定时任务..."
  if [[ -x ./tools/security-patch-sync.sh ]]; then
    if ./tools/security-patch-sync.sh --remove-schedule >/dev/null 2>&1; then
      ok "已确保安全补丁自动同步定时任务不存在"
    else
      warn "移除安全补丁自动同步定时任务失败，可稍后运行: ./tools/security-patch-sync.sh --remove-schedule"
    fi
  fi
fi

# ───────────────────────── 首次发布官网 ─────────────────────────
# 未指定 --site-sync-target 时整段跳过；失败不阻断安装，后续可手动补跑。
SITE_SYNC_DONE=0
if [[ -n "$SITE_SYNC_TARGET" ]]; then
  if [[ -x ./site-sync.sh ]]; then
    log "首次发布官网到 $SITE_SYNC_TARGET ..."
    if ./site-sync.sh --quiet; then
      SITE_SYNC_DONE=1
      ok "官网已发布到 $SITE_SYNC_TARGET"
    else
      warn "官网首次发布失败，可稍后运行 ./site-sync.sh 查看详情"
    fi
  else
    warn "site-sync.sh 不存在或不可执行，跳过官网发布"
  fi
fi

# ───────────────────────── 完成摘要 ─────────────────────────
# 先保存凭据，即使最终检查失败也便于人工排查。
# 摘要里的地址必须能直接点开：尽力探测公网 IP，失败才回退占位符。
_np_host="<服务器IP>"
if declare -F np_public_ip >/dev/null 2>&1; then
  _np_ip="$(np_public_ip 2 2>/dev/null || true)"
  [[ -n "$_np_ip" ]] && _np_host="$_np_ip"
fi
# 新手最容易弄丢随机口令：额外落一份仅 root 可读的凭据，明确提示转存后删除。
CRED_FILE=""
if [[ "$(id -u)" -eq 0 ]]; then
  CRED_FILE="/root/nextpanel-init-credentials.txt"
  if (
    umask 077
    {
      echo "# NextPanel 初始化凭据 $(date '+%F %T')"
      echo "引擎核心（仅本机回环）: http://127.0.0.1:3311/"
      echo "NextPanel 后台: http://$_np_host:3312/admin/"
      echo "管理员账号: admin"
      echo "管理员密码: $KANGLE_PASS"
      if [[ "$INSTALL_MODE" != "cdn" ]]; then
        echo "MySQL root 密码: $MYSQL_PASS"
      fi
      if [[ "$PANEL_CRED_OK" -ne 1 ]]; then
        echo "注意: 口令未能写入面板磁盘配置，容器重启后可能失效，请按安装输出处理。"
      fi
      echo "建议转入密码管理器后删除: rm -f $CRED_FILE"
    } > "$CRED_FILE"
  ) 2>/dev/null; then
    :
  else
    CRED_FILE=""
  fi
fi
# 最终就绪检查：初始化可能重启容器，重新取状态，但不重复提交登录。
not_ready=()
for container in nextpanel mysql8; do
  [[ $container == mysql8 && $INSTALL_MODE == cdn ]] && continue
  state=$(docker inspect --format '{{.State.Status}}:{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "$container" 2>/dev/null) || state=unknown
  case $state in
    running:healthy) ;;
    running:none) warn "$container 无 healthcheck，仅确认容器运行中" ;;
    *) not_ready+=("$container=$state") ;;
  esac
done
for p in 3311 3312 80; do
  wait_port "$p" 2 || not_ready+=("端口$p")
done
[[ ${PANEL_LOGIN_OK:-0} == 1 ]] || not_ready+=("NextPanel登录")
if (( ${#not_ready[@]} )); then
  warn "安装未就绪：${not_ready[*]}。请运行 ./np.sh status 和 ./tools/doctor.sh 排查。"
  [[ -z $CRED_FILE ]] || warn "初始凭据已保存：$CRED_FILE（仅 root 可读）"
  exit 1
fi
INSTALL_OK=1
echo
echo "=================================================================="
echo -e "  \033[1;32m安装完成\033[0m"
echo "=================================================================="
echo -e "  安装模式: \033[1;32m$INSTALL_MODE\033[0m $( [[ "$INSTALL_MODE" == "cdn" ]] && echo "（仅 CDN，不装网站环境）" || echo "（全量：面板 + 网站环境）" )"
echo "  编排文件: $MAIN_COMPOSE"
echo "  安装目录: $PROJECT_DIR"
if [[ -n "$DNS_SET" ]]; then
  echo "  DNS 设置: $( [[ "$DNS_STEP_DONE" -eq 1 ]] && echo "已应用（$DNS_SET）" || echo "未完成（可运行 ./dns.sh --set=$DNS_SET 重试）" )"
fi
if [[ "$AUTO_UPDATE_ON" -eq 1 ]]; then
  # 摘要必须反映「是否真的装上了」：调度安装失败（无 cron 守护 / 无 systemd 权限）
  # 时若仍打印「已启用」，用户会以为每天会自动更新，实际永远不会执行。
  if [[ "$AUTO_UPDATE_DONE" -eq 1 ]]; then
    echo "  自动更新: 已启用（每日 $AUTO_UPDATE_TIME）"
  else
    echo "  自动更新: 未完成（定时任务安装失败，可运行 ./np-auto-update.sh --install-schedule 重试）"
  fi
else
  echo "  自动更新: 未启用（默认关闭；需要时加 --auto-update 开启，make auto-update-status 可查最近结果）"
fi
if [[ "$SECURITY_PATCH_SYNC_ON" -eq 1 ]]; then
  if [[ "$SECURITY_PATCH_SYNC_DONE" -eq 1 ]]; then
    echo "  安全补丁自动同步: 已启用（PHP/MySQL/phpMyAdmin，每日 $SECURITY_PATCH_SYNC_TIME）"
  else
    echo "  安全补丁自动同步: 未完成（定时任务安装失败，可运行 ./tools/security-patch-sync.sh --install-schedule 重试）"
  fi
else
  echo "  安全补丁自动同步: 未启用（SECURITY_PATCH_SYNC=0）"
fi
if [[ -n "$SITE_SYNC_TARGET" ]]; then
  echo "  官网发布: $([[ "$SITE_SYNC_DONE" -eq 1 ]] && echo "已发布到 $SITE_SYNC_TARGET" || echo "未完成（可运行 ./site-sync.sh 重试）")"
else
  echo "  官网发布: 未启用（加 --site-sync-target=/path 开启）"
fi
[[ -n "$ENV_BACKUP" ]] && echo "  .env 备份: $(basename "$ENV_BACKUP")（原文件，含自定义变量；需要时手动合并）"
if [[ "$PANEL_CRED_OK" -eq 1 ]]; then
  echo -e "  面板管理员 (引擎核心 3311 / NextPanel 3312): \033[1;33m$KANGLE_PASS\033[0m"
else
  # 口令未写入磁盘时，打印的密码只在当前容器进程内有效，重启后会回退为旧值；
  # 不加标注会让用户把它当成可长期使用的凭证，重启后再也登不进后台。
  echo -e "  面板管理员 (引擎核心 3311 / NextPanel 3312): \033[1;33m$KANGLE_PASS\033[0m \033[1;31m(未能写入磁盘，重启后可能失效，请按上方告警处理)\033[0m"
fi
if [[ "$INSTALL_MODE" != "cdn" ]]; then
  echo -e "  MySQL root 密码:                          \033[1;33m$MYSQL_PASS\033[0m"
fi
# phpMyAdmin 仅在 full 模式且组件实体确实存在时才提示地址/列为已安装，
# 否则会出现「组件没装却给地址」——用户打开 3313 只能看到空白页或别的服务。
PHPMYADMIN_OK=0
if [[ "$INSTALL_MODE" != "cdn" ]] && [[ -f "$PROJECT_DIR/data/kangle/nodewww/dbadmin/mysql/index.php" ]]; then
  PHPMYADMIN_OK=1
fi
echo
echo "  访问地址："
echo "    引擎核心管理:  http://127.0.0.1:3311/   (admin / 上述密码；仅本机回环，远程请用 ssh -L 3311:127.0.0.1:3311 隧道)"
echo "    NextPanel 后台: http://$_np_host:3312/admin/  (admin / 上述密码，用户中心为 :3312/vhost/)"
if [[ "$PHPMYADMIN_OK" -eq 1 ]]; then
  echo "    phpMyAdmin:    http://$_np_host:3313/   (BasicAuth: 同 MySQL root)"
fi
[[ "$_np_host" == "<服务器IP>" ]] \
  && echo "    未能自动识别公网 IP：请把上面的 <服务器IP> 换成你的服务器公网地址。"
echo "    打不开？NextPanel 后台请在云厂商控制台「安全组 / 防火墙」放行 3312（网站另需 80/443）；3311 为 root 级接口，仅绑定本机回环，不要对外放行。"
[[ -n "$CRED_FILE" ]] && echo "    初始凭据已保存: $CRED_FILE（仅 root 可读，建议转存后删除）"
echo
echo "  已安装组件："
echo "    - 引擎核心 + NextPanel（内置 PHP 7.4，含 CDN 反向代理与缓存）"
if [[ "$INSTALL_MODE" != "cdn" ]]; then
  echo "    - MySQL 8（caching_sha2_password）"
  [[ "$PHPMYADMIN_OK" -eq 1 ]] && echo "    - phpMyAdmin（3313）"
fi
[[ ${#EXTRA_PHP[@]} -gt 0 ]] && echo "    - 额外 PHP 版本: $(IFS=,; echo "${EXTRA_PHP[*]}")"
[[ ${#EXTRA_PHP[@]} -eq 0 ]] && echo "    - 未安装额外 PHP 版本"
[[ "$BBR_ACTIVE" -eq 1 ]] && echo "    - TCP BBR 已启用（自动优化）" || echo "    - TCP BBR 未启用"
[[ "$SECURITY_DONE" -eq 1 ]] && echo "    - 服务器安全基线已应用（./security.sh --check 可复查）"
[[ "$ACME_OK" -eq 1 ]] && echo "    - acme.sh 已集成（用于 SSL 证书）" || echo "    - acme.sh 未安装（证书功能需手动补装：./install.sh 重跑或进入容器安装）"
[[ -n "$MIRROR_BASE" ]] && echo "    - 容器构建镜像站: $MIRROR_BASE"
echo
echo "  日常运维："
echo "    ./np.sh status          # 平台聚合状态（Kangle/面板/MySQL/CDN/DNS）"
echo "    ./np.sh reconcile       # 幂等收敛 cron / 自动更新 / 健康检查"
echo "    ./security.sh           # 服务器安全体检（BBR / 防火墙 / fail2ban / SSH）"
echo "    ./tools/doctor.sh       # 只读部署体检"
echo
if [[ -n "$CRED_FILE" ]]; then
  echo -e "  \033[1;31m请妥善保管以上密码（已保存到 $CRED_FILE，仅 root 可读）。\033[0m"
else
  echo -e "  \033[1;31m请妥善保管以上密码（尤其是随机生成时，仅此一处可见）。\033[0m"
fi
echo "=================================================================="
