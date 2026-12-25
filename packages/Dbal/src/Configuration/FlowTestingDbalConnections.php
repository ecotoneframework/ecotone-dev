<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Configuration;

use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Dbal\DocumentStore\DocumentStoreProvidedByApplication;
use Ecotone\Lite\Test\Configuration\ProvidedReferences;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Apache-2.0
 */
final class FlowTestingDbalConnections
{
    /**
     * @param object[] $extensionObjects
     */
    public function __construct(private ProvidedReferences $providedReferences, private array $extensionObjects)
    {
    }

    public function has(string $connectionReferenceName): bool
    {
        if ($this->providedReferences->has($connectionReferenceName)) {
            return true;
        }

        foreach (ExtensionObjectResolver::resolve(MultiTenantConfiguration::class, $this->extensionObjects) as $multiTenantConfiguration) {
            if ($multiTenantConfiguration->getReferenceName() === $connectionReferenceName) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return object[]
     */
    public function resolveExtensionObjects(): array
    {
        $this->refuseDbalChannelsWithoutTheirConnection();

        $dbalConfiguration = ExtensionObjectResolver::resolveUnique(DbalConfiguration::class, $this->extensionObjects, DbalConfiguration::createWithDefaults());


        return [
            ...array_filter($this->extensionObjects, fn (object $extensionObject) => ! $extensionObject instanceof DbalConfiguration),
            $this->withoutTransactionsWhereTheConnectionIsMissing($dbalConfiguration),
            $this->storageKeptInMemory($dbalConfiguration),
            ...($this->providedReferences->has($dbalConfiguration->dbalDocumentStoreReference) ? [new DocumentStoreProvidedByApplication()] : []),
        ];
    }

    private function withoutTransactionsWhereTheConnectionIsMissing(DbalConfiguration $dbalConfiguration): DbalConfiguration
    {
        foreach ($dbalConfiguration->defaultConnectionReferenceNames ?: [DbalConnectionReference::DEFAULT] as $connectionReferenceName) {
            if (! $this->has($connectionReferenceName)) {
                $dbalConfiguration = $dbalConfiguration
                    ->withTransactionOnCommandBus(false)
                    ->withTransactionOnAsynchronousEndpoints(false)
                    ->withTransactionOnConsoleCommands(false)
                    ->withClearAndFlushObjectManagerOnCommandBus(false)
                    ->withClearAndFlushObjectManagerOnAsynchronousEndpoints(false)
                    ->withClearAndFlushObjectManagerOnProjectionBatch(false);
            }
        }

        return $dbalConfiguration;
    }

    private function storageKeptInMemory(DbalConfiguration $dbalConfiguration): StorageKeptInMemory
    {
        return new StorageKeptInMemory(
            deduplication: ! $this->has($dbalConfiguration->getDeduplicationConnectionReference()),
            deadLetter: ! $this->has($dbalConfiguration->getDeadLetterConnectionReference()),
            documentStore: ! $this->has($dbalConfiguration->documentStoreConnectionReference),
            flowTracking: ! $this->has($dbalConfiguration->defaultConnectionReferenceNames[0] ?? DbalConnectionReference::DEFAULT),
            gathering: ! $this->has($dbalConfiguration->defaultConnectionReferenceNames[0] ?? DbalConnectionReference::DEFAULT),
            subjectKeys: ! $this->has($dbalConfiguration->defaultConnectionReferenceNames[0] ?? DbalConnectionReference::DEFAULT),
        );
    }

    private function refuseDbalChannelsWithoutTheirConnection(): void
    {
        foreach (ExtensionObjectResolver::resolve(DbalBackedMessageChannelBuilder::class, $this->extensionObjects) as $channelBuilder) {
            if ($this->has($channelBuilder->connectionReferenceName)) {
                continue;
            }

            $channelName = $channelBuilder->getMessageChannelName();
            throw ConfigurationException::create(
                "Message Channel `{$channelName}` is a DbalBackedMessageChannelBuilder on connection `{$channelBuilder->connectionReferenceName}`, but this flow test was given no such connection, so the channel would have nowhere to store its messages. "
                . "Either pass the connection: EcotoneLite::bootstrapFlowTesting(containerOrAvailableServices: ['{$channelBuilder->connectionReferenceName}' => new DbalConnectionFactory(\$dsn)]), "
                . "or keep the channel in memory for this test by registering SimpleMessageChannelBuilder::createQueueChannel('{$channelName}') instead of the DbalBackedMessageChannelBuilder.",
                DatabaseErrorCode::FlowTestConnectionMissingForChannel
            );
        }
    }
}
