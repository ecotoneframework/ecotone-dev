<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\MultiTenant;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\OutboxForwardingMessageChannel;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Dbal\Database\EnqueueTableManager;
use Ecotone\Enqueue\ConnectionFactory;
use Ecotone\Test\ChannelTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class BatchForwardingMultiTenantTest extends DbalMessagingTestCase
{
    public function test_each_run_publishes_batch_from_next_tenant_outbox_in_round_robin(): void
    {
        foreach ([$this->connectionForTenantA(), $this->connectionForTenantB()] as $connectionFactory) {
            (new EnqueueTableManager(EnqueueTableManager::DEFAULT_TABLE_NAME, true, null))
                ->createTable($connectionFactory->createContext()->getDbalConnection());
        }

        $orderService = new class () {
            #[Asynchronous('orders')]
            #[CommandHandler('order.register', endpointId: 'orderRegisterEndpoint')]
            public function register(string $order): void
            {
            }
        };

        $messaging = $this->bootstrapFlowTesting(
            [$orderService::class],
            [
                $orderService,
                'tenant_a_connection' => $this->connectionForTenantA(),
                'tenant_b_connection' => $this->connectionForTenantB(),
            ],
            extensionObjects: [
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection'], ),
                OutboxForwardingMessageChannel::create('orders', 'outbox', 'orderProcessing'),
                DbalBackedMessageChannelBuilder::create('outbox'),
                SimpleMessageChannelBuilder::createQueueChannel('orderProcessing'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $messaging->sendCommandWithRouting('order.register', 'espresso', metadata: ['tenant' => 'tenant_a']);
        $messaging->sendCommandWithRouting('order.register', 'latte', metadata: ['tenant' => 'tenant_a']);
        $messaging->sendCommandWithRouting('order.register', 'flat white', metadata: ['tenant' => 'tenant_b']);

        $this->assertSame(2, $this->amountOfOutboxRowsFor($this->connectionForTenantA()));
        $this->assertSame(1, $this->amountOfOutboxRowsFor($this->connectionForTenantB()));

        $messaging->run('outbox', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));

        $this->assertSame(['espresso', 'latte'], $this->payloadsOf($this->receiveAllFrom(ChannelTestSupport::of($messaging)->getMessageChannel('orderProcessing'))));
        $this->assertSame(0, $this->amountOfOutboxRowsFor($this->connectionForTenantA()));
        $this->assertSame(1, $this->amountOfOutboxRowsFor($this->connectionForTenantB()));

        $messaging->run('outbox', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));

        $this->assertSame(['flat white'], $this->payloadsOf($this->receiveAllFrom(ChannelTestSupport::of($messaging)->getMessageChannel('orderProcessing'))));
        $this->assertSame(0, $this->amountOfOutboxRowsFor($this->connectionForTenantB()));
    }

    public function test_a_finishing_run_forwards_every_message_of_a_tenant_whose_turn_comes_after_an_empty_one(): void
    {
        $orders = new class () {
            private array $placed = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                $this->placed[] = $order;
            }

            #[QueryHandler('order.placed')]
            public function placed(): array
            {
                return $this->placed;
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, 'tenant_a_connection' => $this->connectionForTenantA(), 'tenant_b_connection' => $this->connectionForTenantB()],
            extensionObjects: [
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection']),
                OutboxForwardingMessageChannel::create('orders', 'outbox', 'processing')->withMaxForwardingBatchSize(1),
                DbalBackedMessageChannelBuilder::create('outbox'),
                SimpleMessageChannelBuilder::createQueueChannel('processing'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        foreach (['espresso', 'latte', 'flat white'] as $order) {
            $ecotone->sendCommandWithRouting('order.place', $order, metadata: ['tenant' => 'tenant_b']);
        }

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->run('processing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame(['espresso', 'latte', 'flat white'], $ecotone->sendQueryWithRouting('order.placed'));
    }

    public static function endpointsReadingADatabaseChannel(): iterable
    {
        yield 'an outbox' => ['outbox'];
        yield 'an asynchronous channel' => ['invoices'];
    }

    #[DataProvider('endpointsReadingADatabaseChannel')]
    public function test_an_idle_finishing_run_over_several_tenants_ends_without_a_pause(string $endpoint): void
    {
        $waitedUntil = [];
        $ecotone = $this->bootstrapIdleTenants($waitedUntil);

        $ecotone->run($endpoint, ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([], $waitedUntil);
    }

    public function test_an_idle_run_that_waits_for_messages_pauses_between_the_turns_of_the_tenants(): void
    {
        $waitedUntil = [];
        $ecotone = $this->bootstrapIdleTenants($waitedUntil);

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithDefaults()->withExecutionTimeLimitInMilliseconds(250));

        $this->assertSame(['12:00:00.001', '12:00:00.101', '12:00:00.201', '12:00:00.250', '12:00:00.251'], $waitedUntil);
    }

    private function bootstrapIdleTenants(array &$waitedUntil): FlowTestSupport
    {
        $orders = new class () {
            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
            }

            #[Asynchronous('invoices')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(string $invoice): void
            {
            }
        };

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, 'tenant_a_connection' => $this->connectionForTenantA(), 'tenant_b_connection' => $this->connectionForTenantB()],
            extensionObjects: [
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection']),
                OutboxForwardingMessageChannel::create('orders', 'outbox', 'processing'),
                DbalBackedMessageChannelBuilder::create('outbox'),
                DbalBackedMessageChannelBuilder::create('invoices'),
                SimpleMessageChannelBuilder::createQueueChannel('processing'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            initialTime: new DateTimeImmutable('2026-03-01 12:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->whenWaiting(function (DateTimeImmutable $now) use (&$waitedUntil): void {
            $waitedUntil[] = $now->format('H:i:s.v');
        });

        return $ecotone;
    }

    private function amountOfOutboxRowsFor(ConnectionFactory $connectionFactory): int
    {
        $connection = $connectionFactory->createContext()->getDbalConnection();
        if (! self::checkIfTableExists($connection, 'enqueue')) {
            return 0;
        }

        return (int) $connection->fetchOne('SELECT COUNT(*) FROM enqueue WHERE queue = ?', ['outbox']);
    }

    /**
     * @param \Ecotone\Api\Messaging\Message[] $messages
     * @return string[]
     */
    private function payloadsOf(array $messages): array
    {
        return array_map(fn ($message) => $message->getPayload(), $messages);
    }

    private function receiveAllFrom(\Ecotone\Api\Messaging\PollableChannel $channel): array
    {
        $messages = [];
        while ($message = $channel->receive()) {
            $messages[] = $message;
        }

        return $messages;
    }
}
