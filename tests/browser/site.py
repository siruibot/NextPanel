"""PYTHONPATH=/tmp/npbrowser CHROMIUM_PATH=/tmp/chromium python3 tests/browser/site.py"""
import hashlib
import os
from pathlib import Path
import secrets
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
from contextlib import closing, contextmanager

from playwright.sync_api import expect, sync_playwright

WEB = Path(__file__).resolve().parents[2] / 'data/kangle/nodewww/webftp'
INSTALL = """
define('APPLICATON_ROOT', getcwd().'/admin');
define('SYS_ROOT', getcwd().'/framework');
require SYS_ROOT.'/runtime.php';
$db = new PDO($GLOBALS['db_cfg']['default']['dsn']);
if (!apicall('install', 'executeSql', [$db, 'admin/control/kangle.sql']) ||
    !apicall('install', 'writeVersion')) exit(1);
"""


@contextmanager
def server(root):
    web = shutil.copytree(WEB, root / 'web', ignore=shutil.ignore_patterns(
        'install.lock', 'templates_c', '*.db', '*.db-*'))
    config = web / 'config.php'
    text = config.read_text()
    assert '/vhs/kangle/etc/' in text
    config.write_text(text.replace('/vhs/kangle/etc/', str(root) + '/'))
    php = ['php', '-d', f'open_basedir={root}', '-d', f'session.save_path={root}',
           '-d', 'allow_url_fopen=0', '-d', 'display_errors=0', '-d',
           'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,'
           'socket_connect,dns_get_record,gethostbynamel,gethostbyaddr,checkdnsrr,'
           'exec,shell_exec,system,passthru,proc_open,popen,mail,ftp_connect,ftp_ssl_connect']
    env = {'PATH': os.environ['PATH'], 'TMPDIR': str(root)}
    drop = ''
    if os.getuid() == 0:
        # Start the installed PHP (possibly under /root), then drop privileges
        # before loading the project. Never execute a copied binary from /tmp.
        drop = 'if (posix_getuid() === 0 && (!posix_setgid(65534) || !posix_setuid(65534))) exit(1);'
        prepend = root / 'identity.php'
        prepend.write_text('<?php ' + drop)
        php.extend(['-d', f'auto_prepend_file={prepend}'])
        for folder in [root, web, *web.rglob('*')]:
            if folder.is_dir() and not folder.is_symlink():
                os.chown(folder, 65534, 65534)
    subprocess.run(php + ['-r', drop + INSTALL], cwd=web, env=env, check=True)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        host, port = sock.getsockname()
    with subprocess.Popen(php + ['-S', f'{host}:{port}'], cwd=web, env=env,
                          stderr=subprocess.DEVNULL) as proc:
        try:
            for _ in range(100):
                if proc.poll() is not None:
                    raise RuntimeError('PHP server stopped')
                try:
                    socket.create_connection((host, port), timeout=1).close()
                    break
                except ConnectionRefusedError:
                    time.sleep(.05)
            else:
                raise TimeoutError('PHP startup')
            yield f'http://{host}:{port}'
        finally:
            proc.terminate()
            try:
                proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                proc.kill()  # Popen.__exit__ waits for the child.


def layout(page, width):
    alert = page.locator('.ep-card-body .ep-alert-info')
    expect(alert).to_be_visible()
    lines = alert.locator('b').evaluate_all('''nodes => nodes.map(b => {
        const range = document.createRange();
        range.selectNodeContents(b);
        return range.getClientRects().length;
    })''')
    assert len(lines) == 3 and all(1 <= n <= 2 for n in lines), lines
    assert page.evaluate('document.documentElement.scrollWidth') <= width
    assert alert.evaluate('a => a.scrollWidth <= a.clientWidth')
    print(width, 'alert lines:', lines, 'height:', alert.bounding_box()['height'])


def domain_pages(page, db, width):
    url = '?c=domain&a=show'
    nav = page.locator('nav[aria-label="域名分页"]')
    expect(nav).to_have_count(0)
    names = [f'p{i}.example.com' for i in range(101)]
    with db:
        db.executemany('INSERT INTO vhost_info(vhost,type,name,value) VALUES(?,?,?,?)',
                       [('other', 0, 'other.invalid', ''), ('qaweb', 1, 'alias.invalid', '')] +
                       [('qaweb', 0, name, f'dir{i}') for i, name in enumerate(names)])

    def verify(number):
        total = (len(names) + 49) // 50
        expect(nav.locator('span').first).to_have_text(f'共 {len(names)} 个域名')
        expect(nav.locator('[aria-current=page]')).to_have_text(f'{number}/{total}')
        links = ['首页', '上一页'] if number > 1 else []
        if number < total:
            links += ['下一页', '尾页']
        assert nav.locator('a').all_text_contents() == links
        expect(page.locator('tbody td:nth-child(2) a')).to_have_text(names[(number-1)*50:number*50])
        assert page.evaluate('document.documentElement.scrollWidth') <= width
        assert nav.evaluate('n => n.scrollWidth <= n.clientWidth')
        expect(page.locator('tbody tr').first).to_be_in_viewport()

    for query, number in [('page=0', 1), ('page=-2', 1), ('page=2x', 1), ('page[]=2', 1), ('page=999', 3)]:
        page.goto(url + '&' + query)
        verify(number)
    for label, number in [('首页', 1), ('尾页', 3), ('上一页', 2), ('上一页', 1), ('下一页', 2)]:
        nav.get_by_text(label, exact=True).click()
        verify(number)
    page.locator('[data-ep-call=domain_edit]').first.click()
    domain = page.locator('#domain')
    directory = page.locator('#subdir')
    expect(domain).to_have_value(names[50])
    expect(domain).to_be_disabled()
    expect(directory).to_have_value('dir50')
    expect(page.locator('#button_import')).to_be_hidden()
    expect(page.locator('#button_cancel')).to_be_in_viewport()
    page.click('#button_cancel')
    expect(domain).to_be_enabled()
    expect(domain).to_have_value('')
    expect(directory).to_have_value('www')
    expect(page.locator('#button_import')).to_be_visible()
    expect(page.locator('#button_cancel')).to_be_hidden()
    page.locator('[data-ep-call=domain_edit]').first.click()
    expect(directory).to_have_value('dir50')
    directory.fill('updated')
    page.click('#button')
    expect(page.locator('tbody tr').first).to_contain_text('updated')
    expect(domain).to_be_enabled()
    assert db.execute("SELECT name FROM vhost_info WHERE value='updated'").fetchall() == [(names[50],)]
    nav.get_by_text('下一页').click()
    verify(3)
    delete = page.locator('[data-ep-call=domain_del]')
    page.once('dialog', lambda dialog: dialog.dismiss())
    delete.click()
    page.reload()
    verify(3)
    page.once('dialog', lambda dialog: dialog.accept())
    with page.expect_response('**/*?c=domain&a=del') as removed:
        delete.click()
    assert removed.value.ok and removed.value.request.method == 'POST'
    names.pop()
    verify(2)
    assert db.execute("SELECT name FROM vhost_info WHERE vhost='qaweb' AND type=0 ORDER BY rowid").fetchall() == [(n,) for n in names]
    with db:
        db.execute("DELETE FROM vhost_info WHERE vhost='qaweb' AND type=0")
    page.reload()
    expect(nav).to_have_count(0)
    expect(page.get_by_text('还没有绑定域名')).to_be_visible()
    with db:
        db.execute("DELETE FROM vhost_info WHERE name IN ('alias.invalid','other.invalid')")
    print(width, 'domain pagination, edit cancel, delete 101 -> 100 OK')


def check(page, db, width, password, pem, site):
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.set_default_timeout(5000)
    page.goto('?c=session&a=loginForm')
    page.fill('[name=username]', 'qaweb')
    page.fill('[name=passwd]', password)
    page.press('[name=passwd]', 'Enter')
    page.wait_for_load_state('networkidle')
    page.goto('?c=certledger&a=list')
    expect(page.get_by_text('台账为空')).to_be_visible()
    layout(page, width)
    note = f'QA{width}'
    sql = "SELECT domain,note,source FROM cert_ledger WHERE vhost='qaweb'"
    assert db.execute(sql).fetchall() == []
    page.get_by_text('上传手动证书', exact=True).click()
    page.fill('#certificate', pem)
    page.fill('#domain', 'qa.invalid')
    page.fill('#note', note)
    page.click('input[type=submit]')
    page.wait_for_load_state('networkidle')
    assert db.execute(sql).fetchall() == [('qa.invalid', note, 'manual')]
    page.goto('?c=certledger&a=list')
    expect(page.locator('tbody')).to_contain_text(note)
    layout(page, width)
    page.once('dialog', lambda dialog: dialog.dismiss())
    page.click('[data-ep-call=certledger_del]')
    page.reload()
    expect(page.locator('tbody')).to_contain_text(note)
    assert db.execute(sql).fetchall() == [('qa.invalid', note, 'manual')]
    page.once('dialog', lambda dialog: dialog.accept())
    page.click('[data-ep-call=certledger_del]')
    expect(page.get_by_text('台账为空')).to_be_visible()
    assert db.execute(sql).fetchall() == []
    print(width, 'ledger OK')
    page.goto('?c=domain&a=show')
    expect(page.get_by_text('还没有绑定域名')).to_be_visible()
    page.click('#button_import')
    domains = page.locator('#domain_import_value')
    limit_rows = [f'd{i}.invalid' for i in range(200)]
    oversized = '\n'.join(limit_rows + ['extra.invalid'])
    domains.fill(oversized)
    # The UI rejects 201 nonblank rows locally. A rejected click has no response to wait for.
    batch_url = '?c=domain&a=addBatch'
    sent = []

    def record_batch(request):
        if request.url.endswith(batch_url):
            sent.append(request.method)

    page.on('request', record_batch)
    try:
        page.click('[data-ep-call=domain_import]')
        error = page.locator('#domain_import_error')
        expect(error).to_be_visible()
        expect(error).to_have_text('每次最多导入 200 行，请分批提交')
        expect(domains).to_have_value(oversized)
        expect(domains).to_be_enabled()
        expect(page.locator('[data-ep-call=domain_import]')).to_be_enabled()
        assert sent == [], sent
    finally:
        page.remove_listener('request', record_batch)

    # Independently exercise the server limit on the same local fixture. Include a
    # valid first row so a partial write would be observable even on rejection.
    oversized_post = '\n'.join(['first.invalid www'] + limit_rows)
    with page.expect_response('**/*?c=domain&a=addBatch') as rejected:
        page.evaluate("""([url, rows]) => {
            window.jQuery.ajax({type: 'POST', url, data: {rows, replace: 0}, dataType: 'json'});
        }""", [batch_url, oversized_post])
    assert rejected.value.request.method == 'POST'
    result = rejected.value.json()
    assert result['code'] == 400 and result['items'] == [], (result['code'], len(result['items']))
    assert db.execute("SELECT COUNT(*) FROM vhost_info WHERE vhost='qaweb' AND type=0").fetchone() == (0,)
    expect(domains).to_have_value(oversized)
    domains.fill('\n \t\n'.join(limit_rows))
    with page.expect_response('**/*?c=domain&a=addBatch') as batch:
        page.click('[data-ep-call=domain_import]')
    assert batch.value.request.method == 'POST'
    items = batch.value.json()['items']
    assert [(row['domain'], row['ok']) for row in items] == [(name, False) for name in limit_rows]
    expect(page.get_by_text('没有值,增加失败', exact=False).first).to_be_visible()
    page.goto('?c=domain&a=show')
    expect(page.get_by_text('还没有绑定域名')).to_be_visible()

    domain_pages(page, db, width)
    page.goto('?c=webftp&a=index')
    sample = page.locator('tr').filter(has_text='sample.txt').locator('input[type=checkbox]')
    expect(sample).not_to_be_checked()
    invert = page.get_by_text('反选', exact=True)
    invert.click()
    expect(sample).to_be_checked()
    invert.click()
    expect(sample).not_to_be_checked()

    with page.expect_download() as download:
        page.locator('a[href*="a=getfile"]').filter(has_text='sample.txt').click()
    assert download.value.path().read_bytes() == (site / 'sample.txt').read_bytes()
    folder = f'qa{width}'
    assert not (site / folder).exists()
    page.click('[data-ep-call=mkdir]')
    page.fill('#mkdirvalue', folder)
    page.click('[data-ep-call=addmkdir]')
    expect(page.locator('tr').filter(has_text=folder).first).to_be_visible()
    assert (site / folder).is_dir()
    renamed = f'moved{width}'
    page.locator('tr').filter(has_text=folder).locator('[data-ep-call=rename]').click()
    page.fill('#renamefile', renamed)
    page.click('[data-ep-call=addrename]')
    remove = page.locator('tr').filter(has_text=renamed).locator('[data-ep-call=rmfile]')
    expect(remove).to_be_visible()
    assert not (site / folder).exists() and (site / renamed).is_dir()
    page.once('dialog', lambda dialog: dialog.dismiss())
    remove.click()
    assert (site / renamed).is_dir()
    page.once('dialog', lambda dialog: dialog.accept())
    remove.click()
    expect(remove).to_have_count(0)
    assert not (site / renamed).exists()
    page.goto('?c=webftp&a=index')
    expect(sample).to_be_attached()

    # SSL-enabled accounts would query WHM even on GET. Check the local guard instead.
    page.once('dialog', lambda dialog: dialog.accept())
    with page.expect_event('dialog') as warning:
        page.goto('?c=ssl&a=sslForm', wait_until='commit')
    assert warning.value.message == '您的账号不支持设置SSL证书'
    expect(sample).to_be_attached()
    assert not errors, errors
    print(width, 'domain input, file selection, mkdir, SSL guard OK')


def main():
    pem = subprocess.check_output(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt',
        'ec_paramgen_curve:prime256v1', '-nodes', '-keyout', os.devnull, '-subj', '/CN=qa.invalid',
        '-addext', 'subjectAltName=DNS:qa.invalid', '-days', '90'], text=True, stderr=subprocess.DEVNULL)
    password = secrets.token_hex(12)
    temp_parent = '/var/tmp' if os.getuid() == 0 else None
    with tempfile.TemporaryDirectory(dir=temp_parent) as tmp, server(Path(tmp)) as origin, \
            closing(sqlite3.connect(Path(tmp) / 'vhs.db')) as db, sync_playwright() as pw:
        site = Path(tmp) / 'site'
        site.mkdir()
        (site / 'sample.txt').write_text('site sample')
        uid, gid = os.getuid() or 65534, os.getgid() or 65534
        if not os.getuid():
            os.chown(site, uid, gid)
        db.execute('INSERT INTO vhost(name,passwd,uid,gid,status,doc_root) VALUES(?,?,?,?,0,?)',
                   ('qaweb', hashlib.md5(password.encode()).hexdigest(), uid, gid, str(site)))
        db.execute("UPDATE vhost SET domain=150, max_subdir=150, subdir_flag=1, subdir='www' WHERE name='qaweb'")
        db.commit()
        browser = pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH'), args=[
            '--disable-gpu', '--no-proxy-server', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1'])
        try:
            for width in (390, 1440):
                context = browser.new_context(base_url=origin + '/vhost/index.php', service_workers='block',
                                              viewport={'width': width, 'height': 844 if width == 390 else 900})
                context.route('**/*', lambda r: r.continue_() if r.request.url.startswith(origin + '/') else r.abort())
                check(context.new_page(), db, width, password, pem, site)
                context.close()
        finally:
            browser.close()


if __name__ == '__main__':
    main()
