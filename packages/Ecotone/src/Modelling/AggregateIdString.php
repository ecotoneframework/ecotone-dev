<?php

declare(strict_types=1);

namespace Ecotone\Modelling;

use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function count;

use Ecotone\Api\ErrorCode\ModellingErrorCode;

use function implode;
use function is_int;
use function is_null;

use const JSON_BIGINT_AS_STRING;

use function json_decode;
use function json_encode;
use function reset;
use function sprintf;

use stdClass;

use function str_replace;
use function strcmp;
use function strtolower;
use function uksort;

/**
 * licence Apache-2.0
 */
final class AggregateIdString
{
    /**
     * @param array<string|int, mixed> $identifiers
     */
    public static function ofAggregate(string $aggregateClassName, array $identifiers): string
    {
        if (count($identifiers) > 1) {
            self::assertEveryIdentifierHasAValue($aggregateClassName, $identifiers);
        }

        return self::from($identifiers);
    }

    /**
     * @param array<string, mixed> $identifiers
     */
    public static function from(array $identifiers): string
    {
        if (count($identifiers) === 1) {
            return (string) reset($identifiers);
        }

        return json_encode(
            array_map(static fn (mixed $identifier): ?string => $identifier === null ? null : (string) $identifier, self::inAlphabeticalOrderOfNames($identifiers)),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS,
        );
    }

    /**
     * @param array<string|int, mixed> $identifiers
     * @return array<string|int, mixed>
     */
    public static function inAlphabeticalOrderOfNames(array $identifiers): array
    {
        uksort($identifiers, static function (string|int $name, string|int $otherName): int {
            $name = (string) $name;
            $otherName = (string) $otherName;

            return strcmp(self::withoutUnderscoresAndCase($name), self::withoutUnderscoresAndCase($otherName)) ?: strcmp($name, $otherName);
        });

        return $identifiers;
    }

    /**
     * @return array<string|int, mixed>|null
     */
    public static function identifiersIn(string $aggregateId): ?array
    {
        $identifiers = json_decode($aggregateId, flags: JSON_BIGINT_AS_STRING);

        return $identifiers instanceof stdClass ? (array) $identifiers : null;
    }

    private static function withoutUnderscoresAndCase(string $name): string
    {
        return strtolower(str_replace(search: '_', replace: '', subject: $name));
    }

    /**
     * @param array<string|int, mixed> $identifiers
     */
    private static function assertEveryIdentifierHasAValue(string $aggregateClassName, array $identifiers): void
    {
        $missing = array_keys(array_filter($identifiers, is_null(...)));
        if ($missing === []) {
            return;
        }

        $withoutName = array_filter(array_keys($identifiers), is_int(...));
        $declared = array_diff(array_keys($identifiers), $withoutName);

        throw NoCorrectIdentifierDefinedException::create(sprintf(
            'Aggregate %s has several identifiers (%s), and %s. An aggregate with several identifiers is loaded and stored under all of them, so each needs a value. '
            . "To load it, give every identifier by its name: in the metadata as ['aggregate.id' => [%s]], as a property of the same name or one marked with #[TargetIdentifier] in the message, in the array returned by the expression of #[Fetch], or in the array passed to EventCriteria::aggregate(). "
            . 'To store it, assign every #[Identifier] property before the handler returns.',
            $aggregateClassName,
            implode(', ', $declared),
            match (count($withoutName)) {
                0 => implode(', ', $missing) . (count($missing) === 1 ? ' has no value' : ' have no value'),
                1 => 'they have to be named, but one value was given without a name, where nothing tells which identifier it belongs to',
                default => 'they have to be named, but were given as a list, where nothing tells which value belongs to which identifier',
            },
            implode(', ', array_map(static fn (string $name): string => "'{$name}' => ...", $declared)),
        ), ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing);
    }
}
