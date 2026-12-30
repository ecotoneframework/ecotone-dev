<?php

declare(strict_types=1);

namespace Test\Ecotone\Projecting;

use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionDelete;
use Ecotone\Api\Projecting\ProjectionInitialization;
use Ecotone\Api\Projecting\ProjectionReset;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class PollingProjectionWithoutLicenceTest extends TestCase
{
    public function test_polling_projection_projects_the_events_of_its_stream_when_its_endpoint_is_run(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->withEventStream('tickets', [
            Event::createWithType('ticket.registered', ['ticketId' => '1']),
            Event::createWithType('ticket.registered', ['ticketId' => '2']),
        ]);

        self::assertSame([], $ecotone->sendQueryWithRouting('ticketList.all'));

        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_projects_only_the_events_appended_since_its_last_run(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->withEventStream('tickets', [Event::createWithType('ticket.registered', ['ticketId' => '1'])]);
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $ecotone->withEventStream('tickets', [Event::createWithType('ticket.registered', ['ticketId' => '2'])]);
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_is_initialized_from_the_console(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();

        $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'ticket_list']);

        self::assertSame(1, $ecotone->sendQueryWithRouting('ticketList.initializations'));
    }

    public function test_polling_projection_is_backfilled_from_the_console(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->withEventStream('tickets', [
            Event::createWithType('ticket.registered', ['ticketId' => '1']),
            Event::createWithType('ticket.registered', ['ticketId' => '2']),
        ]);

        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'ticket_list']);

        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_is_rebuilt_from_the_console(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->withEventStream('tickets', [
            Event::createWithType('ticket.registered', ['ticketId' => '1']),
            Event::createWithType('ticket.registered', ['ticketId' => '2']),
        ]);
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'ticket_list']);

        self::assertSame(1, $ecotone->sendQueryWithRouting('ticketList.resets'));
        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_is_deleted_from_the_console(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->withEventStream('tickets', [Event::createWithType('ticket.registered', ['ticketId' => '1'])]);
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $ecotone->runConsoleCommand('ecotone:projection:delete', ['name' => 'ticket_list']);

        self::assertSame(1, $ecotone->sendQueryWithRouting('ticketList.deletions'));
        self::assertSame([], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    #[DataProvider('withoutAndWithALicence')]
    public function test_polling_projection_that_is_partitioned_is_refused(?string $licenceKey): void
    {
        $projection = new #[Projection('ticket_list'), Polling('ticket_list_poller'), FromStream('tickets'), Partitioned] class () {
            #[EventHandler('ticket.registered')]
            public function whenRegistered(array $event): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("Projection 'ticket_list' cannot use both #[Polling] and #[Partitioned] attributes. Polling projections cannot be partitioned.");

        EcotoneLite::bootstrapFlowTesting([$projection::class], [$projection], enabledModules: [], licenceKey: $licenceKey);
    }

    public static function withoutAndWithALicence(): iterable
    {
        yield 'without a licence' => [null];
        yield 'with a licence' => [LicenceTesting::VALID_LICENCE];
    }

    private function bootstrapWithPollingProjection(): FlowTestSupport
    {
        $projection = new #[Projection('ticket_list'), Polling('ticket_list_poller'), FromStream('tickets')] class () {
            private array $tickets = [];
            private int $initializations = 0;
            private int $resets = 0;
            private int $deletions = 0;

            #[EventHandler('ticket.registered')]
            public function whenRegistered(array $event): void
            {
                $this->tickets[] = $event['ticketId'];
            }

            #[ProjectionInitialization]
            public function initialize(): void
            {
                $this->initializations++;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->resets++;
                $this->tickets = [];
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->deletions++;
                $this->tickets = [];
            }

            #[QueryHandler('ticketList.all')]
            public function all(): array
            {
                return $this->tickets;
            }

            #[QueryHandler('ticketList.initializations')]
            public function initializations(): int
            {
                return $this->initializations;
            }

            #[QueryHandler('ticketList.resets')]
            public function resets(): int
            {
                return $this->resets;
            }

            #[QueryHandler('ticketList.deletions')]
            public function deletions(): int
            {
                return $this->deletions;
            }
        };

        return EcotoneLite::bootstrapFlowTesting([$projection::class], [$projection], enabledModules: []);
    }
}
