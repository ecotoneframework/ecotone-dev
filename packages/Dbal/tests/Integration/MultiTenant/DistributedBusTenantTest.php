<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\MultiTenant;

use Ecotone\Api\Attribute\Around;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use Exception;
use Fiber;
use Interop\Queue\ConnectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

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
 *
 * @internal
 */
final class DistributedBusTenantTest extends DbalMessagingTestCase
{
    public static function distributedBusMethods(): iterable
    {
        yield 'sendCommand' => ['sendCommand'];
        yield 'convertAndSendCommand' => ['convertAndSendCommand'];
        yield 'publishEvent' => ['publishEvent'];
        yield 'convertAndPublishEvent' => ['convertAndPublishEvent'];
        yield 'sendMessage' => ['sendMessage'];
    }

    #[DataProvider('distributedBusMethods')]
    public function test_tenant_given_to_a_send_outside_a_handler_chooses_the_database_and_reaches_the_other_service(string $method): void
    {
        $sender = $this->senderWithTenants(DbalBackedMessageChannelBuilder::create('tickets'));

        self::send(bus: $sender->getDistributedBus(), method: $method, metadata: ['tenant' => 'tenant_b']);

        $this->assertSame([], $this->tenantsReceivedFrom($this->connectionForTenantA()));
        $this->assertSame(['tenant_b'], $this->tenantsReceivedFrom($this->connectionForTenantB()));
    }

    #[DataProvider('distributedBusMethods')]
    public function test_send_outside_a_handler_without_a_tenant_is_refused_by_a_channel_with_tenants(string $method): void
    {
        $sender = $this->senderWithTenants(DbalBackedMessageChannelBuilder::create('tickets'));

        $this->assertSendIsRefusedForLackOfTenant($sender, $method);
    }

    #[DataProvider('distributedBusMethods')]
    public function test_message_sent_from_a_handler_is_stored_for_the_running_tenant_and_leaves_without_a_tenant(string $method): void
    {
        $sender = $this->senderWithTenants(DbalBackedMessageChannelBuilder::create('tickets'));

        $sender->sendCommandWithRouting(routingKey: 'relay', command: ['method' => $method, 'metadata' => []], metadata: ['tenant' => 'tenant_b']);

        $this->assertSame([], $this->tenantsReceivedFrom($this->connectionForTenantA()));
        $this->assertSame([null], $this->tenantsReceivedFrom($this->connectionForTenantB()));
    }

    public static function tenantsGivenInAHandler(): iterable
    {
        foreach (self::distributedBusMethods() as $name => [$method]) {
            yield "{$name} with the running tenant" => [$method, 'tenant_a'];
            yield "{$name} with another tenant" => [$method, 'tenant_b'];
            yield "{$name} with a tenant only the other service knows" => [$method, 'tenant_of_other_service'];
        }
    }

    #[DataProvider('tenantsGivenInAHandler')]
    public function test_tenant_given_in_a_handler_reaches_the_other_service_from_the_database_of_the_running_tenant(string $method, string $givenTenant): void
    {
        $sender = $this->senderWithTenants(DbalBackedMessageChannelBuilder::create('tickets'));

        $sender->sendCommandWithRouting(routingKey: 'relay', command: ['method' => $method, 'metadata' => ['tenant' => $givenTenant]], metadata: ['tenant' => 'tenant_a']);

        $this->assertSame([$givenTenant], $this->tenantsReceivedFrom($this->connectionForTenantA()));
        $this->assertSame([], $this->tenantsReceivedFrom($this->connectionForTenantB()));
    }

    #[DataProvider('distributedBusMethods')]
    public function test_tenant_only_the_other_service_knows_is_passed_over_a_channel_without_tenants(string $method): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        $sender = $this->senderWithTenants($channel);
        [$receiver, $tickets] = $this->receiver($channel, $this->connectionForTenantA());

        self::send(bus: $sender->getDistributedBus(), method: $method, metadata: ['tenant' => 'tenant_of_other_service']);
        self::send(bus: $sender->getDistributedBus(), method: $method, metadata: []);
        $sender->sendCommandWithRouting(routingKey: 'relay', command: ['method' => $method, 'metadata' => ['tenant' => 'tenant_of_other_service']], metadata: ['tenant' => 'tenant_a']);
        $sender->sendCommandWithRouting(routingKey: 'relay', command: ['method' => $method, 'metadata' => []], metadata: ['tenant' => 'tenant_a']);
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame(['tenant_of_other_service', null, 'tenant_of_other_service', null], self::tenantsOf($tickets));
    }

    public function test_tenant_that_is_not_text_is_still_passed_over_a_channel_without_tenants(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        $sender = $this->senderWithTenants($channel);
        [$receiver, $tickets] = $this->receiver($channel, $this->connectionForTenantA());

        self::send(bus: $sender->getDistributedBus(), method: 'sendCommand', metadata: ['tenant' => 7]);
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([7], self::tenantsOf($tickets));
    }

    public function test_tenant_the_sender_has_no_database_for_is_refused_by_a_channel_with_tenants(): void
    {
        $sender = $this->senderWithTenants(DbalBackedMessageChannelBuilder::create('tickets'));

        try {
            self::send(bus: $sender->getDistributedBus(), method: 'sendCommand', metadata: ['tenant' => 'tenant_of_other_service']);
            $this->fail('The send was not refused');
        } catch (Exception $exception) {
            $this->assertSame(DatabaseErrorCode::MultiTenantMappingMissing->value, $exception->getCode());
            $this->assertStringContainsString('Lack of mapping for tenant `tenant_of_other_service`', $exception->getMessage());
        }

        $this->assertSendIsRefusedForLackOfTenant($sender, 'sendCommand');
    }

    public function test_tenant_without_a_database_of_its_own_is_stored_on_the_default_connection(): void
    {
        $sender = $this->senderWithTenants(
            DbalBackedMessageChannelBuilder::create('tickets'),
            tenants: MultiTenantConfiguration::createWithDefaultConnection(
                tenantHeaderName: 'tenant',
                tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection'],
                defaultConnectionName: 'tenant_b_connection',
            ),
        );

        self::send(bus: $sender->getDistributedBus(), method: 'sendCommand', metadata: ['tenant' => 'tenant_without_database']);

        $this->assertSame([], $this->tenantsReceivedFrom($this->connectionForTenantA()));
        $this->assertSame(['tenant_without_database'], $this->tenantsReceivedFrom($this->connectionForTenantB()));
    }

    public function test_tenant_of_one_send_is_not_used_by_the_next_one(): void
    {
        $sender = $this->senderWithTenants(DbalBackedMessageChannelBuilder::create('tickets'));

        self::send(bus: $sender->getDistributedBus(), method: 'sendCommand', metadata: ['tenant' => 'tenant_a']);

        $this->assertSendIsRefusedForLackOfTenant($sender, 'sendCommand');
        self::send(bus: $sender->getDistributedBus(), method: 'sendCommand', metadata: ['tenant' => 'tenant_b']);
        $this->assertSame(['tenant_a'], $this->tenantsReceivedFrom($this->connectionForTenantA()));
        $this->assertSame(['tenant_b'], $this->tenantsReceivedFrom($this->connectionForTenantB()));
    }

    public function test_sends_running_at_the_same_time_keep_their_own_tenant(): void
    {
        $pause = new class () {
            #[Around(pointcut: DistributedBus::class)]
            public function pause(MethodInvocation $invocation): mixed
            {
                if (Fiber::getCurrent() !== null) {
                    Fiber::suspend();
                }

                return $invocation->proceed();
            }
        };
        $sender = $this->senderWithTenants(channel: DbalBackedMessageChannelBuilder::create('tickets'), handlers: [$pause]);

        $first = new Fiber(fn () => self::send(bus: $sender->getDistributedBus(), method: 'sendCommand', metadata: ['tenant' => 'tenant_a']));
        $second = new Fiber(fn () => self::send(bus: $sender->getDistributedBus(), method: 'sendCommand', metadata: ['tenant' => 'tenant_b']));
        $first->start();
        $second->start();
        $this->assertSendIsRefusedForLackOfTenant($sender, 'sendCommand');
        $first->resume();
        $second->resume();

        $this->assertTrue($first->isTerminated() && $second->isTerminated());
        $this->assertSame(['tenant_a'], $this->tenantsReceivedFrom($this->connectionForTenantA()));
        $this->assertSame(['tenant_b'], $this->tenantsReceivedFrom($this->connectionForTenantB()));
    }

    public static function metadataGivenInAFailingHandler(): iterable
    {
        yield 'without a tenant' => [[]];
        yield 'with another tenant' => [['tenant' => 'tenant_b']];
    }

    #[DataProvider('metadataGivenInAFailingHandler')]
    public function test_handler_that_fails_after_the_send_leaves_no_message_behind(array $metadata): void
    {
        $sender = $this->senderWithTenants(DbalBackedMessageChannelBuilder::create('tickets'));

        try {
            $sender->sendCommandWithRouting(routingKey: 'relay.andFail', command: ['method' => 'sendCommand', 'metadata' => $metadata], metadata: ['tenant' => 'tenant_a']);
            $this->fail('The handler did not fail');
        } catch (RuntimeException $exception) {
            $this->assertSame('Relay failed', $exception->getMessage());
        }

        $this->assertSame([], $this->tenantsReceivedFrom($this->connectionForTenantA()));
        $this->assertSame([], $this->tenantsReceivedFrom($this->connectionForTenantB()));
    }

    public function test_no_other_header_of_the_running_message_leaves_with_a_distributed_message(): void
    {
        $sender = $this->senderWithTenants(DbalBackedMessageChannelBuilder::create('tickets'));

        $sender->sendCommandWithRouting(routingKey: 'relay', command: ['method' => 'sendCommand', 'metadata' => ['given' => 'yes']], metadata: ['tenant' => 'tenant_a', 'userId' => '12']);

        [$receiver, $tickets] = $this->receiver(DbalBackedMessageChannelBuilder::create('tickets'), $this->connectionForTenantA());
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->assertCount(1, $tickets->received);
        $this->assertSame('yes', $tickets->received[0]['given']);
        $this->assertArrayNotHasKey('userId', $tickets->received[0]);
        $this->assertArrayNotHasKey('tenant', $tickets->received[0]);
    }

    public function test_service_with_tenants_handles_the_message_for_the_tenant_given_by_the_sender(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        $sender = $this->senderWithTenants($channel);
        $tickets = new class () {
            public array $activeTenants = [];

            #[Distributed]
            #[CommandHandler('ticket.register')]
            public function register(string $ticket, MultiTenantConnectionFactory $tenants): void
            {
                $this->activeTenants[] = $tenants->currentActiveTenant();
            }
        };
        $receiver = $this->service(serviceName: 'ticket_service', handlers: [$tickets], extensionObjects: [$channel, $this->tenants()], services: $this->tenantConnections());

        self::send(bus: $sender->getDistributedBus(), method: 'sendCommand', metadata: ['tenant' => 'tenant_b']);
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame(['tenant_b'], $tickets->activeTenants);
    }

    private static function send(DistributedBus $bus, string $method, array $metadata): void
    {
        match ($method) {
            'sendCommand' => $bus->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'Printer is broken', metadata: $metadata),
            'convertAndSendCommand' => $bus->convertAndSendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: ['Printer is broken'], metadata: $metadata),
            'publishEvent' => $bus->publishEvent(routingKey: 'invoice.paid', event: 'invoice-1', sourceMediaType: MediaType::TEXT_PLAIN, metadata: $metadata),
            'convertAndPublishEvent' => $bus->convertAndPublishEvent(routingKey: 'invoice.paid', event: ['invoice-1'], metadata: $metadata),
            'sendMessage' => $bus->sendMessage(targetServiceName: 'ticket_service', routingKey: 'ticket.check', payload: 'ticket-1', metadata: $metadata),
        };
    }

    private function assertSendIsRefusedForLackOfTenant(FlowTestSupport $sender, string $method): void
    {
        $refusal = null;
        try {
            self::send(bus: $sender->getDistributedBus(), method: $method, metadata: []);
        } catch (Exception $exception) {
            $refusal = $exception;
        }

        $this->assertSame(DatabaseErrorCode::MultiTenantHeaderMissing->value, $refusal?->getCode());
        $this->assertStringContainsString("metadata: ['tenant' => '...']", $refusal->getMessage());
        $this->assertStringContainsString('Distributed Bus', $refusal->getMessage());
    }

    private function senderWithTenants(MessageChannelBuilder $channel, array $handlers = [], ?MultiTenantConfiguration $tenants = null): FlowTestSupport
    {
        $relay = new class () {
            #[CommandHandler('relay')]
            public function relay(array $command, DistributedBus $bus): void
            {
                $this->sendWith($bus, $command);
            }

            #[CommandHandler('relay.andFail')]
            public function relayAndFail(array $command, DistributedBus $bus): void
            {
                $this->sendWith($bus, $command);

                throw new RuntimeException('Relay failed');
            }

            private function sendWith(DistributedBus $bus, array $command): void
            {
                match ($command['method']) {
                    'sendCommand' => $bus->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'Printer is broken', metadata: $command['metadata']),
                    'convertAndSendCommand' => $bus->convertAndSendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: ['Printer is broken'], metadata: $command['metadata']),
                    'publishEvent' => $bus->publishEvent(routingKey: 'invoice.paid', event: 'invoice-1', metadata: $command['metadata']),
                    'convertAndPublishEvent' => $bus->convertAndPublishEvent(routingKey: 'invoice.paid', event: ['invoice-1'], metadata: $command['metadata']),
                    'sendMessage' => $bus->sendMessage(targetServiceName: 'ticket_service', routingKey: 'ticket.check', payload: 'ticket-1', metadata: $command['metadata']),
                };
            }
        };

        $sender = $this->service(
            serviceName: 'billing',
            handlers: [$relay, ...$handlers],
            extensionObjects: [
                $channel,
                $tenants ?? $this->tenants(),
                DistributedServiceMap::initialize()
                    ->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets')
                    ->withEventMapping(channelName: 'tickets', subscriptionKeys: ['invoice.*']),
            ],
            services: $this->tenantConnections(),
        );
        $sender->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        return $sender;
    }

    private static function tenantsOf(object $tickets): array
    {
        return array_map(static fn (array $headers): mixed => $headers['tenant'] ?? null, $tickets->received);
    }

    private function tenantsReceivedFrom(ConnectionFactory $connection): array
    {
        [$receiver, $tickets] = $this->receiver(DbalBackedMessageChannelBuilder::create('tickets'), $connection);
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        return self::tenantsOf($tickets);
    }

    private function receiver(MessageChannelBuilder $channel, ConnectionFactory $connection): array
    {
        $tickets = new class () {
            public array $received = [];

            #[Distributed]
            #[CommandHandler('ticket.register')]
            public function register(#[Headers] array $headers): void
            {
                $this->received[] = $headers;
            }

            #[Distributed]
            #[EventHandler('invoice.paid')]
            public function invoicePaid(#[Headers] array $headers): void
            {
                $this->received[] = $headers;
            }

            #[Distributed]
            #[InternalHandler('ticket.check')]
            public function check(#[Headers] array $headers): void
            {
                $this->received[] = $headers;
            }
        };

        return [$this->service(serviceName: 'ticket_service', handlers: [$tickets], extensionObjects: [$channel], services: [DbalConnectionFactory::class => $connection]), $tickets];
    }

    private function service(string $serviceName, array $handlers, array $extensionObjects, array $services): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: array_map(static fn (object $handler): string => $handler::class, $handlers),
            containerOrAvailableServices: [...$handlers, ...$services],
            extensionObjects: [...$extensionObjects, ServiceConfiguration::createWithDefaults()->withServiceName($serviceName)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function tenants(): MultiTenantConfiguration
    {
        return MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection']);
    }

    private function tenantConnections(): array
    {
        return ['tenant_a_connection' => $this->connectionForTenantA(), 'tenant_b_connection' => $this->connectionForTenantB()];
    }
}
