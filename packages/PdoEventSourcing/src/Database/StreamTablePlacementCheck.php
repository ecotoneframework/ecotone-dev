<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Database;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Dbal\DbalReconnectableConnectionFactory;
use Ecotone\EventSourcing\Dbal\EventStreamSchemaFactory;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Handler\ReferenceSearchService;

/**
 * licence Apache-2.0
 */
final readonly class StreamTablePlacementCheck
{
    public function __construct(private ReferenceSearchService $references, private string $tableName, private string $refusal)
    {
    }

    /**
     * @param array{stream: string, configuration: string, configured: bool} $stream
     */
    public static function definitionFor(string $tableName, string $connectionReferenceName, array $stream): Definition
    {
        $default = DbalConnectionReference::DEFAULT;

        return new Definition(self::class, [
            new Reference(ReferenceSearchService::class),
            $tableName,
            "The table '{$tableName}' of the stream '{$stream['stream']}' does not exist on connection '{$connectionReferenceName}', but a table of that name exists on the default connection '{$default}'. "
            . "A stream without a connection of its own is on the connection of the default stream, StreamConfiguration::forDefault('{$connectionReferenceName}'), so the set-up would create an empty table there and the events in the other one would not be read. "
            . "If they are the events of this stream, say so: {$stream['configuration']}->withConnection('{$default}'). "
            . "If they are not, or have been moved, use {$stream['configuration']}->withConnection('{$connectionReferenceName}'), and the set-up creates the table.",
        ]);
    }

    public function getDefinition(): Definition
    {
        return new Definition(self::class, [new Reference(ReferenceSearchService::class), $this->tableName, $this->refusal]);
    }

    public function assertCanCreateOn(Connection $connection): void
    {
        if (EventStreamSchemaFactory::for($connection)->tableExists($connection, $this->tableName) || ! $this->references->has(DbalConnectionReference::DEFAULT)) {
            return;
        }

        $factory = $this->references->get(DbalConnectionReference::DEFAULT);
        $connections = $factory instanceof MultiTenantConnectionFactory
            ? $factory->databaseConnectionsOfEveryTenant()
            : [DbalReconnectableConnectionFactory::getWrappedConnection($factory)];

        foreach ($connections as $other) {
            if (EventStreamSchemaFactory::for($other)->tableExists($other, $this->tableName)) {
                throw ConfigurationException::create($this->refusal, DbalEventSourcingErrorCode::StreamTableOnDefaultConnection);
            }
        }
    }
}
