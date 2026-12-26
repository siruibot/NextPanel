"""Regression tests for the offline checker. No external packages required."""
from pathlib import Path
import json
import runpy
import io
from contextlib import redirect_stdout
import shutil
from unittest.mock import patch
import subprocess
import sys
import tempfile
import unittest

GATE = Path(__file__).resolve().parents[1] / 'tools' / 'check-tree.py'
CLASSIFY = runpy.run_path(str(GATE))['classify']


class PhpReceiptTests(unittest.TestCase):
    def run_gate(self, log, manifest=b'tests/php/a_test.php\ntests/php/b_test.php\n'):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / 'manifest.txt'
            path.write_bytes(manifest)
            return subprocess.run([sys.executable, '-B', str(GATE.with_name('check-php-receipts.py')), str(path)],
                                  input=log, capture_output=True, timeout=20)

    def test_preserves_output_and_checks_order(self):
        log = b'fixture without newline\xffNP_PHP_OK tests/php/a_test.php\r\nNP_PHP_OK tests/php/b_test.php\n'
        result = self.run_gate(log)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(result.stdout.startswith(log))
        self.assertIn(b'2/2, ordered', result.stdout)

    def test_receipt_drift_and_failure_are_not_success(self):
        a = b'NP_PHP_OK tests/php/a_test.php\n'
        b = b'NP_PHP_OK tests/php/b_test.php\n'
        for log in (b'', a, b+a, a+a, a+b+b, a+b'NP_PHP_FAIL tests/php/b_test.php exit=17\n'+b,
                    a+b'NP_PHP_OK tests/php/other_test.php\n', a+b'NP_PHP_OK invalid\n'):
            with self.subTest(log=log):
                result = self.run_gate(log)
                self.assertEqual(result.returncode, 1)
                self.assertEqual(result.stdout, log)

    def test_invalid_manifest_fails_before_processing(self):
        for manifest in (b'', b'bad\n', b'tests/php/a_test.php\ntests/php/a_test.php\n'):
            self.assertEqual(self.run_gate(b'', manifest).returncode, 2)


class PhpLintTests(unittest.TestCase):
    def setUp(self):
        self.gate = runpy.run_path(str(GATE))
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.names = ['one file.php', '-option.php', 'third.php']
        for name in self.names:
            (self.root / name).write_text('<?php echo 1;', encoding='utf8')
        self.acks = [f'No syntax errors detected in ./{name}' for name in self.names]

    def test_version_guard(self):
        supports = self.gate['supports_multi_lint']
        for version in ('PHP 7.4.33', 'PHP 8.2.18 (cli)', 'other', 'PHP 8.x'):
            self.assertFalse(supports(version))
        for version in ('PHP 8.3.0 (cli)', 'PHP 8.4.1', 'PHP 9.0.0'):
            self.assertTrue(supports(version))

    def lint(self, lines, code=0, error=None):
        result = subprocess.CompletedProcess([], code, ('\r\n'.join(lines) + '\r\n').encode())
        with patch.object(subprocess, 'run', return_value=result, side_effect=error) as launch:
            rows = self.gate['lint_php_group'](self.names, self.root, 'php', {})
        return rows, launch

    def test_acknowledge_each_file_in_order(self):
        rows, launch = self.lint(self.acks)
        self.assertEqual([r['file'] for r in rows], self.names)
        self.assertTrue(all(r['status'] == 'pass' and r['batchSize'] == 3 for r in rows))
        launch.assert_called_once()
        self.assertEqual(launch.call_args.args[0][-3:], ['./' + n for n in self.names])

    def test_ambiguous_or_failed_batch_requires_single_file_retry(self):
        for lines in (self.acks[:-1], self.acks[::-1], self.acks + ['extra'],
                      self.acks + [self.acks[0]], ['Warning: unexpected'] + self.acks):
            self.assertIsNone(self.lint(lines)[0])
        self.assertIsNone(self.lint(self.acks, code=255)[0])
        self.assertIsNone(self.lint([], error=OSError('too long'))[0])
        self.assertIsNone(self.lint([], error=subprocess.TimeoutExpired('php', 25))[0])

    def test_silent_success_falls_back_and_fails_without_a_receipt(self):
        # A CLI wrapper can discard stdout and still exit 0. No file is verified then.
        (self.root / 'Makefile').touch()
        (self.root / 'tests/php').mkdir(parents=True)
        with tempfile.TemporaryDirectory() as folder:
            out = Path(folder) / 'report.json'
            argv = [str(GATE), '--root', str(self.root), '--out', str(out), '--jobs', '1']
            with patch.object(sys, 'argv', argv), patch.object(shutil, 'which', return_value='php'), \
                    patch.object(subprocess, 'check_output', return_value=b'PHP 8.3.0 (cli)\n'), \
                    patch.object(subprocess, 'run', return_value=subprocess.CompletedProcess([], 0, b'')) as launch, \
                    redirect_stdout(io.StringIO()):
                code = self.gate['main']()
            self.assertEqual(launch.call_count, 1 + len(self.names))
            self.assertEqual(code, 1)
            rows = json.loads(out.read_bytes())['checks']
            self.assertEqual([r['file'] for r in rows], sorted(self.names))
            self.assertTrue(all(r['status'] == 'diagnostic' and r['output'] for r in rows))

    def test_single_retry_rejects_a_receipt_for_a_different_path(self):
        (self.root / 'Makefile').touch()
        (self.root / 'tests/php').mkdir(parents=True)
        with tempfile.TemporaryDirectory() as folder:
            out = Path(folder) / 'report.json'
            argv = [str(GATE), '--root', str(self.root), '--out', str(out), '--jobs', '1']
            response = subprocess.CompletedProcess([], 0, b'No syntax errors detected in ./third.php\n')
            with patch.object(sys, 'argv', argv), patch.object(shutil, 'which', return_value='php'), \
                    patch.object(subprocess, 'check_output', return_value=b'PHP 8.2.0 (cli)\n'), \
                    patch.object(subprocess, 'run', return_value=response) as launch, \
                    redirect_stdout(io.StringIO()):
                code = self.gate['main']()
            self.assertEqual(launch.call_count, len(self.names))
            self.assertEqual(code, 1)
            report = json.loads(out.read_bytes())
            self.assertEqual(report['totals'], {'php:pass': 1, 'php:diagnostic': 2})
            self.assertEqual([r['file'] for r in report['checks'] if r['status'] == 'pass'],
                             ['third.php'])

    def test_invalid_path_prevents_batch_execution(self):
        self.names.append('missing.php')
        rows, launch = self.lint(self.acks)
        self.assertIsNone(rows)
        launch.assert_not_called()

    @unittest.skipUnless(shutil.which('php'), 'PHP CLI not installed')
    def test_bad_files_and_diagnostics_match_single_mode(self):
        (self.root / 'tests/php').mkdir(parents=True)
        (self.root / 'Makefile').touch()
        (self.root / 'bad.php').write_text('<?php function (', encoding='utf8')
        (self.root / 'bad2.php').write_text('<?php if (', encoding='utf8')
        (self.root / 'mixed.json').write_text('{}', encoding='utf8')
        reports = []
        for size in ('1', '3', '64'):
            dest = self.root.parent / (self.root.name + '-' + size + '.json')
            self.addCleanup(dest.unlink, missing_ok=True)
            proc = subprocess.run([sys.executable, '-B', str(GATE), '--root', str(self.root),
                                   '--out', str(dest), '--php-batch-size', size],
                                  capture_output=True, timeout=45)
            self.assertEqual(proc.returncode, 1, proc.stderr)
            report = json.loads(dest.read_bytes())
            self.assertEqual(report['totals'], {'php:pass': 3, 'php:fail': 2, 'json:pass': 1})
            reports.append([(r['file'], r['status'], r['exit'], r.get('output'))
                            for r in report['checks']])
        self.assertEqual(reports[0], reports[1])
        self.assertEqual(reports[0], reports[2])


class CheckTreeTest(unittest.TestCase):
    def test_diagnostic_is_not_a_pass(self):
        for message in ('[FAIL] broken', 'PHP Warning: incomplete', 'PASS=9 FAIL=2',
                        'Result: 2 PASS, 1 FAIL', '\033[31m[FAIL]\033[0m broken'):
            with self.subTest(message=message):
                self.assertEqual(CLASSIFY(0, message, True), 'diagnostic')

    def test_explicit_skip_and_empty_success(self):
        self.assertEqual(CLASSIFY(0, '[SKIP] unsupported', True), 'skip-or-partial')
        self.assertEqual(CLASSIFY(0, '\033[33m[SKIP]\033[0m offline', True), 'skip-or-partial')
        self.assertEqual(CLASSIFY(0, '  ', True), 'silent-zero')
        self.assertEqual(CLASSIFY(7, '[SKIP] x', True), 'fail')

    def test_nonzero_summary_is_not_success(self):
        for text in ('PASS=2 FAIL=0 SKIP=1', 'SKIP=3', 'Result: 10 PASS, 1 SKIP',
                     'SKIPPED: 2', 'Result: 1 PASS, 0 FAIL, 2 SKIPPED'):
            with self.subTest(text=text):
                self.assertEqual(CLASSIFY(0, text, True), 'skip-or-partial')
        for text in ('FAIL: missing fixture', 'Result: 1 PASS, 2 FAIL, 1 SKIP',
                     'PASS=10 FAIL=02 SKIP=1', '[SKIP] reason\nFAIL=1'):
            with self.subTest(text=text):
                self.assertEqual(CLASSIFY(0, text, True), 'diagnostic')
        for text in ('PASS=10 FAIL=0 SKIP=0', 'SKIPPED: 0', 'FAIL: 0', 'SKIP = 00', 'Result: 1 PASS, 0 FAIL, 0 SKIP',
                     '[PASS] skip invalid rows', 'passed: 10, 0 failed'):
            self.assertEqual(CLASSIFY(0, text, True), 'pass')
        self.assertEqual(CLASSIFY(0, 'FAIL=2 SKIP=3', False), 'pass')

    def test_duplicate_json_keys_are_reported_per_object(self):
        (self.root / 'bad.json').write_text(
            r'{"plan":{"quota":1,"\u0071uota":2}}', encoding='utf8')
        (self.root / 'valid.json').write_text(
            '[{"quota":1},{"quota":2}]', encoding='utf8')
        self.assertEqual(self.invoke().returncode, 1)
        result = json.loads(self.report.read_bytes())
        self.assertEqual(result['totals'], {'json:fail': 1, 'json:pass': 1})
        problems = [r for r in result['checks'] if r['status'] == 'fail']
        self.assertIn('duplicate JSON key', problems[0]['output'])

    def test_failure_takes_priority_over_skip(self):
        self.assertEqual(CLASSIFY(0, 'SKIP=3\r\nFAIL: 2', True), 'diagnostic')
        self.assertEqual(CLASSIFY(0, 'FAIL=0\nSKIP: 01', True), 'skip-or-partial')
        self.assertEqual(CLASSIFY(0, 'FAIL: 0\r\nSKIPPED: 0\r\n', True), 'pass')
        self.assertEqual(CLASSIFY(1, 'PASS=2 FAIL=0', True), 'fail')

    def test_whole_counter_lines_in_any_order(self):
        for summary in ('FAIL: 0, SKIP: 0', 'SKIPPED: 00; PASS: 4; FAILED: 0',
                        ' fail : 0  pass=5 skip:0 ', '\033[32mFAIL: 0, PASS: 3\033[0m\r\n'):
            with self.subTest(summary=summary):
                self.assertEqual(CLASSIFY(0, summary, True), 'pass')
        for summary in ('FAIL: 0 assertions ran', 'SKIP: 0; FAIL: 2',
                        'SKIP: 3\r\nFAIL: 0, FAIL: 1', 'PASS=0\nFAIL: missing fixtures'):
            self.assertEqual(CLASSIFY(0, summary, True), 'diagnostic')
        self.assertEqual(CLASSIFY(7, 'PASS=1', True), 'fail')

    def test_explicit_empty_summary_is_not_a_test_pass(self):
        for summary in ('PASS=0 FAIL=0', 'SKIP: 0, PASSED: 00, FAIL: 0',
                        'PASS=0', 'PASS=8 FAIL=0\r\nPASS=0 FAIL=0'):
            with self.subTest(summary=summary):
                self.assertEqual(CLASSIFY(0, summary, True), 'skip-or-partial')
        self.assertEqual(CLASSIFY(0, 'PASS=0 FAIL=0', False), 'pass')
        self.assertEqual(CLASSIFY(0, 'PASS=12 FAIL=0', True), 'pass')
        self.assertEqual(CLASSIFY(0, 'FAIL=0', True), 'pass')

    @unittest.skipUnless(shutil.which('php'), 'PHP CLI not installed')
    def test_summary_status_is_visible_in_cli_report(self):
        fixtures = {'clean_test': 'FAIL: 0, SKIP: 0', 'empty_test': 'PASS=0 FAIL=0',
                    'mixed_test': 'SKIP: 1, FAIL: 2'}
        for name, summary in fixtures.items():
            (self.root / 'tests/php' / (name + '.php')).write_text(
                "<?php echo '" + summary + "';", encoding='utf8')
        proc = self.invoke('--tests-only', '--tests', *fixtures)
        self.assertEqual(proc.returncode, 1, proc.stderr)
        result = json.loads(self.report.read_bytes())
        rows = {Path(row['file']).stem: row for row in result['checks']}
        self.assertEqual(rows['clean_test']['status'], 'pass')
        self.assertEqual(rows['empty_test']['status'], 'skip-or-partial')
        self.assertEqual(rows['mixed_test']['status'], 'diagnostic')
        self.assertEqual(rows['empty_test']['output'], fixtures['empty_test'])

    def test_named_and_number_first_summaries(self):
        for text in ('PHP certtask_scan_test: PASS=0 FAIL=0', 'Result: 0 PASS, 0 FAIL',
                     'Summary: 0 passed; 0 failed; 0 skipped', '0 PASS, 0 FAIL'):
            with self.subTest(text=text):
                self.assertEqual(CLASSIFY(0, text, True), 'skip-or-partial')
        self.assertEqual(CLASSIFY(0, 'PHP certtask_scan_test: PASS=47 FAIL=0', True), 'pass')
        self.assertEqual(CLASSIFY(0, 'Result: 2 PASS, 0 FAIL, 1 SKIP', True), 'skip-or-partial')
        self.assertEqual(CLASSIFY(0, 'Summary: 3 passed; 1 failed; 0 skipped', True), 'diagnostic')
        self.assertEqual(CLASSIFY(0, 'Result: 0 PASS, 0 FAIL\n[FAIL] broken', True), 'diagnostic')
        self.assertEqual(CLASSIFY(0, '[PASS] example: PASS=0 FAIL=0', True), 'pass')

    def test_success_counters(self):
        for text in ('PASS=3 FAIL=0', 'Result: 41 PASS, 0 FAIL', '[PASS] failed request handled'):
            self.assertEqual(CLASSIFY(0, text, True), 'pass')

    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name) / 'checkout'
        (self.root / 'tests/php').mkdir(parents=True)
        (self.root / 'Makefile').touch()
        self.report = self.root.parent / 'report.json'

    def invoke(self, *args):
        return subprocess.run([sys.executable, '-B', str(GATE), '--root', str(self.root),
                               '--out', str(self.report), *args], capture_output=True, timeout=30)

    def test_json_requires_finite_literals(self):
        for number in ('NaN', 'Infinity', '-Infinity'):
            (self.root / (number + '.json')).write_text('[' + number + ']', encoding='utf8')
        (self.root / 'valid.json').write_text('["NaN", 12]', encoding='utf8')
        self.assertEqual(self.invoke().returncode, 1)
        data = json.loads(self.report.read_bytes())
        self.assertEqual(data['totals'], {'json:fail': 3, 'json:pass': 1})

    def test_no_clobber(self):
        self.report.write_bytes(b'existing')
        self.assertEqual(self.invoke().returncode, 2)
        self.assertEqual(self.report.read_bytes(), b'existing')

    def test_empty_and_unknown(self):
        self.assertEqual(self.invoke('--tests-only').returncode, 2)
        self.assertEqual(self.invoke('--tests', 'unknown_test').returncode, 2)
        self.assertFalse(self.report.exists())


if __name__ == '__main__':
    unittest.main()
