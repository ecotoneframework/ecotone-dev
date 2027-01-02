<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Projecting\PartitionState;

use function array_key_first;
use function count;

use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\EventSourcing\ErrorCode\DbalProjectingErrorCode;
use Ecotone\Api\Projecting\EventStreamingChannelAdapter;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\DefinedObject;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Projecting\StreamFilter;

use function in_array;
use function sprintf;

/**
 * licence Apache-2.0
 */
final class ProjectionStateSharedByTenants implements DefinedObject
{
    private const ONE_POSITION_TAKEN_FOR_THE_NEXT_TENANT = "%s reads the %s on the multi-tenant connection '%s' with one position for the whole stream, but its state, with that position, is kept on the default connection, which all tenants share. "
        . 'The position of one tenant would be taken for the next one, and events of that tenant would be left out. ';
    private const POSITION_OF_A_PARTITION_TAKEN_FOR_THE_OTHER_TENANT = "%s reads the %s on the multi-tenant connection '%s', but its state, with the position of each partition, is kept on the default connection, which all tenants share. "
        . 'Where two tenants have the same partition, such as an aggregate id or a tag value, the position of one would be taken for the other, and events would be left out. ';

    /**
     * @param array<string, string> $refusals
     */
    public function __construct(private array $refusals)
    {
    }

    /**
     * @param array<string, StreamFilter[]> $globalProjectionStreamFilters
     * @param array<string, StreamFilter[]> $partitionedProjectionStreamFilters
     * @param string[] $pollingProjectionNames
     * @param EventStreamingChannelAdapter[] $eventStreamingChannelAdapters
     * @param MultiTenantConfiguration[] $multiTenantConfigurations
     */
    public static function resolvedFrom(array $globalProjectionStreamFilters, array $partitionedProjectionStreamFilters, array $pollingProjectionNames, array $eventStreamingChannelAdapters, array $multiTenantConfigurations, StreamTableRegistry $streamTableRegistry): self
    {
        if (count($multiTenantConfigurations) !== 1 || $multiTenantConfigurations[0]->getReferenceName() === DbalConnectionReference::DEFAULT) {
            return new self([]);
        }

        $tenants = $multiTenantConfigurations[0];
        $tenantsConnection = $tenants->getReferenceName();
        $refusals = self::refusalsOf(projectionStreamFilters: $globalProjectionStreamFilters, consequence: self::ONE_POSITION_TAKEN_FOR_THE_NEXT_TENANT, pollingProjectionNames: $pollingProjectionNames, tenants: $tenants, streamTableRegistry: $streamTableRegistry)
            + self::refusalsOf(projectionStreamFilters: $partitionedProjectionStreamFilters, consequence: self::POSITION_OF_A_PARTITION_TAKEN_FOR_THE_OTHER_TENANT, pollingProjectionNames: $pollingProjectionNames, tenants: $tenants, streamTableRegistry: $streamTableRegistry);
        foreach ($eventStreamingChannelAdapters as $adapter) {
            if ($streamTableRegistry->connectionReferenceFor($adapter->fromStream) === $tenantsConnection) {
                $refusals[$adapter->getProjectionName()] = self::refusalOf(
                    consequence: self::ONE_POSITION_TAKEN_FOR_THE_NEXT_TENANT,
                    reader: "EventStreamingChannelAdapter '{$adapter->endpointId}'",
                    source: "stream '{$adapter->fromStream}'",
                    tenants: $tenants,
                    waysOut: 'An EventStreamingChannelAdapter runs for no tenant, so it cannot read events that are split by tenant: store the events it is to send on a connection that is not multi-tenant.',
                );
            }
        }

        return new self($refusals);
    }

    public function refuseAny(): void
    {
        if ($this->refusals !== []) {
            $this->refuse((string) array_key_first($this->refusals));
        }
    }

    public function refuse(string $projectionName): void
    {
        if (isset($this->refusals[$projectionName])) {
            throw ConfigurationException::create($this->refusals[$projectionName], DbalProjectingErrorCode::ProjectionStateSharedByTenants);
        }
    }

    public function getDefinition(): Definition
    {
        return new Definition(self::class, [$this->refusals]);
    }

    /**
     * @param array<string, StreamFilter[]> $projectionStreamFilters
     * @param string[] $pollingProjectionNames
     * @return array<string, string>
     */
    private static function refusalsOf(array $projectionStreamFilters, string $consequence, array $pollingProjectionNames, MultiTenantConfiguration $tenants, StreamTableRegistry $streamTableRegistry): array
    {
        $refusals = [];
        foreach ($projectionStreamFilters as $projectionName => $filters) {
            foreach ($filters as $filter) {
                $streamName = $filter->tag === null ? $filter->streamName : StreamTableRegistry::DEFAULT_STREAM;
                $connection = $filter->connection ?? $streamTableRegistry->connectionReferenceFor($streamName);
                if ($connection !== $tenants->getReferenceName()) {
                    continue;
                }

                $refusals[$projectionName] = self::refusalOf(
                    consequence: $consequence,
                    reader: "Projection '{$projectionName}'",
                    source: $filter->tag === null ? "stream '{$streamName}'" : "tag '{$filter->tag}'",
                    tenants: $tenants,
                    waysOut: self::tenantsBecomeTheDefaultConnection(projectionName: $projectionName, isPolling: in_array($projectionName, $pollingProjectionNames, true), tenants: $tenants)
                        . 'If the events are not split by tenant, store them on a connection that is not multi-tenant. '
                        . 'To keep the state elsewhere, write a #[StateStorage] class that keeps it per tenant and handles this projection (Ecotone Enterprise).',
                );
                break;
            }
        }

        return $refusals;
    }

    private static function refusalOf(string $consequence, string $reader, string $source, MultiTenantConfiguration $tenants, string $waysOut): string
    {
        return sprintf($consequence, $reader, $source, $tenants->getReferenceName()) . $waysOut;
    }

    private static function tenantsBecomeTheDefaultConnection(string $projectionName, bool $isPolling, MultiTenantConfiguration $tenants): string
    {
        return 'Register the tenants as the default connection, so that events and state are both kept per tenant: leave the reference name out of MultiTenantConfiguration, '
            . "and remove '{$tenants->getReferenceName()}' from every StreamConfiguration and #[FromTaggedStream] that names it. "
            . ($isPolling ? self::pollerHasNoTenant($projectionName, $tenants) : '')
            . "If the default stream stays on another connection, use DbalConnectionFactory::class instead of '{$tenants->getReferenceName()}' in those settings. "
            . "Register the connection that is the default one now under a name of its own instead, such as 'shared_connection': a service 'shared_connection' with new DbalConnectionFactory(\$dsn), "
            . "SymfonyConnectionReference::createForConnection(\$connectionName, 'shared_connection') or, with Doctrine ORM, SymfonyConnectionReference::createForManagerRegistry(\$connectionName, referenceName: 'shared_connection'), "
            . "LaravelConnectionReference::create(\$connectionName, 'shared_connection') or TempestConnectionReference::create(\$configTag, 'shared_connection'). "
            . 'Name it in everything that is to stay there, '
            . "such as DbalConfiguration::createWithDefaults()->withDocumentStore(connectionReference: 'shared_connection') and DbalBackedMessageChannelBuilder::create(\$channelName, 'shared_connection'). "
            . "Then run ecotone:migration:database:setup --initialize once, and ecotone:projection:init {$projectionName} and ecotone:projection:rebuild {$projectionName} once for each tenant, with --header={$tenants->tenantHeaderName}:<tenant>. ";
    }

    private static function pollerHasNoTenant(string $projectionName, MultiTenantConfiguration $tenants): string
    {
        return "Projection '{$projectionName}' is #[Polling], and its poller has no tenant: with the tenants as the default connection it runs only when it is triggered with a tenant, such as by ecotone:projection:backfill {$projectionName} --header={$tenants->tenantHeaderName}:<tenant>. "
            . 'Without #[Polling] it is run by the events of each tenant. ';
    }
}
