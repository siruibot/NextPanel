#!/usr/bin/env bash
#
# tests/platform-test.sh — 平台控制面回归（离线）
#
# 覆盖：
#   - np.sh 语法 / 子命令接线
#   - status --json 输出可解析，且包含 kangle/panel/cdn/dns/auto_update
#   - 无 Docker 环境下优雅降级（不崩溃，关键项标记 critical）
#   - common.sh 的 json_escape / atomic_write / dotenv_get
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PASS=0
FAIL=0

ok()  { printf '\033[1;32m[PASS]\033[0m %s\n' "$*"; PASS=$((PASS + 1)); }
bad() { printf '\033[1;31m[FAIL]\033[0m %s\n' "$*"; FAIL=$((FAIL + 1)); }
has() { grep -q -- "$2" "$ROOT/$1"; }
has_fixed() { grep -qF -- "$2" "$ROOT/$1"; }

if bash -n "$ROOT/np.sh" 2>/dev/null; then ok "np.sh 语法通过"; else bad "np.sh 语法错误"; fi

for pat in 'status)' 'reconcile)' 'doctor)' 'version)'; do
  has np.sh "$pat" && ok "np.sh 子命令: $pat" || bad "np.sh 缺子命令: $pat"
done

has data/kangle/nodewww/webftp/crontab/platform_ctl.php 'function platform_status' \
  && ok "platform_ctl 提供 status 聚合" || bad "platform_ctl 缺 status"
has np.sh 'platform_ctl.php' && ok "np.sh 复用容器内 platform_ctl" || bad "np.sh 未接线 platform_ctl"
has lib/common.sh 'atomic_write' && ok "common 提供 atomic_write" || bad "common 缺 atomic_write"
has lib/common.sh 'dotenv_get' && ok "common 提供 dotenv_get" || bad "common 缺 dotenv_get"

# 在临时副本执行真实 Makefile，PATH 中只放记录调用的替身。
php_test_fixture() (
  local work runner
  runner=$(command -v make) || exit 1
  work=$(mktemp -d) || exit 1
  trap 'rm -rf "$work"' EXIT
  cd "$work" || exit 1
  mkdir -p bin tests/php || exit 1
  cp "$ROOT/Makefile" . || exit 1
  for file in "$ROOT"/tests/php/*_test.php; do
    : > "tests/php/${file##*/}" || exit 1
  done
  run_target() { PATH="$PWD/bin" "$runner" -s "$1" >output 2>&1; }
  if run_target php-test || ! grep -q '缺少 php' output; then exit 1; fi
  cat >bin/php <<'PHP'
#!/bin/bash
echo "$1" >>calls
[[ -f $1 && $1 != "${FAIL_AT:-}" ]] || exit 17
PHP
  chmod +x bin/php || exit 1
  : >tests/php/unlisted_test.php
  if run_target php-test || ! grep -qF '未注册：tests/php/unlisted_test.php' output || [[ -e calls ]]; then exit 1; fi
  mv tests/php/unlisted_test.php unused || exit 1
  export FAIL_AT=tests/php/url_test.php
  if run_target php-test || [[ $(<calls) != $'tests/php/path_test.php\ntests/php/url_test.php' ]]; then exit 1; fi
  unset FAIL_AT
  : >calls
  run_target php-test || exit 1
  printf '%s\n' tests/php/*_test.php | grep -vF 'tests/php/web_backup_roundtrip_test.php' | sort >expected || exit 1
  sort calls | cmp -s expected - || exit 1
  : >calls
  run_target backup-roundtrip-test && [[ $(<calls) == tests/php/web_backup_roundtrip_test.php ]]
)
php_test_fixture && ok 'php-test 失败退出、执行清单与独立备份' || bad 'php-test 隔离回归'

# ── dotenv_get：引号 / CRLF（Windows 编辑过的 .env）──
tmpd="$(mktemp -d 2>/dev/null || echo /tmp/ep-dotenv-test)"
mkdir -p "$tmpd"
printf 'A="x y"\r\nB=\x27z\x27\r\nC=plain\r\n' > "$tmpd/env"
(
  # shellcheck source=lib/common.sh
  . "$ROOT/lib/common.sh"
  [[ "$(dotenv_get A "$tmpd/env")" == "x y" ]]
) && ok "dotenv_get 解析双引号 + CRLF" || bad "dotenv_get 双引号/CRLF 解析异常"
(
  . "$ROOT/lib/common.sh"
  [[ "$(dotenv_get B "$tmpd/env")" == "z" ]]
) && ok "dotenv_get 解析单引号" || bad "dotenv_get 单引号解析异常"
rm -rf "$tmpd"
has lib/compose.sh 'dotenv_get "\$1" .env' && ok ".env 读取统一走 dotenv_get" || bad ".env 读取仍重复实现"

# ── dotenv_set：原地更新且不产生重复键 ──
tmpd="$(mktemp -d 2>/dev/null || echo /tmp/ep-dotenv-set-test)"
mkdir -p "$tmpd"
printf 'A=1\nAUTO_UPDATE=1\nB=2\n' > "$tmpd/env"
(
  # shellcheck source=lib/common.sh
  . "$ROOT/lib/common.sh"
  dotenv_set AUTO_UPDATE 0 "$tmpd/env" || exit 1
  [[ "$(dotenv_get AUTO_UPDATE "$tmpd/env")" == "0" ]] || exit 1
  [[ "$(dotenv_get A "$tmpd/env")" == "1" ]] || exit 1
  [[ "$(grep -c '^AUTO_UPDATE=' "$tmpd/env")" -eq 1 ]] || exit 1
  [[ "$(stat -c %a "$tmpd/env" 2>/dev/null)" == "600" ]] || exit 1
) && ok "dotenv_set 更新键、去重并保持 0600" || bad "dotenv_set 更新/去重/权限异常"
rm -rf "$tmpd"

has np.sh 'autoupdate|auto-update)' && ok "np.sh 提供 autoupdate 子命令" || bad "np.sh 缺 autoupdate 子命令"
has np.sh 'dotenv_set AUTO_UPDATE 1' && ok "autoupdate on 持久化开关" || bad "autoupdate on 未写 .env"
has np.sh 'dotenv_set AUTO_UPDATE 0' && ok "autoupdate off 持久化开关" || bad "autoupdate off 未写 .env"
has np.sh 'AUTO_UPDATE=0，自动更新调度已移除' \
  && ok "reconcile 关闭时移除调度" || bad "reconcile 关闭后仍保留调度"
has np-auto-update.sh 'mkdir -p /etc/cron.d' \
  && ok "cron.d 目录缺失时自动补齐" || bad "cron.d 缺失会安装失败"
has np-auto-update.sh '自动更新已开启但未安装调度' \
  && ok "自动更新状态校验调度真实性" || bad "状态只读 .env 会误报已启用"
has np.sh 'reconcile_failed' \
  && ok "status 读取 reconcile 最近结果" || bad "reconcile 结果只写不读"
grep -Fq 'read -r -p "$1 [y/N]: " ans || true' "$ROOT/upgrade.sh" \
  && ok "非交互取消升级不会因 unbound variable 崩溃" || bad "upgrade confirm 未兜底 read 失败"
grep -Fq 'STATE_DIR="$PROJECT_DIR/.state"' "$ROOT/site-sync.sh" \
  && ok "site-sync 状态目录回落并创建" || bad "site-sync 回落目录未创建"
grep -Fq 'STATE_DIR="$PROJECT_DIR/.state"' "$ROOT/np-auto-update.sh" \
  && ok "auto-update 状态目录回落并创建" || bad "auto-update 回落目录未创建"
has np.sh '"reconcile": {' \
  && ok "status --json 暴露 reconcile 状态" || bad "status JSON 缺 reconcile"
grep -Fq 'STATE_DIR="$ROOT/.state"' "$ROOT/np.sh" \
  && ok "非 root 时状态目录回落到项目内" || bad "非 root 时锁/状态写入会误报"
has lib/common.sh 'prune_backups()' && ok "common 提供备份保留原语" || bad "common 缺 prune_backups"
has lib/common.sh 'git_fetch_timeout()' && ok "common 提供带超时 git fetch" || bad "common 缺 git_fetch_timeout"
has np-auto-update.sh 'git_fetch_timeout --prune' && ok "auto-update 限制 fetch 时长" || bad "auto-update fetch 无超时"
has upgrade.sh 'git_fetch_timeout origin' && ok "upgrade 限制 fetch 时长" || bad "upgrade fetch 无超时"
has install.sh '--backup-keep' && ok "install.sh 支持 --backup-keep" || bad "install.sh 缺备份保留参数"
has upgrade.sh 'prune_backups "backups"' && ok "upgrade.sh 接入备份保留" || bad "upgrade.sh 未清理旧备份"
# 临时副本只允许调用白名单工具和替身；按顺序核对停机、备份和恢复次数。
upgrade_case() (
  local work rc=0 cmd
  work=$(mktemp -d) || exit 1
  trap 'rm -rf "$work"' EXIT
  cd "$work" && mkdir bin lib && cp "$ROOT/upgrade.sh" . || exit 1
  touch docker-compose.yml .env trace || exit 1
  for cmd in bash dirname date df awk chmod rm du cut head grep sed touch; do
    ln -s "$(command -v "$cmd")" bin/ || exit 1
  done
  cat > lib/compose.sh <<'EOF'
# exec 后重新加载此库，进程 PID 不变，且必须继承外层基线和 stash。
if [[ $FAULT == selfupdate ]]; then
  if [[ -f outer_pid ]]; then
    [[ $$ == "$(<outer_pid)" && $UPGRADE_INNER == 1 && $UPGRADE_BASE_HEAD == old && $UPGRADE_STASH_NAME == "$(<stash)" ]] || exit 41
    echo inner >> trace
  else
    echo "$$" > outer_pid
    echo outer >> trace
  fi
fi
compose_detect() { DC=(docker compose); }
compose_mode_args() { MAIN_COMPOSE=docker-compose.yml; COMPOSE_ARGS=(); INSTALL_MODE=cdn; }
wait_healthy() {
  [[ $1 == nextpanel ]] || return 1
  case $FAULT in
    unhealthy) echo check >> trace; return 1 ;;
    running|stopped|missing|paused|restarting) echo check >> trace; return 2 ;;
    health) grep -q reset trace ;;
  esac
}
wait_port() { :; }
EOF
  cat > bin/mock <<'EOF'
#!/bin/bash
case ${0##*/}:$1 in
  git:rev-parse) if [[ ( $FAULT == pull || $FAULT == selfupdate ) && ! -f merged ]]; then echo old; else echo base; fi ;;
  git:merge) echo merge >> trace; touch merged ;;
  git:reset) [[ $2 == --hard && $3 == old ]] || exit 5; echo reset >> trace; [[ $FAULT != reset ]] || exit 5; rm -f merged ;;
  git:diff)
    [[ $FAULT != local ]] || exit 1
    if [[ $FAULT == selfupdate ]]; then
      [[ -f stash ]] || exit 1
      [[ $* != 'diff --quiet old HEAD -- upgrade.sh' ]] || exit 1
    fi ;;
  git:stash)
    case $2 in
      list) if [[ $FAULT == selfupdate ]]; then echo "$(<stash)"; else echo saved; fi ;;
      pop) echo pop >> trace; rm -f stash ;;
      push) echo push >> trace; echo "$4" > stash ;;
    esac ;;
  docker:inspect)
    echo inspect >> trace
    [[ $4 == nextpanel && $FAULT != missing ]] || exit 1
    case $3 in
      '{{.State.Running}}') if [[ $FAULT == stopped ]]; then echo false; else echo true; fi ;;
      '{{.State.Status}}') if [[ $FAULT == stopped ]]; then echo exited; else echo "$FAULT"; fi ;;
      *) exit 1 ;;
    esac ;;
  mkdir:*) [[ $FAULT != mkdir ]] || exit 31; exec /bin/mkdir "$@" ;;
  mktemp:*) echo probe >> trace; case $FAULT in probe|pull|unchanged|selfupdate) exit 32 ;; esac; exec /usr/bin/mktemp "$@" ;;
  docker:compose)
    echo "$2" >> trace
    case $2:$FAULT in
      down:down|down:local|down:unhealthy|down:running|down:stopped|down:missing|down:paused|down:restarting) exit 33 ;;
      down:INT) kill -INT "$PPID" ;;
      up:rebuild) exit 34 ;;
      up:TERM) if ! grep -q reset trace; then kill -TERM "$PPID"; fi ;;
    esac ;;
  tar:-czf) echo tar >> trace; : > "$2" ;;
  tar:-tzf) [[ $FAULT != tar ]] || exit 35 ;;
  sha256sum:*) case $FAULT in checksum|reset) exit 36 ;; esac ;;
esac
exit 0
EOF
  chmod +x bin/mock || exit 1
  for cmd in git docker mkdir mktemp tar sha256sum; do ln -s mock "bin/$cmd" || exit 1; done
  local base=old stash=saved inner=1
  if [[ $1 == local ]]; then base=base; stash=''; fi
  if [[ $1 == unchanged ]]; then base=base; fi
  if [[ $1 == pull || $1 == selfupdate ]]; then inner=0; base=''; stash=''; fi
  env -i PATH="$work/bin" UPGRADE_INNER="$inner" UPGRADE_BASE_HEAD="$base" UPGRADE_STASH_NAME="$stash" FAULT="$1" \
    bash upgrade.sh ${4:-} >log 2>&1 || rc=$?
  [[ $rc == "$2" && $(paste -sd, trace) == "$3" && ! -f merged && ! -f stash ]] || exit 1
  if [[ $1 == unhealthy || $1 == stopped || $1 == missing || $1 == paused || $1 == restarting ]]; then
    grep -q 'nextpanel.*服务可能未恢复' log && ! grep -Eq '已回滚到|已恢复到|升级完成' log
  elif [[ $1 == running || $1 == health ]]; then
    grep -q '已恢复到' log
  elif [[ $1 == reset || $1 == rebuild ]]; then
    grep -q '请手动执行' log && ! grep -Eq '已回滚到|已恢复到' log
  fi
)
while read -r fault code calls opt; do
  upgrade_case "$fault" "$code" "$calls" "$opt" && ok "升级恢复: $fault" || bad "升级恢复: $fault"
done <<'EOF'
mkdir 31 reset,pop
probe 32 probe,reset,pop
paused 33 probe,down,reset,up,check,inspect,pop
restarting 33 probe,down,reset,up,check,inspect,pop
pull 32 merge,probe,reset
selfupdate 32 outer,push,merge,inner,probe,reset,pop --yes
unchanged 32 probe,pop --no-pull
down 33 probe,down,reset,up,pop
local 33 probe,down,up --no-pull
unhealthy 33 probe,down,reset,up,check,pop
running 33 probe,down,reset,up,check,inspect,pop
stopped 33 probe,down,reset,up,check,inspect,pop
missing 33 probe,down,reset,up,check,inspect,pop
INT 130 probe,down,reset,up,pop
TERM 143 down,up,reset,up,pop --no-backup
tar 35 probe,down,tar,reset,up,pop
checksum 36 probe,down,tar,reset,up,pop
reset 36 probe,down,tar,reset,pop
rebuild 34 down,up,reset,up,pop --no-backup
health 1 down,up,reset,up,pop --no-backup
success 0 probe,down,tar,up,pop
EOF

# set -e 下用 `|| rc=$?` 捕获健康检查失败，否则会跳过回退探测与 rollback
grep -Fq 'wait_healthy nextpanel 60 || HC_RC=$?' "$ROOT/upgrade.sh" && ok "upgrade 健康检查失败不中断回滚" || bad "upgrade 健康检查失败会因 set -e 提前退出"
has kangle/entrypoint.sh 'if openssl req -x509' && ok "默认证书失败不阻断启动" || bad "默认证书生成未做失败兜底"
has kangle/entrypoint.sh 'pure-ftpd start failed' && ok "FTP 启动失败不阻断 kangle" || bad "FTP 启动失败会中断容器"
has kangle/entrypoint.sh 'sync_flow cron write failed' && ok "sync_flow cron 写失败仅告警" || bad "sync_flow cron 写失败会中断启动"
has kangle/entrypoint.sh 'geo seed data write failed' && ok "geo 种子写失败仅告警" || bad "geo 种子写失败会中断启动"
has lib/mysql.sh 'stop mysql ' && ok "MySQL 重置按 compose 服务名停机" || bad "MySQL 重置仍用容器名停机"
has lib/mysql.sh 'mysql_resume_resident' \
  && ok "MySQL 重置失败会恢复常驻容器" || bad "重置失败后数据库可能一直停机"
grep -Fq '^${_proj}-(nextpanel|kangle|mysql):' "$ROOT/uninstall.sh" \
  && ok "卸载清理匹配 compose 默认镜像名" || bad "卸载会漏删 nextpanel / 旧 easypanel 镜像"
grep -Fq 'config --images' "$ROOT/uninstall.sh" \
  && ok "卸载 --purge-images 只删本项目引用的基础镜像" || bad "卸载会误删同机其它项目的 mysql/php 镜像"
grep -Fq "KANGLE_MODE=\"cdn\" 或 'cdn'" "$ROOT/tools/doctor.sh" \
  && ok "doctor 读取 .env 模式时兼容单/双引号" || bad "KANGLE_MODE='cdn' 会让 doctor 误判为全量模式"
has tools/doctor.sh '最新备份不可读' \
  && ok "doctor 区分备份不可读与损坏" || bad "doctor 会把权限问题误报为备份损坏"
has tools/doctor.sh 'https://127.0.0.1:443/' \
  && ok "doctor 443 使用 TLS 探活" || bad "doctor 443 仍先发明文 HTTP"
has tools/doctor.sh 'ERR_COUNT=0' \
  && ok "doctor 错误计数只保留纯数字" || bad "grep -c 的 0+退出码 1 会让错误计数失真"
has np-auto-update.sh '定时任务文件未能完全删除' \
  && ok "移除调度后回读确认真实删除" || bad "删除失败仍报「已移除」"
grep -Fq 'compgen -G "$STATE_DIR/sources.list.bak.*"' "$ROOT/mirror.sh" \
  && ok "mirror --restore 先确认备份存在" || bad "mirror --restore 会虚报已还原"
has mirror.sh '存在备份但未能还原' \
  && ok "mirror --restore 失败时明确报错" || bad "mirror --restore 失败仍报成功"
grep -Fq 'restore_latest "$src"' "$ROOT/mirror.sh" \
  && ok "mirror 还原复用安全原语（目录失败可回退）" || bad "mirror 还原仍先删后建，mv 失败会丢系统源"
grep -Fq '确认找到可用归档源后才禁用 mirrorlist' "$ROOT/mirror.sh" \
  && ok "mirror 先确认归档源再禁用 mirrorlist" || bad "mirror 可能注释掉 mirrorlist 却未写入新源（yum 无源可用）"
grep -Fq 'DEBIAN_CODENAME:-${VERSION_CODENAME:-}' "$ROOT/mirror.sh" \
  && ok "mirror 读取 Debian VERSION_CODENAME" || bad "最小化 Debian 换源写出无 suite 的坏源"
grep -Fq 'kangle-disabled' "$ROOT/mirror.sh" \
  && ok "mirror 处理 deb822 源并可回滚" || bad "Debian 12 换源只写 sources.list，旧源仍生效"
grep -Fq 'CODENAME-security' "$ROOT/mirror.sh" \
  && ok "mirror 支持 Debian bullseye 起的安全源命名" || bad "Debian 11+ EOL 后丢安全源"
grep -Fq 'MIRROR_RC=1' "$ROOT/mirror.sh" \
  && ok "mirror 换源失败时以非 0 退出（不再虚报完成）" || bad "换源失败仍打印完成并返回 0"
grep -Fq '部分条目未能还原' "$ROOT/mirror.sh" \
  && ok "mirror --restore 部分失败时以非 0 退出" || bad "部分还原失败仍返回 0，残留镜像源被当成已恢复"
grep -Fq '已中止换源（系统源未改动）' "$ROOT/mirror.sh" \
  && ok "mirror 无法备份 sources.list 时中止（不修改无备份的源）" \
  || bad "备份失败仍改写 sources.list，失败后无法回滚"
grep -Fq '已中止换源（仓库配置未改动）' "$ROOT/mirror.sh" \
  && ok "mirror 无法备份 yum 仓库目录时中止" \
  || bad "备份失败仍注释 mirrorlist，--restore 无原始内容可还原"
grep -Fq '脚本缺失、仓库被改坏或' "$ROOT/uninstall.sh" \
  && ok "卸载无条件清理自动更新调度" || bad "np-auto-update.sh 异常时调度会残留"
grep -Fq '[[ "$SITE_SYNC_SOURCE" == /* ]] && _site_src="$SITE_SYNC_SOURCE"' "$ROOT/install.sh" \
  && ok "install 支持绝对路径 site-sync-source" || bad "install 误判绝对路径源目录"
grep -Fq '但未检测到 cron/crond' "$ROOT/np-auto-update.sh" \
  && ok "cron 缺失时自动更新不再报已安装" || bad "cron 缺失仍报调度安装成功"
grep -Fq '容器未运行时端口必然不可达' "$ROOT/np.sh" \
  && ok "status 在容器停机时跳过端口探测" || bad "容器停机时 status 仍逐个超时探测"
has lib/bbr.sh 'MTU_PROBING=%s' \
  && ok "BBR 记录 mtu_probing 等附加键" || bad "BBR 回滚会残留优化参数"
has lib/bbr.sh 'net.ipv4.tcp_slow_start_after_idle=$prev_ss' \
  && ok "BBR 回滚恢复 slow_start_after_idle" || bad "BBR 回滚未恢复 slow_start_after_idle"
grep -Fq 'docker-compose.cdn.yml && -f install.sh && -f np.sh' "$ROOT/install.sh" \
  && ok "一键自举仅识别本仓库" || bad "自举会在其它项目目录误执行 install.sh"
has mysql/init/01-init.sh 'MYSQL_ROOT_PASSWORD 未设置' \
  && ok "MySQL 初始化不再回落弱口令" || bad "MySQL 初始化仍会写入弱口令 kangle"
grep -Fq 'manual-backup-*.tar.gz' "$ROOT/Makefile" \
  && ok "make backup 按 BACKUP_KEEP 轮转" || bad "make backup 会无限累积备份"
has install.sh '仅在 --dns-set=custom 时可用' \
  && ok "dns-servers 误用时会明确报错" || bad "dns-servers 会被静默忽略"
grep -Fq 'grep -qE "acme\.sh|renew_ssl\.sh"' "$ROOT/lib/acme.sh" \
  && ok "acme 续期不重复注入 cron" || bad "acme 会与 renew_ssl 重复续期"
has tools/doctor.sh '跳过端口探活' \
  && ok "doctor 无 curl 时不再误报端口" || bad "doctor 缺 curl 仍逐端口误报"
grep -Fq 'with io.open(path' "$ROOT/lib/common.sh" \
  && ok "daemon.json 写入兼容 python2" || bad "python2 下 daemon.json 写入会丢配置"
has lib/common.sh '读取既有配置必须 fail-closed' \
  && ok "daemon.json 语法错误时不清空原配置" || bad "daemon.json 非法时仍可能被覆盖"
has lib/common.sh '前导零必须四个字节一起拒绝' \
  && ok "IPv4 四段统一拒绝前导零" || bad "IPv4 仅首段拒绝前导零"
has np-auto-update.sh '未检测到 cron/crond（任务不会执行）' \
  && ok "自动更新状态区分 cron 未生效" || bad "自动更新状态会误报 cron 已计划"
has np.sh '先写 .env 再落实系统调度' \
  && ok "autoupdate 开关先写 .env 再改调度（reconcile 不会反向改回）" || bad "autoupdate 开关可能被 reconcile 反向恢复"
grep -Fq "cat .install_mode 2>/dev/null | tr -d" "$ROOT/Makefile" \
  && ok "make backup 正确识别 CDN 模式标记" || bad "make backup 会因换行误判安装模式"
grep -Fq 'if [ -f .install_mode ]; then targets=' "$ROOT/Makefile" \
  && ok "make backup 备份安装模式标记" || bad "make backup 丢失 .install_mode"
grep -Fq 'NONINTERACTIVE" -eq 1 || ! -t 0' "$ROOT/install.sh" \
  && ok "非 TTY 安装不再静默跳过 DNS" || bad "dns 确认会在无 TTY 时静默取消"
has tools/doctor.sh 'phpfpm-php' \
  && ok "doctor 巡检额外 PHP 容器" || bad "doctor 漏检额外 PHP 容器"
has tools/doctor.sh 'docker daemon 未运行（容器检查将跳过' \
  && ok "doctor 区分 daemon 停机与容器缺失" || bad "doctor 会把 daemon 停机误报为容器缺失"
has lib/os.sh '但未找到 docker 命令' \
  && ok "跳过安装 Docker 时校验真实可用性" || bad "SKIP_DOCKER_INSTALL 会无条件假装成功"
has add_php.sh '无法被 compose 解析' \
  && ok "add_php 覆盖 override 前先校验" || bad "add_php 可能写坏 override"
grep -Fq 'atomic_write "$EXT_DIR/tpl_$PHP_KEY/config.xml"' "$ROOT/add_php.sh" \
  && ok "add_php 原子写 ext 配置（中断不留半截 XML）" || bad "add_php 直接覆盖 ext 配置，中断会让 kangle 解析失败"
grep -Fq 'up -d "${FPM_KEYS[@]}"' "$ROOT/add_php.sh" \
  && ok "add_php 一并重建历史 fpm 版本（补挂载/容器名）" \
  || bad "只 up -d 新版本，旧 fpm 容器缺 zz-panel 挂载，扩展开关静默失效"
has add_php.sh '启动后 9000 端口不可达' \
  && ok "add_php 回读 fpm 9000 就绪后再报「已接入」" \
  || bad "up -d 成功即报已接入，容器崩溃重启时用户切版本只会得到 502"
has add_php.sh '重启引擎核心容器失败，PHP' \
  && ok "add_php 重启引擎核心失败时不再报「已接入」" \
  || bad "kangle 重启失败仍打印已接入，新 ext 配置实际未加载"
has mirror.sh '无需推导 centos 路径' \
  && ok "mirror --check 区分 deb 系源推导" || bad "deb 系会显示 centos 推导假故障"
grep -Fq 'EP_SESSION_IDLE=7200' "$ROOT/install.sh" \
  && ok "生成的 .env 覆盖模板全部变量" || bad "全新安装会持续提示缺少 EP_SESSION_IDLE"
grep -Fq "(^|_)nextpanel_net\$" "$ROOT/uninstall.sh" \
  && ok "卸载清理任意项目前缀的网络" || bad "改目录名后网络会残留"
has install.sh '已按引擎核心密码统一' \
  && ok "非交互下覆盖面板密码会提示" || bad "显式 --panel-pass 会被静默覆盖"
grep -Fq '仅支持 X.Y 两位标识' "$ROOT/install.sh" \
  && ok "安装期即拒绝三位 PHP 版本" || bad "8.10 会装到一半才失败"
grep -Fq 'restore_mode_marker()' "$ROOT/install.sh" \
  && ok "安装失败时恢复安装模式标记" || bad "失败后 .install_mode 会与实际编排不符"
grep -Fq 'UBUNTU_CODENAME' "$ROOT/lib/os.sh" \
  && ok "Docker 源适配 Ubuntu 衍生版代号" || bad "Mint/Pop 上官方 Docker 源会 404"
grep -Fq '*linuxmint*' "$ROOT/lib/os.sh" \
  && ok "Docker 源映射发行版衍生 ID" || bad "衍生版 ID 会拼出不存在的仓库路径"
grep -Fq 'if [[ "$FAMILY" != "rhel" ]]' "$ROOT/mirror.sh" \
  && ok "deb 系不产出 centos 源推导值" || bad "deb 系仍会写入无效 DOCKER_REPO"
has uninstall.sh 'docker.io' \
  && ok "purge-docker 覆盖发行版安装的 Docker" || bad "回退安装的 Docker 无法被卸载"
has uninstall.sh '未完全卸载' \
  && ok "卸载结果按真实状态汇总" || bad "卸载汇总会虚报已卸载"
grep -Fq "tr '[:upper:]' '[:lower:]'" "$ROOT/lib/common.sh" \
  && ok "安装模式标记大小写不敏感" || bad "CDN 大写标记会回落 full 并拉起 MySQL"

# 监控契约：np.sh status --json 必须是合法 JSON（退出码可为 1，表示存在 critical）
if command -v python3 >/dev/null 2>&1; then
  # 先落变量再解析：本脚本启用了 pipefail，np.sh 返回 1 会让管道整体判失败
  ep_json="$("$ROOT/np.sh" status --json 2>/dev/null || true)"
  if printf '%s' "$ep_json" | python3 -m json.tool >/dev/null 2>&1; then
    ok "ep status --json 输出可被 JSON 解析"
  else
    bad "ep status --json 输出不是合法 JSON（监控会解析失败）"
  fi
fi

# ── prune_backups：仅保留最近 N 份并清理 .sha256 ──
has np.sh '非 root 跳过调度安装' \
  && ok "reconcile 非 root 不再把调度安装失败计入失败项" \
  || bad "非 root reconcile 仍恒定报调度安装失败"
has Makefile '避免生成不一致快照' \
  && ok "make backup 停机失败时放弃快照" \
  || bad "make backup 停机失败仍会产出不一致备份"
has Makefile '服务未能恢复运行' \
  && ok "make backup 校验服务恢复运行" \
  || bad "make backup 可能在服务未恢复时仍报成功"
has uninstall.sh '容器未能停止，已中止卸载' \
  && ok "卸载在容器未停止时 fail-closed" \
  || bad "容器仍运行时会继续卸载并删除数据"
has site-sync.sh 'LOCK_DIR=' \
  && ok "site-sync 无 flock 时退回 mkdir 锁" \
  || bad "无 flock 时并发发布无互斥"
has lib/mysql.sh 'config --images' \
  && ok "MySQL 重置实例复用本项目镜像" \
  || bad "MySQL 重置硬编码 mysql:8，离线主机必然失败"
grep -Fq 'chmod 644 "$reset_sql"' "$ROOT/lib/mysql.sh" \
  && ok "MySQL 重置 SQL 容器内可读" \
  || bad "0600 重置 SQL 容器内 mysql 用户读不到"
has upgrade.sh 'systemctl start docker' \
  && ok "upgrade 区分 Docker 停机与未安装" \
  || bad "Docker 停机仍被报成未安装"
has upgrade.sh 'BACKUP_TARGETS+=(".install_mode")' \
  && ok "升级备份包含安装模式标记" \
  || bad "升级备份缺 .install_mode，手工恢复会误判模式"
has lib/compose.sh 'dev/tcp/127.0.0.1/' \
  && ok "wait_port 无 curl 时回退 /dev/tcp" \
  || bad "无 curl 时端口探测空等并误触发回滚"
has np.sh 'docker-down' \
  && ok "ep status 区分 Docker 停机与容器缺失" \
  || bad "Docker 守护进程停机被报成容器不存在"
has np.sh 'Docker 守护进程未运行（无法判定容器与端口状态）' \
  && ok "ep status 指明 Docker 停机为根因" \
  || bad "Docker 停机时仍堆出容器/端口故障，误导排查"
has np.sh '缺 Python 的主机上永远收到 0' \
  && ok "ep status 文本降级退出码与 JSON 一致" \
  || bad "缺 Python 时状态永远返回 0，故障被判成健康"
has np-auto-update.sh 'UPGRADE_LOCK_HELD=1' \
  && ok "自动更新持锁执行升级（消除探测后释放的竞态）" \
  || bad "探测后立即释放锁，并发升级会被误计为失败"
has upgrade.sh 'UPGRADE_LOCK_HELD' \
  && ok "upgrade 支持外层已持锁时跳过重复加锁" \
  || bad "外层持锁时 upgrade 仍重复加锁，必然自锁失败"
has upgrade.sh '自动回滚未完成' \
  && ok "回滚失败不再宣称「已回滚」" \
  || bad "git reset 失败仍报已回滚到旧版本"
has upgrade.sh '代码已回退到 $BASE_SHORT，但容器重建失败' \
  && ok "回滚后容器重建失败单独报告（不宣称已恢复）" \
  || bad "容器重建失败仍按「已回滚」收尾，服务实际未恢复"
has uninstall.sh '部分本地构建镜像未能删除' \
  && ok "卸载回读本地镜像删除结果" \
  || bad "docker rmi 失败仍报「本地构建镜像已删除」"
has uninstall.sh '项目网络仍存在（可能被其它容器占用）' \
  && ok "卸载回读项目网络删除结果（含带前缀网络名）" \
  || bad "网络未被删除仍报「容器与项目网络已移除」"
has uninstall.sh '自动更新调度文件未能完全删除' \
  && ok "卸载回读自动更新调度删除结果" \
  || bad "调度文件删不掉仍报「已移除自动更新定时任务」，卸载后仍会拉代码"
grep -Fq 'DOCKER_SUMMARY="（未完全卸载，请手动确认）"' "$ROOT/uninstall.sh" \
  && grep -Fq 'EXIT_CODE=1' "$ROOT/uninstall.sh" \
  && ok "卸载 Docker 未完成时以非 0 退出" \
  || bad "--purge-docker 未卸载干净仍返回 0，自动化误判已清理"
has uninstall.sh '删除未完成，请手动检查' \
  && ok "卸载删除数据回读结果" \
  || bad "rm -rf 失败仍报「数据已删除」"
has site-sync.sh 'rc <= 1' \
  && ok "site-sync 无 rsync 时区分「有差异」与「比较失败」" \
  || bad "diff 比较失败仍被当成无差异（静默不发布）"
has site-sync.sh '无法创建 .well-known 暂存目录' \
  && ok "site-sync 暂存 .well-known 失败时中止发布" \
  || bad "暂存失败仍清空目标，丢失 ACME 校验文件"
has np-auto-update.sh 'printf -v hh' \
  && ok "auto-update 安装调度时把时间补零为 HH:MM" \
  || bad "auto-update 未规范化时间，4:30 会安装失败"
has_fixed np-auto-update.sh '([0-9]|1[0-9]|2[0-3])' \
  && ok "auto-update 接受单数字小时" \
  || bad "auto-update 仍拒绝 4:30 这类时间写法"
has install.sh 'printf -v _au_hh' \
  && ok "install 规范化自动更新时间到 .env" \
  || bad "install 未规范化时间，一键安装后调度装不上"
has np.sh 'atomic_write "$STATE_DIR/reconcile.status"' \
  && ok "reconcile.status 原子写入" \
  || bad "reconcile.status 非原子写入，监控可能读到半截"
has np-auto-update.sh '同一天按两个时间各升级一次' \
  && ok "auto-update 回退 cron 前清理残留 systemd 单元" \
  || bad "自动更新可能同时被 timer 与 cron 调度，一天升级两次"
has lib/compose.sh '缺少 CDN 模式编排文件' \
  && ok "CDN 模式缺少 cdn 编排时拒绝回落全量" \
  || bad "docker-compose.cdn.yml 缺失时静默回落到全量，会意外拉起 MySQL/php-fpm"
# 仅提取失败分支和凭据保存后的摘要入口，不执行安装或升级入口。
update_failure=$(sed -n '/^    local code="[$]up_rc"/,/^    return 3$/p' "$ROOT/np-auto-update.sh")
install_finish=$(sed -n '/^# 最终就绪检查/,/安装完成/p' "$ROOT/install.sh")
readiness_case() (
  local scenario=$1 expected=$2 output rc=0
  local fragment=$install_finish
  if [[ $scenario == update* ]]; then
    fragment="failure() { $update_failure
}; failure"
  fi
  # 变量由隔离子 shell 展开。
  # shellcheck disable=SC2016
  output=$(PATH=/nonexistent /bin/bash -eu -c '
    scenario=$1
    warn() { echo "$*"; }
    write_status() { echo "status:$*"; }
    git() { if [[ $scenario == update_changed ]]; then echo new; else echo old; fi; }
    docker() {
      [[ $1 == inspect ]] || return 1
      case ${!#}:$scenario in
        mysql8:cdn|*:missing|*:update_missing) return 1 ;;
        mysql8:mysql) echo running:unhealthy ;;
        nextpanel:*bad) echo running:unhealthy ;;
        nextpanel:*none) echo running:none ;;
        nextpanel:*stopped) echo exited:none ;;
        *) echo running:healthy ;;
      esac
    }
    wait_port() { [[ $1 != "$scenario" ]]; }
    up_rc=42 FAILED_ATTEMPTS=0 FAILED_FILE=/dev/null MAX_FAILED_RETRIES=3 LOCAL_HEAD=old REMOTE_HEAD=new
    INSTALL_MODE=full PANEL_LOGIN_OK=1 CRED_FILE=
    [[ $scenario != cdn ]] || INSTALL_MODE=cdn
    [[ $scenario != login ]] || PANEL_LOGIN_OK=0
    eval "$2"
  ' bash "$scenario" "$fragment" 2>&1) || rc=$?
  case $scenario in
    update*) [[ $rc == 3 && $output == *"status:failed "*"$expected"* && $output != *已回滚到* && $output != *已恢复* ]] ;;
    *) if [[ $expected == ready ]]; then [[ $rc == 0 && $output == *安装完成* ]]; else [[ $rc == 1 && $output == *未就绪* && $output != *安装完成* ]]; fi ;;
  esac
)
while read -r scenario expected; do
  if readiness_case "$scenario" "$expected"; then ok "就绪判断 $scenario"; else bad "就绪判断 $scenario"; fi
done <<'CASES'
update_ok nextpanel=running:healthy
update_bad nextpanel=running:unhealthy
update_none nextpanel=running:none
update_stopped nextpanel=exited:none
update_missing nextpanel=unknown
update_changed rollback may be incomplete
full ready
cdn ready
none ready
bad fail
missing fail
stopped fail
mysql fail
3311 fail
3312 fail
80 fail
login fail
CASES
has_fixed install.sh "INSTALL_MODE=\"\$(printf '%s' \"\$INSTALL_MODE\" | tr '[:upper:]' '[:lower:]')\"" \
  && ok "install 复用旧 .env 时模式大小写不敏感" \
  || bad "KANGLE_MODE=CDN 会让一键安装误报模式非法"
has Makefile 'dotenv_get KANGLE_MODE .env' \
  && ok "make backup 用 dotenv_get 识别 CDN 模式（支持引号/大小写）" \
  || bad "make backup 只认无引号的 KANGLE_MODE=cdn，可能按全量模式拉起 MySQL"
bt="$(mktemp -d 2>/dev/null || echo /tmp/ep-prune-test)"
mkdir -p "$bt"
for i in 1 2 3; do
  bf="$bt/upgrade-backup-2026010$i.tar.gz"
  printf 'x' > "$bf"
  printf 'x' > "$bf.sha256"
  touch -t "2026010${i}0000" "$bf" 2>/dev/null || true
done
(
  . "$ROOT/lib/common.sh"
  prune_backups "$bt" 2
)
[[ -f "$bt/upgrade-backup-20260102.tar.gz" && -f "$bt/upgrade-backup-20260103.tar.gz" \
   && ! -e "$bt/upgrade-backup-20260101.tar.gz" \
   && ! -e "$bt/upgrade-backup-20260101.tar.gz.sha256" ]] \
  && ok "prune_backups 保留最近 N 份并清理校验文件" || bad "prune_backups 保留策略异常"
rm -rf "$bt"

# ── 真实执行：无 Docker 时应优雅降级，JSON 仍合法 ──
if command -v python3 >/dev/null 2>&1; then
  out="$(mktemp 2>/dev/null)"
  err="$(mktemp 2>/dev/null)"
  "$ROOT/np.sh" status --json >"$out" 2>"$err"
  rc=$?

  if python3 - "$out" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
assert set(["components", "mode", "critical", "host"]).issubset(d)
for k in ["nextpanel", "panel", "cdn", "dns", "auto_update", "mysql"]:
    assert k in d["components"], k
dns = d["components"]["dns"]
assert dns.get("resolv"), "dns.resolv missing"
PY
  then
    ok "status --json 结构合法"
  else
    bad "status --json 结构非法"
  fi

  if [[ "$rc" -eq 0 || "$rc" -eq 1 ]]; then
    ok "无 Docker 时退出码可预期（$rc）"
  else
    bad "status 意外退出码: $rc"
  fi

  rm -f "$out" "$err"
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过 JSON 结构校验\n'
fi

# ── 共享能力收敛 / 备份与写入安全 ──────────────────────────
has lib/common.sh 'help_header()' && ok "common 提供统一 help_header" || bad "common 缺 help_header"
has lib/common.sh 'atomic_write "$MODE_FILE"' && ok "mode_write 原子写" || bad "mode_write 非原子"
has lib/common.sh 'atomic_write "$DAEMON_JSON"' && ok "daemon.json 原子写" || bad "daemon.json 非原子"
for f in upgrade.sh uninstall.sh np-auto-update.sh; do
  has "$f" 'LOG_TAG=' && ok "$f 复用 common 日志" || bad "$f 未设置 LOG_TAG"
  has "$f" 'help_header "$0"' && ok "$f 统一 help" || bad "$f 未统一 help"
done
for f in upgrade.sh uninstall.sh Makefile; do
  has "$f" 'umask 077' && ok "$f 备份创建即 0600" || bad "$f 备份权限未收紧"
done
if grep -q 'chmod 777 /vhs/kangle' "$ROOT/kangle/entrypoint.sh"; then
  bad "会话目录仍为 777（应加 sticky）"
else
  has kangle/entrypoint.sh 'chmod 1777' && ok "会话目录 sticky 1777" || bad "会话目录权限缺失"
fi

for f in docker-compose.yml docker-compose.cdn.yml add_php.sh; do
  has "$f" 'pids_limit: 4096' && ok "$f 设置 PID 上限" || bad "$f 缺 PID 上限"
done
has php-fpm/Dockerfile 'pm.max_requests = 500' && ok "PHP-FPM 工作进程定期回收" || bad "PHP-FPM 缺 max_requests"
has php-fpm/Dockerfile 'emergency_restart_threshold' && ok "PHP-FPM 连续崩溃自愈" || bad "PHP-FPM 缺崩溃自愈"
has php-fpm/Dockerfile 'process_control_timeout' && ok "PHP-FPM 平滑重载" || bad "PHP-FPM 缺平滑重载配置"
has php-fpm/Dockerfile 'pm.max_children = 8' && ok "PHP-FPM 并发工作进程按 768M 配额调优至 8" || bad "PHP-FPM 并发工作进程仍过少"
has php-fpm/Dockerfile 'listen.backlog = 4096' && ok "PHP-FPM 监听队列 backlog 4096（抗瞬时突发）" || bad "PHP-FPM 缺 listen.backlog"
has php-fpm/Dockerfile 'request_terminate_timeout = 300s' && ok "PHP-FPM 卡死请求超时回收（避免 worker 永久占满）" || bad "PHP-FPM 无 request_terminate_timeout"
has php-fpm/Dockerfile 'realpath_cache_size = 4096k' && ok "PHP-FPM realpath 缓存调优" || bad "PHP-FPM 缺 realpath_cache_size"
has php-fpm/Dockerfile 'realpath_cache_ttl = 120' && ok "PHP-FPM realpath 缓存 TTL 调优" || bad "PHP-FPM 缺 realpath_cache_ttl"
has add_php.sh 'max-size: "100m"' && ok "额外 PHP-FPM 容器启用日志轮转" || bad "额外 PHP-FPM 容器日志无轮转"
has add_php.sh 'memswap_limit: 805306368' && ok "额外 PHP-FPM 容器禁用 swap 抖动" || bad "额外 PHP-FPM 容器 memswap 未限制"
has add_php.sh 'ulimits:' && ok "额外 PHP-FPM 容器提升 nofile/ulimit" || bad "额外 PHP-FPM 容器缺 ulimits"
has add_php.sh 'stop_grace_period: 30s' && ok "额外 PHP-FPM 容器优雅停止窗口" || bad "额外 PHP-FPM 容器缺 stop_grace_period"
has kangle/Dockerfile '99-nextpanel-perf.ini' \
  && has kangle/Dockerfile 'realpath_cache_size = 4096k' \
  && has kangle/Dockerfile 'expose_php = Off' \
  && ok "主镜像 PHP 写入 realpath 缓存与 expose_php 关闭配置" \
  || bad "主镜像 PHP 缺低负载/安全基线配置"
[ "$(grep -c 'memswap_limit: 1073741824' "$ROOT/docker-compose.yml")" -ge 2 ] \
  && has docker-compose.cdn.yml 'memswap_limit: 1073741824' \
  && has docker-compose.socket-proxy.yml 'memswap_limit: 268435456' \
  && ok "容器 memswap 上限与内存一致（防 swap 抖动）" \
  || bad "容器未限制 memswap，低内存主机可能 swap 抖动"
[ "$(grep -c 'no-new-privileges:true' "$ROOT/docker-compose.yml")" -ge 2 ] \
  && ok "MySQL 容器同样禁止提权" \
  || bad "MySQL 容器缺 no-new-privileges"
[ "$(grep -c 'nofile:' "$ROOT/docker-compose.yml")" -ge 2 ] \
  && ok "MySQL 容器提升文件句柄上限（高并发连接）" \
  || bad "MySQL 容器缺 nofile 限制"
has_fixed php-fpm/Dockerfile 'np-isolate.php' && ok "PHP-FPM 镜像内置可选站点隔离脚本" || bad "PHP-FPM 缺站点隔离脚本"
has_fixed php-fpm/Dockerfile 'np-entrypoint.sh' && ok "PHP-FPM 使用显式入口执行加固生成器" || bad "PHP-FPM 未接显式入口（加固不会执行）"
# 官方 php:*-fpm 不遍历 /docker-entrypoint.d；再往该目录放脚本等于没接。
if grep -q 'docker-entrypoint.d/90-np-opt.sh' "$ROOT/php-fpm/Dockerfile"; then
  bad "加固脚本仍放在 php 镜像不会执行的 docker-entrypoint.d"
else
  ok "加固脚本不再依赖无效的 docker-entrypoint.d 约定"
fi
has_fixed php-fpm/np-entrypoint.sh '. /usr/local/bin/np-opt.sh' \
  && ok "入口在 exec 官方 php 前 source 加固脚本" || bad "入口未执行加固脚本"
has_fixed php-fpm/np-entrypoint.sh 'exec /usr/local/bin/docker-php-entrypoint "$@"' \
  && ok "入口保留官方参数转发" || bad "入口未转交官方 docker-php-entrypoint"
has_fixed add_php.sh 'NP_PHP_BASEDIR_ISOLATE' && ok "add_php 透传站点隔离开关" || bad "add_php 未透传站点隔离开关"
has_fixed add_php.sh 'NP_PHP_DISABLE_EXEC' && ok "add_php 透传 exec 禁用开关" || bad "add_php 未透传 exec 禁用开关"
has_fixed add_php.sh 'NP_PHP_URL_FOPEN' && ok "add_php 透传 URL 开关" || bad "add_php 未透传 URL 开关"
has_fixed add_php.sh 'NP_PHP_BASEDIR_ISOLATE:-1' && ok "额外 PHP 默认启用站点隔离" || bad "额外 PHP 隔离未默认启用"
# 生成器真实执行：默认应写 auto_prepend；关闭后必须删除旧文件/旧指令，
# 否则从「禁用 exec」切回关闭后，容器重启仍残留 disable_functions。
opttmp="$(mktemp -d 2>/dev/null || echo /tmp/ep-np-opt-test)"
mkdir -p "$opttmp"
if NP_OPT_CONF="$opttmp/zz.ini" sh -c '. "$1"' _ "$ROOT/php-fpm/90-np-opt.sh" \
    && grep -q '^auto_prepend_file = /usr/local/etc/php/np-isolate.php$' "$opttmp/zz.ini" \
    && ! grep -q '^disable_functions' "$opttmp/zz.ini" \
    && ! grep -q '^allow_url_fopen' "$opttmp/zz.ini"; then
  ok "php-fpm 加固默认只启用站点隔离"
else
  bad "php-fpm 加固默认生成结果异常"
fi
if NP_OPT_CONF="$opttmp/zz.ini" NP_PHP_DISABLE_EXEC=1 NP_PHP_URL_FOPEN=0 \
     NP_PHP_BASEDIR_ISOLATE=1 sh -c '. "$1"' _ "$ROOT/php-fpm/90-np-opt.sh" \
    && grep -q '^disable_functions = ' "$opttmp/zz.ini" \
    && grep -q '^allow_url_fopen = Off$' "$opttmp/zz.ini"; then
  ok "php-fpm 加固可开启禁 exec / 关 URL fopen"
else
  bad "php-fpm 禁 exec / URL 开关未写入"
fi
if NP_OPT_CONF="$opttmp/zz.ini" NP_PHP_BASEDIR_ISOLATE=0 NP_PHP_DISABLE_EXEC=0 \
     NP_PHP_URL_FOPEN=1 sh -c '. "$1"' _ "$ROOT/php-fpm/90-np-opt.sh" \
    && grep -qx 'user_ini.filename =' "$opttmp/zz.ini" \
    && ! grep -qE '^(auto_prepend_file|disable_functions|allow_url_fopen) =' "$opttmp/zz.ini"; then
  ok "php-fpm 关闭可选开关后只保留 .user.ini 禁令"
else
  bad "php-fpm 关闭开关后仍残留可选指令或丢失 .user.ini 禁令"
fi
# 写入失败必须 fail-closed：入口以 set -e source 生成器，返回 0 会让容器在
# 没有 open_basedir 隔离/.user.ini 禁令的状态下继续对外服务。
if NP_OPT_CONF="$opttmp/no-such-dir/zz.ini" sh -c '. "$1"' _ "$ROOT/php-fpm/90-np-opt.sh" >/dev/null 2>&1; then
  bad "php-fpm 加固配置写入失败仍返回成功（fail-open）"
else
  ok "php-fpm 加固配置写入失败时返回非零（fail-closed）"
fi
rm -rf "$opttmp"
# 默认基线不能停在 EOL 分支：PHP 8.2 安全支持截止 2026-12-31。
has_fixed php-fpm/Dockerfile 'ARG PHP_VERSION=8.4' && ok "额外 PHP-FPM 默认基线为受支持的 8.4" || bad "额外 PHP-FPM 默认版本落后（应为 8.4）"

# ── PHP 官方 2026-12-17 安全基线（15 个 CVE，最低修复版本 8.2.37/8.3.38/8.4.29/8.5.14/8.6.1）──
has php-fpm/Dockerfile '8.2.37' && has php-fpm/Dockerfile '8.3.38' \
  && has php-fpm/Dockerfile '8.4.29' && has php-fpm/Dockerfile '8.5.14' \
  && has php-fpm/Dockerfile '8.6.1' \
  && ok "PHP-FPM 构建期内置官方 2026-12 安全修复基线" \
  || bad "PHP-FPM 缺官方安全修复版本下限，旧缓存镜像仍可构建"
has php-fpm/Dockerfile 'NP_ALLOW_EOL_PHP' \
  && ok "PHP-FPM 构建期 EOL/旧补丁默认 fail-closed（显式逃生口）" \
  || bad "PHP-FPM 构建期未阻断 EOL/旧补丁运行时"
has php-fpm/Dockerfile 'ENV LANG=C LC_ALL=C' \
  && ok "PHP-FPM 固定 C locale（缓解 CVE-2026-128988 shell 转义绕过）" \
  || bad "PHP-FPM 未固定安全 locale（遗留字符集 shell 转义绕过风险）"
has kangle/Dockerfile 'ENV LANG=C LC_ALL=C' \
  && has kangle/entrypoint.sh 'export LANG=C' \
  && has php-fpm/np-entrypoint.sh 'export LANG=C' \
  && ok "主容器/入口脚本强制 C locale" \
  || bad "主容器/入口未强制 C locale"
has kangle/Dockerfile 'session.upload_progress.enabled = Off' \
  && has kangle/Dockerfile 'zend.multibyte = Off' \
  && ok "主镜像 PHP 关闭 upload_progress 与 multibyte（缓解 PHP2Shell/会话序列化链）" \
  || bad "主镜像 PHP 未关闭 upload_progress/multibyte"
has data/kangle/ext/tpl_php74/php-templete.ini '^zend.multibyte = Off' \
  && ok "站点 PHP 模板显式关闭 zend.multibyte" \
  || bad "站点 PHP 模板 zend.multibyte 未显式关闭"
if grep -q 'pm.status_path' "$ROOT/php-fpm/Dockerfile"; then
  bad "PHP-FPM 启用了 status_path（CVE-2026-129292 状态页 XSS 暴露面）"
else
  ok "PHP-FPM 未启用 pm.status_path（无状态页 XSS 暴露面）"
fi
has tools/php-security-sync.sh '8.2.37' && has tools/php-security-sync.sh '8.6.1' \
  && has tools/php-security-sync.sh '--apply' && has tools/php-security-sync.sh 'up -d --no-deps' \
  && has tools/php-security-sync.sh 'php.net/releases/index.php?json&version=' \
  && has tools/php-security-sync.sh 'NP_PHP_SECURITY_SYNC_OFFLINE' \
  && ok "PHP 官方安全版本审计/自动同步工具（在线跟随 php.net 最新分支版本）存在" \
  || bad "缺 PHP 官方安全版本审计/自动同步工具或未在线跟随最新版本"
if [[ -x "$ROOT/tools/php-security-sync.sh" ]]; then
  "$ROOT/tools/php-security-sync.sh" --selftest >/dev/null 2>&1 \
    && ok "PHP 安全版本比较与基线表自检通过" \
    || bad "PHP 安全版本比较/基线表自检失败"
  "$ROOT/tools/php-security-sync.sh" --policy 2>/dev/null | grep -q '8.4.29' \
    && ok "PHP 安全基线策略表可读取" \
    || bad "PHP 安全基线策略表输出异常"
else
  bad "tools/php-security-sync.sh 不可执行"
fi
has np-auto-update.sh 'sync_php_security' \
  && has np-auto-update.sh 'PHP_SECURITY_SYNC' \
  && has .env.example 'PHP_SECURITY_SYNC=1' \
  && ok "自动更新默认自动同步 PHP 官方安全补丁（PHP_SECURITY_SYNC=1）" \
  || bad "自动更新未接入 PHP 官方安全补丁默认自动同步"
# GitHub Actions 运行时：checkout@v4 / gh-release@v2 使用 node20，
# 2026 年已逐步退出 hosted runner；v7 / v3 使用 node24。
for wf in ci integration release; do
  has_fixed ".github/workflows/$wf.yml" 'actions/checkout@v7' \
    && ok "$wf 工作流使用 checkout v7" || bad "$wf 工作流 checkout 版本过旧"
done
has_fixed .github/workflows/release.yml 'softprops/action-gh-release@v3' \
  && ok "release 工作流使用 gh-release v3" || bad "release 工作流 gh-release 版本过旧"
# socket-proxy 上游自 v0.5.0 起弃用 <版本号> 标签，只维护 lts/latest/3.4；
# 继续用 0.2.0 这类标签等于停留在 2021 年的旧 HAProxy。
proxy_img_line="$(grep -E '^\s+image: tecnativa/docker-socket-proxy' "$ROOT/docker-compose.socket-proxy.yml" | head -1)"
case "$proxy_img_line" in
  *':3.4'*|*':lts'*|*'@sha256:'*) ok "socket-proxy 使用上游受支持的镜像标签" ;;
  *) bad "socket-proxy 仍固定已弃用的版本号标签" ;;
esac
for key in INFO VERSION PING CONTAINERS IMAGES NETWORKS VOLUMES EXEC POST; do
  has_fixed docker-compose.socket-proxy.yml "${key}: \"1\"" \
    && ok "socket-proxy 保留 ${key} 放行项" || bad "socket-proxy 缺少 ${key} 放行项"
done
has_fixed data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php 'phpini.lib.php' \
  && ok "php74 站点强制项走统一生成器" || bad "php74 站点强制项仍是散落实现"
has_fixed data/kangle/nodewww/webftp/modules/php/php.php 'np_ini_apply' \
  && ok "站点创建复用统一生成器（无隔离空窗）" || bad "站点创建未复用统一生成器"
has_fixed data/kangle/nodewww/webftp/modules/php/php.php 'np_ini_basedir_line' \
  && ok "切换版本后重建隔离 ini" || bad "切换版本后隔离可能丢失"
has_fixed kangle/entrypoint.sh 'np_ini_forced_lines' \
  && ok "启动迁移复用统一生成器" || bad "启动迁移未复用统一生成器"
has_fixed data/kangle/nodewww/webftp/framework/api/cdn.api.php 'cdn_sync_pass' \
  && ok "CDN 同步口令按节点密钥派生" || bad "CDN 同步口令仍是公开常量"
has_fixed data/kangle/nodewww/webftp/api/control/cdn.ctl.php 'invalid vhost passwd' \
  && ok "CDN 节点校验同步口令格式" || bad "CDN 节点未校验同步口令"
has_fixed data/kangle/nodewww/webftp/vhost/control/response.ctl.php 'ep_strip_html_chars' \
  && ok "响应头配置值剥离 XML 属性字符" || bad "响应头配置值仍可闭合属性"
has_fixed data/kangle/nodewww/webftp/vhost/control/rewrite.ctl.php 'ep_strip_html_chars' \
  && ok "伪静态域名剥离 XML 属性字符" || bad "伪静态域名仍可闭合属性"
has_fixed data/kangle/nodewww/webftp/vhost/control/mime.ctl.php 'ep_strip_html_chars' \
  && ok "MIME 扩展名剥离 XML 属性字符" || bad "MIME 扩展名仍可闭合属性"
has_fixed data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php 'denySystemConfig' \
  && ok "文件管理器保护站点 access.xml 不被改写" || bad "站点用户仍可改写 kangle access.xml"
has docker-compose.socket-proxy.yml 'pids_limit: 256' && ok "Socket 代理限制 PID" || bad "Socket 代理缺 PID 上限"
has docker-compose.socket-proxy.yml 'no-new-privileges:true' && ok "Socket 代理禁止提权" || bad "Socket 代理缺禁止提权"
if grep -Fq -- '-p${MYSQL_ROOT_PASSWORD}' "$ROOT/docker-compose.yml"; then
  bad "MySQL 健康检查口令仍进 argv / docker inspect"
else
  has docker-compose.yml 'MYSQL_PWD' && ok "MySQL 健康检查口令经环境变量" || bad "MySQL 健康检查口令链路未加固"
fi
if grep -Fq 'chmod 600 "$LOG_FILE"' "$ROOT/np-auto-update.sh"; then
  ok "自动更新日志权限 0600"
else
  bad "自动更新日志权限未收紧"
fi

# ── site-sync：官网发布接线 / 发布 / 备份 / 保留 .well-known ──
if bash -n "$ROOT/site-sync.sh" 2>/dev/null; then ok "site-sync.sh 语法通过"; else bad "site-sync.sh 语法错误"; fi
has np.sh 'site-sync|sitesync)' && ok "np.sh 提供 site-sync 子命令" || bad "np.sh 缺 site-sync 子命令"
has np-auto-update.sh 'site-sync.sh --quiet' && ok "auto-update 串联官网发布" || bad "auto-update 未串联官网发布"
has np-auto-update.sh 'STATUS_FILE.tmp' && ok "自动更新状态文件原子写入" || bad "自动更新状态文件非原子写入"
has np-auto-update.sh 'data/kangle/etc/config.xml' \
  && ok "自动更新忽略运行期 config.xml 改动" || bad "运行期 config.xml 会让自动更新永久跳过"
has site-sync.sh 'STATUS_FILE.tmp' && ok "站点发布状态文件原子写入" || bad "站点发布状态文件非原子写入"
if [[ "$(grep -c 'sync_site' "$ROOT/np-auto-update.sh")" -ge 3 ]]; then
  ok "自动更新已最新时仍重试官网发布"
else
  bad "自动更新未在已最新时重试官网发布"
fi
has install.sh '--site-sync-target' && ok "install.sh 支持 --site-sync-target" || bad "install.sh 缺站点发布参数"
has site-sync.sh 'restore_backup' && ok "site-sync 失败自动回滚" || bad "site-sync 缺回滚逻辑"
has site-sync.sh 'tar -tzf "$BK_FILE"' && ok "site-sync 备份创建后校验" || bad "site-sync 备份未校验"
has site-sync.sh 'RESTORE_TMP\|restore_tmp' && ok "site-sync 回滚先解压到临时目录" || bad "site-sync 回滚仍先清空目标"
has site-sync.sh "--exclude='.well-known/'" && ok "site-sync 保留 .well-known" || bad "site-sync 未保留 .well-known"
grep -Fq "! -name '.git'" "$ROOT/site-sync.sh" \
  && ok "site-sync 无 rsync 兜底同样保留 .git" || bad "无 rsync 时会清空站点 .git（与 rsync 分支不一致）"
has upgrade.sh '_kb=0' \
  && ok "upgrade 数据量统计对 du 失败容错" || bad "du 失败会让升级算术报错并中止"
has tools/doctor.sh '_kb=0' \
  && ok "doctor 数据量统计对 du 失败容错" || bad "du 失败会让巡检输出算术错误"
has Makefile '^site-sync:' && ok "Makefile 提供 site-sync 目标" || bad "Makefile 缺 site-sync 目标"
if out="$("$ROOT/site-sync.sh" --target=/etc/ssl 2>&1)"; then
  bad "site-sync 允许发布到系统子目录"
elif echo "$out" | grep -q '系统目录'; then
  ok "site-sync 拒绝系统子目录"
else
  bad "site-sync 系统目录错误信息不符"
fi
if out="$("$ROOT/site-sync.sh" --target="$(dirname "$ROOT")" 2>&1)"; then
  bad "site-sync 允许发布到项目父目录"
elif echo "$out" | grep -q '包含项目目录'; then
  ok "site-sync 拒绝项目父目录"
else
  bad "site-sync 父目录错误信息不符"
fi

# ── PHP 安全默认值 ──
PHP_INI=data/kangle/ext/tpl_php74/php-templete.ini
has "$PHP_INI" '^expose_php = Off' && ok "PHP 关闭 expose_php" || bad "PHP 仍暴露版本"
has "$PHP_INI" '^session.use_strict_mode = 1' && ok "PHP 开启会话严格模式" || bad "PHP 未开启会话严格模式"
has "$PHP_INI" '^session.cookie_httponly = 1' && ok "PHP 会话 Cookie HttpOnly" || bad "PHP 会话 Cookie 缺 HttpOnly"
has "$PHP_INI" '^session.upload_progress.enabled = Off' && ok "PHP 关闭 upload_progress" || bad "PHP 仍启用 upload_progress"
has "$PHP_INI" '^session.cookie_samesite = Lax' && ok "PHP 会话 Cookie SameSite" || bad "PHP 会话 Cookie 缺 SameSite"
has "$PHP_INI" '^realpath_cache_size = 4096k' && ok "站点 PHP realpath 缓存调优" || bad "站点 PHP 缺 realpath_cache_size"
has "$PHP_INI" '^realpath_cache_ttl = 120' && ok "站点 PHP realpath 缓存 TTL 调优" || bad "站点 PHP 缺 realpath_cache_ttl"
has data/kangle/nodewww/webftp/framework/runtime.php 'Cache-Control: no-store' \
  && ok "面板页面禁止缓存" || bad "面板页面可被缓存"

# 静态资源长期缓存白名单：缺 woff2/webp 等现代类型时，浏览器无法长期缓存
# 字体与图片，每次访问都回源（首屏变慢）；面板自身 js/css 依赖 ?v= 换 URL，
# 白名单一旦被整体移除，升级后的脚本同样会长期读缓存。
CONFIG_XML=data/kangle/etc/config.xml
_sensitive_chain="$(awk '/<!-- 面板敏感文件禁止 HTTP 下载/{f=1} f{print} f&&/<\/chain>/{exit}' "$ROOT/$CONFIG_XML")"
if grep -Fq "<chain action='deny'>" <<<"$_sensitive_chain" \
   && grep -Fq "<acl_listen_ports split='|'>3312</acl_listen_ports>" <<<"$_sensitive_chain" \
   && grep -Fq "<acl_file_ext icase='1' split='|'>sql|xml|log|bak|old|orig|inc</acl_file_ext>" <<<"$_sensitive_chain"; then
  ok "3312 禁止直接下载 SQL/XML/日志与备份配置"
else
  bad "3312 仍可未认证下载面板 SQL/XML/日志与备份配置"
fi
has "$CONFIG_XML" "mark_cache_control" && has "$CONFIG_XML" "max_age='31536000'" \
  && ok "引擎保留静态资源长期缓存" || bad "引擎静态资源长期缓存被移除"
missing_ext=""
for ext in woff woff2 eot webp avif wasm webmanifest; do
  grep -qE "(^|[|>])${ext}[|<]" "$CONFIG_XML" || missing_ext="$missing_ext $ext"
done
[[ -z "$missing_ext" ]] && ok "缓存白名单含字体/图片/前端产物扩展" \
  || bad "缓存白名单缺少:$missing_ext"

troot="$(mktemp -d 2>/dev/null || echo /tmp/ep-site-sync-test)"
mkdir -p "$troot/target/.well-known" "$troot/state"
printf 'stale\n' >"$troot/target/stale.txt"
printf 'acme-token\n' >"$troot/target/.well-known/token"
printf 'old index\n' >"$troot/target/index.html"
if STATE_DIR="$troot/state" "$ROOT/site-sync.sh" --target="$troot/target" --source=official-web --quiet 2>"$troot/err"; then
  [[ ! -e "$troot/target/stale.txt" ]] && ok "site-sync 清理目标旧文件" || bad "site-sync 未清理旧文件"
  cmp -s "$ROOT/official-web/index.html" "$troot/target/index.html" \
    && ok "site-sync 发布官网 index.html" || bad "site-sync index.html 不一致"
  [[ -f "$troot/target/.well-known/token" ]] && ok "site-sync 保留 .well-known" || bad "site-sync 丢失 .well-known"
  ls "$troot/state/site-sync-backups"/*.tar.gz >/dev/null 2>&1 \
    && ok "site-sync 生成发布前备份" || bad "site-sync 未生成备份"
  if STATE_DIR="$troot/state" "$ROOT/site-sync.sh" --check --target="$troot/target" --source=official-web >"$troot/check.out" 2>&1 \
     && grep -q '已是最新' "$troot/check.out"; then
    ok "site-sync --check 发布后无差异"
  else
    bad "site-sync --check 结果异常"
  fi
  __bk_before="$(ls "$troot/state/site-sync-backups"/*.tar.gz 2>/dev/null | wc -l)"
  STATE_DIR="$troot/state" "$ROOT/site-sync.sh" --target="$troot/target" --source=official-web --quiet >/dev/null 2>&1 || true
  __bk_after="$(ls "$troot/state/site-sync-backups"/*.tar.gz 2>/dev/null | wc -l)"
  [[ "$__bk_before" == "$__bk_after" ]] \
    && ok "site-sync 无差异不重复备份" || bad "site-sync 无差异仍生成备份"
else
  bad "site-sync 发布执行失败: $(tail -1 "$troot/err" 2>/dev/null)"
fi
rm -rf "$troot"

# ── 官网轻量化 / 响应式 / 安全头 ──
! grep -q 'data-page-node-id' "$ROOT/official-web/index.html" \
  && ok "官网已移除生成器属性" || bad "官网仍残留 data-page-node-id"
! grep -q '<!--' "$ROOT/official-web/index.html" \
  && ok "官网 HTML 无注释残留" || bad "官网 HTML 仍有注释"
grep -q 'defer src="assets/js/main.js' "$ROOT/official-web/index.html" \
  && ok "官网脚本 defer 加载" || bad "官网脚本未 defer"
grep -q '@media (max-width:480px)' "$ROOT/official-web/assets/css/style.css" \
  && ok "官网具备小屏断点" || bad "官网缺少小屏断点"
grep -q 'prefers-reduced-motion' "$ROOT/official-web/assets/css/style.css" \
  && ok "官网适配减少动效" || bad "官网缺少 reduced-motion"
grep -q 'Content-Security-Policy' "$ROOT/official-web/.htaccess" \
  && ok "官网配置 CSP 安全头" || bad "官网缺少 CSP"
grep -q 'Strict-Transport-Security' "$ROOT/official-web/.htaccess" \
  && ok "官网配置 HSTS" || bad "官网缺少 HSTS"

grep -Fq '已跳过写入以避免无法还原原配置' "$ROOT/lib/common.sh" \
  && ok "daemon.json 备份失败时跳过写入（可还原性优先）" \
  || bad "备份失败仍写 daemon.json，用户自定义配置可能丢失"

grep -Fq '源目录不能是项目根目录（会把 .env 等敏感文件发布到公网）' "$ROOT/site-sync.sh" \
  && ok "site-sync 拒绝把项目根（含 .env）发布到站点" \
  || bad "site-sync 允许以项目根为源，.env 等敏感文件可能被发布"
grep -Fq 'upgrade.lock 被占用' "$ROOT/np.sh" \
  && ok "reconcile 探测升级锁，避免升级中误报健康失败" \
  || bad "reconcile 与 upgrade 使用不同锁文件，可能在容器重建期间误判故障"

grep -Fq '管理员口令未能完全持久化' "$ROOT/install.sh" \
  && ok "install 在口令持久化失败时告警" \
  || bad "口令持久化失败被 || true 吞掉，摘要仍宣称密码已生效"
grep -Fq 'acme.sh 未安装（证书功能需手动补装' "$ROOT/install.sh" \
  && ok "安装摘要如实反映 acme.sh 安装结果" \
  || bad "acme.sh 安装失败仍宣称已集成"

grep -Fq '已恢复原有 registry-mirrors' "$ROOT/mirror.sh" \
  && ok "mirror --restore 恢复用户原有 registry-mirrors" \
  || bad "--restore 直接删键，用户私有加速站配置被抹掉"

grep -Fq '未能删除残留 cron 调度' "$ROOT/np-auto-update.sh" \
  && ok "auto-update 切换 systemd 时回读残留 cron" \
  || bad "systemd 与残留 cron 双跑同一天升级两次"
grep -Fq '未能删除 $_mf' "$ROOT/uninstall.sh" \
  && ok "卸载回读 override/安装模式标记删除结果" \
  || bad "override/.install_mode 删除失败仍宣称已清理"
grep -Fq '无法写入 Docker 重启标记' "$ROOT/lib/common.sh" \
  && ok "重启标记写失败会告警" \
  || bad "标记写入失败静默，daemon.json 改动永不生效"
grep -Fq 'acme.sh 续期任务注册失败' "$ROOT/lib/acme.sh" \
  && grep -Fq 'acme_register_cron nextpanel || true' "$ROOT/install.sh" \
  && ok "acme 续期任务回读 crontab，失败告警" \
  || bad "crontab 写入失败仍报「续期任务已就绪」"
grep -Fq '常驻 MySQL 容器未能恢复运行' "$ROOT/lib/mysql.sh" \
  && ok "MySQL 恢复常驻容器按真实状态上报" \
  || bad "恢复失败仍宣称已恢复常驻容器"
grep -Fq '文本降级不能只检查引擎核心' "$ROOT/np.sh" \
  && ok "缺 Python 时文本降级退出码含 MySQL 故障" \
  || bad "文本降级只看引擎核心，MySQL 宕机仍返回 0"
grep -Fq 'openssl rand -hex 16' "$ROOT/lib/panel.sh" \
  && ok "genpass 在 /dev/urandom 不可用时不会死循环" \
  || bad "urandom 不可读时生成口令可能无限循环"
grep -Fq 'Docker 守护进程未运行，跳过容器 / 网络 / 镜像清理' "$ROOT/uninstall.sh" \
  && ok "卸载在 Docker 未运行时不再虚报容器/网络已移除" \
  || bad "docker-down 时仍报告容器与网络已移除"
grep -Fq '写入 .env 失败（磁盘空间不足或权限异常）' "$ROOT/install.sh" \
  && ok ".env 写入失败会中止安装（不再假报已生成）" \
  || bad ".env 写失败仍打印「已生成」并继续"
grep -Fq 'DNS 可能未按 --dns-set=' "$ROOT/install.sh" \
  && grep -Fq 'DNS 设置: ' "$ROOT/install.sh" \
  && ok "--dns-set 失败在摘要中如实反映" \
  || bad "显式指定的 DNS 设置失败仅留 warn，摘要不提"
# 使用独立工作目录和模拟 Docker，实际执行打包、校验和恢复流程。
manual_backup_case() (
  set -e
  work=$(mktemp -d) || exit 1
  trap 'rm -rf "$work"' EXIT
  cd "$work" || exit 1
  mkdir -p bin data/mysql || exit 1
  echo sample > data/mysql/sample
  echo cdn > .install_mode
  cat > bin/docker <<'MOCK'
#!/bin/sh
case "$*" in
  'compose version') exit 0 ;;
  *' down --remove-orphans') touch stopped; [ "$CASE" != down ] ;;
  *' up -d') echo up >> calls; [ "$CASE" != restart ] ;;
  *' ps -q') echo mock ;;
  *' ps -a -q') echo running; case $CASE in partial) echo exited ;; paused|restarting) echo "$CASE" ;; esac ;;
  'inspect -f '*)
    case $3 in
      '{{.State.Status}}') echo "$4" ;;
      '{{.State.Running}}') if [ "$4" = exited ]; then echo false; else echo true; fi ;;
      *) exit 1 ;;
    esac ;;
  *) exit 1 ;;
esac
MOCK
  mkdir backups || exit 1
  if [ "$1" = busy ]; then
    exec 8>backups/.manual.lock || exit 1
    flock -n 8 || exit 1
  elif [ "$1" = collision ]; then
    printf '#!/bin/sh\necho 20260101-000000\n' > bin/date || exit 1
    previous=backups/manual-backup-20260101-000000.tar.gz
    echo original > "$previous" || exit 1
  elif [[ $1 == partial || $1 == paused || $1 == restarting ]]; then
    printf '#!/bin/sh\nexit 0\n' > bin/sleep || exit 1
  fi
  cat > bin/tar <<'MOCK' || exit 1
#!/bin/sh
case "$1" in
  -czf) echo archive >> calls; if [ "$CASE" = archive ]; then echo partial > "$2"; exit 1; fi ;;
  -tzf) echo verify >> calls; check-hidden; [ "$CASE" != verify ] || exit 1 ;;
esac
exec "$REAL_TAR" "$@"
MOCK
  cat > bin/check-hidden <<'MOCK' || exit 1
#!/bin/sh
for file in "$WORK"/backups/manual-backup-*; do
  [ ! -e "$file" ] || [ -e "$WORK/before/${file##*/}" ] || echo "$file" >> "$WORK/early"
done
MOCK
  if [[ $1 == noLink || $1 == publishFail ]]; then
    export REAL_LN="$(command -v ln)"
    cat > bin/ln <<'MOCK' || exit 1
#!/bin/sh
if [ "$CASE" = noLink ]; then touch attempted; exit 127; fi
case "$3" in
  backups/manual-backup-*.tar.gz)
    [ -s "$3.sha256" ] && touch attempted
    exit 1 ;;
esac
exec "$REAL_LN" "$@"
MOCK
  fi
  export WORK="$work"
  cat > bin/sha256sum <<'MOCK' || exit 1
#!/bin/sh
echo digest >> "$WORK/calls"
check-hidden
if [ "$CASE" = digest ]; then echo partial; exit 1; fi
if [ -n "$REAL_SHA" ]; then exec "$REAL_SHA" "$@"; fi
exec shasum -a 256 "$@"
MOCK
  export REAL_TAR="$(command -v tar)" REAL_SHA="$(command -v sha256sum || :)"
  echo BACKUP_KEEP=1 > .env || exit 1
  old=backups/manual-backup-20000101-000000.tar.gz
  echo history > "$old" || exit 1
  echo checksum > "$old.sha256" || exit 1
  touch -t 200001010000 "$old" "$old.sha256" || exit 1
  if [[ $1 == keep* ]]; then
    case $1 in
      keep08) echo BACKUP_KEEP=08 ;;
      keepQuoted) printf 'BACKUP_KEEP=1\n  BACKUP_KEEP = " 008 " # eight\r\n' ;;
      keepZero) echo " BACKUP_KEEP = '000' # disabled" ;;
      keepError) printf '#!/bin/sh\necho 1\nexit 2\n' > bin/awk || exit 1; echo BACKUP_KEEP=0 ;;
    esac > .env || exit 1
    for day in {2..8}; do
      file="backups/manual-backup-2000010${day}-000000.tar.gz"
      touch -t "2000010${day}0000" "$file" "$file.sha256" || exit 1
    done
  elif [[ $1 == future ]]; then
    touch -t 209901010000 "$old" "$old.sha256" || exit 1
  fi
  chmod +x bin/* || exit 1
  [ -x bin/docker ] && [ -s bin/docker ] || exit 1
  rc=0
  mkdir before && cp backups/manual-backup-* before/ || exit 1
  CASE="$1" PATH="$PWD/bin:$PATH" make -f "$ROOT/Makefile" backup > log 2>&1 || rc=$?
  [[ ! -e early ]] || { echo '验证结束前已出现正式文件' >&2; cat early >&2; exit 1; }
  if compgen -G 'backups/.manual.*' | grep -Fvx backups/.manual.lock; then exit 1; fi
  if [[ $1 == noLink || $1 == publishFail ]]; then
    [[ $rc != 0 && -e attempted ]] || exit 1
    cmp "$old" "before/${old##*/}" && cmp "$old.sha256" "before/${old##*/}.sha256" || exit 1
    files=(backups/manual-backup-*)
    [[ ${#files[@]} == 2 ]] || exit 1
    if [[ $1 == noLink ]]; then [[ ! -e stopped && ! -e calls ]]; exit $?; fi
    [[ -e stopped ]] || exit 1
  fi
  if [ "$1" = busy ] || [ "$1" = collision ]; then
    [ "$rc" != 0 ] && [ ! -e stopped ] && [ ! -e calls ] || exit 1
    if [ "$1" = collision ]; then [ "$(cat "$previous")" = original ] || exit 1; fi
    exit 0
  fi
  case "$1" in
    down) expected=up ;;
    archive) expected=$'archive\nup' ;;
    verify) expected=$'archive\nup\nverify' ;;
    *) expected=$'archive\nup\nverify\ndigest' ;;
  esac
  [ "$(cat calls)" = "$expected" ] || { cat calls >&2; exit 1; }
  if [[ $1 == keep* || $1 == future ]]; then
    [[ $rc == 0 ]] || { cat log >&2; exit 1; }
    if [[ $1 == keepZero || $1 == keepError ]]; then
      if [[ $1 == keepError ]]; then grep -q '跳过手动备份轮转' log || exit 1; fi
      mv "$old" "$old.sha256" . || exit 1
    fi
    [[ ! -e $old && ! -e $old.sha256 ]] || exit 1
    if [[ $1 == keep* ]]; then
      for day in {2..8}; do
        file="backups/manual-backup-2000010${day}-000000.tar.gz"
        mv "$file" "$file.sha256" . || exit 1
      done
    fi
    files=(backups/manual-backup-*)
    [[ ${#files[@]} == 2 && ${files[0]} == *.tar.gz && ${files[1]} == "${files[0]}.sha256" ]] || exit 1
    set -- success
  fi
  if [ "$1" = success ]; then
    [ ! -e "$old" ] && [ ! -e "$old.sha256" ] || exit 1
  else
    [ -f "$old" ] && [ -f "$old.sha256" ] || exit 1
    mv "$old" "$old.sha256" . || exit 1
  fi
  if [[ $1 == partial || $1 == paused || $1 == restarting ]]; then
    grep -q '服务未能恢复运行' log || exit 1
  fi
  if [[ $1 == success || $1 == restart || $1 == partial || $1 == paused || $1 == restarting ]]; then
    if [ "$1" = success ]; then [ "$rc" = 0 ] || exit 1; else [ "$rc" != 0 ] || exit 1; fi
    if command -v sha256sum >/dev/null; then sha256sum -c backups/*.sha256 >/dev/null || exit 1
    else shasum -a 256 -c backups/*.sha256 >/dev/null || exit 1; fi
    [ "$(tar -xOzf backups/*.tar.gz data/mysql/sample)" = sample ]
  else
    [ "$rc" != 0 ] && ! compgen -G 'backups/manual-backup-*' >/dev/null
  fi
)
for scenario in busy collision noLink publishFail down archive verify digest restart partial paused restarting success keep08 keepQuoted keepZero keepError future; do
  if manual_backup_case "$scenario"; then ok "手动备份与恢复 $scenario"; else bad "手动备份与恢复 $scenario"; fi
done

grep -Fq '缺少 sha256sum / shasum，无法校验备份完整性' "$ROOT/tools/doctor.sh" \
  && ok "doctor 在缺校验工具时不再误报备份损坏" \
  || bad "无 sha256sum/shasum 时把工具缺失报成校验失败"

# ── CI 静态审计门禁：未知参数 / 扫描失败必须 fail-closed ──────────
for audit in php8-audit sql-audit exec-audit; do
  if "$ROOT/tools/${audit}.sh" --strcit >/dev/null 2>&1; then
    bad "$audit 未知参数被静默当作报告模式（门禁可被拼写错误绕过）"
  else
    ok "$audit 拒绝未知参数"
  fi
  if grep -Fq '避免漏检' "$ROOT/tools/${audit}.sh"; then
    ok "$audit 扫描失败时中止而非漏检放行"
  else
    bad "$audit 扫描失败可能被当作 0 命中静默放行"
  fi
done

# ── 一键脚本：摘要如实 + 参数 fail-closed ─────────────────────────
grep -Fq 'AUTO_UPDATE_DONE=0' "$ROOT/install.sh" \
  && grep -Fq '自动更新: 未完成（定时任务安装失败' "$ROOT/install.sh" \
  && ok "install 摘要在调度安装失败时不再虚报「已启用」" \
  || bad "自动更新调度安装失败仍打印已启用"
grep -Fq 'MODE_MARKER_PREV_EFFECTIVE=' "$ROOT/install.sh" \
  && grep -Fq 'ENV_REWRITTEN=1' "$ROOT/install.sh" \
  && ok "安装失败时按旧有效模式恢复 .install_mode" \
  || bad "失败后 .env 已覆盖却删标记，升级可能误用另一套编排"
for sub in status reconcile; do
  arg="--jsn"; [[ "$sub" == "reconcile" ]] && arg="--dcn"
  if "$ROOT/np.sh" "$sub" "$arg" >/dev/null 2>&1; then
    bad "np.sh $sub 未知参数被静默忽略"
  else
    ok "np.sh $sub 拒绝未知参数"
  fi
done
grep -Fq 'systemd timer 存在却未运行' "$ROOT/np-auto-update.sh" \
  && ok "auto-update 状态对未运行的 timer 明确告警" \
  || bad "timer 存在但未运行不告警，自动更新静默失效"

# ── 日志函数 / 守护迁移 / 口令持久化 ─────────────────────────
if bash -c 'log(){ :; }; . "'"$ROOT"'/lib/common.sh"; declare -F info >/dev/null' >/dev/null 2>&1; then
  ok "预定义 log 后 source common.sh 仍得到 info"
else
  bad "入口预定义 log 后 info 缺失，调用报 command not found"
fi
grep -Fq '旧 cron 守护 $GUARD_CRON 未能删除' "$ROOT/dns.sh" \
  && ok "dns 守护迁移 systemd 后回读旧 cron 删除结果" \
  || bad "旧 cron 未删除仍报守护已启用，可能与 timer 重复执行"
grep -Fq 'PANEL_CRED_OK=1' "$ROOT/install.sh" \
  && grep -Fq '未能写入磁盘，重启后可能失效' "$ROOT/install.sh" \
  && ok "口令持久化失败时摘要不再把密码当有效凭证" \
  || bad "持久化失败仍把打印密码当有效凭证"
grep -Fq '删除外部镜像失败' "$ROOT/uninstall.sh" \
  && grep -Fq 'PURGE_IMG_FAIL' "$ROOT/uninstall.sh" \
  && ok "uninstall --purge-images 失败会计入汇总与退出码" \
  || bad "--purge-images 失败被管道吞掉，仍以 0 收尾"
grep -Fq '未能完全清理 Smarty 编译缓存' "$ROOT/upgrade.sh" \
  && ok "upgrade 清理模板缓存失败时不再虚报已清理" \
  || bad "模板缓存清理失败仍报已清理，升级后页面可能不更新"
grep -Fq '无 curl 时无法取得 HTTP 状态码' "$ROOT/np.sh" \
  && ok "np.sh 无 curl 时将端口标记为未探测而非 000" \
  || bad "无 curl 时健康面板被判 000 不可达，监控持续误告警"
grep -Fq '不支持额外参数' "$ROOT/np.sh" \
  && ok "np.sh version 拒绝多余参数" \
  || bad "np.sh version 静默忽略参数，自动化拿到文本而非预期格式"
grep -Fq '写入 BBR 状态文件失败' "$ROOT/lib/bbr.sh" \
  && ok "BBR 状态文件写入失败有告警" \
  || bad "BBR 状态写失败被静默忽略，监控读到陈旧状态"
grep -Fq 'systemctl is-active --quiet "${_unit}.timer"' "$ROOT/uninstall.sh" \
  && ok "卸载回读自动更新 timer 是否仍在运行" \
  || bad "timer 未停但文件已删时仍报已移除自动更新"
grep -Fq '未发现可备份内容（未生成备份）' "$ROOT/Makefile" \
  && ok "make backup 无可备份内容时返回失败" \
  || bad "未生成备份却返回成功，自动化误判备份完成"
grep -Fq 'systemctl is-active --quiet "${UNIT_NAME}.timer"' "$ROOT/np-auto-update.sh" \
  && ok "移除调度回读 timer 是否仍在运行" \
  || bad "disable 未生效仍报已移除自动更新"
grep -Fq 'rm -f "$CRON_FILE" 2>/dev/null || true' "$ROOT/np-auto-update.sh" \
  && ok "移除调度时 rm 失败不再触发 set -e 中止" \
  || bad "只读 /etc 下 rm 失败会中止脚本，回读告警分支执行不到"
grep -Fq "未知安装模式" "$ROOT/install.sh" \
  && ok "install 拒绝显式传入的未知 --mode" \
  || bad "install 静默把 --mode 笔误回落 full，可能误装 MySQL"
grep -Fq "未知镜像站" "$ROOT/mirror.sh" \
  && ok "mirror 拒绝未知 --mirror 值" \
  || bad "mirror 静默回落官方源，用户以为已换源"
grep -Fq '本地与远端已分叉，自动更新已停止' "$ROOT/np-auto-update.sh" \
  && ok "自动更新分叉时返回非 0" \
  || bad "仓库分叉后自动更新仍以 0 结束，失败状态不可见"
grep -Fq 'PHP 语法检查失败（见上方错误）' "$ROOT/Makefile" \
  && ok "php-lint 语法错误时失败而非打印通过" \
  || bad "php -l 失败仍打印「PHP 语法检查通过」，门禁失效"
grep -Fq 'set -e; if command -v docker' "$ROOT/Makefile" \
  && ok "compose-config 解析失败时中止" \
  || bad "compose config 失败仍打印校验通过"

grep -Fq '无法读取磁盘余量（df 不可用或输出异常）' "$ROOT/tools/doctor.sh" \
  && ok "doctor 无法读取磁盘余量时明确告警" \
  || bad "df 失败时磁盘检查静默跳过，巡检仍显示全绿"
grep -Fq '无法读取备份修改时间（find 失败）' "$ROOT/tools/doctor.sh" \
  && ok "doctor find 失败时不再把陈旧备份当成很新" \
  || bad "find 失败输出为空被当作备份新鲜，陈旧备份无人处理"

# ── 3.3.0 品牌化命名：仓库 / 命令 / 容器 / 网络 / 标签 ──
[[ -f "$ROOT/np.sh" && -L "$ROOT/ep.sh" ]] \
  && ok "一键命令 np.sh 存在且保留 ep.sh 兼容软链" || bad "np.sh / ep.sh 兼容软链缺失"
[[ -f "$ROOT/np-auto-update.sh" && -L "$ROOT/auto-update.sh" ]] \
  && ok "自动更新脚本 np-auto-update.sh 与兼容软链齐全" || bad "自动更新脚本改名不完整"
grep -Fq 'container_name: nextpanel' "$ROOT/docker-compose.yml" \
  && grep -Fq 'name: nextpanel_net' "$ROOT/docker-compose.yml" \
  && grep -q '^  nextpanel:' "$ROOT/docker-compose.yml" \
  && ok "Compose 服务 / 容器 / 网络均为 nextpanel" || bad "Compose 命名未完成重构"
grep -Fq 'com.nextpanel.role=infra' "$ROOT/docker-compose.yml" \
  && ! grep -rq 'com.kangle.role' "$ROOT/docker-compose.yml" "$ROOT/add_php.sh" "$ROOT/data/kangle/nodewww/webftp/framework/api/docker.api.php" \
  && ok "基础设施标签统一为 com.nextpanel.role" || bad "旧容器标签残留"
grep -Fq -- '--nextpanel-pass=*|--kangle-pass=*' "$ROOT/install.sh" \
  && ok "安装参数更名并保留旧别名" || bad "安装参数未提供 nextpanel 主名"
grep -Fq 'REPO_URL="https://github.com/siruibot/NextPanel.git"' "$ROOT/install.sh" \
  && ok "自举仓库地址指向 NextPanel" || bad "仓库地址未更新"

printf '\n----------------------------------------------\n'
printf 'PASS=%d FAIL=%d\n' "$PASS" "$FAIL"
[[ "$FAIL" -eq 0 ]] || exit 1
