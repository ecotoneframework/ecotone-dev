<?php

declare(strict_types=1);

/*
 * licence Apache-2.0
 */

const BASE_EXCEPTION = 'Ecotone\Messaging\MessagingException';
const CODE_INTERFACE = 'ErrorCode';

$arguments = array_values(array_filter(array_slice($argv, 1), fn (string $argument): bool => $argument !== '--write'));
$write = in_array('--write', $argv, true);
$packages = rtrim($arguments[0] ?? dirname(__DIR__) . '/packages', '/');
$released = $arguments[1] ?? dirname(__DIR__) . '/exception-codes.csv';

$sources = sourceFiles(packages: $packages);
$enums = errorCodeEnums(sources: $sources);
$problems = [
    ...enumProblems(enums: $enums),
    ...unusedCaseProblems(enums: $enums, sources: $sources),
    ...uncodedExceptionProblems(sources: $sources),
];
if ($write && $problems === []) {
    $problems = writeReleased(enums: $enums, released: $released);
}
$problems = [...$problems, ...releasedProblems(enums: $enums, released: $released)];

if ($problems !== []) {
    fwrite(STDERR, "Exception codes are not unique, grouped and stable:\n- " . implode("\n- ", $problems) . "\n");
    exit(1);
}
echo 'Exception codes: ' . array_sum(array_map(fn (array $enum): int => count($enum['cases']), $enums)) . ' codes in ' . count($enums)
    . " enums, each unique, inside its group, used by a failure and listed in " . basename($released) . ", and every Ecotone exception carries one.\n";

/**
 * @return array<string, string> file path => content
 */
function sourceFiles(string $packages): array
{
    $sources = [];
    foreach (glob($packages . '/*', GLOB_ONLYDIR) ?: [] as $package) {
        foreach (sourceDirectories(package: $package) as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($package . '/' . $directory, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() === 'php') {
                    $sources[$file->getPathname()] = (string) file_get_contents($file->getPathname());
                }
            }
        }
    }
    ksort($sources);

    return $sources;
}

/**
 * @return list<string>
 */
function sourceDirectories(string $package): array
{
    $composer = is_file($package . '/composer.json') ? json_decode((string) file_get_contents($package . '/composer.json'), true) : [];
    $directories = [];
    foreach ($composer['autoload']['psr-4'] ?? ['' => ['src', 'Api']] as $paths) {
        foreach ((array) $paths as $path) {
            $directory = trim($path, '/');
            if ($directory !== '' && is_dir($package . '/' . $directory)) {
                $directories[] = $directory;
            }
        }
    }

    return array_values(array_unique($directories));
}

/**
 * @param array<string, string> $sources
 * @return array<string, array{file: string, group: int|null, backed: bool, coded: bool, cases: array<string, string>}>
 */
function errorCodeEnums(array $sources): array
{
    $enums = [];
    foreach ($sources as $file => $content) {
        if (preg_match('/^enum\s+(\w+)\s*(?::\s*(\w+))?\s*(?:implements\s+([^{]+))?\{/m', $content, $enum) !== 1) {
            continue;
        }
        $implements = array_map('trim', explode(',', $enum[3] ?? ''));
        if (! str_ends_with($enum[1], 'ErrorCode') && ! in_array(CODE_INTERFACE, $implements, true)) {
            continue;
        }
        preg_match('/const\s+GROUP\s*=\s*(\d+)\s*;/', $content, $group);
        preg_match_all('/^\s*case\s+(\w+)\s*=\s*([^;]+);/m', $content, $cases, PREG_SET_ORDER);
        $enums[$enum[1] . '@' . $file] = [
            'name' => $enum[1],
            'file' => $file,
            'group' => isset($group[1]) ? (int) $group[1] : null,
            'backed' => ($enum[2] ?? '') === 'int',
            'coded' => in_array(CODE_INTERFACE, $implements, true),
            'cases' => array_column(array_map(fn (array $case): array => [$case[1], trim($case[2])], $cases), 1, 0),
        ];
    }

    return $enums;
}

/**
 * @param array<string, array{name: string, file: string, group: int|null, backed: bool, coded: bool, cases: array<string, string>}> $enums
 * @return list<string>
 */
function enumProblems(array $enums): array
{
    $problems = [];
    $owners = [];
    $names = [];
    foreach ($enums as $enum) {
        $names[$enum['name']][] = $enum['file'];
        if (! $enum['backed'] || ! $enum['coded']) {
            $problems[] = "{$enum['name']} ({$enum['file']}) is not an int-backed enum implementing ErrorCode. Declare it as `enum {$enum['name']}: int implements ErrorCode`.";
        }
        if ($enum['group'] === null || $enum['group'] < 10 || $enum['group'] > 99) {
            $problems[] = "{$enum['name']} ({$enum['file']}) declares no group. Add `public const GROUP = NN;` with the two-digit group its codes start with.";
            continue;
        }
        foreach ($enum['cases'] as $case => $value) {
            if (preg_match('/^\d{5}$/', $value) !== 1 || intdiv((int) $value, 1000) !== $enum['group']) {
                $problems[] = "{$enum['name']}::{$case} = {$value} is outside group {$enum['group']}. Give it a five-digit code from {$enum['group']}000 to {$enum['group']}999.";
                continue;
            }
            $owners[$value][] = "{$enum['name']}::{$case}";
        }
    }
    foreach ($owners as $value => $cases) {
        if (count($cases) > 1) {
            $problems[] = "code {$value} is used by " . implode(' and ', $cases) . '. Give each failure its own code: renumber the newer case to a code no case uses.';
        }
    }
    foreach ($names as $name => $files) {
        if (count($files) > 1) {
            $problems[] = "{$name} is declared in " . implode(' and ', $files) . '. Name each enum of error codes differently, so a case is found by its enum name.';
        }
    }

    return $problems;
}

/**
 * @param array<string, array{name: string, file: string, cases: array<string, string>}> $enums
 * @param array<string, string> $sources
 * @return list<string>
 */
function unusedCaseProblems(array $enums, array $sources): array
{
    $used = [];
    foreach ($sources as $content) {
        if (preg_match_all('/\b(\w+ErrorCode)::(\w+)\b/', $content, $references, PREG_SET_ORDER) > 0) {
            foreach ($references as $reference) {
                $used[$reference[1] . '::' . $reference[2]] = true;
            }
        }
    }
    $problems = [];
    foreach ($enums as $enum) {
        foreach (array_keys($enum['cases']) as $case) {
            if (! isset($used["{$enum['name']}::{$case}"])) {
                $problems[] = "{$enum['name']}::{$case} is used by no failure. Pass it where the failure is thrown, or remove the case.";
            }
        }
    }

    return $problems;
}

/**
 * @param array<string, string> $sources
 * @return list<string>
 */
function uncodedExceptionProblems(array $sources): array
{
    $parents = [];
    $files = [];
    foreach ($sources as $file => $content) {
        if (preg_match('/^(?:(?:final|abstract|readonly)\s+)*class\s+(\w+)\s+extends\s+(\\\\?[\w\\\\]+)/m', $content, $class) !== 1) {
            continue;
        }
        preg_match('/^namespace\s+([^;]+);/m', $content, $namespace);
        $name = ($namespace[1] ?? '') . '\\' . $class[1];
        $parents[$name] = qualified(name: $class[2], namespace: $namespace[1] ?? '', content: $content);
        $files[$name] = $file;
    }
    $problems = [];
    if (isset($files[BASE_EXCEPTION]) && preg_match('/public\s+function\s+__construct\(string \$message, ErrorCode \$code,/', $sources[$files[BASE_EXCEPTION]]) !== 1) {
        $problems[] = BASE_EXCEPTION . ' no longer requires a code. Keep its constructor `public function __construct(string $message, ErrorCode $code, ?Throwable $previous = null)`.';
    }
    foreach ($parents as $class => $parent) {
        $ancestor = $parent;
        while (isset($parents[$ancestor]) && $ancestor !== BASE_EXCEPTION) {
            $ancestor = $parents[$ancestor];
        }
        if ($class === BASE_EXCEPTION || preg_match('/(Exception|Error)$/', $ancestor) !== 1) {
            continue;
        }
        if ($ancestor === BASE_EXCEPTION) {
            if (preg_match('/function\s+__construct\(/', $sources[$files[$class]]) === 1 && preg_match('/function\s+__construct\([^)]*\bErrorCode\s+\$/s', $sources[$files[$class]]) !== 1 && preg_match('/\b\w+ErrorCode::\w+/', $sources[$files[$class]]) !== 1) {
                $problems[] = "{$class} ({$files[$class]}) declares its own constructor without a code. Take an `ErrorCode $code` parameter and pass it to the parent constructor, or pass a case of its own.";
            }
            continue;
        }
        if (preg_match('/\b\w+ErrorCode::\w+/', $sources[$files[$class]]) !== 1) {
            $problems[] = "{$class} ({$files[$class]}) extends {$ancestor} and carries no code. Extend " . BASE_EXCEPTION . ', whose constructor requires an ErrorCode, or pass `XxxErrorCode::Case->value` as the code where it is constructed.';
        }
    }

    return $problems;
}

function qualified(string $name, string $namespace, string $content): string
{
    if (str_starts_with($name, '\\')) {
        return substr($name, 1);
    }
    $first = explode('\\', $name)[0];
    if (preg_match('/^use\s+([\w\\\\]+?)(?:\s+as\s+(\w+))?;/m', $content) === 1) {
        preg_match_all('/^use\s+([\w\\\\]+?)(?:\s+as\s+(\w+))?;/m', $content, $uses, PREG_SET_ORDER);
        foreach ($uses as $use) {
            $alias = $use[2] ?? substr(strrchr('\\' . $use[1], '\\'), 1);
            if ($alias === $first) {
                return $use[1] . substr($name, strlen($first));
            }
        }
    }

    return ltrim($namespace . '\\' . $name, '\\');
}

/**
 * @return array<string, string> code => "Enum::Case"
 */
function releasedCodes(string $released): array
{
    $codes = [];
    foreach (is_file($released) ? file($released, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
        [$code, $case] = explode(',', $line) + [1 => ''];
        if (ctype_digit($code)) {
            $codes[$code] = $case;
        }
    }

    return $codes;
}

/**
 * @param array<string, array{name: string, cases: array<string, string>}> $enums
 * @return list<string>
 */
function releasedProblems(array $enums, string $released): array
{
    $codes = releasedCodes(released: $released);
    $problems = [];
    foreach ($enums as $enum) {
        foreach ($enum['cases'] as $case => $value) {
            $name = "{$enum['name']}::{$case}";
            if (! isset($codes[$value])) {
                $problems[] = "{$name} = {$value} is not listed in " . basename($released) . '. Run `php bin/check-exception-codes.php --write` and commit the list.';
            } elseif ($codes[$value] !== $name) {
                $problems[] = "code {$value} is listed in " . basename($released) . " as {$codes[$value]}, but {$name} uses it now. A listed code keeps its meaning: give {$name} a code no case ever used.";
            }
        }
    }

    return $problems;
}

/**
 * @param array<string, array{name: string, cases: array<string, string>}> $enums
 * @return list<string>
 */
function writeReleased(array $enums, string $released): array
{
    $codes = releasedCodes(released: $released);
    foreach ($enums as $enum) {
        foreach ($enum['cases'] as $case => $value) {
            $codes[$value] ??= "{$enum['name']}::{$case}";
        }
    }
    ksort($codes);
    $lines = ['code,case'];
    foreach ($codes as $code => $case) {
        $lines[] = "{$code},{$case}";
    }
    file_put_contents($released, implode("\n", $lines) . "\n");

    return [];
}
