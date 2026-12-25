<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ErrorCode\ProjectingErrorCode;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionBackfill;
use Ecotone\Api\Projecting\ProjectionDelete;
use Ecotone\Api\Projecting\ProjectionInitialization;
use Ecotone\Api\Projecting\ProjectionReset;
use Ecotone\Test\LicenceTesting;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Command\RegisterTicket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Event\TicketWasRegistered;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Ticket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\TicketEventConverter;

abstract class AbstractTicketProjection
{
    public function __construct(protected Connection $connection)
    {
    }

    abstract protected function tableName(): string;

    #[EventHandler]
    public function addTicket(TicketWasRegistered $event): void
    {
        $this->connection->executeStatement(
            "INSERT INTO {$this->tableName()} VALUES (?,?)",
            [$event->getTicketId(), $event->getTicketType()]
        );
    }

    #[ProjectionInitialization]
    public function initialization(): void
    {
        $this->connection->executeStatement(
            "CREATE TABLE IF NOT EXISTS {$this->tableName()} (ticket_id VARCHAR(36) PRIMARY KEY, ticket_type VARCHAR(25))"
        );
    }

    #[ProjectionDelete]
    public function delete(): void
    {
        $this->connection->executeStatement("DROP TABLE IF EXISTS {$this->tableName()}");
    }

    #[ProjectionReset]
    public function reset(): void
    {
        $this->connection->executeStatement("DELETE FROM {$this->tableName()}");
    }

    public function getTickets(): array
    {
        return $this->connection->executeQuery("SELECT * FROM {$this->tableName()} ORDER BY ticket_id ASC")->fetchAllAssociative();
    }
}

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
final class BackfillProjectionTest extends ProjectingTestCase
{
    public function test_throws_exception_when_backfill_batch_size_is_less_than_one(): void
    {
        $this->expectExceptionCode(ProjectingErrorCode::BackfillPartitionBatchSizeTooSmall->value);
        $this->expectExceptionMessage('Backfill partition batch size must be at least 1');

        $connection = $this->getConnection();
        $projection = new #[ Projection('batch0_projection'), Partitioned, ProjectionBackfill(backfillPartitionBatchSize: 0), FromAggregateStream(Ticket::class) ] class ($connection) extends AbstractTicketProjection {
            protected function tableName(): string
            {
                return 'batch0_tickets';
            }
        };

        $this->bootstrapEcotone([$projection::class], [$projection], true);
    }

    public function test_partitioned_projection_async_backfill_with_batch_of_2_processes_5_partitions_in_3_runs(): void
    {
        $connection = $this->getConnection();
        $projection = new #[ Projection('batch2_async_projection'), Partitioned, ProjectionBackfill(backfillPartitionBatchSize: 2, asyncChannelName: 'backfill_channel'), FromAggregateStream(Ticket::class) ] class ($connection) extends AbstractTicketProjection {
            #[QueryHandler('getBackfillTickets')]
            public function query(): array
            {
                return $this->getTickets();
            }

            protected function tableName(): string
            {
                return 'batch2_tickets';
            }
        };

        $ecotone = $this->bootstrapEcotone(
            [$projection::class],
            [$projection],
            [SimpleMessageChannelBuilder::createQueueChannel('backfill_channel')],
            TestConfiguration::createWithDefaults()
                ->withSpyOnChannel('backfill_channel')
                ->withTimeAt(new DateTimeImmutable('2026-03-01 12:00:00'))
        );

        $this->createPartitions($ecotone, 5);

        $ecotone->deleteProjection('batch2_async_projection')
            ->initializeProjection('batch2_async_projection');

        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'batch2_async_projection']);

        $messages = $ecotone->popRecordedMessagePayloadsFrom('backfill_channel');
        self::assertCount(3, $messages);

        $ecotone->run('backfill_channel', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('backfill_channel', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        self::assertCount(4, $ecotone->sendQueryWithRouting('getBackfillTickets'));

        $ecotone->run('backfill_channel', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        self::assertCount(5, $ecotone->sendQueryWithRouting('getBackfillTickets'));
    }

    public function test_partitioned_projection_async_backfill_with_batch_of_5_completes_in_single_run(): void
    {
        $connection = $this->getConnection();
        $projection = new #[ Projection('batch5_async_projection'), Partitioned, ProjectionBackfill(backfillPartitionBatchSize: 5, asyncChannelName: 'backfill_channel'), FromAggregateStream(Ticket::class) ] class ($connection) extends AbstractTicketProjection {
            #[QueryHandler('getBackfillTickets5')]
            public function query(): array
            {
                return $this->getTickets();
            }

            protected function tableName(): string
            {
                return 'batch5_tickets';
            }
        };

        $ecotone = $this->bootstrapEcotone(
            [$projection::class],
            [$projection],
            [SimpleMessageChannelBuilder::createQueueChannel('backfill_channel')],
            TestConfiguration::createWithDefaults()->withSpyOnChannel('backfill_channel')
        );

        $this->createPartitions($ecotone, 5);

        $ecotone->deleteProjection('batch5_async_projection')
            ->initializeProjection('batch5_async_projection');

        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'batch5_async_projection']);

        $messages = $ecotone->popRecordedMessagePayloadsFrom('backfill_channel');
        self::assertCount(1, $messages);

        $ecotone->run('backfill_channel', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        self::assertCount(5, $ecotone->sendQueryWithRouting('getBackfillTickets5'));
    }

    public function test_partitioned_projection_sync_backfill_processes_all_partitions_immediately(): void
    {
        $connection = $this->getConnection();
        $projection = new #[ Projection('sync_partitioned_projection'), Partitioned, ProjectionBackfill(backfillPartitionBatchSize: 2), FromAggregateStream(Ticket::class) ] class ($connection) extends AbstractTicketProjection {
            #[QueryHandler('getSyncBackfillTickets')]
            public function query(): array
            {
                return $this->getTickets();
            }

            protected function tableName(): string
            {
                return 'sync_partitioned_tickets';
            }
        };

        $ecotone = $this->bootstrapEcotone([$projection::class], [$projection], true);

        $ecotone->deleteProjection('sync_partitioned_projection')
            ->initializeProjection('sync_partitioned_projection');

        $this->createPartitions($ecotone, 5);

        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'sync_partitioned_projection']);

        self::assertCount(5, $ecotone->sendQueryWithRouting('getSyncBackfillTickets'));
    }

    public function test_global_projection_async_backfill_processes_all_events_after_running_channel(): void
    {
        $connection = $this->getConnection();
        $projection = new #[ Projection('global_async_projection'), ProjectionBackfill(asyncChannelName: 'backfill_global_channel'), FromAggregateStream(Ticket::class) ] class ($connection) extends AbstractTicketProjection {
            #[QueryHandler('getGlobalAsyncTickets')]
            public function query(): array
            {
                return $this->getTickets();
            }

            protected function tableName(): string
            {
                return 'global_async_tickets';
            }
        };

        $ecotone = $this->bootstrapEcotone(
            [$projection::class],
            [$projection],
            [SimpleMessageChannelBuilder::createQueueChannel('backfill_global_channel')],
            TestConfiguration::createWithDefaults()->withSpyOnChannel('backfill_global_channel')
        );

        $this->createTickets($ecotone, 3);

        $ecotone->deleteProjection('global_async_projection')
            ->initializeProjection('global_async_projection');

        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'global_async_projection']);

        self::assertCount(0, $ecotone->sendQueryWithRouting('getGlobalAsyncTickets'));

        $messages = $ecotone->popRecordedMessagePayloadsFrom('backfill_global_channel');
        self::assertCount(1, $messages);

        $ecotone->run('backfill_global_channel', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        self::assertCount(3, $ecotone->sendQueryWithRouting('getGlobalAsyncTickets'));
    }

    public function test_global_projection_sync_backfill_processes_all_events_immediately(): void
    {
        $connection = $this->getConnection();
        $projection = new #[ Projection('global_sync_projection'), ProjectionBackfill(), FromAggregateStream(Ticket::class) ] class ($connection) extends AbstractTicketProjection {
            #[QueryHandler('getGlobalSyncTickets')]
            public function query(): array
            {
                return $this->getTickets();
            }

            protected function tableName(): string
            {
                return 'global_sync_tickets';
            }
        };

        $ecotone = $this->bootstrapEcotone([$projection::class], [$projection], true);

        $ecotone->deleteProjection('global_sync_projection')
            ->initializeProjection('global_sync_projection');

        $this->createTickets($ecotone, 3);

        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'global_sync_projection']);

        self::assertCount(3, $ecotone->sendQueryWithRouting('getGlobalSyncTickets'));
    }

    private function createPartitions(FlowTestSupport $ecotone, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $ecotone->sendCommand(new RegisterTicket((string)$i, "User{$i}", "type{$i}"));
        }
    }

    private function createTickets(FlowTestSupport $ecotone, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $ecotone->sendCommand(new RegisterTicket((string)$i, "User{$i}", 'alert'));
        }
    }

    private function bootstrapEcotone(array $classesToResolve, array $services, bool|array $channels, ?TestConfiguration $testConfiguration = null): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: [...$classesToResolve, Ticket::class, TicketEventConverter::class],
            containerOrAvailableServices: [...$services, new TicketEventConverter(), self::getConnectionFactory()],
            extensionObjects: array_merge(is_array($channels) ? $channels : [], [DbalConfiguration::createForTesting()]),
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE, ],
            testConfiguration: $testConfiguration,
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
