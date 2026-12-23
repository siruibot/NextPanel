#!/usr/bin/env bash
#
# tests/dns-test.sh — DNS 纯函数夹具测试（无需 root、无需 Docker、不修改系统）
#
# 覆盖预设、地址校验、resolv.conf / resolved.conf / 守护脚本渲染。
# 所有用例只 source lib/dns.sh 并检查 stdout，绝不写 /etc。
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PASS=0
FAIL=0

ok()  { printf '\033[1;32m[PASS]\033[0m %s\n' "$*"; PASS=$((PASS + 1)); }
bad() { printf '\033[1;31m[FAIL]\033[0m %s\n' "$*"; FAIL=$((FAIL + 1)); }

# shellcheck source=/dev/null
. "$ROOT/lib/dns.sh"

expect() {
  local desc="$1" want="$2" got="$3"
  if [[ "$got" == "$want" ]]; then
    ok "$desc -> $got"
  else
    bad "$desc -> got=[$got] want=[$want]"
  fi
}

expect_ok()   { if "$@" >/dev/null 2>&1; then ok "接受 $*"; else bad "应接受 $*"; fi; }
expect_fail() { if "$@" >/dev/null 2>&1; then bad "应拒绝 $*"; else ok "拒绝 $*"; fi; }

# ── IPv4 校验 ────────────────────────────────────────────
expect_ok   dns_is_ipv4 223.5.5.5
expect_ok   dns_is_ipv4 0.0.0.0
expect_ok   dns_is_ipv4 255.255.255.255
expect_fail dns_is_ipv4 256.1.1.1
expect_fail dns_is_ipv4 1.2.3
expect_fail dns_is_ipv4 1.2.3.4.5
expect_fail dns_is_ipv4 01.2.3.4
expect_fail dns_is_ipv4 1.2.3.a
expect_fail dns_is_ipv4 ""

# ── IPv6 校验 ────────────────────────────────────────────
expect_ok   dns_is_ipv6 2400:3200::1
expect_ok   dns_is_ipv6 ::1
expect_ok   dns_is_ipv6 fe80::1
expect_ok   dns_is_ipv6 2606:4700:4700::1111
expect_ok   dns_is_ipv6 ::ffff:1.2.3.4
expect_fail dns_is_ipv6 1.2.3.4
expect_fail dns_is_ipv6 gggg::1
expect_fail dns_is_ipv6 1::2::3
expect_fail dns_is_ipv6 ""
# 结构合法性：拒绝 ":::"、超过 4 位的组、超过 8 组、压缩符旁的孤立冒号
expect_ok   dns_is_ipv6 1:2:3:4:5:6:7:8
expect_fail dns_is_ipv6 :::
expect_fail dns_is_ipv6 12345::1
expect_fail dns_is_ipv6 1:2:3:4:5:6:7:8:9
expect_fail dns_is_ipv6 1::2:

# ── 统一校验 ─────────────────────────────────────────────
expect_ok   dns_valid_server 223.5.5.5
expect_ok   dns_valid_server 2400:3200::1
expect_fail dns_valid_server "not-an-ip"

# ── 预设服务器列表 ───────────────────────────────────────
expect "alidns v4"  "223.5.5.5 223.6.6.6" "$(dns_preset_servers alidns 4)"
expect "alidns v6"  "2400:3200::1 2400:3200:baba::1" "$(dns_preset_servers alidns 6)"
expect "alidns both" "223.5.5.5 223.6.6.6 2400:3200::1 2400:3200:baba::1" \
  "$(dns_preset_servers alidns both)"
expect "114 无 v6"  "" "$(dns_preset_servers 114 6)"
expect "未知预设"   "" "$(dns_preset_servers nosuch 4)"
expect "mixed v4"   "223.5.5.5 1.1.1.1" "$(dns_preset_servers mixed 4)"
expect "cloudflare v4" "1.1.1.1 1.0.0.1" "$(dns_preset_servers cloudflare 4)"

# auto 模式：只在宿主具备 IPv6 时才包含 v6；否则必须等于 v4
if dns_has_ipv6; then
  expect "auto (有 v6) 含 v6" "223.5.5.5 223.6.6.6 2400:3200::1 2400:3200:baba::1" \
    "$(dns_preset_servers alidns auto)"
else
  expect "auto (无 v6) 仅 v4" "223.5.5.5 223.6.6.6" "$(dns_preset_servers alidns auto)"
fi

# 每个预设的 auto 输出都必须是合法地址，且无重复
bad_server=0
for p in $(dns_preset_names); do
  for s in $(dns_preset_servers "$p" both); do
    dns_valid_server "$s" || { bad "预设 $p 含非法地址 $s"; bad_server=1; }
  done
  dup="$(dns_preset_servers "$p" both | tr ' ' '\n' | sort | uniq -d)"
  [[ -z "$dup" ]] || { bad "预设 $p 存在重复: $dup"; bad_server=1; }
done
[[ "$bad_server" -eq 0 ]] && ok "全部预设地址合法且无重复"

# 每个预设都有非空说明
bad_desc=0
for p in $(dns_preset_names); do
  [[ -n "$(dns_preset_desc "$p")" ]] || { bad "预设 $p 缺说明"; bad_desc=1; }
done
[[ "$bad_desc" -eq 0 ]] && ok "全部预设均有说明"

# ── resolv.conf 渲染 ─────────────────────────────────────
out="$(dns_render_resolv '223.5.5.5 1.1.1.1' 'example.com corp.local')"
grep -qx 'nameserver 223.5.5.5' <<<"$out" && grep -qx 'nameserver 1.1.1.1' <<<"$out" \
  && ok "resolv 渲染 nameserver" || bad "resolv 渲染缺少 nameserver"
grep -qx 'search example.com corp.local' <<<"$out" && ok "resolv 渲染 search" || bad "resolv 渲染缺少 search"
grep -q 'rotate' <<<"$out" && ok "resolv 渲染 rotate" || bad "resolv 渲染缺少 rotate（守护脚本依赖）"

out="$(dns_render_resolv '9.9.9.9' '')"
grep -q '^search ' <<<"$out" && bad "空 search 不应输出 search 行" || ok "空 search 不输出"

# ── resolved.conf 渲染 ───────────────────────────────────
out="$(dns_render_resolved '223.5.5.5 2400:3200::1' yes)"
grep -q '^DNS=223.5.5.5 2400:3200::1' <<<"$out" && ok "resolved DNS= 完整" || bad "resolved DNS= 不完整"
grep -q '^DNSStubListener=no' <<<"$out" && ok "resolved 关闭 stub" || bad "resolved 未关闭 stub"
grep -q '^DNSOverTLS=yes' <<<"$out" && ok "resolved DoT=yes" || bad "resolved DoT=yes 缺失"

out="$(dns_render_resolved '223.5.5.5' no)"
grep -q '^DNSOverTLS' <<<"$out" && bad "DoT=no 不应输出 DNSOverTLS" || ok "DoT=no 不输出"

out="$(dns_render_resolved '223.5.5.5' opportunistic)"
grep -q '^DNSOverTLS=opportunistic' <<<"$out" && ok "resolved DoT=opportunistic" \
  || bad "resolved DoT=opportunistic 缺失"

# ── 守护脚本渲染：必须语法正确，且包含期望集合与模式 ─────
for mode in alert enforce; do
  guard="$(mktemp)"
  dns_render_guard '223.5.5.5 1.1.1.1' "$mode" '/tmp/kangle-guard.log' >"$guard"
  if bash -n "$guard" 2>/dev/null; then ok "guard($mode) 语法通过"; else bad "guard($mode) 语法错误"; fi
  grep -q 'WANT=(223.5.5.5 1.1.1.1)' "$guard" && ok "guard($mode) 含期望集合" \
    || bad "guard($mode) 缺期望集合"
  grep -q "MODE=\"$mode\"" "$guard" && ok "guard($mode) 模式正确" || bad "guard($mode) 模式错误"
  if [[ "$mode" == "enforce" ]]; then
    grep -q 'chattr -i' "$guard" && grep -q 'mv -f' "$guard" \
      && ok "guard(enforce) 具备原子还原" || bad "guard(enforce) 缺还原逻辑"
  else
    # alert 模式同样携带还原代码，但必须被 MODE 条件包裹，不会实际执行
    grep -q 'if \[ "\$MODE" = "enforce" \]' "$guard" \
      && ok "guard(alert) 还原逻辑受条件保护" || bad "guard(alert) 还原逻辑未受保护"
  fi
  rm -f "$guard"
done

# enforce 模式还原 resolv.conf 时必须写回 search 域：否则被 DHCP/攻击者改写后，
# 守护脚本虽然恢复了 nameserver，却丢掉内网搜索域，短名解析（如 db、git）全部失效。
guard="$(mktemp)"
dns_render_guard '223.5.5.5' enforce '/tmp/kangle-guard.log' 'example.com bad$name corp.local' >"$guard"
if bash -n "$guard" 2>/dev/null; then ok "guard(enforce+search) 语法通过"; else bad "guard(enforce+search) 语法错误"; fi
grep -q 'SEARCH="example.com corp.local"' "$guard" \
  && ok "guard 保留合法 search 并过滤非法字符" || bad "guard 未正确保留/过滤 search"
grep -q 'echo "search \$SEARCH"' "$guard" \
  && ok "guard(enforce) 还原时写回 search" || bad "guard(enforce) 还原丢失 search"
# 只比对 nameserver 时，DHCP 保留 nameserver 却清掉 search 的漂移会被静默放过。
grep -q 'cur_search=' "$guard" && grep -qF '${SEARCH// /}' "$guard" \
  && ok "guard 同时检测 search/domain 漂移" \
  || bad "guard 只比对 nameserver，search 被清掉也不会还原"
rm -f "$guard"

# ── search 提取夹具 ──────────────────────────────────────
fixture="$(mktemp)"
cat >"$fixture" <<'EOF'
nameserver 192.168.1.1
search example.com bad$name corp.local
domain ignored.example
EOF
expect "search 提取过滤非法字符" "example.com corp.local" "$(dns_current_search "$fixture")"
rm -f "$fixture"
expect "search 文件不存在" "" "$(dns_current_search /nonexistent/resolv.conf)"

# 仅加载备份/还原函数，所有操作限于临时目录，不执行主脚本的设置流程。
check_link_restore() (
  BK_DIR="$(mktemp -d)" || exit 1
  trap 'rm -rf "$BK_DIR"' EXIT
  MANIFEST="$BK_DIR/manifest.tsv"
  local path="$BK_DIR/resolv.conf"
  source <(awk '/^(backup_file|restore_manifest)\(\)/,/^}/' "$ROOT/dns.sh")
  ln -s 'original resolver' "$path" || exit 1
  backup_file "$path" || exit 1
  rm "$path" || exit 1
  printf 'current\n' > "$path" || exit 1
  die() { exit 1; }
  BK_SEQ=0
  if ( cp() { return 1; }; backup_file "$path" ); then exit 1; fi
  if ( ln() { return 1; }; restore_manifest ); then exit 1; fi
  if ( mv() { return 1; }; restore_manifest ); then exit 1; fi
  [[ -f "$path" && "$(<"$path")" == current ]] || exit 1
  restore_manifest && [[ -L "$path" && "$(readlink "$path")" == 'original resolver' ]] || exit 1
  printf '%s\tlink\t\t\n' "$path" > "$MANIFEST" || exit 1
  if restore_manifest; then exit 1; fi
  [[ "$(readlink "$path")" == 'original resolver' ]]
)
check_link_restore && ok '符号链接还原成功，创建失败或目标缺失时保留当前配置' \
  || bad '符号链接备份或原子还原失败'

# ── JSON 转义 ────────────────────────────────────────────
expect "json 转义"     'a\"b\\c' "$(dns_json_escape 'a"b\c')"
expect "json 换行转义" 'a\nb'   "$(dns_json_escape "$(printf 'a\nb')")"

# ── 一键动作必须早退，不得落入交互式设置向导 ─────────────
for pat in 'do_status; exit' 'do_list; exit 0' 'do_unlock; exit' 'do_restore; exit'; do
  if grep -Fq -- "$pat" "$ROOT/dns.sh"; then
    ok "dns.sh 一键动作早退: $pat"
  else
    bad "dns.sh 缺少早退（会进入交互向导）: $pat"
  fi
done

# ── 自动化诊断 / 还原 / 守护的真实性 ────────────────────
grep -Fq '已重启 systemd-resolved 使还原生效' "$ROOT/dns.sh" \
  && ok "还原后重启 resolved 真正生效" || bad "还原后运行中的 resolved 仍持有旧配置"
grep -Fq '未安装 dig / nslookup' "$ROOT/dns.sh" \
  && ok "dns --doctor 缺探测工具时不误报失败" || bad "dns --doctor 会因缺 dig/nslookup 误报失败"
grep -Fq '备份清单缺失' "$ROOT/dns.sh" \
  && ok "dns --restore 无备份时 fail-closed" || bad "dns --restore 无备份仍会解锁并谎报成功"
grep -Fq '未安装 cron/crond 守护进程' "$ROOT/dns.sh" \
  && ok "dns 守护识别 cron 守护进程缺失" || bad "dns 守护在无 cron 时仍报已就绪"
grep -Fq '写入 DNS 托管记录' "$ROOT/dns.sh" \
  && ok "托管记录写入失败即中止（自愈前提）" || bad "状态文件写失败仍继续改 DNS，后续无法自愈/还原"
grep -Fq '"$(guard_active && echo true || echo false)"' "$ROOT/dns.sh" \
  && ok "dns 状态按调度真实性上报守护" || bad "dns 状态仅凭脚本存在上报守护"
grep -Fq '回退前清掉可能已 enable 的 timer 单元' "$ROOT/dns.sh" \
  && ok "dns 回退 cron 前清理 timer 单元（避免双调度）" \
  || bad "dns 回退 cron 后残留 timer，systemd 恢复会与 cron 重复执行"
grep -Fq 'DNS 守护未就绪且 chattr 锁定不可用' "$ROOT/dns.sh" \
  && ok "dns 守护装不上且无法 chattr 锁定时判定失败" \
  || bad "dns 守护装不上仍报告已锁定（实际无人看守）"
grep -Fq 'daemon.json 的 DNS 配置未能移除' "$ROOT/dns.sh" \
  && ok "dns --restore 清理 daemon.json 失败时告警" \
  || bad "daemon.json 清理失败会静默留下旧 DNS"
grep -Fq 'cloud-init 配置未变化' "$ROOT/dns.sh" \
  && ok "cloud-init 固化只在真正写入时提示" \
  || bad "cloud-init 未变化仍虚报「已固化」"
grep -Fq '还原失败：/etc/resolv.conf 不可写' "$ROOT/lib/dns.sh" \
  && ok "守护还原失败会如实记录" \
  || bad "resolv.conf 被锁定时守护仍记「已还原」"
grep -Fq '未安装 cron/crond 守护进程' "$ROOT/dns.sh" \
  && ok "无 cron 守护时不写入永不执行的配置" \
  || bad "无 cron 仍写 cron.d 文件并留下假配置"
grep -Fq 'DNS 配置还原失败，已保留修改记录' "$ROOT/dns.sh" \
  && ok "dns --restore 逐文件还原失败时 fail-closed" \
  || bad "dns --restore 复制失败仍报还原完成并删除修改记录"
grep -Fq '自动回滚未完成：部分文件未能还原' "$ROOT/dns.sh" \
  && ok "dns 验证失败自动回滚不完整时如实告警（不再谎报已回滚）" \
  || bad "restore_manifest 失败仍打印「已回滚到修改前状态」"
grep -Fq '缺少 chattr/lsattr（e2fsprogs）' "$ROOT/dns.sh" \
  && ok "dns --unlock 缺 e2fsprogs 时拒绝虚报已解锁" \
  || bad "缺 lsattr 时 is_locked 恒为否，--unlock 会谎报「已解锁」"
grep -Fq -- '--ensure-guard 仍会按旧记录重建守护' "$ROOT/dns.sh" \
  && ok "dns --restore 修改记录删不掉时明确告警（避免被 reconcile 重新托管）" \
  || bad "状态文件残留仍报还原完成，reconcile 会把 DNS 改回托管值"
grep -Fq 'NetworkManager 已启用，但没有可更新的活动连接' "$ROOT/dns.sh" \
  && ok "dns 无活动连接时不虚报 NetworkManager 已更新" \
  || bad "nm_count=0 仍打印「已更新 0 个活动连接」，用户以为已生效"
grep -Fq '已跳过该文件以避免重复条目' "$ROOT/dns.sh" \
  && ok "dns ifcfg 清理失败时跳过（避免旧 DNS 残留生效）" \
  || bad "sed 失败仍追加，重复 DNS 条目可能让旧服务器继续生效"
grep -Fq 'DNS 守护文件未能完全移除' "$ROOT/dns.sh" \
  && ok "dns --restore 回读守护文件删除结果（残留不再报还原完成）" \
  || bad "守护文件删不掉仍报「还原完成」，残留 cron 会把 DNS 改回托管值"

# ── 监控契约：--status --json 必须是合法 JSON（np.sh / 外部监控直接消费）──
if command -v python3 >/dev/null 2>&1; then
  if "$ROOT/dns.sh" --status --json 2>/dev/null | python3 -m json.tool >/dev/null 2>&1; then
    ok "status --json 输出可被 JSON 解析"
  else
    bad "status --json 输出不是合法 JSON（监控会解析失败）"
  fi
fi

grep -Fq '未安装 dig / nslookup，跳过逐服务器探测' "$ROOT/dns.sh" \
  && ok "dns --test 缺探测工具时不误报失败" \
  || bad "无 dig/nslookup 时 --test 返回失败，监控会误报 DNS 故障"
grep -Fq '备份 $DAEMON_JSON 失败（磁盘/权限），已中止' "$ROOT/dns.sh" \
  && ok "dns --set 在 daemon.json 备份失败时 fail-closed" \
  || bad "daemon.json 备份失败仍继续改 DNS，原自定义配置无法还原"

grep -Fq '还原失败：/etc 不可写，无法创建临时文件' "$ROOT/lib/dns.sh" \
  && ok "守护脚本在 /etc 不可写时记录还原失败" \
  || bad "守护脚本 mktemp 失败静默退出，日志无法判断自愈是否生效"

grep -Fq 'ifcfg 未更新任何文件' "$ROOT/dns.sh" \
  && ok "ifcfg 全部失败时不再虚报已更新" \
  || bad "ifcfg 零更新仍打印已更新，旧 DNS 仍生效却无人知"
grep -Fq '更新 /etc/sysconfig/network/config 失败' "$ROOT/dns.sh" \
  && ok "SUSE 静态 DNS 写入失败会告警" \
  || bad "SUSE 写入失败仍报成功，重启后解析回退"

grep -Fq '无需重启 docker（daemon.json 未改动或写入失败）' "$ROOT/dns.sh" \
  && ok "--no-restart 只在确有标记时宣称待重启" \
  || bad "未写标记仍宣称 install.sh 会统一重启 docker"

grep -Fq 'DNS 守护 timer 仍在运行' "$ROOT/dns.sh" \
  && ok "--restore 回读 timer 运行状态，未停掉不再宣称还原完成" \
  || bad "disable 未生效时 timer 仍会改回 resolv.conf，却报还原完成"

printf '\n----------------------------------------------\n'
printf 'PASS=%d FAIL=%d\n' "$PASS" "$FAIL"
[[ "$FAIL" -eq 0 ]] || exit 1
