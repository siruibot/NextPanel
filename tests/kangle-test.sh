#!/usr/bin/env bash
#
# tests/kangle-test.sh — Kangle 容器脚本回归测试（离线，不需要 Docker）
#
# 覆盖：
#   - entrypoint / healthcheck 语法与关键结构（进程看护、配置校验、信号 trap）
#   - 凭据注入在 & ' < $ \ 等特殊字符下不破坏 XML / PHP 配置
#   - compose 已启用 init + 统一 healthcheck
#   - runtime.php 含请求 ID / 未捕获异常 / 会话空闲超时
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PASS=0
FAIL=0

ok()  { printf '\033[1;32m[PASS]\033[0m %s\n' "$*"; PASS=$((PASS + 1)); }
bad() { printf '\033[1;31m[FAIL]\033[0m %s\n' "$*"; FAIL=$((FAIL + 1)); }

need_file() { [[ -f "$ROOT/$1" ]]; }
has() { grep -q -- "$2" "$ROOT/$1"; }
# 对已提取的函数体做字面量匹配。不能用 printf|grep -Fq：set -o pipefail 下
# grep -q 命中即退出会让 printf 收到 SIGPIPE，偶发把成功断言判成失败。
body_has() {
  case "$1" in
    *"$2"*) return 0 ;;
    *) return 1 ;;
  esac
}

# ── 语法 ─────────────────────────────────────────────────
for f in kangle/entrypoint.sh kangle/healthcheck.sh install.sh \
         lib/panel.sh lib/mysql.sh lib/acme.sh; do
  if bash -n "$ROOT/$f" 2>/dev/null; then ok "$f 语法通过"; else bad "$f 语法错误"; fi
done

# ── install.sh 一键编排结构 ──────────────────────────────
for lib in panel mysql acme; do
  has install.sh "lib/${lib}.sh" && ok "install 已接线 lib/${lib}.sh" || bad "install 未接线 lib/${lib}.sh"
done
has install.sh 'compose_mode_args' && ok "install 复用统一编排选型" || bad "install 未复用 compose_mode_args"
if grep -q '^wait_port()' "$ROOT/install.sh"; then
  bad "install 重复定义 wait_port（应使用 lib/compose.sh）"
else
  ok "install 未重复定义 wait_port"
fi
# 重复安装遇到已初始化的 MySQL：不得静默轮换弱口令，否则新口令与库内不一致
has install.sh '沿用现有弱口令以免锁库' && ok "重复安装不轮换已初始化库口令" || bad "重复安装可能轮换库口令导致锁库"
# 仅支持 phpXX（两位）标识：三位版本号会留下无法被 override 收录的半套 ext 配置
has add_php.sh '暂不支持该版本号' && ok "add_php 拒绝三位版本号" || bad "add_php 会生成半套配置"
# registry 探测需兼容带空格的 JSON 与 access_token 字段
has mirror.sh 'access_token' && ok "registry token 兼容 access_token" || bad "registry 只认紧凑 token 字段"
for pat in 'panel_login_check' 'panel_persist_credentials' 'stream_get_contents(STDIN)'; do
  has lib/panel.sh "$pat" && ok "panel 提供: $pat" || bad "panel 缺: $pat"
done
for pat in 'MYSQL_PWD' 'sql_escape' '--init-file'; do
  has lib/mysql.sh "$pat" && ok "mysql 提供: $pat" || bad "mysql 缺: $pat"
done
for pat in 'ACME_SHA256' 'sha256sum'; do
  has lib/acme.sh "$pat" && ok "acme 提供: $pat" || bad "acme 缺: $pat"
done
# 口令不得经 -p 进入 argv（升级检查 / 容器初始化同样适用）
if grep -q -- '-p"\$pass"' "$ROOT/lib/mysql.sh"; then
  bad "MySQL 口令仍可能进入 argv"
else
  ok "MySQL 口令不经 argv"
fi
if grep -Fq 'docker exec -e MYSQL_PWD=' "$ROOT/upgrade.sh"; then
  bad "upgrade MySQL 口令仍进入 docker argv"
else
  has upgrade.sh 'docker exec -e MYSQL_PWD mysql8' && ok "upgrade MySQL 检查不经 argv" || bad "upgrade MySQL 检查口令传递异常"
fi
has mysql/init/01-init.sh 'MYSQL_PWD' && ok "MySQL 初始化不经 argv" || bad "MySQL 初始化口令仍进 argv"
has mysql/init/01-init.sh 'PASS_SQL' && ok "MySQL 初始化口令做 SQL 转义" || bad "MySQL 初始化口令未转义"
# ── MySQL 认证插件口径：统一走服务器默认值 ────────────────
# 历史故障（只有真起容器的集成步才暴露）：镜像回落 mysql:8.0，而 compose 仍传
# --mysql-native-password=ON。8.0 不认识该选项，mysqld 启动即退出，随后
# depends_on: service_healthy 让面板永远起不来，日志里只剩
# 「container mysql8 is unhealthy」而看不到真实原因。
# 现在不再依赖该开关：mysql_native_password 在 8.4 已弃用且默认关闭、9.x 移除，
# 硬编码 native 只是把版本兼容问题往后拖。面板运行时 PHP 7.4 走 mysqlnd
# （7.2 起支持 caching_sha2 完整握手），直接沿用服务器默认插件即可。
mysql_img="$(sed -n 's/^FROM[[:space:]]\+mysql:\([0-9][0-9.]*\).*/\1/p' "$ROOT/mysql/Dockerfile" | head -1)"
if [[ -z "$mysql_img" ]]; then
  bad "mysql/Dockerfile 未锁定 mysql:<具体版本> 基础镜像"
else
  ok "MySQL 基础镜像锁定 mysql:${mysql_img}"
fi
if grep -En '^[[:space:]]*[^#[:space:]].*--mysql-native-password' "$ROOT/docker-compose.yml" >/dev/null 2>&1; then
  bad "compose 仍传已弃用的 --mysql-native-password=ON（8.4 默认关闭、9.x 移除）"
else
  ok "compose 不再传已弃用的 mysql_native_password 开关"
fi
if grep -En '^[[:space:]]*[^#[:space:]].*mysql-native-password' "$ROOT/lib/mysql.sh" >/dev/null 2>&1; then
  bad "lib/mysql.sh 重置流程仍传 mysql_native_password 开关"
else
  ok "lib/mysql.sh 重置流程沿用服务器默认插件"
fi
native_left=""
for f in mysql/init/01-init.sh lib/mysql.sh \
         data/kangle/nodewww/webftp/framework/lib/mysqlDbProduct.lib.php \
         data/kangle/nodewww/webftp/framework/api/utils.api.php; do
  grep -Fq 'IDENTIFIED WITH mysql_native_password' "$ROOT/$f" && native_left="$native_left $f"
done
if [[ -z "$native_left" ]]; then
  ok "建号/改密 SQL 统一沿用服务器默认认证插件"
else
  bad "以下文件仍硬编码 mysql_native_password：${native_left# }"
fi
# ── 内置 Docker CLI 跟进受维护补丁，并锁定 tarball 供应链哈希 ──
has kangle/Dockerfile 'docker-29.10.2.tgz' \
  && has kangle/Dockerfile '6813af07af22b513006ef8c5a06ce9de8e19342274fdd300999ebd11ef5501d9' \
  && grep -Fq "docker --version | grep -q 'version 29\\.10\\.2'" "$ROOT/kangle/Dockerfile" \
  && ! grep -Fq 'docker-29.7.2.tgz' "$ROOT/kangle/Dockerfile" \
  && ok "Docker CLI 29.10.2 固定版本与 sha256 完整" \
  || bad "Docker CLI 版本或 29.10.2 供应链校验未同步"

# ── acme.sh 版本描述守卫 ─────────────────────────────────
# 面板里对 acme.sh 行为的断言（dns_xinnet / dns_dnsla 插件缺失、--eab-* 选项名、
# dnsapi 脚本数量）都以具体版本为前提。升级 acme.sh 后这些前提会静默失真：
# 本轮即是升到 3.1.8 之后，代码注释仍写 3.1.4、dnsapi 脚本数仍写 192（实际 214）。
# 这里以两处版本固定点为准，要求面板 PHP 中出现的 acme.sh 版本号必须与之一致，
# 让「升版本但忘改前提」在离线门禁就失败，而不是等 DNS-01 签发时才暴露。
acme_ver_container="$(sed -n 's/^ACME_VERSION="\([0-9][0-9.]*\)".*/\1/p' "$ROOT/kangle/entrypoint.sh" | head -1)"
acme_ver_install="$(sed -n 's/^ACME_VERSION="\([0-9][0-9.]*\)".*/\1/p' "$ROOT/lib/acme.sh" | head -1)"
if [[ -n "$acme_ver_container" && "$acme_ver_container" == "$acme_ver_install" ]]; then
  ok "acme.sh 两处固定版本一致：${acme_ver_container}"
else
  bad "acme.sh 固定版本不一致（container=${acme_ver_container:-空} install=${acme_ver_install:-空}）"
fi

acme_stale="$(grep -rhoE 'acme\.sh [0-9]+\.[0-9]+\.[0-9]+' "$ROOT/data/kangle/nodewww/webftp" 2>/dev/null \
  | awk '{print $2}' | sort -u | grep -vxF "${acme_ver_container:-__none__}" || true)"
if [[ -n "$acme_ver_container" && -z "$acme_stale" ]]; then
  ok "面板内 acme.sh 版本描述与固定版本一致"
else
  bad "面板内 acme.sh 版本描述滞后：$(tr '\n' ' ' <<<"${acme_stale:-无法解析}")（固定 ${acme_ver_container:-无法解析}）"
fi

# ── pure-ftpd 从固定官方源码构建，替换不可复现的旧预编译二进制 ──
has kangle/Dockerfile 'FROM centos:7.9.2009 AS pureftpd-build' \
  && has kangle/Dockerfile 'ARG PURE_FTPD_VERSION=1.0.54' \
  && has kangle/Dockerfile 'dc9140420ec44f7829579591ff378aa6396b4604b9c6aeae847368e0f35bd7b2' \
  && grep -Fq -- '--without-capabilities' "$ROOT/kangle/Dockerfile" \
  && grep -Fq -- '--with-extauth' "$ROOT/kangle/Dockerfile" \
  && has kangle/Dockerfile 'COPY --from=pureftpd-build /out/' \
  && [[ ! -e "$ROOT/kangle/vendor/pure-ftpd" ]] \
  && ok "pure-ftpd 1.0.54 固定源码构建并保留 extauth" \
  || bad "pure-ftpd 未完整迁移到 1.0.54 可复现源码构建"

# ── bin/ 下不得残留 CentOS 7 无法加载的二进制 ──
# webalizer / webazolver / wcmgr 是随旧发行版带进来的预编译程序，均依赖
# libdb-4.7.so，而 CentOS 7 只有 libdb-5.3，面板与引擎也不调用它们
# （webalizer.ctl.php 直接 exit('not suppor')）——留在镜像里只会让
# 「访问统计」看起来存在却永远跑不起来。
if [[ ! -e "$ROOT/data/kangle/bin/webalizer" \
   && ! -e "$ROOT/data/kangle/bin/webazolver" \
   && ! -e "$ROOT/data/kangle/bin/wcmgr" ]]; then
  ok "bin/ 已移除依赖 libdb-4.7 的不可执行遗留程序"
else
  bad "bin/ 仍含 CentOS 7 无法加载的遗留程序（缺 libdb-4.7）"
fi
if grep -rla 'libdb-4\.7\.so' "$ROOT/data/kangle/bin" >/dev/null 2>&1; then
  bad "bin/ 仍有二进制声明 libdb-4.7.so 依赖"
else
  ok "bin/ 无二进制声明 libdb-4.7.so 依赖"
fi

# 口令不得进入命令行参数：容器入口注入 / 首次登录自检 / 冒烟探活统一走 stdin
# 或 docker 客户端环境变量，否则宿主机 ps 与 /proc/*/cmdline 可短暂读到明文。
if grep -Fq '$argv[3]' "$ROOT/kangle/entrypoint.sh"; then
  bad "entrypoint 仍把口令作为 PHP argv 传入"
else
  has kangle/entrypoint.sh 'stream_get_contents(STDIN)' \
    && ok "入口口令经 stdin 注入" || bad "入口口令注入未走 stdin"
fi
has lib/panel.sh "passwd@-" && ok "登录自检口令经 stdin 交给 curl" || bad "登录自检口令仍进 curl argv"
has lib/panel.sh '--netrc-file' && ok "强口令探测经临时 netrc" || bad "强口令探测仍把口令放进 curl argv"
if grep -Fq 'docker exec -e MYSQL_PWD="' "$ROOT/tests/smoke.sh"; then
  bad "smoke MySQL 口令仍进入 docker argv"
else
  ok "smoke MySQL 探活不经 argv"
fi

# ── 面板运行时加固 ─────────────────────────────────────
has data/kangle/nodewww/webftp/framework/runtime.php '非法模块名' && ok "load_mod 校验模块名" || bad "load_mod 未校验模块名"
has data/kangle/nodewww/webftp/framework/runtime.php 'is_file($model_file)' && ok "load_mod 只 include 存在的文件" || bad "load_mod 文件校验缺失"
has data/kangle/nodewww/webftp/framework/runtime.php 'ep_session_dir' && ok "会话目录有兜底创建" || bad "会话目录无兜底"
has data/kangle/nodewww/webftp/framework/runtime.php 'chmod($file, 0600)' && ok "错误日志仅属主可读" || bad "错误日志权限未收紧"
# ── 请求参数读取收敛 ───────────────────────────────────
has data/kangle/nodewww/webftp/framework/runtime.php 'function ep_request_str' \
  && ok "提供统一请求参数读取函数" || bad "缺少 ep_request_str"
for ctl in admin/control/nodes.ctl.php admin/control/acmessl.ctl.php api/control/dns.ctl.php \
           admin/control/filemanager.ctl.php admin/control/backup.ctl.php \
           admin/control/slave.ctl.php api/control/cdn.ctl.php \
           vhost/control/record.ctl.php admin/control/dnsdomain.ctl.php \
           admin/control/vhostproduct.ctl.php admin/control/vhost.ctl.php \
           admin/control/servers.ctl.php admin/control/security.ctl.php \
           admin/control/manynode.ctl.php vhost/control/domain.ctl.php \
           vhost/control/ssl.ctl.php api/index.php vhost/index.php \
           admin/control/backupremote.ctl.php admin/control/sso.ctl.php \
           vhost/control/webapp.ctl.php vhost/control/sso.ctl.php \
           vhost/control/index.ctl.php vhost/control/antiupload.ctl.php \
           vhost/control/rewrites.ctl.php vhost/control/phpset.ctl.php \
           vhost/control/anticc.ctl.php vhost/control/speed.ctl.php \
           vhost/control/cacheclean.ctl.php vhost/control/shell.ctl.php \
           vhost/control/session.ctl.php vhost/control/ssi.ctl.php \
           vhost/control/mime.ctl.php vhost/control/protection.ctl.php \
           vhost/control/info.ctl.php vhost/control/response.ctl.php \
           vhost/control/cdn.ctl.php vhost/control/cache.ctl.php \
           modules/php/php.php; do
  if grep -q "is_scalar(\$_REQUEST\['" "$ROOT/data/kangle/nodewww/webftp/$ctl"; then
    bad "$ctl 仍有重复 is_scalar 读取"
  else
    ok "$(basename "$ctl") 统一使用 ep_request_str"
  fi
done
has data/kangle/nodewww/webftp/admin/control/notify.ctl.php 'ep_request_str($key, $default, null, false)' \
  && ok "notify 参数读取委托统一函数" || bad "notify 仍重复实现参数读取"
# ── 僵尸 DAO 引用清理（缺失文件会让 daocall 直接 Class not found）──
if grep -rEq "daocall\('(nodes|vhosttemplete|vhostproduct|admin_user|money|user)'" "$ROOT/data/kangle/nodewww/webftp"; then
  bad "仍存在指向不存在 DAO 的调用"
else
  ok "无指向不存在 DAO 的调用"
fi
has data/kangle/nodewww/webftp/framework/api/whm.api.php "apicall('nodes', 'makeWhm'" \
  && ok "whm 模板刷新经 makeWhm 读取节点配置" || bad "whm 模板刷新仍依赖缺失 DAO"
# WHM 响应缺节点是常态，读取下标的两个入口都必须先判定存在
grep -Fq '!isset($this->result[$name])' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
  && grep -Fq "isset(\$this->result[\$name]) ? \$this->result[\$name] : array()" "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
  && ok "WHM 结果读取兼容缺失节点" || bad "WHM 结果读取未定义节点"
# WHM XML 遍历：文本/空白节点不是元素，continue 前必须推进下标，否则死循环
grep -Fq 'if (!$node || $node->nodeType != 1)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
  && ok "parseWhmNode 遍历先推进下标" || bad "parseWhmNode 仍会在文本节点上空转"
grep -Fq 'isset($this->childs[$name])' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
  && ok "WhmValue 子节点读取判空" || bad "WhmValue 子节点下标未判空"
grep -Fq 'if (!$result_node)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whmdom.lib.php" \
  && ok "whmdom 缺 result 节点先判空" || bad "whmdom 缺 result 节点会致命"
grep -Fq 'isset($this->result[$name]) ? $this->result[$name] : array()' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whmdom.lib.php" \
  && ok "whmdom 结果读取判空" || bad "whmdom 结果读取未判空"
# WHM 回 200 但缺 <table_info>（节点版本差异 / 半截响应）时，access.lib 直接
# `false->children()` 是致命错误，会让 SSL、防盗链、地区封禁等页面整体 500。
if grep -Fq "return \$result->get('table_info')->children();" "$ROOT/data/kangle/nodewww/webftp/framework/lib/access.lib.php"; then
  bad "访问控制链结果仍直接解引用 table_info"
else
  grep -Fq "method_exists(\$info, 'children')" "$ROOT/data/kangle/nodewww/webftp/framework/lib/access.lib.php" \
    && ok "访问控制链结果解引用前判空" || bad "访问控制链结果解引用未判空"
fi
# access.xml.db 在站点目录内可被改写，打开失败不能把文件管理器整体 500
grep -Fq '无法打开文件权限库' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "文件权限库打开失败降级" || bad "文件权限库打开失败未捕获"
grep -Fq 'if (!$this->pdo) {' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "无权限库时读写安全返回" || bad "无权限库时仍解引用 PDO"
# access.xml.db 由站点用户可写：文件存在但被清空/写坏时，PHP 8 默认异常模式下
# query/prepare 会抛 PDOException，文件管理器整页 500；必须按静默契约降级。
grep -Fq 'PDO::ERRMODE_SILENT' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "损坏的文件权限库按静默契约降级" || bad "access.xml.db 损坏仍会 500"
# 编辑器回传的 charset 是 UTF-8/GBK；'word' 白名单不含连字符，会把 UTF-8
# 过滤成空串，随后空值检查让所有 UTF-8 文件保存失败。
grep -Fq "\$_REQUEST['charset'] : '', 'param'" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ! grep -Fq "\$_REQUEST['charset'] : '', 'word'" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "webftp 编辑保存保留 UTF-8 编码名" \
  || bad "webftp 编辑保存仍用 word 过滤 charset（UTF-8 必失败）"
has data/kangle/nodewww/webftp/framework/api/crontab.api.php "node_cfg" \
  && ok "每日任务遍历节点配置" || bad "每日任务仍依赖缺失 nodes DAO"
# ── 模板回显转义（数据库/请求数据进属性上下文）──────────────
for pair in \
  'admin/view/default/vhostproduct/sell.html|value="{{$vhost.name|escape}}"' \
  'vhost/view/default/domain/add.html|value="{{$domain.domain|escape}}"' \
  'vhost/view/default/info/showErrorPage.html|value="{{$info.name|escape}}"' \
  'admin/view/default/manynode/addfrom.html|value="{{$node.host|escape}}"' \
  'admin/view/default/acmessl/view.html|{{$v.name|escape}}' \
  'admin/view/default/backup/index.html|{{$setting.ftp_passwd|escape}}' \
  'admin/view/default/health/list.html|{{$nd.name|escape}}'; do
  f="${pair%%|*}"; pat="${pair#*|}"
  grep -Fq "$pat" "$ROOT/data/kangle/nodewww/webftp/$f" \
    && ok "$(basename "$f") 回显已转义" || bad "$(basename "$f") 回显未转义"
done
if grep -rq "getRole(" "$ROOT/data/kangle/nodewww/webftp/admin/view" "$ROOT/data/kangle/nodewww/webftp/vhost/view"; then
  bad "模板仍调用 Smarty 无法解析的 PHP 函数 getRole()"
else
  ok "模板统一使用 \$role 变量"
fi
# ── 性能：加载路径缓存与模板编译缓存 ─────────────────────
has data/kangle/nodewww/webftp/framework/runtime.php 'static $resolved' \
  && ok "核心加载路径按请求缓存" || bad "核心加载仍重复 file_exists"
has data/kangle/nodewww/webftp/framework/tpl.php 'setCompileCheck(false)' \
  && ok "关闭模板 mtime 校验" || bad "模板仍逐次校验 mtime"
# ── 调度 / 模板框架加固 ────────────────────────────────
has data/kangle/nodewww/webftp/framework/dispatch.php "is_callable(array(\$inst" \
  && ok "动作派发只允许公开方法" || bad "动作派发仍可命中私有方法"
has data/kangle/nodewww/webftp/framework/dispatch.php "无效的控制器" \
  && ok "空控制器名被拒绝" || bad "空控制器名落到基类"
if grep -Fq "!is_string(\$_REQUEST['c'])" "$ROOT/data/kangle/nodewww/webftp/framework/dispatch.php" \
  && grep -Fq "!is_string(\$_REQUEST['a'])" "$ROOT/data/kangle/nodewww/webftp/framework/dispatch.php"; then
  ok "调度拒绝数组型 c/a 入参"
else
  bad "调度未拦截数组型 c/a 入参（PHP 8 下 TypeError）"
fi
has data/kangle/nodewww/webftp/framework/control.php "catch (Throwable" \
  && ok "模板回退捕获 Throwable" || bad "模板错误仅捕获 Exception"
has data/kangle/nodewww/webftp/framework/tpl.php "SCRIPT_NAME" \
  && ok "静态资源基址使用 SCRIPT_NAME" || bad "静态资源基址仍用 PHP_SELF"
if grep -q "dirname(\$_SERVER\['PHP_SELF'\])" "$ROOT/data/kangle/nodewww/webftp/framework/tpl.php"; then
  bad "tpl 仍用 PHP_SELF 推导资源基址"
else
  ok "tpl 不再用 PHP_SELF 推导资源基址"
fi
has data/kangle/nodewww/webftp/framework/tpl.php "is_dir(APPLICATON_ROOT . '/view/'" \
  && ok "view_dir 校验真实目录" || bad "view_dir 未校验目录存在"
# 分页页大小来自自由文本设置项：非数字字符串参与除法在 PHP 8 会抛 TypeError，
# 站点列表会整页 500；必须先收敛为正整数。
grep -Fq '$page_count = intval($page_count);' "$ROOT/data/kangle/nodewww/webftp/admin/control/vhost.ctl.php" \
  && ok "站点列表分页大小已数值化" || bad "站点列表仍直接除设置字符串"
# DNS DAO（domains/records/...）可能先于 vhs 连接：默认库全局变量读取必须判空，
# 否则 $dbs['vhs'] 未建立时会写未定义下标告警并覆盖为 null。
grep -Fq "\$default_db = isset(\$dbs['vhs']) ? \$dbs['vhs'] : null;" "$ROOT/data/kangle/nodewww/webftp/framework/dao.php" \
  && ok "默认库全局变量读取判空" || bad "默认库读取未判空（DNS DAO 先连接时告警）"
# DNS record.conf：先写临时文件并做语法校验，通过后才 rename，避免半截配置
# 落盘导致 named 重启时整份配置不可解析、DNS 无法启动。
grep -Fq "\$tmp_file = \$record_file . '.tmp.' . getmypid();" "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && grep -Fq 'if (!$this->checkConf($tmp_file)) {' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "DNS 配置先校验后原子替换" || bad "DNS 配置仍直写目标文件"
# named 重启必须等旧进程释放 53/953 端口，必要时强杀，否则新进程启动失败。
grep -Fq '"killall -0 named"' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && grep -Fq '"killall -9 named"' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "named 重启等待旧进程退出" || bad "named 重启存在端口占用竞态"
# getDocRoot 仅在 Windows 分支读取 dev 键，node.cfg 缺键时不再告警。
grep -Fq "isset(\$GLOBALS['node_cfg']['localhost']['dev'])" "$ROOT/data/kangle/nodewww/webftp/framework/lib/vhostProduct.lib.php" \
  && ok "getDocRoot 缺 dev 键安全" || bad "getDocRoot 仍无条件读 dev 键"
# sync 归一 module 键，callModule 不再直接取未定义下标。
grep -Fq "'module' => ''" "$ROOT/data/kangle/nodewww/webftp/framework/lib/vhostProduct.lib.php" \
  && ok "sync 归一 module 键" || bad "sync 未归一 module 键"
# 产品购买入口归一 name/db_quota/db_type，避免 PHP 8 未定义下标告警。
grep -Fq "foreach (array('name' => '', 'db_quota' => 0, 'db_type' => '') as \$key => \$default)" "$ROOT/data/kangle/nodewww/webftp/framework/lib/product.lib.php" \
  && ok "产品购买参数归一" || bad "产品购买仍读未定义参数键"
# 域名校验：拒绝 $ 与中间通配符
grep -Fq "preg_match('/^[-a-z0-9_*.]{2,512}$/i'" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "域名白名单不含 \$" || bad "域名正则仍允许 \$"
grep -Fq "strncmp(\$domain, '*.', 2)" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "通配符限定最左侧" || bad "通配符可在域名中间"
# Host 头不可信：统一走 ep_request_host()，禁止直接拼 SERVER_NAME
has data/kangle/nodewww/webftp/framework/runtime.php 'function ep_request_host' \
  && ok "提供 Host 头过滤函数" || bad "缺少 Host 头过滤函数"
if grep -rq 'SERVER_NAME' "$ROOT/data/kangle/nodewww/webftp/admin/control" "$ROOT/data/kangle/nodewww/webftp/vhost/control"; then
  bad "控制器仍直接使用 SERVER_NAME"
else
  ok "控制器不再直接使用 SERVER_NAME"
fi

# ── 备份 / 恢复口令链路 ─────────────────────────────────
has data/kangle/nodewww/webftp/framework/api/backup.api.php 'function mysqlEnv' && ok "备份使用 MYSQL_PWD 环境变量" || bad "备份未使用 MYSQL_PWD"
has data/kangle/nodewww/webftp/framework/api/restore.api.php 'function mysqlEnv' && ok "恢复使用 MYSQL_PWD 环境变量" || bad "恢复未使用 MYSQL_PWD"
has data/kangle/nodewww/webftp/framework/api/backup.api.php "putenv('MYSQL_PWD')" && ok "备份结束后清理 MYSQL_PWD" || bad "备份未清理 MYSQL_PWD"
has data/kangle/nodewww/webftp/framework/api/restore.api.php "putenv('MYSQL_PWD')" && ok "恢复结束后清理 MYSQL_PWD" || bad "恢复未清理 MYSQL_PWD"
has data/kangle/nodewww/webftp/framework/api/backup.api.php 'function __destruct' && ok "备份析构释放进程环境" || bad "备份缺析构清理"
has data/kangle/nodewww/webftp/framework/api/restore.api.php 'function __destruct' && ok "恢复析构释放进程环境" || bad "恢复缺析构清理"
has data/kangle/nodewww/webftp/framework/api/backup.api.php 'orig_cwd' && ok "备份记录并还原工作目录" || bad "备份未还原工作目录"
has data/kangle/nodewww/webftp/framework/api/restore.api.php 'orig_cwd' && ok "恢复记录并还原工作目录" || bad "恢复未还原工作目录"
grep -Fq "escapeshellarg(\$this->setting['backup_passwd'])" "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "恢复解压密码做 shell 转义" || bad "恢复 7z 密码仍直接拼进命令"
# get7zCmd() 与 restoreEtc() 都拼 7z 密码，任何一处裸拼都会让带空格/引号的口令失效
if grep -Fq "' -p' . \$this->setting['backup_passwd']" "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  || grep -Fq "' -p' . \$this->setting['backup_passwd']" "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php"; then
  bad "仍有 7z 密码未转义就拼进 shell 命令"
else
  ok "所有 7z 密码均先转义"
fi
if grep -q 'function get7zChCmd' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php"; then
  bad "restore 仍保留不可达且未初始化的 get7zChCmd"
else
  ok "删除 restore 中不可达的 get7zChCmd"
fi
grep -Fq "' -p' . escapeshellarg(\$this->db_passwd)" "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && grep -Fq "' -p' . escapeshellarg(\$this->db_passwd)" "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "Windows MySQL 口令参数做 shell 转义" || bad "Windows 口令仍裸拼进命令"
# 恢复流程的 chmod 必须只作用于备份目录：旧写法 `chmod 700 <dir> -R *` 会改当前目录全部文件
if grep -Fq "chmod 700 ' . \$this->backup_dir . ' -R \*'" "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php"; then
  bad "restore 的 chmod 仍作用于当前目录"
else
  grep -Fq "chmod -R 700 ' . escapeshellarg(\$this->backup_dir)" "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
    && ok "restore 只递归收紧备份目录权限" || bad "restore 权限命令缺失或未转义"
fi
# FTP 过期清理：chdir 失败时必须中止，否则会在错误目录里删除文件
has data/kangle/nodewww/webftp/framework/api/backup.api.php '无法进入 FTP 备份目录' \
  && ok "FTP 清理前校验进入备份根目录" || bad "FTP 清理未校验 chdir"
has data/kangle/nodewww/webftp/framework/api/backup.api.php '无法进入 FTP 目录 ' \
  && ok "FTP 子目录切换失败即跳过" || bad "FTP 子目录切换失败仍继续删除"
grep -Fq '!is_array($dirlist)' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "目录列举结果做数组校验（防 count(false)）" || bad "目录列举结果未防 false/null"
# 单库/多库恢复必须回传真实结果：调用方按 `=== false` 判定，返回 null 等于静默成功
has data/kangle/nodewww/webftp/framework/api/restore.api.php 'return $this->mysqlIncOne($this->vh, $dir);' \
  && ok "单站点 binlog 恢复返回真实结果" || bad "单站点 binlog 恢复丢弃结果"
has data/kangle/nodewww/webftp/framework/api/restore.api.php 'if ($this->mysqlFullOne($vh, $dir) === false)' \
  && ok "多库恢复汇总 mysqlFullOne 结果" || bad "多库恢复丢弃 mysqlFullOne 结果"
if grep -Fq 'return NULL;' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php"; then
  bad "恢复流程仍以 return NULL 掩盖失败"
else
  ok "恢复流程不再用 return NULL 掩盖失败"
fi
has data/kangle/nodewww/webftp/framework/api/restore.api.php 'chdir to ftp dir ' \
  && ok "FTP 分卷下载前校验 chdir" || bad "FTP 分卷下载未校验 chdir"
grep -Fq "@unlink(\$this->setting['backup_dir'] . \$new_file)" "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "FTP 分卷下载失败清理半截文件" || bad "FTP 分卷下载失败残留半截文件"
# Process::result 的管道读取：PHP 8 下 fread 缺长度是 ArgumentCountError
grep -Fq 'fread($fh, 65536)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/process.lib.php" \
  && ok "Process::result 的 fread 带长度参数" || bad "Process::result 的 fread 缺长度（PHP 8 致命）"
if grep -Fq '$stdout_file == "-"' "$ROOT/data/kangle/nodewww/webftp/framework/lib/process.lib.php"; then
  bad "Process::result 仍引用未定义的 \$stdout_file"
else
  ok "Process::result 使用正确的 \$stdout 变量"
fi
# 管道必须无条件排空关闭：否则大输出写满管道后 proc_close 死锁。
# 现实现用 stream_select 并发排空 stdout/stderr（顺序读仍会互相阻塞）。
if grep -Fq 'if ($stdout && is_resource($pipes[1]))' "$ROOT/data/kangle/nodewww/webftp/framework/lib/process.lib.php" \
  || grep -Fq 'if ($stderr && is_resource($pipes[2]))' "$ROOT/data/kangle/nodewww/webftp/framework/lib/process.lib.php"; then
  bad "Process::result 仍按需跳过管道读取（可能死锁）"
else
  grep -Fq 'foreach (array(1, 2) as $idx)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/process.lib.php" \
    && grep -Fq 'stream_select(' "$ROOT/data/kangle/nodewww/webftp/framework/lib/process.lib.php" \
    && ok "Process::result 并发排空 stdout/stderr" || bad "Process::result 管道排空逻辑缺失"
fi
# 备份递归不得跟随软链：站点用户可借此让 root 备份遍历整个文件系统
has data/kangle/nodewww/webftp/framework/api/backup.api.php 'skip symlink ' \
  && ok "备份跳过站点目录中的软链" || bad "备份递归未防软链逃逸"
# 站点备份的清单是相对 doc_root 的，7z 必须在站点根下执行
grep -Fq "chdir to ' . \$fdir" "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "站点备份校验 chdir 结果" || bad "站点备份忽略 chdir 失败（会打包错目录）"
# 下载：打开/定位文件必须先于发送 Content-Length；流式读取按实际字节计数
grep -Fq '$sent += strlen($buf);' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "下载流按实际读取字节计数" || bad "下载流按请求长度计数（截断后长度不符）"
has data/kangle/nodewww/webftp/framework/api/filemanager.api.php '文件定位失败，请重试' \
  && ok "下载前校验 fseek 结果" || bad "下载未校验 fseek"
# Range: bytes=-N 表示最后 N 字节，不能按 start=0 返回文件开头；
# 也不能把 N 当成 end（原实现随后 start>end 被重置，返回整个文件）
suffix_block=$(grep -A8 '后缀范围 bytes=-N' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php")
body_has "$suffix_block" '$start = max(0, $size - intval($m[2]));' \
  && body_has "$suffix_block" '$end = $size - 1;' \
  && ok "下载支持后缀 Range 请求（end 固定为文件尾）" \
  || bad "下载把 bytes=-N 的 N 当作 end，后缀续传取回整文件"
# ── 远程备份：WebDAV TLS 默认校验证书（自签需显式开关）──
if grep -q 'CURLOPT_SSL_VERIFYPEER, false' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php"; then
  bad "WebDAV 仍无条件关闭证书校验"
else
  grep -Fq 'CURLOPT_SSL_VERIFYPEER, !$this->insecure' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" && ok "WebDAV 默认校验 TLS 证书" || bad "WebDAV 证书校验开关缺失"
fi
has data/kangle/nodewww/webftp/admin/control/backupremote.ctl.php 'webdav_insecure' && ok "WebDAV 自签证书为显式开关" || bad "WebDAV 自签证书开关未接线"
has data/kangle/nodewww/webftp/admin/view/default/backup/remote.html 'webdav_insecure' && ok "远程备份页提供自签证书开关" || bad "远程备份页缺自签证书开关"
# ── 面板私有缓存：不得使用 /tmp 可预测路径 ───────────────
has data/kangle/nodewww/webftp/framework/api/filemanager.api.php 'is_link($target)' && ok "文件写入拒绝符号链接目标" || bad "文件写入未防符号链接写穿"
# 上传字段可被构造成数组（file[] / upfile[] / myfile[]）：PHP 8 下
# is_uploaded_file()/fopen()/fwrite() 收到数组直接 TypeError，必须先限定字符串。
grep -Fq "!is_string(\$f['tmp_name'])" "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "后台上传拒绝数组型 tmp_name" || bad "后台上传未防数组型 tmp_name"
grep -Fq "!is_string(\$_FILES['upfile']['tmp_name'])" "$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php" \
  && ok "过滤规则导入拒绝数组型 tmp_name" || bad "过滤规则导入未防数组型 tmp_name"
grep -Fq "!is_string(\$file['tmp_name'])" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "站点上传跳过数组型文件项" || bad "站点上传未防数组型文件项"
# UPLOAD_ERR_PARTIAL 仍会通过 is_uploaded_file()，半截文件会被当作完整上传覆盖目标
grep -Fq 'intval($f['"'"'error'"'"']) !== UPLOAD_ERR_OK' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "后台上传按 error 码拒绝半截文件" || bad "后台上传忽略 error 码（可覆盖为截断文件）"
grep -Fq 'intval($file['"'"'error'"'"']) !== UPLOAD_ERR_OK' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "站点上传按 error 码拒绝半截文件" || bad "站点上传忽略 error 码"
# my_copy_upfile 写入失败必须回报 false，不能静默截断后仍报成功
grep -Fq '$n !== strlen($str)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "站点上传按实际写入字节判定成功" || bad "站点上传写入失败仍返回 true"
# 文件属性 ACL 的 file 会拼进 doc_root，必须归一化掉 ..；属性表可能被站点用户改写
grep -Fq 'trimdir($file);' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "文件属性路径弹掉 .." || bad "文件属性路径未防穿越"
grep -Fq 'strpos($rel, "\0") !== false' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "ACL 记录同步拒绝 NUL" || bad "ACL 记录同步未过滤 NUL"
# PHP 8 未定义键/变量告警：空属性表、未设置属性的条目、无剪贴板
grep -Fq '$files = array();' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "空属性表返回空数组而非 null" || bad "空属性表返回未定义变量"
grep -Fq 'isset($file_access[$key])' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "列举文件时属性键缺失不告警" || bad "列举文件读取未定义属性键"
grep -Fq "isset(\$_SESSION['webftp_clip'])" "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "剪贴板为空不再告警" || bad "剪贴板读取未定义会话键"
if grep -Fq '/tmp/ep_fpm_exts_' "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php"; then
  bad "PHP 扩展缓存仍用 /tmp 可预测路径"
else
  has data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php 'fpmExtCacheFile' && ok "PHP 扩展缓存迁至私有目录" || bad "PHP 扩展缓存未接入私有目录"
fi
if grep -Fq '/tmp/php_versions.cache' "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php"; then
  bad "PHP 版本缓存仍用 /tmp 可预测路径"
else
  has data/kangle/nodewww/webftp/modules/php/php.php '.ep-cache' && ok "PHP 版本缓存迁至私有目录" || bad "PHP 版本缓存未迁移"
fi
if grep -Fq "sys_get_temp_dir() . '/ep_fm_'" "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php"; then
  bad "分片上传仍用 /tmp 可预测目录"
else
  has data/kangle/nodewww/webftp/framework/api/filemanager.api.php 'function chunkDir' && ok "分片上传使用私有临时目录" || bad "分片上传未使用私有目录"
fi
# 可选参数出现在必填参数之前时，PHP 7.1+ 会把前者一并视为必填：
# Process::result 的 $err 缺默认值会让 backupMysqlSingleInc 的 2 实参调用直接致命。
grep -Fq '&$err = null' "$ROOT/data/kangle/nodewww/webftp/framework/lib/process.lib.php" \
  && ok "Process::result 的 \$err 带默认值" || bad "Process::result 的 \$err 无默认值（少传实参即 ArgumentCountError）"
grep -Fq "\$process->result(\$processhandle, \$pipes, null, null, '-', \$err)" \
  "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "独立增量备份补齐 result() 实参" || bad "独立增量备份调用 result() 实参不全（PHP 7.4+ 致命）"
grep -Fq "\$process->result(\$processhandle, \$pipes, null, null, '-', \$stderr)" \
  "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "单库增量恢复补齐 result() 实参" || bad "单库增量恢复调用 result() 实参不全（PHP 7.4+ 致命）"
# db_port 为空串时拼 `;port=` 会让 PDO 报 invalid specifier，恢复在连接阶段失败
grep -Fq "\$dsn .= ';port=' . \$db_port;" "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "恢复连接按需拼接端口" || bad "恢复连接在端口为空时 DSN 非法"
# 站点恢复：清单解包失败/缺失必须计为失败，不能被 `$failed===0` 报成功
grep -Fq 'extract list file failed result=' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "站点恢复校验清单解包状态" || bad "站点恢复忽略清单解包失败"
grep -Fq '// 清单缺失意味着本次恢复没有执行' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "站点恢复清单缺失计为失败" || bad "站点恢复静默跳过缺失清单"
# 中断的分片上传必须在后续上传时被清理，否则临时目录随失败上传无限增长
has data/kangle/nodewww/webftp/framework/api/filemanager.api.php 'function sweepChunkDirs' \
  && has data/kangle/nodewww/webftp/framework/api/filemanager.api.php '$this->sweepChunkDirs($dir, $current)' \
  && ok "分片上传清理超期残留目录" || bad "分片上传残留目录永不回收"
# ── 私钥文件权限：仅属主可读（写临时文件时收紧，再原子替换）──
has data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php 'chmod($key_tmp, 0600)' && ok "ACME 私钥 0600" || bad "ACME 私钥权限未收紧"
has data/kangle/nodewww/webftp/api/control/cert.ctl.php 'chmod($key_tmp, 0600)' && ok "证书上传私钥 0600" || bad "证书上传私钥权限未收紧"
has data/kangle/nodewww/webftp/admin/control/security.ctl.php 'chmod($key_tmp, 0600)' && ok "面板私钥 0600" || bad "面板私钥权限未收紧"
has data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php 'chmod($key_tmp, 0600)' && ok "站点 SSL 私钥 0600" || bad "站点 SSL 私钥权限未收紧"
has data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php '同时填写或同时留空' && ok "站点 SSL 拒绝半套证书" || bad "站点 SSL 允许只填证书或私钥"
has data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php '仅在上传新证书时绑定默认文件名' && ok "空提交不再绑定不存在的证书文件" || bad "空提交仍把 ssl.crt/ssl.key 写入配置"
has data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php '只有真正上传证书时才需要把域名绑定' && ok "清空证书不再新建域名证书绑定" || bad "清空证书仍会绑定已删除的 .crt/.key"
# ── CLI 入口：引导 runtime 之前先拒绝 Web SAPI ─────────
for f in framework/shell.php framework/crontab.php framework/cronresync.php; do
  has "data/kangle/nodewww/webftp/$f" "PHP_SAPI !== 'cli'" && ok "$(basename "$f") 拒绝 Web SAPI" || bad "$(basename "$f") 未在引导前拒绝 Web"
done
# ── 登录节流目录不可被 /tmp 预置，验证码严格比较 ──────
has data/kangle/nodewww/webftp/framework/login_guard.php 'owner !== $uid' && ok "登录节流目录校验属主" || bad "登录节流目录可能被预置"
has data/kangle/nodewww/webftp/admin/control/session.ctl.php 'img_input !== $img_expected' && ok "管理端验证码严格比较" || bad "管理端验证码仍用宽松比较"
# 初始化 config.php 时 kangle_home 来自远端握手响应，必须转义才能拼进单引号 PHP 字符串
grep -Fq '$kangle_home_php = str_replace(' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && grep -Fq 'is_scalar($kangle_home)' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && ok "config.php 写入转义 kangle_home" || bad "kangle_home 未转义可注入 config.php"
has data/kangle/nodewww/webftp/vhost/control/session.ctl.php 'img_input !== $img_expected' && ok "用户端验证码严格比较" || bad "用户端验证码仍用宽松比较"
grep -Fq "unset(\$_SESSION['admin_img_number'])" "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" && ok "管理端验证码一次性使用" || bad "管理端验证码可重放"
grep -Fq "unset(\$_SESSION['vhost_img_number'])" "$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php" && ok "用户端验证码一次性使用" || bad "用户端验证码可重放"
# 用户端 SSO 跳转目标走白名单校验（防开放重定向）：scheme 限定与主机白名单
# 统一收敛到 runtime.php 的 ep_sso_safe_redirect()，session.ctl.php 只负责调用。
grep -Fq 'ep_sso_safe_redirect($raw)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php" \
  && grep -Fq "in_array(strtolower(\$parts['scheme']), array('http', 'https'), true)" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "用户端 SSO 限定 http(s) 并校验主机白名单" || bad "用户端 SSO 可跳任意协议/主机"
has data/kangle/nodewww/webftp/vhost/control/session.ctl.php 'rawurlencode($name)' \
  && ok "用户端 SSO 转义账号参数" || bad "用户端 SSO 参数未转义"
grep -Fq "isset(\$_SESSION['quota'][\$vhost]['db_limit'])" "$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php" \
  && ok "改密页对会话配额兜底" || bad "改密页读取未定义配额"
# 验证码字符使用 CSPRNG
grep -Fq "random_int(0, strlen(\$display_str) - 1)" "$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php" \
  && ok "用户端验证码用 CSPRNG" || bad "用户端验证码用可预测随机"
grep -Fq "random_int(0, strlen(\$display_str) - 1)" "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && ok "管理端验证码用 CSPRNG" || bad "管理端验证码用可预测随机"
# ── phpMyAdmin 配置：权限与生成模板安全 ─────────────────
has data/kangle/nodewww/webftp/admin/control/nodes.ctl.php 'chmod($phpmyadmin_tmp, 0600)' && ok "phpMyAdmin 配置 0600" || bad "phpMyAdmin 配置权限未收紧"
grep -Fq 'preg_replace' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" && ok "phpMyAdmin host 白名单过滤" || bad "phpMyAdmin host 未过滤"
# ── 网页 FTP：符号链接穿越防护 ─────────────────────────
has data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php 'realpath($path)' && ok "网页 FTP 解析真实路径" || bad "网页 FTP 未解析真实路径"
has data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php '非法路径' && ok "网页 FTP 拒绝跨站点路径" || bad "网页 FTP 未拦截跨站点路径"
# ── 日志独立 / 在线文件管理 ──────────────────────────────
has data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php 'denyLogWrite' && ok "网页 FTP 日志目录只读保护" || bad "网页 FTP 未保护日志目录"
has data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php '日志目录为只读' && ok "网页 FTP 拒绝篡改访问日志" || bad "网页 FTP 允许篡改访问日志"
has data/kangle/nodewww/webftp/framework/lib/flow.lib.php 'intval($count)' && ok "流量排名条数已取整" || bad "流量排名条数可注入"
has data/kangle/nodewww/webftp/framework/api/filemanager.api.php "' a -tzip -y '" && ok "打包命令仍为 7z a -tzip" || bad "打包命令异常"
has data/kangle/nodewww/webftp/framework/api/filemanager.api.php ' -- ' && ok "打包命令以 -- 终止开关解析" || bad "打包命令缺少 -- 隔离"
has data/kangle/nodewww/webftp/framework/lib/vhostProduct.lib.php '@mkdir($webalizer_dir, 0700)' && ok "日志分析目录权限 0700" || bad "日志分析目录权限异常"
# ── 认证 / 随机数 ────────────────────────────────────────
has data/kangle/nodewww/webftp/vhost/control/sso.ctl.php 'random_int(0, $base_len - 1)' && ok "站点端 SSO 密钥用 CSPRNG" || bad "站点端 SSO 密钥用可预测随机"
has data/kangle/nodewww/webftp/vhost/control/sso.ctl.php '#^/(?!/)#' && ok "站点端 SSO 拦截 //host 跳转" || bad "站点端 SSO 未拦截 //host 跳转"
has data/kangle/nodewww/webftp/vhost/control/sso.ctl.php '[\x00-\x1F\x7F]' && ok "站点端 SSO 拒绝控制字符跳转" || bad "站点端 SSO 未拒绝控制字符"
if grep -rq 'srand((double)' "$ROOT/data/kangle/nodewww/webftp" --include='*.php' 2>/dev/null; then
  bad "仍存在 srand()（污染进程随机种子）"
else
  ok "已无 srand() 进程级种子污染"
fi
if grep -q "passwd=' \. \$this->db_passwd" data/kangle/nodewww/webftp/framework/api/restore.api.php; then
  bad "恢复日志仍打印数据库口令"
else
  ok "恢复日志不打印数据库口令"
fi
has data/kangle/nodewww/webftp/framework/api/restore.api.php 'escapeshellarg($val)' && ok "恢复命令参数已转义" || bad "恢复命令参数未转义"
grep -Fq '!isset($dbs[$this->_DBFILE])' data/kangle/nodewww/webftp/framework/dao.php && ok "DAO 连接缓存无未定义索引" || bad "DAO 仍读取未定义缓存键"
# MAP_TYPE 只登记非字符串字段，update()/insert()/insertData() 直接取下标会在
# PHP 8 报 Undefined array key（如产品编辑时 product_name/module/templete）
DAO="$ROOT/data/kangle/nodewww/webftp/framework/dao.php"
if [[ $(grep -c 'isset($this->MAP_TYPE\[\$field\])\|isset($this->MAP_TYPE\[\$key\])' "$DAO") -ge 3 ]]; then
  ok "DAO 写库路径对未登记字段先判 isset"
else
  bad "DAO 写库路径仍直接读取 MAP_TYPE 下标"
fi
grep -Fq "md5(is_scalar(\$value) ? strval(\$value) : '')" "$DAO" \
  && ok "DAO MD5 字段对 null 归一为字符串" || bad "DAO MD5 仍把 null 传给 md5()"
grep -Fq "is_scalar(\$string) ? strval(\$string) : ''" "$DAO" \
  && ok "DAO 转义对 null 归一为字符串" || bad "DAO 转义仍把 null 传给 str_replace()"
if grep -q 'cmd2\[7\]' data/kangle/nodewww/webftp/framework/api/backup.api.php; then
  bad "备份仍引用未初始化 cmd2"
else
  ok "备份无未初始化变量"
fi

# ── DNS 线路：管理端新增表单有对应处理方法 ──────────────
has data/kangle/nodewww/webftp/admin/control/views.ctl.php 'public function viewsAdd' \
  && ok "views 控制器提供 viewsAdd 处理" || bad "views 新增表单无处理方法"
has data/kangle/nodewww/webftp/admin/control/views.ctl.php 'next_id' \
  && ok "viewsAdd 自行分配主键 id" || bad "viewsAdd 未分配 id（NOT NULL 约束会失败）"

# ── 用户端健壮性：空列表 / 非法参数不得触发 PHP 8 致命错误 ──
has data/kangle/nodewww/webftp/vhost/control/domain.ctl.php 'li = array()' \
  && ok "域名页空列表不再触发 count(null)" || bad "域名页空列表会 count(null) 崩溃"
has data/kangle/nodewww/webftp/vhost/control/domain.ctl.php 'is_array($list)' \
  && ok "域名页对查询结果做数组兜底" || bad "域名页未兜底非数组结果"
has data/kangle/nodewww/webftp/vhost/control/tplenv.ctl.php 'is_string($_REQUEST' \
  && ok "环境变量保存拒绝数组形式 name" || bad "环境变量保存未校验 name 类型"
has data/kangle/nodewww/webftp/vhost/control/info.ctl.php '错误码或错误页地址不合法' \
  && ok "自定义错误页校验错误码与路径" || bad "自定义错误页未校验错误码/路径"
if grep -Fq "filterParam(\$_REQUEST['value'], 'file')" "$ROOT/data/kangle/nodewww/webftp/vhost/control/info.ctl.php"; then
  bad "错误页仍使用不存在的 filterParam file 类型"
else
  ok "错误页不再使用未定义的 file 过滤类型"
fi
has data/kangle/nodewww/webftp/vhost/control/indexfile.ctl.php '文件名不合法' \
  && ok "首页文件校验单个文件名" || bad "首页文件未校验路径分隔符"

# ── entrypoint 关键结构 ─────────────────────────────────
has kangle/entrypoint.sh 'trap .*TERM' && ok "entrypoint 注册 TERM trap" || bad "entrypoint 缺 TERM trap"
has kangle/entrypoint.sh 'kangle_running' && ok "entrypoint 有进程看护" || bad "entrypoint 缺进程看护"
has kangle/entrypoint.sh 'proc_running crond' && ok "entrypoint 看护 crond 并自动拉起" || bad "crond 崩溃后定时任务静默失效"
has kangle/entrypoint.sh 'proc_running memcached' && ok "entrypoint 看护 memcached" || bad "memcached 崩溃无人发现"
has kangle/entrypoint.sh '_geo_injected' && ok "mark_geo 注入失败回落到 BEGIN 表头" || bad "自闭合 mark_replace_ip 时地区封禁永不生效"
has kangle/entrypoint.sh 'validate_kangle_config' && ok "entrypoint 启动前校验 config.xml" || bad "缺 config.xml 校验"
has kangle/entrypoint.sh 'getenv("MYSQL_PWD")' && ok "MySQL 口令不经 argv" || bad "MySQL 口令仍可能进 argv"
has kangle/entrypoint.sh 'sqlite3 -bail' && ok "vhs.db 重建失败可回滚" || bad "vhs.db 重建未 fail-closed"
grep -Fq '|| true; echo "$RENEW_SSL_CRON"' "$ROOT/kangle/entrypoint.sh" \
  && ok "空 crontab 时续期任务不会被覆盖丢失" || bad "空 crontab 会让续期 cron 静默丢失"

# ── healthcheck 关键检查 ─────────────────────────────────
for pat in 'proc_running' '3311' 'http port 80' 'config.xml is not well-formed'; do
  has kangle/healthcheck.sh "$pat" && ok "healthcheck 覆盖: $pat" || bad "healthcheck 缺: $pat"
done

# ── compose 接线 ────────────────────────────────────────
for f in docker-compose.yml docker-compose.cdn.yml; do
  has "$f" 'init: true' && ok "$f 启用 init" || bad "$f 未启用 init"
  has "$f" '"/healthcheck.sh"' && ok "$f 使用统一 healthcheck" || bad "$f healthcheck 未接线"
done
has docker-compose.yml 'stop_grace_period: 1m' \
  && ok "MySQL 优雅停机 1m" || bad "MySQL 未配置优雅停机"
has docker-compose.yml 'pids_limit: 4096' && has docker-compose.cdn.yml 'pids_limit: 4096' \
  && ok "Kangle 容器 PID 上限" || bad "Kangle 容器缺 PID 上限"
has docker-compose.yml 'pids_limit: 1024' \
  && ok "MySQL 容器 PID 上限" || bad "MySQL 容器缺 PID 上限"
has kangle/entrypoint.sh 'chmod 600 /vhs/kangle/etc/config.xml' \
  && ok "config.xml 启动后收紧 600" || bad "config.xml 未收紧权限"
if grep -Fq 'chmod 600 /vhs/kangle/etc/vhs.db*' "$ROOT/kangle/entrypoint.sh" \
   && grep -Fq 'chmod($dbfile, 0600)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/db.lib.php"; then
  ok "vhs.db 权限收紧 600"
else
  bad "vhs.db 权限未收紧"
fi
has data/kangle/nodewww/webftp/framework/lib/db.lib.php 'PRAGMA secure_delete = ON' \
  && ok "vhs.db 启用安全删除" || bad "vhs.db 未启用安全删除"
# PHP 8 的 PDO 默认抛异常，db_query 契约是失败返回 false；否则调用方的
# if (!$rows) 守卫全部失效，缺表/缺列会放大成整页 500。
__dq="$(php -r 'require $argv[1]; $p = new PDO("sqlite::memory:"); var_export(db_query($p, "SELECT * FROM no_such_table", "rows"));' \
  "$ROOT/data/kangle/nodewww/webftp/framework/lib/db.lib.php" 2>/dev/null || true)"
if [[ "$__dq" == "false" ]]; then
  ok "db_query 在 SQL 出错时按契约返回 false"
else
  bad "db_query 仍抛 PDOException（PHP 8 默认异常模式）"
fi
if php -r 'exit(in_array("sqlite", PDO::getAvailableDrivers()) ? 0 : 1);' >/dev/null 2>&1; then
  __tmpd="$(mktemp -d)"
  __jm="$(php -r 'require $argv[1]; $db = db_connectx("sqlite:" . $argv[2]); if (!$db) exit(2); $db->exec("CREATE TABLE IF NOT EXISTS t(x)"); echo $db->query("PRAGMA journal_mode")->fetchColumn();' \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/db.lib.php" "$__tmpd/vhs.db" 2>/dev/null || true)"
  if [[ "$__jm" == "wal" && "$(stat -c %a "$__tmpd/vhs.db" 2>/dev/null)" == "600" ]]; then
    ok "vhs.db WAL 模式与 0600 生效"
  else
    bad "vhs.db WAL/权限未生效（journal_mode=$__jm）"
  fi
  rm -rf "$__tmpd"
else
  printf '\033[1;33m[SKIP]\033[0m 无 pdo_sqlite，跳过 WAL 功能验证\n'
fi
has data/kangle/ext/tpl_php74/php-templete.ini 'session.cookie_samesite = Lax' \
  && ok "PHP 会话 Cookie SameSite=Lax" || bad "PHP 会话 Cookie 未设置 SameSite"
if grep -Fq 'old_umask = @umask(0177)' "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
   && grep -Fq '@umask($old_umask)' "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
   && grep -Fq "fopen(\$f, 'x')" "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php"; then
  ok "DNS 凭据密钥独占创建且恢复 umask"
else
  bad "DNS 凭据密钥创建未隔离 umask/并发"
fi
grep -Fq '凭据字段只接受字符串标量' "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
  && ok "DNS 凭据字段拒绝嵌套数组" \
  || bad "DNS 凭据字段仍可能对数组 trim()"
# Cloudflare 的归属 zone 来自远端 JSON：result 非数组时 reset() 会抛 TypeError，
# 数组元素不是 zone 对象时取 ['id'] 同样致命，TXT 管理/凭据探测整页 500。
grep -Fq "!empty(\$r['result']) && is_array(\$r['result'])" "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
  && grep -Fq "is_array(\$z) && isset(\$z['id']) && is_scalar(\$z['id'])" "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
  && ok "Cloudflare zone 发现先校验 result 结构" \
  || bad "Cloudflare zone 发现仍可能对非数组 result reset()"
# end() 在空候选上返回 false，而 listRecords 用 `$target === ''` 判定未填域名；
# false 会绕过该校验，把空 zone 交给各 provider 产生误导性接口错误。
root_guess_body=$(grep -A7 'private function rootDomainGuess' "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php")
body_has "$root_guess_body" 'if (!$c) {' \
  && body_has "$root_guess_body" "return '';" \
  && ok "rootDomainGuess 空候选返回空串" \
  || bad "rootDomainGuess 空候选仍返回 false 绕过域名校验"
# writeZoneFile 的 $domain 会经 getHashDir() 拼进 zonedir；domainInit() 等
# 入口直接透传请求参数，未校验时 `../` 可在 zone 目录之外递归建目录，
# 换行还可注入 zone 指令。必须在拼路径前按域名 API 同口径拒绝。
zone_guard_body=$(grep -A14 'public function writeZoneFile' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php")
body_has "$zone_guard_body" 'is_string($domain)' \
  && body_has "$zone_guard_body" 'preg_match' \
  && ok "writeZoneFile 校验域名后再拼 zone 路径" \
  || bad "writeZoneFile 仍以未校验域名拼路径"
grep -Fq 'Trying to access array offset on null' "$ROOT/data/kangle/nodewww/webftp/framework/dao/setting.dao.php" \
  && ok "设置表为空时 getAll 返回空数组" \
  || bad "getAll 可能返回 null 导致入口告警"
if grep -Fq "exit(\$result === false ? 1 : 0)" "$ROOT/data/kangle/nodewww/webftp/framework/shell.php" \
   && grep -Fq '$ok = false' "$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php"; then
  ok "shell CLI 退出码反映恢复/重载失败"
else
  bad "shell CLI 仍可能把失败退出码吞成 0"
fi
if grep -Fq 'cert_notify_failures' "$ROOT/data/kangle/bin/apply_all_acme_certs.php" \
   && grep -Fq '>= 86400' "$ROOT/data/kangle/bin/apply_all_acme_certs.php" \
   && grep -Fq "apicall('notify', 'send'" "$ROOT/data/kangle/bin/apply_all_acme_certs.php"; then
  ok "证书部署失败通知按 24 小时去重"
else
  bad "证书部署失败缺少通知或去重"
fi
if grep -Fq 'echo /tmp/renew_ssl' "$ROOT/data/kangle/bin/renew_ssl.sh"; then
  bad "renew_ssl 仍回落到可预测的 /tmp 临时文件"
else
  ok "renew_ssl 临时文件仅用 mktemp"
fi
grep -Fq 'cdn.api.sync_cdn getWhmUrl failed' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
  && ok "CDN 同步不再对 false 做 implode" \
  || bad "CDN 同步仍可能 implode(false) 致命"
if grep -Fq '&key=' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php"; then
  bad "CDN 同步错误信息仍可能泄露节点 skey"
else
  ok "CDN 同步错误信息不含节点 skey"
fi
grep -Fq 'invalid binlog entry' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "增量清单拒绝路径型 binlog 条目" \
  || bad "增量清单仍可把 mysqlbinlog 指向目录外"
grep -Fq '编辑失败:不支持的字符集' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "在线编辑拒绝未知字符集" \
  || bad "未知字符集可能把文件写成空"
if grep -Fq 'tempnam($dir' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
   && grep -Fq '@rename($tmp, $file)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php"; then
  ok "文件编辑走临时文件原子替换"
else
  bad "文件编辑仍直接截断原文件"
fi
grep -Fq 'old_prefix = rtrim($oldfile' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "文件复制按路径边界判断自身/子目录" \
  || bad "复制仍用裸前缀匹配，可能误跳过相邻目录"
if grep -Fq 'self::$all_cache = null' "$ROOT/data/kangle/nodewww/webftp/framework/dao/setting.dao.php" \
   && grep -Fq 'self::$all_cache = $arr' "$ROOT/data/kangle/nodewww/webftp/framework/dao/setting.dao.php"; then
  ok "设置读取有请求级缓存且写入后失效"
else
  bad "设置读取缓存缺失或写入后未失效"
fi
grep -Fq '非法的 Windows 命令行参数' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "恢复命令 Windows 参数拒绝引号/百分号注入" \
  || bad "恢复命令 Windows 分支仍直接拼接双引号"
if [[ ! -x "$ROOT/data/kangle/etc/config.xml" ]]; then
  ok "仓库 config.xml 无可执行位"
else
  bad "config.xml 仍带可执行位"
fi
# ── 安全预设（参考 NextPanel 上游 2026 预设 / itzmx 安全防护帖）──
has data/kangle/etc/config.xml "X-Content-Type-Options" \
  && ok "kangle 全局输出 nosniff" || bad "kangle 未输出 nosniff"
# ssl.key 落在站点 doc_root：全局访问表若不明示 deny，https://站点/ssl.key 可直读私钥。
grep -Fq "path='/.*ssl[.]key\$'" "$ROOT/data/kangle/etc/config.xml" \
  && ok "全局访问表拒绝 HTTP 直读 ssl.key" || bad "ssl.key 仍可被 HTTP 直读"
# 独立 upgrade.php 是匿名 GET 入口，不能让它直接触发数据库结构变更。
grep -Fq "a=loginForm" "$ROOT/data/kangle/nodewww/webftp/upgrade.php" \
  && ! grep -Fq "a=upgrade" "$ROOT/data/kangle/nodewww/webftp/upgrade.php" \
  && ok "匿名 upgrade.php 不再直接触发库升级" || bad "upgrade.php 仍可匿名触发库升级"
# 泛域名无法直接做 A 查询，解析检查必须跳过，否则全部误报「解析失败」
grep -Fq "strpos(\$name, '*') !== false" "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && ok "解析检查跳过泛域名" || bad "泛域名仍被计为解析失败"
# 手工把 page 改成 999 时，原实现页码回写但列表仍为空，必须回写后重查
grep -Fq '$page > $total_page' "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && grep -Fq '$total_page < 1' "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && ok "节点列表越界页码回写并重查" || bad "越界页码仍显示空列表"
# 上游 2026 安全预设明确默认关闭 session.upload_progress（可预测会话键，
# 曾被用于 LFI/会话注入链）。
has data/kangle/ext/tpl_php74/php-templete.ini '^session.upload_progress.enabled = Off' \
  && ok "PHP 模板关闭 session.upload_progress" || bad "PHP 模板仍启用上传进度"
# 同一 ini 后出现的空 session.cookie_samesite 会覆盖前面的 Lax，令 CSRF 防护失效。
has data/kangle/ext/tpl_php74/php-templete.ini '^session.cookie_samesite = Lax' \
  && ! grep -Eq '^session\.cookie_samesite =[[:space:]]*$' "$ROOT/data/kangle/ext/tpl_php74/php-templete.ini" \
  && ok "PHP 模板 SameSite 未被空值覆盖" || bad "PHP 模板 SameSite 仍被空值覆盖"
has php-fpm/Dockerfile "session.upload_progress.enabled = Off" \
  && has php-fpm/Dockerfile "session.cookie_samesite = Lax" \
  && has php-fpm/Dockerfile "session.use_strict_mode = 1" \
  && ok "PHP-FPM 容器套用会话安全预设" || bad "PHP-FPM 容器缺会话安全预设"

# ── runtime 可观测性 / 会话 ─────────────────────────────
for pat in 'ep_request_id' 'UNCAUGHT' 'EP_SESSION_IDLE' 'session.use_only_cookies' 'X-Request-Id'; do
  has data/kangle/nodewww/webftp/framework/runtime.php "$pat" \
    && ok "runtime 含: $pat" || bad "runtime 缺: $pat"
done

# ── 登录防暴破（IP 落盘节流，防丢 Cookie 绕过）────────────
for pat in 'ep_login_guard_check' 'ep_login_guard_fail' 'ep_login_guard_clear' 'LOCK_EX' 'REMOTE_ADDR' 'sha1($scope'; do
  has data/kangle/nodewww/webftp/framework/login_guard.php "$pat" \
    && ok "登录节流含: $pat" || bad "登录节流缺: $pat"
done
has data/kangle/nodewww/webftp/admin/control/session.ctl.php "ep_login_guard_check('admin')" \
  && ok "管理端接入 IP 节流" || bad "管理端未接入 IP 节流"
has data/kangle/nodewww/webftp/vhost/control/session.ctl.php "ep_login_guard_check('vhost')" \
  && ok "用户端接入 IP 节流" || bad "用户端未接入 IP 节流"
for pat in "ep_login_guard_check('vhost')" "ep_login_guard_fail('vhost')" "ep_login_guard_clear('vhost')" 'login_guard.php'; do
  has data/kangle/nodewww/webftp/api/control/da.ctl.php "$pat" \
    && ok "DA API 登录含: $pat" || bad "DA API 登录缺: $pat"
done
# DA API 除 CMD_LOGIN 外的写操作必须鉴权，防止未授权改站点/产品
for fn in CMD_API_MODIFY_USER CMD_API_MANAGE_RESELLER_PACKAGES CMD_ACCOUNT_RESELLER; do
  if awk "/public function $fn\\(/,/^[[:space:]]*}/" "$ROOT/data/kangle/nodewww/webftp/api/control/da.ctl.php" | grep -q 'checkAuth()'; then
    ok "$fn 已鉴权"
  else
    bad "$fn 缺少 checkAuth"
  fi
done
if grep -Fq "ep_request_str('username', '', null, false)" "$ROOT/data/kangle/nodewww/webftp/api/control/da.ctl.php" \
   && grep -Fq "ep_request_str('package')" "$ROOT/data/kangle/nodewww/webftp/api/control/da.ctl.php" \
   && ! grep -Fq "intval(ep_request_str('package'))" "$ROOT/data/kangle/nodewww/webftp/api/control/da.ctl.php"; then
  ok "DA API 关键参数标量校验且不把产品名转整数"
else
  bad "DA API 关键参数未做标量校验或产品名被 intval 截断"
fi
for f in api/index.php; do
  if grep -Fq 'hash_equals(md5($urls), $s)' "$ROOT/data/kangle/nodewww/webftp/$f" \
     && ! grep -Fq 'md5($urls) ==' "$ROOT/data/kangle/nodewww/webftp/$f"; then
    ok "$f skey 恒定时间比较"
  else
    bad "$f skey 仍为松散比较"
  fi
done
grep -Fq 'if(!is_scalar($value)) continue;' "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && ok "PHP 扩展/配置开关忽略嵌套数组" || bad "PHP 开关可能把数组当成开启"
# 伪静态内容必须是字符串，数组会让 file_put_contents 在 PHP 8 抛 TypeError
grep -Fq "is_string(\$_POST['content'])" "$ROOT/data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php" \
  && ok "伪静态规则内容做字符串校验" || bad "伪静态规则内容未做字符串校验"
if grep -Fq 'currentVhost()' "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
   && grep -Fq '@rename($tmp, $ini_file)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php"; then
  ok "phpset 站点名校验与原子写入"
else
  bad "phpset 缺站点名校验或原子写入"
fi
if awk '/^function registerRole\(/,/^}/' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" | grep -q 'session_regenerate_id(true)'; then
  ok "registerRole 统一轮换会话 ID（防会话固定）"
else
  bad "registerRole 未统一轮换会话 ID"
fi
has data/kangle/nodewww/webftp/framework/runtime.php 'function ep_session_start' \
  && ok "runtime 提供会话幂等启动函数" || bad "runtime 缺 ep_session_start"
for f in admin/control/session.ctl.php vhost/control/session.ctl.php admin/control/migrate.ctl.php api/control/da.ctl.php; do
  has "data/kangle/nodewww/webftp/$f" 'ep_session_start()' \
    && ok "$f 使用幂等会话启动" || bad "$f 仍重复 session_start"
done
has data/kangle/nodewww/webftp/api/control/da.ctl.php 'hash_equals($skey, $given)' \
  && ok "DA API skey 恒定时间比较" || bad "DA API skey 仍非恒定时间比较"
has data/kangle/nodewww/webftp/api/control/da.ctl.php 'isset($_SERVER' \
  && ok "DA API 服务端变量判空" || bad "DA API 直接读取未定义变量"
has data/kangle/nodewww/webftp/framework/runtime.php 'Permissions-Policy' \
  && ok "面板下发 Permissions-Policy" || bad "面板缺 Permissions-Policy"

# ── SSO 临时密钥熵与会话轮换 ──────────────────────────────
has data/kangle/nodewww/webftp/admin/control/sso.ctl.php 'random_int(' \
  && ok "SSO 临时密钥使用 CSPRNG" || bad "SSO 临时密钥仍用可预测随机数"
if grep -q 'rand() % ' "$ROOT/data/kangle/nodewww/webftp/admin/control/sso.ctl.php"; then
  bad "SSO 仍残留 rand() 取模"
else
  ok "SSO 已移除 rand() 取模"
fi
has data/kangle/nodewww/webftp/admin/control/sso.ctl.php 'session_regenerate_id(true)' \
  && ok "SSO 入口轮换会话 ID" || bad "SSO 入口未轮换会话 ID"
if grep -Fq "preg_match('#^/(?!/)#', \$url)" "$ROOT/data/kangle/nodewww/webftp/admin/control/sso.ctl.php"; then
  ok "SSO 拒绝协议相对 // 跳转"
else
  bad "SSO 未拒绝协议相对 // 跳转"
fi
if grep -Fq "strpos(\$url, '\\\\') !== false" "$ROOT/data/kangle/nodewww/webftp/admin/control/sso.ctl.php"; then
  ok "SSO 拒绝反斜杠跳转"
else
  bad "SSO 未拒绝反斜杠跳转"
fi
# 管理端登录由节点 WHM 校验口令，不再本地比对哈希；站点端仍必须恒定时间比较。
has data/kangle/nodewww/webftp/admin/control/session.ctl.php 'getWhmInfo' \
  && ok "管理端登录由节点校验口令" || bad "管理端登录未走节点校验"
# 预认证登录入口：禁止裸 $_REQUEST 与松散比较（0e 魔术哈希 / 数组入参）
if grep -Fq "\$_REQUEST['username'] !=" "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php"; then
  bad "管理端登录仍使用松散比较"
else
  ok "管理端登录已禁止松散比较"
fi
grep -Fq '$login_user !== $cfg_user' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && grep -Fq "ep_request_str('passwd', '', null, false)" "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && ok "管理端登录入参已标量化并严格比较" || bad "管理端登录入参未收口"
# 登录只接受 POST：避免口令进 URL/日志，并阻断登录 CSRF
grep -A3 'public function login()' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" | grep -Fq 'require_post();' \
  && grep -A3 'public function login()' "$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php" | grep -Fq 'require_post();' \
  && ok "管理端/站点端登录强制 POST" || bad "登录仍可由 GET 触发"
has data/kangle/nodewww/webftp/framework/api/vhost.api.php 'hash_equals($stored' \
  && ok "站点端口令比较恒定时间" || bad "站点端口令比较仍非恒定时间"
# DNS 域名的口令校验同样必须恒定时间，且不能走 `!=` 松散比较
grep -Fq 'hash_equals($stored, md5((string) $passwd))' "$ROOT/data/kangle/nodewww/webftp/framework/api/domain.api.php" \
  && ok "DNS 域口令恒定时间比较" || bad "DNS 域口令仍用松散比较"
# 远程下载地址只允许 http/https，且拒绝内网/保留网段（面板转发给节点执行，防 SSRF）
# 纯函数已抽到零依赖 urlguard.php，由 tests/php/url_test.php 直接执行覆盖语义。
grep -Fq "substr(\$host, 1, -1)" "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && ok "urlguard 剥离 IPv6 方括号" || bad "IPv6 URL 仍被方括号误拒"
grep -Fq 'function ep_is_public_http_url' "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && grep -Fq 'FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE' "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && grep -Fq "array('http', 'https')" "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && grep -Fq "require_once __DIR__ . '/lib/urlguard.php'" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "下载地址限定 http(s) 并拒绝内网" || bad "下载地址仍可 SSRF / 读取本地文件"
# Host 头不可信：授权校验与对外链接统一使用过滤后的主机名
grep -Fq 'ep_request_host()' "$ROOT/data/kangle/nodewww/webftp/framework/api/access.api.php" \
  && ok "授权校验使用过滤后的 Host" || bad "授权校验仍直接信任 HTTP_HOST"
grep -Fq "'secure' => is_https()" "$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php" \
  && ok "phpMyAdmin 令牌 Cookie 在 HTTPS 下加 Secure" || bad "phpMyAdmin 令牌 Cookie 缺 Secure"
grep -Fq 'ep_is_public_http_url($arr' "$ROOT/data/kangle/nodewww/webftp/vhost/control/shell.ctl.php" \
  && grep -Fq "ep_is_public_http_url(isset(\$appinfo['url'])" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php" \
  && ok "站点下载与应用安装均校验下载地址" || bad "仍有下载入口未校验地址"
# 公网 A + 私网 AAAA 混合解析必须整体拒绝：AAAA 查询不能被「A 为空」挡住，
# 且所有解析结果统一走 ep_url_ips_are_public() 判定。
grep -Fq 'function ep_url_ips_are_public' "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && grep -Fq "dns_get_record(\$host, DNS_AAAA)" "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && grep -Fq 'return ep_url_ips_are_public($ips);' "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && ok "urlguard 同时校验 A/AAAA 解析结果" || bad "urlguard 仍可能漏检私网 IPv6"
if grep -Fq "empty(\$ips) && function_exists('dns_get_record')" "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php"; then
  bad "AAAA 查询仍被「A 为空」条件挡住"
else
  ok "AAAA 查询不依赖 A 记录为空"
fi
# NAT64 / IPv4-compatible / 6to4 / Teredo 等 IPv6 前缀内嵌 IPv4：
# PHP 的 NO_PRIV/NO_RES 不解析内嵌地址，必须自行提取后按 IPv4 规则复核。
grep -Fq 'function ep_ipv6_embedded_ipv4' "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && grep -Fq '64:ff9b' "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && grep -Fq '2002' "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && grep -Fq 'inet_pton($ip)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && ok "urlguard 复核 IPv6 内嵌 IPv4（防过渡前缀 SSRF）" \
  || bad "IPv6 过渡前缀内嵌私网 IPv4 仍可绕过"
# PHP 模块创建后置钩子必须用真实 doc_root：vhost API 没有 getDocRoot 方法
grep -Fq "isset(\$params['doc_root'])" "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && ok "PHP 模块使用真实站点根目录" || bad "PHP 模块取不到站点根目录"
# nodes.api 不得再调用不存在的 vhostinfo::getLoadInfoSql
if grep -Fq "getLoadInfoSql" "$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php"; then
  bad "nodes.api 仍调用不存在的方法"
else
  ok "nodes.api 已移除不存在的 getLoadInfoSql 调用"
fi

# ── 迁移入口：主机/前缀/账号名校验与直接调用防护 ──────────
has data/kangle/nodewww/webftp/admin/control/migrate.ctl.php '_safeMigrateHost' \
  && ok "迁移目标主机白名单校验" || bad "迁移目标主机未校验"
has data/kangle/nodewww/webftp/admin/control/migrate.ctl.php '_safeMigratePrefix' \
  && ok "迁移账号前缀白名单校验" || bad "迁移账号前缀未校验"
has data/kangle/nodewww/webftp/admin/control/migrate.ctl.php '65535' \
  && ok "迁移端口范围校验" || bad "迁移端口未限制范围"
for fn in migrateWeb migrateComplete; do
  if awk "/public function $fn\\(/,/^[[:space:]]*}/" "$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php" | grep -q '_safeMigrateName'; then
    ok "$fn 直接调用前校验账号名"
  else
    bad "$fn 可绕过账号名校验"
  fi
done

if command -v php >/dev/null 2>&1; then
  if ROOT="$ROOT" php -r '
$d = sys_get_temp_dir() . "/ep-lg-" . getmypid();
@mkdir($d, 0700, true);
$GLOBALS["safe_dir"] = $d . "/";
require getenv("ROOT") . "/data/kangle/nodewww/webftp/framework/login_guard.php";
$_SERVER["REMOTE_ADDR"] = "203.0.113.9";
for ($i = 0; $i < 15; $i++) { ep_login_guard_fail("selftest"); }
$blocked = ep_login_guard_check("selftest") > 0;
ep_login_guard_clear("selftest");
$cleared = ep_login_guard_check("selftest") === 0;
foreach ((array) @glob($d . "/login_guard/*") as $f) { @unlink($f); }
@rmdir($d . "/login_guard"); @rmdir($d);
exit(($blocked && $cleared) ? 0 : 1);
' 2>/dev/null; then
    ok "登录节流：15 次失败锁定 / 成功清除"
  else
    bad "登录节流逻辑异常"
  fi
fi

# ── 凭据注入特殊字符夹具（需要 php）────────────────────
if command -v php >/dev/null 2>&1; then
  PHP_BIN="$(command -v php)"
  export PHP_BIN
  warn() { :; }
  export -f warn 2>/dev/null || true

  # 仅加载注入函数，不执行入口脚本主体
  eval "$(awk '/^inject_secret_php\(\)/{f=1} /^if \[ -n "\$KANGLE_ADMIN_PASSWORD" \]/{f=0} f{print}' \
    "$ROOT/kangle/entrypoint.sh")"

  d="$(mktemp -d)"
  cat >"$d/config.xml" <<'XML'
<config><admin user='admin' password='kangle' admin_ips='127.0.0.1|*'/></config>
XML
  cat >"$d/node.cfg.php" <<'PHP'
<?php
$GLOBALS['node_cfg']['localhost'] = array(
	'passwd' => 'kangle',
	'db_passwd' => 'olddb',
);
PHP

  pw='p&s'"'"'w<d$\x'
  inject_secret kangle "$d/config.xml" "$pw"
  inject_secret admin "$d/node.cfg.php" "$pw"
  inject_secret db "$d/node.cfg.php" 'db&pass'"'"'x'

  if php -l "$d/node.cfg.php" >/dev/null 2>&1; then
    ok "注入后 node.cfg.php 语法有效"
  else
    bad "注入后 node.cfg.php 语法错误"
  fi

  got="$(php -r '$x=simplexml_load_file($argv[1]); echo (string) $x->admin["password"];' "$d/config.xml" 2>/dev/null)"
  [[ "$got" == "$pw" ]] && ok "config.xml 特殊字符口令完整" || bad "config.xml 口令被破坏: [$got]"

  got="$(php -r 'include $argv[1]; $c=$GLOBALS["node_cfg"]["localhost"]; echo $c["passwd"] . "|" . $c["db_passwd"];' "$d/node.cfg.php" 2>/dev/null)"
  [[ "$got" == "$pw|db&pass'x" ]] && ok "node.cfg.php admin/db 口令各自正确" || bad "node.cfg.php 口令错误: [$got]"

  rm -rf "$d"
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过注入夹具\n'
fi

# ── 面板/引擎管理口令：弱口令/缺失不得裸奔 ────────────────
ENTRY="$ROOT/kangle/entrypoint.sh"
grep -Fq 'resolve_panel_admin_password' "$ENTRY" \
  && ok "入口脚本对弱/缺失口令生成随机值" || bad "入口脚本会把公开弱口令直接注入 3311"
grep -Fq 'if [ -z "$KANGLE_ADMIN_PASSWORD" ]' "$ENTRY" \
  && ok "入口脚本覆盖变量缺失（老部署升级）场景" || bad "变量缺失时 3311 仍用配置内默认口令"
grep -Fq 'umask 077' "$ENTRY" \
  && ok "持久化口令文件按 0600 创建" || bad "持久化口令文件权限未收敛"
if grep -Fq 'KANGLE_ADMIN_PASSWORD=kangle' "$ROOT/.env.example"; then
  bad ".env.example 仍内置公开默认口令 kangle"
else
  ok ".env.example 不再内置公开默认口令"
fi

# ── 站点计划任务：XML 属性注入（runas 越权）防护 ─────────
for pat in 'validCronField' 'skip invalid cron row'; do
  grep -Fq "$pat" "$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php" \
    && ok "cron.api 含: $pat" || bad "cron.api 缺: $pat"
done
grep -Fq "xmlencode', array(strval(\$vhost))" "$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php" \
  && ok "cron 渲染转义 vhost 属性" || bad "cron 渲染未转义 vhost"
if grep -Fq "' runas=\\'' . \$vhost" "$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php"; then
  bad "cron time 属性仍直接拼接未经校验/转义的输入"
else
  ok "cron time 属性不再直接拼接原始输入"
fi

# ── PHP 8：defined() 必须传常量名字符串 ─────────────────
grep -Fq "defined('MODULE_DIR')" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "modlist 的 defined 使用字符串常量名" || bad "modlist 仍传裸常量（PHP 8 致命）"
if grep -Fq 'defined(MODULE_DIR)' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"; then
  bad "runtime 仍存在 defined(裸常量)"
else
  ok "runtime 无 defined(裸常量)"
fi
grep -Fq "defined('DAO_SQLITE_DRIVER')" "$ROOT/data/kangle/nodewww/webftp/framework/dao.php" \
  && ok "DAO now() 的 defined 使用字符串常量名" || bad "DAO now() 仍传裸常量"
if grep -Fq 'defined(DAO_MYSQL_DRIVER)' "$ROOT/data/kangle/nodewww/webftp/framework/dao.php"; then
  bad "DAO 仍存在 defined(裸常量)"
else
  ok "DAO 无 defined(裸常量)"
fi

# ── 管理端 ACL / 站点入口 / 应用安装校验 ────────────────
grep -Fq 'validIpOrCidr' "$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php" \
  && ok "封禁 IP 校验 IP/CIDR" || bad "封禁 IP 未校验格式"
grep -Fq "ep_request_str('c', '', null, false)" "$ROOT/data/kangle/nodewww/webftp/vhost/index.php" \
  && ok "站点入口对 c/a 做标量兜底" || bad "站点入口直接读取 c/a"
# 应用安装接口已由 XML 改为 JSON：转义责任交给 json_encode，注入面从
# 「拼 XML 属性」变成「JSON 字段」，因此校验点改为「无 XML 组装 + 走 JSON 输出」。
grep -Fq 'xmlAttr' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php" \
  && bad "应用安装接口仍拼 XML 属性" || true
grep -Fq 'private function exitJson' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php" \
  && grep -Fq "path_has_traversal" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php" \
  && ok "应用安装按段拒绝 .. 穿越且输出经 json_encode 转义（不误伤 .../..x）" \
  || bad "应用安装输出/目录校验缺失"

# ── WHM API：迁移文件路径 / 密码字段 / PHP 8 count(false) ──────
WHM_CTL="$ROOT/data/kangle/nodewww/webftp/api/control/whm.ctl.php"
grep -Fq 'whm_safe_vhost_name' "$WHM_CTL" \
  && ok "whm.ctl 迁移站点名走白名单" || bad "whm.ctl 迁移站点名未校验"
grep -Fq "basename(str_replace('\\\\', '/', ep_request_str('f')))" "$WHM_CTL" \
  && ok "whm.ctl migrate_down 折叠路径" || bad "whm.ctl migrate_down 可直接穿越"
grep -Fq "unset(\$vh['gid'])" "$WHM_CTL" \
  && ok "whm.ctl getVh 隐藏 gid" || bad "whm.ctl getVh 未隐藏 gid（笔误 unset row）"
grep -Fq "empty(\$_REQUEST['showpasswd'])" "$WHM_CTL" \
  && ok "whm.ctl showpasswd 走 empty 兜底" || bad "whm.ctl showpasswd 直接取下标"
if grep -Fq 'count($vhs) < 0' "$WHM_CTL" || grep -Fq 'count($products) < 0' "$WHM_CTL"; then
  bad "whm.ctl 仍有 count(false)（PHP 8 致命）"
else
  ok "whm.ctl 无 count(false) 写法"
fi
# 代理转发：请求键名可用 %26 注入额外参数，数组值会让 urlencode() 在 PHP 8 抛 TypeError
grep -Fq '!preg_match('"'"'/^[A-Za-z0-9_.\-]+$/'"'"', $name)' "$WHM_CTL" \
  && grep -Fq '!is_scalar($value)' "$WHM_CTL" \
  && ok "whm proxy 转发过滤参数名与数组值" || bad "whm proxy 未过滤参数名/数组值"
grep -Fq '!is_scalar($value)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
  && ok "WhmCall 参数统一降级非标量" || bad "WhmCall 仍可能把数组送进 urlencode"

# ── 站点 IP 黑名单：IP/CIDR 校验与过期时间 ────────────────
BANIP_CTL="$ROOT/data/kangle/nodewww/webftp/vhost/control/banip.ctl.php"
grep -Fq 'if (!$this->checkIp($ip))' "$BANIP_CTL" \
  && ok "banip 入库前校验 IP/CIDR" || bad "banip 未校验 IP 格式"
grep -Fq 'FILTER_FLAG_IPV6' "$BANIP_CTL" \
  && ok "banip checkIp 支持 IPv6/CIDR" || bad "banip checkIp 不支持 IPv6/CIDR"
grep -Fq '0 < $expire ? $expire : 0' "$BANIP_CTL" \
  && ok "banip 永久封禁过期时间归一为 0" || bad "banip 过期时间仍可能为负"

# ── 控制器会话 / 输出健壮性 ──────────────────────────────
grep -Fq "!empty(\$_SESSION['setup_wizard'])" "$ROOT/data/kangle/nodewww/webftp/admin/control/index.ctl.php" \
  && ok "安装向导状态读取不告警" || bad "安装向导状态可能未定义就读取"
# 节点状态接口已由 XML 改为 JSON：注入面从「拼 XML 属性」变成 json_encode，
# 因此校验点改为「没有任何 XML 组装残留，且节点名经过 json_encode 输出」。
NODES_CTL="$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php"
if grep -Fq 'text/xml' "$NODES_CTL" || grep -Fq 'ENT_XML1' "$NODES_CTL"; then
  bad "节点检测接口仍拼 XML 响应"
elif grep -Fq "'node' => \$node," "$NODES_CTL" \
  && grep -Fq "'Content-Type: application/json; charset=utf-8'" "$NODES_CTL"; then
  ok "节点检测接口返回 JSON，节点名由 json_encode 转义"
else
  bad "节点检测接口未按 JSON 返回节点名"
fi
if grep -Fq 'function whm_xml_escape' "$ROOT/data/kangle/nodewww/webftp/api/index.php" \
  && grep -Fq 'whm_xml_escape($ret)' "$ROOT/data/kangle/nodewww/webftp/api/index.php" \
  && grep -Fq 'whm_xml_tag($k)' "$ROOT/data/kangle/nodewww/webftp/api/index.php"; then
  ok "节点 API XML 输出做文本转义与标签名收敛"
else
  bad "节点 API XML 输出仍可能被 & < 等字符破坏"
fi
if grep -Fq "\$quota = \$_SESSION['quota'][\$vhost];" "$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php"; then
  bad "用户首页仍直接读取未定义的 quota 会话键"
else
  ok "用户首页 quota 读取有兜底"
fi
grep -Fq "ep_vhost_user(\$vhost)" "$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php" \
  && ok "用户布局对会话缺失有回落" || bad "用户布局会话缺失会告警"

# ── 模板元素 ID 唯一性 ──────────────────────────────────
# 帮助说明已改由弹层展示，页面顶部不再需要这个永远不显示内容的 #msg 块
if [[ "$(grep -c "id='msg'" "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/antisql/antisqlfrom.html" 2>/dev/null || true)" -ne 0 ]]; then
  bad "防 SQL 注入页仍残留失效的 #msg 块"
else
  ok "防 SQL 注入页已移除失效的 #msg 块"
fi
if [[ "$(grep -c "id='passwd'" "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/shell/index.html" 2>/dev/null || true)" -ne 0 ]]; then
  bad "备份页仍存在重复 #passwd"
else
  ok "备份页数据库密码输入无重复 ID"
fi

# ── 管理聚合首页（仪表盘）─────────────────────────────────
has data/kangle/nodewww/webftp/admin/control/index.ctl.php "'vhost_count'" \
  && ok "首页聚合站点总数" || bad "首页未聚合站点总数"
has data/kangle/nodewww/webftp/admin/control/index.ctl.php "'cdn_nodes'" \
  && ok "首页聚合 CDN 节点数" || bad "首页未聚合 CDN 节点数"
has data/kangle/nodewww/webftp/admin/view/default/main.html 'ep-dash-grid' \
  && ok "首页使用聚合双栏布局" || bad "首页未使用聚合布局"
has data/kangle/nodewww/webftp/admin/view/default/main.html 'id="dns-status"' \
  && grep -Fq "id=\"node-status\"" "$ROOT/data/kangle/nodewww/webftp/admin/view/default/main.html" \
  && ok "DNS 与服务状态分容器展示" || bad "DNS/服务状态仍共用一个容器"
if [[ "$(grep -c 'id="version_note"' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/main.html" 2>/dev/null || true)" -gt 0 ]]; then
  bad "首页仍存在重复 version_note 元素"
else
  ok "首页无重复元素 ID"
fi
has data/kangle/nodewww/webftp/admin/view/default/main.html 'quick-action-grid' \
  && ok "首页提供快捷操作入口" || bad "首页缺少快捷操作"

# ── 后台链接与方法名一致性 ──────────────────────────────
if grep -rq 'a=slavesPageList' "$ROOT/data/kangle/nodewww/webftp/admin/view/default" 2>/dev/null; then
  bad "从节点分页链接指向不存在的方法 slavesPageList"
else
  grep -Fq 'a=slavePageList' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/slave/pagelist.html" \
    && ok "从节点分页链接指向 slavePageList" || bad "从节点分页链接缺失"
fi
has data/kangle/nodewww/webftp/admin/view/default/dnsdomain/from.html "a=domainAdd" \
  && ok "DNS 域名表单动作与控制器一致" || bad "DNS 域名表单提交到不存在的动作"
has data/kangle/nodewww/webftp/admin/view/default/dnsdomain/from.html "name='domain'" \
  && ok "DNS 域名表单字段与控制器一致" || bad "DNS 域名表单字段名不匹配"

# ── 一键批量黑名单 / 白名单 ──────────────────────────────
grep -Fq 'function addBanipBatch' "$BANIP_CTL" \
  && ok "黑名单支持一键批量导入" || bad "黑名单缺少批量导入"
grep -Fq '单次最多导入 500 条' "$BANIP_CTL" \
  && ok "批量导入有条数上限" || bad "批量导入无上限保护"
grep -Fq '新增规则后必须让 kangle 重新加载 access 链' "$BANIP_CTL" \
  && ok "新增黑名单后立即重载 kangle" || bad "新增黑名单不重载，规则可能不生效"
grep -Fq 'banip_batch' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/js/banip.js" \
  && grep -Fq 'ip_batch' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/banip/addFrom.html" \
  && ok "黑名单批量导入按钮已接线" || bad "黑名单批量导入按钮未接线"
WL_CTL="$ROOT/data/kangle/nodewww/webftp/vhost/control/whitelist.ctl.php"
grep -Fq 'function addBanipBatch' "$WL_CTL" \
  && ok "白名单支持一键批量导入" || bad "白名单缺少批量导入"
grep -Fq '0 < $expire ? $expire : 0' "$WL_CTL" \
  && ok "白名单过期时间归一为 0" || bad "白名单负 life_time 仍会写入"
grep -Fq 'wl_ip_batch' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/js/whitelist.js" \
  && grep -Fq 'wl_ip_batch' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/whitelist/addFrom.html" \
  && ok "白名单批量导入按钮已接线" || bad "白名单批量导入按钮未接线"

# ── PHP 8：count(false) 致命错误 ──────────────────────────
if grep -rEq 'count\(\$[A-Za-z_]+\) < 0' "$ROOT/data/kangle/nodewww/webftp"; then
  bad "仍存在 count(...) < 0（返回 false 时 PHP 8 抛 TypeError）"
else
  ok "无 count(...) < 0 写法"
fi
grep -Fq 'if ($out === false || count($out) === 0) {' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "bind getDnsKey 失败分支不再 count(false)" || bad "bind getDnsKey 仍可能 count(false)"
grep -Fq 'if (!is_array($vhosts) || count($vhosts) === 0) {' "$ROOT/data/kangle/nodewww/webftp/admin/control/product.ctl.php" \
  && ok "产品重建设置空列表兜底" || bad "产品重建未判空列表"

# ── 文件管理：压缩 / 解压 / 分片上传 ─────────────────────
FM_API="$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php"
grep -Fq '$tmpOut' "$FM_API" && grep -Fq 'rename($tmpOut, $target)' "$FM_API" \
  && ok "分片上传先合并临时文件再原子替换" || bad "分片上传仍直接截断目标文件"
if grep -Fq "fopen(\$target, 'wb')" "$FM_API"; then
  bad "分片上传仍直接 fopen 目标（失败会留下半截文件）"
else
  ok "分片上传不再直接写目标"
fi
grep -Fq '分片数量过多' "$FM_API" \
  && ok "分片数量有上限保护" || bad "分片数量无上限"
grep -Fq '同名压缩包已存在' "$FM_API" \
  && ok "打包拒绝追加到已存在归档" || bad "打包可能把内容并进旧归档"
grep -Fq '!is_string($clean)' "$FM_API" \
  && ok "打包名清洗处理 preg_replace 返回 null" || bad "打包名非 UTF-8 时可能写出 .zip"
grep -Fq 'randToken' "$FM_API" && grep -Fq "'/.ep_extract_' . \$this->randToken()" "$FM_API" \
  && ok "解压临时目录使用随机名并 mkdir 占位" || bad "解压临时目录名可预测/未占位"
if grep -Fq 'md5($src . microtime(true))' "$FM_API"; then
  bad "解压临时目录仍用可预测 md5 命名"
else
  ok "解压临时目录不再可预测"
fi

# 递归删除/复制不得跟随符号链接（root 下可清空 /etc）
WEBFTP_LIB="$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php"
grep -Fq 'if (is_link($file)) {' "$WEBFTP_LIB" \
  && ok "myrmdir 先判符号链接" || bad "myrmdir 仍跟随符号链接"
grep -Fq 'if (is_link($src_file)) {' "$WEBFTP_LIB" \
  && ok "mycopydir 跳过符号链接" || bad "mycopydir 仍跟随符号链接"
grep -Fq 'if (!myrmdir($file, $count))' "$WEBFTP_LIB" \
  && ok "myrmdir 向上传播子目录删除失败" || bad "myrmdir 子目录失败仍返回成功"
grep -Fq 'if (!mycopydir($src_file, $dst_dir, $count))' "$WEBFTP_LIB" \
  && ok "mycopydir 向上传播子目录复制失败" || bad "mycopydir 子目录失败仍返回成功"
grep -Fq '请检查目标目录权限与磁盘空间' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "站点端复制/剪切失败会明确提示" || bad "站点端复制失败仍只显示成功数"
grep -Fq '只复制了一部分' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "后台复制失败会清理半成品目录" || bad "后台复制失败残留部分目录"
grep -Fq '失败:' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "站点端删除失败会明确提示" || bad "站点端删除失败仍只显示成功数"

grep -Fq '文件信息读取失败，可能已被移动或删除' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "下载前校验 filesize，竞态删除不再发出错误 Content-Length" \
  || bad "filesize(false) 仍参与下载范围计算"

# 编辑器读取必须限长：filesize 与读取之间文件可被站点用户写大，root 读入内存会 OOM
grep -Fq 'file_get_contents($path, false, null, 0, self::MAX_READ + 1)' "$FM_API" \
  && ok "文本读取按 MAX_READ 限长，竞态增长不再读入内存" \
  || bad "文本读取仍无长度上限"
grep -Fq 'strlen($content) > self::MAX_READ' "$FM_API" \
  && ok "读取后复核实际长度超限" || bad "限长读取缺少超限判定"

# 恢复站点：whmshell 失败返回 false，直接 ->get() 在 PHP 8 致命并跳过后续站点
RESTORE_API="$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php"
grep -Fq 'returned no result' "$RESTORE_API" \
  && ok "站点恢复校验 whmshell 返回值，失败计失败而非致命" \
  || bad "whmshell 返回 false 仍直接调用 ->get()"

# 独立整库备份的 mysqli 连接必须带上 db_port，与 PDO 分支同口径
BACKUP_API="$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php"
grep -Fq "mysqli_connect(\$this->db_host, \$this->db_user, \$this->db_passwd, '', \$db_port)" "$BACKUP_API" \
  && ok "独立整库备份按 db_port 连接数据库" || bad "mysqli_connect 仍忽略 db_port"
grep -Fq 'mysqli_connect_error()' "$BACKUP_API" \
  && ok "数据库连接失败会输出真实原因" || bad "数据库连接失败原因被吞掉"

# 可选参数不得声明在必填参数之前（PHP 8 弃用，且调用语义易漂移）
if grep -Fq 'private function insert_flow($vhs = array(), $hour' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php"; then
  bad "insert_flow 可选参数位于必填参数之前"
else
  ok "insert_flow 参数顺序符合 PHP 8 要求"
fi

# 同一类问题：shell.api 与 DAO 基类的可选参数排在必填参数之前（PHP 8 弃用）
SHELL_API="$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php"
grep -Fq 'function sync_localhost_flow($db_name, $db_name2, $prefix, $revers = 0)' "$SHELL_API" \
  && ok "sync_localhost_flow 参数顺序符合 PHP 8 要求" \
  || bad "sync_localhost_flow 仍存在可选参数在必填参数之前"
grep -Fq 'function insert_flow($lines, $hour, $day, $month, $db_name)' "$SHELL_API" \
  && ok "shell.insert_flow 参数顺序符合 PHP 8 要求" \
  || bad "shell.insert_flow 仍存在可选参数在必填参数之前"
grep -Fq "function execute(\$host, \$dbname, \$sql, \$type = 'result')" "$ROOT/data/kangle/nodewww/webftp/framework/dao.php" \
  && ok "DAO::execute 参数顺序符合 PHP 8 要求" \
  || bad "DAO::execute 仍存在可选参数在必填参数之前"

# 站点应用安装/查询：makeWhm / call 失败时不得直接解引用 bool（PHP 8 致命）
WEBAPP_CTL="$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php"
grep -Fq 'if (!$whm) {' "$WEBAPP_CTL" \
  && ok "webapp 控制器校验 makeWhm 返回值" || bad "makeWhm 返回 false 仍直接调用"
grep -Fq '$code = $result ? intval($result->getCode()) : 500;' "$WEBAPP_CTL" \
  && ok "下载查询在 call 失败时不再解引用结果" || bad "call 返回 false 仍调用 getCode()"
grep -Fq "ep_request_str('appid')" "$WEBAPP_CTL" \
  && ok "应用安装/查询参数走请求层，数组入参不再告警" || bad "appid 仍直接 strval(\$_REQUEST)"

# 应用安装的「域名是否解析到本节点」校验：IPv6 节点、AAAA-only 域名、多 IP 节点
# 都不能用 gethostbyname() 的单值相等来判定（失败时它会原样返回输入）。
RUNTIME_PHP="$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"
grep -Fq 'function ep_resolve_host_ips' "$RUNTIME_PHP" \
  && grep -Fq 'function ep_host_ips_match' "$RUNTIME_PHP" \
  && grep -Fq 'DNS_AAAA' "$RUNTIME_PHP" \
  && grep -Fq 'inet_pton($ip)' "$RUNTIME_PHP" \
  && ok "runtime 提供 A+AAAA 解析集合与 IP 求交" || bad "缺少域名/IP 集合解析辅助"
grep -Fq 'ep_host_ips_match($node_host, $domain)' "$WEBAPP_CTL" \
  && ! grep -Fq 'gethostbyname($domain) != $node_ip' "$WEBAPP_CTL" \
  && ok "应用安装域名校验按 IP 集合求交（IPv6/多 IP 不误判）" || bad "webapp 仍用 gethostbyname 单值比较"
grep -Fq 'ep_resolve_host_ips($request_host)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/domain.ctl.php" \
  && ok "域名页服务器 IP 提示支持 IPv6/方括号 Host" || bad "domain 页仍把 Host 原样当 IP 展示"

# 拼接固定端口（3311/3313/4413）前必须剥离 Host 自带的面板端口，
# 否则 host:3312 会被拼成 host:3312:3313 的非法地址。
grep -Fq 'function ep_request_hostname' "$RUNTIME_PHP" \
  && grep -Fq 'ep_request_hostname()' "$ROOT/data/kangle/nodewww/webftp/admin/index.php" \
  && grep -Fq 'ep_request_hostname()' "$ROOT/data/kangle/nodewww/webftp/admin/control/index.ctl.php" \
  && grep -Fq 'ep_request_hostname()' "$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php" \
  && ok "面板端口链接先剥离 Host 端口，避免 :3312:3313" || bad "固定端口链接仍拼接带端口的 Host"
if command -v php >/dev/null 2>&1; then
  out=$(php -r '
    define("SYS_ROOT", $argv[1] . "/framework");
    $_SERVER["SERVER_NAME"] = "localhost";
    require $argv[1] . "/framework/runtime.php";
    $ok = ep_host_ips_match("::1", "[::1]:443")
      && ep_host_ips_match("127.0.0.1", "localhost:80")
      && !ep_host_ips_match("127.0.0.2", "localhost")
      && ep_resolve_host_ips("[::1]:8080") === array("::1");
    $_SERVER["HTTP_HOST"] = "example.com:3312";
    $ok = $ok && ep_request_hostname() === "example.com";
    $_SERVER["HTTP_HOST"] = "[::1]:3312";
    $ok = $ok && ep_request_hostname() === "[::1]";
    echo $ok ? "ok" : "no";
  ' "$ROOT/data/kangle/nodewww/webftp" 2>/dev/null)
  [ "$out" = ok ] \
    && ok "IP 集合求交 + 面板端口剥离实测通过" \
    || bad "ep_host_ips_match/ep_request_hostname 实测结果不符（得到: ${out:-空}）"
fi

# 节点操作：makeWhm() 缺配置返回 false，不得直接 ->call()；call() 失败不得 ->getAll()
NODES_API="$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php"
grep -Fq '重启请求变 500' "$NODES_API" \
  && ok "节点重启校验 makeWhm 返回值" || bad "reboot 仍直接调用 makeWhm 结果"
grep -Fq '同 reboot()' "$NODES_API" \
  && ok "节点初始化校验 makeWhm 返回值" || bad "init 仍直接调用 makeWhm 结果"
grep -Fq '迁移流程中断且前端只得到空的 500' "$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php" \
  && ok "迁移取模板校验 call 返回值" || bad "list_gtvh 失败仍 ->getAll()"
grep -Fq '代理接口直接 500' "$ROOT/data/kangle/nodewww/webftp/api/control/whm.ctl.php" \
  && ok "WHM 代理校验 makeWhm 返回值" || bad "proxy_call 仍直接调用 makeWhm 结果"
grep -Fq 'if (!$db) {' "$NODES_API" \
  && ok "删除测试库前校验数据库连接" || bad "delMysqlTestDatabase 仍直接解引用 false"
if grep -Fq "call(\$whmCall, 'info')" "$NODES_API"; then
  bad "节点信息请求仍把 info 当作超时秒数"
else
  ok "节点信息请求使用数值超时"
fi
grep -Fq 'if (!$db) {' "$WHM_CTL" \
  && ok "WHM 数据库用量查询校验连接结果" || bad "getDbUsed 仍直接解引用 false"
if grep -Fq 'whm_return2(500)' "$WHM_CTL"; then
  bad "migrate_complete 仍把整数当 WhmResult 解引用"
else
  ok "migrate_complete 参数错误直接返回 500"
fi
grep -Fq '$v = array();' "$WHM_CTL" \
  && ok "空站点列表返回空 JSON 数组" || bad "list_vhost 仍读取未初始化变量"
grep -Fq "exit('数据库连接失败，请稍后重试');" "$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php" \
  && ok "站点刷新数据库用量前校验连接结果" || bad "refreshDbUsed 仍直接解引用 false"
# WHM 返回值可能是 false（连接失败）或 null（XML 解析失败），两者都不能解引用
MIGRATE_CTL="$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php"
if grep -Fq 'if ($result === false)' "$MIGRATE_CTL"; then
  bad "迁移控制器仍只判 false，null 会解引用致命"
else
  ok "迁移控制器对 callWhm 结果统一 is_object 判空"
fi
grep -Fq '远端返回数据不完整' "$MIGRATE_CTL" \
  && ok "迁移站点数据缺失时中止" || bad "迁移站点数据缺失仍继续建站"
grep -Fq '!is_object($whmResult)' "$WHM_CTL" \
  && ok "whm_return2 兼容 null 结果" || bad "whm_return2 仍把 null 当对象解引用"
grep -Fq '!is_object($result)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/shell.ctl.php" \
  && ok "站点 shell 查询兼容 null 结果" || bad "站点 shell 查询仍只判 false"
# 所有 apicall('nodes','makeWhm') 的结果都必须先判空（构造函数赋值除外；
# nodes.ctl.php 的调用已在外层做 isset + is_array 校验，单独排除）。
mk_unguarded=""
while IFS= read -r f; do
  case "$f" in */admin/control/nodes.ctl.php) continue ;; esac
  while IFS=: read -r ln _; do
    blk=$(awk -v s="$ln" 'NR>=s && NR<=s+9' "$f")
    case "$blk" in
      *'$this->whm ='*) continue ;;
    esac
    case "$blk" in
      *'if (!$whm) {'*) ;;
      *)
        # 不用 `printf | grep -q`：脚本开了 pipefail，grep 命中后提前退出会
        # 让 printf 收到 SIGPIPE（141），整条管道判为失败，产生随机误报。
        mk_unguarded="$mk_unguarded $f:$ln"
        ;;
    esac
  done < <(grep -nF "apicall('nodes', 'makeWhm'" "$f" 2>/dev/null)
done < <(find "$ROOT/data/kangle/nodewww/webftp" -type f -name '*.php')
if [ -n "$mk_unguarded" ]; then
  bad "makeWhm 结果未判空:$mk_unguarded"
else
  ok "makeWhm 结果统一判空"
fi
# DAO 查询失败（返回 false）不能被 count()/下标直接消费
VD="$ROOT/data/kangle/nodewww/webftp/framework/dao/vhost.dao.php"
grep -Fq 'if (!is_array($dbs) || !is_array($uses))' "$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php" \
  && ok "库配额巡检校验 DAO 结果" || bad "库配额巡检仍 count(false)"
grep -Fq "\$fields = array('name', 'db_name', 'db_quota', 'status')" "$VD" \
  && ! grep -Fq '$fieids =' "$VD" \
  && ok "getListvhost 字段变量拼写正确" || bad "getListvhost 仍读取未定义 \$fields"
grep -Fq "is_array(\$result) && 0 < intval(\$result['expire_time2'])" "$VD" \
  && ok "续费读取站点到期时间前判空" || bad "续费仍对 false 取下标"
grep -Fq '`expire_time2` > 0 AND `expire_time2` <' "$VD" \
  && ok "到期关停按 unix 时间戳比较" || bad "到期关停仍用 NOW() 与整数比较"
grep -Fq '$count = (is_array($ret) && isset($ret' "$ROOT/data/kangle/nodewww/webftp/framework/dao.php" \
  && ok "分页总数查询失败回退 0" || bad "selectPage 仍直接取 count 下标"
grep -Fq "intval(\$result['count']) : 0" "$ROOT/data/kangle/nodewww/webftp/framework/dao/cron.dao.php" \
  && ok "计划任务计数查询失败回退 0" || bad "cron getCount 仍直接取下标"

if command -v php >/dev/null 2>&1; then
  d=$(mktemp -d 2>/dev/null)
  if [[ -n "$d" && -d "$d" ]]; then
    mkdir -p "$d/site/sub" "$d/victim"
    echo keep > "$d/victim/keep.txt"
    ln -s "$d/victim" "$d/site/sub/evil"
    php -r 'require $argv[1]; $c=0; myrmdir($argv[2], $c);' "$WEBFTP_LIB" "$d/site" >/dev/null 2>&1
    if [[ -f "$d/victim/keep.txt" && ! -e "$d/site" ]]; then
      ok "myrmdir 删除时不清空符号链接目标"
    else
      bad "myrmdir 跟随符号链接清空了目标"
    fi

    mkdir -p "$d/src2" "$d/dst2"
    echo secret > "$d/secret.txt"
    ln -s "$d/secret.txt" "$d/src2/leak"
    php -r 'require $argv[1]; $c=0; mycopydir($argv[2], $argv[3], $c);' "$WEBFTP_LIB" "$d/src2" "$d/dst2" >/dev/null 2>&1
    if [[ ! -e "$d/dst2/leak" ]]; then
      ok "mycopydir 不复制符号链接目标"
    else
      bad "mycopydir 复制了符号链接目标"
    fi
    rm -rf "$d"
  fi
fi

# ── 分页与排序健壮性 ────────────────────────────────────
# count 必须按引用回传，否则列表页总数恒为 0（页码永远 0/0）
grep -Fq 'recordPageList($page, $page_count, &$count' "$ROOT/data/kangle/nodewww/webftp/framework/dao/records.dao.php" \
  && ok "记录分页 count 按引用回传" || bad "记录分页 count 未回传，总数恒为 0"
grep -Fq 'slavePageList($page, $page_count, &$count' "$ROOT/data/kangle/nodewww/webftp/framework/dao/slaves.dao.php" \
  && ok "从服务器分页 count 按引用回传" || bad "从服务器分页 count 未回传，总数恒为 0"
# 排序字段来自请求参数时必须走白名单，否则空标识符导致整条 SQL 语法错误
grep -Fq 'isset($this->MAP_ARR[$order_field])' "$ROOT/data/kangle/nodewww/webftp/framework/dao.php" \
  && ok "分页排序字段走映射白名单" || bad "分页排序字段未白名单校验"
grep -Fq 'if ($page < 1)' "$ROOT/data/kangle/nodewww/webftp/framework/dao.php" \
  && ok "分页偏移下限已夹紧" || bad "分页偏移可能为负"
# 控制器排序参数名必须与模板一致（历史 roder 拼写从未被提交）
if grep -Fq "\$_REQUEST['roder']" "$ROOT/data/kangle/nodewww/webftp/admin/control/record.ctl.php"; then
  bad "记录列表仍读取拼错的 roder 参数"
else
  grep -Fq "\$_REQUEST['order']" "$ROOT/data/kangle/nodewww/webftp/admin/control/record.ctl.php" \
    && ok "记录列表排序参数与模板一致" || bad "记录列表排序参数缺失"
fi

# 流量页空数据 / 缺失参数不得触发告警
grep -Fq "isset(\$flows[0]['t'])" "$ROOT/data/kangle/nodewww/webftp/admin/control/flow.ctl.php" \
  && ok "流量排行空结果不读取未定义偏移" || bad "流量排行空结果仍访问 \$flows[0]"
# 模板 form 的 value='{{$count}}' 必须有对应 assign，否则查询条数输入框恒为空
grep -Fq "assign('count', \$count)" "$ROOT/data/kangle/nodewww/webftp/admin/control/flow.ctl.php" \
  && ok "流量排行页回填查询条数" || bad "模板读取 \$count 但控制器未赋值"
has data/kangle/nodewww/webftp/vhost/control/flow.ctl.php '$t_type = filterParam' \
  && ok "站点流量参数已做标量过滤" || bad "站点流量参数仍直接读 \$_REQUEST"

# DNS 解析页：查询入口已下线（domain_dig 没有任何调用方），前端只保留删除动作。
# 后端 domainDig 作为只读接口保留，参数按对象编码由调用方负责。
RECORD_JS="$ROOT/data/kangle/nodewww/webftp/admin/view/default/scripts/record.js"
if grep -Fq 'function domain_dig' "$RECORD_JS"; then
  bad "无入口的 DNS 解析查询函数又回来了"
else
  ok "DNS 解析查询前端已随入口下线"
fi
grep -Fq 'function record_del(' "$RECORD_JS" \
  && ok "DNS 解析列表保留删除动作" || bad "DNS 解析列表删除动作缺失"
grep -Fq "filterParam(isset(\$_REQUEST['domain'])" "$ROOT/data/kangle/nodewww/webftp/admin/control/record.ctl.php" \
  && ok "DNS 记录增删参数已做标量过滤" || bad "DNS 记录参数仍直接读 \$_REQUEST"

# 真实运行 DAO::selectPage：非法排序字段不得拼出 ORDER BY，分页参数兜底
if command -v php >/dev/null 2>&1; then
  out=$(php -r '
    require $argv[1];
    class TDAO extends DAO {
      public $last = "";
      public function __construct() {
        $this->MAP_ARR = array("id" => "id", "name" => "name");
        $this->_TABLE = "t";
      }
      protected function executex($sql, $type = "result") {
        $this->last = $sql;
        return ($type === "row") ? array("count" => 0) : array();
      }
      public function go($order, $page, $pc, &$c) {
        return $this->selectPage(array("id"), "", $order, false, $page, $pc, $c);
      }
    }
    $t = new TDAO();
    $c = 0;
    $t->go("bad` ORDER BY x", 0, 0, $c);
    $s1 = $t->last;
    $t->go(array("x"), 0, 0, $c);
    $s2 = $t->last;
    $t->go("name", 1, 20, $c);
    $s3 = $t->last;
    $ok = (strpos($s1, "ORDER BY") === false) && (strpos($s1, "LIMIT 0,1") !== false)
       && (strpos($s2, "ORDER BY") === false) && (strpos($s2, "LIMIT 0,1") !== false)
       && (strpos($s3, "ORDER BY `name`") !== false) && (strpos($s3, "LIMIT 0,20") !== false);
    echo $ok ? "OK" : ("BAD s1=[" . $s1 . "] s2=[" . $s2 . "] s3=[" . $s3 . "]");
  ' "$ROOT/data/kangle/nodewww/webftp/framework/dao.php" 2>&1)
  if [[ "$out" == "OK" ]]; then
    ok "selectPage 拒绝非法排序并夹紧分页"
  else
    bad "selectPage 分页/排序兜底失败：$out"
  fi
fi

# ── 列表渲染与在线编辑的实用性 / 适配性 ─────────────────
WEBFTP_LIB_PHP="$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php"
grep -Fq "\$file_type = 'unknown';" "$WEBFTP_LIB_PHP" \
  && ok "文件类型识别初始化默认值" || bad "文件类型识别仍读取未定义变量"
grep -Fq 'if ($info === false) {' "$WEBFTP_LIB_PHP" \
  && ok "目录列举对 stat 失败做兜底" || bad "目录列举仍直接使用 stat 结果"
WEBFTP_CTL="$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php"
grep -Fq 'pathinfo($reqfile, PATHINFO_EXTENSION)' "$WEBFTP_CTL" \
  && ok "在线编辑扩展名解析不再依赖 strrpos" || bad "在线编辑扩展名解析仍脆弱"
grep -Fq 'if ($size > self::MAX_EDIT)' "$WEBFTP_CTL" \
  && ok "在线编辑限制单文件体积" || bad "在线编辑未限制文件体积"
if grep -Fq 'fread($fp, filesize($file))' "$WEBFTP_CTL"; then
  bad "在线编辑仍可能 fread(0) 致命错误"
else
  grep -Fq '$size > 0' "$WEBFTP_CTL" && ok "在线编辑空文件不再 fread(0)" || bad "在线编辑空文件分支缺失"
fi
WEBFTP_JS="$ROOT/data/kangle/nodewww/webftp/vhost/view/default/webftp/utils.js"
grep -Fq "ep_post_json('?c=webftp&a=compress', {password: password" "$WEBFTP_JS" \
  && grep -Fq "ep_post_json('?c=webftp&a=decompress', {password: password" "$WEBFTP_JS" \
  && ok "压缩/解压口令经 POST 编码提交" || bad "压缩/解压口令未编码"
if grep -Fq "addunzipfile(\\'" "$WEBFTP_JS"; then
  bad "解压文件名仍拼入内联脚本"
else
  grep -Fq 'unzip_target' "$WEBFTP_JS" && ok "解压文件名通过变量传递" || bad "解压文件名传递方式未加固"
fi
grep -Fq 'rename_target' "$WEBFTP_JS" \
  && ok "重命名文件名通过变量传递" || bad "重命名字符串拼接未加固"
grep -Fq '&filename=" + encodeURIComponent(filename)' "$WEBFTP_JS" \
  && ok "在线编辑保存文件名已编码" || bad "在线编辑保存文件名未编码"

# getfileicon 真实运行：未知扩展名不得告警且返回 unknown
if command -v php >/dev/null 2>&1; then
  fout=$(php -d error_reporting=E_ALL -d display_errors=1 -r '
    require $argv[1];
    echo getfileicon("a.php") . "|" . getfileicon("a.zip") . "|" . getfileicon("README") . "|" . getfileicon("a.PNG");
  ' "$WEBFTP_LIB_PHP" 2>&1)
  if [[ "$fout" == "unknown|zip|unknown|image" ]]; then
    ok "getfileicon 未知扩展名不告警且分类正确"
  else
    bad "getfileicon 分类/告警异常：$fout"
  fi
fi

# ── 站点文件管理控制器：会话/参数兜底 ──────────────────
grep -Fq "isset(\$_SESSION['webftp_cwd'])" "$WEBFTP_CTL" \
  && ok "webftp 当前目录会话有兜底初始化" || bad "webftp 当前目录会话可能未定义"
grep -Fq "\$dir = filterParam(\$dir, 'param');" "$WEBFTP_CTL" \
  && ok "webftp 路径参数做标量过滤" || bad "webftp 路径参数仍直接传入"
grep -Fq "filterParam(isset(\$_REQUEST['password'])" "$WEBFTP_CTL" \
  && ok "压缩/解压口令做标量过滤" || bad "压缩/解压口令未过滤"
grep -Fq "\$ro = isset(\$_REQUEST['ro'])" "$WEBFTP_CTL" \
  && ok "只读操作参数已判空" || bad "只读操作仍直接读 \$_REQUEST"
grep -Fq "\$name = filterParam(isset(\$_REQUEST['dir'])" "$WEBFTP_CTL" \
  && ok "新建目录校验空名/非法字符" || bad "新建目录参数未校验"
# files[] 可被构造成嵌套数组，若原样进 getphyfile('') 会解析成站点根，rm 将删整站
grep -Fq 'private function requestFileList()' "$WEBFTP_CTL" \
  && grep -Fq 'foreach ($this->requestFileList() as $file)' "$WEBFTP_CTL" \
  && ok "webftp 文件列表过滤嵌套数组（防整站删除）" || bad "webftp 文件列表未做标量过滤"
grep -Fq 'Content-Disposition: attachment; filename="' "$WEBFTP_CTL" \
  && grep -Fq '$safe_name' "$WEBFTP_CTL" \
  && ok "webftp 下载文件名剥离引号/换行" || bad "webftp 下载头可能被文件名注入"

# ── 升级 / 自动更新 / 自动同步 ──────────────────────────
has upgrade.sh 'dotenv_get AUTO_UPDATE "$PROJECT_DIR/.env"' \
  && ok "升级按统一解析读取 AUTO_UPDATE（文件参数正确）" || bad "升级 dotenv_get 参数错误，AUTO_UPDATE=0 会失效"
grep -Fq 'AU_OFF="${au_off:-0}"' "$ROOT/upgrade.sh" \
  && ok "升级时 AUTO_UPDATE 未配置默认关闭（仅显式 =1 才补装定时任务）" || bad "升级仍会在未配置时默认开启自动更新"
has upgrade.sh '容器停止失败，继续升级' \
  && ok "停机失败时明确提示备份为热拷贝" || bad "停机失败被静默忽略"
has np-auto-update.sh 'MAX_FAILED_RETRIES' \
  && ok "自动更新有失败重试上限" || bad "自动更新缺少失败重试上限"
grep -Fq 'attempts=$((FAILED_ATTEMPTS + 1))' "$ROOT/np-auto-update.sh" \
  && ok "自动更新记录同一提交失败次数" || bad "自动更新未记录失败次数"
grep -Fq '"${PROJECT_DIR}/np-auto-update.sh" >/dev/null' "$ROOT/np-auto-update.sh" \
  && ok "cron 路径带引号（支持含空格项目路径）" || bad "cron 路径未加引号"
grep -Fq 'GIT_TERMINAL_PROMPT=0' "$ROOT/np-auto-update.sh" \
  && ok "定时拉取禁用交互式凭据提示" || bad "定时拉取可能卡在凭据输入"
# 修改执行时间后，已在运行的 systemd timer 必须 restart 才会加载新 OnCalendar
grep -Fq 'systemctl restart "${UNIT_NAME}.timer"' "$ROOT/np-auto-update.sh" \
  && ok "自动更新时间变更后重启 timer 生效" || bad "timer 时间变更不会生效"
# 关闭自动更新时安装流程要移除旧定时任务，保证重复安装可收敛
grep -Fq './np-auto-update.sh --remove-schedule' "$ROOT/install.sh" \
  && ok "关闭自动更新时移除既有定时任务" || bad "关闭自动更新后旧定时任务仍存在"

# ── PHP 8 数组参数兜底 + 自动更新默认关闭 ──
grep -Fq 'function ep_normalize_request_arrays' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && grep -Fq "array('files' => true, 'fields' => true, 'name' => true, 'names' => true, 'content' => true)" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && grep -Fq 'ep_normalize_request_arrays();' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "PHP 8 数组参数在入口归一（保留 files/fields/name/names/content，消除 TypeError 500）" \
  || bad "缺 PHP 8 数组参数入口兜底"
# 合法多值表单（name[] / names[]）不能被数组归一清空，否则设置页与批量删除/压缩失效
has data/kangle/nodewww/webftp/admin/control/health.ctl.php "ep_request_str('name'" \
  && ok "健康探测标量 name 走统一读取（数组安全）" || bad "健康探测仍直接读取 name"
if grep -q "trim(strval(\$_REQUEST\['name'\])" "$ROOT/data/kangle/nodewww/webftp/admin/control/health.ctl.php"; then
  bad "健康探测仍有 name 数组型 TypeError 风险"
else
  ok "健康探测无裸 name 强制转换"
fi
grep -Fq 'AUTO_UPDATE_ON=0' "$ROOT/install.sh" \
  && grep -Fq -- '--auto-update) AUTO_UPDATE_ON=1' "$ROOT/install.sh" \
  && grep -Fq 'AUTO_UPDATE="$(env_get AUTO_UPDATE 0)"' "$ROOT/np-auto-update.sh" \
  && grep -Fq 'env_truthy "$(dotenv_get AUTO_UPDATE)"' "$ROOT/np.sh" \
  && grep -Fq 'AUTO_UPDATE_ON=0' "$ROOT/np-auto-update.sh" \
  && grep -Fq 'env_truthy()' "$ROOT/lib/common.sh" \
  && ok "自动更新默认关闭（--auto-update 开启，install/upgrade/reconcile 口径一致）" \
  || bad "自动更新默认关闭未收敛"
# --auto 应真正全自动：自动启用安全基线与 BBR（可用 --no-* 关闭）
grep -Fq '全自动安装：自动加固' "$ROOT/install.sh" \
  && ok "install --auto 自动启用安全基线/BBR" || bad "install --auto 仍需手工开启加固"
grep -Fq -- '--no-security' "$ROOT/install.sh" \
  && ok "提供 --no-security 关闭自动基线" || bad "缺少 --no-security 逃生口"
grep -Fq -- '--no-bbr' "$ROOT/install.sh" \
  && ok "提供 --no-bbr 关闭自动 BBR" || bad "缺少 --no-bbr 逃生口"
grep -Fq 'chmod 600 "$BK_FILE"' "$ROOT/site-sync.sh" \
  && ok "站点备份仅属主可读" || bad "站点备份权限过宽"

has install.sh 'dotenv_get KANGLE_ADMIN_PASSWORD' \
  && ok "重复安装沿用既有面板口令" || bad "重复安装会覆盖既有口令"
has install.sh 'dotenv_get MYSQL_ROOT_PASSWORD' \
  && ok "重复安装沿用既有 MySQL 口令" || bad "重复安装会覆盖既有 MySQL 口令"
has install.sh 'SITE_SYNC_TARGET_SET' \
  && ok "重复安装保留站点发布配置（显式参数优先）" || bad "重复安装会重置站点发布配置"
has uninstall.sh '已拒绝删除 ./data' \
  && ok "卸载备份失败时拒绝删除数据" || bad "卸载备份失败仍会删除数据"
grep -Fq 'tar -tzf "$BK_FILE"' "$ROOT/uninstall.sh" \
  && ok "卸载备份回读校验" || bad "卸载备份未做完整性校验"
grep -Fq 'read -r -p "$1 [y/N]: " ans || true' "$ROOT/uninstall.sh" \
  && ok "卸载确认在非交互下安全退出" || bad "卸载确认遇 EOF 可能异常退出"

has upgrade.sh 'pre-restore-$TS' \
  && ok "回滚/恢复前先 stash 本地改动" || bad "恢复流程可能丢弃未提交改动"
has site-sync.sh '/home/ftp' \
  && ok "站点同步拒绝发布到 /home 与站点根" || bad "站点同步缺少 /home 级保护"
grep -Fq '/opt|/var|/tmp' "$ROOT/site-sync.sh" \
  && ok "站点同步拒绝顶层系统目录" || bad "站点同步未拦截 /opt /var /tmp 等顶层目录"
grep -Fq '.state/' "$ROOT/.gitignore" \
  && ok "非 root 状态目录已忽略" || bad ".state 可能被误提交"
grep -Fq '.install_mode' "$ROOT/.gitignore" \
  && ok "安装模式标记已忽略" || bad ".install_mode 可能被误提交"

grep -Fq 'pre-restore-$TS）' "$ROOT/upgrade.sh" \
  && ok "恢复时提示 stash 名称" || bad "恢复时未提示 stash 去向"
grep -Fq '$ACTION" == "sync"' "$ROOT/site-sync.sh" \
  && ok "site-sync --check 不受 --force 门槛约束" || bad "只读差异检查仍要求 --force"
has mirror.sh '_rhel_rc' \
  && ok "RHEL 换源失败不再静默" || bad "RHEL 换源失败被忽略"

# site-sync --check 功能测试：目标非空且无 index.html 时仍应只读成功
_ss="$(mktemp -d 2>/dev/null || true)"
if [[ -n "$_ss" ]]; then
  mkdir -p "$_ss/proj/lib" "$_ss/proj/official-web" "$_ss/target"
  cp "$ROOT/site-sync.sh" "$_ss/proj/"
  cp "$ROOT/lib/common.sh" "$_ss/proj/lib/"
  printf '<html>ok</html>\n' > "$_ss/proj/official-web/index.html"
  printf 'occupied\n' > "$_ss/target/keep.txt"
  if ( cd "$_ss/proj" && bash ./site-sync.sh --check --source=official-web --target="$_ss/target" ) >/dev/null 2>&1; then
    ok "site-sync --check 在无 index.html 目标上只读通过"
  else
    bad "site-sync --check 只读检查失败"
  fi
  rm -rf "$_ss"
fi

has install.sh '_reuse_pass_ok' \
  && ok "重复安装拒绝沿用弱口令占位" || bad "重复安装可能沿用 .env.example 弱口令"
grep -Fq 'cp .env.example .env' "$ROOT/Makefile" \
  && bad "make compose-config 会生成 .env（弱口令占位）" \
  || ok "make compose-config 不生成 .env"
grep -Fq -- '--env-file "$$envf"' "$ROOT/Makefile" \
  && ok "compose 校验使用 --env-file 不落地 .env" || bad "compose 校验未使用 --env-file"

has tools/doctor.sh 'KANGLE_MODE=' \
  && ok "doctor 回落到 .env 识别安装模式" || bad "doctor 仅认 .install_mode（老部署误报）"
grep -Fq 'dotenv_get KANGLE_MODE .env' "$ROOT/Makefile" \
  && ok "make backup 按 .env 识别 cdn 模式（支持引号/大小写）" || bad "make backup 老 CDN 部署会拉起全量编排"
grep -Fq 'if [ "$$co" = "docker-compose.yml" ]' "$ROOT/Makefile" \
  && ok "make backup 仅在 full 模式加载 override" || bad "make backup 在 cdn 模式仍加载 override"

grep -Fq 'restore_original' "$ROOT/mirror.sh" \
  && ok "换源还原使用最早备份" || bad "换源还原仍可能取到已镜像的备份"
grep -Fq 'ls -1tr "$STATE_DIR/${base}.bak."*' "$ROOT/lib/common.sh" \
  && ok "backup_path 幂等复用首次备份" || bad "backup_path 每次覆盖原始备份"

# backup_path 功能测试：重复调用不得用已修改内容覆盖首次原始备份
_bp="$(mktemp -d 2>/dev/null || true)"
if [[ -n "$_bp" ]]; then
  if bash -c '
    set -uo pipefail
    STATE_DIR="$1/state"; export STATE_DIR
    . "$2/lib/common.sh"
    printf "orig\n" > "$1/repo"
    backup_path "$1/repo" >/dev/null || exit 1
    printf "mirrored\n" > "$1/repo"
    backup_path "$1/repo" >/dev/null || exit 1
    cnt=$(ls -1 "$STATE_DIR"/repo.bak.* 2>/dev/null | wc -l)
    content=$(cat "$(ls -1tr "$STATE_DIR"/repo.bak.* | head -1)")
    [ "$cnt" -eq 1 ] && [ "$content" = "orig" ]
  ' _ "$_bp" "$ROOT"; then
    ok "backup_path 重复调用保留首次原始内容"
  else
    bad "backup_path 重复调用覆盖了原始备份"
  fi
  rm -rf "$_bp"
fi

# ── 平台状态 / 重装 .env / 站点发布属主 ─────────────────
if grep -Fq 'not in ("running", "absent"):' "$ROOT/np.sh" \
   && ! grep -Fq 'not in ("running", "absent"):' -A1 "$ROOT/np.sh" | grep -qx '    pass'; then
  ok "np.sh 将 MySQL 停机计入 critical"
else
  bad "np.sh MySQL 停机未计为严重故障"
fi
grep -Fq 'critical.append("MySQL 未运行' "$ROOT/np.sh" \
  && ok "np.sh 输出 MySQL 故障原因" || bad "np.sh 缺少 MySQL 故障提示"
grep -Fq 'MySQL 健康检查未通过' "$ROOT/np.sh" \
  && ok "np.sh 将 MySQL running 但 unhealthy 计入 critical" \
  || bad "MySQL 容器 running/unhealthy 被判定健康，面板连库失败无人告警"

has install.sh 'ENV_BACKUP="$PROJECT_DIR/.env.bak.' \
  && ok "install.sh 重写 .env 前留备份" || bad "install.sh 覆盖 .env 会丢失自定义变量"
grep -Fq 'cp -a "$PROJECT_DIR/.env" "$ENV_BACKUP"' "$ROOT/install.sh" \
  && ok "install.sh .env 备份为原样复制" || bad "install.sh 未复制原 .env"

has site-sync.sh 'TARGET_OWNER="$(stat -c' \
  && ok "site-sync 记录目标目录属主" || bad "site-sync 未记录目标属主"
grep -Fq 'chown -R "$TARGET_OWNER" "$TARGET_DIR"' "$ROOT/site-sync.sh" \
  && ok "site-sync 发布后还原属主" || bad "site-sync 未还原属主（root 发布后站点用户不可写）"
grep -Fq '$(id -u)" -eq 0' "$ROOT/site-sync.sh" \
  && ok "site-sync 仅在 root 下 chown" || bad "site-sync 非 root 也会尝试 chown"

# 功能测试：root 发布到属主为 65534 的目录后，文件属主应保持一致
_ss="$(mktemp -d 2>/dev/null || true)"
if [[ -n "$_ss" && "$(id -u)" -eq 0 ]] && command -v stat >/dev/null 2>&1; then
  mkdir -p "$_ss/proj/official-web" "$_ss/proj/lib" "$_ss/proj/.state" "$_ss/target"
  cp "$ROOT/site-sync.sh" "$_ss/proj/"
  cp "$ROOT/lib/common.sh" "$_ss/proj/lib/"
  printf '<html>ok</html>\n' > "$_ss/proj/official-web/index.html"
  printf 'SITE_SYNC_TARGET=%s\nSITE_SYNC_ENABLED=1\n' "$_ss/target" > "$_ss/proj/.env"
  chown -R 65534:65534 "$_ss/target" 2>/dev/null || true
  if STATE_DIR="$_ss/proj/.state" bash "$_ss/proj/site-sync.sh" --quiet >/dev/null 2>&1; then
    if [[ "$(stat -c '%u' "$_ss/target/index.html" 2>/dev/null)" == "65534" ]]; then
      ok "site-sync 发布后保留站点目录属主"
    else
      bad "site-sync 发布后文件属主变为 root"
    fi
  else
    bad "site-sync 功能测试执行失败"
  fi
  rm -rf "$_ss"
fi

# ── make backup 失败必须报错 / 面板登录页不落固定临时文件 ──
grep -Fq '清空目标目录失败，目标可能处于部分删除状态' "$ROOT/site-sync.sh" \
  && ok "site-sync 回滚清空失败不再宣称已回滚" \
  || bad "回滚清空失败后继续复制，站点呈新旧混杂却报成功"
grep -Fq 'rc=0; \' "$ROOT/Makefile" \
  && ok "make backup 初始化失败标记" || bad "make backup 未跟踪备份结果"
grep -Fq 'make backup 失败：备份未完成' "$ROOT/Makefile" \
  && ok "make backup 失败时返回非零" || bad "make backup 备份失败仍返回成功"
grep -Fq '服务恢复失败，请手动执行' "$ROOT/Makefile" \
  && ok "make backup 恢复服务失败有明确提示" || bad "make backup 恢复失败静默"
grep -Fq 'shasum -a 256 "$$f" > "$$f.sha256"' "$ROOT/Makefile" \
  && ok "make backup 无 sha256sum 时回退 shasum 生成校验文件" \
  || bad "缺 sha256sum 的宿主（macOS）备份无 .sha256 校验"

if grep -Fq '/tmp/ep_install.html' "$ROOT/lib/panel.sh"; then
  bad "面板登录响应仍写固定 /tmp 路径（可被他人读取/预置符号链接）"
else
  ok "面板登录响应不再使用固定临时路径"
fi
grep -Fq 'ep_login_body.XXXXXX' "$ROOT/lib/panel.sh" \
  && ok "面板登录响应使用 mktemp（0600）" || bad "面板登录响应未使用 mktemp"

grep -Fq '.ep-restore.' "$ROOT/mirror.sh" \
  && ok "换源还原先复制到临时名" || bad "换源还原先删除原目录"
grep -Fq 'mv "$tmp" "$src"' "$ROOT/mirror.sh" \
  && ok "换源还原成功后原子替换" || bad "换源还原未原子替换"

# ── 容器内临时路径随机化 / Docker 守护进程自启 / 恢复补丁 ──
if grep -Fq '/tmp/acme-${v}.tar.gz' "$ROOT/lib/acme.sh"; then
  bad "acme.sh 仍使用可预测的固定临时路径"
else
  ok "acme.sh 不使用固定临时路径"
fi
grep -Fq 'mktemp -d /tmp/acme-src.XXXXXX' "$ROOT/lib/acme.sh" \
  && ok "acme.sh 解压目录随机生成" || bad "acme.sh 解压目录仍可预测"
has lib/acme.sh 'trap' \
  && ok "acme.sh 失败时清理临时文件" || bad "acme.sh 临时文件未清理"

grep -Fq 'systemctl start docker' "$ROOT/lib/os.sh" \
  && ok "Docker 已安装未运行时先尝试启动" || bad "Docker 未运行会直接重装"
has lib/os.sh 'Docker 守护进程已启动' \
  && ok "启动成功后跳过重装" || bad "Docker 启动成功仍继续安装"

grep -Fq 'pre-restore-$TS.diff' "$ROOT/upgrade.sh" \
  && ok "恢复时 stash 失败会导出补丁" || bad "恢复时 stash 失败会静默丢失改动"

grep -Fq 'test -x /usr/bin/php74 || test -x /usr/bin/php' "$ROOT/tools/doctor.sh" \
  && ok "doctor 兼容 php74 / php 两种运行时" || bad "doctor 只认 php74（历史镜像误报）"

# ── 容器内 PHP 解释器解析（镜像只有 php74，没有 php 命令）──
has lib/common.sh 'container_php_bin' \
  && ok "common.sh 提供容器 PHP 探测" || bad "缺少容器 PHP 探测函数"
has np.sh 'ensure_php_bin' \
  && ok "np.sh 使用容器 PHP 探测" || bad "np.sh 仍固定使用 php"
if grep -Fq 'PHP_BIN="${KANGLE_PHP_BIN:-php}"' "$ROOT/np.sh" \
   || grep -Fq 'PHP_BIN="${KANGLE_PHP_BIN:-php}"' "$ROOT/cdn.sh"; then
  bad "np.sh / cdn.sh 仍把 php 写死"
else
  ok "np.sh / cdn.sh 不再写死 php"
fi
has cdn.sh 'container_php_bin "$CONTAINER"' \
  && ok "cdn.sh 使用容器 PHP 探测" || bad "cdn.sh 仍固定使用 php"

# 功能测试：假 docker 只认 /usr/bin/php74，探测应解析为该路径
_ph="$(mktemp -d 2>/dev/null || true)"
if [[ -n "$_ph" ]]; then
  cat > "$_ph/docker" <<'FAKE'
#!/bin/sh
[ "$1" = exec ] && [ "$2" = kangle ] && [ "$3" = test ] && [ "$4" = -x ] && [ "$5" = /usr/bin/php74 ] && exit 0
exit 1
FAKE
  chmod +x "$_ph/docker"
  _got="$(PATH="$_ph:$PATH" bash -c '. "$1/lib/common.sh"; container_php_bin kangle' _ "$ROOT" 2>/dev/null || true)"
  if [[ "$_got" == "/usr/bin/php74" ]]; then
    ok "container_php_bin 解析出 php74"
  else
    bad "container_php_bin 未解析 php74（得到: ${_got:-空}）"
  fi
  _ovr="$(PATH="$_ph:$PATH" KANGLE_PHP_BIN=/usr/bin/php bash -c '. "$1/lib/common.sh"; container_php_bin kangle' _ "$ROOT" 2>/dev/null || true)"
  [[ "$_ovr" == "/usr/bin/php" ]] \
    && ok "container_php_bin 支持环境变量覆盖" || bad "container_php_bin 忽略 KANGLE_PHP_BIN"
  rm -rf "$_ph"
fi

# ── 容器内临时路径 / 证书续期 PHP / resolv.conf 安全写入 ──
if grep -Fq 'tmp="/tmp/acme-${ACME_VERSION}.tar.gz"' "$ROOT/kangle/entrypoint.sh"; then
  bad "entrypoint 仍使用固定 acme 临时路径"
else
  ok "entrypoint acme 临时路径随机化"
fi
grep -Fq 'mktemp /tmp/acme.XXXXXX.tar.gz' "$ROOT/kangle/entrypoint.sh" \
  && ok "entrypoint 用 mktemp 下载 acme" || bad "entrypoint 未使用 mktemp"
grep -Fq '校验失败也要清掉已建的空工作目录' "$ROOT/kangle/entrypoint.sh" \
  && ok "acme 校验失败时清理临时工作目录" || bad "acme 校验失败残留 /tmp 工作目录"
grep -Fq '注入后回读确认' "$ROOT/kangle/entrypoint.sh" \
  && ok "mark_geo 注入后回读校验，不虚报成功" || bad "mark_geo 注入未命中仍打印成功"
grep -Fq '镜像不保证有 pgrep' "$ROOT/lib/panel.sh" \
  && ok "口令软重载不依赖 pgrep（扫 /proc）" || bad "缺 procps 时 SIGHUP 失败且静默"

grep -Fq '[ -x "$PHP_BIN" ] || PHP_BIN=/usr/bin/php' "$ROOT/data/kangle/bin/renew_ssl.sh" \
  && ok "证书续期兼容 php74/php" || bad "证书续期写死 php74"
if grep -Fq '/usr/bin/php74 "$APPLY_SCRIPT"' "$ROOT/data/kangle/bin/renew_ssl.sh"; then
  bad "证书续期仍直接调用 php74"
else
  ok "证书续期使用解析后的 PHP"
fi
grep -Fq 'acme.sh --cron 失败' "$ROOT/data/kangle/bin/renew_ssl.sh" \
  && ok "证书续期失败留痕（不再丢进 /dev/null）" || bad "续期失败无任何可查输出，证书可能静默过期"
grep -Fq 'if [ "$acme_rc" -ne 0 ] || [ "$apply_rc" -ne 0 ]' "$ROOT/data/kangle/bin/renew_ssl.sh" \
  && ok "证书续期/部署失败以非 0 退出（cron 可告警）" \
  || bad "acme 或部署失败仍返回 0，cron 看不到续期故障"
grep -Fq '直接扫 /proc 取 kangle 主进程' "$ROOT/add_php.sh" \
  && ok "add_php 重载不依赖 pid 文件/pgrep" || bad "缺 pid 文件即整体重启容器（站点中断）"

if grep -Fq 'rm -f "$RESOLV" 2>/dev/null || true' "$ROOT/dns.sh"; then
  bad "dns.sh 写入前删除 resolv.conf（失败将使全机断 DNS）"
else
  ok "dns.sh 不再预先删除 resolv.conf"
fi
grep -Fq 'if write_if_changed "$RESOLV"' "$ROOT/dns.sh" \
  && ok "dns.sh 原子替换 resolv.conf" || bad "dns.sh 未原子写入 resolv.conf"

# ── 自动同步 / CDN CLI / 证书部署 ──
# platform_ctl 的 cron 统计：last_status 1=成功、2=失败、0=未执行，旧实现按 "!== 0" 统计
# 会把成功任务全部算成失败。
if grep -Fq "last_status']) === 2" "$ROOT/data/kangle/nodewww/webftp/crontab/platform_ctl.php"; then
  ok "platform_ctl 仅把 last_status=2 计为 cron 失败"
else
  bad "platform_ctl cron 失败统计语义不正确"
fi
if grep -Fq "last_status']) !== 0" "$ROOT/data/kangle/nodewww/webftp/crontab/platform_ctl.php"; then
  bad "platform_ctl 仍把成功任务计为 cron 失败"
else
  ok "platform_ctl 不再误报成功的 cron 任务"
fi

# sync_cdn.php：历史的 host [filename] 会把 filename 当主机同步，且失败不反映到退出码。
grep -Fq 'host [host...]' "$ROOT/data/kangle/nodewww/webftp/crontab/sync_cdn.php" \
  && ok "sync_cdn 用法不再包含无效的 filename 参数" \
  || bad "sync_cdn 用法仍包含 filename"
if grep -Fq "filename = 'cdn.xml'" "$ROOT/data/kangle/nodewww/webftp/crontab/sync_cdn.php"; then
  bad "sync_cdn 仍保留未使用的 filename 解析"
else
  ok "sync_cdn 已移除未使用的 filename 解析"
fi
grep -A4 "PHP_SAPI !== 'cli'" "$ROOT/data/kangle/nodewww/webftp/crontab/sync_cdn.php" | grep -Fq 'http_response_code(403)' \
  && ok "sync_cdn 拒绝 Web SAPI" || bad "sync_cdn 仍可被 Web 触发"
grep -Fq 'exit($ok ? 0 : 1)' "$ROOT/data/kangle/nodewww/webftp/crontab/sync_cdn.php" \
  && ok "sync_cdn 同步失败返回非零退出码" \
  || bad "sync_cdn 未按同步结果返回退出码"

# cdn_ctl purge：apicall 返回 false 时不能以 0 退出。
grep -Fq 'if (!is_array($result))' "$ROOT/data/kangle/nodewww/webftp/crontab/cdn_ctl.php" \
  && ok "cdn_ctl purge 归一化非数组结果" \
  || bad "cdn_ctl purge 未归一化 apicall 失败结果"
if grep -Fq "exit((is_array(\$result) && empty(\$result['success'])) ? 1 : 0);" \
     "$ROOT/data/kangle/nodewww/webftp/crontab/cdn_ctl.php"; then
  bad "cdn_ctl purge 仍把 false 结果当成成功"
else
  ok "cdn_ctl purge 失败会返回非零"
fi
grep -Fq '未知参数: ' "$ROOT/data/kangle/nodewww/webftp/crontab/cdn_ctl.php" \
  && ok "cdn_ctl 拒绝未知选项，不再静默输出文本" \
  || bad "cdn_ctl 静默忽略未知选项，监控按 JSON 解析才报错"
grep -Fq '未知参数: ' "$ROOT/data/kangle/nodewww/webftp/crontab/platform_ctl.php" \
  && ok "platform_ctl 拒绝未知选项，不再静默输出文本" \
  || bad "platform_ctl 静默忽略未知选项，监控按 JSON 解析才报错"
grep -Fq '站点进程可能读取其中的口令/私钥' "$ROOT/kangle/entrypoint.sh" \
  && ok "entrypoint 回读口令/私钥文件权限，未收紧即告警" \
  || bad "chmod 失败被吞掉，站点进程可读口令却无告警"
grep -Fq '权限位异常时回落到 0644' "$ROOT/lib/panel.sh" \
  && ok "panel_inject_secret 权限位异常时回落 0644" \
  || bad "fileperms 失败会 chmod 0000，kangle 重启后读不到配置"
grep -Fq 'skip reinitialization to protect existing data' "$ROOT/kangle/entrypoint.sh" \
  && ok "vhs.db 备份失败时跳过重建，避免丢站点数据" \
  || bad "vhs.db 备份失败仍 DROP TABLE，站点/证书可能永久丢失"
grep -Fq 'vhs.db restore from' "$ROOT/kangle/entrypoint.sh" \
  && ok "vhs.db 还原失败有明确告警" \
  || bad "还原失败被当成已恢复，数据库实际仍是空壳"
grep -Fq '仅接受一个 PHP 版本号' "$ROOT/add_php.sh" \
  && ok "add_php 拒绝多余参数" \
  || bad "add_php 静默忽略多余参数并退出 0"
grep -Fq 'backup finished, {$failed} task(s) failed' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "站点备份失败时不再输出 success" \
  || bad "站点备份失败仍打印 success，cron 误判备份完成"
grep -Fq 'remote push failed' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "远程上传失败计入备份失败" \
  || bad "远程上传失败仍按成功收尾（远程是唯一副本时会丢备份）"
grep -Fq '$written !== strlen($msg)' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && ok "远程备份 cron 校验写入字节数" \
  || bad "cron 短写仍报告安装成功"
grep -Fq 'still failed, skip this site' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "恢复时 resync 重试失败会跳过该站点并计数" \
  || bad "resync 直接失败仍继续恢复并打印 done"
grep -Fq 'restore finished, {$restore_failed} site(s) failed' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "恢复失败在收尾时明确报告数量" \
  || bad "恢复失败被静默收尾"
grep -Fq 'backup dir is not readable' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "备份目录不可读时恢复明确失败（不再 count(false) 致命）" \
  || bad "恢复仍可能对 false/null 调用 count()"
grep -Fq '原实现随后 count($v) 会因未定义变量' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "全站忽略备份时 vhs 计数有初始化兜底" \
  || bad "全站忽略备份时仍可能未定义变量"

# 证书续期部署：私钥必须与面板侧一致保持 0600；且必须先写临时文件再 rename，
# 避免旧实现「先 unlink 再写」在写入失败时把站点证书/私钥直接删掉导致 HTTPS 中断。
grep -Fq 'chmod($key_tmp, 0600)' "$ROOT/data/kangle/bin/apply_all_acme_certs.php" \
  && ok "acme 续期部署私钥权限 0600（临时文件）" \
  || bad "acme 续期部署未限制私钥权限"
grep -Fq 'chmod($crt_tmp, 0644)' "$ROOT/data/kangle/bin/apply_all_acme_certs.php" \
  && ok "acme 续期部署证书权限 0644（临时文件）" \
  || bad "acme 续期部署未规范证书权限"
grep -Fq 'replace cert/key failed' "$ROOT/data/kangle/bin/apply_all_acme_certs.php" \
  && ok "acme 续期部署按临时文件+rename 原子替换（失败保留旧证书）" \
  || bad "续期仍先删旧证书再写，写入失败会让站点 HTTPS 中断"
if grep -Fq 'if [ -f "$INI" ]' "$ROOT/data/kangle/bin/sync_all_vhost.sh"; then
  ok "重载脚本按存在性决定是否传 php ini"
else
  bad "重载脚本硬传可能不存在的 -c ini"
fi
grep -Fq 'sync_all_vhost 失败' "$ROOT/data/kangle/bin/apply_all_acme_certs.php" \
  && ok "acme 续期部署回读 kangle 重载结果" \
  || bad "sync_all_vhost 失败仍以 0 退出，新证书未生效却无告警"

# ── 登录检查临时文件 / cron 重建退出码 ──
if grep -Fq '/tmp/ep_install_cookie.txt' "$ROOT/lib/panel.sh"; then
  bad "panel_login_check 仍回落到固定 cookie 路径"
else
  ok "panel_login_check 不再回落到固定 cookie 路径"
fi
grep -Fq '无法创建临时 cookie 文件' "$ROOT/lib/panel.sh" \
  && ok "panel_login_check 临时文件失败时 fail-closed" \
  || bad "panel_login_check 临时文件失败未判定失败"
grep -Fq '弱口令仍被接受' "$ROOT/lib/panel.sh" \
  && ok "口令持久化在弱口令仍可用时返回失败" \
  || bad "弱口令仍被接受却返回成功，摘要把未生效的口令当有效"
if grep -Fq 'mktemp /tmp/ep_login_cookie' "$ROOT/lib/panel.sh"; then
  bad "登录 cookie 临时文件仍写死 /tmp，忽略 TMPDIR"
else
  grep -Fq 'mktemp "${TMPDIR:-/tmp}/ep_login_cookie' "$ROOT/lib/panel.sh" \
    && ok "登录 cookie 临时文件尊重 TMPDIR" \
    || bad "登录 cookie 临时文件未使用 TMPDIR 兜底"
fi

if grep -Fq '/tmp/cronresync.log' "$ROOT/kangle/entrypoint.sh"; then
  bad "entrypoint cronresync 仍使用固定 /tmp 日志路径"
else
  ok "entrypoint cronresync 日志不再使用固定路径"
fi

grep -Fq 'exit($problems > 0 ? 1 : 0)' "$ROOT/data/kangle/nodewww/webftp/framework/cronresync.php" \
  && ok "cronresync 失败时返回非零退出码" \
  || bad "cronresync 失败仍返回 0"
grep -Fq '++$problems' "$ROOT/data/kangle/nodewww/webftp/framework/cronresync.php" \
  && ok "cronresync 汇总各单元失败" \
  || bad "cronresync 未汇总单元失败"
grep -Fq "is_array(\$rr) && isset(\$rr['success'])" \
     "$ROOT/data/kangle/nodewww/webftp/framework/cronresync.php" \
  && ok "cronresync 识别结构化失败（certtask）" \
  || bad "cronresync 忽略 certtask 结构化失败"

# restore_latest 是 mirror.sh 失败回滚依赖的公共原语（此前只写在注释里，未实现）
if grep -Fq 'restore_latest()' "$ROOT/lib/common.sh"; then
  ok "common.sh 实现 restore_latest"
else
  bad "common.sh 缺少 restore_latest（mirror.sh 回滚会静默失效）"
fi
_rl="$(mktemp -d 2>/dev/null)"
if [[ -n "$_rl" ]]; then
  printf 'original\n' > "$_rl/sources.list"
  (
    export STATE_DIR="$_rl/state"
    . "$ROOT/lib/common.sh"
    backup_path "$_rl/sources.list" >/dev/null 2>&1
    printf 'mirror\n' > "$_rl/sources.list"
    restore_latest "$_rl/sources.list"
  )
  if [[ "$(cat "$_rl/sources.list" 2>/dev/null)" == "original" ]]; then
    ok "restore_latest 还原最早备份内容"
  else
    bad "restore_latest 未还原原始内容"
  fi
  rm -rf "$_rl"
fi
grep -Fq '.ep-old.' "$ROOT/lib/common.sh" \
  && ok "restore_latest 目录还原失败可回退旧目录" \
  || bad "restore_latest 先删目录再 mv，失败会丢掉原内容"
grep -Fq '已保留重启标记' "$ROOT/lib/common.sh" \
  && ok "docker 重启失败保留标记以便重试" \
  || bad "docker 重启失败后标记丢失，daemon.json 改动不会重试"

# bash 4.2（CentOS 7）空数组展开兼容
grep -Fq 'if (( ${#warnings[@]} > 0 )); then' "$ROOT/lib/security.sh" \
  && ok "security 状态对空 warnings 数组做长度保护" \
  || bad "security 空 warnings 数组在 bash 4.2 下会 unbound"

# DNS 守护脚本原子写入
if grep -Fq 'dns_render_guard "$VALID" "$mode" "$GUARD_LOG" > "$GUARD_BIN"' "$ROOT/dns.sh"; then
  bad "dns.sh 仍以非原子方式写守护脚本"
else
  ok "dns.sh 守护脚本改为原子写入"
fi

# ── 容器启动日志 / 守护还原 / 平台健康 / SSH 封禁端口 ──
# entrypoint 的 cronresync 日志在 mktemp 失败时不能回落到 /dev/null：
# 结尾 rm -f 会删除 /dev/null 设备节点，容器内所有写 /dev/null 的进程都会失败。
if grep -Fq 'CRONRESYNC_LOG=$(mktemp 2>/dev/null || echo /dev/null)' "$ROOT/kangle/entrypoint.sh"; then
  bad "entrypoint cronresync 日志仍回落到 /dev/null（rm 会删掉设备节点）"
else
  ok "entrypoint cronresync 日志不再回落到 /dev/null"
fi
grep -Fq '[ -n "$CRONRESYNC_LOG" ] && rm -f "$CRONRESYNC_LOG"' "$ROOT/kangle/entrypoint.sh" \
  && ok "entrypoint 仅在有日志文件时才删除" || bad "entrypoint 仍可能删除 /dev/null"

# DNS 守护脚本 enforce 还原必须保留 search 域
grep -Fq 'dns_render_guard "$VALID" "$mode" "$GUARD_LOG" "$SEARCH_DOMAINS"' "$ROOT/dns.sh" \
  && ok "dns.sh 向守护脚本传递 search 域" || bad "dns.sh 守护脚本未接 search 域"
grep -Fq 'echo "search \$SEARCH"' "$ROOT/lib/dns.sh" \
  && ok "DNS 守护还原写回 search 域" || bad "DNS 守护还原会丢失 search 域"

# platform_ctl health：cron / CDN 失败必须反映到退出码，供 np.sh reconcile 判定
_health_body="$(awk '/^function platform_health\(\)/,/^}/' "$ROOT/data/kangle/nodewww/webftp/crontab/platform_ctl.php")"
if grep -Fq "status['cron']['failed']" <<<"$_health_body" && grep -Fq '$ok = false;' <<<"$_health_body"; then
  ok "platform health 把 cron/CDN 失败计入整体健康"
else
  bad "platform health 忽略 cron/CDN 失败，reconcile 会误报健康"
fi

# fail2ban jail 端口来自 sshd 实际配置，而不是写死 ssh
grep -Fq 'security_fail2ban_body' "$ROOT/lib/security.sh" \
  && ok "security 提供 fail2ban jail 渲染函数" || bad "security 缺少 fail2ban jail 渲染函数"
grep -Fq 'port = ${port:-22}' "$ROOT/lib/security.sh" \
  && ok "fail2ban jail 使用 SSH 实际端口" || bad "fail2ban jail 仍写死端口"

# 生产环境自动检测 + 严格安全基线
has lib/security.sh 'security_env_detect' \
  && ok "security 提供运行环境自动识别" || bad "security 缺少运行环境识别"
# CDN 自动调度：cron 持久化 + 容器重建自愈 + 节点变更即时收敛
for pat in 'function install_cron' 'function uninstall_cron' 'ep_cdn_sync'; do
  has data/kangle/nodewww/webftp/framework/api/cdnPrimary.api.php "$pat" \
    && ok "CDN 自动同步提供: $pat" || bad "CDN 自动同步缺少: $pat"
done
has data/kangle/nodewww/webftp/framework/cronresync.php "'cdnPrimary'" \
  && ok "cronresync 重建 CDN 自动同步任务" || bad "容器重建后 CDN 同步任务丢失"
has data/kangle/nodewww/webftp/crontab/cdn_ctl.php "case 'autosync'" \
  && ok "cdn_ctl 提供 autosync 开关" || bad "cdn_ctl 缺少 autosync"
grep -Fq '$enabled === $want' "$ROOT/data/kangle/nodewww/webftp/crontab/cdn_ctl.php" \
  && ok "cdn_ctl autosync 回读持久化状态后再报成功" \
  || bad "autosync 只看 install_cron 返回值，setting 未落盘也报成功"
has cdn.sh 'autosync' \
  && ok "宿主 cdn.sh 暴露 autosync" || bad "宿主 cdn.sh 未接线 autosync"
has data/kangle/nodewww/webftp/admin/control/manynode.ctl.php "apicall('cdnPrimary', 'install_cron'" \
  && ok "节点增删后立即校准同步任务" || bad "节点增删后同步任务不收敛"
# 关闭自动同步后即使 cron 文件删除失败，残留任务也必须先读开关再决定是否推送
has data/kangle/nodewww/webftp/framework/api/cdnPrimary.api.php 'sync --if-enabled' \
  && ok "CDN cron 任务带开关自检" || bad "CDN cron 任务关闭后仍可能推送"
has data/kangle/nodewww/webftp/crontab/cdn_ctl.php "a === '--if-enabled'" \
  && ok "cdn_ctl 识别 --if-enabled" || bad "cdn_ctl 忽略 --if-enabled"

# 一键开关 / 配置按钮（面板侧）
has data/kangle/nodewww/webftp/admin/control/manynode.ctl.php 'function autoSync' \
  && ok "CDN 页提供一键自动同步开关" || bad "CDN 页缺少自动同步开关"
has data/kangle/nodewww/webftp/admin/view/default/manynode/pagelist.html 'a=autoSync' \
  && ok "CDN 自动同步按钮已接线" || bad "CDN 自动同步按钮未接线"
has data/kangle/nodewww/webftp/vhost/control/geoip.ctl.php 'function addPreset' \
  && ok "地区页提供一键屏蔽境外预设" || bad "地区页缺少一键屏蔽境外"
has data/kangle/nodewww/webftp/vhost/view/default/geoip/form.html 'geo_preset' \
  && ok "一键屏蔽境外按钮已接线" || bad "一键屏蔽境外按钮未接线"

# Geo CSV → kangle 地区库转换器（真实功能测试）
if command -v php >/dev/null 2>&1; then
  _gtmp="$(mktemp -d 2>/dev/null)"
  if [[ -n "$_gtmp" ]]; then
    printf '%s\n' \
      'geoname_id,locale_code,continent_code,continent_name,country_iso_code,country_name,is_in_european_union' \
      '1814991,zh-CN,AS,亚洲,CN,中国,0' \
      '2921044,zh-CN,EU,欧洲,DE,德国,0' > "$_gtmp/loc.csv"
    printf '%s\n' \
      'network,geoname_id,registered_country_geoname_id,represented_country_geoname_id,is_anonymous_proxy,is_satellite_provider' \
      '1.2.4.0/24,1814991,1814991,,0,0' \
      '5.6.7.0/24,2921044,2921044,,0,0' \
      '2001:db8::/32,2921044,2921044,,0,0' > "$_gtmp/blk.csv"
    if php "$ROOT/bin/geo_csv2ipdata.php" --blocks="$_gtmp/blk.csv" \
         --locations="$_gtmp/loc.csv" --output="$_gtmp/out.txt" >/dev/null 2>&1 \
       && grep -Fq '*亚洲*中国大陆' "$_gtmp/out.txt" \
       && grep -Fq '1.2.4.0-1.2.4.255' "$_gtmp/out.txt" \
       && grep -Fq '*欧洲*德国' "$_gtmp/out.txt"; then
      ok "地区 CSV 转换器生成 mark_geo 文本库"
    else
      bad "地区 CSV 转换器输出异常"
    fi
    rm -rf "$_gtmp"
  else
    bad "无法创建地区转换临时目录"
  fi
fi

# DNS 守护自愈：状态保存 search，reconcile 按历史配置重建
has dns.sh '--ensure-guard' \
  && ok "dns.sh 提供守护自愈入口" || bad "dns.sh 缺少 --ensure-guard"
grep -Fq "printf 'SEARCH=\"%s\"\\n'" "$ROOT/dns.sh" \
  && ok "DNS 状态保存 search 域" || bad "DNS 状态未保存 search，自愈会丢失"
has np.sh 'dns.sh --ensure-guard' \
  && ok "reconcile 自动执行 DNS 守护自愈" || bad "reconcile 未接入 DNS 守护自愈"
has np.sh 'exec "$ROOT/cdn.sh"' \
  && ok "np.sh 提供 cdn 一键入口" || bad "np.sh 缺少 cdn 入口"
has np.sh 'exec "$ROOT/dns.sh"' \
  && ok "np.sh 提供 dns 一键入口" || bad "np.sh 缺少 dns 入口"

# geo 全量库转换器：MaxMind Country CSV → kangle mark_geo 文本库（真实执行）
if command -v php >/dev/null 2>&1; then
  _gt="$(mktemp -d)"
  printf '%s\n' \
    'geoname_id,locale_code,continent_code,continent_name,country_iso_code,country_name,is_in_european_union' \
    '1814991,en,AS,Asia,CN,China,0' \
    '1814991,zh-CN,AS,亚洲,CN,中国,0' >"$_gt/loc.csv"
  printf '%s\n' \
    'network,geoname_id,registered_country_geoname_id,represented_country_geoname_id,is_anonymous_proxy,is_satellite_provider' \
    '1.2.4.0/24,1814991,1814991,,0,0' \
    '9.9.9.0/abc,1814991,1814991,,0,0' \
    '2001:db8::/32,1814991,1814991,,0,0' >"$_gt/blk.csv"
  if php "$ROOT/bin/geo_csv2ipdata.php" --blocks="$_gt/blk.csv" \
       --locations="$_gt/loc.csv" --output="$_gt/out.txt" >/dev/null 2>&1 \
     && grep -Fq '*亚洲*中国大陆' "$_gt/out.txt" \
     && grep -Fq '1.2.4.0-1.2.4.255' "$_gt/out.txt" \
     && ! grep -Fq '0.0.0.0-255.255.255.255' "$_gt/out.txt"; then
    ok "geo CSV 转换器生成洲/国标签与 IPv4 范围"
  else
    bad "geo CSV 转换器输出异常"
  fi
  rm -rf "$_gt"
else
  ok "php 未安装，跳过 geo 转换器测试"
fi

has lib/security.sh 'net.ipv4.tcp_rfc1337 = 1' \
  && ok "严格基线包含 TIME_WAIT 刺杀防护" || bad "严格基线缺少 tcp_rfc1337"
has lib/security.sh 'kernel.randomize_va_space = 2' \
  && ok "严格基线启用地址空间随机化" || bad "严格基线缺少 randomize_va_space"
has security.sh '--no-strict' \
  && ok "security.sh 提供严格模式开关" || bad "security.sh 缺少 --strict/--no-strict"
grep -Fq 'security_apply_sysctl "$strict"' "$ROOT/lib/security.sh" \
  && ok "安全基线按环境自动选择严格程度" || bad "安全基线未接入严格模式"

# BBR 持久化失败必须返回非零，不能“本次生效、重启丢失”却报成功
grep -Fq 'atomic_write "$BBR_SYSCTL_FILE" 0644; then' "$ROOT/lib/bbr.sh" \
  && ok "BBR 检查 sysctl 持久化写入结果" || bad "BBR 忽略 sysctl 持久化失败"
grep -Fq 'atomic_write "$BBR_MODULE_FILE" 0644; then' "$ROOT/lib/bbr.sh" \
  && ok "BBR 检查模块加载配置写入结果" || bad "BBR 忽略模块配置写入失败"
grep -Fq "modinfo tcp_bbr" "$ROOT/lib/bbr.sh" \
  && ok "BBR 用 modinfo 非 root 检测模块" || bad "BBR 非 root 检测会误判"

# 语法校验（宿主有 php 时）
if command -v php >/dev/null 2>&1; then
  _php_bad=0
  for f in data/kangle/nodewww/webftp/crontab/platform_ctl.php \
           data/kangle/nodewww/webftp/crontab/cdn_ctl.php \
           data/kangle/nodewww/webftp/crontab/sync_cdn.php \
           data/kangle/nodewww/webftp/framework/cronresync.php \
           data/kangle/nodewww/webftp/framework/api/cdnPrimary.api.php \
           data/kangle/nodewww/webftp/admin/control/manynode.ctl.php \
           data/kangle/nodewww/webftp/vhost/control/geoip.ctl.php \
           data/kangle/nodewww/webftp/vhost/control/banip.ctl.php \
           data/kangle/nodewww/webftp/vhost/control/whitelist.ctl.php \
           bin/geo_csv2ipdata.php \
           data/kangle/bin/apply_all_acme_certs.php; do
    php -l "$ROOT/$f" >/dev/null 2>&1 || { _php_bad=1; echo "  php -l 失败: $f"; }
  done
  [[ "$_php_bad" -eq 0 ]] && ok "CLI / 证书部署 PHP 语法通过" || bad "CLI / 证书部署 PHP 存在语法错误"
else
  ok "php 未安装，跳过 PHP 语法校验"
fi

grep -Fq '成对切换：证书与私钥必须同时生效' "$ROOT/data/kangle/bin/apply_all_acme_certs.php" \
  && ok "证书部署成对替换，失败恢复原证书对" \
  || bad "证书与私钥逐个 rename，失败会留下不匹配的证书对"
grep -Fq '把已有的 443 原地升级为 443s' "$ROOT/data/kangle/bin/apply_all_acme_certs.php" \
  && ok "证书部署不会产生重复 443 端口条目" \
  || bad "站点端口已含 443 时仍追加 443s，可能绑定失败"

# 面板侧（后台申请 / API 部署）此前仍沿用「逐个 rename + 字符串追加 443s」，
# 与 apply_all_acme_certs.php 已修的两处缺陷同源：第二次 rename 失败会留下
# 不匹配证书对；80,443 会被追加成 80,443,443s。
grep -Fq '任一步失败立即恢复原证书对' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && grep -Fq '$crt_bak = $crt_target' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && ok "后台申请证书成对替换，失败回滚旧证书对" \
  || bad "acmessl 仍逐个 rename，第二次失败会留下新证书+旧私钥"
grep -Fq '任一步失败立即恢复原证书对' "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && grep -Fq '$key_bak = $key_target' "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && ok "API 部署证书成对替换，失败回滚旧证书对" \
  || bad "cert.ctl 仍逐个 rename，第二次失败会留下新证书+旧私钥"
grep -Fq '把已有的 443 原地升级为 443s' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && grep -Fq '把已有的 443 原地升级为 443s' "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && ok "面板证书部署不再追加重复 443 端口" \
  || bad "acmessl/cert.ctl 仍把 80,443 追加成 80,443,443s"

grep -Fq '成对原子写入证书与私钥' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && grep -Fq '$crt_bak = $crt_file' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && ok "站点 SSL 证书改为临时文件 + 成对原子替换" \
  || bad "ssl.ctl 仍直接截断线上证书，失败会丢失旧证书"

grep -Fq 'admin password NOT injected' "$ROOT/kangle/entrypoint.sh" \
  && ok "入口脚本不再虚报 admin 口令已注入" \
  || bad "口令未注入仍打印已注入，用户会以为新口令生效"
grep -Fq '口令含 # 时未转义' "$ROOT/kangle/entrypoint.sh" \
  && ok "sed 兜底转义包含 # 分隔符" \
  || bad "口令含 # 时 sed 兜底失效且无感知"
grep -Fq 'kill_comm()' "$ROOT/kangle/entrypoint.sh" \
  && ! grep -qE '(^|[^[:alnum:]_])pkill[[:space:]]' "$ROOT/kangle/entrypoint.sh" \
  && ok "入口脚本停止/清理不再依赖 pkill" \
  || bad "入口脚本仍依赖 pkill（精简镜像可能缺失）"

grep -Fq '[ ! -x /root/.acme.sh/acme.sh ]' "$ROOT/kangle/entrypoint.sh" \
  && ok "入口脚本按可执行文件判定 acme 未装（可自愈半装状态）" \
  || bad "acme 半装（有目录无二进制）后永不重装，续期持续失败"

grep -Fq 'PHP 不可用且 sed 未命中' "$ROOT/kangle/entrypoint.sh" \
  && ok "sed 兜底写入凭据回读，未命中不再报已注入" \
  || bad "sed 未命中仍返回成功，入口脚本误报「已注入」"

grep -Fq '未找到 curl，跳过 Basic Auth 强弱口令探测' "$ROOT/lib/panel.sh" \
  && ok "缺 curl 时跳过强弱口令探测而非误报异常" \
  || bad "缺 curl 被当成验证异常，安装日志出现误导告警"

grep -Fq '无法写入重置 SQL' "$ROOT/lib/mysql.sh" \
  && ok "重置 SQL 写入失败会拉回常驻 MySQL" \
  || bad "重置 SQL 写失败时 set -e 直接退出，数据库持续停机"

grep -Fq '常驻 MySQL 容器未能启动，数据库当前不可用' "$ROOT/lib/mysql.sh" \
  && ok "常驻 MySQL 启动失败不再误报口令问题" \
  || bad "容器未启动仍报「口令仍无法连接」，误导排查方向"

grep -Fq '无法写入计划任务文件 ' "$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php" \
  && ok "站点 cron XML 写失败不再返回成功" \
  || bad "cron XML 写不进去仍报保存成功，任务永不生效"

grep -Fq '计划任务文件写入不完整' "$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php" \
  && ok "站点 cron XML 校验写入字节数" \
  || bad "cron XML 短写被忽略"

grep -Fq '该站点全部计划任务停摆' "$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php" \
  && grep -Fq "rename(\$tmpfile, \$file)" "$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php" \
  && ok "站点 cron XML 原子替换，短写不再留下半截文件" \
  || bad "cron XML 仍直接截断写入，短写会留下无法解析的文件"

grep -Fq '无法删除系统计划任务 ' "$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php" \
  && ok "系统 cron 删除失败回读并报错" \
  || bad "ep_sync_flow 删除失败仍报成功"

grep -Fq 'php simplexml extension unavailable' "$ROOT/kangle/healthcheck.sh" \
  && ok "健康检查区分 simplexml 缺失与 XML 损坏" \
  || bad "缺 simplexml 时误报 config.xml 损坏，触发无意义重启"

grep -Fq 'PHP 缺少 simplexml 扩展，跳过 config.xml 校验' "$ROOT/kangle/entrypoint.sh" \
  && ok "入口脚本缺 simplexml 时放行启动而非拒绝启动" \
  || bad "缺 simplexml 被当成 config.xml 损坏，容器无限重启"

grep -Fq '$written !== $expect' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "文件编辑器校验写入字节数，磁盘满短写不再报已保存" \
  || bad "writeFile 仍只判 false，截断文件会被当作保存成功"

# 站点目录对站点用户可写：临时文件若沿用可预测的 pid 名，用户可预置同名符号
# 链接诱导面板（root）写穿。必须随机命名并用 'xb' 独占创建。
grep -Fq "\$tmp = \$target . '.ep-tmp.' . \$this->randToken()" "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && grep -Fq "fopen(\$tmp, 'xb')" "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "writeFile 临时文件随机命名且独占创建（防符号链接写穿）" \
  || bad "writeFile 临时文件可被预置符号链接，面板可能越权写宿主文件"

grep -Fq '文件内容格式非法' "$ROOT/data/kangle/nodewww/webftp/admin/control/filemanager.ctl.php" \
  && ok "后台在线编辑拒绝数组型 content，避免清空原文件" \
  || bad "后台 writeFile 仍把数组 content 当空串写入"

grep -Fq '批量删除只接受非空字符串元素' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "批量删除过滤嵌套数组元素" \
  || bad "batchDelete 仍可能把数组元素拼成 Array 路径"

grep -Fq 'JSON_INVALID_UTF8_SUBSTITUTE' "$ROOT/data/kangle/nodewww/webftp/admin/control/filemanager.ctl.php" \
  && ok "后台文件列表对非法 UTF-8 文件名仍返回合法 JSON" \
  || bad "json_encode 失败会输出空响应，文件列表整页失效"

grep -Fq "json_encode(array('result' => intval(\$status)))" "$ROOT/data/kangle/nodewww/webftp/api/index.php" \
  && ok "节点 API 的 JSON 序列化失败有最小响应兜底" \
  || bad "节点 API json_encode(false) 时返回空响应"

grep -Fq '文件不是有效的 UTF-8 文本' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "后台编辑器拒绝非 UTF-8 文件，避免保存时损坏原文件" \
  || bad "后台编辑器会把 GBK/二进制内容当 UTF-8 回写"

grep -Fq '引导脚本写入不完整' "$ROOT/data/kangle/nodewww/webftp/framework/api/certtask.api.php" \
  && ok "证书分发引导脚本短写被识别为失败" \
  || bad "certtask_run.php 短写仍报安装成功"

grep -Fq "写入 ' . \$cronFile . ' 不完整" "$ROOT/data/kangle/nodewww/webftp/framework/api/certtask.api.php" \
  && ok "证书分发 cron 行校验写入长度" \
  || bad "ep_certtask cron 短写被忽略，任务永不执行"

grep -Fq '无法删除证书分发调度文件' "$ROOT/data/kangle/nodewww/webftp/framework/api/certtask.api.php" \
  && ok "证书分发卸载回读残留调度文件并报错" \
  || bad "uninstall_cron 无条件成功，残留 cron 继续执行"

grep -Fq '!== strlen($script)' "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
  && ok "acme DNS bridge 脚本校验写入字节数" \
  || bad "bridge 脚本短写仍报告安装成功，续期时才失败"

grep -Fq 'function delAll($vhost)' "$ROOT/data/kangle/nodewww/webftp/framework/dao/httpauth.dao.php" \
  && ok "HTTP 认证 DAO 已实现 delAll，删除站点不再遗留认证行" \
  || bad "httpauth DAO 缺 delAll，daocall 静默返回 false，认证用户永久残留"

grep -Fq '$written !== strlen($str)' "$ROOT/data/kangle/nodewww/webftp/framework/api/httpauth.api.php" \
  && ok "htpasswd 写入校验字节数，短写不再报成功" \
  || bad ".htpasswd 短写被忽略，部分用户被锁且无告警"

grep -Fq '删除 HTTP 认证用户失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/httpauth.api.php" \
  && ok "删除 HTTP 认证用户回读数据库与文件结果" \
  || bad "delAll 仍无条件成功，残留认证继续生效"

grep -Fq '$ok = (@fwrite($fp, $head) === strlen($head));' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "面板配置文件写入校验长度，短写不再报成功" \
  || bad "writeConfig 短写仍返回 true，关键配置可能被截断"

grep -Fq 'persistDomains' "$ROOT/data/kangle/nodewww/webftp/admin/control/domain.ctl.php" \
  && grep -Fq "fopen(\$tmp, 'wb')" "$ROOT/data/kangle/nodewww/webftp/admin/control/domain.ctl.php" \
  && ok "保留域名配置改为临时文件原子写回" \
  || bad "保留域名仍直接截断正式配置，写入失败即丢失"

grep -Fq '保存保留域名失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/domain.ctl.php" \
  && ok "保留域名写入失败明确报错而非静默跳转" \
  || bad "保留域名写失败仍跳转成功，用户可注册被保留域名"

grep -Fq 'return (@fwrite($fp, $str) === strlen($str));' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "writeDomainConfig 返回真实写入结果" \
  || bad "writeDomainConfig 忽略短写，调用方无法感知"

if grep -Fq "return trigger_error('cann" "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php"; then
  bad "writeConfig 打开失败仍通过 trigger_error 返回 true"
else
  ok "writeConfig 打开失败返回 false"
fi

grep -Fq '配置文件保存失败（权限或磁盘空间）' "$ROOT/data/kangle/nodewww/webftp/admin/control/setting.ctl.php" \
  && ok "设置保存失败时提示配置未落盘" \
  || bad "setting.cfg.php 写失败仍显示已保存"

grep -Fq '!== strlen($content)' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnPrimary.api.php" \
  && ok "CDN 自动同步 cron 校验写入长度" \
  || bad "ep_cdn_sync 短写残片仍被 rename 发布"

grep -Fq 'if (!$this->writeListFile($result[0], $txt, $vh)) {' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "站点备份完整清单写失败即中止，不再生成残缺备份" \
  || bad "完整清单写失败仍继续，7z 只打包残片却报成功"

grep -Fq 'if (@fwrite($fp, $row) !== strlen($row)) {' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "备份清单逐行校验写入长度" \
  || bad "清单短写被忽略，增量备份漏文件"

# 备份清单写在站点根，站点用户可预置同名符号链接诱导 root 写穿；
# 必须随机命名 + 'xb' 独占创建，最后 rename 替换链接本身。
grep -Fq "\$tmp = \$filename . '.ep-tmp.' . bin2hex(random_bytes(8))" "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && grep -Fq "fopen(\$tmp, 'xb')" "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "备份清单临时文件独占创建（防符号链接写穿）" \
  || bad "备份清单可被站点用户预置符号链接，root 可能写穿宿主文件"

grep -Fq '初始化失败：无法写入 all_in_one.xml（权限或磁盘空间不足）' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && ok "初始化写 all_in_one.xml 失败即中止" \
  || bad "all_in_one.xml 写失败仍继续初始化，站点模板缺失"

grep -Fq 'all_in_one.xml incomplete' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && ok "all_in_one.xml 校验完整写入" \
  || bad "all_in_one.xml 短写仍被当作成功"

grep -Fq '=== strlen(NEXPANEL_VERSION)' "$ROOT/data/kangle/nodewww/webftp/framework/api/install.api.php" \
  && ok "install.lock 版本号校验完整写入" \
  || bad "writeVersion 短写仍返回 true，版本丢失会反复重放安装 SQL"

grep -Fq 'write easypanel_shell.whm' "$ROOT/data/kangle/nodewww/webftp/framework/api/process.api.php" \
  && ok "whm 配置写入失败显式返回而非 fatal" \
  || bad "fopen 失败后 fwrite(false) 触发 TypeError 500"

grep -Fq '@unlink($whm_file_name)' "$ROOT/data/kangle/nodewww/webftp/framework/api/process.api.php" \
  && ok "whm 配置短写清理残片以便重建" \
  || bad "whm 配置短写残片保留，后续后台调用持续失败"

grep -Fq '// PHP 8 下未初始化的 $va' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "mergeKeyword 初始化累加变量" \
  || bad "mergeKeyword 首次拼接未定义变量，PHP 8 日志告警"

grep -Fq '自动同步计划任务安装失败（/etc/cron.d 不可写）' "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && grep -Fq '{{if $msg}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/manynode/pagelist.html" \
  && ok "多节点增删失败提示可展示" \
  || bad "install_cron 失败被静默忽略，页面无任何提示"

grep -Fq 'private function writeCfgFile' "$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php" \
  && grep -Fq 'write node config files' "$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php" \
  && ok "节点配置文件写入校验完整并失败上报" \
  || bad "节点配置短写/失败仍报初始化成功"

grep -Fq 'copy backup file' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "恢复时本地拷贝备份失败即中止" \
  || bad "拷贝失败仍返回目标路径，解压错误与真实原因无关"

grep -Fq '!== strlen($msg)' "$ROOT/data/kangle/nodewww/webftp/framework/api/healthprobe.api.php" \
  && ok "健康探测 cron 校验写入长度" \
  || bad "ep_health cron 短写残片仍被发布"

grep -Fq '!== strlen($content)' "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && ok "系统计划任务 cron 校验写入长度" \
  || bad "系统 cron 短写残片仍被 rename 发布"

grep -Fq 'FTP 推送跳过：本地备份文件不存在' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "FTP 推送包含单卷主包，不再只探测分卷" \
  || bad "单卷备份被 FTP 静默漏传，函数仍返回成功"

grep -Fq 'private function smtpWriteAll' "$ROOT/data/kangle/nodewww/webftp/framework/api/notify.api.php" \
  && ok "SMTP 写入循环处理部分写" \
  || bad "SMTP 单次 fwrite 短写会截断邮件/命令"

if grep -q 'verify_peer.*false\|CURLOPT_SSL_VERIFYPEER, false' "$ROOT/data/kangle/nodewww/webftp/framework/api/notify.api.php"; then
  bad "通知通道仍关闭 TLS 证书校验，Webhook/邮箱凭据可被中间人截获"
else
  ok "通知通道默认校验 TLS 证书"
fi

grep -Fq "if (!@rename(\$file . '.tmp', \$file)) {" "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
  && ok "cdn.api 节点配置 rename 结果不再判反" \
  || bad "rename()==0 把成功判成失败、失败判成成功"

grep -Fq "if (!@rename(\$file . '.tmp', \$file)) {" "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "cdn.ctl 节点配置 rename 结果不再判反" \
  || bad "同步落盘失败仍报成功，节点配置未更新"

grep -Fq '节点 vh.d 配置直接消失' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
  && grep -Fq '节点 vh.d 配置直接消失' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "CDN 节点配置改为原子替换，不再先删旧文件" \
  || bad "sync_cdn 仍先 unlink 旧 vh.d 配置再 rename，失败会让节点配置消失"

grep -Fq 'restore error: 无法清理旧分卷' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && grep -Fq 'clean old backup parts' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "恢复前旧分卷清理失败即中止" \
  || bad "旧分卷删不掉仍下载，新旧分卷混用会恢复出损坏数据"

grep -Fq '=== strlen($crt)' "$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php" \
  && ok "面板证书/私钥写入校验完整长度" \
  || bad "证书短写仍提示保存成功，面板 TLS 失效"

grep -Fq '面板重启失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php" \
  && grep -Fq '返回真实结果：调用方原先拿不到失败信号' "$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php" \
  && ok "证书保存后重启失败如实提示" \
  || bad "reboot 结果被丢弃，证书未生效仍报成功"

grep -Fq 'Call to a member function get() on bool' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "check_ent 调用失败不再 fatal 打断备份" \
  || bad "whm 调用失败时在 bool 上调用 get() 致命错误"

grep -Fq '带格式化的 XML 会让本接口在 while(true) 中无限循环' "$ROOT/data/kangle/nodewww/webftp/framework/api/webapp.api.php" \
  && ok "webapp 解析不再因空白文本节点死循环" \
  || bad "webapp 遍历 XML 遇到文本节点不推进下标，接口挂死"

grep -Fq 'isset($hi[1])' "$ROOT/data/kangle/nodewww/webftp/framework/api/webapp.api.php" \
  && grep -Fq 'Uninitialized string offset' "$ROOT/data/kangle/nodewww/webftp/framework/api/webapp.api.php" \
  && ok "webapp 物理路径解析不再读未定义下标" \
  || bad "getPhyDir 仍可能读 host[1] / dir[0] 未定义下标"

grep -Fq "array('appdir' => '', 'install' => '', 'md5' => '', 'url' => '')" \
  "$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php" \
  && ok "webapp 应用信息缺字段时补默认值，JSON 响应不被告警污染" \
  || bad "webapp 仍直接索引远端缺失节点"

grep -Fq '写入 zone 文件不完整' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && grep -Fq '写入 named 配置不完整' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "bind zone / named 配置短写会明确失败" \
  || bad "bind 配置短写仍提示保存成功，DNS 无法加载"

grep -Fq '从节点同步失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && grep -Fq 'if (!$this->rndcReload()) {' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && grep -Fq 'if (!$this->writeZoneFile($domain, false)) {' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "bind 写入/重载/从节点同步失败均不再虚报成功" \
  || bad "bind 的 reload 或主从同步失败仍返回成功"

grep -Fq '合并文件落盘失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && grep -Fq '$n !== strlen($buf)' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "分片合并短写/落盘失败会中止上传" \
  || bad "分片合并短写仍提示上传完成"

grep -Fq '伪静态规则保存失败' "$ROOT/data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php" \
  && grep -Fq '规则未删除' "$ROOT/data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php" \
  && ok "伪静态规则保存/删除失败不再提示成功" \
  || bad "目录缺失或写入失败仍提示「成功」"

grep -Fq '写入证书文件不完整' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && ok "面板证书下发校验完整长度并清理残片" \
  || bad "acmessl 证书短写仍按成功下发"

grep -Fq '证书写入失败（目录权限或磁盘空间不足）' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && grep -Fq '!== strlen($certificate_key)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && ok "站点证书/私钥 fopen 或短写失败会清理残片" \
  || bad "站点证书 fopen 失败/短写仍提示保存成功"

grep -Fq '$written !== strlen($content) || !$closed' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "在线编辑校验写入长度与 fclose" \
  || bad "在线编辑短写仍提示编辑成功"

grep -Fq '!== strlen($ini_data)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && grep -Fq '无法删除旧的' "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && grep -Fq '重置失败：无法删除' "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && ok "PHP 设置/扩展开关写入、删除失败均如实报错" \
  || bad "php ini 短写或删除失败仍提示成功"

grep -Fq "assign('msg', '重命名成功')" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "在线文件重命名结果写入 msg 变量" \
  || bad "rename 文案被当作变量名，页面无提示"

grep -Fq '$written === strlen($phpmyadmin_config) && $closed' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && ok "phpMyAdmin 配置短写会中止并报错" \
  || bad "phpMyAdmin 配置写入失败仍跳转更新成功"

# 直接 'wb' 会先截断旧配置，短写后再 unlink 会把原本可用的 phpMyAdmin 配置删掉。
grep -Fq '@rename($phpmyadmin_tmp, $phpmyadmin_cfg)' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && grep -Fq '@unlink($phpmyadmin_tmp)' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && ok "phpMyAdmin 配置临时文件原子替换" \
  || bad "phpMyAdmin 配置写入失败会丢失旧配置"

grep -Fq '配置文件写入不完整' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && ok "首次登录生成 config.php 校验完整长度" \
  || bad "config.php 短写仍被 include，后续请求白屏"

grep -Fq '部分文件权限设置失败' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "只读/可写设置 chmod 失败会反馈" \
  || bad "chmod 失败仍无任何提示"

grep -Fq '远端确认完成后再删本地中转包' "$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php" \
  && ok "迁移完成后才删除本地中转包" \
  || bad "远端迁移失败时本地源包已被删除，无法重试"

grep -Fq '填了数据库账号却连不上' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && ok "数据库口令未变更时不再提示更新成功" \
  || bad "fixPriv 失败仍按旧口令保存并提示成功"

grep -Fq '旧版本自定义 ini 删不掉时若继续切换' "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && ok "PHP 版本切换在旧 ini 删不掉时中止" \
  || bad "旧版本 ini 残留仍继续切换，配置套用到新版本"

grep -Fq '删除完成：成功' "$ROOT/data/kangle/nodewww/webftp/admin/control/vhost.ctl.php" \
  && ok "过期域名清理失败数如实输出" \
  || bad "过期域名删除失败仍只提示删除完成"

grep -Fq '站点确实删除后再清理 CDN 同步配置' "$ROOT/data/kangle/nodewww/webftp/admin/control/vhost.ctl.php" \
  && grep -Fq '返回真实删除结果' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
  && ok "删除站点成功后才清理 CDN 配置且结果可判定" \
  || bad "CDN 配置先于站点删除，或 delCdnAccessFile 仍无返回值"

[[ $(grep -Fc '无法生成 config.php' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php") -ge 2 ]] \
  && ok "config.php 打开失败与短写都返回错误页" \
  || bad "config.php fopen 失败仍继续执行"

grep -Fq '本地配置写入失败（权限或磁盘空间不足）' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && ok "修改管理信息时本地配置写入失败会如实提示" \
  || bad "resetAdminInfo 失败仍提示修改成功"

grep -Fq '首次登录会生成 node.cfg.php' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && ok "首次登录写节点配置失败会中止" \
  || bad "node.cfg.php 写失败仍继续安装"

grep -Fq 'PHP 8 直接抛 TypeError' "$ROOT/data/kangle/nodewww/webftp/admin/control/backup.ctl.php" \
  && ok "FTP 连接失败不再把 false 传给 ftp_login" \
  || bad "ftp_connect 失败时 ftp_login 触发 TypeError"

grep -Fq 'new PDO 会抛异常' "$ROOT/data/kangle/nodewww/webftp/admin/control/backup.ctl.php" \
  && ok "bin-log 检测在 MySQL 不可用时返回失败而非 500" \
  || bad "check_mysql 在数据库不可达时致命错误"

grep -Fq '先完成全部校验再落库' "$ROOT/data/kangle/nodewww/webftp/admin/control/backup.ctl.php" \
  && grep -Fq '保存备份设置失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/backup.ctl.php" \
  && ok "备份设置先校验后批量保存并检查写入结果" \
  || bad "备份设置中途 exit 留下部分配置，或写入失败仍静默"

grep -Fq '逐项检查写入结果' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && grep -Fq '保存失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && ok "节点设置逐项检查保存结果" \
  || bad "节点设置写入失败仍提示更新成功"

grep -Fq '保存远程备份配置失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/backupremote.ctl.php" \
  && ok "远程备份配置逐项检查保存结果" \
  || bad "远程备份设置写入失败仍提示已保存"

grep -Fq '设置保存失败：' "$ROOT/data/kangle/nodewww/webftp/admin/control/setting.ctl.php" \
  && ok "系统设置逐项检查数据库写入结果" \
  || bad "设置写入失败仍按旧配置提示成功"

grep -Fq '模板缓存清理失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/func.ctl.php" \
  && grep -Fq '目录本就不存在' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "清理模板缓存失败时不再提示成功" \
  || bad "delTempleteFile 仍无返回值，面板清理缓存永远显示成功"

grep -Fq '同步失败：无法连接目标数据库' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "vhms 导入连接失败时给出可读错误而非 500" \
  || bad "syncVhost 仍未捕获 PDO 异常"

grep -Fq 'PHP 版本已切换，但站点旧版 PHP 配置删除失败' "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && ok "切换 PHP 版本先改版本再清理旧 ini，并回读删除结果" \
  || bad "phpset.ctl.php change() 仍先删 ini 且忽略 unlink 失败"

grep -Fq '残缺 IP 配置经 rename 上位后仍报同步成功' "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ok "IP 配置短写时不再上报 DNS 同步成功" \
  || bad "dns sync_init 仍忽略 IP 文件短写"

grep -Fq '旧 IP 配置已消失' "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ok "IP 配置改为原子替换，不再先删旧文件" \
  || bad "dns sync_init 仍先 unlink 旧 IP 配置再 rename，失败会丢配置"

grep -Fq 'CDN 访问配置写入不完整' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "CDN 访问配置写入失败时返回错误而非继续同步" \
  || bad "sync_vhost_cdn 仍忽略访问配置写入结果"

grep -Fq '旧规则原样保留' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && grep -Fq 'rename($access_tmp, $access_file)' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "CDN access 配置原子替换，短写不再清空旧规则" \
  || bad "sync_vhost_cdn 仍直接截断 access，失败会丢失访问规则"

grep -Fq '节点 vh.d 配置直接消失' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "CDN vh.d 配置改为原子替换，不再先删旧文件" \
  || bad "sync_cdn 仍先 unlink 旧配置再 rename，失败会让节点配置消失"

grep -Fq '执行状态写入数据库失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && ok "计划任务执行状态写回失败会在任务日志留痕" \
  || bad "admincron run() 仍忽略 updateById 结果"

# 任务日志轮转必须与追加处于同一临界区，否则并发追加的行会被截断重写丢掉
grep -Fq "fopen(\$file, 'c+b')" "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && grep -Fq 'ftruncate($fp, 0)' "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && ok "任务日志追加与轮转在同一把锁内" \
  || bad "任务日志轮转存在并发丢行"
grep -Fq 'flock($fp, LOCK_SH)' "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && ok "读取任务日志与轮转互斥" || bad "读取任务日志可能读到截断内容"
# 首次安装 install.lock 不存在时不能对 file() 的结果直接取下标
grep -Fq 'isset($line[0])' "$ROOT/data/kangle/nodewww/webftp/framework/api/install.api.php" \
  && ok "安装版本读取兼容文件缺失" || bad "install.lock 缺失时读取未定义下标"

grep -Fq 'getDomain 在无记录或查询失败时返回 false / null' "$ROOT/data/kangle/nodewww/webftp/vhost/control/cacheclean.ctl.php" \
  && ok "缓存清理域名列表为空时不再对 false 做 foreach" \
  || bad "cachecleanFrom 仍直接 foreach 可能为 false 的返回值"

grep -Fq '先落库新版本，再清理旧自定义 ini' "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && ok "模块内切换 PHP 版本先更新配置再清理旧 ini 并检查结果" \
  || bad "php_call 仍先删 ini 且忽略版本更新结果"

grep -Fq '同名站点重建时旧 per-site ini 若残留' "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && ok "同名站点重建清理旧 PHP 配置失败会清空并告警" \
  || bad "php_precreate 仍忽略旧 ini 删除失败"

grep -Fq 'if (!$this->cacheAddChain())' "$ROOT/data/kangle/nodewww/webftp/vhost/control/cache.ctl.php" \
  && grep -Fq "exit('开启失败')" "$ROOT/data/kangle/nodewww/webftp/vhost/control/cache.ctl.php" \
  && ok "开启缓存时检查链写入结果" \
  || bad "cacheCheckOn 仍忽略 addChain 失败并提示成功"

# CDNBEST 缓存优先：开启缓存应自动缓存静态资源（默认 3600 秒）。只把
# !cache_control 挂到 BEGIN、规则表为空时，内核不会命中任何请求，页面显示
# 「已开启」但静态资源仍全部回源。
grep -Fq 'DEFAULT_STATIC_EXTS' "$ROOT/data/kangle/nodewww/webftp/vhost/control/cache.ctl.php" \
  && grep -Fq 'cacheAddDefaultRule' "$ROOT/data/kangle/nodewww/webftp/vhost/control/cache.ctl.php" \
  && grep -Fq "'max_age' => '3600'" "$ROOT/data/kangle/nodewww/webftp/vhost/control/cache.ctl.php" \
  && ok "开启缓存自动创建默认静态规则（缓存优先）" \
  || bad "开启缓存仍为空开关，静态资源不会缓存"

# 多节点列表应聚合健康探测结果，管理员无需切页即可看到节点 up/down/延迟。
grep -Fq "daocall('healthnode', 'listAll'" "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && grep -Fq 'health_status' "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && grep -Fq 'health_lastcheck' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/manynode/pagelist.html" \
  && ok "多节点列表展示健康探测状态" \
  || bad "多节点列表仍未聚合健康探测结果"

grep -Fq '短写后 rename 上位' "$ROOT/kangle/entrypoint.sh" \
  && ok "入口脚本注入凭据时校验写入长度" \
  || bad "entrypoint 凭据注入仍忽略短写"

grep -Fq 'node.cfg.php 生成失败（磁盘或权限）' "$ROOT/install.sh" \
  && ok "安装时 node.cfg.php 生成失败会如实告警" \
  || bad "install.sh 复制兜底配置失败仍提示已生成"

grep -Fq '写入 ssl.crt 失败（磁盘空间或目录权限）' "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && grep -Fq '写入 ssl.key 失败（磁盘空间或目录权限）' "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && ok "API 部署证书时校验 ssl.crt/ssl.key 写入长度" \
  || bad "cert.ctl.php 仍只判 false，短写证书被当作成功"

grep -Fq 'writePermToken failed (disk/permission)' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && ok "续签 token 短写时删除残片并记日志" \
  || bad "writePermToken 仍忽略短写，残缺 token 留到续期才失败"

for ctl in speed antisql anticc antiupload; do
  grep -Fq "exit('设置失败')" "$ROOT/data/kangle/nodewww/webftp/vhost/control/$ctl.ctl.php" \
    && ok "$ctl 开关链写入失败时不再提示成功" \
    || bad "$ctl 开关仍忽略 addChain/delChain 结果"
done

grep -Fq '开关变成「点两次等于关闭」' "$ROOT/data/kangle/nodewww/webftp/vhost/control/antiupload.ctl.php" \
  && ok "防上传开关补齐 break，重复开启不会反转" \
  || bad "antiupload switch 仍缺 break 导致状态反转"

grep -Fq '取消IP封禁失败：不能删除链' "$ROOT/data/kangle/nodewww/webftp/vhost/control/banip.ctl.php" \
  && ok "IP 封禁关闭失败不再谎报成功" \
  || bad "banip switchIp 关闭时仍忽略 delChainByName 结果"

grep -Fq '取消URL封禁失败：不能删除链' "$ROOT/data/kangle/nodewww/webftp/vhost/control/banip.ctl.php" \
  && ok "URL 封禁关闭失败不再谎报成功" \
  || bad "banip switchUrl 关闭时仍忽略 delChainByName 结果"

grep -Fq '未导入任何规则' "$ROOT/data/kangle/nodewww/webftp/vhost/control/banip.ctl.php" \
  && ok "批量导入前校验黑名单链挂载结果" \
  || bad "addBanipBatch 挂载 BEGIN 失败仍导入并报成功"

grep -Fq '取消IP白名单失败：不能删除链' "$ROOT/data/kangle/nodewww/webftp/vhost/control/whitelist.ctl.php" \
  && ok "IP 白名单关闭失败不再记成功" \
  || bad "whitelist switchIp 关闭时仍忽略 delChainByName 结果"

grep -Fq '取消URL白名单失败：不能删除链' "$ROOT/data/kangle/nodewww/webftp/vhost/control/whitelist.ctl.php" \
  && ok "URL 白名单关闭失败不再记成功" \
  || bad "whitelist switchUrl 关闭时仍忽略 delChainByName 结果"

grep -Fq '关闭伪静态失败：不能删除链' "$ROOT/data/kangle/nodewww/webftp/vhost/control/rewrite.ctl.php" \
  && grep -Fq '开启伪静态失败：不能增加链' "$ROOT/data/kangle/nodewww/webftp/vhost/control/rewrite.ctl.php" \
  && ok "伪静态开关校验链写入与删除结果" \
  || bad "rewriteCheckOn 仍忽略链操作结果并跳回列表"

grep -Fq '恢复 HTTPS 跳转失败' "$ROOT/data/kangle/nodewww/webftp/vhost/control/rewrite.ctl.php" \
  && ok "伪静态开启后恢复 HTTPS 跳转失败会如实报错" \
  || bad "rewriteCheckOn 恢复 !ssl_rewrite 失败仍静默"

# 开关类写操作必须 POST：GET 会被 <img src="?c=…&a=…CheckOn&status=2"> 跨站触发，
# 静默关闭防 CC / 防注入 / 缓存 / 伪静态 / 限速等安全与性能链。
for pair in \
  'vhost/control/anticc.ctl.php|anticcCheckOn' \
  'vhost/control/antisql.ctl.php|antisqlCheckOn' \
  'vhost/control/cache.ctl.php|cacheCheckOn' \
  'vhost/control/rewrite.ctl.php|rewriteCheckOn' \
  'vhost/control/speed.ctl.php|speedCheckOn' \
  'admin/control/dnsdomain.ctl.php|domainInit'; do
  f="${pair%%|*}"; m="${pair#*|}"
  block="$(grep -A2 -F "function $m()" "$ROOT/data/kangle/nodewww/webftp/$f" 2>/dev/null || true)"
  case "$block" in
    *require_post*) ok "$m 强制 POST" ;;
    *) bad "$m 仍允许 GET 触发写操作" ;;
  esac
done
grep -Fq "epPost('?c=cache&a=cacheCheckOn" "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/cache/cachefrom.html" \
  && ok "缓存开关前端改用 POST" || bad "缓存开关仍走 GET 跳转"
grep -Fq 'data-ep-post="?c=rewrite&amp;a=rewriteCheckOn&amp;status=1"' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/rewrite/rewritefrom.html" \
  && ok "伪静态开关前端改用 POST" || bad "伪静态开关仍走 GET 链接"

# .htaccess 直接写会在短写/中途失败时留下半截规则，站点伪静态立即异常。
grep -Fq 'rename($tmp, $file)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php" \
  && ok "伪静态规则临时文件原子替换" || bad "伪静态规则短写会留下半截 .htaccess"

grep -Fq "readlink('/usr/bin/php') === '/usr/bin/php74'" "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && grep -Fq 'PHP CLI 版本切换失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && ok "PHP CLI 版本切换回读软链并如实报错" \
  || bad "php_set_cli_version 仍无返回值，切换失败被忽略"

grep -Fq '自动解封失败' "$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php" \
  && ok "刷新数据库容量后解封失败不再谎报成功" \
  || bad "refreshDbUsed 仍忽略 changeStatus 结果"

grep -Fq "error=1&text=" "$ROOT/data/kangle/nodewww/webftp/api/control/da.ctl.php" \
  && ok "DA 批量操作失败时返回 error=1" \
  || bad "daSelectUser 仍无条件返回 error=0"

grep -Fq 'failed, skip' "$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php" \
  && ok "流量查询失败时跳过站点，不再误放开超流量关停" \
  || bad "check_flow 查询失败仍按 0 流量恢复站点"

grep -Fq '运维日志会误以为站点已按配额关停' "$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php" \
  && ok "数据库配额关停/恢复失败会如实写入日志" \
  || bad "check_db_used 仍忽略 changeStatus 结果"

grep -Fq "status failed" "$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php" \
  && ok "超流量关停失败不再输出 successfuly" \
  || bad "check_flow 关停失败仍打印成功"

grep -Fq '会死循环卡住安装' "$ROOT/data/kangle/nodewww/webftp/framework/api/install.api.php" \
  && grep -Fq 'return $failed === 0;' "$ROOT/data/kangle/nodewww/webftp/framework/api/install.api.php" \
  && ok "executeSql 跳过注释行并返回真实执行结果" \
  || bad "executeSql 仍无条件返回 true 或注释行死循环"

grep -Fq '导入数据库结构失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && ok "首次安装 SQL 失败会中止初始化" \
  || bad "install_sql 失败仍继续写版本并登录"

# PHP 8 的 PDO 默认 ERRMODE_EXCEPTION，@$pdo->exec() 的 @ 吞不掉异常：
# 升级/安装脚本里重复列等预期噪声会直接 500，后面的失败分类永远不执行。
grep -Fq 'private function execOne' "$ROOT/data/kangle/nodewww/webftp/framework/api/install.api.php" \
  && grep -Fq 'catch (PDOException $e)' "$ROOT/data/kangle/nodewww/webftp/framework/api/install.api.php" \
  && ! grep -Fq '@$pdo->exec' "$ROOT/data/kangle/nodewww/webftp/framework/api/install.api.php" \
  && ok "executeSql 捕获 PDOException 并按失败计数" \
  || bad "executeSql 仍让 PDOException 击穿安装/升级页"

grep -Fq '升级失败：执行数据库升级脚本出错' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && ok "升级 SQL 失败不再提示升级完成" \
  || bad "upgrade_sql 失败仍提示升级完成"

# 登录时的版本升级分支：upgrade_sql 失败必须中止，不能继续写
# NEXPANEL_VERSION 把未升级的库标记成最新版（此后永不重试）。
SESSIONCTL="$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php"
[[ $(grep -Fc 'if (!$this->upgrade_sql($default_db))' "$SESSIONCTL") -ge 2 ]] \
  && ! grep -Fq '$this->upgrade_sql($default_db);' "$SESSIONCTL" \
  && grep -Fq 'if (!$this->upgrade_sql($default_db))' "$SESSIONCTL" \
  && grep -Fq '升级失败：数据库升级脚本执行失败，版本未更新' "$SESSIONCTL" \
  && grep -Fq '初始化失败：数据库升级脚本执行失败' "$SESSIONCTL" \
  && ok "升级/安装 SQL 失败均中止且不写版本号" \
  || bad "upgrade_sql 失败仍写入版本号，升级永不重试"

grep -Fq '创建站点失败' "$ROOT/data/kangle/nodewww/webftp/api/control/da.ctl.php" \
  && ok "DA 建站接口校验 addVhost 结果" \
  || bad "CMD_API_ACCOUNT_USER 仍无条件返回创建成功"

grep -Fq '保存安全设置失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php" \
  && ok "安全设置保存失败不再提示成功" \
  || bad "security add 仍忽略 daocall 结果"

grep -Fq '数据库写入异常，设置未生效' "$ROOT/data/kangle/nodewww/webftp/admin/control/health.ctl.php" \
  && ok "健康探测选项保存失败会如实提示" \
  || bad "health saveSettings 仍忽略写入结果"

grep -Fq '清空失败：过滤关键字删除异常' "$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php" \
  && ok "响应过滤清空失败不再静默跳转" \
  || bad "emptyFilter 仍忽略 filter clear 结果"

grep -Fq '避免面板出现一个永远不解析的域名' "$ROOT/data/kangle/nodewww/webftp/framework/api/domain.api.php" \
  && ok "新增域名失败会回滚数据库记录" \
  || bad "domainAdd 仍忽略写库结果且不回收 zone 失败"

grep -Fq '界面显示已保存但配置实际未变' "$ROOT/data/kangle/nodewww/webftp/framework/api/domain.api.php" \
  && ok "域名更新校验数据库写入结果" \
  || bad "domainUpdate 仍忽略写库结果并返回成功"

grep -Fq '自动同步开关保存失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && ok "多节点自动同步开关写入失败会如实提示" \
  || bad "manynode autoSync 仍忽略 setting 写入结果"

grep -Fq '主节点名称保存失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && ok "多节点主节点名称保存失败会如实提示" \
  || bad "manynode pageList 仍忽略 local_cdn_name 写入结果"

# CDNBEST「增加节点即自动创建监控条目」：新增辅节点时自动建 cdn_<name> 的
# tcp 探测，删除/停用节点时清掉关联目标，避免节点不存在后持续报 down。
grep -Fq 'ensureNodeProbe' "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && grep -Fq "apicall('healthprobe', 'saveTarget'" "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && grep -Fq 'removeNodeProbes' "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && ok "新增辅节点自动创建健康探测并在删除时清理" \
  || bad "辅节点增删仍未联动健康探测目标"

# CDNBEST 集中管控：多节点页应支持一次触发全部节点同步，而不是只能逐行点。
grep -Fq 'public function syncAll' "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && grep -Fq "apicall('cdnPrimary', 'sync_all'" "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && grep -Fq 'a=syncAll' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/manynode/pagelist.html" \
  && ok "多节点页支持一键全量同步" \
  || bad "多节点页仍缺少全量同步入口"

# 删除辅节点后的远端清理不能再借浏览器 GET 回调：URL 带 skey 会落访问日志，
# 且该 GET 无 CSRF 校验，可被跨站页面借管理员会话向任意 host:port 发起盲 SSRF。
grep -Fq "apicall('cdn', 'del_node'" "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && ! grep -Fq 'a=syncDelNodeCdn&name=' "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && ok "辅节点远端清理改为服务端调用且不再回显带 skey 的 GET" \
  || bad "辅节点删除仍通过带 skey 的 GET 回调远端（CSRF/SSRF）"

# getWhmUrl 在主节点名未配置时返回 false，而 callEpanel 形参有 WhmCall 类型约束；
# 不判空会抛 TypeError，本地已删除的节点无法回显结果与告警。
grep -Fq 'callEpanel 形参有 WhmCall' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
  && ok "del_node 在 WhmCall 构造失败时安全返回" \
  || bad "del_node 可能把 false 传给 callEpanel 触发 TypeError"

grep -Fq '健康探测开关写入失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/healthprobe.api.php" \
  && ok "健康探测总开关写入失败会返回错误" \
  || bad "healthprobe setEnabled 仍忽略 setting 写入结果"

grep -Fq 'restore etc FAILED' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "etc 配置恢复失败会中止整个恢复" \
  || bad "restore 仍忽略 restoreEtc 结果"

grep -Fq '未自增 $i' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && grep -Fq '++$i;' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "restoreMysql 遇到 tmp 目录不再死循环" \
  || bad "restoreMysql 仍可能因 tmp 目录死循环"

grep -Fq '前端会当作恢复已开始' "$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php" \
  && ok "迁移 Web 恢复校验远端 shell 返回码" \
  || bad "migrateWebRestore 仍忽略非 200 返回码"

grep -Fq 'SQL 恢复已开始' "$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php" \
  && ok "迁移 SQL 恢复校验远端 shell 返回码" \
  || bad "migrateSqlRestore 仍忽略非 200 返回码"

grep -Fq '网络异常时抛致命错误' "$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php" \
  && ok "迁移打包步骤先判空再取返回码" \
  || bad "migrateWeb 仍对 false/null 调用 getCode"

grep -Fq '更新数据失败<br>' "$ROOT/data/kangle/nodewww/webftp/admin/control/product.ctl.php" \
  && ok "产品批量同步失败不再谎报成功" \
  || bad "syncProductAllVhost 仍无条件输出同步成功"

grep -Fq '关闭过滤失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php" \
  && grep -Fq '开启过滤失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php" \
  && ok "响应过滤开关校验访问链增删结果" \
  || bad "access startFilter 仍忽略链操作结果"

grep -Fq '添加过滤关键字失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php" \
  && ok "新增过滤关键字失败不再静默跳转" \
  || bad "insertResponse 仍忽略入库与链写入结果"

# 空关键词会被 mergeKeyword 拼成 `()|(kw)`：空分支匹配任意响应，等于全站过滤。
# 导入文件的空行与空提交都必须在入库前拦下。
grep -Fq "if (trim(\$filter) === '') {" "$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php" \
  && grep -Fq '关键词不能为空' "$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php" \
  && grep -Fq "if (\$key === '') {" "$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php" \
  && ok "过滤关键词拒绝空白项（避免空分支匹配全站）" \
  || bad "空关键词仍可入库并生成匹配全内容的分支"

grep -Fq '添加 IP 封禁失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php" \
  && ok "IP 封禁写入失败会如实提示" \
  || bad "addip 仍忽略 addChain 结果"

grep -Fq '关闭防盗链失败' "$ROOT/data/kangle/nodewww/webftp/vhost/control/protection.ctl.php" \
  && ok "关闭防盗链失败不再报成功" \
  || bad "startHotlinking 仍忽略删链结果"

grep -Fq '关闭失败：访问链删除异常' "$ROOT/data/kangle/nodewww/webftp/vhost/control/cache.ctl.php" \
  && ok "关闭缓存失败不再报成功" \
  || bad "cacheCheckOn 仍忽略删链结果"

grep -Fq '关闭 IP 封禁失败' "$ROOT/data/kangle/nodewww/webftp/vhost/control/cdn.ctl.php" \
  && ok "关闭 CDN IP 封禁失败会如实提示" \
  || bad "cdn switchIp 仍忽略删链结果"

grep -Fq '原实现方法名拼写错误' "$ROOT/data/kangle/nodewww/webftp/vhost/control/cdn.ctl.php" \
  && ! grep -Fq 'fecth(' "$ROOT/data/kangle/nodewww/webftp/vhost/control/cdn.ctl.php" \
  && ok "CDN 删除封禁失败分支不再调用错误方法" \
  || bad "cdn delBanip 仍调用不存在的 fecth"

grep -Fq '重置备份计时失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/backup.ctl.php" \
  && ok "重置备份计时写入失败会如实提示" \
  || bad "backup resetTime 仍忽略 setting 写入结果"

grep -Fq '证书目录仍存在' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && ok "证书删除失败不再谎报成功" \
  || bad "acmessl remove 仍忽略目录残留"

grep -Fq '无法保存 DNS 同步序号' "$ROOT/data/kangle/nodewww/webftp/framework/api/dnssync.api.php" \
  && ok "DNS 同步序号写入失败会返回错误" \
  || bad "syncViewAndIp 仍忽略 setting 写入结果"

# WhmResult 是对象而非数组：PHP 8 下 implode(' ', $result) 抛 TypeError，
# 从节点返回非 200 时「记录日志并返回 false」会升级为整请求 500。
DNSYNC="$ROOT/data/kangle/nodewww/webftp/framework/api/dnssync.api.php"
grep -Fq 'private function resultLogText' "$DNSYNC" \
  && grep -Fq 'json_encode($result->getResult()' "$DNSYNC" \
  && grep -Fq '$this->resultLogText($result)' "$DNSYNC" \
  && ! grep -Eq 'implode\([^,]+, *\$result\)' "$DNSYNC" \
  && ok "DNS 从节点同步失败不再对 WhmResult 做 implode 致命" \
  || bad "dnssync 仍可能对 WhmResult 执行 implode 抛 TypeError"

grep -Fq '同步节点失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php" \
  && ok "辅节点同步失败会如实提示" \
  || bad "manynode sync 仍忽略 sync_node 结果"

grep -Fq '越界下标' "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && grep -Fq 'rand(0, $str_len - 1)' "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ok "DNS salt 生成不再越界取字符" \
  || bad "get_salt 仍使用 rand(0, strlen)"

# 节点心跳缺 t / t 非数字时，'' - int 在 PHP 8 抛 TypeError 变 500。
grep -Fq "intval(ep_request_str('t'))" "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ok "test_dns 的时间戳参数先转 int" \
  || bad "test_dns 缺 t 时仍会 TypeError 500"

# 分隔符 # 出现在字符类内必须转义，否则 `#^[?#]#` 编译失败，相对地址全被拒。
if grep -rqF "#^[?#]#" "$ROOT/data/kangle/nodewww/webftp"; then
  bad "仍有未转义分隔符的 #^[?#]# 正则（SSO 相对跳转失效）"
else
  grep -Fq "preg_match('/^[?#]/'" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
    && ok "SSO 相对跳转正则使用 / 分隔符且可编译" \
    || bad "ep_sso_safe_redirect 相对地址放行规则缺失"
fi

# 字符类里 `-.` 是倒序区间，会让 preg_match 编译失败、任何域名都被拒绝。
if grep -Fq '[0-9a-zA-Z_-.]+?' "$ROOT/data/kangle/nodewww/webftp/admin/control/dnsdomain.ctl.php"; then
  bad "DNS 域名校验正则仍含倒序区间 _-.，域名添加永远失败"
else
  grep -Fq 'preg_match(' "$ROOT/data/kangle/nodewww/webftp/admin/control/dnsdomain.ctl.php" \
    && grep -Fq 'strtolower(ep_request_str('"'"'domain'"'"'))' "$ROOT/data/kangle/nodewww/webftp/admin/control/dnsdomain.ctl.php" \
    && ok "DNS 域名校验正则可编译且统一小写" \
    || bad "DNS 域名添加校验/归一缺失"
fi

# 内部辅助方法不能是 public：否则 ?a=stdClassToArray 会被派发并因缺参 500。
grep -Fq 'private function stdClassToArray' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "CDN 内部辅助方法不再暴露为 API 动作" \
  || bad "stdClassToArray 仍可被直接派发并 500"

grep -Fq 'chmod 失败时私钥仍保持' "$ROOT/data/kangle/nodewww/webftp/framework/api/vhost.api.php" \
  && ok "setSystemFile 校验私钥 chmod 结果" \
  || bad "setSystemFile 仍忽略 chmod 返回值"

grep -Fq 'chmod 失败会保持默认 0644' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && ok "站点证书保存校验私钥权限收紧" \
  || bad "ssl.ctl 仍忽略 chmod 0644 失败"

grep -Fq '更新虚拟主机证书配置失败' "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && ok "证书部署校验 vhost 配置写入结果" \
  || bad "cert deployPair 仍忽略 updateVhost 结果"

grep -Fq '产品下拉框整页 500' "$ROOT/data/kangle/nodewww/webftp/framework/api/product.api.php" \
  && ok "产品列表查询失败不再 count(false) 崩溃" \
  || bad "getVhostProducts 仍直接 count(daocall 结果)"

grep -Fq '联动下拉直接 500' "$ROOT/data/kangle/nodewww/webftp/admin/control/slave.ctl.php" \
  && ok "辅节点列表查询失败不再 count(false) 崩溃" \
  || bad "slaveGetAll 仍直接 count(daocall 结果)"

grep -Fq "DAO 失败返回 false，count(false) 在 PHP 8 抛 TypeError，MIME 页 500" \
  "$ROOT/data/kangle/nodewww/webftp/vhost/control/mime.ctl.php" \
  && ok "MIME 列表查询失败不再 count(false) 崩溃" \
  || bad "mimeFrom 仍直接 count(daocall 结果)"
grep -Fq 'DAO 失败返回 false，count(false) 在 PHP 8 抛 TypeError。' \
  "$ROOT/data/kangle/nodewww/webftp/framework/api/server.api.php" \
  && ok "删除 DNS 服务器前辅节点查询有数组兜底" \
  || bad "serverDel 仍直接 count(daocall 结果)"
# 视图目录不可读/为空时：opendir(false) 与未定义变量 count 都会在 PHP 8 致命
grep -Fq '$view_dir = array();' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && grep -Fq 'if ($op !== false) {' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && grep -Fq 'if (count($view_dir) === 0) {' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && ok "视图目录枚举对 opendir/空目录有兜底" \
  || bad "节点编辑页视图目录枚举可能 count(未定义)/readdir(false)"

grep -Fq '反而关闭了跳转' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && grep -Fq '$result = true;' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && ok "开 HTTPS 跳转不再 switch 贯穿误删链" \
  || bad "sslRewrite 仍存在 switch 贯穿"

grep -Fq '清除旧防护规则失败' "$ROOT/data/kangle/nodewww/webftp/vhost/control/anticc.ctl.php" \
  && ok "重配 CC 防护前校验旧链删除结果" \
  || bad "anticcAdd 仍忽略 delChainByName 结果"

grep -Fq '重复点击「开启」反而关闭跳转' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && ok "单域名 HTTPS 跳转不再 switch 贯穿误删链" \
  || bad "domainSslRewrite 仍存在 switch 贯穿"

grep -Fq 'on bool' "$ROOT/data/kangle/nodewww/webftp/admin/control/hostcdn.ctl.php" \
  && ok "CDN 回源列表查询失败不再整页 500" \
  || bad "hostcdn 仍直接 children(listChain 结果)"

grep -Fq '设置证书文件权限失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && grep -Fq '更新虚拟主机证书配置失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && ok "ACME 下发证书校验权限与写库结果" \
  || bad "acmessl deployCertToVhost 仍忽略失败"

grep -Fq 'listCredentials 失败返回 false，count(false) 在 PHP 8 抛 TypeError' \
  "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && ok "ACME 首页凭据计数不再 count(false) 崩溃" \
  || bad "acmessl index 仍直接 count(listCredentials())"

grep -Fq 'PDOException' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "restoreMysql 捕获连接异常不再致命中断" \
  || bad "restoreMysql 仍裸 new PDO"

grep -Fq 'restore mysql FAILED' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && grep -Fq 'mysql restore failed' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "数据库恢复失败计入整体恢复结果" \
  || bad "restore() 仍忽略 restoreMysql 结果"

grep -Fq '缺失一段 binlog' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "binlog 回放失败不再虚报成功" \
  || bad "restoreMysqlInc 仍继续并 return true"

grep -Fq '更新虚拟主机证书配置失败' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && grep -Fq '引擎核心重载失败' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && ok "站点证书保存校验写库与重载结果" \
  || bad "ssl() 仍忽略 updateVhost/noticeChange"

grep -Fq 'hash_equals($expect, $old)' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && grep -Fq '新密码长度需在 6-128' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && ok "管理员改密严格校验原密码与新口令" \
  || bad "changePassword 仍松散比较/缺少校验"

grep -Fq '一次性令牌' "$ROOT/data/kangle/nodewww/webftp/admin/control/sso.ctl.php" \
  && grep -Fq '一次性令牌' "$ROOT/data/kangle/nodewww/webftp/vhost/control/sso.ctl.php" \
  && ok "SSO sess_key 验签成功即作废" \
  || bad "SSO 令牌仍可重放"

grep -Fq '统一返回空数组' "$ROOT/data/kangle/nodewww/webftp/framework/lib/access.lib.php" \
  && ok "listTable 失败统一降级为空数组" \
  || bad "Access::listTable 仍返回 false"

# listTable() 返回 SimpleXMLElement 节点数组，严格 in_array 恒为 false：
# 已存在的 !safeline_waf 会被误判缺失并重复 addTable，内核回「表名称重名」，
# 雷池开关永远停在「创建规则表失败」。
if grep -Fq 'in_array(self::ACTION, $tables, true)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webwaf.ctl.php" \
  || ! grep -Fq 'if ((string) $table === self::ACTION)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webwaf.ctl.php"; then
  bad "webwaf ensureTable 仍以严格比较判断规则表是否存在"
else
  ok "webwaf ensureTable 按字符串比对规则表"
fi

grep -Fq '目录穿越' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && grep -Fq '原子替换' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "CDN access.xml 名校验与原子写入" \
  || bad "sync_cdn_access 仍存在穿越/短写"

grep -Fq 'count(false)' "$ROOT/data/kangle/nodewww/webftp/admin/control/vhost.ctl.php" \
  && grep -Fq 'count(false)' "$ROOT/data/kangle/nodewww/webftp/admin/control/servers.ctl.php" \
  && ok "站点/服务器列表 DAO 失败降级" \
  || bad "列表页仍直接 count(DAO 结果)"
# 没有辅服务器时 $row.slaves 未定义，模板 count(null) 在 PHP 8 抛 TypeError。
grep -Fq "\$li['slaves'] = array();" "$ROOT/data/kangle/nodewww/webftp/admin/control/servers.ctl.php" \
  && ok "服务器列表为无辅服务器的行补空 slaves" \
  || bad "无辅服务器时服务器列表仍会 count(null) 500"

grep -Fq 'explode(false)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/domain.ctl.php" \
  && ok "域名后缀文件读取失败不再 TypeError" \
  || bad "get_main_domain 仍直接 explode(file_get_contents)"

grep -Fq 'daddslashes((string) $domain)' "$ROOT/data/kangle/nodewww/webftp/framework/dao/records.dao.php" \
  && grep -Fq '二次哈希' "$ROOT/data/kangle/nodewww/webftp/framework/dao/vhost.dao.php" \
  && ok "DAO 拼接域名/账号口令统一转义" \
  || bad "DAO 仍存在裸拼接"

grep -Fq 'bind 安装失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/bind.ctl.php" \
  && ok "BIND 一键安装校验退出码" \
  || bad "bindInstall 仍忽略安装结果"

grep -Fq '响应头注入' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php" \
  && ok "应用跳转过滤 CRLF 头注入" \
  || bad "webapp browse 仍可注入响应头"

grep -Fq '重建完成' "$ROOT/data/kangle/nodewww/webftp/admin/control/dns.ctl.php" \
  && grep -Fq "is_scalar(\$re['domain'])" "$ROOT/data/kangle/nodewww/webftp/admin/control/dns.ctl.php" \
  && ok "重建全部 zone 入口可用且校验记录类型" \
  || bad "dns domainAdd 仍把整行数组传给 bind"

grep -Fq 'validDomainName' "$ROOT/data/kangle/nodewww/webftp/framework/api/domain.api.php" \
  && grep -Fq '路径穿越' "$ROOT/data/kangle/nodewww/webftp/framework/api/domain.api.php" \
  && ok "域名新增/更新/删除严格校验路径与换行" \
  || bad "domain.api 仍允许非法域名"

grep -Fq '域名不存在' "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && grep -Fq '计数查询失败' "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ok "解析记录配额不再因查询失败被绕过" \
  || bad "record_add 仍把 false 当 0 条"

grep -Fq '创建 CDN 站点失败' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "CDN 同步回查站点落库结果" \
  || bad "sync_vhost_cdn 仍忽略 insert 结果"

grep -Fq 'chmod 0600' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && ok "DNS API token 权限收紧失败即删除" \
  || bad "writePermToken 仍忽略 chmod"

grep -Fq '不在响应里回显新密码' "$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php" \
  && ok "空间用户改密不再回显明文口令" \
  || bad "vhost changePassword 仍输出新密码"

# ── DNS 记录 / BIND 写入边界 ─────────────────────────────
grep -Fq '换行可新增任意 zone 指令' "$ROOT/data/kangle/nodewww/webftp/framework/api/record.api.php" \
  && grep -Fq 'private function normalizeRecord' "$ROOT/data/kangle/nodewww/webftp/framework/api/record.api.php" \
  && ok "DNS 记录写入前统一阻断 zone 注入与路径穿越" \
  || bad "record.api 仍允许控制字符进入 zone"

grep -Fq '查询失败时原实现继续把 false 当数组删除' "$ROOT/data/kangle/nodewww/webftp/framework/api/record.api.php" \
  && ok "DNS 删除前确认记录查询成功" \
  || bad "recordDel 仍把查询失败当数组"

grep -Fq '原实现直接拼接 exec 会形成命令注入' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "dig 与 zone 检查命令参数已转义" \
  || bad "BIND 命令仍直接拼接请求参数"

grep -Fq 'bindInit 就永久卡死' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "BIND hash 目录已存在时仍递增循环变量" \
  || bad "mkdirAllHash 仍可能死循环"

grep -Fq 'rename 失败会把最后一份可解析配置也删掉' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "zone 更新使用原子替换保留旧配置" \
  || bad "zone 更新仍先删除旧文件"

grep -Fq '新建分支此前不执行 named-checkzone' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "新建 zone 发布前执行语法检查" \
  || bad "新建 zone 仍绕过 named-checkzone"

grep -Fq 'DNS 线路名称或 TSIG key 非法' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "named.conf 拒绝非法线路名与 TSIG key" \
  || bad "DNS 同步仍可注入线路配置"

grep -Fq '原别名 count 与契约不一致' "$ROOT/data/kangle/nodewww/webftp/framework/dao/records.dao.php" \
  && grep -Fq 'count(domain) as max_record' "$ROOT/data/kangle/nodewww/webftp/framework/dao/records.dao.php" \
  && ok "DNS 记录计数别名与配额读取一致" \
  || bad "max_record 配额仍读取不存在的字段"

grep -Fq '数组参数或畸形 JSON' "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ok "DNS 同步入口拒绝畸形载荷" \
  || bad "sync_record 仍直接处理未校验 JSON"

grep -Fq 'key 必须是 16-512 位 Base64 字符' "$ROOT/data/kangle/nodewww/webftp/admin/control/views.ctl.php" \
  && ok "管理端 DNS key 使用 Base64 白名单" \
  || bad "DNS key 仍可写入 named.conf 控制字符"

# ── 备份失败传播与副本保留 ──────────────────────────────
grep -Fq '备份时间只能在本轮全部成功后推进' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "备份失败后不推进增量时间基线" \
  || bad "备份仍在执行前写入完成时间"

grep -Fq '原实现先 count(false)' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "站点列表查询失败不再触发 count(false)" \
  || bad "backup 仍可能 count(false)"

grep -Fq '将失败逐层返回' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "MySQL dump 与上传失败会传回总备份流程" \
  || bad "数据库备份失败仍固定打印 done"

grep -Fq '任一数据库失败就绝不能 purge binlog' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "独立增量失败时保留原始 binlog" \
  || bad "数据库失败后仍清除恢复所需 binlog"

grep -Fq 'pipefail 保留任一阶段失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "mysqldump 管道不再只看 7z 退出码" \
  || bad "dump 失败仍可能生成成功的空包"

grep -Fq '必须等所有分卷上传成功后再删本地文件' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && grep -Fq 'FTP 与适配器通道保持同一事务边界' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "远程分卷全部成功后才清理本地副本" \
  || bad "分卷上传中途失败仍会删除完整备份"

grep -Fq '递归失败还会被忽略' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "站点文件枚举失败不再生成残缺备份" \
  || bad "目录不可读时仍可能报备份成功"

grep -Fq '必须验证完整写入' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && ok "远程探针先验证本地文件完整写入" \
  || bad "空探针文件仍可能报告远程可写"

grep -Fq 'execute 返回 false 时不能固定回报 true' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && ok "远程配置留痕按真实写库结果返回" \
  || bad "remote_storage 写库失败仍返回成功"

grep -Fq '最多处理 100 页' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && ok "S3 删除持续翻页直到目录清空" \
  || bad "S3 超过一百页仍可能虚报删除成功"

# 可执行回归：合法 A 记录通过，换行/数组/路径穿越必须拒绝。
if command -v php >/dev/null 2>&1; then
  out=$(php -r '
    class API {}
    require $argv[1];
    $api = new RecordAPI();
    $m = new ReflectionMethod("RecordAPI", "normalizeRecord");
    $m->setAccessible(true);
    $good = array("domain" => "example.com", "name" => "www", "type" => "A", "value" => "192.0.2.1", "view" => "any", "ttl" => 600);
    $bad_value = $good; $bad_value["value"] = "192.0.2.1\n@ 0 A 192.0.2.99";
    $bad_view = $good; $bad_view["view"] = "../../tmp";
    $bad_domain = $good; $bad_domain["domain"] = array("example.com");
    $ok = is_array($m->invoke($api, $good)) && $m->invoke($api, $bad_value) === false
      && $m->invoke($api, $bad_view) === false && $m->invoke($api, $bad_domain) === false;
    echo $ok ? "OK" : "BAD";
  ' "$ROOT/data/kangle/nodewww/webftp/framework/api/record.api.php" 2>&1)
  [[ "$out" == "OK" ]] && ok "DNS 记录校验器可执行回归通过" || bad "DNS 记录校验器异常：$out"

  d=$(mktemp -d 2>/dev/null)
  if [[ -n "$d" && -d "$d" ]]; then
    out=$(php -r '
      class API {}
      require $argv[1];
      set_time_limit(5);
      $api = new BindAPI();
      $r = new ReflectionClass("BindAPI");
      $p = $r->getProperty("zonedir"); $p->setAccessible(true); $p->setValue($api, $argv[2] . "/");
      $ok = $api->mkdirAllHash() && $api->mkdirAllHash() && count(glob($argv[2] . "/*", GLOB_ONLYDIR)) === 256;
      echo $ok ? "OK" : "BAD";
    ' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" "$d" 2>&1)
    rm -rf "$d"
    [[ "$out" == "OK" ]] && ok "BIND hash 目录重复初始化可执行回归通过" || bad "BIND hash 目录初始化异常：$out"
  fi
fi

grep -Fq 'kangle 不可达时 makeWhm 返回 false' "$ROOT/data/kangle/nodewww/webftp/framework/api/vhost.api.php" \
  && ok "check_ssl WHM 失败时降级返回 null" \
  || bad "check_ssl 在 kangle 不可达时仍直接 ->call 触发 fatal"

grep -Fq '忽略 noticeChange 返回值' "$ROOT/data/kangle/nodewww/webftp/framework/api/vhost.api.php" \
  && ok "changeStatus 重载失败不再虚报成功" \
  || bad "changeStatus 忽略重载结果导致状态不一致"

grep -Fq '调用方已按 false 处理查询失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/vhost.api.php" \
  && ok "getQuota WHM 失败时降级返回 false" \
  || bad "getQuota 在 kangle 不可达时触发 fatal"

grep -Fq 'check_ssl 在 kangle 不可达时返回 null' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && ok "SSL 配置页在查询失败时不误删跳转链" \
  || bad "ssl.ctl 把查询失败当成 SSL 已关闭"

grep -Fq '统一转义，后续所有拼接点只复用转义后的值' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "fixPriv 的 db_user/db_passwd 已转义防注入" \
  || bad "fixPriv 直接拼接用户密码存在 SQL 注入"

grep -Fq '避免任何字段中的引号闭合 SQL' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "syncVhost 用 PDO quote 包裹字符串字段" \
  || bad "syncVhost username 字段可闭合 SQL 注入"

# 站点用户请求驱动的 file_access 表读写必须走预处理，不能拼接 SQL
grep -Fq "prepare('INSERT INTO file_access (file,is_dir,action) VALUES (?,?,?)')" "$WEBFTP_LIB" \
  && ok "file_access 写入改用预处理绑定" \
  || bad "file_access 写入仍拼接 SQL（file/action 可闭合引号）"
grep -Fq "prepare('DELETE FROM file_access WHERE file=?')" "$WEBFTP_LIB" \
  && ok "file_access 删除改用预处理绑定" \
  || bad "file_access 删除仍拼接 SQL"
grep -Fq "prepare('SELECT file FROM file_access WHERE is_dir=? AND action=?')" "$WEBFTP_LIB" \
  && ok "file_access 同步查询改用预处理绑定" \
  || bad "file_access 同步查询仍拼接 SQL"

# 管理员网站搜索 LIKE 必须转义；恢复流程 CREATE DATABASE 标识符必须加倍反引号
grep -Fq '搜索词来自管理员输入' "$ROOT/data/kangle/nodewww/webftp/framework/dao/vhost.dao.php" \
  && ok "vhost 搜索 LIKE 已转义并强转 uid" \
  || bad "vhost 搜索 LIKE 仍可闭合引号注入"
grep -Fq '标识符内反引号加倍转义' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "恢复流程 CREATE DATABASE 标识符已转义" \
  || bad "恢复流程 db_name 可闭合反引号注入"

# showVhost 方法体缺失：SSO 回跳白屏、randDbPassword 成功后 fatal
grep -Fq 'public function showVhost()' "$ROOT/data/kangle/nodewww/webftp/admin/control/vhost.ctl.php" \
  && ok "VhostControl 补齐 showVhost（SSO/重设库密码不再白屏）" \
  || bad "showVhost 方法缺失，SSO 与重设库密码路径 fatal"
grep -Fq '{{$user|escape}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/vhostproduct/showVhost.html" \
  && ok "showVhost 搜索框回显已转义" \
  || bad "showVhost 搜索框回显存在反射型 XSS"

# 控制器调用不存在的方法会直接 fatal：核对 requirePost / showTemplete 两处登记错误
REQPOST_BAD=0
for f in product notify manynode nodes backup backupremote; do
  if grep -Fq '$this->requirePost();' "$ROOT/data/kangle/nodewww/webftp/admin/control/$f.ctl.php"; then
    REQPOST_BAD=1
  fi
done
if [[ $REQPOST_BAD -eq 1 ]]; then
  bad "仍有控制器调用未定义的 requirePost()（应为基类 require_post）"
else
  ok "所有控制器统一调用基类 require_post()"
fi
if grep -Fq 'showTemplete()' "$ROOT/data/kangle/nodewww/webftp/admin/control/vhostproduct.ctl.php"; then
  bad "refreshTemplete 仍调用不存在的 showTemplete()"
else
  ok "refreshTemplete 不再调用不存在的 showTemplete()"
fi
# 模板列表接口同样改为 JSON：模板名不再拼进 XML 属性 / 前端 innerHTML，
# 转义责任交给 json_encode，这里锁定「无 XML 组装 + 走 JSON 列表输出」。
VP_CTL="$ROOT/data/kangle/nodewww/webftp/admin/control/vhostproduct.ctl.php"
if grep -Eq 'text/xml|ENT_XML1' "$VP_CTL"; then
  bad "模板列表接口仍拼 XML 响应"
elif [[ "$(grep -Fc "'items' => array_map('strval', array_values(\$templete))" "$VP_CTL")" -ge 2 ]]; then
  ok "模板列表接口返回 JSON 列表，模板名由 json_encode 转义"
else
  bad "模板列表接口未按 JSON 返回模板名"
fi

grep -Fq "preg_replace('/[\x00-\x1F\x7F]/', '', ep_request_str('name'))" "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && ok "nodes edit 的 name 拒绝数组并剔除控制字符" \
  || bad "nodes edit name 存在数组 TypeError 与头注入"

# ===== 本轮：exec(copy()) 逻辑错误与 trim/base64_decode 数组参数 TypeError =====
grep -Fq 'copy() 返回 bool' "$ROOT/data/kangle/nodewww/webftp/framework/api/vhost.api.php" \
  && ok "vhost.api 不再用 exec(copy()) 把复制成功误判为失败" \
  || bad "vhost.api 仍存在 exec(copy()) 逻辑错误"

grep -Fq 'copy() 返回 bool' "$ROOT/data/kangle/nodewww/webftp/framework/lib/vhostProduct.lib.php" \
  && ok "vhostProduct 不再用 exec(copy()) 把复制成功误判为失败" \
  || bad "vhostProduct 仍存在 exec(copy()) 逻辑错误"

# 只匹配真实代码 exec(copy($变量...)，注释中的 "exec(copy(...))" 不含 $ 不会命中
if grep -rEn --include='*.php' 'exec\(copy\([[:space:]]*\$' "$ROOT/data/kangle/nodewww/webftp" 2>/dev/null | grep -q .; then
  bad "仍残留 exec(copy() 调用（copy 返回 bool 被当 shell 命令执行）"
else
  ok "webftp 全仓库已无 exec(copy() 逻辑错误"
fi

if grep -rEn --include='*.php' 'trim\([[:space:]]*\$_(REQUEST|POST|GET)' \
    "$ROOT/data/kangle/nodewww/webftp" 2>/dev/null \
    | grep -v '/smarty/' | grep -vE 'is_scalar|is_string' | grep -q .; then
  bad "仍存在未守卫的 trim(\$_*)，PHP 8 数组参数会抛 TypeError"
else
  ok "webftp 下所有 trim(\$_*) 均已加 is_scalar/is_string 守卫"
fi

grep -Fq 'base64_decode(array) 抛 TypeError' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "cdn sync_cdn_access 的 access 参数已防数组 TypeError" \
  || bad "cdn access 参数仍可能触发 base64_decode 数组 TypeError"
grep -Fq 'json_decode() 抛 TypeError' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "cdn json_array 拒绝数组型 payload" \
  || bad "cdn json_array 仍可能触发 json_decode 数组 TypeError"

# ── 本轮审计修复回归：路径解析 / 范围收敛 / cron 去重 / 健康检查 / 错误脱敏 / 回滚提示 ──
grep -Fq '必须用整段精确匹配' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "splitdir 按整段精确匹配 ..（不误伤 .../..x）" \
  || bad "splitdir 仍用 strstr 子串匹配 ..，会误弹合法目录名导致路径算错"
grep -Fq '根锚点写死为站点目录' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "filemanager root() 写死站点根，杜绝全盘范围越权写" \
  || bad "filemanager root() 仍可切到全盘 ROOT_SYSTEM"
grep -Fq '过滤 acme.sh 自注册的原生 --cron 行' "$ROOT/kangle/entrypoint.sh" \
  && ok "entrypoint 续期 cron 同时去重 acme.sh 原生任务" \
  || bad "entrypoint 可能重复写入 acme 续期 cron，一天续两次证书"
grep -Fq '无 curl 时不能直接判健康' "$ROOT/kangle/healthcheck.sh" \
  && ok "healthcheck 无 curl 时用 /dev/tcp 兜底探测端口" \
  || bad "healthcheck 无 curl 时直接返回健康，端口挂了也报健康"
grep -Fq '剥掉站点根前缀' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "filemanager lastError() 回显前剥离绝对路径" \
  || bad "filemanager 错误回显仍带服务器绝对路径"
if grep -Fq 'git reset --hard $BASE_SHORT &&' "$ROOT/upgrade.sh"; then
  bad "upgrade 手动回滚提示仍用 && 串联，重置失败时不会重建容器"
else
  ok "upgrade 手动回滚提示解耦为 ;，重建不依赖重置成功"
fi

# ── 本轮审计修复回归：路径遍历子串误伤全仓库清除 + backtrace 泄露 ──
grep -Fq '导致用户在站点里建了这类目录后文件管理器直接拒绝访问' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "filemanager assertNotDenied 按段判定 ..（不误伤 ..x 目录）" \
  || bad "filemanager assertNotDenied 仍用 strpos 子串匹配 ..，误伤合法目录"
grep -Fq 'basename() 已把 $name 折叠为单段' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "filemanager safeName 不再用 strpos 误伤 ..x 文件名" \
  || bad "filemanager safeName 仍用 strpos 子串匹配 .."
grep -Fq '导致整条路径参数被丢弃' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "runtime dir/path 过滤按段拒绝 ..（不误伤 ..x）" \
  || bad "runtime dir/path 仍用 strpos 子串匹配 ..，整条路径被丢弃"
grep -Fq '改记错误日志，不再向客户端回显' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "runtime BaseCall 不再用 debug_print_backtrace 泄露调用栈" \
  || bad "runtime 仍用 debug_print_backtrace 向响应输出绝对路径栈"
grep -Fq '导致证书文件 mtime 取不到' "$ROOT/data/kangle/nodewww/webftp/framework/api/certtask.api.php" \
  && ok "certtask certFileMtime 按段拒绝 ..（不误伤 ..x 证书文件）" \
  || bad "certtask certFileMtime 仍用 strpos 子串匹配 .."
grep -Fq 'basename() 已折叠为单段，精确匹配' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnPrimary.api.php" \
  && ok "cdnPrimary read_file_b64 不再用 strpos 误伤 ..x 文件名" \
  || bad "cdnPrimary read_file_b64 仍用 strpos 子串匹配 .."
# callEpanel 的失败有两种：false（连不上）与 null（响应无法解析为 XML）。
# get_version/get_vhost_info 只判 === false 时，null 会落到 ->getCode()，
# PHP 8 直接抛 Error，cron 全量同步被单个异常节点打断。
CDNP="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnPrimary.api.php"
grep -Fq 'callEpanel 有两种失败' "$CDNP" \
  && grep -Fq '同 get_version()：XML 解析失败时返回 null' "$CDNP" \
  && [ "$(grep -Fc 'if (!is_object($result))' "$CDNP")" -ge 2 ] \
  && ok "cdnPrimary 节点返回非 XML 时降级为失败，不再 null->getCode 致命" \
  || bad "cdnPrimary 仍只判 === false，null 结果会致命"
# 远端节点 getflow2 返回的 name 若被改写成数组：delPrefix 的 strlen()/substr()
# 与 getNvhs 的数组键在 PHP 8 都会抛 TypeError，整轮同步中断。
CDNA="$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php"
grep -Fq "!is_string(\$vh['name'])" "$CDNA" \
  && grep -Fq 'is_scalar($ar[$filed])' "$CDNA" \
  && grep -Fq "is_string(\$r['name'])" "$CDNA" \
  && ok "cdn 同步对远端 vhost name 做字符串校验，非标量不再致命" \
  || bad "cdn 同步仍直接对远端 name 调 strlen/作数组键"
grep -Fq '下方扩展名白名单已限定单段文件名' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php" \
  && ok "cdnSlave safe_filename 不再用 strpos 误伤 a..b.xml" \
  || bad "cdnSlave safe_filename 仍用 strpos 子串匹配 .."
grep -Fq 'ip 只接受单行标量' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php" \
  && grep -Fq "\$arr['port'] = intval(" "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php" \
  && ok "cdnSlave 载荷 ip/port 做标量收敛" \
  || bad "cdnSlave 仍可能把数组 ip/port 拼进 URL/写库"
grep -Fq '导致用户无法设置含两个点的合法 ftp 子目录' "$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php" \
  && ok "index.ctl ftp 子目录按段拒绝 ..（不误伤 .../..x）" \
  || bad "index.ctl ftp 仍用 strstr 子串匹配 ..，误伤合法目录名"

# ── 路径段解析收敛到 pathguard + PHP 单测回归 ────────────────
need_file data/kangle/nodewww/webftp/framework/lib/pathguard.php \
  && ok "pathguard 纯函数库存在" || bad "缺 pathguard.php（路径段解析无单测可覆盖）"
grep -Fq "require_once __DIR__ . '/lib/pathguard.php'" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "runtime 全站加载 pathguard" || bad "runtime 未 require pathguard"
grep -Fq 'return path_segments($dir);' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "splitdir 收敛到 path_segments（薄封装）" || bad "splitdir 未委托 path_segments"
# 所有穿越判定点统一走 path_has_traversal，不再各写一套 preg_split
for f in framework/runtime.php framework/api/filemanager.api.php framework/api/certtask.api.php \
         vhost/control/index.ctl.php vhost/control/webapp.ctl.php; do
  grep -Fq 'path_has_traversal' "$ROOT/data/kangle/nodewww/webftp/$f" \
    && ok "$f 用 path_has_traversal 判定穿越" || bad "$f 未收敛到 path_has_traversal"
done
need_file tests/php/path_test.php && ok "PHP 单测 path_test.php 存在" || bad "缺 tests/php/path_test.php"
if command -v php >/dev/null 2>&1; then
  if php "$ROOT/tests/php/path_test.php" >/dev/null 2>&1; then
    ok "PHP 单测 path_test.php 运行通过（覆盖 .. / ../ / ./x / a..b 等）"
  else
    bad "PHP 单测 path_test.php 运行失败"
  fi
else
  ok "php 不可用，跳过 path_test.php 运行（Makefile php-test 同口径）"
fi

# ── 站点用户端 CSRF：enforce token + 前端注入 + sso 豁免 ────
need_file data/kangle/nodewww/webftp/style/csrf.js \
  && ok "vhost /style/csrf.js 存在（复用管理端全局注入脚本）" || bad "缺 style/csrf.js"
grep -Fq 'name="csrf-token"' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/common/head.html" \
  && ok "vhost head.html 输出 csrf-token meta" || bad "vhost head.html 未输出 csrf meta"
grep -Fq '/style/csrf.js' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/common/head.html" \
  && ok "vhost head.html 加载 csrf.js（jQuery 之后）" || bad "vhost head.html 未加载 csrf.js"
if grep -Fq '空间用户侧本轮不动' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"; then
  bad "csrf 仍对 vhost 早退 skip"
else
  ok "csrf 已移除 vhost skip 早退"
fi
grep -Fq "return strtolower(\$c) === 'sso' ? 'skip' : 'enforce';" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "csrf_policy 对 vhost 写请求 enforce token（sso 签名入口豁免）" \
  || bad "csrf_policy 未对 vhost enforce"
grep -Fq 'vhost 一律不做二次密码确认' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "csrf_reauth_level 对 vhost 关闭二次密码确认（改密不被 403）" \
  || bad "csrf_reauth_level 未对 vhost 关闭二次确认"
RT="$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"
grep -A8 "管理端（admin/index.php）：所有写请求一律 enforce token" "$RT" | grep -q "if (defined('ADMIN_PATH'))" \
  && ok "管理端所有写请求统一 enforce token（无 observe 档）" \
  || bad "管理端仍保留 observe 档"
grep -Fq 'function ep_normalize_docroot' "$RT" \
  && grep -Fq "ep_normalize_docroot(\$u['doc_root'])" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && grep -Fq "ep_normalize_docroot(isset(\$user['doc_root'])" "$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php" \
  && ok "webftp_docroot 写入会话前归一化并拒绝目录穿越" \
  || bad "webftp_docroot 未归一化"
# 自愈只回填 webftp_docroot 不够：FileAccess 读 $GLOBALS['user']，深层直链会
# 在 new FileAccess() 处 exit('doc_root is missing')。
grep -Fq "\$GLOBALS['user'] = \$u;" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && grep -Fq "\$_SESSION['user'][\$vhost] = \$u;" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "webftp 自愈同时回填 \$GLOBALS['user'] 与会话 user 行" \
  || bad "webftp 自愈后 FileAccess 仍缺 doc_root 或第二次深链复发"
FM="$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php"
sline=$(grep -nF "assertNoSymlink(\$r['abs'])" "$FM" | head -1 | cut -d: -f1)
rline=$(grep -nF "if (\$r['real'] === false)" "$FM" | head -1 | cut -d: -f1)
if [ -n "$sline" ] && [ -n "$rline" ] && [ "$sline" -lt "$rline" ]; then
  ok "管理员读取接口先查软链、再判存在性（不泄露站点外路径）"
else
  bad "软链检查仍在存在性检查之后"
fi
grep -Fq "ep_strip_html_chars(ep_request_str('name'))" "$ROOT/data/kangle/nodewww/webftp/admin/control/vhostproduct.ctl.php" \
  && grep -Fq "rawurlencode(ep_request_str('product_name'))" "$ROOT/data/kangle/nodewww/webftp/admin/control/vhostproduct.ctl.php" \
  && ok "产品成功提示过滤请求参数并按 URL 编码回跳" \
  || bad "产品名可反射注入提示或污染 Location"
grep -Fq "strpos(\$domain, '..') !== false" "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && ok "证书目录拼接前校验域名格式，拒绝路径穿越" \
  || bad "证书目录可由域名参数穿越"

# ── vhost session.sso 开放重定向：跳转目标走 sso_allowed_hosts 白名单 ──
grep -Fq 'function ep_sso_safe_redirect' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && grep -Fq "daocall('setting', 'get', array('sso_allowed_hosts'))" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "runtime 提供 SSO 跳转主机白名单校验 ep_sso_safe_redirect" || bad "缺 SSO 跳转白名单校验（开放重定向）"
grep -Fq 'ep_sso_safe_redirect($raw)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php" \
  && ok "vhost session.sso 跳转目标经白名单校验（不再任意主机）" \
  || bad "vhost session.sso 仍可跳转任意主机（开放重定向 + 签名外泄）"

# ── 用户端程序管理：GET 写操作改为 POST + CSRF token（阻断 <img> 型 CSRF）──
WAPP="$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php"
grep -Fq 'protected function require_post()' "$ROOT/data/kangle/nodewww/webftp/framework/control.php" \
  && [ "$(grep -c '\$this->require_post();' "$WAPP")" -ge 5 ] \
  && ok "程序安装/卸载/完成写操作强制 POST（GET 不再能改状态）" \
  || bad "程序管理写操作仍可经 GET 触发（CSRF）"
grep -Fq 'function epPost' "$ROOT/data/kangle/nodewww/webftp/style/public.js" \
  && grep -Fq 'data-ep-post="?c=webapp&amp;a=uninstall' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/webapp/show.html" \
  && grep -Fq 'data-ep-post="?c=webapp&amp;a=install&amp;step=1' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/webapp/show.html" \
  && ok "程序卸载/重新安装入口改用 POST 表单（epPost）" || bad "程序管理入口仍是 GET 链接"
grep -Fq ", 'POST')" "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/webapp/downinstall.html" \
  && grep -Fq 'X-CSRF-Token' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/webapp/downinstall.html" \
  && ok "ajaxInstall 用 POST 并手动携带 X-CSRF-Token（fetch 不被 csrf.js 覆盖）" \
  || bad "ajaxInstall 仍以 GET 写文件（CSRF）"

# ── 其余写操作同样强制 POST（删除 / 开关 / 重置 / 重启）──
CTRL="$ROOT/data/kangle/nodewww/webftp/framework/control.php"
VCTL="$ROOT/data/kangle/nodewww/webftp/vhost/control"
grep -Fq 'protected function require_post()' "$CTRL" \
  && ok "Control 基类提供 require_post 统一写操作守卫" || bad "Control 缺 require_post 守卫"
miss=""
for spec in "ssi.ctl.php:del" "response.ctl.php:addGzip" "response.ctl.php:delGzip" \
            "phpset.ctl.php:reset" "info.ctl.php:delErrorPage" "index.ctl.php:rebootProcess" \
            "banip.ctl.php:delBanip" "banip.ctl.php:switchIp"; do
  f="${spec%%:*}"; a="${spec##*:}"
  grep -A3 "function $a()" "$VCTL/$f" | grep -Fq '$this->require_post();' || miss="$miss $f:$a"
done
[ -z "$miss" ] && ok "删除/开关/重置/重启等写操作均要求 POST（GET 型 CSRF 已封堵）" \
  || bad "以下写操作仍允许 GET:$miss"
VDIR="$ROOT/data/kangle/nodewww/webftp/vhost/view/default"
! grep -Fq '$.get("?c=response&a=addGzip' "$VDIR/response/gzip.html" \
  && ! grep -Fq '$.get("?c=response&a=delGzip' "$VDIR/response/gzip.html" \
  && grep -Fq '$.post("?c=response&a=addGzip"' "$VDIR/response/gzip.html" \
  && grep -Fq '$.post("?c=response&a=delGzip"' "$VDIR/response/gzip.html" \
  && ok "gzip 开关改用 POST（不再 GET 写配置）" || bad "gzip 开关仍走 GET"
grep -Fq "\$.post('?c=phpset&a=reset'" "$VDIR/phpset.html" \
  && grep -Fq '$.post("?c=index&a=rebootProcess"' "$VDIR/kfinfo.html" \
  && ok "phpset 重置 / 站点重启改用 POST" || bad "phpset 重置或站点重启仍走 GET"
grep -Fq 'data-ep-call="ssi_del"' "$VDIR/ssi.html" \
  && grep -Fq 'data-ep-post="?c=info&amp;a=delErrorPage' "$VDIR/info/showErrorPage.html" \
  && grep -Fq 'data-ep-post="?c=banip&amp;a=delBanip' "$VDIR/cdn/addFrom.html" \
  && grep -Fq 'data-ep-post="?c=banip&amp;a=switchIp' "$VDIR/cdn/addFrom.html" \
  && ok "SSI 删除 / 错误页删除 / 禁 IP 开关与删除改用 POST 表单" \
  || bad "仍有删除/开关入口走 GET"

# ── 管理端 GET 写操作收敛 + 会话 SameSite=Strict ──
ADMINCTL="$ROOT/data/kangle/nodewww/webftp/admin/control"
grep -Fq "'samesite' => 'Strict'" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "会话 Cookie SameSite=Strict（跨站 GET 不再携带会话，系统级封堵 GET 型 CSRF）" \
  || bad "会话 Cookie 未设为 Strict"
GUARD_N=$(grep -h 'require_post();' "$ADMINCTL"/*.ctl.php | wc -l)
[ "$GUARD_N" -ge 29 ] \
  && ok "管理端近 30 处写操作强制 POST（删除/重置/备份/开关/改密等）" \
  || bad "管理端写操作 POST 守卫不足（当前 $GUARD_N）"
ASCRIPT="$ROOT/data/kangle/nodewww/webftp/admin/view/default/scripts"
[ "$(grep -B1 'a=setStatus' "$ASCRIPT/vhost.js" | grep -c "'get'")" -eq 0 ] \
  && [ "$(grep -B1 'a=domainDel' "$ASCRIPT/dnsdomain.js" | grep -c "'get'")" -eq 0 ] \
  && [ "$(grep -B1 'a=serverDel' "$ASCRIPT/server.js" | grep -c "'get'")" -eq 0 ] \
  && ok "管理端 AJAX 写操作（改状态/DNS 删除/删服务器）改用 POST" \
  || bad "仍有管理端 AJAX 写操作使用 GET"
AVDIR="$ROOT/data/kangle/nodewww/webftp/admin/view/default"
grep -Fq 'data-ep-post="?c=vhost&amp;a=delExpireDomain"' "$AVDIR/virtualhost/virtualhost.html" \
  && grep -Fq 'data-ep-post="?c=access&amp;a=delip' "$AVDIR/access/ip.html" \
  && grep -Fq 'data-ep-post="?c=hostcdn&amp;a=delHostcdn' "$AVDIR/hostcdn/hostcdn.html" \
  && ok "管理端删除/清理入口改用 POST 表单（epPost / data-ep-post）" || bad "管理端仍有删除入口走 GET"

# ── 管理端 CSRF 全覆盖 + 3313 入口按组件存在性收敛 ──
RT="$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"
grep -Fq "define('ADMIN_PATH', 1);" "$ROOT/data/kangle/nodewww/webftp/admin/index.php" \
  && grep -Fq "define('API_PATH', 1);" "$ROOT/data/kangle/nodewww/webftp/api/index.php" \
  && grep -Fq "if (defined('ADMIN_PATH'))" "$RT" \
  && grep -Fq "if (defined('API_PATH'))" "$RT" \
  && ok "管理端所有 POST 强制 CSRF token（API 入口签名鉴权显式豁免）" \
  || bad "管理端 CSRF 仍只覆盖强制清单"
grep -Fq 'function ep_phpmyadmin_available' "$RT" \
  && grep -Fq 'if (ep_phpmyadmin_available())' "$ROOT/data/kangle/nodewww/webftp/admin/index.php" \
  && grep -Fq 'if (ep_phpmyadmin_available())' "$ROOT/data/kangle/nodewww/webftp/admin/control/index.ctl.php" \
  && grep -Fq '{{if $dbadmin_url}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/common/head.html" \
  && ok "3313/4413 管理入口按 phpMyAdmin 实体存在性显隐（无组件则无死链）" \
  || bad "phpMyAdmin 缺失时仍暴露 3313 入口"
grep -Fq 'HTMLFormElement.prototype.submit' "$ROOT/data/kangle/nodewww/webftp/style/csrf.js" \
  && grep -Fq 'HTMLFormElement.prototype.submit' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/common/csrf.js" \
  && ok "原生 form.submit() 提交前也注入 _csrf（覆盖 onChange 直接提交）" \
  || bad "form.submit() 仍可能漏带 CSRF token"
grep -Fq "input.name = window.EP_CSRF_FIELD_NAME || '_csrf'" "$ROOT/data/kangle/nodewww/webftp/style/public.js" \
  && ok "epPost 显式携带 _csrf（不依赖 submit 事件）" || bad "epPost 可能递交无 token 的 POST"

# ── 反射型 XSS：请求参数回显统一转义 ──
grep -Fq 'function ep_strip_html_chars' "$RT" \
  && grep -Fq 'ep_strip_html_chars' "$ROOT/data/kangle/nodewww/webftp/admin/control/servers.ctl.php" \
  && grep -Fq 'ep_strip_html_chars' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && grep -Fq 'ep_strip_html_chars' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php" \
  && ok "请求参数回显前剥离 HTML/JS 危险字符" || bad "仍有请求参数原样回显到模板"
grep -Fq '{{$msg|escape}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/vhostproduct/showVhost.html" \
  && grep -Fq "{{\$msg|escape:'javascript'}}" "$ROOT/data/kangle/nodewww/webftp/admin/view/default/vhostproduct/pageListProduct.html" \
  && grep -Fq '{{$server|escape}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/servers/tools.html" \
  && grep -Fq '{{$name|escape}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/nodes/init.html" \
  && ok "关键回显模板已按上下文转义" || bad "仍有模板原样输出请求参数"

# ── 回显转义纵深：模板里不再有裸 {{$msg}}/$name/$server/$domain ──
if grep -Rq '{{\$msg}}' "$ROOT/data/kangle/nodewww/webftp/admin/view" "$ROOT/data/kangle/nodewww/webftp/vhost/view"; then
  bad "仍有模板原样输出 msg"
else
  ok "msg 回显已统一转义（HTML / JS 上下文分开处理）"
fi
grep -Fq "escape:'javascript'" "$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/ssl.html" \
  && grep -Fq '{{$domain|escape}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/acmessl/view.html" \
  && grep -Fq '{{$server|escape}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/slave/pagelist.html" \
  && ok "JS 字符串与属性上下文按各自规则转义" || bad "部分上下文未按规则转义"

# ── 安全响应头：点击劫持 + HTTPS 强制 ──
grep -Fq "frame-ancestors 'self'" "$RT" \
  && grep -Fq 'Strict-Transport-Security: max-age=' "$RT" \
  && grep -Fq "if (is_https())" "$RT" \
  && ok "CSP frame-ancestors 与 HTTPS-only HSTS 已下发" || bad "缺少点击劫持/HSTS 响应头"

# ── 3313 端口注释与实际组件一致（phpMyAdmin 仍在 full 模式运行）────
# 取证：config.xml 监听 3313、dbadmin/mysql 内置 PMA、admin 链接 :3313、
# install.sh 在 full 模式提示、security.sh 对非 cdn 放行——故端口/提示/防火墙均正确，
# 仅旧注释谎称「已排除该组件」会误导运维白开/错关端口。
grep -Fq '3313:3313' "$ROOT/docker-compose.yml" \
  && ! grep -Fq '已排除该组件' "$ROOT/docker-compose.yml" \
  && grep -Fq 'phpMyAdmin' "$ROOT/docker-compose.yml" \
  && ok "docker-compose 3313 注释如实标注 phpMyAdmin（full 模式）" || bad "docker-compose 3313 注释仍误导（称已排除组件）"
grep -Fq 'PHPMYADMIN_OK' "$ROOT/install.sh" \
  && grep -Fq 'dbadmin/mysql/index.php' "$ROOT/install.sh" \
  && ok "install 提示按 phpMyAdmin 实体存在与否决定（组件缺失不再误报地址）" || bad "install 仍无条件提示 phpMyAdmin"
grep -Fq 'dbadmin/mysql/index.php' "$ROOT/lib/security.sh" \
  && ok "security 仅在 phpMyAdmin 实体存在时放行 3313" || bad "security 无条件放行 3313"

# ── acme 续期 cron 注册并发锁（防容器并发启动重复写行）────
grep -Fq 'flock -n 9' "$ROOT/kangle/entrypoint.sh" \
  && grep -Fq 'ep-renew-cron.lock' "$ROOT/kangle/entrypoint.sh" \
  && grep -Fq '跳过本次写入' "$ROOT/kangle/entrypoint.sh" \
  && ok "entrypoint 续期 cron 用 flock 串行化（并发不重复写、拿不到锁不阻断启动）" \
  || bad "entrypoint 续期 cron 注册无并发锁"

# ── 存储型 XSS：列表页数据库字段按上下文转义 ──
grep -Fq '{{$row.value|escape}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/record/pagelist.html" \
  && grep -Fq '{{$row.lasterr|escape}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/health/list.html" \
  && grep -Fq '{{$row.url|escape}}' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/whitelist/addFrom.html" \
  && grep -Fq '{{$row.sans|escape}}' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/certledger/list.html" \
  && ok "列表页自由文本字段已按 HTML 上下文转义" || bad "仍有数据库字段原样输出到 HTML"
grep -Fq 'data-ep-arg1="{{$row.domain|escape}}"' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/record/pagelist.html" \
  && grep -Fq 'data-ep-confirm="确定删除{{$row.name|escape}}？"' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/info/showErrorPage.html" \
  && grep -Fq '{{$file.filename|escape}}' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/webftp/ls.html" \
  && ok "列表页 JS 字符串与文件名按上下文转义" || bad "JS 上下文中的数据库字段仍可能闭合字符串"

# ── 登录页豁免按解析后的 c/a 判定，附加参数不再导致无限跳转 ──
grep -Fq "isset(\$_REQUEST['c'])" "$RT" \
  && grep -Fq "\$req_c === 'session'" "$RT" \
  && ok "needRole 登录页豁免按 c/a 解析判定（带附加参数不再死循环）" \
  || bad "needRole 仍用 QUERY_STRING 全等判断登录页"

# ── Smarty 5 命名空间异常类原生兼容 PHP 8，不重声明 Exception::$line ──
SMARTY_COMPILER_EXCEPTION="$ROOT/data/kangle/nodewww/webftp/framework/smarty/src/CompilerException.php"
grep -Fq 'namespace Smarty;' "$SMARTY_COMPILER_EXCEPTION" \
  && grep -Fq 'class CompilerException extends Exception' "$SMARTY_COMPILER_EXCEPTION" \
  && ! grep -Fq 'public $line = null' "$SMARTY_COMPILER_EXCEPTION" \
  && ok "Smarty 5 编译异常类使用命名空间且兼容 PHP 8" \
  || bad "Smarty 5 命名空间编译异常类缺失或不兼容 PHP 8"

# ── 模板 count() 入参在 PHP 8 下必须是数组 ──
grep -Fq 'is_array($subtempletes) ? $subtempletes : array()' "$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php" \
  && ok "kfinfo 的 subtempletes 在节点调用失败时降级为空数组" \
  || bad "kfinfo 模板 count(null) 在 PHP 8 下会 500"

# 站点行已被删除但会话仍存活时，main() 不会进入赋值分支；模板里的
# count($subtempletes) 仍会执行，因此必须在分支外先初始化为数组。
IDX_CTL="$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php"
grep -Fq '$subtempletes = array();' "$IDX_CTL" \
  && grep -Fq "assign('subtempletes', \$subtempletes)" "$IDX_CTL" \
  && ok "kfinfo 在站点行缺失时也为 subtempletes 兜底空数组" \
  || bad "站点行缺失时 kfinfo 仍会 count(null) 500"

# ── 页面缓存模块：视图目录曾被 .gitignore 误伤，模板不进版本库导致点击必 500 ──
grep -Fq '!data/kangle/nodewww/webftp/vhost/view/default/cache/' "$ROOT/.gitignore" \
  && ok ".gitignore 不再吞掉页面缓存视图目录" \
  || bad "页面缓存视图目录仍被忽略，安装包缺模板"
CACHE_TPL="$ROOT/data/kangle/nodewww/webftp/vhost/view/default/cache/cachefrom.html"
if [[ -f "$CACHE_TPL" ]] \
  && grep -Fq 'data-ep-call="cache_switch" data-ep-arg0="1"' "$CACHE_TPL" \
  && grep -Fq 'data-ep-call="cache_add"' "$CACHE_TPL" \
  && grep -Fq 'data-ep-call="cache_del"' "$CACHE_TPL"; then
  ok "页面缓存视图存在且接线开关/新增/删除"
else
  bad "页面缓存视图缺失或未接线操作"
fi
CACHE_CTL="$ROOT/data/kangle/nodewww/webftp/vhost/control/cache.ctl.php"
grep -Fq "\$ch['val']" "$CACHE_CTL" \
  && grep -Fq "\$ch['url']" "$CACHE_CTL" \
  && grep -Fq "\$ch['v']" "$CACHE_CTL" \
  && grep -Fq '$header = array();' "$CACHE_CTL" \
  && ok "页面缓存列表从元素属性取值并初始化 header" \
  || bad "页面缓存列表条件值恒为空或 header 未初始化"

# ── 域名 SSO：缺 domain 时 registerRole('dns','') 会抛异常 500 ──
grep -A12 'public function imLoginDomain()' "$ROOT/data/kangle/nodewww/webftp/admin/control/dnsdomain.ctl.php" \
  | grep -Fq "if (\$domain === '')" \
  && ok "imLoginDomain 缺域名时明确拒绝而非 500" \
  || bad "imLoginDomain 缺域名仍会抛未捕获异常"

# ── 用户端 PHP 设置：目标站点/版本校验 + 写操作强制 POST ──
PHPSET="$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php"
grep -Fq 'assertTargetIsSelf()' "$PHPSET" \
  && grep -Fq '/^php[0-9]{2,3}$/' "$PHPSET" \
  && grep -A3 'public function change()' "$PHPSET" | grep -Fq '$this->require_post();' \
  && grep -A3 'public function edit()' "$PHPSET" | grep -Fq '$this->require_post();' \
  && ok "phpset 目标站点归属/版本白名单校验并强制 POST" || bad "phpset 仍可越权或经 GET 写入"

# ── 文件管理/容器写操作强制 POST，删除/解压升级为口令确认 ──
FMC="$ROOT/data/kangle/nodewww/webftp/admin/control/filemanager.ctl.php"
[ "$(grep -c '\$this->require_post();' "$FMC")" -ge 11 ] \
  && [ "$(grep -c '\$this->require_post();' "$ROOT/data/kangle/nodewww/webftp/admin/control/docker.ctl.php")" -ge 3 ] \
  && ok "文件管理 11 个写操作与容器启停重启均强制 POST" || bad "仍有文件/容器写操作可经 GET 触发"
grep -Fq "'delete'      => CSRF_REAUTH_STRICT" "$RT" \
  && grep -Fq "'extract'     => CSRF_REAUTH_STRICT" "$RT" \
  && grep -Fq 'function reauthPost' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/filemanager/utils.js" \
  && ok "文件删除/解压升级为强制口令确认并接入口令弹层" || bad "文件删除/解压仍为不拦截的 GRACE 档"

# ── DNS/证书/多节点/证书分发/计划任务删除：强制口令确认 + 只接受 POST ──
ACME_CTL="$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php"
MANYNODE_CTL="$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php"
CERTDEPLOY_CTL="$ROOT/data/kangle/nodewww/webftp/admin/control/certdeploy.ctl.php"
! grep -Fq 'CSRF_REAUTH_GRACE' "$RT" \
  && grep -Fq "'dnsconfigDelete'    => CSRF_REAUTH_STRICT" "$RT" \
  && grep -Fq "'dnsRecordDel'       => CSRF_REAUTH_STRICT" "$RT" \
  && grep -Fq "'remove'             => CSRF_REAUTH_STRICT" "$RT" \
  && grep -Fq "'del'          => CSRF_REAUTH_STRICT" "$RT" \
  && grep -Fq "'toggle'       => CSRF_REAUTH_STRICT" "$RT" \
  && ok "宽限档已移除，DNS/证书/多节点删除动作全部强制二次确认" \
  || bad "仍有删除动作处于「未提供口令也放行」的宽限档"
grep -A2 'public function dnsconfigDelete()' "$ACME_CTL" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function dnsRecordDel()' "$ACME_CTL" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function del()' "$MANYNODE_CTL" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function toggle()' "$MANYNODE_CTL" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function del()' "$CERTDEPLOY_CTL" | grep -Fq '$this->require_post();' \
  && ok "DNS/证书/多节点/分发删除动作强制 POST（GET 不能绕过口令）" \
  || bad "仍有删除动作可由 GET 触发，绕过二次确认"
grep -Fq 'data-ep-reauth' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/manynode/pagelist.html" \
  && grep -Fq 'data-ep-reauth' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/certdeploy/list.html" \
  && grep -Fq 'function bindFormReauth' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/common/reauth.js" \
  && grep -Fq 'window.epReauthGo' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/common/reauth.js" \
  && grep -Fq 'window.epReauthPost' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/acmessl/dnsconfig.html" \
  && grep -Fq 'window.epReauthPost' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/acmessl/dns.html" \
  && grep -Fq 'window.epReauthPost' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/admincron/list.html" \
  && ok "删除类操作前端全部接入口令弹层" || bad "仍有前端入口未弹口令"

# ── API 签名防重放 + 可选 HTTPS 强制 ──
grep -Fq 'ep_api_nonce_consume' "$ROOT/data/kangle/nodewww/webftp/api/index.php" \
  && grep -Fq 'abs(time() - $ts) > 300' "$ROOT/data/kangle/nodewww/webftp/api/index.php" \
  && grep -Fq 'ep_api_https_required' "$RT" \
  && grep -Fq '$r = time() .' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
  && ok "API 签名内嵌时间戳并做一次性判重，可强制 HTTPS" || bad "API 签名仍可无限重放"

# ── API 判重落共享库（多机部署） + fpm 容器重启前身份校验 ──
grep -Fq 'function ep_api_nonce_db_consume' "$RT" \
  && grep -Fq 'CREATE TABLE IF NOT EXISTS ep_api_nonce' "$RT" \
  && grep -Fq 'INSERT INTO ep_api_nonce (nonce_hash, created_at) VALUES (?, ?)' "$RT" \
  && ok "API 防重放判重写入共享业务库（多机部署同样生效）" \
  || bad "API 防重放仍只存在本机"

# ── API 签名 v2：参数级 HMAC + 滚动升级兼容窗口 ──
grep -Fq 'function ep_api_sig2_payload' "$RT" \
  && grep -Fq 'EPAPI2' "$RT" \
  && grep -Fq 'hash_hmac' "$RT" \
  && ok "API v2 签名覆盖方法/控制器/动作/参数" || bad "API 仍只签动作"
grep -Fq '$s2 = ep_request_str' "$ROOT/data/kangle/nodewww/webftp/api/index.php" \
  && grep -Fq 'ep_api_legacy_sig_allowed()' "$ROOT/data/kangle/nodewww/webftp/api/index.php" \
  && grep -Fq "array('a', 'c', 'r', 's', 's2')" "$ROOT/data/kangle/nodewww/webftp/api/index.php" \
  && ok "API 服务端优先校验 v2，v1 默认拒绝" || bad "API 服务端仍无条件接受 v1"
grep -Fq 'function ep_api_merge_json_body' "$ROOT/data/kangle/nodewww/webftp/api/index.php" \
  && grep -Fq 'ep_api_merge_json_body($had_body)' "$ROOT/data/kangle/nodewww/webftp/api/index.php" \
  && grep -Fq 'if ($had_body)' "$ROOT/data/kangle/nodewww/webftp/api/index.php" \
  && ok "API JSON 正文在 v2 验签前并入参数，正文篡改无法绕过 HMAC" \
  || bad "API JSON 正文仍在验签后合并，存在正文篡改绕过签名风险"
grep -Fq 'ep_api_sig2($skey, $this->callName' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
  && grep -Fq "ep_api_sig2(\$skey, 'list_vh'" "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
  && grep -Fq "ep_api_sig2(\$skey, 'getflow'" "$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php" \
  && ok "主控与手工 API 调用均携带 v2 签名" || bad "仍有调用方只发 v1"
grep -Fq 'EP_API_ALLOW_LEGACY_SIG' "$RT" \
  && ok "滚动升级兼容窗口可显式开启" || bad "缺少 v1 兼容开关"

# ── HTTP 认证：站点名/用户名白名单 + 原子写 + 弱口令拦截 ──
HA="$ROOT/data/kangle/nodewww/webftp/framework/api/httpauth.api.php"
grep -Fq 'private function validVhost' "$HA" \
  && grep -Fq 'private function validUser' "$HA" \
  && grep -Fq 'private function validPassword' "$HA" \
  && ok "HTTP 认证入口校验站点名/用户名/口令长度" || bad "HTTP 认证仍接受任意站点名"
grep -Fq '$tmp = $filename' "$HA" \
  && grep -Fq 'rename($tmp, $filename)' "$HA" \
  && ok "HTTP 认证文件原子替换" || bad "HTTP 认证文件仍先截断再写"
grep -Fq 'strlen($passwd) < 8' "$ROOT/data/kangle/nodewww/webftp/vhost/control/httpauth.ctl.php" \
  && grep -Fq 'minlength="8"' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/httpauth/index.html" \
  && ok "HTTP 认证密码至少 8 位（前后端一致）" || bad "HTTP 认证密码长度未约束"
grep -Fq "crypt_type' => 'smd5'" "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "HTTP 认证哈希格式与 Kangle 模块一致（smd5）" || bad "HTTP 认证哈希格式与模块不一致"

# ── 外部命令超时：备份锁 / ACME worker ──
grep -Fq 'private function withTimeout' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && grep -Fq 'exec($this->withTimeout(' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "备份外部命令有 OS 级超时" || bad "备份命令挂起会长期占用备份锁"
grep -Fq 'EP_ACME_TIMEOUT' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && grep -Fq 'acme.sh 执行超时' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && ok "ACME 外部命令有超时兜底" || bad "ACME 挂起会占用 FPM worker"
PHPSET_CTL="$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php"
grep -Fq 'private function isPhpFpmContainer' "$PHPSET_CTL" \
  && grep -Fq 'com.docker.compose.service' "$PHPSET_CTL" \
  && grep -Fq 'com.nextpanel.role' "$PHPSET_CTL" \
  && ok "fpm 容器重启前核对 compose 服务名与 infra 标签" \
  || bad "fpm 容器重启仍只做名称格式校验"

# ── SET PASSWORD 与动态标识符转义 ──
grep -Fq 'private function quoteStr' "$ROOT/data/kangle/nodewww/webftp/framework/lib/mysqlDbProduct.lib.php" \
  && grep -Fq 'quoteStr($passwd)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/mysqlDbProduct.lib.php" \
  && grep -Fq 'prepare(' "$ROOT/data/kangle/nodewww/webftp/framework/lib/flow.lib.php" \
  && ok "SET PASSWORD 加引号转义，流量表名白名单并改预处理" || bad "SQL 拼接仍存在未转义密码/标识符"

# MySQL 8.0.11 移除 PASSWORD()：改库口令必须走 ALTER USER，否则站点改密必然失败，
# fixPriv 还会静默返回 true 把错误口令写进节点配置，重启后面板锁库。
grep -Fq 'ALTER USER ' "$ROOT/data/kangle/nodewww/webftp/framework/lib/mysqlDbProduct.lib.php" \
  && grep -Fq 'ALTER USER ' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ! grep -Fq 'IDENTIFIED WITH mysql_native_password' "$ROOT/data/kangle/nodewww/webftp/framework/lib/mysqlDbProduct.lib.php" \
  && ! grep -Fq 'IDENTIFIED WITH mysql_native_password' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ! grep -Fq '= PASSWORD(' "$ROOT/data/kangle/nodewww/webftp/framework/lib/mysqlDbProduct.lib.php" \
  && ! grep -Fq '= PASSWORD(' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "改库口令改用 ALTER USER 并沿用默认认证插件（兼容 MySQL 8.4）" \
  || bad "仍使用已移除的 PASSWORD() 或硬编码 native 插件（MySQL 8.4 改密失败）"

# MySQL 8 的 mysql.user 只有 authentication_string；迁移必须回填哈希而不是当明文再哈希。
grep -Fq "authentication_string AS Password" "$ROOT/data/kangle/nodewww/webftp/framework/lib/mysqlDbProduct.lib.php" \
  && grep -Fq "caching_sha2_password" "$ROOT/data/kangle/nodewww/webftp/framework/lib/mysqlDbProduct.lib.php" \
  && ok "迁移密码按 authentication_string + 插件哈希回填" \
  || bad "迁移仍读取已删除的 Password 列/把哈希当明文"

# ── 失败原因等自由文本转义 ──
grep -Fq '{{$ev.reason|escape}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/health/list.html" \
  && grep -Fq '{{$b.last_error|escape}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/acmessl/dnsconfig.html" \
  && ok "节点/证书失败原因按 HTML 上下文转义" || bad "失败原因仍原样输出（存储型 XSS）"

# ── 站点端文件管理/备份写操作强制 POST ──
WF_CTL="$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php"
WF_JS="$ROOT/data/kangle/nodewww/webftp/vhost/view/default/webftp/utils.js"
SH_CTL="$ROOT/data/kangle/nodewww/webftp/vhost/control/shell.ctl.php"
COMMON_JS="$ROOT/data/kangle/nodewww/webftp/style/common.js"
[[ "$(grep -c 'require_post();' "$WF_CTL")" -ge 12 ]] \
  && grep -Fq "ep_post_json('?c=webftp&a=compress'" "$WF_JS" \
  && grep -Fq "ep_post_go('?c=webftp&a=rm'" "$WF_JS" \
  && ! grep -Eq "window\.location *= *'\?c=webftp&a=(rm|mkdir|rename|readonly|parse)" "$WF_JS" \
  && grep -Fq 'function ep_post_go' "$COMMON_JS" \
  && grep -Fq 'function ep_post_json' "$COMMON_JS" \
  && ok "站点端文件管理写操作强制 POST，前端改用带 token 的 POST" || bad "站点端文件操作仍可由 GET 触发"
[[ "$(grep -c 'require_post();' "$SH_CTL")" -ge 6 ]] \
  && ok "站点端备份/恢复/数据库导入导出强制 POST" || bad "站点端备份类操作仍可由 GET 触发"

# ── 全量写操作强制 POST：GET 不再能触发有副作用的动作 ──
WEBROOT="$ROOT/data/kangle/nodewww/webftp"
grep -A2 'public function setSshPort()' "$WEBROOT/admin/control/host.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function changeRootPassword()' "$WEBROOT/admin/control/host.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function save()' "$WEBROOT/admin/control/admincron.ctl.php" | grep -Fq 'requirePost()' \
  && grep -A2 'public function dnsconfigSave()' "$WEBROOT/admin/control/acmessl.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function apply()' "$WEBROOT/admin/control/acmessl.ctl.php" | grep -Fq '$this->require_post();' \
  && ok "宿主/计划任务/证书签发等写操作强制 POST" || bad "仍有高危写操作可经 GET 触发"
grep -A2 'public function addBanip()' "$WEBROOT/vhost/control/banip.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function delBanurlAll()' "$WEBROOT/vhost/control/whitelist.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function add()' "$WEBROOT/vhost/control/domain.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function save()' "$WEBROOT/vhost/control/realip.ctl.php" | grep -Fq '$this->require_post();' \
  && ok "站点端防护/域名/真实IP写操作强制 POST" || bad "站点端仍有写操作可经 GET 触发"
grep -A2 'public function anticcDel()' "$WEBROOT/vhost/control/anticc.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function cacheAdd()' "$WEBROOT/vhost/control/cache.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function mimeUpdate()' "$WEBROOT/vhost/control/mime.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function antiuploadStart()' "$WEBROOT/vhost/control/antiupload.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function slaveAdd()' "$WEBROOT/admin/control/slave.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function bindInstall()' "$WEBROOT/admin/control/bind.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A3 "ep_request_str('op') === 'change'" "$WEBROOT/vhost/control/index.ctl.php" | grep -Fq 'require_post();' \
  && grep -Fq "a=domainDel' method='post'" "$WEBROOT/admin/view/default/domain/domainfrom.html" \
  && grep -Fq "type:'POST'" "$WEBROOT/vhost/view/default/js/anticc.js" \
  && grep -B2 'a=slaveAdd' "$WEBROOT/admin/view/default/slave/pagelist.html" | grep -Fq "type:'post'" \
  && ok "旧版配置类写操作与保留域名/辅节点增删全部强制 POST" \
  || bad "仍有旧版写操作可经 GET 触发"
# 线路同步/缓存清理/数据迁移子步骤同样会改配置或搬数据，必须只接受 POST：
# 这些动作此前未声明 require_post，csrf_guard 对 GET 直接放行，可被跨站触发。
grep -A2 'public function viewsAdd()' "$WEBROOT/admin/control/views.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function viewsSync()' "$WEBROOT/admin/control/views.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -B1 "a=viewsSync" "$WEBROOT/admin/view/default/scripts/view.js" | grep -Fq "type: 'post'" \
  && grep -A2 'public function cacheclean()' "$WEBROOT/vhost/control/cacheclean.ctl.php" | grep -Fq '$this->require_post();' \
  && ok "线路同步与缓存清理写操作强制 POST" || bad "线路同步/缓存清理仍可经 GET 触发"
# /etc/cron.d 下的远程备份任务：直接截断写入会在磁盘满时留下残缺 cron 行，
# 必须先写同目录临时文件、校验长度后再 rename。
REMOTE_API="$WEBROOT/framework/api/remotestorage.api.php"
grep -Fq "EP_BACKUP_REMOTE_CRON_FILE . '.tmp.'" "$REMOTE_API" \
  && grep -Fq 'rename($tmp, EP_BACKUP_REMOTE_CRON_FILE)' "$REMOTE_API" \
  && ok "远程备份 cron 原子替换" || bad "远程备份 cron 仍直接截断写入"
MIG_CTL="$WEBROOT/admin/control/migrate.ctl.php"
MIG_MISS=""
for mig_a in migrateWeb migrateSql migrateWebWget migrateSqlWget migrateWebRestore migrateSqlRestore; do
  grep -A2 "public function ${mig_a}(" "$MIG_CTL" | grep -Fq '$this->require_post();' || MIG_MISS="$MIG_MISS $mig_a"
done
[ -z "$MIG_MISS" ] \
  && ok "数据迁移各子步骤强制 POST" || bad "迁移子步骤可经 GET 触发:$MIG_MISS"
grep -A2 'public function addLocalname()' "$WEBROOT/admin/control/manynode.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -Fq "strtoupper(\$_SERVER['REQUEST_METHOD']) === 'POST'" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "var_export((string) \$domain, true)" "$WEBROOT/framework/api/utils.api.php" \
  && grep -Fq "preg_match('/^[A-Za-z0-9*._-]+\$/', \$domain_name)" "$WEBROOT/admin/control/domain.ctl.php" \
  && grep -Fq '{{$row|escape}}' "$WEBROOT/admin/view/default/domain/domainfrom.html" \
  && ok "保留域名配置写入改用 var_export，名称入口/回显均已收敛" \
  || bad "保留域名仍可注入配置源码或页面"
grep -Fq 'var_export((string) $key, true)' "$WEBROOT/framework/api/utils.api.php" \
  && grep -Fq 'var_export((string) $node[$keyname], true)' "$WEBROOT/framework/api/utils.api.php" \
  && grep -Fq "array(strval(\$vh['name']))" "$WEBROOT/framework/api/shell.api.php" \
  && grep -Fq "array(strval(\$domain['name']))" "$WEBROOT/framework/api/shell.api.php" \
  && ok "节点/设置配置与 CDN vhost XML 生成均改用安全字面量/转义" \
  || bad "配置源码或 XML 仍直接拼接变量"
grep -Fq 'path_segments($this->getusrfile($dir, $curdir))' "$WEBROOT/vhost/control/webftp.ctl.php" \
  && grep -Fq 'if (is_link($walk))' "$WEBROOT/vhost/control/webftp.ctl.php" \
  && grep -Fq '$this->assertNoSymlinkRel($rel);' "$WEBROOT/vhost/control/webftp.ctl.php" \
  && grep -Fq 'private function treeHasSymlink' "$WEBROOT/framework/api/filemanager.api.php" \
  && grep -Fq "(\$attr[0] === 'l'" "$WEBROOT/framework/api/filemanager.api.php" \
  && ok "站点路径逐段软链校验；压缩/解压均拒绝符号链接" \
  || bad "文件管理仍可经符号链接越界"
for pair in "admin/control/manynode.ctl.php:testNode" "admin/control/nodes.ctl.php:testDnsdun" \
            "admin/control/backup.ctl.php:testFtp" "admin/control/backupremote.ctl.php:testRemote" \
            "admin/control/notify.ctl.php:testSend" "admin/control/product.ctl.php:syncCdn"; do
  tf="${pair%%:*}"; tfn="${pair##*:}"
  if grep -A3 "public function ${tfn}()" "$WEBROOT/$tf" | grep -q 'require_post()'; then
    ok "${tfn} 强制 POST"
  else
    bad "${tfn} 仍是 GET 可写"
  fi
done
grep -A3 'public function add()' "$WEBROOT/vhost/control/ssi.ctl.php" | grep -q 'require_post()' \
  && ok "SSI 映射新增强制 POST" || bad "SSI 映射新增仍可 GET 写入"
grep -B3 'a=testNode' "$WEBROOT/admin/view/default/scripts/manynode.js" | grep -q "type:'post'" \
  && grep -Fq "type:'post',url:'?c=nodes&a=testDnsdun'" "$WEBROOT/admin/view/default/nodes/addnode.html" \
  && grep -Fq "\$.post('?c=backup&a=testFtp'" "$WEBROOT/admin/view/default/backup/index.html" \
  && ok "连通性测试前端改用 POST（FTP 口令不再进 URL）" \
  || bad "连通性测试仍以 GET 携带参数"
! grep -Eq "type:\s*'get'" "$WEBROOT/vhost/view/default/js/banip.js" \
  && ! grep -Eq "type:\s*'get'" "$WEBROOT/vhost/view/default/js/whitelist.js" \
  && ! grep -Eq "type:\s*'get'" "$WEBROOT/vhost/view/default/js/domain.js" \
  && grep -Fq "jQuery.post('?c=banip&a=addBanip&ajax=1'" "$WEBROOT/vhost/view/default/js/connection.js" \
  && grep -Fq 'data-ep-post="?c=httpauth&amp;a=sync"' "$WEBROOT/vhost/view/default/httpauth/index.html" \
  && grep -Fq 'data-ep-post="?c=cron&amp;a=sync"' "$WEBROOT/vhost/view/default/cron/index.html" \
  && ok "前端写操作全部改为 POST（含连接页封禁/HTTP认证/计划任务）" \
  || bad "前端仍有 GET 写请求"
grep -A10 'public function install()' "$WEBROOT/vhost/control/webapp.ctl.php" | grep -Fq 'require_post();' \
  && grep -A2 'public function refreshDbUsed()' "$WEBROOT/vhost/control/index.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -Fq '$.post("?c=index&a=refreshDbUsed"' "$WEBROOT/vhost/view/default/kfinfo.html" \
  && grep -A2 'public function sslRewrite()' "$WEBROOT/vhost/control/ssl.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function http2()' "$WEBROOT/vhost/control/ssl.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -A2 'public function rebootSystem()' "$WEBROOT/admin/control/index.ctl.php" | grep -Fq '$this->require_post();' \
  && grep -Fq 'escapeshellarg($dir)' "$WEBROOT/admin/control/backup.ctl.php" \
  && grep -Fq 'fetch("?c=nodes&a=reboot",{method:"POST"' "$WEBROOT/admin/control/nodes.ctl.php" \
  && grep -Fq 'a=sslForm' "$WEBROOT/admin/view/default/security/ssl.html" \
  && grep -Fq '$.post(url, {}, function(ret)' "$WEBROOT/admin/view/default/migrate/addfrom.html" \
  && ok "应用安装/SSL开关/容量刷新/重启/备份命令/迁移均走 POST 且转义" \
  || bad "仍有 GET 写入口或未转义的命令拼接"

# 站点端删除绑定域名：domain 会拼进 doc_root 下的 .crt/.key 路径并 unlink，
# 必须先按绑定口径校验，不能拿原始请求参数直接拼路径（../ 可删除站点外文件）。
grep -A24 'public function del()' "$WEBROOT/vhost/control/domain.ctl.php" | grep -Fq 'checkDomain($domain)' \
  && ! grep -Fq "\$user['doc_root'] . '/' . \$_REQUEST['domain'] . '.crt'" "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "删除绑定域名前校验域名，证书路径不再使用原始请求参数" \
  || bad "删除绑定域名仍可用 ../ 删除站点外 .crt/.key"
grep -Fq "ep_request_str('certificate', '', null, false)" "$WEBROOT/vhost/control/ssl.ctl.php" \
  && ok "SSL 证书入参数组兜底（防 PHP 8 TypeError 500）" \
  || bad "SSL 证书入参仍可能以数组触发 500"

# 文件管理远程下载 / 数据库导入：请求参数会拼进服务器文件路径。
grep -Fq 'basename($filename) !== $filename' "$WEBROOT/vhost/control/shell.ctl.php" \
  && grep -Fq "filterParam(isset(\$_REQUEST['file']) ? \$_REQUEST['file'] : '', 'path')" "$WEBROOT/vhost/control/shell.ctl.php" \
  && ok "下载文件名限单段、数据库导入路径拒绝 .." \
  || bad "shell 下载/导入仍可借 ../ 越出站点目录"

# HTTP 认证用户名按 `user:hash` 写入 htpasswd：':' 会改字段、'#' 会变注释行。
grep -Fq 'private function validUser' "$WEBROOT/vhost/control/httpauth.ctl.php" \
  && grep -Fq 'preg_match('"'"'/^[\p{L}\p{N}_.@\-]{1,32}$/u'"'"', $user)' "$WEBROOT/vhost/control/httpauth.ctl.php" \
  && ok "HTTP 认证用户名白名单（拒绝 : / # 破坏 htpasswd 字段）" \
  || bad "HTTP 认证用户名仍可注入 htpasswd 字段"

# 绑定域名的子目录会拼进 doc_root：copyIndexForUser 复制、伪静态 .htaccess 读写删。
grep -Fq 'path_is_safe_subpath(strval($subdir))' "$WEBROOT/vhost/control/domain.ctl.php" \
  && grep -Fq 'path_is_safe_subpath($dir)' "$WEBROOT/framework/api/vhost.api.php" \
  && grep -Fq 'path_is_safe_subpath($value)' "$WEBROOT/vhost/control/rewrites.ctl.php" \
  && ok "绑定子目录拒绝 ..（覆盖复制 index 与 .htaccess 读写删）" \
  || bad "子目录仍可借 .. 把文件落点带出站点目录"

# 词法校验挡不住软链：站点用户可把子目录或 index.html 换成悬空软链，
# copy() 会跟随链接以 root 覆盖宿主文件。复制前必须校验真实父目录在 docroot 内，
# 且目标本身不是链接。
grep -Fq 'is_link($filename)' "$WEBROOT/framework/api/vhost.api.php" \
  && grep -Fq "realpath(\$docroot . '/' . \$dir)" "$WEBROOT/framework/api/vhost.api.php" \
  && grep -Fq 'is_link($filename)' "$WEBROOT/framework/lib/vhostProduct.lib.php" \
  && ok "复制 index.html 前拒绝软链落点（防 root 跟随链接覆盖）" \
  || bad "copyIndexForUser 仍可能跟随站点用户预置的软链写宿主文件"

# verificationSkey 只允许定义一次：api/control/migrate.ctl.php 曾整段复制该函数，
# dispatch 加载时触发 Cannot redeclare，迁移 API 直接 fatal。
[ "$(grep -rl '^function verificationSkey' "$WEBROOT/api" 2>/dev/null | wc -l)" -eq 1 ] \
  && ok "API 验签函数单一实现（无重复声明 fatal）" \
  || bad "verificationSkey 存在重复定义，API 加载会 fatal"

# 入口 api/index.php 已验签并消费 nonce；控制器内再调一次会被同请求 static
# 记录判为重放，迁移 API 全部 403。
! grep -Fq 'if (!verificationskey())' "$WEBROOT/api/control/migrate.ctl.php" \
  && ok "迁移 API 不在控制器内重复验签（避免 nonce 重放误杀）" \
  || bad "迁移 API 控制器内重复验签，所有请求都会被判为重放"

# 迁移导出/清理把 vh 拼进临时目录后 unlink，必须拒绝穿越与空值。
grep -Fq 'path_is_safe_subpath($vh)' "$WEBROOT/framework/api/migrate.api.php" \
  && ok "迁移导出/清理的 vh 参数拒绝目录穿越" \
  || bad "migrate 仍可借 vh 删除临时目录外文件"

# 探测缓存键曾被替换成含 U+2026 省略号的残缺串，与文件头注释/运维清缓存
# 使用的真实键名不一致，缓存永远对不上。
grep -Fq "const CACHE_KEY = 'http3_support_cache';" "$WEBROOT/framework/api/http3.api.php" \
  && grep -Fq "const CACHE_KEY = 'safeline_probe_cache';" "$WEBROOT/framework/api/webwaf.api.php" \
  && ! grep -Fq "…" "$WEBROOT/framework/api/http3.api.php" \
  && ! grep -Fq "…" "$WEBROOT/framework/api/webwaf.api.php" \
  && ok "HTTP/3 与雷池探测缓存键为完整键名" \
  || bad "探测缓存键仍含省略号残缺字符"

# 非 vhost 类型的产品检查不进入 switch 分支，未初始化 $result 时 PHP 8 会告警。
grep -Fq '$result = false;' "$WEBROOT/admin/control/product.ctl.php" \
  && ok "产品检查结果变量已初始化" \
  || bad "product::check 仍可能读取未定义 \$result"

# 产品被删除后 getVhostProduct 返回 false，直接取 ['name'] 会告警。
grep -Fq "is_array(\$product_info) && isset(\$product_info['name'])" "$WEBROOT/admin/control/vhost.ctl.php" \
  && ok "站点详情读取产品名先判空" \
  || bad "站点详情仍对 false 取产品下标"

# SMTP 欢迎语失败分支曾在 fclose 之后读流元数据（PHP 8 TypeError）。
grep -Fq '$last = $this->smtpLastError($fp);' "$WEBROOT/framework/api/notify.api.php" \
  && ok "SMTP 失败原因在关闭连接前读取" \
  || bad "SMTP 仍对已关闭流调用 stream_get_meta_data"

# 流量库损坏/不可写时 new PDO 抛异常，必须以无数据降级而非整页 fatal。
grep -Fq '$this->pdo = false;' "$WEBROOT/framework/lib/flow.lib.php" \
  && grep -Fq '流量数据库不可用' "$WEBROOT/framework/lib/flow.lib.php" \
  && ok "流量库打开失败降级为无数据" \
  || bad "流量库异常仍会 fatal 打断统计页"

# Flow::upgrade 原实现每次构造都 ALTER ADD COLUMN flow_cache；init() 已含该列，
# 第二次访问起抛 duplicate column，用户首页/流量页 500。必须按 PRAGMA 只补缺失列。
FLOWLIB="$WEBROOT/framework/lib/flow.lib.php"
grep -Fq 'PRAGMA table_info(' "$FLOWLIB" \
  && ! grep -Fq 'ALTER TABLE flow_hour add column flow_cache' "$FLOWLIB" \
  && ok "流量库升级可重复执行（只补缺失列）" \
  || bad "流量库升级重复 ALTER，第二次访问会 500"

# 用户端 controltop/controlleft 没有对应模板且无任何调用方，直链必 SmartyException。
! grep -Fq 'controltop.html' "$WEBROOT/vhost/control/index.ctl.php" \
  && ! grep -Fq 'controlleft.html' "$WEBROOT/vhost/control/index.ctl.php" \
  && ok "用户端已移除无模板的 controltop/controlleft" \
  || bad "用户端 controltop/controlleft 仍会 500"

# DAO 首次连接会创建空 dns.db；createDnsDb 若只看 file_exists 就永远跳过建表。
UTILSAPI="$WEBROOT/framework/api/utils.api.php"
grep -Fq 'CREATE TABLE IF NOT EXISTS [domains]' "$UTILSAPI" \
  && grep -Fq 'CREATE TABLE IF NOT EXISTS [records]' "$UTILSAPI" \
  && grep -Fq 'CREATE TABLE IF NOT EXISTS [views]' "$UTILSAPI" \
  && ! grep -Fq 'if (!file_exists($dns_file))' "$UTILSAPI" \
  && ok "DNS 库建表幂等（空库/半套库可自动补齐）" \
  || bad "空 dns.db 存在时仍跳过建表，DNS 页面持续 500"

# 损坏/只读 dns.db：PHP 8 默认异常模式下 exec 抛 PDOException，
# 不捕获会击穿登录/升级流程；SILENT 模式下 exec 返回 false 也不能当成功。
grep -Fq 'catch (PDOException $e)' "$UTILSAPI" \
  && grep -Fq "setLastError('创建 DNS 数据库失败" "$UTILSAPI" \
  && grep -Fq '$ok === false' "$UTILSAPI" \
  && ok "DNS 库建表失败会中止并回报原因" \
  || bad "createDnsDb 失败仍返回成功或抛异常击穿登录/升级"

# 认证用户查询失败若写成空 htpasswd，会把站点全部认证用户清空。
grep -Fq '读取 HTTP 认证用户失败' "$WEBROOT/framework/api/httpauth.api.php" \
  && ok "认证用户查询失败不覆盖 htpasswd" \
  || bad "查询失败仍写空 htpasswd，全部认证用户被清空"

# 站点 cron 查询失败与「确实没有任务」必须区分，否则数据库抖动会删掉 cron XML。
grep -Fq '读取计划任务失败（数据库异常）' "$WEBROOT/framework/api/cron.api.php" \
  && ok "cron 查询失败不删除磁盘任务文件" \
  || bad "数据库抖动会误删站点 cron XML"

# 开机不足 1 小时时 days/hours 均为 0，累加 uptime 前必须先初始化。
grep -Fq "\$res = array('uptime' => '');" "$WEBROOT/framework/lib/sysinfo.lib.php" \
  && ok "系统信息 uptime 已初始化" \
  || bad "短运行时间机器的 uptime 仍读写未定义变量"

# tplenv.cfg.php 未随仓库发布，$GLOBALS['tplenv'] 常为未定义；站点首页
# hasEnv() 若直接 count() 会在 PHP 8 抛 TypeError 整页 500。
if grep -Fq "count(\$GLOBALS['tplenv'][\$templete])" "$WEBROOT/framework/api/tplenv.api.php"; then
  bad "模板环境检查仍对缺失配置 count()"
else
  ok "模板环境检查不再 count(null)"
fi
grep -Fq "isset(\$GLOBALS['tplenv']) && is_array(\$GLOBALS['tplenv'])" "$WEBROOT/framework/api/tplenv.api.php" \
  && ok "模板环境配置缺失安全降级" \
  || bad "模板环境配置缺失未归一为空数组"
grep -Fq "!is_array(\$arr) || !isset(\$arr[\$name])" "$WEBROOT/framework/api/tplenv.api.php" \
  && ok "模板环境规则逐层判空" \
  || bad "checkEnv 仍可能读取缺失规则"

# slavesGet() 只认关联数组；传位置参数会返回全部行，$slave['ns'] 读不到。
grep -Fq "array('server' => \$server, 'slave' => \$oldslave)" "$WEBROOT/framework/api/slave.api.php" \
  && grep -Fq "isset(\$slave['ns'])" "$WEBROOT/framework/api/slave.api.php" \
  && ok "辅节点更新按 DAO 契约取旧记录" \
  || bad "辅节点更新仍传错参数并把列表当单行"

# resetCrontab 刚 unset 的全局在失败分支被直接读取。
grep -Fq "isset(\$GLOBALS['cmd_run_error'])" "$WEBROOT/admin/control/func.ctl.php" \
  && ok "计划任务失败原因读取前判空" \
  || bad "resetCrontab 仍读取已 unset 的全局"

# 数据库巡检失败返回 false，直接取下标会告警。
grep -Fq "isset(\$dbisok['integrity_check'])" "$WEBROOT/admin/control/index.ctl.php" \
  && ok "管理首页数据库巡检结果判空" \
  || bad "管理首页仍对 false 取 integrity_check"

# 登录流程创建 DNS 库，目录不可写时 new PDO 抛异常不能打断整个请求。
grep -Fq '创建 DNS 数据库失败' "$WEBROOT/framework/api/utils.api.php" \
  && ok "DNS 库创建失败可降级" \
  || bad "DNS 库创建异常仍会 fatal"

# 防盗链表检测：原嵌套条件 BEGIN==DENY_PATH_TABLE 恒假，每次进页都重复建表。
if grep -Fq "if (\$table == BEGIN) {" "$WEBROOT/vhost/control/protection.ctl.php"; then
  bad "防盗链表存在恒假的嵌套判断"
else
  ok "防盗链表存在性判断已修正"
fi
grep -Fq "if (\$table == DENY_PATH_TABLE)" "$WEBROOT/vhost/control/protection.ctl.php" \
  && ok "防盗链表按目标表名判定" \
  || bad "防盗链表未按目标表名判定"
grep -Fq '$paths = array();' "$WEBROOT/vhost/control/protection.ctl.php" \
  && ok "防盗链规则列表已初始化" \
  || bad "无规则时 paths 未初始化"

# 限速页在无规则时模板仍 foreach $sp。
grep -Fq '$sp = array();' "$WEBROOT/vhost/control/speed.ctl.php" \
  && ok "限速规则列表已初始化" \
  || bad "无规则时 sp 未初始化"

# 站点被删除但会话仍在：getVhost 返回 false，不能对其写下标或写回会话。
grep -Fq 'if (is_array($user) && $user)' "$WEBROOT/vhost/control/index.ctl.php" \
  && ok "站点首页对缺失站点行判空" \
  || bad "站点首页仍对 false 写 node"
grep -Fq "ep_vhost_user(\$vhost)" "$WEBROOT/vhost/control/index.ctl.php" \
  && ok "module 动作会话读取判空" \
  || bad "module 动作仍直接读取会话"
grep -Fq "is_array(\$vhostinfo) && isset(\$vhostinfo['value'])" "$WEBROOT/vhost/control/index.ctl.php" \
  && ok "PHP 版本信息读取判空" \
  || bad "phpset 仍对 false 取 value"

# 产品列表：站点查询失败/未知产品类型不得解引用 false 或实例化抽象类。
grep -Fq "isset(\$vhost['product_id'])" "$WEBROOT/admin/control/product.ctl.php" \
  && ok "产品编辑页站点行判空" \
  || bad "产品编辑页仍对 false 取 product_id"
grep -Fq "method_exists(\$product, 'addExpireTime')" "$WEBROOT/admin/control/product.ctl.php" \
  && grep -Fq "method_exists(\$product, 'upgrade')" "$WEBROOT/admin/control/product.ctl.php" \
  && ok "产品动作对象判空" \
  || bad "产品动作仍直接解引用可能不存在的对象"

# proc_open 失败时 result() 必须把原因写回引用参数，否则恢复失败无任何提示。
grep -Fq "\$err = 'rs is not resource';" "$WEBROOT/framework/lib/process.lib.php" \
  && ok "进程启动失败原因写回 err" \
  || bad "进程启动失败原因只写局部变量"

# DAO 空条件调用：管理端以 array() 取「全部」时不得读未定义下标。
grep -Fq "is_array(\$where_arr) ? \$where_arr : array()" "$WEBROOT/framework/dao/servers.dao.php" \
  && grep -Fq "!empty(\$where_arr['server'])" "$WEBROOT/framework/dao/servers.dao.php" \
  && ok "DNS 服务器查询空条件安全" \
  || bad "serversGet 仍读取缺失 server 下标"
grep -Fq "is_array(\$arr) ? \$arr : array()" "$WEBROOT/framework/dao/domains.dao.php" \
  && ok "域名查询空条件安全" \
  || bad "getDomain 仍读取缺失 name 下标"

# 视图记录查询：原 SQL 拼成 view!='any'='any' 恒假，分视图记录写不进 zone。
grep -Fq '($any ? ' "$WEBROOT/framework/dao/records.dao.php" \
  && ok "分视图解析记录按 any 分支查询" \
  || bad "recordListByDomain 仍拼恒假 SQL"
if grep -Fq "\$where .= '!';" "$WEBROOT/framework/dao/records.dao.php"; then
  bad "recordListByDomain 仍残留链式比较拼接"
else
  ok "recordListByDomain 不再链式拼接"
fi
grep -Fq "is_array(\$where_arr) ? \$where_arr : array()" "$WEBROOT/framework/dao/records.dao.php" \
  && ok "解析记录查询空条件安全" \
  || bad "records DAO 仍读取缺失条件键"

# 产品保存：缺 speed_limit 不得告警；重名不得输出到响应体破坏后续跳转。
grep -Fq "isset(\$arr['speed_limit'])" "$WEBROOT/framework/dao/product.dao.php" \
  && ok "产品保存缺省带宽安全" \
  || bad "addProduct 仍直接乘缺失 speed_limit"
if grep -Fq "print_r(\$GLOBALS['last_error'])" "$WEBROOT/framework/api/vhostproduct.api.php"; then
  bad "产品重名仍 print_r 污染响应"
else
  ok "产品重名不再输出到响应体"
fi
grep -Fq "产品名不能为空" "$WEBROOT/framework/api/vhostproduct.api.php" \
  && ok "产品名缺失有明确错误" \
  || bad "产品名缺失仍读未定义下标"

# 健康探测：状态未落库时不得继续写事件/发通知，否则每轮重复翻转刷屏。
grep -Fq "if (daocall('healthnode', 'save', array(\$t['name'], \$save)) === false)" "$WEBROOT/framework/api/healthprobe.api.php" \
  && ok "健康探测状态写库失败即中止翻转" \
  || bad "健康探测忽略状态写库结果"

# 流量库降级时 getListflow 的 $result 必须先初始化。
grep -Fq '$result = false;' "$WEBROOT/framework/lib/flow.lib.php" \
  && ok "流量列表查询结果已初始化" \
  || bad "流量库不可用时读取未定义 result"

# 站点域名/模板变量页：会话缺少 user 行时回落数据库并判空。
grep -Fq "ep_vhost_user(\$vhost)" "$WEBROOT/vhost/control/domain.ctl.php" \
  && grep -Fq "!empty(\$user['cdn'])" "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "域名页会话与 CDN 标记判空" \
  || bad "域名页仍直接读取会话 user 行"
grep -Fq "isset(\$user['port']) && strpos(\$user['port'], 's')" "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "域名页 SSL 判断先判端口" \
  || bad "域名页仍对缺失 port 调用 strpos"

# 泛域名冲突检查：首段在域名中重复出现时（a.a.com / www.www.com），
# 全局 str_replace 会算成 `*.*.com`，从而绕过真实泛域名 *.a.com 的占用校验。
grep -Fq "\$domain2 = '*' . substr(\$domain, strpos(\$domain, '.'))" "$WEBROOT/vhost/control/domain.ctl.php" \
  && ! grep -Fq 'str_replace(substr($domain' "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "二级域名冲突检查精确替换首段为 *" \
  || bad "泛域名冲突检查仍全局替换首段（a.a.com 算成 *.*.com）"
grep -Fq "ep_vhost_user(\$vhost)" "$WEBROOT/vhost/control/tplenv.ctl.php" \
  && grep -Fq "isset(\$user['templete'])" "$WEBROOT/vhost/control/tplenv.ctl.php" \
  && ok "模板变量页会话读取判空" \
  || bad "模板变量页仍直接读取会话 user 行"

# MIME 列表为空时模板仍 foreach，必须初始化。
grep -Fq '$mime = array();' "$WEBROOT/vhost/control/mime.ctl.php" \
  && ok "MIME 规则列表已初始化" \
  || bad "无 MIME 规则时 mime 未初始化"

# 站点 user 行统一读取：会话缺失时回落数据库，杜绝 doc_root 退化为空串。
grep -Fq 'function ep_vhost_user(' "$WEBROOT/framework/runtime.php" \
  && ok "提供站点用户行统一读取函数" \
  || bad "缺少 ep_vhost_user"
for f in rewrites index domain tplenv ssl; do
  if grep -Fq "= \$_SESSION['user'][\$vhost];" "$WEBROOT/vhost/control/$f.ctl.php"; then
    bad "$f.ctl.php 仍直接读取会话 user 行"
  else
    ok "$(basename "$f.ctl.php") 会话 user 行已收口"
  fi
done
# 伪静态编辑：doc_root 为空时必须中止，不能把 .htaccess 写到站点目录之外。
grep -Fq "\$doc_root === ''" "$WEBROOT/vhost/control/rewrites.ctl.php" \
  && grep -Fq "\$doc_root . '/.htaccess'" "$WEBROOT/vhost/control/rewrites.ctl.php" \
  && ok "伪静态路径基于已校验的 doc_root" \
  || bad "伪静态仍可能写到站点目录外"
# 域名信息/绑定：DAO 失败返回 false 时不得直接取下标。
grep -Fq "is_array(\$ret) && !empty(\$ret[0])" "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "域名信息查询结果判空" \
  || bad "域名信息仍对 false 取 [0]"
grep -Fq "!is_array(\$vhostinfo) || !isset(\$vhostinfo['status'])" "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "域名占用判断先校验站点行" \
  || bad "域名占用判断仍对 false 取 status"
# 数据库容量刷新：会话缺失时不能把有额度的站点判成「无需刷新」。
grep -Fq '$db_quota = isset($user['"'"'db_quota'"'"'])' "$WEBROOT/vhost/control/index.ctl.php" \
  && ok "容量刷新读取站点额度判空" \
  || bad "容量刷新仍直接取会话 db_quota"

# 管理端重设密码：getVhost 失败返回 false 时不得对 false 写下标（PHP 8.1 弃用）。
grep -Fq "isset(\$GLOBALS['last_error']) && \$GLOBALS['last_error']" "$WEBROOT/admin/control/vhost.ctl.php" \
  && ok "站点删除错误信息读取判空" \
  || bad "del 仍直接读取未定义 last_error"
grep -Fq 'is_array($node) ? $node : array()' "$WEBROOT/admin/control/vhost.ctl.php" \
  && ok "重设密码站点行归一为数组" \
  || bad "randPassword 仍对 false 写 node 下标"
grep -Fq "!isset(\$node['db_quota']) || intval(\$node['db_quota']) == 0" "$WEBROOT/admin/control/vhost.ctl.php" \
  && ok "重设数据库密码配额判断已修正" \
  || bad "randDbPassword 配额判断仍是恒假的 && 条件"
# uid 是站点系统用户 ID，不是数据库账号；用错会把 ALTER USER 打到不存在的账号上。
grep -Fq "array('db_quota', 'uid', 'db_name', 'db_type')" "$WEBROOT/admin/control/vhost.ctl.php" \
  && grep -Fq '$db->password($db_name, $passwd)' "$WEBROOT/admin/control/vhost.ctl.php" \
  && ok "重设数据库密码使用 db_name 与 db_type" \
  || bad "randDbPassword 仍拿 uid 当数据库账号/默认 MySQL"
# 建站数据库账号不再固定 native 插件：面板 PHP 7.4 走 mysqlnd，自 7.2 起支持
# caching_sha2 握手；硬编码 native 会在 8.4 依赖已弃用插件、9.x 直接建号失败。
grep -Fq "' IDENTIFIED BY '" "$WEBROOT/framework/lib/mysqlDbProduct.lib.php" \
  && ! grep -Fq 'IDENTIFIED WITH mysql_native_password' "$WEBROOT/framework/lib/mysqlDbProduct.lib.php" \
  && ok "建站数据库账号沿用服务器默认认证插件" \
  || bad "建站仍硬编码 mysql_native_password"
# 迁移导出需兼容 5.6(Password) 与 8.x(authentication_string) 两种系统表结构。
grep -Fq "SELECT Password FROM user WHERE User=" "$WEBROOT/framework/lib/mysqlDbProduct.lib.php" \
  && ok "迁移导出兼容旧版 Password 列" \
  || bad "迁移导出不兼容 MySQL 5.6"
# 重建站点：查询失败时不得拿着缺 name 的残缺数组继续 sync。
if grep -A15 'function resync' "$WEBROOT/framework/api/vhost.api.php" | grep -Fq 'is_array($attr)'; then
  ok "重建站点查询失败即中止"
else
  bad "resync 仍对 getVhost 的 false 写 node 下标"
fi

# 访问控制页：关键字/内核表列表 DAO 失败返回 false，不能直接 foreach。
grep -Fq '$list = is_array($list) ? $list : array();' "$WEBROOT/admin/control/access.ctl.php" \
  && ok "过滤关键字导出判空" \
  || bad "saveFile 仍 foreach(false)"
grep -Fq "// 链不存在时模板仍引用 \$name，未初始化会告警并输出空值。" "$WEBROOT/admin/control/access.ctl.php" \
  && ok "过滤链名称已初始化" \
  || bad "filterFrom 的 name 未初始化"
grep -Fq '$tables = is_array($tables) ? $tables : array();' "$WEBROOT/admin/control/access.ctl.php" \
  && ok "访问控制内核表列表判空" \
  || bad "access 仍 foreach(false) 遍历内核表"
grep -Fq "// 无论表是否刚创建都要赋值，模板可能直接遍历 \$ips。" "$WEBROOT/admin/control/access.ctl.php" \
  && ok "IP 封禁列表始终赋值" \
  || bad "ip() 首次进入时 ips 未赋值"
grep -Fq 'isset($c[1]['"'"'host'"'"'])' "$WEBROOT/admin/control/hostcdn.ctl.php" \
  && ok "CDN 链子节点判空" \
  || bad "hostcdn 仍直接取缺失子节点"
grep -Fq '$tables = is_array($tables) ? $tables : array();' "$WEBROOT/admin/control/hostcdn.ctl.php" \
  && ok "CDN 表列表判空" \
  || bad "hostcdn 仍 foreach(false) 遍历表"

# bind 初始化失败原因全局变量可能从未设置，直接读取会告警并吞掉真实原因。
grep -Fq 'isset($GLOBALS['"'"'bind_error_msg'"'"'])' "$WEBROOT/admin/control/bind.ctl.php" \
  && ok "bind 失败原因读取判空" \
  || bad "bind 初始化仍直接读取未定义全局"
if grep -Fq "\$GLOBALS['bind_error_msg'] ? \$GLOBALS['bind_error_msg']" "$WEBROOT/admin/control/bind.ctl.php"; then
  bad "bind 仍残留未判空的三元表达式"
else
  ok "bind 失败原因统一走 errMsg()"
fi
# 从服务器节点计数：DAO 失败返回 false。
grep -Fq '$json['"'"'count'"'"'] = is_array($slaves) ? count($slaves) : 0;' "$WEBROOT/admin/control/slave.ctl.php" \
  && ok "从服务器计数判空" \
  || bad "slaveGet 仍 count(false)"
# 线路同步：bind 目录取不到时不能拼成相对路径误判。
grep -Fq "\$bind_dir === '' || !file_exists(\$bind_dir . 'sbin/named')" "$WEBROOT/admin/control/views.ctl.php" \
  && ok "线路同步安装目录判空" \
  || bad "viewsSync 仍拼接 false 安装目录"

# last_error 在读取前可能被 unset 或从未设置，失败分支必须判空。
grep -Fq "unset(\$GLOBALS['last_error']);" "$WEBROOT/admin/control/vhostproduct.ctl.php" \
  && grep -Fq "isset(\$GLOBALS['last_error']) && \$GLOBALS['last_error']" "$WEBROOT/admin/control/vhostproduct.ctl.php" \
  && ok "产品新增失败原因读取判空" \
  || bad "vhostproduct 新增失败仍读取已 unset 的全局"
grep -Fq "\$detail = isset(\$GLOBALS['last_error'])" "$WEBROOT/framework/lib/vhostProduct.lib.php" \
  && ok "站点同步失败原因读取判空" \
  || bad "vhostProduct::sync 仍拼接未定义 last_error"
grep -Fq "isset(\$GLOBALS['last_error']) ? strval(\$GLOBALS['last_error']) : ''" "$WEBROOT/admin/control/nodes.ctl.php" \
  && ok "节点页错误信息读取判空" \
  || bad "nodes.ctl 仍直接读取 last_error"
grep -Fq "\$err = isset(\$GLOBALS['last_error'])" "$WEBROOT/framework/api/restore.api.php" \
  && ok "恢复流程重建失败原因判空" \
  || bad "restore.api 仍直接读取 last_error"

# 会话错误可能在失败路径上从未写入，表单回填必须判空。
grep -Fq "isset(\$_SESSION['last_error']) ? \$_SESSION['last_error'] : '保存失败'" "$WEBROOT/admin/control/vhostproduct.ctl.php" \
  && ok "产品表单会话错误判空" \
  || bad "addProductFrom 仍直接读取会话错误"
# HSTS 概览字段与 vhostinfo 首行都必须判空。
grep -Fq "is_array(\$port_ok) && !empty(\$port_ok['ok'])" "$WEBROOT/vhost/control/hsts.ctl.php" \
  && grep -Fq "!empty(\$overview['global']['enabled'])" "$WEBROOT/vhost/control/hsts.ctl.php" \
  && ok "HSTS 概览字段判空" \
  || bad "HSTS 概览仍直接取可能缺失的键"
grep -Fq "is_array(\$info) && !empty(\$info[0]) && isset(\$info[0]['value'])" "$WEBROOT/vhost/control/hsts.ctl.php" \
  && ok "HSTS 域名信息首行判空" \
  || bad "hsts 仍对 false 取 info[0]"
# 域名替换分支读取证书绑定时同样要判空。
grep -Fq "is_array(\$ret) && !empty(\$ret[0]) && isset(\$ret[0]['value'])" "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "域名替换证书绑定判空" \
  || bad "domain 仍对 false 取 ret[0]"

# 无规则时模板仍遍历 $sql；站点行缺失时 doc_root 不能退化为根目录。
grep -Fq '$sql = array();' "$WEBROOT/vhost/control/antisql.ctl.php" \
  && ok "防注入列表已初始化" \
  || bad "antisql 无规则时 sql 未初始化"
grep -Fq "if (\$doc_root !== '') {" "$WEBROOT/vhost/control/anticc.ctl.php" \
  && grep -Fq "\$raw = @file_get_contents(\$doc_root . '/access.xml');" "$WEBROOT/vhost/control/anticc.ctl.php" \
  && ok "CC 防护 doc_root 判空" \
  || bad "anticc 仍用空 doc_root 拼根路径"
grep -Fq "\$filename_attr = isset(\$ch['filename'])" "$WEBROOT/vhost/control/antiupload.ctl.php" \
  && ok "上传防护残链属性判空" \
  || bad "antiupload 仍直接取 filename 属性"

# 回源串缺端口时 substr 负长度会算出空子目录；站点行缺 domain 键会告警并误报限制。
grep -Fq '$start === false || $end === false || $end2 === false' "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "回源串不完整时不再截断" \
  || bad "domain 仍用 false 偏移截断回源串"
grep -Fq "!isset(\$user['domain'])" "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "绑定域名配额键判空" \
  || bad "domain 仍直接读 user[domain]"
# 未绑定 PHP 时 php_name 为空，原实现拼出 /vhs/kangle/ext//php-templete.ini。
grep -Fq "\$this->php_name = (is_array(\$vhostinfo)" "$WEBROOT/vhost/control/phpset.ctl.php" \
  && ok "PHP 版本取值判空" \
  || bad "phpset 仍直接取 php_name"
grep -Fq "\$templete_file === '' ? false : @file_get_contents" "$WEBROOT/vhost/control/phpset.ctl.php" \
  && ok "PHP 模板路径判空" \
  || bad "phpset 仍用空 php_name 拼路径"

# SSL 页面读取站点失败时不得把 false 当数组，统一走 ep_vhost_user 归一。
grep -Fq "\$user = ep_vhost_user(\$vhost);" "$WEBROOT/vhost/control/ssl.ctl.php" \
  && grep -Fq "站点信息读取失败，请刷新后重试" "$WEBROOT/vhost/control/ssl.ctl.php" \
  && ok "SSL 页面站点行读取失败有明确提示" \
  || bad "ssl 仍直接使用 getVhost 的 false"
grep -Fq "!isset(\$user['port']) || strpos(strval(\$user['port']), 's') === false" "$WEBROOT/vhost/control/ssl.ctl.php" \
  && ok "SSL 端口键判空" \
  || bad "ssl 仍直接 strpos(user[port])"
grep -Fq "isset(\$user['http2']) ? \$user['http2'] : 0" "$WEBROOT/vhost/control/ssl.ctl.php" \
  && ok "SSL http2 键判空" \
  || bad "ssl 仍直接取 user[http2]"
# SSI 规则查询失败时 foreach(false) 会告警。
grep -Fq "if (!is_array(\$maps)) {" "$WEBROOT/vhost/control/ssi.ctl.php" \
  && grep -Fq "is_array(\$map) && isset(\$map['name'])" "$WEBROOT/vhost/control/ssi.ctl.php" \
  && ok "SSI 规则列表判空" \
  || bad "ssi 仍 foreach(false) 或直接取 map[name]"
# php_get_version 返回 false 时 array_key_exists / count 会 TypeError。
grep -Fq "if (!is_array(\$versions)) {" "$WEBROOT/vhost/control/index.ctl.php" \
  && ok "PHP 版本列表判空（首页）" \
  || bad "index.phpset 仍直接 array_key_exists"
grep -Fq "\$versions = is_array(\$versions) ? \$versions : array();" "$WEBROOT/modules/php/php.php" \
  && grep -Fq "!is_array(\$ver) || !array_key_exists(\$v, \$ver)" "$WEBROOT/modules/php/php.php" \
  && ok "PHP 版本列表判空（模块）" \
  || bad "php 模块仍 count/array_key_exists(false)"

# php_precreate 重建时 get2 失败返回 false，直接取 value 会告警。
grep -Fq "is_array(\$vhostinfo) && isset(\$vhostinfo['value'])" "$WEBROOT/modules/php/php.php" \
  && ok "PHP 重建读取版本判空" \
  || bad "php_precreate 仍直接取 vhostinfo[value]"
# 删除站点时 getVhost 可能返回 false，module/cron 下标需判空。
grep -Fq "\$vhost = is_array(\$vhost) ? \$vhost : array();" "$WEBROOT/framework/api/vhost.api.php" \
  && grep -Fq "isset(\$vhost['cron']) && 0 < \$vhost['cron']" "$WEBROOT/framework/api/vhost.api.php" \
  && ok "删除站点读取 module/cron 判空" \
  || bad "vhost.del 仍直接取 vhost[module/cron]"
# DbProduct::getUser 取库名时 getVhost 可能失败。
grep -Fq "is_array(\$vhost_info) && isset(\$vhost_info['db_name'])" "$WEBROOT/framework/lib/dbProduct.lib.php" \
  && ok "DB 产品取站点库名判空" \
  || bad "dbProduct 仍直接取 vhost_info[db_name]"
# 节点 API：getflow ->get() 致命、sync_vhost_cdn uid 下标、list_vh foreach(false)。
grep -Fq "if (!is_object(\$result))" "$WEBROOT/api/control/cdn.ctl.php" \
  && grep -Fq "is_array(\$oldvhost) && !empty(\$oldvhost['uid'])" "$WEBROOT/api/control/cdn.ctl.php" \
  && grep -Fq "if (is_array(\$vhs))" "$WEBROOT/api/control/cdn.ctl.php" \
  && ok "CDN 节点 API 失败分支判空" \
  || bad "cdn 节点 API 仍有未判空的 false 消费"
# 产品重建 sell()：getVhost 失败返回 false，db_quota/db_type/db_name 下标需判空。
grep -Fq "is_array(\$vhost) && 0 < \$vhost['db_quota']" "$WEBROOT/framework/lib/product.lib.php" \
  && ok "产品重建读取站点行判空" \
  || bad "product.sell 仍直接取 vhost[db_quota]"
# 赠送域名删除：getVhost 失败返回 false，recordid 下标需判空。
grep -Fq "is_array(\$vhostinfo) && 0 < \$vhostinfo['recordid']" "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "赠送域名删除读取 recordid 判空" \
  || bad "domain 仍直接取 vhostinfo[recordid]"
# DNS DUN 解析：getAll 只含已配置键，dnsdundomain 等可选键缺失时 PHP 8 报缺键告警，需补齐默认空串。
grep -Fq "array_merge(array('dnsdundomain'" "$WEBROOT/framework/api/record.api.php" \
  && ok "DNS DUN 配置缺键补齐" \
  || bad "record.api 仍直接取可能缺失的 dnsdundomain 键"
# 登录验证码：getAll 缺键时直接取值告警，管理端/用户端均用 !empty 守卫。
grep -Fq "!empty(\$setting['admin_login_img_sum'])" "$WEBROOT/admin/control/session.ctl.php" \
  && grep -Fq "!empty(\$setting['vhost_login_img_sum'])" "$WEBROOT/vhost/control/session.ctl.php" \
  && grep -Fq "!empty(\$setting['vhost_login_img'])" "$WEBROOT/vhost/control/session.ctl.php" \
  && ok "登录验证码配置缺键守卫" \
  || bad "session 仍直接取可能缺失的验证码配置键"
# Shell 节点 API：listVhost 失败返回 false 不得 foreach(false)；local_cdn_name 缺键需 isset。
grep -Fq "is_array(\$vhs) ? \$vhs : array()" "$WEBROOT/framework/api/shell.api.php" \
  && grep -Fq "isset(\$setting['local_cdn_name'])" "$WEBROOT/framework/api/shell.api.php" \
  && ok "Shell 节点 API 失败分支判空" \
  || bad "shell.api 仍有未判空的 false/缺键消费"
# 主节点拉取辅节点流量：IPv6 节点必须补方括号，节点名需 URL 编码。
grep -Fq "filter_var(\$host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)" "$WEBROOT/framework/api/shell.api.php" \
  && grep -Fq "\$host = '[' . \$host . ']'" "$WEBROOT/framework/api/shell.api.php" \
  && grep -Fq "urlencode(strval(\$nodename))" "$WEBROOT/framework/api/shell.api.php" \
  && ok "Shell 流量同步对 IPv6 节点补方括号并编码节点名" \
  || bad "sync_host_flow 仍拼出非法 IPv6 URL / 未编码节点名"
# 数组型请求参数（如 status[]=1）进入 trim(strval())/strval()：PHP 8.5 下
# strval(array) 告警且退化成 "Array"，直接 trim(array) 抛 TypeError 500。
# 控制器取标量字符串统一走 ep_request_str()（内置 isset + is_scalar 守卫）。
grep -Fq "ep_request_str('nodename')" "$WEBROOT/api/control/cdn.ctl.php" \
  && grep -Fq "ep_request_str('vhost')" "$WEBROOT/api/control/cdn.ctl.php" \
  && grep -Fq "ep_request_str('status')" "$WEBROOT/vhost/control/hsts.ctl.php" \
  && grep -Fq "ep_request_str('max_age')" "$WEBROOT/vhost/control/hsts.ctl.php" \
  && grep -Fq "ep_request_str('ip')" "$WEBROOT/admin/control/access.ctl.php" \
  && grep -Fq "ep_request_str('status', '', null, false)" "$WEBROOT/vhost/control/realip.ctl.php" \
  && grep -Fq "ep_request_str('certificate', '', null, false)" "$WEBROOT/vhost/control/certledger.ctl.php" \
  && ok "请求标量参数走 ep_request_str 守卫" \
  || bad "仍有控制器裸读 strval/trim(\$_REQUEST) 取标量"
# certledger 全文件按 SILENT 契约用 === false 判错；PHP 8 默认异常模式下
# 建表/查询失败会抛 PDOException，绕过「请先执行面板升级」的降级提示。
grep -Fq 'PDO::ERRMODE_SILENT' "$WEBROOT/vhost/control/certledger.ctl.php" \
  && ok "证书台账连接按静默契约判错" \
  || bad "certledger 仍可能被 PDOException 击穿台账页"
# 反向断言：面板控制器中任何 strval/trim 直读超全局的代码行，该行或上一行必须出现
# is_scalar/is_string/!is_array 守卫（或已改用 ep_request_str），否则视为回归。
_unguarded_req=$(awk '
  /(strval|trim|rtrim|ltrim)[[:space:]]*\([[:space:]]*(strval[[:space:]]*\([[:space:]]*)?\$_(GET|POST|REQUEST|COOKIE)/ {
    if ($0 !~ /is_scalar|is_string|!is_array|ep_request_str/ && prevline !~ /is_scalar|is_string|!is_array/) {
      print FILENAME ":" FNR ": " $0
    }
  }
  { prevline = $0 }
' "$WEBROOT"/api/control/*.php "$WEBROOT"/admin/control/*.php "$WEBROOT"/vhost/control/*.php 2>/dev/null)
if [ -n "$_unguarded_req" ]; then
  bad "仍有未守卫的 strval/trim(\$_*) 直读（数组入参可致 PHP 8.5 告警/500）"
  printf '%s\n' "$_unguarded_req" | sed 's/^/    /' >&2
else
  ok "面板控制器无未守卫的 strval/trim(\$_*) 直读"
fi
# mysqlDbProduct::dumpOutPassword：pdo->query() 失败返回 false，旧代码直接 ->fetch() 在
# PHP 8 抛致命 TypeError；fetch 无结果时取 ['Password'] 也告警。失败降级返回 false。
grep -Fq "is_array(\$ret) && isset(\$ret['Password'])" "$WEBROOT/framework/lib/mysqlDbProduct.lib.php" \
  && grep -Fq "query() 失败返回 false" "$WEBROOT/framework/lib/mysqlDbProduct.lib.php" \
  && ok "dumpOutPassword 失败分支守卫（避免 false->fetch 致命错误）" \
  || bad "mysqlDbProduct dumpOutPassword 仍可能对 false 调用 fetch"
# mysqlDbProduct / sqlsrvDbProduct：create/remove/password/used/dumpOutPassword 均按
# exec()/query() 返回 false 判错，而 PHP 8 的 PDO 默认 ERRMODE_EXCEPTION 会让 SQL 失败
# （重复用户、权限不足等）以 PDOException 击穿建站/删站。两类的 connect() 必须显式静默，
# query() 入口再兜底一次（pdo 经其他路径注入时同样不得抛异常）。
grep -Fq 'PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT' "$WEBROOT/framework/lib/mysqlDbProduct.lib.php" \
  && grep -Fq 'PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT' "$WEBROOT/framework/lib/sqlsrvDbProduct.lib.php" \
  && grep -Fq '$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT)' "$WEBROOT/framework/lib/mysqlDbProduct.lib.php" \
  && grep -Fq '$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT)' "$WEBROOT/framework/lib/sqlsrvDbProduct.lib.php" \
  && ok "数据库产品连接静默模式（SQL 失败返回 false 而非抛异常）" \
  || bad "mysql/sqlsrv 数据库产品仍可能因 PDOException 击穿建站"
# 备份/恢复的 MySQL 连接：逐库 flush logs / SHOW DATABASES / CREATE DATABASE 全按
# query() 返回 false 判错，PHP 8 默认 ERRMODE_EXCEPTION 会让缺权限/重名等预期失败
# 抛异常中断整轮备份/恢复。两个连接都必须显式静默。
grep -Fq 'PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT' "$WEBROOT/framework/api/backup.api.php" \
  && grep -Fq 'PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT' "$WEBROOT/framework/api/restore.api.php" \
  && ok "备份/恢复 MySQL 连接静默模式（失败走 false 分支）" \
  || bad "备份/恢复 MySQL 连接仍可能因 PDOException 中断"
# Flow：upgrade()/getMonthFlow()/getListflow() 全按 prepare()/query() 返回 false 判错。
# PHP 8 默认 ERRMODE_EXCEPTION 下，flow.db 损坏（file is not a database）时构造函数内
# 的 upgrade() 会先抛异常，统计页/用户首页 500，故连接后必须显式静默。
grep -Fq 'PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT' "$WEBROOT/framework/lib/flow.lib.php" \
  && ok "流量库连接静默模式（损坏时按无流量降级）" \
  || bad "Flow 仍可能因损坏的 flow.db 抛异常导致统计页 500"
# Flow::addFlow()/clean() 直接解引用 $this->pdo：flow.db 打不开（目录不可写/磁盘满）
# 时构造函数把 pdo 置为 false，写路径会抛「Call to a member function prepare()/exec()
# on false」。addFlow() 由 CDN 同步与流量 cron 调用，管理端触发同步即 500。两个写方法
# 必须先判 is_object；cdnPrimary::insert_flow() 取到 pdo 后也要先判，否则
# beginTransaction() 仍会对 false 调方法。
if [ "$(grep -c 'if (!is_object(\$this->pdo)) {' "$WEBROOT/framework/lib/flow.lib.php")" -ge 2 ] \
  && grep -Fq 'if (!is_object($pdo)) {' "$WEBROOT/framework/api/cdnPrimary.api.php"; then
  ok "流量库不可用时写入/清理路径安全降级"
else
  bad "Flow 写入/清理仍会在 pdo=false 时解引用导致 500"
fi
# php_version_available()：<server> 的 host/port 两种属性顺序对应相反的正则捕获组。
# 原实现用 `A || B` 后统一按 [1]=host/[2]=port 取值，port 写在前面时会把端口当主机名、
# intval(主机名)=0 直接判定该 PHP 版本不可用。两个分支必须各自取对应捕获组。
PHP_MOD="$WEBROOT/modules/php/php.php"
grep -Fq '$port = intval($matches[1]);' "$PHP_MOD" \
  && grep -Fq '$host = $matches[2];' "$PHP_MOD" \
  && grep -Fq '$has_server = true;' "$PHP_MOD" \
  && ok "PHP 版本检测按属性顺序正确取 host/port" \
  || bad "php_version_available 仍按固定捕获组取 host/port（port 在前时误判不可用）"
# 备份/恢复/迁移/CDN/节点 API：getAll 只含已配置键，相关配置均运行时写入，全新安装时缺失
# 会让 PHP 8 在数十处 \$this->setting['k'] 直读上报 "Undefined array key"。构造时 array_merge
# 补齐 null 默认：键存在即静默，取值仍为 null，isset/比较/算术与旧代码隐式行为完全一致。
grep -Fq "'backup_all_date' => null" "$WEBROOT/framework/api/backup.api.php" \
  && grep -Fq "'outcmd' => null" "$WEBROOT/framework/api/restore.api.php" \
  && grep -Fq "array_merge(array('local_cdn_name' => null)" "$WEBROOT/framework/api/cdn.api.php" \
  && grep -Fq "'migrate_host' => null" "$WEBROOT/framework/api/migrate.api.php" \
  && grep -Fq "'migrate_prefix' => null" "$WEBROOT/admin/control/migrate.ctl.php" \
  && grep -Fq "'ftp_port' => null" "$WEBROOT/framework/api/nodes.api.php" \
  && ok "备份/恢复/迁移/CDN/节点 API 配置缺键补齐" \
  || bad "API 仍直接取可能缺失的 setting 配置键"
# Shell 节点 API：无构造器统一初始化，cron_count/kangle_type/skey 逐处 isset 守卫。
grep -Fq "isset(\$this->setting['cron_count'])" "$WEBROOT/framework/api/shell.api.php" \
  && grep -Fq "\$cron_count = isset(\$setting['cron_count'])" "$WEBROOT/framework/api/shell.api.php" \
  && grep -Fq "!isset(\$this->setting['kangle_type'])" "$WEBROOT/framework/api/shell.api.php" \
  && grep -Fq "isset(\$this->setting['skey'])" "$WEBROOT/framework/api/shell.api.php" \
  && ok "Shell API cron_count/kangle_type/skey 缺键守卫" \
  || bad "shell.api 仍直接取可能缺失的 cron_count/kangle_type/skey 键"
# 恢复页 backup_save_place：与 backupremote.ctl.php 一致缺省 'l'（本地存储），避免缺键告警。
grep -Fq "isset(\$setting['backup_save_place']) ? \$setting['backup_save_place'] : 'l'" "$WEBROOT/admin/control/backup.ctl.php" \
  && ok "恢复页 backup_save_place 缺省 'l'" \
  || bad "backup.ctl 仍直接取可能缺失的 backup_save_place 键"
# Container::getInstance 必须声明为 static：runtime.php 的 newapi/daocall 以
# Container::getinstance() 静态调用，PHP 8.0 起静态调用非静态方法是致命 Error，
# 会让所有 DAO/API 调用（含 cdn.sh status 等 CLI）直接崩溃。
grep -Fq "public static function getInstance()" "$WEBROOT/framework/container.php" \
  && ok "Container::getInstance 声明为 static（PHP 8 静态调用兼容）" \
  || bad "Container::getInstance 非静态，静态调用在 PHP 8 抛致命 Error"
# PHP 8.5 弃用非规范类型转换名 (double)，runtime.php 每次请求都会触发 Deprecated。
grep -Fq "(float) \$usec + (float) \$sec" "$WEBROOT/framework/runtime.php" \
  && ! grep -Fq "(double) \$usec" "$WEBROOT/framework/runtime.php" \
  && ok "runtime.php microtime_float 使用 (float) 规范转换" \
  || bad "runtime.php 仍使用 PHP 8.5 弃用的 (double) 转换"
# 保留域名配置在全新安装时不存在，$GLOBALS['reserv_domain'] 未定义：
# admin 端 add/del 直接 array_unique(null) 抛 TypeError，故归一为空数组；
# vhost 端读取前用 isset 守卫，避免未定义变量告警。
grep -Fq "if (!isset(\$GLOBALS['reserv_domain']) || !is_array(\$GLOBALS['reserv_domain']))" "$WEBROOT/admin/control/domain.ctl.php" \
  && grep -Fq "isset(\$GLOBALS['reserv_domain']) && is_array(\$GLOBALS['reserv_domain'])" "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "保留域名全局变量缺省归一（避免 array_unique(null) 致命）" \
  || bad "reserv_domain 仍可能以 null 传入 array_unique"
# PHP 8.2+ 弃用动态属性：写入未声明的 $this->prop 会触发
# "Creation of dynamic property" 告警。WebappAPI::err_msg 与 BackupAPI::log_bin
# 均只在失败/探测分支写入，必须显式声明属性。
grep -Fq "public \$err_msg = '';" "$WEBROOT/framework/api/webapp.api.php" \
  && grep -Fq "private \$log_bin;" "$WEBROOT/framework/api/backup.api.php" \
  && ok "WebappAPI/BackupAPI 动态属性已声明（PHP 8.2+ 兼容）" \
  || bad "存在未声明的动态属性写入（PHP 8.2+ 弃用告警）"
# 可选语言包/模板环境配置缺失时：$GLOBALS['tplenv']、$GLOBALS['lang'] 未定义。
# 直接取下标会报 "Undefined global variable" + "array offset on null"；
# Control::fetch() 每次渲染都会命中，必须 isset 守卫后再取。
grep -Fq "(array) (isset(\$env[\$key]) ? \$env[\$key] : array())" "$WEBROOT/framework/api/tplenv.api.php" \
  && grep -Fq "isset(\$GLOBALS['lang'][\$locale]) && is_array(\$GLOBALS['lang'][\$locale])" "$WEBROOT/framework/control.php" \
  && grep -Fq "isset(\$GLOBALS['lang'][\$locale][\$name])" "$WEBROOT/admin/control/setting.ctl.php" \
  && ok "可选语言包/模板环境配置缺省守卫" \
  || bad "仍直接读取可能缺失的 lang/tplenv 全局变量"
# 全新安装 node.cfg.php 尚未生成（首次登录才写）：$GLOBALS['node_cfg'] 未定义，
# 登录流程直接 is_array($GLOBALS['node_cfg']['localhost']) 会报未定义变量 + 空下标告警。
grep -Fq "if (!isset(\$GLOBALS['node_cfg']['localhost']) || !is_array(\$GLOBALS['node_cfg']['localhost']))" "$WEBROOT/admin/control/session.ctl.php" \
  && ok "首次登录 node_cfg 缺省守卫" \
  || bad "session.ctl 仍直接读取可能缺失的 node_cfg 全局变量"
# 反向断言：strval(isset($_X['k']) ? ... : '') 这类嵌套三元躲过了上一条正则，
# 但数组入参仍会让 strval(array) 退化成 "Array" 并告警；统一改走 ep_request_str()。
_missed_req=$(grep -rEn 'strval[[:space:]]*\([[:space:]]*isset[[:space:]]*\([[:space:]]*\$_(GET|POST|REQUEST|COOKIE)' \
  "$WEBROOT"/api/control/*.php "$WEBROOT"/admin/control/*.php "$WEBROOT"/vhost/control/*.php 2>/dev/null || true)
if [ -n "$_missed_req" ]; then
  bad "仍有 strval(isset(\$_*)) 直读（数组入参告警/退化为 Array）"
  printf '%s\n' "$_missed_req" | sed 's/^/    /' >&2
else
  ok "控制器无 strval(isset(\$_*)) 数组退化直读"
fi
# 节点配置缺失（node.cfg.php 尚未生成）时：makeWhm/makeDbProduct/isWindows/getInfo
# 旧实现 `return trigger_error(...)`，而 trigger_error() 返回 bool true，导致全项目
# 30+ 处 if (!$whm) 守卫失效，后续 ->call() / 下标访问在 PHP 8 致命。
grep -Fq "isset(\$GLOBALS['node_cfg'][\$node]) && is_array(\$GLOBALS['node_cfg'][\$node]) ? \$GLOBALS['node_cfg'][\$node] : null" "$WEBROOT/framework/api/nodes.api.php" \
  && ! grep -Fq "return trigger_error(" "$WEBROOT/framework/api/nodes.api.php" \
  && ok "节点 API 缺配置返回 false（不再返回 trigger_error 的 true）" \
  || bad "nodes.api 缺配置仍返回 true，绕过 if (!\$whm) 守卫"
# checkNodes() 直接 $GLOBALS['node_cfg'] 再 array_keys()：未定义时 array_keys(null)
# 在 PHP 8 抛 TypeError，必须归一为空数组。
grep -Fq "isset(\$GLOBALS['node_cfg']) && is_array(\$GLOBALS['node_cfg']) ? \$GLOBALS['node_cfg'] : array()" "$WEBROOT/framework/api/nodes.api.php" \
  && ok "checkNodes 归一 node_cfg（避免 array_keys(null) 致命）" \
  || bad "checkNodes 仍可能 array_keys(null)"
# restore.api::shellResult()：shell.query() 连接失败返回 false、XML 解析失败返回 null；
# 只判 === false 会让 null->getCode() 在 PHP 8 致命，整轮恢复中断。
grep -A12 "private function shellResult" "$WEBROOT/framework/api/restore.api.php" | grep -Fq "!is_object(\$result)" \
  && ok "恢复 shellResult 校验对象（避免 null->getCode 致命）" \
  || bad "恢复 shellResult 仍可能对 null 调 getCode()"
# PHP 8.5 弃用预定义局部变量 $http_response_header（每次加载文件即触发 Deprecated）。
# 统一改用 fopen + stream_get_meta_data()['wrapper_data'] 读取状态行。
if grep -Fq 'isset($http_response_header' "$WEBROOT/framework/lib/whm.lib.php" \
  "$WEBROOT/framework/api/healthprobe.api.php" "$WEBROOT/framework/api/notify.api.php"; then
  bad "仍使用 PHP 8.5 弃用的 \$http_response_header"
else
  grep -Fq 'stream_get_meta_data' "$WEBROOT/framework/lib/whm.lib.php" \
    && grep -Fq 'stream_get_meta_data' "$WEBROOT/framework/api/healthprobe.api.php" \
    && grep -Fq 'stream_get_meta_data' "$WEBROOT/framework/api/notify.api.php" \
    && ok "响应头改从 stream 元数据读取（PHP 8.5 兼容）" \
    || bad "未改用 stream_get_meta_data 读取响应头"
fi
# PHP 8.4 起弃用「隐式可空参数」：typed 参数默认 null 必须写成 ?array。
# ProcessApi::daemon(array \$args = null) 每次加载 process.api.php 都会触发 Deprecated。
grep -Fq 'daemon($shell_call, ?array $args = null' "$WEBROOT/framework/api/process.api.php" \
  && ok "ProcessApi::daemon 显式可空参数（PHP 8.4+ 兼容）" \
  || bad "ProcessApi::daemon 仍使用隐式可空 array \$args = null"
# PHP 8.0 起「可选参数声明在必选参数之前」被弃用且被隐式当作必选：
# CdnAPI::sync_vhost_domain(\$domain = array(), \$mode) 去掉无意义的默认值即可。
grep -Fq 'public function sync_vhost_domain($domain, $mode)' "$WEBROOT/framework/api/cdn.api.php" \
  && ok "CdnAPI::sync_vhost_domain 无可选前置参数（PHP 8 兼容）" \
  || bad "CdnAPI::sync_vhost_domain 仍存在可选参数在必选参数之前"
# PHP 8.5 同样弃用 imagedestroy()（自 8.0 起无效果）。验证码端点必须移除。
if grep -riqE '\bimagedestroy[[:space:]]*\(' "$WEBROOT/admin/control/session.ctl.php" \
  "$WEBROOT/vhost/control/session.ctl.php"; then
  bad "验证码端点仍有 PHP 8.5 弃用的 imagedestroy()"
else
  ok "已移除 imagedestroy()（PHP 8.5 兼容）"
fi
# CLI 由 cron 拉起 framework/shell.php 时没有 $_SERVER['SERVER_NAME']；
# build_vh() 直接读取会产生 Undefined array key 告警，并向 gethostbyname 传 null。
grep -Fq "isset(\$_SERVER['SERVER_NAME']) ? strval(\$_SERVER['SERVER_NAME']) : strval(gethostname())" "$WEBROOT/framework/api/shell.api.php" \
  && ok "ShellAPI::build_vh CLI 下 SERVER_NAME 缺失有回退" \
  || bad "ShellAPI::build_vh 仍直接读取 SERVER_NAME"
# PHP 8.4 起 trigger_error(..., E_USER_ERROR) 已弃用（8.5 仍会先发弃用再致命）。
if grep -Fq 'throw new Error($msg);' "$WEBROOT/framework/control.php" \
  && grep -Fq "exit('未定义常量 SYS_ROOT.');" "$WEBROOT/framework/runtime.php" \
  && grep -Fq "throw new Error(\$className . '新建对象错误');" "$WEBROOT/framework/container.php"; then
  ok "已消除 trigger_error(E_USER_ERROR) 弃用（PHP 8.4+ 兼容）"
else
  bad "仍存在 trigger_error(..., E_USER_ERROR) 调用"
fi
# PHP 8.5 弃用 curl_close()（自 8.0 起已是空操作）。直接调用处必须移除；
# 句柄随作用域自动释放，PHP 7.x 也不例外。
if grep -Fq 'curl_close($this->obj)' "$WEBROOT/framework/lib/curl.lib.php" \
  || grep -Fq 'curl_close($ch)' "$WEBROOT/framework/api/healthprobe.api.php" \
  || grep -Fq 'curl_close($ch)' "$WEBROOT/framework/api/notify.api.php" \
  || grep -Fq 'curl_close($ch)' "$WEBROOT/framework/api/dnsapi.api.php"; then
  bad "仍有 PHP 8.5 弃用的 curl_close() 直接调用"
else
  ok "已移除 curl_close() 直接调用（PHP 8.5 兼容）"
fi

# fsockopen('::1', ...) 会走 getaddrinfo 失败、'http://::1:80/' 也不是合法 URL；
# 健康探测的 tcp/http 必须把 IPv6 字面量包成 [addr]。
grep -Fq 'private function bracketedHost' "$WEBROOT/framework/api/healthprobe.api.php" \
  && grep -Fq 'fsockopen($this->bracketedHost($host)' "$WEBROOT/framework/api/healthprobe.api.php" \
  && grep -Fq "bracketedHost(\$host) . ':' . \$port" "$WEBROOT/framework/api/healthprobe.api.php" \
  && ok "健康探测 tcp/http 支持 IPv6 字面量" \
  || bad "IPv6 节点探测恒失败（fsockopen/URL 未加方括号）"
# 控制器基类把 $__out / $_tpl 声明为 static，却始终以 $this-> 赋值：
# PHP 8.2+ 每次实例化都会报「Accessing static property as non static」并创建动态属性。
grep -Fq 'public $_tpl;' "$WEBROOT/framework/control.php" \
  && ! grep -Fq 'static public $_tpl;' "$WEBROOT/framework/control.php" \
  && ok "Control::\$_tpl/\$__out 改为实例属性（PHP 8.2+ 无动态属性弃用）" \
  || bad "Control 仍以 static 声明实例属性"
# Container::getObj() 按引用返回 false 字面量，PHP 8 会报
# 「Only variable references should be returned by reference」。
grep -Fq 'private function getObj($className)' "$WEBROOT/framework/container.php" \
  && ! grep -Fq 'private function& getObj' "$WEBROOT/framework/container.php" \
  && ok "Container::getObj 不再按引用返回（消除 PHP 8 通知）" \
  || bad "Container::getObj 仍按引用返回字面量"
# EP_KEY_FILE 依赖 config.php 设置的 safe_dir；定义在 include 之前会每次请求
# 报 Undefined global variable $safe_dir，且常量退化为相对路径。
_ep_key_line=$(grep -n "define('EP_KEY_FILE'" "$WEBROOT/framework/runtime.php" | head -1 | cut -d: -f1)
_ep_cfg_line=$(grep -n "@include_once SYS_ROOT . '/../config.php';" "$WEBROOT/framework/runtime.php" | head -1 | cut -d: -f1)
if [ -n "$_ep_key_line" ] && [ -n "$_ep_cfg_line" ] && [ "$_ep_key_line" -gt "$_ep_cfg_line" ]; then
  ok "EP_KEY_FILE 在 config.php 之后定义（不再读未初始化 safe_dir）"
else
  bad "EP_KEY_FILE 仍早于 config.php 定义"
fi
# getTitle() 在未 setTitle() 时读 $__core_env['title']；getListDir() 从 false 追加元素
# 在 PHP 8.1+ 均为告警/弃用。
grep -Fq "!isset(\$__core_env['title'])" "$WEBROOT/framework/runtime.php" \
  && grep -Fq '$list = array();' "$WEBROOT/framework/runtime.php" \
  && ok "getTitle/getListDir 消除未定义键与 false 转数组弃用" \
  || bad "getTitle/getListDir 仍存在 PHP 8 告警/弃用"
# DAO 未登记字段按字符串处理；直接读 MAP_TYPE 下标会报 Undefined array key。
grep -Fq 'if (!isset($this->MAP_TYPE[$name]))' "$WEBROOT/framework/dao.php" \
  && ok "DAO 未登记字段免于 Undefined array key 告警" \
  || bad "DAO 仍直接读取 MAP_TYPE 未登记下标"
# WhmValue 覆写 ArrayAccess/Countable 无兼容返回类型，PHP 8.1+ 每次加载即弃用。
[ "$(grep -c '#\[\\ReturnTypeWillChange\]' "$WEBROOT/framework/lib/whm.lib.php")" -ge 2 ] \
  && ok "WhmValue 内部接口方法声明兼容返回类型" \
  || bad "WhmValue 仍缺少 ReturnTypeWillChange"
# head/foot 无条件读 $layout_type；非登录页未赋值会逐页告警。
grep -Fq "assign('layout_type', '')" "$WEBROOT/framework/control.php" \
  && ok "控制器基类预置 layout_type 默认值" \
  || bad "layout_type 仍未预置"
# vhost 入口未 assign $vhost，且用户行缺失时不 assign $user，侧栏模板取 null 属性告警。
grep -Fq "\$tpl->assign('vhost', \$vhost);" "$WEBROOT/vhost/index.php" \
  && grep -Fq "'cdn' => 0" "$WEBROOT/vhost/index.php" \
  && ok "vhost 入口预置 vhost/user 模板变量" \
  || bad "vhost 入口仍缺少 vhost/user 模板变量"
# 模板无条件读取 $setting.backup_hour / backup_save_place / volumn_size 与 ftp_*。
grep -Fq "'backup_save_place' => ''" "$WEBROOT/admin/control/backup.ctl.php" \
  && grep -Fq "'volumn_size' => ''" "$WEBROOT/admin/control/backup.ctl.php" \
  && grep -Fq "'ftp_host' => ''" "$WEBROOT/admin/control/backup.ctl.php" \
  && ok "备份页预置设置默认键（消除模板告警）" \
  || bad "备份页仍缺少设置默认键"
# 远程备份页 webdav/sftp/s3 输入框直接读取设置键。
grep -Fq "'webdav_insecure' => 0" "$WEBROOT/admin/control/backupremote.ctl.php" \
  && ok "远程备份页预置 webdav/sftp/s3 默认键" \
  || bad "远程备份页仍缺少设置默认键"
# 系统设置磁盘卡片必须在 settingrule 缺失的提前返回分支之前赋值。
_disk_line=$(grep -n "diskInfo('/home/ftp')" "$WEBROOT/admin/control/setting.ctl.php" | head -1 | cut -d: -f1)
_rule_line=$(grep -n 'if (empty($settingrule))' "$WEBROOT/admin/control/setting.ctl.php" | head -1 | cut -d: -f1)
if [ -n "$_disk_line" ] && [ -n "$_rule_line" ] && [ "$_disk_line" -lt "$_rule_line" ]; then
  ok "系统设置页磁盘变量先于 settingrule 分支赋值"
else
  bad "系统设置页磁盘变量仍在提前返回之后"
fi
# 节点表单读取 $setting.file_encoding 与 $GLOBALS['node_cfg']，缺失时需有默认值。
grep -Fq "node_cfg_get('dev', 'localhost', '')" "$WEBROOT/admin/control/nodes.ctl.php" \
  && grep -Fq "\$setting['file_encoding'] = '';" "$WEBROOT/admin/control/nodes.ctl.php" \
  && grep -Fq "\$_SESSION['setup_wizard'] = 0;" "$WEBROOT/admin/control/nodes.ctl.php" \
  && ok "节点表单缺配置/缺会话键时不再告警" \
  || bad "节点表单仍直接读取缺失配置"
# 管理端无 user 控制器；vhostproduct.left 派发到它会触发「文件不存在」并中断。
if grep -Fq "dispatch('user', 'left')" "$WEBROOT/admin/control/vhostproduct.ctl.php"; then
  bad "vhostproduct.left 仍派发到不存在的 user 控制器"
else
  ok "vhostproduct.left 不再派发到不存在的控制器"
fi
# 主机信息页流量/模块/SSL 状态在服务不可达时返回 false/null，模板直接下标/比较会告警。
grep -Fq "\$flow += array('flow' => 0, 'flow_cache' => 0);" "$WEBROOT/vhost/control/index.ctl.php" \
  && grep -Fq "assign('module_link', '')" "$WEBROOT/vhost/control/index.ctl.php" \
  && ok "主机信息页流量/模块链接兜底" \
  || bad "主机信息页仍可能对 false/null 做下标访问"
grep -Fq "assign('ssl_rewrite', 0)" "$WEBROOT/vhost/control/ssl.ctl.php" \
  && grep -Fq "assign('certificate', '')" "$WEBROOT/vhost/control/ssl.ctl.php" \
  && ok "SSL 页预置证书与跳转状态默认值" \
  || bad "SSL 页仍缺少证书/跳转状态默认值"
# 其余页面：设置页已签发列表、登录验证码、迁移会话键、新增错误页。
grep -Fq "assign('list', array())" "$WEBROOT/admin/control/security.ctl.php" \
  && grep -Fq "assign('img', 0)" "$WEBROOT/admin/control/session.ctl.php" \
  && grep -Fq "assign('img', 0)" "$WEBROOT/vhost/control/session.ctl.php" \
  && grep -Fq "migrate_host" "$WEBROOT/admin/control/migrate.ctl.php" \
  && grep -Fq "'name' => '', 'value' => ''" "$WEBROOT/vhost/control/info.ctl.php" \
  && ok "设置/登录/迁移/错误页模板变量已兜底" \
  || bad "仍有页面模板变量未兜底"

# 验证码位数来自安全设置页的自由文本输入。原实现直接 `$number * 25`：
# 非数字字符串在 PHP 8 抛 TypeError（登录页验证码 500），0/负数会让
# imageCreate() 抛 ValueError，超大值则耗尽内存。两端都必须 intval 并夹取范围，
# 且 GD 缺失时不得调用未定义函数。
grep -Fq "intval(\$setting['admin_login_img_sum'])" "$WEBROOT/admin/control/session.ctl.php" \
  && grep -Fq "intval(\$setting['vhost_login_img_sum'])" "$WEBROOT/vhost/control/session.ctl.php" \
  && ! grep -Fq "? \$setting['admin_login_img_sum'] : 6" "$WEBROOT/admin/control/session.ctl.php" \
  && ! grep -Fq "? \$setting['vhost_login_img_sum'] : 6" "$WEBROOT/vhost/control/session.ctl.php" \
  && ok "验证码位数先 intval 并夹取范围（非法配置不再 500）" \
  || bad "验证码位数仍直接参与算术"
[ "$(grep -c "function_exists('imageCreate')" "$WEBROOT/admin/control/session.ctl.php")" -ge 1 ] \
  && [ "$(grep -c "function_exists('imageCreate')" "$WEBROOT/vhost/control/session.ctl.php")" -ge 1 ] \
  && ok "验证码端点对 GD 缺失有守卫" \
  || bad "验证码端点仍可能在无 GD 时调用 imageCreate()"

# WhmAPI::refreshTemplete() 曾调用已不存在的 WhmClient::setWhmUrl()，且
# WhmCall 少传 package 参数：节点配置存在时刷新模板必然 500。现必须走
# makeWhm() 并补齐 core.whm 包名。
grep -Fq "apicall('nodes', 'makeWhm', array(\$host))" "$WEBROOT/framework/api/whm.api.php" \
  && grep -Fq "new WhmCall('core.whm', 'list_tvh')" "$WEBROOT/framework/api/whm.api.php" \
  && ! grep -Fq "setWhmUrl" "$WEBROOT/framework/api/whm.api.php" \
  && ! grep -Fq "new WhmCall('list_tvh')" "$WEBROOT/framework/api/whm.api.php" \
  && ok "刷新模板改用当前 WhmClient API（不再 undefined method）" \
  || bad "刷新模板仍调用不存在的 WhmClient 方法/缺 WhmCall 参数"

# admincron 保存表单读 name/type/cmd/cron。请求可提交 name[]=x（name 在
# ep_normalize_request_arrays() 的白名单内，不会被归一为空串）；原实现原样
# 塞进 $params，失败回填表单时 from.html 对数组调 htmlspecialchars()，
# PHP 8 抛 TypeError 导致 500。必须统一走 ep_request_str() 读取。
grep -Fq "ep_request_str('name', '', \$_POST)" "$WEBROOT/admin/control/admincron.ctl.php" \
  && grep -Fq "ep_request_str('type', '', \$_POST)" "$WEBROOT/admin/control/admincron.ctl.php" \
  && grep -Fq "ep_request_str('cmd', '', \$_POST)" "$WEBROOT/admin/control/admincron.ctl.php" \
  && grep -Fq "ep_request_str('cron', '', \$_POST)" "$WEBROOT/admin/control/admincron.ctl.php" \
  && ! grep -Fq "isset(\$_POST['name']) ? \$_POST['name']" "$WEBROOT/admin/control/admincron.ctl.php" \
  && ok "计划任务保存按标量读取（数组入参不再 500）" \
  || bad "计划任务保存仍直读 \$_POST 数组"

# sys_windows() 的 WMI 查询可能返回空结果（COM 权限不足/服务异常），此时
# memTotal 为 0，PHP 8 整数除零抛 DivisionByZeroError，管理中心首页直接 500。
# 必须与 sys_linux() 一样先判断分母。
grep -Fq "floatval(\$res['memTotal']) != 0 ? round(\$res['memUsed'] / \$res['memTotal'] * 100, 2) : 0" \
  "$WEBROOT/framework/lib/sysinfo.lib.php" \
  && ok "Windows 内存占用率对 0 分母有守卫" \
  || bad "sys_windows 仍可能整数除零"

# 站点域名页：模板 show.html 的「增加域名」输入框读 $domain.domain；普通站点
# 行还直接读 ssl/proto，CDN 且端口不带 s 时读顶层 $ssl。深链打开页面时这些都
# 未由库数据提供，PHP 8 会告警并渲染空值。控制器需显式初始化。
grep -Fq "\$this->_tpl->assign('domain', array('domain' => ''));" \
  "$WEBROOT/vhost/control/domain.ctl.php" \
  && grep -Fq "\$this->_tpl->assign('ssl', 0);" \
  "$WEBROOT/vhost/control/domain.ctl.php" \
  && grep -Fq "\$domain['proto'] = '';" \
  "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "站点域名页初始化 domain/ssl/proto（深链不再未定义变量告警）" \
  || bad "域名页仍可能读取未定义的 domain/ssl/proto"

# 站点文件管理：ls.html 成功分支也读 $msg（JS 弹窗）；原实现只在列目录失败时
# 赋 msg，首次正常列目录即产生未定义变量告警。
grep -Fq "\$this->assign('msg', '');" \
  "$WEBROOT/vhost/control/webftp.ctl.php" \
  && ok "文件管理首次列目录前初始化 msg" \
  || bad "文件管理模板仍读取未初始化的 msg"

# getfile 的 dir 参数是 stat 模式位与 S_IFDIR 的结果（目录 16384、文件 0）。
# 用 `$dir !== ''` 判断时字符串 '0' 非空，点文件名会被当成进入目录，文件永远
# 下载不下来；必须按整数判断。
grep -A12 'public function getfile()' "$WEBROOT/vhost/control/webftp.ctl.php" \
  | grep -Fq "intval(\$_REQUEST['dir'])" \
  && ! grep -A12 'public function getfile()' "$WEBROOT/vhost/control/webftp.ctl.php" \
    | grep -Fq "if (\$dir !== '')" \
  && ok "getfile 按整数区分下载与进入目录" \
  || bad "getfile 仍把 dir=0 当成目录"

# 域名编辑弹窗通过 ?c=domain&a=info 回填 subdir/proto。回源串不完整时
# strpos 返回 false，原实现直接算 substr 长度，会把编辑框填成「:erver」等
# 乱码并让保存报「源站IP填写错误」。必须与 show() 一样先判 false 再回显原值。
grep -Fq "\$start = \$npos === false ? false : \$npos + 6;" \
  "$WEBROOT/vhost/control/domain.ctl.php" \
  && grep -Fq "if(\$start === false || \$end === false || \$end2 === false){" \
  "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "域名编辑回填对不完整 server:// 回源串有守卫" \
  || bad "domain info() 仍把不完整回源串解析成乱码"

# S_IFDIR 在部分 SAPI/扩展下是内置常量；runtime 与 webftp.lib 两处无条件 define
# 会触发「Constant already defined，PHP 9 将报错」告警，两处都必须判重。
grep -Fq "if (!defined('S_IFDIR')) {" \
  "$WEBROOT/framework/runtime.php" \
  && grep -Fq "if (!defined('S_IFDIR')) {" \
  "$WEBROOT/framework/lib/webftp.lib.php" \
  && ok "S_IFDIR 两处定义均判重（不再重复 define 告警）" \
  || bad "S_IFDIR 仍可能被重复 define"

# 后台「自动恢复向导」入口不带 dir：restore() 不赋值 $dir/$cmd 就渲染模板，
# backup/restore.html 直接输出两者，PHP 8 报 Undefined array key。
grep -Fq "\$this->_tpl->assign('dir', '');" "$WEBROOT/admin/control/backup.ctl.php" \
  && grep -Fq "\$this->_tpl->assign('cmd', '');" "$WEBROOT/admin/control/backup.ctl.php" \
  && ok "恢复向导预置 dir/cmd 空值" \
  || bad "恢复向导仍可能读取未定义的 dir/cmd"

# 站点错误页：showErrorPage.html 内嵌新增表单直接输出 $info.name/value。
grep -Fq "\$this->_tpl->assign('info', array('name' => '', 'value' => ''));" \
  "$WEBROOT/vhost/control/info.ctl.php" \
  && ok "站点错误页预置 info 空值" \
  || bad "站点错误页仍读取未定义的 info"

# 站点伪静态：无规则时 $res/$at 未赋值。
grep -Fq "\$this->_tpl->assign('res', \$res);" "$WEBROOT/vhost/control/rewrite.ctl.php" \
  && grep -Fq "\$this->_tpl->assign('at', \$this->access->findChain(BEGIN, TABLENAME) ? 1 : 0);" \
     "$WEBROOT/vhost/control/rewrite.ctl.php" \
  && ok "伪静态页无论有无规则都赋值 res/at" \
  || bad "伪静态页仍可能读取未定义的 res/at"

# 模板环境页首行 {{if $msg}} 读提示。
grep -Fq "\$this->assign('msg', '');" "$WEBROOT/vhost/control/tplenv.ctl.php" \
  && ok "模板环境页预置 msg" \
  || bad "模板环境页仍读取未定义的 msg"

# 多节点主域名页：addlocal.html 直接输出 $local_cdn_name。
grep -Fq "\$this->_tpl->assign('local_cdn_name', '');" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "\$this->_tpl->assign('local_cdn_name', \$local_cdn_name ? \$local_cdn_name : '');" \
     "$WEBROOT/admin/control/manynode.ctl.php" \
  && ok "主节点名称页两个入口都赋值 local_cdn_name" \
  || bad "主节点名称页仍可能读取未定义的 local_cdn_name"

# 数据迁移选站页：未配置迁移主机时 $vhs 未赋值；$scr 已无输出点一并删除。
grep -Fq "\$this->_tpl->assign('vhs', array());" "$WEBROOT/admin/control/migrate.ctl.php" \
  && ! grep -Fq '{{$scr}}' "$WEBROOT/admin/view/default/migrate/addfrom.html" \
  && ! grep -Fq "\$this->_tpl->assign('scr', '');" "$WEBROOT/admin/control/migrate.ctl.php" \
  && ok "数据迁移选站页预置 vhs 且清理 scr" \
  || bad "数据迁移选站页仍可能读取未定义的 vhs/scr"

# 管理员查站页：showVhost.html 无条件 {{if $msg}} / {{if $row}}。
grep -Fq "\$this->assign('row', array());" "$WEBROOT/admin/control/vhost.ctl.php" \
  && ok "管理员查站页预置 row/msg" \
  || bad "管理员查站页仍可能读取未定义的 row"

# delInfo 先删库再 reload；reload 失败时不能把已完成的删除报成失败，
# 否则调用方跳过证书清理，且重试时记录已不存在。只在 delInfo 函数体内判定
# （各函数体内分别匹配，不能全文件匹配）。
delinfo_body=$(awk '/public function delInfo\(/,/^\t\}/' "$WEBROOT/framework/api/vhost.api.php")
body_has "$delinfo_body" '$this->noticeChange($node, $user);' \
  && ! body_has "$delinfo_body" 'return $this->noticeChange($node, $user);' \
  && body_has "$delinfo_body" 'return true;' \
  && ok "delInfo 以库删除结果为准（reload 失败不再误报）" \
  || bad "delInfo 仍把 reload 失败当成删除失败"

# addInfo/updateInfo 同样先写库再 reload：reload 失败不能把已完成的写入报成
# 失败。PHP 版本切换依赖 updateInfo 返回 true 才继续写 moduleversion；返回
# false 会让 handler 已是新版本而 moduleversion 仍是旧值。
addinfo_body=$(awk '/public function addInfo\(/,/^\t\}/' "$WEBROOT/framework/api/vhost.api.php")
body_has "$addinfo_body" '$this->noticeChange($node, $user);' \
  && ! body_has "$addinfo_body" 'return $this->noticeChange($node, $user);' \
  && body_has "$addinfo_body" 'return true;' \
  && ok "addInfo 以库写入结果为准（reload 失败不再误报）" \
  || bad "addInfo 仍把 reload 失败当成添加失败"
updateinfo_body=$(awk '/public function updateInfo\(/,/^\t\}/' "$WEBROOT/framework/api/vhost.api.php")
body_has "$updateinfo_body" '$this->noticeChange($node, $user);' \
  && ! body_has "$updateinfo_body" 'return $this->noticeChange($node, $user);' \
  && body_has "$updateinfo_body" 'return true;' \
  && ok "updateInfo 以库写入结果为准（版本切换不中断）" \
  || bad "updateInfo 仍把 reload 失败当成更新失败"

# 数据迁移主页直接读 $smarty.session.migrate_change_uid / migrate_nolog；
# 未预置时 PHP 8 报 Undefined array key。
grep -Fq "'migrate_change_uid', 'migrate_nolog'" "$WEBROOT/admin/control/migrate.ctl.php" \
  && ok "数据迁移主页预置会话标志位" \
  || bad "数据迁移主页仍可能读取未定义的会话标志位"

# 迁移产品页 {{foreach from=$products}} 在未连接远端时未赋值。
grep -Fq "\$this->_tpl->assign('products', array());" "$WEBROOT/admin/control/migrate.ctl.php" \
  && ok "迁移产品页预置 products 空数组" \
  || bad "迁移产品页仍可能读取未定义的 products"

# 数据库产品库缺失（当前仓库只有 mysql/sqlsrv，站点可配置 db_type=sqlite）时，
# makeDbProduct 必须先判库文件存在再 load_lib/new；否则 new 不存在的类在 PHP 8
# 抛 Error，建站/删站直接 500，而不是按调用方约定返回 false 降级。
grep -Fq "is_file(SYS_ROOT . '/lib/' . \$className . '.php')" \
  "$WEBROOT/framework/api/nodes.api.php" \
  && grep -Fq '!class_exists($className)' "$WEBROOT/framework/api/nodes.api.php" \
  && ok "makeDbProduct 缺库/缺类时安全降级" \
  || bad "makeDbProduct 仍会 new 不存在的数据库产品类"

# DA API 建站只提交 username/package/domain，addVhost 不得直接读缺失键
# （PHP 8 逐条 Undefined array key，trim(null) 还是弃用调用）。
grep -Fq "\$is_edit = isset(\$params['edit']) ? \$params['edit'] : 0;" \
  "$WEBROOT/framework/api/vhost.api.php" \
  && grep -Fq "isset(\$params['cdn']) && \$params['cdn'] == 1" "$WEBROOT/framework/api/vhost.api.php" \
  && ! grep -Fq "trim(\$params['passwd'])" "$WEBROOT/framework/api/vhost.api.php" \
  && ok "addVhost 缺失参数按隐式默认归一" \
  || bad "addVhost 仍直接读取可能缺失的请求键"

# 建站落库链路（sell/create/insertVhost）同样不得直接读缺失键：
# create_time/doc_root/gid/uid 由 DA API 等入口缺省。
grep -Fq "!empty(\$params['create_time'])" "$WEBROOT/framework/lib/vhostProduct.lib.php" \
  && grep -Fq "!empty(\$params['doc_root'])" "$WEBROOT/framework/lib/vhostProduct.lib.php" \
  && grep -Fq "!empty(\$params['gid'])" "$WEBROOT/framework/lib/vhostProduct.lib.php" \
  && grep -Fq "!isset(\$arr['uid'])" "$WEBROOT/framework/dao/vhost.dao.php" \
  && ok "建站链路对缺省 uid/doc_root/gid 判空" \
  || bad "建站链路仍直接读取缺省字段"

# 重新同步（编辑站点/恢复/DA 改套餐）传入 vhost 行，该行没有 vhost_domains；
# 单站恢复以 init=false 同步，站点行也没有 init 键。两处直接取下标在 PHP 8 会告警。
grep -Fq "if (!empty(\$params['vhost_domains']))" "$WEBROOT/framework/lib/vhostProduct.lib.php" \
  && ok "addDomains 对缺省 vhost_domains 判空" \
  || bad "addDomains 仍直接读取缺省 vhost_domains"
grep -Fq "isset(\$params['init']) ? \$params['init'] : ''" "$WEBROOT/framework/lib/vhostProduct.lib.php" \
  && ok "initCommonParams 对缺省 init 判空" \
  || bad "initCommonParams 仍直接读取缺省 init"
# DA API 建站可以不带产品（package 为空）：sync() 的配额/目录键必须归一后再用。
grep -Fq "'web_quota' => 0, 'subdir' => '', 'db_quota' => 0, 'db_type' => ''" \
  "$WEBROOT/framework/lib/vhostProduct.lib.php" \
  && ok "sync 对无产品建站的缺省配额键归一" \
  || bad "sync 无产品建站仍直接读取缺省配额键"
# 重复删除 / DA 删除不存在的账号时 vhost 行为空，删除链路不得再直取字段。
grep -Fq "if (!empty(\$vhost['db_quota']))" "$WEBROOT/framework/api/vhost.api.php" \
  && grep -Fq "if (!(isset(\$vhost['cdn']) && \$vhost['cdn'] == 1" "$WEBROOT/framework/api/vhost.api.php" \
  && grep -Fq "if (!empty(\$vhost['recordid']))" "$WEBROOT/framework/api/vhost.api.php" \
  && ok "删除站点链路对缺失站点行判空" \
  || bad "删除站点链路仍直接读取缺失站点行"
# 整库备份清单（$vh=null）必须在取下标前判定，mysql_data_dir 未初始化时为 null。
grep -Fq '$dir = strval($this->mysql_data_dir);' "$WEBROOT/framework/api/backup.api.php" \
  && ! grep -Fq '$dir = $vh[' "$WEBROOT/framework/api/backup.api.php" \
  && ok "备份清单写入先判定空站点参数" \
  || bad "备份清单写入仍先读取空站点参数"
# checkName() 失败时返回错误文案（非空字符串，布尔为真），checkParam 必须按
# `!== true` 收敛，否则 sell() 的 if (!checkParam()) 会放行非法/重复站点名。
grep -Fq '$msg !== true' "$WEBROOT/framework/lib/vhostProduct.lib.php" \
  && ! grep -Fq "return apicall('vhost', 'checkName', array(\$suser['name']));" \
       "$WEBROOT/framework/lib/vhostProduct.lib.php" \
  && ok "checkParam 按严格 true 判定站点名" \
  || bad "checkParam 仍把错误文案当成功"
# 建站：create() 先落库、sync() 后重载；重载失败必须回滚半成品，否则同名重试
# 永远撞「该用户名已使用」，面板列表也会出现 kangle 从未加载的站点。
grep -Fq "daocall('vhost', 'delVhost', array(\$username))" "$WEBROOT/framework/lib/product.lib.php" \
  && grep -Fq "daocall('vhostinfo', 'delAllInfo', array(\$username))" "$WEBROOT/framework/lib/product.lib.php" \
  && ok "建站重载失败回滚半成品站点" \
  || bad "建站重载失败仍保留半成品站点"
# 删除 DNS 服务器：有辅服务器时也必须重建 bind 配置，不能直接 return slaveDel。
grep -Fq "if (!daocall('slaves', 'slaveDel', array(\$server)))" \
  "$WEBROOT/framework/api/server.api.php" \
  && ! grep -Fq "return daocall('slaves', 'slaveDel', array(\$server));" \
       "$WEBROOT/framework/api/server.api.php" \
  && ok "serverDel 有辅服务器时仍重建 bind 配置" \
  || bad "serverDel 有辅服务器时跳过 bindInit"

# 添加子域名时若 *.主域 已被暂停用户占用，应解绑该泛域名（$domain2）；
# 原实现误传精确域名 $domain，delInfo 删除 0 行返回 false，分支直接报错，
# 泛域名永远无法释放（同一分支的精确域名处理是对的，可对照）。
wildcard_body=$(grep -A18 "\$domain2 = '\*' . substr(\$domain" "$WEBROOT/vhost/control/domain.ctl.php")
body_has "$wildcard_body" "array(\$ret['vhost'], \$domain2, 0, null)" \
  && ! body_has "$wildcard_body" "array(\$ret['vhost'], \$domain, 0, null)" \
  && ok "泛域名占用时按实际被占泛域名解绑" \
  || bad "泛域名占用时仍错误解绑精确域名"

# ── CDN 节点：区域分组 / 主备 IP / 版本与一键升级 ──────────
# 历史库 manynode 只有基础列，新增列必须请求内惰性迁移，否则未跑 upgrade.sql
# 的环境一打开多节点页就因 SELECT 缺列整页 500。
grep -Fq "PRAGMA table_info" "$WEBROOT/framework/dao/manynode.dao.php" \
  && grep -Fq "'region' => 'TEXT NULL'" "$WEBROOT/framework/dao/manynode.dao.php" \
  && grep -Fq "'backup_host' => 'TEXT NULL'" "$WEBROOT/framework/dao/manynode.dao.php" \
  && grep -Fq "'version' => 'INTEGER NOT NULL DEFAULT 0'" "$WEBROOT/framework/dao/manynode.dao.php" \
  && ok "manynode 新列自愈迁移" \
  || bad "manynode 新列仍依赖未执行的 upgrade.sql"
grep -Fq "alter table manynode add column region" "$WEBROOT/admin/control/upgrade.sql" \
  && grep -Fq "alter table manynode add column backup_host" "$WEBROOT/admin/control/upgrade.sql" \
  && grep -Fq "alter table manynode add column version" "$WEBROOT/admin/control/upgrade.sql" \
  && grep -Fq "[region] text NULL" "$WEBROOT/admin/control/kangle.sql" \
  && ok "安装/升级脚本包含节点新列" \
  || bad "安装/升级脚本缺少节点新列"
# 主 IP 不可达时按备用 IP 顺序重试；非法/重复地址要被过滤，避免拼出坏 URL。
grep -Fq "private function nodeHosts" "$WEBROOT/framework/api/cdnPrimary.api.php" \
  && grep -Fq "private function resolveNode" "$WEBROOT/framework/api/cdnPrimary.api.php" \
  && grep -Fq '$this->get_version($candidate)' "$WEBROOT/framework/api/cdnPrimary.api.php" \
  && ok "CDN 节点主/备 IP 自动故障转移" \
  || bad "CDN 节点仍只使用主 IP"
grep -Fq "public function sync_region" "$WEBROOT/framework/api/cdnPrimary.api.php" \
  && grep -Fq "public function check_versions" "$WEBROOT/framework/api/cdnPrimary.api.php" \
  && grep -Fq "public function upgrade_nodes" "$WEBROOT/framework/api/cdnPrimary.api.php" \
  && ok "CDN 支持按区域同步/版本检查/集中升级" \
  || bad "CDN 缺少区域同步或版本升级能力"
grep -Fq "public function upgrade()" "$WEBROOT/api/control/cdn.ctl.php" \
  && grep -Fq "admin/control/upgrade.sql" "$WEBROOT/api/control/cdn.ctl.php" \
  && grep -Fq "'upgraded' => 1" "$WEBROOT/api/control/cdn.ctl.php" \
  && ok "辅节点提供受 skey 保护的升级接口" \
  || bad "辅节点缺少升级接口"
grep -Fq "private function ensureNodeProbes" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "private function normalizeBackupHost" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "public function syncRegion" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "public function checkVersions" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "public function upgradeNodes" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "public function upgradeNode" "$WEBROOT/admin/control/manynode.ctl.php" \
  && ok "多节点后台接线区域/备用IP/单节点与批量升级动作" \
  || bad "多节点后台动作不完整"
# 编辑节点必须走 UPDATE：REPLACE 会清空版本、同步状态与同步时间。
grep -Fq "if (is_array(\$old)) {" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "daocall(\$this->daoname, 'updateManynode', array(\$name, array(" "$WEBROOT/admin/control/manynode.ctl.php" \
  && ok "编辑节点保留版本与同步状态" \
  || bad "编辑节点仍用 REPLACE 清空状态"
# 自动探测清理只限 cdn_<节点名>[_N]，不能误删管理员手工建的目标。
grep -Fq "preg_quote(\$name, '/')" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "cdn_' . preg_quote" "$WEBROOT/admin/control/manynode.ctl.php" \
  && ok "探测清理只作用于自动目标" \
  || bad "探测清理会误删手工目标"
# 主备 IP 监控聚合：任一 IP up 即节点 up，延迟取更优线路。
grep -Fq "\$health[\$node_name]['up'] = true" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "\$health[\$node_name]['status'] = \$agg['up'] ? 1 : 0" "$WEBROOT/admin/control/manynode.ctl.php" \
  && ok "多 IP 健康状态按任一可用聚合" \
  || bad "多 IP 健康状态被单个故障 IP 拉黑"
grep -Fq "FILTER_FLAG_IPV6" "$WEBROOT/framework/api/nodes.api.php" \
  && ok "节点 IPv6 地址按方括号拼接" \
  || bad "节点 IPv6 地址会拼出非法 URL"
# CDNBEST「检查解析」：核对 CDN 站点域名是否解析到任一辅节点 IP。
grep -Fq "public function checkResolution" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "private function resolveHostIps" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "resolveHostIps(\$host)" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "DNS_AAAA" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "inet_pton(\$ip)" "$WEBROOT/admin/control/manynode.ctl.php" \
  && grep -Fq "a=checkResolution" "$WEBROOT/admin/view/default/manynode/pagelist.html" \
  && grep -Fq "resolve_summary" "$WEBROOT/admin/view/default/manynode/pagelist.html" \
  && ok "多节点提供域名解析检查（含 IPv6 节点）" \
  || bad "缺少 CDN 域名解析检查 / IPv6 节点被漏检"
grep -Fq "name='region'" "$WEBROOT/admin/view/default/manynode/addfrom.html" \
  && grep -Fq "name='backup_host'" "$WEBROOT/admin/view/default/manynode/addfrom.html" \
  && grep -Fq "a=syncRegion" "$WEBROOT/admin/view/default/manynode/pagelist.html" \
  && grep -Fq "a=upgradeNodes" "$WEBROOT/admin/view/default/manynode/pagelist.html" \
  && grep -Fq '$master_version' "$WEBROOT/admin/view/default/manynode/pagelist.html" \
  && ok "多节点页面提供区域/备用IP/版本入口" \
  || bad "多节点页面缺少区域/升级入口"

# UI 设计系统一致性：弹层/辅助文本组件必须有定义，模板颜色必须使用已定义变量。
THEME_CSS="$WEBROOT/style/ep-theme.css"
grep -Fq '.modal-overlay {' "$THEME_CSS" \
  && grep -Fq '.modal-content {' "$THEME_CSS" \
  && grep -Fq '.modal-header {' "$THEME_CSS" \
  && grep -Fq '.modal-body {' "$THEME_CSS" \
  && grep -Fq '.modal-footer {' "$THEME_CSS" \
  && grep -Fq '.ep-muted,' "$THEME_CSS" \
  && ok "主题提供对话框与 muted 辅助样式" \
  || bad "主题缺少 modal / muted 组件样式"
if grep -rEn --include='*.html' --include='*.js' -- \
     '--color-(primary|bg-card|bg-base|bg-hover|green)\b' \
     "$WEBROOT/admin/view/default" "$WEBROOT/vhost/view/default" 2>/dev/null; then
  bad "模板仍引用未定义的主题变量"
else
  ok "模板颜色统一使用已定义主题变量"
fi
grep -Fq '<span class="track"></span>' "$WEBROOT/admin/view/default/host/index.html" \
  && grep -Fq "dispatchEvent(new Event('change'" "$WEBROOT/admin/view/default/common/head.html" \
  && ok "开关样式与 change 事件联动正常" \
  || bad "开关仍使用错误类名或未补发 change 事件"
grep -Fq 'class="modal-overlay" id="changePassword"' "$WEBROOT/vhost/view/default/httpauth/index.html" \
  && ok "HTTP 认证改密弹层使用统一对话框组件" \
  || bad "HTTP 认证改密弹层未接入主题"

# ── 安全 / 可靠性 / 性能不变量（全量深度优化）──────────────
has data/kangle/nodewww/webftp/framework/runtime.php 'posix_geteuid() === 0' \
  && has data/kangle/nodewww/webftp/framework/runtime.php 'chmod($__ep_session_dir, 0700)' \
  && ok "root 运行时收紧会话目录权限" \
  || bad "会话目录仍对所有本地用户可写"
has data/kangle/nodewww/webftp/vhost/control/session.ctl.php "array('skey')" \
  && ! grep -Fq "\$GLOBALS['skey']" "$WEBROOT/vhost/control/session.ctl.php" \
  && ok "用户端 SSO 使用设置中的共享密钥" \
  || bad "用户端 SSO 仍引用未初始化的全局密钥"
has data/kangle/nodewww/webftp/framework/api/dnsapi.api.php 'bin2hex(random_bytes(32))' \
  && ok "ACME hook token 使用 CSPRNG" \
  || bad "ACME hook token 仍可预测"
grep -A3 'public function ftp()' "$WEBROOT/vhost/control/index.ctl.php" | grep -q 'require_post()' \
  && ok "FTP 设置写操作强制 POST" \
  || bad "FTP 设置仍可被 GET 触发"
has data/kangle/nodewww/webftp/vhost/control/shell.ctl.php 'shellSafePassword' \
  && ok "节点 shell 参数拒绝元字符" \
  || bad "节点 shell 参数仍可注入"
has data/kangle/nodewww/webftp/framework/api/utils.api.php 'rename($tmp, $file)' \
  && has data/kangle/nodewww/webftp/framework/api/nodes.api.php 'rename($tmp, $filename)' \
  && has data/kangle/nodewww/webftp/framework/api/cron.api.php 'rename($tmpfile, $cronfile)' \
  && has data/kangle/nodewww/webftp/framework/api/filemanager.api.php 'rename($tmp, $target)' \
  && ok "关键配置 / 计划任务 / 文件保存原子替换" \
  || bad "仍有直接截断写入的关键文件"
has data/kangle/nodewww/webftp/framework/lib/webftp.lib.php '$limit = 0' \
  && has data/kangle/nodewww/webftp/framework/lib/webftp.lib.php 'is_writable($dir' \
  && ok "目录列举可提前截断且使用轻量权限检查" \
  || bad "大目录仍全量 stat/fopen"
has data/kangle/nodewww/webftp/framework/api/bind.api.php 'named-checkconf' \
  && ok "named 配置写入前做语法校验" \
  || bad "named 配置校验仍为空实现"
dead_left=0
for f in admin/control/system.ctl.php admin/view/default/common.html \
         admin/view/default/scripts/common.js admin/view/default/scripts/jquery.js \
         vhost/control/webftpsso.ctl.php vhost/view/default/js/cache.js; do
  if [[ -e "$WEBROOT/$f" ]]; then
    bad "无用文件未清理: $f"
    dead_left=1
  fi
done
[[ "$dead_left" -eq 0 ]] && ok "无用控制器 / 空脚本 / 无引用 JS 已清理"
has data/kangle/nodewww/webftp/admin/view/default/manynode/pagelist.html '{{$STATIC}}scripts/manynode.js' \
  && ! has data/kangle/nodewww/webftp/admin/view/default/manynode/pagelist.html '{{$STATIC}}/scripts/manynode.js' \
  && ok "多节点脚本路径无双斜杠" \
  || bad "多节点脚本路径仍为双斜杠"
has data/kangle/nodewww/webftp/framework/runtime.php 'function ep_php_cli_binary' \
  && has data/kangle/nodewww/webftp/framework/api/cron.api.php 'ep_php_cli_binary()' \
  && has data/kangle/nodewww/webftp/framework/api/process.api.php 'ep_php_cli_binary()' \
  && ! grep -Fq '/usr/bin/php74' "$WEBROOT/framework/api/cron.api.php" \
  && ! grep -Fq '/usr/bin/php74' "$WEBROOT/framework/api/process.api.php" \
  && ok "计划任务 / shell 命令兼容 php74 与 php8 基座" \
  || bad "仍硬编码 /usr/bin/php74"
has data/kangle/nodewww/webftp/admin/control/security.ctl.php 'rename($crt_tmp, $crtfile)' \
  && has data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php 'rename($crt_tmp, $crt_target)' \
  && has data/kangle/nodewww/webftp/api/control/cert.ctl.php 'rename($crt_tmp, $crt_target)' \
  && ok "证书部署使用临时文件原子替换" \
  || bad "证书部署仍先删后写"
has data/kangle/nodewww/webftp/framework/api/bind.api.php 'is_executable($bin)' \
  && ok "named-checkconf 仅在实际可执行时调用" \
  || bad "named-checkconf 可能因不可执行而阻断同步"
if find "$WEBROOT/vhost/view/default/webftp" -maxdepth 1 \( -name '*.gif' -o -name '*.png' \) 2>/dev/null | grep -q .; then
  bad "旧文件管理器图片仍未清理"
else
  ok "旧文件管理器图片已清理"
fi
[[ ! -e "$WEBROOT/style/busy.gif" ]] && ok "无引用 busy.gif 已清理" || bad "busy.gif 仍存在"

# ── 性能：批量取域名（消除 N+1）与 access.xml 只读一次 ──
has data/kangle/nodewww/webftp/framework/dao/vhostinfo.dao.php 'function getDomainMap(array $vhosts)' \
  && has data/kangle/nodewww/webftp/admin/control/manynode.ctl.php "daocall('vhostinfo', 'getDomainMap'" \
  && has data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php "daocall('vhostinfo', 'getDomainMap'" \
  && ! has data/kangle/nodewww/webftp/admin/control/manynode.ctl.php "daocall('vhostinfo', 'getDomain'" \
  && ! has data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php "daocall('vhostinfo', 'getDomain'" \
  && ok "站点域名批量查询，消除逐站点 N+1" \
  || bad "仍有逐站点域名查询"

has data/kangle/nodewww/webftp/vhost/control/anticc.ctl.php '$access_xml' \
  && [[ "$(grep -Fc "file_get_contents(\$doc_root . '/access.xml')" "$WEBROOT/vhost/control/anticc.ctl.php")" -eq 1 ]] \
  && ok "access.xml 只读一次，不再随链路重复读盘" \
  || bad "access.xml 仍在循环内重复读取"

# ── PHP 8 未定义变量/属性回归（静态分析发现）──────────────────
# switchIp 关闭 IP 封禁曾访问不存在的 $this->access，PHP 8 下直接 500 且封禁不解除。
if grep -Fq '$this->access' "$WEBROOT/vhost/control/cdn.ctl.php"; then
  bad "CDN 封禁开关仍访问未定义的 \$this->access"
else
  ok "CDN 封禁开关使用局部 Access 实例"
fi
has data/kangle/nodewww/webftp/vhost/control/cdn.ctl.php '$expire = 0;' \
  && ok "CDN 封禁永久有效期有默认值" || bad "CDN 封禁未初始化 expire"
has data/kangle/nodewww/webftp/admin/control/nodes.ctl.php "\$msg = '';" \
  && ok "节点初始化不再使用未定义的 \$msg" || bad "节点初始化仍可能使用未定义 \$msg"
if grep -Fq "assign('php_extend', \$php_extend)" "$WEBROOT/framework/api/nodes.api.php"; then
  bad "节点初始化仍引用从未赋值的 \$php_extend"
else
  ok "节点初始化不再引用未定义的 \$php_extend"
fi
has data/kangle/nodewww/webftp/framework/lib/whm.lib.php '$ar = array();' \
  && ok "WHM 空结果归一为数组" || bad "WHM 空结果仍可能返回未定义变量"
has data/kangle/nodewww/webftp/framework/dao/records.dao.php "\$where = '';" \
  && ok "解析记录删除的 where 有默认值" || bad "解析记录删除仍可能使用未定义 where"
has data/kangle/nodewww/webftp/framework/dao/vhostwebapp.dao.php '$id = null;' \
  && ok "应用记录 ID 异常时有默认值" || bad "应用记录 ID 仍可能未定义"
has data/kangle/nodewww/webftp/framework/api/checkparam.api.php '$a = array();' \
  && ok "批量参数过滤空输入返回数组" || bad "批量参数过滤空输入返回未定义变量"
has data/kangle/nodewww/webftp/framework/api/utils.api.php "\$macaddr = '';" \
  && ok "MAC 地址未匹配时返回空串" || bad "MAC 地址未匹配时返回未定义变量"
has data/kangle/nodewww/webftp/framework/api/dnsapi.api.php 'use ($rr, $nameFilter)' \
  && ok "百度云记录过滤闭包捕获域名参数" || bad "百度云记录过滤闭包未捕获 nameFilter"
if grep -Eq -- '->run\(array\(\$cmd, \$cmd2\), null, \$pipes, null, null, \$stderr\)' "$WEBROOT/framework/api/backup.api.php"; then
  bad "增量备份仍把未定义 \$stderr 传给 Process::run"
else
  ok "增量备份不再传递未定义的 stderr 参数"
fi

# ── 外部命令统一 OS 超时兜底 ──
has data/kangle/nodewww/webftp/framework/runtime.php 'function ep_cmd_timeout' \
  && has data/kangle/nodewww/webftp/framework/api/docker.api.php 'ep_cmd_timeout(' \
  && has data/kangle/nodewww/webftp/framework/api/host.api.php 'ep_cmd_timeout(' \
  && has data/kangle/nodewww/webftp/framework/api/filemanager.api.php 'ep_cmd_timeout(' \
  && has data/kangle/nodewww/webftp/framework/api/backup.api.php 'return ep_cmd_timeout(' \
  && ok "外部命令统一 OS 超时兜底（docker/host/文件管理/备份）" \
  || bad "仍有 exec 无超时兜底"

# ── 管道式外部命令的排空与超时（备份 / 恢复）──────────────
# 顺序读 stdout→stderr 会在子进程先写满 stderr 时互相阻塞；必须并发排空。
has data/kangle/nodewww/webftp/framework/lib/process.lib.php 'stream_select(' \
  && has data/kangle/nodewww/webftp/framework/lib/process.lib.php 'EP_PROC_TIMEOUT' \
  && ok "Process::result 并发排空管道并带兜底超时" \
  || bad "Process::result 仍可能因管道写满 / 子进程卡死而挂住"
# 外部 API 的证书签发入口与后台 acmessl 一样，需要 timeout 兜底。
has data/kangle/nodewww/webftp/api/control/cert.ctl.php 'EP_ACME_TIMEOUT' \
  && ok "API 证书签发有超时兜底" || bad "API 证书签发仍可能永久阻塞"
# 分钟级签发前释放 PHP 会话锁，否则同一管理员的其他页面全部排队。
has data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php 'session_write_close()' \
  && ok "ACME 签发前释放会话锁" || bad "ACME 签发仍持有会话锁拖住后台"
# 解释器路径不得写死 php74：仅含 php8 的基座会静默失败。
for f in admin/control/backup.ctl.php framework/api/remotestorage.api.php \
         admin/control/acmessl.ctl.php api/control/cert.ctl.php; do
  if grep -Fq "/usr/bin/php74" "$ROOT/data/kangle/nodewww/webftp/$f"; then
    bad "$(basename "$f") 仍写死 /usr/bin/php74"
  else
    ok "$(basename "$f") 解释器按运行时探测"
  fi
done

# 写操作必须只接受 POST：状态变更类动作若允许 GET，一个 <img src> 或预取就能
# 触发删除 / 重启 / 重建。命名按动词识别，只读的查状态 / 取文件动作列入白名单。
if command -v python3 >/dev/null 2>&1; then
  get_writes="$(python3 - "$ROOT/data/kangle/nodewww/webftp" <<'PY'
import re, sys, glob, os
web = sys.argv[1]
verbs = re.compile(r'(del|delete|remove|add|save|set|update|change|reset|clean|clear|apply|install|uninstall|start|stop|restart|enable|disable|import|upload|create|bind|unbind|kill|exec|run|reload|edit|modify|commit|send|push|renew|issue|revoke|upgrade|flush|purge|toggle|switch|move|rename|copy|mkdir|chmod|sync)', re.I)
skip = re.compile(r'(From|Form)$')
allow = {'admin/control/index.ctl.php:checkBind',        # 只查绑定状态，不改数据
         'admin/control/bind.ctl.php:bindInstallSelect',  # 只判断 named 是否已安装
         'admin/control/access.ctl.php:saveFile',         # 实为导出 filter.txt，名称里的 save 是历史遗留
         'admin/control/session.ctl.php:upgrade',         # 升级引导页，浏览器地址栏直接进入，按版本号幂等
         'vhost/control/phpset.ctl.php:phpset',           # 打开页面时幂等补齐 ini 强制项
         'vhost/control/webapp.ctl.php:ajaxCheckAppinstall', # 只查询应用安装状态
         'vhost/control/webftp.ctl.php:editfrom'}         # 只读取文件内容给编辑器
out = []
for ctl in sorted(glob.glob(os.path.join(web, 'admin/control/*.ctl.php')) +
                  glob.glob(os.path.join(web, 'vhost/control/*.ctl.php'))):
    rel = os.path.relpath(ctl, web).replace(os.sep, '/')
    text = open(ctl, encoding='utf-8', errors='replace').read()
    for m in re.finditer(r'public\s+function\s+([A-Za-z0-9_]+)\s*\(([^)]*)\)\s*\{', text):
        name = m.group(1)
        if not verbs.search(name) or skip.search(name) or (rel + ':' + name) in allow:
            continue
        # 方法体只截到下一个方法声明，否则会把后面 requirePost 辅助函数自身的
        # 定义算进来，造成漏报。
        end = len(text)
        nxt = re.search(r'\n\t(public|private|protected)\s+function\s', text[m.end():])
        if nxt:
            end = m.end() + nxt.start()
        end = min(end, m.end() + 1500)
        body = text[m.end():end]
        if 'requirePost' in body or 'require_post' in body:
            continue
        out.append('%s::%s' % (rel, name))
print(' '.join(out))
PY
)"
  if [[ -z "$get_writes" ]]; then
    ok "写操作动作全部限定 POST"
  else
    bad "存在可用 GET 触发的写操作: $get_writes"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过写操作 POST 扫描\n'
fi

# PHP 8 已移除的函数：一旦命中就是 fatal error，而且只有真正执行到那一行才暴露，
# 静态扫描比等用户在某个冷门页面点一下更可靠。
php8_bad="$(grep -rnE --include='*.php' '(^|[^A-Za-z0-9_>$])(each|create_function|money_format|ereg|eregi|get_magic_quotes_gpc|get_magic_quotes_runtime|utf8_encode|utf8_decode|mysql_query|mysql_connect|mysql_fetch_array)[[:space:]]*\(' \
  "$ROOT/data/kangle/nodewww/webftp/admin" \
  "$ROOT/data/kangle/nodewww/webftp/vhost" \
  "$ROOT/data/kangle/nodewww/webftp/framework" \
  "$ROOT/data/kangle/nodewww/webftp/api" 2>/dev/null | grep -v '/lng/' || true)"
if [[ -z "$php8_bad" ]]; then
  ok "未使用 PHP 8 已移除的函数"
else
  bad "存在 PHP 8 已移除的函数调用"
  printf '%s\n' "$php8_bad" | head -5
fi

printf '\n----------------------------------------------\n'
printf 'PASS=%d FAIL=%d\n' "$PASS" "$FAIL"
[[ "$FAIL" -eq 0 ]] || exit 1
