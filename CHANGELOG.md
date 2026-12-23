# Changelog

本项目遵循 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.1.0/) 与
[语义化版本](https://semver.org/lang/zh-CN/)。发布由 `vX.Y.Z` 标签触发，
并校验 `runtime.php` 中的 `NEXPANEL_VERSION` 与标签一致。

## [Unreleased]

### Changed
- 低负载/可靠性（第152轮）：`framework/api/shell.api.php` 的数据库配额巡检由「每个站点遍历全部数据库用量」的 O(n²) 双重循环改为按库名建立索引的单次遍历（3000 站点自建基准约 415-538 ms 降至 0.57-0.84 ms，非生产基准）；用量缺失、非数字或负数时不再当作零用量误恢复站点，配额比较改用 `db_name`（为空回退站点名），暂停/恢复的状态变更结果统一写入日志，失败标记 `failed`。新增 `tests/php/round152_quota_test.php` 覆盖上述分支并接入 `make php-test`。
- 综合审计与发布复核（第151轮）：完成管理员/Vhost 安全边界、可靠性、低负载、模板转义、请求超时、批量与分页路径的定向审计；确认 SQL/ORDER BY/LIMIT 与 Shell 审计项无新增可利用注入，高危静态审计为 0。`make php-test`、`make ui-test`、`make kangle-test`、`make platform-test`、`make php-lint`、`make php8-audit`、`make sql-audit`、`make exec-audit` 均通过；`make test` 的 shellcheck 因环境进程被 `SIGKILL`（退出码 137）中断，未宣称全量通过。浏览器视觉验证因 Chrome DevTools MCP 服务不可用而 BLOCKED，未宣称浏览器 PASS。
- 可用性/安全/渲染/兼容性（第 150 轮）：统一管理端与 Vhost 公共壳层的 viewport、CSRF 元信息、键盘直达链接、主内容地标和文档收尾；补充统一焦点、窄屏、表格横向滚动与 reduced-motion 样式。公共 POST/JSON/表单入口增加重复提交锁、完成回调和页面恢复，提示统一走 Toast；首页节点/DNS 状态改用安全文本节点，节点请求增加 `fetch` 不可用时的 jQuery 回退并保留超时/JSON 解析。公共模板中的 CSRF token、主题 URL 和 phpMyAdmin 外链按上下文转义；`login_guard` 的计数文件读取限制为 8192 字节并验证大文件边界恢复。第150轮回归已接入 `Makefile` 与 `tests/kangle-test.sh`；PHP/UI/Kangle 检查结果见交付记录。浏览器视觉与交互验证因自动化后端不可用而 BLOCKED，未宣称浏览器 PASS。
- 可靠性/安全/低负载（第 149 轮）：限制 shell 标准输入与管理员日志尾部读取的最大字节数，防止异常输入造成无界内存增长；新增第149轮回归测试并接入 `Makefile` 与 `tests/kangle-test.sh`。
- 安全/抗投毒/抗劫持/可靠性/并发/UI/渲染（第 148 轮）：逐跳重定向校验与云元数据拒止、控制面
  主机与脚本权限加固、DNS 记录/TSIG/口令/白名单校验收紧、泛域名 Host 白名单保留、批量接口与
  服务端分页降负载、alert 原生化与模板转义：
  - `framework/api/remotestorage.api.php`：WebDAV 禁 curl 自动跟随，手动逐跳（301/302/303/307/308，
    最多 3 跳）并对每跳目标过 `ep_admin_http_target`；跨主机不再携带 Basic 凭据、写请求跨主机
    拒绝；`CURLOPT_RESOLVE` 固定解析结果；FTP/SFTP 拒绝云元数据主机；SFTP 私钥路径限定面板私有
    目录且拒绝 `..`/软链、不回显路径。
  - `framework/api/notify.api.php`：拆出 `httpOnce()`/`httpRequest()` 逐跳校验重定向，跨主机
    写请求拒绝、跨主机剥离 Authorization/Cookie、最多 3 跳，错误信息脱敏目标地址。
  - `framework/api/healthprobe.api.php`：`resolveRedirect()` 仅允许同主机同端口跳转，拒绝云
    元数据主机；响应体与 Location 长度设上限。
  - `admin/control/bind.ctl.php`：`bindInstall()` 校验脚本 realpath/属主 root/不可组写/非软链；
    `framework/api/bind.api.php`：TSIG `algorithm` 由 hmac-md5 升为 hmac-sha256、`publish_locks`
    路径带尾斜杠、dig/rndc 参数 `escapeshellarg`。
  - `framework/api/record.api.php`：`normalizeRecord()` 按类型校验 A/AAAA/CNAME 值，ttl/prio 严格
    数字；`framework/api/cron.api.php`：`delAll()` 先校验站点名、删库失败保留 XML。
  - `framework/api/httpauth.api.php`：口令 8-128 位、至少两类字符且拒绝单一重复字符；`whitelist.api.php`：
    `validateUrl()` 仅允许 http/https scheme；`hsts.api.php`：`checkSslPort()` 按逗号拆分要求
    `数字+s`；`geo.api.php`：`checkDataFile()` 读取上限 65536。
  - `framework/api/secpreset.api.php`：`hostAllowPattern()` 遇 `*`/`*.` 仅跳过该行，同行明确域名
    仍生成 Host 白名单（防止泛配置清空白名单导致 Host 缓存污染）。
  - `admin/control/backup.ctl.php`、`backupremote.ctl.php`、`slave.ctl.php`：测试/探测入口统一
    主机字符白名单 + `ep_is_admin_http_url` 元数据拒止，SFTP 私钥路径与 S3 Bucket 格式校验。
  - 并发/低负载：`slave.ctl.php` 新增 `checkSlaveBatch()` 与 `servers/pagelist.html` 初始批量状态
    检测；`vhost/control/domain.ctl.php` 新增 `addBatch()`/`addOneRow()` 与 `js/domain.js` 单次
    POST 批量绑定（最多 200 行、逐行结果）；`scripts/vhost.js` 批量操作全部改 POST（`_ep_batch_run`）；
    `flow.lib.php getAll($offset)`/`countAll()` + `flow.ctl.php`/`flow/sort.html` 分页（兼容三参桩类、
    count 上限 500）；`vhostwebapp.dao.php getPage()` + `webapp.ctl.php`/`webapp/show.html` 分页；
    `webftp.ctl.php` 列表上限 1000 条并 `truncated` 提示；`filemanager/utils.js` 渲染截断提示行。
  - UI/渲染：`scripts/func.js` 统一 `ep_alert()` 走 `epToast`、`dlog.content()` 强制字符串；
    `dnsdomain.js`/`domain.js`/`rewrite.js`/`gzip.html` 去 `alert`、写操作改 POST、encodeURIComponent、
    修复 `help()` 变量声明顺序；`head.html` 输出 `csrf-token` meta 与转义 `<title>`；`style/csrf.js`
    与 `admin/view/default/common/csrf.js` 同步；`ep-theme.css` 补充 `.ep-text-warn`/`.ep-page-info`。
- 安全/抗投毒/抗劫持/可靠性/渲染（第 147 轮）：管理员目标 URL 校验补全、whmshell 命令注入汇聚点
  白名单、恢复路径穿越封堵、远端存储 SFTP 协议/响应体/事务加固、DNS API 端到端校验与 TXT 转义、
  ACME 节流凭据脱敏、备份/定时任务软链与通配符加固：
  - `framework/lib/urlguard.php`：新增 `ep_admin_http_target()` / `ep_is_admin_http_url()` ——
    面向管理员配置类目标（内网自建 S3/MinIO、WebDAV、PDNS、迁移节点）：允许私网/回环，强制
    拒绝云元数据 `169.254.169.254` 与 `fd00:ec2::254`、userinfo、非 HTTP(S)、非法主机/端口，
    保留 A+AAAA 全量解析；与公网模式 `ep_http_target()` 明确区分。
  - `framework/api/shell.api.php`：`whmshell()` 统一校验 `$call` 模板名白名单
    (`[a-z0-9_]{1,32}`)、`$vh` 拒绝控制字符/空白/引号/`$`/反引号/`\`/`;&|<>`/`..`（不收紧到
    ASCII 以免误拒合法站点名）、属性键名 `[a-z0-9_]{1,32}` 与属性值元字符白名单；
    `sync_host_flow()` 日志不再打印带 v2 签名的完整请求 URL，只输出 `scheme://host:port (signed)`。
  - `framework/api/restore.api.php`：`restore()` 入口对 `$dir` 做
    `^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$` + 拒绝 `..` 校验（原值拼进 `ftp_dir/dir` 与
    `backup_dir.$dir` 可穿越目录）；`wgetFtpfile()` 拒绝 `$dir`/`$file` 含 `..` 与路径分隔符；
    `acquireLock()` 锁文件预置软链拒绝；`shellResult()` 调 `getCode()` 前校验 `method_exists`。
  - `framework/api/remotestorage.api.php`：SFTP `request()` 移除缺常量回退 `CURLPROTO_ALL`（常量
    缺失直接报错）；非下载分支改 `CURLOPT_RETURNTRANSFER=false` + `CURLOPT_WRITEFUNCTION` 累积、
    16MiB 上限超限判失败、错误消息不回显 `curl_error` 原文；`saveRecord()` 把 `UPDATE active=0`
    与 `INSERT` 包进同一事务（避免并发保存全不 active 或双 active）；FTP/SFTP 主机地址字符白名单；
    SFTP 私钥路径拒绝 `..`/软链且错误串不拼回显 `$this->key`；WebDAV/S3 端点经
    `ep_is_admin_http_url` 驳回元数据与 userinfo；`safePath()` 折叠 `..` 段不越根。
  - `framework/api/notify.api.php`：`checkUrl()` 拒绝云元数据地址（含 `169.254.169.254` /
    `fd00:ec2::254`）与 `ep_is_admin_http_url` 非法 URL（仍允许 `host.docker.internal` 等内网渠道）。
  - `framework/api/dnsapi.api.php`：`pdns_api` 的 `PDNS_Url` 与 `http()` 每一跳（含协议相对
    `//` 重定向）都经 `ep_is_admin_http_url` 校验；`pdns_txt` TXT 内容转义反斜杠/双引号后再加引号；
    阿里云 `SignatureNonce` 改用 `random_bytes`（UUID 形态，不可预测不重复）；`apilog` 写日志前拒绝软链。
  - `framework/api/acmethrottle.api.php`：`recordFail()` 落库/回显前经 `maskErrorText()` 脱敏
    （URL userinfo、`?token=/signature=/key=`、JSON 凭据字段、≥40 位随机串）；`clear()` 空域名
    需显式 `$all=true` 才允许清空全部（防漏参误清）。
  - `admin/control/restore.ctl.php`：`restore()` 空目录不写 `backup_now_dir`、移除 `'aaaa'` 占位、
    给出中文提示；`api/control/cert.ctl.php` 自定义 ACME directory 经 `ep_is_admin_http_url` 驳回
    元数据地址；`framework/api/certtask.api.php` `docFile()` 拒绝 `doc_root` 软链、`install_cron()`
    对 php/runner 路径 `escapeshellarg`；`framework/api/backup.api.php` `@mysql.nb.txt` 列表文件
    参数转义、etc 目录 `realpath` 后 `escapeshellarg($etc_real).'*'`、锁文件拒绝软链；
    `framework/api/admincron.api.php` `appendLog()` 拒绝软链日志文件。
  - 回归：新增 `tests/php/round147_audit_hardening_test.php`（39 PASS）并注册到 `Makefile`。
- 安全/可用性/抗劫持/渲染（第 146 轮）：SSO 失败即作废会话密钥、远端存储与通知超时兜底、
  带凭据/签名的服务端请求禁止跟随 30x、售卖用户名检查 URL 编码：
  - `admin/control/sso.ctl.php` / `vhost/control/sso.ctl.php`：`login()` 验签失败同样
    `unset` 本端 `sess_key_admin` / `sess_key_vhost`（一次性交接只允许一次尝试，
    原先失败保留密钥可对同一令牌重放猜测签名直到会话过期）。
  - `framework/api/remotestorage.api.php`：SFTP / WebDAV / S3 三处 `request()` 对
    `timeout` 为 0/负数/非数字统一兜底 300s（libcurl `CURLOPT_TIMEOUT=0` 表示永不超时，
    远端挂死会永久占住 FPM worker）；WebDAV 显式 `CURLOPT_UNRESTRICTED_AUTH=false`。
  - `framework/api/notify.api.php`：`httpRequest()` 总超时收敛到 10s 下限 / 60s 上限；
    curl 分支加 `CURLOPT_UNRESTRICTED_AUTH=false`（跨主机重定向不得携带预置鉴权头）；
    allow_url_fopen 退路分支与 `healthprobe.api.php` 流封装退路分支均改为
    `follow_location => 0`（保留 `max_redirects => 3` 字面）。
  - `framework/lib/whm.lib.php`：`WhmClient::call()` 强制 `http.follow_location = 0`
    （带 `Authorization` 头，避免被控节点 302 把 Basic 凭据带到第三方主机）；
    `framework/lib/whmdom.lib.php`、`framework/api/shell.api.php`（`sync_host_flow`）、
    `framework/api/cdn.api.php`（`sync`）均改为 `'follow_location' => 0`
    （请求 URL 带 v2 签名，不随 30x 转发）。
  - `admin/view/default/vhostproduct/sell.html`：用户名检查 `ajaxCheckUser` 查询串参数
    补 `encodeURIComponent`，修复含 `# & +` 用户名被截断导致误报「可用」。
  - 回归：新增 `tests/php/round146_audit_hardening_test.php`（15 PASS）。
- 可用性/安全/渲染（第 145 轮）：全局 AJAX/fetch 超时兜底、售卖表单属性转义、
  防 CC 挑战页跨源资源策略补齐：
  - `style/csrf.js` 与 `admin/view/default/common/csrf.js`：`$.ajaxPrefilter` 对所有未显式
    声明 `timeout` 的请求补默认 15s 超时——网络/网关挂起时请求不再永久等待、弹层/按钮
    不再卡死、浏览器并发连接不被挂起请求占满；长操作（打包 120s、探测 45s/60s）已显式
    声明的值不受影响；`HTMLFormElement.prototype.submit` 注入等既有钩子原样保留。
  - `style/common.js`：`ep_post_json()` 内置 AbortController 15s 超时，超时/失败
    回调必定触发并区分「请求超时，请刷新后重试」文案。
  - `admin/view/default/vhostproduct/sell.html`：运行用户/组输入框 `{{$vhost.uid}}`、
    `{{$vhost.gid}}` 补 `|escape`，堵住单引号属性上下文注入。
  - `framework/api/secpreset.api.php`：防 CC 挑战页响应头补齐
    `Cross-Origin-Resource-Policy: same-origin`（防跨源嵌入/侧信道读取），
    保持「不含 `]]>`」CDATA 安全约束与既有 CSP/COOP 头不变。
  - 回归：新增 `tests/php/round145_audit_hardening_test.php`（9 PASS）。
- 安全/可靠/预设/渲染（第 144 轮）：DNS 凭据 AEAD 加密与对外请求加固、计划任务 SSRF 防护、
  安全/CDN 预设收尾同步、`X-Forwarded` 污染头补齐与全站 UI 流畅性优化：
  - `framework/api/dnsapi.api.php`：凭据密文优先 AES-256-GCM（16B IV+16B 认证标签，
    保留 `enc:` 前缀并兼容读取历史 CBC 与 `encg:` 前缀，篡改后认证失败回退 CBC 亦失败返回空串）；
    `http()` 改为手动逐跳重定向（`CURLOPT_FOLLOWLOCATION => false`、上限 3 跳、301/302/303
    改 GET 丢 body、307/308 保留、跨 origin 剥离 `authorization`/`x-api-key`/`x-auth-token`/
    `cookie`/`proxy-authorization`、4MiB 响应体上限）；华为云 region 白名单回退默认区；
    Namesilo 改用 POST + urlencoded 避免 API Key 进日志；`saveCredential` 校验 PowerDNS URL
    与 Server ID；`http()`/`hw_token()` 对 `curl_init()` 失败结构化返回。
  - `framework/api/admincron.api.php`：`runUrl()` 首行与每次重定向均经 `validTaskUrl()`
    校验（仅 http(s)，拒绝 localhost/*.local/*.internal/metadata.google.internal 与
    内网/保留段 IP），`follow_location => 0`、`max_redirects => 3`、`stream_get_contents`
    限 1MiB，仅 2xx 视为成功；新增 `resolveRedirectUrl()`。
  - `framework/api/secpreset.api.php` / `framework/api/cdnpreset.api.php`：`applyAll()`
    统计 `features_failed` 并纳入 success 判定；`applyForNewVhost()` 生效后触发
    `vhost::updateVhostSyncseq` 与 CDN 边缘防护合并 + `cdnPrimary::sync_all`（部分失败明确报错）；
    新增 `X-Forwarded` 旧别名转发头污染拦截链（Web 与 CDN 边缘同步）。
  - 前端安全与流畅性：`style/dialog.js` 内容改为 `template` 惰性解析 + `sanitizeHtml()`
    （移除 script/style/iframe/object/embed/link/meta/base 与 `on*`、`javascript:` 等属性），
    `html()/text()` 统一走净化/textContent；`style/public.js` 新增带 15s 超时与 CSRF 注入的
    `function_checkon()` 并保留旧拼写别名；`manynode.js` 批量检测改为异步队列 + `data-node`
    定位 + `a=testNode` POST；`filemanager/utils.js` 写请求统一 `postJson()` 超时兜底 +
    路径样式类；`main.html` 进度条改 `transform:scaleX()` 合成层与请求 `AbortController`；
    `admincron/list.html` 日志弹层补齐 `aria-*`、焦点回归、请求 abort 与关闭清理；
    `migrate/addfrom.html` 轮询指数退避且修复错误分支调用未定义 `showMsg`；
    `style/ep-theme.css` 毛玻璃仅在弹层可见时启用、进度动画走 `transform`、静音偏好下背景
    `fixed` 降载；`health/list.html` 行内 `data-health-*` 回填编辑表单。
  - 回归：新增 `tests/php/round144_audit_hardening_test.php`（26 PASS）。
- 安全/稳定/渲染（第 143 轮）：对外请求与探测边界主机名校验、协议收敛与低端设备渲染降载：
  - `framework/api/notify.api.php` 与 `framework/api/healthprobe.api.php`：
    Webhook / Telegram API Base / HTTP 健康探测 URL 在配置校验与执行前均新增严格主机名校验
    （IPv6 字面量须为合法地址、IPv4 用 `FILTER_VALIDATE_IP`、域名按长度 ≤253 与 RFC1123
    标签正则逐段校验），拒绝畸形/含非法字符主机；curl 分支显式限定
    `CURLOPT_PROTOCOLS`/`CURLOPT_REDIR_PROTOCOLS` 为 HTTP|HTTPS（不可用时关闭重定向），
    沿用流式回退重定向上限 3；移除 PHP 8.5 已弃用的 `curl_close()` 调用。
  - `style/ep-theme.css`：`.ep-stat-card` 加入 `content-visibility: auto` 与
    `contain-intrinsic-size: auto 120px`，屏幕外卡片跳过渲染；`prefers-reduced-motion`
    下关闭头部/侧栏/弹层/吐司等 `backdrop-filter` 并放开内容可见性。
  - `style/public.js`：旧浏览器无 IntersectionObserver 分支的滚动显隐监听改为
    `requestAnimationFrame` 合帧 + 状态缓存，保持 passive 监听。
  - 回归：新增 `tests/php/round143_audit_hardening_test.php`（13 PASS）。
- 安全/可用性/渲染（第 142 轮）：CDN 边缘 Host 注入黑名单严格化、模板 PHP 8 告警消除、
  过渡属性收敛与进度条 rAF 合帧：
  - `framework/api/cdnpreset.api.php`：`Host` / `X-Forwarded-Host` /
    `X-Forwarded-Server` 三类伪造 Host 头黑名单原使用宽松的
    `[A-Za-z0-9._-]{0,251}` 标签与 `[0-9]{1,5}` 端口，可被 `a..b`、首尾连字符、
    超长标签或 `:0` / `:65536+` 畸形 Host 绕过并污染绝对 URL/缓存键；现统一复用
    Web 预设同款严格标签 `$cdnHostLabel`（`[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?`）
    与 `$cdnPortNum`（仅 1-65535），与 `secpreset` 的 `hostGuard` 口径一致。
  - `admin/view/default/common/head.html`：`$smarty.get.c` / `$smarty.get.a` 直接比较
    在 PHP 8 访问无参数页面时触发 `Undefined array key` 告警，改为 `|default:''` 兜底。
  - `style/ep-theme.css`：7 处 `transition: all 0.15s ease` 收敛为具体属性
    （background-color / color / border-color / box-shadow），消除悬停/聚焦时全属性
    过渡的样式重算与合成层抖动；减少低端设备滚动掉帧。
  - `style/public.js`：顶部导航进度条由 180ms `setInterval` 改为 `requestAnimationFrame`
    帧合批 + 120ms 节流，后台标签页自动暂停，降低 CPU 唤醒与主线程排队。
  - 回归：新增 `tests/php/round142_audit_hardening_test.php`（13 PASS）。
- 安全（第 141 轮）：站点可写目录内的 root 面板临时文件全面防软链写穿/防短写，日志与配置原子落盘，
  UI 文本注入与一次性随机密码残留修复：
  - 站点目录临时文件（站点用户可写，root 面板写入）：`cdnSlave.api.php` 的 CDN access 同步、
    `vhost/control/webftp.ctl.php` 在线文件编辑、`framework/lib/webftp.lib.php` 站点上传由可预测
    `tempnam`/固定名改为 `random_int` 随机名 + `is_link` 拒绝 + `fopen('xb')` 独占创建 + 分块写满
    （补写短写字节并校验 `fflush`/`fclose`），失败关闭不退回直写目标；上传拷贝循环补写短写。
  - `framework/api/dnssync.api.php` 的 `ip.conf` 由 `tempnam` + 单次 `file_put_contents` 改为随机
    临时名 + 软链拒绝 + `'xb'` + 分块写满 + 长度/flush/close 校验后再 `checkConf` 与 `rename`。
  - 日志/配置写入短写与并发：`dnsapi.api.php` 日志截断重写分块写满；`admincron.api.php` 轮转
    重写短写时退回重写本次新行而非静默留下半截日志；`process.api.php` whm 配置分块写满并校验；
    `acmessl.ctl.php` 诊断日志与 `filemanager.api.php` 扫描标记改走 `ep_write_file_atomic`。
  - 其余原子写（`utils.api.php` writeConfig/writeDomainConfig、`cdn.ctl.php` 两处 access 配置、
    `dns.ctl.php` 同步 IP、`remotestorage.api.php` 安装 cron 与本地探针、`bind.api.php`
    named/zone/record 写入、`cdnPrimary.api.php`、`modules/php/php.php`、`phpset.ctl.php`）
    统一为随机名 + 软链拒绝 + `'xb'` 独占 + 分块写满 + 原子替换。
  - UI：迁移进度/结果、伪静态编辑回填、charset 隐藏域改用 `.text()`/`.val()` 防 DOM XSS；
    随机密码结果改用 `.text()` 并 60 秒后自动清除（防肩窥/截图/回退缓存残留）。
  - 回归：新增 `tests/php/round141_audit_hardening_test.php`（38 PASS）。

### Added
- 安全：预设深化漏洞利用/污染载荷拦截与抗劫持/CDN/DNS 加固：
  - Web 预设新增 `exploit_guard`（严格 17 项 / 均衡 16 项）：新表 `!sec_preset_exploit`
    挂载 BEGIN，写入 7 条 deny 链，对 GET/POST 参数值、参数名、URL 路径及 Cookie/
    Referer/User-Agent/X-Forwarded-For 头扫描 JNDI/Log4Shell（含 `${lower:j}` 等混淆）、
    `php://`/`data://`/`phar://` 等封装器、命令注入、`/etc/passwd` 等敏感文件读取；
    正则不含引号/尖括号/`&`/`]]>`，可安全写入 Access XML。
  - Web 预设路径污染/配置暴露/上传/响应头加固：`path_guard` 新增双编码分隔符混合穿越
    （`..%2f`/`..%5c`/`%252f`/`%255c`）、Overlong/Unicode 编码（`%c0%ae`/`%e0%80%ae`/
    `%u002e`/`%uff0e`）；`expose_guard` 扩展 `.idea`/`.vscode`/`__pycache__`/`.ssh`/
    `id_rsa`/`.aws/credentials`/`.npmrc`/`.bash_history` 与 Spring `actuator/*`、
    `server-status`/`server-info`/`_profiler/phpinfo`；上传规则补充分号/`::$DATA` 绕过与
    `.htaccess`/`.htpasswd`/`.user.ini`/`web.config` 执行配置上传拒绝；SQL 正则补充
    `order by N`/`@@version`/`dumpfile`/`LOAD DATA LOCAL`/`procedure analyse` 等；
    扫描器 UA 增加 feroxbuster/ffuf/w3af/skipfish/joomscan/droopescan/dalfox/arjun；
    响应链补充 `X-Frame-Options: SAMEORIGIN` 防点击劫持。
  - CDN 边缘防护扩展为 16 项：`!sec_cdn_edge` 新增危险上传 `secpreset_cdn_upload_v1`、
    携带 Cookie 动态请求绕过共享缓存 `secpreset_cdn_req_cookie_nocache_v1`、漏洞利用载荷
    拦截（参数/路径/Cookie/Referer/User-Agent 5 链聚合为 `exploit` 特性）；`paths`
    补充双编码/Overlong 穿越与 `.htaccess`/`composer.json`/`actuator`/`server-status`
    暴露拦截；全局响应链补充 `X-Frame-Options: SAMEORIGIN`。
  - 预设版本标记升级为 `secpreset_version_v4` / `secpreset_cdn_version_v4`，旧版站点/
    边缘节点再次应用时通过 `editChain` 自动刷新既有链并补齐新链。
  - DNS 预设严格/均衡档均启用 `minimal-any yes;` 与 `max-udp-size 1232;` 压缩 ANY 并
    限制 UDP 报文放大（新增 `amplification_guard` 特性，严格 10 项 / 均衡 8 项）。
  - 宿主 `lib/security.sh` 严格预设新增 `kernel.yama.ptrace_scope = 1`、
    `kernel.perf_event_paranoid = 3`、`vm.mmap_min_addr = 65536` 降低 ptrace/perf/空指针
    映射提权与内存窃取面。
  - 后台安全页文案同步说明漏洞利用载荷、部署元数据扩展、X-Frame-Options、CDN 边缘
    上传/Cookie 绕缓存与 DNS 防放大能力。
  - 回归：`security_preset_test` 100 PASS、`security_preset_ext_test` 58 PASS、
    `security-test.sh` 89 PASS。
- 安全：预设新增部署配置文件暴露防护，宿主严格基线新增 FIFO/普通文件篡改防护：
  - Web 预设新增 `expose_guard`（严格 16 项 / 均衡 15 项）：在 `!sec_preset_deny` 写入
    `secpreset_expose_guard_v1`（`acl_reg_path` 拒绝 `.DS_Store`、`Thumbs.db`、`.htaccess`、
    `.htpasswd`、`.user.ini`、`.dockerignore`、`.editorconfig`、`composer.json/lock`、
    `package.json`/`package-lock.json`、`yarn.lock`、`web.config`、`Dockerfile`、
    `docker-compose.yml/yaml` 的公开下载），减少依赖清单与部署元数据泄露；版本升级时随
    既有预设链自动刷新。
  - 宿主 `lib/security.sh` 严格预设 sysctl 基线新增 `fs.protected_fifos = 2` 与
    `fs.protected_regular = 2`，防止非特权用户在共享可写目录预置 FIFO/普通文件诱导特权
    进程读写（Linux 4.19+；旧内核忽略该键不影响启动）。
  - 回归：`security_preset_test` 88 PASS、`security-test.sh` 86 PASS。
- 安全：预设深化抗污染/抗劫持（X-Forwarded-Host 校验、编码路径穿越、双扩展名上传与路径 SQL 注入）：
  - `X-Forwarded-Host` 污染校验：Web 预设在 `!sec_preset_deny` 新增
    `secpreset_poison_xfwdhost_v1`（双模型 AND：请求头存在且不匹配绑定域名白名单才拒绝，
    请求头缺失直接放行），阻断伪造转发 Host 污染绝对 URL/缓存键/路由；域名变更时
    `refreshHostGuard()` 同步刷新/移除该链，通配域名或无绑定域名站点跳过避免误封。
  - 上传规则加固：`mark_post_file` 正则扩展为匹配脚本后缀后的尾点、空格、`%` 与任意
    双扩展名（`shell.php.` / `shell.php ` / `shell.php.jpg` / `shell.php%00.jpg` 均拒绝），
    同时保持普通静态文件放行。
  - 路径穿越规则加固：Web `path_guard` 与 CDN 边缘 `paths` 新增混合/双重编码穿越特征
    （`(%2e|.){2}` 段、`%252e`、`%2e%2f`、`%2e%5c`、`%2f%2e`、`%5c%2e`），
    防止 URL 解码差异绕过敏感路径规则。
  - URL 路径 SQL 注入：`!anti_sql` 新增 `secpreset_sql_path_v1`（`acl_reg_path`），
    覆盖直接拼入路径的 SQL 注入探测。
  - 预设版本标记升级为 `secpreset_version_v3` / `secpreset_cdn_version_v3`：旧版本下发
    站点/边缘节点再次应用时通过 `editChain` 自动刷新上传/路径/边缘等既有链内容。
  - 回归：`security_preset_test` 86 PASS、`security_preset_ext_test` 51 PASS。
- 安全：预设深化请求头 SQL 注入扫描，宿主严格基线新增 ARP 抗污染加固：
  - Web 预设 `!anti_sql` 在 Cookie SQL 扫描之外新增 `Referer`、`User-Agent`、
    `X-Forwarded-For` 三个请求头的 SQL 注入扫描链（`secpreset_sql_referer_v1` /
    `secpreset_sql_ua_v1` / `secpreset_sql_xff_v1`，与 GET/POST 值使用同一注入正则），
    版本升级时随既有链自动刷新。
  - 宿主 `lib/security.sh` 严格预设 sysctl 基线新增 ARP 欺骗/代理 ARP 抗污染项：
    `arp_ignore=1`（仅回应目标为本机接口地址的 ARP）、`arp_announce=2`（宣告最佳本地
    地址）、`proxy_arp=0`（禁止主机充当跨网段代理 ARP 跳板），同时覆盖 all 与 default。
  - 安全页文案补充请求头 SQL 扫描说明。
  - 回归：`security_preset_test` 83 PASS、`security-test.sh` 84 PASS。
- 安全：预设增加版本升级迁移、Host 白名单正则加固与指纹隐藏扩展：
  - 预设版本升级自动刷新：Web 预设新增 `!sec_preset_meta` 版本标记链
    `secpreset_version_v2`，CDN 边缘新增 `!sec_cdn_edge_meta` 版本标记链
    `secpreset_cdn_version_v2`。已由旧版预设下发（有旧链但缺版本标记）的站点/边缘节点
    再次应用时，通过 `editChain` 原子刷新所有既有预设链到当前规则内容（新增/调整的
    防护头、路径正则、阈值等立即生效，不再因同名链已存在而被跳过），随后恢复零写链/
    零同步幂等；标记表不挂 BEGIN，不参与请求匹配。
  - Host 白名单正则加固：端口仅允许 `1-65535`（拒绝 `:0`、`:65536+` 等非法端口）；
    泛域名 `*.example.com` 使用严格域名标签正则（拒绝连续点、首尾连字符等畸形 Host），
    绑定域名同样做标签校验后再加入白名单。
  - 指纹隐藏扩展：Web 站点与 CDN 全局响应链新增移除 `X-AspNet-Version`、
    `X-AspNetMvc-Version`、`X-Generator`、`X-Runtime`（与既有 `Server` /
    `X-Powered-By` 一并下发，`force=0` 安全头不覆盖已有值）。
  - 安全页文案同步说明端口范围、扩展指纹隐藏与旧版规则自动刷新。
  - 回归：`security_preset_test` 81 PASS、`security_preset_ext_test` 51 PASS。
- 安全：预设新增「防国内屏蔽/抗劫持」与路径污染防护：
  - Web 预设新增 `path_guard`（严格 15 项 / 均衡 14 项）：在 `!sec_preset_deny` 写入
    `secpreset_path_guard_v1`（`acl_reg_path` 拒绝 `../`、`%2e%2e`、`%00`、`%5c`
    路径穿越/空字节/反斜杠污染），阻断路径解析差异绕过敏感路径规则。
  - Web 预设新增 `anti_block`（防国内屏蔽/抗劫持）：response BEGIN 写入
    `secpreset_resp_hsts_v1`（`Strict-Transport-Security: max-age=31536000`，`force=0`
    不覆盖既有头）与 `secpreset_resp_hardening_v1`（移除 `Server` / `X-Powered-By`
    版本指纹，补充 `X-Content-Type-Options: nosniff` 与 `Referrer-Policy:
    strict-origin-when-cross-origin`）；站点启用 SSL 端口时写入 request BEGIN
    `secpreset_https_redirect_v1`（`mark_url_rewrite` 301 将 http:// 强制跳转 https://），
    降低明文 HTTP 劫持、运营商插码与按 URL 关键词阻断风险，纯 HTTP 站点不写跳转避免误伤。
  - CDN 边缘防护扩展为 13 项：路径敏感链补充 `../`、`%2e%2e`、`%00`、`%5c` 拦截；
    全局 response 表 `!sec_cdn_edge_resp` 新增 `secpreset_cdn_resp_hardening_v1`
    （移除 `Server` / `X-Powered-By`、补充 nosniff / Referrer-Policy），与 Set-Cookie
    防缓存链共同降低 CDN 缓存污染与指纹识别阻断风险。
  - DNS 预设严格/均衡档新增 `allow-update { none; };`（`update_restrict` 特性），显式
    禁止动态更新，防止未授权 DNS 记录注入/污染；严格档 9 项、均衡档 7 项特性。
  - 后台安全设置页文案同步说明防屏蔽/抗劫持、路径穿越拦截、CDN 指纹隐藏与 DNS 禁更新。
  - 回归：`security_preset_test` 77 PASS、`security_preset_ext_test` 49 PASS。
- 安全：深度完善预设安全保护并新增防污染攻击防线（参数污染 / Cookie 注入 / 方法覆盖头 / 响应与 DNS 缓存污染）：
  - Web 预设新增 `param_guard` 功能（严格 13 项 / 均衡 12 项）：在 `!sec_preset_limit`
    写入 `mark_param_count`（`max_count` 严格 128 / 均衡 256，GET+POST 同时生效）限制
    参数炸弹与 HTTP 参数污染（HPP）；`!anti_sql` 新增 `secpreset_sql_name_v1`
    （`acl_reg_param` 校验参数名）拦截参数名 SQL 注入，以及 `secpreset_sql_cookie_v1`
    （`acl_header Cookie`）扫描 Cookie 头 SQL 注入。
  - 污染头拦截扩展至 `X-HTTP-Method-Override`、`X-Method-Override`、`X-HTTP-Method`、
    `X-Original-Host`（Web 预设与 CDN 边缘表同步覆盖），阻断方法覆盖绕过与 Host 覆盖
    污染；Web 预设新增请求侧 `secpreset_req_cookie_nocache_v1`，携带 Cookie 的动态请求
    （静态资源后缀除外）标记 `mark_flag no_cache/no_disk_cache` 绕过共享缓存，防止个性化
    响应写入共享缓存造成缓存投毒/用户串号。
  - CDN 边缘新增全局响应访问表 `!sec_cdn_edge_resp`（作用于 `Access(null,'response')`），
    对 `Set-Cookie` 响应统一打 `nocache,nodiskcache`；边缘防护扩展为 12 项。
  - DNS 严格/均衡预设新增 `allow-query-cache { none; }`、`additional-from-auth no;`、
    `additional-from-cache no;` 防 DNS 缓存污染与附加段数据泄露/放大；严格档增加
    `max-cache-ttl 3600;`、`max-ncache-ttl 3600;` 限制污染缓存存活时间。
  - 档位切换通过 `editChain` 原子更新参数上限；安全页文案同步说明新增防护。
  - 回归：`security_preset_test` 70 PASS、`security_preset_ext_test` 46 PASS。
- 新增「预设安全保护」一键严格防御（默认档）：
  - 管理端「安全设置」页新增预设卡片，一键为全部非 CDN 站点下发 Kangle 访问控制链：
    防 CC（严格 20 次/10 秒 + JS 跳转挑战 + 静态资源后缀白名单）、SQL 注入参数拦截
    （`mark_param`：union select / outfile / information_schema / sleep 等）、危险脚本
    上传拦截（`mark_post_file`：php/phtml/jsp/asp 等）、敏感路径拒绝（`.git`/`.svn`/
    `.hg`/`.env`/备份后缀，经 `acl_reg_path`）。预设链使用固定唯一名称，幂等且不覆盖
    既有自定义链；重复应用零新增写链、零引擎同步；单链失败如实返回并汇总失败站点，
    不虚报成功。策略写入 `security_preset_mode/time`（单事务 `addMany`），后续
    `VhostAPI::addVhost` 新建站点自动套用（失败只告警不阻断建站）；支持 strict /
    balanced / off（关闭仅停止新站自动套用，保留既有规则）。
  - 宿主侧 `security.sh` 新增 `--preset strict|balanced`（`--preset strict` 强制严格
    模式），严格基线补充 DDoS/CC 连接与 SYN 队列加固：`tcp_syn_retries=2`、
    `tcp_synack_retries=2`、`tcp_max_syn_backlog=4096`、`somaxconn=4096`、
    `netdev_max_backlog=5000`、`tcp_fin_timeout=30`、keepalive 清理参数；新增
    `make security-preset` 一键严格防御入口（内核基线 + BBR + fail2ban）。
  - 回归：`security_preset_test` 45 PASS、`security_preset_ctl_test` 14 PASS、
    `security-test.sh` 78 PASS。
- 深度优化 Web/CDN/DNS 预设安全保护：
  - Web 严格/均衡预设新增连接层 DDoS 频率上限（`!sec_preset_limit` 的
    `acl_ip_rate`：严格 600 次/10 秒、均衡 1200 次/10 秒，组合静态后缀
    `acl_file_ext revers=1` 排除 css/js/图片/字体）、危险 HTTP 方法
    TRACE/TRACK/CONNECT 拒绝、扫描器 User-Agent（sqlmap/nikto/nuclei 等）拦截；
    SQL 注入正则补充报错注入（extractvalue/updatexml）与恒真式（or/and 1=1）。
  - 新增 CDN 预设安全保护（`CdnpresetAPI`）：对全部 CDN 同步站点套用对应档位
    Web 防护、写入本机 host 级 `!sec_cdn_edge` 边缘防护表（方法/扫描器/敏感路径）
    并触发 `cdnPrimary::sync_all` 下发节点；幂等、部分失败如实汇总；新增
    `VhostDAO::listCdnSyncSiteNames()` 单列查询；新站建站后按 `cdn_preset_mode`
    自动套用；`hostcdn::addHostcdn` 新增域名/目标/端口白名单校验防配置注入。
  - 新增 DNS（BIND）预设安全保护（`DnspresetAPI` + `BindAPI`）：严格/均衡档关闭
    递归与任意 AXFR、限制查询 ACL、隐藏 version、开启 minimal-responses；严格档
    额外启用 BIND RRL `rate-limit`（responses/nxdomains/errors/referrals 5/s、
    slip 2）缓解 DNS 反射/放大攻击；`applySecurityPreset()` 保留现有 rndc secret、
    临时文件 named-checkconf 校验后原子替换并 `rndc reconfig` 重载，BIND 未安装/
    未初始化返回 pending，初始化生成 named.conf 自动读取 `dns_preset_mode`。
  - 后台「安全设置」页新增 CDN 预设、DNS 预设卡片与「一键开启全套严格防御
    （Web + CDN + DNS）」按钮；三个新动作均强制 POST、释放文件会话锁、单事务
    保存对应 mode/time 并写审计，失败不虚报；新增 3 个慢动作会话锁探针。
  - 回归：`security_preset_test` 45 PASS；`security_preset_ext_test` 38 PASS；
    `security_preset_full_ctl_test` 21 PASS；`polling_session_lock_test` 430 PASS。
- 新增「NextPanel Signature 2026」视觉层：深空墨蓝侧栏、香槟金细节、玻璃顶栏、
  分层卡片与更清晰的标题层级，并覆盖深色模式、窄屏与减少动态效果偏好。
- 语言包扩展至十种：简体中文、繁體中文、日本語、한국어、Español、Français、
  Deutsch、Português、Русский、English；新增语言注册表与标签归一化，
  未翻译词条自动回退英文，后台顶栏与登录页提供多语言下拉切换。
- 真实容器冒烟新增面板安全响应头与会话 Cookie 实测断言：请求 3312 后校验
  `X-Content-Type-Options`、`X-Frame-Options`、`Content-Security-Policy
  frame-ancestors`、`Referrer-Policy`、`Cache-Control: no-store` 以及
  `Set-Cookie` 的 `HttpOnly`/`SameSite=Strict` 是否真的出现在响应里。
  `runtime.php` 只要在 `header()` 之前被任何文件输出过字节（BOM、多余空行、
  遗留调试 echo），`headers_sent()` 即为真，整组安全头会静默丢失而页面照常
  渲染；此前只有静态 grep，证明的是「代码写了」而非「真的发出来了」。
- 新增模板输出转义门禁（`ui-test`）：请求参数（`$smarty.get/request/post/cookie`）
  与数据行字段（`$row.*`、`$setting.*`、`$user.*`、`$file.*`、`$vhost.*` 等 15 类）
  直接输出时必须带 `|escape`。数值字段（id / port / quota / pct / time 等）按
  后缀白名单放行，脚本块内的 JS 片段与算术表达式跳过。模板不执行任何过滤，
  `{{$x}}` 就是把 PHP 字符串原样拼进 HTML，漏一处就是一处存储型 XSS。

### Changed

- 远程下载/缓存/计划任务/节点配置独占创建与内部重定向头防护：
  - 安全（符号链接写穿）：[remotestorage.api.php](data/kangle/nodewww/webftp/framework/api/remotestorage.api.php)
    SFTP/WebDAV/S3 下载临时落点（`downloadTempPath` 随机名但在站点用户可写目录）与
    [assetver.php](data/kangle/nodewww/webftp/framework/lib/assetver.php) 资源版本缓存临时文件（可预测 `pid` 命名）
    统一拒绝已存在路径（含悬空软链）并以 `fopen(..., 'xb')` 独占创建，缓存写入改分块写满 + `fflush`/`fclose` 校验并
    在创建瞬间 `umask(0077)` 收紧为 0600；远程下载 `commitDownload()` 落盘前 `chmod 0600`，避免备份/数据库文件被
    同机其他用户读取。
  - 安全（root 写穿）：[cron.api.php](data/kangle/nodewww/webftp/framework/api/cron.api.php) 站点 cron XML 与
    `/etc/cron.d` 系统计划任务、[nodes.api.php](data/kangle/nodewww/webftp/framework/api/nodes.api.php) `writeCfgFile()`
    节点配置统一改为随机临时名（`.tmp.<pid>.<随机>`）+ 拒绝预置软链 + 独占创建 + 分块写满校验，防止 cron.d / 节点
    配置目录被预置同名软链诱导 kangle（root）写穿任意路径，并保证磁盘满短写时保留旧配置而非发布半截文件。
  - 可靠性（短写截断）：[filemanager.api.php](data/kangle/nodewww/webftp/framework/api/filemanager.api.php) 分片合并
    上传改为按偏移循环写满并比对总长度（磁盘满时 `fwrite` 返回已写字节数而非 `false`，原单次写入会静默截断后仍
    提示上传完成）。
  - 抗污染/抗投毒：Web/CDN 预设新增 12 类伪造头硬拒绝——内部重定向/发送文件与协议伪造 `X-Accel-Redirect`、
    `X-Sendfile`、`X-Lighttpd-Scheme`（直连客户端伪造即可让前端服务器读取内部受保护文件或跳转）；代理/平台
    转发客户端地址与脚本路径 `X-Vercel-Forwarded-For`、`X-Vercel-Proxied-For`、`X-Forwarded-For-Original`、
    `X-Forwarded-Proxy`、`X-Forwarded-By`、`X-Forwarded-IP`、`X-Forwarded-Script-Name`、
    `X-Forwarded-Server-Name`、`X-Istio-Attributes`；安全页三处文案同步说明。
  - UI/渲染：[dialog.js](data/kangle/nodewww/webftp/style/dialog.js) 模态弹层 `showModal()` 包入 `try/catch`，
    浏览器受限或在顶层二次打开抛错时立即撤回 `ep-dialog-open` 滚动锁并回退 `show()`，避免整页永久无法滚动。
  - 回归：新增 `tests/php/round140_audit_hardening_test.php`（64 PASS）；`security_preset_test` 306 PASS、
    `security_preset_ext_test` 225 PASS、`tests/ui-test.sh` 526 PASS、`tests/kangle-test.sh` 1813 PASS。

- 证书/配置/伪静态临时文件独占创建分块写满、健康探测锁目录属性校验与 Azure/authentik/Pomerium 身份头防护：
  - 安全/可靠性：[certpair.php](data/kangle/nodewww/webftp/framework/lib/certpair.php) `ep_replace_cert_pair()`、
    [security.ctl.php](data/kangle/nodewww/webftp/admin/control/security.ctl.php) 面板证书保存、
    [nodes.ctl.php](data/kangle/nodewww/webftp/admin/control/nodes.ctl.php) phpMyAdmin 配置、
    [bind.api.php](data/kangle/nodewww/webftp/framework/api/bind.api.php) zone/record/rndc 配置与
    [rewrites.ctl.php](data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php) 站点 `.htaccess` 统一改用
    独占创建（`fopen(..., 'xb')`）+ 分块循环写满 + 校验 `fflush`/`fclose`，封住 `is_link()` 检查与写入之间的
    软链替换窗口并避免磁盘满短写发布残缺配置；含凭据的 phpMyAdmin 配置、rndc TSIG 密钥、面板私钥在创建瞬间
    以 `umask(0077)` 收紧为仅属主可读，`.htaccess` 临时名随机化避免并发保存互相覆盖。
  - 安全/稳定性：[healthprobe.api.php](data/kangle/nodewww/webftp/framework/api/healthprobe.api.php) `acquireRunLock()`
    补上注释已承诺的锁目录属性校验：拒绝目录软链、世界可写目录与非当前运行用户属主，锁文件拒绝预置软链与
    `nlink > 1` 硬链接后才能持有 `flock`，防止本地用户让健康探测永久跳过；`install_cron()` 同步改为随机临时名、
    独占创建与分块写满校验。
  - 抗污染/抗投毒：Web/CDN 预设新增 16 类身份头硬拒绝——Azure App Service EasyAuth 其它身份提供方令牌存储头
    `X-MS-TOKEN-FACEBOOK-ACCESS-TOKEN`、`X-MS-TOKEN-GOOGLE-ACCESS-TOKEN`、`X-MS-TOKEN-TWITTER-ACCESS-TOKEN`、
    `X-MS-TOKEN-TWITTER-ACCESS-TOKEN-SECRET`、`X-MS-TOKEN-MICROSOFTACCOUNT-ACCESS-TOKEN`、
    `X-MS-TOKEN-MICROSOFTACCOUNT-REFRESH-TOKEN`，authentik 代理身份头 `X-Authentik-Username`、`X-Authentik-Email`、
    `X-Authentik-Groups`、`X-Authentik-Uid`、`X-Authentik-Jwt`、`X-Authentik-Name`，以及 Pomerium 代理身份断言头
    `X-Pomerium-Authenticated-User-Email`、`X-Pomerium-Authenticated-User-Groups`、`X-Pomerium-Authenticated-User-Id`、
    `X-Pomerium-Jwt-Assertion`；CDN 侧统一聚合到 `xorig` 特性并随旧规则再次应用自动补齐，
    [add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html) 三处文案同步。
  - UI/渲染：[dialog.js](data/kangle/nodewww/webftp/style/dialog.js) 为弹层标题建立唯一 id 并用 `aria-labelledby`
    关联（空标题回退 `aria-label`），模态弹层打开时给根元素加 `ep-dialog-open` 锁住底层页面滚动、全部关闭后恢复，
    [ep-theme.css](data/kangle/nodewww/webftp/style/ep-theme.css) 增加 `html.ep-dialog-open { overflow: hidden }` 与
    `.epdlg-body { overscroll-behavior: contain }`，减少滚动穿透与读屏歧义。
  - 测试：新增 [round139_audit_hardening_test.php](tests/php/round139_audit_hardening_test.php)（19 PASS，含
    `acquireRunLock` 软链/世界可写/硬链接真实行为与证书成对写入落盘校验）；[security_preset_test.php](tests/php/security_preset_test.php)
    305 PASS、[security_preset_ext_test.php](tests/php/security_preset_ext_test.php) 223 PASS；
    [ui-test.sh](tests/ui-test.sh) 525 PASS、[kangle-test.sh](tests/kangle-test.sh) 1803 PASS。
  - 回归：`make php-test` 135 个单测文件全部通过、`kangle-test.sh` 1803 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 525 PASS、`security-test.sh` 158 PASS、
    `dns-test.sh` 92 PASS、`os-test` 29 PASS、`smoke.sh --static` 36 PASS。

- 权限提升轮换 CSRF 令牌、php.ini/DNS 主密钥写入加固、Azure/Vouch 身份头防护与主题/弹层渲染优化：
  - 安全：[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php) `registerRole()` 在轮换会话 ID
    后同步作废旧 CSRF token 并生成新 token，登录 / SSO / 模拟登录等权限提升后预认证 token 立即失效，
    防止 token 固定或预取复用。
  - 安全/可靠性：[phpini.lib.php](data/kangle/nodewww/webftp/framework/lib/phpini.lib.php) `np_ini_write()`
    与 [dnsapi.api.php](data/kangle/nodewww/webftp/framework/api/dnsapi.api.php) `credKey()` 补齐写入加固：
    临时文件拒绝预置软链、`umask(0077)` 下 `fopen(..., 'xb')` 独占创建、分块循环写满并校验
    `fflush`/`fclose` 后才 `chmod` 并 rename；DNS 凭据主密钥读取前同样拒绝目标软链。
  - 高并发/低负载：[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php) `ep_php_cli_binary()` /
    `ep_php_cli_ini()` 按请求静态缓存 CLI 路径探测结果，减少 cron / 证书 / 备份请求内重复 `is_file`/`is_executable`。
  - 抗污染/抗投毒：Web/CDN 预设新增 9 类身份头硬拒绝——Azure App Service EasyAuth 令牌存储头
    `X-MS-TOKEN-AAD-ACCESS-TOKEN`、`X-MS-TOKEN-AAD-ID-TOKEN`、`X-MS-TOKEN-AAD-REFRESH-TOKEN`、
    `X-MS-TOKEN-AAD-EXPIRES-ON`，以及 Vouch Proxy 身份头 `X-Vouch-User`、`X-Vouch-IdP-Email`、
    `X-Vouch-IdP-Groups`、`X-Vouch-IdP-AccessToken`、`X-Vouch-IdP-IdToken`；CDN 侧统一聚合到 `xorig`
    特性并随旧规则再次应用自动补齐；[add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html)
    三处文案同步。
  - UI/渲染：[admin head.html](data/kangle/nodewww/webftp/admin/view/default/common/head.html) 与
    [vhost head.html](data/kangle/nodewww/webftp/vhost/view/default/common/head.html) 主题切换只重绘按钮自身
    图标（`lucide.createIcons({ root: btn })`），避免长页面切主题时全页扫描 SVG；[dialog.js](data/kangle/nodewww/webftp/style/dialog.js)
    记录打开前焦点并在关闭后按条件归还，改善键盘与读屏操作流畅性；修复
    [webapp.ctl.php](data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php) 中文注释双重编码乱码。
  - 测试：新增 [round138_audit_hardening_test.php](tests/php/round138_audit_hardening_test.php)（11 PASS，含
    registerRole 真实 token 轮换与 `np_ini_write` 落盘行为）；[security_preset_test.php](tests/php/security_preset_test.php)
    304 PASS、[security_preset_ext_test.php](tests/php/security_preset_ext_test.php) 221 PASS；
    [ui-test.sh](tests/ui-test.sh) 523 PASS、[kangle-test.sh](tests/kangle-test.sh) 1794 PASS。
  - 回归：`make php-test` 134 个单测文件全部通过、`kangle-test.sh` 1794 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 523 PASS、`security-test.sh` 158 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 36 PASS。

- 配置/凭据临时文件写入窗口收紧、验证码失败纳入登录节流、SSO 片段跳转修复与 Kong 网关身份头防护：
  - 安全/可靠性：[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php) `ep_write_file_atomic()` 与
    [utils.api.php](data/kangle/nodewww/webftp/framework/api/utils.api.php) `writeConfig()`（node/setting/product
    配置含节点与数据库凭据）在创建临时文件前用 `is_link()` 拒绝预置软链，`umask(0077)` 下以
    `fopen(..., 'xb')` 独占创建并立即恢复原 umask；`writeConfig` 软链失败同步写入 `last_error`；
    [login_guard.php](data/kangle/nodewww/webftp/framework/login_guard.php) 计数文件同样拒绝软链、收紧 umask
    并改为分块循环写满 JSON，避免 /tmp 场景短写或权限暴露。
  - 安全/可用性：[admin/control/session.ctl.php](data/kangle/nodewww/webftp/admin/control/session.ctl.php) 与
    [vhost/control/session.ctl.php](data/kangle/nodewww/webftp/vhost/control/session.ctl.php) 验证码错误现在
    同样计入 `_noteLoginFail()`/`ep_login_guard_fail()`，防止无限刷新验证码刷登录接口或穷举单字符验证码；
    站点端登录成功后 `session_write_close()` 释放会话文件锁并 `exit()`，管理端登录成功后补 `exit()`，
    避免重定向后继续执行。
  - 安全/可靠性：双端 [sso.ctl.php](data/kangle/nodewww/webftp/admin/control/sso.ctl.php) /
    [sso.ctl.php](data/kangle/nodewww/webftp/vhost/control/sso.ctl.php) 与站点
    [session.ctl.php](data/kangle/nodewww/webftp/vhost/control/session.ctl.php) 的 SSO 交接参数改为先拆分
    `#fragment` 再追加到查询串（`rawurlencode` 一次性密钥与用户名），修复目标带片段时 r/name/s 被吞导致
    免密登录失败；SSO 初始化响应显式 `Cache-Control: no-store` 与 `Referrer-Policy: no-referrer`，
    防止一次性密钥被缓存或随 Referer 留痕。
  - 高并发：[vhost/control/shell.ctl.php](data/kangle/nodewww/webftp/vhost/control/shell.ctl.php) `wget()` 在
    公网 DNS 解析与远程 whmshell 调用前释放文件会话锁，大文件下载期间同浏览器其它页面/轮询不再串行阻塞。
  - 抗污染/抗投毒：Web/CDN 预设新增 6 类 Kong / API 网关消费者身份头硬拒绝
    （`X-Consumer-Username`、`X-Consumer-ID`、`X-Consumer-Custom-ID`、`X-Credential-Username`、
    `X-Credential-Identifier`、`X-Anonymous-Consumer`），CDN 侧统一聚合到 `xorig` 特性并随旧规则再次应用
    自动补齐；[add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html) 安全页文案同步。
  - UI/渲染：[record/pagelist.html](data/kangle/nodewww/webftp/admin/view/default/record/pagelist.html)、
    [certdeploy/list.html](data/kangle/nodewww/webftp/admin/view/default/certdeploy/list.html) 与
    [kfinfo.html](data/kangle/nodewww/webftp/vhost/view/default/kfinfo.html) 的排序参数、状态筛选与模板版本
    输出补齐 `|escape`，消除最后一类模板未转义输出。
  - 测试：新增 [round137_audit_hardening_test.php](tests/php/round137_audit_hardening_test.php)（13 PASS，含
    原子写入 umask 恢复/0600 落盘与 login_guard 真实计数行为）；[security_preset_test.php](tests/php/security_preset_test.php)
    303 PASS、[security_preset_ext_test.php](tests/php/security_preset_ext_test.php) 219 PASS、
    [polling_session_lock_test.php](tests/php/polling_session_lock_test.php) 462 PASS；
    [ui-test.sh](tests/ui-test.sh) 522 PASS、[kangle-test.sh](tests/kangle-test.sh) 1787 PASS。
  - 回归：`make php-test` 133 个单测文件全部通过、`kangle-test.sh` 1787 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 522 PASS、`security-test.sh` 158 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 36 PASS。

- HTTP 认证文件写入权限与原子性加固、面板 Permissions-Policy 补齐、Azure EasyAuth/Envoy/Cloudflare IPv6 头防护与密码输入框 autocomplete 收口：
  - 安全/可靠性：[httpauth.api.php](data/kangle/nodewww/webftp/framework/api/httpauth.api.php)
    `sync()` 写 `.htpasswd` 的临时文件由可预测 `vhost.txt.tmp.<pid>` 改为随机后缀 +
    `fopen(..., 'xb')` 独占创建，创建前 `umask(0077)` 让含口令内容的临时文件自始为 0600，
    写入前拒绝预置软链，`fwrite` 改为分块循环并校验完整写入/刷新/关闭后才 `chmod 0644`
    并 rename，避免写入失败留下半截认证文件或口令暴露窗口。
  - 面板安全头：[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php) 的
    `Permissions-Policy` 补齐 `private-state-token-issuance=()` 与
    `private-state-token-redemption=()`，与安全预设反 CC 响应头保持同口径。
  - 抗污染/抗劫持：Web/CDN 预设新增 4 类 Azure App Service EasyAuth 身份头拒绝
    （`X-MS-CLIENT-PRINCIPAL-IDP`、`X-MS-CLIENT-PRINCIPAL-AUTH-TYP`、
    `X-MS-CLIENT-PRINCIPAL-AUTH-CLASS`、`X-MS-CLIENT-PRINCIPAL-CLAIMS`），并新增
    `X-Envoy-External-Address`、`CF-Connecting-IPv6` 来源 IP 头合法性与逗号列表校验；
    安全页文案同步。
  - UI：备份/远程备份/主机安全/套餐/数据库页密码输入框统一补充 `autocomplete`
    （凭据类 `new-password`、数据库连接表单 `off`），减少浏览器误自动填充与凭据串用。
  - 测试：新增 [round136_audit_hardening_test.php](tests/php/round136_audit_hardening_test.php)
    （9 PASS，含 `.htpasswd` 落盘权限/内容/无残留行为验证）；
    [security_preset_test.php](tests/php/security_preset_test.php) 302 PASS、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php) 217 PASS；
    [ui-test.sh](tests/ui-test.sh) 522 PASS、[kangle-test.sh](tests/kangle-test.sh) 1778 PASS。
  - 回归：`make php-test` 132 个单测文件全部通过、`kangle-test.sh` 1778 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 522 PASS、`security-test.sh` 158 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 36 PASS。

- SSRF 特殊用途网段与 Host/商店主机校验加固、webapp 安装会话锁优化与 UI 主题脚本容错：
  - 安全/抗投毒：[urlguard.php](data/kangle/nodewww/webftp/framework/lib/urlguard.php)
    补齐 IETF 特殊用途 IPv4/IPv6 网段拒绝（组播 `224/4` 与 `ff00::/8`、基准测试
    `198.18/15`、文档 `192.0.2/24`/`198.51.100/24`/`203.0.113/24`/`2001:db8::/32`、
    协议分配 `192.0.0/24`、废弃 6to4 中继 `192.88.99/24`、丢弃前缀 `100::/64`），
    并继续对内嵌于 NAT64/6to4/IPv4-compatible 前缀的 IPv4 逐段复核，防止 SSRF 校验
    把非公网地址当公网放行；修复 `ep_webapp_store_host()` 字符组正则定界符未转义导致
    `preg_match` 报 `Unknown modifier` 告警且快速拒绝失效的问题，并补齐端口范围
    （1-65535）与主机标签（长度/首尾连字符/连续点）校验。
  - 输入校验：[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)
    `ep_request_host()` 拒绝越界端口与非法 IPv6 字面量（如 `host:99999`、`[::::]`），
    避免畸形 Host 拼进重定向链接或服务地址。
  - 高并发/流畅性：[webapp.ctl.php](data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php)
    `install()` step>=1 在访问应用商店元数据与远端 WHM 前释放文件会话锁，写入
    `webapp_download` 标记前短暂重开会话、写后立即关闭；重开失败明确报错，既避免
    最长 10 秒的远程调用阻塞同浏览器其它请求，又保证下载状态可被轮询查到。
  - 抗污染/抗劫持：Web/CDN 预设新增 `X-ARR-ClientCert`/`X-ARR-ClientCertChain`（IIS ARR
    客户端证书）、`Cf-Access-Authenticated-User-Email`/`Cf-Access-Authenticated-User-Id`/
    `Cf-Access-Jwt-Assertion`（Cloudflare Access）、`X-Appengine-User-Email`/
    `X-Appengine-User-Id`/`X-Appengine-Cron`/`X-Appengine-QueueName`（GAE 信任头）
    共 9 类身份/证书头拒绝，并新增 `X-Azure-ClientIP` 来源 IP 头合法性校验；安全页文案同步。
  - UI/稳定性：[head.html](data/kangle/nodewww/webftp/admin/view/default/common/head.html)
    与 [head.html](data/kangle/nodewww/webftp/vhost/view/default/common/head.html) 首屏主题脚本
    及 `epThemeGet()`/`epThemeSet()` 对隐私模式/受限 WebView 下 `localStorage` 抛异常做
    try/catch 兜底（避免异常中断侧栏、主题、开关初始化导致页面交互失灵），
    并在切换主题时同步更新按钮 `aria-label`。
  - 测试：新增 [round135_audit_hardening_test.php](tests/php/round135_audit_hardening_test.php)
    （35 PASS）；[url_test.php](tests/php/url_test.php) 95 PASS；
    [security_preset_test.php](tests/php/security_preset_test.php) 300 PASS、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php) 214 PASS、
    [polling_session_lock_test.php](tests/php/polling_session_lock_test.php) 460 PASS；
    [ui-test.sh](tests/ui-test.sh) 521 PASS、[kangle-test.sh](tests/kangle-test.sh) 1773 PASS。
  - 回归：`make php-test` 131 个单测文件全部通过、`kangle-test.sh` 1773 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 521 PASS、`security-test.sh` 158 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 36 PASS。

- 模板 Host/角色 XSS 收口、运行时低负载缓存、下载轮询会话锁与安全预设抗污染扩展：
  - 模板输出安全：[main.html](data/kangle/nodewww/webftp/admin/view/default/main.html)、
    [showVhost.html](data/kangle/nodewww/webftp/admin/view/default/vhostproduct/showVhost.html)、
    [ftp.html](data/kangle/nodewww/webftp/vhost/view/default/ftp.html) 移除
    `gethostbyname($smarty.server.SERVER_NAME)` 裸回显，改由控制器调用
    [runtime.php](data/kangle/nodewww/webftp/framework/runtime.php) 新增
    `ep_server_ip_for_display()`（基于已过滤 Host 推导并按 Host 缓存）后以 `|escape` 输出；
    `main.html` 管理员名补 `|escape`；备份恢复页命令不再由控制器拼 HTML 标签，
    [restore.html](data/kangle/nodewww/webftp/admin/view/default/backup/restore.html)
    改用 `{{$cmd|escape}}` 展示并修复未闭合 `<span>`/`</font>` 标记。
  - 低负载/高并发：`ep_lang_switch_url()` 与 `ep_lang_options()` 按请求 URI 缓存，
    避免同请求重复拼接 10 语种链接；`is_mobile_request()` 结果按输入缓存且只做一次
    小写转换；`ep_log_dir()` 进程内缓存、`ep_log_error()` 权限已 0600 时不再重复 chmod；
    `registerRole()` 写客户端 IP 前补 `REMOTE_ADDR` 存在性守卫；
    `csrf_same_origin()` 归一化当前 Host 默认端口（修复 Host 带 `:80`/`:443` 时同源请求误判）；
    [webapp.ctl.php](data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php) 应用下载状态轮询
    在远程 WHM 查询前释放文件会话锁，完成后短暂重开会话清理下载标记，避免 2 秒一次轮询
    在慢响应期间阻塞同浏览器其它请求。
  - 可靠性：[hsts.api.php](data/kangle/nodewww/webftp/framework/api/hsts.api.php) 修改既有策略时
    先记录旧头值，新链写入失败按原值回滚，避免一次失败的修改把站点原有 HSTS 保护静默删除。
  - 抗污染/抗劫持：Web/CDN 预设新增 `Remote-User`/`Remote-Email`/`Remote-Groups`/
    `X-Auth-Request-Refresh-Token`/`X-Forwarded-Refresh-Token` 认证代理与刷新令牌伪造头拒绝，
    新增 `True-Client-IP`/`CF-Connecting-IP`/`Fastly-Client-IP`/`X-Cluster-Client-IP`
    来源 IP 头语法校验（防日志/ACL/缓存键污染），响应加固新增剥离 `X-Debug-Info`、
    `X-Debug-Id`、`X-Debug-Data`、`X-Php-Version`、`X-Php-Sapi`、`X-Exception-File`、
    `X-Exception-Line`；安全页文案同步。
  - UI/渲染：无障碍跳转主内容、宽表滚动、返回顶部文案改由 `common/head.html` 按语言
    通过 `<html data-a11y-*>` 注入（10 个语言包补齐 `a11y_skip`/`a11y_table_scroll`/
    `a11y_backtop` 键），[public.js](data/kangle/nodewww/webftp/style/public.js) 读取并保留
    中文兜底，非中文界面不再出现中文读屏文案；
    [ep-chart.js](data/kangle/nodewww/webftp/style/js/ep-chart.js) 在 ResizeObserver 可用时
    不再额外挂 `window.resize` 重复重绘。
  - 测试：新增 [round134_ui_security_runtime_test.php](tests/php/round134_ui_security_runtime_test.php)
    （28 PASS）；[security_preset_test.php](tests/php/security_preset_test.php) 298 PASS、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php) 211 PASS；
    [ui-test.sh](tests/ui-test.sh) 517 PASS、[kangle-test.sh](tests/kangle-test.sh) 1766 PASS。
  - 回归：`make php-test` 130 个单测文件全部通过、`kangle-test.sh` 1766 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 517 PASS、`security-test.sh` 158 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 36 PASS。

- 修复安全补丁归档链接校验 pipefail 漏判，安全开关原子写入与 mTLS 指纹/调试详情头防护：
  - [security-patch-sync.sh](tools/security-patch-sync.sh)：修复 phpMyAdmin 归档校验中
    `tar -tvzf | grep -qE` 在 `set -o pipefail` 下因 grep 提前退出触发 tar SIGPIPE（141）
    而被误判为“未发现链接/特殊文件”、进而放行恶意归档的漏判；改为将完整清单落盘后匹配并
    校验 tar 退出码；PHP EOL 判定同样改用字符串/here-string 避免管道误判。
  - [security-patch-sync.sh](tools/security-patch-sync.sh)：`--set-enabled` 四键改为一次性
    临时文件（0600）+ rename 原子写入，调度失败时原子回滚原值；新增
    `security-patch-config.lock` 文件锁（`flock -w 15`）串行化并发开关请求，避免交错半状态。
  - 低负载权限预检：[tpl.php](data/kangle/nodewww/webftp/framework/tpl.php)、
    [php.php](data/kangle/nodewww/webftp/modules/php/php.php)、
    [login_guard.php](data/kangle/nodewww/webftp/framework/login_guard.php)、
    [safe_webapp.php](data/kangle/nodewww/webftp/framework/safe_webapp.php)
    对资源缓存/PHP 版本缓存/登录节流/webapp 目录先 `fileperms` 判断，权限已满足时不再每请求
    `chmod`（减少高频 inode syscall），权限不符/读取失败仍按原逻辑收紧。
  - 预设抗污染/抗劫持扩展：
    [secpreset.api.php](data/kangle/nodewww/webftp/framework/api/secpreset.api.php)、
    [cdnpreset.api.php](data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php) 新增
    `X-SSL-Client-Fingerprint`、`X-SSL-Client-Cert-Fingerprint`、`X-Client-Cert-Fingerprint`、
    `X-Forwarded-Client-Cert-Fingerprint`、`X-SSL-Client-San`、`X-Client-Cert-DN` 伪造头拒绝
    （CDN 聚合到既有 `xorig` 特性）；响应加固新增剥离 `X-Debug-Trace`、`X-Exception-Trace`、
    `X-Error-Stack`、`X-Php-Error`、`X-Php-Error-Message`、`X-Php-Error-File`、`X-Php-Error-Line`；
    [add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html) 文案同步。
  - 测试：新增 [round133_patch_stability_test.php](tests/php/round133_patch_stability_test.php)
    （10 PASS）；[security-test.sh](tests/security-test.sh) 增加 800 文件大归档首条符号链接
    夹具（验证不会因 SIGPIPE 漏判）与原子开关单键/权限 600/保留配置断言（158 PASS）；
    [security_preset_test.php](tests/php/security_preset_test.php) 295 PASS、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php) 207 PASS；
    [kangle-test.sh](tests/kangle-test.sh) 扩展第 133 轮断言（1758 PASS）。
  - 回归：`make php-test` 129 个单测文件全部通过、`kangle-test.sh` 1758 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 158 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 36 PASS。

- 新增 PECL 命令敏感路径拦截，BIND/phpMyAdmin/DNS 配置临时文件并发与软链加固：
  - [secpreset.api.php](data/kangle/nodewww/webftp/framework/api/secpreset.api.php)、
    [cdnpreset.api.php](data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php)：
    在已有 `pearcmd.php` 基础上补充 `peclcmd.php` 敏感路径拦截，覆盖 Web 严格/均衡与 CDN 边缘；
    现有正则断言扩展验证两个命令文件均命中。
  - [nodes.ctl.php](data/kangle/nodewww/webftp/admin/control/nodes.ctl.php)：phpMyAdmin 配置临时文件
    增加随机后缀，并在写入前拒绝符号链接临时路径（含 MySQL 账号与 blowfish secret）。
  - [bind.api.php](data/kangle/nodewww/webftp/framework/api/bind.api.php)：zone、record 配置与
    rndc（含 TSIG 密钥）临时文件在原有 pid/短随机基础上追加 CSPRNG 随机后缀，写入前拒绝符号链接；
    [dns.ctl.php](data/kangle/nodewww/webftp/api/control/dns.ctl.php)：同步初始化的 `ip.conf`
    临时文件同样随机化并拒绝软链，降低并发保存/预置链接替换风险。
  - 测试：新增 [round132_bind_temp_guard_test.php](tests/php/round132_bind_temp_guard_test.php)
    （4 PASS）；[security_preset_test.php](tests/php/security_preset_test.php) 293 PASS、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php) 205 PASS；
    [kangle-test.sh](tests/kangle-test.sh) 扩展第 132 轮断言（1753 PASS）。
  - 回归：`make php-test` 123 个单测文件全部通过、`kangle-test.sh` 1753 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 156 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 36 PASS。

- 敏感路径新增 PEAR 命令拦截、安全补丁开关失败回滚与首页缓存兜底加锁：
  - [secpreset.api.php](data/kangle/nodewww/webftp/framework/api/secpreset.api.php)、
    [cdnpreset.api.php](data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php)：
    敏感路径规则新增 `pearcmd.php`（PHP LFI-to-RCE 常见 PEAR 命令文件），覆盖 Web 严格/均衡
    与 CDN 边缘路径规则；测试断言同步扩展。
  - [security-patch-sync.sh](tools/security-patch-sync.sh)：`--set-enabled` 在定时任务安装/移除
    失败时回滚 `.env` 中 `SECURITY_PATCH_SYNC`、`PHP_SECURITY_SYNC`、`MYSQL_SECURITY_SYNC`、
    `PHPMYADMIN_SECURITY_SYNC` 并刷新状态缓存，避免“界面已切换但调度未生效”的半状态。
  - [index.ctl.php](data/kangle/nodewww/webftp/admin/control/index.ctl.php)：首页 Kangle 信息
    缓存兜底写入增加 `LOCK_EX`，避免并发写入交错。
  - 测试：新增 [round131_rollback_pearcmd_test.php](tests/php/round131_rollback_pearcmd_test.php)
    （3 PASS）；[security-test.sh](tests/security-test.sh) 增加不可写 cron 路径下的开关回滚夹具
    （156 PASS）；[kangle-test.sh](tests/kangle-test.sh) 扩展第 131 轮断言（1750 PASS）。
  - 回归：`make php-test` 122 个单测文件全部通过、`kangle-test.sh` 1750 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 156 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 36 PASS。

- phpMyAdmin 运行目录损坏自愈、响应调试头剥离扩展与 writeConfig 临时名随机化：
  - [security-patch-sync.sh](tools/security-patch-sync.sh)：识别 `dbadmin/runtime/` 缺失
    `Version.php` 等损坏状态，自动回退内置 `mysql/` 版本作为基线并强制重建 runtime；
    保留已有 `runtime/config.inc.php` 配置来源，修复状态记为“phpMyAdmin 运行目录已重建修复”。
  - [dbadmin/index.php](data/kangle/nodewww/dbadmin/index.php)、
    [nodes.ctl.php](data/kangle/nodewww/webftp/admin/control/nodes.ctl.php)、
    [runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)、[panel.sh](lib/panel.sh)：
    只有 `runtime/index.php` 与 `runtime/libraries/classes/Version.php` 同时存在才启用
    runtime（否则即时回退内置 `mysql/`，避免损坏目录导致 3313 不可用；面板自愈检查同步收紧）。
  - [secpreset.api.php](data/kangle/nodewww/webftp/framework/api/secpreset.api.php)、
    [cdnpreset.api.php](data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php)：响应加固
    新增剥离 `X-Debug-Exception`、`X-Exception-Class`、`X-Error-Message`、`X-Php-Ob-Level`；
    [add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html) 文案同步。
  - [utils.api.php](data/kangle/nodewww/webftp/framework/api/utils.api.php)：`writeConfig()`
    临时文件改为随机后缀，降低并发/残留临时名碰撞面，保留 0600 权限与原子替换/失败清理。
  - 测试：新增 [round130_pma_selfheal_test.php](tests/php/round130_pma_selfheal_test.php)（4 PASS）；
    [security-test.sh](tests/security-test.sh) 增加损坏 runtime 自愈夹具（154 PASS）；
    [kangle-test.sh](tests/kangle-test.sh) 扩展第 130 轮断言（1747 PASS）。
  - 回归：`make php-test` 121 个单测文件全部通过、`kangle-test.sh` 1747 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 154 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 36 PASS。

- 安全预设补充访问令牌/mTLS 补充身份头拦截，缓存与 php.ini 原子写可靠性加固：
  - [secpreset.api.php](data/kangle/nodewww/webftp/framework/api/secpreset.api.php)、
    [cdnpreset.api.php](data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php)：
    Web/CDN 污染头拦截新增 `X-Auth-Request-Access-Token`、`X-Auth-Request-Id-Token`、
    `X-Forwarded-Access-Token`、`X-Forwarded-Id-Token`（访问令牌伪造）、
    `X-SSL-Client-Serial`、`X-SSL-Client-I-DN`、`X-Forwarded-Client-Cert-Chain`
    （mTLS 补充头）、`X-Original-Email`、`X-Remote-Email`（邮箱身份伪造），CDN 继续聚合到
    `xorig` 特性；[add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html) 文案同步。
  - [assetver.php](data/kangle/nodewww/webftp/framework/lib/assetver.php)：静态资源版本缓存改用
    随机临时名 + `LOCK_EX` + `0600` 权限原子替换，rename 失败清理临时文件；
    [phpset.ctl.php](data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php)：5 处站点 php.ini
    临时写入全部随机化并补齐 rename 失败清理，FPM 扩展缓存读取对 `filemtime` 竞态与
    `file_get_contents` 失败降级；[php.php](data/kangle/nodewww/webftp/modules/php/php.php)：
    版本探测缓存同样补 mtime/读取守卫与 `LOCK_EX`；
    [certpair.php](data/kangle/nodewww/webftp/framework/lib/certpair.php)：写入证书/私钥临时文件前
    拒绝符号链接，防止可写站点目录预置链接替换目标。
  - 测试：新增 [round129_temp_cache_test.php](tests/php/round129_temp_cache_test.php)（8 PASS）；
    [security_preset_test.php](tests/php/security_preset_test.php) 293 PASS、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php) 205 PASS；
    [kangle-test.sh](tests/kangle-test.sh) 扩展第 129 轮断言（1743 PASS）。
  - 回归：`make php-test` 120 个单测文件全部通过、`kangle-test.sh` 1743 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 152 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 36 PASS。

- 安全预设补充 mTLS/代理凭据伪造头拦截、补丁同步归档校验与 PHP 可靠性守卫：
  - [secpreset.api.php](data/kangle/nodewww/webftp/framework/api/secpreset.api.php)、
    [cdnpreset.api.php](data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php)：
    Web/CDN 污染头拦截新增 `Proxy-Authorization`、`X-SSL-Client-Cert`/`X-SSL-Client-Verify`/
    `X-SSL-Client-DN`、`X-Forwarded-Tls-Client-Cert`、`X-Client-Cert`、`SSL_CLIENT_CERT`/
    `SSL_CLIENT_S_DN`（mTLS 客户端证书伪造头）及 `X-MS-CLIENT-PRINCIPAL-NAME`、
    `X-Amzn-Oidc-Identity`、`X-Goog-Authenticated-User-Id`、
    `X-Auth-Request-Preferred-Username`、`X-Remote-Groups`、`X-Auth-Request-Roles`
    云网关身份补充头，CDN 规则继续聚合到 `xorig` 特性；[add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html)
    文案同步说明。
  - [security-patch-sync.sh](tools/security-patch-sync.sh)：phpMyAdmin 官方归档新增
    符号链接/硬链接/设备节点整包拒绝（`tar -tvzf` 首字符白名单），解压后统一剥离
    suid/sgid（`chmod -R a+rX,go-w,a-s`）；拒绝 `runtime`/配置/基础目录为符号链接；
    修复 `--check` 在 `pipefail` 下 `docker ps | grep -q` 可能提前 SIGPIPE 误判。
  - [acmessl.ctl.php](data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php)：证书目录扫描
    跳过符号链接；详情页校验真实域名与证书/私钥可读性，损坏时安全提示返回列表；
    [phpini.lib.php](data/kangle/nodewww/webftp/framework/lib/phpini.lib.php)：`np_ini_write()`
    拒绝目标软链、拒绝数组内容、使用随机临时名 + `LOCK_EX` + 显式 0644 原子替换；
    [phpset.ctl.php](data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php)：FPM 扩展探测缓存
    与 `enable-*.ini` 写入加 `LOCK_EX`；[rewrites.ctl.php](data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php)：
    `.htaccess`/规则读取失败降级为空串不再向模板传 false。
  - 测试：新增 [mtls_reliability_r128_test.php](tests/php/mtls_reliability_r128_test.php)（10 PASS）；
    [security_preset_test.php](tests/php/security_preset_test.php) 292 PASS、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php) 204 PASS；
    [security-test.sh](tests/security-test.sh) 增加含符号链接 phpMyAdmin 归档拒绝夹具（152 PASS）；
    [kangle-test.sh](tests/kangle-test.sh) 扩展第 128 轮断言（1739 PASS）。
  - 回归：`make php-test` 119 个单测文件全部通过、`kangle-test.sh` 1739 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 152 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 36 PASS。

- PHP / MySQL / phpMyAdmin 官方安全补丁默认自动同步与后台一键开关：
  - 新增 [security-patch-sync.sh](tools/security-patch-sync.sh)：统一同步三组件官方最新安全补丁/漏洞补丁。
    PHP 调用既有 [php-security-sync.sh](tools/php-security-sync.sh) 按官方安全基线与 php.net 最新版本重建
    受支持的 phpXX-fpm 容器（内置 PHP 7.4.33 已 EOL 持续告警迁移）；MySQL 对官方 `mysql:8.4`
    LTS 镜像执行 `build --pull` 并 `up -d --no-deps mysql`，等待健康检查/`mysqladmin ping` 通过；
    phpMyAdmin 从官方 `version.json` 获取 5.2 分支最新版，校验官方 SHA256、校验归档无越界路径后，
    更新到独立运行目录 `dbadmin/runtime/`（保留 `config.inc.php` 并收紧 0600，不修改 git 跟踪的
    `dbadmin/mysql/`，失败自动回滚）。支持 `--apply/--check/--status/--set-enabled/
    --install-schedule/--remove-schedule/--policy/--selftest`，每日默认 04:45 执行，cron/systemd 自适应。
  - 默认开启：`.env.example` 与 `install.sh` 新增 `SECURITY_PATCH_SYNC=1`、
    `SECURITY_PATCH_SYNC_TIME=04:45`、`PHP_SECURITY_SYNC=1`、`MYSQL_SECURITY_SYNC=1`、
    `PHPMYADMIN_SECURITY_SYNC=1`；安装/升级/`np.sh reconcile` 默认安装安全补丁调度（独立于仓库
    自动更新），`uninstall.sh` 清理对应 systemd timer/cron；同时修复 install.sh 与同步脚本时间校验
    正则拒绝 `04:45` 这类前导零小时的问题。
  - phpMyAdmin 独立运行目录：[dbadmin/index.php](data/kangle/nodewww/dbadmin/index.php) 优先 302
    到 `runtime/`（缺失回退 `mysql/`）；[nodes.ctl.php](data/kangle/nodewww/webftp/admin/control/nodes.ctl.php)
    将配置写入当前生效目录；[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)
    `ep_phpmyadmin_available()` 同时识别 runtime 与 mysql；[panel.sh](lib/panel.sh) 自愈检查兼容
    runtime；[.gitignore](.gitignore) 忽略运行期目录。
  - 后台一键开关：[host.api.php](data/kangle/nodewww/webftp/framework/api/host.api.php) 新增
    `getAutoPatchStatus()` 与 `setAutoPatch()`，通过 compose 标签/挂载源严格定位宿主项目目录，
    在宿主执行 `tools/security-patch-sync.sh --set-enabled 1|0` 原子写 `.env` 并装/卸调度；
    [runtime.php](data/kangle/nodewww/webftp/framework/runtime.php) 新增 `ep_security_patch_status()`
    读取共享状态缓存（缺失时回落容器 env 并默认开启），并将 `security.toggleAutoPatch` 纳入
    CSRF 强制清单；[security.ctl.php](data/kangle/nodewww/webftp/admin/control/security.ctl.php)
    新增 `toggleAutoPatch()`（POST/释放会话锁/审计/数组入参按关闭处理）并在 `addFrom()` 回显开关、
    调度、上次结果与三组件版本；[add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html)
    增加“官方安全补丁自动同步”卡片与一键开启/关闭按钮。
  - 测试：新增 [security_auto_patch_test.php](tests/php/security_auto_patch_test.php)（24 PASS）；
    [security-test.sh](tests/security-test.sh) 增加本地夹具覆盖默认开启、phpMyAdmin 5.2.2->5.2.4
    校验/幂等/篡改拒绝、一键开关写 `.env` 与 cron 装卸、安装升级卸载接线（150 PASS）；
    更新 [polling_session_lock_test.php](tests/php/polling_session_lock_test.php)；
    [kangle-test.sh](tests/kangle-test.sh) 扩展第 127 轮断言（1735 PASS）。
  - 回归：`make php-test` 118 个单测文件全部通过、`kangle-test.sh` 1735 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 150 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 36 PASS。

- 安全预设补充 PHP-CGI/HTTPoxy/云认证伪造头拦截与 ACME/证书/迁移健壮性守卫：
  - [secpreset.api.php](data/kangle/nodewww/webftp/framework/api/secpreset.api.php)、
    [cdnpreset.api.php](data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php)：
    漏洞利用规则新增 PHP-CGI 查询串参数注入拦截（`allow_url_include`/`auto_prepend_file`/
    `auto_append_file` 赋值、`-d`/`%2Dd`/`%ADd` 软连字符变体，正则使用 `\x26` 避免
    字面 `&` 破坏 Access XML）；请求侧新增 HTTPoxy `Proxy` 头、`X-Host`/
    `X-HTTP-Host-Override` 主机覆盖、`X-Original-Cookie`/`X-Forwarded-Cookie` 缓存
    Cookie 污染、`X-Url-Scheme` 协议覆盖，以及 `X-MS-CLIENT-PRINCIPAL(-ID)`、
    `X-Amzn-Oidc-Data`/`X-Amzn-Oidc-Access-Token`、`X-Goog-IAP-JWT-Assertion`/
    `X-Goog-Authenticated-User-Email`、`X-Auth-Request-Email`/`X-Auth-Request-Groups`、
    `X-Forwarded-Groups`/`X-Forwarded-Roles` 云网关与认证身份伪造头拦截链（CDN 聚合到
    既有 `xorig` 特性，特性计数保持不变）。
  - [add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html)：后台安全页
    文案同步说明 HTTPoxy、主机/Cookie/云认证头与 PHP-CGI 参数注入防护。
  - [acmessl.ctl.php](data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php)、
    [cert.ctl.php](data/kangle/nodewww/webftp/api/control/cert.ctl.php)：证书目录扫描
    跳过软链、`glob()` 失败降级，`.conf` 的 `Le_Domain`/`Le_API`/续期时间等字段要求
    标量并校验域名格式，防止数组/穿越值参与路径拼接或在 PHP 8 触发告警/TypeError。
  - [filemanager.api.php](data/kangle/nodewww/webftp/framework/api/filemanager.api.php)：
    临时目录清理对 `glob()` 返回 false 降级；[migrate.ctl.php](data/kangle/nodewww/webftp/admin/control/migrate.ctl.php)：
    `migrateSqlRestore()` 对缺失/数组态 `node_cfg.localhost`、`db_passwd`/`db_user` 与
    脏 `db_quota` 做标量归一；[vhost.ctl.php](data/kangle/nodewww/webftp/admin/control/vhost.ctl.php)：
    站点列表对脏行、缺失 `product_id` 与产品配置非数组守卫；[notify.api.php](data/kangle/nodewww/webftp/framework/api/notify.api.php)：
    邮件 `Message-ID` 改用 CSPRNG 生成。
  - 测试：新增 [preset_phpcgi_proxy_reliability_test.php](tests/php/preset_phpcgi_proxy_reliability_test.php)
    （11 PASS），更新 [security_preset_test.php](tests/php/security_preset_test.php)（291 PASS）、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php)（203 PASS）；
    已注册 [Makefile](Makefile) 并扩展 [kangle-test.sh](tests/kangle-test.sh) 第 126 轮断言。
  - 回归：`make php-test` 117 个单测文件全部通过、`kangle-test.sh` 1730 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。

- API nonce/DNS 建库只读预检与异常调试响应头剥离：
  - [runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)：`ep_api_nonce_db_consume()`
    先用只读 `sqlite_master` 查询确认 `ep_api_nonce` 表存在，存在时零 DDL 直接执行幂等
    nonce 插入与过期清理，仅在缺表时回退 `CREATE TABLE IF NOT EXISTS`，避免每个 API
    请求都在 PHP-FPM 每请求静态复位后重复拿 SQLite schema 写锁，降低并发登录/API 争用。
  - [utils.api.php](data/kangle/nodewww/webftp/framework/api/utils.api.php)：`createDnsDb()`
    先只读查询 `sqlite_master` 确认 `domains`/`records`/`servers`/`slaves`/`views` 与
    `idx_records_domain_view`/`idx_domains_server` 7 个对象齐全即跳过全部建表建索引 DDL；
    缺失或异常时回退原有幂等 `foreach ($sqls as $sql)` 创建语句，保留后续 DB 文件权限收紧。
  - [secpreset.api.php](data/kangle/nodewww/webftp/framework/api/secpreset.api.php)、
    [cdnpreset.api.php](data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php)：
    Web/CDN 响应加固链新增剥离 `X-Exception`、`X-Exception-Message`、`X-Stacktrace`、
    `X-Stack-Trace`、`X-Debug`、`X-Debug-Message`，防止后端异常/堆栈/调试信息经边缘泄漏。
  - [add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html)：后台安全页
    文案同步说明异常/调试响应头剥离能力。
  - 测试：新增 [nonce_dns_lowload_guard_test.php](tests/php/nonce_dns_lowload_guard_test.php)
    （6 PASS），更新 [security_deep_hardening_test.php](tests/php/security_deep_hardening_test.php)
    （13 PASS）、[security_preset_test.php](tests/php/security_preset_test.php)（289 PASS）、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php)（201 PASS）；
    已注册 [Makefile](Makefile) 并扩展 [kangle-test.sh](tests/kangle-test.sh) 第 125 轮断言。
  - 回归：`make php-test` 116 个单测文件全部通过、`kangle-test.sh` 1726 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。

- 健康探测/证书任务建表只读预检、错误页脏行归一与安全预设来源/权限加固：
  - [healthnode.dao.php](data/kangle/nodewww/webftp/framework/dao/healthnode.dao.php)、
    [certtask.dao.php](data/kangle/nodewww/webftp/framework/dao/certtask.dao.php)：
    `ensureTable()` 先用只读 `PRAGMA table_info`/`PRAGMA index_list` 检查表列与索引，
    齐全时零 DDL 直接返回（健康探测/证书任务 cron 高频路径不再每次拿 SQLite schema 写锁），
    缺失时才回退原有幂等建表语句。
  - [info.ctl.php](data/kangle/nodewww/webftp/vhost/control/info.ctl.php)：`showErrorPage()`
    过滤非数组脏行并归一 `name`/`value` 为标量，避免模板 escape 类型错误。
  - [webftp.ctl.php](data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php)、
    [shell.ctl.php](data/kangle/nodewww/webftp/vhost/control/shell.ctl.php)：
    `is_dir`/`-c` 统一经 `ep_request_str()` 标量读取，数组入参不再按真值处理。
  - [secpreset.api.php](data/kangle/nodewww/webftp/framework/api/secpreset.api.php)、
    [cdnpreset.api.php](data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php)：
    Web/CDN 预设新增 `X-Original-Forwarded-For` 来源伪造头拦截链；响应加固新增剥离
    `Server-Timing` 内部耗时指纹；`Permissions-Policy` 扩展禁用 `serial`/`bluetooth`/`nfc`/
    `identity-credentials-get`/`otp-credentials`，进一步收敛浏览器敏感能力与隐私令牌面。
  - [add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html)：后台安全页
    文案同步说明 `X-Original-Forwarded-For`、`Server-Timing` 与 Permissions-Policy 新禁用项。
  - 测试：新增 [health_certtask_lowload_guard_test.php](tests/php/health_certtask_lowload_guard_test.php)
    （10 PASS），更新 [security_deep_hardening_test.php](tests/php/security_deep_hardening_test.php)
    （13 PASS）、[security_preset_test.php](tests/php/security_preset_test.php)（289 PASS）、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php)（201 PASS）；
    已注册 [Makefile](Makefile) 并扩展 [kangle-test.sh](tests/kangle-test.sh) 第 124 轮断言。
  - 回归：`make php-test` 115 个单测文件全部通过、`kangle-test.sh` 1723 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。

- 证书台账/首页/错误页数组入参守卫、建表只读预检与安全预设来源头/混合内容加固：
  - [certledger.ctl.php](data/kangle/nodewww/webftp/vhost/control/certledger.ctl.php)：
    `del()` 的 `id[]` 改为 `ep_request_str('id','0')` 标量读取，修复 `intval(array)=1`
    可能误删 id=1 台账行；`ensureTable()` 先用 `sqlite_master` 只读预检表与
    `idx_cert_ledger_vhost` 索引，齐全时跳过 `CREATE TABLE/INDEX` DDL，降低列表页高频
    打开时的 SQLite schema 写锁竞争。
  - [indexfile.ctl.php](data/kangle/nodewww/webftp/vhost/control/indexfile.ctl.php)、
    [info.ctl.php](data/kangle/nodewww/webftp/vhost/control/info.ctl.php)：`id[]`/`name[]`
    统一标量读取，不再被 `intval(array)` 误算为 1。
  - [admincron.dao.php](data/kangle/nodewww/webftp/framework/dao/admincron.dao.php)：
    `ensureTable()` 先 `PRAGMA table_info(admin_cron)` 判断表/列，表已存在且 `flock` 齐时
    零 DDL 返回，缺列直接 `ALTER`，缺表才 `CREATE`，降低计划任务管理每次请求的
    schema 写锁与 DDL 开销。
  - [secpreset.api.php](data/kangle/nodewww/webftp/framework/api/secpreset.api.php)、
    [cdnpreset.api.php](data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php)：
    Web/CDN 新增 `X-Originating-IP`/`X-Remote-IP`/`X-Remote-Addr`/`X-ProxyUser-Ip`
    来源伪造头拦截链（归入既有污染头特性）；CSP 追加 `block-all-mixed-content`
    抗混合内容降级封锁，并新增剥离 `X-SourceFiles` 指纹。
  - [add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html)：安全页
    文案同步说明来源伪造头、CSP 混合内容加固与 `X-SourceFiles` 剥离。
  - 测试：新增 [certledger_index_info_guard_test.php](tests/php/certledger_index_info_guard_test.php)
    （14 PASS），更新 [security_deep_hardening_test.php](tests/php/security_deep_hardening_test.php)
    （13 PASS）、[security_preset_test.php](tests/php/security_preset_test.php)（289 PASS）、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php)（201 PASS）；
    已注册 [Makefile](Makefile) 并扩展 [kangle-test.sh](tests/kangle-test.sh) 第 123 轮断言。
  - 回归：`make php-test` 114 个单测文件全部通过、`kangle-test.sh` 1719 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。

- 管理端数组入参/脏行守卫与安全预设二次加固（安全 / 可靠性 / 抗污染抗劫持抗投毒 / 低负载）：
  - [admincron.ctl.php](data/kangle/nodewww/webftp/admin/control/admincron.ctl.php)、
    [admincron.api.php](data/kangle/nodewww/webftp/framework/api/admincron.api.php)：
    `id[]`/`enabled[]`/`page[]` 等数组入参统一经 `ep_request_str()` 标量读取，修复 PHP `intval(array)=1`
    导致误删/误启/误执行 id=1 任务的风险；新增 `requestId()`/`cleanTask()`，DAO 脏行、非标量
    `last_error`/日志内容与模板字段统一兜底；`describe()`/`checkCron()` 拒绝数组表达式，`spawn()` 归一 `flock`。
  - [backup.ctl.php](data/kangle/nodewww/webftp/admin/control/backup.ctl.php)：恢复页对 `getAll`
    非数组/数组 `backup_dir`/`backup_save_place` 标量化降级，listdir 仅保留非空标量条目，避免模板告警/500。
  - [cdn.ctl.php](data/kangle/nodewww/webftp/api/control/cdn.ctl.php)：`get_vhost_info()`/`getflow2()`
    跳过非数组/数组 `name` 脏站点并归一 `sync_seq`；`sync()` 错误数组逐项标量过滤后拼接，消除 Array to string。
  - [webftp.ctl.php](data/kangle/nodewww/webftp/vhost/control/webftp.ctl.php)：`cd()`/`getfile()` 的
    `dir`/`file` 数组入参按标量兜底，避免数组进入路径/下载分支。
  - [secpreset.api.php](data/kangle/nodewww/webftp/framework/api/secpreset.api.php)、
    [cdnpreset.api.php](data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php)：
    Web/CDN 预设新增 `X-Auth-User`/`X-Auth-Request-User`/`X-Forwarded-Email`/`X-Forwarded-Preferred-Username`
    认证代理伪造头拦截链（复用既有特性计数）；响应加固新增 CSP `upgrade-insecure-requests`
    抗混合内容降级封锁，并剥离 `X-Page-Speed`/`X-Mod-Pagespeed`/`X-Backend` 指纹；
    CDN `uploadPattern()` 增加单请求静态缓存。
  - [add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html)：安全页文案同步说明
    认证代理头、CSP 混合内容升级与新增指纹剥离。
  - 测试：新增 [admin_cron_backup_cdn_guard_test.php](tests/php/admin_cron_backup_cdn_guard_test.php)
    （19 PASS）；更新 [security_preset_test.php](tests/php/security_preset_test.php)（289 PASS）、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php)（201 PASS）、
    [security_deep_hardening_test.php](tests/php/security_deep_hardening_test.php)（13 PASS）；
    扩展 [kangle-test.sh](tests/kangle-test.sh) 第 122 轮断言。
  - 回归：`make php-test` 113 个单测文件全部通过、`kangle-test.sh` 1715 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。

- 安全预设深度加固与全链路抗污染/抗劫持/抗投毒/低负载：
  - [secpreset.api.php](data/kangle/nodewww/webftp/framework/api/secpreset.api.php)：
    新增 6 类认证与客户端证书伪造头拦截链（`X-Forwarded-User`/`X-Remote-User`/
    `X-Authenticated-User`/`X-WEBAUTH-USER`/`X-Forwarded-Client-Cert`/`X-SSL-Client-S-DN`，
    归入既有 `poison_headers` 特性，保持特性计数稳定）；响应加固新增
    `Cross-Origin-Resource-Policy: same-site`、CSP `object-src 'none'` 与 `Via`/
    `X-Application-Context`/`X-Envoy-Upstream-Service-Time` 指纹剥离；部署暴露与路径链新增
    `key/pem/p12/pfx/jks/keystore/kdbx/ovpn/ppk/mobileconfig` 私钥证书拦截；`rulesFingerprint()`、
    `sqlPattern()`、`exploitPattern()` 增加单请求静态缓存，减少重复整文件读取/哈希与巨型正则重建。
  - [cdnpreset.api.php](data/kangle/nodewww/webftp/framework/api/cdnpreset.api.php)：
    CDN 边缘请求侧新增同 6 类认证/客户端证书伪造头拦截链（复用 `xorig` 特性），
    `paths` 严格/均衡规则补充私钥/证书/密钥库/配置后缀拦截；全局响应加固同步补充 CORP、
    CSP `object-src 'none'`、代理指纹剥离；指纹与大型正则增加单请求静态缓存。
  - [bind.api.php](data/kangle/nodewww/webftp/framework/api/bind.api.php)、
    [dnspreset.api.php](data/kangle/nodewww/webftp/framework/api/dnspreset.api.php)：
    BIND 严格/均衡配置新增 `auth-nxdomain no;`（禁止对 NXDOMAIN 置 AA，降低 NXDOMAIN
    缓存投毒面）与 `dnssec-validation no;`（纯权威服明确关闭递归信任验证）；DNS 预设
    功能项新增 `nxdomain_aa_guard`/`dnssec_validation_off`。
  - [add.html](data/kangle/nodewww/webftp/admin/view/default/security/add.html)：后台安全页
    文案同步说明认证伪造头、CORP/CSP object-src、私钥暴露拦截与 BIND 防投毒加固。
  - 测试：[security_deep_hardening_test.php](tests/php/security_deep_hardening_test.php)
    （13 PASS）及既有 [security_preset_test.php](tests/php/security_preset_test.php)（289 PASS）、
    [security_preset_ext_test.php](tests/php/security_preset_ext_test.php)（201 PASS）动态覆盖
    新拦截链/响应加固/路径规则/静态缓存/BIND 渲染/文案接线；同步扩展
    [kangle-test.sh](tests/kangle-test.sh) 第 121 轮 4 项静态断言。
  - 回归：`make php-test` 112 个单测文件全部通过、`kangle-test.sh` 1711 PASS、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。

- 全仓深度审计：DNS 凭据脏行/数组字段守卫与远程备份设置标量化：
  - [dnsapi.api.php](data/kangle/nodewww/webftp/framework/api/dnsapi.api.php)：
    新增 `credField()` 将凭据行 NULL/缺失/数组字段统一回落空串；`credentialEnv()`、
    `listCredentials()`、`testCredential()`、`addTxt()`、`removeTxt()`、`listRecords()`、
    `deleteRecord()`、`saveCredential()`、`deleteCredential()`、`setDefault()`、
    `pickCredentialForDomain()` 对非数组凭据行/数组配置安全失败或跳过；`normalizeDomain()`
    拒绝非标量；`checkHookToken()`/`hookHandle()` 对脏 token 行与非标量参数安全拒绝，
    消除 trim(null)/json_decode(null)/数组转字符串等告警与 500 面。
  - [remotestorage.api.php](data/kangle/nodewww/webftp/framework/api/remotestorage.api.php)：
    `RemoteStorage` 构造器统一把非标量设置值降级为空串，`create()` 对数组/非数组
    `backup_remote_type` 安全回落 ftp，`resolveTimeout()` 标量读取超时；FTP/SFTP/WebDAV/
    S3 四个适配器构造器改用归一后的 `$this->setting`，数组设置不再触发 trim 类型错误。
  - 新增 [dns_cred_remote_guard_test.php](tests/php/dns_cred_remote_guard_test.php)（25 PASS）：
    动态覆盖 DNS 凭据行非数组/数组字段/null 配置、凭据测试/TXT 增删/列表/删除/保存入口、
    hook 边界、四类远程存储构造器数组设置与 `RemoteStorage::create` 类型回落。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 120 轮 3 项静态断言。
  - 回归：`make php-test` 111 个单测文件全部通过（新增 25 PASS）、
    `kangle-test.sh` 1707 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。

- 全仓深度审计：通知系统脏渠道行/数组配置守卫与渠道表建表低负载：
  - [notify.api.php](data/kangle/nodewww/webftp/framework/api/notify.api.php)：
    `send()` 对非数组 `opts` 安全归一；`pickChannels()` 拒绝非数组渠道行、标量读取
    `channel_id`/`enabled` 并过滤脏行；`sendChannel()` 对非数组渠道返回「渠道数据异常」，
    `id`/`name`/`type`/`enabled` 按标量读取，`validate()` 返回结构异常时给出可读错误而非
    下标告警；`testSend()` 对脏 `name`/`type`/`enabled` 与数组 `msg` 安全格式化；
    `validate()` 拒绝非标量类型、将配置中的数组字段降级为空串（保留 `headers` 数组契约），
    `secretKeys()`/`decodeConfig()`/`testHtml()`/`localName()` 同步补齐脏数据守卫。
  - [notifychannel.dao.php](data/kangle/nodewww/webftp/framework/dao/notifychannel.dao.php)：
    `ensureTable()` 先用一条 `sqlite_master` 只读查询确认表与 2 个索引齐全，齐全时跳过
    3 条 `CREATE ... IF NOT EXISTS`，降低发通知高频路径的 DDL/锁开销；`add()`/
    `updateChannel()` 拒绝非数组入参，`createtime`/`markResult()` 错误文本标量化，
    `getCount()` 对查询失败/缺 `c` 列返回 0 不告警。
  - 新增 [notify_dirty_guard_test.php](tests/php/notify_dirty_guard_test.php)（24 PASS）：
    动态覆盖通知校验类型/数组配置与 headers 幂等保留、渠道选择/发送/测试脏行与数组字段、
    `sendChannel` 非数组渠道、`ensureTable` 预检零 DDL、DAO 脏入参/错误文本/计数查询。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 119 轮 3 项静态断言。
  - 回归：`make php-test` 110 个单测文件全部通过（新增 24 PASS）、
    `kangle-test.sh` 1704 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。

- 全仓深度审计：建站/产品数组入参净化、计划任务脏行/路径守卫与后台首页缓存低负载：
  - [vhost.api.php](data/kangle/nodewww/webftp/framework/api/vhost.api.php)：
    `addVhost()` 入口拒绝非数组并将数组型字段（`name[]`/`passwd[]`/`gid[]` 等）统一降级
    为空串，trim 字段显式 `is_scalar` 守卫；产品行非数组/缺字段（`id`/`subdir`）安全拒绝
    或标量化；`newProduct()` 返回 false 时不再致命调用 `sell()`；`checkName()` 拒绝非标量
    入参；`noticeChange()` 对数组 `module` 不调用 `modcall()`；`getQuota()` 对非数组用户/
    缺失站点名/数组配额与库字段安全降级且不告警。
  - [vhostproduct.api.php](data/kangle/nodewww/webftp/framework/api/vhostproduct.api.php)、
    [product.dao.php](data/kangle/nodewww/webftp/framework/dao/product.dao.php)：产品保存
    入口标量化数组字段，数组 `product_name` 按空拒绝、`cdn` 仅标量判断；`addProduct()`
    将数组 `speed_limit` 按 0 处理，不再被 `intval(array)` 误算为 1024。
  - [cron.api.php](data/kangle/nodewww/webftp/framework/api/cron.api.php)：`add()` 对脏
    站点行缺 `cron` 字段按不支持计划任务处理；`sync()` 支持缺失站点名安全拒绝，跳过非数组
    与缺 `cmd_type`/时间字段的脏行并按标量读取 `doc_root`/cron id；`getFilename()` 对站点名
    做单段白名单校验，非法名（如 `../evil`）不再拼接进 `cron.d` 路径，`unlinkCronFile()`/
    `delAll()` 同步拒绝定位非法任务文件。
  - [flow.ctl.php](data/kangle/nodewww/webftp/admin/control/flow.ctl.php)、
    [setting.ctl.php](data/kangle/nodewww/webftp/admin/control/setting.ctl.php)、
    [session.ctl.php](data/kangle/nodewww/webftp/vhost/control/session.ctl.php)：后台流量
    排行、系统设置 `setFrom()`/`index()`/`add()` 与用户底部栏 `foot2()`/改密表单
    `changePasswordForm()` 在读取流量库/配置/渲染前释放会话锁，避免只读页面阻塞并发请求。
  - [index.ctl.php](data/kangle/nodewww/webftp/admin/control/index.ctl.php)：管理首页
    `core.whm info` 的 Kangle 版本/类型增加 60 秒 `.ep-cache/kangle_info.cache` 文件缓存
    （原子写入、损坏/过期回退真实查询），降低高频刷新/多标签页对 WHM 的往返压力。
  - 新增 [vhost_cron_setting_guard_test.php](tests/php/vhost_cron_setting_guard_test.php)
    （31 PASS）：动态覆盖 `addVhost`/`checkName`/`noticeChange`/`getQuota` 数组与脏行场景、
    产品 API/DAO 数组参数、计划任务脏行与 `../evil` 路径拒绝、`flowSort`/设置/底部栏锁、
    admin 首页 Kangle 信息缓存命中/损坏回退。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 118 轮 6 项静态断言。
  - 回归：`make php-test` 109 个单测文件全部通过（新增 31 PASS）、
    `kangle-test.sh` 1701 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。

- 全仓深度审计：vhost 只读页锁释放/消息标量兜底、域名脏归属与配置写入低负载：
  - [antisql.ctl.php](data/kangle/nodewww/webftp/vhost/control/antisql.ctl.php)、
    [antiupload.ctl.php](data/kangle/nodewww/webftp/vhost/control/antiupload.ctl.php)、
    [flow.ctl.php](data/kangle/nodewww/webftp/vhost/control/flow.ctl.php)、
    [index.ctl.php](data/kangle/nodewww/webftp/vhost/control/index.ctl.php)：`antisqlFrom()`/
    `antiuploadFrom()`/`viewFlow()`/`top()` 在读取 WHM 访问链、SQLite 流量或模板环境前
    先 `ep_session_release_lock()`，避免只读页面等待期间阻塞同浏览器并发请求。
  - vhost 控制器消息兜底：`anticc`/`antisql`/`antiupload`/`banip`/`cache`/`certledger`/
    `geoip`/`protection`/`response`/`rewrite`/`whitelist` 的 `show_msg()` 与 `connection`
    的 `showMsg()` 对非标量消息回落「操作失败，请重试」；`antisql`/`capability`/`http3`/
    `webwaf` 的访问拒绝分支对数组 `checkAccess` 返回回落「无权限操作」，不再把数组交给模板。
  - [domain.ctl.php](data/kangle/nodewww/webftp/vhost/control/domain.ctl.php)：`show()`
    释放会话锁并将 `name`/`cdn`/`port`/`subdir_flag`/`subdir` 归一为标量；`add()` 对
    `findDomain` 缺 `vhost` 键/数组 `vhost` 按未知归属 fail-closed 拒绝，泛域循环将数组
    `vhost` 归为空串并保留统一授权入口；`releaseForeignDomain()` 参数标量化；`del()` 先
    归一缺失/数组 `recordid` 再按整数传远端删除。
  - [admin/control/domain.ctl.php](data/kangle/nodewww/webftp/admin/control/domain.ctl.php)：
    `domainAdd()`/`domainDel()` 在 `require_post()` 后释放会话锁再原子写保留域名配置。
  - [utils.api.php](data/kangle/nodewww/webftp/framework/api/utils.api.php)：`writeConfig()`
    将全部配置项拼成单块一次 `fwrite`（节点/设置字段多时减少数十次系统调用），跳过非数组
    脏节点；`formatItemConfig()` 对缺键/数组键安全回落空串字面量，保持原 `var_export`
    输出格式与临时文件原子 rename。
  - 新增 [vhost_readonly_msg_domain_test.php](tests/php/vhost_readonly_msg_domain_test.php)
    （45 PASS）：动态覆盖 12 个控制器消息兜底与无数组直传、4 个访问拒绝分支、
    `antisqlFrom`/`antiuploadFrom`/`viewFlow`/`top` 锁顺序、`domain` show/add/del 脏数据、
    admin 保留域名锁与 `writeConfig` 单块写入/脏节点。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 117 轮 6 项静态断言。
  - 回归：`make php-test` 108 个单测文件全部通过（新增 45 PASS）、
    `kangle-test.sh` 1695 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：Realip 只读锁/数组消息与 Host SSH 开关/改密标量解析：
  - [realip.ctl.php](data/kangle/nodewww/webftp/vhost/control/realip.ctl.php)：
    `realipForm()` 在读取访问链/状态前释放文件会话锁；对非数组状态与数组 `msg`
    安全回落默认提示；`save()` 无权限返回值数组时回落「无权限操作」；失败 `msg` 与
    成功 `header` 仅标量才输出/入审计；`show_msg()` 对非标量统一回落。
  - [host.ctl.php](data/kangle/nodewww/webftp/admin/control/host.ctl.php)：
    `toggleSsh()` 仅接受标量 `enabled === '1'`，数组/未知值按关闭处理，避免被
    `!empty(array)` 误判为开启 SSH；`changeRootPassword()` 改用 `ep_request_str()`
    标量解析密码；`index()` 对 `getSshPort`/`getSshStatus` 非数组返回安全赋默认值。
  - 新增 [realip_host_guard_test.php](tests/php/realip_host_guard_test.php)（12 PASS）：
    动态覆盖 `realipForm` 锁释放与数组消息、`save` 无权限/成功数组 header/失败数组 msg、
    Host 状态页 false 返回、`toggleSsh` 数组与 `1` 解析、`changeRootPassword` 数组与
    正常密码入参，并源级校验接线。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 116 轮 3 项静态断言。
  - 回归：`make php-test` 107 个单测文件全部通过（新增 12 PASS）、
    `kangle-test.sh` 1689 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：HTTP 认证脏行/换行注入/safe_dir、错误文本与恢复页目录列表：
  - [httpauth.api.php](data/kangle/nodewww/webftp/framework/api/httpauth.api.php)：
    `sync()` 跳过非数组/缺键/数组值用户行，并对用户名与口令都拒绝换行，防止历史脏数据
    把一行拆成额外账号或把数组拼入 `.htpasswd`；`getFileName()` 对缺失/非标量 `safe_dir`
    返回 false（不再写相对路径），并统一去除尾斜杠后拼接 `httpauth/<vhost>.txt`。
  - [httpauth.ctl.php](data/kangle/nodewww/webftp/vhost/control/httpauth.ctl.php)：
    `lastError()` 对数组错误回落空串；`index()` 跳过非数组/缺/数组 `user` 脏行后再交模板。
  - [restore.ctl.php](data/kangle/nodewww/webftp/admin/control/restore.ctl.php)：
    `restoreForm()` 将数组 `ftp_dir` 归一为空串传给接口，并把目录列表条目过滤为标量，
    避免模板 `escape`/`substr` 对数组告警。
  - 新增 [httpauth_restore_guard_test.php](tests/php/httpauth_restore_guard_test.php)（8 PASS）：
    动态覆盖 `getFileName` safe_dir 缺失/数组、`sync` 脏行与换行注入及 DAO 失败不清空文件、
    控制器脏列表/数组错误、恢复页数组配置与目录条目过滤、正常 POST 写设置。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 115 轮 4 项静态断言。
  - 回归：`make php-test` 106 个单测文件全部通过（新增 8 PASS）、
    `kangle-test.sh` 1686 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：安全预设嵌套错误数组/safe_dir 缺失、MIME/DNS 域名脏行与 Shell 查询输出：
  - [security.ctl.php](data/kangle/nodewww/webftp/admin/control/security.ctl.php)：
    新增 `scalarErrors()` 将接口 `errors` 收敛为最多 5 条非空标量，避免嵌套数组经
    `implode()` 触发 Array to string conversion；`addFrom()` 对数组设置值与时间标量兜底；
    `sslForm()`/`ssl()` 统一归一 `safe_dir`，缺失/非标量时不再拼接相对路径，`ssl()` 直接中止保存。
  - [mime.ctl.php](data/kangle/nodewww/webftp/vhost/control/mime.ctl.php)：`mimeFrom()` 跳过非数组
    `vhostinfo` 脏行，对数组 `name`/`value` 归一为空串，避免模板渲染告警或 500。
  - [dnsdomain.ctl.php](data/kangle/nodewww/webftp/admin/control/dnsdomain.ctl.php)：
    `dnsdomainPageList()` 对 DAO 返回 false 归一为空列表，逐行只保留模板所需标量字段，
    `count` 做标量兜底。
  - [shell.ctl.php](data/kangle/nodewww/webftp/vhost/control/shell.ctl.php)：`query()` 对节点返回的
    数组/对象 `code`/`out` 标量归一，避免 `(string)array` 告警；`mysqlDefaults()` 对脏
    `uid`/`safe_dir` 安全降级，不再告警或拼错专用目录路径。
  - 新增 [admin_security_mime_dnsdomain_shell_guard_test.php](tests/php/admin_security_mime_dnsdomain_shell_guard_test.php)（11 PASS）：
    动态覆盖安全预设嵌套错误、脏设置、`safe_dir` 缺失、MIME 脏行、DNS 域名分页脏行与
    DAO 失败、Shell `mysqlDefaults` 与 `query()` 输出归一，并源级校验接线。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 114 轮 5 项静态断言。
  - 回归：`make php-test` 105 个单测文件全部通过（新增 11 PASS）、
    `kangle-test.sh` 1682 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：ACME 节流数组参数/safe_dir 缺失、WebWAF 状态与缓存编码、HTTP3 未来缓存：
  - [acmethrottle.api.php](data/kangle/nodewww/webftp/framework/api/acmethrottle.api.php)：
    `pdo()` 对 `safe_dir` 缺失/非标量直接返回 null（不再拼接 `/vhs.db` 产生弃用告警）；
    `norm()` 对数组域名返回空串；`recordFail()` 将 `err`/`provider`/`ca` 标量归一
    （保留既有空白压缩行契约）；`listBlocked()` 对 `fetchAll()` 非数组返回空列表。
  - [webwaf.api.php](data/kangle/nodewww/webftp/framework/api/webwaf.api.php)：
    `buildStatus()` 对非数组探测结果归空数组、对数组 `reason`/`endpoint` 回落
    `unknown`/空串；`writeCache()` 对 JSON 编码失败（非法 UTF-8 等）跳过写入，避免
    保存残缺缓存。
  - [http3.api.php](data/kangle/nodewww/webftp/framework/api/http3.api.php)：
    `supportsHttp3()` 将未来时间戳/损坏缓存按过期处理（`age >= 0`），避免缓存永不失效。
  - 新增 [api_throttle_webwaf_http3_guard_test.php](tests/php/api_throttle_webwaf_http3_guard_test.php)（11 PASS）：
    动态覆盖 WebWAF 数组探测/非法 UTF-8 缓存跳过与正常写入、HTTP3 新鲜/未来缓存、
    ACME 节流数组域名、safe_dir 缺失默认返回、数组错误参数落库与阻塞列表，并源级校验接线。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 113 轮 4 项静态断言。
  - 回归：`make php-test` 104 个单测文件全部通过（新增 11 PASS）、
    `kangle-test.sh` 1677 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：WebappAPI 参数/异常响应守卫与 DockerApi 非标量容器 ID/标签值守卫：
  - [webapp.api.php](data/kangle/nodewww/webftp/framework/api/webapp.api.php)：
    `getPhyDir()` 对 `domain`/`dir`/`add_dir` 做标量归一后再比较/拼接，并跳过远端 host
    输出的空行（避免空 domain 命中末尾空行）；`getInfo()` 对 `appid` 标量归一，校验
    HTTP 响应 `code` 存在且为标量、`body` 非标量时回落空串，避免缺失键/数组触发告警。
  - [docker.api.php](data/kangle/nodewww/webftp/framework/api/docker.api.php)：
    `opContainer()`/`doOpContainer()` 对非标量容器 id 归一为空串并按「非法的容器标识」
    拒绝（不再 `(string)array` 告警）；`hasInfraLabelJson()` 仅在标签值为标量时判定
    infra，避免 JSON 标签为数组时 `strval(array)` 告警。
  - 新增 [api_webapp_docker_guard_test.php](tests/php/api_webapp_docker_guard_test.php)（9 PASS）：
    动态覆盖 getPhyDir 数组参数/空 host 行、getInfo 数组 appid 与缺失 code 响应、
    Docker 数组 id 拒绝审计与数组/正常 infra 标签解析，并源级校验守卫接线。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 112 轮 3 项静态断言。
  - 回归：`make php-test` 103 个单测文件全部通过（新增 9 PASS）、
    `kangle-test.sh` 1673 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：伪静态目录 id、文件分片数组入参与 ACME DNS 接口返回兜底：
  - [rewrites.ctl.php](data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php)：
    `show()` 的 GET `id` 与 `edit()`/`del()` 的 POST `id` 统一改用 `ep_request_str()`
    标量解析（数组不再被 `intval(array)` 误判为 1 而误改/误删第一条目录），缺失/非法
    POST id 仍提示「请选择目录」。
  - [filemanager.ctl.php](data/kangle/nodewww/webftp/admin/control/filemanager.ctl.php)：
    `upload()` 的 `chunk`/`chunks` 改用 `ep_request_str()` 解析（缺省 0/1），数组入参
    不再被 `intval(array)` 误判为分片 1。
  - [acmessl.ctl.php](data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php)：
    `dnsRecordDel()` 对非数组 API 返回值补齐失败结构并仅按标量 `code` 审计成功；
    `throttleStatus()` 对非数组状态结果补空数组后再加 `code=0`；`dnsconfig()`/`dns()`
    将 API false 结果归一为空数组，`fail_limit` 非有效标量归零，避免模板遍历告警。
  - 新增 [vhost_rewrites_filemanager_acme_guard_test.php](tests/php/vhost_rewrites_filemanager_acme_guard_test.php)（13 PASS）：
    动态覆盖伪静态数组 id 拒绝、文件分片数组/标量、ACME 删除/节流/凭据页 false 与
    数组返回值归一，并源级校验标量接线。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 111 轮 4 项静态断言。
  - 回归：`make php-test` 102 个单测文件全部通过（新增 13 PASS）、
    `kangle-test.sh` 1670 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：地区封禁数组 status/id、权限文案标量、抗 CC/CDN 只读页会话锁与 CDN 建表守卫：
  - [geoip.ctl.php](data/kangle/nodewww/webftp/vhost/control/geoip.ctl.php)：
    `switchGeo()` 的 `status` 与 `delRegion()` 的 `id` 改用 `ep_request_str()` 标量解析，
    数组不再被 `intval(array)` 误判为 1 而误开启封禁或误删首条规则；`requireGeo()`
    对数组权限返回值安全归为空文案；`show()` 只读页在能力探测/WHM 读链前释放文件会话锁。
  - [anticc.ctl.php](data/kangle/nodewww/webftp/vhost/control/anticc.ctl.php)：
    `anticcFrom()` 只读页在抗 CC 建表/读链前释放文件会话锁。
  - [cdn.ctl.php](data/kangle/nodewww/webftp/vhost/control/cdn.ctl.php)：
    `addTableFrom()` 只读页在 WHM 建表/读链前释放会话锁；`addTable()` 对 `listTable()`
    非数组结果兜底，并按字符串比对 SimpleXMLElement 节点，避免重复建表或告警。
  - 新增 [vhost_geoip_anticc_cdn_guard_test.php](tests/php/vhost_geoip_anticc_cdn_guard_test.php)（10 PASS）：
    动态覆盖地区封禁数组 status/id 拒绝、标量 id 正常删除、数组权限文案回落、地区/抗 CC/CDN
    只读页锁释放顺序与 CDN 建表非数组/SimpleXMLElement 分支。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 110 轮 4 项静态断言。
  - 回归：`make php-test` 101 个单测文件全部通过（新增 10 PASS）、
    `kangle-test.sh` 1666 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：黑白名单 life_time 数组入参、只读页会话锁释放与流量/解析分页脏行守卫：
  - [banip.ctl.php](data/kangle/nodewww/webftp/vhost/control/banip.ctl.php)、
    [whitelist.ctl.php](data/kangle/nodewww/webftp/vhost/control/whitelist.ctl.php)：
    `addBanip()` 改用 `ep_request_str('life_time')` 解析时长（数组不再被 `intval(array)`
    误判为 1 分钟而让封禁/放行意外过期）；`addTableFrom()` 只读页在访问链检查/读取前
    释放文件会话锁，减少同会话并发阻塞。
  - [flow.ctl.php](data/kangle/nodewww/webftp/admin/control/flow.ctl.php)：
    `flowSort()` 跳过非数组脏流量行，`date` 仅取标量 `t`，避免模板逐行下标与
    `strval(array)` 告警。
  - [record.ctl.php](data/kangle/nodewww/webftp/admin/control/record.ctl.php)：
    `recordPageList()` 对 DAO 返回 false 归一为空数组并跳过非数组脏行，避免模板遍历
    告警。
  - 新增 [vhost_whitelist_banip_flow_guard_test.php](tests/php/vhost_whitelist_banip_flow_guard_test.php)（11 PASS）：
    动态覆盖黑白名单数组/标量 `life_time`、非法 IP、只读页锁释放顺序、流量排行
    脏行与查询失败、解析分页脏行与 DAO false 降级。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 109 轮 4 项静态断言。
  - 回归：`make php-test` 100 个单测文件全部通过（新增 11 PASS）、
    `kangle-test.sh` 1662 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：迁移数组参数、节点/登录口令标量守卫、线路同步提前释放会话锁与 kangle 断言稳定性：
  - [migrate.ctl.php](data/kangle/nodewww/webftp/admin/control/migrate.ctl.php)：
    `add()` 对 `migrate_port`/`migrate_temp_del`/`migrate_change_uid`/`migrate_nolog`
    统一走 `ep_request_str()` 标量解析（数组不再被 `intval(array)` 误判为 1 或端口 1），
    `migrate_prefix` 先做标量读取避免 `preg_match(array)` TypeError，会话历史
    `migrate_skey` 非标量时安全降级为空并拒绝。
  - [nodes.ctl.php](data/kangle/nodewww/webftp/admin/control/nodes.ctl.php)：
    `edit()` 对历史 `db_passwd` 做标量归一后再沿用/传入 `fixPriv()`，避免数组口令
    进入密码比较与连接调用或缺失键告警。
  - [session.ctl.php](data/kangle/nodewww/webftp/admin/control/session.ctl.php)：
    管理员 `changePassword()` 读取历史 `node_cfg.passwd`、`login()` 读取
    `node_cfg.user/passwd` 时校验标量，避免数组值触发 `strval(array)` 告警。
  - [views.ctl.php](data/kangle/nodewww/webftp/admin/control/views.ctl.php)：
    `viewsSync()` 在 `getBindDir`/`serverGet` 前即释放文件会话锁，并对 `getBindDir`
    非标量返回值回落空串，避免 `strval(array)` 告警。
  - [kangle-test.sh](tests/kangle-test.sh)：第 91 轮 backupremote 锁顺序断言改为先取
    行号再比较，消除大变量经管道传给 `grep -q` 提前退出在 `pipefail` 下偶发误报。
  - 新增 [admin_migrate_nodes_session_guard_test.php](tests/php/admin_migrate_nodes_session_guard_test.php)（11 PASS）：
    动态覆盖迁移数组端口/选项/前缀/会话安全码、管理员改密数组历史口令、线路同步
    数组 `bind_dir`/`step` 与提前释放会话锁，并源级校验节点/登录口令标量守卫。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 108 轮 5 项静态断言。
  - 回归：`make php-test` 99 个单测文件全部通过（新增 11 PASS）、
    `kangle-test.sh` 1658 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：过滤关键词导出脏行、访问链只读页会话锁释放与多节点脏行/数组开关守卫：
  - [access.ctl.php](data/kangle/nodewww/webftp/admin/control/access.ctl.php)：
    `saveFile()` 导出 `filter.txt` 时跳过非数组/缺 `value`/非标量脏行；`filterFrom()`
    与 `ip()` 只读页在 `new Access` 等待 WHM 前释放文件会话锁，减少同会话并发阻塞。
  - [manynode.ctl.php](data/kangle/nodewww/webftp/admin/control/manynode.ctl.php)：
    `pageList()` 在读取节点/健康探测前释放会话锁，健康聚合循环跳过脏目标行并对
    `node`/`status`/`latency`/`lastcheck` 标量兜底，节点列表跳过非数组脏行并归一
    `name`；`autoSync()` 严格解析 `status` 为 `'0'`/`'1'`（拒绝数组/缺省，避免
    `intval(array)` 误开启）；`toggle()` 释放会话锁并以 `is_array($nodes)` 守卫节点
    结果；`upgradeNode()` 对数组 `error` 回落「接口返回异常」。
  - 新增 [admin_access_manynode_guard_test.php](tests/php/admin_access_manynode_guard_test.php)（10 PASS）：
    动态覆盖过滤导出脏行、多节点列表脏节点/健康探测行、自动同步数组/缺省/0/1 状态、
    停用非数组结果与升级数组错误，并源级校验只读页会话锁释放顺序。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 107 轮 4 项静态断言。
  - 回归：`make php-test` 98 个单测文件全部通过（新增 10 PASS）、
    `kangle-test.sh` 1653 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：通知渠道脏行/数组摘要、辅服务器脏行与 skey 白名单、远程备份历史配置守卫：
  - [notify.ctl.php](data/kangle/nodewww/webftp/admin/control/notify.ctl.php)：
    `decorate()` 跳过非数组脏行并逐字段标量归一，`summarize()` 对数组 `to`/`host`/
    `port`/`chat_id`/`api_base`/`url` 安全降级；`prepareForm()` 对脏行缺失/非标量字段
    与数组 header 值归一；`del()`/`toggle()` 审计目标对脏 `name`/`type`/`enabled`
    回落 `#<id>`；`testSend()` 对脏渠道字段与数组结果字段归一为合法 JSON。
  - [slave.ctl.php](data/kangle/nodewww/webftp/admin/control/slave.ctl.php)：
    `checkSlave()` 对非数组节点行与数组 `skey` 归一为空并拒绝探测；`slaveGetAll()`
    过滤脏行后仍按白名单 `server`/`slave` 输出并剔除 `skey`；`slavePageList()` 跳过
    脏行并归一 `ns`/`skey` 标量，避免模板下标告警。
  - [backupremote.ctl.php](data/kangle/nodewww/webftp/admin/control/backupremote.ctl.php)：
    `addForm()` 对非标量 `backup_remote_type` 回落 `ftp`；`preserveSecret()` 仅沿用
    标量历史值；`validateType()` FTP 分支回填历史主机/账号时做标量守卫，避免数组值
    误判必填或 `trim(array)` 告警。
  - 新增 [admin_notify_slave_guard_test.php](tests/php/admin_notify_slave_guard_test.php)（13 PASS）：
    动态覆盖通知渠道列表/摘要/删除/切换/编辑表单/测试发送脏行、辅服务器检测/JSON/
    分页脏行与 skey 白名单，以及远程备份抗数组历史配置与 `preserveSecret`/`validateType`。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 106 轮 4 项静态断言。
  - 回归：`make php-test` 97 个单测文件全部通过（新增 13 PASS）、
    `kangle-test.sh` 1649 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：健康探测数组开关、服务器/证书分发脏行、备份库配置守卫与 hostcdn 只读页锁释放：
  - [health.ctl.php](data/kangle/nodewww/webftp/admin/control/health.ctl.php)：
    `toggleTarget()`、`setEnabled()`、`saveSettings()` 改用 `ep_request_str()` 解析
    `enabled`/`auto_del`/`notify`，避免 POST 数组被 `intval(array)` 误判为 1 而意外
    开启健康探测/自动移除；`notify` 缺省仍保持开启语义。
  - [servers.ctl.php](data/kangle/nodewww/webftp/admin/control/servers.ctl.php)：
    `tools()` 跳过非数组/缺 `slave` 键/非标量的脏辅服务器行；`serverPageList()`
    过滤非数组及缺 `server` 标量的脏主机行，缺失/非标量 `ns` 补空串，聚合辅服务器
    时校验 `server`/`slave` 标量，保留每行 `slaves` 初始空数组避免模板 `count(null)`。
  - [certdeploy.ctl.php](data/kangle/nodewww/webftp/admin/control/certdeploy.ctl.php)：
    `pageList()` 跳过脏节点行，`del()` 对脏任务行安全回落 `task#<id>` 审计目标。
  - [backup.ctl.php](data/kangle/nodewww/webftp/admin/control/backup.ctl.php)：
    `check_mysql()` 对缺失/非数组 `node_cfg['localhost']` 及非标量
    `db_user`/`db_passwd`/`db_port` 兜底（端口缺失/非法回落 3306），避免空账号
    连接与 PHP 8 下标/字符串转换告警。
  - [hostcdn.ctl.php](data/kangle/nodewww/webftp/admin/control/hostcdn.ctl.php)：
    `hostcdn()` 只读页在 WHM 建表/读链前释放文件会话锁，减少同会话并发请求阻塞。
  - 新增 [admin_health_servers_guard_test.php](tests/php/admin_health_servers_guard_test.php)（18 PASS）：
    动态覆盖健康探测数组开关与缺省语义、服务器工具页/分页列表脏行与辅服务器聚合、
    证书分发脏节点/任务行、`check_mysql` 缺失与脏配置，并源级校验只读页锁释放。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 105 轮 6 项静态断言。
  - 回归：`make php-test` 96 个单测文件全部通过（新增 18 PASS）、
    `kangle-test.sh` 1645 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：域名/SSI/证书台账脏行防护、SSL 域名边界、改库密输入与只读页会话锁释放：
  - [domain.ctl.php](data/kangle/nodewww/webftp/vhost/control/domain.ctl.php)：
    `show()` 在普通站点与 CDN 两个分支跳过非数组脏 `vhostinfo` 行，CDN 回源串对
    非标量 `value` 归一为空串，避免 PHP 8 对字符串/标量写下标抛 TypeError 与
    `strval(array)` 告警。
  - [ssi.ctl.php](data/kangle/nodewww/webftp/vhost/control/ssi.ctl.php)：
    `show()` 跳过非数组/缺 `name`/非标量或空 `name` 的脏映射行，`id` 非标量归零，
    避免脏行告警及渲染空规则。
  - [ssl.ctl.php](data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php)：
    `domainSslForm()`、`domainSsl()`、`domainSslRewrite()` 入口统一以
    `ep_cert_filename_valid($domain)` 校验域名（拒绝 `../`、斜杠/空白/控制字符等
    越界路径字符），并校验 `vhostinfo` 行结构与 `name`/`value` 标量，避免脏行告警。
  - [certledger.ctl.php](data/kangle/nodewww/webftp/vhost/control/certledger.ctl.php)：
    `syncLiveCerts()` 跳过非数组/缺 `type`/`value`/`name`/非标量脏行，归一
    `uid`/`gid`/`doc_root`/`certificate` 标量后再降权读取，避免
    `strncasecmp/explode` 与 `change_to_user` 收到数组触发异常。
  - [session.ctl.php](data/kangle/nodewww/webftp/vhost/control/session.ctl.php)：
    `changeDbPassword()` 校验 `db_type`/`db_name` 为标量且非空，缺失时提示
    「数据库配置缺失，请联系管理员」；确认 `makeDbProduct` 返回对象且方法存在再调
    `password()`，避免脏行或非对象返回导致致命调用。
  - [index.ctl.php](data/kangle/nodewww/webftp/vhost/control/index.ctl.php)：
    `main()` 为缺失/非标量的 `db_quota`/`db_type`/`port`/`module` 补标量默认值，
    `strchr` 前转字符串，并对 `node_info['host']` 判数组与标量。
  - [http3.ctl.php](data/kangle/nodewww/webftp/vhost/control/http3.ctl.php)、
    [hsts.ctl.php](data/kangle/nodewww/webftp/vhost/control/hsts.ctl.php)：
    `http3::save()` 改用 `ep_request_str('status')` 解析，数组开关降级为 0；
    `hsts::requestOpts()` 对 `include_subdomains`/`preload` 数组入参降级为 0。
  - 只读页并发优化：[protection.ctl.php](data/kangle/nodewww/webftp/vhost/control/protection.ctl.php)
    `addProtectionTableFrom()`、[speed.ctl.php](data/kangle/nodewww/webftp/vhost/control/speed.ctl.php)
    `speedFrom()`、[indexfile.ctl.php](data/kangle/nodewww/webftp/vhost/control/indexfile.ctl.php)
    `indexfileFrom()`、[response.ctl.php](data/kangle/nodewww/webftp/vhost/control/response.ctl.php)
    `gzipFrom()`、[hsts.ctl.php](data/kangle/nodewww/webftp/vhost/control/hsts.ctl.php)
    `hstsFrom()`、[http3.ctl.php](data/kangle/nodewww/webftp/vhost/control/http3.ctl.php)
    `show()` 在 WHM/探测前释放文件会话锁，减少同会话多标签并发阻塞。
  - 新增 [vhost_render_ssl_guard_test.php](tests/php/vhost_render_ssl_guard_test.php)（20 PASS）：
    动态覆盖域名页普通/CDN 脏行、SSI 脏映射行、证书台账同步脏行与 uid/gid 归一、
    改库密标量/非对象数据库产品、HTTP3 数组状态与 HSTS 数组选项，并源级校验 SSL
    域名边界、首页 user 兜底、改库密守卫与 6 个只读页会话锁释放顺序。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 104 轮 14 项静态断言。
  - 回归：`make php-test` 95 个单测文件全部通过（新增 20 PASS）、
    `kangle-test.sh` 1639 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：缓存清理脏域名行/失败语义、跳转配置输入边界与只读页会话锁释放：
  - [cacheclean.ctl.php](data/kangle/nodewww/webftp/vhost/control/cacheclean.ctl.php)：
    `cachecleanFrom()` 跳过非数组/缺 `name`/非标量 `name` 的脏域名行并先转字符串，
    避免 PHP 8 `strpos(array)` 抛 TypeError 把缓存清理页打成 500；`cacheclean()` 对
    `apicall` 返回非对象按失败提示处理，`count` 非标量归一为 0、负数归零。
  - [connection.ctl.php](data/kangle/nodewww/webftp/vhost/control/connection.ctl.php)：
    `connectionGet()` 在节点配置缺失时不再 `exit` 输出裸文本，改为 `setLastError` 并
    返回 false，由 `connectionFrom()` 渲染 `showMsg` 友好提示页；`connection` 节点
    缺失/非标量时归一为空串；结果非对象时按获取失败处理，避免致命方法调用。
  - [rewrite.ctl.php](data/kangle/nodewww/webftp/vhost/control/rewrite.ctl.php)：
    `rewriteAdd()` 将跳转方式 `code` 收敛为 `0/301/302/303/307/308` 白名单并拒绝
    域名内嵌空白（原实现负值/任意 code 会绕过跳转域名校验并写入无效 kangle 配置）；
    `rewriteFrom()` 对 `mark_host_rewrite` 的 host 属性显式转字符串避免 null 告警，
    并在读取 WHM 访问链前释放会话锁。
  - [rewrites.ctl.php](data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php)：
    `getRuleList()` 在规则目录不可读时返回空数组而非 false，避免模板 `foreach` 告警。
  - [cache.ctl.php](data/kangle/nodewww/webftp/vhost/control/cache.ctl.php)、
    [webwaf.ctl.php](data/kangle/nodewww/webftp/vhost/control/webwaf.ctl.php)：
    `cacheFrom()`/`webwafFrom()` 只读读取 WHM/探测前释放会话锁，减少同会话多标签页
    并发阻塞；`webwafSwitch()` 对 POST `status` 数组入参降级为 0（原 `(int)array`
    会变成 1 误触发开启），probe 缺失/非标量 `reason`/`endpoint` 安全兜底。
  - 新增 [vhost_read_guard_test.php](tests/php/vhost_read_guard_test.php)（23 PASS）：
    动态覆盖缓存清理脏行/失败语义、connectionFrom/connectionGet 失败与标量兜底、
    rewriteAdd 跳转方式白名单/空白拒绝/301 与通配改写模型，并源级校验只读页会话锁
    释放顺序、getRuleList 空数组兜底与 webwaf 输入/probe 兜底。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 103 轮 9 项静态断言。
  - 回归：`make php-test` 94 个单测文件全部通过（新增 23 PASS）、
    `kangle-test.sh` 1625 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：产品 API 类型白名单/db 名兜底、站点开通提示语修正与计划任务步长上限：
  - [product.api.php](data/kangle/nodewww/webftp/framework/api/product.api.php)：
    `newProduct()` 对 `$product_type` 做 `^[a-z][a-z0-9_]{0,31}$` 白名单校验并
    `class_exists()` 后再 `new`，阻断类型拼进 `load_lib('pub:<type>Product')` 的
    目录穿越加载以及未知类型触发致命 Error；`getDbName()` 对非数组/缺失
    `db_name`/`uid` 与非标量值安全降级为空串。
  - [product.ctl.php](data/kangle/nodewww/webftp/admin/control/product.ctl.php)：
    `sell()` 改用 `$msg !== true` 严格判定 `addVhost()` 结果（原 `$msg != true`
    对非空错误字符串弱比较为 false，会把失败误报为「创建网站成功」）；失败时保留
    字符串错误或生成「修改/创建网站失败」并拼接 `last_error`，`true` 时按 edit
    输出「创建/修改网站成功」。
  - [admincron.api.php](data/kangle/nodewww/webftp/framework/api/admincron.api.php)：
    `checkCronField()` 校验步长 `step` 不超过当前字段上限 `$max`（分钟 ≤59、
    小时 ≤23 等），拒绝 `*/999999999999` 等超大 step 写入 cron 表达式。
  - 新增 [product_cron_guard_test.php](tests/php/product_cron_guard_test.php)（4 PASS）：
    动态覆盖 newProduct 白名单/未知类安全失败、getDbName 缺键/非标量兜底、sell
    成功/失败/字符串错误/末次错误提示，以及 checkCronField 合法范围与超大 step 拒绝。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 102 轮 4 项静态断言。
  - 回归：`make php-test` 93 个单测文件全部通过（新增 4 PASS）、
    `kangle-test.sh` 1616 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：acme 证书部署低负载缓存/数据库更新告警与 shell CLI 入口参数兜底：
  - [apply_all_acme_certs.php](data/kangle/bin/apply_all_acme_certs.php)：
    `findVhostByDomain()` 原来每个证书都重新 `listVhostNotcdn()` 并逐站点查询
    `vhostinfo`，为 O(证书数 × 站点数) 的数据库查询；改为单次运行内构建一次
    `domain => vhost` 静态映射复用（list 1 次、每站点 getDomain 1 次），并跳过
    脏站点/脏域名行与非标量输入，降低批量续期 cron 的数据库负载。
    `updateVhost()` 返回值不再忽略：证书文件已替换但数据库写入失败时打印 WARN、
    加入失败通知并按文件已变更继续触发重载，避免静默丢失配置。
  - [shell.php](data/kangle/nodewww/webftp/framework/shell.php)：
    CLI 入口对 `$_SERVER['argc']` 缺失/非标量按用法错误处理，`Usage()` 对
    `argv[0]` 缺失做标量兜底，避免 `register_argc_argv=0` 等环境产生未定义下标告警。
  - 新增 [acme_shell_guard_test.php](tests/php/acme_shell_guard_test.php)（4 PASS）：
    动态验证域名映射只构建一次（list 1 次 / 每站点 1 次）且大小写/空白归一、脏行
    跳过、缺失返回 null；源级验证 updateVhost 失败告警与 shell argc/argv 兜底。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 101 轮 4 项静态断言。
  - 回归：`make php-test` 92 个单测文件全部通过（新增 4 PASS）、
    `kangle-test.sh` 1612 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：模板环境设置提示语保留、Tplenv API 标量边界与 RealipAPI header 输入边界：
  - [tplenv.ctl.php](data/kangle/nodewww/webftp/vhost/control/tplenv.ctl.php)：
    `index($msg = '')` 保留 `$this->assign('msg', '')` 消除模板未赋值告警，同时不再
    覆盖 `setEnv()` 传入的成功/失败/参数错误提示（原实现先 assign 再调用 `index()`
    把 msg 清空，用户看不到任何保存结果）；`vhostinfo` 历史脏行缺 name/value 或为
    非标量时跳过，避免数组键/未定义下标告警。
  - [tplenv.api.php](data/kangle/nodewww/webftp/framework/api/tplenv.api.php)：
    `setEnv()` 校验 `vhost`/`name`/`value` 必须为标量，非标量直接返回 false；
    `checkEnv()` 对非标量值返回 `ENV_CHECK_NOT_FOUND`，避免 PHP 8 `preg_match(array)`
    抛 TypeError；非法值 `trigger_error` 只记录键名，不回显原始输入（防数组转字符串
    告警与日志注入）。
  - [realip.api.php](data/kangle/nodewww/webftp/framework/api/realip.api.php)：
    `save()` 解析 Header 前先校验标量，数组/对象直接拒绝并返回统一提示，避免
    `strval(array)` 告警。
  - 新增 [tplenv_realip_guard_test.php](tests/php/tplenv_realip_guard_test.php)（8 PASS）：
    动态覆盖 Tplenv checkEnv 非标量/正常 RADIO/TEXT 校验、setEnv 数组拒绝/正常写入/
    非法值仅记键名、tplenv 页面提示语保留与脏 vhostinfo 行跳过、setEnv
    成功/失败/参数错误提示路径，以及 RealipAPI header 标量守卫源级回归。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 100 轮 4 项静态断言。
  - 回归：`make php-test` 91 个单测文件全部通过（新增 8 PASS）、
    `kangle-test.sh` 1608 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：系统计划任务名/命令边界、外部 DNS 更新字段白名单与 CDN 缺失字段兜底：
  - [cron.api.php](data/kangle/nodewww/webftp/framework/api/cron.api.php)：
    `system_add()`/`system_del()` 新增 `validSystemCronName()` 白名单（字母数字开头、
    `._-`、≤64 字节），防止 name 拼入 `/etc/cron.d/<name>` 或 schtasks `/TN` 造成
    路径穿越与命令注入；校验 cron 为数组、circle 枚举、step/cmd/type 为标量及运行
    身份 uid/gid；`unixadd()` 将分钟间隔限制 1-59、命令拒绝控制字符与 cron 特殊符
    `%`；`winadd()` 间隔取整后再拼接。
  - [dns.ctl.php](data/kangle/nodewww/webftp/api/control/dns.ctl.php)：
    `domain_update()` 不再把整个 `$_REQUEST` 交给 DAO，只转发 domains 表白名单标量
    字段（`passwd`/`salt`/`status`/`max_record`/`server`）；数组字段返回 400
    `params(x) invalid`，无可更新字段返回 `nothing to update` 且不触库。
  - [cdn.ctl.php](data/kangle/nodewww/webftp/api/control/cdn.ctl.php)：
    旧 CDN 接口 `sync_vhost_cdn()`/`sync_cdn_domain()`/`getflow()` 对缺失或非标量
    `REMOTE_ADDR`/`SERVER_NAME` 安全降级为空串/主机名，避免 PHP 8 告警并生成
    `http:///` 错误回源地址。
  - 新增 [cron_dns_cdn_guard_test.php](tests/php/cron_dns_cdn_guard_test.php)（9 PASS）：
    动态覆盖系统计划任务名称穿越/斜杠/空白/超长/非标量、非法 circle/数组字段/运行
    身份、非法 step 0/60/abc 与换行、`%` 命令不落盘，DNS `domain_update` 数组拒绝/
    空字段拒绝/白名单转发/写库失败，以及 CDN 缺失字段源级回归。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 99 轮 4 项静态断言。
  - 回归：`make php-test` 90 个单测文件全部通过（新增 9 PASS）、
    `kangle-test.sh` 1604 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：php.ini 注释行解析、通知错误 UTF-8 截断、HSTS 参数与 /proc 解析健壮性：
  - [phpini.lib.php](data/kangle/nodewww/webftp/framework/lib/phpini.lib.php)：
    `np_ini_match_value()` 改为行首锚定并允许键/值前后空白，忽略 `;` 注释掉的历史
    配置行（修复 `; memory_limit = 256M` 被当成当前生效值回显/回写）、兼容 CRLF 行尾
    不再返回尾部 `\r`；非标量键名返回 null 避免 `strval(array)` 告警。
  - [notifychannel.dao.php](data/kangle/nodewww/webftp/framework/dao/notifychannel.dao.php)：
    `cutUtf8()` 修复截断正好落在多字节首字节（如 max=1 截断「é」只剩 0xC3）时直接
    返回导致非法 UTF-8、`json_encode()` 整包失败的缺陷，丢弃残缺首字节；并拒绝
    5-8 字节非法 UTF-8 首字节。
  - [hsts.api.php](data/kangle/nodewww/webftp/framework/api/hsts.api.php)：
    `checkSslPort()` 对缺失/非标量 `port` 字段安全降级；`buildHeaderValue()` 对数组
    `max_age` 直接返回 false；`normalizeDomain()` 非标量返回空串。
  - [sysinfo.lib.php](data/kangle/nodewww/webftp/framework/lib/sysinfo.lib.php)：
    `/proc/uptime` 与 `/proc/loadavg` 解析改为 `preg_split` 并先判空，空内容/裁剪
    容器不再触发未定义下标告警，`loadAvg` 稳定返回字符串。
  - 新增 [ini_utf8_hsts_sysinfo_test.php](tests/php/ini_utf8_hsts_sysinfo_test.php)
    （10 PASS）：覆盖 php.ini 注释行/CRLF/前缀键/非标量键、UTF-8 截断矩阵（ASCII、
    2/3/4 字节字符全部截断位置与长中文错误）、HSTS 归一化/头值/端口缺失字段降级及
    sys_info 无告警调用。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 98 轮 5 项静态断言。
  - 回归：`make php-test` 89 个单测文件全部通过（新增 10 PASS）、
    `kangle-test.sh` 1600 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：WebApp 安装失败回滚/轮询路径边界与后台分页健壮性：
  - [webapp.ctl.php](data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php)：
    `ajaxInstall()` 在新建安装记录失败时直接中止（不再继续在节点落地代码），
    WHM 连接失败或返回非 2xx 时回滚刚写入的 `vhost_webapp` 记录，避免站点文件已
    安装却无记录管理/列表残留未完成项；`ajaxCheckAppinstall()` 校验轮询传入的
    `phy_dir`（非空、≤4096、无 `..` 段与换行等控制字符），不再把畸形路径转交节点。
  - [vhost.ctl.php](data/kangle/nodewww/webftp/admin/control/vhost.ctl.php) /
    [vhostproduct.ctl.php](data/kangle/nodewww/webftp/admin/control/vhostproduct.ctl.php)：
    站点/产品列表总页数改为 `max(1, (int) ceil($count / $page_count))` 并仅在
    `$page > $total_page` 时夹紧到末页，修复空数据时把 page 回写成 0（分页显示
    0/0、下一页请求又被夹回 1）；产品列表 DAO 返回 false 时降级为空数组，避免
    模板 `foreach(false)` 在 PHP 8 告警。
  - 新增 [webapp_pagination_guard_test.php](tests/php/webapp_pagination_guard_test.php)
    （9 PASS）：动态覆盖 WebApp 记录写入失败中止、WHM 连接/非 2xx 回滚新建记录、
    成功保留记录、编辑已有记录失败不回滚、轮询 phy_dir 穿越/空值/换行拒绝与
    合法查询 op 收敛，以及后台分页/空列表源级回归。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 97 轮 3 项静态断言。
  - 回归：`make php-test` 88 个单测文件全部通过（新增 9 PASS）、
    `kangle-test.sh` 1595 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：PHP 版本切换 handler 前缀、防注入/防上传开关幂等与 BIND 检测收敛：
  - [vhost/control/index.ctl.php](data/kangle/nodewww/webftp/vhost/control/index.ctl.php)：
    旧版 `phpset()` 版本切换入口原写死 `1,cmd:<ver>,*`，切到独立 phpXX-fpm 容器
    （`server:` handler）会把站点指向不存在的本地 CGI；现通过
    `modcall('php','php_get_handler_prefix')` 按扩展配置推导前缀并校验 `server:/cmd:`
    枚举，非法值回落 `cmd:`。
  - [vhost/control/antisql.ctl.php](data/kangle/nodewww/webftp/vhost/control/antisql.ctl.php)：
    `antisqlAdd()` 校验 `param_value` 非空、长度 ≤4096 且不含控制字符（空正则会匹配
    全部参数；保留引号/反斜杠以兼容合法 SQL 注入正则，value 由内核转义）；
    `antisqlCheckOn()` 先 `findChain` 判定：已挂载重复开启不再追加重复链、未挂载
    关闭幂等成功、非法 `status` 返回参数错误而非空转报成功。
  - [vhost/control/antiupload.ctl.php](data/kangle/nodewww/webftp/vhost/control/antiupload.ctl.php)：
    `antiuploadAdd()`/`check_filename()` 限制后缀列表 ≤255 字节、≤50 项；
    `antiuploadDel()` 在 WHM 删除前释放文件会话锁（避免阻塞同浏览器请求）；
    `antiuploadStart()` 非法 `status` 返回参数错误。
  - [admin/control/bind.ctl.php](data/kangle/nodewww/webftp/admin/control/bind.ctl.php)：
    构造函数将 `getBindDir()` 非字符串返回值归一为空串，新增 `bindInstalled()` 统一
    检测 `sbin/named`，避免 false 被拼成相对路径误判安装状态；`init()` 非法 step
    返回参数错误而非成功。
  - 新增 [phpswitch_antisql_upload_bind_test.php](tests/php/phpswitch_antisql_upload_bind_test.php)
    （17 PASS）：动态覆盖旧版 PHP 切换 server:/cmd: 前缀、防注入规则校验与开关
    幂等/非法状态、防上传后缀限额与开关状态、BIND 空目录降级/安装检测/非法步骤。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 96 轮 5 项静态断言。
  - 回归：`make php-test` 87 个单测文件全部通过（新增 17 PASS）、
    `kangle-test.sh` 1592 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：白名单 URL 注入收口、FTP 认证路径边界、过滤导入限额与页面健壮性：
  - [whitelist.api.php](data/kangle/nodewww/webftp/framework/api/whitelist.api.php)：
    `validateIp()`/`validateMeth()`/`validateUrl()` 对数组/null 等非标量直接返回 false
    （避免 `strval(array)` 告警）；`validateUrl()` 拒绝控制字符、单/双引号、`<`、`>`、`&`，
    阻断 URL 白名单/黑名单规则闭合 kangle `acl_url` XML 属性注入新 chain/mark 节点。
  - [pureftp_auth.php](data/kangle/bin/pureftp_auth.php)：
    输出 extauth 协议前校验 `doc_root`（必须绝对路径、无 `..`/反斜杠/控制字符）并归一化
    `ftp_subdir`（拒绝 `..` 段与换行等控制字符），阻断历史脏数据越界目录或伪造
    `auth_ok/dir` 协议行；合法账号输出与既有测试协议保持一致。
  - [access.ctl.php](data/kangle/nodewww/webftp/admin/control/access.ctl.php)：
    过滤关键词导入 `readFile()` 增加 2 MiB 文件、20000 行、5000 关键词上限（避免整文件
    `file()` + 巨型正则耗尽内存并长时间占用 FPM）；`applyFilterChanges()` 同样限制 5000
    条；`writeFilterChain()` 在 `mergeKeyword()` 返回非字符串/空串时 fail-closed（空
    `mark_content` 会匹配全站 `text/*` 响应）；`filterFrom()` 对 DAO 返回 false 兜底。
  - [index.ctl.php](data/kangle/nodewww/webftp/admin/control/index.ctl.php)：
    `getSysInfo()` 对 `sys_info()` 返回 false 归一为空数组再写 `os`（避免 PHP 8 标量
    当数组致命错误）；`checkBind()` 校验 `getBindDir()` 必须为非空字符串再 `file_exists`。
  - [php.php](data/kangle/nodewww/webftp/modules/php/php.php)：
    `php_precreate()` 对可选 `resync` / `default_index` 键做 `isset`/`!empty` 判空，消除
    新站/无产品建站时的未定义下标告警。
  - [mime.ctl.php](data/kangle/nodewww/webftp/vhost/control/mime.ctl.php)：
    新增 `normalizeExt()`/`normalizeMimeType()`/`normalizeCacheTime()` 并让 add/update/del
    共用：扩展名限 12 字节白名单字符集（拒绝逗号/空格/斜杠等破坏 `mime,gzip,cache`
    值结构）、MIME 限 64 字节并拒绝 `&`、缓存时间负数归零/超 1 年截断、gzip 归一到 0/1。
  - [indexfile.ctl.php](data/kangle/nodewww/webftp/vhost/control/indexfile.ctl.php) /
    [ssi.ctl.php](data/kangle/nodewww/webftp/vhost/control/ssi.ctl.php) /
    [flow.ctl.php](data/kangle/nodewww/webftp/vhost/control/flow.ctl.php)：
    首页文件 `getInfo` 失败兜底为空数组且顺序号限制 1-1000；SSI 新增拒绝空映射值、顺序号
    限制 1-9999 并检查 `addInfo` 结果；流量图对非数组行与缺失 `t` 字段判空。
  - 新增 [ftp_whitelist_import_guard_test.php](tests/php/ftp_whitelist_import_guard_test.php)
    （25 PASS）：动态覆盖白名单 IP/方法/URL 注入矩阵、过滤链空内容 fail-closed 与 5000
    条上限、admin index `sys_info/getBindDir` 降级、`php_precreate` 缺键无告警、MIME
    三个归一函数，以及 `pureftp_auth.php` 子进程正常认证/错误口令/`..` 穿越/换行注入/
    非法 doc_root/停用账号。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 95 轮 8 项静态断言。
  - 回归：`make php-test` 86 个单测文件全部通过（新增 25 PASS）、
    `kangle-test.sh` 1587 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：WHM/Curl 传输层、证书保存权限窗口与多节点/流量查询收敛：
  - [whm.lib.php](data/kangle/nodewww/webftp/framework/lib/whm.lib.php)：
    `callWhm()` 两处 XML 解析统一使用 `LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING`
    （阻断响应触发外部 DTD/实体网络请求并静默 libxml 告警）；跟随重定向后遍历全部
    `wrapper_data` 取最终 HTTP 状态行（兼容 HTTP/2）再判 401/403；连接失败错误只记录
    节点根地址，不再把含 `s`/`s2` 签名的完整 URL 拼进 `last_error`/日志；`call()`
    构造 `Authorization` 头前剔除 CR/LF；`WhmValue::__toString()` 空子节点返回空串。
  - [whmdom.lib.php](data/kangle/nodewww/webftp/framework/lib/whmdom.lib.php)：
    补齐 `__construct()`（旧方法名 `WhmCall()` 不会被 PHP 当构造函数，实例化后
    `callName/package` 恒空）并保留旧调用兼容；`addParam()`/`buildPostData()`
    非标量值降级为空串（PHP 8 `urlencode(array)` 抛 TypeError）；认证头去 CR/LF；
    `WhmdomClient::get()` 对未初始化/缺节点/非数组结果先判空，避免告警与 `count(null)`。
  - [curl.lib.php](data/kangle/nodewww/webftp/framework/lib/curl.lib.php)：
    仅接受带主机名的 http/https；URL 自带端口优先于 scheme 默认端口（修复显式
    `:8080` 被 `CURLOPT_PORT=80` 覆盖）；端口/超时归一（0/负数回退 15 秒、超过 300
    截断，避免 `CURLOPT_TIMEOUT=0` 无限阻塞）；启用 `CURLOPT_NOSIGNAL` 提升超时可靠性；
    `init()/addParam()/call()` 未初始化安全失败；响应超过 4MiB 标记 overflow 后
    fail-closed 返回失败，不再把截断 JSON 交给业务。
  - [certpair.php](data/kangle/nodewww/webftp/framework/lib/certpair.php) /
    [runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)：
    `ep_replace_cert_pair()` 对空证书/空私钥直接 fail-closed（`write_crt`/`write_key`），
    写入私钥临时文件前 `umask(0077)` 并在结束后恢复，消除默认 0644 到 chmod 间窗口；
    `ep_write_file_atomic()` 在 `fopen('xb')` 创建临时文件后、写入内容前立即 chmod 到
    目标权限，0600 令牌/凭据临时文件不再先以 0644 写入。
  - [security.ctl.php](data/kangle/nodewww/webftp/admin/control/security.ctl.php) 及
    [ssl.ctl.php](data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php) /
    [cert.ctl.php](data/kangle/nodewww/webftp/api/control/cert.ctl.php) /
    [acmessl.ctl.php](data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php)：
    面板 SSL 保存限制单份 PEM ≤1 MiB，临时文件改用随机后缀并拒绝软链；私钥同样先
    `umask(0077)` 写入且 `chmod($key_tmp, 0600)` 失败即清理并中止替换（原忽略返回值）；
    四个证书入口的 openssl 校验加 `@` 抑制非法 PEM 的 E_WARNING 污染输出/JSON。
  - [manynode.ctl.php](data/kangle/nodewww/webftp/admin/control/manynode.ctl.php)：
    `syncDelNodeCdn()` 对 name/host/port/skey 按与 add() 同口径白名单校验（阻断借管理员
    会话向任意 host:port 发请求的盲 SSRF/头污染）；`toggle()` 停用节点时补调
    `cdn::del_node` 通知远端清理并汇总失败告警；`resolveHostIps()` 增加请求内静态缓存，
    解析检查重复主机不再重复阻塞 DNS。
  - [flow.lib.php](data/kangle/nodewww/webftp/framework/lib/flow.lib.php)：
    `getAll()` 对表名做静态白名单校验并提前返回 false，未知表名不再拼出 `from  = ...`
    残缺 SQL 再查询；时间参数统一取整并拒绝 ≤0。
  - 新增 [transport_ssl_node_guard_test.php](tests/php/transport_ssl_node_guard_test.php)
    （39 PASS）：动态覆盖 WHM 结果/空值转换、whmdom 构造与参数归一、Curl 构造归一/
    协议拒绝/未初始化失败、证书成对空值 fail-closed 与 umask 权限、原子写 0600、
    security check_cert 无告警、Flow 白名单聚合读取等路径。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 94 轮 9 项静态断言。
  - 回归：`make php-test` 85 个单测文件全部通过（新增 39 PASS）、
    `kangle-test.sh` 1579 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：防 CC 白名单 XML 注入收口、通知校验返回兜底与证书读取边界：
  - [anticc.ctl.php](data/kangle/nodewww/webftp/vhost/control/anticc.ctl.php)：
    `anticcAdd()` 原对 `whiteip` 仅判含 `.` 就拼进 `acl_srcs` 的 `v` 元素文本（与
    `acl_file_ext` 同属 kangle 不转义 `< > &` 的裸文本模型），普通租户可闭合节点注入
    代理链；现经 `normalizeWhiteIps()`/`validWhiteIpEntry()` 严格校验 IPv4/IPv6、
    CIDR（前缀 0-32/0-128）、起止段（同族且有序）、IPv4 通配，限制单条 128 字节、
    最多 100 条/200 行与 20000 字节原文，同时修复 IPv6 因无 `.` 被静默丢弃；
    `whiteurl` 增加单条 2048 字节、最多 200 条、控制字符与 `]]>` 终止符校验；
    `request`/`second` 负数归一为 0；`anticcCheckOn()` 非法 `status` 返回参数错误
    （原实现空转后仍报成功）。
  - [notify.ctl.php](data/kangle/nodewww/webftp/admin/control/notify.ctl.php)：
    `add()` 对 `notify::validate()` 返回 false/非数组/缺键不再直接读 `['ok']`
    （PHP 8 告警且可能把空配置当通过写库），校验通过但缺 `cfg` 时回退本地归一配置；
    重名校验补 `isset($dup['id'])` 防止畸形行告警。
  - [certinfo.api.php](data/kangle/nodewww/webftp/framework/api/certinfo.api.php)：
    `parse()` 拒绝超过 2 MiB 输入并校验 SAN 扩展为字符串；`readFile()` 基于
    `realpath(doc_root)` 校验最终路径仍在站点根内、拒绝软链/不可读/超 1,024,000
    字节；`flatten()` 跳过嵌套非标量；修正 `sig_alg` 读取不存在的
    `signatureTypeAlg` 导致证书台账算法列恒空（改为 `signatureTypeLN`/`SN` 回退）。
  - 新增 [anticc_notify_certinfo_test.php](tests/php/anticc_notify_certinfo_test.php)
    （23 PASS）：动态验证 CC 白名单注入拒绝/合法多格式/规模上限/非法开关、通知
    validate 返回矩阵与 cfg 回退、证书解析/域名匹配/文件读取越界与大小边界。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 93 轮 4 项静态断言。
  - 回归：`make php-test` 84 个单测文件全部通过（新增 23 PASS）、
    `kangle-test.sh` 1570 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：CDN 旧同步链路边界、站点文件权限隔离与流量写入事务：
  - [cdn.api.php](data/kangle/nodewww/webftp/framework/api/cdn.api.php)：
    `sync_vhost_all()`/`sync_old_node()`/`sync_vhost_cdn()`/`sync_vhost_access()`/
    `getCdnStr()` 读取站点 `access` 统一走 `read_doc_file_b64()`：拒绝软链、非普通
    文件、不可读及超过 8 MiB 的文件（限长读取并复核竞态增长），避免站点用户以
    超大文件拖垮 root 同步进程；`test_node()`/`del_node()`/`del_node_cdn()` 对
    `callEpanel()` 返回 false/null/错误字符串判失败（原直接 `->getCode()` 在 PHP 8
    致命）；`del_cdn()` 聚合各节点结果返回真实 `success/ok/total/errors`（原恒 true）；
    `sync_host_flow()` 校验 `getflow2` 返回对象与 200/404 语义、非法 JSON 降级，
    并为 `sync_vhost_cdn()` 增加 `$skip_test`，批量同步由每站点一次额外探测降为 0
    （N 次网络往返消除）；`delPrefix()` 精确校验节点前缀并跳过空名，异常辅节点不能
    借任意 name 误删本地站点；`sync_vhost_domain()`/`sync_vhost_access()` 配置缺失时
    返回结构化错误而非 `exit()` 打断调用方；`validateListVhResponse()` 校验 `<host>`
    域名标签字符集与回源 `dir` 长度/控制字符；`getDiffArr()` 由 O(n*m) 改哈希索引。
  - [vhost.api.php](data/kangle/nodewww/webftp/framework/api/vhost.api.php)：
    `setSystemFile()` 要求文件名为单段名，并基于 `realpath(doc_root)` 校验最终路径
    仍在站点根内（阻断中间目录软链越界 chmod），原实现只拦最后一段 `is_link`；
    `cleanCache()` 引擎不可达时 `setLastError()+return false`（原直接 `exit()` 把
    原始文本当响应输出）；`addVhost()` 对 `$params['name']` 缺失/数组入参归一。
  - [cdnPrimary.api.php](data/kangle/nodewww/webftp/framework/api/cdnPrimary.api.php)：
    `insert_flow()` 改为捕获 `Throwable`、批量写单事务并校验 `addFlow()`/`commit()`
    返回值，异常/失败回滚后显式返回 false（原 `catch (Exception)` 接不住 PHP 8
    Error 且忽略写入失败）；`sync_localhost_flow()` 对非对象 `getFlow` 结果安全降级。
  - 新增 [cdn_vhost_sync_hardening_test.php](tests/php/cdn_vhost_sync_hardening_test.php)
    （32 PASS）：动态验证站点文件读取上限/软链拒绝、非对象结果降级、del_cdn 聚合、
    sync_host_flow 异常响应/去重探测/前缀校验、缺配置结构化错误、清单域名校验、
    getDiffArr 语义、setSystemFile 越界防护、cleanCache 返回与 insert_flow 事务回滚。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 92 轮 5 项静态断言。
  - 回归：`make php-test` 83 个单测文件全部通过（新增 32 PASS）、
    `kangle-test.sh` 1566 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：CDN 辅节点同步载荷上限/重载判定与远程备份保存边界：
  - [cdnSlave.api.php](data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php)：
    `noticeKangle()` 原实现只判 `$whm->call()` 真值，内核返回 `WhmResult(status=500)`
    也被当成重载成功，主节点误判节点已同步；现按 `getCode()==200` 判定（兼容测试桩
    `true`，null/非对象/false 均失败）。`sync()` 的缓存清理 `url` 数组原先无上限
    （每个 URL 一次 WHM clean_cache 串行往返），现按 `MAX_ITEMS` 截断并显式报错；
    `sync_vhost()` 限制单站点附加证书最多 128 张，并在 `delAllInfo` 清理旧域名失败时
    清理半套站点并显式失败（原残留旧域名仍报成功）。
  - [backupremote.ctl.php](data/kangle/nodewww/webftp/admin/control/backupremote.ctl.php)：
    `save()` 在写库后、`install_cron` 写 `/etc/cron.d` 等慢动作前释放会话文件锁；
    `testRemote()` 对 `remotestorage::testRemote` 返回值补齐 `result/code/msg` 并做
    标量归一（原缺键/数组值会触发 PHP 8 Undefined array key 告警或审计数组）。
  - 新增 [cdn_slave_backupremote_test.php](tests/php/cdn_slave_backupremote_test.php)
    （14 PASS）：动态验证 noticeKangle 结果矩阵、sync URL 超量截断、sync_vhost 附加
    证书上限、backupremote save 释放锁顺序与 testRemote 返回值归一/失败 JSON。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 91 轮 4 项静态断言。
  - 回归：`make php-test` 82 个单测文件全部通过（新增 14 PASS）、
    `kangle-test.sh` 1561 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：缓存属性注入与开启顺序、DNS 线路原子新增与证书任务并发领取：
  - [cache.ctl.php](data/kangle/nodewww/webftp/vhost/control/cache.ctl.php)：
    `cacheAdd()` 对 `max_age`（空值默认 3600，仅允许 1-9 位数字）与 `static`
    （归一 0/1）收口——二者作为 `mark_cache_control` 的 XML 属性写入 access.xml，
    原实现允许引号/尖括号闭合属性注入其它节点；写链前先确保 `!cache_control` 表
    存在（`cacheAddTable()` 改返回严格 bool 并按字符串比对 SimpleXMLElement 表名，
    原失败返回 HTML 字符串恒真）；`cacheCheckOn()` 只接受 `status=1/2`（原实现除 2
    外一律按开启处理，非法值反而打开缓存），并按「建表 → 写默认静态规则 → 挂
    BEGIN」顺序执行，默认规则失败时不再残留指向空表的无效挂载。
  - [speed.ctl.php](data/kangle/nodewww/webftp/vhost/control/speed.ctl.php)：
    `speedAddTable()` 改严格 bool/字符串比对，`speedAdd()`/`speedCheckOn()` 写链
    前确保表存在；`speedCheckOn()` 开启前检查 `findChain` 避免重复追加同名挂载链、
    非法 `status` 不再默认返回成功；`min_size` 负数归一到 0，避免负 XML 属性。
  - [views.dao.php](data/kangle/nodewww/webftp/framework/dao/views.dao.php) /
    [views.ctl.php](data/kangle/nodewww/webftp/admin/control/views.ctl.php)：
    新增 `viewsAddNext()` 用单条 `INSERT ... SELECT COALESCE(MAX(id),0)+1` 原子
    分配主键（原控制器先全表取 MAX(id)+1 再 `INSERT OR REPLACE`，并发添加同 id 时
    后提交者静默覆盖前者已保存线路），字段值经 `daddslashes` 转义、名称冲突返回
    false；`viewsSync()` 非法 `step` 返回 `参数错误`（原实现默认报成功），
    `viewsPageList()` 对 false 查询结果兜底数组。
  - [certtask.dao.php](data/kangle/nodewww/webftp/framework/dao/certtask.dao.php) /
    [certtask.api.php](data/kangle/nodewww/webftp/framework/api/certtask.api.php)：
    `claimTask()` 增加 `next_run <= now` 到期条件（原两个 cron 同时拿到同一到期列表
    时，后者可在前者失败退避后立刻再次领取，造成同一轮重复推送并覆盖 retry 次数）；
    `manualRetry()` 拒绝接管仍在执行中的 running 任务（卡死超过阈值仍可接管），并
    检查状态重置写入结果。
  - [slave.ctl.php](data/kangle/nodewww/webftp/admin/control/slave.ctl.php) /
    [servers.ctl.php](data/kangle/nodewww/webftp/admin/control/servers.ctl.php)：
    `checkSlave()` 对 `test_dns` 返回值做对象/方法判断并补充失败 msg（原非对象会致命，
    false/null 无提示）；`slavePageList()`/`tools()` 对空查询结果兜底数组。
  - 新增 [cache_views_certtask_test.php](tests/php/cache_views_certtask_test.php)
    （25 PASS）：动态验证缓存属性校验/建表 bool/开启顺序/非法状态、views 原子 SQL
    与转义、certtask claimTask 到期条件与 manualRetry running 互斥/失败反馈。
  - 同步更新并扩展 [kangle-test.sh](tests/kangle-test.sh) 第 90 轮 6 项静态断言
    （同时更新 viewsAdd 旧断言为 DAO 原子分配口径）。
  - 回归：`make php-test` 81 个单测文件全部通过（新增 25 PASS）、
    `kangle-test.sh` 1557 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：访问链建表失败处理、地区预设批量建表与定时任务/SSL 边界：
  - [protection.ctl.php](data/kangle/nodewww/webftp/vhost/control/protection.ctl.php)：
    `addProtectionTable()` 改为按字符串分别判断 `BEGIN` 与 `!deny_referer` 是否
    缺失、只补缺失项（原只查目标表，缺表时无条件再 addTable(BEGIN)，已存在时
    内核回报「表名称重名」）；`addProtectionTableFrom()` 删除无条件重复
    `addTable(BEGIN)`（每次进页少一次必败 WHM 往返）并在建表失败时返回明确
    错误页；`emptyAllSettin()` 检查 `emptyTable()` 结果，失败即中止（旧实现继续
    删 BEGIN 并提示成功，残留规则会在重新开启后复活）；`startHotlinking()` 校验
    建表结果后再写链。
  - [banip.ctl.php](data/kangle/nodewww/webftp/vhost/control/banip.ctl.php)：
    `addTable()` 改为返回严格 bool（原失败分支返回渲染后的 HTML 字符串恒为真，
    调用方误判成功继续写链）、表名转字符串比对；`addTableFrom()`/`switchIp()`/
    `switchUrl()`/`addBanipBatch()` 检查建表结果并在失败时报错；开关非法
    `status` 不再落入默认分支返回「成功」，统一返回 `参数错误`。
  - [geoip.ctl.php](data/kangle/nodewww/webftp/vhost/control/geoip.ctl.php)：
    新增 `ensureTables()` 一次 `listTable()` 校验多表，`switchGeo()` 由两次表
    列表往返收敛为一次；`addPreset()` 先收集待加洲并整批只
    `ensureTable(!deny_geo)` 一次，`addRegionRule(..., $table_ready=true)` 复用
    结果（原 6 个大洲各拉一次 WHM 表列表，最多 6 次多余往返），建表失败提前报错。
  - [crontab.api.php](data/kangle/nodewww/webftp/framework/api/crontab.api.php)：
    `runDay()`/`reloadNode()` 严格返回 bool：节点连接失败（false）、XML 解析
    失败（null）、内核非 200（如 500）及节点配置缺 host/端口/非法 host 均判失败
    （原只判 `=== false`，null/500 被当成成功）；`expireUser` 显式传数组参数，
    单节点失败仍不中断其余节点。
  - [capability.ctl.php](data/kangle/nodewww/webftp/vhost/control/capability.ctl.php)：
    `capabilityGet()` 补齐与页面同口径的 `checkAccess('ent')` 校验，未开通产品
    直接请求返回 403 JSON 且不释放会话锁/不调用 WHM。
  - [ssl.ctl.php](data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php)：
    `ssl()`/`domainSsl()` 在站点行缺失时提前明确拒绝（避免以降权调用传入空
    uid/gid 在 PHP 8 抛 TypeError，且 domainSsl 不再先写库）；`sslForm()` 读取前
    用 `ep_cert_filename_valid()` 过滤历史脏证书文件名；`http2()` 状态归一为 0/1。
  - [hostcdn.ctl.php](data/kangle/nodewww/webftp/admin/control/hostcdn.ctl.php)：
    `delHostcdn()` 删除 ID 先 `intval` 并拒绝负值。
  - [certdeploy.ctl.php](data/kangle/nodewww/webftp/admin/control/certdeploy.ctl.php)：
    新增 `normalizeResult()`，`listTasks`/`taskDetail`/`createTask`/`manualRetry`/
    `install_cron` 返回 false/null 时回落完整默认结构，不再对 false 取下标产生
    PHP 8 告警。
  - 新增 [access_chain_cron_test.php](tests/php/access_chain_cron_test.php)（43 PASS）：
    提取真实控制器方法动态验证防盗链建表/清空失败分支、banip 建表 bool、
    geoip ensureTables/addRegionRule、cron 节点结果矩阵、capability 权限顺序、
    ssl 空站点行/脏证书文件名/http2 归一、certdeploy 归一与静态接线。
  - 同步扩展并更新 [kangle-test.sh](tests/kangle-test.sh) 第 89 轮 9 项静态断言。
  - 回归：`make php-test` 80 个单测文件全部通过（新增 43 PASS）、
    `kangle-test.sh` 1551 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：平台/DNS 计数改 SQL 聚合、导入/修复参数边界与空域名重建：
  - [vhost.dao.php](data/kangle/nodewww/webftp/framework/dao/vhost.dao.php) /
    [domains.dao.php](data/kangle/nodewww/webftp/framework/dao/domains.dao.php) /
    [records.dao.php](data/kangle/nodewww/webftp/framework/dao/records.dao.php)：
    新增 `countCdnVhost($prefix)`、`countVhostNotCdn($prefix)`、`domainCount()`、
    `recordCount()` 四个单行 `SELECT COUNT(*)` 聚合方法（前缀参与 SQL 前统一
    `daddslashes`，查询失败分别返回 0 / false）。
  - [platform_ctl.php](data/kangle/nodewww/webftp/crontab/platform_ctl.php)：
    `platform_status()` 原先把 vhost 全行、DNS 全表 domains/records 读进 PHP 只为
    `count()`（`np.sh status` / `health` / reconcile 周期调用，DNS 记录量大时
    内存与 IO 放大明显）；现新增容错 `platform_count()` 并全部改走 SQL 聚合；
    同时修正 `vhosts.cdn`——原调用 `listCdnVhost(null, ...)` 无前缀过滤返回
    全部站点，导致 cdn 数恒等于 total，现真正统计 `@` 前缀 CDN 站点数。
  - [cdn_ctl.php](data/kangle/nodewww/webftp/crontab/cdn_ctl.php)：
    `status` 的 `local_vhosts` 改为 `countVhostNotCdn('@')` 聚合，不再用
    `listVhostNotcdn('@', array('name'))` 拉取全部站点名仅做计数。
  - [dns.ctl.php](data/kangle/nodewww/webftp/admin/control/dns.ctl.php)：
    「重建全部域名 zone」原只遍历 `records.domain`，没有任何解析记录的空域名
    （刚创建/清空后）会被漏建；现以 `domains.domainList(null, array('name'))`
    为主并集 records 中出现的域名（兼容历史孤儿记录）。
  - [utils.api.php](data/kangle/nodewww/webftp/framework/api/utils.api.php)：
    `syncVhost()` 对 `db_host`/`db_name`/`db_port` 做白名单与 1-65535 校验（三者
    直接拼进 PDO DSN，`;`/空白/斜杠/引号可注入额外 DSN 参数或指向本地 socket），
    `fixPriv()` 同样拒绝畸形 `db_host`（`mysqli_connect` 支持 host:port/socket
    路径）；`syncVhost()` 导入时 passwd 写 SQL `NULL`（原 `$pdo->quote('null')`
    会写入字符串 `'null'`），并转义输出站点名（`htmlspecialchars`）。
  - 新增 [platform_count_lowload_test.php](tests/php/platform_count_lowload_test.php)
    （20 PASS）：用桩 DAO 验证四个 COUNT 方法 SQL/转义/失败返回值、提取真实
    `platform_count()` 验证数字/非数字/异常分支、动态验证 `syncVhost`/`fixPriv`
    拒绝畸形 DSN 参数且不触发查库/连接，并断言全部源码接线。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 88 轮 6 项静态断言。
  - 回归：`make php-test` 79 个单测文件全部通过（新增 20 PASS）、
    `kangle-test.sh` 1542 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：DNS zone 发布单查询、记录边界校验与节点配置归一：
  - [bind.api.php](data/kangle/nodewww/webftp/framework/api/bind.api.php)：
    `getDomainZones()` 原用 `recordListByDomain($domain, false)` +
    `recordListByDomain($domain, true)` 两次 SQL 取回同一域名的非 any/any 记录，
    而每次记录增删/域名变更都会经 `writeZoneFile()` 调用本方法；现合并为一次
    `records.recordList` 查询后在 PHP 侧按 view 分组（先非 any 行、后 any 行补充，
    自定义 view 同名记录仍不被 any 覆盖），每次发布少 1 次查询并消除两次查询间
    并发写入的快照不一致；`domainWriteConf()` 输出每条记录前按
    `RecordAPI::normalizeRecord()` 同口径再校验（name 拒绝控制字符/空白/引号/
    反斜杠/分号/斜杠，type 仅 `[A-Z0-9]{1,16}`，value 拒绝控制字符，ttl 非负），
    历史脏数据/备份恢复/直接写库绕过 API 校验时整份 zone 拒绝发布并给出明确错误
    （不静默丢弃记录，也不让换行注入额外记录或 zone 指令）；`checkBind()` 的
    `strripos(..., "running")` 与 `getBindSkey()` 的 `stripos(..., "secret")` 改为
    `!== false`，命中位置 0 时不再误判失败。
  - [dns.ctl.php](data/kangle/nodewww/webftp/api/control/dns.ctl.php)：
    `sync_record()` 原先直接把 `$_SERVER['REMOTE_ADDR']` 传给
    `bind.writeDomainConfig()`：缺失/非字符串时归一为 `null`，会把从节点同步
    降级成按主节点配置生成。现缺失/空白直接 `whm_return(400)`。
  - [domain.api.php](data/kangle/nodewww/webftp/framework/api/domain.api.php)：
    `validDomainName()` 与 `BindAPI::validDomain()` 对齐拒绝 `..` 段，避免
    「先写库后被 bind 拒绝再回滚」的无效写入与并发可见窗口。
  - [nodes.ctl.php](data/kangle/nodewww/webftp/admin/control/nodes.ctl.php)：
    `edit()` 节点名限制为 `[A-Za-z0-9_.-]{1,64}`（会作为 `node_cfg` PHP 数组键
    与跳转 URL 参数，原仅剔除控制字符）；`ep_port`/`port`/`db_port`/`sqlsrv_port`
    统一 intval 并限定 1-65535，非法回退默认 3312/3311/3306/1433，杜绝非数字
    端口写入 node_cfg 破坏后续连接 URL。
  - 新增 [dns_bind_guard_test.php](tests/php/dns_bind_guard_test.php)（18 PASS）：
    动态验证 `getDomainZones` 仅 1 次 `recordList`/0 次 `recordListByDomain` 且
    分组语义保持、`domainWriteConf` 对 7 类恶意记录（换行注入/空格/type 夹带/
    value 控制字符/负 ttl/数组字段/空 type）全部拒绝且不落盘、合法 A/MX/TXT
    记录通过校验并写出无临时文件残留、`DomainAPI::validDomainName` 的 `..` 边界。
  - 同步修正旧夹具 [dns_empty_publish_test.php](tests/php/dns_empty_publish_test.php)
    的 `recordList` 桩；扩展 [kangle-test.sh](tests/kangle-test.sh) 第 87 轮 6 项
    静态断言。
  - 回归：`make php-test` 78 个单测文件全部通过（新增 18 PASS）、
    `kangle-test.sh` 1536 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：DNS/ACME 能力层低负载快路径、主密钥与日志健壮性加固：
  - [dnsapi.api.php](data/kangle/nodewww/webftp/framework/api/dnsapi.api.php)：
    `ensureTables()` 原来每次调用都无条件执行 2 条 `CREATE TABLE IF NOT EXISTS`
    与 1 条 `CREATE INDEX IF NOT EXISTS`——DNS 凭据页、签发回调与 TXT 管理高频
    调用时反复触发 SQLite 写语句流程，与凭据保存/审计写入争抢写锁。现新增
    `schemaReady($pdo)`：一条 `sqlite_master` 只读查询确认两表一索引齐全即直接
    返回，任一缺失才落到幂等建表补齐（SQLite 3.7.17 兼容）；`providers()` 的
    11 家平台描述表改为静态缓存，`isProvider()/pluginOf()/credentialEnv()` 等
    热路径不再每次重建数百项数组；`http()` 补 `curl_init() === false` 守卫，
    非法 URL/扩展异常返回结构化 `neterr` 而非 PHP 8 TypeError 500；`apilog()`
    将消息中的 `\r\n`/`\r`/`\n` 压成空格（防 API 错误文本注入伪造日志行）。
  - [dnsapi.api.php](data/kangle/nodewww/webftp/framework/api/dnsapi.api.php)
    （主密钥与凭据可用性）：
    `credKey()` 对已存在的主密钥文件每次加载都 `chmod 0600` 收敛（历史 umask
    过宽留下的 0644 密钥及时收紧）；首次并发创建的重试等待改为仅当密钥文件
    mtime 在 2 秒内（创建方可能仍在写入）才继续重试，已稳定存在的损坏短文件
    立即失败，不再让每次凭据操作都空等约 200ms。
  - [acmethrottle.api.php](data/kangle/nodewww/webftp/framework/api/acmethrottle.api.php)：
    `ensureTable()` 同样增加 `schemaReady($pdo)` 只读快路径，`acme_order_guard`
    已存在时跳过 `CREATE TABLE`；`recordFail()` 清理错误文本改用不带 `/u` 的
    `preg_replace`（CA 返回非法 UTF-8 时带 `/u` 会得到 null 并让 `mb_substr(null)`
    产生弃用告警）；`status()` 默认输出补齐 `provider`/`ca` 键，调用方直取
    下标不再告警。
  - 新增 [dnsacme_lowload_guard_test.php](tests/php/dnsacme_lowload_guard_test.php)
    （25 PASS）：真实 SQLite 临时库动态验证 dnsapi/acmethrottle 的 `schemaReady`
    空库/齐全/缺索引判定与建表结果、`providers()` 缓存内容、`apilog` 单行化、
    首次主密钥生成 0600 与加解密、子进程验证存量 0644 权限收敛与损坏密钥
    快速失败（<150ms）、ACME 失败节流完整语义与非法 UTF-8 错误文本单行存储。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 86 轮 7 项静态断言。
  - 回归：`make php-test` 77 个单测文件全部通过（新增 25 PASS）、
    `kangle-test.sh` 1530 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：Docker 容器访问边界修复、节点 URL 构造校验与多节点/迁移/从节点守卫：
  - [docker.api.php](data/kangle/nodewww/webftp/framework/api/docker.api.php)：
    两处容器边界防护失效：
    1) `doOpContainer()` 用 `inspect -f '{{json .Config.Labels}}'` 的输出直接
    `stripos('com.nextpanel.role=infra')`，而 JSON 实际是
    `{"com.nextpanel.role":"infra"}`，永不命中——基础设施容器（kangle/mysql/
    php-fpm）二次防护形同虚设，管理员接口可直接启停；现由
    `hasInfraLabelJson()` 用 `json_decode()` 精确判断 `com.nextpanel.role === 'infra'`
    并保留非 JSON 兜底，列表过滤同步改为逗号项精确匹配 `hasInfraLabelText()`；
    2) 排除面板自身容器写成 `strpos($id, $self) === 0`（方向写反）：Docker 允许
    用 12 位短 ID 指代容器，短 ID 永远不是 64 位自身 ID 的前缀，传短 ID 即可
    绕过检查重启/停止面板导致失联；现 `isSelfContainer()` 双向按前缀比较，且
    `selfId()` 优先读取容器内 `/etc/hostname`（天然短 ID）、cgroup 正则不区分
    大小写、mountinfo 只接受被 `/` 包住的 64 位 hex（不再误匹配镜像层 ID）。
  - [nodes.api.php](data/kangle/nodewww/webftp/framework/api/nodes.api.php)：
    `makeEpanelWhm()` 将 host 直接拼进 `http://<host>:<port>/`，原无任何格式
    校验；现与 `CdnPrimaryAPI::nodeHosts()` 同口径白名单（域名/IPv4/裸 IPv6 冒号），
    非法 host 触发日志并返回 false（调用方原有 `if (!$whm)` 守卫全部生效），
    端口 0/越界统一回退 3312，杜绝畸形 URL 令节点连接永久失败。
  - [migrate.ctl.php](data/kangle/nodewww/webftp/admin/control/migrate.ctl.php)：
    `callWhm()` 未判 `makeEpanelWhm()` 返回 false 就直接 `->callEpanel()`，
    PHP 8 下在非法迁移主机配置时直接致命错误 500；现返回 false 由上层统一
    `!is_object($result)` 降级报错。
  - [manynode.ctl.php](data/kangle/nodewww/webftp/admin/control/manynode.ctl.php)：
    `add()` 主节点 host 补齐格式校验（原只校验 backup_host）、端口 0/负数/越界
    归一 3312；`toggle()` 改为逐节点检查删除结果，失败节点如实列出（原实现
    忽略 del 返回值仍提示「N 个辅节点已移除」），并防护历史行缺 name 的告警。
  - [slave.api.php](data/kangle/nodewww/webftp/framework/api/slave.api.php)：
    `slaveUpdate()` 缺失或非标量 `skey` 字段时归一为空串走「留空沿用旧值」分支，
    消除 PHP 8 Undefined array key 告警与脏写入。
  - 新增 [docker_container_guard_test.php](tests/php/docker_container_guard_test.php)
    （33 PASS）：用可注入 `run()/selfId()` 的桩子类动态验证完整/短/大写自身 ID
    拒绝、infra JSON 标签（纯/多标签/大小写）拒绝且不执行 docker 动作、标签值
    `infrastructure` 不误伤、inspect 失败与非法 ID 拒绝、列表过滤（infra/自身短 ID/
    `infra2` 标签不误伤）、`makeEpanelWhm` IPv4/IPv6/localhost/非法 host/端口回退，
    并断言全部源码接线。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 85 轮 7 项静态断言。
  - 回归：`make php-test` 76 个单测文件全部通过（新增 33 PASS）、
    `kangle-test.sh` 1523 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：CDN 主从同步事务一致性、大载荷分片、批量预取与缓存清理 URL 校验加固：
  - [cdnSlave.api.php](data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php)：
    旧实现把 access/证书文件的 `rename` 与删除放在数据库事务内直接执行：`commit`
    失败回滚后数据库里的站点仍然存在，但线上 access/证书文件已被覆盖或 unlink，
    站点立即失联；失败站点只清理 `vhostinfo` 不清理主行，事务提交后留下残缺站点。
    现新增暂存队列 `pending_ops`：事务内只写同目录临时文件并登记操作，`commit` 成功
    后才由 `flushPendingOps()` 按序 rename/unlink，回滚或单站点失败由
    `discardPendingOpsSince()` 只清理临时文件、旧文件原样保留；`sync_vhost()` 三条
    失败路径统一走 `cleanupFailedVhost()` 清理 vhost 主行与半套域名，只有完整落库
    的站点才进入 `reload_vh` 名单；`delVhost`/`delAllInfo` 返回 `false` 时显式抛错
    整体回滚（影响 0 行仍视为成功，保持幂等）；`uid` 载荷只保留 `[A-Za-z0-9_.-]`
    并截断，阻断数组拼接告警与脏账号名落库；缓存清理 URL 提前拒绝控制字符/空白，
    避免坏 URL 进入错误消息后随 WHM XML 响应回传导致整份响应解析失败。
  - [cdnPrimary.api.php](data/kangle/nodewww/webftp/framework/api/cdnPrimary.api.php)：
    `sync_node_vhost()` 旧实现把一次同步的全部站点/证书打成一个 JSON POST，大量站点
    或大证书时请求体超过辅节点 `post_max_size` 被整包丢弃，同步永远失败。现新增
    `splitJsonBatches()` 按 100 条 / 4 MiB 分片（单条超限独立成批不丢数据），
    `sync`/`del`/`url` 分段多次调用，协议字段不变、辅节点幂等；`sync()` 与
    `sync_node_vhost()` 对 `~` 缓存清理 URL 同样拒绝控制字符与空白；`sync_node_vhost()`
    改用 `vhostinfo.getAllMap()` 批量预取本批站点附加信息，`load_vhost_info()` 接收
    预取映射，全量同步的 vhostinfo 查询从 N 次降为 ceil(N/500) 次（消除 N+1）。
  - [vhostinfo.dao.php](data/kangle/nodewww/webftp/framework/dao/vhostinfo.dao.php)：
    新增 `getAllMap(array $vhosts)`：500 站点/片 `IN` 查询按站点分组返回全部附加
    信息，查询失败返回空数组不中断同步。
  - [vhost.dao.php](data/kangle/nodewww/webftp/framework/dao/vhost.dao.php)：
    `listCdnVhost()` 前缀参与 SQL 字符串比较，补齐 `daddslashes()` 纵深转义。
  - 新增 [cdn_sync_consistency_test.php](tests/php/cdn_sync_consistency_test.php)
    （47 PASS）：用真实临时 CDN 目录 + 事务快照桩动态验证提交失败时旧文件不被覆盖/
    删除且无临时文件残留、提交成功才落盘、失败站点清理主行且不发布文件、混合批次只
    reload 成功站点、删除写库失败/影响 0 行语义、uid 数组与非法字符清洗无告警、缓存
    清理 URL 控制字符拒绝、`splitJsonBatches` 条数/字节/非法 UTF-8 边界、
    `getAllMap` 分片与错误处理、`listCdnVhost` 前缀转义。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 84 轮 8 项静态断言。
  - 回归：`make php-test` 75 个单测文件全部通过（新增 47 PASS）、
    `kangle-test.sh` 1516 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：进程守护参数命令注入、清理缓存 URL 边界、CDN 辅助节点 XML 转义与首页/流量巡检低负载优化：
  - [process.api.php](data/kangle/nodewww/webftp/framework/api/process.api.php)：
    `daemon()` 生成的 `easypanel_shell.whm` 模板把 `${shell_call}` 与
    `${arg1}`..`${arg5}` 原样替换进 `<command>` 由节点 shell（`runas='system'`）解析。
    旧实现仅白名单校验 `$shell_call`，`$args` 原样 `addParam`：`cdnPrimary::daemon_sync()`
    会传入站点名或 `'~' . $url`（清理缓存 URL 由站点用户在 `cacheclean` 入口提交，
    仅校验域名归属与空白，`: /path` 中的 `;`、`$()`、反引号均可通过），可在 root
    权限下注入任意命令。现只接受 `arg1`..`arg5` 并统一 `escapeshellarg()`，shell
    解析后 `shell.php` 仍收到未加引号的原值；非标量降级为空串、未知键丢弃。
  - [vhost.api.php](data/kangle/nodewww/webftp/framework/api/vhost.api.php)：
    `cleanCacheUrlAllowed()` 原先在 `$vh` 为空（管理员/节点内部调用）时提前
    `return true`，跳过 `is_scalar`/空白/控制字符校验，数组 URL 会在后续
    `'~' . $url` 触发 TypeError、空白 URL 会污染参数。现标量与空白/控制字符校验
    前置到空 `$vh` 早退之前，所有调用方同一边界。
  - [api/control/cdn.ctl.php](data/kangle/nodewww/webftp/api/control/cdn.ctl.php)：
    `build_vh()` 输出会被主节点 `cdn.api::sync()` 原样落盘为 kangle
    `vh.d/<节点>.xml` 并加载；原实现直接拼接站点名/状态/域名/回源串到单引号属性
    且不做转义，历史脏数据含 `'` 或 `&` 可破坏整个辅节点 XML 或闭合属性注入节点。
    现与 [shell.api.php](data/kangle/nodewww/webftp/framework/api/shell.api.php)
    同口径使用 `utils.xmlencode()`，并补齐缺失 `status`/畸形域名行/CLI 下
    `SERVER_NAME` 缺失的守卫（不再产生告警或 TypeError）。
  - [shell.api.php](data/kangle/nodewww/webftp/framework/api/shell.api.php)：
    `check_flow()` 原先已调用 `getListflow('flow_month', $t)` 取出本月全部站点流量，
    却在循环内逐站点再调 `getMonthFlow($name, $t)`（N+1 次 SQLite 查询，且前一次
    结果闲置）。现按 `name` 预建索引，循环内 O(1) 查表，查询次数由 N+1 降为 1；
    流量行缺字段安全按 0 处理，缺记录站点仍按原日志语义跳过、不误放开超流量站点。
  - [index.ctl.php](data/kangle/nodewww/webftp/vhost/control/index.ctl.php)（用户首页）：
    `main()` 每次刷新都串行调用 `core.whm info`、`core.whm list_tvh`（5s 超时）与
    `get_quota`，并全程持有文件会话锁。现新增 `kangleInfoCached()`（默认 60s 会话缓存）
    与 `subTempleteListCached()`（按「节点:主模板」缓存 300s），WHM 失败时回退旧值并
    约 10s 后再试；渲染前 `ep_session_release_lock()` 释放会话锁，降低高频刷新/多标签
    页的 WHM 压力并提升控制台抖动时的可用性。
  - 新增 [daemon_shell_guard_test.php](tests/php/daemon_shell_guard_test.php)（13 PASS）：
    用桩 WhmCall/Whm 动态验证非法 `shell_call` 拒绝、注入载荷参数被 `escapeshellarg`
    包裹且未知键丢弃，并用真实 `/bin/sh` 解析拼出的命令片段确认参数还原原值且未执行
    注入命令；动态覆盖 `cleanCacheUrlAllowed` 域名/通配/空 vh 标量与空白边界。
  - 新增 [cdn_xml_guard_test.php](tests/php/cdn_xml_guard_test.php)（5 PASS）：动态渲染
    `build_vh` 并用 SimpleXML 解析验证含引号/尖括号/`&` 的站点名、状态、域名、回源串
    转义后可还原，畸形行跳过、缺字段/缺 `SERVER_NAME` 无告警。
  - 新增 [checkflow_batch_test.php](tests/php/checkflow_batch_test.php)（6 PASS）：
    验证 `check_flow` 仅 1 次 `getListflow`、0 次 `getMonthFlow`，超流量关停/恢复/
    跳过语义不变，缺 `flow` 字段与查询失败场景安全处理。
  - 新增 [vhost_index_cache_test.php](tests/php/vhost_index_cache_test.php)（12 PASS）：
    通过桩 `apicall` 验证 kangle 信息/子模板列表缓存命中、过期刷新、WHM 失败回退与
    10s 节流，无缓存失败降级，以及 `main()` 使用缓存方法并在渲染前释放会话锁。
  - 同步扩展 [kangle-test.sh](tests/kangle-test.sh) 第 83 轮 6 项静态断言，并更新
    旧产品流量探针的 `getListflow` 桩为生产口径 `name+flow` 行。
  - 回归：`make php-test` 74 个单测文件全部通过（新增 13+5+6+12 PASS）、
    `kangle-test.sh` 1508 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：管理端 gzip 配置注入、CDN 封禁 IP 严格校验、审计表探测快路径与重型动作会话锁补齐：
  - [admin/control/response.ctl.php](data/kangle/nodewww/webftp/admin/control/response.ctl.php)：
    `addGzip()` 原先将请求 gzip 值原样作为 `acl_header val` 下发，而 kangle 生成 XML
    属性时不转义单引号/尖括号（vhost 端已用 `ep_strip_html_chars(filterParam(...))`
    过滤，admin 端遗漏）：管理员/CSRF 侧可控值可闭合属性注入其它配置节点或破坏
    `access.xml` 解析。现与用户端同口径剥离引号/尖括号/反斜杠/控制字符，空值或纯
    危险字符直接拒绝且不再触碰 WHM，并移除无用的 `getRole('vhost')` 调用。
  - [vhost/control/cdn.ctl.php](data/kangle/nodewww/webftp/vhost/control/cdn.ctl.php)：
    `checkIp()` 原以 `is_numeric()` 逐段判定，放行 `1e9.2.3.4`、`999.1.1.1`、
    `1.2.3.4/+1`、越界 CIDR 前缀（`/33`、`/129`）等非法值写入 kangle `acl_src`，
    规则静默失效或配置异常；现复用
    [whitelist.api.php](data/kangle/nodewww/webftp/framework/api/whitelist.api.php)
    的 `validateIp()`（IPv4/IPv6 + 前缀范围，与 banip 端同一口径），非标量入参直接
    拒绝。
  - [audit.dao.php](data/kangle/nodewww/webftp/framework/dao/audit.dao.php)：
    `ensureTable()` 每个触发审计的请求首次调用都会无条件执行 4 条
    `CREATE TABLE/INDEX IF NOT EXISTS`（FPM 下进程内 static 标记每请求重置），表结构
    稳定后全是 no-op 却仍要解析 SQL/检查 schema。现先以 1 条 `sqlite_master` 只读查询
    确认表与 3 个索引齐全，齐全直接放行；任一缺失才回退原幂等 DDL 补齐。正常请求的
    审计写入路径由 5 条语句降为 1 条 INSERT，降低高并发下 SQLite schema 检查与写锁
    竞争，且索引缺失仍可自动修复。
  - 会话锁补齐（流畅性 / 高并发）：用户端 `index::dbadmin`（MySQL 授权/回收）、
    `index::phpset`（切换 PHP 版本）、`index::changeSubtemplete`、`index::ftp`、
    `tplenv::setEnv`、`shell::mysqldumpout` / `remotemysqldumpin` / `mysqldumpin` /
    `bakupweb` / `restoreweb`，管理端 `session::changePassword`（改 kangle 口令并写
    本地配置）与 `index::rebootSystem` 在慢动作前统一 `ep_session_release_lock()`，
    避免重型操作期间阻塞同浏览器其它标签页请求。
  - 新增 [config_input_guard_test.php](tests/php/config_input_guard_test.php)（16 PASS）：
    提取 runtime.php 真实 `ep_request_str/filterParam/ep_strip_html_chars` 与 admin
    `addGzip` 方法体动态验证合法 Content-Type 保存、引号/尖括号剥离防属性注入、空值/
    控制字符拒绝、写链失败反馈与会话锁顺序；动态覆盖 `cdn.checkIp` 合法 IPv4/IPv6/
    CIDR 与指数/越界/带符号/前缀越界/注入字符/非标量拒绝，并断言源码接线与校验顺序。
  - 新增 [audit_schema_test.php](tests/php/audit_schema_test.php)（8 PASS）：以带计数的
    PDO 子进程验证空库首次 1 次探测 + 4 条 DDL 建表与索引完整、结构齐全的新进程仅 1 条
    `sqlite_master` 探测且 0 条 DDL、正常 `add()` 整个请求仅 1 条 INSERT 且字段正确、
    删除索引后能重新检测并补齐、源码探测位于 DDL 之前。
  - 扩展 [polling_session_lock_test.php](tests/php/polling_session_lock_test.php)
    （434→458 PASS）覆盖 12 个新增释放动作；[kangle-test.sh](tests/kangle-test.sh) 新增
    第 82 轮 5 项静态断言。
  - 回归：`make php-test` 70 个单测文件全部通过（新增 16+8 PASS、polling 458 PASS）、
    `kangle-test.sh` 1502 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：远程存储路径归一化、WebDAV/S3 响应边界与越界删除防护：
  - [remotestorage.api.php](data/kangle/nodewww/webftp/framework/api/remotestorage.api.php)：
    `RemoteStorage::fullPath()` 原先原样拼入 `..`：配置、文件名或远端响应带
    `../` 时，SFTP/WebDAV/FTP 会请求到配置根目录之外甚至删除其它远端目录。现由
    `normalizeRemotePath()` 规范化路径段，相对路径中的 `..` 最多回退到 root 边界
    （不会弹出 root 段），空 root 时上位段直接忽略。
  - WebDAV `deleteDir()` 原先直接 `DELETE` PROPFIND 响应里的 `<href>`：被控/异常
    WebDAV 服务端返回 `http://evil/...` 绝对 href 时，面板会带 Basic 凭据向其它
    主机发 DELETE（SSRF/凭据外泄）。现 `webdavChildName()` 只接受当前集合下的
    单段子项名（拒绝其它绝对路径、`..`、嵌套路径），并用配置的 base 重建子项 URL；
    子项删除失败/非 200/202/204/404 不再静默而是如实返回失败。
  - S3 `deleteDir()` 原先直接 `DELETE` ListObjects 返回的任意 `<Key>`：异常端点可
    返回待删前缀之外的 Key 造成越界删除。现要求每个 Key 必须以当前删除前缀开头，
    否则中止并报错；`validate()` 增加 Bucket 字符白名单与拒绝 `..`；`scheme`
    统一转小写，避免 `HTTPS://` 下端口/Host 头判定偏差。
  - 新增 [remotestorage_path_guard_test.php](tests/php/remotestorage_path_guard_test.php)
    （20 PASS）动态覆盖：fullPath 正常拼接/内部回退/不越 root/空 root、urlFor
    去 `..`、webdavChildName 各类 href（同源/绝对他主机/越界/嵌套/编码/相对/自身）、
    S3 scheme 小写、Bucket 校验及源码接线断言。
  - 回归：`make php-test` 68 个单测文件全部通过（新增 20 PASS）、`kangle-test.sh`
    1497 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：通知 Webhook 模板转义、请求头控制字符与 SMTP IPv6 边界：
  - [notify.api.php](data/kangle/nodewww/webftp/framework/api/notify.api.php)：
    `validate()` 原先只认 `{title}`/`{content}`，而 `buildWebhookBody()` 支持
    `{title_json}`/`{content_json}`，导致只使用 `_json` 占位符的合法 JSON 模板被拒绝
    保存；现四种占位符均被认可。
  - JSON 模板改用 `strtr` 一次扫描替换，裸 `{title}`/`{content}` 与 `_json` 变体统一
    走 `jsonString()` 转义：正文含引号时不再拼出非法 JSON 回退默认，不能通过构造引号
    注入额外 JSON 字段，标题含 `{content}` 字样也不会被二次展开；form/text 模板同样
    改为 `strtr`。
  - `parseHeaders()` 清理除 TAB 外的全部控制字符（含 NUL/CR/LF）；数组路径（已存库
    headers）先抹掉键/值控制字符再复用白名单/保留头过滤，数组值含换行不再拆出额外
    请求头。
  - SMTP 连接地址抽出 `smtpRemote()`：validate 允许的 IPv6 字面量（`::1`）自动加
    方括号，修复拼成 `ssl://::1:465` 无法解析的问题。
  - `sendChannel()` 入口统一 `utf8Safe()` 清洗标题/正文/HTML：非法 UTF-8 字节不再让
    `json_encode` 返回 false（webhook 默认载荷变空）；GET Webhook 查询串插在
    `#fragment` 之前，避免参数落进 fragment 丢失。
  - [from.html](data/kangle/nodewww/webftp/admin/view/default/notify/from.html) 同步
    说明 JSON 模板自动转义与显式 `_json` 占位符。
  - 新增 [notify_template_guard_test.php](tests/php/notify_template_guard_test.php)
    （18 PASS）动态覆盖：`_json` 模板校验、裸占位符 JSON 转义与字段注入防护、
    二次展开防护、非法 JSON 回退、form/text 模板、请求头控制字符与数组拆行、
    SMTP IPv6 方括号、`utf8Safe` 清洗及静态接线。
  - 回归：`make php-test` 67 个单测文件全部通过（新增 18 PASS）、`kangle-test.sh`
    1493 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：健康探测执行边界与运行锁统一释放：
  - [healthprobe.api.php](data/kangle/nodewww/webftp/framework/api/healthprobe.api.php)：
    `probePing()` 原先允许 host 以 `-` 开头（正则含 `-` 且未查首字符），即使
    `escapeshellarg` 包成单参数，ping 的 getopt 仍会把它当选项解析（如 `-f`）；
    现 `normalize()`、`probePing()`、`probeTcp()`、`probeHttp()` 统一拒绝 `-` 开头与
    非法字符 host（同时移除宽泛的 `\x80-\xBF` 字符类），历史/直接改库数据在最终
    执行前同样被拦截。
  - `probeHttp()` 原先只检查 URL 长度：历史数据或直接改库中的换行/空白 URL、
    `file://`/`ftp://`/`php://` 等显式非 http(s) 协议、空主机 URL 会直接进入
    curl/fopen。现执行前拒绝控制字符/空白，显式 scheme 仅允许 http/https，且要求
    带主机；`normalize()` 入库边界共用同一口径（无 scheme 的主机路径形式仍兼容）。
  - `run()` 原在多个分支手动 `flock` 解锁，改为 `try/finally` 统一释放，提前返回、
    单目标探测/状态处理异常或后续新增分支都不会漏放运行锁。
  - 新增 [healthprobe_guard_test.php](tests/php/healthprobe_guard_test.php)（16 PASS）
    动态覆盖：disabled/no target/正常轮次/探测异常/applyResult 异常均释放锁并正确
    汇总，probeHttp 拒绝非法 URL 与 `-` 开头/含空白 host，probePing/probeTcp 拒绝
    选项注入 host，normalize 接受合法 https/无 scheme/IPv6 host 并拒绝危险输入。
  - 回归：`make php-test` 66 个单测文件全部通过（新增 16 PASS）、`kangle-test.sh`
    1487 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：系统计划任务并发发布锁与 URL 任务执行边界校验：
  - [admincron.api.php](data/kangle/nodewww/webftp/framework/api/admincron.api.php)：
    `sync()` 原先无并发锁，并发保存/停用/删除时后写者可能用较早 `getList` 快照
    覆盖较新的 `cron.d`（丢失刚添加的任务）或按旧快照删掉另一请求刚写好的文件。
    现将“读取启用任务列表 → 生成 → 写临时文件 → rename/删除”全程串行化到
    `admin_cron/sync.lock` 的 flock 排他锁（try/finally 释放；锁文件不放进
    `/etc/cron.d`）；cron 路径抽为可覆盖属性 `$cron_file`（生产仍为
    `/etc/cron.d/ep_admincron`，父目录取 dirname 不再硬编码）。
  - URL 任务执行边界：新增 `validTaskUrl()`（仅 http/https，拒绝控制字符/空白/
    无主机/超长），`normalize()` 入库校验与 `runUrl()` 执行前校验共用同一口径；
    历史数据或直接改库写入 `file://`/`php://`/`expect://` 等 wrapper 时，`runUrl()`
    在 fopen 前直接失败并写日志，不再以 root 读取本地资源或触发扩展命令。
  - 新增 [admincron_sync_guard_test.php](tests/php/admincron_sync_guard_test.php)
    （12 PASS）动态覆盖：启用/停用/非法 cron 渲染、无任务删文件、锁文件存在且释放、
    幂等无文件、目录不可建失败报错、合法/非法 URL（file/ftp/php/expect/js、控制
    字符、空主机、超长）、runUrl 拒绝分支不请求、normalize 同口径校验。
  - 回归：`make php-test` 65 个单测文件全部通过（新增 12 PASS）、`kangle-test.sh`
    1483 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：响应过滤关键词批量导入、链重建失败恢复与 DAO 事务：
  - [access.ctl.php](data/kangle/nodewww/webftp/admin/control/access.ctl.php)：
    `readFile()` 原逐行调用 `insertResponse()`，每行 1 次全表查询 + 2 次 WHM 调用，
    N 行即 N 次查询 + 2N 次 WHM 且链字符串总量 O(N²)，大文件导入会超时并长时间占住
    kangle 配置写入。现收集全部非空关键词后调用 `applyFilterChanges()`：去重/去空白
    后单次 `addMany` 写库，只执行一次 `mergeKeyword` + 一次 `delChain` + 一次
    `addChain` 重建过滤链；重复关键词幂等成功、零写库零 WHM 调用。
  - 新增 `writeFilterChain()` 统一链重建；重建失败时调用 `replaceAll($old_values)`
    恢复旧关键词表并用旧关键词恢复原链，避免“报失败但新关键词已入库、旧链被删空”；
    旧关键词为空时只删除链，不写入空 `content`（空分支会匹配全部响应）。
  - [filter.dao.php](data/kangle/nodewww/webftp/framework/dao/filter.dao.php) 新增
    `addMany()` / `replaceAll()`：单事务批量写入与整体替换，任一条失败/提交失败/事务
    无法开启时整体回滚并返回 false，避免逐条自动提交放大 SQLite 写锁与 WAL sync。
  - 新增 [filter_batch_chain_test.php](tests/php/filter_batch_chain_test.php)（20 PASS）
    动态覆盖去重批量导入、单次链重建、重复幂等、写库失败不触碰链、链失败恢复旧值与
    旧链、空旧值只删链、单条委托，以及 FilterDAO 事务成功/中途失败/提交失败/begin
    失败/非字符串回滚/替换与清空/清空失败回滚。
  - 回归：`make php-test` 64 个单测文件全部通过（新增 20 PASS）、`kangle-test.sh`
    1480 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：DNS 空域名发布、主从清空与并发发布锁/zone 清理：
  - [bind.api.php](data/kangle/nodewww/webftp/framework/api/bind.api.php)：
    `writeDomainConfig()` 原在域名列表为空时提前 `return true`，删除最后一个域名后
    `record.conf` 仍引用已删 zone，BIND reload/重启失败；现将空列表同样生成仅含
    key/view 的合法配置、经临时文件写入并语法校验后原子替换并 reload、同步从节点。
    `$domains == null` / `$master == null` 改为严格 `=== null` 并归一空 `$master`，
    显式空域名数组不再回读本地域名表。新增 `acquirePublishLock()` /
    `releasePublishLock()`（`domain_config_dir/.publish_locks` 下 md5 命名锁文件的
    flock 排他锁），`writeZoneFile()` 与 `writeDomainConfig()` 用 try/finally 把
    “读数据库快照→生成→rename”串行化，避免高并发用旧快照覆盖新配置；reload 移到
    锁外。`domainDel()` 由新增 `removeZoneDir()` 清理真实 zone 目录
    `zonedir/<hash>/<domain>/<view>`（原按 `domain_config_dir/<hash>/<domain>/<domain>`
    删除，路径与文件名均不存在，解析文件永久残留），不跟随软链、不递归异常子目录。
  - [dnssync.api.php](data/kangle/nodewww/webftp/framework/api/dnssync.api.php)：
    `syncNodeDns()` 原在 `domainList` 为空时直接跳过下发，从节点保留已删除域名继续
    解析；现查询失败才返回 false，空数组仍下发 `sync_record` 让从节点重写不含 zone
    的 named.conf 并 reload。
  - 新增 [dns_empty_publish_test.php](tests/php/dns_empty_publish_test.php)（19 PASS）
    动态覆盖空域名发布、显式空数组不回读、从节点 slave 空配置、查询失败保留旧配置、
    发布锁释放、zone 写入/非法域名、`domainDel` 真实目录清理/软链安全/异常子目录、
    从节点空列表下发与查询失败不误发。
  - 回归：`make php-test` 63 个单测文件全部通过（新增 19 PASS）、`kangle-test.sh`
    1476 PASS、`platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓深度审计：DNS 域名更新 zone 失败回滚与入口校验：
  - [domain.api.php](data/kangle/nodewww/webftp/framework/api/domain.api.php) 的
    `domainUpdate()`：原写库成功即返回 `writeZoneFile()` 结果，zone 重写失败时
    接口报失败但 status/max_record/passwd/server 已生效。现更新前取旧行快照，
    写库成功而 zone 失败时按旧行 `domainRestore()` 恢复（保留原 passwd 哈希与
    salt）并尽力重写 zone；同时剔除更新数组中的主键 `name`，防止改掉库中域名
    后仍按旧 name 写 zone 造成错位。
  - `changePasswd()` 补域名白名单与标量口令校验；非数组更新直接拒绝。
  - 新增 [domain_update_rollback_test.php](tests/php/domain_update_rollback_test.php)
    （13 PASS）动态覆盖成功/zone 失败恢复/写库失败、name 主键剔除、非法域名、
    数组口令等入口校验。
  - 回归：`make php-test` 1964 PASS、`kangle-test.sh` 1470 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：DNS 域名删除事务化回滚，并修正 named.conf 与 zone 删除顺序：
  - [bind.api.php](data/kangle/nodewww/webftp/framework/api/bind.api.php) 的
    `domainDel()` 原先先 `unlink` zone 文件再写 `named.conf`：配置写入失败时
    named.conf 仍引用刚被删掉的 zone，BIND reload 直接失败。现先重写配置，
    成功后再删 zone；配置失败时旧 zone 与旧配置仍完整可用。
  - [domain.api.php](data/kangle/nodewww/webftp/framework/api/domain.api.php)
    的 `domainDel()` 原先删域名行与全部解析记录后调用 bind，bind 失败返回
    false 但库中域名/记录已消失。现删除前快照域名行与记录，两步删库放同一
    事务并校验提交；bind 失败时在事务内恢复域名行与原 id 解析记录，再尽力重写
    named.conf。
  - [domains.dao.php](data/kangle/nodewww/webftp/framework/dao/domains.dao.php)
    新增 `domainRestore()`：固定字段白名单 `REPLACE INTO`，passwd 按库中 MD5
    哈希原样转义写回，避免经 `FIELD_TYPE_MD5` 二次哈希导致恢复后无法登录 DNS API。
  - 新增 [domain_delete_rollback_test.php](tests/php/domain_delete_rollback_test.php)
    （14 PASS）动态覆盖成功、bind 失败恢复、域名删库失败/记录删库失败回滚，并
    断言 bind 先写配置后删 zone 与 DAO 哈希原样恢复。
  - 回归：`make php-test` 1951 PASS、`kangle-test.sh` 1469 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：DNS 记录写库后 zone 发布失败回滚，避免库与 zone 不一致：
  - [record.api.php](data/kangle/nodewww/webftp/framework/api/record.api.php) 与
    [records.dao.php](data/kangle/nodewww/webftp/framework/dao/records.dao.php)：
    `recordAdd` / `recordDel` / `recordUpdate` 原流程先写 records 库再调用
    `writeZoneFile`，zone 写入失败时直接返回 false，但库已变更：新增报失败却
    留下记录（客户端重试重复写入并误占配额）、删除报失败却记录已消失、更新报
    失败却已是新值。现：
    - `recordAdd` 经新增 `recordAddGetId()` 取新行 id，zone 失败则按 id+domain
      删除本次新行；
    - `recordDel` 删除前先取快照（id 或 domain+name 匹配行），zone 失败则用
      `recordRestore()`（`REPLACE INTO` 保留原 id、固定字段白名单转义）恢复并
      尽力重写 zone；
    - `recordUpdate` 更新前取旧行，zone 失败则恢复旧值并尽力重写 zone。
  - 新增 [record_rollback_test.php](tests/php/record_rollback_test.php)（18 PASS）
    用假 DAO/API 动态覆盖新增/删除/更新成功与 zone 失败回滚、按 id 与
    domain+name 快照匹配、快照先于删除等路径。
  - 回归：`make php-test` 1937 PASS、`kangle-test.sh` 1467 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：DNS 记录/域名表补查询索引（低负载 / 高性能 / 高并发）：
  - [utils.api.php](data/kangle/nodewww/webftp/framework/api/utils.api.php) 的
    `createDnsDb()` 原来只建表不建索引：`records` 表仅有自增主键，而配额计数
    `recordGetCount`、按域名/线路查询 `recordListByDomain`、zone 生成均按
    `domain`（及 `view`）过滤，解析记录量增大后每次都是全表扫描。现以
    `CREATE INDEX IF NOT EXISTS` 幂等补齐 `idx_records_domain_view(domain, view)`
    与 `idx_domains_server(server)`，已有库在初始化/升级时自动获得索引且数据不受影响。
  - 新增 [dns_index_test.php](tests/php/dns_index_test.php)（8 PASS）：用带旧数据
    的无索引库动态验证升级后索引创建、旧数据保留、重复初始化幂等，并用
    `EXPLAIN QUERY PLAN` 确认按 `domain+view` 查询命中索引而非全表扫描。
  - 回归：`make php-test` 1919 PASS、`kangle-test.sh` 1465 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：站点删除事务化并收敛 phpini 清理路径穿越：
  - 站点删除一致性（[vhost.api.php](data/kangle/nodewww/webftp/framework/api/vhost.api.php)）：
    `del()` 原忽略 `delAllInfo` / `delVhost` 返回结果，数据库异常时仍继续销毁
    kangle 配置、phpini 并返回成功，留下「引擎已删、库仍在」的不一致站点。
    现两步删除放同一事务并校验提交结果，任一步失败回滚并中止，不触碰引擎侧。
  - phpini 清理路径白名单（[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)、
    [vhost.api.php](data/kangle/nodewww/webftp/framework/api/vhost.api.php)）：
    删除后 `unlink('/vhs/kangle/phpini/php-'.$name.'.ini')` 直接用 $name 拼路径；
    DA/API 直传含 `../` 的站点名可让 root 越界删除 .ini 文件。新增
    `ep_vhost_safe_name()`（字母数字开头、仅允许字母数字/._-、禁 `..`、≤64），
    校验通过后才拼接删除。
  - 新增 [vhost_delete_guard_test.php](tests/php/vhost_delete_guard_test.php)（8 PASS）
    动态覆盖站点名白名单边界，并静态断言事务/回滚/白名单接线。
  - 回归：`make php-test` 1911 PASS、`kangle-test.sh` 1464 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：模板缓存清理收敛 view_dir 路径穿越并拒绝跟随符号链接删除：
  - view_dir 路径穿越（[utils.api.php](data/kangle/nodewww/webftp/framework/api/utils.api.php)、
    [nodes.ctl.php](data/kangle/nodewww/webftp/admin/control/nodes.ctl.php)）：
    「清理模板缓存」按 `templates_c/<setting.view_dir>/` 递归删除，而 view_dir 由
    节点设置表单原样入库、旧实现未校验，`../../../../etc` 可让 root 清理任意目录。
    现与 [tpl.php](data/kangle/nodewww/webftp/framework/tpl.php) 同口径在保存入口与
    清理入口都收敛为单段 `^[A-Za-z0-9_-]+$`，非法回落 `default`。
  - 符号链接跟随删除（[utils.api.php](data/kangle/nodewww/webftp/framework/api/utils.api.php)）：
    `delTempleteFile()` 递归时原直接 `is_dir($path)` 会跟随指向外部目录的软链，
    root 递归清理可删穿系统；现先判 `is_link()` 只删除链接本身、绝不进入目标目录。
  - 新增 [template_cache_guard_test.php](tests/php/template_cache_guard_test.php)（8 PASS）
    动态验证含外部软链的缓存目录清理后外部文件完好，并静态断言 view_dir 白名单与
    软链判定顺序。
  - 回归：`make php-test` 1903 PASS、`kangle-test.sh` 1462 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：解压临时目录迁出站点可写目录防调包，分片上传清理按小时节流：
  - 解压临时目录隔离（[filemanager.api.php](data/kangle/nodewww/webftp/framework/api/filemanager.api.php)）：
    原临时目录建在 `$outDir/.ep_extract_<rand>`，而 `$outDir` 通常属于站点用户，
    站点用户可在 7z 解压后把目录改名并换成指向 `/etc` 等目录的符号链接，诱导
    root 列出并搬走系统文件。现优先建在站点根锚点 ROOT（`/home/ftp`，root 拥有
    且组/其他不可写）下，并对 ROOT 权限做 `(perms & 0022) === 0` 校验；权限异常
    或不可写时才回退目标目录，保持功能可用；随机名 mkdir 占位与解压后软链检查
    保持不变。
  - 分片上传残留清理节流（[filemanager.api.php](data/kangle/nodewww/webftp/framework/api/filemanager.api.php)）：
    `sweepChunkDirs()` 原在每次分片上传时 `glob` 整个分片根目录；大文件分片上传
    （可达数千片）会放大为数千次全量目录枚举。清理对象本就是 24 小时前残留目录，
    现用 `.last_sweep` 标记文件把扫描频率限制为最多每小时一次，标记不可写时
    回退每次扫描。
  - 扩展 [filemanager_owner_test.php](tests/php/filemanager_owner_test.php)（12→14 PASS）
    覆盖 ROOT 锚点权限校验接线与清理节流断言。
  - 回归：`make php-test` 1895 PASS、`kangle-test.sh` 1460 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：文件管理 root 产物继承站点属主，解压覆盖改可回滚事务式搬移：
  - 属主/权限继承（[filemanager.api.php](data/kangle/nodewww/webftp/framework/api/filemanager.api.php)）：
    面板文件管理以 root 运行，`move_uploaded_file`/`fopen`/`7z` 解压/`mkdir`/
    `copy` 产生的新文件默认属主 root（PHP 上传临时文件还常为 0600），站点
    PHP-FPM/FTP 以站点 uid 运行时读写失败；原实现只有 `writeFile` 覆盖已有文件
    时沿用旧属主，新建文件、上传、建目录、复制、打包、解压均未处理。新增
    `adoptMeta()` / `adoptTreeMeta()`：覆盖已有目标时沿用旧目标属主与权限，
    新建时继承父目录属主，目录树逐项继承且不跟随符号链接；接入 `writeFile`
    （含新建）、上传单分片与分片合并、`mkdir`、`copy`（文件/目录树）、
    `compress` 输出包、`extract` 解压产物。
  - 解压覆盖可回滚（[filemanager.api.php](data/kangle/nodewww/webftp/framework/api/filemanager.api.php)）：
    原先逐项 `rename` 覆盖目标，中途任一项失败只返回失败，已搬入的新项留在
    目标目录、被覆盖的旧文件不可恢复。现先把已有同名目标挪进临时随机备份目录
    再放入新产物；任一步失败按逆序删除已搬入新项并恢复旧目标，全部成功后随
    临时目录统一清理备份；失败回滚辅助 `removeEntry()` 不跟随符号链接。
  - 新增 [filemanager_owner_test.php](tests/php/filemanager_owner_test.php)（12 PASS）
    动态验证权限继承、符号链接拒绝、缺失目标安全跳过，并静态覆盖全部接线与
    解压回滚路径。
  - 回归：`make php-test` 1893 PASS、`kangle-test.sh` 1458 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：DNS 凭据默认值/主密钥并发事务化，修复删除默认凭据后自动签发失效：
  - DNS 凭据并发写入（[dnsapi.api.php](data/kangle/nodewww/webftp/framework/api/dnsapi.api.php)）：
    - 首个凭据「SELECT COUNT → INSERT」原先两条自动提交语句，并发首次保存都读到 0
      会写入多个 `is_default=1`；现放入 `BEGIN IMMEDIATE` 事务，任一步失败整体
      回滚；`json_encode` 凭据失败返回结构化错误而不是写入 `false`。
    - `setDefault()` 原先「全部清零 → 设置目标」两条自动提交，并发/失败可能留下
      多个默认或没有任何默认；现同一写事务内复核目标存在并切换，失败回滚保持
      原默认不变。
    - `deleteCredential()` 删除当前默认凭据后原先不补默认，`pickCredentialForDomain()`
      选不到凭据导致自动签发全部失败；现删除与默认回填同一事务，剩余凭据存在且
      无默认时自动提升最早一条为默认。
    - `credKey()` 首次并发生成主密钥时，抢锁失败方可能在创建方写满前读到空文件
      并误报「无法生成主密钥」；现创建方 `fflush` 后关闭，读取方最多重试约 200ms
      等待写满。
  - 新增 [dns_credential_tx_test.php](tests/php/dns_credential_tx_test.php)（16 PASS）
    在临时 SQLite 库动态覆盖首条默认、加密解密、留空沿用密文、非法 UTF-8 拒绝、
    默认切换、目标不存在保持原默认、删除默认自动回填及并发实现静态断言。
  - 回归：`make php-test` 1881 PASS、`kangle-test.sh` 1456 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：节点配置模板注入收敛、证书任务删除事务化与首页巡检缓存：
  - 节点配置模板注入（[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)、
    [nodes.ctl.php](data/kangle/nodewww/webftp/admin/control/nodes.ctl.php)、
    [nodes.api.php](data/kangle/nodewww/webftp/framework/api/nodes.api.php)、
    [db_config.conf](data/kangle/nodewww/webftp/admin/template_config/db_config.conf)）：
    `node_cfg.dev` 原先只判非空即进入 kangle XML 属性、`linxftp.conf` 与
    `db_config.php` 生成的 SQL，引号/换行/尖括号可破坏配置甚至注入额外配置或
    PHP 代码；`db_config.conf` 的 host/user/passwd/dbname/skey 也直接插值进 PHP
    单引号字面量（凭据含引号/反斜杠即损坏生成的 PHP）。新增
    `ep_node_dev_normalize()`（路径安全字符白名单 + 拒绝 `..`），保存入口与
    模板生成入口双重归一化；生成 PHP 字面量统一走 `$php_escape` 并改用
    `db_php`/`skey_php`/`dev_php` 预转义变量，`logs_day` 强制取整；`linxftp.conf`
    使用的 db 字段剔除换行/控制字符阻断配置行注入。
  - 证书分发任务删除（[certtask.dao.php](data/kangle/nodewww/webftp/framework/dao/certtask.dao.php)）：
    `delTask()` 原先先删任务再删日志、两步自动提交：日志删除失败时任务已消失
    但调用方收到 false（界面提示删除失败、重试报任务不存在，日志成孤儿）。现
    放入单事务，任一步失败整体回滚并返回 false；事务不可用时按两步真实结果返回。
  - 首页数据库巡检缓存（[index.ctl.php](data/kangle/nodewww/webftp/admin/control/index.ctl.php)）：
    原先每次打开/刷新管理首页都执行 `PRAGMA integrity_check(1)` 全量扫库；现把
    结果原子写入 `safe_dir/.ep-cache/db_integrity.cache` 并缓存 60 秒，缓存缺失/
    过期/为空时立即重新巡检，降低高频刷新与大库场景的 I/O 占用。
  - 新增 [node_config_guard_test.php](tests/php/node_config_guard_test.php)（14 PASS）
    与 [certtask_deltask_test.php](tests/php/certtask_deltask_test.php)（11 PASS）
    动态覆盖 dev 归一化边界/注入载荷、模板转义接线与 delTask 事务回滚路径。
  - 回归：`make php-test` 1865 PASS、`kangle-test.sh` 1454 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：备份分卷/FTP 端口设置注入收敛，修复站点端口绑定缺少返回值/非事务：
  - 备份分卷大小（[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)、
    [backup.ctl.php](data/kangle/nodewww/webftp/admin/control/backup.ctl.php)、
    [backup.api.php](data/kangle/nodewww/webftp/framework/api/backup.api.php)）：
    原 `volumn_size` 保存时原样入库，并在 `get7zcmd()` / `get7zChCmd()` /
    `get7zcmdArray()` 直接拼进 `-v<N>m` shell 命令，后台表单值含 `;`/`$()`/换行
    即可注入 root 执行的备份命令。新增 `ep_backup_volume_size()` 只放行
    1..102400 纯数字（非法回落 200），保存入口与三处 7z 命令统一归一化。
  - FTP 端口/被动范围（[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)、
    [nodes.ctl.php](data/kangle/nodewww/webftp/admin/control/nodes.ctl.php)、
    [nodes.api.php](data/kangle/nodewww/webftp/framework/api/nodes.api.php)）：
    `ftp_port` / `ftp_pasv_port` 原先原样拼接进 `/etc/init.d/pureftpd` 启动脚本
    （`--bind *,...` / `--passiveportrange ...`）与 Windows `linxftp.conf`，
    换行/分号/命令替换可注入 root 启动脚本。新增 `ep_ftp_normalize_pasv_range()`
    （仅允许 `min[:max]` 且两端 1..65535、min<=max），保存入口用
    `ep_ftp_normalize_port()` + 范围归一化，脚本生成前对历史脏数据再次归一化。
  - 站点端口绑定（[vhostinfo.dao.php](data/kangle/nodewww/webftp/framework/dao/vhostinfo.dao.php)）：
    `addBind()` 原先先删旧绑定再逐条 `addInfo()` 自动提交且**没有返回值**，
    中途失败留下缺失/半套端口绑定；`cdnSlave` 的
    `if (!daocall('vhostinfo','addBind',...))` 因恒收 null 恒判失败，同步完后
    又回滚删除整个站点信息。现删除+重建纳入单事务，任一步失败回滚并返回
    false；事务不可用时按真实写入结果返回 bool。
  - 新增 [backup_ftp_guard_test.php](tests/php/backup_ftp_guard_test.php)（25 PASS）
    与 [vhostinfo_addbind_test.php](tests/php/vhostinfo_addbind_test.php)（17 PASS）
    动态覆盖归一化边界/注入载荷、addBind 事务成功/失败/回滚/事务不可用回落与
    调用方接线。
  - 回归：`make php-test` 1840 PASS、`kangle-test.sh` 1451 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：DNS 批量线路改单事务入库，证书/私钥成对替换统一随机备份名与失败回滚：
  - DNS 批量线路原子写入（[views.dao.php](data/kangle/nodewww/webftp/framework/dao/views.dao.php)、
    [dns.ctl.php](data/kangle/nodewww/webftp/api/control/dns.ctl.php)）：
    `sync_init()` 原逐条 `viewsAdd()` 自动提交，中途写库失败会留下半套线路，
    `bindInit` 生成的 named.conf 与主节点不一致；且 `json_decode` 返回的线路元素是
    stdClass，新增校验用 `is_array()` 会把合法同步数据全部误判为非法。现统一将
    stdClass 转数组后先整体校验，再交给新增的 `ViewsDAO::viewsAddMany()` 单事务
    批量写入：任一条失败/异常/非数组元素立即回滚全部并返回 false，事务无法开启时
    拒绝执行。
  - 证书成对替换收敛（[certpair.php](data/kangle/nodewww/webftp/framework/lib/certpair.php)、
    [runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)）：
    新增零依赖 `ep_replace_cert_pair()` 统一 [acmessl.ctl.php](data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php)、
    [cert.ctl.php](data/kangle/nodewww/webftp/api/control/cert.ctl.php)、
    [ssl.ctl.php](data/kangle/nodewww/webftp/vhost/control/ssl.ctl.php) 与
    [apply_all_acme_certs.php](data/kangle/bin/apply_all_acme_certs.php) 的证书落盘：
    临时/备份文件名由 pid-only 改为 pid + 随机串（避免 FPM worker pid 复用或并发
    请求互相覆盖）；写满校验覆盖证书与私钥（修复续期脚本只判 false 漏掉短写）；
    区分「旧文件不存在」与「备份失败」，旧文件存在但备份失败立即中止且不触碰目标，
    切换任一步失败按备份逆序恢复旧证书对并清理临时文件；续期脚本通过回调保留
    chown/chgrp 给站点用户的语义。
  - 新增 [cert_pair_atomic_test.php](tests/php/cert_pair_atomic_test.php)（35 PASS）
    动态覆盖首次部署、覆盖替换、权限 0600/0644、回调时机、目录缺失/私钥写入失败
    清理与旧证书保留、无残留、四处接线与随机名/回滚静态断言；扩展
    [dns_views_atomic_test.php](tests/php/dns_views_atomic_test.php)（26→43 PASS）
    覆盖 viewsAddMany 成功/中途失败/提交失败/异常/事务不可用回滚。
  - 回归：`make php-test` 1798 PASS、`kangle-test.sh` 1448 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：DNS 线路同步改单事务原子替换，面板证书/私钥成对回滚：
  - DNS 线路原子替换（[views.dao.php](data/kangle/nodewww/webftp/framework/dao/views.dao.php)、
    [dnssync.api.php](data/kangle/nodewww/webftp/framework/api/dnssync.api.php)）：
    `DnsSyncAPI::syncViewAndIp()` 原在校验后先 `daocall('views','viewsDel')` 再逐条
    `viewsAdd()` 自动提交，中途写库失败会留下空表或半套线路，`bindInit` 随之生成残缺
    named.conf。新增 `ViewsDAO::viewsReplace()`：整个 delete + 逐条 insert + commit 放入
    单事务，任一步失败/异常立即回滚全部并返回 false；事务无法开启时拒绝执行（不退回无事务
    的删旧写新），调用方显式记录「数据库无法原子更新 view」并中止同步。
  - 面板证书成对切换（[security.ctl.php](data/kangle/nodewww/webftp/admin/control/security.ctl.php)）：
    `ssl()` 原先 rename 新证书再 rename 新私钥，后者失败时新证书配旧私钥导致面板 TLS
    握手失败且旧证书已被覆盖。现为旧证书/私钥创建 pid + `random_int` 随机备份名，先备份
    crt 再备份 key（key 备份失败立即恢复 crt）；成对替换任一 rename 失败按逆序恢复旧
    crt/key 并清理临时文件；成功后删除备份，失败提示明确已恢复原证书。
  - 新增 [dns_views_atomic_test.php](tests/php/dns_views_atomic_test.php)（26 PASS）覆盖
    非数组拒绝、成功事务顺序、中途写失败/删除失败/提交失败/异常/事务不可用回滚路径，
    以及 DnssyncAPI 接线与 security.ctl 成对回滚静态断言。
  - 回归：`make php-test` 1746 PASS、`kangle-test.sh` 1445 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：站点上传原子落盘防原文件截断，XML 解析统一禁外部实体/网络访问：
  - 站点上传落盘（[webftp.lib.php](data/kangle/nodewww/webftp/framework/lib/webftp.lib.php)）：
    `my_copy_upfile()` 原直接 `fopen($dest,'wb')` 先截断旧文件再拷贝，磁盘满/配额
    超限/进程中断会让旧文件只剩半截（虽已按字节判失败，但破坏已发生）。现改为
    同目录随机临时文件（`tempnam($dir, '.epup')`）逐块写满校验 + `fclose` 落盘结果
    判定，通过 `realpath(dirname)` 防止 `tempnam` 回退 `/tmp` 跨文件系统误写，
    成功保留原文件权限后原子 `rename`；任何失败仅删除临时文件，原目标保持完整。
  - XML 解析加固（[whmdom.lib.php](data/kangle/nodewww/webftp/framework/lib/whmdom.lib.php)、
    [webapp.api.php](data/kangle/nodewww/webftp/framework/api/webapp.api.php)、
    [remotestorage.api.php](data/kangle/nodewww/webftp/framework/api/remotestorage.api.php)）：
    节点 WHM/应用商店元数据 DOM 解析加 `LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING`，
    远程存储（WebDAV/S3 列表与 PROPFIND）4 处 SimpleXML 解析统一加 `LIBXML_NONET`，
    禁止外部 DTD/实体触发的网络请求（XXE/SSRF 纵深防御），并避免畸形 XML 警告污染输出。
  - 新增 [webftp_upload_atomic_test.php](tests/php/webftp_upload_atomic_test.php)（10 PASS）
    覆盖大文件完整拷贝、权限保留、无临时文件残留、rename 失败与目录缺失回退拒绝、空文件覆盖。
  - 回归：`make php-test` 1720 PASS、`kangle-test.sh` 1443 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：收敛 SMTP 应答读取边界，防止恶意/异常邮件服务器拖死通知 worker：
  - [notify.api.php](data/kangle/nodewww/webftp/framework/api/notify.api.php) 的
    `smtpReadLine()` 原 `while (!feof($fp))` 会把服务器返回的 `250-...` 续行无限
    拼接进 `$data`，单行无换行时也会持续读取 fgets 分块：被控/异常 SMTP 服务端可借
    持续续行或超长行打爆 FPM 内存、永久占住通知/计划任务 worker。现设置硬上限：
    累计 64KiB、最多 128 行，且 `fgets` 返回 2047 字节仍无换行按畸形应答直接拒绝
    （fail-closed 返回 false）；正常多行 EHLO/AUTH 能力应答保持完整解析。
  - [notify_protocol_test.php](tests/php/notify_protocol_test.php) 新增动态方法提取
    探针（10→15 PASS）：验证正常多行解析、超多行洪泛、无换行超长行与续行超上限均
    有界拒绝且不卡滞。
  - 回归：`make php-test` 1710 PASS、`kangle-test.sh` 1441 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：收敛迁移账号名与 PHP 模块路径参数白名单，阻断 root 侧 WHM 模板命令注入：
  - 迁移账号名（[migrate.ctl.php](data/kangle/nodewww/webftp/admin/control/migrate.ctl.php)、
    [migrate.api.php](data/kangle/nodewww/webftp/framework/api/migrate.api.php)）：
    原 `_safeMigrateName` 仅拒绝 `/`、`\`、NUL，仍放行单引号、空格、`$()`、分号、
    反引号等；而 `shell.whm` 的 `${url:...}` 是文本替换，`system_wget` /
    `backup_web_system` / `mysql_dumpout_sql_system` 以 `runas='system'`（root）
    执行，账号名含 `'` 即可逃逸单引号注入任意命令。现统一收敛为与
    `whm_safe_vhost_name` 同口径的白名单 `^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$` 且
    禁止 `..` / 非安全子路径；`MigrateAPI::safeVhostName` 同时覆盖
    `zipVhWeb`/`zipVhSql`/`migrateComplete` 三条入口（不再只靠
    `path_is_safe_subpath`）。
  - PHP 模块路径参数（[php.php](data/kangle/nodewww/webftp/modules/php/php.php)）：
    新增 `php_valid_version_name()`（`^[A-Za-z0-9_]{2,32}$`）与
    `php_valid_site_name()`（字母数字开头、仅允许字母数字/._-、禁止 `..`）。
    `php_get_handler_prefix()` 非法版本回退 `cmd:` 不再拼进 `ext/tpl_<version>/config.xml`；
    `php_get_version()` 扫描 ext 目录时跳过非法版本名（不进入模板选项）；
    `php_precreate()` 校验 `default_version` / `moduleversion` 并提供名白名单后才
    读写 `/vhs/kangle/phpini/php-<name>.ini`，`php_postcreate()` 同步复用站点名校验，
    防止历史脏数据或外部迁移值把路径/配置撑出预期目录。
  - 新增 [migrate_php_guard_test.php](tests/php/migrate_php_guard_test.php)（12 PASS）
    直接提取真实方法/函数验证恶意账号名与版本名被拒绝、正常名称放行。
  - 回归：`kangle-test.sh` 1441 PASS、`make php-test` 1705 PASS、`platform-test.sh`
    314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、`dns-test.sh` 92 PASS、
    `os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：隔离 DNS TSIG 临时私钥、探测缓存 single-flight、远程下载原子化与归档清单内存上限：
  - DNS 密钥生成（[bind.api.php](data/kangle/nodewww/webftp/framework/api/bind.api.php)）：
    `getDnsKey()` 不再把 `dnssec-keygen -K` 指向全局可写 `/tmp`，改为每次创建随机名
    `0700` 私有目录（`ep-dnskey-<random>`），命令参数经 `escapeshellarg`，输出密钥文件名
    以 `^K[A-Za-z0-9+._-]{1,120}$` 白名单校验后再读取，读完统一清理 `.key/.private`
    并删除目录；避免 TSIG 私钥材料暴露或同名文件/软链干扰。
  - 地区封禁探测缓存（[geo.api.php](data/kangle/nodewww/webftp/framework/api/geo.api.php)）：
    `checkSource()` 缓存过期时通过 `safe_dir/.ep-cache/geo_probe.lock` 非阻塞文件锁做
    single-flight，仅一个请求执行 46MB 内核 grep + WHM `list_chain` 探测；其余并发请求
    复用过期但格式有效的旧缓存（stale-while-revalidate，带 `stale` 标记），冷启动无旧
    缓存时立即返回 `hint=probe_busy` 不阻塞页面；`refresh=1` 仍强制重算并写回。
    新增 `tests/php/geo_cache_test.php`（9 PASS）锁竞争/旧缓存/刷新行为实测。
  - 远程备份存储下载（[remotestorage.api.php](data/kangle/nodewww/webftp/framework/api/remotestorage.api.php)）：
    FTP/SFTP/WebDAV/S3 的 `getFile()` 统一先下载到同目录随机临时文件（`downloadTempPath`），
    成功后 `commitDownload` 原子 rename，失败只删临时文件；不再把半截内容写到最终路径，
    也不会在下载失败时误删已存在的本地备份文件。
  - 归档清单内存边界：[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)
    `ep_archive_list_safe` 与 [filemanager.api.php](data/kangle/nodewww/webftp/framework/api/filemanager.api.php)
    `zipEntriesSafe` 的 `7z l -slt` 输出经 `head -c 8388609 | head -n 200001` 限 8MiB/
    20 万行，并用 `bash -o pipefail -c` 保留 7z/超时退出码；海量条目归档使上游收到
    SIGPIPE 时状态非零，按不安全 fail-closed 拒绝，避免 `exec()` 行数组把 PHP 内存撑爆。
  - API 与系统信息边界：[cert.ctl.php](data/kangle/nodewww/webftp/api/control/cert.ctl.php)
    JSON 正文兜底读取改为 `file_get_contents('php://input', false, null, 0, 2097153)` 后判
    超 2MiB（与 api/index.php 同口径，避免 chunked/缺 Content-Length 整包读内存）；
    [sysinfo.lib.php](data/kangle/nodewww/webftp/framework/lib/sysinfo.lib.php) 对
    `/proc/meminfo` 缺失字段逐项兜底为 0，并修正 `memCachedPercent` 在 `memTotal=0`
    时的除零（PHP 8 DivisionByZeroError 导致首页 500）。
  - 回归：`kangle-test.sh` 1438 PASS、`make php-test` 1693 PASS（含新增 geo_cache_test 9）、
    `platform-test.sh` 314 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：消除凭据 argv 泄露、PHP-FPM 加固 fail-open、进程管道死锁与无界输出内存风险：
  - 凭据注入（[entrypoint.sh](kangle/entrypoint.sh)）：`inject_secret_php` 移除误传入的
    `"$value"` 尾参（口令原先虽走 stdin 仍被重复放进 PHP argv，同容器进程可经
    `/proc/<pid>/cmdline` 读取）；与 [panel.sh](lib/panel.sh) 口径一致，口令只经 stdin
    进入 PHP。
  - PHP-FPM 加固生成器（[90-np-opt.sh](php-fpm/90-np-opt.sh)）：改为同目录临时文件
    完整写入后替换正式配置，任何写入/chmod/替换失败均返回非零（不再以 `true` 吞错），
    由 `set -e` 的 [np-entrypoint.sh](php-fpm/np-entrypoint.sh) 终止启动，避免只读挂载/
    磁盘满时容器在无 `open_basedir` 隔离与 `.user.ini` 禁令状态下对外服务。
  - 公网 HTTP 客户端（[httpclient.php](data/kangle/nodewww/webftp/framework/lib/httpclient.php)）：
    `ep_safe_http_request` 由「先读完 stdout 再读 stderr 且整包读入」改为
    `stream_select` 并发排空双管道，响应体上限 4MiB（超限立即终止并 fail-closed 返回失败）、
    stderr 仅保留末尾 64KiB、按 `--max-time` 追加 deadline 回收进程；避免恶意/异常源
    先写满 stderr 导致管道互相阻塞到 300s 或超大响应打爆 FPM 内存。
  - 应用商店安全下载（[safe_webapp.php](data/kangle/nodewww/webftp/framework/safe_webapp.php)）：
    `ep_webapp_exec` 同样改为有界并发排空 + deadline 超时（超时杀进程返回 124），
    `7z l -slt` 清单上限 8MiB 且超限 fail-closed（绝不截断清单放行恶意归档），
    curl/解压过程输出与 stderr 均限流保留，避免大归档或卡死子进程拖垮队列。
  - 计划任务（[admincron.api.php](data/kangle/nodewww/webftp/framework/api/admincron.api.php)）：
    `runShell` 不再用 `shell_exec` 无界读入全部输出，改为 `proc_open` 并发排空并维护
    末尾 128KiB 滚动窗口（退出码标记与最后 10000 字符日志完整保留），任务刷大量日志时
    内存恒定；`getLogFull` 读取加 1MiB 硬上限。
  - 后台调用配置（[process.api.php](data/kangle/nodewww/webftp/framework/api/process.api.php)）：
    `easypanel_shell.whm` 首次并发生成改用 `ep_write_file_atomic`（临时名 + 完整写入 +
    rename），避免多请求同时首次调用互相截断出半截 XML；无原子写 helper 时保留原清理回退。
  - 回归：`safe_cron_test` 26 PASS（+4）、`safe_webapp_test` 40 PASS（+12）、
    `kangle-test.sh` 1432 PASS、`platform-test.sh` 314 PASS（+1 fail-closed 实测）、
    `make php-test` 1684 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：DNS/BIND 配置原子写与并发隔离、节点同步事务校验、WHM/DNS API 响应上限与语言包缓存：
  - DNS/BIND 配置写入（[bind.api.php](data/kangle/nodewww/webftp/framework/api/bind.api.php)、
    [dns.ctl.php](data/kangle/nodewww/webftp/api/control/dns.ctl.php)）：zone 文件与
    `sync_init` 的 ip.conf 写入统一改用「唯一临时名（pid + 随机串）→ named-checkzone/
    checkConf 校验 → rename」原子替换（新建分支不再绕过 checkZone 直接落盘），并发保存/
    定时刷新不再共用固定 `.tmp` 互相覆盖；`generateRndcConf` 改为唯一临时文件 + chmod 0600 +
    rename，含 TSIG 密钥的 rndc.conf 不再直接截断写入。
  - CDN 辅节点同步（[cdnSlave.api.php](data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php)）：
    事务 `begin()` 纳入 try、`rollback()` 自身异常兜底、`commit()` 失败显式回滚报错；
    `insertVhost` 后回查站点确已落库，`addInfo`/`addBind` 失败清理本站点已写域名并返回错误，
    不再静默成功导致主节点误判同步完成。
  - 远程调用响应上限：WHM 客户端（[whm.lib.php](data/kangle/nodewww/webftp/framework/lib/whm.lib.php)、
    [whmdom.lib.php](data/kangle/nodewww/webftp/framework/lib/whmdom.lib.php)）限制最多 3 次跳转、
    显式校验证书并限读 32MiB；DNS API（[dnsapi.api.php](data/kangle/nodewww/webftp/framework/api/dnsapi.api.php)）
    HTTP 响应限 4MiB，华为 IAM 握手显式 `CURLOPT_SSL_VERIFYPEER/HOST` + HTTP(S) 协议限制 +
    512KiB 响应上限。
  - SQL 与低负载：`listVhostNotcdn`（[vhost.dao.php](data/kangle/nodewww/webftp/framework/dao/vhost.dao.php)）
    前缀拼接前统一 `daddslashes`；`get_lang()`（[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)）
    按 locale 进程内缓存英文基底与当前语言包的合并结果，避免 Control 构造/fetch/loadSetting/
    `ep_t()` 多次重复 `array_merge` 整份词条。
  - 回归：`kangle-test.sh` 1425 PASS、`make php-test` 1668 PASS、
    `platform-test.sh` 313 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓深度审计：收敛 HTTP 响应/重定向与外部命令边界，补齐节点同步校验并优化缓存并发：
  - 健康与探测：Geo 内核特征探测（[geo.api.php](data/kangle/nodewww/webftp/framework/api/geo.api.php)）
    与 http3/webwaf 同口径为 46MB ELF `grep` 加 15s `ep_cmd_timeout`
    （`EP_PROBE_BIN_TIMEOUT`），慢盘/卡死按「不支持」保守降级；取 MAC 的
    `ifconfig -a`/`ipconfig /all`（[utils.api.php](data/kangle/nodewww/webftp/framework/api/utils.api.php)）
    与 pureftpd 重启（[nodes.api.php](data/kangle/nodewww/webftp/framework/api/nodes.api.php)）
    补 OS 级超时，避免异常命令阻塞登录/保存请求。
  - HTTP 客户端响应与跳转收敛：通知客户端（[notify.api.php](data/kangle/nodewww/webftp/framework/api/notify.api.php)）
    curl 分支改 `CURLOPT_WRITEFUNCTION` 仅保留 1MiB 响应体、stream 回退同样限 1MiB 并
    限制 `max_redirects=3`；计划任务 URL 请求（[admincron.api.php](data/kangle/nodewww/webftp/framework/api/admincron.api.php)）
    限制 3 次跳转、显式校验证书并限读 1MiB；`Curl` 封装（[curl.lib.php](data/kangle/nodewww/webftp/framework/lib/curl.lib.php)）
    响应体截断 4MiB；WebDAV/S3 远程存储（[remotestorage.api.php](data/kangle/nodewww/webftp/framework/api/remotestorage.api.php)）
    响应体限 16MiB，S3 显式校验证书/主机名并限定 HTTP(S) 协议；CDN 主节点拉取
    `list_vh`（[cdn.api.php](data/kangle/nodewww/webftp/framework/api/cdn.api.php)）与辅节点流量
    同步（[shell.api.php](data/kangle/nodewww/webftp/framework/api/shell.api.php)）均限制 8MiB（超限拒绝）、
    3 次跳转并显式校验证书；流量同步另校验节点 host 字面量，节点 name/skey 缺键不再告警。
  - CDN 节点旧接口：`sync_vhost_cdn`（[cdn.ctl.php](data/kangle/nodewww/webftp/api/control/cdn.ctl.php)）
    对域名条目做数组/标量校验（缺字段、数组值回滚并返回 500），避免 `is_ipv4()`/`addInfo()`
    在 PHP 8 抛 TypeError。
  - 低负载与高并发：文件防重放清理（[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)）
    由 `time()%17===0` 整秒并发 `glob`/unlink 改为进程内 60s 节流 + 5% 概率错峰（与 DB 判重同口径）；
    PHP 版本缓存（[php.php](data/kangle/nodewww/webftp/modules/php/php.php)）与 FPM 扩展探测缓存
    （[phpset.ctl.php](data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php)）改为随机临时名写入 +
    rename 原子替换（0600），并发请求不再读到半截 JSON 触发重复探测/docker exec。
  - 回归：`kangle-test.sh` 1417 PASS、`make php-test` 1668 PASS、
    `platform-test.sh` 313 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓安全/可靠性/稳定性/可用性/流畅性与低负载高并发深度审计加固：
  - 健康探测（[healthprobe.api.php](data/kangle/nodewww/webftp/framework/api/healthprobe.api.php)）：
    HTTP 探测改为 `CURLOPT_WRITEFUNCTION` 仅保留前 1MiB 响应体并限制协议/重定向协议为
    HTTP/HTTPS、`CURLOPT_MAXREDIRS=3`，堵住被探测站重定向到 `file://` 等协议与超大响应
    打爆 FPM 内存；stream 兜底读取同限 1MiB；ICMP ping 封装 `ep_cmd_timeout`
    （`EP_PROBE_TIMEOUT`）防 DNS 卡顿拖住探测 cron。
  - 功能探测超时（[http3.api.php](data/kangle/nodewww/webftp/framework/api/http3.api.php)、
    [webwaf.api.php](data/kangle/nodewww/webftp/framework/api/webwaf.api.php)）：46MB 二进制
    特征 grep 加 15s OS 级超时、`ss` 探测 5s（`EP_PROBE_BIN_TIMEOUT`），慢盘时保守按
    「不支持」降级，不再拖死后台页面。
  - BIND 一键安装（[bind.ctl.php](data/kangle/nodewww/webftp/admin/control/bind.ctl.php)）：
    `bind_install.sh` 包 `ep_cmd_timeout`（`EP_BIND_INSTALL_TIMEOUT` 默认 1800s），退出码 124
    给出明确超时提示，软件源卡死不再永久占用 FPM worker 与安装入口。
  - 文件管理解压（[filemanager.api.php](data/kangle/nodewww/webftp/framework/api/filemanager.api.php)）：
    zip/7z 软链识别由「首字符 l/L」改为与 `ep_archive_list_safe` 同口径的独立权限 token
    正则 `[lL][rwxstST-]{9}`，堵住 `"A lrwxrwxrwx"` 等带 DOS 属性前缀的软链条目绕过。
  - DNS API（[dnsapi.api.php](data/kangle/nodewww/webftp/framework/api/dnsapi.api.php)）：
    `http()` 显式 `CURLOPT_SSL_VERIFYHOST=2`、`CURLOPT_MAXREDIRS=3` 且主协议与重定向协议
    限定 HTTP/HTTPS，防鉴权参数被重定向到非预期协议；`apilog()` 改为 `fopen('c+b')` +
    `flock(LOCK_EX)` 在同一把锁内完成轮转与追加、丢弃半个首行并 `fflush`，并发请求不再
    互相截断/撕裂审计日志。
  - CDN 同步与流量统计（[cdn.ctl.php](data/kangle/nodewww/webftp/api/control/cdn.ctl.php)、
    [cdn.api.php](data/kangle/nodewww/webftp/framework/api/cdn.api.php)、
    [shell.api.php](data/kangle/nodewww/webftp/framework/api/shell.api.php)）：新增
    `validNodeName()` 白名单（拒绝空/超 64/`..`/非法字符，兼容 IPv6）覆盖 `getflow`/
    `getflow2`/`sync_cdn_domain`/`sync_cdn`，阻断 `vh.d/<nodename>.xml` 路径穿越；同步字段
    补标量校验与 8MiB 消息上限；`vh.d` 落盘统一改 `ep_write_file_atomic`（唯一随机临时名 +
    rename，0644），并发同步同一节点不再共用固定 `.tmp` 写坏配置；CDN 与流量 cron 的批量
    `addFlow` 合并为单个 SQLite 事务并在失败时回滚，显著降低 WAL 提交次数与写锁争用。
  - 运行时基础设施（[runtime.php](data/kangle/nodewww/webftp/framework/runtime.php)）：
    `ep_write_file_atomic` 在 `fflush` 后存在 `fsync` 时刷盘再关闭，降低掉电产生 0 字节
    配置的风险；API nonce 判重表清理由 `time()%17===0` 整秒并发 DELETE 改为进程内
    `static` 60s 节流 + 5% 概率错峰触发，削平并发写锁尖峰。
  - 容器入口（[entrypoint.sh](kangle/entrypoint.sh)）：memcached 启动与重启统一
    `-l 127.0.0.1 -U 0`（仅回环监听并关 UDP，减少暴露与反射放大面）；主循环改为
    `sleep 10 &` + `wait` 并在 `stop_stack` 中终止 `SLEEP_PID`，TERM/INT 立即响应不再等满
    10s；Kangle 启动由固定 `sleep 2` 改为最多 10s `kangle_ready` 轮询，低配主机慢启动不再
    误判失败触发容器重启循环。
  - 回归：`kangle-test.sh` 1406 PASS、`make php-test` 1664 PASS、
    `platform-test.sh` 313 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、
    `dns-test.sh` 92 PASS、`os-detect-test.sh` 29 PASS、`smoke.sh --static` 35 PASS。
- 全仓稳定性/可用性与阻塞命令超时专项加固：
  - 恢复流程（[restore.api.php](data/kangle/nodewww/webftp/framework/api/restore.api.php)）：
    新增 `withTimeout()`（`EP_RESTORE_TIMEOUT`，默认 7200s），将 12 处裸
    `exec()`（7z 解包/列表、mysqlbinlog/mysql 回放、kangle 停止/启动、
    chmod/cacls 权限修复等）全部纳入 OS 级 `timeout`，异常挂起时不再永久
    占用恢复锁与 FPM worker。
  - BIND 管理（[bind.api.php](data/kangle/nodewww/webftp/framework/api/bind.api.php)）：
    新增 `withTimeout()`（`EP_BIND_TIMEOUT`，默认 30s），覆盖 dig / rndc status /
    named-checkconf / named-checkzone / rndc reload/reconfig / killall / named 启动
    共 11 处外部命令，避免 BIND 假死拖死 DNS 后台与 cron。
  - 管理员计划任务（[admincron.api.php](data/kangle/nodewww/webftp/framework/api/admincron.api.php)）：
    Shell 任务增加 `ep_cmd_timeout`（`EP_ADMINCRON_TIMEOUT`，默认 7200s）兜底，
    卡死任务不再长期持有 flock 导致后续计划任务全部跳过。
  - MySQL PDO 连接超时：备份/恢复/同步建站连接统一增加 `PDO::ATTR_TIMEOUT`
    （restore/backup/syncVhost 10s，备份页探测 5s），数据库假死时请求可快速失败。
  - 回归：`kangle-test.sh` 1393 PASS、`make php-test` 1662 PASS、
    `platform-test.sh` 313 PASS、`ui-test.sh` 507 PASS、`security-test.sh` 131 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓可靠性/可用性/流畅性与低负载高并发专项审计：
  - 流量库 `Flow`（[flow.lib.php](data/kangle/nodewww/webftp/framework/lib/flow.lib.php)）：
    SQLite 启用 `busy_timeout=5000`、`journal_mode=WAL`、`synchronous=NORMAL`，
    解决面板并发读与 CDN/流量 cron 高频写互相阻塞；`addFlow()` 由
    `UPDATE` 后 `INSERT` 改为 `INSERT OR IGNORE` + 原子累加，并发首次写入
    不再因主键冲突丢计数；`getListflow()` 表名白名单 + `t` 强制取整；
    `clean()` 改为显式事务，任一步失败回滚，避免残留未提交事务占写锁。
  - 其余 SQLite 直连补齐锁等待：文件权限库（`webftp.lib.php`）`busy_timeout=5000`；
    `utils.api.php::createDnsDb()` 与 `api/control/cdn.ctl.php::getDbLink()`
    增加 `PDO::ATTR_TIMEOUT => 5` / `busy_timeout` / WAL，避免并发初始化 DNS 库、
    CDN 同步写 `vhs.db` 时直接返回 `database is locked`。
  - WHM 远程调用默认超时（`whm.lib.php` / `whmdom.lib.php`）：未显式传 `$tmo`
    或传入非正数时默认 60 秒（`EP_WHM_DEFAULT_TIMEOUT`），节点失联或本地 Kangle
    卡死时不再永久阻塞 FPM worker；慢操作仍可显式传 120/300 覆盖。
  - 健康检查低负载：`kangle/healthcheck.sh` 将 simplexml 扩展探测与 config.xml
    良构校验合并为单个 PHP 进程（原每 20s 起两次 PHP），保留缺扩展跳过与 XML
    损坏告警语义，减少低配主机周期性 fork 开销。
  - 回归：`flow_schema_version_test.php` 21 PASS、`kangle-test.sh` 1389 PASS、
    `make php-test` 1662 PASS、`platform-test.sh` 313 PASS、`ui-test.sh` 507 PASS、
    `security-test.sh` 131 PASS、`smoke.sh --static` 35 PASS。
- PHP 官方 2026-12-17 安全基线审计与默认自动同步（15 个 CVE，含 5 critical）：
  - 新增 `tools/php-security-sync.sh`：内置官方最低修复基线
    `8.2.37 / 8.3.38 / 8.4.29 / 8.5.14 / 8.6.1`（同时覆盖 2026-11-19 的
    CVE-2026-129289 FPM 请求走私等与 2026-10-21 的 CVE-2026-109618/109619
    PHP2Shell）；`--check` 审计运行中的 `nextpanel` 与 `phpfpm-phpXX` 容器，
    `--apply` 对低于基线的受支持分支执行 `docker compose build --pull` +
    `up -d --no-deps` 自动重建；在线查询 php.net `releases/index.php?json&version=<branch>`
    跟随该分支最新官方版本（取「官方最新/安全基线」较高者），网络不可达或
    `NP_PHP_SECURITY_SYNC_OFFLINE=1` 时回落内置基线表；`--policy`/`--selftest`
    供策略展示与离线自检。
  - 默认全自动同步：`np-auto-update.sh` 每次运行（包括仓库代码已最新）默认调用
    `tools/php-security-sync.sh --apply`，`PHP_SECURITY_SYNC=1` 为默认值，
    `PHP_SECURITY_SYNC=0` 可关闭；重建失败只告警不阻断仓库更新，旧容器保持服务。
    主容器内置 PHP 7.4.33 已 EOL，无法获得官方修复，工具会持续标记 EOL 并提示
    迁移受支持 PHP 8.x。
  - `php-fpm/Dockerfile` 增加构建期 fail-closed 安全版本门禁：低于基线或 EOL 分支
    直接构建失败（仅离线兼容时显式 `--build-arg NP_ALLOW_EOL_PHP=1` 放行），
    避免 Docker 缓存旧基础镜像把高危 PHP 打进业务容器。
  - CVE-2026-128988（遗留多字节字符集 shell 转义绕过）：php-fpm/主容器 Dockerfile
    与两个入口脚本强制 `LANG=C LC_ALL=C`，站点 PHP 模板显式 `zend.multibyte = Off`，
    保证 PHP 与 `/bin/sh` 字节解释一致（内置 PHP 7.4 无官方补丁的缓解措施）。
  - CVE-2026-151070（mysqlnd gb18030 转义绕过 SQLi）：`utils.api.php` 的
    `syncVhost`/`fixPriv`、`mysqlDbProduct.lib.php`、`restore.api.php`、
    `backup.api.php`、`backup.ctl.php` 全部 PDO/mysqli 连接固定 `utf8mb4`，
    `fixPriv` 在转义前强制 `mysqli_set_charset('utf8mb4')` 且失败 fail-closed。
  - 会话/FPM 加固：主镜像 PHP 配置补 `session.upload_progress.enabled = Off`、
    `session.use_strict_mode = 1`、`zend.multibyte = Off`；确认 FPM 未启用
    `pm.status_path`（无 CVE-2026-129292 状态页 XSS 暴露面）。
  - 回归：`platform-test.sh` 313 PASS、`kangle-test.sh` 1381 PASS、
    `make php-test` 1653 PASS、`security-test.sh` 131 PASS、`ui-test.sh` 507 PASS、
    `smoke.sh --static` 35 PASS。
- 全仓审计与低负载/高并发优化：修复设置自增竞态、恢复并发锁与配置短写，调优运行时资源：
  - 可靠性/高并发：`SettingDAO::_setStackValue()` 由「SELECT 后再 INSERT/UPDATE」改为
    `INSERT OR IGNORE` + `UPDATE value=value+N`，消除并发首次自增时的唯一约束失败与丢更新。
  - 可靠性：`RestoreAPI` 接入与 `BackupAPI` 共用的 `ep_backup.lock` 非阻塞 `flock`（fail-closed），
    防止恢复与备份/另一路恢复并发写站点文件、解压 etc 或回放 binlog 造成数据损坏。
  - 可靠性：`lib/panel.sh` 凭据注入校验 `file_put_contents` 写入字节数，短写时清理临时文件并
    拒绝 rename，避免磁盘满时截断 `config.xml` / `node.cfg.php`；7z 归档清单读取加 300s
    OS 级超时（`EP_ARCHIVE_TIMEOUT`），异常归档不再永久占死 FPM worker。
  - 高并发：仪表盘 `index::getSysInfo` / `index::checkBind` 两个高频只读 AJAX 提前释放文件
    会话锁，避免阻塞同浏览器其它请求；`polling_session_lock_test` 覆盖到 434 项。
  - 低负载：`kangle/healthcheck.sh`、`kangle/entrypoint.sh`、`lib/panel.sh` 的 `/proc/*/comm`
    进程看护由逐 PID fork `cat` 改为 shell 内建 `read`，消除高频健康检查/看护的子进程开销。
  - PHP-FPM/运行时调优：`pm.max_children` 调至 8、`listen.backlog = 4096`、
    `request_terminate_timeout = 300s`；PHP-FPM、主镜像 PHP 与站点 PHP 模板新增
    `realpath_cache_size = 4096k` / `realpath_cache_ttl = 120`，主镜像补 `expose_php = Off`。
  - 容器资源与日志治理：`docker-compose.yml`/CDN 编排/`add_php.sh` 生成的 fpm 服务补充
    `memswap_limit`（禁用 swap 抖动）、MySQL 增加 `no-new-privileges` 与 `nofile 65535`、
    额外 PHP-FPM 容器补日志轮转/`ulimits`/`stop_grace_period`。
  - 流畅性：性能分析页 5s 轮询增加 `pollBusy` 防重入计数，慢响应不叠加并发 AJAX；
    失败回调通过 `.always()` 释放状态。
  - 回归：`make php-test` 1653 PASS（`setting_cache_test` 15、`polling_session_lock_test` 434）、
    `kangle-test.sh` 1376 PASS、`ui-test.sh` 507 PASS、`platform-test.sh` 302 PASS、
    `security-test.sh` 131 PASS。
- 安全保护：CDN 边缘新增 SQL 注入扫描，扩展注入/利用载荷、污染头与调试端点拦截：
  - CDN 边缘 `!sec_cdn_edge` 新增 7 条 SQL 注入扫描链（参数值/参数名/URL 路径/Cookie/
    Referer/User-Agent/X-Forwarded-For），均聚合到已有 `exploit` 特性，保持 16 项边缘
    特性计数不变。
  - Web/CDN `sqlPattern()` 新增 MySQL `floor(rand()`、`exp(~(`、`GTID_SUBSET(` 与
    PostgreSQL `pg_terminate_backend(` 注入识别。
  - Web/CDN `exploitPattern()` 新增 `file_put_contents/fwrite/fputs($_...)` 文件写入
    Webshell、`lua/luajit -e`、Thymeleaf `__${...}__`、`mb_ereg_replace /e`、shell 子串
    绕过 `${PATH:0:1}` 以及 `TypedValue`/`XThis` 反序列化 gadget。
  - Web/CDN 新增拒绝 `X-Forwarded-Context` 与 `X-Script-Name` 前缀覆盖污染头。
  - Web 暴露拦截与 CDN 边缘路径新增 Laravel `_ignition/execute-solution`、
    `_debugbar/(open|assets)` 与 `__clockwork` 调试端点拦截。
  - Web/CDN 扫描器 UA 列表扩展覆盖 `fscan`/`afrog`/`goby`/`yakit`/`vulmap`/`rustscan`。
  - 安全页文案同步更新；预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 286 PASS、`security_preset_ext_test` 197 PASS、
    `security-test.sh` 131 PASS。
- 安全保护：拦截 PURGE/BAN 与 X-Forwarded-Method，扩展备份归档/隐私策略/反序列化与 TTY 硬化：
  - Web/CDN 危险方法拦截新增 `PURGE`/`BAN`（缓存管理/清除方法），CDN 聚合到已有 `trace`
    特性，保持 16 项边缘特性计数不变；Web/CDN 新增拒绝 `X-Forwarded-Method` 方法覆盖污染头。
  - Web 备份链与 CDN 边缘路径扩展拦截 `.dump`/`.db`、压缩数据库导出（含
    `tar.gz`/`tar.bz2`/`tar.xz`/`bz2`/`xz`）及 `backup.zip`/`www.tar.gz` 等常见整站归档。
  - Web/CDN 响应链、防 CC 挑战页与面板基础响应头扩展 `Permissions-Policy`，新增禁用
    `interest-cohort`/`browsing-topics`/`attribution-reporting`/`join-ad-interest-group`/
    `run-ad-auction`/`private-state-token-issuance`/`private-state-token-redemption` 等隐私
    追踪与广告归因能力。
  - Web/CDN `exploitPattern()` 新增 `/etc/gshadow`、`/etc/passwd-`、Docker/containerd
    配置、`/etc/cron.*/`、Nginx/Apache 访问日志、`/proc/kallsyms|modules|keys|kcore` 与
    Windows drivers hosts 敏感路径；新增 `unserialize($_...)`、`eval/assert(base64_decode(...))`、
    FreeMarker `<#assign/include/...>` 与 JSP `<%` 指令注入，以及 `JtaTransactionManager`/
    `UnicastRemoteObject`/`PropertysetItem` 反序列化 gadget 识别。
  - 宿主严格基线新增 `dev.tty.ldisc_autoload = 0` 与 `dev.tty.legacy_tiocsti = 0`，降低
    TTY line discipline 自动加载与 TIOCSTI 终端会话劫持面；安全体检新增 SSH `MaxSessions`
    审计与 `ssh_max_sessions` JSON 字段。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 279 PASS、`security_preset_ext_test` 189 PASS、
    `security-test.sh` 131 PASS。
- 安全保护：扩展配置/容器敏感路径与动态 Webshell 拦截，加固 Host 语法/缓存拓扑头/CDN 漏洞扫描：
  - Web/CDN `exploitPattern()` 新增 `/etc/ssh/sshd_config`、`/etc/nginx/nginx.conf`、
    `/etc/apache2/apache2.conf`、`/etc/mysql/debian.cnf`、`/etc/redis/redis.conf`、
    PostgreSQL `pg_hba.conf`、`/proc/net/arp|route|tcp|udp` 与 Windows SAM 敏感路径拦截；
    新增 `tftp://`/`netdoc://`/`telnet://`/`jar:http(s)|file:` SSRF 协议，以及动态
    `include/require`、`call_user_func`、`base64_decode/gzinflate/gzuncompress/str_rot13`
    与 `BadAttributeValueExpException`/`SignedObject`/`ToStringBean`/`PoolBackedDataSource`
    等 webshell/反序列化载荷识别。
  - CDN 边缘漏洞利用扫描新增参数名 `acl_reg_param` 与 `X-Forwarded-For` 头扫描链，
    均聚合到已有 `exploit` 特性，保持 16 项边缘特性计数不变。
  - Web 暴露拦截与 CDN 边缘路径规则扩展 `my.cnf`/`redis.conf`/`sshd_config`/`apache2.conf`/
    `pg_hba.conf`、PHPUnit `eval-stdin.php`、Spring Actuator `gateway/refresh/restart/
    shutdown/logfile/metrics` 与 `nginx_status`/`fpm-status` 高危路径。
  - Web/CDN 拒绝 `X-Envoy-Original-Path` 与 `X-Original-Request-URI` 覆盖污染头；Web Host
    语法兜底收紧为逐标签校验，拒绝空标签、连字符边界与下划线畸形 Host。
  - Web/CDN 全局响应链新增剥离 `X-Cache-Status`/`X-Cache-Key`/`X-Cache-Hits`/`X-Upstream`/
    `X-Upstream-Addr`；挑战页补充 DNS 预取/源隔离/下载隔离与 CSP `object-src`/`frame-src`/
    `form-action` 限制；面板响应头补充 `Cross-Origin-Resource-Policy: same-origin`。
  - 宿主安全体检新增 `AllowAgentForwarding`/`HostbasedAuthentication`/`IgnoreRhosts` 审计与
    JSON 字段；严格基线新增 `shared_media=0`、`arp_accept=0` 与 IPv6 `log_martians=1`。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 268 PASS、`security_preset_ext_test` 181 PASS、
    `security-test.sh` 127 PASS。
- 安全保护：扩展私钥路径/Java 反序列化拦截，拒绝 X-Original-Domain 并剥离缓存拓扑头：
  - Web/CDN `exploitPattern()` 新增 `/etc/ssh/ssh_host_{rsa,ecdsa,ed25519}_key`、`/etc/ssl/private/`
    私钥与证书目录读取拦截，并补充 Java `ConvertedClosure`/`SerializableTypeWrapper`
    反序列化载荷识别。
  - Web 新增 `X-Original-Domain` 域名覆盖污染头拒绝链；CDN 边缘同步拒绝并聚合到已有
    `xorig` 特性，保持 16 项边缘特性计数不变。
  - Web/CDN 全局响应链新增剥离 `X-Cache`/`X-Cache-Lookup`/`X-Proxy-Cache`/`X-FastCGI-Cache`
    缓存拓扑头，避免缓存命中状态与后端拓扑泄露。
  - 宿主安全体检新增 `KbdInteractiveAuthentication` 审计与 `ssh_kbd_interactive` JSON 字段，
    键盘交互认证开启时告警并按风险返回非零。
  - 面板基础响应头补充 `X-DNS-Prefetch-Control: off`、`Origin-Agent-Cluster: ?1` 与
    `X-Download-Options: noopen`；安全页文案同步更新。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 257 PASS、`security_preset_ext_test` 173 PASS、
    `security-test.sh` 115 PASS。
- 安全保护：扩展系统变量/容器路径拦截、.gitconfig/known_hosts 暴露与 OAC 响应头：
  - Web `sqlPattern()` 新增 `@@sql_mode`/`@@version_compile_os`/`@@tmpdir`/`@@port`
    系统变量探测拦截。
  - Web/CDN `exploitPattern()` 新增 `/etc/resolv.conf`、`/etc/hostname`、`/proc/version`
    与 `/sys/fs/cgroup` 敏感文件/容器路径读取拦截。
  - Web/CDN 暴露与路径规则新增 `.gitconfig`、`known_hosts` 拦截。
  - Web/CDN 响应链补充 `Origin-Agent-Cluster: ?1` 与 `X-Download-Options: noopen`
    （`force=0`），增强源隔离与下载安全。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 252 PASS、`security_preset_ext_test` 169 PASS、`security-test.sh` 113 PASS。
- 安全保护：拒绝 X-Forwarded-Uri，拦截 Python/Node 命令执行与 Django 配置暴露：
  - Web 与 CDN 新增 `X-Forwarded-Uri` 路径覆盖污染头拒绝；CDN 聚合到已有 `xorig`
    特性，保持 16 项边缘特性计数不变。
  - Web/CDN `exploitPattern()` 新增 Python `os.system(`/`subprocess.Popen/call/run/check_output(`、
    Node `child_process.exec/execSync/spawn/fork` 与 `require(...child_process` 命令执行拦截。
  - Web/CDN 暴露与路径规则新增 Django `settings.py`/`local_settings.py` 配置泄露拦截。
  - 安全页文案同步说明 X-Forwarded-Uri 污染头拒绝。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 248 PASS、`security_preset_ext_test` 166 PASS、`security-test.sh` 113 PASS。
- 安全保护：均衡档上传拦截补齐高风险脚本后缀并扩展配置备份文件暴露防护：
  - Web 均衡预设上传列表新增 `cgi`/`sh`/`cfm`/`ashx`/`asmx`，与严格档保持一致的高危
    可执行脚本拦截面。
  - Web/CDN 暴露与路径规则扩展配置备份变体：`web.config(.bak/.old/...)`、
    `composer.json/.lock/.phar(.bak/...)`、`wp-config.php(.bak/...)`、
    `configuration.php(.bak/...)`，防止配置备份随静态下载泄露数据库凭据。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 245 PASS、`security_preset_ext_test` 163 PASS、`security-test.sh` 113 PASS。
- 安全保护：响应指纹剥离扩展后端主机/缓存/WordPress/Drupal 拓扑头：
  - Web 与 CDN 全局响应链新增移除 `X-Backend-Server`、`X-Served-By`、`X-Varnish`、
    `X-Drupal-Cache`、`X-Pingback`，减少后端主机名、缓存拓扑与 CMS 指纹泄露，
    降低定向扫描与按指纹封禁风险。
  - 安全页文案同步说明新增剥离响应头。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 243 PASS、`security_preset_ext_test` 162 PASS、`security-test.sh` 113 PASS。
- 安全保护：补充 WebDAV/DAV 方法 REPORT/SEARCH/ACL 拦截与宿主 core dump 禁用：
  - Web 与 CDN 危险方法拦截追加 `REPORT`/`SEARCH`/`ACL`，补齐 WebDAV/CalDAV 与
    ACL 方法面；CDN 聚合到已有 `trace` 特性，保持 16 项边缘特性计数不变。
  - 宿主严格基线新增 `kernel.core_pattern = /dev/null`，禁止进程崩溃时写 core dump，
    降低凭据/密钥随核心转储落盘泄露与磁盘耗尽风险。
  - 安全页文案同步说明 REPORT/SEARCH/ACL 方法拦截。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 242 PASS、`security_preset_ext_test` 161 PASS、`security-test.sh` 113 PASS。
- 安全保护：扩展 Unicode 斜杠/点路径变体、JRMP/ScriptEngineManager 与 /proc/self/cwd 拦截：
  - Web/CDN 路径污染规则新增 `%u2216`（setminus）、`%u29f8`/`%u29f9`（大斜杠）、
    `%e2%81%84`（分数字符）等 Unicode 分隔符变体拦截。
  - Web/CDN `exploitPattern()` 新增 Java `JRMPClient`/`JRMPListener`、`ScriptEngineManager`
    与 `/proc/self/cwd` 敏感路径拦截。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 240 PASS、`security_preset_ext_test` 160 PASS、`security-test.sh` 112 PASS。
- 安全保护：CSP 补 base-uri 防基址劫持、扩展认证日志/.ssh config 与部署凭据暴露拦截：
  - Web/CDN 响应 CSP 补充 `base-uri 'self'`，与 `frame-ancestors 'self'` 共同防 `<base>`
    基址劫持与点击劫持。
  - Web/CDN `exploitPattern()` 新增 `/var/log/auth.log`、`/var/log/secure`、`/var/log/syslog`
    与 `.ssh/config` 敏感文件读取拦截。
  - Web/CDN 暴露与路径规则新增 `.ftpconfig`、`sftp.json`、`remote-sync.json` 部署凭据拦截。
  - 安全页文案同步说明部署凭据文件。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 238 PASS、`security_preset_ext_test` 159 PASS、`security-test.sh` 112 PASS。
- 安全保护：扩展 .svc/.axd 上传与 PATH_INFO 绕过拦截、回环 SSRF 与 ld.so.preload/authorized_keys：
  - Web 严格上传列表、CDN 上传规则与 Web 防 CC PATH_INFO 补丁新增 WCF/ASP.NET
    `.svc`、`.axd` 动态脚本后缀拦截。
  - Web/CDN `exploitPattern()` 新增回环地址 SSRF（`http(s)/ftp://localhost`、
    `127.0.0.1`、`0.0.0.0`、`[::1]`）、`/etc/ld.so.preload` 与 `.ssh/authorized_keys`
    敏感文件读取拦截。
  - 安全页文案同步说明 `.svc/.axd` 后缀。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 236 PASS、`security_preset_ext_test` 158 PASS、`security-test.sh` 112 PASS。
- 安全保护：扩展 sudoers/crontab/Java 链类/LOLBins 拦截、DNS 预取关闭头与 SSH MaxAuthTries 审计：
  - Web/CDN `exploitPattern()` 敏感文件读取扩展 `/etc/sudoers`、`/etc/crontab`；新增
    Java 反序列化链类 `AnnotationInvocationHandler`/`TiedMapEntry`/`MethodClosure`
    与 Windows LOLBins `installutil`/`msiexec`/`forfiles`。
  - Web `sqlPattern()` 新增 MSSQL `sys.dm_*` 动态管理视图枚举拦截。
  - Web/CDN 响应链补充 `X-DNS-Prefetch-Control: off`（`force=0`），减少 DNS 预取隐私泄露。
  - 防 CC 挑战页补充 `X-Permitted-Cross-Domain-Policies: none`。
  - 宿主安全体检新增 SSH `MaxAuthTries` 审计（>6 告警）及 `ssh_max_auth_tries` JSON 字段。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 233 PASS、`security_preset_ext_test` 157 PASS、`security-test.sh` 112 PASS。
- 安全保护：扩展扫描器 UA、BCEL/PowerShell 隐藏窗口拦截、X-Original-Path 污染头与用户 dotfile 暴露拦截：
  - Web/CDN 扫描器 UA 规则新增 `dirb`/`fierce`/`sublist3r`/`dnsrecon`/`dnsenum`/`httprobe`/
    `hakrawler`/`gospider`/`kiterunner`/`commix`/`xsstrike`/`wafw00f`/`paramspider`。
  - Web `sqlPattern()` 新增引号字母恒真式（`1 or 'a'='a'`、`"abc"="abc"`）拦截。
  - Web/CDN `exploitPattern()` 新增 Java `$$BCEL$$` ClassLoader 与 PowerShell/Pwsh
    `-w hidden`/`-windowstyle hidden` 隐藏窗口参数拦截。
  - Web/CDN 新增 `X-Original-Path` 路径覆盖污染头拒绝；CDN 聚合到已有 `xorig` 特性，
    保持 16 项边缘特性计数不变。
  - Web/CDN 路径污染规则新增四字节 Overlong ASCII 点/斜杠 `%f0%80%80%2e`/`%f0%80%80%2f`。
  - Web/CDN 暴露与路径规则新增 `.bashrc`/`.zshrc`/`.profile`/`.vimrc` 用户配置暴露拦截。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 229 PASS、`security_preset_ext_test` 155 PASS、`security-test.sh` 110 PASS。
- 安全保护：新增 X-Client-IP/Client-IP 校验、Kubernetes 凭据/run/secrets/历史文件拦截与挑战页 noindex：
  - Web 与 CDN 新增 `X-Client-IP`、`Client-IP` 客户端地址头校验（允许合法 IPv4/IPv6、
    1-65535 端口、代理逗号列表与 `unknown`，缺头放行），防止伪造来源 IP 污染日志、
    IP 白名单与限速键；CDN 聚合到已有 `xorig` 特性，保持 16 项边缘特性计数不变。
  - Web/CDN `exploitPattern()` 新增 `/etc/kubernetes/(admin.conf|kubelet.conf|pki)`、
    `/run/secrets/` 与 `.bash/.zsh/.mysql/.psql/.python_history` 敏感文件读取拦截。
  - Web/CDN 暴露与路径规则新增 `.zsh_history`/`.python_history`/`.mysql_history`/
    `.psql_history` 拦截，补齐多类 shell 与数据库客户端历史记录泄露面。
  - 防 CC 挑战页新增 `X-Robots-Tag: noindex, nofollow`，避免验证页被搜索引擎收录。
  - 安全页文案同步说明 X-Client-IP/Client-IP 校验与历史文件拦截。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 223 PASS、`security_preset_ext_test` 151 PASS、`security-test.sh` 110 PASS。
- 安全保护：新增 Web Host 语法兜底校验、JSP EL/file 协议变体拦截与 mysql.user/pg_shadow/pg_authid 系统表拦截：
  - Web 预设在 `!sec_preset_deny` 新增 `secpreset_host_syntax_v1`：即使站点使用泛域名或
    未绑定域名而跳过 Host 白名单，仍校验 Host 语法（缺头放行），拒绝带路径、空白、
    分号、协议或越界端口的 Host，阻断缓存键与路由污染；随 `host_guard` 特性一并统计。
  - Web/CDN `exploitPattern()` 新增 JSP EL `${pageContext.`、`file://localhost/...`
    与双斜杠 `file://etc/...` 本地文件读取变体拦截。
  - Web `sqlPattern()` 新增 `mysql.user`/`pg_shadow`/`pg_authid` 系统权限表枚举拦截。
  - 安全页文案同步说明 Host 语法兜底与 CDN Host 主机语法校验。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 219 PASS、`security_preset_ext_test` 148 PASS、`security-test.sh` 110 PASS。
- 安全保护：扩展 WebDAV 危险方法拦截、CDN Host 语法校验、XStream/preg_replace /e 与 SSH X11 转发审计：
  - Web 与 CDN 危险方法拦截扩展 `COPY`/`MOVE`/`MKACTIVITY`/`CHECKOUT`/`MERGE`，
    CDN 边缘方法聚合到已有 `trace` 特性，保持 16 项边缘特性计数不变。
  - CDN 边缘新增 `Host` 主机语法校验链 `secpreset_cdn_poison_host_v1`：缺头放行，
    仅允许合法主机/IPv6 与端口，拒绝路径、空白、分号与协议拼接污染缓存键/路由；
    聚合到已有 `xorig` 特性。
  - Web/CDN `exploitPattern()` 新增 XStream 反序列化标签 `<dynamic-proxy>` 与
    `<java.util.PriorityQueue ...>`、PHP `preg_replace(.../e...)` 代码执行拦截
    （正则以 `\x3c`/`\x3e`/`\x2f` 表示保持 Access XML 安全）。
  - Web `sqlPattern()` 新增 `sysobjects`/`all_tables`/`dba_users` 数据字典枚举拦截。
  - 宿主安全体检新增 SSH `X11Forwarding` 风险审计及 `ssh_x11_forwarding` JSON 字段，
    开启时返回非零退出码；回归脚本的 JSON 解析校验改为先忽略风险退出码再校验内容，
    避免 CI 主机默认 X11 转发告警被误判为 JSON 非法。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 216 PASS、`security_preset_ext_test` 147 PASS、`security-test.sh` 110 PASS。
- 安全保护：扩展 Java/.NET 反序列化链与原型污染拦截、wp-config/日志目录暴露拦截、四字节 Overlong 路径与挑战页权限头：
  - Web/CDN `exploitPattern()` 新增 CommonsCollections 链类（`BeanComparator`/`LazyMap`/
    `ChainedTransformer`/`InvokerTransformer`）、.NET 反序列化链（`TypeConfuseDelegate`/
    `ObjectStateFormatter`/`TextFormattingRunProperties`）、原型污染 `__proto__`/
    `constructor.prototype`、`nis://` 与 `corbaname:` JNDI、`.kube/config` 与
    `.docker/config.json` 凭据路径及 Azure 元数据主机 `metadata.azure.internal` 拦截。
  - Web/CDN 路径污染规则新增四字节 Overlong 点号/斜杠 `%f0%80%80%ae`/`%f0%80%80%af`。
  - Web/CDN 暴露与路径规则新增 `wp-config.php`、`configuration.php` 及
    `storage/logs`/`runtime/log` 目录拦截，防止配置与框架日志泄露。
  - Web 防 CC 挑战页新增 `Permissions-Policy`（禁用定位/麦克风/摄像头）与
    `Cross-Origin-Opener-Policy: same-origin-allow-popups`。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 212 PASS、`security_preset_ext_test` 144 PASS、`security-test.sh` 108 PASS。
- 安全保护：BIND 限制 EDNS UDP 载荷、拦截 Fastjson @type 类前缀与 PowerShell -ec/shell -i、扩展 .config 凭据与 sp_executesql/OPENQUERY：
  - BIND 严格/均衡配置新增 `edns-udp-size 1232;`，与 `max-udp-size 1232;` 配合限制
    EDNS 响应载荷、降低 UDP 分片放大与缓存污染风险；off 档保持原样。
  - Web/CDN `exploitPattern()` 新增 Fastjson `@type` 指向 `java.`/`com.sun.`/`org.apache.`
    类的反序列化探测（不误伤普通 JSON-LD/业务 `@type`）、PowerShell `-ec` 编码命令与
    `/bin/bash -i` 交互式反弹连接拦截。
  - Web `sqlPattern()` 新增 MSSQL `sp_executesql` 与 `OPENQUERY(` 拦截。
  - Web/CDN 暴露与路径规则将 `.config/gcloud` 扩展为整个 `.config` 目录拦截，并补充
    `.config/gh`、`.config/rclone`、`.config/filezilla` 凭据路径识别。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 208 PASS、`security_preset_ext_test` 142 PASS、`security-test.sh` 108 PASS。
- 安全保护：新增 Forwarded 转发头校验、ERB/mkfifo/JNDI 直连与外部 DTD 拦截、Unicode NUL 路径与 COOP 响应头：
  - Web 与 CDN 新增 RFC 7239 `Forwarded` 转发头语法校验：缺头放行，仅允许标准
    主机/协议/IPv6/端口/引号包裹值与代理列表字符集，拒绝尖括号、斜杠、花括号、
    百分号编码等污染载荷；CDN 聚合到已有 `xorig` 特性，保持 16 项边缘特性计数不变。
  - Web/CDN `exploitPattern()` 新增无 `${}` 包裹的 `jndi:ldap/rmi/dns/iiop:` 直连、
    ERB 模板算术 `<%= 7*7 %>`（以 `\x3c` 表示避免 XML 危险字符）、`mkfifo` 命名管道
    反连、PHP `create_function(` 与 XML 外部 DTD `SYSTEM http(s)://` 拦截。
  - Web `sqlPattern()` 新增 PostgreSQL `dblink_*`、MSSQL `opendatasource` 与
    `WAITFOR TIME` 拦截。
  - Web/CDN 路径污染规则新增 Unicode NUL `%u0000` 编码拦截。
  - Web 与 CDN 响应链补充 `Cross-Origin-Opener-Policy: same-origin-allow-popups`
    （`force=0`），隔离跨源窗口引用降低窗口劫持风险。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 205 PASS、`security_preset_ext_test` 140 PASS、`security-test.sh` 108 PASS。
- 安全保护：新增 X-Forwarded-For 校验、容器运行时 socket 与数据库文件拦截、CSP frame-ancestors 与 SSH 隧道审计：
  - Web 与 CDN 新增 `X-Forwarded-For` 地址列表校验（允许合法 IPv4/IPv6、1-65535 端口、
    代理逗号列表与 `unknown`，拒绝任意字符串污染日志/ACL/限速键），缺头放行；CDN
    聚合到已有 `xorig` 特性，保持 16 项边缘特性计数不变。
  - Web/CDN `exploitPattern()` 新增 `containerd.sock`/`crio.sock`、多类 SSH 私钥
    （`id_dsa`/`id_ecdsa`/`id_ed25519`）、`.aws/config`、`kubernetes.default.svc`、
    gzip Base64 `H4sIA`、PHP 自定义序列化 `C:`、`iex/invoke-expression` 与 Log4j
    `java:`/`docker:`/`kubernetes:`/`spring:`/`log4j:` Lookup 拦截。
  - Web `sqlPattern()` 新增引号包裹恒真式 `' or '1'='1` 拦截。
  - Web/CDN 暴露与路径规则新增 `*.sqlite`/`*.sqlite3`/`*.db`/`*.sql` 下载拦截，
    防止整库/数据文件泄露。
  - Web 与 CDN 响应链补充 `Content-Security-Policy: frame-ancestors 'self'`（`force=0`），
    与 X-Frame-Options 双层防点击劫持/嵌套劫持。
  - 宿主安全体检新增 SSH `PermitTunnel` 与 `GatewayPorts` 审计及
    `ssh_permit_tunnel`/`ssh_gateway_ports` JSON 字段，风险时返回非零退出码。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 200 PASS、`security_preset_ext_test` 137 PASS、`security-test.sh` 108 PASS。
- 安全保护：新增路径/客户端/上游主机污染头校验、Java 序列化十六进制与模板算术拦截、控制字符路径与权限策略响应头：
  - Web 与 CDN 新增 `X-Forwarded-Path` 路径前缀校验（拒绝 `//host`、`../` 与编码穿越）、
    `X-Real-IP` 合法 IPv4/IPv6 列表校验、`X-Forwarded-Server` 主机/IP/端口语法校验，
    缺头放行；CDN 聚合到已有 `xorig` 特性，保持 16 项边缘特性计数不变。
  - Web 与 CDN `exploitPattern()` 新增 Java 十六进制序列化头 `aced0005`、模板算术
    `{{7*7}}`、Kubernetes `secrets/kubernetes.io/serviceaccount`、GCP/Azure 凭据路径、
    腾讯云元数据 `metadata.tencentyun.com`、`/proc/sysrq-trigger`、`cmd /k` 与
    `certutil -decode/-decodehex` 拦截。
  - Web `sqlPattern()` 新增 SQLite `load_extension(`、MSSQL `xp_regread/xp_regwrite`/
    `sp_addextendedproc`、Oracle `dbms_java`/`utl_smtp`、PostgreSQL `pg_execute_server_program`
    与注释分隔 `pg_sleep/**/(` 拦截。
  - Web/CDN 路径污染规则新增控制字符编码 `%09`/`%0b`/`%0c` 与 Overlong 点号
    `%c0%2e`/`%e0%80%2e`；上传规则补 `web.config` 尾点/空格/ADS 变体；暴露拦截扩展
    `.aws/config`、`.gnupg`/`.kube`/`.docker`/`.azure`/`.config/gcloud` 目录与
    `php_errors.log`/`laravel.log`/`application.log`。
  - Web 与 CDN 响应链新增 `Permissions-Policy`（`force=0` 不覆盖站点既有值）限制
    geolocation/microphone/camera/payment/usb 等敏感浏览器能力。
  - 宿主严格基线新增 `kernel.io_uring_disabled = 1` 收敛非特权 io_uring 攻击面；
    安全体检新增 `PermitUserEnvironment` 审计与 `ssh_user_env` JSON 字段。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 194 PASS、`security_preset_ext_test` 133 PASS、`security-test.sh` 104 PASS。
- 安全保护：ASP.NET/JSP 上传与 CC 后缀扩展、SpEL 算术表达式、PostgreSQL 文件函数与宿主禁用 kexec：
  - Web 严格上传列表与 CDN 上传规则新增 `ashx`/`asmx`/`jspa`/`jsw`/`jsv` 脚本后缀拦截，
    补齐 ASP.NET Handler 与 JSP 源/视图后缀的上传面；Web 防 CC `secpreset_cc_pathinfo_v1`
    补丁同步追加 `cfm`/`cfc`/`ashx`/`asmx`/`jspa`/`jsw`/`jsv`，封堵后缀截断绕过静态白名单。
  - Web 与 CDN `exploitPattern()` 新增 SpEL/OGNL 算术表达式拦截：`#{7*7}`、`*{7+7}` 等
    无 `T(...)` 的表达式求值探测，并保持不误伤普通文本。
  - Web `sqlPattern()` 新增 PostgreSQL 文件/目录读取函数 `pg_read_binary_file(`、
    `pg_ls_dir(`、`pg_stat_file(` 拦截。
  - 宿主严格基线新增 `kernel.kexec_load_disabled = 1`，禁止运行时加载替换内核，
    降低内核级持久化与提权风险。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 182 PASS、`security_preset_ext_test` 125 PASS、`security-test.sh` 101 PASS。
- 安全保护：CDN X-Forwarded-Host 语法校验防投毒、脚本空字节截断与挑战页 CSP：
  - CDN 边缘新增 `X-Forwarded-Host` 主机列表语法校验链 `secpreset_cdn_poison_xhost_v1`：
    缺头放行，存在时仅允许合法主机/IPv6+端口及逗号列表，拒绝带路径、空白、分号、协议或编码值的
    缓存投毒载荷；聚合到已有 `xorig` 特性，保持 16 项边缘特性计数不变。
  - Web 与 CDN `exploitPattern()` 新增脚本后缀 NUL 截断拦截（`.php%00`、`.phtml%00` 等，
    兼容原始 `\x00` 与 `%00` 编码），且不误伤普通 `.php` 请求。
  - 防 CC 挑战页新增 `Content-Security-Policy: default-src 'none'; script-src 'unsafe-inline';
    frame-ancestors 'self'; base-uri 'none'`，限制外部资源加载与基址劫持。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 178 PASS、`security_preset_ext_test` 124 PASS。
- 安全保护：挑战页安全头、现代媒体静态白名单、Commons Text Lookup 与 ColdFusion 上传拦截：
  - Web 防 CC 挑战页响应补充 `X-Content-Type-Options: nosniff`、`X-Frame-Options: SAMEORIGIN`、
    `Referrer-Policy: no-referrer`，防止挑战页被 MIME 嗅探或点击劫持。
  - Web 静态资源白名单（防 CC/缓存绕过）与 CDN 动态缓存绕过白名单扩展 `avif`/`bmp`/`otf`/
    `webm`/`mp4`/`mp3`/`ogg`/`wav`，减少现代媒体资源被误拦。
  - Web 与 CDN `exploitPattern()` 新增 Apache Commons Text Lookup 拦截：
    `${script:...}`、`${url:...}`、`${dns:...}`、`${file:...}`。
  - Web 严格上传列表与 CDN 上传规则新增 ColdFusion `.cfm`/`.cfc` 脚本后缀拦截。
  - 预设版本号保持 V1 不变，规则变化由规则指纹自动刷新既有链。
  - 回归：`security_preset_test` 176 PASS、`security_preset_ext_test` 122 PASS。
- 安全保护：/etc/group 读取、Overlong 斜杠、访问日志暴露、X-Original-Query 与宿主 SysRq 禁用：
  - Web 与 CDN `exploitPattern()` 敏感文件读取补充 `/etc/group`。
  - Web/CDN 路径污染规则补充 Overlong 斜杠变体 `%c0%2f`/`%c1%1c`。
  - Web/CDN 暴露拦截补充 `access.log`/`error.log` 访问日志，避免请求记录与内部路径泄露。
  - Web 与 CDN 新增 `X-Original-Query` 查询串覆盖污染头拒绝；CDN 聚合到已有 `xorig` 特性，
    保持 16 项边缘特性计数不变。
  - 宿主严格基线新增 `kernel.sysrq = 0` 禁用 SysRq 调试/内存导出/强制重启组合键。
  - 预设版本号保持 V1 不变，规则变更由 `rulesFingerprint()` 自动识别并刷新既有链。
  - 回归：`security_preset_test` 172 PASS、`security_preset_ext_test` 120 PASS、`security-test.sh` 100 PASS。
- 安全保护：预设版本号固定为 V1（规则指纹自动刷新）、CC Unicode 点号绕过与 dns:// JNDI/SSRF：
  - Web/CDN 预设版本标记改为固定 `secpreset_version_v1` / `secpreset_cdn_version_v1`，后续不再递增版本号；
    新增 `rulesFingerprint()`/`rulesMetaName()` 以预设实现文件摘要生成规则指纹，旧站点在版本号保持 V1
    的情况下仍会因指纹缺失自动 `editChain` 刷新既有链并触发同步。
  - Web 防 CC `secpreset_cc_pathinfo_v1` 补丁扩展匹配 Unicode 点号编码 `%u002e`/`%uff0e`。
  - Web/CDN `exploitPattern()` 的 JNDI/SSRF 协议集合补充 `dns://`。
  - 回归：`security_preset_test` 169 PASS、`security_preset_ext_test` 116 PASS。
- 安全保护：MySQL 版本注释绕过、孤立 CR/LF 头注入、PowerShell -c、服务配置暴露与面板 COOP：
  - Web `sqlPattern()` 新增 MySQL 版本注释绕过规则（`/*!50000union*/`、`/*!50000or*/`、
    `/*!50000sleep*/` 等），可拦截利用可执行注释拆分关键字的注入载荷。
  - Web 与 CDN `exploitPattern()` 同步扩展：孤立 `%0a`/`%0d` 后接 `Set-Cookie`/`Location`/
    `Content-Type`/`Refresh` 的响应头注入，以及 `powershell`/`pwsh` 的 `-c`/`-command` 执行。
  - Web 防 CC `secpreset_cc_pathinfo_v1` 补丁增加编码点号 `%2e` 截断分隔符，封堵 `.php%2e.css` 等绕过。
  - Web/CDN 暴露拦截新增 `php.ini`/`nginx.conf`/`httpd.conf` 服务配置。
  - 面板新增 `Cross-Origin-Opener-Policy: same-origin-allow-popups`，隔离跨源窗口引用降低窗口劫持风险。
  - Web/CDN 预设版本标记升级为 v18，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 165 PASS、`security_preset_ext_test` 113 PASS。
- 安全保护：socat/解释器/LOLBins 载荷、CC 点号/空字节截断、日志暴露与 Front-End-Https 校验：
  - Web 与 CDN `exploitPattern()` 同步扩展：`socat ... exec:/system:/tcp:`、`php -r`/`python -c`/
    `perl -e`/`ruby -e`/`node -e` 解释器执行、`mshta`/`rundll32`/`regsvr32`/`wscript`/`cscript`
    与 `wmic process call create` Windows LOLBins。
  - Web 防 CC `secpreset_cc_pathinfo_v1` 补丁增加点号与 NUL 截断分隔符（`.php.css`、`.php%00.css`、
    `.phtml.bak` 等），防止借助点号/空字节截断绕过静态资源白名单。
  - Web/CDN 暴露拦截新增 `error_log`/`php_errorlog`/`debug.log` 日志文件，避免错误日志泄露路径与堆栈。
  - Web 与 CDN 新增 `Front-End-Https` 布尔值白名单校验（缺头放行，仅允许 on/off/true/false/1/0）；
    CDN 聚合到已有 `xorig` 特性，保持 16 项边缘特性计数不变。
  - Web/CDN 预设版本标记升级为 v17，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 160 PASS、`security_preset_ext_test` 110 PASS。
- 安全保护：扩展扫描器 UA、shell/nc/管道下载执行载荷、面板 Permissions-Policy 与 SSH 空密码体检：
  - Web 与 CDN 扫描器 UA 规则同步扩展 `katana`/`httpx`/`naabu`/`dnsx`/`gau`/`waybackurls`/
    `assetfinder`/`shuffledns`/`theharvester`/`metasploit`。
  - Web 与 CDN `exploitPattern()` 同步扩展：`/bin/sh -c`/`bash -c` 执行、`nc`/`netcat`/`ncat -e`
    反弹 shell、`curl`/`wget ... | sh|bash` 管道下载执行。
  - 面板 `Permissions-Policy` 扩展禁用 `payment`/`usb`/`magnetometer`/`gyroscope`/`accelerometer`。
  - 宿主安全体检新增 SSH `PermitEmptyPasswords yes` 风险告警，并输出 `ssh_empty_passwords` JSON 字段；
    存在空密码登录时 `--check`/`--check --json` 返回风险退出码 1。
  - Web/CDN 预设版本标记升级为 v16，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 155 PASS、`security_preset_ext_test` 106 PASS、`security-test.sh` 99 PASS。
- 安全保护：SQL 注释分隔子句、Terraform 状态暴露与 DNS rndc TSIG 算法升级：
  - Web `sqlPattern()` 注释混淆规则扩展覆盖 `into/**/outfile`、`into/**/dumpfile`、
    `load/**/data/**/local`、`group/**/by/**/N`、`waitfor/**/delay`、`extractvalue/**/(`、
    `updatexml/**/(` 等子句与报错函数，保持 XML 属性安全。
  - Web/CDN 暴露拦截新增 `terraform.tfstate`/`terraform.tfstate.backup` 与 `.terraform/` 目录，
    防止云资源状态中的密钥与拓扑泄露。
  - DNS 控制通道加固：新部署 `rndc.conf` 与 `named.conf` 的 `rndc-key` TSIG 默认由
    `hmac-md5` 升级为 `hmac-sha256`；已有 `rndc.conf` 时自动读取并沿用原算法，
    确保存量部署 `rndc reload` 控制通道不断联（区域同步 TSIG 保持原算法以兼容主从混合版本）。
  - Web/CDN 预设版本标记升级为 v15，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 151 PASS、`security_preset_ext_test` 103 PASS。
- 安全保护：PHP Webshell/Python pickle 载荷、三重编码路径、WEB-INF/META-INF 暴露、X-Original-Scheme 与面板 CSP frame-src：
  - Web 与 CDN `exploitPattern()` 同步扩展：PHP 一句话 Webshell（`eval`/`assert`/`system`/`passthru`/
    `shell_exec`/`popen`/`proc_open` 调用 `$_GET/$_POST/$_REQUEST/$_COOKIE/$_SERVER`）与 Python pickle
    原始字节 `%80%04%95`/`%80%05%95`。
  - Web/CDN 路径污染规则补充三重 URL 编码分隔符 `%2525(?:2e|2f|5c)`（`%25252e`/`%25252f`/`%25255c`）。
  - Web/CDN 暴露拦截补充 `WEB-INF/` 与 `META-INF/` 目录（web.xml、classes、context.xml 等）。
  - Web 与 CDN 新增 `X-Original-Scheme` 协议覆盖污染头拒绝；CDN 聚合到已有 `xorig` 特性，保持 16 项边缘特性计数不变。
  - 面板 CSP 追加 `frame-src 'none'`，禁止即便 HTML 被注入也加载外站 iframe。
  - Web/CDN 预设版本标记升级为 v14，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 149 PASS、`security_preset_ext_test` 100 PASS。
- 安全保护：.NET/Fastjson/容器逃逸载荷、Overlong NUL/分段双编码路径、.kube/.docker 凭据暴露与面板禁止收录：
  - Web 与 CDN `exploitPattern()` 同步扩展：.NET BinaryFormatter `AAEAAAD/////`、Fastjson/CommonsBeanutils
    `TemplatesImpl`/`JdbcRowSetImpl`、容器 `/proc/1/environ|cmdline` 与 `/proc/self/mountinfo|cgroup`、
    `docker.sock`、AWS IMDSv6 `fd00:ec2::254`、Windows `cmd /c` 执行特征。
  - Web/CDN 路径污染规则补充 Overlong NUL（`%c0%80`/`%e0%80%80`）与分段双重编码分隔符
    （`%25%32%65`/`%25%32%66`/`%25%35%63`）拦截。
  - Web/CDN 暴露拦截补充 `.kube/config` 与 `.docker/config.json` 凭据文件。
  - 面板 `runtime.php` 新增 `X-Robots-Tag: noindex, nofollow, noarchive`，降低管理面板被搜索引擎收录与暴露面。
  - Web/CDN 预设版本标记升级为 v13，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 145 PASS、`security_preset_ext_test` 95 PASS。
- 安全保护：SSTI/反序列化/Runtime 利用载荷、多点点斜杠路径、X-Forwarded-Protocol/X-Original-Method 与面板指纹/会话熵加固：
  - Web 与 CDN `exploitPattern()` 同步扩展：带参数 PowerShell 编码命令（`-nop -w hidden -enc` 等）、
    FreeMarker `freemarker.template.utility`/Velocity `$class.inspect(` SSTI、SnakeYAML `!!javax./!!java.`
    反序列化标签、Java `Runtime.getRuntime().exec` 与 `new java.lang.ProcessBuilder` 执行特征。
  - Web/CDN 路径污染规则补充多点点斜杠归一化绕过（`....//`、`.../`、`...\`）拦截。
  - Web 与 CDN 新增 `X-Forwarded-Protocol` 协议白名单校验与 `X-Original-Method` 方法覆盖污染头拒绝；
    CDN 均聚合到已有 `xorig` 特性，保持 16 项边缘特性计数不变。
  - 面板 `runtime.php` 增加 `header_remove('X-Powered-By')` 隐藏 PHP 版本指纹，并将会话 ID 强化为
    48 字符 × 6 bit/字符（288 bit）降低猜测与会话固定风险。
  - Web/CDN 预设版本标记升级为 v12，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 141 PASS、`security_preset_ext_test` 91 PASS。
- 安全保护：SQL 注释混淆绕过、LFI 封装器、防 CC 全动态后缀与 X-Forwarded-Prefix 前缀污染加固：
  - Web `sqlPattern()` 新增 `/**/` 注释替代空白的混淆绕过规则（`union/**/select`、
    `select/**/1/**/from/**/users`、`or/**/1=1`、`order/**/by/**/1`、`sleep/**/(5)`、
    `benchmark/**/(...)` 等），并保持 XML 属性安全。
  - Web 与 CDN `exploitPattern()` 同步新增 `glob://`/`compress.zlib://`/`zlib://`/`ogg://`/`rar://`
    本地文件封装器拦截。
  - Web 防 CC `secpreset_cc_pathinfo_v1` 的 `acl_reg_path` 扩展覆盖 `pht`/`phtm`/`phps`/`jspf`/
    `asa`/`cer`/`cdx`/`shtml`/`shtm`/`sh`/`bash`/`exe`/`bat`/`cmd`/`ps1`/`war` 动态脚本后缀，
    防止这些后缀配合 PATH_INFO 静态白名单绕过防 CC。
  - Web 与 CDN 新增 `X-Forwarded-Prefix` 路径前缀白名单校验（缺头放行；仅允许 `/` 开头、
    合法路径段、禁止 `//host`、`.`/`..` 穿越段、`%` 编码与查询串），CDN 聚合到已有 `xorig`
    特性保持 16 项边缘特性计数不变。
  - Web/CDN 预设版本标记升级为 v11，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 137 PASS、`security_preset_ext_test` 86 PASS。
- 安全保护：Log4j 混淆/LDAP-RMI SSRF/编码命令拦截、Unicode 点变体路径、协议头污染校验与面板响应头补齐：
  - Web 与 CDN `exploitPattern()` 同步扩展：Log4j 混淆 Lookup（`${lower:x}`/`${upper:x}`/`${::-j}`）、
    `ldap://`/`ldaps://`/`rmi://`/`iiop://` SSRF 协议、PowerShell `-enc/-encodedcommand` 编码命令与
    `certutil -urlcache`/`bitsadmin /transfer` 下载器特征。
  - Web/CDN 路径污染规则补充 Unicode 点变体（`%e3%80%82`/`%ef%bd%a1`/`%e2%80%a4`/`%ef%b9%92`）、
    全角反斜杠 `%ef%bc%bc` 与字面反斜杠 `\x5c` 拦截。
  - Web 与 CDN 新增 `X-Forwarded-Scheme` 协议白名单校验、`X-Forwarded-Ssl` 布尔值校验与
    `X-Original-Proto` 覆盖头拒绝；CDN 均聚合到已有 `xorig` 特性，保持 16 项边缘特性计数不变。
  - 面板 `runtime.php` 补充 `X-XSS-Protection: 0` 与 `X-Permitted-Cross-Domain-Policies: none`
    全局响应头，与站点预设安全头保持一致。
  - Web/CDN 预设版本标记升级为 v10，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 132 PASS、`security_preset_ext_test` 83 PASS。
- 安全保护：防 CC PATH_INFO 编码绕过、SpEL/SSRF 利用载荷、IIS Unicode 路径、X-Forwarded-Port 污染与宿主防误封加固：
  - Web 防 CC `secpreset_cc_pathinfo_v1` 的 `acl_reg_path` 扩展覆盖编码点（`%2e`/`%252e`）、
    编码分隔符（`%2f`/`%5c`/`%252f`/`%255c`/反斜杠）与分号/问号/井号截断（`;`/`%3b`/`%3f`/`%23`），
    封堵 `/index.php%2fstyle.css`、`/index%2ephp/app.css`、`/index.php;v=1.css` 等静态白名单绕过。
  - Web 与 CDN `exploitPattern()` 同步扩展：SpEL `#{T(...)}`/`*{T(...)}` 表达式、OGNL
    `@java.lang.Xxx@` 静态调用与 `gopher://`/`dict://` SSRF 协议；CDN 边缘保持 16 项特性聚合不变。
  - Web/CDN 路径污染规则补充 IIS Unicode 分隔符编码 `%u002f`/`%u005c`/`%u2215`/`%u2044`。
  - Web 与 CDN 新增 `X-Forwarded-Port` 白名单校验（缺头放行，存在时仅允许 1-65535 端口及逗号列表），
    CDN 聚合到已有 `xorig` 特性，防止端口伪造污染绝对 URL/跳转/缓存键。
  - 宿主严格基线补充 `net.ipv4.conf.default.accept_local = 0` 与 `default.log_martians = 1`；
    fail2ban jail 显式 `ignoreip = 127.0.0.1/8 ::1` 并 `usedns = no`，避免本机自封与反向 DNS 误封/绕过。
  - Web/CDN 预设版本标记升级为 v9，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 127 PASS、`security_preset_ext_test` 77 PASS、`security-test.sh` 97 PASS。
- 安全保护：WebDAV 方法拦截、CDN X-Forwarded-Proto 校验、全角路径编码与 CRLF/NoSQL 载荷加固：
  - Web 与 CDN 预设新增 WebDAV 方法 `PROPFIND`/`PROPPATCH`/`MKCOL`/`LOCK`/`UNLOCK` 拦截
    （Web 写入 `!sec_preset_deny`；CDN 边缘聚合到已有 `trace` 特性，保持 16 项边缘特性计数稳定）。
  - CDN 边缘新增 `X-Forwarded-Proto` 校验链（缺少该头时放行，存在时仅允许 http/https/ws/wss 及代理逗号列表），
    并聚合到已有 `xorig` 特性，防止边缘协议伪造污染绝对 URL/Secure Cookie/缓存键。
  - 路径污染补充 Unicode 全角点/斜杠（`%ef%bc%8e`、`%ef%bc%8f`）与除号 `%e2%88%95` 编码绕过。
  - Web/CDN 漏洞利用规则新增 CRLF 响应拆分 `%0d%0a`、NoSQL 注入 `$where:`/`$function:` 特征拦截。
  - Web/CDN 预设版本标记升级为 v8，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 122 PASS、`security_preset_ext_test` 74 PASS。
- 安全保护：命令/编码管道/SQL 数据库函数/凭据与 CI 暴露/协议头污染与 CDN HSTS/DNS server-id 加固：
  - Web 与 CDN `exploitPattern()` 同步扩展：直接命令分隔（`;id`/`;whoami` 等）、
    `/dev/tcp|udp` 反向连接、`base64 -d |` / `xxd -r |` 编码管道、ECS 元数据
    `169.254.170.2`、`boot.ini`，以及 `/proc/self/(maps|root|status)`；保持 XML 属性安全。
  - SQL 注入正则扩展 PostgreSQL `COPY ... FROM|TO PROGRAM`、`dblink()`、`xp_dirtree`、
    `sp_oacreate`、`utl_file`、`utl_inaddr`。
  - 上传拦截新增 `.env` / `.env.*`（Web 档位与 CDN 边缘同步），防止环境配置被上传覆盖或泄露。
  - 暴露拦截扩展 SSH 密钥 `id_dsa/id_ecdsa/id_ed25519`、凭据文件 `.git-credentials/.netrc/.pgpass/.my.cnf`、
    CI 配置 `Jenkinsfile/.gitlab-ci.yml/.travis.yml/azure-pipelines.yml/bitbucket-pipelines.yml`、
    `Dockerfile.*`、`docker-compose.override.yml`/`compose.yml` 与 `pnpm-lock.yaml`/`bun.lockb`；
    CDN 路径规则同步扩展，路径污染补充 UTF-8 Overlong 斜杠 `%c0%af`。
  - 污染头新增 `X-Forwarded-Proto` 协议校验链（缺头放行，仅允许 http/https/ws/wss 及代理逗号列表），
    防止伪造协议污染绝对 URL、Secure Cookie、HTTPS 跳转或缓存键。
  - CDN 全局响应链新增 HSTS `Strict-Transport-Security: max-age=31536000`，边缘层统一防明文降级劫持。
  - BIND 严格/均衡档新增 `server-id none;` 隐藏 hostname.bind/id.server 主机指纹；
    Web/CDN 预设版本标记升级为 v7，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 119 PASS、`security_preset_ext_test` 71 PASS。
- 安全保护：利用载荷/缓存键/备份路径/DNS 与宿主抗污染再加固：
  - Web 与 CDN `exploitPattern()` 同步扩展：XXE（`<!ENTITY ... SYSTEM file|expect|php://`、`SYSTEM` 外部实体）、
    Java 反序列化（`rO0AB`）、PHP 序列化对象（`O:8:"class":N:{...}`）、SSTI
    （`${7*7}`、`${T(...)}`、`{{...__class__}}`）、OGNL 调用、本地文件协议
    `file:///(etc|proc|var|home|root|www)`；保持 XML 属性安全（不含引号/尖括号/`&`/`]]>`）。
  - 缓存防污染升级：Web 预设新增 `Authorization` 请求头防缓存污染链（静态资源后缀除外），
    CDN 边缘新增 `req_auth_nocache` 规则并聚合到 `req_nocache` 特性，携带
    Cookie 或 Authorization 的动态请求均绕过共享缓存，防止个性化响应被共享缓存投毒。
  - 敏感路径与路径污染：VCS 拦截扩展 `.bzr`/`CVS`；备份拦截扩展 `.save`、`~`
    波浪号与 `.sql/.bak/.old/.save/.swp.gz|zip|tar|tgz|rar|7z` 压缩备份归档；
    路径污染补充 UTF-8 Overlong 反斜杠/斜杠（`%c1%9c`、`%e0%80%af`）。
  - BIND 严格/均衡档新增 `allow-new-zones no;` 禁止 rndc 动态新增区域，配合
    `allow-notify none`/`empty-zones-enable yes` 防非授权区域注入；宿主严格基线新增
    `net.core.bpf_jit_harden = 2` 与 `vm.unprivileged_userfaultfd = 0`。
  - Web/CDN 预设版本标记升级为 v6，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 114 PASS、`security_preset_ext_test` 67 PASS、
    `security-test.sh` 93 PASS。
- 安全保护：利用载荷/上传/暴露/污染头/响应头扩展与 DNS/宿主抗污染加固：
  - Web 与 CDN `exploitPattern()` 同步扩展：Spring4Shell（`class.module.classLoader`）、
    Struts2 OGNL（`%{#`、`#_memberAccess`）、Shellshock、云元数据 SSRF
    （169.254.169.254 / 100.100.100.200 / metadata.google.internal）、LFI 敏感文件
    （WEB-INF/web.xml、META-INF/context.xml、.ssh/id_rsa、.aws/credentials、
    .git/config、/proc/self/cmdline|fd）、Log4j `ctx:/main:/marker:` 查找与 `php://fd`。
  - SQL 注入正则扩展 `union distinct select`、`group_concat()`、`@@datadir/hostname/basedir`、
    `pg_catalog`/`sqlite_master`/`pragma table_info`、`pg_read_file()`/`lo_import()`/
    `dbms_lock`/`openrowset`、`if(N=N)`、`case when ... then` 与十六进制恒真比较。
  - 上传拦截扩展 `pht/phtm/phps/jspf/war/shtml/shtm/cer/asa/cdx/php2/php6` 后缀与
    `php.ini/.vimrc/.bashrc/.profile` 配置，Web 档位与 CDN 边缘规则同步。
  - 路径污染补充 `%0d/%0a` 编码 CRLF；暴露拦截补充 `.gitignore/.gitattributes`、
    `requirements.txt`、`go.mod/go.sum`、`Pipfile/Gemfile`、`phpunit.xml`、
    `.phpunit.result.cache`、`phpinfo.php`、`composer.phar` 与
    `.github/.gitlab/.circleci` 目录。
  - 污染头新增 `X-Original-URI`（Web 链 + CDN 边缘并聚合到原 xorig 特性）；
    扫描器 UA 扩展 xray/burp/zaproxy/netsparker/appscan/dirsearch/wfuzz/subfinder/
    amass/shodan/censys/zoomeye/httrack。
  - Web/CDN 响应链新增 `X-XSS-Protection: 0`、`X-Permitted-Cross-Domain-Policies: none`，
    并剥离 `X-Debug-Token`/`X-Debug-Token-Link` 调试令牌指纹。
  - BIND 严格/均衡档新增 `allow-notify { none; };` 与 `empty-zones-enable yes;`，
    拒绝未授权 NOTIFY 并显式启用空区拦截；宿主严格基线新增
    `kernel.unprivileged_bpf_disabled = 1` 与 `net.ipv4.tcp_challenge_ack_limit = 1000`。
  - Web/CDN 预设版本标记升级为 v5，旧版再应用自动 editChain 刷新既有链；安全页文案同步更新。
  - 回归：`security_preset_test` 109 PASS、`security_preset_ext_test` 64 PASS、
    `security-test.sh` 91 PASS、`tests/php/*` 1336 PASS、`kangle-test.sh` 1363 PASS。
- UI/渲染：用户侧 CC 验证挑战页统一响应式与深色主题：
  - `vhost/control/anticc.ctl.php` 中 5 种挑战页（延时跳转 / 点击验证 / 滑动验证 /
    算术验证 / 图形验证码）内联样式统一升级为系统字体 + 靛蓝品牌色卡片：
    `max-width:420px` / `456px` 居中响应式、按钮 44px 触控高度、`:focus-visible` 焦点环、
    输入框聚焦态、`prefers-color-scheme: dark` 深色适配与 `prefers-reduced-motion`
    动效降级；保留原有 `<html id='anticc_*'>` 模式标记与 `{{revert:...}}` 占位符契约。
  - 回归：`tests/ui-test.sh` 506 PASS、`tests/kangle-test.sh` 1363 PASS、
    `tests/php/*` 1321 PASS、`smoke.sh --static` 34 PASS。
- UI/渲染：离屏图表跳过重绘与提示框自动读屏语义：
  - `ep-chart.js` 接入 `IntersectionObserver`：图表滚出视口后 `addPoint()` / resize
    只记录 `_dirty` 脏标记不再重建 SVG；滚回视口时自动补绘，`destroy()` 一并断开观察器。
  - `public.js` 初始化时为未声明角色的 `.ep-alert-danger` 补 `role="alert"`、为
    `.ep-alert-success` 补 `role="status"`，错误/成功提示可被读屏器及时播报。
  - 回归：`tests/ui-test.sh` 505 PASS、`tests/php/*` 1321 PASS、`smoke.sh --static` 34 PASS。
- UI/渲染：应用安装/卸载进度轮询隐藏暂停：
  - `vhost/view/default/webapp/downinstall.html` 与 `uninstall.html` 的 2~3 秒轮询改为
    `scheduleAppPoll()` / `scheduleUninstall()` 统一调度；标签页隐藏时只保留标记不再
    请求接口与更新提示，恢复可见立即续查，覆盖下载、复制安装、卸载三个进度链路。
  - 回归：`tests/ui-test.sh` 503 PASS、`tests/php/*` 1321 PASS、`smoke.sh --static` 34 PASS。
- UI/渲染：宽表扫描降级收敛、数据迁移轮询省电与图表绘制隔离：
  - `public.js` 仅在浏览器不支持 `ResizeObserver` 时才挂 `window.resize` /
    `orientationchange` 宽表扫描，现代浏览器由观察器按容器尺寸变化触发，避免重复扫描与
    多读一次 `scrollWidth` 触发布局。
  - 数据迁移页 `migrate/addfrom.html` 轮询改为 `scheduleMigrateQuery()` 统一调度并在标签页
    隐藏时暂停、恢复可见续查；移除每次查询都覆盖的全局 `$.ajaxSetup` 错误钩子，改用
    `$.getJSON().fail()` 局部重试；迁移输出改用 `createTextNode` + `<br>` 安全渲染。
  - 图表舞台增加 `contain: layout paint` 限制重绘范围；`html` 增加 `scrollbar-width` /
    `scrollbar-color`，Firefox 滚动条也跟随主题变量。
  - 回归：`tests/ui-test.sh` 501 PASS、`tests/php/*` 1321 PASS、`smoke.sh --static` 34 PASS。
- UI/渲染：图标重复渲染去重、表格语义补齐与锚点/占位符渲染细节：
  - `lucide-subset.js` 的 `createIcons()` 跳过已是目标图标的 SVG（class 已含
    `lucide-<name>`），动态刷新（文件管理、通知测试、DNS 记录、视图等）不再整页重建
    SVG 节点；主题切换改名 `data-lucide` 时仍会正确替换图标。
  - `public.js` 宽表扫描自动为 `thead th` 补 `scope="col"`、`tbody th` 补 `scope="row"`，
    动态插入的表格同样生效，提升读屏器表头关联语义。
  - 主题补充 `scroll-padding-top` / `:target` 顶部预留（锚点与自动聚焦不被顶栏遮挡）、
    链接下划线偏移与粗细、输入占位符语义色，改善锚点跳转与表单可读性。
  - 回归：`tests/ui-test.sh` 497 PASS、`tests/php/*` 1321 PASS、`smoke.sh --static` 34 PASS。
- UI/渲染：弹层脚本延迟加载、验证码防布局抖动与后台分页组件统一：
  - `dialog.js` 与 `reauth.js` 改为 `defer`，不再阻塞首屏解析与渲染；`vhost/webftp/ls.html`
    的提示弹层改到 `DOMContentLoaded` 后触发，保证延迟脚本加载顺序安全。
  - 管理端/用户端登录与失败重答页由控制器按 `*_login_img_sum` 计算验证码固有宽高
    （`number*25 × 40`，1–20 字符夹取），模板输出 `width`/`height` 并加 `decoding="async"`，
    避免验证码图片到达时输入框横向跳动（CLS）。
  - 后台 9 个列表页（线路、解析记录、域名、通知、辅服务器、多节点、证书分发、辅助 DNS、
    计划任务）分页统一为 `<nav class="ep-pagination" aria-label="分页">`，不可用方向输出
    `<span>` 禁用态并标记 `aria-current="page"`；连同网站/产品列表共 11 页使用同一组件。
  - 回归：`tests/ui-test.sh` 493 PASS、`tests/php/*` 1321 PASS、`smoke.sh --static` 34 PASS。
- UI/渲染：二次确认弹层主题化、后台轮询省电与空态/分页语义收口：
  - `reauth.js` 不再逐次拼接大段 `style.cssText`，改用主题类 `.ep-reauth-overlay` /
    `.ep-reauth-card` / `.ep-reauth-title` / `.ep-reauth-body` / `.ep-reauth-error` /
    `.ep-reauth-footer`（按钮复用 `.btn` 体系），补齐窄屏、减少透明度、高对比度与打印
    隐藏；消除每次弹出时的内联样式解析与主题漂移。
  - 管理端/用户端头部主题切换同步更新 `meta[name="theme-color"]`，并监听系统明暗切换
    （`matchMedia('(prefers-color-scheme: dark)')`），浏览器地址栏/状态栏颜色不再与页面
    主题不一致；新增 `@media (prefers-reduced-data: reduce)` 关闭装饰背景与阴影。
  - `dialog.js` 跟随定位改为 `schedulePlace()` + `requestAnimationFrame` 合帧，滚动/尺寸
    监听改为被动事件，销毁时取消未执行帧，避免滚动时逐事件触发强制布局；`public.js`
    宽表滚动检测接入 `ResizeObserver`，容器尺寸变化也能刷新可滚动标记。
  - 性能分析页 5s 轮询在标签页隐藏时 `clearInterval` 停止、恢复可见立即采样并重启；
    `shell.html` 命令输出改用 `createTextNode` + `<br>` 安全渲染（去掉非法 `</br>` 与
    `&nbsp;` 拼接），并在隐藏标签页暂停递归查询、恢复可见续查。
  - 分页组件改用 `<nav class="ep-pagination" aria-label="分页">` 并标记
    `aria-current="page"`；容器/计划任务/HTTP 认证/域名绑定/IP 黑白名单/URL 黑白名单
    补齐统一 `.ep-empty` 空态，避免空列表出现空白表体。
  - 回归：`tests/ui-test.sh` 475 PASS、`tests/php/*` 1321 PASS、`smoke.sh --static` 34 PASS。
- UI/渲染：全站内联样式清零、首屏防闪烁与长页面返回顶部收口：
  - 231 处模板/页面脚本内联样式迁移为主题工具类（宽度、字号、颜色、间距、截断、弹层、
    日志面板、文件管理路径/按钮等），补齐 `.ep-w-32…420`、`.ep-max-w-*`、`.ep-text-xs`、
    `.ep-text-secondary`、`.ep-ellipsis`、`.ep-modal-lg`、`.ep-log-output`、`.ep-code-panel`、
    `.ep-file-link` 等工具类；模板内联样式仅保留 `display:none`、Smarty 动态显隐与进度条
    动态宽度等功能性用法，通知/ACME/配额/上传弹层等 JS 拼接的 HTML 也统一走主题类。
  - 管理端 / 用户端头部增加首屏内联背景（`html{background:…}` + 深色媒体查询），在外部
    主题 CSS 到达前即按明暗上底色，消除深色模式首屏白屏闪烁；全局 `font-synthesis: none`
    避免系统字体缺失字重时浏览器伪粗体渲染抖动。
  - 长页面新增返回顶部按钮：`public.js` 使用 `IntersectionObserver` 观察 `.ep-content`
    顶部哨兵控制显隐（无高频 scroll 监听），兼容旧浏览器回退被动滚动监听；点击平滑
    回到顶部并聚焦主内容区，支持 `prefers-reduced-motion` 与打印隐藏。
  - 回归：`tests/ui-test.sh` 457 PASS、`tests/php/*` 1321 PASS、`smoke.sh --static` 34 PASS。
- UI/渲染：全站界面与渲染链路深度优化：
  - 图标按模板实际引用裁剪为 `style/lucide-subset.js`（106 个图标，23.6KB，原全量包
    523KB 降低约 95%），保持 `createIcons`/`createElement` 接口与模板 `data-lucide`
    兼容；管理端/用户端头部改为加载子集，并补充内联 SVG favicon、主题样式
    `fetchpriority="high"`、`public.js defer` 与 resize rAF 合帧，降低首屏阻塞。
  - 新增主题第 30 节渲染性能层：离屏卡片 `content-visibility: auto` +
    `contain-intrinsic-size`；移动端/触控设备取消 `background-attachment: fixed` 与毛玻璃
    `backdrop-filter`；顶部导航进度条由逐帧改 `width` 改为合成层 `transform: scaleX()`；
    补充 `@media print` 打印样式、全局 `:focus-visible`、`accent-color`/`caret-color`、
    禁用态与文件选择按钮样式。
  - 补齐缺失组件样式：`.ep-loader` 加载指示（此前 JS 输出的加载点完全不可见）、
    `.ep-status.is-success/.is-error`、`.ep-lang-native/.ep-lang-short`、按钮次级层级
    （`.btn-edit`/`.act-log`/`.act-test`）、通知/DNS 分组、续签提示、帮助面板、文件管理
    路径栏与统一文本编辑弹层（复用 `.modal-overlay/.modal-content`，获得遮罩点击、Esc、
    焦点圈定与深色适配）。
  - `public.js` 弹层监听改为逐弹层观察属性，避免全局观察 body 属性被进度条等高频样式
    变化反复触发；`ep-chart.js` 增加 `ResizeObserver`、rAF 合帧悬停、主题色缓存与确定性
    渐变 ID，修复隐藏容器/窄屏 tooltip 溢出问题。
  - 登录页修复：错误页内联 SVG 图标（不再引用登录页未加载的 lucide）、错误提示补
    `role="alert"`、移除重复的强制 focus 脚本、验证码输入改为弹性布局并补充移动端
    `autocapitalize/spellcheck/enterkeyhint` 属性。
  - 用户首页 `kfinfo.html` 改用 `ep_json_for_script` + DOM API 构建配额进度条（移除
    `.html()` 拼接与内联 hover），补齐统一大标题与信息表样式；仪表盘进度条补
    `role="progressbar"`/`aria-valuenow`/`aria-live`；通知、ACME 续签、同步帮助、文件管理
    等页面内联样式收敛到主题类。
  - 回归：`tests/ui-test.sh` 450 PASS、`tests/php/*` 1321 PASS、`smoke.sh --static` 34 PASS。
- 安全：预设安全保护新增「防污染攻击」防护层：
  - **Host 头白名单**：`SecpresetAPI` 读取站点 vhostinfo 已绑定域名生成 `Host` 允许正则
    （支持 `*.domain` 与 `:port`，忽略 `server://` 非域名行；无域名/通配 `*` 时跳过或自动
    移除旧链），在 `!sec_preset_deny` 写入 `secpreset_host_guard_v1`（revers deny），阻止
    未绑定 Host 命中默认站点导致 Host 头缓存污染/域名投毒；域名绑定/解绑后由
    `domain.ctl` 调用新增 `secpreset::refreshHostGuard()` 原子 `editChain`/删除刷新并同步。
  - **污染型重写头拦截**：拒绝携带 `X-Original-URL`、`X-Rewrite-URL` 的请求（Web 预设
    与 CDN 边缘防护表同步覆盖），阻断借重写头污染路由/缓存的常见攻击。
  - **响应防缓存污染**：新增站点级 response 访问链 `secpreset_resp_nocache_v1`，
    对带 `Set-Cookie` 的响应打 `nocache,nodiskcache`，防止共享缓存保存个性化/会话
    响应（缓存投毒与用户数据泄露）。
  - 回归：`security_preset_test` 63 PASS、`security_preset_ext_test` 41 PASS。
- 安全 + 可靠性：预设安全保护支持档位切换并补强制裁绕过面：
  - 修复 balanced→strict / strict→balanced 切换不生效：旧实现预设链使用固定名称且
    `applyToVhost()` 只判断链是否存在，切换档位时已存在的防 CC 50/10、IP 频控
    1200/10、上传后缀与备份后缀链全部被跳过，界面显示严格但实际仍是均衡阈值。
    现新增独立 `!sec_preset_meta` 模式标记链（不挂 BEGIN），切换时通过
    `editChain` 原子更新 `!anticc` / 上传 / 频控链阈值与内容，并增删严格档独有的
    备份后缀链；全部成功后才切换标记，重复应用保持零写链/零同步；首次应用仍不
    覆盖站点既有自定义 `!anticc`。
  - 修复防 CC 静态白名单 PATH_INFO 绕过：`/index.php/foo.css` 命中 `acl_file_ext`
    会跳过主防 CC 链；在 `!anticc` 新增 `secpreset_cc_pathinfo_v1`，仅匹配
    「静态后缀 + 路径含动态脚本扩展名」并施加同等 `mark_anti_cc` 挑战。
  - VCS 敏感路径正则改为匹配任意层级 `(^|/)\.git` / `.svn` / `.hg`，不再只挡
    根目录；DNS 严格预设额外启用 `minimal-any yes;` 与 `max-udp-size 1232;`
    压缩 ANY 响应与 UDP 报文，进一步降低 DNS 放大风险。
  - 回归：`security_preset_test` 55 PASS、`security_preset_ext_test` 39 PASS。
- 低负载：产品删除引用检查改用新增 `VhostDAO::countVhostByProduct()` 单条
  `SELECT COUNT(*)`，替换 `getAllVhostByProduct_id()` 取回该产品下全部站点完整行
  再 `count()`；查询失败仍返回 `false` 由控制器中止删除（保持 fail-closed，不能
  当成 0 引用误删仍被站点使用的产品）。`vhostproduct_ref_test` 旧实现 RED
  `PASS=1 FAIL=3` → `PASS=10 FAIL=0`。
- 高并发 + 可用性：站点 HTTP 认证 `httpauth::add` / `del` / `changePassword` /
  `sync` 写 `.htpasswd` 前释放文件会话锁；四个动作原先完全忽略 `HttpauthAPI`
  返回值，校验失败、数据库异常或 `.htpasswd` 临时文件短写/rename 失败时仍刷新
  列表，用户误以为已添加/删除/改密/重建，实际认证文件未更新。现失败时把 API
  `last_error`（或兜底说明）写入 `msg` 在 [httpauth/index.html](file:///workspace/NextPanel/data/kangle/nodewww/webftp/vhost/view/default/httpauth/index.html) 显示，列表对 DAO false 兜底为空数组。
  `httpauth_feedback_test` 旧实现 RED `PASS=8 FAIL=15` → `PASS=23 FAIL=0`；
  `polling_session_lock_test` 扩至 `PASS=424 FAIL=0`（新增用例旧实现 RED
  `PASS=416 FAIL=8`）。
- 安全：通知发送 `NotifyApi::httpRequest()` 与远程备份 WebDAV `request()` 启用
  `CURLOPT_FOLLOWLOCATION` 跟随最多 3 次跳转但未限制协议，被控远端返回 30x 到
  `gopher://`/`dict://` 等时可能触发非预期协议请求；现与 `curl.lib.php` 同口径
  显式设置 `CURLOPT_PROTOCOLS` / `CURLOPT_REDIR_PROTOCOLS` 为 HTTP|HTTPS。
  `notify_protocol_test` 旧实现 RED `PASS=3 FAIL=3` → `PASS=6 FAIL=0`。
- 可靠性：新增 `ep_write_file_atomic()`（同目录随机临时文件 + 完整写入 + 权限
  设置 + rename 原子替换，失败只清理临时文件并保留旧目标）并接入 5 个文件 7 处
  关键写入——首次登录生成 `config.php`（并发首次登录/短写不再留下半截配置或
  删掉其它请求写好的有效文件）、`all_in_one.xml`、证书分发 cron runner（0700）
  与 `/etc/cron.d/ep_certtask`（0644）、ACME DNS bridge 插件脚本（0755）、
  ACME 长效续签 token（0600）、`install.lock` 版本号。短写/崩溃不再留下残片
  且不破坏旧配置。`atomic_write_test` 提取 runtime 真实函数验证新建/覆盖保权/
  显式权限/非法路径/替换失败清理与 5 个调用点接线（旧实现 RED
  `PASS=0 FAIL=10`，修复后 `PASS=27 FAIL=0`）。
- 高并发：会话锁释放再覆盖 86 个慢动作，统一在 `require_post()` 与鉴权之后、
  调用 WHM/远端/批量更新前释放文件会话锁，等待期间不再阻塞同一浏览器其它
  标签页与 AJAX：
  - 管理端 25 个：`func::changeLoghandle` / `changeFtp` / `changeFtpConnect` /
    `changeFtpusl` / `changeFtpdsl` / `changeHtaccess` / `resetCrontab` /
    `delSmartyCache`，`product::sell` / `syncCdn` / `test`，
    `manynode::del` / `syncDelNodeCdn`，`slave::slaveUpdate`，
    `vhost::del` / `setStatus`，`nodes::edit`，`access::emptyFilter` /
    `startFilter` / `addip` / `delip`，`hostcdn::addHostcdn` / `delHostcdn`，
    `response::addGzip` / `delGzip`。
  - 站点端 61 个：`anticc` 3、`antisql` 3、`antiupload` 3、`banip` 9、`cache` 3、
    `cdn` 3、`geoip` 5、`indexfile` 2、`info` 2、`mime` 3、`phpset::change`、
    `protection` 4、`realip::save`、`response` 2、`rewrite` 3、`speed` 3、
    `ssi` 2、`whitelist` 9；这些动作的访问链/配置写入均经 WHM HTTP 下发并触发
    `updateVhostSyncseq` → `process::daemon`。
  `polling_session_lock_test` 扩至 `PASS=416 FAIL=0`（两批新增用例旧实现 RED
  分别为 `PASS=244 FAIL=34` 与 `PASS=278 FAIL=138`）。
- 可靠性 + 高并发：新增 `SettingDAO::addMany()` 单事务批量写入并接入 5 个多设置
  保存入口——`backup::add`（17 项）与 `resetTime`（2 项）、`backupremote::save`
  （22 项凭据/类型）、`security::add`（6 项登录白名单/验证码）、
  `health::saveSettings`（2 项探测选项）、`nodes::edit`（16 项节点设置）。
  任一项写库或提交失败整批回滚，避免界面提示保存失败但前几项已生效的半套
  配置；成功时只提交一次 SQLite 事务（原每项一次自动提交）。数据库不支持
  事务时自动退回逐项写入。`setting_add_many_test` 验证事务顺序/回滚/降级与
  5 个控制器接线（旧实现 RED `PASS=0 FAIL=11`，修复后 `PASS=26 FAIL=0`）。
- 低负载 + 安全：管理端域名列表 `DomainsDAO::domainPageList()` 不再 SELECT
  `passwd` 哈希与 `salt`（模板只用 `name/max_record/server/status`），只取必要
  列并避免凭据平白进入 Smarty 模板变量；同时 `DomainsDAO::domainPageList()`
  与 `RecordsDAO::recordPageList()` 的多过滤条件由覆盖改为 `AND` 组合
  （同时传 server+name 或 id+domain+view 不再只剩最后一个条件）。
  `dns_dao_query_test` 最终 `PASS=7 FAIL=0`。
- 高并发：站点计划任务 `vhost cron::add` / `del` / `sync` 在鉴权后释放文件
  会话锁——`CronAPI::add()` 校验公网 URL 会同步解析 DNS，`sync()` 会逐条复检
  URL 解析并原子写 cron XML，旧实现等待期间阻塞同站点其它标签页/请求。
  `polling_session_lock_test` 扩至 `PASS=244 FAIL=0`（新增用例旧实现 RED
  `PASS=238 FAIL=6`）。
- 高并发：慢动作会话锁释放再覆盖 16 个动作——`vhost http3::save` / `recheck`
  （内核特征探测 + 写设置/同步）、`webwaf::recheck` / `webwafSwitch`（内核/套接字
  探测与访问链写入）、`geoip::checkSource`（强制重探内核/WHM）、`hsts::setHsts` /
  `setDomainHsts`（访问链写入与同步）、`admin manynode::add`（建节点后立即同步/
  装 cron/建健康探测）、`dns::domainAdd`（逐域重建 BIND zone）、
  `dnsdomain::domainAdd` / `domainInit` / `domainDel`（写库并重写 named.conf/zone）、
  `vhostproduct::refreshTemplete`（WHM 刷新模板）、`record::recordDel`（远端 DNS
  API）、`servers::serverUpdate` / `serverDel`（NS 变更/删除并 reload BIND）。
  `polling_session_lock_test` 扩至 `PASS=238 FAIL=0`（新增用例旧实现 RED
  `PASS=206 FAIL=32`）。
- 低负载：证书分发页候选站点列表改用新增 `VhostDAO::listCertVhostNames()`，
  SQL 只取 `name` 列并在数据库侧过滤非 CDN、`certificate`/`certificate_key`
  非空，替换 `listVhostNotcdn()` 把整张 vhost 表（含 doc_root、passwd 哈希、
  配额等全部列）读进 PHP 再逐个过滤的写法。`certdeploy_vhost_test` 旧实现 RED
  `PASS=0 FAIL=2`，修复后 `PASS=8 FAIL=0`。
- 高并发安全：`AcmethrottleAPI::recordFail()` 改为 `BEGIN IMMEDIATE` 事务内
  读改写失败计数（提交后再写审计），避免旧实现 SELECT→UPDATE 自动提交序列在
  并发失败请求下丢更新、绕过「连续失败 3 次节流」；`acmethrottle_race_test`
  用确定性交错（父进程持写锁、子进程先读后阻塞）复现丢更新，旧实现 RED
  `PASS=2 FAIL=1`，修复后 `PASS=3 FAIL=0`。
- 高并发：慢动作会话锁释放再覆盖 21 个动作——`admin filemanager::upload` /
  `copy` / `delete` / `batchDelete` / `compress` / `extract`（大文件分片合并、
  大目录递归与 7z 最长 1800s）、`func::syncVhost`（远端整库导入）、
  `access::addfilter`（WHM 重建过滤链）、`product::syncProductAllVhost`
  （批量重建全部站点）、`vhost cacheclean::cacheclean`、`ssl::sslRewrite` /
  `domainSsl` / `domainSslRewrite` / `http2`（重载引擎/写访问链）、
  `index::refreshDbUsed`（MySQL 用量查询）、`webftp::readonly` / `fileaccess` /
  `syncaccess`（批量 chmod / WHM，先初始化 cwd 避免丢失默认目录）、
  `admin vhost::randPassword` / `randDbPassword`、`certledger::list`（逐证书
  读取解析并同步台账）。这些动作鉴权后不再写会话，等待命令/远端/文件操作期间
  不再阻塞同一会话其它标签页与 AJAX 请求。`polling_session_lock_test` 扩至
  `PASS=206 FAIL=0`（新增用例旧实现 RED `PASS=164 FAIL=42`）。
- 低负载：证书台账 `CertledgerControl::syncLiveCerts()` 不再逐证书执行
  `SELECT id` 并无条件 `UPDATE/INSERT`：改用一条查询取回本站点同步行建立
  `(source, cert_file)` 内存索引，证书字段完全一致时跳过写入，仅变更行 UPDATE、
  缺失行 INSERT；列表页反复打开不再每次拿 SQLite 写锁，N 张证书从 N 次 SELECT
  + N 次写入降为 1 次 SELECT + 0 次写入（无变化时）。`certledger_sync_test`
  旧实现 RED `PASS=5 FAIL=6`，修复后 `PASS=11 FAIL=0`。
- 高并发：慢动作会话锁释放再覆盖 16 个只读会话动作——`admin access::readFile`
  （按关键词重建访问链）、`certdeploy::retry`（同步推送证书）、`notify::testSend`
  （远端通知服务）、`vhostproduct::ajaxListSubTemplete` / `ajaxListTemplete`
  （节点模板 WHM 5s）、`vhost connection::connectionGet`（WHM 连接信息）、
  `phpset::phpset` / `edit` / `reset`（fpm 容器探测最长 10s、重启最长 30s）、
  `webftp::upsave` / `rm` / `parse` / `compress` / `decompress`（大文件/大目录/节点
  打包，释放前先初始化 cwd 避免丢失默认目录写入）、`ssl::sslForm` / `ssl`
  （check_ssl / 重载引擎）。`polling_session_lock_test` 扩至 `PASS=164 FAIL=0`
  （新增用例旧实现 RED `PASS=132 FAIL=32`）。
- 低负载：后台首页站点计数改用新增 `VhostDAO::countVhost()` 的单条
  `SELECT COUNT(*)`，替换 `listVhost(null,'rows',array('name'))` 取回全部站点名
  再 `count()` 的做法；大站点量下每次打开首页不再传输并分配 N 行结果。
  `vhost_count_test` 覆盖查询语句、整数返回、失败回落 0 与首页接线，
  `PASS=7 FAIL=0`（旧实现单位 RED `PASS=0 FAIL=2`）。
- 高并发：慢动作会话锁释放再覆盖 18 个只读会话的管理端动作——
  `admin nodes::testDnsdun` / `checkEnt` / `ajaxCheckNode` / `reboot`、
  `admin security::ssl`（保存后重启面板）、`admin vhost::resync`、
  `vhost index::rebootProcess`、`vhost webapp::uninstall` / `ajaxInstall`、
  `vhost domain::add` / `del`（远端 DNS API）、以及 `admin migrate::migrateWeb` /
  `migrateSql` / `migrateWebRestore` / `migrateSqlRestore` / `migrateWebWget` /
  `migrateSqlWget` / `migrateComplete`（跨机迁移远端 WHM/shell 调用）。
  这些动作鉴权后不再写会话，等待远端/命令完成期间不再阻塞同浏览器其它标签页。
  `polling_session_lock_test` 扩至 `PASS=83 FAIL=0`（新增用例旧实现 RED
  `PASS=47 FAIL=36`）。
- 高并发：把慢动作会话锁释放覆盖扩大到 16 个只读会话的管理端动作——
  `admin host::setSshPort` / `toggleSsh` / `changeRootPassword`（宿主命令，可含
  最长 15 分钟的 busybox 镜像拉取）、`admin docker::start` / `stop` / `restart`
  （300s 超时约束）、`admin slave::checkSlave`（远端 DNS 连通测试）、
  `admin certdeploy::runNow`（立即执行证书分发）、`admin manynode::testNode` /
  `sync` / `syncAll` / `syncRegion` / `checkVersions` / `upgradeNodes` /
  `upgradeNode` / `checkResolution`（最多 180s 的批量域名解析检查）。这些动作
  后续均不写会话，释放后仍可读 `$_SESSION`，不再因等待远端/命令完成而阻塞
  同一管理员其它标签页与 AJAX 请求。`polling_session_lock_test` 扩至
  `PASS=47 FAIL=0`（新增用例旧实现 RED 为 `PASS=15 FAIL=32`）。
- 低负载：流量库 `Flow` 增加结构版本标记与时间桶索引——`init()` 建表后 /
  `upgrade()` 补列成功后写入 `PRAGMA user_version`（当前版本 2），已存在流量库
  再次打开时先读 1 次 `PRAGMA user_version`，版本达标直接跳过每次 3 次的
  `PRAGMA table_info`（用户首页流量统计、后台流量页每次加载都会触发）。版本 2
  同时为 `flow_hour` / `flow_day` / `flow_month` 建立 `(t)` 索引
  （`idx_flow_*_t`），`getAll()` / `getListflow()` 按时间桶查询不再全表扫描；
  旧库（user_version=0/1）仍会补齐 `flow_cache`、建索引并升级版本号。
  `flow_schema_version_test` 旧实现 RED 为 `PASS=6 FAIL=6`，修复后 `PASS=12 FAIL=0`。
- 低负载 + 高并发：API 防重放 nonce 写入复用 DAO 已建立的 `$dbs['vhs']` 连接，
  仅当默认库 DSN 与 `vhs.db` 一致且不在事务中时复用；旧实现每个 API 请求在已读
  setting 表后再 `db_connectx()` 新开一条 PDO，重复执行 busy_timeout / WAL /
  secure_delete 与文件权限保护。复用时不修改共享连接 ERRMODE，同时兼容
  PHP 7.4 SILENT 与 PHP 8 EXCEPTION 错误模式下的唯一键冲突判定。
  `api_nonce_reuse_test` 为 `PASS=8 FAIL=0`。
- 低负载：证书 API 按域名定位站点（`api/control/cert.ctl.php::resolveVhost`）改用
  `vhostinfo.getDomainMap()` 一次批量取回候选站点绑定域名，替换外层遍历所有站点、
  内层逐站点 `getDomain()` 的 N+1 查询；多站点环境下单次证书请求从 N 次 SQLite
  查询降为 1 次。`cert_resolve_vhost_test` 为 `PASS=15 FAIL=0`（旧实现 RED
  `PASS=9 FAIL=6`）。
- 低负载：证书分发任务每分钟 cron 的 `CerttaskAPI::scanCertChanges()` 改用新增
  `CerttaskDAO::getScanIndex()` 一次性取回全部 `(vhost,node,status,mtime)` 建立
  内存索引，替换「持证站点数 × 辅节点数」双层循环内的逐对 `findByVhostNode`；
  只有真正需要 upsert 的组合才再查库，并跳过空/畸形索引行。
  `certtask_scan_test` 为 `PASS=14 FAIL=0`（旧实现 RED `PASS=6 FAIL=8`）。
- 高并发：`admin health::testOne` / `checkNow`（受超时约束的探测与全量探测）与
  `admin backupremote::testRemote`（远端存储连通测试）在鉴权后、慢调用前释放
  文件会话锁，避免长时间阻塞同一管理员其它标签页/请求；该探针覆盖的只读会话
  慢动作扩到 7 个。`polling_session_lock_test` 扩至 `PASS=15 FAIL=0`。
- 高并发：新增高频 AJAX 轮询接口的会话锁提前释放——`vhost capability::capabilityGet`
  （5s）、`vhost shell::query`（2s，长任务期间）、`vhost webapp::ajaxCheckAppinstall`
  （2-3s）、`admin migrate::whmQuery`（1s）。这些动作只读会话完成鉴权，释放文件型
  会话锁后等待远端 WHM 返回，不再阻塞同浏览器其它标签页/请求；会写
  `$_SESSION['webapp_download']` 的 `ajaxCheckDownload` 明确不释放。
  `polling_session_lock_test` 为 `PASS=9 FAIL=0`。
- 低负载：`SettingDAO::get()` 首次读取即用一次全表 SELECT 填充请求级 `all_cache`，
  同一请求内后续 `view_dir` / `title` / geo 缓存 / 登录开关等多次 `get()` 直接命中
  内存，不再逐条查询 SQLite；`add()` / `_setStackValue()` 仍清空缓存保证写后读一致。
  探针用计数子类证明旧实现 3 次 `get()` 发 3 次 SELECT，修复后仅 1 次，
  `setting_cache_test` 为 `PASS=12 FAIL=0`。
- 低负载：会话目录权限收敛改走 `ep_ensure_dir_mode()`，先读 `fileperms()`
  （命中 stat 缓存）判断，权限已正确（root 0700 / 非 root 01777）时跳过 `chmod`，
  不再每请求刷新目录 ctime/inode 元数据；外部放宽权限仍会被下一次请求收紧回来。
  `session_dir_mode_test` 为 `PASS=6 FAIL=0`。
- 高并发：新增幂等原语 `ep_session_release_lock()`，站点大文件下载
  （`vhost webftp downfile`）与后台日志轮询（`admincron logdata`）在读完会话
  后提前释放文件型会话锁，避免同一浏览器的多标签页 / AJAX 请求被串行排队。
  独立子进程加载真实 runtime 验证关锁、数据落盘与幂等，
  `session_lock_test` 为 `PASS=5 FAIL=0`。
- 低负载：`ep_sqlite_protect_files()` 仅在权限不是 0600 时才执行 `chmod`
  （修改 inode 的 syscall）。该函数每请求连接被调用两次，权限在首请求后恒为
  0600，每请求最多省 6 次 chmod，最终权限行为不变。
- 低负载：`loadSetting()` 对极少变更的 `partner.txt` 按 mtime 进程内缓存，
  避免每请求 `file()` 读盘，文件变更后自动刷新。
- 低负载：静态资源版本号计算新增 `ep_asset_version_cached()`，`tpl::singleton()`
  把目录扫描结果按「面板版本 + 视图目录」写入 `safe_dir/.ep-cache` 私有目录
  短期缓存（30s，临时文件 + rename 原子写入）；每个请求（含 2-5s 高频 AJAX
  轮询）不再重复 `scandir` + `stat` 全部 js/css。TTL 内命中跳过扫描，标签变化
  （升级换版本）立即失效，缓存损坏自动回退重算。`assetver_test` 扩至
  `PASS=18 FAIL=0`（旧实现 RED `PASS=10 FAIL=1`）。
- 高并发：慢动作会话锁释放再覆盖 23 个只读会话动作——`admin acmessl::dnsconfigTest`
  / `dnsList` / `dnsRecordDel` / `apply` / `renew` / `remove` / `applyToVhost`
  （外部 DNS/CA 请求与证书部署）、`backup::restore` / `testFtp` / `check_mysql`
  与 `restore::restoreForm`（FTP/MySQL 网络等待）、`views::viewsSync`、
  `bind::bindInit` / `bindInstall` / `init`（BIND 配置与重建）、`nodes::editForm`
  （WHM 磁盘探测最长 10s）、`index::main`（首页巡检/系统信息）、`docker::pageList`、
  `host::index`、`record::domainDig`、`servers::dig`（dig 子进程）、
  `vhost webapp::browse` 与 `install` 的 step=0 分支（step>=1 仍需写下载会话，
  明确不整体释放）。`polling_session_lock_test` 扩至 `PASS=132 FAIL=0`
  （新增用例旧实现 RED `PASS=83 FAIL=49`）。

### Fixed
- 站点计划任务失败静默：`CronControl::add` / `del` / `sync` 旧实现忽略
  `CronAPI` 返回值，时间格式非法、URL 非公网/不可解析、超出任务配额或 cron XML
  写入失败时仍刷新列表页，用户误以为保存成功；同时列表页 DAO 失败返回 false
  直接赋给模板会触发 foreach 告警。现失败时向模板传 `msg`（读取 API last_error
  或按动作给出兜底说明）并在 `cron/index.html` 顶部以可转义提示条显示，列表
  对 DAO false 兜底为空数组。`cron_control_feedback_test` 旧实现 RED
  `PASS=5 FAIL=9`，修复后 `PASS=14 FAIL=0`。
- 管理端 DNS 弹层存储型 XSS 与参数截断：`server.js` 的 `ep_server_update` /
  `ep_slave_add` / `ep_slave_update` 把数据库中的 server/slave/ns 直接拼进
  HTML 字符串后 `.append()`，点击含引号/标签的服务器名即可在管理员浏览器执行
  脚本；多个 AJAX 以 `'server=' + s` 字符串拼接，名称含 `&` 时参数被截断。
  现新增 `ep_esc_html()` 对弹层与 data-ep-arg 中所有动态值做 HTML 转义，AJAX
  data 改为对象由 jQuery 编码（含 slave 页内联脚本与状态检查）；服务端
  `serverAdd` / `serverUpdate` 同步拒绝含控制字符/HTML 元字符/反斜杠或超过
  64 字节的服务器名，并保留前端转义兜底历史数据。`admin_dns_js_escape_test`
  为 `PASS=15 FAIL=0`。
- ACME DNS bridge 一次性 hook token 未按签发域名限定范围：`issueHookToken($credId, $domain)`
  把目标域名存进 `acme_hook_token.domain`，但 `hookHandle()` 完全忽略该字段，
  拿到某次签发 token 后可用任意 `fulldomain` 借同一条 DNS 凭据增删该账号下其它
  域名的 TXT 记录。现在一次性 token 只允许 `_acme-challenge.<scope>`（或 scope
  本身），多域名 SAN 由证书 API 把本次 `--issue` 全部域名写入 scope；长效续签
  token（`domain=''`）保持跨域名续签能力。`dnsapi_hook_scope_test` 旧实现 RED
  `PASS=5 FAIL=6`，修复后 `PASS=11 FAIL=0`。
- 多处 GET 请求可触发高开销强制探测/状态变更且无 CSRF token：`vhost http3::recheck`、
  `webwaf::recheck` 强制重探（grep 46MB 内核二进制 / 访问 WHM）并写缓存；
  `geoip::checkSource?refresh=1` 同样强制重探内核/WHM 并写 setting；管理端
  `dnsdomain::imLoginDomain` 通过 GET 直接 `registerRole('dns', ...)` 写会话角色。
  现强制刷新/重检改为 `require_post()`（受中央 CSRF 守卫保护）并在慢探测前释放
  会话锁，`geoip::checkSource` 仅在 `refresh=1` 时要求 POST（普通只读查询保持
  GET 兼容）；对应前端 `$.get` 改为 `$.post`，域名列表「登录」链接改为
  `data-ep-post` 按钮。`refresh_probe_post_test` 旧实现 RED `PASS=0 FAIL=11`，
  修复后 `PASS=11 FAIL=0`。
- `VhostinfoDAO::getInfo($vhost, $type, $name)` 用 `if ($type)` 判断类型过滤，
  `type=0`（域名绑定）被当作假跳过过滤：传 0 会返回该 vhost 全部类型的同名行。
  站点用户可先创建同名 MIME(type=5) 记录，使 `hsts::checkDomainOwned()` 把未绑定
  域名误判为本站域名通过归属校验，ssl/domain/hsts 查询也会取错行。现改为严格空值
  判断（`$type !== null && $type !== ''`、name 同理），保留不传 type 返回全部行
  的既有语义。`vhostinfo_getinfo_test` 用真实 SQLite + HstsAPI 归属校验覆盖，旧
  实现 RED `PASS=3 FAIL=3`，修复后 `PASS=6 FAIL=0`。
- DNS 数据库及边车文件权限过宽：`vhs.db` 因含口令哈希与远程凭据已有 0600 保护，
  但同目录 `dns.db` 含域名账号口令（`domains.passwd/salt`）、TSIG 密钥
  （`slaves.skey`）与解析记录，`db_connectx()` 只对 `basename === 'vhs.db'`
  收紧权限，导致 `dns.db` 与 WAL 模式新建的 `-wal`/`-shm` 按 umask 落在 0644；
  `UtilsAPI::createDnsDb()` 直接 `new PDO` 建库后也未收紧。现将敏感库范围扩到
  `vhs.db` / `dns.db`，并在 PRAGMA 之后统一执行一次 `ep_sqlite_protect_files()`
  （主库与边车一并覆盖，pragma 异常时也执行；同时省掉 vhs.db 原先的连接前后
  两次权限遍历），`createDnsDb()` 建表后立即收紧。`dns_db_permissions_test`
  旧实现 RED `PASS=4 FAIL=2`，修复后 `PASS=6 FAIL=0`。
- 标准 HTTPS 部署下 SSO 同源跳转被误拒：`ep_sso_safe_redirect()` 解析当前
  `HTTP_HOST` 时固定按 `http://` 计算默认端口，Host 不带 `:443` 时得到
  `cur_port=80`，而同源目标 `https://panel.example.com/...` 的有效端口是 443，
  两者不等被拒绝，交接链接只能退回 `index.php`。现按当前请求 scheme 解析
  Host 并采用对应默认端口（https=443 / http=80），换主机、换端口、降级明文、
  userinfo、反斜杠与协议相对地址的拒绝语义保持不变。`sso_redirect_test`
  旧实现 RED `PASS=12 FAIL=2`，修复后 `PASS=14 FAIL=0`。
- API JSON 正文大小校验晚于整段读取：`ep_api_merge_json_body()` 先
  `file_get_contents('php://input')` 把正文全部读入内存再判 2MB 上限，未认证
  请求带 `application/json` 可在高并发下放大 PHP-FPM 内存占用。现在先校验
  声明的 `Content-Length` 超限即拒绝（不读正文），实际读取仅多读 1 字节用于
  判定 chunked/缺失长度场景；保留原有合并语义与非法 JSON fail-closed，并增加
  可选 `$raw` 参数供单测直接注入。`api_body_limit_test` 旧实现 RED
  `PASS=5 FAIL=6`，修复后 `PASS=11 FAIL=0`。
- `DAO::update()` 在没有可更新字段时（空数组、仅未知键、仅自增字段）仍拼出
  `UPDATE tbl SET  WHERE ...` 执行，产生 SQL 语法错误并刷数据库错误日志；
  现于拼 SQL 前直接返回 false，不产生任何数据库调用。
  `dao_update_test` 旧实现 RED `PASS=2 FAIL=6`，修复后 `PASS=8 FAIL=0`。
- 管理端过滤关键字导入 `access::readFile` 三处缺陷：① 缺少 `require_post()`，
  未显式拒绝 GET（后台 CSRF 仅校验 POST，方法自身也应防御纵深）；② 建表/
  逐关键词重建访问链（WHM 调用）期间一直持有文件会话锁，导入文件大时阻塞
  同管理员其它页面；③ 逐条 `insertResponse()` 返回 false（数据库或访问链
  写入异常）被完全忽略，仍跳回列表页造成整批导入成功的假象。现强制 POST，
  上传来源与文件读取校验后释放会话锁，逐条统计失败数并在有失败时用提示页
  展示成功/失败条数。`access_import_test` 旧实现 RED `PASS=1 FAIL=6`，
  修复后 `PASS=7 FAIL=0`。
- FTP 端口为空串/非数字时在 PHP 8 触发 TypeError：setting 表的 `ftp_port` 以
  字符串保存，`backup.api` / `restore.api` 的 `getFtpCon()` 与
  `backup.ctl::testFtp()` 原样传给 `ftp_connect()` 的 int 形参，空端口或非法
  端口直接异常；备份/恢复端还未传连接超时（默认最长 90s 阻塞 FPM worker）。
  新增 `ep_ftp_normalize_port()` 统一收敛到 1..65535（缺省 21），读写路径全部
  接入，备份/恢复 FTP 连接显式 15s 超时。`ftp_port_test` 旧实现 RED
  `PASS=1 FAIL=9`，修复后 `PASS=25 FAIL=0`。
- 远程恢复分卷下载第二轮必崩：`restore.api::getFtpCon()` 缓存 FTP 连接句柄，
  但 `listFtpDirFile()` / `wgetFtpfile()` 关闭连接后未清空属性，下一轮返回
  已关闭句柄，PHP 8 下 `ftp_chdir()` / `ftp_get()` 报「supplied resource is not
  a valid FTP Stream」；同时 `restore.api` 未校验 FTP 凭据非空。新增
  `ep_ftp_connection_valid()` 兼容 PHP 7.4 resource 与 PHP 8.1+ `FTP\Connection`
  对象，仅当句柄仍有效时复用，统一经 `closeFtp()` 关闭并清空缓存，并在申请
  连接时校验 host/user/passwd 非空后启用被动模式。`ftp_port_test` 扩入连接
  句柄兼容断言后为 `PASS=25 FAIL=0`。
- 管理端证书 DNS 凭据探测 `acmessl::dnsconfigTest` 未强制 POST：前端已用
  `$.post`，但控制器缺少 `require_post()`，GET 请求可借管理员会话触发一次
  外部 DNS 平台探测（消耗服务商配额并写审计）。现改为必须 POST，且在
  `require_post()` 之后才释放会话锁、发起外部请求。
- 批量保存系统设置改为单事务：旧实现逐项 `daocall('setting','add')` 独立提交，
  第 N 项写库或环境校验失败时前 N-1 项已落库并写入 `setting.cfg.php`，界面提示
  保存失败但配置已半生效。现在成功时只提交一次（减少多次 SQLite 提交开销），
  中途失败或提交失败均回滚整批；数据库不支持事务时退回旧行为。
  `setting_set_atomic_test` 旧实现 RED 为 `PASS=11 FAIL=6`，修复后 `PASS=17 FAIL=0`。
- 退出登录后首次提交登录表单被 CSRF 守卫 403 拒绝。两端 `logout()` 原先在
  `session_unset()` 后调用 `session_destroy()`，随即渲染登录页——此时会话状态
  已是 `PHP_SESSION_NONE`，登录页 `csrf_token()` 现场生成的隐藏域 token 只写进
  内存数组、请求结束不会落盘；下一次 POST 登录携带该 token，而新会话里没有它，
  校验失败。现改为清空数据并把会话 ID 轮换（旧会话文件删除）且保持会话 ACTIVE，
  旧角色/数据清零、旧 ID 失效的退出语义不变，登录页 token 可持久化通过校验。
  `logout_csrf_test` 旧实现 RED 为 `PASS=6 FAIL=6`，修复后 `PASS=12 FAIL=0`。
- 管理端 `SessionControl::upgrade()` 可被匿名 GET 直接触发库结构升级：
  `upgrade.php` 虽已收敛为跳转登录页，控制器动作仍可经
  `admin/?c=session&a=upgrade` 调用，模块版本不一致时会执行 `upgrade_sql()`、
  写版本号并安装计划任务（登录流程本就会在口令验证通过后自动升级）。该动作
  现要求 `require_post()` + `needRole('admin')`；`upgrade_guard_test` 旧实现 RED
  为 `PASS=1 FAIL=4`，修复后 `PASS=5 FAIL=0`（已登录管理员 POST 路径保留）。
- 站点 PHP 设置页读取当前 ini 值时，配置键直接拼进正则
  （`preg_match("/$name = (.*)/", ...)`）未做 `preg_quote`：含 `.` 的键
  会把 `.` 当通配误匹配其它行（`opcache.enable` 中 `opcacheXenable`），含
  `+` `(` `[` 的键会令匹配失败，导致面板读到错误的当前值。抽取纯函数
  `np_ini_match_value()` 做字面匹配，复用到模板默认值与当前值两处。探针用
  `a+b` 与 `opcache.enable` 诱饵行证明旧实现返回错误值（未转义 `a+b`→`2`、
  `opcache.enable`→`Evil`），修复后 `phpset_ini_test` 为 `PASS=7 FAIL=0`。
- 双端 SSO 初始化不再通过匿名 GET 调用 `session_unset()` 清空整个 PHP 会话。
  现有管理员/站点角色、CSRF 数据与另一端 SSO 一次性密钥均保留，只轮换本端
  32 位随机密钥和会话 ID，避免外部 SSO 跳转顺带破坏当前登录状态。独立子进程
  直接执行双端真实 `SsoControl::hello()`；旧实现 RED 为 `PASS=4 FAIL=4`，修复后
  `sso_session_test` 为 `PASS=8 FAIL=0`。
- ACME 管理的 `alertGo()` 不再用单引号替换后直接拼接内联脚本。CA/DNS 错误消息
  与跳转地址统一经 `ep_json_for_script()` 编码为完整 JavaScript 字符串，阻止
  `</script>`、反斜杠、引号和恶意跳转地址逃逸脚本上下文，同时保留普通提示、
  返回上一页与页面跳转语义。旧实现 RED 为 `PASS=1 FAIL=3`，修复后
  `acme_output_test` 为 `PASS=4 FAIL=0`。
- DA 兼容 API 的登录与全部已识别写操作统一要求 `POST` 和显式请求头
  `X-EP-DA-API: 1`，随后才校验 `skey` 或建立站点会话。Basic Auth 不受 Cookie
  `SameSite` 约束，浏览器可能自动附带缓存凭据，因此仅限制 POST 仍无法阻止普通
  跨站表单借用认证；自定义头无法由普通表单设置，跨域脚本设置则会触发 CORS
  预检。覆盖经销商产品/账号、用户产品、建站、改密、改套餐和批量站点操作，
  只读管理员列表仍允许 GET。动态探针直接加载真实控制器，在旧实现上 RED 为
  `PASS=7 FAIL=11`，修复后 `da_api_test` 为 `PASS=18 FAIL=0`。
- 管理端与站点端退出登录不再接受会销毁会话的 GET。两个控制器先执行真实
  `require_post()`，四个侧栏/顶栏退出入口统一改用 `data-ep-post`，由既有脚本
  提交带 CSRF 令牌的 POST；普通 GET 不再清会话，合法 POST 仍返回登录页。
  独立子进程覆盖双端真实控制器和模板，旧实现 RED 为 `PASS=2 FAIL=6`，修复后
  `session_logout_test` 为 `PASS=8 FAIL=0`。
- 应用商店安装包不再进入原生 `webapp.so` 的二次 DNS 下载链路。节点新增
  `safe_webapp.php`，在实际执行时重新解析并校验公网 HTTPS 地址，以 curl
  `--resolve` 固定本次 IP、`--noproxy '*'` 禁止环境代理接管、禁用重定向和协议
  降级；原始 URL 经严格 Base64 单参数传递，不再拼入 WHM shell 模板。下载后先验
  MD5，再用 7z `-slt` 清单拒绝穿越、绝对路径、控制字符与软链，解压到随机暂存
  目录后才激活为原生 `appinstall` 约定的 `<appid>.dir`。下载 session 绑定当前
  站点会话与节点，进度改查对应 shell session，不再查询原生全局下载 map。
  永久探针覆盖 argv、钉址、摘要、危险归档、会话绑定和路由；另用真实 7-Zip
  23.01 验证正常 ZIP 完整解包与 `../outside.php` ZIP 在解压前被拒绝（28 项通过）。
  旧实现反向 RED 为 `PASS=0 FAIL=6`，证明探针不是只在修复代码上自证。
- 所有已识别的站点下载、节点迁移、cron 与应用商店元数据 URL 请求统一消除
  DNS 重绑定 TOCTOU：解析阶段同时收集并校验 A/AAAA，拒绝内网、回环、CGNAT、
  保留段及可映射到私网的 IPv6 过渡地址；传输阶段固定同一解析结果，保留 URL
  原主机名用于 TLS SNI/证书校验。cron 每次触发时重新解析，不把建站时的 IP
  永久固化。新增通用安全客户端同时供元数据与 DNS 同步使用，POST 正文经 stdin
  传递而非进入 argv。旧应用元数据/DNS 接线反向 RED 为 `PASS=17 FAIL=5`，修复后
  `safe_cron_test` 为 `PASS=22 FAIL=0`。
- DNS 官方线路/IP 配置同步由明文 HTTP 改为 HTTPS 钉址客户端。该响应会更新
  `named.conf` 线路数据并原子替换 `ip.conf`，明文传输会让中间人成为配置上游；
  现在版本检查与配置下载均强制 HTTPS、证书校验、禁代理/重定向，非法 JSON、
  非 2xx 与当前官方错误页仍按失败关闭，不会写入 BIND 配置。
- MySQL/Mysqldump 口令不再进入 shell 或客户端 argv。站点与迁移 WHM 命令统一
  把 `--defaults-extra-file` 作为第一个客户端选项；专用目录要求真实绝对路径、
  0711、非软链且非 group/other 可写，凭据经独占临时文件、完整写入和原子 rename
  生成 0600 文件，站点文件仅 chown 给对应 uid。父目录预校验保证经软链创建
  不存在子目录时，目标位置连空目录也不会残留。备份/恢复（包括 Windows 分支）
  改用客户端支持的 `MYSQL_PWD`，对象析构时全平台清除。真实 MySQL 8.0.46
  socket-only 实例的 8 项验证通过：0600/属主、特殊字符口令认证、其它 uid 拒绝
  读取、真实导入/导出、数据一致性和所有客户端 argv 不含口令。旧 Windows 分支
  反向 RED 为 `PASS=49 FAIL=6`，修复后 `mysqlcnf_test` 为 `PASS=55 FAIL=0`；
  单独撤掉父目录预校验可精确得到 `PASS=54 FAIL=1`。
- 面板保留目录（`/logs/`、`/backup/`）禁止 HTTP 下载。上一轮只挡住了访问日志
  `/logs/`，同一类落点还有 `backup/`：`mysql_dump_out` 写
  `<站点>/backup/<站点>_<时间戳>.sql.7z`、`bakupweb` 写同名 `.web.7z`，
  `mysqldumpin` 还接受 `.zip`。两者都在 `doc_root` 内，`log` 在静态资源缓存
  白名单里、`3312` 的 `sql|log|...` deny 链又只作用于面板端口，因此站点端口上
  `/backup/<站点>_<时间戳>.*`（时间戳可枚举）与 `/logs/access.log` 一起构成
  可下载面。规则合并为 `path='/(logs|backup)/'`（仍不带 `acl_listen_ports`）。
  探针同步扩到 `/backup/site_20260101_120000.web.7z`、`/BACKUP/a.zip` 必须命中，
  `/blog/backup.html` 必须放行。把规则收窄回 `/logs/`（即漏掉 `backup/`）的
  反向 RED 为 `PASS=1360 FAIL=1`，
  `logs_deny_probe_rc=1 re=/logs/ bad=allow:/backup/site_20260101_120000.web.7z,allow:/BACKUP/a.zip`；
  修复后 GREEN `PASS=1361 FAIL=0`。
- 站点访问日志目录禁止 HTTP 下载。面板建站时把每个站点的访问日志写成
  `doc_root/logs/access.log`（`log_file='logs/access.log'`；站点打包命令
  `-xr0!logs` 也印证该目录就落在站点根内）。`log` 在静态资源缓存白名单里，
  而 3312 那条 `sql|xml|log|bak|old|orig|inc` 的 deny 链带了
  `<acl_listen_ports>3312</acl_listen_ports>`，只作用于面板端口 —— 站点端口
  （80/443）上没有任何拦截，任意访客 `GET https://站点/logs/access.log`
  即可下载全站访问日志：访客 IP、含 token/邮箱/重置链接的完整 URL、Referer、
  UA，而且会被当作静态文件按 `max_age=31536000` 公共缓存一年。全局请求表新增
  deny 规则 `path='/logs/'`（`logs/` 是面板保留目录，站点正常内容不会放在这里；
  规则**不能**带 `acl_listen_ports`，否则等于只挡面板端口、站点端口照旧泄露）。
  探针解析 `config.xml` 取出该规则，断言 `/logs/access.log`、`/LOGS/ACCESS.LOG`、
  `/logs/2026/access.log.1.gz`、`/a/logs/b.txt` 必须命中，`/index.php`、
  `/blog/logs.html`、`/logs`、`/assets/app.js` 必须放行，且链内不得出现
  `acl_listen_ports`。去掉整条规则 RED `PASS=1360 FAIL=1`
  （`logs_deny_probe_rc=2`）；只给规则补上 `acl_listen_ports 3312`
  （看似修好、实际只挡面板端口）RED 为 `PASS=1360 FAIL=1`
  `re=/logs/ bad=port_limited`；修复后 GREEN `PASS=1361 FAIL=0`。
- 站点权限库（`doc_root/access.xml.db`）落点拒绝租户可控软链。文件管理器的
  `FileAccess` 以 root 打开该库并执行 `CREATE TABLE` / `DELETE` / `INSERT`，
  而它位于站点目录内、站点用户对该目录完全可写：删掉面板建好的库再放一个指向
  其它租户库或 root 级 SQLite 库的同名软链，面板就会顺着软链把表建到、把行删到
  别人的库里（跨租户破坏 + root 级写库原语）。与仓库既有的「拒绝软链」口径
  （`setSystemFile`、`restore` 解包、迁移落点）同属一类，此前漏在权限库这一处。
  新增 `FileAccess::safeDbFile()`：`doc_root` 必须是绝对路径、无反斜杠/NUL/`..`；
  库文件存在时必须是**普通文件**（不是软链、目录、FIFO、设备），且 `realpath()`
  之后仍在站点目录内；不满足时 `$this->pdo = null` 降级为「无权限库」，文件管理器
  其余功能照常。软链判定必须排在 `file_exists()`/`is_file()` 之前——这两者都跟随
  软链，会把软链指向的普通文件当成合法库放行。探针直接调用 `safeDbFile()`：
  正常库与「库不存在（首次使用）」必须给出可写落点；指向其它租户库的软链、
  悬空软链、同名目录、FIFO、含 `..` / 相对路径 / 反斜杠的 `doc_root` 必须拒绝。
  去掉整段防护时 RED `PASS=1358 FAIL=2`；仅去掉 `is_link()` 一处（其它条件仍在）
  时为 `PASS=1359 FAIL=1` 并输出 `bad=dangling_symlink_accepted`，说明探针能捕获
  部分修复；修复后 GREEN `PASS=1360 FAIL=0`。
- 迁移中转包禁止 HTTP 下载（整站源码 / 整库导出泄露）。接收端迁移把
  `<账号>.web.7z`、`<账号>.sql.7z` 下载进站点 `doc_root`，再由 `restore_web`
  就地解包；`.7z` 在静态资源白名单内，会被当作普通文件直接下发并按
  `max_age=31536000` 公共缓存一年。迁移完成前（`migrate_complete` 才 unlink）
  或中断后残留时，任何访客请求 `https://站点/<账号>.web.7z` 即可整包下载：
  前者含整站源码与 doc_root 里的 `ssl.key`，后者是整库导出。上一轮把面板侧
  迁移归档从 web 根移到了 tmp，接收端这条链路仍然落在站点根下，属于同一缺陷的
  漏改面。全局访问表新增 deny 规则 `path='/[^/]*[.](web|sql)[.]7z[.]*$'`
  （两个名字是面板保留产物，站点正常内容不会使用；末尾任意点覆盖 Windows
  去尾点写法）。探针把规则当正则实测：`/t.web.7z`、`/T.WEB.7Z`、
  `/a/b/t.sql.7z`、`/t.web.7z.` 必须命中；`/t.zip`、`/index.php`、
  `/t.web.7z.txt`、`/a.web.zip` 必须放行。退化为只挡 `*.web.7z` 的旧写法时
  RED 直接列出漏放行项 `bad=allow:/a/b/t.sql.7z,allow:/t.web.7z.`
  （`PASS=1358 FAIL=1`），修复后 GREEN `PASS=1359 FAIL=0`。
- 私钥 HTTP 防护补上 Windows 去尾点写法。`config.xml` 用 `acl_reg_path` 拒绝任意
  `*.key` 被直读（单域名证书私钥就落在站点 doc_root 里），但原模式
  `path='/.*[.]key$'` 只认「正好以 .key 结尾」的路径；Windows 会剥掉文件名末尾的
  点，请求 `/ssl.key.` 实际读到的就是 `ssl.key`，规则不匹配即把私钥以静态文件
  返回（泛域名证书私钥泄露会连带所有使用同一证书的站点）。改为
  `path='/.*[.]key[.]*$'`，Linux 上多点只是不存在的文件名，无副作用。探针用 PHP
  把规则当正则实测：`/ssl.key`、`/SSL.KEY`、`/a/b.example.com.key`、`/ssl.key.`
  必须命中；`/ssl.key.jpg`、`/index.php`、`/certs/chain.crt` 必须放行（避免过宽
  拦截正常静态资源）。旧模式 RED 两条断言同时失败（`PASS=1357 FAIL=1`），修复后
  GREEN `PASS=1358 FAIL=0`。
- 迁移归档不再写进面板自己的 web 根。`api/control/migrate.ctl.php` 的
  `migrate_hello_vh_web()` / `migrate_hello_vh_sql()` 以 root 打包整站与数据库后，
  把归档落在 `safe_dir . '../nodewww/webftp/'`——那正是面板的文档根：`<账号>.web.7z`
  （站点源码、配置、站点上传的私钥）与 `<账号>.sql.7z`（库导出）随即变成可被直接
  下载的静态文件，且下载端 `whm.ctl::migrate_down()` 只从 `../../tmp/` 取文件，
  落点与读取位置本来就不一致。现在两端统一用 `TMP_FILE_DIR`（`safe_dir/../tmp/`，
  不存在则按 0700 创建），归档不再经过任何 web 可访问目录。探针行为验证
  `migrateSaveDir()` 返回 tmp 路径且目录权限 0700，并静态断言源码里不再出现
  `safe_dir . '../nodewww/webftp/'`；旧实现 RED
  `migrate_save_dir_rc=2 webroot=2`（`PASS=1356 FAIL=1`），修复后 GREEN
  `PASS=1357 FAIL=0`，仅撤回生产修复、保留探针后重得相同 RED。
- 从节点不再允许「附加证书」占用站点命名空间。`cdnSlave::sync_vhost()` 把载荷里
  `certs` 的每个文件名 `basename()` 后直接写进**共享** access 目录，而
  `@<节点>_<站点>.xml/.crt/.key` 正是各站点接入配置与证书的命名空间：对端只要在
  `certs` 里放一个 `@node1_site1.xml`，就能覆盖任意站点的 access 规则或证书
  （流量劫持 / 串证书），且只受扩展名白名单约束。新增 `extra_cert_name()`：合法
  附加证书只允许 `<域名>.crt/.key` 这类全局名，`@` 开头一律拒绝并按失败返回。
  探针验证 `example.com.crt` 保留、`@node1_site1.xml`、`@node1_site1.key`、
  `evil.php` 全部拒绝；旧实现 RED `extra_cert_probe_rc=2`（`PASS=1355 FAIL=1`），
  修复后 GREEN `PASS=1356 FAIL=0`，仅撤回生产修复、保留探针后重得相同 RED。
- 站点迁移的 root 下载落点不再跟随站点软链覆盖站点外文件。`migrate.ctl::migrateWget()`
  用 `system_wget`（`runas='system'`，root）把归档写到 `doc_root/<账号>.web.7z`，而
  `wget -O` 会跟随软链：站点用户把自己站点目录改名再建同名软链、或预先把
  `<账号>.web.7z` 换成指向 `/etc/passwd` 的链接，root 下载到的归档就会覆盖站点外
  文件（迁移/备份场景下是真实破坏）。新增 `runtime.ep_dir_no_symlink()`：从 `/`
  起逐段 lstat，任一段是软链或目录不存在即返回 false；迁移前同时校验落点目录与
  目标文件本身。探针验证真实目录返回路径、目录软链 / 中间段软链 / 不存在目录
  全部返回 false；旧实现 RED `ep_dir_no_symlink_probe_rc=0 use=0`（`PASS=1354 FAIL=1`），
  修复后 GREEN `PASS=1355 FAIL=0`，仅撤回控制器改动、保留探针后重得相同 RED。
- CDN 同步读取站点文件统一走 `ep_doc_file()`，不再以 root 跟随站点软链读取站点外
  文件。`cdn.api` 的 5 处 `doc_root . '/' . access` 直接拼接（`sync_vhost_all`、
  `sync_old_node`、`sync_vhost_cdn`、`getCdnStr`、`sync_vhost_access`）此前只靠
  `file_exists()` + `file_get_contents()`，站点用户把 `access` 换成软链、或把中间
  目录换成软链后，root 就会把 `/root/.ssh/id_rsa`、`/etc/shadow` 之类读进 CDN
  载荷（与已修的 `cdnPrimary::read_file_b64`、`certtask::docFile` 同源，只是这几条
  旧接口漏改）。新增 `runtime.ep_doc_file($doc_root,$rel)`：拒绝绝对路径、`..` 段、
  最后一段软链，并要求 `realpath()` 仍落在 `realpath(doc_root)` 内（覆盖中间目录
  软链），五处读取全部改走该入口。探针用真实目录布局验证：真实 `access.xml`
  正常返回；`link.xml -> secret.txt`、`sub -> outside` 下的 `sub/x.xml`、`../secret.txt`、
  `/etc/passwd` 全部返回 false。旧实现 RED 分两段验证——helper 不存在时
  `ep_doc_file_probe_rc=2`、仅回退 CDN 接线时 `use=0`（均 `PASS=1353 FAIL=1`），
  修复后 GREEN `PASS=1354 FAIL=0`。
- 证书权限收紧不再跟随站点软链改掉站点外文件权限。`vhost.api::setSystemFile()` 在
  SSL 部署完成后以 **root** 对 `doc_root/ssl.crt`、`doc_root/ssl.key` 执行 `chmod 0600`，
  而 `chmod()` 会跟随软链：站点用户只要在这两步之间把 `ssl.key` 换成指向
  `/etc/passwd` 的链接（站点 PHP/FTP 即可，配合轮询很容易命中窗口），root 的
  chmod 就会把 0644 的系统账户文件改成 0600，本机登录/读取直接失败（越权改站点外
  文件属性）。现在 chmod 前先 `clearstatcache()` 并拒绝软链与非普通文件，正常
  `ssl.crt`/`ssl.key` 仍收紧到 0600。探针构造真实文件与 `link.key -> secret.txt`：
  旧实现 RED `real=true mode=0600 link=true linkmode=0600`（软链目标被改成 0600，
  `PASS=1352 FAIL=1`），修复后 GREEN `link=false linkmode=0644` 且正常文件仍为 0600
  （`PASS=1353 FAIL=0`）；仅撤回生产修复、保留探针后重得相同 RED，恢复后再次 GREEN。
- root 侧 WHM 命令模板的路径/库名参数改为加引号，杜绝分词与命令注入。`shell.whm` 里
  `runas='system'` 的四条命令（`system_mysql_dumpin_compress_sql`、`mysql_dumpout_sql_system`、
  `backup_web_system`、`system_wget`）把 `${url:file}` / `${url:url}` / `${url:dbname}` /
  `${url:user}` / `${url:passwd}` 直接做**文本替换**交给 `/bin/sh`，不加引号就会被分词：
  安装目录带空格（如 `/home/my panel/`）时一个路径拆成多个参数，归档/下载落点错位或
  7z 直接失败；库名、站点名等历史数据含元字符时更会被当成额外命令，在 **root**
  身份下执行。现统一给这些参数加单引号（与 `wget` 一行既有的 `'${url:url}'` 写法
  一致），空值与普通值语义不变。探针按四条命令的关键片段做结构断言（旧模板 RED
  `PASS=1351 FAIL=1`，修复后 GREEN `PASS=1352 FAIL=0`），仅撤回模板改动、保留探针后
  重得相同 RED，恢复后再次 GREEN；`-snl` 断言与本轮引号断言互不影响，均保持通过。
- 站点迁移/备份打包不再跟随站点软链读取站点外文件。`shell.whm` 的
  `backup_web_system`（`runas='system'`，root）与 `backup_web`（`runas='user'`）
  都直接对 `${vhfile:/}*` 打包，而 7z 默认**跟随**软链：站点用户只要在自己的
  doc_root 里建一条 `x -> /root/.ssh/id_rsa`，root 打包时就会把目标内容当作
  普通文件写进迁移包（实测归档条目为 `A -rw-r--r--`，内容即目标文件），随后
  随迁移/备份传输到站点目录之外。PHP 侧的 `backup.api::listFileEx()` 早前已
  逐条跳过软链，但这条 kangle 模板走的是 shell 通配，完全绕过了那层检查。
  现给两条打命令都加 `-snl`（软链按软链存储，不读目标内容），打包语义与
  PHP 侧一致。探针分两段：结构断言 `shell.whm` 两条命令含 `-snl`（旧模板 RED
  `PASS=1350 FAIL=1`，修复后 GREEN `PASS=1351 FAIL=0`），以及用仓库内真实 7z
  实测「默认跟随会把 secret 打进归档、`-snl` 只存 `lrwxrwxrwx` 且不含内容」，
  反向验证仅撤回模板改动、保留探针后重得相同 RED，恢复后再次 GREEN。
- 证书 API 的 acme.sh 证书目录解析不再接受穿越域名。`api/control/cert.ctl.php::getCertDir()`
  与 admin 端 `acmessl::getCertDir()` 是同源实现，但只有后者加了域名白名单：域名被直接
  拼成 `<acmeHome>/<domain>`（再补 `_ecc`），`domain=../evil` 时 `is_dir()` /
  `file_exists($dir.'/fullchain.cer')` 会解析到 acmeHome 之外的目录，随后
  `realDomainFromDir()` + `file_get_contents()` 会把那里同名 `.conf` / `.key` 当作
  证书读出来并部署到站点（root 读、站点可读）。当前所有请求入口都先经
  `parseDomains()` / `checkDomain()` 校验，因此本轮属纵深防御补齐：锁死内部实现，
  避免将来新增内部调用点把未校验入参直接送进来。探针构造 `home/` 与 `home/../evil/`
  两个都含 `fullchain.cer` 的目录：旧实现 RED
  `trav='/…/home/../evil' bare='/…/home/example.com'`（`PASS=1348 FAIL=1`），
  修复后 GREEN `trav=false bare=<证书目录>`（`PASS=1349 FAIL=0`）；仅撤回生产修复、
  保留探针后重得相同 RED，恢复后再次 GREEN，合法域名解析行为不变。
- 站点归档恢复不再顺着站点目录里的软链以 root 写到站点外。`restore.api.php::restoreWeb()`
  把备份解到 `doc_root`，只校验了**归档条目**（`ep_archive_list_safe()` 拦绝对路径 /
  `..` / 软链条目），没有校验**落盘路径**：站点用户可先在自己的 doc_root 内建
  `uploads -> /etc/cron.d`（或把 doc_root 整段换成软链），归档里再放一条
  `uploads/ep` 的正常条目。条目合法、目标却是软链，7z 以 root 打开目标路径时会
  跟随软链写入，等于把站点自己文件的内容（可含 PHP/cron 载荷）落到 `/etc/cron.d`
  之类位置 —— 由普通租户准备、管理员点「恢复」即触发的 root 写文件。
  现在 `ep_archive_list_safe()` 增加可选目标目录参数：给出时从 `/` 起逐段 `lstat`，
  条目沿路任一段是软链即按不安全处理（同时覆盖 doc_root 本身被换软链的情况）；
  `assertArchiveSafe()` 透传目标目录，`restoreWeb()` 传入 `$vh['doc_root']`。
  etc.7z / 备份目录等面板自有路径不传该参数，行为不变。探针在同一归档包上分别
  解到「`p2` 是软链」与「干净目录」两种目标：旧实现 RED
  `safe=true trav=false link=false junk=false tgt_link=true tgt_ok=true`
  （`PASS=1347 FAIL=1`，目标含软链仍放行），修复后 GREEN `tgt_link=false tgt_ok=true`
  （`PASS=1348 FAIL=0`）；仅撤回生产修复、保留探针后重得相同 RED，恢复后再次 GREEN。
- CDN 主节点打包载荷不再以 root 身份跟随站点软链读取站点外文件。
  `cdnPrimary.api.php::read_file_b64()` 负责把站点目录下的 `certificate` /
  `certificate_key` / `access` 与 `server://` 绑定的 `<域名>.crt/.key` 读成 base64
  发往各节点：它只用 `basename()` 拦穿越，却没有拦软链，`is_file()` 与
  `file_get_contents()` 会跟随站点用户在自己 doc_root 内建的软链（例如把上传后的
  `ssl.crt` 换成指向 `/etc/shadow`、`/root/.ssh/id_rsa` 的链接），以 root 身份把
  目标内容打进 CDN 载荷 —— 与上一轮 certtask 同源的任意文件读取。现在先要求
  `realpath(doc_root)` 存在，拒绝最后一段软链，并要求 `realpath(目标)` 仍落在该
  目录内；真实证书、访问配置文件与 `..x` 这类含双点的合法文件名不受影响。探针
  提取真实 `read_file_b64()`，构造 `ssl.crt -> outside/secret.txt` 后调用：旧实现
  RED `cdn_read_b64 BAD:symlink_read`（`PASS=1347 FAIL=1`），修复后 GREEN
  `cdn_read_b64 all_ok`（`PASS=1348 FAIL=0`）；仅撤回生产修复、保留探针后重得
  相同 RED，恢复后再次 GREEN。对照组同时要求真实文件与 `a..b.xml` 仍返回 base64、
  站点根缺失时只返回 null。
- 证书分发载荷不再以 root 身份跟随站点软链读取站点外文件。`certtask.api.php` 的
  `certFileMtime()` 与 `buildSyncPayload()` 直接拼 `doc_root . '/' . <DB 字段>` 后调用
  `filemtime()`/`file_get_contents()`：站点用户可在自己的 doc_root 内（站点 PHP/FTP）
  把 `certificate`（上传证书后即 `ssl.crt`）、`certificate_key`、`access` 或
  `server://` 绑定的 `<域名>.crt/.key` 换成指向 `/etc/shadow`、`/root/.ssh/id_rsa`
  的软链，或把中间目录换成软链。扫描任务因此判定「证书有变化」，载荷把目标文件
  内容 base64 后发往节点，节点再写回该站点的 `ssl.crt`/`access.xml`，站点用户即可
  下载走 —— 一条由普通租户触发、以 root 读取任意文件的链路。现统一经新的
  `docFile()` 解析：拒绝绝对路径与 `..` 段、拒绝最后一段软链、要求 `realpath`
  仍落在 `realpath(doc_root)` 之内（中间目录软链因此被挡），`certFileMtime()` 与
  五个取文件处全部改走该入口。探针构造三处软链 + 中间目录软链后调用真实
  `buildSyncPayload()`/`certFileMtime()`：旧实现 RED
  `certtask_payload BAD:symlink_read_certificate,symlink_read_certificate_key,symlink_read_access,symlink_mtime_read,parent_symlink_mtime_read`
  （`PASS=1346 FAIL=1`），修复后 GREEN `certtask_payload all_ok`（`PASS=1347 FAIL=0`）；
  仅撤回生产修复、保留探针后重得相同 RED，恢复后再次 GREEN。对照组同时要求真实
  证书内容与 mtime 照常进入载荷、站点根缺失时只返回 0，避免「一刀切」掩盖同步失效。
- 原生证书 API 的 `ensureDir()` 同样拒绝 `doc_root` 软链。`api/control/cert.ctl.php`
  是 `?c=cert&a=apply|deploy` 的机器通道，`deployPair()` 与 HTTP-01 验签目录都先调用
  自带的 `ensureDir()`；它是 admin 端 `ensureDocRoot()` 的同源副本，旧实现
  `@mkdir($dir, 0750, true)` + `chown()`/`chgrp()` 既不检查最后一段软链，也不检查
  任何父级：站点用户把 `doc_root` 或其父级换成指向 `/etc` 的软链后，通过证书 API
  部署证书即可让 root 在站点外建目录、把目标属主改成站点 uid。现改为从 `/` 起
  逐段 `is_link()` 检查、缺失段单层 `mkdir()`、非目录或软链一律失败关闭；普通多级
  创建与已存在目录复用不变。行为探针 `base/link -> outside` 调用真实 `ensureDir()`：
  旧实现 RED
  `cert_api_dir BAD:parent_symlink_accepted,parent_symlink_mkdir_followed,final_symlink_accepted,final_symlink_chown_followed`
  （`PASS=1345 FAIL=1`），修复后 GREEN `cert_api_dir all_ok`（`PASS=1346 FAIL=0`）；
  仅撤回生产修复、保留探针后重得相同 RED，恢复后再次 GREEN。非 root 的 CI runner
  仍断言软链被拒绝且站点外未建出目录。
- 证书部署改为拒绝 `doc_root` 中任意一段父级软链。上一轮只拦住了
  「`doc_root` 最后一段是软链」，但站点用户可以替换更高层目录：把
  `doc_root` 的父级换成指向 `/etc` 的软链后，`is_link()` 对最后一段为假，
  `ensureDocRoot()` 的递归 `mkdir()`/`chown()`/`chgrp()` 仍会以 root 身份作用到
  软链目标（在站点外建目录、把目标属主改成站点 uid），签/续证书即可触发提权。
  现从 `/` 开始逐段 `is_link()` 检查，缺失的段用单层 `mkdir()` 逐级创建，任一段
  是软链即失败关闭；普通多级目录创建与已有目录复用不变。行为探针构造
  `base/link -> outside` 后调用真实 `ensureDocRoot()`：旧实现 RED
  `acmessl_docroot_parent BAD:parent_symlink_accepted,parent_symlink_mkdir_followed,parent_symlink_chown_followed`
  （`PASS=1344 FAIL=1`），修复后 GREEN `acmessl_docroot_parent all_ok`
  （`PASS=1345 FAIL=0`）；仅撤回生产修复、保留探针后重新得到相同 RED，恢复后
  再次 GREEN。非 root 的 CI runner 仍断言父级软链被拒绝且站点外未建出目录。
- 证书部署不再对软链形式的 `doc_root` 执行 root `mkdir`/`chown`/`chgrp`。
  `acmessl.ctl.php::ensureDocRoot()` 在签/续证书时以面板进程（root）身份确保站点
  目录存在并改属主，但 `doc_root` 通常位于站点用户可写的 vhost 主目录下：站点
  用户可先把它换成软链，旧实现 `is_dir()` 跟随软链后直接 `chown()`/`chgrp()`，
  等于把软链目标（例如 `/etc`）的属主改成站点 uid；这是一条由常规后台「部署
  证书」动作触发的提权链。现入口拒绝 `is_link($docRoot)`，并在 `mkdir()` 之后
  再次确认不是软链、确实是目录；普通目录的新建与复用行为保持不变。行为探针
  执行真实 `ensureDocRoot()`：旧实现 RED
  `acmessl_docroot BAD:symlink_docroot_accepted,symlink_chown_followed`
  （`PASS=1343 FAIL=1`），修复后 GREEN `acmessl_docroot all_ok`
  （`PASS=1344 FAIL=0`）；仅撤回生产修复、保留探针后重新得到相同 RED，恢复后
  再次 GREEN。探针在非 root 的 CI runner 上仍会断言软链被拒绝，root 下额外断言
  软链目标属主未被改写。
- CC 防护页不再跟随站点用户可写的 `access.xml` 软链，也不再无限量读取。
  `anticc.ctl.php::anticcFrom()` 由面板进程（通常是 root）读取
  `<docroot>/access.xml`，旧实现既没有 `is_link()`/`is_file()` 检查，也没有大小
  上限：站点用户可把该文件换成指向 `/dev/zero` 的软链，让面板每次打开页面都把
  无限流读进内存（FPM worker OOM，影响同一面板上的所有站点）；也可指向其它站点
  的 `access.xml`，把对方的 CC 模式解析进本页表单；指向 9 MB 文件时同样整份读入。
  现只接受「站点目录下、非软链的普通文件、大小 ≤ 8 MB」，并用有界
  `file_get_contents()` 读取；正常 `access.xml` 的 `<html id='anticc_*'>` 模式
  解析与页面渲染保持不变。行为探针执行真实 `anticcFrom()`、`anticcAddTable()` 与
  `anticc_mode()`，覆盖软链、超大文件与正常文件：旧实现 RED
  `anticc_access_xml BAD:symlink_access_xml_followed,oversize_access_xml_read`
  （`PASS=1342 FAIL=1`），修复后 GREEN `anticc_access_xml all_ok`
  （`PASS=1343 FAIL=0`）；仅撤回生产修复、保留探针后重新得到相同 RED，恢复后
  再次 GREEN。
- 单域名 SSL 表单不再以 root 读取站点用户可控的证书文件，并拒绝越界文件名。
  `ssl.ctl.php::domainSslForm()` 读取 `<docroot>/<域名>.crt|.key` 时既没有像
  `sslForm()` / `domainSsl()` 那样先 `change_to_user()` 降权，也没有对
  `$info['name']` 做 `ep_cert_filename_valid()` 校验（同文件另外两处读取都已校验）。
  证书文件位于站点用户可写目录，站点用户可在 `is_link()` 与 `fopen()` 之间把
  `<域名>.crt` 换成指向 `/vhs/kangle/etc/vhs.db`、`/etc/shadow` 或其它租户私钥的
  软链，一次打开 SSL 表单即可让面板以 root 读取并在 textarea 中回显；历史库/导入
  数据里的 `../` 域名还能直接读到站点目录之外。现入口先拒绝带 `/`、`..`、引号、
  控制字符的文件名，读取证书/私钥前降到站点用户，读完立即 `change_to_super()`
  再继续访问规则与模板渲染；软链仍会先被删除，合法证书/私钥读取与 `ssl` 状态
  不变。行为探针执行真实 `domainSslForm()` 与真实 `ep_cert_filename_valid()`，
  用自定义流包装器在 `fopen` 时观察降权是否已经发生（无需真实 root），并覆盖
  `../` 越界与正常证书读取：旧实现 RED
  `ssl_cert_read BAD:cert_read_before_privilege_drop,missing_privilege_switch,traversal_name_read,traversal_name_not_rejected`
  （`PASS=1341 FAIL=1`），修复后 GREEN `ssl_cert_read all_ok`
  （`PASS=1342 FAIL=0`）；仅撤回生产修复、保留探针后重新得到相同 RED，恢复后
  再次 GREEN。
- 真实 IP 还原的 Header 名不再接受会破坏 Kangle access 配置的字符。`realip.api.php`
  的 `HEADER_PATTERN` 原先照搬 RFC 7230 token，放行单引号与 `&`，而该值最终写进
  `<mark_replace_ip header='...'>` 的单引号 XML 属性，Kangle 不转义属性值。随仓
  kangle 3.5.21.16 隔离实例实测：提交 `X'Probe` 时 `add_chain` 仍返回 200，但落盘
  的 `access.xml` 只剩空 `<chain action='continue' name='!ep_realip'></chain>`——
  整个 `mark_replace_ip` 模型被内核丢弃；提交 `X&Probe` 则把裸 `&` 写进属性，
  面板随后 `list_chain` 返回的 XML 已无法被 PHP `SimpleXML` 解析
  （`EntityRef: expecting ';'`），真实 IP 页面与保存接口直接失效，且该坏链会一直
  留在站点配置里。旧逻辑只按「链名存在」判定开启，空链也会显示「已开启」，运维
  看到的是真实 IP 已还原，实际 IP 封禁/白名单匹配到的仍是 CDN 节点地址。现 Header
  名只接受「字母数字开头，字母数字与 `. _ -`，最长 64」，单引号、`&`、空格、冒号、
  换行在写链前拒绝；`getStatus()` 必须真读到 `mark_replace_ip` 模型才算开启，
  修复前残留的空链显示为关闭并可在下一次保存时被清理。`X-Forwarded-For`、
  `X_Real_Ip`（下划线）、`CF-Connecting-IP` 与 `__custom__` 哨兵、空值/非法值
  行为不变。行为探针直接执行真实 `RealipAPI` 类体（仅替换父类），用记录型
  `Access` 观察写链：旧实现 RED
  `realip_header BAD:quote_header_forwarded,amp_header_forwarded,broken_chain_reported_enabled`
  （`PASS=1340 FAIL=1`），修复后 GREEN `realip_header all_ok`
  （`PASS=1341 FAIL=0`）；仅撤回生产修复、保留探针后重新得到相同 RED，恢复后
  再次 GREEN。修复版真实控制器对同一 Kangle 实例复测：`X'Probe` 与 `X&Probe` 均
  返回「请输入有效的Header名称」，`access.xml` 不再出现坏属性；`X-Forwarded-For`
  仍落盘为 `<mark_replace_ip header='X-Forwarded-For' ...>`，状态读取为
  `enabled=1 header=X-Forwarded-For`。
- 站点 URL 黑名单不再接受非法请求方法与超长 URL。`banip.addBanurl()` 与
  `whitelist.addBanurl()` 是同一套规则的两个副本，但前者漏掉了
  `validateUrl()` / `validateMeth()`：任意方法名被原样交给 `acl_meth`。随仓真实
  kangle 3.5.21.16 隔离实例证实，非法 token 会被内核清成
  `<acl_meth ></acl_meth>`，对 `/private` 的 GET 与 POST 实测均返回 404 而非
  403——用户看到「添加成功」，实际黑名单规则静默失效；URL 也没有 2048 字节上限，
  超大规则会把节点上所有站点共用的 `access.xml` 撑大，拖慢每次配置重载。现入口
  与白名单控制器共用同一份校验：URL 非空且 ≤2048 字节，方法仅接受
  `GET/POST/PUT/DELETE/HEAD/OPTIONS/PATCH` 及其 `!` 取反形式，非法值在写链前
  拒绝。行为探针执行真实 `addBanurl()`、`Access` 与 `WhmCall`：旧实现 RED
  `banurl_input BAD:invalid_method_forwarded,oversized_url_forwarded`
  （`PASS=1339 FAIL=1`），修复后非法方法与 4 KB URL 零写链，`POST`、
  `!GET`（`revers=1`）与空方法（不下发 `acl_meth`）均保持不变
  （GREEN：`banurl_input all_ok`，`PASS=1340 FAIL=0`）；仅撤回生产修复、保留
  探针后重新得到相同 RED，恢复后再次 GREEN。修复版真实控制器对全新 Kangle 实例
  复测：注入方法返回「请求方法错误」，`access.xml` 的 SHA-256 保持
  `fa4710ae…a0701a` 不变；正常 `POST` 仍落盘为
  `<acl_meth >POST</acl_meth>` 与 `<acl_url nc='1'><![CDATA[/private]]></acl_url>`。
- CC 防护的白名单文件后缀存在与缓存规则同类的 Kangle 配置注入，且被拒绝的保存会
  静默清掉既有防护。普通租户在 `AnticcControl::anticcAdd()` 提交的 `whiteext`
  原先只经 `ep_request_str()` 就直接作为 `acl_file_ext` 的元素文本下发；随仓真实
  kangle 3.5.21.16 隔离实例证实该元素不转义 `< > &`，提交
  `x</acl_file_ext></chain><chain action='proxy' name='ep-injected'><mark_multi_server
  proto='http' nodes='127.0.0.1:39093:0:1'></mark_multi_server></chain><chain
  action='continue'><acl_file_ext split='z'>y` 后，站点根下由 root 加载的
  `access.xml` 实际写出独立的 `action='proxy'` 与指向回环的 `mark_multi_server`
  （修复前该文件 SHA-256 由 `5e43c4aa…f568a8` 变为 `f3236ae3…feec04`），可把整站
  流量转发到节点回环或内网 HTTP 服务。另一处缺陷是删除旧链发生在参数校验之前：
  后缀非法时虽然报错，但站点既有 CC 规则已被删除，一次被拒绝的保存就把防护静默
  关掉（真实实例上表现为配置从含规则退回只剩空表）。现入口只接受「字母数字与
  `. _ + ~ -`、单段最长 64、以 `|` 或换行分隔、最多 100 段」的后缀白名单，非法值
  在删除旧链与任何 WHM 写链之前拒绝；删除动作移到全部校验与模型组装之后，非法
  输入不再改动线上规则。`css|js|woff2`、换行分隔的 `css\njs`（归一化为
  `css|js`）以及 URL 白名单的 CDATA 行为均保持不变。行为探针执行真实
  `anticcAdd()`、`Access` 与 `WhmCall`，并让 `findChain()` 认为旧链存在：旧实现
  RED `file_ext_text_injection_forwarded`（`PASS=1338 FAIL=1`），修复后危险值零
  写链、零删链，正常后缀先删后写且内容不变（GREEN：`anticc_file_ext_xml all_ok`，
  `PASS=1339 FAIL=0`）；仅撤回生产修复、保留探针后重新得到相同 RED，恢复后再次
  GREEN。修复版真实控制器对全新 Kangle 实例复测：同一载荷返回「文件后缀不合法」
  且 `access.xml` 的 SHA-256 保持 `33531d69…3fb1fc` 不变、代理链为 0，既有
  `acl_file_ext`（`css|js|woff2`）规则原样保留。
- 站点缓存规则的「文件后缀」不能再闭合 Kangle 节点、注入代理链。普通租户在
  `CacheControl::cacheAdd()` 提交的 `cache_value` 原先只经 `ep_request_str()`，
  随后由 `Access::addChain()` 原样进入 `acl_file_ext`；随仓真实 kangle
  3.5.21.16 隔离实例证实，`acl_url` / `acl_header` 走 CDATA，但 `acl_file_ext`
  的 `v` 以元素文本裸写（`<acl_file_ext split='|'>V</acl_file_ext>`），既不转义
  `< >` 也不校验 `|` 分隔的片段。提交
  `x</acl_file_ext></chain><chain action='proxy'><mark_multi_server proto='http'
  nodes='127.0.0.1:39092:0:1'></mark_multi_server></chain><chain ...` 后，站点根下
  由 root 加载的 `access.xml` 实际出现独立的 `action='proxy'` 与指向回环的
  `mark_multi_server`，整站流量可被转发到节点回环或内网 HTTP 服务；文件管理器
  本身禁止租户改写这份 root 配置，缓存规则却成了绕过通道。现入口只接受
  「字母数字与 `. _ + ~ -`、多后缀以 `|` 分隔」的白名单，非法值在任何 WHM 写链前
  拒绝；`css|js|woff2` 等正常后缀、Content-Type 与 URL 规则行为不变。
  行为探针执行真实 `cacheAdd()`、`Access` 与 `WhmCall`：旧实现 RED
  `file_ext_text_injection_forwarded`（本地 `PASS=1337 FAIL=1`），修复后危险值
  零调用、正常后缀与 CDATA 规则原样下发（本地 GREEN：`cache_file_ext_xml all_ok`，
  `PASS=1338 FAIL=0`；CI runner 会跳过依赖宿主属主的 site-sync 夹具，同一实现为
  `PASS=1337 FAIL=0`）。修复版真实控制器再对全新 Kangle 实例发起同一载荷：
  攻击前后 `access.xml` 的 SHA-256 均为
  `fa4710aee530bd0bf777af04d98410db9150e67006887bd53d2a642a00a0701a`，字节不变；
  而 `css|js|woff2` 成功写入并保持原样。
- 额外 PHP-FPM 的站点隔离遇到异常 `DOCUMENT_ROOT` 时改为失败关闭，封堵跨租户读取。
  普通租户在允许子目录绑定的产品中可提交 `wwwroot/poc:`：冒号是 Linux 合法目录名，
  `path_is_safe_subpath()` 会接受；但 `np_isolate_site_root()` 为避免 open_basedir 的多值
  分隔符而返回空串，旧顶层逻辑因此完全跳过 `ini_set()`，共享 FPM worker 继续以
  `www-data` 执行站点 PHP，可读取同容器内其他租户的源码、配置和凭据文件。现默认隔离
  开启且尚未设置 open_basedir 时，只要站点根无法安全推导或运行时收紧失败，就在主脚本
  执行前返回 403；合法站点路径保持不变，显式设置 `NP_PHP_BASEDIR_ISOLATE=0` 的既有
  退出开关也保持不变。真实 `php-cgi` 对照中，普通路径读取站外主脚本以 open_basedir
  错误退出 255，旧实现加上 `poc:` 后却以 0 退出并完整执行 `path_test.php`
  （`PASS=66 FAIL=0`）。永久探针在旧实现 RED 为 `PASS=1336 FAIL=1`，修复后 GREEN 为
  `PASS=1337 FAIL=0`；仅撤回生产修复、保留探针后重新得到相同 RED，恢复后再次 GREEN。
  真实容器冒烟同时新增 PHP 8.4-FPM + FastCGI 请求，覆盖冒号/穿越/缺失根目录及站外主脚本
  的 403 与合法请求执行，避免只用 CLI 或静态断言冒充请求级验证。主脚本通过 realpath 后的
  站点边界校验，封堵 FPM 在 prepend 前选定站外主脚本所造成的执行缺口。镜像自定义 ENTRYPOINT
  现在也显式恢复 `CMD ["php-fpm"]`，避免基础镜像 CMD 被清空后容器无进程参数而以 0 退出。
- FTP 外部认证不再把客户端提交的账号直接拼入 SQLite 查询，封堵 UNION 身份伪造。
  随仓旧 `pureftp_auth` ELF 将 pure-authd 提供的 `AUTHD_ACCOUNT` 原样插入
  `name='%s'`；真实旧二进制在隔离数据库上执行 UNION 载荷后返回 `auth_ok:1`，
  并接受攻击者伪造的 `dir:/tmp/chosen/./`、UID/GID 1234/1235、连接数 9 和上下行
  限速，未认证客户端无需任何有效站点账号即可获得 FTP 身份。现入口改用 PHP + PDO
  参数化查询 `WHERE name = ? AND ftp = 1 LIMIT 1`，摘要比对统一小写并使用
  `hash_equals()`；数据库异常、缺少凭据、停用 FTP、错误口令及注入输入均完整返回
  `auth_ok:0` 与 `end`，失败关闭。生产数据库仍为 `/vhs/kangle/etc/vhs.db`，正常账号的
  目录、UID/GID、连接数和带宽协议保持不变，也不额外限制既有站点账号字符。
  永久行为探针对旧 ELF 连续三轮 RED（均为 `PASS=1335 FAIL=1`，唯一失败
  `union_injection_authenticated`），修复后 GREEN 为 `PASS=1336 FAIL=0`；仅撤回生产
  修复并保留探针后重新 RED，恢复后再次 GREEN。真实容器冒烟同时经生产
  `/vhs/kangle/bin/pureftp_auth` 在 PHP 7.4 下覆盖正常登录、错误口令、停用 FTP 与同一
  UNION 载荷，避免只验证开发机解释器。
- 站点参数过滤规则的编码字段不能再闭合 XML 属性、向 Kangle 注入代理链。
  普通租户在 `AntisqlControl::antisqlAdd()` 提交的 `charset` 原先只经
  `ep_request_str()`，随后由真实 `Access::addChain()` 原样进入 `mark_param` 的
  单引号属性。随仓企业版 kangle 3.5.21.16 隔离实例证实：`value` 会安全转义，
  但 `charset` 不转义；提交闭合载荷并重载后，配置与 `list_chain` 均实际出现
  `action='proxy' name='ep-charset'` 和指向 `127.0.0.1:39091` 的
  `mark_multi_server`，可借节点回源访问回环或内网 HTTP 服务。现入口仅接受
  1–32 位编码标识符，非法值在任何 WHM 写链前拒绝；默认 UTF-8、GBK/GB18030
  与含单引号的合法过滤正则保持不变。永久探针执行真实方法体、`Access` 与
  `WhmCall`：旧实现 RED `charset_attribute_injection_forwarded`
  （`PASS=1334 FAIL=1`），修复后攻击零调用且正常规则参数不变
  （GREEN：`antisql_xml all_ok`，`PASS=1335 FAIL=0`）。修复后的真实控制器再连
  全新 Kangle 实例，攻击前后配置 SHA-256 不变且 `LIVE_CALLS=0`；合法规则实际
  写盘 1 条，代理链为 0。
- 管理端产品调试路由不再接受 GET 触发真实流量关停或恢复。`ProductControl::test()`
  是调度器可直接调用的公开动作，原实现未声明 `require_post()`，却直接进入
  `ShellAPI::check_flow()`；中央 CSRF 守卫对 GET 只生成令牌而不拦截，因此同站跨源
  页面仍可借管理员会话执行巡检（`SameSite=Strict` 不隔离同一可注册域名下的不同源），
  在企业版流量超限分支实际调用 `changeStatus(..., 2)` 关停站点，也可在回落分支恢复
  状态为 2 的站点。现动作首先强制 POST，再由既有中央守卫校验 CSRF token，巡检算法
  与主动执行能力不变。永久探针直接执行真实控制器和真实 `ShellAPI::check_flow()`，
  以可控站点/流量数据观察状态变更：旧实现 GET 与 POST 均产生
  `STATUS_CALLS=[["localhost","victim",2]]`（RED：`PASS=1333 FAIL=1`）；修复后 GET
  在巡检前返回「请求方式错误」且没有状态调用，POST 仍正常完成关停（GREEN：
  `PASS=1334 FAIL=0`）。
- 目录复制不再跟随目标树中已有的符号链接写穿站点边界。站点文件管理链路
  `WebftpControl::parse()` → `mycopydir()` 只对顶层请求路径执行 `getphyfile()`，
  递归后的目标子目录与文件原先直接交给 `is_dir()` / `copy()`；站点用户可预置
  同名软链接，使复制操作以面板进程权限覆盖链接指向的站外文件，且旧实现仍报告
  成功。现函数在根落点、每个目标子目录递归前及每个目标文件写入前检查
  `is_link()`，命中即计为失败并向上传播，不删除链接、不写入链接目标；普通嵌套
  目录复制和既有源软链接跳过行为保持不变。真实文件探针中，旧代码把目录链接与
  文件链接指向的外部文件都从 `keep-*` 改为 `replacement`，且两次均返回
  `success`（RED：`PASS=1331 FAIL=2`）；修复后外部内容不变、两次均返回
  `failure`，正常复制成功（GREEN：`PASS=1333 FAIL=0`）。
- 防盗链规则的跳转地址不能再闭合 XML 属性、向 Kangle 注入代理链。普通租户在
  `ProtectionControl::addPath()` 提交的 `redirect` 原先只经 `ep_request_str()`，
  随后通过 `Access::addChain()` 原样进入 `mark_redirect dst`；随仓真实 kangle
  3.5.21.16 会把该值写成不转义的单引号属性，提交
  `https://safe.example/'></mark_redirect></chain><chain action='proxy'>...` 后，
  配置中实际产生独立的 `action='proxy' name='ep-injected'` 与指向
  `127.0.0.1:39090` 的 `mark_multi_server`（真实旧版解析结果：
  `OLD_PROXY_CHAINS=1`、`OLD_MULTI_SERVER=1`），可借节点回源访问回环或内网
  HTTP 服务。现入口拒绝 `redirect` 中的 XML 属性/标记字符与控制字符，危险规则
  不再发起 WHM 写链。真实内核同时确认 `referer` 写入的是 CDATA 而非属性，
  继续由 `Access` 已有的 `]]>` 终止符检查保护，不误伤含单引号的合法正则；
  `path` 仍沿用现有路径白名单，默认防盗链与普通跳转行为不变。行为探针执行真实
  `addPath()`、`Access` 与 `WhmCall`，旧代码 RED：
  `redirect_attribute_injection_forwarded`（`PASS=1329 FAIL=1`）；修复后危险
  跳转零调用，CDATA 攻击仍被拦截，合法正则、跳转和中文/空格路径正常
  （GREEN：`protection_xml all_ok`，`PASS=1330 FAIL=0`）。修复版真实实例中，
  恶意提交前后配置 SHA-256 均为
  `26ba82a2319c36b6db6c91c21123898c2a4caefec61907d9b6271bb815e173dc`，
  注入链为零，合法跳转及带单引号的 referer 均成功写盘
  （`real_kangle_protection all_ok`）。
- 文件权限的路径、HTTP 认证与允许 IP 规则不能再闭合 XML 属性、向 Kangle
  注入代理链。调用链 `webftp.ctl.php::fileaccess()` → `FileAccess::add()` /
  `sync_access()` → `Access::editChain()` 中，`file`、`auth_user` 与 `ip` 原先只经
  `filterParam('param')` 或路径归一化，单引号与尖括号仍可进入 `chain name`、
  `mark_auth require`、`acl_src ip` 以及 `acl_file/acl_dir v`。随仓真实 kangle
  3.5.21.16 隔离实例证实，内核把这些值写进单引号属性时不会转义：提交
  `auth:~eve0'></chain><chain action='proxy'>...` 后，配置中实际出现独立的
  `action='proxy' name='ep-injected'` 与 `mark_multi_server`，可把节点回源指向
  仅回环或内网可达的 HTTP 服务，绕过 CDN 回源与文件管理器的配置写入边界。
  现 `FileAccess` 在入库前拒绝带 XML 属性/标记字符及控制字符的路径和动作；
  认证规则最长 512 字节，但保留 `^()|$`、反斜杠等正则能力，IP 列表逐项复用
  `WhitelistAPI::validateIp()` 校验 IPv4/IPv6/CIDR，最多 100 项；`deny`、`static`
  与普通中文/空格文件名行为不变。`sync_access()` 对站点可写的 `access.xml.db`
  逐行执行同一校验并跳过危险路径，全部非法时失败关闭，防止直接改库或修复前
  残留数据绕过入口。`kangle-test` 直接实例化真实 `FileAccess`、SQLite 权限库、
  `Access` 与 `WhmCall`：旧代码会转发并持久化恶意认证、IP 和文件路径，且渲染
  残留数据（首轮 RED：`auth_attribute_injection_forwarded,
  malicious_action_persisted,ip_attribute_injection_forwarded,legacy_action_rendered`；
  路径扩展 RED：`path_attribute_injection_forwarded,malicious_path_persisted,
  legacy_path_rendered`，均 `PASS=1328 FAIL=1`）。修复后全部零网络调用、零入库、
  零渲染，合法认证正则、双栈 CIDR、锁定、静态规则与中文/空格路径均正常
  （GREEN：`file_access_xml all_ok`，`PASS=1329 FAIL=0`）；修复后的完整链路再对
  真实 Kangle 验证，恶意提交前后配置 SHA-256 不变且合法正则成功写盘
  （`real_kangle_file_access all_ok`）。
- 建站时数据库口令不再复用面板/FTP 口令，消除跨信任域凭据复用。建站链路
  `vhostProduct.lib::create()` → `createMysqlDb()`/`createSqlserverDb()` →
  `MysqlDbProduct::create()` 里，旧实现直接把 `$vhost['passwd']` 拼进
  `CREATE USER ... IDENTIFIED BY`（sqlsrv 分支为 `CREATE LOGIN ... PASSWORD =`）。
  该值在新站创建路径上是用户提交的**明文面板口令**（`addVhost()` 原样塞进
  `$arr` 再交给 `product->sell()`），在 `sync`/编辑路径上则是 `vhs.db` 的
  `passwd` 列——即 `pureftp_auth` 用来比对 FTP 口令的 md5 值。于是：新站建库后
  「数据库口令 == 面板登录口令」，站点应用配置、备份、数据库转储、工单等任一处
  泄露库口令，等于把该站面板账号一并交出；而 `vhs.db` 一旦泄露，`passwd` 列既是
  可离线快速爆破的面板/FTP 哈希，又是可直接登录对应 MySQL 库的口令，且覆盖全部
  站点；sqlsrv 分支还把该值原样拼进 `'...'`，含引号即破坏 SQL 结构。现 mysql 与
  sqlsrv 两个后端在建库时各自生成一次性强随机口令（32 字节 hex）并仅用于本次
  `CREATE USER`/`CREATE LOGIN`，不落库、不与面板口令发生任何关系，站点如需已知
  库口令照常走面板「修改数据库密码」。`kangle-test` 提取真实 `create()` 及
  `quoteStr()`/`quoteIdent()`，用截获 `query()` 的桩类跑建站路径并回读下发的 SQL：
  旧代码把明文面板口令写进 `IDENTIFIED BY`、两次建站口令相同、且口令长度不足
  （RED：`db_cred BAD:plaintext_panel_password_in_sql,weak_generated_password,
  generated_equals_input,password_not_random`，`PASS=1327 FAIL=1`），修复后
  下发口令与传入口令及其 md5 均无关、两次互不相同、长度 ≥24，且
  `GRANT ALL PRIVILEGES ON \`db_demo\`.*` 与内置库拒绝行为保留
  （GREEN：`db_cred all_ok`，`PASS=1328 FAIL=0`）。
- 站点计划任务的「网址」不得再指向非公网地址，封堵 `file://` 任意文件读与
  内网 SSRF。站点端 cron 把用户填写的 `cmd`（模板标注为「网址」）经
  `CronAPI::add()` 入库后，由 `CronAPI::sync()` 拼成 kangle cron XML 的
  `<command>$wget <cmd></command>`，kangle 以节点服务账号拉取并把响应追加到
  站点 `doc_root/logs/cron.log`（站点用户可读）。`cmd` 此前只校验
  `is_scalar`，没有 `shell.ctl.php` / `webapp.ctl.php` 已有的协议与公网主机校
  验：租户填 `file:///etc/shadow` 即可读取节点任意文件，填
  `http://169.254.169.254/latest/meta-data/` 或 `http://127.0.0.1:3312/` 即可
  SSRF 云实例元数据、面板与内部服务，响应落回自己可读的 cron.log，等于把节点
  服务账号的网络与文件读取能力借给普通租户。现 `add()` 入库前用
  `ep_is_public_http_url()`（urlguard，与 shell 在线命令同一白名单口径）校验
  `cmd`，仅允许公网 http(s)，`file://` / `gopher://` 与回环、链路本地、私网、
  云元数据地址一律拒绝；`sync()` 渲染时再兜一层，跳过库中残留的不安全 `cmd`
  行，清除修复上线前已写入的脏数据；合法公网 URL（含站点自身公网地址）照常
  保存。`kangle-test` 执行真实 `CronAPI::add()`→`sync()` 并回读生成的 kangle
  XML：旧代码五个危险 URL 全部入库并渲染进 `<command>` sink、残留脏数据也被
  渲染（RED：
  `cron_cmd_url BAD:file_url_accepted_in_xml,loopback_url_accepted_in_xml,metadata_url_accepted_in_xml,private_ip_url_accepted_in_xml,gopher_url_accepted_in_xml,sync_renders_legacy_bad_cmd`，
  `PASS=1326 FAIL=1`），修复后全部不入库不渲染、合法公网 URL 保留
  （GREEN：`cron_cmd_url all_ok`，`PASS=1327 FAIL=0`）。
- 被管理员「暂停」的站点不再能继续使用面板。管理端暂停只把 `vhost.status`
  置 1 并重载引擎，站点面板的登录校验（`VhostAPI::checkPassword()`）与每次
  请求的角色校验（`needRole('vhost')`）都完全不看该状态：被暂停的租户仍可
  重新登录，继续改面板/FTP 密码、绑定域名、上传或删除站点文件，并经
  `vhost/?c=index&a=dbadmin` 的 phpMyAdmin 单点登录用 root 授权导出数据库，
  「暂停」这一滥用处置措施在管理面形同虚设。现登录入口对被暂停站点直接
  拒绝，`needRole('vhost')` 在每次站点请求时直接查库（不能用 `ep_vhost_user()`
  的登录时会话副本，否则站点在登录后被暂停仍会放行），站点被暂停或删除即
  `unregisterRole('vhost')` 并跳回登录页；管理员会话（含模拟登录）不受限，
  便于运维处理被暂停站点。超流量、数据库超限（status=2/3）保留面板内自助
  恢复入口，不在此拦截。`kangle-test` 执行真实 `checkPassword()` 与
  `needRole()`，覆盖正常登录/会话、暂停登录、暂停后既有会话、已删除站点
  会话、status=3 自助恢复与管理员模拟登录六种场景：修复前暂停站点可登录、
  既有会话与已删除站点会话均存活（RED：
  `vhost_suspend BAD:suspended_login_allowed,suspended_session_alive,deleted_session_alive`），
  修复后全部按预期（GREEN：`vhost_suspend all_ok`）。
- 普通站点用户不能再借站点端 SSO 签名预言机提权为管理员。`vhost` 的
  `SessionControl::sso()` 会为调用方提交的 `r` 签发交接签名，旧实现是
  `md5(name . r . skey)`；而 admin/vhost 登录校验的是
  `md5(r . name . sess_key . skey)`，两者共用同一个全局 `skey`，且 `r`
  完全由请求方控制。未登录即可访问的 `admin/?c=sso&a=hello` 会把
  `sess_key_admin` 写进当前会话并回显在 Location 里；站点用户把它当作 `r`
  交给站点端 SSO 签发，就能得到与 admin 登录完全相同的 md5 串，再以
  `name` 空值调用 `admin/?c=sso&a=login&r=<站点名>` 即触发
  `registerRole('admin', 'admin')`，从普通租户直接接管整台面板。现站点端
  交接签名改为 `ep_sso_sign('vhost-out', ...)`：在 HMAC-SHA256 输入中固定
  用途标识与每个字段的长度前缀，站点端签出的值在密码学上不可能被 admin
  登录校验接受；admin/vhost 登录校验保持原协议，外部系统按旧 md5 签发的
  管理员 SSO 仍可用。消费站点端交接签名的外部系统需按 `ep_sso_sign()`
  同步升级。`kangle-test` 执行真实 `SessionControl::sso()` 与
  `SsoControl::login()`：旧代码攻击成功且签名为 32 位 md5（RED：
  `sso_oracle BAD:sso_admin_oracle_login,vhost_out_not_hmac siglen=32`，
  `PASS=1324 FAIL=1`），修复后攻击被拒、合法管理员 SSO 正常、签名为 64 位
  HMAC（GREEN：`sso_oracle all_ok siglen=64`，`PASS=1325 FAIL=0`）。
- 普通租户不能再抢占他人父域名的泛解析。节点设置「允许泛绑定域名」打开后，
  `domain.ctl.php::add()` 对 `*.victim.com` 只做完整名比对：`findDomain()` 能查出
  同名泛绑定是否被占，却查不出 `victim.com` 归谁，任一租户都能把 `*.victim.com`
  绑到自己的站点。绑定成功后引擎按 Host 把受害者所有未显式绑定的子域
  （www/api/mail…）路由到攻击者站点，可窃取 `Domain=.victim.com` 的子域 Cookie、
  架设钓鱼页，并为这些子域申请 ACME HTTP-01 证书；同类问题还存在于只查最左一段
  父域的旧逻辑——他人持有 `*.victim.com` 时，绑定 `a.b.victim.com` 仍会落进对方
  泛解析。现普通租户的泛域名必须先由自己绑定主域名（管理员保留跨域泛绑定），
  多级子域则逐级上溯检查每一层父域泛绑定，冲突仍走统一授权释放入口。
  `kangle-test` 执行真实 `DomainControl::add()` 并记录配置写入：旧代码放行抢占
  与深层劫持（RED：`wildcard_apex_hijack`、`deep_subdomain_hijack`，
  `PASS=1323 FAIL=1`），修复后两个攻击用例零写入，先绑主域再开泛解析、普通多级
  子域与管理员对照均正常（GREEN：`PASS=1324 FAIL=0`）。
- 默认不再信任访客提交的 `X-Real-Ip`。全局 `BEGIN` 链原有的
  `mark_replace_ip` 会把该头原样写入 `REMOTE_ADDR`，而管理端、站点端与 DA API
  的登录防爆破正按 `REMOTE_ADDR` 分桶：攻击者每次请求换一个伪造 IP，就能获得
  全新的 15 次失败额度，绕过 5 分钟锁定；同一伪造还可影响 IP 封禁与审计日志。
  现删除全局替换规则，`REMOTE_ADDR` 始终来自真实连接；确有 CDN/反代需求的站点
  仍可在自己的 vhost 范围显式开启真实 IP 还原，不再默认影响面板和其他站点。
  `kangle-test` 执行真实 `login_guard` 计数并联动解析全局链：旧配置 RED
  （`x_real_ip_bypass`，`PASS=1322 FAIL=1`），修复后同一来源持续锁定、站点级
  功能保留（GREEN：`PASS=1323 FAIL=0`）；真实容器冒烟增加独立 PHP 回显探针，
  要求携带伪造 `X-Real-Ip` 前后的 `REMOTE_ADDR` 完全一致。
- 站点私钥不再能经 HTTP 直接下载。引擎全局访问表的私钥拒绝规则只匹配
  `ssl.key`，但「单域名证书」把私钥写成 `<绑定域名>.key`，与默认文件名完全不同；
  该文件同样落在站点 `doc_root` 下，任意未登录访客请求
  `https://站点/example.com.key` 就能拿到私钥，进而冒充站点、解密或中间人
  攻击该域名流量；租户自己放在站点里的其他 `*.key` 密钥文件同样暴露。现规则
  改为 `path='/.*[.]key$'`（`nc='1'`），拒绝一切 `*.key` 路径，普通静态资源、
  `.crt` 公钥证书与 `file.key.txt` 不受影响。`kangle-test` 直接解析配置中
  `deny` 链的 `acl_reg_path` 并对真实 URL 路径执行 PCRE 匹配：旧规则 RED
  （`leak:/example.com.key`、`leak:/WWW.Example.COM.KEY`、`leak:/a/b/c.key`），
  修复后 GREEN（`PASS=1321 FAIL=0`）；真实容器冒烟在面板 docroot 放入
  `ssl.key` 与 `ep_probe_private.key` 探针，验证两者及追加查询串的请求都返回
  403，公共 JS 仍为 200。
- 引擎 root 管理口不再对公网开放。`:3311` 是 Kangle 管理接口，可修改全局配置、
  执行内核命令，且只走明文 HTTP；此前三处叠加把它变成互联网可达：主编排
  `3311:3311` 发布到所有网卡、安装脚本无条件 `ufw/firewalld` 放行 3311、
  管理员改口令时 `NodesAPI::changeAdminInfo()` 硬编码 `admin_ips='*'`。
  攻击者只需访问 `http://节点:3311/` 即可对 root 接口做口令爆破或明文嗅探，
  得手后接管整台节点及全部站点数据。现主编排改为
  `127.0.0.1:3311:3311`，full 模式防火墙只放行 80/443/3312，改口令时固定
  下发 `admin_ips=127.0.0.1`（面板与内核同机，回环即可）；CDN 节点仍需被
  主控访问，故仅在 `mode=cdn` 时保留 3311 放行。安装脚本的「强口令生效」
  探测同步改为进容器从 `127.0.0.1` 发起，避免主机端口映射被内核视为网关
  地址而产生假告警。`kangle-test` 直接执行真实
  `changeAdminInfo()` → `WhmCall` 记录最终表单，并断言编排绑定、防火墙分支
  与探测位置：旧代码 RED（`admin_ips_wildcard:*`、`3311:3311`、无条件放行
  3311），修复后 GREEN（`PASS=1320 FAIL=0`），口令与用户名参数保持不变。
  真实容器冒烟同时加入运行时断言：容器存活期间读取 `docker port nextpanel 3311`，
  任何一条映射不是 `127.0.0.1:*` 即判失败，证明发布规则真的只落在宿主回环，
  而不是仅写在编排文本里。
- 普通租户不能再改写整台节点共享的 HSTS 策略。站点端 `setHsts()` 与
  `setDomainHsts()` 原均经 `HstsAPI::toggle()` 使用 `Access(null, 'response')`，
  请求不带 `vh`，因此“全站开关”实际增删的是 root 所有、全节点生效的
  `config.xml` response BEGIN 链：任一租户可给所有站点强制最长两年的
  `includeSubDomains; preload` HSTS（令只提供 HTTP 的站点及其子域无法访问），
  也可删除管理员配置的全局 HSTS。现 `makeAccess()` 对普通租户固定使用当前
  `vhost`，读写删都限定在该站点的 `vhost.access`；admin（含模拟登录）仍可使用
  节点全局链，合法 max-age 与单域名配置保持不变。`kangle-test` 直接执行真实
  `HstsAPI::toggle()` → `Access::addChain()` → `WhmCall` 并记录最终表单：旧代码
  两种租户入口均缺少 `vh`（RED：`PASS=1315 FAIL=1`），修复后均绑定当前站点，
  头值与 admin 全局对照组正常（GREEN：`PASS=1316 FAIL=0`）。
- 普通租户不能再通过 Access 文本模型闭合 CDATA、向 root 读取的站点配置注入
  代理链。`banip.addBanurl()` 的 `url` 原样进入 `acl_url`，`WhmCall` 的 URL 编码
  只保护表单传输；kangle 解码后会把该值直接写入 `access.xml` 的 CDATA，提交
  `]]>` 即可闭合文本并新增任意 `<chain>` / `<mark_*>`。真实 kangle 3.5.21 隔离
  实例已验证：重载后注入的 `action='proxy'` 与 `mark_multi_server` 成为独立链，
  经租户域名请求可回读仅监听 `127.0.0.1` 的 HTTP 秘密，绕过文件管理器对
  `access.xml` 的写入禁令及 CDN 回源内网限制。现 `Access::replaceChain()` 在
  add/edit 写链前递归拒绝无法安全表示的 CDATA 终止符，覆盖所有租户 Access 模型；
  普通 URL、防 CC 合法 HTML 不变。`kangle-test` 执行真实
  `BanipControl::addBanurl()` → `Access::addChain()` → `WhmCall`：旧代码仍转发
  恶意模型（RED：`PASS=1314 FAIL=1`），修复后网络调用前拒绝且对照组正常
  （GREEN：`PASS=1315 FAIL=0`）；修复后的真实 Access 对隔离 kangle 亦返回拒绝。
- 普通 CDN 租户不能再把回源地址指向节点内网。域名绑定的 `subdir` 原先既接受
  `127.0.0.1`、`169.254.169.254` 等私网 IP，又把带 `http://`、`https://` 或
  `server://` 的伪造输入当作已格式化回源串跳过 IP 校验；该值写入 `vhost_info`
  后会触发 `reload_vh` 并随 CDN 同步传播，使 kangle 以节点网络身份回源内网服务。
  现普通租户只能按界面契约提交公网 `IP[:端口]`，完整回源串一律拒绝，IP 还必须通过
  `ep_ip_is_public()` 的私网/保留网段检查；管理员显式配置私有回源的能力保持不变。
  `kangle-test` 直接执行真实 `DomainControl::add()` 并捕获配置写入：旧代码四种内网
  输入均成功落库（RED：`PASS=1313 FAIL=1`），修复后全部在写入前拒绝，公网 IP 与
  管理员对照组正常（GREEN：`PASS=1314 FAIL=0`）。
- 管理员“模拟登录站点”不再接受 GET 改写会话角色。`vhost.impLogin()` 直接调用
  `registerRole('vhost', $name)`，而中央 CSRF 守卫只检查写方法请求；虽然 Cookie 已设
  `SameSite=Strict`，同站跨源请求不受该属性隔离——租户站点与面板位于同一可注册
  域名下时，恶意页面仍可借管理员浏览器切换其站点身份。现控制器首先强制 POST，
  由既有中央守卫继续校验 CSRF token；网站列表、站点详情与流量排名三个入口全部
  改走 `epPost`，不再保留任何 GET 模拟登录链接。`kangle-test` 直接执行真实控制器
  方法与基类守卫：旧代码在 GET 下实际写入角色且三个入口均为 GET（RED：
  `PASS=1311 FAIL=2`），修复后 GET 在授权前被拒绝、POST 正常模拟登录且三个入口
  均携带 CSRF（GREEN：`PASS=1313 FAIL=0`）。
- 站点远程下载的 URL 与文件名不能再注入节点 shell 命令。此前 `shell.ctl.php`
  只用 `FILTER_VALIDATE_URL` 与公网地址检查验证 URL，这两类检查都会放行 `;`、`>`、
  `$()` 等 shell 语法，文件名也只检查路径分隔符；`shell.whm` 又把两个值不加引号
  替换进 `runas=user` 的 `wget` 命令，站点用户因此可借远程下载在节点站点账号下
  执行额外命令。现节点模板将 URL 与完整落盘路径分别置于单引号内，面板拒绝唯一
  能跳出该边界的单引号 URL，文件名复用 `dir` 路径白名单剔除 shell 元字符；正常
  多参数查询串仍作为单个 argv 传给 `wget`，上一轮 `--max-redirect=0` 防 SSRF 不变。
  `kangle-test` 新增真实控制器 + XML 命令行为探针，修复前 URL 与文件名均可注入
  并创建攻击标记文件（RED：`PASS=1310 FAIL=1`），修复后三种攻击路径全部封堵、
  正常下载参数保持不变（GREEN：`PASS=1311 FAIL=0`）；静态冒烟门禁同步覆盖命令形态。
- 站点远程下载不再跟随 HTTP 重定向，封堵“公网首跳、内网落点”的 SSRF 回读。
  `shell.ctl.php` 的 `ep_is_public_http_url()` 只校验用户提交的首个 URL，而节点
  `shell.whm` 原来直接执行默认会跟随 30x 的 `wget`：站点用户可提交一个公网
  地址，让它 302 到 `127.0.0.1`、内网服务或云元数据地址，响应随后写入站点目录，
  再经网页 FTP 下载，形成带响应回读的 SSRF。现仅在站点 `wget` 命令固定加入
  `--max-redirect=0`，任何重定向都直接失败，普通无跳转下载保持不变；管理员
  专用 `system_wget` 不受影响。`kangle-test` 新增真实命令探针：从 XML 提取节点
  命令并用本地双 HTTP 服务模拟公网源站跳转内网，修复前内部端点被请求且秘密
  落盘（RED），修复后内部端点零请求、直连文件仍完整下载（GREEN）；`smoke.sh`
  同步增加节点命令静态门禁。
- 站点用户修改面板/FTP 密码与数据库密码前必须验证当前登录密码。管理员改密
  早已强制 `oldpasswd`，站点侧却只要会话有效即可直接改密：会话被 XSS、共享
  电脑或劫持利用时，攻击者能把临时访问立刻变成长期凭据（面板密码同时是 FTP
  密码）。`vhost/control/session.ctl.php` 新增 `requireCurrentPassword()`，
  两个改密入口统一调用；旧口令校验走 `checkPassword`，失败计入
  `ep_login_guard` 登录节流，避免改密接口被当成在线爆破旧口令的 oracle。
  改密表单同步增加「当前登录密码」输入框，JS 以 POST 一并提交 `oldpasswd`。
  `kangle-test` 新增行为探针：提取真实控制器方法，覆盖缺旧密码、旧密码错误、
  旧密码正确、新密码过短等七种场景，修复前可直接改密（RED），修复后只有
  旧密码正确且新密码合法才允许（GREEN）。
- 站点可写的 `.user.ini` 不能再关掉 PHP 请求级隔离。隔离依赖
  `auto_prepend_file` 注入脚本（php-fpm 的 `np-isolate.php` 在此收紧
  `open_basedir`），而 `auto_prepend_file` 属于 `PHP_INI_PERDIR`，站点用户
  在自己目录上传一行 `auto_prepend_file=` 的 `.user.ini` 即可让隔离脚本整段
  不执行——共享 phpXX 容器下 `open_basedir` 完全不设置，跨站读写重新打开。
  现把 `user_ini.filename` 纳入面板托管键：per-site ini 生成时无条件写入
  空值并剥离用户伪造的同名行（`framework/lib/phpini.lib.php`，覆盖建站、
  版本切换与 phpset 三条路径）；`php-fpm/90-np-opt.sh` 无论其它开关是否
  开启都恒定禁用；内置 php74 的 `php-templete.ini` 同步取消注释改为禁用。
  `kangle-test` 新增探针：用真实 `php-cgi` 请求复现站点 `.user.ini` 顶掉
  `auto_prepend_file`，修复前读到站点外文件（LEAK）、修复后隔离生效
  （BLOCKED），并断言伪造的 `user_ini.filename` 会被剥离。`platform-test`
  的旧门禁同步改为「可选开关全关时仍保留 .user.ini 禁令、且不残留其它指令」。
- 域名绑定不再把“对方账号已暂停”当作普通站点用户可强制解绑的授权。旧逻辑在
  精确域名与泛域名冲突时，只要对方 `status=1`，当前站点用户即可调用 `delInfo`
  删除他人绑定并随即接管域名；账号暂停并不代表域名所有权转移。现统一收敛到
  `releaseForeignDomain()`：普通站点用户一律不得释放他人域名，管理员也只能释放
  已暂停账号的占用，正常账号、站点查询失败或删除失败均拒绝继续绑定；精确域名与
  泛域名分别传入实际冲突目标，不再保留绕开授权的直接删除分支。`kangle-test`
  提取真实方法覆盖普通用户、管理员、暂停/正常/查询失败、删除失败及同站点更新，
  并同步更新两条写死旧实现的安全门禁。
- 站点面板清理缓存不再接受任意 URL。`cacheclean` 把用户提交的 `url` 原样转给
  kangle `core.whm clean_cache`，并在多节点部署时用 `cdnPrimary::daemon_sync('~'.$url)`
  广播到全部 CDN 节点，`VhostAPI::cleanCache()` 虽然收到了 `$vh` 却完全没有使用——
  任一站点用户都能清掉其它站点的缓存（配合回源放大做拒绝服务，或在缓存穿透窗口做
  投毒）。现新增 `cleanCacheUrlAllowed($url, $vh)`：先剥离 `~` 前缀，按带协议或裸
  `host/path` 两种写法取 host，只放行该站点已绑定域名（含 `*.domain` 通配）；
  `evildemo.com`、`demo.com.evil.com`、`demo.com@evil.com`、空值、含空白/控制字符
  一律拒绝，查不到域名记录时也拒绝（fail-closed）；`vh` 为空表示节点侧内部调用，
  由已验签通道负责，保持原行为。校验发生在转发之前，失败直接返回 false。
  `kangle-test` 提取真实方法执行 13 种输入（含 4 种伪装与无域名站点），并断言
  校验位置在 `addParam('url')` 之前。
- 一键建站的应用商店元数据与安装包强制走 HTTPS。`WebappAPI::getInfo()` 固定请求
  `http://webapp.kanglesoft.com`，而返回的 `url` 与 `md5` 决定节点下载哪个包、用
  哪个摘要校验——中间人可同时替换两者，节点拿被篡改的摘要校验被篡改的包，等于没有
  校验；商店跳转页同样用 `http://` 拼接。现新增 `ep_webapp_store_host()` 把配置
  `webapp_url` 归一化为纯 `host[:port]`（带协议/路径/用户信息一律判非法，不退回
  明文），元数据与商店页统一用 `https://` 拼接；新增 `ep_is_public_https_url()`，
  节点下载地址除公网判定外还必须是 https。`$ret['install']` 也按当前请求协议生成。
  `kangle-test` 用 stream wrapper 拦截真实请求，验证默认与自定义镜像都走
  `https://`、配置成 `http://` 时在发起请求前拒绝，并覆盖 https 地址校验的
  五种输入；旧门禁同步改为断言安装入口使用 https 校验。
- 主节点拉取辅节点 `list_vh` 的结果不再只凭一个公开注释标记就落成配置。该响应会被
  原样写成 `safe_dir/vh.d/<host>.xml` 交给 kangle 加载，旧实现对 `$msg` 只检查是否
  含 `<!--configfileisok-->`，标记可被任何中间人（默认明文 HTTP）或被控辅节点原样
  附带，于是任意 `<vh>` 都能写进主节点配置——例如 `doc_root="/"` 让内核把主节点文件
  系统当作站点根对外提供、或把域名指到第三方后端。现新增
  `validateListVhResponse()`：拒绝 DOCTYPE/ENTITY，要求根为 `<vhs>`、子元素仅
  `<vh>`、属性仅 `name/doc_root/status/inherit`，`doc_root` 必须是站点目录下的相对
  子目录、`status` 取 0/1、`inherit` 取 off/on，`<host>` 只允许 `dir` 且必须是
  http(s) URL；结构不符整份丢弃，旧配置文件保留。`kangle-test` 用 python3 起本地
  HTTP 服务分别下发恶意与合法响应，验证恶意载荷不再落盘、合法列表仍能同步。
- HTTPS 健康探测恢复证书与主机名校验。curl 分支固定 `CURLOPT_SSL_VERIFYPEER=false`、
  `CURLOPT_SSL_VERIFYHOST=0`，stream 分支同样 `verify_peer=false`，等于让任何能插入
  流量的位置（DNS 污染、代理劫持、错误回源）用自签证书冒充被探测站点并返回 200，
  把宕机报成健康。现两个分支一律校验证书与主机名，目标证书有问题按探测失败处理，
  并在原因里保留 `certificate`/`ssl` 字样便于定位；不提供降级开关。`kangle-test`
  用 python3 起一个自签证书 HTTPS 服务做真实探测：旧实现判定健康（RED），修复后
  判定失败，同时校验明文 HTTP 探测未被误伤。
- `vhs.db` 的 WAL/SHM 边车文件与主库一同收紧为 0600。数据库开启 WAL 后，新写入
  先落到 `vhs.db-wal`，其中同样有口令哈希、站点与远程备份凭据；边车文件由 SQLite
  按 umask 创建为 0644，而旧代码只对主库 `@chmod(..., 0600)`，在 0755 的 `etc/`
  目录下等于把这些秘密暴露给同机其他站点用户。现新增 `ep_sqlite_protect_files()`，
  对主库、`-wal`、`-shm` 逐一收紧并回读校验；连接时与
  `PRAGMA journal_mode = WAL` 之后各调用一次。`kangle-test` 用真实函数验证三个
  文件都变为 0600，且无 WAL 时也不影响主库；旧门禁同步改为断言委托该函数。
- 站点 SSL 证书与私钥的文件名新增单层白名单校验。`vhost/control/ssl.ctl.php`
  的两处动作把 `$user['certificate']` / `$user['certificate_key']` 与
  `$info['name']` 直接拼进 `doc_root` 后 `unlink`/`rename`/写入：vhost 表历史脏
  数据带 `../` 时，会以站点身份删改站点目录之外的文件，甚至用上传的私钥覆盖其他
  路径。现新增 `ep_cert_filename_valid()`（拒绝空值、前导点、空白/控制字符、引号、
  反斜杠、斜杠、分号与 `..`，长度 ≤128），两处动作都在 `change_to_user` 与拼路径
  之前校验，非法即拒绝操作。`kangle-test` 用真实函数验证合法/非法文件名，并断言
  校验发生在 `change_to_user` 之前。
- DNS 域名在 `BindAPI` 底层统一校验后才拼接 zone 路径。`domainAdd()` / `domainDel()`
  原先直接用 `$domain` 调 `getHashDir()` 并 `mkdir`/`unlink`：管理端重建、定时任务
  等绕过 `DomainAPI` 的调用方传入 `../` 时，可在 zone 目录之外递归建目录，
  `domainDel` 的 `unlink` 更会删掉任意文件。现三个入口统一委托 `validDomain()`
  （拒绝空白/控制字符/引号/反斜杠/斜杠/分号与 `..`），非法域名在建目录与删除之前
  即失败。`kangle-test` 用真实 `validDomain()` 验证合法域名/通配符/IDN 通过、十种
  非法输入被拒，并断言校验位于 `mkdir`/`unlink` 之前。
- 健康探测的互斥锁从 `/tmp` 移到 root 拥有的 `/vhs/kangle/var/log/healthprobe.lock`，
  并在获取失败时失败关闭。`/tmp` 世界可写：本地用户可预置同名锁文件并长期持有
  `flock`，让每分钟一次的探测永久返回 `skipped`（监控静默失效）；原实现 `fopen`
  失败时仍继续执行，还会造成并发探测。现新增 `acquireRunLock()`：目录按 0755
  创建、锁文件收紧为 0600、`flock` 非阻塞抢锁，任一步失败返回 false，`run()` 直接
  返回 `skipped: lock unavailable...`。`kangle-test` 用真实方法验证正常加锁、
  二次抢锁失败、不可创建目录时失败关闭，并断言锁路径已移出 `/tmp`。
- 每小时远程备份的 root cron 不再把输出重定向到 `/tmp`。`install_cron()` 生成的
  行是 `... >> /tmp/ep_backup_remote.log 2>&1`，而 `/tmp` 世界可写：任何本地用户
  都能预置同名符号链接（如指向 `/root/.ssh/authorized_keys`），cron 以 root 执行
  追加时跟随链接，等于本地提权。现新增 `cronLogPath()`，只接受「目录存在、可写
  且非世界可写」的路径（优先 `/var/log`，退回面板 `log/`），并跳过已存在的符号
  链接；取不到安全路径时不写重定向，备份本身照常执行。`kangle-test` 提取真实
  `cronLogPath()` 校验返回值，并断言 `install_cron()` 已接入且不再出现 `/tmp/`。
- 外部 DNS 同步的线路（view）数据改为先整体校验再入库。外部同步走明文 HTTP，
  原实现直接 `viewsDel()` 后逐条 `viewsAdd()`，且忽略写库结果：一条非法 `name`
  或 `key` 就会落库并让 `bindInit` 永久失败（线路名会进入 named.conf、TSIG key
  名与 zone 文件路径），一次写库异常则会把本机全部 DNS 线路清空。现新增
  `ep_dns_view_name_valid()`（`^[A-Za-z0-9_]{1,64}$`）与 `ep_dns_view_key_valid()`
  （16-512 位 Base64），`DnsSyncAPI::syncViewAndIp()` 与 `api/control/dns.ctl.php::`
  `sync_init()` 均先遍历校验全部线路，任一非法即整体拒绝且不再删除旧线路；写库
  失败也从静默 200 改为 500。管理端表单、`bind` 的 zone 与 named.conf 渲染、同步
  入口统一复用这两个函数，删除三处重复正则。`kangle-test` 用真实
  `filterSyncViews()` 验证合法列表通过、非法 name/key/非数组整体拒绝，并断言校验
  发生在 `viewsDel` 与 `viewsAdd` 之前。
- DNS 服务器 NS 与辅服务器地址新增白名单校验，封堵 zone / named.conf 注入。
  `serverAdd`、`slaveAdd` 等入口此前只要求 `ns` 以 `.` 结尾，`ns1.evil.\n@ IN A
  203.0.113.9;x.` 这类值末尾仍是点，会原样进入 zone 文件并新增任意记录，且能通过
  `named-checkzone`；辅服务器地址则会拼进 named.conf 的 `server <addr>` 指令，换行
  可直接闭合语句注入配置段。现新增共享校验函数 `ep_dns_hostname_valid()`（标准
  域名标签，拒绝空白/控制字符/引号/分号/斜杠与空标签）和 `ep_dns_address_valid()`
  （IPv4/IPv6 或合法主机名），并在 `servers.ctl.php`、`slave.ctl.php` 的增改入口、
  `ServerAPI::serverUpdate`、`SlaveAPI::slaveUpdate` 以及 `BindAPI::domainWriteConf`
  / `writeDomainConfig` 渲染落点统一调用；渲染阶段发现历史脏数据直接失败关闭，
  不再把可疑值写进配置文件。`kangle-test` 用真实 `domainWriteConf()` 验证恶意 ns
  不落盘、正常 ns 仍可写入，并断言所有写入与渲染路径复用同一组校验函数。
- DNS 域名的默认管理口令与 salt 改用 CSPRNG 生成。`api/control/dns.ctl.php::get_salt()`
  原先用 `rand()` 逐个取字符，而该函数的输出会作为新域名的默认管理口令（`get_salt(6)`）
  与 salt（`get_salt()`）直接下发。`rand()` 是可预测的进程级伪随机序列，`srand()`
  固定种子即可完整复现，掌握种子的一方能够推算客户的默认 DNS 管理口令。现改用
  PHP 7.0+ 内置的 `random_int()`（密码学安全随机源），不保留 `rand()` 回退——
  凭据不允许降级为可预测实现。`kangle-test` 新增行为探针：提取真实 `get_salt()`
  方法体验证长度与字符集，并在固定 `srand()` 种子后连续调用，断言两次输出不得相同；
  同时把原来「断言仍使用 `rand(0, $str_len - 1)`」的旧门禁更新为「必须使用
  `random_int` 且不残留 `rand(0, $str_len` 调用」。
- 设置表单不再回显存储的凭据明文。备份设置页（FTP 密码、加密密码）、远程备份页
  （SFTP / WebDAV / S3 密码、S3 AccessKey / SecretKey、只读 FTP 密码）与节点编辑页
  （MySQL 密码）共 8 处 `value=` 原先直接输出 `{{$setting.x|escape}}`，任何能查看
  页面源码的人都能读到明文。现统一改为 `value=""` 加占位提示「已保存（留空表示不修改）」，
  并在三个控制器里实现 preserve-on-empty：留空提交时沿用库中旧值，避免偶发保存清空凭据。
  `backupremote` 的回填放在 `validateType()` 之前，否则编辑已有 sftp/s3 配置会误报必填；
  `backup` 的测试连接与 `backupremote` 的 `testRemote` 在表单留空时回退用已保存值，
  保证「保存后复测」按钮仍可用。新增 `ui-test` 门禁扫描所有模板的 `value=` /
  `<textarea>` 不得出现密文变量，以及 `kangle-test` 门禁校验三个控制器存在
  preserve-on-empty 标记。
- 封堵 inline `<script>` 块内的不安全输出（脚本上下文 XSS）。`ui-test` 既有的
  模板转义门禁只扫 HTML 正文，并显式跳过 `<script>` 块——但脚本块里裸输出
  `{{$x}}` 或 HTML 转义 `|escape` 仍然危险：HTML 实体在 `<script>` 里不会被解码，
  数据里一旦出现引号或 `</script>` 就能闭合字符串或提前结束脚本块。本轮把 9 个
  模板共 20 处内联输出全部改为 JS 安全修饰器：数值/值字面量用 `ep_json_for_script`
  （HEX 编码 `<>&'"`，无法跳出脚本上下文），JS 源码片段（流量图的数组/对象字面量、
  地区树 JSON）用 `ep_js_source`（重写 `</` → `<\/`），字符串用 `escape:'javascript'`
  （Smarty 内建，同样重写 `</` 并转义引号/反斜杠/换行）。`kfinfo` 的提示消息与
  `slave` 的服务器名仍保留 `|escape`，因为它们最终写进 `innerHTML` / HTML 属性，
  HTML 转义在那里才是正确选择。新增 `ui-test` 门禁（2.25）扫描所有内联 `<script>`
  块：输出必须经上述四种修饰器之一，纯算术/常量放行，含 HTML 汇点的块豁免 `|escape`，
  防止后续再有人把 `{{$name}}` 裸拼进脚本。
- CSP 在 `frame-ancestors 'self'` 之外补三条纵深指令：`object-src 'none'`、
  `base-uri 'self'`、`form-action 'self'`。原 CSP 只防点击劫持，一旦攻击者注入
  HTML 仍缺少兜底。新增指令在「即便 HTML 被注入」时也能阻断：注入的
  `<object>/<embed>` 插件不加载、`<base href=外站>` 失效使相对 URL 不被劫持、
  `<form action=外站>` 无法把数据提交出本 origin。三条均不触碰内联脚本/样式
  （面板大量内联 `<script>`，限死 script-src 会整站失效）；已核实面板所有表单
  同站提交、无 `<base>`/`<object>`/`<iframe>`，故不影响现有功能。`kangle-test`
  新增三条指令的静态断言，`smoke.sh` 容器实测同步校验响应头真实携带这三条。
- 用户侧文件名清洗剔除全部控制字符。`safeName()` 原实现只删 NUL，`\r`、`\n`、
  ESC 与 DEL 会进入真实文件名：换行能把一条审计记录拆成两行，ESC 可在终端与
  `7z` 列表中伪造内容，DEL 在部分文件系统上非法。现统一剔除 `\x00-\x1F` 与
  `\x7F`，清洗后为空（例如名字只有换行）则拒绝；`a..b`、`...` 等合法名不受影响，
  穿越段仍按整段判定。`kangle-test` 提取真实方法验证九种输入。
- phpMyAdmin SSO 令牌绑定客户端地址，堵住跨主机重放。令牌以 HttpOnly Cookie
  下发，本身就是换数据库登录的凭据；旧格式只有 `db` 与过期时间，任何拿到它
  的一方（访问日志、浏览历史、Referer 外泄）在 120 秒 TTL 内都能在别的机器上
  完成登录。现令牌载荷增加 `REMOTE_ADDR`（不信任可伪造的 `X-Forwarded-For`），
  校验时要求与当前请求地址一致，token 段数同步收紧为 3 个点。同一浏览器刷新
  不受影响。`kangle-test` 用真实签发/校验函数验证「同 IP 通过、换 IP 拒绝、
  跨库拒绝」。旧格式令牌在 TTL 内自然过期，不做兼容。
- admin / vhost 的 SSO 交接入口不再各自维护「只比主机名」的跳转校验。两端
  `_safeSsoRedirect()` 是共享函数收紧前的副本，只要 `sso_allowed_hosts` 配的是
  裸主机名，同机的其他端口（`https://panel:8443/`）和 HTTPS 页面里的明文地址
  都会被放行，而该地址随后会拼上 `md5(r.name.sess_key.skey)` 登录签名。现两端
  一律委托 `ep_sso_safe_redirect()`，只保留唯一实现；旧的静态门禁同步改为
  「委托调用 + 共享函数仍拒绝 `//host` / 反斜杠」，`kangle-test` 新增真实方法
  探针，按六种目标分别校验两端返回值。
- 带签名的 SSO 跳转目标改为同源严格匹配。`ep_sso_safe_redirect()` 旧实现只比对
  主机名：`https://panel.local:8443/` 这类同机的其他服务、以及 HTTPS 页面里
  `http://` 的明文地址都会通过，而该地址后续会拼上 `md5(name.r.skey)` 登录签名，
  等于把一次登录交给同机服务或明文链路。现改为：绝对地址必须与当前请求
  scheme + host + port 全等；`sso_allowed_hosts` 中的裸主机名仅放行默认端口，
  `host:port` 写法要求端口一致；HTTPS 页面拒绝一切 `http://` 目标；协议相对地址
  继承当前协议。`kangle-test` 提取真实函数执行六种目标验证收紧结果。
- 备份互斥锁改为失败关闭。旧 `acquireLock()` 在 `flock` 不可用、锁目录创建失败、
  锁文件打不开或抢锁失败时一律返回 `true`，并注释为“宁可少一层保护”——而两个
  备份进程同时写同一 `filesavedir`、互相 purge binlog 会直接产出损坏的备份包，
  损坏包又会被当成可恢复数据，代价是数据丢失。现改为：上述任一分支返回 `false`，
  本轮跳过并输出“互斥不可用或已有实例在跑”，抢锁失败时显式 `fclose`，锁目录按
  `0700` 创建。`kangle-test` 提取真实方法体到探针类中执行，验证正常可加锁、
  已持锁时拒绝、锁目录不可用时拒绝。
- 备份恢复解压前新增归档条目校验，封堵 zip-slip 与软链逃逸。恢复流程以 root
  把 `etc.7z.001`、站点 `*.web.7z.001`、`mysql.sql.7z.001` 解到 kangle 配置目录、
  站点根与备份目录，但旧实现直接 `exec` 7z，7z 本身不限制条目路径：归档里一条
  `../../etc/...`、绝对路径、盘符路径或 `l` 模式软链条目即可把文件写到目标目录
  之外。现新增 `ep_archive_list_safe()`，用 `7z l -slt` 先解析条目清单，拒绝
  越界/盘符/软链条目，解析失败或文件不可读同样按不安全处理；`RestoreAPI` 在
  三处解压入口统一调用 `assertArchiveSafe()`，被拒归档按恢复失败处理并清理下载
  分卷。`kangle-test` 用真实 7z 构造正常包、`../` 穿越包、软链包与缺失包验证
  守卫行为。
- phpMyAdmin 的 `blowfish_secret` 不再回退到公开固定值或可预测随机数。旧配置在
  密钥文件不可写时使用仓库公开常量，`random_bytes` 不可用时退化为
  `md5(uniqid)`，使加密 MySQL 凭据 Cookie 的密钥失去实例唯一性；密钥写入也未
  校验长度和最终权限。现仅接受 `random_bytes` 生成的 32 字节密钥，已有文件必须
  能收紧为 0600，新文件使用 `LOCK_EX` 完整写入并确认 `chmod`；生成、写入或权限
  失败均返回 500 而不是弱密钥降级。`kangle-test` 新增弱回退门禁，`smoke.sh`
  通过 3313 实际加载 phpMyAdmin 验证正常部署不受影响。
- 3312 面板文档根内的敏感静态文件不再允许匿名下载。`_webftp` 直接以
  `nodewww/webftp` 为文档根，`admin/control/upgrade.sql`、`kangle.sql` 等文件
  不经过 PHP 鉴权即可按路径请求，泄露 `skey/password/token` 等表结构；`access.xml`
  与其他 XML、日志、备份配置也属于非公开资源。现于全局请求链增加仅匹配 3312 的
  `sql|xml|log|bak|old|orig|inc` 拒绝规则，PHP 与引擎磁盘读取不受影响。
  `platform-test` 新增配置门禁，`smoke.sh` 增加三个真实 URL 的 403 断言及公共 JS
  200 对照，避免误伤正常静态资源。
- 3311 引擎管理端口不再在口令兜底失败时携带公开默认凭据启动。旧入口在随机口令
  生成或 `config.xml` 注入失败时只打印警告，随后仍可能以仓库默认 `admin/kangle`
  对外提供管理服务。现于所有保留、生成和注入分支结束后统一回读最终管理口令：
  已有自定义口令继续正常启动，公开占位值、空值或无法读取一律 `exit 1`，并同步
  修正“继续使用旧口令”的误导性告警。`kangle-test` 新增真实启动代码块探针，
  验证默认口令被拒绝且自定义口令不受影响。
- API 文件防重放回退改为原子消费并在基础设施故障时失败关闭。共享业务库不可用
  时，旧 `ep_api_nonce_consume` 先 `is_file/filemtime` 再 `touch`，并发进程可同时
  判定同一签名请求为首次；`safe_dir` 为空、目录创建失败或 `touch` 失败也会返回
  “首次”放行，使时间窗内的已签名请求能够重复执行。现改为 `c+b` 打开判重文件，
  在 `LOCK_EX` 内通过 `fstat` 重新检查并完整写入时间戳，打开、加锁、截断、写入或
  刷新失败均按已消费拒绝；共享数据库判重路径保持不变。`kangle-test` 直接执行真实
  函数验证首次/重放/不可用三种语义并检查锁实现，另以 24 进程竞争实测仅 1 个首次消费者。
- DA 兼容 API 的登录、建站初始密码与改密不再接受 URL/GET 凭据。`da.php` 入口不限制
  请求方法，API 的 CSRF 守卫按机器通道设计跳过；`CMD_LOGIN`、`CMD_API_ACCOUNT_USER`
  与 `CMD_API_USER_PASSWD` 又都从 `$_REQUEST` 取参，使密码可经查询串进入访问日志、
  浏览器历史或 Referer。现三个动作统一先执行 `require_post()`，并显式只从 `$_POST`
  读取登录凭据、含初始 `passwd` 的建站参数和新密码；即使 POST URL 携带查询串也不会
  回退读取。`kangle-test` 新增逐方法请求体来源门禁，旧关键参数断言同步到安全口径，
  已验证旧代码失败、修复代码通过。
- 在线编辑保存失败不再截断原文件。`webftp.editsave` 虽然已使用 `tempnam` + `rename`，
  但临时文件创建或真实目录校验失败时仍回退 `$target = $file` 并 `fopen($target, 'wb')`：
  目录不允许新建文件但原文件可写、磁盘满或写入中断时，旧内容会先被截断，所谓原子
  保存实际存在直达原文件的旁路。现改为临时文件不可用即报错并清理，不再退回直写；
  正常路径只打开 `$tmp`，完整写入与 `fclose` 校验、原权限继承和原子替换保持不变。
  `kangle-test` 在既有 `tempnam`/`rename` 检查之外新增失败回退门禁，要求整个保存过程
  不再出现 `$use_tmp` / `fopen($target)`，并已验证旧代码失败、修复代码通过。
- 封堵辅助 DNS 状态检查的跨节点 DOM XSS。`WhmClient` 会解析辅助节点返回的 XML，
  `slave.checkSlave` 将其中 `error` 文本原样放进 JSON；服务器列表页的 `check_slave`
  此前把该文本拼进 `title="..."`，再交给 jQuery `.html()` 解析。恶意或被控辅节点可
  返回带引号和标签的错误文本，在管理员查看服务器列表时于面板原点注入 HTML/脚本。
  现改为先创建 `<span>` 节点，用 `addClass()` / `text()` 设置状态、用 `attr()` 设置
  完整错误提示，最后 `empty().append()` 挂载；节点文本不再进入 HTML 解析器，状态颜色
  与提示行为保持不变。`ui-test` 新增该数据链的安全 DOM 渲染门禁，禁止 `img +=` 与
  `.html(img)` 回流，并已分别对旧代码验证失败、修复代码验证通过。
- 封堵辅助服务器动态编辑与节点 JSON 列表的第二条 `skey` 泄露链。域名服务器页
  原先把 `{{$row.slaves[$i].skey}}` 写进修改按钮的 `data-ep-arg3`，`server.js`
  再把它回填到安全码输入框；`slaveGetAll` 与 `manynode.getNode` 也把 DAO 整行
  原样编码进 JSON，尽管浏览器只用其中的 `server` / `slave` / `name`。上一轮全位置
  模板扫描的变量正则只识别点号路径，遇到数组下标会截成 `$row.slaves`，因此漏报。
  现两个 JSON 接口改为只返回调用方需要的非敏感字段，动态编辑按钮与函数签名不再
  携带 `skey`，输入框改为空密码框并提示「已保存（留空表示不修改）」；`SlaveAPI`
  在留空时沿用旧记录，旧记录不存在或旧值为空则拒绝写入，新增辅助服务器仍然必填。
  `ui-test` 的凭据变量解析补齐数组下标路径，并新增动态编辑链门禁；`kangle-test`
  新增 JSON 字段白名单与辅助服务器 preserve-on-empty 断言。
- 封堵节点/辅助服务器/迁移的「安全码 skey」泄露。此前的凭据回显门禁只扫
  `value=`/`<textarea>` 且词表不含 `skey`，导致五处安全码从盲区漏出：辅助服务器
  列表与多节点列表的 `<td>{{$row.skey}}</td>` 直接显示明文，节点设置、多节点编辑、
  数据迁移三个表单的 `value="{{$x.skey}}"` 回显存储的安全码。任何能查看页面源码的
  人都能读到这些可控制节点的共享密钥。修复：两个列表改为固定掩码 `••••••••`
  （不显示任何真实位）；三个表单改为 `value=""` 加「已保存（留空表示不修改）」
  占位，其中 `manynode` 后端补 preserve-on-empty（编辑留空沿用旧值、新增必填下沉
  后端）、`migrate` 后端改为留空时沿用 session 旧值，`nodes` 后端本已支持留空不修改。
  `ui-test` 既有门禁词表补 `skey`（负向后顾防误伤），并新增 2.27 全输出位置凭据扫描
  （正文/列表/属性均在列，跳过控制语句与 `$lang`），`kangle-test` 补多节点/迁移的
  留空沿用断言。
- 外链 `target="_blank"` 统一补 `rel="noopener noreferrer"`，封堵反向标签劫持
  （reverse tabnabbing）与 Referer 泄露。后台顶栏的 MySQL/phpMyAdmin 入口、
  主页的 kangle 控制台按钮、站点端的在线 FTP、`kfinfo` 的 phpMyAdmin 卡片、
  域名列表里跳到用户站点的链接共 5 处 `<a>` 原先没有任何 `rel`。新窗口页面
  可通过 `window.opener` 把原面板标签重定向到钓鱼登录页——多租户面板里用户
  站点本身就可能是恶意的；同时 `noreferrer` 阻止把面板内网地址经 Referer
  送给外部站点。已有的 `rel='noreferrer'`（现代浏览器隐含 noopener）与 JS 里
  `a.rel='noopener'` 的写法保持合规；同站 POST 的 `<form target=_blank>` 非外链，
  不在处理范围。新增 `ui-test` 门禁（2.26）扫描所有 `<a target=_blank>`，要求
  同标签带 `rel=noopener` 或 `noreferrer`，并检查内联脚本里动态 `a.target`
  是否配了 `rel`，防止回退。
- 连接列表页的内联数据经新增的 `ep_js_source` 修饰器处理。Kangle 的
  `core.whm / get_connection` 返回的是一段 JS 数组字面量，元素是当前连接的
  源地址、请求 URI、Host 与 Referer——全部由任意访客控制。这段文本原本被原样
  写进页面 `<script>`，而 HTML 解析器只认字面量 `</script`，与 JS 字符串边界
  无关：访客请求 `/?x=</script><script>…` 就能提前闭合脚本块。修饰器把 `</`
  改写成 `<\/`，在 JS 字符串与正则里语义完全等价，但解析器再也看不到结束标签。
- 补齐模板里遗漏的转义（此前只有零星几处带 `|escape`）：
  - 备份设置页的备份目录、加密密码与分卷大小（`$setting.backup_dir`、
    `$setting.backup_passwd`、卷大小循环变量）直接拼进 `value=` 属性，
    路径里出现双引号就会闭合属性。
  - 缓存清理页的域名下拉、防 CC 页的防护模式下拉（`$row`、`$key`）。
  - 产品页的计划任务数、用户信息页的绑定域名数与模块/模板名
    （`$vhost.cron`、`$user.domain`、`$user.module`、`$user.templete`、
    `$user.subtemplete`）。
  - 文件管理页「属性」按钮的 `data-ep-arg1`、新增节点页的模板目录下拉。

### Removed
- 删除 7 个没有任何入口的孤儿模板：`admin/view/default/nodes/listnode.html`、
  `admin/view/default/install/step1.html`、`step2.html`、
  `admin/view/default/vhostproduct/renew.html`、`upgrade.html`、
  `productSellFrom.html`、`vhost/view/default/noframe.html`。它们既不在任何
  控制器 `fetch/display` 里，也不被其它模板 `include`，因此永远不会渲染；
  `listnode.html` 里的「删除主机」还指向根本不存在的 `?c=nodes&a=del`，
  留着只会让后续维护误以为还有一条可用的节点列表。`sell.html` 里只被这些
  页面使用的 `show()` / `check_user_old()` / `check_open_url()` 一并删除
  （最后一个的 `productSellFrom` 分支同样没有对应动作）。
- 删除 `style/common.js` 的原生 XHR 通道：全局 `xmlhttp`、`create_xmlhttp()`
  与 `ep_ajax_post()`。它们只服务于文件管理器那四个 XML 接口，改 JSON 后已无
  调用方；保留一个可被任意页面改写的全局请求对象，只会让并发回调串响应。
  写操作现在只有两条明确路径：`ep_post_go()`（表单跳转）与 `ep_post_json()`
  （`fetch` 读 JSON）。
- 删除 `style/common.js` 里的 `ajax_open_url()` 与全局 `xmlhttp2` 声明：前者只
  为四处「读一个 XML 接口」存在（节点状态、模板列表、用户名检测），随本轮接口
  改 JSON 后已无调用方；后者与 `vhost` 各页面自己声明的同名变量重复，
  `common.js` 这一份从来没有被读取过。
- 删除新增网站页的 `display_productinfo()`：它请求的
  `?c=product&a=ajaxGetProductInfo` 在控制器里并不存在，回调 `get_product_result`
  也没有定义，页面更没有 `#product_info` 元素，一旦被调用必然 ReferenceError。
  同页按 XML 解析用户名的 `check_user_result()` 一并删除（真正的检测走另一条
  请求）。
- 删除 `data/kangle/bin/` 下三个永远无法运行的遗留程序 `webalizer`、
  `webazolver`、`wcmgr`：它们都依赖 `libdb-4.7.so`（另有 webalizer 依赖
  `libgd.so.2`/`libpng12.so.0`），而 CentOS 7 只提供 libdb-5.3，镜像内也没有
  这两套图形库，面板与引擎均不调用（`webalizer.ctl.php` 直接
  `exit('not suppor')`）。留着只会让「访问统计」看起来可用却在执行时因缺库
  失败。新增静态断言禁止 `libdb-4.7.so` 依赖回流，真实容器冒烟对
  `/vhs/kangle/bin`、`/vhs/pure-ftpd/sbin` 下所有 ELF 逐个 `ldd`，任何
  「not found」即失败，并顺带验证备份依赖的 `busybox mkdir` 可用。
- 删除 DOM 里已失效的 `#msg` 固定浮层残留：域名列表页与解析记录页顶部的隐藏
  `<div>`/`<pre>`、参数过滤页与限速页的隐藏 `#msg`，以及只服务于它们的
  `piao_msg()` 定位函数和各页重复定义的 `close_piao`/`close_msg`。这些块从不
  被写入内容（写结果的代码早已改走弹层），却让每页多出一次无意义的 DOM 写入，
  并让 `server.js` 里未使用的 `step`/`s` 之类的死变量长期留存。
- 删除 vhost 剩余四个页面（伪静态、防 CC、缓存、缓存清理）顶部的 `.pro_msg`
  `#msg` 空块，以及伪静态脚本里的 `close_msg()`。这些块从来没有被写入内容，
  只是 2013 年「定位浮层」实现的落点，留着会让人误以为页面还有第二种提示方式。
- 清理无入口的前端死代码（新增两条离线门禁，防止回流）：
  - 删除 10 个从未被调用的函数：`ajax_getdata`（`style/public.js`）、
    `check_register` 与 `getFirstElementsByName`（新增网站页）、`checked_mysql`
    （备份页，原意是把「备份开关」同步到「MySQL 备份」，但从未绑定到任何控件，
    该联动一直是失效的）、`convert_line`（依赖早已不存在的 `ReplaceAll`）、
    `domain_dig`（解析查询入口已下线，函数无人调用）、`echo_title`、
    `getCurrentTheme`（两套 `head.html` 里读取的 storage 键与实际写入的不一致，
    且无人调用）、`go_back`（`windows.location` 拼错，还指向不存在的
    `?c=nodes&a=listNode`）、`showEntMem`（旧授权流程的说明弹窗，无入口）。
    随 `domain_dig` 一并删除只为它服务的 `.epdlg-pre` 样式。
  - 备份恢复页里由 PHP 拼出的最后一处 `javascript:show_vhost()` 改为
    `data-ep-call="show_vhost"` 按钮，`<font color=red>` 换成语义化的
    `ep-text-danger`。
  - `ui-test` 新增两条总闸：模板里每个 `?c=X&a=Y` 都必须在同侧控制器里找到
    对应方法（此前 `?c=nodes&a=listNode` 这类断链点下去只会得到空白页）；
    页面脚本里定义的函数至少要有一处引用（模板、其它脚本或控制器拼接的 JS
    都算），无入口函数直接判失败。
- 删除 6 个没有任何渲染入口的孤儿模板：
  - `admin/view/default/kpanel.html` 与 `vhost/view/default/kpanel.html`：两套
    「正在跳转」页，实际跳转由 index 控制器 `header('Location')` 完成，没有任何
    控制器渲染它们；`runtime.php` 里「仅 common.html / kpanel.html 两个纯布局页」
    的注释同步收敛为 `common.html`。
  - `admin/view/default/dns/set.html`：DNS 设置页，表单 `action=""`、两个选项的
    value 都是空串，提交也无处落地。
  - `admin/view/default/dns/add.html`、`dns/list.html`：`DnsControl` 只有
    `domainAdd` 一个纯文本接口，没有页面动作；`list.html` 的分页还错误地指向
    `?c=vhost&a=pageVhost`。
  - `admin/view/default/servers/from.html`：服务器新增表单，真实入口是
    `servers/pagelist.html` 里的弹层。
  - `ui-test` 新增模板双向门禁：控制器 `fetch/display` 的模板必须存在
    （含 `admin/template_config`），`view/default` 下每个模板都必须被
    `include` / `fetch` / `display` / `extends` 引用，任一方向不成立即失败。
- 语言包瘦身与对齐：删除 4 个没有任何引用方的 key——`nav_http3`、`nav_hsts`
  （这两个页面在侧边栏直接使用 `HTTP/3` / `HSTS` 专有名词）与 `lang_en`、
  `lang_zh`（语言名取自 `ep_locale_registry()` 的原生名称），10 个
  `.lng.php` 各减 4 行。`ui-test` 新增语言包总闸：10 个包键集必须完全一致，
  模板与 PHP 引用的 key 必须存在（缺 key 会原样显示标识符），包里的 key 必须
  有使用方（`page_*` 由 `ep_page_title('page_' . $c)` 动态拼接，按前缀放行）。
- `ui-test` 新增委托门禁：模板里 `data-ep-call` / `change` / `submit` / `blur`
  指向的函数必须能在页面脚本或模板内联脚本里找到定义（分发器拿到 undefined 会
  静默 return，点击表现为「没反应」且控制台无报错，靠人工极难发现）；同时校验
  `data-ep-*` 属性名只能是分发器与 `reauth.js` 认识的那几个，且动作属性不得为空
  （防止批量替换留下 `data-ep-clik` 一类拼写错误）。
- 后端新增写操作门禁：`kangle-test` 按动词扫描 admin / vhost 控制器的公开动作，
  要求状态变更类动作必须 `requirePost`——GET 可触发的删除 / 重启 / 重建会被
  `<img src>`、链接预取或第三方页面轻易利用；只读动作与浏览器直达的流程页
  （升级引导、打开即幂等补齐 ini、导出 filter.txt、查询安装状态等）逐个列入
  白名单并注明原因。方法体截断到下一个方法声明为止，避免把 `requirePost`
  辅助函数自身的定义误当成调用而漏报。
- 新增 PHP 8 移除函数扫描：`each()`、`create_function()`、`money_format()`、
  `ereg`/`eregi`、`get_magic_quotes_*`、`utf8_encode`/`utf8_decode`、`mysql_*`
  在 8.x 已移除，命中即 fatal，且只有真正执行到那一行才会暴露。全仓库扫描结果
  为零命中（此前只有一处 `${...}` 被误报，实为 PHP 单引号字符串里的 shell
  参数展开）。

### Changed
- 伪协议收尾，模板与页面脚本中已无 `javascript:`：
  - 弹层表单 `action="javascript:fn()"` 全部去掉（`server.js`、`dnsdomain.js`、`gzip`、
    `webftp/utils.js`、`changePassword`），提交按钮改 `data-ep-call`；口令页的
    `<form>` 直接换成普通容器，避免回车把口令带进查询串。
  - `filemanager` 的占位锚点 `href="javascript:;"` 改 `href="#"` 并在处理函数里
    `preventDefault()`；`kfinfo` 的大卡片入口同样处理。
  - 应用卸载/重装、错误页删除、计划任务、SSI、MIME、默认首页、证书台账、防盗链
    开关、TXT 记录等入口改 `data-ep-post` / `data-ep-call`。
  - 新增 `ep_copy_value(srcId, dstId)`，替代 `onclick="p_custom.value=…"` 赋值表达式。
- 第二批页面收尾：线路更新、产品表单折叠、多节点同步与状态查询、检测结果
  「返回」、面板 HTTP/HTTPS 切换、同步视图帮助、产品高级选项展开、证书续签、
  证书删除（二次确认）与 TXT 记录删除，全部去掉 `javascript:` 与内联 `onclick`。
  新增两个公共函数兜住无法写成属性的写法：`ep_back()`（替代
  `javascript:history.go(-1)`）与 `ep_reauth_go(title, message, url)`
  （替代 `javascript:epReauthGo({...}, url)` 的对象字面量）。
- 后台网站详情、产品列表、反向代理、域名服务器、解析记录五页的删除/重设
  动作改 `data-ep-post` + `data-ep-confirm`（删除空间、重设 FTP/数据库密码、
  删产品、删反代、删域名、重建解析、删解析记录），逐行参数改 `data-ep-arg*`；
  网站详情页的状态下拉原来是 `onChange="javascript:status_form.submit()"`，
  改 `data-ep-change="ep_form_submit"` + 表单名参数（`csrf.js` 重写了
  `prototype.submit`，原生提交前仍会注入 `_csrf`）。
- 连接视图（`js/connection.js`）与页面缓存、上传保护两页迁移完成：连接列表
  的表头排序与「禁止」链接是动态拼进 `innerHTML` 的字符串，原本写成
  `javascript:sortrq(3)` 与 `onclick="banip(this.getAttribute('data-ip'))"`；
  现在改 `data-ep-call` + `data-ep-arg0`（IP 仍经 `epEsc` 转义后放属性），
  由公共委托分发。缓存 / 上传保护的开关、提交、删除同样改数据属性。
- 备份两页（`backup/index`、`backup/remote`）迁移完成：表单里的复选框与单选
  从 `onclick="fn(this.value)"` 改为 `data-ep-change`（委托把控件当前值作为
  最后一个参数），「测试连接 / 现在备份 / 立即备份」改 `data-ep-call`，「重置
  备份时间」改为 `data-ep-post` + `data-ep-confirm`；备份完成弹层动态拼的
  「关闭」按钮不再写 `onclick="art.dialog.get('x').close()"`，改走新增的公共
  函数 `ep_dialog_close(id)`。
- 后台快捷操作面板（`virtualhost`）与面板证书页（`security/ssl`）迁移完成：
  快捷按钮由 `<a onclick='fn(this)'>` 改为 `<button data-ep-call="fn">`（`this`
  仍指向被点元素，`#lis`、`#htaccess` 等 id 保留，弹层的 `follow()` 定位不变），
  「清理无主域名」的确认搬到 `data-ep-confirm` + `data-ep-post`；`func.js` 里
  动态生成的「开启/关闭」弹层链接也不再拼 `javascript:`。`.quick-action-btn`
  补充 `font: inherit; cursor: pointer`，`<a>` 与 `<button>` 外观一致。
- 域名绑定、CDN 禁 IP、防盗链、HTTP 认证四页迁移完成：`domain/show.html` 的
  表单原本把 `action` 写成 `javascript:domain_add();`（回车提交等于执行脚本），
  改为普通表单 + 按钮 `data-ep-call`；行内「删除 / 修改 / 修改密码」改按钮并把
  域名、规则 ID、用户名放 `data-ep-arg*`，HTTP 认证删除的确认改
  `data-ep-confirm`；CDN 页的禁 IP 开关与删除改 `data-ep-post`。
- SSL / 域名 SSL / 伪静态 / 限速四页的开关与动作改数据属性：`javascript:ssl_checkon(1)`
  之类换成 `<button class="ep-action" data-ep-call>`，伪静态开关原本是
  `javascript:epPost('…&status=1')`，改 `data-ep-post`；"提交 / 增加 / 删除 / 帮助"
  一并迁移，规则 ID 走 `data-ep-arg0`。后台域名服务器页（`servers/pagelist`）
  的增删改与辅服务器增删改同样改为 `data-ep-call` + `data-ep-arg*`，删除不再
  使用 `href="#"`。
- 站点端四个特性开关页（Web 安全防护、HSTS、HTTP/3、参数过滤）的开关不再用
  `<a href="javascript:xxx(1)">`，改为 `<button class="ep-action">` + `data-ep-call`；
  「重新检测」「帮助」「删除过滤规则」等动作同样改为数据属性，HSTS 的
  「保存并开启 / 关闭」也从 `input[type=button] onclick=` 换成按钮。
- 网站列表页与 DNS 凭据页去掉伪协议与内联事件：`<a href='javascript:xxx(...)'>`
  全部换成按钮 + `data-ep-call`，网站名不再拼进 URL 的可执行片段；状态下拉框
  原来靠 `onChange="javascript:setStatus('名字',this.value)"`，现在声明
  `data-ep-change="setStatus"`，网站名走 `data-ep-arg0`、当前选中值由委托作为
  最后一个参数传入（新增 `change` 委托）；DNS 凭据页的「全部解除」从内联
  `if(confirm(...))$.post(...)` 改为 `data-ep-post` + `data-ep-confirm`，
  相关函数改用 `this` 取按钮，不再依赖 `onclick` 显式传 `this`。
- 辅服务器页去掉伪协议与内联事件：弹层表单原来是
  `<form action='javascript:slave_add();'>` + 按钮 `onclick`，删除链接也把
  服务器名拼进 `javascript:` URL。现在提交 / 关闭按钮声明 `data-ep-call`，
  删除的确认交给 `data-ep-confirm`，`slave_del()` 不再自己弹一次确认（否则
  会连弹两次），字段仍按 id 读取。
- 公共委托补齐 `data-ep-confirm` 与无 `common.js` 页面的兜底：确认文案从
  `javascript:if(confirm(...)){epPost(...)}` 里搬进数据属性，提交走
  `data-ep-post`；页面没加载 `common.js`（没有 `ep_post_go`）时退回
  `public.js` 自带的 `epPost`。健康探测（`health/list`）、关键词过滤
  （`filter/filter`）与 IP 黑名单（`access/ip`）三页的「测一次 / 启停 /
  删除 / 清空」不再出现 `javascript:` 伪协议。
- 行内动作统一交给 `style/public.js` 的 `[data-ep-call]` 委托：动作名写在
  `data-ep-call`，参数按顺序写 `data-ep-arg0`、`data-ep-arg1`…，都是数据属性
  而不是可执行代码；`data-ep-post` 则走 `ep_post_go` 提交空表单。文件管理器
  页删掉本地那份分发器，白名单 / 黑名单 / GeoIP 三页的开关与删除链接改为
  `<button class="ep-action">` / `.ep-linklike`，页面不再出现 `javascript:`
  伪协议——伪协议里的参数只做 JS 字符串转义，出现引号就会闭合 HTML 属性，
  也会被收紧后的 CSP 拦掉。
- 站点文件管理页去掉 `javascript:` 伪协议：工具栏与行内操作全部改为
  `<button data-ep-call="…">`，动作参数（文件名、属性、读写位）放 `data-*`，
  由一次事件委托分发。旧写法把文件名拼进 `href="javascript:…"` 且只做 JS
  字符串转义——文件名里出现双引号就会闭合 HTML 属性，等于把站点上的文件名
  当代码执行；伪协议本身也会被收紧后的 CSP 拦掉。同时删除只为克隆「功能
  列表」浮层存在的 `art.dialog` + `mousemove` 逻辑（`#panel` 与 `webftp_left`
  在主题里没有任何样式）以及行内 `setbgcolor` hover，改为主题已有的
  `table.table tbody tr:hover`；文件名/目录名改为真实链接，可直接右键另存。
- 站点端文件管理器的压缩 / 解压与剪切 / 复制改为 JSON：`webftp.ctl.php` 的
  `compress`、`decompress`、`cut`、`copy` 此前返回 `<result code='200'/>`，
  页面用全局 `xmlhttp` 发请求、再从 `responseXML` 取结果码。两个操作并发时
  回调会读到对方的响应，失败也只显示「操作失败」而丢掉节点返回的原因。现在
  统一由 `exitJson()` 输出，`utils.js` 改用 `ep_post_json()`（`fetch` POST +
  `X-CSRF-Token`）提交，失败时直接展示后端 `msg`。
- 用户中心的应用安装 / 下载 / 卸载状态轮询改为 JSON：这三个接口此前由
  `webapp.ctl.php` 手工拼 `<result .../>`，页面各自维护全局 XHR、用
  `responseXML` 取属性；节点返回的错误文案里带尖括号时整段响应不可解析，
  安装地址还要手工拼进 HTML 字符串。现在统一由 `exitJson()` 输出，
  `downinstall.html` / `uninstall.html` 用 `fetch` 读取并按 DOM 生成提示与
  链接（安装仍走 POST + `X-CSRF-Token`，反安装完成按钮改为 `<button>` 走
  `epPost`）。随之删除只服务于 XML 属性的 `xmlAttr()` 与页面里的 `epEscHtml()`。
- 管理端最后三处 XML 异步接口改为 JSON：节点状态检测
  （`?c=nodes&a=ajaxCheckNode`）、模板列表与子模板列表（`ajaxListTemplete` /
  `ajaxListSubTemplete`）。面板其余接口（证书部署、远程备份、通知、文件列表）
  早已返回 JSON，只有这几处还在手工拼 `<result>`，前端再用 `responseXML` 解析：
  节点名或模板名里出现引号就会让整段响应不可解析，XML 属性转义漏一处就是把服务端
  数据拼进标记。现在统一 `json_encode` 输出，前端改用 `fetch` 读取，管理端视图
  与控制器不再出现 `responseXML` / `text/xml`。
- 节点列表页与首页节点状态改按 DOM 接口渲染：不再用 `innerHTML` 拼接状态字符串，
  也不再以节点名同时充当 XHR 数组下标与页面元素 id（同名节点会互相覆盖，含空格
  或引号的节点名没做 `encodeURIComponent` 就拼进 URL）。状态徽标改为
  `createElement` / `textContent` 写入。
- 模板下拉框（`common/product.html`）改为按 DOM 生成 `<option>`：旧实现把节点
  返回的模板名直接拼进 `innerHTML`，模板名带引号或标签时会被浏览器当作 HTML
  执行；同时不再共用全局 `xmlhttp`——模板列表与子模板列表两个请求并发时，回调
  会读到后一个请求的响应。
- 前端废弃写法清零：`.substr()`（Annex B 遗留 API，新代码不应再使用）统一改为
  `slice()`，`new Array(...)` 改为数组字面量，`attr('checked')` /
  `attr('disabled')` 读写布尔属性改为 `prop()`，覆盖备份、迁移、MIME、多节点、
  伪静态、文件管理器与缓存清理等 16 个文件。
- 面板前端命名统一：早期模板遗留的 `piao_*` 前缀（`piao_add`、`piao_server_add`、
  `piao_server_update`、`piao_slave_add`、`piao_slave_update`、`piao_ftp`、
  `piao_ftpconnect`、`piao_ftpusl`、`piao_ftpdsl`、`piao_htaccess`、`piao_loghanle`、
  `piao_domain_import`、`close_piao`）全部改为 `ep_*`，并同步 6 处模板 `onclick`。
  这些名字找不到任何样式或注释解释，容易让维护者误以为还有一套并行实现。
- 「工具操作」的 FTP 上传/下载限速与连接数弹层改用 `.ep-form` + `.form-group`
  与 `.btn btn-primary` 统一表单，取值改为 `this.form.xxx.value`，不再依赖
  「控件名自动成为全局变量」这种浏览器历史行为。
- 添加域名弹层改用统一表单标记：去掉无样式的 `piao_div_22` / `piao_submit2`
  与三处多余的 `</div>`，解析服务器下拉改用 DOM 接口拼装，避免后台录入的
  服务器名截断属性或注入标签。
- 域名解析查询结果与域名批量导入结果改为弹层展示：解析结果按纯文本写入
  `.epdlg-pre`（等宽、可滚动、保留换行），批量导入用 `.text-success` /
  `.text-danger` 标注每行成败，并去掉 jQuery 4 已移除的 `.bind()` 别名。
- 剩余自绘浮层统一收敛到 `style/dialog.js`：备份「现在备份」结果、远程备份结果、
  单站恢复的网站选择、辅节点新增表单不再各自维护 `position:fixed` 遮罩与
  显示/隐藏逻辑；删除 `.zip` / `.piao_slave` / `.xboxcontent` 样式与
  `#xsnazzy`、`#cmdt`、`#msg` 等隐藏结果块。`backupNow` 后端不再回吐
  `<script>` + `<font>` 片段去操作 DOM，改为返回 JSON 由弹层渲染。
- 弹层改用原生 `<dialog>` 实现（`style/dialog.js`），整体替换 artDialog 4.1.7：
  移除 2011 年实现、jQuery 依赖与 IE 时代的 `filter`/`expression` 补丁，遮罩、
  模态焦点圈定与 Esc 关闭交由浏览器负责。模板与业务脚本原有的
  `art.dialog({...})` 调用面（60 余处）保持可用，内容容器改为 `.epdlg-content`，
  样式全部取自主题变量，深色模式不再需要单独覆盖。
- MySQL 认证统一改用服务器默认插件（8.4 为 `caching_sha2_password`），移除对
  已弃用的 `mysql_native_password` 的全部依赖：compose 不再传
  `--mysql-native-password=ON`（该选项仅 8.4.0+ 存在，9.x 已移除），初始化、
  库重置、建站建号、改密五处 SQL 一并去掉 `IDENTIFIED WITH ...` 固定插件。
  面板运行时 PHP 7.4 走 mysqlnd，自 7.2 起即可完成 `caching_sha2` 握手
  （含明文 TCP 下的 RSA 公钥交换），无需回退旧插件。离线门禁新增「不得再出现
  固定 native 插件」断言，真实容器冒烟按面板同一运行时连库并回读
  `mysql.user.plugin`，确认握手与插件口径一致。
- 内置图标库 lucide 由 1.90.0 升级至 1.91.0（npm 官方包，`shasum` 与
  `integrity` 双重校验后取 UMD 构建），保留 `createIcons` 入口与全部既有
  图标名。ui-test 新增版本号与 `createIcons` 存在性断言，图标名覆盖断言
  继续锁定模板与文件管理器用到的每个名字。
- 多节点页的 MD5 实现由 2002 年的 MD5 2.0.0 替换为 blueimp-md5 2.19.0
  （npm 与 GitHub v2.19.0 双源逐字节一致，附 MIT 许可证），保留
  `MD5_hash` / `MD5_hexhash` 全局接口。旧实现按 UTF-16 码元计算，非 ASCII
  节点域名与服务端 PHP `md5()` 生成不同行 ID、状态无法回填；新实现统一按
  UTF-8 计算。ui-test 新增 RFC 向量、百万字节输入、原始字节接口及中文域名
  与 PHP 摘要一致性运行时断言。
- 内置 FTP 服务 pure-ftpd 由 1.0.52 升级至 1.0.54，获得 PureDB、IP 访问控制、
  PAM/LDAP、配额处理与 pure-pwconvert 加固，以及畸形 CIDR 失败关闭和 IPv6
  访问规则支持。不再携带来源构建参数不可审计的旧预编译二进制，改在相同
  CentOS 7 基座的独立阶段下载固定官方源码、校验 sha256，并以 PIE、FORTIFY、
  RELRO/NOW、`--without-capabilities --with-extauth` 构建；最终镜像只复制
  `pure-ftpd` / `pure-authd`，不包含编译工具链。kangle-test 锁定版本与构建
  参数，真实容器冒烟新增版本和 21 端口 FTP 220 响应断言。
- 内置 Docker CLI 由 29.7.2 升级至当前 29.10.2（官方构建 `57d3ebd`），
  跟进同一大版本内的客户端修复与 API 兼容更新。静态包固定 sha256，官方源与
  腾讯云镜像下载逐字节一致；kangle-test 锁定版本、构建断言和哈希，真实容器
  冒烟新增 `docker version` 请求，验证客户端与宿主 daemon 的实际协议协商及
  只读 socket 可用性，不再只以 `docker --version` 能启动作为升级成功依据。
- 内置模板引擎 Smarty 由 3.1.48 升级至当前最新稳定版 5.9.1，同时保留面板
  PHP 7.4 支持。获得模板继承/缓存文件 PHP 注入、受信目录路径穿越、远程资源
  SSRF 及多个插件 XSS 修复，并消除旧版在新 PHP 上的动态属性与可空参数弃用
  告警。`TPL` 迁移至 `Smarty\Smarty` 命名空间、官方 `libs/` + `src/` 布局及
  配置 setter；工具配置与后台单例统一注册现有模板实际使用的 13 个固定 PHP
  函数（含 `time()`），不开放任意函数调用。新增 `tests/php/smarty_test.php`
  接入 `make php-test` 和 CI 的 PHP 7.4/8.4 矩阵，无错误/无弃用告警编译全部
  133 个真实模板，并验证 include、条件、循环、转义、JSON 脚本上下文及单例
  复用；真实容器冒烟额外使用面板 PHP 7.4 + mbstring 执行 Smarty 5 渲染。
- 面板内置 jQuery 由 3.7.1 升级至当前维护主线 4.1.0，获得选择器 ReDoS
  修复、Data 对象原型污染修复与 Trusted Types 支持；不再支持 IE10 及更早、
  Edge Legacy 等旧浏览器（IE11 仍受支持）。同步迁移 7 处已删除的
  `$.trim` / `jQuery.trim` 为原生 `String.prototype.trim`，ui-test 锁定版本并
  扫描 4.0 移除的工具函数调用；原先依赖其 `bind` 别名的 artDialog 4.1.7
  已在同轮替换为原生 `<dialog>` 实现。官方 CDN 与 npm 包构建逐字节一致。
- 可选 Docker Socket 代理镜像由 `docker-socket-proxy:0.2.0`（2021 年的旧
  HAProxy）升级到上游受支持的 `:3.4` 标签；上游自 v0.5.0 起已弃用
  `:<版本号>` 标签，继续使用不会获得任何安全更新。`INFO/VERSION/PING/
  CONTAINERS/IMAGES/NETWORKS/VOLUMES/EXEC/POST` 放行项保持不变。
- 内置 phpMyAdmin 由 5.2.2 升级至 5.2.3（官方 all-languages 包，
  校验 sha256 后替换；保留本地 `config.inc.php` 双认证/单点登录配置，
  继续裁剪 `doc/`、`js/src/` 与 source map）。冒烟新增 3313 页面渲染断言。
- 内置归档工具 7z 由 p7zip 9.20（2010）升级至 7-Zip 26.06 静态版，
  备份/恢复的分卷（`-v`）、头加密（`-mhe`）与文件管理 zip 打包行为
  经冒烟往返验证；静态链接避免依赖宿主 glibc/OpenSSL 版本。
- 内联事件彻底清零，模板与页面脚本里不再出现任何 `onclick` / `onchange` /
  `onsubmit` / `onblur`（含 `onClick`、`onSubmit` 这类驼峰写法）：
  - 公共委托补齐 `blur`（捕获阶段，失焦后取值再校验）与 `submit`
    （`data-ep-submit` 返回 `false` 才中止，`data-ep-confirm` 先弹确认再
    `form.submit()`，仍经 `csrf.js` 注入 `_csrf`）两路分发；
  - 新增 `ep_keep_checked()`（安装向导期间锁定复选框，回写 `defaultChecked`）、
    `ep_reload()`、`ep_check_radio(name, idx)`、`ep_call_field(fn, field)`、
    `ep_call_multi(...)`、`ep_submit_form()`，动态拼的弹层也不再带内联事件；
  - 文件管理器的上传前校验、在线编辑、新建目录、重命名、压缩、解压、文件
    权限单选全部改数据属性；`addmkdir()` 显式 `return false`，回车提交与
    按钮点击行为一致；
  - 证书详情页「复制公钥 / 私钥」的 `copyText(id, this)` 改为
    `data-ep-call` + `btn = btn || this`；节点页「随机安全码」的
    `rand_skey(this.form.skey)` 改为按字段名取值后在函数内回取 input；
  - 产品表单的 `change_cdn` / `change_module`、域名回源协议提示、模板版本
    下拉自动提交同样迁移，模块名从 `escape:'javascript'` 改为按属性上下文转义。
- 后台网站列表「选择显示 N 行」不再是死控件：补上 `?c=vhost&a=setPageCount`
  写入 `setting.page_count`（强制 POST，值钳制 5–100）与页面侧
  `set_pagecount()`，此前该下拉框调用的函数在整仓库中并不存在，选了也不会
  生效。

### Fixed
- 站点文件管理器里点文件名无法下载：`getfile()` 的 `dir` 参数传的是
  `stat` 模式位与 `S_IFDIR` 的结果（目录 16384、普通文件 0），旧实现用
  `$dir !== ''` 判断，字符串 `'0'` 非空，于是每个文件都被当成目录去 `cd()`，
  点击只会重新列目录。改为 `intval()` 后按 `> 0` 判断，文件恢复正常下载。
- 应用安装失败的原因一直不显示：`installResult()` 把节点返回的错误信息赋给局部
  变量后没有任何输出，页面永远停在「正在下载中…」。改用 JSON 的 `msg` 字段写进
  提示框。
- 新增网站页的用户名可用性检测一直失效：`check_user()` 把纯文本响应（可用返回
  `0`、不可用返回 `1`）当 XML 解析，`responseXML` 为空后回调必然抛 `TypeError`
  并弹出解析错误，检测结果永远显示不出来。改为 `fetch` 读取文本后按
  `textContent` 写入提示，与同页 `sell.html` 走 jQuery 的实现口径一致。
- 复选框联动读错属性，导致按页面初始值提交：备份页「MySQL 备份」开关用
  `attr('checked')` 判断，用户取消勾选后 attribute 仍是 `checked`，bin-log
  增量备份照旧被启用并弹出「bin-log 未开启」提示；备份页 bin-log 检查、
  迁移页「全选」与 MIME 的 gzip 开关是同一类问题，全部改为读 property。
- DNS 域名列表页「添加域名」后再点「删除 / 重建」会抛 TypeError：旧代码在弹层
  建好后执行 `dlog.show = false`，把实例上的 `show` 方法直接覆盖成布尔值，而
  随后 `art.dialog({id:'id22'})` 复用同一实例时会调用 `instance.show()`。改用
  `<dialog>` 实现后 `show` 是方法而非属性，这种写法必然抛错，已删除该赋值。
- 限速页「模式说明」的「不再提示」此前永远不会生效：写入 localStorage 的
  `close_piao()` 没有任何调用方。改为说明展示时即记录，隐私模式下读写失败则
  退回每次都提示，并顺带移除失效的 `#msg` 隐藏块。
- 修正 acme.sh 升级到 3.1.8 后遗留的**前提描述漂移**：面板中 6 处注释仍以
  「acme.sh 3.1.4」为前提，声明 `dns_xinnet` / `dns_dnsla` 无原生插件、`--eab-kid`
  选项名行号（3.1.4 的 `acme.sh:8035-8036`，3.1.8 已移到 9110），dnsapi 插件数
  仍写 192（实际 214）。这些前提直接决定 DNS-01 是否走 bridge 兜底与 EAB 参数
  拼装，版本失真会误导后续维护。已核对 3.1.8：两家插件**确实仍缺失**、`--eab-kid/
  --eab-hmac-key` 与 `--keylength ec-256/2048` **仍在**，故签发逻辑无需改动，只
  修正描述并去掉易漂移的行号锚点。新增 kangle-test 守卫：以 `entrypoint.sh` 与
  `lib/acme.sh` 两处固定版本为准，面板内出现的 acme.sh 版本号必须一致，否则离线
  门禁即失败（该守卫当场又抓出一处漏改的第 6 处）。
- 静态资源缓存白名单补齐：kangle 只对白名单扩展名下发的
  `Cache-Control: max-age=31536000`，原列表缺少 `woff/woff2/eot/webp/avif/
  wasm/webmanifest`，用户站点的字体与 WebP/AVIF 图片只能走浏览器启发式
  缓存，每次访问都回源。冒烟同时锁定「面板站点与动态页不得被长期缓存」，
  platform-test 双向锁定白名单不被回退。
- 面板静态资源缓存失效：kangle 对 css/js 统一设置 1 年 max-age，而多套模板
  引用面板脚本时没有版本号，或写死 `?v=1`/`?v=2`，升级后浏览器会长期运行
  缓存里的旧脚本（例如已修复的 `speed.js` 行为不生效）。新增
  `framework/lib/assetver.php`：按 style、当前视图的 js/scripts/common 目录
  取最大 mtime 作为统一版本号，新增脚本无需再改白名单；27 个模板的本地
  资源地址统一改为 `?v={{$ep_asset_ver}}`，ui-test 增加「无版本号/硬编码
  版本号」双向回归。
- 额外 PHP-FPM 的站点隔离 / `NP_PHP_DISABLE_EXEC` / `NP_PHP_URL_FOPEN` 此前
  写入 `/docker-entrypoint.d/`，但官方 `php:*-fpm` 入口不会执行该目录，导致
  三项加固全部未生效。改为显式 `np-entrypoint.sh` 在官方入口前 source
  `np-opt.sh`，并新增生成器行为测试、路径推导单测与真实镜像冒烟
  （`SMOKE_PHP_FPM=1`）；同时修复异常 `DOCUMENT_ROOT` 为数组时的告警与
  结尾 NUL 被 `trim` 静默去除的问题。
- 额外 PHP-FPM 默认版本由 8.2 调整为 8.4（8.2 于 2026-12-31 结束安全支持），
  CI 的 PHP 语法矩阵同步改为 7.4 + 8.4；GitHub Actions 升级到
  checkout v7 / action-gh-release v3（node24）。
- 修正文档与脚本中残留的旧容器名/旧品牌：`install.sh` / `upgrade.sh` /
  `uninstall.sh` / `add_php.sh` 帮助、`tests/smoke.sh` 健康检查、安全 / DNS /
  BBR 生成注释、官网 404 页与 compose 注释统一为 NextPanel / nextpanel。
- `security.sh` 的 fail2ban jail 默认文件改为 `/etc/fail2ban/jail.d/nextpanel.local`；
  升级执行 `--apply` 时自动清理旧 `easypanel.local`，避免重复 `[sshd]` 段。
- README 的自动更新默认值说明与实现对齐（默认关闭）；`.env.example` 的
  `AUTO_UPDATE` 改为 `0`，避免示例配置静默开启夜间升级。
- `add_php.sh` 与 `tools/doctor.sh` 补齐 `--help`，`doctor.sh` 未知参数直接报错。
- `Makefile` 中 `test` 目标的帮助说明修正为「完整回归」。
- 后台模板/脚本中残留的旧品牌与示例域名：节点授权说明、端口标签、同步帮助、
  通知请求头示例、缓存刷新确认文案与重写示例统一为 NextPanel / `example.com`。
- `.env.example` 与 `install.sh` 补齐 `EP_API_REQUIRE_HTTPS`（默认 0），
  重复安装时沿用旧值，避免无文档的 compose 变量在重装后被重置。
- 架构文档中 Docker Socket 代理 overlay 的文件名补全为
  `docker-compose.socket-proxy.yml`。
- 引擎核心 WebAdmin 语言文件存在重复属性导致 XML 非良构：
  `lang_zh/tw/en.xml` 删除重复的 `LANG_NO_FILTER`；
  `lang_en.xml` 的第二处 `app_share2` 更正为缺失的 `app_share3`。
- 自动更新修复：`np-auto-update.sh` 不再把运行期被容器改写的
  `data/kangle/etc/config.xml` / `geo-ipdata.txt` 视为「未提交改动」，
  避免安装后自动更新被永久跳过；其余本地修改仍会阻止升级。
- `.gitignore` 补齐运行期敏感数据：`data/homeftp/`（站点文件）、
  `data/acme/`（ACME 账户与证书私钥）及引擎自签 / 服务端私钥，
  避免 `git add -A` 误提交用户数据或私钥。
- `.gitignore` 忽略 `install.sh` 写入的 `.install_mode`：该运行期标记一旦被
  误提交，后续重装切换模式会让受控文件变脏，自动更新将永久判定「有未提交改动」。
- `Makefile` 的 `.PHONY` 补上遗漏的 `php-test`，避免同名文件存在时该目标被跳过。

### Security
- 引擎核心启动时的口令注入与首次登录自检不再把明文口令放进 argv：
  `kangle/entrypoint.sh` 改由 stdin 传入 PHP，`lib/panel.sh` 改由 stdin 交给
  curl `--data-urlencode 'passwd@-'`，避免同机用户通过 `ps` /
  `/proc/*/cmdline` 短暂读到面板管理员与 MySQL root 口令。
- 安装 / reconcile 的 Basic Auth 强弱口令探测改用 0600 临时 netrc
  （`--netrc-file`），不再用 `--user "admin:<口令>"` 把强口令暴露在 curl argv。
- `tests/smoke.sh --up` 的 MySQL 探活改用 `docker exec -e MYSQL_PWD`
  （从 docker 客户端环境取值），不再把 root 口令写进 docker CLI 参数。

## [3.3.0] - 2026-12-09

### Changed
- **仓库改名**：仓库目录与 GitHub 地址统一为 `NextPanel`
  （`https://github.com/siruibot/NextPanel.git`），README 安装路径改为 `/opt/nextpanel`。
- **一键命令**：平台控制面由 `ep.sh` 更名为 `np.sh`；保留 `ep.sh → np.sh` 兼容软链。
- **一键自动脚本**：`auto-update.sh` 更名为 `np-auto-update.sh`；保留旧名兼容软链。
- **容器与网络**：Compose 服务名与容器名 `kangle` 改为 `nextpanel`，
  项目网络 `kangle_net` 改为 `nextpanel_net`；`mysql8`、`phpfpm-*` 等
  通用基础设施名称保持不变。
- **协议字段**：基础设施容器标签 `com.kangle.role=infra` 改为
  `com.nextpanel.role=infra`；面板、计划任务与容器管理统一按新标签识别。
  `np.sh status --json` 的 `components.kangle` 改为 `components.nextpanel`，
  内部键 `kangle_state` / `kangle_health` 改为 `nextpanel_state` / `nextpanel_health`
  （监控需同步调整字段名）。
- **DNS 部署文件**：DNS 守护由 `kangle-dns-guard` 更名为 `nextpanel-dns-guard`
  （可执行文件、日志、systemd 单元、cron），托管配置由 `99-kangle-dns.*`
  更名为 `99-nextpanel-dns.*`；升级时自动停用并清理旧命名文件，避免重复触发。
- **安装参数**：`--kangle-pass` 更名为 `--nextpanel-pass`，
  `--easypanel-pass` 更名为 `--panel-pass`，旧参数保留为兼容别名。
- 修复重命名遗漏：`install.sh` 的首次登录校验与 `tools/doctor.sh` 的容器检查
  改用 `nextpanel` 容器，避免指向已不存在的 `kangle` 容器。
- 保留引擎内部路径与进程名（`/vhs/kangle`、`data/kangle`、`kangle` 二进制）
  与 MySQL 库/用户 `easypanel` 不变，避免破坏站点数据与引擎运行时；
  文档中统一以「下一代智能引擎核心」表述。
- 版本升至 3.3.0，README、架构文档、官网文案与 CHANGELOG 全量同步。

### Tests
- `tests/platform-test.sh` 246 项、`tests/ui-test.sh` 271 项、
  `tests/kangle-test.sh` 1189 项、`tests/dns-test.sh` 92 项全绿。
- 新增仓库地址、`np.sh` / `np-auto-update.sh` 及兼容软链、Compose 服务/容器/网络、
  `com.nextpanel.role` 标签、安装参数别名断言；`make test` 29 项与 `make php-test`
  56 项全绿；`tools/sql-audit.sh`、`tools/exec-audit.sh`、`tools/php8-audit.sh --strict`
  高危项均为 0。

## [3.2.0] - 2026-12-09

### Changed
- Docker 容器层正式命名为 **下一代智能虚拟化容器**（Next-Gen Virtualized Containers）。
- 新增 `EP_BRAND_DOCKER` / `EP_BRAND_DOCKER_ZH` 常量与 `ep_brand_docker()`，
  侧栏容器入口、容器管理页标题、页面标题与语言包同步更新。
- 容器管理页与计划任务、通知配置中的 `kangle 容器` 提示改为「引擎核心容器」。
- 明确 PHP、MySQL、phpMyAdmin 属于通用基础设施，**不做品牌化**。
- 版本升至 3.2.0，README 与架构文档同步；Docker 命令、Compose 文件、
  镜像名与环境变量保持不变。

### Tests
- `tests/ui-test.sh` 271 项全绿；其余测试与审计同基线。
  新增虚拟化容器品牌常量、页面标题、中文导航及「PHP / MySQL / phpMyAdmin 未误品牌化」断言。

## [3.1.0] - 2026-12-09

### Changed
- 子模块品牌深度重构：CDN 正式命名为 **下一代智能CDN**（Next-Gen Intelligent CDN），
  DNS 正式命名为 **下一代智能DNS**（Next-Gen Intelligent DNS），
  网站引擎（原 Kangle）正式命名为 **下一代智能引擎核心**（Next-Gen Engine Core）。
- 新增 `EP_BRAND_CDN*` / `EP_BRAND_DNS*` / `EP_BRAND_CORE*` 常量与
  `ep_brand_cdn()` / `ep_brand_dns()` / `ep_brand_core()` 读取函数，模板统一通过
  `ep_brand_cdn` / `ep_brand_dns` / `ep_brand_core` 变量输出，避免再次散落硬编码。
- 后台与用户中心侧栏、登录页品牌副标题、首页概览、安装向导、证书分发、多节点、
  健康探测、DNS 线路等界面全部切换到新子模块品牌；导航菜单与页面标题同步更新。
- 双语语言包同步：英文 Next-Gen Intelligent CDN / DNS / Engine Core，
  中文 下一代智能CDN / 下一代智能DNS / 下一代智能引擎核心。
- README、架构文档与版本号（3.1.0）同步更新；部署目录、容器名、命令与协议字段保持不变。

### Tests
- `tests/ui-test.sh` 267 项全绿；`tests/kangle-test.sh` 1189 项全绿；
  `make test` 29 项全绿；`make php-test` 56 项全绿；
  `tools/sql-audit.sh`、`tools/exec-audit.sh`、`tools/php8-audit.sh --strict`
  高危项均为 0。新增子模块品牌常量、读取函数、外壳展示与旧品牌残留断言。

## [3.0.0] - 2026-12-09

### Changed
- 全站品牌正式更名：英文短名 **NextPanel**，中文 **下一代智能面板**，
  英文全称 **Next-Generation Intelligent Panel**；版本常量由
  `EASYPANEL_VERSION` 更名为 `NEXPANEL_VERSION` 并升级至 `3.0.0`。
  仓库目录、GitHub 地址、Docker 服务名、部署路径与协议字段保持不变。
- 新增国际化框架：`framework/lng/en.lng.php` / `zh.lng.php` 双语语言包，
  `ep_locale()` 按 `?lang=` → `ep_lang` cookie → `Accept-Language` → 英文 的
  优先级解析，`ep_t()` 统一取词；后台与用户中心外壳、登录/失败页、首页
  全部接入语言包，默认英文，`?lang=zh` 切换为简体中文并写回 cookie。
- 页面标题 `ep_page_title()` 改为按语言包取词，新增 `page_*` 全量控制器标题；
  `getTitle()`、品牌署名、通知/健康探测/证书/备份等系统消息统一使用品牌常量。
- 数据库版本键由 `EASYPANEL_VERSION` 迁移为 `NEXPANEL_VERSION`，新增
  `ep_db_version()` 兼容读取旧键并自动迁移，避免老站点被误判为全新安装。
- 后台 / 用户中心顶栏新增 EN / 中文 语言切换；主题、导航、登录表单等
  用户可见文案全部双语化。

### Tests
- `tests/ui-test.sh` 263 项全绿；`tests/kangle-test.sh` 1189 项全绿；
  `make test` 29 项全绿；`make php-test` 56 项全绿；
  `tools/sql-audit.sh`、`tools/exec-audit.sh`、`tools/php8-audit.sh --strict`
  高危项均为 0。新增语言包存在性、默认英文、语言切换、品牌动态变量、
  版本常量与模板无旧品牌残留等断言。

## [Unreleased]

### Security
- 模板输出全面收口，修复一批存储型 / 反射型 XSS：
  - 站点计划任务命令、防 CC 白名单（IP / URL / 后缀）、内容过滤关键词、
    dig 调试结果、备份文件与目录名、SSL 证书 / 私钥文本域、域名 SSL 证书、
    ACME 证书详情、伪静态规则内容、产品模块名、域名绑定目录等改为实体编码输出。
  - 备份目录写入 JS 字符串前按 JavaScript 规则转义；新增产品错误文案先
    HTML 实体编码再进 JS，避免经 `art.dialog` 当 HTML 渲染。
  - 连接列表（请求 URI / referer 由任意访客控制）新增 `epEsc()`，所有单元格
    与非 IP 属性统一转义，禁止把 `rqs` 原值直接拼进 `innerHTML`。
  - ACME 保存凭据结果、域名绑定提示改用转义 / `textContent`；计划任务
    自定义表达式预览由 `innerHTML` 改为 `textContent`。
  - 新增 `ep_json_for_script()`，把内联进 `<script>` 的数组用
    `JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT` 编码，
    修复 `</script>` 提前闭合导致的脚本逃逸（ACME 凭据 / 站点列表）。
  - 管理端表单回显收口：节点 `skey` / 页脚代码 / 数据库账号 / 赠送域名 /
    CNAME / pasv 端口，远程备份 SFTP / WebDAV / S3 凭据，软件设置项与
    PHP 环境配置键、HSTS 头值、webwaf 端点、GeoIP 提示等统一实体编码。
  - 应用安装 / 反安装的跳转 URL 经 `epEscHtml()` 转义后再拼进链接，并改用
    `escape:'url'` / `encodeURIComponent` 组装查询串，避免 `&`、引号破坏请求。
  - 清理数据迁移页永远为空的 `{{$scr}}` 输出与控制器里的死赋值。

### Changed
- 移除前端全部同步 XHR（`async:false`）：站点批量开通 / 暂停 / 删除 / 重建，
  服务器初始化分步执行，线路同步，域名增删与批量导入改为异步顺序 / 并发执行。
- 批量操作改用完成计数收敛弹层与刷新，修复 `count` 未定义导致的
  `ReferenceError`（此前批量操作只处理第一个选中项）；服务器初始化循环改用
  局部计数，避免复用未初始化全局变量。
- 清理前端死代码：`view.js` 的 `piao_view_change` / `view_change` / `close_piao`、
  `vhost.js` 的 `show_piao_div` / `close_showmsg` / `init_div`、`domain.js` 的空
  `domain_sync`；`piao_msg()` 对缺失锚点 / 内容做判空退化，旧模板无参调用不再抛错。

### Removed
- 删除无任何模板引用的 `ProductControl::productList()` 旧端点及其
  `product_list.js` 模板，并同步移除对应的 target 白名单 / 转义断言。
- 删除前端确认无引用的死函数：`vhost.js::ajaxSync` / `delVhost`、
  `server.js::server_init2`、`func.js::get_event`、`mime.js::update_mime_from` /
  `update_mime` / `close_msg`、`webftp/utils.js::addmysqldumpin` / `copyfile` / `cutfile` /
  `selectAll` / `parseall` / `keypress` / `keyup` / `xxkf_JSFX_FloatTopDiv`。
- 移除 14 处模板中冗余的 `type="text/javascript"` 属性（HTML5 默认脚本类型）。

### Added
- 多节点 CDN 补齐 CDNBEST 的三项集中管控能力：
  - **区域分组**：辅节点可设置区域，列表支持按区域筛选，并可把站点只同步到
    指定区域的节点（`cdnPrimary.sync_region`）。
  - **主/备 IP**：节点可配置最多 8 个备用 IP，版本探测与同步按主 IP → 备用 IP
    顺序自动选路；新增节点时主备 IP 各自创建健康探测目标，移除的备用 IP
    会同步清理探测项。
  - **版本与一键升级**：同步/检查时回写节点版本，列表展示「落后/未检查」；
    新增 `api/control/cdn.ctl.php::upgrade()`（仅 skey 可调）执行节点数据库
    结构升级与版本刷新，后台可一键升级全部节点或单个节点。
  - **解析检查**：一键核对 CDN 站点域名是否解析到任一辅节点 IP，报告
    「正常 / 未指向节点 / 解析失败」及实际解析 IP。
- `manynode` 新增 `region` / `backup_host` / `version` 列，并对历史库做请求内
  惰性 `ALTER TABLE` 自愈，避免未执行 `upgrade.sql` 的环境因缺列整页 500。

### Tests
- 新增 62 条 XSS / 稳定性 / 死代码断言：计划任务、防 CC 白名单、过滤关键词、
  dig、备份目录与文件名、SSL 证书与私钥、ACME 证书、伪静态规则、产品模块名与
  快速导航、错误文案、HSTS 头值、域名绑定目录、节点与远程备份回显、PHP 配置键、
  应用安装 / 反安装链接的转义输出；安全 JSON 编码器与三处 ACME 模板；连接列表
  `epEsc` 与禁用原始拼接；DNS 凭据结果与任务预览；同步 XHR 全部移除、死函数与
  未定义 `count` 清理、`document.write` 移除；备份浮层与证书过期行样式收敛主题
  （ui-test 254 条、kangle-test 1189 条全绿）。
- 新增 42 条交互 / 响应式断言：轻提示、表单防重复提交与实际触发按钮标记、
  弹层背景锁定、宽表键盘可达与首列冻结、二次确认弹层焦点锁定、AJAX 失败
  兜底、提交中旋转指示、开关隐藏原生 checkbox 但保留键盘操作、窄屏保留主题
  切换、移动端抽屉背景锁定、登录页加载轻量交互脚本、跳过导航直达主内容与
  main 地标、移动端禁用数字拨号、原生校验 aria-invalid、平板抽屉导航、
  `100dvh`、滚动条占位、触控手感、主屏幕声明、导航进度、抽屉焦点闭环、
  旧 iframe 目标清理、平板双列统计卡、横屏安全区、抽屉无障碍树、common.js
  去 jQuery 冲突、旧浏览器分支清理与 UTF-8 文件名编码（ui-test 192 条全绿）。

- 新增 8 条 Apple Design System v2 断言：外壳半透明材质、页面大标题层级
  与仪表盘落地、侧栏胶囊选中令牌、登录玻璃卡、减少透明度降级、路由标题
  兜底、管理端/用户端外壳统一大标题、标题容器与内容区对齐
  （ui-test 150 条全绿）。

- 新增 3 条性能/可靠性断言：站点域名批量查询消除 N+1、`access.xml` 只读
  一次、外部命令统一 OS 超时（kangle-test 1190 条全绿）。

- 新增 10 条 API v2 / HTTP 认证 / 超时断言：参数级 HMAC、v1 默认拒绝与兼容
  开关、三处调用方携带 v2、站点名/用户名白名单、认证文件原子替换、密码最小
  长度、smd5 格式一致、备份与 ACME 外部命令超时（kangle-test 1187 条全绿）。

- 新增 10 条 Apple HIG 断言：辅助文字/控件边界对比度、等宽数字、触控 44pt、
  减少透明度、提高对比度、毛玻璃降级、主题色下拉箭头、表单校验与标题排版
  （ui-test 142 条全绿）。

- 新增 5 条兼容性/可靠性断言：php74/php8 CLI 回退、证书原子替换、
  named-checkconf 可执行判断、旧文件管理器图片与 busy.gif 清理
  （kangle-test 1177 条全绿）。

- 新增 10 条安全/可靠性/性能不变量：会话目录权限、SSO 密钥来源、ACME
  token 熵、FTP 写操作 POST、shell 参数校验、原子写入、目录列举截断、
  named 配置校验、无用文件清理与资源路径（kangle-test 1172 条全绿）。

- 新增 7 条 UI 断言：旧版动态弹层表单/结果块主题化、辅节点弹层可滚动、
  连接信息表统一类名、命令状态点修饰类、网站列表与虚拟主机页移除旧消息
  浮层、批量操作错误提示语义色（ui-test 132 条全绿）。

- 新增 2 条 UI 断言：登录失败页完整布局、登录表单自动填充
  （ui-test 125 条全绿）。

- 新增 6 条 UI 断言：嵌套表格不被撑宽、移动端表单自适应、artDialog
  深色适配、备份恢复浮层、日志弹层组件化与 Esc（ui-test 123 条全绿）。

- 新增 10 条 UI 断言：语义文字色 token、color-scheme、徽标不再硬编码深色
  文字、二次确认弹层主题化、辅节点弹层可滚动（ui-test 117 条全绿）。

- 新增 UI 回归断言：主题必须定义 dialog/muted 组件、模板不得引用未定义
  色值变量、主机安全开关类名与 change 事件联动、改密弹层使用统一组件
  （ui-test 109 条 + kangle-test 4 条）。

- 新增 1 条静态断言：主节点拉取辅节点流量的 URL 必须为 IPv6 补方括号，
  并对 `local_cdn_name` 做 URL 编码。

- 新增 1 条静态断言：二级域名绑定前的泛域名占用检查必须只替换最左标签，
  禁止全局 `str_replace()`（a.a.com 会算成 *.*.com）。

- 新增 1 条静态断言 + 行为实测：固定端口链接必须先剥离 Host 端口，IPv6
  方括号保持完整。

- 新增 3 条静态断言 + 1 条实测：应用安装域名校验必须按 A/AAAA 集合求交、
  域名页 IP 提示必须解析方括号 Host，并实测 IPv6 字面量/端口归一/不误判。

- `tests/php/url_test.php` 新增 16 条用例：NAT64 / IPv4-compatible / 6to4
  内嵌私网 IPv4 拒绝，内嵌公网 IPv4 放行，本地 NAT64 与 Teredo 整体拒绝；
  并新增 1 条静态断言锁定内嵌前缀解析逻辑。

- 新增 1 条静态断言：健康探测 tcp/http 必须经 `bracketedHost()` 为 IPv6
  字面量补方括号，避免节点探测恒判失败。

- 新增 1 条静态断言：CDN 解析检查必须通过 `resolveHostIps()` 同时解析
  A/AAAA，并用 `inet_pton()` 归一比较 IPv6 地址。

- 新增 1 条静态断言：`urlguard` 必须抽出 `ep_url_ips_are_public()`、无条件
  查询 `DNS_AAAA` 并统一走该函数判定，且不得再出现「A 为空才查 AAAA」的
  旧条件。

- `tests/php/url_test.php` 新增 8 条用例：解析结果为空拒绝、公网 A/AAAA
  放行、公网与私网（IPv4/IPv6）混合、公网 IPv6 + 回环 IPv6 混合、CGNAT、
  `0.0.0.0/8` 均拒绝，覆盖混合解析 SSRF 绕过。

- 新增 1 条静态断言：多节点列表在 `page > total_page` 时必须回写页码并
  重查，且 `total_page < 1` 时按 1 页展示。

- `tests/php/url_test.php` 新增 6 条 IPv6 用例：公网 IPv6 放行，回环、
  链路本地、ULA、IPv4-mapped 回环全部拒绝；另加 1 条静态断言锁定
  方括号剥离逻辑。

- 新增 1 条静态断言：CDN 解析检查在 `gethostbynamel()` 前跳过含 `*`
  的泛域名，避免全部误报「解析失败」。

- 新增 5 条安全预设断言：kangle 全局 `nosniff`、PHP 模板关闭
  `session.upload_progress`、`session.cookie_samesite` 未被空值覆盖、
  php-fpm 容器会话基线，以及 platform-test 中的 SameSite/upload_progress。

- 新增 5 条静态断言：编辑节点走 `updateManynode`（保留版本/同步状态）、
  自动探测清理只匹配 `cdn_<节点名>[_N]`、多 IP 健康状态按「任一 up」聚合、
  节点 IPv6 地址加方括号后拼 URL、域名解析检查动作与结果表。

- 新增 7 条静态断言：`manynode` 新列自愈迁移与安装/升级脚本同步、节点主/备 IP
  自动故障转移、按区域同步/版本检查/集中升级接口、辅节点受 skey 保护的升级
  API，以及多节点后台与页面的区域/备用 IP/版本入口。

- 修复测试脚本自身的偶发误报：`set -o pipefail` 下 `printf '%s' "$body" |
  grep -Fq` 命中即退出会让 `printf` 收到 SIGPIPE，把已通过的函数体断言偶发
  判成失败（本轮出现 `delInfo`、上一轮 `writeZoneFile` 各一次，与代码改动
  无关）。新增 `body_has()` 用 `case` 做字面量匹配，移除 17 处易碎管道。

- 新增 2 条静态断言：`manynode.ctl.php` 新增辅节点必须调用
  `ensureNodeProbe()`（经 `healthprobe.saveTarget` 创建 `cdn_<节点名>` 的 tcp
  探测），删除/停用节点必须调用 `removeNodeProbes()`；并存在
  `syncAll()` 走 `cdnPrimary.sync_all`、模板带 `a=syncAll` 入口。前者覆盖
  CDNBEST 的「加节点自动建监控条目」，后者覆盖「一次触发全部节点生效」。

- 新增 2 条静态断言：`cache.ctl.php` 开启缓存后必须调用
  `cacheAddDefaultRule()`，默认规则含 `acl_file_ext` 与
  `mark_cache_control(max_age=3600, static=1)`；`manynode.ctl.php` 的
  `pageList()` 必须读取 `healthnode.listAll()` 并把 `health_status` 合并进
  节点行，模板渲染 `health_lastcheck`。前者覆盖「开启缓存但规则表为空、
  静态资源仍全部回源」的假开启；后者覆盖多节点页看不到健康探测结果的缺口。

- 新增 1 条静态断言：`flow.lib.php` 的 `addFlow()`/`clean()` 必须先判
  `is_object($this->pdo)`，且 `cdnPrimary.api.php::insert_flow()` 在
  `getPdo()` 后先判对象再 `beginTransaction()`。flow.db 打不开时构造函数
  把 pdo 置为 `false`，三处解引用在 PHP 8 均抛 `Error`，CDN 同步/流量写入
  直接 500（`catch (Exception)` 接不住 `Error`）。

- 新增 1 条静态断言：`bind.api.php` 的 `writeZoneFile()` 必须在调用
  `getHashDir()` 之前校验 `$domain`（`is_string` + 域名正则）。`$domain`
  会拼进 zonedir 并作为 `$ORIGIN` 写入 zone 文件，而 `domainInit()` 直接把
  请求参数透传进来；`../` 可在 zone 目录之外递归建目录，换行还能注入 zone
  指令。

- 新增 2 条静态断言：`dnsapi.api.php` 的 Cloudflare 归属 zone 发现必须先判
  `is_array($r['result'])` 再 `reset()`，且 zone 元素必须是数组并带标量
  `id`；`rootDomainGuess()` 在候选为空时必须返回空串。前者在远端 `result`
  被改写为非数组时 `reset(string)` 抛 `TypeError`，后者 `end([])` 返回
  `false` 会绕过调用方 `$target === ''` 的「未填域名」校验，把空 zone 交给
  各 provider。

- 新增 1 条静态断言：`cdn.api.php` 必须对远端节点返回的 vhost `name` 做字符串
  校验（`delPrefix()` 的 `!is_string($vh['name'])`、`getNvhs()` 的
  `is_string($r['name'])`、`arr2ToArr1()` 的 `is_scalar($ar[$filed])`）。
  这些字段是远端 JSON，正常为字符串；若被改写成数组，`strlen(array)` 与
  `$r2[array]` 在 PHP 8 分别抛 `TypeError` 与 `Illegal offset type`。

- 新增 1 条静态断言：`cdnPrimary.api.php` 的 `get_version()` 与
  `get_vhost_info()` 必须在 `callEpanel()` 后先 `is_object($result)` 再取
  `getCode()`。`callEpanel()` 连接失败返回 `false`，但响应体无法解析为 XML
  时返回 `null`；只判 `=== false` 会让 `null->getCode()` 在 PHP 8 抛致命
  `Error`。

- 新增 1 条静态断言：`dnssync.api.php` 的失败日志必须走
  `resultLogText()`（基于 `getResult()` + `json_encode`），且不得再出现
  `implode(..., $result)`。`$result` 是 `WhmResult` 对象而非数组，PHP 8
  下 `implode(' ', $object)` 抛 `TypeError`，从节点返回非 200 时原本的
  「记录日志并返回 false」会变成整个请求 500。

- 强化 1 条静态断言：下载接口的后缀 Range（`bytes=-N`）分支必须同时把
  `$end` 固定为 `$size - 1`。原断言只检查 `start = size - N`，而实现随后
  无条件把 `end` 赋成 `N`，`start > end` 触发重置，`bytes=-4` 实际返回整个
  文件——旧断言对这种回归无感。

- 新增 1 条静态断言：`php_version_available()` 对 `<server host=… port=…>` 与
  `<server port=… host=…>` 两种属性顺序必须各自取对应的正则捕获组，并有
  `$has_server` 分支标记。原实现用 `A || B` 后统一按 `[1]=host/[2]=port` 取值，
  port 在前时把端口当主机名、`intval(主机名)=0`，误报该 PHP 版本不可用。

- 新增 1 条静态断言：`Flow` 打开 `flow.db` 后必须设置
  `PDO::ERRMODE_SILENT`。该类 `upgrade()/getMonthFlow()/getListflow()` 全按
  `prepare()/query()` 返回 false 判错，PHP 8 默认异常模式下损坏库会让构造函数
  内的 `upgrade()` 直接抛 `PDOException`，统计页/用户首页 500。

- 新增 1 条静态断言：备份/恢复的 MySQL 连接必须显式设置
  `PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT`。逐库 `flush logs` /
  `SHOW DATABASES` / `CREATE DATABASE` 全按 `query()` 返回 false 判错，PHP 8
  默认异常模式会让缺权限、库重名等预期失败中断整轮备份/恢复。

- 新增 1 条静态断言：`MysqlDbProduct` / `SqlsrvDbProduct` 的 `connect()` 必须给
  PDO 选项设置 `PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT`，`query()` 入口再兜底
  `setAttribute(...)`。两类全按 `exec()/query()` 返回 false 判错，SQL 失败不得以
  `PDOException` 击穿建站/删站。

- 新增 1 条静态断言：`FileAccess` 打开 `access.xml.db` 后必须设置
  `PDO::ERRMODE_SILENT`，与全类 `$stmt === false` / `is_object($result)` 判错
  契约一致，站点用户清空/写坏权限库时不得 500。

- 新增 1 条静态断言：`createDnsDb()` 必须捕获 `PDOException` 并检查
  `exec() === false`，失败时 `setLastError('创建 DNS 数据库失败…')` 并返回
  false；损坏/只读 dns.db 不得再击穿登录/初始化流程。

- 新增 1 条静态断言：`session.ctl.php` 首次安装与版本升级两处都必须用
  `if (!$this->upgrade_sql(...))` 中止，且不得再出现无返回值判断的
  `$this->upgrade_sql($default_db);`（否则失败后仍写版本号，升级永不重试）。

- 新增 1 条静态断言：证书台账 `pdo()` 必须把连接设为 `PDO::ERRMODE_SILENT`，
  与全文件 `=== false` 判错契约一致，避免建表失败以 `PDOException` 击穿页面。

- 新增 1 条静态断言：流量排行模板的查询条数输入框读取 `$count`，控制器必须
  有对应 `assign('count', $count)`，否则输入框恒为空、无法看出当前条数。

- 新增 1 条静态断言：`InstallAPI::executeSql()` 必须经 `execOne()` 捕获
  `PDOException`，且不得再出现 `@$pdo->exec(...)`。PHP 8 的 PDO 默认
  `ERRMODE_EXCEPTION`，`@` 只能抑制告警、吞不掉异常，升级脚本里重复列等
  预期噪声会直接 500，后面的失败分类与计数永远执行不到。

- 新增 1 条静态断言：`session.ctl.php::upgrade()` 在 `upgrade_sql()` 返回
  false 时必须提示「升级失败…版本未更新」，不得继续提示「升级完成」。

- 新增 1 条静态断言：`webftp.ctl.php::editsave()` 读取 `charset` 必须用
  `'param'` 而非 `'word'`。`'word'` 白名单 `[A-Za-z0-9_]` 不含连字符，会把
  `editfrom` 回传的 `UTF-8` 过滤成空串，随后空值检查直接报「编辑失败」，
  所有 UTF-8 文件都无法保存（GBK 文件恰好不受影响，故不易发现）。

- 新增 1 条静态断言：`webwaf.ctl.php::ensureTable()` 对 `Access::listTable()`
  返回的 `SimpleXMLElement` 节点必须按字符串比对，不得再用
  `in_array(..., true)`；严格比较恒为 false，已存在的 `!safeline_waf` 会被
  误判缺失并重复 `addTable`，内核回「表名称重名」，雷池开关永远停在
  「创建规则表失败」。

- 新增 1 条静态断言：响应内容过滤的空关键词必须在入库前被拒绝——`insertResponse()`
  对空串/纯空白返回 false，`addfilter()` 明确提示「关键词不能为空」，关键词导入
  跳过 trim 后的空行。空关键词会被 `mergeKeyword()` 拼成 `()|(kw)`，空分支
  匹配任意响应，过滤链等于对全站生效。

- 新增 2 条静态断言：`vhost.api.php::addInfo()` / `updateInfo()` 必须先写库、
  再以尽力而为的方式调用 `noticeChange()`，且返回值不得取自 reload 结果；
  断言分别限定在两个函数体内（`updateAll()` 仍有同类 return，不能全文件匹配）。

- 新增 1 条静态断言：站点添加子域名而 `*.主域` 被暂停用户占用时，解绑必须传
  实际被占用的泛域名 `$domain2`；原实现误传精确域名 `$domain`，`delInfo()`
  删除 0 行返回 false，分支直接报错。断言限定在 `$domain2 = str_replace(...)`
  之后的代码段，避免误匹配同一动作里对精确域名的正确解绑。

- 新增 8 条静态断言：`addDomains()` 判断 `vhost_domains` 必须用 `!empty()`，
  `initCommonParams()` 写 `init` 前必须 `isset()` 归一。重新同步传入的是
  vhost 行（无 `vhost_domains`），单站恢复以 `init=false` 同步（无 `init`），
  两处直接取下标在 E_ALL 下会告警；DA API 不带产品（`package` 为空）建站时
  `sync()` 必须先把配额/目录键归一再用。重复删除或 DA 删除不存在的账号时
  `del()` 必须对空站点行判空；整库备份清单（`$vh=null`）必须先判定再取
  `doc_root/name`；`VhostProduct::checkParam()` 必须按 `checkName()` 的
  `!== true` 契约返回布尔值（失败文案是非空字符串，直接布尔化恒为真）；
  建站 `sell()` 在 `sync()` 重载失败时必须回滚刚写入的站点行与绑定信息；
  删除 DNS 服务器时即使存在辅服务器，也必须继续调用 `bindInit()` 重建配置。

- 新增 4 条静态断言：`makeDbProduct()` 必须先用 `is_file()` 判断数据库产品库
  是否存在、`class_exists()` 判断类是否已定义后再 `new`；`addVhost()` 不得直接
  读取可能缺失的 `cdn/edit/passwd` 键；建站链路（`create()/insertVhost()`）对
  `create_time/doc_root/gid/uid` 先判空。

- 新增 3 条静态断言：DAO 的 `update()/insert()/insertData()` 在读取
  `MAP_TYPE` 前必须先 `isset`（未登记的字符串字段直接取下标会告警），
  `md5()` 与 `str_replace()` 的入参必须先归一为字符串。

- 新增/改写 1 条静态断言：DA API 读取 `package` 必须走 `ep_request_str()`
  且不得再套 `intval()`（产品名是非数字中文时会被截断成 0），同时保留
  `username` 原始值读取的断言。

- 新增 2 条静态断言：数据迁移主页预置 `migrate_change_uid`/`migrate_nolog`，
  迁移产品页始终赋值 `products`。

- 新增 1 条静态断言：`vhost.api.php::delInfo()` 以库删除结果为准，
  `noticeChange()` 的 reload 失败不再反转已完成的删除。

- 新增 7 条静态断言：覆盖 `S_IFDIR` 两处判重、后台恢复向导 `dir/cmd`、
  站点错误页 `info`、伪静态 `res/at`、模板环境 `msg`、主节点名称
  `local_cdn_name`、数据迁移 `vhs/scr`、管理员查站 `row/msg` 的初始化。

- 新增 1 条静态断言：域名编辑回填 `domain.info()` 对不完整的
  `server://` 回源串必须先判断 `strpos` 的 `false` 再回显原值。

- 新增 1 条静态断言：站点文件管理控制器在首次列目录前必须初始化
  `msg` / `tr`（`ls.html` 成功分支也读 `$msg` 并给行编号）。

- 新增 1 条静态断言：站点域名页必须显式初始化 `domain` / `ssl` / 普通站点
  行的 `proto`（模板深链打开时缺少这些变量会告警）。

- 新增 1 条静态断言：`sys_windows()` 计算内存占用率前必须判断
  `floatval($res['memTotal']) != 0`（WMI 无结果时 memTotal 为 0，PHP 8
  整数除零抛 `DivisionByZeroError`，管理中心首页会 500）。

- 新增 1 条静态断言：`admincron.save` 的 `name/type/cmd/cron` 必须经
  `ep_request_str(..., $_POST)` 读取，不得再出现 `isset($_POST['x']) ?
  $_POST['x']` 的原始赋值（`name` 在数组白名单内，数组会一路进入模板）。

- 新增 1 条静态断言：`WhmAPI::refreshTemplete()` 必须走
  `apicall('nodes','makeWhm')` 并使用 `new WhmCall('core.whm','list_tvh')`；
  不得再出现已删除的 `setWhmUrl()` 或单参数 `new WhmCall('list_tvh')`。

- 新增 2 条静态断言：管理员端与站点端验证码位数必须先 `intval` 并夹取
  1-20（原值来自文本框，非数字直接参与 `* 25` 在 PHP 8 抛 TypeError，
  0/负数让 `imageCreate()` 抛 ValueError，超大值耗尽内存）；两端都必须有
  `function_exists('imageCreate')` 守卫（GD 未安装时不得调用未定义函数）。

- 新增 8 条静态断言：`Control::$__out/$_tpl` 必须为实例属性（不得 `static`）；
  `Container::getObj()` 不得按引用返回；`EP_KEY_FILE` 必须在 `config.php` 之后
  定义；`getTitle()` / `getListDir()` 不得再读未初始化键 / 从 `false` 追加；
  DAO 未登记字段先判 `isset($this->MAP_TYPE[$name])`；`WhmValue` 的
  `offsetGet()/count()` 必须带 `#[\ReturnTypeWillChange]`；控制器基类必须预置
  `layout_type`；`vhost/index.php` 必须预置 `vhost` 与 `user` 模板变量。
- 新增 6 条静态断言：备份/远程备份页必须预置设置默认键；系统设置页磁盘变量
  必须先于 `settingrule` 提前返回赋值；节点表单必须用 `node_cfg_get()` 并补
  `file_encoding`、`setup_wizard`；`vhostproduct.left` 不得再派发到不存在的
  `user` 控制器；主机信息页流量/模块链接与 SSL 页状态必须有兜底；设置/登录/
  迁移/错误页的模板变量必须预置。
- 新增诊断方法：临时把 `runtime.php` 的 `error_reporting` 提到 `E_ALL`，用带
  管理员会话的脚本遍历全部只读页面；修复后除 vendored Smarty 与遗留
  `product.html`/`sell.html` 外，项目代码侧告警数为 0。

- 新增 1 条反向静态断言：全仓库不得再出现 `#^[?#]#`（分隔符 `#` 未在
  字符类内转义，正则编译失败），并断言 `ep_sso_safe_redirect()` 使用
  `/^[?#]/` 正确放行相对地址。
- 新增 1 条反向静态断言：DNS 域名添加的校验正则不得再出现 `_-.` 倒序区间；
  同时断言域名先 `strtolower` 归一（域名大小写不敏感）。
- 新增 1 条静态断言：`api/control/cdn.ctl.php` 的内部辅助
  `stdClassToArray()` 必须是 `private`（public 会被调度器当成动作，缺参即 500）。
- 新增 1 条静态断言：节点心跳 `test_dns` 的 `t` 参数必须先 `intval`
  （缺失时为 `'' - int`，PHP 8 抛 TypeError）。
- 新增 1 条静态断言：服务器列表必须为没有辅服务器的行补 `slaves = array()`
  （模板 `count($row.slaves)` 在 PHP 8 下不接受 null）。
- 新增 1 条行为断言：对不存在的表执行 `db_query(..., 'rows')` 必须返回
  `false` 而不是抛 `PDOException`（PHP 8 默认异常模式会击穿全项目
  `if (!$rows)` 守卫）。
- 新增 1 条静态断言：`webftp` 控制器自愈时必须同时回填
  `$GLOBALS['user']`（`FileAccess` 只读该全局，缺失时直接 `exit`）。
- 新增 1 条静态断言：`createDnsDb()` 必须对 `domains/records/views` 使用
  `CREATE TABLE IF NOT EXISTS`，且不得再以 `file_exists($dns_file)` 作为唯一
  建表条件（空库/半套库需能自动补齐）。
- 新增 3 条静态断言：`Flow::upgrade()` 必须按 `PRAGMA table_info` 只补缺失列
  且不得再无条件下发 `ALTER TABLE ... add column flow_cache`；用户端
  `index.ctl.php` 不得再暴露无模板的 `controltop/controlleft`。
- 新增 5 条静态断言：站点行缺失时 `index.ctl.php` 也必须为 `subtempletes`
  初始化空数组并在 `if` 外 assign（`kfinfo.html` 无条件 `count()`）；
  `.gitignore` 必须显式放行 `vhost/view/default/cache/`；页面缓存视图必须存在并
  接线开关/新增/删除；`cacheGetChain()` 必须按 kangle 属性取值（`val/url/v`）且
  初始化 `header`；`imLoginDomain()` 缺 `domain` 时必须明确拒绝。
- 新增 1 条静态断言：验证码端点不得调用 PHP 8.5 弃用的 `imagedestroy()`。
- 新增 1 条静态断言：`ShellAPI::build_vh()` 在 CLI（`framework/shell.php` 由
  cron 拉起）下必须对缺失的 `$_SERVER['SERVER_NAME']` 回退，避免告警与
  `gethostbyname(null)` 弃用。
- 新增 1 条静态断言：`control.php` / `runtime.php` / `container.php` 不得再用
  PHP 8.4 起弃用的 `trigger_error(..., E_USER_ERROR)`。
- 新增 1 条静态断言：`curl.lib.php` / `healthprobe.api.php` / `notify.api.php` /
  `dnsapi.api.php` 不得再直接调用 PHP 8.5 已弃用的 `curl_close()`（8.0 起即为
  空操作，句柄随作用域自动释放）。
- 新增 3 条静态断言：PHP 8.5 弃用的预定义局部变量 `$http_response_header` 不得
  再出现在 `whm.lib.php` / `healthprobe.api.php` / `notify.api.php`（改为
  `fopen` + `stream_get_meta_data()['wrapper_data']` 读取状态行）；`ProcessApi::daemon`
  的 typed 参数必须写成显式可空 `?array $args = null`（PHP 8.4 弃用隐式可空）；
  `CdnAPI::sync_vhost_domain` 不得把可选参数声明在必选参数之前（PHP 8 弃用）。
- 新增 3 条静态断言：`NodesAPI` 的 `makeWhm` / `makeDbProduct` / `isWindows` /
  `getInfo` 在节点配置缺失时必须返回 `false`（不得 `return trigger_error(...)`，
  其返回值为 `true`，会绕过全项目 30+ 处 `if (!$whm)` 守卫）；`checkNodes()`
  必须先归一 `$GLOBALS['node_cfg']`（否则 `array_keys(null)` 在 PHP 8 抛
  TypeError）；`RestoreAPI::shellResult()` 必须用 `is_object()` 校验
  `shell.query()` 结果（XML 解析失败返回 `null`，`null->getCode()` 致命）。
- 新增 1 条反向静态断言：控制器中不得出现 `strval(isset($_X['k']) ? ... : '')`
  这类嵌套直读（数组入参会使 `strval(array)` 告警并退化成 `"Array"`），统一走
  `ep_request_str()`。
- 新增 1 条静态断言：全新安装 `node.cfg.php` 未生成时，首次登录流程读取
  `$GLOBALS['node_cfg']['localhost']` 必须先 `isset` 归一，避免未定义全局变量告警。
- 新增 1 条静态断言：可选语言包 / 模板环境配置（`$GLOBALS['lang']`、
  `$GLOBALS['tplenv']`）缺失时，`Control::fetch()`、`setting` 保存提示与
  `TplenvAPI::setEnv()` 必须先 `isset` 归一，避免未定义全局变量告警。
- 新增 1 条静态断言：`WebappAPI::$err_msg` 与 `BackupAPI::$log_bin` 必须显式声明
  属性，防止 PHP 8.2+ 写入未声明属性触发 "Creation of dynamic property" 弃用告警。
- 新增 3 条静态断言：`Container::getInstance()` 必须声明为 `static`（否则
  `runtime.php` 静态调用在 PHP 8 抛致命 Error）、`runtime.php::microtime_float()`
  使用规范 `(float)` 转换（PHP 8.5 弃用 `(double)`）、保留域名全局变量在
  `admin` / `vhost` 两端缺省归一（防止 `array_unique(null)` 致命）。
- 新增 4 条静态断言：`mysqlDbProduct::dumpOutPassword()` 对 `query()` 返回
  `false` 与 `fetch()` 无结果的失败分支守卫；备份/恢复/迁移/CDN/节点 API
  构造时用 `array_merge` 为 `getAll()` 可选键补齐 `null` 默认；Shell 节点 API
  对 `cron_count` / `kangle_type` / `skey` 逐处 `isset` 守卫；恢复页
  `backup_save_place` 缺省 `'l'`。防止全新安装时 `getAll()` 缺键触发 PHP 8
  "Undefined array key" 告警及 `false->fetch()` 致命错误。
- 新增 2 条静态断言：面板控制器取标量字符串参数统一走 `ep_request_str()`
  （覆盖 `cdn` / `hsts` / `access` / `realip` / `certledger` 五处），并反向
  断言控制器中任何 `strval` / `trim` 直读 `$_*` 的代码行（含上一行）必须带
  `is_scalar` / `is_string` / `!is_array` 守卫，防止数组入参（`status[]=1`）
  触发 PHP 8.5 告警或 `trim(array)` 致命 TypeError。
- 新增 5 条静态断言：产品重建 `sell()` 读取站点行判空、赠送域名删除读取
  `recordid` 判空、DNS DUN 解析对 `getAll` 可选键缺失补齐默认空串、
  登录验证码配置（管理端/用户端）缺键用 `!empty` 守卫、Shell 节点 API
  `listVhost` 失败不得 `foreach(false)` 且 `local_cdn_name` 缺键用 `isset`。
- 新增 4 条静态断言：`php_precreate` 重建读取版本判空、删除站点读取
  `module` / `cron` 判空、`DbProduct::getUser` 取库名判空、CDN 节点 API
  的 `getflow` 致命 `->get()` / `sync_vhost_cdn` 的 `uid` 下标 / `list_vh`
  的 `foreach(false)` 失败分支判空。
- 新增 6 条静态断言：SSL 表单在站点行读取失败时给出明确提示且 `port` / `http2`
  判键、SSI 规则列表查询失败不得 `foreach(false)` 且 `name` 判键、
  首页与 `php` 模块对 `php_get_version()` 的 `false` 返回先判 `is_array`。
- `tests/kangle-test.sh` 的 `makeWhm` 判空扫描原用 `printf | grep -q`：脚本启用
  `set -o pipefail` 后，`grep -q` 命中即退出会让 `printf` 收到 SIGPIPE（141），
  整条管道被判为失败，随机误报「makeWhm 结果未判空」；现改为纯 `case` 匹配。
- 新增 PHP 纯函数单元测试 `tests/php/path_test.php`：覆盖路径段解析 `path_segments()` /
  `path_has_traversal()` 对 `..`、`../`、`./x`、`a..b`、`...`、`..x`、`a/../b`、
  `a\..\b` 及空串、非字符串输入的行为，并断言 `splitdir()` 与 `path_segments()` 一致。
  仓库原有测试全是 Shell 静态断言，路径处理这层此前无单测、易回归；Makefile 新增
  `php-test` 目标并接入 `make test`，`php-lint` 同步覆盖 `tests/php/`。
- 新增 `tests/php/url_test.php`：直接执行 `ep_is_public_http_url()`，覆盖 `file://` /
  `ftp://` / `user:pass@` 混淆、回环 / 私有 / 链路本地 / CGNAT / `0.0.0.0/8` 全部拒绝，
  以及公网 IP 字面量放行；用例不依赖 DNS，断言 SSRF 判定语义不被回退。
  `make php-test` 同时运行 pathguard 与 urlguard 两组单测。
- 新增监控契约回归：`dns.sh --status --json`、`security.sh --check --json`、
  `ep.sh status --json` 的输出必须能被 JSON 解析器接受（`ep.sh` 与外部监控直接
  消费这些接口，格式损坏会导致采集失败）。
- 新增 8 条静态断言：HTTP/3 与雷池探测缓存键必须是完整键名（防省略号残缺串回归）、
  产品检查结果变量初始化、站点详情产品名判空、SMTP 失败原因在关闭连接前读取、
  流量库打开失败降级、认证用户查询失败不覆盖 htpasswd、cron 查询失败不删除磁盘
  任务文件、系统信息 uptime 初始化。
- 新增 7 条静态断言：模板环境检查在 `$GLOBALS['tplenv']` 缺失时不得 `count(null)`、
  规则逐层判空、辅节点更新按 DAO 关联数组契约取单条旧记录、计划任务失败原因读取前
  判空、管理首页数据库巡检结果判空、DNS 库创建失败可降级。
- 新增 10 条静态断言：防盗链表存在性判断不得再出现 `BEGIN == DENY_PATH_TABLE`
  的恒假嵌套、规则列表与限速列表初始化、站点首页对缺失站点行判空、`module`
  动作会话读取判空、PHP 版本信息读取判空、产品编辑页站点行判空、产品动作对象判空、
  `Process::result()` 失败原因必须写回引用参数。
- 新增 10 条静态断言：DNS 服务器 / 域名 / 解析记录 DAO 对空条件调用的判空、
  `recordListByDomain` 不得再拼出 `view!='any'='any'` 链式比较、产品保存缺省
  `speed_limit` 安全、产品重名不得 `print_r` 污染响应、健康探测状态写库失败
  即中止翻转。
- 新增 6 条静态断言：流量库降级时 `getListflow` 结果变量初始化、域名页与模板
  变量页会话缺失回落数据库并判空、域名页 SSL 判断先判 `port`、MIME 列表初始化。
- 新增 10 条静态断言：`ep_vhost_user()` 存在、伪静态 / 首页 / 域名 / 模板变量 /
  SSL 五个控制器不再直接读取会话 user 行、伪静态落点基于已校验 `doc_root`、
  域名信息查询与域名占用判断判空、容量刷新读取站点额度判空。
- 新增 4 条静态断言：管理端站点删除错误信息读取判空、重设密码站点行归一为数组、
  重设数据库密码配额判断不再是恒假的 `&&` 条件、重建站点 `resync` 查询失败即中止。
- 新增 6 条静态断言：访问控制页关键字导出与内核表列表判空、过滤链名称初始化、
  IP 封禁列表始终赋值、CDN 链子节点与表列表判空。
- 新增 4 条静态断言：bind 初始化失败原因读取判空且统一走 `errMsg()`、
  从服务器节点计数判空、线路同步安装目录判空。
- 新增 4 条静态断言：产品新增与站点同步的 `last_error` 读取判空、节点页
  错误信息读取判空、恢复流程重建失败原因判空。
- 新增 4 条静态断言：产品表单会话错误判空、HSTS 概览字段与域名信息首行判空、
  域名替换分支证书绑定判空。
- 新增 3 条静态断言：防注入列表初始化、CC 防护 `doc_root` 判空、
  上传防护残链属性判空。
- 新增 4 条静态断言：回源串不完整时不再截断、绑定域名配额键判空、
  PHP 版本取值判空、PHP 模板路径判空。

### Security
- **API 签名 v2（第八轮）**：`s2 = HMAC-SHA256(方法 + 控制器 + 动作 + r +
  排序后的全部业务参数)`，截获请求后改控制器或参数都会失效；服务端优先校验
  v2，v1 默认拒绝，仅在 `EP_API_ALLOW_LEGACY_SIG=1` /
  `setting.api_allow_legacy_sig=1` 的滚动升级窗口内接受。主控、CDN `list_vh`、
  节点 `getflow` 三处调用已全部携带 v2。
- **HTTP 认证入口加固（第八轮）**：站点名/用户名白名单，拦截 `/`、`..` 与
  换行注入；`.txt` 改为临时文件 + 完整写入校验 + rename 原子替换；密码限制
  8–128 位（前后端一致）。哈希仍为 Kangle 模块要求的 `smd5`
  （`md5(pass.salt).salt`），不做破坏兼容的 bcrypt 迁移。
- **备份 / ACME 超时（第八轮）**：7z、mysqldump、acme.sh 在 Linux 下统一用
  coreutils `timeout` 包裹（备份默认 2 小时、ACME 15 分钟，可用
  `EP_BACKUP_TIMEOUT` / `EP_ACME_TIMEOUT` 覆盖），避免外部命令挂起时长期
  占用备份锁或 FPM worker。
- 通知通道（Webhook / SMTP）不再关闭 TLS 证书校验：推送正文含告警详情、Webhook
  token，SMTP 会话含邮箱口令，关闭校验会让中间人可读取或篡改。自签证书的接收端
  应导入受信 CA。`healthprobe` 仍保留关闭校验，因为其目标是用户自填的任意监控
  地址，语义上等价于浏览器访问，不承载凭据。

### Changed
- **公共脚本兼容清理**：`style/common.js` 不再定义全局 `$`，避免覆盖 jQuery；
  移除 IE / ActiveX / `document.all` 分支与未使用的 `ajax_open_url2`，按 id
  取元素统一为 `ep_id()`；`connection.js`、`webftp/utils.js` 同步移除旧浏览器
  分支；29 个模板清理 `language="javascript"` 旧属性。文件管理器改用
  `encodeURIComponent`，中文 / 日文文件名不再因 `%uXXXX` 旧编码失效。

- **原生手感与自适应（UI）**：≤1024px 改用抽屉导航，内容区占满宽度，平板
  不再被固定侧栏挤压；引入 `100dvh`、滚动条占位与动量滚动，地址栏伸缩或
  弹层开关不再引发布局跳动；触控控件去除高亮闪烁与双击缩放、补充按压缩放，
  触控设备表单统一 16px 避免 iOS 聚焦放大；登录页底部避开安全区，并补充
  主屏幕应用声明，添加到桌面后以独立窗口运行。同源整页跳转增加顶部细进度
  条（AJAX / 新窗口 / 下载自动豁免），平板抽屉展开后 Tab 焦点锁在抽屉内、
  收起时移出无障碍树，与手机端行为一致。平板 520–768px 统计卡恢复双列；
  横屏刘海的左右安全区
  覆盖正文、侧栏与登录页，横屏手机登录页优先展示表单、减小左右留白。

- **交互与响应式层（UI）**：新增公共交互层——表单提交中状态与防重复提交
  （多提交按钮只标记实际触发者，AJAX 表单被 `preventDefault` 后自动豁免）、
  轻提示与网络断开 / 5xx 兜底、弹层统一 Esc / 点击遮罩关闭与焦点锁定归还、
  背景滚动锁定、宽表键盘聚焦横向滚动、移动端侧栏展开锁定背景并在关闭后归还
  焦点；窄屏保留主题切换（仅收起文字标签与重复的「账号」入口），artDialog
  宽度收进视口，触控设备开关与弹层按钮补齐 44pt，大标题与内容区在 480px
  以下保持同一左边界。键盘用户可通过「跳到主要内容」直达 `main` 地标，
  侧栏自动把当前项滚动到可视区；移动端禁用数字串自动拨号识别。窄屏宽表
  横向滚动时冻结首列，滚动中仍能辨认行；二次确认弹层共用背景锁定与焦点
  陷阱；原生校验失败同步 `aria-invalid` 并标红，修正后即时恢复。

- **批量取域名 + 统一超时兜底**：多节点「解析检查」与 ACME 证书页改用
  `vhostinfo.getDomainMap()` 一次查询取回全部站点域名，消除逐站点查询的
  N+1；CC 防护的 `access.xml` 提到链路循环外只读一次；外部命令超时抽为
  `ep_cmd_timeout()`，统一覆盖 Docker、宿主机、站点文件管理与备份，
  Docker 守护进程或 7z/nsenter 挂起时不再长期占用 FPM worker
  （`EP_DOCKER_TIMEOUT` / `EP_HOST_TIMEOUT` / `EP_FILE_TIMEOUT` 可覆盖）。
- **Apple HIG 精修层（UI）**：统一系统字体与 38px 控件高度，辅助文字提升到
  4.5:1、控件边界提升到 3:1；表格/统计值启用等宽数字，表头保持次级层级；
  触控设备按钮/输入框 44pt、导航项 48pt；按压即时反馈（scale 0.97）并只过渡
  具体属性；顶部导航采用 88% 半透明 + 20px 模糊，并为不支持模糊、减少透明度、
  提高对比度、减少动效提供降级；下拉箭头改为主题语义色，自动填充与
  `:user-invalid` 校验在深浅色下均可读；侧栏键盘焦点改用内描边，避免被滚动
  容器裁切。
- 多节点 CDN 补齐 CDNBEST 的集中运维入口：列表页新增「全部同步」，一次调用
  `cdnPrimary::sync_all()` 把站点 / 证书 / 缓存策略推到全部辅节点；新增辅节点
  时自动创建 `cdn_<节点名>` 的 tcp 健康探测（对齐「加节点即建监控条目」），
  删除节点或停用多节点时清理其关联探测目标，避免节点已不存在仍持续报 down。
- CDN 边缘缓存对齐 CDNBEST「缓存优先 / 调试优先」：开启页面缓存时若规则表为空，
  自动写入一条默认静态资源规则（图片 / CSS / JS / 字体 / 音视频等，3600 秒，
  `static=1`），关闭缓存即调试优先（全部回源）。原实现只把 `!cache_control`
  挂到 `BEGIN`，规则为空时内核不命中任何请求，用户看到「已开启」但静态资源仍
  全部回源。已有自定义规则时保持原样，不覆盖用户配置。
- 多节点设置页聚合健康探测结果：列表直接显示每个辅节点的 `up/down`、延迟与
  最近探测时间（同一节点多个目标时优先展示 `down` 目标），并在页头提供「健康
  探测」入口，对齐 CDNBEST 的集中节点监控视图。

- `sync_all_vhost.sh` 不再硬传 `/vhs/kangle/ext/tpl_php74/php-templete.ini`：自定义
  镜像未安装该模板时 `php -c` 会直接失败，证书续期后的重载步骤随之报错。现仅在
  文件存在时传 `-c`，否则使用运行时默认配置。
- 证书自动部署失败改为走通知渠道：`apply_all_acme_certs.php` 收集「读证书失败 /
  站点目录不可用 / 临时文件写入失败 / 证书替换失败 / kangle 重载失败」，结束时
  调用 `notify::send` 推送；同一错误 24 小时内只通知一次，状态存
  `safe_dir/cert_notify_state.json`（0600），发送失败不记账、下次 cron 重试。
- 在线文件编辑改为「同目录临时文件 + rename」原子落盘：原实现 `fopen('wb')`
  先截断原文件，磁盘满或进程中断时旧内容已丢失、新内容也不完整。临时文件创建
  失败时退回原直接写，保留原文件权限位。
- 设置读取增加请求级缓存：`SettingDAO::getAll()/get()` 在同一请求内只查一次设置表，
  登录页、备份页等原先重复 `SELECT` 的入口减少数据库往返；`add()` 与
  `_setStackValue()` 写入后立即失效，保证同一请求内写后读一致。静态缓存随
  PHP 请求结束释放，不跨请求保留。
- `SettingDAO::getAll()` 在设置表为空时返回 `null`，而 29 处调用方都直接按数组取值；
  全新安装或升级后首次请求会在 PHP 8 触发 “Trying to access array offset on null”。
  现统一返回空数组，入口不再产生告警。
- 剩余数值型入参收口：`notify`、`servers`、`backup`、`flow`、`product`、`security`、
  `rewrite`、`cdn`、`webapp`、`domain`、`antisql`、`antiupload`、`whitelist`、`banip`、
  `anticc`、`ssl`、`protection`、`speed`、`cache`、`record`、`shell`、`api/control/cert`、
  `api/control/whm`、`api/control/migrate`、`api/control/cdn` 中的
  `intval/strval/trim/filterParam($_REQUEST[...])` 全部改为 `ep_request_str()` 或
  `intval(ep_request_str())`；证书 PEM 保持不 trim。至此面板自有代码（不含 Smarty）
  已无未加保护的请求参数直接读取。
- 管理端 / API 入参收口：`func`、`security`、`product`、`migrate`、`manynode`、`vhost`、
  `access`、`response`、`hostcdn`、`vhostproduct`、`bind`、`views`、`host`、`certdeploy`、
  `slave`、`setting`、`da`、`cdn` 中残留的裸赋值与 `intval($_REQUEST[...])` 改为
  `ep_request_str()`；证书/私钥 PEM 与过滤关键字关闭 trim，复选框沿用真值语义，
  数值字段保持 `intval` 入口。未定义索引告警进一步减少。
- 站点端控制器入参收口（第二批）：`session`、`ssi`、`mime`、`protection`、`speed`、
  `info`、`index`、`response`、`cdn`、`anticc`、`cache` 中残留的
  `filterParam($_REQUEST[...])` / `intval($_REQUEST[...])` / 裸赋值全部改走
  `ep_request_str()`；口令与多行白名单保留原文（关闭 trim），未定义索引告警清零。
  `tests/kangle-test.sh` 的请求层回归清单扩展到 39 个入口/控制器。
- SSRF 判定原语收敛：`ep_is_public_http_url()` 从 `framework/runtime.php` 迁到零依赖的
  `framework/lib/urlguard.php`，`runtime.php` 统一 require；行为不变，便于单测直接加载，
  也避免运行时文件继续膨胀。`tests/kangle-test.sh` 的对应断言同步指向新文件。
- 路径安全原语收敛：`framework/lib/pathguard.php` 新增 `path_is_safe_subpath()`（NUL /
  反斜杠 / `scheme://` / `..` 整段判定，允许空串与首尾斜杠），`domain.ctl.php`、
  `rewrites.ctl.php`、`vhost.api.php::copyIndexForUser()` 改为统一调用，删除三处重复
  内联判断；`tests/php/path_test.php` 增加对应单测。
- 删除 `api/control/migrate.ctl.php` 中整段复制的 `verificationSkey()`：该文件由
  `dispatch` 加载时会与 `api/index.php` 的同名函数冲突，直接 `Cannot redeclare` fatal，
  迁移 API 必 500；现只保留入口处单一实现。
- `api/index.php` 的 `whm_return()` / `$whm_call` 改为 `isset + is_scalar` 读取，数组或
  缺失参数不再产生 PHP 8 告警；`migrate.api.php` 清理 `zipVh()` 的不可达语句与空方法，
  并给 `vh` 参数补 `path_is_safe_subpath()` 校验（拼接临时目录后 `unlink`）。
- 请求层读取收敛：`framework/runtime.php` 新增 `ep_request_str($key, $default, $src, $trim)`，
  统一处理「缺失 / 数组 / 对象」入参，口令等机密字段可关闭 trim；`nodes.ctl.php` 的
  20 余处 `isset + is_scalar + trim(strval())` 与 `notify.ctl.php::param()` 全部改为调用
  该函数，删除重复三元表达式，未定义索引与数组 TypeError 告警一并消除。
- 请求层读取收敛（续）：`acmessl.ctl.php`、`api/control/dns.ctl.php`、`filemanager.ctl.php`、
  `backup.ctl.php`、`slave.ctl.php`、`api/control/cdn.ctl.php`、`vhost/control/record.ctl.php`、
  `admin/control/dnsdomain.ctl.php`、`vhostproduct.ctl.php`、`vhost.ctl.php`、
  `servers.ctl.php`、`security.ctl.php`、`manynode.ctl.php`、`vhost/control/domain.ctl.php`、
  `vhost/control/ssl.ctl.php`、`api/index.php`、`vhost/index.php`、各 `session.ctl.php`、
  `whitelist/banip`、`da/whm/cdn` 等入口与控制器共 200 余处
  `isset + is_scalar + trim(strval())` 全部改为 `ep_request_str()`
  （`dir` 保留默认 `/`，证书/私钥关闭 trim 以保留 PEM 原文，批量 IP 列表保留换行），
  数组入参与未定义索引告警一并消除；`dnsconfigSave` 的 `fields`、批量删除的 `names`
  与上传内容 `content` 仍按原始类型处理，备份恢复的 `vhost` 继续走白名单正则。
  至此全仓库该重复模式清零，`tests/kangle-test.sh` 对 30 个入口/控制器做回归断言。
- 性能：`runtime.php::__load_core()` 增加「tag + 目录 + 文件」到绝对路径的一次性缓存，
  同一请求内重复加载不再反复 `file_exists`；未命中不缓存，运行期新增的模块仍可发现。
  `tpl.php` 两处 Smarty 实例关闭 `compile_check`：模板随版本发布，缓存由 `upgrade.sh`
  与面板「清理模板缓存」统一失效，省去每个模板每次请求的 mtime stat。
- 模板回显转义：为 ACME 站点/域名、健康节点、产品名、站点名、备份 FTP 配置、节点主机端口、
  错误页 name/value、域名编辑框等来自数据库/请求的字符串补 `|escape`（Smarty 的 escape
  使用 `ENT_QUOTES`，单双引号属性上下文均安全），涉及 admin/vhost 共 15 个模板。
- 清理僵尸模块引用：删除无任何调用方的 `framework/api/money.api.php`、`admin_user.api.php`、
  `user.api.php` 与管理端从未调用的 `SessionControl::checkPassword()`（其依赖的 admin_user
  DAO 在本仓库不存在）；`crontab.api.php::runDay()`、`nodes.api.php::flush()`、
  `whm.api.php::refreshTemplete()` 改为直接读取 `$GLOBALS['node_cfg']`，移除对 nodes /
  vhosttemplete 缺失 DAO 的调用。`product.api.php` 的产品查询改走 product DAO 并映射
  `product_name` → `name`，`vhostProduct.lib.php::getInfo()` 同步改用 product DAO。

### Fixed
- **旧 iframe 导航残留**：节点列表与虚拟主机快捷入口仍带 `target='main'`，
  现代布局下点击会打开新窗口而不是当前页跳转；已移除 12 处，恢复单页导航，
  顶部进度条也不会再因新窗口跳转而空转。

- **窄屏头部入口**：≤480px 的旧规则会把主题切换与「账号」一起隐藏，手机上
  无法切换明暗主题；现仅收起文字标签与侧栏已提供的重复「账号」入口，
  主题切换按钮保持可用，触控目标仍为 44pt。

- **兼容性 / 证书可靠性 / 资源清理（第七轮）**：计划任务与面板 shell 命令
  不再硬编码 `/usr/bin/php74`，按 `php74 → php` 探测并仅在 ini 实际存在时
  追加 `-c`，兼容仅含 PHP 8 的基座；`named-checkconf` 改为仅在可执行时
  调用，避免不可执行文件阻断 DNS 同步；面板证书、ACME 证书与证书上传统一
  改为同目录临时文件 + 权限收紧 + rename 原子替换，写入失败不再删除或
  截断旧证书；清理 21 个无引用的旧文件管理器图标与 `style/busy.gif`。

- **安全 / 稳定性 / 性能全量收口（第六轮）**：面板以 root 运行时把会话目录
  收紧为 0700，阻断同机用户预置 session 文件伪造管理员；用户端 SSO 改用
  `setting.skey` 签名（原引用从未赋值的 `$GLOBALS['skey']`）；ACME hook
  token 改用 CSPRNG；FTP 设置强制 POST；节点 shell 的口令/远程主机/账号/
  库名拒绝 shell 元字符。节点与面板配置、计划任务、文件管理保存统一改为
  临时文件 + rename 原子替换，避免短写截断旧文件；目录列举支持按上限提前
  截断，并用 `is_writable` 替代逐项 `fopen` 探测；named 配置覆盖前执行
  `named-checkconf`；清理 6 个无引用控制器/空脚本/旧 JS，并修正多节点
  脚本路径的双斜杠。

- **旧版动态界面收口（第五轮 UI）**：服务器设置 artDialog 动态表单
  （`.piao_div_1/.piao_div_2/.piao_submit`）与备份测试结果块
  （`.xboxcontent`）纳入主题；辅节点「新增辅助服务器」弹层去掉模板内重复
  样式，改由主题统一提供居中、可滚动卡片；用户端连接信息表由已下线的
  `table table-bordered` 改为 `.ep-table-responsive` + `.ep-table`；命令执行
  页状态点改用主题 `ep-status-info` / `ep-status-danger`；网站列表与虚拟主机
  页删除从未显示的深蓝/墨绿消息浮层，artDialog 批量操作错误提示由白色文字
  改为语义危险色，浅色主题下不再不可见；旧版工具对话框列表 `.piao_ul`
  改由主题提供样式。

- **登录/改密页面与移动端收口（第四轮 UI）**：登录失败页
  `login_error.html` / `loginerror.html` 此前只有单张卡片却套在两列栅格
  中，页面半屏空白；补齐品牌区并统一表单布局。登录、改密、安装向导补充
  `label for`、`autocomplete` 与验证码 `alt`，浏览器自动填充和读屏可用；
  移动端 `.form-group` 改为单列，修复 640px 以下标签与输入框挤压；面包屑
  长域名省略、分页可换行；警告/成功按钮按明暗主题调整文字对比；内联
  `code` 统一为弱化底纹。

- **第三轮 UI 收口：响应式与遗留弹层**：修复 `.ep-table-responsive` 的
  后代选择器把嵌套子表也强制 `min-width:640px` 导致「辅服务器」列表撑破；
  移动端表单控件收敛为 100% 宽，修复通知/健康探测等页面内联 420/360px
  输入框横向溢出；卡片头部与操作区允许换行；任务日志弹层改用统一 modal
  组件并支持 Esc / 点击遮罩关闭；备份恢复网站选择浮层改为居中自适应并
  去掉 JS 硬编码坐标；artDialog（twitter 皮肤）补齐深色主题；图标按钮补充
  无障碍名称。

- **深色模式可读性与原生控件主题化（第二轮 UI 梳理）**：新增
  `--color-success-text` 等语义文字色并在暗色主题切换为高对比值，修复
  徽标/提示条/开关在暗色下浅色文字叠浅色背景不可读；为主题声明
  `color-scheme`，使下拉面板、日期选择器、滚动条跟随明暗；二次密码确认
  弹层改用主题变量并补充 `role=dialog/aria-modal`；备份恢复的网站选择浮层
  由深蓝/小麦色改为主题表面色；辅节点「新增辅助服务器」弹层改为居中、可
  滚动、自适应宽度，修复固定 140px 高度导致表单被裁切；HSTS 表格接入统一
  表格样式，上传提示改用主题弱化色。

- **UI 组件缺失与主题变量断链（全站整体梳理）**：补齐主题此前缺失的
  `.modal-overlay/.modal-content/.modal-header/.modal-body/.modal-footer`
  对话框样式与 `.text-muted` 辅助色，修复证书详情、HTTP 认证改密弹层无
  遮罩/无弹层样式的问题，并为弹层补充 `role="dialog"`、Esc 关闭与密码框
  类型；模板中 5 处引用的未定义变量（`--color-primary`、`--color-bg-card`、
  `--color-bg-base`、`--color-bg-hover`、`--color-green`）统一改为主题变量，修复
  文件管理链接偏蓝、深色模式弹窗白底、表单栅格 gap 失效等问题；主机安全
  开关改用正确的 `.track` 结构并在点击时补发 `change`，修复滑块点击不生效。

- **主节点拉取辅节点流量时 IPv6 节点恒失败**：`shell.api.php::sync_host_flow()`
  直接把 `$node['host']` 拼进 `http://host:port/...`，IPv6 节点会得到
  `http://2001:db8::1:3312/` 这类无法解析的地址，整轮流量同步静默失败。
  现对 IPv6 补方括号（与 `makeEpanelWhm()` 同口径），并对 `local_cdn_name`
  做 `urlencode()`，避免空格/& 截断查询串。

- **泛域名占用校验可被重复首段绕过**：`domain.ctl.php` 绑定 `a.a.com` 时用
  `str_replace()` 把首段全局替换为 `*`，得到 `*.*.com` 而非 `*.a.com`，于是
  `*.a.com` 已被他人占用也能继续绑定（`www.www.com` 同理）。改为
  `'*' . substr($domain, strpos($domain, '.'))`，只替换最左侧标签。

- **面板端口链接拼出非法地址**：管理端 phpMyAdmin（`:3313`/`:4413`）、kangle
  控制台（`:3311`）与用户端 MySQL 管理链接直接用 `ep_request_host()` 作为
  主机，而面板以 `host:3312` 访问时 HTTP_HOST 自带 `:3312`，链接变成
  `host:3312:3313` 打不开。新增 `ep_request_hostname()` 剥离原端口（IPv6
  保留方括号），上述固定端口链接统一改用。

- **应用安装的域名解析校验误判 IPv6 / 多 IP 节点**：`webapp.ctl.php` 用
  `gethostbyname($domain) != $node_ip` 判断域名是否解析到节点。该函数失败时
  原样返回输入，且只返回单个 A 记录，导致 IPv6 节点、AAAA-only 域名和多 IP
  节点的域名即使正确解析也被判为 `wrongdomain`。新增
  `ep_resolve_host_ips()`（A + AAAA，剥方括号/端口）与 `ep_host_ips_match()`
  （`inet_pton()` 归一求交），应用安装与域名页的服务器 IP 提示统一改用。

- **IPv6 过渡前缀内嵌私网 IPv4 绕过 SSRF 校验**：PHP 的
  `FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE` 只看 IPv6 字面量，不解析内嵌
  IPv4。实测 `[64:ff9b::a00:1]`（NAT64 → 10.0.0.1）、`[::7f00:1]`
  （IPv4-compatible → 127.0.0.1）、`[2002:c0a8:101::1]`（6to4 →
  192.168.1.1）均被放行。现新增 `ep_ip_is_public()`：解析出内嵌 IPv4 后按
  IPv4 规则复核；`64:ff9b:1::/48`（本地 NAT64）与 `2001:0::/32`（Teredo）
  无法安全解码，整体拒绝；内嵌公网 IPv4 仍正常放行。

- **IPv6 节点健康探测恒为 down**：`probeTcp()` 直接把 IPv6 字面量交给
  `fsockopen()`，PHP 会按 `host:port` 解析失败（`getaddrinfo ... Name or
  service not known`，errno=0）；`probeHttp()` 在未填 URL 时拼出的
  `http://::1:80/` 也不是合法地址。现统一经 `bracketedHost()` 把 IPv6
  包成 `[addr]` 后再连接/拼 URL，IPv4 与域名不受影响。

- **CDN 解析检查漏掉 IPv6 节点与 AAAA 记录**：`checkResolution()` 只把
  `FILTER_FLAG_IPV4` 的节点地址计入目标集合，IPv6 字面量随后交给
  `gethostbynamel()`（对 IPv6 恒返回 false），纯 IPv6 节点会被误报为
  「没有可用的辅节点 IP」；站点域名也只查 A 记录。现抽出 `resolveHostIps()`
  同时解析 A/AAAA，并用 `inet_pton()` 归一后比较，IPv6 的多种等价写法
  也能正确匹配。

- **公网 A + 私网 AAAA 混合解析绕过 SSRF 校验**：`ep_is_public_http_url()`
  原实现只在 A 记录为空时才查 AAAA。域名同时配置公网 A 与私网 AAAA 时，
  校验看到公网 A 就放行，而 `curl` / `wget` 默认优先使用 AAAA，实际请求会
  落到内网地址。现无条件同时收集 A 与 AAAA 并去重，抽出纯函数
  `ep_url_ips_are_public()` 要求**所有**解析结果均为公网才允许，任一私网 /
  保留 / 回环 / CGNAT 结果即整体拒绝。
- **CDN 节点列表越界页码显示空列表**：手工把 `page` 改成 999 时，
  `pageList()` 先按越界页查询得到空数组，之后才把 `$page` 改成最后一页，
  页面显示「3/3」却一条记录都没有。现回写页码后重新查询；无记录时统一
  按 1/1 展示，首页链接也不再指向 `page=0`。

- **公网 IPv6 URL 被误拒**：`parse_url()` 返回的 IPv6 host 带方括号
  （`[2606:...]`），`filter_var()` 判为非法后直接落入 DNS 分支；同时
  `ip2long()` 对 IPv6 恒为 false。结果是所有 IPv6 公网下载地址被拒绝。
  现先剥离方括号，IPv6 仅用 `FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE`
  判定并按 `continue` 跳过 IPv4 专用检查；无 A 记录时补查 AAAA。

- **CDN 解析检查误报泛域名**：`checkResolution()` 对 `*.example.com`
  直接调用 `gethostbynamel()`，该函数对通配符恒返回 false，导致每个泛解析
  域名都被计入「解析失败」。现跳过含 `*` 的记录，不再污染检查结果。

- **PHP 会话 SameSite 被空值覆盖**：`php-templete.ini` 先在 1258 行设置
  `session.cookie_samesite = Lax`，文件末尾又出现一次空的
  `session.cookie_samesite =`；php.ini 后者生效，SameSite 防护实际失效。
  统一为 `Lax`。
- **PHP 上传进度默认开启**：按 EasyPanel 上游 2026 安全预设，在
  `php-templete.ini` 与 php-fpm 容器中关闭
  `session.upload_progress.enabled`；该会话键可预测，历史上被用于
  LFI/会话注入链。
- **php-fpm 容器缺会话安全基线**：补 `session.use_strict_mode=1`、
  `session.cookie_httponly=1`、`session.cookie_samesite=Lax`。
- **kangle 全局缺少 nosniff**：回应控制统一追加
  `X-Content-Type-Options: nosniff`，避免浏览器在错误 MIME 下嗅探执行。

- **编辑辅节点清空版本/同步状态**：新增节点用 `REPLACE` 会整行重写，编辑
  区域/备用 IP 时把 `version`、`syncstatus`、`synctime` 一起清空，页面立即
  显示「失败/未检查」。编辑已有节点改走 `updateManynode`，只更新表单字段。
- **探测清理误删手工目标**：编辑节点时只应清理自动生成的
  `cdn_<节点名>[_N]`，原实现会删除所有 `node` 关联目标，管理员手工添加的
  探测项被一并删掉。
- **多 IP 健康状态被单个故障 IP 拉黑**：主备 IP 各有一条探测记录时，原逻辑
  只要存在 down 就展示 down；改为任一 IP up 即节点 up，延迟取可用线路中
  更低值。
- **IPv6 节点地址拼出非法 URL**：`makeEpanelWhm()` 直接拼
  `http://<host>:<port>/`，IPv6 需加方括号，否则连接必然失败。

- **流量库不可用时 CDN 同步/流量写入 500**：`Flow::addFlow()` 与
  `Flow::clean()` 直接解引用 `$this->pdo`，而构造函数在 flow.db 打不开
  （目录不可写、磁盘满、路径不可达）时把 pdo 置为 `false`。管理端触发
  CDN 同步（`cdnPrimary::sync_node()` → `insert_flow()`）或流量 cron 走到
  这里即抛 `Call to a member function prepare()/exec() on false`；由于
  `cdnPrimary::insert_flow()` 的 `catch (Exception)` 接不住 `Error`，整个
  同步请求变 500。现 `addFlow()`/`clean()` 先判 `is_object($this->pdo)`
  并按「本轮无流量可写」返回 false，`insert_flow()` 在 `getPdo()` 后同样
  先判对象，避免 `beginTransaction()` 解引用 false。

- **DNS 域名初始化可把 zone 目录写到站点目录之外**：`dnsdomain.ctl.php` 的
  `domainInit()` 直接把请求参数 `domain` 传给 `bind::writeZoneFile()`，而
  `writeZoneFile()` 未做域名校验就经 `getHashDir()` 拼出
  `zonedir/<md5前两位>/<domain>` 并递归 `mkdir`。由于目录创建发生在域名
  存在性查询之前，`?c=dnsdomain&a=domainInit&domain=../../../../tmp/x`
  会在 zone 目录之外创建目录；换行字符还会经 `$ORIGIN` 注入 zone 指令。
  现于 `writeZoneFile()` 入口按 `domain.api.php` 同口径校验域名（拒绝空白/
  控制字符/引号/反斜杠/斜杠/分号），非法域名直接返回失败，所有调用方
  （含 `domainInit`）统一受保护。

- **DNS 凭据探测 / TXT 记录管理遇到异常 Cloudflare 响应时 500，或空 zone 被
  直接下发给 provider**：`cf_zone_of()` 对 `zones?name=` 返回的 `result` 直接
  `reset()` 并取 `['id']`；若 `result` 非数组（兼容网关/中间设备改写响应），
  `reset(string)` 在 PHP 8 抛 `TypeError`，数组元素不是 zone 对象时取 `['id']`
  同样致命。现先校验 `is_array($r['result'])`、元素为数组且 `id` 为标量，
  结构不符则继续尝试下一候选。另 `rootDomainGuess()` 无候选时返回 `false`
  （`end([])`），而 `listRecords()` 用 `$target === ''` 判定未填域名，`false`
  会绕过校验并把空 zone 传给各 provider；现无候选统一返回空串，正常进入
  「请先填写域名」提示。

- **CDN 同步遇到远端异常 vhost 数据结构时致命，整轮同步中断**：
  `CdnAPI::delPrefix()` 对远端 `getflow2` 返回的 `$vh['name']` 直接调
  `strlen()`/`substr()`，`getNvhs()` 直接以 `$r['name']` 作数组键，
  `arr2ToArr1()` 也把非标量放进 `array_intersect()`。正常 kangle 返回字符串，
  但异常/旧版本节点可返回 `{"name":["x"]}` 之类的结构，PHP 8 下依次触发
  `TypeError: strlen(): Argument #1 ($string) must be of type string, array given`、
  `TypeError: Cannot access offset of type array on array` 与
  `Array to string conversion` 告警。现已在三个入口只接受字符串/标量
  `name`，异常条目跳过而非中断整轮同步；实测数组形态 `name` 修复前必抛
  前两个致命错误，修复后被安全跳过。

- **CDN 辅节点返回非 XML 时 `cdnPrimary` 致命，cron 全量同步被中断**：
  `CdnPrimaryAPI::get_version()` / `get_vhost_info()` 对
  `callEpanel()` 只判 `$result === false`。但 `callWhm()` 还有第二种失败：
  响应体解析不成 XML（节点重启、反代/网关返回 200 的纯文本或 HTML）时返回
  `null`。`null->getCode()` 在 PHP 8 抛
  `Error: Call to a member function getCode() on null`。`sync_node()` 由
  crontab `cdn_ctl.php` 与后台「节点管理」调用，单个异常节点即可打断整轮
  `sync_all()`。现已把两处守卫改为优先 `is_object($result)`；实测对返回
  `200` + `Bad Gateway` 文本的节点，`sync_node()` 与 `get_vhost_info()`
  均安全返回 `false`（修复前均抛上述致命错误）。

- **DNS 从节点同步失败时抛 `TypeError`，面板 500 而非如实报错**：
  `DnssyncApi::syncNodeDns()/syncNodeInit()` 在远端返回非 200 时调用
  `@implode(' ', $result)` / `@implode("\n", $result)` 记录日志，但
  `$result` 是 `WhmResult` 对象（内部才是数组），PHP 8 下 `implode()` 的
  第二参数要求 `?array`，对象直接触发
  `TypeError: implode(): Argument #2 ($array) must be of type ?array, WhmResult given`
  （`@` 抑制不了）。从节点离线、密钥错误或拒绝同步时，主节点保存解析记录
  （`writeDomainConfig → syncAllNOdeDns`）与初始化 DNS（`syncAllInit`）
  都会 500，错误提示也出不来。现新增 `resultLogText()`：取
  `getResult()` 后 `json_encode`，失败退回状态码，保证日志分支只产生字符串。

- **文件管理器下载的后缀 Range（`bytes=-N`）返回整个文件**：下载接口解析
  `Range` 时，先把 `start` 算成 `size - N`，随后又无条件执行
  `$end = intval($m[2])`（即 `N`）。除极小的文件外都会命中
  `$start > $end` 的重置分支，最终按 `start=0,end=size-1` 返回整文件。
  浏览器断点续传/分片下载发出 `bytes=-N` 时会取回错误范围（CLI 实测 16
  字节文件 `bytes=-4` 修复前返回全部 16 字节，预期仅末尾 `CDEF`）。现区分
  「有起点」与「纯后缀」两种形态：纯后缀只设置 `start`，`end` 恒为文件尾，
  不再被后续赋值覆盖。

- **`<server>` 写成 `port` 在前时 PHP 版本被误判不可用**：`php_version_available()`
  用 `preg_match(A) || preg_match(B)` 匹配两种属性顺序，但两段正则的捕获组顺序
  相反（host 在前为 `[1]=host/[2]=port`，port 在前为 `[1]=port/[2]=host`），
  后续统一按 `$host=$matches[1]; $port=intval($matches[2]);` 取值。当扩展
  `config.xml` 的 `<server>` 把 `port` 写在 `host` 前面时，host 被赋成端口号、
  `intval(主机名)=0`，`$port <= 0` 直接返回 false——即使 FPM 正在监听也显示该
  PHP 版本不可用，站点无法切换。现两个分支各取对应捕获组（本地监听端口复现：
  修复前 port-first=false / host-first=true，修复后均为 true）。

- **`flow.db` 内容损坏会让流量统计页/用户首页 500**：`Flow` 构造时打开 sqlite
  后未设错误模式（PHP 8 默认 `ERRMODE_EXCEPTION`），文件存在但内容不是数据库
  时 `new PDO()` 仍成功，构造函数内的 `upgrade()` 执行 `PRAGMA table_info` 立刻
  抛 `PDOException`（实测 `file is not a database`）；类内既有的
  `$st === false` 降级分支永远走不到。现连接后显式设为 `ERRMODE_SILENT`，
  损坏库按「无流量数据」降级。

- **备份/恢复 MySQL 连接在 PHP 8 下把预期失败放大成异常**：`backup.api.php`
  与 `restore.api.php` 的 MySQL 连接均未设错误模式（PHP 8 默认
  `ERRMODE_EXCEPTION`），而后续 `flush logs`、`SHOW DATABASES`、
  `CREATE DATABASE IF NOT EXISTS` 全按 `query() === false` 判错。缺 RELOAD
  权限、binlog 关闭、库重名等预期失败会直接抛 `PDOException`，`=== false`
  分支永远走不到，整轮备份/恢复中断。现两个连接显式设 `ERRMODE_SILENT`，
  并纠正备份类中「默认 SILENT」的过时注释。

- **数据库产品 SQL 失败会以 PDOException 击穿建站/删站**：`MysqlDbProduct` /
  `SqlsrvDbProduct` 的 `create()/remove()/password()/used()/dumpOutPassword()`
  全部依赖 `exec()/query()` 返回 false 判错，但 `connect()` 未设错误模式，PHP 8
  的 PDO 默认 `ERRMODE_EXCEPTION`。建站时库名重复、节点账号权限不足等预期失败
  会直接抛异常，调用方拿不到 false，站点创建/删除流程中断（实测注入一个异常模式
  连接后 `query(['bad sql'])` 抛 `PDOException`）。现两个 `connect()` 显式设
  `ERRMODE_SILENT`，`query()` 入口再设一次，失败按既有 false 契约友好返回。

- **站点用户写坏 `access.xml.db` 会让文件管理器整页 500**：该库位于站点目录
  内、站点用户可写；文件存在但被清空/写成垃圾时，`new PDO()` 仍成功，
  `FileAccess::list_files()/add()/del()/sync()` 的 query/prepare 在 PHP 8
  默认 `ERRMODE_EXCEPTION` 下抛 `PDOException`（实测
  `file is not a database`），原有 `if (!$result)` 降级分支永远走不到。
  现打开连接后显式设为 `ERRMODE_SILENT`，坏库按「无权限库」继续浏览。

- **升级失败仍把版本号写成最新，导致升级永不重试**：`session.ctl.php` 的登录
  安装/升级分支中，`upgrade_sql()` 返回 false 时只跳过 `writeVersion()`，但下面
  仍无条件 `daocall('setting','add', array('EASYPANEL_VERSION', ...))`，把缺列的
  库标记为最新版；下次登录走 `else` 分支，升级脚本不再执行。首次安装后的
  `$this->upgrade_sql($default_db);` 也完全忽略结果。现两处都改为失败即中止
  并明确报错，成功才写版本号。

- **损坏/只读 dns.db 会让登录或升级流程直接 500**：`UtilsAPI::createDnsDb()`
  只捕获了 `new PDO()` 的异常，建表 `exec()` 在 PHP 8 默认
  `ERRMODE_EXCEPTION` 下抛出的 `PDOException`（如 `file is not a database`）
  未捕获；若连接为 SILENT 模式，`exec()` 返回 false 时原实现又照常返回 true，
  留下缺表的半套库。实测损坏 dns.db 会抛
  `PDOException: file is not a database`。现逐条捕获异常并检查 `=== false`，
  失败统一 `setLastError('创建 DNS 数据库失败…')` 并返回 false。

- **证书台账建表/查询失败直接 500，而非提示「请先执行面板升级」**：
  `vhost/control/certledger.ctl.php` 的注释与全部 `=== false` 判错都假定 PDO
  为静默模式，但 `db_connectx()` 并未设置 `ERRMODE_SILENT`（PHP 8 默认
  `ERRMODE_EXCEPTION`）。实测 `cert_ledger` 同名视图存在时，`CREATE INDEX`
  抛 `PDOException: views may not be indexed`，`ensureTable()` 不会返回 false，
  页面直接 500。现于 `pdo()` 显式设为 SILENT，失败按原设计降级为提示文案。

- **流量排行页「查询记录数」输入框恒为空**：`admin/view/default/flow/sort.html`
  用 `{{$count}}` 回填条数，但 `flow.ctl.php::flowSort()` 只把 `$count` 用于
  查询、从未 assign。渲染实测 `value=''`，用户看不到默认/已提交的条数。
  现补 `assign('count', $count)`，与 Web 端其他列表页一致。

- **安装/升级执行 SQL 时遇到失败直接 500，且「升级失败」被显示成「升级完成」**：
  PHP 8 起 PDO 默认 `ERRMODE_EXCEPTION`，`framework/api/install.api.php::executeSql()`
  里 `@$pdo->exec($sql)` 的 `@` 只能抑制告警、吞不掉 `PDOException`。升级脚本
  重放时「重复列 / 表已存在」本来就被当作预期噪声，却会在第一条失败处抛异常，
  安装/升级页直接 500，下方的失败分类与 `$failed` 计数永远执行不到。
  现新增 `execOne()` 统一 `try/catch (PDOException)` 并按 false 返回，重复列
  仍被容忍，真实失败正常计数。同时 `session.ctl.php::upgrade()` 原来不区分
  `upgrade_sql()` 的返回值，SQL 失败也提示「升级完成」；现失败时明确提示
  「升级失败……版本未更新」，不再让用户误以为已升级。

- **网页 FTP 在线编辑无法保存 UTF-8 文件，一律提示「编辑失败」**：
  `vhost/control/webftp.ctl.php::editsave()` 用 `filterParam(..., 'word')` 读取
  `charset`，而 `'word'` 的白名单是 `[A-Za-z0-9_]`，不含连字符。`editfrom`
  返回的 `UTF-8` 被过滤成空串，紧接着的 `$charset === ''` 检查就
  `exit('编辑失败,请联系管理员.')`，编辑器里的保存按钮对绝大多数（UTF-8）
  文件无效；只有 GBK 文件恰好能通过。现改用 `'param'` 保留编码名，
  后续仍按 UTF-8 / GBK / GB2312 / BIG5 白名单严格校验。

- **已存在的雷池规则表被误判缺失，Web 安全防护永远开不起来**：
  `vhost/control/webwaf.ctl.php::ensureTable()` 用
  `in_array(self::ACTION, $tables, true)` 判断 `!safeline_waf` 是否存在，但
  `Access::listTable()` 经 `WhmResult::add($node->getName(), $node[0])` 返回的是
  `SimpleXMLElement` 节点数组，严格比较恒为 false。首次开启后表已创建，再次
  开启或重复保存都会走 `addTable()`，内核回 `status=500 表名称重名`，开关固定
  报「创建Web安全防护规则表失败」，即部署雷池后该功能仍不可用。现与
  `geoip.ctl.php` 一致，先 `(string)` 转型再逐项比对。

- **空白过滤关键词生成匹配全站响应的空分支**：`admin/control/access.ctl.php`
  的 `insertResponse()` 不校验关键词，`addfilter()` 空提交或关键词导入文件里的
  末尾换行/空行都会把空串写入 `filter` 表。`mergeKeyword()` 按 `($kw)|` 拼接后
  得到 `()|(kw)`，空分组匹配任意位置，响应过滤链对所有 `text/*` 响应生效，
  站点内容可能被整体拦截/替换。现拒绝空串与纯空白关键词，导入时跳过空行。

- **kangle 不可达时已落库的绑定/更新被报成失败，PHP 版本切换留下半套状态**：
  `vhost.api.php::addInfo()` / `updateInfo()` 在数据库写入成功后直接返回
  `noticeChange()`（reload_vh）的结果。节点配置缺失或 kangle 不可达时 reload
  返回 false，于是新建域名提示「绑定域名失败」但记录已存在，编辑域名同样误报；
  `modules/php/php.php::php_call()` 与站点 PHP 版本页在 `updateInfo()` 返回
  false 时提前返回，`moduleversion` 不再更新，而 `1,php` handler 已指向新版本，
  界面显示的版本与实际运行版本长期不一致。现以库写入结果为准，reload 仍会
  执行但不再反转已完成的写入（与 `delInfo()` 的处理一致）。

- **泛域名被暂停用户占用时无法解绑，添加子域名一直报「已被他人绑定(del)」**：
  `vhost/control/domain.ctl.php::add()` 在检测到 `*.主域` 属于另一个已暂停
  站点时，应调用 `delInfo($holder, $domain2, 0, null)` 释放该泛域名；原实现
  误传精确域名 `$domain`（如 `sub.example.com`），`vhostinfo` 中不存在该行，
  删除影响 0 行被 `delInfo()` 判为失败，分支随即 `exit('该域名已被他人绑定，
  请联系管理员(del)')`，用户既拿不到提示也永远无法绑定，泛域名持续残留。
  现改为传实际被占用的 `$domain2`，与同函数上方精确域名的解绑分支一致。

- **删除带辅服务器的 DNS 服务器后未重建 bind 配置**：`ServerAPI::serverDel()`
  在该服务器存在 `slaves` 记录时直接 `return daocall('slaves','slaveDel')`，
  跳过 `bindInit()`；已删除的 slave 声明仍留在 named 配置中，而管理端收到
  成功。现先校验 `slaveDel` 结果，再统一走 `bindInit()`，与无辅服务器分支、
  `serverUpdate()` 的行为一致。

- **建站重载失败后残留半成品站点，同名重试永远失败**：`Product::sell()` 先由
  `create()` 写入 `vhost`/`vhost_info`，再由 `sync()` 重载 kangle；节点配置缺失
  或 kangle 不可达时 `sync()` 返回 false，但站点行与绑定信息已经落库。DA API
  收到失败，站点点名却「已存在」，重试只会得到「该用户名已使用」，面板列表里
  也多出一个 kangle 从未加载的站点。现仅在 `sync()` 失败时回滚本次新建的
  `vhost` 行与 `vhost_info` 绑定（数据库不自动删除，避免误删迁移/重装场景的
  历史同名库）。

- **`VhostProduct::checkParam()` 把错误文案当成功，非法/重复站点名可继续落库**：
  `vhost.api.php::checkName()` 失败时返回错误消息字符串（如「该用户名已使用」），
  而 `checkParam()` 原样返回给 `Product::sell()` 的 `if (!$this->checkParam(...))`；
  非空字符串布尔值为真，守卫永远不生效。实际建站入口虽另有 `!== true` 预检，
  但迁移等直接调用 `sell()` 的链路仍会放行非法名（重复名最终靠 UNIQUE 约束
  失败，格式非法的名字则会真正落库）。现按其余调用方的 `!== true` 契约收敛，
  并把错误文案写入 `last_error` 供日志使用。

- **站点重新同步/单站恢复的 PHP 8 未定义键告警**：`vhostProduct.lib.php::sync()`
  在编辑站点、备份恢复、DA 改套餐等场景拿到的是 `vhost` 行，`addDomains()`
  直接读取该行不存在的 `vhost_domains` 键；单站恢复以 `init=false` 调用
  `sync()` 时，`initCommonParams()` 又直接读取不存在的 `init` 键。E_ALL 下
  每次同步都会记录 `Undefined array key`。另 `DA API` 建站可只提交
  `username/domain`（`package` 为空），`sync()` 随即读取不存在的
  `web_quota/subdir/db_quota/db_type`。以上均改为按缺失键的隐式值
  （`0`/`空串`）归一，同步参数与降级结果不变。

- **删除不存在站点时的 PHP 8 未定义键告警**：`vhost.api.php::del()` 已把缺失
  的站点行归一为 `array()`，但后面仍直接读取 `db_quota/cdn/doc_root/recordid`。
  DA API 重复删除同一账号（或删除已被并发删除的站点）时，E_ALL 下会记录
  `Undefined array key`。现统一用 `empty()/isset()` 判定，删除流程与其他
  防御分支保持一致。

- **整库备份清单写入前读取空站点参数**：`backup.api.php::writeListFile()`
  的 `$vh` 缺省为 `null`（MySQL 整库备份），却先执行 `$vh['doc_root']` 再
  判断空值；`mysql_data_dir` 未初始化时 `strlen(null)` 还是 PHP 8.1+ 弃用。
  现先判定 `$vh` 并在两分支统一 `strval()`，清单内容不变。

- **数据库产品库缺失导致建站/删站直接 500**：`nodes.api.php::makeDbProduct()`
  忽略 `load_lib()` 的失败返回，继续 `new $className()`。站点 `db_type` 为
  `sqlite`（仓库只提供 mysql/sqlsrv 实现）时 PHP 8 抛
  `Class sqliteDbProduct not found`，DA API 建站、删除带数据库的站点等请求
  全部变成「服务暂时不可用」。现先判断库文件与类是否存在，缺失时返回
  `false`，与所有调用方的 `is_object($db)` 降级约定一致。

- **DA API 建站读取缺省参数触发大量 PHP 8 告警**：`CMD_API_ACCOUNT_USER`
  只提交 `username/package/domain`，`VhostAPI::addVhost()` 及下游
  `VhostProduct::create()/sell()` 却按完整表单直接读取
  `cdn/edit/month/passwd/gid/doc_root/create_time/uid` 等键，E_ALL 下每次
  建站产生十余条 `Undefined array key` 与 `trim(null)` 弃用告警。现统一
  按缺失键的隐式值（`null` 的等价取值）归一，判定与落库结果不变。

- **产品/站点保存时的 PHP 8 告警与弃用**：`DAO::update()/insert()/insertData()`
  对 `MAP_TYPE` 未登记的字符串字段（`product_name`、`module`、`templete` 等）
  直接取下标，PHP 8 报 `Undefined array key`；可空字段（如 `vhost.passwd`）
  为 `NULL` 时 `md5(null)`、`str_replace(null, ...)` 触发 PHP 8.1+ 弃用。
  现写库前先 `isset($this->MAP_TYPE[...])`，并在 `daddslashes()` 与 MD5
  分支把非标量统一归一为空串；生成的 SQL 与原行为一致。

- **DA API 修改站点套餐永远提示 product not found**：`CMD_API_MODIFY_USER`
  把请求参数 `package` 先 `intval()` 再按产品名查询，而套餐名可以是任意字符串
  （默认产品即为「默认产品」），转成 0 后 `getProductByName(0)` 必然落空。
  同文件的 `CMD_API_ACCOUNT_USER` / `CMD_API_MANAGE_USER_PACKAGES` 均按产品名
  字符串处理。现改为直接 `ep_request_str('package')`（数组入参仍会归一为空串），
  非数字套餐名可正常匹配。

- **数据迁移页未初始化会话标志位与产品列表**：`admin/control/migrate.ctl.php`
  的构造函数只预置 `migrate_host/skey/prefix`，而 `migrate/index.html` 还直接读
  `$smarty.session.migrate_change_uid` / `migrate_nolog`，首次进入或未勾选时
  PHP 8 报 `Undefined array key`；`migrateProductFrom()` 在未配置迁移主机、
  远端返回 204 时不赋值 `$products`，`{{foreach from=$products}}` 同样告警。
  现预置这两个会话键为空串，并始终为 `$products` 赋空数组（渲染
  `{{foreachelse}}` 的「暂无数据」，与旧行为一致）。

- **删除域名在节点 reload 失败时误报失败且跳过证书清理**：
  `framework/api/vhost.api.php::delInfo()` 先删除库中记录，再把
  `noticeChange()`（节点 `reload_vh`）的返回值当作删除结果。节点配置缺失或
  reload 失败时返回 false，调用方 `vhost/control/domain.ctl.php::del()` 据此
  提示「删除域名失败」并跳过 `.crt`/`.key` 清理；而库记录其实已删，用户重试
  也找不到记录。现改为库删除成功即返回 true，reload 作为尽力而为的副作用，
  证书清理与成功提示得以正常执行。同一修正也让错误页、文件保护、MIME、SSI 的
  删除在 reload 失败时按实际库结果反馈。

- **多处在正常访问下产生「未定义变量」告警**：真实错误日志
  （`data/kangle/var/log/php-error.log`）确认以下模板在无对应数据时直接输出
  控制器从未赋值的变量，PHP 8 每次打开页面都会告警（生产 `error_reporting`
  掩盖，PHP 9 将更严格）。均改为渲染前预置空值，不改变页面展示：
  - `backup.ctl.php::restore()`：`backup/restore.html` 的 `dir` / `cmd`
    （后台「自动恢复向导」入口本就链接到不带 `dir` 的地址）。
  - `info.ctl.php::showErrorPage()`：`info/showErrorPage.html` 的 `info`。
  - `rewrite.ctl.php::rewriteFrom()`：`rewrite/rewritefrom.html` 的 `at` / `res`
    （站点尚无伪静态规则时）。
  - `tplenv.ctl.php::index()`：`tplenv.html` 的 `msg`。
  - `manynode.ctl.php::addFrom()` / `addLocalNameFrom()`：`addlocal.html` 的
    `local_cdn_name`（未配置主节点名时）。
  - `migrate.ctl.php::addFrom()`：`migrate/addfrom.html` 的 `vhs` / `scr`
    （未配置迁移主机或连接失败时）。
  - `vhost.ctl.php::showVhost()`：`vhostproduct/showVhost.html` 的 `row` / `msg`。
- **重复定义内置常量 `S_IFDIR`**：`framework/runtime.php` 与
  `framework/lib/webftp.lib.php` 都无条件 `define('S_IFDIR', 16384)`，后者在
  runtime 之后加载时触发「Constant S_IFDIR already defined, this will be an
  error in PHP 9」告警。两处均改为 `if (!defined('S_IFDIR'))` 判重，普通站点
  使用网页 FTP 时不再告警，同时保留 Windows 无该常量时的兜底。
- **域名编辑弹窗把不完整的回源串解析成乱码**：`vhost/control/domain.ctl.php`
  的 `info()`（`?c=domain&a=info`，域名修改时回填编辑框）在解析
  `server://nodes=...` 时，`strpos()` 找不到 `:` 会返回 `false`，原实现直接
  用它参与 `substr()` 的长度计算。实测 `server://nodes=1.2.3.4`（缺端口）被
  解析成 `:erver`、`server://nodes=1.2.3.4:8080`（缺 `:0:1`）被解析成
  `1.2.3.4:`，编辑框回填后保存会报「源站IP填写错误」。现与 `show()` 同口径，
  任一 `strpos` 为 `false` 时回显原始回源串，不再生成错误子目录。
- **站点文件管理首次列目录产生未定义变量告警**：`vhost/control/webftp.ctl.php`
  的 `index()` 仅在 `ls()` 失败分支赋 `msg`，且从未初始化 `tr`；而
  `webftp/ls.html` 在成功分支也会读 `$msg`（JS 弹窗）并用 `$tr` 给行编号。
  直接进入文件管理或首次成功列目录时，PHP 8 会抛未定义变量告警并渲染空值。
  现于渲染前统一 `assign('msg', '')` 与 `assign('tr', 0)`。
- **站点域名页深链打开产生未定义变量告警**：`vhost/control/domain.ctl.php`
  的 `show()` 未初始化模板所需的 `$domain.domain`；普通站点（非 CDN）行只有
  `name/value`，模板却直接读 `ssl` / `proto`；CDN 且端口不带 `s` 时顶层
  `$ssl` 也未赋值。`addForm()` 同样读取 `$domain`。深链打开页面时这些变量
  均不存在，PHP 8 告警并渲染空值。现统一预置 `domain`、`ssl`，并在非 CDN
  分支为每行补 `ssl = 0`、`proto = ''`。
- **Windows 下内存占用率可能整数除零**：`sys_windows()` 直接用
  `$res['memUsed'] / $res['memTotal']` 计算百分比。WMI 查询失败、COM
  权限不足或指标缺失时 `TotalVisibleMemorySize` 为 0，PHP 8 的整数除零是
  `DivisionByZeroError`（致命错误），而该函数由管理中心首页的 `sys_info()`
  调用，会直接白屏 500。现与 `sys_linux()` 保持一致，先判断分母再计算。
- **计划任务保存的数组入参导致 500**：`admincron.save` 直接读取
  `$_POST['name'] / type / cmd / cron` 并原样放进 `$params`。请求层为兼容
  系统设置页，把 `name` 列为数组白名单，因此 `name[]=x&type[]=...` 会一路
  进入控制器；保存校验失败回填 `admincron/from.html` 时，模板对
  `$task.name` 调用 `htmlspecialchars()`，PHP 8 收到数组直接抛
  `TypeError`，整个请求 500。现四个字段统一走 `ep_request_str(..., $_POST)`
  读取（数组/缺失退化为空串），`id` 同样先转字符串再 `intval`。
- **刷新模板必然 500**：`WhmAPI::refreshTemplete()` 仍调用已被移除的
  `WhmClient::setWhmUrl()`，且 `WhmCall` 只传了一个参数（构造函数要求
  `package` + `callName`）。只要节点配置存在，后台「刷新模板」就会依次触发
  `Call to undefined method WhmClient::setWhmUrl()`（或补上方法名后的
  `ArgumentCountError`），整个请求 500。现改走 `NodesAPI::makeWhm()`
  （内部设置 URL 与 Basic 认证）并使用 `new WhmCall('core.whm','list_tvh')`，
  与 `listSubTemplete()` 的调用方式一致；节点不可达时按原契约返回 `false`。
- **验证码位数配置非法导致登录页 500**：安全设置页的「图片字数」是自由文本，
  保存时未校验，`initImg()` 直接拿它参与 `$number * 25`。填入 `abc` 时
  PHP 8 抛 `TypeError: Unsupported operand types: string * int`；填 `0` 或
  负数时 `imageCreate()`/`imageCreateTrueColor()` 抛 `ValueError`；填入极大值
  则按 25px/字申请内存。管理员端与站点端现统一 `intval` 并夹到 1-20，
  同时补 `function_exists('imageCreate')` 守卫，GD 未安装时不再 500。
- **控制器基类每次实例化都触发弃用/通知**：`Control` 把 `$__out`、`$_tpl`
  声明为 `static`，却在构造函数里用 `$this->` 赋值。PHP 8.2+ 会产生
  「Accessing static property as non static」并额外创建动态属性（弃用），
  每个控制器、每个请求都触发。现改为实例属性；`Container::getObj()` 同时
  去掉按引用返回（返回 `false` 字面量在 PHP 8 会报
  「Only variable references should be returned by reference」）。
- **runtime.php 两处未初始化读取 + 一处 false 转数组弃用**：`EP_KEY_FILE`
  在 `config.php`（唯一写入 `$GLOBALS['safe_dir']` 的位置）之前 `define`，
  每次请求都报 `Undefined global variable $safe_dir`，常量也退化为相对路径；
  `getTitle()` 在未 `setTitle()` 时直接读 `$__core_env['title']`；
  `getListDir()` 从 `$list = false` 开始 `$list[] = ...`，PHP 8.1+ 触发
  「Automatic conversion of false to array」。现分别改为在 `config.php`
  之后定义、`isset` 判断、数组初始化（空目录仍返回 `false`，契约不变）。
- **DAO 未登记字段逐次告警**：`getFieldValue()` 直接读取
  `$this->MAP_TYPE[$name]`，而字符串字段本就不登记；`vhostinfo` 的
  `vhost/name/value/user` 等键每次取值都报 `Undefined array key`。现先
  `isset`，未登记字段按字符串转义返回（与原来的 `null & 255 === 0` 分支一致）。
- **WhmValue 加载即弃用**：覆写 `ArrayAccess::offsetGet()` 与
  `Countable::count()` 未声明兼容返回类型，PHP 8.1+ 每次加载 `whm.lib.php`
  都写一条 `Return type ... should either be compatible ... or
  #[\ReturnTypeWillChange]`。现补 `#[\ReturnTypeWillChange]`（PHP 7.x 下按
  注释解析，不破坏兼容）。
- **批量页面模板空值告警**：`common/head.html`、`foot.html` 无条件读取
  `$layout_type`；vhost 入口未 `assign('vhost')`、用户行缺失时不 `assign('user')`；
  备份页读 `$setting.backup_hour/backup_save_place/volumn_size/ftp_*`；远程备份页
  读 `webdav_*/sftp_*/s3_*`；系统设置页在 `settingrule` 缺失的提前返回分支漏赋
  磁盘变量；节点表单读 `file_encoding`、`$smarty.session.setup_wizard` 并直接
  取 `$GLOBALS['node_cfg']['localhost']['dev']`；迁移页读未初始化的
  `migrate_host/skey/prefix`；登录页读未赋值的 `$img`；SSL 页读未赋值的
  `$ssl_rewrite/$http2/certificate`；主机信息页对 `false` 的流量结果做下标运算。
  上述均按「原渲染结果不变」补默认值，项目代码侧告警清零。
- **vhostproduct.left 调用不存在的控制器**：管理端没有 `user` 控制器，原
  `dispatch('user','left')` 每次请求都会触发「文件不存在:
  admin/control/user.ctl.php」并终止输出。该动作未被任何视图引用，改为空实现。
- **SSO 相对跳转全部被拒并产生告警**：`ep_sso_safe_redirect()` 与管理端 /
  站点端 SSO 控制器的 `preg_match('#^[?#]#', $url)` 中，分隔符 `#` 出现在
  字符类内未转义，PCRE 编译失败（`Unknown modifier ']'`）并返回 `false`。
  以 `?c=...` / `#...` 开头的站内跳转因此被当成不安全地址，SSO 一律回落到
  首页；每次登录还会写一条 PHP 告警。三处统一改为 `/^[?#]/`。
- **DNS 域名添加永远失败**：`admin/control/dnsdomain.ctl.php` 的校验正则
  `[0-9a-zA-Z_-.]+?` 中 `-.` 被解析为倒序区间，`preg_match()` 编译失败返回
  `false`，任何域名都提示「域名不合法」，面板无法新增解析域名。现把 `-` 移到
  字符类末尾、顶级域长度放宽至 63，并统一转小写。
- **节点 API 内部方法可被直接调用并 500**：`api/control/cdn.ctl.php` 的
  `stdClassToArray()` 原本是 `public`，调度器把它当成一个动作；
  请求 `?c=cdn&a=stdClassToArray`（无 `arr` 参数）直接抛
  `ArgumentCountError`。现改为 `private`，顺带初始化空输入时的返回值。
- **节点心跳缺参 500**：`api/control/dns.ctl.php::test_dns()` 直接拿
  `ep_request_str('t')` 参与 `abs($t - time())`；节点未传 `t` 或传非数字时
  `'' - int` 在 PHP 8 抛 `TypeError: Unsupported operand types`，被调用方只能
  收到 500。现先 `intval`，交由原有的「时间相差超过 5 分钟」分支正常返回。
- **DNS 服务器列表在「无辅服务器」时 500**：模板对每行执行
  `count($row.slaves)`，而控制器只给有辅服务器的行追加 `slaves` 键；没有辅
  服务器（合法配置）时 `count(null)` 在 PHP 8 抛 TypeError。现先为所有行补
  空数组，再由关联数据填充。
- **SQL 失败从「可降级」变成整页 500**：`db_query()` 的契约是出错返回
  `false`（全项目数十处 `if (!$rows)` / `if (!$result)` 守卫均按此编写），
  但 PHP 8 起 PDO 默认 `ERRMODE_EXCEPTION`，缺表、缺列、锁超时都会抛
  `PDOException`，守卫全部失效。现捕获异常、记录错误信息并返回 `false`，
  恢复原有降级语义（显式 `try/catch` 的调用方行为不变）。
- **网页文件管理深链报 `doc_root is missing`**：`WebftpControl` 构造函数在会话
  缺少 `webftp_docroot` 时会从数据库重建上下文，但只写了
  `$_SESSION['webftp_docroot']`，没有回填 `$GLOBALS['user']`；而
  `FileAccess` 只读 `$GLOBALS['user']['doc_root']`，所以自愈后仍在
  `new FileAccess()` 处 `exit('doc_root is missing')`，用户看到空白提示而非
  文件列表。现从库记录回退时同步回填 `$GLOBALS['user']` 与
  `$_SESSION['user'][$vhost]`，并把「会话 user 行缺失」也纳入自愈条件，
  连续深链不再复发。
- **DNS 页面全部 500（空 dns.db 无法自愈）**：`UtilsAPI::createDnsDb()` 只在
  `dns.db` 不存在时建表，而 DAO 首次连接 SQLite 就会创建空文件；一旦这个空库
  （或上次初始化未完成留下的半套库）先出现，函数此后永远跳过，`domains` /
  `records` / `servers` / `slaves` / `views` 缺失，域名、解析、DNS 线路等页面
  持续 `PDOException: no such table`。现改为每次执行
  `CREATE TABLE IF NOT EXISTS`，已有表与数据不受影响。
- **流量统计页/用户首页第二次访问必 500**：`Flow::__construct()` 对已存在的
  `global.db` 每次都调用 `upgrade()`，而无条件执行
  `ALTER TABLE flow_* ADD COLUMN flow_cache`；`init()` 建表时已包含该列，
  PHP 8 的 PDO 默认抛异常，第二次打开页面（含用户首页的
  `getCurrentMonthFlow`）即 `PDOException: duplicate column name`。现按
  `PRAGMA table_info` 判断，仅对旧库真正缺失的列执行升级，可重复调用。
- 用户端 `IndexControl::controltop()/controlleft()` 引用的模板在本构建中不存在，
  且 `kpanel.html` 已改为直接跳转 `main`，两处均无调用方；直链访问必定
  `SmartyException` 500。删除这段无模板的遗留动作。
- **站点行缺失时用户首页 500**：`vhost/control/index.ctl.php::main()` 只有在
  `getVhost()` 返回数组时才给 `subtempletes` 赋值，而 `kfinfo.html` 无条件执行
  `count($subtempletes)`。站点已被删除但会话仍存活（或数据库行缺失）时，
  PHP 8 会抛 `TypeError: count(): Argument #1 ... null given`，用户首页直接
  500。现把 `$subtempletes` 在分支外初始化为空数组，并在渲染前统一 assign。
- **页面缓存页点击必 500**：`.gitignore` 的 `data/kangle/**/cache/` 本意是忽略
  运行期缓存目录，却把 `vhost/view/default/cache/` 这个「页面缓存」视图目录一并
  忽略，模板从未进入版本库，新装/升级后点击导航「页面缓存」必然
  `SmartyException: Unable to load template 'file:cache/cachefrom.html'`。
  现显式放行该目录并补回视图；同时修正 `cacheGetChain()`：kangle 把缓存条件
  写在元素属性里（`acl_header@val`、`acl_url@url`、`acl_file_ext@v`），原实现用
  `(string)$ch` 取文本，列表条件值恒为空；无规则时 `header` 也未初始化。
- `admin/control/dnsdomain.ctl.php::imLoginDomain()` 在缺少 `domain` 参数时
  调用 `registerRole('dns', '')`，`isRole()` 判空失败后抛出未捕获异常，直接
  500。现先拒绝空域名（与 `impLogin` 一致），不再污染错误日志。
- **全新安装建库中断**：`admin/control/kangle.sql` 为 `vhost_info` 建
  `vhost_info_name` 索引时引用了不存在的 `user` 列（该表列为
  `vhost/type/name/value/id`）。`entrypoint.sh` 使用 `sqlite3 -bail`
  初始化，遇到该错误即中止，导致其后的 `manynode`、`httpauth`、`cron`
  表与索引全部缺失。已改为按真实列建索引 `(vhost, name, type)`，并
  实测 `-bail` 下 10 张表、5 个索引全部创建成功且 `integrity_check=ok`。
- `imagedestroy()` 自 PHP 8.5 起弃用（8.0 起无效果）。移除
  `admin/control/session.ctl.php`、`vhost/control/session.ctl.php`
  验证码输出后的调用。
- `ShellAPI::build_vh()` 在 CLI 下（`framework/shell.php` 由 cron 拉起）没有
  `$_SERVER['SERVER_NAME']`：原实现直接读取产生 `Undefined array key` 告警，
  并把 `null` 传给 `gethostbyname()`（PHP 8.1 起弃用）。改为缺失时回退
  `gethostname()`，再空则 `localhost`。
- `trigger_error(..., E_USER_ERROR)` 自 PHP 8.4 起弃用。`Control::__control_exit()`
  改用 `throw new Error($msg)`，`Container::newObject()` 改用 `throw new Error(...)`，
  `runtime.php` 的 `SYS_ROOT` 缺失分支改用 `exit('未定义常量 SYS_ROOT.')`，
  保持原有致命终止语义并消除弃用。
- `CdnAPI::getCdnStr()` 中 `vhostinfo.getAll` 失败返回 `false`
  时直接 `foreach` 在 PHP 8 产生告警，统一归一为空数组。
- `VhostproductControl::editProductForm()` 产品不存在时 `return trigger_error()`
  恒返回 `true`，调度层误判成功并输出空白页，改为回到 `msg.html` 提示页。
- `curl_close()` 自 PHP 8.5 起被弃用（PHP 8.0 起已是空操作）。移除
  `framework/lib/curl.lib.php`、`framework/api/healthprobe.api.php`、
  `framework/api/notify.api.php`、`framework/api/dnsapi.api.php`、
  `framework/api/remotestorage.api.php` 中的 7 处直接调用；句柄随局部作用域
  释放，行为不变。`remotestorage.api.php` 自带的 `curl_close_safe()`（仅在
  PHP < 8.0 调用）保留。
- PHP 8.5 弃用预定义局部变量 `$http_response_header`（每次加载含该变量的文件
  即触发 `Deprecated`）。`framework/lib/whm.lib.php::callWhm()`、
  `framework/api/healthprobe.api.php` 的 HTTP 探测退路、
  `framework/api/notify.api.php::httpRequest()` 的 `allow_url_fopen` 退路改为
  `fopen` + `stream_get_meta_data($fp)['wrapper_data']` 读取状态行，行为不变
  （连接失败/正文读取与原先一致，重定向取最终状态行）。
- `framework/api/process.api.php::ProcessApi::daemon()` 使用
  `array $args = null`，PHP 8.4 起「隐式可空参数」被弃用，类加载即触发
  `Deprecated`。改为显式 `?array $args = null`，允许的取值与默认行为不变。
- `framework/api/cdn.api.php::CdnAPI::sync_vhost_domain($domain = array(), $mode)`
  把可选参数声明在必选参数之前，PHP 8.0 起弃用并隐式视为必选（默认值无效）。
  去掉无意义的默认值，与运行时实际行为一致。
- `framework/api/nodes.api.php` 的 `makeWhm()` / `makeDbProduct()` / `isWindows()` /
  `getInfo()` 在节点配置缺失（`node.cfg.php` 未生成或节点键不存在）时用
  `return trigger_error(...)` 报错，而 PHP 的 `trigger_error()` 返回 `bool true`。
  于是全项目 30+ 处 `if (!$whm)` 守卫被绕过，紧接着 `$whm->call()` /
  `$db->delTestDatabase()` / `$info['host']` 在 PHP 8 抛致命错误；`isWindows()`
  还会把缺失节点误判成 Windows，走错路径/用户列分支。现先 `isset` 归一
  `$GLOBALS['node_cfg'][$node]`，缺失时明确 `return false`。`checkNode()` 同样
  归一节点配置；`checkNodes()` 对 `$GLOBALS['node_cfg']` 直接 `array_keys()`
  在未定义时是 `array_keys(null)` TypeError，现归一为空数组。
- `framework/api/restore.api.php::shellResult()` 只判断 `shell.query()` 返回
  `=== false`，但 `WhmClient::call()` 在 XML 解析失败时返回 `null`（连接失败才是
  `false`）。`null->getCode()` 在 PHP 8 抛「Call to a member function getCode()
  on null」致命错误，整轮恢复中断且后续站点不再处理。现改用 `!is_object()`
  统一拦截 `false` / `null`，与原失败分支一致返回 `false`。
- 4 处控制器仍用 `trim(strval(isset($_REQUEST['k']) ? ... : ''))` 读取标量参数
  （`admincron.ctl.php` 的 `keyword`×2 / `msg`、`hsts.ctl.php` 的 `domain`）：
  `?k[]=x` 这类数组入参会让 `strval(array)` 告警并变成 `"Array"`，进而写入
  搜索词/提示/域名。统一改用 `ep_request_str()`（内置 `is_scalar` 守卫，数组
  退化为默认空串），标量输入行为不变。
- `admin/control/session.ctl.php` 首次登录时读取 `$GLOBALS['node_cfg']['localhost']`
  判断是否需要初始化，但全新安装的 `node.cfg.php` 要等本次登录成功后才生成，
  此时 `$GLOBALS['node_cfg']` 未定义，`is_array()` 取下标会先报
  "Undefined global variable" 再报 "array offset on null"。现先 `isset` 归一，
  初始化分支与原 `is_array(null)=false` 结果一致。
- `framework/control.php::fetch()` 直接读取 `$GLOBALS['lang'][$locale]`，而
  `$GLOBALS['lang']` 在本仓库从未被赋值（语言包不随包发布，`get_lang()` 只返回
  基础数组）。每次页面渲染都会触发 "Undefined global variable" +
  "Trying to access array offset on null" 两条告警。现加 `isset` 守卫；
  `admin/control/setting.ctl.php` 的保存失败提示同样补 `isset`（缺省空串，
  输出与原 null 拼接一致）。
- `framework/api/tplenv.api.php::setEnv()` 直接读取 `$GLOBALS['tplenv'][...]`，
  而 `tplenv.cfg.php` 不随包发布（同文件 `hasEnv()` / `getEnv()` 已守卫）。
  站点面板「设置模板环境变量」每次提交都会产生 4 条未定义变量/空下标告警；
  现与 `getEnv()` 一致先归一为空数组，行为不变。
- `framework/api/webapp.api.php::WebappAPI` 与 `framework/api/backup.api.php::BackupAPI`
  在失败/探测分支写入未声明的 `$this->err_msg` / `$this->log_bin`。PHP 8.2 起
  写入未声明属性触发 `Creation of dynamic property ... is deprecated`，且远端
  Whm 不可达时 `getInfo()` 每次都会走到该分支。现显式声明属性（`err_msg`
  初值空串、`log_bin` 无初值），行为不变。
- `framework/container.php::getInstance()` 被声明为非静态方法，但
  `runtime.php` 的 `newapi()` / `newdao()` / `BaseCall()` 均以
  `Container::getinstance()` 静态调用。PHP 8.0 起静态调用非静态方法抛出致命
  `Error: Non-static method Container::getInstance() cannot be called statically`，
  导致**所有** `daocall` / `apicall` 失败、`cdn.sh status` / `ep.sh status` 等
  CLI 及面板请求整体不可用。该方法只访问静态属性 `self::$container`，现声明为
  `public static`，单例语义与既有调用方完全兼容。
- `admin/control/domain.ctl.php` 在全新安装（无 `configs/reserv_domain.cfg.php`）
  时 `$GLOBALS['reserv_domain']` 未定义：保留域名新增/删除直接
  `array_unique(null)` 在 PHP 8 抛致命 `TypeError`，列表页 assign 与 `is_array`
  读取也报未定义变量告警。现加载配置后归一为空数组；`vhost/control/domain.ctl.php`
  读取前补 `isset` 守卫。行为与原「配置存在但为空」一致。
- `framework/runtime.php::microtime_float()` 使用 PHP 8.5 已弃用的非规范
  `(double)` 类型转换，每次请求都会写一条 `Deprecated` 日志。改为 `(float)`
  （PHP 中与 `double` 同为 float 类型，结果完全一致）。
- `setting::getAll()` 只含已配置键，而 `kangle.sql` 安装时无任何默认插入，
  备份/恢复/迁移/CDN/节点/Shell 等 API 在全新安装下直接读取
  `$this->setting['k']` 会在 PHP 8 触发 "Undefined array key" 告警（约 90 处）；
  其中 `framework/lib/mysqlDbProduct.lib.php::dumpOutPassword()` 在
  `PDO::query()` 失败返回 `false` 时直接 `->fetch()` 会抛致命 `TypeError`。
  修复：`backup.api` / `restore.api` / `migrate.api` / `migrate.ctl` /
  `cdn.api` 构造时用 `array_merge(array(<key> => null), getAll())` 补齐默认
  （键存在即静默，取值仍为 `null`，`isset` / 比较 / 算术与旧代码隐式行为完全
  一致，不改变业务逻辑）；`shell.api` 无统一构造初始化，对 `cron_count` /
  `kangle_type` / `local_cdn_name` / `skey` 逐处 `isset` 守卫；`nodes.api`
  与 `backup.ctl` 局部 `getAll()` 结果同样补齐/守卫（`backup_save_place` 缺省
  `'l'`，与 `backupremote.ctl.php` 一致）；`dumpOutPassword` 失败分支降级返回
  `false`（调用方仅写入迁移 JSON，不二次解引用）。行为保持不变。
- 数组型请求参数（如 `status[]=1`）进入 `trim(strval($_REQUEST[...]))` /
  `strval($_REQUEST[...])`：PHP 8.5 下 `strval(array)` 告警并退化成
  `"Array"`，直接 `trim(array)` 抛 `TypeError` 致 500。`api/control/cdn.ctl.php`
  （`nodename` / `vhost` 共 6 处）、`vhost/control/hsts.ctl.php`（`status` /
  `max_age`）、`admin/control/access.ctl.php`（`ip`）、
  `vhost/control/realip.ctl.php`（`status` / `header` / `custom_header`）、
  `vhost/control/certledger.ctl.php`（`certificate` PEM）统一改用
  `ep_request_str()`（内置 `isset` + `is_scalar` 守卫）；PEM 与原本不裁剪的
  字段传 `$trim = false`，行为保持不变。
- `framework/lib/product.lib.php::sell()` 重建分支在 `$suser['edit']==1` 时
  用 `getVhost()` 取旧站点行，查询失败返回 `false`，后续 `db_quota` /
  `db_type` / `db_name` 下标在 PHP 8 连续告警。现加 `is_array` 守卫，行
  缺失时跳过数据库重建判定。
- `vhost/control/domain.ctl.php` 删除赠送域名时直接取 `getVhost()` 结果的
  `recordid`：查询失败返回 `false` 时下标告警。现 `is_array` 判空后再比较。
- `framework/api/record.api.php` 的 `addDnsdunRecord` / `delDnsdunRecord` /
  `test` 直接读取 `setting::getAll()` 的 `dnsdundomain` /
  `dnsdundomainkey` 等可选键：`getAll` 只含已配置键，未配置时 PHP 8 每次
  调用都报 "Undefined array key"。现用 `array_merge` 补齐默认空串，行为不变。
- 登录验证码生成与校验（`admin/control/session.ctl.php` 与
  `vhost/control/session.ctl.php`）直接取 `getAll()` 的 `*_login_img_sum` /
  `vhost_login_img`：未配置时缺键告警。现统一用 `!empty` 守卫。
- `framework/api/shell.api.php` 的 `list_cdn_vh()` 对 `listVhost()` 结果直接
  `foreach`：查询失败返回 `false` 时 `foreach(false)` 告警；`getflow` 拼 URL
  时直接取 `local_cdn_name`，缺键告警。现分别用 `is_array` / `isset` 兜底。
- `modules/php/php.php::php_precreate()` 重建分支直接取 `get2()` 结果的
  `value`：站点未设置过 PHP 版本或查询失败时为 `false`，`$vhostinfo['value']`
  在 PHP 8 告警。现判空后回落默认版本，与首页 `phpset` 同口径。
- `framework/api/vhost.api.php::del()` 在删除站点时直接读取 `getVhost()`
  结果的 `module` / `cron`：站点行读取失败返回 `false`，下标访问告警。
  现归一为空数组并用 `isset` 逐项判键，行缺失时跳过模块与计划任务清理。
- `framework/lib/dbProduct.lib.php::getUser()` 直接取 `getVhost()` 结果的
  `db_name`：查询失败返回 `false` 时下标告警。现判空，缺失时回落用站点名作库名。
- `api/control/cdn.ctl.php` 三个废弃但可达的节点 API 入口未判空：`getflow()`
  对 `apicall` 失败返回的 `false` 直接 `->get()` 在 PHP 8 抛致命 TypeError；
  `sync_vhost_cdn()` 的 `$oldvhost['uid']`、`list_vh()` 的 `foreach ($vhs)`
  在查询失败时告警。现分别用 `is_object` / `is_array` 兜底。
- `vhost/control/ssl.ctl.php` 的 `sslForm()` 与 `domainSslForm()` 直接使用
  `getVhost()` 返回值：站点已删除或查询失败时为 `false`，`$user['port']` 等
  下标访问在 PHP 8 告警，`strpos(null,'s')` 还把「读取失败」误报成
  「账号不支持设置SSL」。现统一走 `ep_vhost_user()` 归一为数组，读取失败给出
  明确提示，`port` / `doc_root` / `http2` 逐项判键；`domainSslForm()` 顺带复用
  已归一化的 `$doc_root` 拼证书路径。
- `vhost/control/ssi.ctl.php::show()` 在 `getMap()` 查询失败（返回 `false`）时
  控制器内直接 `foreach ($maps as $map)`，PHP 8 告警且规则列表整页空白；
  同时 `$map['name']` 未判键，`substr(null, 2)` 产生弃用告警。现归一为空数组
  并逐项判键。
- `vhost/control/index.ctl.php::phpset()` 与 `modules/php/php.php::php_call()`
  把 `php_get_version()` 的结果直接传给 `array_key_exists()`：扩展目录不可读时
  该函数返回 `false`，PHP 8 抛 TypeError，切换版本直接 500。现先判 `is_array`。
- `modules/php/php.php::php_link()` 对 `php_get_version()` 结果直接 `count()`，
  失败返回 `false` 时 PHP 8 抛 TypeError 使主机信息页 500；且版本数 ≤1 时
  `$str` 从未初始化，`return $str` 产生未定义变量告警；`get2()` 失败时
  `$vhostinfo['value']` 同样告警。现统一判空并初始化 `$str`。
- `vhost/control/domain.ctl.php::show()` 解析 `server://` 回源串时直接用
  `strpos` 结果做偏移：缺少 `nodes=` 或端口段时 `$end` / `$end2` 为 `false`，
  `substr` 取到负长度，子目录显示为空、端口被拼成孤立的 `:`。现逐段判空，
  串不完整时原样展示。`addDomain()` 对 `$user['domain']` / `subdir_flag` /
  `max_subdir` 直取，站点行缺键时告警并误报「该空间不允许绑定域名」。
- `vhost/control/phpset.ctl.php::__construct()` 直接取 `get2()` 结果的
  `value`：站点未绑定 PHP 或查询失败时为 `false`，`php_name` 变空，
  `getCurrentConfigs()` 拼出 `/vhs/kangle/ext//php-templete.ini`，
  `getCurrentExtensions()` 的 `scandir` 也未判失败返回。
- `vhost/control/antisql.ctl.php::antisqlFrom()` 的 `$sql` 只在链存在时定义，
  无规则时模板 `foreach $sql` 产生未定义变量告警；现初始化并始终 assign。
- `vhost/control/anticc.ctl.php::anticcFrom()` 直接使用 `getVhost()` 结果的
  `doc_root`：站点行缺失时拼成 `'' . '/access.xml'`，读取的是文件系统根目录
  下的同名文件，CC 模式被错误回填。现站点行归一数组、目录为空时不再读取。
- `vhost/control/antiupload.ctl.php` 遍历残链时直接取 `$ch['filename']`，
  缺少该属性时 PHP 8 告警并产生空文件名条目；现判空后跳过。
- `admin/control/vhostproduct.ctl.php::addProductFrom()` 在 `?error=1` 时直接读取
  `$_SESSION['last_error']`：新增失败而 `apicall` 未写错误时该会话键不存在，
  PHP 8 告警且表单顶部显示空错误。现判空并回落到「保存失败」。
- `vhost/control/hsts.ctl.php` 的 `port_ok['ok']`、`overview['global']['enabled']`
  与 `getInfo()[0]['value']` 均为链式直取：接口返回结构缺键或 `getInfo()` 失败
  返回 `false` 时连续产生未定义下标告警，TCP 回源判断还会被跳过。现逐层判空。
  `vhost/control/domain.ctl.php::addDomain()` 的证书绑定回填分支同款
  （`$ret[0]['value']`）。
- 多处失败分支在 `$GLOBALS['last_error']` 可能未设置时直接读取，PHP 8 下把
  「Undefined array key」写进日志、覆盖真实原因：
  `vhostproduct.ctl.php::addProduct()` 上一行刚 `unset` 该全局；
  `vhostProduct.lib.php::sync()` 同样在入口清空后于 `whm->call` 失败分支拼接；
  `nodes.ctl.php` 的 DNS 测试、授权检查与 `flushconfig` 提示；
  `restore.api.php` 在 `resync()` 直接返回 `false`（站点行缺失）时打印
  `error=` 空尾。现统一先 `isset` 再取值，缺失时给出可读兜底文案。
- `admin/control/bind.ctl.php::init()` 的 7 个失败分支都直接读取
  `$GLOBALS['bind_error_msg']`：成功路径上该全局可能从未设置，PHP 8 报
  Undefined array key，真正的失败原因被一条告警取代。现统一走 `errMsg()`，
  未设置时回落到「失败」。
- `admin/control/slave.ctl.php::slaveGet()` 对 `slavesGet()` 的返回值直接
  `count()`：DAO 失败返回 `false` 时 PHP 8 抛 TypeError，节点计数接口 500；
  现先 `is_array` 再计数。
- `admin/control/views.ctl.php::viewsSync()` 把 `getBindDir()` 的 `false` 与
  `'sbin/named'` 拼接成相对路径，`file_exists` 结果不可信且会误报「请先安装
  bind」；现在目录为空时直接按未安装处理。
- 访问控制 / CDN 管理页对内核返回值的判空缺失：
  `access.ctl.php::saveFile()` 直接 `foreach` `listFilter()` 的 `false`，
  PHP 8 告警且下载到空文件；`filterr()` 与 `ip()` 对整个 `listTable()` 结果直接
  遍历，内核不可用时告警并误判「表不存在」而重复建表；`ip()` 首次进入只建表
  不赋值 `$ips`，模板遍历未定义变量；`filterFrom()` 的 `$name` 只在链里存在
  `name` 子节点时定义。`hostcdn.ctl.php::hostcdn()` 只判 `!== false`（`null` 仍会
  调 `children()`），且残链缺少 acl_src 子节点时直接取 `$c[1]['host']`，
  `addTable()` 的 `listTable()` 同样未判空。现统一归一为数组、残链逐项判空、
  `$ips` 始终赋值。
- `admin/control/vhost.ctl.php::randDbPassword()` 的配额判断写成
  `if (!$node && $node['db_quota'] == 0)`：`$node` 是数组时 `!$node` 为假直接短路，
  条件恒不成立，于是真无数据库配额的站点会走进重置分支（拿 uid=0 去改库密码）；
  而 `getVhost()` 失败返回 `false` 时，短路后又去读 `false['db_quota']`，PHP 8 告警
  且 `null == 0` 为真，把「查询失败」误报成「该产品没有数据库」。现归一为数组后
  改用 `!isset($node['db_quota']) || intval(...) == 0`。`randPassword()` 与
  `vhost.api.php::resync()` 同款：对 `getVhost()` 的 `false` 写下标触发
  PHP 8.1 的 false→array 弃用，后者还会拿缺 `name` 的残缺数组继续 `sync()`；
  现分别归一/直接返回 `false`。
- `vhost.ctl.php::del()` 失败分支直接读取 `$GLOBALS['last_error']`：未设置时 PHP 8
  告警，且前端拿不到删除失败的具体原因；现先判 `isset`。
- 站点会话中的 user 行只在 `index::main()` 写入；用户直接打开收藏的子页面或会话
  被裁剪后，`$_SESSION['user'][$vhost]` 不存在。伪静态编辑
  （`rewrites.ctl.php`）会因此把 `doc_root` 取成空串，`'' . '/.htaccess'` 的
  落点变成文件系统根目录，等于把 `/.htaccess` 写到站点目录之外；域名页、模板
  变量页、SSL 页、webftp / dbadmin / 容量刷新同样会读缺失下标并走错分支。现新增
  `ep_vhost_user()`（会话优先、缺失回落 `getVhost()` 并归一为数组），上述控制器
  统一改用；伪静态的 show/edit/del 另在 `doc_root` 为空时直接中止。
- `domain.ctl.php::info()` 对 `vhostinfo::getInfo()` 的返回值直接取 `$ret[0]`
  与 `['value']`：查询失败返回 `false` 或空数组时 PHP 8 告警；`add()` 在域名被
  占用时对 `getVhost()` 的 `false` 取 `status`，数据库异常时把「查询失败」误判成
  「未被暂停」并提示已被他人绑定。现分别判空并给出明确提示。
- `index.ctl.php::refreshDbUsed()` 直接读会话 `status` / `db_quota`：会话缺失时
  `null != 3` 成立，有数据库额度的站点会被误判为「无需刷新」；现改用
  `ep_vhost_user()` 并显式 `intval`。顺手清理 `ftp()` 中未使用的 `$user` 赋值与
  `ftpForm()` 的 `$user = $user = ...` 重复赋值。
- `Flow::getListflow()` 的 `$result` 只在 `$this->pdo` 为对象时赋值：流量库损坏
  被降级为 `pdo=false` 后，随后的 `if ($result)` 在 PHP 8 报未定义变量；现初始化为
  `false`。
- 站点域名页（`vhost/control/domain.ctl.php::show()/addForm()`）与模板变量页
  （`vhost/control/tplenv.ctl.php`）直接读取 `$_SESSION['user'][$vhost]` 及
  `cdn` / `port` / `templete` / `subtemplete` 下标：用户不经过首页直接打开子页面
  时这些键不存在，PHP 8 产生未定义下标告警，域名页还会把空会话当普通站点处理。
  现与 `index.ctl.php::top()` 一致，缺失时回落 `getVhost()` 并逐项判空。
- `vhost/control/mime.ctl.php::mimeFrom()` 的 `$mime` 只在存在规则时定义：没有任何
  MIME 规则时模板仍 `foreach $mime`，产生未定义变量告警；现初始化为空数组并始终
  assign，同时对 `value` 拆分结果逐项判空。
- `RecordsDAO::recordListByDomain()` 在 `$any=false` 时把条件拼成
  `view!='any'='any'`：SQLite 按 `(view!='any')='any'` 求值恒假，非 any 视图的
  解析记录永远查不出来，`bind.api.php::getDomainZones()` 生成的 zone 文件因此
  缺失分视图记录。现按 `$any` 直接拼完整比较表达式。
- `ServersDAO::serverGet()`、`DomainsDAO::getDomain()`、`RecordsDAO::recordList()` /
  `recordGet()` / `recordDel()` / `recordUpdate()` 在调用方传 `array()` 或只带部分
  条件键时直接读取 `['server']` / `['name']` / `['domain']` / `['id']`：管理端
  「DNS 服务器列表」「重建全部 zone」等入口每次请求都产生 PHP 8 未定义下标告警。
  现统一归一为数组并逐项判空。
- `ProductDAO::addProduct()` 对缺失的 `speed_limit` 直接相乘，PHP 8 告警且把 null
  当 0 写库；现先判 `isset`。`VhostproductAPI::add()` 对缺失的 `product_name` /
  `cdn` 直接取下标，并在产品重名时 `print_r($last_error)` 输出到响应体——控制器
  随后 `header('Location')` 因输出已开始而失败，重名页面变成空白；现补参数判空并
  移除 `print_r`，错误统一经 `last_error` 传递。
- `HealthprobeApi::applyResult()` 忽略 `healthnode::save()` 的返回值：状态写库失败
  （库锁/磁盘满/表不可写）时仍按「已翻转」写事件并发通知，下一轮读到的还是旧
  `errcount`，同一翻转每分钟重复一次，事件表与通知渠道被持续刷屏。现状态未落库
  即中止本轮翻转副作用。
- 站点防盗链（`vhost/control/protection.ctl.php`）的 `addProtectionTable()` 先判断
  `$table == BEGIN` 再在其中判断 `$table == DENY_PATH_TABLE`，两个常量不相等，嵌套
  条件永远为假：每次打开防盗链页都会重复 `addTable(BEGIN)` 与
  `addTable(DENY_PATH_TABLE)`，向 access 配置反复追加同名表。现直接判断目标表是否
  存在。`addProtectionTableFrom()` 的 `$paths` 未初始化，无规则或读取失败时模板仍
  会遍历，PHP 8 产生未定义变量告警，现初始化为空数组。
- `vhost/control/speed.ctl.php::speedFrom()` 的 `$sp` 只在读到访问链时定义，且赋值
  语句也在 `if ($result)` 内：无任何限速规则时模板 `foreach $sp` 读取未定义变量。
  现统一初始化为空数组并始终 assign。
- `vhost/control/index.ctl.php::main()` 对站点已被删除（`getVhost()` 返回 `false`）
  的情况直接执行 `$user['node'] = 'localhost'`：PHP 8.1+ 报「Automatic conversion of
  false to array」弃用，随后 `if ($user)` 又因转化出的数组为真继续执行，把只有
  `node` 的空记录写回会话并影响后续请求。现仅当 `$user` 为数组时才设置。
  `module()` 与 `phpset()` 同样补判空：前者直接读取会话中可能不存在的 `user` 行，
  后者对 `vhostinfo::get2()` 的 `false` 取 `value` 并拼出 `PHP-.` 伪版本号。
- `admin/control/product.ctl.php`：编辑站点时对 `getVhost()` 的 `false` 取
  `product_id`；`addExpireTime()` / `upgrade()` 直接解引用 `newProduct()` 的返回值，
  且 `upgrade()` 把任意请求类型拼成类名 `new`，空类型会实例化抽象类 `Product`、
  未知类型命中不存在的类，均为未捕获 `Error`（整页 500）。现分别判空并把类型收敛
  为 `vhost`，`upgrade()` 捕获 `Throwable` 后按失败提示处理。
- `Process::result()` 在 `proc_open()` 返回非资源时只把原因写进局部拷贝 `$stderr`，
  引用参数 `$err` 保持为空，恢复流程打印 `stderr=` 后没有任何失败原因；现写回
  `$err`。
- `TplenvAPI::hasEnv()` / `getEnv()` 直接读取 `$GLOBALS['tplenv'][$templete]`：
  `tplenv.cfg.php` 未随本仓库发布，全局数组通常不存在，`count(null)` 在 PHP 8
  抛 `TypeError`，站点面板首页（`vhost/control/index.ctl.php::top`）整页 500。
  现配置缺失时归一为空数组，模板名非标量也安全降级。`checkEnv()` 同步逐层判空，
  缺失规则返回 `ENV_CHECK_NOT_FOUND`，规则 `value` 结构不完整时按校验失败处理，
  不再出现未定义下标与 `count(null)`。
- `SlaveAPI::slaveUpdate()` 调用 `slavesGet()` 时传了两个位置参数，但该方法只接受
  `array('server'=>..., 'slave'=>...)` 关联数组：条件被忽略后返回全部辅节点列表，
  随后 `$slave['ns']` 读不到，比较恒为不等，每次保存都会多做一次 named 重建并产生
  PHP 8 未定义下标告警。现按 DAO 契约取单条旧记录并判空。
- `admin/control/func.ctl.php::resetCrontab()` 先 `unset($GLOBALS['cmd_run_error'])`，
  失败分支又直接读取该全局，PHP 8 报未定义下标且错误详情丢失；现读取前判空。
- `admin/control/index.ctl.php::main()` 对 `daocall('vhost','isok')` 的返回值直接取
  `['integrity_check']`：巡检查询失败返回 `false` 时产生 PHP 8 告警；现先判数组与键。
- `UtilsAPI::createDnsDb()` 在 `safe_dir` 不可写或 sqlite 扩展缺失时 `new PDO()`
  抛 `PDOException`，而该函数在登录/初始化流程中调用，会打断整个请求；现捕获异常、
  记录失败原因并返回 `false`。
- `http3.api.php` 与 `webwaf.api.php` 的探测缓存键常量被写成了含 U+2026 省略号的
  残缺串（`http3_sup…ache` / `safeli…ache`），与文件头注释及运维清缓存使用的
  真实键名不一致：缓存读写的虽然是同一个错误键，但按文档键名清理/排查永远命中
  不到，且键名带非 ASCII 字符易被 SQL 层二次转义。现恢复为
  `http3_support_cache` / `safeline_probe_cache`。
- `admin/control/product.ctl.php::check()` 只在 `product_type==vhost` 分支给
  `$result` 赋值，其它类型直接读取未定义变量，PHP 8 每次请求产生告警；现先初始化为
  `false` 并补 `break`。
- `admin/control/vhost.ctl.php::getUser()` 对 `getVhostProduct()` 的返回值直接取
  `['name']`：产品被删除后该方法返回 `false`，PHP 8 触发「Trying to access array
  offset on bool」，站点详情页出现告警；现先判数组与键存在。
- `notify.api.php::sendSmtp()` 在 `fclose($fp)` 之后才调用 `smtpLastError($fp)`：
  已关闭的资源传给 `stream_get_meta_data()` 在 PHP 8 抛 `TypeError`，超时/欢迎语
  失败的真实原因被吞成通用「发送异常」；现在关闭连接前读取超时标记。
- `framework/lib/flow.lib.php` 构造函数直接 `new PDO()`：流量库文件损坏或目录不
  可写时抛 `PDOException`，流量统计页与依赖流量数据的入口整页 fatal。现捕获异常并
  把 `$this->pdo` 置为 `false`（本类各方法本就按 `is_object($this->pdo)` 判空），
  降级为「无流量数据」。
- `HttpauthAPI::sync()` 未校验 `daocall('httpauth','getAll')` 的返回值：DAO 查询
  失败返回 `false` 时 `foreach` 空转并把站点 `.htpasswd` 覆盖成空文件，数据库短暂
  异常会让该站点全部 HTTP 认证用户被锁在门外；现查询失败直接返回错误，不改写文件。
- `CronAPI::sync()` 把 `daocall('cron','get')` 返回的 `false`（查询失败）与「确实
  没有任务」混为一谈，都会 `unlinkCronFile()`；数据库抖动会误删磁盘上的站点 cron
  XML，计划任务在下次编辑前全部停摆。现仅对空数组执行删除，查询失败时保留文件并报错。
- `sysinfo.lib.php` 的 `sys_linux()` / `sys_windows()` 在开机不足 1 小时（days 与
  hours 都为 0）时直接对未初始化的 `$res['uptime']` 执行 `.=`，PHP 8 产生未定义
  变量/下标告警；现先初始化为空串。`sys_info()` 在未知平台返回未定义的 `$sysInfo`，
  一并改为 `false`。
- `VhostDAO::expireUser()` 用 `expire_time2 <NOW()` 关停到期站点：该列存的是
  unix 时间戳，SQLite 又没有 `NOW()` 函数，整条 UPDATE 直接失败，到期站点永远
  不会被关停；现改为与 `time()` 比较，并限定 `expire_time2 > 0`。
- `VhostDAO::getListvhost()` 的字段变量拼成 `$fieids`：`db_use` / `flow_limit`
  两个分支都读取未定义变量，PHP 8 每次调用都产生告警，且 `select(null)` 退化为
  全字段查询；现改正拼写并显式初始化 `$fields/$where`。
- `ShellAPI::check_db_used()` 对 `getListvhost()` 的返回值直接 `count()`：DAO
  查询失败返回 `false`，PHP 8 抛 `count(): Argument #1 must be Countable|array`，
  数据库配额巡检任务整轮中断；现先 `is_array` 判定。
- `VhostDAO::addMonth()` 在站点不存在/查询失败（`select()` 返回 `false`）时
  仍取 `$result['expire_time2']`，产生 PHP 8 告警；现先判数组。`updateSyncseq()`
  的站点名补 `daddslashes()`，与同文件其它写库方法口径一致。
- `DAO::selectPage()` 与 `CronDAO::getCount()` 在 COUNT 查询失败时直接取
  `['count']`：PHP 8 告警且计数为 null，分页页数/任务配额判断随之失真；
  现回退为 `0`。
- `whm.lib.php::parseWhmNode()` 在 XML 文本/空白节点上 `continue` 却没有推进
  `$i`，`while` 会停在同一节点无限空转，面板请求一直挂到超时；现先自增再判断
  节点类型，并对 `DOMNodeList::item()` 返回 `null` 先判空。`WhmValue::offsetGet()`
  缺键时返回 `null`，消除 PHP 8 未定义下标告警。
- `whmdom.lib.php` 同类问题一并修复：响应缺少 `<result>` 节点时不再对 `null`
  解引用 `attributes`（PHP 8 致命）；遍历循环先推进下标；`WhmdomResult::get()`
  缺节点返回 `false`、`getAll()` 返回空数组，不再对非数组执行下标/`count()`；
  `WHM_CALL_METHOD` 重复定义加 `defined()` 保护。
- 站点文件权限库 `access.xml.db` 位于站点目录内，站点用户可改写或改权限；
  `FileAccess` 构造时 `new PDO()` 抛 `PDOException` 会让以 root 运行的面板直接
  500。现捕获异常降级为「无权限库」继续浏览文件，`add/del/sync/sync_access`
  在无 PDO 时安全返回失败。
- WHM 客户端在连接失败时返回 `false`、XML 解析失败时返回 `null`，但迁移控制器
  （添加/查询/完成/产品迁移）、站点 shell 查询、`migrate.api.php::whmShell()` 与
  `whm_return2()` 只判 `false`：`null` 落入对象分支后解引用 `->getCode()` / `->status`
  在 PHP 8 抛致命错误，接口只得到截断的 500。现统一用 `is_object()` 判定，
  失败返回可读状态码。
- 迁移控制器解析远端 `vh` 数据时直接读取 `$vhs['vh']['name']`：远端返回体缺失或
  损坏会产生未定义下标，拼出的空前缀站点名一路传到建站与 `unlink`。现先校验结构，
  不完整时中止并提示「远端返回数据不完整」；模板名/产品 ID/数据库口令/域名列表
  也改为缺字段时安全降级。产品列表接口原用 `$result != 204` 比较对象（恒为真），
  已改为按 `getCode()` 判断并初始化结果数组。
- 多处 `apicall('nodes','makeWhm')` 结果未判空即 `->call()`：`shell.api.php` 的
  `whmshell()/query()/terminate()`、`vhost.api.php` 的 `getflow()/rebootProcess()`、
  `noticeChange()/sqliteUpdateVirtualHost()/del()/setSystemFile()`、`cdn.api.php`、
  `utils.api.php`、`webapp.api.php`、`access.lib.php`、`vhostProduct.lib.php`、
  站点 `capability/indexfile/webftp` 控制器与备份授权检查。节点配置缺失时
  直接致命，现统一判空并返回失败（`Access` 类在 `call()/replaceChain()` 入口判空）。
- 数据库连接失败时，WHM `getDbUsed()`、站点 `refreshDbUsed()` 与节点
  `delMysqlTestDatabase()` 仍直接调用 `false->used()` / `false->delTestDatabase()`，
  PHP 8 抛致命错误，容量查询、解封刷新和测试库清理只得到截断响应。现统一先校验
  连接结果，分别返回 WHM 500、可读失败提示或 `false`。
- 迁移完成接口在站点名缺失或非法时调用 `whm_return2(500)`；该函数只接受布尔值或
  `WhmResult`，整数会落入对象分支并解引用 `$whmResult->status`，原本的参数错误响应
  反而变成 PHP 8 致命错误。现改用 `whm_return(500)`。
- `getKangleInfo()` / `getWhmInfo()` 把字符串 `info` 误传为 WHM 超时秒数；PHP 8 与
  PHP 7 对数值和非数值字符串的比较结果不同，还会把非数值写入流超时配置。现统一
  使用 10 秒数值超时。
- WHM `list_vhost()` 在没有任何站点时读取未初始化的 `$v`，产生未定义变量告警并返回
  JSON `null`，调用方按数组解析会失败。现初始化为空数组，空结果稳定返回 `[]`。
- 节点缺配置时 `NodesAPI::makeWhm()` 返回 `false`，`reboot()`、`init()` 与 WHM 代理
  `proxy_call()` 仍直接 `->call()`，PHP 8 抛「Call to a member function call() on
  bool」，重启/初始化/代理接口直接 500。现统一判空并返回失败。
- 迁移流程 `migrate.ctl.php` 取本地模板列表时未判 `$whm->call()` 结果：连接失败
  `false->getAll()` 在 PHP 8 致命，迁移中断且前端只得到空 500。现先判空并给出
  「获取模板失败」。
- 站点端应用市场（`webapp.ctl.php`）多处直接解引用 `makeWhm()` / `call()` 的返回值：
  节点配置缺失或握手失败时它们返回 `false`，`$whm->call()` 与 `false->getCode()`
  在 PHP 8 抛致命错误，安装/卸载/查询接口只返回截断的 XML。现统一判空，
  失败时返回 `code='500'` 的完整 XML。
- `webapp.ctl.php` 的 `appid/appname/appver/domain/dir` 直接 `strval($_REQUEST[...])`：
  `?appid[]=x` 这类数组入参会触发「Array to string conversion」告警，告警文本混进
  `text/xml` 响应会破坏前端 XML 解析。现统一走 `ep_request_str()`。
- `ShellAPI::sync_localhost_flow()` / `ShellAPI::insert_flow()` 与 DAO 基类
  `DataBase::execute()` 把带默认值的参数声明在必填参数之前，PHP 8 在加载文件时即
  输出「Optional parameter declared before required parameter」弃用提示，且调用
  语义被隐式改成必填。现按必填/可选顺序重排，函数体与调用点行为不变。
- 站点恢复 `restoreWeb()` 直接调用 `apicall('shell','whmshell')` 的返回值：该方法在
  建连 / 构造 WhmCall 失败时返回 `false`，PHP 8 下 `$result->get('session')` 抛
  「Call to a member function get() on bool」致命错误，整轮恢复中断，后续站点不再
  处理，且 `restoreCompetence()` 不执行，已恢复文件属主停留在 root。现校验返回值，
  失败站点计入 `$failed` 并继续处理下一个。
- 独立整库备份（`backupMysqlSingleFull()`）的 `mysqli_connect()` 未传 `db_port`，
  数据库监听非 3306 端口时整库独立备份直接报「不能连接数据库」，而同一轮 PDO
  分支却是通的。现与 PDO 分支同口径，仅在端口大于 0 时传入，并回显
  `mysqli_connect_error()` 便于定位。
- 后台文本编辑器 `readFile()` 先 `filesize()` 判定上限再 `file_get_contents()` 全量
  读取，两步之间站点用户可把文件迅速写大，以 root 运行的面板会把数 GB 内容读入
  内存（OOM）。现读取时直接限长 `MAX_READ + 1`，读取后再复核实际长度。
- `CdnAPI::insert_flow()` 把带默认值的 `$vhs` 声明在必填参数 `$hour` 之前，PHP 8
  视为「可选参数隐式转为必填」并产生弃用提示，且调用语义容易漂移；现移除该默认值。
- `Process::result()` 的 `$err` 改为带默认值：它在带默认值的参数之后声明，PHP 7.1+
  会把前面几个参数一并视为必填。`backupMysqlSingleInc` 只传 2 个实参、`mysqlIncOne`
  只传 5 个，在 PHP 7.4/8 下都抛 `ArgumentCountError`——独立数据库的增量备份与
  恢复每条库都在此中断，且 PHP 5 时代只产生 warning，升级后才暴露。现补默认值并
  给两处调用补齐实参，stderr 也按同文件其它调用统一回显到任务日志。
- 分片上传的临时目录在中断后不再永久残留：原逻辑只在「最后一片到达」时清理，
  浏览器关闭 / 网络中断 / 进程被杀都会把已落盘分片留在 `safe_dir` 下，多次中断的
  大文件上传可累积占用数 GB。现每次分片上传顺带清理 24 小时未更新的同级目录，
  活跃上传与当前目录显式排除。
- 上传不再接受半截文件：`UPLOAD_ERR_PARTIAL` 时 `tmp_name` 仍是有效上传文件，
  `is_uploaded_file()` 会放行，后台单分片上传随后 `rename` 覆盖原文件并回报成功，
  原文件被无声截断。管理端上传与站点上传均改为先校验 `$_FILES[...]['error']`，
  非 `UPLOAD_ERR_OK` 直接拒绝。
- 站点上传 `my_copy_upfile()` 遇到 `fwrite` 短写只 `break`，随后仍 `return true`：
  磁盘满 / 配额超限时文件被静默截断，面板仍提示上传成功。现逐次核对实际写入
  字节数，任何一次未写满即返回失败。
- 恢复流程的 MySQL 连接在 `db_port` 为空串时拼出 `;port=`，PDO 抛 invalid
  specifier，整轮恢复在连接阶段失败（备份侧已按此修复，恢复侧此前遗漏）。
  现与备份同口径，只在端口大于 0 时拼接。
- 站点文件属性（`FileAccess`）的 `file` 参数经 `filterParam('param')` 不处理
  `..`，会拼进 `doc_root` 生成 kangle ACL 路径，可指向站点外。入口改用
  `trimdir()` 按整段弹掉回溯段；`sync_access()` 再从被站点用户可改写的
  `access.xml.db` 读记录时二次归一化并拒绝 NUL。
- 站点文件管理器 PHP 8 告警清零：属性表为空时 `list_files()` 返回未定义变量、
  `ls()` 直接读取未设置的属性键、`getClip()` 读取未初始化的会话键，均改为
  先判定再取值。
- 站点恢复（`restoreWeb`）忽略清单解包 `exec` 的退出码，且清单文件缺失时只
  `continue` 不计失败：备份包损坏 / 密码错误时站点实际未被恢复，最终仍按
  `$failed === 0` 报「完成」。现解包失败与清单缺失都计入失败，恢复结果可信。
- 站点备份 `backupWeb()` 的 `chdir($doc_root)` 未校验：清单内是相对站点根的
  路径，切换失败时 7z 会以上一个工作目录（甚至 `/`）为基准打包，生成错误或
  缺失的备份。现切换失败立即中止并清理已写清单。
- 系统计划任务日志轮转存在并发丢行：追加用 `FILE_APPEND|LOCK_EX`，随后另起
  一次加锁读取末尾再截断重写，两步之间其它进程（手动运行与 cron 可能并发）
  追加的内容会被截断丢掉。现追加与轮转在同一 `flock` 临界区内完成，读取日志
  改用共享锁，避免读到轮转中途的截断内容。
- 首次安装时 `install.lock` 尚不存在，`getInstallVersion()` 直接读 `$line[0]`
  触发未定义下标并在 PHP 8.1+ 对 `trim(null)` 产生弃用提示。现先判定数组与
  下标再取值。
- 文件下载把后缀 Range（`bytes=-N`，表示最后 N 字节）当成 `start=0,end=N`，
  返回的是文件开头而非结尾，内容完全错误。现按 `max(0, size-N)` 计算起点。
- WHM 结果读取（`WhmResult::get()/getAll()`、`WhmClient::get()`）直接取不存在
  的节点下标，失败响应只有 `status` 时每个调用点都产生 PHP 8 告警；现统一
  先 `isset` 判定，缺节点返回 `false` / 空数组。
- 文件下载 `download()` 先发送 `Content-Length` / `206` 响应头，之后才 `fopen()`
  并 `fseek()`：文件在两次 stat 之间被删除时，客户端按已声明的长度等待一个永远
  不会到来的响应体；`fseek()` 失败也会在错误的偏移输出。现先打开并定位成功再发
  响应头；流式循环按 `strlen($buf)` 计入实际发送字节，文件被截断时不会虚报。
- 网站备份的递归扫描 `listFileEx()` 跟随符号链接：站点用户对自己目录有写权限，
  可建 `doc_root/x -> /`，以 root 运行的备份会递归读取整个文件系统；软链成环时
  还会无限循环并撑爆备份盘。现用 `is_link()` 跳过软链并逐条记录，避免生成
  「成功但缺内容」的备份。
- `Process::result()` 只在 `$stdout` / `$stderr` 为真时才读取对应管道：恢复流程
  以 `null` 传入 stdout 后，子进程输出（7z 解出的 SQL）很快写满约 64KB 的管道
  缓冲区而阻塞，`proc_close()` 永久等待，大数据库恢复直接卡死；stdin 无内容时
  也不关闭，长期运行会泄漏 fd。现无条件排空并关闭三个管道。
- `Process::result()` 读取子进程管道时把 `$stdout` 误写成 `run()` 的
  `$stdout_file`（本方法内不存在），且两处 `fread()` 未传长度。PHP 5 下只是
  警告并读到空串，PHP 8 直接抛 `ArgumentCountError`——恢复流程调用
  `result(..., '-', $stderr)` 会致命中断。现改为判断 `$stdout` 并显式传
  `8192` 长度。
- 远程恢复的分卷下载 `wgetFtpfile()` 忽略 `ftp_chdir()` 返回值：切目录失败时
  `ftp_get()` 会从 FTP 登录根目录取同名文件（可能取到无关内容）或失败；失败时
  还会把 0 字节/半截文件留在本地，后续 7z 会把它当有效分卷。现 chdir 失败立即
  报错返回，下载失败先删除残缺文件。
- 单库恢复路径 `restoreMysqlSingleFull()` / `restoreMysqlSingleInc()` 丢弃每个库的
  恢复结果且没有返回值（以 `null` 结束），而 `restoreMysql()` 只按 `=== false`
  判定，于是任何库恢复失败都被当成成功。现逐库汇总为布尔值返回；`mysqlFullOne()`
  / `mysqlIncOne()` 成功时显式 `return true`，`CREATE DATABASE` 失败也计入失败。
- 远程备份过期清理 `delBackupFile()` 的 FTP 分支忽略 `ftp_chdir()` 返回值：进入
  备份目录失败时仍在登录根目录枚举，随后按日期前缀 `ftp_rmdir()`；进入待删子目录
  失败时更会在备份根目录逐项 `ftp_delete()`，可能误删其他备份。现所有 `chdir`
  必须成功才继续，`ftp_nlist()` 返回 `false` 也先做 `is_array()` 判断（PHP 8 下
  `count(false)` 是 `TypeError`）。
- 恢复 `etc.7z` 的 `restoreEtc()` 自建了一份 7z 命令，其备份密码仍裸拼：
  `-p` 后直接接用户设置的密码，含空格、`$()` 或引号时会被 shell 拆参数甚至注入。
  `get7zCmd()` 上一轮已转义，但这段复制逻辑漏改，导致「备份能加密、恢复却打不开」。
  现补上 `escapeshellarg()`。
- 恢复流程 `restoreCompetence()` / `changeCompetence()` 的 Linux 命令写成
  `chmod 700 <dir> -R *`：`*` 由 shell 展开为「当前工作目录」下的全部文件，
  实际会递归改掉面板根目录（而非备份目录）的权限，可能让 Web 服务失去读权限。
  现改为 `chmod -R 700|755 <escapeshellarg(dir)>`，Windows 的 `cacls` 路径同样转义。
- 备份/恢复命令在 Windows 分支把数据库口令与 `-h` 主机直接拼进 shell 命令行：
  口令或 DB 主机含空格、`&`、`$()` 时会被拆成多个参数甚至注入额外命令。现统一
  `escapeshellarg()`（Linux 仍走 `MYSQL_PWD`，口令不进 argv）；恢复解压的 7z
  密码同样转义。顺带删除 `restore.api.php` 中从未调用、且 `$cmd` / `$setting`
  未初始化的 `get7zChCmd()`。
- 递归复制函数 `mycopydir()` 忽略 `mkdir` / `copy` 返回值并无条件返回 `true`：
  目标目录创建失败或磁盘满时只复制了部分文件，站点端仍显示「复制了 N 个」，
  后台也报成功。现逐项记录失败并向上传播；后台复制失败时删除已建好的半成品
  目录，站点端输出失败数量与权限/磁盘提示。
- 文件下载在 `guardRead()` 与 `filesize()` 之间文件被删除/替换时（站点用户可写
  自己的目录），`filesize` 返回 `false`，`$size - 1` 变成 -1，先发出错误的
  `Content-Length: 0` 再尝试读取。现在读取失败直接返回明确错误。
- 递归删除函数 `myrmdir()` 无条件返回 `true`：子文件/子目录 `unlink`/`rmdir` 失败
  时父目录仍非空、`rmdir` 也失败，但调用方以为整棵树已删除。后台文件管理会显示
  「已删除」而残留文件仍可被站点访问；站点端删除页也只显示成功数，不提示失败。
  现逐项记录真实结果并向上传播失败，站点端同时输出失败数量与权限提示。
- 应用商店安装链路的多处 PHP 8 告警：`getPhyDir()` 直接读取 `$hi[1]`（远端
  `host` 行缺 `|`）与 `$dir[0]`（安装到站点根时 `$dir` 为空串），告警文本会混进
  `text/xml` 响应破坏前端解析；`getInfo()` 也未校验 `status` 属性是否存在。
  现补 `isset` / 空串判断，远端 XML 缺字段时返回明确失败而不是继续拼接。
  控制器统一经 `fetchAppInfo()` 补全 `appdir/install/md5/url` 默认值，并把
  `appid` 加入远端查询 URL 前做 `urlencode`，避免 `&`/`#` 截断查询串。
- 后台文件管理编辑器读取非 UTF-8 文件（GBK/BIG5 或二进制）时仍标注为 utf-8：
  浏览器把原始字节解码成带替换字符的文本，用户保存后原文件即被写坏。现读取阶段
  先做 UTF-8 校验，不合法直接拒绝并提示下载后编辑，不再进入可保存的编辑器。
- 后台文件管理列表在目录含非法 UTF-8 文件名（GBK/BIG5 或损坏名）时整页失效：
  `json_encode` 返回 `false`，`exit(false)` 输出空响应，前端无法解析。现统一经
  `jsonOut()` 以 `JSON_INVALID_UTF8_SUBSTITUTE` 输出，坏字节替换为 U+FFFD。
  节点 API 的 JSON 模式同样兜底，序列化失败时退化为 `{"result":status}`。
- 后台文件管理在线编辑读取 `content` 时未校验类型：构造 `content[]=x` 后原实现会把它
  当成空串写入，直接把正在编辑的文件清空。现仅接受字符串正文，数组按参数错误拒绝。
  同一原因下批量删除的 `names[]` 可含嵌套数组，元素被转成 `"Array"` 后可能误删同名
  文件/目录；现只接受非空字符串元素。
- ACME 首页直接 `count(apicall('dnsapi','listCredentials'))`：凭据表查询失败返回
  `false` 时 PHP 8 `count(false)` 抛 `TypeError`，证书管理页整页 500。现判 `is_array`
  后降级为 0。
- CDN 辅节点同步载荷的 `ip` / `port` 未限定标量：主节点下发 `ip` 为数组时会拼进
  回源 URL 并写入站点表（`Array to string conversion`，部分 DAO 路径还会
  `TypeError`）。现 `ip` 只接受单行标量（含空白/路径分隔符时回退到连接来源地址），
  `port` 统一 `intval`，并回写 `$arr` 后再入库。
- 节点编辑页枚举视图目录时 `$view_dir` 未初始化、`opendir()` 失败后仍 `readdir(false)`，
  且兜底条件写成 `count(...) < 0`（永远不成立）：目录不存在/不可读时 PHP 8 直接
  `TypeError`/`count(null)` 500。现预置空数组、`opendir` 失败回退、空目录补 `default`，
  `php_get_version()` 返回非数组时同步兜底。
- MIME 列表与删除 DNS 服务器前的辅节点查询直接 `count(daocall(...))`：DAO 失败返回
  `false` 时 PHP 8 `count(false)` 抛 `TypeError`，页面/接口 500。现统一判 `is_array`
  后降级为空数组。
- 面板初始化生成的 `config.php` 直接拼接 kangle 握手返回的 `kangle_home`：
  该值含单引号或反斜杠时可闭合单引号字符串，向 `config.php` 注入任意 PHP 代码。
  现按单引号 PHP 字符串规则转义（反斜杠先转义），非标量按空串处理。
- WHM 代理转发未校验请求键名与值类型：`proxy_call()` 把 `$_REQUEST` 逐项塞进
  `WhmCall::addParam()`，参数名不编码就拼进发往 kangle 的表单体（键名经 `%26`
  解码后可注入 `x&whm_call=...` 额外参数），而数组值（`files[]` / `fields[]` /
  `name[]` 等）会让 `urlencode()` 在 PHP 8 抛 `TypeError` 返回 500。现只转发
  `[A-Za-z0-9_.-]` 构成的键名与标量值，其余跳过；`WhmCall::addParam()` 本身也
  统一把非标量降级为空串，避免新增调用方再次把数组送进 `urlencode()`。
- 上传入口未防数组型文件字段：把表单字段构造成 `file[]` / `upfile[]` / `myfile[]`
  时，`$_FILES[...]['tmp_name']` 变成数组，`is_uploaded_file()` / `fopen()` /
  `move_uploaded_file()` 在 PHP 8 直接抛 `TypeError` 返回 500。后台文件管理、
  访问过滤规则导入、站点文件上传三处均改为先校验 `tmp_name` / `name` 为字符串，
  嵌套结构按跳过处理；站点上传的 `size` 同步 `intval`，避免数组参与数值累加。
- 入口数组归一化误伤合法多值表单：`ep_normalize_request_arrays()` 此前只放行
  `files` / `fields`，把系统设置的 `name[]`（每个配置项一个隐藏字段）与后台文件管理
  批量删除/压缩的 `names[]`（jQuery 数组提交）也清成空串，导致「设置」提交恒提示
  参数错误、批量删除与压缩恒为空操作。现白名单补充 `name` / `names`，并同步把
  健康探测对 `name` 的裸 `trim(strval($_REQUEST[...]))` 改为 `ep_request_str()`
  （数组自动退化为默认值），既恢复功能又保持 PHP 8 下不会被数组参数打崩。
  `tests/kangle-test.sh` 增加对应回归断言。
- 调度入口对 `c` / `a` 未做标量校验：请求 `?c[]=x` 或 `?a[]=x` 会把数组传给
  `preg_match()`，PHP 8 直接抛 `TypeError` 返回 500，数组拼进错误消息还会触发
  `Array to string conversion`。现非字符串入参一律按「无效控制器/事件」拒绝，
  未认证请求无法再借此打崩入口。`tests/kangle-test.sh` 增加对应断言。
- CDN 同步接口 `json_array()` 对 `sync` / `del` / `url` 直接 `json_decode`：
  提交 `?sync[]=x` 会触发 PHP 8 `TypeError`（500）。现非字符串载荷按 400
  「invalid ... payload」拒绝。
- 节点 API 的 XML 输出（`whm_return` / `whm_dump`）直接拼接数组值与键名：
  值中出现 `&`、`<` 会让主节点 `SimpleXMLElement` 解析失败、整次同步中断；
  数字键还会生成 `<0>` 这类非法标签。现统一做 `ENT_XML1` 文本转义，非法键名
  回退为 `item`，状态码按整数输出。
- SSO 登录的 `r` / `s` 签名参数改用 `ep_request_str()` 读取：原先直接
  `strval($_REQUEST[...])`，提交数组时会触发 `Array to string conversion` 告警。
  签名校验逻辑与 `trim` 语义保持不变。
- DNS 同步写入 IP 配置的第二分支改用已校验的 `$ip`，不再直接使用
  `$info['ip']`，避免后续改动引入非标量时的 `strlen()` TypeError。
- `framework/shell.php` 用 `@apicall()` 后直接结束，始终以 0 退出：`restore`、
  `backup`、`sync_all_vhost` 返回 `false` 时调用方仍认为成功。`sync_all_vhost`
  本身也未汇总单站失败。现两者都传播失败，`renew_ssl.sh` 的「证书已写入但 kangle
  未重载」判断才真正生效。
- `renew_ssl.sh` 在 `mktemp` 失败时回落到 `/tmp` 下以进程号命名的可预测路径：
  站点用户可预置同名符号链接，root 的 shell 重定向会跟随链接写入任意文件。
  现仅使用 `mktemp`（O_EXCL、0600）；不可用时直接让 acme 输出到 cron 日志。
- CDN 同步失败路径 `sync_cdn()` 对 `getWhmUrl()` 的 `false` 返回值执行 `implode()`，
  PHP 8 下直接 TypeError；且 makeEpanelWhm 失败信息里拼接了节点 `skey`，可能经日志/
  页面泄露辅节点密钥。现改为固定文本并把 `$result` 统一转换为可安全拼接的字符串。
- MySQL 增量恢复的 binlog 清单逐项 `trim()`，兼容旧版本/手工编辑产生的 CRLF；
  同时拒绝含 `/`、`\`、`..` 的条目并计为失败，避免损坏或被篡改的清单把
  `mysqlbinlog` 指向备份目录之外，或静默漏掉整段 binlog。
- 在线编辑的 `charset` 来自 hidden 字段可被篡改：未知编码下 `mb_convert_encoding()`
  返回 `false`，`fwrite(false)` 写 0 字节且 `strlen(false) === 0`，会被误判为写入
  完整而把原文件清空。现仅接受读取时可能返回的 `UTF-8` / `GBK` / `GB2312` / `BIG5`，
  并校验转换结果为字符串，否则明确失败。
- 文件管理「复制/剪切」判断目标是否等于源时使用裸前缀比较
  `strncmp($oldfile, $newfile, strlen($oldfile))`：把文件 `/a` 复制到相邻目录
  `/ab` 会被误判为「复制到自身」而静默跳过。现按路径分隔符边界判断，只跳过
  真正相同的路径或源目录的子目录。
- 恢复流程 Windows 分支的命令拼接只给参数包了一层双引号：`cmd.exe` 内 `"` 无法用
  反斜杠转义、`%VAR%` 仍会展开，备份元数据/站点名若含这些字符即可注入额外命令。
  现新增 `winQuote()`，含 `"`、`%`、CR/LF、NUL 的参数直接拒绝并让恢复失败，不再尝试拼接。
- DNS 凭据保存接口对表单字段直接 `trim()`：提交 `fields[api_token][]=x` 这类嵌套
  数组会触发 PHP 8 `TypeError`，AJAX 直接 500。现 `provider` / `name` / `domain` /
  `remark` 与每个凭据字段均限定为字符串标量，非标量按空值处理。
- 恢复流程在 PHP 8 下有两处致命路径：`listFtpDirFile()` / `listLocalDirFile()` 在 FTP
  连接失败或目录不存在时返回 `false`（`ftp_nlist()` 失败还可能返回 `null`），
  `restore()` 直接 `count($ftp_dirs)` 会抛 `TypeError` 使恢复进程崩溃；现先判
  `is_array` 并输出「备份目录不可读」。此外所有站点都设置 `ignore_backup=1` 时
  收集数组 `$v` 从未初始化，随后 `count($v)` 同样致命；现预先初始化为空数组。
- 剩余未保护请求读取全量收口：管理端 `vhost`（分页/启停/模拟登录）、`vhostproduct`
  （错误提示/产品 ID）、`manynode`、`product`、`servers`（DNS 诊断/NS）、`migrate`
  （迁移账号/步骤）、`certdeploy`（AJAX）、`sso`（跳转地址）；站点端 `speed`、`cache`、
  `cron`、`sso`；API `cdn`（JSON info）。统一改走 `ep_request_str()`，数值字段保持
  `intval`，口令与结构化内容不 trim。
- 稳定性加固：PHP 扩展/配置开关跳过嵌套数组（避免 `intval(array)` 被当成开启）；
  伪静态规则内容只接受字符串（数组会让 `file_put_contents` 在 PHP 8 抛 TypeError）；
  webftp / WHM 下载文件名剥离引号与 CR/LF，防响应头注入；站点入口读取会话 `user`
  增加 `isset` 兜底，会话被裁剪时不再产生未定义索引告警。
- 站点文件管理存在「整站删除」风险：`files[]` 可被构造为嵌套数组（如
  `files[0][]=x`），元素经 `filterParam()` 归一为空串后被 `getphyfile('')`
  解析为站点根目录，`rm` 随之删除整站。现新增 `requestFileList()` 只接受非空
  字符串元素，`rm` / 复制剪切 / 压缩解压统一使用；`parse()` 对会话中已有的
  非字符串元素同样跳过；`rename` 显式校验新旧文件名均非空。
- API 入口剩余裸读取收口：`api/control/da.ctl.php`（产品/站点增改、批量暂停删除）、
  `api/control/whm.ctl.php`（改密、启停、查询、数据库用量、迁移导出）、
  `api/control/migrate.ctl.php`（打包站点 Web/SQL）中未加保护的 `$_REQUEST[...]`
  改为 `ep_request_str()`；批量操作对 `select*` 值增加标量判断，嵌套数组直接跳过，
  避免把数组传进 `changeStatus/del`。口令字段保持不 trim。
- 控制器「比较式」请求读取收口：`admin/control/product.ctl.php`（删除已被安全白名单
  取代的死默认赋值、`edit` 判定、CDN 通知）、`admin/control/security.ctl.php`、
  `vhost/control/protection.ctl.php`（Referer/跳转写规则）、`vhost/control/index.ctl.php`
  （PHP 版本切换）、`modules/php/php.php`、`api/control/da.ctl.php`、`api/control/whm.ctl.php`
  中直接参与 `== / !=` 的 `$_REQUEST[...]` 改为 `ep_request_str()` 取值后再判定，
  消除缺参时的未定义索引告警，同时保持原有开关语义。
- `crontab/sync_cdn.php` 仅靠 `$_SERVER['argv'] == null || $_REQUEST != null` 判断运行环境，
  未像其他 CLI 入口一样先看 SAPI：在 `register_argc_argv=On` 的 Web 环境下可能被引导执行。
  现前置 `PHP_SAPI !== 'cli'` 直接 403，再保留原 argv 兜底。
- 管理端与站点端登录入口 `session.ctl.php::login()` 未限制请求方法：GET 携带账号口令会被
  写入访问日志/浏览器历史，也可被跨站 GET 触发登录（登录 CSRF）。现统一要求 POST
  （表单本就以 POST 提交，行为不变）。
- 管理端登录 `admin/control/session.ctl.php` 仍在预认证路径直接使用
  `$_REQUEST['username'] / ['passwd']`，且与 `node.cfg.php` 中的账号口令用 `!=` 松散比较：
  两个形如 `0e…` 的字符串会被当作数字相等，存在类型混淆（魔术哈希）绕过风险，数组入参
  也会触发告警。现统一改为 `ep_request_str()` 读取（口令不 trim），并用
  `!==` 严格比较；同时移除对 `$_REQUEST` 的原地改写。
- 站点端登录 `vhost/control/session.ctl.php` 的入参读取与口令写入仍混用裸 `$_REQUEST`：
  登录校验、改密、改库密码统一改走 `ep_request_str()` + `filterParam()`，不再原地改写
  超全局变量；`initImg` 的 `action` 判定同样收口。两个登录控制器现已无裸 `$_REQUEST` 读取。
- 授权域名校验 `access.api.php::checkEntAccess()` 直接读取 `$_SERVER['HTTP_HOST']`：
  CLI 调用会告警，且 Host 头可伪造。现改用 `ep_request_host()` 做主机名白名单过滤，
  非法 Host 直接判定校验失败；`webapp.ctl.php` 的回调地址同样改用它。
- 站点端 phpMyAdmin 单点登录 Cookie `pma_sso_token` 已有 HttpOnly / SameSite，
  但缺 Secure；HTTPS 部署下可能被明文连接回传，现按 `is_https()` 动态设置。
- 站点端「URL 下载」SSRF / 本地文件读取：`vhost/control/shell.ctl.php::wget()` 仅用
  `FILTER_VALIDATE_URL` 过滤，接受 `file://` 等非 HTTP 协议，也不限制内网地址；而下载
  由节点 `wget` 执行。现新增 `runtime.php::ep_is_public_http_url()`：只允许 http/https、
  拒绝 `user:pass@` 混淆、解析域名并拒绝私有/保留/回环/链路本地/运营商级 NAT 网段，
  堵住访问 `169.254.169.254`、`127.0.0.1` 等内部服务；`shell.ctl.php` 与
  `webapp.ctl.php`（应用商店返回的下载地址）统一调用该函数。同时把
  `bakupweb/restoreweb/query` 里未加保护的 `$_REQUEST` 读取改为 `ep_request_str()`。
- DNS 域名口令校验 `domain.api.php::checkPasswd()` 使用 `!= md5()` 松散比较：逐字节短路
  存在时序侧信道，且 `0e…` 魔术哈希可能绕过；改为 `hash_equals()` 并对空哈希直接拒绝，
  与站点端口令校验口径一致。
- PHP 模块创建后置钩子 `php_postcreate()` 调用 `apicall('vhost', 'getDocRoot')`，但
  `getDocRoot()` 属于 vhostProduct，vhost API 并无此方法，调用恒返回 false，导致站点根
  目录权限从未设为 0750、独立 fpm 容器读不到站点文件；现直接使用 `$params['doc_root']`
  （缺失时回退 `product::newProduct('vhost')`）。
- `nodes.api.php` 把 `daocall('vhostinfo', 'getLoadInfoSql')` 的结果赋给模板变量，但该方法
  在全仓库不存在（恒 false），且没有任何模板使用该变量；删除这段死调用。
- `runtime.php::loadSetting()` 对空 / 不可读的 `partner.txt` 直接取 `$line[0]`，PHP 8 会抛
  未定义下标告警；改为 `is_array + isset` 兜底并强转字符串。
- 模板调用 `{{getRole('admin')}}`：Smarty 无法解析未注册的 PHP 函数，编译期直接
  unknown function，`admin/view/default/changePassword.html`（管理端改密页）与
  `vhost/view/default/domain/show.html`（CDN 域名回源设置）会 500；改用框架已赋值的
  `$role.admin` 后两个模板均可正常编译。
- 每日 cron（`crontab.api.php::runDay()`）调用 `daocall('nodes', 'listNodes')` 指向不存在的
  DAO，Class not found 直接中断，所有节点不再 reload；现遍历 `node.cfg.php` 载入的配置。
- 管理端「刷新模板」（`whm.api.php::refreshTemplete()`）对缺失的 nodes / vhosttemplete DAO
  调用会 500；现只做节点配置读取与 WHM 连通性校验。
- 站点详情页读取产品名（`product.api.php::getVhostProduct()`）此前加载不存在的
  vhostproduct 配置，返回 false 后访问 `['name']` 产生 PHP 8 告警；现改查 product 表。
- 站点端路径穿越：`vhost/control/domain.ctl.php` 的 `del()` 把原始 `domain` 参数拼进
  `doc_root/<domain>.crt|.key` 后 `unlink()`，CDN 站点用户可传 `../../…` 删除站点目录外
  以 `.crt/.key` 结尾的任意文件；现先按 `checkDomain()` 校验，并统一使用校验后的 `$domain`。
- 文件管理远程下载 / 数据库导入：`vhost/control/shell.ctl.php` 的 `wget()` 文件名未限制
  单段（`../` 可写出站点目录），`mysqldumpin()` 备份包路径未拒绝 `..`；现分别限制为单段
  文件名、按 `path` 类型收敛，并对数组入参做标量兜底。
- `vhost/control/ssl.ctl.php` 证书/私钥入参补 `is_scalar` 判断，数组提交不再触发 PHP 8
  TypeError 500。
- HTTP 认证用户名按 `user:hash` 写入 htpasswd，原实现允许 `:`（改字段）与 `#`（整行变
  注释）；`vhost/control/httpauth.ctl.php` 新增 `validUser()` 白名单（字母/数字/`_ . @ -`，
  1~32 位），并限制密码长度，新增/改密/删除统一走该校验。
- 绑定域名的子目录原先只校验数量，`..` 可让 `copyIndexForUser()` 复制 index、伪静态
  `.htaccess` 的读写删落到站点目录外。`domain.ctl.php` 入库前拒绝穿越/反斜杠/绝对 URL，
  `vhost.api.php::copyIndexForUser()` 与 `rewrites.ctl.php::getPathList()` 对历史脏数据
  二次兜底。
- 同步 `admin/control/notify.ctl.php` 头部注释：`testSend` 已改为仅接受 POST，删除
  「同时接受 GET」的过期说明。
- 越权 / GET 型 CSRF：`vhost/control/phpset.ctl.php` 的 `change()`、`edit()` 原未强制 POST，
  且只校验「已登录任意站点」；任何站点账号都能通过 GET 链接触发 PHP 版本切换与扩展开关。
  现改为 `require_post()`，新增 `assertTargetIsSelf()`（提交的 `vhost`/`site` 必须等于会话站点，
  否则拒绝），并收紧版本白名单：`change()` 只接受 `php<数字>` 且必须在本机已安装列表中，
  `edit()` 要求当前站点配置的版本仍存在，避免对已卸载版本写入容器目录 / 重启不存在的容器。
- 文件与容器写操作：`admin/control/filemanager.ctl.php` 的 11 个写操作
  （writeFile/upload/mkdir/rename/copy/move/delete/batchDelete/chmod/compress/extract）与
  `admin/control/docker.ctl.php` 的 start/stop/restart 均补 `require_post()`，堵住
  `<img src="…&a=delete…">` 这类 GET 触发；filemanager 的 `delete`/`batchDelete`/`extract`
  由 `CSRF_REAUTH_GRACE` 升为 `CSRF_REAUTH_STRICT`，并在 `filemanager/utils.js` 接入
  `epReauthPost()` 口令弹层，真正拦截而不是只做标记。
- 二次确认宽限档清理：`CSRF_REAUTH_GRACE` 已整体移除，不再存在「未提供口令也放行」的路径。
  `acmessl` 的 dnsconfigDelete / dnsRecordDel / remove、`manynode` 的 del / toggle、
  `certdeploy.del`、`admincron.del` 全部升为 `CSRF_REAUTH_STRICT`；对应控制器补
  `require_post()`，避免 `<img src="…&a=del…">` 这类 GET 触发绕过二次确认。
  前端 `common/reauth.js` 新增原生表单接管（`data-ep-reauth`）与 `epReauthGo()`，
  配合 `epPost(url, data)` 以隐藏字段提交口令（不进入 URL / 访问日志），上述删除入口均接入口令弹层。
- 剩余 GET 型写操作清零：admin 端 host（SSH 端口/开关/root 密码）、acmessl（签发/续签/应用/凭据保存）、
  admincron.save/run/sync/clearLog、backup（立即备份/时间/新增）、backupremote、certdeploy、func、health、
  hostcdn、manynode、migrate、nodes、notify、product、security、session、setting、vhostproduct、restore，
  以及站点端 banip/whitelist/cdn/domain/certledger/cron/geoip/hsts/http3/httpauth/index/info/protection/
  realip/rewrites/session/tplenv/webapp/ssl 等写操作统一补 `require_post()`；`index.rebootSystem`、
  `ssl.sslRewrite` / `domainSsl` / `domainSslRewrite` / `http2`、`index.refreshDbUsed` 一并纳入。
  前端相应把 `jQuery.get` / `type:'get'` / GET 链接改为 POST：连接页封禁、域名批量添加、HTTP 认证与
  计划任务重建/删除、应用安装 step>=1、数据库容量刷新等。`backup.restore` 的展示命令改用
  `filterParam(...,'path')` 收敛并以 `escapeshellarg()` 包裹；`nodes` 的 GET 重启信标改为页面内
  `fetch` POST，name/token 均做 HTML 转义，消除命令拼接与反射型 XSS。
- fpm 容器重启身份校验：`vhost/control/phpset.ctl.php` 原仅校验 `phpfpm-phpXX` 名称格式，
  现重启前用 `docker inspect` 核对 `com.docker.compose.service` 与 `com.kangle.role=infra`，
  并要求容器名与 compose 服务名严格对应，把可操作范围收敛到 `add_php.sh` 生成的 PHP-FPM 服务。
- API 防重放跨机生效：`ep_api_nonce_consume()` 增加共享业务库判重（`ep_api_nonce` 表，
  唯一键原子插入 + 过期清理），多台面板共用一套数据时同一请求 ID 也只能消费一次；
  数据库不可用（只读 / 无 DDL 权限）时自动回退本机文件缓存，不牺牲可用性。
- 旧版配置类写操作强制 POST：admin 端 bind 安装、保留域名增删、记录删除、服务器更新、
  辅节点增删改；站点端 AntiCC / AntiSQL / 上传防护 / 缓存 / 默认首页 / MIME / 记录 /
  伪静态 / 限速 / WebWAF 开关共 32 个动作补 `require_post()`。前端对应入口同步改为 POST
  （保留域名删除改原生表单，辅节点添加与 AntiCC 删除由 GET 改 POST）；
  `index.phpset` 的版本切换分支同样要求 POST，仅查看页面仍允许 GET。
- 保留域名配置写入代码注入：`utils.api.php::writeDomainConfig()` 原先把域名直接拼进生成的
  PHP 源码（`'<域名>',`），域名含 `');` 即可写入任意代码并在下次加载时执行；改用
  `var_export()`。`domainAdd` / `domainDel` 增加 `^[A-Za-z0-9*._-]+$` 校验，页面回显改用
  `|escape`，同时杜绝存储型 XSS。
- `manynode.addLocalname` 补 `require_post()` 并收敛名称字符；`pageList` 对
  `local_cdn_name` 的写入仅允许 POST，避免 GET 打开列表页即修改配置。
- 节点/设置/产品配置文件代码注入：`utils.api.php::writeItemConfig()` 原先把配置键名与键值
  直接拼进生成的 PHP 源码（键值仅 `addcslashes` 后嵌入双引号），键名含 `'` 即可写入任意语句；
  现统一改用 `var_export()` 生成字面量。
- CDN vhost XML 注入：`shell.api.php::build_vh()` 的节点名、站点名、绑定域名与 dir 属性
  未转义即拼进 kangle XML，脏数据可闭合属性注入配置；现全部经 `xmlencode()`，status 强制取整。
- 站点文件管理符号链接穿越：`getphyfile()` 原先目标不存在时只校验父目录 realpath，站点用户可放置
  `l -> 其他站点` 后通过新建/编辑文件跟随软链写入；现从站点根逐段 `is_link` 检查，并返回
  realpath 解析后的真实路径。打包/解压（`whmopfile`）的 dst 与每个文件同样做逐段软链校验。
- 管理员文件管理压缩/解压软链：`compress()` 打包前对选中目录整树扫描，发现子链接即拒绝
  （避免 7z 以 root 递归读取链接目标）；`zipEntriesSafe()` 检查 7z `-slt` 的 Attributes，
  发现软链条目则整包拒绝解压。
- 站点 SSI 映射新增（`ssi.add`）原先只校验删除接口，新增可被 GET 触发；现强制 POST。
- 连通性测试接口统一强制 POST：`manynode.testNode`、`nodes.testDnsdun`、`backup.testFtp`、
  `backupremote.testRemote`、`notify.testSend`、`product.syncCdn`。FTP 测试前端由 `$.get`
  改为 `$.post`，口令不再出现在 URL（避免进入访问日志/浏览器历史）。
- 管理员读取接口的软链检查顺序：`guardRead()` 原先先判 `realpath === false` 再查软链，
  软链指向站点外时会先命中原路径，错误信息可能带出站点外绝对路径；现把逐段软链检查
  提前到存在性判断之前。
- 站点根目录归一化：`webftp_docroot` 写入会话前统一经 `ep_normalize_docroot()` 处理
  （反斜杠转 `/`、去掉末尾分隔符、拒绝目录穿越与非绝对路径），既有会话值在进入文件
  管理时同样重新归一化，避免 `..` / 尾斜杠使逐段软链校验的基准失效。
- `site-sync.sh` 目标目录校验顺序：项目常位于 `/opt`、`/home` 等系统目录之下，原来先命中
  “系统目录”规则会给出误导性提示；现先判“目标包含项目目录 / 位于项目内”，再判系统目录。
- 产品列表成功提示原样拼接 `name` 请求参数，可构造 `?success=add&name=</script>…`
  形成反射型 XSS；现经 `ep_strip_html_chars()` 过滤，回跳 URL 中的产品名改用
  `rawurlencode()`。
- ACME 证书目录 `getCertDir()` 直接拼接域名参数，`../../` 可穿越到 `acmeHome` 之外；
  现先校验域名格式（普通域名或 `*.domain`）并拒绝 `..` 片段。
- 站点端（vhost）文件与备份写操作：`vhost/control/webftp.ctl.php` 的
  editsave/upsave/readonly/rm/mkdir/copy/cut/rename/parse/compress/decompress/fileaccess/syncaccess
  与 `vhost/control/shell.ctl.php` 的 wget/mysqldumpout/remotemysqldumpin/mysqldumpin/bakupweb/restoreweb
  全部补 `require_post()`。前端 `webftp/utils.js` 原先用 `window.location` 或原生 XHR 发 GET，
  现改为 `ep_post_go()` / `ep_ajax_post()`（`style/common.js` 新增），自动携带 `_csrf`，
  避免站点用户被 `<img src="…&a=rm…">` 借会话删除文件或解压覆盖。
- SQL 注入面：`framework/lib/mysqlDbProduct.lib.php` 的 `SET PASSWORD`、`DROP USER`、
  `GRANT`、`CREATE USER/DATABASE` 等语句原先把用户名/密码/库名直接拼入 SQL；新增
  `quoteStr()`（优先 `PDO::quote()`）与 `quoteIdent()`（反引号翻倍），所有字符串字面量与
  标识符统一转义。`framework/lib/flow.lib.php` 的 `addFlow()`、`getFlow()`、`getMonthFlow()`
  改为表名白名单 + PDO 预处理；`vhostinfo.dao::selectExpireDomain()` 对动态表名/字段名做白名单，
  `vhost.dao::addMonth()` 的站点名改走 `getFieldValue2()`，`certtask.dao` 的任务 ID 统一 `intval()`。
- API 重放：`api/index.php`、`api/control/migrate.ctl.php` 的签名校验要求请求 ID `r`
  为「10 位 Unix 时间戳 + 随机串」，时间戳参与签名并限制 5 分钟窗口，成功后用
  `ep_api_nonce_consume()` 做一次性判重；`whm.lib.php` 的 `r` 同步改为时间戳前缀。
  新增 `EP_API_REQUIRE_HTTPS=1`（compose 已透传），开启后 API 与节点间同步只走 HTTPS。
  注意：节点间迁移需两端均升级到本版本（旧版 `r` 无时间戳，会被拒绝）。
- 存储型 XSS（失败原因）：`health/list.html` 的节点名/失败原因/详情，
  `acmessl/dnsconfig.html` 的域名/最近错误/服务商/CA，`acmessl/list.html` 的证书域名/服务器/时间，
  `docker/list.html` 的容器名/镜像/状态，以及 `migrate`、`install` 的 `value` 属性
  统一按 HTML 上下文 `|escape`。
- 3313 / phpMyAdmin：仓库实际自带 `data/kangle/nodewww/dbadmin` 组件（此前误查
  `data/dbadmin`）；`install.sh`、`lib/security.sh` 已按该文件存在与否条件输出地址/放行端口，
  `ep_phpmyadmin_available()` 使用同一路径判定，compose 的 3313 为 full 模式真实服务，
  无需再暴露不存在的入口。
- 存储型 XSS：`admin/view/default` 与 `vhost/view/default` 下 30+ 个列表/详情模板，
  数据库中的自由文本字段（DNS 记录值、健康探测错误、白名单/黑名单 URL、证书 SAN/备注、
  站点目录、SSI 规则、错误页、MIME、Rewrite、PHP 设置说明、主机名、用户名、FTP 文件名等）
  原先直接 `{{$row.xxx}}` 输出。本轮按上下文统一转义：HTML 文本/属性用 `|escape`，
  `javascript:`/onclick 等 JS 字符串用 `|escape:'javascript'`（单引号 HTML 属性内再叠加
  `|escape` 防止反斜杠转义被 HTML 解析器提前截断），URL 查询参数用 `|escape:'url'`。
- `framework/runtime.php`：`needRole()` 的登录页豁免原用
  `$_SERVER['QUERY_STRING'] == 'c=session&a=loginForm'` 全等判断，登录页只要带任意附加参数
  就不再命中，未登录访问会无限自我跳转、表单永远打不开；改为按解析后的 `$_REQUEST['c']/['a']`
  判断。
- `framework/smarty/sysplugins/smartycompilerexception.php`、`smarty_internal_templatecompilerbase.php`：
  vendored Smarty 在异常类里重声明了 `public $line = null`，PHP 8 下与 `Exception::$line`
  （int 类型）冲突，模板编译一旦出错直接触发“Type of …::$line must be int”致命错误，
  真正原因被吞掉。改用独立属性 `template_line` 保存模板行号，编译错误恢复正常可见。
- `vhost/control/index.ctl.php`：`listSubTemplete` 节点调用失败返回 `null` 时，kfinfo 模板
  `count($subtempletes)` 在 PHP 8 抛 `TypeError` 导致主机信息页 500；统一降级为空数组。
- `data/kangle/nodewww/webftp/vhost/control/session.ctl.php`、`framework/runtime.php`：
  `session.sso()` 的跳转目标取自查询串 `url`，原实现只校验「是 http(s) 绝对地址」，
  任意主机都能通过 → 开放重定向，且会把带签名（`md5(name.r.skey)`）的登录参数
  302 到攻击者站点造成签名外泄。新增 `ep_sso_safe_redirect()`，与 `sso` 控制器同一
  口径：仅放行同源相对路径，或主机命中 `setting sso_allowed_hosts` / 当前 HTTP_HOST；
  控制字符、反斜杠、`user:pass@`、`//host` 协议相对地址均按不安全拒绝。
- `data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php`、`vhost/view/default/webapp/*.html`、
  `vhost/view/default/common/head.html`：程序管理的写操作（`install` step=1 触发下载安装、
  `uninstall` 删除程序文件、`ajaxInstall` 复制文件、`installComplete`/`uninstallComplete`
  改库）原本可由 GET 链接触发，而 CSRF 守卫只校验 POST，攻击者用
  `<img src="…?c=webapp&a=uninstall&id=…">` 即可借受害者会话卸载程序（GET 型 CSRF）。
  改为服务端 `require_post()` 强制 POST，前端入口改用 `epPost()` 表单提交（csrf.js 自动注入
  `_csrf`）；`ajaxInstall` 的原生 XHR 改为 POST 并手动携带 `X-CSRF-Token`（原生 XHR 不被
  `$.ajaxPrefilter` 覆盖）。`install` step=0 仅渲染域名选择表单，仍允许 GET。
- `data/kangle/nodewww/webftp/framework/runtime.php`（会话 Cookie）、`framework/control.php`、
  `admin/control/{backup,access,vhost,hostcdn,vhostproduct,product,acmessl,manynode,response,servers,dnsdomain,func,bind}.ctl.php`、
  `admin/view/default/{scripts/func.js,scripts/vhost.js,scripts/server.js,scripts/dnsdomain.js}` 及
  `backup/index.html`、`filter/filter.html`、`virtualhost/virtualhost.html`、`hostcdn/hostcdn.html`、
  `response/gzip.html`、`vhostproduct/*.html`、`acmessl/list.html`、`access/ip.html`、`manynode/pagelist.html`：
  管理端同类 GET 写操作（删除空间/产品/主机、清空过滤、重置备份时间、立即备份、禁 IP、重设密码、
  发证/删证、同步节点、全局开关等）原可用 GET 触发。会话 Cookie 由 `SameSite=Lax` 提升为
  `Strict`——跨站 GET（含 `<a>`/`location` 顶层跳转）不再携带会话，从系统层封堵该 CSRF 类别；
  同时把近 30 个写操作改为 `require_post()` 强制 POST，前端 AJAX 改 `type:'post'`、链接改
  `epPost()`（`epPost` 下沉到公共 `style/public.js`，管理端/用户端共用），形成纵深防御。
- `data/kangle/nodewww/webftp/framework/runtime.php`：PHP 8 下请求参数为数组时，
  `trim()` / `strval()` / `md5()` / `base64_decode()` 等字符串函数会抛 TypeError 导致 500。
  在入口统一把「非白名单键」的数组型参数归一为空串，保留确实以数组提交的
  `files`（文件管理多选）与 `fields`（证书字段），从根上消除剩余漏网的数组参数 500。
- `install.sh`、`upgrade.sh`、`auto-update.sh`、`ep.sh`、`README.md`：每日自动更新由
  「默认开启」改为「默认关闭、需显式开启」——避免服务器在夜间被静默拉取上游代码并重建，
  排查故障时误判「昨晚自动更新了」。`--auto-update` 开启、`--no-auto-update` 保持兼容；
  重跑安装沿用 `.env` 中显式的 0/1，升级与 reconcile 也只在 `AUTO_UPDATE=1` 时才补装调度。
- `data/kangle/nodewww/webftp/framework/runtime.php`、`admin/index.php`、`api/index.php`：
  管理端 CSRF 由「仅强制清单内的 c/a enforce」扩展为「所有 POST 一律 enforce token」，
  补齐清单外写操作落到 observe（只审计不阻断）的剩余缺口；API 入口用
  `verificationskey()` 做通信安全码签名鉴权，显式 `skip`，不受影响。
- `data/kangle/nodewww/webftp/framework/runtime.php`、`admin/index.php`、
  `admin/control/index.ctl.php`、`admin/view/default/common/head.html`：
  新增 `ep_phpmyadmin_available()`，「mysql管理」入口仅当 `dbadmin/mysql` 实体存在时才输出，
  Host 改用 `ep_request_host()`。cdn 模式未装 phpMyAdmin 时不再显示打不开的 :3313 死链。
- `style/csrf.js`、`admin/view/default/common/csrf.js`、`style/public.js`：原生
  `form.submit()` 不触发 submit 事件，csrf.js 的捕获注入对它无效（页面里存在
  `onChange='frm.submit()'`、动态建表单后 `.submit()` 等），enforce 后会 403。
  重写 `HTMLFormElement.prototype.submit` 在原生提交前注入 `_csrf`，并让 `epPost()`
  显式携带 token，覆盖所有程序化提交。
- `framework/runtime.php`、`admin/control/product.ctl.php`、`admin/control/servers.ctl.php`、
  `admin/control/nodes.ctl.php`、`vhost/control/webapp.ctl.php`：新增
  `ep_strip_html_chars()`，对回显到模板的请求参数（appid/appname/appver/dir/domain/
  server/view/node/name）剥离引号、尖括号、反斜杠与控制字符；`product_list.js`
  的 `target` 改为窗口引用白名单。修复 `?appname=';alert(1)//`、`?target=alert(1);`
  等反射型 XSS。
- 模板 `servers/tools.html`、`nodes/init.html`、`vhostproduct/showVhost.html`、
  `vhostproduct/pageListProduct.html` 按上下文增加 `|escape` / `|escape:'javascript'`。
- `admin/view/default` 与 `vhost/view/default` 下 `msg/security/health/setting/manynode/
  nodes/backup/dns/vhostproduct/acmessl/slave/record/domainSsl/kfinfo/tplenv/webftp`
  等模板：对 `{{$msg}}`、`{{$name}}`、`{{$server}}`、`{{$domain}}` 统一按上下文加
  `|escape` / `|escape:'javascript'`，作为反射型 XSS 的纵深兜底；slave 分页的 server
  在控制器侧先行剥离危险字符，webapp 的 `id` 收紧为整数。
- `framework/runtime.php`：安全响应头补齐 `Content-Security-Policy: frame-ancestors 'self'`
  （点击劫持防护，不限制内联脚本以免破坏面板交互）与 HTTPS 下的
  `Strict-Transport-Security`（HTTP 部署不发，避免浏览器被锁死）。
- `data/kangle/nodewww/webftp/framework/control.php`、`vhost/control/{ssi,response,phpset,info,index,banip}.ctl.php`、
  `vhost/view/default/{ssi.html,response/gzip.html,phpset.html,kfinfo.html,info/showErrorPage.html,cdn/addFrom.html}`：
  同类「GET 型 CSRF」的剩余入口——SSI 规则删除、自定义错误页删除、Gzip 开关、PHP 环境重置、
  站点进程重启、禁止 IP 开关/删除，原本用 `location=` / `window.location` / `$.get` / `<a href>` 触发，
  可被 `<img src="…&a=del…">` 借受害者会话执行。统一下沉 `Control::require_post()` 守卫，
  前端改用 `$.post` / `epPost()`；其余经 `functoin_checkon`（本就 POST）的开关无需改动。
- `data/kangle/nodewww/webftp/framework/runtime.php`、`vhost/view/default/common/head.html`、
  `style/csrf.js`：站点用户端（vhost）此前 `csrf_policy()` 遇 `VHOST_PATH` 直接 `skip`，
  等于完全无 CSRF 防护。本轮改为 **enforce token**：vhost 每个页面输出
  `<meta name="csrf-token">` 并加载 `style/csrf.js`（复用管理端全局注入脚本）给所有
  `$.ajax` / 原生 POST 表单注入 `_csrf`，登录页由 `login.html` 内置 `{{$csrf_field}}`；
  写请求缺 token 一律 403。`sso` 控制器豁免（`vhost/sso/login` 是跨站免密登录入口，
  自带 `md5(r.name.sess_key.skey)+hash_equals` 签名校验，等价/强于 CSRF token）。
  同时 `csrf_need_reauth()` / `csrf_reauth_level()` 对 vhost 关闭二次密码确认——
  站点用户改密不收集管理员旧口令，沿用共享清单的 STRICT 档会把改密打成 403；
  token 校验仍由 enforce 档保证，防护不打折。
- `docker-compose.yml`、`install.sh`、`lib/security.sh`：`3313` 旧注释谎称「已排除该组件」，
  与实际不符——full 模式下 `config.xml` 监听 3313、`dbadmin/mysql` 内置 phpMyAdmin、
  管理端链接 `:3313/?pma_admin=1`，组件确实在运行，故端口与提示本身正确；修正误导注释。
  并让提示与防火墙按「phpMyAdmin 实体是否存在」决定：`install.sh` 仅在组件实体存在时
  打印地址/列为已安装，`lib/security.sh` 仅在组件实体存在时放行 3313，避免组件缺失时
  仍给出无效地址或无谓开放端口。
- `kangle/entrypoint.sh`：acme.sh 续期 cron 注册的「读 crontab → 过滤 → 写回」临界区
  无锁，entrypoint 每次容器启动都调用，并发启动（recreate 重叠 / 多副本）时两个进程都
  判「任务不存在」各写一行 → 重复注册、一天续两次证书。用 `flock` 串行化临界区
  （`/var/lock/ep-renew-cron.lock`），flock 缺失时降级为无锁写入，锁失败 / 写失败均只
  告警不阻断启动。
- `data/kangle/nodewww/webftp/framework/lib/pathguard.php`：新增零依赖纯函数库，把全仓库
  「解析路径段 / 判定穿越」逻辑统一收敛到 `path_segments()` / `path_has_traversal()`，
  `splitdir()` 改为薄封装，`runtime.php` 全站 require，6 处 `in_array('..', preg_split)`
  调用点全部替换。配合上述 PHP 单测锁死行为，防止后人改回 strpos 子串匹配误伤
  `..x` / `a..b` 等合法目录名。
- `data/kangle/nodewww/webftp/framework/runtime.php`：`filterParam` 的 `dir`/`path`
  过滤用 `strpos($param,'..')` 子串匹配，含 `..x`/`a..b` 等合法目录名的整条路径
  参数会被丢弃；改为按路径段精确匹配 `..`。同文件 `BaseCall()` 在参数非数组时
  调用 `debug_print_backtrace()`，会把含绝对路径的调用栈直接输出到 HTTP 响应
  （`display_errors=Off` 也拦不住）；改为 `error_log` 记日志，不再向客户端回显。
- `data/kangle/nodewww/webftp/framework/api/filemanager.api.php`：`assertNotDenied()`
  对绝对路径用 `strpos '..'` 子串匹配，站点内 `..x`/`...` 等合法目录会被拒绝
  访问；`safeName()` 在 `basename()` 后仍用 `strpos '..'` 误伤 `..x`/`a..b` 合法
  文件名（精确匹配 `..` 已足以拦穿越）；均改为按段精确判定或移除多余子串校验。
- `data/kangle/nodewww/webftp/framework/api/certtask.api.php`：`certFileMtime()`
  用 `strpos($file,'..')` 子串匹配拒绝证书文件路径，误伤 `..x` 等合法证书文件名
  导致 mtime 取不到；改为按路径段精确匹配 `..`。
- `data/kangle/nodewww/webftp/framework/api/cdnPrimary.api.php`：`read_file_b64()`
  在 `basename()` 后仍用 `strpos '..'` 子串匹配，误伤 `..x`/`a..b.xml` 合法文件名；
  精确匹配 `..` 已足够，移除多余子串校验。
- `data/kangle/nodewww/webftp/framework/api/cdnSlave.api.php`：`safe_filename()`
  用 `strpos '..'` 子串匹配，误伤 `a..b.xml` 等合法证书文件名（扩展名白名单已
  限定单段，`..` 本身无后缀不会通过）；移除多余子串校验。
- `data/kangle/nodewww/webftp/vhost/control/index.ctl.php`：`ftp()` 用
  `strstr($ftp_subdir,'..')` 子串匹配拒绝 ftp 子目录，误伤 `...`/`..x` 等合法
  目录名；改为按路径段精确匹配 `..`。
- `data/kangle/nodewww/webftp/framework/lib/webftp.lib.php`：`splitdir()` 用
  `strstr($dir, '..')` 子串匹配判定“返回上一层”，合法目录名 `...`/`..x`/`a..b`
  会被误弹一层，导致路径算错、删除操作作用到错误目录；改为整段精确匹配
  `$dir === '..'`。
- `data/kangle/nodewww/webftp/vhost/control/webapp.ctl.php`：`install()` 与
  `ajaxInstall()` 的安装目录校验同样用 `strstr` 子串匹配，误伤含两个点的合法目录
  名；改为按路径段精确匹配 `..`（`in_array('..', preg_split(...))`），真正的 `../`
  穿越仍被拦住。
- `data/kangle/nodewww/webftp/framework/api/filemanager.api.php`：`root()` 在
  `scope()==='system'` 时返回全盘根 `/`，但 `setScope()` 全仓库无调用方、`$_SESSION`
  标记无人设置，入口一旦接通写操作即以 root 身份作用于整个容器；根锚点写死为站点
  目录 `ROOT_SITE`，消除 latent 越权风险。
- `data/kangle/nodewww/webftp/framework/api/filemanager.api.php`：`lastError()` 直接
  返回 `error_get_last()['message']`，其内含绝对路径（如
  `file_get_contents(/home/ftp/...)`），经 `fail()`/`json_encode` 回显浏览器会泄露
  服务器目录结构；回显前用 `preg_replace` 剥掉站点根前缀，保留错误语义。
- `kangle/entrypoint.sh`：acme.sh 续期 cron 写入时 `grep -v` 只过滤自有
  `renew_ssl.sh` 行，未过滤 acme.sh 原生 `--cron` 行，已存在时会重复写入；改为
  `grep -vE 'acme\.sh|renew_ssl\.sh'` 同时去重。
- `kangle/healthcheck.sh`：`http_ok()` 无 curl 时直接 `return 0`，端口挂了也判健康；
  改为无 curl 时用 bash 内置 `/dev/tcp` 做 TCP 连通性兜底探测。
- `upgrade.sh`：3 处给用户的手动回滚提示把 `git reset --hard` 与容器重建用 `&&`
  串联，重置失败时重建不会执行；提示串解耦为 `;`，重建不依赖重置成功（实际
  `restore_service()` 本就分两步独立判定，仅提示文案误导）。
- `framework/api/vhost.api.php`、`framework/lib/vhostProduct.lib.php`：默认页下发原用
  `@exec(copy(...))`，`copy()` 返回 bool 被当成 shell 命令执行，恒返回空串（falsy），
  导致复制成功也被判定为失败；改为直接返回 `copy()` 的布尔结果。
- `admin/control/*`、`vhost/control/*`、`api/control/*`、`modules/php/php.php` 等 34 个文件
  共 163 处 `trim($_REQUEST/$_POST/$_GET[...])`：PHP 8 下请求参数为数组时 `trim(array)`
  抛 `TypeError` 致接口 500（`isset` 守卫对数组仍为 true，不足以防护）；统一改为
  `trim((isset(...) && is_scalar(...)) ? strval(...) : '')`，参数未定义或为数组时降级为空串。
- `api/control/cdn.ctl.php`：`sync_cdn_access()` 的 `base64_decode($_REQUEST['access'])`
  在参数为数组时抛 `TypeError`；加 `is_scalar` 守卫降级为空串，由下游 `!$access` 拦截。
- `framework/api/vhost.api.php`：`check_ssl()` 与 `getQuota()` 在 kangle 不可达
  时 `makeWhm` 返回 false，原实现直接 `->call` 触发 PHP 8 Error 使 SSL/配额页 500；
  现降级返回 `null`/`false`。`changeStatus()` 原忽略 `noticeChange()` 结果，数据库
  已改启停但 kangle 重载失败仍报成功，现重载失败如实返回 false。
- `vhost/control/ssl.ctl.php`：`check_ssl` 降级返回 `null` 后，不再把查询失败误判
  为“SSL 已关闭”而删除 `ssl_rewrite` 跳转链，也不误显示跳转已开启。
- `framework/api/utils.api.php`：`fixPriv()` 的 `db_user`/`db_passwd` 与 `syncVhost()`
  的 `username` 原为直接字符串拼接，含单引号可闭合 SQL 注入；现分别用
  `mysqli_real_escape_string` 与 `PDO::quote`/`intval` 处理所有拼接字段。
- `admin/control/nodes.ctl.php`：`edit()` 的 `$name` 来自 `trim($_REQUEST['name'])`，
  数组参数触发 PHP 8 TypeError，含 CR/LF 的值可注入 `Location` 响应头；现强制标量、
  剔除控制字符，空值回退编辑表单，并补 `dev` 的 `isset` 判断。
- `framework/api/record.api.php`：在记录新增、更新、删除边界校验域名、主机名、
  记录类型、值、线路与 TTL；原实现允许换行/制表符进入 zone，可注入任意 DNS
  指令，`view` 中的 `../` 还可穿越 zone 目录；记录查询失败后不再按数组继续删除。
- `framework/api/bind.api.php`：`dig`/`named-checkzone` 动态参数统一
  `escapeshellarg`；修复 hash 目录已存在时 `mkdirAllHash()` 不递增下标造成的
  死循环；校验 DAO 返回、目录创建、线路名与 TSIG key，新 zone 发布前执行
  `named-checkzone`，已有 zone 改为原子替换，避免失败时先删掉最后一份有效配置。
- `framework/dao/records.dao.php`：`recordGetCount()` 的 SQL 别名由 `count`
  改为调用方实际读取的 `max_record`；原别名不匹配使记录条数上限永远不触发。
- `api/control/dns.ctl.php`：`sync_record` 校验 Base64/JSON/domains 类型，
  `record_get`/`record_del` 显式拒绝数组参数，避免 PHP 8 `trim(array)` 以及删除
  条件被畸形参数意外扩大。
- `admin/control/views.ctl.php`：DNS 线路表单拒绝数组入参，TSIG key 仅接受
  16–512 位 Base64 字符，阻断 named.conf 的 `secret` 字符串注入。
- `framework/api/backup.api.php`：站点列表、目录枚举、MySQL dump、配置备份与
  远程上传失败均逐层返回；失败时不再推进 `backup_last_time`/`last_all_time`，
  独立增量任一库失败不再 purge binlog；dump 管道启用 `pipefail`，所有远程分卷
  成功后才删除本地副本，并转义备份密码、数据库主机和动态文件路径。
- `framework/api/remotestorage.api.php`：远程探针校验本地完整写入，配置留痕/
  测试状态按 `execute()` 真实结果返回；S3 目录删除不再处理 100 页后固定报成功，
  必须持续翻页到服务端确认结束。
- `admin/control/dns.ctl.php` `domainAdd()`：原实现把整行记录数组传给
  `bind::domainAdd(string)`，PHP 8 直接 TypeError，且忽略每个域名的写入结果；
  现按域名去重、校验类型并统计成功/失败返回。
- `framework/api/domain.api.php`：新增 `validDomainName()`，域名新增/更新/删除
  拒绝空白、控制字符、引号、反斜杠、斜杠、分号，阻断 named.conf/zone 注入与
  `domainDel` 的 `unlink` 路径穿越。
- `api/control/dns.ctl.php`：`record_add` 在域名不存在或计数查询失败时不再把
  返回值当 0 条（原实现可绕过 `max_record` 配额）；`domain_add/update/del`、
  `sync_init` 对数组入参与缺失 `views/ip` 做标量/存在性校验。
- `api/control/cdn.ctl.php` `sync_vhost_cdn()`：校验 nodename/vhost 名（防穿越）、
  `mkdir(0700)` 检查结果、回查站点是否落库、access 载荷校验、域名写入失败与
  `commit()` 失败均回滚并返回 500（原实现失败仅 break 后继续 commit）。
- `admin/control/acmessl.ctl.php` `writePermToken()`：`chmod 0600` 失败即删除
  token 文件，避免 DNS API 凭据留在盘上。
- `vhost/control/session.ctl.php`：修改站点/数据库密码不再在响应中回显明文新密码。
- `framework/lib/access.lib.php`：`listTable()` 失败统一返回空数组（原返回 `false`，
  所有调用方以 `foreach/count` 消费，PHP 8 下产生告警并误走建表失败分支）。
- 站点/服务器/节点/备份/DNS 列表页加固：`admin/vhost.ctl.php`、`admin/servers.ctl.php`、
  `admin/views.ctl.php`、`admin/manynode.ctl.php`、`admin/backup.ctl.php`、
  `admin/bind.ctl.php`、`admin/vhostproduct.ctl.php`、`vhost/info.ctl.php`、
  `vhost/webapp.ctl.php` 在 DAO 失败时不再 `count(false)` / 遍历 `false` 造成 500；
  产品引用查询失败时中止删除而非误判「无引用」。
- 防护列表页加固：`vhost/antiupload.ctl.php`、`vhost/banip.ctl.php`、`vhost/cdn.ctl.php`、
  `admin/access.ctl.php` 校验 `listChain` 返回，失败降级为空列表。
- `api/control/cdn.ctl.php` `sync_cdn_access()`：校验 nodename/vhost 白名单（防目录
  穿越）、`mkdir(0700)` 使用八进制常量并检查结果、access.xml 改为临时文件+rename
  原子写入并校验短写。
- `framework/dao/records.dao.php`、`vhost.dao.php`、`vhostinfo.dao.php`、
  `setting.dao.php`：域名、账号口令、节点前缀等拼接值统一 `daddslashes`/取整；
  `setPasswd` 明确按已哈希值写入，避免二次哈希。
- `vhost/control/domain.ctl.php`：`domain_root.txt` 读取失败不再 `explode(false)`
  TypeError；两段域名不再访问 `$data[-1]`。
- `vhost/control/anticc.ctl.php`、`vhost/control/phpset.ctl.php`：`access.xml`/
  php.ini 读取失败时降级空串，避免未定义下标与类型告警。
- `admin/control/bind.ctl.php` `bindInstall()`：等待脚本结束并校验退出码与 named
  二进制，失败输出末尾日志而非静默空白。
- `vhost/control/webapp.ctl.php`：应用跳转 URL 过滤 CR/LF，节点返回的扩展名
  rawurlencode，阻断响应头注入。
- `framework/api/restore.api.php`：binlog 清单读取失败/为空直接判失败，避免
  「未回放任何增量」仍报恢复成功。
- `vhost/control/ssl.ctl.php` 证书保存链路补齐结果校验：`updateVhost` 失败时不再
  先删站点证书文件（否则配置仍指向已删除的 .crt/.key，443 直接握手失败）；
  `noticeChange` 失败不再提示「保存成功」；`http2()` 同步校验重载结果。
- `admin/control/session.ctl.php` `changePassword()`：原密码改用 `hash_equals`
  恒定时间比较并拒绝数组入参（原 `!=` 松散比较），服务端校验管理员账号非空、
  新密码长度 6-128，避免把空账号/超短口令写入 kangle。
- `admin/control/sso.ctl.php`、`vhost/control/sso.ctl.php`：SSO `sess_key` 改为
  一次性令牌，验签成功即从会话移除，原实现同一签名链接在会话存活期内可反复登录。
- `framework/api/restore.api.php` 数据库恢复链路补齐结果校验：
  `restoreMysql()` 捕获 `PDOException`（原实现裸 `new PDO` 在数据库不可用时
  致命中断）、使用配置的 `db_host`、校验 `SHOW VARIABLES`；
  `restoreMysqlInc()` 任一 binlog 回放失败返回 `false`（原实现仅 `continue`
  仍报成功，数据库停在缺失增量点）；`restore()` 将数据库失败计入整体结果，
  不再固定打印「done」。
- `vhost/control/ssl.ctl.php` `domainSslRewrite()` 同 `sslRewrite()` 的 switch 贯穿：
  单域名跳转链已存在时再次开启会落入 `case 2` 把链删掉；现分支无条件 `break`。
- `admin/control/hostcdn.ctl.php` `hostcdn()` 校验 `listChain` 返回：失败时
  `->children()` 在 PHP 8 抛 `Call to a member function on bool`，整页 500；现降级空列表。
- `admin/control/acmessl.ctl.php` `deployCertToVhost()` 校验私钥 `chmod`、
  `setSystemFile` 与 `updateVhost` 结果：原实现忽略失败仍提示申请成功，私钥可能
  保持 0644 或 vhost 未指向新证书。
- `vhost/control/ssl.ctl.php` `sslRewrite()` 修正 switch 贯穿：`break` 写在 `if`
  内部，`status=1` 且跳转链已存在时会落入 `case 2` 把链删掉——再次点击「开启」
  反而关闭 HTTPS 跳转；现每个分支无条件 `break`，已是目标状态时直接成功。
- `vhost/control/anticc.ctl.php` `anticcAdd()` 检查旧防护链删除结果：删除失败又
  追加新链会让新旧两套 CC 阈值同时生效，拦截强度与页面设置不一致；现失败提示。
- `framework/api/product.api.php` `getVhostProducts()` 校验 `getSellProducts` 返回：
  查询失败返回 false 时原实现直接 `count(false)`，PHP 8 抛 TypeError 使产品下拉框
  整页 500；现降级为仅含分组头的空列表。
- `admin/control/slave.ctl.php` `slaveGetAll()` 校验 `slavesGet` 返回：查询失败时
  原实现 `count(false)` 在 PHP 8 抛 TypeError，联动下拉直接 500；现降级为空列表。
- `api/control/dns.ctl.php` `get_salt()` 修正随机下标越界：`rand(0, strlen($str))`
  会取到字符串末尾之外，PHP 8 下产生 Uninitialized string offset 警告且该位补空，
  削弱 salt 随机性；改为 `rand(0, $str_len - 1)`。
- `framework/api/vhost.api.php` `setSystemFile()` 校验私钥 `chmod` 结果：原实现
  忽略返回值，权限收紧失败时私钥仍为默认 0644，同机其它站点用户可直接读取；
  现失败返回 false。
- `vhost/control/ssl.ctl.php` 两处证书保存流程校验私钥 `chmod 0600` 结果：失败时
  清理残片并如实报错，不再在私钥仍可被他人读取时提示「保存成功」。
- `api/control/cert.ctl.php` `deployPair()` 校验私钥权限与 `updateVhost` 写入结果：
  原实现 chmod 失败或配置未落库仍返回成功，站点实际仍用旧证书 / 私钥可读；现
  如实返回失败。
- `admin/control/acmessl.ctl.php` `remove()` 校验证书目录是否真的消失：原实现不
  检查 acme.sh 删除结果，失败仍记「删除成功」；现目录残留即如实报错。
- `framework/api/dnssync.api.php` `syncViewAndIp()` 检查 DNS 同步序号写入结果：
  原实现忽略写库结果仍返回成功，序号未落库会重复拉取同一批记录；现失败返回。
- `admin/control/manynode.ctl.php` `sync()` 检查 `sync_node` 结果：原实现忽略同步
  失败直接刷新列表，管理员以为配置已推送到辅节点；现失败提示。
- `vhost/control/cdn.ctl.php` `switchIp()` 关闭 IP 封禁时检查删链结果：原实现忽略
  `delChainByName` 直接跳回列表，删除失败时 CDN 节点仍挂着封禁链，用户以为已关闭；
  现如实报错。
- `vhost/control/cdn.ctl.php` `delBanip()` 修正删除失败分支的方法名拼写（`fecth` →
  `fetch`）：原实现调用不存在的方法，删链失败时抛致命错误，用户只看到 500 而没有
  「删除失败」提示。
- `admin/control/backup.ctl.php` `resetTime()` 检查备份计时清零结果：原实现忽略
  写入结果仍渲染表单，数据库异常时计时未清零，定时备份会被跳过；现失败提示。
- `admin/control/access.ctl.php` `startFilter()` 检查过滤链增删结果：原实现开启 /
  关闭时忽略 `addChain` / `delChainByName`，链写入失败仍跳回列表并显示成功，
  响应过滤实际未开启或仍在生效；现失败提示。
- `admin/control/access.ctl.php` `insertResponse()` / `addfilter()` 检查关键字入库
  与访问链写入结果：原实现两者都忽略，`addfilter` 仍跳回列表，用户以为关键字已
  添加但过滤规则未变；现失败提示。
- `admin/control/access.ctl.php` `addip()` 检查 IP 封禁链写入结果：原实现忽略
  `addChain` 直接跳回列表，写入失败时该 IP 并未被封禁；现失败提示。
- `vhost/control/protection.ctl.php` `startHotlinking()` / `emptyAllSettin()` 检查
  删链结果：原实现删除失败仍提示「成功」，关闭防盗链或清空规则后站点仍继续拦截
  外链；现如实报错。
- `vhost/control/cache.ctl.php` `cacheCheckOn()` 关闭缓存时检查删链结果：原实现
  删除失败仍提示「成功」，缓存链仍挂在 BEGIN 上继续按旧规则缓存；现如实报错。
- `admin/control/migrate.ctl.php` `migrateWebRestore()` / `migrateSqlRestore()` 校验
  远端 shell 返回码：原实现只判对象是否存在，远端返回非 200/201 时仍回 200 并带
  无效 session，前端误以为站点文件 / 数据库已开始恢复；现如实返回失败。
- `admin/control/migrate.ctl.php` `migrateWeb()` / `migrateSql()` 先判空再 `getCode()`：
  `callWhm` 连接失败返回 false、XML 解析失败返回 null，原实现直接调用成员方法在
  网络异常时抛致命错误；现返回可读的 500 失败码。
- `admin/control/product.ctl.php` `syncProductAllVhost()` 更新失败后不再输出
  「同步成功」：原实现先打印失败再无条件打印成功，管理员会误以为该站点已按新
  产品重建；现失败即跳过该站点并 `continue`。
- `admin/control/manynode.ctl.php` `autoSync()` 检查 `cdn_auto_sync` 开关写入结果：
  原实现忽略写库结果照常装/卸 cron 并提示成功，容器重建后 `cronresync` 会按旧
  setting 恢复，自动同步开关静默回退；现写入失败如实提示。
- `admin/control/manynode.ctl.php` `pageList()` 检查主节点名称写入结果：原实现
  忽略写库结果继续渲染列表，页面看似已保存，实际 `local_cdn_name` 仍是旧值，
  后续「是否已设置主节点」判断与同步标识都基于旧名称；现失败提示。
- `framework/api/healthprobe.api.php` `setEnabled()` 检查总开关写入结果：原实现
  数据库异常时仍装/删 cron 并返回成功，容器重建后按旧 setting 恢复导致总开关
  静默回退；现写入失败返回错误并记录 last_error。
- `framework/api/restore.api.php` `restore()` 检查 `restoreEtc()` 结果：原实现忽略
  etc.7z 恢复结果，vhost/证书/kangle 配置解压失败仍继续逐站恢复并报成功；现中止
  并明确输出 `restore etc FAILED`。
- `framework/api/restore.api.php` `restoreMysql()` 遇到 `tmp` 目录先自增 `$i`：
  原实现只 `continue` 未自增，`restore_dir` 含 tmp 时死循环卡住整个恢复流程。
- `framework/api/domain.api.php` `domainAdd()` 检查域名入库结果，并在 zone 文件
  写入失败时回滚数据库记录：原实现忽略入库结果、zone 失败也返回成功，面板会
  出现无法管理或永不解析的域名。
- `framework/api/domain.api.php` `domainUpdate()` 检查数据库更新结果：写库失败
  仍按旧数据重写 zone 并返回成功，界面显示已保存但配置未变；现如实失败。
- `admin/control/security.ctl.php` `add()` 逐项检查 6 个安全设置写入结果：原实现
  全部忽略，数据库异常时仍提示「更新设置成功」，登录 IP 白名单 / 验证码设置实际
  未生效；现失败返回具体设置名并提示。
- `admin/control/health.ctl.php` `saveSettings()` 检查健康探测选项写入结果，失败
  记录 error 审计并提示「设置未生效」，不再跳转成功页。
- `admin/control/access.ctl.php` `emptyFilter()` 检查关键字清空结果：删除异常时
  原实现仍卸载访问链并跳转，旧关键字下次会被重建；现如实报错（0 行不影响）。
- `api/control/da.ctl.php` `CMD_API_ACCOUNT_USER()` 检查 `addVhost` 结果：原实现
  无条件返回 `error=0 created successfully`，建站失败（重名/库异常/磁盘满）时
  外部计费或迁移系统会误以为账号已创建；现返回 `error=1`。
- `framework/api/install.api.php` `executeSql()` 返回真实执行结果：原实现无条件
  `return true`，建表 SQL 全部失败也会被当作初始化成功；现逐条统计失败（重复
  列/键/已存在视为重放噪声），真实失败返回 false。同时修正注释行 `continue` 前
  未自增导致的死循环隐患。
- `admin/control/session.ctl.php` 首次安装检查 `install_sql()` 结果：SQL 导入失败
  时原实现仍写入版本号并放行登录，面板随后因缺表不可用且不会再次初始化；现中止
  并提示检查数据库连接与权限。
- `framework/api/shell.api.php` 定时配额任务校验 `changeStatus` 结果：
  `check_db_used()` 与 `check_flow()` 原先在关停/恢复失败时仍打印「Pause / successfuly」，
  运维日志掩盖站点实际未按配额关停；现失败会明确记录。
- `framework/api/shell.api.php` `check_flow()` 在 `getMonthFlow` 返回非数组时跳过该站点：
  原实现把查询失败当成 0 流量，会把因超流量被关停的站点全部重新放开。
- `modules/php/php.php` `php_set_cli_version()` 回读软链指向并返回真实结果：
  `ln -sf` / `rm -f` 失败不会抛错，原实现让 `nodes.ctl.php` 在 `/usr/bin` 只读时
  仍提示设置已保存；现切换失败会明确报错。
- `vhost/control/index.ctl.php` `refreshDbUsed()` 检查 `changeStatus` 结果：数据库
  容量恢复后自动解封失败仍提示「网站状态恢复成功」，站点实际仍暂停；现如实报错。
- `api/control/da.ctl.php` `daSelectUser()` 汇总暂停/解封/删除失败项：原实现无论
  成败都返回 `error=0`，外部计费或迁移系统会误判批量操作已生效；现返回 `error=1`。
- `vhost/control/rewrite.ctl.php` `rewriteCheckOn()` 校验挂载链的增删与 HTTPS 跳转
  链恢复结果：原先增删失败仍跳回列表、恢复 `!ssl_rewrite` 失败也静默，伪静态或
  80→443 跳转可能实际未生效；现逐项检查并如实报错。
- `vhost/control/whitelist.ctl.php` `switchUrl()` 关闭白名单时检查删链结果并记录
  审计：失败仍记「已关闭」会让 URL 白名单继续放行；现如实报错。
- `vhost/control/banip.ctl.php` 批量导入前校验 IP 黑名单挂载链：BEGIN 挂载失败时
  规则只写进表但永不生效，原实现仍继续导入并提示「成功导入 N 条」；现直接报错并
  记录审计，不再产生假成功。
- `vhost/control/banip.ctl.php` IP / URL 封禁关闭时检查 `delChainByName` 结果：
  删除失败仍提示「成功」会让用户误以为封禁已关闭；现如实报错。
- `vhost/control/whitelist.ctl.php` `switchIp()` 关闭白名单时检查删链结果并记录
  审计：删除失败仍记「已关闭」会让白名单继续放行；现如实报错。
- 安全功能开关检查链操作结果：`speed.ctl.php`（限速）、`antisql.ctl.php`（防注入）、
  `anticc.ctl.php`（防 CC）、`antiupload.ctl.php`（防恶意上传）的开关原先忽略
  `addChain` / `delChainByName` 返回值，链写入失败仍提示「成功」，防护实际未生效；
  现失败返回「设置失败」。
- `vhost/control/antiupload.ctl.php` `antiuploadStart()` 补齐 `switch` 的 `break`：
  `case 0` 命中已开启分支时会穿透到 `case 1` 把链删掉，开关重复点击会反转状态；
  现每个分支独立结束。
- `api/control/cert.ctl.php` 部署证书校验 `ssl.crt` / `ssl.key` 写入长度：原实现只
  判 `file_put_contents === false`，磁盘满短写后仍更新 vhost 并返回成功，截断的
  证书让 443 TLS 握手失败；现长度不符即删除残片并如实失败。
- `admin/control/acmessl.ctl.php` `writePermToken()` 校验续签 token 写入长度：
  磁盘满短写会留下残缺 token，acme.sh 续期时才失败且难以定位；现写入不完整即删除
  残片并写诊断日志。
- `kangle/entrypoint.sh` 凭据注入校验写入长度：`inject_secret_php()` 原先只判
  `file_put_contents === false`，磁盘满短写后仍 `rename` 上位，config.xml /
  node.cfg.php 被截断且入口脚本记为「已注入」；现写入长度不足即删除临时文件并
  走失败路径，不再覆盖原配置。
- `install.sh` 生成 `node.cfg.php` 校验复制结果：模板复制失败（磁盘满 / 权限）时
  原先仍打印「已由模板生成」，环境变量不可用时面板缺少兜底配置无法初始化；现
  复制成功且文件非空才算生成，否则清理残片并告警。
- `modules/php/php.php` `php_call()` 切换 PHP 版本调整顺序并检查结果：原先先删除
  per-site ini、再调用 `updateInfo` / `set2` 且完全忽略返回值，数据库更新失败时旧
  ini 已丢失、handler 未变，界面却无任何失败提示；现先更新两处配置均成功后再清理
  旧 ini，任一步失败即中止。
- `modules/php/php.php` `php_precreate()` 同名站点重建清理旧 per-site ini：原先
  `@unlink` 失败被静默忽略，新站点会继承旧站点的 `disable_functions` /
  `open_basedir` 等自定义配置；现删不掉时清空文件退化为默认配置，仍失败则写日志。
- `vhost/control/cache.ctl.php` `cacheCheckOn()` 检查 `addChain` 结果：开启缓存时
  链写入失败（表不存在 / 配置写入异常）原先仍提示「成功」，缓存实际未启用；现
  失败返回「开启失败」。
- `api/control/dns.ctl.php` DNS 同步写入 IP 配置校验长度：磁盘满时 `fwrite`
  返回已写字节数而非 `false`，原实现直接 `fclose`，半截 `ip.conf`（临时文件
  分支还会先经 `checkConf` 再 `rename` 上位）后仍返回同步成功，解析记录会指向
  错误地址；现短写即删除残片并返回 500，`checkConf` / `rename` 失败也清理临时文件。
- `api/control/cdn.ctl.php` CDN 同步写访问配置校验长度：`fopen` 失败原先被
  `if ($fp)` 静默跳过，短写也照常继续建库并返回成功，CDN 会以残缺规则对外服务；
  现打开失败 / 写入不完整均删除残片并返回 500。
- `admincron.api.php` `run()` 检查执行状态写回结果：`updateById` 失败时原先
  完全不感知，任务已执行但面板「上次运行 / 状态」永远停在旧值；现写回失败会在
  任务日志追加「执行状态写入数据库失败」留痕。
- `vhost/control/cacheclean.ctl.php` `cachecleanFrom()` 兼容空域名列表：
  `getDomain` 在无记录或查询失败时返回 `false` / `null`，直接 `foreach` 在 PHP 8
  会告警，且未初始化的 `$li` 传给模板触发未定义变量；现先判 `is_array` 并初始化。
- `filemanager.api.php` 编辑器保存校验写入字节数：磁盘满 / 配额超限时
  `file_put_contents` 返回实际写入字节数而不是 `false`，原实现只判 `false`，
  截断文件仍提示「已保存」，随后面板读到残缺内容；现不完整即报错并回报字节数。
- `certtask.api.php` 安装证书分发 cron 校验引导脚本与 cron 行的写入长度：磁盘满
  短写时 `file_put_contents` 不返回 `false`，原实现把截断的 `certtask_run.php`
  或残缺 cron 行当作安装成功，任务每分钟执行失败却无人知晓；现清除残片并返回失败。
- `certtask.api.php` 卸载 cron 回读残留文件：`/etc/cron.d` 只读或文件带 `+i` 时
  `unlink` 静默失败，原实现无条件返回 `true`，调用方误以为调度已停止，残留 cron
  继续每分钟推送证书。
- `dnsapi.api.php` 安装 acme.sh DNS bridge 插件校验写入长度：短写留下的残缺
  `dns_*.sh` 会在证书续期做 DNS-01 验证时才失败，安装阶段却报告成功；现检测到
  不完整即删除残片并返回失败。
- `framework/dao/httpauth.dao.php` 补齐 `delAll()`：API 一直在调用
  `daocall('httpauth','delAll')`，但 DAO 没有该方法，`BaseCall` 在
  `method_exists` 失败时静默返回 `false`，于是删除站点只删了 `.htpasswd`
  而数据库行永久残留；同名站点重建后 `sync()` 会把这些旧用户重新写回，旧凭据
  对新站点仍然有效。
- `httpauth.api.php` 删除认证用户回读数据库与文件结果：数据库删除失败或
  `.htpasswd` 删不掉时原先仍返回 `true`，已删除站点的认证继续生效；现如实失败。
- `httpauth.api.php` 重建 `.htpasswd` 校验写入字节数：磁盘满短写会让部分用户
  被锁在站点外，而面板仍显示保存成功；现校验 `fwrite` 长度与 `fclose`。
- `utils.api.php` `writeConfig()` 校验关键配置文件写入长度：节点 / 设置 / 产品
  配置被短写后会留下无法解析的 PHP，面板重启直接白屏；原先忽略 `fwrite` /
  `fclose` 结果仍返回 `true`，现不完整即返回失败。
- `admin/control/domain.ctl.php` 保留域名配置改为原子写回：原先 `fopen('wt')`
  先截断正式文件，再忽略 `writeDomainConfig` 的写入结果并无条件跳转，磁盘满 /
  权限异常时保留域名表被清空或截断，管理端却显示成功，用户可注册本该禁止的
  保留域名；现写临时文件、校验完整后 `rename`，失败保留旧配置并明确报错。
- `framework/api/utils.api.php` 的 `writeConfig()` 打开失败不再通过
  `return trigger_error(...)` 返回 `true`（`trigger_error` 恒返回 true），
  并让 `writeDomainConfig()` 返回真实写入结果。
- `admin/control/setting.ctl.php` 在 `writeConfig()` 失败时提示「配置文件保存
  失败」：数据库已更新但 `setting.cfg.php` 仍旧，面板实际读的仍是旧配置，
  原实现忽略返回值让用户以为设置已生效。
- `framework/api/cdnPrimary.api.php` 安装自动同步 cron 校验写入长度：磁盘满短写
  产生的残缺 cron 行原会被 `rename` 发布，cron 静默忽略后 CDN 自动同步永不
  执行，而面板显示已启用。
- `tools/doctor.sh` 的磁盘余量与备份新鲜度不再静默跳过：`df` 输出异常时明确
  告警「跳过余量检查」，`find` 失败时不再因输出为空把陈旧备份当成很新。
- `framework/api/backup.api.php` 站点备份的完整清单写入失败即中止：`backupWeb()`
  原先忽略 `writeListFile($result[0], $txt, $vh)` 的返回值，完整清单只写入一部分时
  后续 nb 清单照写、7z 只打包清单内的文件，备份被当作成功却缺少站点数据。
- `framework/api/backup.api.php` 的 `writeListFile()` / `writeFlatListFile()`
  逐行校验写入长度：磁盘满短写会产生不完整清单，增量备份与恢复会漏文件；另补上
  空清单提前返回时的 `fclose`。
- `admin/control/session.ctl.php` 初始化写入 `all_in_one.xml` 校验结果：原实现
  忽略 `fwrite` 并恒返回 `NULL`，短写后 kangle 站点模板缺失，机器表现为「面板能开、
  站点起不来」；现失败即中止初始化并明确报错。
- `framework/api/install.api.php` 的 `writeVersion()` 校验 `install.lock` 写入长度：
  短写会留下空/截断的版本号，`getInstallVersion()` 读不到版本便认为「尚未安装」，
  每次请求都重放安装 SQL 与升级流程；原先忽略 `fwrite`/`fclose` 仍返回 `true`。
- `framework/api/process.api.php` 的 `check_whm_file()` 打开失败不再崩溃：
  原实现不判 `fopen` 结果，失败时 `fwrite(false, ...)` 在 PHP 8 抛 `TypeError`
  把可恢复的配置问题变成 500；现返回失败并校验 whm 配置完整写入、短写清理残片。
- `framework/api/utils.api.php` 的 `mergeKeyword()` 初始化累加变量并拒绝非数组：
  首次拼接 `$va` 未定义，PHP 8 会刷 `Undefined variable` 警告。
- `admin/control/manynode.ctl.php` 增删 / 停用节点不再忽略 `install_cron` 结果：
  `/etc/cron.d` 不可写时自动同步任务装不上或回收不掉，原实现只写审计日志，
  页面无任何提示；现通过 `$msg` 展示失败，并在 `manynode/pagelist.html` 渲染提示。
- `framework/api/nodes.api.php` 节点初始化写入配置文件校验完整：`vh_db.xml`、
  `templete.xml`、`linxftp.conf`、`db_config.php`、PureFTPd 启动脚本原先都忽略
  `fwrite` 结果，短写或只读时 `init()` 仍返回成功，管理端显示初始化完成，后续
  站点与数据库连接才以奇怪方式失败；现统一走 `writeCfgFile()` 并失败上报。
- `framework/api/restore.api.php` 恢复时本地拷贝备份失败即中止：`wgetFtpfile()`
  忽略 `copy()` 结果仍返回目标路径，后续解压拿到不存在或半截的备份文件，报错与
  真实原因无关。
- `framework/api/healthprobe.api.php` 安装健康探测 cron 校验写入长度：短写的残缺
  cron 行会被 cron 静默忽略，面板却显示已安装。
- `framework/api/admincron.api.php` 写系统计划任务文件校验写入长度：短写残片仍会
  被 `rename` 发布，cron 静默忽略后任务永不执行。
- `framework/api/backup.api.php` 的 `ftpPush()` 补传单卷主包：原实现只探测
  `.001/.002/…` 分卷，单卷场景下 7z 产出的主包被静默漏传，函数却返回 `true`，
  远程端实际没有任何备份；现与 `remotePush()` 同样先收主包再收分卷。
- `framework/api/notify.api.php` 的 SMTP 写入改为循环写满：网络流上的 `fwrite`
  可能返回部分写入字节数，原实现只判 `false`，大邮件正文或命令会被截断。
- `framework/api/cdn.api.php` 与 `api/control/cdn.ctl.php` 的 `rename()` 结果
  判反：`rename()` 返回 `bool`，原写法 `rename(...) == 0` 在成功时得到 `false`
  （`sync_cdn` cron 误报失败、返回非 0），失败时得到 `true`（节点配置根本没落盘
  却报告成功）。现按真实返回值处理，失败清理残片并报错。
- `framework/api/restore.api.php` 恢复前清理旧分卷失败即中止：`delLocalFile()`
  原实现吞掉每个 `unlink` 失败并返回 `true`，残留的旧 `.002/.003` 会与新下载的
  `.001` 混在一起被 7z 解压，恢复出损坏数据；现返回真实清理结果，`restoreMysqlInc`
  与 `wgetFtpfile()` 在清理失败时明确中止。
- `vhost/control/phpset.ctl.php` 切换站点 PHP 版本改为「先改版本、再清旧 ini」并
  回读删除结果：原实现先 `@unlink` 且不看结果——`updateInfo` 失败时插件配置已丢；
  `unlink` 失败时旧版本的 `disable_functions` / `open_basedir` 会静默套用到新版本，
  界面却提示「修改成功」。
- `utils.api.php` 的 `syncVhost()`（首装时把本节点站点导入 vhms）捕获 PDO 异常
  并如实返回结果：目标库不可达 / 账号错误 / 缺驱动时原实现直接 500，导入页只
  显示白屏；DSN 也补上此前被忽略的端口参数。
- `utils.api.php` 的 `delTempleteFile()` 返回真实清理结果：原实现恒返回 `null`，
  且对普通文件也先 `rmdir`（必然失败并刷警告日志）；`func.ctl.php` 的「清理模板
  缓存」因此永远提示成功，权限异常时旧编译模板继续被命中。
- `admin/control/setting.ctl.php` 的 `set()` 逐项检查 `daocall('setting','add')`
  结果：原实现忽略写入失败继续循环，最后把旧值写回配置文件并提示成功，用户以为
  系统设置已生效；现失败即回显具体项名。
- `admin/control/backupremote.ctl.php` 保存远程备份配置时逐项检查写入结果：
  数据库异常时原实现仍提示「远程备份配置已保存」，实际类型 / 凭据仍是旧值，
  每小时备份会继续连旧存储。
- `admin/control/nodes.ctl.php` 保存节点设置时逐项检查 `daocall('setting','add')`
  结果：数据库异常时原实现仍跳转「更新成功」，实际 `skey`、默认 PHP 版本等仍是
  旧值；现失败即回到错误页并标明具体设置项。
- `admin/control/backup.ctl.php` 备份设置先完成全部校验再批量保存，并检查每条
  `daocall('setting','add')` 结果：原实现边存边校验，目录含空格等错误发生在中途，
  已写入大半设置却直接退出；数据库写入异常时也仍重渲染表单，用户以为已保存。
- `admin/control/backup.ctl.php` FTP 测试在连接失败时直接返回 `failed`：原实现把
  `ftp_connect` 的 `false` 传给 `ftp_login`，PHP 8 抛 `TypeError`（500），前端
  只能看到异常；同时补上默认端口 21 与超时。
- `admin/control/backup.ctl.php` 的 bin-log 检测捕获 PDO 连接异常：MySQL 未启动
  或口令错误时原实现抛 `PDOException` 变成 500，备份页连「未开启 bin-log」提示
  都无法显示。
- `admin/control/session.ctl.php` 修改管理信息检查本地 `node.cfg.php` 写入结果：
  kangle 侧口令已变更而本地配置写失败时，原实现仍提示「修改成功」，重启后
  管理信息会回退；现明确提示本地配置未落盘。
- 同文件的首次登录流程在 `node.cfg.php` 写入失败时中止：原实现继续执行安装，
  重启后管理员账号口令丢失且无任何提示。
- `admin/control/session.ctl.php` 首次登录 `config.php` 打不开时同样返回错误页：
  原实现只 `trigger_error` 后继续执行，后续依赖配置的代码在无 `safe_dir` 时白屏 /
  报错；现与短写分支同口径。
- `admin/control/vhost.ctl.php` 删除站点成功后才清理 CDN 同步配置，并让
  `cdn.api.php::delCdnAccessFile()` 返回真实 `unlink` 结果；原实现先删 CDN 配置，
  vhost 删除失败时辅节点会先丢掉站点，且删除失败恒返回 `NULL` 无法判定。
- `modules/php/php.php` 切换 PHP 版本时检查旧 `php-<vhost>.ini` 是否删除成功：
  删不掉时原实现仍继续切换，旧版本的 `disable_functions` / `open_basedir` 等
  会套用到新版本；现直接中止切换。
- `admin/control/vhost.ctl.php` 过期域名清理汇总失败数：`delAllInfo` 失败原先
  仍只输出「删除完成」，运维会误以为已清理干净。
- `admin/control/migrate.ctl.php` 远端 `migrate_complete` 成功后才删除本地中转包：
  原实现先删再判结果，远端失败时源包已被删除，用户无法重试迁移。
- `admin/control/nodes.ctl.php` 数据库口令未实际变更时不再跳转「更新成功」：
  `fixPriv` 在新旧口令都连不上时返回 `false`，原实现仍按旧口令写配置并提示成功。
- `admin/control/nodes.ctl.php` phpMyAdmin 配置写入校验完整长度：该文件含 MySQL
  账号与 blowfish secret，`fopen` 成功但 `fwrite` 短写时原实现仍跳转「更新成功」，
  phpMyAdmin 实际无法解析配置；现失败即删除残片并回到错误提示。
- `admin/control/session.ctl.php` 首次登录生成 `config.php` 校验 `fwrite` 长度与
  `fclose`：短写会留下语法残缺的配置文件并被 `include`，之后所有请求白屏；现
  删除残片并提示检查目录权限 / 磁盘空间。
- `vhost/control/webftp.ctl.php` 只读 / 可写设置校验 `chmod` 结果：原实现完全忽略
  失败且不输出任何 msg，用户以为权限已修改；现提示失败文件数。
- `vhost/control/phpset.ctl.php` 的 PHP 设置与扩展开关不再虚报成功：临时 ini
  短写不再 rename 发布；无自定义项但旧 `php-<vhost>.ini` 删不掉、`reset()` 删除
  失败、部分 `enable-*.ini` 删不掉时均明确报错（原先沿用旧参数/扩展仍提示成功）。
- `vhost/control/webftp.ctl.php` 重命名提示写入 `msg` 变量：原实现
  `assign('重命名成功')` 把文案当变量名，成功/失败都没有任何页面提示。
- `vhost/control/ssl.ctl.php` 站点证书 / 私钥写入失败如实上报：`fopen` 失败、
  `fwrite` 短写、`fclose` 落盘失败原先都被跳过，页面仍提示「保存成功」，
  而 443 端口拿到的是旧证书或被截断的证书；现失败即清理残片并提示重试。
- `vhost/control/webftp.ctl.php` 在线编辑校验 `fwrite` 长度与 `fclose`：原实现
  只判返回值非 0，磁盘满时被截断的文件仍提示「编辑成功」。
- `vhost/control/rewrites.ctl.php` 伪静态规则保存 / 删除如实反馈：目录不存在、
  写入短写、`unlink` 失败原先一律输出「成功」，用户以为规则已生效；现分别明确
  报错（清空规则删除失败会让旧规则继续生效）。
- `admin/control/acmessl.ctl.php` 下发证书校验完整长度并校验旧文件清理：原实现
  只判 `file_put_contents === false`，磁盘满时截断的 `ssl.crt` / `ssl.key` 会让
  443 端口 TLS 握手失败，而面板仍按成功继续下发。
- `framework/api/bind.api.php` 不再忽略解析生效结果：`writeDomainConfig()` 在
  `rndc reload` 失败、向从节点 `syncAllNOdeDns` 失败时返回失败（原先界面提示保存
  成功但 named 仍跑旧配置 / 从节点停留在旧记录）；`domainAdd()` 也检查 zone 文件
  是否写入成功，避免域名入库而解析记录缺失。
- `framework/api/filemanager.api.php` 分片合并校验每段 `fwrite` 长度与 `fclose`
  结果：磁盘满时原实现只判 `false`，合并出的文件被截断却照常 rename 并提示
  「上传完成」。
- `framework/api/webapp.api.php` 修复 XML 解析死循环：遍历 `childNodes` 时遇到
  空白文本节点 `continue` 却不递增下标，远端返回带格式化缩进的 XML 会让接口在
  `while (true)` 中挂死直到超时；同时缺 `<result>` 节点时明确失败而非致命错误。
- `framework/api/bind.api.php` 的 zone / record.conf / named.conf / rndc.conf
  写入校验完整长度：`fwrite` 短写会被直接发布，named 拒绝加载整份配置，
  原实现仍返回成功；临时 zone 文件短写也可能通过 `checkZone`，现一律中止并清理。
- `admin/control/security.ctl.php` 面板证书 / 私钥写入校验完整长度：磁盘满时
  `file_put_contents` 返回已写字节数而非 `false`，截断的证书会让面板 TLS 直接
  失效，原实现仍提示「保存成功」。
- `nodes.api.php` 的 `reboot()` 返回真实调用结果，`security.ctl.php` 在证书已保存
  但重启失败时明确提示「请手动重启容器」；原先丢弃结果，新证书从未加载却报成功。
- `framework/api/backup.api.php` 的 `check_ent()` 在 WHM 调用失败时不再致命：
  `$result` 为 `false` 时调用 `->get()` 在 PHP 8 抛
  「Call to a member function get() on bool」，整轮备份被打断。
- `kangle/entrypoint.sh` 的 sed 兜底注入不再虚报「已注入」：PHP 不可用或无匹配时
  调用 sed，`sed` 在字段缺失 / 双引号属性下不替换仍返回 0，原实现无条件 `return 0`；
  现回读确认新口令确实出现在文件中，否则告警并返回失败。
- `auto-update.sh` 仓库分叉时返回非 0：原先写一条 `diverged` 状态后 `return 0`，
  systemd timer / cron 看不出失败，仓库分叉后每天「成功」却永不再更新。
- `Makefile` 的 `php-lint` 与 `compose-config` 门禁原先忽略失败：`php -l` 报错、
  `docker compose config` 解析失败时仍打印「通过」并以 0 结束；现分别在失败时
  打印明确错误并退出 1，CI 才能真正阻断。
- `lib/panel.sh` 在缺少 `curl` 的主机上不再误报「验证异常」：两次探测都得到
  `000` 会被当成强弱口令探测失败；现明确跳过探测（与无 curl 的其它检查同口径）。
- `framework/crontab.php` 与 `crontab.api.php` 让每日调度失败可见：原实现顶层
  `return apicall(...)` 恒以 0 退出，`runDay()` 也逐个节点丢弃 `reload_all_vh`
  结果；现聚合节点失败并转为非 0 退出码。
- `site-sync.sh` 回滚时清空目标失败不再宣称「已回滚」：原 `find ... -exec rm`
  的错误被 `|| true` 吞掉，随后复制备份并与残留文件混杂；现检测到清空失败即
  明确提示需手动恢复。
- `cron.api.php` 站点计划任务同步不再虚报成功：写 `cron_<vhost>.xml` 时 `fopen`
  失败（只读/权限）与 `fwrite` 短写原先都被忽略并返回 true，面板显示保存成功但
  任务永不生效；现校验写入字节数与 `fclose`，失败 setLastError 并返回 false。
- `cron.api.php` 删除计划任务失败会回读并报错：`delAll()` / `sync()` 不再忽略
  `unlink` 结果，`unixdel()` 也改为返回布尔值——残留 cron 文件会让已删除的任务
  继续执行，而面板此前甚至因返回 null 误报失败。
- `lib/mysql.sh` 重置 SQL 写失败不再让数据库持续停机：写入临时 `reset.sql` 失败时
  脚本处于 `set -e` 会直接退出，而常驻 `mysql8` 已被 stop；现捕获失败、清理临时目录
  并调用 `mysql_resume_resident` 拉回常驻容器。
- `lib/mysql.sh` 口令重置后常驻容器启动失败不再误报为口令问题：原实现忽略
  `mysql_resume_resident` 返回值，空等 120 秒后提示「口令仍无法连接」；现直接
  告警「容器未能启动，数据库当前不可用」。
- `backup.api.php` 远程上传失败不再被当作成功：`remotePush()` 返回值原先被丢弃，
  `backup_save_place=r` 时远程是唯一副本，推送失败仍打印 `success`；现计入失败数。
- `remotestorage.api.php` 远程备份 cron 校验 `fwrite` 写入字节数与 `fclose`：
  磁盘满导致短写时原实现仍报告安装成功，残缺 cron 行使远程备份永不执行。
- `backup.api.php` 站点备份失败不再被 `success` 掩盖：`backupWeb()` 返回 false
  时原来只跳过该站点，随后照常清理并打印 `success`，cron 日志看不出有站点没备份；
  现累计失败数并在收尾输出 `backup finished, N vh failed`。
- `restore.api.php` 恢复失败如实上报：`vhost resync` 重试结果原先被忽略、
  `restoreWeb()` 无返回值且失败仅 `continue`，调用方仍打印 `done`；现 resync
  重试仍失败、doc_root 缺失或解压失败都会计数，收尾输出
  `restore finished, N site(s) failed`。
- `kangle/entrypoint.sh` 重建 `vhs.db` 前检查备份结果：原 `cp` 未校验，磁盘满时
  `set -e` 直接把容器打成重启循环；备份失败时改为告警并跳过重建，优先保住站点/
  用户/证书数据。还原数据库失败也会明确告警，不再默认「已恢复」。
- `add_php.sh` 拒绝多余参数：`add_php.sh 8.2 --json` 之类参数原先被静默丢弃，
  调用方以为已生效且退出 0；现报错退出。
- `install.sh` 拒绝显式传入的未知 `--mode`：原先 `--mode=cdn-only` 之类笔误会被
  静默回落到 full，拉起 MySQL 与站点环境，与 CDN-only 意图完全相反，并写入
  `.install_mode` 误导后续升级选型；现显式值非法即中止（交互输入仍允许回落）。
- `mirror.sh` 拒绝未知 `--mirror` 值：`--mirror=aliyun` 之类笔误原先被静默当作
  官方源处理，用户以为已换源、实际仍走官方地址；现解析期报错退出。
- `auto-update.sh --remove-schedule` 在 `/etc` 只读时不再被 `set -e` 中断：
  原 `rm -f` 失败会直接中止脚本，「回读并告警」分支执行不到；同时回读
  timer 是否仍在运行，`disable --now` 未生效时不再报「已移除」。
- `lib/panel.sh` 写入凭据时权限位兜底：`fileperms()` 失败返回 `false`，
  `false & 0777 = 0` 会把 config.xml 改成 0000，kangle 重启后读不到配置；
  现权限位异常回落 0644（entrypoint 启动时再收紧 0600）。
- `platform_ctl.php` 拒绝未知选项：与 `cdn_ctl.php` 同款问题，`status --jsn` 之类
  拼写错误原先被静默略过、输出文本并退出 0，监控按 JSON 解析时才失败。
- `kangle/entrypoint.sh` 回读口令/私钥文件权限：`chmod 600` 失败（只读层或权限
  异常）时原实现 `|| true` 吞掉，config.xml / server.key / vhs.db 仍可被站点进程
  读取，日志里无任何告警；现回读后对非 600 的文件明确告警。
- `uninstall.sh` 回读自动更新 timer 是否仍在运行：`disable --now` 失败且
  `daemon-reload` 未生效时，内存中的 timer 仍会触发升级；原实现只检查单元文件
  是否残留，文件已删便认定「已移除定时任务」。
- `Makefile` `backup` 在没有任何可备份内容时以非 0 退出：原实现打印「未发现可
  备份内容」后仍返回 0，自动化会把「没生成备份」当成备份成功。
- `cdn_ctl.php` 拒绝未知选项：`status --jsn` 之类拼写错误原先被静默略过、输出
  文本并退出 0，监控按 JSON 解析时才失败却看不到原因。
- `dns.sh --restore` 回读 DNS 守护 timer 是否仍在运行：`disable --now` 未生效或
  `daemon-reload` 失败时，内存中的 timer 仍会每 5 分钟 `enforce`，把刚还原的
  `resolv.conf` 改回托管值；原实现只检查守护文件是否存在，仍打印「还原完成」。
- `lib/panel.sh` 在「弱口令仍被接受」时返回失败：原实现只 `warn` 一行仍返回 0，
  安装摘要于是把已验证失败的口令当作有效凭证；现该情形置 `rc=1`。
- `lib/panel.sh` 登录 cookie 临时文件改用 `${TMPDIR:-/tmp}`：原写死 `/tmp`，在
  `/tmp` 只读或非标准临时目录的环境下创建失败，与响应体文件口径不一致。
- `lib/bbr.sh` `--revert` 回读每个 `sysctl -w` 的恢复结果：原实现逐个 `|| true`
  吞掉失败，最后仍打印「BBR 配置已回滚」。当旧值不被当前内核接受时，参数实际
  未恢复，用户却被误导；现检测到恢复失败即告警并返回 1。
- `lib/bbr.sh` 写入 BBR 状态文件失败时告警：原忽略 `atomic_write` 返回值，状态
  写入失败后监控会一直读到陈旧状态（与 `security.sh` 的安全状态文件口径一致）。
- `ep.sh version` 拒绝多余参数：`version --json` 之类的调用原先被静默忽略、只
  输出文本并退出 0，自动化按 JSON 解析时才报错却无从定位；现与 `status` /
  `reconcile` 一样 fail-closed。
- `kangle/entrypoint.sh` 缺 `simplexml` 扩展时不再拒绝启动：原先把 php -r 的致命
  错误（扩展缺失）误判成「config.xml 不良构」而 `exit 1`，容器因此无限重启。
  现先探测扩展，缺失时告警并跳过校验，由 kangle 自行解析配置（与
  `healthcheck.sh` 口径一致）。
- `ep.sh status` 在无 `curl` 的精简主机上不再误报面板端口不可达：`http_code`
  没有 `/dev/tcp` 回退，缺 curl 时会得到 `000`，Python 侧据 `http_3312 == "000"`
  判 critical，对健康面板持续误告警。现无 curl 时用 `-` 表示「未探测」。
- `uninstall.sh --purge-images` 不再吞掉删除失败：外部基础镜像（mysql / php）的
  `docker rmi` 原先在管道子 shell 中执行并 `|| true`，即使全部失败也以 0 收尾、
  汇总无感知。现改为当前 shell 逐个删除并记录 `PURGE_IMG_FAIL`，失败时告警、
  汇总标注「部分删除失败」并将退出码置 1。
- `upgrade.sh` 清理 Smarty 编译缓存失败时不再虚报「已清理」：`find -delete` 在
  权限 / 只读下会失败，旧编译模板继续命中导致升级后页面仍是旧内容；现失败时
  明确告警并给出手动清理命令。
- `lib/common.sh` 独立补齐 `info()`：`install.sh` 等入口脚本会先自行定义
  `log/ok/warn/die` 再 source 本文件，使原日志块被整体跳过，`info` 未定义；
  `lib/panel.sh` 在「管理员口令含特殊字符」分支调用 `info` 时会报
  `info: command not found`。现将 `info` 拆出单独按需定义。
- `install.sh` 摘要不再把未落盘的密码当作有效凭证：`panel_persist_credentials`
  失败（config.xml 只读等）时，打印的密码只在当前容器进程内有效，重启后会回退为
  旧口令；现于摘要行明确标注「未能写入磁盘，重启后可能失效」。
- `dns.sh` 守护从 cron 迁移到 systemd timer 后回读旧 cron 删除结果：`/etc/cron.d`
  只读或文件带 `+i` 时 `rm` 会静默失败，残留 cron 会与 timer 同时执行（重复还原 /
  重复日志），原先仍打印「守护已启用」，现明确告警。
- `install.sh` 摘要在自动更新调度安装失败时不再虚报「已启用」：原先只要
  `AUTO_UPDATE=1` 就打印「已启用（每日 …）」，即使 systemd / cron 任务根本没装上，
  用户会以为每天自动更新，实际永远不会执行；现在按真实安装结果标注「未完成」。
- `install.sh` 失败退出时按「改写 .env 之前的有效模式」恢复 `.install_mode`：
  老部署没有标记文件时，`--mode=cdn` 安装中途失败会留下被覆盖的 `.env`，仅删除
  标记会让 `mode_detect` 回落到新模式，后续升级误用另一套编排（如 full 变 cdn
  而停掉 MySQL）。
- `ep.sh` 的 `status` / `reconcile` 拒绝未知参数（退出 2）：此前 `reconcile --dcn`
  这类笔误被静默忽略，CDN 同步没执行却仍返回成功，自动化误判为已同步。
- `auto-update.sh` 的 `--status` 在 systemd timer 存在却未运行时明确告警：
  原先只显示「systemd timer 未运行」而不告警，自动更新静默失效无人发现。
- `tools/php8-audit.sh` / `sql-audit.sh` / `exec-audit.sh` 的 CI 门禁补 fail-closed：
  - 未知 / 多余参数（如 `--strcit`）此前被静默当成报告模式并退出 0，现在报错退出 2；
  - `find` 遍历失败（目录不可读 / 权限异常）不再只扫到部分文件就打印「未发现高危项」，
    而是中止退出 2，避免把漏检伪装成通过；
  - `grep` 扫描出错（参数过长 / 文件不可读，退出码 >1）不再按 0 命中计数，改为中止，
    防止 `--strict` 在扫描不完整时静默放行。
- `lib/bbr.sh` 的 `--revert` 回读持久化文件删除结果：`/etc` 只读时 `rm` 失败，
  原先仍宣称「已回滚」，重启后 sysctl.d / modules-load.d 会把 BBR 重新启用。
- `tools/doctor.sh` 在缺少 `sha256sum` / `shasum` 时不再误报「备份校验失败」：
  这是工具缺失而非备份损坏，现在明确 WARN。
- `kangle/healthcheck.sh` 区分 simplexml 扩展缺失与 XML 损坏：原先缺扩展时
  php 致命中止会被判成「config.xml 非良构」，触发无意义的容器重启。
- `install.sh` 写 `.env` 失败即中止：原先 `atomic_write` 失败仍打印「.env 已生成」，
  随后 compose 因缺少 env_file 启动失败，用户却在摘要里看到安装完成与密码。
- `install.sh` 对显式 `--dns-set` 的结果如实上报：原先 dns.sh 失败只留一条 warn，
  摘要完全不提，用户以为 DNS 已按预设设置并锁定；现在摘要标注「未完成」。
- `make backup` 在容器停不下来时明确告知是热备份：此前静默继续，用户误以为
  拿到了 MySQL 一致性快照（与 upgrade.sh 的告警口径对齐）。
- `lib/panel.sh` 的 `genpass` 补尝试上限与 `openssl` 兜底：`/dev/urandom` 不可读时
  原先会无限循环，一键安装直接卡死且无输出；两者都不可用时 fail-closed。
- `uninstall.sh` 删除 systemd / cron 调度文件改为 `|| true` 兜底：`/etc` 只读时
  原先 `set -e` 直接中断卸载，后面的「回读并告警」分支根本执行不到。
- `uninstall.sh` 在 Docker 守护进程未运行时不再虚报「容器 / 网络已移除」：
  原先 down / network ls 全失败但退出码被吞，汇总仍显示已清理并返回 0。
- `lib/acme.sh` 续期任务注册回读容器 crontab：写入失败时原先仍打印「已就绪」，
  证书会在 90 天后静默过期；现在失败明确告警，`install.sh` 也不再被静默吞掉。
- `lib/mysql.sh` 恢复常驻容器按真实状态上报：`up -d` / `docker start` 失败时
  原先仍宣称「已恢复常驻容器」，数据库实际一直停机。
- `ep.sh status` 缺 Python 的文本降级补齐 MySQL 判据：全量模式下 MySQL 停止 /
  unhealthy 原先仍返回 0，监控在无 Python 主机上会把故障判成健康。
- `auto-update.sh` 切换 systemd 定时器时回读残留 cron：`/etc/cron.d` 只读导致 `rm`
  失败时，systemd timer 与 cron 会双跑，同一天升级两次；现在明确告警。
- `uninstall.sh --delete-data` 回读 `docker-compose.override.yml` / `.install_mode`
  删除结果：残留 override 会在重装时拉起旧 PHP 容器，残留模式标记会让重装模式串味。
- `mark_restart_docker` 写标记失败会告警：此前静默失败，install.sh 消费不到标记，
  daemon.json 改动永不生效；`dns.sh --no-restart` 也只在确有标记时宣称「待重启」。
- `dns.sh` ifcfg 全部失败时不再虚报：所有 ifcfg 清理/追加失败（只读、权限）时原先仍
  打印「已更新 0 个」，实际旧 DNS 仍生效；现在明确告警。
- `dns.sh` ifupdown / SUSE wicked 写入结果回读：内容未变化不再冒充「已写入」，
  `/etc/sysconfig/network/config` 写入失败会告警（此前无条件打印成功）。
- `mirror.sh --restore` 恢复用户原有 `registry-mirrors`：此前直接删键，把用户自己的
  私有加速站配置一并抹掉；现在优先用首次修改前的 daemon.json 备份恢复原值。
- `install.sh` 口令持久化失败不再静默：`panel_persist_credentials` 失败时原先被
  `|| true` 吞掉，摘要仍打印本次密码，而重启后口令会回退为 config.xml 旧值；现在明确告警。
- `install.sh` 摘要如实反映 acme.sh：安装失败（网络 / sha256 校验）时原先仍输出
  「acme.sh 已集成」，现在显示「未安装（需手动补装）」。
- 容器入口按可执行文件判定 acme.sh 是否已装：安装中途失败会留下 `/root/.acme.sh`
  目录但无二进制，旧写法只看目录存在便永不重装，续期脚本每天只能打印 not found。
- 入口脚本按实际结果报告口令注入：`inject_secret` 失败（配置无 admin/passwd 字段、
  写入失败）时原实现仍打印「admin password injected」，用户按新口令登录失败却无告警；
  现在明确提示「NOT injected，将继续用旧口令启动」。
- 入口脚本 sed 兜底转义补 `#`：分隔符是 `#`，口令含 `#` 时整条 sed 失效并静默保留旧口令。
- 入口脚本停止 / FTP 清理改用 `/proc` 扫描的 `kill_comm`：镜像不保证有 `pkill`
  （procps 可能被精简），原先停止时可能无法给 kangle 发 TERM。
- acme 证书部署改为「成对替换」：此前证书与私钥逐个 `rename`，第二次失败会留下
  「新私钥 + 旧证书」，TLS 握手直接失败直到下一次续期；现在先备份旧文件，任一步
  失败立即恢复原证书对。
- acme 证书部署不再产生重复 443 端口：站点端口原本含普通 `443` 时会追加成
  `80,443,443s`，kangle 可能绑定失败或只认明文监听；现在原地升级为 `443s`。
- `security.sh --bbr` 在「内核不支持 / OpenVZ / 只读 sysctl」时按跳过返回 0，
  与 `--apply` 同口径；此前恒非 0，CI 与编排会把预期跳过误判成失败。
- `site-sync.sh` 拒绝以项目根目录作为发布源：配置失误（如 `SITE_SYNC_SOURCE=.`）时
  会把 `.env`（含数据库口令）、`backups/`、`data/` 一并发布到站点根，等于把服务器
  凭据暴露到公网。
- `ep.sh reconcile` 增加 `upgrade.lock` 探测：此前只锁 `platform.lock`，升级/自动更新
  重建容器期间仍会 `docker exec` 做健康检查，把「升级中」误报为面板故障。
- DNS 守护脚本在 `/etc` 不可写（只读 / 空间不足）时记录「还原失败」：原先 `mktemp`
  失败直接静默退出，日志只有「DNS 已变更」，运维无法判断自愈是否生效。
- `dns.sh --test` 在缺少 dig / nslookup 时不再返回失败：原先 `ok=0` 直接判定失败，
  最小化系统上的监控轮询会一直误报「DNS 不可用」；现在与 `--doctor` 同口径，工具缺失
  视为跳过并返回 0。
- `dns.sh --set` 与 `daemon_json_set` 在 `/etc/docker/daemon.json` 备份失败时 fail-closed：
  原实现忽略 `cp` 失败继续改写，而 `--restore` 只删除 `dns` 键，用户原有的自定义 DNS
  配置再也拿不回来；现在备份失败即中止写入。
- `security.sh --apply` 状态文件区分 BBR「失败」与「内核不支持」：支持 BBR 但
  sysctl / 持久化写入失败的场景原先记为 `BBR=skipped`，巡检/监控看不到真实失败。
- `uninstall.sh` 回读项目网络删除结果：原实现只 `inspect` 字面量 `kangle_net`，
  克隆目录改名后实际网络是 `<前缀>_kangle_net`，删除失败也会报「容器与项目网络已移除」；
  现在列出全部匹配网络并回读，残留时给出具体名称与手动命令。
- `uninstall.sh` 回读自动更新调度删除结果：`/etc/systemd` 只读或权限异常导致 timer /
  cron 残留时，卸载后仍会拉代码、尝试重建容器，而用户已看到「已移除自动更新定时任务」；
  现在明确告警。
- `uninstall.sh --purge-docker` 未卸载干净时以非 0 退出：Docker 命令仍存在时汇总虽显示
  「未完全卸载」，但退出码仍是 0，自动化会误判已清理干净。
- `renew_ssl.sh` 续期 / 部署失败以非 0 退出：原先只打印 WARN，随后仍以 apply 脚本的 0
  退出，cron 侧看不到失败，证书可能在无人察觉的情况下过期；现在 acme 失败或
  证书部署脚本缺失/失败均返回 1。
- `cdn_ctl.php autosync on|off` 回读持久化状态：原先只看 `install_cron` 返回值，
  setting 未落盘（DB 写失败）时仍报成功，容器重启后开关回到原值、每天静默少一次同步。
- `ep.sh status --json` 将 MySQL「running 但 healthcheck unhealthy」计入 critical：
  反复重启 / 初始化失败时容器状态仍是 running，只看 `State.Status` 会把「面板连不上库」
  判成健康；现在与停机同样返回退出码 1。
- `add_php.sh` 重建 override 后会一并 `up -d` 所有历史 fpm 版本：原先只启动新版本，
  旧容器仍沿用旧挂载 / 旧容器名，面板「PHP扩展开关」对旧版本静默失效（文件已改、
  容器未重建）；现在按 ext 目录收集全部服务并逐个检查镜像后统一收敛。
- `add_php.sh` 回读 fpm 9000 就绪后再报「已接入」：`compose up -d` 返回 0 只代表
  容器已创建，fpm 崩溃重启 / 镜像构建失败同样返回 0；现在 20×2s 内不可达即输出
  `docker logs` 尾部并以 1 退出，避免用户切到该版本只得到 502。
- `add_php.sh` 重启 kangle 失败时不再打印「已接入」：HUP 失败后的兜底 `docker restart`
  原先忽略返回值，新 ext 配置实际未加载却提示完成；现在失败明确报错并返回 1。
- acme 证书续期部署改为「先写临时文件 + rename」：原实现先 unlink 旧 `ssl.crt` /
  `ssl.key` 再写入，磁盘满 / 目录只读时会把站点证书或私钥直接删掉，HTTPS 立刻中断
  且旧文件不可恢复；现在写入/替换任一步失败都保留原证书。
- acme 续期部署回读 kangle 重载结果：`sync_all_vhost.sh` 失败时原先仍以 0 退出，
  cron 日志看似正常，实际新证书未加载、站点继续使用旧证书；现在输出失败尾部并以 1 退出。
- `dns.sh --restore` 回读 DNS 守护文件删除结果：`/etc` 只读或权限异常导致
  `GUARD_BIN` / cron / timer 残留时，原先仍打印「还原完成」，残留调度会把刚还原的
  resolv.conf 再次改回托管值；现在明确告警并返回非 0。
- `lib/compose.sh` 在 CDN 模式下缺少 `docker-compose.cdn.yml` 时不再静默回落到全量
  编排：原逻辑会拉起 MySQL / php-fpm，而调用方仍按 cdn 跳过 MySQL 口令初始化，双口径
  错位；现在直接失败并提示 `git checkout -- docker-compose.cdn.yml`。
- `dns.sh` 守护脚本同时比对 `search`/`domain`：DHCP 重写 resolv.conf 时可能保留
  nameserver 却清掉内网搜索域，原先只比对 nameserver 会静默放过，短域名解析失效。
- `auto-update.sh` 升级失败后按 HEAD 判定回滚结果：原先无条件写「已回滚」，回滚失败
  （git reset / 容器重建异常）时状态文件与告警会说服务仍是旧版本可用；现在 HEAD 与
  升级前不一致时明确提示「自动回滚可能未完成」并给出排查命令。
- `security.sh --check --json` 退出码与文本体检统一：文档承诺「体检发现 SSH 风险
  返回 1」，但 JSON 分支恒返回 0，监控轮询 `--json` 时永远不会告警；现在 SSH 密码
  登录 / root 密码登录命中时同样返回 1（`ep.sh status` 的调用已 `|| true`，不受影响）。
- `dns.sh` NetworkManager 分支不再虚报「已更新」：`nmcli con mod` 全部失败或没有
  活动连接时 `nm_count=0`，原先仍打印「已更新 0 个活动连接」；现在明确告警，提示
  resolv.conf 可能被 NM 下次重载覆盖。
- `dns.sh` ifcfg 分支清理旧 DNS 失败时跳过该文件：原先 `sed -i` 失败被忽略后继续追加，
  留下重复 DNS 条目且可能仍采用旧服务器，却计入「已更新 N 个」。
- `mirror.sh` 备份失败即中止换源：deb 系 `sources.list` / rhel 系仓库目录备份失败
  （磁盘满 / 权限 / STATE_DIR 不可写）时过去仍继续追加源、注释 mirrorlist，之后
  `apt` / `makecache` 失败或用户执行 `--restore` 都无原始内容可还原；现在先备份
  成功再改动，失败直接返回非 0。
- `dns.sh --restore` 回读修改记录删除结果：`dns.state` 删不掉（只读 / 权限）时仍
  报「还原完成」，随后 `ep.sh reconcile` 的 `--ensure-guard` 会按残留记录重建守护，
  把 resolv.conf 再次改回托管服务器；现在明确告警并返回非 0。
- `uninstall.sh` 回读项目网络删除结果：网络仍被其它容器占用导致 `docker network rm`
  失败时，过去在清理前就打印「容器与项目网络已移除」；现在清理后再检查 `kangle_net`。
- `upgrade.sh` 回滚时区分「代码回退失败」与「容器重建失败」：`restore_service`
  在 `git reset` 成功但 `compose up` 失败时只 `warn` 并返回 0，调用方继续打印
  「已回滚到旧版本」，实际站点 / 面板都不可用；现在分别返回 1 / 2 并给出对应的
  手动恢复命令。
- `uninstall.sh` 回读本地构建镜像删除结果：`docker rmi` 失败被管道 `|| true` 吞掉，
  仍打印「本地构建镜像已删除」，汇总也固定显示「已删除」；现在逐项告警并在汇总中
  标明「部分删除失败」。
- `ep.sh autoupdate on|off` 改为先写 `.env` 再改系统调度：此前先移除定时任务后写
  `.env`，若 `.env` 写失败，下一次 `reconcile` 会把调度按旧值装回（关闭后又自动
  开启）；现在 `AUTO_UPDATE` 是唯一收敛依据，调度与开关不再相互打脸。
- `mirror.sh` 换源失败时以非 0 退出：`apply_deb` / `apply_rhel` 失败过去只 `warn`，
  脚本仍打印「mirror.sh 完成」并返回 0，`install.sh` 与一键脚本据此认为系统源已修好，
  实际 EOL 源仍是旧的（或已回滚）；现在记录失败并按结果退出。
- `mirror.sh --restore` 部分条目还原失败也返回非 0：此前只要成功一项就退出 0，
  残留的镜像源 / 未恢复的 deb822 源被当成「已完整还原」。
- `security.sh --apply` 将「内核支持但 BBR 写入失败」计入失败项：`bbr_optimize`
  因 sysctl / 持久化写入失败返回 1 时过去只告警并以 0 收尾，一键加固被误报全部成功；
  内核不支持等预期跳过仍不计失败。安全状态文件写入失败也会显式告警。
- `dns.sh --unlock` 在缺少 `chattr`/`lsattr`（e2fsprogs）时拒绝执行：`is_locked` 缺
  `lsattr` 恒返回「未锁定」，历史实现会打印「已解锁」而文件实际仍带 `+i`，之后
  网络管理器重写 resolv.conf 全部失败且无从排查；现在明确告警并以非 0 退出。
- `dns.sh` 验证失败自动回滚时回读 `restore_manifest`：复制失败（磁盘满 / 只读）仍
  打印「已回滚到修改前状态」，用户以为配置已还原；现在区分「回滚未完成」，给出备份
  目录与手动还原命令。
- `dns.sh` 托管记录写入失败即中止：`dns.state` 写不进去（磁盘满 / 只读）时仍继续改写并
  锁定 resolv.conf，随后 `--ensure-guard` 报「未找到托管记录」跳过自愈、`--restore`
  也没有还原依据，DNS 被改却无从恢复。
- `data/kangle/bin/renew_ssl.sh` 为 `acme.sh --cron` 的失败留痕：此前输出直接丢弃，
  证书续期失败（DNS 校验 / 限流 / 网络）在日志里无迹可查，只能等证书过期；现在失败时
  打印尾部输出，正常时保持安静。
- `add_php.sh` 重载 kangle 改为扫 `/proc` 取 pid：镜像不保证有 pgrep 或
  `/var/run/kangle.pid`，取不到就整体 `docker restart`，接入一个 PHP 版本即中断所有站点。
- `make backup` 在无 `sha256sum` 时回退 `shasum -a 256`：macOS 等未装 coreutils 的
  宿主不会生成 `.sha256`，备份校验静默缺失；现在两种工具任一可用即生成校验文件。
- `upgrade.sh` 回滚回读 `git reset --hard` 结果：reset 失败（index.lock 残留 / .git 只读）
  时仍宣称「已回滚到旧版本」，实际代码停在新版本而容器已按新代码重建；现在明确
  报告「自动回滚未完成」并给出可复制的手动命令。
- `uninstall.sh --delete-data` 删除后回读：`rm -rf` 失败（只读挂载 / 权限）仍打印
  「数据已删除，不可恢复」，残留目录可能含敏感数据；现在汇总为「删除未完成」并以
  非 0 退出，删除 Docker 被取消时也不再误报「已卸载」。
- `lib/panel.sh` 口令软重载改用 `/proc` 扫描取 kangle pid（不再依赖 pgrep）：精简
  镜像缺 procps 时 SIGHUP 永远失败，新口令要等重启才生效，而安装摘要已提示「已生效」。
- `ep.sh status` 区分 Docker 守护进程停机与容器缺失：此前 inspect 失败一律报
  `absent`，监控会把「Docker 没起来」当成「面板从未安装」，同时堆出「kangle 未运行 /
  端口不可达」，误导排查方向；现在单独上报 `docker-down` 并点明根因。
- `auto-update.sh` 持有 `upgrade.lock` 直至升级结束：此前探测后立即关闭 fd，flock
  随之释放，cron 与手动自动更新可能同时通过检测，随后 `upgrade.sh` 自身加锁失败，
  被误计为一次升级失败，最终耗尽 `MAX_FAILED_RETRIES` 后停止更新。
- `upgrade.sh` 支持 `UPGRADE_LOCK_HELD=1`：外层已持锁时跳过重复加锁，避免自锁。
- `ep.sh status` 无 Python 的文本降级模式按 critical 返回非 0：此前恒定返回 0，
  精简主机上的编排/监控永远收到「健康」。
- `lib/dns.sh` 守护还原回读 `mv` 结果：`chattr` 缺失但 resolv.conf 已被 `+i` 锁定时
  原子替换会失败，历史实现无论成败都记「已还原」，自动修复实际未生效且无人察觉。
- `dns.sh` cron 分支先确认 cron 守护再写 `/etc/cron.d`：此前面包目录存在就落盘，
  没有 cron 时留下永不执行的配置文件，运维会误以为守护已配置。
- `lib/bbr.sh` 无优化记录时回滚不再报「已回滚」：重复执行 `--bbr --revert` 会给出
  与实际不符的成功提示，现明确说明「仅移除持久化配置，内核参数未改动」。
- `mirror.sh` 支持 deb822 源并保证可回滚：Debian 12 / Ubuntu 24.04 默认没有
  `/etc/apt/sources.list`，只追加新文件会让旧（EOL）官方源继续生效，`apt-get update`
  仍失败并回滚，系统永远修不好；现在备份后临时停用 `*.sources`，成功保持停用、
  失败与 `--restore` 时恢复。
- `mirror.sh` Debian 代号回退 `VERSION_CODENAME` 并在为空时中止换源：最小化 Debian
  没有 `lsb_release`，原实现会写出没有 suite 的 `deb ... / main` 坏源。
- `mirror.sh` 安全源套件名兼容 Debian 11+：`<codename>-security` 优先、旧版
  `<codename>/updates` 兜底，避免 EOL 后安全更新源被整体省略。
- `lib/common.sh` `daemon_json_get` 改用 `io.open`：python2 的内置 `open` 不支持
  `encoding` 关键字，异常被 `except` 吞掉 → CentOS 7（仅 python2）上读取 daemon.json
  永远返回空，调用方会误判键不存在。
- `auto-update.sh --remove-schedule` 删除后回读确认：`rm -f` 在只读挂载 / 权限异常时
  失败仍打印「已移除」，`ep.sh autoupdate off` 据此把 `.env` 写成关闭，实际每天仍在跑。
- `kangle/entrypoint.sh` `mark_geo` 注入失败回落到 BEGIN 表头：老配置写成自闭合
  `<mark_replace_ip .../>` 时 sed 无法匹配，此前只告警，地区封禁永远不生效。
- `dns.sh` cloud-init 固化只在真正写入时提示：内容未变化（`write_if_changed` 返回 1）
  不再打印「已固化」，避免每次 `--set` 都给出并不存在的动作。
- `lib/os.sh` Debian 代号回退 `VERSION_CODENAME`：最小化 Debian 的 os-release 没有
  `UBUNTU_CODENAME`，也未安装 `lsb_release`（需先装包才能有），原实现直接 `die`，
  一键安装在最常见的 Debian 12 精简镜像上无法开始；现在优先读发行版自带代号。
- `lib/os.sh` 重跑安装时先删除旧 Docker keyring：`gpg --dearmor -o` 对已存在文件会
  等待覆盖确认并读到 EOF 失败，`pipefail` 让整条管道判失败，安装退化成发行版仓库的
  旧版 Docker；现在幂等覆盖。
- `tools/doctor.sh` 面板错误计数只保留纯数字：`grep -c` 无匹配时打印 0 但退出码为 1，
  `|| echo 0` 会拼成 "0\n0"，正则校验失败后静默当作「无 fatal」，计数失去意义。
- `lib/mysql.sh` 口令重置实例复用本项目镜像：`mysql` 服务是本地构建的
  `<项目>-mysql`（`FROM mysql:8.0`），硬编码 `mysql:8` 在离线/精简主机上不存在，
  重置容器起不来、口令永远无法修复。重置 SQL 同时改为容器内 mysql 用户可读
  （目录 711 + 文件 644）：此前 0600 的 root 文件 mysqld 读不到，`--init-file` 被拒绝。
- `kangle/entrypoint.sh` 主循环同时看护 `crond` 与 `memcached`：两者不是容器
  PID 1，崩溃后容器不会重启，定时任务（备份/同步/证书续期）与面板会话会静默失效；
  现每 10 秒探测并在退出后自动拉起（用 `/proc` 扫描，不依赖 procps）。
- `lib/security.sh` ufw 逐端口放行失败不再虚报成功：此前单条 `ufw allow` 失败被
  `|| true` 吞掉，只要 ufw 能启用就打印「已放行」，面板或 SSH 实际仍被挡。
- `make backup` 恢复服务后校验真正运行：此前 `up -d` 返回 0 即报成功，
  容器起来后立刻崩溃（数据损坏 / 端口冲突）时，用户看到「备份完成」却已是服务中断。
  现在轮询容器状态，未恢复则明确失败并提示排查命令。
- `uninstall.sh` 在容器未停止时 fail-closed：`down` 失败被 `|| true` 吞掉后仍打印
  「容器与项目网络已移除」，随后可能删除容器正在挂载的 `./data`；现在检测到
  本项目容器仍在运行即中止卸载。
- `site-sync.sh` 无 `flock` 时退回 `mkdir` 原子锁：精简系统上自动化与手动发布
  会交替清空 / 复制同一站点目录，可能产出缺文件或新旧混杂的站点；锁超过 2 小时
  视为崩溃残留并自动清理。
- `site-sync.sh` 无 `rsync` 的兜底分支不再清空站点 `.git`：历史实现清空目标后
  还执行 `rm -rf "$TARGET_DIR/.git"`，与 `rsync --exclude='.git/'` 的保护行为
  不一致，未装 rsync 的机器上 git 部署的站点会丢版本库。现在两个分支一致保留。
- `upgrade.sh` / `tools/doctor.sh` 统计数据体积时对 `du` 失败容错：`du` 输出为空
  直接参与算术会让升级（`set -e`）以 `syntax error in expression` 中止、
  让只读巡检输出莫名报错；现按 0 处理。
- `dns.sh --restore` 清理 `daemon.json` 中的 DNS 失败时明确告警：此前静默忽略，
  宿主 DNS 已还原但之后新建的容器仍继承旧 DNS 服务器。
- `mirror.sh --restore` 复用 `restore_latest` 安全原语：原本地实现先 `rm -rf`
  `/etc/yum.repos.d` 等路径再 `mv`，失败会直接丢掉系统源目录；现在目录改名替换、
  失败回滚旧目录。
- `mirror.sh` RHEL 换源先确认归档源可用再禁用 `mirrorlist`：原实现无条件注释掉
  所有 mirrorlist，若随后找不到可用归档源就返回失败，系统变成「无任何 yum 源」。
- `mirror.sh` 在 deb822 系统（Debian 12 / Ubuntu 24.04 原本无 `sources.list`）
  换源失败时删除本次新建的 `sources.list`，避免把已验证失败的源永久留下。
- `lib/common.sh restore_latest` 还原目录时不再「先删后建」：原实现 `rm -rf`
  成功但 `mv` 失败（权限/磁盘）会丢掉原目录；现在先把旧目录改名挪走，
  新目录落位失败时回滚旧目录。文件/软链走原子 `mv -f`。
- Docker 重启失败后恢复重启标记：原实现先删标记再重启，失败时 `daemon.json`
  改动既未生效、标记也没了，后续自动化不会重试。
- `add_php.sh` 原子写入 `ext/tpl_phpXX/config.xml`：中断或磁盘满不再留下
  半截 XML 导致 kangle 重载/重启失败。
- `dns.sh --restore` 逐文件还原失败时不再假成功：此前复制失败被 `|| true`
  吞掉，仍删除修改记录并打印「还原完成」，用户既没还原成功也失去重试依据；
  现在 fail-closed 并保留 `dns.state` 与备份目录。单文件还原改为「临时文件 + rename」，
  避免先删除原文件后复制失败导致配置直接丢失。
- `uninstall.sh --purge-images` 只删除本项目编排引用的 `mysql:` / `php:` 基础镜像，
  不再按通配符删除同机其它项目正在使用的镜像。
- `tools/doctor.sh` 从 `.env` 回落识别安装模式时同时去除单引号，`KANGLE_MODE='cdn'`
  不再被误判为全量模式（进而误报 mysql8 容器不存在）。
- `dns.sh --set` 在 `chattr` 不可用（overlayfs / tmpfs / 容器）且守护脚本或
  systemd/cron 调度都装不上时，原先仍打印「已生效并锁定」并返回 0，实际
  `/etc/resolv.conf` 无人看守；现在计为验证失败并回滚，成功提示也按是否真锁定区分。
- `Makefile backup` 识别 CDN 模式时只匹配无引号、小写的 `KANGLE_MODE=cdn`，
  `.env` 写成 `KANGLE_MODE="CDN"` 会被当成全量模式，`docker compose up -d` 会意外
  拉起 MySQL；改用 `dotenv_get` 读取（去引号、转小写）。
- `install.sh` 复用旧 `.env` 时未把 `KANGLE_MODE` 转小写，`KANGLE_MODE=CDN` 会在
  模式校验处误报非法，导致一键安装 / 升级收敛中断；现与其他入口口径一致。
- `auto-update.sh` 回退到 cron 时清理残留的 systemd 单元：此前在 `timer` 已装但
  当前 systemd 未运行的环境里只写 cron，systemd 恢复后 timer 与 cron 会按两个
  时间各跑一次，同一提交被重复升级。
- `dns.sh` 的 systemd timer 启用失败回退 cron 时，先 disable 并删除 timer 单元，
  避免 systemd 恢复后守护被 timer 与 cron 双重触发。
- `kangle/entrypoint.sh` 注入 `mark_geo` 后回读配置确认：配置写成自闭合
  `<mark_replace_ip .../>` 时 sed 不匹配但仍返回 0，原先会打印「已注入」而地区
  封禁实际从未生效；同时 acme.sh 校验失败分支补清临时工作目录。
- `site-sync.sh` 无 `rsync` 时用 `diff -qr` 比较差异，原先把退出码 2（权限不足 /
  目录消失）也用 `|| true` 吞掉，误判为「已是最新」：`--check` 永远报最新，
  `sync` 直接跳过发布（静默不更新）。现在只把 0/1（无差异/有差异）视为成功。
- `site-sync.sh` 无 `rsync` 回退路径在暂存 `.well-known` 失败时仍会清空目标目录，
  丢失 ACME HTTP 校验文件；现在暂存失败立即中止（目标未改动），回写失败则按发布
  失败回滚。
- `auto-update.sh` / `install.sh` 接受 `4:30` 这类单数字小时，并统一补零为
  `HH:MM`：`.env` 手动写 `4:30` 时原先每次安装 / reconcile 都报时间格式非法、
  自动更新调度装不上。
- `ep.sh` 的 `reconcile.status` 改为原子写入：监控与 `ep.sh status --json` 并发
  读取时可能读到半截内容，把收敛失败误解析成正常。
- `upgrade.sh` 备份补上 `.install_mode`：此前升级备份不含模式标记，用该备份手工
  恢复 CDN-only 部署时会回落全量模式，升级意外拉起 MySQL；与 `make backup` /
  `uninstall.sh` 口径统一。
- `lib/compose.sh` 的 `wait_port` 在缺少 `curl` 时回退 bash 内建 `/dev/tcp`：
  原先每个端口空等满 120 秒后判失败，升级会因此触发不必要的回滚。
- `upgrade.sh` 区分「Docker 未安装」与「已安装但守护进程未运行」，后者给出
  `systemctl start docker` 的明确指引，避免误判为重装。
- `make backup` 在 `docker compose down` 失败且容器仍在运行时，原先仍继续打包，
  产出被标为「已校验」的不一致快照。现在检测到容器未停即放弃备份并恢复服务。
- `ep.sh reconcile` 在非 root 下仍调用自动更新调度安装，必然失败并计入 failed，
  使只读巡检恒定返回失败；现与 DNS 守护步骤一致，明确跳过且不计失败。
- 安装模式识别改为大小写不敏感（`lib/common.sh` / `tools/doctor.sh` / `Makefile`）：
  手工或 Windows 编辑留下的 `CDN` 原样比较会回落 `full`，升级时错误拉起 MySQL；
  三处口径已统一为转小写后再判断。
- `uninstall.sh --purge-docker` 覆盖发行版仓库安装的 Docker：`install.sh` 在官方源
  不可用时会回退安装 `docker.io` / `docker`，原卸载命令只删 `docker-ce*`，结果
  「提示已卸载但 Docker 还在」；现在一并删除并回读 `command -v docker` 给出真实结论。
- `mirror.sh` 不再为 deb / suse 家族写入 `DOCKER_REPO` / `DOCKER_RELEASEVER`：
  Debian/Ubuntu 上会持久化 `repo=centos releasever=24` 这类无效组合到 `mirror.env`，
  后续排查 Docker 源问题时造成误导；rhel 家族行为不变。
- `lib/os.sh` Docker 官方 apt 仓库适配 Ubuntu/Debian 衍生版：原先直接用
  `ID`（linuxmint / raspbian / kali / deepin 等）拼 `download.docker.com/linux/<id>`
  必然 404，且 Mint 的 `lsb_release -cs` 返回自身代号也不被上游仓库接受；
  现在映射到 ubuntu/debian 上游仓库并优先使用 `UBUNTU_CODENAME`。
- `install.sh` 安装失败时恢复 `.install_mode`：模式标记在编排启动前就写入，原先
  full 模式装到一半失败会留下 `cdn` 标记，之后 `upgrade.sh` / `uninstall.sh` 会
  按 CDN 编排操作，可能意外停掉 MySQL；现在失败退出自动恢复原值。
- `install.sh` 非交互模式不再静默覆盖 `--easypanel-pass`：该口令与 kangle 共用，
  原先只有交互模式提示，自动化部署会以为自定义口令已生效。
- `install.sh` 安装期就按 `add_php.sh` 的两位标识规则校验额外 PHP 版本：
  `8.10` / `10.0` 原先会被接受，装到中途才因 `add_php.sh` 拒绝而失败。
- `lib/security.sh` 防火墙放行不再虚报成功：`firewalld` / `ufw` 命令失败原先被
  `|| true` 吞掉并照样打印「已放行 / 已启用」，一旦 SSH 或面板端口没放行就会被锁在
  外面；现在逐项校验，失败明确告警并计为失败项。
- `uninstall.sh` 兜底清理残留网络时匹配任意项目前缀：原正则只认 `kangle` /
  `easypanel` 前缀，仓库目录改名（compose 项目名随之变化）后 `*_kangle_net`
  会残留，重装时可能复用旧网络导致容器互通异常。
- `install.sh` 生成的 `.env` 补写 `EP_SESSION_IDLE=7200`：模板 `.env.example` 里有
  该键、面板 PHP 也以 7200 为默认，但安装从不写入，导致全新安装后 `upgrade.sh` /
  `doctor` 每次都提示「缺少 .env 变量: EP_SESSION_IDLE」，属于永久性误报。
- `mirror.sh --check` 不再在 Debian / Ubuntu 上打印 centos 路径推导：原先固定套用
  RHEL 的 `centos/$releasever` 校验，Ubuntu 24.04 会显示「repo=centos releasever=24 /
  不可用（需修正映射）」的假故障；deb 系改用官方仓库说明。
- `add_php.sh` 替换 `docker-compose.override.yml` 前先用 compose 解析校验：
  生成异常时原先会直接覆盖，写坏后 `up -d` 失败、已接入的 PHP 版本一起下线；
  现在校验失败保留原配置并明确报错。
- `lib/os.sh` `ensure_docker` 在 `SKIP_DOCKER_INSTALL=1` 时校验 docker 是否真实存在：
  原实现无条件返回成功，完全没有 Docker 的机器会一路跑到 compose 阶段才报错；
  现在缺命令直接失败并说明原因，守护进程未启动则明确告警。
- `tools/doctor.sh` 先判定 docker daemon：daemon 停机时原先会把 kangle/mysql
  误报成「容器不存在」，现在明确提示先启动 Docker，并跳过容器 / 面板检查。
- `tools/doctor.sh` 把 `add_php.sh` 生成的额外 PHP 容器（`phpfpm-phpXX`）纳入容器
  巡检：此前只查 kangle / mysql8，额外 PHP 版本挂掉时体检仍然全绿，实际部分站点 502。
- `make backup` 识别安装模式时去掉换行：`.install_mode` 带末尾换行，原判断
  `cat` 结果等于 `cdn` 永远不成立，CDN 部署会误用全量编排 `down`/`up`；
  同时把 `.install_mode` 纳入备份目标，恢复后模式不再丢失。
- `install.sh` 在 stdin 非终端时给 `dns.sh` 传 `--yes`：`curl | bash` / CI 下
  内网 DNS 二次确认读不到输入会按「否」静默取消，出现「装了但 DNS 没改」却报成功。
- `dns.sh --restore` 还原配置文件后重启 `systemd-resolved`：此前只回写文件，
  运行中的解析器仍持有被锁定的旧上游，表现为「提示还原完成但 DNS 没变」；
  resolved 重启失败时明确告警。
- `ep.sh autoupdate on/off` 先落实系统调度、再写 `.env`：原先先改 `.env` 再装卸
  timer/cron，在非 root 或缺 cron 的系统上安装失败后会留下「显示已开启但没任务」
  /「显示已关闭但仍在跑」的不一致状态。
- `lib/common.sh` 修复 `daemon.json` 合并的 python 回退路径：python2（CentOS 7）
  的内置 `open` 不支持 `encoding` 参数，抛异常后被当成「空配置」并整文件覆盖，
  用户原有的 `data-root` / `insecure-registries` 会被抹掉；现在改用 `io.open`，
  且 JSON 语法错误一律 fail-closed、保留原文件权限（0600 不再被改成 0644）。
- `lib/common.sh` `is_ipv4` 四个字节统一拒绝前导零，并按十进制（`10#`）比较，
  避免 `017` 被当作八进制 15 导致私网网段误判。
- `auto-update.sh --status` 区分「cron 文件存在」与「cron 守护进程可用」：
  最小化系统无 cron/crond 时不再显示成「已计划」，与安装时的校验口径一致。
- `install.sh` 显式拒绝无效组合：`--dns-servers` 只在 `--dns-set=custom` 时有语义，
  原实现会静默忽略，装完发现 DNS 没变；现在直接报错说明原因。
- `lib/acme.sh` 不再与 `renew_ssl.sh` 重复续期：entrypoint 已写入每日 `renew_ssl.sh`
  任务（内部调用 `acme.sh --cron`），而注册逻辑只 grep `acme.sh`，会再插一条 03:00
  任务，同一分钟重复请求 CA；现在识别 `renew_ssl.sh` 后跳过。
- `tools/doctor.sh` 在缺少 `curl` 时明确跳过端口探活：原实现每个端口都 curl 失败，
  输出 4 条「端口无响应」误导性告警。
- `install.sh` 一键自举收紧仓库识别：原先只要当前目录同时有 `docker-compose.yml`
  与 `install.sh` 就认定「已在本仓库」，在任意其它项目目录运行官网一键命令时会直接
  `exec ./install.sh` 执行那个项目的安装脚本；现在要求本仓库特有的
  `docker-compose.cdn.yml` + `ep.sh` 组合（或 origin 指向本仓库）。
- `mysql/init/01-init.sh` 不再回落到弱口令 `kangle`：`MYSQL_ROOT_PASSWORD` 缺失时
  显式失败；SQL 转义补上反斜杠处理，避免自定义口令中的 `\` 破坏字面量。
- `make backup` 按 `BACKUP_KEEP` 轮转 `manual-backup-*`：原先手动备份只增不减，
  长期定时执行会把磁盘占满，进而导致升级前备份失败。
- `lib/bbr.sh` 回滚补全：优化时会写 `tcp_mtu_probing` / `tcp_slow_start_after_idle` /
  `tcp_notsent_lowat`，但 `--revert` 从未记录与恢复它们，回滚后仍残留优化值却提示
  「已回滚」；现在首次优化前一并保存，回滚时按数值恢复。
- `auto-update.sh --install-schedule` 在 cron 分支校验守护进程：写入 `/etc/cron.d`
  后若系统没有 `cron` / `crond`，原实现仍报「已安装」，实际任务永不执行；现在返回
  失败并明确提示，install.sh / reconcile 会将其计入告警。
- `ep.sh status` 在 kangle 容器未运行时跳过 4 次端口探测（每次最长 3 秒），
  避免停机状态下监控按 10s 超时抓取 status 一直超时；端口值仍统一为 000。
- `mirror.sh --restore` 不再虚报成功：`daemon_json_del` 对「键不存在」也返回 0，
  原实现据此把 ok_any 置 1，即使没有任何备份也打印「已还原」退出 0；现在只有
  真实存在备份且还原成功才算成功，存在备份却还原失败时返回 1 并保留备份目录。
  `--restore` 同时要求 root（会改写 `/etc/apt`、`/etc/yum.repos.d`），与 `--set` 一致。
- `uninstall.sh` 无条件清理自动更新调度：原先仅当 `auto-update.sh` 缺失时才兜底删除
  systemd timer / cron，脚本存在但执行失败（仓库损坏、非 root）时调度会残留，
  卸载后仍每天拉代码并尝试重建容器。
- `install.sh` 的 `--site-sync-source` 支持绝对路径：预检原来固定拼 `$PROJECT_DIR/`，
  传入项目内的绝对路径会被误判为缺少 `index.html` 而中止安装。
- `upgrade.sh` 的 `confirm()` 在非交互 stdin（CI / `</dev/null`）下不再崩溃：原实现
  `local ans` 未初始化且 `read` 失败未兜底，`set -u` 会直接报 `ans: unbound variable`，
  现在按「否」处理并正常给出取消提示。
- `site-sync.sh` / `auto-update.sh` 的 `STATE_DIR` 回落到项目内 `.state` 时会真正创建目录：
  原先只改变量名不建目录，后续 `exec 9>` 打不开锁文件，`set -e` 让脚本静默退出
  （非 root 发布 / 状态查询表现为「执行了却没有任何输出与结果」）。
- `dns.sh --status` / `--doctor` 按调度真实性上报守护状态：原先只要守护脚本存在就报
  「已安装」，即使 systemd timer 未运行、cron 未安装也给出虚假安全感；现在区分
  「调度正常」与「调度未生效」，`ep.sh reconcile` 的非 root 巡检也随之准确。
- `lib/dns.sh` 的 IPv6 校验改为结构校验：原先只做字符集与 `::` 数量检查，
  `:::`、`12345::1`、9 组地址、`1::2:` 等非法写法都会被放行并写入
  `resolv.conf`，直接导致解析失败；现在逐组校验位数与组数，非法输入在落盘前被拒绝。
- `kangle/entrypoint.sh` 安装续期 cron 时对空 crontab 兜底：子 shell 继承
  `set -e`/`pipefail`，全新容器上 `crontab -l | grep -v` 返回非 0 会中断后续
  `echo`，最终用空内容覆盖 crontab，证书续期任务静默丢失；现在读取与过滤均兜底。
- `auto-update.sh --status` 校验调度真实性：此前只看 `.env` 就报「开启/关闭」，
  调度未安装或已关闭却残留调度时都会误导巡检；现在显示实际调度器状态并给出告警。
- `dns.sh --doctor` 在缺少 `dig` / `nslookup` 时不再把每台服务器标成 ✗ 并返回失败：
  工具缺失不等于 DNS 故障，现在提示「跳过逐服务器探测」并正常退出，避免巡检误报。
- `dns.sh --restore` 在修改记录或备份清单缺失时 fail-closed：此前会继续解锁
  `resolv.conf`、移除守护，却没有恢复任何配置，用户看到「还原完成」实际留下
  被改写且失去保护的 DNS；现在直接中止并说明原因，当前配置不动。
- `dns.sh` 的守护安装会识别 cron 守护进程是否真实存在：仅有 `/etc/cron.d`
  目录但未安装 `cron` / `crond` 时明确告警并返回失败，不再误报「守护已安装」。
- `ep.sh` 在非 root 或系统状态目录不可写时回落到项目内 `.state`：此前
  `reconcile` 打不开锁文件，`flock` 会把权限问题误报成「已有任务在运行」，
  收敛状态也写不出去；现在锁与 `reconcile.status` 都能正常落地。
- `lib/mysql.sh` 口令重置失败时恢复常驻 MySQL：此前重置流程会先停掉 `mysql8`，
  临时实例启动失败（镜像缺失 / 目录被占用）或重置超时后直接返回，数据库一直停机，
  面板与站点整体不可用；现在所有失败路径都会重新拉起常驻容器，且临时实例创建
  失败会立即退出，不再白等 80 秒。
- `uninstall.sh` 清理本地构建镜像改用 compose 默认命名：此前只匹配
  `kangle-easypanel-`，而标准目录部署的镜像名是 `easypanel-kangle` /
  `easypanel-mysql`，卸载后本地镜像一直残留；现在同时按项目名前缀匹配。
- `tools/doctor.sh` 备份检查区分「不可读」与「损坏」：以非 root 巡检时，
  700 权限的备份目录 / 600 权限的备份文件会被误判为损坏并报 FAIL；现在先判可读性，
  不可读时只告警并跳过 sha256 校验，避免掩盖真正的备份损坏。
- `tools/doctor.sh` 端口探活按端口选择协议：443 直接使用 HTTPS，不再先发明文 HTTP
  白等 3 秒超时，服务异常时巡检耗时明显缩短。
- `dns.sh` 的 `--status` / `--list` / `--unlock` / `--restore` 执行后立即退出：
  此前会继续落入「选择 DNS 服务器」交互向导，非交互调用被 `read` 阻塞，
  交互执行也会莫名多出一轮设置提示。
- `add_php.sh` 拒绝 `8.10` / `10.0` 等三位版本标识：此前会写出 `tpl_php810`
  配置却无法被 compose override 收录，提示「已接入」但站点选不到，留下半套配置。
- `mirror.sh` 的 registry 加速探测兼容带空格的 JSON 与 `access_token` 字段：
  此前会把可用加速站误判为不可用，并回退到官方 registry。
- 重复执行 `install.sh` 不再轮换已初始化 MySQL 的弱口令：此前 `.env` 中的口令
  被判为过弱时会重新生成，但数据目录里的 root 口令不会随之改变，导致面板 /
  phpMyAdmin 连库失败且无法自动恢复；现在已有 `data/mysql/mysql` 时沿用原口令
  并明确告警，需改密时由用户显式操作。
- `ep.sh status` 读取 `reconcile.status`：收敛结果此前只写不读，巡检与监控无法
  从 `status --json` 判断上次 reconcile 是否失败；现在输出 `reconcile.time /
  failed / cdn_sync`，人类可读模式也会显示失败项数。
- `ep.sh reconcile` 在 `AUTO_UPDATE=0` 时会把已存在的自动更新调度一并移除：
  此前只跳过安装，手动把 `.env` 改成 0 后定时任务仍会每天执行；现在关闭状态
  同样收敛（非 root 场景安全跳过并提示）。
- `auto-update.sh --install-schedule` 在 cron 模式先补齐 `/etc/cron.d`：精简镜像
  缺少该目录时重定向写入会直接失败，现给出明确错误而不是静默安装失败。
- Host 头注入加固：`SERVER_NAME` / `HTTP_HOST` 可被请求头影响，此前直接拼进
  phpMyAdmin / Kangle 后台链接、`gethostbyname()` 与域名解析提示。新增
  `ep_request_host()` 白名单过滤（常规域名 / IPv4 / `[IPv6]`），管理端、用户端
  数据库入口与域名 / 应用安装页统一改用该函数，非法 Host 回退 `localhost`。
- 用户端 SSO 入口拒绝非 http(s) 目标与畸形地址：`url` 直接取自查询串并用于
  `Location` 跳转，此前可被用作开放重定向，把带签名的登录参数送到任意外部站点；
  现在还拒绝控制字符 / 反斜杠 / 带账号信息的 URL，账号参数改用 `rawurlencode`。
- 用户端「修改密码 / 数据库密码」页在未先经过首页、会话缺少 `quota` / `user` 时
  回落到数据库读取，不再触发未定义索引告警；登录入口对缺失的账号 / 口令做判空。
- 管理端 / 用户端验证码字符改用 `random_int()`，不再使用可预测的 `rand()` 序列。
- 移除保存 / 开关后残留的「正在执行中,请稍后...」模态框：`show_sync()` 过去会弹
  artDialog 并注入 `?c=index&a=sync`，但该后端动作已是空实现、管理端更无此动作，
  注入脚本不会关闭弹窗，用户每次操作都得手动关掉。现在 `show_sync()` 为空实现，
  保持既有 `complete: show_sync()` 调用点兼容，操作成功后照常自动刷新。
- 域名校验收紧：白名单字符集误含 `$`，且 `a*b.com` 这类中间通配符也能通过；
  现只接受常规域名，通配符必须位于最左侧且形如 `*.example.com`，避免写入无法
  解析的站点绑定。
- 框架派发不再把私有 / 受保护方法暴露成 URL 入口：`method_exists` 对非公开方法
  同样返回 true，此前 `?a=xxx` 命中控制器内部辅助方法会抛致命错误；两处派发入口
  统一改为 `method_exists + is_callable` 双重判定。
- 修复 `?c=-` 之类请求落到基类 `Control` 空 `index` 的问题：控制器名截取为空时
  直接拒绝，不再静默返回空白页。
- 模板 `view_dir` 增加白名单与真实目录校验：此前直接拼接数据库设置到模板目录与
  编译目录，写入 `../` 等值可把路径指到仓库外；非法或缺失视图名统一回退 `default`。
- 静态资源基址改由 `SCRIPT_NAME` 推导并做字符白名单：`PHP_SELF` 受请求路径影响，
  畸形路径可能污染 `<script src>` / `<link href>` 的资源地址。
- `Control::fetch()` 的模板回退改为捕获 `Throwable`：PHP 8 下模板 / 类型错误抛
  `Error`，仅捕获 `Exception` 会让视图异常直接白屏，不再进入默认视图回退。
- 用户端首页移除「免费 SSL」卡片：该入口指向 `/admin/?c=acmessl&a=applyForm`，
  空间账号点击后被弹到管理员登录页，等同死链；保留可用的「SSL 证书」上传入口。
- 带宽限制不再可能写成「0 KB/s」：前端校验带宽必须为正整数，服务端同步从
  `< 0` 收紧为 `<= 0`，拦截直接构造的请求，避免误配置直接掐断站点访问。
- 带宽限制的目录参数改为 jQuery 对象提交并自动 URL 编码：此前手工拼接字符串，
  目录含 `&`、`#`、`+` 等字符时会被截断，导致限速规则挂到错误路径；输入框改用
  `placeholder` 提示（原先前端用「可为空」默认值再用 JS 抵消，绕且易误提交）。
- 管理端 / 用户端首页在 Kangle 控制台暂时不可达时不再 500：`getKangleInfo` 失败会
  返回 false，模板里的 `$info->get()` 与控制器调用在 PHP 8 下抛致命错误；现统一做
  对象校验并用空字符串兜底，容器启动初期或 3311 被拦截时首页仍可打开。
- 用户端「自定义错误页」改用真实存在的 `dir` 过滤（原先传入未定义的 `file` 类型，
  实际退化为不过滤），并校验错误码为 100–599、地址非空，避免把 0 或带元字符的
  文本写进 kangle 配置。
- 用户端「默认首页文件」新增 / 删除要求单个文件名：拒绝 `/`、`\` 与 `..`，
  空文件名不再直接进入增删逻辑。
- 用户端「域名管理」在账号尚未绑定任何域名时白屏 500：空列表会让 `$li` 未定义、
  `$list` 变成 null，PHP 8 的 `count(null)` 抛 TypeError；同时对查询结果做数组兜底。
- 用户端「环境变量」页对空环境列表与非法 `name` 参数做兜底：`name` 必须是标量字符串，
  避免数组形式造成 `Illegal offset type` 致命错误；`$val` 预初始化为空数组。
- 用户端「修改密码 / 修改数据库密码」改为 `POST` 提交：此前口令拼在 GET 查询串里，
  既会留在访问日志 / 浏览器历史 / Referer 中，也会因口令含 `& # + %` 等字符被截断或
  转义而改密失败。
- 修复内联 `<script>` 中使用 `&amp;` 导致请求地址失效：`<script>` 是 raw text，
  浏览器不会解码 HTML 实体，用户端改密、ACME 证书续签按钮、管理端 / 用户端
  `kpanel` 跳转此前实际请求到错误 action（续签静默失败）。
- 站点 SSL「上传证书 / 域名证书」写入私钥后补 `chmod 0600`：此前私钥随默认 umask
  落成 0644 且位于站点根目录，可能被 Web 直接下载；证书保持 0644。同时在两个保存
  入口拒绝「只填证书或只填私钥」，避免写入半套文件却提示「保存成功」。
- `bin/geo_csv2ipdata.php` 校验 CIDR 前缀必须为纯数字：此前 `1.2.3.0/abc` 会被
  `intval` 成 0，生成 `0.0.0.0-255.255.255.255` 并把整段公网划入某个国家。
- 修复 DNS 线路「增加线路」表单提交到不存在的 `viewsAdd` 动作、页面静默无响应：
  控制器补齐 `viewsAdd` 处理，校验名称 / key，并为非自增的 `views.id` 分配下一个
  可用主键后再写入。
- 修复伪静态设置表单 `action` 误写为 `c=rewrite`（应为 `c=rewrites`）：鼠标保存走
  AJAX 不受影响，但在输入框回车提交时会命中不存在的动作而失败。
- 伪静态控制器读取目录下标前补充 `isset`，非法 `id` 不再产生未定义索引告警，也不会
  落到错误的目标文件。
- 站点文件访问控制（`file_access`）SQL 注入：`FileAccess::add/del/sync_access()` 把
  `file`（文件名）、`auth:` 用户名、`ip:` 地址直接拼进 SQLite 语句，单引号可闭合注入。
  三处全部改为 PDO 预处理绑定；站点用户虽可改写自己的 `access.xml.db`，但请求级注入
  会直接 500 并绕过写入校验。
- 管理员网站搜索 LIKE 注入：`vhost.dao::pageVhost()` 对 `name` 直接拼接
  `name like '%…%'`，`x%' OR '1'='1` 可闭合；改为 `daddslashes()` 并强制 `uid` 为整数。
- 数据库恢复 `CREATE DATABASE` 标识符注入：`restore.api::restoreMysqlSingleFull()`
  用反引号包裹 `db_name` 但未转义，历史脏数据可闭合注入；反引号加倍转义后再拼接。
- 管理员 `showVhost` 动作方法体缺失：上游只保留了视图、表单与两处调用点
  （SSO 免密登录回跳、`randDbPassword` 成功后刷新），访问即白屏或 fatal。
  补齐按 FTP 用户名 / `#uid` / 域名检索的实现，并对搜索框回显做转义。
- 6 个控制器把基类 `require_post()` 误写成 `requirePost()`（方法不存在）：
  product/notify/manynode/nodes/backup/backupremote 的相关写操作在 GET 校验处
  会直接 fatal，现统一改回基类方法。
- `vhostproduct.refreshTemplete` 调用不存在的 `showTemplete()`：刷新模板后必然
  fatal；改为校验 `name` 标量并在成功后回到产品列表。模板列表 XML 接口同时对
  `node` 与模板名做 XML 转义、对非数组结果兜底，堵住请求参数注入与类型错误。

### UI / 前端
- **Apple Design System v2 全站视觉升级**：以 Apple HIG 的层次 / 深度 /
  克制 / 反馈原则重建外壳与基础组件——冷调中性画布搭配品牌暖色、玻璃
  侧栏与顶栏、8/12/18px 圆角与分层柔和投影、侧栏胶囊选中态、页面大标题
  层级、三级按钮、40px 控件与 4px 品牌焦点环；表格、徽标、提示、分页、
  进度与开关统一到同一套令牌。仪表盘新增标题区，登录卡升级为玻璃材质；
  深色、减少透明度、提高对比度与触控 44pt 均有完整降级。
- **全站统一大标题**：共享外壳按路由（`ep_page_title()`）为每个页面输出
  大标题层级，控制器已有 `breadcrumb` 时优先使用更具体的文案（如
  「编辑通知渠道」）；仪表盘保留自有标题区，登录/安装向导不输出外壳标题。
  133 个页面模板无需逐个改造即可获得一致的信息层级。
- 流量统计页新增「总流量 / 缓存流量 / 缓存命中率」三枚摘要指标，数据由控制器
  汇总（无流量时命中率固定 0，不再除零），图表上方即可看到区间结论；合计与
  单点数据统一取整，避免空值把合计算成 NaN。
- 轻量图表 `ep-chart.js` 修复两处显示问题：无数据时显示「暂无数据」空态而不是
  空白坐标系；仅有一个数据点时补画圆点，折线不再因只有 `moveto` 而不可见。
- 性能分析页采样失败不再静默异常：`capabilityGet` 对 Kangle 返回值做对象校验并
  始终返回 JSON，前端跳过失败采样继续绘制；初始空轨改为与 5s 采样一致的 20 个点，
  不再用 1s 粒度的密集零点误导视觉。连接数 / 速率双图在 1024px 以上并排展示，
  窄屏自动回落单列。
- 用户端移动侧栏补齐无障碍：菜单按钮同步 `aria-expanded` / `aria-controls`，支持
  Esc 关闭，与管理端行为一致。
- 用户端带宽设置页删除与全局 `head.html` 重复的 `#script` 容器，消除重复 ID 与
  脚本注入目标歧义。
- 用户端首页大卡片入口改用主题变量（原先硬编码白底 / 蓝色），深色模式下
  不再出现白卡浅字；样式从 `kfinfo.html` 内联收敛到 `ep-theme.css`，并补充
  键盘焦点与 576px 两列布局。
- 文件管理文本编辑弹层改用主题背景 / 边框 / 文字色，深色模式下可正常阅读；
  取消按钮改为次要按钮样式。
- 管理后台首页重构为聚合仪表盘：顶部展示站点总数、CDN 节点（含异常数）、
  数据库完整性、面板/Kangle 版本；下方双栏展示系统资源（内存/磁盘进度条、
  负载、运行时长）与运行状态 + 六个快捷操作（新增网站、SSL、备份、CDN、
  计划任务、文件管理），移动端自动单列。
- 快捷操作网格样式从虚拟主机页内联收敛到主题，新增 `.ep-dash-grid` /
  `.ep-status-list` / `.ep-section-title` 等聚合页组件。
- 后台主题补齐长期缺失的共享组件：`.table-toolbar` / `.toolbar-left/right`、
  `.form-hint`、`.ep-empty-title`、`.ep-muted`、`.text-success/danger/warning`、
  `.btn-primary`、`.skeleton`，并为 480px 以下工具栏改为纵向排列；新增全局
  `:focus-visible` 键盘焦点样式，骨架屏适配 `prefers-reduced-motion`。
- 管理端移动侧栏补充无障碍：菜单按钮同步 `aria-expanded`，支持 Esc 关闭，
  键盘用户不再被困在遮罩下。
- 官网深构：移除 457 个生成器 `data-page-node-id` 与全部注释，`index.html` 52.9KB → 27.3KB；
  CSS/JS 去注释压缩，JS 改为事件委托并加固复制 / Tab / 移动端菜单；新增 1024 / 720 / 480 / 360
  断点、`prefers-reduced-motion` 与移动端安全区，手机与桌面自适应更稳；404 页重做并去除服务器标识；
  `.htaccess` 增加 HTTPS/HSTS、CSP 等安全头、gzip 与长缓存、隐藏文件拒绝访问。
- 全站 “Atelier” 主题：暖纸底纹、墨色书脊侧栏、朱砂强调色、衬线标题、手作感卡片与按钮；
  深色模式改为暖炭灰；artDialog 弹层同步换肤。
- 管理端 / 用户端登录页改为左右分栏（品牌叙事 + 手绘弧线 / 表单），移动端单列。
- 主题 CSS 从逐页内联改为静态 `<link>` + mtime 版本号，可被浏览器/CDN 缓存；
  主题收敛为唯一来源 `style/ep-theme.css`，管理端/用户端共用，删除两份 58KB 副本。
- 头部 JS/CSS 统一追加 `?v=` 资源版本号，配合 Kangle 的 1 年 max-age，升级后不会继续
  命中旧缓存；删除 `vhost/view/default/js/jquery.js` 重复 jQuery（97KB）。
- 新增 `style/js/ep-chart.js`（约 7KB）替代 Highcharts：流量、连接数、速率图保留网格、
  图例、悬停提示与实时追加；移除 Highcharts 及 modules/adapters/themes。
- 删除未引用的 Bootstrap、`style2.css`、`gray.css`、旧版 admin/vhost 模板图片与 CSS、
  闲置 artDialog 皮肤（仅保留 twitter + icons）；Lucide 改为 `defer`。静态资源合计减少约 2.3MB。
- 登录页只加载主题 CSS，跳过 jQuery / artDialog / CSRF 全局钩子 / Lucide（约 500KB JS），
  登录按钮改用内联 SVG；普通页面不受影响。
- 新增 `tests/ui-test.sh`（39 项）覆盖资源存在性、主题单一来源、登录页结构、版本号与图表语法。

### Added
- `ep.sh autoupdate on|off|status`：一键开关每日自动更新。开关同时写入 `.env`
  （`AUTO_UPDATE`）并立即安装 / 移除 systemd timer 或 cron，`reconcile` 不会再
  把用户手动关闭的自动更新重新装回；`lib/common.sh` 新增原子 `dotenv_set`。
- 一键批量黑 / 白名单：站点 IP 黑名单与白名单页均新增「批量导入」文本框与
  「一键导入并启用」按钮，支持换行 / 逗号 / 分号 / 空格分隔，自动去重、跳过非法
  项、单次上限 500 条；导入即自动挂载对应 access 表并立即让 kangle 重载。
- 一键自动化开关 / 配置按钮：多节点页新增「自动同步：开 / 关」按钮（显示周期与
  待重建状态，点击即写入 setting 并收敛 cron）；地区封禁页新增「一键屏蔽境外
  （亚洲除外）」按钮，一次写入欧洲 / 非洲 / 北美洲 / 南美洲 / 大洋洲 / 南极洲
  六条封禁规则并自动启用封禁表，已存在的规则幂等跳过。
- `bin/geo_csv2ipdata.php`：把 MaxMind GeoLite2 Country CSV 转换为 kangle
  `<mark_geo>` 文本库（`*洲*国家` + IPv4 范围），替换此前提示指向但仓库并不存在的
  qqwry 转换器；支持 CN/HK/TW/MO 中文名归一化、IPv6 行安全忽略、原子写出。
- `ep.sh cdn` / `ep.sh dns` 一键入口：可直接执行 `./ep.sh cdn autosync on`、
  `./ep.sh dns --ensure-guard`，无需在多个脚本间切换。
- CDN 自动调度：`CdnPrimaryAPI::install_cron()` 生成 `/etc/cron.d/ep_cdn_sync`，
  每 10 分钟把主节点站点 / 证书 / 缓存策略推送到辅节点；默认开启，无辅节点时自动
  不建任务。`cronresync` 在容器重建后自动重建该任务，节点增删时即时收敛；
  新增 `./cdn.sh autosync [on|off|status]` 一键开关与状态查看。
- DNS 守护自愈：`dns.sh --ensure-guard` 按 `dns.state` 保存的服务器与 search 域
  重建守护脚本 / systemd timer / cron，并立即执行一次修复漂移；`ep.sh reconcile`
  第 3 步改为调用自愈（未托管过 DNS 时安全跳过），无需人工重跑 `--set`。
- 生产环境自动识别与严格安全基线：`lib/security.sh` 新增 `security_env_detect`，
  自动判断宿主机 / 虚拟机 / 容器（含 OpenVZ）与常见云厂商（阿里云、腾讯云、AWS、
  Azure、GCP、华为云），并以 `.install_mode` 或「编排文件 + `.env`」判定为已部署生产环境。
  生产部署默认在基础基线之上追加严格项（安全重定向、`accept_local`、`tcp_rfc1337`、
  `randomize_va_space`、`fs.suid_dumpable`），均不影响 Docker 转发与正常路由；
  `--strict` / `--no-strict` 可显式覆盖，`--check --json` 输出新增 `env` 与 `strict` 字段。
- 安全基线生效判定不再只看文件存在与 `tcp_syncookies`：同时校验 `rp_filter=2`，
  容器或受限 sysctl 环境下不会再误报「已启用」。
- 官网与代码同仓自动发布：`official-web/` 纳入仓库，新增 `site-sync.sh`  按 `.env` 的 `SITE_SYNC_TARGET` 发布到网站根目录；`rsync -a --delete` 收敛、
  发布前 `tar.gz` 备份、失败自动回滚、保留 `.well-known/`，并拒绝系统目录。
  `auto-update.sh` 每次成功升级后自动发布；`install.sh` 新增
  `--site-sync-target` / `--site-sync-source` / `--site-sync-keep` / `--no-site-sync`
  并完成首次发布；`ep.sh site-sync` 与 `make site-sync` / `site-sync-check` 同步接线。
- `site-sync.sh` 发布目标增加深度防护：解析软链接后拒绝系统目录及其子目录、
  项目根、项目父目录与项目内路径，避免 `--delete` 误删关键文件。
- 登录防暴破增加来源 IP 落盘节流（15 次失败 / 5 分钟，`flock` 原子计数、
  `0600` 权限、成功登录即清除）：管理端与用户端共用 `framework/login_guard.php`；
  即使攻击者丢弃 Cookie 重置会话计数，仍会被 IP 维度拦截；目录按 1% 概率清理
  24 小时前记录。DA API 登录复用同一 `vhost` 计数，堵住改走 API 入口绕过锁定。
- 会话固定防护统一收敛到 `registerRole()`：管理端、用户端、SSO、模拟登录与 DA API
  任意角色授权都自动轮换会话 ID（响应已开始/会话未激活时跳过），新增入口不再遗漏。
- DA API 的 `checkAuth()` 改用 `hash_equals` 恒定时间比较 skey，直接读取的服务端变量
  统一判空；Basic Auth 绑定域名接入 `vhost` IP 节流，堵住绕过锁定的第二条口令入口。
- 控制器统一使用幂等 `ep_session_start()`，避免 runtime 已启动会话后重复
  `session_start()` 产生 notice 与错误日志噪声；面板响应头新增 `Permissions-Policy`。
- 迁移入口加固：目标主机限制为 IP/域名允许字符、端口限制 1-65535、账号前缀仅允许
  短字母数字下划线；`migrateWeb()` / `migrateComplete()` 可被直接请求，进入远程调用
  与本地清理前强制账号名白名单；会话读取统一判空，减少 notice 与非法参数落盘。
- PHP 模板改为安全默认值：`expose_php=Off` 不再泄露 PHP 版本，`session.use_strict_mode=1`
  防会话固定，`session.cookie_httponly=1` 防脚本窃取会话 Cookie（面板运行时此前已启用，
  现同步覆盖托管站点）；面板动态响应增加 `Cache-Control: no-store`，退出/前进不再回显
  缓存的敏感页面。
- SSO 入口加固：`hello` 临时密钥改用 `random_int()` CSPRNG，并在入口轮换会话 ID；
  `_safeSsoRedirect` 拒绝控制字符、反斜杠、协议相对 `//host` 与 `http:/host` 畸形
  绝对 URL，受信主机比较统一小写，堵住开放重定向绕过。
- 管理端与用户端口令校验改用 `hash_equals` 恒定时间比较，消除逐字节短路的时序侧信道，
  同时保持对既有 MD5 存储的兼容。
- 面板运行时 `load_mod()` 增加模块名白名单与「只 include 实存文件」校验，
  `modcall()` 校验回调函数名，避免被污染的模块值造成任意文件包含 / 函数调用。
- phpMyAdmin 静态资源进一步裁剪：删除 `doc/`、`js/src/` 与全部 `*.map`，
  运行时不依赖，合计减少约 7MB。
- `install.sh` 深度重构：流程与能力分离，新增 `lib/panel.sh`（随机口令 / phpMyAdmin
  vendor 自检 / 首次登录 / 凭据落盘）、`lib/mysql.sh`（root 口令幂等重置）、
  `lib/acme.sh`（校验安装 / 续期任务）；主脚本由 873 行降至约 680 行。
- 安装期口令安全：容器内注入改用 stdin + 容器内 PHP 回调替换（不再用易碎的 sed），
  MySQL 探测改用 `MYSQL_PWD`（不再 `-p` 进 argv），重置 SQL 权限 0600 且用完即删。
- 安装健壮性：`.env` 原子写入；无 TTY（CI / `curl | bash`）自动随机口令不再卡 read；
  `--auto` 保留显式传入的 `--kangle-pass` / `--mysql-pass`；未知参数直接报错；
  先等 healthcheck 再探端口；Compose 选型统一复用 `lib/compose.sh`。
- `security.sh` + `lib/security.sh`：服务器安全一键配置。默认只读体检；`--apply`
  写入网络安全基线（syncookies、`rp_filter=2`、重定向/源路由、`fs.protected_*`、
  `dmesg_restrict` / `kptr_restrict`）、按需启用 fail2ban，并可用 `--firewall`
  基于已有 ufw / firewalld 放行面板端口；SSH 仅审计不修改，避免锁死。
- `lib/bbr.sh`：BBR 自动检测 / 自适应 / 优化。检测内核（≥4.9）、`tcp_bbr` 模块、
  OpenVZ/只读 sysctl，队列优先 `fq` 并自动回退 `fq_codel`，按内存选择 16/32/64MB
  缓冲区；写入 `/etc/sysctl.d` 与 `/etc/modules-load.d`，记录 `bbr.prev` 并支持
  `--bbr --revert` 回滚。
- `install.sh` 新增 `--security` / `--security-firewall` / `--no-fail2ban`；原来的
  BBR 配置改为调用自动检测与优化，能力不足时只提示、不中断安装。
- `ep.sh` 新增 `security` 子命令，`status` 聚合 BBR / fail2ban / 防火墙 / 基线状态。
- `tests/security-test.sh`：内核比较、队列与缓冲自适应、基线内容、JSON 结构、
  只读性（`--check` 不写系统）与脚本接线回归，接入 `make security-test` 与 `make test`。
- `ep.sh` 平台统一控制面：`status [--json]` 聚合 Kangle/面板/MySQL/CDN/DNS/自动更新，
  `reconcile [--cdn]` 幂等收敛系统 cron、自动更新调度、DNS 守护检查与面板健康。
- `crontab/platform_ctl.php`：面板侧状态 CLI（站点、CDN 节点、证书任务、计划任务、
  DNS 记录、错误日志、磁盘），供宿主 `ep.sh` 聚合。
- `lib/common.sh` 新增 `json_escape` / `atomic_write` / `dotenv_get` 公共原语。
- `tests/platform-test.sh`：控制面 JSON 结构、无 Docker 降级、子命令接线回归。
- `kangle/healthcheck.sh`：容器健康统一判定（kangle 进程 / 3311 / 80 / config.xml 良构 /
  会话目录可写），Dockerfile 与两份 compose 复用。
- 面板运行时内核：统一 `X-Request-Id`、PHP fatal/未捕获异常落盘到
  `/vhs/kangle/var/log/php-error.log`，未捕获异常返回 500 泛化页，不再白屏或回显堆栈。
- 面板会话空闲超时：默认 7200s（`EP_SESSION_IDLE` 可覆盖），超时清空角色并轮换 SID。
- `tests/kangle-test.sh`：入口脚本结构、compose 接线、特殊字符凭据注入回归。
- `lib/dns.sh`：DNS 预设 / 地址校验 / resolv 与守护脚本渲染的纯函数层；
  `dns.sh` 重写为多管理器（systemd-resolved / NetworkManager / ifcfg / ifupdown /
  SUSE / cloud-init）适配，新增 IPv6 感知（`--family`）、DoT（`--dot`）、
  `--list` / `--doctor` / `--test` / `--status --json`，并同步 Docker `daemon.json` DNS。
- `cdn.sh` + `crontab/cdn_ctl.php`：CDN 状态 / 节点 / 同步 / 缓存清理 / 连通性探测，
  宿主侧一条命令操作容器内面板。
- `tests/dns-test.sh`：DNS 纯函数夹具测试（预设、IPv4/IPv6 校验、resolv/resolved/守护脚本渲染），
  接入 `make dns-test` 与 CI。
- `auto-update.sh`：每日自动同步 `origin` 当前分支（systemd timer / cron），只做
  fast-forward，复用 `upgrade.sh` 的备份、健康检查与回滚；脏工作区、分叉、远端不可达、
  同版本失败自动跳过。安装默认启用，可用 `AUTO_UPDATE=0` 或 `--no-auto-update` 关闭。
- `upgrade.sh` 增加 `flock` 升级互斥锁，避免自动更新与手动升级并发停机。
- `Makefile`：`install / upgrade / uninstall / add-php / backup / lint / smoke` 统一入口。
- `tests/smoke.sh`：静态校验（`--static`）与真实起容器冒烟（`--up`）。
- `tools/doctor.sh`：只读部署体检（运行时 / .env / 容器健康 / 端口 / 磁盘 / 备份完整性）。
- `tools/sql-audit.sh`：SQL 注入面静态审计，`--strict` 作为 CI 门禁。
- `tools/exec-audit.sh`：命令 / 文件 / 反序列化攻击面审计，含 shell 拼接人工复核清单。
- `docs/architecture.md`：分层架构、请求链路、数据与安全边界总览。
- `docs/compatibility.md`：国际 + 国产发行版兼容矩阵与新增适配指引。
- `tests/os-detect.sh`：发行版识别 / 版本门禁夹具测试，`make os-test`。
- `upgrade.sh`：升级后优先等待容器 healthcheck 变为 healthy，旧镜像自动回退端口探测。
- `tools/php8-audit.sh`：PHP 8 兼容性静态审计，`--strict` 可作为迁移门禁。
- CI：`bash -n`、`shellcheck(error)`、`php -l`、`compose config`、PHP 8 审计。
- Release 工作流：标签发布 + 版本一致性校验。
- 可选 `docker-compose.socket-proxy.yml`：Docker Socket API 白名单代理。
- CI 增加 PHP 8.2 语法矩阵，与 7.4 并行验证。

### Changed
- 容器增加 `pids_limit`（Kangle 4096 / MySQL 1024），防止站点或异常进程触发 fork 炸弹
  耗尽宿主 PID。
- 自动更新 / 升级的 `git fetch` 增加超时：`GIT_FETCH_TIMEOUT` 默认 180 秒，可写在 `.env`；
  网络黑洞或 DNS 挂起时不再长时间占住定时任务与升级流程。
- 升级前备份新增保留策略：`BACKUP_KEEP`（默认 5，0=不清理）控制保留份数，
  `upgrade.sh` 成功后仅保留最近 N 份并同步删除 `.sha256`，避免每日自动更新累积占满磁盘；
  `install.sh` 新增 `--backup-keep`。
- MySQL 容器增加 `stop_grace_period: 1m` 与 json-file 日志轮转（100m × 3），避免停机被
  SIGKILL 触发下次启动恢复、日志无限增长撑爆磁盘。
- `.env` 解析统一为 `lib/common.sh` 的 `dotenv_get`：`auto-update.sh`、`lib/compose.sh`
  与模式探测不再各写一套 sed / grep，统一支持单双引号并剔除 CRLF；`ep.sh` / 安装
  流程读取配置时行为一致。
- `tools/doctor.sh` 在项目根切换失败时立即退出，避免后续检查在错误目录执行。
- DAO 连接缓存改用 `isset` 判断，消除 PHP 8 下未定义数组键告警。
- 备份 / 恢复的数据库口令改由 `MYSQL_PWD` 环境变量传递，Linux 下不再出现在
  `exec` 的 argv / `ps`；命令日志统一打码 `-p...` / `MYSQL_PWD=...`，恢复失败
  日志不再回显口令；`runCmd` 的数组参数改用 `escapeshellarg`，避免库名/口令含
  特殊字符导致命令截断。
- 升级体检与 MySQL 初始化改用 `MYSQL_PWD`，口令不再出现在 `ps` 可见的 argv；
  初始化 SQL 对含单引号的口令做加倍转义，避免语句被截断或注入。
- 面板启动会话目录缺失时自动创建并设为 `1777`；错误日志目录 `0700`、文件 `0600`。
- BBR 不再直接追加 `/etc/sysctl.conf`：改为独立 drop-in，避免污染系统文件与重复追加；
  模块加载单独持久化，参数在首次优化前留存以便回滚。
- 运维脚本进一步收敛到 `lib/common.sh`：`upgrade.sh` / `uninstall.sh` / `auto-update.sh`
  复用统一日志（stderr）与 `help_header`，删除各自重复的日志函数；未知参数直接报错，
  `--help` 不再依赖易漂移的 `sed` 行号范围。
- `mode_write` 与 `daemon.json` 的 jq 写入路径改为原子替换，避免并发读取到半截文件。
- 备份安全：`upgrade.sh` / `uninstall.sh` / `make backup` 的 tar 与 sha256 以 `umask 077`
  创建（0600），`backups/` 目录 700，避免同机其它用户读取 `.env` 与数据库文件。
- Kangle 会话目录由 `777` 改为 `1777`（sticky），允许写入但防止跨站点用户删除/替换
  session 文件。
- `lib/os.sh` 发行版匹配改为「具体模式在前、`*ol*` 兜底在后」，修复短模式导致的
  不可达分支（SC2221/SC2222），TencentOS 等衍生版识别更准确。
- `http_code()` 在 curl 失败时不再把 `000` 与兜底值拼成 `000000`（影响所有端口/源探测）。
- Kangle 容器入口重构：kangle 进程看护（退出即让容器重启）、TERM/INT 优雅收敛、
  启动前 XML 校验、MySQL 就绪探测口令改走环境变量（不再出现在 argv）、
  `vhs.db` 重建失败自动回滚、凭据注入改为 PHP 回调 + 原子替换（支持 `& ' < $ \`）。
- 两份 compose 为 kangle 启用 `init: true`，统一使用 `/healthcheck.sh`；完整模式补充
  日志轮转、`nofile` ulimit 与 30s 优雅停止。
- CDN 主节点同步聚合各节点结果，失败节点单独标记 `syncstatus=2`；副节点对
  nodename / 站点名 / 证书文件名做白名单校验，文件写入改为原子替换（0600），
  base64 严格解码并限制载荷大小；`docker-compose.cdn.yml` 增加日志轮转、
  `nofile` ulimit、30s 优雅停止，并同时探测 3311 与 80。
- DNS provider 客户端 `dnsdun` 默认 HTTPS + 参数 `http_build_query`；`Curl` 按
  scheme 推导端口、限制连接超时、仅允许 HTTP/HTTPS、强制校验证书。
- `upgrade.sh` 增加备份前磁盘空间预检，并对备份做 `tar -tzf` 完整性校验 + sha256 留存。
- `make backup` 改为停容器后的离线一致性备份，同样做完整性校验与 sha256。
- `add_php.sh` 生成的 php-fpm 服务增加 9000 端口健康检查。
- `install.sh` 拆分为编排入口，系统/Docker/BBR 下沉到 `lib/os.sh`，Compose 能力下沉到 `lib/compose.sh`。
- `upgrade.sh / uninstall.sh / add_php.sh` 复用统一 Compose 逻辑。
- kangle / php-fpm 增加 `no-new-privileges`；kangle 增加 3311 健康检查。
- php-fpm 镜像加入 OPcache 基线并关闭 `expose_php`。
- 固定基础镜像小版本：`centos:7.9.2009`、`mysql:8.0`。

### Fixed
- 用户端布局 `top()` 直接读取 `$_SESSION['user'][$vhost]` / `quota`：用户直接打开
  子页面（未先访问首页）时 PHP 8 会抛未定义下标告警；现缺失时回落到数据库 /
  空数组，并对 `port` 判空。首页多余的 `quota` 会话读取一并移除。
- 管理端节点检测接口把请求参数 `node` 原样拼进 XML 属性，含单引号即可截断
  属性并注入；现用 `htmlspecialchars(ENT_QUOTES|ENT_XML1)` 转义，`whm/db/sqlsrv`
  缺键按 0 处理。管理首页 `setup_wizard` 改为 `!empty` 读取，消除未定义键告警。
- 防 SQL 注入页存在两个 `id='msg'`，备份页两个 `id='passwd'`（同一分支内同时
  渲染），属重复 ID；脚本只会命中第一个元素，已分别去重。
- 后台首页 DNS 状态与服务状态共用 `#localhost`：`checkBind` 先写入 DNS 徽标，
  随后 `checkNode` 覆盖同一容器，DNS 结果永远看不到。现拆分为 `#dns-status`
  与 `#node-status`，并给请求失败补「未知 / 查询失败」兜底。
- 后台首页存在两个 `id="version_note"`（其中一个是空占位），属非法重复 ID；
  重构仪表盘时一并移除。
- 后台「从节点」列表的分页链接写成 `slavesPageList`，控制器实际方法是
  `slavePageList`，点击首页 / 上一页 / 下一页 / 尾页只会得到空白页；现已对齐。
- 后台「DNS 域名添加」表单提交到不存在的 `dnsdomainAdd`，字段名 `name` 也与
  控制器读取的 `domain` 不一致，提交后既不新增也无提示；现改为 `domainAdd`
  + `domain` 字段，并用 AJAX 根据返回码跳转或提示。控制器同时补齐
  `passwd` / `max_record` / `server` / `salt` 的存在性判断，消除 PHP 8 告警。
- CDN 自动同步的 cron 行只执行 `sync`，关闭开关依赖删除 `/etc/cron.d/ep_cdn_sync`；
  该文件只读挂载 / 被占用导致删除失败时，任务仍会每 10 分钟继续推送。现 cron 行
  改为 `sync --if-enabled`，执行前先读 setting 与节点数，关闭或零节点时静默跳过。
- 站点黑名单新增 IP / URL 后没有调用 `updateVhostSyncseq`，面板已显示“禁止”但
  kangle 不会重新加载 access 链，规则要等下一次无关变更才生效；现新增/批量导入后
  立即重载。
- 站点白名单 `life_time` 为负数时把负值直接写进 `expire`（内核会当作异常过期时间），
  现统一归一为 0；同时对 `ip` 参数补 `is_scalar` 判断，避免数组入参告警。
- `upgrade.sh` 误用 `dotenv_get`：第二个参数是「文件路径」，历史实现传入 `1`，
  实际去读名为 `1` 的文件 → 永远为空 → 已设置 `AUTO_UPDATE=0` 的部署在升级后
  仍被重新安装自动更新定时任务。现正确读取 `.env`，未配置时默认开启、显式为 0 时尊重关闭。
- `auto-update.sh --install-schedule` 使用 `systemctl enable --now`，对已在运行的 timer
  不会重新加载 `OnCalendar`：修改 `AUTO_UPDATE_TIME` 后重跑安装 / reconcile，新时间要等
  重启才生效。现 `enable` 后显式 `restart` timer。
- `install.sh` 在 `AUTO_UPDATE=0` / `--no-auto-update` 时只打印「跳过」，不会移除
  之前安装的 systemd timer / cron，重复安装无法收敛。现调用
  `auto-update.sh --remove-schedule` 幂等清理。
- `install.sh --auto` 名不副实：仍要手工加 `--security` / `--enable-bbr` 才会加固与
  优化网络。现 `--auto` 自动启用安全基线与 BBR（BBR 仍经能力门控；不自动开防火墙），
  并提供 `--no-security` / `--no-bbr` 关闭。
- `lib/bbr.sh` 的 `bbr_optimize()` 忽略 `atomic_write` 返回值：sysctl 持久化文件或模块
  加载配置写入失败（磁盘满、只读 `/etc`）时，本次运行 BBR 已生效、重启后却丢失，
  函数仍报告「已启用」。现在任一持久化写入失败都会告警并返回非零；原参数也无法
  保存时直接跳过优化，避免改完内核参数却无法回滚。
- `lib/bbr.sh` 的 `bbr_module_available()` 直接执行 `modprobe -n`，非 root 运行
  `security.sh --check` 时必然失败，把「内核支持但模块未加载」误报为不可用。
  现优先用无需 root 的 `modinfo tcp_bbr` 判断。
- `lib/bbr.sh` 的持久化配置可能写入非法队列算法（设置 fq / fq_codel 均失败时传入
  `unknown` 或旧值），导致开机 `sysctl -p` 报错并丢掉整块 BBR 配置。现对队列算法
  与缓冲上限做白名单 / 数值校验，非法值回落 `fq` 与 32MB。
- `kangle/entrypoint.sh` 上一版把 cronresync 日志在 `mktemp` 失败时回落到 `/dev/null`，
  而结尾无条件 `rm -f "$CRONRESYNC_LOG"` 会删除 `/dev/null` 字符设备节点（root 有权限）。
  之后容器内 crond、PHP 及所有 `>/dev/null` 重定向都会失败。现用空字符串区分「无日志」，
  回落到 `/dev/null` 仅用于重定向，且只在确有日志文件时才删除。
- `lib/dns.sh` 生成的守护脚本在 enforce 模式还原 `/etc/resolv.conf` 时只写回 nameserver
  与 options，丢掉原 `search` 域。DHCP/攻击者改写 resolv.conf 后，守护虽恢复 DNS 服务器，
  内网短名（如 `db`、`git`）解析却全部失效。现渲染时携带经白名单过滤的 search，
  并在还原时写回。
- `lib/security.sh` 的 fail2ban sshd jail 写死 `port = ssh`（即 22）。SSH 使用自定义端口时，
  fail2ban 封禁的是 22 端口，真正的 SSH 端口完全不受保护。现从 `sshd -T` 读取实际端口
  写入 jail（提取为 `security_fail2ban_body`，便于测试）。
- `crontab/platform_ctl.php` 的 `health` 只把数据库连接与目录可写计入 `ok`，
  忽略 `cron_failed` / `cdn_nodes_failed`。计划任务已损坏或 CDN 节点同步失败时，
  `ep.sh reconcile` 仍报告「面板健康」，故障被长期掩盖。现两类失败都会让 health 返回非零。
- `lib/common.sh` 文档声明提供 `restore_latest`，但实际未实现；`mirror.sh` 在
  `apt-get update` 失败后调用它回滚 `/etc/apt/sources.list` 时是 127 空操作（被 `|| true`
  吞掉），系统源会停留在不可用的镜像源上。现实现该原语：取最早备份、先临时复制再替换。
- `lib/security.sh` 的 JSON 状态在 `warnings` 为空数组时执行 `"${warnings[@]}"`：
  bash 4.2（CentOS 7）在 `set -u` 下会报 unbound variable，`./ep.sh status` 的安全段
  直接失败。现先判断数组长度再遍历（与 install.sh 的 `EXTRA_PHP` 写法一致）。
- `framework/cronresync.php` 只把 `install_cron` 返回 `false` 视为失败，而
  `certtask` 返回 `array('success'=>false,'msg'=>...)`，结构化失败仍被当成功。
  现统一归一化并按失败计数（同时输出 msg 便于排查）。
- `dns.sh` 生成的守护脚本直接 `> $GUARD_BIN` 写入：磁盘满 / 中断会留下半截脚本，
  守卫定时器随后执行损坏脚本且不恢复 DNS。现改用 `atomic_write` 原子替换。
- `lib/panel.sh` 的登录检查在 `mktemp` 失败时回落到固定路径 `/tmp/ep_install_cookie.txt`
  与 `/dev/null`：前者含会话 cookie，固定名 + 默认权限会让同机用户读取，预置同名符号
  链接还会把写入重定向到任意文件。现改为临时文件创建失败即判定登录检查失败（fail-closed）。
- `kangle/entrypoint.sh` 的 cronresync 日志在 `mktemp` 失败时回落到 `/tmp/cronresync.log`
  （固定名，可被预置符号链接写穿）。现回落到 `/dev/null`，不再产生固定路径写入。
- `framework/cronresync.php` 无论 `admincron install_all` / 各单元 `install_cron` /
  `certtask runOnce` 是否失败都固定 `exit(0)`：`ep.sh reconcile` 依据退出码判断 cron
  重建结果，失败被吞掉后仍显示「cronresync 完成」。现汇总失败并返回非零。
- `crontab/platform_ctl.php` 的 cron 失败统计语义写反：`admincron` 的 `last_status` 为
  1=成功、2=失败、0=未执行，旧判断用 `!== 0`，把每天正常执行成功的任务全部计入
  `cron_failed`，导致 `./ep.sh status` 与 `platform_ctl.php health` 长期误报计划任务故障。
  现仅在 `last_status === 2` 时计数。
- `crontab/sync_cdn.php` 的用法写作 `host [filename]`，但 `cdn.api::sync()` 只接受主机名
  （目标文件名由主机自身推导），旧循环会把 `filename` 也当成主机去同步，且从未使用
  `$filename`。现改为 `host [host...]`，并在任一主机同步失败时返回非零退出码，
  cron 日志能反映真实结果。
- `crontab/cdn_ctl.php purge` 在 `apicall` 返回 `false` 时仍以 0 退出（只对数组结果判
  `success`），宿主 `cdn.sh purge` 因此把失败当成功。现与 `sync` 一致做结果归一化。
- 证书续期部署 `data/kangle/bin/apply_all_acme_certs.php` 每日重写站点目录下的
  `ssl.key` 时未设置权限，默认 0644（受 umask 影响），与面板侧 `setSystemFile` 的 0600
  不一致：续期一次就把私钥重新变成同机其它站点用户可读。现显式 `chmod 0600`（证书 0644）。
- `kangle/entrypoint.sh` 安装 acme.sh 时仍使用固定临时路径（`/tmp/acme-<版本>.tar.gz`）。
  站点用户可预置同名符号链接，使容器内 root 的 `curl -o` 覆盖任意文件。现改用 `mktemp`。
- 证书续期脚本 `data/kangle/bin/renew_ssl.sh` 写死 `/usr/bin/php74`：自定义镜像只有
  `/usr/bin/php` 时，证书虽已续签但不会同步到站点。现按 php74 → php 顺序解析。
- `dns.sh` 在写入静态 `/etc/resolv.conf` 前先 `rm -f`：随后若临时文件创建或写入失败
  （磁盘满、`/etc` 只读），整机立即失去 DNS 且脚本退出。现直接同目录临时文件原子替换，
  内容未变化时也不再假装「已写入」。
- `ep.sh` 与 `cdn.sh` 默认用 `php` 执行容器内脚本，但 kangle 镜像只提供 `/usr/bin/php74`
  （未建立 `php` 命令）。结果是 `./ep.sh status` / `reconcile` 的平台状态、cron 重建、
  健康检查全部报 "executable file not found"，`./cdn.sh status|sync|purge` 完全不可用。
  现新增 `container_php_bin()` 按 `/usr/bin/php74` → `/usr/bin/php` 顺序探测（支持
  `KANGLE_PHP_BIN` 覆盖），与 entrypoint / panel 的探测口径一致。
- `acme.sh` 安装脚本在容器内使用固定临时路径（`/tmp/acme-<版本>.tar.gz`、`/tmp/acme-src-$$`）。
  站点用户可预置同名符号链接，使容器内 root 的 `curl -o` 写到任意文件（如 `config.xml`）。
  现改用 `mktemp` 随机名并在退出时清理。
- `install.sh` 在「Docker 已安装但守护进程未运行」时会走完整重装流程（慢且可能因仓库不可达
  失败）。现先尝试 `systemctl` / `rc-service` / `service` 启动，成功即继续安装。
- `upgrade.sh` 恢复服务前 `git stash` 失败时，随后 `reset --hard` 会静默丢弃本地改动。现先把
  工作区与索引导出为 `backups/pre-restore-<时间戳>.diff`（0600）并明确提示。
- `tools/doctor.sh` 只探测 `/usr/bin/php74`：历史镜像或自定义构建使用 `/usr/bin/php` 时会被
  误报 FAIL。现与 entrypoint / healthcheck 口径一致，两者任一存在即通过。
- `make backup` 在 `tar` 失败后仍继续 `up -d` 并以 0 退出：用户看到「恢复服务」就以为
  备份可用，实际磁盘上没有完整备份。现失败时返回非零并清理残缺 `.tar.gz` / `.sha256`；
  服务恢复失败也会给出明确的手工命令。
- 安装期面板登录把响应体写到固定路径 `/tmp/ep_install.html`（默认 0644）。该文件包含
  后台页面与 CSRF token，同机其它用户可读，且固定名可被预置符号链接。现改用 `mktemp`
  的随机名（0600）。
- `mirror.sh --restore` 先 `rm -rf` 再 `cp`：复制失败（磁盘满 / 权限）时系统源目录已被
  删除，apt/yum 立即不可用。现先复制到同目录临时名，成功后再原子替换。
- 站点发布（site-sync）以 root 运行时，`rsync -a` / `cp -a` 会把 `official-web/` 的属主
  （通常 root:root）照搬到站点目录，导致站点用户之后无法通过面板「在线文件管理」或网页
  FTP 修改自己的站点。现记录目标目录属主，发布成功后统一 `chown -R` 还原。
- `ep.sh status --json` 的 `critical` 判断中 MySQL 分支是空 `pass`：全量模式下 MySQL
  `exited` / `restarting` 时状态仍报告正常、退出码为 0，监控无法发现数据库故障。现将其
  计入 `critical` 并输出具体状态（`absent` 仍放行以兼容极旧部署与外置数据库）。
- 重复执行 `install.sh` 会按模板整体重写 `.env`，脚本未识别的自定义变量（如
  `GIT_FETCH_TIMEOUT`、`EP_SESSION_IDLE`）被无声丢弃。现覆盖前留一份 `0600` 的
  `.env.bak.<时间戳>`，并在完成摘要中给出路径。
- `mirror.sh --restore` 从最新备份还原：重复运行换源（重装 / 升级 / 多次换源）后，最新备份
  已经是镜像源，`--restore` 会把系统源还原成上一次的镜像源而不是最初的原始源。现
  `backup_path` 幂等、只保留首次修改前的备份，`restore_original` 取最早一份备份。
- 老部署（没有 `.install_mode`、只有 `.env` 的 `KANGLE_MODE=cdn`）下：`make backup` 只认
  `.install_mode`，会按全量编排 `down/up` 并加载 `docker-compose.override.yml`，在
  CDN-only 机器上意外拉起 MySQL / php-fpm；`tools/doctor.sh` 也会把 CDN 部署当成全量、
  误报 `mysql8 容器不存在`。两处现与 `mode_detect` 口径一致，回落到 `.env` 的 `KANGLE_MODE`。
- `make lint` / `make test` 的 `compose-config` 目标会把 `.env.example` 复制成 `.env`
  （口令占位 `kangle/kangle`）。与「重复安装沿用 .env」叠加后，在 CI / 开发机上跑过测试
  再安装会直接把面板装成弱口令。现 compose 校验改用 `--env-file`、不再落地 `.env`；
  `install.sh` 也只沿用长度 ≥8 且非示例占位的既有口令，弱口令会重新随机生成。
- `site-sync.sh --check`（只读差异检查）也会被「目标非空且无 index.html 需 --force」拦截，
  与实际发布动作混在一起；现 `--force` 门槛只约束真正的发布，检查模式始终只读可用。
- `mirror.sh` 对 RHEL 系换源失败用 `|| true` 吞掉（deb 系会告警），EOL 系统换源失败后
  安装会继续并以晦涩的仓库错误失败；现在 RHEL 只对「无需换源」返回码放行，真正失败会告警。
- `upgrade.sh` 恢复流程暂存本地改动后未提示 stash 名称，用户难以找回；现明确提示
  `pre-restore-*` 及 `git stash pop` 恢复方式。
- `upgrade.sh --no-pull`（本地改码后仅重建）在停机备份失败等路径会直接
  `git reset --hard`：此时基线就是当前 HEAD，会把用户未提交的修改一并丢弃。现恢复流程在
  reset 前统一 stash 工作区改动，并提示可从 `git stash list` 找回。
- 官网自动发布的目录保护只拦 `/var/lib`、`/var/log` 等，未拦 `/home`、`/home/ftp`、
  `/srv`、`/opt`、`/var`、`/tmp` 等顶层目录：`rsync --delete` 一旦落到这些目录会清空
  其他内容（如 `/home/ftp` 下的全部站点）。现一并拒绝，更深的合法目标
  （`/home/ftp/<站点>/wwwroot`、`/var/www/...`）不受影响。
- 非 root 运行 `site-sync.sh` / `ep.sh` 时状态目录兜底到项目内 `.state/`，此前未被忽略，
  现加入 `.gitignore`，避免误提交运行期状态。
- 重复执行 `install.sh`（修复 / 补组件 / 改配置）会重新随机生成 kangle 与 MySQL 口令并
  覆盖 `.env`：已有 `data/mysql` 里仍是旧口令、面板配置也是旧口令，重装后 phpMyAdmin /
  面板可能连库失败，用户已知的密码也被悄悄替换。现检测到 `.env` 即沿用其中口令、安装模式、
  自动更新与站点发布配置，命令行显式参数仍然优先。
- `uninstall.sh --delete-data` 在卸载前备份失败时只告警、继续执行 `rm -rf data`，用户会在
  「已备份」的错觉下永久丢数据。现备份后立即 `tar -tzf` 回读校验并留存 sha256，校验失败
  直接拒绝删除数据（除非显式 `--no-backup`）；同时确认提示在非交互（stdin EOF）下安全地
  视为「否」，不再因 `set -e` 异常退出。
- 升级体检的 MySQL 连通检查仍把口令写进 `docker exec -e MYSQL_PWD=<值>` 的 argv，
  `ps` 可见；现改为客户端环境变量 + `docker exec -e MYSQL_PWD`（不带值）转发，口令只存在于
  进程 environ。
- `upgrade.sh` 收尾判断是否补装自动更新时，手写 `sed` 读取 `AUTO_UPDATE` 不处理引号与
  CRLF：在 Windows 编辑过的 `.env`（`AUTO_UPDATE=0\r`）里会被误判为「未关闭」而重新装上
  定时任务。现统一走 `dotenv_get`。
- 升级停机失败（`docker compose down` 非 0）此前被 `|| true` 静默吞掉，随后进行的其实是
  热备份，MySQL 文件可能正被写入；现明确警告「备份可能为热拷贝」。备份失败中止时也会提示
  本地改动仍保留在 stash 中。
- 自动更新把「同一提交失败一次」永久拉黑：若是 `upgrade.sh` 内部的临时网络/资源失败，
  在远端出现下一个提交前都不会再尝试。现记录失败次数，同一提交默认最多重试 2 次
  （`MAX_FAILED_RETRIES` 可覆盖），既能让临时故障自愈，也避免坏提交每天反复停机重建。
- 自动更新安装 cron 时项目路径未加引号，项目位于含空格的目录时任务无法执行；现加引号。
- 站点网页 FTP 直接访问 `?c=webftp&a=index`（未先经过 `enter`）时会话里还没有当前目录，
  `getcwd()` 读取未定义键并传给 `splitdir()`/`preg_split()`，触发 PHP 8 告警与弃用提示；
  `setcwd()`/`getusrfile()` 对空串取 `[0]` 也会产生未初始化字符串偏移。现懒初始化当前目录、
  空串归一为站点根，路径入参先做标量过滤（数组参数不再让 `unescape()` 抛 `TypeError`）。
- 站点文件管理的删除、属性、复制/剪切、重命名、压缩/解压、新建目录等入口直接读取
  `$_REQUEST`：缺参时产生未定义索引告警，`files[]` 嵌套数组会让 `strncasecmp`/`getphyfile`
  收到非字符串。现统一 `isset` + `filterParam` 标量过滤，遍历时跳过非字符串元素；新建目录
  对空名/非法字符给出明确提示而不是笼统的「创建失败」。
- 站点在线文件编辑器打开 0 字节文件时 `fread($fp, 0)` 在 PHP 8 抛 `ValueError`，表现为
  500；现按实际大小读取（空文件直接空串），并给编辑器加 2MB 上限，超大文件提示下载后编辑。
  扩展名判断改用 `pathinfo()`，请求参数统一 `filterParam` 标量过滤，避免数组参数触发
  `substr`/`strrpos` 致命错误。
- 目录列举的 `getfileicon()` 只在命中扩展名时给 `$file_type` 赋值，随后 `if (!$file_type)`
  读取未定义变量——`.php/.css/.js` 等未收录扩展名每出现一个文件就写一条 PHP 8 告警，
  大目录会刷满错误日志。现初始化默认 `unknown` 并命中即 `break`。
- `ls()` 对损坏的符号链接 `stat()` 返回 `false` 后仍读取 `$info[2]`，产生布尔下标告警并
  误判类型；现退回 `lstat()`，两者都失败则跳过该项。
- 站点网页 FTP 前端的压缩/解压口令未做 URL 编码，含 `& = + #` 时查询串被截断，表现为
  解压失败或密码错误；压缩默认包名直接拼进 `value=` 属性，文件名含空格会被截断。现统一
  走 `UrlEncode`，默认包名在弹层渲染后以属性赋值。
- 解压与重命名把文件名拼进内联 `onclick="fn('文件名')"`，文件名含单引号（如 `it's.zip`）
  会破坏脚本、含标签可被当作 HTML 解析。现改为模块变量传递，不再拼接文件名；编辑弹层的
  文件名隐藏域也改为 `.val()` 赋值，保存请求的 `charset`/`filename` 一并编码。
- 管理端 DNS 解析页的错误提示写成了 `m.innterHTML`（正确为 `innerHTML`），查询失败时
  只弹出一个空提示框；解析结果又用 `.html()` 直出外部 DNS 文本，存在被当作 HTML 执行
  的风险。现改为 `textContent` / `.text()`，并说明为纯文本渲染。删除与查询请求的
  `domain`/`name` 改为对象编码（jQuery 自动 `encodeURIComponent`），特殊字符不再截断
  请求；`domainDig` 的空值判断由「拼接后的 `.` 恒真」改为校验域名主体。
- 分页列表总数恒为 0：`records.dao.php` 与 `slaves.dao.php` 的 `PageList` 方法把 `$count`
  声明成了值参数，控制器传入的引用在函数返回时被丢弃，列表能显示但页码始终是 `0/0`，
  翻页链接失效。现改为 `&$count`，与 `domains/servers/views` 一致。
- 排序参数可让整页 SQL 报错：`DAO::selectPage` 直接把 `$order_field` 拼进
  `ORDER BY` 反引号，若请求传入映射表以外的字段（如 `?order=xxx`）会得到空标识符
  `` ORDER BY `` ``，SQLite 语法错误导致列表空白；传入数组还会触发「Illegal offset
  type」。现按 `MAP_ARR` 白名单校验，非法字段忽略排序；`page/page_count` 统一夹到
  `>=1`，空列表时不再产生负 `LIMIT` 偏移。
- 管理端 DNS 记录 / 从服务器列表的排序参数名拼写为 `roder`（模板提交的是 `order`），
  排序从未生效；同时 `$where_arr[...]` 在无筛选条件时分页会读取 `null` 数组下标、
  空结果集时 `ceil(0/N)=0` 把页码回填成 0。现统一参数名、以 `is_array`/`isset`
  兜底，并把总页数与当前页夹到 `>=1`。
- 服务器列表在没有任何数据时对 `select()` 返回的 `false` 直接 `count()` / `foreach`，
  PHP 8 下会告警；引用遍历后也未 `unset($li)`。现先归一为数组并断开引用。
- 流量排行页在库中无记录时访问 `$flows[0]['t']`，触发未定义偏移告警；站点/管理端流量页
  对 `$_REQUEST['t']` 未判空即用于 `switch`。现统一用 `filterParam` 取标量并给出默认值，
  空结果回填空字符串。
- 在线文件管理分片上传不再直接 `fopen($target, 'wb')`：旧实现一旦分片缺失或写入失败，
  目标文件已被截断成半截且无法回滚（同名旧文件永久丢失）。现先合并到同目录随机临时
  文件，全部成功后再 `rename` 原子替换，失败即清理；同时给分片总数加上限。
- 打包（compress）拒绝向已存在的同名 zip 追加：7z 的 `a` 子命令会更新旧归档，导致新包
  残留上一次的文件；包名清洗对 `preg_replace` 在非 UTF-8 输入下返回 `null` 做兜底，
  避免写出名为 `.zip` 的畸形文件。
- 解压（extract）临时目录由 `md5(路径+微秒)` 改为 CSPRNG 随机名并先 `mkdir` 占位：
  站点用户可在自己目录预置同名符号链接，诱导面板（root）把解压内容写到目标目录之外。
  占位失败（已存在/为链接）即拒绝解压。
- `webftp.lib.php` 的 `myrmdir()` 用 `is_dir()` 判断子项，会跟随符号链接递归删除：
  站点用户预置 `evil -> /etc`（或任意宿主目录）后，管理员在面板删除站点目录即可能
  以 root 清空链接目标。现先判 `is_link()` 只删除链接本身；`mycopydir()` 同步跳过符号
  链接，避免把 `/etc/shadow` 等目标内容复制到可读位置。两者均补了真实文件系统回归测试。
- WHM 迁移下载接口 `migrate_down` 的 `f` 参数直接拼接 tmp 路径，构造 `../` 即可读取
  任意文件；现用 `basename` 折叠路径并拒绝空名 / `.` / `..` / NUL。迁移类接口的账号名
  统一走 `whm_safe_vhost_name` 白名单（与站点名规则一致），避免压缩包与临时文件被写到
  tmp 目录之外。
- WHM `getVh` 隐藏口令分支误写 `unset($row['gid'])`（`$row` 未定义），`gid` 仍随响应
  下发；改为 `unset($vh['gid'])`，`showpasswd` 判空改用 `empty()`。`listVh` /
  `list_vhost` / `migrate_list_product` 的 `count(...) < 0` 在返回 false 时于 PHP 8 抛
  `TypeError`，改为 `is_array()` 判断并兜底空列表。
- 站点 IP 黑名单入库前校验 IP / CIDR（IPv4/IPv6），与页面提示的 `192.168.0.1/24`
  一致；`life_time` 缺省或非正数时过期时间归一为 0（永久），不再把负值写入封禁链表。
- 清理多处 `count($x) < 0` 的无效判断（`shell.api`、`api/control/migrate.ctl`、
  `admin/control/product.ctl`、`bind.api`、`vhost.dao`）：DAO 返回 false 时 PHP 8 会因
  `count(false)` 抛 `TypeError`。`bind.api` 生成 DNS key 的失败分支还写成
  `$out === false && count($out) < 0`（左真右必炸），改为 `||` 并补空数组判断；
  BIND 状态 / 密钥探测的空输出判断由恒假的 `< 0` 修正为 `=== 0`。
- 站点计划任务的 `time` 属性存在 XML 注入（越权）：`min/hour/day/month/mday`
  来自站点用户请求且未校验，可闭合属性注入 `runas='system'` 等节点，从普通站点
  用户升级为容器内 root 命令执行。现按 crontab 字符白名单逐段校验，渲染时对
  `vhost` / `doc_root` 做 XML 转义，并跳过历史脏数据行。
- `runtime.php` `modlist()` 与 `dao.php` `now()` 中的 `defined(MODULE_DIR)` /
  `defined(DAO_SQLITE_DRIVER)` 把裸常量传给 `defined()`：PHP 8 下抛致命错误，
  PHP 7 下也因传入常量值而恒为 false（`now()` 从未返回预期的数据库时间表达式）。
  统一改为传常量名字符串。
- 管理端「禁止 IP」新增 IP / CIDR（IPv4/IPv6）格式校验，`delip` 的 id 取整；
  批量导入过滤规则时把建表/建链移出循环，避免按行数线性放大 WHM 调用。
- 系统设置保存对 `name` / `sub` 做结构校验，拒绝非数组字段、未知分组与数组值，
  避免构造请求触发的未定义索引告警与配置写坏。
- 站点入口 `vhost/index.php` 对 `c` / `a` 做标量兜底并补默认 action；应用市场
  安装接口补齐 `..` 目录拒绝与 XML 属性转义，避免路径越界与响应节点注入。
- 备份 / 恢复 API 在对象析构时清除 `MYSQL_PWD` 进程环境变量，避免数据库口令在
  PHP-FPM 工作进程中跨请求残留；备份同时显式释放并发互斥锁句柄。
- 备份 / 恢复 API 记录进入时的进程工作目录并在析构时还原，避免 `chdir` 泄漏到
  后续请求或定时任务；清理过期备份时去掉了一次无必要的 `chdir`。
- MySQL 容器健康检查改用 `MYSQL_PWD` 传递口令，不再把明文口令固化进
  `docker inspect` 可见的 Healthcheck 配置与容器内 `mysqladmin` 的 argv。
- 站点发布状态文件改为临时文件 + 原子 `mv` 写入，监控与 `ep.sh status`
  并发读取时不会读到半截内容。
- 额外 PHP-FPM 容器增加 `pm.max_requests=500`（工作进程定期回收，避免长期运行
  内存缓慢增长）、`emergency_restart_threshold`（连续崩溃自愈）与
  `process_control_timeout`（重载/停止时平滑收尾），并开启 `catch_workers_output`。
- 可选 Docker Socket 代理增加 `no-new-privileges`、内存 / PID 上限与日志轮转，
  避免代理进程自身成为资源耗尽或提权放大点。
- WebDAV 远程备份默认校验 TLS 证书（此前无条件 `SSL_VERIFYPEER=false`，备份数据
  与账号凭据可能被中间人截获）；自签证书需在备份配置中显式勾选“允许自签证书”，
  证书校验失败时返回可操作的错误提示。
- 文件管理写入拒绝目标是符号链接的路径，防止站点用户在自己目录预置链接、诱导
  面板（root）把上传/编辑内容写穿到站点目录之外。
- PHP 扩展探测缓存、PHP 版本缓存与分片上传临时目录从 `/tmp` 可预测路径迁至
  `safe_dir/.ep-cache`（0700），避免站点用户预置同名目录/符号链接读取或篡改。
- `upgrade.sh` 健康检查改为 `|| HC_RC=$?` 捕获：此前 `set -e` 下健康检查失败会
  直接退出，跳过端口回退探测与 rollback，可能把不健康版本留在线上。
- `kangle/entrypoint.sh` 将默认证书生成、acme 续签 cron、sync_flow cron、geo
  种子写入、pure-ftpd 启动等非关键步骤改为失败仅告警，避免单点故障阻断容器启动。
- ACME / 后台上传 / 面板级证书私钥写入后统一 `0600`（默认 umask 会落成 `0644`，
  同机其它站点用户可读）；启动时顺带修正历史 `server.key` / `default_ssl.key` 权限。
- CLI 入口 `framework/shell.php`、`crontab.php`、`cronresync.php` 在引导
  `runtime.php` **之前**直接拒绝非 CLI 请求（403），不再依赖 `register_argc_argv`
  与 `$_REQUEST` 的组合判断，避免被 HTTP 触发。
- `lib/mysql.sh` 口令重置时按 compose 服务名 `mysql` 停机（此前写 `mysql8`
  是容器名，compose stop 必然失败后依赖 docker 兜底）。
- 登录节流目录在 `safe_dir` 缺失时改为按进程 uid 隔离的私有目录，并校验父/子
  目录属主，避免 `/tmp` 下被站点用户预置同名目录伪造锁定或清零失败计数；
  计数文件在 `fopen` 后立即 `chmod 0600`（不再等写入完成）。
- 管理端 / 用户端验证码改为严格字符串比较（`!==` + `is_scalar`），消除
  `"0123"` 与 `"123"` 数值相等绕过及数组入参告警；验证码改为一次性使用，
  校验后立即从会话作废，避免解出一次后被反复重放。
- 节点保存时生成的 phpMyAdmin `config.inc.php` 写入后收紧为 `0600`（含 MySQL
  账号与 blowfish secret）；生成前对 `db_host` 做字符白名单、`db_port` 取整，
  避免异常值破坏模板生成的 PHP 语法。
- 网页 FTP（vhost）文件操作增加符号链接穿越防护：`getphyfile` 解析 `realpath`
  后要求仍在站点根目录内（新建文件校验父目录），阻断站点用户预置
  `x -> /vhs/kangle/...` 后跨站点/跨目录读取或覆盖。
- 站点日志目录 `<站点根>/logs` 在网页 FTP 内改为只读：编辑、删除、重命名、
  上传、复制/剪切与打包/解包写入一律拒绝，避免站点用户篡改自己的访问日志
  （审计依据）；下载/查看不受影响。下载响应头的文件名补引号，避免含空格或
  分号的名字被截断。
- 在线文件管理打包命令在文件名前加 `--` 终止 7z 开关解析，并对归档名去掉首尾
  `.-`，阻断以 `-` 开头的文件名/归档名被当作 7z 选项（如 `-o` 指定输出目录）。
- 流量排行（日志分析）`getAll` 的 `limit` 条数改为 `intval` 并按 1..25 兜底，
  管理端 `count` 参数同步取整；用户端流量图在 `t` 非法时直接返回，不再带着
  未赋值变量渲染模板。
- Webalizer 日志分析目录 `mkdir` 权限由十进制 `700` 修正为 `0700`。
- 站点端 SSO（`vhost/control/sso.ctl.php`）与 admin 端对齐：`sess_key` 改为
  CSPRNG 32 位并轮换会话 ID；`_safeSsoRedirect` 增加控制字符/反斜杠/`//host`
  拦截与主机名大小写归一，修复可被用于钓鱼的开放重定向；签名参数强制标量化。
- 移除 `srand()` 对进程级随机种子的污染（迁移、`shell.api` 同步流量），
  `WhmCall` 签名随机数与 `shell.api` 请求 nonce 改用 `random_int`。
- Kangle `config.xml` 启动后强制 `chmod 600`，并移除仓库文件的可执行位；避免宿主
  多用户环境读取明文管理员口令。
- `vhs.db` 启动及每次连接时收紧为 `0600`（含 WAL/journal），避免宿主多用户读取口令
  哈希、站点数据与远程备份凭据；同时启用 `PRAGMA secure_delete`，删除后覆盖空闲页。
- `vhs.db` 启用 WAL 日志模式，面板 Web、crond 与 FTP 并发访问时读不阻塞写，
  降低 `database is locked` 与请求排队；WAL 文件沿用同一 `0600` 权限。
- 额外 PHP-FPM 容器增加 `pids_limit: 4096`，与 Kangle / MySQL 一致，防止进程耗尽；
  自动更新日志创建后收紧为 `0600`。
- 自动更新即使代码已是最新也会补跑官网发布，上一次发布失败可在次日自动恢复。
- `site-sync` 无差异时直接返回，不再重复备份或写入；`--check` 比较失败会明确报错，
  避免把无法比较误报为“已是最新”。
- `site-sync` 备份创建后立即校验；回滚先解压到临时目录，成功后才替换目标，
  防止备份损坏时清空现有站点。
- DNS 凭据主密钥改为独占创建，并发首次保存不会各自生成不同密钥；临时 `umask`
  用完立即恢复，避免污染后续请求创建的上传文件/目录权限。
- 托管站点 PHP 会话 Cookie 增加 `SameSite=Lax`；自动更新状态文件改为原子写入，避免
  并发读取到半截状态。
- DA API 鉴权缺口：`CMD_API_MODIFY_USER` 未调用 `checkAuth()`，未授权请求可直接修改站点
  产品；`CMD_API_MANAGE_RESELLER_PACKAGES` / `CMD_ACCOUNT_RESELLER` 同步补鉴权；登录与
  改包关键参数改为标量校验，畸形数组输入不再触发警告或 500。
- API 通信安全码校验统一改用 `hash_equals` 并强转标量，消除 `==` 的逐字节短路与
  `0e` 魔术哈希类型混淆；`api/index.php` 与 `api/control/migrate.ctl.php` 同步修复。
- 用户端 PHP 设置保存改为临时文件 + `rename` 原子替换，失败时明确提示；站点名校验
  路径分隔符与 `..`，避免 per-site ini 路径越界或写入中断导致 PHP 启动失败。
- `entrypoint.sh` 使用 `curl | sh` 安装 acme.sh → 固定版本 + sha256 校验。
- `getRoles()` / `getRole()` 在未登录或角色缺失时不再触发 undefined index 警告。
- 容器入口旧 sed 注入在口令含 `&`、`'`、`|` 时会破坏 `config.xml` / `node.cfg.php`
  的问题；MySQL 等待口令也不再拼进 `php -r` 源码与进程命令行。
- CDN 同步：修复 `sync` 在仅清理缓存时引用未初始化 `$lvhs`、空主机名触发
  `$name[0]` 警告、`sync_node_vhost` 未初始化 `$sync/$del/$url`、副节点缺站点时
  读取未定义索引等问题；节点状态写回统一按 `name` 而非 `host`。
- CDN 流量：`dump_flow` 空行 / 少列 / 非 `@node:user` 格式不再产生 PHP 警告。
- `cdn.api.php` 中 `sync_vhost_domain` / `sync_vhost_access` 把 `WhmCall` 对象当
  URL 传给 `file_get_contents` 的旧 bug，改为走 `makeEpanelWhm` + `callEpanel`；
  `sync_vhost_access` 补上缺失的 base64 编码。
- 面板 38 处 `define(CONST, ...)` 未加引号（PHP 8 会致命）统一修正。
- 会话启用 `use_strict_mode`；口令/流水号改用 CSPRNG。
- SQLite 连接设置 `busy_timeout=5000`。
- 修复 `dispatch` / `checkIfActive` / `is_mobile_request` / `out_error` 未定义索引。
- `db_escape()` 由「无返回值的 HTML 转义」修正为「返回单引号翻倍的 SQL 转义」。
- DAO `FIELD_TYPE_DATETIME` 仅放行数据库时间表达式，其余按字符串转义。
- `ORDER BY` 增加 `safeOrder()` 白名单，非法排序回落到默认值。
- 修复审计脚本分隔符缺陷：正则内含 `|` 导致高危规则被截断（php8/sql/exec 三处）。
- `utils.api.php` 的 WINDIR 命令拼接统一 `escapeshellarg`。
- `sysinfo.lib.php` 用动态属性访问替代 `eval`，并对属性名做标识符校验。
- zip 解压增加 zip-slip 预校验与解压后符号链接检测；上传导入增加 `is_uploaded_file` 校验。
- 面板全局增加 `X-Content-Type-Options` / `X-Frame-Options` / `Referrer-Policy` 安全响应头。
- 系统适配层扩展至 deb / rhel / suse / arch / alpine，覆盖麒麟、统信、龙蜥、
  OpenCloudOS、openEuler、TencentOS、阿里云 Linux 等国产衍生。
- Docker 官方仓库不可用时自动回退发行版仓库；Compose 门禁兼容 `docker-compose` v1。
- `mirror.sh` 复用 `lib/os.sh` 家族识别，消除两份检测逻辑；国产衍生 Docker 源
  按兼容大版本映射到 `centos/{7,8,9}`。
- 安装前新增宿主预检：架构、容器内环境、内核、内存、磁盘、init 与端口占用。
- 修正 `define(TPL_ROOT)` 常量名与重复拼接的页面标题。

## [2.6.30]

- 基线版本（见仓库历史提交）。
