<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Projecting\PartitionState;

use function array_key_first;
use function count;

use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\EventSourcing\ErrorCode\DbalProjectingErrorCode;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\Projecting\EventStreamingChannelAdapter;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\DefinedObject;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Projecting\StreamFilter;

use function sprintf;

/**
 * licence Apache-2.0
 */
final class ProjectionStateSharedByTenants implements DefinedObject
{
    /**
     * @param array<string, string> $refusals
     */
    public function __construct(private array $refusals)
    {
    }

    /**
     * @param array<string, StreamFilter[]> $globalProjectionStreamFilters
     * @param EventStreamingChannelAdapter[] $eventStreamingChannelAdapters
     * @param MultiTenantConfiguration[] $multiTenantConfigurations
     */
    public static function resolvedFrom(array $globalProjectionStreamFilters, array $eventStreamingChannelAdapters, array $multiTenantConfigurations, StreamTableRegistry $streamTableRegistry): self
    {
        if (count($multiTenantConfigurations) !== 1 || $multiTenantConfigurations[0]->getReferenceName() === DbalConnectionReference::DEFAULT) {
            return new self([]);
        }

        $tenantsConnection = $multiTenantConfigurations[0]->getReferenceName();
        $refusals = [];
        foreach ($globalProjectionStreamFilters as $projectionName => $filters) {
            foreach ($filters as $filter) {
                if ($filter->eventStoreReferenceName !== EventStore::class || $streamTableRegistry->connectionReferenceFor($filter->streamName) !== $tenantsConnection) {
                    continue;
                }

                $refusals[$projectionName] = self::refusalOf(
                    reader: "Projection '{$projectionName}'",
                    streamName: $filter->streamName,
                    tenantsConnection: $tenantsConnection,
                );
                break;
            }
        }
        foreach ($eventStreamingChannelAdapters as $adapter) {
            if ($streamTableRegistry->connectionReferenceFor($adapter->fromStream) === $tenantsConnection) {
                $refusals[$adapter->getProjectionName()] = self::refusalOf(
                    reader: "EventStreamingChannelAdapter '{$adapter->endpointId}'",
                    streamName: $adapter->fromStream,
                    tenantsConnection: $tenantsConnection,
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

    private static function refusalOf(string $reader, string $streamName, string $tenantsConnection): string
    {
        return sprintf(
            "%s reads the stream '%s' on the multi-tenant connection '%s' with one position for the whole stream, but its state, with that position, is kept on the default connection, which all tenants share. "
            . 'The position of one tenant would be taken for the next one, and events of that tenant would be left out. '
            . 'Register the tenants as the default connection, so that events and state are both kept per tenant: leave the reference name out of MultiTenantConfiguration, '
            . "and remove '%s' from EventSourcingConfiguration::create() and from every #[Stream] that names it. "
            . 'If the events are not split by tenant, store them on a connection that is not multi-tenant. '
            . 'To keep the state elsewhere, write a #[StateStorage] class that keeps it per tenant and handles this projection (Ecotone Enterprise).',
            $reader,
            $streamName,
            $tenantsConnection,
            $tenantsConnection,
        );
    }
}
