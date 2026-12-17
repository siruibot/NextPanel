#!/usr/bin/env bash
#
# tests/security-test.sh — 安全基线 / BBR 自适应回归（离线，不修改系统）
#
# 覆盖：
#   - BBR 内核比较 / 队列选择 / 内存自适应 / 配置渲染
#   - 安全基线 sysctl 内容（宽松 rp_filter、syncookies、资源保护）
#   - security.sh --check --json 结构合法且为只读
#   - install.sh / np.sh / Makefile 接线
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PASS=0
FAIL=0
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

ok()  { printf '\033[1;32m[PASS]\033[0m %s\n' "$*"; PASS=$((PASS + 1)); }
bad() { printf '\033[1;31m[FAIL]\033[0m %s\n' "$*"; FAIL=$((FAIL + 1)); }
has() { grep -q -- "$2" "$ROOT/$1"; }

# 所有持久化路径指向临时目录，确保测试绝不写系统
STATE_DIR="$TMP/state"
BBR_SYSCTL_FILE="$TMP/bbr.conf"
BBR_MODULE_FILE="$TMP/bbr.modules"
BBR_PREV_FILE="$TMP/bbr.prev"
BBR_STATUS_FILE="$TMP/bbr.status"
SECURITY_SYSCTL_FILE="$TMP/security.conf"
SECURITY_FAIL2BAN_FILE="$TMP/fail2ban.local"
SECURITY_STATUS_FILE="$TMP/security.status"
export STATE_DIR BBR_SYSCTL_FILE BBR_MODULE_FILE BBR_PREV_FILE BBR_STATUS_FILE
export SECURITY_SYSCTL_FILE SECURITY_FAIL2BAN_FILE SECURITY_STATUS_FILE

# shellcheck source=lib/bbr.sh
. "$ROOT/lib/bbr.sh"
# shellcheck source=lib/security.sh
. "$ROOT/lib/security.sh"

if bash -n "$ROOT/security.sh" && bash -n "$ROOT/lib/bbr.sh" && bash -n "$ROOT/lib/security.sh"; then
  ok "security.sh / lib/bbr.sh / lib/security.sh 语法通过"
else
  bad "安全脚本存在语法错误"
fi

# ── BBR 内核判定 ──────────────────────────────────────────
bbr_case() {
  local rel="$1" want="$2"
  if bbr_kernel_ge "$rel" 4 9; then
    [[ "$want" == "yes" ]] && ok "内核 $rel >= 4.9" || bad "内核 $rel 误判为支持"
  else
    [[ "$want" == "no" ]] && ok "内核 $rel < 4.9" || bad "内核 $rel 误判为不支持"
  fi
}
bbr_case "3.10.0-1160.el7.x86_64" no
bbr_case "4.8.0" no
bbr_case "4.9.0" yes
bbr_case "4.20.0-1" yes
bbr_case "5.10.0-28-amd64" yes
bbr_case "6.1.0" yes

# ── 队列与缓冲自适应 ──────────────────────────────────────
[[ "$(bbr_choose_qdisc fq fq_codel pfifo_fast)" == "fq" ]] && ok "队列优先 fq" || bad "队列未优先 fq"
[[ "$(bbr_choose_qdisc fq_codel pfifo_fast)" == "fq_codel" ]] && ok "无 fq 时回退 fq_codel" || bad "队列回退错误"
[[ "$(bbr_choose_qdisc pfifo_fast)" == "pfifo_fast" ]] && ok "仅 pfifo_fast 时正确选择" || bad "阈值选择错误"
[[ "$(bbr_choose_qdisc)" == "pfifo_fast" ]] && ok "空列表回退 pfifo_fast" || bad "空列表处理错误"

[[ "$(bbr_buffer_max_kb 512)" == "16384" ]] && ok "512MB -> 16MB 缓冲" || bad "小内存缓冲错误"
[[ "$(bbr_buffer_max_kb 2048)" == "32768" ]] && ok "2GB -> 32MB 缓冲" || bad "中内存缓冲错误"
[[ "$(bbr_buffer_max_kb 8192)" == "65536" ]] && ok "8GB -> 64MB 缓冲" || bad "大内存缓冲错误"
[[ "$(bbr_buffer_max_kb 0)" == "16384" ]] && ok "内存未知时保守 16MB" || bad "未知内存处理错误"

body="$(bbr_sysctl_body 32768 fq)"
for needle in "net.core.default_qdisc = fq" "net.ipv4.tcp_congestion_control = bbr" \
              "net.core.rmem_max = 33554432" "net.ipv4.tcp_rmem = 4096 87380 33554432" \
              "net.ipv4.tcp_slow_start_after_idle = 0"; do
  [[ "$body" == *"$needle"* ]] && ok "BBR 配置包含: $needle" || bad "BBR 配置缺少: $needle"
done
body="$(bbr_sysctl_body 16384 fq_codel)"
[[ "$body" == *"default_qdisc = fq_codel"* ]] && ok "队列算法可自适应为 fq_codel" || bad "fq_codel 未写入"
# 队列设置失败时调用方可能传入 unknown；持久化文件不能写入非法值
body="$(bbr_sysctl_body 16384 unknown)"
[[ "$body" == *"default_qdisc = fq"* ]] && ok "非法队列回落 fq" || bad "非法队列未回落，开机 sysctl 会报错"
body="$(bbr_sysctl_body bogus fq)"
[[ "$body" == *"rmem_max = 33554432"* ]] && ok "非法缓冲参数回落默认 32MB" || bad "非法缓冲参数未校验"

# ── 安全基线内容 ──────────────────────────────────────────
sec="$(security_sysctl_body)"
for needle in "net.ipv4.tcp_syncookies = 1" "net.ipv4.conf.all.rp_filter = 2" \
              "net.ipv4.conf.all.accept_redirects = 0" "kernel.dmesg_restrict = 1" \
              "fs.protected_symlinks = 1" "kernel.kptr_restrict = 2"; do
  [[ "$sec" == *"$needle"* ]] && ok "安全基线包含: $needle" || bad "安全基线缺少: $needle"
done
[[ "$sec" == *"rp_filter = 2"* ]] && ok "rp_filter 使用宽松模式，兼容多线/CDN" || bad "rp_filter 可能误杀非对称路由"

# ── 严格模式基线（生产部署自动启用，--strict 可强制）────────
sec_strict="$(security_sysctl_body 1)"
for needle in "net.ipv4.conf.all.secure_redirects = 0" "net.ipv4.conf.default.secure_redirects = 0" \
              "net.ipv4.tcp_rfc1337 = 1" "kernel.randomize_va_space = 2" "fs.suid_dumpable = 0" \
              "net.ipv4.tcp_syn_retries = 2" "net.ipv4.tcp_synack_retries = 2" \
              "net.ipv4.tcp_max_syn_backlog = 4096" "net.core.somaxconn = 4096" \
              "net.core.netdev_max_backlog = 5000" "net.ipv4.tcp_fin_timeout = 30" \
              "net.ipv4.conf.all.arp_ignore = 1" "net.ipv4.conf.default.arp_ignore = 1" \
              "net.ipv4.conf.all.arp_announce = 2" "net.ipv4.conf.default.arp_announce = 2" \
              "net.ipv4.conf.all.proxy_arp = 0" "net.ipv4.conf.default.proxy_arp = 0" \
              "fs.protected_fifos = 2" "fs.protected_regular = 2" \
              "kernel.yama.ptrace_scope = 1" "kernel.perf_event_paranoid = 3" \
              "vm.mmap_min_addr = 65536" "kernel.unprivileged_bpf_disabled = 1" \
              "net.ipv4.tcp_challenge_ack_limit = 1000" "net.core.bpf_jit_harden = 2" \
              "vm.unprivileged_userfaultfd = 0" \
              "net.ipv4.conf.default.accept_local = 0" \
              "net.ipv4.conf.default.log_martians = 1" \
              "net.ipv4.conf.all.shared_media = 0" "net.ipv4.conf.default.shared_media = 0" \
              "net.ipv4.conf.all.arp_accept = 0" "net.ipv4.conf.default.arp_accept = 0" \
              "net.ipv6.conf.all.log_martians = 1" "net.ipv6.conf.default.log_martians = 1" \
              "dev.tty.ldisc_autoload = 0" "dev.tty.legacy_tiocsti = 0" \
              "kernel.sysrq = 0" "kernel.kexec_load_disabled = 1" \
              "kernel.io_uring_disabled = 1" "kernel.core_pattern = /dev/null"; do
  [[ "$sec_strict" == *"$needle"* ]] && ok "严格 DDoS/CC 网络基线包含: $needle" || bad "严格 DDoS/CC 网络基线缺少: $needle"
done
if [[ "$sec" == *"kernel.randomize_va_space"* ]]; then
  bad "非严格基线不应包含严格项"
else
  ok "非严格基线保持原有低风险项"
fi

# ── 生产环境自动识别 ─────────────────────────────────────
security_env_detect
case "$SEC_ENV_PROFILE" in
  host|vm|container) ok "环境识别结果合法: $SEC_ENV_PROFILE/$SEC_ENV_VIRT" ;;
  *) bad "环境识别结果非法: ${SEC_ENV_PROFILE:-空}" ;;
esac
[[ "$SEC_ENV_DEPLOYED" =~ ^[01]$ ]] \
  && ok "已部署标记为布尔值" || bad "已部署标记异常: ${SEC_ENV_DEPLOYED:-空}"

# fail2ban jail 必须使用 SSH 实际端口：写死 `port = ssh` 时自定义端口不受保护，
# 反而封禁 22 端口。这里直接调用渲染函数验证端口被写入。
f2b_body="$(security_fail2ban_body 2222)"
[[ "$f2b_body" == *"port = 2222"* ]] \
  && ok "fail2ban jail 使用自定义 SSH 端口" || bad "fail2ban jail 未写入实际 SSH 端口"
if [[ "$f2b_body" == *"port = ssh"* ]]; then
  bad "fail2ban jail 仍写死 port = ssh（自定义端口不受保护）"
else
  ok "fail2ban jail 不再写死 ssh 服务名"
fi
[[ "$f2b_body" == *"usedns = no"* ]] \
  && ok "fail2ban jail 禁用反向 DNS 解析防误封/绕过" || bad "fail2ban jail 未禁用反向 DNS 解析"
[[ "$f2b_body" == *"ignoreip = 127.0.0.1/8 ::1"* ]] \
  && ok "fail2ban jail 显式放行本机防自封" || bad "fail2ban jail 缺少本机放行"
has lib/security.sh 'jail.d/nextpanel.local' \
  && ok "fail2ban 默认 jail 使用 nextpanel.local" || bad "fail2ban 默认 jail 仍为旧品牌路径"
has lib/security.sh 'legacy_jail="/etc/fail2ban/jail.d/easypanel.local"' \
  && ok "fail2ban 升级时清理旧 jail" || bad "缺少旧 fail2ban jail 清理逻辑"
has lib/security.sh 'permitemptypasswords' \
  && ok "安全体检审计 SSH 空密码登录风险" || bad "未审计 SSH PermitEmptyPasswords"
has lib/security.sh 'SSH 允许空密码登录' \
  && ok "空密码登录风险有明确告警" || bad "空密码风险告警缺失"
has lib/security.sh 'permituserenvironment' \
  && ok "安全体检审计 SSH PermitUserEnvironment 风险" || bad "未审计 SSH PermitUserEnvironment"
has lib/security.sh 'SSH 允许用户环境配置' \
  && ok "用户环境变量注入风险有明确告警" || bad "用户环境风险告警缺失"
has lib/security.sh 'permittunnel' \
  && ok "安全体检审计 SSH PermitTunnel 风险" || bad "未审计 SSH PermitTunnel"
has lib/security.sh 'SSH 允许隧道转发' \
  && ok "SSH 隧道转发风险有明确告警" || bad "隧道转发风险告警缺失"
has lib/security.sh 'gatewayports' \
  && ok "安全体检审计 SSH GatewayPorts 风险" || bad "未审计 SSH GatewayPorts"
has lib/security.sh 'SSH GatewayPorts' \
  && ok "GatewayPorts 暴露转发端口风险有明确告警" || bad "GatewayPorts 风险告警缺失"
has lib/security.sh 'x11forwarding' \
  && ok "安全体检审计 SSH X11Forwarding 风险" || bad "未审计 SSH X11Forwarding"
has lib/security.sh 'SSH 开启 X11 转发' \
  && ok "X11 转发风险有明确告警" || bad "X11 转发风险告警缺失"
has lib/security.sh 'maxauthtries' \
  && ok "安全体检审计 SSH MaxAuthTries 风险" || bad "未审计 SSH MaxAuthTries"
has lib/security.sh 'SSH MaxAuthTries' \
  && ok "MaxAuthTries 过大风险有明确告警" || bad "MaxAuthTries 风险告警缺失"
has lib/security.sh 'kbdinteractiveauthentication' \
  && ok "安全体检审计 SSH KbdInteractiveAuthentication 风险" || bad "未审计 SSH KbdInteractiveAuthentication"
has lib/security.sh 'SSH 开启键盘交互认证' \
  && ok "键盘交互认证风险有明确告警" || bad "键盘交互认证风险告警缺失"
has lib/security.sh 'allowagentforwarding' \
  && ok "安全体检审计 SSH AllowAgentForwarding 风险" || bad "未审计 SSH AllowAgentForwarding"
has lib/security.sh 'SSH 开启 Agent 转发' \
  && ok "Agent 转发风险有明确告警" || bad "Agent 转发风险告警缺失"
has lib/security.sh 'hostbasedauthentication' \
  && ok "安全体检审计 SSH HostbasedAuthentication 风险" || bad "未审计 SSH HostbasedAuthentication"
has lib/security.sh 'SSH 开启 HostbasedAuthentication' \
  && ok "HostbasedAuthentication 风险有明确告警" || bad "HostbasedAuthentication 风险告警缺失"
has lib/security.sh 'ignorerhosts' \
  && ok "安全体检审计 SSH IgnoreRhosts 风险" || bad "未审计 SSH IgnoreRhosts"
has lib/security.sh 'SSH IgnoreRhosts 已关闭' \
  && ok "IgnoreRhosts 关闭风险有明确告警" || bad "IgnoreRhosts 风险告警缺失"
has lib/security.sh 'maxsessions' \
  && ok "安全体检审计 SSH MaxSessions 风险" || bad "未审计 SSH MaxSessions"
has lib/security.sh 'SSH MaxSessions' \
  && ok "MaxSessions 过大风险有明确告警" || bad "MaxSessions 风险告警缺失"

# ── status 只读 & JSON 结构 ───────────────────────────────
out="$("$ROOT/security.sh" --check --json 2>/dev/null)"
if [[ -n "$out" ]] && grep -q '"warnings"' <<<"$out"; then
  ok "security --check --json 有输出"
else
  bad "security --check --json 输出异常"
fi

if command -v python3 >/dev/null 2>&1; then
  if python3 - "$out" <<'PY'
import json, sys
d = json.loads(sys.argv[1])
for k in ("env", "strict", "bbr_supported", "cc", "qdisc", "kernel", "sysctl_baseline", "fail2ban", "firewall", "warnings", "ssh_empty_passwords", "ssh_user_env", "ssh_permit_tunnel", "ssh_gateway_ports", "ssh_x11_forwarding", "ssh_max_auth_tries", "ssh_kbd_interactive", "ssh_agent_forwarding", "ssh_hostbased_auth", "ssh_ignore_rhosts", "ssh_max_sessions"):
    assert k in d, k
assert isinstance(d["warnings"], list)
assert isinstance(d["strict"], bool)
assert d["env"]["profile"] in ("host", "vm", "container")
assert isinstance(d["env"]["deployed"], bool)
PY
  then ok "安全检查 JSON 结构合法"; else bad "安全检查 JSON 结构非法"; fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过 JSON 结构校验\n'
fi

if [[ -e "$SECURITY_SYSCTL_FILE" || -e "$BBR_SYSCTL_FILE" || -e "$BBR_PREV_FILE" ]]; then
  bad "--check 不应写系统配置"
else
  ok "--check 保持只读"
fi

# ── 接线 ─────────────────────────────────────────────────
has install.sh 'bbr_detect' && ok "install.sh 使用 BBR 自动检测" || bad "install.sh 未接入 BBR 检测"
has install.sh 'bbr_optimize' && ok "install.sh 使用 BBR 自动优化" || bad "install.sh 未接入 BBR 优化"
has install.sh 'security_apply' && ok "install.sh 支持安全基线" || bad "install.sh 未接入安全基线"
has np.sh 'security)' && ok "np.sh 提供 security 子命令" || bad "np.sh 缺少 security 子命令"
has np.sh 'security.json' && ok "np.sh status 聚合安全状态" || bad "np.sh 未聚合安全状态"
has Makefile 'security-apply' && ok "Makefile 提供安全目标" || bad "Makefile 缺少安全目标"
grep -Fq 'BBR 优化失败（内核支持但写入未生效）' "$ROOT/lib/security.sh" \
  && ok "security --apply 内核支持但 BBR 写入失败计入失败项" \
  || bad "BBR 写入失败仍报一键加固成功（退出 0）"
grep -Fq '写入安全状态' "$ROOT/lib/security.sh" \
  && ok "security --apply 状态文件写入失败有告警" \
  || bad "安全状态写失败被静默忽略，后续巡检读到陈旧状态"
has README.md 'security.sh' && ok "README 已记录安全入口" || bad "README 未记录安全入口"

if "$ROOT/security.sh" --nope >/dev/null 2>&1; then
  bad "未知参数未报错"
else
  ok "未知参数正确报错"
fi
if "$ROOT/security.sh" --firewall >/dev/null 2>&1; then
  bad "--firewall 未要求 --apply"
else
  ok "--firewall 必须与 --apply 同用"
fi
if "$ROOT/security.sh" --revert >/dev/null 2>&1; then
  bad "--revert 未要求 --bbr"
else
  ok "--revert 必须与 --bbr 同用"
fi

# 严格模式开关在只读体检下也应被接受（不影响系统）
# 注意：--json 的退出码与文本体检一致（SSH 风险时返回 1），因此这里以是否
# 输出 JSON 判断「参数被识别」，不能以退出码 0 判断。
if [[ "$("$ROOT/security.sh" --check --json --no-strict 2>/dev/null || true)" == \{* ]]; then
  ok "--no-strict 可关闭严格模式"
else
  bad "--no-strict 不被识别"
fi
if [[ "$("$ROOT/security.sh" --check --json --strict 2>/dev/null || true)" == \{* ]]; then
  ok "--strict 可强制严格模式"
else
  bad "--strict 不被识别"
fi
if [[ "$("$ROOT/security.sh" --check --json --preset strict 2>/dev/null || true)" == *'"strict":true'* ]]; then
  ok "--preset strict 一键严格防御预设生效"
else
  bad "--preset strict 未被识别或未强制严格模式"
fi
if "$ROOT/security.sh" --preset turbo >/dev/null 2>&1; then
  bad "--preset 未知档位未报错"
else
  ok "--preset 未知档位正确报错"
fi
has Makefile 'security-preset:' && ok "Makefile 提供 security-preset 一键严格防御入口" || bad "Makefile 缺少 security-preset 入口"
grep -Fq 'return "$risky"' "$ROOT/lib/security.sh" \
  && ok "--check --json 与文本体检退出码一致（SSH 风险返回 1）" \
  || bad "--check --json 恒返回 0，监控无法发现 SSH 风险"

grep -Fq 'ufw 启用失败' "$ROOT/lib/security.sh" \
  && ok "ufw 启用失败不再虚报成功" || bad "ufw 启用失败仍会报已启用"
grep -Fq 'firewalld 放行部分端口失败' "$ROOT/lib/security.sh" \
  && ok "firewalld 放行失败不再虚报成功" || bad "firewalld 失败仍会报已放行"
grep -Fq 'ufw 放行部分端口失败' "$ROOT/lib/security.sh" \
  && ok "ufw 逐端口放行失败不再虚报成功" || bad "ufw 部分端口失败仍报已放行"
grep -Fq '未找到优化前参数记录' "$ROOT/lib/bbr.sh" \
  && ok "BBR 无记录回滚不再虚报「已回滚」" || bad "从未优化也报 BBR 已回滚"

# 监控契约：--check --json 必须是合法 JSON。
# --check 在发现 SSH 风险时按契约返回非零退出码，不能把退出码误判为 JSON 非法；
# 先捕获输出（忽略风险退出码），再单独校验 JSON 可解析性。
if command -v python3 >/dev/null 2>&1; then
  json_probe="$("$ROOT/security.sh" --check --json 2>/dev/null || true)"
  if [[ -n "$json_probe" ]] && printf '%s\n' "$json_probe" | python3 -m json.tool >/dev/null 2>&1; then
    ok "security --check --json 输出可被 JSON 解析"
  else
    bad "security --check --json 输出不是合法 JSON（监控会解析失败）"
  fi
fi

grep -Fq 'echo failed || echo skipped' "$ROOT/lib/security.sh" \
  && ok "安全状态文件区分 BBR 失败与内核不支持" \
  || bad "BBR 写入失败仍记 skipped，监控看不到真实失败"

grep -Fq '属于预期跳过而非失败' "$ROOT/security.sh" \
  && ok "security --bbr 在内核不支持时按跳过处理" \
  || bad "security --bbr 跳过场景返回非 0，编排会误判失败"

grep -Fq '持久化配置未能删除' "$ROOT/lib/bbr.sh" \
  && ok "BBR --revert 回读持久化文件删除结果" \
  || bad "/etc 只读时仍宣称已回滚，重启后 BBR 再次生效"

grep -Fq '部分内核参数未能恢复为优化前值' "$ROOT/lib/bbr.sh" \
  && ok "BBR --revert 回读 sysctl 恢复结果，未恢复不再宣称已回滚" \
  || bad "sysctl 恢复失败仍报已回滚，用户误以为网络参数已复原"

printf '\n----------------------------------------------\n'
printf 'PASS=%d FAIL=%d\n' "$PASS" "$FAIL"
[[ "$FAIL" -eq 0 ]] || exit 1
