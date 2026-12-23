import os
from playwright.sync_api import sync_playwright, expect


def check(browser, base, width, user, password):
    context = browser.new_context(viewport={'width': width, 'height': 900})
    context.route('**/*', lambda r: r.continue_() if r.request.url.startswith(base + '/') else r.abort())
    page = context.new_page()
    errors = []
    page.on('pageerror', lambda error: errors.append(error.name))
    url = base + '/admin/index.php'
    try:
        page.goto(url, wait_until='networkidle')
        if page.locator('#imgnumber').is_visible():
            raise RuntimeError('当前实例需要人工验证码，未执行自动登录')
        page.fill('#username', user)
        page.fill('#passwd', password)
        page.click('button.btn-login')
        page.wait_for_load_state('networkidle')
        if page.locator('#passwd').is_visible():
            raise RuntimeError('未进入管理端，请检查测试实例和 WHM 认证服务')
        for route, title in [('backup&a=addForm', '自动备份设置'),
                             ('restore&a=restoreForm', '恢复备份'),
                             ('certdeploy&a=pageList', '证书分发')]:
            response = page.goto(url + '?c=' + route, wait_until='networkidle')
            if not response.ok:
                raise RuntimeError(f'{title} HTTP {response.status}')
            expect(page.locator('h3').filter(has_text=title).first).to_be_visible()
            if page.evaluate('document.documentElement.scrollWidth > innerWidth') or errors:
                raise RuntimeError(f'{title} 页面溢出或脚本异常：{errors}')
            print(f'[PASS] {width}px {title}')
    finally:
        context.close()


if __name__ == '__main__':
    port = os.getenv('NP_ADMIN_PORT', '')
    user = os.getenv('NP_ADMIN_USER')
    password = os.getenv('NP_ADMIN_PASSWORD')
    if not (port.isdecimal() and 0 < int(port) <= 65535 and user and password):
        raise SystemExit('只用于本机隔离测试实例，请设置 NP_ADMIN_PORT、NP_ADMIN_USER、NP_ADMIN_PASSWORD')
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        try:
            for width in (390, 1440):
                check(browser, f'http://127.0.0.1:{int(port)}', width, user, password)
        finally:
            browser.close()
