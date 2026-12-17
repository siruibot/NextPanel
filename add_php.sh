#!/usr/bin/env bash
#
# add_php.sh — 为 NextPanel 动态接入一个额外的 PHP 版本
#
# 原理：
#   启动一个独立的 phpX.X-fpm 容器（与 NextPanel 主容器同网络 nextpanel_net、仅共享 /home/ftp 站点目录），
#   并在引擎核心的 ext/ 下生成 tpl_phpXX/config.xml，注册一个指向该容器的 FastCGI server；
#   NextPanel 后台“默认PHP版本”下拉即可选择该版本。
#
# 用法：
#   ./add_php.sh 8.4        # 接入 PHP 8.4（受支持的安全修复分支）
#   ./add_php.sh 8.5        # 接入 PHP 8.5
# 注意：PHP 官方已停止为 8.1 及更早分支提供安全修复，php-fpm/Dockerfile 构建期
# 默认拒绝低于 2026-12-17 安全基线的运行时（仅离线兼容时可显式 NP_ALLOW_EOL_PHP=1）。
#
# 说明：
#   - 主容器已内置 php7.4，故 7.4 被排除。
#   - 额外 PHP 仅提供 web(FastCGI) 运行；CLI 仍为内置 php7.4。
#   - 容器不暴露宿主机端口，仅 nextpanel_net 内部可达。
#   - 配置与容器均写入 compose override，便于 docker compose up 复现。
#   - 本脚本独占生成/重写 docker-compose.override.yml：文件内只允许出现
#     由 ext/tpl_phpXX 目录推导出的 fpm 服务；每次执行按 ext 现状全量重建，
#     因此对历史版本（旧 override 缺 zz-panel 挂载 / 旧容器名）是幂等升级。
#   - 面板 PHP 扩展开关（vhost/control/phpset.ctl.php）落盘在
#     ./data/kangle/etc/php-fpm-ini/<phpXX>/（主容器内即
#     /vhs/kangle/etc/php-fpm-ini/<phpXX>/），各版本子目录以只读绑定进对应
#     fpm 容器的 /usr/local/etc/php/conf.d/zz-panel，容器重启后 enable-*.ini
#     即生效——所以这里必须 mkdir 并按版本挂载。
#
set -euo pipefail

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
EXT_DIR="$PROJECT_DIR/data/kangle/ext"
OVERRIDE="$PROJECT_DIR/docker-compose.override.yml"
PHP_FPM_DIR="$PROJECT_DIR/php-fpm"
# 面板扩展开关 ini 落点根目录（phpset.ctl.php 使用按版本划分的子目录
# /vhs/kangle/etc/php-fpm-ini/<phpXX>/enable-<ext>.ini，PHP 扫描 conf.d 不递归，
# 因此每个 fpm 容器挂载各自的版本子目录到 zz-panel）
FPM_INI_ROOT="$PROJECT_DIR/data/kangle/etc/php-fpm-ini"
FPM_INI_CONTAINER_PATH="/usr/local/etc/php/conf.d/zz-panel"
# 容器名前缀：container_name=phpfpm-<phpXX>；compose 服务名仍是 <phpXX>，
# kangle ext 配置以 host='<phpXX>' 走 compose 网络别名解析，二者指向同一容器。
CONTAINER_PREFIX="phpfpm-"

# CDN-only 模式禁止接入额外 PHP：
#   该模式不安装网站环境（无 MySQL、无站点目录用途），额外 php-fpm 属于网站环境的一部分。
#   放行会导致容器白跑、且 override 文件在 upgrade.sh 中被 cdn 模式忽略，产生"配置了却不生效"的错觉。
if [[ -f "$PROJECT_DIR/lib/common.sh" ]]; then
  # shellcheck source=lib/common.sh
  . "$PROJECT_DIR/lib/common.sh"
  if declare -F mode_detect >/dev/null 2>&1 && [[ "$(cd "$PROJECT_DIR" && mode_detect)" == "cdn" ]]; then
    echo "错误: 当前为 CDN-only 安装模式（未安装网站环境），无法接入额外 PHP。"
    echo "      如需 MySQL 与站点 PHP，请重新运行 install.sh 并选择「全量模式」。"
    exit 1
  fi
fi

# docker compose 命令适配（v2 插件优先，回退 v1）——统一实现见 lib/compose.sh
if [[ -f "$PROJECT_DIR/lib/compose.sh" ]]; then
  # shellcheck source=lib/compose.sh
  . "$PROJECT_DIR/lib/compose.sh"
fi
case "${1:-}" in
  -h|--help|help)
    sed -n '2,/^set -euo pipefail/p' "$0" | sed '$d; s/^# \{0,1\}//'
    exit 0 ;;
esac

compose_detect || { echo "错误: 未检测到 docker compose，请先安装并启动 Docker。" >&2; exit 1; }

usage() { echo "用法: $0 <php版本, 如 8.4>"; exit 1; }

VERSION="${1:-}"
[[ -z "$VERSION" ]] && usage
# 只接受一个版本号：`add_php.sh 8.4 --json` 之类多余参数若被静默忽略，
# 调用方会以为参数已生效，实际被丢弃且退出 0。
[[ "$#" -le 1 ]] || { echo "错误: 多余参数: ${*:2}（仅接受一个 PHP 版本号）" >&2; exit 1; }
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+$ ]] || { echo "错误: 版本格式应为 X.X (如 8.4)"; exit 1; }
[[ "$VERSION" == "7.4" ]] && { echo "php 7.4 已内置在主容器，无需添加。"; exit 1; }

PHP_KEY="php${VERSION/./}"   # 8.4 -> php84
# ext 目录与 compose 服务名统一按 phpXX（两位）命名。8.10 / 10.0 这类三位标识
# 会写出 tpl_php810 配置却无法被 override 收录，最后提示「已接入」但站点选不到，
# 留下半套配置；这里直接拒绝。
[[ "$PHP_KEY" =~ ^php[0-9][0-9]$ ]] \
  || { echo "错误: 暂不支持该版本号 $VERSION（仅支持 X.Y 形式的两位标识，如 8.4）" >&2; exit 1; }

# phpXX -> X.X（用于重建 override 时还原 build arg）
key_to_version() {
  local v="${1#php}"
  echo "${v:0:1}.${v:1}"
}

echo "==> 接入 PHP $VERSION (标识 $PHP_KEY)"

# 国内构建加速：按 .env 的 MIRROR_BASE 推导 Debian 软件源镜像。
# php:*-fpm 基础镜像是 Debian，构建扩展时 apt 走官方源在国内较慢。
APT_MIRROR=""
_MIRROR_BASE=""
if declare -F dotenv_get >/dev/null 2>&1; then
  _MIRROR_BASE="$(dotenv_get MIRROR_BASE "$PROJECT_DIR/.env" 2>/dev/null || true)"
elif [[ -f "$PROJECT_DIR/.env" ]]; then
  _MIRROR_BASE="$(sed -n 's/^[[:space:]]*MIRROR_BASE[[:space:]]*=[[:space:]]*//p' "$PROJECT_DIR/.env" | tail -1)"
  _MIRROR_BASE="${_MIRROR_BASE%\"}"
  _MIRROR_BASE="${_MIRROR_BASE#\"}"
fi
case "$_MIRROR_BASE" in
  *mirrors.aliyun.com*)           APT_MIRROR="http://mirrors.aliyun.com/debian" ;;
  *mirrors.cloud.tencent.com*)    APT_MIRROR="http://mirrors.cloud.tencent.com/debian" ;;
  *mirrors.huaweicloud.com*)      APT_MIRROR="http://mirrors.huaweicloud.com/debian" ;;
  *mirrors.tuna.tsinghua.edu.cn*) APT_MIRROR="http://mirrors.tuna.tsinghua.edu.cn/debian" ;;
  *mirrors.ustc.edu.cn*)          APT_MIRROR="http://mirrors.ustc.edu.cn/debian" ;;
  *mirrors.volces.com*)           APT_MIRROR="http://mirrors.volces.com/debian" ;;
esac
[[ -n "$APT_MIRROR" ]] && echo "    Debian 软件源加速: $APT_MIRROR"

# 0. 面板扩展开关落点目录（版本子目录必须存在于宿主，bind 挂载才不会由
#    docker 以 root 目录代建；重复执行无害）
mkdir -p "$FPM_INI_ROOT/$PHP_KEY"
echo "    已确保 $FPM_INI_ROOT/$PHP_KEY 存在"

# 1. 生成 ext 配置（server 指向同网络服务名 phpXX:9000，compose 网络别名可解析）
mkdir -p "$EXT_DIR/tpl_$PHP_KEY"
# 原子写：中断 / 磁盘满时若留下半截 XML，kangle 下次重载会解析失败，
# 表现为「加一个 PHP 版本把整块面板弄挂」，且坏文件会一直留在 ext/ 里。
if ! cat <<EOF | atomic_write "$EXT_DIR/tpl_$PHP_KEY/config.xml" 0644
<!--#start 600 -->
<config>
<server name='$PHP_KEY' proto='fastcgi' host='$PHP_KEY' port='9000' life_time='60' max_error_count='10'/>
<vh_templete name='php:$PHP_KEY' templete='html' index='index.php'>
<map file_ext='php' extend='server:$PHP_KEY' allow_method='*'/>
</vh_templete>
</config>
EOF
then
  echo "错误: 写入 $EXT_DIR/tpl_$PHP_KEY/config.xml 失败（磁盘/权限）" >&2
  exit 1
fi
echo "    已写入 $EXT_DIR/tpl_$PHP_KEY/config.xml"

# 2. 全量重建 compose override（幂等）：以 ext/tpl_phpXX 目录为唯一真源，
#    每个服务都带 zz-panel 只读挂载与新容器名 phpfpm-<phpXX>。
#    旧部署升级场景：此前 override 缺挂载 / 容器名为裸 phpXX，仅追加新服务无法修复，
#    故整体重写；该文件本来就只由本脚本生成，不存在需保留的手工内容。
{
  cat <<'EOF'
# 由 add_php.sh 自动生成：动态接入的额外 PHP 版本（独立 fpm 容器）
# 复现: docker compose -f docker-compose.yml -f docker-compose.override.yml up -d
# 注意: 本文件由 add_php.sh 独占维护，请勿手工编辑（会被全量重建覆盖）。
# zz-panel 卷: 面板「PHP扩展开关」在宿主 ./data/kangle/etc/php-fpm-ini/<phpXX>/ 写
#             enable-<ext>.ini，经该只读挂载进入对应 fpm 容器的 php conf.d 扫描目录
#             （镜像 PHP_INI_SCAN_DIR 已包含 zz-panel，见 php-fpm/Dockerfile）。
services:
EOF
  found=0
  # 收集本次 override 覆盖的全部 fpm 服务：历史版本也必须一并 up -d，
  # 否则仅重写文件不会给已存在的旧容器补上 zz-panel 挂载 / 新容器名。
  FPM_KEYS=()
  for d in "$EXT_DIR"/tpl_php[0-9]*; do
    [[ -d "$d" ]] || continue
    key="$(basename "$d")"; key="${key#tpl_}"
    # 只认 phpXX（两位版本号，与 VERSION 校验 ^[0-9]+\.[0-9]+$ 同宽）；
    # php74 内置于主容器无独立服务；异常目录跳过
    [[ "$key" =~ ^php[0-9]{2}$ ]] || continue
    [[ "$key" == "php74" ]] && continue
    FPM_KEYS+=("$key")
    v="$(key_to_version "$key")"
    # 自愈：为存量版本补建开关子目录（老部署由旧脚本生成时不存在该目录）
    mkdir -p "$FPM_INI_ROOT/$key"
    cat <<EOF
  $key:
    build:
      context: ./php-fpm
      args:
        PHP_VERSION: "$v"
        APT_MIRROR: "$APT_MIRROR"
    container_name: $CONTAINER_PREFIX$key
    restart: unless-stopped
    stop_grace_period: 30s
    # 就绪判定：9000 端口可建立连接（仅检查端口，不触发业务请求）
    healthcheck:
      test: ["CMD-SHELL", "php -r 'exit(@fsockopen(\\"127.0.0.1\\",9000)?0:1);'"]
      interval: 20s
      timeout: 5s
      retries: 5
      start_period: 20s
    # 禁止提权：php-fpm 无需 setuid 二进制即可运行
    security_opt:
      - no-new-privileges:true
    # 集成步（3.5G 主机防 OOM）：每个 fpm 容器限内存 768M
    mem_limit: 805306368
    # 禁用 swap 抖动：与内存上限保持一致
    memswap_limit: 805306368
    # 防 fork 炸弹 / PID 耗尽：正常 FPM 工作进程远低于该值
    pids_limit: 4096
    # 高并发文件句柄上限
    ulimits:
      nofile:
        soft: 65535
        hard: 65535
    # 日志轮转：避免长期运行撑爆宿主磁盘
    logging:
      driver: json-file
      options:
        max-size: "100m"
        max-file: "3"
    # 标记基础设施容器，宿主容器管理功能自动隐藏，避免误操作
    labels:
      - "com.nextpanel.role=infra"
    # 可选站点隔离（默认 0 = 不改变行为）：
    #   由 compose 在启动时从 .env/环境变量插值，改 .env 后 docker compose up -d 即生效，
    #   无需重新运行本脚本。机制见 php-fpm/np-isolate.php 与 90-np-opt.sh。
    environment:
      NP_PHP_BASEDIR_ISOLATE: "\${NP_PHP_BASEDIR_ISOLATE:-1}"
      NP_PHP_DISABLE_EXEC: "\${NP_PHP_DISABLE_EXEC:-0}"
      NP_PHP_URL_FOPEN: "\${NP_PHP_URL_FOPEN:-1}"
    # 仅 nextpanel_net 内部可达，不暴露宿主机端口
    volumes:
      # 仅挂载站点根目录。此前整块 ./data/kangle:/vhs/kangle:rw 无实际用途，却让
      # 站点 PHP 能读到面板源码（如 dbadmin_sso_config.php 中的 PMA_SSO_SECRET），
      # 进而派生任意库的派生账号密码 → 跨租户数据库控制；已移除该挂载。
      # 下方按版本只读挂载的 zz-panel 才是扩展开关的实际落点。
      - ./data/homeftp:/home/ftp:rw
      # 面板 PHP 扩展开关落点（按版本子目录，只读）；镜像内 PHP_INI_SCAN_DIR 已包含该目录
      - ./data/kangle/etc/php-fpm-ini/${key}:${FPM_INI_CONTAINER_PATH}:ro
    networks:
      - nextpanel_net
EOF
    found=1
  done
  if [[ "$found" != "1" ]]; then
    echo "错误: 未推导出任何 fpm 服务（内部状态异常）" >&2
    exit 1
  fi
} > "$OVERRIDE.tmp"
# 替换前先让 compose 真正解析一遍：生成异常（磁盘满 / 挂载缺失）时若直接覆盖，
# 原本可用的 override 会被写坏，已接入的 PHP 版本随之下线。
if ! "${DC[@]}" -f "$PROJECT_DIR/docker-compose.yml" -f "$OVERRIDE.tmp" config >/dev/null 2>&1; then
  rm -f "$OVERRIDE.tmp"
  echo "错误: 生成的 docker-compose.override.yml 无法被 compose 解析，已保留原配置" >&2
  exit 1
fi
mv "$OVERRIDE.tmp" "$OVERRIDE"
echo "    已重建 $OVERRIDE"

# 3. 启动/收敛容器（走 compose，自动构建带扩展的镜像；配置未变时 up -d 为 no-op）
#    存量升级自愈：旧镜像没有 PHP_INI_SCAN_DIR（zz-panel 不会被扫描）也没有
#    exif/soap 基线，`up -d` 不会因 Dockerfile 变化自动重建，必须显式 build。
COMPOSE_CMD=()
# DC 现在是数组：(docker compose) 或 (docker-compose)；用 [*] 拼接后判断
if [[ "${DC[*]:-}" == "docker compose" ]]; then
  COMPOSE_CMD=(docker compose)
else
  COMPOSE_CMD=(docker-compose)
fi
COMPOSE_CMD+=(-f "$PROJECT_DIR/docker-compose.yml" -f "$OVERRIDE")
# 逐个检查镜像是否具备面板扩展开关所需的 ini 扫描目录；缺失（包含历史版本）
# 必须显式 build，否则仅重写 override 不会让旧容器换镜像 / 补挂载。
for k in "${FPM_KEYS[@]}"; do
  # 先取全量再 grep：pipefail 下 docker inspect 输出多行 env 后 grep 命中提前退出，
  # docker inspect 收 SIGPIPE 返回 141，整条管道被判为"未命中" → 正常容器被无意义 rebuild。
  _di_out="$(docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "${CONTAINER_PREFIX}${k}" 2>/dev/null || true)"
  if ! grep -q '^PHP_INI_SCAN_DIR=' <<<"$_di_out"; then
    echo "    检测到 ${CONTAINER_PREFIX}${k} 缺失或为旧镜像（无 PHP_INI_SCAN_DIR），重建镜像..."
    "${COMPOSE_CMD[@]}" build "$k"
  fi
done
# 必须带上全部历史版本：只 up -d 新版本时，旧容器仍沿用旧挂载 / 旧容器名，
# 面板扩展开关对旧版本静默失效（文件已改、容器未重建）。
"${COMPOSE_CMD[@]}" up -d "${FPM_KEYS[@]}"
echo "    容器已启动：${FPM_KEYS[*]}"
# 就绪回读：up -d 返回 0 只代表容器已创建，fpm 崩溃重启 / 版本无法构建时同样返回 0。
# 不确认 9000 可连就打印「已接入」，用户切到该版本后只会得到 502。
_fpm_ok=0
for _i in $(seq 1 20); do
  if docker exec "${CONTAINER_PREFIX}${PHP_KEY}" php -r 'exit(@fsockopen("127.0.0.1",9000)?0:1);' >/dev/null 2>&1; then
    _fpm_ok=1
    break
  fi
  sleep 2
done
if [[ "$_fpm_ok" -ne 1 ]]; then
  echo "错误: ${CONTAINER_PREFIX}${PHP_KEY} 启动后 9000 端口不可达（PHP-FPM 未就绪）" >&2
  docker logs --tail 30 "${CONTAINER_PREFIX}${PHP_KEY}" >&2 2>/dev/null || true
  exit 1
fi

# 4. 重载 kangle 使其加载新 ext 配置
# 镜像不保证有 pgrep，也不保证写入 /var/run/kangle.pid；取不到 pid 就退化为
# 重启容器（会短暂中断站点），因此优先直接扫 /proc 取 kangle 主进程。
KANGLE_PID="$(docker exec nextpanel sh -c '
  for f in /proc/[0-9]*/comm; do
    [ "$(cat "$f" 2>/dev/null)" = kangle ] && { p=${f#/proc/}; echo "${p%/comm}"; break; }
  done' 2>/dev/null || true)"
if [[ -n "$KANGLE_PID" ]] && docker exec nextpanel kill -HUP "$KANGLE_PID" 2>/dev/null; then
  echo "    已发送 HUP 重载引擎核心（pid=$KANGLE_PID）"
else
  echo "    HUP 失败，尝试重启引擎核心容器..."
  # 重启也失败时不能继续打印「已接入」：新 ext 配置从未被 kangle 加载，
  # 后台下拉里能看到 phpXX，切过去却仍是旧版本 / 502。
  if ! docker restart nextpanel >/dev/null; then
    echo "错误: 重启引擎核心容器失败，PHP ${VERSION} 配置未生效（请手动重启后重试）" >&2
    exit 1
  fi
fi

echo "完成: PHP ${VERSION} 已接入。NextPanel 后台「默认PHP版本」下拉现已可选 ${PHP_KEY}。"
echo "      在站点或节点设置中将 PHP 版本切换为 $PHP_KEY 即可生效。"
echo "      面板「PHP扩展开关」落点: ./data/kangle/etc/php-fpm-ini/${PHP_KEY}/ -> 容器 ${FPM_INI_CONTAINER_PATH} (ro)"
