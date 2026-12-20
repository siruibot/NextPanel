#!/usr/bin/env bash
#
# np.sh — 平台统一控制面（宿主侧）
#
# 把 引擎核心 / NextPanel / 智能CDN / 智能DNS / 自动更新 的状态与维护动作收敛到一个入口，
# 避免在 dns.sh / cdn.sh / tools/doctor.sh / docker exec 之间来回切换。
#
# 用法：
#   ./np.sh status [--json]     聚合状态（默认人类可读；--json 供监控/脚本）
#   ./np.sh reconcile           幂等收敛：重建系统 cron、恢复自动更新调度、（可选）CDN 全量同步
#   ./np.sh reconcile --cdn     同上，并执行一次 CDN 全量同步
#   ./np.sh doctor [参数]       转调 tools/doctor.sh
#   ./np.sh cdn [参数]          转调 cdn.sh（status / sync / autosync on|off ...）
#   ./np.sh dns [参数]          转调 dns.sh（--status / --ensure-guard / --set=...）
#   ./np.sh security [参数]     转调 security.sh（安全体检 / BBR / 一键加固）
#   ./np.sh autoupdate on|off|status  一键开关每日自动更新（持久化到 .env）
#   ./np.sh site-sync [参数]    转调 site-sync.sh（发布官网 / 差异检查 / 查看结果）
#   ./np.sh version             项目 / 面板 / 模式版本
#
# 退出码：status 在引擎核心未运行或面板端口不可达时返回 1，其余 0。
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT" || exit 1

LOG_TAG="platform"
# shellcheck source=lib/common.sh
. "$ROOT/lib/common.sh"

MODE="$(mode_detect)"
COMPOSE_FILE="$(mode_compose_file)"
CONTAINER="${NEXPANEL_CONTAINER:-${KANGLE_CONTAINER:-nextpanel}}"
MYSQL_CONTAINER="${MYSQL_CONTAINER:-mysql8}"
# 镜像内只有 /usr/bin/php74（没有 php 命令）：这里延迟探测，避免把固定值写死。
PHP_BIN="${NEXPANEL_PHP_BIN:-${KANGLE_PHP_BIN:-}}"
PLATFORM_CTL="/vhs/kangle/nodewww/webftp/crontab/platform_ctl.php"
STATE_DIR="${STATE_DIR:-/var/lib/nextpanel}"
# 非 root / 只读系统目录时回落到项目内 .state：否则 reconcile 无法创建锁文件，
# flock 会把「打不开锁文件」误报成「已有任务在运行」，收敛状态也写不出去。
if ! { mkdir -p "$STATE_DIR" 2>/dev/null && [[ -w "$STATE_DIR" ]]; }; then
  STATE_DIR="$ROOT/.state"
  mkdir -p "$STATE_DIR" 2>/dev/null || true
fi

ensure_php_bin() {
  [[ -n "$PHP_BIN" ]] || PHP_BIN="$(container_php_bin "$CONTAINER")"
}

usage() {
  help_header "$0"
}

docker_state() {
  local c="$1" out
  if ! command -v docker >/dev/null 2>&1; then
    printf 'absent\t-'
    return 0
  fi
  # 守护进程未运行时 inspect 同样失败：直接报 absent 会让监控以为面板从未安装，
  # 运维会去找容器而不是修 Docker，因此单独标识 docker-down。
  if ! docker info >/dev/null 2>&1; then
    printf 'docker-down\t-'
    return 0
  fi
  if ! docker inspect "$c" >/dev/null 2>&1; then
    printf 'absent\t-'
    return 0
  fi
  out="$(docker inspect --format '{{.State.Status}}\t{{if .State.Health}}{{.State.Health.Status}}{{else}}-{{end}}' "$c" 2>/dev/null || true)"
  [[ -n "$out" ]] || out="unknown\t-"
  printf '%s' "$out"
}

container_running() {
  [[ "$(docker inspect --format '{{.State.Running}}' "$1" 2>/dev/null || echo false)" == "true" ]]
}

port_code() {
  local url="$1"
  http_code "$url" 3
}

port_code_https() {
  local url="$1" code
  code="$(curl -sk -o /dev/null -m 3 -w '%{http_code}' "$url" 2>/dev/null)" || code=""
  printf '%s' "${code:-000}"
}

status_cmd() {
  local json=0 a
  # 未知参数不得静默忽略：监控脚本把 --jsn 之类笔误当普通参数时，会拿到
  # 人类可读文本并仍按退出码判定，故障被掩盖。仅接受 --json 并 fail-closed。
  for a in "$@"; do
    case "$a" in
      --json) json=1 ;;
      *)
        warn "status 不支持参数: $a（仅支持 --json）"
        usage
        exit 2
        ;;
    esac
  done
  ensure_php_bin

  local tmp
  tmp="$(mktemp -d 2>/dev/null)" || die "无法创建临时目录"

  local ks kh ms mh
  IFS=$'\t' read -r ks kh <<<"$(docker_state "$CONTAINER")"
  IFS=$'\t' read -r ms mh <<<"$(docker_state "$MYSQL_CONTAINER")"

  # 容器未运行时端口必然不可达：跳过 4 次 3 秒超时探测（总计可省十余秒），
  # 否则监控按 10s 超时抓取 status 会一直超时。值统一为 000，critical 仍会报错。
  local p80 p443 p3311 p3312
  if container_running "$CONTAINER"; then
    if command -v curl >/dev/null 2>&1; then
      p80="$(port_code 'http://127.0.0.1/')"
      p443="$(port_code_https 'https://127.0.0.1/')"
      p3311="$(port_code 'http://127.0.0.1:3311/')"
      p3312="$(port_code 'http://127.0.0.1:3312/')"
    else
      # 无 curl 时无法取得 HTTP 状态码（http_code 无 /dev/tcp 回退）：必须用 "-" 表示
      # 「未探测」。若记成 000，Python 侧会把 3312 == "000" 判成不可达，在精简主机上
      # 对健康面板持续误告警；doctor.sh 对缺 curl 也是「跳过」而非判失败，口径一致。
      p80="-"; p443="-"; p3311="-"; p3312="-"
    fi
  else
    p80="000"; p443="000"; p3311="000"; p3312="000"
  fi

  {
    printf 'generated_at\t%s\n' "$(date '+%Y-%m-%d %H:%M:%S')"
    printf 'mode\t%s\n' "$MODE"
    printf 'compose\t%s\n' "$COMPOSE_FILE"
    printf 'hostname\t%s\n' "$(hostname 2>/dev/null || echo unknown)"
    printf 'nextpanel_state\t%s\n' "$ks"
    printf 'nextpanel_health\t%s\n' "$kh"
    printf 'mysql_state\t%s\n' "$ms"
    printf 'mysql_health\t%s\n' "$mh"
    printf 'http_80\t%s\n' "$p80"
    printf 'http_443\t%s\n' "$p443"
    printf 'http_3311\t%s\n' "$p3311"
    printf 'http_3312\t%s\n' "$p3312"
    printf 'disk_free_kb\t%s\n' "$(df -Pk . 2>/dev/null | awk 'NR==2{print $4}' || echo 0)"
    printf 'disk_total_kb\t%s\n' "$(df -Pk . 2>/dev/null | awk 'NR==2{print $2}' || echo 0)"
  } >"$tmp/meta.kv"

  # reconcile 的结果此前只写不读：监控只能翻 /var/lib/nextpanel/reconcile.status。
  # 并入 meta，让 status --json 能直接反映「上次收敛是否失败」。
  if [[ -f "$STATE_DIR/reconcile.status" ]]; then
    local rc_time rc_failed rc_cdn
    rc_time="$(sed -n 's/^TIME=//p' "$STATE_DIR/reconcile.status" 2>/dev/null | head -1)"
    rc_failed="$(sed -n 's/^FAILED=//p' "$STATE_DIR/reconcile.status" 2>/dev/null | head -1)"
    rc_cdn="$(sed -n 's/^CDN_SYNC=//p' "$STATE_DIR/reconcile.status" 2>/dev/null | head -1)"
    printf 'reconcile_time\t%s\n' "${rc_time:-}" >>"$tmp/meta.kv"
    printf 'reconcile_failed\t%s\n' "${rc_failed:-0}" >>"$tmp/meta.kv"
    printf 'reconcile_cdn\t%s\n' "${rc_cdn:-0}" >>"$tmp/meta.kv"
  fi

  # 仅在配置了 SITE_SYNC_TARGET 时展示官网发布状态，避免未启用时的噪声
  if [[ -n "$(dotenv_get SITE_SYNC_TARGET "$ROOT/.env" 2>/dev/null)" && -x "$ROOT/site-sync.sh" ]]; then
    local site_line=""
    site_line="$("$ROOT/site-sync.sh" --status 2>/dev/null \
      | awk -F= '/^STATE=/{s=$2} /^TIME=/{t=$2; sub(/T/," ",t)} END{if(s) printf "%s  %s", t, s; else print "尚未执行"}' || true)"
    printf 'site_sync\t%s\n' "$site_line" >>"$tmp/meta.kv"
  fi

  if container_running "$CONTAINER"; then
    docker exec "$CONTAINER" "$PHP_BIN" "$PLATFORM_CTL" status --json >"$tmp/platform.json" 2>"$tmp/platform.json.err" || true
  else
    printf '{"ok":false,"error":"nextpanel 容器未运行"}\n' >"$tmp/platform.json"
  fi

  if container_running "$CONTAINER"; then
    "$ROOT/cdn.sh" status --json >"$tmp/cdn.json" 2>"$tmp/cdn.json.err" || true
    ./dns.sh --status --json >"$tmp/dns.json" 2>"$tmp/dns.json.err" || true
  else
    printf '{"ok":false,"error":"nextpanel 容器未运行"}\n' >"$tmp/cdn.json"
    ./dns.sh --status --json >"$tmp/dns.json" 2>"$tmp/dns.json.err" || true
  fi

  "$ROOT/np-auto-update.sh" --status >"$tmp/auto-update.txt" 2>/dev/null || true
  "$ROOT/security.sh" --check --json >"$tmp/security.json" 2>/dev/null || true

  local py=""
  py="$(command -v python3 2>/dev/null || command -v python 2>/dev/null || true)"

  if [[ -z "$py" ]]; then
    [[ "$json" -eq 1 ]] && die "--json 需要 python3 或 python（jq 仅用于解析 daemon.json，不能生成状态 JSON）"
    # 无 Python 时降级为最小文本输出；但退出码必须与 --json 口径一致，
    # 否则编排/监控在缺 Python 的主机上永远收到 0，故障被判成健康。
    local f_rc=0
    [[ "$ks" == "running" ]] || f_rc=1
    # 与 --json 的 critical 口径对齐：容器 running 但面板 3312 不可达同样是故障。
    # 无 curl 时 p3312 为 "-"（未探测），不能按 000 判失败。
    [[ "$p3312" == "000" ]] && f_rc=1
    # 与 --json 的 critical 口径对齐：全量模式下 MySQL 停止 / running 但 unhealthy
    # 同样是故障，文本降级不能只检查引擎核心就返回 0。
    if [[ "$ks" == "running" && "$MODE" == "full" ]]; then
      if [[ "$ms" != "running" && "$ms" != "absent" ]]; then
        f_rc=1
      elif [[ "$ms" == "running" && "$mh" == "unhealthy" ]]; then
        f_rc=1
      fi
    fi
    echo "模式: $MODE  编排: $COMPOSE_FILE"
    echo "引擎核心: $ks/$kh  panel: $p3312  3311: $p3311"
    echo "详情: ./np.sh status --json（需要 python3）"
    rm -rf "$tmp"
    return "$f_rc"
  fi

  "$py" - "$tmp" "$json" <<'PY'
# -*- coding: utf-8 -*-
from __future__ import print_function, unicode_literals
import io, json, os, sys

# Python 2（CentOS 7 等）的 stdout 默认编码可能是 ASCII，打印中文 JSON 会直接
# 抛 UnicodeEncodeError。这里统一成 UTF-8 文本流，文件读取也显式按 UTF-8。
if sys.version_info[0] < 3:
    import codecs
    sys.stdout = codecs.getwriter("utf-8")(sys.stdout)
    sys.stderr = codecs.getwriter("utf-8")(sys.stderr)

tmp, want_json = sys.argv[1], sys.argv[2] == "1"

meta = {}
with io.open(os.path.join(tmp, "meta.kv"), encoding="utf-8") as f:
    for line in f:
        k, _, v = line.rstrip("\n").partition("\t")
        meta[k] = v

def load(name):
    path = os.path.join(tmp, name)
    try:
        with io.open(path, encoding="utf-8") as f:
            data = json.load(f)
        if isinstance(data, dict) and "error" not in data:
            data.setdefault("ok", True)
        return data
    except Exception:
        err = ""
        try:
            with io.open(path + ".err", encoding="utf-8", errors="replace") as f:
                err = f.read().strip()
        except Exception:
            pass
        return {"ok": False, "error": err or ("无法解析 " + name)}

platform = load("platform.json")
cdn = load("cdn.json")
dns = load("dns.json")
auto = ""
try:
    with io.open(os.path.join(tmp, "auto-update.txt"), encoding="utf-8", errors="replace") as f:
        auto = f.read().strip()
except Exception:
    pass

security = load("security.json")

def num(v):
    try:
        return int(v)
    except Exception:
        return 0

disk_free = num(meta.get("disk_free_kb")) * 1024
disk_total = num(meta.get("disk_total_kb")) * 1024

critical = []
# Docker 守护进程未运行时容器/端口状态全部不可判定，直接点明根因，
# 避免同时堆出「引擎核心未运行 / 端口不可达」误导排查方向。
docker_down = meta.get("nextpanel_state") == "docker-down"
if docker_down:
    critical.append("Docker 守护进程未运行（无法判定容器与端口状态）")
else:
    if meta.get("nextpanel_state") != "running":
        critical.append("引擎核心未运行")
    if meta.get("http_3312") == "000":
        critical.append("面板端口 3312 不可达")
# 全量模式下 MySQL 停止 / 反复重启同样属于故障（面板与 phpMyAdmin 都依赖它）。
# 历史实现此处是空 pass，导致 --json 的 critical 永远不含 MySQL，监控据此判定「一切正常」。
# absent 仍放行：兼容极旧部署（容器可能被手工重命名）与外置数据库场景。
if not docker_down and meta.get("mode") == "full":
    if meta.get("mysql_state") not in ("running", "absent"):
        critical.append("MySQL 未运行（%s）" % (meta.get("mysql_state") or "未知"))
    # 容器 running 但 healthcheck 已 unhealthy：反复重启 / 初始化失败时容器状态
    # 仍是 running，只看 State.Status 会把「面板连不上库」判成健康。
    elif meta.get("mysql_state") == "running" and meta.get("mysql_health") == "unhealthy":
        critical.append("MySQL 健康检查未通过（容器 running 但 unhealthy）")

out = {
    "generated_at": meta.get("generated_at", ""),
    "mode": meta.get("mode", ""),
    "compose": meta.get("compose", ""),
    "host": {
        "hostname": meta.get("hostname", ""),
        "disk_free_bytes": disk_free,
        "disk_total_bytes": disk_total,
    },
    "critical": critical,
    "components": {
        "nextpanel": {"state": meta.get("nextpanel_state"), "health": meta.get("nextpanel_health"), "http_3311": meta.get("http_3311")},
        "panel": {"http_3312": meta.get("http_3312"), "platform": platform},
        "mysql": {"state": meta.get("mysql_state"), "health": meta.get("mysql_health")},
        "cdn": cdn,
        "dns": dns,
        "auto_update": {"status_text": auto},
        "reconcile": {
            "time": meta.get("reconcile_time", ""),
            "failed": num(meta.get("reconcile_failed")),
            "cdn_sync": num(meta.get("reconcile_cdn")),
        },
        "site_sync": {"status_text": meta.get("site_sync", "")},
        "security": security,
    },
}

if want_json:
    print(json.dumps(out, ensure_ascii=False, indent=2, sort_keys=True))
    sys.exit(1 if critical else 0)

def human_bytes(n):
    units = ["B", "KiB", "MiB", "GiB", "TiB"]
    n = float(n)
    for u in units:
        if n < 1024 or u == units[-1]:
            return "%.1f%s" % (n, u)
        n /= 1024.0

print("NextPanel 平台状态  %s" % out["generated_at"])
print("  模式: %s   编排: %s   主机: %s" % (out["mode"], out["compose"], out["host"]["hostname"]))
print("  引擎核心: %s/%s   3311 -> %s" % (meta.get("nextpanel_state"), meta.get("nextpanel_health"), meta.get("http_3311")))
ver = platform.get("version", "") if isinstance(platform, dict) else ""
print("  面板  : 3312 -> %s   版本: %s" % (meta.get("http_3312"), ver or "-"))
print("  MySQL : %s/%s" % (meta.get("mysql_state"), meta.get("mysql_health")))

if isinstance(cdn, dict) and cdn.get("ok"):
    print("  CDN   : 节点 %s / 失败 %s   本机: %s" % (
        cdn.get("nodes_total", "-"), cdn.get("nodes_failed", "-"), cdn.get("local_cdn_name", "-")))
else:
    print("  CDN   : %s" % (cdn.get("error", "不可用") if isinstance(cdn, dict) else "不可用"))

if isinstance(dns, dict) and dns.get("servers") is not None:
    print("  DNS   : %s   锁定=%s 守护=%s" % (
        dns.get("servers") or "-",
        "是" if dns.get("locked") else "否",
        "是" if dns.get("guard") else "否"))
else:
    print("  DNS   : %s" % (dns.get("error", "不可用") if isinstance(dns, dict) else "不可用"))

if isinstance(platform, dict) and platform.get("ok"):
    cert = platform.get("cert", {}) or {}
    cron = platform.get("cron", {}) or {}
    print("  证书  : pending=%s running=%s failed=%s" % (cert.get("pending", 0), cert.get("running", 0), cert.get("failed", 0)))
    print("  Cron  : enabled=%s failed=%s   站点=%s" % (cron.get("enabled", 0), cron.get("failed", 0), (platform.get("vhosts", {}) or {}).get("total", 0)))

print("  磁盘  : 可用 %s / 总 %s" % (human_bytes(disk_free), human_bytes(disk_total)))
if auto:
    first = auto.splitlines()[0]
    print("  自动更新: %s" % first)
if meta.get("site_sync"):
    print("  官网同步: %s" % meta.get("site_sync"))
if meta.get("reconcile_time"):
    print("  收敛检查: %s  失败项 %s" % (meta.get("reconcile_time"), meta.get("reconcile_failed", "0")))
if isinstance(security, dict) and "cc" in security:
    print("  安全  : BBR=%s/%s  fail2ban=%s  防火墙=%s  基线=%s" % (
        security.get("cc", "-"), security.get("qdisc", "-"),
        security.get("fail2ban", "-"), security.get("firewall", "-"),
        "是" if security.get("sysctl_baseline") else "否"))
if critical:
    print("  严重: " + "；".join(critical))
sys.exit(1 if critical else 0)
PY
  local rc=$?
  rm -rf "$tmp"
  return "$rc"
}

reconcile_cmd() {
  local do_cdn=0 a
  # 未知参数不得静默忽略：`reconcile --dcn` 笔误时原先会跳过 CDN 同步
  # 却仍返回成功，自动化会误以为已同步。仅接受 --cdn 并 fail-closed。
  for a in "$@"; do
    case "$a" in
      --cdn) do_cdn=1 ;;
      *)
        warn "reconcile 不支持参数: $a（仅支持 --cdn）"
        usage
        exit 2
        ;;
    esac
  done
  ensure_php_bin

  need_cmd docker || die "未找到 docker 命令"
  container_running "$CONTAINER" || die "容器 $CONTAINER 未运行"

  ensure_state_dir
  if need_cmd flock; then
    exec 9>"$STATE_DIR/platform.lock"
    flock -n 9 || die "已有 reconcile 任务在运行"
    # upgrade.sh / np-auto-update.sh 持有的是 upgrade.lock，与 platform.lock 不是同一把锁。
    # 不探测它就会在容器重建期间执行 docker exec 健康检查，把「升级中」误报成故障。
    exec 7>"$STATE_DIR/upgrade.lock"
    flock -n 7 || die "已有升级任务在运行（upgrade.lock 被占用），请稍后重试"
  fi

  local failed=0 tmp
  tmp="$(mktemp -d 2>/dev/null)" || die "无法创建临时目录"

  log "1/4 重建系统计划任务（cronresync）"
  if docker exec "$CONTAINER" "$PHP_BIN" /vhs/kangle/nodewww/webftp/framework/cronresync.php >"$tmp/cron.log" 2>&1; then
    ok "cronresync 完成"
  else
    warn "cronresync 失败，详见 $tmp/cron.log"
    failed=$((failed + 1))
  fi

  log "2/4 校准自动更新调度"
  if env_truthy "$(dotenv_get AUTO_UPDATE)"; then
    if [[ "${EUID:-$(id -u)}" -ne 0 ]]; then
      # 非 root 无法写 /etc/systemd 或 /etc/cron.d；此前仍调用 --install-schedule，
      # 必然失败并计入 failed，导致只读巡检类 reconcile 恒定返回失败。
      # 与下一步 DNS 守护口径一致：明确跳过，不计失败。
      ok "自动更新已开启，非 root 跳过调度安装（需 root）"
    elif "$ROOT/np-auto-update.sh" --install-schedule >"$tmp/auto.log" 2>&1; then
      ok "自动更新定时任务已就绪"
    else
      warn "自动更新调度安装失败，详见 $tmp/auto.log"
      failed=$((failed + 1))
    fi
  else
    # 未显式开启（缺省或 AUTO_UPDATE=0）时，reconcile 必须把已存在的调度移除，
    # 否则「关了仍每天跑」；此前只跳过，未收敛到关闭状态。
    if [[ "${EUID:-$(id -u)}" -eq 0 ]]; then
      if "$ROOT/np-auto-update.sh" --remove-schedule >"$tmp/auto.log" 2>&1; then
        ok "AUTO_UPDATE=0，自动更新调度已移除"
      else
        warn "自动更新调度移除失败，详见 $tmp/auto.log"
        failed=$((failed + 1))
      fi
    else
      ok "AUTO_UPDATE=0，跳过（非 root 无法移除系统调度）"
    fi
  fi

  # 官方安全补丁自动同步调度（默认开启，独立于仓库自动更新）
  local _spv=""
  _spv="$(dotenv_get SECURITY_PATCH_SYNC "$ROOT/.env" 2>/dev/null || true)"
  [[ -n "$_spv" ]] || _spv=1
  if env_truthy "$_spv"; then
    if [[ "${EUID:-$(id -u)}" -ne 0 ]]; then
      ok "安全补丁自动同步已开启，非 root 跳过调度安装（需 root）"
    elif [[ -x "$ROOT/tools/security-patch-sync.sh" ]] && "$ROOT/tools/security-patch-sync.sh" --install-schedule >"$tmp/patch.log" 2>&1; then
      ok "安全补丁自动同步定时任务已就绪"
    else
      warn "安全补丁自动同步调度安装失败，详见 $tmp/patch.log"
      failed=$((failed + 1))
    fi
  else
    if [[ "${EUID:-$(id -u)}" -eq 0 && -x "$ROOT/tools/security-patch-sync.sh" ]]; then
      if "$ROOT/tools/security-patch-sync.sh" --remove-schedule >"$tmp/patch.log" 2>&1; then
        ok "SECURITY_PATCH_SYNC=0，安全补丁自动同步调度已移除"
      else
        warn "安全补丁自动同步调度移除失败，详见 $tmp/patch.log"
        failed=$((failed + 1))
      fi
    else
      ok "SECURITY_PATCH_SYNC=0，跳过（非 root 无法移除系统调度）"
    fi
  fi

  log "3/4 DNS 守护自愈（按历史配置重建）"
  if [[ "${EUID:-$(id -u)}" -ne 0 ]]; then
    # 非 root 无法写 /usr/local/sbin 与系统定时器，退回只读检查
    if grep -q '"guard":true' <<< "$(./dns.sh --status --json 2>/dev/null)"; then
      ok "DNS 守护已安装（非 root：仅检查）"
    else
      warn "DNS 守护未安装；需 root 运行 ./np.sh reconcile 或 ./dns.sh --set=<preset>"
    fi
  else
    local dns_rc=0
    ./dns.sh --ensure-guard >"$tmp/dns.log" 2>&1 || dns_rc=$?
    if [[ "$dns_rc" -eq 0 ]]; then
      ok "DNS 守护已就绪"
    elif [[ "$dns_rc" -eq 3 ]]; then
      ok "未启用 DNS 托管，跳过守护自愈"
    else
      warn "DNS 守护自愈失败，详见 $tmp/dns.log"
      failed=$((failed + 1))
    fi
  fi

  log "4/4 平台健康"
  if container_running "$CONTAINER" && docker exec "$CONTAINER" "$PHP_BIN" "$PLATFORM_CTL" health >"$tmp/health.log" 2>&1; then
    ok "面板数据层与外置依赖正常"
  else
    warn "面板健康检查未通过，详见 $tmp/health.log"
    failed=$((failed + 1))
  fi

  if [[ "$do_cdn" -eq 1 ]]; then
    log "附：CDN 全量同步"
    if "$ROOT/cdn.sh" sync >"$tmp/cdn.log" 2>&1; then
      ok "CDN 全量同步完成"
    else
      warn "CDN 同步失败，详见 $tmp/cdn.log"
      failed=$((failed + 1))
    fi
  fi

  # 原子写：np.sh status --json / 外部监控可能正在并发读取，直接覆盖会读到半截内容，
  # 导致 reconcile_failed 被解析成 0 或空（把失败误报成正常）。
  {
    printf 'TIME=%s\n' "$(date '+%Y-%m-%d %H:%M:%S')"
    printf 'FAILED=%s\n' "$failed"
    printf 'CDN_SYNC=%s\n' "$do_cdn"
  } | atomic_write "$STATE_DIR/reconcile.status" 0644 || warn "写入 reconcile.status 失败"

  if [[ "$failed" -gt 0 ]]; then
    warn "reconcile 完成，$failed 项失败；状态: $STATE_DIR/reconcile.status"
    rm -rf "$tmp"
    return 1
  fi

  ok "reconcile 完成；状态: $STATE_DIR/reconcile.status"
  rm -rf "$tmp"
  return 0
}

# 一键开关自动更新：既要改 .env（reconcile 依据它决定是否恢复调度），
# 也要立即装 / 卸定时任务，避免「关了还跑、开了没任务」。
autoupdate_cmd() {
  local action="${1:-status}"

  case "$action" in
    status)
      exec "$ROOT/np-auto-update.sh" --status
      ;;
    on|off)
      [[ -f "$ROOT/.env" ]] || die "未找到 .env，请先执行 ./install.sh"
      # 先写 .env 再落实系统调度：.env 是 reconcile 的收敛依据。
      # 历史实现先改调度后写 .env，一旦 .env 写入失败，下一次 reconcile 会按
      # 旧值把调度改回去（典型：`autoupdate off` 移除成功但 .env 仍为 1，
      # 随后定时任务被重新装回，用户以为关不掉）。
      if [[ "$action" == "on" ]]; then
        dotenv_set AUTO_UPDATE 1 "$ROOT/.env" || die "写入 .env 失败（自动更新保持关闭）"
        "$ROOT/np-auto-update.sh" --install-schedule \
          || die "已标记开启（AUTO_UPDATE=1），但定时任务安装失败；请运行 ./np.sh reconcile 或 ./np-auto-update.sh --install-schedule"
        ok "自动更新已开启（AUTO_UPDATE=1）"
      else
        dotenv_set AUTO_UPDATE 0 "$ROOT/.env" || die "写入 .env 失败（自动更新保持开启）"
        "$ROOT/np-auto-update.sh" --remove-schedule \
          || die "已标记关闭（AUTO_UPDATE=0），但定时任务移除失败；请运行 ./np.sh reconcile 或 ./np-auto-update.sh --remove-schedule"
        ok "自动更新已关闭（AUTO_UPDATE=0）"
      fi
      ;;
    *)
      die "用法: $0 autoupdate on|off|status"
      ;;
  esac
}

version_cmd() {
  # 与 status/reconcile 一致：多余参数绝不静默忽略。`version --json` 之类的调用
  # 若被容忍，只会打印文本并退出 0，自动化按 JSON 解析时报错却找不到原因。
  [[ "$#" -eq 0 ]] || die "用法: $0 version（不支持额外参数）"
  local gitv="" pv=""
  ensure_php_bin
  gitv="$(git -C "$ROOT" describe --tags --always --dirty 2>/dev/null || git -C "$ROOT" rev-parse --short HEAD 2>/dev/null || echo unknown)"
  if container_running "$CONTAINER"; then
    pv="$(docker exec "$CONTAINER" "$PHP_BIN" "$PLATFORM_CTL" version --json 2>/dev/null || true)"
  fi
  printf '项目: %s\n模式: %s\n编排: %s\n' "$gitv" "$MODE" "$COMPOSE_FILE"
  [[ -n "$pv" ]] && printf '面板: %s\n' "$pv"
  return 0
}

cmd="${1:-status}"
shift || true

case "$cmd" in
  status)     status_cmd "$@" ;;
  reconcile)  reconcile_cmd "$@" ;;
  doctor)     exec "$ROOT/tools/doctor.sh" "$@" ;;
  cdn)        exec "$ROOT/cdn.sh" "$@" ;;
  dns)        exec "$ROOT/dns.sh" "$@" ;;
  security)   exec "$ROOT/security.sh" "$@" ;;
  autoupdate|auto-update) autoupdate_cmd "$@" ;;
  site-sync|sitesync) exec "$ROOT/site-sync.sh" "$@" ;;
  version)    version_cmd "$@" ;;
  -h|--help|help) usage ;;
  *) usage; exit 2 ;;
esac
