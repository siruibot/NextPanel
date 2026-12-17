# kangle/Dockerfile
# 主容器：引擎核心 + NextPanel（NextPanel 后台 webftp/dbadmin 走系统 PHP 7.4 CGI，
#     站点 PHP 可经内嵌 tpl_php 或 compose 内的独立 php7.4 容器处理）。
#
# 基础镜像：CentOS 7。
#   - 与 kangle 发行版所用基础系统（CentOS 7）一致，确保 kangle 二进制及内嵌 PHP
#     扩展的 ABI / glibc 兼容（已在干净 centos:7 内 ldd 校验）。
#   - CentOS 7 已 EOL，官方源下线，改走 vault.centos.org 归档源。
#
# 设计：镜像只提供“运行时环境”（CentOS7 + kangle 依赖库 + cron + memcached +
#      PHP 7.4 运行时），引擎核心 / NextPanel 程序文件由 compose 以 bind 方式挂到
#      /vhs/kangle（来自本仓库 data/kangle/）。
#
# 依赖库说明（ldd 校验结论，均不依赖任何外部镜像，全部以“文件 vendoring”方式打入）：
#   - libmcrypt 2.5.8（标准 LGPL 库）：kangle 内嵌 tpl_php56 的 NEEDED 库，基础仓库
#     不含，已 vendoring 到本仓库 kangle/vendor/（libmcrypt.so.4 -> libmcrypt.so.4.4.8）。
#   - PHP 7.4 运行时（Remi PHP 7.4.33）：NextPanel 后台 webftp/dbadmin 通过
#     /usr/bin/php74-cgi 执行，其全部依赖库（libgd / ImageMagick / libmemcached /
#     oniguruma / libpq / libsodium / libxslt / libzip / freetype / libjpeg / libpng /
#     X11 等）已自发行版抽取并 vendoring 到 kangle/vendor/php74.tar.gz，在构建期解包
#     到镜像对应绝对路径并 ldconfig，与源项目行为一致。

# ── pure-ftpd 1.0.54：在与运行时一致的 CentOS 7 基座从固定源码构建 ──
# 旧实现直接携带 1.0.52 预编译二进制，无法审计其编译选项，也无法跟进上游修复。
# 构建阶段只交付 pure-ftpd / pure-authd；gcc、make 与源码均不进入最终镜像。
FROM centos:7.9.2009 AS pureftpd-build
ARG MIRROR_BASE=https://mirrors.aliyun.com
ARG CENTOS_VAULT_VER=7.9.2009
ARG PURE_FTPD_VERSION=1.0.54
ARG PURE_FTPD_SHA256=dc9140420ec44f7829579591ff378aa6396b4604b9c6aeae847368e0f35bd7b2
RUN sed -i \
      -e "s|^mirrorlist=|#mirrorlist=|" \
      -e "s|^#baseurl=http://mirror\.centos\.org/centos/[$]releasever|baseurl=${MIRROR_BASE}/centos-vault/${CENTOS_VAULT_VER}|" \
      /etc/yum.repos.d/CentOS-Base.repo \
    && sed -i "s|^baseurl=${MIRROR_BASE}/centos-vault/${CENTOS_VAULT_VER}/\([^ ]*\)|baseurl=${MIRROR_BASE}/centos-vault/${CENTOS_VAULT_VER}/\1 https://vault.centos.org/${CENTOS_VAULT_VER}/\1|" \
      /etc/yum.repos.d/CentOS-Base.repo \
    && yum install -y --setopt=tsflags=nodocs gcc make \
    && yum clean all \
    && curl -fsSL --retry 3 --retry-delay 2 --connect-timeout 15 --max-time 180 \
      "https://download.pureftpd.org/pub/pure-ftpd/releases/pure-ftpd-${PURE_FTPD_VERSION}.tar.gz" \
      -o /tmp/pure-ftpd.tar.gz \
    && echo "${PURE_FTPD_SHA256}  /tmp/pure-ftpd.tar.gz" | sha256sum -c - \
    && tar -xzf /tmp/pure-ftpd.tar.gz -C /tmp \
    && cd "/tmp/pure-ftpd-${PURE_FTPD_VERSION}" \
    && CFLAGS='-O2 -fstack-protector-strong -D_FORTIFY_SOURCE=2' \
       LDFLAGS='-Wl,-z,relro,-z,now' \
       ./configure --prefix=/usr --without-capabilities --with-extauth \
    && make -j"$(nproc)" \
    && mkdir -p /out \
    && install -m 0755 src/pure-ftpd src/pure-authd /out/ \
    && /out/pure-ftpd -h 2>&1 | grep -q 'pure-ftpd v1.0.54' \
    && test -x /out/pure-authd

# 固定 CentOS 7 最后一个小版本：`centos:7` 虽已冻结，但显式锁定可避免
# 将来 registry 标签策略变化带来的不可复现构建。
FROM centos:7.9.2009

# 固定 C locale：主容器内置 PHP 7.4 已 EOL，无法获得 CVE-2026-128988
# （遗留多字节字符集 shell 转义绕过）官方修复；PHP 默认 C locale，/bin/sh 继承
# LANG/LC_ALL=C 后双方字节解释一致，可消除该绕过前提（且 CentOS 7 必有 C）。
ENV LANG=C LC_ALL=C

# ── 架构硬约束（fail-closed）─────────────────────────────────────
# kangle 引擎核心二进制是 x86_64 专用（ldd 校验过 NEEDED 库全为 x86_64 ELF），
# 且 centos:7.9.2009 镜像本身也只有 amd64 变体。ARM/aarch64 上构建
# 必然走到 yum install 才莫名报 "exec format error" —— 提前 fail 并给明确指引。
# 需要 ARM 部署请用 x86_64 节点镜像（docker pull --platform linux/amd64）。
RUN arch_pkg="$(uname -m)" \
    && case "$arch_pkg" in \
         x86_64|amd64) echo "[arch] supported: $arch_pkg" ;; \
         *) echo "[error] NextPanel kangle 容器仅支持 x86_64/amd64 架构，当前为 $arch_pkg" >&2 \
            && echo "        ARM 部署请在 x86_64 机器上构建，或使用 QEMU 模拟：" >&2 \
            && echo "          docker buildx build --platform linux/amd64 ..." >&2 \
            && exit 1 ;; \
       esac

# ── 镜像站基址（构建期可覆盖，与项目根 mirror.sh 的选站结果保持一致）──────────────
#   覆盖方式：docker compose build --build-arg MIRROR_BASE=https://mirrors.cloud.tencent.com kangle
#   默认值阿里云：实测（2026-09）其 centos-vault/7.9.2009 各子仓库均返回 200。
ARG MIRROR_BASE=https://mirrors.aliyun.com
# CentOS 7 的最后一个发布版本。注意 centos:7 内 $releasever 恒为 "7"，而归档源
# **不存在 /7/ 这一级目录**，必须落到具体版本号。
ARG CENTOS_VAULT_VER=7.9.2009

# CentOS 7 已 EOL，官方 mirrorlist 与 mirror.centos.org 均已下线，必须改走归档源。
#
# ⚠️ 实测结论（2026-09-08，三条均为构建失败的直接根因）：
#   ① vault.centos.org 走 **http** 会被 CloudFront 按地区封禁，返回 403
#      "block access from your country"；同一路径换 **https** 即返回 200。
#      原实现用的正是 http —— 国内机器构建镜像必然失败。
#   ② 归档源**没有 /7/** 这一级，只有 /7.9.2009/ 等版本化目录（/7/ 实测 404）。
#   ③ 各家镜像站的 centos-vault 同样只有版本化目录，故需把 URL 里的 $releasever
#      整体替换为具体版本号，而不是沿用变量。
#
# baseurl 写成两个空格分隔的地址：yum 按 failovermethod=priority 顺序尝试，
# 首选所选镜像站，镜像站不可用时自动回退官方归档源（https），避免单站故障卡死构建。
# 说明：sed 中用 [$]releasever 而非 $releasever —— 前者是正则字符类，不会被 shell
# 当成变量展开，可安全地把字面量 "$releasever" 匹配出来。
RUN sed -i \
      -e "s|^mirrorlist=|#mirrorlist=|" \
      -e "s|^#baseurl=http://mirror\.centos\.org/centos/[$]releasever|baseurl=${MIRROR_BASE}/centos-vault/${CENTOS_VAULT_VER}|" \
      /etc/yum.repos.d/CentOS-Base.repo \
    && sed -i "s|^baseurl=${MIRROR_BASE}/centos-vault/${CENTOS_VAULT_VER}/\([^ ]*\)|baseurl=${MIRROR_BASE}/centos-vault/${CENTOS_VAULT_VER}/\1 https://vault.centos.org/${CENTOS_VAULT_VER}/\1|" \
      /etc/yum.repos.d/CentOS-Base.repo \
    && grep -q '^baseurl=' /etc/yum.repos.d/CentOS-Base.repo \
    && yum clean all

# kangle 及其内嵌 php(tpl_php) 扩展所需的运行时库（干净 centos:7 下 ldd 校验，仅需
# 少量 CentOS 7 基础仓库包）。freetype/libjpeg/libpng/libtool-ltdl 由 php74.tar.gz 提供，
# 此处不再重复安装，避免同名 soname 冲突。
#
# EPEL 步骤已移除（实测 2026-09-08）：
#   原实现先装 epel-release rpm 再装 lftp，注释称 lftp 来自 EPEL。实测 EPEL 7 的
#   primary.sqlite（13791 个包）中**不存在** lftp；而 CentOS 7.9 base 仓库中
#   lftp-4.4.8-12.el7_8.1 存在。下面 8 个包全部命中 base，EPEL 并非必需。
#   移除收益：① 不再依赖与镜像站强绑定的固定版本 rpm URL（换站即 404）；
#            ② 少引入一个 gpgcheck=0 的第三方源，镜像更小、供应链攻击面更窄。
# wget：data/kangle/bin/wget 是指向 /usr/bin/wget 的软链（面板 cron 调用），
# centos:7 基础镜像不预装 wget，与下面 mysqldump 同属“bin/ 软链悬空”缺陷。
RUN yum install -y --setopt=tsflags=nodocs \
        openssl sqlite memcached cronie tar which tzdata lftp wget curl \
    && yum clean all

# ── MySQL 客户端工具（mysqldump / mysql / mysqlbinlog）── 缺陷修复：备份空壳根因 ──
#
# 现象：data/kangle/bin/{mysqldump,mysql} 是指向 /usr/bin/mysqldump、/usr/bin/mysql 的
#   软链（随 compose bind 挂载进 /vhs/kangle/bin，供 backup.api.php / restore.api.php
#   以 kangle_bin_dir 拼接调用），但镜像里 /usr/bin 下没有任何 mysql 客户端
#   （远端取证：find / -name mysqldump -type f 于 kangle 容器内 0 命中）→ 软链悬空。
#   面板 exec(".../bin/mysqldump ... | 7z a ...") 时 mysqldump 退出 127 且被管道吞掉，
#   7z 把空 stdin 封成名为 xxx.sql.7z 的空壳包（远端实测：backup 目录仅剩 etc.7z.001）。
#
# 版本选择（远端 mc7 一次性容器实测，对照生产 mysql8=MySQL 8.4.13）：
#   - MySQL 5.5/5.6（vault os 仓库的 mysql-5.5.x）：客户端连 8.4 直接报
#     Authentication plugin 'caching_sha2_password' cannot be loaded → 不可用；
#   - MySQL 8.0.44 el7：connect 可用（native 账号 + caching_sha2 均通），但
#     --flush-logs 对 8.4 服务器报
#     "Got error: 1047: Unknown command when doing refresh"（客户端走旧 COM_REFRESH
#     子命令，8.4 已移除），--master-data 则内部执行 SHOW MASTER STATUS → 1064；
#   - MySQL 8.4.7 el7（官方仍为 el7 出 8.4 包）：以上路径全部 rc=0，dump 内容完整，
#     --master-data 正确产出 CHANGE REPLICATION SOURCE TO 注释 → 选用。
#     现固定到同系列 patch 8.4.10（仅修 bug，不改协议行为）；冒烟新增
#     「容器内 mysqldump 实际连库导出」断言，升级后行为由集成步持续验证。
#   本栈统一使用服务器默认认证插件（MySQL 8.4 = caching_sha2_password），面板
#   root 账号同口径；8.4 客户端对 caching_sha2/native 双通，备份导出不受影响。
#
# 供应链：与 docker CLI 同一策略 —— 固定版本 + 官方域名 + sha256 fail-closed。
#   sha256 于 2026-12-11 从 repo.mysql.com 实测下载计算（yum 会优先用本地文件，
#   sha256sum -c 通过后以 /tmp 路径安装，不再联网重取）。
#   四个包均为 x86_64/noarch，无 aarch64 变体混入。
#   --nogpgcheck：MySQL 官方签名公钥不在 centos:7 信任库内；完整性由上方逐包
#   sha256sum -c 硬校验承担（与镜像里既有的 EPEL 移除注释同一取舍口径）。
ARG MYSQL_CLIENT_VER=8.4.10
ARG MYSQL_CLIENT_REPO=https://repo.mysql.com/yum/mysql-8.4-community/el/7/x86_64
RUN set -eux; \
    cd /tmp; \
    for pkg in \
      "mysql-community-common-${MYSQL_CLIENT_VER}-1.el7.x86_64.rpm a48d7489037bcc44a18b02f258b4d2961461d0de420261b1d560d68c249e8d05" \
      "mysql-community-client-plugins-${MYSQL_CLIENT_VER}-1.el7.x86_64.rpm 402a569146cf2064c014e0cbd919e69ca60bd538b860139b0dd1ff2b156a978e" \
      "mysql-community-libs-${MYSQL_CLIENT_VER}-1.el7.x86_64.rpm eb81c7b1ffe1271c95049e9e15c75f620f0bc19a152890d433326e0c84fc4451" \
      "mysql-community-client-${MYSQL_CLIENT_VER}-1.el7.x86_64.rpm 498454c9f96384fdbe1c8edf837aa55dabbfe24117d2514dc80ffa80384e5935" \
    ; do \
      f=${pkg%% *}; h=${pkg##* }; \
      curl -fsSL --retry 3 --retry-delay 2 --connect-timeout 10 -m 300 \
        "${MYSQL_CLIENT_REPO}/${f}" -o "/tmp/${f}"; \
      echo "${h}  /tmp/${f}" | sha256sum -c -; \
    done; \
    yum install -y --nogpgcheck --setopt=tsflags=nodocs \
      "/tmp/mysql-community-common-${MYSQL_CLIENT_VER}-1.el7.x86_64.rpm" \
      "/tmp/mysql-community-client-plugins-${MYSQL_CLIENT_VER}-1.el7.x86_64.rpm" \
      "/tmp/mysql-community-libs-${MYSQL_CLIENT_VER}-1.el7.x86_64.rpm" \
      "/tmp/mysql-community-client-${MYSQL_CLIENT_VER}-1.el7.x86_64.rpm" \
    && rm -f /tmp/mysql-community-*.rpm \
    && ldconfig \
    && yum clean all; \
    mysqldump --version | grep -q "Ver ${MYSQL_CLIENT_VER}"; \
    mysqlbinlog --version | grep -q "Ver ${MYSQL_CLIENT_VER}"

# 认证插件（客户端侧）：8.4 客户端同时支持 caching_sha2_password 与
# mysql_native_password（连旧版 5.7 服务器仍需后者），镜像内全部保留，不裁剪。
# libmysqlclient.so.24 由 /etc/ld.so.conf.d/mysql-x86_64.conf + ldconfig 生效。

# vendoring 的第三方库（libmcrypt 2.5.8，标准库；来自本仓库 kangle/vendor/）。
COPY vendor/libmcrypt.so* /usr/lib64/

# vendoring 的 PHP 7.4 运行时（Remi PHP 7.4.33，含全部依赖库）。
# 解包到镜像对应绝对路径并刷新动态链接缓存。
COPY vendor/php74.tar.gz /tmp/php74.tar.gz
RUN tar xzf /tmp/php74.tar.gz -C / \
    && ldconfig \
    && rm -f /tmp/php74.tar.gz

# 停用 PHP memcached 扩展（远端部署实测修复）。
#
# 现象：容器内**每次**调用 php74（含每个 HTTP 请求）都向 stderr 输出
#   PHP Warning: PHP Startup: Unable to load dynamic library 'memcached.so'
#     (… undefined symbol: memcached_destroy_sasl_auth_data)
#
# 根因：memcached.so 来自 Remi 仓库（编译时链接较新的 libmemcached），而镜像里实际
#   生效的是 php74.tar.gz 中 vendoring 的旧版 libmemcached，符号缺失 → 加载失败。
#
# 影响面核实（确认无功能损失后才停用，而非简单屏蔽告警）：
#   ① 面板代码全量检索 `new Memcached` / `Memcache(` —— **0 处命中**，无代码依赖；
#   ② session.save_handler=files（非 memcached），登录会话不依赖它；
#   ③ 容器内 memcached 服务仍作为独立进程保留，仅 PHP 侧扩展不再加载。
#
# 处置：注释掉 50-memcached.ini 的 extension 行（保留 .so 文件），
#   便于将来补齐版本匹配的 libmemcached 时一行改回。最后 grep 做 fail-closed 断言，
#   防止 sed 未命中时构建静默通过。
RUN sed -i 's|^extension=memcached\.so|;extension=memcached.so ; 已停用：vendored libmemcached ABI 不匹配，且面板代码无依赖（见 Dockerfile 注释）|' \
        /etc/opt/remi/php74/php.d/50-memcached.ini \
    && grep -q '^;extension=memcached.so' /etc/opt/remi/php74/php.d/50-memcached.ini

# PHP 主运行时低负载与安全基线（空 php.d 配置在启动时最后加载，覆盖发行版默认值）：
#   - realpath_cache_size/ttl：缓存 realpath 结果，减少面板与站点 PHP 高频
#     file_exists/is_file/realpath 调用的 stat 系统调用（低负载高并发收益明显）；
#   - expose_php=Off：从运行时源头隐藏 X-Powered-By 版本指纹。
# 构建末尾 grep 做 fail-closed 断言，避免写错路径时静默失效。
RUN { \
        echo '; generated by NextPanel'; \
        echo 'expose_php = Off'; \
        echo 'realpath_cache_size = 4096k'; \
        echo 'realpath_cache_ttl = 120'; \
        echo 'session.upload_progress.enabled = Off'; \
        echo 'session.use_strict_mode = 1'; \
        echo 'zend.multibyte = Off'; \
    } > /etc/opt/remi/php74/php.d/99-nextpanel-perf.ini \
    && grep -q '^expose_php = Off' /etc/opt/remi/php74/php.d/99-nextpanel-perf.ini \
    && grep -q '^realpath_cache_size = 4096k' /etc/opt/remi/php74/php.d/99-nextpanel-perf.ini

# Docker CLI（静态二进制，仅客户端、不含 daemon）：用于面板内容器管理，并经宿主
# docker.sock 与宿主 Docker 守护进程通信；宿主级操作（SSH 端口 / root 密码 / 服务启停）
# 通过一次性特权子容器（busybox + nsenter）进入宿主命名空间执行，故本镜像无需 nsenter。
#
# 供应链加固（与 install.sh 的 acme.sh 同类问题）：
#   这个二进制以 root 身份安装进镜像，若下载内容被替换，等同于在镜像里预置后门。
#   Docker 官方**不提供**该 tarball 的 .sha256 文件（实测
#   .../docker-29.10.2.tgz.sha256 返回 404），因此下面的校验值是从镜像站实测下载后
#   计算得到——它能防住 CDN 缓存投毒、传输篡改与中间人替换，但不构成对上游本身的
#   背书（上游信任由 HTTPS + download.docker.com 官方域名承担）。
#
#     版本   : 29.10.2
#     字节数 : 78853339
#     sha256 : 6813af07af22b513006ef8c5a06ce9de8e19342274fdd300999ebd11ef5501d9
#     交叉验证 官方源与腾讯云独立镜像下载的 tarball 逐字节一致（2026-12-12）
#
#   ⚠️ 升级 Docker CLI 版本时必须同步重算 sha256，否则构建会在此处中断。
#      这是有意的 fail-closed：宁可构建失败，也不要静默装入未校验的二进制。
#      若确因上游重新打包导致哈希变化，请先人工核验新包来源再更新本值。
# 下载源：按 MIRROR_BASE 选择对应的国内 docker-ce 镜像（实测 2026-12 均可直接取到
# static 包），失败自动回退官方 download.docker.com；最终仍以 sha256 为准。
RUN set -eux; \
    dbase=""; \
    case "${MIRROR_BASE}" in \
      *mirrors.aliyun.com*)           dbase="https://mirrors.aliyun.com/docker-ce" ;; \
      *mirrors.cloud.tencent.com*)    dbase="https://mirrors.cloud.tencent.com/docker-ce" ;; \
      *mirrors.huaweicloud.com*)      dbase="https://mirrors.huaweicloud.com/docker-ce" ;; \
      *mirrors.tuna.tsinghua.edu.cn*) dbase="https://mirrors.tuna.tsinghua.edu.cn/docker-ce" ;; \
    esac; \
    urls="https://download.docker.com/linux/static/stable/x86_64"; \
    if [ -n "$dbase" ]; then urls="${dbase}/linux/static/stable/x86_64 ${urls}"; fi; \
    ok=0; \
    for u in $urls; do \
      if curl -fsSL --connect-timeout 10 -m 300 "$u/docker-29.10.2.tgz" -o /tmp/docker.tgz \
         && echo '6813af07af22b513006ef8c5a06ce9de8e19342274fdd300999ebd11ef5501d9  /tmp/docker.tgz' | sha256sum -c - >/dev/null 2>&1; then \
        ok=1; break; \
      fi; \
    done; \
    [ "$ok" = 1 ]; \
    echo '6813af07af22b513006ef8c5a06ce9de8e19342274fdd300999ebd11ef5501d9  /tmp/docker.tgz' | sha256sum -c - \
    && tar xzf /tmp/docker.tgz -C /tmp \
    && install -m 0755 /tmp/docker/docker /usr/bin/docker \
    && rm -rf /tmp/docker /tmp/docker.tgz \
    && docker --version | grep -q 'version 29\.10\.2'

COPY entrypoint.sh /entrypoint.sh
COPY healthcheck.sh /healthcheck.sh
RUN chmod 0755 /entrypoint.sh /healthcheck.sh

# pure-ftpd 1.0.54 由同名构建阶段从固定源码生成；--without-capabilities 避免
# 容器内 cap_set_proc 失败导致 extauth 启动崩溃。webftp 通过 localhost:21 访问
# 该服务，pure-authd 对接 NextPanel vhost 认证；最终镜像不包含编译工具链。
COPY --from=pureftpd-build /out/ /vhs/pure-ftpd/sbin/
RUN chmod 755 /vhs/pure-ftpd/sbin/pure-ftpd /vhs/pure-ftpd/sbin/pure-authd

# kangle 程序文件由 compose bind 挂载到 /vhs/kangle，不在镜像内打包
EXPOSE 21 80 3311 3312 3313

# 停止信号与健康检查：compose 会覆盖 test 为同一脚本，镜像层保留一份兜底，
# 直接 docker run 时也能正确区分「进程活着」与「端口/配置就绪」。
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=20s --timeout=5s --start-period=90s --retries=5 \
    CMD ["/healthcheck.sh"]

ENTRYPOINT ["/entrypoint.sh"]
