<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;

use function sha1;

use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class SimpleStreamCreatedByEcotone1xTest extends EventSourcingMessagingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! self::getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('The simple stream layout of Ecotone 1.x lacks columns on MySQL and MariaDB only.');
        }
        $this->dropStreams();
    }

    protected function tearDown(): void
    {
        if (self::getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->dropStreams();
        }
        parent::tearDown();
    }

    public function test_an_aggregate_on_a_simple_stream_continues_after_the_statements_given_by_the_setup_command(): void
    {
        $this->createSimpleStreamAsEcotone1xDid(LegacyOrderForSimpleStreamTest::LEGACY_STREAM_NAME);
        $this->storeEventAsEcotone1xDid(LegacyOrderForSimpleStreamTest::LEGACY_STREAM_NAME, 'b6f0b1c2-7a62-4a4f-9a3b-0d7b6f6f0001', ['_aggregate_type' => LegacyOrderForSimpleStreamTest::class, '_aggregate_id' => 'order-1', '_aggregate_version' => 1]);
        $this->storeEventAsEcotone1xDid(LegacyOrderForSimpleStreamTest::LEGACY_STREAM_NAME, 'b6f0b1c2-7a62-4a4f-9a3b-0d7b6f6f0002', []);
        $ecotone = $this->bootstrapWithoutSettingTablesUp([LegacyOrderForSimpleStreamTest::class], LegacyOrderForSimpleStreamTest::LEGACY_STREAM_NAME);

        self::assertContains('event_stream', $this->missingFeatures($ecotone));
        $this->runMissingStatements($ecotone);
        self::assertNotContains('event_stream', $this->missingFeatures($ecotone));

        self::assertSame('placed', $ecotone->sendQueryWithRouting('legacyOrder.getStatus', metadata: ['aggregate.id' => 'order-1']));
        $ecotone->sendCommandWithRouting('legacyOrder.cancel', new CancelLegacyOrderForSimpleStreamTest('order-1'));
        self::assertSame('cancelled', $ecotone->sendQueryWithRouting('legacyOrder.getStatus', metadata: ['aggregate.id' => 'order-1']));
        self::assertCount(3, $ecotone->getGateway(EventStore::class)->load(LegacyOrderForSimpleStreamTest::LEGACY_STREAM_NAME, deserialize: false));
    }

    public function test_a_simple_stream_no_aggregate_is_stored_in_needs_no_statement(): void
    {
        $this->createSimpleStreamAsEcotone1xDid('legacy_notifications');
        $legacyNotifications = new #[Stream('legacy_notifications')] class () {
        };
        $ecotone = $this->bootstrapWithoutSettingTablesUp([$legacyNotifications::class], 'legacy_notifications');

        $ecotone->setupDatabaseTables();

        self::assertNotContains('event_stream', $this->missingFeatures($ecotone));
    }

    private function missingFeatures(FlowTestSupport $ecotone): array
    {
        return array_column($this->runSetupCommand($ecotone, ['missing' => true]), 0);
    }

    private function runMissingStatements(FlowTestSupport $ecotone): void
    {
        foreach ($this->runSetupCommand($ecotone, ['missing' => true, 'sql' => true, 'feature' => ['event_stream']]) as [$statements]) {
            self::getConnection()->getNativeConnection()->exec($statements);
        }
    }

    private function runSetupCommand(FlowTestSupport $ecotone, array $parameters): array
    {
        return $ecotone->resultOfConsoleCommand('ecotone:migration:database:setup', $parameters)->rows;
    }

    private function bootstrapWithoutSettingTablesUp(array $classes, string $streamName): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: $classes,
            containerOrAvailableServices: [$this->legacyOrderConverter(), self::getConnectionFactory()],
            extensionObjects: [StreamConfiguration::createdByEcotone1($streamName)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap(false),
        );
    }

    private function legacyOrderConverter(): object
    {
        return new class () {
            #[Converter]
            public function fromPlaced(LegacyOrderPlacedForSimpleStreamTest $event): array
            {
                return ['orderId' => $event->orderId];
            }

            #[Converter]
            public function toPlaced(array $event): LegacyOrderPlacedForSimpleStreamTest
            {
                return new LegacyOrderPlacedForSimpleStreamTest($event['orderId']);
            }

            #[Converter]
            public function fromCancelled(LegacyOrderCancelledForSimpleStreamTest $event): array
            {
                return ['orderId' => $event->orderId];
            }

            #[Converter]
            public function toCancelled(array $event): LegacyOrderCancelledForSimpleStreamTest
            {
                return new LegacyOrderCancelledForSimpleStreamTest($event['orderId']);
            }
        };
    }

    private function createSimpleStreamAsEcotone1xDid(string $streamName): void
    {
        $json = self::getConnection()->getDatabasePlatform() instanceof MariaDBPlatform ? 'LONGTEXT' : 'JSON';
        self::getConnection()->executeStatement(<<<SQL
            CREATE TABLE `{$this->tableOf($streamName)}` (
                `no` BIGINT(20) NOT NULL AUTO_INCREMENT,
                `event_id` CHAR(36) COLLATE utf8mb4_bin NOT NULL,
                `event_name` VARCHAR(100) COLLATE utf8mb4_bin NOT NULL,
                `payload` {$json} NOT NULL,
                `metadata` {$json} NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                PRIMARY KEY (`no`),
                UNIQUE KEY `ix_query_aggregate` (`event_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
            SQL);
    }

    private function storeEventAsEcotone1xDid(string $streamName, string $eventId, array $metadata): void
    {
        self::getConnection()->insert('`' . $this->tableOf($streamName) . '`', [
            'event_id' => $eventId,
            'event_name' => LegacyOrderPlacedForSimpleStreamTest::class,
            'payload' => '{"orderId":"order-1"}',
            'metadata' => json_encode((object) $metadata),
            'created_at' => '2025-01-01 12:00:00.000000',
        ]);
    }

    private function dropStreams(): void
    {
        foreach ([$this->tableOf(LegacyOrderForSimpleStreamTest::LEGACY_STREAM_NAME), $this->tableOf('legacy_notifications'), 'ecotone_event_stream'] as $tableName) {
            self::getConnection()->executeStatement("DROP TABLE IF EXISTS `{$tableName}`");
        }
    }

    private function tableOf(string $streamName): string
    {
        return '_' . sha1($streamName);
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
#[EventSourcingAggregate]
#[Stream(self::LEGACY_STREAM_NAME)]
final class LegacyOrderForSimpleStreamTest
{
    use WithAggregateVersioning;

    public const LEGACY_STREAM_NAME = 'Test\Ecotone\EventSourcing\Fixture\LegacyStream\LegacyOrder';

    #[Identifier]
    private string $orderId;

    private string $status;

    #[CommandHandler('legacyOrder.cancel')]
    public function cancel(CancelLegacyOrderForSimpleStreamTest $command): array
    {
        return [new LegacyOrderCancelledForSimpleStreamTest($this->orderId)];
    }

    #[QueryHandler('legacyOrder.getStatus')]
    public function getStatus(): string
    {
        return $this->status;
    }

    #[Apply]
    public function applyPlaced(LegacyOrderPlacedForSimpleStreamTest $event): void
    {
        $this->orderId = $event->orderId;
        $this->status = 'placed';
    }

    #[Apply]
    public function applyCancelled(LegacyOrderCancelledForSimpleStreamTest $event): void
    {
        $this->status = 'cancelled';
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final class CancelLegacyOrderForSimpleStreamTest
{
    public function __construct(public string $orderId)
    {
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final class LegacyOrderPlacedForSimpleStreamTest
{
    public function __construct(public string $orderId)
    {
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final class LegacyOrderCancelledForSimpleStreamTest
{
    public function __construct(public string $orderId)
    {
    }
}
