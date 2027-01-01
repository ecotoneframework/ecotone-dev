<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Database;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Dbal\Database\DbalTableManager;
use Ecotone\Dbal\Database\MissingTableInstructions;
use Ecotone\EventSourcing\Dbal\Tag\TaggedEventSchemaFactory;
use Ecotone\Messaging\Config\Container\Definition;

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
final class TagTableManager implements DbalTableManager
{
    public const FEATURE_NAME = 'event_tags';
    public const TAGGED_EVENTS_TABLE = 'ecotone_tagged_events';
    public const TAG_VERSIONS_TABLE = 'ecotone_tag_versions';

    public function __construct(
        private bool $isUsed,
        private string $connectionReferenceName,
        private ?string $consoleInvocationPrefix = null,
    ) {
    }

    public function getFeatureName(): string
    {
        return self::FEATURE_NAME;
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::EVENT_SOURCING_PACKAGE;
    }

    public function isUsed(): bool
    {
        return $this->isUsed;
    }

    public function getCreateTableSql(Connection $connection): string|array
    {
        $schema = TaggedEventSchemaFactory::for($connection);

        return [
            ...$schema->createTaggedEventsTableSql(self::TAGGED_EVENTS_TABLE),
            ...$schema->createTagVersionsTableSql(self::TAG_VERSIONS_TABLE),
        ];
    }

    public function getDropTableSql(Connection $connection): string
    {
        $schema = TaggedEventSchemaFactory::for($connection);

        return implode(";\n", [
            $schema->dropTableSql(self::TAGGED_EVENTS_TABLE),
            $schema->dropTableSql(self::TAG_VERSIONS_TABLE),
        ]);
    }

    public function createTable(Connection $connection): void
    {
        foreach ($this->getCreateTableSql($connection) as $statement) {
            $connection->executeStatement($statement);
        }
    }

    public function dropTable(Connection $connection): void
    {
        $schema = TaggedEventSchemaFactory::for($connection);
        $connection->executeStatement($schema->dropTableSql(self::TAGGED_EVENTS_TABLE));
        $connection->executeStatement($schema->dropTableSql(self::TAG_VERSIONS_TABLE));
    }

    public function isInitialized(Connection $connection): bool
    {
        $schema = TaggedEventSchemaFactory::for($connection);

        return $schema->tableExists($connection, self::TAGGED_EVENTS_TABLE)
            && $schema->tableExists($connection, self::TAG_VERSIONS_TABLE);
    }

    public function getDefinition(): Definition
    {
        return new Definition(self::class, [$this->isUsed, $this->connectionReferenceName, $this->consoleInvocationPrefix]);
    }

    public function getMissingTableInstructions(): string
    {
        return MissingTableInstructions::build(
            featureName: self::FEATURE_NAME,
            tableName: self::TAGGED_EVENTS_TABLE . ', ' . self::TAG_VERSIONS_TABLE,
            consoleInvocationPrefix: $this->consoleInvocationPrefix,
            connectionReferenceName: $this->connectionReferenceName,
        );
    }

    public function isSetUpOn(string $connectionReferenceName): bool
    {
        return $this->connectionReferenceName === $connectionReferenceName;
    }

    public function getTaggedEventOnOtherConnectionInstructions(string $streamName, string $streamConnectionReferenceName): string
    {
        $eventStoreConnection = self::describe($this->connectionReferenceName);
        $streamConnection = self::describe($streamConnectionReferenceName);

        return sprintf(
            "The '%s, %s' table required by the '%s' feature does not exist on %s, where event stream '%s' is stored. "
            . 'Ecotone sets the tag tables up on %s only, where the event store is, so ecotone:migration:database:setup does not create them on %s, '
            . 'and although a decision appending there reads its tags there, #[FromTaggedStream] projections do not, nor does EventStore::loadByCriteria() with a plain tag. '
            . 'Keep a stream with tagged events on the connection of the event store: declare it with %s, '
            . 'or append the tagged events to a stream that is already stored there. '
            . 'Changing the connection of a #[Stream] leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history. '
            . 'If its events do not need tags, remove #[EventTag] from their classes. '
            . 'An event-sourced aggregate always writes tags while Dynamic Consistency Boundary is enabled: keep its stream there too, or remove DynamicConsistencyBoundaryConfiguration.',
            self::TAGGED_EVENTS_TABLE,
            self::TAG_VERSIONS_TABLE,
            self::FEATURE_NAME,
            $streamConnection,
            $streamName,
            $eventStoreConnection,
            $streamConnection,
            $this->connectionReferenceName === DbalConnectionReference::DEFAULT
                ? "#[Stream('{$streamName}')]"
                : "#[Stream('{$streamName}', connectionReferenceName: '{$this->connectionReferenceName}')]",
        );
    }

    private static function describe(string $connectionReferenceName): string
    {
        return $connectionReferenceName === DbalConnectionReference::DEFAULT ? 'the default connection' : "connection '{$connectionReferenceName}'";
    }
}
