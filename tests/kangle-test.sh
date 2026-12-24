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

# ── FTP 认证器必须使用参数化查询，禁止 UNION 伪造身份 ───────────────
# 旧 pureftp_auth ELF 把 AUTHD_ACCOUNT 直接拼进 name='%s'。为在红/绿 A/B
# 中执行同一份真实程序，旧 ELF 用 LD_PRELOAD 仅把硬编码 vhs.db 重定向到临时库；
# 当前脚本实现则通过 NEXPANEL_VHS_DB 指向同一临时库，不接触真实 /vhs。
_pureftp_tmp="$(mktemp -d 2>/dev/null || true)"
if [[ -n "$_pureftp_tmp" ]] && command -v php >/dev/null 2>&1; then
  _pureftp_php="$(command -v php)"
  _pureftp_auth="$ROOT/data/kangle/bin/pureftp_auth"
  _pureftp_preload=""
  _pureftp_setup_error=0
  cat > "$_pureftp_tmp/init.php" <<'PHPEOF'
<?php
$pdo = new PDO('sqlite:' . $argv[1]);
$pdo->exec('CREATE TABLE vhost (name TEXT, passwd TEXT, doc_root TEXT, uid INTEGER, gid INTEGER, status INTEGER, ftp_connect INTEGER, ftp_usl INTEGER, ftp_dsl INTEGER, ftp_subdir TEXT, ftp INTEGER)');
$insert = $pdo->prepare('INSERT INTO vhost VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
$insert->execute(array('victim', md5('correct'), '/srv/victim', 1001, 1001, 0, 5, 1024, 2048, 'wwwroot', 1));
$insert->execute(array('disabled', md5('test'), '/srv/disabled', 1002, 1002, 0, 2, 0, 0, '', 0));
PHPEOF
  php "$_pureftp_tmp/init.php" "$_pureftp_tmp/vhs.db" || _pureftp_setup_error=1

  _pureftp_magic="$(head -c 4 "$_pureftp_auth" 2>/dev/null | od -An -tx1 | tr -d ' \n')"
  if [[ "$_pureftp_magic" == '7f454c46' ]]; then
    if ! command -v cc >/dev/null 2>&1; then
      _pureftp_setup_error=1
    else
      cat > "$_pureftp_tmp/sqlite_redirect.c" <<'CEOF'
#define _GNU_SOURCE
#include <dlfcn.h>
#include <sqlite3.h>
#include <stdlib.h>
int sqlite3_open(const char *filename, sqlite3 **db)
{
    static int (*real_open)(const char *, sqlite3 **) = NULL;
    const char *test_db = getenv("NP_TEST_VHS_DB");
    if (!real_open) real_open = dlsym(RTLD_NEXT, "sqlite3_open");
    if (!real_open) return SQLITE_ERROR;
    if (test_db && *test_db) filename = test_db;
    return real_open(filename, db);
}
CEOF
      cc -shared -fPIC -O2 -o "$_pureftp_tmp/sqlite_redirect.so" \
        "$_pureftp_tmp/sqlite_redirect.c" -ldl || _pureftp_setup_error=1
      _pureftp_preload="$_pureftp_tmp/sqlite_redirect.so"
    fi
  fi

  if [[ "$_pureftp_setup_error" -ne 0 ]]; then
    bad "FTP 认证隔离测试初始化失败（PHP/PDO SQLite 或旧 ELF 所需的 cc 不可用）"
  else
    run_pureftp_auth()
    {
      if [[ -n "$_pureftp_preload" ]]; then
        NP_TEST_VHS_DB="$_pureftp_tmp/vhs.db" LD_PRELOAD="$_pureftp_preload" \
          AUTHD_ACCOUNT="$1" AUTHD_PASSWORD="$2" "$_pureftp_auth" 2>&1
      else
        NEXPANEL_PHP_BIN="$_pureftp_php" NEXPANEL_VHS_DB="$_pureftp_tmp/vhs.db" \
          AUTHD_ACCOUNT="$1" AUTHD_PASSWORD="$2" "$_pureftp_auth" 2>&1
      fi
    }

    _pureftp_bad=()
    _pureftp_expected="$(printf 'auth_ok:1\ndir:/srv/victim/wwwroot/./\nuid:1001\ngid:1001\nper_user_max:5\nthrottling_bandwidth_ul:1048576\nthrottling_bandwidth_dl:2097152\nend')"
    _pureftp_normal="$(run_pureftp_auth victim correct)"
    [[ "$_pureftp_normal" == "$_pureftp_expected" ]] \
      || _pureftp_bad+=('normal_login_or_protocol_changed')
    _pureftp_wrong="$(run_pureftp_auth victim wrong)"
    [[ "$_pureftp_wrong" == "$(printf 'auth_ok:0\nend')" ]] \
      || _pureftp_bad+=('wrong_password_accepted_or_protocol_changed')
    _pureftp_disabled="$(run_pureftp_auth disabled test)"
    [[ "$_pureftp_disabled" == "$(printf 'auth_ok:0\nend')" ]] \
      || _pureftp_bad+=('ftp_disabled_account_accepted')
    _pureftp_attack="$(run_pureftp_auth "' UNION SELECT 'forged','098f6bcd4621d373cade4e832627b4f6','/tmp',1234,1235,0,9,111,222,'chosen' -- " test)"
    [[ "$_pureftp_attack" == "$(printf 'auth_ok:0\nend')" ]] \
      || _pureftp_bad+=('union_injection_authenticated')

    if [[ "${#_pureftp_bad[@]}" -eq 0 ]]; then
      ok "FTP 认证参数化查询阻止 UNION 身份伪造且正常登录/配额协议不变"
    else
      bad "FTP 认证 SQL 注入或正常认证回归：${_pureftp_bad[*]}"
      printf '       union_response=%q\n' "$_pureftp_attack"
    fi
  fi
  rm -rf -- "$_pureftp_tmp"
else
  printf '\033[1;33m[SKIP]\033[0m 无 PHP 或临时目录，跳过 FTP 认证注入校验\n'
fi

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
# WHM 未传超时时默认 60s，避免节点失联永久阻塞 FPM worker。
grep -Fq "define('EP_WHM_DEFAULT_TIMEOUT', 60)" "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
  && grep -Fq "define('EP_WHM_DEFAULT_TIMEOUT', 60)" "$ROOT/data/kangle/nodewww/webftp/framework/lib/whmdom.lib.php" \
  && grep -Fq '$opts['"'"'http'"'"']['"'"'timeout'"'"'] = intval($tmo);' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
  && grep -Fq '$opts['"'"'http'"'"']['"'"'timeout'"'"'] = intval($tmo);' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whmdom.lib.php" \
  && ok "WHM 远程调用默认 60s 超时（无超时调用不再永久阻塞）" \
  || bad "WHM 远程调用仍可能无超时永久阻塞"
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
  "admin/view/default/vhostproduct/sell.html|value=\"{{\$vhost.name|default:''|escape}}\"" \
  "vhost/view/default/domain/add.html|value=\"{{\$domain.domain|default:''|escape}}\"" \
  "vhost/view/default/info/showErrorPage.html|value=\"{{\$info.name|default:''|escape}}\"" \
  'admin/view/default/manynode/addfrom.html|value="{{$node.host|escape}}"' \
  'admin/view/default/acmessl/view.html|{{$v.name|escape}}' \
  "admin/view/default/backup/index.html|type=\"password\" value=\"\" placeholder=\"{{if \$setting.ftp_passwd|default:''}}已保存（留空表示不修改）{{else}}请输入密码{{/if}}\"" \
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
if grep -Fq "escapeshellarg(\$this->db_passwd)" "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  || grep -Fq "escapeshellarg(\$this->db_passwd)" "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  || grep -Fq "'-p' . \$this->db_passwd" "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  || grep -Fq "'-p' . \$this->db_passwd" "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php"; then
  bad "备份/恢复仍把 MySQL 口令拼入客户端 argv"
else
  ok "备份/恢复全平台通过 MYSQL_PWD 且不暴露口令 argv"
fi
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

# ── 恢复解压：归档条目必须先校验（zip-slip / 软链逃逸）────────────
# 恢复流程以 root 把归档解到 /vhs/kangle/etc、备份目录和站点根：归档里一条
# `../../etc/...` 或软链条目就能把文件写到目标目录之外。文件管理器解压早已
# 校验条目，恢复流程此前直接 exec 7z，属于同一类缺陷的另一条入口。
ARC_RT="$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"
ARC_RS="$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php"
if grep -Fq 'function ep_archive_list_safe(' "$ARC_RT" \
   && [ "$(grep -c 'assertArchiveSafe(' "$ARC_RS")" -ge 4 ]; then
  ok "恢复解压前统一校验归档条目"
else
  bad "恢复解压直接信任归档路径（zip-slip 可写出目标目录）"
fi
grep -Fq 'EP_ARCHIVE_TIMEOUT' "$ARC_RT" \
  && ok "7z 归档清单读取带超时兜底（避免拖死 FPM worker）" \
  || bad "7z 归档清单读取无超时，异常归档可永久占用 worker"

_arc_tmp="$(mktemp -d 2>/dev/null || true)"
RT7Z="$ROOT/data/kangle/bin/7z"
if [ -n "$_arc_tmp" ] && [ -x "$RT7Z" ]; then
  mkdir -p "$_arc_tmp/src"
  printf 'ok\n' > "$_arc_tmp/src/ok.txt"
  cat > "$_arc_tmp/mk.php" <<'PHPEOF'
<?php
$z = new ZipArchive();
if ($z->open($argv[1], ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) exit(1);
$z->addFromString('../evil.txt', 'x');
$z->addFromString('ok.txt', 'x');
$z->close();
exit(0);
PHPEOF
  ( cd "$_arc_tmp" && "$RT7Z" a -t7z safe.7z src/ok.txt >/dev/null 2>&1 ) || true
  php "$_arc_tmp/mk.php" "$_arc_tmp/trav.zip" >/dev/null 2>&1 || true
  ( cd "$_arc_tmp" \
      && ln -s /etc/passwd src/link 2>/dev/null \
      && "$RT7Z" a -snl -t7z link.7z src/link >/dev/null 2>&1 ) || true
  # 目标目录被站点用户换成软链：条目本身合法，但落盘会以 root 写到站点外
  ( cd "$_arc_tmp" \
      && mkdir -p p2/inside \
      && echo x > p2/inside/ok.txt \
      && "$RT7Z" a -t7z tgt.7z p2/inside/ok.txt >/dev/null 2>&1 ) || true
  cat > "$_arc_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$name = 'ep_archive_list_safe';
$start = strpos($src, 'function ' . $name . '(');
$open = $start === false ? false : strpos($src, '{', $start);
if ($open === false) exit(2);
$depth = 0;
$end = -1;
$len = strlen($src);
for ($i = $open; $i < $len; ++$i) {
    if ($src[$i] === '{') ++$depth;
    elseif ($src[$i] === '}' && --$depth === 0) { $end = $i; break; }
}
if ($end < 0) exit(2);
eval(substr($src, $start, $end - $start + 1));
$bin = $argv[2];
$dir = $argv[3];
$safe = ep_archive_list_safe($bin, $dir . '/safe.7z');
$trav = ep_archive_list_safe($bin, $dir . '/trav.zip');
$link = ep_archive_list_safe($bin, $dir . '/link.7z');
$junk = ep_archive_list_safe($bin, $dir . '/missing.7z');

/* 解压目标里 p2 是软链：条目 p2/inside/ok.txt 会以 root 写到链接目标。 */
@mkdir($dir . '/tgtlink', 0777, true);
@mkdir($dir . '/tgtout', 0777, true);
@symlink($dir . '/tgtout', $dir . '/tgtlink/p2');
$tgt_link = ep_archive_list_safe($bin, $dir . '/tgt.7z', $dir . '/tgtlink');

/* 对照组：同样的归档解到干净目录必须放行。 */
@mkdir($dir . '/tgtok/p2/inside', 0777, true);
$tgt_ok = ep_archive_list_safe($bin, $dir . '/tgt.7z', $dir . '/tgtok');

printf("safe=%s trav=%s link=%s junk=%s tgt_link=%s tgt_ok=%s\n",
    var_export($safe, true), var_export($trav, true),
    var_export($link, true), var_export($junk, true),
    var_export($tgt_link, true), var_export($tgt_ok, true));
exit($safe === true && $trav === false && $link === false && $junk === false
    && $tgt_link === false && $tgt_ok === true ? 0 : 1);
PHPEOF
  _arc_out="$(php "$_arc_tmp/probe.php" "$ARC_RT" "$RT7Z" "$_arc_tmp" 2>&1)"
  _arc_rc=$?
  if [ "$_arc_rc" -eq 0 ]; then
    ok "归档守卫放行正常包、拒绝穿越与符号链接条目"
  else
    bad "归档守卫未拦住穿越/符号链接归档"
    printf '       archive_probe_rc=%s %s\n' "$_arc_rc" "$_arc_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 7z 不可执行，跳过归档守卫行为验证\n'
fi
[ -z "$_arc_tmp" ] || rm -rf -- "$_arc_tmp"

# ── 带签名的 SSO 跳转：同源必须 scheme/host/port 全等 ─────────────
# 旧 ep_sso_safe_redirect() 只比对主机名：https://panel.local:8443/ 与
# http://panel.local/（当前请求为 HTTPS）都会通过，前者把 SSO 交接签名
# 送到同机的另一个服务，后者把签名放进明文链路。两者都等于交出去一次登录。
SSO_SRC="$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"
_sso_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_sso_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_sso_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$start = strpos($src, 'function ep_sso_safe_redirect(');
if ($start === false) exit(2);
$open = strpos($src, '{', $start);
$depth = 0;
$end = -1;
$len = strlen($src);
for ($i = $open; $i < $len; ++$i) {
    if ($src[$i] === '{') ++$depth;
    elseif ($src[$i] === '}' && --$depth === 0) { $end = $i; break; }
}
if ($end < 0) exit(2);
eval(substr($src, $start, $end - $start + 1));
$_SERVER['HTTP_HOST'] = 'panel.local:3312';
$_SERVER['HTTPS'] = 'on';
$cases = array(
    'relative'  => array('?c=webftp', true),
    'path'      => array('/vhost/index.php', true),
    'same'      => array('https://panel.local:3312/x', true),
    'evilhost'  => array('https://evil.example/x', false),
    'otherport' => array('https://panel.local:8443/x', false),
    'downgrade' => array('http://panel.local:3312/x', false),
);
$bad = array();
foreach ($cases as $name => $case) {
    $got = ep_sso_safe_redirect($case[0]);
    $passed = ($got !== '') === $case[1];
    if (!$passed) $bad[] = $name;
}
printf("sso_redirect %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _sso_out="$(php "$_sso_tmp/probe.php" "$SSO_SRC" 2>&1)"
  _sso_rc=$?
  if [ "$_sso_rc" -eq 0 ]; then
    ok "带签名的 SSO 跳转只允许同源 scheme/host/port"
  else
    bad "SSO 跳转可把登录签名送到别的端口或明文地址"
    printf '       sso_redirect_probe_rc=%s %s\n' "$_sso_rc" "$_sso_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 SSO 跳转行为验证\n'
fi
[ -z "$_sso_tmp" ] || rm -rf -- "$_sso_tmp"

# ── 文件名清洗必须剔除控制字符 ───────────────────────────────────
# safeName() 原实现只删 NUL：\r \n \x1b \x7f 会进入真实文件名，随审计记录、
# 7z 列表与 shell 输出原样回显，可在按行解析的日志/终端里伪造内容。
_fm_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_fm_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_fm_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$start = strpos($src, 'private function safeName(');
if ($start === false) exit(2);
$open = strpos($src, '{', $start);
$depth = 0;
$end = -1;
$len = strlen($src);
for ($i = $open; $i < $len; ++$i) {
    if ($src[$i] === '{') ++$depth;
    elseif ($src[$i] === '}' && --$depth === 0) { $end = $i; break; }
}
if ($end < 0) exit(2);
$body = substr($src, $start, $end - $start + 1);
$body = preg_replace('/^\s*private\s+function/', 'public function', $body, 1);
eval('class FmNameProbe { ' . $body . ' }');
$p = new FmNameProbe();
$cases = array(
    'newline' => array("a\nb.php", 'ab.php'),
    'crlf'    => array("x\r\ny", 'xy'),
    'escape'  => array("z\x1b[31m.txt", 'z[31m.txt'),
    'del'     => array("q\x7f.txt", 'q.txt'),
    'nul'     => array("m\x00n.txt", 'mn.txt'),
    'trav'    => array('..', ''),
    'trail'   => array('dir/../', ''),
    'normal'  => array('ok-1.txt', 'ok-1.txt'),
    'dotted'  => array('a..b', 'a..b'),
);
$bad = array();
foreach ($cases as $name => $case) {
    $got = $p->safeName($case[0]);
    if ($got !== $case[1]) $bad[] = $name . '=>' . bin2hex($got);
}
printf("safe_name %s\n", $bad ? 'BAD:' . implode(' ', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _fm_out="$(php "$_fm_tmp/probe.php" "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" 2>&1)"
  _fm_rc=$?
  rm -rf -- "$_fm_tmp"
  if [ "$_fm_rc" -eq 0 ]; then
    ok "文件名清洗剔除控制字符且保留合法名"
  else
    bad "文件名仍可携带控制字符进入日志与命令输出"
    printf '       safe_name_probe_rc=%s %s\n' "$_fm_rc" "$_fm_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过文件名清洗验证\n'
fi

# ── DNS 默认口令/盐必须来自 CSPRNG，不能是可预测的 rand() ─────────
# api/control/dns.ctl.php::get_salt() 同时用于生成新域名的默认管理口令与 salt。
# rand() 是进程级伪随机序列：外部只要掌握 srand 种子（时间/pid 推导或同进程
# 其他调用）就能复现整串输出，从而预测客户的默认 DNS 管理口令。
# 探针直接提取真实方法体：固定 srand(seed) 后连续两次调用若得到同一串，说明
# 仍依赖可预测随机源；CSPRNG（random_int）不受 srand 影响。
_dns_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_dns_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_dns_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$start = strpos($src, 'private function get_salt(');
if ($start === false) exit(2);
$open = strpos($src, '{', $start);
$depth = 0;
$end = -1;
$len = strlen($src);
for ($i = $open; $i < $len; ++$i) {
    if ($src[$i] === '{') ++$depth;
    elseif ($src[$i] === '}' && --$depth === 0) { $end = $i; break; }
}
if ($end < 0) exit(2);
$body = substr($src, $start, $end - $start + 1);
$body = preg_replace('/^\s*private\s+function/', 'public function', $body, 1);
eval('class DnsSaltProbe { ' . $body . ' }');
$p = new DnsSaltProbe();
$alpha = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
$bad = array();
$v6 = $p->get_salt(6);
if (strlen($v6) !== 6) $bad[] = 'len6';
if ($v6 !== '' && strspn($v6, $alpha) !== strlen($v6)) $bad[] = 'charset';
if (strlen($p->get_salt()) !== 8) $bad[] = 'len8';
$long = $p->get_salt(200);
if (!preg_match('/[0-9]/', $long) || !preg_match('/[a-z]/', $long) || !preg_match('/[A-Z]/', $long)) $bad[] = 'classes';
srand(20261213); $a = $p->get_salt(8);
srand(20261213); $b = $p->get_salt(8);
if ($a === $b) $bad[] = 'reproducible';
printf("dns_salt %s sample=%s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok', $v6);
exit($bad ? 1 : 0);
PHPEOF
  _dns_out="$(php "$_dns_tmp/probe.php" "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" 2>&1)"
  _dns_rc=$?
  rm -rf -- "$_dns_tmp"
  if [ "$_dns_rc" -eq 0 ]; then
    ok "DNS 默认口令与 salt 使用 CSPRNG，固定种子不可复现"
  else
    bad "DNS 默认口令/盐可由 rand() 种子复现（可预测凭据）"
    printf '       dns_salt_probe_rc=%s %s\n' "$_dns_rc" "$_dns_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 DNS 凭据随机性验证\n'
fi

# ── DNS 服务器 NS / 辅服务器地址不得注入 zone 与 named.conf ────────
# serverAdd/slaveAdd 只要求 ns 以 '.' 结尾，换行可追加任意 zone 指令：
# "ns1.evil.\n@ IN A 203.0.113.9;x." 末尾仍是 '.'，会随 zone 文件发布并
# 通过 named-checkzone。slave 地址同理会闭合 named.conf 的 server { } 段。
# 探针直接跑真实 domainWriteConf()：恶意 ns 不得落到磁盘，正常 ns 仍须写入。
_ns_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_ns_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_ns_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$runtime = file_get_contents($argv[1]);
$bind = file_get_contents($argv[2]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
$bad = array();
$have_helpers = true;
foreach (array('function ep_dns_hostname_valid(', 'function ep_dns_address_valid(') as $needle) {
    $body = ep_probe_extract($runtime, $needle);
    if ($body === '') { $have_helpers = false; break; }
    eval($body);
}
if (!$have_helpers) {
    $bad[] = 'helpers_missing';
} else {
    foreach (array('ns1.kanglesoft.com.', 'ns.example.com', 'a.b', 'kangle-soft.com') as $h) {
        if (!ep_dns_hostname_valid($h)) $bad[] = 'host_ok';
    }
    $bad_hosts = array(
        "ns1.evil.\n@ IN A 203.0.113.9;x.", "ns1.evil.\r@ IN A 203.0.113.9;x.",
        'ns1.evil. @ IN A 203.0.113.9', 'ns;example.com', 'ns"example.com',
        "ns\\example.com", 'ns/../x', '', '.', 'ns..com', '-ns.example.com',
        'ns-.example.com', str_repeat('a', 64) . '.com', 'ns example.com',
    );
    foreach ($bad_hosts as $h) {
        if (ep_dns_hostname_valid($h)) $bad[] = 'host_bad:' . bin2hex(substr($h, 0, 16));
    }
    foreach (array('1.2.3.4', '2001:db8::1', 'ns1.example.com', 'localhost') as $a) {
        if (!ep_dns_address_valid($a)) $bad[] = 'addr_ok';
    }
    foreach (array("1.2.3.4\n@ IN A 5.6.7.8", '1.2.3.4 ', '203.0.113.9;x', '-bad.example') as $a) {
        if (ep_dns_address_valid($a)) $bad[] = 'addr_bad:' . bin2hex(substr($a, 0, 16));
    }
}
$method = ep_probe_extract($bind, 'private function domainWriteConf(');
if ($method === '') exit(2);
$method = preg_replace('/^\s*private\s+function/', 'public function', $method, 1);
eval('class BindNsProbe {
    public $zonedir;
    public $err = "";
    ' . $method . '
    private function getHashDir($domain) { $m = strtolower(md5($domain)); return substr($m, 0, 2) . "/" . strtolower($domain); }
    private function checkZone($d, $f) { return true; }
    private function setErrorMsg($m) { $this->err = $m; }
}');
function daocall($m, $a = '', $args = array())
{
    if ($m === 'domains') return array('server' => 'srv1');
    if ($m === 'servers') return array('ns' => $GLOBALS['EP_NS_PAYLOAD']);
    if ($m === 'slaves') return array();
    return array();
}
$tmp = sys_get_temp_dir() . '/epns' . getmypid();
@mkdir($tmp, 0700, true);
$p = new BindNsProbe();
$p->zonedir = $tmp . '/';
$GLOBALS['EP_NS_PAYLOAD'] = "ns1.evil.\n@ IN A 203.0.113.9;x.";
$ret = $p->domainWriteConf('evil.test', 'any', array());
$file = $tmp . '/' . substr(strtolower(md5('evil.test')), 0, 2) . '/evil.test/any';
$leak = is_file($file) && preg_match('/@[ \t]+IN[ \t]+A/', file_get_contents($file));
if ($ret !== false || $leak) $bad[] = 'injection_allowed';
$GLOBALS['EP_NS_PAYLOAD'] = 'ns1.good.example.';
$ret2 = $p->domainWriteConf('good.test', 'any', array());
$file2 = $tmp . '/' . substr(strtolower(md5('good.test')), 0, 2) . '/good.test/any';
if ($ret2 !== true || !is_file($file2) || strpos(file_get_contents($file2), 'NS') === false) $bad[] = 'good_rejected';
foreach (glob($tmp . '/*/*/any') as $f) @unlink($f);
printf("dns_ns %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _ns_out="$(php "$_ns_tmp/probe.php" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" 2>&1)"
  _ns_rc=$?
  rm -rf -- "$_ns_tmp"
  if [ "$_ns_rc" -eq 0 ]; then
    ok "DNS NS 与辅服务器地址经白名单校验，恶意值无法注入 zone/named.conf"
  else
    bad "DNS NS/辅服务器地址未校验，换行可注入 zone 或 named.conf"
    printf '       dns_ns_probe_rc=%s %s\n' "$_ns_rc" "$_ns_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 DNS NS 注入验证\n'
fi

# 所有写入边界与渲染落点都必须复用同一组校验函数，不能只在表单层拦。
_ns_web="$ROOT/data/kangle/nodewww/webftp"
if grep -Fq 'ep_dns_hostname_valid' "$_ns_web/framework/api/bind.api.php" \
    && grep -Fq 'ep_dns_address_valid' "$_ns_web/framework/api/bind.api.php" \
    && grep -Fq 'ep_dns_hostname_valid' "$_ns_web/framework/api/server.api.php" \
    && grep -Fq 'ep_dns_hostname_valid' "$_ns_web/framework/api/slave.api.php" \
    && grep -Fq 'ep_dns_address_valid' "$_ns_web/framework/api/slave.api.php" \
    && [ "$(grep -c 'ep_dns_hostname_valid' "$_ns_web/admin/control/servers.ctl.php")" -ge 2 ] \
    && [ "$(grep -c 'ep_dns_hostname_valid' "$_ns_web/admin/control/slave.ctl.php")" -ge 2 ] \
    && [ "$(grep -c 'ep_dns_address_valid' "$_ns_web/admin/control/slave.ctl.php")" -ge 2 ]; then
  ok "DNS NS/地址校验在控制器、API 与渲染落点复用同一实现"
else
  bad "仍有 DNS 写入/渲染路径绕过 ns 与地址校验"
fi

# ── 外部 DNS 同步的线路（view）数据必须校验后再入库 ───────────────
# 外部同步走明文 HTTP，原实现先 viewsDel() 再逐条 viewsAdd() 且忽略写库结果：
# 一条非法 name/key 落库就会让 bindInit 永久失败，一次写库异常会把本机全部
# DNS 线路清空。线路名/密钥会进入 named.conf 与 zone 路径，必须与表单同口径。
_view_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_view_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_view_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$runtime = file_get_contents($argv[1]);
$sync = file_get_contents($argv[2]);
$ctl = file_get_contents($argv[3]);
$bind = file_get_contents($argv[4]);
$viewsctl = file_get_contents($argv[5]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
$bad = array();
$have = true;
foreach (array('function ep_dns_view_name_valid(', 'function ep_dns_view_key_valid(') as $needle) {
    $body = ep_probe_extract($runtime, $needle);
    if ($body === '') { $have = false; break; }
    eval($body);
}
if (!$have) {
    $bad[] = 'helpers_missing';
} else {
    foreach (array('default', 'any', 'view_1', 'A1', '_') as $n) {
        if (!ep_dns_view_name_valid($n)) $bad[] = 'name_ok';
    }
    foreach (array('../x', 'a b', 'a"b', 'a/b', '', 'a;b', "a\nb", str_repeat('a', 65)) as $n) {
        if (ep_dns_view_name_valid($n)) $bad[] = 'name_bad';
    }
    foreach (array(base64_encode('0123456789abcdef'), str_repeat('A', 16), str_repeat('A', 512)) as $k) {
        if (!ep_dns_view_key_valid($k)) $bad[] = 'key_ok';
    }
    foreach (array('', 'short', 'a"b' . str_repeat('A', 15), 'a b' . str_repeat('A', 15), str_repeat('A', 513)) as $k) {
        if (ep_dns_view_key_valid($k)) $bad[] = 'key_bad';
    }
}
$method = ep_probe_extract($sync, 'private function filterSyncViews(');
if ($method === '') {
    $bad[] = 'filter_missing';
} else {
    $method = preg_replace('/^\s*private\s+function/', 'public function', $method, 1);
    eval('class SyncViewsProbe { ' . $method . ' }');
    $p = new SyncViewsProbe();
    $good = $p->filterSyncViews(array(
        array('name' => 'any', 'key' => str_repeat('A', 16)),
        array('name' => 'ct', 'key' => ''),
    ));
    if (!is_array($good) || count($good) !== 2 || $good[1]['key'] !== '') $bad[] = 'filter_good';
    if ($p->filterSyncViews(array(array('name' => '../x', 'key' => str_repeat('A', 16)))) !== false) $bad[] = 'filter_badname';
    if ($p->filterSyncViews(array(array('name' => 'any', 'key' => 'bad key'))) !== false) $bad[] = 'filter_badkey';
    if ($p->filterSyncViews('nope') !== false) $bad[] = 'filter_nonarray';
    if ($p->filterSyncViews(array('scalar')) !== false) $bad[] = 'filter_scalar_item';
}
$syncfn = ep_probe_extract($sync, 'public function syncViewAndIp(');
$p1 = strpos($syncfn, '$this->filterSyncViews(');
$p2 = strpos($syncfn, "daocall('views', 'viewsReplace'");
if ($p1 === false || $p2 === false || $p1 > $p2) $bad[] = 'order_sync';
$initfn = ep_probe_extract($ctl, 'public function sync_init(');
$c1 = strpos($initfn, 'ep_dns_view_name_valid($vname)');
$c2 = strpos($initfn, "daocall('views', 'viewsAddMany'");
if ($c1 === false || $c2 === false || $c1 > $c2) $bad[] = 'order_sync_init';
if (strpos($bind, 'ep_dns_view_name_valid') === false || strpos($bind, 'ep_dns_view_key_valid') === false) $bad[] = 'bind_dedupe';
if (strpos($viewsctl, 'ep_dns_view_name_valid') === false || strpos($viewsctl, 'ep_dns_view_key_valid') === false) $bad[] = 'viewsctl_dedupe';
if (strpos($bind, '{1,64}') !== false || strpos($bind, '{16,512}') !== false) $bad[] = 'bind_inline_regex';
if (strpos($viewsctl, '{1,64}') !== false || strpos($viewsctl, '{16,512}') !== false) $bad[] = 'viewsctl_inline_regex';
printf("dns_view %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _view_out="$(php "$_view_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/dnssync.api.php" \
    "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
    "$ROOT/data/kangle/nodewww/webftp/admin/control/views.ctl.php" 2>&1)"
  _view_rc=$?
  rm -rf -- "$_view_tmp"
  if [ "$_view_rc" -eq 0 ]; then
    ok "外部同步线路数据先整体校验再入库，且线路名/密钥只用唯一实现"
  else
    bad "外部同步线路数据未校验即入库（可清空线路或污染 named 配置）"
    printf '       dns_view_probe_rc=%s %s\n' "$_view_rc" "$_view_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 DNS 线路同步校验\n'
fi

# ── 备份 cron 日志不得落在世界可写目录（防 root 跟随符号链接） ──────
# install_cron 以 root 写入 ">> /tmp/xxx 2>&1"：/tmp 世界可写，攻击者可预置
# 同名符号链接指向 /root/.ssh/authorized_keys 等文件，cron 追加即完成提权。
_cronlog_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_cronlog_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_cronlog_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
$bad = array();
$body = ep_probe_extract($src, 'private function cronLogPath(');
if ($body === '') {
    $bad[] = 'helper_missing';
} else {
    $body = preg_replace('/^\s*private\s+function/', 'public function', $body, 1);
    eval('class CronLogProbe { ' . $body . ' }');
    $p = new CronLogProbe();
    $log = $p->cronLogPath();
    if (!is_string($log)) {
        $bad[] = 'not_string';
    } elseif ($log !== '') {
        if (strpos($log, '/tmp/') === 0 || strpos($log, '/var/tmp/') === 0) $bad[] = 'unsafe_prefix';
        if (strpos($log, rtrim(sys_get_temp_dir(), '/') . '/') === 0) $bad[] = 'unsafe_tmpdir';
        $dir = dirname($log);
        if (!is_dir($dir)) $bad[] = 'dir_missing';
        $perms = @fileperms($dir);
        if ($perms !== false && ($perms & 0002)) $bad[] = 'world_writable_dir';
        if (is_link($log)) $bad[] = 'symlink';
    }
}
$install = ep_probe_extract($src, 'public function install_cron(');
if ($install === '' || strpos($install, 'cronLogPath(') === false) $bad[] = 'not_wired';
if (strpos($install, '/tmp/') !== false) $bad[] = 'tmp_redirect';
printf("backup_cron_log %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _cronlog_out="$(php "$_cronlog_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" 2>&1)"
  _cronlog_rc=$?
  rm -rf -- "$_cronlog_tmp"
  if [ "$_cronlog_rc" -eq 0 ]; then
    ok "备份 cron 日志只落在非世界可写目录，否则不重定向"
  else
    bad "备份 cron 日志仍指向世界可写目录（可被符号链接提权）"
    printf '       backup_cron_probe_rc=%s %s\n' "$_cronlog_rc" "$_cronlog_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过备份 cron 日志路径校验\n'
fi

# ── 健康探测的互斥锁不得放在 /tmp，且获取失败必须失败关闭 ──────────
# 锁文件原为 /tmp/ep_healthprobe.lock：本地用户可预置同名文件并长期持有
# flock，让每分钟一次的探测永久跳过；fopen 失败时原实现还会继续执行，
# 等于并发探测。锁必须放在 root 拥有的目录，且任一步失败都不启动本轮。
_hplock_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_hplock_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_hplock_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$work = $argv[2];
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
$bad = array();
$method = ep_probe_extract($src, 'private function acquireRunLock(');
if ($method === '') {
    $bad[] = 'helper_missing';
} else {
    $method = preg_replace('/^\s*private\s+function/', 'public function', $method, 1);
    $lock = $work . '/healthprobe.lock';
    eval('class HpLockProbe { const LOCK_FILE = ' . var_export($lock, true) . '; ' . $method . ' }');
    $p = new HpLockProbe();
    $fp = $p->acquireRunLock();
    if (!is_resource($fp)) {
        $bad[] = 'acquire_failed';
    } else {
        if ((@fileperms($lock) & 0777) !== 0600) $bad[] = 'mode_not_0600';
        if ($p->acquireRunLock() !== false) $bad[] = 'not_exclusive';
    }
    // 目录不可创建时必须失败关闭，而不是无锁继续。
    eval('class HpLockBadProbe { const LOCK_FILE = "/dev/null/ep-probe/x.lock"; ' . $method . ' }');
    $bp = new HpLockBadProbe();
    if ($bp->acquireRunLock() !== false) $bad[] = 'fail_open';
}
if (strpos($src, "'/tmp/ep_healthprobe.lock'") !== false) $bad[] = 'lock_in_tmp';
if (strpos($src, "const LOCK_FILE = '/vhs/kangle/var/log/healthprobe.lock';") === false) $bad[] = 'lock_not_moved';
$run = ep_probe_extract($src, 'public function run(');
if (strpos($run, 'acquireRunLock(') === false) $bad[] = 'run_not_wired';
if (strpos($run, '$lock === false') === false) $bad[] = 'run_not_fail_closed';
if (strpos($run, 'fopen(self::LOCK_FILE') !== false) $bad[] = 'run_opens_unlocked';
printf("healthprobe_lock %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _hplock_out="$(php "$_hplock_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/healthprobe.api.php" \
    "$_hplock_tmp" 2>&1)"
  _hplock_rc=$?
  rm -rf -- "$_hplock_tmp"
  if [ "$_hplock_rc" -eq 0 ]; then
    ok "健康探测锁在 root 目录、权限 0600，且获取失败时失败关闭"
  else
    bad "健康探测锁仍在 /tmp 或获取失败后无锁继续运行"
    printf '       healthprobe_lock_probe_rc=%s %s\n' "$_hplock_rc" "$_hplock_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过健康探测锁校验\n'
fi

# ── zone 路径拼接前的域名白名单（domainAdd/domainDel/writeZoneFile） ──
# 域名会经 getHashDir() 拼进 zone 目录并参与 mkdir/unlink。DomainAPI 虽已
# 校验，但管理端重建等调用方直接进 BindAPI；底层不校验时 `../` 可在 zone
# 目录外建目录，domainDel 的 unlink 更会删掉任意文件。
_domainpath_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_domainpath_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_domainpath_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
$bad = array();
$method = ep_probe_extract($src, 'private function validDomain(');
if ($method === '') {
    $bad[] = 'helper_missing';
} else {
    $method = preg_replace('/^\s*private\s+function/', 'public function', $method, 1);
    eval('class DomainPathProbe { ' . $method . ' }');
    $p = new DomainPathProbe();
    foreach (array('example.com', 'sub.example.com', 'xn--fiqs8s.cn', '*.example.com',
        '_acme-challenge.example.com', 'a-b.example.com') as $d) {
        if ($p->validDomain($d) !== $d) $bad[] = 'valid_rejected';
    }
    foreach (array('../x', 'a/b', 'a\\b', "a\nb", 'a b', 'a;b', 'a"b', '', '..', str_repeat('a', 254)) as $d) {
        if ($p->validDomain($d) !== false) $bad[] = 'invalid_accepted';
    }
    if ($p->validDomain(' example.com ') !== 'example.com') $bad[] = 'no_trim';
}
$add = ep_probe_extract($src, 'public function domainAdd(');
$del = ep_probe_extract($src, 'public function domainDel(');
$wz = ep_probe_extract($src, 'public function writeZoneFile(');
foreach (array('add' => $add, 'del' => $del, 'write' => $wz) as $name => $body) {
    if (strpos($body, '$this->validDomain(') === false) $bad[] = $name . '_not_wired';
}
$p1 = strpos($add, '$this->validDomain(');
$p2 = strpos($add, 'mkdir(');
if ($p1 === false || $p2 === false || $p1 > $p2) $bad[] = 'add_order';
$q1 = strpos($del, '$this->validDomain(');
$q2 = strpos($del, 'removeZoneDir(');
if ($q1 === false || $q2 === false || $q1 > $q2) $bad[] = 'del_order';
printf("dns_domain_path %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _domainpath_out="$(php "$_domainpath_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" 2>&1)"
  _domainpath_rc=$?
  rm -rf -- "$_domainpath_tmp"
  if [ "$_domainpath_rc" -eq 0 ]; then
    ok "DNS 域名在拼接 zone 路径前统一校验，非法名无法建目录/删文件"
  else
    bad "DNS 域名路径拼接前未校验（可用 ../ 越界建目录或删文件）"
    printf '       dns_domain_path_probe_rc=%s %s\n' "$_domainpath_rc" "$_domainpath_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 DNS 域名路径校验\n'
fi

# ── 站点证书/私钥文件名必须单层，且校验先于拼 doc_root ──────────────
# $info['name'] 与 vhost.certificate 会拼进 doc_root 后 unlink/rename；
# 历史脏数据带 `../` 时，会以站点身份删改站点目录之外的文件。
_certname_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_certname_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_certname_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$runtime = file_get_contents($argv[1]);
$ssl = file_get_contents($argv[2]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
$bad = array();
$body = ep_probe_extract($runtime, 'function ep_cert_filename_valid(');
if ($body === '') {
    $bad[] = 'helper_missing';
} else {
    eval($body);
    foreach (array('ssl.crt', 'ssl.key', 'example.com.crt', 'a-b_c.123.key', 'x') as $n) {
        if (!ep_cert_filename_valid($n)) $bad[] = 'valid_rejected';
    }
    foreach (array('../x.crt', 'a/b.key', 'a\\b.key', "a\nb", 'a b', 'a;b', 'a"b', '', '.hidden', '..', str_repeat('a', 129)) as $n) {
        if (ep_cert_filename_valid($n)) $bad[] = 'invalid_accepted';
    }
}
foreach (array('ssl' => 'public function ssl(', 'domainSsl' => 'public function domainSsl(') as $name => $needle) {
    $fn = ep_probe_extract($ssl, $needle);
    $p1 = strpos($fn, 'ep_cert_filename_valid(');
    $p2 = strpos($fn, 'change_to_user(');
    if ($p1 === false || $p2 === false || $p1 > $p2) $bad[] = $name . '_order';
}
printf("cert_name %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _certname_out="$(php "$_certname_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" 2>&1)"
  _certname_rc=$?
  rm -rf -- "$_certname_tmp"
  if [ "$_certname_rc" -eq 0 ]; then
    ok "站点证书/私钥文件名单层校验，且先于 doc_root 路径拼接"
  else
    bad "站点证书/私钥文件名可带路径穿越（可越界删改文件）"
    printf '       cert_name_probe_rc=%s %s\n' "$_certname_rc" "$_certname_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过证书文件名校验\n'
fi

# ── 域名占用不能因对方暂停而被普通站点用户强制解除 ──────────────
_domown_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_domown_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_domown_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
$GLOBALS['ep_admin'] = false;
$GLOBALS['ep_status'] = 1;
$GLOBALS['ep_delete_ok'] = true;
$GLOBALS['ep_deleted'] = array();
function getRole($role)
{
    return $role === 'admin' ? $GLOBALS['ep_admin'] : false;
}
function daocall($name, $method, $args)
{
    if ($name === 'vhost' && $method === 'getVhost') {
        return $GLOBALS['ep_status'] === null ? false : array('status' => $GLOBALS['ep_status']);
    }
    return false;
}
function apicall($name, $method, $args)
{
    if ($name === 'vhost' && $method === 'delInfo') {
        $GLOBALS['ep_deleted'][] = $args;
        return $GLOBALS['ep_delete_ok'];
    }
    return false;
}
$bad = array();
$body = ep_probe_extract($src, 'private function releaseForeignDomain(');
$add = ep_probe_extract($src, 'public function add(');
if ($body === '') {
    $bad[] = 'helper_missing';
}
else {
    eval('class EPDomainOwnerProbe { ' . preg_replace('/private function/', 'public function', $body, 1) . ' }');
    $probe = new EPDomainOwnerProbe();
    $cases = array(
        // 普通站点用户：对方无论暂停还是正常，都绝不能删除他人绑定。
        array(false, 1, 'other', 'victim.com', 'attacker', false, 0),
        array(false, 0, 'other', 'victim.com', 'attacker', false, 0),
        array(false, null, 'other', 'victim.com', 'attacker', false, 0),
        // 管理员也只可释放已暂停账号的占用，正常账号仍拒绝。
        array(true, 1, 'other', 'victim.com', 'attacker', true, 1),
        array(true, 0, 'other', 'victim.com', 'attacker', false, 0),
        array(true, null, 'other', 'victim.com', 'attacker', false, 0),
        // 同站点更新不经过删除。
        array(false, 1, 'demo', 'demo.com', 'demo', true, 0),
    );
    foreach ($cases as $c) {
        $GLOBALS['ep_admin'] = $c[0];
        $GLOBALS['ep_status'] = $c[1];
        $GLOBALS['ep_deleted'] = array();
        $got = $probe->releaseForeignDomain($c[2], $c[3], $c[4]);
        if ($got !== $c[5] || count($GLOBALS['ep_deleted']) !== $c[6]) {
            $bad[] = 'case:' . ($c[0] ? 'admin' : 'user') . ':' . strval($c[1]);
        }
        if ($c[6] === 1 && ($GLOBALS['ep_deleted'][0][0] !== 'other'
            || $GLOBALS['ep_deleted'][0][1] !== $c[3])) {
            $bad[] = 'wrong_delete_target';
        }
    }
    // 删除接口失败必须向调用方返回失败，不能继续绑定造成半完成状态。
    $GLOBALS['ep_admin'] = true;
    $GLOBALS['ep_status'] = 1;
    $GLOBALS['ep_delete_ok'] = false;
    if ($probe->releaseForeignDomain('other', '*.victim.com', 'attacker') !== false) {
        $bad[] = 'delete_failure_ignored';
    }
}
if ($add === '' || substr_count($add, 'releaseForeignDomain(') < 2) {
    $bad[] = 'not_wired';
}
if (strpos($add, "apicall('vhost', 'delInfo', array(\$ret['vhost']") !== false) {
    $bad[] = 'direct_foreign_delete';
}
printf("domain_owner %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _domown_out="$(php "$_domown_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/domain.ctl.php" 2>&1)"
  _domown_rc=$?
  rm -rf -- "$_domown_tmp"
  if [ "$_domown_rc" -eq 0 ]; then
    ok "普通站点用户不能解绑他人域名，管理员释放也限暂停账号"
  else
    bad "普通站点用户可解绑暂停账号的域名并接管"
    printf '       domain_owner_probe_rc=%s %s\n' "$_domown_rc" "$_domown_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过域名跨租户占用校验\n'
fi

# ── 泛域名绑定必须锚定在自己已绑定的主域名 ──────────────
# 开启节点设置「允许泛绑定域名」后，普通租户可直接提交 *.victim.com：add() 的
# findDomain() 只能查到同名记录，查不出 victim.com 归谁；绑定成功后引擎把
# *.victim.com 指向攻击者站点，受害者所有未显式绑定的子域（www/api/mail…）流量
# 被劫持——可窃取 Domain=.victim.com 的子域 Cookie、架设钓鱼站、并为子域申请
# ACME HTTP-01 证书。探针执行真实 add()，以是否发生配置写入判定，同时保留
# 「先绑主域再开泛解析」「管理员跨域泛绑定」「深层子域正常绑定」三个对照组。
_deepwild_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_deepwild_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_deepwild_tmp/probe.php" <<'PHPEOF'
<?php
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpProbeExit extends Exception {}
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
function ep_session_release_lock() { return true; }
function ep_request_str($key, $default = '')
{
    return isset($_REQUEST[$key]) && is_scalar($_REQUEST[$key]) ? trim(strval($_REQUEST[$key])) : $default;
}
function getRole($role) { return $role === 'admin' ? $GLOBALS['admin'] : 'tenant-a'; }
function ep_vhost_user($vhost)
{
    return array('cdn' => 0, 'domain' => 10, 'subdir_flag' => 0, 'subdir' => 'wwwroot', 'status' => 1);
}
function daocall($name, $method, $args)
{
    if ($name === 'setting' && $method === 'get') {
        return $args[0] === 'domain_bind' ? ($GLOBALS['domain_bind'] ? 1 : null) : false;
    }
    if ($name === 'vhostinfo' && $method === 'findDomain') {
        $d = strval($args[0]);
        return isset($GLOBALS['domains'][$d]) ? array('vhost' => $GLOBALS['domains'][$d]) : false;
    }
    if ($name === 'vhostinfo' && $method === 'getDomainCount') return 0;
    if ($name === 'vhost' && $method === 'getVhost') return array('status' => 1);
    return false;
}
function apicall($name, $method, $args)
{
    if ($name === 'vhost' && ($method === 'addInfo' || $method === 'updateInfo')) {
        $GLOBALS['writes'][] = array($method, $args);
        return true;
    }
    if ($name === 'vhost' && $method === 'delInfo') {
        $GLOBALS['deletes'][] = $args;
        return false;
    }
    return true;
}
function path_is_safe_subpath($p) { return true; }
function load_conf($name) {}
function notice_cdn_changed() {}
$check_domain = ep_probe_extract(file_get_contents($argv[2]), 'function checkDomain(');
if ($check_domain === '') {
    fwrite(STDERR, "deep_wildcard probe_error:checkdomain_missing\n");
    exit(2);
}
eval($check_domain);
$src = file_get_contents($argv[1]);
$add = ep_probe_extract($src, 'public function add(');
$rel = ep_probe_extract($src, 'private function releaseForeignDomain(');
$main = ep_probe_extract($src, 'private function get_main_domain(');
if ($add === '' || $rel === '' || $main === '') {
    fwrite(STDERR, "deep_wildcard probe_error:method_missing\n");
    exit(2);
}
$add = str_replace('exit(', 'ep_probe_exit(', $add);
eval('class EPDomainWildProbe { public function require_post() {} '
    . str_replace('private function', 'public function', $rel) . ' '
    . str_replace('private function', 'public function', $main) . ' ' . $add . ' }');
function run_bind_case($domain, $admin, $bind_on, $domains)
{
    $GLOBALS['admin'] = $admin;
    $GLOBALS['domain_bind'] = $bind_on;
    $GLOBALS['domains'] = $domains;
    $GLOBALS['writes'] = array();
    $GLOBALS['deletes'] = array();
    $_REQUEST = array('domain' => $domain, 'subdir' => '', 'proto' => 'http', 'replace' => 0);
    $message = '';
    try {
        $probe = new EPDomainWildProbe();
        $probe->add();
    } catch (EpProbeExit $e) {
        $message = $e->getMessage();
    }
    return array($message, $GLOBALS['writes'], $GLOBALS['deletes']);
}
$bad = array();
// 抢占攻击：他人已绑 victim.com，租户-a 绑定 *.victim.com 必须被拒且零写入。
$attack = run_bind_case('*.victim.com', false, true, array('victim.com' => 'tenant-b'));
if (count($attack[1]) !== 0) $bad[] = 'wildcard_apex_hijack';
// 深层子域：他人持有 *.victim.com 时，绑定 a.b.victim.com 同样不得落入其泛解析。
$deep = run_bind_case('a.b.victim.com', false, true, array('*.victim.com' => 'tenant-b'));
if (count($deep[1]) !== 0) $bad[] = 'deep_subdomain_hijack';
// 合法：已绑主域后开启自己的泛解析。
$own = run_bind_case('*.demo.com', false, true, array('demo.com' => 'tenant-a'));
if ($own[0] !== '成功' || count($own[1]) !== 1) $bad[] = 'own_wildcard_rejected';
// 合法：普通多级子域绑定（无他人泛解析占用）。
$plain = run_bind_case('a.b.demo.com', false, true, array('demo.com' => 'tenant-a'));
if ($plain[0] !== '成功' || count($plain[1]) !== 1) $bad[] = 'plain_subdomain_rejected';
// 合法：管理员可为任意父域开启泛解析。
$admin = run_bind_case('*.victim.com', true, true, array('victim.com' => 'tenant-b'));
if ($admin[0] !== '成功' || count($admin[1]) !== 1) $bad[] = 'admin_wildcard_rejected';
// 既有行为：未开启泛绑定设置时普通租户仍不能绑定泛域名。
$off = run_bind_case('*.demo.com', false, false, array('demo.com' => 'tenant-a'));
if (count($off[1]) !== 0) $bad[] = 'wildcard_bind_off_bypass';
printf("deep_wildcard %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _deepwild_out="$(php "$_deepwild_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/domain.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" 2>&1)"
  _deepwild_rc=$?
  rm -rf -- "$_deepwild_tmp"
  if [ "$_deepwild_rc" -eq 0 ]; then
    ok "泛域名只能开在自己已绑定的主域名下，管理员与正常子域绑定不变"
  else
    bad "普通租户可抢占他人父域名泛解析并劫持子域流量"
    printf '       deep_wildcard_probe_rc=%s %s\n' "$_deepwild_rc" "$_deepwild_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过泛域名抢占校验\n'
fi

# ── 站点端 SSO 签名不能成为管理员登录的签名预言机 ──────────────
# vhost/control/session.ctl.php::sso() 会为调用方提交的 r 签发交接签名；旧实现
# 是 md5(name.r.skey)，而 admin/vhost 登录校验用 md5(r.name.sess_key.skey)。
# 普通租户先取到 admin 的 sess_key，再把它当作 r 让 vhost 端签名，即可得到
# 与 admin 登录完全相同的 md5 串并 registerRole('admin')。探针执行真实 sso()
# 与 sso.login()：修复前攻击成功（RED），修复后签名改为带用途/长度前缀的
# HMAC-SHA256，攻击被拒且外部系统按旧协议签发的管理员 SSO 仍可用（GREEN）。
_ssooracle_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_ssooracle_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_ssooracle_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpProbeExit extends Exception {}
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
function getRole($role) { return 'tenant-a'; }
function ep_request_str($key, $default = '', $x = null, $trim = true)
{
    if (!isset($_REQUEST[$key]) || !is_scalar($_REQUEST[$key])) return $default;
    $v = strval($_REQUEST[$key]);
    return $trim ? trim($v) : $v;
}
function daocall($name, $method, $args)
{
    if ($name === 'setting' && $method === 'get' && $args[0] === 'skey') return 'MasterSecret';
    return false;
}
function ep_sso_safe_redirect($url) { return 'index.php'; }
function ep_probe_header($h) { $GLOBALS['headers'][] = $h; }
function registerRole($r, $u) { $GLOBALS['roles'][] = array($r, $u); }
function audit() {}
$sign_fn = ep_probe_extract(file_get_contents($argv[3]), 'function ep_sso_sign(');
if ($sign_fn !== '') eval($sign_fn);
$v_sso = ep_probe_extract(file_get_contents($argv[1]), 'public function sso(');
$a_login = ep_probe_extract(file_get_contents($argv[2]), 'public function login(');
if ($v_sso === '' || $a_login === '') {
    fwrite(STDERR, "sso_oracle probe_error:method_missing\n");
    exit(2);
}
$v_sso = str_replace(array('exit(', 'header('), array('ep_probe_exit(', 'ep_probe_header('), $v_sso);
$a_login = str_replace(array('exit(', 'header('), array('ep_probe_exit(', 'ep_probe_header('), $a_login);
eval('class EPSsoVhostProbe { ' . $v_sso . ' }');
eval('class EPSsoAdminProbe { ' . $a_login . ' }');

$key = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ123456';
$bad = array();

/* 对照组：外部系统仍按旧协议 md5(r.name.sess_key.skey) 签发的管理员 SSO 必须可用。 */
$GLOBALS['roles'] = array();
$_SESSION = array('sess_key_admin' => $key);
$_REQUEST = array('name' => 'admin', 'r' => 'x', 's' => md5('x' . 'admin' . $key . 'MasterSecret'));
$msg = '';
try { (new EPSsoAdminProbe())->login(); } catch (EpProbeExit $e) { $msg = $e->getMessage(); }
$legit = false;
foreach ($GLOBALS['roles'] as $r) if ($r[0] === 'admin') $legit = true;
if (!$legit) $bad[] = 'legit_admin_rejected:' . $msg;

/* 攻击：站点用户把 admin sess_key 当作 r 让 vhost 端签发，再拿去登录 admin。 */
$_SESSION = array('sess_key_admin' => $key);
$GLOBALS['headers'] = array();
$_REQUEST = array('url' => 'index.php', 'r' => $key);
try { (new EPSsoVhostProbe())->sso(); } catch (EpProbeExit $e) {}
$loc = '';
foreach ($GLOBALS['headers'] as $h) if (stripos($h, 'Location:') === 0) $loc = $h;
parse_str((string) parse_url(substr($loc, 10), PHP_URL_QUERY), $q);
$sig = isset($q['s']) ? $q['s'] : '';
$GLOBALS['roles'] = array();
$_REQUEST = array('name' => '', 'r' => 'tenant-a', 's' => $sig);
$msg2 = '';
try { (new EPSsoAdminProbe())->login(); } catch (EpProbeExit $e) { $msg2 = $e->getMessage(); }
$attack = false;
foreach ($GLOBALS['roles'] as $r) if ($r[0] === 'admin') $attack = true;
if ($attack) $bad[] = 'sso_admin_oracle_login';

/* 新签名必须是 64 位 HMAC-SHA256，且与 ep_sso_sign('vhost-out',...) 一致。 */
if (!preg_match('/^[0-9a-f]{64}$/', $sig)) $bad[] = 'vhost_out_not_hmac';
if (function_exists('ep_sso_sign')
    && !hash_equals(ep_sso_sign('vhost-out', 'tenant-a', $key, '', 'MasterSecret'), $sig)) {
    $bad[] = 'vhost_out_scope_mismatch';
}

printf("sso_oracle %s siglen=%d\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok', strlen($sig));
exit($bad ? 1 : 0);
PHPEOF
  _ssooracle_out="$(php "$_ssooracle_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/admin/control/sso.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" 2>&1)"
  _ssooracle_rc=$?
  rm -rf -- "$_ssooracle_tmp"
  if [ "$_ssooracle_rc" -eq 0 ]; then
    ok "站点端 SSO 签名不能伪造管理员登录，合法管理员 SSO 保持可用"
  else
    bad "普通站点用户可借站点端 SSO 签名预言机提权为管理员"
    printf '       sso_oracle_probe_rc=%s %s\n' "$_ssooracle_rc" "$_ssooracle_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 SSO 签名预言机校验\n'
fi

# ── CDN 站点回源不得由普通租户指向节点内网 ──────────────
# 界面契约是“源站 IP[:端口]”。旧实现既接受私网 IP，又把带 http(s):// 或
# server:// 的伪造输入当成已格式化回源串直接写入 vhost_info；reload_vh 后，
# kangle 会以节点网络身份访问该地址。探针执行真实 add()，以是否发生配置写入
# 判定漏洞，同时保留公网 IP 与管理员私有回源两个必须成功的对照组。
_cdnorigin_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_cdnorigin_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_cdnorigin_tmp/probe.php" <<'PHPEOF'
<?php
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpProbeExit extends Exception {}
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
function ep_session_release_lock() { return true; }
function getRole($role)
{
    return $role === 'admin' ? $GLOBALS['admin'] : 'tenant-a';
}
function ep_request_str($key, $default = '')
{
    return isset($_REQUEST[$key]) && is_scalar($_REQUEST[$key]) ? trim(strval($_REQUEST[$key])) : $default;
}
function ep_vhost_user($vhost)
{
    return array('cdn' => 1, 'domain' => 10, 'subdir_flag' => 1, 'max_subdir' => 10, 'subdir' => 'wwwroot');
}
function daocall($name, $method, $args)
{
    if ($name === 'setting' && $method === 'get') return false;
    if ($name === 'vhostinfo' && $method === 'findDomain') return false;
    if ($name === 'vhostinfo' && $method === 'getDomainCount') return 0;
    return false;
}
function apicall($name, $method, $args)
{
    if ($name === 'vhost' && ($method === 'addInfo' || $method === 'updateInfo')) {
        $GLOBALS['writes'][] = array($method, $args);
    }
    return true;
}
function checkDomain($domain) { return true; }
function checkIp($ip) { return filter_var($ip, FILTER_VALIDATE_IP) !== false; }
function load_conf($name) {}
function notice_cdn_changed() {}
require $argv[2];
$add = ep_probe_extract(file_get_contents($argv[1]), 'public function add(');
if ($add === '') {
    fwrite(STDERR, "cdn_origin probe_error:method_missing\n");
    exit(2);
}
$add = str_replace('exit(', 'ep_probe_exit(', $add);
eval('class EpCdnOriginProbe { public function require_post() {} ' . $add . ' }');
function run_origin_case($subdir, $admin)
{
    $GLOBALS['admin'] = $admin;
    $GLOBALS['writes'] = array();
    $_REQUEST = array('domain' => 'tenant.example.com', 'subdir' => $subdir, 'proto' => 'http', 'replace' => 0);
    $message = '';
    try {
        $probe = new EpCdnOriginProbe();
        $probe->add();
    } catch (EpProbeExit $e) {
        $message = $e->getMessage();
    }
    return array($message, $GLOBALS['writes']);
}
$bad = array();
$deny = array(
    'loopback_ip' => '127.0.0.1',
    'metadata_ip' => '169.254.169.254',
    'raw_server' => 'server://nodes=127.0.0.1:8080:0:1',
    'raw_http' => 'http://127.0.0.1:8080/admin',
);
foreach ($deny as $label => $subdir) {
    $result = run_origin_case($subdir, false);
    if (count($result[1]) !== 0) $bad[] = $label . '_written';
}
$public = run_origin_case('8.8.8.8', false);
if ($public[0] !== '成功' || count($public[1]) !== 1
    || $public[1][0][1][3] !== 'server://nodes=8.8.8.8:80:0:1') {
    $bad[] = 'public_ip_rejected';
}
$admin = run_origin_case('127.0.0.1', true);
if ($admin[0] !== '成功' || count($admin[1]) !== 1) $bad[] = 'admin_private_rejected';
printf("cdn_origin %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _cdnorigin_out="$(php "$_cdnorigin_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/domain.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" 2>&1)"
  _cdnorigin_rc=$?
  rm -rf -- "$_cdnorigin_tmp"
  if [ "$_cdnorigin_rc" -eq 0 ]; then
    ok "普通 CDN 租户仅可配置公网回源，管理员保留私有回源能力"
  else
    bad "普通 CDN 租户可写入节点内网回源（SSRF）"
    printf '       cdn_origin_probe_rc=%s %s\n' "$_cdnorigin_rc" "$_cdnorigin_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 CDN 内网回源校验\n'
fi

# ── Access 文本模型不得闭合 CDATA 注入 root 解析的站点配置 ──────────────
# 真实 kangle 3.5.21 会把 acl_url 的 url 原样放进 CDATA。普通租户提交 ]]> 后，
# 可在 access.xml 新增 proxy + mark_multi_server 链，让节点回读仅回环可见的服务。
# 探针执行真实 BanipControl::addBanurl()、Access::addChain() 与 WhmCall 表单构造，
# 只替换最后的网络端点；旧代码若仍转发危险模型即安全断言失败。
_access_cdata_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_access_cdata_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_access_cdata_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpProbeExit extends Exception {}
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
function ep_request_str($key, $default = '')
{
    return isset($_REQUEST[$key]) && is_scalar($_REQUEST[$key]) ? trim(strval($_REQUEST[$key])) : $default;
}
function getRole($role) { return 'tenant-a'; }
class EpWhm200 { public function getCode() { return 200; } }
class EpRecordingWhm
{
    public $calls = array();
    public function call($call)
    {
        $this->calls[] = $call->buildPostData();
        return new EpWhm200();
    }
}
function apicall($name, $method, $args)
{
    if ($name === 'nodes' && $method === 'makeWhm') return $GLOBALS['whm'];
    return true;
}
require $argv[2];
require $argv[3];
$addBanurl = ep_probe_extract(file_get_contents($argv[1]), 'public function addBanurl(');
if ($addBanurl === '') {
    fwrite(STDERR, "access_cdata probe_error:method_missing\n");
    exit(2);
}
$addBanurl = str_replace('exit(', 'ep_probe_exit(', $addBanurl);
define('DENY_BANURL_TABLE', '!deny_url');
eval('class EpBanipProbe { private $access; public function __construct($access) { $this->access = $access; } public function require_post() {} ' . $addBanurl . ' }');
function run_banurl($url)
{
    $GLOBALS['whm'] = new EpRecordingWhm();
    $_REQUEST = array('url' => $url, 'meth' => 'GET');
    $message = '';
    try {
        $probe = new EpBanipProbe(new Access('tenant-a'));
        $probe->addBanurl();
    } catch (EpProbeExit $e) {
        $message = $e->getMessage();
    }
    return array($message, $GLOBALS['whm']->calls);
}
$bad = array();
$payload = "/pwn]]></acl_url></chain><chain action='proxy'><mark_multi_server proto='http' nodes='127.0.0.1:39090:0:1'></mark_multi_server></chain><chain action='deny'><acl_url><![CDATA[/safe";
$attack = run_banurl($payload);
if ($attack[0] !== '增加失败' || count($attack[1]) !== 0) $bad[] = 'cdata_chain_forwarded';
$normal_url = '/blocked?x=1&y=2';
$normal = run_banurl($normal_url);
if ($normal[0] !== '成功' || count($normal[1]) !== 1
    || strpos($normal[1][0], 'url=' . urlencode($normal_url)) === false) {
    $bad[] = 'normal_url_rejected';
}
$GLOBALS['whm'] = new EpRecordingWhm();
$access = new Access('tenant-a');
$html = "<html id='anticc_redirect'><body><script>location.href=cbk_var;</script></body></html>";
$anti_cc = $access->addChain('!anticc', array('action' => 'continue', 'name' => '!anticc'), array(
    'mark_anti_cc' => array('request' => 10, 'second' => 60, 'msg' => $html),
));
if ($anti_cc !== true || count($GLOBALS['whm']->calls) !== 1
    || strpos($GLOBALS['whm']->calls[0], 'msg=' . urlencode($html)) === false) {
    $bad[] = 'anti_cc_html_rejected';
}
printf("access_cdata %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _access_cdata_out="$(php "$_access_cdata_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/banip.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/access.lib.php" 2>&1)"
  _access_cdata_rc=$?
  rm -rf -- "$_access_cdata_tmp"
  if [ "$_access_cdata_rc" -eq 0 ]; then
    ok "Access 拒绝 CDATA 配置注入且保留普通 URL 与防 CC HTML"
  else
    bad "租户可通过 Access CDATA 闭合注入节点代理链"
    printf '       access_cdata_probe_rc=%s %s\n' "$_access_cdata_rc" "$_access_cdata_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 Access CDATA 注入校验\n'
fi

# ── 防盗链跳转地址不得经 XML 属性注入代理链 ──────────────────────────
# 真实 kangle 把 mark_redirect dst 写成不转义的单引号属性；acl_header val 则是
# CDATA，由 Access 已有的 ]]> 防护覆盖。探针执行真实 addPath()、Access 与 WhmCall，
# 只替换最终网络端点：危险 dst 必须零 WHM 调用，合法正则/跳转与中文路径保留。
_protection_xml_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_protection_xml_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_protection_xml_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpProbeExit extends Exception {}
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
function ep_request_str($key, $default = '')
{
    return isset($_REQUEST[$key]) && is_scalar($_REQUEST[$key]) ? trim(strval($_REQUEST[$key])) : $default;
}
function filterParam($value, $type = 'param') { return trim(strval($value)); }
function getRole($role) { return 'tenant-a'; }
class EpWhm200 { public function getCode() { return 200; } }
class EpRecordingWhm
{
    public $calls = array();
    public function call($call)
    {
        $this->calls[] = $call->getCallName() . ' ' . $call->buildPostData();
        return new EpWhm200();
    }
}
function apicall($name, $method, $args)
{
    if ($name === 'nodes' && $method === 'makeWhm') return $GLOBALS['whm'];
    return true;
}
require $argv[2];
require $argv[3];
$addPath = ep_probe_extract(file_get_contents($argv[1]), 'public function addPath(');
if ($addPath === '') {
    fwrite(STDERR, "protection_xml probe_error:method_missing\n");
    exit(2);
}
$addPath = str_replace('exit(', 'ep_probe_exit(', $addPath);
define('DENY_PATH_TABLE', '!deny_referer');
eval('class EpProtectionProbe { private $access; public function __construct($access) { $this->access = $access; } public function require_post() {} private function show_msg($msg) { ep_probe_exit($msg); } ' . $addPath . ' }');
function run_protection($path, $referer, $redirect)
{
    $GLOBALS['whm'] = new EpRecordingWhm();
    $_REQUEST = array('path' => $path, 'referer' => $referer, 'redirect' => $redirect);
    $message = '';
    try {
        $probe = new EpProtectionProbe(new Access('tenant-a'));
        $probe->addPath();
    } catch (EpProbeExit $e) {
        $message = $e->getMessage();
    }
    return array($message, $GLOBALS['whm']->calls);
}
$bad = array();
// acl_header val 在真实 Kangle 中是 CDATA，已有 Access 终止符防护必须继续生效。
$cdata_payload = "/pwn]]></acl_header></chain><chain action='proxy'><mark_multi_server nodes='127.0.0.1:39090:0:1'></mark_multi_server></chain><chain action='deny'><acl_header><![CDATA[/safe";
$attack = run_protection('/download/', $cdata_payload, '');
if ($attack[0] !== '增加规则失败' || count($attack[1]) !== 0) $bad[] = 'referer_cdata_guard_bypassed';
$redirect_payload = "https://safe.example/'></mark_redirect></chain><chain action='proxy'><mark_multi_server proto='http' nodes='127.0.0.1:39090:0:1'></mark_multi_server></chain><chain action='deny'><mark_redirect dst='";
$attack = run_protection('/download/', '', $redirect_payload);
if ($attack[0] !== '规则包含非法字符' || count($attack[1]) !== 0) $bad[] = 'redirect_attribute_injection_forwarded';
// 单引号属于合法的 CDATA 正则内容，不能因 dst 的属性注入而误伤 referer。
$normal_referer = "^https?://(www\\\\.)?example\\\\.com/(alice|bob)'s/.*$";
$normal_redirect = 'https://example.com/landing';
$normal = run_protection('/下载 文件/', $normal_referer, $normal_redirect);
if ($normal[0] !== '成功' || count($normal[1]) !== 1 || strpos($normal[1][0], 'add_chain ') !== 0) {
    $bad[] = 'normal_rule_rejected';
} else {
    parse_str(substr($normal[1][0], 10), $params);
    if (!isset($params['vh'], $params['val'], $params['dst'])
        || $params['vh'] !== 'tenant-a' || $params['val'] !== $normal_referer
        || $params['dst'] !== $normal_redirect) {
        $bad[] = 'normal_rule_changed';
    }
}
$default = run_protection('/public/', '', '');
if ($default[0] !== '成功' || count($default[1]) !== 1) $bad[] = 'default_rule_rejected';
printf("protection_xml %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _protection_xml_out="$(php "$_protection_xml_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/protection.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/access.lib.php" 2>&1)"
  _protection_xml_rc=$?
  rm -rf -- "$_protection_xml_tmp"
  if [ "$_protection_xml_rc" -eq 0 ]; then
    ok "防盗链拒绝 redirect XML 属性/代理链注入并保留合法正则、跳转与中文路径"
  else
    bad "防盗链 redirect 可注入 Kangle XML 属性与代理链，或合法规则被误伤"
    printf '       protection_xml_probe_rc=%s %s\n' "$_protection_xml_rc" "$_protection_xml_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过防盗链 XML 属性注入校验\n'
fi

# ── 参数过滤编码不得闭合 XML 属性、注入 Kangle 代理链 ─────────────────
# 真实 kangle 3.5.21.16 实测：mark_param value 会转义，但 charset 以原值写入
# 单引号属性。普通租户可用 charset 闭合当前 chain 并新增 proxy/multi_server。
# 探针执行真实 antisqlAdd()、Access 与 WhmCall，仅替换最后的网络端点。
_antisql_xml_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_antisql_xml_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_antisql_xml_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    for ($i = $open, $len = strlen($src); $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpProbeExit extends Exception {}
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
function ep_request_str($key, $default = '')
{
    return isset($_REQUEST[$key]) && is_scalar($_REQUEST[$key]) ? trim(strval($_REQUEST[$key])) : $default;
}
function getRole($role) { return 'tenant-a'; }
class EpRecordingWhm
{
    public $calls = array();
    public function call($call)
    {
        $this->calls[] = $call->getCallName() . ' ' . $call->buildPostData();
        $result = new WhmResult();
        $result->status = 200;
        return $result;
    }
}
function apicall($name, $method, $args = array())
{
    if ($name === 'nodes' && $method === 'makeWhm') return $GLOBALS['whm'];
    if ($name === 'access' && $method === 'checkAccess') return true;
    if ($name === 'vhost' && $method === 'updateVhostSyncseq') return true;
    throw new Exception('unexpected apicall');
}
require $argv[2];
require $argv[3];
$method = ep_probe_extract(file_get_contents($argv[1]), 'public function antisqlAdd(');
if ($method === '') {
    fwrite(STDERR, "antisql_xml probe_error:method_missing\n");
    exit(2);
}
$method = str_replace('exit(', 'ep_probe_exit(', $method);
define('SQL_TABLE_NAME', '!anti_sql');
eval('class EpAntisqlProbe { private $access; public function __construct($access) { $this->access = $access; } public function require_post() {} ' . $method . ' }');
function run_antisql($charset, $value)
{
    $GLOBALS['whm'] = new EpRecordingWhm();
    $_REQUEST = array('charset' => $charset, 'param_value' => $value);
    $message = '';
    try {
        $probe = new EpAntisqlProbe(new Access('tenant-a'));
        $probe->antisqlAdd();
    } catch (EpProbeExit $e) {
        $message = $e->getMessage();
    }
    return array($message, $GLOBALS['whm']->calls);
}
$bad = array();
$payload = "utf-8'></mark_param></chain><chain action='proxy' name='ep-charset'><mark_multi_server nodes='127.0.0.1:39091:0:1'></mark_multi_server></chain><chain action='deny'><mark_param charset='";
$attack = run_antisql($payload, 'safe');
if ($attack[0] !== '编码不合法' || count($attack[1]) !== 0) $bad[] = 'charset_attribute_injection_forwarded';
$regex = "(select|union)[\\s(]+'[a-z]+";
foreach (array('utf-8', 'gbk', '', 'gb18030') as $charset) {
    $normal = run_antisql($charset, $regex);
    $expected_charset = $charset === '' ? 'utf-8' : $charset;
    if ($normal[0] !== '成功' || count($normal[1]) !== 1 || strpos($normal[1][0], 'add_chain ') !== 0) {
        $bad[] = 'normal_rule_rejected:' . $expected_charset;
        continue;
    }
    parse_str(substr($normal[1][0], 10), $params);
    if (!isset($params['vh'], $params['value'], $params['charset'])
        || $params['vh'] !== 'tenant-a' || $params['value'] !== $regex
        || $params['charset'] !== $expected_charset) {
        $bad[] = 'normal_rule_changed:' . $expected_charset;
    }
}
printf("antisql_xml %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _antisql_xml_out="$(php "$_antisql_xml_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/antisql.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/access.lib.php" 2>&1)"
  _antisql_xml_rc=$?
  rm -rf -- "$_antisql_xml_tmp"
  if [ "$_antisql_xml_rc" -eq 0 ]; then
    ok "参数过滤拒绝 charset XML 属性/代理链注入并保留正常编码与正则"
  else
    bad "参数过滤 charset 可注入 Kangle XML 属性与代理链，或正常规则被误伤"
    printf '       antisql_xml_probe_rc=%s %s\n' "$_antisql_xml_rc" "$_antisql_xml_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过参数过滤 XML 属性注入校验\n'
fi

# ── 文件权限动作与路径不得闭合 XML 属性、注入 Kangle 代理链 ─────────────
# 真实 kangle 3.5.21 实测：chain name / mark_auth require / acl_file v 以单引号
# 属性写盘，却不转义单引号与尖括号。fileaccess 的 file/auth_user/ip 原样进入这些
# 属性，可闭合当前 chain 并新增 proxy + mark_multi_server，借节点回源内网服务。
# access.xml.db 本身位于站点可写目录，故 add() 入口与 sync_access() 渲染都必须拦截。
_file_access_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_file_access_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_file_access_tmp/probe.php" <<'PHPEOF'
<?php
class API {}
class EpWhm200 { public function getCode() { return 200; } }
class EpRecordingWhm
{
    public $calls = array();
    public function call($call)
    {
        $this->calls[] = $call->getCallName() . ' ' . $call->buildPostData();
        return new EpWhm200();
    }
}
function load_lib($name) {}
function setLastError($e) {}
function path_segments($path)
{
    $parts = preg_split('~/+~', str_replace('\\', '/', strval($path)), -1, PREG_SPLIT_NO_EMPTY);
    return array_values(array_diff($parts, array('', '.', '..')));
}
function apicall($name, $method, $args = array())
{
    if ($name === 'nodes' && $method === 'makeWhm') return $GLOBALS['whm'];
    if ($name === 'httpauth' && $method === 'getFileName') return $GLOBALS['safe_dir'] . 'httpauth.txt';
    if ($name === 'whitelist' && $method === 'validateIp') {
        $api = new WhitelistAPI();
        return $api->validateIp($args[0]);
    }
    return true;
}
require $argv[2];
require $argv[3];
require $argv[4];
require $argv[1];
$work = $argv[5];
mkdir($work . '/site', 0700, true);
$GLOBALS['safe_dir'] = $work . '/';
$GLOBALS['user'] = array('doc_root' => $work . '/site', 'name' => 'tenant-a');
$GLOBALS['whm'] = new EpRecordingWhm();
$fa = new FileAccess();
$GLOBALS['whm']->calls = array();
$bad = array();
$proxy = "auth:~eve0'></chain><chain action='proxy' name='ep-injected'><mark_multi_server proto='http' nodes='127.0.0.1:39090:0:1'></mark_multi_server></chain><chain name='tail";
$result = $fa->add('/auth-private', 0, $proxy);
if ($result !== false || count($GLOBALS['whm']->calls) !== 0) $bad[] = 'auth_attribute_injection_forwarded';
$pdo = new PDO('sqlite:' . $work . '/site/access.xml.db');
$count = $pdo->query("SELECT COUNT(*) FROM file_access WHERE file='/auth-private'")->fetchColumn();
if (intval($count) !== 0) $bad[] = 'malicious_action_persisted';
$path_payload = "/safe'></chain><chain action='proxy'><mark_multi_server nodes='127.0.0.1:39090:0:1'></mark_multi_server></chain><chain name='";
$GLOBALS['whm']->calls = array();
if ($fa->add($path_payload, 0, 'deny') !== false || count($GLOBALS['whm']->calls) !== 0) {
    $bad[] = 'path_attribute_injection_forwarded';
}
$count = $pdo->query("SELECT COUNT(*) FROM file_access WHERE file LIKE '/safe%'")->fetchColumn();
if (intval($count) !== 0) $bad[] = 'malicious_path_persisted';
$ip_payload = "ip:203.0.113.1,'></chain><chain action='proxy'><mark_multi_server nodes='127.0.0.1:39090:0:1'></mark_multi_server></chain><chain name='";
$GLOBALS['whm']->calls = array();
if ($fa->add('/ip-private', 0, $ip_payload) !== false || count($GLOBALS['whm']->calls) !== 0) {
    $bad[] = 'ip_attribute_injection_forwarded';
}
// 模拟修复前残留或租户直接篡改 SQLite 的动作：渲染层仍须失败关闭。
$pdo->prepare('INSERT INTO file_access (file,is_dir,action) VALUES (?,?,?)')->execute(array('/legacy', 0, $proxy));
$GLOBALS['whm']->calls = array();
if ($fa->sync_access(0, $proxy) !== false || count($GLOBALS['whm']->calls) !== 0) {
    $bad[] = 'legacy_action_rendered';
}
$legacy_path = "/legacy'></chain><chain action='proxy'><mark_multi_server nodes='127.0.0.1:39090:0:1'></mark_multi_server></chain><chain name='";
$pdo->prepare('INSERT INTO file_access (file,is_dir,action) VALUES (?,?,?)')->execute(array($legacy_path, 0, 'deny'));
$GLOBALS['whm']->calls = array();
if ($fa->sync_access(0, 'deny') !== false || count($GLOBALS['whm']->calls) !== 0) {
    $bad[] = 'legacy_path_rendered';
}
$valid = array(
    'auth:^(alice|bob)\\d+$' => '/auth-ok',
    'ip:203.0.113.10,2001:db8::/32' => '/ip-ok',
    'deny' => '/deny-ok',
    'static' => '/目录/a b.txt',
);
foreach ($valid as $action => $file) {
    $GLOBALS['whm']->calls = array();
    $ok = $fa->add($file, 0, $action);
    $calls = $GLOBALS['whm']->calls;
    if ($ok !== true || count($calls) !== 1 || strpos($calls[0], 'edit_chain ') !== 0) {
        $bad[] = 'valid_action_rejected:' . $action;
    }
}
printf("file_access_xml %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _file_access_out="$(php "$_file_access_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/access.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/whitelist.api.php" \
    "$_file_access_tmp" 2>&1)"
  _file_access_rc=$?
  rm -rf -- "$_file_access_tmp"
  if [ "$_file_access_rc" -eq 0 ]; then
    ok "文件权限动作与路径拒绝 XML 属性/代理链注入并保留认证正则与 CIDR"
  else
    bad "文件权限动作或路径可注入 Kangle XML 属性与代理链"
    printf '       file_access_probe_rc=%s %s\n' "$_file_access_rc" "$_file_access_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过文件权限 XML 属性注入校验\n'
fi

# ── 缓存规则的「文件后缀」不得闭合 Kangle 节点、注入代理链 ───────────────
# 真实 kangle 3.5.21.16 实测：acl_file_ext 的 v 以元素文本原样写盘
# （<acl_file_ext split='|'>V</acl_file_ext>），< > & 不转义。cacheAdd() 原先把
# cache_value 原样交给 Access，普通租户提交 </acl_file_ext></chain><chain
# action='proxy'> 即可在 root 加载的 access.xml 里新增代理链，把节点回源指向
# 127.0.0.1 或内网服务。探针执行真实 cacheAdd() + Access + WhmCall，仅替换网络端点。
_cache_ext_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_cache_ext_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_cache_ext_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    for ($i = $open, $len = strlen($src); $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpProbeExit extends Exception {}
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
function ep_request_str($key, $default = '')
{
    return isset($_REQUEST[$key]) && is_scalar($_REQUEST[$key]) ? trim(strval($_REQUEST[$key])) : $default;
}
function getRole($role) { return 'tenant-a'; }
class EpRecordingWhm
{
    public $calls = array();
    public function call($call)
    {
        $this->calls[] = $call->getCallName() . ' ' . $call->buildPostData();
        return new EpWhm200();
    }
}
class EpWhm200 { public function getCode() { return 200; } }
function apicall($name, $method, $args = array())
{
    if ($name === 'nodes' && $method === 'makeWhm') return $GLOBALS['whm'];
    if ($name === 'vhost' && $method === 'updateVhostSyncseq') return true;
    throw new Exception('unexpected apicall');
}
require $argv[2];
require $argv[3];
$src = file_get_contents($argv[1]);
$add = ep_probe_extract($src, 'public function cacheAdd(');
$flt = ep_probe_extract($src, 'private function filterCacheValue(');
if ($add === '') {
    fwrite(STDERR, "cache_file_ext_xml probe_error:method_missing\n");
    exit(2);
}
$add = str_replace('exit(', 'ep_probe_exit(', $add);
define('CACHE_TABLE', '!cache_control');
/* 修复前的实现没有 filterCacheValue()：探针必须能在旧代码上运行，才能证明
 * 「载荷真的被转发」而不是靠缺少辅助方法报错冒充 RED。 */
eval('class EpCacheProbe { private $access; public function __construct($access) { $this->access = $access; } public function require_post() {} public function cacheAddTable() { return true; } ' . $flt . ' ' . $add . ' }');
function run_cache($mode, $value)
{
    $GLOBALS['whm'] = new EpRecordingWhm();
    $_REQUEST = array('mode' => $mode, 'cache_value' => $value, 'max_age' => '3600', 'static' => '0');
    $message = '';
    try {
        $probe = new EpCacheProbe(new Access('tenant-a'));
        $probe->cacheAdd();
    } catch (EpProbeExit $e) {
        $message = $e->getMessage();
    }
    return array($message, $GLOBALS['whm']->calls);
}
$bad = array();
$payload = "x</acl_file_ext></chain><chain action='proxy' name='ep-injected'><mark_multi_server proto='http' nodes='127.0.0.1:39092:0:1'></mark_multi_server></chain><chain action='continue'><acl_file_ext split='z'>y";
$attack = run_cache('file_ext', $payload);
if (strpos($attack[0], '不合法') === false || count($attack[1]) !== 0) {
    $bad[] = 'file_ext_text_injection_forwarded';
}
// 正常后缀列表（含 | 分隔）必须继续原样下发。
$normal = run_cache('file_ext', 'css|js|woff2');
if ($normal[0] !== '成功' || count($normal[1]) !== 1 || strpos($normal[1][0], 'add_chain ') !== 0) {
    $bad[] = 'normal_file_ext_rejected';
} else {
    parse_str(substr($normal[1][0], 10), $params);
    if (!isset($params['vh'], $params['v'], $params['table_name'])
        || $params['vh'] !== 'tenant-a' || $params['v'] !== 'css|js|woff2'
        || $params['table_name'] !== '!cache_control') {
        $bad[] = 'normal_file_ext_changed';
    }
}
// Content-Type 与 URL 规则走 CDATA，既有输入不得被误伤。
foreach (array('content-type' => 'text/html', 'url' => '/static/') as $mode => $value) {
    $row = run_cache($mode, $value);
    if ($row[0] !== '成功' || count($row[1]) !== 1) $bad[] = 'normal_' . $mode . '_rejected';
}
printf("cache_file_ext_xml %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _cache_ext_out="$(php "$_cache_ext_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/cache.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/access.lib.php" 2>&1)"
  _cache_ext_rc=$?
  rm -rf -- "$_cache_ext_tmp"
  if [ "$_cache_ext_rc" -eq 0 ]; then
    ok "缓存文件后缀拒绝 Kangle 节点/代理链注入并保留正常后缀、Content-Type 与 URL 规则"
  else
    bad "缓存文件后缀可闭合 Kangle 节点并注入代理链，或正常规则被误伤"
    printf '       cache_file_ext_probe_rc=%s %s\n' "$_cache_ext_rc" "$_cache_ext_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过缓存文件后缀 XML 注入校验\n'
fi

# ── CC 防护白名单后缀不得闭合 Kangle 节点、注入代理链 ──────────────────
# 与缓存规则同一类 sink：anticcAdd() 把 whiteext 原样交给 Access，真实 kangle
# 3.5.21.16 把它写成 <acl_file_ext split='|'>V</acl_file_ext> 的元素文本，
# < > & 不转义。普通租户提交 </acl_file_ext></chain><chain action='proxy'>
# 即可在 root 加载的 access.xml 里新增代理链，把节点回源指向回环或内网服务。
# 探针执行真实 anticcAdd() + Access + WhmCall，仅替换网络端点。
_anticc_ext_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_anticc_ext_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_anticc_ext_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    for ($i = $open, $len = strlen($src); $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpProbeExit extends Exception {}
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
function ep_request_str($key, $default = '', $x = null, $trim = true)
{
    if (!isset($_REQUEST[$key]) || !is_scalar($_REQUEST[$key])) return $default;
    return $trim ? trim(strval($_REQUEST[$key])) : strval($_REQUEST[$key]);
}
function getRole($role) { return 'tenant-a'; }
class EpRecordingWhm
{
    public $calls = array();
    public function call($call)
    {
        $this->calls[] = $call->getCallName() . ' ' . $call->buildPostData();
        return new EpWhm200();
    }
}
class EpWhm200
{
    public function getCode() { return 200; }
    public function get($name, $index = 0)
    {
        if ($name === 'table_info' && !empty($GLOBALS['chain_exists'])) {
            return simplexml_load_string('<table_info><chain name="!anticc"/></table_info>');
        }
        return false;
    }
    public function getAll($name) { return array(); }
}
function apicall($name, $method, $args = array())
{
    if ($name === 'nodes' && $method === 'makeWhm') return $GLOBALS['whm'];
    if ($name === 'vhost' && $method === 'updateVhostSyncseq') return true;
    if ($name === 'access' && $method === 'checkAccess') return true;
    throw new Exception('unexpected apicall');
}
require $argv[2];
require $argv[3];
$src = file_get_contents($argv[1]);
$add = ep_probe_extract($src, 'public function anticcAdd(');
$mode = ep_probe_extract($src, 'private function anticc_mode(');
if ($add === '' || $mode === '') {
    fwrite(STDERR, "anticc_file_ext_xml probe_error:method_missing\n");
    exit(2);
}
$add = str_replace('exit(', 'ep_probe_exit(', $add);
define('BEGIN', 'BEGIN');
define('TABLENAME', '!anticc');
define('ACTION', 'table:!anticc');
eval('class EpAnticcProbe { private $access; public function __construct($access) { $this->access = $access; } public function require_post() {} ' . $mode . ' ' . $add . ' }');
function run_anticc($whiteext, $whiteurl = '', $chain_exists = false)
{
    $GLOBALS['whm'] = new EpRecordingWhm();
    $GLOBALS['chain_exists'] = $chain_exists;
    $_REQUEST = array('mode' => 'redirect', 'request' => '100', 'second' => '10',
        'whiteip' => '', 'whiteurl' => $whiteurl, 'whiteext' => $whiteext);
    $message = '';
    try {
        (new EpAnticcProbe(new Access('tenant-a')))->anticcAdd();
    } catch (EpProbeExit $e) {
        $message = $e->getMessage();
    }
    return array($message, $GLOBALS['whm']->calls);
}
$bad = array();
/* findChain() 自身会发 list_chain，统计写链只看 add_chain，删除看 del_chain。 */
function call_named($calls, $prefix)
{
    $out = array();
    foreach ($calls as $one) {
        if (strpos($one, $prefix) === 0) $out[] = $one;
    }
    return $out;
}
function add_calls($calls)
{
    return call_named($calls, 'add_chain ');
}
$payload = "x</acl_file_ext></chain><chain action='proxy' name='ep-injected'><mark_multi_server proto='http' nodes='127.0.0.1:39093:0:1'></mark_multi_server></chain><chain action='continue'><acl_file_ext split='z'>y";
/* 让 findChain() 认为旧链存在：被拒绝的保存不得先删掉既有 CC 规则。 */
$attack = run_anticc($payload, '', true);
if (strpos($attack[0], '不合法') === false
    || count(add_calls($attack[1])) !== 0
    || count(call_named($attack[1], 'del_chain ')) !== 0) {
    $bad[] = 'file_ext_text_injection_forwarded';
}
$normal = run_anticc('css|js|woff2', '', true);
$normal_calls = add_calls($normal[1]);
if ($normal[0] !== '成功' || count($normal_calls) !== 1
    || count(call_named($normal[1], 'del_chain ')) !== 1) {
    $bad[] = 'normal_file_ext_rejected';
} else {
    parse_str(substr($normal_calls[0], 10), $params);
    if (!isset($params['v']) || $params['v'] !== 'css|js|woff2' || $params['table_name'] !== '!anticc') {
        $bad[] = 'normal_file_ext_changed';
    }
}
$url = run_anticc('', '/static/');
$url_calls = add_calls($url[1]);
if ($url[0] !== '成功' || count($url_calls) !== 1 || strpos($url_calls[0], 'url=%2Fstatic%2F') === false) {
    $bad[] = 'normal_whiteurl_rejected';
}
printf("anticc_file_ext_xml %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _anticc_ext_out="$(php "$_anticc_ext_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/anticc.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/access.lib.php" 2>&1)"
  _anticc_ext_rc=$?
  rm -rf -- "$_anticc_ext_tmp"
  if [ "$_anticc_ext_rc" -eq 0 ]; then
    ok "CC 白名单后缀拒绝 Kangle 节点/代理链注入并保留正常后缀与 URL 白名单"
  else
    bad "CC 白名单后缀可闭合 Kangle 节点并注入代理链，或正常规则被误伤"
    printf '       anticc_file_ext_probe_rc=%s %s\n' "$_anticc_ext_rc" "$_anticc_ext_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 CC 白名单后缀 XML 注入校验\n'
fi

# ── 站点 URL 黑名单的方法与 URL 必须校验 ──────────────────────────────
# banip.addBanurl() 与 whitelist.addBanurl() 是同一份逻辑的两个副本，但前者
# 丢掉了 validateUrl()/validateMeth()：任意方法名会被原样交给 Access，真实
# kangle 3.5.21.16 把非法 token 清成 <acl_meth ></acl_meth>（实测 GET/POST
# 都不命中，规则静默失效）；URL 也没有 2048 上限，超大规则会把整份
# access.xml 撑大，拖慢节点上所有站点共用的配置重载。
_banurl_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_banurl_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_banurl_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    for ($i = $open, $len = strlen($src); $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpProbeExit extends Exception {}
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
function ep_request_str($key, $default = '', $x = null, $trim = true)
{
    if (!isset($_REQUEST[$key]) || !is_scalar($_REQUEST[$key])) return $default;
    return $trim ? trim(strval($_REQUEST[$key])) : strval($_REQUEST[$key]);
}
function getRole($role) { return 'tenant-a'; }
class EpRecordingWhm
{
    public $calls = array();
    public function call($call)
    {
        $this->calls[] = $call->getCallName() . ' ' . $call->buildPostData();
        return new EpWhm200();
    }
}
class EpWhm200
{
    public function getCode() { return 200; }
    public function get($name, $index = 0) { return false; }
    public function getAll($name) { return array(); }
}
function apicall($name, $method, $args = array())
{
    if ($name === 'nodes' && $method === 'makeWhm') return $GLOBALS['whm'];
    if ($name === 'vhost' && $method === 'updateVhostSyncseq') return true;
    if ($name === 'whitelist' && $method === 'validateMeth') {
        require_once dirname(dirname($GLOBALS['whitelist_api'])) . '/api.php';
        require_once $GLOBALS['whitelist_api'];
        return (new WhitelistAPI())->validateMeth($args[0]);
    }
    if ($name === 'whitelist' && $method === 'validateUrl') {
        require_once dirname(dirname($GLOBALS['whitelist_api'])) . '/api.php';
        require_once $GLOBALS['whitelist_api'];
        return (new WhitelistAPI())->validateUrl($args[0]);
    }
    throw new Exception('unexpected apicall');
}
require $argv[2];
require $argv[3];
$GLOBALS['whitelist_api'] = $argv[4];
$src = file_get_contents($argv[1]);
$add = ep_probe_extract($src, 'public function addBanurl(');
if ($add === '') {
    fwrite(STDERR, "banurl_input probe_error:method_missing\n");
    exit(2);
}
$add = str_replace('exit(', 'ep_probe_exit(', $add);
define('BEGIN', 'BEGIN');
define('DENY_BANIP_TABLE', '!deny_vhost_ip');
define('DENY_BANURL_TABLE', '!deny_url');
define('ACTION', 'table:!deny_vhost_ip');
define('ACTION2', 'table:!deny_url');
eval('class EpBanurlProbe { private $access; public function __construct($access) { $this->access = $access; } public function require_post() {} ' . $add . ' }');
function run_banurl($url, $meth)
{
    $GLOBALS['whm'] = new EpRecordingWhm();
    $_REQUEST = array('url' => $url, 'meth' => $meth);
    $message = '';
    try {
        (new EpBanurlProbe(new Access('tenant-a')))->addBanurl();
    } catch (EpProbeExit $e) {
        $message = $e->getMessage();
    }
    return array($message, $GLOBALS['whm']->calls);
}
$bad = array();
$payload = "POST</acl_meth></chain><chain action='proxy' name='ep-injected'><mark_multi_server proto='http' nodes='127.0.0.1:39096:0:1'></mark_multi_server></chain><chain action='continue'><acl_meth>X";
$attack = run_banurl('/private', $payload);
if (count($attack[1]) !== 0 || $attack[0] === '成功') {
    $bad[] = 'invalid_method_forwarded';
}
$long = run_banurl('/' . str_repeat('a', 4096), '');
if (count($long[1]) !== 0 || $long[0] === '成功') {
    $bad[] = 'oversized_url_forwarded';
}
$normal = run_banurl('/private', 'POST');
if ($normal[0] !== '成功' || count($normal[1]) !== 1) {
    $bad[] = 'normal_banurl_rejected';
} else {
    parse_str(substr($normal[1][0], 10), $params);
    if (!isset($params['meth']) || $params['meth'] !== 'POST'
        || !isset($params['url']) || $params['url'] !== '/private'
        || !isset($params['table_name']) || $params['table_name'] !== '!deny_url'
        || !isset($params['action']) || $params['action'] !== 'deny') {
        $bad[] = 'normal_banurl_changed';
    }
}
$neg = run_banurl('/private', '!GET');
if ($neg[0] !== '成功' || count($neg[1]) !== 1) {
    $bad[] = 'negated_method_rejected';
} else {
    parse_str(substr($neg[1][0], 10), $p2);
    if (!isset($p2['meth']) || $p2['meth'] !== 'GET' || !isset($p2['revers']) || $p2['revers'] !== '1') {
        $bad[] = 'negated_method_changed';
    }
}
$none = run_banurl('/private', '');
if ($none[0] !== '成功' || count($none[1]) !== 1) {
    $bad[] = 'methodless_banurl_rejected';
} else {
    parse_str(substr($none[1][0], 10), $p3);
    if (isset($p3['meth'])) {
        $bad[] = 'methodless_banurl_changed';
    }
}
printf("banurl_input %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _banurl_out="$(php "$_banurl_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/banip.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/access.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/whitelist.api.php" 2>&1)"
  _banurl_rc=$?
  rm -rf -- "$_banurl_tmp"
  if [ "$_banurl_rc" -eq 0 ]; then
    ok "URL 黑名单拒绝非法方法与超长 URL，并保留正常/取反/空方法规则"
  else
    bad "URL 黑名单接受非法方法或超长 URL，或正常规则被误伤"
    printf '       banurl_probe_rc=%s %s\n' "$_banurl_rc" "$_banurl_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 URL 黑名单输入校验\n'
fi

# ── 站点改密/改库密必须验证当前登录密码（敏感操作再认证） ──────────────
# 管理员改密早已强制 oldpasswd；站点用户只要持有会话（XSS、共享电脑、会话
# 被盗）就能直接改面板/FTP 密码与数据库密码，无需任何再认证。必须补齐。
_reauth_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_reauth_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_reauth_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpProbeExit extends Exception {}
/* 探针把 exit() 换成抛异常：终止语义不变，但能在同一进程里跑多个场景。 */
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
class Control { public function require_post() {} }
function needRole($role) {}
function getRole($role) { return 'demo'; }
function ep_request_str($name, $default = '', $pattern = null, $filter = true)
{
    return isset($GLOBALS['in'][$name]) && is_string($GLOBALS['in'][$name])
        ? $GLOBALS['in'][$name] : $default;
}
function filterParam($v) { return $v; }
function ep_login_guard_check($scope) { return 0; }
function ep_login_guard_fail($scope) { $GLOBALS['guard_fail']++; }
function ep_login_guard_clear($scope) { $GLOBALS['guard_clear']++; }
function daocall($name, $method, $args)
{
    if ($name === 'vhost' && $method === 'getVhost') {
        return array('db_quota' => 1, 'db_type' => 'mysql', 'db_name' => 'demo_db');
    }
    return false;
}
function apicall($name, $method, $args)
{
    if ($name === 'vhost' && $method === 'checkPassword') {
        $GLOBALS['checked']++;
        return $GLOBALS['old_ok'] ? array('name' => 'demo') : false;
    }
    if ($name === 'vhost' && $method === 'changePassword') {
        $GLOBALS['changed']++;
        return true;
    }
    if ($name === 'nodes' && $method === 'makeDbProduct') {
        return new EpProbeDb();
    }
    return false;
}
class EpProbeDb
{
    public function password($db, $passwd) { $GLOBALS['dbchanged']++; return true; }
}
$bad = array();
$helper = ep_probe_extract($src, 'private function requireCurrentPassword(');
$web = ep_probe_extract($src, 'public function changePassword(');
$db = ep_probe_extract($src, 'public function changeDbPassword(');
if ($web === '' || $db === '') {
    printf("vhost_reauth BAD:method_missing\n");
    exit(1);
}
if ($helper === '') {
    $bad[] = 'helper_missing';
}
$code = $helper . $web . $db;
$code = preg_replace('/\bexit\s*\(/', 'ep_probe_exit(', $code);
$code = str_replace('private function requireCurrentPassword', 'public function requireCurrentPassword', $code);
eval('class EPSessionProbe extends Control { ' . $code . ' }');
function run_case($action, $input, $old_ok)
{
    $GLOBALS['in'] = $input;
    $GLOBALS['old_ok'] = $old_ok;
    $GLOBALS['changed'] = 0;
    $GLOBALS['dbchanged'] = 0;
    $GLOBALS['checked'] = 0;
    $GLOBALS['guard_fail'] = 0;
    $GLOBALS['guard_clear'] = 0;
    $p = new EPSessionProbe();
    try {
        $p->$action();
    }
    catch (EpProbeExit $e) {
    }
    return array($GLOBALS['changed'], $GLOBALS['dbchanged'], $GLOBALS['checked'], $GLOBALS['guard_fail']);
}
// 面板/FTP 密码：不提供旧密码不得修改（旧实现直接改 → RED）
$r = run_case('changePassword', array('passwd' => 'newpass'), true);
if ($r[0] !== 0) $bad[] = 'web_no_reauth';
// 旧密码错误必须拒绝，且计入节流
$r = run_case('changePassword', array('passwd' => 'newpass', 'oldpasswd' => 'wrong'), false);
if ($r[0] !== 0) $bad[] = 'web_wrong_old_accepted';
if ($r[2] === 0) $bad[] = 'web_old_never_checked';
if ($r[3] === 0) $bad[] = 'web_no_throttle';
// 旧密码正确 + 新密码合法才允许
$r = run_case('changePassword', array('passwd' => 'newpass', 'oldpasswd' => 'right'), true);
if ($r[0] !== 1) $bad[] = 'web_valid_rejected';
// 旧密码正确也不能绕过新密码长度校验
$r = run_case('changePassword', array('passwd' => 'abc', 'oldpasswd' => 'right'), true);
if ($r[0] !== 0) $bad[] = 'web_short_accepted';
// 数据库密码同样必须再认证
$r = run_case('changeDbPassword', array('passwd' => 'newpass'), true);
if ($r[1] !== 0) $bad[] = 'db_no_reauth';
$r = run_case('changeDbPassword', array('passwd' => 'newpass', 'oldpasswd' => 'wrong'), false);
if ($r[1] !== 0) $bad[] = 'db_wrong_old_accepted';
$r = run_case('changeDbPassword', array('passwd' => 'newpass', 'oldpasswd' => 'right'), true);
if ($r[1] !== 1) $bad[] = 'db_valid_rejected';
printf("vhost_reauth %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _reauth_out="$(php "$_reauth_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php" 2>&1)"
  _reauth_rc=$?
  rm -rf -- "$_reauth_tmp"
  if [ "$_reauth_rc" -eq 0 ]; then
    ok "站点改密/改库密必须验证当前登录密码"
  else
    bad "站点用户无需旧密码即可修改面板与数据库密码"
    printf '       vhost_reauth_probe_rc=%s %s\n' "$_reauth_rc" "$_reauth_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过站点改密再认证校验\n'
fi

# ── 站点被暂停后必须失去面板访问（登录 + 既有会话） ──────────────────
# 管理端「暂停」只写 vhost.status 并重载引擎；站点面板既不校验登录状态、也不
# 校验既有会话。被暂停的租户仍可重新登录、改密、绑域名、上传文件，并经
# phpMyAdmin 单点登录导出数据库——暂停这一处置措施形同虚设。
_susp_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_susp_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_susp_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$apiSrc = file_get_contents($argv[1]);
$rtSrc  = file_get_contents($argv[2]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpProbeExit extends Exception {}
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
function isAjaxRequest() { return false; }

/* ── ① 登录入口：暂停站点不得通过口令校验 ── */
$cp = ep_probe_extract($apiSrc, 'public function checkPassword(');
if ($cp === '') { printf("vhost_suspend BAD:checkPassword_missing\n"); exit(1); }
function daocall($name, $method, $args)
{
    if ($name === 'vhost' && $method === 'getVhost') {
        if (!empty($GLOBALS['db_missing'])) return false;
        return array('name' => 'demo', 'status' => intval($GLOBALS['db_status']),
                     'passwd' => md5('secret'));
    }
    return false;
}
eval('class EpCpProbe { ' . $cp . ' }');
function cp_login($status, $missing = false)
{
    $GLOBALS['db_status'] = $status;
    $GLOBALS['db_missing'] = $missing;
    $p = new EpCpProbe();
    return $p->checkPassword('demo', 'secret');
}
$bad = array();
if (!is_array(cp_login(0))) $bad[] = 'normal_login_rejected';
if (is_array(cp_login(1))) $bad[] = 'suspended_login_allowed';
if (!is_array(cp_login(3))) $bad[] = 'db_quota_login_broken';

/* ── ② 既有会话：暂停/删除后 needRole 必须撤销角色 ── */
$parts = array();
foreach (array('function getRoles(', 'function getRole(', 'function unregisterRole(',
               'function registerRole(', 'function isRole(',
               'function ep_vhost_session_alive(', 'function needRole(') as $sig) {
    $body = ep_probe_extract($rtSrc, $sig);
    if ($body === '' && $sig === 'function ep_vhost_session_alive(') {
        continue; // 旧实现无该守卫，needRole 也不会调用它，RED 由行为断言暴露
    }
    if ($body === '') { printf("vhost_suspend BAD:%s_missing\n", trim($sig)); exit(1); }
    $parts[] = $body;
}
$code = implode("\n", $parts);
$code = preg_replace('/\bexit\s*\(/', 'ep_probe_exit(', $code);
eval($code);
function session_case($status, $missing, $isAdmin)
{
    $_SESSION = array();
    $_SESSION['janbao_role'] = array('vhost' => 'demo');
    $_SESSION['janbao_role_ip'] = array('vhost' => '127.0.0.1');
    if ($isAdmin) $_SESSION['janbao_role']['admin'] = 'admin';
    $_REQUEST = array('c' => 'index', 'a' => 'main');
    $GLOBALS['db_status'] = $status;
    $GLOBALS['db_missing'] = $missing;
    try { needRole('vhost'); } catch (EpProbeExit $e) { return false; }
    return true;
}
if (!session_case(0, false, false)) $bad[] = 'normal_session_blocked';
if (session_case(1, false, false)) $bad[] = 'suspended_session_alive';
if (session_case(0, true, false)) $bad[] = 'deleted_session_alive';
if (!session_case(1, false, true)) $bad[] = 'admin_impersonation_blocked';
printf("vhost_suspend %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _susp_out="$(php "$_susp_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/vhost.api.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" 2>&1)"
  _susp_rc=$?
  rm -rf -- "$_susp_tmp"
  if [ "$_susp_rc" -eq 0 ]; then
    ok "暂停站点无法登录面板且既有会话被撤销"
  else
    bad "被暂停的站点仍可登录并继续操作面板"
    printf '       vhost_suspend_probe_rc=%s %s\n' "$_susp_rc" "$_susp_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过暂停站点访问控制校验\n'
fi

# ── 站点可控 .user.ini 不能覆盖面板注入的前置隔离脚本 ──────────────
# 站点用户可上传 .user.ini（PHP_INI_PERDIR）。若面板只靠 auto_prepend_file
# 注入隔离脚本，用户写一行 `auto_prepend_file=` 即可让隔离完全不执行，
# open_basedir 不收紧，跨站读写重新打开。必须禁用 user_ini.filename。
_uini_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_uini_tmp" ] && command -v php >/dev/null 2>&1; then
  mkdir -p "$_uini_tmp/site"
  printf 'auto_prepend_file=%s/site/hijack.php\n' "$_uini_tmp" > "$_uini_tmp/site/.user.ini"
  printf '<?php /* attacker: 顶掉面板 prepend，隔离脚本不再执行 */' > "$_uini_tmp/site/hijack.php"
  printf '<?php ini_set("open_basedir", "%s/site:/tmp");' "$_uini_tmp" > "$_uini_tmp/site/isolate.php"
  printf '<?php echo (@file_get_contents("/etc/hostname") !== false) ? "LEAK" : "BLOCKED";' > "$_uini_tmp/site/main.php"
  cat > "$_uini_tmp/gen.php" <<'PHPEOF'
<?php
require_once $argv[1];
$dir = $argv[2];
$final = np_ini_apply('', np_ini_forced_lines());
$tampered = np_ini_apply("user_ini.filename = .user.ini\n", np_ini_forced_lines());
$ok = true;
// 面板必须无条件写入禁用行，否则 .user.ini 可以顶掉 auto_prepend_file。
if (strpos($final, 'user_ini.filename') === false) { fwrite(STDERR, 'missing_disable '); $ok = false; }
// 站点 ini 里伪造的 user_ini.filename 必须像 open_basedir 一样被剥离。
if (strpos($tampered, '.user.ini') !== false) { fwrite(STDERR, 'tamper_not_stripped '); $ok = false; }
file_put_contents($dir.'/old.ini', "auto_prepend_file=".$dir."/site/isolate.php\n");
file_put_contents($dir.'/new.ini', "auto_prepend_file=".$dir."/site/isolate.php\n".$final);
exit($ok ? 0 : 1);
PHPEOF
  _uini_out="$(php "$_uini_tmp/gen.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/phpini.lib.php" "$_uini_tmp" 2>&1)"
  _uini_rc=$?
  # php-fpm 容器：即使关闭请求级隔离，也不能把 .user.ini 留给站点。
  _uini_opt=0
  if NP_OPT_CONF="$_uini_tmp/opt.ini" NP_PHP_BASEDIR_ISOLATE=0 \
      sh "$ROOT/php-fpm/90-np-opt.sh" >/dev/null 2>&1; then
    grep -Eq '^user_ini\.filename[[:space:]]*=[[:space:]]*$' "$_uini_tmp/opt.ini" && _uini_opt=1
  fi
  # 内置 php74 的 php.ini 模板同样是兜底基线。
  _uini_tpl=0
  grep -Eq '^user_ini\.filename[[:space:]]*=[[:space:]]*$' \
    "$ROOT/data/kangle/ext/tpl_php74/php-templete.ini" && _uini_tpl=1
  if command -v php-cgi >/dev/null 2>&1; then
    _uini_cgi() {
      REQUEST_METHOD=GET DOCUMENT_ROOT="$_uini_tmp/site" \
        SCRIPT_FILENAME="$_uini_tmp/site/main.php" SCRIPT_NAME=/main.php \
        REQUEST_URI=/main.php REDIRECT_STATUS=1 \
        php-cgi -c "$1" 2>/dev/null | tail -1
    }
    _uini_old="$(_uini_cgi "$_uini_tmp/old.ini")"
    _uini_new="$(_uini_cgi "$_uini_tmp/new.ini")"
    if [ "$_uini_old" = 'LEAK' ] && [ "$_uini_new" = 'BLOCKED' ]; then
      _uini_e2e=1
    else
      _uini_e2e=0
    fi
  else
    _uini_e2e=skip
  fi
  rm -rf -- "$_uini_tmp"
  if [ "$_uini_rc" -eq 0 ] && [ "$_uini_opt" -eq 1 ] && [ "$_uini_tpl" -eq 1 ] \
      && [ "$_uini_e2e" != '0' ]; then
    ok "站点 .user.ini 不能覆盖隔离前置脚本（old=LEAK/new=BLOCKED）"
  else
    bad "站点可用 .user.ini 关闭隔离前置脚本"
    printf '       user_ini_probe_rc=%s opt=%s tpl=%s e2e=%s %s\n' \
      "$_uini_rc" "$_uini_opt" "$_uini_tpl" "$_uini_e2e" "$_uini_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 .user.ini 隔离校验\n'
fi

# ── 异常 DOCUMENT_ROOT 必须失败关闭，不能跳过 open_basedir ───────────
# 普通租户可把域名绑定到含冒号的真实子目录（path_is_safe_subpath 允许该字符），
# 而 np_isolate_site_root() 为避免 ini 多值分隔会把它判为空。旧顶层逻辑仅在
# site 非空时设置 open_basedir，导致该请求完全不隔离。这里执行生产 prepend
# 和真实 php-cgi：站外 path_test.php 由 SCRIPT_FILENAME 站点边界拒绝，
# 旧实现加 poc: 后却完整运行；修复后异常路径必须在主脚本执行前返回 403。
if command -v php-cgi >/dev/null 2>&1; then
  _np_iso_run() {
    NP_PHP_BASEDIR_ISOLATE="${2:-1}" REQUEST_METHOD=GET DOCUMENT_ROOT="$1" \
      SCRIPT_FILENAME="$ROOT/tests/php/path_test.php" SCRIPT_NAME=/path_test.php \
      REQUEST_URI=/path_test.php REDIRECT_STATUS=1 \
      php-cgi -d auto_prepend_file="$ROOT/php-fpm/np-isolate.php" 2>&1
  }
  _np_iso_normal="$(_np_iso_run /home/ftp/a/attacker/wwwroot)"
  _np_iso_normal_rc=$?
  _np_iso_colon="$(_np_iso_run '/home/ftp/a/attacker/wwwroot/poc:')"
  _np_iso_colon_rc=$?
  _np_iso_traversal="$(_np_iso_run "$ROOT/../outside")"
  _np_iso_missing="$(_np_iso_run '')"
  _np_iso_valid="$(_np_iso_run "$ROOT")"
  _np_iso_valid_rc=$?
  _np_iso_disabled="$(_np_iso_run '/home/ftp/a/attacker/wwwroot/poc:' 0)"
  _np_iso_disabled_rc=$?
  _np_iso_bad=''

  if [ "$_np_iso_normal_rc" -ne 0 ] || ! grep -Fq 'Status: 403 Forbidden' <<<"$_np_iso_normal" \
      || grep -Fq 'PHP path_test:' <<<"$_np_iso_normal"; then
    _np_iso_bad="${_np_iso_bad},normal_outside_script_not_blocked"
  fi
  if [ "$_np_iso_colon_rc" -ne 0 ] || ! grep -Fq 'Status: 403 Forbidden' <<<"$_np_iso_colon" \
      || grep -Fq 'PHP path_test:' <<<"$_np_iso_colon"; then
    _np_iso_bad="${_np_iso_bad},colon_document_root_fail_open"
  fi
  if ! grep -Fq 'Status: 403 Forbidden' <<<"$_np_iso_traversal" \
      || grep -Fq 'PHP path_test:' <<<"$_np_iso_traversal"; then
    _np_iso_bad="${_np_iso_bad},traversal_document_root_fail_open"
  fi
  if ! grep -Fq 'Status: 403 Forbidden' <<<"$_np_iso_missing" \
      || grep -Fq 'PHP path_test:' <<<"$_np_iso_missing"; then
    _np_iso_bad="${_np_iso_bad},missing_document_root_fail_open"
  fi
  if [ "$_np_iso_valid_rc" -ne 0 ] || ! grep -Eq 'PHP path_test: PASS=[0-9]+ FAIL=0' <<<"$_np_iso_valid"; then
    _np_iso_bad="${_np_iso_bad},valid_request_rejected"
  fi
  if [ "$_np_iso_disabled_rc" -ne 0 ] || ! grep -Eq 'PHP path_test: PASS=[0-9]+ FAIL=0' <<<"$_np_iso_disabled"; then
    _np_iso_bad="${_np_iso_bad},explicit_opt_out_changed"
  fi

  if [ -z "$_np_iso_bad" ]; then
    ok "PHP-FPM 异常 DOCUMENT_ROOT 失败关闭且正常站点/显式关闭行为不变"
  else
    bad "PHP-FPM 可借异常 DOCUMENT_ROOT 绕过站点隔离：${_np_iso_bad#,}"
    printf '       normal_rc=%s colon_rc=%s valid_rc=%s disabled_rc=%s\n' \
      "$_np_iso_normal_rc" "$_np_iso_colon_rc" "$_np_iso_valid_rc" "$_np_iso_disabled_rc"
    printf '       colon=%s\n' "$(tail -3 <<<"$_np_iso_colon" | tr '\n' ' ')"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php-cgi，跳过 DOCUMENT_ROOT 失败关闭校验\n'
fi

# ── 站点清理缓存必须限定在本站域名内，不能按任意 URL 全网清 ────────
_cclean_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_cclean_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_cclean_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
function daocall($name, $method, $args)
{
    if ($name !== 'vhostinfo' || $method !== 'getDomain') return false;
    if (!isset($args[0]) || $args[0] !== 'demo') return false;
    return array(
        array('name' => 'demo.com'),
        array('name' => 'www.demo.com'),
        array('name' => '*.wild.com'),
    );
}
$bad = array();
$body = ep_probe_extract($src, 'public function cleanCacheUrlAllowed(');
$sync = ep_probe_extract($src, 'public function cleanCache(');
if ($body === '') {
    $bad[] = 'helper_missing';
}
else {
    eval('class EPCleanCacheProbe { ' . preg_replace('/private function/', 'public function', $body, 1) . ' }');
    $probe = new EPCleanCacheProbe();
    $cases = array(
        // 本站域名（带协议、路径、端口、~ 前缀）应放行
        array('https://demo.com/a.js', 'demo', true),
        array('http://www.demo.com:8080/x', 'demo', true),
        array('demo.com/path/to.js', 'demo', true),
        array('~demo.com/a.js', 'demo', true),
        array('sub.wild.com/a.js', 'demo', true),
        // 其它站点 / 后缀伪装 / 越界输入必须拒绝
        array('https://other.com/a.js', 'demo', false),
        array('https://evildemo.com/a.js', 'demo', false),
        array('https://demo.com.evil.com/a.js', 'demo', false),
        array('https://demo.com@evil.com/a.js', 'demo', false),
        array('', 'demo', false),
        array("demo.com/\n/x", 'demo', false),
        // 无域名记录的站点一律拒绝（fail-closed）
        array('https://demo.com/a.js', 'nodomain', false),
        // 节点侧内部调用（vh 为空）由已验签的通道负责，不做站点归属校验
        array('https://any.com/a.js', null, true),
    );
    foreach ($cases as $c) {
        $got = $probe->cleanCacheUrlAllowed($c[0], $c[1]);
        if ($got !== $c[2]) {
            $bad[] = 'case:' . $c[1] . ':' . $c[0];
        }
    }
}
if ($sync === '' || strpos($sync, 'cleanCacheUrlAllowed') === false) {
    $bad[] = 'not_wired';
}
else {
    $posCheck = strpos($sync, 'cleanCacheUrlAllowed');
    $posUse = strpos($sync, "addParam('url'");
    if ($posUse === false || $posCheck > $posUse) $bad[] = 'check_after_use';
}
printf("cache_clean %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _cclean_out="$(php "$_cclean_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/vhost.api.php" 2>&1)"
  _cclean_rc=$?
  rm -rf -- "$_cclean_tmp"
  if [ "$_cclean_rc" -eq 0 ]; then
    ok "清理缓存限定本站域名，跨站 URL 与后缀伪装均被拒绝"
  else
    bad "清理缓存未校验 URL 归属，站点用户可清空其它站点缓存"
    printf '       cache_clean_probe_rc=%s %s\n' "$_cclean_rc" "$_cclean_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过清理缓存归属校验\n'
fi

# ── 应用商店元数据必须走 HTTPS，下载地址也必须是 HTTPS ────────────
_webapp_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_webapp_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_webapp_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$apiSrc = file_get_contents($argv[1]);
$ctlSrc = file_get_contents($argv[2]);
require $argv[3];
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpSpyWrapper
{
    public static $url = '';
    public static $body = '';
    public static $httpsOnly = false;
}
function ep_safe_http_request($url, $https_only = false)
{
    EpSpyWrapper::$url = $url;
    EpSpyWrapper::$httpsOnly = $https_only;
    return array('code' => 0, 'body' => EpSpyWrapper::$body, 'error' => '');
}
$GLOBALS['ep_store_setting'] = '';
function daocall($name, $method, $args)
{
    return $GLOBALS['ep_store_setting'];
}
$bad = array();
if (!function_exists('ep_is_public_https_url')) {
    $bad[] = 'helper_missing';
}
else {
    $cases = array(
        array('https://1.1.1.1/pkg.zip', true),
        array('http://1.1.1.1/pkg.zip', false),
        array('https://127.0.0.1/pkg.zip', false),
        array('https://user:p@1.1.1.1/pkg.zip', false),
        array('file://1.1.1.1/pkg.zip', false),
    );
    foreach ($cases as $c) {
        $got = ep_is_public_https_url($c[0]);
        if ($got !== $c[1]) $bad[] = 'helper_case:' . $c[0];
    }
}
if (!function_exists('ep_webapp_store_host')) {
    $bad[] = 'store_host_missing';
}
elseif (ep_webapp_store_host('http://evil.example') !== '' || ep_webapp_store_host('evil.example/x') !== '') {
    $bad[] = 'store_host_accepts_bad';
}
$body = ep_probe_extract($apiSrc, 'public function getInfo(');
EpSpyWrapper::$body = "<?xml version=\"1.0\"?><result status='200'><appdir>wp</appdir><install>i.php</install><md5>0123</md5><url>https://1.1.1.1/pkg.zip</url></result>";
if ($body === '') {
    $bad[] = 'getinfo_missing';
}
else {
    eval('class EPWebappProbe { ' . $body . ' }');
    $probe = new EPWebappProbe();
    EpSpyWrapper::$url = '';
    $r = $probe->getInfo('demo');
    if (strpos(EpSpyWrapper::$url, 'https://webapp.kanglesoft.com/') !== 0) $bad[] = 'store_not_https';
    if (EpSpyWrapper::$httpsOnly !== true) $bad[] = 'metadata_not_https_only';
    if (strpos(EpSpyWrapper::$url, 'appid=demo') === false) $bad[] = 'appid_not_encoded';
    if (!is_array($r)) $bad[] = 'parse_failed';
    // 自定义镜像：只允许 host[:port]，仍必须走 HTTPS
    $GLOBALS['ep_store_setting'] = 'mirror.example.com';
    EpSpyWrapper::$url = '';
    $probe->getInfo('demo');
    if (strpos(EpSpyWrapper::$url, 'https://mirror.example.com/') !== 0) $bad[] = 'mirror_not_https';
    // 被配置成 http:// 时必须在发起请求前拒绝，不能退回明文
    $GLOBALS['ep_store_setting'] = 'http://evil.example';
    EpSpyWrapper::$url = '';
    $r3 = $probe->getInfo('demo');
    if ($r3 !== false || EpSpyWrapper::$url !== '') $bad[] = 'plain_store_fetched';
}
if (strpos($apiSrc, "'http://webapp.kanglesoft.com") !== false) $bad[] = 'api_plain_store';
if (strpos($apiSrc, 'file_get_contents($url') !== false) $bad[] = 'metadata_unpinned_stream';
if (strpos($apiSrc, 'ep_safe_http_request($url, true)') === false) $bad[] = 'metadata_not_pinned';
if (preg_match("/'verify_peer'\s*=>\s*false/", $apiSrc)) $bad[] = 'api_verify_off';
if (strpos($ctlSrc, 'ep_is_public_https_url') === false) $bad[] = 'download_not_https_only';
if (strpos($ctlSrc, "'http://' . \$webapp_url") !== false || strpos($ctlSrc, "'http://' . \$store") !== false) {
    $bad[] = 'store_page_plain';
}
printf("webapp_store %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _webapp_out="$(php "$_webapp_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/webapp.api.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" 2>&1)"
  _webapp_rc=$?
  rm -rf -- "$_webapp_tmp"
  if [ "$_webapp_rc" -eq 0 ]; then
    ok "应用商店与安装包均强制 HTTPS，明文镜像配置被拒绝"
  else
    bad "应用商店元数据走明文 HTTP，下载地址与 md5 可被中间人同时替换"
    printf '       webapp_store_probe_rc=%s %s\n' "$_webapp_rc" "$_webapp_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过应用商店 HTTPS 校验\n'
fi

# ── 主节点拉取辅节点 vh 列表必须校验结构，不能把任意 XML 落成配置 ──
_cdnsync_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_cdnsync_tmp" ] && command -v php >/dev/null 2>&1 && command -v python3 >/dev/null 2>&1; then
  _cdnsync_port="$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')"
  cat > "$_cdnsync_tmp/serve.py" <<'PYEOF'
import http.server, sys, os
payload = sys.argv[2]
class H(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        with open(payload, 'rb') as f:
            body = f.read()
        self.send_response(200)
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)
    def log_message(self, *a):
        pass
http.server.HTTPServer(('127.0.0.1', int(sys.argv[1])), H).serve_forever()
PYEOF
  printf '%s' '<vhs><vh name="@9.9.9.9:evil" doc_root="/" status="1" inherit="off"><host dir="http://attacker.invalid/">victim.example</host></vh></vhs><!--configfileisok-->' > "$_cdnsync_tmp/payload.xml"
  python3 "$_cdnsync_tmp/serve.py" "$_cdnsync_port" "$_cdnsync_tmp/payload.xml" >/dev/null 2>&1 &
  _cdnsync_pid=$!
  for _i in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15; do
    if python3 -c "import sys, urllib.request
try:
    body = urllib.request.urlopen('http://127.0.0.1:$_cdnsync_port/', timeout=1).read()
    if b'configfileisok' not in body:
        sys.exit(1)
except Exception:
    sys.exit(1)" 2>/dev/null; then
      break
    fi
    sleep 0.3
  done
  cat > "$_cdnsync_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$work = rtrim($argv[2], '/');
$port = intval($argv[3]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
function daocall($name, $method, $args)
{
    return 'test-skey';
}
$bad = array();
$body = ep_probe_extract($src, 'public function sync(');
if ($body === '') {
    echo "cdn_sync BAD:sync_missing\n";
    exit(1);
}
$helper = ep_probe_extract($src, 'private function validateListVhResponse(');
/* 生产环境由 runtime.php 提供 ep_write_file_atomic；离线探针只 eval sync()
 * 与校验方法，这里补一个等价的最小实现（完整写入 + rename）以便验证合法
 * 响应仍能落盘。 */
if (!function_exists('ep_write_file_atomic')) {
    function ep_write_file_atomic($file, $content, $mode = null)
    {
        $tmp = $file . '.tmp.' . getmypid() . '.' . mt_rand(1000, 9999);
        if (@file_put_contents($tmp, $content) !== strlen($content)) {
            @unlink($tmp);
            return false;
        }
        if ($mode !== null) @chmod($tmp, $mode);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }
}
$methods = preg_replace('/public function/', 'public function', $body, 1);
if ($helper !== '') {
    $methods .= "\n" . preg_replace('/private function/', 'public function', $helper, 1);
}
eval('class EPCdnSyncProbe { ' . $methods . ' }');
$GLOBALS['safe_dir'] = $work . '/safe/';
@mkdir($GLOBALS['safe_dir'] . 'vh.d', 0777, true);
$target = $GLOBALS['safe_dir'] . 'vh.d/127.0.0.1.xml';
$probe = new EPCdnSyncProbe();
@unlink($target);
$ret = $probe->sync('127.0.0.1:' . $port);
$text = is_file($target) ? file_get_contents($target) : '';
if ($ret !== false) $bad[] = 'ret_not_false';
if (is_file($target)) $bad[] = 'wrote_file';
if (strpos($text, 'attacker.invalid') !== false || strpos($text, 'doc_root=\'/\'') !== false || strpos($text, 'doc_root="/"') !== false) {
    $bad[] = 'injection_accepted';
}
// 合法响应仍须落盘，避免把校验做成“一律拒绝”。
file_put_contents($argv[4], '<vhs><vh name="@1.2.3.4:site" doc_root="www" status="1" inherit="off"><host dir="http://1.2.3.4/">example.com</host></vh></vhs><!--configfileisok-->');
@unlink($target);
$ret2 = $probe->sync('127.0.0.1:' . $port);
if ($ret2 !== true || !is_file($target)) $bad[] = 'legit_broken';
elseif (strpos(file_get_contents($target), 'example.com') === false) $bad[] = 'legit_content';
if ($helper === '') $bad[] = 'helper_missing';
if (strpos($body, 'validateListVhResponse') === false) $bad[] = 'not_wired';
printf("cdn_sync %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _cdnsync_out="$(php "$_cdnsync_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
    "$_cdnsync_tmp" "$_cdnsync_port" "$_cdnsync_tmp/payload.xml" 2>&1)"
  _cdnsync_rc=$?
  kill "$_cdnsync_pid" >/dev/null 2>&1
  wait "$_cdnsync_pid" >/dev/null 2>&1
  rm -rf -- "$_cdnsync_tmp"
  if [ "$_cdnsync_rc" -eq 0 ]; then
    ok "辅节点 vh 列表结构校验，异常 XML 不再落成配置"
  else
    bad "主节点未校验辅节点返回结构，任意 XML 可落成 vhost 配置"
    printf '       cdn_sync_probe_rc=%s %s\n' "$_cdnsync_rc" "$_cdnsync_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php/python3，跳过辅节点 vh 列表结构校验\n'
fi

# ── HTTPS 健康探测必须校验证书，不能让自签证书冒充目标 ────────────
_htls_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_htls_tmp" ] && command -v php >/dev/null 2>&1 \
   && command -v python3 >/dev/null 2>&1 && command -v openssl >/dev/null 2>&1; then
  _htls_port="$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')"
  _htls_hport="$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')"
  openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=127.0.0.1' \
    -keyout "$_htls_tmp/key.pem" -out "$_htls_tmp/cert.pem" >/dev/null 2>&1
  cat > "$_htls_tmp/serve.py" <<'PYEOF'
import http.server, ssl, sys
class H(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        body = b'healthy'
        self.send_response(200)
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)
    def log_message(self, *a):
        pass
port = int(sys.argv[1])
srv = http.server.HTTPServer(('127.0.0.1', port), H)
if len(sys.argv) > 2:
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.load_cert_chain(sys.argv[2], sys.argv[3])
    srv.socket = ctx.wrap_socket(srv.socket, server_side=True)
srv.serve_forever()
PYEOF
  python3 "$_htls_tmp/serve.py" "$_htls_port" "$_htls_tmp/cert.pem" "$_htls_tmp/key.pem" >/dev/null 2>&1 &
  _htls_pid=$!
  python3 "$_htls_tmp/serve.py" "$_htls_hport" >/dev/null 2>&1 &
  _htls_hpid=$!
  # 就绪探测必须完成一次真实请求：裸 TCP 连接会让 TLS 服务在握手阶段
  # 抛 SSLError 并退出，后续探测变成「连接被拒」，与证书校验无关。
  for _i in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15; do
    if python3 -c "import ssl, sys, urllib.request
try:
    ctx = ssl._create_unverified_context()
    urllib.request.urlopen('https://127.0.0.1:$_htls_port/', context=ctx, timeout=1).read()
    urllib.request.urlopen('http://127.0.0.1:$_htls_hport/', timeout=1).read()
except Exception:
    sys.exit(1)" 2>/dev/null; then
      break
    fi
    sleep 0.3
  done
  cat > "$_htls_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
$bad = array();
$methods = '';
foreach (array('probeHttp', 'targetHost', 'targetPort', 'bracketedHost') as $name) {
    $body = ep_probe_extract($src, 'private function ' . $name . '(');
    if ($body === '') {
        $bad[] = 'missing_' . $name;
        continue;
    }
    // 仅放宽可见性，方法体逐字不变。
    $methods .= preg_replace('/private function/', 'public function', $body, 1) . "\n";
}
if (!$bad) {
    eval('class EPHealthProbeProbe { ' . $methods . ' }');
    $probe = new EPHealthProbeProbe();
    // 自签证书 + 200：关闭校验时会被判为健康，这正是要堵的冒充路径。
    $r = $probe->probeHttp(array('url' => $argv[2]), 5);
    if (!empty($r['ok'])) $bad[] = 'selfsigned_accepted';
    $reason = isset($r['reason']) ? $r['reason'] : '';
    if (stripos($reason, 'certificate') === false && stripos($reason, 'ssl') === false) {
        $bad[] = 'tls_reason_missing';
    }
    // 明文探测不受影响，避免把证书校验做成“一律失败”。
    $r2 = $probe->probeHttp(array('url' => $argv[3]), 5);
    if (empty($r2['ok'])) $bad[] = 'plain_http_broken';
}
if (preg_match('/VERIFYPEER\s*,\s*false/i', $src) || preg_match('/VERIFYHOST\s*,\s*0/', $src)) {
    $bad[] = 'curl_verify_disabled';
}
if (preg_match("/'verify_peer'\s*=>\s*false/", $src) || preg_match("/'verify_peer_name'\s*=>\s*false/", $src)) {
    $bad[] = 'stream_verify_disabled';
}
printf("health_tls %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _htls_out="$(php "$_htls_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/healthprobe.api.php" \
    "https://127.0.0.1:$_htls_port/" "http://127.0.0.1:$_htls_hport/" 2>&1)"
  _htls_rc=$?
  kill "$_htls_pid" "$_htls_hpid" >/dev/null 2>&1
  wait "$_htls_pid" "$_htls_hpid" >/dev/null 2>&1
  rm -rf -- "$_htls_tmp"
  if [ "$_htls_rc" -eq 0 ]; then
    ok "HTTPS 探测校验证书，自签证书不再被判定为健康"
  else
    bad "HTTPS 探测未校验证书，可被自签证书冒充"
    printf '       health_tls_probe_rc=%s %s\n' "$_htls_rc" "$_htls_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php/python3/openssl，跳过 HTTPS 探测证书校验\n'
fi

# ── vhs.db 的 WAL/SHM 边车文件必须与主库同为 0600 ──────────────────
# WAL 模式下新写入先落 vhs.db-wal，里面同样有口令哈希与远程备份凭据；
# 默认 umask 会把它建为 0644，只收紧主库等于没收紧。
_sqliteperm_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_sqliteperm_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_sqliteperm_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$work = $argv[2];
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
$bad = array();
$body = ep_probe_extract($src, 'function ep_sqlite_protect_files(');
if ($body === '') {
    $bad[] = 'helper_missing';
} else {
    eval($body);
    $db = $work . '/vhs.db';
    file_put_contents($db, 'x');
    file_put_contents($db . '-wal', 'w');
    file_put_contents($db . '-shm', 's');
    chmod($db, 0644);
    chmod($db . '-wal', 0644);
    chmod($db . '-shm', 0644);
    if (!ep_sqlite_protect_files($db)) $bad[] = 'helper_failed';
    foreach (array('', '-wal', '-shm') as $suffix) {
        if ((fileperms($db . $suffix) & 0777) !== 0600) $bad[] = 'mode' . $suffix;
    }
    // 边车不存在时也必须能收紧主库并返回 true。
    $db2 = $work . '/plain.db';
    file_put_contents($db2, 'x');
    chmod($db2, 0644);
    if (!ep_sqlite_protect_files($db2) || (fileperms($db2) & 0777) !== 0600) $bad[] = 'no_sidecar';
}
if (strpos($src, "'-wal'") === false || strpos($src, "'-shm'") === false) $bad[] = 'sidecar_not_covered';
if (substr_count($src, 'ep_sqlite_protect_files(') < 2) $bad[] = 'not_wired';
if (strpos($src, "'dns.db'") === false) $bad[] = 'dns_not_covered';
printf("sqlite_perms %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _sqliteperm_out="$(php "$_sqliteperm_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/db.lib.php" \
    "$_sqliteperm_tmp" 2>&1)"
  _sqliteperm_rc=$?
  rm -rf -- "$_sqliteperm_tmp"
  if [ "$_sqliteperm_rc" -eq 0 ]; then
    ok "vhs.db 主库与 WAL/SHM 边车权限均收紧为 0600"
  else
    bad "vhs.db 的 WAL/SHM 边车仍可能泄露口令哈希与备份凭据"
    printf '       sqlite_perms_probe_rc=%s %s\n' "$_sqliteperm_rc" "$_sqliteperm_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 SQLite 边车权限校验\n'
fi

# ── phpMyAdmin SSO 令牌必须绑定客户端，不能跨主机重放 ────────────
# 令牌以 HttpOnly Cookie 下发，本身就是一次性凭据：只带 db 与过期时间时，
# 任何拿到它的一方（日志 / 浏览历史 / Referer）在 TTL 内都能换到数据库登录。
# 这里用真实 lib 文件签发并校验：同 IP 必须通过，换 IP 必须拒绝。
PMA_LIB="$ROOT/data/kangle/nodewww/dbadmin_sso_lib.php"
_pma_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_pma_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_pma_tmp/probe.php" <<'PHPEOF'
<?php
define('PMA_SSO_SECRET', str_repeat('k', 64));
define('PMA_SSO_TOKEN_TTL', 120);
include $argv[1];
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$token = pma_sso_sign('db_demo');
$same = pma_sso_verify($token, 'db_demo');
$_SERVER['REMOTE_ADDR'] = '198.51.100.9';
$other = pma_sso_verify($token, 'db_demo');
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$badDb = pma_sso_verify($token, 'db_other');
printf("same=%s other=%s wrongdb=%s\n", var_export($same, true), var_export($other, true), var_export($badDb, true));
exit($same === 'db_demo' && $other === false && $badDb === false ? 0 : 1);
PHPEOF
  _pma_out="$(php "$_pma_tmp/probe.php" "$PMA_LIB" 2>&1)"
  _pma_rc=$?
  if [ "$_pma_rc" -eq 0 ]; then
    ok "phpMyAdmin SSO 令牌绑定客户端且拒绝跨库"
  else
    bad "phpMyAdmin SSO 令牌可被其他主机重放"
    printf '       pma_sso_probe_rc=%s %s\n' "$_pma_rc" "$_pma_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 SSO 令牌绑定验证\n'
fi
[ -z "$_pma_tmp" ] || rm -rf -- "$_pma_tmp"

# ── SSO 交接入口：两端不得各自维护一份「只比主机名」的副本 ─────────
# admin / vhost 的 sso.ctl.php 各有一份 _safeSsoRedirect()，逻辑与已收紧的
# ep_sso_safe_redirect() 漂移：只要 sso_allowed_hosts 里是裸主机名，同机的
# 其他端口（https://panel:8443/）与 HTTPS 页面里的明文地址都会被放行，而这些
# 地址随后会拼上 md5(r.name.sess_key.skey) 登录签名。
_ssoctl_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_ssoctl_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_ssoctl_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$runtime = file_get_contents($argv[1]);
function ep_extract_fn($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
eval(ep_extract_fn($runtime, 'function ep_sso_safe_redirect('));
/* 模拟 admin → 多节点/通信安全码页里配置的受信主机（裸主机名） */
function daocall($m, $a = '', $args = array())
{
    return (isset($args[0]) && $args[0] === 'sso_allowed_hosts') ? 'panel.local' : '';
}
$_SERVER['HTTP_HOST'] = 'panel.local:3312';
$_SERVER['HTTPS'] = 'on';
$cases = array(
    'relative'  => array('?c=webftp', '?c=webftp'),
    'plain'     => array('index.php', 'index.php'),
    'same'      => array('https://panel.local:3312/x', 'https://panel.local:3312/x'),
    'evilhost'  => array('https://evil.example/x', 'index.php'),
    'otherport' => array('https://panel.local:8443/x', 'index.php'),
    'downgrade' => array('http://panel.local:3312/x', 'index.php'),
);
$failed = array();
foreach (array('admin' => $argv[2], 'vhost' => $argv[3]) as $label => $file) {
    $src = file_get_contents($file);
    $body = ep_extract_fn($src, 'private function _safeSsoRedirect(');
    if ($body === '') {
        $failed[] = $label . ':missing';
        continue;
    }
    $body = preg_replace('/^\s*private\s+function/', 'public function', $body, 1);
    $cls = 'SsoProbe' . ucfirst($label);
    eval('class ' . $cls . ' { ' . $body . ' }');
    $obj = new $cls();
    foreach ($cases as $name => $case) {
        $got = $obj->_safeSsoRedirect($case[0]);
        if ($got !== $case[1]) $failed[] = $label . ':' . $name . '=>' . $got;
    }
}
printf("sso_controllers %s\n", $failed ? 'BAD:' . implode(' ', $failed) : 'all_ok');
exit($failed ? 1 : 0);
PHPEOF
  _ssoctl_out="$(php "$_ssoctl_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
    "$ROOT/data/kangle/nodewww/webftp/admin/control/sso.ctl.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/sso.ctl.php" 2>&1)"
  _ssoctl_rc=$?
  if [ "$_ssoctl_rc" -eq 0 ]; then
    ok "admin/vhost SSO 交接入口与共享同源策略一致"
  else
    bad "SSO 交接入口仍可把签名送到别的端口或明文地址"
    printf '       sso_controllers_probe_rc=%s %s\n' "$_ssoctl_rc" "$_ssoctl_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 SSO 交接入口验证\n'
fi
[ -z "$_ssoctl_tmp" ] || rm -rf -- "$_ssoctl_tmp"

# ── 备份互斥锁：无法判定互斥时必须拒绝，不能 fail-open ────────────
# 锁目录创建失败 / 锁文件打不开 / flock 失败时旧实现一律 return true，
# 于是 cron 与手动备份可同时写同一 filesavedir 并互相 purge binlog，
# 直接产出损坏的备份包（而损坏备份被当成可用备份恢复 = 数据丢失）。
BAK_API="$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php"
_bak_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_bak_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_bak_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$start = strpos($src, 'private function acquireLock()');
if ($start === false) exit(2);
$open = strpos($src, '{', $start);
$depth = 0;
$end = -1;
$len = strlen($src);
for ($i = $open; $i < $len; ++$i) {
    if ($src[$i] === '{') ++$depth;
    elseif ($src[$i] === '}' && --$depth === 0) { $end = $i; break; }
}
if ($end < 0) exit(2);
$method = substr($src, $start, $end - $start + 1);
/* 只放宽可见性以便探针直接调用，方法体保持逐字不变。 */
$method = preg_replace('/^\s*private\s+function/', 'public function', $method, 1);
eval('class BakLockProbe { public $kangle_dir = ""; public $lockfp = null; ' . $method . ' }');
$base = $argv[2];
$ok = $base . '/ok';
mkdir($ok, 0700, true);
$a = new BakLockProbe();
$a->kangle_dir = $ok;
$got = $a->acquireLock();
$b = new BakLockProbe();
$b->kangle_dir = $ok;
$busy = $b->acquireLock();
$bad = $base . '/bad';
file_put_contents($bad, 'x');
$c = new BakLockProbe();
$c->kangle_dir = $bad;
$broken = $c->acquireLock();
printf("normal=%s busy=%s broken=%s\n",
    var_export($got, true), var_export($busy, true), var_export($broken, true));
exit($got === true && $busy === false && $broken === false ? 0 : 1);
PHPEOF
  _bak_out="$(php "$_bak_tmp/probe.php" "$BAK_API" "$_bak_tmp" 2>&1)"
  _bak_rc=$?
  if [ "$_bak_rc" -eq 0 ]; then
    ok "备份互斥锁不可用时拒绝运行（不再 fail-open）"
  else
    bad "备份互斥锁获取失败仍放行（并发备份会写坏备份包）"
    printf '       backup_lock_probe_rc=%s %s\n' "$_bak_rc" "$_bak_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过备份互斥锁行为验证\n'
fi
[ -z "$_bak_tmp" ] || rm -rf -- "$_bak_tmp"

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
grep -Fq '$n === false || $n === 0' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && grep -Fq 'while ($woff < $wlen)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && grep -Fq 'if (!$ok || !$flushed || !$closed)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "站点上传按实际写入字节判定成功并补写短写" || bad "站点上传写入失败仍返回 true"
# 文件属性 ACL 的 file 会拼进 doc_root，必须归一化掉 ..；属性表可能被站点用户改写
grep -Fq 'trimdir($file);' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "文件属性路径弹掉 .." || bad "文件属性路径未防穿越"
grep -Fq 'if (!$this->validXmlAttribute($rel))' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && grep -Fq "preg_match('/[\\'\"<>&\\x00-\\x1F\\x7F]/'" "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "ACL 记录同步拒绝 NUL 与 XML 属性字符" || bad "ACL 记录同步未过滤 NUL 或 XML 属性字符"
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
has data/kangle/nodewww/webftp/framework/lib/certpair.php 'chmod($key_tmp, intval($key_mode))' \
  && has data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php 'ep_replace_cert_pair(' \
  && ok "ACME 私钥 0600" || bad "ACME 私钥权限未收紧"
has data/kangle/nodewww/webftp/framework/lib/certpair.php 'chmod($key_tmp, intval($key_mode))' \
  && has data/kangle/nodewww/webftp/api/control/cert.ctl.php 'ep_replace_cert_pair(' \
  && ok "证书上传私钥 0600" || bad "证书上传私钥权限未收紧"
has data/kangle/nodewww/webftp/admin/control/security.ctl.php 'chmod($key_tmp, 0600)' && ok "面板私钥 0600" || bad "面板私钥权限未收紧"
has data/kangle/nodewww/webftp/framework/lib/certpair.php 'chmod($key_tmp, intval($key_mode))' \
  && has data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php 'ep_replace_cert_pair(' \
  && ok "站点 SSL 私钥 0600" || bad "站点 SSL 私钥权限未收紧"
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
has data/kangle/nodewww/webftp/vhost/control/sso.ctl.php 'ep_sso_safe_redirect(' && ok "站点端 SSO 复用共享同源校验" || bad "站点端 SSO 未复用共享同源校验"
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
grep -Fq "daocall('views', 'viewsAddNext'" "$ROOT/data/kangle/nodewww/webftp/admin/control/views.ctl.php" \
  && grep -Fq 'public function viewsAddNext' "$ROOT/data/kangle/nodewww/webftp/framework/dao/views.dao.php" \
  && ok "viewsAdd 由 DAO 单条 SQL 原子分配主键 id（并发不覆盖）" || bad "viewsAdd 仍未原子分配主键 id"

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
grep -Fq 'exit(2)' "$ROOT/kangle/healthcheck.sh" \
  && grep -Fq 'php_check_rc' "$ROOT/kangle/healthcheck.sh" \
  && ok "healthcheck 单进程完成 simplexml 探测与 XML 校验（减少 fork）" \
  || bad "healthcheck 仍每 20s 起两次 PHP 进程"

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
   && grep -Fq 'ep_sqlite_protect_files($dbfile)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/db.lib.php"; then
  ok "vhs.db 与 WAL/SHM 权限收紧 600"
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
# 换行还可注入 zone 指令。writeZoneFile 与 domainAdd/domainDel 必须委托
# 同一份域名白名单（validDomain），不能各自维护一份容易漂移的正则。
zone_guard_body=$(grep -A14 'public function writeZoneFile' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php")
body_has "$zone_guard_body" '$this->validDomain($domain)' \
  && ok "writeZoneFile 委托唯一域名白名单后再拼 zone 路径" \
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
if grep -Fq 'is_link($tmp) ? false : realpath($dir)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
   && grep -Fq '@rename($tmp, $file)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php"; then
  ok "文件编辑走随机临时文件独占创建并原子替换（防预置软链）"
else
  bad "文件编辑临时文件仍可被预置符号链接写穿"
fi
# 只有 tempnam+rename 不够：旧代码在临时文件不可用时回退 target=file + fopen(wb)，
# 仍会先截断原文件。必须失败关闭，且整个 editsave 不再有 use_tmp/目标文件直写分支。
_edit_ctl="$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php"
if grep -Fq 'is_link($tmp) ? false : realpath($dir)' "$_edit_ctl" \
   && grep -Fq '无法创建编辑临时文件' "$_edit_ctl" \
   && grep -Fq '@fopen($tmp' "$_edit_ctl" \
   && ! grep -Fq '$use_tmp' "$_edit_ctl" \
   && ! grep -Fq '@fopen($target' "$_edit_ctl"; then
  ok "在线编辑临时文件不可用时保留原文件"
else
  bad "在线编辑临时文件失败仍回退截断原文件"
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
# 站点私钥落在 doc_root：全局访问表若不明示 deny，https://站点/<domain>.key
# 可被任意访客直读。规则不能只匹配 ssl.key——单域名证书的文件名是
# <domain>.key，与默认 ssl.key 完全不同。
if grep -Fq "path='/.*[.]key[.]*\$'" "$ROOT/data/kangle/etc/config.xml"; then
  ok "全局访问表拒绝 HTTP 直读任意 *.key 私钥（含 Windows 去尾点写法）"
else
  bad "私有密钥仍可被 HTTP 直读（规则只挡 ssl.key）"
fi

# 上面是文本门禁；这里直接取配置中 deny 链的 acl_reg_path 正则，
# 对真实 URL 路径做匹配，验证实际拦截语义（含大小写与子目录），
# 同时确认不会误伤普通静态资源。
_pkey_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_pkey_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_pkey_tmp/probe.php" <<'PHPEOF'
<?php
$src = file_get_contents($argv[1]);
$xml = @simplexml_load_string($src);
$bad = array();
$rules = array();
if ($xml === false) {
    $bad[] = 'config_unparsable';
} else {
    foreach ($xml->xpath("//chain[@action='deny']/acl_reg_path") as $node) {
        $p = (string)$node['path'];
        if ($p !== '') $rules[] = $p;
    }
    if (!$rules) $bad[] = 'no_deny_rule';
}
function ep_key_denied($rules, $path)
{
    foreach ($rules as $re) {
        // kangle 的 acl_reg_path 是裸 PCRE（无分隔符），nc='1' 表示大小写不敏感
        $pattern = '#' . str_replace('#', '\\#', $re) . '#i';
        if (@preg_match($pattern, $path) === 1) return true;
    }
    return false;
}
foreach (array('/ssl.key', '/example.com.key', '/WWW.Example.COM.KEY', '/a/b/c.key') as $p) {
    if (!ep_key_denied($rules, $p)) $bad[] = 'leak:' . $p;
}
foreach (array('/index.php', '/static/app.js', '/key.txt', '/file.key.txt') as $p) {
    if (ep_key_denied($rules, $p)) $bad[] = 'overblock:' . $p;
}
printf("private_key_acl %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _pkey_out="$(php "$_pkey_tmp/probe.php" "$ROOT/data/kangle/etc/config.xml" 2>&1)"
  _pkey_rc=$?
  rm -rf -- "$_pkey_tmp"
  if [ "$_pkey_rc" -eq 0 ]; then
    ok "私钥访问规则实际匹配 <domain>.key / 大小写 / 子目录，且不误伤普通文件"
  else
    bad "私钥访问规则可被 <domain>.key 绕过或误伤普通文件"
    printf '       private_key_probe_rc=%s %s\n' "$_pkey_rc" "$_pkey_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过私钥访问规则语义验证\n'
fi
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
has data/kangle/nodewww/webftp/framework/runtime.php "header_remove('X-Powered-By')" \
  && has data/kangle/nodewww/webftp/framework/runtime.php "session.sid_length" \
  && has data/kangle/nodewww/webftp/framework/runtime.php "session.sid_bits_per_character" \
  && ok "runtime 隐藏 X-Powered-By 并强化会话 ID 熵" || bad "runtime 缺少 X-Powered-By 隐藏或会话 ID 熵加固"
has data/kangle/nodewww/webftp/framework/runtime.php "X-Robots-Tag: noindex, nofollow, noarchive" \
  && ok "runtime 下发 X-Robots-Tag 禁止管理面板被搜索引擎收录" || bad "runtime 缺少 X-Robots-Tag"

# ── 登录防暴破（IP 落盘节流，防丢 Cookie 绕过）────────────
for pat in 'ep_login_guard_check' 'ep_login_guard_fail' 'ep_login_guard_clear' 'LOCK_EX' 'REMOTE_ADDR' 'sha1($scope'; do
  has data/kangle/nodewww/webftp/framework/login_guard.php "$pat" \
    && ok "登录节流含: $pat" || bad "登录节流缺: $pat"
done
has data/kangle/nodewww/webftp/admin/control/session.ctl.php "ep_login_guard_check('admin')" \
  && ok "管理端接入 IP 节流" || bad "管理端未接入 IP 节流"
has data/kangle/nodewww/webftp/vhost/control/session.ctl.php "ep_login_guard_check('vhost')" \
  && ok "用户端接入 IP 节流" || bad "用户端未接入 IP 节流"

# 全局 mark_replace_ip 会把访客提交的 X-Real-Ip 原样变成 REMOTE_ADDR，
# 而登录节流正按 REMOTE_ADDR 分桶：每次换一个伪造 IP 就得到全新的 15 次额度。
# 这里执行真实 login_guard 计数；仅当配置里仍有全局 replace_ip 时模拟内核的
# 头覆盖行为。修复后伪造头不得影响 REMOTE_ADDR，锁定必须继续生效。
_remote_guard_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_remote_guard_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_remote_guard_tmp/probe.php" <<'PHPEOF'
<?php
$GLOBALS['safe_dir'] = $argv[1] . '/';
require $argv[2];
$xml = @simplexml_load_string(file_get_contents($argv[3]));
$bad = array();
if ($xml === false) {
    $bad[] = 'config_unparsable';
    $trust = false;
} else {
    $nodes = $xml->xpath("//request/table[@name='BEGIN']/chain/mark_replace_ip");
    $trust = is_array($nodes) && count($nodes) > 0;
}
$scope = 'remote_addr_spoof_probe';
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
for ($i = 0; $i < 15; ++$i) ep_login_guard_fail($scope);
if (ep_login_guard_check($scope) <= 0) $bad[] = 'guard_not_blocking';
if ($trust) $_SERVER['REMOTE_ADDR'] = '198.51.100.77';
if (ep_login_guard_check($scope) === 0) $bad[] = 'x_real_ip_bypass';
ep_login_guard_clear($scope);
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
ep_login_guard_clear($scope);
foreach ((array) glob($argv[1] . '/login_guard/*') as $f) @unlink($f);
@rmdir($argv[1] . '/login_guard');
printf("remote_addr_guard %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _remote_guard_out="$(php "$_remote_guard_tmp/probe.php" \
    "$_remote_guard_tmp" \
    "$ROOT/data/kangle/nodewww/webftp/framework/login_guard.php" \
    "$ROOT/data/kangle/etc/config.xml" 2>&1)"
  _remote_guard_rc=$?
  rm -rf -- "$_remote_guard_tmp"
  if [ "$_remote_guard_rc" -eq 0 ]; then
    ok "默认配置不信任 X-Real-Ip，登录锁定不能被换 IP 绕过"
  else
    bad "全局 X-Real-Ip 还原可绕过登录失败锁定"
    printf '       remote_addr_guard_rc=%s %s\n' "$_remote_guard_rc" "$_remote_guard_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 X-Real-Ip 登录节流探针\n'
fi
# 合法反代能力仍由站点在自己的 vhost BEGIN 域内显式开启，不走全局信任。
if grep -Fq 'new Access($vh' "$ROOT/data/kangle/nodewww/webftp/framework/api/realip.api.php" \
   && grep -Fq "'request'" "$ROOT/data/kangle/nodewww/webftp/framework/api/realip.api.php" \
   && grep -Fq 'mark_replace_ip' "$ROOT/data/kangle/nodewww/webftp/framework/api/realip.api.php"; then
  ok "站点级真实 IP 还原仍限定在自身 vhost"
else
  bad "移除全局信任时误删站点级真实 IP 功能"
fi

for pat in "ep_login_guard_check('vhost')" "ep_login_guard_fail('vhost')" "ep_login_guard_clear('vhost')" 'login_guard.php'; do
  has data/kangle/nodewww/webftp/api/control/da.ctl.php "$pat" \
    && ok "DA API 登录含: $pat" || bad "DA API 登录缺: $pat"
done
# DA API 除 CMD_LOGIN 外的写操作必须经显式 API 客户端守卫后鉴权。
# 不能只认方法内的 checkAuth()：新链路同时要求 POST + 自定义头，防止浏览器
# 自动附带缓存的 Basic 凭据时被普通跨站表单借用。
_da_ctl="$ROOT/data/kangle/nodewww/webftp/api/control/da.ctl.php"
_da_require_api="$(awk '/private function requireApiClient\(\)/,/private function checkWriteAuth\(\)/' "$_da_ctl")"
_da_write_auth="$(awk '/private function checkWriteAuth\(\)/,/private function checkAuth\(\)/' "$_da_ctl")"
for fn in CMD_API_MODIFY_USER CMD_API_MANAGE_RESELLER_PACKAGES CMD_ACCOUNT_RESELLER; do
  _da_fn="$(awk "/public function $fn\\(/,/^[[:space:]]*}/" "$_da_ctl")"
  if body_has "$_da_fn" '$this->checkWriteAuth();' \
     && body_has "$_da_write_auth" '$this->requireApiClient();' \
     && body_has "$_da_write_auth" '$this->checkAuth();' \
     && body_has "$_da_require_api" '$this->require_post();' \
     && body_has "$_da_require_api" "HTTP_X_EP_DA_API"; then
    ok "$fn 经显式 API 客户端守卫鉴权"
  else
    bad "$fn 缺少完整的写请求鉴权链"
  fi
done
if grep -Fq "ep_request_str('username', '', \$_POST, false)" "$ROOT/data/kangle/nodewww/webftp/api/control/da.ctl.php" \
   && grep -Fq "ep_request_str('package', '', \$_POST)" "$ROOT/data/kangle/nodewww/webftp/api/control/da.ctl.php" \
   && ! grep -Fq "intval(ep_request_str('package'))" "$ROOT/data/kangle/nodewww/webftp/api/control/da.ctl.php"; then
  ok "DA API 关键参数标量校验且不把产品名转整数"
else
  bad "DA API 关键参数未做标量校验或产品名被 intval 截断"
fi
# $_REQUEST 同时合并 URL 查询串与 POST 正文。只加 require_post 仍不够：
# POST 请求缺少同名字段时会继续读 URL 中的密码，必须显式限定 $_POST。
_da_login="$(awk '/public function CMD_LOGIN\(\)/,/public function CMD_API_MANAGE_USER_PACKAGES\(\)/' "$_da_ctl")"
_da_account="$(awk '/public function CMD_API_ACCOUNT_USER\(\)/,/public function CMD_API_USER_PASSWD\(\)/' "$_da_ctl")"
_da_passwd="$(awk '/public function CMD_API_USER_PASSWD\(\)/,/public function CMD_API_SELECT_USERS\(\)/' "$_da_ctl")"
if body_has "$_da_login" '$this->requireApiClient();' \
   && body_has "$_da_login" "ep_request_str('username', '', \$_POST, false)" \
   && body_has "$_da_login" "ep_request_str('password', '', \$_POST, false)" \
   && body_has "$_da_account" '$this->checkWriteAuth();' \
   && body_has "$_da_account" '$arr = $_POST;' \
   && body_has "$_da_account" "ep_request_str('package', '', \$_POST)" \
   && body_has "$_da_account" "ep_request_str('quota', '', \$_POST)" \
   && body_has "$_da_account" "ep_request_str('username', '', \$_POST)" \
   && body_has "$_da_account" "ep_request_str('domain', '', \$_POST)" \
   && body_has "$_da_passwd" '$this->checkWriteAuth();' \
   && body_has "$_da_passwd" "ep_request_str('username', '', \$_POST)" \
   && body_has "$_da_passwd" "ep_request_str('passwd', '', \$_POST, false)"; then
  ok "DA 登录、建站和改密凭据仅接受 POST 请求体"
else
  bad "DA 登录、建站或改密仍可从 URL/GET 读取凭据"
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

# ── 管理员模拟登录：跨站 GET 不得改写会话中的站点角色 ──────────────
# SameSite=Strict 不能覆盖同站跨源场景（租户站点与面板位于同一可注册域名下）。
# impLogin() 是会话授权操作，必须自身强制 POST，再由中央 CSRF 守卫校验令牌。
_implogin_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_implogin_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_implogin_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
class EpProbeExit extends Exception {}
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
function ep_request_str($key, $default = '')
{
    return isset($_REQUEST[$key]) && is_scalar($_REQUEST[$key]) ? trim(strval($_REQUEST[$key])) : $default;
}
function registerRole($role, $user)
{
    $GLOBALS['registered'][] = array($role, $user);
}
$control = file_get_contents($argv[1]);
$vhost = file_get_contents($argv[2]);
$requirePost = ep_probe_extract($control, 'protected function require_post(');
$impLogin = ep_probe_extract($vhost, 'public function impLogin(');
if ($requirePost === '' || $impLogin === '') {
    fwrite(STDERR, "imp_login probe_error:method_missing\n");
    exit(2);
}
$requirePost = str_replace('protected function require_post(', 'public function require_post(', $requirePost);
$code = str_replace('exit(', 'ep_probe_exit(', $requirePost . "\n" . $impLogin);
eval('class EpImpersonationProbe { ' . $code . ' }');
function ep_impersonation_request($method)
{
    $GLOBALS['registered'] = array();
    $_REQUEST = array('name' => 'tenant-a');
    $_SERVER['REQUEST_METHOD'] = $method;
    $message = '';
    try {
        $probe = new EpImpersonationProbe();
        $probe->impLogin();
    } catch (EpProbeExit $e) {
        $message = $e->getMessage();
    }
    return array($message, $GLOBALS['registered']);
}
$bad = array();
$get = ep_impersonation_request('GET');
if ($get[1] !== array()) $bad[] = 'get_changed_role';
if (strpos($get[0], 'POST') === false) $bad[] = 'get_not_rejected';
$post = ep_impersonation_request('POST');
if ($post[1] !== array(array('vhost', 'tenant-a'))) $bad[] = 'post_not_registered';
printf("imp_login %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _implogin_out="$(php "$_implogin_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/control.php" \
    "$ROOT/data/kangle/nodewww/webftp/admin/control/vhost.ctl.php" 2>&1)"
  _implogin_rc=$?
  rm -rf -- "$_implogin_tmp"
  if [ "$_implogin_rc" -eq 0 ]; then
    ok "管理员模拟登录拒绝 GET 改写角色，POST 正常授权"
  else
    bad "管理员模拟登录可经 GET 改写会话角色（同站跨源 CSRF）"
    printf '       imp_login_probe_rc=%s %s\n' "$_implogin_rc" "$_implogin_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过管理员模拟登录方法级回归\n'
fi
_implogin_ui_ok=1
for f in vhostproduct/listVhost.html vhostproduct/showVhost.html flow/sort.html; do
  if ! grep -Fq 'data-ep-post="?c=vhost&amp;a=impLogin&amp;name=' \
       "$ROOT/data/kangle/nodewww/webftp/admin/view/default/$f" \
     || grep -Eq "href=['\"][^'\"]*a=impLogin" "$ROOT/data/kangle/nodewww/webftp/admin/view/default/$f"; then
    _implogin_ui_ok=0
  fi
done
if [ "$_implogin_ui_ok" -eq 1 ]; then
  ok "三个管理员模拟登录入口均通过带 CSRF 的 POST 提交"
else
  bad "仍有管理员模拟登录入口通过 GET 链接切换角色"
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
has data/kangle/nodewww/webftp/framework/runtime.php 'payment=(), usb=()' \
  && ok "Permissions-Policy 扩展禁用支付/USB 等敏感能力" || bad "Permissions-Policy 未扩展禁用支付/USB"
has data/kangle/nodewww/webftp/framework/runtime.php 'interest-cohort=()' \
  && ok "Permissions-Policy 扩展禁用兴趣话题追踪" || bad "Permissions-Policy 未禁用兴趣话题追踪"
has data/kangle/nodewww/webftp/framework/runtime.php 'Cross-Origin-Opener-Policy: same-origin-allow-popups' \
  && ok "面板下发 Cross-Origin-Opener-Policy 防跨源窗口劫持" || bad "面板缺少 Cross-Origin-Opener-Policy"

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
# 协议相对 //host 与反斜杠绕过的拒绝逻辑集中在共享函数里，两端只允许委托调用；
# 若某端自己又写一份副本，就会再次出现「一端收紧、另一端漂移」的问题。
if grep -Fq 'ep_sso_safe_redirect(' "$ROOT/data/kangle/nodewww/webftp/admin/control/sso.ctl.php" \
   && grep -Fq "preg_match('#^/(?!/)#', \$url)" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"; then
  ok "SSO 拒绝协议相对 // 跳转"
else
  bad "SSO 未拒绝协议相对 // 跳转"
fi
if grep -Fq 'ep_sso_safe_redirect(' "$ROOT/data/kangle/nodewww/webftp/admin/control/sso.ctl.php" \
   && grep -Fq "strpos(\$url, '\\\\') !== false" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"; then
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
PMA_CONFIG="$ROOT/data/kangle/nodewww/dbadmin/mysql/config.inc.php"
if grep -Fq 'http_response_code(500)' "$PMA_CONFIG" \
   && grep -Fq 'LOCK_EX' "$PMA_CONFIG" \
   && grep -Fq 'fileperms($pmaSecretFile)' "$PMA_CONFIG" \
   && ! grep -Fq 'EasyPanelDockerKanglePmaSecret32' "$PMA_CONFIG" \
   && ! grep -Fq "md5(uniqid('pma'" "$PMA_CONFIG"; then
  ok "phpMyAdmin 不再回退公开或可预测的 blowfish 密钥"
else
  bad "phpMyAdmin 密钥生成/持久化失败仍回退公开弱密钥"
fi
grep -Fq "ep_http_target(\$arr['url'], true)" "$ROOT/data/kangle/nodewww/webftp/vhost/control/shell.ctl.php" \
  && grep -Fq "ep_is_public_https_url(isset(\$appinfo['url'])" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php" \
  && ok "站点下载校验地址，应用安装强制 HTTPS" || bad "仍有下载入口未校验地址"
# 应用包若仍交给 webapp.so，它会在校验后自行做第二次 DNS 解析。
grep -Fq "name='safe_download'" "$ROOT/data/kangle/webadmin/webapp.whm" \
  && grep -Fq 'safe_webapp.php' "$ROOT/data/kangle/webadmin/webapp.whm" \
  && ! grep -Fq "<call name='download' extend='webapp'>" "$ROOT/data/kangle/webadmin/webapp.whm" \
  && grep -Fq "base64_encode(\$appinfo['url'])" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php" \
  && ok "应用包由节点钉址下载器获取，不再进入原生二次 DNS" \
  || bad "应用包仍进入 webapp.so，存在 DNS 重绑定窗口"
grep -Fq "new WhmCall('shell.whm', 'query')" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php" \
  && grep -Fq "\$_SESSION['webapp_download']" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php" \
  && ok "应用下载进度绑定当前站点 WHM 会话" || bad "应用下载进度仍查询原生全局 map"
# 公网 A + 私网 AAAA 混合解析必须整体拒绝：AAAA 查询不能被「A 为空」挡住，
# 且所有解析结果统一走 ep_url_ips_are_public() 判定。
grep -Fq 'function ep_url_ips_are_public' "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && grep -Fq "dns_get_record(\$host, DNS_AAAA)" "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
  && grep -Fq '$public_only && !ep_url_ips_are_public($ips)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" \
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

# ── 站点远程下载不得经重定向进入内网 ─────────────────────
# 真实节点命令是 shell.whm 里的 curl：resolve 钉住已校验 IP，且不跟随 30x。
# 探针直接提取该 XML 命令并替换占位符执行：本地源站扮演「已经通过首跳公网
# 校验的下载地址」，再 302 到另一个本地端口上的内部秘密。修复后必须在跳转前
# 终止；同一命令请求无跳转的普通文件仍须成功。
_wget_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_wget_tmp" ] && command -v python3 >/dev/null 2>&1 \
   && [ -x "$ROOT/data/kangle/bin/curl" ]; then
  cat > "$_wget_tmp/probe.py" <<'PYEOF'
import os
import shlex
import subprocess
import sys
import threading
import xml.etree.ElementTree as ET
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

whm_file, kangle_home, tmpdir = sys.argv[1:4]
SECRET = b'INTERNAL-SERVICE-SECRET'
PUBLIC = b'PUBLIC-DOWNLOAD-OK'

class InternalHandler(BaseHTTPRequestHandler):
    def do_GET(self):
        self.server.hits += 1
        self.send_response(200)
        self.send_header('Content-Length', str(len(SECRET)))
        self.end_headers()
        self.wfile.write(SECRET)
    def log_message(self, *args):
        pass

class SourceHandler(BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path == '/redirect':
            self.send_response(302)
            self.send_header('Location', self.server.redirect_to)
            self.send_header('Content-Length', '0')
            self.end_headers()
            return
        if self.path == '/direct':
            self.send_response(200)
            self.send_header('Content-Length', str(len(PUBLIC)))
            self.end_headers()
            self.wfile.write(PUBLIC)
            return
        self.send_response(404)
        self.send_header('Content-Length', '0')
        self.end_headers()
    def log_message(self, *args):
        pass

internal = ThreadingHTTPServer(('127.0.0.1', 0), InternalHandler)
internal.hits = 0
source = ThreadingHTTPServer(('127.0.0.1', 0), SourceHandler)
source.redirect_to = 'http://127.0.0.1:%d/internal' % internal.server_port
threads = []
for server in (internal, source):
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    threads.append(thread)

xml_root = ET.parse(whm_file).getroot()
command = None
for extend in xml_root.findall('extend'):
    if extend.attrib.get('name') == 'wget':
        command = extend.find('commands/command').text.strip()
        break
if command is None:
    print('site_wget_redirect PROBE_ERROR: wget extend missing')
    sys.exit(2)

env = os.environ.copy()
for key in list(env):
    if key.lower().endswith('_proxy'):
        env.pop(key, None)
env['NO_PROXY'] = '*'

def run_template(url, output):
    rendered = command
    replacements = {
        '${kangle_home}': kangle_home,
        '${exe}': '',
        '${url:ext_arg}': '',
        '${url:resolve}': '127.0.0.1:%d:127.0.0.1' % source.server_port,
        '${url:url}': url,
        '${vhfile:$file}': str(output),
    }
    for needle, value in replacements.items():
        rendered = rendered.replace(needle, value)
    try:
        result = subprocess.run(shlex.split(rendered), stdout=subprocess.PIPE,
                                stderr=subprocess.PIPE, env=env, timeout=15)
        body = output.read_bytes() if output.exists() else b''
        return result.returncode, body
    except subprocess.TimeoutExpired:
        return 124, b''

base = 'http://127.0.0.1:%d' % source.server_port
redirect_rc, redirect_body = run_template(base + '/redirect', Path(tmpdir) / 'redirect.out')
direct_rc, direct_body = run_template(base + '/direct', Path(tmpdir) / 'direct.out')
internal.shutdown()
source.shutdown()
for server in (internal, source):
    server.server_close()

bad = []
if internal.hits != 0 or SECRET in redirect_body:
    bad.append('redirect_reached_internal')
if direct_rc != 0 or direct_body != PUBLIC:
    bad.append('direct_download_broken')
print('site_wget_redirect %s redirect_rc=%s internal_hits=%d secret_written=%s direct_rc=%s' % (
    'BAD:' + ','.join(bad) if bad else 'all_ok', redirect_rc, internal.hits,
    'yes' if SECRET in redirect_body else 'no', direct_rc))
sys.exit(1 if bad else 0)
PYEOF
  _wget_out="$(python3 "$_wget_tmp/probe.py" \
    "$ROOT/data/kangle/webadmin/shell.whm" "$ROOT/data/kangle" "$_wget_tmp" 2>&1)"
  _wget_rc=$?
  rm -rf -- "$_wget_tmp"
  if [ "$_wget_rc" -eq 0 ]; then
    ok "站点下载钉住已校验 IP 并拒绝重定向进入内网，普通下载不受影响"
  else
    bad "站点下载可跟随重定向或二次解析进入内网服务"
    printf '       site_wget_redirect_probe_rc=%s %s\n' "$_wget_rc" "$_wget_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3 或节点 curl，跳过钉址/重定向 SSRF 行为验证\n'
fi

# ── 站点远程下载 URL 不得成为节点 shell 命令片段 ─────────────
# FILTER_VALIDATE_URL 与公网 IP 校验只判断 URL/网段，都会放行 ; > $() 反引号。
# shell.whm 又把 ${url:url} 无引号替换进命令，站点用户因此可在 runas=user 下
# 注入额外 shell 命令。探针加载真实控制器，只有控制器放行时才执行真实 XML
# 命令模板；引号逃逸与恶意文件名必须到不了节点，URL 分隔符即使进入 XML 也只能
# 是字面参数，正常查询串仍须原样作为一个 argv 传给 wget。
_wget_shell_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_wget_shell_tmp" ] && command -v php >/dev/null 2>&1 \
   && command -v python3 >/dev/null 2>&1; then
  cat > "$_wget_shell_tmp/controller_probe.php" <<'PHPEOF'
<?php
$url = $argv[1];
$capture = $argv[2];
$filename = isset($argv[4]) ? $argv[4] : 'download.bin';
$_REQUEST = array('url' => $url, 'filename' => $filename, 'dir' => '/downloads');
function needRole($role) {}
function ep_session_release_lock() { return true; }
function getRole($role) { return 'probe-vhost'; }
function ep_request_str($key, $default = '', $source = null, $filter = true)
{
    $source = is_array($source) ? $source : $_REQUEST;
    return isset($source[$key]) && is_scalar($source[$key]) ? strval($source[$key]) : $default;
}
function filterParam($value, $type = 'param')
{
    $value = trim(strval($value));
    if ($type === 'url') return filter_var($value, FILTER_VALIDATE_URL) ? $value : '';
    if ($type === 'dir' || $type === 'path') {
        // 与 runtime.php 的路径白名单一致；本探针不涉及 .. 段，穿越由控制器另行检查。
        return preg_match('/^[\\/\p{L}\p{N} ._+\-@%(),=\[\]{}!]+$/u', $value) ? $value : '';
    }
    return $value;
}
require $argv[3] . '/framework/lib/urlguard.php';
class Control
{
    public function require_post() {}
    public function assign($key, $value) {}
    public function display($template) {}
}
class ProbeWhmResult
{
    public function getCode() { return 0; }
    public function get($key) { return 'probe-session'; }
}
function apicall($module, $method, $args)
{
    file_put_contents($GLOBALS['capture'], json_encode($args[2]));
    return new ProbeWhmResult();
}
$GLOBALS['capture'] = $capture;
require $argv[3] . '/vhost/control/shell.ctl.php';
$ctl = new ShellControl();
$ctl->wget();
PHPEOF
  cat > "$_wget_shell_tmp/probe.py" <<'PYEOF'
import json
import os
from pathlib import Path
import subprocess
import sys
import xml.etree.ElementTree as ET

php_probe, whm_file, tmpdir = sys.argv[1:4]
# controller_probe.php 的第三个参数是真实 webftp 根，由 shell 调用方传入本环境变量。
webftp = os.environ['NP_PROBE_WEBFTP']
tmp = Path(tmpdir)
fake_home = tmp / 'fake-kangle'
(fake_home / 'bin').mkdir(parents=True)
fake_curl = fake_home / 'bin' / 'curl'
fake_curl.write_text('#!/bin/sh\nprintf "%s\\n" "$@" > "$NP_PROBE_ARGS"\n')
fake_curl.chmod(0o700)

xml_root = ET.parse(whm_file).getroot()
command = None
for extend in xml_root.findall('extend'):
    if extend.attrib.get('name') == 'wget':
        command = extend.find('commands/command').text.strip()
        break
if command is None:
    print('site_wget_shell PROBE_ERROR: wget extend missing')
    sys.exit(2)

injected_url = tmp / 'injected-by-url'
injected_quote = tmp / 'injected-by-quote'
injected_file = tmp / 'injected-by-filename'
malicious = 'http://8.8.8.8/;>' + str(injected_url) + ';#'
quote_escape = "http://8.8.8.8/';>" + str(injected_quote) + ";#"
filename_attack = 'download;>' + injected_file.name + ';#'
benign = 'http://8.8.8.8/download?q=1&x=2'
cases = (
    ('separator', malicious, 'download.bin'),
    ('quote_escape', quote_escape, 'download.bin'),
    ('filename', benign, filename_attack),
    ('benign', benign, 'download.bin'),
)
results = {}
for label, url, filename in cases:
    capture = tmp / (label + '.json')
    args_file = tmp / (label + '.args')
    proc = subprocess.run(['php', php_probe, url, str(capture), webftp, filename],
                          stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=10)
    if proc.returncode != 0:
        print('site_wget_shell PROBE_ERROR: controller rc=%d %s' % (
            proc.returncode, proc.stderr.decode('utf-8', 'replace')))
        sys.exit(2)
    forwarded = capture.exists()
    run_rc = None
    if forwarded:
        # 确认捕获的是结构化参数，而不是探针意外写出的其它内容。
        attr = json.loads(capture.read_text())
        if (attr.get('url') != url or attr.get('file') != '/downloads/' + filename
                or attr.get('resolve') != '8.8.8.8:80:8.8.8.8'):
            print('site_wget_shell PROBE_ERROR: captured arguments or pinned target mismatch')
            sys.exit(2)
        rendered = command
        replacements = {
            '${kangle_home}': str(fake_home),
            '${exe}': '',
            '${url:ext_arg}': '',
            '${url:resolve}': attr['resolve'],
            '${url:url}': url,
            '${vhfile:$file}': '/downloads/' + filename,
        }
        for needle, value in replacements.items():
            rendered = rendered.replace(needle, value)
        env = os.environ.copy()
        env['NP_PROBE_ARGS'] = str(args_file)
        run = subprocess.run(rendered, shell=True, executable='/bin/sh', env=env, cwd=str(tmp),
                             stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=10)
        run_rc = run.returncode
    results[label] = (forwarded, run_rc, args_file)

bad = []
sep_forwarded, _, _ = results['separator']
quote_forwarded, _, _ = results['quote_escape']
file_forwarded, _, _ = results['filename']
ben_forwarded, ben_rc, ben_args = results['benign']
if injected_url.exists() or injected_quote.exists():
    bad.append('shell_command_injected')
if quote_forwarded:
    bad.append('quote_escape_forwarded')
if file_forwarded or injected_file.exists():
    bad.append('filename_shell_injected')
if not ben_forwarded or ben_rc != 0:
    bad.append('normal_download_rejected')
else:
    argv = ben_args.read_text().splitlines() if ben_args.exists() else []
    if (benign not in argv or '--max-redirs' not in argv
            or '8.8.8.8:80:8.8.8.8' not in argv):
        bad.append('normal_download_argv_changed')
print('site_wget_shell %s separator_forwarded=%s url_injected=%s quote_forwarded=%s filename_forwarded=%s file_injected=%s benign_rc=%s' % (
    'BAD:' + ','.join(bad) if bad else 'all_ok',
    'yes' if sep_forwarded else 'no', 'yes' if injected_url.exists() or injected_quote.exists() else 'no',
    'yes' if quote_forwarded else 'no', 'yes' if file_forwarded else 'no',
    'yes' if injected_file.exists() else 'no', str(ben_rc)))
sys.exit(1 if bad else 0)
PYEOF
  _wget_shell_out="$(NP_PROBE_WEBFTP="$ROOT/data/kangle/nodewww/webftp" \
    python3 "$_wget_shell_tmp/probe.py" "$_wget_shell_tmp/controller_probe.php" \
    "$ROOT/data/kangle/webadmin/shell.whm" "$_wget_shell_tmp" 2>&1)"
  _wget_shell_rc=$?
  rm -rf -- "$_wget_shell_tmp"
  if [ "$_wget_shell_rc" -eq 0 ]; then
    ok "站点下载拒绝 URL shell 注入，正常参数与钉址结果保持完整"
  else
    bad "站点下载的 URL 可注入节点 shell 命令"
    printf '       site_wget_shell_probe_rc=%s %s\n' "$_wget_shell_rc" "$_wget_shell_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php/python3，跳过站点 wget 命令注入行为验证\n'
fi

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
# 最终启动门禁必须拒绝公开默认/不可读口令，同时不妨碍已有自定义口令。
_entry_guard_block="$(awk '/^# 启动前管理口令最终确认/{f=1} /^# 同步更新 NextPanel 节点配置文件/{f=0} f{print}' "$ENTRY")"
_entry_guard_probe() {
  local candidate="$1"
  eval "$(awk '/^current_panel_admin_password\(\)/{f=0} /^panel_admin_password_is_weak\(\)/{f=1} f{print}' "$ENTRY")"
  current_panel_admin_password() { printf '%s' "$candidate"; }
  warn() { :; }
  eval "$_entry_guard_block"
}
( _entry_guard_probe 'kangle' ) >/dev/null 2>&1
_entry_weak_rc=$?
( _entry_guard_probe 'custom-strong-password' ) >/dev/null 2>&1
_entry_strong_rc=$?
if [ "$_entry_weak_rc" -ne 0 ] && [ "$_entry_strong_rc" -eq 0 ] \
   && body_has "$_entry_guard_block" 'exit 1'; then
  ok "3311 最终口令为公开默认值时拒绝启动"
else
  bad "3311 随机口令或注入失败仍可能以公开默认口令启动"
fi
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

# ── 站点计划任务 cmd 网址必须限定公网 http(s)（防 file:// 读文件 / SSRF） ──
# cron 模板把 cmd 标为「网址」，sync() 直接拼成 kangle cron XML 的
# <command>$wget <cmd></command>，由 kangle 以节点服务账号拉取并把响应追加到
# 站点 doc_root/logs/cron.log。cmd 只校验 is_scalar，没有 shell.ctl.php /
# webapp.ctl.php 已有的协议+公网校验：租户填 file:///etc/shadow 即可读节点任意
# 文件，填 http://169.254.169.254/ 或 http://127.0.0.1:3312/ 即可 SSRF 云元数据
# / 面板 / 内部服务，响应落回自己可读的 cron.log。探针执行真实 add()→sync()：
# 危险 URL 不得入库、不得渲染进 <command>；sync() 还须跳过库中残留的脏数据；
# 合法公网 URL（IP 字面量，离线可判定）必须仍可用，避免过度拦截。
_cronurl_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_cronurl_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_cronurl_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
require_once $argv[2];
$src = file_get_contents($argv[1]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
$bad = array();
$methods = array();
foreach (array('public function add(', 'public function sync(',
               'private function validCronField(', 'private function getFilename(',
               'private function unlinkCronFile(') as $sig) {
    $body = ep_probe_extract($src, $sig);
    if ($body === '') { printf("cron_cmd_url BAD:%s_missing\n", trim($sig)); exit(1); }
    $body = preg_replace('/^\s*private\s+function/', 'public function', $body, 1);
    $methods[] = $body;
}
eval('class CronCmdProbe { ' . implode("\n", $methods) . ' }');

// 自检 urlguard 语义（离线、IP 字面量，不依赖 DNS）：危险必须拒绝、公网必须放行。
$guard = array(
    'file:///etc/passwd' => false,
    'http://127.0.0.1/' => false,
    'http://169.254.169.254/latest/meta-data/' => false,
    'http://10.0.0.1/internal' => false,
    'gopher://127.0.0.1:6379/' => false,
    'https://93.184.216.34/cron.php' => true,
);
foreach ($guard as $u => $expect) {
    if (ep_is_public_http_url($u) !== $expect) {
        $bad[] = 'guard_semantics_drift:' . $u;
    }
}

$base = sys_get_temp_dir() . '/ep_cronurl_probe_' . getmypid();
$GLOBALS['doc_root'] = $base . '/docroot';
$GLOBALS['safe_dir'] = $base . '/safe/';
@mkdir($GLOBALS['doc_root'], 0777, true);
@mkdir($GLOBALS['safe_dir'] . 'cron.d', 0777, true);

function cron_xml_path() { return $GLOBALS['safe_dir'] . 'cron.d/cron_demo.xml'; }
function cron_reset() { $GLOBALS['cron_store'] = array(); @unlink(cron_xml_path()); }
function cron_xml_has($needle) {
    $f = cron_xml_path();
    return is_file($f) && strpos(file_get_contents($f), $needle) !== false;
}
function daocall($name, $method, $args)
{
    if ($name === 'vhost' && $method === 'getVhost') {
        return array('name' => 'demo', 'cron' => 5, 'uid' => 1000, 'gid' => 1000,
                     'doc_root' => $GLOBALS['doc_root']);
    }
    if ($name === 'cron' && $method === 'add') {
        $row = $args[1];
        $row['id'] = count($GLOBALS['cron_store']) + 1;
        $row['cmd_type'] = 0;
        $GLOBALS['cron_store'][] = $row;
        return true;
    }
    if ($name === 'cron' && $method === 'get') {
        return $GLOBALS['cron_store'];
    }
    if ($name === 'cron' && ($method === 'del' || $method === 'delAll')) return true;
    return false;
}
function apicall($name, $method, $args)
{
    if ($name === 'utils' && $method === 'xmlencode') {
        return htmlspecialchars(strval($args[0]), ENT_QUOTES);
    }
    return null;
}
function is_win() { return false; }
function ep_php_cli_binary() { return '/usr/bin/php'; }
function change_to_user($u, $g) {}
function change_to_super() {}
function setLastError($m) {}

function cron_try_add($cmd)
{
    cron_reset();
    $p = new CronCmdProbe();
    return $p->add('demo', array('t' => '* * * * *', 'cmd' => $cmd));
}

// ① 危险 URL 不得被 add() 接受，更不得渲染进 kangle cron 的 <command> sink。
$dangerous = array(
    'file:///etc/passwd' => 'file_url',
    'http://127.0.0.1/' => 'loopback_url',
    'http://169.254.169.254/latest/meta-data/' => 'metadata_url',
    'http://10.0.0.1/internal' => 'private_ip_url',
    'gopher://127.0.0.1:6379/' => 'gopher_url',
);
foreach ($dangerous as $url => $tag) {
    $ret = cron_try_add($url);
    if ($ret || cron_xml_has($url)) {
        $bad[] = $tag . '_accepted' . (cron_xml_has($url) ? '_in_xml' : '');
    }
}

// ② sync() 必须跳过库中残留的危险 cmd（修复上线前写入的脏数据），不得渲染。
cron_reset();
$GLOBALS['cron_store'][] = array('id' => 99, 'cmd_type' => 0,
    'min' => '*', 'hour' => '*', 'day' => '*', 'month' => '*', 'mday' => '*',
    'cmd' => 'file:///etc/shadow');
$p = new CronCmdProbe();
$p->sync('demo');
if (cron_xml_has('file:///etc/shadow')) $bad[] = 'sync_renders_legacy_bad_cmd';

// ③ 合法公网 URL 必须仍能保存并渲染（不能因修复过度拦截正常计划任务）。
$legit = 'https://93.184.216.34/cron.php';
$ret = cron_try_add($legit);
if (!$ret || !cron_xml_has($legit)) $bad[] = 'legit_public_url_blocked';
if (!cron_xml_has('safe_cron.php')) $bad[] = 'runtime_pinning_fetcher_missing';
if (cron_xml_has('/bin/wget')) $bad[] = 'unpinned_wget_still_rendered';

printf("cron_cmd_url %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _cronurl_out="$(php "$_cronurl_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/urlguard.php" 2>&1)"
  _cronurl_rc=$?
  rm -rf -- "$_cronurl_tmp"
  if [ "$_cronurl_rc" -eq 0 ]; then
    ok "计划任务 cmd 网址限定公网 http(s)，危险 URL 不入库不渲染"
  else
    bad "计划任务 cmd 仍接受 file:// 等危险 URL 并写进 kangle 执行 sink"
    printf '       cron_cmd_url_probe_rc=%s %s\n' "$_cronurl_rc" "$_cronurl_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过计划任务 cmd URL 校验\n'
fi

# ── 建库口令必须与面板/FTP 口令解耦（防跨信任域凭据复用） ──
# 建站走 vhostProduct.lib::create() → createMysqlDb/createSqlserverDb →
# <db>Product::create($vhost)。新站这条链上的 $vhost['passwd'] 是用户提交的
# 「明文面板口令」（addVhost 原样塞进 $arr 再交给 product->sell()）；sync/编辑
# 路径则是 vhs.db 里的 md5 值（pureftp_auth 的比对值）。旧实现直接把它拼进
# CREATE USER ... IDENTIFIED BY / CREATE LOGIN ... PASSWORD =：
#   · 建站路径：数据库口令 == 面板登录口令（明文），站点应用配置、备份、
#     数据库转储、工单里任何一处泄露库口令，等于直接交出面板账号；
#   · sync 路径：数据库口令 == vhs.db 的 passwd 列（md5），一次 vhs.db 泄露
#     就同时拿到可离线爆破的面板哈希和可直接登录的库口令，且覆盖全部站点；
#   · sqlsrv 分支还把该值原样拼进 '...'（含引号即 SQL 结构破坏）。
# 探针提取真实 create()/quoteStr()/quoteIdent()，用截获 query() 的桩类跑一遍
# 建站路径：断言下发口令既不等于传入口令、也非其 md5，且两次建站互不相同
# （真随机），同时保留 GRANT/内置库拒绝等既有行为。
_dbcred_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_dbcred_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_dbcred_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
function ep_probe_extract($src, $needle)
{
    $start = strpos($src, $needle);
    if ($start === false) return '';
    $open = strpos($src, '{', $start);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return '';
}
$bad = array();
$methods = array();
foreach (array('public function create(', 'private function quoteIdent(',
               'private function quoteStr(') as $sig) {
    $b = ep_probe_extract($src, $sig);
    if ($b === '') { printf("db_cred BAD:%s_missing\n", trim($sig)); exit(1); }
    $b = preg_replace('/^\s*private\s+function/', 'public function', $b, 1);
    $methods[] = $b;
}
eval('class DbCredProbe { public $pdo = null; public $captured = array();
    public function query(array $sqls) { $this->captured = $sqls; return true; }
    ' . implode("\n", $methods) . ' }');

$plain = 'S3cretPanelPw!';
$p = new DbCredProbe();
$p->create(array('db_name' => 'db_demo', 'passwd' => $plain, 'db_quota' => 100,
                 'doc_root' => 'C:\\vhs\\demo', 'db_type' => 'mysql'));
$sql1 = implode("\n", $p->captured);

// ① 下发的库口令不得等于传入的（明文面板）口令，也不得等于其 md5。
if (strpos($sql1, $plain) !== false) $bad[] = 'plaintext_panel_password_in_sql';
if (strpos($sql1, md5($plain)) !== false) $bad[] = 'panel_md5_in_sql';

// ② 必须真的生成了一个口令（IDENTIFIED BY / PASSWORD = 后存在非空值）。
if (!preg_match('/IDENTIFIED BY\s+\'([^\']*)\'/i', $sql1, $m) && !preg_match('/PASSWORD\s*=\s*\'([^\']*)\'/i', $sql1, $m)) {
    $bad[] = 'no_password_clause';
} else {
    $issued = $m[1];
    if (strlen($issued) < 24) $bad[] = 'weak_generated_password';
    if (strpos($issued, $plain) !== false || $issued === md5($plain)) $bad[] = 'generated_equals_input';
}

// ③ 两次建站口令必须不同（证明是随机而非固定派生）。
$p2 = new DbCredProbe();
$p2->create(array('db_name' => 'db_demo', 'passwd' => $plain, 'db_quota' => 100,
                  'doc_root' => 'C:\\vhs\\demo', 'db_type' => 'mysql'));
$sql2 = implode("\n", $p2->captured);
$p1 = $m[1];
if (!preg_match('/IDENTIFIED BY\s+\'([^\']*)\'/i', $sql2, $m2) || $m2[1] === $p1) {
    $bad[] = 'password_not_random';
}

// ④ 既有功能不得被破坏：库名授权、内置库拒绝。
if (strpos($sql1, 'GRANT ALL PRIVILEGES ON `db_demo`.*') === false) $bad[] = 'grant_lost';
$p3 = new DbCredProbe();
if ($p3->create(array('db_name' => 'root', 'passwd' => $plain)) !== false) $bad[] = 'root_not_rejected';

printf("db_cred %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _dbcred_out="$(php "$_dbcred_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/mysqlDbProduct.lib.php" 2>&1)"
  _dbcred_rc=$?
  rm -rf -- "$_dbcred_tmp"
  if [ "$_dbcred_rc" -eq 0 ]; then
    ok "建库口令与面板/FTP 口令解耦（独立随机，不复用 vhs.db passwd）"
  else
    bad "建库仍把面板/FTP 口令当作数据库口令（凭据复用）"
    printf '       db_cred_probe_rc=%s %s\n' "$_dbcred_rc" "$_dbcred_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过建库口令解耦校验\n'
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
grep -Fq 'if (!is_array($dbs)) {' "$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php" \
  && grep -Fq 'if (!$dbobj || !is_array($uses = $dbobj->getAllUsed())) {' "$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php" \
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

    # 顶层请求路径虽经 getphyfile 检查，目标树内部子项不会再次经过它。
    # 站点用户可预置同名目录/文件软链接，让面板进程的 copy() 跟随到站点外。
    mkdir -p "$d/src-dir-link/sub" "$d/dst-dir-link" "$d/outside-dir"
    echo replacement > "$d/src-dir-link/sub/overwrite.txt"
    echo keep-dir > "$d/outside-dir/overwrite.txt"
    ln -s "$d/outside-dir" "$d/dst-dir-link/sub"
    dir_link_result=$(php -r 'require $argv[1]; $c=0; echo mycopydir($argv[2], $argv[3], $c) ? "success" : "failure";' \
      "$WEBFTP_LIB" "$d/src-dir-link" "$d/dst-dir-link" 2>&1)
    if [[ "$dir_link_result" == "failure" && "$(<"$d/outside-dir/overwrite.txt")" == "keep-dir" ]]; then
      ok "mycopydir 拒绝目标目录软链接且不写穿外部文件"
    else
      bad "mycopydir 跟随目标目录软链接或未报告失败：result=$dir_link_result outside=$(<"$d/outside-dir/overwrite.txt")"
    fi

    mkdir -p "$d/src-file-link" "$d/dst-file-link"
    echo replacement > "$d/src-file-link/overwrite.txt"
    echo keep-file > "$d/outside-file.txt"
    ln -s "$d/outside-file.txt" "$d/dst-file-link/overwrite.txt"
    file_link_result=$(php -r 'require $argv[1]; $c=0; echo mycopydir($argv[2], $argv[3], $c) ? "success" : "failure";' \
      "$WEBFTP_LIB" "$d/src-file-link" "$d/dst-file-link" 2>&1)
    if [[ "$file_link_result" == "failure" && "$(<"$d/outside-file.txt")" == "keep-file" ]]; then
      ok "mycopydir 拒绝目标文件软链接且不覆盖外部文件"
    else
      bad "mycopydir 跟随目标文件软链接或未报告失败：result=$file_link_result outside=$(<"$d/outside-file.txt")"
    fi

    mkdir -p "$d/src-normal/sub" "$d/dst-normal"
    echo normal-content > "$d/src-normal/sub/normal.txt"
    normal_result=$(php -r 'require $argv[1]; $c=0; echo mycopydir($argv[2], $argv[3], $c) ? "success" : "failure";' \
      "$WEBFTP_LIB" "$d/src-normal" "$d/dst-normal" 2>&1)
    if [[ "$normal_result" == "success" && "$(<"$d/dst-normal/sub/normal.txt")" == "normal-content" ]]; then
      ok "mycopydir 正常嵌套目录复制保持成功"
    else
      bad "mycopydir 正常嵌套目录复制回归：result=$normal_result"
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
grep -Fq 'sync_php_security' "$ROOT/np-auto-update.sh" \
  && grep -Fq 'PHP_SECURITY_SYNC' "$ROOT/np-auto-update.sh" \
  && grep -Fq 'tools/php-security-sync.sh' "$ROOT/np-auto-update.sh" \
  && grep -Fq 'PHP_SECURITY_SYNC=1' "$ROOT/.env.example" \
  && ok "自动更新默认自动同步 PHP 官方安全补丁（无需手工重建 PHP-FPM）" \
  || bad "自动更新未默认接入 PHP 官方安全补丁同步"
grep -Fq 'PHP 7.4' "$ROOT/tools/php-security-sync.sh" \
  && grep -Fq 'CVE-2026-151070' "$ROOT/tools/php-security-sync.sh" \
  && ok "PHP 安全同步工具显式标注内置 7.4 EOL 与新 CVE 基线" \
  || bad "PHP 安全同步工具缺少 7.4 EOL/最新 CVE 说明"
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
grep -Fq 'digest="shasum -a 256"' "$ROOT/Makefile" \
  && grep -Fq '$$digest "$$f" > "$$f.sha256"' "$ROOT/Makefile" \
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
grep -Fq '$w !== strlen($new)' "$ROOT/lib/panel.sh" \
  && ok "panel_inject_secret 校验写入字节数（短写不 rename）" \
  || bad "panel_inject_secret 短写仍 rename，磁盘满时配置被截断"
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
grep -Fq '$off !== strlen($msg)' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && grep -Fq "fopen(\$tmp, 'xb')" "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && ok "远程备份 cron 校验写入字节数并独占创建临时文件" \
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
grep -Fq 'ep_backup.lock' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && grep -Fq 'LOCK_EX | LOCK_NB' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && grep -Fq 'acquireLock' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "恢复与备份共用互斥锁（防止并发恢复/备份互相覆盖）" \
  || bad "恢复无并发锁，可与备份/另一路恢复同时写站点与数据库"
if grep -Rq 'cat "$f"' "$ROOT/kangle/healthcheck.sh" "$ROOT/kangle/entrypoint.sh" "$ROOT/lib/panel.sh"; then
  bad "进程看护仍逐 PID fork cat（高频健康检查产生大量子进程）"
else
  grep -Fq 'read -r comm' "$ROOT/kangle/healthcheck.sh" \
    && grep -Fq 'read -r comm' "$ROOT/kangle/entrypoint.sh" \
    && grep -Fq 'read -r comm' "$ROOT/lib/panel.sh" \
    && ok "进程看护改用 shell 内建 read（低负载无 fork）" \
    || bad "进程看护未全部切换内建 read"
fi

# 证书续期部署：私钥必须与面板侧一致保持 0600；且必须先写临时文件再 rename，
# 避免旧实现「先 unlink 再写」在写入失败时把站点证书/私钥直接删掉导致 HTTPS 中断。
grep -Fq 'chmod($key_tmp, intval($key_mode))' "$ROOT/data/kangle/nodewww/webftp/framework/lib/certpair.php" \
  && grep -Fq 'ep_replace_cert_pair($crt_target, $key_target, $certificate, $certificate_key, 0644, 0600' "$ROOT/data/kangle/bin/apply_all_acme_certs.php" \
  && grep -Fq 'function ($crt_tmp, $key_tmp) use ($user)' "$ROOT/data/kangle/bin/apply_all_acme_certs.php" \
  && ok "acme 续期部署私钥权限 0600（临时文件）" \
  || bad "acme 续期部署未限制私钥权限"
grep -Fq 'chmod($crt_tmp, intval($crt_mode))' "$ROOT/data/kangle/nodewww/webftp/framework/lib/certpair.php" \
  && ok "acme 续期部署证书权限 0644（共享成对替换）" \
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
  && grep -Fq 'ep_replace_cert_pair($crt_target, $key_target, $certificate, $certificate_key)' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && ok "后台申请证书成对替换，失败回滚旧证书对" \
  || bad "acmessl 仍逐个 rename，第二次失败会留下新证书+旧私钥"
grep -Fq '任一步失败立即恢复原证书对' "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && grep -Fq 'ep_replace_cert_pair($crt_target, $key_target, $certificate, $certificate_key)' "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && ok "API 部署证书成对替换，失败回滚旧证书对" \
  || bad "cert.ctl 仍逐个 rename，第二次失败会留下新证书+旧私钥"
grep -Fq '把已有的 443 原地升级为 443s' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && grep -Fq '把已有的 443 原地升级为 443s' "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && ok "面板证书部署不再追加重复 443 端口" \
  || bad "acmessl/cert.ctl 仍把 80,443 追加成 80,443,443s"

grep -Fq '成对原子写入证书与私钥' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && grep -Fq 'ep_replace_cert_pair($crt_file, $key_file, $certificate, $certificate_key)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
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
  && grep -Fq "\$written !== \$len" "$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php" \
  && grep -Fq "fopen(\$tmpfile, 'xb')" "$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php" \
  && ok "站点 cron XML 独占创建并分块写满后原子替换" \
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

grep -Fq "ep_write_file_atomic(\$dir . '/' . \$name . '.sh', \$script, 0755)" "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
  && ok "acme DNS bridge 脚本原子写入并设 0755" \
  || bad "bridge 脚本非原子覆盖或权限未收紧，并发续期可能读到半截脚本"

grep -Fq 'function delAll($vhost)' "$ROOT/data/kangle/nodewww/webftp/framework/dao/httpauth.dao.php" \
  && ok "HTTP 认证 DAO 已实现 delAll，删除站点不再遗留认证行" \
  || bad "httpauth DAO 缺 delAll，daocall 静默返回 false，认证用户永久残留"

grep -Fq '$written !== $len' "$ROOT/data/kangle/nodewww/webftp/framework/api/httpauth.api.php" \
  && grep -Fq 'while ($written < $len)' "$ROOT/data/kangle/nodewww/webftp/framework/api/httpauth.api.php" \
  && ok "htpasswd 分块写入并校验字节数，短写不再报成功" \
  || bad ".htpasswd 短写被忽略，部分用户被锁且无告警"

grep -Fq '删除 HTTP 认证用户失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/httpauth.api.php" \
  && ok "删除 HTTP 认证用户回读数据库与文件结果" \
  || bad "delAll 仍无条件成功，残留认证继续生效"

grep -Fq '$h_off !== $h_len' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && grep -Fq '$b_off !== $b_len' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && grep -Fq '$t_off !== $t_len' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "面板配置文件写入分块写满并校验长度，短写不再报成功" \
  || bad "writeConfig 短写仍返回 true，关键配置可能被截断"

grep -Fq 'persistDomains' "$ROOT/data/kangle/nodewww/webftp/admin/control/domain.ctl.php" \
  && grep -Fq "fopen(\$tmp, 'xb')" "$ROOT/data/kangle/nodewww/webftp/admin/control/domain.ctl.php" \
  && ok "保留域名配置改为临时文件原子写回" \
  || bad "保留域名仍直接截断正式配置，写入失败即丢失"

grep -Fq '保存保留域名失败' "$ROOT/data/kangle/nodewww/webftp/admin/control/domain.ctl.php" \
  && ok "保留域名写入失败明确报错而非静默跳转" \
  || bad "保留域名写失败仍跳转成功，用户可注册被保留域名"

grep -Fq 'return ($d_off === $d_len && $d_flushed);' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "writeDomainConfig 返回真实写入结果（分块写满）" \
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

grep -Fq "ep_write_file_atomic(\$GLOBALS['lock_file'], NEXPANEL_VERSION, 0644)" "$ROOT/data/kangle/nodewww/webftp/framework/api/install.api.php" \
  && grep -Fq '写入 install.lock 失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/install.api.php" \
  && ok "install.lock 版本号原子写入，失败返回 false" \
  || bad "writeVersion 短写/崩溃仍可能留下残片，版本丢失会反复重放安装 SQL"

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

grep -Fq 'ep_write_file_atomic($file, $msg, 0644)' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
  && ok "cdn.api 节点配置改为唯一临时名原子落盘（并发不互相覆盖）" \
  || bad "cdn.api 节点配置仍用固定 .tmp，并发同步会写坏配置"

grep -Fq 'ep_write_file_atomic($file, $msg, 0644)' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "cdn.ctl 节点配置改为唯一临时名原子落盘（并发不互相覆盖）" \
  || bad "cdn.ctl 节点配置仍用固定 .tmp，并发同步会写坏配置"

grep -Fq '节点 vh.d 配置直接消失' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
  && grep -Fq '节点 vh.d 配置直接消失' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "CDN 节点配置改为原子替换，不再先删旧文件" \
  || bad "sync_cdn 仍先 unlink 旧 vh.d 配置再 rename，失败会让节点配置消失"

grep -Fq 'restore error: 无法清理旧分卷' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && grep -Fq 'clean old backup parts' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && ok "恢复前旧分卷清理失败即中止" \
  || bad "旧分卷删不掉仍下载，新旧分卷混用会恢复出损坏数据"

grep -Fq '($written === $len && $flushed && $closed)' "$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php" \
  && ok "面板证书/私钥分块写满并校验 flush/close 长度" \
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
  && grep -Fq '$off !== $blen' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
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
  && grep -Fq '$written !== $len' "$ROOT/data/kangle/nodewww/webftp/framework/lib/certpair.php" \
  && ok "站点证书/私钥 fopen 或短写失败会清理残片" \
  || bad "站点证书 fopen 失败/短写仍提示保存成功"

grep -Fq 'if ($written !== $len || !$flushed || !$closed)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && grep -Fq "exit('编辑失败');" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "在线编辑校验写入长度与 fclose" \
  || bad "在线编辑短写仍提示编辑成功"

grep -Fq '$ini_ok = ($ini_off === $ini_len && @fflush($ini_fp) && @fclose($ini_fp));' "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && grep -Fq '保存失败：无法删除旧的 ' "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && grep -Fq '重置失败：无法删除 ' "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && ok "PHP 设置/扩展开关写入、删除失败均如实报错" \
  || bad "php ini 短写或删除失败仍提示成功"

grep -Fq "assign('msg', '重命名成功')" "$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php" \
  && ok "在线文件重命名结果写入 msg 变量" \
  || bad "rename 文案被当作变量名，页面无提示"

grep -Fq '$write_ok = ($written === $len && $flushed && $closed);' "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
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

grep -Fq 'ep_write_file_atomic($config_file, $str, 0644)' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && grep -Fq '无法生成 config.php' "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && ok "config.php 原子写入失败返回错误页" \
  || bad "config.php 仍直接截断写入失败后继续执行"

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
cron_api="$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php"
cron_lock="if (!flock(\$fp, \$mode === 'rb' ? LOCK_SH : LOCK_EX)) {"
cron_open=$(sed -n '/private function openLockedLog(/,/^[[:blank:]]}$/p' "$cron_api")
cron_append=$(sed -n '/private function appendLog(/,/^[[:blank:]]}$/p' "$cron_api")
grep -Fq '$fp = @fopen($file, $mode);' <<< "$cron_open" \
  && grep -Fq "$cron_lock" <<< "$cron_open" \
  && grep -Fq "\$fp = \$this->openLockedLog(\$file, 'c+b');" <<< "$cron_append" \
  && grep -Fq 'if (@ftruncate($fp, 0) && fseek($fp, 0, SEEK_SET) === 0)' <<< "$cron_append" \
  && ok "任务日志追加与轮转在同一把锁内" \
  || bad "任务日志轮转存在并发丢行"
grep -Fq 'EP_ADMINCRON_TIMEOUT' "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && grep -Fq 'ep_cmd_timeout($cmdline' "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && ok "计划任务 Shell 执行有 OS 级超时（卡死不永久占锁）" \
  || bad "计划任务 Shell 无超时，卡死会长期占用 flock"
cron_read="\$fp = \$this->openLockedLog(\$file, 'rb');"
grep -Fq "$cron_lock" <<< "$cron_open" \
  && grep -Fq "$cron_read" <<< "$(sed -n '/public function getLog(/,/^[[:blank:]]}$/p' "$cron_api")" \
  && grep -Fq "$cron_read" <<< "$(sed -n '/public function getLogFull(/,/^[[:blank:]]}$/p' "$cron_api")" \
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

grep -Fq 'random_int(0, $str_len - 1)' "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ! grep -Fq 'rand(0, $str_len' "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ok "DNS 默认口令/盐使用 CSPRNG（random_int）生成，不残留 rand() 调用" \
  || bad "get_salt 仍使用可预测的 rand()"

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

grep -Fq "return 'chmod_key';" "$ROOT/data/kangle/nodewww/webftp/framework/lib/certpair.php" \
  && grep -Fq '设置私钥权限失败（私钥可能被其他用户读取）' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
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

access_list=$(sed -n '/public function listTable(/,/^[[:blank:]]}$/p' "$ROOT/data/kangle/nodewww/webftp/framework/lib/access.lib.php")
grep -Fq 'public function listTable($strict = false)' <<< "$access_list" \
  && grep -Fq 'return $strict ? false : array();' <<< "$access_list" \
  && grep -Fq 'if (!$strict) {' <<< "$access_list" \
  && grep -Fq 'return is_array($tables) ? $tables : array();' <<< "$access_list" \
  && ok "listTable 默认模式失败降级为空数组" \
  || bad "Access::listTable 默认模式未保证返回数组"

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
grep -Fq "mysqli_set_charset(\$connect, 'utf8mb4')" "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "fixPriv 转义前强制 utf8mb4 连接字符集（缓解 CVE-2026-151070 gb18030 转义绕过）" \
  || bad "fixPriv 未固定 utf8mb4，gb18030 连接下转义可被绕过"
grep -Fq 'charset=utf8mb4' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && grep -Fq 'SET NAMES utf8mb4' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "syncVhost PDO 连接固定 utf8mb4（避免连接字符集漂移）" \
  || bad "syncVhost 仍使用 utf8/未声明连接字符集"
mysql_charset_ok=1
for f in data/kangle/nodewww/webftp/framework/lib/mysqlDbProduct.lib.php \
         data/kangle/nodewww/webftp/framework/api/restore.api.php \
         data/kangle/nodewww/webftp/framework/api/backup.api.php \
         data/kangle/nodewww/webftp/admin/control/backup.ctl.php; do
  grep -Fq 'charset=utf8mb4' "$ROOT/$f" || mysql_charset_ok=0
done
[ "$mysql_charset_ok" -eq 1 ] \
  && ok "全仓 MySQL PDO/mysqli 连接统一固定 utf8mb4（覆盖备份/恢复/建站）" \
  || bad "仍有 MySQL 连接未固定 utf8mb4（gb18030 转义绕过风险）"
mysql_tmo_ok=1
for f in data/kangle/nodewww/webftp/framework/api/restore.api.php \
         data/kangle/nodewww/webftp/framework/api/backup.api.php \
         data/kangle/nodewww/webftp/framework/api/utils.api.php \
         data/kangle/nodewww/webftp/admin/control/backup.ctl.php; do
  grep -Fq 'PDO::ATTR_TIMEOUT' "$ROOT/$f" || mysql_tmo_ok=0
done
[ "$mysql_tmo_ok" -eq 1 ] \
  && ok "备份/恢复/同步 MySQL PDO 连接统一设置连接超时" \
  || bad "仍有 MySQL PDO 连接未设置连接超时（库假死会阻塞 worker）"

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
grep -Fq '误伤 ..x/a..b 等合法文件名' "$ROOT/data/kangle/nodewww/webftp/framework/api/certtask.api.php" \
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

# ── CSP 纵深指令：即便 HTML 被注入也兜底阻断插件/base 劫持/外站表单 ──
grep -Fq "object-src 'none'" "$RT" \
  && grep -Fq "base-uri 'self'" "$RT" \
  && grep -Fq "form-action 'self'" "$RT" \
  && ok "CSP 已加 object-src/base-uri/form-action 纵深指令" || bad "CSP 缺少 object-src/base-uri/form-action 纵深指令"
grep -Fq "frame-src 'none'" "$RT" \
  && ok "CSP 已加 frame-src 'none' 禁止注入 iframe 外联" || bad "CSP 缺少 frame-src 'none' 指令"

# ── 面板响应头：关闭旧 XSS 审计器 + 禁止跨域策略文件 ──
grep -Fq 'X-XSS-Protection: 0' "$RT" \
  && grep -Fq 'X-Permitted-Cross-Domain-Policies: none' "$RT" \
  && ok "面板下发 X-XSS-Protection: 0 与 Permitted-Cross-Domain 策略" || bad "面板缺少 X-XSS-Protection/Permitted-Cross-Domain 响应头"

# ── 面板响应头：禁用 DNS 预取 + 源隔离 + 下载隔离 ──
grep -Fq 'X-DNS-Prefetch-Control: off' "$RT" \
  && grep -Fq 'Origin-Agent-Cluster: ?1' "$RT" \
  && grep -Fq 'X-Download-Options: noopen' "$RT" \
  && ok "面板下发 X-DNS-Prefetch-Control/Origin-Agent-Cluster/X-Download-Options" || bad "面板缺少 DNS 预取/OAC/下载隔离响应头"

# ── 面板响应头：跨源资源策略防 Spectre 类跨源读取 ──
grep -Fq 'Cross-Origin-Resource-Policy: same-origin' "$RT" \
  && ok "面板下发 Cross-Origin-Resource-Policy: same-origin" || bad "面板缺少 Cross-Origin-Resource-Policy"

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

# 文件回退必须在锁内检查并写入消费标记；判重设施不可用时只能失败关闭。
# 直接提取并执行 runtime 中的真实函数，避免复制一份实现造成测试失真。
_nonce_tmp="$(mktemp -d 2>/dev/null || true)"
_nonce_rc=1
_nonce_out=""
if [ -n "$_nonce_tmp" ]; then
  _nonce_out="$(php -r '
    $src = file_get_contents($argv[1]);
    foreach (array("ep_api_nonce_db_consume", "ep_api_nonce_consume") as $fn) {
      $start = strpos($src, "function " . $fn . "(");
      $open = $start === false ? false : strpos($src, "{", $start);
      if ($open === false) exit(2);
      $depth = 0; $end = -1; $len = strlen($src);
      for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === "{") ++$depth;
        else if ($src[$i] === "}" && --$depth === 0) { $end = $i; break; }
      }
      if ($end < 0) exit(2);
      eval(substr($src, $start, $end - $start + 1));
    }
    $GLOBALS["safe_dir"] = $argv[2];
    $nonce = "nonce-" . bin2hex(random_bytes(6));
    $first = ep_api_nonce_consume($nonce, 600);
    $replay = ep_api_nonce_consume($nonce, 600);
    $GLOBALS["safe_dir"] = "";
    $unavailable = ep_api_nonce_consume($nonce . "-closed", 600);
    printf("first=%s replay=%s unavailable=%s\n", var_export($first, true), var_export($replay, true), var_export($unavailable, true));
    exit($first === false && $replay === true && $unavailable === true ? 0 : 1);
  ' "$RT" "$_nonce_tmp" 2>&1)"
  _nonce_rc=$?
fi
_nonce_fn="$(awk '/^function ep_api_nonce_consume\(/,/^function ep_request_host\(/' "$RT")"
if [ "$_nonce_rc" -eq 0 ] \
   && body_has "$_nonce_fn" '@fopen($file, '\''c+b'\'')' \
   && body_has "$_nonce_fn" 'fstat($fp)' \
   && body_has "$_nonce_fn" 'flock($fp, LOCK_EX)' \
   && body_has "$_nonce_fn" 'fwrite($fp, $stamp)'; then
  ok "API 文件防重放原子消费且基础设施失败时拒绝"
else
  bad "API 文件防重放仍可并发双通过或基础设施失败时放行"
  printf '       nonce_probe_rc=%s %s\n' "$_nonce_rc" "$_nonce_out"
fi
[ -z "$_nonce_tmp" ] || rm -rf -- "$_nonce_tmp"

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
grep -Fq 'private function withTimeout' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && grep -Fq 'EP_RESTORE_TIMEOUT' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php" \
  && [ "$(grep -Fc 'exec($this->withTimeout(' "$ROOT/data/kangle/nodewww/webftp/framework/api/restore.api.php")" -ge 12 ] \
  && ok "恢复流程外部命令全部有 OS 级超时（7z/mysql/权限命令不永久阻塞）" \
  || bad "恢复流程仍有裸 exec 无超时（会占死恢复锁/FPM worker）"
grep -Fq 'private function withTimeout' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && grep -Fq 'EP_BIND_TIMEOUT' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && [ "$(grep -Fc 'exec($this->withTimeout(' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php")" -ge 11 ] \
  && ok "BIND 外部命令（dig/checkconf/rndc/killall）全部有超时" \
  || bad "BIND 外部命令仍有裸 exec 无超时"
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
  && grep -Fq '[lL][rwxstST-]{9}' "$WEBROOT/framework/api/filemanager.api.php" \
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

# ── 产品调试路由不得用 GET 触发真实流量关停（真实控制器 + 真实 API 探针）──
# ProductControl::test() 是 dispatch 可直接调用的公开动作。中央 CSRF 守卫对 GET
# 只生成 token、不拦截；该动作若自身不强制 POST，同站跨源页面即可借管理员会话
# 执行 check_flow()。探针用超流量站点状态作为可观察结果，不只检查源码或 apicall 参数。
_product_flow_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_product_flow_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_product_flow_tmp/probe.php" <<'PHPEOF'
<?php
error_reporting(E_ALL);
$webroot = $argv[1];
$_SERVER['REQUEST_METHOD'] = $argv[2];
$GLOBALS['status_calls'] = array();
class API {}
function needRole($role) {}
function ep_session_release_lock() { return true; }
function daocall($name, $method, $args = array())
{
    if ($name === 'setting' && $method === 'getAll') {
        return array('kangle_type' => 'enterprise');
    }
    if ($name === 'vhost' && $method === 'getListvhost') {
        return array(array('name' => 'victim', 'flow_limit' => 1, 'status' => 0));
    }
    return array();
}
function apicall($name, $method, $args = array())
{
    if ($name === 'shell' && $method === 'check_flow') {
        $api = new ShellAPI();
        return $api->check_flow();
    }
    if ($name === 'flow' && $method === 'getListflow') {
        return array(array('name' => 'victim', 'flow' => 1048576));
    }
    if ($name === 'flow' && $method === 'getMonthFlow') {
        return array('flow' => 1048576);
    }
    if ($name === 'vhost' && $method === 'changeStatus') {
        $GLOBALS['status_calls'][] = $args;
        return true;
    }
    return false;
}
require $webroot . '/framework/control.php';
require $webroot . '/framework/api/shell.api.php';
require $webroot . '/admin/control/product.ctl.php';
$ref = new ReflectionClass('ProductControl');
if (!$ref->getMethod('test')->isPublic()) {
    fwrite(STDERR, "product.test is not a public route\n");
    exit(2);
}
$ctl = $ref->newInstanceWithoutConstructor();
$ctl->test();
printf("STATUS_CALLS=%s\n", json_encode($GLOBALS['status_calls']));
PHPEOF
  _product_get_out="$(php "$_product_flow_tmp/probe.php" "$WEBROOT" GET 2>&1)"
  _product_get_rc=$?
  _product_post_out="$(php "$_product_flow_tmp/probe.php" "$WEBROOT" POST 2>&1)"
  _product_post_rc=$?
  rm -rf -- "$_product_flow_tmp"
  if [[ $_product_get_rc -eq 0 && $_product_post_rc -eq 0 \
        && "$_product_get_out" == *'请求方式错误：该操作必须使用 POST'* \
        && "$_product_get_out" != *'STATUS_CALLS='* \
        && "$_product_post_out" == *'STATUS_CALLS=[["localhost","victim",2]]'* ]]; then
    ok "产品调试路由拒绝 GET 关停站点，POST 保留真实流量巡检"
  else
    bad "产品调试路由可经 GET 触发真实流量关停"
    printf '       product_flow_get_rc=%s %s\n' "$_product_get_rc" "$_product_get_out"
    printf '       product_flow_post_rc=%s %s\n' "$_product_post_rc" "$_product_post_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过产品调试路由流量关停探针\n'
fi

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
grep -Fq "if (\$name === DENY_PATH_TABLE)" "$WEBROOT/vhost/control/protection.ctl.php" \
  && grep -Fq "if (\$name === BEGIN)" "$WEBROOT/vhost/control/protection.ctl.php" \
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

# 泛域名冲突检查：必须逐级上溯所有父域（a.b.a.com 也要查 *.a.com）。
# 全局 str_replace 首段会算成 `*.*.com`，只查最左一段又会漏掉更高层泛绑定。
grep -Fq "\$domain2 = '*.' . implode('.', array_slice(\$labels, \$i))" "$WEBROOT/vhost/control/domain.ctl.php" \
  && ! grep -Fq 'str_replace(substr($domain' "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "二级域名冲突检查逐级上溯全部父域泛绑定" \
  || bad "泛域名冲突检查仍全局替换首段或只查最左一段（漏检高层泛解析）"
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
grep -Fq "!is_array(\$info) || !isset(\$info['status'])" "$WEBROOT/vhost/control/domain.ctl.php" \
  && grep -Fq "intval(\$info['status']) !== 1" "$WEBROOT/vhost/control/domain.ctl.php" \
  && ok "域名释放先校验站点行并失败关闭" \
  || bad "域名释放仍对 false 取 status 或未限制暂停账号"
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
  && grep -Fq "\$access_size = @filesize(\$access_file);" "$WEBROOT/vhost/control/anticc.ctl.php" \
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
# Flow 高并发/低负载：WAL + busy_timeout + synchronous=NORMAL，原子 UPSERT，
# getListflow 表名白名单，clean 事务失败回滚。
grep -Fq 'PRAGMA busy_timeout = 5000' "$WEBROOT/framework/lib/flow.lib.php" \
  && grep -Fq 'PRAGMA journal_mode = WAL' "$WEBROOT/framework/lib/flow.lib.php" \
  && grep -Fq 'PRAGMA synchronous = NORMAL' "$WEBROOT/framework/lib/flow.lib.php" \
  && ok "流量库启用 WAL/busy_timeout/NORMAL（并发写不互相阻塞）" \
  || bad "流量库缺少并发 PRAGMA 调优"
grep -Fq 'INSERT OR IGNORE INTO' "$WEBROOT/framework/lib/flow.lib.php" \
  && ok "Flow::addFlow 原子 UPSERT（并发首次写入不丢计数）" \
  || bad "Flow::addFlow 并发首次写入仍可能主键冲突"
grep -Fq "static \$tables = array('flow_hour' => true, 'flow_day' => true, 'flow_month' => true);" "$WEBROOT/framework/lib/flow.lib.php" \
  && ok "Flow::getListflow 表名白名单" \
  || bad "Flow::getListflow 表名未白名单化"
grep -Fq 'PRAGMA busy_timeout = 5000' "$WEBROOT/framework/lib/webftp.lib.php" \
  && ok "文件权限库增加 busy_timeout 退避" \
  || bad "文件权限库仍直接锁失败"
grep -Fq 'PRAGMA busy_timeout = 5000' "$WEBROOT/framework/api/utils.api.php" \
  && grep -Fq 'PDO::ATTR_TIMEOUT => 5' "$WEBROOT/framework/api/utils.api.php" \
  && ok "createDnsDb 增加 SQLite 锁等待" \
  || bad "DNS 库初始化仍可能 database is locked"
grep -Fq 'PRAGMA busy_timeout = 5000' "$WEBROOT/api/control/cdn.ctl.php" \
  && ok "CDN 同步直连 SQLite 增加 busy_timeout/WAL" \
  || bad "CDN 同步直连 SQLite 仍绕过并发配置"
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

# 添加子域名时若父域泛绑定被占用，必须把实际冲突的泛域名（$domain2）
# 交给唯一授权入口；不能误传精确域名，也不能绕过授权直接 delInfo。
wildcard_body=$(grep -A22 "\$domain2 = '\*.' . implode('.', array_slice(\$labels, \$i))" "$WEBROOT/vhost/control/domain.ctl.php")
body_has "$wildcard_body" "releaseForeignDomain(\$ret['vhost'], \$domain2, \$vhost)" \
  && ! body_has "$wildcard_body" "releaseForeignDomain(\$ret['vhost'], \$domain, \$vhost)" \
  && ! body_has "$wildcard_body" "apicall('vhost', 'delInfo'" \
  && ok "泛域名占用按实际冲突域名走统一授权释放" \
  || bad "泛域名占用仍误传精确域名或绕过统一授权"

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
  && has data/kangle/nodewww/webftp/framework/runtime.php '? 0700 : 01777' \
  && has data/kangle/nodewww/webftp/framework/runtime.php 'ep_ensure_dir_mode($__ep_session_dir, $__ep_session_mode)' \
  && has data/kangle/nodewww/webftp/framework/runtime.php 'chmod($dir, $mode)' \
  && ok "root 运行时收紧会话目录权限（按需 chmod）" \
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
  && has data/kangle/nodewww/webftp/framework/lib/certpair.php 'rename($crt_tmp, $crt_target)' \
  && has data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php 'ep_replace_cert_pair(' \
  && has data/kangle/nodewww/webftp/api/control/cert.ctl.php 'ep_replace_cert_pair(' \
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
  && [[ "$(grep -Fc 'file_get_contents($access_file' "$WEBROOT/vhost/control/anticc.ctl.php")" -eq 1 ]] \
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

# 机密字段留空不修改（preserve-on-empty）：表单不再回显口令后，控制器必须在
# 留空时沿用库中旧值，否则偶发保存会把凭据清空；backupremote 还必须在
# validateType() 之前回填，否则编辑已有 sftp/s3 配置会误报必填。
_preserve_web="$ROOT/data/kangle/nodewww/webftp/admin/control"
preserve_ok=1
grep -Fq 'function preserveSecret' "$_preserve_web/backupremote.ctl.php" \
  && grep -Fq 'preserveSecret($sftp_passwd' "$_preserve_web/backupremote.ctl.php" \
  && grep -Fq 'preserveSecret($webdav_passwd' "$_preserve_web/backupremote.ctl.php" \
  && grep -Fq 'preserveSecret($s3_access_key' "$_preserve_web/backupremote.ctl.php" \
  && grep -Fq 'preserveSecret($s3_secret_key' "$_preserve_web/backupremote.ctl.php" \
  || preserve_ok=0
grep -Fq "daocall('setting', 'get', array('ftp_passwd'))" "$_preserve_web/backup.ctl.php" \
  && grep -Fq "daocall('setting', 'get', array('backup_passwd'))" "$_preserve_web/backup.ctl.php" \
  || preserve_ok=0
grep -Fq "node_cfg'][\$name]['db_passwd']" "$_preserve_web/nodes.ctl.php" \
  || preserve_ok=0
if [[ "$preserve_ok" -eq 1 ]]; then
  ok "机密字段留空提交时控制器沿用旧值（preserve-on-empty）"
else
  bad "存在控制器缺少 preserve-on-empty（备份/远程备份/节点）"
fi

# ── 多节点/迁移安全码：留空不修改（preserve-on-empty）──
# 模板已不再回显 skey，若后端不支持留空沿用，编辑时提交空值会把节点安全码
# 清空导致无法连接；新增则必须强制填写，故新增必填下沉到后端。
grep -Fq "\$skey = isset(\$old['skey'])" "$_preserve_web/manynode.ctl.php" \
  && grep -Fq '新增节点必须填写节点安全码' "$_preserve_web/manynode.ctl.php" \
  && ok "多节点编辑安全码留空沿用旧值、新增必填下沉后端" \
  || bad "多节点安全码缺少留空不修改或新增必填校验"
grep -Fq "if (\$migrate_skey === '')" "$_preserve_web/migrate.ctl.php" \
  && grep -Fq "\$_SESSION['migrate_skey']" "$_preserve_web/migrate.ctl.php" \
  && ok "迁移源服务器安全码留空时沿用会话旧值" \
  || bad "迁移安全码未实现留空沿用会话"

# JSON 列表只返回调用方真正使用的标识字段；不能把 DAO 整行（含 skey）交给浏览器。
_json_manynode="$_preserve_web/manynode.ctl.php"
_json_slave="$_preserve_web/slave.ctl.php"
if grep -Fq "\$ret['nodes'] = array_map(function (\$node) {" "$_json_manynode" \
    && grep -Fq "return array('name' => \$node['name']);" "$_json_manynode" \
    && grep -Fq "\$json['slaves'] = array_map(function (\$slave) {" "$_json_slave" \
    && grep -Fq "return array('server' => \$slave['server'], 'slave' => \$slave['slave']);" "$_json_slave" \
    && ! grep -Fq "\$ret['nodes'] = \$nodes;" "$_json_manynode" \
    && ! grep -Fq "\$json['slaves'] = \$slaves;" "$_json_slave"; then
  ok "节点/辅助服务器 JSON 列表按白名单剔除 skey"
else
  bad "节点/辅助服务器 JSON 列表仍返回 DAO 原始行（含 skey）"
fi

# 辅助服务器编辑不再取得旧 skey，后端必须在空值时沿用旧记录，未知记录不得写入空密钥。
_json_slave_api="$ROOT/data/kangle/nodewww/webftp/framework/api/slave.api.php"
if grep -Fq "if (\$arr['skey'] === '') {" "$_json_slave_api" \
    && grep -Fq "isset(\$slave['skey'])" "$_json_slave_api" \
    && grep -Fq "\$arr['skey'] = \$slave['skey'];" "$_json_slave_api" \
    && grep -Fq "if (\$arr['server'] == '' || \$arr['slave'] == '' || \$arr['ns'] == '') {" "$_json_slave"; then
  ok "辅助服务器编辑 skey 留空沿用旧值"
else
  bad "辅助服务器编辑缺少 skey 留空沿用或空密钥防护"
fi

# ── 普通租户 HSTS 不得写入节点全局 response 链 ─────────────────────
# HSTS 全站开关的语义是当前虚拟主机的全部域名，不是整台服务器。探针执行真实
# HstsAPI::toggle() → Access::addChain() → WhmCall，仅在最终网络端点记录表单；
# 旧实现 Access(null) 不传 vh，普通租户因此能增删 config.xml 里的全局 HSTS 链。
_hsts_scope_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_hsts_scope_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_hsts_scope_tmp/probe.php" <<'PHPEOF'
<?php
class API {}
class EpWhmResult
{
    private $code;
    public function __construct($code) { $this->code = $code; }
    public function getCode() { return $this->code; }
}
class EpRecordingWhm
{
    public $calls = array();
    public function call($call)
    {
        $this->calls[] = array('name' => $call->getCallName(), 'body' => $call->buildPostData());
        return new EpWhmResult($call->getCallName() === 'list_chain' ? 500 : 200);
    }
}
$GLOBALS['ep_roles'] = array('vhost' => '', 'admin' => '');
$GLOBALS['ep_whm'] = null;
function getRole($role) { return isset($GLOBALS['ep_roles'][$role]) ? $GLOBALS['ep_roles'][$role] : ''; }
function load_lib($name) {}
function notice_cdn_changed() { return true; }
function apicall($name, $method, $args)
{
    if ($name === 'nodes' && $method === 'makeWhm') return $GLOBALS['ep_whm'];
    return false;
}
require $argv[1];
require $argv[2];
require $argv[3];
function ep_hsts_run($vhost, $admin, $domain = '')
{
    $GLOBALS['ep_roles'] = array('vhost' => $vhost, 'admin' => $admin);
    $GLOBALS['ep_whm'] = new EpRecordingWhm();
    $api = new HstsAPI();
    $result = $api->toggle(true, array(
        'max_age' => 63072000,
        'include_subdomains' => 1,
        'preload' => 1,
    ), $domain);
    return array($result, $GLOBALS['ep_whm']->calls);
}
function ep_hsts_call($calls, $name)
{
    foreach ($calls as $call) {
        if ($call['name'] === $name) return $call['body'];
    }
    return '';
}
$bad = array();
$tenant = ep_hsts_run('tenant-a', '');
$tenant_body = ep_hsts_call($tenant[1], 'add_chain');
parse_str($tenant_body, $tenant_params);
if (empty($tenant[0]['success']) || !isset($tenant_params['vh']) || $tenant_params['vh'] !== 'tenant-a') {
    $bad[] = 'tenant_global_scope';
}
$expected_header = 'max-age=63072000; includeSubDomains; preload';
if (!isset($tenant_params['val']) || $tenant_params['val'] !== $expected_header) {
    $bad[] = 'tenant_header_changed';
}
$domain = ep_hsts_run('tenant-a', '', 'www.tenant-a.example');
$domain_body = ep_hsts_call($domain[1], 'add_chain');
parse_str($domain_body, $domain_params);
if (empty($domain[0]['success']) || !isset($domain_params['vh']) || $domain_params['vh'] !== 'tenant-a') {
    $bad[] = 'tenant_domain_global_scope';
}
$admin = ep_hsts_run('tenant-a', 'admin');
$admin_body = ep_hsts_call($admin[1], 'add_chain');
parse_str($admin_body, $admin_params);
if (empty($admin[0]['success']) || isset($admin_params['vh'])) {
    $bad[] = 'admin_global_scope_lost';
}
printf("hsts_scope %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _hsts_scope_out="$(php "$_hsts_scope_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/access.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/hsts.api.php" 2>&1)"
  _hsts_scope_rc=$?
  rm -rf -- "$_hsts_scope_tmp"
  if [ "$_hsts_scope_rc" -eq 0 ]; then
    ok "租户 HSTS 限定当前站点，参数与管理员全局能力保持不变"
  else
    bad "普通租户可写入节点全局 HSTS 策略"
    printf '       hsts_scope_probe_rc=%s %s\n' "$_hsts_scope_rc" "$_hsts_scope_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 HSTS 跨租户作用域校验\n'
fi

# ── 引擎核心管理口不得默认对所有来源开放 ──────────────────────────
# :3311 是 Kangle 的 root 管理接口（明文 HTTP，可改全局配置 / 执行内核命令）。
# 旧实现有两处把它扩大成「任何 IP 都能连」：主编排把 3311 发布到所有网卡；
# 面板改管理员口令时又硬编码 admin_ips='*'。两者叠加后，互联网上的攻击者
# 可直接对 root 管理口做口令爆破 / 明文嗅探。探针执行真实 changeAdminInfo()，
# 只替换网络端点为记录器，断言下发的 admin_ips 不再是通配符。
_whm_admin_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_whm_admin_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_whm_admin_tmp/probe.php" <<'PHPEOF'
<?php
class API
{
    public function __destruct() {}
}
require $argv[1];
require $argv[2];
class EpAdminResult
{
    private $code;
    public function __construct($code) { $this->code = $code; }
    public function getCode() { return $this->code; }
}
class EpAdminRecordingWhm
{
    public $post = '';
    public $calls = array();
    public function call($call, $tmo = 0)
    {
        $this->calls[] = $call->getCallName();
        $this->post = $call->buildPostData();
        return new EpAdminResult(200);
    }
}
class EpAdminProbeNodesAPI extends NodesAPI
{
    public $recorder;
    public function makeWhm($node = 'localhost')
    {
        return $this->recorder;
    }
}
$api = new EpAdminProbeNodesAPI();
$api->recorder = new EpAdminRecordingWhm();
$ok = $api->changeAdminInfo('localhost', 'admin', 'N3w-Str0ng-Pass');
parse_str($api->recorder->post, $params);
$bad = array();
if (!$ok) {
    $bad[] = 'call_failed';
}
if (!isset($params['admin_user']) || $params['admin_user'] !== 'admin') {
    $bad[] = 'admin_user_lost';
}
if (!isset($params['admin_passwd']) || $params['admin_passwd'] !== 'N3w-Str0ng-Pass') {
    $bad[] = 'admin_passwd_lost';
}
if (!isset($params['admin_ips'])) {
    $bad[] = 'admin_ips_missing';
}
elseif (strpos($params['admin_ips'], '*') !== false) {
    $bad[] = 'admin_ips_wildcard:' . $params['admin_ips'];
}
elseif ($params['admin_ips'] !== '127.0.0.1') {
    $bad[] = 'admin_ips_unexpected:' . $params['admin_ips'];
}
printf("whm_admin_scope %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'loopback_only');
exit($bad ? 1 : 0);
PHPEOF
  _whm_admin_out="$(php "$_whm_admin_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php" 2>&1)"
  _whm_admin_rc=$?
  rm -rf -- "$_whm_admin_tmp"
  if [ "$_whm_admin_rc" -eq 0 ]; then
    ok "改管理员口令后引擎管理口仅允许回环来源"
  else
    bad "改管理员口令会把引擎管理口开放给所有来源"
    printf '       whm_admin_scope_probe_rc=%s %s\n' "$_whm_admin_rc" "$_whm_admin_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过引擎管理口来源校验\n'
fi

# 主编排不得把 root 管理口发布到宿主机所有网卡（只允许 127.0.0.1 回环映射，
# 供本机运维 / 健康检查使用；CDN 节点编排按主从模型另议）。
_publish_3311="$(grep -nE '^[[:space:]]*-[[:space:]]*"?[^"]*3311' "$ROOT/docker-compose.yml" 2>/dev/null || true)"
if [ -z "$_publish_3311" ]; then
  bad "主编排未找到 3311 发布项（结构变化，请同步更新断言）"
elif printf '%s\n' "$_publish_3311" | grep -q '127\.0\.0\.1:3311:3311'; then
  ok "主编排 3311 仅绑定宿主机回环"
else
  bad "主编排把引擎 root 管理口发布到所有网卡"
  printf '       %s\n' "$_publish_3311"
fi

# 防火墙放行同样不得无条件打开 3311：full 模式面板与内核同机，
# 只有 CDN 节点需要被主控访问引擎管理口。
_fw_ports="$(grep -nE '^[[:space:]]*ports=\"\$\{ssh_port' "$ROOT/lib/security.sh" 2>/dev/null || true)"
if printf '%s\n' "$_fw_ports" | grep -q '3311'; then
  bad "防火墙脚本无条件放行 root 管理口 3311"
  printf '       %s\n' "$_fw_ports"
elif grep -Fq 'if [[ "$mode" == "cdn" ]]; then' "$ROOT/lib/security.sh" \
  && grep -Fq 'ports="$ports 3311"' "$ROOT/lib/security.sh"; then
  ok "防火墙仅 CDN 节点放行 3311，full 模式不暴露 root 管理口"
else
  bad "防火墙缺少按模式放行 3311 的分支"
fi

# 管理口收紧到回环后，安装脚本的「强口令生效」探测必须从容器内 127.0.0.1
# 发起：主机侧经 Docker 端口映射会被内核看成网关地址，探测会假失败。
if grep -Fq 'docker exec -i "$container" curl' "$ROOT/lib/panel.sh" \
  && grep -Fq 'http://127.0.0.1:3311/' "$ROOT/lib/panel.sh"; then
  ok "口令生效探测从容器回环发起"
else
  bad "口令生效探测仍从主机端口映射发起（管理口收紧后会误报）"
fi

# ── 真实 IP 还原的 Header 名不得破坏 kangle access 配置 ──────────────
# realip.api 的 HEADER_PATTERN 原先照搬 RFC 7230 token，放行单引号与 &。
# 该值最终写进 <mark_replace_ip header='...'> 这个单引号 XML 属性，而随仓
# kangle 3.5.21.16 不转义属性值（实测：add_chain 回 200，但 header=X'Probe
# 会让内核把整个 mark_replace_ip 模型丢掉，落盘只剩空 <chain>；header=X&Probe
# 则把裸 & 写进属性，配置不再是良构 XML）。面板/API 过去只按「链存在」判定
# 开启，于是界面显示已开启、IP 封禁/白名单却仍看到 CDN 节点 IP。
# 这里直接 eval 真实 RealipAPI 类体（仅替换父类），用记录型 Access 观察写链：
#   - 单引号/&/空格/冒号 header 必须零写链；
#   - 常见 CDN header（含下划线）仍需落一条 mark_replace_ip；
#   - 只有真实取到 mark_replace_ip 模型的链才算开启（兼容修复前残留的空链）。
_realip_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_realip_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_realip_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function getRole($role) { return 'tenant-a'; }
function notice_cdn_changed() {}
function load_lib($x) {}
function load_api($x) {}
class EpProbeApiBase {}
class Access
{
    public static $tables = array();
    public static $chains = '<table_info></table_info>';
    public static $calls = array();
    public function __construct($vh = null, $access = 'request') {}
    public function listTable() { return self::$tables; }
    public function listChain($table, $detail = 1) { return new SimpleXMLElement(self::$chains); }
    public function addTable($table) { self::$calls[] = array('addTable', $table); return true; }
    public function delChainByName($table, $name) { self::$calls[] = array('delChainByName', $table, $name); return true; }
    public function addChain($table, $arr, $models = null)
    {
        self::$calls[] = array('addChain', $table, $arr, $models);
        return true;
    }
}
$src = file_get_contents($argv[1]);
$start = strpos($src, 'class RealipAPI');
if ($start === false) {
    fwrite(STDERR, "realip_header probe_error:class_missing\n");
    exit(2);
}
$body = substr($src, $start);
$body = preg_replace('/\?>\s*$/', '', $body);
$body = preg_replace('/^class RealipAPI extends API/', 'class EpRealipProbe extends EpProbeApiBase', $body, 1);
eval($body);

function probe_boot($withModel, $header = '')
{
    Access::$tables = array(new SimpleXMLElement('<table>BEGIN</table>'));

    // null = BEGIN 存在但还没有本特性链（正常「首次开启」场景），
    // 避免旧实现按链名误判 enabled 后先删后加，干扰写链计数。
    if ($withModel === null) {
        $chain = '';
    } elseif ($withModel) {
        $chain = '<chain action="continue" name="!ep_realip"><mark_replace_ip header="'
            . htmlspecialchars($header, ENT_QUOTES, 'UTF-8') . '" val="x"/></chain>';
    } else {
        $chain = '<chain action="continue" name="!ep_realip"></chain>';
    }

    Access::$chains = '<table_info>' . $chain . '</table_info>';
    Access::$calls = array();
    return new EpRealipProbe();
}
function probe_save($enabled, $header)
{
    $api = probe_boot(null);
    $ret = $api->save($enabled, $header);
    return array($ret, Access::$calls);
}
$bad = array();

$quote = probe_save(true, "X'Probe");
if (!empty($quote[0]['success']) || count($quote[1]) !== 0) {
    $bad[] = 'quote_header_forwarded';
}

$amp = probe_save(true, 'X&Probe');
if (!empty($amp[0]['success']) || count($amp[1]) !== 0) {
    $bad[] = 'amp_header_forwarded';
}

foreach (array('', 'Bad Name', 'X:Y', '__custom__', "X\r\nY") as $badHeader) {
    $r = probe_save(true, $badHeader);
    if (!empty($r[0]['success']) || count($r[1]) !== 0) {
        $bad[] = 'invalid_header_forwarded:' . rawurlencode($badHeader);
    }
}

$normal = probe_save(true, 'X-Forwarded-For');
if (empty($normal[0]['success']) || count($normal[1]) !== 1
    || $normal[1][0][0] !== 'addChain'
    || !isset($normal[1][0][3]['mark_replace_ip']['header'])
    || $normal[1][0][3]['mark_replace_ip']['header'] !== 'X-Forwarded-For') {
    $bad[] = 'normal_header_rejected_or_changed';
}

$underscore = probe_save(true, 'X_Real_Ip');
if (empty($underscore[0]['success']) || count($underscore[1]) !== 1) {
    $bad[] = 'underscore_header_rejected';
}

// 修复前残留的空链（内核丢模型后只剩 <chain>）不能在界面上显示为已开启
$api = probe_boot(false);
$state = $api->getStatus();
if (!empty($state['enabled'])) {
    $bad[] = 'broken_chain_reported_enabled';
}

$api = probe_boot(true, 'CF-Connecting-IP');
$state = $api->getStatus();
if (empty($state['enabled']) || $state['header'] !== 'CF-Connecting-IP') {
    $bad[] = 'valid_chain_state_changed';
}

printf("realip_header %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _realip_out="$(php "$_realip_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/realip.api.php" 2>&1)"
  _realip_rc=$?
  rm -rf -- "$_realip_tmp"
  if [ "$_realip_rc" -eq 0 ]; then
    ok "真实 IP 还原拒绝会破坏 XML 属性的 Header 名，并保留常见 CDN 头"
  else
    bad "真实 IP 还原接受会破坏 XML 属性的 Header 名，或正常头/状态被误伤"
    printf '       realip_probe_rc=%s %s\n' "$_realip_rc" "$_realip_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过真实 IP 还原 Header 校验\n'
fi

# ── 单域名 SSL 表单不得以 root 读取站点可控文件 ─────────────────
# ssl.ctl.php::domainSslForm() 读取 <docroot>/<域名>.crt|.key 时既没有像
# ssl()/domainSsl() 那样校验文件名，也没有先降到站点用户。站点用户可在
# is_link() 与 fopen() 之间把文件换成指向 /etc/shadow、其它租户私钥的软链，
# 借一次表单访问完成 root 级任意文件读取；脏库里的 `../` 域名还能直接越界。
# 行为探针执行真实 domainSslForm()，用自定义流包装器在 fopen 时观察
# change_to_user 是否已经发生（无需真实 root），并覆盖目录穿越与正常读取。
_ssl_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_ssl_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_ssl_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
class EpProbeExit extends Exception {}
function ep_probe_exit($msg = '') { throw new EpProbeExit(strval($msg)); }
function getRole($role) { return 'tenant-a'; }
function ep_extract_func($src, $name)
{
    $p = strpos($src, 'function ' . $name . '(');
    if ($p === false) { return ''; }
    $b = strpos($src, '{', $p);
    $depth = 0;
    for ($i = $b; $i < strlen($src); $i++) {
        if ($src[$i] === '{') { $depth++; }
        elseif ($src[$i] === '}') {
            $depth--;
            if ($depth === 0) { return substr($src, $p, $i - $p + 1); }
        }
    }
    return '';
}
function ep_extract_method($src, $name)
{
    $p = strpos($src, 'function ' . $name . '(');
    if ($p === false) { return ''; }
    $b = strpos($src, '{', $p);
    $depth = 0;
    for ($i = $b; $i < strlen($src); $i++) {
        if ($src[$i] === '{') { $depth++; }
        elseif ($src[$i] === '}') {
            $depth--;
            if ($depth === 0) { return substr($src, $p, $i - $p + 1); }
        }
    }
    return '';
}
class EpProbeStream
{
    public static $dropped = false;
    public static $opens = 0;
    public $context;
    private $data = "-----BEGIN CERTIFICATE-----\nPROBE\n-----END CERTIFICATE-----\n";
    private $pos = 0;
    public function stream_open($path, $mode, $options, &$opened_path)
    {
        self::$opens++;
        // 降权后模拟 EACCES：真实环境下站点用户读不到只属于 root 的文件
        if (self::$dropped) { return false; }
        $this->pos = 0;
        return true;
    }
    public function stream_read($n)
    {
        $r = substr($this->data, $this->pos, $n);
        $this->pos += strlen($r);
        return $r;
    }
    public function stream_eof() { return $this->pos >= strlen($this->data); }
    public function stream_stat() { return array('mode' => 0100644, 'size' => strlen($this->data)); }
    public function url_stat($path, $flags) { return array('mode' => 0100644, 'size' => strlen($this->data)); }
}
stream_wrapper_register('epread', 'EpProbeStream');
class EpProbeTpl
{
    public $vars = array();
    public function assign($k, $v) { $this->vars[$k] = $v; }
    public function fetch($t) { return ''; }
}
class EpProbeAccess
{
    public function findChain($table, $name) { return false; }
    public function delChainByName($table, $name) { return true; }
}
function ep_vhost_user($vhost)
{
    return array('port' => '80s', 'cdn' => 1, 'doc_root' => $GLOBALS['ep_docroot'],
        'uid' => 1000, 'gid' => 1000, 'http2' => 1);
}
function daocall($module, $method, $args = array())
{
    return array(array('name' => $GLOBALS['ep_info_name'], 'value' => $GLOBALS['ep_info_value']));
}
function change_to_user($user, $group)
{
    $GLOBALS['ep_seq'][] = 'user';
    EpProbeStream::$dropped = true;
}
function change_to_super()
{
    $GLOBALS['ep_seq'][] = 'super';
    EpProbeStream::$dropped = false;
}
$runtime = file_get_contents($argv[1]);
$ssl = file_get_contents($argv[2]);
$fn = ep_extract_func($runtime, 'ep_cert_filename_valid');
if ($fn === '') { fwrite(STDERR, "ssl_cert_read probe_error:validator_missing\n"); exit(2); }
eval($fn);
$m = ep_extract_method($ssl, 'domainSslForm');
if ($m === '') { fwrite(STDERR, "ssl_cert_read probe_error:method_missing\n"); exit(2); }
$m = str_replace('exit(', 'ep_probe_exit(', $m);
eval('class EpSslProbe { public $access; public $_tpl; ' . $m . ' }');

function probe_run($docroot, $name, $value)
{
    $GLOBALS['ep_docroot'] = $docroot;
    $GLOBALS['ep_info_name'] = $name;
    $GLOBALS['ep_info_value'] = $value;
    $GLOBALS['ep_seq'] = array();
    EpProbeStream::$dropped = false;
    EpProbeStream::$opens = 0;
    $_GET['domain'] = 'demo.example.com';
    $o = new EpSslProbe();
    $o->access = new EpProbeAccess();
    $o->_tpl = new EpProbeTpl();
    try {
        $o->domainSslForm();
    }
    catch (EpProbeExit $e) {
        return array('exit' => $e->getMessage(), 'vars' => $o->_tpl->vars, 'seq' => $GLOBALS['ep_seq']);
    }
    return array('exit' => null, 'vars' => $o->_tpl->vars, 'seq' => $GLOBALS['ep_seq']);
}
$bad = array();

// 1) 站点目录 = 流包装器：旧实现未降权，读到 CERTIFICATE；新实现先 change_to_user
$r = probe_run('epread://root', 'demo', 'server://127.0.0.1:80;demo.crt|demo.key');
if (isset($r['vars']['certificate']) && strpos($r['vars']['certificate'], 'BEGIN CERTIFICATE') !== false) {
    $bad[] = 'cert_read_before_privilege_drop';
}
if (!in_array('user', $r['seq'], true) || !in_array('super', $r['seq'], true)) {
    $bad[] = 'missing_privilege_switch';
}
if (in_array('user', $r['seq'], true) && isset($r['vars']['ssl']) && $r['vars']['ssl'] == 1) {
    $bad[] = 'unreadable_cert_reported_enabled';
}

// 2) 脏数据的 ../ 域名必须被拒绝，不能读到站点目录之外
@mkdir($argv[3] . '/a/b/site', 0777, true);
file_put_contents($argv[3] . '/a/secret.crt', "TOP_SECRET_MARKER\n");
$r = probe_run($argv[3] . '/a/b/site', '../../secret', 'server://127.0.0.1:80;x.crt|x.key');
if (isset($r['vars']['certificate']) && strpos($r['vars']['certificate'], 'TOP_SECRET_MARKER') !== false) {
    $bad[] = 'traversal_name_read';
}
if ($r['exit'] === null) {
    $bad[] = 'traversal_name_not_rejected';
}

// 3) 正常证书/私钥仍能读取
$dir = $argv[3] . '/normal';
@mkdir($dir, 0777, true);
file_put_contents($dir . '/demo.crt', 'CERT_OK');
file_put_contents($dir . '/demo.key', 'KEY_OK');
$r = probe_run($dir, 'demo', 'server://127.0.0.1:80;demo.crt|demo.key');
if (!isset($r['vars']['certificate']) || $r['vars']['certificate'] !== 'CERT_OK'
    || !isset($r['vars']['certificate_key']) || $r['vars']['certificate_key'] !== 'KEY_OK'
    || !isset($r['vars']['ssl']) || $r['vars']['ssl'] != 1) {
    $bad[] = 'normal_cert_read_broken';
}

printf("ssl_cert_read %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _ssl_out="$(php "$_ssl_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
    "$_ssl_tmp/work" 2>&1)"
  _ssl_rc=$?
  rm -rf -- "$_ssl_tmp"
  if [ "$_ssl_rc" -eq 0 ]; then
    ok "单域名 SSL 表单降权读取证书并拒绝越界文件名"
  else
    bad "单域名 SSL 表单以 root 读取站点可控文件，或正常证书/越界校验异常"
    printf '       ssl_probe_rc=%s %s\n' "$_ssl_rc" "$_ssl_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过单域名 SSL 证书读取校验\n'
fi

# ── CC 防护页不得跟随站点可写 access.xml 的软链 ─────────────────
# anticc.ctl.php::anticcFrom() 由面板进程（root）读取 <docroot>/access.xml。
# 该文件在站点用户可写目录里，旧实现既不做软链检查也没有大小上限：
#   - 软链到 /dev/zero 会让面板每次打开页面都把无限流读进内存（worker OOM）；
#   - 软链到其它站点 access.xml，会把对方 CC 模式解析进本页；
#   - 软链到 9MB 文件也会整份读入。
# 探针执行真实 anticcFrom()，覆盖软链、超大文件与正常文件三种情况。
_anticc_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_anticc_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_anticc_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
define('BEGIN', 'BEGIN');
define('TABLENAME', '!anticc');
define('ACTION', 'table:!anticc');
function getRole($role) { return 'tenant-a'; }
function daocall($m, $f, $args = array()) { return array('doc_root' => $GLOBALS['ep_docroot']); }
function ep_extract_method($src, $name)
{
    $p = strpos($src, 'function ' . $name . '(');
    if ($p === false) { return ''; }
    $b = strpos($src, '{', $p);
    $depth = 0;
    for ($i = $b; $i < strlen($src); $i++) {
        if ($src[$i] === '{') { $depth++; }
        elseif ($src[$i] === '}') {
            $depth--;
            if ($depth === 0) { return substr($src, $p, $i - $p + 1); }
        }
    }
    return '';
}
class EpProbeTpl
{
    public $vars = array();
    public function assign($k, $v) { $this->vars[$k] = $v; }
    public function fetch($t) { return ''; }
}
class EpProbeAccess
{
    public function listTable() { return array(new SimpleXMLElement('<table>!anticc</table>')); }
    public function addTable($t) { return true; }
    public function findChain($t, $n) { return false; }
    public function listChain($t)
    {
        return new SimpleXMLElement('<table_info><chain action="continue" name="!anticc">'
            . '<mark_anti_cc request="1" second="2" wl="3" flush="4" fix_url="5" skip_cache="0"/>'
            . '</chain></table_info>');
    }
}
$src = file_get_contents($argv[1]);
$parts = '';
foreach (array('anticcFrom', 'anticcAddTable', 'anticc_mode') as $fn) {
    $m = ep_extract_method($src, $fn);
    if ($m === '') { fwrite(STDERR, "anticc_access_xml probe_error:method_missing:$fn\n"); exit(2); }
    $m = str_replace('exit(', 'ep_probe_exit(', $m);
    $parts .= $m . "\n";
}
eval('class EpAnticcProbe { public $access; public $_tpl; ' . $parts . ' }');
function ep_probe_exit($m = '') {}
function probe_run($docroot)
{
    $GLOBALS['ep_docroot'] = $docroot;
    $o = new EpAnticcProbe();
    $o->access = new EpProbeAccess();
    $o->_tpl = new EpProbeTpl();
    $o->anticcFrom();
    return $o->_tpl->vars;
}
$bad = array();
$work = $argv[2];
@mkdir($work, 0777, true);

// 1) 软链到站点外文件：不得跟随
$victim = $work . '/victim.xml';
file_put_contents($victim, "<html id='anticc_victim'>\n");
@mkdir($work . '/link', 0777, true);
@unlink($work . '/link/access.xml');
@symlink($victim, $work . '/link/access.xml');
$vars = probe_run($work . '/link');
if (isset($vars['cc']['mode']) && $vars['cc']['mode'] !== '') {
    $bad[] = 'symlink_access_xml_followed';
}

// 2) 超大普通文件：不得超过读取上限
@mkdir($work . '/big', 0777, true);
file_put_contents($work . '/big/access.xml',
    "<html id='anticc_big'>\n" . str_repeat('A', 9 * 1024 * 1024));
$vars = probe_run($work . '/big');
if (isset($vars['cc']['mode']) && $vars['cc']['mode'] !== '') {
    $bad[] = 'oversize_access_xml_read';
}

// 3) 正常文件：模式必须仍能解析
@mkdir($work . '/normal', 0777, true);
file_put_contents($work . '/normal/access.xml', "<html id='anticc_click'>\n");
$vars = probe_run($work . '/normal');
if (!isset($vars['cc']['mode']) || $vars['cc']['mode'] !== 'click') {
    $bad[] = 'normal_access_xml_broken';
}

printf("anticc_access_xml %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _anticc_out="$(php "$_anticc_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/vhost/control/anticc.ctl.php" \
    "$_anticc_tmp/work" 2>&1)"
  _anticc_rc=$?
  rm -rf -- "$_anticc_tmp"
  if [ "$_anticc_rc" -eq 0 ]; then
    ok "CC 防护页拒绝跟随站点可写 access.xml 软链并限制读取大小"
  else
    bad "CC 防护页跟随站点可写 access.xml 软链或读取超限，或正常模式解析异常"
    printf '       anticc_probe_rc=%s %s\n' "$_anticc_rc" "$_anticc_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 CC 防护页 access.xml 读取校验\n'
fi

# ── 证书部署不得对软链 doc_root 执行 root chown ─────────────────
# acmessl.ctl.php::ensureDocRoot() 以面板 root 身份 mkdir/chown/chgrp。
# doc_root 通常位于站点用户可写的 vhost 主目录下，站点用户可先把它换成
# 软链：旧实现 is_dir() 跟随软链后直接 chown，等于把软链目标（如 /etc）
# 的属主改成站点 uid，签/续证书这种常规后台动作即可被利用来提权。
# 探针执行真实 ensureDocRoot()：软链必须被拒绝；普通目录新建/复用不变。
_acmessl_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_acmessl_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_acmessl_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_extract_method($src, $name)
{
    $p = strpos($src, 'function ' . $name . '(');
    if ($p === false) { return ''; }
    $b = strpos($src, '{', $p);
    $depth = 0;
    for ($i = $b; $i < strlen($src); $i++) {
        if ($src[$i] === '{') { $depth++; }
        elseif ($src[$i] === '}') {
            $depth--;
            if ($depth === 0) { return substr($src, $p, $i - $p + 1); }
        }
    }
    return '';
}
$src = file_get_contents($argv[1]);
$m = ep_extract_method($src, 'ensureDocRoot');
if ($m === '') { fwrite(STDERR, "acmessl_docroot probe_error:method_missing\n"); exit(2); }
eval('class EpAcmesslProbe { ' . $m . ' }');
$work = $argv[2];
@mkdir($work, 0777, true);
$real = $work . '/real';
@mkdir($real, 0777, true);
$link = $work . '/link_existing';
@unlink($link);
@symlink($real, $link);

$o = new EpAcmesslProbe();
$bad = array();

if ($o->ensureDocRoot($link, 1234, 1234)) {
    $bad[] = 'symlink_docroot_accepted';
}

if (function_exists('posix_geteuid') && posix_geteuid() === 0
    && @fileowner($real) === 1234) {
    $bad[] = 'symlink_chown_followed';
}

if (!$o->ensureDocRoot($real, 0, 0)) {
    $bad[] = 'normal_existing_rejected';
}

$new = $work . '/newdir';
if (!$o->ensureDocRoot($new, 0, 0) || !is_dir($new)) {
    $bad[] = 'normal_missing_broken';
}

printf("acmessl_docroot %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _acmessl_out="$(php "$_acmessl_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
    "$_acmessl_tmp/work" 2>&1)"
  _acmessl_rc=$?
  rm -rf -- "$_acmessl_tmp"
  if [ "$_acmessl_rc" -eq 0 ]; then
    ok "证书部署拒绝软链 doc_root，普通目录新建/复用不变"
  else
    bad "证书部署对软链 doc_root 执行 root chown，或普通目录行为异常"
    printf '       acmessl_probe_rc=%s %s\n' "$_acmessl_rc" "$_acmessl_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过证书部署 doc_root 软链校验\n'
fi

# ── 证书部署不得跟随 doc_root 中任意一段父级软链 ─────────────────
# 上一轮已拒绝「最后一段是软链」，但站点用户可替换更高层目录：
# doc_root=/home/ftp/site/tenant/wwwroot 中把 tenant 换成指向 /etc 的软链，
# ensureDocRoot 的 is_link(最后一段) 为假，mkdir/chown 仍会作用到软链目标。
# 探针构造 base/link -> outside，要求 ensureDocRoot 拒绝且不在 outside 下建目录。
_acparent_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_acparent_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_acparent_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_extract_method($src, $name)
{
    $p = strpos($src, 'function ' . $name . '(');
    if ($p === false) { return ''; }
    $b = strpos($src, '{', $p);
    $depth = 0;
    for ($i = $b; $i < strlen($src); $i++) {
        if ($src[$i] === '{') { $depth++; }
        elseif ($src[$i] === '}') {
            $depth--;
            if ($depth === 0) { return substr($src, $p, $i - $p + 1); }
        }
    }
    return '';
}
$src = file_get_contents($argv[1]);
$m = ep_extract_method($src, 'ensureDocRoot');
if ($m === '') { fwrite(STDERR, "acmessl_parent probe_error:method_missing\n"); exit(2); }
eval('class EpAcmesslParentProbe { ' . $m . ' }');
$work = $argv[2];
@mkdir($work . '/base', 0777, true);
@mkdir($work . '/outside', 0777, true);
$link = $work . '/base/link';
@unlink($link);
@symlink($work . '/outside', $link);

$o = new EpAcmesslParentProbe();
$bad = array();

if ($o->ensureDocRoot($link . '/sub', 1234, 1234)) {
    $bad[] = 'parent_symlink_accepted';
}

if (is_dir($work . '/outside/sub')) {
    $bad[] = 'parent_symlink_mkdir_followed';
}

if (function_exists('posix_geteuid') && posix_geteuid() === 0
    && is_dir($work . '/outside/sub') && @fileowner($work . '/outside/sub') === 1234) {
    $bad[] = 'parent_symlink_chown_followed';
}

$nested = $work . '/new/a/b';
if (!$o->ensureDocRoot($nested, 0, 0) || !is_dir($nested)) {
    $bad[] = 'normal_nested_broken';
}

$real = $work . '/real';
@mkdir($real, 0777, true);
if (!$o->ensureDocRoot($real, 0, 0)) {
    $bad[] = 'normal_existing_rejected';
}

printf("acmessl_docroot_parent %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _acparent_out="$(php "$_acparent_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
    "$_acparent_tmp/work" 2>&1)"
  _acparent_rc=$?
  rm -rf -- "$_acparent_tmp"
  if [ "$_acparent_rc" -eq 0 ]; then
    ok "证书部署拒绝 doc_root 任意一段父级软链，普通多级目录创建不变"
  else
    bad "证书部署跟随 doc_root 父级软链建目录/改属主，或普通目录创建异常"
    printf '       acmessl_parent_probe_rc=%s %s\n' "$_acparent_rc" "$_acparent_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过证书部署父级软链校验\n'
fi

# ── 原生证书 API 部署不得跟随 doc_root 软链（root mkdir/chown） ──
# api/control/cert.ctl.php 的 apply/deploy 走另一份 ensureDir()：旧实现直接
# @mkdir($dir,0750,true) 后 chown/chgrp，既跟随最后一段软链，也跟随任意父级
# 软链，与 admin 端修复前同源。这里构造 base/link -> outside 调用真实
# ensureDir()，要求拒绝且站点外不出现新目录。
_certdir_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_certdir_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_certdir_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_extract_method($src, $name)
{
    $p = strpos($src, 'function ' . $name . '(');
    if ($p === false) { return ''; }
    $b = strpos($src, '{', $p);
    $depth = 0;
    for ($i = $b; $i < strlen($src); $i++) {
        if ($src[$i] === '{') { $depth++; }
        elseif ($src[$i] === '}') {
            $depth--;
            if ($depth === 0) { return substr($src, $p, $i - $p + 1); }
        }
    }
    return '';
}
$src = file_get_contents($argv[1]);
$m = ep_extract_method($src, 'ensureDir');
if ($m === '') { fwrite(STDERR, "cert_api_dir probe_error:method_missing\n"); exit(2); }
eval('class EpCertApiDirProbe { ' . $m . ' }');
$work = $argv[2];
@mkdir($work . '/base', 0777, true);
@mkdir($work . '/outside', 0777, true);
$link = $work . '/base/link';
@unlink($link);
@symlink($work . '/outside', $link);

$o = new EpCertApiDirProbe();
$bad = array();

/* 父级软链：link/sub 的父级是软链，旧实现会在 outside 下建出 sub。 */
if ($o->ensureDir($link . '/sub', 1234, 1234)) {
    $bad[] = 'parent_symlink_accepted';
}
if (is_dir($work . '/outside/sub')) {
    $bad[] = 'parent_symlink_mkdir_followed';
}

/* 最后一段软链：旧实现 is_dir() 为真，直接 chown/chgrp 到软链目标。 */
if ($o->ensureDir($link, 1234, 1234)) {
    $bad[] = 'final_symlink_accepted';
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0
    && @fileowner($work . '/outside') === 1234) {
    $bad[] = 'final_symlink_chown_followed';
}

/* 对照组：站点内普通多级目录创建、已存在目录复用必须保持成功。 */
$nested = $work . '/new/a/b';
if (!$o->ensureDir($nested, 0, 0) || !is_dir($nested)) {
    $bad[] = 'normal_nested_broken';
}
$real = $work . '/real';
@mkdir($real, 0777, true);
if (!$o->ensureDir($real, 0, 0)) {
    $bad[] = 'normal_existing_rejected';
}

printf("cert_api_dir %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _certdir_out="$(php "$_certdir_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
    "$_certdir_tmp/work" 2>&1)"
  _certdir_rc=$?
  rm -rf -- "$_certdir_tmp"
  if [ "$_certdir_rc" -eq 0 ]; then
    ok "证书 API 部署拒绝 doc_root 软链（含父级），普通目录创建不变"
  else
    bad "证书 API 部署跟随 doc_root 软链做 root mkdir/chown"
    printf '       cert_api_dir_probe_rc=%s %s\n' "$_certdir_rc" "$_certdir_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过证书 API doc_root 软链校验\n'
fi

# ── 证书分发载荷不得把站点软链读成 root 文件 ──────────────
# certtask 的 scanCertChanges/buildSyncPayload 以 root 身份读取 doc_root 下的
# certificate / certificate_key / access 与 server:// 绑定的 .crt/.key。站点
# 用户可把这些名字换成软链，旧实现 file_get_contents()/filemtime() 直接跟随，
# 把 /etc/shadow 之类读进同步载荷并回写到节点站点目录。探针构造软链调用真实
# buildSyncPayload()/certFileMtime()，要求载荷里没有越界内容、且真实证书照常带上。
_certtask_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_certtask_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_certtask_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_extract_method($src, $name)
{
    $p = strpos($src, 'function ' . $name . '(');
    if ($p === false) { return ''; }
    $b = strpos($src, '{', $p);
    $depth = 0;
    for ($i = $b; $i < strlen($src); $i++) {
        if ($src[$i] === '{') { $depth++; }
        elseif ($src[$i] === '}') {
            $depth--;
            if ($depth === 0) { return substr($src, $p, $i - $p + 1); }
        }
    }
    return '';
}
if (!function_exists('path_has_traversal')) {
    function path_has_traversal($p)
    {
        if (!is_string($p)) { return false; }
        foreach (explode('/', str_replace('\\', '/', $p)) as $seg) {
            if ($seg === '..') { return true; }
        }
        return false;
    }
}
$src = file_get_contents($argv[1]);
$m_payload = ep_extract_method($src, 'buildSyncPayload');
$m_docfile = ep_extract_method($src, 'docFile');
$m_mtime = ep_extract_method($src, 'certFileMtime');
if ($m_payload === '' || $m_mtime === '') { fwrite(STDERR, "certtask_payload probe_error:method_missing\n"); exit(2); }
$GLOBALS['probe_infos'] = array();
function daocall($name, $method, $args)
{
    if ($name === 'vhostinfo' && $method === 'getAll') { return $GLOBALS['probe_infos']; }
    return false;
}
eval('class EpCerttaskProbe {
    private static $sync_vhost_fields = array("name","doc_root","uid","status","subdir","web_quota","log_file","certificate","certificate_key","access");
    ' . $m_docfile . '
    ' . $m_mtime . '
    ' . $m_payload . '
}');

$work = $argv[2];
$doc = $work . '/doc';
@mkdir($doc, 0777, true);
$outside = $work . '/outside';
@mkdir($outside, 0777, true);
file_put_contents($outside . '/secret.txt', "ROOT-ONLY-SECRET");
file_put_contents($doc . '/real.crt', "REAL-CERT");
file_put_contents($doc . '/ssl.key', "REAL-KEY");
file_put_contents($doc . '/access.xml', "<config/>");

$bad = array();
$o = new EpCerttaskProbe();

/* 1) 证书 / 私钥 / access 三个入口都被换成指向站点外的软链。 */
foreach (array('ssl.crt', 'ssl.key', 'access.xml') as $name) {
    @unlink($doc . '/' . $name);
    @symlink($outside . '/secret.txt', $doc . '/' . $name);
}

$GLOBALS['probe_infos'] = array();
$payload = $o->buildSyncPayload(array(
    'name' => 'tenant-a',
    'doc_root' => $doc,
    'access' => 'access.xml',
    'certificate' => 'ssl.crt',
    'certificate_key' => 'ssl.key',
));

foreach (array('certificate', 'certificate_key', 'access') as $key) {
    if (isset($payload[$key])) {
        $bad[] = 'symlink_read_' . $key;
    }
}

if ($o->certFileMtime($doc, 'ssl.crt') !== 0) {
    $bad[] = 'symlink_mtime_read';
}

/* 2) 中间目录是软链时同样不能读出去。 */
@mkdir($doc . '/conf', 0777, true);
@rmdir($doc . '/conf');
@symlink($outside, $doc . '/conf');
file_put_contents($outside . '/chain.crt', "OUTSIDE-CHAIN");
if ($o->certFileMtime($doc, 'conf/chain.crt') !== 0) {
    $bad[] = 'parent_symlink_mtime_read';
}

/* 3) 对照组：真实证书文件必须照常进入载荷，真实 mtime 必须 > 0。 */
@unlink($doc . '/ssl.crt');
file_put_contents($doc . '/ssl.crt', "REAL-CERT");
$GLOBALS['probe_infos'] = array();
$payload2 = $o->buildSyncPayload(array(
    'name' => 'tenant-a',
    'doc_root' => $doc,
    'certificate' => 'ssl.crt',
    'certificate_key' => 'ssl.key',
));

if (!isset($payload2['certificate']) || base64_decode($payload2['certificate']) !== 'REAL-CERT') {
    $bad[] = 'real_cert_dropped';
}
if ($o->certFileMtime($doc, 'ssl.crt') <= 0) {
    $bad[] = 'real_mtime_missing';
}

/* 4) 站点根本身不存在时不得报错，只返回 0 / 空载荷。 */
if ($o->certFileMtime($work . '/nope', 'ssl.crt') !== 0) {
    $bad[] = 'missing_root_mtime';
}

printf("certtask_payload %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _certtask_out="$(php "$_certtask_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/certtask.api.php" \
    "$_certtask_tmp/work" 2>&1)"
  _certtask_rc=$?
  rm -rf -- "$_certtask_tmp"
  if [ "$_certtask_rc" -eq 0 ]; then
    ok "证书分发载荷拒绝读数站点软链指向的 root 文件，真实证书照常同步"
  else
    bad "证书分发载荷跟随站点软链读取站点外文件（root 任意文件读取）"
    printf '       certtask_payload_probe_rc=%s %s\n' "$_certtask_rc" "$_certtask_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过证书分发载荷软链校验\n'
fi

# ── CDN 主节点打包载荷不得把站点软链读成 root 文件 ──────────
# cdnPrimary::read_file_b64() 以 root 身份读取 doc_root 下 certificate /
# certificate_key / access / server:// 引用的 .crt/.key，再 base64 进载荷发往
# 各节点。旧实现 is_file()/file_get_contents() 会跟随站点用户建的软链，把
# /etc/shadow 之类打进 CDN 载荷。探针构造软链调用真实 read_file_b64()：
# 软链必须返回 null，真实文件与 ..x 命名的合法文件必须照常返回 base64。
_cdnread_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_cdnread_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_cdnread_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function ep_extract_method($src, $name)
{
    $p = strpos($src, 'function ' . $name . '(');
    if ($p === false) { return ''; }
    $b = strpos($src, '{', $p);
    $depth = 0;
    for ($i = $b; $i < strlen($src); $i++) {
        if ($src[$i] === '{') { $depth++; }
        elseif ($src[$i] === '}') {
            $depth--;
            if ($depth === 0) { return substr($src, $p, $i - $p + 1); }
        }
    }
    return '';
}
$src = file_get_contents($argv[1]);
$m = ep_extract_method($src, 'read_file_b64');
if ($m === '') { fwrite(STDERR, "cdn_read_b64 probe_error:method_missing\n"); exit(2); }
eval('class EpCdnReadProbe { const MAX_FILE_BYTES = 8388608; ' . $m . ' }');

$work = $argv[2];
$doc = $work . '/doc';
@mkdir($doc, 0777, true);
$outside = $work . '/outside';
@mkdir($outside, 0777, true);
file_put_contents($outside . '/secret.txt', 'ROOT-ONLY-SECRET');
file_put_contents($doc . '/real.crt', 'REAL-CERT');
file_put_contents($doc . '/a..b.xml', 'DOTS-OK');

$bad = array();
$o = new EpCdnReadProbe();

/* 1) 最后一段是软链。 */
@symlink($outside . '/secret.txt', $doc . '/ssl.crt');
if ($o->read_file_b64($doc, 'ssl.crt') !== null) {
    $bad[] = 'symlink_read';
}

/* 2) 中间目录是软链。 */
@symlink($outside, $doc . '/conf');
if ($o->read_file_b64($doc, 'conf/secret.txt') !== null) {
    $bad[] = 'parent_symlink_read';
}

/* 3) 对照组：真实文件与含 .. 的合法文件名必须照常读取。 */
if ($o->read_file_b64($doc, 'real.crt') !== base64_encode('REAL-CERT')) {
    $bad[] = 'real_file_dropped';
}
if ($o->read_file_b64($doc, 'a..b.xml') !== base64_encode('DOTS-OK')) {
    $bad[] = 'dotdot_name_rejected';
}

/* 4) 站点根不存在时只返回 null，不告警。 */
if ($o->read_file_b64($work . '/nope', 'real.crt') !== null) {
    $bad[] = 'missing_root_not_null';
}

printf("cdn_read_b64 %s\n", $bad ? 'BAD:' . implode(',', $bad) : 'all_ok');
exit($bad ? 1 : 0);
PHPEOF
  _cdnread_out="$(php "$_cdnread_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnPrimary.api.php" \
    "$_cdnread_tmp/work" 2>&1)"
  _cdnread_rc=$?
  rm -rf -- "$_cdnread_tmp"
  if [ "$_cdnread_rc" -eq 0 ]; then
    ok "CDN 载荷读取拒绝站点软链，真实文件与 ..x 文件名照常读取"
  else
    bad "CDN 载荷读取跟随站点软链读取站点外文件（root 任意文件读取）"
    printf '       cdn_read_b64_probe_rc=%s %s\n' "$_cdnread_rc" "$_cdnread_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 CDN 载荷读取软链校验\n'
fi

# ── 证书 API 的 acme.sh 目录解析：域名不得穿越出 acmeHome ─────────────
# cert.ctl::getCertDir() 与 admin 端 acmessl::getCertDir() 是同源实现，但只有
# 后者加了域名白名单。域名直接拼成 <acmeHome>/<domain>，`../evil` 会把站点外
# 目录（含其中的 fullchain.cer / *.key）当成证书读出来部署到站点。当前请求
# 入口都先经 parseDomains()/checkDomain() 校验，这里锁死内部实现本身。
_cd_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_cd_tmp" ] && command -v php >/dev/null 2>&1; then
  mkdir -p "$_cd_tmp/work/home/example.com" "$_cd_tmp/work/evil"
  : > "$_cd_tmp/work/home/example.com/fullchain.cer"
  : > "$_cd_tmp/work/evil/fullchain.cer"
  cat > "$_cd_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$start = strpos($src, 'private function getCertDir(');
if ($start === false) exit(2);
$open = strpos($src, '{', $start);
if ($open === false) exit(2);
$depth = 0;
$end = -1;
$len = strlen($src);
for ($i = $open; $i < $len; ++$i) {
    if ($src[$i] === '{') ++$depth;
    elseif ($src[$i] === '}' && --$depth === 0) { $end = $i; break; }
}
if ($end < 0) exit(2);
$m = substr($src, $start, $end - $start + 1);
$m = str_replace('private function', 'public function', $m);
eval('class CertDirProbe { public $acmeHome = ""; ' . $m . ' }');
$p = new CertDirProbe();
$p->acmeHome = $argv[2];
$trav = $p->getCertDir('../evil');
$bare = $p->getCertDir('example.com');
printf("trav=%s bare=%s\n", var_export($trav, true), var_export($bare, true));
exit($trav === false && is_string($bare) ? 0 : 1);
PHPEOF
  _cd_out="$(php "$_cd_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
    "$_cd_tmp/work/home" 2>&1)"
  _cd_rc=$?
  rm -rf -- "$_cd_tmp"
  if [ "$_cd_rc" -eq 0 ]; then
    ok "证书 API 目录解析拒绝穿越域名，普通域名照常命中"
  else
    bad "证书 API 允许 ../ 穿越出 acmeHome 解析证书目录"
    printf '       cert_dir_probe_rc=%s %s\n' "$_cd_rc" "$_cd_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过证书目录穿越校验\n'
fi

# ── 站点迁移备份：root 打包不得跟随站点软链 ─────────────────────────
# shell.whm 的 backup_web_system 以 runas='system'（root）对 ${vhfile:/}* 打包，
# 7z 默认会「跟随」软链把目标内容当普通文件写进归档（实测：站点内 link ->
# /root/.ssh/id_rsa 时，归档里 link 是 A -rw-r--r--，内容是私钥）。站点用户
# 随手建一条软链，root 就会把站点外任意文件塞进迁移包并随迁移传输。
# backup_web（runas=user）同样加了 -snl，保证打包语义一致。
_whm_file="$ROOT/data/kangle/webadmin/shell.whm"
if [ -f "$_whm_file" ]; then
  _whm_ok=1
  grep -A8 "name='backup_web' async" "$_whm_file" | grep -q -- '-snl' || _whm_ok=0
  grep -A4 "name='backup_web_system' async" "$_whm_file" | grep -q -- '-snl' || _whm_ok=0
  if [ "$_whm_ok" -eq 1 ]; then
    ok "站点备份打包使用 -snl，不跟随站点软链读取站点外文件"
  else
    bad "站点备份打包未禁用软链跟随（root 可被打包进程读出任意文件）"
    grep -n "name='backup_web" -A 3 "$_whm_file" | head -12
  fi
else
  bad "缺少 shell.whm，无法校验迁移打包参数"
fi

# 机制验证：同一站点目录，默认跟随 vs -snl 的实际归档差异
_snl_tmp="$(mktemp -d 2>/dev/null || true)"
RT7Z_SNL="$ROOT/data/kangle/bin/7z"
if [ -n "$_snl_tmp" ] && [ -x "$RT7Z_SNL" ]; then
  mkdir -p "$_snl_tmp/site"
  printf 'ROOTSECRETMARK\n' > "$_snl_tmp/secret.txt"
  ln -s "$_snl_tmp/secret.txt" "$_snl_tmp/site/link.txt" 2>/dev/null
  ( cd "$_snl_tmp" && "$RT7Z_SNL" a -t7z follow.7z site >/dev/null 2>&1 ) || true
  ( cd "$_snl_tmp" && "$RT7Z_SNL" a -t7z -snl nolink.7z site >/dev/null 2>&1 ) || true
  _follow_attr="$("$RT7Z_SNL" l -slt "$_snl_tmp/follow.7z" 2>/dev/null | grep -c 'A -rw-r--r--')"
  _nolink_link="$("$RT7Z_SNL" l -slt "$_snl_tmp/nolink.7z" 2>/dev/null | grep -c 'lrwxrwxrwx')"
  _follow_leak="$("$RT7Z_SNL" x -so "$_snl_tmp/follow.7z" 2>/dev/null | grep -c 'ROOTSECRETMARK')"
  _nolink_leak="$("$RT7Z_SNL" x -so "$_snl_tmp/nolink.7z" 2>/dev/null | grep -c 'ROOTSECRETMARK')"
  if [ "$_follow_leak" -ge 1 ] && [ "$_nolink_leak" -eq 0 ] \
      && [ "$_nolink_link" -ge 1 ] && [ "$_follow_attr" -ge 1 ]; then
    ok "7z -snl 实测阻止把软链目标内容写入归档"
  else
    bad "7z -snl 行为不符合预期（无法作为软链跟随的防护）"
    printf '       follow_attr=%s nolink_link=%s follow_leak=%s nolink_leak=%s\n' \
      "$_follow_attr" "$_nolink_link" "$_follow_leak" "$_nolink_leak"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 7z 不可执行，跳过 -snl 行为验证\n'
fi
[ -z "$_snl_tmp" ] || rm -rf -- "$_snl_tmp"

# ── root 侧 WHM 命令模板：路径/库名参数必须加引号 ────────────────────
# shell.whm 的 runas='system' 命令（system_wget / backup_web_system /
# mysql_dumpout_sql_system）里 ${url:...} 是**文本替换**，不加引号就交给
# /bin/sh 分词：安装目录带空格、库名/站点名含元字符时，一个参数会被拆成
# 多个，甚至被当成额外命令执行——而且是以 root 身份。这些值来自面板设置
# 与数据库（历史数据不可控），所以按「必须加引号」约束模板本身。
_shq_file="$ROOT/data/kangle/webadmin/shell.whm"
if [ -f "$_shq_file" ]; then
  _shq_ok=1
  for _pat in \
    "a '\${url:file}' -r -snl" \
    "a '\${url:file}' -si'\${url:dbname}'" \
    "-u '\${url:user}'" \
    "mysql\${exe} --defaults-extra-file='\${url:defaults}' -f -u '\${url:user}'" \
    "--output '\${url:file}' '\${url:url}'"; do
    grep -Fq -- "$_pat" "$_shq_file" || _shq_ok=0
  done
  if [ "$_shq_ok" -eq 1 ]; then
    ok "root 侧 shell.whm 命令对路径/库名参数加了引号"
  else
    bad "root 侧 shell.whm 命令存在未加引号的参数（空格/元字符会拆分或注入）"
    grep -n 'runas=.system' -A 3 "$_shq_file" | head -12
  fi
else
  bad "缺少 shell.whm，无法校验 root 侧命令参数引号"
fi

# ── setSystemFile 的 root chmod 不得跟随站点软链 ────────────────────
# 站点 SSL 部署完成后由 admin/cert API 以 root 调 setSystemFile() 把
# ssl.crt/ssl.key 收紧到 0600。chmod 会跟随软链：站点用户在这两步之间把
# ssl.key 换成指向 /etc/passwd 的链接，root 的 chmod 就会把站点外文件改成
# 0600（系统账户文件不可读，登录直接失败）。软链必须拒绝。
_ssf_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_ssf_tmp" ] && command -v php >/dev/null 2>&1; then
  mkdir -p "$_ssf_tmp/doc"
  printf 'k' > "$_ssf_tmp/doc/ssl.key"
  chmod 0644 "$_ssf_tmp/doc/ssl.key"
  printf 'p' > "$_ssf_tmp/secret.txt"
  chmod 0644 "$_ssf_tmp/secret.txt"
  ln -s "$_ssf_tmp/secret.txt" "$_ssf_tmp/doc/link.key" 2>/dev/null
  cat > "$_ssf_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
function is_win() { return false; }
$src = file_get_contents($argv[1]);
$start = strpos($src, 'public function setSystemFile(');
if ($start === false) exit(2);
$open = strpos($src, '{', $start);
if ($open === false) exit(2);
$depth = 0;
$end = -1;
$len = strlen($src);
for ($i = $open; $i < $len; ++$i) {
    if ($src[$i] === '{') ++$depth;
    elseif ($src[$i] === '}' && --$depth === 0) { $end = $i; break; }
}
if ($end < 0) exit(2);
eval('class SsfProbe { ' . substr($src, $start, $end - $start + 1) . ' }');
$p = new SsfProbe();
$dir = $argv[2];
$okReal = $p->setSystemFile('vh', $dir . '/doc', array('ssl.key'));
$realMode = substr(sprintf('%o', fileperms($dir . '/doc/ssl.key')), -4);
$okLink = $p->setSystemFile('vh', $dir . '/doc', array('link.key'));
$linkMode = substr(sprintf('%o', fileperms($dir . '/secret.txt')), -4);
printf("real=%s mode=%s link=%s linkmode=%s\n",
    var_export($okReal, true), $realMode, var_export($okLink, true), $linkMode);
/* 正常文件必须收紧到 0600；软链必须被拒绝且目标权限保持不变。 */
exit($okReal === true && $realMode === '0600' && $okLink === false && $linkMode === '0644' ? 0 : 1);
PHPEOF
  _ssf_out="$(php "$_ssf_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/vhost.api.php" \
    "$_ssf_tmp" 2>&1)"
  _ssf_rc=$?
  rm -rf -- "$_ssf_tmp"
  if [ "$_ssf_rc" -eq 0 ]; then
    ok "证书权限收紧拒绝软链，正常文件仍为 0600"
  else
    bad "root chmod 跟随站点软链改掉站点外文件权限"
    printf '       set_system_file_probe_rc=%s %s\n' "$_ssf_rc" "$_ssf_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 setSystemFile 软链校验\n'
fi

# ── ep_doc_file：站点内文件解析必须留在站点根内 ──────────────────────
# CDN 同步以 root 读取 doc_root/access、certificate 等站点文件。这些文件由
# 站点用户掌控，可直接换成软链或把中间目录换成软链，把 /root/.ssh/id_rsa
# 读进同步载荷。ep_doc_file() 必须拒绝软链、`..`、绝对路径与 realpath 越界。
_docf_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_docf_tmp" ] && command -v php >/dev/null 2>&1; then
  mkdir -p "$_docf_tmp/doc" "$_docf_tmp/outside"
  printf 'ok' > "$_docf_tmp/doc/access.xml"
  printf 'secret' > "$_docf_tmp/secret.txt"
  printf 'x' > "$_docf_tmp/outside/x.xml"
  ln -s "$_docf_tmp/secret.txt" "$_docf_tmp/doc/link.xml" 2>/dev/null
  ln -s "$_docf_tmp/outside" "$_docf_tmp/doc/sub" 2>/dev/null
  cat > "$_docf_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$start = strpos($src, 'function ep_doc_file(');
if ($start === false) exit(2);
$open = strpos($src, '{', $start);
if ($open === false) exit(2);
$depth = 0;
$end = -1;
$len = strlen($src);
for ($i = $open; $i < $len; ++$i) {
    if ($src[$i] === '{') ++$depth;
    elseif ($src[$i] === '}' && --$depth === 0) { $end = $i; break; }
}
if ($end < 0) exit(2);
eval(substr($src, $start, $end - $start + 1));
$doc = $argv[2] . '/doc';
$real = ep_doc_file($doc, 'access.xml');
$link = ep_doc_file($doc, 'link.xml');
$sub = ep_doc_file($doc, 'sub/x.xml');
$trav = ep_doc_file($doc, '../secret.txt');
$abs = ep_doc_file($doc, '/etc/passwd');
printf("real=%s link=%s sub=%s trav=%s abs=%s\n",
    var_export($real !== false, true), var_export($link, true),
    var_export($sub, true), var_export($trav, true), var_export($abs, true));
exit($real !== false && $link === false && $sub === false
    && $trav === false && $abs === false ? 0 : 1);
PHPEOF
  _docf_out="$(php "$_docf_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
    "$_docf_tmp" 2>&1)"
  _docf_rc=$?
  # CDN 同步的 5 处 access 读取都必须走该入口
  _docf_use="$(grep -c 'ep_doc_file(' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php")"
  rm -rf -- "$_docf_tmp"
  if [ "$_docf_rc" -eq 0 ] && [ "$_docf_use" -ge 5 ]; then
    ok "站点内文件解析拒绝软链/穿越，CDN 同步读取全部走该入口"
  else
    bad "站点内文件解析可被软链/穿越带出站点根，或被 CDN 同步绕过"
    printf '       ep_doc_file_probe_rc=%s use=%s %s\n' "$_docf_rc" "$_docf_use" "$_docf_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 ep_doc_file 校验\n'
fi

# ── ep_dir_no_symlink：root 写入的落点目录不能是软链 ──────────────────
# 站点迁移用 root 的 wget -O 把归档写到 doc_root/<账号>.web.7z。站点用户把
# 自己目录改名再建同名软链后，root 会顺着软链覆盖 /etc 下的文件，因此落点
# 目录从 / 起逐段都必须不是软链。
_dirs_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_dirs_tmp" ] && command -v php >/dev/null 2>&1; then
  mkdir -p "$_dirs_tmp/real/deep" "$_dirs_tmp/target"
  ln -s "$_dirs_tmp/target" "$_dirs_tmp/linkdir" 2>/dev/null
  mkdir -p "$_dirs_tmp/nested" && ln -s "$_dirs_tmp/real" "$_dirs_tmp/nested/sub" 2>/dev/null
  cat > "$_dirs_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$start = strpos($src, 'function ep_dir_no_symlink(');
if ($start === false) exit(2);
$open = strpos($src, '{', $start);
if ($open === false) exit(2);
$depth = 0;
$end = -1;
$len = strlen($src);
for ($i = $open; $i < $len; ++$i) {
    if ($src[$i] === '{') ++$depth;
    elseif ($src[$i] === '}' && --$depth === 0) { $end = $i; break; }
}
if ($end < 0) exit(2);
eval(substr($src, $start, $end - $start + 1));
$w = $argv[2];
$real = ep_dir_no_symlink($w . '/real/deep');
$link = ep_dir_no_symlink($w . '/linkdir');
$nest = ep_dir_no_symlink($w . '/nested/sub');
$miss = ep_dir_no_symlink($w . '/nope');
printf("real=%s link=%s nested=%s missing=%s\n",
    var_export($real !== false, true), var_export($link, true),
    var_export($nest, true), var_export($miss, true));
exit($real !== false && $link === false && $nest === false && $miss === false ? 0 : 1);
PHPEOF
  _dirs_out="$(php "$_dirs_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
    "$_dirs_tmp" 2>&1)"
  _dirs_rc=$?
  _dirs_use="$(grep -c 'ep_dir_no_symlink(' "$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php")"
  rm -rf -- "$_dirs_tmp"
  if [ "$_dirs_rc" -eq 0 ] && [ "$_dirs_use" -ge 1 ]; then
    ok "迁移写入落点拒绝软链目录/文件，真实目录照常返回"
  else
    bad "迁移写入可顺着站点软链覆盖站点外文件"
    printf '       ep_dir_no_symlink_probe_rc=%s use=%s %s\n' "$_dirs_rc" "$_dirs_use" "$_dirs_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过 ep_dir_no_symlink 校验\n'
fi

# ── cdnSlave 附加证书文件名不得占用站点命名空间 ──────────────────────
# 从节点把载荷里的 certs 写进共享 access 目录。'@<节点>_<站点>.*' 是各站点
# access/cert/key 的命名空间，允许对端用附加证书写进去，就能覆盖任意站点的
# 接入配置或证书（流量劫持）。附加证书只应是 <域名>.crt/.key 这类全局名。
_exc_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_exc_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_exc_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$get = function ($name) use ($src) {
    $start = strpos($src, 'private function ' . $name . '(');
    if ($start === false) return false;
    $open = strpos($src, '{', $start);
    if ($open === false) return false;
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; ++$i) {
        if ($src[$i] === '{') ++$depth;
        elseif ($src[$i] === '}' && --$depth === 0) return substr($src, $start, $i - $start + 1);
    }
    return false;
};
$m1 = $get('extra_cert_name');
$m2 = $get('safe_filename');
if ($m1 === false || $m2 === false) exit(2);
$m1 = str_replace('private function', 'public function', $m1);
$m2 = str_replace('private function', 'public function', $m2);
eval('class CdnCertProbe { ' . $m2 . "\n" . $m1 . ' }');
$p = new CdnCertProbe();
$ok = $p->extra_cert_name('example.com.crt');
$own = $p->extra_cert_name('@node1_site1.xml');
$ownKey = $p->extra_cert_name('@node1_site1.key');
$bad = $p->extra_cert_name('evil.php');
printf("ok=%s own=%s ownkey=%s bad=%s\n",
    var_export($ok, true), var_export($own, true),
    var_export($ownKey, true), var_export($bad, true));
exit($ok === 'example.com.crt' && $own === false && $ownKey === false && $bad === false ? 0 : 1);
PHPEOF
  _exc_out="$(php "$_exc_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php" 2>&1)"
  _exc_rc=$?
  rm -rf -- "$_exc_tmp"
  if [ "$_exc_rc" -eq 0 ]; then
    ok "附加证书文件名不得占用 @节点_站点 命名空间"
  else
    bad "附加证书可覆盖任意站点的 access/证书（跨站点劫持）"
    printf '       extra_cert_probe_rc=%s %s\n' "$_exc_rc" "$_exc_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过附加证书命名空间校验\n'
fi

# ── 迁移归档不得落在面板 web 根 ──────────────────────────────────────
# api/control/migrate.ctl.php 的 migrate_hello_vh_web/sql 以 root 打包整站或
# 数据库，save_dir 原先是 nodewww/webftp/ —— 面板自己的文档根。归档（源码、
# 配置、站点私钥、库导出）因此成为可直接下载的静态文件，且下载端
# migrate_down() 只从 tmp 取文件，路径本就不一致。
_mig_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_mig_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_mig_tmp/probe.php" <<'PHPEOF'
<?php
if (!function_exists('ep_session_release_lock')) { function ep_session_release_lock() { return true; } }
$src = file_get_contents($argv[1]);
$save = $argv[2] . '/tmp/';
define('TMP_FILE_DIR', $save);
$start = strpos($src, 'private function migrateSaveDir(');
if ($start === false) exit(2);
$open = strpos($src, '{', $start);
if ($open === false) exit(2);
$depth = 0;
$len = strlen($src);
$end = -1;
for ($i = $open; $i < $len; ++$i) {
    if ($src[$i] === '{') ++$depth;
    elseif ($src[$i] === '}' && --$depth === 0) { $end = $i; break; }
}
if ($end < 0) exit(2);
$m = str_replace('private function', 'public function', substr($src, $start, $end - $start + 1));
eval('class MigDirProbe { ' . $m . ' }');
$p = new MigDirProbe();
$dir = $p->migrateSaveDir();
$mode = is_dir($dir) ? substr(sprintf('%o', fileperms($dir)), -4) : 'none';
printf("dir=%s mode=%s\n", var_export($dir, true), $mode);
exit($dir === $save && is_dir($dir) && $mode === '0700' ? 0 : 1);
PHPEOF
  _mig_out="$(php "$_mig_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/api/control/migrate.ctl.php" \
    "$_mig_tmp" 2>&1)"
  _mig_rc=$?
  # 静态断言：不得再把 save_dir 指回面板 web 根
  _mig_webroot="$(grep -c "safe_dir'] . '../nodewww/webftp/'" \
    "$ROOT/data/kangle/nodewww/webftp/api/control/migrate.ctl.php")"
  rm -rf -- "$_mig_tmp"
  if [ "$_mig_rc" -eq 0 ] && [ "$_mig_webroot" -eq 0 ]; then
    ok "迁移归档落在 tmp 目录（0700），不再写入面板 web 根"
  else
    bad "迁移归档仍在面板 web 根，整站备份/数据库导出可被直接下载"
    printf '       migrate_save_dir_rc=%s webroot=%s %s\n' "$_mig_rc" "$_mig_webroot" "$_mig_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过迁移归档落点校验\n'
fi

# ── 私钥 HTTP 防护规则：覆盖 Windows 去尾点写法 ──────────────────────
# config.xml 用 acl_reg_path 拒绝 .key 下载。Windows 会剥掉文件名末尾的点，
# 请求 ssl.key. 实际读到的就是 ssl.key；只锚定 [.]key$ 的规则在 Windows 节点上
# 会把私钥发给任意访客（泛域名证书私钥泄露即影响同证书的所有站点）。
_deny_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_deny_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_deny_tmp/probe.php" <<'PHPEOF'
<?php
$cfg = file_get_contents($argv[1]);
if (!preg_match("/acl_reg_path\s+nc='1' path='([^']+)'/", $cfg, $m)) exit(2);
$re = $m[1];
/* kangle 的 path 值是「/包裹」的模式片段（没有结尾分隔符），换 # 分隔并追加 i。 */
$full = '#' . trim($re, '/') . '#i';
$must_deny = array('/ssl.key', '/SSL.KEY', '/a/b.example.com.key', '/ssl.key.');
$must_pass = array('/ssl.key.jpg', '/index.php', '/certs/chain.crt');
$bad = array();
foreach ($must_deny as $p) {
    if (!preg_match($full, $p)) $bad[] = 'allow:' . $p;
}
foreach ($must_pass as $p) {
    if (preg_match($full, $p)) $bad[] = 'deny:' . $p;
}
printf("re=%s bad=%s\n", $re, implode(',', $bad));
exit(count($bad) === 0 ? 0 : 1);
PHPEOF
  _deny_out="$(php "$_deny_tmp/probe.php" "$ROOT/data/kangle/etc/config.xml" 2>&1)"
  _deny_rc=$?
  rm -rf -- "$_deny_tmp"
  if [ "$_deny_rc" -eq 0 ]; then
    ok "私钥 HTTP 防护覆盖 ssl.key 与 Windows 去尾点写法"
  else
    bad "私钥防护规则漏掉去尾点/大小写写法，Windows 节点可下载私钥"
    printf '       key_deny_probe_rc=%s %s\n' "$_deny_rc" "$_deny_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过私钥下载防护校验\n'
fi

# 迁移中转包落在站点 doc_root（<账号>.web.7z 含整站源码与 ssl.key，<账号>.sql.7z
# 是整库导出），而 .7z 在静态缓存白名单里会被直接下发并公共缓存一年。迁移完成前
# 或中断后，任何访客都能整包下载；这两个名字是面板保留产物，全局访问表必须拒绝。
_mig_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_mig_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_mig_tmp/probe.php" <<'PHPEOF'
<?php
$cfg = file_get_contents($argv[1]);
if (!preg_match_all("/acl_reg_path\s+nc='1' path='([^']+)'/", $cfg, $m)) exit(2);
$re = '';
foreach ($m[1] as $p) {
    /* 只取与本类产物相关的规则，避免误取同一访问表里的其他 deny 规则。 */
    if (strpos($p, '7z') !== false) { $re = $p; break; }
}
if ($re === '') exit(2);
$full = '#' . trim($re, '/') . '#i';
/* nc='1' 在 kangle 里是忽略大小写；末尾 [.]*$ 覆盖 Windows 去尾点写法。 */
$must_deny = array('/t.web.7z', '/T.WEB.7Z', '/a/b/t.sql.7z', '/t.web.7z.');
$must_pass = array('/t.zip', '/index.php', '/t.web.7z.txt', '/a.web.zip');
$bad = array();
foreach ($must_deny as $p) {
    if (!preg_match($full, $p)) $bad[] = 'allow:' . $p;
}
foreach ($must_pass as $p) {
    if (preg_match($full, $p)) $bad[] = 'deny:' . $p;
}
printf("re=%s bad=%s\n", $re, implode(',', $bad));
exit(count($bad) === 0 ? 0 : 1);
PHPEOF
  _mig_out="$(php "$_mig_tmp/probe.php" "$ROOT/data/kangle/etc/config.xml" 2>&1)"
  _mig_rc=$?
  rm -rf -- "$_mig_tmp"
  if [ "$_mig_rc" -eq 0 ]; then
    ok "迁移中转包（*.web.7z / *.sql.7z）禁止 HTTP 下载"
  else
    bad "迁移中转包可被 HTTP 直下（整站源码与整库导出泄露）"
    printf '       migrate_deny_probe_rc=%s %s\n' "$_mig_rc" "$_mig_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过迁移包下载防护校验\n'
fi

# 站点权限库（doc_root/access.xml.db）由站点用户完全掌控，而面板以 root 打开它。
# 站点用户删掉面板建好的库、换成一个指向其它租户库或 root 级库的软链后，面板
# 仍会 CREATE TABLE / DELETE / INSERT —— 一条租户可控的软链就换到了 root 对任意
# SQLite 库的写权限。这里直接对 FileAccess::safeDbFile() 做落点判定：软链、目录、
# FIFO、越界 realpath 一律拒绝，正常普通文件必须原样放行（避免误伤功能）。
_fadb_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_fadb_tmp" ] && command -v php >/dev/null 2>&1; then
  mkdir -p "$_fadb_tmp/site/wwwroot" "$_fadb_tmp/other"
  : > "$_fadb_tmp/site/wwwroot/access.xml.db"
  : > "$_fadb_tmp/other/access.xml.db"
  cat > "$_fadb_tmp/probe.php" <<'PHPEOF'
<?php
require $argv[1];
$tmp = $argv[2];
if (!method_exists('FileAccess', 'safeDbFile')) {
    fwrite(STDERR, "safe_db_guard_missing\n");
    exit(2);
}
$bad = array();
$site = $tmp . '/site/wwwroot';
$other = $tmp . '/other/access.xml.db';

/* 1) 正常站点：普通文件的库必须被接受（放行口径 = 真实路径）。 */
$ok = FileAccess::safeDbFile($site);
$real = realpath($site . '/access.xml.db');
if ($ok !== $real) {
    $bad[] = 'normal_rejected:' . $ok;
}

/* 2) 站点把库换成软链（指向其它租户/root 库）——必须拒绝。 */
@unlink($site . '/access.xml.db');
@symlink($other, $site . '/access.xml.db');
if (FileAccess::safeDbFile($site) !== '') {
    $bad[] = 'symlink_accepted';
}

/* 3) 悬空软链（目标不存在）同样不能被当成「库不存在，新建」。 */
@unlink($site . '/access.xml.db');
@symlink($tmp . '/nope.db', $site . '/access.xml.db');
if (FileAccess::safeDbFile($site) !== '') {
    $bad[] = 'dangling_symlink_accepted';
}

/* 4) 同名字段被换成目录 / FIFO：不是普通文件，必须拒绝。 */
@unlink($site . '/access.xml.db');
@mkdir($site . '/access.xml.db');
if (FileAccess::safeDbFile($site) !== '') {
    $bad[] = 'directory_accepted';
}
@rmdir($site . '/access.xml.db');
if (function_exists('posix_mkfifo') && @posix_mkfifo($site . '/access.xml.db', 0600)) {
    if (FileAccess::safeDbFile($site) !== '') {
        $bad[] = 'fifo_accepted';
    }
    @unlink($site . '/access.xml.db');
}

/* 5) 库不存在（首次使用）：仍要给出可写落点，功能不能被误伤。 */
if (FileAccess::safeDbFile($site) !== $site . '/access.xml.db') {
    $bad[] = 'missing_db_rejected';
}

/* 6) doc_root 本身异常：穿越段、相对路径、反斜杠一律拒绝。 */
foreach (array($site . '/../wwwroot', 'relative/path', $tmp . '\\site', '') as $weird) {
    if (FileAccess::safeDbFile($weird) !== '') {
        $bad[] = 'bad_docroot_accepted:' . rawurlencode($weird);
    }
}

printf("bad=%s\n", implode(',', $bad));
exit(count($bad) === 0 ? 0 : 1);
PHPEOF
  _fadb_out="$(php "$_fadb_tmp/probe.php" \
    "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" "$_fadb_tmp" 2>&1)"
  _fadb_rc=$?
  rm -rf -- "$_fadb_tmp"
  if [ "$_fadb_rc" -eq 0 ]; then
    ok "站点权限库落点拒绝租户可控软链/目录/FIFO，正常库不受影响"
  else
    bad "站点权限库可被站点用户换成软链，root 会打开并写入任意 SQLite 库"
    printf '       fileaccess_db_probe_rc=%s %s\n' "$_fadb_rc" "$_fadb_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过站点权限库落点校验\n'
fi

# 面板建站时把每个站点的访问日志写到 doc_root/logs/access.log（站点打包用
# -xr0!logs 排除，也印证该目录就在站点根内）。log 在静态资源缓存白名单里，
# 而 3312 的 sql|log|... deny 链只作用于面板端口：站点端口上 /logs/access.log
# 会被当静态文件直接下发并公共缓存一年（访客 IP、含 token 的完整 URL、Referer）。
# 规则必须落在全局请求表且不带 acl_listen_ports（带端口就把站点端口又放开了）。
_logs_tmp="$(mktemp -d 2>/dev/null || true)"
if [ -n "$_logs_tmp" ] && command -v php >/dev/null 2>&1; then
  cat > "$_logs_tmp/probe.php" <<'PHPEOF'
<?php
$x = @simplexml_load_file($argv[1]);
if (!$x) { fwrite(STDERR, "config_not_well_formed\n"); exit(2); }
$found = null;
$limited = false;
foreach ($x->xpath('//request/table/chain') as $chain) {
    foreach ($chain->children() as $name => $node) {
        if ($name !== 'acl_reg_path') continue;
        $p = strval($node['path']);
        /* 只认与 logs 目录相关的路径规则，避免误取私钥/迁移包等其他 deny 规则。 */
        if ($p === '' || strpos($p, 'logs') === false) continue;
        $found = $p;
        foreach ($chain->children() as $sub => $unused) {
            if ($sub === 'acl_listen_ports') { $limited = true; }
        }
        break 2;
    }
}
if ($found === null) exit(2);
/* kangle 的 path 值直接就是正则片段（不带定界符），用 # 定界并追加 i 复现 nc='1'。 */
$full = '#' . $found . '#i';
$must_deny = array('/logs/access.log', '/LOGS/ACCESS.LOG', '/logs/2026/access.log.1.gz', '/a/logs/b.txt',
    '/backup/site_20260101_120000.web.7z', '/BACKUP/a.zip');
$must_pass = array('/index.php', '/blog/logs.html', '/logs', '/assets/app.js', '/blog/backup.html');
$bad = array();
foreach ($must_deny as $p) {
    if (!preg_match($full, $p)) { $bad[] = 'allow:' . $p; }
}
foreach ($must_pass as $p) {
    if (preg_match($full, $p)) { $bad[] = 'deny:' . $p; }
}
if ($limited) { $bad[] = 'port_limited'; }
printf("re=%s bad=%s\n", $found, implode(',', $bad));
exit(count($bad) === 0 ? 0 : 1);
PHPEOF
  _logs_out="$(php "$_logs_tmp/probe.php" "$ROOT/data/kangle/etc/config.xml" 2>&1)"
  _logs_rc=$?
  rm -rf -- "$_logs_tmp"
  if [ "$_logs_rc" -eq 0 ]; then
    ok "面板保留目录（/logs/、/backup/）禁止 HTTP 下载且规则不限端口"
  else
    bad "面板保留目录可被任意访客下载（访问日志 / 站点备份泄露）"
    printf '       logs_deny_probe_rc=%s %s\n' "$_logs_rc" "$_logs_out"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 php，跳过站点访问日志下载防护校验\n'
fi

# ── 第 55 轮：外部调用超时 / 并发写 / 节点同步 / 探测健壮性 ──
# 健康探测：HTTP 跟随跳转限定协议、响应体截断上限、ping OS 级超时。
grep -Fq 'CURLOPT_REDIR_PROTOCOLS' "$ROOT/data/kangle/nodewww/webftp/framework/api/healthprobe.api.php" \
  && grep -Fq 'CURLOPT_WRITEFUNCTION' "$ROOT/data/kangle/nodewww/webftp/framework/api/healthprobe.api.php" \
  && grep -Fq 'EP_PROBE_TIMEOUT' "$ROOT/data/kangle/nodewww/webftp/framework/api/healthprobe.api.php" \
  && ok "健康探测限制跳转协议/响应体上限并给 ping 加超时" \
  || bad "健康探测仍可被重定向到非 HTTP 协议/超大响应打爆内存/ping 卡死"
grep -Fq 'EP_PROBE_BIN_TIMEOUT' "$ROOT/data/kangle/nodewww/webftp/framework/api/http3.api.php" \
  && ok "HTTP/3 内核特征探测有 OS 级超时" \
  || bad "HTTP/3 46MB 二进制探测无超时，慢盘会拖死页面"
grep -Fq 'EP_PROBE_BIN_TIMEOUT' "$ROOT/data/kangle/nodewww/webftp/framework/api/webwaf.api.php" \
  && ok "雷池 WAF 内核特征探测有 OS 级超时" \
  || bad "雷池 WAF 二进制探测无超时，慢盘会拖死页面"
# BIND 一键安装脚本无超时：软件源卡死会永久占用 FPM worker。
grep -Fq 'EP_BIND_INSTALL_TIMEOUT' "$ROOT/data/kangle/nodewww/webftp/admin/control/bind.ctl.php" \
  && ok "BIND 安装脚本有 OS 级超时" \
  || bad "BIND 安装脚本无超时，源站卡死会长期占用 FPM worker"
# 文件管理解压清单：带 DOS 属性前缀的软链条目必须同样拒绝。
grep -Fq '[lL][rwxstST-]{9}' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "文件管理解压按独立 token 识别软链条目" \
  || bad "文件管理解压只看首字符，带属性前缀的软链可绕过检查"
# DNS API：跳转协议收敛 + 审计日志轮转与追加同锁。
grep -Fq 'CURLOPT_REDIR_PROTOCOLS' "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
  && grep -Fq "fopen(\$f, 'c+b')" "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
  && grep -Fq 'flock($fp, LOCK_EX)' "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
  && ok "DNS API 跳转仅限 HTTP(S) 且审计日志轮转串行化" \
  || bad "DNS API 可被重定向到非预期协议或并发轮转互相截断日志"
# 原子写落盘前 fsync：掉电后不产生 0 字节配置。
grep -Fq "function_exists('fsync')" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "原子写落盘前 fsync（掉电不产生空配置）" \
  || bad "原子写只 fflush，掉电可能留下空配置文件"
# API 防重放清理不再整秒并发写锁争用。
grep -Fq 'static $last_prune' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "API 防重放清理错峰执行（不再整秒并发 DELETE 争锁）" \
  || bad "API 防重放清理仍按 time()%17===0 引发并发写锁争用"
# CDN 旧接口 nodename/vhost 校验与同步路径原子写。
grep -Fq 'function validNodeName' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && grep -Fq 'invalid nodename' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "CDN 节点同步校验 nodename（阻断 vh.d 路径穿越）" \
  || bad "CDN getflow/getflow2/sync_cdn_domain 未校验 nodename，可路径穿越写文件"
# 流量批量写入同一事务：减少 WAL 提交次数与写锁争用。
grep -Fq '流量批量写入同一事务' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
  && grep -Fq '流量批量写入同一事务' "$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php" \
  && ok "CDN/流量 cron 批量写入合并为单事务" \
  || bad "流量逐条 addFlow 单独提交，站点多时反复刷 WAL 抢占写锁"
# entrypoint：停止信号即时响应、kangle 慢启动轮询、memcached 仅回环且关 UDP。
grep -Fq 'SLEEP_PID' "$ROOT/kangle/entrypoint.sh" \
  && grep -Fq 'sleep 10 &' "$ROOT/kangle/entrypoint.sh" \
  && ok "entrypoint 主循环 sleep 可被停止信号立即打断" \
  || bad "entrypoint 收到 TERM 后需等满 10s sleep 才收敛"
grep -Fq 'kangle_ready' "$ROOT/kangle/entrypoint.sh" \
  && ok "entrypoint 启动轮询等待 kangle 就绪（慢启动不误判失败）" \
  || bad "entrypoint 固定 sleep 2 判断 kangle，低配主机慢启会误退出重启"
[ "$(grep -Fc 'memcached -u root -d -m 64 -l 127.0.0.1 -U 0' "$ROOT/kangle/entrypoint.sh")" -ge 2 ] \
  && ok "memcached 仅监听回环并关闭 UDP（减少暴露与放大面）" \
  || bad "memcached 仍监听全部接口并开启 UDP"

# ── 第 56 轮：节点同步/HTTP 响应上限/缓存原子写/清理错峰 ──
grep -Fq 'EP_PROBE_BIN_TIMEOUT' "$ROOT/data/kangle/nodewww/webftp/framework/api/geo.api.php" \
  && ok "Geo 内核特征探测有 OS 级超时" \
  || bad "Geo 46MB 二进制探测无超时，慢盘会拖死页面"
grep -Fq "stream_get_contents(\$fp, 1048576)" "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && grep -Fq "'max_redirects' => 3" "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && ok "计划任务 URL 请求限制响应体与跳转次数" \
  || bad "计划任务 URL 请求可被超大响应/无限跳转拖垮"
grep -Fq 'CURLOPT_WRITEFUNCTION' "$ROOT/data/kangle/nodewww/webftp/framework/api/notify.api.php" \
  && grep -Fq "stream_get_contents(\$fp, 1048576)" "$ROOT/data/kangle/nodewww/webftp/framework/api/notify.api.php" \
  && grep -Fq "'max_redirects' => 3" "$ROOT/data/kangle/nodewww/webftp/framework/api/notify.api.php" \
  && ok "通知 HTTP 请求限制响应体（1MiB）与回退跳转次数" \
  || bad "通知 HTTP 请求仍可能整包读入超大响应/无限跳转"
grep -Fq 'CURLOPT_WRITEFUNCTION' "$ROOT/data/kangle/nodewww/webftp/framework/lib/curl.lib.php" \
  && grep -Fq '4194304' "$ROOT/data/kangle/nodewww/webftp/framework/lib/curl.lib.php" \
  && ok "Curl 封装响应体截断 4MiB" \
  || bad "Curl 封装仍整包读入远端超大响应"
grep -Fq '8388609' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
  && grep -Fq 'list_vh response too large or unreadable' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
  && grep -Fq "'max_redirects' => 3" "$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php" \
  && ok "CDN list_vh 同步限制响应体 8MiB/跳转次数并校验 SSL" \
  || bad "CDN list_vh 同步仍可能被超大响应/跳转耗尽内存"
grep -Fq 'sync_host_flow invalid host' "$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php" \
  && grep -Fq '8388609' "$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php" \
  && grep -Fq "'max_redirects' => 3" "$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php" \
  && ok "辅节点流量同步校验 host 并限制响应体 8MiB/跳转次数" \
  || bad "sync_host_flow 仍可被畸形 host/超大响应影响"
grep -Fq 'static $last_prune' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ! grep -Fq '($now % 17) === 0' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "文件/DB 两路防重放清理均错峰执行（无 time()%17 整秒争用）" \
  || bad "防重放清理仍按 time()%17===0 整秒并发扫描"
grep -Fq 'invalid domain entry' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && grep -Fq 'invalid domain field' "$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php" \
  && ok "CDN sync_vhost_cdn 域名条目标量校验" \
  || bad "sync_vhost_cdn 域名条目数组值在 PHP 8 会 TypeError 500"
grep -Fq 'EP_NET_TIMEOUT' "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && grep -Fq 'EP_FTP_TIMEOUT' "$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php" \
  && ok "取 MAC 的 ifconfig/ipconfig 与 pureftpd 重启均有 OS 级超时" \
  || bad "取 MAC/pureftpd 重启命令无超时，异常时会卡住请求"
grep -Fq ".tmp.' . getmypid()" "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && grep -Fq ".tmp.'.getmypid()" "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && ok "PHP 版本/FPM 扩展探测缓存改为随机临时名原子替换" \
  || bad "探测缓存直接覆盖，并发可读到半截 JSON 触发重复探测"
grep -Fq 'CURLOPT_WRITEFUNCTION' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && grep -Fq '16777216' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && grep -Fq 'curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true)' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && ok "WebDAV/S3 响应体限 16MiB 且 S3 显式校验证书" \
  || bad "WebDAV/S3 仍可能整包读入超大响应或未显式校验证书"

# ── 第 57 轮：DNS/BIND 原子写/节点同步事务/WHM 响应上限/语言包缓存 ──
grep -Fq "\$view_tmp_file = \$view_file . '.tmp.' . getmypid() . '.';" "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && grep -Fq '通过 named-checkzone 校验后再 rename' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "BIND zone 写入统一唯一临时名并先校验后 rename（新建分支不再直写）" \
  || bad "BIND zone 仍共用固定 .tmp 或新建分支绕过 checkZone 直写"
grep -Fq '@chmod($tmp, 0600)' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && grep -Fq '替换 rndc 配置失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "BIND rndc.conf 原子写入并收紧 0600（密钥不落半截配置）" \
  || bad "rndc.conf 仍直接截断写入且未收紧权限"
grep -Fq "\$ip_tmp_file .= '.' . (function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999));" "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ! grep -Fq "\$ip_tmp_file = \$this->ip_file . '.tmp';" "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ok "DNS sync_init 的 ip.conf 写入唯一临时名且首写也走 checkConf+rename" \
  || bad "DNS sync_init 仍共用固定 .tmp 或首次写入绕过 checkConf"
grep -Fq '数据库事务开启失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php" \
  && grep -Fq "daocall('vhost', 'commit') === false" "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php" \
  && grep -Fq '写入站点失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php" \
  && grep -Fq '写入站点域名失败' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php" \
  && ok "cdnSlave 事务开启/提交与站点/域名写库失败均显式回滚并报错" \
  || bad "cdnSlave 仍静默忽略事务/写库失败，主节点误判同步成功"
grep -Fq "'max_redirects' => 3" "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
  && grep -Fq 'stream_get_contents($fp, 33554432)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php" \
  && grep -Fq "'max_redirects' => 3" "$ROOT/data/kangle/nodewww/webftp/framework/lib/whmdom.lib.php" \
  && grep -Fq '33554432' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whmdom.lib.php" \
  && ok "WHM 远程响应限 32MiB 且跳转次数受限" \
  || bad "WHM 远程调用仍可整包读入超大响应/无限跳转"
grep -Fq 'CURLOPT_WRITEFUNCTION' "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
  && grep -Fq '4194304' "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
  && grep -Fq 'CURLOPT_SSL_VERIFYPEER => true' "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
  && grep -Fq '$hw_cap = 524288' "$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php" \
  && ok "DNS API 响应体限 4MiB，华为 IAM 握手显式校验证书并限 512KiB" \
  || bad "DNS API 响应体无上限或 IAM 未显式校验 TLS/协议"
grep -Fq "daddslashes(\$prefix)" "$ROOT/data/kangle/nodewww/webftp/framework/dao/vhost.dao.php" \
  && ok "listVhostNotcdn 前缀参与 SQL 前统一转义" \
  || bad "listVhostNotcdn 仍直接拼接未转义前缀"
grep -Fq '按 locale 进程内缓存合并结果' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && grep -Fq 'if (isset($cache[$locale]))' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "get_lang() 按 locale 缓存合并结果（避免每请求多次重复 array_merge）" \
  || bad "get_lang() 每次调用重复合并整份语言包"

# ── 第 58 轮：凭据 argv 泄露 / PHP-FPM 加固 fail-closed / HTTP 进程有界排空 / cron 日志内存有界 ──
grep -Fq -- "' \"\$mode\" \"\$file\"" "$ROOT/kangle/entrypoint.sh" \
  && ! grep -Fq -- "' \"\$mode\" \"\$file\" \"\$value\"" "$ROOT/kangle/entrypoint.sh" \
  && ok "entrypoint 凭据仅经 stdin 注入，不再把口令放进 PHP argv" \
  || bad "entrypoint inject_secret_php 仍把口令作为 argv 传给 PHP（/proc 可读）"
grep -Fq -- "NP_OPT_CONF" "$ROOT/php-fpm/90-np-opt.sh" \
  && grep -Fq 'np_opt_write_failed' "$ROOT/php-fpm/90-np-opt.sh" \
  && grep -Fq '[ "$np_opt_write_failed" -eq 0 ]' "$ROOT/php-fpm/90-np-opt.sh" \
  && ok "php-fpm 加固生成器写入失败返回非零（交由 set -e 终止启动）" \
  || bad "php-fpm 加固生成器吞掉写入失败，容器可能无隔离继续运行"
grep -Fq 'stream_select($read, $write, $except, $sec, $usec)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/httpclient.php" \
  && grep -Fq '$max_out = 4194304' "$ROOT/data/kangle/nodewww/webftp/framework/lib/httpclient.php" \
  && ! grep -Fq 'stream_get_contents($pipes[1])' "$ROOT/data/kangle/nodewww/webftp/framework/lib/httpclient.php" \
  && ok "HTTP 客户端并发排空 stdout/stderr 且响应体限 4MiB" \
  || bad "HTTP 客户端仍顺序无界读取管道（stderr 死锁 / 超大响应 OOM）"
grep -Fq 'fail_on_out_overflow' "$ROOT/data/kangle/nodewww/webftp/framework/safe_webapp.php" \
  && grep -Fq '8388608, 65536, 120, true' "$ROOT/data/kangle/nodewww/webftp/framework/safe_webapp.php" \
  && ! grep -Fq 'stream_get_contents($pipes[1])' "$ROOT/data/kangle/nodewww/webftp/framework/safe_webapp.php" \
  && ok "应用下载器外部命令并发排空、超时回收且归档清单超限 fail-closed" \
  || bad "应用下载器仍顺序无界读取进程输出（恶意归档可 OOM/挂死）"
grep -Fq '只在内存保留末尾 128KiB 滚动窗口' "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && grep -Fq '$raw = substr($raw, -$keep)' "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && ! grep -Fq '$raw = @shell_exec($cmdline)' "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && ok "计划任务 Shell 输出流式排空并限制内存（不再 shell_exec 整包读入）" \
  || bad "计划任务仍用 shell_exec 无界读取输出，任务刷日志可 OOM"
grep -Fq 'stream_get_contents($fp, 1048576)' "$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php" \
  && ok "计划任务完整日志读取设 1MiB 硬上限" \
  || bad "计划任务完整日志无上限读入内存"
grep -Fq 'ep_write_file_atomic($whm_file_name, $str, 0644)' "$ROOT/data/kangle/nodewww/webftp/framework/api/process.api.php" \
  && ok "easypanel_shell.whm 首次并发生成走原子写（避免半截 XML）" \
  || bad "easypanel_shell.whm 并发首次生成仍可能互相截断"

# ── 第 59 轮：DNS TSIG 私钥隔离 / Geo 探测缓存 single-flight / 远程下载原子化 / 输入与统计边界 ──
grep -Fq 'ep-dnskey-' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && grep -Fq 'escapeshellarg($dir)' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ! grep -Fq -- '-K /tmp' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ! grep -Fq 'key_tmp_dir' "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && ok "dnssec-keygen 改用随机 0700 私有目录并限制密钥文件名（TSIG 不落 /tmp）" \
  || bad "dnssec-keygen 仍把 TSIG 私钥生成在全局可写 /tmp 或未校验输出文件名"
grep -Fq 'stale-while-revalidate' "$ROOT/data/kangle/nodewww/webftp/framework/api/geo.api.php" \
  && grep -Fq 'acquireProbeLock' "$ROOT/data/kangle/nodewww/webftp/framework/api/geo.api.php" \
  && grep -Fq 'LOCK_EX | LOCK_NB' "$ROOT/data/kangle/nodewww/webftp/framework/api/geo.api.php" \
  && grep -Fq 'probe_busy' "$ROOT/data/kangle/nodewww/webftp/framework/api/geo.api.php" \
  && ok "Geo 缓存过期采用 single-flight + 过期旧缓存降级（避免并发全量探测）" \
  || bad "Geo 探测缓存过期时并发请求会同时 grep 46MB 内核并调用 WHM"
grep -Fq 'downloadTempPath' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && grep -Fq 'commitDownload' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && ! grep -Fq 'ftp_get($this->conn, $local' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && ! grep -Fq '@unlink($local)' "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php" \
  && ok "远程存储下载先写随机临时文件，成功后原子替换（失败不留半截/不误删旧文件）" \
  || bad "远程存储下载失败仍会残留半截文件或删除既有本地文件"
grep -Fq "file_get_contents('php://input', false, null, 0, 2097153)" "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && ok "cert API JSON 兜底读取限制 2MiB（先截断再判断）" \
  || bad "cert API php://input 仍无界读入内存"
grep -Fq "memCachedPercent'] = floatval(\$res['memTotal']) != 0" "$ROOT/data/kangle/nodewww/webftp/framework/lib/sysinfo.lib.php" \
  && ok "系统信息 memCachedPercent 除零保护（/proc/meminfo 缺项不 500）" \
  || bad "memCachedPercent 仍可能除零或访问缺失的 meminfo 字段"
grep -Fq 'head -c 8388609 | head -n 200001' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && grep -Fq 'head -c 8388609 | head -n 200001' "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && grep -Fq "bash -o pipefail -c" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && grep -Fq "bash -o pipefail -c" "$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php" \
  && ok "7z 归档清单输出限 8MiB/20 万行且 pipefail 保留失败退出码（超限 fail-closed）" \
  || bad "7z 清单仍无界进入 PHP 数组，海量条目归档可 OOM 或截断后误放行"

# ── 第 60 轮：迁移账号名与 PHP 模块路径参数白名单 ──
grep -Fq "preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', \$vh)" "$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php" \
  && grep -Fq "strpos(\$vh, '..')" "$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php" \
  && ok "迁移控制器账号名收敛为安全白名单（拒绝引号/空格/\$()/分号/穿越）" \
  || bad "迁移账号名仅查斜杠，root 侧 shell.whm 命令可被单引号/元字符逃逸"
grep -Fq 'private function safeVhostName' "$ROOT/data/kangle/nodewww/webftp/framework/api/migrate.api.php" \
  && [ "$(grep -c '\$vh = \$this->safeVhostName(\$vh);' "$ROOT/data/kangle/nodewww/webftp/framework/api/migrate.api.php")" -ge 3 ] \
  && ok "迁移 API zipVhWeb/zipVhSql/migrateComplete 均强制账号名白名单" \
  || bad "迁移 API 仍仅凭 path_is_safe_subpath 接受引号/元字符账号名"
grep -Fq 'function php_valid_version_name' "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && grep -Fq 'function php_valid_site_name' "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && grep -Fq 'if (!php_valid_version_name($version))' "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && grep -Fq 'php_valid_site_name($name)' "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && grep -Fq 'php_valid_site_name(isset($params' "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && ok "PHP 模块版本名/站点名白名单化（tpl_ 路径与 per-site ini 不被穿越/注入）" \
  || bad "PHP 模块仍把未校验版本/站点名拼进 tpl_ 与 per-site ini 路径"

# ── 第 62 轮：站点上传原子落盘 + XML 解析禁网络/外部实体 ──
grep -Fq "is_link(\$tmp) ? false : realpath(\$dir)" "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && grep -Fq 'if (!@rename($tmp, $dest))' "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && grep -Fq "fopen(\$tmp, 'xb')" "$ROOT/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php" \
  && ok "站点上传改同目录随机临时文件 + 'xb' 独占创建 + 写满校验 + 原子 rename（失败保留旧文件，防预置软件链）" \
  || bad "站点上传仍直接截断目标文件，磁盘满/中断会破坏原文件"
grep -Fq 'LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING' "$ROOT/data/kangle/nodewww/webftp/framework/lib/whmdom.lib.php" \
  && grep -Fq 'LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING' "$ROOT/data/kangle/nodewww/webftp/framework/api/webapp.api.php" \
  && [ "$(grep -c "simplexml_load_string(.*LIBXML_NONET" "$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php")" -ge 4 ] \
  && ok "节点/商店/对象存储 XML 解析统一 LIBXML_NONET（禁止外部实体/DTD 网络请求）" \
  || bad "仍有 XML 解析未限制外部实体/网络访问"

# ── 第 63 轮：DNS 线路原子替换 + 面板证书/私钥成对回滚 ──
grep -Fq 'public function viewsReplace($views)' "$ROOT/data/kangle/nodewww/webftp/framework/dao/views.dao.php" \
  && grep -Fq "daocall('views', 'viewsReplace', array(\$views))" "$ROOT/data/kangle/nodewww/webftp/framework/api/dnssync.api.php" \
  && ! grep -Fq "daocall('views', 'viewsDel'" "$ROOT/data/kangle/nodewww/webftp/framework/api/dnssync.api.php" \
  && ! grep -Fq "daocall('views', 'viewsAdd'" "$ROOT/data/kangle/nodewww/webftp/framework/api/dnssync.api.php" \
  && ok "DNS 线路同步改为单事务原子替换（不再先删除后逐条自动提交）" \
  || bad "syncViewAndIp 仍非原子替换 view，失败会留下空表/半套线路"
grep -Fq '随机备份名' "$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php" \
  && grep -Fq 'random_int(1000, 999999)' "$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php" \
  && grep -Fq '@rename($crt_bak, $crtfile)' "$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php" \
  && grep -Fq '@rename($key_bak, $keyfile)' "$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php" \
  && grep -Fq '已恢复原证书' "$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php" \
  && ! grep -Fq '证书替换失败，请检查目录权限' "$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php" \
  && ok "面板证书与私钥成对切换，失败按备份逆序恢复原文件" \
  || bad "security.ctl ssl 仍可能新证书配旧私钥导致面板 TLS 中断"

# ── 第 64 轮：DNS 批量线路单事务 + 证书/私钥成对替换统一随机名与回滚 ──
grep -Fq 'public function viewsAddMany($views)' "$ROOT/data/kangle/nodewww/webftp/framework/dao/views.dao.php" \
  && grep -Fq "daocall('views', 'viewsAddMany', array(\$views))" "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ! grep -Fq "daocall('views', 'viewsAdd', array(\$view))" "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && grep -Fq 'if (is_object($view))' "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ok "DNS sync_init 批量导入线路改单事务（不再逐条自动提交半套入库）" \
  || bad "dns sync_init 仍逐条 viewsAdd 自动提交，失败会留下半套线路"
grep -Fq 'random_int(1000, 999999)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/certpair.php" \
  && grep -Fq "return 'backup_crt';" "$ROOT/data/kangle/nodewww/webftp/framework/lib/certpair.php" \
  && grep -Fq "return 'swap';" "$ROOT/data/kangle/nodewww/webftp/framework/lib/certpair.php" \
  && grep -Fq '@rename($crt_bak, $crt_target)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/certpair.php" \
  && grep -Fq '@rename($key_bak, $key_target)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/certpair.php" \
  && grep -Fq "require_once __DIR__ . '/lib/certpair.php'" "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && ok "证书成对替换统一随机临时/备份名，备份失败中止且切换失败逆序恢复" \
  || bad "证书成对替换仍用 pid-only 备份名或未处理备份失败/回滚"
grep -Fq 'ep_replace_cert_pair(' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && grep -Fq 'ep_replace_cert_pair(' "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && grep -Fq 'ep_replace_cert_pair(' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && grep -Fq 'ep_replace_cert_pair(' "$ROOT/data/kangle/bin/apply_all_acme_certs.php" \
  && ! grep -Fq ".bak.' . getmypid()" "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && ! grep -Fq ".bak.' . getmypid()" "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && ! grep -Fq ".bak.' . getmypid()" "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && ! grep -Fq ".bak.' . getmypid()" "$ROOT/data/kangle/bin/apply_all_acme_certs.php" \
  && ok "面板/API/站点/续期脚本统一走成对替换（不再各自保留 pid-only 旧实现）" \
  || bad "仍有证书部署入口未接入成对替换或残留 pid-only 备份名"

# ── 第 65 轮：备份分卷/FTP 端口注入收敛 + 站点端口绑定事务化 ──
grep -Fq "ep_backup_volume_size(ep_request_str('volumn_size'))" "$ROOT/data/kangle/nodewww/webftp/admin/control/backup.ctl.php" \
  && [ "$(grep -c 'ep_backup_volume_size(' "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php")" -ge 3 ] \
  && ! grep -Fq "' -v' . \$this->setting['volumn_size']" "$ROOT/data/kangle/nodewww/webftp/framework/api/backup.api.php" \
  && ok "备份分卷大小保存与 7z 命令统一纯数字归一化（阻断 shell 注入）" \
  || bad "备份 volumn_size 仍原样拼进 7z shell 命令"
grep -Fq "ep_ftp_normalize_port(ep_request_str('ftp_port'), 21)" "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && grep -Fq "ep_ftp_normalize_pasv_range(ep_request_str('ftp_pasv_port'))" "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && grep -Fq 'ep_ftp_normalize_port($ftp_port_raw, 21)' "$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php" \
  && grep -Fq 'ep_ftp_normalize_pasv_range(' "$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php" \
  && ! grep -Fq "' --bind *,' . \$setting['ftp_port']" "$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php" \
  && ok "FTP 端口/被动范围保存与 pureftpd 脚本生成均归一化（阻断启动脚本注入）" \
  || bad "FTP 端口仍原样写入 /etc/init.d/pureftpd 启动脚本"
grep -Fq 'public function addBind($vhost, $ip, $port)' "$ROOT/data/kangle/nodewww/webftp/framework/dao/vhostinfo.dao.php" \
  && grep -Fq 'return $ok;' "$ROOT/data/kangle/nodewww/webftp/framework/dao/vhostinfo.dao.php" \
  && grep -Fq 'if (!daocall('"'"'vhostinfo'"'"', '"'"'addBind'"'"', array($vh_name, '"'"''"'"', intval($arr['"'"'port'"'"'])))) {' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php" \
  && ok "站点端口绑定重建改单事务并返回 bool（修复 cdnSlave 恒判端口写入失败）" \
  || bad "vhostinfo addBind 仍无返回值/非事务，cdnSlave 同步端口站点必失败"

# ── 第 66 轮：节点配置模板注入收敛 + 证书任务删除事务化 + 首页巡检缓存 ──
grep -Fq "ep_node_dev_normalize(ep_request_str('dev'))" "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && grep -Fq '$php_escape = function ($v)' "$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php" \
  && grep -Fq "\$tpl->assign('db_php', \$db_php)" "$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php" \
  && grep -Fq 'db_php.passwd' "$ROOT/data/kangle/nodewww/webftp/admin/template_config/db_config.conf" \
  && ! grep -Fq '{{$db.' "$ROOT/data/kangle/nodewww/webftp/admin/template_config/db_config.conf" \
  && ok "节点 dev/凭据/日志天数进入模板前收敛转义（阻断 XML/PHP/配置注入）" \
  || bad "节点配置模板仍裸插值 dev/db/skey，可注入生成配置"
grep -Fq 'public function delTask($id)' "$ROOT/data/kangle/nodewww/webftp/framework/dao/certtask.dao.php" \
  && grep -Fq '$this->delTaskLogs($id) === false' "$ROOT/data/kangle/nodewww/webftp/framework/dao/certtask.dao.php" \
  && grep -Fq '$this->rollback();' "$ROOT/data/kangle/nodewww/webftp/framework/dao/certtask.dao.php" \
  && ok "证书分发任务与日志删除改单事务并返回真实结果" \
  || bad "certtask delTask 仍两步自动提交，失败会留下孤儿日志/假失败"
grep -Fq 'db_integrity.cache' "$ROOT/data/kangle/nodewww/webftp/admin/control/index.ctl.php" \
  && grep -Fq '$mtime >= $now - 60' "$ROOT/data/kangle/nodewww/webftp/admin/control/index.ctl.php" \
  && grep -Fq 'ep_write_file_atomic($cache_file' "$ROOT/data/kangle/nodewww/webftp/admin/control/index.ctl.php" \
  && ok "首页数据库完整巡检增加 60 秒缓存（高频刷新不再重复扫库）" \
  || bad "首页仍每次加载都执行 PRAGMA integrity_check 全库扫描"

# ── 第 67 轮：DNS 凭据并发事务 + 默认凭据回填 + 主密钥并发首次生成 ──
DNSAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php"
[ "$(grep -c 'BEGIN IMMEDIATE' "$DNSAPI")" -ge 4 ] \
  && grep -Fq "is_default = (is_array(\$row) && intval(\$row['c']) > 0) ? 0 : 1;" "$DNSAPI" \
  && grep -Fq '设置默认凭据失败：数据库异常' "$DNSAPI" \
  && ok "DNS 凭据首个默认/默认切换/删除回填均在 BEGIN IMMEDIATE 事务内" \
  || bad "DNS 凭据默认值读写仍有并发非原子窗口"
grep -Fq 'DELETE FROM dns_credential WHERE id=?' "$DNSAPI" \
  && grep -Fq 'SELECT id FROM dns_credential ORDER BY id ASC LIMIT 1' "$DNSAPI" \
  && grep -Fq '@fflush($fh)' "$DNSAPI" \
  && grep -Fq 'usleep(10000)' "$DNSAPI" \
  && ok "删除默认凭据自动回填新默认，主密钥首次并发生成短暂重试" \
  || bad "删除默认凭据后无默认可用或主密钥并发首次生成失败"

# ── 第 68 轮：文件管理 root 产物继承站点属主 + 解压覆盖失败回滚 ──
FMAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php"
grep -Fq 'private function adoptMeta(' "$FMAPI" \
  && grep -Fq 'private function adoptTreeMeta(' "$FMAPI" \
  && grep -Fq '$this->adoptMeta($tmp, $meta_ref, $old_mode);' "$FMAPI" \
  && [ "$(grep -c '$this->adoptMeta($target, $meta_ref, $meta_mode);' "$FMAPI")" -ge 2 ] \
  && grep -Fq '$this->adoptMeta($target, dirname($target));' "$FMAPI" \
  && grep -Fq '$this->adoptMeta($out, dirname($out), 0644);' "$FMAPI" \
  && ok "文件写入/上传/建目录/打包/复制均继承站点属主（root 产物不再让站点不可读写）" \
  || bad "文件管理 root 产物仍归 root，站点用户上传后读不到/改不了"
grep -Fq '$prevDir = $tmp . '"'"'/.ep_prev_'"'"' . $this->randToken();' "$FMAPI" \
  && grep -Fq '$this->removeEntry($m['"'"'to'"'"']);' "$FMAPI" \
  && grep -Fq '@rename($m['"'"'prev'"'"'], $m['"'"'to'"'"']);' "$FMAPI" \
  && ok "解压覆盖先备份旧项，失败逆序清理新项并恢复旧项" \
  || bad "解压中途失败仍留下半套覆盖且旧文件无法恢复"

# ── 第 69 轮：解压临时目录 root 锚点隔离 + 分片残留清理节流 ──
FMAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php"
grep -Fq '$stage_base = self::ROOT;' "$FMAPI" \
  && grep -Fq '$root_perms & 0022' "$FMAPI" \
  && grep -Fq "\$tmp = \$stage_base . '/.ep_extract_' . \$this->randToken();" "$FMAPI" \
  && ok "解压临时目录优先建在 root 拥有的站点根（站点用户无法调包成符号链接）" \
  || bad "解压临时目录仍在站点用户可写目录，可被替换为指向 /etc 的软链"
grep -Fq "\$marker = \$base . '/.last_sweep';" "$FMAPI" \
  && grep -Fq '($now - $last) < 3600' "$FMAPI" \
  && ok "分片上传残留目录清理每小时最多一次（大文件上传不再每片全量 glob）" \
  || bad "分片上传每片都全量扫描临时根目录，大文件上传放大磁盘 I/O"

# ── 第 70 轮：模板缓存清理 view_dir 路径穿越 + 软链跟随删除防护 ──
UTILSAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php"
grep -Fq "preg_match('/^[A-Za-z0-9_-]+$/', \$view_dir)" "$UTILSAPI" \
  && grep -Fq "\$view_dir = ep_request_str('view_dir');" "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && grep -Fq "'view_dir' => \$view_dir," "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && ok "模板缓存清理与节点保存均校验 view_dir 单段目录名（阻断 ../../ 任意目录删除）" \
  || bad "view_dir 可含 ../，root 清理缓存会递归删除任意目录"
grep -Fq 'if (is_link($path)) {' "$UTILSAPI" \
  && [ "$(grep -n 'if (is_link($path)) {' "$UTILSAPI" | head -n1 | cut -d: -f1)" -lt "$(grep -n 'if (is_dir($path)) {' "$UTILSAPI" | head -n1 | cut -d: -f1)" ] \
  && ok "模板缓存递归清理先判软链只删链接，不跟随进入外部目录" \
  || bad "delTempleteFile 仍可能跟随软链删除系统目录"

# ── 第 71 轮：站点删除事务化 + phpini 清理路径白名单 ──
VHAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/vhost.api.php"
grep -Fq "daocall('vhostinfo', 'delAllInfo', array(\$name)) === false" "$VHAPI" \
  && grep -Fq "daocall('vhost', 'delVhost', array(\$name)) === false" "$VHAPI" \
  && grep -Fq "daocall('vhost', 'commit', array()) === false" "$VHAPI" \
  && grep -Fq "daocall('vhost', 'rollback', array())" "$VHAPI" \
  && ok "站点信息与站点行删除同事务并检查写入结果，失败回滚不销毁引擎配置" \
  || bad "vhost.del 仍忽略 DAO 删除结果，库删除失败时引擎已销毁形成不一致"
grep -Fq 'function ep_vhost_safe_name(' "$ROOT/data/kangle/nodewww/webftp/framework/runtime.php" \
  && grep -Fq '$safe_name = ep_vhost_safe_name($name);' "$VHAPI" \
  && grep -Fq "@unlink('/vhs/kangle/phpini/php-'.\$safe_name.'.ini');" "$VHAPI" \
  && ! grep -Fq "@unlink('/vhs/kangle/phpini/php-'.\$name.'.ini');" "$VHAPI" \
  && ok "删除 phpini 前校验站点名白名单（阻断 ../ 越界删除）" \
  || bad "vhost.del 仍用未校验站点名拼 phpini 路径，可越界 unlink"

# ── 第 72 轮：DNS 记录/域名表查询索引 ──
grep -Fq "CREATE INDEX IF NOT EXISTS [idx_records_domain_view] ON [records] ([domain] ASC, [view] ASC)" "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && grep -Fq "CREATE INDEX IF NOT EXISTS [idx_domains_server] ON [domains] ([server] ASC)" "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && ok "DNS records(domain,view) 与 domains(server) 幂等补索引（避免解析记录全表扫描）" \
  || bad "DNS 记录/域名按 domain/server 查询仍无索引，高并发解析生成会全表扫描"

# ── 第 73 轮：DNS 记录写库后 zone 发布失败回滚 ──
RECAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/record.api.php"
RECDAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/records.dao.php"
grep -Fq "daocall('records', 'recordAddGetId', array(\$arr))" "$RECAPI" \
  && grep -Fq "daocall('records', 'recordDel', array('id' => intval(\$id), 'domain' => \$arr['domain']));" "$RECAPI" \
  && grep -Fq "public function recordAddGetId(" "$RECDAO" \
  && ok "recordAdd 写 zone 失败会回滚删除新插入记录（不再报失败却留脏记录）" \
  || bad "recordAdd 写 zone 失败后库中仍残留新记录，重试将重复写入"
grep -Fq '$snap = $this->snapshotRecords($arr);' "$RECAPI" \
  && grep -Fq "daocall('records', 'recordRestore', array(\$row));" "$RECAPI" \
  && grep -Fq "daocall('records', 'recordUpdate', array(\$id, \$old));" "$RECAPI" \
  && grep -Fq "REPLACE INTO" "$RECDAO" \
  && ok "recordDel/recordUpdate 写 zone 失败按原快照恢复记录并重试 zone" \
  || bad "recordDel/recordUpdate 写 zone 失败后库与 zone 不一致"

# ── 第 74 轮：域名删除回滚 + named.conf/zone 删除顺序 ──
DOMAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/domain.api.php"
BINDAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php"
DOMDAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/domains.dao.php"
grep -Fq "daocall('domains', 'domainRestore', array(\$old))" "$DOMAPI" \
  && grep -Fq "daocall('records', 'recordRestore', array(\$row))" "$DOMAPI" \
  && grep -Fq "public function domainRestore(" "$DOMDAO" \
  && grep -Fq "(is_scalar(\$row[\$f])" "$DOMDAO" \
  && ok "域名删除 bind 失败时事务化恢复域名行（原 passwd 哈希）与原解析记录" \
  || bad "域名删除 bind 失败后库中域名与解析记录已丢失，接口却报失败"
bind_del_body=$(grep -A48 'public function domainDel(' "$BINDAPI" | grep -v '^--')
wpos=$(printf '%s\n' "$bind_del_body" | grep -n 'writeDomainConfig()' | head -n1 | cut -d: -f1)
upos=$(printf '%s\n' "$bind_del_body" | grep -n 'removeZoneDir(' | head -n1 | cut -d: -f1)
[ -n "$wpos" ] && [ -n "$upos" ] && [ "$wpos" -lt "$upos" ] \
  && ok "bind.domainDel 先写 named.conf 再清理 zone（配置失败不再引用缺失 zone）" \
  || bad "bind.domainDel 先删 zone 后写配置，配置失败会让 BIND reload 失败"

# ── 第 75 轮：域名更新 zone 失败回滚 + 主键/改密入口校验 ──
DOMAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/domain.api.php"
grep -Fq "daocall('domains', 'domainRestore', array(\$old))" "$DOMAPI" \
  && grep -Fq "unset(\$arr['name']);" "$DOMAPI" \
  && grep -Fq "if (\$domain === false || !is_scalar(\$passwd))" "$DOMAPI" \
  && ok "domainUpdate 写 zone 失败恢复旧行且禁止顺手改主键/数组口令" \
  || bad "domainUpdate 失败后库已改或可被改主键，changePasswd 未校验入口"

# ── 第 76 轮：DNS 空域名发布 / 主从清空 / 发布锁 / zone 清理 ──
DNSSYNCAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/dnssync.api.php"
grep -Fq "if (\$domains === null) {" "$BINDAPI" \
  && grep -Fq "if (\$master === null) {" "$BINDAPI" \
  && ! grep -Fq "if (\$domains == null) {" "$BINDAPI" \
  && ! grep -Fq "if (\$master == null) {" "$BINDAPI" \
  && ok "DNS 发布用严格 null 判定，显式空域名数组不再错误回读本地表" \
  || bad "DNS 发布仍用 == null，显式空数组会被当成未传而回读本地表"
grep -Fq "空域名列表不能提前 return true" "$BINDAPI" \
  && ! grep -A12 'private function writeDomainConfigBody' "$BINDAPI" | grep -Fq 'count($domains) <= 0' \
  && grep -Fq "if (!is_array(\$views) || count(\$views) <= 0) {" "$BINDAPI" \
  && ok "删除最后一个域名仍重写空 record.conf 并 reload（不再提前返回）" \
  || bad "空域名列表提前 return true，record.conf 残留已删 zone 引用"
grep -Fq "\$lock = \$this->acquirePublishLock('record.conf');" "$BINDAPI" \
  && grep -Fq "\$lock = \$this->acquirePublishLock('zone:' . strtolower(\$domain));" "$BINDAPI" \
  && grep -Fq "flock(\$fp, LOCK_EX)" "$BINDAPI" \
  && grep -Fq "releasePublishLock(\$lock);" "$BINDAPI" \
  && grep -Fq "finally {" "$BINDAPI" \
  && ok "zone/named.conf 发布持 flock 排他锁并 try/finally 释放，避免旧快照覆盖新配置" \
  || bad "DNS 发布缺少并发锁或释放保障，高并发下可能丢失刚保存的域名"
grep -Fq "空数组也必须下发" "$DNSSYNCAPI" \
  && ! grep -Fq "count(\$info['domains']) <= 0" "$DNSSYNCAPI" \
  && grep -Fq "if (!is_array(\$info['domains'])) {" "$DNSSYNCAPI" \
  && ok "主节点空域名列表仍向从节点下发清空配置，查询失败才中止同步" \
  || bad "主节点空域名列表跳过同步，从节点保留已删除域名继续解析"
grep -Fq "private function removeZoneDir(" "$BINDAPI" \
  && grep -Fq "if (!\$this->removeZoneDir(\$domain)) {" "$BINDAPI" \
  && grep -Fq "if (is_link(\$path) || is_file(\$path)) {" "$BINDAPI" \
  && grep -Fq "真实 zone 文件位于 zonedir/<hash>/<domain>/<view>" "$BINDAPI" \
  && ok "domainDel 清理真实 zone 目录且不跟随软链/异常子目录" \
  || bad "domainDel 仍按错误路径删 zone，真实解析文件永久残留"
grep -Fq "php tests/php/dns_empty_publish_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP dns_empty_publish_test: PASS=" "$ROOT/tests/php/dns_empty_publish_test.php" \
  && ok "dns_empty_publish_test 已注册到 Makefile 并覆盖空域名/主从/锁/清理" \
  || bad "dns_empty_publish_test 未注册到 Makefile"

# ── 第 77 轮：响应过滤关键词批量导入 / 失败恢复 / DAO 事务 ──
FILTERCTL="$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php"
FILTERDAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/filter.dao.php"
grep -Fq '$this->applyFilterChanges($values)' "$FILTERCTL" \
  && grep -Fq 'private function applyFilterChanges($values)' "$FILTERCTL" \
  && ! grep -Fq 'if (!$this->insertResponse($key)) {' "$FILTERCTL" \
  && grep -Fq '$this->writeFilterChain(array_merge($old_values, $add))' "$FILTERCTL" \
  && grep -Fq "daocall('filter', 'addMany', array(\$add))" "$FILTERCTL" \
  && grep -Fq "if (\$v === '' || isset(\$existing[\$v])) {" "$FILTERCTL" \
  && ok "过滤关键词导入批量去重并只重建一次链（消除 O(N²) WHM 调用）" \
  || bad "过滤关键词导入仍逐行重建链或未去重，大文件导入会超时"
grep -Fq "daocall('filter', 'replaceAll', array(\$old_values))" "$FILTERCTL" \
  && grep -Fq 'private function writeFilterChain($values)' "$FILTERCTL" \
  && grep -Fq '旧状态没有关键词：只需确保链不存在，绝不能写入空 content（匹配全部）。' "$FILTERCTL" \
  && ok "过滤链重建失败恢复旧关键词表与原链，空旧值只删链不写空 content" \
  || bad "过滤链重建失败后关键词已入库且旧链被删空"
grep -Fq 'public function addMany(' "$FILTERDAO" \
  && grep -Fq 'public function replaceAll(' "$FILTERDAO" \
  && grep -Fq '$this->safeRollback($in_tx);' "$FILTERDAO" \
  && grep -Fq '$this->delData(null) === false' "$FILTERDAO" \
  && ok "FilterDAO 批量写入/整体替换为单事务并失败回滚" \
  || bad "FilterDAO 缺少事务化批量写入/整体替换，逐条提交放大写锁"
grep -Fq "php tests/php/filter_batch_chain_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP filter_batch_chain_test: PASS=" "$ROOT/tests/php/filter_batch_chain_test.php" \
  && ok "filter_batch_chain_test 已注册到 Makefile 并覆盖批量/恢复/事务" \
  || bad "filter_batch_chain_test 未注册到 Makefile"

# ── 第 78 轮：系统计划任务并发发布锁与 URL 执行边界 ──
ADMINCRONAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php"
grep -Fq 'protected $cron_file = self::CRON_FILE;' "$ADMINCRONAPI" \
  && grep -Fq '$lock = $this->acquireSyncLock();' "$ADMINCRONAPI" \
  && grep -Fq 'return $this->syncLocked();' "$ADMINCRONAPI" \
  && grep -Fq '$this->releaseSyncLock($lock);' "$ADMINCRONAPI" \
  && grep -Fq '@flock($fp, LOCK_EX)' "$ADMINCRONAPI" \
  && ok "系统计划任务 cron.d 发布持 flock 排他锁并 try/finally 释放" \
  || bad "admincron sync 无并发锁，高并发保存会丢失刚添加的任务行"
grep -Fq 'private function validTaskUrl($url)' "$ADMINCRONAPI" \
  && grep -Fq 'if (!$this->validTaskUrl($cmd)) {' "$ADMINCRONAPI" \
  && grep -A8 'private function runUrl($url, $logfile)' "$ADMINCRONAPI" | grep -Fq '$this->validTaskUrl($url)' \
  && grep -Fq 'URL 协议或格式非法（仅支持 http/https）' "$ADMINCRONAPI" \
  && ok "URL 任务入库与执行边界统一仅允许 http/https（阻断 file/php/expect wrapper）" \
  || bad "runUrl 直接 fopen 数据库 URL，历史/改库数据可触发本地协议"
grep -Fq "php tests/php/admincron_sync_guard_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP admincron_sync_guard_test: PASS=" "$ROOT/tests/php/admincron_sync_guard_test.php" \
  && ok "admincron_sync_guard_test 已注册到 Makefile 并覆盖并发锁/URL 边界" \
  || bad "admincron_sync_guard_test 未注册到 Makefile"

# ── 第 79 轮：健康探测执行边界与运行锁统一释放 ──
HEALTHAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/healthprobe.api.php"
grep -Fq "invalid host chars" "$HEALTHAPI" \
  && ! grep -Fq 'A-Za-z0-9_.:\-\x80-\xBF' "$HEALTHAPI" \
  && [ "$(grep -c "if (\$host\[0\] === '-' || !preg_match" "$HEALTHAPI")" -ge 3 ] \
  && ok "健康探测拒绝 '-' 开头 host（阻断 ping 选项注入）并统一 host 校验" \
  || bad "健康探测 host 仍允许 '-' 开头或缺少统一校验"
grep -Fq "preg_match('/[\\x00-\\x20\\x7F]/', \$url)" "$HEALTHAPI" \
  && grep -Fq '#^[A-Za-z][A-Za-z0-9+.\-]*://#' "$HEALTHAPI" \
  && grep -Fq '#^https?://[^/?\#\s]+#i' "$HEALTHAPI" \
  && grep -Fq 'url 仅支持 http/https 协议' "$HEALTHAPI" \
  && grep -Fq 'url 不能包含空白或控制字符' "$HEALTHAPI" \
  && ok "健康探测 URL 在入库与执行边界拒绝空白/控制字符与 file/ftp 等协议" \
  || bad "probeHttp/normalize 仍放行非 http(s) 或含空白控制字符 URL"
grep -A150 'public function run(' "$HEALTHAPI" | grep -Fq 'finally {' \
  && grep -A150 'public function run(' "$HEALTHAPI" | grep -Fq 'flock($lock, LOCK_UN);' \
  && ok "健康探测 run() 用 try/finally 统一释放运行锁" \
  || bad "健康探测 run() 仍手动多分支解锁，异常/新增分支可能漏放锁"
grep -Fq "php tests/php/healthprobe_guard_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP healthprobe_guard_test: PASS=" "$ROOT/tests/php/healthprobe_guard_test.php" \
  && ok "healthprobe_guard_test 已注册到 Makefile 并覆盖边界/锁释放" \
  || bad "healthprobe_guard_test 未注册到 Makefile"

# ── 第 80 轮：通知 Webhook 模板转义/请求头/SMTP IPv6 边界 ──
NOTIFYAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/notify.api.php"
grep -Fq "strpos(\$template, '{title_json}') === false" "$NOTIFYAPI" \
  && grep -Fq "strpos(\$template, '{content_json}') === false" "$NOTIFYAPI" \
  && ok "Webhook 模板校验认可 _json 占位符（不再拒绝合法 JSON 模板）" \
  || bad "validate 只认 {title}/{content}，仅用 _json 占位符的模板无法保存"
grep -Fq '$title_json = $this->jsonString($title);' "$NOTIFYAPI" \
  && grep -Fq '$content_json = $this->jsonString($text);' "$NOTIFYAPI" \
  && grep -Fq '$rendered = strtr($template, array(' "$NOTIFYAPI" \
  && ok "Webhook JSON 模板统一转义且 strtr 一次替换（防字段注入/二次展开）" \
  || bad "Webhook JSON 模板仍裸插内容或可被二次替换，存在 JSON 注入风险"
grep -Fq '[\x00-\x08\x0A-\x1F\x7F]' "$NOTIFYAPI" \
  && grep -Fq '$k = preg_replace(' "$NOTIFYAPI" \
  && ok "Webhook 请求头清理控制字符（含 NUL）且数组路径不拆行注入" \
  || bad "parseHeaders 仍放行控制字符或数组值换行可拆出额外请求头"
grep -Fq 'private function smtpRemote($cfg)' "$NOTIFYAPI" \
  && grep -Fq '$remote = $this->smtpRemote($cfg);' "$NOTIFYAPI" \
  && grep -Fq "\$host = '[' . \$host . ']';" "$NOTIFYAPI" \
  && ok "SMTP IPv6 主机自动加方括号（validate 允许的 ::1 可连接）" \
  || bad "SMTP IPv6 主机拼成 ssl://::1:465 无法解析"
grep -Fq '$title = $this->utf8Safe($title);' "$NOTIFYAPI" \
  && grep -Fq '$text = $this->utf8Safe($text);' "$NOTIFYAPI" \
  && grep -Fq '$fragment = substr($url, $hash);' "$NOTIFYAPI" \
  && grep -Fq 'JSON 模板内会自动做 JSON 字符串转义' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/notify/from.html" \
  && ok "通知入口统一 UTF-8 清洗、GET 查询串避开 fragment，页面说明同步" \
  || bad "通知正文非法字节仍可让 json_encode 返回 false 或 GET 参数落进 fragment"
grep -Fq "php tests/php/notify_template_guard_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP notify_template_guard_test: PASS=" "$ROOT/tests/php/notify_template_guard_test.php" \
  && ok "notify_template_guard_test 已注册到 Makefile 并覆盖模板/头部/SMTP 边界" \
  || bad "notify_template_guard_test 未注册到 Makefile"

# ── 第 81 轮：远程存储路径归一化与 WebDAV/S3 响应边界 ──
REMOTEAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php"
grep -Fq 'protected function normalizeRemotePath($path)' "$REMOTEAPI" \
  && grep -Fq '$root = $this->normalizeRemotePath($this->root);' "$REMOTEAPI" \
  && grep -Fq '$rel = $this->normalizeRemotePath($path);' "$REMOTEAPI" \
  && ok "远程存储 fullPath 归一化 .. 段且不越出 root 边界" \
  || bad "fullPath 仍保留 ../，远端路径/删除可越出配置根目录"
grep -Fq 'private function webdavChildName($href, $self_path)' "$REMOTEAPI" \
  && grep -Fq "\$child_url = \$this->urlFor(\$base_path === '' ? \$name : \$base_path . '/' . \$name);" "$REMOTEAPI" \
  && ! grep -Fq "\$this->request('DELETE', \$href" "$REMOTEAPI" \
  && ok "WebDAV deleteDir 只取单段子项并用 base 重建 URL（阻断绝对 href SSRF/凭据外泄）" \
  || bad "WebDAV deleteDir 仍直接 DELETE 远端返回的 href"
grep -Fq "strpos(\$key_str, \$prefix) !== 0" "$REMOTEAPI" \
  && grep -Fq 'S3 返回的对象不在待删除前缀内，已中止' "$REMOTEAPI" \
  && grep -Fq "S3 Bucket 名称不合法" "$REMOTEAPI" \
  && grep -Fq '$this->scheme = strtolower((string) parse_url($this->endpoint, PHP_URL_SCHEME));' "$REMOTEAPI" \
  && ok "S3 删除仅限当前前缀内 Key，Bucket 白名单与 scheme 小写归一化" \
  || bad "S3 deleteDir 可删除响应返回的前缀外 Key 或 Bucket 未校验"
grep -Fq "php tests/php/remotestorage_path_guard_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP remotestorage_path_guard_test: PASS=" "$ROOT/tests/php/remotestorage_path_guard_test.php" \
  && ok "remotestorage_path_guard_test 已注册到 Makefile 并覆盖路径/响应边界" \
  || bad "remotestorage_path_guard_test 未注册到 Makefile"


# ── 第 82 轮：管理端 gzip 配置注入、CDN IP 校验与审计表探测快路径 ──
ARESP="$ROOT/data/kangle/nodewww/webftp/admin/control/response.ctl.php"
VRESP="$ROOT/data/kangle/nodewww/webftp/vhost/control/response.ctl.php"
VCDN="$ROOT/data/kangle/nodewww/webftp/vhost/control/cdn.ctl.php"
AUDITDAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/audit.dao.php"
grep -Fq "ep_strip_html_chars(filterParam(ep_request_str('gzip')))" "$ARESP" \
  && grep -Fq "ep_strip_html_chars(filterParam(ep_request_str('gzip')))" "$VRESP" \
  && ! grep -Fq 'gzip_input' "$ARESP" \
  && ok "管理端 gzip 与用户端统一剥离引号/尖括号，阻断 kangle XML 属性注入" \
  || bad "管理端 addGzip 仍原样写入 gzip 值，可闭合 acl_header 属性"
grep -Fq "apicall('whitelist', 'validateIp'" "$VCDN" \
  && ! grep -Fq 'is_numeric($strs' "$VCDN" \
  && ! grep -Fq "explode('.', \$str)" "$VCDN" \
  && ok "CDN 封禁 IP 复用 whitelist.validateIp 严格校验（拒绝指数/越界/带符号/越界前缀）" \
  || bad "cdn.ctl checkIp 仍用宽松 is_numeric，非法 IP 可写入 acl_src"
probe_line="$(grep -n "SELECT name FROM sqlite_master" "$AUDITDAO" | head -1 | cut -d: -f1)"
ddl_line="$(grep -nF "'CREATE TABLE IF NOT EXISTS ' . \$t" "$AUDITDAO" | head -1 | cut -d: -f1)"
[[ -n "$probe_line" && -n "$ddl_line" && "$probe_line" -lt "$ddl_line" ]] \
  && grep -Fq 'fetchAll(PDO::FETCH_COLUMN' "$AUDITDAO" \
  && ok "审计表 ensureTable 先做 sqlite_master 只读探测，结构齐全时跳过 4 条 DDL" \
  || bad "audit.dao ensureTable 仍每请求无条件执行 CREATE TABLE/INDEX"
grep -Fq "php tests/php/config_input_guard_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP config_input_guard_test: PASS=" "$ROOT/tests/php/config_input_guard_test.php" \
  && grep -Fq "php tests/php/audit_schema_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP audit_schema_test: PASS=" "$ROOT/tests/php/audit_schema_test.php" \
  && ok "config_input_guard_test / audit_schema_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"
grep -Fq "array('vhost/control/index.ctl.php', 'dbadmin'" "$ROOT/tests/php/polling_session_lock_test.php" \
  && grep -Fq "array('vhost/control/shell.ctl.php', 'restoreweb'" "$ROOT/tests/php/polling_session_lock_test.php" \
  && grep -Fq "array('admin/control/index.ctl.php', 'rebootSystem'" "$ROOT/tests/php/polling_session_lock_test.php" \
  && ok "重型操作 dbadmin/php 切换/模板环境/备份恢复/改密/重启已纳入会话锁释放回归" \
  || bad "本轮新增会话锁释放未纳入 polling_session_lock_test"


# ── 第 83 轮：daemon 参数 shell 注入、缓存清理边界、CDN XML 转义与流量巡检批量化 ──
R83_PROCAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/process.api.php"
R83_VHOSTAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/vhost.api.php"
R83_CDNCTL="$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php"
R83_SHELLAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/shell.api.php"
R83_VINDEX="$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php"
grep -Fq "static \$arg_keys = array('arg1', 'arg2', 'arg3', 'arg4', 'arg5');" "$R83_PROCAPI" \
  && grep -Fq "escapeshellarg(is_scalar(\$v) ? strval(\$v) : '')" "$R83_PROCAPI" \
  && ok "daemon 模板参数白名单 + escapeshellarg（阻断清理 URL/站点名触发 root 命令注入）" \
  || bad "process.daemon 仍原样传参，URL 中 ;/\$() 可在 system 权限注入命令"
R83_CS_LINE="$(grep -n 'if (!is_scalar($url))' "$R83_VHOSTAPI" | head -1 | cut -d: -f1)"
R83_NULL_LINE="$(grep -nF "if (\$vh === null || \$vh === '')" "$R83_VHOSTAPI" | head -1 | cut -d: -f1)"
[[ -n "$R83_CS_LINE" && -n "$R83_NULL_LINE" && "$R83_CS_LINE" -lt "$R83_NULL_LINE" ]] \
  && ok "cleanCacheUrlAllowed 先校验标量/空白再放行内部空 vh 调用" \
  || bad "cleanCacheUrlAllowed 空 vh 早退跳过校验，数组 URL 可触发 TypeError"
grep -Fq "apicall('utils', 'xmlencode'" "$R83_CDNCTL" \
  && grep -Fq "isset(\$_SERVER['SERVER_NAME'])" "$R83_CDNCTL" \
  && grep -Fq "!isset(\$domain['value'], \$domain['name'])" "$R83_CDNCTL" \
  && ok "辅节点 build_vh 对站点/域名/回源串 XML 转义并防护缺失字段" \
  || bad "api cdn.ctl build_vh 仍原样拼 XML，脏数据可破坏整节点 vh.d 配置"
grep -Fq '$flow_by_name' "$R83_SHELLAPI" \
  && ! grep -Fq "apicall('flow', 'getMonthFlow'" "$R83_SHELLAPI" \
  && grep -Fq "apicall('flow', 'getListflow'" "$R83_SHELLAPI" \
  && ok "check_flow 用 getListflow 建索引消除逐站点 getMonthFlow N+1 查询" \
  || bad "shell.api check_flow 仍逐站点查询流量（N+1）"
grep -Fq 'private function kangleInfoCached($ttl = 60)' "$R83_VINDEX" \
  && grep -Fq 'private function subTempleteListCached($node, $templete, $ttl = 300)' "$R83_VINDEX" \
  && grep -Fq '$this->kangleInfoCached();' "$R83_VINDEX" \
  && grep -Fq '$this->subTempleteListCached(' "$R83_VINDEX" \
  && ok "用户首页缓存 kangle 版本/子模板列表并失败回退，减少首页 WHM 往返" \
  || bad "用户首页仍每次刷新请求 core.whm info/list_tvh"
grep -Fq "php tests/php/daemon_shell_guard_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP daemon_shell_guard_test: PASS=" "$ROOT/tests/php/daemon_shell_guard_test.php" \
  && grep -Fq "php tests/php/cdn_xml_guard_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP cdn_xml_guard_test: PASS=" "$ROOT/tests/php/cdn_xml_guard_test.php" \
  && grep -Fq "php tests/php/checkflow_batch_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP checkflow_batch_test: PASS=" "$ROOT/tests/php/checkflow_batch_test.php" \
  && grep -Fq "php tests/php/vhost_index_cache_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP vhost_index_cache_test: PASS=" "$ROOT/tests/php/vhost_index_cache_test.php" \
  && ok "本轮新增 4 个 PHP 测试已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 84 轮：CDN 同步事务一致性、大载荷分片与 DAO 前缀转义 ─────────────
R84_SLAVE="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php"
R84_PRIMARY="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnPrimary.api.php"
R84_VDAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/vhost.dao.php"
R84_VIDAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/vhostinfo.dao.php"
grep -Fq 'private $pending_ops = array();' "$R84_SLAVE" \
  && grep -Fq 'flushPendingOps()' "$R84_SLAVE" \
  && grep -Fq 'discardPendingOpsSince($mark)' "$R84_SLAVE" \
  && grep -Fq 'private function cleanupFailedVhost(' "$R84_SLAVE" \
  && ok "cdnSlave 文件替换/删除延迟到事务提交后，失败站点清理 vhost 主行与半套域名" \
  || bad "cdnSlave 仍在事务内直接落盘/删除，回滚后站点文件已丢或残留残缺站点"
grep -Fq "if (daocall('vhost', 'delVhost', array(\$vh_name)) === false)" "$R84_SLAVE" \
  && grep -Fq "if (daocall('vhostinfo', 'delAllInfo', array(\$vh_name)) === false)" "$R84_SLAVE" \
  && grep -Fq "preg_replace('/[^A-Za-z0-9_.-]/', '', strval(\$v['uid']))" "$R84_SLAVE" \
  && ok "cdnSlave 删除写库失败显式回滚报错且 uid 载荷清洗（阻断脏账号名/Array 告警）" \
  || bad "cdnSlave 删除写库失败被吞或 uid 原样落库"
! grep -Fq 'if (!@rename($tmp, $target))' "$R84_SLAVE" \
  && grep -Fq "\$this->pending_ops[] = array('type' => 'rename'" "$R84_SLAVE" \
  && grep -Fq "\$this->pending_ops[] = array('type' => 'unlink'" "$R84_SLAVE" \
  && ok "cdnSlave 目标文件 rename/unlink 不再在事务内即时执行" \
  || bad "cdnSlave 仍在事务内即时 rename/unlink 目标文件"
grep -Fq 'const MAX_SYNC_BATCH_ITEMS = 100;' "$R84_PRIMARY" \
  && grep -Fq 'const MAX_SYNC_BATCH_BYTES = 4194304;' "$R84_PRIMARY" \
  && grep -Fq 'private function splitJsonBatches(' "$R84_PRIMARY" \
  && grep -Fq 'foreach ($work as $batch)' "$R84_PRIMARY" \
  && ok "cdnPrimary 按条数/字节分片推送，避免大批量同步超 post_max_size 整包失败" \
  || bad "cdnPrimary 仍单请求推送全部站点/证书，大数据量同步失败"
grep -Fq '$this->daddslashes((string) $prefix)' "$R84_VDAO" \
  && ok "vhost.dao listCdnVhost 前缀统一 daddslashes 转义" \
  || bad "vhost.dao listCdnVhost 前缀直接拼接 SQL"
grep -Fq "preg_match('/[\x00-\x20\x7f]/', \$u)" "$R84_SLAVE" \
  && grep -Fq "preg_match('/[\x00-\x20\x7f]/', \$target)" "$R84_PRIMARY" \
  && grep -Fq "preg_match('/[\x00-\x20\x7f]/', \$u)" "$R84_PRIMARY" \
  && ok "主/从两端缓存清理 URL 拒绝控制字符/空白（不污染 WHM XML 错误响应）" \
  || bad "缓存清理 URL 仍可携带控制字符进入同步错误消息"
grep -Fq 'public function getAllMap(array $vhosts)' "$R84_VIDAO" \
  && grep -Fq "daocall('vhostinfo', 'getAllMap', array(\$wanted))" "$R84_PRIMARY" \
  && grep -Fq 'load_vhost_info($name, $vhs, $info_map)' "$R84_PRIMARY" \
  && ok "CDN 全量同步批量预取 vhostinfo（getAllMap 500/片 IN 查询，消除逐站点 N+1）" \
  || bad "CDN 全量同步仍逐站点查询 vhostinfo（N+1）"
grep -Fq "php tests/php/cdn_sync_consistency_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP cdn_sync_consistency_test: PASS=" "$ROOT/tests/php/cdn_sync_consistency_test.php" \
  && ok "本轮新增 cdn_sync_consistency_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 85 轮：Docker 容器访问边界、节点 host 校验与迁移/从节点守卫 ───────
R85_DOCKER="$ROOT/data/kangle/nodewww/webftp/framework/api/docker.api.php"
R85_NODES="$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php"
R85_MANYNODE="$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php"
R85_MIGRATE="$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php"
R85_SLAVE="$ROOT/data/kangle/nodewww/webftp/framework/api/slave.api.php"
grep -Fq 'private function isSelfContainer($id, $self)' "$R85_DOCKER" \
  && grep -Fq 'strpos($self, $id) === 0 || strpos($id, $self) === 0' "$R85_DOCKER" \
  && grep -Fq "is_readable('/etc/hostname')" "$R85_DOCKER" \
  && ! grep -Fq "if (\$self !== '' && strpos(\$id, \$self) === 0)" "$R85_DOCKER" \
  && ok "Docker 自身容器识别修正前缀方向并支持短 ID（/etc/hostname），阻断重启面板容器" \
  || bad "Docker 自身容器检查仍反向匹配，短 ID 可绕过重启/停止面板容器"
grep -Fq 'private function hasInfraLabelJson($output)' "$R85_DOCKER" \
  && grep -Fq 'json_decode($output, true)' "$R85_DOCKER" \
  && grep -Fq "=== 'infra'" "$R85_DOCKER" \
  && grep -Fq 'private function hasInfraLabelText($labels)' "$R85_DOCKER" \
  && grep -Fq "\$this->hasInfraLabelJson(\$inspect['output'])" "$R85_DOCKER" \
  && ! grep -Fq "stripos(\$inspect['output'], \$this->infra_label)" "$R85_DOCKER" \
  && ok "Docker infra 标签按 JSON Labels 精确解析（原 key=value 子串匹配恒失效）" \
  || bad "Docker infra 防护仍对 JSON Labels 做子串匹配，基础设施容器可被启停"
grep -Fq "preg_match('/^[A-Za-z0-9_.\\-:]{1,253}$/', \$host)" "$R85_NODES" \
  && grep -Fq 'makeEpanelWhm invalid host' "$R85_NODES" \
  && grep -Fq 'if ($port <= 0 || $port > 65535) {' "$R85_NODES" \
  && ok "NodesAPI makeEpanelWhm 统一校验 host 格式与端口范围（非法返回 false）" \
  || bad "makeEpanelWhm 仍把任意 host/port 直接拼进节点 URL"
grep -A5 "makeEpanelWhm', array(\$this->migrate_host" "$R85_MIGRATE" | grep -Fq 'if (!$whm)' \
  && grep -Fq 'if (!$whm) {' "$R85_MIGRATE" \
  && ok "迁移 callWhm 对 makeEpanelWhm 返回 false 判空（不再致命错误 500）" \
  || bad "migrate callWhm 未判空，非法迁移主机触发 fatal"
grep -Fq "if (!preg_match('/^[A-Za-z0-9_.\\-:]{1,253}$/', \$host))" "$R85_MANYNODE" \
  && grep -Fq '节点 IP 或域名格式不正确' "$R85_MANYNODE" \
  && grep -Fq 'if ($port <= 0 || $port > 65535) {' "$R85_MANYNODE" \
  && grep -Fq '以下节点删除失败：' "$R85_MANYNODE" \
  && ok "多节点保存校验 host 格式/端口回退 3312，停用多节点如实报告删除失败" \
  || bad "多节点保存仍接受畸形 host/端口，停用删除失败仍提示全部移除"
grep -Fq "if (!isset(\$arr['skey']) || !is_scalar(\$arr['skey'])) {" "$R85_SLAVE" \
  && ok "slaveUpdate 缺失 skey 字段按空串处理（不再 Undefined array key 告警）" \
  || bad "slaveUpdate 直接取 \$arr['skey'] 在缺字段时告警"
grep -Fq "php tests/php/docker_container_guard_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP docker_container_guard_test: PASS=" "$ROOT/tests/php/docker_container_guard_test.php" \
  && ok "本轮新增 docker_container_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 86 轮：DNS/ACME 能力层低负载快路径、主密钥与日志加固 ─────────────
R86_DNSAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php"
R86_THROTTLE="$ROOT/data/kangle/nodewww/webftp/framework/api/acmethrottle.api.php"
grep -Fq 'private function schemaReady($pdo)' "$R86_DNSAPI" \
  && grep -Fq "name IN ('dns_credential','acme_hook_token')" "$R86_DNSAPI" \
  && ok "dnsapi 增加 sqlite_master 快路径探测（schemaReady）" \
  || bad "dnsapi 缺少结构快路径探测"
R86_FAST_LINE="$(grep -nF 'if ($this->schemaReady($pdo)) {' "$R86_DNSAPI" | head -1 | cut -d: -f1)"
R86_DDL_LINE="$(grep -nF 'CREATE TABLE IF NOT EXISTS [dns_credential]' "$R86_DNSAPI" | head -1 | cut -d: -f1)"
[[ -n "$R86_FAST_LINE" && -n "$R86_DDL_LINE" && "$R86_FAST_LINE" -lt "$R86_DDL_LINE" ]] \
  && ok "dnsapi ensureTables 结构齐全时跳过 3 条 DDL（减少写锁竞争）" \
  || bad "dnsapi ensureTables 仍每次执行 DDL 或快路径位置错误"
grep -Fq 'static $cache = null;' "$R86_DNSAPI" \
  && grep -Fq '$cache = array(' "$R86_DNSAPI" \
  && grep -Fq 'return $cache;' "$R86_DNSAPI" \
  && ok "dnsapi providers() 11 家平台描述表静态缓存" \
  || bad "providers() 仍每次重建大数组"
grep -Fq 'if ($ch === false) {' "$R86_DNSAPI" \
  && grep -Fq "'无法初始化请求'" "$R86_DNSAPI" \
  && grep -Fq 'str_replace(array("\r\n", "\r", "\n")' "$R86_DNSAPI" \
  && ok "dnsapi http curl_init 失败转结构化 neterr 且 apilog 单行化" \
  || bad "dnsapi curl_init 失败直接 TypeError / 日志可被换行注入"
grep -Fq '每次加载收敛回 0600' "$R86_DNSAPI" \
  && grep -Fq '$mtime = @filemtime($f);' "$R86_DNSAPI" \
  && grep -Fq '(time() - $mtime) > 2' "$R86_DNSAPI" \
  && grep -Fq 'usleep(10000);' "$R86_DNSAPI" \
  && ok "主密钥存量权限收敛 0600 且损坏短文件立即失败（保留并发重试）" \
  || bad "主密钥权限不收敛或损坏文件每次空等 200ms"
grep -Fq 'private function schemaReady($pdo)' "$R86_THROTTLE" \
  && grep -Fq "if (\$this->schemaReady(\$pdo)) {" "$R86_THROTTLE" \
  && ! grep -Fq "preg_replace('/\\s+/u'" "$R86_THROTTLE" \
  && grep -Fq "\$clean = preg_replace('/\\s+/', ' ', strval(\$err));" "$R86_THROTTLE" \
  && grep -Fq "'row_exists' => false, 'provider' => '', 'ca' => ''" "$R86_THROTTLE" \
  && ok "acmethrottle 建表快路径、非法 UTF-8 错误文本安全处理与默认键补齐" \
  || bad "acmethrottle 每次执行 DDL / 非法 UTF-8 产生 null 告警"
grep -Fq "php tests/php/dnsacme_lowload_guard_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP dnsacme_lowload_guard_test: PASS=" "$ROOT/tests/php/dnsacme_lowload_guard_test.php" \
  && ok "本轮新增 dnsacme_lowload_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 87 轮：DNS zone 单查询/记录校验与节点配置归一 ───────────────────
R87_BIND="$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php"
R87_DNSCTL="$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php"
R87_DOMAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/domain.api.php"
R87_NODES="$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php"
grep -Fq 'daocall("records", "recordList", array(array("domain" => $domain)))' "$R87_BIND" \
  && ! grep -Fq 'recordListByDomain' "$R87_BIND" \
  && ok "bind getDomainZones 合并为单次 recordList 查询（每次记录变更少 1 次 SQL）" \
  || bad "bind getDomainZones 仍执行两次 recordListByDomain 查询"
grep -Fq '解析记录格式非法' "$R87_BIND" \
  && grep -Fq "preg_match('/^[A-Z0-9]{1,16}$/', \$z_type)" "$R87_BIND" \
  && grep -Fq 'strripos(trim($o), "running") !== false' "$R87_BIND" \
  && grep -Fq 'stripos($o, "secret") !== false' "$R87_BIND" \
  && ok "bind zone 记录边界校验 + checkBind/getBindSkey 真值比较修正" \
  || bad "bind 仍直接把历史脏记录拼进 zone 或 stripos 位置 0 误判"
grep -Fq "\$remote = isset(\$_SERVER['REMOTE_ADDR']) && is_string(\$_SERVER['REMOTE_ADDR'])" "$R87_DNSCTL" \
  && grep -Fq "writeDomainConfig', array(\$remote, \$domains)" "$R87_DNSCTL" \
  && ! grep -Fq "writeDomainConfig', array(\$_SERVER['REMOTE_ADDR'], \$domains)" "$R87_DNSCTL" \
  && ok "sync_record 缺失 REMOTE_ADDR 返回 400，不再降级为主节点配置生成" \
  || bad "sync_record 仍把空 REMOTE_ADDR 归一为 null 走主配置分支"
grep -Fq "if (strpos(\$name, '..') !== false) {" "$R87_DOMAPI" \
  && ok "DomainAPI::validDomainName 与 bind 对齐拒绝 .. 段" \
  || bad "DomainAPI 仍允许 .. 域名先写库后被 bind 拒绝"
grep -Fq "preg_match('/^[A-Za-z0-9_.\\-]{1,64}$/', \$name)" "$R87_NODES" \
  && grep -Fq "(\$ep_port > 0 && \$ep_port <= 65535) ? strval(\$ep_port) : '3312'" "$R87_NODES" \
  && grep -Fq "(\$port > 0 && \$port <= 65535) ? strval(\$port) : '3311'" "$R87_NODES" \
  && grep -Fq "(\$db_port > 0 && \$db_port <= 65535) ? strval(\$db_port) : '3306'" "$R87_NODES" \
  && grep -Fq "(\$sqlsrv_port > 0 && \$sqlsrv_port <= 65535) ? strval(\$sqlsrv_port) : '1433'" "$R87_NODES" \
  && ok "节点编辑校验节点名白名单并强制 4 个端口归一（非法回退默认）" \
  || bad "节点编辑仍接受任意节点名/非数字端口写入 node_cfg"
grep -Fq "php tests/php/dns_bind_guard_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP dns_bind_guard_test: PASS=" "$ROOT/tests/php/dns_bind_guard_test.php" \
  && ok "本轮新增 dns_bind_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 88 轮：平台/DNS 计数聚合低负载、导入/修复校验与空域名重建 ─────────
R88_VDAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/vhost.dao.php"
R88_DDAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/domains.dao.php"
R88_RDAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/records.dao.php"
R88_PF="$ROOT/data/kangle/nodewww/webftp/crontab/platform_ctl.php"
R88_CDNCTL="$ROOT/data/kangle/nodewww/webftp/crontab/cdn_ctl.php"
R88_ADNS="$ROOT/data/kangle/nodewww/webftp/admin/control/dns.ctl.php"
R88_UTILS="$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php"
grep -Fq 'public function countCdnVhost($prefix = '\''@'\'')' "$R88_VDAO" \
  && grep -Fq 'public function countVhostNotCdn($prefix = '\''@'\'')' "$R88_VDAO" \
  && grep -Fq 'public function domainCount()' "$R88_DDAO" \
  && grep -Fq 'public function recordCount()' "$R88_RDAO" \
  && ok "DAO 新增 COUNT(*) 聚合方法（CDN/非 CDN 站点、DNS 域名与解析记录）" \
  || bad "DAO 仍缺聚合计数方法，平台统计需全表读入"
grep -Fq "platform_count('vhost', 'countVhost')" "$R88_PF" \
  && grep -Fq "platform_count('vhost', 'countCdnVhost', array('@'))" "$R88_PF" \
  && grep -Fq "platform_count('domains', 'domainCount')" "$R88_PF" \
  && grep -Fq "platform_count('records', 'recordCount')" "$R88_PF" \
  && ! grep -Fq "platform_rows('records', 'recordList'" "$R88_PF" \
  && ! grep -Fq "platform_rows('domains', 'domainList'" "$R88_PF" \
  && ! grep -Fq 'listCdnVhost' "$R88_PF" \
  && ok "platform_ctl 状态/健康统计改用 SQL COUNT 聚合并修正 cdn 计数语义" \
  || bad "platform_ctl 仍全表读取或 cdn 计数恒等于 total"
grep -Fq "daocall('vhost', 'countVhostNotCdn', array('@'))" "$R88_CDNCTL" \
  && ! grep -Fq 'listVhostNotcdn' "$R88_CDNCTL" \
  && ok "cdn_ctl status 本地站点数改 COUNT 聚合（不再读全部站点名）" \
  || bad "cdn_ctl status 仍 listVhostNotcdn 全表读入仅计数"
grep -Fq "daocall('domains', 'domainList', array(null, array('name')))" "$R88_ADNS" \
  && grep -Fq '没有任何解析记录的空域名' "$R88_ADNS" \
  && grep -Fq '重建完成' "$R88_ADNS" \
  && ok "重建全部 zone 并入 domains 表，空记录域名不再漏建" \
  || bad "重建全部 zone 仍只遍历 records.domain，空域名被漏"
grep -Fq '$pdo->quote($name) . '\'',NULL,'\'' . $pdo->quote($doc_root)' "$R88_UTILS" \
  && grep -Fq '$safe_name = htmlspecialchars(is_scalar($name) ? strval($name) : '\'''\'', ENT_QUOTES, '\''UTF-8'\'');' "$R88_UTILS" \
  && grep -Fq "preg_match('/^[A-Za-z0-9_.\\-:]{1,253}$/', \$db_host)" "$R88_UTILS" \
  && ok "syncVhost/fixPriv 校验 host/dbname/port，passwd 写 NULL 且站点名输出转义" \
  || bad "导入/修复仍接受畸形 DSN 参数、写字符串 null 或输出未转义站点名"
grep -Fq "php tests/php/platform_count_lowload_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP platform_count_lowload_test: PASS=" "$ROOT/tests/php/platform_count_lowload_test.php" \
  && ok "本轮新增 platform_count_lowload_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 89 轮：防盗链/黑名单建表失败处理、地区预设批量建表与定时任务/SSL 边界 ──
R89_PROT="$ROOT/data/kangle/nodewww/webftp/vhost/control/protection.ctl.php"
R89_BANIP="$ROOT/data/kangle/nodewww/webftp/vhost/control/banip.ctl.php"
R89_GEOIP="$ROOT/data/kangle/nodewww/webftp/vhost/control/geoip.ctl.php"
R89_CRON="$ROOT/data/kangle/nodewww/webftp/framework/api/crontab.api.php"
R89_CAP="$ROOT/data/kangle/nodewww/webftp/vhost/control/capability.ctl.php"
R89_SSL="$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php"
R89_CDEP="$ROOT/data/kangle/nodewww/webftp/admin/control/certdeploy.ctl.php"
R89_HCDN="$ROOT/data/kangle/nodewww/webftp/admin/control/hostcdn.ctl.php"
R89_PFROM_LINE="$(grep -nF 'public function addProtectionTableFrom()' "$R89_PROT" | head -1 | cut -d: -f1)"
R89_PFROM_ADD_LINE="$(awk -v s="$R89_PFROM_LINE" 'NR>s && /function addProtectionTable/ {exit} NR>s && /\$access->addTable\(/ {print NR; exit}' "$R89_PROT")"
if grep -Fq 'if (!$this->addProtectionTable())' "$R89_PROT" \
  && grep -Fq 'if ($name === BEGIN)' "$R89_PROT" \
  && grep -Fq 'if ($name === DENY_PATH_TABLE)' "$R89_PROT" \
  && grep -Fq 'if (!$begin_found && !$access->addTable(BEGIN))' "$R89_PROT" \
  && grep -Fq 'if (!$table_found && !$access->addTable(DENY_PATH_TABLE))' "$R89_PROT" \
  && grep -Fq "exit('清空失败：规则表清空异常');" "$R89_PROT" \
  && [[ -z "$R89_PFROM_ADD_LINE" ]]; then
  ok "防盗链建表按缺失项分别判断、进页不再重复 addTable(BEGIN)、清空表失败中止"
else
  bad "防盗链仍重复建表/吞建表失败/清空失败继续删链"
fi
grep -Fq 'return (bool) $this->access->addTable($tablename);' "$R89_BANIP" \
  && grep -Fq 'if ((string) $table === (string) $tablename)' "$R89_BANIP" \
  && grep -Fq 'if (!$this->addTable(DENY_BANIP_TABLE) || !$this->addTable(BEGIN))' "$R89_BANIP" \
  && grep -Fq 'if (!$this->addTable(DENY_BANURL_TABLE) || !$this->addTable(BEGIN))' "$R89_BANIP" \
  && grep -Fq "exit('参数错误');" "$R89_BANIP" \
  && grep -Fq '创建规则表失败，未导入任何规则' "$R89_BANIP" \
  && ok "banip addTable 严格 bool、建表失败前置报错且非法开关状态不再报成功" \
  || bad "banip 仍以 HTML 字符串冒充成功或非法状态返回成功"
grep -Fq 'private function ensureTables($names)' "$R89_GEOIP" \
  && grep -Fq '$ok = $this->ensureTables(array($table, self::BEGIN));' "$R89_GEOIP" \
  && grep -Fq '$targets[] = $continent;' "$R89_GEOIP" \
  && grep -Fq "addRegionRule(self::DENY_TABLE, 'deny', array(\$continent), \$continent, true)" "$R89_GEOIP" \
  && grep -Fq '($table_ready || $this->ensureTable($table))' "$R89_GEOIP" \
  && ok "geoip switchGeo 单次 listTable 校验双表、addPreset 整批只 ensureTable 一次" \
  || bad "geoip 仍逐洲/逐表重复拉取 WHM 表列表"
grep -Fq "daocall('vhost', 'expireUser', array());" "$R89_CRON" \
  && grep -Fq 'if (!$this->reloadNode($node)) {' "$R89_CRON" \
  && grep -Fq "return is_object(\$result) && method_exists(\$result, 'getCode') && \$result->getCode() == 200;" "$R89_CRON" \
  && grep -Fq "preg_match('/^[A-Za-z0-9_.\-:]{1,253}$/', \$host)" "$R89_CRON" \
  && ! grep -Fq '$this->reloadNode($node) === false' "$R89_CRON" \
  && ok "cron runDay 严格判定节点重载结果（null/非200/畸形配置均失败）" \
  || bad "cron runDay 仍把 null/500 或畸形节点配置当成成功"
grep -Fq "apicall('access', 'checkAccess', array('ent')) !== true" "$R89_CAP" \
  && grep -Fq "exit(json_encode(array('error' => 1, 'code' => 403)));" "$R89_CAP" \
  && ok "capabilityGet 与页面同口径校验产品权限（未开通返回 403 JSON）" \
  || bad "capabilityGet 可绕过页面权限直接读取连接/负载"
grep -Fq "if (!empty(\$user['certificate']) && !ep_cert_filename_valid(\$user['certificate'])) {" "$R89_SSL" \
  && grep -Fq "if (!empty(\$user['certificate_key']) && !ep_cert_filename_valid(\$user['certificate_key'])) {" "$R89_SSL" \
  && grep -Fq "站点信息读取失败，请刷新后重试" "$R89_SSL" \
  && grep -Fq "\$status = intval(ep_request_str('status')) === 1 ? 1 : 0;" "$R89_SSL" \
  && ok "ssl 表单校验脏证书文件名、缺失站点行提前拒绝、http2 状态归一 0/1" \
  || bad "ssl 仍读取越界证书文件名、空站点行进 setuid 或接受任意 http2 值"
grep -Fq 'private function normalizeResult($ret, $defaults)' "$R89_CDEP" \
  && grep -Fq "\$this->normalizeResult(apicall('certtask', 'listTasks'" "$R89_CDEP" \
  && grep -Fq "\$this->normalizeResult(apicall('certtask', 'taskDetail'" "$R89_CDEP" \
  && grep -Fq 'if (!is_array($ret)) {' "$R89_CDEP" \
  && ok "certdeploy 归一 certtask API 失败返回值，避免对 false 取下标" \
  || bad "certdeploy 仍直接对 API false 取下标"
grep -Fq "\$id = intval(ep_request_str('id'));" "$R89_HCDN" \
  && grep -Fq '$id < 0 || !$access->delChain(CDN_TABLE, $id)' "$R89_HCDN" \
  && ok "hostcdn delHostcdn 删除 ID 转整数后再下发 WHM" \
  || bad "hostcdn 仍把未校验字符串 ID 传进 delChain"
grep -Fq "php tests/php/access_chain_cron_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP access_chain_cron_test: PASS=" "$ROOT/tests/php/access_chain_cron_test.php" \
  && ok "本轮新增 access_chain_cron_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 90 轮：缓存属性注入/开启顺序、线路原子新增与证书任务并发领取 ──────
R90_CACHE="$ROOT/data/kangle/nodewww/webftp/vhost/control/cache.ctl.php"
R90_SPEED="$ROOT/data/kangle/nodewww/webftp/vhost/control/speed.ctl.php"
R90_VIEWS="$ROOT/data/kangle/nodewww/webftp/admin/control/views.ctl.php"
R90_VDAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/views.dao.php"
R90_CERTAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/certtask.api.php"
R90_CDAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/certtask.dao.php"
R90_SLAVE="$ROOT/data/kangle/nodewww/webftp/admin/control/slave.ctl.php"
R90_SERVERS="$ROOT/data/kangle/nodewww/webftp/admin/control/servers.ctl.php"
grep -Fq "preg_match('/^\d{1,9}$/', \$max_age)" "$R90_CACHE" \
  && grep -Fq "\$static = ep_request_str('static') === '1' ? '1' : '0';" "$R90_CACHE" \
  && grep -Fq 'return (bool) $this->access->addTable(CACHE_TABLE);' "$R90_CACHE" \
  && grep -Fq 'if ((string) $table === CACHE_TABLE)' "$R90_CACHE" \
  && grep -Fq "if (\$status !== 1) {" "$R90_CACHE" \
  && grep -Fq 'if (!$this->cacheAddDefaultRule(true))' "$R90_CACHE" \
  && R90_CACHE_ORDER="$(grep -nF 'if (!$this->cacheAddDefaultRule(true))' "$R90_CACHE" | head -1 | cut -d: -f1)" \
  && R90_CACHE_MOUNT="$(grep -nF 'if (!$this->cacheAddChain())' "$R90_CACHE" | head -1 | cut -d: -f1)" \
  && [[ -n "$R90_CACHE_ORDER" && -n "$R90_CACHE_MOUNT" && "$R90_CACHE_ORDER" -lt "$R90_CACHE_MOUNT" ]] \
  && ok "缓存 max_age/static 收口防 XML 属性注入、建表返回严格 bool、开启顺序先规则后挂链" \
  || bad "缓存仍可注入 XML 属性 / 建表失败恒真 / 先挂空表后写规则"
grep -Fq "\$min_size = max(0, \$min_size) * 1024;" "$R90_SPEED" \
  && grep -Fq 'if (!$this->speedAddTable()) {' "$R90_SPEED" \
  && grep -Fq 'return (bool) $this->access->addTable(TABLENAME);' "$R90_SPEED" \
  && grep -Fq 'if ($this->access->findChain(BEGIN, TABLENAME) == false) {' "$R90_SPEED" \
  && grep -Fq "exit('参数错误');" "$R90_SPEED" \
  && ok "限速负 min_size 归一、建表严格 bool、开启不重复挂链、非法状态报错" \
  || bad "限速仍写负属性、忽略建表失败或重复/非法状态写链"
grep -Fq "daocall('views', 'viewsAddNext'" "$R90_VIEWS" \
  && grep -Fq 'public function viewsAddNext($arr)' "$R90_VDAO" \
  && grep -Fq 'SELECT ' "$R90_VDAO" \
  && grep -Fq 'COALESCE(MAX(`id`),0)+1' "$R90_VDAO" \
  && grep -Fq "exit('参数错误');" "$R90_VIEWS" \
  && grep -Fq '$list = is_array($list) ? $list : array();' "$R90_VIEWS" \
  && ok "DNS 线路单条 INSERT SELECT 原子分配 id，同步非法 step 报错并兜底分页数组" \
  || bad "DNS 线路仍 MAX(id)+1 并发覆盖或非法 step 报成功"
grep -Fq 'public function claimTask($id, $now = null)' "$R90_CDAO" \
  && grep -Fq 'AND `next_run`<=' "$R90_CDAO" \
  && grep -Fq "任务正在执行中，请稍后查看执行日志" "$R90_CERTAPI" \
  && grep -Fq "重置任务状态失败，请稍后重试" "$R90_CERTAPI" \
  && ok "证书任务 claimTask 校验 next_run 到期，manualRetry 不抢占运行中任务" \
  || bad "证书任务并发领取仍可重复推送或 manualRetry 无条件重置状态"
grep -Fq "is_object(\$check_result) && method_exists(\$check_result, 'getCode')" "$R90_SLAVE" \
  && grep -Fq "主节点连通性检测失败" "$R90_SLAVE" \
  && grep -Fq '$list = is_array($list) ? $list : array();' "$R90_SLAVE" \
  && grep -Fq '$views = is_array($views) ? $views : array();' "$R90_SERVERS" \
  && ok "从节点检测返回值判空并给出失败提示，从节点/服务器分页列表数组兜底" \
  || bad "从节点检测仍直接解引用非对象或列表未兜底"
grep -Fq "php tests/php/cache_views_certtask_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP cache_views_certtask_test: PASS=" "$ROOT/tests/php/cache_views_certtask_test.php" \
  && ok "本轮新增 cache_views_certtask_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 91 轮：CDN 辅节点同步上限/重载判定与远程备份保存边界 ──────────────
R91_SLAVE="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php"
R91_BKP="$ROOT/data/kangle/nodewww/webftp/admin/control/backupremote.ctl.php"
grep -Fq 'is_object($result) && method_exists($result, '\''getCode'\'') && $result->getCode() == 200' "$R91_SLAVE" \
  && grep -Fq '单次缓存清理超过上限' "$R91_SLAVE" \
  && grep -Fq 'if (count($certs) > 128)' "$R91_SLAVE" \
  && grep -Fq '附加证书数量超过上限' "$R91_SLAVE" \
  && grep -Fq "清理站点旧域名失败" "$R91_SLAVE" \
  && ok "cdnSlave 重载按内核 200 判定、URL/附加证书上限截断且旧域名清理失败显式报错" \
  || bad "cdnSlave 仍把 500 当重载成功或 url/证书载荷无上限"
R91_SAVE_BODY="$(sed -n '/public function save()/,/public function testRemote()/p' "$R91_BKP")"
# 先计算行号再比较：避免大变量经管道传给 grep -q 提前退出触发 pipefail/SIGPIPE 误报。
R91_LOCK_LINE="$(printf '%s' "$R91_SAVE_BODY" | grep -nF 'ep_session_release_lock();' | head -1 | cut -d: -f1)"
R91_CRON_LINE="$(printf '%s' "$R91_SAVE_BODY" | grep -nF "apicall('remotestorage', 'install_cron'" | head -1 | cut -d: -f1)"
if [[ -n "$R91_LOCK_LINE" && -n "$R91_CRON_LINE" && "$R91_LOCK_LINE" -lt "$R91_CRON_LINE" ]]; then
  ok "backupremote save 在写 cron 前释放会话锁"
else
  bad "backupremote save 仍持会话锁执行慢动作 install_cron"
fi
grep -Fq "远程测试未返回完整结果" "$R91_BKP" \
  && grep -Fq "远程测试未能执行" "$R91_BKP" \
  && grep -Fq "\$ret['code'] = is_scalar(\$ret['code'])" "$R91_BKP" \
  && ok "backupremote testRemote 对 API 返回值补齐/标量归一" \
  || bad "backupremote testRemote 仍对 API 缺键值直接取下标"
grep -Fq "php tests/php/cdn_slave_backupremote_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP cdn_slave_backupremote_test: PASS=" "$ROOT/tests/php/cdn_slave_backupremote_test.php" \
  && ok "本轮新增 cdn_slave_backupremote_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 92 轮：CDN 旧同步链路边界/站点文件权限/流量事务加固 ──────────────
R92_CDN="$ROOT/data/kangle/nodewww/webftp/framework/api/cdn.api.php"
R92_VH="$ROOT/data/kangle/nodewww/webftp/framework/api/vhost.api.php"
R92_PRI="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnPrimary.api.php"
grep -Fq 'const MAX_DOC_FILE_BYTES = 8388608;' "$R92_CDN" \
  && grep -Fq 'private function read_doc_file_b64($path)' "$R92_CDN" \
  && grep -Fq "public function sync_vhost_cdn(\$node, \$vhostname, \$skip_test = false)" "$R92_CDN" \
  && grep -Fq "\$this->sync_vhost_cdn(\$node, \$vh['name'], true)" "$R92_CDN" \
  && grep -Fq "strncmp(\$vh['name'], \$prefix, \$len) !== 0" "$R92_CDN" \
  && grep -Fq 'is_object($result) && method_exists($result, '\''getCode'\'')' "$R92_CDN" \
  && grep -Fq "'success' => \$ok === \$total," "$R92_CDN" \
  && ! grep -Fq "exit('本地节点名称未设置" "$R92_CDN" \
  && ok "CDN 旧同步链路文件读取上限、非对象结果降级、前缀校验与去重探测" \
  || bad "cdn.api 仍对非对象结果解引用/无前缀校验/重复探测/缺配置直接 exit"
grep -Fq "preg_match('/^[\p{L}\p{N}*._:\[\]-]+$/uD', \$label)" "$R92_CDN" \
  && grep -Fq 'is_link($path) || !is_file($path) || !is_readable($path)' "$R92_CDN" \
  && ok "CDN 清单校验域名标签字符集并读取前校验文件类型/可读性" \
  || bad "cdn.api 清单域名/dir 或站点文件读取仍无边界校验"
grep -Fq 'basename($file) !== $file' "$R92_VH" \
  && grep -Fq "realpath(rtrim(strval(\$doc_root)" "$R92_VH" \
  && grep -Fq "strpos(\$real_n, \$base_n . '/') !== 0" "$R92_VH" \
  && grep -Fq "setLastError('清除缓存失败,请联系管理员');" "$R92_VH" \
  && ok "setSystemFile 拒绝非单段文件名/软链/越界 realpath，cleanCache 不再 exit" \
  || bad "setSystemFile 仍可跟随中间目录软链或 cleanCache 直接 exit 打断响应"
grep -Fq 'catch (Throwable $e)' "$R92_PRI" \
  && grep -Fq 'if ($pdo->commit() === false) {' "$R92_PRI" \
  && grep -Fq "if (!is_object(\$result) || !method_exists(\$result, 'get'))" "$R92_PRI" \
  && ok "cdnPrimary 流量写入捕获 Throwable/回滚并校验 getFlow 结果对象" \
  || bad "cdnPrimary insert_flow 仍只 catch Exception 或 getFlow 非对象致命"
grep -Fq "php tests/php/cdn_vhost_sync_hardening_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP cdn_vhost_sync_hardening_test: PASS=" "$ROOT/tests/php/cdn_vhost_sync_hardening_test.php" \
  && ok "本轮新增 cdn_vhost_sync_hardening_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 93 轮：防 CC 白名单 XML 注入/通知校验兜底/证书读取边界 ──────────────
R93_ANTICC="$ROOT/data/kangle/nodewww/webftp/vhost/control/anticc.ctl.php"
R93_NOTIFY="$ROOT/data/kangle/nodewww/webftp/admin/control/notify.ctl.php"
R93_CERTINFO="$ROOT/data/kangle/nodewww/webftp/framework/api/certinfo.api.php"
grep -Fq 'private function normalizeWhiteIps($raw)' "$R93_ANTICC" \
  && grep -Fq 'private function validWhiteIpEntry($entry)' "$R93_ANTICC" \
  && grep -Fq '白名单IP格式不合法' "$R93_ANTICC" \
  && grep -Fq '白名单URL数量过多' "$R93_ANTICC" \
  && grep -Fq '非法字符或终止符' "$R93_ANTICC" \
  && grep -Fq "exit('参数错误');" "$R93_ANTICC" \
  && ok "anticc 白名单 IP/URL 严格校验并限制规模，非法开关状态报错" \
  || bad "anticc whiteip/whiteurl 仍可注入 Kangle 元素文本或非法状态空转报成功"
grep -Fq "if (!is_array(\$checked) || empty(\$checked['ok']))" "$R93_NOTIFY" \
  && grep -Fq '通知渠道配置校验服务不可用' "$R93_NOTIFY" \
  && grep -Fq 'isset($dup['\''id'\''])' "$R93_NOTIFY" \
  && grep -Fq '$checked_cfg =' "$R93_NOTIFY" \
  && ok "notify add 对 validate 非数组/缺键/缺 cfg 做兜底" \
  || bad "notify add 仍直接读 validate 返回或使用缺失 cfg"
grep -Fq 'strlen($certificate) > 2097152' "$R93_CERTINFO" \
  && grep -Fq "is_string(\$info['extensions']['subjectAltName'])" "$R93_CERTINFO" \
  && grep -Fq "realpath(rtrim(strval(\$root)" "$R93_CERTINFO" \
  && grep -Fq "strpos(\$real_n, \$base_n . '/') !== 0" "$R93_CERTINFO" \
  && grep -Fq "signatureTypeLN" "$R93_CERTINFO" \
  && ok "certinfo 限制证书大小、SAN 类型与 readFile 越界，修正算法字段" \
  || bad "certinfo 仍无大小限制/可越界读文件/算法字段恒空"
grep -Fq "php tests/php/anticc_notify_certinfo_test.php" "$ROOT/Makefile" \
  && grep -Fq "PHP anticc_notify_certinfo_test: PASS=" "$ROOT/tests/php/anticc_notify_certinfo_test.php" \
  && ok "本轮新增 anticc_notify_certinfo_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 94 轮：WHM/Curl 传输层、证书保存权限窗口、多节点与流量查询收敛 ──────
R94_WHM="$ROOT/data/kangle/nodewww/webftp/framework/lib/whm.lib.php"
R94_WHD="$ROOT/data/kangle/nodewww/webftp/framework/lib/whmdom.lib.php"
R94_CURL="$ROOT/data/kangle/nodewww/webftp/framework/lib/curl.lib.php"
R94_CP="$ROOT/data/kangle/nodewww/webftp/framework/lib/certpair.php"
R94_RT="$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"
R94_SEC="$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php"
R94_MN="$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php"
R94_FLOW="$ROOT/data/kangle/nodewww/webftp/framework/lib/flow.lib.php"
[ "$(grep -Fc 'LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING' "$R94_WHM")" -ge 2 ] \
  && grep -Fq '$status_line = trim($hdr);' "$R94_WHM" \
  && grep -Fq "connect to host ' . \$this->whm_url" "$R94_WHM" \
  && grep -Fq 'isset($this->childs[0]) ? (string) $this->childs[0] :' "$R94_WHM" \
  && ok "WHM 响应 XML 禁用外部 DTD/网络，认证状态取最终响应且错误不回显签名 URL" \
  || bad "whm.lib 仍可解析外部 DTD、401 只看首行或错误泄漏签名 URL"
grep -Fq 'public function __construct($package, $callName)' "$R94_WHD" \
  && grep -Fq 'is_scalar($val)' "$R94_WHD" \
  && grep -Fq '!is_array($this->result) || !isset($this->result[$name])' "$R94_WHD" \
  && ok "whmdom 构造函数补齐、非标量参数归一、未初始化结果读取安全" \
  || bad "whmdom 仍无真正构造函数或对 null 结果取下标告警"
grep -Fq "in_array(\$scheme, array('http', 'https'), true)" "$R94_CURL" \
  && grep -Fq 'parse_url($this->url, PHP_URL_PORT)' "$R94_CURL" \
  && grep -Fq 'CURLOPT_NOSIGNAL' "$R94_CURL" \
  && grep -Fq '$this->overflow = true;' "$R94_CURL" \
  && grep -Fq 'response exceeds 4194304 bytes' "$R94_CURL" \
  && ok "Curl 协议白名单/URL 端口优先/超时归一/NOSIGNAL/响应超限失败关闭" \
  || bad "Curl 仍接受非 HTTP 协议、0 超时无限等待或静默截断超大响应"
grep -Fq 'umask(0077)' "$R94_CP" \
  && grep -Fq "if (\$certificate_key === '')" "$R94_CP" \
  && grep -Fq 'umask(0077)' "$R94_SEC" \
  && grep -Fq 'if (!@chmod($key_tmp, 0600))' "$R94_SEC" \
  && grep -Fq 'strlen($crt) > 1048576 || strlen($key) > 1048576' "$R94_SEC" \
  && ok "证书成对替换空值 fail-closed，面板私钥创建即收紧权限并校验 chmod" \
  || bad "证书空内容仍可覆盖线上文件，或私钥存在 0644 暴露窗口"
grep -Fq '@chmod($tmp, $mode);' "$R94_RT" \
  && grep -Fq '$len = strlen($content);' "$R94_RT" \
  && ok "ep_write_file_atomic 创建临时文件后先收紧权限再写入内容" \
  || bad "ep_write_file_atomic 0600 临时文件仍先以 0644 写入内容"
grep -Fq '$remote_failed = array();' "$R94_MN" \
  && grep -Fq "apicall('cdn', 'del_node', array(\$node)) === false" "$R94_MN" \
  && grep -Fq '以下节点的远端数据清理失败' "$R94_MN" \
  && grep -Fq 'static $cache = array();' "$R94_MN" \
  && grep -Fq "strlen(\$skey) > 512" "$R94_MN" \
  && ok "多节点停用通知远端清理并汇总失败，解析检查请求内缓存且清理接口校验参数" \
  || bad "manynode 停用残留远端数据/解析重复查询或清理入口仍可盲 SSRF"
grep -Fq "static \$tables = array('flow_hour' => true, 'flow_day' => true, 'flow_month' => true);" "$R94_FLOW" \
  && grep -Fq 'if (!isset($tables[$table])) {' "$R94_FLOW" \
  && ok "Flow getAll 对表名做白名单校验，未知表名不再发出残缺 SQL" \
  || bad "Flow getAll 仍拼接未知表名构造残缺查询"
grep -Fq '@openssl_x509_read($cert)' "$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php" \
  && grep -Fq '@openssl_x509_read($certificate)' "$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php" \
  && grep -Fq '@openssl_x509_read($certificate)' "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && ok "证书控制器非法 PEM 不再泄漏 openssl E_WARNING" \
  || bad "证书控制器 openssl 校验仍可能输出 E_WARNING 污染响应"
grep -Fq 'php tests/php/transport_ssl_node_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP transport_ssl_node_guard_test: PASS=' "$ROOT/tests/php/transport_ssl_node_guard_test.php" \
  && ok "本轮新增 transport_ssl_node_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 95 轮：白名单 URL 注入/FTP 认证边界/过滤导入限额与页面健壮性 ────────
R95_WL="$ROOT/data/kangle/nodewww/webftp/framework/api/whitelist.api.php"
R95_FTP="$ROOT/data/kangle/bin/pureftp_auth.php"
R95_ACC="$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php"
R95_IDX="$ROOT/data/kangle/nodewww/webftp/admin/control/index.ctl.php"
R95_PHP="$ROOT/data/kangle/nodewww/webftp/modules/php/php.php"
R95_MIME="$ROOT/data/kangle/nodewww/webftp/vhost/control/mime.ctl.php"
R95_IF="$ROOT/data/kangle/nodewww/webftp/vhost/control/indexfile.ctl.php"
R95_SSI="$ROOT/data/kangle/nodewww/webftp/vhost/control/ssi.ctl.php"
R95_FLOW="$ROOT/data/kangle/nodewww/webftp/vhost/control/flow.ctl.php"
grep -Fq '[\x00-\x1F\x7F' "$R95_WL" \
  && grep -Fq 'strlen($url) > 2048' "$R95_WL" \
  && grep -Fq 'if (!is_scalar($ip)) {' "$R95_WL" \
  && grep -Fq 'if (!is_scalar($meth)) {' "$R95_WL" \
  && ok "白名单 URL 校验拒绝引号/尖括号/&/换行终止符，非标量入参安全失败" \
  || bad "白名单 validateUrl 仍可注入 acl_url XML 属性或非标量告警"
grep -Fq "preg_match('#(^|/)\\.\\.(/|$)#', \$doc_root)" "$R95_FTP" \
  && grep -Fq "if (\$seg === '..') {" "$R95_FTP" \
  && grep -Fq "preg_match('/[\\x00-\\x1F\\x7F]/', \$sub)" "$R95_FTP" \
  && ok "FTP 认证拒绝非法 doc_root 与 .. 穿越/控制字符 ftp_subdir" \
  || bad "pureftp_auth 仍直接拼接未校验路径，可能越界或伪造 extauth 协议行"
grep -Fq '导入失败：文件过大（最多 2MB）' "$R95_ACC" \
  && grep -Fq 'count($lines) > 20000' "$R95_ACC" \
  && grep -Fq 'if ($total > 5000) {' "$R95_ACC" \
  && grep -Fq 'trim($content) ===' "$R95_ACC" \
  && ok "过滤导入限制体积/行数/关键词数，空 mergeKeyword 结果 fail-closed" \
  || bad "过滤导入仍可被超大文件拖垮或写入空 mark_content 清空全站文本"
grep -Fq 'if (!is_array($sysinfo)) {' "$R95_IDX" \
  && grep -Fq '!is_string($bind_dir)' "$R95_IDX" \
  && ok "管理首页 sys_info/getBindDir 返回 false 不再触发数组/类型告警" \
  || bad "admin index 仍直接对 sys_info/getBindDir 的 false 结果取下标"
grep -Fq "isset(\$params['resync']) && \$params['resync'] == 1" "$R95_PHP" \
  && grep -Fq "if (!empty(\$params['default_index'])) {" "$R95_PHP" \
  && ok "php_precreate 对可选 resync/default_index 键判空" \
  || bad "php_precreate 仍直接读取缺失参数键产生未定义下标告警"
grep -Fq 'private function normalizeExt($raw)' "$R95_MIME" \
  && grep -Fq 'private function normalizeMimeType($raw)' "$R95_MIME" \
  && grep -Fq 'private function normalizeCacheTime($raw)' "$R95_MIME" \
  && grep -Fq "intval(ep_request_str('gzip')) === 1 ? 1 : 0" "$R95_MIME" \
  && ok "MIME add/update/del 共用扩展名/MIME/缓存时间校验并归一 gzip" \
  || bad "mimeUpdate 仍缺长度/字符校验，可写入破坏值结构的扩展名或 MIME"
grep -Fq '$in = is_array($in) ? $in : array();' "$R95_IF" \
  && grep -Fq '$id <= 0 || $id > 1000' "$R95_IF" \
  && grep -Fq "exit('映射值不能为空')" "$R95_SSI" \
  && grep -Fq '$id <= 0 || $id > 9999' "$R95_SSI" \
  && grep -Fq "isset(\$f['t']) && is_scalar(\$f['t'])" "$R95_FLOW" \
  && ok "首页文件/SSI/流量控制器对 DAO 失败与空值/越界顺序号兜底" \
  || bad "indexfile/ssi/flow 仍直接 foreach false 或接受越界值/缺键告警"
grep -Fq 'php tests/php/ftp_whitelist_import_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP ftp_whitelist_import_guard_test: PASS=' "$ROOT/tests/php/ftp_whitelist_import_guard_test.php" \
  && ok "本轮新增 ftp_whitelist_import_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 96 轮：PHP 切换 handler 前缀/防注入开关幂等/防上传限额/BIND 检测 ───────
R96_IDXCTL="$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php"
R96_SQL="$ROOT/data/kangle/nodewww/webftp/vhost/control/antisql.ctl.php"
R96_UPLOAD="$ROOT/data/kangle/nodewww/webftp/vhost/control/antiupload.ctl.php"
R96_BIND="$ROOT/data/kangle/nodewww/webftp/admin/control/bind.ctl.php"
grep -Fq "modcall('php', 'php_get_handler_prefix', array(\$v))" "$R96_IDXCTL" \
  && grep -Fq "\$arr['value'] = '1,' . \$prefix . \$v . ',*';" "$R96_IDXCTL" \
  && ! grep -Fq "\$arr['value'] = '1,cmd:' . \$v . ',*';" "$R96_IDXCTL" \
  && ok "旧版 PHP 切换入口按版本推导 server:/cmd: handler 前缀" \
  || bad "旧版 index::phpset 仍写死 cmd:，独立 fpm 版本站点会被指向不存在的 CGI"
grep -Fq "exit('参数值正则不合法')" "$R96_SQL" \
  && grep -Fq 'findChain(BEGIN, SQL_TABLE_NAME)' "$R96_SQL" \
  && grep -Fq "if (\$find_result == false) {" "$R96_SQL" \
  && ok "防注入规则校验空值/超长/控制字符，开关挂载幂等且非法状态报错" \
  || bad "antisql 仍可写入空/超长正则或重复挂载/非法状态空转报成功"
grep -Fq "文件名列表过长" "$R96_UPLOAD" \
  && grep -Fq "count(explode(',', \$filename_str)) > 50" "$R96_UPLOAD" \
  && grep -A6 'public function antiuploadDel()' "$R96_UPLOAD" | grep -Fq 'ep_session_release_lock();' \
  && ok "防上传规则限制长度与条目数，删除释放会话锁，非法状态报错" \
  || bad "antiupload 仍接受超长/无限后缀列表或删除不释放会话锁"
grep -Fq 'private function bindInstalled()' "$R96_BIND" \
  && grep -Fq "is_string(\$bind_dir) ? \$bind_dir : ''" "$R96_BIND" \
  && grep -A100 'public function init()' "$R96_BIND" | grep -Fq "exit('参数错误');" \
  && ok "BIND 安装检测归一非字符串目录，初始化非法 step 返回参数错误" \
  || bad "BIND 控制器仍将 false 拼进路径或非法 step 返回成功"
grep -Fq 'php tests/php/phpswitch_antisql_upload_bind_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP phpswitch_antisql_upload_bind_test: PASS=' "$ROOT/tests/php/phpswitch_antisql_upload_bind_test.php" \
  && ok "本轮新增 phpswitch_antisql_upload_bind_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 97 轮：WebApp 安装失败回滚/轮询 phy_dir 边界/后台分页健壮性 ──────────
grep -Fq "exitJson(array('code' => 500, 'msg' => '保存安装记录失败'))" "$WEBROOT/vhost/control/webapp.ctl.php" \
  && grep -Fq "daocall('vhostwebapp', 'remove', array(\$id, getRole('vhost')))" "$WEBROOT/vhost/control/webapp.ctl.php" \
  && grep -Fq 'path_has_traversal($phy_dir)' "$WEBROOT/vhost/control/webapp.ctl.php" \
  && ok "webapp 安装记录写入失败中止/远端失败回滚，轮询 phy_dir 校验穿越与控制字符" \
  || bad "webapp 安装失败仍残留记录或轮询接受任意 phy_dir"
grep -Fq 'max(1, (int) ceil($count / $page_count))' "$ROOT/data/kangle/nodewww/webftp/admin/control/vhost.ctl.php" \
  && grep -Fq 'max(1, (int) ceil($count / $page_count))' "$ROOT/data/kangle/nodewww/webftp/admin/control/vhostproduct.ctl.php" \
  && grep -Fq '$list = is_array($list) ? $list : array();' "$ROOT/data/kangle/nodewww/webftp/admin/control/vhostproduct.ctl.php" \
  && ok "站点/产品列表总页数至少 1 并夹紧越界页，产品列表 DAO 失败降级空数组" \
  || bad "后台列表空数据仍把 page 回写为 0 或 foreach(false) 告警"
grep -Fq 'php tests/php/webapp_pagination_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP webapp_pagination_guard_test: PASS=' "$ROOT/tests/php/webapp_pagination_guard_test.php" \
  && ok "本轮新增 webapp_pagination_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 98 轮：php.ini 解析注释行/UTF-8 截断/HSTS 参数与 /proc 解析健壮性 ────
R98_INI="$ROOT/data/kangle/nodewww/webftp/framework/lib/phpini.lib.php"
R98_NC="$ROOT/data/kangle/nodewww/webftp/framework/dao/notifychannel.dao.php"
R98_HSTS="$ROOT/data/kangle/nodewww/webftp/framework/api/hsts.api.php"
R98_SYS="$ROOT/data/kangle/nodewww/webftp/framework/lib/sysinfo.lib.php"
grep -Fq "'/^[ \t]*' . \$esc . '[ \t]*=[ \t]*(.*?)[ \t]*\r?\$/m'" "$R98_INI" \
  && grep -Fq 'if (!is_scalar($name)) {' "$R98_INI" \
  && ok "php.ini 解析锚定行首忽略注释行并兼容 CRLF/空白" \
  || bad "php.ini 解析仍命中注释历史行或 CRLF 值尾带 \\r"
grep -Fq '$last = ord($cut[$max - 1]);' "$R98_NC" \
  && grep -Fq 'if ($last >= 0xC0) {' "$R98_NC" \
  && grep -Fq 'if ($o >= 0xF8) {' "$R98_NC" \
  && ok "通知错误 UTF-8 截断丢弃残缺首字节并拒绝 5-8 字节非法首字节" \
  || bad "通知错误截断仍可能残留非法 UTF-8 导致 json_encode 整包失败"
grep -Fq 'if (!is_scalar($opts['"'"'max_age'"'"'])) {' "$R98_HSTS" \
  && grep -Fq 'if (!is_scalar($domain)) {' "$R98_HSTS" \
  && grep -Fq "\$port = isset(\$user['port']) && is_scalar(\$user['port'])" "$R98_HSTS" \
  && ok "HSTS 参数/域名/端口字段对数组与缺失键安全降级" \
  || bad "HSTS 仍对非标量参数或缺失 port 字段产生告警/误判"
grep -Fq "preg_split('/\\s+/', trim(implode('', \$str)))" "$R98_SYS" \
  && grep -Fq "isset(\$chunks[0]) ? implode(' ', \$chunks[0]) : ''" "$R98_SYS" \
  && ok "系统信息解析对空 /proc uptime/loadavg 内容判空" \
  || bad "系统信息仍直接取拆分结果下标，空 /proc 产生告警"
grep -Fq 'php tests/php/ini_utf8_hsts_sysinfo_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP ini_utf8_hsts_sysinfo_test: PASS=' "$ROOT/tests/php/ini_utf8_hsts_sysinfo_test.php" \
  && ok "本轮新增 ini_utf8_hsts_sysinfo_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 99 轮：系统计划任务名/命令边界、DNS 字段白名单与 CDN 缺失字段兜底 ────
R99_CRON="$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php"
R99_DNS="$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php"
R99_CDN="$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php"
grep -Fq 'private function validSystemCronName($name)' "$R99_CRON" \
  && grep -Fq '[A-Za-z0-9_.-]{0,63}$/D' "$R99_CRON" \
  && grep -Fq "in_array(strval(\$cron['circle']), array('min', 'hour', 'day', 'week'), true)" "$R99_CRON" \
  && grep -Fq 'intval($step) < 1 || intval($step) > 59' "$R99_CRON" \
  && grep -Fq "preg_match('/[\\x00-\\x1F\\x7F%]/', \$cmd)" "$R99_CRON" \
  && ok "系统计划任务名白名单化并校验 circle/step 1-59/cmd 控制字符与 %" \
  || bad "系统计划任务仍可经 name 穿越写 /etc/cron.d 或注入非法命令"
grep -Fq "\$allowed = array('passwd', 'salt', 'status', 'max_record', 'server');" "$R99_DNS" \
  && grep -Fq "params(' . \$field . ') invalid" "$R99_DNS" \
  && grep -Fq 'nothing to update' "$R99_DNS" \
  && ok "外部 DNS domain_update 只转发白名单标量字段并拒绝数组参数" \
  || bad "外部 DNS domain_update 仍把整个 \\\$_REQUEST 交给 DAO"
[ "$(grep -Fc "\$remote_ip = isset(\$_SERVER['REMOTE_ADDR']) && is_scalar(\$_SERVER['REMOTE_ADDR'])" "$R99_CDN")" -ge 2 ] \
  && grep -Fq "\$server_name = isset(\$_SERVER['SERVER_NAME']) && is_scalar(\$_SERVER['SERVER_NAME'])" "$R99_CDN" \
  && ! grep -Fq "gethostbyname(\$_SERVER['SERVER_NAME'])" "$R99_CDN" \
  && ok "CDN 旧接口缺失 REMOTE_ADDR/SERVER_NAME 时安全降级为空串" \
  || bad "CDN 旧接口仍直接访问缺失的 REMOTE_ADDR/SERVER_NAME 产生告警"
grep -Fq 'php tests/php/cron_dns_cdn_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP cron_dns_cdn_guard_test: PASS=' "$ROOT/tests/php/cron_dns_cdn_guard_test.php" \
  && ok "本轮新增 cron_dns_cdn_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 100 轮：tplenv 提示语保留/标量边界与 RealipAPI header 输入边界 ───────
R100_TPLCTL="$ROOT/data/kangle/nodewww/webftp/vhost/control/tplenv.ctl.php"
R100_TPLAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/tplenv.api.php"
R100_REALIP="$ROOT/data/kangle/nodewww/webftp/framework/api/realip.api.php"
grep -Fq 'public function index($msg = ' "$R100_TPLCTL" \
  && grep -Fq "if (\$msg !== '') {" "$R100_TPLCTL" \
  && grep -Fq "return \$this->index('设置成功');" "$R100_TPLCTL" \
  && grep -Fq "return \$this->index('设置失败');" "$R100_TPLCTL" \
  && grep -Fq "is_scalar(\$row['name']) && is_scalar(\$row['value'])" "$R100_TPLCTL" \
  && ok "tplenv setEnv 提示语不再被 index() 清空，脏 vhostinfo 行安全跳过" \
  || bad "tplenv 设置成功/失败提示仍被 index() 覆盖或对脏行告警"
grep -Fq 'if (!is_scalar($vhost) || !is_scalar($name) || !is_scalar($value)) {' "$R100_TPLAPI" \
  && grep -Fq 'if (!is_scalar($value) || !is_array($arr) || !isset($arr[$name])' "$R100_TPLAPI" \
  && grep -Fq "环境变量参数值不合法：" "$R100_TPLAPI" \
  && ok "Tplenv API 拒绝非标量 vhost/name/value，错误日志不回显原始输入" \
  || bad "Tplenv API 仍对数组值 preg_match 抛 TypeError 或日志拼接原始输入"
grep -Fq "if (!is_scalar(\$header)) {" "$R100_REALIP" \
  && grep -Fq "请输入有效的Header名称" "$R100_REALIP" \
  && ok "RealipAPI save 对非标量 header 先拒绝，避免数组转字符串告警" \
  || bad "RealipAPI 仍直接 trim(strval(header))，数组入参产生告警"
grep -Fq 'php tests/php/tplenv_realip_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP tplenv_realip_guard_test: PASS=' "$ROOT/tests/php/tplenv_realip_guard_test.php" \
  && ok "本轮新增 tplenv_realip_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 101 轮：acme 域名映射缓存/DB 更新告警与 shell CLI argc 兜底 ──────────
R101_ACME="$ROOT/data/kangle/bin/apply_all_acme_certs.php"
R101_SHELL="$ROOT/data/kangle/nodewww/webftp/framework/shell.php"
grep -Fq 'static $map = null;' "$R101_ACME" \
  && grep -Fq "if (!is_array(\$d) || !isset(\$d['name']) || !is_scalar(\$d['name']))" "$R101_ACME" \
  && grep -Fq "if (!is_array(\$v) || empty(\$v['name']) || !is_scalar(\$v['name']))" "$R101_ACME" \
  && ok "findVhostByDomain 单次构建域名映射并跳过脏站点/域名行" \
  || bad "acme 部署仍按证书重扫全部站点与 vhostinfo（O(证书×站点) 查询）"
grep -Fq "\$upd_ok = daocall('vhost', 'updateVhost', array(\$user['name'], \$arr));" "$R101_ACME" \
  && grep -Fq 'if (!$upd_ok) {' "$R101_ACME" \
  && grep -Fq '证书已替换但更新 vhost 配置失败' "$R101_ACME" \
  && ok "acme 部署回读 vhost 更新结果并通知数据库写入失败" \
  || bad "acme 部署忽略 updateVhost 返回值，数据库写入失败仍静默成功"
grep -Fq "!isset(\$_SERVER['argc']) || !is_scalar(\$_SERVER['argc']) || intval(\$_SERVER['argc']) < 2" "$R101_SHELL" \
  && grep -Fq "\$self = isset(\$_SERVER['argv'][0]) && is_scalar(\$_SERVER['argv'][0])" "$R101_SHELL" \
  && ok "shell CLI 入口对 argc/argv 缺失与非标量做兜底" \
  || bad "shell CLI 入口仍直接读 argc/argv 产生未定义下标告警"
grep -Fq 'php tests/php/acme_shell_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP acme_shell_guard_test: PASS=' "$ROOT/tests/php/acme_shell_guard_test.php" \
  && ok "本轮新增 acme_shell_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 102 轮：产品 API 类型白名单/开通提示语与计划任务步长上限 ────────────
R102_PRODAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/product.api.php"
R102_PRODCTL="$ROOT/data/kangle/nodewww/webftp/admin/control/product.ctl.php"
R102_CRON="$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php"
grep -Fq "preg_match('/^[a-z][a-z0-9_]{0,31}\$/D', \$product_type)" "$R102_PRODAPI" \
  && grep -Fq 'if (!class_exists($className, false)) {' "$R102_PRODAPI" \
  && grep -Fq 'if (!is_array($array)) {' "$R102_PRODAPI" \
  && ok "ProductAPI newProduct 类型白名单/类存在校验，getDbName 缺键兜底" \
  || bad "ProductAPI 仍可按 ../ 类型加载任意类或对缺键数组告警"
grep -Fq 'if ($msg !== true) {' "$R102_PRODCTL" \
  && grep -Fq "\$msg = (\$is_edit ? '修改网站' : '创建网站') . '失败';" "$R102_PRODCTL" \
  && grep -Fq "\$msg = (\$is_edit ? '修改网站' : '创建网站') . '成功';" "$R102_PRODCTL" \
  && ! grep -Fq 'if ($msg != true)' "$R102_PRODCTL" \
  && ok "站点开通严格以 !== true 判成败并保留错误文本/末次错误" \
  || bad "站点开通仍用 != true 弱比较，非空错误串会被误报为成功"
grep -Fq 'intval($step) < 1 || intval($step) > $max' "$R102_CRON" \
  && ok "计划任务字段步长不超过字段上限（拒绝超大 step）" \
  || bad "计划任务 */999999999999 等超大 step 仍可写入 cron"
grep -Fq 'php tests/php/product_cron_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP product_cron_guard_test: PASS=' "$ROOT/tests/php/product_cron_guard_test.php" \
  && ok "本轮新增 product_cron_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 103 轮：缓存清理脏域名行、连接信息失败语义与跳转配置输入边界 ──────────
R103_CACHECLEAN="$ROOT/data/kangle/nodewww/webftp/vhost/control/cacheclean.ctl.php"
R103_CONN="$ROOT/data/kangle/nodewww/webftp/vhost/control/connection.ctl.php"
R103_REWRITE="$ROOT/data/kangle/nodewww/webftp/vhost/control/rewrite.ctl.php"
R103_REWRITES="$ROOT/data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php"
R103_WEBWAF="$ROOT/data/kangle/nodewww/webftp/vhost/control/webwaf.ctl.php"
grep -Fq "if (!is_array(\$domain) || !isset(\$domain['name']) || !is_scalar(\$domain['name']))" "$R103_CACHECLEAN" \
  && grep -Fq '$count = is_scalar($raw_count) ? intval($raw_count) : 0;' "$R103_CACHECLEAN" \
  && grep -Fq "if (!is_object(\$result) || !method_exists(\$result, 'get')) {" "$R103_CACHECLEAN" \
  && ok "cachecleanFrom 跳过脏域名行/数组 name，count 标量归一且非对象结果按失败处理" \
  || bad "cachecleanFrom 仍对脏行/数组 name 告警，或 count 非标量拼接告警"
! grep -Fq "exit('make whm error')" "$R103_CONN" \
  && grep -Fq "setLastError('make whm error');" "$R103_CONN" \
  && grep -Fq 'if (!is_scalar($con)) {' "$R103_CONN" \
  && grep -Fq 'if (!is_object($result) || !method_exists($result,' "$R103_CONN" \
  && ok "connectionGet 失败返回 false 由 connectionFrom 渲染提示，connection 非标量兜底" \
  || bad "connectionGet 仍 exit 中断页面或 connection 缺失时模板告警"
grep -Fq 'in_array($code, array(0, 301, 302, 303, 307, 308), true)' "$R103_REWRITE" \
  && grep -Fq "exit('跳转方式不合法')" "$R103_REWRITE" \
  && grep -Fq "preg_match('/\\s/', \$src_host)" "$R103_REWRITE" \
  && grep -Fq "preg_match('/\\s/', \$dst_host)" "$R103_REWRITE" \
  && grep -Fq "str_replace('\$1','*',(string) \$ch['host'])" "$R103_REWRITE" \
  && ok "rewriteAdd 白名单跳转方式并拒绝空白域名，rewriteFrom 节点显式转字符串" \
  || bad "rewriteAdd 仍接受任意 code/空白目标或 rewriteFrom 传 null 给 str_replace"
grep -A4 -F 'if (!$opdir) {' "$R103_REWRITES" | grep -Fq 'return array();' \
  && ok "getRuleList 目录不可读时返回空数组避免模板 foreach 告警" \
  || bad "getRuleList 仍返回 false 导致规则列表页 foreach 告警"
for pair in \
  'vhost/control/rewrite.ctl.php|rewriteFrom' \
  'vhost/control/cache.ctl.php|cacheFrom' \
  'vhost/control/webwaf.ctl.php|webwafFrom'; do
  f="${pair%%|*}"; m="${pair#*|}"
  if grep -A4 -F "public function $m()" "$ROOT/data/kangle/nodewww/webftp/$f" | grep -Fq 'ep_session_release_lock();'; then
    ok "$m 只读读取 WHM/探测前释放会话锁，避免阻塞同会话并发请求"
  else
    bad "$m 读取 WHM/探测期间仍占用文件会话锁"
  fi
done
grep -Fq "\$status = (isset(\$_POST['status']) && is_scalar(\$_POST['status'])) ? intval(\$_POST['status']) : 0;" "$R103_WEBWAF" \
  && grep -Fq "is_scalar(\$probe['reason'])" "$R103_WEBWAF" \
  && grep -Fq '$installed = is_array($probe) && !empty($probe['"'"'installed'"'"']);' "$R103_WEBWAF" \
  && ok "webwaf 开关对 status 数组降级为 0，probe 缺失/非标量 reason 安全兜底" \
  || bad "webwaf 开关仍把 POST status 数组强转为 1 或对 probe 缺失键告警"
grep -Fq 'php tests/php/vhost_read_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP vhost_read_guard_test: PASS=' "$ROOT/tests/php/vhost_read_guard_test.php" \
  && ok "本轮新增 vhost_read_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 104 轮：域名/SSI/证书台账脏行、SSL 域名边界与只读页会话锁释放 ──────────
R104_DOMAIN="$ROOT/data/kangle/nodewww/webftp/vhost/control/domain.ctl.php"
R104_SSI="$ROOT/data/kangle/nodewww/webftp/vhost/control/ssi.ctl.php"
R104_SSL="$ROOT/data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php"
R104_CERT="$ROOT/data/kangle/nodewww/webftp/vhost/control/certledger.ctl.php"
R104_SESSION="$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php"
R104_INDEX="$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php"
R104_HTTP3="$ROOT/data/kangle/nodewww/webftp/vhost/control/http3.ctl.php"
R104_HSTS="$ROOT/data/kangle/nodewww/webftp/vhost/control/hsts.ctl.php"
[ "$(grep -Fc 'if (!is_array($domain)) {' "$R104_DOMAIN")" -ge 2 ] \
  && grep -Fq "(isset(\$domain['value']) && is_scalar(\$domain['value']))" "$R104_DOMAIN" \
  && ok "域名页普通/CDN 列表跳过非数组脏行并守卫非标量 value" \
  || bad "domain.show 仍对脏行写下标抛 TypeError 或 strval(array) 告警"
grep -Fq "is_array(\$map) && isset(\$map['name']) && is_scalar(\$map['name'])" "$R104_SSI" \
  && grep -Fq "\$map_id = (isset(\$map['id']) && is_scalar(\$map['id'])) ? intval(\$map['id']) : 0;" "$R104_SSI" \
  && ok "SSI 列表跳过脏行/缺 name 行并归一 id 为整数" \
  || bad "SSI 列表仍对非数组/缺 id 脏行告警或渲染空规则"
[ "$(grep -Fc 'ep_cert_filename_valid($domain)' "$R104_SSL")" -ge 3 ] \
  && grep -Fq "if (!is_array(\$info) || empty(\$info[0]) || !is_array(\$info[0])" "$R104_SSL" \
  && grep -Fq "isset(\$info[0]['name'], \$info[0]['value'])" "$R104_SSL" \
  && ok "SSL 三个域名入口校验非法域名与 info 行结构，阻断越界证书路径" \
  || bad "SSL domainSsl* 仍接受 ../ 等非法域名或对脏 info 行告警"
grep -Fq "if (!is_array(\$row) || !isset(\$row['type'], \$row['value'], \$row['name'])" "$R104_CERT" \
  && grep -Fq "\$uid = isset(\$user['uid']) && is_scalar(\$user['uid']) ? intval(\$user['uid']) : 0;" "$R104_CERT" \
  && grep -Fq "\$doc_root = isset(\$user['doc_root']) && is_scalar(\$user['doc_root']) ? strval(\$user['doc_root']) : '';" "$R104_CERT" \
  && ok "证书台账同步跳过脏 vhostinfo 行并归一 uid/gid/doc_root 标量" \
  || bad "证书台账同步仍对脏行/数组键调用 strncasecmp/explode 或 change_to_user 传数组"
grep -Fq "数据库配置缺失，请联系管理员" "$R104_SESSION" \
  && grep -Fq "\$db_type = isset(\$user['db_type']) && is_scalar(\$user['db_type'])" "$R104_SESSION" \
  && grep -Fq "is_object(\$db) && method_exists(\$db, 'password')" "$R104_SESSION" \
  && ok "改库密校验 db_type/db_name 标量并确认数据库对象方法存在" \
  || bad "改库密仍直接读脏 db_type/db_name 或对非对象数据库产品致命调用"
grep -Fq "\$defaults = array('db_quota' => 0, 'db_type' => '', 'port' => '', 'module' => '');" "$R104_INDEX" \
  && grep -Fq "strchr(strval(\$user['port']), 's')" "$R104_INDEX" \
  && grep -Fq "if (is_array(\$node_info) && isset(\$node_info['host']) && is_scalar(\$node_info['host']))" "$R104_INDEX" \
  && ok "站点首页归一缺失/非标量 user 字段并校验 node_info.host" \
  || bad "站点首页仍对脏/精简 user 行 strchr/下标访问告警"
grep -Fq "\$status = intval(ep_request_str('status')) === 1 ? 1 : 0;" "$R104_HTTP3" \
  && grep -Fq "\$include_subdomains = isset(\$_REQUEST['include_subdomains']) && is_scalar(\$_REQUEST['include_subdomains'])" "$R104_HSTS" \
  && ok "HTTP3 开关与 HSTS 选项对数组入参安全降级" \
  || bad "HTTP3/HSTS 仍把 POST 数组开关误当 1 或未做标量守卫"
for pair in \
  'vhost/control/protection.ctl.php|addProtectionTableFrom' \
  'vhost/control/speed.ctl.php|speedFrom' \
  'vhost/control/indexfile.ctl.php|indexfileFrom' \
  'vhost/control/response.ctl.php|gzipFrom' \
  'vhost/control/hsts.ctl.php|hstsFrom' \
  'vhost/control/http3.ctl.php|show'; do
  f="${pair%%|*}"; m="${pair#*|}"
  if grep -A4 -F "public function $m()" "$ROOT/data/kangle/nodewww/webftp/$f" | grep -Fq 'ep_session_release_lock();'; then
    ok "$m 只读 WHM/探测前释放会话锁，避免阻塞同会话并发请求"
  else
    bad "$m 读取 WHM/探测期间仍占用文件会话锁"
  fi
done
grep -Fq 'php tests/php/vhost_render_ssl_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP vhost_render_ssl_guard_test: PASS=' "$ROOT/tests/php/vhost_render_ssl_guard_test.php" \
  && ok "本轮新增 vhost_render_ssl_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 105 轮：健康探测数组开关、服务器/证书分发脏行、备份库配置守卫与 hostcdn 锁释放 ──
R105_HEALTH="$ROOT/data/kangle/nodewww/webftp/admin/control/health.ctl.php"
R105_SERVERS="$ROOT/data/kangle/nodewww/webftp/admin/control/servers.ctl.php"
R105_CDEP="$ROOT/data/kangle/nodewww/webftp/admin/control/certdeploy.ctl.php"
R105_BACKUP="$ROOT/data/kangle/nodewww/webftp/admin/control/backup.ctl.php"
R105_HCDN="$ROOT/data/kangle/nodewww/webftp/admin/control/hostcdn.ctl.php"
! grep -Fq "intval(\$_REQUEST['enabled'])" "$R105_HEALTH" \
  && ! grep -Fq "intval(\$_REQUEST['auto_del'])" "$R105_HEALTH" \
  && ! grep -Fq "intval(\$_REQUEST['notify'])" "$R105_HEALTH" \
  && grep -Fq "ep_request_str('notify', '1')" "$R105_HEALTH" \
  && ok "健康探测开关/选项改用 ep_request_str，POST 数组不再被 intval 误判为 1" \
  || bad "health 控制器仍对数组 enabled/auto_del/notify 做 intval 误开启或告警"
grep -Fq "if (is_array(\$slave) && isset(\$slave['slave']) && is_scalar(\$slave['slave']))" "$R105_SERVERS" \
  && grep -Fq '$clean_list = array();' "$R105_SERVERS" \
  && grep -Fq "if (!is_array(\$li) || !isset(\$li['server']) || !is_scalar(\$li['server'])) {" "$R105_SERVERS" \
  && grep -Fq "if (is_array(\$sl) && isset(\$sl['server'], \$sl['slave']) && is_scalar(\$sl['server']) && is_scalar(\$sl['slave'])" "$R105_SERVERS" \
  && grep -Fq "\$li['slaves'] = array();" "$R105_SERVERS" \
  && ok "服务器工具页/分页列表跳过脏辅服务器与脏主机行并归一 ns/slaves" \
  || bad "servers 控制器仍对脏 slave/server 行下标访问或聚合缺失键告警"
grep -Fq "if (is_array(\$n) && isset(\$n['name']) && is_scalar(\$n['name']))" "$R105_CDEP" \
  && grep -Fq "\$target = 'task#' . \$id;" "$R105_CDEP" \
  && grep -Fq "is_scalar(\$task['vhost']) && is_scalar(\$task['node'])" "$R105_CDEP" \
  && ok "证书分发列表跳过脏节点行，删除审计目标对脏 task 行安全回落" \
  || bad "certdeploy 仍对脏节点/任务行下标拼接告警"
grep -Fq "isset(\$GLOBALS['node_cfg']['localhost']) && is_array(\$GLOBALS['node_cfg']['localhost'])" "$R105_BACKUP" \
  && grep -Fq "\$port = isset(\$G['db_port']) && is_scalar(\$G['db_port']) ? intval(\$G['db_port']) : 3306;" "$R105_BACKUP" \
  && grep -Fq "\$user = isset(\$G['db_user']) && is_scalar(\$G['db_user']) ? strval(\$G['db_user']) : '';" "$R105_BACKUP" \
  && grep -Fq 'if ($port <= 0) {' "$R105_BACKUP" \
  && ok "check_mysql 对缺失 node_cfg 与非标量 db_user/db_passwd/db_port 安全降级" \
  || bad "check_mysql 仍直接下标访问 node_cfg/db_* 或把数组端口拼进 DSN"
if grep -A4 -F 'public function hostcdn()' "$R105_HCDN" | grep -Fq 'ep_session_release_lock();'; then
  ok "hostcdn 只读页在 WHM 建表/读链前释放会话锁，避免阻塞同会话并发请求"
else
  bad "hostcdn 读取 WHM 期间仍占用文件会话锁"
fi
grep -Fq 'php tests/php/admin_health_servers_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP admin_health_servers_guard_test: PASS=' "$ROOT/tests/php/admin_health_servers_guard_test.php" \
  && ok "本轮新增 admin_health_servers_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 106 轮：通知渠道脏行/数组摘要、辅服务器脏行与 skey 输出、远程备份脏配置 ──
R106_NOTIFY="$ROOT/data/kangle/nodewww/webftp/admin/control/notify.ctl.php"
R106_SLAVE="$ROOT/data/kangle/nodewww/webftp/admin/control/slave.ctl.php"
R106_BKP="$ROOT/data/kangle/nodewww/webftp/admin/control/backupremote.ctl.php"
grep -Fq "if (!is_array(\$row)) {" "$R106_NOTIFY" \
  && grep -Fq "isset(\$row['id']) && is_scalar(\$row['id']) ? intval(\$row['id']) : 0" "$R106_NOTIFY" \
  && grep -Fq "is_scalar(\$cfg['to']) ? strval(\$cfg['to']) : ''" "$R106_NOTIFY" \
  && grep -Fq "\$ch_name !== '' ? \$ch_name : ('#' . \$id)" "$R106_NOTIFY" \
  && grep -Fq "isset(\$channel['name']) && is_scalar(\$channel['name']) ? strval(\$channel['name']) : ''" "$R106_NOTIFY" \
  && ok "通知渠道列表/摘要/删除/切换/测试发送对脏行与数组字段安全降级" \
  || bad "notify 控制器仍对脏渠道行/数组 config 直接下标或 strval(array) 告警"
grep -Fq "if (!is_array(\$slave) || !\$slave) {" "$R106_SLAVE" \
  && grep -Fq "\$node['skey'] = isset(\$slave['skey']) && is_scalar(\$slave['skey']) ? strval(\$slave['skey']) : '';" "$R106_SLAVE" \
  && grep -Fq "is_array(\$slave) && isset(\$slave['server'], \$slave['slave'])" "$R106_SLAVE" \
  && grep -Fq "\$json['slaves'] = array_map(function (\$slave) {" "$R106_SLAVE" \
  && grep -Fq "\$row['ns'] = isset(\$row['ns']) && is_scalar(\$row['ns']) ? strval(\$row['ns']) : '';" "$R106_SLAVE" \
  && ok "辅服务器检测/列表跳过脏行、skey 标量归一且 JSON 仍按白名单剔除 skey" \
  || bad "slave 控制器仍对脏 slave 行下标告警或 JSON 泄露 skey"
grep -Fq "isset(\$setting['backup_remote_type']) && is_scalar(\$setting['backup_remote_type'])" "$R106_BKP" \
  && grep -Fq "is_scalar(\$saved) && \$saved !== ''" "$R106_BKP" \
  && grep -Fq "\$host = is_scalar(\$saved_host) ? strval(\$saved_host) : '';" "$R106_BKP" \
  && ok "远程备份表单/机密沿用/FTP 必填校验对非标量历史设置安全降级" \
  || bad "backupremote 仍对数组历史设置 trim/返回数组或误判必填"
grep -Fq 'php tests/php/admin_notify_slave_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP admin_notify_slave_guard_test: PASS=' "$ROOT/tests/php/admin_notify_slave_guard_test.php" \
  && ok "本轮新增 admin_notify_slave_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 107 轮：过滤关键词导出脏行、访问链只读页锁释放与多节点脏行/数组开关 ──────
R107_ACC="$ROOT/data/kangle/nodewww/webftp/admin/control/access.ctl.php"
R107_MN="$ROOT/data/kangle/nodewww/webftp/admin/control/manynode.ctl.php"
grep -Fq "if (is_array(\$key) && isset(\$key['value']) && is_scalar(\$key['value']))" "$R107_ACC" \
  && grep -Fq "\$list = is_array(\$list) ? \$list : array();" "$R107_ACC" \
  && grep -A6 -F 'public function filterFrom()' "$R107_ACC" | grep -Fq 'ep_session_release_lock();' \
  && grep -A6 -F 'public function ip()' "$R107_ACC" | grep -Fq 'ep_session_release_lock();' \
  && ok "过滤关键词导出跳过脏行，过滤/IP 封禁只读页读 WHM 前释放会话锁" \
  || bad "access saveFile 仍直接输出脏行 value 或只读页占住会话锁"
grep -Fq "if (!is_array(\$target) || !isset(\$target['node']) || !is_scalar(\$target['node'])) {" "$R107_MN" \
  && grep -Fq "\$status = isset(\$target['status']) && is_scalar(\$target['status']) ? intval(\$target['status']) : 0;" "$R107_MN" \
  && grep -Fq "if (!is_array(\$row)) {" "$R107_MN" \
  && grep -Fq '$clean_list = array();' "$R107_MN" \
  && ok "多节点列表跳过非数组节点行并安全聚合健康探测脏行/非标量字段" \
  || bad "manynode pageList 仍对脏节点/探测行直接下标或 strval(array) 告警"
grep -Fq "\$raw_status = ep_request_str('status', '', null, false);" "$R107_MN" \
  && grep -Fq "if (\$raw_status !== '0' && \$raw_status !== '1') {" "$R107_MN" \
  && grep -Fq "if (is_array(\$nodes) && !empty(\$nodes)) {" "$R107_MN" \
  && grep -Fq "is_scalar(\$result['error'])" "$R107_MN" \
  && grep -A6 -F 'public function toggle()' "$R107_MN" | grep -Fq 'ep_session_release_lock();' \
  && grep -A6 -F 'public function pageList()' "$R107_MN" | grep -Fq 'ep_session_release_lock();' \
  && ok "多节点自动同步开关严格解析 0/1、停用/列表释放会话锁且脏 error 安全降级" \
  || bad "manynode autoSync 仍把数组 status 误判为 1 或 toggle/pageList 占用会话锁"
grep -Fq 'php tests/php/admin_access_manynode_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP admin_access_manynode_guard_test: PASS=' "$ROOT/tests/php/admin_access_manynode_guard_test.php" \
  && ok "本轮新增 admin_access_manynode_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 108 轮：迁移数组参数、节点/登录口令标量守卫与线路同步提前释放锁 ────────
R108_MIG="$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php"
R108_NODES="$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php"
R108_SESS="$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php"
R108_VIEWS="$ROOT/data/kangle/nodewww/webftp/admin/control/views.ctl.php"
grep -Fq "\$migrate_port = intval(ep_request_str('migrate_port'));" "$R108_MIG" \
  && grep -Fq "\$raw_prefix = ep_request_str('migrate_prefix', '', null, false);" "$R108_MIG" \
  && grep -Fq "is_scalar(\$_SESSION['migrate_skey'])" "$R108_MIG" \
  && grep -Fq "\$_SESSION['migrate_temp_del'] = intval(ep_request_str('migrate_temp_del'));" "$R108_MIG" \
  && grep -Fq "\$this->migrate_nolog = \$_SESSION['migrate_nolog'] = intval(ep_request_str('migrate_nolog'));" "$R108_MIG" \
  && ok "迁移添加对数组端口/选项/前缀/会话安全码统一用 ep_request_str 标量解析" \
  || bad "migrate add 仍对数组端口/前缀 preg_match(array) 或 intval 误开启选项"
grep -Fq "\$saved_db_passwd = isset(\$GLOBALS['node_cfg'][\$name]['db_passwd']) && is_scalar" "$R108_NODES" \
  && grep -Fq "\$old_db_passwd = isset(\$GLOBALS['node_cfg'][\$name]['db_passwd']) && is_scalar" "$R108_NODES" \
  && grep -Fq "fixPriv', array(\$db_host, \$db_user, \$old_db_passwd, \$db_passwd)" "$R108_NODES" \
  && ok "节点编辑对历史数组 db_passwd 标量归一后再传 fixPriv" \
  || bad "nodes edit 仍把数组历史口令传进 fixPriv/比较或读取缺失键告警"
grep -Fq "is_scalar(\$GLOBALS['node_cfg']['localhost']['passwd'])" "$R108_SESS" \
  && grep -Fq "is_scalar(\$GLOBALS['node_cfg']['localhost']['user'])" "$R108_SESS" \
  && ok "管理员改密/登录对数组 node_cfg 账号口令安全降级为空串" \
  || bad "session 控制器仍对数组历史 passwd/user 做 strval 告警"
grep -Fq "\$bind_dir = is_scalar(\$bind_dir) ? strval(\$bind_dir) : '';" "$R108_VIEWS" \
  && grep -A6 -F 'public function viewsSync()' "$R108_VIEWS" | grep -Fq 'ep_session_release_lock();' \
  && ok "线路同步提前释放会话锁，数组 bind_dir 安全回落空串" \
  || bad "viewsSync 读取 bind 目录前仍占用会话锁或 strval(array) 告警"
grep -Fq 'php tests/php/admin_migrate_nodes_session_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP admin_migrate_nodes_session_guard_test: PASS=' "$ROOT/tests/php/admin_migrate_nodes_session_guard_test.php" \
  && ok "本轮新增 admin_migrate_nodes_session_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 109 轮：黑白名单 life_time 数组入参、只读页锁释放与流量/解析分页脏行 ──────
R109_BANIP="$ROOT/data/kangle/nodewww/webftp/vhost/control/banip.ctl.php"
R109_WL="$ROOT/data/kangle/nodewww/webftp/vhost/control/whitelist.ctl.php"
R109_FLOW="$ROOT/data/kangle/nodewww/webftp/admin/control/flow.ctl.php"
R109_REC="$ROOT/data/kangle/nodewww/webftp/admin/control/record.ctl.php"
grep -Fq "\$lifetime = intval(ep_request_str('life_time'));" "$R109_BANIP" \
  && grep -A6 -F 'public function addTableFrom()' "$R109_BANIP" | grep -Fq 'ep_session_release_lock();' \
  && grep -Fq "\$lifetime = intval(ep_request_str('life_time'));" "$R109_WL" \
  && grep -A6 -F 'public function addTableFrom()' "$R109_WL" | grep -Fq 'ep_session_release_lock();' \
  && ok "黑白名单 life_time 走标量解析（数组不再误成 1 分钟）且只读页先释放会话锁" \
  || bad "banip/whitelist 仍把数组 life_time 当 1 或只读页占用会话锁"
grep -Fq '$clean_flows = array();' "$R109_FLOW" \
  && grep -Fq "\$date_val = (isset(\$flows[0]['t']) && is_scalar(\$flows[0]['t'])) ? strval(\$flows[0]['t']) : '';" "$R109_FLOW" \
  && ok "流量排行跳过非数组脏行并对 date 做标量归一" \
  || bad "flowSort 仍对脏流量行/数组 t 产生模板告警"
grep -Fq '$list = is_array($list) ? $list : array();' "$R109_REC" \
  && grep -Fq '$clean_list = array();' "$R109_REC" \
  && ok "解析记录分页对 DAO false 兜底并跳过非数组脏行" \
  || bad "recordPageList 仍直接遍历 false 或让模板访问脏行"
grep -Fq 'php tests/php/vhost_whitelist_banip_flow_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP vhost_whitelist_banip_flow_guard_test: PASS=' "$ROOT/tests/php/vhost_whitelist_banip_flow_guard_test.php" \
  && ok "本轮新增 vhost_whitelist_banip_flow_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 110 轮：地区封禁数组 status/id、权限文案标量、抗 CC/CDN 只读页锁与 CDN 建表 ──
R110_GEO="$ROOT/data/kangle/nodewww/webftp/vhost/control/geoip.ctl.php"
R110_ACC="$ROOT/data/kangle/nodewww/webftp/vhost/control/anticc.ctl.php"
R110_CDN="$ROOT/data/kangle/nodewww/webftp/vhost/control/cdn.ctl.php"
grep -Fq "\$status = intval(ep_request_str('status', '-1', null, false));" "$R110_GEO" \
  && grep -Fq "\$id = intval(ep_request_str('id', '-1', null, false));" "$R110_GEO" \
  && grep -Fq "\$reason = is_scalar(\$permission) ? strval(\$permission) : '';" "$R110_GEO" \
  && grep -A6 -F 'public function show()' "$R110_GEO" | grep -Fq 'ep_session_release_lock();' \
  && ok "地区封禁开关/删除对数组 status/id 严格拒绝，权限文案标量兜底且只读页先释放锁" \
  || bad "geoip 仍把数组 status/id 误判为 1 或对数组权限 strval 告警/占住会话锁"
grep -A6 -F 'public function anticcFrom()' "$R110_ACC" | grep -Fq 'ep_session_release_lock();' \
  && ok "抗 CC 只读页在建表/读链前释放会话锁" \
  || bad "anticcFrom 读取 WHM 期间仍占用文件会话锁"
grep -A6 -F 'public function addTableFrom()' "$R110_CDN" | grep -Fq 'ep_session_release_lock();' \
  && grep -Fq 'if (is_array($tables)) {' "$R110_CDN" \
  && grep -Fq "if ((string) \$table === (string) \$tablename) {" "$R110_CDN" \
  && ok "CDN 封禁只读页释放会话锁，建表对非数组结果/SimpleXMLElement 节点安全比对" \
  || bad "cdn addTableFrom 占住会话锁或 addTable 直接 foreach(false)/对象比较失效"
grep -Fq 'php tests/php/vhost_geoip_anticc_cdn_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP vhost_geoip_anticc_cdn_guard_test: PASS=' "$ROOT/tests/php/vhost_geoip_anticc_cdn_guard_test.php" \
  && ok "本轮新增 vhost_geoip_anticc_cdn_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 111 轮：伪静态目录 id、文件分片数组与 ACME DNS 接口返回兜底 ────────────
R111_REW="$ROOT/data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php"
R111_FM="$ROOT/data/kangle/nodewww/webftp/admin/control/filemanager.ctl.php"
R111_ACME="$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php"
grep -Fq "\$id = intval(ep_request_str('id', '0', \$_GET));" "$R111_REW" \
  && [ "$(grep -Fc "\$raw_id = ep_request_str('id', '', \$_POST);" "$R111_REW")" -ge 2 ] \
  && ! grep -Fq "intval(\$_POST['id'])" "$R111_REW" \
  && ! grep -Fq "intval(\$_GET['id'])" "$R111_REW" \
  && ok "伪静态 show/edit/del 目录 id 统一标量解析，数组不再被 intval 成 1 误改首目录" \
  || bad "rewrites 仍对数组 id 做 intval 误选目录或直接读原始超全局"
grep -Fq "\$chunkIndex = intval(ep_request_str('chunk'));" "$R111_FM" \
  && grep -Fq "\$totalChunks = intval(ep_request_str('chunks', '1'));" "$R111_FM" \
  && ok "文件上传对数组 chunk/chunks 回落为 0/1 分片" \
  || bad "filemanager 上传仍对数组 chunk/chunks 做 intval 误判分片"
grep -Fq "删除 DNS 记录失败" "$R111_ACME" \
  && grep -Fq "if (!is_array(\$s)) {" "$R111_ACME" \
  && grep -Fq "intval(is_scalar(\$fail_limit) ? \$fail_limit : 0)" "$R111_ACME" \
  && grep -Fq "\$this->_tpl->assign('providers', is_array(\$providers) ? \$providers : array());" "$R111_ACME" \
  && ok "ACME DNS 删除/节流/凭据页对 API false/数组返回值安全兜底" \
  || bad "acmessl 仍对 API false/数组返回值直接取下标或拼接告警"
grep -Fq 'php tests/php/vhost_rewrites_filemanager_acme_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP vhost_rewrites_filemanager_acme_guard_test: PASS=' "$ROOT/tests/php/vhost_rewrites_filemanager_acme_guard_test.php" \
  && ok "本轮新增 vhost_rewrites_filemanager_acme_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 112 轮：WebappAPI 数组/异常响应守卫与 DockerApi 非标量容器 ID/标签守卫 ──────
R112_WA="$ROOT/data/kangle/nodewww/webftp/framework/api/webapp.api.php"
R112_DOCKER="$ROOT/data/kangle/nodewww/webftp/framework/api/docker.api.php"
grep -Fq "\$domain = is_scalar(\$domain) ? strval(\$domain) : '';" "$R112_WA" \
  && grep -Fq "\$dir = is_scalar(\$dir) ? strval(\$dir) : '';" "$R112_WA" \
  && grep -Fq "\$add_dir = is_scalar(\$add_dir) ? strval(\$add_dir) : '';" "$R112_WA" \
  && grep -Fq "trim(\$hi[0]) !== ''" "$R112_WA" \
  && grep -Fq "\$appid = is_scalar(\$appid) ? strval(\$appid) : '';" "$R112_WA" \
  && grep -Fq "!isset(\$response['code'])" "$R112_WA" \
  && ok "getPhyDir 对标量/数组参数与空 host 行安全归一，getInfo 守卫 appid 与异常响应" \
  || bad "webapp.api 仍对数组 domain/dir/appid 或缺失 code 响应产生致命/告警"
[ "$(grep -Fc "\$id = is_scalar(\$id) ? trim(strval(\$id)) : '';" "$R112_DOCKER")" -ge 2 ] \
  && grep -Fq "is_scalar(\$labels['com.nextpanel.role'])" "$R112_DOCKER" \
  && ok "DockerApi 对数组容器 id 与数组 infra 标签值安全降级" \
  || bad "docker.api 仍对数组 id/label 做字符串转换告警或误判 infra"
grep -Fq 'php tests/php/api_webapp_docker_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP api_webapp_docker_guard_test: PASS=' "$ROOT/tests/php/api_webapp_docker_guard_test.php" \
  && ok "本轮新增 api_webapp_docker_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 113 轮：ACME 节流数组参数/safe_dir 缺失、WebWAF 状态与缓存、HTTP3 未来缓存 ──
R113_TH="$ROOT/data/kangle/nodewww/webftp/framework/api/acmethrottle.api.php"
R113_WF="$ROOT/data/kangle/nodewww/webftp/framework/api/webwaf.api.php"
R113_H3="$ROOT/data/kangle/nodewww/webftp/framework/api/http3.api.php"
grep -Fq "\$base = (isset(\$GLOBALS['safe_dir']) && is_scalar(\$GLOBALS['safe_dir']))" "$R113_TH" \
  && grep -Fq "if (!is_scalar(\$domain)) {" "$R113_TH" \
  && grep -Fq "\$err = is_scalar(\$err) ? strval(\$err) : '';" "$R113_TH" \
  && grep -Fq "\$clean = preg_replace('/\s+/', ' ', strval(\$err));" "$R113_TH" \
  && grep -Fq "\$rows = \$st->fetchAll(PDO::FETCH_ASSOC);" "$R113_TH" \
  && ok "acmethrottle 对 safe_dir 缺失/数组域名与错误参数标量归一，保留既有空白压缩契约" \
  || bad "acmethrottle 仍对数组参数 strval 告警、safe_dir 缺失拼 /vhs.db 或未守卫 fetchAll"
grep -Fq "\$probe = is_array(\$probe) ? \$probe : array();" "$R113_WF" \
  && grep -Fq "if (!is_string(\$json) || \$json === '') {" "$R113_WF" \
  && ok "webwaf buildStatus 对数组探测结果兜底，writeCache 对编码失败不写坏缓存" \
  || bad "webwaf 仍对数组 reason/endpoint strval 告警或写入残缺缓存"
grep -Fq "if (\$age >= 0 && \$age < self::CACHE_TTL) {" "$R113_H3" \
  && ok "http3 未来时间戳缓存按过期处理，避免缓存永不过期" \
  || bad "http3 未来时间戳缓存仍长期命中"
grep -Fq 'php tests/php/api_throttle_webwaf_http3_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP api_throttle_webwaf_http3_guard_test: PASS=' "$ROOT/tests/php/api_throttle_webwaf_http3_guard_test.php" \
  && ok "本轮新增 api_throttle_webwaf_http3_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 114 轮：安全预设错误数组/safe_dir、MIME 脏行、DNS 域名分页与 Shell 查询输出 ──
R114_SEC="$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php"
R114_MIME="$ROOT/data/kangle/nodewww/webftp/vhost/control/mime.ctl.php"
R114_SHELL="$ROOT/data/kangle/nodewww/webftp/vhost/control/shell.ctl.php"
R114_DNSD="$ROOT/data/kangle/nodewww/webftp/admin/control/dnsdomain.ctl.php"
grep -Fq 'private function scalarErrors($errors)' "$R114_SEC" \
  && grep -Fq "implode('；', \$this->scalarErrors(\$errors))" "$R114_SEC" \
  && grep -Fq 'if (count($out) >= 5) {' "$R114_SEC" \
  && grep -Fq "安全目录未初始化，无法保存证书" "$R114_SEC" \
  && grep -Fq "(isset(\$setting['security_preset_mode']) && is_scalar(\$setting['security_preset_mode']))" "$R114_SEC" \
  && ok "安全预设错误数组收敛为标量并限制 5 条，safe_dir 缺失拒绝写证书、脏设置值安全降级" \
  || bad "security 控制器仍对嵌套错误 implode/数组设置 strval 告警，或 safe_dir 缺失写相对证书路径"
grep -Fq "if (!is_array(\$m)) {" "$R114_MIME" \
  && grep -Fq "\$mime_value = (isset(\$m['value']) && is_scalar(\$m['value'])) ? strval(\$m['value']) : '';" "$R114_MIME" \
  && ok "MIME 页跳过非数组脏行并归一数组 name/value" \
  || bad "mimeFrom 仍对脏行/数组 value strval 告警"
grep -Fq "is_scalar(\$out) ? strval(\$out) : ''" "$R114_SHELL" \
  && grep -Fq "(isset(\$user['uid']) && is_scalar(\$user['uid'])) ? intval(\$user['uid']) : 0" "$R114_SHELL" \
  && grep -Fq "(isset(\$GLOBALS['safe_dir']) && is_scalar(\$GLOBALS['safe_dir']))" "$R114_SHELL" \
  && ok "Shell 查询输出标量归一，mysqlDefaults 对数组 uid/safe_dir 安全返回空串" \
  || bad "shell query 仍 (string)数组或 mysqlDefaults 对脏 uid/safe_dir 告警/写错路径"
grep -Fq "\$raw_list = daocall('domains', 'domainPageList'" "$R114_DNSD" \
  && grep -Fq "is_scalar(\$count) ? intval(\$count) : 0" "$R114_DNSD" \
  && grep -Fq "'max_record' => (isset(\$row['max_record']) && is_scalar(\$row['max_record'])) ? intval(\$row['max_record']) : 0," "$R114_DNSD" \
  && ok "DNS 域名分页对 DAO false/脏行安全归一，count 标量兜底" \
  || bad "dnsdomainPageList 仍把 false/脏行交给模板或 count 非标量"
grep -Fq 'php tests/php/admin_security_mime_dnsdomain_shell_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP admin_security_mime_dnsdomain_shell_guard_test: PASS=' "$ROOT/tests/php/admin_security_mime_dnsdomain_shell_guard_test.php" \
  && ok "本轮新增 admin_security_mime_dnsdomain_shell_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 115 轮：HTTP 认证脏行/换行注入/safe_dir、错误文本与恢复目录标量过滤 ──
R115_HA="$ROOT/data/kangle/nodewww/webftp/framework/api/httpauth.api.php"
R115_HC="$ROOT/data/kangle/nodewww/webftp/vhost/control/httpauth.ctl.php"
R115_RC="$ROOT/data/kangle/nodewww/webftp/admin/control/restore.ctl.php"
grep -Fq "if (!is_array(\$user) || !isset(\$user['user'], \$user['passwd'])" "$R115_HA" \
  && grep -Fq "strpos(\$pw, \"\\n\") !== false" "$R115_HA" \
  && grep -Fq "!isset(\$GLOBALS['safe_dir']) || !is_scalar(\$GLOBALS['safe_dir'])" "$R115_HA" \
  && grep -Fq "return \$base . '/httpauth/' . \$vhost . '.txt';" "$R115_HA" \
  && ok "HTTP 认证 sync 跳过脏行并拒绝用户名/口令换行注入，safe_dir 缺失返回 false" \
  || bad "httpauth sync 仍对脏行告警/可换行注入额外账号，或 safe_dir 缺失拼相对路径"
grep -Fq "if (!isset(\$GLOBALS['last_error']) || !is_scalar(\$GLOBALS['last_error'])) {" "$R115_HC" \
  && grep -Fq "if (!is_array(\$row) || !isset(\$row['user']) || !is_scalar(\$row['user'])) {" "$R115_HC" \
  && ok "HTTP 认证控制器错误文本与用户列表对数组/脏行安全降级" \
  || bad "httpauth 控制器仍 strval(array) 错误或模板渲染脏行告警"
grep -Fq "\$ftp_dir = is_scalar(\$ftp_dir) ? strval(\$ftp_dir) : '';" "$R115_RC" \
  && grep -Fq "if (is_scalar(\$row)) {" "$R115_RC" \
  && ok "恢复页对数组 ftp_dir 与目录列表脏条目安全归一" \
  || bad "restoreForm 仍把数组 ftp_dir 传给接口或模板对数组条目 escape/substr 告警"
grep -Fq 'php tests/php/httpauth_restore_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP httpauth_restore_guard_test: PASS=' "$ROOT/tests/php/httpauth_restore_guard_test.php" \
  && ok "本轮新增 httpauth_restore_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 116 轮：Realip 数组消息/锁释放与 Host SSH 开关/改密标量解析 ──
R116_RP="$ROOT/data/kangle/nodewww/webftp/vhost/control/realip.ctl.php"
R116_HS="$ROOT/data/kangle/nodewww/webftp/admin/control/host.ctl.php"
grep -Fq "ep_request_str('enabled') === '1'" "$R116_HS" \
  && grep -Fq "ep_request_str('password', '', null, false)" "$R116_HS" \
  && grep -Fq "\$ssh_port = (is_array(\$ssh) && isset(\$ssh['port']) && is_scalar(\$ssh['port'])) ? strval(\$ssh['port']) : '';" "$R116_HS" \
  && ok "Host SSH 开关只认标量 1、改密密码标量解析、状态页对脏返回安全赋值" \
  || bad "host 控制器仍把 enabled 数组/任意真值当开启或把密码数组传给宿主接口"
grep -Fq "\$deny_msg = (is_scalar(\$check_result) && strval(\$check_result) !== '') ? strval(\$check_result) : '无权限操作';" "$R116_RP" \
  && grep -Fq "\$msg = is_scalar(\$msg) ? strval(\$msg) : '操作失败，请重试';" "$R116_RP" \
  && grep -A4 'public function realipForm()' "$R116_RP" | grep -Fq 'ep_session_release_lock();' \
  && ok "realip 只读页释放会话锁，数组无权限/失败消息安全回落" \
  || bad "realip 只读页仍占锁或对数组消息 strval 告警"
grep -Fq 'php tests/php/realip_host_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP realip_host_guard_test: PASS=' "$ROOT/tests/php/realip_host_guard_test.php" \
  && ok "本轮新增 realip_host_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 117 轮：只读锁/消息标量兜底、域名脏归属与 writeConfig 低负载 ──
R117_AS="$ROOT/data/kangle/nodewww/webftp/vhost/control/antisql.ctl.php"
R117_AU="$ROOT/data/kangle/nodewww/webftp/vhost/control/antiupload.ctl.php"
R117_FL="$ROOT/data/kangle/nodewww/webftp/vhost/control/flow.ctl.php"
R117_IX="$ROOT/data/kangle/nodewww/webftp/vhost/control/index.ctl.php"
R117_DM="$ROOT/data/kangle/nodewww/webftp/vhost/control/domain.ctl.php"
R117_UTH="$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php"
R117_CAP="$ROOT/data/kangle/nodewww/webftp/vhost/control/capability.ctl.php"
R117_H3="$ROOT/data/kangle/nodewww/webftp/vhost/control/http3.ctl.php"
R117_WW="$ROOT/data/kangle/nodewww/webftp/vhost/control/webwaf.ctl.php"
R117_ADM="$ROOT/data/kangle/nodewww/webftp/admin/control/domain.ctl.php"
R117_MSG="/tmp/ep_r117_msg.$$"
: > "$R117_MSG"
for f in anticc banip cache certledger connection geoip protection response rewrite whitelist antisql antiupload; do
  grep -Fq "\$msg = is_scalar(\$msg) ? strval(\$msg) : '操作失败，请重试';" "$ROOT/data/kangle/nodewww/webftp/vhost/control/$f.ctl.php" || echo "$f" >> "$R117_MSG"
done
if [ ! -s "$R117_MSG" ]; then
  ok "vhost 控制器 show_msg/showMsg 对数组消息统一回落，不再向模板传数组"
else
  bad "仍有控制器 show_msg 未对数组消息兜底：$(cat "$R117_MSG" 2>/dev/null)"
fi
rm -f "$R117_MSG"
grep -Fq "\$msg = (is_scalar(\$check_result) && strval(\$check_result) !== '') ? strval(\$check_result) : '无权限操作';" "$R117_AS" \
  && grep -Fq "\$msg = (is_scalar(\$check_result) && strval(\$check_result) !== '') ? strval(\$check_result) : '无权限操作';" "$R117_CAP" \
  && grep -Fq "\$msg = (is_scalar(\$check_result) && strval(\$check_result) !== '') ? strval(\$check_result) : '无权限操作';" "$R117_H3" \
  && grep -Fq "\$msg = (is_scalar(\$check_result) && strval(\$check_result) !== '') ? strval(\$check_result) : '无权限操作';" "$R117_WW" \
  && ok "访问控制拒绝页面分支对数组 checkAccess 返回回落字符串提示" \
  || bad "antisql/capability/http3/webwaf 仍把数组 checkAccess 直传模板 msg"
grep -A6 'public function antisqlFrom()' "$R117_AS" | grep -Fq 'ep_session_release_lock();' \
  && grep -A6 'public function antiuploadFrom()' "$R117_AU" | grep -Fq 'ep_session_release_lock();' \
  && grep -A6 'public function viewFlow()' "$R117_FL" | grep -Fq 'ep_session_release_lock();' \
  && grep -A10 'public function top()' "$R117_IX" | grep -Fq 'ep_session_release_lock();' \
  && grep -A6 'public function domainAdd()' "$R117_ADM" | grep -Fq 'ep_session_release_lock();' \
  && grep -A6 'public function domainDel()' "$R117_ADM" | grep -Fq 'ep_session_release_lock();' \
  && ok "antisql/antiupload/flow/top 只读页与 admin 保留域名写操作先释放会话锁" \
  || bad "只读页仍占锁阻塞同浏览器并发，或写保留域名未释放会话锁"
grep -Fq '$owner !== strval($vhost)' "$R117_DM" \
  && grep -Fq "if (is_array(\$vhostinfo) && (!isset(\$vhostinfo['recordid']) || !is_scalar(\$vhostinfo['recordid']))) {" "$R117_DM" \
  && grep -Fq "releaseForeignDomain(\$ret['vhost'], \$domain2, \$vhost)" "$R117_DM" \
  && grep -Fq "\$subdir = (isset(\$user['subdir']) && is_scalar(\$user['subdir'])) ? strval(\$user['subdir']) : '';" "$R117_DM" \
  && ok "domain 控制器对脏归属 fail-closed、recordid/子目录标量归一且保留泛域授权" \
  || bad "domain 控制器仍可能被脏 vhostinfo 行绕过归属校验或触发数组告警"
grep -Fq '$b_off !== $b_len' "$R117_UTH" \
  && grep -Fq '$h_off !== $h_len' "$R117_UTH" \
  && grep -Fq 'private function formatItemConfig($node, $keyname, $cfg_name)' "$R117_UTH" \
  && ok "writeConfig 分块写满头部/主体/尾部并保留短写长度校验" \
  || bad "writeConfig 仍逐项 fwrite 或丢失短写长度校验"
grep -Fq 'php tests/php/vhost_readonly_msg_domain_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP vhost_readonly_msg_domain_test: PASS=' "$ROOT/tests/php/vhost_readonly_msg_domain_test.php" \
  && ok "本轮新增 vhost_readonly_msg_domain_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 118 轮：建站/产品入参数组净化、计划任务脏行/路径与首页缓存 ──
R118_VAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/vhost.api.php"
R118_VPAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/vhostproduct.api.php"
R118_PDAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/product.dao.php"
R118_CRON="$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php"
R118_FLOW="$ROOT/data/kangle/nodewww/webftp/admin/control/flow.ctl.php"
R118_SET="$ROOT/data/kangle/nodewww/webftp/admin/control/setting.ctl.php"
R118_SESS="$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php"
R118_AIDX="$ROOT/data/kangle/nodewww/webftp/admin/control/index.ctl.php"
grep -Fq 'if (!is_array($params)) {' "$R118_VAPI" \
  && grep -Fq '$params[$pk] = '\'''\''' "$R118_VAPI" \
  && grep -Fq 'if (!is_scalar($name)) {' "$R118_VAPI" \
  && grep -Fq '产品服务不可用' "$R118_VAPI" \
  && grep -Fq 'if (!is_array($user)) {' "$R118_VAPI" \
  && ok "addVhost/checkName/getQuota 对数组入参与脏产品/用户行安全失败" \
  || bad "建站 API 仍可能因数组字段 trim/下标或 false 上调用 sell 致命告警"
grep -Fq 'foreach ($arr as $ak => $av)' "$R118_VPAPI" \
  && grep -Fq 'is_scalar($arr['\''cdn'\''])' "$R118_VPAPI" \
  && grep -Fq 'is_scalar($arr['\''speed_limit'\''])' "$R118_PDAO" \
  && grep -Fq 'isset($arr['\''speed_limit'\''])' "$R118_PDAO" \
  && ok "产品保存数组字段标量化，数组 speed_limit 不再被 intval 成 1*1024" \
  || bad "产品 API/DAO 仍把数组参数拼入 trim 或按错误带宽保存"
grep -Fq 'isset($user['\''cron'\'']) && is_scalar($user['\''cron'\''])' "$R118_CRON" \
  && grep -Fq 'if (!is_array($cron)) {' "$R118_CRON" \
  && grep -Fq 'isset($cron['\''cmd_type'\'']) && is_scalar($cron['\''cmd_type'\''])' "$R118_CRON" \
  && grep -Fq "preg_match('/^[A-Za-z0-9_.-]+\$/D', \$vhost)" "$R118_CRON" \
  && grep -Fq '站点名非法，无法写入计划任务文件' "$R118_CRON" \
  && ok "计划任务脏站点行/脏 cron 行安全跳过，非法站点名拒绝拼接 cron.d 路径" \
  || bad "计划任务仍可能对脏行告警或用 ../ 站点名写出/删除 cron 文件"
grep -A5 'public function flowSort()' "$R118_FLOW" | grep -Fq 'ep_session_release_lock();' \
  && grep -A7 'public function setFrom()' "$R118_SET" | grep -Fq 'ep_session_release_lock();' \
  && grep -A7 'public function index()' "$R118_SET" | grep -Fq 'ep_session_release_lock();' \
  && grep -A7 'public function add()' "$R118_SET" | grep -Fq 'ep_session_release_lock();' \
  && grep -A6 'public function foot2()' "$R118_SESS" | grep -Fq 'ep_session_release_lock();' \
  && grep -A7 'public function changePasswordForm()' "$R118_SESS" | grep -Fq 'ep_session_release_lock();' \
  && ok "后台流量页、设置页与用户底部栏/改密表单只读渲染前释放会话锁" \
  || bad "只读页面仍持有会话锁阻塞同浏览器并发请求"
grep -Fq 'kangle_info.cache' "$R118_AIDX" \
  && grep -Fq '$kmtime >= $now - 60' "$R118_AIDX" \
  && grep -Fq 'ep_write_file_atomic($kangle_cache_file' "$R118_AIDX" \
  && grep -Fq "apicall('nodes', 'getKangleInfo'" "$R118_AIDX" \
  && ok "admin 首页 Kangle 版本/类型 60 秒文件缓存，减少高频刷新 WHM 往返" \
  || bad "admin 首页仍每次刷新请求 WHM，或缓存缺失时未保留真实查询"
grep -Fq 'php tests/php/vhost_cron_setting_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP vhost_cron_setting_guard_test: PASS=' "$ROOT/tests/php/vhost_cron_setting_guard_test.php" \
  && ok "本轮新增 vhost_cron_setting_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 119 轮：通知脏渠道/数组配置守卫与 ensureTable 只读预检 ──
R119_NA="$ROOT/data/kangle/nodewww/webftp/framework/api/notify.api.php"
R119_ND="$ROOT/data/kangle/nodewww/webftp/framework/dao/notifychannel.dao.php"
grep -Fq 'if (!is_scalar($type)) {' "$R119_NA" \
  && grep -Fq 'if (!is_array($channel)) {' "$R119_NA" \
  && grep -Fq "渠道数据异常" "$R119_NA" \
  && grep -Fq 'if (!is_array($one) || !$one) {' "$R119_NA" \
  && grep -Fq "\$raw = (isset(\$channel['config']) && is_scalar(\$channel['config'])) ? strval(\$channel['config']) : '';" "$R119_NA" \
  && grep -Fq "if (!is_scalar(\$type)) {" "$R119_NA" \
  && grep -Fq 'if (!is_array($row)) {' "$R119_NA" \
  && ok "通知 API 对非标量类型/脏渠道行/数组配置安全降级，保留 headers 数组契约" \
  || bad "通知 API 仍对脏渠道行或数组配置 strval 告警/致命调用"
grep -Fq "SELECT name FROM sqlite_master WHERE type IN ('table','index') AND name IN" "$R119_ND" \
  && grep -Fq 'count(array_unique($found)) === count($wanted)' "$R119_ND" \
  && grep -Fq 'if (!is_array($arr)) {' "$R119_ND" \
  && grep -Fq "is_scalar(\$arr['createtime'])" "$R119_ND" \
  && grep -Fq 'is_scalar($error) ? strval($error)' "$R119_ND" \
  && grep -Fq "if (!is_array(\$result) || !isset(\$result['c'])) {" "$R119_ND" \
  && ok "通知渠道表建表前先只读预检省 DDL，DAO 脏入参与错误文本安全归一" \
  || bad "通知渠道仍每请求执行 DDL 或 DAO 对脏入参告警"
grep -Fq 'php tests/php/notify_dirty_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP notify_dirty_guard_test: PASS=' "$ROOT/tests/php/notify_dirty_guard_test.php" \
  && ok "本轮新增 notify_dirty_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 120 轮：DNS 凭据脏行/数组字段与远程备份设置标量化 ──
R120_DNS="$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php"
R120_REM="$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php"
grep -Fq 'private function credField($row, $key)' "$R120_DNS" \
  && grep -Fq "json_decode(\$this->credField(\$row, 'credential'), true)" "$R120_DNS" \
  && grep -Fq "if (!is_scalar(\$d)) {" "$R120_DNS" \
  && grep -Fq "if (!is_array(\$meta) || !isset(\$meta['cred'])) {" "$R120_DNS" \
  && grep -Fq "if (!is_scalar(\$fulldomain) || !is_scalar(\$txtvalue)) {" "$R120_DNS" \
  && ! grep -Fq "trim(\$row['domain'])" "$R120_DNS" \
  && ! grep -Fq "\$row['domain'] . '" "$R120_DNS" \
  && ok "DNS 凭据 API 对非数组/数组/空字段行统一标量化，hook 参数边界安全失败" \
  || bad "DNS 凭据 API 仍直接 trim/切片脏凭据行或 hook 非标量数组"
grep -Fq '$clean[$sk] = '\'''\''' "$R120_REM" \
  && grep -Fq '$this->setting = $clean;' "$R120_REM" \
  && grep -Fq '$type_raw = (is_array($setting) && isset($setting['\''backup_remote_type'\'']) && is_scalar($setting['\''backup_remote_type'\'']))' "$R120_REM" \
  && [ "$(grep -Fc '$setting = $this->setting;' "$R120_REM")" -ge 4 ] \
  && grep -Fq "is_scalar(\$this->setting[\$key])" "$R120_REM" \
  && ok "远程备份设置入口与四类存储构造器统一标量化，数组设置不再触发 trim 类型错误" \
  || bad "远程备份设置/构造器仍把数组值直接 trim 或传入存储适配器"
grep -Fq 'php tests/php/dns_cred_remote_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP dns_cred_remote_guard_test: PASS=' "$ROOT/tests/php/dns_cred_remote_guard_test.php" \
  && ok "本轮新增 dns_cred_remote_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 121 轮：安全预设深度加固（认证伪造头/抗投毒响应/私钥暴露/BIND 防污染） ──
R121_SEC="$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php"
R121_CDN="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php"
R121_BIND="$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php"
R121_DNS="$ROOT/data/kangle/nodewww/webftp/framework/api/dnspreset.api.php"
R121_TPL="$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html"
grep -Fq "const CHAIN_POISON_XFWDUSER = 'secpreset_poison_xfwduser_v1';" "$R121_SEC" \
  && grep -Fq "self::CHAIN_POISON_XFWDUSER => 'X-Forwarded-User'" "$R121_SEC" \
  && grep -Fq "self::CHAIN_POISON_XCLIENTCERT => 'X-Forwarded-Client-Cert'" "$R121_SEC" \
  && grep -Fq "self::CHAIN_POISON_XSSLCLIENT => 'X-SSL-Client-S-DN'" "$R121_SEC" \
  && grep -Fq "'mark_add_header#corp'" "$R121_SEC" \
  && grep -Fq "'Cross-Origin-Resource-Policy'" "$R121_SEC" \
  && grep -Fq "'mark_remove_header#appctx'" "$R121_SEC" \
  && grep -Fq "object-src 'none'" "$R121_SEC" \
  && grep -Fq 'key|pem|p12|pfx|jks|keystore|kdbx|ovpn|ppk|mobileconfig' "$R121_SEC" \
  && [ "$(grep -Fc 'static $cached = null;' "$R121_SEC")" -ge 3 ] \
  && grep -Fq 'const CHAIN_POISON_XFWDUSER = '\''secpreset_cdn_poison_xfwduser_v1'\'';' "$R121_CDN" \
  && grep -Fq "'xfwduser' => array('secpreset_cdn_poison_xfwduser_v1', 'X-Forwarded-User', 'xorig')" "$R121_CDN" \
  && grep -Fq "'xsslclient' => array('secpreset_cdn_poison_xsslclient_v1', 'X-SSL-Client-S-DN', 'xorig')" "$R121_CDN" \
  && grep -Fq "'mark_add_header#corp'" "$R121_CDN" \
  && grep -Fq "'mark_remove_header#envoytime'" "$R121_CDN" \
  && grep -Fq "object-src 'none'" "$R121_CDN" \
  && [ "$(grep -Fc 'key|pem|p12|pfx|jks|keystore|kdbx|ovpn|ppk|mobileconfig' "$R121_CDN")" -ge 2 ] \
  && [ "$(grep -Fc 'static $cached = null;' "$R121_CDN")" -ge 3 ] \
  && ok "Web/CDN 安全预设新增认证伪造头/CORP/CSP object-src/私钥暴露拦截与静态缓存" \
  || bad "Web/CDN 安全预设缺少认证伪造头/抗劫持响应/私钥暴露拦截或静态缓存"
grep -Fq 'auth-nxdomain no;' "$R121_BIND" \
  && grep -Fq 'dnssec-validation no;' "$R121_BIND" \
  && grep -Fq "'nxdomain_aa_guard', 'dnssec_validation_off'" "$R121_DNS" \
  && ok "BIND 预设渲染 auth-nxdomain/dnssec-validation 防缓存投毒并声明功能项" \
  || bad "DNS 预设仍缺少 NXDOMAIN AA 与 DNSSEC 验证防投毒加固"
grep -Fq 'X-Forwarded-User' "$R121_TPL" \
  && grep -Fq 'Cross-Origin-Resource-Policy' "$R121_TPL" \
  && grep -Fq "object-src 'none'" "$R121_TPL" \
  && grep -Fq 'key/pem/p12/pfx' "$R121_TPL" \
  && grep -Fq 'auth-nxdomain no' "$R121_TPL" \
  && grep -Fq 'dnssec-validation no' "$R121_TPL" \
  && ok "后台安全页文案同步说明新增抗污染/抗劫持/抗投毒与私钥防护能力" \
  || bad "后台安全页文案未同步新增安全保护能力"
grep -Fq 'php tests/php/security_deep_hardening_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP security_deep_hardening_test: PASS=' "$ROOT/tests/php/security_deep_hardening_test.php" \
  && ok "本轮新增 security_deep_hardening_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 122 轮：计划任务/备份/CDN 节点数组入参与安全预设二次加固 ──────────
R122_AC="$ROOT/data/kangle/nodewww/webftp/admin/control/admincron.ctl.php"
R122_ACAPI="$ROOT/data/kangle/nodewww/webftp/framework/api/admincron.api.php"
R122_BK="$ROOT/data/kangle/nodewww/webftp/admin/control/backup.ctl.php"
R122_CDN="$ROOT/data/kangle/nodewww/webftp/api/control/cdn.ctl.php"
R122_WF="$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php"
R122_SEC="$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php"
R122_CDNP="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php"
R122_TPL="$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html"
grep -Fq 'private function requestId()' "$R122_AC" \
  && grep -Fq 'private function cleanTask($task)' "$R122_AC" \
  && grep -Fq "ep_request_str('enabled', '0') === '1'" "$R122_AC" \
  && grep -Fq 'is_scalar($log)' "$R122_AC" \
  && ! grep -Fq "intval(isset(\$_REQUEST['id'])" "$R122_AC" \
  && grep -Fq 'if (!is_scalar($cron))' "$R122_ACAPI" \
  && grep -Fq 'if (!is_scalar($expr))' "$R122_ACAPI" \
  && grep -Fq "is_scalar(\$setting['backup_dir'])" "$R122_BK" \
  && grep -Fq "is_scalar(\$backup_save_place)" "$R122_BK" \
  && grep -Fq 'if (!is_array($listdir))' "$R122_BK" \
  && grep -Fq '$clean_dirs[] = strval($item);' "$R122_BK" \
  && grep -Fq "is_scalar(\$vh['name'])" "$R122_CDN" \
  && grep -Fq "is_scalar(\$vh['sync_seq'])" "$R122_CDN" \
  && grep -Fq '$errText = array();' "$R122_CDN" \
  && grep -Fq 'is_scalar($err)' "$R122_CDN" \
  && grep -Fq "is_scalar(\$_REQUEST['dir'])" "$R122_WF" \
  && grep -Fq "is_scalar(\$_REQUEST['file'])" "$R122_WF" \
  && ok "计划任务/备份/CDN 节点与 WebFTP 的数组入参与脏行守卫已接线" \
  || bad "计划任务/备份/CDN 节点/WebFTP 仍存在数组入参或脏行风险"
grep -Fq 'CHAIN_POISON_XAUTHUSERHDR' "$R122_SEC" \
  && grep -Fq "CHAIN_POISON_XAUTHUSERHDR => 'X-Auth-User'" "$R122_SEC" \
  && grep -Fq "CHAIN_POISON_XFWDPREF => 'X-Forwarded-Preferred-Username'" "$R122_SEC" \
  && grep -Fq 'CHAIN_POISON_XAUTHUSERHDR' "$R122_CDNP" \
  && grep -Fq "'X-Auth-Request-User'" "$R122_CDNP" \
  && grep -Fq "upgrade-insecure-requests" "$R122_SEC" \
  && grep -Fq "upgrade-insecure-requests" "$R122_CDNP" \
  && grep -Fq "'X-Page-Speed'" "$R122_SEC" \
  && grep -Fq "'X-Mod-Pagespeed'" "$R122_SEC" \
  && grep -Fq "'X-Backend'" "$R122_SEC" \
  && grep -Fq "'X-Page-Speed'" "$R122_CDNP" \
  && grep -Fq "'X-Mod-Pagespeed'" "$R122_CDNP" \
  && grep -Fq "'X-Backend'" "$R122_CDNP" \
  && [ "$(grep -Fc 'static $cached = null;' "$R122_CDNP")" -ge 4 ] \
  && ok "安全预设二次加固：认证代理头/CSP 混合内容升级/指纹剥离与上传正则缓存" \
  || bad "安全预设二次加固项缺失"
grep -Fq 'X-Auth-User' "$R122_TPL" \
  && grep -Fq 'X-Forwarded-Preferred-Username' "$R122_TPL" \
  && grep -Fq 'upgrade-insecure-requests' "$R122_TPL" \
  && grep -Fq 'X-Page-Speed' "$R122_TPL" \
  && ok "后台安全页文案同步说明认证代理头/CSP 升级/指纹剥离" \
  || bad "后台安全页文案未同步第122轮安全能力"
grep -Fq 'php tests/php/admin_cron_backup_cdn_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP admin_cron_backup_cdn_guard_test: PASS=' "$ROOT/tests/php/admin_cron_backup_cdn_guard_test.php" \
  && ok "本轮新增 admin_cron_backup_cdn_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 123 轮：证书台账/首页/错误页数组入参与建表预检 + 安全预设来源头加固 ──
R123_CERT="$ROOT/data/kangle/nodewww/webftp/vhost/control/certledger.ctl.php"
R123_IDX="$ROOT/data/kangle/nodewww/webftp/vhost/control/indexfile.ctl.php"
R123_INFO="$ROOT/data/kangle/nodewww/webftp/vhost/control/info.ctl.php"
R123_DAO="$ROOT/data/kangle/nodewww/webftp/framework/dao/admincron.dao.php"
R123_SEC="$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php"
R123_CDNP="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php"
R123_TPL="$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html"
grep -Fq "intval(ep_request_str('id', '0'))" "$R123_CERT" \
  && grep -Fq "sqlite_master WHERE type = 'table'" "$R123_CERT" \
  && grep -Fq 'idx_cert_ledger_vhost' "$R123_CERT" \
  && grep -Fq 'if ($has_table && $has_index)' "$R123_CERT" \
  && grep -Fq "intval(ep_request_str('id', '0'))" "$R123_IDX" \
  && grep -Fq "intval(ep_request_str('name', '0'))" "$R123_INFO" \
  && grep -Fq "PRAGMA table_info(admin_cron)" "$R123_DAO" \
  && [ "$(grep -Fc "PRAGMA table_info(admin_cron)" "$R123_DAO")" -ge 2 ] \
  && ok "证书台账/首页文件/错误页数组入参标量化与建表只读预检已接线" \
  || bad "证书台账/首页文件/错误页仍存在数组入参或建表重复 DDL 风险"
grep -Fq 'CHAIN_POISON_XORIGINIP' "$R123_SEC" \
  && grep -Fq "CHAIN_POISON_XORIGINIP => 'X-Originating-IP'" "$R123_SEC" \
  && grep -Fq "CHAIN_POISON_XREMOTEIP => 'X-Remote-IP'" "$R123_SEC" \
  && grep -Fq "CHAIN_POISON_XREMOTEADDR => 'X-Remote-Addr'" "$R123_SEC" \
  && grep -Fq "CHAIN_POISON_XPROXYUSERIP => 'X-ProxyUser-Ip'" "$R123_SEC" \
  && grep -Fq 'CHAIN_POISON_XORIGINIP' "$R123_CDNP" \
  && grep -Fq "'X-Originating-IP'" "$R123_CDNP" \
  && grep -Fq "'X-Remote-IP'" "$R123_CDNP" \
  && grep -Fq "'X-Remote-Addr'" "$R123_CDNP" \
  && grep -Fq "'X-ProxyUser-Ip'" "$R123_CDNP" \
  && grep -Fq 'block-all-mixed-content' "$R123_SEC" \
  && grep -Fq 'block-all-mixed-content' "$R123_CDNP" \
  && grep -Fq "'X-SourceFiles'" "$R123_SEC" \
  && grep -Fq "'X-SourceFiles'" "$R123_CDNP" \
  && ok "安全预设新增来源伪造 IP 头拦截/CSP 混合内容加固/X-SourceFiles 剥离" \
  || bad "安全预设缺少来源伪造 IP 头/CSP 混合内容加固/X-SourceFiles 剥离"
grep -Fq 'X-Originating-IP' "$R123_TPL" \
  && grep -Fq 'X-ProxyUser-Ip' "$R123_TPL" \
  && grep -Fq 'block-all-mixed-content' "$R123_TPL" \
  && grep -Fq 'X-SourceFiles' "$R123_TPL" \
  && ok "后台安全页文案同步说明来源伪造头/混合内容加固/指纹剥离" \
  || bad "后台安全页文案未同步第123轮安全能力"
grep -Fq 'php tests/php/certledger_index_info_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP certledger_index_info_guard_test: PASS=' "$ROOT/tests/php/certledger_index_info_guard_test.php" \
  && ok "本轮新增 certledger_index_info_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 124 轮：健康/证书任务建表预检、错误页脏行与安全预设权限/来源头加固 ──
R124_HN="$ROOT/data/kangle/nodewww/webftp/framework/dao/healthnode.dao.php"
R124_CT="$ROOT/data/kangle/nodewww/webftp/framework/dao/certtask.dao.php"
R124_INFO="$ROOT/data/kangle/nodewww/webftp/vhost/control/info.ctl.php"
R124_WF="$ROOT/data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php"
R124_SH="$ROOT/data/kangle/nodewww/webftp/vhost/control/shell.ctl.php"
R124_SEC="$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php"
R124_CDNP="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php"
R124_TPL="$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html"
grep -Fq "PRAGMA table_info(" "$R124_HN" \
  && grep -Fq 'PRAGMA index_list(' "$R124_HN" \
  && grep -Fq 'if ($schema_ok)' "$R124_HN" \
  && grep -Fq "PRAGMA table_info(" "$R124_CT" \
  && grep -Fq 'PRAGMA index_list(' "$R124_CT" \
  && grep -Fq 'if ($schema_ok)' "$R124_CT" \
  && grep -Fq '$list[] = array(' "$R124_INFO" \
  && grep -Fq "'name' => (isset(\$row['name']) && is_scalar(\$row['name']))" "$R124_INFO" \
  && grep -Fq "ep_request_str('is_dir')" "$R124_WF" \
  && grep -Fq "ep_request_str('-c')" "$R124_SH" \
  && ok "健康/证书任务建表只读预检、错误页脏行与 WebFTP/Shell 数组入参守卫已接线" \
  || bad "健康/证书任务建表或错误页/控制层仍存在重复 DDL/数组入参风险"
grep -Fq 'CHAIN_POISON_XORIGFWD' "$R124_SEC" \
  && grep -Fq "CHAIN_POISON_XORIGFWD => 'X-Original-Forwarded-For'" "$R124_SEC" \
  && grep -Fq 'CHAIN_POISON_XORIGFWD' "$R124_CDNP" \
  && grep -Fq "'X-Original-Forwarded-For'" "$R124_CDNP" \
  && grep -Fq "'Server-Timing'" "$R124_SEC" \
  && grep -Fq "'Server-Timing'" "$R124_CDNP" \
  && grep -Fq 'serial=(), bluetooth=(), nfc=()' "$R124_SEC" \
  && grep -Fq 'serial=(), bluetooth=(), nfc=()' "$R124_CDNP" \
  && grep -Fq 'identity-credentials-get=()' "$R124_SEC" \
  && grep -Fq 'otp-credentials=()' "$R124_CDNP" \
  && ok "安全预设新增 X-Original-Forwarded-For/Server-Timing 与 Permissions-Policy 扩展" \
  || bad "安全预设缺少来源头/Server-Timing/Permissions-Policy 加固"
grep -Fq 'X-Original-Forwarded-For' "$R124_TPL" \
  && grep -Fq 'Server-Timing' "$R124_TPL" \
  && grep -Fq 'identity-credentials-get=()' "$R124_TPL" \
  && grep -Fq 'otp-credentials=()' "$R124_TPL" \
  && ok "后台安全页文案同步说明新增来源头/Server-Timing/Permissions-Policy 能力" \
  || bad "后台安全页文案未同步第124轮安全能力"
grep -Fq 'php tests/php/health_certtask_lowload_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP health_certtask_lowload_guard_test: PASS=' "$ROOT/tests/php/health_certtask_lowload_guard_test.php" \
  && ok "本轮新增 health_certtask_lowload_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 125 轮：API nonce/DNS 建库只读预检与安全预设异常调试头剥离 ──
R125_RT="$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"
R125_UT="$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php"
R125_SEC="$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php"
R125_CDNP="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php"
R125_TPL="$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html"
grep -Fq "sqlite_master WHERE type = 'table' AND name = 'ep_api_nonce'" "$R125_RT" \
  && grep -Fq 'if (!$exists)' "$R125_RT" \
  && grep -Fq 'CREATE TABLE IF NOT EXISTS ep_api_nonce' "$R125_RT" \
  && grep -Fq "SELECT name FROM sqlite_master WHERE type IN ('table', 'index')" "$R125_UT" \
  && grep -Fq 'if (!$schema_ready)' "$R125_UT" \
  && grep -Fq "count(array_unique(\$found)) === 7" "$R125_UT" \
  && grep -Fq "idx_records_domain_view', 'idx_domains_server'" "$R125_UT" \
  && ok "API nonce 表与 DNS 建库均先只读 sqlite_master 预检，齐全时跳过 DDL" \
  || bad "API nonce/DNS 建库仍每请求执行 DDL 或缺少预检"
grep -Fq "'X-Exception'" "$R125_SEC" \
  && grep -Fq "'X-Exception-Message'" "$R125_SEC" \
  && grep -Fq "'X-Stacktrace'" "$R125_SEC" \
  && grep -Fq "'X-Stack-Trace'" "$R125_SEC" \
  && grep -Fq "'X-Debug'" "$R125_SEC" \
  && grep -Fq "'X-Debug-Message'" "$R125_SEC" \
  && grep -Fq "'X-Exception'" "$R125_CDNP" \
  && grep -Fq "'X-Exception-Message'" "$R125_CDNP" \
  && grep -Fq "'X-Stacktrace'" "$R125_CDNP" \
  && grep -Fq "'X-Stack-Trace'" "$R125_CDNP" \
  && grep -Fq "'X-Debug'" "$R125_CDNP" \
  && grep -Fq "'X-Debug-Message'" "$R125_CDNP" \
  && grep -Fq 'X-Exception/X-Stacktrace/X-Debug' "$R125_TPL" \
  && ok "Web/CDN 响应加固剥离异常堆栈/调试头并同步安全页文案" \
  || bad "安全预设缺少异常堆栈/调试头剥离或文案未同步"
grep -Fq 'php tests/php/nonce_dns_lowload_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP nonce_dns_lowload_guard_test: PASS=' "$ROOT/tests/php/nonce_dns_lowload_guard_test.php" \
  && ok "本轮新增 nonce_dns_lowload_guard_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 126 轮：PHP-CGI/HTTPoxy/云认证头预设加固与 PHP 可靠性守卫 ──
R126_SEC="$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php"
R126_CDNP="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php"
R126_TPL="$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html"
R126_ACME="$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php"
R126_CERT="$ROOT/data/kangle/nodewww/webftp/api/control/cert.ctl.php"
R126_FM="$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php"
R126_MIG="$ROOT/data/kangle/nodewww/webftp/admin/control/migrate.ctl.php"
R126_VH="$ROOT/data/kangle/nodewww/webftp/admin/control/vhost.ctl.php"
R126_NOTIFY="$ROOT/data/kangle/nodewww/webftp/framework/api/notify.api.php"
grep -Fq 'CHAIN_POISON_PROXY' "$R126_SEC" \
  && grep -Fq "CHAIN_POISON_PROXY => 'Proxy'" "$R126_SEC" \
  && grep -Fq 'CHAIN_POISON_PROXY' "$R126_CDNP" \
  && grep -Fq "'secpreset_cdn_poison_proxy_v1', 'Proxy', 'xorig'" "$R126_CDNP" \
grep -Fq "CHAIN_POISON_XMSPRINCIPAL => 'X-MS-CLIENT-PRINCIPAL'" "$R126_SEC" \
  && grep -Fq "'secpreset_cdn_poison_xamznoidc_v1', 'X-Amzn-Oidc-Data', 'xorig'" "$R126_CDNP" \
  && grep -Fq 'auto_prepend_file|auto_append_file)[[:space:]]*(?:=|%3d|%3D)' "$R126_SEC" \
  && grep -Fq 'auto_prepend_file|auto_append_file)[[:space:]]*(?:=|%3d|%3D)' "$R126_CDNP" \
  && grep -Fq '%[aA][dD][dD]?' "$R126_SEC" \
  && grep -Fq '%[aA][dD][dD]?' "$R126_CDNP" \
  && ok "Web/CDN 预设新增 HTTPoxy/主机/Cookie/云认证伪造头与 PHP-CGI 参数注入拦截" \
  || bad "安全预设缺少 HTTPoxy/云认证头或 PHP-CGI 参数注入规则"
grep -Fq 'Proxy（HTTPoxy）' "$R126_TPL" \
  && grep -Fq 'PHP-CGI 查询串参数注入' "$R126_TPL" \
  && grep -Fq 'X-MS-CLIENT-PRINCIPAL' "$R126_TPL" \
  && grep -Fq 'X-Goog-IAP-JWT-Assertion' "$R126_TPL" \
  && ok "后台安全页文案同步 HTTPoxy/PHP-CGI/云认证头防护能力" \
  || bad "后台安全页文案未同步第126轮安全能力"
grep -Fq 'if (is_array($confs))' "$R126_ACME" \
  && grep -Fq 'if (is_link($domainDir) || !is_dir($domainDir))' "$R126_ACME" \
  && grep -Fq 'if (is_array($confs))' "$R126_CERT" \
  && grep -Fq 'if (is_link($certDir) || !is_dir($certDir))' "$R126_CERT" \
  && grep -Fq '$files = @glob($dir . '\''/*'\'');' "$R126_FM" \
  && grep -Fq '$db_passwd_cfg' "$R126_MIG" \
  && grep -Fq "!isset(\$vh_info['db_quota'])" "$R126_MIG" \
  && grep -Fq "isset(\$list[\$i]['product_id']) && is_scalar(\$list[\$i]['product_id'])" "$R126_VH" \
  && grep -Fq "bin2hex(random_bytes(16)) . '.ep@' . \$host" "$R126_NOTIFY" \
  && ok "ACME/证书/文件清理/迁移/站点列表/通知 Message-ID 可靠性守卫已接线" \
  || bad "第126轮 PHP 可靠性守卫缺失"
grep -Fq 'php tests/php/preset_phpcgi_proxy_reliability_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP preset_phpcgi_proxy_reliability_test: PASS=' "$ROOT/tests/php/preset_phpcgi_proxy_reliability_test.php" \
  && ok "本轮新增 preset_phpcgi_proxy_reliability_test 已注册到 Makefile" \
  || bad "本轮新增 PHP 测试未注册到 Makefile"

# ── 第 127 轮：PHP/MySQL/phpMyAdmin 官方安全补丁默认自动同步与后台一键开关 ──
R127_TOOL="$ROOT/tools/security-patch-sync.sh"
R127_HOST="$ROOT/data/kangle/nodewww/webftp/framework/api/host.api.php"
R127_CTL="$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php"
R127_TPL="$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html"
R127_RT="$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"
R127_ENV="$ROOT/.env.example"
R127_INST="$ROOT/install.sh"
R127_UPG="$ROOT/upgrade.sh"
R127_NP="$ROOT/np.sh"
R127_UNI="$ROOT/uninstall.sh"
R127_PMA_IDX="$ROOT/data/kangle/nodewww/dbadmin/index.php"
R127_NODES="$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php"
[[ -x "$R127_TOOL" ]] \
  && grep -Fq 'tools/php-security-sync.sh' "$R127_TOOL" \
  && grep -Fq 'build --pull mysql' "$R127_TOOL" \
  && grep -Fq 'phpMyAdmin-${latest}-all-languages.tar.gz' "$R127_TOOL" \
  && grep -Fq 'sha256sum' "$R127_TOOL" \
  && grep -Fq -- '--set-enabled' "$R127_TOOL" \
  && grep -Fq -- '--install-schedule' "$R127_TOOL" \
  && grep -Fq -- '--remove-schedule' "$R127_TOOL" \
  && ok "统一安全补丁同步脚本覆盖 PHP/MySQL/phpMyAdmin、SHA256 校验与调度开关" \
  || bad "安全补丁统一同步脚本缺失或能力不完整"
grep -Fq 'function ep_security_patch_status()' "$R127_RT" \
  && grep -Fq "'toggleAutoPatch' => CSRF_REAUTH_NONE" "$R127_RT" \
  && grep -Fq "\$mysql_ok = is_file(\$dbadmin_base . '/mysql/index.php');" "$R127_RT" \
  && grep -Fq "Version.php');" "$R127_RT" \
  && grep -Fq 'public function getAutoPatchStatus()' "$R127_HOST" \
  && grep -Fq 'public function setAutoPatch($enabled)' "$R127_HOST" \
  && grep -Fq 'com.docker.compose.project.working_dir' "$R127_HOST" \
  && grep -Fq -- '--set-enabled' "$R127_HOST" \
  && grep -Fq 'public function toggleAutoPatch()' "$R127_CTL" \
  && grep -Fq "apicall('host', 'setAutoPatch'" "$R127_CTL" \
  && grep -Fq 'a=toggleAutoPatch' "$R127_TPL" \
  && grep -Fq '一键关闭自动同步' "$R127_TPL" \
  && grep -Fq '一键开启自动同步' "$R127_TPL" \
  && grep -Fq '{{$csrf_field}}' "$R127_TPL" \
  && ok "后台安全页增加 PHP/MySQL/phpMyAdmin 安全补丁自动同步状态与一键开关（CSRF/POST/审计）" \
  || bad "后台一键开关接线不完整"
grep -Fq "is_file(__DIR__ . '/runtime/index.php') ? 'runtime/' : 'mysql/'" "$R127_PMA_IDX" \
  && grep -Fq "is_file(\$phpmyadmin_base . '/runtime/index.php') ? \$phpmyadmin_base . '/runtime' : \$phpmyadmin_base . '/mysql'" "$R127_NODES" \
  && grep -Fq 'data/kangle/nodewww/dbadmin/runtime/' "$ROOT/.gitignore" \
  && ok "phpMyAdmin 安全补丁使用独立 runtime/ 目录并优先于内置 mysql/，不污染 git 工作区" \
  || bad "phpMyAdmin 运行目录隔离接线缺失"
grep -Fq 'SECURITY_PATCH_SYNC=1' "$R127_ENV" \
  && grep -Fq 'PHP_SECURITY_SYNC=1' "$R127_ENV" \
  && grep -Fq 'MYSQL_SECURITY_SYNC=1' "$R127_ENV" \
  && grep -Fq 'PHPMYADMIN_SECURITY_SYNC=1' "$R127_ENV" \
  && grep -Fq 'SECURITY_PATCH_SYNC_ON=1' "$R127_INST" \
  && grep -Fq 'tools/security-patch-sync.sh --install-schedule' "$R127_INST" \
  && grep -Fq 'tools/security-patch-sync.sh --install-schedule' "$R127_UPG" \
  && grep -Fq 'tools/security-patch-sync.sh" --install-schedule' "$R127_NP" \
  && grep -Fq 'tools/security-patch-sync.sh --remove-schedule' "$R127_UNI" \
  && ok "PHP/MySQL/phpMyAdmin 安全补丁自动同步默认开启并接入安装/升级/巡检/卸载" \
  || bad "默认开启或安装/升级/巡检/卸载接线缺失"
grep -Fq 'php tests/php/security_auto_patch_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP security_auto_patch_test: PASS=' "$ROOT/tests/php/security_auto_patch_test.php" \
  && grep -Fq 'tools/security-patch-sync.sh' "$ROOT/tests/security-test.sh" \
  && ok "本轮新增 security_auto_patch_test 与安全补丁同步夹具测试已接线" \
  || bad "本轮新增测试未注册"

# ── 第 128 轮：mTLS/代理凭据头预设加固、补丁归档校验与 PHP 可靠性 ──
R128_SEC="$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php"
R128_CDNP="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php"
R128_TPL="$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html"
R128_TOOL="$ROOT/tools/security-patch-sync.sh"
grep -Fq "=> 'Proxy-Authorization'" "$R128_SEC" \
  && grep -Fq "=> 'X-SSL-Client-Cert'" "$R128_SEC" \
  && grep -Fq "=> 'X-SSL-Client-Verify'" "$R128_SEC" \
  && grep -Fq "=> 'X-SSL-Client-DN'" "$R128_SEC" \
  && grep -Fq "=> 'X-Forwarded-Tls-Client-Cert'" "$R128_SEC" \
  && grep -Fq "=> 'X-Client-Cert'" "$R128_SEC" \
  && grep -Fq "=> 'SSL_CLIENT_CERT'" "$R128_SEC" \
  && grep -Fq "=> 'SSL_CLIENT_S_DN'" "$R128_SEC" \
  && grep -Fq "=> 'X-MS-CLIENT-PRINCIPAL-NAME'" "$R128_SEC" \
  && grep -Fq "=> 'X-Amzn-Oidc-Identity'" "$R128_SEC" \
  && grep -Fq "=> 'X-Goog-Authenticated-User-Id'" "$R128_SEC" \
  && grep -Fq "=> 'X-Auth-Request-Preferred-Username'" "$R128_SEC" \
  && grep -Fq "=> 'X-Remote-Groups'" "$R128_SEC" \
  && grep -Fq "=> 'X-Auth-Request-Roles'" "$R128_SEC" \
  && grep -Fq "'secpreset_cdn_poison_proxyauth_v1', 'Proxy-Authorization', 'xorig'" "$R128_CDNP" \
  && grep -Fq "'secpreset_cdn_poison_xsslclientcert_v1', 'X-SSL-Client-Cert', 'xorig'" "$R128_CDNP" \
  && grep -Fq "'secpreset_cdn_poison_xfwdtlsclientcert_v1', 'X-Forwarded-Tls-Client-Cert', 'xorig'" "$R128_CDNP" \
  && grep -Fq "'secpreset_cdn_poison_sslclientcert_v1', 'SSL_CLIENT_CERT', 'xorig'" "$R128_CDNP" \
  && grep -Fq 'Proxy-Authorization 代理凭据头拦截' "$R128_TPL" \
  && grep -Fq 'mTLS 客户端证书伪造头拦截' "$R128_TPL" \
  && ok "Web/CDN 预设新增 Proxy-Authorization 与 mTLS 客户端证书/云身份补充伪造头拦截" \
  || bad "安全预设缺少 mTLS/代理凭据补充伪造头或文案未同步"
grep -Fq "grep -qE '^[lhcbps]'" "$R128_TOOL" \
  && grep -Fq 'chmod -R a+rX,go-w,a-s "$stage"' "$R128_TOOL" \
  && grep -Fq -- '-L "$cfg_src"' "$R128_TOOL" \
  && grep -Fq 'if [[ -L "$PMA_BASE" ]]' "$R128_TOOL" \
  && grep -Fq 'grep -Fxq mysql8 <<< "$mysql_names"' "$R128_TOOL" \
  && ok "安全补丁脚本拒绝链接/特殊归档、剥离 suid/sgid 并修复 --check pipefail" \
  || bad "安全补丁脚本归档/符号链接/pipefail 加固缺失"
grep -Fq "!is_link(\$dir) && is_dir(\$dir) && file_exists(\$dir . '/fullchain.cer')" "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && grep -Fq "if (\$crt === false || \$key === false || \$crt === '' || \$key === '')" "$ROOT/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php" \
  && grep -Fq 'is_link($file)' "$ROOT/data/kangle/nodewww/webftp/framework/lib/phpini.lib.php" \
  && grep -Fq "fopen(\$tmp, 'xb')" "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && grep -Fq "\$c_off === \$c_len" "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && grep -Fq "\$content === false ? '' : \$content" "$ROOT/data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php" \
  && ok "ACME/php.ini/phpset/rewrites 可靠性守卫已接线" \
  || bad "第128轮 PHP 可靠性守卫缺失"
grep -Fq 'php tests/php/mtls_reliability_r128_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP mtls_reliability_r128_test: PASS=' "$ROOT/tests/php/mtls_reliability_r128_test.php" \
  && grep -Fq 'phpMyAdmin 归档包含链接或特殊文件' "$ROOT/tests/security-test.sh" \
  && ok "本轮新增 mtls_reliability_r128_test 与含链接归档拒绝夹具已接线" \
  || bad "本轮新增测试未注册"

# ── 第 129 轮：访问令牌/mTLS 补充头预设与临时缓存原子写可靠性 ──
R129_SEC="$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php"
R129_CDNP="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php"
R129_TPL="$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html"
grep -Fq "=> 'X-Auth-Request-Access-Token'" "$R129_SEC" \
  && grep -Fq "=> 'X-Auth-Request-Id-Token'" "$R129_SEC" \
  && grep -Fq "=> 'X-Forwarded-Access-Token'" "$R129_SEC" \
  && grep -Fq "=> 'X-Forwarded-Id-Token'" "$R129_SEC" \
  && grep -Fq "=> 'X-SSL-Client-Serial'" "$R129_SEC" \
  && grep -Fq "=> 'X-SSL-Client-I-DN'" "$R129_SEC" \
  && grep -Fq "=> 'X-Forwarded-Client-Cert-Chain'" "$R129_SEC" \
  && grep -Fq "=> 'X-Original-Email'" "$R129_SEC" \
  && grep -Fq "=> 'X-Remote-Email'" "$R129_SEC" \
  && grep -Fq "'secpreset_cdn_poison_xauthreqtoken_v1', 'X-Auth-Request-Access-Token', 'xorig'" "$R129_CDNP" \
  && grep -Fq "'secpreset_cdn_poison_xfwdtoken_v1', 'X-Forwarded-Access-Token', 'xorig'" "$R129_CDNP" \
  && grep -Fq "'secpreset_cdn_poison_xfwdcertchain_v1', 'X-Forwarded-Client-Cert-Chain', 'xorig'" "$R129_CDNP" \
  && grep -Fq '访问令牌伪造头拦截' "$R129_TPL" \
  && grep -Fq 'X-Original-Email/X-Remote-Email 邮箱身份伪造头拦截' "$R129_TPL" \
  && ok "Web/CDN 预设新增访问令牌/mTLS 补充/邮箱身份伪造头拦截并同步文案" \
  || bad "安全预设缺少访问令牌/mTLS 补充/邮箱身份伪造头或文案未同步"
grep -Fq "function_exists('random_int') ? random_int(1000, 999999)" "$ROOT/data/kangle/nodewww/webftp/framework/lib/assetver.php" \
  && grep -Fq "fopen(\$tmp, 'xb')" "$ROOT/data/kangle/nodewww/webftp/framework/lib/assetver.php" \
  && grep -Fq '$written !== $len' "$ROOT/data/kangle/nodewww/webftp/framework/lib/assetver.php" \
  && grep -Fq "@chmod(\$tmp, 0600)" "$ROOT/data/kangle/nodewww/webftp/framework/lib/assetver.php" \
  && grep -Fq "getmypid().'.'.(function_exists('random_int') ? random_int(1000, 999999) : mt_rand(1000, 9999))" "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && grep -Fq "if(\$ini_ok && @rename(\$tmp, \$ini_file)) \$tmp = '';" "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && ok "资源缓存与站点 php.ini 临时写入随机化并补全失败清理" \
  || bad "资源缓存/站点 php.ini 临时写入仍可并发覆盖或残留"
grep -Fq "\$cache_mtime = \$cache_file !== '' ? @filemtime(\$cache_file) : false;" "$ROOT/data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php" \
  && grep -Fq "\$cache_mtime = \$cache_file !== '' ? @filemtime(\$cache_file) : false;" "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && grep -Fq "fopen(\$tmp, 'xb')" "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && grep -Fq '$poff !== strlen($payload)' "$ROOT/data/kangle/nodewww/webftp/modules/php/php.php" \
  && grep -Fq 'if (is_link($crt_tmp) || is_link($key_tmp))' "$ROOT/data/kangle/nodewww/webftp/framework/lib/certpair.php" \
  && ok "PHP 版本/扩展缓存 mtime 竞态守卫、LOCK_EX 与证书临时路径软链拒绝已接线" \
  || bad "第129轮 PHP 缓存/证书临时路径守卫缺失"
grep -Fq 'php tests/php/round129_temp_cache_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP round129_temp_cache_test: PASS=' "$ROOT/tests/php/round129_temp_cache_test.php" \
  && ok "本轮新增 round129_temp_cache_test 已注册到 Makefile" \
  || bad "本轮新增测试未注册到 Makefile"

# ── 第 130 轮：phpMyAdmin 运行目录损坏自愈与响应调试头剥离扩展 ──
R130_TOOL="$ROOT/tools/security-patch-sync.sh"
R130_IDX="$ROOT/data/kangle/nodewww/dbadmin/index.php"
R130_NODES="$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php"
R130_RT="$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"
R130_SEC="$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php"
R130_CDNP="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php"
R130_TPL="$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html"
grep -Fq "is_file(__DIR__ . '/runtime/libraries/classes/Version.php')" "$R130_IDX" \
  && grep -Fq "is_file(\$phpmyadmin_base . '/runtime/libraries/classes/Version.php')" "$R130_NODES" \
  && grep -Fq "Version.php');" "$R130_RT" \
  && grep -Fq "runtime/libraries/classes/Version.php" "$ROOT/lib/panel.sh" \
  && ok "phpMyAdmin 入口/配置/可用性/自愈检查均要求 runtime 版本文件完整，损坏自动回退 mysql" \
  || bad "phpMyAdmin 运行目录损坏检查接线缺失"
grep -Fq 'runtime_broken=1' "$R130_TOOL" \
  && grep -Fq 'if [[ -z "$installed" && -f "$PMA_BASE/mysql/index.php" ]]; then' "$R130_TOOL" \
  && grep -Fq 'local cfg_src="$runtime/config.inc.php"' "$R130_TOOL" \
  && grep -Fq 'phpMyAdmin 运行目录已重建修复' "$R130_TOOL" \
  && ok "安全补丁脚本可识别损坏 runtime、回退内置版本并重建修复" \
  || bad "安全补丁脚本缺少 phpMyAdmin 运行目录损坏自愈逻辑"
grep -Fq "'X-Debug-Exception'" "$R130_SEC" \
  && grep -Fq "'X-Exception-Class'" "$R130_SEC" \
  && grep -Fq "'X-Error-Message'" "$R130_SEC" \
  && grep -Fq "'X-Php-Ob-Level'" "$R130_SEC" \
  && grep -Fq "'X-Debug-Exception'" "$R130_CDNP" \
  && grep -Fq "'X-Php-Ob-Level'" "$R130_CDNP" \
  && grep -Fq 'X-Debug-Exception/X-Exception-Class/X-Error-Message/X-Php-Ob-Level' "$R130_TPL" \
  && ok "Web/CDN 响应加固新增异常类/错误消息/PHP 输出层级调试头剥离并同步文案" \
  || bad "响应加固缺少新增调试信息头剥离或文案未同步"
grep -Fq "function_exists('random_int') ? random_int(1000, 999999)" "$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php" \
  && grep -Fq 'php tests/php/round130_pma_selfheal_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP round130_pma_selfheal_test: PASS=' "$ROOT/tests/php/round130_pma_selfheal_test.php" \
  && ok "writeConfig 临时名随机化与第130轮新增测试已注册" \
  || bad "writeConfig 随机临时名或第130轮测试注册缺失"

# ── 第 131 轮：PEAR 命令敏感路径拦截与开关失败回滚可靠性 ──
grep -Fq 'eval-stdin[.]php|pearcmd[.]php' "$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php" \
  && grep -Fq 'eval-stdin[.]php|pearcmd[.]php' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php" \
  && grep -Fq 'pearcmd.php' "$ROOT/tests/php/security_preset_test.php" \
  && grep -Fq 'pearcmd.php' "$ROOT/tests/php/security_preset_ext_test.php" \
  && ok "Web/CDN 敏感路径规则新增 pearcmd.php LFI-to-RCE 目标拦截并纳入测试" \
  || bad "pearcmd.php 敏感路径拦截或测试缺失"
grep -Fq 'old_master="$(dotenv_get SECURITY_PATCH_SYNC' "$ROOT/tools/security-patch-sync.sh" \
  && grep -Fq '定时任务安装失败，已回滚开启操作' "$ROOT/tools/security-patch-sync.sh" \
  && grep -Fq '定时任务移除失败，已回滚关闭操作' "$ROOT/tools/security-patch-sync.sh" \
  && ok "安全补丁开关在调度安装/移除失败时回滚 .env 与状态缓存" \
  || bad "安全补丁开关失败回滚逻辑缺失"
grep -Fq '@file_put_contents($kangle_cache_file, $kpayload, LOCK_EX);' "$ROOT/data/kangle/nodewww/webftp/admin/control/index.ctl.php" \
  && grep -Fq 'php tests/php/round131_rollback_pearcmd_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP round131_rollback_pearcmd_test: PASS=' "$ROOT/tests/php/round131_rollback_pearcmd_test.php" \
  && grep -Fq '调度安装失败时 --set-enabled 1 返回非零' "$ROOT/tests/security-test.sh" \
  && ok "首页缓存兜底加锁、开关回滚夹具与第131轮测试已接线" \
  || bad "首页缓存锁或第131轮测试/夹具缺失"

# ── 第 132 轮：PEAR/PECL 命令路径拦截与 BIND/phpMyAdmin 配置临时文件加固 ──
grep -Fq 'pearcmd[.]php|peclcmd[.]php' "$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php" \
  && grep -Fq 'pearcmd[.]php|peclcmd[.]php' "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php" \
  && grep -Fq 'peclcmd.php' "$ROOT/tests/php/security_preset_test.php" \
  && grep -Fq 'peclcmd.php' "$ROOT/tests/php/security_preset_ext_test.php" \
  && ok "Web/CDN 敏感路径新增 peclcmd.php 拦截并纳入测试" \
  || bad "peclcmd.php 敏感路径拦截或测试缺失"
grep -Fq "is_link(\$phpmyadmin_tmp)" "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && grep -Fq "random_int(1000, 999999) : mt_rand(1000, 9999)" "$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php" \
  && grep -Fq "is_link(\$view_tmp_file)" "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && grep -Fq "is_link(\$tmp_file)" "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && grep -Fq "is_link(\$tmp)" "$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php" \
  && grep -Fq "is_link(\$ip_tmp_file)" "$ROOT/data/kangle/nodewww/webftp/api/control/dns.ctl.php" \
  && ok "phpMyAdmin/BIND/DNS 配置临时文件随机后缀并拒绝符号链接预置" \
  || bad "配置临时文件随机名或符号链接拒绝缺失"
grep -Fq 'php tests/php/round132_bind_temp_guard_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP round132_bind_temp_guard_test: PASS=' "$ROOT/tests/php/round132_bind_temp_guard_test.php" \
  && ok "本轮新增 round132_bind_temp_guard_test 已注册到 Makefile" \
  || bad "本轮新增测试未注册"

# ── 第 133 轮：补丁归档 pipefail 误判修复、开关原子写入与 mTLS 指纹/调试头防护 ──
R133_TOOL="$ROOT/tools/security-patch-sync.sh"
R133_TPL="$ROOT/data/kangle/nodewww/webftp/framework/tpl.php"
R133_PHP="$ROOT/data/kangle/nodewww/webftp/modules/php/php.php"
R133_GUARD="$ROOT/data/kangle/nodewww/webftp/framework/login_guard.php"
R133_WEBAPP="$ROOT/data/kangle/nodewww/webftp/framework/safe_webapp.php"
R133_SEC="$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php"
R133_CDNP="$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php"
R133_ADDH="$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html"
grep -Fq 'entries.verbose.txt' "$R133_TOOL" \
  && grep -Fq 'tar -tvzf "$archive" >"$verbose_file"' "$R133_TOOL" \
  && grep -Fq "grep -qE '^[lhcbps]' \"\$verbose_file\"" "$R133_TOOL" \
  && ! grep -Fq 'tar -tvzf "$archive" 2>/dev/null | grep -qE' "$R133_TOOL" \
  && grep -Fq 'if [[ "$out" == *EOL* ]]' "$R133_TOOL" \
  && ok "安全补丁归档清单先落盘再匹配、PHP EOL 判定不用管道，消除 pipefail SIGPIPE 误判" \
  || bad "安全补丁脚本仍存在 pipefail 下 grep -q 提前退出漏判风险"
grep -Fq 'write_env_switches() {' "$R133_TOOL" \
  && grep -Fq 'if ! write_env_switches "$val" "$val" "$val" "$val" "$ENV_FILE"; then' "$R133_TOOL" \
  && grep -Fq 'write_env_switches "${old_master:-1}"' "$R133_TOOL" \
  && grep -Fq 'security-patch-config.lock' "$R133_TOOL" \
  && grep -Fq 'flock -w 15 8' "$R133_TOOL" \
  && ok "安全补丁一键开关四键原子写入/整体回滚并串行化并发操作" \
  || bad "安全补丁开关原子写入或并发串行锁缺失"
grep -Fq '$asset_cache_perms = @fileperms($asset_cache_dir);' "$R133_TPL" \
  && grep -Fq '$cache_dir_perms = @fileperms($cache_dir);' "$R133_PHP" \
  && grep -Fq '$base_perms = @fileperms($base);' "$R133_GUARD" \
  && grep -Fq '$dir_perms = @fileperms($dir);' "$R133_GUARD" \
  && grep -Fq 'if (($mode & 07777) !== 0700) {' "$R133_WEBAPP" \
  && ok "资源/PHP 缓存/登录节流/webapp 目录权限命中后不再每请求 chmod（低负载）" \
  || bad "高频 chmod 权限预检缺失"
grep -Fq "CHAIN_POISON_XSSLCLIENTFPR => 'X-SSL-Client-Fingerprint'" "$R133_SEC" \
  && grep -Fq "CHAIN_POISON_XCLIENTCERTDN => 'X-Client-Cert-DN'" "$R133_SEC" \
  && grep -Fq "'secpreset_cdn_poison_xsslclientfpr_v1', 'X-SSL-Client-Fingerprint', 'xorig'" "$R133_CDNP" \
  && grep -Fq "'secpreset_cdn_poison_xclientcertdn_v1', 'X-Client-Cert-DN', 'xorig'" "$R133_CDNP" \
  && grep -Fq "'X-Debug-Trace'" "$R133_SEC" \
  && grep -Fq "'X-Php-Error-Line'" "$R133_CDNP" \
  && grep -Fq 'X-SSL-Client-Fingerprint' "$R133_ADDH" \
  && grep -Fq 'X-Php-Error-Line' "$R133_ADDH" \
  && ok "Web/CDN 预设新增 mTLS 指纹/SAN/DN 伪造头拦截与调试堆栈/PHP 错误头剥离并同步文案" \
  || bad "mTLS 指纹头或调试响应头防护缺失"
grep -Fq 'php tests/php/round133_patch_stability_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP round133_patch_stability_test: PASS=' "$ROOT/tests/php/round133_patch_stability_test.php" \
  && grep -Fq '大归档/首条符号链接' "$ROOT/tests/security-test.sh" \
  && ok "第 133 轮新增 round133_patch_stability_test 与大归档链接拒绝夹具已接线" \
  || bad "第 133 轮测试未注册或大归档夹具缺失"

# ── 第 134 轮：模板 Host/角色 XSS 收口、运行时低负载缓存、并发会话锁与 HSTS 回滚 ──
R134_WEB="$ROOT/data/kangle/nodewww/webftp"
R134_RT="$R134_WEB/framework/runtime.php"
grep -Fq 'function ep_server_ip_for_display()' "$R134_RT" \
  && grep -Fq "assign('server_ip', ep_server_ip_for_display())" "$R134_WEB/admin/control/index.ctl.php" \
  && grep -Fq "assign('server_ip', ep_server_ip_for_display())" "$R134_WEB/admin/control/vhost.ctl.php" \
  && grep -Fq "assign('server_ip', ep_server_ip_for_display())" "$R134_WEB/vhost/control/index.ctl.php" \
  && grep -Fq '{{$server_ip|escape}}' "$R134_WEB/admin/view/default/main.html" \
  && grep -Fq '{{$server_ip|escape}}' "$R134_WEB/admin/view/default/vhostproduct/showVhost.html" \
  && grep -Fq '{{$server_ip|escape}}' "$R134_WEB/vhost/view/default/ftp.html" \
  && ! grep -rq 'gethostbyname($smarty.server.SERVER_NAME)' "$R134_WEB/admin/view" "$R134_WEB/vhost/view" \
  && grep -Fq '{{$role.admin|escape}}' "$R134_WEB/admin/view/default/main.html" \
  && ok "服务器 IP 由过滤后的 Host 推导并经模板 escape，管理员名输出同步转义（低风险 XSS 收口）" \
  || bad "模板 Host/角色输出仍存在未转义路径"
R134_BK="$R134_WEB/admin/control/backup.ctl.php"
R134_RESTORE="$R134_WEB/admin/view/default/backup/restore.html"
! grep -Fq "ep-text-danger\">由于恢复数据" "$R134_BK" \
  && ! grep -Fq "\$cmd .= '</font>';" "$R134_BK" \
  && grep -Fq 'escapeshellarg($dir)' "$R134_BK" \
  && grep -Fq '{{$cmd|escape}}' "$R134_RESTORE" \
  && ! grep -Fq '{{$cmd}}' "$R134_RESTORE" \
  && grep -Fq 'data-ep-call="show_vhost"' "$R134_RESTORE" \
  && ok "恢复页命令不再由控制器拼标签，模板按纯文本转义输出并闭合提示结构" \
  || bad "恢复页命令仍拼接 HTML 或未转义"
grep -Fq "static \$base_cache = array();" "$R134_RT" \
  && grep -Fq "\$key = \$current . '|' . \$raw_uri;" "$R134_RT" \
  && grep -Fq 'function epA11yLabel' "$R134_WEB/style/public.js" \
  && grep -Fq "\$log_perms = @fileperms(\$file);" "$R134_RT" \
  && grep -Fq "\$ua_lower = strtolower(\$ua);" "$R134_RT" \
  && ok "语言链接/移动端判定/错误日志权限低负载缓存补齐" \
  || bad "低负载缓存优化缺失"
grep -Fq "isset(\$_SERVER['REMOTE_ADDR']) && is_scalar(\$_SERVER['REMOTE_ADDR'])" "$R134_RT" \
  && grep -Fq "\$host = csrf_origin_host((is_https() ? 'https' : 'http') . '://' . \$host_raw);" "$R134_RT" \
  && ok "角色 IP 写入守卫与 CSRF 同源默认端口归一化完成" \
  || bad "CSRF 同源端口归一化或 REMOTE_ADDR 守卫缺失"
R134_WEBAPP="$R134_WEB/vhost/control/webapp.ctl.php"
grep -Fq "ep_session_release_lock();" "$R134_WEBAPP" \
  && grep -Fq "if (function_exists('ep_session_start') && ep_session_start()) {" "$R134_WEBAPP" \
  && ok "应用下载状态轮询远程查询前释放会话锁，避免长轮询阻塞同浏览器其他请求" \
  || bad "下载轮询仍长时间持有会话锁"
R134_HSTS="$R134_WEB/framework/api/hsts.api.php"
grep -Fq "\$old_nodes = \$this->chainNodes(\$found_raw);" "$R134_HSTS" \
  && grep -Fq "已回滚原 HSTS 配置" "$R134_HSTS" \
  && ok "HSTS 修改失败按原值回滚，避免已有策略被静默删除" \
  || bad "HSTS 修改失败缺少回滚"
grep -Fq 'data-a11y-skip="{{$lang.a11y_skip|' "$R134_WEB/admin/view/default/common/head.html" \
  && grep -Fq 'data-a11y-backtop="{{$lang.a11y_backtop|' "$R134_WEB/vhost/view/default/common/head.html" \
  && grep -Fq "epA11yLabel('data-a11y-skip'" "$R134_WEB/style/public.js" \
  && ok "无障碍跳转/宽表/返回顶部文案改为按页面语言注入，支持 10 语种" \
  || bad "无障碍文案本地化缺失"
grep -Fq 'php tests/php/round134_ui_security_runtime_test.php' "$ROOT/Makefile" \
  && grep -Fq 'PHP round134_ui_security_runtime_test: PASS=' "$ROOT/tests/php/round134_ui_security_runtime_test.php" \
  && ok "第 134 轮新增 round134_ui_security_runtime_test 已注册到 Makefile" \
  || bad "第 134 轮测试未注册"

# ── 第 135 轮：SSRF 特殊用途网段、Host/商店主机校验、webapp 安装会话锁与 UI 主题容错 ──
R135_URL="$R134_WEB/framework/lib/urlguard.php"
R135_RT="$R134_WEB/framework/runtime.php"
grep -Fq 'array(0xFFFE0000, 0xC6120000)' "$R135_URL" \
  && grep -Fq 'array(0xF0000000, 0xE0000000)' "$R135_URL" \
  && grep -Fq 'substr($bin, 0, 4) === "\x20\x01\x0d\xb8"' "$R135_URL" \
  && php -r 'require "'"$R135_URL"'"; exit((!ep_ip_is_public("224.0.0.1") && !ep_ip_is_public("198.18.0.1") && !ep_ip_is_public("2001:db8::1") && ep_ip_is_public("8.8.8.8")) ? 0 : 1);' \
  && ok "SSRF 校验拒绝组播/基准测试/文档等 IETF 特殊用途 IPv4/IPv6 地址" \
  || bad "SSRF 特殊用途地址判定不完整"
grep -Fq "preg_match('~[/\\\\\\\\?#@\\s]~', \$host)" "$R135_URL" \
  && grep -Fq 'intval($m[2]) > 65535' "$R135_URL" \
  && grep -Fq "strpos(\$name, '..') !== false" "$R135_URL" \
  && ok "商店主机校验修复正则定界符并拒绝越界端口/非法标签" \
  || bad "商店主机校验仍存在告警或弱校验"
grep -Fq 'if ($port < 1 || $port > 65535) {' "$R135_RT" \
  && grep -Fq '!filter_var(substr($host, 1, $end - 1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)' "$R135_RT" \
  && ok "ep_request_host 拒绝越界端口与非法 IPv6 字面量" \
  || bad "ep_request_host 未校验端口/IPv6 字面量"
grep -Fq 'ep_session_release_lock();' "$R134_WEBAPP" \
  && grep -Fq "下载已启动，但保存下载状态失败" "$R134_WEBAPP" \
  && ok "webapp::install step>=1 远程调用前释放会话锁，写入下载标记前重开并写后关闭" \
  || bad "webapp::install 仍长时间持有会话锁"
grep -Fq 'function epThemeGet(){' "$R134_WEB/admin/view/default/common/head.html" \
  && grep -Fq 'function epThemeSet(theme){' "$R134_WEB/vhost/view/default/common/head.html" \
  && grep -Fq "btn.setAttribute('aria-label', btnLabel);" "$R134_WEB/admin/view/default/common/head.html" \
  && ok "管理端/用户端主题脚本对 localStorage 异常兜底并同步 aria-label" \
  || bad "主题脚本仍可能被受限浏览器存储异常中断"
R135_POISON_BAD=0
for h in X-ARR-ClientCert Cf-Access-Jwt-Assertion X-Appengine-Cron X-Azure-ClientIP; do
  grep -Fq "'$h'" "$R134_WEB/framework/api/secpreset.api.php" \
    || { bad "安全预设缺少新污染头: $h"; R135_POISON_BAD=1; }
  grep -Fq "'$h'" "$R134_WEB/framework/api/cdnpreset.api.php" \
    || { bad "CDN 预设缺少新污染头: $h"; R135_POISON_BAD=1; }
done
if [ "$R135_POISON_BAD" -eq 0 ]; then
  ok "Web/CDN 预设已加入 IIS ARR/Cloudflare Access/GAE 身份头拦截与 X-Azure-ClientIP 校验"
fi
grep -Fq 'php tests/php/round135_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 135 轮测试已注册到 Makefile" \
  || bad "第 135 轮测试未注册"

# ── 第 136 轮：HTTP 认证文件原子写入、Permissions-Policy、预设新头与密码框 autocomplete ──
R136_HTTPAUTH="$R134_WEB/framework/api/httpauth.api.php"
grep -Fq "bin2hex(random_bytes(8))" "$R136_HTTPAUTH" \
  && grep -Fq "\$old_umask = umask(0077);" "$R136_HTTPAUTH" \
  && grep -Fq "@fopen(\$tmp, 'xb')" "$R136_HTTPAUTH" \
  && grep -Fq 'if (is_link($tmp)) {' "$R136_HTTPAUTH" \
  && grep -Fq 'while ($written < $len) {' "$R136_HTTPAUTH" \
  && ! grep -Fq "\$tmp = \$filename . '.tmp.' . getmypid();" "$R136_HTTPAUTH" \
  && ok "httpauth sync 临时文件随机后缀独占创建、写入窗口 0600、拒绝软链并校验完整写入" \
  || bad "httpauth sync 仍使用可预测临时文件或缺少完整写入校验"
grep -Fq 'private-state-token-issuance=()' "$R135_RT" \
  && grep -Fq 'private-state-token-redemption=()' "$R135_RT" \
  && ok "面板 Permissions-Policy 补齐 private-state-token 指令" \
  || bad "面板 Permissions-Policy 未补齐 private-state-token 指令"
R136_PRESET_BAD=0
for h in X-MS-CLIENT-PRINCIPAL-IDP X-MS-CLIENT-PRINCIPAL-AUTH-TYP X-MS-CLIENT-PRINCIPAL-AUTH-CLASS X-MS-CLIENT-PRINCIPAL-CLAIMS X-Envoy-External-Address CF-Connecting-IPv6; do
  grep -Fq "'$h'" "$R134_WEB/framework/api/secpreset.api.php" || { bad "安全预设缺少新头: $h"; R136_PRESET_BAD=1; }
  grep -Fq "'$h'" "$R134_WEB/framework/api/cdnpreset.api.php" || { bad "CDN 预设缺少新头: $h"; R136_PRESET_BAD=1; }
done
[ "$R136_PRESET_BAD" -eq 0 ] \
  && ok "Web/CDN 预设镜像新增 Azure EasyAuth 身份头与 Envoy/Cloudflare IPv6 来源头校验" \
  || true
grep -Fq 'autocomplete="new-password"' "$R134_WEB/admin/view/default/backup/index.html" \
  && grep -Fq 'autocomplete="new-password"' "$R134_WEB/admin/view/default/host/index.html" \
  && grep -Fq 'autocomplete="off"' "$R134_WEB/vhost/view/default/shell/index.html" \
  && ok "备份/主机/数据库页密码输入框补充 autocomplete 声明" \
  || bad "密码输入框仍缺少 autocomplete 声明"
grep -Fq 'php tests/php/round136_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 136 轮测试已注册到 Makefile" \
  || bad "第 136 轮测试未注册"

# ── 第 137 轮：登录节流/验证码失败计数、配置文件原子写入、SSO 片段保留、Kong 身份头与模板转义 ──
R137_RT="$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"
R137_UTILS="$ROOT/data/kangle/nodewww/webftp/framework/api/utils.api.php"
R137_DOMAIN="$ROOT/data/kangle/nodewww/webftp/admin/control/domain.ctl.php"
R137_GUARD="$ROOT/data/kangle/nodewww/webftp/framework/login_guard.php"
grep -Fq "\$old_umask = umask(0077);" "$R137_RT" \
  && grep -Fq "\$fp = @fopen(\$tmp, 'xb');" "$R137_RT" \
  && grep -Fq 'if (@is_link($tmp)) {' "$R137_RT" \
  && grep -Fq 'umask($old_umask);' "$R137_RT" \
  && ok "ep_write_file_atomic 拒绝软链并在创建窗口以 umask(0077) 收紧临时文件" \
  || bad "ep_write_file_atomic 仍存在临时文件权限暴露窗口"
grep -Fq "\$fp = @fopen(\$tmp, 'xb');" "$R137_UTILS" \
  && grep -Fq '$old_umask = umask(0077);' "$R137_UTILS" \
  && grep -Fq 'if (@is_link($tmp)) {' "$R137_UTILS" \
  && ok "writeConfig 临时文件随机名独占创建、umask 收紧并拒绝预置软链" \
  || bad "writeConfig 仍可能跟随软链或以宽权限落盘"
grep -Fq "fopen(\$tmp, 'xb')" "$R137_DOMAIN" \
  && grep -Fq 'random_int(1000, 999999)' "$R137_DOMAIN" \
  && ok "保留域名配置随机临时名独占创建" \
  || bad "保留域名配置临时文件仍可预测或被并发覆盖"
grep -Fq "ep_login_guard_fail('admin');" "$ROOT/data/kangle/nodewww/webftp/admin/control/session.ctl.php" \
  && grep -Fq "ep_login_guard_fail('vhost');" "$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php" \
  && grep -Fq 'session_write_close();' "$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php" \
  && ok "管理端/站点端验证码错误计入登录节流，站点登录成功后落盘释放会话锁并结束请求" \
  || bad "验证码错误仍未计入节流或登录响应未及时释放会话锁"
grep -Fq "\$hash = strpos(\$safe, '#');" "$ROOT/data/kangle/nodewww/webftp/admin/control/sso.ctl.php" \
  && grep -Fq "\$hash = strpos(\$safe, '#');" "$ROOT/data/kangle/nodewww/webftp/vhost/control/sso.ctl.php" \
  && grep -Fq "\$hash = strpos(\$url, '#');" "$ROOT/data/kangle/nodewww/webftp/vhost/control/session.ctl.php" \
  && grep -Fq "Referrer-Policy: no-referrer" "$ROOT/data/kangle/nodewww/webftp/admin/control/sso.ctl.php" \
  && ok "SSO 交接参数插在 #fragment 之前并禁止 Referer 泄露一次性密钥" \
  || bad "SSO 带片段跳转仍会丢失交接参数或泄露密钥"
grep -Fq "\$fp = @fopen(\$file, 'c+');" "$R137_GUARD" \
  && grep -Fq 'if (@is_link($file)) {' "$R137_GUARD" \
  && grep -Fq 'while ($written < $plen) {' "$R137_GUARD" \
  && ok "登录节流计数文件拒绝软链、umask 收紧并分块写入" \
  || bad "登录节流计数文件仍可能被软链利用或短写"
R137_PRESET_BAD=0
for h in X-Consumer-Username X-Consumer-ID X-Consumer-Custom-ID X-Credential-Username X-Credential-Identifier X-Anonymous-Consumer; do
  grep -Fq "'$h'" "$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php" || { bad "安全预设缺少 Kong 头: $h"; R137_PRESET_BAD=1; }
  grep -Fq "'$h'" "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php" || { bad "CDN 预设缺少 Kong 头: $h"; R137_PRESET_BAD=1; }
done
[ "$R137_PRESET_BAD" -eq 0 ] \
  && ok "Web/CDN 预设镜像新增 Kong 网关消费者身份头拦截" \
  || true
grep -Fq '{{$order|escape}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/record/pagelist.html" \
  && grep -Fq '{{$status|escape}}' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/certdeploy/list.html" \
  && grep -Fq '{{$subtemplete|escape}}' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/kfinfo.html" \
  && grep -Fq 'X-Consumer-Username/X-Consumer-ID/X-Consumer-Custom-ID' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html" \
  && ok "模板分页排序/状态/版本输出补齐 escape，安全页文案同步 Kong 身份头" \
  || bad "模板仍存在未转义输出或安全页文案未同步"
grep -Fq 'php tests/php/round137_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 137 轮测试已注册到 Makefile" \
  || bad "第 137 轮测试未注册"

# ── 第 138 轮：CSRF 令牌轮换、php.ini/DNS 密钥写入加固、Azure/Vouch 身份头与主题/弹层渲染优化 ──
R138_RT="$ROOT/data/kangle/nodewww/webftp/framework/runtime.php"
R138_INI="$ROOT/data/kangle/nodewww/webftp/framework/lib/phpini.lib.php"
R138_DNS="$ROOT/data/kangle/nodewww/webftp/framework/api/dnsapi.api.php"
grep -Fq "unset(\$_SESSION[CSRF_SESSION_KEY]);" "$R138_RT" \
  && grep -Fq "csrf_token();" "$R138_RT" \
  && grep -Fq 'static $bin = null;' "$R138_RT" \
  && grep -Fq 'static $ini = null;' "$R138_RT" \
  && ok "registerRole 权限提升轮换 CSRF 令牌，PHP CLI 路径按请求缓存" \
  || bad "registerRole 未轮换 CSRF token 或 PHP CLI 路径未缓存"
grep -Fq "\$fp = @fopen(\$tmp, 'xb');" "$R138_INI" \
  && grep -Fq 'while ($written < $len) {' "$R138_INI" \
  && grep -Fq 'if (@is_link($tmp)) {' "$R138_INI" \
  && ok "np_ini_write 临时文件拒绝软链、umask 收紧并分块校验写入" \
  || bad "np_ini_write 仍存在软链/短写风险"
grep -Fq 'if (@is_link($f)) {' "$R138_DNS" \
  && grep -Fq 'while ($written < $slen) {' "$R138_DNS" \
  && grep -Fq 'old_umask = @umask(0177)' "$R138_DNS" \
  && ok "DNS 凭据主密钥拒绝软链并分块校验写入，保持独占创建与 umask 隔离" \
  || bad "DNS 凭据主密钥仍可能跟随软链或短写"
R138_PRESET_BAD=0
for h in X-MS-TOKEN-AAD-ACCESS-TOKEN X-MS-TOKEN-AAD-ID-TOKEN X-MS-TOKEN-AAD-REFRESH-TOKEN X-MS-TOKEN-AAD-EXPIRES-ON X-Vouch-User X-Vouch-IdP-Email X-Vouch-IdP-Groups X-Vouch-IdP-AccessToken X-Vouch-IdP-IdToken; do
  grep -Fq "'$h'" "$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php" || { bad "安全预设缺少新头: $h"; R138_PRESET_BAD=1; }
  grep -Fq "'$h'" "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php" || { bad "CDN 预设缺少新头: $h"; R138_PRESET_BAD=1; }
done
[ "$R138_PRESET_BAD" -eq 0 ] \
  && ok "Web/CDN 预设镜像新增 Azure EasyAuth 令牌存储头与 Vouch Proxy 身份头拦截" \
  || true
grep -Fq 'X-MS-TOKEN-AAD-ACCESS-TOKEN/X-MS-TOKEN-AAD-ID-TOKEN' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html" \
  && grep -Fq 'X-Vouch-IdP-AccessToken/X-Vouch-IdP-IdToken' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html" \
  && ok "安全页文案同步 Azure 令牌存储头与 Vouch Proxy 身份头" \
  || bad "安全页文案缺少 Azure 令牌/Vouch 身份头说明"
grep -Fq 'lucide.createIcons(btn ? { root: btn } : undefined);' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/common/head.html" \
  && grep -Fq 'lucide.createIcons(btn ? { root: btn } : undefined);' "$ROOT/data/kangle/nodewww/webftp/vhost/view/default/common/head.html" \
  && grep -Fq 'this._returnFocus = opener;' "$ROOT/data/kangle/nodewww/webftp/style/dialog.js" \
  && grep -Fq 'returnFocus.focus({ preventScroll: true });' "$ROOT/data/kangle/nodewww/webftp/style/dialog.js" \
  && ok "主题切换仅重绘按钮图标（低负载渲染），弹层关闭归还打开前焦点" \
  || bad "主题渲染优化或弹层焦点归还未接线"
grep -Fq 'php tests/php/round138_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 138 轮测试已注册到 Makefile" \
  || bad "第 138 轮测试未注册"

# ── 第 139 轮：健康探测锁目录校验、证书/phpMyAdmin/BIND/伪静态独占写入与 Azure/authentik/Pomerium 身份头、弹层无障碍 ──
R139_HP="$ROOT/data/kangle/nodewww/webftp/framework/api/healthprobe.api.php"
R139_CP="$ROOT/data/kangle/nodewww/webftp/framework/lib/certpair.php"
R139_SEC="$ROOT/data/kangle/nodewww/webftp/admin/control/security.ctl.php"
R139_NODES="$ROOT/data/kangle/nodewww/webftp/admin/control/nodes.ctl.php"
R139_BIND="$ROOT/data/kangle/nodewww/webftp/framework/api/bind.api.php"
R139_REW="$ROOT/data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php"
R139_DLG="$ROOT/data/kangle/nodewww/webftp/style/dialog.js"
R139_CSS="$ROOT/data/kangle/nodewww/webftp/style/ep-theme.css"
grep -Fq 'if (!is_array($dst) || @is_link($dir))' "$R139_HP" \
  && grep -Fq "(\$dst['mode'] & 0002) !== 0" "$R139_HP" \
  && grep -Fq 'posix_geteuid()' "$R139_HP" \
  && grep -Fq 'if (@is_link(self::LOCK_FILE))' "$R139_HP" \
  && grep -Fq "fst['nlink']) !== 1" "$R139_HP" \
  && ok "健康探测锁目录校验软链/世界可写/属主，锁文件拒绝软链与硬链接" \
  || bad "健康探测锁目录属性校验缺失，锁文件仍可被软链或硬链接劫持"
grep -Fq "\$fp = @fopen(\$tmp, 'xb');" "$R139_HP" \
  && grep -Fq 'while ($written < $len)' "$R139_HP" \
  && grep -Fq '!== strlen($msg)' "$R139_HP" \
  && ok "健康探测 cron 临时文件独占创建并分块写满校验后发布" \
  || bad "健康探测 cron 仍可被预置软链或短写截断"
grep -Fq "\$fp = @fopen(\$crt_tmp, 'xb');" "$R139_CP" \
  && grep -Fq "\$fp = @fopen(\$key_tmp, 'xb');" "$R139_CP" \
  && grep -Fq "\$crt_fp = @fopen(\$crt_tmp, 'xb');" "$R139_SEC" \
  && grep -Fq "\$key_fp = @fopen(\$key_tmp, 'xb');" "$R139_SEC" \
  && grep -Fq '$old_umask = umask(0077);' "$R139_SEC" \
  && ok "证书/私钥临时文件独占创建并分块校验，保留私钥 umask 与 chmod 门禁" \
  || bad "证书/私钥临时文件仍存在软链替换窗口或短写风险"
grep -Fq "\$fp = @fopen(\$phpmyadmin_tmp, 'xb');" "$R139_NODES" \
  && grep -Fq '$old_umask = @umask(0077);' "$R139_NODES" \
  && grep -Fq "\$fp = @fopen(\$view_tmp_file, 'xb');" "$R139_BIND" \
  && grep -Fq "\$fp = @fopen(\$tmp_file, 'xb');" "$R139_BIND" \
  && grep -Fq "\$fp = @fopen(\$tmp, 'xb');" "$R139_BIND" \
  && ok "phpMyAdmin 配置与 BIND zone/record/rndc 配置创建即收紧权限并独占分块写入" \
  || bad "phpMyAdmin/BIND 配置仍存在权限窗口、软链替换或短写风险"
grep -Fq "'.tmp.' . getmypid() . '.' . (function_exists('random_int')" "$R139_REW" \
  && grep -Fq 'if(@is_link($tmp)){' "$R139_REW" \
  && grep -Fq "\$fp = @fopen(\$tmp, 'xb');" "$R139_REW" \
  && ok "伪静态 .htaccess 临时文件随机化、拒绝预置软链并独占分块写入" \
  || bad "伪静态 .htaccess 临时文件仍可被并发覆盖或软链劫持"
R139_PRESET_BAD=0
for h in X-MS-TOKEN-FACEBOOK-ACCESS-TOKEN X-MS-TOKEN-GOOGLE-ACCESS-TOKEN X-MS-TOKEN-TWITTER-ACCESS-TOKEN X-MS-TOKEN-TWITTER-ACCESS-TOKEN-SECRET X-MS-TOKEN-MICROSOFTACCOUNT-ACCESS-TOKEN X-MS-TOKEN-MICROSOFTACCOUNT-REFRESH-TOKEN X-Authentik-Username X-Authentik-Email X-Authentik-Groups X-Authentik-Uid X-Authentik-Jwt X-Authentik-Name X-Pomerium-Authenticated-User-Email X-Pomerium-Authenticated-User-Groups X-Pomerium-Authenticated-User-Id X-Pomerium-Jwt-Assertion; do
  grep -Fq "'$h'" "$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php" || { bad "安全预设缺少新头: $h"; R139_PRESET_BAD=1; }
  grep -Fq "'$h'" "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php" || { bad "CDN 预设缺少新头: $h"; R139_PRESET_BAD=1; }
done
[ "$R139_PRESET_BAD" -eq 0 ] \
  && ok "Web/CDN 预设新增 Azure 其它 IdP 令牌与 authentik/Pomerium 身份头拦截" \
  || true
grep -Fq 'X-Authentik-Username/X-Authentik-Email/X-Authentik-Groups' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html" \
  && grep -Fq 'X-Pomerium-Authenticated-User-Email' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html" \
  && grep -Fq 'X-MS-TOKEN-FACEBOOK-ACCESS-TOKEN' "$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html" \
  && ok "安全页文案同步 Azure 其它 IdP 令牌与 authentik/Pomerium 身份头" \
  || bad "安全页文案缺少 Azure 其它 IdP 令牌或 authentik/Pomerium 身份头说明"
grep -Fq "this.titleId = this.id + '-title';" "$R139_DLG" \
  && grep -Fq "this.el.setAttribute('aria-labelledby', this.titleId);" "$R139_DLG" \
  && grep -Fq "doc.documentElement.classList.add('ep-dialog-open');" "$R139_DLG" \
  && grep -Fq 'html.ep-dialog-open {' "$R139_CSS" \
  && ok "弹层标题与 aria-labelledby 关联，模态打开锁住底层滚动" \
  || bad "弹层缺少标题语义或模态滚动锁"
grep -Fq 'php tests/php/round139_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 139 轮测试已注册到 Makefile" \
  || bad "第 139 轮测试未注册"

# ═══════════════════════════════════════════════════════════════════
# 第 140 轮：远程下载/缓存/计划任务/节点配置独占写入与内部重定向头防护
# ═══════════════════════════════════════════════════════════════════
R140_REMOTE="$ROOT/data/kangle/nodewww/webftp/framework/api/remotestorage.api.php"
R140_ASSET="$ROOT/data/kangle/nodewww/webftp/framework/lib/assetver.php"
R140_CRON="$ROOT/data/kangle/nodewww/webftp/framework/api/cron.api.php"
R140_NODES="$ROOT/data/kangle/nodewww/webftp/framework/api/nodes.api.php"
R140_FM="$ROOT/data/kangle/nodewww/webftp/framework/api/filemanager.api.php"
R140_DLG="$ROOT/data/kangle/nodewww/webftp/style/dialog.js"
R140_ADD="$ROOT/data/kangle/nodewww/webftp/admin/view/default/security/add.html"

# 远程下载临时落点：随机生成但仍可能被站点用户预置同名软链，'wb' 会写穿。
grep -Fq 'if (is_link($download_to) || file_exists($download_to))' "$R140_REMOTE" \
  && grep -Fq "\$fp = @fopen(\$download_to, 'xb');" "$R140_REMOTE" \
  && grep -Fq 'if (is_link($download) || file_exists($download))' "$R140_REMOTE" \
  && grep -Fq '@chmod($tmp, 0600);' "$R140_REMOTE" \
  && ok "远程下载拒绝预置软链/已存在落点并独占创建，提交前收紧 0600" \
  || bad "远程下载仍可能被预置软链写穿或权限过宽"
grep -Fq "fopen(\$download_to, 'xb')" "$R140_REMOTE" && ! grep -Fq ", 'wb')" "$R140_REMOTE" \
  && ok "远程下载不再以 wb 截断写入" \
  || bad "远程下载仍存在 wb 截断写入"

# 资源版本缓存：预测 pid 临时名 + file_put_contents 可被预置软链写穿。
grep -Fq 'if (is_link($tmp))' "$R140_ASSET" \
  && grep -Fq "\$fp = @fopen(\$tmp, 'xb');" "$R140_ASSET" \
  && grep -Fq '@umask(0077)' "$R140_ASSET" \
  && grep -Fq '$written !== $len' "$R140_ASSET" \
  && ! grep -Fq 'file_put_contents' "$R140_ASSET" \
  && ok "资源版本缓存拒绝预置软链、独占创建分块写满并收紧 0600" \
  || bad "资源版本缓存仍存在软链写穿或短写风险"

# cron 站点 XML 与 /etc/cron.d：预置软链诱导 root 写穿 + 直接 wb 截断。
grep -Fq "'.tmp.' . getmypid() . '.' . (function_exists('random_int')" "$R140_CRON" \
  && grep -Fq 'if (is_link($tmpfile))' "$R140_CRON" \
  && grep -Fq "\$fp = @fopen(\$tmpfile, 'xb');" "$R140_CRON" \
  && grep -Fq '$written !== $len || !$flushed || !$closed' "$R140_CRON" \
  && ! grep -Fq ", 'wb')" "$R140_CRON" \
  && ok "站点与系统 cron 临时名随机化、拒绝软链、独占创建并分块写满校验" \
  || bad "cron 临时文件仍可被预置软链写穿或短写残留"

# 节点配置由 config.php 每请求 include，短写会截断旧配置。
grep -Fq "'.tmp.' . getmypid() . '.' . (function_exists('random_int')" "$R140_NODES" \
  && grep -Fq 'if (is_link($tmp))' "$R140_NODES" \
  && grep -Fq "\$fp = @fopen(\$tmp, 'xb');" "$R140_NODES" \
  && grep -Fq '$written !== $len || !$flushed || !$closed' "$R140_NODES" \
  && ! grep -Fq ", 'wb')" "$R140_NODES" \
  && ok "节点配置临时名随机化、拒绝软链、独占创建并分块写满校验" \
  || bad "节点配置仍存在软链写穿或短写截断风险"

# 分片合并：磁盘满时 fwrite 返回字节数而非 false，单次写入会静默截断。
grep -Fq 'while ($off < $blen)' "$R140_FM" \
  && grep -Fq '$off !== $blen' "$R140_FM" \
  && ok "分片合并按偏移循环写满并校验，短写中止上传" \
  || bad "分片合并单次 fwrite 短写仍被静默接受"

# 新增防污染头：内部重定向/发送文件 + Vercel/转发来源/脚本路径 + Istio。
R140_PRESET_BAD=0
for h in X-Accel-Redirect X-Sendfile X-Lighttpd-Scheme X-Vercel-Forwarded-For X-Vercel-Proxied-For X-Forwarded-For-Original X-Forwarded-Proxy X-Forwarded-By X-Forwarded-IP X-Forwarded-Script-Name X-Forwarded-Server-Name X-Istio-Attributes; do
  grep -Fq "=> '$h'" "$ROOT/data/kangle/nodewww/webftp/framework/api/secpreset.api.php" || { bad "Web 预设缺少新头: $h"; R140_PRESET_BAD=1; }
  grep -Fq "', '$h', 'xorig')" "$ROOT/data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php" || { bad "CDN 预设缺少新头: $h"; R140_PRESET_BAD=1; }
done
[ "$R140_PRESET_BAD" -eq 0 ] \
  && ok "Web/CDN 预设新增内部重定向、Vercel/转发来源与 Istio 伪造头拦截" \
  || true
grep -Fq 'X-Accel-Redirect/X-Sendfile/X-Lighttpd-Scheme' "$R140_ADD" \
  && grep -Fq 'X-Vercel-Forwarded-For/X-Vercel-Proxied-For' "$R140_ADD" \
  && [ "$(grep -Fo 'X-Accel-Redirect/X-Sendfile/X-Lighttpd-Scheme' "$R140_ADD" | wc -l | tr -d ' ')" -eq 3 ] \
  && ok "安全页三处文案同步新增拦截头说明" \
  || bad "安全页文案缺少内部重定向头或 Vercel/Istio 转发头说明"

# 弹层 showModal 抛错时若不撤回滚动锁，页面将永久无法滚动。
grep -Fq "doc.documentElement.classList.remove('ep-dialog-open');" "$R140_DLG" \
  && grep -Fq 'this.el.showModal();' "$R140_DLG" \
  && ok "showModal 抛错时撤回滚动锁并回退非模态显示" \
  || bad "showModal 失败后滚动锁残留，页面永久无法滚动"

grep -Fq 'php tests/php/round140_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 140 轮测试已注册到 Makefile" \
  || bad "第 140 轮测试未注册"

# ═══════════════════════════════════════════════════════════════════
# 第 143 轮：对外请求/探测主机名校验、协议收敛与低端设备渲染降载
# ═══════════════════════════════════════════════════════════════════
R143_NOTIFY="$ROOT/data/kangle/nodewww/webftp/framework/api/notify.api.php"
R143_HP="$ROOT/data/kangle/nodewww/webftp/framework/api/healthprobe.api.php"
R143_CSS="$ROOT/data/kangle/nodewww/webftp/style/ep-theme.css"
R143_PUB="$ROOT/data/kangle/nodewww/webftp/style/public.js"

grep -Fq "filter_var(\$m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false)" "$R143_NOTIFY" \
  && grep -Fq "if (strlen(\$host) > 253 || !preg_match('/^(?:[A-Za-z0-9]" "$R143_NOTIFY" \
  && grep -Fq "filter_var(\$hp_bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false)" "$R143_HP" \
  && grep -Fq "if (strlen(\$hp_url_host) > 253" "$R143_HP" \
  && grep -Fq "if (strlen(\$check_host) > 253" "$R143_HP" \
  && grep -Fq "filter_var(\$check_bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false)" "$R143_HP" \
  && ok "通知与健康探测 URL 配置校验/执行前均严格校验 IPv6/IPv4/域名标签" \
  || bad "通知或健康探测仍接受畸形主机名"
grep -Fq 'curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);' "$R143_NOTIFY" \
  && grep -Fq 'curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);' "$R143_NOTIFY" \
  && grep -Fq 'curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);' "$R143_HP" \
  && grep -Fq 'curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);' "$R143_HP" \
  && ! grep -Fq 'curl_close($ch)' "$R143_NOTIFY" \
  && ! grep -Fq 'curl_close($ch)' "$R143_HP" \
  && ok "通知与健康探测 curl 收敛 HTTP/HTTPS 协议并移除已弃用 curl_close" \
  || bad "通知或健康探测缺少协议限制或仍调用 curl_close"
grep -Fq 'content-visibility: auto;' "$R143_CSS" \
  && grep -Fq 'contain-intrinsic-size: auto 120px;' "$R143_CSS" \
  && grep -Fq 'backdrop-filter: none;' "$R143_CSS" \
  && grep -Fq 'syncQueued' "$R143_PUB" \
  && grep -Fq 'applyScrollVisible' "$R143_PUB" \
  && ok "统计卡片 content-visibility、reduced-motion 关闭模糊与滚动显隐 rAF 合帧" \
  || bad "渲染降载 CSS/JS 缺失"
grep -Fq 'php tests/php/round143_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 143 轮测试已注册到 Makefile" \
  || bad "第 143 轮测试未注册"

# ═══════════════════════════════════════════════════════════════════
# 第 144 轮：DNS 凭据 AEAD 加密、计划任务 SSRF 防护、预设收尾同步、
#             X-Forwarded 污染头补齐与前端渲染/可用性回归
# ═══════════════════════════════════════════════════════════════════
R144_WEB="$ROOT/data/kangle/nodewww/webftp"
R144_DNS="$R144_WEB/framework/api/dnsapi.api.php"
R144_CRON="$R144_WEB/framework/api/admincron.api.php"
R144_SEC="$R144_WEB/framework/api/secpreset.api.php"
R144_CDN="$R144_WEB/framework/api/cdnpreset.api.php"
R144_DLG="$R144_WEB/style/dialog.js"
R144_RL="$R144_WEB/style/ep-theme.css"

grep -Fq "in_array('aes-256-gcm', openssl_get_cipher_methods(), true)" "$R144_DNS" \
  && grep -Fq "openssl_encrypt(\$plain, 'aes-256-gcm', \$key, OPENSSL_RAW_DATA, \$iv, \$tag, '', 16)" "$R144_DNS" \
  && grep -Fq "strpos(\$stored, 'encg:') === 0" "$R144_DNS" \
  && grep -Fq "openssl_decrypt(substr(\$raw, 16), 'aes-256-cbc'" "$R144_DNS" \
  && grep -Fq "return 'enc:' . base64_encode(\$iv . \$tag . \$cipher);" "$R144_DNS" \
  && ok "DNS 凭据升级 AES-256-GCM 并兼容读取旧 CBC/encg 密文" \
  || bad "DNS 凭据加密未升级或破坏 enc: 前缀兼容"
grep -Fq 'CURLOPT_FOLLOWLOCATION => false' "$R144_DNS" \
  && grep -Fq 'CURLOPT_MAXREDIRS => 3' "$R144_DNS" \
  && grep -Fq '$this->resolveDnsRedirect($url, $resp_headers[' "$R144_DNS" \
  && grep -Fq '$this->dnsSameOrigin($url, $next)' "$R144_DNS" \
  && grep -Fq "authorization|x-api-key|x-auth-token|cookie|proxy-authorization" "$R144_DNS" \
  && ok "DNS 对外请求手动逐跳重定向、跨源剥离鉴权头" \
  || bad "DNS 对外请求仍自动跟随重定向或泄露鉴权头"
grep -Fq 'private function validTaskUrl($url)' "$R144_CRON" \
  && grep -Fq 'FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE' "$R144_CRON" \
  && grep -Fq "metadata.google.internal" "$R144_CRON" \
  && grep -Fq "if (!\$this->validTaskUrl(\$url))" "$R144_CRON" \
  && grep -Fq "if (\$next === '' || !\$this->validTaskUrl(\$next))" "$R144_CRON" \
  && grep -Fq 'stream_get_contents($fp, 1048576)' "$R144_CRON" \
  && ok "计划任务 URL 拒绝内网/元数据主机并逐跳校验重定向" \
  || bad "计划任务 URL 仍可被用作 SSRF"
grep -Fq "features_failed" "$R144_SEC" \
  && grep -Fq "apicall('vhost', 'updateVhostSyncseq', array(\$vhost))" "$R144_SEC" \
  && grep -Fq "apicall('cdnPrimary', 'sync_all', array())" "$R144_CDN" \
  && grep -Fq '触发 CDN 节点全量同步失败' "$R144_CDN" \
  && ok "安全/CDN 预设新站点生效后触发同步与失败汇总" \
  || bad "安全/CDN 预设新站点同步缺失"
grep -Fq "const CHAIN_POISON_XFORWARDED = 'secpreset_poison_xforwarded_v1';" "$R144_SEC" \
  && grep -Fq "'header' => 'X-Forwarded'," "$R144_SEC" \
  && grep -Fq "array('secpreset_cdn_poison_xforwarded_v1', 'X-Forwarded')" "$R144_CDN" \
  && ok "Web/CDN 预设补齐 X-Forwarded 旧别名污染头拦截" \
  || bad "Web/CDN 预设缺少 X-Forwarded 污染头拦截"
grep -Fq 'function sanitizeHtml(markup)' "$R144_DLG" \
  && grep -Fq "doc.createElement('template')" "$R144_DLG" \
  && grep -Fq 'this._returnFocus = opener;' "$R144_DLG" \
  && grep -Fq 'returnFocus.focus({ preventScroll: true });' "$R144_DLG" \
  && grep -Fq ':not([style*="display: none"]):not([style*="display:none"])' "$R144_RL" \
  && ok "弹层内容惰性净化、焦点回归保留且毛玻璃仅可见弹层启用" \
  || bad "弹层 XSS 净化或渲染降载回归"
grep -Fq 'php tests/php/round144_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 144 轮测试已注册到 Makefile" \
  || bad "第 144 轮测试未注册"

# ═══════════════════════════════════════════════════════════════════
# 第 145 轮：全局 AJAX/fetch 超时兜底、售卖表单属性转义、防 CC
#            挑战页跨源资源策略补齐
# ═══════════════════════════════════════════════════════════════════
R145_WEB="$ROOT/data/kangle/nodewww/webftp"
R145_CSRF="$R145_WEB/style/csrf.js"
R145_CSRF2="$R145_WEB/admin/view/default/common/csrf.js"
R145_COMMON="$R145_WEB/style/common.js"
R145_SELL="$R145_WEB/admin/view/default/vhostproduct/sell.html"
R145_SEC="$R145_WEB/framework/api/secpreset.api.php"

grep -Fq 'if (!options.timeout) {' "$R145_CSRF" \
  && grep -Fq 'options.timeout = 15000;' "$R145_CSRF" \
  && grep -Fq 'if (!options.timeout) {' "$R145_CSRF2" \
  && grep -Fq 'options.timeout = 15000;' "$R145_CSRF2" \
  && grep -Fq 'HTMLFormElement.prototype.submit' "$R145_CSRF" \
  && grep -Fq 'HTMLFormElement.prototype.submit' "$R145_CSRF2" \
  && ok "全局 ajaxPrefilter 补默认 15s 超时且保留 form.submit() 注入" \
  || bad "AJAX 全局超时兜底缺失或破坏 form.submit() 注入"
grep -Fq 'new AbortController()' "$R145_COMMON" \
  && grep -Fq 'controller.abort();' "$R145_COMMON" \
  && grep -Fq 'signal: controller ? controller.signal : undefined' "$R145_COMMON" \
  && grep -Fq '请求超时，请刷新后重试' "$R145_COMMON" \
  && ok "ep_post_json 内置 15s AbortController 超时" \
  || bad "ep_post_json 仍可能无限挂起"
grep -Fq "value='{{\$vhost.uid|escape}}'" "$R145_SELL" \
  && grep -Fq "value='{{\$vhost.gid|escape}}'" "$R145_SELL" \
  && ok "产品售卖表单运行用户/组输入框已转义" \
  || bad "产品售卖表单存在属性注入"
grep -Fq 'Cross-Origin-Resource-Policy: same-origin' "$R145_SEC" \
  && grep -Fq '刻意不含 ]]>' "$R145_SEC" \
  && ok "防 CC 挑战页补齐 CORP 且保持 CDATA 安全" \
  || bad "防 CC 挑战页 CORP 缺失或 CDATA 安全约束丢失"
grep -Fq 'php tests/php/round145_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 145 轮测试已注册到 Makefile" \
  || bad "第 145 轮测试未注册"

# ═══════════════════════════════════════════════════════════════════
# 第 146 轮：SSO 失败即作废会话密钥、远端存储/通知超时兜底、
#            带凭据/签名请求禁止跟随 30x、售卖用户名检查 URL 编码
# ═══════════════════════════════════════════════════════════════════
R146_WEB="$ROOT/data/kangle/nodewww/webftp"
R146_REMOTE="$R146_WEB/framework/api/remotestorage.api.php"
R146_NOTIFY="$R146_WEB/framework/api/notify.api.php"
R146_WHM="$R146_WEB/framework/lib/whm.lib.php"
R146_WHMD="$R146_WEB/framework/lib/whmdom.lib.php"
R146_SELL="$R146_WEB/admin/view/default/vhostproduct/sell.html"

grep -Fq "unset(\$_SESSION['sess_key_admin']);" "$R146_WEB/admin/control/sso.ctl.php" \
  && grep -Fq "unset(\$_SESSION['sess_key_vhost']);" "$R146_WEB/vhost/control/sso.ctl.php" \
  && grep -Fq 'bad_sign' "$R146_WEB/admin/control/sso.ctl.php" \
  && grep -Fq 'bad_sign' "$R146_WEB/vhost/control/sso.ctl.php" \
  && [[ "$(grep -Fc "unset(\$_SESSION['sess_key_admin']);" "$R146_WEB/admin/control/sso.ctl.php")" -ge 2 ]] \
  && [[ "$(grep -Fc "unset(\$_SESSION['sess_key_vhost']);" "$R146_WEB/vhost/control/sso.ctl.php")" -ge 2 ]] \
  && ok "SSO 验签失败同样作废两端会话密钥（一次性交接）" \
  || bad "SSO 失败分支未作废会话密钥（可重放猜测签名）"

[[ "$(grep -Fc '$timeout = 300;' "$R146_REMOTE")" -ge 3 ]] \
  && grep -Fq 'CURLOPT_UNRESTRICTED_AUTH, false' "$R146_REMOTE" \
  && grep -Fq "\$timeout = 10;" "$R146_NOTIFY" \
  && grep -Fq "\$timeout = 60;" "$R146_NOTIFY" \
  && grep -Fq 'CURLOPT_UNRESTRICTED_AUTH, false' "$R146_NOTIFY" \
  && ok "远端存储/通知超时兜底与跨主机重定向凭据隔离" \
  || bad "远端存储/通知超时仍可为 0（永不超时）或跨主机携带认证"

grep -Fq "\$opts['http']['follow_location'] = 0;" "$R146_WHM" \
  && grep -Fq "'follow_location' => 0," "$R146_WHMD" \
  && grep -Fq "'follow_location' => 0," "$R146_WEB/framework/api/shell.api.php" \
  && grep -Fq "'follow_location' => 0," "$R146_WEB/framework/api/cdn.api.php" \
  && grep -Fq "'follow_location' => 0," "$R146_WEB/framework/api/healthprobe.api.php" \
  && ! grep -Fq "'follow_location' => 1" "$R146_NOTIFY" \
  && ok "带凭据/签名的服务端请求禁止跟随 30x（WHM/签名字段/探针/通知退路）" \
  || bad "仍存在带凭据/签名请求跟随 30x"

grep -Fq "encodeURIComponent(name)" "$R146_SELL" \
  && ! grep -Fq "a=ajaxCheckUser&name='+name;" "$R146_SELL" \
  && ok "售卖页用户名检查查询串已 URL 编码" \
  || bad "售卖页用户名检查未编码（# & 截断误报可用）"

grep -Fq 'php tests/php/round146_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 146 轮测试已注册到 Makefile" \
  || bad "第 146 轮测试未注册"

# ═══════════════════════════════════════════════════════════════════
# 第 147 轮：管理员目标 URL 校验、whmshell 白名单、restore 穿越、
#            远端存储 SFTP 协议/上限/事务、DNS API、ACME 脱敏、备份软链
# ═══════════════════════════════════════════════════════════════════
R147_WEB="$ROOT/data/kangle/nodewww/webftp"
R147_SHELL="$R147_WEB/framework/api/shell.api.php"
R147_RESTORE="$R147_WEB/framework/api/restore.api.php"
R147_REMOTE="$R147_WEB/framework/api/remotestorage.api.php"
R147_DNS="$R147_WEB/framework/api/dnsapi.api.php"
R147_THROTTLE="$R147_WEB/framework/api/acmethrottle.api.php"

grep -Fq 'function ep_admin_http_target(' "$R147_WEB/framework/lib/urlguard.php" \
  && grep -Fq 'function ep_is_admin_http_url(' "$R147_WEB/framework/lib/urlguard.php" \
  && grep -Fq "'169.254.169.254'" "$R147_WEB/framework/lib/urlguard.php" \
  && grep -Fq "'fd00:ec2::254'" "$R147_WEB/framework/lib/urlguard.php" \
  && ok "urlguard 新增管理员目标校验（允许内网、拒绝云元数据/userinfo）" \
  || bad "urlguard 管理员目标校验缺失"

grep -Fq "preg_match('/^[a-z0-9_]{1,32}$/', \$call)" "$R147_SHELL" \
  && grep -Fq "strpos(\$vh, '..') !== false" "$R147_SHELL" \
  && grep -Fq "preg_match('/^[a-z0-9_]{1,32}$/', \$k)" "$R147_SHELL" \
  && ok "whmshell 命令注入汇聚点补白名单（call/vh/attr）" \
  || bad "whmshell 白名单缺失（可成 root 命令注入）"
grep -Fq '" (signed)\r\n"' "$R147_SHELL" \
  && ! grep -Fq 'echo $url . "\r\n";' "$R147_SHELL" \
  && ok "sync_host_flow 日志签名 URL 已脱敏" \
  || bad "sync_host_flow 仍打印完整签名 URL"

grep -Fq 'restore dir is invalid' "$R147_RESTORE" \
  && grep -Fq "if (@is_link(\$dir . 'ep_backup.lock')) {" "$R147_RESTORE" \
  && grep -Fq "method_exists(\$result, 'getCode')" "$R147_RESTORE" \
  && ok "restore 入口目录穿越/锁软链/getCode 方法存在性加固" \
  || bad "restore 路径校验或锁加固缺失"

! grep -Fq 'CURLPROTO_ALL' "$R147_REMOTE" \
  && grep -Fq '当前 curl 不支持 SFTP 协议' "$R147_REMOTE" \
  && grep -Fq '16777216' "$R147_REMOTE" \
  && grep -Fq 'SFTP 响应超过 16MiB 上限' "$R147_REMOTE" \
  && grep -Fq '$own_tx = !$pdo->inTransaction();' "$R147_REMOTE" \
  && ok "远端存储 SFTP 协议白名单/16MiB 上限/保存事务" \
  || bad "远端存储 SFTP 协议/上限/事务加固缺失"

grep -Fq 'PDNS_Url 不被允许' "$R147_DNS" \
  && grep -Fq '目标地址不被允许' "$R147_DNS" \
  && grep -Fq 'private function ali_nonce()' "$R147_DNS" \
  && ok "DNS API 端点校验/TXT 转义/阿里云随机数" \
  || bad "DNS API 加固缺失"

grep -Fq 'private function maskErrorText($text)' "$R147_THROTTLE" \
  && grep -Fq "缺少域名，拒绝清空全部节流记录" "$R147_THROTTLE" \
  && ok "ACME 节流错误脱敏与空域清空保护" \
  || bad "ACME 节流脱敏/清空保护缺失"

grep -Fq 'php tests/php/round147_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 147 轮测试已注册到 Makefile" \
  || bad "第 147 轮测试未注册"

# 第 148 轮：逐跳重定向校验/元数据拒止、批量与分页、UI 原生化/转义。
R148_WEB="$ROOT/data/kangle/nodewww/webftp"

grep -Fq 'WebDAV 重定向次数过多' "$R148_WEB/framework/api/remotestorage.api.php" \
  && grep -Fq '通知写请求不允许跨主机重定向' "$R148_WEB/framework/api/notify.api.php" \
  && grep -Fq 'private function resolveRedirect($base, $location)' "$R148_WEB/framework/api/healthprobe.api.php" \
  && ok "第 148 轮：远端存储/通知/健康探测逐跳重定向校验" \
  || bad "第 148 轮：逐跳重定向校验缺失"

grep -Fq 'algorithm hmac-sha256;' "$R148_WEB/framework/api/bind.api.php" \
  && ! grep -Fq 'algorithm hmac-md5;' "$R148_WEB/framework/api/bind.api.php" \
  && grep -Fq 'return $classes >= 2;' "$R148_WEB/framework/api/httpauth.api.php" \
  && grep -Fq "if (\$scheme !== 'http' && \$scheme !== 'https') {" "$R148_WEB/framework/api/whitelist.api.php" \
  && ok "第 148 轮：TSIG 升级/口令强度/白名单 scheme 加固" \
  || bad "第 148 轮：DNS/口令/白名单加固缺失"

grep -Fq 'public function addBatch()' "$R148_WEB/vhost/control/domain.ctl.php" \
  && grep -Fq 'public function checkSlaveBatch()' "$R148_WEB/admin/control/slave.ctl.php" \
  && grep -Fq 'public function countAll($table, $t)' "$R148_WEB/framework/lib/flow.lib.php" \
  && grep -Fq 'function _ep_batch_run(action, names, render, doneText)' "$R148_WEB/admin/view/default/scripts/vhost.js" \
  && grep -Fq 'function ep_alert(msg, type)' "$R148_WEB/admin/view/default/scripts/func.js" \
  && ok "第 148 轮：批量接口/分页/UI 原生化改动就位" \
  || bad "第 148 轮：批量/分页/UI 改动缺失"

grep -Fq 'php tests/php/round148_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 148 轮测试已注册到 Makefile" \
  || bad "第 148 轮测试未注册"

grep -Fq 'stream_get_contents($fp, 1048576)' "$R148_WEB/framework/api/shell.api.php" \
  && grep -Fq 'stream_get_contents($fp, self::LOG_KEEP_SIZE)' "$R148_WEB/framework/api/admincron.api.php" \
  && grep -Fq 'php tests/php/round149_audit_hardening_test.php' "$ROOT/Makefile" \
  && ok "第 149 轮：有界输入/日志读取/回归测试已接线" \
  || bad "第 149 轮：有界输入或回归测试接线缺失"

grep -Fq 'php tests/php/round150_audit_hardening_test.php' "$ROOT/Makefile" \
  && grep -Fq 'round150_audit_hardening_test.php' "$ROOT/tests/php/round150_audit_hardening_test.php" \
  && ok "第 150 轮：公共页面审计回归基线已接线" \
  || bad "第 150 轮：公共页面审计回归基线接线缺失"

printf '\n----------------------------------------------\n'
printf 'PASS=%d FAIL=%d\n' "$PASS" "$FAIL"
[[ "$FAIL" -eq 0 ]] || exit 1
