<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Projecting\PartitionState;

use function array_filter;

use const ARRAY_FILTER_USE_KEY;

use function array_key_first;
use function array_keys;
use function array_map;
use function array_values;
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

use function implode;
use function in_array;
use function sprintf;

/**
 * licence Apache-2.0
 */
final class ProjectionStateSharedByTenants implements DefinedObject
{
    private const ONE_POSITION_TAKEN_FOR_THE_NEXT_TENANT = "%s reads the stream '%s' on the multi-tenant connection '%s' with one position for the whole stream, but its state, with that position, is kept on the default connection, which all tenants share. "
        . 'The position of one tenant would be taken for the next one, and events of that tenant would be left out. ';
    private const POSITION_OF_A_PARTITION_TAKEN_FOR_THE_OTHER_TENANT = "%s reads the stream '%s' on the multi-tenant connection '%s', but its state, with the position of each partition, is kept on the default connection, which all tenants share. "
        . 'Where two tenants have the same partition, such as an aggregate id or a tag value, the position of one would be taken for the other, and events would be left out. '
        . 'Ecotone cannot check that partitions are unique over all tenants, so it refuses these too. ';
    private const ENTRY_OF_THE_UPGRADE_NOTE = 'upgrade-2.0.md, "A projection over a multi-tenant connection that is not the default one is refused"';

    /**
     * @param array<string, string> $projectionRefusals
     * @param array<string, string> $adapterRefusals
     */
    public function __construct(private array $projectionRefusals, private array $adapterRefusals)
    {
    }

    /**
     * @param array<string, StreamFilter[]> $globalProjectionStreamFilters
     * @param array<string, StreamFilter[]> $partitionedProjectionStreamFilters
     * @param array<string, string> $partitionHeaderNames
     * @param string[] $pollingProjectionNames
     * @param EventStreamingChannelAdapter[] $eventStreamingChannelAdapters
     * @param MultiTenantConfiguration[] $multiTenantConfigurations
     */
    public static function resolvedFrom(array $globalProjectionStreamFilters, array $partitionedProjectionStreamFilters, array $partitionHeaderNames, array $pollingProjectionNames, bool $declaresStreamSource, array $eventStreamingChannelAdapters, array $multiTenantConfigurations, StreamTableRegistry $streamTableRegistry): self
    {
        if (count($multiTenantConfigurations) !== 1 || $multiTenantConfigurations[0]->getReferenceName() === DbalConnectionReference::DEFAULT) {
            return new self(projectionRefusals: [], adapterRefusals: []);
        }

        $tenants = $multiTenantConfigurations[0];
        $globalProjections = self::streamsOfTenantsReadBy($globalProjectionStreamFilters, $tenants, $streamTableRegistry);
        $partitionedProjections = self::streamsOfTenantsReadBy($partitionedProjectionStreamFilters, $tenants, $streamTableRegistry);
        $waysOut = self::waysOutOf(
            projectionNames: array_map(strval(...), array_keys($globalProjections + $partitionedProjections)),
            pollingProjectionNames: $pollingProjectionNames,
            declaresStreamSource: $declaresStreamSource,
            tenants: $tenants,
        );

        return new self(
            projectionRefusals: self::refusalsOf(streamNames: $globalProjections, consequence: self::ONE_POSITION_TAKEN_FOR_THE_NEXT_TENANT, tenants: $tenants, waysOut: $waysOut)
                + self::refusalsOf(
                    streamNames: array_filter($partitionedProjections, static fn (int|string $projectionName): bool => ($partitionHeaderNames[$projectionName] ?? null) !== $tenants->tenantHeaderName, ARRAY_FILTER_USE_KEY),
                    consequence: self::POSITION_OF_A_PARTITION_TAKEN_FOR_THE_OTHER_TENANT,
                    tenants: $tenants,
                    waysOut: $waysOut,
                ),
            adapterRefusals: self::refusalsOfAdapters($eventStreamingChannelAdapters, $tenants, $streamTableRegistry),
        );
    }

    public function refuseAny(): void
    {
        if ($this->projectionRefusals === [] && $this->adapterRefusals === []) {
            return;
        }

        $firstProjection = array_key_first($this->projectionRefusals);
        self::refuseWith(implode(' ', [...($firstProjection === null ? [] : [$this->projectionRefusals[$firstProjection]]), ...array_values($this->adapterRefusals)]));
    }

    public function refuse(string $projectionName): void
    {
        $refusal = $this->projectionRefusals[$projectionName] ?? $this->adapterRefusals[$projectionName] ?? null;
        if ($refusal !== null) {
            self::refuseWith($refusal);
        }
    }

    public function getDefinition(): Definition
    {
        return new Definition(self::class, [$this->projectionRefusals, $this->adapterRefusals]);
    }

    private static function refuseWith(string $refusal): never
    {
        throw ConfigurationException::create($refusal, DbalProjectingErrorCode::ProjectionStateSharedByTenants);
    }

    /**
     * @param array<string, StreamFilter[]> $projectionStreamFilters
     * @return array<string, string>
     */
    private static function streamsOfTenantsReadBy(array $projectionStreamFilters, MultiTenantConfiguration $tenants, StreamTableRegistry $streamTableRegistry): array
    {
        $streamNames = [];
        foreach ($projectionStreamFilters as $projectionName => $filters) {
            foreach ($filters as $filter) {
                $streamName = $filter->tag === null ? $filter->streamName : StreamTableRegistry::DEFAULT_STREAM;
                if ($streamTableRegistry->connectionReferenceFor($streamName) === $tenants->getReferenceName()) {
                    $streamNames[$projectionName] = $streamName;
                    break;
                }
            }
        }

        return $streamNames;
    }

    /**
     * @param array<string, string> $streamNames
     * @return array<string, string>
     */
    private static function refusalsOf(array $streamNames, string $consequence, MultiTenantConfiguration $tenants, string $waysOut): array
    {
        $refusals = [];
        foreach ($streamNames as $projectionName => $streamName) {
            $refusals[$projectionName] = sprintf($consequence, "Projection '{$projectionName}'", $streamName, $tenants->getReferenceName()) . $waysOut;
        }

        return $refusals;
    }

    /**
     * @param EventStreamingChannelAdapter[] $eventStreamingChannelAdapters
     * @return array<string, string>
     */
    private static function refusalsOfAdapters(array $eventStreamingChannelAdapters, MultiTenantConfiguration $tenants, StreamTableRegistry $streamTableRegistry): array
    {
        $refusals = [];
        foreach ($eventStreamingChannelAdapters as $adapter) {
            if ($streamTableRegistry->connectionReferenceFor($adapter->fromStream) === $tenants->getReferenceName()) {
                $refusals[$adapter->getProjectionName()] = sprintf(self::ONE_POSITION_TAKEN_FOR_THE_NEXT_TENANT, "EventStreamingChannelAdapter '{$adapter->endpointId}'", $adapter->fromStream, $tenants->getReferenceName())
                    . 'An EventStreamingChannelAdapter runs for no tenant, so it cannot read events that are split by tenant: store the events it is to send on a connection that is not multi-tenant. '
                    . 'It reads them there as long as the tenants keep a reference name of their own; what it needs once they are the default connection is in ' . self::ENTRY_OF_THE_UPGRADE_NOTE . '.';
            }
        }

        return $refusals;
    }

    /**
     * @param string[] $projectionNames
     * @param string[] $pollingProjectionNames
     */
    private static function waysOutOf(array $projectionNames, array $pollingProjectionNames, bool $declaresStreamSource, MultiTenantConfiguration $tenants): string
    {
        $pollingProjections = array_filter($projectionNames, static fn (string $projectionName): bool => in_array($projectionName, $pollingProjectionNames, true));

        return 'To keep events and state both per tenant: 1. Stop the application, its consumers too, until the last step is done. '
            . "2. Make the tenants the default connection: leave the reference name out of MultiTenantConfiguration, and remove '{$tenants->getReferenceName()}' everywhere else it is named. "
            . "3. Register the connection that is the default one now as 'shared_connection', and name it in everything that is to stay there, such as EventSourcingConfiguration::create('shared_connection') and DbalConfiguration::createWithDefaults()->withDocumentStore(connectionReference: 'shared_connection'). "
            . "4. Run ecotone:migration:database:setup --initialize once, then ecotone:projection:init <name> and ecotone:projection:rebuild <name> once for each tenant, with --header={$tenants->tenantHeaderName}:<tenant>, for each of these projections: " . self::listed($projectionNames) . '. '
            . ($pollingProjections === [] ? '' : 'These projections are #[Polling], and a poller has no tenant: ' . self::listed($pollingProjections) . ". After these steps their pollers fail, so stop them and run each projection with ecotone:projection:backfill <name> --header={$tenants->tenantHeaderName}:<tenant>, or remove #[Polling], so that the events of each tenant run it. ")
            . self::ENTRY_OF_THE_UPGRADE_NOTE . ', lists every place, the registration for Symfony, Laravel and Tempest, and what changes for messages without a tenant and for projections over events all tenants share. '
            . ($declaresStreamSource ? "If a #[StreamSource] of the application reads the events of this projection, name in #[FromStream] a stream that is declared on a connection that is not multi-tenant, or partition the projection by the tenant with #[Partitioned('{$tenants->tenantHeaderName}')]. " : '')
            . 'If the events are not split by tenant, store them on a connection that is not multi-tenant. '
            . 'To keep the state elsewhere, write a #[StateStorage] class, a ProjectionStateStorage that keeps it per tenant and handles this projection (Ecotone Enterprise).';
    }

    /**
     * @param string[] $projectionNames
     */
    private static function listed(array $projectionNames): string
    {
        return "'" . implode("', '", $projectionNames) . "'";
    }
}
