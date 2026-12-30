<?php

declare(strict_types=1);

namespace Test\Ecotone\Projecting;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionBackfill;
use Ecotone\Api\Projecting\ProjectionDelete;
use Ecotone\Api\Projecting\ProjectionDeployment;
use Ecotone\Api\Projecting\ProjectionFlush;
use Ecotone\Api\Projecting\ProjectionInitialization;
use Ecotone\Api\Projecting\ProjectionName;
use Ecotone\Api\Projecting\ProjectionRebuild;
use Ecotone\Api\Projecting\ProjectionReset;
use Ecotone\Api\Projecting\ProjectionState;
use Ecotone\Api\Projecting\Streaming;
use Ecotone\Api\Projecting\StreamSource as StreamSourceAttribute;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Projecting\StreamPage;
use Ecotone\Projecting\StreamSource;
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

    public function test_polling_projection_projects_the_events_of_its_stream_when_its_endpoint_is_run_from_the_console(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->withEventStream('tickets', [Event::createWithType('ticket.registered', ['ticketId' => '1'])]);

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'ticket_list_poller', 'finishWhenNoMessages' => true]);

        self::assertSame(['1'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_run_on_a_stream_with_no_events_projects_nothing(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();

        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame([], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_keeps_its_state_between_runs(): void
    {
        $projection = new #[Projection('ticket_counter'), Polling('ticket_counter_poller'), FromStream('tickets')] class () {
            private int $countedTickets = 0;

            #[EventHandler('ticket.registered')]
            public function whenRegistered(array $event, #[ProjectionState] array $state = []): array
            {
                $state['count'] = ($state['count'] ?? 0) + 1;
                $this->countedTickets = $state['count'];

                return $state;
            }

            #[QueryHandler('ticketCounter.count')]
            public function count(): int
            {
                return $this->countedTickets;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([$projection::class], [$projection], enabledModules: []);
        $ecotone->withEventStream('tickets', [
            Event::createWithType('ticket.registered', ['ticketId' => '1']),
            Event::createWithType('ticket.registered', ['ticketId' => '2']),
        ]);
        $ecotone->run('ticket_counter_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $ecotone->withEventStream('tickets', [Event::createWithType('ticket.registered', ['ticketId' => '3'])]);
        $ecotone->run('ticket_counter_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(3, $ecotone->sendQueryWithRouting('ticketCounter.count'));
    }

    #[DataProvider('pollingProjectionsThatAreNotGlobal')]
    public function test_polling_projection_that_is_not_a_global_one_is_refused(object $projection, string $refusal, ?string $licenceKey): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($refusal);

        EcotoneLite::bootstrapFlowTesting(
            [$projection::class],
            [$projection],
            enabledModules: [],
            licenceKey: $licenceKey,
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('projections')],
        );
    }

    public static function pollingProjectionsThatAreNotGlobal(): iterable
    {
        $combinations = [
            'partitioned' => [
                new #[Projection('ticket_list'), Polling('ticket_list_poller'), FromStream('tickets'), Partitioned] class () {
                    #[EventHandler('ticket.registered')]
                    public function whenRegistered(array $event): void
                    {
                    }
                },
                "Projection 'ticket_list' cannot use both #[Polling] and #[Partitioned] attributes. Polling projections cannot be partitioned. Either remove #[Partitioned] to poll the whole stream as a global projection, or remove #[Polling] and run the partitioned projection synchronously or with #[Asynchronous], which requires Ecotone Enterprise as every #[Partitioned] projection does.",
            ],
            'streaming' => [
                new #[Projection('ticket_list'), Polling('ticket_list_poller'), Streaming('ticket_events')] class () {
                    #[EventHandler('ticket.registered')]
                    public function whenRegistered(array $event): void
                    {
                    }
                },
                "Projection 'ticket_list' cannot use both #[Polling] and #[Streaming] attributes. A projection must be either polling-based or streaming-based, not both. Either remove #[Streaming] to read the projection's streams each time its #[Polling] endpoint is run, or remove #[Polling] to consume the events of the streaming channel, which requires Ecotone Enterprise as every #[Streaming] projection does.",
            ],
            'asynchronous' => [
                new #[Projection('ticket_list'), Polling('ticket_list_poller'), FromStream('tickets'), Asynchronous('projections')] class () {
                    #[EventHandler('ticket.registered')]
                    public function whenRegistered(array $event): void
                    {
                    }
                },
                "Projection 'ticket_list' cannot use both #[Polling] and #[Asynchronous] attributes. A projection must be either polling-based or event-driven (synchronous/asynchronous), not both. Either remove #[Asynchronous] to project each time its #[Polling] endpoint is run, or remove #[Polling] to project when the consumer of its #[Asynchronous] channel handles a published event.",
            ],
        ];
        foreach ($combinations as $combination => [$projection, $refusal]) {
            yield "{$combination}, without a licence" => [$projection, $refusal, null];
            yield "{$combination}, with a licence" => [$projection, $refusal, LicenceTesting::VALID_LICENCE];
        }
    }

    #[DataProvider('pollingProjectionsWithAnEnterpriseFeature')]
    public function test_polling_projection_with_an_enterprise_feature_is_refused_without_a_licence(array $services, string $refusal): void
    {
        $this->expectException(LicensingException::class);
        $this->expectExceptionMessage($refusal);

        EcotoneLite::bootstrapFlowTesting(
            array_map(fn (object $service): string => $service::class, $services),
            $services,
            enabledModules: [],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('backfill')],
        );
    }

    public static function pollingProjectionsWithAnEnterpriseFeature(): iterable
    {
        $enterpriseFeatures = 'Projections with enterprise features (Partitioned, Streaming, ProjectionRebuild, ProjectionDeployment, async backfill) require Ecotone Enterprise licence. See https://docs.ecotone.tech/enterprise for details.';

        yield '#[ProjectionDeployment]' => [
            [new #[Projection('ticket_list'), Polling('ticket_list_poller'), FromStream('tickets'), ProjectionDeployment(manualKickOff: true)] class () {
                #[EventHandler('ticket.registered')]
                public function whenRegistered(array $event): void
                {
                }
            }],
            $enterpriseFeatures,
        ];
        yield '#[ProjectionRebuild]' => [
            [new #[Projection('ticket_list'), Polling('ticket_list_poller'), FromStream('tickets'), ProjectionRebuild] class () {
                #[EventHandler('ticket.registered')]
                public function whenRegistered(array $event): void
                {
                }
            }],
            $enterpriseFeatures,
        ];
        yield 'asynchronous #[ProjectionBackfill]' => [
            [new #[Projection('ticket_list'), Polling('ticket_list_poller'), FromStream('tickets'), ProjectionBackfill(asyncChannelName: 'backfill')] class () {
                #[EventHandler('ticket.registered')]
                public function whenRegistered(array $event): void
                {
                }
            }],
            $enterpriseFeatures,
        ];
        $projectionRequiringItsName = new #[Projection('ticket_list'), Polling('ticket_list_poller'), FromStream('tickets')] class () {
            #[EventHandler('ticket.registered')]
            public function whenRegistered(array $event, #[ProjectionName] string $projectionName): void
            {
            }
        };
        yield 'required #[ProjectionName]' => [
            [$projectionRequiringItsName],
            '#[ProjectionName] on $projectionName of ' . $projectionRequiringItsName::class . "::whenRegistered requires the projection name, which is passed to a projection handler only under an Ecotone Enterprise licence, and this application runs without one: a parameter that is neither nullable nor defaulted would fail on every call. Either declare it as ?string \$projectionName = null to receive null without a licence, remove #[ProjectionName] if the handler does not need the name (the projection declares it in #[Projection('ticket_list')]), or obtain an Enterprise licence (see https://docs.ecotone.tech/enterprise) and pass it as the licenceKey of your framework's Ecotone configuration or of EcotoneLite::bootstrap().",
        ];
        yield '#[ProjectionState] in #[ProjectionFlush]' => [
            [new #[Projection('ticket_list'), Polling('ticket_list_poller'), FromStream('tickets')] class () {
                #[EventHandler('ticket.registered')]
                public function whenRegistered(array $event): array
                {
                    return $event;
                }

                #[ProjectionFlush]
                public function flush(#[ProjectionState] array $state = []): void
                {
                }
            }],
            'Using #[ProjectionState] in #[ProjectionFlush] methods requires Ecotone Enterprise licence. See https://docs.ecotone.tech/enterprise for details.',
        ];
        yield 'custom #[StreamSource]' => [
            [
                new #[Projection('ticket_list'), Polling('ticket_list_poller'), FromStream('tickets')] class () {
                    #[EventHandler('ticket.registered')]
                    public function whenRegistered(array $event): void
                    {
                    }
                },
                new #[StreamSourceAttribute] class () implements StreamSource {
                    public function canHandle(string $projectionName): bool
                    {
                        return true;
                    }

                    public function load(string $projectionName, ?string $lastPosition, int $count, ?string $partitionKey = null): StreamPage
                    {
                        return new StreamPage([], '0');
                    }
                },
            ],
            'Custom #[StreamSource] implementations require Ecotone Enterprise licence. See https://docs.ecotone.tech/enterprise for details.',
        ];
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
