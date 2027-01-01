<?php

declare(strict_types=1);

namespace Ecotone\Api\EventSourcing;

use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\EventSourcing\Tagging\StreamConnectionInPhp;
use Ecotone\EventSourcing\Tagging\TagKey;
use Ecotone\Messaging\Support\InvalidArgumentException;

/**
 * licence Apache-2.0
 */
final class AppendCondition
{
    private const STORED_EVENTS_STAY = 'Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history.';
    private const TWO_NAMES_OF_ONE_DATABASE = 'Two reference names count as two connections, also when they lead to one database.';

    /**
     * @param array<string, array{name: string, value: string, expectedVersion: int, decidedBy?: string[], bumpedOnAppend?: bool}> $expectedTagVersions
     * @param array{aggregateType: string, aggregateId: string, expectedVersion: int}|null $aggregateExpectation
     */
    private function __construct(
        private readonly array $expectedTagVersions,
        private readonly ?array $aggregateExpectation,
        private readonly ?string $connectionReferenceName,
    ) {
    }

    public static function empty(): self
    {
        return new self(expectedTagVersions: [], aggregateExpectation: null, connectionReferenceName: null);
    }

    public static function forAggregate(string $aggregateType, string $aggregateId, int $expectedVersion): self
    {
        return new self(
            expectedTagVersions: [],
            aggregateExpectation: [
                'aggregateType' => $aggregateType,
                'aggregateId' => $aggregateId,
                'expectedVersion' => $expectedVersion,
            ],
            connectionReferenceName: null,
        );
    }

    /**
     * @param array<array{name: string, value: string, expectedVersion: int}> $expectedTagVersions
     */
    public static function fromCapturedVersions(array $expectedTagVersions): self
    {
        $indexed = [];
        foreach ($expectedTagVersions as $expectedTagVersion) {
            $indexed[TagKey::of($expectedTagVersion['name'], $expectedTagVersion['value'])] = $expectedTagVersion;
        }

        return new self(expectedTagVersions: $indexed, aggregateExpectation: null, connectionReferenceName: null);
    }

    /**
     * @param array<string, string[]> $decidingScopeNamesByTagKey
     */
    public function withDecidingScopes(array $decidingScopeNamesByTagKey): self
    {
        $expectedTagVersions = $this->expectedTagVersions;
        foreach ($decidingScopeNamesByTagKey as $tagKey => $decidingScopeNames) {
            if (isset($expectedTagVersions[$tagKey])) {
                $expectedTagVersions[$tagKey]['decidedBy'] = $decidingScopeNames;
            }
        }

        return new self(...[...get_object_vars($this), 'expectedTagVersions' => $expectedTagVersions]);
    }

    /**
     * @param string[] $tagKeys
     */
    public function withTagsBumpedOnAppend(array $tagKeys): self
    {
        $expectedTagVersions = $this->expectedTagVersions;
        foreach ($tagKeys as $tagKey) {
            if (isset($expectedTagVersions[$tagKey])) {
                $expectedTagVersions[$tagKey]['bumpedOnAppend'] = true;
            }
        }

        return new self(...[...get_object_vars($this), 'expectedTagVersions' => $expectedTagVersions]);
    }

    /**
     * @internal
     */
    public function readOn(string $connectionReferenceName): self
    {
        return new self(...[...get_object_vars($this), 'connectionReferenceName' => $this->hasTagCondition() ? $connectionReferenceName : null]);
    }

    /**
     * @internal
     */
    public function assertGuardsAppendTo(string $streamName, string $connectionReferenceName): void
    {
        if (! $this->isReadOnOtherConnectionThan($connectionReferenceName)) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            "An append condition read on connection '%1\$s' cannot guard an append to stream '%2\$s' on connection '%3\$s': each connection counts its tags on its own, "
            . 'so a change made after the condition was read would not be noticed. '
            . "Append to a stream on connection '%1\$s': configure this one with %4\$s if its events belong there, or take another stream. "
            . 'Otherwise split the decision into two separate handlers, one for each connection. ' . self::STORED_EVENTS_STAY . ' ' . self::TWO_NAMES_OF_ONE_DATABASE,
            $this->connectionReferenceName,
            $streamName,
            $connectionReferenceName,
            StreamConnectionInPhp::of($streamName, $this->connectionReferenceName),
        ), EventSourcingErrorCode::AppendConditionOfOtherConnection);
    }

    public function mergeWith(self $other): self
    {
        if ($other->connectionReferenceName !== null && $this->isReadOnOtherConnectionThan($other->connectionReferenceName)) {
            throw new InvalidArgumentException(sprintf(
                "Append conditions read on connection '%s' and on connection '%s' cannot be joined: one append is stored on one connection, "
                . 'and each connection counts its tags on its own, so it could not be guarded by both. '
                . 'Guard an append of its own with each condition, or store what they decide on together: '
                . "give the streams of the aggregates and events you load one and the same connection, with StreamConfiguration::create('<stream>')->withConnection('<connection>'). " . self::STORED_EVENTS_STAY . ' ' . self::TWO_NAMES_OF_ONE_DATABASE,
                $this->connectionReferenceName,
                $other->connectionReferenceName,
            ), EventSourcingErrorCode::AppendConditionOfOtherConnection);
        }

        return new self(
            expectedTagVersions: [...$this->expectedTagVersions, ...$other->expectedTagVersions],
            aggregateExpectation: $this->aggregateExpectation ?? $other->aggregateExpectation,
            connectionReferenceName: $this->connectionReferenceName ?? $other->connectionReferenceName,
        );
    }

    private function isReadOnOtherConnectionThan(string $connectionReferenceName): bool
    {
        return $this->connectionReferenceName !== null && $this->connectionReferenceName !== $connectionReferenceName;
    }

    /**
     * @return array<array{name: string, value: string, expectedVersion: int, decidedBy?: string[], bumpedOnAppend?: bool}>
     */
    public function expectedTagVersions(): array
    {
        return array_values($this->expectedTagVersions);
    }

    public function hasTagCondition(): bool
    {
        return $this->expectedTagVersions !== [];
    }

    public function hasAggregateCondition(): bool
    {
        return $this->aggregateExpectation !== null;
    }

    public function aggregateType(): ?string
    {
        return $this->aggregateExpectation['aggregateType'] ?? null;
    }

    public function aggregateId(): ?string
    {
        return $this->aggregateExpectation['aggregateId'] ?? null;
    }

    public function expectedAggregateVersion(): ?int
    {
        return $this->aggregateExpectation['expectedVersion'] ?? null;
    }

    public function isEmpty(): bool
    {
        return $this->expectedTagVersions === [] && $this->aggregateExpectation === null;
    }
}
