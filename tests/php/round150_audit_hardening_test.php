<?php
/**
 * 第150轮：公共页面壳层、请求工具、主题样式和回归接线基线。
 */
error_reporting(E_ALL & ~E_USER_NOTICE);

$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';
$pass = 0;
$fail = 0;

function r150_src($path)
{
    return str_replace("\r\n", "\n", (string) @file_get_contents($path));
}

function r150_check($label, $actual, $expected = true)
{
    global $pass, $fail;

    if ($actual === $expected) {
        ++$pass;
        echo "[PASS] $label\n";
    }
    else {
        ++$fail;
        echo '[FAIL] ' . $label . ' expected=' . var_export($expected, true)
            . ' actual=' . var_export($actual, true) . "\n";
    }
}

$adminHead = r150_src($web . '/admin/view/default/common/head.html');
$vhostHead = r150_src($web . '/vhost/view/default/common/head.html');
$adminFoot = r150_src($web . '/admin/view/default/common/foot.html');
$vhostFoot = r150_src($web . '/vhost/view/default/common/foot.html');

r150_check('管理端公共头包含响应式 viewport 和 CSRF 元信息',
    strpos($adminHead, '<meta name="viewport"') !== false
    && strpos($adminHead, '<meta name="csrf-token"') !== false);
r150_check('Vhost 公共头包含响应式 viewport 和 CSRF 元信息',
    strpos($vhostHead, '<meta name="viewport"') !== false
    && strpos($vhostHead, '<meta name="csrf-token"') !== false);
r150_check('两套公共头对 CSRF token 做 HTML 转义并保留默认值',
    strpos($adminHead, 'content="{{$csrf_token|escape|default:\'\'}}"') !== false
    && strpos($vhostHead, 'content="{{$csrf_token|escape|default:\'\'}}"') !== false
    && strpos($adminHead, 'content="{{$csrf_token|default:\'\'}}"') === false
    && strpos($vhostHead, 'content="{{$csrf_token|default:\'\'}}"') === false);
r150_check('两套公共头提供无障碍页面数据属性',
    strpos($adminHead, 'data-a11y-skip=') !== false
    && strpos($adminHead, 'data-a11y-table=') !== false
    && strpos($vhostHead, 'data-a11y-skip=') !== false
    && strpos($vhostHead, 'data-a11y-table=') !== false);
r150_check('两套公共头对动态主题 URL 做 HTML 转义',
    strpos($adminHead, 'href="{{$ep_theme_url|escape}}"') !== false
    && strpos($vhostHead, 'href="{{$ep_theme_url|escape}}"') !== false
    && strpos($adminHead, 'href="{{$ep_theme_url}}"') === false
    && strpos($vhostHead, 'href="{{$ep_theme_url}}"') === false);
r150_check('两套公共头提供键盘直达链接和主内容地标',
    strpos($adminHead, 'class="ep-skip-link"') !== false
    && strpos($adminHead, 'id="epMainContent"') !== false
    && strpos($vhostHead, 'class="ep-skip-link"') !== false
    && strpos($vhostHead, 'id="epMainContent"') !== false);

$adminLogin = r150_src($web . '/admin/view/default/login.html');
$vhostLogin = r150_src($web . '/vhost/view/default/login.html');
r150_check('登录布局仅在非登录条件下输出 skip-link，并保持主内容目标一致',
    strpos($adminHead, "{{if \$layout_type != 'login'}}\n<a class=\"ep-skip-link\" href=\"#epMainContent\">") !== false
    && strpos($vhostHead, "{{if \$layout_type != 'login'}}\n<a class=\"ep-skip-link\" href=\"#epMainContent\">") !== false
    && strpos($adminLogin, "{{assign var='layout_type' value='login'}}") !== false
    && strpos($vhostLogin, "{{assign var='layout_type' value='login'}}") !== false
    && strpos($adminLogin, 'id="epMainContent"') === false
    && strpos($vhostLogin, 'id="epMainContent"') === false);
r150_check('两套公共尾关闭主内容地标并收尾 HTML 文档',
    substr_count($adminFoot, '</main>') === 1
    && substr_count($vhostFoot, '</main>') === 1
    && substr_count($adminFoot, '</body>') === 1
    && substr_count($adminFoot, '</html>') === 1
    && substr_count($vhostFoot, '</body>') === 1
    && substr_count($vhostFoot, '</html>') === 1);
r150_check('两套公共尾正确收尾 HTML 文档',
    substr_count($adminFoot, '</body>') === 1
    && substr_count($adminFoot, '</html>') === 1
    && substr_count($vhostFoot, '</body>') === 1
    && substr_count($vhostFoot, '</html>') === 1);

$theme = r150_src($web . '/style/ep-theme.css');
r150_check('主题 CSS 提供统一键盘焦点样式',
    strpos($theme, ':focus-visible') !== false);
r150_check('跳转链接焦点规则兼容旧浏览器',
    strpos($theme, '.ep-skip-link:focus {') !== false
    && strpos($theme, '.ep-skip-link:focus-visible {') !== false
    && strpos($theme, '.ep-skip-link:focus,\n.ep-skip-link:focus-visible') === false);
r150_check('主题 CSS 提供窄屏和 reduced-motion 规则',
    strpos($theme, '@media (max-width:') !== false
    && strpos($theme, '@media (prefers-reduced-motion: reduce)') !== false);
r150_check('主题 CSS 提供表格横向滚动容器',
    strpos($theme, '.ep-table-responsive') !== false
    && strpos($theme, 'overflow-x: auto') !== false);

$common = r150_src($web . '/style/common.js');
r150_check('公共工具脚本提供 POST 表单入口',
    strpos($common, 'function ep_post_go(') !== false);
r150_check('公共工具脚本提供 JSON 请求入口',
    strpos($common, 'function ep_post_json(') !== false);
r150_check('公共工具脚本提供字段序列化入口',
    strpos($common, 'function ep_serialize_fields(') !== false);
r150_check('公共请求入口具备重复提交锁和单次完成回调',
    strpos($common, 'window.__epPostGoBusy') !== false
    && strpos($common, 'window.__epPostJsonBusy') !== false
    && strpos($common, 'var finished = false;') !== false);

$public = r150_src($web . '/style/public.js');
r150_check('公共表单入口具备重复提交锁和页面恢复',
    strpos($public, 'form.__epSubmitBusy') !== false
    && strpos($public, 'window.__epPostBusy') !== false
    && strpos($public, 'window.__epPostGoBusy = false;') !== false
    && strpos($public, 'window.__epPostJsonBusy = false;') !== false
    && strpos($public, "window.addEventListener('pageshow', resetAllBusy);") !== false
    && strpos($public, 'ep_reset_submit_busy();') !== false);
r150_check('公共表单提交不直接调用原生 alert',
    strpos($public, 'alert(') === false
    && strpos($public, 'function ep_submit_form()') !== false
    && strpos($public, 'if (this && this.form && !this.form.__epSubmitBusy)') !== false
    && strpos($public, 'this.form.__epSubmitBusy = true;') !== false);
r150_check('公共表单提交异常时回滚重复提交锁',
    strpos($public, "\t\ttry {\n\t\t\tthis.form.submit();\n\t\t} catch (e) {\n\t\t\tthis.form.__epSubmitBusy = false;\n\t\t\tthrow e;\n\t\t}") !== false);

$func = r150_src($web . '/admin/view/default/scripts/func.js');
r150_check('管理端提示入口统一复用 epToast',
    strpos($func, 'function ep_alert(msg, type)') !== false
    && strpos($func, 'window.epToast') !== false
    && strpos($func, 'return alert(') === false);
r150_check('管理端动态提示使用文本节点而非 HTML 注入',
    strpos($func, 'textContent = String(message') !== false
    && strpos($func, 'dlog.content(String(msg') === false);

$product = r150_src($web . '/admin/view/default/common/product.html');
r150_check('产品模板失败提示使用 Toast 且不含裸 alert',
    strpos($product, 'epToast(') !== false
    && strpos($product, 'alert(') === false);

$main = r150_src($web . '/admin/view/default/main.html');
r150_check('首页节点和 DNS 状态使用文本节点构造徽标，避免翻译内容注入 HTML',
    strpos($main, "\tfunction mainNodeBadge(ok) {\n\t\tvar badge = document.createElement('span');") !== false
    && strpos($main, 'badge.textContent = ok ? mainStatusOk : mainStatusError;') !== false
    && strpos($main, 'function mainDnsBadge(message, className) {') !== false
    && strpos($main, 'badge.textContent = message;') !== false
    && strpos($main, "setMainStatus(box, mainDnsBadge(msg['code'] == 200 ? mainStatusOk : mainStatusError,") !== false
    && strpos($main, "setMainStatus(box, mainDnsBadge(mainStatusUnknown, 'badge-warning'));") !== false
    && strpos($main, 'box.replaceChildren(') === false
    && strpos($main, '.html(') === false
    && strpos($main, 'innerHTML') === false);
r150_check('首页节点请求检测 fetch 能力并在旧浏览器回退 jQuery，保留超时和 JSON 解析',
    strpos($main, "if (typeof fetch === 'function')") !== false
    && strpos($main, 'window.jQuery.ajax({') !== false
    && strpos($main, "dataType: 'json'") !== false
    && strpos($main, 'timeout: 10000') !== false
    && strpos($main, 'error: fail') !== false);

$kfinfo = r150_src($web . '/vhost/view/default/kfinfo.html');
r150_check('首页 phpMyAdmin 外链对动态 URL 做 HTML 转义',
    strpos($kfinfo, 'href=\'{{$dbadmin_url|escape}}\'') !== false);

$loginGuard = r150_src($web . '/framework/login_guard.php');
$checkFn = strpos($loginGuard, 'function ep_login_guard_check(');
$failFn = strpos($loginGuard, 'function ep_login_guard_fail(');
$checkBody = $checkFn !== false && $failFn !== false ? substr($loginGuard, $checkFn, $failFn - $checkFn) : '';
$failBody = $failFn !== false ? substr($loginGuard, $failFn) : '';
r150_check('login_guard check 读取计数文件有 8192 字节上限',
    substr_count($checkBody, 'stream_get_contents($fp, 8192)') === 1
    && strpos($checkBody, 'stream_get_contents($fp);') === false);
r150_check('login_guard fail 读取计数文件有 8192 字节上限',
    substr_count($failBody, 'stream_get_contents($fp, 8192)') === 1
    && strpos($failBody, 'stream_get_contents($fp);') === false);
r150_check('login_guard 两处读取均无无界 stream_get_contents 调用',
    substr_count($loginGuard, 'stream_get_contents($fp);') === 0
    && substr_count($loginGuard, 'stream_get_contents($fp, 8192)') === 2);

$guardBoundaryDir = rtrim(sys_get_temp_dir(), '/\\') . '/ep_r150_guard_' . getmypid() . '_' . bin2hex(random_bytes(4));
$guardBoundaryOk = @mkdir($guardBoundaryDir, 0700, true);
if ($guardBoundaryOk) {
    $GLOBALS['safe_dir'] = $guardBoundaryDir . '/';
    $_SERVER['REMOTE_ADDR'] = '203.0.113.150';
    require_once $web . '/framework/login_guard.php';
    $guardBoundaryFile = ep_login_guard_file('round150');
    $guardBoundaryOk = $guardBoundaryFile !== ''
        && @file_put_contents($guardBoundaryFile, str_repeat('x', 20000)) === 20000
        && ep_login_guard_check('round150', 1, 300) === 0;
    if ($guardBoundaryOk) {
        ep_login_guard_fail('round150');
        $guardBoundaryData = json_decode((string) @file_get_contents($guardBoundaryFile), true);
        $guardBoundaryOk = is_array($guardBoundaryData) && isset($guardBoundaryData['n'])
            && intval($guardBoundaryData['n']) === 1;
    }
}
if (is_dir($guardBoundaryDir)) {
    @unlink($guardBoundaryDir . '/login_guard/' . sha1('round150|203.0.113.150'));
    @rmdir($guardBoundaryDir . '/login_guard');
    @rmdir($guardBoundaryDir);
}
r150_check('login_guard 实际处理 20KB 计数文件时仍按有界读取并恢复计数', $guardBoundaryOk);

$makefile = r150_src($root . '/Makefile');
$kangle = r150_src($root . '/tests/kangle-test.sh');
r150_check('第150轮 PHP 回归已注册到 Makefile php-test 链',
    strpos($makefile, 'php tests/php/round150_audit_hardening_test.php') !== false);
r150_check('第150轮回归接线已纳入 kangle-test.sh',
    strpos($kangle, 'round150_audit_hardening_test.php') !== false);

printf("\nResult: %d PASS, %d FAIL\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
