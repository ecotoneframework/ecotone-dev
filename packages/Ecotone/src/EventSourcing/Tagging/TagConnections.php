<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Tagging;

use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Container\DefinedObject;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionResolver;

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
final class TagConnections implements DefinedObject
{
    public const STORED_EVENTS_STAY = 'Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history.';
    public const TWO_NAMES_OF_ONE_DATABASE = 'Two reference names count as two connections, also when they lead to one database.';

    private const ONLY_CONNECTION = 'event store';

    /**
     * @param array<string, string> $connectionsByStreamName
     * @param array<class-string, ?string> $streamNamesByEventSourcedAggregate
     */
    private function __construct(
        private readonly string $eventStoreConnection,
        private readonly array $connectionsByStreamName,
        private readonly array $streamNamesByEventSourcedAggregate,
    ) {
    }

    /**
     * @param array<string, string> $connectionsByStreamName
     * @param array<class-string, ?string> $streamNamesByEventSourcedAggregate
     */
    public static function createWith(string $eventStoreConnection, array $connectionsByStreamName, array $streamNamesByEventSourcedAggregate): self
    {
        return new self(
            eventStoreConnection: $eventStoreConnection,
            connectionsByStreamName: $connectionsByStreamName,
            streamNamesByEventSourcedAggregate: $streamNamesByEventSourcedAggregate,
        );
    }

    /**
     * @param object[] $extensionObjects
     */
    public static function resolveFrom(array $extensionObjects): self
    {
        return ExtensionObjectResolver::resolveUnique(
            className: self::class,
            extensionObjects: $extensionObjects,
            default: self::createWith(eventStoreConnection: self::ONLY_CONNECTION, connectionsByStreamName: [], streamNamesByEventSourcedAggregate: []),
        );
    }

    /**
     * @return string[]
     */
    public function connectionNames(): array
    {
        return array_values(array_unique([$this->eventStoreConnection, ...array_values($this->connectionsByStreamName)]));
    }

    public function connectionOfStream(string $streamName): string
    {
        return $this->connectionsByStreamName[$streamName] ?? $this->eventStoreConnection;
    }

    public function streamOn(string $connection): ?string
    {
        if ($connection === $this->eventStoreConnection) {
            return AggregateDefinitionResolver::DEFAULT_STREAM;
        }
        $streamName = array_search($connection, $this->connectionsByStreamName, true);

        return $streamName === false ? null : (string) $streamName;
    }

    public function describeWaysToReadWhereAStreamIs(string $connection, string $settingName, string $connectionReadWithoutIt, string $streamReadWithoutIt): string
    {
        $connections = implode("', '", $this->connectionNames());

        return "but no stream is on that connection, so no event there carries the tag. Streams are on: '{$connections}'. Name one of these, or leave {$settingName} out to read on '{$connectionReadWithoutIt}', where {$streamReadWithoutIt} is. "
            . "If a stream is on '{$connection}', configure it: StreamConfiguration::create('<stream>')->withConnection('{$connection}').";
    }

    public function isOnEventStoreConnection(string $streamName): bool
    {
        return $this->connectionOfStream($streamName) === $this->eventStoreConnection;
    }

    /**
     * @param class-string $aggregateClass
     */
    public function streamCountingSavesOf(string $aggregateClass): string
    {
        return $this->streamNamesByEventSourcedAggregate[$aggregateClass] ?? AggregateDefinitionResolver::DEFAULT_STREAM;
    }

    /**
     * @param class-string $aggregateClass
     */
    public function countsSavesBesideTheStreamOf(string $aggregateClass): bool
    {
        return array_key_exists($aggregateClass, $this->streamNamesByEventSourcedAggregate);
    }

    /**
     * @param class-string $aggregateClass
     */
    public function declaresNoStream(string $aggregateClass): bool
    {
        return $this->countsSavesBesideTheStreamOf($aggregateClass) && $this->streamNamesByEventSourcedAggregate[$aggregateClass] === null;
    }

    public function describeConnectionOfStream(string $streamName): string
    {
        return "connection '{$this->connectionOfStream($streamName)}'" . ($this->isOnEventStoreConnection($streamName) ? " (the event store's connection)" : '');
    }

    /**
     * @param class-string $aggregateClass
     */
    public function describePlaceCountingSavesOf(string $aggregateClass): string
    {
        $streamName = $this->streamCountingSavesOf($aggregateClass);

        return $this->countsSavesBesideTheStreamOf($aggregateClass)
            ? "with its stream '{$streamName}' on {$this->describeConnectionOfStream($streamName)}"
            : "as every state-based aggregate on {$this->describeConnectionOfStream($streamName)}";
    }

    public function getDefinition(): Definition
    {
        return new Definition(
            className: self::class,
            arguments: [$this->eventStoreConnection, $this->connectionsByStreamName, $this->streamNamesByEventSourcedAggregate],
            factory: 'createWith',
        );
    }
}
