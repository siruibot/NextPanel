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
r150_check('两套公共头提供无障碍页面数据属性',
    strpos($adminHead, 'data-a11y-skip=') !== false
    && strpos($adminHead, 'data-a11y-table=') !== false
    && strpos($vhostHead, 'data-a11y-skip=') !== false
    && strpos($vhostHead, 'data-a11y-table=') !== false);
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

$func = r150_src($web . '/admin/view/default/scripts/func.js');
r150_check('管理端提示入口统一复用 epToast',
    strpos($func, 'function ep_alert(msg, type)') !== false
    && strpos($func, 'window.epToast') !== false);

$makefile = r150_src($root . '/Makefile');
$kangle = r150_src($root . '/tests/kangle-test.sh');
r150_check('第150轮 PHP 回归已注册到 Makefile php-test 链',
    strpos($makefile, 'php tests/php/round150_audit_hardening_test.php') !== false);
r150_check('第150轮回归接线已纳入 kangle-test.sh',
    strpos($kangle, 'round150_audit_hardening_test.php') !== false);

printf("\nResult: %d PASS, %d FAIL\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
