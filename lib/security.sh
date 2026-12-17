#!/usr/bin/env bash
#
# lib/security.sh — 服务器安全一键配置（宿主侧）
#
# 设计原则：
#   - 默认只读体检；--apply 才修改系统
#   - 只做可回滚、低风险项：网络内核加固、BBR 自动优化、fail2ban
#   - 不自动改 SSH 认证方式（避免把用户锁在门外），只做风险审计
#   - 防火墙必须显式 --firewall，且只用系统已有 ufw / firewalld，不擅自安装
#
# 被 source，不直接执行副作用。依赖 lib/common.sh 与 lib/bbr.sh。
#
# shellcheck shell=bash

SECURITY_SYSCTL_FILE="${SECURITY_SYSCTL_FILE:-/etc/sysctl.d/99-nextpanel-security.conf}"
SECURITY_FAIL2BAN_FILE="${SECURITY_FAIL2BAN_FILE:-/etc/fail2ban/jail.d/nextpanel.local}"
SECURITY_STATUS_FILE="${SECURITY_STATUS_FILE:-${STATE_DIR:-/var/lib/nextpanel}/security.status}"

# 网络安全基线（保守值：rp_filter=2 为宽松模式，避免多线 / CDN 非对称路由被误杀）
# $1=1 时追加严格模式项（生产部署默认启用，仍不涉及 SSH / 转发等易锁死项）
security_sysctl_body() {
  local strict="${1:-0}"
  cat <<'EOF'
# 由 NextPanel security.sh 生成；删除本文件并执行 sysctl --system 即可还原
# 说明：rp_filter 使用 2（宽松），兼顾多线 / CDN 非对称路由
net.ipv4.tcp_syncookies = 1
net.ipv4.conf.all.rp_filter = 2
net.ipv4.conf.default.rp_filter = 2
net.ipv4.conf.all.accept_redirects = 0
net.ipv4.conf.default.accept_redirects = 0
net.ipv4.conf.all.send_redirects = 0
net.ipv4.conf.default.send_redirects = 0
net.ipv4.conf.all.accept_source_route = 0
net.ipv4.conf.default.accept_source_route = 0
net.ipv4.conf.all.log_martians = 1
net.ipv4.icmp_echo_ignore_broadcasts = 1
net.ipv4.icmp_ignore_bogus_error_responses = 1
net.ipv6.conf.all.accept_redirects = 0
net.ipv6.conf.default.accept_redirects = 0
net.ipv6.conf.all.accept_source_route = 0
net.ipv6.conf.default.accept_source_route = 0
fs.protected_hardlinks = 1
fs.protected_symlinks = 1
kernel.dmesg_restrict = 1
kernel.kptr_restrict = 2
EOF
  if [[ "$strict" == "1" ]]; then
    cat <<'EOF'

# ── 严格模式（生产部署 / --strict）──────────────────────────────
# 只增加低风险、不影响 Docker 与正常路由的项：
#   - 关闭 ICMP 安全重定向与本地源地址接收，降低中间人重定向攻击面
#   - tcp_rfc1337 防止 TIME_WAIT 刺杀导致连接异常
#   - 地址空间随机化 + 禁止 setuid 程序产生 core，降低内存破坏利用价值
net.ipv4.conf.all.secure_redirects = 0
net.ipv4.conf.default.secure_redirects = 0
net.ipv4.conf.all.shared_media = 0
net.ipv4.conf.default.shared_media = 0
net.ipv4.conf.all.accept_local = 0
net.ipv4.conf.default.accept_local = 0
net.ipv4.conf.default.log_martians = 1
net.ipv6.conf.all.log_martians = 1
net.ipv6.conf.default.log_martians = 1
net.ipv4.tcp_rfc1337 = 1
kernel.randomize_va_space = 2
fs.suid_dumpable = 0
# 禁用 SysRq 危险调试/内存导出/强制重启组合键，降低本地控制台滥用风险
kernel.sysrq = 0
# 禁止通过 kexec_load 装载未签名/替换内核，降低内核级持久化与绕过风险
kernel.kexec_load_disabled = 1
# 禁止非特权进程使用 io_uring，收敛异步 I/O 内核攻击面（旧内核忽略该键）
kernel.io_uring_disabled = 1
# 禁止将进程 core dump 写入磁盘，降低崩溃现场凭据/密钥泄露与磁盘耗尽风险
kernel.core_pattern = /dev/null
# 禁止非特权 TTY line discipline 自动加载与旧版 TIOCSTI 注入，降低终端会话劫持面
dev.tty.ldisc_autoload = 0
dev.tty.legacy_tiocsti = 0

# ── 进程调试 / 性能事件 / 空指针映射防提权与内存窃取 ──────────
# 限制非特权进程 ptrace 仅可追踪子进程、禁止非特权 perf 事件采集、
# 保留空指针最小映射地址，降低提权与凭据内存窃取面（旧内核忽略
# 不支持的键，不影响其余基线生效）。
kernel.yama.ptrace_scope = 1
kernel.perf_event_paranoid = 3
vm.mmap_min_addr = 65536
# 禁用非特权 BPF（root / 带 CAP_BPF 的监控不受影响），降低内核攻击面；
# TCP Challenge ACK 限速防侧信道信息泄露（CVE-2016-5696 类）。
kernel.unprivileged_bpf_disabled = 1
net.core.bpf_jit_harden = 2
vm.unprivileged_userfaultfd = 0
net.ipv4.tcp_challenge_ack_limit = 1000

# ── DDoS / CC 连接与 SYN 队列加固 ───────────────────────────────
# 缩短 SYN 重试并扩大半连接/全连接积压，降低 SYN Flood 与慢连接耗尽风险；
# 适度缩短 FIN/keepalive 清理窗口，加速回收僵死连接。均为低风险内核项。
net.ipv4.tcp_syn_retries = 2
net.ipv4.tcp_synack_retries = 2
net.ipv4.tcp_max_syn_backlog = 4096
net.core.somaxconn = 4096
net.core.netdev_max_backlog = 5000
net.ipv4.tcp_fin_timeout = 30
net.ipv4.tcp_keepalive_time = 600
net.ipv4.tcp_keepalive_intvl = 30
net.ipv4.tcp_keepalive_probes = 3

# ── ARP 欺骗 / 代理 ARP 抗污染加固 ─────────────────────────────
# 仅对目标地址属于本机接口的 ARP 请求回应，减少中间人 ARP 投毒；
# 使用最佳本地地址宣告，避免多余本地地址泄露；显式关闭 proxy_arp，
# 防止主机被利用为跨网段代理/劫持跳板。
net.ipv4.conf.all.arp_ignore = 1
net.ipv4.conf.default.arp_ignore = 1
net.ipv4.conf.all.arp_announce = 2
net.ipv4.conf.default.arp_announce = 2
net.ipv4.conf.all.proxy_arp = 0
net.ipv4.conf.default.proxy_arp = 0
net.ipv4.conf.all.arp_accept = 0
net.ipv4.conf.default.arp_accept = 0

# ── 共享目录 FIFO / 普通文件篡改防护 ───────────────────────────
# 避免非特权用户在 world-writable 目录预置 FIFO 或符号链接诱导特权进程
# 读写其他文件（需 Linux 4.19+；旧内核忽略该键不影响启动）。
fs.protected_fifos = 2
fs.protected_regular = 2
EOF
  fi
}

security_sysctl_applied() {
  # 文件存在只代表写过；还必须抽查关键键真正生效（syncookies 与宽松 rp_filter），
  # 否则容器 / 受限 sysctl 环境下会误报“已启用”。
  [[ -f "$SECURITY_SYSCTL_FILE" ]] || return 1
  [[ "$(sysctl -n net.ipv4.tcp_syncookies 2>/dev/null || echo 0)" == "1" ]] || return 1
  [[ "$(sysctl -n net.ipv4.conf.all.rp_filter 2>/dev/null || echo 0)" == "2" ]]
}

# 自动识别运行环境：物理机 / 虚拟机 / 容器、云厂商、是否已部署（生产）。
# 结果写入 SEC_ENV_* 全局变量，供安全基线选择严格程度与状态输出。
# 路径可用 SECURITY_DOCKERENV_FILE / SECURITY_DMI_VENDOR_FILE 覆盖，便于离线测试。
security_env_detect() {
  SEC_ENV_PROFILE="host"
  SEC_ENV_VIRT="none"
  SEC_ENV_CLOUD="none"
  SEC_ENV_DEPLOYED=0

  if [[ -f "${SECURITY_DOCKERENV_FILE:-/.dockerenv}" || -f /run/.containerenv ]]; then
    SEC_ENV_PROFILE="container"
    SEC_ENV_VIRT="docker"
  elif [[ -e /proc/user_beancounters ]]; then
    SEC_ENV_PROFILE="container"
    SEC_ENV_VIRT="openvz"
  elif command -v systemd-detect-virt >/dev/null 2>&1; then
    local v
    v="$(systemd-detect-virt 2>/dev/null || true)"
    case "$v" in
      ""|none) ;;
      *) SEC_ENV_PROFILE="vm"; SEC_ENV_VIRT="$v" ;;
    esac
  fi

  local vendor_file="${SECURITY_DMI_VENDOR_FILE:-/sys/class/dmi/id/sys_vendor}"
  if [[ -r "$vendor_file" ]]; then
    local vendor
    vendor="$(tr '[:upper:]' '[:lower:]' < "$vendor_file" 2>/dev/null || true)"
    case "$vendor" in
      *alibaba*|*aliyun*)   SEC_ENV_CLOUD="alibaba" ;;
      *tencent*|*qcloud*)   SEC_ENV_CLOUD="tencent" ;;
      *amazon*|*aws*)       SEC_ENV_CLOUD="aws" ;;
      *microsoft*|*azure*)  SEC_ENV_CLOUD="azure" ;;
      *google*)             SEC_ENV_CLOUD="gcp" ;;
      *huawei*)             SEC_ENV_CLOUD="huawei" ;;
    esac
  fi

  # 已安装部署（.install_mode 或 编排文件 + .env）视为生产环境。
  if [[ -f .install_mode ]] || [[ -f docker-compose.yml && -f .env ]]; then
    SEC_ENV_DEPLOYED=1
  fi
}

security_apply_sysctl() {
  local strict="${1:-0}"
  security_sysctl_body "$strict" | atomic_write "$SECURITY_SYSCTL_FILE" 0644 || {
    warn "写入 $SECURITY_SYSCTL_FILE 失败"
    return 1
  }
  # sysctl --system 会一并加载其它 drop-in；失败不阻断（个别键可能被内核裁剪）
  sysctl --system >/dev/null 2>&1 || sysctl -p "$SECURITY_SYSCTL_FILE" >/dev/null 2>&1 || true
  if [[ "$(sysctl -n net.ipv4.tcp_syncookies 2>/dev/null || echo 0)" == "1" ]]; then
    if [[ "$strict" == "1" ]]; then
      ok "网络安全基线已生效（含严格模式：安全重定向 / TIME_WAIT / 内存保护）"
    else
      ok "网络安全基线已生效（syncookies / rp_filter / 重定向 / 资源保护）"
    fi
    return 0
  fi
  warn "网络安全基线已写入，但当前未完全生效（部分内核可能不支持个别键）"
  return 1
}

# 包管理器安装（只用于 fail2ban；失败时软降级）
security_pkg_install() {
  local pkg="$1"
  if command -v apt-get >/dev/null 2>&1; then
    DEBIAN_FRONTEND=noninteractive apt-get install -y "$pkg"
  elif command -v dnf >/dev/null 2>&1; then
    dnf install -y "$pkg"
  elif command -v yum >/dev/null 2>&1; then
    yum install -y "$pkg"
  elif command -v zypper >/dev/null 2>&1; then
    zypper -n install "$pkg"
  elif command -v pacman >/dev/null 2>&1; then
    pacman -Sy --noconfirm "$pkg"
  elif command -v apk >/dev/null 2>&1; then
    apk add --no-cache "$pkg"
  else
    return 1
  fi
}

security_fail2ban_state() {
  if ! command -v fail2ban-client >/dev/null 2>&1; then
    echo absent
  elif systemctl is-active --quiet fail2ban 2>/dev/null \
    || pgrep -x fail2ban-server >/dev/null 2>&1 \
    || service fail2ban status >/dev/null 2>&1; then
    echo active
  else
    echo installed
  fi
}

# 生成 sshd jail 配置。port 必须是 SSH 实际监听端口：写死 `port = ssh` 时，
# 自定义端口的服务器会被 fail2ban 封禁 22 端口，真正的 SSH 端口完全不受保护。
# $1=端口（默认读取 sshd 有效配置；测试会显式传入自定义端口）
# shellcheck disable=SC2120
security_fail2ban_body() {
  local port="${1:-$(security_ssh_port)}"
  cat <<EOF
# 由 NextPanel security.sh 生成
[sshd]
enabled = true
port = ${port:-22}
backend = auto
ignoreip = 127.0.0.1/8 ::1
usedns = no
maxretry = 5
findtime = 10m
bantime = 1h
EOF
}

security_fail2ban_apply() {
  if ! command -v fail2ban-client >/dev/null 2>&1; then
    log "安装 fail2ban..."
    if ! security_pkg_install fail2ban >/dev/null 2>&1; then
      warn "fail2ban 安装失败（可能缺少 EPEL 或离线），已跳过；可稍后手动安装。"
      return 1
    fi
  fi

  local body
  body="$(security_fail2ban_body)"
  printf '%s\n' "$body" | atomic_write "$SECURITY_FAIL2BAN_FILE" 0644 || {
    warn "写入 fail2ban jail 失败"
    return 1
  }

  # 旧版本把 jail 写在 easypanel.local；升级后若与新文件同时存在，fail2ban 会
  # 因重复的 [sshd] 段产生冲突。仅在仍使用默认新路径时清理旧文件。
  local legacy_jail="/etc/fail2ban/jail.d/easypanel.local"
  if [[ "$SECURITY_FAIL2BAN_FILE" == "/etc/fail2ban/jail.d/nextpanel.local" && -f "$legacy_jail" ]]; then
    rm -f "$legacy_jail" && info "已移除旧版 fail2ban jail：$legacy_jail"
  fi

  if command -v systemctl >/dev/null 2>&1; then
    systemctl enable fail2ban >/dev/null 2>&1 || true
    systemctl restart fail2ban >/dev/null 2>&1 || systemctl start fail2ban >/dev/null 2>&1 || true
  elif command -v rc-service >/dev/null 2>&1; then
    rc-update add fail2ban default >/dev/null 2>&1 || true
    rc-service fail2ban restart >/dev/null 2>&1 || rc-service fail2ban start >/dev/null 2>&1 || true
  else
    service fail2ban restart >/dev/null 2>&1 || service fail2ban start >/dev/null 2>&1 || true
  fi

  if [[ "$(security_fail2ban_state)" == "active" ]]; then
    ok "fail2ban 已启用（sshd：5 次失败封禁 1 小时）"
    return 0
  fi
  warn "fail2ban 已配置但服务未运行，请检查 journalctl -u fail2ban"
  return 1
}

security_firewall_state() {
  if command -v firewall-cmd >/dev/null 2>&1 && firewall-cmd --state >/dev/null 2>&1; then
    echo "firewalld/active"
    return 0
  fi
  # 先存全量再 grep：pipefail 下 `ufw status | grep -qi '^Status: active'` 命中后
  # grep 提前退出，ufw status 收 SIGPIPE 返回 141，整条管道被判为 inactive。
  if command -v ufw >/dev/null 2>&1; then
    local _ufw_status
    _ufw_status="$(ufw status 2>/dev/null || true)"
    if grep -qi '^Status: active' <<<"$_ufw_status"; then
      echo "ufw/active"
      return 0
    fi
  fi
  if command -v firewall-cmd >/dev/null 2>&1 || command -v ufw >/dev/null 2>&1; then
    echo "installed/inactive"
  else
    echo "none"
  fi
}

# 读取 SSH 实际端口，避免自定义端口在启用防火墙后被误封
security_ssh_port() {
  local p=""
  if command -v sshd >/dev/null 2>&1; then
    p="$(sshd -T 2>/dev/null | awk 'tolower($1)=="port" {print $2; exit}')"
  fi
  if [[ -z "$p" ]]; then
    p="$(grep -rhiE '^[[:space:]]*Port[[:space:]]+[0-9]+' /etc/ssh/sshd_config /etc/ssh/sshd_config.d/*.conf 2>/dev/null \
      | tail -1 | awk '{print $2}')"
  fi
  [[ "$p" =~ ^[0-9]+$ ]] && echo "$p" || echo 22
}

# 只使用已有防火墙；端口按安装模式（CDN-only 不开放 3313）
security_firewall_apply() {
  local mode ports port ssh_port
  mode="$(mode_detect 2>/dev/null || echo full)"
  ssh_port="$(security_ssh_port)"
  # 3311 是 Kangle 的 root 级管理口（明文 HTTP）。full 模式下面板与内核同机，
  # 只走 127.0.0.1，不需要对外放行；只有 CDN 节点要被主控访问管理口时才放行。
  ports="${ssh_port:-22} 80 443 3312"
  if [[ "$mode" == "cdn" ]]; then
    ports="$ports 3311"
  fi
  # 3313 仅在非 CDN 模式且 phpMyAdmin 实体确实存在时放行：组件没装却开端口
  # 属于无谓暴露（用户打开也只是一个空的/无服务的端口）。
  if [[ "$mode" != "cdn" ]] && [[ -n "${ROOT:-}" ]] \
     && [[ -f "$ROOT/data/kangle/nodewww/dbadmin/mysql/index.php" ]]; then
    ports="$ports 3313"
  fi

  if command -v firewall-cmd >/dev/null 2>&1 && firewall-cmd --state >/dev/null 2>&1; then
    local fw_ok=1
    for port in $ports; do
      firewall-cmd --permanent --add-port="${port}/tcp" >/dev/null 2>&1 || fw_ok=0
    done
    firewall-cmd --reload >/dev/null 2>&1 || fw_ok=0
    if [[ "$fw_ok" -ne 1 ]]; then
      # 逐条忽略错误再报「已放行」会造成面板/SSH 被挡却以为已放行的假成功。
      warn "firewalld 放行部分端口失败，请手动执行: firewall-cmd --permanent --add-port=<端口>/tcp && firewall-cmd --reload"
      return 1
    fi
    ok "firewalld 已放行: ${ports// /, }/tcp"
    info "提示：Docker 发布端口走 DOCKER-USER 链，防火墙规则不替代容器端口管理"
    return 0
  fi

  if command -v ufw >/dev/null 2>&1; then
    local ufw_ok=1
    for port in $ports; do
      ufw allow "${port}/tcp" >/dev/null 2>&1 || ufw_ok=0
    done
    # 逐条忽略错误会让「启用成功」掩盖部分端口没放行的事实（面板 / SSH 被挡）。
    if [[ "$ufw_ok" -ne 1 ]]; then
      warn "ufw 放行部分端口失败，请手动执行: ufw status numbered 检查后 ufw allow <端口>/tcp"
      return 1
    fi
    # ufw 可能因内核模块/容器环境启用失败；必须回读真实状态再报成功。
    # 先存全量再 grep（同 security_firewall_state）：pipefail 下 ufw status 被 SIGPIPE。
    local _ufw_out
    if ufw --force enable >/dev/null 2>&1 \
       && _ufw_out="$(ufw status 2>/dev/null || true)" \
       && grep -q 'Status: active' <<<"$_ufw_out"; then
      ok "ufw 已启用并放行: ${ports// /, }/tcp"
      info "提示：Docker 发布端口走 DOCKER-USER 链，防火墙规则不替代容器端口管理"
      return 0
    fi
    warn "ufw 启用失败（可能缺少内核模块 / 容器环境限制），请手动检查 ufw status"
    return 1
  fi

  warn "未检测到 ufw / firewalld；为避免与现有规则冲突，不自动安装防火墙。"
  return 1
}

# 读取 SSH 有效配置（优先 sshd -T），只审计不修改
security_ssh_value() {
  local key="$1" v=""
  if command -v sshd >/dev/null 2>&1; then
    v="$(sshd -T 2>/dev/null | awk -v k="$key" 'tolower($1)==k {print $2; exit}')"
  fi
  if [[ -z "$v" ]]; then
    v="$(grep -rhiE "^[[:space:]]*${key}[[:space:]]+" /etc/ssh/sshd_config /etc/ssh/sshd_config.d/*.conf 2>/dev/null \
      | tail -1 | awk '{print $2}')"
  fi
  printf '%s' "$v"
}

security_apply() {
  local with_firewall="${1:-0}" with_fail2ban="${2:-1}"
  local failed=0 bbr_rc=0 f2b_state fw_state bbr_word="跳过"

  require_root
  # 自动识别生产部署并默认启用严格基线；SECURITY_STRICT=0/1 可显式覆盖。
  security_env_detect
  local strict="${SECURITY_STRICT:-$SEC_ENV_DEPLOYED}"
  [[ "$strict" == "1" ]] || strict=0
  log "运行环境: ${SEC_ENV_PROFILE}（虚拟化=${SEC_ENV_VIRT} 云厂商=${SEC_ENV_CLOUD} 已部署=${SEC_ENV_DEPLOYED}）严格模式=${strict}"

  log "1/3 网络安全基线（sysctl）"
  security_apply_sysctl "$strict" || failed=$((failed + 1))

  log "2/3 BBR 自动检测 / 自适应 / 优化"
  if bbr_optimize; then
    bbr_rc=0
  else
    bbr_rc=$?
    # bbr_optimize 在「内核不支持 / OpenVZ / 只读 sysctl」时返回 1，属于预期跳过；
    # 但内核支持却写入失败（sysctl / 持久化 / 模块配置）是一键加固的真实失败。
    # 历史实现只 warn 后仍以 0 退出，install.sh 会误判「安全加固全部成功」。
    if [[ "${BBR_SUPPORTED:-0}" -eq 1 ]]; then
      failed=$((failed + 1))
      warn "BBR 优化失败（内核支持但写入未生效），已计入失败项"
    fi
    warn "BBR 未启用；其余安全项继续。"
  fi

  log "3/3 fail2ban 与防火墙"
  if [[ "$with_fail2ban" -eq 1 ]]; then
    security_fail2ban_apply || failed=$((failed + 1))
  else
    info "已跳过 fail2ban（--no-fail2ban）"
  fi
  if [[ "$with_firewall" -eq 1 ]]; then
    security_firewall_apply || failed=$((failed + 1))
  else
    info "未修改防火墙（如需放行面板端口请加 --firewall）"
  fi

  f2b_state="$(security_fail2ban_state)"
  fw_state="$(security_firewall_state)"
  ensure_state_dir
  {
    printf 'TIME=%s\n' "$(date '+%Y-%m-%d %H:%M:%S')"
    printf 'SYSCTL=%s\n' "$(security_sysctl_applied && echo applied || echo failed)"
    printf 'BBR=%s\n' "$([[ "$bbr_rc" -eq 0 ]] && echo active || { [[ "${BBR_SUPPORTED:-0}" -eq 1 ]] && echo failed || echo skipped; })"
    printf 'FAIL2BAN=%s\n' "$f2b_state"
    printf 'FIREWALL=%s\n' "$fw_state"
  } | atomic_write "$SECURITY_STATUS_FILE" 0644 || warn "写入安全状态 $SECURITY_STATUS_FILE 失败（磁盘/权限）"

  if [[ "$failed" -gt 0 ]]; then
    warn "安全配置完成，$failed 项未完全成功；详见上方告警。"
    return 1
  fi
  [[ "$bbr_rc" -eq 0 ]] && bbr_word="已启用"
  ok "服务器安全一键配置完成（BBR：${bbr_word}）。"
}

security_status_json() {
  bbr_detect
  security_env_detect
  local strict="${SECURITY_STRICT:-$SEC_ENV_DEPLOYED}"
  [[ "$strict" == "1" ]] || strict=0
  local bbr_eff=0 bbr_pers=0 warnings=() w jw="" f2b fw ssh_pw ssh_root ssh_empty ssh_user_env ssh_tunnel ssh_gateway ssh_x11 ssh_max_auth ssh_kbd ssh_agent ssh_hostbased ssh_ignore_rhosts ssh_max_sessions risky=0
  bbr_effective && bbr_eff=1
  bbr_persisted && bbr_pers=1
  f2b="$(security_fail2ban_state)"
  fw="$(security_firewall_state)"
  ssh_pw="$(security_ssh_value passwordauthentication)"
  ssh_root="$(security_ssh_value permitrootlogin)"
  ssh_empty="$(security_ssh_value permitemptypasswords)"
  ssh_user_env="$(security_ssh_value permituserenvironment)"
  ssh_tunnel="$(security_ssh_value permittunnel)"
  ssh_gateway="$(security_ssh_value gatewayports)"
  ssh_x11="$(security_ssh_value x11forwarding)"
  ssh_max_auth="$(security_ssh_value maxauthtries)"
  ssh_kbd="$(security_ssh_value kbdinteractiveauthentication)"
  ssh_agent="$(security_ssh_value allowagentforwarding)"
  ssh_hostbased="$(security_ssh_value hostbasedauthentication)"
  ssh_ignore_rhosts="$(security_ssh_value ignorerhosts)"
  ssh_max_sessions="$(security_ssh_value maxsessions)"

  [[ "$BBR_SUPPORTED" -ne 1 ]] && warnings+=("BBR 不可用：$BBR_REASON")
  [[ "$bbr_pers" -ne 1 && "$BBR_SUPPORTED" -eq 1 ]] && warnings+=("BBR 未持久化")
  [[ "$ssh_pw" == "yes" ]] && { warnings+=("SSH 密码登录开启，建议改用密钥"); risky=1; }
  [[ "$ssh_root" == "yes" ]] && { warnings+=("SSH 允许 root 密码登录，建议改为 prohibit-password"); risky=1; }
  [[ "$ssh_empty" == "yes" ]] && { warnings+=("SSH 允许空密码登录，必须关闭 PermitEmptyPasswords"); risky=1; }
  [[ "$ssh_user_env" == "yes" ]] && { warnings+=("SSH 允许用户环境配置，建议关闭 PermitUserEnvironment"); risky=1; }
  [[ "$ssh_tunnel" == "yes" ]] && { warnings+=("SSH 允许隧道转发，建议关闭 PermitTunnel"); risky=1; }
  [[ "$ssh_gateway" == "yes" ]] && { warnings+=("SSH GatewayPorts 允许外部访问转发端口，建议关闭 GatewayPorts"); risky=1; }
  [[ "$ssh_x11" == "yes" ]] && { warnings+=("SSH 开启 X11 转发，建议设置 X11Forwarding no"); risky=1; }
  if [[ "$ssh_max_auth" =~ ^[0-9]+$ ]] && [[ "$ssh_max_auth" -gt 6 ]]; then
    warnings+=("SSH MaxAuthTries 过大，建议设为 4 或更低"); risky=1
  fi
  [[ "$ssh_kbd" == "yes" ]] && { warnings+=("SSH 开启键盘交互认证，建议关闭 KbdInteractiveAuthentication"); risky=1; }
  [[ "$ssh_agent" == "yes" ]] && { warnings+=("SSH 开启 Agent 转发，建议关闭 AllowAgentForwarding"); risky=1; }
  [[ "$ssh_hostbased" == "yes" ]] && { warnings+=("SSH 开启 HostbasedAuthentication，建议关闭"); risky=1; }
  [[ "$ssh_ignore_rhosts" == "no" ]] && { warnings+=("SSH IgnoreRhosts 已关闭，建议设为 yes"); risky=1; }
  if [[ "$ssh_max_sessions" =~ ^[0-9]+$ ]] && [[ "$ssh_max_sessions" -gt 10 ]]; then
    warnings+=("SSH MaxSessions 过大，建议设为 10 或更低"); risky=1
  fi
  [[ "$f2b" == "absent" ]] && warnings+=("未安装 fail2ban")

  # bash 4.2（CentOS 7）在 set -u 下对空数组展开 "${arr[@]}" 会报 unbound variable，
  # 因此先判断长度再遍历（与 install.sh 的 EXTRA_PHP 处理保持一致）。
  if (( ${#warnings[@]} > 0 )); then
    for w in "${warnings[@]}"; do
      jw="${jw}${jw:+,}\"$(json_escape "$w")\""
    done
  fi

  printf '{"time":"%s","env":{"profile":"%s","virt":"%s","cloud":"%s","deployed":%s},"strict":%s,"bbr_supported":%s,"bbr_effective":%s,"bbr_persisted":%s,"cc":"%s","qdisc":"%s","kernel":"%s","virt":"%s","buffer_kb":%s,"sysctl_baseline":%s,"fail2ban":"%s","firewall":"%s","ssh_password_auth":"%s","ssh_root_login":"%s","ssh_empty_passwords":"%s","ssh_user_env":"%s","ssh_permit_tunnel":"%s","ssh_gateway_ports":"%s","ssh_x11_forwarding":"%s","ssh_max_auth_tries":"%s","ssh_kbd_interactive":"%s","ssh_agent_forwarding":"%s","ssh_hostbased_auth":"%s","ssh_ignore_rhosts":"%s","ssh_max_sessions":"%s","warnings":[%s]}\n' \
    "$(date '+%Y-%m-%d %H:%M:%S')" \
    "$(json_escape "$SEC_ENV_PROFILE")" "$(json_escape "$SEC_ENV_VIRT")" "$(json_escape "$SEC_ENV_CLOUD")" \
    "$([[ "$SEC_ENV_DEPLOYED" -eq 1 ]] && echo true || echo false)" \
    "$([[ "$strict" == "1" ]] && echo true || echo false)" \
    "$([[ "$BBR_SUPPORTED" -eq 1 ]] && echo true || echo false)" \
    "$([[ "$bbr_eff" -eq 1 ]] && echo true || echo false)" \
    "$([[ "$bbr_pers" -eq 1 ]] && echo true || echo false)" \
    "$(json_escape "$BBR_CC_CURRENT")" "$(json_escape "$BBR_QDISC_CURRENT")" \
    "$(json_escape "$BBR_KERNEL")" "$(json_escape "$BBR_VIRT")" "$BBR_BUFFER_KB" \
    "$(security_sysctl_applied && echo true || echo false)" \
    "$(json_escape "$f2b")" "$(json_escape "$fw")" \
    "$(json_escape "${ssh_pw:-unknown}")" "$(json_escape "${ssh_root:-unknown}")" \
    "$(json_escape "${ssh_empty:-unknown}")" \
    "$(json_escape "${ssh_user_env:-unknown}")" \
    "$(json_escape "${ssh_tunnel:-unknown}")" \
    "$(json_escape "${ssh_gateway:-unknown}")" \
    "$(json_escape "${ssh_x11:-unknown}")" \
    "$(json_escape "${ssh_max_auth:-unknown}")" \
    "$(json_escape "${ssh_kbd:-unknown}")" \
    "$(json_escape "${ssh_agent:-unknown}")" \
    "$(json_escape "${ssh_hostbased:-unknown}")" \
    "$(json_escape "${ssh_ignore_rhosts:-unknown}")" \
    "$(json_escape "${ssh_max_sessions:-unknown}")" \
    "$jw"
  # 与文本体检保持同一退出码契约：监控用 --json 轮询时同样能在 SSH 风险时拿到 1，
  # 历史实现恒返回 0，等于任何告警都不会触发。
  return "$risky"
}

security_status() {
  local json=0
  [[ "${1:-}" == "--json" ]] && json=1
  if [[ "$json" -eq 1 ]]; then
    security_status_json
    return $?
  fi

  bbr_detect
  security_env_detect
  local strict="${SECURITY_STRICT:-$SEC_ENV_DEPLOYED}"
  [[ "$strict" == "1" ]] || strict=0
  local f2b fw ssh_pw ssh_root ssh_empty ssh_user_env ssh_tunnel ssh_gateway ssh_x11 ssh_max_auth ssh_kbd ssh_agent ssh_hostbased ssh_ignore_rhosts ssh_max_sessions bbr_note
  bbr_note="不可用（$BBR_REASON）"
  [[ "$BBR_SUPPORTED" -eq 1 ]] && bbr_note="支持"
  f2b="$(security_fail2ban_state)"
  fw="$(security_firewall_state)"
  ssh_pw="$(security_ssh_value passwordauthentication)"
  ssh_root="$(security_ssh_value permitrootlogin)"
  ssh_empty="$(security_ssh_value permitemptypasswords)"
  ssh_user_env="$(security_ssh_value permituserenvironment)"
  ssh_tunnel="$(security_ssh_value permittunnel)"
  ssh_gateway="$(security_ssh_value gatewayports)"
  ssh_x11="$(security_ssh_value x11forwarding)"
  ssh_max_auth="$(security_ssh_value maxauthtries)"
  ssh_kbd="$(security_ssh_value kbdinteractiveauthentication)"
  ssh_agent="$(security_ssh_value allowagentforwarding)"
  ssh_hostbased="$(security_ssh_value hostbasedauthentication)"
  ssh_ignore_rhosts="$(security_ssh_value ignorerhosts)"
  ssh_max_sessions="$(security_ssh_value maxsessions)"

  echo "NextPanel 服务器安全体检"
  echo "  运行环境     : ${SEC_ENV_PROFILE}（虚拟化=${SEC_ENV_VIRT} 云厂商=${SEC_ENV_CLOUD} 已部署=${SEC_ENV_DEPLOYED}）严格模式=$strict"
  echo "  网络安全基线 : $(security_sysctl_applied && echo 已启用 || echo 未启用)  ($SECURITY_SYSCTL_FILE)"
  echo "  BBR          : $(bbr_effective && echo 已生效 || echo 未启用)  ${bbr_note}"
  echo "  当前网络参数 : congestion=${BBR_CC_CURRENT:-unknown} qdisc=${BBR_QDISC_CURRENT:-unknown}  缓冲=${BBR_BUFFER_KB}KB"
  echo "  fail2ban     : $f2b"
  echo "  防火墙       : $fw"
  echo "  SSH 密码登录 : ${ssh_pw:-unknown}    root 登录: ${ssh_root:-unknown}    空密码登录: ${ssh_empty:-unknown}    用户环境: ${ssh_user_env:-unknown}    隧道转发: ${ssh_tunnel:-unknown}    GatewayPorts: ${ssh_gateway:-unknown}    X11转发: ${ssh_x11:-unknown}    MaxAuthTries: ${ssh_max_auth:-unknown}    键盘交互认证: ${ssh_kbd:-unknown}    Agent转发: ${ssh_agent:-unknown}    HostbasedAuth: ${ssh_hostbased:-unknown}    IgnoreRhosts: ${ssh_ignore_rhosts:-unknown}    MaxSessions: ${ssh_max_sessions:-unknown}"

  local risky=0
  [[ "$ssh_pw" == "yes" ]] && { warn "SSH 密码登录开启，建议改用密钥登录。"; risky=1; }
  [[ "$ssh_root" == "yes" ]] && { warn "SSH 允许 root 密码登录，建议 sshd 设置 PermitRootLogin prohibit-password。"; risky=1; }
  [[ "$ssh_empty" == "yes" ]] && { warn "SSH 允许空密码登录，必须设置 PermitEmptyPasswords no。"; risky=1; }
  [[ "$ssh_user_env" == "yes" ]] && { warn "SSH 允许用户环境配置，建议关闭 PermitUserEnvironment。"; risky=1; }
  [[ "$ssh_tunnel" == "yes" ]] && { warn "SSH 允许隧道转发，建议关闭 PermitTunnel。"; risky=1; }
  [[ "$ssh_gateway" == "yes" ]] && { warn "SSH GatewayPorts 允许外部访问转发端口，建议关闭 GatewayPorts。"; risky=1; }
  [[ "$ssh_x11" == "yes" ]] && { warn "SSH 开启 X11 转发，建议设置 X11Forwarding no。"; risky=1; }
  if [[ "$ssh_max_auth" =~ ^[0-9]+$ ]] && [[ "$ssh_max_auth" -gt 6 ]]; then
    warn "SSH MaxAuthTries 过大，建议设为 4 或更低。"; risky=1
  fi
  [[ "$ssh_kbd" == "yes" ]] && { warn "SSH 开启键盘交互认证，建议关闭 KbdInteractiveAuthentication。"; risky=1; }
  [[ "$ssh_agent" == "yes" ]] && { warn "SSH 开启 Agent 转发，建议关闭 AllowAgentForwarding。"; risky=1; }
  [[ "$ssh_hostbased" == "yes" ]] && { warn "SSH 开启 HostbasedAuthentication，建议关闭。"; risky=1; }
  [[ "$ssh_ignore_rhosts" == "no" ]] && { warn "SSH IgnoreRhosts 已关闭，建议设为 yes。"; risky=1; }
  if [[ "$ssh_max_sessions" =~ ^[0-9]+$ ]] && [[ "$ssh_max_sessions" -gt 10 ]]; then
    warn "SSH MaxSessions 过大，建议设为 10 或更低。"; risky=1
  fi
  [[ "$BBR_SUPPORTED" -eq 1 ]] && ! bbr_effective && { info "BBR 可用但未启用：./security.sh --bbr"; }
  [[ "$f2b" == "absent" ]] && info "未安装 fail2ban：./security.sh --apply"

  if [[ "$risky" -eq 1 ]]; then
    return 1
  fi
  return 0
}
