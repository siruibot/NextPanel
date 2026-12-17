# 参数化 PHP-FPM 镜像：用于 add_php.sh 动态接入额外 PHP 版本
# 构建（远端低内存主机务必 -j2，-j$(nproc) 会 OOM）：
#   docker build -f php-fpm/Dockerfile --build-arg PHP_VERSION=8.3 -t nextpanel-php83 .
# 实际部署由 add_php.sh 经 compose 触发；容器名 = phpfpm-<phpXX>，
# compose 服务名保留 <phpXX>（如 php83），引擎核心 ext/tpl_<phpXX>/config.xml 的
# fastcgi host 指向服务名别名，因此面板/验收既可用 `docker exec phpfpm-php83`
# 也可用 `docker compose restart php83` 操作同一容器。
ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-fpm

# PHP 官方 2026-12-17 安全修复基线（同时也覆盖 2026-11-19 与 2026-10-21 修复）：
#   8.2.37 / 8.3.38 / 8.4.29 / 8.5.14 / 8.6.1
# 构建期 fail-closed：即使 Docker 本地缓存了旧的基础镜像，也不会把带高危漏洞的
# PHP 打进业务容器。需要离线兼容旧分支时显式传 --build-arg NP_ALLOW_EOL_PHP=1。
ARG NP_ALLOW_EOL_PHP=0
RUN set -eu; \
    v="$(php -r 'echo PHP_VERSION;')"; \
    branch="${v%.*}"; \
    case "$branch" in \
      8.2) min="8.2.37" ;; \
      8.3) min="8.3.38" ;; \
      8.4) min="8.4.29" ;; \
      8.5) min="8.5.14" ;; \
      8.6) min="8.6.1" ;; \
      *) min="" ;; \
    esac; \
    if [ "$NP_ALLOW_EOL_PHP" = "1" ]; then \
      echo "[warn] NP_ALLOW_EOL_PHP=1：跳过 PHP 安全基线检查（当前 PHP $v）"; \
    elif [ -z "$min" ]; then \
      echo "[error] PHP $v 已 EOL/不受支持：官方不再提供安全修复（基线 8.2.37/8.3.38/8.4.29/8.5.14/8.6.1）；请改用受支持版本，或显式传 NP_ALLOW_EOL_PHP=1 仅用于离线兼容构建" >&2; \
      exit 1; \
    elif ! MIN="$min" php -r 'exit(version_compare(PHP_VERSION, getenv("MIN"), ">=") ? 0 : 1);'; then \
      echo "[error] PHP $v 低于官方安全基线 $min（2026-12-17 安全发布修复 15 个 CVE）；请先 docker pull php:${PHP_VERSION}-fpm 或使用更新镜像后重建" >&2; \
      exit 1; \
    else \
      echo "[php] 安全基线检查通过：PHP $v >= $min"; \
    fi

# 固定 C locale：缓解 CVE-2026-128988（PHP 与 shell 使用遗留多字节字符集时
# escapeshellcmd/escapeshellarg 可被多字节尾字节绕过）。PHP 默认 C locale，
# /bin/sh 继承 LANG/LC_ALL=C 后与 PHP 字节解释一致；选 C 而非 C.UTF-8 是为兼容
# CentOS 7 等未内置 C.UTF-8 的基础镜像（避免 locale 缺失告警并回退）。
ENV LANG=C LC_ALL=C

# 站点常用扩展；pdo_mysql / mysqli 满足“额外 PHP 需可访问 mysql”的要求。
# 基线扩展含 exif：docker-php-ext-install 产物带 /usr/local/etc/php/conf.d/
# docker-php-ext-exif.ini，属镜像级常驻启用——面板删除自己的 zz-panel ini 并
# 重启容器后 `php -m` 仍应出现 exif（“镜像级基线不受面板开关影响”验收断言）。
# 注意：OPcache 自 PHP 5.5 起已内置在官方 php:*-fpm 镜像中，且 PHP 8.5+ 再次执行
# docker-php-ext-install opcache 会因无法生成共享模块而失败，因此不再重复安装。
#
# soap 是“面板动态扩展开关”的演示靶：与 redis 同模式——镜像内预编好 soap.so，
# 但构建末尾删除其出厂启用 ini，基线 `php -m` 为 0；面板开关在 zz-panel 挂载
# 目录写 enable-soap.ini 并重启容器 → 1，删文件再重启 → 0（0→1→0 闭环验收）。
# 选 soap 而非 redis：源码随 PHP 自带，离线可构建，无需 PECL/网络。
#
# zz-panel 子目录由面板（phpset 控制器）经宿主挂载写入，容器内只读。
# 编译依赖与 docker-php-ext-install 清单一一对应：
#   gd->libpng/libjpeg/libfreetype；zip->libzip+zlib；intl->libicu；mbstring->libonig；
#   soap->libxml2（源码随 PHP 自带但链接 libxml2 头文件，缺 libxml2-dev 该步编译失败）；
#   pdo_mysql/mysqli 走内置 mysqlnd、exif 无外部依赖，均不需要额外 -dev 包。
#   zlib1g-dev 虽可由 libzip-dev 隐式带入，此处显式列出以防上游依赖解析变化。
# 国内构建加速：可选 Debian 软件源镜像（由 add_php.sh 按 .env 的 MIRROR_BASE 推导）。
# 空值 = 保持基础镜像默认源；只改写 Debian 官方域名，不影响其它自定义源。
# 使用 http 避免 slim 镜像在安装 ca-certificates 前无法校验 https 证书。
ARG APT_MIRROR=
RUN if [ -n "$APT_MIRROR" ]; then \
        sec="${APT_MIRROR%/*}/debian-security"; \
        for f in /etc/apt/sources.list /etc/apt/sources.list.d/debian.sources; do \
            [ -f "$f" ] || continue; \
            sed -i -E \
                -e "s#https?://deb\.debian\.org/debian#${APT_MIRROR}#g" \
                -e "s#https?://security\.debian\.org/debian-security#${sec}#g" "$f"; \
        done; \
    fi; \
    apt-get update && apt-get install -y --no-install-recommends \
        libpng-dev libjpeg-dev libfreetype6-dev libzip-dev zlib1g-dev libonig-dev \
        libicu-dev libxml2-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j2 \
        pdo_mysql mysqli gd zip intl mbstring exif \
    && docker-php-ext-install -j2 soap \
    && rm -f /usr/local/etc/php/conf.d/docker-php-ext-soap.ini \
    && mkdir -p /usr/local/etc/php/conf.d/zz-panel \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# PHP 只扫描 PHP_INI_SCAN_DIR 列出的目录（不递归子目录）：zz-panel 是挂载进来的
# 子目录，必须显式加入扫描路径，面板写入的 enable-*.ini 才会被加载；同时保留
# 默认两级，确保 php.ini 与 docker-php-ext-*.ini（镜像级基线）照常生效。
# 目录不存在时 PHP 自动跳过，未挂载 zz-panel 的裸容器不受影响。
ENV PHP_INI_SCAN_DIR="/usr/local/etc/php:/usr/local/etc/php/conf.d:/usr/local/etc/php/conf.d/zz-panel"

# 创建与 kangle 站点同组（GID 1100），使共享 /home/ftp 的站点目录对 fpm worker 可读
RUN groupadd -g 1100 epftpuser 2>/dev/null || true

# 覆盖默认 pool：worker 使用 www-data 用户 + epftpuser 组，
# 以便读取 /home/ftp/t/<vhost>/wwwroot（该目录组为 1100，权限 750）
RUN { \
    echo '[global]'; \
    echo 'daemonize = no'; \
    echo 'emergency_restart_threshold = 10'; \
    echo 'emergency_restart_interval = 1m'; \
    echo 'process_control_timeout = 10s'; \
    echo '[www]'; \
    echo 'user = www-data'; \
    echo 'group = epftpuser'; \
    echo 'listen = 9000'; \
    echo 'catch_workers_output = yes'; \
    echo 'pm = dynamic'; \
    echo 'pm.max_children = 8'; \
    echo 'pm.start_servers = 2'; \
    echo 'pm.min_spare_servers = 1'; \
    echo 'pm.max_spare_servers = 3'; \
    echo 'pm.max_requests = 500'; \
    echo 'listen.backlog = 4096'; \
    echo 'request_terminate_timeout = 300s'; \
} > /usr/local/etc/php-fpm.d/zz-nextpanel.conf

# ── 性能与安全基线（容器级，不覆盖站点自定义 ini）─────────────────────────
# OPcache 是 PHP-FPM 场景收益最大的优化项：编译后的 opcode 常驻共享内存，
# 避免每个请求重复解析/编译。参数按「中小站点 + 3.5G 主机」取值：
#   memory_consumption=128M    单容器 opcode 缓存上限（面板默认每 fpm 容器 768M 内存）
#   max_accelerated_files=20000  覆盖常见框架 + 用户代码文件数
#   validate_timestamps=1 / revalidate_freq=2  保留热更新能力（改文件 2s 内生效）
# validate_timestamps 不关闭是有意取舍：面板/用户会直接在站点目录改代码，
# 关闭后必须重启容器才能生效，收益不足以抵消运维成本。
# expose_php=Off 隐藏 X-Powered-By，减少版本指纹暴露。
# 不启用 JIT：对常规 PHP 站点收益有限，且会放大内存占用与兼容性风险。
RUN { \
    echo '[opcache]'; \
    echo 'opcache.enable = 1'; \
    echo 'opcache.enable_cli = 0'; \
    echo 'opcache.memory_consumption = 128'; \
    echo 'opcache.interned_strings_buffer = 16'; \
    echo 'opcache.max_accelerated_files = 20000'; \
    echo 'opcache.validate_timestamps = 1'; \
    echo 'opcache.revalidate_freq = 2'; \
    echo 'opcache.save_comments = 1'; \
    echo 'opcache.fast_shutdown = 1'; \
    echo '[PHP]'; \
    echo 'expose_php = Off'; \
    echo 'session.use_strict_mode = 1'; \
    echo 'session.cookie_httponly = 1'; \
    echo 'session.cookie_samesite = Lax'; \
    echo 'session.upload_progress.enabled = Off'; \
    echo 'realpath_cache_size = 4096k'; \
    echo 'realpath_cache_ttl = 120'; \
  } > /usr/local/etc/php/conf.d/zz-nextpanel-perf.ini

# ── 可选站点隔离（默认开启，见 README「额外 PHP 站点隔离」）──────────────────
# 独立 phpXX 容器没有 kangle 的 per-site ini 通道（PHPRC 仅内置 php74 有），
# 站点之间默认可互相读写 /home/ftp 与共享 /tmp 的 session。这里提供补偿：
#   np-isolate.php  请求级按 DOCUMENT_ROOT 收紧 open_basedir（站点根:/tmp）
#   90-np-opt.sh    由下方 ENTRYPOINT 在官方入口之前 source：恒定写入
#                   `user_ini.filename =`（站点目录可写，.user.ini 能覆盖
#                   auto_prepend_file 而关掉上面的隔离），再按环境变量追加
#                   auto_prepend_file / disable_functions 等可选项。
#                   禁用 .user.ini 是安全基线，不受任何开关控制。
# 注意：官方 php:*-fpm 的 docker-php-entrypoint 只执行 `exec "$@"`，并不遍历
# /docker-entrypoint.d/（那是 mysql/postgres 等镜像的约定）。仅把脚本 COPY 到
# 该目录永远不会运行——历史上站点隔离因此从未生效。这里用显式 entrypoint
# 包装：先 source 生成配置，再 exec 官方入口，保留其参数转发行为。
COPY np-isolate.php /usr/local/etc/php/np-isolate.php
COPY 90-np-opt.sh /usr/local/bin/np-opt.sh
COPY np-entrypoint.sh /usr/local/bin/np-entrypoint.sh
RUN chmod +x /usr/local/bin/np-opt.sh /usr/local/bin/np-entrypoint.sh
ENTRYPOINT ["/usr/local/bin/np-entrypoint.sh"]
# 覆盖 ENTRYPOINT 会清空基础镜像的 CMD；显式恢复默认进程，避免裸容器启动后以 0 退出。
CMD ["php-fpm"]

# php-fpm 默认监听 0.0.0.0:9000(tcp)，仅容器网络内可达，不暴露宿主机端口
EXPOSE 9000
