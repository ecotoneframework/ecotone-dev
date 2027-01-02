<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Interop\Queue\ConnectionFactory;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class CommandSentByProjectionTest extends EventSourcingMessagingTestCase
{
    public const TABLE = 'reservations_of_projection';

    protected function setUp(): void
    {
        parent::setUp();

        $this->reservationConnection()->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);
        $this->reservationConnection()->executeStatement('CREATE TABLE ' . self::TABLE . ' (order_id VARCHAR(50))');
    }

    protected function tearDown(): void
    {
        $this->reservationConnection()->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);

        parent::tearDown();
    }

    #[TestWith(['trigger'])]
    #[TestWith(['backfill'])]
    public function test_a_command_of_a_projection_that_fails_once_is_handled_by_the_next_trigger(string $run): void
    {
        $ecotone = $this->bootstrap(failures: 1);
        $this->placeOrder($ecotone);

        self::assertSame('the reservation failed', $this->failureOf($ecotone, $run));
        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame([], $this->reservations());

        $ecotone->triggerProjection('reservations')->triggerProjection('reservations');

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame(['order-1'], $this->reservations());
    }

    #[TestWith(['trigger'])]
    #[TestWith(['backfill'])]
    public function test_a_command_of_a_projection_that_always_fails_leaves_nothing_and_is_attempted_once_per_trigger(string $run): void
    {
        $ecotone = $this->bootstrap(failures: 100);
        $this->placeOrder($ecotone);

        self::assertSame('the reservation failed', $this->failureOf($ecotone, $run));
        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame([], $this->reservations());

        self::assertSame('the reservation failed', $this->failureOf($ecotone, 'trigger'));
        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame([], $this->reservations());
    }

    public function test_a_command_of_an_asynchronous_projection_that_fails_once_is_handled_by_the_retry_of_its_channel(): void
    {
        $ecotone = $this->bootstrap(failures: 1, projection: new #[Projection('reservations'), Asynchronous('projections'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)] class () {
            private int $batches = 0;

            #[EventHandler('order.placed')]
            public function whenPlaced(array $event, CommandBus $commandBus): void
            {
                $this->batches++;
                $commandBus->sendWithRouting('reserve', $event['orderId']);
            }

            #[QueryHandler('batches')]
            public function batches(): int
            {
                return $this->batches;
            }
        }, extensionObjects: [DbalBackedMessageChannelBuilder::create('projections')]);
        $this->placeOrder($ecotone);

        $ecotone->publishEventWithRouting('order.placed', ['orderId' => 'order-1'])->run('projections', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false));

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame(2, $ecotone->sendQueryWithRouting('batches'));
        self::assertSame(['order-1'], $this->reservations());
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_connection_of_its_event_store(): void
    {
        $this->assertOneAttemptOnStreamConnection(extensionObjects: [StreamConfiguration::forDefault('of_streams')]);
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_connection_of_one_stream(): void
    {
        $stream = new #[Stream('orders_of_other_connection')] class () {
        };

        $this->assertOneAttemptOnStreamConnection(
            extensionObjects: [StreamConfiguration::create('orders_of_other_connection')->withConnection('of_streams')],
            classes: [$stream::class],
        );
    }

    private function assertOneAttemptOnStreamConnection(array $extensionObjects = [], array $classes = []): void
    {
        $connectionOfStreams = $this->connectionForTenantB();
        $ecotone = $this->bootstrap(failures: 1, extensionObjects: $extensionObjects, services: ['of_streams' => $connectionOfStreams], classes: $classes);

        $failure = $connectionOfStreams->createContext()->getDbalConnection()->transactional(fn () => $this->failureOf($ecotone, 'command'));

        self::assertSame('the reservation failed', $failure);
        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
    }

    private function failureOf(FlowTestSupport $ecotone, string $run): ?string
    {
        try {
            match ($run) {
                'trigger' => $ecotone->triggerProjection('reservations'),
                'backfill' => $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'reservations']),
                'command' => $ecotone->sendCommandWithRouting('reserve', 'order-1'),
            };
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    private function reservationConnection(): Connection
    {
        return $this->connectionForTenantA()->createContext()->getDbalConnection();
    }

    private function reservations(): array
    {
        return $this->reservationConnection()->fetchFirstColumn('SELECT order_id FROM ' . self::TABLE);
    }

    private function placeOrder(FlowTestSupport $ecotone): void
    {
        $ecotone->getGateway(EventStore::class)->appendTo(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, [Event::createWithType(
            eventType: 'order.placed',
            event: ['orderId' => 'order-1'],
            metadata: [
                MessageHeaders::EVENT_AGGREGATE_TYPE => 'order',
                MessageHeaders::EVENT_AGGREGATE_ID => 'order-1',
                MessageHeaders::EVENT_AGGREGATE_VERSION => 1,
            ],
        )]);
    }

    private function bootstrap(int $failures, ?object $projection = null, array $extensionObjects = [], array $services = [], array $classes = []): FlowTestSupport
    {
        $projection ??= new #[Projection('reservations'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)] class () {
            #[EventHandler('order.placed')]
            public function whenPlaced(array $event, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('reserve', $event['orderId']);
            }
        };
        $handler = new class ($failures) {
            private int $attempts = 0;

            public function __construct(private readonly int $failures)
            {
            }

            #[CommandHandler('reserve')]
            public function reserve(string $orderId, #[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $connectionFactory->createContext()->getDbalConnection()->insert(CommandSentByProjectionTest::TABLE, ['order_id' => $orderId]);
                if (++$this->attempts <= $this->failures) {
                    throw new RuntimeException('the reservation failed');
                }
            }

            #[QueryHandler('attempts')]
            public function attempts(): int
            {
                return $this->attempts;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$projection::class, $handler::class, ...$classes],
            containerOrAvailableServices: [$projection, $handler, DbalConnectionFactory::class => $this->connectionForTenantA(), ...$services],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
        );
    }
}
