<?php

/*
 * licence Apache-2.0
 */

declare(strict_types=1);

const CHECKER = __DIR__ . '/check-exception-codes.php';

const BASE = <<<'PHP'
    <?php
    namespace Ecotone\Messaging;
    use Ecotone\Api\ErrorCode\ErrorCode;
    class MessagingException extends \Exception
    {
        public function __construct(string $message, ErrorCode $code, ?\Throwable $previous = null)
        {
            parent::__construct($message, $code->value, $previous);
        }
    }
    PHP;

$cases = [
    'unique, grouped, used and listed codes pass' => [
        ['DemoErrorCode' => [10, ['First' => 10001, 'Second' => 10002]]],
        ['DemoErrorCode::First', 'DemoErrorCode::Second'],
        [],
        "10001,DemoErrorCode::First\n10002,DemoErrorCode::Second\n",
        null,
    ],
    'two cases with the same code' => [
        ['DemoErrorCode' => [10, ['First' => 10001]], 'OtherErrorCode' => [10, ['Twin' => 10001]]],
        ['DemoErrorCode::First', 'OtherErrorCode::Twin'],
        [],
        "10001,DemoErrorCode::First\n",
        'code 10001 is used by DemoErrorCode::First and OtherErrorCode::Twin',
    ],
    'a code outside the group of its enum' => [
        ['DemoErrorCode' => [10, ['First' => 11001]]],
        ['DemoErrorCode::First'],
        [],
        "11001,DemoErrorCode::First\n",
        'DemoErrorCode::First = 11001 is outside group 10',
    ],
    'a case no failure uses' => [
        ['DemoErrorCode' => [10, ['First' => 10001, 'Second' => 10002]]],
        ['DemoErrorCode::First'],
        [],
        "10001,DemoErrorCode::First\n10002,DemoErrorCode::Second\n",
        'DemoErrorCode::Second is used by no failure',
    ],
    'a case missing from the list of released codes' => [
        ['DemoErrorCode' => [10, ['First' => 10001]]],
        ['DemoErrorCode::First'],
        [],
        '',
        'DemoErrorCode::First = 10001 is not listed in exception-codes.csv',
    ],
    'a released code given to another failure' => [
        ['DemoErrorCode' => [10, ['Renamed' => 10001]]],
        ['DemoErrorCode::Renamed'],
        [],
        "10001,DemoErrorCode::First\n",
        'code 10001 is listed in exception-codes.csv as DemoErrorCode::First, but DemoErrorCode::Renamed uses it now',
    ],
    'an exception extending the base exception passes' => [
        ['DemoErrorCode' => [10, ['First' => 10001]]],
        ['DemoErrorCode::First'],
        ['Refused' => 'extends \Ecotone\Messaging\MessagingException {}'],
        "10001,DemoErrorCode::First\n",
        null,
    ],
    'an exception whose own constructor takes no code' => [
        ['DemoErrorCode' => [10, ['First' => 10001]]],
        ['DemoErrorCode::First'],
        ['Refused' => 'extends \Ecotone\Messaging\MessagingException { public function __construct(string $message) {} }'],
        "10001,DemoErrorCode::First\n",
        'Demo\Refused (',
    ],
    'an exception extending a PHP exception without a code' => [
        ['DemoErrorCode' => [10, ['First' => 10001]]],
        ['DemoErrorCode::First'],
        ['Refused' => 'extends \RuntimeException {}'],
        "10001,DemoErrorCode::First\n",
        'Demo\Refused',
    ],
    'an exception extending a PHP exception that passes its own code passes' => [
        ['DemoErrorCode' => [10, ['First' => 10001, 'Second' => 10002]]],
        ['DemoErrorCode::First'],
        ['Refused' => 'extends \RuntimeException { public function __construct() { parent::__construct("refused", DemoErrorCode::Second->value); } }'],
        "10001,DemoErrorCode::First\n10002,DemoErrorCode::Second\n",
        null,
    ],
];

$failures = 0;
foreach ($cases as $name => [$enums, $used, $exceptions, $released, $expected]) {
    $directory = demoPackages(enums: $enums, used: $used, exceptions: $exceptions, released: $released);
    exec(sprintf('php %s %s %s 2>&1', escapeshellarg(CHECKER), escapeshellarg($directory . '/packages'), escapeshellarg($directory . '/exception-codes.csv')), $output, $exitCode);
    $text = implode("\n", $output);
    $output = [];
    exec('rm -rf ' . escapeshellarg($directory));
    $passed = $expected === null ? $exitCode === 0 : $exitCode === 1 && str_contains($text, $expected);
    if (! $passed) {
        $failures++;
        fwrite(STDERR, "FAIL {$name}\n  exit {$exitCode}, expected " . ($expected ?? 'success') . "\n  got: {$text}\n\n");
        continue;
    }
    echo "ok   {$name}\n";
}

if ($failures > 0) {
    fwrite(STDERR, "{$failures} of " . count($cases) . " exception code checker cases failed.\n");
    exit(1);
}
echo count($cases) . " exception code checker cases passed.\n";

/**
 * @param array<string, array{0: int, 1: array<string, int>}> $enums
 * @param list<string> $used
 * @param array<string, string> $exceptions
 */
function demoPackages(array $enums, array $used, array $exceptions, string $released): string
{
    $directory = sys_get_temp_dir() . '/exception-codes-' . bin2hex(random_bytes(6));
    mkdir($directory . '/packages/Demo/Api/ErrorCode', 0o777, true);
    mkdir($directory . '/packages/Demo/src', 0o777, true);
    file_put_contents($directory . '/packages/Demo/src/MessagingException.php', preg_replace('/^    /m', '', BASE));
    foreach ($enums as $enum => [$group, $cases]) {
        $body = '';
        foreach ($cases as $case => $value) {
            $body .= "    case {$case} = {$value};\n";
        }
        file_put_contents(
            $directory . "/packages/Demo/Api/ErrorCode/{$enum}.php",
            "<?php\nnamespace Demo\\ErrorCode;\nenum {$enum}: int implements ErrorCode\n{\n    public const GROUP = {$group};\n{$body}}\n"
        );
    }
    $throws = implode("\n", array_map(fn (string $case): string => "throw new \\Ecotone\\Messaging\\MessagingException('refused', {$case});", $used));
    file_put_contents($directory . '/packages/Demo/src/Thrower.php', "<?php\nnamespace Demo;\nfunction refuse(): void\n{\n{$throws}\n}\n");
    foreach ($exceptions as $class => $declaration) {
        file_put_contents($directory . "/packages/Demo/src/{$class}.php", "<?php\nnamespace Demo;\nfinal class {$class} {$declaration}\n");
    }
    file_put_contents($directory . '/exception-codes.csv', "code,case\n" . $released);

    return $directory;
}
