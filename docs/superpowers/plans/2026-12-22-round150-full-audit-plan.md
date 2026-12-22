# 第150轮全页面深度审计与优化实施计划

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 在第149轮基础上，以兼容、不引入运行时依赖为前提，完成 NextPanel 全部页面的公共 UI/渲染统一、页面业务缺陷修复、安全可靠性与性能加固，并用源码、Kangle、全量回归和浏览器验证确认结果。

**Architecture:** 采用公共基础层优先、页面调用链分组审计、测试驱动的增量修复。先固定公共模板/CSS/JS 的状态与渲染契约，再按管理端与 Vhost 页面调用链检查控制器、API、DAO 和模板输出；每项可确认缺陷都由最小回归断言锁定，避免全仓库无差别重构。

**Tech Stack:** PHP 7.4/8.4、MySQL、Kangle、Smarty、jQuery、原生 JavaScript/CSS、Bash、现有 Makefile 回归测试。

---

## 文件与职责边界

- 管理端公共壳层：`data/kangle/nodewww/webftp/admin/view/default/common/head.html`、`foot.html`
- Vhost 公共壳层：`data/kangle/nodewww/webftp/vhost/view/default/common/head.html`、`foot.html`
- 公共样式：`data/kangle/nodewww/webftp/style/ep-theme.css`
- 公共请求/表单工具：`data/kangle/nodewww/webftp/style/public.js`、`common.js`
- 公共页面业务脚本：`data/kangle/nodewww/webftp/admin/view/default/scripts/func.js`、`common/product.html`
- 代表性公共页面：`admin/view/default/servers/pagelist.html` 与全量模板目录
- 页面直接服务端入口：`admin/control/`、`vhost/control/` 中与模板调用链对应的控制器和 API
- 轮次回归：`tests/php/round150_audit_hardening_test.php`、`Makefile`、`tests/kangle-test.sh`
- 版本记录：`CHANGELOG.md`
- 视觉验证：`.superpowers/brainstorm/` 仅作为浏览器验证素材，不进入生产路径

## 执行规则

- 每个任务先写能复现目标行为的源码回归断言，确认断言在修复前失败，再做最小实现，最后运行对应测试。
- 不改变现有 URL、接口协议、权限模型和业务语义；仅修复能由源码或可复现行为确认的缺陷。
- 不增加新的运行时依赖，不把测试/视觉 companion 代码加载到生产页面。
- 任何涉及用户输入、模板输出、外部目标、批量请求、分页、写入并发或日志的修改都必须保留边界上限、权限、转义和缓存隔离。
- 每个独立任务完成后提交一次小提交，提交前运行任务级测试。

### 任务 1：建立第150轮回归基线与全量页面清单

**Files:**
- Modify: `tests/php/round150_audit_hardening_test.php`
- Modify: `Makefile: php-test 链`
- Modify: `tests/kangle-test.sh`

- [ ] **Step 1: 盘点所有公共入口和页面模板**

运行：

```bash
find data/kangle/nodewww/webftp/admin/view/default data/kangle/nodewww/webftp/vhost/view/default -type f \( -name '*.html' -o -name '*.js' \) | sort > /tmp/nextpanel-round150-pages.txt
```

预期：生成完整模板/脚本清单；清单只用于审计，不加入仓库。

- [ ] **Step 2: 编写轮次回归测试骨架**

新建 `tests/php/round150_audit_hardening_test.php`，按 round149 测试模式定义 `r150_check()`，读取公共模板、CSS、JS、Makefile 和 Kangle 测试文件；先加入以下必须存在的基线断言：公共头尾存在、主题 CSS 存在、公共请求工具存在、`ep_alert` 存在、`php-test` 注册点存在。

- [ ] **Step 3: 运行新测试确认基线可执行**

运行：

```bash
php tests/php/round150_audit_hardening_test.php
```

预期：输出 `Result: ... PASS, 0 FAIL`；若某个基线断言不成立，先按当前代码修正断言对象，不修改业务代码。

- [ ] **Step 4: 将测试接入 Makefile 与 Kangle 测试**

在 `Makefile` 的 `php-test` 链中加入：

```make
php tests/php/round150_audit_hardening_test.php && \
```

在 `tests/kangle-test.sh` 增加对应源码存在性断言，确保轮次测试未被遗漏。

- [ ] **Step 5: 提交基线测试**

运行：

```bash
make php-test
```

预期：既有轮次和第150轮基线测试全部通过；然后提交：

```bash
git add tests/php/round150_audit_hardening_test.php Makefile tests/kangle-test.sh
git commit -m "test(round150): add full audit regression baseline"
```

### 任务 2：统一管理端与 Vhost 公共壳层

**Files:**
- Modify: `data/kangle/nodewww/webftp/admin/view/default/common/head.html`
- Modify: `data/kangle/nodewww/webftp/admin/view/default/common/foot.html`
- Modify: `data/kangle/nodewww/webftp/vhost/view/default/common/head.html`
- Modify: `data/kangle/nodewww/webftp/vhost/view/default/common/foot.html`
- Modify: `data/kangle/nodewww/webftp/style/ep-theme.css`
- Test: `tests/php/round150_audit_hardening_test.php`

- [ ] **Step 1: 为公共壳层写失败断言**

在轮次测试中加入源码断言，要求两套 `head.html` 都有 viewport、CSRF 元信息、可见焦点/导航语义入口；两套 `foot.html` 都能安全收尾；主题 CSS 有统一 focus-visible、窄屏容器、表格横向滚动和 reduced-motion 规则。禁止以页面内重复样式替代公共规则。

- [ ] **Step 2: 运行轮次测试确认缺口**

运行：

```bash
php tests/php/round150_audit_hardening_test.php
```

预期：新增断言对缺失规则报 FAIL，并明确文件与断言名称。

- [ ] **Step 3: 做最小公共壳层修改**

在现有 CSS/模板结构内补齐缺失的语义类和响应式规则；复用现有主题变量，不引入新框架；保持原有 Smarty include、控制器参数、URL、CSRF 输出和导航逻辑不变。为动态状态保留文本可读内容，避免仅依赖颜色或图标。

- [ ] **Step 4: 运行公共层测试**

运行：

```bash
php tests/php/round150_audit_hardening_test.php
make ui-test
```

预期：轮次断言和 UI 静态回归通过。

- [ ] **Step 5: 提交公共壳层**

```bash
git add data/kangle/nodewww/webftp/admin/view/default/common data/kangle/nodewww/webftp/vhost/view/default/common data/kangle/nodewww/webftp/style/ep-theme.css tests/php/round150_audit_hardening_test.php
git commit -m "fix(round150): unify shared panel layout and states"
```

### 任务 3：统一公共请求、表单、提示和焦点行为

**Files:**
- Modify: `data/kangle/nodewww/webftp/style/public.js`
- Modify: `data/kangle/nodewww/webftp/style/common.js`
- Modify: `data/kangle/nodewww/webftp/admin/view/default/scripts/func.js`
- Modify: `data/kangle/nodewww/webftp/admin/view/default/common/product.html`
- Test: `tests/php/round150_audit_hardening_test.php`

- [ ] **Step 1: 写公共脚本行为断言**

断言公共 POST/JSON 工具在请求前能锁定提交控件、在成功/失败后恢复可操作状态、错误路径统一进入现有 Toast/提示机制；断言 `ep_alert` 使用现有 `window.epToast`；禁止新增裸 `alert()`、将不可信内容作为 HTML 插入或把响应错误原文直接显示给用户。

- [ ] **Step 2: 运行测试确认现状**

```bash
php tests/php/round150_audit_hardening_test.php
```

预期：缺失或违规模式明确失败。

- [ ] **Step 3: 修复公共脚本中的重复提交与状态恢复**

沿现有 `epPost()`、`ep_post_json()`、`ep_submit_form()` 和 `ep_alert()` 调用链实现最小修改：请求中禁用当前提交入口并保留原文本，请求结束无论成功失败都恢复；成功和失败只通过现有提示路径反馈；不改变接口参数和既有回调契约。涉及动态文本统一使用文本 API 或已有安全转义方式。

- [ ] **Step 4: 运行脚本静态与 UI 回归**

```bash
php tests/php/round150_audit_hardening_test.php
make ui-test
```

预期：所有公共脚本断言通过，既有 UI 测试不回归。

- [ ] **Step 5: 提交公共交互层**

```bash
git add data/kangle/nodewww/webftp/style/public.js data/kangle/nodewww/webftp/style/common.js data/kangle/nodewww/webftp/admin/view/default/scripts/func.js data/kangle/nodewww/webftp/admin/view/default/common/product.html tests/php/round150_audit_hardening_test.php
git commit -m "fix(round150): harden shared form and feedback flows"
```

### 任务 4：审计管理端核心页面调用链

**Files:**
- Modify as needed: `data/kangle/nodewww/webftp/admin/view/default/**/*.html`
- Modify as needed: `data/kangle/nodewww/webftp/admin/control/index.ctl.php`
- Modify as needed: `data/kangle/nodewww/webftp/admin/control/filemanager.ctl.php`
- Modify as needed: `data/kangle/nodewww/webftp/admin/control/nodes.ctl.php`
- Modify as needed: `data/kangle/nodewww/webftp/admin/control/vhostproduct.ctl.php`
- Modify as needed: `data/kangle/nodewww/webftp/admin/control/record.ctl.php`
- Modify as needed: `data/kangle/nodewww/webftp/admin/control/security.ctl.php`
- Test: `tests/php/round150_audit_hardening_test.php`

- [ ] **Step 1: 建立管理端逐页面审计断言**

按模板清单逐目录检查页面是否 include 公共壳层、用户可控文本是否使用上下文安全输出、写操作是否使用 CSRF/POST、列表是否使用已有分页/上限、批量入口是否有数量上限和逐项结果。把每个发现写成带路径的 `r150_check()`，不使用“页面看起来正常”作为断言。

- [ ] **Step 2: 先运行断言并记录真实缺口**

```bash
php tests/php/round150_audit_hardening_test.php
```

预期：只出现可由源码确认的缺口；删除无法证明业务规则的猜测性断言。

- [ ] **Step 3: 按调用链修复确认的缺陷**

从控制器权限/参数边界开始，再修复模板输出、前端请求参数、重复提交、分页边界、错误状态与重试恢复。每次只修改一个明确缺陷，保留现有控制器方法和响应格式；不通过前端校验代替服务端授权。

- [ ] **Step 4: 运行管理端回归**

```bash
php tests/php/round150_audit_hardening_test.php
make php-test
make ui-test
```

预期：新增断言、所有既有 PHP 测试和 UI 静态测试通过。

- [ ] **Step 5: 提交管理端修复**

```bash
git add data/kangle/nodewww/webftp/admin tests/php/round150_audit_hardening_test.php
git commit -m "fix(round150): audit admin pages and handlers"
```

### 任务 5：审计 Vhost 全量页面调用链

**Files:**
- Modify as needed: `data/kangle/nodewww/webftp/vhost/view/default/**/*.html`
- Modify as needed: `data/kangle/nodewww/webftp/vhost/control/index.ctl.php`
- Modify as needed: `data/kangle/nodewww/webftp/vhost/control/domain.ctl.php`
- Modify as needed: `data/kangle/nodewww/webftp/vhost/control/phpset.ctl.php`
- Modify as needed: `data/kangle/nodewww/webftp/vhost/control/rewrites.ctl.php`
- Modify as needed: `data/kangle/nodewww/webftp/vhost/control/certledger.ctl.php`
- Modify as needed: `data/kangle/nodewww/webftp/vhost/control/realip.ctl.php`
- Modify as needed: `data/kangle/nodewww/webftp/vhost/control/cdn.ctl.php`
- Test: `tests/php/round150_audit_hardening_test.php`

- [ ] **Step 1: 建立 Vhost 页面覆盖断言**

检查每个模板的公共头尾接入、表单 CSRF、写操作 POST、动态文本上下文转义、批量上限、列表分页和错误恢复；重点覆盖 `domain/addBatch()`、WebFTP、WebApp、流程、DNS 记录、证书、PHP 设置、重写和 CDN 页面。

- [ ] **Step 2: 运行断言确认真实缺口**

```bash
php tests/php/round150_audit_hardening_test.php
```

预期：输出可定位到具体模板/控制器的失败项。

- [ ] **Step 3: 修复 Vhost 页面与控制器缺陷**

沿页面调用链同步修复参数名不一致、重复提交、分页/批量边界、权限检查、状态反馈、异常恢复和不安全输出；保留第149轮 `addBatch()` 的已有上限、锁释放和逐项结果行为。

- [ ] **Step 4: 运行 Vhost 回归**

```bash
php tests/php/round150_audit_hardening_test.php
make php-test
make ui-test
```

预期：所有新增和既有回归通过。

- [ ] **Step 5: 提交 Vhost 修复**

```bash
git add data/kangle/nodewww/webftp/vhost tests/php/round150_audit_hardening_test.php
git commit -m "fix(round150): audit vhost pages and handlers"
```

### 任务 6：全量安全、性能与兼容性复核

**Files:**
- Modify as needed: 任务2–5涉及的文件
- Test: `tests/php/round150_audit_hardening_test.php`
- Test: `tests/kangle-test.sh`

- [ ] **Step 1: 对变更范围执行静态安全复核**

运行：

```bash
git diff --check HEAD~4..HEAD
php tests/php/round150_audit_hardening_test.php
```

检查未转义输出、裸 `alert`、不受限批量/读取、重复请求、敏感错误回显、权限只在前端校验和外部目标校验是否出现回归。

- [ ] **Step 2: 执行全量测试**

```bash
make php-test
make ui-test
make smoke
make test
```

预期：所有命令返回 0；记录真实输出，不以部分测试代替总测试。

- [ ] **Step 3: 执行兼容性检查**

运行：

```bash
bash tests/kangle-test.sh
php -l data/kangle/nodewww/webftp/admin/control/index.ctl.php
php -l data/kangle/nodewww/webftp/vhost/control/index.ctl.php
```

预期：Kangle 断言和 PHP 语法检查全部通过；不使用 PHP 8-only 语法。

- [ ] **Step 4: 提交复核修复**

若复核发现问题，先新增回归断言，再做最小修复并重复任务级测试；确认无问题后提交：

```bash
git add -u && git commit -m "fix(round150): close audit regressions"
```

### 任务 7：浏览器视觉与交互验证

**Files:**
- Create: `.superpowers/brainstorm/round150-visual-*.html`（仅验证素材，不加入提交）
- Modify as needed: 任务2–5涉及的生产页面文件

- [ ] **Step 1: 启动项目现有页面服务**

使用仓库已有启动方式，不改变生产配置；确认首页、列表、表单、弹窗、批量操作、错误状态和窄屏页面可访问。

- [ ] **Step 2: 验证公共布局和高频路径**

在浏览器中检查：导航展开/收起、焦点可见性、表格溢出、分页、表单提交锁定、Toast、空数据、错误重试、权限反馈、窄屏布局和 reduced-motion。每个问题记录到对应源码路径，不把视觉主观偏好当作业务缺陷。

- [ ] **Step 3: 修复浏览器可复现问题**

只修复能够复现且不改变业务语义的问题；为修复新增源码断言或测试，重新运行 `make ui-test` 和轮次 PHP 测试。

- [ ] **Step 4: 清理验证素材**

确认 `.superpowers/brainstorm/` 未被 `git add`，生产页面没有加载验证脚本；检查：

```bash
git status --short
```

预期：只剩预期的源码、测试、Makefile 和 CHANGELOG 改动。

### 任务 8：更新变更记录并完成交付

**Files:**
- Modify: `CHANGELOG.md`
- Modify: `tests/kangle-test.sh`（如最终新增断言尚未登记）

- [ ] **Step 1: 更新第150轮变更记录**

在 `[Unreleased]` 下记录实际完成的公共 UI、全页面审计、业务缺陷修复、安全/性能加固、测试与浏览器验证；只写已通过验证的事实，不写未实现承诺。

- [ ] **Step 2: 运行最终全量验证**

```bash
make test
bash tests/kangle-test.sh
git diff --check
```

预期：全部返回 0，工作区无空白错误。

- [ ] **Step 3: 复核最终 diff**

```bash
git status --short
 git diff --stat origin/main...HEAD
 git diff --name-only origin/main...HEAD
```

确认没有新运行时依赖、密钥、临时文件、视觉素材或无关重构。

- [ ] **Step 4: 提交并推送**

```bash
git add CHANGELOG.md tests/kangle-test.sh
 git commit -m "fix(round150): complete full panel audit and optimization"
 git push -u origin round150-full-audit
```

- [ ] **Step 5: 核验远端 CI**

使用仓库现有 CI 查询方式，确认第150轮提交对应的 5 个 job 均为 `success`；若失败，保留失败日志，针对根因新增测试并修复后重新验证，不重复提交无依据的绕过改动。
