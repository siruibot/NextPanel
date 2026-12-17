# NextPanel Heavy · 下一代智能面板

基于 NextPanel（下一代智能面板）的网站管理面板部署方案。项目将下一代智能引擎核心（原 Kangle Web 服务器）、NextPanel 管理后台、MySQL 数据库以及多个 PHP-FPM 版本封装为下一代智能虚拟化容器（Docker Compose）编排，并提供统一的宿主控制面、下一代智能CDN 主从同步、下一代智能DNS 双栈管理与轻量化的 NextPanel Signature 后台界面。PHP、MySQL、phpMyAdmin 作为通用基础设施，不做品牌化。

当前面板版本以 `data/kangle/nodewww/webftp/framework/runtime.php` 中的 `NEXPANEL_VERSION` 为准（当前 `3.3.0`）。界面内置英文、简体中文、繁體中文、日本語、한국어、Español、Français、Deutsch、Português、Русский 十种语言包；默认英文，浏览器语言为中文（简/繁）时自动匹配中文，其他语言可通过顶栏语言菜单或 `?lang=` 手动切换（`zh` / `zh-TW` / `ja` / `ko` / `es` / `fr` / `de` / `pt` / `ru` / `en`）。

## 主要特性

- 下一代智能虚拟化容器部署：下一代智能引擎核心、NextPanel、MySQL、phpMyAdmin 全部通过 Docker Compose 管理。
- 多 PHP 版本：默认内置 PHP 7.4，可通过 `add_php.sh` 快速接入 PHP 8.x 独立容器。
- 自动安装 Docker：在支持的 Linux 发行版上，安装脚本会自动检测并安装 Docker Engine 与 Compose 插件。
- SSL 支持：集成 acme.sh，可在容器内申请与自动续期 Let's Encrypt 证书。
- 数据持久化：所有业务数据通过 bind 挂载保存在 `./data` 目录，容器重建不丢失。
- 自动更新：默认关闭；安装时加 `--auto-update` 或设置 `AUTO_UPDATE=1` 后，每日检查 `origin` 并快进同步，失败自动回滚。
- 官网自动发布：`official-web/` 与代码同仓，配置 `SITE_SYNC_TARGET` 后随自动更新发布到站点，发布前备份、失败回滚、保留 `.well-known`。
- 平台控制面：`np.sh status` 聚合 引擎核心 / 面板 / MySQL / 智能CDN / 智能DNS / 自动更新 / 安全状态，`reconcile` 幂等收敛系统状态。
- 智能CDN 运维：`cdn.sh` + 容器内 `cdn_ctl.php` 提供节点状态、全量/单节点同步、缓存清理与连通性探测；主从同步已做结果聚合与载荷校验。
- 智能DNS 双栈：`dns.sh` 支持 IPv4/IPv6、DoT、多网络管理器适配、`chattr`/守护锁定、一键还原，且**默认不改**系统 DNS。
- 安全与 BBR：`security.sh` 一键网络安全基线、fail2ban、可选已有防火墙；BBR 自动检测内核 / 模块 / 虚拟化，按内存自适应队列与缓冲区，支持一键回滚。
- 轻量界面：全站 NextPanel Signature 视觉层、静态主题缓存、`?v=` 资源版本号、自研轻量 SVG 图表；登录页跳过约 500KB 非必要脚本。

### 近期升级

- **脚本内核**：`.env` 解析统一为 `dotenv_get`（单双引号 / CRLF），自动更新、编排选型、模式探测共用一套；未知参数直接报错，`doctor` 切换目录失败即退出。
- **平台融合**：新增 `np.sh` 与 `crontab/platform_ctl.php`，宿主/面板统一状态口径；`install.sh` 完成后直接输出 `np.sh` 运维入口。
- **智能CDN 深构**：主节点按节点聚合 `sync/del/url` 结果，辅节点对 nodename、站点名、证书文件名做白名单校验，证书/访问文件原子写入；新增 `cdn.sh` 运维命令与更严格的 compose 健康检查。
- **智能DNS 深构**：抽出纯函数 `lib/dns.sh`，覆盖 `systemd-resolved`、NetworkManager、ifcfg、ifupdown、SUSE、cloud-init；支持 `--doctor`、`--test`、`--status --json`、`--family=auto|4|6|both`、`--dot`。
- **引擎核心运行时**：entrypoint 在引擎核心进程退出后主动退出、凭据注入支持任意特殊字符、启动前校验 `config.xml`、MySQL 就绪探测不再暴露口令；新增统一 `healthcheck.sh`。
- **面板内核**：请求 ID 与 PHP fatal 落盘、会话空闲超时、管理端/用户端/DA API 登录失败共用来源 IP 落盘节流（防丢 Cookie 绕过），任意角色授权统一轮换会话 ID（防会话固定）、DA API 全写操作鉴权、DA/API 通信安全码恒定时间比较、控制器幂等会话启动、迁移主机/前缀白名单、用户端 PHP 设置原子写入与站点名路径校验、CSRF/SQLite/执行审计、文件管理路径防护、证书任务退避重试。
- **PHP 安全默认值**：关闭 `expose_php`、开启会话严格模式与 HttpOnly；面板动态页面 `no-store` 禁缓存，避免敏感信息残留。
- **SSO 与会话**：SSO 临时密钥使用 CSPRNG 并在入口轮换会话；跳转仅允许同源或受信主机，拒绝 `//host`、反斜杠与控制字符；管理端/用户端口令比较恒定时间。
- **安全加固与 BBR**：新增 `security.sh` 与 `lib/bbr.sh` / `lib/security.sh`；网络内核基线（syncookies、宽松 rp_filter、重定向/源路由、资源保护）、fail2ban、可选防火墙；BBR 自动检测内核 / 模块 / 虚拟化，按内存自适应队列与缓冲区，写入 `sysctl.d` 并支持回滚。
- **运维安全**：升级 / 卸载备份创建即 `0600`（含 `.env` 与数据库文件）、`backups/` 目录 `700`；`config.xml` / `node.cfg.php` / `vhs.db` 启动后 `0600`，SQLite 启用 `secure_delete` 与 WAL；引擎核心 / MySQL / PHP-FPM 容器设置 `pids_limit` 防 fork 炸弹；MySQL 健康检查口令经 `MYSQL_PWD` 传递；`daemon.json` 与安装模式原子写；自动更新日志 `0600`；DNS 凭据主密钥 `0600` 且并发安全；远程备份 WebDAV 默认校验 TLS 证书，自签证书需显式开启；文件管理写入拒绝符号链接目标，面板临时缓存统一落在 `safe_dir/.ep-cache`（0700）；ACME / 上传 / 面板级证书私钥统一 `0600`；引擎核心会话目录改 `1777`（sticky）；各入口脚本统一日志与 `--help`，未知参数直接报错。
- **运行时硬化**：模块加载增加名称白名单、会话目录自动兜底、错误日志 `0600`；升级检查与 MySQL 初始化改走 `MYSQL_PWD`，初始化 SQL 对单引号口令做转义；备份 / 恢复的数据库口令改由环境变量传递，请求结束即清理并还原进程工作目录，命令日志自动打码；额外 PHP-FPM 工作进程每 500 请求回收，连续崩溃自动重启，重载/停止平滑收尾。
- **进一步轻量**：移除 phpMyAdmin 的 `doc/`、`js/src/` 与全部 source map，约减少 7MB 静态体积。
- **界面与轻量化**：NextPanel Signature 视觉层、左右分栏登录页、原生 `<dialog>` 弹层；主题单一来源 `style/ep-theme.css`；移除 Highcharts/Bootstrap/旧模板图片等约 2.3MB 静态资源。

### 系统适配能力

- **EOL 老系统自动换源**（`mirror.sh`）：检测到系统已 EOL 时自动切换至可用的归档源（实测 2026-09 各站可达性），避免 `yum` / `apt` 因官方源下线而失败；非 EOL 系统若当前软件源不可达，或全部为 Debian/Ubuntu 官方源且响应明显偏慢，也会自动改用可用的国内镜像；存在第三方源时不做自动改写，源正常时保持官方源，也可用 `--mirror=` 主动选择国内镜像站（阿里 / 腾讯 / 华为 / 清华 / 中科大 / 字节）。
- **DNS 修改与锁定**（`dns.sh`）：默认**不改**系统 DNS；仅在显式指定 `--dns-set` 时修改，且"改必加锁"（`chattr +i` 或守护进程看护），防止被 `dhclient` / `NetworkManager` 还原（防 DNS 污染）。
- **CDN-only 安装模式**（`--mode=cdn`）：只装面板与 CDN 能力（引擎核心反向代理 + 缓存 + NextPanel 后台 + CDN 主从同步），不装 MySQL / php-fpm / phpMyAdmin。面板自身数据层是 sqlite，故不装数据库不影响面板与 CDN 功能，适合纯 CDN 用户。
- **Docker registry 镜像加速**：多站三步探测（`/v2/` → 取该站自身 token → 拉真实 manifest）后择优写入 `daemon.json`，避免只探 `/v2/` 的"假可达"站点。

## 文档

- [架构总览](docs/architecture.md)：分层、请求链路、数据与安全边界
- [系统兼容矩阵](docs/compatibility.md)：国际 + 国产发行版与验证状态
- [迁移与演进方案](docs/migration-plan.md)：CentOS 7 / PHP 8 / 编排去重
- [变更记录](CHANGELOG.md)

## 支持的发行版

支持 **deb / rhel / suse / arch / alpine** 五类包管理家族，覆盖国际主流发行版与国产衍生系统（麒麟、统信、龙蜥、OpenCloudOS、openEuler、TencentOS、阿里云 Linux 等）。完整版本矩阵与验证状态见 [docs/compatibility.md](docs/compatibility.md)。

**deb 系（Debian / Ubuntu 及衍生，如 Linux Mint、Deepin、UOS）**

- ✅ Debian 11 / 12 / 13
- ✅ Ubuntu 20.04 / 22.04 / 24.04 / 26.04 LTS（及衍生 deb 系）
- 🟡 Deepin / UOS：走 Debian 兼容路径
- ⚠️ Debian ≤ 10、Ubuntu ≤ 18.04：已 EOL，仍可用但不推荐

**rhel 系（CentOS / RHEL / AlmaLinux / Rocky / Oracle Linux / Amazon Linux / Fedora）**

- ✅ CentOS Stream 9 / 10
- ✅ RHEL 8 / 9 / 10
- ✅ AlmaLinux 8 / 9 / 10
- ✅ Rocky Linux 8 / 9 / 10
- ✅ Oracle Linux 8 / 9 / 10
- ✅ Amazon Linux 2023
- ✅ Fedora
- ⚠️ CentOS 6 / 7 / 8、CentOS Stream 8、RHEL 7：已 EOL，仍可用但不推荐

**国产 RHEL 衍生（🟡 可用未测，走发行版仓库兜底）**

- 银河麒麟 Kylin V10 / V11、中标麒麟 NeoKylin 7
- OpenCloudOS 8 / 9、Anolis OS 7 / 8、TencentOS Server 2 / 3
- openEuler 20.03 / 22.03 / 24.03、EulerOS、Alibaba Cloud Linux 2 / 3、BClinux、HCE

**其他家族**

- 🟡 openSUSE Leap 15.4+、SLES 15：`zypper` 安装
- 🟡 Arch / Manjaro：`pacman` 安装
- 🟡 Alpine 宿主机（实验性）：`apk` 安装，容器仍为 glibc 镜像

**说明**

- 内核版本 < 4.9 时，安装脚本会**自动隐藏 BBR 选项**；BBR 还会自动检测 `tcp_bbr` 模块、虚拟化与 sysctl 写权限，不满足时明确说明原因。
- 安装前会执行宿主预检（架构 / 容器内环境 / 内核 / 内存 / 磁盘 / 端口），仅告警不阻断。
- 未在清单中的发行版：若已预装 Docker Engine + Compose（含 v1），可直接运行；否则需参考 [Docker 官方文档](https://docs.docker.com/engine/install/) 手动安装后重跑。
- 引擎核心镜像当前仅验证 `x86_64`；Windows / macOS 宿主不支持。

### 支持边界（EOL / 换源 / 装 Docker 三栏对照）

> 对外承诺以此为最终标准，完整矩阵见 [docs/compatibility.md](docs/compatibility.md)。

| 系统 | 换源 | 装 Docker CE | 结论 |
|---|---|---|---|
| CentOS 7 / 8、CentOS Stream 8 | ✅ 自动 | ✅（centos/7、centos/8 实测 200） | **完整支持** |
| Debian 9 / 10、Ubuntu 16.04 / 18.04 LTS | ✅ 自动（走 archive / old-releases） | ✅（实测 200） | **完整支持** |
| Oracle Linux 6 / 7 / 8 | ⬜ 官方源仍 200，无需换 | ✅ | **完整支持** |
| AlmaLinux / Rocky 8 / 9 / 10、Fedora | ⬜ 未 EOL | ✅ | **完整支持** |
| RHEL 8 / 9 / 10 | ⬜ 订阅源 | ✅ | **完整支持** |
| 阿里云 Linux 3（Alibaba Cloud Linux） | ⬜ 未 EOL | ✅（RHEL 8 兼容，走 centos/8 仓库，已修误判） | **完整支持** |
| Anolis OS 8 | ⬜ 未 EOL | ✅（RHEL 8 兼容，走 centos/8 仓库） | **完整支持** |
| RHEL 6 / 7 | ⚠️ 映射 CentOS vault + `gpgcheck=0` | ✅（7 走 centos/7） | **尽力而为，明确告知风险** |
| Amazon Linux 2023 | ⬜ 未 EOL | 🔴 需 releasever 修正（已修） | **支持** |
| **CentOS 6、Debian ≤ 8、Ubuntu < 16.04** | ✅ 自动（archive） | ❌ Docker CE 官方无对应仓库 | **UNSUPPORTED：命中即终止**（除非 `--allow-unsupported` 或本机已有 Docker） |

> 说明：少数系统（CentOS 6 / Debian ≤ 8 / Ubuntu < 16.04）Docker CE 官方已无对应仓库，装上源也装不了 Docker，安装脚本会**明确打印原因后终止**，不会卡在半路让用户猜。确需继续可用 `--allow-unsupported`，风险自负。

## 环境要求

- 一台干净的 Linux 服务器（建议 2 核 4G 内存以上）。
- 可访问互联网（用于拉取 Docker 镜像与安装 acme.sh）。
- root 权限运行安装脚本。

## 快速开始

**新手最简方式（一行命令，全自动）**：无需 git、无需手动克隆。脚本会自动安装缺失依赖、克隆仓库、随机生成密码并装好全部组件。

```bash
curl -fsSL https://cdn.jsdelivr.net/gh/siruibot/NextPanel@main/install.sh | sudo bash -s -- --auto
```

国内 jsDelivr 也不稳时，任选一条（均已实测可下载）：

```bash
curl -fsSL https://ghproxy.net/https://raw.githubusercontent.com/siruibot/NextPanel/main/install.sh | sudo bash -s -- --auto
curl -fsSL https://gh-proxy.com/https://raw.githubusercontent.com/siruibot/NextPanel/main/install.sh | sudo bash -s -- --auto
```

装完终端会直接打印可访问的面板地址与随机密码，并保存一份 `/root/nextpanel-init-credentials.txt`（仅 root 可读）。若浏览器打不开，请在云厂商控制台的**安全组 / 防火墙**放行 `3311`、`3312`（网站另需 `80/443`）。

> 已是 root 可去掉 `sudo`；没有 `curl` 时把 `curl -fsSL` 换成 `wget -qO-`。自动换源的速度阈值可用 `NP_OS_SOURCE_SLOW_SECS`（默认 2.5 秒）调整，摘要显示的公网地址可用 `NP_PUBLIC_IP` 指定。

> 需要自定义密码、额外 PHP、CDN-only 等，用下面的手动方式或 `./install.sh --help`。

1. 克隆仓库到服务器：

```bash
git clone https://github.com/siruibot/NextPanel.git /opt/nextpanel
cd /opt/nextpanel
```

> 国内网络访问 GitHub 常被重置。可在地址前加镜像前缀加速克隆：
>
> ```bash
> git clone https://ghfast.top/https://github.com/siruibot/NextPanel.git /opt/nextpanel
> ```
>
> 安装脚本内置「直连 + 多镜像」重试（`NP_GIT_MIRRORS` 可自定义前缀），自动更新、升级与 acme.sh 下载也会复用同一候选链；成功用过的 GitHub 镜像会记录在状态目录，后续更新优先复用，直连恢复后自动清除，避免每天重复等待直连超时。

2. 运行安装脚本：

```bash
./install.sh
```

安装脚本会依次完成以下操作：

- 检测系统发行版与版本。
- 如未安装 Docker，自动安装 Docker Engine 与 Compose 插件。
- 交互式设置引擎核心 / NextPanel 管理员密码与 MySQL root 密码（留空则随机生成）。
- 可选选择额外 PHP-FPM 版本（PHP 7.4 已内置在主容器）。
- 可选 BBR 自动优化（自动检测能力，按内存适配队列与缓冲区）与服务器安全基线。
- 生成 `.env` 环境变量文件。
- 构建并启动服务：`--mode=full` 含引擎核心 + mysql + phpMyAdmin；`--mode=cdn` 仅含面板与 CDN（无 MySQL / phpMyAdmin）。
- 自动登录 NextPanel 完成首次初始化。
- 集成 acme.sh 并注册证书续期任务。
- 仅当 `.env` 的 `AUTO_UPDATE=1`（或安装时加 `--auto-update`）才安装每日自动更新任务（默认 04:30）；默认不安装。

3. 安装完成后，根据终端输出的密码访问面板：

| 服务 | 地址 | 默认账号 |
|---|---|---|
| 引擎核心管理后台 | `http://<服务器IP>:3311/` | admin / 安装时设置的密码 |
| NextPanel 管理后台 | `http://<服务器IP>:3312/admin/` | admin / 同上 |
| phpMyAdmin | `http://<服务器IP>:3313/` | MySQL root / 安装时设置的密码 |

4. 看一眼整体状态，再按需收敛调度或体检：

```bash
./np.sh status          # 引擎核心 / 面板 / MySQL / 智能CDN / 智能DNS / 自动更新 / 安全状态
./np.sh reconcile       # 幂等重建 cron、校准自动更新、DNS 守护与面板健康
./np.sh autoupdate off  # 一键关闭每日自动更新（status / on 同理）
./security.sh           # 安全体检（只读）；加 --apply 一键加固
./tools/doctor.sh       # 容器 / 数据库 / 日志 / 磁盘 / 备份完整性
```

## 安装脚本参数

```bash
./install.sh --auto                 # 全自动模式，未指定的密码随机生成，不选额外 PHP
./install.sh --nextpanel-pass=XXX   # 指定管理员密码
./install.sh --mysql-pass=YYY       # 指定 MySQL root 密码
./install.sh --php-versions=8.2,8.5 # 非交互安装额外 PHP 版本（PHP 7.4 已内置）
./install.sh --enable-bbr           # 非交互启用 BBR 自动优化（检测内核/模块/虚拟化）
./install.sh --security             # 同时应用服务器安全基线（sysctl + fail2ban）
./install.sh --security-firewall    # 安全基线并用已有 ufw/firewalld 放行面板端口
./install.sh --security --no-fail2ban  # 安全基线但跳过 fail2ban
./install.sh --force-recreate       # 先停止并移除旧容器，再重新创建

# ── 系统适配 / 安全能力 ──
./install.sh --mode=cdn             # CDN-only：只装面板 + CDN，不装网站环境（MySQL / php-fpm / phpMyAdmin）
./install.sh --mirror=alibaba       # 镜像站：auto|keep|official|alibaba|tencent|huawei|tuna|ustc|volces
./install.sh --dns-set=alidns       # 修改并锁定 DNS：alidns|dnspod|cloudflare|google|114|mixed|custom
./install.sh --dns-set=custom --dns-servers=1.1.1.1,9.9.9.9
./install.sh --no-registry-mirror   # 不配置 Docker registry 镜像加速
./install.sh --auto-update          # 开启每日自动更新（默认关闭）
./install.sh --no-auto-update       # 关闭每日自动更新（默认行为，兼容旧参数）
./install.sh --auto-update-time=05:30  # 自定义自动更新时间（默认 04:30）
./install.sh --backup-keep=5        # 升级前备份保留份数（0=不自动清理）
./install.sh --site-sync-target=/var/www/site  # 官网发布到指定站点目录
./install.sh --allow-unsupported    # 在 UNSUPPORTED 系统上强制继续（风险自负）
```

> **DNS 默认不修改**：`--dns-set` 需显式指定才生效，不传则保持系统 DNS 不变（防 DNS 污染是可选增强，而非强制行为）。一旦指定，会自动加锁防止被还原。
>
> **密码字符限制**：`--nextpanel-pass` / `--mysql-pass` 可含字母数字与常见符号，但不能包含双引号、`$`、反斜杠、反引号或换行（会破坏 `.env` 解析，脚本会提前报错）。
>
> **换源默认自动**：`--mirror` 缺省为 `auto` —— 仅当系统已 EOL、当前软件源不可达、或全部为官方源且响应明显偏慢时才换源；存在第三方源或源正常时保持不动（国内用户可显式 `--mirror=alibaba` 强制提速）。

## 自动更新（默认关闭，需显式开启）

默认**不**安装自动更新，避免服务器在夜间被静默升级/重建后难以定位问题。显式开启（安装时加 `--auto-update`，或 `.env` 设 `AUTO_UPDATE=1`）后，才会注册每日定时任务（systemd timer；无 systemd 时用 cron），默认每天 **04:30**（±10 分钟随机延迟，关机错过会在开机后补跑）检查 `origin` 当前分支：

> **PHP 官方安全补丁自动同步**：自动更新每次运行（含仓库已最新）默认执行 `tools/php-security-sync.sh --apply`，按 PHP 官方安全基线（2026-12-17：`8.2.37/8.3.38/8.4.29/8.5.14/8.6.1`）检查 `phpfpm-phpXX` 容器，过旧时自动 `build --pull` 并重建；`PHP_SECURITY_SYNC=0` 可关闭。主容器内置 PHP 7.4 已 EOL，脚本会持续告警提示迁移受支持 PHP 8.x；`php-fpm/Dockerfile` 构建期亦默认拒绝低于安全基线的运行时。

- 只做 fast-forward。本地与远端分叉、工作区有未提交改动、远端不可达时一律跳过，不会破坏现有代码。
  运行期由容器改写的 `data/kangle/etc/config.xml`（管理员口令）与 `geo-ipdata.txt` 不计入「未提交改动」，
  升级时由 `upgrade.sh` 自动 stash 并在完成后恢复，避免自动更新在每次安装后被永久跳过。
- 升级动作完全复用 `upgrade.sh`：停容器 → 离线一致性备份 → 重建 → 健康检查 → 失败自动回滚。
- 同一提交自动升级失败后不会反复重试，直到远端出现新提交。
- `git fetch` 默认 180 秒超时（`GIT_FETCH_TIMEOUT` 可调），网络黑洞或 DNS 挂起时不会长时间占住定时任务。
- 升级前备份默认只保留最近 **5** 份（`BACKUP_KEEP`，0=不清理），自动删除更旧的备份与校验文件，避免每日更新累积占满磁盘。
- 日志：`/var/log/nextpanel-auto-update.log`；状态：`/var/lib/nextpanel/auto-update.status`。

配置写在 `.env`（不入库）：

```bash
AUTO_UPDATE=1            # 1 开启 / 0 关闭
AUTO_UPDATE_TIME=04:30   # 每日检查时间，修改后执行一次 make auto-update-schedule
PHP_SECURITY_SYNC=1      # 自动更新时同步 PHP-FPM 官方安全补丁（默认 1）
BACKUP_KEEP=5            # 升级前备份保留份数（0=不自动清理）
GIT_FETCH_TIMEOUT=180    # git fetch 超时秒数
```

常用命令：

```bash
./np-auto-update.sh --check             # 只检查是否有更新
./np-auto-update.sh                     # 立即检查并升级
./np-auto-update.sh --status            # 查看调度与最近一次结果
./np-auto-update.sh --install-schedule  # 安装 / 更新时间
./np-auto-update.sh --remove-schedule   # 关闭自动更新
make auto-update-status              # 同上（Makefile 封装）
```

> 自动更新只对 **git 克隆部署** 生效；以压缩包方式部署时没有 `origin`，该任务会明确跳过。生产环境若不希望自动变更版本，设置 `AUTO_UPDATE=0` 即可。

## 官网自动发布（site-sync.sh）

仓库内的 `official-web/` 是项目官网的唯一样板。配置目标网站目录后，`np-auto-update.sh` 每次成功同步代码都会自动把官网发布过去，也可以在安装时完成首次发布。代码已是最新时也会补跑一次发布，用于自愈上一次发布失败。

配置写在 `.env`：

```bash
SITE_SYNC_ENABLED=1
SITE_SYNC_SOURCE=official-web              # 相对项目根，或可读的绝对路径（必须在项目内）
SITE_SYNC_TARGET=/home/ftp/t/example/wwwroot  # 必须是已存在的绝对路径
SITE_SYNC_KEEP=3                           # 保留最近几份发布前备份，0 表示不清理
```

安装时直接指定目标：

```bash
./install.sh --site-sync-target=/home/ftp/t/example/wwwroot
./install.sh --site-sync-target=/var/www/site --site-sync-keep=5
./install.sh --no-site-sync                # 不启用官网发布
```

发布行为：

- 使用 `rsync -a --delete --delay-updates` 收敛目标目录：仓库里删除的文件会同步删除；没有 rsync 时退回 `cp` 全量覆盖。
- 默认排除 `.git/`、`.DS_Store`，并**保留目标的 `.well-known/`**，不影响 ACME HTTP 校验。
- 每次发布前先 `tar.gz` 备份到 `/var/lib/nextpanel/site-sync-backups/`（`0600`），备份创建后校验；发布后校验 `index.html`，失败自动回滚。回滚先解压到临时目录，成功后才替换目标，避免备份损坏时清空站点。
- 目标目录必须是已存在的绝对路径；拒绝 `/`、`/etc`、`/usr`、`/var/lib` 等系统目录及其子目录，拒绝项目根、项目父目录与项目内路径；目标非空且没有 `index.html` 时需 `--force`，防止误删其他站点。
- 单实例 `flock` 锁，可与自动更新、手动发布并行调用而不互相冲突。
- 目标已与仓库一致时直接返回，不重复备份或写入；差异比较失败会明确报错，不会误报“已是最新”。

常用命令：

```bash
./site-sync.sh                 # 按 .env 发布
./site-sync.sh --check         # 只查看差异，不修改
./site-sync.sh --status        # 最近一次发布结果
./np.sh site-sync --check      # 控制面入口
make site-sync                 # Makefile 封装
```

> 官网内容与代码同仓同版本：更新仓库里的 `official-web/` 后，下一次自动更新即可发布到站点；无需登录服务器手工上传。

## CDN-only 模式（纯 CDN 部署）

部分用户只用 CDN 做反向代理 / 缓存，不需要 PHP、MySQL 等网站环境。`--mode=cdn` 即可只装面板与 CDN 能力。

**保留（面板与 CDN 能力全部在线）**

- 引擎核心主服务（80 / 443 反代 + 缓存 —— 智能CDN 的本体就是这台反向代理）
- NextPanel 后台（3312）、引擎核心管理（3311）、hostcdn 管理界面、CDN 主从同步、CDN 节点管理
- 面板运行所需的 php74-cgi（**这是面板自身的运行时，不是站点 PHP**，移除会导致面板 500）
- pure-ftpd + webftp、acme.sh 证书、memcached、crond

**不安装（网站环境）**

- MySQL 容器、额外 phpX.X-fpm 容器、phpMyAdmin（3313）

**可行性依据**：NextPanel 自身数据层是 sqlite（`webftp/config.php` 的 `node_db='sqlite'`），FTP 认证同样查 sqlite；`framework/lib/mysqlDbProduct.lib.php` 的 `connect()` 有 `try/catch`，无库时降级而非致命。故移除 MySQL 不影响面板与 CDN 功能。

```bash
./install.sh --mode=cdn          # 安装时选择
# 之后所有与管理相关的命令自动按模式选择编排文件（upgrade / uninstall / add_php 均已感知）
```

> 模式以项目根 `.install_mode` 文件为准（同时写入 `.env` 的 `KANGLE_MODE`）。`upgrade.sh` / `uninstall.sh` / `add_php.sh` 均读取该标记：CDN 模式下 `add_php.sh` 会拒绝接入额外 PHP（该操作属于网站环境，放行后会"配置了却不生效"）。

### 界面与主题

- 管理端与用户端共用一套「NextPanel Signature 2026」视觉层：暖纸底、深空墨蓝侧栏、香槟金细节与衬线标题，避免默认 SaaS 的机械感；深色模式为墨夜深蓝而非纯黑。
- 登录页为左右分栏：左侧品牌叙事与手绘弧线，右侧表单；移动端自动收成单列。
- `ep-theme.css` 收敛为唯一来源 `style/ep-theme.css`，管理端/用户端共用；改为静态 `<link>` + mtime 版本号，浏览器可缓存，不再把约 50KB CSS 内联到每个响应。
- 头部 JS/CSS 统一追加 `?v=` 资源版本号，配合 1 年静态缓存，升级后不会继续命中旧文件。
- 登录页仅加载主题 CSS，跳过 jQuery/弹层/Lucide 等约 500KB 脚本，首屏更轻。
- 流量/性能图改用自研 `ep-chart.js`（约 7KB，SVG + 悬停提示），移除 Highcharts 及其 modules/adapters/themes；同时清理未引用的 Bootstrap、旧版模板图片/CSS、第三方弹层皮肤，静态资源合计减少约 2.3MB。
- 弹层改用原生 `<dialog>`（`style/dialog.js`），替换 artDialog 4.1.7，去掉对 jQuery 与 IE 时代补丁的依赖。
- Lucide 图标脚本改为 `defer`，不阻塞首屏；全部图标仍在 DOMContentLoaded 后渲染。

### 平台控制面（`np.sh`）

```bash
./np.sh status              # 引擎核心 / 面板 / MySQL / 智能CDN / 智能DNS / 自动更新 一屏汇总
./np.sh status --json       # 监控用 JSON；关键项失败时退出码 1
./np.sh reconcile           # 幂等重建系统 cron、校准自动更新、检查 DNS 守护与面板健康
./np.sh reconcile --cdn     # 追加一次 CDN 全量同步
./np.sh doctor              # 转调 tools/doctor.sh
```

`status` 的容器侧数据来自 `crontab/platform_ctl.php`（站点/智能CDN/证书/计划任务/智能DNS记录计数），宿主侧补齐容器健康、端口、磁盘、DNS 守护与安全状态，避免多脚本口径不一致。

### 服务器安全与 BBR（`security.sh`）

```bash
./security.sh                    # 只读体检：基线 / BBR / fail2ban / 防火墙 / SSH 风险
./security.sh --check --json     # 监控用 JSON（不改系统）
./security.sh --apply            # 一键：网络安全基线 + BBR 自动优化 + fail2ban
./security.sh --apply --firewall # 追加：用已有 ufw / firewalld 放行面板端口
./security.sh --bbr              # 只做 BBR 自动检测 / 自适应 / 优化
./security.sh --bbr --revert     # 回滚 BBR（恢复首次优化前参数）
```

**安全基线（`--apply`）**

- 写入 `/etc/sysctl.d/99-nextpanel-security.conf`：SYN cookies、`rp_filter=2`（宽松，兼容多线 / CDN 非对称路由）、禁用重定向与源路由、记录 martian、`fs.protected_*`、`kernel.dmesg_restrict` / `kptr_restrict`。
- fail2ban：sshd 5 次失败封禁 1 小时；包管理器安装失败时软降级，不影响面板。
- 防火墙：只有显式 `--firewall` 才使用系统**已有**的 ufw / firewalld，自动识别 SSH 实际端口并放行 `80/443/3311/3312`（full 模式加 `3313`），不会擅自安装防火墙。
- SSH：只审计 `PasswordAuthentication` / `PermitRootLogin` 并提示，**不自动修改**，避免把用户锁在门外。
- 状态：`/var/lib/nextpanel/security.status`；`np.sh status` 会汇总安全一行。

**BBR 自动检测 / 自适应 / 自动优化**

| 检测项 | 行为 |
|---|---|
| 内核 < 4.9 | 跳过，明确提示原因 |
| OpenVZ / 容器内只读 sysctl | 跳过，不硬写 |
| `tcp_bbr` 模块不可用 | 跳过并提示（不加载未知模块） |
| 可用队列 | 优先 `fq`，不支持时自动退 `fq_codel` |
| 内存 < 1G / < 4G / ≥ 4G | 缓冲上限自动取 16MB / 32MB / 64MB |
| 配置持久化 | `/etc/sysctl.d/99-nextpanel-bbr.conf` + `/etc/modules-load.d/nextpanel-bbr.conf` |

修改前会把原拥塞控制、队列与缓冲区写入 `/var/lib/nextpanel/bbr.prev`（0600），`--bbr --revert` 可恢复。

### 容器健康与会话

- 健康检查统一走 `kangle/healthcheck.sh`：引擎核心进程（kangle）、3311、80、`config.xml` 良构、会话目录可写；任一失败容器标记 unhealthy。
- entrypoint 在引擎核心进程退出后会主动让容器退出，交给 `restart: unless-stopped` 干净重启，不再用 `tail -f` 假活。
- 未捕获异常与 fatal 写入 `/vhs/kangle/var/log/php-error.log`，响应带 `X-Request-Id`，可在日志中按该 ID 串联请求。
- 会话默认空闲 7200s 过期（`.env` 的 `EP_SESSION_IDLE` 可改），超时清空角色并轮换 Session ID。
- 部署后可用 `./tools/doctor.sh` 体检容器、`vhs.db integrity_check`、错误日志与备份完整性。

### 智能CDN 运维（`cdn.sh`）

```bash
./cdn.sh status [--json]        # 主/辅节点状态、最近同步时间、失败计数
./cdn.sh nodes                  # 列出辅节点
./cdn.sh sync                   # 全量同步到所有辅节点
./cdn.sh sync node-a            # 只同步指定节点
./cdn.sh purge https://a.com/x.js   # 各节点清理缓存
./cdn.sh health                 # 节点连通性探测
```

- 同步协议保持 `sync` / `del` / `url` 三段 JSON 不变，副节点升级后仍兼容旧主节点。
- 主节点按节点聚合结果：单节点失败只标记该节点 `syncstatus=2`，不再整批静默返回成功。
- 副节点对 nodename、站点名、证书文件名做白名单校验；文件写入改为同目录临时文件 + `rename` 原子替换（0600），base64 严格解码，单条非法载荷不影响其它站点。
- `docker-compose.cdn.yml` 增加日志轮转、`nofile` ulimit、30s 优雅停止，并同时探测 3311 与 80。

## 系统源 / DNS / 镜像加速

三件能力都由独立脚本实现，安装脚本在装 Docker **之前**自动调用，也可单独运行。

### 1. EOL 老系统换源（`mirror.sh`）

```bash
./mirror.sh --check                          # 仅检测并报告，不改任何文件
./mirror.sh --mirror=alibaba                 # 强制切到指定镜像站
./mirror.sh --mirror=official                # 强制回官方归档
./mirror.sh --restore                        # 还原到修改前的源
```

- 自动模式（`install.sh` 默认）：仅当检测到系统已 EOL 才换源，非 EOL 系统保持官方源。
- 各镜像站归档目录覆盖不同（清华无 debian-archive / epel-archive，字节无 epel-archive / docker-ce 等），脚本采用"候选链 + 实时探测 + 自动回退"，不假设某站一定有某个目录。

### 2. DNS 修改与锁定（`dns.sh`）

```bash
./dns.sh --list                               # 列出预设（IPv4 / IPv6）
./dns.sh --status [--json]                    # 当前服务器、search、锁定、DoT、Docker DNS
./dns.sh --set=alidns --family=auto           # 国内推荐；有公网 IPv6 时自动追加 AAAA
./dns.sh --set=custom --servers=1.1.1.1,9.9.9.9 --dot=opportunistic
./dns.sh --test[=example.com]                 # 逐服务器真实解析探测
./dns.sh --doctor                             # 只读体检：管理器 / chattr / 守护 / 容器 DNS
./dns.sh --unlock                             # 解除锁定（恢复系统原 DNS 管理）
./dns.sh --restore                            # 还原到修改前的 DNS 配置
```

- **默认不改 DNS**：不传 `--set` 时系统 DNS 完全不变。
- **多管理器适配**：同时覆盖 `systemd-resolved`、NetworkManager（`nmcli` IPv4/IPv6）、`ifcfg`、`ifupdown`、SUSE `NETCONFIG_DNS_STATIC_SERVERS`、cloud-init；netplan 只探测不硬改。
- **IPv6 感知**：`--family=auto` 仅在宿主具备全局 IPv6 地址与默认路由时加入 IPv6 DNS；`4` / `6` / `both` 可强制。
- **DoT**：`--dot=no|opportunistic|yes`；resolved ≥ 239 时写入 `DNSOverTLS`，并关闭 `127.0.0.53` stub，确保 `/etc/resolv.conf` 是真实配置。
- **改必加锁**：`chattr +i` 优先；不支持时降级为守护脚本（完整比对 nameserver 集合 + `rotate`，支持 `alert` / `enforce`），由 systemd timer 或 cron 看护。
- **容器联动**：同步写入 `/etc/docker/daemon.json` 的 `dns`，避免容器继续使用宿主旧 DNS。

### 3. Docker registry 镜像加速

由 `mirror.sh` 顺带完成（写入 `/etc/docker/daemon.json` 的 `registry-mirrors`）。采用三步探测筛选可用加速站：取该站自身的认证入口 → 换它自己的 token → 拉真实 manifest（要求 200 且响应体非空），避免只探 `/v2/` 的"假可达"站点（如 `dockerhub.azk8s.cn` 的 `/v2/` 返回 200 但拉不了镜像）。通过验证的加速站会全部写入列表，单个站点临时故障时 Docker 可回退下一个。可用 `--no-registry-mirror` 关闭。

### 4. 安装 / 构建网络加速

- **Docker CE 软件源**：`mirror.sh` 会探测阿里 / 腾讯 / 华为 / 清华的 `docker-ce` 镜像并写入 `DOCKER_CE_BASE`，`lib/os.sh` 安装 Docker 时优先使用；镜像不可用会自动回退 `download.docker.com`。
- **主镜像构建**：`kangle/Dockerfile` 的 Docker CLI 静态包按 `MIRROR_BASE` 优先从国内镜像下载，失败回退官方源，最终仍以固定 sha256 校验。
- **额外 PHP 构建**：`add_php.sh` 按 `.env` 的 `MIRROR_BASE` 推导 Debian 软件源镜像并注入 `php-fpm/Dockerfile` 的 `APT_MIRROR`，加速扩展编译时的 `apt-get`。
- 以上均保持"国内镜像优先、官方源兜底"，不影响海外服务器或自定义镜像站。

### 额外 PHP 站点隔离（默认开启，可关闭）

内置 PHP 7.4 由 kangle 以 `cmd:` 模式拉起，per-site ini（`/vhs/kangle/phpini/php-<vhost>.ini`）按站点生效；`add_php.sh` 接入的 PHP 8.x 是独立 fpm 容器、走远程 `<server>` 模式，没有等价的 per-site ini 通道。为此镜像内置请求级隔离：每个请求按 `DOCUMENT_ROOT` 推导站点根（`/home/ftp/<首字母>/<站点名>`，与 php74 的 `doc_root` 完全一致），把 `open_basedir` 收紧为「站点根:/tmp」，默认开启。

其余两个开关默认关闭，按需开启：

| 变量 | 默认 | 作用 | 开启/关闭代价 |
|---|---|---|---|
| `NP_PHP_BASEDIR_ISOLATE` | `1`（开启） | 额外 PHP 容器每请求收紧 `open_basedir` | 站点 include 站点根之外的共享文件会失败；此时设 `0` 关闭 |
| `NP_PHP_DISABLE_EXEC` | `0`（关闭） | 禁用 `exec/shell_exec/system/passthru/proc_open/popen/pcntl_exec`；**同时作用于额外 PHP 容器与内置 php74 站点**（写入其 per-site ini） | 依赖外部命令的应用（Composer、图片处理等）会失败 |
| `NP_PHP_URL_FOPEN` | `1`（开启） | `0` 时关闭 `allow_url_fopen`，收敛 SSRF 面 | 依赖 `file_get_contents('http://…')` / `include` 远程地址的应用会失败 |

```bash
# .env（按需）
NP_PHP_BASEDIR_ISOLATE=0   # 站点需要读站点根之外的共享文件时才关
NP_PHP_DISABLE_EXEC=1      # 需要更强隔离时开
# NP_PHP_URL_FOPEN=0       # 需要收敛外连时才关
```

```bash
# 首次启用（或镜像升级后）需重建 fpm 镜像：隔离脚本在镜像内
docker compose build php83          # 换成你实际接入的版本，如 php81 / php82
docker compose up -d                # 环境变量变更后重建容器
```

验证（在测试站点放一个 php 文件访问其它站点）：

```php
<?php var_dump(@file_get_contents('/home/ftp/t/其他站点/wwwroot/index.php')); // 期望 false
```

> **升级提示**：升级后额外 PHP 站点默认启用隔离（与 php74 一致）。若升级前曾有站点依赖跨站点读取，请先在测试站验证，必要时在 `.env` 设 `NP_PHP_BASEDIR_ISOLATE=0` 并重建容器。

## 解锁与还原命令速查

| 场景 | 命令 |
|---|---|
| 查看 DNS 锁定状态 | `./dns.sh --status` |
| DNS 只读体检 | `./dns.sh --doctor` |
| 解除 DNS 锁定 | `./dns.sh --unlock` |
| DNS 还原到修改前 | `./dns.sh --restore` |
| CDN 节点状态 | `./cdn.sh status` |
| CDN 全量同步 / 清理缓存 | `./cdn.sh sync` / `./cdn.sh purge <url>` |
| 平台聚合状态 / 机器可读 | `./np.sh status` / `./np.sh status --json` |
| 幂等收敛 cron / 自动更新 / 健康 | `./np.sh reconcile [--cdn]` |
| 一键开关每日自动更新 | `./np.sh autoupdate on\|off\|status` |
| 部署体检（容器/DB/日志） | `./tools/doctor.sh` |
| 系统源还原到修改前 | `./mirror.sh --restore` |
| 删除 registry 加速 | `./mirror.sh --restore`（会一并移除 `registry-mirrors`）或手改 `/etc/docker/daemon.json` |

> 注意：`uninstall.sh` **不会**还原 DNS 与系统源（这是宿主机级配置，且卸载时已失活容器），如曾修改 DNS 请按需手动 `--unlock` / `--restore`。

## 目录结构

```
.
├── install.sh              # 一键安装入口（流程编排：检测 → 换源/DNS → Docker → 编排 → 初始化）
├── upgrade.sh              # 数据安全升级（备份 → 升级 → 健康检查 → 失败回滚）
├── np-auto-update.sh          # 每日自动同步 origin（定时器安装 / 状态 / 失败抑制）
├── site-sync.sh            # 官网静态页发布（备份 / 回滚 / 保留 .well-known）
├── uninstall.sh            # 卸载脚本
├── add_php.sh              # 动态接入额外 PHP 版本容器
├── mirror.sh               # EOL 换源 + Docker registry 镜像加速
├── dns.sh                  # DNS 修改与锁定 / 解锁
├── cdn.sh                  # CDN 节点状态 / 同步 / 缓存清理（容器内 cdn_ctl.php 的宿主包装）
├── security.sh             # 安全体检 / 一键加固 / BBR 自动优化与回滚
├── np.sh                   # 平台统一控制面：status / reconcile / doctor / security / version
├── lib/                    # 可复用能力层（被各入口脚本 source，不直接执行）
│   ├── common.sh           # 日志 / daemon.json 安全合并 / 原子写 / 状态目录 / 模式识别
│   ├── os.sh               # 发行版识别 / 版本门禁 / Docker 安装 / 预检
│   ├── bbr.sh              # BBR 能力检测 / 队列与缓冲自适应 / 持久化 / 回滚
│   ├── security.sh         # 安全基线 / fail2ban / 防火墙 / SSH 风险审计
│   ├── compose.sh          # Compose 探测 / 编排选型 / 端口与健康等待
│   ├── panel.sh            # 随机口令 / vendor 自检 / 首次登录 / 凭据落盘
│   ├── mysql.sh            # root 口令幂等重置（带数据重装）
│   ├── acme.sh             # acme.sh 校验安装 / 续期任务
│   └── dns.sh              # DNS 预设 / 校验 / resolv 与守护脚本渲染（纯函数）
├── docker-compose.yml      # 主编排文件（full：含 MySQL / phpMyAdmin）
├── docker-compose.cdn.yml  # CDN-only 主编排文件（不含 mysql / 3313）
├── docker-compose.socket-proxy.yml  # 可选：Docker Socket API 白名单代理
├── docker-compose.override.yml   # add_php.sh 生成的 PHP 扩展编排（本地生成，不入库）
├── kangle/                 # 主容器（引擎核心 + NextPanel + 内置 PHP 7.4）
│   ├── entrypoint.sh       # 初始化、凭据注入、MySQL 等待、进程看护
│   ├── healthcheck.sh      # 统一健康判定（进程 / 3311 / 80 / 配置 / 目录）
│   └── Dockerfile          # 固定版本 + 校验和 + HEALTHCHECK
├── php-fpm/                # 额外 PHP-FPM 容器 Dockerfile
├── mysql/                  # MySQL 容器与初始化脚本
├── official-web/           # 项目官网静态页
├── tools/
│   ├── doctor.sh           # 部署体检（容器 / 数据库 / 日志 / 磁盘 / 备份）
│   ├── php8-audit.sh       # PHP 8 兼容性静态审计（--strict 阻断高危项）
│   ├── sql-audit.sh        # SQL 拼接审计（--strict）
│   └── exec-audit.sh       # exec/system 命令审计（--strict）
├── tests/
│   ├── smoke.sh            # 冒烟测试：--static 静态 / --up 真实起容器
│   ├── dns-test.sh         # DNS 预设 / 校验 / 渲染 / 守护夹具
│   ├── kangle-test.sh      # 容器入口、凭据注入、compose 接线回归
│   ├── platform-test.sh    # np.sh / platform_ctl.php 状态与 JSON 回归
│   ├── os-detect.sh        # 发行版识别与包管理器矩阵
│   ├── security-test.sh    # 安全基线 / BBR 自适应 / 只读性回归
│   └── ui-test.sh          # 主题单一来源 / 资源版本号 / 登录页轻量化
├── docs/
│   ├── architecture.md     # 分层架构、请求链路、数据与安全边界
│   ├── compatibility.md    # 国际 / 国产发行版兼容矩阵
│   └── migration-plan.md   # CentOS 7 / PHP 8 / 编排去重演进方案
├── data/                   # 持久化数据（bind 挂载）
│   ├── kangle/             # 引擎核心 / NextPanel 配置与站点数据
│   │   └── nodewww/webftp/ # 面板代码：admin / vhost / crontab / style / framework
│   ├── mysql/              # MySQL 数据文件
│   ├── acme/               # acme.sh 数据
│   └── homeftp/            # 站点家目录（/home/ftp）
├── Makefile                # 运维入口：make install/upgrade/backup/lint/test/smoke
├── CHANGELOG.md            # 版本变更记录（tag 发布时校验版本一致）
├── .github/workflows/      # CI / integration / release
└── .editorconfig           # 统一缩进与行尾
```

## 运维快捷入口（Makefile）

```bash
make help                 # 查看全部目标
make install              # 等同 ./install.sh
make upgrade ARGS="--yes" # 等同 ./upgrade.sh --yes
make add-php PHP=8.2      # 等同 ./add_php.sh 8.2
make backup               # 离线一致性备份（短暂停机，含 tar 校验 + sha256）
make lint                 # bash -n + shellcheck + php -l + PHP8/SQL/exec 审计 + compose config
make test                 # lint + php/os/dns/kangle/platform/ui/security 回归 + 静态冒烟
make os-test              # 发行版识别与包管理器矩阵
make dns-test             # DNS 预设 / 校验 / 渲染 / 守护
make kangle-test          # 容器入口、凭据注入、compose 接线
make platform-test        # np.sh 状态 / JSON / 无 Docker 降级
make ui-test              # 主题单一来源、资源版本号、登录页轻量化
make security-test        # 安全基线 / BBR 自适应 / 只读性
make security             # 安全体检（只读）
make security-apply       # 一键安全加固
make bbr                  # BBR 自动检测与优化
make bbr-revert           # 回滚 BBR
make smoke                # 静态冒烟（无 Docker 也可跑）
make smoke-up             # 真实起容器冒烟（构建 + 健康 + HTTP + SQLite）
make doctor               # 只读部署体检（容器 / 端口 / 磁盘 / 备份完整性）
make status               # 平台聚合状态（引擎核心/面板/MySQL/智能CDN/智能DNS/自动更新）
make reconcile            # 幂等收敛 cron / 自动更新 / 健康检查
make auto-update          # 立即检查并同步 origin 最新代码
make auto-update-check    # 只检查是否有更新
make auto-update-status   # 查看自动更新调度与最近结果
make site-sync            # 发布官网到 SITE_SYNC_TARGET
make site-sync-check      # 只检查官网与目标目录差异
```

## 质量门禁与发布

- CI 每次 push/PR：`bash -n`、`shellcheck(error)`、`php -l`、`php8-audit --strict`、
  `sql-audit --strict`、`exec-audit --strict`、`compose config`、静态冒烟，以及
  `os-detect / dns-test / kangle-test / platform-test / ui-test / security-test`。
- 本地无 Docker 时可先跑 `make test`；真实容器链路用 `make smoke-up` 或手动触发
  `integration` 工作流。
- `integration` 工作流每周一自动起真实容器做端到端冒烟，也可手动触发。
- 发布：打 `vX.Y.Z` 标签，工作流会校验 `NEXPANEL_VERSION` 与标签一致后创建 Release。

## 可选：Docker Socket 代理

引擎核心直挂 `/var/run/docker.sock` 等价宿主 root。可启用白名单代理收敛调用面：

```bash
docker compose -f docker-compose.yml -f docker-compose.socket-proxy.yml up -d
```

说明：这是纵深防御而非沙箱；基础编排的 socket 直挂不会自动移除，详见
[docs/migration-plan.md](docs/migration-plan.md) 第 4 节。

## 添加 PHP 版本

默认已内置 PHP 7.4。如需添加 PHP 8.4（8.2 将于 2026-12-31 结束安全支持）：

```bash
./add_php.sh 8.4
```

执行后会自动：

- 生成 PHP 8.4-FPM 容器配置。
- 创建 `docker-compose.override.yml` 并注册服务。
- 重启 Docker Compose 使配置生效。

之后可在 NextPanel 后台“服务器设置”中为站点选择 PHP 8.4。

## 升级

从旧版本升级到新版本（数据不丢失）：

```bash
./upgrade.sh
```

脚本会按以下安全阶段依次完成（任何失败路径都会自动恢复，服务不会停在半路）：

- 前置检查（git 仓库状态 / Docker / Compose / `.env` 存在性），拒绝 detached HEAD 与进行中的 merge / rebase。
- **阶段一（不停机）**：本地未提交改动自动 stash；显式 `git fetch` + `git merge --ff-only` 拉取新版本（不依赖上游跟踪配置，兼容旧部署）。拉取失败直接退出，容器从未停止、服务不受影响。若 `upgrade.sh` 自身被更新，会自动切换到新脚本重新执行。
- **阶段二（停机窗口）**：停止容器后离线全量备份业务数据与本地配置到 `backups/upgrade-backup-<时间戳>.tar.gz`（先停机再备份，保证 MySQL 数据文件一致性；**备份失败即自动恢复到升级前状态**）。
- **阶段三（重建与验证）**：按安装模式加载对应编排文件（`docker compose up -d --build`）重建镜像与容器；健康检查（3311 / 3312 / 80 端口，**full 模式追加 MySQL 连通**；cdn 模式跳过 MySQL 检查）。
- **阶段四（收尾）**：恢复 stash、清理 Smarty 编译缓存、输出摘要。
- 任一环节失败自动回滚到升级前提交并重建容器，数据卷自始至终未被改动。

常用参数：

```bash
./upgrade.sh --yes               # 非交互：自动 stash 本地改动并升级
./upgrade.sh --no-backup         # 跳过升级前备份（不推荐）
./upgrade.sh --no-pull           # 跳过 git pull，仅备份 + 重建（本地改码后使用）
./upgrade.sh --skip-health-check # 跳过升级后健康检查（不推荐）
```

### 升级数据安全说明

- 站点文件（`./data/homeftp/`）、MySQL 数据（`./data/mysql/`）、面板配置（`./data/kangle/`）、证书数据（`./data/acme/`）均为 bind 挂载，升级全程不删除、不移动；回滚也不影响数据。
- `.env`、`node.cfg.php`、`docker-compose.override.yml` 均在 `.gitignore` 中，拉取代码不会触碰；`upgrade.sh` 绝不重写 `.env`，管理员与数据库密码保持不变。
- **兼容旧部署**：不依赖 `.env.example` / `docker-compose.override.yml` / 上游跟踪配置是否存在，可从任意历史版本直接升级；旧版 `.env` 缺少新变量时只提示不判失败。若仓库中尚无 `upgrade.sh`（很旧的部署），先手动 `git pull` 一次即可使用。
- **日常升级请勿重跑 `install.sh`**——它会重新生成 `.env` 与随机密码，导致面板和数据库密码全部失效。升级请使用 `upgrade.sh`。
- MySQL 跨大版本升级（如 8.0 → 8.4）涉及数据目录格式变更，需先 `mysqldump` 全量导出、再以新版本镜像初始化导入，不能仅重建容器。
- 手动回滚：`git checkout <旧提交>` 后重跑 `docker compose up -d --build` 即可；升级失败时脚本会自动完成上述动作。

## 卸载

```bash
./uninstall.sh
```

常用选项：

```bash
./uninstall.sh --yes              # 非交互模式（默认保留数据）
./uninstall.sh --delete-data      # 同时删除 ./data 下所有持久化数据
./uninstall.sh --purge-images     # 同时删除 mysql:8 / php:*-fpm 基础镜像
./uninstall.sh --purge-docker     # 同时卸载 Docker Engine（高危，谨慎使用）
```

卸载前默认会备份 `./data/kangle`、`./data/mysql`、`./data/homeftp`、`./data/acme` 到 `./backups/uninstall-backup-<时间戳>.tar.gz`。卸载完成后会提示仍需自行备份的业务数据路径，包括 PHP 网站程序（`./data/homeftp/`）、MySQL 数据（`./data/mysql/`）、引擎核心配置与扩展（`./data/kangle/`）、acme.sh 数据（`./data/acme/`）。

## 常见问题

### 安装后无法访问面板

检查容器状态：

```bash
docker compose ps
```

查看引擎核心日志：

```bash
docker logs nextpanel
```

### 修改模板后未生效

清除 Smarty 编译缓存：

```bash
rm -rf data/kangle/nodewww/webftp/framework/templates_c/*
```

### 忘记管理员密码

直接修改 `.env` 文件中的 `KANGLE_ADMIN_PASSWORD`，然后重新执行：

```bash
./install.sh --force-recreate
```

注意：MySQL 密码若已变更，需要同步修改 `data/kangle/etc/node.cfg.php` 中的 `db_passwd`。

### SSL 证书

推荐直接使用 NextPanel 后台的「SSL 证书」页面：填写域名并选择校验方式（HTTP-01 文件校验或 DNS API），面板会调用容器内 acme.sh 完成签发，并自动部署到虚拟主机、登记到证书台账，无需手动搬运证书文件。

如需命令行手动申请，必须在容器内使用站点真实的 webroot（Kangle 不是 nginx，不存在 `--nginx` 插件模式）：

```bash
docker exec -it nextpanel bash
/root/.acme.sh/acme.sh --issue -d example.com \
  --webroot /vhs/kangle/nodewww/<站点目录>/wwwroot
```

证书续期任务已由 `entrypoint.sh` 写入容器 crontab（每日 03:00），容器重建后会自动重新注册。

## 安全提示

- `.env` 文件包含明文密码，请勿提交到 Git。项目 `.gitignore` 已默认忽略该文件。
- 生产环境建议通过反向代理或防火墙限制 3311/3312/3313 端口的访问来源。
- 定期备份 `./data` 目录。

## 许可证

本项目基于 Kangle 与 NextPanel 进行二次开发，相关二进制与原始代码的许可证归各自版权方所有。新增脚本与配置遵循 MIT 许可证开源。

## 致谢

本项目参考 [funnycups/kangle](https://github.com/funnycups/kangle) 的实现，特此鸣谢。

## 声明

本项目并非 Kangle 官方产品，仅供学习、讨论与互相交流使用；如涉及侵权，请联系后下架。
