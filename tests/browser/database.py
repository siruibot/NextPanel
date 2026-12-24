"""Run with MARIADB_BASEDIR, CHROMIUM_PATH and Python Playwright."""
import os
import shutil
import socket
import subprocess
import sysconfig
import tempfile
import time
from contextlib import contextmanager
from pathlib import Path

from playwright.sync_api import sync_playwright


SOURCE = Path(__file__).resolve().parents[2] / 'data/kangle/nodewww/dbadmin/mysql'
BASE = Path(os.environ.get('MARIADB_BASEDIR', '/usr')).resolve()


@contextmanager
def service(command, work, ready, env=None):
    with (work / 'services.log').open('a') as log:
        proc = subprocess.Popen(command, cwd=work, env=env, stdout=log, stderr=log)
        try:
            deadline = time.monotonic() + 20
            while proc.poll() is None and time.monotonic() < deadline:
                if ready():
                    yield
                    return
                time.sleep(0.1)
            raise RuntimeError((work / 'services.log').read_text()[-2000:])
        finally:
            proc.terminate()
            try:
                proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                proc.kill()
                proc.wait()


@contextmanager
def database(work):
    lib = BASE / 'lib' / sysconfig.get_config_var('MULTIARCH')
    env = dict(os.environ, LD_LIBRARY_PATH=f"{lib}:{os.getenv('LD_LIBRARY_PATH', '')}")
    options = ['--no-defaults', f'--basedir={BASE}', f'--datadir={work}/db',
               f'--lc-messages-dir={BASE}/share/mysql', f'--tmpdir={work}']
    if os.geteuid() == 0:
        options.append('--user=root')
    subprocess.run([BASE / 'bin/mariadb-install-db', *options, '--skip-test-db',
                    '--auth-root-authentication-method=normal'], cwd=work, env=env,
                   check=True, timeout=60, stdout=subprocess.DEVNULL)
    sock = work / 'db.sock'
    client = [BASE / 'bin/mariadb', '--no-defaults', '--protocol=socket', f'--socket={sock}',
              '-uroot', '-BN', '--default-character-set=utf8mb4', '-e']

    def query(sql):
        return subprocess.check_output([*client, sql], env=env, text=True, timeout=5).splitlines()

    def ready():
        return sock.exists() and subprocess.run([*client, 'SELECT 1'], env=env, timeout=3,
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0

    with service([BASE / 'sbin/mariadbd', *options, '--skip-networking',
                  f'--socket={sock}', f'--pid-file={work}/db.pid'], work, ready, env):
        query('CREATE DATABASE qa CHARACTER SET utf8mb4; CREATE TABLE qa.reg_fca '
              '(id INT PRIMARY KEY AUTO_INCREMENT, label VARCHAR(100) NOT NULL)')
        query("CREATE USER 'preview'@'localhost' IDENTIFIED BY 'local-fixture'; "
              "GRANT SELECT, INSERT ON qa.reg_fca TO 'preview'@'localhost'")
        yield query


@contextmanager
def php(work):
    www = work / 'www'
    shutil.copytree(SOURCE, www, ignore=shutil.ignore_patterns('config.inc.php', 'tmp'))
    (www / 'config.inc.php').write_text(f"""<?php
$cfg['Servers'][1] = ['auth_type' => 'config', 'host' => 'localhost',
    'socket' => '{work}/db.sock', 'user' => 'preview', 'password' => 'local-fixture'];
$cfg['TempDir'] = '{work}';
$cfg['VersionCheck'] = false;
""")
    with socket.socket() as listener:
        listener.bind(('127.0.0.1', 0))
        address = listener.getsockname()
    host = f'127.0.0.1:{address[1]}'

    def ready():
        with socket.socket() as probe:
            return probe.connect_ex(address) == 0

    with service(['php', '-d', f'session.save_path={work}', '-d', 'display_errors=0',
                  '-S', host, '-t', www], work, ready):
        yield f'http://{host}/'


def check(browser, url, query, width):
    page = browser.new_page(viewport={'width': width, 'height': 844})
    page.set_default_timeout(8000)
    page.route('**/*', lambda r: r.continue_() if r.request.url.startswith(url) else r.abort())
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    form = url + 'index.php?route=/table/change&db=qa&table=reg_fca'
    nav = page.locator('#pma_navigation')
    toggle = page.locator('#pma_navigation_collapser')
    submit = page.locator('#buttonYes')
    with page.expect_response('**/js/dist/navigation.js*') as asset:
        page.goto(form, wait_until='networkidle')
    assert asset.value.body() == (SOURCE / 'js/dist/navigation.js').read_bytes()
    initial = nav.bounding_box()['width']
    print(f'{width}px: initial navigation {initial}px, {asset.value.url}', flush=True)
    submit.click(trial=True)
    assert initial < 60 if width == 390 else 100 < initial < width / 2
    sql = 'SELECT label FROM qa.reg_fca ORDER BY id'
    before = query(sql)
    label = f'面板回归 & {width}'
    page.fill('#field_2_3', label + ' 未提交')
    page.once('dialog', lambda dialog: dialog.accept())
    page.reload(wait_until='networkidle')
    assert query(sql) == before
    page.fill('#field_2_3', label)
    with page.expect_response(lambda r: r.request.method == 'POST' and '/table/replace' in r.url) as reply:
        submit.click()
    reply.value.body()
    assert reply.value.ok and query(sql) == before + [label]

    page.goto(form, wait_until='networkidle')
    for opened in ([True, False] if width == 390 else [False, True]):
        toggle.click()
        page.wait_for_function('''opened => {
            const width = document.querySelector('#pma_navigation').getBoundingClientRect().width;
            return opened ? width > 100 : width < 60;
        }''', arg=opened)
    submit.click(trial=True)
    assert not errors, errors
    page.close()
    print(f'{width}px: insert, DB readback and toggle OK')


def main():
    with tempfile.TemporaryDirectory(prefix='np-pma-') as tmp:
        work = Path(tmp)
        with database(work) as query, php(work) as url, sync_playwright() as pw:
            browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
            try:
                for width in (390, 1440):
                    check(browser, url, query, width)
            finally:
                browser.close()


if __name__ == '__main__':
    main()
