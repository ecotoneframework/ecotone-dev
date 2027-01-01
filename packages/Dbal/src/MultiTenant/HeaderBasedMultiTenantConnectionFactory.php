<?php

declare(strict_types=1);

namespace Ecotone\Dbal\MultiTenant;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\ConnectionReference;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Messaging\Message;
use Ecotone\Dbal\Connection\DbalContext;
use Ecotone\Dbal\EcotoneManagerRegistryConnectionFactory;
use Ecotone\Dbal\ReceivedMessageListener;
use Ecotone\Messaging\DataProtection\ProtectedValues;
use Ecotone\Messaging\Endpoint\PollingConsumer\PollTurn;
use Ecotone\Messaging\Execution\ExecutionScope;
use Ecotone\Messaging\Gateway\MessagingEntrypointService;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Modelling\MessageHandling\MetadataPropagator\MessageHeadersPropagatorInterceptor;
use Interop\Queue\ConnectionFactory;
use Interop\Queue\Context;
use Psr\Container\ContainerInterface;

/**
 * licence Apache-2.0
 */
final class HeaderBasedMultiTenantConnectionFactory implements MultiTenantConnectionFactory, ReceivedMessageListener
{
    public const TENANT_ACTIVATED_CHANNEL_NAME = 'ecotone.multi_tenant_propagation_channel.activate';
    public const TENANT_DEACTIVATED_CHANNEL_NAME = 'ecotone.multi_tenant_propagation_channel.deactivate';
    private const TENANT_OF_RECEIVED_MESSAGE = 'tenantOfReceivedMessage';

    /**
     * @param array<string, string|ConnectionReference> $connectionReferenceMapping
     * @param array<string, ConnectionFactory> $container
     * @param string|null $pollingConsumerTenant
     */
    public function __construct(
        private string              $tenantHeaderName,
        private array               $connectionReferenceMapping,
        private MessagingEntrypointService $messagingEntrypoint,
        private MessageHeadersPropagatorInterceptor $headersPropagator,
        private ContainerInterface  $container,
        private LoggingGateway $loggingGateway,
        private RoundRobinOfTenants $roundRobinOfTenants,
        private PollTurn $pollTurn,
        private string|ConnectionReference|null $defaultConnectionName = null,
        private readonly ?string $pollingConsumerTenant = null,
    ) {

    }

    public function enablePollingConsumerPropagation(): void
    {
        $tenant = $this->roundRobinOfTenants->takeNextTenant();
        $this->activeTenants()->pollingConsumerTenant = $tenant;
        $this->pollTurn->begin($tenant);
    }

    public function disablePollingConsumerPropagation(): void
    {
        $this->activeTenants()->pollingConsumerTenant = null;
        $this->pollTurn->end();
    }

    public function messageReceived(): void
    {
        $this->headersPropagator->noteOnReceivedMessage(self::TENANT_OF_RECEIVED_MESSAGE, $this->activeTenants()->pollingConsumerTenant);
    }

    public function getManager(?string $tenant = null): ObjectManager
    {
        if ($tenant !== null) {
            $connectionReference = $this->getCurrentConnectionReferenceOrNull($tenant);
            Assert::notNull($connectionReference, "Lack of mapping for tenant {$this->shown($tenant)}. Please provide mapping for this tenant or default connection name.", code: DatabaseErrorCode::MultiTenantMappingMissing);
        } else {
            $connectionReference = $this->getCurrentConnectionReferenceOrNull();
            Assert::notNull(valueToCheck: $connectionReference, exceptionMessage: $this->lackOfTenant(), code: DatabaseErrorCode::MultiTenantHeaderMissing);
        }

        $connectionFactory = $this->container->get($this->getConnectionReference($connectionReference));
        Assert::isTrue($connectionFactory instanceof EcotoneManagerRegistryConnectionFactory, 'Connection factory was not registered by `DbalConnection::createForManagerRegistry()`', code: DatabaseErrorCode::MultiTenantConnectionNotManagerRegistry);

        /** @var ManagerRegistry $managerRegistry */
        $managerRegistry = $connectionFactory->getRegistry();

        return $managerRegistry->getManager($connectionReference instanceof ConnectionReference ? $connectionReference->connectionName : null);
    }

    public function getConnection(?string $tenant = null): Connection
    {
        if ($tenant !== null) {
            $connectionReference = $this->getCurrentConnectionReferenceOrNull($tenant);
            Assert::notNull($connectionReference, "Lack of mapping for tenant {$this->shown($tenant)}. Please provide mapping for this tenant or default connection name.", code: DatabaseErrorCode::MultiTenantMappingMissing);
        } else {
            $connectionReference = $this->getCurrentConnectionReferenceOrNull();
            Assert::notNull(valueToCheck: $connectionReference, exceptionMessage: $this->lackOfTenant(), code: DatabaseErrorCode::MultiTenantHeaderMissing);
        }

        /** @var DbalContext $dbalConnection */
        $dbalConnection = $this->container->get($this->getConnectionReference($connectionReference))->createContext();
        Assert::isTrue($dbalConnection instanceof DbalContext, 'Connection factory was not registered using by Ecotone\Api\Dbal\DbalConnection::*', code: DatabaseErrorCode::MultiTenantConnectionNotDbal);

        return $dbalConnection->getDbalConnection();
    }

    public function getConnectionFactory(): ConnectionFactory
    {
        $connectionReference = $this->getCurrentConnectionReferenceOrNull();

        if ($connectionReference === null) {
            $tenant = $this->getCurrentTenantOrNull();

            if ($tenant === null) {
                throw $this->tenantIsMissing();
            } else {
                throw new InvalidArgumentException("Lack of mapping for tenant {$this->shown($tenant)}. Please provide mapping for this tenant or default connection name.", DatabaseErrorCode::MultiTenantMappingMissing);
            }
        }

        $connection = $this->container->get($this->getConnectionReference($connectionReference));
        Assert::isTrue(
            $connection instanceof ConnectionFactory,
            sprintf('Connection reference %s, does not return ConnectionFactory. Please check if you have registered it correctly.', (string)$connectionReference),
            code: DatabaseErrorCode::MultiTenantReferenceNotConnectionFactory
        );

        return $connection;
    }

    public function currentActiveTenant(): string
    {
        $tenant = $this->getCurrentTenantOrNull();

        if ($tenant === null) {
            throw $this->tenantIsMissing();
        }

        return $tenant;
    }

    public function hasActiveTenant(): bool
    {
        return $this->givenTenant() !== null;
    }

    public function propagateTenant(MethodInvocation $methodInvocation, Message $message): mixed
    {
        $tenant = $this->getCurrentTenantOrNull();
        if ($tenant === null || $tenant === $this->activeTenants()->currentActiveTenant) {
            return $methodInvocation->proceed();
        }

        if ($this->activeTenants()->currentActiveTenant !== null) {
            throw new InvalidArgumentException("Tenant {$this->shown($tenant)} is already active. Please deactivate it before activating another tenant.", DatabaseErrorCode::MultiTenantAnotherTenantActive);
        }

        /** @var string|ConnectionReference $connectionReference */
        $connectionReference = $this->getCurrentConnectionReferenceOrNull($tenant);
        Assert::notNull($connectionReference, "Lack of mapping for tenant {$this->shown($tenant)}. Please provide mapping for this tenant or default connection name.", code: DatabaseErrorCode::MultiTenantMappingMissing);
        $this->activeTenants()->currentActiveTenant = $tenant;

        try {
            $this->loggingGateway->info("Activating tenant `{$tenant}` on connection `{$connectionReference}`", $message);
            $this->messagingEntrypoint->sendWithHeaders($connectionReference, [$this->tenantHeaderName => $tenant], self::TENANT_ACTIVATED_CHANNEL_NAME);

            $result = $methodInvocation->proceed();
        } finally {
            $this->activeTenants()->currentActiveTenant = null;
            $this->loggingGateway->info("Deactivating tenant `{$tenant}` on connection `{$connectionReference}`", $message);
            $this->messagingEntrypoint->sendWithHeaders($connectionReference, [$this->tenantHeaderName => $tenant], self::TENANT_DEACTIVATED_CHANNEL_NAME);
        }

        return $result;
    }

    public function useTenantOfDistributedSend(MethodInvocation $methodInvocation, Message $message): mixed
    {
        $tenant = $this->readableTenantIn($message->getHeaders()->headers());
        if ($tenant === null || $this->hasActiveTenant()) {
            return $methodInvocation->proceed();
        }

        $activeTenants = $this->activeTenants();
        $activeTenants->tenantOfDistributedSend = $tenant;
        try {
            return $methodInvocation->proceed();
        } finally {
            $activeTenants->tenantOfDistributedSend = null;
        }
    }

    /**
     * @param array<string, mixed> $headers
     */
    public function tenantNamedIn(array $headers): ?string
    {
        return $this->tenantAsText($this->readableTenantIn($headers));
    }

    /**
     * @param array<string, mixed> $headers
     */
    public function readableTenantIn(array $headers): mixed
    {
        $tenant = $headers[$this->tenantHeaderName] ?? null;

        return $tenant === null ? null : $this->container->get(ProtectedValues::class)->readable(value: $tenant, headerName: $this->tenantHeaderName);
    }

    public function beginSendOfTenant(mixed $tenant): void
    {
        $this->activeTenants()->tenantsOfSends[] = new TenantOfSend(
            $tenant ?? $this->tenantOfRunningSend(),
            $this->headersPropagator->numberOfMessagesInHandling(),
        );
    }

    public function endSendOfTenant(): void
    {
        array_pop($this->activeTenants()->tenantsOfSends);
    }

    public function tenantWasTakenAway(): InvalidArgumentException
    {
        return new InvalidArgumentException(
            "The tenant of this message was taken away: it is stored in the database of a tenant, and its `{$this->tenantHeaderName}` header is gone. Code between its first send and this one removed the header, for example a #[ChannelInterceptor], a #[RemoveHeader] or an error handler. Keep the `{$this->tenantHeaderName}` header on the message, or set another tenant in it. A message that waits in the dead letter gets its tenant at the replay. {$this->tenantAtTheReplay()}",
            DatabaseErrorCode::MultiTenantHeaderMissing,
        );
    }

    public function shown(string $tenant): string
    {
        return $this->container->get(ProtectedValues::class)->isSensitive($this->tenantHeaderName)
            ? "(not shown, because the `{$this->tenantHeaderName}` header is sensitive)"
            : "`{$tenant}`";
    }

    private function tenantIsMissing(): InvalidArgumentException
    {
        return new InvalidArgumentException($this->lackOfTenant(), DatabaseErrorCode::MultiTenantHeaderMissing);
    }

    private function lackOfTenant(): string
    {
        return "Lack of context about tenant in Message Headers. Please add `{$this->tenantHeaderName}` header metadata to your message. "
            . 'The tenant decides which database connection is used. Take the way that fits: '
            . "(1) You send the message: give it the tenant with `metadata: ['{$this->tenantHeaderName}' => '...']` over the Command, Query, Event or Distributed Bus. Over the Distributed Bus it chooses the database of the sending service only, so name the tenant of the receiving service with `targetTenant: '...'`. "
            . '(2) The message comes from another application or from a schedule: resolve its tenant with #[WithTenantResolver] on the #[KafkaConsumer], #[RabbitConsumer] or #[Scheduled] method. '
            . '(3) The message belongs to no tenant: handle it on a default connection with MultiTenantConfiguration::createWithDefaultConnection(), and switch database transactions and deduplication off in DbalConfiguration, because both need a tenant. '
            . "(4) The database channel belongs to no tenant: give it a connection of its own with DbalBackedMessageChannelBuilder::create('channel_name', 'its_connection_reference'). "
            . "(5) The message is one of the Distributed Bus that lost its tenant before it came into the dead letter: give the tenant at its replay. {$this->tenantAtTheReplay()}";
    }

    private function tenantAtTheReplay(): string
    {
        return "Run `ecotone:deadletter:replay <messageId> --header={$this->tenantHeaderName}:<tenant>`.";
    }

    private function getCurrentTenantOrNull(): ?string
    {
        return $this->tenantAsText($this->givenTenant());
    }

    private function givenTenant(): mixed
    {
        $tenantOfSend = $this->tenantOfRunningSend();
        if ($tenantOfSend !== null) {
            return $tenantOfSend;
        }

        $pollingConsumerTenant = $this->activeTenants()->pollingConsumerTenant;
        if ($pollingConsumerTenant !== null) {
            return $pollingConsumerTenant;
        }

        $headers = $this->messagingEntrypoint->send([], MessageHeadersPropagatorInterceptor::GET_CURRENTLY_PROPAGATED_HEADERS_CHANNEL);

        return $this->readableTenantIn($headers)
            ?? $this->headersPropagator->noteOfReceivedMessage(self::TENANT_OF_RECEIVED_MESSAGE)
            ?? $this->activeTenants()->tenantOfDistributedSend;
    }

    private function tenantOfRunningSend(): mixed
    {
        $tenantsOfSends = $this->activeTenants()->tenantsOfSends;
        $send = end($tenantsOfSends);

        return $send !== false && $send->messagesInHandling === $this->headersPropagator->numberOfMessagesInHandling() ? $send->tenant : null;
    }

    private function tenantAsText(mixed $tenant): ?string
    {
        if ($tenant === null || is_string($tenant)) {
            return $tenant;
        }
        if (is_int($tenant)) {
            return (string) $tenant;
        }

        throw new InvalidArgumentException(sprintf(
            "The tenant in the `%s` header is of type %s, so no database connection can be chosen by it. Give it as text or as a whole number, the way it is a key of `tenantToConnectionMapping` in MultiTenantConfiguration, for example `metadata: ['%s' => 'tenant_a']`, or `targetTenant: 'tenant_a'` when the message comes over the Distributed Bus.",
            $this->tenantHeaderName,
            get_debug_type($tenant),
            $this->tenantHeaderName,
        ), DatabaseErrorCode::MultiTenantHeaderInvalid);
    }

    public function getCurrentConnectionReferenceOrNull(?string $tenant = null): string|ConnectionReference|null
    {
        $currentTenant = $tenant ?? $this->getCurrentTenantOrNull();

        if ($currentTenant !== null && isset($this->connectionReferenceMapping[$currentTenant])) {
            return $this->connectionReferenceMapping[$currentTenant];
        }

        return $this->defaultConnectionName;
    }

    public function createContext(): Context
    {
        return $this->getConnectionFactory()->createContext();
    }

    public function databaseConnectionsOfEveryTenant(): array
    {
        $connectionReferences = array_values($this->connectionReferenceMapping);
        if ($this->defaultConnectionName !== null) {
            $connectionReferences[] = $this->defaultConnectionName;
        }

        $connections = [];
        foreach ($connectionReferences as $connectionReference) {
            $connectionReferenceName = $this->getConnectionReference($connectionReference);
            if (isset($connections[$connectionReferenceName])) {
                continue;
            }

            $context = $this->container->get($connectionReferenceName)->createContext();
            if ($context instanceof DbalContext) {
                $connections[$connectionReferenceName] = $context->getDbalConnection();
            }
        }

        return $connections;
    }

    private function getConnectionReference(ConnectionReference|string|null $connectionReference): string
    {
        return $connectionReference instanceof ConnectionReference ? $connectionReference->getReferenceName() : (string)$connectionReference;
    }

    private function activeTenants(): ActiveTenants
    {
        return ExecutionScope::stateOf($this, fn () => new ActiveTenants($this->pollingConsumerTenant));
    }
}
