#!/usr/bin/env python3

import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parent.parent
REGISTRY_ERROR = (
    'unknown: failed to copy: httpReadSeeker: failed open: unexpected status from '
    'GET request to https://registry-1.docker.io/v2/apache/kafka/manifests/sha256:example: '
)
FAKE_COMMAND = '''#!/usr/bin/env python3
import json
import os
from pathlib import Path
import sys

path = Path(os.environ['COMPOSE_TEST_STATE'])
state = json.loads(path.read_text())
command = Path(sys.argv[0]).name
arguments = sys.argv[1:]
state['calls'].append([command, *arguments])
error = ''
if command == 'docker':
    missing_only = '--policy' in arguments and arguments[arguments.index('--policy') + 1] == 'missing'
    if ('pull' in arguments and not (missing_only and state['cached'])) or ('up' in arguments and not state['pulled']):
        state['calls'].append(['registry', 'GET'])
        state['pulled'] = True
        if state['errors']:
            error = state['errors'].pop(0)
    if 'up' in arguments and not error:
        error = state['startup_error']
path.write_text(json.dumps(state))
if error:
    print(error, file=sys.stderr)
    sys.exit(1)
'''


class ComposePullTest(unittest.TestCase):
    def run_startup(self, entry, errors, startup_error='', cached=False):
        if entry == 'pulse':
            lines = (ROOT / '.github/workflows/pulse.yml').read_text().splitlines()
            start = lines.index('      - name: Start the broker of this transport')
            start = lines.index('        run: |', start) + 1
            body = []
            for line in lines[start:]:
                if line and not line.startswith('          '):
                    break
                body.append(line[10:])
            script = '\n'.join(body).replace('${{ matrix.transport }}', 'kafka')
        else:
            script = (ROOT / 'demo/docker/smoke.sh').read_text().split(
                'step "every container is healthy"', 1
            )[0]

        with tempfile.TemporaryDirectory() as directory:
            temporary = Path(directory)
            state_path = temporary / 'state.json'
            state_path.write_text(json.dumps({
                'calls': [],
                'errors': errors,
                'startup_error': startup_error,
                'pulled': cached,
                'cached': cached,
            }))
            for command in ['docker', 'sleep']:
                path = temporary / command
                path.write_text(FAKE_COMMAND)
                path.chmod(0o755)
            environment = dict(os.environ)
            environment['PATH'] = str(temporary) + os.pathsep + environment['PATH']
            environment['COMPOSE_TEST_STATE'] = str(state_path)
            result = subprocess.run(
                ['bash', '-eu', '-o', 'pipefail', '-c', script],
                cwd=ROOT,
                env=environment,
                capture_output=True,
                text=True,
            )
            return result, json.loads(state_path.read_text())['calls']

    def docker_calls(self, calls, command):
        return [call for call in calls if call[0] == 'docker' and command in call]

    def test_transient_registry_errors_retry_the_pull_then_start_once(self):
        for entry in ['pulse', 'demo']:
            for status in ['502 Bad Gateway', '503 Service Unavailable', '504 Gateway Timeout']:
                with self.subTest(entry=entry, status=status):
                    result, calls = self.run_startup(entry, [REGISTRY_ERROR + status, ''])
                    self.assertEqual(0, result.returncode, result.stderr)
                    self.assertEqual(2, len(self.docker_calls(calls, 'pull')))
                    startups = self.docker_calls(calls, 'up')
                    self.assertEqual(1, len(startups))
                    self.assertIn('--pull', startups[0])
                    self.assertEqual('never', startups[0][startups[0].index('--pull') + 1])
                    self.assertEqual([['sleep', '5']], [call for call in calls if call[0] == 'sleep'])

    def test_registry_retry_exhaustion_fails_before_startup(self):
        for entry in ['pulse', 'demo']:
            with self.subTest(entry=entry):
                result, calls = self.run_startup(entry, [REGISTRY_ERROR + '502 Bad Gateway'] * 4)
                self.assertNotEqual(0, result.returncode)
                self.assertEqual(3, len(self.docker_calls(calls, 'pull')))
                self.assertEqual([], self.docker_calls(calls, 'up'))
                self.assertEqual(2, len([call for call in calls if call[0] == 'sleep']))

    def test_nontransient_pull_failures_stop_without_retry(self):
        failures = [
            REGISTRY_ERROR + '401 Unauthorized',
            REGISTRY_ERROR + '404 Not Found',
            REGISTRY_ERROR + '429 Too Many Requests',
            'manifest unknown: manifest unknown',
            'lookup registry-1.docker.io: no such host',
        ]
        for entry in ['pulse', 'demo']:
            for failure in failures:
                with self.subTest(entry=entry, failure=failure):
                    result, calls = self.run_startup(entry, [failure])
                    self.assertNotEqual(0, result.returncode)
                    self.assertEqual(1, len(self.docker_calls(calls, 'pull')))
                    self.assertEqual([], self.docker_calls(calls, 'up'))
                    self.assertEqual([], [call for call in calls if call[0] == 'sleep'])

    def test_mixed_permanent_and_transient_errors_stop_without_retry(self):
        for entry in ['pulse', 'demo']:
            with self.subTest(entry=entry):
                failure = REGISTRY_ERROR + '502 Bad Gateway\n' + REGISTRY_ERROR + '401 Unauthorized'
                result, calls = self.run_startup(entry, [failure])
                self.assertNotEqual(0, result.returncode)
                self.assertEqual(1, len(self.docker_calls(calls, 'pull')))
                self.assertEqual([], self.docker_calls(calls, 'up'))

    def test_genuine_startup_failure_is_not_retried(self):
        for entry in ['pulse', 'demo']:
            with self.subTest(entry=entry):
                result, calls = self.run_startup(entry, [], 'container is unhealthy')
                self.assertNotEqual(0, result.returncode)
                self.assertEqual(1, len(self.docker_calls(calls, 'pull')))
                self.assertEqual(1, len(self.docker_calls(calls, 'up')))
                self.assertEqual([], [call for call in calls if call[0] == 'sleep'])

    def test_successful_pull_starts_once_without_delay(self):
        for entry in ['pulse', 'demo']:
            with self.subTest(entry=entry):
                result, calls = self.run_startup(entry, [])
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual(1, len(self.docker_calls(calls, 'pull')))
                self.assertEqual(1, len(self.docker_calls(calls, 'up')))
                self.assertEqual([], [call for call in calls if call[0] == 'sleep'])

    def test_cached_images_start_without_contacting_an_unavailable_registry(self):
        for entry in ['pulse', 'demo']:
            with self.subTest(entry=entry):
                result, calls = self.run_startup(
                    entry, [REGISTRY_ERROR + '502 Bad Gateway'] * 4, cached=True
                )
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertEqual([], [call for call in calls if call[0] == 'registry'])
                self.assertEqual(1, len(self.docker_calls(calls, 'up')))
                self.assertEqual([], [call for call in calls if call[0] == 'sleep'])


if __name__ == '__main__':
    unittest.main()
