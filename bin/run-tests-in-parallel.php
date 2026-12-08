<?php

/*
 * licence Apache-2.0
 */

declare(strict_types=1);

/**
 * Runs the root test suite in several processes at once, for a local run that takes minutes.
 *
 * Suites whose tests only share the compose services are split file by file between ParaTest workers.
 * Suites that boot a framework application from a fixed directory (its kernel cache, its storage) keep one
 * PHPUnit process each, started beside the workers. Every process gets its own databases, RabbitMQ virtual
 * host, Redis database and SQS region from bin/parallel-tests/isolate-worker-resources.php.
 *
 * Usage: php bin/run-tests-in-parallel.php [--processes=N]
 */

const SUITES_BOOTING_AN_APPLICATION_FROM_A_FIXED_DIRECTORY = ['Laravel tests', 'Tempest tests', 'Symfony tests', 'Monorepo tests'];
const PROCESSES_THE_SERVICES_HAVE_ROOM_FOR = 15;

$root = dirname(__DIR__);
chdir($root);

$processes = null;
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--processes=(\d+)$/', $argument, $matches) === 1) {
        $processes = (int) $matches[1];
        continue;
    }
    fwrite(STDERR, "Unknown argument {$argument}. Usage: php bin/run-tests-in-parallel.php [--processes=N]\n");
    exit(2);
}

$suiteNames = array_map(
    static fn (SimpleXMLElement $suite): string => (string) $suite['name'],
    simplexml_load_file($root . '/phpunit.xml.dist')->xpath('//testsuites/testsuite'),
);
$applicationSuites = array_values(array_intersect(SUITES_BOOTING_AN_APPLICATION_FROM_A_FIXED_DIRECTORY, $suiteNames));
$mostWorkers = PROCESSES_THE_SERVICES_HAVE_ROOM_FOR - count($applicationSuites);
$cores = (int) shell_exec('nproc 2>/dev/null') ?: 4;
$workers = $processes ?? max(2, min($mostWorkers, intdiv($cores, 2)));
if ($workers < 1 || $workers > $mostWorkers) {
    fwrite(STDERR, "--processes must be between 1 and {$mostWorkers}: Redis has 16 databases and " . count($applicationSuites) . " of them go to the suites that keep one process each.\n");
    exit(2);
}

$logDirectory = $root . '/var/parallel-tests';
if (! is_dir($logDirectory)) {
    mkdir($logDirectory, 0777, true);
}

$startedAt = microtime(true);
$running = [];
foreach ($applicationSuites as $index => $suite) {
    $logFile = $logDirectory . '/' . preg_replace('/[^a-z0-9]+/', '-', strtolower($suite)) . '.log';
    $running[$suite] = [
        'process' => proc_open(
            [PHP_BINARY, 'vendor/bin/phpunit', '--no-coverage', '--testsuite', $suite],
            [1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']],
            $pipes,
            $root,
            ['TEST_TOKEN' => (string) ($workers + $index + 1)] + getenv(),
        ),
        'log' => $logFile,
    ];
}

echo "Running {$workers} ParaTest workers and one process each for: " . implode(', ', $applicationSuites) . "\n\n";
passthru(
    escapeshellarg(PHP_BINARY) . ' vendor/bin/paratest --no-coverage --processes=' . $workers
    . ' --exclude-testsuite ' . escapeshellarg(implode(',', $applicationSuites)),
    $exitCode,
);

foreach ($running as $suite => $run) {
    $suiteExitCode = proc_close($run['process']);
    $output = (string) file_get_contents($run['log']);
    echo "\n── {$suite} " . ($suiteExitCode === 0 ? 'passed' : 'FAILED') . " ──\n";
    echo $suiteExitCode === 0
        ? implode("\n", array_slice(explode("\n", rtrim($output)), -3)) . "\n"
        : $output;
    $exitCode = max($exitCode, $suiteExitCode);
}

printf("\n%s in %s\n", $exitCode === 0 ? 'Every suite passed' : 'Some suites FAILED', gmdate('i:s', (int) round(microtime(true) - $startedAt)));
exit($exitCode);
