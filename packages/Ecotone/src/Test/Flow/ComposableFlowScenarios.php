<?php

declare(strict_types=1);

namespace Ecotone\Test\Flow;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Composable\ApplicationCommands;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\Composable\ExposedCommandHandler;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Tracing\SpanAttribute;
use Ecotone\Api\Tracing\SpanKind;
use Ecotone\Composable\ComposableUnitBoot;
use Ecotone\Test\LicenceTesting;

/**
 * licence Apache-2.0
 */
final class ComposableFlowScenarios
{
    /**
     * @return list<FlowScenario>
     */
    public static function all(): array
    {
        return [
            self::commandOfTheApplicationSentToTheUnitThatHandlesIt(),
            self::eventOfTheApplicationDeliveredToTheUnitSubscribedToIt(),
            self::orchestratorOfTheApplicationSendingToAUnitHandlerAndNamingTheWayBack(),
            self::resultOfAUnitArrivingOnTheQueueOfTheApplication(),
            self::commandOfAUnitSentToTheApplicationThatExposedIt(),
            self::commandOfAUnitArrivingAtAnExposedSynchronousHandler(),
            self::partitionedProjectionOfAUnitTriggeredByAnEventOfTheApplication(name: 'composable partitioned projection of a unit triggered by an event of the application', coroutines: 1),
            self::partitionedProjectionOfAUnitTriggeredByAnEventOfTheApplication(name: 'composable partitioned projection of a unit running on coroutines', coroutines: 2)->needingACoroutineRuntime(),
        ];
    }

    private static function commandOfTheApplicationSentToTheUnitThatHandlesIt(): FlowScenario
    {
        return new FlowScenario(
            name: 'composable command of the application sent to the unit that handles it',
            classesToResolve: [],
            services: [],
            extensionObjects: self::shopWithThePrinterUnit(),
            stages: [
                FlowStage::when(fn (FlowTestSupport $ecotone, array $metadata) => $ecotone->sendCommandWithRouting('ticket.print', 'order-1', MediaType::TEXT_PLAIN, $metadata))->leavingWorkPending()
                    ->expect(ExpectedSpan::named('send command')->withAttributes([SpanAttribute::MESSAGING_DESTINATION_NAME => 'ticket.print'])->containing(ExpectedSpan::named('send printer')->ofKind(SpanKind::Producer)))
                    ->withNoOtherSpans(),
            ],
        );
    }

    private static function eventOfTheApplicationDeliveredToTheUnitSubscribedToIt(): FlowScenario
    {
        return new FlowScenario(
            name: 'composable event of the application delivered to the unit subscribed to it',
            classesToResolve: [],
            services: [],
            extensionObjects: self::shopWithThePrinterUnit(),
            stages: [
                FlowStage::when(fn (FlowTestSupport $ecotone, array $metadata) => $ecotone->publishEventWithRouting('order.was_placed', 'order-1', MediaType::TEXT_PLAIN, $metadata))->leavingWorkPending()
                    ->expect(
                        ExpectedSpan::named('send event')->withAttributes([SpanAttribute::MESSAGING_DESTINATION_NAME => 'order.was_placed'])->containing(
                            ExpectedSpan::named('route ecotone.composable.publish_event')->containing(ExpectedSpan::named('send printer')->ofKind(SpanKind::Producer)),
                        ),
                    )
                    ->withNoOtherSpans(),
            ],
        );
    }

    private static function orchestratorOfTheApplicationSendingToAUnitHandlerAndNamingTheWayBack(): FlowScenario
    {
        $orders = new class () {
            #[CommandHandler('orders.place', outputChannelName: 'orders.fulfil', endpointId: 'orders.placing')]
            public function place(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator('orders.fulfil', endpointId: 'orders.fulfilling')]
            public function fulfil(): array
            {
                return ['printer.render', 'orders.storeTicket'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('orders.storeTicket', endpointId: 'orders.storingTicket')]
            public function storeTicket(string $ticket): void
            {
            }
        };

        return new FlowScenario(
            name: 'composable orchestrator of the application sending to a unit handler and naming the way back',
            classesToResolve: [$orders::class],
            services: [$orders],
            extensionObjects: self::shopWithThePrinterUnit(),
            stages: [
                FlowStage::when(fn (FlowTestSupport $ecotone, array $metadata) => $ecotone->sendCommandWithRouting('orders.place', 'order-1', MediaType::TEXT_PLAIN, $metadata))->leavingWorkPending()
                    ->expect(
                        ExpectedSpan::named('send command')->withAttributes([SpanAttribute::MESSAGING_DESTINATION_NAME => 'orders.place'])->containing(
                            ExpectedSpan::named('process class@anonymous::place')->withAttributes([SpanAttribute::ENDPOINT_ID => 'orders.placing']),
                            ExpectedSpan::named('send printer')->ofKind(SpanKind::Producer),
                        ),
                    )
                    ->expectNoSpanNamed('process class@anonymous::storeTicket')
                    ->withNoOtherSpans(),
            ],
        );
    }

    private static function resultOfAUnitArrivingOnTheQueueOfTheApplication(): FlowScenario
    {
        $orders = new class () {
            #[Asynchronous('shop_app')]
            #[InternalHandler('orders.storeTicket', endpointId: 'orders.storingTicket')]
            public function storeTicket(string $ticket): void
            {
            }
        };
        $queueOfTheApplication = SimpleMessageChannelBuilder::createQueueChannel('shop_app');

        return new FlowScenario(
            name: 'composable result of a unit arriving on the queue of the application',
            classesToResolve: [$orders::class],
            services: [$orders],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                $queueOfTheApplication,
                SimpleMessageChannelBuilder::createQueueChannel('printer'),
                self::printerUnit(),
            ],
            stages: [
                FlowStage::when(function (FlowTestSupport $ecotone) use ($queueOfTheApplication): void {
                    EcotoneLite::bootstrapFlowTesting(extensionObjects: [$queueOfTheApplication], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)
                        ->sendDirectToChannel('shop_app', 'ticket of order-1', [MessageHeaders::ROUTING_SLIP => 'orders.storeTicket', MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);
                    $ecotone->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
                })
                    ->expect(
                        ExpectedSpan::named('receive shop_app')->ofKind(SpanKind::Consumer)->containing(
                            ExpectedSpan::named('send shop_app')->ofKind(SpanKind::Producer)->containing(
                                ExpectedSpan::named('receive shop_app')->ofKind(SpanKind::Consumer)->containing(
                                    ExpectedSpan::named('process class@anonymous::storeTicket')->withAttributes([SpanAttribute::ENDPOINT_ID => 'orders.storingTicket']),
                                ),
                            ),
                        ),
                    )
                    ->withNoOtherSpans(),
            ],
        );
    }

    private static function commandOfAUnitSentToTheApplicationThatExposedIt(): FlowScenario
    {
        return new FlowScenario(
            name: 'composable command of a unit sent to the application that exposed it',
            classesToResolve: [],
            services: [],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                SimpleMessageChannelBuilder::createQueueChannel('shop_app'),
                new ComposableUnitBoot('nightly'),
                ApplicationCommands::fromArray(['applicationVersion' => 1, 'service' => 'shop', 'transport' => 'in-memory', 'handlers' => ['ticket.issue' => 'shop_app'], 'commands' => ['ticket.issue' => 'ticket.issue']]),
            ],
            stages: [
                FlowStage::when(fn (FlowTestSupport $ecotone, array $metadata) => $ecotone->sendCommandWithRouting('ticket.issue', 'ticket-1', MediaType::TEXT_PLAIN, $metadata))->leavingWorkPending()
                    ->expect(ExpectedSpan::named('send command')->withAttributes([SpanAttribute::MESSAGING_DESTINATION_NAME => 'ticket.issue'])->containing(ExpectedSpan::named('send shop_app')->ofKind(SpanKind::Producer)))
                    ->withNoOtherSpans(),
            ],
        );
    }

    private static function commandOfAUnitArrivingAtAnExposedSynchronousHandler(): FlowScenario
    {
        $tickets = new class () {
            #[CommandHandler('ticket.issue', endpointId: 'ticket.issuing')]
            public function issue(string $ticketId): void
            {
            }
        };
        $queueOfTheApplication = SimpleMessageChannelBuilder::createQueueChannel('shop_app');

        return new FlowScenario(
            name: 'composable command of a unit arriving at an exposed synchronous handler',
            classesToResolve: [$tickets::class],
            services: [$tickets],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                $queueOfTheApplication,
                ExposedCommandHandler::create('ticket.issuing', 'shop_app'),
            ],
            stages: [
                FlowStage::when(function (FlowTestSupport $ecotone) use ($queueOfTheApplication): void {
                    EcotoneLite::bootstrapFlowTesting(extensionObjects: [$queueOfTheApplication], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)
                        ->sendDirectToChannel('shop_app', 'ticket-1', [MessageHeaders::ROUTING_SLIP => 'ticket.issue', MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);
                    $ecotone->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
                })
                    ->expect(
                        ExpectedSpan::named('receive shop_app')->ofKind(SpanKind::Consumer)->containing(
                            ExpectedSpan::named('process class@anonymous::issue')->withAttributes([SpanAttribute::ENDPOINT_ID => 'ticket.issuing']),
                        ),
                    )
                    ->withNoOtherSpans(),
            ],
        );
    }

    private static function partitionedProjectionOfAUnitTriggeredByAnEventOfTheApplication(string $name, int $coroutines): FlowScenario
    {
        $projection = new #[Projection('tenant_orders'), FromStream('tenant_stream'), Partitioned('tenantId'), Asynchronous('projections')] class () {
            #[EventHandler('order.placed', endpointId: 'tenant_orders.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };
        $queueOfTheUnit = SimpleMessageChannelBuilder::createQueueChannel('projections');

        return new FlowScenario(
            name: $name,
            classesToResolve: [$projection::class],
            services: [$projection],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                $queueOfTheUnit,
                new ComposableUnitBoot('projector'),
            ],
            stages: [
                FlowStage::when(function (FlowTestSupport $ecotone) use ($queueOfTheUnit, $coroutines): void {
                    $ecotone->withEventStream('tenant_stream', [Event::createWithType('order.placed', [], [MessageHeaders::EVENT_AGGREGATE_ID => 'order-1', 'tenantId' => 'tenant-1'])]);
                    EcotoneLite::bootstrapFlowTesting(extensionObjects: [$queueOfTheUnit], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)
                        ->sendDirectToChannel('projections', '[]', [MessageHeaders::ROUTING_SLIP => 'projection:tenant_orders', MessageHeaders::CONTENT_TYPE => MediaType::APPLICATION_JSON, 'tenantId' => 'tenant-1']);
                    $ecotone->run('projections', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines($coroutines));
                })
                    ->expect(
                        ExpectedSpan::named('receive projections')->ofKind(SpanKind::Consumer)->containing(
                            ExpectedSpan::named('send projections')->ofKind(SpanKind::Producer)->containing(
                                ExpectedSpan::named('receive projections')->ofKind(SpanKind::Consumer)->containing(
                                    ExpectedSpan::named('process tenant_orders')->ofKind(SpanKind::Consumer)->withAttributes([SpanAttribute::PROJECTION_NAME => 'tenant_orders'])->containing(
                                        ExpectedSpan::named('process class@anonymous::whenPlaced')->withAttributes([SpanAttribute::ENDPOINT_ID => 'tenant_orders.placed']),
                                    ),
                                ),
                            ),
                        ),
                    )
                    ->withNoOtherSpans(),
            ],
        );
    }

    /**
     * @return list<object>
     */
    private static function shopWithThePrinterUnit(): array
    {
        return [
            ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
            SimpleMessageChannelBuilder::createQueueChannel('shop_app'),
            SimpleMessageChannelBuilder::createQueueChannel('printer'),
            self::printerUnit(),
        ];
    }

    private static function printerUnit(): ComposableUnit
    {
        return ComposableUnit::fromArray([
            'unitVersion' => 1,
            'service' => 'shop',
            'unit' => 'printer',
            'transport' => 'in-memory',
            'handlers' => ['ticket.print' => 'printer', 'printer.whenOrderWasPlaced' => 'printer', 'printer.render' => 'printer'],
            'commands' => ['ticket.print' => 'ticket.print'],
            'subscriptions' => [['pattern' => 'order.was_placed', 'handler' => 'printer.whenOrderWasPlaced']],
        ]);
    }
}
