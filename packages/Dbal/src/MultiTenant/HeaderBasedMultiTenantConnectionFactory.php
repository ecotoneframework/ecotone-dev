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
use Ecotone\Dbal\Connection\ConnectionInUse;
use Ecotone\Dbal\Connection\DbalContext;
use Ecotone\Dbal\EcotoneManagerRegistryConnectionFactory;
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
final class HeaderBasedMultiTenantConnectionFactory implements MultiTenantConnectionFactory, ConnectionInUse
{
    public const TENANT_ACTIVATED_CHANNEL_NAME = 'ecotone.multi_tenant_propagation_channel.activate';
    public const TENANT_DEACTIVATED_CHANNEL_NAME = 'ecotone.multi_tenant_propagation_channel.deactivate';

    /**
     * @param array<string, string|ConnectionReference> $connectionReferenceMapping
     * @param array<string, ConnectionFactory> $container
     * @param string|null $pollingConsumerTenant
     */
    public function __construct(
        private string              $tenantHeaderName,
        private array               $connectionReferenceMapping,
        private MessagingEntrypointService $messagingEntrypoint,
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

    public function getManager(?string $tenant = null): ObjectManager
    {
        if ($tenant !== null) {
            $connectionReference = $this->getCurrentConnectionReferenceOrNull($tenant);
            Assert::notNull($connectionReference, "Lack of mapping for tenant `{$tenant}`. Please provide mapping for this tenant or default connection name.", code: DatabaseErrorCode::MultiTenantMappingMissing);
        } else {
            $connectionReference = $this->getCurrentConnectionReferenceOrNull();
            Assert::notNull($connectionReference, "Lack of context about tenant in Message Headers. Please add `{$this->tenantHeaderName}` header metadata to your message.", code: DatabaseErrorCode::MultiTenantHeaderMissing);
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
            Assert::notNull($connectionReference, "Lack of mapping for tenant `{$tenant}`. Please provide mapping for this tenant or default connection name.", code: DatabaseErrorCode::MultiTenantMappingMissing);
        } else {
            $connectionReference = $this->getCurrentConnectionReferenceOrNull();
            Assert::notNull($connectionReference, "Lack of context about tenant in Message Headers. Please add `{$this->tenantHeaderName}` header metadata to your message.", code: DatabaseErrorCode::MultiTenantHeaderMissing);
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
                throw new InvalidArgumentException("Lack of context about tenant in Message Headers. Please add `{$this->tenantHeaderName}` header metadata to your message.", DatabaseErrorCode::MultiTenantHeaderMissing);
            } else {
                throw new InvalidArgumentException("Lack of mapping for tenant `{$tenant}`. Please provide mapping for this tenant or default connection name.", DatabaseErrorCode::MultiTenantMappingMissing);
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
            throw new InvalidArgumentException("Lack of context about tenant in Message Headers. Please add `{$this->tenantHeaderName}` header metadata to your message.", DatabaseErrorCode::MultiTenantHeaderMissing);
        }

        return $tenant;
    }

    public function hasActiveTenant(): bool
    {
        return $this->getCurrentTenantOrNull() !== null;
    }

    public function propagateTenant(MethodInvocation $methodInvocation, Message $message): mixed
    {
        $tenant = $this->getCurrentTenantOrNull();
        if ($tenant === null || $tenant === $this->activeTenants()->currentActiveTenant) {
            return $methodInvocation->proceed();
        }

        if ($this->activeTenants()->currentActiveTenant !== null) {
            throw new InvalidArgumentException("Tenant `{$tenant}` is already active. Please deactivate it before activating another tenant.", DatabaseErrorCode::MultiTenantAnotherTenantActive);
        }

        /** @var string|ConnectionReference $connectionReference */
        $connectionReference = $this->getCurrentConnectionReferenceOrNull($tenant);
        Assert::notNull($connectionReference, "Lack of mapping for tenant `{$tenant}`. Please provide mapping for this tenant or default connection name.", code: DatabaseErrorCode::MultiTenantMappingMissing);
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

    private function getCurrentTenantOrNull(): ?string
    {
        $pollingConsumerTenant = $this->activeTenants()->pollingConsumerTenant;
        if ($pollingConsumerTenant !== null) {
            return $pollingConsumerTenant;
        }

        $headers = $this->messagingEntrypoint->send([], MessageHeadersPropagatorInterceptor::GET_CURRENTLY_PROPAGATED_HEADERS_CHANNEL);

        if (! array_key_exists($this->tenantHeaderName, $headers)) {
            return null;
        }

        return $headers[$this->tenantHeaderName];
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

    public function connectionInUse(): ?Connection
    {
        $connectionReference = $this->getCurrentConnectionReferenceOrNull();
        if ($connectionReference === null) {
            return null;
        }

        $connectionFactory = $this->container->get($this->getConnectionReference($connectionReference));

        return $connectionFactory instanceof ConnectionInUse ? $connectionFactory->connectionInUse() : null;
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
