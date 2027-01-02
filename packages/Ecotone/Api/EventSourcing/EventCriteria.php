<?php

declare(strict_types=1);

namespace Ecotone\Api\EventSourcing;

use function array_map;
use function class_exists;
use function count;

use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\EventSourcing\Tagging\AggregateCounterTag;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Modelling\AggregateIdString;

use function get_object_vars;
use function in_array;
use function is_array;

use ReflectionClass;

use function sprintf;

use Stringable;

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 */
final class EventCriteria
{
    /**
     * @param array<array{name: string, value: string}> $tags
     * @param class-string[] $eventTypes
     * @param self[] $branches
     */
    private function __construct(
        public readonly array $tags,
        public readonly array $eventTypes = [],
        private readonly array $branches = [],
        public readonly int $tagSequenceLowerBound = 0,
        public readonly ?int $limit = null,
        public readonly ?AggregateGivenToCriteria $givenAggregate = null,
        public readonly ?string $connection = null,
    ) {
    }

    public static function tag(string $name, string $value): self
    {
        return new self([['name' => $name, 'value' => $value]]);
    }

    /**
     * @param class-string $aggregateClass
     * @param string|int|Stringable|array<string, string|int|Stringable> $identifier
     */
    public static function aggregate(string $aggregateClass, string|int|Stringable|array $identifier): self
    {
        if (! class_exists($aggregateClass)) {
            throw new InvalidArgumentException(sprintf(
                'EventCriteria::aggregate() cannot load the class %s, whose #[AggregateType] and identifiers name the counter tag. Pass the class of an aggregate this application can autoload; the class of an aggregate another service stores has to be installed here too.',
                $aggregateClass,
            ), EventSourcingErrorCode::EventCriteriaAggregateClassNotFound);
        }

        $aggregateType = (new ReflectionClass($aggregateClass))->getAttributes(AggregateType::class)[0] ?? null;
        if ($aggregateType === null) {
            throw new InvalidArgumentException(sprintf(
                'EventCriteria::aggregate() needs %s to declare #[AggregateType] -- its counter tag is named after the aggregate type.',
                $aggregateClass,
            ), EventSourcingErrorCode::EventCriteriaAggregateWithoutAggregateType);
        }

        $identifiers = is_array($identifier) ? $identifier : [$identifier];
        $isOnlyIdentifier = count($identifiers) === 1;

        return new self(
            tags: [['name' => AggregateCounterTag::nameFor($aggregateType->newInstance()->getName()), 'value' => AggregateIdString::from($identifiers)]],
            givenAggregate: new AggregateGivenToCriteria($aggregateClass, array_map(
                static fn (mixed $value): ?string => $value === null && ! $isOnlyIdentifier ? null : (string) $value,
                $identifiers,
            )),
        );
    }

    public static function any(): self
    {
        return new self([]);
    }

    public function andTag(string $name, string $value): self
    {
        $this->assertNarrowsASingleCriterion('andTag');

        return $this->with(['tags' => [...$this->tags, ['name' => $name, 'value' => $value]]]);
    }

    public function ofTypes(string ...$eventTypes): self
    {
        $this->assertNarrowsASingleCriterion('ofTypes');

        return $this->with(['eventTypes' => $eventTypes]);
    }

    public function afterTagSequence(int $tagSequence): self
    {
        $this->assertNarrowsASingleCriterion('afterTagSequence');

        return $this->with(['tagSequenceLowerBound' => $tagSequence]);
    }

    public function limit(int $count): self
    {
        $this->assertNarrowsASingleCriterion('limit');
        if ($count < 1) {
            throw new InvalidArgumentException(sprintf(
                'EventCriteria::limit() needs at least 1 event, %d given. Pass the number of events a page should hold, or leave limit() out to load every matching event.',
                $count,
            ), EventSourcingErrorCode::EventCriteriaLimitBelowOne);
        }

        return $this->with(['limit' => $count]);
    }

    public function onConnection(string $connection): self
    {
        if ($this->branches !== []) {
            return new self(tags: [], eventTypes: [], branches: array_map(static fn (self $branch): self => $branch->onConnection($connection), $this->branches));
        }

        return $this->with(['connection' => $connection]);
    }

    public function or(self $other): self
    {
        foreach ([...$this->branches(), ...$other->branches()] as $branch) {
            if ($branch->limit !== null) {
                throw new InvalidArgumentException(sprintf(
                    'EventCriteria::or() cannot combine a criterion limited with limit(%d) -- a limit counts the events of one criterion in its tag sequence, and the combined branches share no sequence to count in. Load each limited criterion on its own, or drop limit() before combining with or().',
                    $branch->limit,
                ), EventSourcingErrorCode::EventCriteriaOrWithLimitedCriterion);
            }
        }

        return new self([], [], [...$this->branches(), ...$other->branches()]);
    }

    /**
     * @return self[]
     */
    public function branches(): array
    {
        return $this->branches !== [] ? $this->branches : [$this];
    }

    public function matchesEventType(string $eventType): bool
    {
        return $this->eventTypes === [] || in_array($eventType, $this->eventTypes, true);
    }

    /**
     * @param array<string, mixed> $changedProperties
     */
    private function with(array $changedProperties): self
    {
        return new self(...[...get_object_vars($this), ...$changedProperties]);
    }

    private function assertNarrowsASingleCriterion(string $method): void
    {
        if ($this->branches !== []) {
            throw new InvalidArgumentException(sprintf(
                'EventCriteria::%s() cannot narrow an or() combination -- the combined branches would be dropped. Call %s() on each criterion before combining them with or().',
                $method,
                $method,
            ), EventSourcingErrorCode::EventCriteriaNarrowingOrCombination);
        }
    }
}
