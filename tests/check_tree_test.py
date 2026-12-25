"""Regression tests for the offline checker. No external packages required."""
from pathlib import Path
import json
import runpy
import subprocess
import sys
import tempfile
import unittest

GATE = Path(__file__).resolve().parents[1] / 'tools' / 'check-tree.py'
CLASSIFY = runpy.run_path(str(GATE))['classify']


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
