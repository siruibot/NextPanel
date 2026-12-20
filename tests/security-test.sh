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

# ── 官方安全补丁自动同步（PHP / MySQL / phpMyAdmin，默认开启）──
SPTS="$ROOT/tools/security-patch-sync.sh"
if [[ -x "$SPTS" ]] && "$SPTS" --selftest >/dev/null 2>&1; then
  ok "安全补丁同步脚本 selftest 通过（版本比较/时间/官方 JSON 解析）"
else
  bad "安全补丁同步脚本 selftest 失败或不可执行"
fi

AP="$TMP/autopatch"
mkdir -p "$AP"
cat > "$AP/default.env" <<'EOF'
KANGLE_MODE=full
EOF
sp_default_status="$(NP_SECURITY_PATCH_ENV_FILE="$AP/default.env" "$SPTS" --status 2>/dev/null || true)"
if [[ "$sp_default_status" == *"已开启"* ]]; then
  ok "旧 .env 未配置时安全补丁自动同步默认开启"
else
  bad "安全补丁自动同步未做到默认开启"
fi
if [[ "$sp_default_status" == *"PHP=on MySQL=on phpMyAdmin=on"* ]]; then
  ok "默认状态三组件（PHP/MySQL/phpMyAdmin）全部开启"
else
  bad "默认组件开关状态不正确"
fi

# phpMyAdmin 本地夹具：5.2.2 -> 官方 5.2.4，校验 SHA256 与 config.inc.php 保留
mkdir -p "$AP/pma/mysql/libraries/classes"
printf '<?php // old-index\n' > "$AP/pma/mysql/index.php"
printf '<?php $cfg["secret"]="keepme";\n' > "$AP/pma/mysql/config.inc.php"
printf "<?php\nclass Version { public const VERSION = '5.2.2' . VERSION_SUFFIX; }\n" > "$AP/pma/mysql/libraries/classes/Version.php"
mkdir -p "$AP/src/phpMyAdmin-5.2.4-all-languages/libraries/classes" "$AP/src/phpMyAdmin-5.2.4-all-languages/vendor"
printf '<?php // new-index-524\n' > "$AP/src/phpMyAdmin-5.2.4-all-languages/index.php"
printf "<?php\nclass Version { public const VERSION = '5.2.4' . VERSION_SUFFIX; }\n" > "$AP/src/phpMyAdmin-5.2.4-all-languages/libraries/classes/Version.php"
printf 'vendor\n' > "$AP/src/phpMyAdmin-5.2.4-all-languages/vendor/marker.txt"
tar -czf "$AP/pma-5.2.4.tar.gz" -C "$AP/src" phpMyAdmin-5.2.4-all-languages
sha256sum "$AP/pma-5.2.4.tar.gz" | awk '{print $1"  phpMyAdmin-5.2.4-all-languages.tar.gz"}' > "$AP/pma-5.2.4.sha256"
printf '{"version":"5.2.4","releases":[{"version":"5.2.4"},{"version":"4.9.11"}]}\n' > "$AP/pma-version.json"
cat > "$AP/pma.env" <<'EOF'
KANGLE_MODE=full
SECURITY_PATCH_SYNC=1
PHP_SECURITY_SYNC=0
MYSQL_SECURITY_SYNC=0
PHPMYADMIN_SECURITY_SYNC=1
SECURITY_PATCH_SYNC_TIME=04:45
EOF
ap_pma_run() {
  env NP_SECURITY_PATCH_ENV_FILE="$AP/pma.env" NP_PMA_BASE_DIR="$AP/pma" \
    NP_PMA_VERSION_FILE="$AP/pma-version.json" \
    NP_PMA_ARCHIVE_FILE="$AP/pma-5.2.4.tar.gz" \
    NP_PMA_CHECKSUM_FILE="$AP/pma-5.2.4.sha256" \
    NP_SECURITY_PATCH_STATE_DIR="$AP/state" \
    NP_SECURITY_PATCH_STATUS_CACHE="$AP/cache/status" \
    "$SPTS" "$@"
}
if ap_pma_run --apply >/dev/null 2>&1; then
  ok "phpMyAdmin 夹具同步执行成功"
else
  bad "phpMyAdmin 夹具同步失败"
fi
[[ -f "$AP/pma/runtime/index.php" && "$(sed -n "s/.*VERSION = '\([0-9.]*\)'.*/\1/p" "$AP/pma/runtime/libraries/classes/Version.php" | head -n1)" == "5.2.4" ]] \
  && ok "phpMyAdmin 官方新版落入独立 runtime/ 目录（5.2.4）" \
  || bad "phpMyAdmin 新版未落入 runtime/ 或版本不符"
[[ -f "$AP/pma/mysql/index.php" ]] && grep -q 'old-index' "$AP/pma/mysql/index.php" \
  && ok "同步不改动 git 跟踪的内置 mysql/ 目录" \
  || bad "同步污染了内置 mysql/ 目录"
grep -q 'keepme' "$AP/pma/runtime/config.inc.php" && [[ "$(stat -c '%a' "$AP/pma/runtime/config.inc.php" 2>/dev/null)" == "600" ]] \
  && ok "phpMyAdmin 同步保留 config.inc.php 并收紧为 0600" \
  || bad "phpMyAdmin config.inc.php 丢失或权限未收紧"
grep -Fq 'PMA_STATE=updated' "$AP/cache/status" && grep -Fq 'PMA_VERSION=5.2.4' "$AP/cache/status" \
  && grep -Fq 'ENABLED=1' "$AP/cache/status" && grep -Fq 'LAST_STATE=success' "$AP/cache/status" \
  && ok "同步状态缓存记录 updated/5.2.4/success 供后台回显" \
  || bad "phpMyAdmin 同步状态缓存内容不正确"
if ap_pma_run --apply >/dev/null 2>&1 && grep -Fq 'PMA_STATE=ok' "$AP/cache/status"; then
  ok "phpMyAdmin 已是最新时幂等跳过（PMA_STATE=ok）"
else
  bad "phpMyAdmin 幂等重跑未识别为已最新"
fi

# 校验和不匹配必须失败并保留旧 runtime，不能被投毒归档覆盖
mkdir -p "$AP/src/phpMyAdmin-5.2.5-all-languages/libraries/classes"
printf '<?php // evil-525\n' > "$AP/src/phpMyAdmin-5.2.5-all-languages/index.php"
printf "<?php\nclass Version { public const VERSION = '5.2.5' . VERSION_SUFFIX; }\n" > "$AP/src/phpMyAdmin-5.2.5-all-languages/libraries/classes/Version.php"
tar -czf "$AP/pma-5.2.5.tar.gz" -C "$AP/src" phpMyAdmin-5.2.5-all-languages
printf '%064d  phpMyAdmin-5.2.5-all-languages.tar.gz\n' 0 > "$AP/pma-5.2.5.sha256"
printf '{"version":"5.2.5"}\n' > "$AP/pma-version-525.json"
if env NP_SECURITY_PATCH_ENV_FILE="$AP/pma.env" NP_PMA_BASE_DIR="$AP/pma" \
  NP_PMA_VERSION_FILE="$AP/pma-version-525.json" \
  NP_PMA_ARCHIVE_FILE="$AP/pma-5.2.5.tar.gz" \
  NP_PMA_CHECKSUM_FILE="$AP/pma-5.2.5.sha256" \
  NP_SECURITY_PATCH_STATE_DIR="$AP/state" \
  NP_SECURITY_PATCH_STATUS_CACHE="$AP/cache/status" \
  "$SPTS" --apply >/dev/null 2>&1; then
  bad "SHA256 不匹配的 phpMyAdmin 归档未被拒绝"
else
  ok "SHA256 不匹配的 phpMyAdmin 归档被拒绝（exit 非 0）"
fi
[[ "$(sed -n "s/.*VERSION = '\([0-9.]*\)'.*/\1/p" "$AP/pma/runtime/libraries/classes/Version.php" | head -n1)" == "5.2.4" ]] \
  && grep -Fq 'PMA_STATE=failed' "$AP/cache/status" \
  && ok "校验失败保留旧版 5.2.4 并记录 failed 状态" \
  || bad "校验失败后旧版 phpMyAdmin 被破坏或状态未记 failed"

# 归档包含符号链接必须整包拒绝（防借解压越界写入）
mkdir -p "$AP/src/phpMyAdmin-5.2.6-all-languages/libraries/classes"
printf '<?php // evil-link-526\n' > "$AP/src/phpMyAdmin-5.2.6-all-languages/index.php"
printf "<?php\nclass Version { public const VERSION = '5.2.6' . VERSION_SUFFIX; }\n" > "$AP/src/phpMyAdmin-5.2.6-all-languages/libraries/classes/Version.php"
ln -s /etc/passwd "$AP/src/phpMyAdmin-5.2.6-all-languages/evil-link"
tar -czf "$AP/pma-5.2.6.tar.gz" -C "$AP/src" phpMyAdmin-5.2.6-all-languages
sha256sum "$AP/pma-5.2.6.tar.gz" | awk '{print $1"  phpMyAdmin-5.2.6-all-languages.tar.gz"}' > "$AP/pma-5.2.6.sha256"
printf '{"version":"5.2.6"}\n' > "$AP/pma-version-526.json"
if env NP_SECURITY_PATCH_ENV_FILE="$AP/pma.env" NP_PMA_BASE_DIR="$AP/pma" \
  NP_PMA_VERSION_FILE="$AP/pma-version-526.json" \
  NP_PMA_ARCHIVE_FILE="$AP/pma-5.2.6.tar.gz" \
  NP_PMA_CHECKSUM_FILE="$AP/pma-5.2.6.sha256" \
  NP_SECURITY_PATCH_STATE_DIR="$AP/state" \
  NP_SECURITY_PATCH_STATUS_CACHE="$AP/cache/status" \
  "$SPTS" --apply >/dev/null 2>&1; then
  bad "含符号链接的 phpMyAdmin 归档未被拒绝"
else
  ok "含符号链接的 phpMyAdmin 归档被拒绝（exit 非 0）"
fi
[[ "$(sed -n "s/.*VERSION = '\([0-9.]*\)'.*/\1/p" "$AP/pma/runtime/libraries/classes/Version.php" | head -n1)" == "5.2.4" ]] \
  && grep -Fq 'PMA_MESSAGE=phpMyAdmin 归档包含链接或特殊文件，已拒绝' "$AP/cache/status" \
  && ok "链接归档拒绝后保留旧版 5.2.4 并记录明确原因" \
  || bad "链接归档拒绝后旧版被破坏或状态消息缺失"

# 大归档/首条符号链接：清单输出远超管道缓冲区，验证 pipefail 下不会因 grep -q
# 提前退出触发 tar SIGPIPE（返回 141）而把链接归档误判为安全放行。
mkdir -p "$AP/src/phpMyAdmin-5.2.7-all-languages/libraries/classes" "$AP/src/phpMyAdmin-5.2.7-all-languages/pad"
printf '<?php // link-527\n' > "$AP/src/phpMyAdmin-5.2.7-all-languages/index.php"
printf "<?php\nclass Version { public const VERSION = '5.2.7' . VERSION_SUFFIX; }\n" > "$AP/src/phpMyAdmin-5.2.7-all-languages/libraries/classes/Version.php"
ln -s /etc/passwd "$AP/src/phpMyAdmin-5.2.7-all-languages/evil-link-first"
longname="$(printf 'a%.0s' {1..130})"
i=0
while (( i < 800 )); do
  printf 'x' > "$AP/src/phpMyAdmin-5.2.7-all-languages/pad/${longname}_${i}.txt"
  (( i++ ))
done
# 先写入符号链接成员再追加其余文件，确保链接位于 tar 清单首行
tar -cf "$AP/pma-5.2.7.tar" -C "$AP/src" phpMyAdmin-5.2.7-all-languages/evil-link-first
tar -rf "$AP/pma-5.2.7.tar" -C "$AP/src" \
  phpMyAdmin-5.2.7-all-languages/index.php \
  phpMyAdmin-5.2.7-all-languages/libraries \
  phpMyAdmin-5.2.7-all-languages/pad
gzip -cf "$AP/pma-5.2.7.tar" > "$AP/pma-5.2.7.tar.gz"
rm -f "$AP/pma-5.2.7.tar"
sha256sum "$AP/pma-5.2.7.tar.gz" | awk '{print $1"  phpMyAdmin-5.2.7-all-languages.tar.gz"}' > "$AP/pma-5.2.7.sha256"
printf '{"version":"5.2.7"}\n' > "$AP/pma-version-527.json"
if env NP_SECURITY_PATCH_ENV_FILE="$AP/pma.env" NP_PMA_BASE_DIR="$AP/pma" \
  NP_PMA_VERSION_FILE="$AP/pma-version-527.json" \
  NP_PMA_ARCHIVE_FILE="$AP/pma-5.2.7.tar.gz" \
  NP_PMA_CHECKSUM_FILE="$AP/pma-5.2.7.sha256" \
  NP_SECURITY_PATCH_STATE_DIR="$AP/state" \
  NP_SECURITY_PATCH_STATUS_CACHE="$AP/cache/status" \
  "$SPTS" --apply >/dev/null 2>&1; then
  bad "大归档首条符号链接未被拒绝（pipefail SIGPIPE 漏判）"
else
  ok "大归档首条符号链接仍被拒绝（pipefail SIGPIPE 不再漏判）"
fi
[[ "$(sed -n "s/.*VERSION = '\([0-9.]*\)'.*/\1/p" "$AP/pma/runtime/libraries/classes/Version.php" | head -n1)" == "5.2.4" ]] \
  && grep -Fq 'PMA_MESSAGE=phpMyAdmin 归档包含链接或特殊文件，已拒绝' "$AP/cache/status" \
  && ok "大归档链接拒绝后旧版 5.2.4 与状态消息保持不变" \
  || bad "大归档链接拒绝后旧版被破坏或状态消息缺失"

# 运行目录损坏（缺失 Version.php）时下次同步应自动回退内置基线并重建修复
rm -f "$AP/pma/runtime/libraries/classes/Version.php"
if env NP_SECURITY_PATCH_ENV_FILE="$AP/pma.env" NP_PMA_BASE_DIR="$AP/pma" \
  NP_PMA_VERSION_FILE="$AP/pma-version.json" \
  NP_PMA_ARCHIVE_FILE="$AP/pma-5.2.4.tar.gz" \
  NP_PMA_CHECKSUM_FILE="$AP/pma-5.2.4.sha256" \
  NP_SECURITY_PATCH_STATE_DIR="$AP/state" \
  NP_SECURITY_PATCH_STATUS_CACHE="$AP/cache/status" \
  "$SPTS" --apply >/dev/null 2>&1; then
  ok "phpMyAdmin 运行目录损坏后同步可自动重建修复"
else
  bad "phpMyAdmin 运行目录损坏后同步未能自愈"
fi
[[ "$(sed -n "s/.*VERSION = '\([0-9.]*\)'.*/\1/p" "$AP/pma/runtime/libraries/classes/Version.php" 2>/dev/null | head -n1)" == "5.2.4" ]] \
  && grep -Fq 'PMA_MESSAGE=phpMyAdmin 运行目录已重建修复：' "$AP/cache/status" \
  && ok "自愈后恢复完整 5.2.4 运行目录并记录重建修复状态" \
  || bad "自愈后运行目录仍不完整或状态未记录"

# 一键开关：写 .env 四键 + 安装/移除 cron + 状态缓存
cat > "$AP/toggle.env" <<'EOF'
KANGLE_MODE=full
SECURITY_PATCH_SYNC=1
SECURITY_PATCH_SYNC_TIME=04:45
PHP_SECURITY_SYNC=1
MYSQL_SECURITY_SYNC=1
PHPMYADMIN_SECURITY_SYNC=1
EOF
ap_toggle_run() {
  env NP_SECURITY_PATCH_ENV_FILE="$AP/toggle.env" \
    NP_SECURITY_PATCH_STATE_DIR="$AP/toggle-state" \
    NP_SECURITY_PATCH_STATUS_CACHE="$AP/toggle-cache/status" \
    NP_SECURITY_PATCH_CRON_FILE="$AP/cron/nextpanel-security-patch" \
    NP_SECURITY_PATCH_SYSTEMD_DIR="$AP/systemd" \
    NP_SECURITY_PATCH_FORCE_CRON=1 \
    NP_SECURITY_PATCH_SKIP_CRON_CHECK=1 \
    NP_SECURITY_PATCH_ALLOW_NONROOT=1 \
    "$SPTS" "$@"
}
if ap_toggle_run --set-enabled 0 >/dev/null 2>&1 && grep -Fxq 'SECURITY_PATCH_SYNC=0' "$AP/toggle.env" \
  && grep -Fxq 'PHP_SECURITY_SYNC=0' "$AP/toggle.env" \
  && grep -Fxq 'MYSQL_SECURITY_SYNC=0' "$AP/toggle.env" \
  && grep -Fxq 'PHPMYADMIN_SECURITY_SYNC=0' "$AP/toggle.env" \
  && grep -Fq 'ENABLED=0' "$AP/toggle-cache/status"; then
  ok "一键关闭写入 .env 四开关为 0 并同步状态缓存"
else
  bad "一键关闭未正确写入 .env / 状态缓存"
fi
if ap_toggle_run --set-enabled 1 >/dev/null 2>&1 \
  && grep -Fxq 'SECURITY_PATCH_SYNC=1' "$AP/toggle.env" \
  && grep -Fxq 'MYSQL_SECURITY_SYNC=1' "$AP/toggle.env" \
  && [[ "$(grep -c '^SECURITY_PATCH_SYNC=' "$AP/toggle.env")" == "1" ]] \
  && [[ "$(grep -c '^PHP_SECURITY_SYNC=' "$AP/toggle.env")" == "1" ]] \
  && [[ "$(stat -c '%a' "$AP/toggle.env" 2>/dev/null)" == "600" ]] \
  && grep -Fxq 'SECURITY_PATCH_SYNC_TIME=04:45' "$AP/toggle.env" \
  && grep -Fxq 'KANGLE_MODE=full' "$AP/toggle.env" \
  && grep -Fq '45 04 * * * root' "$AP/cron/nextpanel-security-patch" \
  && grep -Fq -- '--apply --quiet' "$AP/cron/nextpanel-security-patch" \
  && grep -Fq 'SCHEDULE=cron' "$AP/toggle-cache/status"; then
  ok "一键开启原子写入 .env=1（单键无重复/权限 600/保留其它配置）并安装每日 04:45 cron 调度"
else
  bad "一键开启未正确写入 .env / 安装 cron 调度"
fi
sp_toggle_status="$(ap_toggle_run --status 2>/dev/null || true)"
if [[ "$sp_toggle_status" == *"自动安全补丁同步: 已开启"* ]]; then
  ok "--status 正确回显已开启"
else
  bad "--status 未回显已开启"
fi
sp_toggle_json="$(ap_toggle_run --status-json 2>/dev/null || true)"
if [[ "$sp_toggle_json" == *'"enabled":true'* ]]; then
  ok "--status-json 输出合法启用状态"
else
  bad "--status-json 输出异常"
fi
if ap_toggle_run --remove-schedule >/dev/null 2>&1 && [[ ! -e "$AP/cron/nextpanel-security-patch" ]]; then
  ok "--remove-schedule 正确移除 cron 调度"
else
  bad "--remove-schedule 未移除调度文件"
fi

# 开关调度失败必须回滚 .env，避免界面已切换但定时任务未生效的半状态
cat > "$AP/rollback.env" <<'EOF'
KANGLE_MODE=full
SECURITY_PATCH_SYNC=0
SECURITY_PATCH_SYNC_TIME=04:45
PHP_SECURITY_SYNC=0
MYSQL_SECURITY_SYNC=0
PHPMYADMIN_SECURITY_SYNC=0
EOF
if env NP_SECURITY_PATCH_ENV_FILE="$AP/rollback.env" \
  NP_SECURITY_PATCH_STATE_DIR="$AP/rollback-state" \
  NP_SECURITY_PATCH_STATUS_CACHE="$AP/rollback-cache/status" \
  NP_SECURITY_PATCH_CRON_FILE="/proc/np-invalid/nextpanel-security-patch" \
  NP_SECURITY_PATCH_SYSTEMD_DIR="$AP/rollback-systemd" \
  NP_SECURITY_PATCH_FORCE_CRON=1 \
  NP_SECURITY_PATCH_SKIP_CRON_CHECK=1 \
  NP_SECURITY_PATCH_ALLOW_NONROOT=1 \
  "$SPTS" --set-enabled 1 >/dev/null 2>&1; then
  bad "调度安装失败时未返回非零"
else
  ok "调度安装失败时 --set-enabled 1 返回非零"
fi
if grep -Fxq 'SECURITY_PATCH_SYNC=0' "$AP/rollback.env" \
  && grep -Fxq 'PHP_SECURITY_SYNC=0' "$AP/rollback.env" \
  && grep -Fxq 'MYSQL_SECURITY_SYNC=0' "$AP/rollback.env" \
  && grep -Fxq 'PHPMYADMIN_SECURITY_SYNC=0' "$AP/rollback.env" \
  && grep -Fq 'ENABLED=0' "$AP/rollback-cache/status"; then
  ok "调度失败后 .env 四开关与状态缓存完整回滚为关闭"
else
  bad "调度失败后 .env 或状态缓存未回滚，出现半状态"
fi

# 安装/升级/巡检/卸载接线（默认开启）
grep -Fq 'SECURITY_PATCH_SYNC_ON=1' "$ROOT/install.sh" \
  && grep -Fq 'tools/security-patch-sync.sh --install-schedule' "$ROOT/install.sh" \
  && ok "install.sh 默认开启并安装安全补丁同步调度" \
  || bad "install.sh 缺少默认安全补丁调度接线"
grep -Fq 'tools/security-patch-sync.sh --install-schedule' "$ROOT/upgrade.sh" \
  && grep -Fq 'tools/security-patch-sync.sh" --install-schedule' "$ROOT/np.sh" \
  && grep -Fq 'nextpanel-security-patch.timer' "$ROOT/uninstall.sh" \
  && ok "upgrade.sh / np.sh / uninstall.sh 均接线安全补丁调度" \
  || bad "升级/巡检/卸载脚本缺少安全补丁调度接线"
grep -Fq 'SECURITY_PATCH_SYNC=1' "$ROOT/.env.example" \
  && grep -Fq 'MYSQL_SECURITY_SYNC=1' "$ROOT/.env.example" \
  && grep -Fq 'PHPMYADMIN_SECURITY_SYNC=1' "$ROOT/.env.example" \
  && ok ".env.example 默认开启 PHP/MySQL/phpMyAdmin 安全补丁同步" \
  || bad ".env.example 未默认开启三项安全补丁同步"

printf '\n----------------------------------------------\n'
printf 'PASS=%d FAIL=%d\n' "$PASS" "$FAIL"
[[ "$FAIL" -eq 0 ]] || exit 1
