#!/usr/bin/env python3
"""Check NextPanel source syntax and explicitly selected offline PHP tests.

Python >=3.10. PHP 8.3+ checks up to 48 files per invocation by default.
Use --php-batch-size 1 for individual checks. Failed or incomplete groups are
retried individually; batchSize marks rows with amortized elapsed time.
Syntax checks never execute application source. Invoke on a clean
checkout. Test mode runs project code, so only select trusted offline fixtures.
Exit: 0 all selected checks passed; 1 failures/diagnostics/skips; 2 setup error.
"""
from __future__ import annotations

import argparse
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
import time
from typing import Any

KINDS = {'.php':'php', '.sh':'shell', '.js':'js', '.mjs':'js', '.cjs':'js',
         '.json':'json', '.py':'python'}
SKIP = re.compile(r'^\s*(?:\[(?:SKIP|跳过)\]|SKIP(?:PED)?(?:\s|:|$)|跳过[:：\s])', re.I | re.M)
DIAG = re.compile(r'^\s*(?:(?:PHP )?(?:Warning|Fatal error|Parse error|Notice|Deprecated|Fatal|Error):|\[(?:FAIL|ERROR)\])', re.I | re.M)


ANSI_COLOR = re.compile(r'\x1b\[[0-9;]*m')
# Counter summaries can contain both failures and skips, in either order.
# Only parse counts in test output; a syntax tool may quote the checked source.
def counter_pattern(label: str) -> re.Pattern[str]:
    return re.compile(
        rf'\b{label}[ \t]*[:=][ \t]*0*[1-9]\d*\b|'
        rf'(?:^|[:,])[ \t]*0*[1-9]\d*[ \t]+{label}\b(?=[ \t]*(?:,|\r?$))',
        re.IGNORECASE | re.MULTILINE,
    )


FAILED_COUNT = counter_pattern(r'FAIL(?:ED)?')
SKIPPED_COUNT = counter_pattern(r'SKIP(?:PED)?')
FAIL_LABEL = re.compile(r'^[ \t]*FAIL(?:ED)?:', re.IGNORECASE | re.MULTILINE)
# Only consume whole counter lines: "FAIL: 0 assertions ran" is still a failure.
COUNTER_PREFIX = re.compile(
    r'^(?:(?:PHP[ \t]+)?[\w.-]+_test(?:\.php)?|result|summary)[ \t]*:[ \t]*', re.I)
COUNTER_NAME = r'(PASS(?:ED)?|FAIL(?:ED)?|SKIP(?:PED)?)'
COUNTER_FIELD = re.compile(COUNTER_NAME + r'[ \t]*[:=][ \t]*([0-9]+)', re.I)
COUNT_FIRST = re.compile(r'([0-9]+)[ \t]+' + COUNTER_NAME, re.I)
COUNTER_SEPARATOR = re.compile(r'[ \t]*[,;][ \t]*|[ \t]+')


def numeric_summary(line: str) -> str | None:
    """Return None for free text so ordinary failure and skip labels still apply."""
    line = COUNTER_PREFIX.sub('', line.strip(), count=1)
    pos = 0
    present = set()
    nonzero = set()
    while pos < len(line):
        field = COUNTER_FIELD.match(line, pos)
        if field:
            name, count = field.groups()
        else:
            field = COUNT_FIRST.match(line, pos)
            if not field:
                return None
            count, name = field.groups()
        label = name[:4].upper()
        present.add(label)
        if count.strip('0'):
            nonzero.add(label)
        pos = field.end()
        if pos == len(line):
            break
        separator = COUNTER_SEPARATOR.match(line, pos)
        if not separator or separator.end() == len(line):
            return None
        pos = separator.end()
    if not present:
        return None
    if 'FAIL' in nonzero:
        return 'diagnostic'
    if 'SKIP' in nonzero or ('PASS' in present and 'PASS' not in nonzero):
        return 'skip-or-partial'
    return 'pass'


def unique_object(pairs: list[tuple[str, Any]]) -> dict[str, Any]:
    obj: dict[str, Any] = {}
    for key, value in pairs:
        if key in obj:
            raise ValueError(f'duplicate JSON key: {key[:100]!r}')
        obj[key] = value
    return obj


def reject_constant(value: str) -> None:
    raise ValueError(f'non-standard JSON literal: {value}')


def inventory(root: Path) -> list[str]:
    if (root / '.git').exists():
        files = subprocess.check_output(['git','ls-files','--cached','--others','--exclude-standard','-z'],cwd=root)
        return sorted({os.fsdecode(n).replace(os.sep,'/') for n in files.split(b'\0') if n})
    return sorted(p.relative_to(root).as_posix() for p in root.rglob('*')
                  if p.is_file() and '.git' not in p.parts)


def classify(code: int, output: str, test: bool) -> str:
    if code:
        return 'fail'
    output = ANSI_COLOR.sub('', output)
    if DIAG.search(output):
        return 'diagnostic'
    if not test:
        return 'pass'
    if not output.strip():
        return 'silent-zero'
    result = 'pass'
    for line in output.splitlines():
        status = numeric_summary(line)
        if status is None:
            if FAIL_LABEL.search(line) or FAILED_COUNT.search(line):
                return 'diagnostic'
            if SKIP.search(line) or SKIPPED_COUNT.search(line):
                result = 'skip-or-partial'
        elif status == 'diagnostic':
            return status
        elif status == 'skip-or-partial':
            result = status
    return result


PHP_LINT_FLAGS = ('-n', '-d', 'short_open_tag=1', '-l')


def supports_multi_lint(version: str) -> bool:
    # Older PHP silently ignores all but the first filename.
    match = re.match(r'^PHP (\d+)\.(\d+)\.', version)
    return bool(match and (int(match[1]), int(match[2])) >= (8, 3))


def require_file(root: Path, name: str) -> Path:
    path = root / name
    if path.is_symlink() or not path.resolve(strict=True).is_relative_to(root) or not path.is_file():
        raise ValueError('invalid path')
    return path


def lint_php_group(names: list[str], root: Path, php: str,
                   env: dict[str, str]) -> list[dict[str, Any]] | None:
    """Accept only a complete positive receipt. None requests per-file diagnostics."""
    started = time.monotonic()
    if len(names) < 2:
        return None
    try:
        for name in names:
            require_file(root, name)
        args = ['./' + name for name in names]
        proc = subprocess.run([php, *PHP_LINT_FLAGS, *args], cwd=root, env=env,
                              stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                              stderr=subprocess.STDOUT, timeout=25)
    except (OSError, ValueError, RuntimeError, subprocess.TimeoutExpired):
        return None
    expected = [b'No syntax errors detected in ' + os.fsencode(arg) for arg in args]
    if proc.returncode or proc.stdout.splitlines() != expected:
        return None
    # Preserve the per-file schema. ms is an amortized share, not a standalone timing.
    elapsed = round(1000 * (time.monotonic() - started))
    share, remainder = divmod(elapsed, len(names))
    return [{'kind': 'php', 'file': name, 'status': 'pass', 'exit': 0,
             'ms': share + int(i < remainder), 'batchSize': len(names)}
            for i, name in enumerate(names)]


def main() -> int:
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--root',type=Path,default=Path(__file__).resolve().parents[1])
    cli.add_argument('--out',type=Path,required=True,help='new JSON file outside checkout')
    cli.add_argument('--jobs',type=int,choices=range(1,9),default=4)
    cli.add_argument('--php-batch-size', type=int, default=48, choices=range(1, 65),
                     metavar='N', help='PHP 8.3+ lint group size (1-64; 1 disables batching)')
    cli.add_argument('--tests-only',action='store_true')
    cli.add_argument('--tests',nargs='+',default=[],metavar='NAME',help='PHP test stems, e.g. dao_update_test')
    a = cli.parse_args()
    root, out = a.root.resolve(), a.out.resolve()
    if out.is_relative_to(root) or out.exists() or not out.parent.is_dir():
        cli.error('choose a new result file in an existing directory outside this checkout')
    if not (root/'tests/php').is_dir() or not (root/'Makefile').is_file():
        cli.error('not a NextPanel checkout')
    try:
        paths = inventory(root)
    except (OSError, subprocess.CalledProcessError) as exc:
        cli.error(f'inventory: {exc}')
    tests = sorted(f for f in paths if re.fullmatch(r'tests/php/[a-zA-Z0-9_-]+_test\.php', f))
    requested = [f'tests/php/{name}.php' for name in a.tests]
    if len(set(requested)) != len(requested) or not set(requested).issubset(tests):
        cli.error(f'duplicate or unknown test: {sorted(set(requested)-set(tests))}')
    syntax = [] if a.tests_only else [(KINDS[Path(n).suffix.lower()],n) for n in paths if Path(n).suffix.lower() in KINDS]
    tasks = syntax + [('test', t) for t in requested]
    if not tasks:
        cli.error('empty selection')
    needed = {k for k,_ in tasks}
    bins = {'php':'php','test':'php','shell':('sh' if os.name == 'nt' else 'bash'),'js':'node'}
    tools: dict[str,str] = {}
    versions: dict[str,str] = {'python':sys.version.split()[0]}
    for k in sorted(needed.intersection(bins)):
        exe = shutil.which(bins[k])
        if not exe:
            cli.error(f'missing {bins[k]} on PATH')
        tools[k] = exe
        try:
            version = subprocess.check_output([exe,'--version'],timeout=12,stderr=subprocess.STDOUT).decode('utf8','replace').splitlines()[0]
        except (OSError,subprocess.SubprocessError,IndexError) as exc:
            cli.error(f'{k} version check: {exc}')
        if k == 'shell' and 'bash' not in version.lower():
            cli.error('a Bash-compatible sh is required on Windows')
        versions[k] = version
    keep = {'PATH','SYSTEMROOT','COMSPEC','PATHEXT','WINDIR','SYSTEMDRIVE','LANG','LC_ALL','PHPRC','NUMBER_OF_PROCESSORS'}
    env = {k:v for k,v in os.environ.items() if k.upper() in keep}
    env.update(GIT_TERMINAL_PROMPT='0',GIT_CONFIG_NOSYSTEM='1',GH_PROMPT_DISABLED='1',CI='true',TZ='Asia/Shanghai')

    def check(task: tuple[str,str]) -> dict[str, Any]:
        kind, name = task
        start = time.monotonic()
        code, output, status = 0, '', 'pass'
        try:
            path = require_file(root, name)
            if kind == 'python':
                compile(path.read_bytes(),name,'exec',dont_inherit=True)
            elif kind == 'json':
                json.loads(path.read_text(encoding='utf-8-sig'), parse_constant=reject_constant,
                           object_pairs_hook=unique_object)
            else:
                args = {'php':PHP_LINT_FLAGS, 'shell':['-n','--'], 'js':['--check'],
                        'test':['-d','display_errors=1','-d','log_errors=0']}[kind]
                def invoke(child: dict[str,str]) -> subprocess.CompletedProcess[bytes]:
                    return subprocess.run([tools[kind],*args,'./'+name],cwd=root,env=child,stdin=subprocess.DEVNULL,
                                          stdout=subprocess.PIPE,stderr=subprocess.STDOUT,timeout=60 if kind=='test' else 25)
                if kind == 'test':
                    with tempfile.TemporaryDirectory(dir=out.parent) as tmp:
                        proc = invoke(dict(env,TMP=tmp,TEMP=tmp,TMPDIR=tmp,HOME=tmp,USERPROFILE=tmp))
                        output = proc.stdout.decode('utf-8','replace').replace(tmp,'<tmp>')
                else:
                    proc = invoke(env)
                    output = proc.stdout.decode('utf-8','replace')
                code = proc.returncode
                status = classify(code,output,kind=='test')
                if kind == 'php' and status == 'pass':
                    # A zero exit or an acknowledgement for another file proves nothing.
                    accepted = {f'No syntax errors detected in {p}'
                                for p in (name, './' + name, str(path), path.as_posix(),
                                          '.' + os.sep + str(Path(name)))}
                    if output.rstrip('\r\n') not in accepted:
                        status = 'diagnostic'
                        output = f'Unconfirmed PHP lint result for {name}: {output[:800]}'
        except (OSError, ValueError, RuntimeError, subprocess.TimeoutExpired, SyntaxError) as exc:
            code, output, status = -1,str(exc),'fail'
        row = {'kind':kind,'file':name,'status':status,'exit':code,'ms':round(1000*(time.monotonic()-start))}
        if status != 'pass' or kind == 'test':
            output = output.replace(str(root),'<root>').strip()
            details = [line for line in output.splitlines()
                       if classify(0, line, kind == 'test') in ('diagnostic', 'skip-or-partial')]
            row['output'] = ('\n'.join(details) or output)[-1600:]
        return row

    size = a.php_batch_size if supports_multi_lint(versions.get('php', '')) else 1

    def check_group(group: list[tuple[str, str]]) -> list[dict[str, Any]]:
        if len(group) > 1:
            result = lint_php_group([name for _, name in group], root, tools['php'], env)
            if result is not None:
                return result
        return [check(task) for task in group]

    # Keep jobs bounded and preserve inventory order even when a group is retried.
    groups: list[list[tuple[str, str]]] = []
    for task in syntax:
        if (task[0] == 'php' and groups and groups[-1][0][0] == 'php'
                and len(groups[-1]) < size):
            groups[-1].append(task)
        else:
            groups.append([task])
    with ThreadPoolExecutor(max_workers=a.jobs) as pool:
        rows = [row for group in pool.map(check_group, groups) for row in group]
    # PHP fixtures can share static caches; never parallelize them.
    rows.extend(check(t) for t in tasks[len(syntax):])
    counters = Counter(f"{r['kind']}:{r['status']}" for r in rows)
    data = {'files':len(paths),'versions':versions,'totals':dict(sorted(counters.items())),
            'checks':rows,'unselected':sorted(set(tests)-set(requested))}
    with out.open('x',encoding='utf8') as fp:
        json.dump(data,fp,ensure_ascii=False,indent=2)
        fp.write('\n')
    print(json.dumps(data['totals'],sort_keys=True), 'unselected:', len(data['unselected']))
    bad = [r for r in rows if r['status']!='pass']
    for r in bad[:25]:
        print(r['file'],r['status'],r['output'][:260])
    return int(bool(bad))


if __name__ == '__main__':
    sys.exit(main())
