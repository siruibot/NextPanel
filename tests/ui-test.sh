#!/usr/bin/env bash
#
# tests/ui-test.sh — UI / 前端资源回归（离线）
#
# 覆盖：
#   - 模板引用的 /style/... 脚本都存在
#   - 已下线的 Highcharts / Bootstrap / 旧皮肤没有残留引用
#   - 主题通过静态 link + mtime 版本输出，不再逐页内联
#   - admin / vhost 两套主题保持一致
#   - 登录页具备 hero 结构，ep-chart.js 语法有效
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WEB="$ROOT/data/kangle/nodewww/webftp"
PASS=0
FAIL=0

ok()  { printf '\033[1;32m[PASS]\033[0m %s\n' "$*"; PASS=$((PASS + 1)); }
bad() { printf '\033[1;31m[FAIL]\033[0m %s\n' "$*"; FAIL=$((FAIL + 1)); }
has() { grep -q -- "$2" "$WEB/$1"; }
not_has() { ! grep -q -- "$2" "$WEB/$1"; }

# 1) 所有模板引用的 /style 资源存在
missing=0
while IFS= read -r p; do
  [[ -f "$WEB$p" ]] || { bad "缺少资源: $p"; missing=$((missing + 1)); }
done < <(grep -rho 'src="/style/[^"]*"' "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null \
  | sed 's/.*"\(.*\)"/\1/' | sed 's/?.*//' | sort -u)
[[ "$missing" -eq 0 ]] && ok "模板引用的 /style 资源全部存在"

# 1a) Kangle 对所有 css/js 设 1 年 max-age，资源地址必须带统一版本号。
#     缺版本号或写死 ?v=1（历史遗留）都会让升级后的脚本长期不生效：
#     页面看得到修复代码，浏览器跑的还是缓存里的旧文件。
unversioned="$(grep -rhoE "(src|href)=['\"](/style/|\{\{\\\$STATIC\}\})[^'\"]*['\"]" \
  "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null | grep -vF '?v={{$ep_asset_ver}}' || true)"
if [[ -z "$unversioned" ]]; then
  ok "模板静态资源统一使用 ep_asset_ver 版本号"
else
  bad "存在未使用统一版本号的静态资源引用"
  printf '%s\n' "$unversioned" | head -8
fi

if grep -rqE "\?v=[0-9a-f]{1,12}['\"]" "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null; then
  bad "模板仍存在硬编码 ?v=… 版本号"
else
  ok "模板无硬编码版本号残留"
fi

# 1b) 服务器列表页用 MD5_hexhash 生成行 id，必须同时加载 /style/md5.js。
#     依赖不能删除；实现则由 2002 年的 UTF-16 码元算法升级为 blueimp-md5，
#     确保非 ASCII 节点名与服务端 PHP md5() 得到同一个行 id。
if has admin/view/default/servers/pagelist.html 'MD5_hexhash'; then
  has admin/view/default/servers/pagelist.html "style/md5.js" \
    && ok "多节点页 MD5_hexhash 依赖脚本已加载" \
    || bad "多节点页使用 MD5_hexhash 但缺少 style/md5.js"
fi

# 2) 重型/旧资源已下线
for p in style/js/highcharts.js style/js/modules style/js/themes style/js/adapters \
         style/bootstrap style/style2.css style/gray.css \
         admin/view/default/style vhost/view/default/style \
         admin/view/default/images vhost/view/default/images vhost/view/default/imgs \
         vhost/view/default/js/jquery.js \
         style/artdialog; do
  [[ ! -e "$WEB/$p" ]] && ok "已移除: $p" || bad "仍存在: $p"
done
if grep -rq 'highcharts\|style2\.css\|gray\.css\|style/bootstrap' "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null; then
  bad "模板仍引用已移除资源"
else
  ok "模板无已移除资源引用"
fi

# 2.1) jQuery 4.1 是当前维护主线：除 1.x 的 htmlPrefilter XSS 外，还修复了
#      Data 的对象原型污染并增加 Trusted Types 支持。4.0 删除了一批工具函数，
#      升级时必须同步迁移调用方，不能只替换 jquery.js 让页面在运行时才报错。
if grep -Fq 'jQuery v4.1.0' "$WEB/style/jquery.js"; then
  ok "jQuery 已升级到 4.1.0"
else
  bad "jQuery 未升级到当前维护主线 4.1.0"
fi
legacy_jquery="$(grep -RnE --include='*.js' --include='*.html' --exclude='jquery.js' \
  '(jQuery|\$)\.(trim|isArray|isFunction|isNumeric|isWindow|parseJSON|type|now|unique|camelCase|nodeName)[[:space:]]*\(' \
  "$WEB/admin/view" "$WEB/vhost/view" "$WEB/style" 2>/dev/null || true)"
if [[ -z "$legacy_jquery" ]]; then
  ok "模板与插件未调用 jQuery 4 已删除的工具函数"
else
  bad "仍存在 jQuery 4 已删除的工具函数调用"
  printf '%s\n' "$legacy_jquery" | head -12
fi
# 弹层由 style/dialog.js 提供：原生 <dialog> 实现，不再依赖 jQuery 的
# bind/unbind 别名，也不需要 IE 时代的 filter/expression 补丁。
if [[ -f "$WEB/style/dialog.js" ]] \
    && has style/dialog.js 'showModal' \
    && has style/dialog.js "createElement('dialog')" \
    && has style/dialog.js 'art.dialog = dialog' \
    && ! grep -qE '\$\(|jQuery\.' "$WEB/style/dialog.js"; then
  ok "弹层使用原生 dialog 实现且不依赖 jQuery"
else
  bad "style/dialog.js 缺失，或仍依赖 jQuery/旧弹层实现"
fi
if grep -rq 'artdialog' "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null; then
  bad "模板仍引用已移除的 artdialog 资源"
else
  ok "模板不再引用 artdialog"
fi

# 2.1b) MD5 使用经过广泛验证的 blueimp 实现，同时保留旧全局接口。
if has style/md5.js 'JavaScript MD5 2.19.0 (blueimp)' \
    && has style/md5.js 'function MD5_hexhash' \
    && has style/md5.js 'function MD5_hash' \
    && has style/md5.js 'asString: true' \
    && [[ -f "$WEB/style/md5.LICENSE.txt" ]]; then
  ok "MD5 已升级 blueimp 2.19.0 并保留兼容接口"
else
  bad "MD5 仍是旧实现或兼容接口不完整"
fi
if command -v node >/dev/null 2>&1; then
  if node - "$WEB/style/md5.js" <<'NODE'
const fs = require('fs');
const vm = require('vm');
const file = process.argv[2];
const context = {};
vm.createContext(context);
vm.runInContext(fs.readFileSync(file, 'utf8'), context, {filename: file});
const vectors = [
  ['', 'd41d8cd98f00b204e9800998ecf8427e'],
  ['abc', '900150983cd24fb0d6963f7d28e17f72'],
  ['slave.example.com', 'c367b7a03cb4b01649aca49d49c2586e'],
  ['节点.example.com', '49554baf3fe08edda94b1b58265677d3'],
  ['a'.repeat(1000000), '7707d6ae4e027c70eea2a935c2296f21']
];
for (const [input, expected] of vectors) {
  const actual = context.MD5_hexhash(input);
  if (actual !== expected) throw new Error(JSON.stringify(input.slice(0, 40)) + ': ' + actual + ' != ' + expected);
  if (context.md5(input) !== expected) throw new Error('blueimp md5 接口不一致');
}
for (const input of ['abc', '节点.example.com']) {
  const raw = Buffer.from(context.MD5_hash(input), 'binary').toString('hex');
  if (raw !== context.MD5_hexhash(input)) throw new Error('MD5_hash 原始字节接口不一致');
}
NODE
  then
    ok "MD5 RFC/长输入/原始字节/PHP UTF-8 运行时向量一致"
  else
    bad "MD5 运行时向量与 PHP 或兼容接口不一致"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 node，跳过 MD5 运行时向量\n'
fi

# 2.2) 图标库升级必须保持图标名兼容：createIcons 找不到名字时只打一条
#      console.warn，页面静默变成空白占位，回归测试很难发现。
has style/lucide.min.js '@license lucide v1.91.0 - ISC' \
  && ok "lucide 已升级到 1.91.0" || bad "lucide 版本不是 1.91.0"
has style/lucide.min.js 'createIcons' && ok "lucide 保留 createIcons 入口" || bad "lucide 缺少 createIcons"
missing_icons=0
check_icon() {
  local name="$1" pascal="" p
  local -a parts
  IFS=- read -ra parts <<<"$name"
  for p in "${parts[@]}"; do pascal+="${p^}"; done
  if ! grep -qF ".${pascal}=" "$WEB/style/lucide.min.js"; then
    bad "lucide 缺少图标: $name"
    missing_icons=$((missing_icons + 1))
  fi
}
while IFS= read -r name; do check_icon "$name"; done < <(
  grep -rho 'data-lucide="[a-z0-9-]*"' "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null \
    | sed 's/.*="//; s/"$//' | sort -u
)
# 文件类型图标由 filemanager/utils.js 的 ICON 表动态拼出，静态扫描不到，单独校验。
for name in folder file file-text file-archive image; do check_icon "$name"; done
[[ "$missing_icons" -eq 0 ]] && ok "模板/文件管理器所用图标在 lucide 包内全部存在"

# 2.3) 前端命名统一：早期模板遗留的 piao_* 前缀（连同只服务于已删除 #msg
#      浮层的 close_piao / piao_msg）必须彻底消失。这些名字既没有样式也没有
#      调用方，残留只会让后续维护误以为还有一套浮层实现。
legacy_piao="$(grep -rn 'piao' --include='*.js' --include='*.html' \
  "$WEB/admin/view" "$WEB/vhost/view" "$WEB/style" 2>/dev/null || true)"
if [[ -z "$legacy_piao" ]]; then
  ok "面板前端无 piao_* 遗留命名"
else
  bad "仍存在 piao_* 遗留命名"
  printf '%s\n' "$legacy_piao" | head -10
fi

# 工具操作按钮的 data-ep-call 必须能对上 func.js 里的函数：改名漏改一处就是
# 点击即 ReferenceError，而页面加载阶段没有任何报错。
missing_handler=0
while IFS= read -r fn; do
  has admin/view/default/scripts/func.js "function $fn(" \
    || { bad "工具操作缺少函数: $fn"; missing_handler=$((missing_handler + 1)); }
done < <(grep -o 'data-ep-call="[A-Za-z_0-9]*"' "$WEB/admin/view/default/virtualhost/virtualhost.html" \
  | sed 's/data-ep-call="//; s/"$//' | sort -u)
[[ "$missing_handler" -eq 0 ]] && ok "工具操作按钮的 data-ep-call 均指向已定义函数"

# 2.4) DNS 模块：添加域名弹层用统一表单标记；解析查询结果不再塞进页面顶部
#      的 display:none <pre>（用户看不到），改为弹层里按纯文本展示。
if has admin/view/default/scripts/dnsdomain.js 'function ep_domain_add()' \
    && has admin/view/default/scripts/dnsdomain.js "class='ep-form'" \
    && not_has admin/view/default/scripts/dnsdomain.js 'dlog.show' \
    && has admin/view/default/dnsdomain/pagelist.html 'data-ep-call="ep_domain_add"'; then
  ok "添加域名走统一表单弹层"
else
  bad "添加域名弹层仍是旧标记或覆盖了 show 方法"
fi
# 解析查询入口与页面隐藏结果块一同下线后，record.js 只保留删除动作；
# 页面不能再出现 id='msg' 的隐藏结果块，也不应残留只为它服务的弹层样式。
if not_has admin/view/default/record/pagelist.html "id='msg'" \
    && not_has admin/view/default/scripts/record.js 'art.dialog' \
    && has admin/view/default/scripts/record.js 'function record_del(' \
    && ! grep -q '^\.epdlg-pre {' "$WEB/style/ep-theme.css"; then
  ok "解析页只保留删除入口，无隐藏结果块与遗留样式"
else
  bad "解析页仍残留隐藏结果块、死函数或遗留样式"
fi

# 2.5) vhost 侧同批清理：帮助/模式说明不再依赖 #msg 隐藏块，域名批量导入
#      不再使用已删除的 .piao_div 与 jQuery 4 移除的 .bind() 别名。
for f in vhost/view/default/antisql/antisqlfrom.html vhost/view/default/speed/speedfrom.html; do
  not_has "$f" "id='msg'" && ok "$f 已移除失效的 #msg 隐藏块" || bad "$f 仍残留 #msg 隐藏块"
done
has vhost/view/default/js/antisql.js 'function ep_antisql_help()' \
  && ok "参数过滤帮助改名为 ep_antisql_help" || bad "参数过滤帮助未改名"
has vhost/view/default/js/speed.js 'function ep_speed_notice(mode)' \
  && not_has vhost/view/default/js/speed.js 'close_piao' \
  && has vhost/view/default/js/speed.js 'localStorage.setItem' \
  && ok "限速模式说明改名为 ep_speed_notice 且只提示一次" || bad "限速模式说明仍是旧实现"
has vhost/view/default/js/domain.js 'function ep_domain_import()' \
  && not_has vhost/view/default/js/domain.js '.bind(' \
  && not_has vhost/view/default/js/domain.js 'piao_div' \
  && ok "批量导入改用统一表单且不再用 .bind()" || bad "批量导入仍是旧标记"
not_has style/public.js 'close_piao' && ok "全局脚本不再导出 close_piao" || bad "public.js 仍导出 close_piao"

# 2.6) 废弃 JS 写法清零：`.substr()` 属于 Annex B 遗留 API，`new Array()` 与
#      `attr()` 读写布尔属性都是 IE 时代的习惯。`attr('checked')` 读的是 HTML
#      初始属性值，用户点过之后不再跟随，拿到的永远是页面渲染时的状态。
legacy_js="$(grep -rn --exclude='jquery.js' --exclude='lucide.min.js' --exclude='md5.js' \
  -E "\.substr\(|new Array\(|attr\(['\"](checked|disabled|selected)['\"]" \
  --include='*.js' --include='*.html' \
  "$WEB/admin/view" "$WEB/vhost/view" "$WEB/style" 2>/dev/null || true)"
if [[ -z "$legacy_js" ]]; then
  ok "前端已无 substr / new Array() / attr 读写布尔属性"
else
  bad "仍存在废弃 JS 写法"
  printf '%s\n' "$legacy_js" | head -10
fi

# 2.7) 复选框联动必须读 property：备份页的 MySQL 备份开关决定是否启用 bin-log
#      增量备份，migrate 全选与 MIME 的 gzip 开关同理，读错属性会照旧值提交。
grep -Fq '$("#mm").prop(' "$WEB/admin/view/default/backup/index.html" \
  && ok "备份页 MySQL 开关读 property" || bad "备份页仍用 attr 读复选框"
grep -Fq '$("#gzip").prop(' "$WEB/vhost/view/default/js/mime.js" \
  && ok "MIME gzip 开关读 property" || bad "MIME gzip 仍用 attr 读复选框"
grep -Fq "\$(this).prop('checked', !\$(this).prop('checked'))" "$WEB/admin/view/default/migrate/product.html" \
  && ok "迁移全选改用 property 取反" || bad "迁移全选仍是 attr 写法"

# 2.8) vhost 四个页面顶部用于承载旧浮层输出的 #msg 块已删除：这些块从未被写入
#      内容，只是 2013 年「定位浮层」实现的落点。
for f in vhost/view/default/rewrite.html vhost/view/default/anticc/anticcfrom.html \
         vhost/view/default/cache/cachefrom.html vhost/view/default/cacheclean/cachecleanfrom.html; do
  not_has "$f" 'pro_msg' && ok "$f 已移除旧的 pro_msg 浮层块" || bad "$f 仍残留 pro_msg 浮层块"
done
not_has vhost/view/default/js/rewrite.js 'close_msg' \
  && ok "伪静态脚本不再维护失效的 close_msg" || bad "伪静态脚本仍保留 close_msg"

# 2.9) 管理端异步接口统一 JSON：证书部署、远程备份、通知等早已返回 JSON，
#      只剩节点状态与模板列表还在拼 XML，前端再用 responseXML 解析。XML 要求把
#      节点名 / 模板名转义进属性，名字里出现引号整段响应就解析失败；模板名还会
#      被拼进 innerHTML 当 HTML 执行。现在统一 JSON + fetch + DOM 构建，
#      并去掉只为这些请求存在的 ajax_open_url 与全局 xmlhttp2。
if grep -rq 'text/xml' "$WEB/admin/control" 2>/dev/null; then
  bad "管理端仍有接口返回 text/xml"
else
  ok "管理端接口全部返回 JSON"
fi
if grep -rq 'responseXML' "$WEB/admin/view" 2>/dev/null; then
  bad "管理端视图仍用 responseXML 解析 XML"
else
  ok "管理端视图不再解析 XML 响应"
fi
grep -Fq "'Content-Type: application/json; charset=utf-8'" "$WEB/admin/control/nodes.ctl.php" \
  && grep -Fq "'code' => 0" "$WEB/admin/control/nodes.ctl.php" \
  && ok "节点状态接口返回 JSON" || bad "节点状态接口仍是 XML"
has admin/view/default/main.html 'fetch(' \
  && not_has admin/view/default/main.html "dataType: 'xml'" \
  && ok "首页节点状态改用 fetch + JSON" || bad "首页节点状态仍走 jQuery XML"
grep -Fq "'items' => array_map('strval', array_values(\$templete))" \
  "$WEB/admin/control/vhostproduct.ctl.php" \
  && ok "模板列表接口返回 JSON 列表" || bad "模板列表接口仍是 XML"
has admin/view/default/common/product.html "createElement('option')" \
  && not_has admin/view/default/common/product.html 'insertData' \
  && ok "模板下拉框按 DOM 接口生成 option" || bad "模板下拉框仍拼 HTML 字符串"
not_has style/common.js 'function ajax_open_url' \
  && not_has style/common.js 'var xmlhttp2' \
  && ok "公共脚本不再提供 XML 时代的 ajax_open_url" || bad "公共脚本仍保留 ajax_open_url"

# 2.10) 用户中心的应用安装 / 下载 / 卸载进度轮询同样改为 JSON：这三个接口
#       由同一个控制器输出 XML，前端在页面里维护全局 XHR 并解析属性，节点
#       返回的错误文案带尖括号时整段响应不可解析，安装地址还要手工拼进 HTML。
if grep -rq 'text/xml\|xmlAttr' "$WEB/vhost/control/webapp.ctl.php" 2>/dev/null; then
  bad "应用管理接口仍拼 XML 响应"
else
  ok "应用管理接口全部返回 JSON"
fi
grep -Fq 'private function exitJson' "$WEB/vhost/control/webapp.ctl.php" \
  && ok "应用管理接口统一走 JSON 输出" || bad "应用管理接口缺少统一 JSON 输出"
if grep -rq 'responseXML\|xmlhttp2' "$WEB/vhost/view/default/webapp" 2>/dev/null; then
  bad "应用管理页面仍在解析 XML 响应"
else
  ok "应用管理页面不再解析 XML 响应"
fi
for f in downinstall.html uninstall.html; do
  has "vhost/view/default/webapp/$f" 'fetch(' \
    && not_has "vhost/view/default/webapp/$f" 'innerHTML' \
    && ok "webapp/$f 用 fetch 读取并按 DOM 拼装提示" \
    || bad "webapp/$f 仍是 XHR + 字符串拼 HTML"
done
has vhost/view/default/webapp/downinstall.html "'POST'" \
  && has vhost/view/default/webapp/downinstall.html 'X-CSRF-Token' \
  && ok "应用安装 POST 仍携带 CSRF 头" || bad "应用安装 POST 丢了 CSRF 头"

# 2.11) 站点端文件管理器的压缩/解压与剪切/复制是最后四个 XML 接口：它们共用
#       全局 xmlhttp 变量，两个请求并发时回调会读到对方的响应；结果码还要从
#       responseXML 里取。改为 JSON + fetch 后公共脚本里的原生 XHR 通道才可下线。
if grep -q 'text/xml' "$WEB/vhost/control/webftp.ctl.php"; then
  bad "文件管理器仍有接口返回 text/xml"
else
  ok "文件管理器接口全部返回 JSON"
fi
grep -Fq 'private function exitJson' "$WEB/vhost/control/webftp.ctl.php" \
  && ok "文件管理器统一走 JSON 输出" || bad "文件管理器缺少统一 JSON 输出"
if grep -q 'responseXML' "$WEB/vhost/view/default/webftp/utils.js"; then
  bad "文件管理器脚本仍在解析 XML 响应"
else
  ok "文件管理器脚本不再解析 XML 响应"
fi
has vhost/view/default/webftp/utils.js 'ep_post_json(' \
  && ok "压缩/解压与剪切/复制改用 fetch 提交" || bad "文件管理器仍用旧的 XHR 提交"
if grep -Eq 'XMLHttpRequest|ep_ajax_post|var xmlhttp' "$WEB/style/common.js"; then
  bad "公共脚本仍保留原生 XHR 通道"
else
  ok "公共脚本已移除原生 XHR 通道"
fi
has style/common.js 'function ep_post_json' \
  && has style/common.js 'function ep_post_go' \
  && has style/common.js 'function ep_serialize_fields' \
  && ok "公共脚本保留表单 POST 与 JSON POST 两条通道" || bad "公共脚本请求辅助函数缺失"

# 2.12) 站点文件管理页去掉 javascript: 伪协议：动作名与参数改放 data-*，由一次
#       事件委托分发；文件名不再拼进 URL（旧写法只做 JS 字符串转义，文件名里
#       出现双引号就会闭合 HTML 属性）。同时删除只为克隆「功能列表」浮层存在
#       的 art.dialog + mousemove 逻辑，以及行内 setbgcolor hover（主题已有
#       table.table tbody tr:hover）。
if grep -q 'javascript:' "$WEB/vhost/view/default/webftp/ls.html"; then
  bad "文件管理页仍使用 javascript: 伪协议"
else
  ok "文件管理页不再使用 javascript: 伪协议"
fi
has vhost/view/default/webftp/ls.html 'data-ep-call=' \
  && not_has vhost/view/default/webftp/ls.html "addEventListener('click'" \
  && ok "文件管理页行内操作走公共事件委托" || bad "文件管理页仍依赖内联 JS 调用"
not_has vhost/view/default/webftp/ls.html 'setbgcolor' \
  && not_has vhost/view/default/webftp/ls.html 'mousemove' \
  && not_has vhost/view/default/webftp/ls.html "id='panel'" \
  && ok "文件管理页移除了浮动功能面板与行内 hover" || bad "文件管理页仍保留浮动功能面板"
has vhost/view/default/webftp/ls.html 'ep-linklike' \
  && has style/ep-theme.css '.ep-linklike' \
  && ok "行内操作按钮有对应样式" || bad "行内操作按钮缺少样式"

# 2.13) 行内动作收敛到 /style/public.js 的 [data-ep-call] 委托：动作名写在
#       data-ep-call，参数按顺序写 data-ep-arg0…，都是数据属性而不是代码。
#       首批迁移站点端的白/黑名单与 GeoIP 开关、删除按钮。
grep -Fq "closest('[data-ep-call],[data-ep-post]')" "$WEB/style/public.js" \
  && grep -Fq "data-ep-arg" "$WEB/style/public.js" \
  && ok "公共脚本提供 data-ep-call 行内动作委托" || bad "公共脚本缺少行内动作委托"
for f in vhost/view/default/whitelist/addFrom.html vhost/view/default/banip/addFrom.html \
         vhost/view/default/geoip/form.html; do
  if grep -q 'javascript:' "$WEB/$f"; then
    bad "$f 仍使用 javascript: 伪协议"
  else
    has "$f" 'data-ep-call=' && ok "$f 开关/删除改为数据属性动作" || bad "$f 未接入数据属性动作"
  fi
done
has style/ep-theme.css '.ep-action' \
  && ok "以按钮承载的开关有重置样式" || bad "缺少 .ep-action 重置样式"

# 2.14) 模板必须至少有一个入口：没有入口的页面不报错，只会在升级中静默腐烂——
#       nodes/listnode.html 的「删除主机」指向根本不存在的 a=del，
#       vhostproduct/renew.html 等三页与 install/step1-2 也早已没有任何渲染点。
leftover=0
for f in admin/view/default/nodes/listnode.html \
         admin/view/default/install/step1.html admin/view/default/install/step2.html \
         admin/view/default/vhostproduct/renew.html \
         admin/view/default/vhostproduct/upgrade.html \
         admin/view/default/vhostproduct/productSellFrom.html \
         vhost/view/default/noframe.html; do
  if [[ -e "$WEB/$f" ]]; then
    bad "无引用模板回流: $f"
    leftover=$((leftover + 1))
  fi
done
[[ "$leftover" -eq 0 ]] && ok "无引用模板已清理"

if grep -rq "listnode\|productSellFrom\|install/step" \
    "$WEB/admin/control" "$WEB/vhost/control" "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null; then
  bad "仍存在指向已删除模板/动作的引用"
else
  ok "已删除模板无残留引用"
fi

# 2.15) 公共委托补齐确认与无 common.js 页面的兜底：health / filter / access 三页
#       原本把 confirm + epPost 整段塞进 javascript: URL，参数里出现引号就会
#       闭合属性；现在确认文案放 data-ep-confirm，提交走 data-ep-post，没有
#       ep_post_go 的页面退回 public.js 自带的 epPost。
grep -Fq "data-ep-confirm" "$WEB/style/public.js" \
  && grep -Fq "epPost(url)" "$WEB/style/public.js" \
  && ok "公共委托支持确认与 epPost 兜底" || bad "公共委托缺少确认或 epPost 兜底"
for f in admin/view/default/health/list.html admin/view/default/filter/filter.html \
         admin/view/default/access/ip.html; do
  if grep -q 'javascript:' "$WEB/$f"; then
    bad "$f 仍使用 javascript: 伪协议"
  else
    ok "$f 改用数据属性动作"
  fi
done
has admin/view/default/health/list.html 'data-ep-call="toggleTarget"' \
  && has admin/view/default/filter/filter.html 'data-ep-confirm=' \
  && has admin/view/default/access/ip.html 'data-ep-post=' \
  && ok "健康/过滤/IP 三页动作参数走数据属性" || bad "三页动作尚未全部迁移"

# 2.16) 辅服务器页的弹层表单原先把调用写进 action，按钮还带内联 onclick；
#       现在提交/关闭按钮都声明 data-ep-call，删除的确认走 data-ep-confirm，
#       页面里不再有伪协议与内联事件。
has admin/view/default/slave/pagelist.html "data-ep-call='slave_add'" \
  && has admin/view/default/slave/pagelist.html 'data-ep-confirm="确定要删除?"' \
  && not_has admin/view/default/slave/pagelist.html 'onclick=' \
  && ! grep -q 'javascript:' "$WEB/admin/view/default/slave/pagelist.html" \
  && ok "辅服务器页动作全部改为数据属性" || bad "辅服务器页仍有伪协议或内联事件"

# 2.17) 网站列表页与 DNS 凭据页的伪协议 / 内联事件：下拉框用 data-ep-change
#       （当前值作为最后一个参数），按钮用 data-ep-call，清空节流改 data-ep-post。
not_has admin/view/default/vhostproduct/listVhost.html 'javascript:' \
  && not_has admin/view/default/vhostproduct/listVhost.html 'onChange=' \
  && has admin/view/default/vhostproduct/listVhost.html 'data-ep-change="setStatus"' \
  && ok "网站列表页动作改为数据属性" || bad "网站列表页仍有伪协议或内联事件"
not_has admin/view/default/acmessl/dnsconfig.html 'javascript:' \
  && not_has admin/view/default/acmessl/dnsconfig.html 'onclick=' \
  && has admin/view/default/acmessl/dnsconfig.html 'data-ep-change="epShowProviderFields"' \
  && has admin/view/default/acmessl/dnsconfig.html 'data-ep-confirm="清空全部节流记录？"' \
  && ok "DNS 凭据页动作改为数据属性" || bad "DNS 凭据页仍有伪协议或内联事件"
has style/public.js "closest('\[data-ep-change\]')" \
  && ok "公共委托支持 data-ep-change" || bad "公共委托缺少 data-ep-change"

# 2.18) 站点端四个特性开关页（Web 防护 / HSTS / HTTP/3 / 参数过滤）的开关与
#       动作原来是 javascript: 伪协议，现改为 button + data-ep-call。
for f in vhost/view/default/webwaf/form.html vhost/view/default/hsts/form.html \
         vhost/view/default/http3/form.html vhost/view/default/antisql/antisqlfrom.html; do
  if grep -qE 'javascript:|onclick=' "$WEB/$f"; then
    bad "$f 仍有伪协议或内联事件"
  elif ! grep -q 'data-ep-call=' "$WEB/$f"; then
    bad "$f 未接入 data-ep-call"
  else
    ok "$f 动作改为数据属性"
  fi
done

# 2.19) 站点端 SSL / 域名 SSL / 伪静态 / 限速四页与后台域名服务器页同样清理完成。
for f in vhost/view/default/ssl.html vhost/view/default/domainSsl.html \
         vhost/view/default/rewrite/rewritefrom.html vhost/view/default/speed/speedfrom.html \
         admin/view/default/servers/pagelist.html; do
  if grep -qE 'javascript:|onclick=' "$WEB/$f"; then
    bad "$f 仍有伪协议或内联事件"
  elif ! grep -qE 'data-ep-call=|data-ep-post=' "$WEB/$f"; then
    bad "$f 未接入行内动作委托"
  else
    ok "$f 动作改为数据属性"
  fi
done

# 2.20) 域名绑定、CDN 禁 IP、防盗链、HTTP 认证四页同样迁移完毕：表单不再把
#       action 写成 javascript:，行内删除/修改改按钮，需要确认的走 data-ep-confirm。
for f in vhost/view/default/domain/show.html vhost/view/default/cdn/addFrom.html \
         vhost/view/default/protection/add.html vhost/view/default/httpauth/index.html; do
  if grep -qE 'javascript:|onclick=' "$WEB/$f"; then
    bad "$f 仍有伪协议或内联事件"
  elif ! grep -qE 'data-ep-call=|data-ep-post=' "$WEB/$f"; then
    bad "$f 未接入行内动作委托"
  else
    ok "$f 动作改为数据属性"
  fi
done
has vhost/view/default/httpauth/index.html 'data-ep-confirm="确定删除该用户？"' \
  && ok "HTTP 认证删除确认走数据属性" || bad "HTTP 认证删除仍内联确认"

# 2.21) 后台快捷操作面板（virtualhost）与面板证书页（security/ssl）：快捷按钮
#       由 <a onclick> 改为 <button data-ep-call>，弹层里的「开启/关闭」也不再拼
#       javascript:；.quick-action-btn 同时适配 <a> 与 <button>。
not_has admin/view/default/virtualhost/virtualhost.html 'onclick=' \
  && not_has admin/view/default/virtualhost/virtualhost.html 'javascript:' \
  && has admin/view/default/virtualhost/virtualhost.html 'data-ep-call="ep_htaccess_toggle"' \
  && ok "快捷操作面板动作改为数据属性" || bad "快捷操作面板仍有内联事件"
not_has admin/view/default/scripts/func.js 'javascript:' \
  && ok "弹层开关不再使用伪协议" || bad "弹层开关仍有伪协议"
not_has admin/view/default/security/ssl.html 'onclick=' \
  && has admin/view/default/security/ssl.html 'data-ep-call="showCert"' \
  && ok "面板证书页动作改为数据属性" || bad "面板证书页仍有内联事件"
if grep -A16 '^\.quick-action-btn {' "$WEB/style/ep-theme.css" | grep -q 'font: inherit'; then
  ok "quick-action-btn 适配 button 元素"
else
  bad "quick-action-btn 未适配 button"
fi

# 2.22) 备份两页：表单控件的 onclick 改 data-ep-change（当前值作为末参），
#       重置备份时间改 data-ep-post + data-ep-confirm，弹层关闭不再写 onclick。
for f in admin/view/default/backup/index.html admin/view/default/backup/remote.html; do
  if grep -qE 'javascript:|onclick=' "$WEB/$f"; then
    bad "$f 仍有伪协议或内联事件"
  elif ! grep -q 'data-ep-call=' "$WEB/$f"; then
    bad "$f 未接入行内动作委托"
  else
    ok "$f 动作改为数据属性"
  fi
done
has admin/view/default/backup/index.html 'data-ep-change="view_ftp"' \
  && has admin/view/default/backup/index.html 'data-ep-confirm="确认重置吗？这将导致备份时间重新计算"' \
  && ok "备份页表单控件与重置确认走数据属性" || bad "备份页仍有内联处理"
has style/public.js 'function ep_dialog_close' \
  && ok "弹层关闭提供公共函数" || bad "缺少弹层关闭公共函数"

# 2.23) 连接视图（connection.js）动态拼的表头排序与「禁止」链接原本是
#       javascript: 伪协议 / 内联 onclick 带 data-ip；改数据属性后由委托分发。
not_has vhost/view/default/js/connection.js 'javascript:' \
  && not_has vhost/view/default/js/connection.js 'onclick=' \
  && has vhost/view/default/js/connection.js 'data-ep-call="sortrq"' \
  && has vhost/view/default/js/connection.js 'data-ep-call="banip"' \
  && ok "连接视图动态链接改为数据属性" || bad "连接视图仍有伪协议或内联事件"
for f in vhost/view/default/cache/cachefrom.html vhost/view/default/antiupload/antiuploadfrom.html; do
  if grep -qE 'javascript:|onclick=' "$WEB/$f"; then
    bad "$f 仍有伪协议或内联事件"
  else
    ok "$f 动作改为数据属性"
  fi
done

# 2.24) 后台这批列表 / 详情页收尾：删除与重设操作走 data-ep-post + data-ep-confirm，
#       逐行动作走 data-ep-call + data-ep-arg*，状态下拉用 ep_form_submit 提交表单。
for f in admin/view/default/vhostproduct/showVhost.html \
         admin/view/default/vhostproduct/pageListProduct.html \
         admin/view/default/hostcdn/hostcdn.html \
         admin/view/default/dnsdomain/pagelist.html \
         admin/view/default/record/pagelist.html; do
  if grep -qE 'javascript:|onclick=' "$WEB/$f"; then
    bad "$f 仍有伪协议或内联事件"
  elif ! grep -qE 'data-ep-call=|data-ep-post=' "$WEB/$f"; then
    bad "$f 未接入行内动作委托"
  else
    ok "$f 动作改为数据属性"
  fi
done
has admin/view/default/vhostproduct/showVhost.html 'data-ep-change="ep_form_submit"' \
  && has style/public.js 'function ep_form_submit' \
  && ok "状态下拉改用公共表单提交" || bad "状态下拉仍内联提交"

# 2.25) 第二批页面收尾：线路、产品折叠、多节点、检测结果返回、面板协议切换、
#       同步视图帮助、产品展开、证书续签/删除、TXT 记录删除均改数据属性；
#       「返回上一页」与二次确认分别走 ep_back / ep_reauth_go 两个公共函数。
for f in admin/view/default/views/pagelist.html \
         admin/view/default/common/product.html \
         admin/view/default/manynode/pagelist.html \
         admin/view/default/product/product_check_result.html \
         admin/view/default/security/add.html \
         admin/view/default/func/syncvhost.html \
         admin/view/default/vhostproduct/sell.html \
         admin/view/default/acmessl/list.html \
         admin/view/default/acmessl/dns.html; do
  if grep -qE 'javascript:|onclick=' "$WEB/$f"; then
    bad "$f 仍有伪协议或内联事件"
  elif ! grep -qE 'data-ep-call=|data-ep-post=' "$WEB/$f"; then
    bad "$f 未接入行内动作委托"
  else
    ok "$f 动作改为数据属性"
  fi
done
has style/public.js 'function ep_back' \
  && has style/public.js 'function ep_reauth_go' \
  && ok "返回与二次确认提供公共函数" || bad "缺少返回/二次确认公共函数"

# 2.26) 收口：模板与页面脚本里不再出现 javascript: 伪协议。
#       例外只有 style/public.js 的一处守卫（识别并拦截遗留的 javascript: 链接），
#       所以这里只扫模板目录与 admin/vhost 的页面脚本。
leftover="$(grep -rn 'javascript:' "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null || true)"
if [[ -z "$leftover" ]]; then
  ok "模板与页面脚本已无 javascript: 伪协议"
else
  bad "仍有伪协议残留"
  printf '%s\n' "$leftover" | head -6
fi
has style/public.js "test(href)" \
  && ok "公共委托保留伪协议链接拦截" || bad "缺少伪协议链接拦截"

# 2.27) 收官：模板与页面脚本里不再有任何内联事件属性（onclick / onchange /
#       onsubmit / onblur…），全部改由 /style/public.js 的 click / change /
#       blur / submit 四类委托分发。只排除函数入参名 `typeof onchange` 这种非属性写法。
inline_evt="$(grep -rniE "\bon(click|change|submit|blur|focus|mouseover|mouseout|keyup|keydown|dblclick|input)[[:space:]]*=[[:space:]]*[\"']" \
  "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null | grep -v 'typeof onchange' || true)"
if [[ -z "$inline_evt" ]]; then
  ok "模板与页面脚本已无内联事件属性"
else
  bad "仍有内联事件属性残留"
  printf '%s\n' "$inline_evt" | head -6
fi
for fn in ep_keep_checked ep_reload ep_captcha_refresh ep_call_field ep_call_multi ep_submit_form; do
  has style/public.js "function $fn(" \
    && ok "公共脚本提供 $fn" || bad "公共脚本缺少 $fn"
done
has vhost/view/default/webftp/utils.js 'function ep_upload_ok(' \
  && ok "文件管理器上传前校验函数存在" || bad "上传前校验函数缺失"
has vhost/view/default/js/domain.js 'function proto_notice(' \
  && ok "回源协议提示函数存在" || bad "回源协议提示函数缺失"
has admin/view/default/acmessl/view.html 'btn = btn || this;' \
  && ok "证书复制按钮适配委托调用" || bad "证书复制按钮未适配委托调用"
has admin/view/default/vhostproduct/listVhost.html 'function set_pagecount(n)' \
  && has admin/control/vhost.ctl.php 'function setPageCount()' \
  && ok "每页行数选择器已接入后端" || bad "每页行数选择器仍是死控件"

# 2.28) 死链接总闸：模板里每个 ?c=X&a=Y 都必须在同一侧控制器里找到对应方法。
#       nodes/init.html 的 go_back() 曾指向不存在的 ?c=nodes&a=listNode，
#       点下去只会拿到空白页；这类断链静态扫描就能拦住。
missing_actions=0
for tree in admin vhost; do
  while IFS='|' read -r ctl_name act_name; do
    [[ -n "$ctl_name" && -n "$act_name" ]] || continue
    ctl_file="$WEB/$tree/control/$ctl_name.ctl.php"
    if [[ ! -f "$ctl_file" ]] || ! grep -qiE "function[[:space:]]+${act_name}[[:space:]]*\(" "$ctl_file"; then
      bad "模板引用了不存在的动作: ?c=$ctl_name&a=$act_name"
      missing_actions=$((missing_actions + 1))
    fi
  done < <(grep -rhoE "[?&]c=[A-Za-z_0-9]+&(amp;)?a=[A-Za-z_0-9]+" "$WEB/$tree/view" 2>/dev/null \
    | sed -E 's/^[?&]c=//; s/&(amp;)?a=/|/' | sort -u)
done
[[ "$missing_actions" -eq 0 ]] && ok "模板引用的控制器动作全部存在"

# PHP 控制器拼出来的 HTML 同样不允许 javascript: 伪协议
if grep -rnE "href=javascript:|action=javascript:|location='javascript:" \
    "$WEB/admin/control" "$WEB/vhost/control" 2>/dev/null | grep -q .; then
  bad "控制器仍输出 javascript: 伪协议"
else
  ok "控制器输出无 javascript: 伪协议"
fi
has admin/view/default/backup/restore.html 'data-ep-call="show_vhost"' \
  && ok "备份恢复页「恢复单个网站」改走公共委托" || bad "备份恢复页仍用伪协议链接"

# 2.29) 死函数总闸：页面脚本里定义的函数至少要有一处引用（模板、其它脚本或
#       控制器拼接的 JS 都算）。无入口的函数只会在升级中腐烂，还会掩盖真正的
#       入口缺失。
if command -v python3 >/dev/null 2>&1; then
  dead_fns="$(python3 - "$WEB" <<'PY'
import re, os, sys
web = sys.argv[1]
files = []
for base in ('admin/view', 'vhost/view', 'style'):
    for dp, dn, fn in os.walk(os.path.join(web, base)):
        for f in fn:
            if f.endswith(('.html', '.js')):
                files.append(os.path.join(dp, f))
texts = {p: open(p, encoding='utf-8', errors='replace').read() for p in files}
defs = {}
for p, t in texts.items():
    for m in re.finditer(r'^\s*function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(', t, re.M):
        defs.setdefault(m.group(1), []).append(os.path.relpath(p, web))
refs = '\n'.join(texts.values())
for base in ('admin/control', 'vhost/control'):
    for dp, dn, fn in os.walk(os.path.join(web, base)):
        for f in fn:
            if f.endswith(('.php', '.js', '.html')):
                refs += '\n' + open(os.path.join(dp, f), encoding='utf-8', errors='replace').read()
out = []
for name, ps in defs.items():
    if len(re.findall(r'\b' + re.escape(name) + r'\b', refs)) <= len(ps):
        out.append(name + ' <- ' + ps[0])
print('\n'.join(sorted(out)))
PY
)"
  if [[ -z "$dead_fns" ]]; then
    ok "页面脚本没有无人引用的死函数"
  else
    bad "存在无人引用的死函数"
    printf '%s\n' "$dead_fns" | head -6
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过死函数扫描\n'
fi

# 2.30) 模板双向门禁：
#       正向 —— 控制器 fetch/display 的模板必须真实存在（view/default 或 template_config）；
#       反向 —— view/default 下每个模板都必须被 include/fetch/display/extends 引用，
#       否则就是永远渲染不到的孤儿模板（升级中最容易腐烂的一类代码）。
if command -v python3 >/dev/null 2>&1; then
  tpl_issues="$(python3 - "$WEB" <<'PY'
import re, os, sys
web = sys.argv[1]
roots = [
    ('admin/control', ['admin/view/default', 'admin/template_config']),
    ('vhost/control', ['vhost/view/default']),
]
out = []
for ctl_dir, search in roots:
    refs = set()
    for dp, dn, fn in os.walk(os.path.join(web, ctl_dir)):
        for f in fn:
            if f.endswith('.php'):
                t = open(os.path.join(dp, f), encoding='utf-8', errors='replace').read()
                for m in re.finditer(r"""(?:fetch|display)\s*\(\s*['"]([^'"]+\.html)""", t):
                    refs.add(m.group(1))
    for r in sorted(refs):
        if not any(os.path.isfile(os.path.join(web, d, r)) for d in search):
            out.append('缺失模板: ' + r)
text = ''
for base in ('admin/view', 'vhost/view', 'admin/control', 'vhost/control'):
    for dp, dn, fn in os.walk(os.path.join(web, base)):
        for f in fn:
            if f.endswith(('.html', '.php')):
                text += '\n' + open(os.path.join(dp, f), encoding='utf-8', errors='replace').read()
pat = r"""(?:include\s+file\s*=\s*|fetch\s*\(\s*|display\s*\(\s*|extends\s*[:=]\s*)['"]"""
for view_dir in ('admin/view/default', 'vhost/view/default'):
    for dp, dn, fn in os.walk(os.path.join(web, view_dir)):
        for f in fn:
            if not f.endswith('.html'):
                continue
            name = os.path.relpath(os.path.join(dp, f), os.path.join(web, view_dir))
            base_name = os.path.basename(name)
            if re.search(pat + re.escape(name) + r"""['"]""", text):
                continue
            if re.search(pat + re.escape(base_name) + r"""['"]""", text):
                continue
            out.append('孤儿模板: ' + view_dir + '/' + name)
print('\n'.join(sorted(set(out))))
PY
)"
  if [[ -z "$tpl_issues" ]]; then
    ok "模板引用双向自洽（无缺失、无孤儿）"
  else
    bad "模板引用不一致"
    printf '%s\n' "$tpl_issues" | head -6
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过模板双向扫描\n'
fi

# 2.31) 语言包一致性：10 个包的键集必须完全相同（模板按 key 取值，缺 key 会原样
#       显示 key），模板/PHP 引用的 key 必须存在，包里的 key 必须有使用方
#       （page_* 由 ep_page_title('page_' . $c) 动态拼接，按前缀放行）。
if command -v python3 >/dev/null 2>&1; then
  lng_issues="$(python3 - "$WEB" <<'PY'
import re, os, glob, sys
web = sys.argv[1]
packs = {}
for p in sorted(glob.glob(os.path.join(web, 'framework/lng/*.lng.php'))):
    packs[os.path.basename(p)] = set(re.findall(r"'([a-z0-9_]+)'\s*=>", open(p, encoding='utf-8', errors='replace').read()))
out = []
if not packs:
    out.append('未找到语言包')
else:
    ref = 'en.lng.php' if 'en.lng.php' in packs else sorted(packs)[0]
    base = packs[ref]
    for name, ks in packs.items():
        diff = base.symmetric_difference(ks)
        if diff:
            out.append('%s 与 %s 键集不一致: %s' % (name, ref, ','.join(sorted(diff)[:6])))
    text = ''
    for d in ('admin/view', 'vhost/view', 'admin/control', 'vhost/control', 'framework'):
        for dp, dn, fn in os.walk(os.path.join(web, d)):
            if 'lng' in dp.split(os.sep):
                continue
            for f in fn:
                if f.endswith(('.php', '.html', '.js')):
                    text += '\n' + open(os.path.join(dp, f), encoding='utf-8', errors='replace').read()
    used = set(re.findall(r'\$lang\.([a-z0-9_]+)', text))
    used |= set(re.findall(r"""ep_t\(\s*['"]([a-z0-9_]+)['"]""", text))
    for k in sorted(used - base):
        out.append('模板/PHP 引用了不存在的 key: ' + k)
    for k in sorted(base - used):
        if k.startswith('page_'):
            continue
        out.append('语言包里有无人使用的 key: ' + k)
print('\n'.join(out))
PY
)"
  if [[ -z "$lng_issues" ]]; then
    ok "语言包键集一致且与模板引用对齐"
  else
    bad "语言包不一致"
    printf '%s\n' "$lng_issues" | head -6
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过语言包一致性扫描\n'
fi

# 2.32) 委托动作必须有定义：data-ep-call / change / submit / blur 指向的函数名必须
#       能在页面脚本或模板内联脚本里找到，否则分发器拿到 undefined 会直接 return，
#       点击看上去「没反应」且控制台无报错。
if command -v python3 >/dev/null 2>&1; then
  ep_missing="$(python3 - "$WEB" <<'PY'
import re, os, sys
web = sys.argv[1]
attrs = ('data-ep-call', 'data-ep-change', 'data-ep-submit', 'data-ep-blur')
refs = {}
defs = set()
for base in ('admin/view', 'vhost/view', 'style'):
    for dp, dn, fn in os.walk(os.path.join(web, base)):
        for f in fn:
            if not f.endswith(('.js', '.html')):
                continue
            p = os.path.join(dp, f)
            text = open(p, encoding='utf-8', errors='replace').read()
            defs |= set(re.findall(r'function\s+([A-Za-z_$][A-Za-z0-9_$]*)\s*\(', text))
            defs |= set(re.findall(r'window\.([A-Za-z_$][A-Za-z0-9_$]*)\s*=', text))
            for a in attrs:
                for m in re.finditer(a + r"""\s*=\s*["']([A-Za-z_$][A-Za-z0-9_$]*)["']""", text):
                    refs.setdefault(m.group(1), set()).add(p.replace(web + '/', ''))
for name in sorted(set(refs) - defs):
    print('%s <- %s' % (name, ', '.join(sorted(refs[name])[:2])))
PY
)"
  if [[ -z "$ep_missing" ]]; then
    ok "委托动作全部有定义"
  else
    bad "存在无定义的委托动作"
    printf '%s\n' "$ep_missing" | head -6
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过委托动作扫描\n'
fi

# 2.33) 委托属性名与取值合法：只允许分发器与 reauth.js 认识的属性名（防止批量
#       替换留下 data-ep-clik 这类拼写错误），且动作属性不允许空值。
unknown_ep="$(grep -rhoE 'data-ep-[a-z0-9-]+' "$WEB/admin/view" "$WEB/vhost/view" | sort -u \
  | grep -vE '^data-ep-(call|change|submit|blur|post|confirm|reauth|reauth-title|reauth-done|arg[0-9])$' || true)"
empty_ep="$(grep -rnE "data-ep-(call|change|submit|blur)=(\"\"|'')" "$WEB/admin/view" "$WEB/vhost/view" || true)"
if [[ -z "$unknown_ep" && -z "$empty_ep" ]]; then
  ok "委托属性名与取值合法"
else
  bad "委托属性名或取值异常"
  [[ -n "$unknown_ep" ]] && printf '%s\n' "$unknown_ep" | head -4
  [[ -n "$empty_ep" ]] && printf '%s\n' "$empty_ep" | head -4
fi

# 3) 主题静态化（可缓存）
has admin/view/default/common/head.html 'link rel="stylesheet" href="{{$ep_theme_url|escape}}"' \
  && ok "admin 主题走静态 link" || bad "admin 主题仍内联"
has vhost/view/default/common/head.html 'link rel="stylesheet" href="{{$ep_theme_url|escape}}"' \
  && ok "vhost 主题走静态 link" || bad "vhost 主题仍内联"
has framework/tpl.php 'ep_theme_url' && ok "tpl 注入主题版本 URL" || bad "tpl 未注入主题 URL"
has framework/tpl.php 'ep_asset_ver' && ok "tpl 注入静态资源版本号" || bad "tpl 未注入资源版本号"
has admin/view/default/common/head.html '?v={{$ep_asset_ver}}' && ok "admin 静态资源带版本号" || bad "admin 资源无版本号"
has vhost/view/default/common/head.html '?v={{$ep_asset_ver}}' && ok "vhost 静态资源带版本号" || bad "vhost 资源无版本号"
has admin/view/default/common/head.html "layout_type != 'login'" && ok "登录页跳过重型 JS" || bad "登录页仍加载重型 JS"
has admin/view/default/login.html 'data-lucide' && bad "登录按钮仍依赖图标库" || ok "登录按钮使用内联 SVG"

# 4) 主题单一来源 + Atelier 覆写存在
if [[ -f "$WEB/style/ep-theme.css" ]]; then
  ok "共享主题 style/ep-theme.css 存在"
else
  bad "缺少共享主题"
fi
if [[ ! -e "$WEB/admin/view/default/common/ep-theme.css" && ! -e "$WEB/vhost/view/default/common/ep-theme.css" ]]; then
  ok "admin / vhost 无重复主题副本"
else
  bad "仍存在重复主题副本"
fi
has style/ep-theme.css 'Atelier' && ok "Atelier 主题存在" || bad "缺少 Atelier 主题"
grep -q 'NextPanel Signature 2026' "$WEB/style/ep-theme.css" \
  && grep -q '^\.ep-lang-panel {' "$WEB/style/ep-theme.css" \
  && ok "Signature 视觉层与多语言样式已落地" || bad "缺少新版视觉层"

# 5) 登录页与图表
for f in admin/view/default/login.html vhost/view/default/login.html; do
  has "$f" 'login-hero' && ok "$f 含 hero" || bad "$f 缺 hero"
  has "$f" 'ep-brand-mark' && ok "$f 含品牌标记" || bad "$f 缺品牌标记"
done
has vhost/view/default/flow/index.html 'ep-chart.js' && ok "流量页使用轻量图表" || bad "流量页未切换"
has vhost/view/default/capability/capabilityfrom.html 'ep-chart.js' && ok "性能页使用轻量图表" || bad "性能页未切换"
# 图表健壮性 / 统计摘要
has style/js/ep-chart.js 'ep-chart-empty' && ok "图表提供空数据提示" || bad "图表空数据为空白坐标系"
has style/js/ep-chart.js 'pts.length === 1' && ok "单点数据可见" || bad "单点折线不可见"
has vhost/control/capability.ctl.php 'is_object($result)' && ok "性能采样对 Kangle 结果做对象兜底" || bad "性能采样可能致命 500"
has vhost/control/capability.ctl.php "'error' => 1" && ok "性能采样失败返回 JSON 标记" || bad "性能采样失败返回非 JSON"
has vhost/view/default/capability/capabilityfrom.html 'data.error' && ok "性能页跳过失败采样" || bad "性能页未处理失败采样"
has vhost/control/flow.ctl.php 'flow_total' && ok "流量控制器汇总合计" || bad "流量控制器未汇总"
has vhost/control/flow.ctl.php 'cache_rate' && ok "流量计算缓存命中率" || bad "流量未计算命中率"
has vhost/view/default/flow/index.html 'ep-chart-summary' && ok "流量页展示统计摘要" || bad "流量页缺统计摘要"
has vhost/view/default/flow/index.html 'flow-rate' && ok "流量页展示命中率" || bad "流量页缺命中率"
grep -q '^\.ep-chart-summary' "$WEB/style/ep-theme.css" && ok "主题定义统计摘要" || bad "主题缺统计摘要样式"
grep -q '^\.ep-chart-empty' "$WEB/style/ep-theme.css" && ok "主题定义图表空态" || bad "主题缺图表空态样式"
has vhost/view/default/capability/capabilityfrom.html 'ep-chart-grid' && ok "性能双图宽屏并排" || bad "性能双图未适配宽屏"
grep -q '^\.ep-chart-grid' "$WEB/style/ep-theme.css" && ok "主题定义双图栅格" || bad "主题缺双图栅格"
if grep -q -- '--color-bg-subtle' "$WEB/style/ep-theme.css"; then
  bad "引用未定义的主题变量 --color-bg-subtle"
else
  ok "图表摘要未引用未定义变量"
fi

if command -v node >/dev/null 2>&1; then
  if node --check "$WEB/style/js/ep-chart.js" >/dev/null 2>&1; then
    ok "ep-chart.js 语法通过"
  else
    bad "ep-chart.js 语法错误"
  fi
  node "$ROOT/tests/ui-chart.js" && ok "图表尺寸去重、隐藏补绘与销毁" || bad "图表渲染生命周期异常"
else
  printf '\033[1;33m[SKIP]\033[0m 无 node，跳过 JS 语法检查\n'
fi

# ── phpMyAdmin 开发资源裁剪 ──────────────────────────────
PMA="$ROOT/data/kangle/nodewww/dbadmin/mysql"
if [[ ! -d "$PMA/doc" && ! -d "$PMA/js/src" ]]; then
  ok "phpMyAdmin 已移除开发文档与 js 源码"
else
  bad "phpMyAdmin 仍含开发文档 / js 源码"
fi
if find "$PMA" -name '*.map' -print -quit 2>/dev/null | grep -q .; then
  bad "phpMyAdmin 仍含 source map"
else
  ok "phpMyAdmin 已移除 source map"
fi

# ── 主题组件补齐：模板长期使用但此前无样式的类 ──────────
for c in '\.table-toolbar' '\.toolbar-left' '\.toolbar-right' '\.form-hint' \
         '\.ep-empty-title' '\.ep-muted' '\.text-success' '\.text-danger' \
         '\.btn-primary' '\.skeleton' '\.modal-overlay' '\.modal-content' \
         '\.modal-header' '\.modal-body' '\.modal-footer'; do
  grep -q "^${c}" "$WEB/style/ep-theme.css" \
    && ok "主题已定义 ${c#\\}" || bad "主题缺少样式 ${c#\\}"
done
if grep -rEn --include='*.html' --include='*.js' -- \
     '--color-(primary|bg-card|bg-base|bg-hover|green)\b' \
     "$WEB/admin/view" "$WEB/vhost/view" >/dev/null 2>&1; then
  bad "模板仍引用未定义的主题变量"
else
  ok "模板颜色变量全部有定义"
fi
has admin/view/default/host/index.html '<span class="track"></span>' \
  && ok "主机安全开关使用主题 track 结构" || bad "开关滑块类名不匹配主题"
has admin/view/default/common/head.html "dispatchEvent(new Event('change'" \
  && ok "开关点击补发 change 事件" || bad "开关点击不触发 change"
has vhost/view/default/httpauth/index.html 'class="modal-overlay" id="changePassword"' \
  && ok "HTTP 认证改密弹层使用统一组件" || bad "HTTP 认证改密弹层仍未接入主题"

# 深色模式：语义色文字必须可读，原生控件跟随主题明暗
for t in success danger warning info; do
  grep -q "^  --color-${t}-text:" "$WEB/style/ep-theme.css" \
    && ok "语义文字色 --color-${t}-text 已定义" || bad "缺少 --color-${t}-text"
done
grep -q 'color-scheme: dark' "$WEB/style/ep-theme.css" \
  && ok "原生控件跟随深色主题" || bad "深色模式未声明 color-scheme"
if grep -q 'color: oklch(35% 0.12 145)' "$WEB/style/ep-theme.css"; then
  bad "徽标仍硬编码深色文字（暗色下不可读）"
else
  ok "徽标 / 提示文字使用主题语义色"
fi
has admin/view/default/common/reauth.js 'var(--color-bg-elevated,#fff)' \
  && ok "二次确认弹层适配深色主题" || bad "二次确认弹层仍硬编码白底"
has admin/view/default/slave/pagelist.html "art.dialog({id:'slave_add'" \
  && not_has admin/view/default/slave/pagelist.html "class='piao_slave'" \
  && ok "辅节点新增弹层改用统一组件" || bad "辅节点新增仍是自绘固定浮层"
has admin/view/default/scripts/func.js 'epdlg-list' \
  && grep -q '^\.epdlg-list' "$WEB/style/ep-theme.css" \
  && ok "旧版对话框列表样式已收敛到主题" || bad "旧版对话框列表仍无样式"
not_has admin/view/default/vhostproduct/listVhost.html '\.show_msg' \
  && ok "网站列表移除旧消息浮层" || bad "网站列表仍有旧消息浮层"
not_has admin/view/default/virtualhost/virtualhost.html '\.piao_msg' \
  && ok "虚拟主机页移除旧消息浮层" || bad "虚拟主机页仍有旧消息浮层"
not_has admin/view/default/scripts/vhost.js 'font color="#fff"' \
  && ok "批量操作错误提示使用语义色" || bad "批量操作错误提示在浅色主题下不可见"

# 表格 / 移动端 / 第三方弹层
grep -q '^\.ep-table-responsive > table\.table {' "$WEB/style/ep-theme.css" \
  && ok "响应式表格样式只作用于主表" || bad "嵌套表格会被强制撑宽"
grep -q 'min-width: 0 !important' "$WEB/style/ep-theme.css" \
  && ok "移动端表单控件自适应宽度" || bad "移动端固定宽度输入框会溢出"
has admin/view/default/login_error.html 'class="login-form-wrap"' \
  && ok "登录失败页复用完整登录布局" || bad "登录失败页仍是半宽空布局"
has admin/view/default/login.html 'autocomplete="username"' \
  && ok "登录表单支持浏览器自动填充" || bad "登录表单缺少 autocomplete"
grep -q '^\.epdlg {' "$WEB/style/ep-theme.css" \
  && grep -q '^\.epdlg::backdrop' "$WEB/style/ep-theme.css" \
  && not_has style/ep-theme.css '.aui_' \
  && ok "弹层样式走原生 dialog 且无旧皮肤残留" || bad "弹层仍是第三方皮肤或缺少原生 dialog 样式"
grep -q '^\.zip {' "$WEB/style/ep-theme.css" \
  && bad "备份恢复仍需自绘浮层样式" || ok "备份恢复浮层已收敛到统一弹层"
has admin/view/default/backup/restore.html "art.dialog({id:'restore_vhost'" \
  && not_has admin/view/default/backup/restore.html "id='zip'" \
  && ok "单站恢复选择改用统一弹层" || bad "单站恢复仍是自绘浮层"
has admin/view/default/backup/index.html "art.dialog({" \
  && not_has admin/view/default/backup/index.html 'xsnazzy' \
  && not_has admin/view/default/backup/remote.html 'xsnazzy' \
  && ok "备份结果改用弹层反馈" || bad "备份结果仍写进隐藏块"
has style/dialog.js 'Dialog.prototype.follow' \
  && has admin/view/default/scripts/func.js 'dlog.follow(' \
  && ok "弹层支持 follow 定位（快捷操作挂载点）" || bad "快捷操作调用的 follow 未实现"
grep -q '\.piao_' "$WEB/style/ep-theme.css" \
  && bad "旧 piao 布局类仍在主题中" || ok "旧 piao 布局类已清除"
has admin/view/default/admincron/list.html 'class="modal-overlay" id="logModal"' \
  && ok "任务日志弹层使用统一组件" || bad "任务日志弹层仍是内联浮层"
has admin/view/default/admincron/list.html "e.key === 'Escape'" \
  && ok "任务日志弹层支持 Esc 关闭" || bad "任务日志弹层无法用 Esc 关闭"
grep -q ':focus-visible' "$WEB/style/ep-theme.css" \
  && ok "键盘焦点可见" || bad "缺少 :focus-visible 焦点样式"
grep -q 'epSkeleton' "$WEB/style/ep-theme.css" \
  && grep -q 'prefers-reduced-motion' "$WEB/style/ep-theme.css" \
  && ok "骨架屏适配减少动效" || bad "骨架屏未适配 reduced-motion"

# 聚合首页 / 快捷操作样式收敛到主题，页面不再内联重复定义
for c in '\.ep-dash-grid' '\.ep-status-list' '\.quick-action-grid' '\.quick-action-btn' '\.ep-section-title'; do
  grep -q "^${c}" "$WEB/style/ep-theme.css" \
    && ok "主题已定义 ${c#\\}" || bad "主题缺少样式 ${c#\\}"
done
grep -q '^\.quick-action-btn' "$WEB/admin/view/default/virtualhost/virtualhost.html" \
  && bad "虚拟主机页仍内联 quick-action 样式" || ok "快捷操作样式已收敛到主题"

# 用户端大卡片：深色模式可读，样式收敛主题
grep -q '^\.ep-big-card' "$WEB/style/ep-theme.css" \
  && ok "主题已定义用户端大卡片" || bad "主题缺少 ep-big-card"
grep -q 'background: #fff' "$WEB/vhost/view/default/kfinfo.html" \
  && bad "用户首页仍硬编码白色卡片" || ok "用户首页卡片使用主题变量"
grep -q '<style>' "$WEB/vhost/view/default/kfinfo.html" \
  && bad "用户首页仍有内联样式块" || ok "用户首页样式已收敛"
# 文件编辑弹层深色模式可读
grep -q 'background:#fff' "$WEB/admin/view/default/filemanager/ls.html" \
  && bad "文件编辑弹层仍硬编码白色背景" || ok "文件编辑弹层适配深色模式"

# ── 用户端功能入口 / 带宽限制 ──────────────────────────
if grep -q "/admin/?c=acmessl" "$WEB/vhost/view/default/kfinfo.html"; then
  bad "用户首页仍跳转管理端 ACME（需管理员登录）"
else
  ok "用户首页无跨角色死链"
fi
has vhost/view/default/speed/speedfrom.html "placeholder='留空表示全站'" \
  && ok "带宽目录使用占位提示" || bad "带宽目录仍用默认值伪造输入"
not_has vhost/view/default/speed/speedfrom.html "value='可为空'" \
  && ok "带宽目录不再写入伪值" || bad "带宽目录仍可能提交「可为空」"
has vhost/view/default/js/speed.js 'data: { mode: mode, limit: limit, path: path }' \
  && ok "带宽提交由 jQuery 编码参数" || bad "带宽参数仍手工拼接"
has vhost/view/default/js/speed.js 'parseInt(limit, 10) <= 0' \
  && ok "带宽值前端拒绝非正数" || bad "带宽值前端未校验正数"
has vhost/control/speed.ctl.php '$limit <= 0' \
  && ok "带宽值服务端拒绝 0 与负数" || bad "带宽值服务端仍允许 0"

# 同步提示：后端 sync 已为空实现，弹窗必须已移除（否则每次保存残留模态框）
if grep -q "show_sync_msg" "$WEB/style/public.js"; then
  bad "保存后仍会弹出不会关闭的同步弹窗"
else
  ok "同步弹窗已移除"
fi
has style/public.js 'function show_sync' && ok "show_sync 调用点保持兼容" || bad "show_sync 被误删"

# ── 移动端侧栏无障碍 ────────────────────────────────────
has admin/view/default/common/head.html 'aria-expanded' \
  && ok "菜单按钮同步 aria-expanded" || bad "菜单按钮缺少 aria-expanded"
has admin/view/default/common/head.html "e.key === 'Escape'" \
  && ok "Esc 可关闭移动端侧栏" || bad "移动端侧栏无法用 Esc 关闭"
# 用户端与管理端保持一致：同样的开关按钮无障碍与 Esc 关闭
has vhost/view/default/common/head.html 'aria-expanded' \
  && ok "用户端菜单按钮同步 aria-expanded" || bad "用户端菜单按钮缺少 aria-expanded"
has vhost/view/default/common/head.html 'aria-controls="epSidebar"' \
  && ok "用户端菜单按钮关联侧栏" || bad "用户端菜单按钮缺少 aria-controls"
has vhost/view/default/common/head.html "e.key === 'Escape'" \
  && ok "用户端 Esc 可关闭侧栏" || bad "用户端侧栏无法用 Esc 关闭"
# 页面不得重复定义 head.html 已提供的 #script 容器
not_has vhost/view/default/speed/speedfrom.html "id='script'" \
  && ok "带宽页未重复定义 #script" || bad "带宽页重复定义 #script"
# 伪静态编辑表单应提交到 rewrites 控制器（多一个 s），否则回车提交会 404
has vhost/view/default/rewrite.html "c=rewrites&a=edit" \
  && ok "伪静态表单指向 rewrites 控制器" || bad "伪静态表单提交地址错误"
# 仪表盘：Kangle 控制台不可达时不得对 false 调用 ->get()（会致命 500）
not_has admin/view/default/main.html '->get(' \
  && ok "管理首页模板不再直接调用对象方法" || bad "管理首页模板仍调用 ->get()"
has admin/control/index.ctl.php 'method_exists($info' \
  && ok "管理首页对 Kangle 信息做对象兜底" || bad "管理首页未兜底 Kangle 信息"
has vhost/control/index.ctl.php 'method_exists($info' \
  && ok "用户首页对 Kangle 信息做对象兜底" || bad "用户首页未兜底 Kangle 信息"

# 内联 <script> 是 raw text，&amp; 不会被浏览器解码：URL 里出现即失效
not_has vhost/view/default/changePassword.html '&amp;' \
  && ok "改密页面脚本无 HTML 实体" || bad "改密页面脚本含 &amp;（请求会失效）"
has vhost/view/default/changePassword.html 'c=session&a=changePassword' \
  && ok "改密使用 POST 且地址正确" || bad "改密请求地址/方法异常"
not_has admin/view/default/acmessl/list.html '&amp;a=renew' \
  && ok "ACME 续签 URL 未被 HTML 转义" || bad "ACME 续签 URL 含 &amp;（续签静默失败）"
# 两套 kpanel.html 跳转页从来没有控制器渲染（纯布局孤儿），已随本轮清理删除；
# 跳转由 index 控制器直接 header('Location') 完成。
if [[ -e "$WEB/admin/view/default/kpanel.html" || -e "$WEB/vhost/view/default/kpanel.html" ]]; then
  bad "孤儿 kpanel 跳转页回流"
else
  ok "孤儿 kpanel 跳转页已清理"
fi

# 旧版脚本动态渲染的弹层表单必须落到主题两列表单，不能是浏览器默认样式
has admin/view/default/scripts/server.js "class='ep-form'" \
  && grep -q '^\.epdlg \.form-group' "$WEB/style/ep-theme.css" \
  && ok "服务器弹层表单已纳入主题样式" || bad "服务器弹层表单无样式"
# checkSlave 的 msg 来自辅助 DNS 节点的 XML error。节点文本即使经 JSON 传输，
# 拼进 title 属性再 .html() 仍可闭合属性并插入元素；必须用 DOM 属性/文本 API。
_dns_status_tpl="$WEB/admin/view/default/servers/pagelist.html"
if grep -Fq "var badge = \$('<span>')" "$_dns_status_tpl" \
    && grep -Fq ".text('状态')" "$_dns_status_tpl" \
    && grep -Fq '.empty().append(badge)' "$_dns_status_tpl" \
    && grep -F ".attr('title', String(" "$_dns_status_tpl" >/dev/null \
    && ! grep -Fq '.html(img)' "$_dns_status_tpl" \
    && ! grep -Fq 'var msg = ""' "$_dns_status_tpl" \
    && ! grep -Fq 'img +=' "$_dns_status_tpl"; then
  ok "辅助 DNS 状态错误经 DOM 文本/属性 API 渲染"
else
  bad "辅助 DNS 状态错误仍拼 HTML（恶意节点可触发 DOM XSS）"
fi
has vhost/view/default/js/connection.js 'class="ep-table"' \
  && ok "连接信息表格使用统一表格样式" || bad "连接信息表格仍是旧 table 样式"
has vhost/view/default/shell.html 'ep-status-info' \
  && ok "命令执行状态点使用主题修饰类" || bad "命令执行状态点类名无效"

# ── Apple HIG 精修层：对比度 / 触控 / 系统偏好 / 材质 ──
grep -q -- '--color-font-muted: oklch(50%' "$WEB/style/ep-theme.css" \
  && grep -q -- '--color-font-muted: oklch(70%' "$WEB/style/ep-theme.css" \
  && ok "辅助文字达到 4.5:1 对比度" || bad "辅助文字对比度不足"
grep -q -- '--color-border-strong:' "$WEB/style/ep-theme.css" \
  && ok "表单控件边界可辨识" || bad "表单边界仍过浅"
grep -q 'font-variant-numeric: tabular-nums' "$WEB/style/ep-theme.css" \
  && ok "表格与统计数字等宽对齐" || bad "数据列数字未对齐"
grep -q 'prefers-reduced-transparency: reduce' "$WEB/style/ep-theme.css" \
  && ok "遵循减少透明度偏好" || bad "未适配减少透明度偏好"
grep -q 'prefers-contrast: more' "$WEB/style/ep-theme.css" \
  && ok "遵循提高对比度偏好" || bad "未适配提高对比度偏好"
grep -q 'pointer: coarse' "$WEB/style/ep-theme.css" \
  && grep -q 'min-height: 44px' "$WEB/style/ep-theme.css" \
  && ok "触控设备控件达到 44pt" || bad "触控目标过小"
grep -q '@supports not ((backdrop-filter' "$WEB/style/ep-theme.css" \
  && ok "毛玻璃有实色降级" || bad "毛玻璃无降级方案"
if grep -q '%236b7280' "$WEB/style/ep-theme.css"; then
  bad "下拉箭头仍硬编码灰色"
else
  ok "下拉箭头跟随主题语义色"
fi
grep -q ':user-invalid' "$WEB/style/ep-theme.css" \
  && ok "表单校验只在输入后提示" || bad "缺少表单校验样式"
grep -q 'text-wrap: balance' "$WEB/style/ep-theme.css" \
  && ok "标题排版避免孤字" || bad "缺少标题排版优化"

# ── Apple Design System v2：外壳材质 / 大标题 / 组件统一 ──
grep -q -- '--sidebar-bg' "$WEB/style/ep-theme.css" \
  && grep -q 'backdrop-filter: saturate(180%) blur(24px)' "$WEB/style/ep-theme.css" \
  && ok "侧栏与顶栏采用统一的半透明材质" || bad "外壳材质未统一"
grep -q '^\.ep-page-header {' "$WEB/style/ep-theme.css" \
  && grep -q 'ep-page-header' "$WEB/admin/view/default/main.html" \
  && ok "页面大标题层级已定义并在仪表盘落地" || bad "缺少页面大标题层级"
grep -q -- '--sidebar-active-bg' "$WEB/style/ep-theme.css" \
  && grep -q -- '--sidebar-active-text' "$WEB/style/ep-theme.css" \
  && ok "侧栏选中态使用语义化胶囊令牌" || bad "侧栏选中态未令牌化"
grep -q '^\.login-card {' "$WEB/style/ep-theme.css" \
  && grep -q 'border-radius: 24px' "$WEB/style/ep-theme.css" \
  && ok "登录卡升级为玻璃材质" || bad "登录卡未升级"
grep -q 'prefers-reduced-transparency: reduce' "$WEB/style/ep-theme.css" \
  && grep -q '^  \.ep-sidebar,$' "$WEB/style/ep-theme.css" \
  && ok "侧栏玻璃支持减少透明度降级" || bad "侧栏玻璃无降级"

# ── 全站统一大标题：路由标题兜底 + 共享外壳落地 ──
grep -q 'function ep_page_title' "$WEB/framework/runtime.php" \
  && grep -q "'page_webwaf'" "$WEB/framework/lng/en.lng.php" \
  && ok "路由标题兜底覆盖全部控制器" || bad "缺少路由标题兜底"
grep -q 'ep-page-head-wrap' "$WEB/admin/view/default/common/head.html" \
  && grep -q 'ep-page-head-wrap' "$WEB/vhost/view/default/common/head.html" \
  && grep -q '{{$ep_page_title|escape}}' "$WEB/admin/view/default/common/head.html" \
  && ok "管理端与用户端外壳统一输出大标题" || bad "外壳未统一大标题"
grep -q '^\.ep-page-head-wrap {' "$WEB/style/ep-theme.css" \
  && grep -q 'padding: 24px 28px 28px' "$WEB/style/ep-theme.css" \
  && ok "大标题容器与内容区对齐" || bad "大标题容器未对齐内容区"

# ── 交互层：提交反馈 / 弹层焦点 / 轻提示 / 窄屏头部 ──
has style/public.js 'function epToast' \
  && ok "公共脚本提供轻提示" || bad "缺少轻提示能力"
has style/public.js 'data-ep-busy' \
  && ok "表单具备防重复提交标记" || bad "表单会重复提交"
has style/public.js 'activeSubmitButton' \
  && ok "多提交按钮只标记实际触发者" || bad "多提交按钮反馈标记错误"
has style/public.js 'ep-modal-open' \
  && ok "弹层打开时锁定背景滚动" || bad "弹层背景仍可滚动"
has style/public.js '数据表格，可左右滚动查看' \
  && ok "可滚动表格具备键盘可达语义" || bad "宽表无法键盘横向滚动"
has style/public.js 'ajaxError' \
  && ok "AJAX 网络/5xx 失败有兜底提示" || bad "AJAX 失败仍静默"
grep -q '^\.ep-toast-host {' "$WEB/style/ep-theme.css" \
  && ok "主题定义轻提示容器" || bad "主题缺少轻提示样式"
grep -q '^\.btn\.is-loading::after,' "$WEB/style/ep-theme.css" \
  && ok "提交中按钮显示旋转指示" || bad "提交中按钮无视觉反馈"
grep -q '^body\.ep-modal-open {' "$WEB/style/ep-theme.css" \
  && ok "主题定义弹层背景锁定" || bad "主题缺少背景锁定"
grep -q '^\.ep-switch > input\[type="checkbox"\] {' "$WEB/style/ep-theme.css" \
  && ok "开关隐藏原生 checkbox 但保留键盘操作" || bad "开关重复渲染原生 checkbox"
has style/public.js '跳到主要内容' \
  && ok "键盘可跳过导航直达主内容" || bad "缺少跳转主内容入口"
has style/public.js "setAttribute('role', 'main')" \
  && ok "内容区具备 main 地标" || bad "内容区缺少 main 地标"
grep -q '^\.ep-skip-link {' "$WEB/style/ep-theme.css" \
  && ok "跳转链接样式仅在聚焦时出现" || bad "主题缺少跳转链接样式"
grep -q 'format-detection' "$WEB/admin/view/default/common/head.html" \
  && grep -q 'format-detection' "$WEB/vhost/view/default/common/head.html" \
  && ok "移动端不再把 IP / 端口识别为电话号码" || bad "移动端数字串会被误识别"
has style/public.js 'is-scrollable' \
  && grep -q '\.ep-table-responsive\.is-scrollable > table > thead > tr > th:first-child' "$WEB/style/ep-theme.css" \
  && ok "宽表横向滚动时冻结首列" || bad "宽表首列未冻结"
has admin/view/default/common/reauth.js 'epSyncModalLock' \
  && has style/public.js 'window.epSyncModalLock = syncModalLock' \
  && ok "二次确认弹层共用背景锁定" || bad "二次确认弹层未锁定背景"
has admin/view/default/common/reauth.js "event.key === 'Tab'" \
  && ok "二次确认弹层焦点锁定在层内" || bad "二次确认弹层焦点会逃逸"
has style/public.js 'aria-invalid' \
  && grep -q '^:is(input, select, textarea)\.is-invalid {' "$WEB/style/ep-theme.css" \
  && ok "原生校验同步 aria-invalid 并标红" || bad "原生校验无读屏提示"
grep -q '^:is(input, select, textarea)\.is-invalid:focus {' "$WEB/style/ep-theme.css" \
  && ok "失效字段聚焦有语义提示" || bad "失效字段缺少聚焦提示"
grep -q '28.2 平板改用抽屉' "$WEB/style/ep-theme.css" \
  && grep -q 'window.innerWidth > 1024' "$WEB/admin/view/default/common/head.html" \
  && ok "平板宽度改用抽屉导航" || bad "平板仍被固定侧栏挤压"
grep -q '100dvh' "$WEB/style/ep-theme.css" \
  && ok "动态视口高度适配移动端地址栏" || bad "移动端视口未使用 dvh"
grep -q 'scrollbar-gutter: stable' "$WEB/style/ep-theme.css" \
  && ok "滚动条占位避免弹层开关跳动" || bad "弹层开关会引发布局跳动"
grep -q 'label.ep-switch,' "$WEB/style/ep-theme.css" \
  && grep -q 'user-select: none' "$WEB/style/ep-theme.css" \
  && ok "触控控件具备原生按压手感" || bad "触控控件仍有高亮/选中干扰"
grep -q 'apple-mobile-web-app-capable' "$WEB/admin/view/default/common/head.html" \
  && grep -q 'apple-mobile-web-app-capable' "$WEB/vhost/view/default/common/head.html" \
  && ok "可添加到主屏幕并以独立窗口运行" || bad "缺少主屏幕应用声明"
has style/public.js 'startProgress' \
  && grep -q '^\.ep-progress {' "$WEB/style/ep-theme.css" \
  && ok "同源整页跳转有顶部进度反馈" || bad "页面跳转无即时反馈"
has style/public.js 'window.innerWidth <= 1024' \
  && ok "平板抽屉展开后 Tab 焦点锁在抽屉内" || bad "平板抽屉焦点会落到遮罩后"
if grep -rq "target=['\"]main['\"]" "$WEB/admin/view/default" "$WEB/vhost/view/default"; then
  bad "仍有旧 iframe 的 target=main 链接"
else
  ok "旧 iframe 导航已清理，链接在当前页打开"
fi
grep -q '28.7 横屏安全区' "$WEB/style/ep-theme.css" \
  && grep -q 'padding-left: max(28px, env(safe-area-inset-left))' "$WEB/style/ep-theme.css" \
  && ok "横屏刘海不遮挡正文与侧栏" || bad "横屏内容仍可能被刘海遮挡"
grep -q '收起时移出无障碍树' "$WEB/style/ep-theme.css" \
  && ok "收起抽屉离开无障碍树" || bad "收起抽屉仍可被 Tab 聚焦"
grep -q 'min-width: 520px) and (max-width: 768px)' "$WEB/style/ep-theme.css" \
  && ok "平板统计卡使用两列布局" || bad "平板统计卡仍被压成单列"
grep -q 'max-height: 520px' "$WEB/style/ep-theme.css" \
  && ok "横屏手机登录页优先展示表单" || bad "横屏登录页首屏看不到表单"
has style/common.js 'function ep_id(id)' \
  && not_has style/common.js 'function $(id)' \
  && ok "common.js 不再覆盖 jQuery 的 \$" || bad "common.js 仍会覆盖全局 \$"
not_has style/common.js 'ActiveXObject' \
  && not_has style/common.js 'document.all' \
  && ok "common.js 已移除 IE / ActiveX 分支" || bad "common.js 仍保留 IE 分支"
not_has vhost/view/default/js/connection.js 'document.all' \
  && not_has vhost/view/default/js/connection.js 'document.layers' \
  && ok "connection.js 已移除旧浏览器分支" || bad "connection.js 仍有旧浏览器分支"
has vhost/view/default/webftp/utils.js 'encodeURIComponent' \
  && not_has vhost/view/default/webftp/utils.js 'escape(' \
  && ok "文件路径按 UTF-8 编码，中文文件名可用" || bad "仍使用已废弃的 escape()"
if grep -rq "language=['\"]javascript['\"]" "$WEB/admin/view/default" "$WEB/vhost/view/default"; then
  bad "模板仍残留 language=javascript"
else
  ok "模板已清理 language=javascript 旧属性"
fi
grep -q '\.ep-header-actions .theme-label' "$WEB/style/ep-theme.css" \
  && grep -q '\.ep-header-actions > a\.btn-secondary' "$WEB/style/ep-theme.css" \
  && ok "窄屏保留主题切换、收起重复入口" || bad "窄屏主题切换被一并隐藏"
for f in admin/view/default/common/head.html vhost/view/default/common/head.html; do
  has "$f" 'ep-sidebar-open' \
    && ok "$f 抽屉展开锁定背景滚动" || bad "$f 抽屉打开后背景仍会滚动"
done
grep -q 'body\.ep-sidebar-open' "$WEB/style/ep-theme.css" \
  && ok "主题定义移动端抽屉背景锁定" || bad "主题缺少抽屉背景锁定"
# 登录页也需要提交反馈：public.js 必须在登录分支之前加载
for f in admin/view/default/common/head.html vhost/view/default/common/head.html; do
  if awk "/public\.js/{p=NR} /layout_type != 'login'/{l=NR} END{exit !(p && l && p<l)}" "$WEB/$f"; then
    ok "$f 登录页也加载轻量交互脚本"
  else
    bad "$f 登录页缺少交互脚本"
  fi
done

# ── XSS 收口：用户/访客可控数据输出必须转义 ─────────────────
hasf() { grep -Fq -- "$2" "$WEB/$1"; }
hasf vhost/view/default/cron/index.html '{{$cron.cmd|escape}}' \
  && ok "计划任务命令输出已转义" || bad "计划任务命令仍原样输出"
hasf vhost/view/default/anticc/anticcfrom.html '{{$whiteurl|escape}}' \
  && ok "防 CC 白名单 URL 已转义" || bad "防 CC 白名单 URL 仍原样输出"
hasf vhost/view/default/anticc/anticcfrom.html '{{$whiteip|escape}}' \
  && ok "防 CC 白名单 IP 已转义" || bad "防 CC 白名单 IP 仍原样输出"
hasf vhost/view/default/anticc/anticcfrom.html '{{$whiteext|escape}}' \
  && ok "防 CC 白名单后缀已转义" || bad "防 CC 白名单后缀仍原样输出"
hasf admin/view/default/filter/filter.html '{{$key|escape}}' \
  && ok "内容过滤关键词输出已转义" || bad "内容过滤关键词仍原样输出"
hasf admin/view/default/servers/tools.html '{{$dig|escape}}' \
  && ok "dig 调试输出已转义" || bad "dig 调试输出仍原样输出"
hasf admin/view/default/backup/restore.html "\$dir|escape:'javascript'" \
  && ok "备份目录写入 JS 前已转义" || bad "备份目录仍直接拼进 JS 字符串"
hasf admin/view/default/backup/restore.html '{{$listdir[$i]|escape}}' \
  && ok "备份文件名输出已转义" || bad "备份文件名仍原样输出"
hasf admin/view/default/security/ssl.html '{{$crt|escape}}' \
  && ok "SSL 证书文本域已转义" || bad "SSL 证书文本域仍原样输出"
hasf admin/view/default/security/ssl.html '{{$key|escape}}' \
  && ok "SSL 私钥文本域已转义" || bad "SSL 私钥文本域仍原样输出"
hasf admin/view/default/acmessl/view.html '{{$certificate|escape}}' \
  && ok "ACME 证书详情已转义" || bad "ACME 证书详情仍原样输出"
hasf vhost/view/default/domainSsl.html '{{$certificate_key|escape}}' \
  && ok "域名 SSL 私钥文本域已转义" || bad "域名 SSL 私钥文本域仍原样输出"
hasf admin/view/default/common/product.html 'data-ep-call="change_module" data-ep-arg0="{{$module|escape}}"' \
  && not_has admin/view/default/common/product.html 'onClick=' \
  && ok "产品模块名改为数据属性并做 HTML 转义" || bad "产品模块名仍拼进内联事件"
hasf admin/view/default/vhostproduct/addProduct.html "\$error|escape:'javascript'" \
  && ok "新增产品错误写入 JS 前已转义" || bad "新增产品错误仍直接拼进 JS"
hasf vhost/view/default/rewrite.html '{{$content|escape}}' \
  && ok "伪静态规则内容输出已转义" || bad "伪静态规则内容仍原样输出"
hasf vhost/view/default/rewrite.html '{{$row|escape}}' \
  && ok "伪静态规则列表输出已转义" || bad "伪静态规则列表仍原样输出"
hasf vhost/view/default/hsts/form.html '{{$current_value|escape}}' \
  && ok "HSTS 当前头值输出已转义" || bad "HSTS 当前头值仍原样输出"
hasf vhost/view/default/domain/add.html '{{$default_subdir|escape}}' \
  && ok "域名绑定目录回显已转义" || bad "域名绑定目录回显仍原样输出"
# 节点安全码由「回显已转义」升级为「不回显存储值」：value 置空 + 留空不修改占位，
# 任何能查看页面源码的人都不应再读到节点通信安全码。
hasf admin/view/default/nodes/addnode.html "name='skey' value=\"\"" \
  && ok "节点 skey 不再回显存储值（留空不修改）" || bad "节点 skey 仍回显存储的安全码"
# 辅助服务器动态编辑走 data-ep-arg → JS → innerHTML，整条链都不得携带存储的 skey。
# 留空只表示不修改，新增辅助服务器的 slave_add 仍保持必填。
if hasf admin/view/default/scripts/server.js 'function ep_slave_update(server,slave,ns)' \
    && hasf admin/view/default/scripts/server.js "<input id='skey' name='skey' type='password' value='' autocomplete='off'" \
    && hasf admin/view/default/scripts/server.js 'if (newslave == "" || ns == "") {' \
    && not_has admin/view/default/scripts/server.js "value='\" + skey + \"'" \
    && ! grep -Fq 'data-ep-arg3="{{$row.slaves[$i].skey|escape}}"' "$WEB/admin/view/default/servers/pagelist.html"; then
  ok "辅助服务器动态编辑不回显 skey 且允许留空"
else
  bad "辅助服务器动态编辑仍传递/回显 skey 或强制填写旧安全码"
fi
hasf admin/view/default/nodes/addnode.html '{{$setting.footer|escape}}' \
  && ok "节点页脚代码回显已转义" || bad "节点页脚代码回显仍原样输出"
hasf admin/view/default/backup/remote.html '{{$setting.sftp_host|escape}}' \
  && ok "远程备份凭据回显已转义" || bad "远程备份凭据回显仍原样输出"
hasf vhost/view/default/phpset.html 'config[{{$key|escape}}]' \
  && ok "PHP 环境配置键已转义" || bad "PHP 环境配置键仍原样输出"
hasf vhost/view/default/webapp/downinstall.html 'textContent' \
  && hasf vhost/view/default/webapp/downinstall.html "createElement('a')" \
  && ok "应用安装结果按 DOM 写入提示与链接" || bad "应用安装结果仍拼 HTML 字符串"
hasf vhost/view/default/webapp/downinstall.html 'epAppLink(install_url' \
  && ok "应用安装跳转链接经 DOM 生成" || bad "应用安装跳转链接仍原样拼接"
hasf vhost/view/default/webapp/uninstall.html 'epUninstallLink(uninstall_url' \
  && ok "应用反安装跳转链接经 DOM 生成" || bad "应用反安装跳转链接仍原样拼接"
hasf admin/view/default/scripts/func.js 'function ep_ftp_usl(' \
  && ! grep -qF 'function piao_msg' "$WEB/admin/view/default/scripts/func.js" \
  && ok "工具操作改用弹层函数且已删除隐藏浮层提示函数" || bad "旧隐藏浮层提示函数仍在"

# 同步 XHR / 废弃 API / 死函数清理
for f in admin/view/default/scripts/vhost.js \
         admin/view/default/scripts/view.js \
         admin/view/default/scripts/server.js \
         vhost/view/default/js/domain.js; do
  if grep -Eq 'async[[:space:]]*:[[:space:]]*false' "$WEB/$f"; then
    bad "$f 仍使用同步 XHR"
  else
    ok "$f 已移除同步 XHR"
  fi
done
if grep -Fq 'function piao_view_change' "$WEB/admin/view/default/scripts/view.js"; then
  bad "view.js 仍保留死弹层函数"
else
  ok "view.js 已清理死弹层函数"
fi
if grep -Fq 'function show_piao_div' "$WEB/admin/view/default/scripts/vhost.js"; then
  bad "vhost.js 仍保留死提示函数"
else
  ok "vhost.js 已清理死提示函数"
fi
if grep -Fq 'count++' "$WEB/admin/view/default/scripts/vhost.js"; then
  bad "vhost.js 仍引用未定义的 count"
else
  ok "vhost.js 已移除未定义 count"
fi
if grep -Fq 'function domain_sync' "$WEB/vhost/view/default/js/domain.js"; then
  bad "domain.js 仍保留空函数 domain_sync"
else
  ok "domain.js 已清理空函数"
fi
if [[ -e "$WEB/admin/view/default/product/product_list.js" ]]; then
  bad "已下线的 product_list.js 仍存在"
else
  ok "已删除无引用的 product_list.js"
fi
if grep -rq 'text/javascript' "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null; then
  bad "模板仍含冗余 text/javascript 属性"
else
  ok "模板已移除冗余脚本 type 属性"
fi
for d in 'function ajaxSync' 'function server_init2' 'function get_event' \
         'function addmysqldumpin' 'function copyfile' 'function selectAll' \
         'function update_mime_from' 'function xxkf_JSFX_FloatTopDiv'; do
  if grep -rqF -- "$d" "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null; then
    bad "仍存在死函数: ${d#function }"
  else
    ok "已清理死函数: ${d#function }"
  fi
done
if grep -rqF 'function domain_dig' "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null; then
  bad "无入口的 DNS 解析查询函数又回来了"
else
  ok "无入口的 DNS 解析查询函数已清理"
fi

# 安全 JSON：数组内联进 <script> 必须 HEX 转义，避免 </script> 逃逸
hasf framework/runtime.php 'function ep_json_for_script' \
  && ok "运行时提供安全 JSON 编码器" || bad "缺少 ep_json_for_script"
hasf framework/runtime.php 'JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT' \
  && ok "安全 JSON 启用 HEX 标记" || bad "安全 JSON 未启用 HEX 标记"
for f in admin/view/default/acmessl/dnsconfig.html \
         admin/view/default/acmessl/apply.html \
         admin/view/default/acmessl/dns.html; do
  hasf "$f" '|ep_json_for_script' \
    && ok "$f 使用安全 JSON" || bad "$f 仍使用裸 json_encode"
done
if grep -rq '|json_encode' "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null; then
  bad "模板仍用裸 json_encode 内联数据"
else
  ok "模板已无裸 json_encode 内联"
fi

# 2.23) 模板输出转义：XSS 的最后一道闸
#   模板本身不执行任何过滤，`{{$x}}` 就是把 PHP 字符串原样拼进 HTML。
#   数据行、配置项与站点名/模块名/目录名都来自数据库或文件系统，
#   一旦有人写进 `<script>` 或 `" onmouseover=…`，页面就成了存储型 XSS。
#   规则：请求参数（$smarty.get 等）与数据行字段（$row.* / $setting.* …）
#   直接输出时必须带 |escape；只有 id / port / quota / pct 之类数值字段、
#   算术表达式与脚本块内的 JS 片段例外。新增字段忘了转义会在这里失败。
if command -v python3 >/dev/null 2>&1; then
  if python3 - "$WEB" <<'PY'
import re, sys, pathlib

web = pathlib.Path(sys.argv[1])
roots = [web / 'admin/view', web / 'vhost/view']
expr_re = re.compile(r'\{\{([^{}]*)\}\}')
script_re = re.compile(r'<script\b(?![^>]*\bsrc=)[^>]*>(.*?)</script>', re.S | re.I)
skip_re = re.compile(r'^(if |elseif |/if|else\b|assign |foreach |/foreach|section |include |'
                     r'literal|/literal|strip|capture|/capture|config_load|break|continue|'
                     r'php|/php|for |/for|\*)')
prefixes = {'row', 'file', 'setting', 'user', 'task', 'node', 'nd', 'vhost',
            'channel', 'cron', 'b', 'creds', 'quota', 'flow', 'db', 'role'}
numeric_field = re.compile(
    r'(id|uid|gid|port|status|prio|ttl|version|cycle|timeout|errcount|latency|retry|'
    r'wait|count|quota|pct|total|used|left|limit|time|days?|date|hour|size|max|min|'
    r'num|sum|level|record|worker|queue|subdir|connect|dsl|usl|rate|flag|code)$', re.I)

def js_lines(text):
    lines = set()
    for m in script_re.finditer(text):
        start = text[:m.start(1)].count('\n') + 1
        end = start + m.group(1).count('\n')
        lines.update(range(start, end + 1))
    return lines

param_bad, data_bad = [], []
for root in roots:
    for path in root.rglob('*'):
        if not path.is_file():
            continue
        text = path.read_text(errors='replace')
        in_js = js_lines(text)
        rel = path.relative_to(web)
        for lineno, line in enumerate(text.splitlines(), 1):
            for m in expr_re.finditer(line):
                inner = m.group(1).strip()
                if skip_re.match(inner):
                    continue
                if inner.startswith('$smarty.'):
                    if re.search(r'\$smarty\.(get|request|post|cookie)\.', inner) \
                            and '|escape' not in inner:
                        param_bad.append('%s:%d %s' % (rel, lineno, inner[:100]))
                    continue
                if lineno in in_js:
                    continue
                if '|escape' in inner or '|ep_json_for_script' in inner \
                        or '|ep_js_source' in inner:
                    continue
                name = re.match(r'\$([A-Za-z_][A-Za-z0-9_]*)', inner)
                if not name or name.group(1) not in prefixes:
                    continue
                expr = inner.split('|')[0]
                if '(' in expr or '[' in expr or '/' in expr or '*' in expr \
                        or '+' in expr or re.search(r'\s-\s', expr):
                    continue
                field = expr.split('.')[-1]
                if numeric_field.search(field):
                    continue
                data_bad.append('%s:%d %s' % (rel, lineno, expr[:100]))

if param_bad:
    print('请求参数未转义输出:')
    print('\n'.join(param_bad[:12]))
if data_bad:
    print('数据行字段未转义输出:')
    print('\n'.join(data_bad[:12]))
sys.exit(1 if (param_bad or data_bad) else 0)
PY
  then
    ok "模板请求参数与数据行输出均已 escape"
  else
    bad "模板存在未转义的请求参数或数据行输出"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过模板输出转义扫描\n'
fi

# 连接列表：kangle 直接把 JS 数组字面量交给模板，元素是访客可控的 URI /
# Host / Referer。原样内联时 `</script>` 会提前闭合脚本块，必须经 ep_js_source
# 把 "</" 改写成 "<\/" 后再输出。
has vhost/view/default/connection/connectionfrom.html '{{$con|ep_js_source}}' \
  && ok "连接列表内联数据经 ep_js_source 处理" || bad "连接列表仍裸输出 \$con"
hasf framework/runtime.php 'function ep_js_source' \
  && hasf framework/tpl.php "'ep_js_source'" \
  && ok "ep_js_source 修饰器已注册" || bad "缺少 ep_js_source 修饰器"
if grep -Fq '{{$con}}' "$WEB/vhost/view/default/connection/connectionfrom.html"; then
  bad "连接列表仍有裸 {{con}} 输出"
else
  ok "连接列表无裸 {{\$con}} 输出"
fi

# JS 端渲染：访客可控的请求信息必须转义
hasf vhost/view/default/js/connection.js 'function epEsc' \
  && ok "连接列表提供 HTML 转义函数" || bad "连接列表缺少转义函数"
hasf vhost/view/default/js/connection.js 'epEsc(rqs[i][j])' \
  && ok "连接列表单元格已转义" || bad "连接列表仍拼接原始字段"
if grep -Fq "s += '<td >'+rqs[i][j]" "$WEB/vhost/view/default/js/connection.js"; then
  bad "连接列表仍直接拼接 rqs 原始值"
else
  ok "连接列表不再直接拼接 rqs"
fi
hasf admin/view/default/acmessl/dnsconfig.html 'epHtml(r.msg)' \
  && ok "DNS 凭据保存结果已转义" || bad "DNS 凭据保存结果仍原样输出"
hasf admin/view/default/admincron/from.html "cron_preview').textContent" \
  && ok "任务预览使用 textContent" || bad "任务预览仍用 innerHTML"

# 死代码 / 样式收敛
! grep -Fq '{{$scr}}' "$WEB/admin/view/default/migrate/addfrom.html" \
  && ok "数据迁移页已移除空的 scr 占位" || bad "数据迁移页仍输出空的 scr"
if grep -q "assign('scr'" "$WEB/admin/control/migrate.ctl.php"; then
  bad "migrate 控制器仍赋值未使用的 scr"
else
  ok "migrate 控制器已清理未使用的 scr"
fi
has admin/view/default/backup/restore.html "art.dialog({id:'restore_vhost'" \
  && ok "备份恢复浮层已收敛到统一弹层" || bad "备份恢复仍在页面内联浮层"
grep -q '^tr\.ep-expired {' "$WEB/style/ep-theme.css" \
  && ok "证书过期行样式已收敛主题" || bad "证书过期行样式仍在页面内联"
if grep -Fq '<style>' "$WEB/admin/view/default/backup/restore.html"; then
  bad "备份恢复页仍有内联样式块"
else
  ok "备份恢复页已无内联样式块"
fi
if grep -Fq '<style>' "$WEB/vhost/view/default/certledger/list.html"; then
  bad "证书台账页仍有内联样式块"
else
  ok "证书台账页已无内联样式块"
fi

# 品牌与国际化
lng_missing=0
for code in en zh zh-TW ja ko es fr de pt ru; do
  [[ -f "$WEB/framework/lng/$code.lng.php" ]] || lng_missing=1
done
[[ "$lng_missing" -eq 0 ]] \
  && ok "十种语言包齐全（en / zh / zh-TW / ja / ko / es / fr / de / pt / ru）" \
  || bad "缺少语言包文件"
grep -Fq "function ep_locale_registry" "$WEB/framework/runtime.php" \
  && grep -Fq "function ep_locale_normalize" "$WEB/framework/runtime.php" \
  && grep -Fq "function ep_lang_options" "$WEB/framework/runtime.php" \
  && ok "语言注册表与标签归一化已建立" || bad "缺少语言注册表"
grep -Fq "return \$locale = 'en';" "$WEB/framework/runtime.php" \
  && ok "默认语言为英文" || bad "默认语言不是英文"
grep -Fq "setcookie('ep_lang'" "$WEB/framework/runtime.php" \
  && ok "语言切换写入 ep_lang cookie" || bad "语言切换未写 cookie"
for f in admin/view/default/common/head.html vhost/view/default/common/head.html; do
  grep -Fq 'ep_lang_options' "$WEB/$f" \
    && grep -Fq 'ep-lang-menu' "$WEB/$f" \
    && ok "$f 提供多语言下拉切换" || bad "$f 缺少多语言切换"
done
for f in admin/view/default/login.html vhost/view/default/login.html; do
  grep -Fq 'ep-lang-menu--floating' "$WEB/$f" \
    && ok "$f 登录页提供语言切换" || bad "$f 登录页缺少语言切换"
done
grep -Fq '{{$ep_brand' "$WEB/admin/view/default/common/head.html" \
  && ok "后台品牌使用动态变量" || bad "后台品牌未使用动态变量"
grep -Fq '{{$ep_brand' "$WEB/vhost/view/default/common/head.html" \
  && ok "用户中心品牌使用动态变量" || bad "用户中心品牌未使用动态变量"
grep -Fq "define('NEXPANEL_VERSION', '3.3.0')" "$WEB/framework/runtime.php" \
  && ok "版本常量为 NEXPANEL_VERSION 3.3.0" || bad "版本常量未更新"
grep -Fq "{{assign var='title' value=\$lang.login_admin_title|default:'Admin Login'}}" "$WEB/admin/view/default/login.html" \
  && ok "后台登录标题走语言包" || bad "后台登录标题未走语言包"
if grep -rq 'EasyPanel' "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null; then
  bad "模板仍残留 EasyPanel 品牌串"
else
  ok "模板无 EasyPanel 品牌残留"
fi

# 子模块品牌：CDN / DNS / 引擎核心
grep -Fq "define('EP_BRAND_CDN_ZH', '下一代智能CDN')" "$WEB/framework/runtime.php" \
  && grep -Fq "define('EP_BRAND_DNS_ZH', '下一代智能DNS')" "$WEB/framework/runtime.php" \
  && grep -Fq "define('EP_BRAND_CORE_ZH', '下一代智能引擎核心')" "$WEB/framework/runtime.php" \
  && ok "CDN / DNS / 引擎核心品牌常量齐全" || bad "子模块品牌常量缺失"
grep -Fq "function ep_brand_cdn" "$WEB/framework/runtime.php" \
  && grep -Fq "function ep_brand_dns" "$WEB/framework/runtime.php" \
  && grep -Fq "function ep_brand_core" "$WEB/framework/runtime.php" \
  && ok "子模块品牌读取函数齐全" || bad "子模块品牌读取函数缺失"
grep -Fq '{{$ep_brand_cdn' "$WEB/admin/view/default/common/head.html" \
  && grep -Fq '{{$ep_brand_core' "$WEB/vhost/view/default/common/head.html" \
  && ok "外壳展示后台 / 用户中心子模块品牌" || bad "外壳未展示子模块品牌"
if grep -rq 'Kangle · CDN\|kangle虚拟主机' "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null; then
  bad "模板仍残留旧 Kangle / CDN 品牌串"
else
  ok "模板无旧 Kangle / CDN 品牌残留"
fi

# 虚拟化容器品牌（Docker 显示层更名）；PHP / MySQL / phpMyAdmin 不品牌化
grep -Fq "define('EP_BRAND_DOCKER_ZH', '下一代智能虚拟化容器')" "$WEB/framework/runtime.php" \
  && grep -Fq "function ep_brand_docker" "$WEB/framework/runtime.php" \
  && ok "虚拟化容器品牌常量与读取函数齐全" || bad "虚拟化容器品牌缺失"
grep -Fq '{{$ep_brand_docker' "$WEB/admin/view/default/docker/list.html" \
  && ok "容器管理页展示虚拟化容器品牌" || bad "容器管理页未使用品牌变量"
grep -Fq "'nav_docker' => '下一代智能虚拟化容器'" "$WEB/framework/lng/zh.lng.php" \
  && ok "中文导航容器入口已品牌化" || bad "中文导航容器入口未品牌化"
if grep -rq --exclude-dir=templates_c --exclude-dir=smarty '下一代智能.*PHP\|下一代智能.*MySQL\|下一代智能.*phpMyAdmin' "$WEB" --include="*.php" --include="*.html" 2>/dev/null; then
  bad "PHP / MySQL / phpMyAdmin 被误品牌化"
else
  ok "PHP / MySQL / phpMyAdmin 保持通用命名"
fi

# 2.24) 设置表单不得回显存储的凭据明文
#   口令 / API Key / Secret 等机密字段写进 value= 或 textarea 后，任何能看到
#   页面源码的人（截图、 shoulder surfing、浏览器扩展、查看源代码）都能直接读到
#   明文。统一改为 value="" + 占位提示「已保存（留空表示不修改）」，留空提交时
#   由控制器 preserve-on-empty 沿用库中旧值，避免偶发保存清空凭据。
#   只扫描 value="..." 与 <textarea> 正文内的变量，占位提示里的 {{if $x}} 不计。
if command -v python3 >/dev/null 2>&1; then
  if python3 - "$WEB" <<'PY'
import re, sys, pathlib

web = pathlib.Path(sys.argv[1])
roots = [web / 'admin/view', web / 'vhost/view']
secret_re = re.compile(r'(passwd|password|pass|secret|api[_-]?key|apikey|'
                       r'access[_-]?key|private|credential|token|(?<![a-zA-Z])skey)', re.I)
exclude_re = re.compile(r'(csrf|_token|login_.*_ph|secret_sign|secret_pass|'
                        r'secret_token)', re.I)
var_re = re.compile(r'\$([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)*)')
expr_re = re.compile(r'\{\{(.*?)\}\}', re.S)
# 控制语句（{{if ...}}/{{elseif ...}} 等）里的变量只用于条件判断，不是输出；
# 只检查真正输出位置的变量，避免把 $e.password 这类「是否为口令」的布尔标记误报。
skip_re = re.compile(r'^\s*(if|elseif|/if|else\b|unless|/unless|foreach|/foreach|'
                     r'foreachelse|section|/section|include|assign|literal|/literal|'
                     r'strip|capture|/capture|config_load|break|continue|for|/for|'
                     r'php|/php|switch|/switch|case|default|while|/while|\*)\b', re.I)
value_re = re.compile(r'''value\s*=\s*(["'])(.*?)\1''', re.I)
ta_re = re.compile(r'<textarea\b[^>]*>(.*?)</textarea>', re.I | re.S)

def output_hits(content):
    hits = []
    for em in expr_re.finditer(content):
        if skip_re.match(em.group(1)):
            continue
        for vm in var_re.finditer(em.group(1)):
            var = vm.group(1)
            if secret_re.search(var) and not exclude_re.search(var):
                hits.append(var)
    return hits

bad = []
for root in roots:
    for path in root.rglob('*.html'):
        text = path.read_text(errors='replace')
        rel = str(path.relative_to(web))
        for m in value_re.finditer(text):
            for var in output_hits(m.group(2)):
                ln = text.count('\n', 0, m.start()) + 1
                bad.append('%s:%d $%s (in value=)' % (rel, ln, var))
        for m in ta_re.finditer(text):
            for var in output_hits(m.group(1)):
                ln = text.count('\n', 0, m.start()) + 1
                bad.append('%s:%d $%s (in textarea)' % (rel, ln, var))
if bad:
    print('模板仍回显凭据明文到 value=/textarea:')
    print('\n'.join(bad[:20]))
sys.exit(1 if bad else 0)
PY
  then
    ok "设置表单不再回显存储的凭据明文"
  else
    bad "设置表单仍回显凭据明文（需改为 value=\"\" + 留空不修改）"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过凭据回显扫描\n'
fi
# 占位提示锁：至少一个已整改字段带「留空表示不修改」提示，防止回退到裸 value。
has admin/view/default/backup/remote.html '留空表示不修改' \
  && ok "远程备份凭据字段带留空不修改提示" || bad "远程备份凭据字段缺少留空不修改提示"

# 2.25) inline <script> 内的输出转义：XSS 的脚本上下文闸
#   2.23 只管 HTML 正文里的 {{$x}}，并且显式跳过 <script> 块——但脚本块里
#   裸输出 {{$x}} 或 HTML 转义 |escape 仍然危险：HTML 实体在 <script> 里不会
#   被解码，引号/</script> 一旦出现就能闭合字符串或脚本块，变成存储型 XSS。
#   规则：内联 <script>（无 src=）里的 {{...}} 输出必须经 ep_json_for_script /
#   ep_js_source / escape:'javascript' / escape:'url' 之一；纯算术与常量放行。
#   唯一例外：该脚本块把数据写进 innerHTML / HTML 属性（出现 value= / content:
#   / innerHTML 等汇点），此时 |escape（HTML 转义）才是正确选择，予以豁免。
if command -v python3 >/dev/null 2>&1; then
  if python3 - "$WEB" <<'PY'
import re, sys, pathlib

web = pathlib.Path(sys.argv[1])
roots = [web / 'admin/view', web / 'vhost/view']

expr_re = re.compile(r'\{\{([^{}]*)\}\}')
script_re = re.compile(r'<script\b(?![^>]*\bsrc=)[^>]*>(.*?)</script>', re.S | re.I)
skip_re = re.compile(r'^(if |elseif |/if|else\b|assign |foreach |/foreach|section |include |'
                     r'literal|/literal|strip|capture|/capture|config_load|break|continue|'
                     r'php|/php|for |/for|\*|function |/function|block |/block)')
safe_mod = re.compile(r'\|(ep_json_for_script|ep_js_source)\b')
safe_jsesc = re.compile(r"\|escape\s*:\s*['\"](javascript|url)['\"]")
html_esc = re.compile(r"\|escape\b")
arith = re.compile(r'^[\$A-Za-z0-9_.\[\]()\'"]+(\s*[+\-*/]\s*[\$A-Za-z0-9_.\[\]()\'"]+)+$')
# HTML 汇点：块内出现这些模式说明数据最终写进 innerHTML / 属性，|escape 正确，豁免。
sink_re = re.compile(r'innerHTML|outerHTML|insertAdjacentHTML|\.html\(|document\.write|value\s*=|content\s*:')

bad = []
for root in roots:
    for path in root.rglob('*'):
        if not path.is_file():
            continue
        text = path.read_text(errors='replace')
        rel = path.relative_to(web)
        for m in script_re.finditer(text):
            body = m.group(1)
            base = text[:m.start(1)].count('\n') + 1
            block_has_sink = bool(sink_re.search(body))
            for i, line in enumerate(body.splitlines(), base):
                for em in expr_re.finditer(line):
                    inner = em.group(1).strip()
                    if skip_re.match(inner):
                        continue
                    if safe_mod.search(inner) or safe_jsesc.search(inner):
                        continue
                    if arith.match(inner) and not re.search(r"['\"]", inner.split('|')[0]):
                        continue
                    if not re.search(r'\$[A-Za-z_]', inner):
                        continue
                    if html_esc.search(inner) and block_has_sink:
                        continue
                    bad.append('%s:%d  %s' % (rel, i, inner[:100]))
if bad:
    print('inline <script> 内存在不安全输出（须用 ep_json_for_script / ep_js_source / escape:javascript / escape:url）:')
    print('\n'.join(bad[:30]))
sys.exit(1 if bad else 0)
PY
  then
    ok "inline script 输出均经 JS 安全转义"
  else
    bad "inline script 存在裸输出或误用 HTML 转义（须改用 JS 安全修饰器）"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过脚本块输出转义扫描\n'
fi

# 2.26) 外链 target=_blank 必须带 rel=noopener/noreferrer（反向标签劫持 + Referer 泄露）
#   面板多处用新窗口打开外链：phpMyAdmin、kangle 控制台、在线 FTP、域名列表里
#   跳到用户站点。缺 rel=noopener 时，新页面拿到 window.opener，可把原面板标签
#   重定向到钓鱼登录页（reverse tabnabbing）；多租户下用户站点可能就是恶意的。
#   现代浏览器虽已默认 noopener，但旧浏览器 / 嵌入式 WebView 仍有风险，且
#   noreferrer 还能阻止把面板内网地址经 Referer 送给外部站点。rel=noreferrer
#   在现代浏览器隐含 noopener，故两种写法都放行。同站 POST 的 <form target=_blank>
#   不属于外链，不在此列。JS 里 a.target='_blank' 的，整文件须出现 noopener。
if command -v python3 >/dev/null 2>&1; then
  if python3 - "$WEB" <<'PY'
import re, sys, pathlib

web = pathlib.Path(sys.argv[1])
roots = [web / 'admin/view', web / 'vhost/view']

a_tag = re.compile(r'<a\b[^>]*>', re.I | re.S)
blank = re.compile(r'target\s*=\s*([\'"])_blank\1', re.I)
rel_attr = re.compile(r'rel\s*=\s*([\'"])(.*?)\1', re.I | re.S)
safe_rel = re.compile(r'noopener|noreferrer', re.I)
js_blank = re.compile(r'\.target\s*=\s*([\'"])_blank\1', re.I)
js_safe = re.compile(r'noopener|noreferrer', re.I)

bad = []
for root in roots:
    for path in root.rglob('*'):
        if not path.is_file():
            continue
        text = path.read_text(errors='replace')
        rel = str(path.relative_to(web))
        for m in a_tag.finditer(text):
            tag = m.group(0)
            if not blank.search(tag):
                continue
            rm = rel_attr.search(tag)
            if rm and safe_rel.search(rm.group(2)):
                continue
            ln = text.count('\n', 0, m.start()) + 1
            bad.append('%s:%d  <a> target=_blank 缺 rel=noopener/noreferrer' % (rel, ln))
        if js_blank.search(text) and not js_safe.search(text):
            bad.append('%s  JS target=_blank 未配 rel=noopener' % rel)
if bad:
    print('外链 target=_blank 缺 rel=noopener/noreferrer（反向标签劫持/Referer 泄露）:')
    print('\n'.join(bad[:30]))
sys.exit(1 if bad else 0)
PY
  then
    ok "外链 target=_blank 均带 noopener/noreferrer"
  else
    bad "外链 target=_blank 缺 rel=noopener（反向标签劫持风险）"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过外链 rel 扫描\n'
fi

# 2.27) 存储凭据不得出现在模板的任何输出位置（含列表/正文，不止 value=/textarea）
#   2.24 只扫 value= 与 <textarea>，且词表不含 skey，导致节点/辅助服务器/多节点/
#   迁移的「安全码 skey」从两处漏出：列表页 <td>{{$row.skey}}</td> 直接显示明文、
#   编辑表单 value="{{$x.skey}}" 回显存储值。本门禁把扫描扩到所有 {{...}} 输出
#   表达式（正文、属性、列表均在列），词表纳入 skey（负向后顾防 whiskey 误伤）。
#   跳过控制语句（{{if $x.skey}} 这类「是否已配置」判断不泄露）、$lang 翻译与
#   $smarty 请求参数；csrf/_token 等为非凭据字段，予以排除。留空不修改的占位
#   提示（{{if $x.skey}}已保存{{/if}}）是控制语句，不会误报。
if command -v python3 >/dev/null 2>&1; then
  if python3 - "$WEB" <<'PY'
import re, sys, pathlib

web = pathlib.Path(sys.argv[1])
roots = [web / 'admin/view', web / 'vhost/view']
expr_re = re.compile(r'\{\{(.*?)\}\}', re.S)
skip_re = re.compile(r'^\s*(if|elseif|/if|else\b|unless|/unless|foreach|/foreach|'
                     r'foreachelse|section|/section|include|assign|literal|/literal|'
                     r'strip|capture|/capture|config_load|break|continue|for|/for|'
                     r'php|/php|switch|/switch|case|default|while|/while|\*)\b', re.I)
# 同时识别点号与数组下标路径：$row.slaves[$i].skey 不能只截成 $row.slaves。
var_re = re.compile(r'\$([A-Za-z_][A-Za-z0-9_]*(?:(?:\.[A-Za-z0-9_]+)|(?:\[[^\]]*\]))*)')
secret_re = re.compile(r'(passwd|password|db_passwd|ftp_passwd|secret|api[_-]?key|apikey|'
                       r'access[_-]?key|secretkey|private[_-]?key|credential|token|(?<![a-zA-Z])skey)', re.I)
exclude_re = re.compile(r'(csrf|_token|login_.*_ph|secret_sign|secret_pass|secret_token|_ph\b)', re.I)

bad = []
for root in roots:
    for path in root.rglob('*.html'):
        text = path.read_text(errors='replace')
        rel = str(path.relative_to(web))
        for m in expr_re.finditer(text):
            inner = m.group(1)
            if skip_re.match(inner):
                continue
            if '$lang.' in inner or '$smarty.' in inner:
                continue
            for vm in var_re.finditer(inner):
                var = vm.group(1)
                if secret_re.search(var) and not exclude_re.search(var):
                    ln = text.count('\n', 0, m.start()) + 1
                    bad.append('%s:%d  $%s' % (rel, ln, var))
if bad:
    print('模板在输出位置暴露存储凭据（安全码/密码/密钥，须脱敏或留空不修改）:')
    print('\n'.join(bad[:30]))
sys.exit(1 if bad else 0)
PY
  then
    ok "模板任何输出位置均无存储凭据明文"
  else
    bad "模板仍输出存储凭据（含 skey 安全码，需脱敏或留空不修改）"
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过全位置凭据扫描\n'
fi

# ═══════════════════════════════════════════════════════════════════
# 4) 渲染性能与全站 UI 深度收口
#    - 离屏卡片跳过布局/绘制、移动端取消 fixed 背景与毛玻璃
#    - 进度条改用合成层 transform，避免每帧重排
#    - 图标按模板实际引用裁剪为子集，页面不再下载 500KB 全量包
#    - 补齐缺失组件（加载指示、状态点、语言菜单、编辑弹层）与登录页修复
# ═══════════════════════════════════════════════════════════════════
grep -q '30\. 渲染性能与全站 UI 收口' "$WEB/style/ep-theme.css" \
  && ok "主题包含渲染性能与 UI 收口层" || bad "缺少渲染性能收口层"
grep -q 'content-visibility: auto' "$WEB/style/ep-theme.css" \
  && grep -q 'contain-intrinsic-size' "$WEB/style/ep-theme.css" \
  && ok "离屏卡片使用 content-visibility 跳过布局绘制" || bad "缺少离屏渲染优化"
grep -q 'background-attachment: scroll' "$WEB/style/ep-theme.css" \
  && ok "移动端取消 fixed 背景降低滚动重绘" || bad "移动端仍使用 fixed 背景"
grep -q 'transform: scaleX(0)' "$WEB/style/ep-theme.css" \
  && grep -q 'scaleX(' "$WEB/style/public.js" \
  && grep -q '^\.ep-progress > span {' "$WEB/style/ep-theme.css" \
  && ok "顶部进度条改走合成层 transform" || bad "进度条仍逐帧改 width 触发重排"
grep -q '@media print' "$WEB/style/ep-theme.css" \
  && grep -q 'break-inside: avoid' "$WEB/style/ep-theme.css" \
  && ok "提供打印样式并避免卡片/表格行跨页截断" || bad "缺少打印渲染样式"
grep -q 'accent-color: var(--color-brand)' "$WEB/style/ep-theme.css" \
  && grep -q 'caret-color: var(--color-brand)' "$WEB/style/ep-theme.css" \
  && ok "原生控件与输入光标使用品牌色" || bad "原生控件未接入主题色"
grep -q '^\.ep-loader {' "$WEB/style/ep-theme.css" \
  && grep -q 'animation: epBtnSpin' "$WEB/style/ep-theme.css" \
  && ok "加载指示器 .ep-loader 已定义" || bad "ep-loader 仍无样式（加载中不可见）"
grep -q '^\.ep-status\.is-success::before' "$WEB/style/ep-theme.css" \
  && grep -q '^\.ep-status\.is-error::before' "$WEB/style/ep-theme.css" \
  && ok "动态状态点 is-success / is-error 样式已补齐" || bad "状态点修饰类仍无样式"
grep -q '^\.ep-lang-native {' "$WEB/style/ep-theme.css" \
  && grep -q '^\.ep-lang-short {' "$WEB/style/ep-theme.css" \
  && ok "语言菜单文字样式已补齐" || bad "语言菜单文字缺少样式"
grep -q '^\.ep-edit-modal {' "$WEB/style/ep-theme.css" \
  && grep -q '^\.ep-edit-area {' "$WEB/style/ep-theme.css" \
  && ok "文件编辑弹层样式已收敛到主题" || bad "文件编辑弹层仍靠内联样式"
grep -q '^\.renew-tip {' "$WEB/style/ep-theme.css" \
  && grep -q '^\.notify-pane {' "$WEB/style/ep-theme.css" \
  && grep -q '^\.provider-fields {' "$WEB/style/ep-theme.css" \
  && ok "续签提示/DNS 凭据/通知分组样式已补齐" || bad "续签/通知/DNS 分组缺少样式"
grep -q '^\.help {' "$WEB/style/ep-theme.css" \
  && grep -q '^\.fm-path {' "$WEB/style/ep-theme.css" \
  && grep -q '^\.fm-root {' "$WEB/style/ep-theme.css" \
  && ok "帮助面板与文件管理路径栏样式已补齐" || bad "帮助/文件管理样式缺失"
grep -q '^\.ep-flex-1 {' "$WEB/style/ep-theme.css" \
  && grep -q '^\.ep-stat-hint {' "$WEB/style/ep-theme.css" \
  && ok "弹性布局与统计提示工具类已补齐" || bad "缺少新增工具类"

# 图标子集：不再向浏览器下发 523KB 全量 lucide；模板/脚本引用的图标必须全部覆盖。
for f in admin/view/default/common/head.html vhost/view/default/common/head.html; do
  has "$f" 'lucide-subset.js?v={{$ep_asset_ver}}' \
    && not_has "$f" 'lucide.min.js' \
    && has "$f" 'public.js?v={{$ep_asset_ver}}" defer' \
    && has "$f" 'rel="icon"' \
    && has "$f" 'fetchpriority="high"' \
    && has "$f" 'requestAnimationFrame' \
    && ok "$f 已切换图标子集 / public.js defer / favicon / 焦点降频" \
    || bad "$f 资源加载尚未完成渲染优化"
done
if [[ -f "$WEB/style/lucide-subset.js" ]] \
    && grep -Fq '@license lucide v1.91.0 - ISC' "$WEB/style/lucide-subset.js" \
    && grep -Fq 'createIcons' "$WEB/style/lucide-subset.js"; then
  subset_size=$(wc -c < "$WEB/style/lucide-subset.js")
  if [[ "$subset_size" -gt 0 && "$subset_size" -lt 80000 ]]; then
    ok "lucide 子集体积 ${subset_size}B（低于 80KB，原包 523KB）"
  else
    bad "lucide 子集体积异常: ${subset_size}B"
  fi
else
  bad "缺少 lucide 图标子集或 createIcons 入口"
fi
if command -v node >/dev/null 2>&1; then
  if node - "$WEB" <<'NODE'
const fs = require('fs');
const vm = require('vm');
const path = require('path');
const web = process.argv[2];
function load(file) {
  const ctx = {};
  ctx.window = ctx;
  ctx.self = ctx;
  vm.createContext(ctx);
  vm.runInContext(fs.readFileSync(file, 'utf8'), ctx, { filename: file });
  return ctx.lucide;
}
const full = load(path.join(web, 'style/lucide.min.js'));
const sub = load(path.join(web, 'style/lucide-subset.js'));
if (!sub || typeof sub.createIcons !== 'function' || typeof sub.createElement !== 'function') {
  throw new Error('subset 缺少 createIcons/createElement');
}
const names = new Set(['file', 'image', 'moon', 'monitor', 'sun']);
function walk(dir) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p);
    else if (/\.(html|js|php)$/.test(e.name)) {
      const t = fs.readFileSync(p, 'utf8');
      for (const m of t.matchAll(/data-lucide=["']([a-z0-9-]+)["']/g)) names.add(m[1]);
    }
  }
}
walk(path.join(web, 'admin/view/default'));
walk(path.join(web, 'vhost/view/default'));
function pascal(s) {
  return s.split(/[-_ ]+/).filter(Boolean).map(function (x) { return x[0].toUpperCase() + x.slice(1); }).join('');
}
const missing = [];
for (const n of names) {
  const k = pascal(n);
  if (!sub.icons || !sub.icons[k]) missing.push(n);
  if (!full.icons[k]) throw new Error('lucide.min.js 缺少图标: ' + n);
}
if (missing.length) throw new Error('子集缺少图标: ' + missing.join(', '));
if (sub.icons.Zodiac) throw new Error('子集不应包含未使用的 Zodiac');
if (!sub.icons.Sun || !sub.icons.Activity) throw new Error('子集缺少常用图标');
if (!sub.icons.File || !sub.icons.Image) throw new Error('子集缺少文件管理器动态图标');
NODE
  then
    ok "lucide 子集覆盖全部模板图标且无冗余"
  else
    bad "lucide 子集缺图标或未正确导出"
  fi
  node --check "$WEB/style/lucide-subset.js" >/dev/null 2>&1 \
    && ok "lucide-subset.js 语法通过" || bad "lucide-subset.js 语法错误"
else
  printf '\033[1;33m[SKIP]\033[0m 无 node，跳过 lucide 子集校验\n'
fi

# 图表与公共脚本渲染优化
has style/js/ep-chart.js 'ResizeObserver' \
  && has style/js/ep-chart.js 'requestAnimationFrame' \
  && has style/js/ep-chart.js 'pointermove' \
  && not_has style/js/ep-chart.js 'Math.random' \
  && ok "ep-chart 支持容器尺寸监听、rAF 悬停与确定性渐变 ID" \
  || bad "ep-chart 仍缺容器自适应或 rAF 渲染"
has style/public.js 'modalObserver' \
  && has style/public.js "addEventListener('resize', scheduleTableScan, { passive: true })" \
  && ok "公共脚本缩小观察范围并被动监听 resize" || bad "公共脚本仍全局观察属性或阻塞 resize"

# 登录页渲染修复：错误页图标不依赖登录页未加载的 lucide；不再重复抢占焦点。
for f in admin/view/default/login.html admin/view/default/login_error.html vhost/view/default/login.html; do
  not_has "$f" 'document.form1.username.focus' \
    && ok "$f 不再脚本重复抢占焦点" || bad "$f 仍强制聚焦表单"
done
for f in admin/view/default/login_error.html vhost/view/default/loginerror.html; do
  not_has "$f" 'data-lucide' \
    && has "$f" '<svg' \
    && has "$f" 'role="alert"' \
    && ok "$f 错误提示与图标内联渲染" || bad "$f 登录错误页仍缺图标或读屏提示"
done
has admin/view/default/login.html 'autocapitalize="none"' \
  && has admin/view/default/login.html 'ep-flex-1' \
  && not_has admin/view/default/login.html 'style="flex:1;"' \
  && ok "登录页账号输入与验证码布局完成移动端优化" || bad "登录页仍有内联布局或移动端输入属性缺失"

# 仪表盘与用户首页
has admin/view/default/main.html 'role="progressbar"' \
  && has admin/view/default/main.html 'aria-valuenow' \
  && has admin/view/default/main.html 'ep-stat-hint' \
  && has admin/view/default/main.html 'aria-live="polite"' \
  && has admin/view/default/main.html "attr('aria-valuenow'" \
  && ok "仪表盘进度条具备读屏语义并去掉内联字号" || bad "仪表盘进度语义或样式收敛未完成"
has vhost/view/default/kfinfo.html 'ep-page-header' \
  && has vhost/view/default/kfinfo.html 'ep-info-table' \
  && has vhost/view/default/kfinfo.html '|ep_json_for_script' \
  && has vhost/view/default/kfinfo.html "createElement('div')" \
  && not_has vhost/view/default/kfinfo.html '.html(' \
  && not_has vhost/view/default/kfinfo.html 'mouseover' \
  && not_has vhost/view/default/kfinfo.html 'style="width:180px;"' \
  && ok "用户首页改用安全 JSON + DOM 配额渲染并补齐大标题" || bad "用户首页仍拼 HTML/内联 hover 或无大标题"

# 文件管理编辑弹层收敛到统一 modal 组件
has admin/view/default/filemanager/ls.html 'class="modal-overlay"' \
  && has admin/view/default/filemanager/ls.html 'modal-content ep-edit-modal' \
  && has admin/view/default/filemanager/ls.html 'ep-edit-area' \
  && not_has admin/view/default/filemanager/ls.html 'background:rgba(15,23,42' \
  && ok "文件编辑弹层使用统一 modal 组件与主题变量" || bad "文件编辑弹层仍自绘内联样式"

# 内联样式收口：通知渠道 / 续签提示 / 同步帮助
not_has admin/view/default/notify/from.html 'style="min-width:360px;"' \
  && has admin/view/default/notify/from.html 'ep-min-w-360' \
  && has admin/view/default/notify/from.html 'ep-mono' \
  && ok "通知渠道表单宽度与等宽样式收敛到主题" || bad "通知渠道页仍保留内联样式"
not_has admin/view/default/acmessl/list.html 'class="renew-tip" style=' \
  && ok "续签提示内联样式已清理" || bad "续签提示仍内联样式"
has admin/view/default/func/syncvhost.html 'class="help"' \
  && not_has admin/view/default/func/syncvhost.html 'background:var(--color-bg-elevated)' \
  && ok "同步帮助面板样式收敛到主题" || bad "同步帮助面板仍内联样式"

# 模板使用的 ep-* 类必须全部有定义（钩子类 ep-quota-* 在主题中留空规则即可）
if command -v python3 >/dev/null 2>&1; then
  ep_undef="$(python3 - "$WEB" <<'PY'
import re, os, sys
web = sys.argv[1]
css = open(os.path.join(web, 'style/ep-theme.css'), encoding='utf-8', errors='replace').read()
css = re.sub(r'/\*.*?\*/', '', css, flags=re.S)
defined = set(re.findall(r'\.([A-Za-z_][A-Za-z0-9_-]*)', css))
missing = set()
for base in ('admin/view/default', 'vhost/view/default'):
    for dp, dn, fn in os.walk(os.path.join(web, base)):
        for f in fn:
            if not f.endswith(('.html', '.js')):
                continue
            t = open(os.path.join(dp, f), encoding='utf-8', errors='replace').read()
            for m in re.findall(r'class=["\']([^"\']+)["\']', t):
                for c in m.split():
                    if c.startswith('ep-') and c not in defined:
                        missing.add(c)
            for m in re.findall(r"['\"](ep-(?!theme['\"])[a-z0-9-]+)['\"]", t):
                if m not in defined:
                    missing.add(m)
print('\n'.join(sorted(missing)))
PY
)"
  if [[ -z "$ep_undef" ]]; then
    ok "模板/脚本使用的 ep-* 类全部有主题定义"
  else
    bad "存在未定义的 ep-* 类"
    printf '%s\n' "$ep_undef" | head -10
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过 ep-* 类定义扫描\n'
fi

# ═══════════════════════════════════════════════════════════════════
# 5) 全站 UI 收口：内联样式清零、首屏防闪烁、返回顶部与工具类
# ═══════════════════════════════════════════════════════════════════
if command -v python3 >/dev/null 2>&1; then
  nonfunc_style="$(python3 - "$WEB" <<'PY'
import re, os, sys
web = sys.argv[1]
out = []
pat = re.compile(r'\sstyle=(["\'])(.*?)\1', re.S | re.I)
allowed = re.compile(r'^(display\s*:\s*none\s*;?|position\s*:\s*absolute\s*;\s*opacity\s*:\s*0\s*;?)$', re.I)
for base in ('admin/view/default', 'vhost/view/default'):
    for dp, dn, fn in os.walk(os.path.join(web, base)):
        for f in fn:
            if not f.endswith(('.html', '.js')):
                continue
            p = os.path.join(dp, f)
            text = open(p, encoding='utf-8', errors='replace').read()
            for m in pat.finditer(text):
                val = m.group(2).strip()
                if '{{' in val or allowed.match(val):
                    continue
                ln = text.count('\n', 0, m.start()) + 1
                out.append('%s:%d style=%r' % (os.path.relpath(p, web), ln, val[:80]))
print('\n'.join(out))
PY
)"
  if [[ -z "$nonfunc_style" ]]; then
    ok "模板/页面脚本内联样式已清零（仅保留动态与显隐）"
  else
    bad "仍存在非功能性内联样式"
    printf '%s\n' "$nonfunc_style" | head -8
  fi
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过内联样式扫描\n'
fi
for f in admin/view/default/common/head.html vhost/view/default/common/head.html; do
  grep -Fq 'html{background:' "$WEB/$f" \
    && grep -Fq 'html[data-theme="dark"]{background:' "$WEB/$f" \
    && grep -Fq 'color-scheme: light dark' "$WEB/$f" \
    && ok "$f 首屏内联背景避免深色主题白屏闪烁" \
    || bad "$f 缺少首屏防闪烁内联背景"
done
has style/public.js 'function initBackTop(' \
  && has style/public.js 'IntersectionObserver' \
  && has style/public.js 'ep-backtop' \
  && has style/public.js 'initBackTop();' \
  && ok "长页面返回顶部按钮使用 IntersectionObserver（无滚动监听）" \
  || bad "缺少低开销返回顶部交互"
grep -q '^\.ep-backtop {' "$WEB/style/ep-theme.css" \
  && grep -q '^\.ep-backtop\.is-visible' "$WEB/style/ep-theme.css" \
  && ok "返回顶部按钮主题样式已定义" || bad "缺少返回顶部按钮样式"
util_ok=1
for c in '\.ep-w-260 {' '\.ep-max-w-none {' '\.ep-text-secondary {' '\.ep-text-xs {' \
         '\.ep-inline {' '\.ep-grid-full {' '\.ep-ellipsis {' '\.ep-modal-lg {' \
         '\.ep-log-output {' '\.ep-code-panel {' '\.ep-dashed-panel {' '\.ep-text-hero {'; do
  grep -q "^$c" "$WEB/style/ep-theme.css" || util_ok=0
done
[[ "$util_ok" -eq 1 ]] \
  && ok "内联样式替代工具类已全部定义" || bad "缺少内联样式替代工具类"
grep -q 'font-synthesis: none' "$WEB/style/ep-theme.css" \
  && ok "关闭字体合成避免伪粗体渲染" || bad "未关闭字体合成"

# ═══════════════════════════════════════════════════════════════════
# 6) 渲染与 UI 深水区收口：二次确认弹层主题化、轮询省电、空态与分页语义
# ═══════════════════════════════════════════════════════════════════
grep -q '^\.ep-reauth-overlay {' "$WEB/style/ep-theme.css" \
  && grep -q '^\.ep-reauth-card {' "$WEB/style/ep-theme.css" \
  && grep -q '^\.ep-reauth-error {' "$WEB/style/ep-theme.css" \
  && ok "二次确认弹层样式已收敛到主题类" || bad "缺少二次确认弹层主题样式"
has admin/view/default/common/reauth.js 'ep-reauth-overlay' \
  && has admin/view/default/common/reauth.js 'ep-reauth-card' \
  && not_has admin/view/default/common/reauth.js 'style.cssText' \
  && ok "reauth.js 改用主题类而非逐次拼接内联样式" \
  || bad "reauth.js 仍逐次拼接大段内联样式"
has style/dialog.js 'schedulePlace' \
  && has style/dialog.js 'requestAnimationFrame' \
  && has style/dialog.js '{ passive: true }' \
  && ok "弹层跟随定位用 rAF 合帧并被动监听滚动/尺寸" \
  || bad "弹层跟随滚动仍逐事件读取布局"
if command -v node >/dev/null 2>&1; then
  node --check "$WEB/style/dialog.js" >/dev/null 2>&1 \
    && ok "dialog.js 语法通过" || bad "dialog.js 语法错误"
fi
has style/public.js 'tableResizeObserver' \
  && has style/public.js 'ResizeObserver' \
  && ok "宽表横向滚动检测接入 ResizeObserver" || bad "宽表仅依赖 window.resize 检测"
for f in admin/view/default/common/head.html vhost/view/default/common/head.html; do
  grep -Fq 'meta[name="theme-color"]' "$WEB/$f" \
    && grep -Fq "prefers-color-scheme: dark" "$WEB/$f" \
    && ok "$f 主题切换同步浏览器 theme-color" || bad "$f 未同步 theme-color"
done
has vhost/view/default/capability/capabilityfrom.html 'pollBusy' \
  && has vhost/view/default/capability/capabilityfrom.html '.always(' \
  && ok "性能页轮询防重入（慢响应不叠加并发请求）" \
  || bad "性能页轮询可重入，慢响应会堆积并发请求"
has vhost/view/default/capability/capabilityfrom.html 'visibilitychange' \
  && has vhost/view/default/capability/capabilityfrom.html 'clearInterval' \
  && not_has vhost/view/default/capability/capabilityfrom.html 'setInterval(getInfo, 5000)' \
  && ok "性能分析轮询在隐藏标签页暂停、恢复可见即续采" \
  || bad "性能分析轮询仍在后台常驻"
has vhost/view/default/shell.html 'document.createTextNode' \
  && has vhost/view/default/shell.html 'visibilitychange' \
  && not_has vhost/view/default/shell.html '</br>' \
  && ok "命令输出按 DOM 文本渲染且隐藏标签页暂停轮询" \
  || bad "命令输出仍拼 HTML 或在后台空转"
for f in admin/view/default/vhostproduct/listVhost.html \
         admin/view/default/vhostproduct/pageListProduct.html; do
  has "$f" '<nav class="ep-pagination"' \
    && has "$f" 'aria-current="page"' \
    && ok "$f 分页具备导航地标与当前页语义" || bad "$f 分页缺少无障碍语义"
done
for f in admin/view/default/docker/list.html \
         vhost/view/default/banip/addFrom.html \
         vhost/view/default/whitelist/addFrom.html \
         vhost/view/default/cron/index.html \
         vhost/view/default/httpauth/index.html \
         vhost/view/default/domain/show.html; do
  has "$f" '{{foreachelse}}' \
    && has "$f" 'ep-empty' \
    && ok "$f 空列表具备统一空态" || bad "$f 空列表仍是空白表体"
done
grep -q '@media (prefers-reduced-data: reduce)' "$WEB/style/ep-theme.css" \
  && ok "遵循减少数据偏好关闭装饰背景" || bad "未适配 prefers-reduced-data"

# ═══════════════════════════════════════════════════════════════════
# 7) 分页组件统一、登录验证码 CLS 与弹层脚本延迟加载
# ═══════════════════════════════════════════════════════════════════
for f in admin/view/default/views/pagelist.html \
         admin/view/default/record/pagelist.html \
         admin/view/default/dnsdomain/pagelist.html \
         admin/view/default/notify/list.html \
         admin/view/default/servers/pagelist.html \
         admin/view/default/manynode/pagelist.html \
         admin/view/default/certdeploy/list.html \
         admin/view/default/slave/pagelist.html \
         admin/view/default/admincron/list.html; do
  grep -Fq '<nav class="ep-pagination"' "$WEB/$f" \
    && grep -Fq 'aria-current="page"' "$WEB/$f" \
    && ok "$f 分页统一为 ep-pagination 组件" \
    || bad "$f 分页仍未统一为 ep-pagination 组件"
done
for f in admin/control/session.ctl.php vhost/control/session.ctl.php; do
  has "$f" 'captcha_width' \
    && has "$f" 'captcha_height' \
    && ok "$f 为验证码图片输出宽高防布局抖动" \
    || bad "$f 缺验证码宽高变量"
done
for f in admin/view/default/login.html \
         admin/view/default/login_error.html \
         vhost/view/default/login.html; do
  has "$f" 'width="{{$captcha_width|default:150}}"' \
    && has "$f" 'height="{{$captcha_height|default:40}}"' \
    && ok "$f 验证码图片声明宽高避免 CLS" \
    || bad "$f 验证码图片缺宽高属性"
done
for f in admin/view/default/common/head.html vhost/view/default/common/head.html; do
  has "$f" 'dialog.js?v={{$ep_asset_ver}}" defer' \
    && ok "$f 弹层脚本改为 defer 不阻塞首屏" \
    || bad "$f 弹层脚本仍同步阻塞渲染"
done
has admin/view/default/common/head.html 'reauth.js?v={{$ep_asset_ver}}" defer' \
  && ok "admin head 二次确认脚本改为 defer" \
  || bad "admin head 二次确认脚本仍同步阻塞渲染"
has vhost/view/default/webftp/ls.html 'DOMContentLoaded' \
  && ok "文件管理提示改为 DOM 就绪后弹出（兼容 defer）" \
  || bad "文件管理提示仍在解析期同步调用弹层"

# ═══════════════════════════════════════════════════════════════════
# 8) 图标二次渲染去重、表格语义补齐与锚点/占位符渲染细节
# ═══════════════════════════════════════════════════════════════════
grep -Fq "indexOf('lucide-' + name) >= 0" "$WEB/style/lucide-subset.js" \
  && ok "已渲染的同名图标跳过重建（动态刷新不抖动）" \
  || bad "lucide 子集仍会在每次 createIcons 重建全部 SVG"
grep -Fq 'lucide.createIcons(btn ? { root: btn } : undefined);' "$WEB/admin/view/default/common/head.html" \
  && grep -Fq 'lucide.createIcons(btn ? { root: btn } : undefined);' "$WEB/vhost/view/default/common/head.html" \
  && grep -Fq 'this._returnFocus = opener;' "$WEB/style/dialog.js" \
  && grep -Fq 'returnFocus.focus({ preventScroll: true });' "$WEB/style/dialog.js" \
  && ok "主题切换仅重绘按钮图标，弹层关闭后归还打开前焦点" \
  || bad "主题切换仍全页扫描或弹层关闭丢失焦点"
grep -Fq "setAttribute('scope', 'col')" "$WEB/style/public.js" \
  && grep -Fq "setAttribute('scope', 'row')" "$WEB/style/public.js" \
  && ok "表格表头自动补充 scope 语义" || bad "表格表头缺少 scope 语义"
grep -q 'scroll-padding-top' "$WEB/style/ep-theme.css" \
  && grep -q '^:target' "$WEB/style/ep-theme.css" \
  && ok "锚点定位预留顶栏高度并支持 :target 高亮" || bad "锚点定位仍被顶栏遮挡"
grep -q 'text-underline-offset' "$WEB/style/ep-theme.css" \
  && grep -q 'placeholder' "$WEB/style/ep-theme.css" \
  && ok "链接下划线与占位符对比度细节已补齐" || bad "链接/占位符渲染细节缺失"

# ═══════════════════════════════════════════════════════════════════
# 9) 观察器降级收敛、迁移轮询省电与图表/滚动条渲染细节
# ═══════════════════════════════════════════════════════════════════
grep -Fq 'if (!window.ResizeObserver) {' "$WEB/style/public.js" \
  && grep -Fq "addEventListener('resize', scheduleTableScan, { passive: true })" "$WEB/style/public.js" \
  && ok "宽表在 ResizeObserver 可用时不再挂 window.resize 重复扫描" \
  || bad "宽表仍无条件监听 window.resize"
has admin/view/default/migrate/addfrom.html 'visibilitychange' \
  && has admin/view/default/migrate/addfrom.html 'migrateWaitVisible' \
  && has admin/view/default/migrate/addfrom.html 'scheduleMigrateQuery' \
  && has admin/view/default/migrate/addfrom.html 'document.createTextNode' \
  && not_has admin/view/default/migrate/addfrom.html 'ajaxSetup({' \
  && ok "数据迁移轮询隐藏暂停且不再反复设置全局 ajaxSetup" \
  || bad "数据迁移轮询仍在后台空转或污染全局 ajaxSetup"
grep -q 'contain: layout paint' "$WEB/style/ep-theme.css" \
  && ok "图表舞台启用布局/绘制隔离减少重绘范围" || bad "图表舞台缺 containment"
grep -q 'scrollbar-color' "$WEB/style/ep-theme.css" \
  && ok "全局滚动条跟随主题变量" || bad "全局滚动条未主题化"

# ═══════════════════════════════════════════════════════════════════
# 10) 应用安装/卸载轮询隐藏暂停（后台不空转）
# ═══════════════════════════════════════════════════════════════════
has vhost/view/default/webapp/downinstall.html 'function scheduleAppPoll(' \
  && has vhost/view/default/webapp/downinstall.html 'visibilitychange' \
  && not_has vhost/view/default/webapp/downinstall.html 'setTimeout(checkDownload, 2000)' \
  && not_has vhost/view/default/webapp/downinstall.html 'setTimeout(checkInstall, 3000)' \
  && ok "应用下载/安装轮询隐藏暂停、恢复可见续查" \
  || bad "应用下载/安装轮询仍在后台空转"
has vhost/view/default/webapp/uninstall.html 'function scheduleUninstall(' \
  && has vhost/view/default/webapp/uninstall.html 'visibilitychange' \
  && not_has vhost/view/default/webapp/uninstall.html 'setTimeout(checkUninstall, 2000)' \
  && ok "应用卸载轮询隐藏暂停、恢复可见续查" \
  || bad "应用卸载轮询仍在后台空转"

# ═══════════════════════════════════════════════════════════════════
# 11) 离屏图表跳过重绘与错误/成功提示自动读屏语义
# ═══════════════════════════════════════════════════════════════════
has style/js/ep-chart.js 'IntersectionObserver' \
  && has style/js/ep-chart.js '_dirty' \
  && has style/js/ep-chart.js '_onVisibility' \
  && ok "图表离屏时跳过 SVG 重绘、回到视口再补绘" \
  || bad "图表仍在离屏时持续重绘"
grep -Fq '低负载：ResizeObserver 已覆盖容器尺寸变化' "$WEB/style/js/ep-chart.js" \
  && grep -Fq '} else {' "$WEB/style/js/ep-chart.js" \
  && [ "$(grep -c "window.addEventListener('resize', this._resize" "$WEB/style/js/ep-chart.js")" -eq 1 ] \
  && ok "图表在 ResizeObserver 可用时不再额外挂 window.resize 重复重绘" \
  || bad "图表仍无条件监听 window.resize"
grep -Fq '.ep-alert-danger:not([role])' "$WEB/style/public.js" \
  && grep -Fq '.ep-alert-success:not([role])' "$WEB/style/public.js" \
  && grep -Fq "setAttribute('role', box.classList.contains('ep-alert-danger') ? 'alert' : 'status')" "$WEB/style/public.js" \
  && ok "危险/成功提示自动补齐 alert/status 读屏角色" \
  || bad "提示框缺少读屏语义"

# ═══════════════════════════════════════════════════════════════════
# 12) 用户侧 CC 验证挑战页主题化、响应式与深色适配
# ═══════════════════════════════════════════════════════════════════
anticc_ctl="vhost/control/anticc.ctl.php"
grep -Fq 'prefers-color-scheme:dark' "$WEB/$anticc_ctl" \
  && grep -Fq 'prefers-reduced-motion:reduce' "$WEB/$anticc_ctl" \
  && grep -Fq 'max-width:420px' "$WEB/$anticc_ctl" \
  && grep -Fq 'max-width:456px' "$WEB/$anticc_ctl" \
  && grep -Fq '@media (max-width:480px)' "$WEB/$anticc_ctl" \
  && ok "CC 验证挑战页具备统一响应式卡片、深色与减少动效降级" \
  || bad "CC 验证挑战页仍为固定宽度旧样式"

# ═══════════════════════════════════════════════════════════════════
# 13) 第 134 轮：Host/角色输出 XSS 收口、恢复页转义与无障碍文案本地化
# ═══════════════════════════════════════════════════════════════════
if grep -rq 'gethostbyname($smarty.server.SERVER_NAME)' "$WEB/admin/view" "$WEB/vhost/view" 2>/dev/null; then
  bad "模板仍直接对 SERVER_NAME 调用 gethostbyname（Host 头 XSS）"
else
  ok "模板不再直接对 SERVER_NAME 调用 gethostbyname"
fi
has admin/view/default/main.html '{{$role.admin|escape}}' \
  && ok "主页面管理员名输出已转义" || bad "主页面管理员名仍原样输出"
has admin/view/default/backup/restore.html '{{$cmd|escape}}' \
  && not_has admin/view/default/backup/restore.html '{{$cmd}}' \
  && ok "恢复页命令经模板转义输出" || bad "恢复页命令仍原样输出"
for f in admin/view/default/common/head.html vhost/view/default/common/head.html; do
  has "$f" 'data-a11y-skip="{{$lang.a11y_skip|' \
    && has "$f" 'data-a11y-table="{{$lang.a11y_table_scroll|' \
    && has "$f" 'data-a11y-backtop="{{$lang.a11y_backtop|' \
    && ok "$f 注入无障碍文案本地化属性" || bad "$f 缺无障碍文案属性"
done
for f in admin/view/default/common/head.html vhost/view/default/common/head.html; do
  grep -q 'data-a11y-skip="{{$lang.a11y_skip|default:.*|escape}}"' "$WEB/$f" \
    && ok "$f 无障碍默认文案经 escape 输出" || bad "$f 无障碍文案未转义"
done
has style/public.js 'function epA11yLabel(attr, fallback)' \
  && ok "公共脚本按页面语言读取无障碍文案" || bad "公共脚本无障碍文案未本地化"
if command -v node >/dev/null 2>&1; then
  node --check "$WEB/style/public.js" >/dev/null 2>&1 \
    && ok "public.js 语法通过" || bad "public.js 语法错误"
fi

# ═══════════════════════════════════════════════════════════════════
# 14) 第 135 轮：主题脚本 localStorage 容错与无障碍标签同步
# ═══════════════════════════════════════════════════════════════════
for f in admin/view/default/common/head.html vhost/view/default/common/head.html; do
  grep -Fq 'function epThemeGet(){' "$WEB/$f" \
    && grep -Fq 'function epThemeSet(theme){' "$WEB/$f" \
    && grep -Fq "btn.setAttribute('aria-label', btnLabel);" "$WEB/$f" \
    && ok "$f 主题读写对 localStorage 异常兜底并同步 aria-label" \
    || bad "$f 主题脚本仍可能被 localStorage 异常中断"
done
for f in admin/view/default/common/head.html vhost/view/default/common/head.html; do
  grep -Fq "try { theme = localStorage.getItem('ep-theme') || 'auto'; } catch (e) {}" "$WEB/$f" \
    && ok "$f 首屏防闪烁脚本捕获存储访问异常" \
    || bad "$f 首屏主题脚本未捕获 localStorage 异常"
done

# ═══════════════════════════════════════════════════════════════════
# 15) 第 136 轮：全部密码输入框声明 autocomplete（防误填充/凭据串用）
# ═══════════════════════════════════════════════════════════════════
if WEB="$WEB" python3 - <<'PY'
import os, re, pathlib
web = pathlib.Path(os.environ['WEB'])
bad = []
for root in ('admin/view', 'vhost/view'):
    for p in (web / root).rglob('*.html'):
        t = p.read_text(errors='replace')
        for m in re.finditer(r'<input\b[^>]*\btype=["\']password["\'][^>]*>', t, re.I):
            if 'autocomplete=' not in m.group(0).lower():
                bad.append(str(p.relative_to(web)) + ':' + m.group(0)[:80])
raise SystemExit(1 if bad else 0)
PY
then
  ok "全部密码输入框均声明 autocomplete（防误自动填充与凭据串用）"
else
  bad "存在未声明 autocomplete 的密码输入框"
fi

# ═══════════════════════════════════════════════════════════════════
# 16) 第 139 轮：弹层标题语义关联与模态滚动锁
# ═══════════════════════════════════════════════════════════════════
grep -Fq "this.titleId = this.id + '-title';" "$WEB/style/dialog.js" \
  && grep -Fq "this.el.setAttribute('aria-labelledby', this.titleId);" "$WEB/style/dialog.js" \
  && grep -Fq "this.el.setAttribute('aria-label', '消息');" "$WEB/style/dialog.js" \
  && ok "弹层标题与 aria-labelledby 关联，空标题回退 aria-label" \
  || bad "弹层标题未与读屏语义关联"
grep -Fq "doc.documentElement.classList.add('ep-dialog-open');" "$WEB/style/dialog.js" \
  && grep -Fq "doc.querySelector('dialog.epdlg.epdlg-modal[open]')" "$WEB/style/dialog.js" \
  && grep -q '^html\.ep-dialog-open {' "$WEB/style/ep-theme.css" \
  && grep -Fq 'overscroll-behavior: contain;' "$WEB/style/ep-theme.css" \
  && ok "模态弹层打开锁住底层滚动且内容滚动不穿透" \
  || bad "模态弹层缺少滚动锁或滚动穿透未收敛"

# ═══════════════════════════════════════════════════════════════════
# 17) 第 140 轮：showModal 失败回退并撤回滚动锁
# ═══════════════════════════════════════════════════════════════════
if grep -Fq "doc.documentElement.classList.remove('ep-dialog-open');" "$WEB/style/dialog.js" \
  && grep -Fq "this.el.showModal();" "$WEB/style/dialog.js" \
  && grep -Fq "this.el.show();" "$WEB/style/dialog.js"; then
  ok "showModal 抛错时撤回滚动锁并回退非模态显示"
else
  bad "showModal 失败未撤回 ep-dialog-open，页面滚动会被永久锁死"
fi

# ═══════════════════════════════════════════════════════════════════
# 18) 第 141 轮：动态输出汇点收口（DOM XSS 与一次性密码残留）
# ═══════════════════════════════════════════════════════════════════
# 迁移进度行/结果行里的主机名、产品 ID、错误文案都来自远端或用户输入，
# 旧实现用 .html() / append(字符串拼接) 当 HTML 解析；改为 .text()/DOM 节点。
if not_has admin/view/default/migrate/addfrom.html '$('"'"'#progress'"'"').html(progress)' \
  && has admin/view/default/migrate/addfrom.html "\$('#progress').text(progress);" \
  && not_has admin/view/default/migrate/product.html "append('<p>产品ID" \
  && has admin/view/default/migrate/product.html "append(\$('<p>').text(" ; then
  ok "迁移进度/结果改用文本节点输出（DOM 防 XSS）"
else
  bad "迁移进度/结果仍把远端文本拼进 HTML"
fi
# 伪静态规则内容本身是用户维护的文本/正则，旧实现 .html() 回填会让规则里的
# <script>/<img onerror> 在编辑页执行；改为 .val() 纯文本回填。
has vhost/view/default/rewrite.html '$("#content").val(data.content);' \
  && not_has vhost/view/default/rewrite.html '$("#content").html(data.content);' \
  && ok "伪静态规则编辑以纯文本回填（防存储型 XSS）" \
  || bad "伪静态规则仍以 HTML 回填"
# 文件编辑弹层的 charset 来自列表/节点响应，旧实现直接拼进 value 属性，引号可闭合属性。
has vhost/view/default/webftp/utils.js "div.find('#charset').val(charset);" \
  && not_has vhost/view/default/webftp/utils.js "'<input name=\"charset\" type=\"hidden\" id=\"charset\" value=\"' + charset" \
  && ok "编辑弹层 charset 经 jQuery .val() 赋值（防属性闭合 XSS）" \
  || bad "编辑弹层 charset 仍拼进 HTML 属性"
# 一次性随机密码旧实现用 .html(data) 写入 #result 并长期停留页面，既可能被当 HTML
# 解析，也会被肩窥/截图/浏览器回退缓存长期看到；改为 .text() 且 60 秒后清除。
has admin/view/default/scripts/vhost.js '$r.text(data);' \
  && not_has admin/view/default/scripts/vhost.js '$("#result").html(data)' \
  && has admin/view/default/scripts/vhost.js "\$r.data('_epPwTimer', setTimeout(function() { \$r.text(''); }, 60000));" \
  && ok "随机密码以纯文本显示并在 60 秒后自动清除" \
  || bad "随机密码仍按 HTML 写入且长期停留页面"

printf '\n----------------------------------------------\n'
printf 'PASS=%d FAIL=%d\n' "$PASS" "$FAIL"
[[ "$FAIL" -eq 0 ]] || exit 1