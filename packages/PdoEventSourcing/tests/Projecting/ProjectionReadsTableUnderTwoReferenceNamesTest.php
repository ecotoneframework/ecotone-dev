<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Result;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Dbal\DbalConnection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionReset;
use Ecotone\Test\LicenceTesting;
use Interop\Queue\ConnectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;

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
final class ProjectionReadsTableUnderTwoReferenceNamesTest extends ProjectingTestCase
{
    private const DEFAULT_STREAM = EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME;
    private const STREAM_UNDER_SECOND_NAME = 'parcel_stream';
    private const STARTED_AT = 1_700_000_000;

    private ?DbalConnectionFactory $defaultDatabaseUnderSecondName = null;

    protected function tearDown(): void
    {
        $this->defaultDatabaseUnderSecondName?->createContext()->getDbalConnection()->close();
        parent::tearDown();
    }

    public static function runs(): iterable
    {
        yield 'trigger' => ['trigger'];
        yield 'backfill' => ['backfill'];
        yield 'rebuild' => ['rebuild'];
    }

    #[DataProvider('runs')]
    public function test_a_table_read_under_two_reference_names_of_one_database_is_read_once(string $run): void
    {
        $projection = $this->projectionOverBothNames();
        $ecotone = $this->bootstrap($projection, $this->defaultDatabaseUnderSecondName());
        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, type: 'parcel', parcelId: 'parcel-1');
        $this->append(ecotone: $ecotone, stream: self::STREAM_UNDER_SECOND_NAME, type: 'letter', parcelId: 'letter-2');

        $this->execute($ecotone, $run);
        self::assertSame(['parcel-1', 'letter-2'], $projection->handled);

        $this->append(ecotone: $ecotone, stream: self::STREAM_UNDER_SECOND_NAME, type: 'letter', parcelId: 'letter-3');
        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, type: 'parcel', parcelId: 'parcel-4');
        $ecotone->triggerProjection('parcels')->triggerProjection('parcels');

        self::assertSame(['parcel-1', 'letter-2', 'letter-3', 'parcel-4'], $projection->handled);
    }

    public function test_an_empty_table_read_under_two_reference_names_is_read_once_when_events_arrive(): void
    {
        $projection = $this->projectionOverBothNames();
        $ecotone = $this->bootstrap($projection, $this->defaultDatabaseUnderSecondName());

        $ecotone->triggerProjection('parcels');
        self::assertSame([], $projection->handled);

        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, type: 'parcel', parcelId: 'parcel-1');
        $ecotone->triggerProjection('parcels')->triggerProjection('parcels');

        self::assertSame(['parcel-1'], $projection->handled);
    }

    public function test_an_event_committed_between_the_comparison_and_the_read_of_an_empty_table_is_handled_once(): void
    {
        $projection = $this->projectionOverBothNames();
        $connection = DriverManager::getConnection(
            [...$this->connectionLeavingWritersFree()->getParams(), 'wrapperClass' => ConnectionCommittingAfterFirstReadOfTableUnderTwoReferenceNamesTest::class],
        );
        $ecotone = $this->bootstrap($projection, DbalConnection::create($connection));
        $connection->afterFirstReadOf(self::STREAM_UNDER_SECOND_NAME, fn () => $this->append(ecotone: $ecotone, stream: self::STREAM_UNDER_SECOND_NAME, type: 'parcel', parcelId: 'parcel-1'));

        $ecotone->triggerProjection('parcels')->triggerProjection('parcels');

        self::assertSame(['parcel-1'], $projection->handled);
    }

    public function test_tables_with_one_name_are_both_read_when_one_of_them_is_empty_at_first(): void
    {
        $projection = $this->projectionOverBothNames();
        $ecotone = $this->bootstrap($projection, $this->connectionForTenantB());
        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, type: 'parcel', parcelId: 'parcel-1');
        $ecotone->triggerProjection('parcels');

        $this->append(ecotone: $ecotone, stream: self::STREAM_UNDER_SECOND_NAME, type: 'letter', parcelId: 'letter-1');
        $ecotone->triggerProjection('parcels')->triggerProjection('parcels');

        self::assertSame(['parcel-1', 'letter-1'], $projection->handled);
    }

    public function test_the_first_event_projected_inside_the_open_transaction_of_the_second_name_is_handled_once(): void
    {
        $projection = $this->projectionOverBothNames();
        $ecotone = $this->bootstrap($projection, $this->defaultDatabaseUnderSecondName());
        $connection = $this->connectionLeavingWritersFree();

        $connection->beginTransaction();
        $this->append(ecotone: $ecotone, stream: self::STREAM_UNDER_SECOND_NAME, type: 'letter', parcelId: 'letter-1');
        $ecotone->triggerProjection('parcels');
        self::assertSame(['letter-1'], $projection->handled);
        $connection->commit();
        $ecotone->triggerProjection('parcels')->triggerProjection('parcels');

        self::assertSame(['letter-1'], $projection->handled);
    }

    public static function projectionsOverBothNames(): iterable
    {
        yield 'both names read every event' => [false, 'commit second first'];
        yield 'both names read every event, default name commits first' => [false, 'commit default first'];
        yield 'each name reads one type' => [true, 'commit second first'];
        yield 'each name reads one type, default name commits first' => [true, 'commit default first'];
    }

    #[DataProvider('projectionsOverBothNames')]
    public function test_events_projected_inside_open_transactions_after_the_first_committed_event_are_handled_once(bool $oneTypeOfEachName, string $order): void
    {
        $projection = $oneTypeOfEachName ? $this->projectionOverOneTypeOfEachName() : $this->projectionOverBothNames();
        $ecotone = $this->bootstrap($projection, $this->defaultDatabaseUnderSecondName());
        $secondConnection = $this->connectionLeavingWritersFree();
        $defaultConnection = $this->connectionForTenantA()->createContext()->getDbalConnection();
        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, type: 'parcel', parcelId: 'parcel-1');
        $ecotone->triggerProjection('parcels');
        self::assertSame(['parcel-1'], $projection->handled);

        $secondConnection->beginTransaction();
        $this->append(ecotone: $ecotone, stream: self::STREAM_UNDER_SECOND_NAME, type: 'parcel', parcelId: 'parcel-2');
        $ecotone->triggerProjection('parcels');
        $secondConnection->commit();
        $ecotone->triggerProjection('parcels');
        self::assertSame(['parcel-1', 'parcel-2'], $projection->handled);

        $defaultConnection->beginTransaction();
        $secondConnection->beginTransaction();
        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, type: 'parcel', parcelId: 'parcel-3');
        $this->append(ecotone: $ecotone, stream: self::STREAM_UNDER_SECOND_NAME, type: 'letter', parcelId: 'letter-4');
        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, type: 'letter', parcelId: 'letter-5');
        $ecotone->triggerProjection('parcels');
        foreach ($order === 'commit second first' ? [$secondConnection, $defaultConnection] : [$defaultConnection, $secondConnection] as $connection) {
            $connection->commit();
            $ecotone->triggerProjection('parcels');
        }
        $this->append(ecotone: $ecotone, stream: self::STREAM_UNDER_SECOND_NAME, type: 'letter', parcelId: 'letter-6');
        $ecotone->triggerProjection('parcels')->triggerProjection('parcels');

        self::assertEqualsCanonicalizing(['parcel-1', 'parcel-2', 'parcel-3', 'letter-4', 'letter-5', 'letter-6'], $projection->handled);
    }

    public function test_a_copy_of_a_table_that_starts_with_the_same_event_is_taken_for_the_same_table(): void
    {
        $projection = $this->projectionOverBothNames();
        $ecotone = $this->bootstrap($projection, $this->connectionForTenantB());
        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, type: 'parcel', parcelId: 'parcel-1', messageId: '01941b1c-0000-7000-8000-000000000001');
        $this->append(ecotone: $ecotone, stream: self::STREAM_UNDER_SECOND_NAME, type: 'parcel', parcelId: 'parcel-1', messageId: '01941b1c-0000-7000-8000-000000000001');
        $this->append(ecotone: $ecotone, stream: self::STREAM_UNDER_SECOND_NAME, type: 'letter', parcelId: 'only-in-the-copy');

        $ecotone->triggerProjection('parcels')->triggerProjection('parcels');

        self::assertSame(['parcel-1'], $projection->handled);
    }

    private function projectionOverBothNames(): object
    {
        return new #[Projection('parcels'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME), FromStream('parcel_stream')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
    }

    private function projectionOverOneTypeOfEachName(): object
    {
        return new #[Projection('parcels'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, 'parcel'), FromStream('parcel_stream', 'letter')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
    }

    private function execute(FlowTestSupport $ecotone, string $run): void
    {
        $run === 'trigger' ? $ecotone->triggerProjection('parcels') : $ecotone->runConsoleCommand("ecotone:projection:{$run}", ['name' => 'parcels']);
    }

    private function append(FlowTestSupport $ecotone, string $stream, string $type, string $parcelId, ?string $messageId = null): void
    {
        $ecotone->getGateway(EventStore::class)->appendTo($stream, [Event::createWithType(
            eventType: 'parcel.sent',
            event: ['parcelId' => $parcelId],
            metadata: [
                MessageHeaders::TIMESTAMP => self::STARTED_AT,
                MessageHeaders::EVENT_AGGREGATE_TYPE => $type,
                MessageHeaders::EVENT_AGGREGATE_ID => $parcelId,
                MessageHeaders::EVENT_AGGREGATE_VERSION => 1,
                ...($messageId === null ? [] : [MessageHeaders::MESSAGE_ID => $messageId]),
            ],
        )]);
    }

    private function connectionLeavingWritersFree(): Connection
    {
        $connection = $this->defaultDatabaseUnderSecondName()->createContext()->getDbalConnection();
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite locks the whole database file, so the state of the projection cannot be written on one connection while the other holds a transaction.');
        }

        return $connection;
    }

    private function defaultDatabaseUnderSecondName(): DbalConnectionFactory
    {
        return $this->defaultDatabaseUnderSecondName ??= new DbalConnectionFactory(getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone');
    }

    private function bootstrap(object $projection, ConnectionFactory $secondConnection): FlowTestSupport
    {
        $stream = new #[Stream('parcel_stream')] class () {
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$projection::class, $stream::class],
            containerOrAvailableServices: [$projection, $stream, DbalConnectionFactory::class => $this->connectionForTenantA(), 'second_connection' => $secondConnection],
            extensionObjects: [EventSourcingConfiguration::createWithDefaults()->withDefaultEventStreamTableName('parcel_stream'), StreamConfiguration::create('parcel_stream')->withConnection('second_connection')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            initialTime: new DateTimeImmutable('@' . (self::STARTED_AT + 60)),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final class ConnectionCommittingAfterFirstReadOfTableUnderTwoReferenceNamesTest extends Connection
{
    private string $table = '';
    private ?Closure $commit = null;

    public function afterFirstReadOf(string $table, Closure $commit): void
    {
        $this->table = $table;
        $this->commit = $commit;
    }

    public function executeQuery(string $sql, array $params = [], array $types = [], ?QueryCacheProfile $qcp = null): Result
    {
        $result = parent::executeQuery(sql: $sql, params: $params, types: $types, qcp: $qcp);
        if ($this->commit !== null && str_contains($sql, $this->table)) {
            $commit = $this->commit;
            $this->commit = null;
            $commit();
        }

        return $result;
    }
}
