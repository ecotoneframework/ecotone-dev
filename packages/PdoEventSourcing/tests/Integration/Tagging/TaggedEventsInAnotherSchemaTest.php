<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration\Tagging;

use Closure;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Console\ConsoleCommandResultSet;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\EventSourcing\DecisionModelConcurrencyException;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\TestWith;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;
use Throwable;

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
final class TaggedEventsInAnotherSchemaTest extends EventSourcingMessagingTestCase
{
    private const STREAM = 'ecotone_event_stream';

    protected function setUp(): void
    {
        parent::setUp();
        if (! self::getConnectionFactory()->createContext()->getDbalConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Only PostgreSQL has several schemas in one database.');
        }

        $this->executeOnApplicationSchema('DROP SCHEMA IF EXISTS ticket_office CASCADE');
        $this->executeOnApplicationSchema('CREATE SCHEMA ticket_office');
    }

    protected function tearDown(): void
    {
        if (self::getConnectionFactory()->createContext()->getDbalConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->executeOnApplicationSchema('DROP SCHEMA IF EXISTS ticket_office CASCADE');
            $this->executeOnApplicationSchema('DROP TABLE IF EXISTS legacy_orders');
        }
        parent::tearDown();
    }

    public function test_a_tagged_event_is_appended_and_loaded_by_criteria(): void
    {
        $eventStore = $this->bootstrap()->getGateway(EventStore::class);

        $eventStore->appendTo(self::STREAM, [new SeatReservedInAnotherSchema('concert-1', 'A1'), new SeatReservedInAnotherSchema('concert-2', 'B1')]);

        self::assertSame(['A1'], $this->seatsIn($eventStore->loadByCriteria(EventCriteria::tag('concert', 'concert-1'))->events));
        self::assertSame(['A1', 'B1'], $this->seatsIn($eventStore->load(self::STREAM)));
    }

    public function test_an_append_guarded_by_an_outdated_condition_is_refused_and_stores_nothing(): void
    {
        $eventStore = $this->bootstrap()->getGateway(EventStore::class);
        $criteria = EventCriteria::tag('concert', 'concert-1');
        $condition = $eventStore->loadByCriteria($criteria)->appendCondition;
        $eventStore->appendTo(self::STREAM, [new SeatReservedInAnotherSchema('concert-1', 'A1')], $condition);

        $refusal = $this->conflictOf(fn () => $eventStore->appendTo(self::STREAM, [new SeatReservedInAnotherSchema('concert-1', 'A2')], $condition));

        self::assertStringContainsString('concert:concert-1', $refusal->getMessage());
        self::assertSame(['A1'], $this->seatsIn($eventStore->load(self::STREAM)));
    }

    public function test_a_decision_model_reads_the_earlier_events_and_guards_the_append(): void
    {
        $handler = new class () {
            public array $seen = [];
            public ?Closure $whileDeciding = null;

            #[CommandHandler('seat.reserve')]
            public function reserve(ReserveSeatInAnotherSchema $command, ReservedSeatsInAnotherSchema $reserved): array
            {
                $this->seen[] = $reserved->seats;
                $this->whileDeciding?->__invoke();

                return [new SeatReservedInAnotherSchema($command->concertId, $command->seat)];
            }
        };
        $ecotone = $this->bootstrap([$handler]);
        $eventStore = $ecotone->getGateway(EventStore::class);

        $ecotone->sendCommandWithRouting('seat.reserve', new ReserveSeatInAnotherSchema('concert-1', 'A1'));
        $ecotone->sendCommandWithRouting('seat.reserve', new ReserveSeatInAnotherSchema('concert-1', 'A2'));
        $handler->whileDeciding = fn () => $eventStore->appendTo(self::STREAM, [new SeatReservedInAnotherSchema('concert-1', 'meanwhile')]);
        $this->conflictOf(fn () => $ecotone->sendCommandWithRouting('seat.reserve', new ReserveSeatInAnotherSchema('concert-1', 'A3')));

        self::assertSame([[], ['A1'], ['A1', 'A2']], array_slice($handler->seen, 0, 3));
        self::assertNotContains('A3', $this->seatsIn($eventStore->load(self::STREAM)));
    }

    public function test_the_backfill_command_tags_events_stored_before_tags_were_enabled_once(): void
    {
        $this->bootstrap(withTags: false)->getGateway(EventStore::class)->appendTo(self::STREAM, [new SeatReservedInAnotherSchema('concert-1', 'A1'), new SeatReservedInAnotherSchema('concert-1', 'A2')]);
        $ecotone = $this->bootstrap();
        $eventStore = $ecotone->getGateway(EventStore::class);
        $criteria = EventCriteria::tag('concert', 'concert-1');
        self::assertSame([], $eventStore->loadByCriteria($criteria)->events);

        self::assertContains(['Events tagged', '2'], $this->backfillTags($ecotone)->rows);
        $versionAfterTheFirstRun = $eventStore->loadByCriteria($criteria)->appendCondition->expectedTagVersions();
        $this->backfillTags($ecotone);

        self::assertSame(['A1', 'A2'], $this->seatsIn($eventStore->loadByCriteria($criteria)->events));
        self::assertSame($versionAfterTheFirstRun, $eventStore->loadByCriteria($criteria)->appendCondition->expectedTagVersions());
    }

    public function test_deleting_the_stream_removes_its_events_from_a_load_by_criteria(): void
    {
        $eventStore = $this->bootstrap()->getGateway(EventStore::class);
        $eventStore->appendTo(self::STREAM, [new SeatReservedInAnotherSchema('concert-1', 'A1')]);
        self::assertTrue($eventStore->hasStream(self::STREAM));

        $eventStore->delete(self::STREAM);

        self::assertFalse($eventStore->hasStream(self::STREAM));
        self::assertSame([], $eventStore->loadByCriteria(EventCriteria::tag('concert', 'concert-1'))->events);
    }

    public function test_verifying_a_legacy_stream_of_another_schema_reports_its_constraints_with_a_statement_that_removes_them(): void
    {
        $ecotone = $this->bootstrap();
        $this->createLegacyStream('ticket_office.legacy_orders');

        $problem = $this->verifyLegacyStream($ecotone, 'ticket_office.legacy_orders');
        self::assertStringContainsString("Table 'ticket_office.legacy_orders' still enforces NOT NULL on aggregate columns", $problem);
        self::assertStringContainsString('ALTER TABLE "ticket_office"."legacy_orders" DROP CONSTRAINT', $problem);
        $this->executeOnApplicationSchema(explode("Fix:\n", $problem)[1]);

        self::assertStringContainsString('Schema is consistent', $this->verifyLegacyStream($ecotone, 'ticket_office.legacy_orders'));
    }

    public function test_verifying_a_legacy_stream_without_a_schema_ignores_a_table_of_that_name_in_another_schema(): void
    {
        $ecotone = $this->bootstrap();
        $this->createLegacyStream('ticket_office.legacy_orders');
        $this->executeOnApplicationSchema('CREATE TABLE legacy_orders (no BIGSERIAL PRIMARY KEY)');

        self::assertStringContainsString('Schema is consistent', $this->verifyLegacyStream($ecotone, 'legacy_orders'));
    }

    #[TestWith(['unknown_orders'])]
    #[TestWith(['ticket_office.unknown_orders'])]
    #[TestWith(['unknown_schema.unknown_orders'])]
    #[TestWith(['legacy_orders'])]
    public function test_verifying_a_legacy_stream_that_its_name_does_not_lead_to_reports_it_as_missing(string $tableName): void
    {
        $ecotone = $this->bootstrap();
        $this->createLegacyStream('ticket_office.legacy_orders');

        $problem = $this->verifyLegacyStream($ecotone, $tableName);

        self::assertStringStartsWith("Table '{$tableName}' does not exist.", $problem);
        self::assertStringContainsString('on PostgreSQL write schema.table when the table is not in the search path', $problem);
    }

    public function test_an_append_refused_by_the_constraints_of_a_legacy_table_works_after_running_the_printed_statement(): void
    {
        $this->createLegacyStream('ticket_office.ecotone_orders');
        $eventStore = $this->bootstrap()->getGateway(EventStore::class);
        $append = fn () => $eventStore->appendTo(self::STREAM, [new SeatReservedInAnotherSchema('concert-1', 'A1')]);

        $refusal = $this->refusalOf($append);
        self::assertSame(DbalEventSourcingErrorCode::LegacyAggregateConstraintRejectedEvent->value, $refusal->getCode());
        self::assertStringContainsString('ALTER TABLE "ticket_office"."ecotone_orders" DROP CONSTRAINT', $refusal->getMessage());
        $this->executeOnApplicationSchema(explode("\n\n", explode("Fix:\n", $refusal->getMessage())[1])[0]);
        $append();

        self::assertSame(['A1'], $this->seatsIn($eventStore->loadByCriteria(EventCriteria::tag('concert', 'concert-1'))->events));
    }

    private function bootstrap(array $handlers = [], bool $withTags = true): FlowTestSupport
    {
        $converters = new class () {
            #[Converter]
            public function toArray(SeatReservedInAnotherSchema $event): array
            {
                return ['concertId' => $event->concertId, 'seat' => $event->seat];
            }

            #[Converter]
            public function toEvent(array $event): SeatReservedInAnotherSchema
            {
                return new SeatReservedInAnotherSchema($event['concertId'], $event['seat']);
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$converters::class, SeatReservedInAnotherSchema::class, ...($withTags ? [ReservedSeatsInAnotherSchema::class] : []), ...array_map(static fn (object $handler): string => $handler::class, $handlers)],
            containerOrAvailableServices: [$converters, DbalConnectionFactory::class => self::getConnectionFactory(), ...$handlers],
            extensionObjects: [
                EventSourcingConfiguration::createWithDefaults()->withDefaultEventStreamTableName('ticket_office.ecotone_orders'),
                ...($withTags ? [DynamicConsistencyBoundaryConfiguration::createWithDefaults()] : []),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap(true),
        );
    }

    private function backfillTags(FlowTestSupport $ecotone): ConsoleCommandResultSet
    {
        return $ecotone->resultOfConsoleCommand('ecotone:event-store:backfill-tags');
    }

    private function verifyLegacyStream(FlowTestSupport $ecotone, string $tableName): string
    {
        return implode("\n", array_column($ecotone->resultOfConsoleCommand('ecotone:event-store:verify-schema', ['legacyStream' => [$tableName]])->rows, 0));
    }

    private function createLegacyStream(string $tableName): void
    {
        $this->executeOnApplicationSchema(<<<SQL
            CREATE TABLE {$tableName} (
                no BIGSERIAL PRIMARY KEY,
                event_id UUID NOT NULL UNIQUE,
                event_name VARCHAR(100) NOT NULL,
                payload JSON NOT NULL,
                metadata JSONB NOT NULL,
                created_at TIMESTAMP(6) NOT NULL,
                CONSTRAINT aggregate_version_not_null CHECK ((metadata->>'_aggregate_version') IS NOT NULL),
                CONSTRAINT aggregate_type_not_null CHECK ((metadata->>'_aggregate_type') IS NOT NULL),
                CONSTRAINT aggregate_id_not_null CHECK ((metadata->>'_aggregate_id') IS NOT NULL)
            )
            SQL);
    }

    private function conflictOf(Closure $action): DecisionModelConcurrencyException
    {
        try {
            $action();
        } catch (DecisionModelConcurrencyException $exception) {
            return $exception;
        }

        self::fail('Expected a refusal');
    }

    private function refusalOf(Closure $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $exception) {
            return $exception;
        }

        self::fail('Expected a refusal');
    }

    private function seatsIn(iterable $events): array
    {
        return array_map(static fn (Event $event): string => $event->getPayload()->seat, [...$events]);
    }

    private function executeOnApplicationSchema(string $sql): void
    {
        self::getConnectionFactory()->createContext()->getDbalConnection()->executeStatement($sql);
    }
}

final readonly class ReserveSeatInAnotherSchema
{
    public function __construct(#[EventTag('concert')] public string $concertId, public string $seat)
    {
    }
}

final readonly class SeatReservedInAnotherSchema
{
    public function __construct(#[EventTag('concert')] public string $concertId, public string $seat)
    {
    }
}

#[DecisionModel]
final class ReservedSeatsInAnotherSchema
{
    public array $seats = [];

    #[Apply]
    public function reserved(SeatReservedInAnotherSchema $event): void
    {
        $this->seats[] = $event->seat;
    }
}
