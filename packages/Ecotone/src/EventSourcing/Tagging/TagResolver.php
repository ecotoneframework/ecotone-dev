<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Tagging;

use function array_diff;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_key_first;
use function array_keys;
use function array_slice;
use function count;

use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\EventSourcing\AppendCondition;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\EventSourcing\Mapping\EventMapper;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateClassDefinition;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionRegistry;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionResolver;
use Ecotone\Modelling\AggregateIdString;
use Ecotone\Modelling\NoCorrectIdentifierDefinedException;

use function implode;
use function is_object;
use function is_string;
use function min;

use const PHP_INT_MAX;

use function sprintf;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 */
final class TagResolver
{
    public function __construct(
        private readonly EventTagRegistry $eventTagRegistry,
        private readonly AggregateCounterTags $aggregateCounterTags,
        private readonly EventMapper $eventMapper,
        private readonly AggregateDefinitionRegistry $aggregateDefinitionRegistry,
    ) {
    }

    /**
     * @param array<object|array> $events
     */
    public function resolveEvents(array $events): EventsTags
    {
        $perEvent = [];
        foreach ($events as $event) {
            $perEvent[] = $this->tagsCarriedBy($event);
        }

        return new EventsTags($perEvent);
    }

    /**
     * @param array<object|array> $events
     */
    public function resolveAppend(array $events, ?AppendCondition $appendCondition): AppendedTags
    {
        return $this->resolve($events, $appendCondition, bumpsEveryConditionTag: false, incrementsUncapturedTags: $appendCondition?->hasTagCondition() ?? false);
    }

    public function resolveGuardedBump(AppendCondition $appendCondition): AppendedTags
    {
        return $this->resolve([], $appendCondition, bumpsEveryConditionTag: true, incrementsUncapturedTags: false);
    }

    public function withIdentifiersInAlphabeticalOrder(EventCriteria $criteria): EventCriteria
    {
        $ordered = null;
        foreach ($criteria->branches() as $branch) {
            $orderedBranch = $this->branchWithIdentifiersInAlphabeticalOrder($branch);
            $ordered = $ordered === null ? $orderedBranch : $ordered->or($orderedBranch);
        }

        return $ordered;
    }

    /**
     * @return array<string, array{name: string, value: string}>
     */
    public function tagsOfCriteria(EventCriteria $criteria): array
    {
        $tags = [];
        foreach ($criteria->branches() as $branch) {
            foreach ($branch->tags as $tag) {
                $tags[TagKey::of($tag['name'], $tag['value'])] = $tag;
            }
        }

        return $tags;
    }

    /**
     * @return array<string, array{name: string, value: string}>
     */
    public function countedTagsOfCriteria(EventCriteria $criteria): array
    {
        $tags = [];
        foreach ($this->tagsOfCriteria($criteria) as $key => $tag) {
            if (! $this->eventTagRegistry->isFilterOnly($tag['name'])) {
                $tags[$key] = $tag;
            }
        }

        return $tags;
    }

    /**
     * @return array{name: string, value: string}|null
     */
    public function positionTagOf(EventCriteria $branch): ?array
    {
        foreach ($branch->tags as $tag) {
            if (! $this->eventTagRegistry->isFilterOnly($tag['name'])) {
                return $tag;
            }
        }

        return $branch->tags[0] ?? null;
    }

    /**
     * @return array<string, int>
     */
    public function pushDownableTagSequenceLowerBounds(EventCriteria $criteria): array
    {
        $bounds = [];
        $unsafe = [];
        foreach ($criteria->branches() as $branch) {
            $positionTag = $this->positionTagOf($branch);
            $positionTagKey = $positionTag === null ? null : TagKey::of($positionTag['name'], $positionTag['value']);

            foreach ($branch->tags as $tag) {
                $tagKey = TagKey::of($tag['name'], $tag['value']);
                if ($tagKey !== $positionTagKey || $branch->tagSequenceLowerBound === 0) {
                    $unsafe[$tagKey] = true;
                }
            }

            if ($positionTagKey !== null && $branch->tagSequenceLowerBound > 0) {
                $bounds[$positionTagKey] = min($bounds[$positionTagKey] ?? PHP_INT_MAX, $branch->tagSequenceLowerBound);
            }
        }

        return array_diff_key($bounds, $unsafe);
    }

    /**
     * @param Event[] $eventsInSequenceOrder
     * @return Event[]
     */
    public function pageOf(array $eventsInSequenceOrder, EventCriteria $criteria): array
    {
        if ($criteria->limit === null || count($eventsInSequenceOrder) <= $criteria->limit) {
            return $eventsInSequenceOrder;
        }

        $positionTag = $this->positionTagOf($criteria);
        $positionTagKey = TagKey::of($positionTag['name'], $positionTag['value']);
        $page = array_slice($eventsInSequenceOrder, 0, $criteria->limit);
        $lastSequenceOfPage = MatchedTagSequences::of($page[$criteria->limit - 1], $positionTagKey);

        foreach (array_slice($eventsInSequenceOrder, $criteria->limit) as $event) {
            if (MatchedTagSequences::of($event, $positionTagKey) !== $lastSequenceOfPage) {
                break;
            }
            $page[] = $event;
        }

        return $page;
    }

    public function matchesEventTypeOf(EventCriteria $criteria, Event $event): bool
    {
        $payload = $event->getPayload();

        return $criteria->matchesEventType(is_object($payload) ? $payload::class : $this->eventMapper->mapNameToEventType($event->eventName));
    }

    /**
     * @param Event[] $events
     * @return Event[]
     */
    public function eventsMatching(array $events, EventCriteria $criteria): array
    {
        $positionTag = $criteria->tagSequenceLowerBound > 0 ? $this->positionTagOf($criteria) : null;
        $positionTagKey = $positionTag === null ? null : TagKey::of($positionTag['name'], $positionTag['value']);

        $matching = [];
        foreach ($events as $event) {
            if (! $this->matchesEventTypeOf($criteria, $event) || ! $this->carriesAll($event, $criteria->tags)) {
                continue;
            }

            if ($positionTagKey !== null && (MatchedTagSequences::of($event, $positionTagKey) ?? 0) <= $criteria->tagSequenceLowerBound) {
                continue;
            }

            $matching[] = $event;
        }

        return $matching;
    }

    private function branchWithIdentifiersInAlphabeticalOrder(EventCriteria $branch): EventCriteria
    {
        $ordered = EventCriteria::any();
        foreach ($branch->tags as $position => $tag) {
            $ordered = $ordered->andTag($tag['name'], $position === 0
                ? $this->aggregateIdOfCriterion($branch, $tag['name'], $tag['value'])
                : $this->aggregateIdInAlphabeticalOrder($tag['name'], $tag['value']));
        }
        $ordered = $ordered->ofTypes(...$branch->eventTypes)->afterTagSequence($branch->tagSequenceLowerBound);

        if ($branch->connection !== null) {
            $ordered = $ordered->onConnection($branch->connection);
        }

        return $branch->limit === null ? $ordered : $ordered->limit($branch->limit);
    }

    private function aggregateIdOfCriterion(EventCriteria $criterion, string $tagName, string $aggregateId): string
    {
        $identifiers = $criterion->givenAggregate?->identifiers;
        if ($identifiers === null) {
            return $this->aggregateIdInAlphabeticalOrder($tagName, $aggregateId);
        }

        if (count($identifiers) !== 1) {
            return $this->aggregateIdOf($criterion->givenAggregate->aggregateClass, $identifiers);
        }

        $aggregateClass = $this->aggregateCounterTags->aggregateClassCountedBy($tagName);
        if ($aggregateClass === null || ! $this->aggregateDefinitionRegistry->getFor($aggregateClass)->hasSeveralIdentifiers()) {
            return $aggregateId;
        }

        $isGivenByName = is_string(array_key_first($identifiers));

        return $this->aggregateIdOf($aggregateClass, ($isGivenByName ? null : AggregateIdString::identifiersIn($aggregateId)) ?? $identifiers);
    }

    /**
     * @param class-string $aggregateClass
     * @param array<string|int, mixed> $identifiers
     */
    private function aggregateIdOf(string $aggregateClass, array $identifiers): string
    {
        $aggregateDefinition = $this->aggregateDefinitionRegistry->has($aggregateClass)
            ? $this->aggregateDefinitionRegistry->getFor($aggregateClass)
            : AggregateDefinitionResolver::resolve($aggregateClass, InterfaceToCallRegistry::createEmpty());

        if (! $aggregateDefinition->hasSeveralIdentifiers()) {
            throw $this->notOneIdentifier($aggregateDefinition, $identifiers);
        }

        $undeclared = array_diff(array_keys($identifiers), $aggregateDefinition->getIdentifierNames());
        $undeclaredNames = array_filter($undeclared, is_string(...));
        $aggregateId = AggregateIdString::ofAggregate(
            $aggregateClass,
            $aggregateDefinition->inDeclaredOrder(array_diff_key($identifiers, array_flip($undeclaredNames))),
        );
        if ($undeclared !== []) {
            $withoutName = count($undeclared) - count($undeclaredNames);

            throw new InvalidArgumentException(sprintf(
                'EventCriteria::aggregate() was given %s for %s, which declares the identifiers (%s). Give a value for each declared identifier under its own name and nothing else.',
                implode(', ', [...$undeclaredNames, ...match ($withoutName) {
                    0 => [],
                    1 => ['one value without a name'],
                    default => ["{$withoutName} values without a name"],
                }]),
                $aggregateClass,
                implode(', ', $aggregateDefinition->getIdentifierNames()),
            ), EventSourcingErrorCode::EventCriteriaAggregateIdentifierNotDeclared);
        }

        return $aggregateId;
    }

    /**
     * @param array<string|int, mixed> $identifiers
     */
    private function notOneIdentifier(AggregateClassDefinition $aggregateDefinition, array $identifiers): NoCorrectIdentifierDefinedException
    {
        $identifierName = implode(', ', $aggregateDefinition->getIdentifierNames());
        if ($identifiers === []) {
            return NoCorrectIdentifierDefinedException::create(sprintf(
                'EventCriteria::aggregate() was given an empty array for %s, which has one identifier (%s). Pass its value.',
                $aggregateDefinition->getClassName(),
                $identifierName,
            ), ModellingErrorCode::AggregateIdentifierValueMissing);
        }

        return NoCorrectIdentifierDefinedException::create(sprintf(
            'EventCriteria::aggregate() was given %d values for %s, which has one identifier (%s). Pass the value of that identifier alone; to watch several aggregates, combine one criterion for each with or().',
            count($identifiers),
            $aggregateDefinition->getClassName(),
            $identifierName,
        ), ModellingErrorCode::AggregateIdentifierIsArray);
    }

    private function aggregateIdInAlphabeticalOrder(string $tagName, string $aggregateId): string
    {
        $aggregateClass = $this->aggregateCounterTags->aggregateClassCountedBy($tagName);
        if ($aggregateClass === null) {
            return $aggregateId;
        }

        $aggregateDefinition = $this->aggregateDefinitionRegistry->getFor($aggregateClass);
        $identifiers = $aggregateDefinition->hasSeveralIdentifiers() ? AggregateIdString::identifiersIn($aggregateId) : null;

        return $identifiers === null ? $aggregateId : AggregateIdString::from($aggregateDefinition->inDeclaredOrder($identifiers));
    }

    /**
     * @param array<object|array> $events
     */
    private function resolve(array $events, ?AppendCondition $appendCondition, bool $bumpsEveryConditionTag, bool $incrementsUncapturedTags): AppendedTags
    {
        $conditionVersions = [];
        foreach ($appendCondition?->expectedTagVersions() ?? [] as $expected) {
            $conditionVersions[TagKey::of($expected['name'], $expected['value'])] = $expected;
        }

        $aggregateCounterTags = $this->counterTagOfSavedAggregate($appendCondition);

        return new AppendedTags(
            $this->resolveEvents($events),
            $conditionVersions,
            $aggregateCounterTags,
            $this->aggregateTypesOfCounterTags([...$conditionVersions, ...$aggregateCounterTags]),
            $bumpsEveryConditionTag,
            $incrementsUncapturedTags,
        );
    }

    /**
     * @param array<array{name: string, value: string}> $requiredTags
     */
    private function carriesAll(Event $event, array $requiredTags): bool
    {
        $carried = [];
        foreach ($this->tagsCarriedBy($event) as $tag) {
            $carried[TagKey::of($tag['name'], $tag['value'])] = true;
        }

        foreach ($requiredTags as $requiredTag) {
            if (! isset($carried[TagKey::of($requiredTag['name'], $requiredTag['value'])])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<array{name: string, value: string, counted: bool}>
     */
    private function tagsCarriedBy(object|array $event): array
    {
        $payload = $event instanceof Event ? $event->getPayload() : $event;
        if (! is_object($payload)) {
            return [];
        }

        $tags = [];
        foreach ($this->eventTagRegistry->tagsFor($payload) as $tag) {
            $tags[] = ['name' => $tag['name'], 'value' => $tag['value'], 'counted' => ! $this->eventTagRegistry->isFilterOnly($tag['name'])];
        }

        return $tags;
    }

    /**
     * @return array<string, array{name: string, value: string}>
     */
    private function counterTagOfSavedAggregate(?AppendCondition $appendCondition): array
    {
        if ($appendCondition === null || ! $appendCondition->hasAggregateCondition() || ! $this->aggregateCounterTags->counts($appendCondition->aggregateType())) {
            return [];
        }

        $counterTag = $this->aggregateCounterTags->counterTagOf($appendCondition->aggregateType(), $appendCondition->aggregateId());

        return [TagKey::of($counterTag['name'], $counterTag['value']) => $counterTag];
    }

    /**
     * @param array<string, array{name: string, value: string}> $tags
     * @return array<string, string>
     */
    private function aggregateTypesOfCounterTags(array $tags): array
    {
        $aggregateTypes = [];
        foreach ($tags as $key => $tag) {
            $aggregateType = $this->aggregateCounterTags->aggregateTypeCountedBy($tag['name']);
            if ($aggregateType !== null) {
                $aggregateTypes[$key] = $aggregateType;
            }
        }

        return $aggregateTypes;
    }
}
