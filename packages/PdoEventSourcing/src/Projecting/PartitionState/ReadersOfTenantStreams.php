<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Projecting\PartitionState;

use function array_column;
use function array_diff;
use function array_filter;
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

/**
 * licence Apache-2.0
 */
final class ReadersOfTenantStreams implements DefinedObject
{
    private const PROJECTION = 'projection';
    private const PARTITIONED_PROJECTION = 'partitioned projection';
    private const PROJECTION_PARTITIONED_BY_TENANT = 'projection partitioned by tenant';
    private const ADAPTER = 'adapter';

    /**
     * @param list<array{projectionName: string, kind: string, description: string}> $readers
     * @param string[] $declaredStreamsOnTheDefaultConnection
     */
    public function __construct(
        private array $readers,
        private array $declaredStreamsOnTheDefaultConnection,
        private bool $isEventStoreOnTheDefaultConnection,
        private bool $declaresStreamSource,
        private string $tenantsReferenceName,
        private string $tenantHeaderName,
    ) {
    }

    /**
     * @param array<string, StreamFilter[]> $globalProjectionStreamFilters
     * @param array<string, StreamFilter[]> $partitionedProjectionStreamFilters
     * @param array<string, string> $partitionHeaderNames
     * @param EventStreamingChannelAdapter[] $eventStreamingChannelAdapters
     * @param MultiTenantConfiguration[] $multiTenantConfigurations
     */
    public static function resolvedFrom(array $globalProjectionStreamFilters, array $partitionedProjectionStreamFilters, array $partitionHeaderNames, bool $declaresStreamSource, array $eventStreamingChannelAdapters, array $multiTenantConfigurations, StreamTableRegistry $streamTableRegistry): self
    {
        if (count($multiTenantConfigurations) !== 1 || $multiTenantConfigurations[0]->getReferenceName() === DbalConnectionReference::DEFAULT) {
            return new self(
                readers: [],
                declaredStreamsOnTheDefaultConnection: [],
                isEventStoreOnTheDefaultConnection: false,
                declaresStreamSource: false,
                tenantsReferenceName: '',
                tenantHeaderName: '',
            );
        }

        $tenants = $multiTenantConfigurations[0];
        $readers = [];
        foreach (self::streamsOfTenantsReadBy(projectionStreamFilters: $globalProjectionStreamFilters, tenants: $tenants, streamTableRegistry: $streamTableRegistry) as [$projectionName, $streamName]) {
            $readers[] = self::projection(projectionName: $projectionName, kind: self::PROJECTION, streamName: $streamName);
        }
        foreach (self::streamsOfTenantsReadBy(projectionStreamFilters: $partitionedProjectionStreamFilters, tenants: $tenants, streamTableRegistry: $streamTableRegistry) as [$projectionName, $streamName]) {
            $isPartitionedByTenant = ($partitionHeaderNames[$projectionName] ?? null) === $tenants->tenantHeaderName;
            $readers[] = self::projection(projectionName: $projectionName, kind: $isPartitionedByTenant ? self::PROJECTION_PARTITIONED_BY_TENANT : self::PARTITIONED_PROJECTION, streamName: $streamName);
        }
        foreach ($eventStreamingChannelAdapters as $adapter) {
            if ($streamTableRegistry->connectionReferenceFor($adapter->fromStream) === $tenants->getReferenceName()) {
                $readers[] = ['projectionName' => $adapter->getProjectionName(), 'kind' => self::ADAPTER, 'description' => "EventStreamingChannelAdapter '{$adapter->endpointId}' (stream '{$adapter->fromStream}')"];
            }
        }

        $streamsOnTheDefaultConnection = array_values(array_filter(
            array_map(strval(...), $streamTableRegistry->declaredStreamNames()),
            static fn (string $streamName): bool => $streamTableRegistry->connectionReferenceFor($streamName) === DbalConnectionReference::DEFAULT,
        ));

        return new self(
            readers: $readers,
            declaredStreamsOnTheDefaultConnection: array_values(array_filter($streamsOnTheDefaultConnection, static fn (string $streamName): bool => $streamName !== StreamTableRegistry::DEFAULT_STREAM)),
            isEventStoreOnTheDefaultConnection: in_array(StreamTableRegistry::DEFAULT_STREAM, $streamsOnTheDefaultConnection, true),
            declaresStreamSource: $declaresStreamSource,
            tenantsReferenceName: $tenants->getReferenceName(),
            tenantHeaderName: $tenants->tenantHeaderName,
        );
    }

    public function refuseThoseNoStreamSourceCanSeparate(): void
    {
        $this->refuse(array_filter($this->readers, fn (array $reader): bool => $reader['kind'] !== self::PROJECTION_PARTITIONED_BY_TENANT || ! $this->declaresStreamSource));
    }

    /**
     * @param callable(string): bool $isReadByStreamSourceOfTheApplication
     * @param callable(string): bool $isStateKeptByTheApplication
     */
    public function refuseAllWhenAmongThem(string $projectionName, callable $isReadByStreamSourceOfTheApplication, callable $isStateKeptByTheApplication): void
    {
        if (! in_array($projectionName, array_column($this->readers, 'projectionName'), true)) {
            return;
        }

        $refused = array_filter(
            $this->readers,
            static fn (array $reader): bool => ! ($reader['kind'] === self::PROJECTION_PARTITIONED_BY_TENANT && $isReadByStreamSourceOfTheApplication($reader['projectionName']))
                && ! $isStateKeptByTheApplication($reader['projectionName']),
        );
        if (in_array($projectionName, array_column($refused, 'projectionName'), true)) {
            $this->refuse($refused);
        }
    }

    public function getDefinition(): Definition
    {
        return new Definition(self::class, [
            $this->readers,
            $this->declaredStreamsOnTheDefaultConnection,
            $this->isEventStoreOnTheDefaultConnection,
            $this->declaresStreamSource,
            $this->tenantsReferenceName,
            $this->tenantHeaderName,
        ]);
    }

    /**
     * @param array<string, StreamFilter[]> $projectionStreamFilters
     * @return list<array{string, string}>
     */
    private static function streamsOfTenantsReadBy(array $projectionStreamFilters, MultiTenantConfiguration $tenants, StreamTableRegistry $streamTableRegistry): array
    {
        $streamNames = [];
        foreach ($projectionStreamFilters as $projectionName => $filters) {
            foreach ($filters as $filter) {
                $streamName = $filter->tag === null ? $filter->streamName : StreamTableRegistry::DEFAULT_STREAM;
                if ($streamTableRegistry->connectionReferenceFor($streamName) === $tenants->getReferenceName()) {
                    $streamNames[] = [(string) $projectionName, $streamName];
                    break;
                }
            }
        }

        return $streamNames;
    }

    /**
     * @return array{projectionName: string, kind: string, description: string}
     */
    private static function projection(string $projectionName, string $kind, string $streamName): array
    {
        return ['projectionName' => $projectionName, 'kind' => $kind, 'description' => "projection '{$projectionName}' (stream '{$streamName}')"];
    }

    /**
     * @param array<array{projectionName: string, kind: string, description: string}> $refused
     */
    private function refuse(array $refused): void
    {
        if ($refused === []) {
            return;
        }

        $kinds = array_column($refused, 'kind');
        throw ConfigurationException::create(
            implode(' ', [
                "Refused, because they read events split by tenant on the multi-tenant connection '{$this->tenantsReferenceName}' while their state is kept on the default connection, which all tenants share: " . implode(', ', array_column($refused, 'description')) . '.',
                'The position reached for one tenant would be taken for another one, and events would be left out without an error.',
                ...(in_array(self::PARTITIONED_PROJECTION, $kinds, true) || in_array(self::PROJECTION_PARTITIONED_BY_TENANT, $kinds, true) ? ['A partitioned projection is refused too, because Ecotone cannot check that no two tenants have the same partition, such as an aggregate id.'] : []),
                'Before you change anything, read upgrade-2.0.md, "A projection over a multi-tenant connection that is not the default one is refused": it has the steps of every way out.',
                ...$this->waysOutOfProjections($kinds),
                ...(in_array(self::ADAPTER, $kinds, true) ? ['An EventStreamingChannelAdapter runs for no tenant: store the events it sends on a connection that is not multi-tenant.'] : []),
            ]),
            DbalProjectingErrorCode::ProjectionStateSharedByTenants,
        );
    }

    /**
     * @param string[] $kinds
     * @return string[]
     */
    private function waysOutOfProjections(array $kinds): array
    {
        if (array_diff($kinds, [self::ADAPTER]) === []) {
            return [];
        }

        $waysOut = [
            'Keep the state per tenant too, by making the tenants the default connection: MultiTenantConfiguration without a reference name.' . $this->whatIsToStayShared(),
            'Keep the state per tenant in a #[StateStorage] class of the application that takes the projection (Ecotone Enterprise).',
            'Store the events on a connection that is not multi-tenant, when they belong to no tenant.',
        ];
        if ($this->declaresStreamSource || in_array(self::PROJECTION_PARTITIONED_BY_TENANT, $kinds, true)) {
            $waysOut[] = "Partition the projection by the tenant, #[Partitioned('{$this->tenantHeaderName}')], when a #[StreamSource] of the application reads its events, those of one tenant for each partition.";
        }

        return ['The ways out:', ...array_map(static fn (int $index, string $wayOut): string => '(' . ($index + 1) . ") {$wayOut}", array_keys($waysOut), $waysOut)];
    }

    private function whatIsToStayShared(): string
    {
        $calls = [
            ...($this->isEventStoreOnTheDefaultConnection ? ["EventSourcingConfiguration::create('shared_connection')"] : []),
            ...($this->declaredStreamsOnTheDefaultConnection === [] ? [] : ["connectionReferenceName: 'shared_connection' in the #[Stream] or #[EmitToStream] of '" . implode("', '", $this->declaredStreamsOnTheDefaultConnection) . "'"]),
        ];

        return $calls === []
            ? ''
            : " Other events are on the default connection now and would move to the tenants too, without an error, so register that connection as 'shared_connection' and name it: " . implode(', ', $calls) . '.';
    }
}
