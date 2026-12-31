<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\MultiTenant;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Poller;
use Ecotone\Api\Attribute\Scheduled;
use Ecotone\Api\Dbal\Attribute\CurrentConnection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\DistributedBus;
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
final class TenantOfReceivedMessageTest extends DbalMessagingTestCase
{
    public const TABLE = 'orders_of_received_messages';

    public function setUp(): void
    {
        parent::setUp();

        foreach ([$this->connectionForTenantA(), $this->connectionForTenantB()] as $connectionFactory) {
            $connection = $connectionFactory->createContext()->getDbalConnection();
            $connection->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);
            $connection->executeStatement('CREATE TABLE ' . self::TABLE . ' (order_id VARCHAR(255))');
        }
    }

    public static function transactions(): iterable
    {
        yield 'with database transactions and deduplication' => [true];
        yield 'without database transactions and deduplication' => [false];
    }

    #[DataProvider('transactions')]
    public function test_message_without_a_tenant_is_handled_for_the_tenant_whose_database_it_was_received_from(bool $transactions): void
    {
        [$ecotone, $orders] = $this->shop(DbalBackedMessageChannelBuilder::create('orders'), $transactions);
        $this->sendWithoutTenantTo($this->connectionForTenantA(), 'milk');
        $this->sendWithoutTenantTo($this->connectionForTenantB(), 'bread');

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['milk', null, 'tenant_a'], ['bread', null, 'tenant_b']], $orders->handled);
        $this->assertSame(['milk'], $this->ordersIn($this->connectionForTenantA()));
        $this->assertSame(['bread'], $this->ordersIn($this->connectionForTenantB()));
    }

    #[DataProvider('transactions')]
    public function test_message_without_a_tenant_is_handled_for_the_tenant_of_its_database_also_with_a_default_connection(bool $transactions): void
    {
        [$ecotone, $orders] = $this->shop(channel: DbalBackedMessageChannelBuilder::create('orders'), transactions: $transactions, tenants: $this->tenantAWithDefaultConnectionOfB());
        $this->sendWithoutTenantTo($this->connectionForTenantA(), 'milk');

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['milk', null, 'tenant_a']], $orders->handled);
        $this->assertSame(['milk'], $this->ordersIn($this->connectionForTenantA()));
        $this->assertSame([], $this->ordersIn($this->connectionForTenantB()));
    }

    #[DataProvider('transactions')]
    public function test_message_with_a_tenant_keeps_it_when_received_from_the_database_of_another_tenant(bool $transactions): void
    {
        [$ecotone, $orders] = $this->shop(DbalBackedMessageChannelBuilder::create('orders'), $transactions);
        $this->sendWithoutTenantTo(connection: $this->connectionForTenantA(), order: 'milk', metadata: ['tenant' => 'tenant_b']);

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['milk', 'tenant_b', 'tenant_b']], $orders->handled);
        $this->assertSame([], $this->ordersIn($this->connectionForTenantA()));
        $this->assertSame(['milk'], $this->ordersIn($this->connectionForTenantB()));
    }

    public function test_messages_without_a_tenant_from_every_channel_of_a_dynamic_channel_are_handled_for_the_tenant_of_their_database(): void
    {
        $lanes = [DbalBackedMessageChannelBuilder::create('orders_first'), DbalBackedMessageChannelBuilder::create('orders_second')];
        [$ecotone, $orders] = $this->shop(DynamicMessageChannelBuilder::createRoundRobin('orders', ['orders_first', 'orders_second']), otherChannels: $lanes);
        foreach (['tenant_a' => $this->connectionForTenantA(), 'tenant_b' => $this->connectionForTenantB()] as $tenant => $connection) {
            foreach (['orders_first', 'orders_second'] as $channelName) {
                $this->sendWithoutTenantTo(
                    connection: $connection,
                    order: $tenant . ' ' . $channelName,
                    channel: DynamicMessageChannelBuilder::createRoundRobin('orders', [$channelName]),
                    otherChannels: $lanes,
                );
            }
        }

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertEqualsCanonicalizing([
            ['tenant_a orders_first', null, 'tenant_a'],
            ['tenant_a orders_second', null, 'tenant_a'],
            ['tenant_b orders_first', null, 'tenant_b'],
            ['tenant_b orders_second', null, 'tenant_b'],
        ], $orders->handled);
        $this->assertEqualsCanonicalizing(['tenant_a orders_first', 'tenant_a orders_second'], $this->ordersIn($this->connectionForTenantA()));
        $this->assertEqualsCanonicalizing(['tenant_b orders_first', 'tenant_b orders_second'], $this->ordersIn($this->connectionForTenantB()));
    }

    public static function channelsThatSayNothingAboutTheTenant(): iterable
    {
        foreach (self::transactions() as $name => [$transactions]) {
            yield "in-memory channel {$name}" => [SimpleMessageChannelBuilder::createQueueChannel('orders'), $transactions];
            yield "database channel without tenants {$name}" => [DbalBackedMessageChannelBuilder::create('orders', 'connection_without_tenants'), $transactions];
        }
    }

    #[DataProvider('channelsThatSayNothingAboutTheTenant')]
    public function test_message_without_a_tenant_from_a_channel_without_tenants_is_refused(MessageChannelBuilder $channel, bool $transactions): void
    {
        [$ecotone, $orders] = $this->shop($channel, $transactions);
        $this->sendWithoutTenantTo(connection: $this->connectionForTenantA(), order: 'milk', channel: $channel);

        $this->assertRunIsRefusedForLackOfTenant($ecotone, 'orders');

        $this->assertSame([], $orders->handled);
    }

    #[DataProvider('channelsThatSayNothingAboutTheTenant')]
    public function test_default_connection_serves_a_message_without_a_tenant_from_a_channel_without_tenants_only_without_transactions_and_deduplication(MessageChannelBuilder $channel, bool $transactions): void
    {
        [$ecotone, $orders] = $this->shop(channel: $channel, transactions: $transactions, tenants: $this->tenantAWithDefaultConnectionOfB());
        $this->sendWithoutTenantTo(connection: $this->connectionForTenantA(), order: 'milk', channel: $channel);

        if ($transactions) {
            $this->assertRunIsRefusedForLackOfTenant($ecotone, 'orders');
            $this->assertSame([], $orders->handled);

            return;
        }
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['milk', null, null]], $orders->handled);
        $this->assertSame([], $this->ordersIn($this->connectionForTenantA()));
        $this->assertSame(['milk'], $this->ordersIn($this->connectionForTenantB()));
    }

    #[DataProvider('transactions')]
    public function test_message_of_a_scheduled_method_is_not_handled_for_the_tenant_of_the_turn(bool $transactions): void
    {
        [$ecotone, $orders] = $this->shop(DbalBackedMessageChannelBuilder::create('orders'), $transactions);
        $this->assertRunIsRefusedForLackOfTenant($ecotone, 'orders.scheduled');
        $this->assertSame([], $orders->handled);

        [$ecotone, $orders] = $this->shop(channel: DbalBackedMessageChannelBuilder::create('orders'), transactions: $transactions, tenants: $this->tenantAWithDefaultConnectionOfB());
        if ($transactions) {
            $this->assertRunIsRefusedForLackOfTenant($ecotone, 'orders.scheduled');
            $this->assertSame([], $orders->handled);

            return;
        }
        $ecotone->run('orders.scheduled', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $this->assertSame([['scheduled', null, null]], $orders->handled);
        $this->assertSame(['scheduled'], $this->ordersIn($this->connectionForTenantB()));
    }

    public function test_command_sent_from_the_handler_follows_the_tenant_of_the_received_message(): void
    {
        [$ecotone, $orders] = $this->shop(DbalBackedMessageChannelBuilder::create('orders'));
        $this->sendWithoutTenantTo(connection: $this->connectionForTenantB(), order: 'milk', routingKey: 'order.placeThroughAnotherCommand');

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['milk', null, 'tenant_b']], $orders->handled);
        $this->assertSame(['milk'], $this->ordersIn($this->connectionForTenantB()));
    }

    public function test_tenant_ends_with_the_message_it_was_received_with(): void
    {
        [$ecotone, $orders] = $this->shop(DbalBackedMessageChannelBuilder::create('orders'));
        $this->sendWithoutTenantTo($this->connectionForTenantA(), 'milk');

        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));

        $this->assertSame([['milk', null, 'tenant_a']], $orders->handled);
        $this->assertCommandIsRefusedForLackOfTenant($ecotone);
    }

    public function test_tenant_ends_with_a_message_that_failed_and_the_requeued_message_is_handled_for_its_tenant_again(): void
    {
        [$ecotone, $orders] = $this->shop(DbalBackedMessageChannelBuilder::create('orders'));
        $orders->failures = 1;
        $this->sendWithoutTenantTo($this->connectionForTenantA(), 'milk');

        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false));

        $this->assertSame([], $orders->handled);
        $this->assertCommandIsRefusedForLackOfTenant($ecotone);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->assertSame([['milk', null, 'tenant_a']], $orders->handled);
        $this->assertSame(['milk'], $this->ordersIn($this->connectionForTenantA()));
        $this->assertSame([], $this->ordersIn($this->connectionForTenantB()));
    }

    public function test_instant_retry_of_a_failed_message_keeps_its_tenant(): void
    {
        [$ecotone, $orders] = $this->shop(DbalBackedMessageChannelBuilder::create('orders'), instantRetries: true);
        $orders->failures = 1;
        $this->sendWithoutTenantTo($this->connectionForTenantB(), 'milk');

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['milk', null, 'tenant_b']], $orders->handled);
        $this->assertSame(['milk'], $this->ordersIn($this->connectionForTenantB()));
        $this->assertCommandIsRefusedForLackOfTenant($ecotone);
    }

    public function test_failed_message_waits_in_the_dead_letter_of_its_tenant_and_is_replayed_for_it(): void
    {
        [$ecotone, $orders] = $this->shop(DbalBackedMessageChannelBuilder::create('orders'), errorChannel: 'dbal_dead_letter');
        $orders->failures = 1;
        $this->sendWithoutTenantTo($this->connectionForTenantB(), 'milk');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        $this->assertSame([], $orders->handled);
        $this->assertCommandIsRefusedForLackOfTenant($ecotone);
        $ecotone->runConsoleCommand('ecotone:deadletter:replay-all', ['header' => ['tenant:tenant_a']]);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->assertSame([], $orders->handled);

        $ecotone->runConsoleCommand('ecotone:deadletter:replay-all', ['header' => ['tenant:tenant_b']]);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->assertSame(['tenant_b'], array_column($orders->handled, 2));
        $this->assertSame(['milk'], $this->ordersIn($this->connectionForTenantB()));
        $this->assertSame([], $this->ordersIn($this->connectionForTenantA()));
    }

    public function test_message_handled_while_another_one_is_handled_does_not_change_its_tenant(): void
    {
        [$ecotone, $orders] = $this->shop(DbalBackedMessageChannelBuilder::create('orders'), otherChannels: [SimpleMessageChannelBuilder::createQueueChannel('notes')]);
        $orders->duringHandling = function () use ($ecotone): void {
            $this->assertRunIsRefusedForLackOfTenant($ecotone, 'notes');
        };
        $ecotone->sendDirectToChannel('notes.write', 'note');
        $this->sendWithoutTenantTo($this->connectionForTenantA(), 'milk');

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['milk', null, 'tenant_a']], $orders->handled);
        $this->assertSame(['milk'], $this->ordersIn($this->connectionForTenantA()));
    }

    public function test_messages_handled_at_the_same_time_keep_their_own_tenant(): void
    {
        [$ecotone, $orders] = $this->shop(DbalBackedMessageChannelBuilder::create('orders'));
        $orders->duringHandling = static function (): void {
            if (Fiber::getCurrent() !== null) {
                Fiber::suspend();
            }
        };
        $this->sendWithoutTenantTo($this->connectionForTenantA(), 'milk');
        $this->sendWithoutTenantTo($this->connectionForTenantB(), 'bread');

        $suspended = new Fiber(static fn () => $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)));
        $suspended->start();
        $this->assertCommandIsRefusedForLackOfTenant($ecotone);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $suspended->resume();

        $this->assertTrue($suspended->isTerminated());
        $this->assertSame([['bread', null, 'tenant_b'], ['milk', null, 'tenant_a']], $orders->handled);
        $this->assertSame(['milk'], $this->ordersIn($this->connectionForTenantA()));
        $this->assertSame(['bread'], $this->ordersIn($this->connectionForTenantB()));
    }

    public static function sendsThroughAnOutbox(): iterable
    {
        foreach (['command', 'event'] as $kind) {
            yield "{$kind} without a tenant to a channel with tenants" => [$kind, [], true, ['tenant_a'], [null]];
            yield "{$kind} with the running tenant to a channel with tenants" => [$kind, ['tenant' => 'tenant_a'], true, ['tenant_a'], ['tenant_a']];
            yield "{$kind} with another tenant to a channel with tenants" => [$kind, ['tenant' => 'tenant_b'], true, ['tenant_b'], ['tenant_b']];
            yield "{$kind} without a tenant to a channel without tenants" => [$kind, [], false, ['tenant_b'], [null]];
            yield "{$kind} with the running tenant to a channel without tenants" => [$kind, ['tenant' => 'tenant_a'], false, ['tenant_b'], ['tenant_a']];
            yield "{$kind} with another tenant to a channel without tenants" => [$kind, ['tenant' => 'tenant_b'], false, ['tenant_b'], ['tenant_b']];
        }
    }

    #[DataProvider('sendsThroughAnOutbox')]
    public function test_distributed_message_sent_from_a_handler_leaves_the_outbox(string $kind, array $metadata, bool $targetWithTenants, array $databases, array $receivedTenants): void
    {
        $target = $targetWithTenants ? DbalBackedMessageChannelBuilder::create('tickets') : DbalBackedMessageChannelBuilder::create('tickets', 'tenant_b_connection');
        [$ecotone] = $this->shop(DbalBackedMessageChannelBuilder::create('orders'), otherChannels: [
            $target,
            DbalBackedMessageChannelBuilder::create('outbox'),
            DistributedServiceMap::initialize()
                ->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets')
                ->withEventMapping(channelName: 'tickets', subscriptionKeys: ['invoice.*'])
                ->withAsynchronousChannel('outbox'),
        ]);

        $ecotone->sendCommandWithRouting(routingKey: 'distribute.' . $kind, command: $metadata, metadata: ['tenant' => 'tenant_a']);
        $ecotone->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $received = [
            'tenant_a' => $this->tenantsReceivedByTicketServiceFrom($this->connectionForTenantA()),
            'tenant_b' => $this->tenantsReceivedByTicketServiceFrom($this->connectionForTenantB()),
        ];
        $this->assertSame([...['tenant_a' => [], 'tenant_b' => []], ...array_fill_keys($databases, $receivedTenants)], $received);
    }

    public function test_send_outside_a_handler_through_an_outbox_uses_the_given_tenant(): void
    {
        [$ecotone] = $this->shop(DbalBackedMessageChannelBuilder::create('orders'), otherChannels: [
            DbalBackedMessageChannelBuilder::create('tickets'),
            DbalBackedMessageChannelBuilder::create('outbox'),
            DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets')->withAsynchronousChannel('outbox'),
        ]);

        $ecotone->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'Printer is broken', metadata: ['tenant' => 'tenant_b']);
        $ecotone->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([], $this->tenantsReceivedByTicketServiceFrom($this->connectionForTenantA()));
        $this->assertSame(['tenant_b'], $this->tenantsReceivedByTicketServiceFrom($this->connectionForTenantB()));
    }

    private function assertRunIsRefusedForLackOfTenant(FlowTestSupport $ecotone, string $endpoint): void
    {
        $this->assertRefusedForLackOfTenant(static fn () => $ecotone->run($endpoint, ExecutionPollingMetadata::createWithFinishWhenNoMessages()));
    }

    private function assertCommandIsRefusedForLackOfTenant(FlowTestSupport $ecotone): void
    {
        $this->assertRefusedForLackOfTenant(static fn () => $ecotone->sendCommandWithRouting('order.placeNow', 'without tenant'));
    }

    private function assertRefusedForLackOfTenant(callable $action): void
    {
        $refusal = null;
        try {
            $action();
        } catch (Exception $exception) {
            $refusal = $exception;
        }

        $this->assertSame(DatabaseErrorCode::MultiTenantHeaderMissing->value, $refusal?->getCode());
        $this->assertStringContainsString("metadata: ['tenant' => '...']", $refusal->getMessage());
        $this->assertStringContainsString('#[WithTenantResolver] on the #[KafkaConsumer], #[RabbitConsumer] or #[Scheduled] method', $refusal->getMessage());
        $this->assertStringContainsString('MultiTenantConfiguration::createWithDefaultConnection()', $refusal->getMessage());
        $this->assertStringContainsString("DbalBackedMessageChannelBuilder::create('channel_name', 'its_connection_reference')", $refusal->getMessage());
    }

    private function tenantAWithDefaultConnectionOfB(): MultiTenantConfiguration
    {
        return MultiTenantConfiguration::createWithDefaultConnection(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection'], defaultConnectionName: 'tenant_b_connection');
    }

    private function ordersIn(ConnectionFactory $connectionFactory): array
    {
        return $connectionFactory->createContext()->getDbalConnection()->fetchFirstColumn('SELECT order_id FROM ' . self::TABLE);
    }

    private function sendWithoutTenantTo(ConnectionFactory $connection, string $order, array $metadata = [], string $routingKey = 'order.place', ?MessageChannelBuilder $channel = null, array $otherChannels = []): void
    {
        $orders = $this->ordersHandler();
        $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, DbalConnectionFactory::class => $connection, 'connection_without_tenants' => $connection],
            extensionObjects: [$channel ?? DbalBackedMessageChannelBuilder::create('orders'), ...$otherChannels, SimpleMessageChannelBuilder::createQueueChannel('notes')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->sendCommandWithRouting(routingKey: $routingKey, command: $order, metadata: $metadata);
    }

    private function tenantsReceivedByTicketServiceFrom(ConnectionFactory $connection): array
    {
        $tickets = new class () {
            public array $tenants = [];

            #[Distributed]
            #[CommandHandler('ticket.register')]
            public function register(#[Headers] array $headers): void
            {
                $this->tenants[] = $headers['tenant'] ?? null;
            }

            #[Distributed]
            #[EventHandler('invoice.paid')]
            public function invoicePaid(#[Headers] array $headers): void
            {
                $this->tenants[] = $headers['tenant'] ?? null;
            }
        };
        $this->bootstrapFlowTesting(
            classesToResolve: [$tickets::class],
            containerOrAvailableServices: [$tickets, DbalConnectionFactory::class => $connection],
            extensionObjects: [DbalBackedMessageChannelBuilder::create('tickets'), ServiceConfiguration::createWithDefaults()->withServiceName('ticket_service')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        return $tickets->tenants;
    }

    private function shop(MessageChannelBuilder $channel, bool $transactions = true, ?MultiTenantConfiguration $tenants = null, array $otherChannels = [], bool $instantRetries = false, ?string $errorChannel = null): array
    {
        $orders = $this->ordersHandler();
        $distribution = new class () {
            #[CommandHandler('distribute.command')]
            public function command(array $metadata, DistributedBus $bus): void
            {
                $bus->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'Printer is broken', metadata: $metadata);
            }

            #[CommandHandler('distribute.event')]
            public function event(array $metadata, DistributedBus $bus): void
            {
                $bus->publishEvent(routingKey: 'invoice.paid', event: 'invoice-1', metadata: $metadata);
            }
        };
        $services = [
            $orders,
            'tenant_a_connection' => $this->connectionForTenantA(),
            'tenant_b_connection' => $this->connectionForTenantB(),
            'connection_without_tenants' => $this->connectionForTenantA(),
        ];
        $serviceConfiguration = ServiceConfiguration::createWithDefaults()->withServiceName('shop');
        $isDistributing = array_filter($otherChannels, static fn (object $extension): bool => $extension instanceof DistributedServiceMap) !== [];
        $hasNotes = array_filter($otherChannels, static fn (object $extension): bool => $extension instanceof SimpleMessageChannelBuilder) !== [];

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class, ...($isDistributing ? [$distribution::class] : [])],
            containerOrAvailableServices: [...$services, ...($isDistributing ? [$distribution] : [])],
            extensionObjects: [
                $channel,
                ...$otherChannels,
                ...($hasNotes ? [] : [SimpleMessageChannelBuilder::createQueueChannel('notes')]),
                $tenants ?? MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection']),
                DbalConfiguration::createWithDefaults()
                    ->withTransactionOnAsynchronousEndpoints($transactions)
                    ->withTransactionOnCommandBus($transactions)
                    ->withDeduplication($transactions),
                $errorChannel === null ? $serviceConfiguration : $serviceConfiguration->withDefaultErrorChannel($errorChannel),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries($instantRetries),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        return [$ecotone, $orders];
    }

    private function ordersHandler(): object
    {
        return new class () {
            public array $handled = [];
            public int $failures = 0;
            public mixed $duringHandling = null;

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order, #[Headers] array $headers, #[CurrentConnection] Connection $connection, ?MultiTenantConnectionFactory $tenants): void
            {
                if ($this->failures-- > 0) {
                    throw new RuntimeException('Placing the order failed');
                }
                if ($this->duringHandling !== null) {
                    ($this->duringHandling)();
                }

                $this->store(order: $order, headers: $headers, connection: $connection, tenants: $tenants);
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.placeThroughAnotherCommand', endpointId: 'order.placeThroughAnotherCommand.endpoint')]
            public function placeThroughAnotherCommand(string $order, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('order.placeNow', $order);
            }

            #[CommandHandler('order.placeNow')]
            public function placeNow(string $order, #[Headers] array $headers, #[CurrentConnection] Connection $connection, ?MultiTenantConnectionFactory $tenants): void
            {
                $this->store(order: $order, headers: $headers, connection: $connection, tenants: $tenants);
            }

            #[Asynchronous('notes')]
            #[InternalHandler('notes.write', endpointId: 'notes.write.endpoint')]
            public function writeNote(string $note): void
            {
            }

            #[Scheduled(requestChannelName: 'order.placeScheduled', endpointId: 'orders.scheduled')]
            #[Poller(fixedRateInMilliseconds: 1)]
            public function schedule(): string
            {
                return 'scheduled';
            }

            #[InternalHandler('order.placeScheduled')]
            public function placeScheduled(string $order, #[Headers] array $headers, #[CurrentConnection] Connection $connection, ?MultiTenantConnectionFactory $tenants): void
            {
                $this->store(order: $order, headers: $headers, connection: $connection, tenants: $tenants);
            }

            private function store(string $order, array $headers, Connection $connection, ?MultiTenantConnectionFactory $tenants): void
            {
                $connection->insert(TenantOfReceivedMessageTest::TABLE, ['order_id' => $order]);
                $this->handled[] = [$order, $headers['tenant'] ?? null, $tenants?->hasActiveTenant() ? $tenants->currentActiveTenant() : null];
            }
        };
    }
}
