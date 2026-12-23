#!/usr/bin/env bash
#
# dns.sh — 系统 / 容器 DNS 统一管理（重构版）
#
# 设计目标：
#   - 默认不修改；一旦修改即锁定（chattr +i，不支持时降级为守护进程 enforce）
#   - 先写各管理者的权威配置（systemd-resolved / NetworkManager / ifcfg / ifupdown /
#     SUSE wicked / cloud-init），再落静态 /etc/resolv.conf
#   - IPv4 / IPv6 双栈：--family=auto 时仅在本机具备全局 IPv6 才追加 IPv6 服务器
#   - systemd-resolved 环境下可选 DNS-over-TLS（opportunistic / yes）
#   - 所有写入原子化（临时文件 + rename）、幂等（内容未变不重启服务）
#   - fail-closed：备份清单可完整回滚（文件 / 符号链接 / 原本不存在三种状态）
#
# 用法：
#   ./dns.sh                                  交互式
#   ./dns.sh --set=alidns                     切换到预设
#   ./dns.sh --set=custom --servers="1.1.1.1,2606:4700:4700::1111"
#   ./dns.sh --set=alidns --family=4          仅 IPv4
#   ./dns.sh --set=cloudflare --dot=yes       resolved + 强制 DoT
#   ./dns.sh --status [--json]                查看状态
#   ./dns.sh --test[=example.com]             逐个服务器探测解析
#   ./dns.sh --doctor                         兼容性与健康体检
#   ./dns.sh --list                           列出预设
#   ./dns.sh --unlock                         解锁（不改内容）
#   ./dns.sh --restore                        完整还原到修改前
#   ./dns.sh --ensure-guard                   自愈：按历史配置重建守护并由 np.sh reconcile 定期调用
#   ./dns.sh --no-restart                     不重启 docker（供 install.sh 调用）
#   ./dns.sh --yes                            非交互
#
set -uo pipefail

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

LOG_TAG="dns"
# shellcheck source=/dev/null
source "$PROJECT_DIR/lib/common.sh" 2>/dev/null || {
  echo "[error] 无法加载 lib/common.sh" >&2; exit 1;
}
# shellcheck source=lib/dns.sh
source "$PROJECT_DIR/lib/dns.sh"

RESOLV="/etc/resolv.conf"
GUARD_BIN="/usr/local/sbin/nextpanel-dns-guard.sh"
GUARD_LOG="/var/log/nextpanel-dns-guard.log"
GUARD_SERVICE="/etc/systemd/system/nextpanel-dns-guard.service"
GUARD_TIMER="/etc/systemd/system/nextpanel-dns-guard.timer"
GUARD_CRON="/etc/cron.d/nextpanel-dns-guard"
RESOLVED_CONF="/etc/systemd/resolved.conf.d/99-nextpanel-dns.conf"
IFUPDOWN_CONF="/etc/network/interfaces.d/99-nextpanel-dns"
CLOUDINIT_CONF="/etc/cloud/cloud.cfg.d/99-nextpanel-dns.cfg"
# 3.2.x 及更早版本的旧命名：升级后保留清理，避免旧守护与新守护重复触发。
LEGACY_GUARD_BIN="/usr/local/sbin/kangle-dns-guard.sh"
LEGACY_GUARD_SERVICE="/etc/systemd/system/kangle-dns-guard.service"
LEGACY_GUARD_TIMER="/etc/systemd/system/kangle-dns-guard.timer"
LEGACY_GUARD_CRON="/etc/cron.d/kangle-dns-guard"
LEGACY_RESOLVED_CONF="/etc/systemd/resolved.conf.d/99-kangle-dns.conf"
LEGACY_IFUPDOWN_CONF="/etc/network/interfaces.d/99-kangle-dns"
LEGACY_CLOUDINIT_CONF="/etc/cloud/cloud.cfg.d/99-kangle-dns.cfg"
STATE_FILE="$STATE_DIR/dns.state"
HTTP_PROBE_DOMAIN="mirrors.aliyun.com"

# ───────────────────────── 参数解析 ─────────────────────────
SET_NAME=""
SERVERS=""
DO_STATUS=0
DO_UNLOCK=0
DO_RESTORE=0
DO_TEST=0
DO_DOCTOR=0
DO_LIST=0
DO_ENSURE_GUARD=0
NO_RESTART=0
JSON=0
FAMILY="auto"      # auto|4|6|both
DOT="opportunistic"
TEST_DOMAIN=""
for a in "$@"; do
  case "$a" in
    --set=*)       SET_NAME="${a#*=}" ;;
    --servers=*)   SERVERS="${a#*=}" ;;
    --family=*)    FAMILY="${a#*=}" ;;
    --dot=*)       DOT="${a#*=}" ;;
    --status)      DO_STATUS=1 ;;
    --unlock)      DO_UNLOCK=1 ;;
    --restore)     DO_RESTORE=1 ;;
    --test)        DO_TEST=1 ;;
    --test=*)      DO_TEST=1; TEST_DOMAIN="${a#*=}" ;;
    --doctor)      DO_DOCTOR=1 ;;
    --list)        DO_LIST=1 ;;
    --ensure-guard) DO_ENSURE_GUARD=1 ;;
    --json)        JSON=1 ;;
    --no-restart)  NO_RESTART=1 ;;
    --yes|-y)      ASSUME_YES=1 ;;
    -h|--help)     help_header "$0"; exit 0 ;;
    *) die "未知参数: $a（可用 --help 查看全部参数）" ;;
  esac
done

case "$FAMILY" in auto|4|6|both) ;; *) die "--family 只支持 auto|4|6|both" ;; esac
case "$DOT" in no|opportunistic|yes) ;; *) die "--dot 只支持 no|opportunistic|yes" ;; esac

[[ "$DO_STATUS$DO_TEST$DO_DOCTOR$DO_LIST" == "0000" ]] && require_root
[[ "$DO_UNLOCK$DO_RESTORE" != "00" ]] && require_root

# ───────────────────────── 状态 / 体检 ─────────────────────────
detect_managers() {
  DNS_MGR_RESOLVED=0; DNS_MGR_NM=0; DNS_MGR_NETPLAN=0
  DNS_MGR_IFCFG=0; DNS_MGR_IFUPDOWN=0; DNS_MGR_SUSE=0; DNS_MGR_CLOUDINIT=0
  need_cmd systemctl && systemctl is-active --quiet systemd-resolved 2>/dev/null && DNS_MGR_RESOLVED=1
  need_cmd systemctl && systemctl is-active --quiet NetworkManager 2>/dev/null && DNS_MGR_NM=1
  compgen -G "/etc/netplan/*.yaml" >/dev/null 2>&1 && DNS_MGR_NETPLAN=1
  compgen -G "/etc/sysconfig/network-scripts/ifcfg-*" >/dev/null 2>&1 && DNS_MGR_IFCFG=1
  [[ -f /etc/network/interfaces ]] && DNS_MGR_IFUPDOWN=1
  [[ -f /etc/sysconfig/network/config ]] && DNS_MGR_SUSE=1
  [[ -d /etc/cloud/cloud.cfg.d ]] && DNS_MGR_CLOUDINIT=1
}

current_servers() {
  awk '/^[[:space:]]*nameserver/{print $2}' "$RESOLV" 2>/dev/null | tr '\n' ' ' | sed 's/ *$//'
}

is_locked() {
  need_cmd lsattr || return 1
  # 先取再 grep，避免 pipefail 下 lsattr 被 SIGPIPE 判假（is_locked 误报"未锁定"
  # → 明明 chattr +i 生效了却被当成没锁，导致解锁/状态探测逻辑全错）。
  local _la_out
  _la_out="$(lsattr "$RESOLV" 2>/dev/null || true)"
  grep -q '^[^ ]*i' <<<"$_la_out"
}

chattr_supported() {
  need_cmd chattr || return 1
  need_cmd lsattr || return 1
  local t; t="$(mktemp 2>/dev/null)" || return 1
  chattr +i "$t" 2>/dev/null || { rm -f "$t"; return 1; }
  local ok=1 _la_out
  _la_out="$(lsattr "$t" 2>/dev/null || true)"
  grep -q '^[^ ]*i' <<<"$_la_out" || ok=0
  chattr -i "$t" 2>/dev/null || true
  rm -f "$t" 2>/dev/null || true
  [[ "$ok" -eq 1 ]]
}

# 守护是否「真实生效」：脚本存在 + 至少一种调度真正会执行
# （systemd timer 运行中，或 cron 配置存在且系统装有 cron/crond）。
# 仅凭脚本文件存在就报「已安装」会让巡检误以为 DNS 漂移一定被还原。
guard_active() {
  [[ -f "$GUARD_BIN" ]] || return 1
  if need_cmd systemctl && systemctl is-active --quiet nextpanel-dns-guard.timer 2>/dev/null; then
    return 0
  fi
  [[ -f "$GUARD_CRON" ]] || return 1
  need_cmd crond || need_cmd cron
}

# 清理 3.2.x 旧命名的守护调度：升级后旧 timer/cron 若继续运行，
# 会与新守护重复改写 resolv.conf。
cleanup_legacy_guard() {
  local _lf _changed=0
  if need_cmd systemctl; then
    systemctl disable --now kangle-dns-guard.timer >/dev/null 2>&1 || true
  fi
  for _lf in "$LEGACY_GUARD_SERVICE" "$LEGACY_GUARD_TIMER" "$LEGACY_GUARD_CRON" \
             "$LEGACY_GUARD_BIN"; do
    [[ -e "$_lf" ]] || continue
    rm -f "$_lf" 2>/dev/null && _changed=1 || true
  done
  if [[ "$_changed" -eq 1 ]] && need_cmd systemctl; then
    systemctl daemon-reload >/dev/null 2>&1 || true
  fi
}

# 清理 3.2.x 旧命名的托管配置：仅在新配置写好后调用。
# 旧 resolved/ifupdown/cloud-init 文件若保留，会与 99-nextpanel-dns.*
# 并存造成重复 nameserver。
cleanup_legacy_dns_conf() {
  local _lf
  for _lf in "$LEGACY_RESOLVED_CONF" "$LEGACY_IFUPDOWN_CONF" "$LEGACY_CLOUDINIT_CONF"; do
    [[ -e "$_lf" ]] || continue
    rm -f "$_lf" 2>/dev/null || true
  done
}

do_list() {
  local n d v4 v6
  echo "可用预设："
  for n in $(dns_preset_names); do
    v4="$(dns_preset_v4 "$n")"; v6="$(dns_preset_v6 "$n")"
    echo "  $(printf '%-11s' "$n") $(dns_preset_desc "$n")"
    echo "    IPv4: $v4"
    [[ -n "$v6" ]] && echo "    IPv6: $v6"
  done
  echo "  $(printf '%-11s' custom)    由 --servers= 指定（逗号或空格分隔）"
  exit 0
}

probe_server() {   # $1=server $2=domain
  local s="$1" d="$2"
  if need_cmd dig; then
    dig +time=2 +tries=1 +short "@$s" "$d" A >/dev/null 2>&1 && return 0
    dig +time=2 +tries=1 +short "@$s" "$d" AAAA >/dev/null 2>&1 && return 0
    return 1
  fi
  if need_cmd nslookup; then
    nslookup "$d" "$s" >/dev/null 2>&1
    return $?
  fi
  return 2
}

do_test() {
  local d="${TEST_DOMAIN:-$HTTP_PROBE_DOMAIN}" servers ok=0 fail=0 skip=0 rc
  servers="$(current_servers)"
  [[ -n "$servers" ]] || servers="$(dns_preset_servers alidns auto)"
  echo "DNS 探测（域名: $d）"
  for s in $servers; do
    probe_server "$s" "$d"; rc=$?
    case "$rc" in
      0) echo "  ✓ $s"; ok=$((ok + 1)) ;;
      # 2=缺少 dig/nslookup：工具缺失不等于 DNS 故障，不能据此返回失败，
      # 否则最小化系统上的监控轮询会一直误报「DNS 不可用」（与 --doctor 口径一致）。
      2) echo "  ? $s（无 dig/nslookup，无法逐服务器探测）"; skip=$((skip + 1)) ;;
      *) echo "  ✗ $s"; fail=$((fail + 1)) ;;
    esac
  done
  echo "  可解析: $ok    失败: $fail"
  if [[ "$ok" -eq 0 && "$fail" -eq 0 && "$skip" -gt 0 ]]; then
    echo "  未安装 dig / nslookup，跳过逐服务器探测"
    return 0
  fi
  [[ "$ok" -gt 0 ]]
}

do_doctor() {
  detect_managers
  local cur; cur="$(current_servers)"
  local ipv6="否"; dns_has_ipv6 && ipv6="是"
  local dot="否"; dns_supports_dot && dot="可用"
  local guard_state="未安装"
  if guard_active; then guard_state="已安装（调度正常）"
  elif [[ -f "$GUARD_BIN" ]]; then guard_state="已安装（调度未生效）"; fi
  echo "DNS 体检"
  echo "  当前服务器: ${cur:-（无）}"
  echo "  IPv6 可用: $ipv6    DoT 能力: $dot"
  echo "  chattr 锁定: $(is_locked && echo 是 || echo 否)    chattr 能力: $(chattr_supported && echo 是 || echo 否)"
  echo "  守护脚本: $guard_state"
  echo "  管理者: resolved=$DNS_MGR_RESOLVED nm=$DNS_MGR_NM netplan=$DNS_MGR_NETPLAN ifcfg=$DNS_MGR_IFCFG ifupdown=$DNS_MGR_IFUPDOWN suse=$DNS_MGR_SUSE cloudinit=$DNS_MGR_CLOUDINIT"
  if [[ -s "$DAEMON_JSON" ]]; then
    echo "  容器 DNS: $(daemon_json_get dns | sed 's/^$/未设置/')"
  else
    echo "  容器 DNS: 未配置 daemon.json"
  fi
  echo "  逐服务器探测:"
  local d="$HTTP_PROBE_DOMAIN" s rc ok=0 skip=0
  for s in $cur; do
    probe_server "$s" "$d"; rc=$?
    case "$rc" in
      0) echo "    ✓ $s"; ok=$((ok + 1)) ;;
      # 2=缺少 dig/nslookup：这是工具缺失，不是 DNS 故障，不能据此判定体检失败。
      2) skip=$((skip + 1)) ;;
      *) echo "    ✗ $s" ;;
    esac
  done
  if [[ "$skip" -gt 0 && "$ok" -eq 0 ]]; then
    echo "    ? 未安装 dig / nslookup，跳过逐服务器探测"
    return 0
  fi
  [[ "$ok" -gt 0 ]]
}

do_status() {
  detect_managers
  local cur search link="否"; cur="$(current_servers)"
  [[ -L "$RESOLV" ]] && link="$(readlink "$RESOLV" 2>/dev/null || echo '?')"
  search="$(dns_current_search "$RESOLV")"
  if [[ "$JSON" -eq 1 ]]; then
    printf '{"resolv":"%s","link":"%s","servers":"%s","search":"%s","locked":%s,"guard":%s,"managers":{"resolved":%s,"networkmanager":%s,"netplan":%s,"ifcfg":%s,"ifupdown":%s,"suse":%s,"cloudinit":%s},"ipv6":%s,"docker_dns":"%s"}\n' \
      "$(dns_json_escape "$RESOLV")" "$(dns_json_escape "$link")" "$(dns_json_escape "$cur")" "$(dns_json_escape "$search")" \
      "$(is_locked && echo true || echo false)" "$(guard_active && echo true || echo false)" \
      "$DNS_MGR_RESOLVED" "$DNS_MGR_NM" "$DNS_MGR_NETPLAN" "$DNS_MGR_IFCFG" "$DNS_MGR_IFUPDOWN" "$DNS_MGR_SUSE" "$DNS_MGR_CLOUDINIT" \
      "$(dns_has_ipv6 && echo true || echo false)" "$(dns_json_escape "$(daemon_json_get dns 2>/dev/null || true)")"
    exit 0
  fi
  echo
  log "DNS 状态"
  echo "  /etc/resolv.conf: $([[ "$link" == "否" ]] && echo 普通文件 || echo "符号链接 -> $link")"
  for s in $cur; do echo "    nameserver $s"; done
  [[ -n "$search" ]] && echo "    search $search"
  echo "  锁定: $(is_locked && echo '是（chattr +i）' || echo 否)"
  if guard_active; then
    echo "  守护: 已安装"
  elif [[ -f "$GUARD_BIN" ]]; then
    echo "  守护: 已安装（调度未生效，守护不会运行）"
  else
    echo "  守护: 未安装"
  fi
  if need_cmd systemctl && systemctl is-active --quiet nextpanel-dns-guard.timer 2>/dev/null; then
    echo "    定时器: systemd 运行中"
  elif [[ -f "$GUARD_CRON" ]]; then
    echo "    定时器: cron"
  fi
  echo "  管理者: resolved=$DNS_MGR_RESOLVED nm=$DNS_MGR_NM netplan=$DNS_MGR_NETPLAN ifcfg=$DNS_MGR_IFCFG ifupdown=$DNS_MGR_IFUPDOWN suse=$DNS_MGR_SUSE cloudinit=$DNS_MGR_CLOUDINIT"
  if [[ -s "$DAEMON_JSON" ]]; then
    echo "  容器 DNS: $(daemon_json_get dns)"
  fi
  [[ -f "$STATE_FILE" ]] && { echo "  修改记录:"; sed 's/^/    /' "$STATE_FILE"; }
  echo
  exit 0
}

# ───────────────────────── 备份 / 还原 ─────────────────────────
BK_DIR=""; MANIFEST=""
BK_SEQ=0
init_backup() {
  BK_DIR="$STATE_DIR/dns-backup-$(date '+%Y%m%d-%H%M%S')"
  mkdir -p "$BK_DIR" 2>/dev/null || die "无法创建备份目录 $BK_DIR"
  MANIFEST="$BK_DIR/manifest.tsv"
  : > "$MANIFEST"
  chmod 700 "$BK_DIR" 2>/dev/null || true
}

backup_file() {   # $1=path
  local p="$1" kind backup="" target=""
  if [[ -L "$p" ]]; then
    kind="link"; target="$(readlink "$p" 2>/dev/null)" || die "读取符号链接失败: $p"
    [[ "$target" != *$'\t'* && "$target" != *$'\n'* ]] || die "链接目标无法写入备份清单: $p"
  elif [[ -f "$p" ]]; then
    kind="file"; BK_SEQ=$((BK_SEQ + 1)); backup="f$(printf '%04d' "$BK_SEQ")"
    cp -a "$p" "$BK_DIR/$backup" 2>/dev/null || die "备份失败，已停止修改: $p"
  else
    kind="absent"; backup=""
  fi
  printf '%s\t%s\t%s\t%s\n' "$p" "$kind" "$backup" "$target" >> "$MANIFEST" || die "写入备份清单失败: $MANIFEST"
}

restore_manifest() {
  local p kind backup target tmpdir failed=0
  [[ -f "$MANIFEST" ]] || return 0
  while IFS=$'\t' read -r p kind backup target; do
    [[ -n "$p" ]] || continue
    case "$kind" in
      file)
        [[ -n "$backup" && -f "$BK_DIR/$backup" ]] || { failed=$((failed + 1)); continue; }
        mkdir -p "$(dirname "$p")" 2>/dev/null || true
        # 先复制到同目录临时文件再 rename：历史实现先 rm 再 cp，cp 失败时原文件
        # 已被删除，配置直接丢失且脚本仍报告「还原完成」。
        if cp -a "$BK_DIR/$backup" "$p.kangle-restore.$$" 2>/dev/null \
           && mv -f "$p.kangle-restore.$$" "$p" 2>/dev/null; then
          :
        else
          rm -f "$p.kangle-restore.$$" 2>/dev/null || true
          failed=$((failed + 1))
        fi ;;
      link)
        # read 会合并连续的制表符，空备份名后的链接目标被读入第三列。
        target="${target:-$backup}"
        [[ -n "$target" ]] || { failed=$((failed + 1)); continue; }
        tmpdir="$(mktemp -d "$p.restore.XXXXXX")" || { failed=$((failed + 1)); continue; }
        if ! ln -s -- "$target" "$tmpdir/link" || ! mv -fT "$tmpdir/link" "$p"; then
          rm -f "$tmpdir/link"
          failed=$((failed + 1))
        fi
        rmdir "$tmpdir" ;;
      absent)
        rm -f "$p" 2>/dev/null || failed=$((failed + 1)) ;;
    esac
  done < "$MANIFEST"
  [[ "$failed" -eq 0 ]]
}

write_if_changed() {   # $1=path $2=content $3=mode
  local p="$1" content="$2" mode="${3:-644}" tmp cur
  cur="$(cat "$p" 2>/dev/null || true)"
  [[ "$cur" == "$content" ]] && return 1
  mkdir -p "$(dirname "$p")" 2>/dev/null || true
  tmp="$(mktemp "${p}.kangle.XXXXXX" 2>/dev/null)" || die "无法创建临时文件: $p"
  printf '%s\n' "$content" > "$tmp" || { rm -f "$tmp"; die "写入失败: $p"; }
  chmod "$mode" "$tmp" 2>/dev/null || true
  mv -f "$tmp" "$p" 2>/dev/null || { rm -f "$tmp"; die "替换失败: $p"; }
  return 0
}

abort_rollback() {
  warn "验证失败，开始回滚 ..."
  need_cmd chattr && chattr -i "$RESOLV" 2>/dev/null || true
  # restore_manifest 失败（磁盘满 / 只读 / 备份缺失）时不能再打印「已回滚」：
  # 此时配置可能停在被改写后的状态，必须明确提示备份位置与手动还原方式。
  local restore_rc=0
  restore_manifest || restore_rc=$?
  daemon_json_del "dns" >/dev/null 2>&1 || true
  daemon_json_del "dns-opts" >/dev/null 2>&1 || true
  if [[ "$restore_rc" -eq 0 ]]; then
    warn "已回滚到修改前状态（备份保留在 $BK_DIR）"
  else
    warn "自动回滚未完成：部分文件未能还原，修改前备份保留在 $BK_DIR"
    warn "请按 $BK_DIR/manifest.tsv 手动还原，或修复后执行: $0 --restore"
  fi
  exit 1
}

do_unlock() {
  log "解锁 $RESOLV ..."
  # chattr 与 lsattr 缺一不可：缺 chattr 无法解锁；缺 lsattr 时 is_locked 恒返回
  # 「未锁定」，会虚报「已解锁」而文件实际仍带 +i（重启 / 重写配置均会失败）。
  if ! need_cmd chattr || ! need_cmd lsattr; then
    warn "缺少 chattr/lsattr（e2fsprogs），无法解锁或校验 $RESOLV 的不可变属性"
    return 1
  fi
  chattr -i "$RESOLV" 2>/dev/null || true
  if is_locked; then
    warn "解锁失败（仍带 i 属性），请确认文件系统支持 chattr 且当前用户为 root"
    return 1
  fi
  ok "已解锁（内容未改动）"
  return 0
}

do_restore() {
  log "还原 DNS 配置到修改前 ..."
  # 没有修改记录 / 备份清单时 fail-closed：历史实现会继续解锁并移除守护，
  # 却没有恢复 resolv.conf，用户以为「已还原」实际留下被改写且无保护的 DNS。
  if [[ ! -f "$STATE_FILE" ]]; then
    warn "未找到 DNS 修改记录（$STATE_FILE），没有可还原的备份"
    return 1
  fi
  # shellcheck disable=SC1090
  . "$STATE_FILE" 2>/dev/null || true
  if [[ -z "${BACKUP_DIR:-}" || ! -f "$BACKUP_DIR/manifest.tsv" ]]; then
    warn "备份清单缺失（${BACKUP_DIR:-未知}），已中止还原，当前 DNS 配置未改动"
    return 1
  fi
  BK_DIR="$BACKUP_DIR"; MANIFEST="$BK_DIR/manifest.tsv"
  need_cmd chattr && chattr -i "$RESOLV" 2>/dev/null || true
  # 还原失败必须 fail-closed：历史实现忽略逐文件复制错误，仍继续删除修改记录并
  # 打印「还原完成」。一旦磁盘满 / 只读，用户既没还原成功也失去了重试所需的状态。
  if ! restore_manifest; then
    warn "DNS 配置还原失败，已保留修改记录（$STATE_FILE）与备份（$BACKUP_DIR），请修复后重试"
    return 1
  fi
  if need_cmd systemctl; then
    systemctl disable --now nextpanel-dns-guard.timer >/dev/null 2>&1 || true
  fi
  rm -f "$GUARD_SERVICE" "$GUARD_TIMER" "$GUARD_CRON" "$GUARD_BIN" 2>/dev/null || true
  cleanup_legacy_guard
  cleanup_legacy_dns_conf
  need_cmd systemctl && systemctl daemon-reload >/dev/null 2>&1 || true
  # 回读守护文件删除结果：只读 /etc 或权限异常时 rm 会失败，残留的 cron / timer
  # 仍会按旧配置 enforce，把刚还原的 resolv.conf 又改回托管值，而用户已看到「还原完成」。
  local _guard_left=0 _gf
  for _gf in "$GUARD_BIN" "$GUARD_CRON" "$GUARD_SERVICE" "$GUARD_TIMER"; do
    [[ -e "$_gf" ]] && _guard_left=1
  done
  # 还原的是配置文件，运行中的 systemd-resolved 仍持有旧（被锁定的）上游；
  # 不重启会出现「提示还原完成，但实际解析仍走旧 DNS」的假成功。
  if need_cmd systemctl && systemctl is-active --quiet systemd-resolved 2>/dev/null; then
    systemctl restart systemd-resolved >/dev/null 2>&1 \
      && ok "已重启 systemd-resolved 使还原生效" \
      || warn "systemd-resolved 重启失败，请手动执行: systemctl restart systemd-resolved"
  fi
  # 注意：daemon.json 清理失败（缺 jq/python3 或写入失败）不能只是一带而过——
  # 否则宿主 DNS 已还原，但之后新建的容器仍会继承被移除的 DNS 服务器。
  _dns_cleanup_failed=0
  daemon_json_del "dns" >/dev/null 2>&1 || _dns_cleanup_failed=1
  daemon_json_del "dns-opts" >/dev/null 2>&1 || _dns_cleanup_failed=1
  [[ "$_dns_cleanup_failed" -eq 0 ]] \
    || warn "daemon.json 的 DNS 配置未能移除（缺少 jq/python3 或写入失败），请手动清理"
  rm -f "$STATE_FILE" 2>/dev/null || true
  # 记录删除失败时 fail-closed：np.sh reconcile 的 --ensure-guard 会按残留记录
  # 重建守护并把 resolv.conf 改回托管服务器，用户以为「已还原」实际又被接管。
  if [[ -f "$STATE_FILE" ]]; then
    warn "DNS 修改记录 $STATE_FILE 未能删除（只读/权限），--ensure-guard 仍会按旧记录重建守护"
    [[ "$NO_RESTART" -eq 0 ]] && consume_restart_docker
    return 1
  fi
  [[ "$NO_RESTART" -eq 0 ]] && consume_restart_docker
  if [[ "$_guard_left" -eq 1 ]]; then
    warn "DNS 守护文件未能完全移除（只读/权限），残留守护仍可能把 resolv.conf 改回托管值"
    warn "请手动删除 $GUARD_BIN / $GUARD_CRON / $GUARD_SERVICE / $GUARD_TIMER 后重试"
    return 1
  fi
  # 回读 timer 是否仍在运行：disable --now 失败或 daemon-reload 未生效时，内存中的
  # timer 仍会每 5 分钟执行一次 enforce，把刚还原的 resolv.conf 改回托管值，而用户
  # 已看到「还原完成」。上面的文件存在性检查覆盖不到「单元已卸载但服务仍在跑」。
  if need_cmd systemctl && systemctl is-active --quiet nextpanel-dns-guard.timer 2>/dev/null; then
    warn "DNS 守护 timer 仍在运行（disable 未生效），请手动执行: systemctl disable --now nextpanel-dns-guard.timer"
    return 1
  fi
  ok "还原完成"
  return 0
}

# ───────────────────────── 守护脚本 / 定时器（--set 与自愈共用）─────────────────────────
# 安装 / 更新 systemd timer 或 cron；返回 0 表示至少一种调度方式已就绪。
guard_timer_install() {
  local mode="$1"
  cleanup_legacy_guard
  if need_cmd systemctl && [[ -d /etc/systemd/system ]]; then
    cat > "$GUARD_SERVICE" <<EOF
[Unit]
Description=NextPanel DNS guard ($mode)
[Service]
Type=oneshot
ExecStart=$GUARD_BIN
EOF
    cat > "$GUARD_TIMER" <<EOF
[Unit]
Description=NextPanel DNS guard timer
[Timer]
OnBootSec=30s
OnUnitActiveSec=5min
[Install]
WantedBy=timers.target
EOF
    systemctl daemon-reload >/dev/null 2>&1 || true
    if systemctl enable --now nextpanel-dns-guard.timer >/dev/null 2>&1; then
      # 从 cron 迁移到 systemd 后清理旧 cron，避免同一守卫被执行两次。
      # 回读删除结果：/etc/cron.d 只读或文件带 +i 时 rm 会静默失败，残留的 cron
      # 会与 timer 同时触发（重复还原 / 重复日志），必须明确告警而非当作已清理。
      rm -f "$GUARD_CRON" 2>/dev/null || true
      local _cron_left=0
      [[ -e "$GUARD_CRON" ]] && _cron_left=1
      if [[ "$_cron_left" -eq 1 ]]; then
        warn "旧 cron 守护 $GUARD_CRON 未能删除（只读/权限），systemd timer 与 cron 会重复执行"
      fi
      ok "守护已启用（systemd timer，模式=$mode）"
      return 0
    fi
    warn "systemd timer 启用失败，回退 cron"
    # 回退前清掉可能已 enable 的 timer 单元：否则 systemd 恢复后 timer 与 cron
    # 会同时触发守护，同一次漂移被重复还原 / 产生重复日志。
    systemctl disable nextpanel-dns-guard.timer >/dev/null 2>&1 || true
    rm -f "$GUARD_SERVICE" "$GUARD_TIMER" 2>/dev/null || true
    systemctl daemon-reload >/dev/null 2>&1 || true
  fi
  if [[ -d /etc/cron.d ]]; then
    # 先确认 cron 守护存在再落盘：否则会留下一个永不执行的配置文件，
    # 让人误以为守护已配置好（重启后依然无人还原 resolv.conf）。
    if ! need_cmd crond && ! need_cmd cron; then
      warn "检测到 /etc/cron.d，但未安装 cron/crond 守护进程，无法安装 DNS 守护"
      return 1
    fi
    if ! printf '*/5 * * * * root %s >/dev/null 2>&1\n' "$GUARD_BIN" > "$GUARD_CRON"; then
      warn "写入 cron 守护配置 $GUARD_CRON 失败"
      return 1
    fi
    chmod 644 "$GUARD_CRON" 2>/dev/null || true
    ok "守护已安装（cron，每 5 分钟，模式=$mode）"
    return 0
  fi
  warn "无 systemd 且无 cron.d，无法安装守护"
  return 1
}

# 自愈：按 dns.state 里保存的目标服务器重建守护脚本与定时器。
# 用于 np.sh reconcile / 运维巡检，修复「resolv.conf 被 DHCP 改写后无人还原」。
# 返回：0=已就绪；3=从未用 dns.sh 托管过（跳过）；其他=失败。
do_ensure_guard() {
  if [[ ! -f "$STATE_FILE" ]]; then
    info "未找到 DNS 托管记录，跳过守护自愈"
    return 3
  fi
  local servers="" search="" mode="alert" r
  # shellcheck disable=SC1090
  . "$STATE_FILE" 2>/dev/null || true
  servers="${SERVERS:-}"
  search="${SEARCH:-}"
  if [[ -z "$servers" ]]; then
    warn "DNS 状态文件缺少 SERVERS，无法恢复守护"
    return 1
  fi
  [[ -n "$search" ]] || search="$(dns_current_search "$RESOLV")"
  # 仍被 chattr +i 锁定时文件无法漂移，用 alert 只告警；否则用 enforce 自动还原。
  is_locked || mode="enforce"
  if ! dns_render_guard "$servers" "$mode" "$GUARD_LOG" "$search" | atomic_write "$GUARD_BIN" 0755; then
    warn "写入守护脚本 $GUARD_BIN 失败"
    return 1
  fi
  guard_timer_install "$mode" || return 1
  # 立即执行一次：resolv.conf 已漂移时 enforce 会当场还原
  "$GUARD_BIN" >/dev/null 2>&1 || true
  # 顺序无关比较：守护按集合判断，state 中的顺序可能与 resolv.conf 不同
  if [[ "$(printf '%s\n' $servers | sort | tr '\n' ' ')" != \
        "$(current_servers | tr ' ' '\n' | sort | tr '\n' ' ')" ]]; then
    warn "守护已安装但 resolv.conf 仍未恢复（当前: $(current_servers)）"
    return 1
  fi
  ok "DNS 守护已就绪（模式=$mode）"
  return 0
}

ensure_state_dir
# 这些都是一键只读 / 维护动作，执行完必须退出：历史实现打印状态或解锁后仍会
# 落入下方「选择 DNS 服务器」的交互向导，非交互调用会被 read 卡住，
# 人类执行也会莫名多出一轮设置提示。
[[ "$DO_STATUS" -eq 1 ]] && { do_status; exit $?; }
[[ "$DO_DOCTOR" -eq 1 ]] && { do_doctor; exit $?; }
[[ "$DO_TEST" -eq 1 ]] && { do_test; exit $?; }
[[ "$DO_LIST" -eq 1 ]] && { do_list; exit 0; }
[[ "$DO_UNLOCK" -eq 1 ]] && { do_unlock; exit $?; }
[[ "$DO_RESTORE" -eq 1 ]] && { do_restore; exit $?; }
[[ "$DO_ENSURE_GUARD" -eq 1 ]] && { do_ensure_guard; exit $?; }

# ───────────────────────── 选择服务器 ─────────────────────────
if [[ -n "$SET_NAME" ]]; then
  if [[ "$SET_NAME" == "custom" ]]; then
    [[ -n "$SERVERS" ]] || die "--set=custom 需要同时提供 --servers="
    CANDIDATES="$(printf '%s' "$SERVERS" | tr ',' ' ')"
  else
    # 先取全量再 grep：set -o pipefail 下 `dns_preset_names | tr | grep -qx`
    # 命中后 grep 提前退出会让上游收到 SIGPIPE → 整条管道返回 141 → || die 被误触发。
    _presets="$(dns_preset_names | tr ' ' '\n')"
    grep -qx "$SET_NAME" <<< "$_presets" \
      || die "未知的 --set 值: $SET_NAME（用 --list 查看）"
    CANDIDATES="$(dns_preset_servers "$SET_NAME" "$FAMILY")"
  fi
else
  echo
  log "DNS 设置（默认不修改）"
  echo "  1) 不修改（默认）"
  echo "  2) 阿里 AliDNS      $(dns_preset_v4 alidns)"
  echo "  3) 混合             $(dns_preset_v4 mixed)"
  echo "  4) 腾讯 DNSPod      $(dns_preset_v4 dnspod)"
  echo "  5) Cloudflare       $(dns_preset_v4 cloudflare)"
  echo "  6) Google           $(dns_preset_v4 google)"
  echo "  7) Quad9            $(dns_preset_v4 quad9)"
  echo "  8) 114 DNS          $(dns_preset_v4 114)"
  echo "  9) 自定义（逗号分隔）"
  echo
  echo "  ⚠️  明文 UDP/53 只能规避运营商 Local DNS 劫持，不能根除链路层污染。"
  echo "      修改后将锁定 /etc/resolv.conf；支持 DoT 的环境会启用机会式加密。"
  echo
  ans=""
  read -r -p "请选择 [1]: " ans || true
  case "${ans:-1}" in
    1) info "未做修改，退出"; exit 0 ;;
    2) CANDIDATES="$(dns_preset_servers alidns "$FAMILY")" ;;
    3) CANDIDATES="$(dns_preset_servers mixed "$FAMILY")" ;;
    4) CANDIDATES="$(dns_preset_servers dnspod "$FAMILY")" ;;
    5) CANDIDATES="$(dns_preset_servers cloudflare "$FAMILY")" ;;
    6) CANDIDATES="$(dns_preset_servers google "$FAMILY")" ;;
    7) CANDIDATES="$(dns_preset_servers quad9 "$FAMILY")" ;;
    8) CANDIDATES="$(dns_preset_servers 114 "$FAMILY")" ;;
    9) read -r -p "请输入 DNS（逗号分隔）: " custom || true
       CANDIDATES="$(printf '%s' "$custom" | tr ',' ' ')" ;;
    *) info "未做修改，退出"; exit 0 ;;
  esac
fi

# 校验与去重（最多 4 个，避免 resolv.conf 过长）
VALID=""
for s in $CANDIDATES; do
  dns_valid_server "$s" || die "非法 DNS 地址: $s"
  case " $VALID " in *" $s "*) continue ;; esac
  VALID="$VALID $s"
done
VALID="${VALID# }"
[[ -n "$VALID" ]] || die "没有可用的 DNS 服务器（IPv6 预设为空？试试 --family=4）"
COUNT="$(wc -w <<<"$VALID")"
if (( COUNT > 4 )); then
  VALID="$(awk '{print $1,$2,$3,$4}' <<<"$VALID")"
  warn "服务器超过 4 个，仅保留前 4 个: $VALID"
fi
ok "目标 DNS: $VALID"

# 内网 DNS 二次确认
if [[ -r "$RESOLV" ]]; then
  for cur in $(current_servers); do
    if is_private_ipv4 "$cur" 2>/dev/null; then
      warn "当前 DNS 为内网/保留地址: $cur，锁定后可能影响内网域名解析。"
      confirm_yn "确认仍要继续？" "N" || { info "已取消"; exit 0; }
      break
    fi
  done
fi

# ───────────────────────── 备份 ─────────────────────────
log "Step 0/7 备份当前配置 ..."
init_backup
PREV_SERVERS="$(current_servers)"
SEARCH_DOMAINS="$(dns_current_search "$RESOLV")"
RESOLV_LINK=""
[[ -L "$RESOLV" ]] && RESOLV_LINK="$(readlink "$RESOLV" 2>/dev/null || true)"
# daemon.json 备份失败时中止：--restore 只会删除 dns 键，若原文件本就有用户
# 自定义 dns（如内网解析），改完就再也拿不回来；备份都写不下说明磁盘/权限异常，
# 此时更不该继续改系统 DNS。
if ! daemon_json_backup >/dev/null 2>&1; then
  die "备份 $DAEMON_JSON 失败（磁盘/权限），已中止，未修改任何 DNS 配置"
fi
{
  printf 'TIME="%s"\n' "$(date '+%Y-%m-%d %H:%M:%S')"
  printf 'SERVERS="%s"\n' "$VALID"
  # 保存 search 域：--ensure-guard 重建守护时需要一并写回，否则自愈会丢内网短域名
  printf 'SEARCH="%s"\n' "$SEARCH_DOMAINS"
  printf 'PREV_SERVERS="%s"\n' "$PREV_SERVERS"
  printf 'RESOLV_LINK="%s"\n' "$RESOLV_LINK"
  printf 'BACKUP_DIR="%s"\n' "$BK_DIR"
} > "$STATE_FILE" 2>/dev/null || die "写入 DNS 托管记录 $STATE_FILE 失败，已中止（尚未修改任何 DNS 配置）"
ok "备份目录: $BK_DIR"

# ───────────────────────── 管理者配置 ─────────────────────────
detect_managers
log "Step 1/7 管理者: resolved=$DNS_MGR_RESOLVED nm=$DNS_MGR_NM ifcfg=$DNS_MGR_IFCFG ifupdown=$DNS_MGR_IFUPDOWN suse=$DNS_MGR_SUSE cloudinit=$DNS_MGR_CLOUDINIT netplan=$DNS_MGR_NETPLAN"

log "Step 2/7 写入管理者权威配置 ..."
if [[ "$DNS_MGR_RESOLVED" -eq 1 ]]; then
  backup_file "$RESOLVED_CONF"
  dot="$DOT"
  dns_supports_dot || dot="no"
  if write_if_changed "$RESOLVED_CONF" "$(dns_render_resolved "$VALID" "$dot")" 644; then
    systemctl restart systemd-resolved >/dev/null 2>&1 || warn "systemd-resolved 重启失败（继续）"
    ok "systemd-resolved 已更新（DoT=$dot）"
  else
    info "systemd-resolved 配置未变化"
  fi
fi

if [[ "$DNS_MGR_NM" -eq 1 ]] && need_cmd nmcli; then
  nm_count=0
  while IFS=: read -r nm_name _nm_dev; do
    [[ -n "${nm_name:-}" ]] || continue
    nmcli con mod "$nm_name" ipv4.dns "$VALID" >/dev/null 2>&1 || continue
    nmcli con mod "$nm_name" ipv4.ignore-auto-dns yes >/dev/null 2>&1 || true
    nmcli con mod "$nm_name" ipv6.dns "$VALID" >/dev/null 2>&1 || true
    nmcli con mod "$nm_name" ipv6.ignore-auto-dns yes >/dev/null 2>&1 || true
    nm_count=$((nm_count + 1))
  done < <(nmcli -t -f NAME,DEVICE con show --active 2>/dev/null || true)
  nmcli general reload >/dev/null 2>&1 || true
  # nm_count=0 表示所有 nmcli con mod 都失败 / 没有活动连接，此时 resolv.conf 会被
  # NetworkManager 在下次重载时覆盖，不能打印「已更新」让用户以为已生效。
  if [[ "$nm_count" -eq 0 ]]; then
    warn "NetworkManager 已启用，但没有可更新的活动连接（或 nmcli 修改全部失败）"
  else
    ok "NetworkManager 已更新 $nm_count 个活动连接"
  fi
fi

if [[ "$DNS_MGR_IFCFG" -eq 1 ]]; then
  if_count=0
  for f in /etc/sysconfig/network-scripts/ifcfg-*; do
    [[ -f "$f" ]] || continue
    case "$(basename "$f")" in *lo|*~|*.bak) continue ;; esac
    backup_file "$f"
    if sed -i '/^DNS[0-9]*=/d; /^PEERDNS=/d' "$f" 2>/dev/null; then
      if { echo "PEERDNS=no"; i=1; for s in $VALID; do echo "DNS$i=$s"; i=$((i + 1)); done; } >> "$f" 2>/dev/null; then
        if_count=$((if_count + 1))
      else
        warn "追加 DNS 到 $f 失败（磁盘/权限）"
      fi
    else
      # 旧 DNS 行没清掉就追加会留下重复条目，resolv 可能仍采用旧服务器；
      # 宁可跳过该文件并告警，也不制造「半新半旧」的 ifcfg。
      warn "清理 $f 旧 DNS 失败（只读/权限），已跳过该文件以避免重复条目"
    fi
  done
  # if_count=0 说明所有文件都清理/追加失败（只读、权限），此时旧 DNS 仍在生效，
  # 无条件打印「已更新 0 个」会让用户以为 ifcfg 已被接管。
  if [[ "$if_count" -eq 0 ]]; then
    warn "ifcfg 未更新任何文件（清理/追加失败或无可写配置），resolv.conf 可能被旧配置覆盖"
  else
    ok "ifcfg 已更新 $if_count 个（PEERDNS=no）"
  fi
fi

if [[ "$DNS_MGR_IFUPDOWN" -eq 1 ]]; then
  backup_file "$IFUPDOWN_CONF"
  if write_if_changed "$IFUPDOWN_CONF" "dns-nameservers $VALID" 644; then
    ok "已写入 $IFUPDOWN_CONF"
  else
    info "$IFUPDOWN_CONF 内容未变化"
  fi
fi

if [[ "$DNS_MGR_SUSE" -eq 1 ]]; then
  backup_file /etc/sysconfig/network/config
  # 写入结果必须回读：/etc 只读或权限异常时 sed/重定向失败，直接 ok 会让
  # 用户以为 SUSE 静态 DNS 已接管，重启后仍解析到旧服务器。
  if grep -q '^NETCONFIG_DNS_STATIC_SERVERS=' /etc/sysconfig/network/config 2>/dev/null; then
    if sed -i "s|^NETCONFIG_DNS_STATIC_SERVERS=.*|NETCONFIG_DNS_STATIC_SERVERS=\"$VALID\"|" /etc/sysconfig/network/config 2>/dev/null; then
      ok "SUSE wicked 静态 DNS 已更新"
    else
      warn "更新 /etc/sysconfig/network/config 失败（只读/权限）"
    fi
  elif echo "NETCONFIG_DNS_STATIC_SERVERS=\"$VALID\"" >> /etc/sysconfig/network/config 2>/dev/null; then
    ok "SUSE wicked 静态 DNS 已写入"
  else
    warn "写入 /etc/sysconfig/network/config 失败（只读/权限）"
  fi
fi

if [[ "$DNS_MGR_CLOUDINIT" -eq 1 ]]; then
  backup_file "$CLOUDINIT_CONF"
  ci="$(printf '%s\n' "manage_resolv_conf: true" "resolv_conf:" "  nameservers:")"
  for s in $VALID; do ci="$ci$(printf '\n    - %s' "$s")"; done
  ci="$ci$(printf '\n  options:')"
  ci="$ci$(printf '\n    timeout: 2')"
  ci="$ci$(printf '\n    attempts: 2')"
  ci="$ci$(printf '\n    rotate: true')"
  # write_if_changed 返回 1 表示内容未变化，失败会直接 die；
  # 因此这里成功提示只在真正写入时给出，避免每次 --set 都虚报“已固化”。
  if write_if_changed "$CLOUDINIT_CONF" "$ci" 644; then
    ok "cloud-init resolv.conf 已固化（$CLOUDINIT_CONF）"
  else
    info "cloud-init 配置未变化（$CLOUDINIT_CONF）"
  fi
fi

if [[ "$DNS_MGR_NETPLAN" -eq 1 ]]; then
  info "netplan 环境不改写 YAML（多文件合并易冲突），依靠 resolved/NM + 静态 resolv 锁定"
fi

# 新命名的托管配置已写好，清理 3.2.x 旧文件，避免同一配置被重复读取。
cleanup_legacy_dns_conf

# ───────────────────────── 静态 resolv.conf ─────────────────────────
log "Step 3/7 写入静态 $RESOLV ..."
backup_file "$RESOLV"
need_cmd chattr && chattr -i "$RESOLV" 2>/dev/null || true
# 直接原子替换（write_if_changed: 同目录临时文件 + mv），不要先删原文件：
# 历史实现先 rm -f，随后若 mktemp/写入失败（磁盘满、/etc 只读），整机将失去
# /etc/resolv.conf 且脚本直接退出，表现为全机 DNS 立即不可用。
if write_if_changed "$RESOLV" "$(dns_render_resolv "$VALID" "$SEARCH_DOMAINS")" 644; then
  ok "resolv.conf 已写入（$VALID）"
else
  info "resolv.conf 内容未变化"
fi

# ───────────────────────── 锁定 / 守护 ─────────────────────────
log "Step 4/7 锁定 ..."
CHATTR_OK=0
if chattr_supported && chattr +i "$RESOLV" 2>/dev/null && is_locked; then
  CHATTR_OK=1
  ok "已用 chattr +i 锁定"
else
  warn "chattr +i 不可用（overlayfs/tmpfs/容器常见），降级为守护进程 enforce"
fi

log "Step 5/7 安装守护进程 ..."
GUARD_MODE="alert"
[[ "$CHATTR_OK" -eq 0 ]] && GUARD_MODE="enforce"
install_guard() {
  local mode="$1"
  # 原子写入：直接 `>` 在磁盘满 / 中断时会留下半截脚本，守护定时器随后执行损坏脚本。
  # 传入 SEARCH_DOMAINS：守护脚本 enforce 还原时必须一并写回 search，
  # 否则 resolv.conf 被 DHCP/攻击者改写后，还原会丢掉内网搜索域，域名短名解析失效。
  if ! dns_render_guard "$VALID" "$mode" "$GUARD_LOG" "$SEARCH_DOMAINS" | atomic_write "$GUARD_BIN" 0755; then
    warn "写入守护脚本 $GUARD_BIN 失败（磁盘/权限），跳过守护安装"
    return 1
  fi
  guard_timer_install "$mode"
}
install_guard "$GUARD_MODE" && GUARD_OK=1 || GUARD_OK=0

# ───────────────────────── 容器 DNS ─────────────────────────
log "Step 6/7 配置容器 DNS ..."
if need_cmd docker; then
  arr=""
  for s in $VALID; do arr="$arr\"$s\","; done
  arr="[${arr%,}]"
  if daemon_json_set "dns" "$arr"; then
    daemon_json_set "dns-opts" '["timeout:2","attempts:2"]' >/dev/null 2>&1 || true
    mark_restart_docker
    ok "daemon.json dns 已写入"
  else
    warn "写入 daemon.json 失败（缺少 jq/python3）"
  fi
else
  info "未检测到 docker，跳过容器 DNS"
fi

# ───────────────────────── 验证 ─────────────────────────
log "Step 7/7 验证 ..."
VERIFY_FAIL=0
for s in $VALID; do
  grep -qx "nameserver $s" "$RESOLV" 2>/dev/null || { warn "resolv.conf 缺少 $s"; VERIFY_FAIL=1; }
done
probe_ok=0
probe_skip=0
for s in $VALID; do
  probe_server "$s" "$HTTP_PROBE_DOMAIN"; rc=$?
  if [[ "$rc" -eq 0 ]]; then
    probe_ok=$((probe_ok + 1))
  elif [[ "$rc" -eq 2 ]]; then
    probe_skip=1
  fi
done
# 无 dig/nslookup 时无法逐服务器探测，改由下方 getent 兜底
if (( probe_ok == 0 && probe_skip == 0 )); then
  warn "所有 DNS 服务器均无法解析 $HTTP_PROBE_DOMAIN"
  VERIFY_FAIL=1
fi
if need_cmd getent; then
  getent hosts "$HTTP_PROBE_DOMAIN" >/dev/null 2>&1 || { warn "系统解析失败: $HTTP_PROBE_DOMAIN"; VERIFY_FAIL=1; }
fi
if [[ "$CHATTR_OK" -eq 1 ]] && ! is_locked; then
  warn "锁定状态异常"; VERIFY_FAIL=1
fi
# chattr 不可用（overlayfs / tmpfs / 容器常见）时，resolv.conf 只能靠守护进程维持。
# 历史实现忽略 install_guard 的返回值：守护脚本写失败或 systemd/cron 都装不上时，
# 仍在最后打印「已锁定」并返回 0，实际无人看守。这里将其计为验证失败。
if [[ "$CHATTR_OK" -eq 0 ]] && { [[ "$GUARD_OK" -ne 1 ]] || ! guard_active; }; then
  warn "DNS 守护未就绪且 chattr 锁定不可用，resolv.conf 将被网络管理器改回"
  VERIFY_FAIL=1
fi
[[ "$VERIFY_FAIL" -ne 0 ]] && abort_rollback

if [[ "$CHATTR_OK" -eq 1 ]]; then
  ok "宿主 DNS 已生效并锁定"
else
  ok "宿主 DNS 已生效（未 chattr 锁定，由守护调度维持）"
fi
ok "目标: $VALID"

if [[ "$NO_RESTART" -eq 0 ]]; then
  consume_restart_docker
else
  # 只有标记文件真的存在才算「待重启」：daemon.json 未改动（或写标记失败）时
  # 旧文案会让人以为 install.sh 稍后一定会重启 docker。
  if [[ -f "$RESTART_FLAG" ]]; then
    info "已标记待重启 docker（由 install.sh 统一执行）"
  else
    info "无需重启 docker（daemon.json 未改动或写入失败）"
  fi
fi

echo
echo "  常用命令："
echo "    查看状态:  ./dns.sh --status [--json]"
echo "    逐台探测:  ./dns.sh --test"
echo "    健康体检:  ./dns.sh --doctor"
echo "    完全还原:  ./dns.sh --restore"
echo
warn "锁定后网络管理器在重启网络时会因无法重写 resolv.conf 报错，这是预期行为。"
warn "如需修改 DNS，请先 --unlock。"
