#!/usr/bin/env python3
"""Relay PHP test output and verify one ordered completion record per script."""
import argparse
from pathlib import Path
import re
import sys


SCRIPT = re.compile(rb'tests/php/[a-zA-Z0-9_-]+_test\.php')
OK = b'NP_PHP_OK '
FAILED = b'NP_PHP_FAIL '


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('manifest', type=Path)
    args = parser.parse_args()
    try:
        expected = args.manifest.read_bytes().splitlines()
    except OSError as exc:
        parser.error(str(exc))
    if not expected or len(set(expected)) != len(expected) or not all(map(SCRIPT.fullmatch, expected)):
        parser.error('expected a nonempty, unique php-test-list manifest')

    # Drain to EOF even on a mismatch to preserve the original PHP diagnostics.
    count = 0
    mismatch = None
    for raw in sys.stdin.buffer:
        sys.stdout.buffer.write(raw)
        if FAILED in raw and mismatch is None:
            mismatch = 'a PHP process failed'
        if OK not in raw:
            continue
        # A fixture may end without a newline; make appends the marker at EOL.
        name = raw.rstrip(b'\r\n').partition(OK)[2]
        if mismatch is None and (count >= len(expected) or name != expected[count]):
            wanted = expected[count].decode('ascii') if count < len(expected) else 'end of list'
            mismatch = f'receipt {count + 1}: expected {wanted}'
        count += 1
    if mismatch or count != len(expected):
        reason = mismatch or 'incomplete list'
        print(f'PHP receipts: {reason} ({count}/{len(expected)})', file=sys.stderr)
        return 1
    print(f'PHP receipts verified: {count}/{len(expected)}, ordered')
    return 0


if __name__ == '__main__':
    sys.exit(main())
