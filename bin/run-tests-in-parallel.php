<?php

/*
 * licence Apache-2.0
 */

declare(strict_types=1);

/**
 * Runs the root test suite, or the suites of the packages named, in several processes at once, for a local run
 * that takes minutes.
 *
 * Suites whose tests only share the compose services are split file by file between ParaTest workers.
 * Suites that boot a framework application from a fixed directory (its kernel cache, its storage) keep one
 * PHPUnit process each, started beside the workers. Every process gets its own databases, RabbitMQ virtual
 * host, Redis database and SQS region from bin/parallel-tests/isolate-worker-resources.php.
 *
 * Usage: php bin/run-tests-in-parallel.php [--processes=N] [package ...]
 *   php bin/run-tests-in-parallel.php                 the whole root suite
 *   php bin/run-tests-in-parallel.php Dbal            the suite of packages/Dbal
 *   php bin/run-tests-in-parallel.php Dbal Amqp       the suites of both packages
 */

const SUITES_BOOTING_AN_APPLICATION_FROM_A_FIXED_DIRECTORY = ['Laravel tests', 'Symfony tests', 'Monorepo tests'];
const PROCESSES_THE_SERVICES_HAVE_ROOM_FOR = 23;

$root = dirname(__DIR__);
chdir($root);

$packages = [];
$suitesOfPackages = [];
foreach (simplexml_load_file($root . '/phpunit.xml.dist')->xpath('//testsuites/testsuite') as $suite) {
    foreach ($suite->directory as $directory) {
        $path = explode('/', (string) $directory);
        $package = $path[0] === 'packages' ? $path[1] : $path[0];
        $packages[strtolower($package)] = $package;
        $suitesOfPackages[strtolower($package)][(string) $suite['name']] = (string) $suite['name'];
    }
}
$usage = "Usage: php bin/run-tests-in-parallel.php [--processes=N] [package ...]\nPackages: " . implode(', ', $packages) . "\n";

$processes = null;
$suiteNames = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--processes=(\d+)$/', $argument, $matches) === 1) {
        $processes = (int) $matches[1];
        continue;
    }
    $package = strtolower(preg_replace('#^packages/|/.*$#', '', trim($argument, '/')));
    if (str_starts_with($argument, '-') || ! isset($suitesOfPackages[$package])) {
        fwrite(STDERR, "Unknown argument {$argument}: it is neither --processes=N nor a package with a suite in phpunit.xml.dist.\n{$usage}");
        exit(2);
    }
    $suiteNames += $suitesOfPackages[$package];
}
$runsTheWholeSuite = $suiteNames === [];
$suiteNames = $runsTheWholeSuite ? array_merge(...array_values(array_map('array_values', $suitesOfPackages))) : array_values($suiteNames);
$applicationSuites = array_values(array_intersect(SUITES_BOOTING_AN_APPLICATION_FROM_A_FIXED_DIRECTORY, $suiteNames));
$suitesSplitBetweenWorkers = array_values(array_diff($suiteNames, $applicationSuites));
$mostWorkers = PROCESSES_THE_SERVICES_HAVE_ROOM_FOR - count($applicationSuites);
$cores = (int) shell_exec('nproc 2>/dev/null') ?: 4;
$workers = $processes ?? max(2, min($mostWorkers, intdiv($cores * 3, 4)));
if ($workers < 1 || $workers > $mostWorkers) {
    fwrite(STDERR, "--processes must be between 1 and {$mostWorkers}: there are " . PROCESSES_THE_SERVICES_HAVE_ROOM_FOR . ' SQS regions to give out, and ' . count($applicationSuites) . " of them go to the suites that keep one process each.\n");
    exit(2);
}

$logDirectory = $root . '/var/parallel-tests';
if (! is_dir($logDirectory)) {
    mkdir($logDirectory, 0777, true);
}

$startedAt = microtime(true);
$junitOf = static fn (string $process): string => $logDirectory . '/' . preg_replace('/[^a-z0-9]+/', '-', strtolower($process)) . '.xml';
array_map(static fn (string $junit) => unlink($junit), glob($logDirectory . '/*.xml') ?: []);
$running = [];
foreach ($applicationSuites as $index => $suite) {
    $logFile = $logDirectory . '/' . preg_replace('/[^a-z0-9]+/', '-', strtolower($suite)) . '.log';
    $running[$suite] = [
        'process' => proc_open(
            [PHP_BINARY, 'vendor/bin/phpunit', '--no-coverage', '--testsuite', $suite, '--log-junit', $junitOf($suite)],
            [1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']],
            $pipes,
            $root,
            ['TEST_TOKEN' => (string) ($workers + $index + 1)] + getenv(),
        ),
        'log' => $logFile,
    ];
}

$failedProcesses = [];
if ($suitesSplitBetweenWorkers !== []) {
    echo "Running {$workers} ParaTest workers for: " . ($runsTheWholeSuite ? 'every other suite' : implode(', ', $suitesSplitBetweenWorkers))
        . ($applicationSuites === [] ? '' : ', and one process each for: ' . implode(', ', $applicationSuites)) . "\n\n";
    passthru(
        escapeshellarg(PHP_BINARY) . ' vendor/bin/paratest --no-coverage --processes=' . $workers
        . ' --testsuite ' . escapeshellarg(implode(',', $suitesSplitBetweenWorkers))
        . ' --log-junit ' . escapeshellarg($junitOf('paratest')),
        $exitCode,
    );
    $failedProcesses = $exitCode === 0 ? [] : ['paratest'];
} else {
    echo 'Running one process each for: ' . implode(', ', $applicationSuites) . "\n\n";
}

foreach ($running as $suite => $run) {
    $suiteExitCode = proc_close($run['process']);
    $output = (string) file_get_contents($run['log']);
    echo "\n── {$suite} " . ($suiteExitCode === 0 ? 'passed' : 'FAILED') . " ──\n";
    echo $suiteExitCode === 0
        ? implode("\n", array_slice(explode("\n", rtrim($output)), -3)) . "\n"
        : $output;
    if ($suiteExitCode !== 0) {
        $failedProcesses[] = $suite;
    }
}

/**
 * The processes share one machine, and a test that waits a fixed time for a broker or a consumer can fail only
 * because the machine was busy. The suite is defined by a run of one process, so each failed test is run again
 * alone: the run fails when a test fails alone as well, or when a process failed without naming a test.
 */
$methodsOfFailedTests = [];
$processesFailingWithoutAFailedTest = [];
foreach ($failedProcesses as $process) {
    $failedTests = is_file($junitOf($process)) ? (simplexml_load_file($junitOf($process))->xpath('//testcase[failure or error]') ?: []) : [];
    if ($failedTests === []) {
        $processesFailingWithoutAFailedTest[] = $process;
    }
    foreach ($failedTests as $failedTest) {
        $method = preg_replace('/ with data set .*$/s', '', (string) $failedTest['name']);
        $methodsOfFailedTests[(string) $failedTest['file']][$method] = $method;
    }
}

$testsFailingAloneToo = [];
foreach ($methodsOfFailedTests as $file => $methods) {
    echo "\n── Running again alone: " . implode(', ', $methods) . " in {$file} ──\n";
    passthru(
        escapeshellarg(PHP_BINARY) . ' vendor/bin/phpunit --no-coverage --filter '
        . escapeshellarg('/::(' . implode('|', array_map('preg_quote', $methods)) . ')( with data set .*)?$/') . ' ' . escapeshellarg($file),
        $exitCodeAlone,
    );
    if ($exitCodeAlone !== 0) {
        $testsFailingAloneToo[$file] = $methods;
    }
}

$duration = gmdate('i:s', (int) round(microtime(true) - $startedAt));
if ($processesFailingWithoutAFailedTest !== [] || $testsFailingAloneToo !== []) {
    echo "\nFAILED in {$duration}\n";
    foreach ($processesFailingWithoutAFailedTest as $process) {
        echo "  {$process} failed without naming a failed test: read its output above\n";
    }
    foreach ($testsFailingAloneToo as $file => $methods) {
        echo '  fails alone as well, one of: ' . implode(', ', $methods) . " in {$file}\n";
    }
    exit(1);
}

echo "\nEvery suite passed in {$duration}\n";
foreach ($methodsOfFailedTests as $file => $methods) {
    echo '  failed beside the other processes and passed alone: ' . implode(', ', $methods) . " in {$file}\n";
}
exit(0);
