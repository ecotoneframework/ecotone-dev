<?php

declare(strict_types=1);

namespace App\Ui;

final readonly class SearchGroups
{
    private const MESSAGES_FIRST = ['command', 'event', 'query'];

    /**
     * @param list<array{kind: string, family: string, name: string, count: int, results: list<array<string, mixed>>}> $groups
     */
    private function __construct(public array $groups)
    {
    }

    /**
     * @param list<array{kind: string, kindLabel: string, family: string, exact: bool, name: string, service: string, matchedBy: array{identifier: string, value: string}|null, ...}> $results
     */
    public static function of(array $results): self
    {
        $byKind = [];
        foreach ($results as $result) {
            $byKind[$result['kind']][] = $result;
        }
        $groups = [];
        foreach ($byKind as $kind => $ofKind) {
            usort($ofKind, static fn (array $one, array $other): int => [$other['exact'], $one['matchedBy'] !== null, mb_strtolower($one['name']), $one['service']] <=> [$one['exact'], $other['matchedBy'] !== null, mb_strtolower($other['name']), $other['service']]);
            $groups[] = ['kind' => (string) $kind, 'family' => $ofKind[0]['family'], 'name' => self::plural($ofKind[0]['kindLabel']), 'count' => count($ofKind), 'results' => $ofKind];
        }
        usort($groups, static fn (array $one, array $other): int => [self::rank($one['kind']), $one['name']] <=> [self::rank($other['kind']), $other['name']]);

        return new self($groups);
    }

    private static function rank(string $kind): int
    {
        $rank = array_search($kind, self::MESSAGES_FIRST, true);

        return $rank === false ? count(self::MESSAGES_FIRST) : $rank;
    }

    private static function plural(string $label): string
    {
        return match (true) {
            str_ends_with($label, 'y') => substr($label, 0, -1) . 'ies',
            str_ends_with($label, 's') => $label . 'es',
            default => $label . 's',
        };
    }
}
