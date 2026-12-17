<?php

/*
 * licence Apache-2.0
 *
 * Moves an application from the Ecotone 1.x class names to the 2.0 ones, and lists what is left to change by hand.
 *
 *   php rename-imports.php src tests config                                  report only, changes no file
 *   php rename-imports.php --write src tests config                          rename
 *   php rename-imports.php --check=vendor/autoload.php src tests config      after installing 2.0: list names that do not exist
 */

declare(strict_types=1);

const CONFIGURATION_EXTENSIONS = ['yaml', 'yml', 'xml', 'neon', 'json', 'twig'];
const SKIPPED_DIRECTORIES = ['vendor', 'node_modules', '.git', 'var', 'storage', 'cache'];

const REMOVED_IN_FAVOUR_OF = [
    'Ecotone\Modelling\Attribute\AggregateIdentifier' => 'Ecotone\Api\Attribute\Identifier',
    'Ecotone\Modelling\Attribute\SagaIdentifier' => 'Ecotone\Api\Attribute\Identifier',
    'Ecotone\Modelling\Attribute\AggregateIdentifierMethod' => 'Ecotone\Api\Attribute\IdentifierMethod',
    'Ecotone\Modelling\Attribute\TargetAggregateIdentifier' => 'Ecotone\Api\Attribute\TargetIdentifier',
    'Ecotone\Modelling\Attribute\AggregateVersion' => 'Ecotone\Api\Attribute\Version',
    'Ecotone\Modelling\Attribute\TargetAggregateVersion' => 'Ecotone\Api\Attribute\TargetVersion',
    'Ecotone\Modelling\WithAggregateEvents' => 'Ecotone\Api\Modelling\WithEvents',
];

const CHANGED_BY_HAND = [
    'Ecotone\Messaging\Attribute\ServiceActivator' => 'becomes Ecotone\Api\Attribute\InternalHandler; the second and third positional arguments swapped meaning, so name every argument after the first',
    'Ecotone\EventSourcing\Attribute\Projection' => 'projection v1: becomes Ecotone\Api\Projecting\Projection with #[FromAggregateStream] or #[FromStream], and is rebuilt',
    'Enqueue\AmqpExt\AmqpConnectionFactory' => 'class Ecotone\Api\Amqp\AmqpExtConnectionFactory, registered under the id Ecotone\Api\Amqp\AmqpConnectionFactory',
    'Enqueue\AmqpLib\AmqpConnectionFactory' => 'class Ecotone\Api\Amqp\AmqpLibConnectionFactory, registered under the id Ecotone\Api\Amqp\AmqpConnectionFactory',
    'Ecotone\EventSourcing\ProjectionRunningConfiguration' => 'removed: event-driven is the default, polling becomes #[Polling] or #[Asynchronous] on the projection',
    'Ecotone\EventSourcing\ProjectionManager' => 'removed: use the ecotone:projection:* commands and #[ProjectionStateGateway]',
    'Ecotone\Amqp\Distribution\AmqpDistributedBusConfiguration' => 'removed: DistributedServiceMap replaces it (Enterprise)',
    'Ecotone\Messaging\Transaction\Transactional' => 'removed: it did nothing, delete it',
    'Ecotone\Modelling\Attribute\NotUniqueHandler' => 'removed: it did nothing, delete it',
];

const CALLS_CHANGED_BY_HAND = [
    '/#\[FromStream\([^\n]*::class/' => 'an aggregate is read with #[FromAggregateStream(Aggregate::class)]',
    '/->(?:reply|replyAll)\(/' => 'DeadLetterGateway: replay() and replayAll()',
    '/->getInterfaceToCall\(/' => 'MethodInvocation: getName() for Class::method, or getObjectToInvokeOn() and getMethodName()',
    '/->replaceArgument\(/' => 'MethodInvocation: removed, change the message in a #[Before] interceptor',
    '/->(?:upsertDocument|updateDocument)\(/' => 'DocumentStore: takes the expected version, or DocumentStore::LAST_WRITE_WINS, as fourth argument',
    '/->set(?:StopOnError|Cron|ErrorChannelName|EnabledErrorChannel|FixedRateInMilliseconds|InitialDelayInMilliseconds|ConnectionRetryTemplate|ExecutionTimeLimitInMilliseconds|HandledMessageLimit|MemoryLimitInMegaBytes|ExecutionAmountLimit|FinishWhenNoMessages|FixedRateExpression|CronExpression|MaxMessagePerPoll)\(/' => 'PollingMetadata: set...() is with...()',
    '/::exponentialBackoff(?:WithMaxDelay)?\(/' => 'RetryTemplateBuilder: exponentialBackOff(), exponentialBackOffWithMaxDelay()',
    '/->maxRetryAttempts\(/' => 'RetryTemplateBuilder: maxRetries()',
    '/withAutomaticTableInitialization|withInitializeEventStoreOnStart|withWriteLockStrategy|PersistenceStrategy(?:For)?\(|withEventStreamTableName|withProjectionsTableName/' => 'removed, delete the call',
    '/initializeDatabaseTable:|inMemoryDocumentStore:|enableDocumentStoreStandardRepository:/' => 'DbalConfiguration::withDocumentStore(): arguments removed or renamed',
    '/withSkippedModulePackageNames|allPackagesExcept|ASYNCHRONOUS_PACKAGE|enableAsynchronousProcessing/' => 'module lists name the packages to load: enabledModules',
    '/shouldReplaceExistingHeader|replaceIfExists/' => 'overrideValueFromMetadata',
    '/->getRecorded\w+\(|WithRoutingKey\(|amountOfMessagesToHandle:|maxExecutionTimeInMilliseconds:|failAtError:|bootstrapFlowTestingWithEventStore|bootstrapForTesting/' => 'renamed test support, see references/tests.md',
    '/ecotone:es:[\w-]+|ecotone:deadletter:replayAll/' => 'console command renamed',
];

const RENAMED_AND_REVIEWED_BY_HAND = [
    'Ecotone\Messaging\Scheduling\TimeSpan' => 'now Duration: toMilliseconds() is inMilliseconds(), the unit properties are gone',
    'Ecotone\Messaging\Scheduling\Duration' => 'new Duration(1000) was microseconds and is milliseconds now: name the unit',
    'Ecotone\Dbal\Attribute\MultiTenantConnection' => 'the argument referenceName is connectionReferenceName',
    'Ecotone\Dbal\Attribute\MultiTenantObjectManager' => 'the argument referenceName is connectionReferenceName',
];

$write = false;
$autoload = null;
$paths = [];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--write') {
        $write = true;
    } elseif (str_starts_with($argument, '--check=')) {
        $autoload = substr($argument, strlen('--check='));
    } elseif (str_starts_with($argument, '--')) {
        fail("Unknown option {$argument}. Use --write or --check=vendor/autoload.php.");
    } else {
        $paths[] = $argument;
    }
}
if ($paths === []) {
    fail('Name the directories and files to change, for example: php rename-imports.php src tests config');
}
if ($write && $autoload !== null) {
    fail('--write and --check are two runs: rename first, install Ecotone 2.0, then check.');
}

exit($autoload !== null ? check($autoload, $paths) : rename1xNames($paths, $write));

function rename1xNames(array $paths, bool $write): int
{
    $renames = namespaceMap();
    $changed = 0;
    $notes = [];
    foreach (applicationFiles($paths) as $file) {
        $original = file_get_contents($file);
        $content = $original;
        if (str_ends_with($file, '.php')) {
            $content = expandGroupedImports($content);
        }
        foreach (CHANGED_BY_HAND as $name => $instruction) {
            array_push($notes, ...notesFor($file, $content, $name, $instruction));
        }
        foreach (RENAMED_AND_REVIEWED_BY_HAND as $name => $instruction) {
            array_push($notes, ...notesFor($file, $content, $name, $instruction));
        }
        foreach (CALLS_CHANGED_BY_HAND as $pattern => $instruction) {
            array_push($notes, ...notesForEach($file, $content, $pattern, $instruction));
        }
        if (preg_match(namePattern('Ecotone\Messaging\Scheduling\TimeSpan'), $content) === 1) {
            $content = preg_replace_callback(
                '/(?<=TimeSpan::)with(Milliseconds|Seconds|Minutes|Hours|Days)(?=\()/',
                static fn (array $match) => strtolower($match[1]),
                $content,
            );
        }
        foreach ($renames as $old => $new) {
            if (preg_match(namePattern($old), $content) !== 1) {
                continue;
            }
            if (str_ends_with($file, '.php') && shortName($old) !== shortName($new) && preg_match(importPattern($old), $content) === 1) {
                $content = renameShortName($content, shortName($old), shortName($new));
            }
            $content = preg_replace_callback(
                namePattern($old),
                static fn (array $match) => str_contains($match[0], '\\\\') ? str_replace('\\', '\\\\', $new) : $new,
                $content,
            );
        }
        $content = withoutRepeatedImports($content);
        if ($content === $original) {
            continue;
        }
        $changed++;
        echo($write ? 'renamed  ' : 'would rename  ') . $file . "\n";
        if ($write) {
            file_put_contents($file, $content);
        }
    }

    echo "\n{$changed} file(s) " . ($write ? 'changed' : 'to change; run again with --write to change them') . ".\n";
    if ($notes !== []) {
        echo "\nTo change or review by hand:\n" . implode("\n", array_unique($notes)) . "\n";
    }

    return 0;
}

function check(string $autoload, array $paths): int
{
    if (! is_file($autoload)) {
        fail("{$autoload} does not exist. Run composer install first.");
    }
    require_once $autoload;

    $missing = [];
    foreach (applicationFiles($paths) as $file) {
        $content = file_get_contents($file);
        if (str_ends_with($file, '.php')) {
            $content = expandGroupedImports($content);
        }
        foreach (explode("\n", $content) as $index => $line) {
            preg_match_all('/(?<![\w\\\\])\\\\{0,2}((?:Ecotone|Enqueue)(?:\\\\{1,2}\w+)+)/', $line, $matches);
            foreach ($matches[1] as $match) {
                $name = str_replace('\\\\', '\\', $match);
                if (! class_exists($name) && ! interface_exists($name) && ! trait_exists($name) && ! enum_exists($name)) {
                    $missing[] = $file . ':' . ($index + 1) . '  ' . $name;
                }
            }
        }
    }
    if ($missing === []) {
        echo "Every Ecotone and Enqueue name in these files exists.\n";

        return 0;
    }
    echo implode("\n", $missing) . "\n\n" . count($missing) . " name(s) not found in the installed packages (a namespace, or a name of your own, can be listed too).\n";

    return 1;
}

function namespaceMap(): array
{
    $file = dirname(__DIR__) . '/references/namespace-map-2.0.csv';
    $rows = array_slice(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 1);
    $map = REMOVED_IN_FAVOUR_OF;
    foreach ($rows as $row) {
        [$old, $new] = explode(',', $row);
        $map[$old] = $new;
    }

    return array_diff_key($map, CHANGED_BY_HAND);
}

function applicationFiles(array $paths): iterable
{
    foreach ($paths as $path) {
        if (is_file($path)) {
            yield $path;
            continue;
        }
        if (! is_dir($path)) {
            fail("{$path} is neither a file nor a directory.");
        }
        $directories = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $entry) => ! $entry->isDir() || ! in_array($entry->getFilename(), SKIPPED_DIRECTORIES, true),
        );
        foreach (new RecursiveIteratorIterator($directories) as $entry) {
            if ($entry->getExtension() === 'php' || in_array($entry->getExtension(), CONFIGURATION_EXTENSIONS, true)) {
                yield $entry->getPathname();
            }
        }
    }
}

function expandGroupedImports(string $content): string
{
    return preg_replace_callback(
        '/^([ \t]*)use ((?:Ecotone|Enqueue)\\\\[\w\\\\]*)\{([^}]+)\};/m',
        static function (array $match): string {
            $members = array_filter(array_map('trim', explode(',', $match[3])));

            return implode("\n", array_map(static fn (string $member) => "{$match[1]}use {$match[2]}{$member};", $members));
        },
        $content,
    );
}

function namePattern(string $name): string
{
    return '/(?<!\w)(?<!\w\\\\)' . str_replace('\\\\', '\\\\{1,2}', preg_quote($name, '/')) . '(?!\w|\\\\\w|\\\\\\\\\w)/';
}

function importPattern(string $name): string
{
    return '/^\s*use ' . preg_quote($name, '/') . ';/m';
}

function shortName(string $name): string
{
    return substr($name, (int) strrpos($name, '\\') + 1);
}

function renameShortName(string $content, string $old, string $new): string
{
    $renamed = '';
    $previous = null;
    foreach (token_get_all($content) as $token) {
        [$id, $text] = is_array($token) ? $token : [null, $token];
        $isMember = in_array($previous, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_CLASS], true);
        $renamed .= $id === T_STRING && $text === $old && ! $isMember ? $new : $text;
        if ($id !== T_WHITESPACE) {
            $previous = $id;
        }
    }

    return $renamed;
}

function withoutRepeatedImports(string $content): string
{
    $seen = [];
    $lines = [];
    foreach (explode("\n", $content) as $line) {
        if (preg_match('/^use Ecotone\\\\[\w\\\\]+;$/', $line) === 1) {
            if (isset($seen[$line])) {
                continue;
            }
            $seen[$line] = true;
        }
        $lines[] = $line;
    }

    return implode("\n", $lines);
}

function notesFor(string $file, string $content, string $name, string $instruction): array
{
    if (preg_match(namePattern($name), $content, $match, PREG_OFFSET_CAPTURE) !== 1) {
        return [];
    }
    $line = substr_count(substr($content, 0, $match[0][1]), "\n") + 1;

    return ["{$file}:{$line}  {$name}: {$instruction}"];
}

function notesForEach(string $file, string $content, string $pattern, string $instruction): array
{
    $notes = [];
    foreach (explode("\n", $content) as $index => $line) {
        if (preg_match($pattern, $line, $match) === 1) {
            $notes[] = $file . ':' . ($index + 1) . '  ' . trim($match[0], '(->:') . ': ' . $instruction;
        }
    }

    return $notes;
}

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(2);
}
