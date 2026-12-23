# 第151轮全站综合审计与优化实施计划

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 在保留现有工作成果的前提下，完成 NextPanel 第151轮安全、可靠性、性能、兼容性和 UI 综合审计，并以可复现测试证据完成发布复核。

**Architecture:** 先隔离并验证当前工作树中的遗留差异，再按“边界安全 → 请求可靠性/并发 → 公共 UI → 回归验证”的顺序实施。每个实际缺陷都用最小修改修复，并在现有测试体系中补充针对性断言；不新增运行时依赖、不进行无关重构。

**Tech Stack:** PHP 7.4/8.4、原生 JavaScript、Shell、MySQL、Kangle、Makefile 离线测试。

---

### Task 1: 建立工作树与遗留差异基线

**Files:**
- Inspect: `CHANGELOG.md`
- Inspect: `Makefile`
- Inspect: `tests/kangle-test.sh`
- Inspect: `data/kangle/nodewww/webftp/framework/api/admincron.api.php`
- Inspect: `data/kangle/nodewww/webftp/framework/api/shell.api.php`
- Inspect: `tests/php/round149_audit_hardening_test.php`

- [ ] **Step 1: 记录分支、远程和工作树状态**

Run: `git status --short --branch && git log -5 --oneline --decorate && git diff --name-status`

Expected: 明确 HEAD、`origin/main` 的关系，以及遗留修改/删除/未跟踪文件清单；不直接重置或覆盖任何差异。

- [ ] **Step 2: 对每个遗留差异做语义归属检查**

Run: `git diff -- CHANGELOG.md Makefile tests/kangle-test.sh data/kangle/nodewww/webftp/framework/api/admincron.api.php data/kangle/nodewww/webftp/framework/api/shell.api.php tests/php/round149_audit_hardening_test.php`

Expected: 判断每项差异是已完成工作、误删、还是第151轮需要继续验证的内容；如差异无内容或仅因索引/工作树状态造成，使用 `git diff --raw` 和 `git show HEAD:<path>` 复核。

- [ ] **Step 3: 建立可回滚的基线提交或保留清单**

Run: `git diff --check && git status --porcelain=v1`

Expected: 差异无空白错误；保留用户已有修改，不执行 `reset --hard`、`checkout --` 或删除未跟踪文件。

- [ ] **Step 4: 提交本轮设计与计划文件**

Run: `git add docs/superpowers/specs/2026-12-23-round151-full-audit-design.md docs/superpowers/plans/2026-12-23-round151-full-audit.md && git commit -m "docs(round151): add implementation plan"`

Expected: 仅提交设计与计划文档，遗留业务差异不被混入。

---

### Task 2: 建立现有测试和静态审计基线

**Files:**
- Inspect: `Makefile`
- Inspect: `tools/php8-audit.sh`
- Inspect: `tools/sql-audit.sh`
- Inspect: `tools/exec-audit.sh`
- Test: `tests/php/*.php`, `tests/*.sh`

- [ ] **Step 1: 运行纯 PHP 回归**

Run: `make php-test`

Expected: 命令完整结束并返回退出码 0；记录 PASS 数量和任何失败测试的完整文件名。

- [ ] **Step 2: 运行 UI、Kangle 和平台离线夹具**

Run: `make ui-test && make kangle-test && make platform-test`

Expected: 每个目标完整结束并返回 0；如单项失败，先保存失败断言，再进入对应模块修复，不用重复盲跑替代分析。

- [ ] **Step 3: 运行静态安全与兼容审计**

Run: `make php-lint php8-audit sql-audit exec-audit`

Expected: PHP 语法和高危静态审计返回 0；工具缺失时记录实际跳过原因，不报告为通过。

- [ ] **Step 4: 保存基线结果**

Run: `git status --short && git diff --check`

Expected: 测试不产生受控源文件修改；若生成缓存，只清理明确的运行期产物，不删除用户文件。

---

### Task 3: 定向审计管理员目标、重定向、路径和命令边界

**Files:**
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/framework/lib/urlguard.php`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/framework/api/remotestorage.api.php`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/framework/api/notify.api.php`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/framework/api/healthprobe.api.php`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/framework/api/admincron.api.php`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/framework/api/restore.api.php`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/framework/api/shell.api.php`
- Test: `tests/php/round151_audit_hardening_test.php` (create only when a defect is confirmed)

- [ ] **Step 1: 搜索外部请求和命令入口**

Run: `grep -RInE "CURLOPT_FOLLOWLOCATION|follow_location|stream_get_contents|curl_exec|shell_exec|exec\(|system\(|passthru\(" data/kangle/nodewww/webftp/framework data/kangle/nodewww/webftp/admin data/kangle/nodewww/webftp/vhost`

Expected: 形成入口清单，并逐项确认是否已有 URL/协议/主机、超时、响应体、重定向、参数白名单和错误脱敏保护。

- [ ] **Step 2: 只针对真实缺口先写失败回归**

Run: `php tests/php/round151_audit_hardening_test.php`

Expected: 新增测试在缺陷修复前能稳定复现失败；若没有真实缺口，不创建空测试文件。

- [ ] **Step 3: 实施最小边界修复**

要求：复用现有 `urlguard`、路径保护、事务和审计函数；不新建一次性工具类。不改变合法内网管理目标、既有 API 返回结构或 PHP 7.4 语法。

- [ ] **Step 4: 运行定向回归与 PHP 语法检查**

Run: `php tests/php/round151_audit_hardening_test.php && php -l <每个修改过的PHP文件>`

Expected: 新增回归全通过，修改过的 PHP 文件全部语法通过。

---

### Task 4: 定向审计请求可靠性、批量操作、分页和写入一致性

**Files:**
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/framework/api/*.php`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/framework/dao/*.dao.php`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/admin/view/default/**/*.html`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/vhost/view/default/**/*.html`
- Test: `tests/php/round151_audit_hardening_test.php` or existing focused test files

- [ ] **Step 1: 检查请求超时、Abort、按钮恢复和部分失败反馈**

Run: `grep -RInE "timeout|AbortController|ajaxPrefilter|disabled|loading|showMsg|epToast|ep_post_json" data/kangle/nodewww/webftp/style data/kangle/nodewww/webftp/admin data/kangle/nodewww/webftp/vhost`

Expected: 长请求有显式合理上限，失败/超时路径恢复按钮和弹层状态；不把永久等待、重复提交或吞错当作正常行为。

- [ ] **Step 2: 检查批量请求和分页是否有重复放大**

Run: `grep -RInE "each\(|forEach\(|setInterval|setTimeout|pagelist|countAll|getPage|_ep_batch_run" data/kangle/nodewww/webftp/admin data/kangle/nodewww/webftp/vhost data/kangle/nodewww/webftp/framework`

Expected: 对批量检测、绑定、列表和轮询确认请求数量有上限、分页有边界、空数据和截断有反馈。

- [ ] **Step 3: 检查事务/原子写入和删除失败回滚**

Run: `grep -RInE "begin|commit|rollback|rename\(|tempnam|flock|UPDATE.*active|unlink\(" data/kangle/nodewww/webftp/framework`

Expected: 关键配置、锁、日志和 active 状态更新不会留下半成品；删除关联数据失败时保留可恢复状态。

- [ ] **Step 4: 对确认的缺陷写回归并修复**

要求：测试覆盖空输入、超时/失败、部分成功、分页边界和并发写入中实际发现的行为；不要添加只验证实现字符串而不验证结果的断言。

- [ ] **Step 5: 运行相关回归**

Run: `make php-test && make ui-test`

Expected: 纯 PHP 与 UI 回归完整通过。

---

### Task 5: 公共壳层与高频页面 UI/兼容性复核

**Files:**
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/style/common.js`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/style/csrf.js`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/style/dialog.js`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/style/public.js`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/admin/view/default/common/*.js`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/vhost/view/default/common/*.js`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/admin/view/default/**/*.html`
- Inspect/Modify only if reproduced: `data/kangle/nodewww/webftp/vhost/view/default/**/*.html`
- Test: `tests/ui-test.sh` and focused PHP/static tests

- [ ] **Step 1: 检查公共提示、动态 DOM、表单转义与焦点行为**

Run: `grep -RInE "alert\(|\.html\(|innerHTML|outerHTML|on[a-z]+=|focus\(|aria-|csrf-token" data/kangle/nodewww/webftp/style data/kangle/nodewww/webftp/admin data/kangle/nodewww/webftp/vhost`

Expected: 用户可控文本不直接进入 HTML 上下文；提示统一经过现有 Toast/净化路径；弹层关闭后焦点可回归；关键控件有可读的 ARIA 状态。

- [ ] **Step 2: 检查窄屏和 reduced-motion 路径**

Run: `grep -RInE "@media|prefers-reduced-motion|backdrop-filter|transform|content-visibility" data/kangle/nodewww/webftp/style data/kangle/nodewww/webftp/admin data/kangle/nodewww/webftp/vhost`

Expected: 关键页面在窄屏不出现操作区域被遮挡；减弱动画时不依赖动画完成事件才能恢复状态。

- [ ] **Step 3: 仅对确认问题增加最小修复和静态回归**

要求：沿用当前 CSS 变量、Toast、CSRF、请求回退和净化约定；不引入框架或构建产物。

- [ ] **Step 4: 运行 UI 回归**

Run: `make ui-test`

Expected: UI 夹具完整通过，且 `git diff --check` 无错误。

---

### Task 6: 浏览器视觉与交互验证

**Files:**
- Inspect: actual local web entry point discovered from repository and test environment
- Evidence: browser screenshots/observations, no source changes unless a defect is reproduced

- [ ] **Step 1: 检查可用浏览器后端**

Run: 使用已授权的浏览器自动化能力打开本地入口，验证管理端首页、列表/表单、弹层和错误状态。

Expected: 至少观察桌面宽度、窄屏宽度、加载中、成功、失败/超时和弹层关闭后的焦点状态。

- [ ] **Step 2: 若浏览器后端可用，记录视觉问题并回到 Task 5 修复**

要求：只修复能在浏览器中复现的问题，并重新执行同一流程验证；不以截图存在替代功能测试。

- [ ] **Step 3: 若浏览器后端不可用，记录阻断证据**

Expected: 最终报告明确说明浏览器视觉验证是 BLOCKED，并列出已执行的离线 UI 测试；不得宣称真实视觉通过。

---

### Task 7: 全量验证、变更记录与发布复核

**Files:**
- Modify: `CHANGELOG.md`
- Inspect: `Makefile`
- Inspect: all files changed in this round

- [ ] **Step 1: 运行全量可用检查**

Run: `make php-test && make ui-test && make kangle-test && make platform-test && make lint`

Expected: 每个命令都完整返回 0；环境缺少 Docker、PHP、ShellCheck 或其他工具时，记录准确的跳过信息和未验证范围。

- [ ] **Step 2: 运行完整测试入口并保留退出码**

Run: `make test; rc=$?; printf 'make test exit=%s\n' "$rc"; exit "$rc"`

Expected: 只有实际退出码为 0 才报告 `make test` 通过；超时、被推入后台或输出不完整均报告为未完成。

- [ ] **Step 3: 更新 CHANGELOG**

要求：在 `[Unreleased]` 顶部新增第151轮条目，只记录真实修改、真实测试结果和真实验证限制；不写入未验证的通过结论。

- [ ] **Step 4: 审查最终差异**

Run: `git diff --check && git diff --stat && git status --short --branch`

Expected: 无意外文件、无密钥/运行期产物、无删除用户修改；测试文件已接入 `Makefile`，文档与代码范围一致。

- [ ] **Step 5: 提交并推送**

Run: `git add <本轮明确修改文件> && git commit -m "fix(round151): complete full audit hardening" && git push origin main`

Expected: 提交只包含本轮明确修改和已核验的必要遗留修复；推送成功后用 `git status --short --branch` 确认与远程同步。

- [ ] **Step 6: 发布复核**

Run: `git log -3 --oneline --decorate && git status --short --branch`

Expected: HEAD、`origin/main` 和工作树状态清晰；最终报告按“已修改 / 已运行并通过 / 跳过或阻断”三类列出证据。

---

## 自审结果

- 设计规格中的安全边界对应 Task 3；可靠性、性能和并发对应 Task 4；UI 与兼容性对应 Task 5；浏览器限制对应 Task 6；验证和发布复核对应 Task 7。
- 计划不预设必然存在缺陷；只有定向审计复现问题才修改代码或创建 round151 测试，避免无依据重构。
- 所有文件路径、命令和验收条件均已明确；未使用 TBD/TODO 等占位要求。
