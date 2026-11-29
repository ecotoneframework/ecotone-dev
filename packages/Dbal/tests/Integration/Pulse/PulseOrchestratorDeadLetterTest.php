<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Pulse;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\OrchestratorGateway;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Test\LicenceTesting;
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
final class PulseOrchestratorDeadLetterTest extends DbalMessagingTestCase
{
    private object $issuance;
    private object $pulse;
    private FlowTestSupport $ticketService;
    private FlowTestSupport $pulseService;

    public function setUp(): void
    {
        parent::setUp();
        $this->issuance = new class () {
            public ?string $failingStep = null;

            #[CommandHandler('tickets.issue', outputChannelName: 'ticket.issuance')]
            public function issue(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'ticket.issuance', endpointId: 'ticket_issuance')]
            public function slipFor(string $orderId): array
            {
                return ['ticket.allocate', 'ticket.render', 'ticket.register', 'ticket.announce'];
            }

            #[CommandHandler('tickets.issue_in_two_stages', outputChannelName: 'ticket.staged_issuance')]
            public function issueInTwoStages(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'ticket.staged_issuance', endpointId: 'ticket_staged_issuance')]
            public function stagedSlipFor(string $orderId): array
            {
                return ['ticket.allocate', 'ticket.production', 'ticket.announce'];
            }

            #[Orchestrator(inputChannelName: 'ticket.production', endpointId: 'ticket_production')]
            public function productionSlipFor(string $orderId): array
            {
                return ['ticket.render', 'ticket.register'];
            }

            #[InternalHandler('ticket.allocate')]
            public function allocate(string $orderId): string
            {
                return $orderId;
            }

            #[Asynchronous('issuance')]
            #[InternalHandler('ticket.render', endpointId: 'ticket.rendering')]
            public function render(string $orderId): string
            {
                return $this->passing('ticket.render', $orderId);
            }

            #[InternalHandler('ticket.register')]
            public function register(string $orderId): string
            {
                return $this->passing('ticket.register', $orderId);
            }

            #[InternalHandler('ticket.announce')]
            public function announce(string $orderId): void
            {
            }

            #[CommandHandler('tickets.reissue', endpointId: 'tickets.reissuing')]
            #[Asynchronous('issuance')]
            public function reissue(string $orderId): void
            {
                throw new RuntimeException('reissue failed');
            }

            private function passing(string $step, string $orderId): string
            {
                if ($this->failingStep === $step) {
                    throw new RuntimeException("{$step} failed");
                }

                return $orderId;
            }
        };
        $this->pulse = new class () {
            public array $snapshots = [];

            #[InternalHandler('ecotone.pulse.snapshot_received')]
            public function received(string $snapshot): void
            {
                $this->snapshots[] = $snapshot;
            }
        };
        $channels = [SimpleMessageChannelBuilder::createQueueChannel('ticket_channel'), SimpleMessageChannelBuilder::createQueueChannel('pulse_channel')];
        $this->ticketService = $this->bootstrapFlowTesting(
            classesToResolve: [$this->issuance::class, PulseTicketIssuanceWorkflow::class],
            containerOrAvailableServices: [$this->issuance, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                ...$channels,
                DbalBackedMessageChannelBuilder::create('issuance'),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ecotone_pulse', channelName: 'pulse_channel'),
                ServiceConfiguration::createWithDefaults()->withServiceName('ticket_service')->withDefaultErrorChannel('dbal_dead_letter'),
                PulseConfiguration::createWithDefaults('ecotone_pulse'),
                DbalConfiguration::createWithDefaults()->withDeadLetter(true),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
        $this->ticketService->setupDatabaseTables();
        $this->ticketService->getGateway(DeadLetterGateway::class)->deleteAll();
        $this->pulseService = $this->bootstrapFlowTesting(
            classesToResolve: [$this->pulse::class],
            containerOrAvailableServices: [$this->pulse],
            extensionObjects: [
                ...$channels,
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'ticket_channel'),
                ServiceConfiguration::createWithDefaults()->withServiceName('ecotone_pulse'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
    }

    public function tearDown(): void
    {
        $this->ticketService->getGateway(DeadLetterGateway::class)->deleteAll();
        parent::tearDown();
    }

    public function test_a_failed_message_of_an_orchestrator_reports_the_steps_done_the_step_it_stopped_at_and_the_steps_still_to_run(): void
    {
        $this->issuance->failingStep = 'ticket.render';
        $this->ticketService->sendCommandWithRouting('tickets.issue', 'order-1');
        $this->ticketService->run('issuance', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        $deadLetter = $this->snapshot()['deadLetters']['recent'][0];

        self::assertSame(['done' => ['ticket.allocate'], 'stoppedAt' => 'ticket.render', 'remaining' => ['ticket.register', 'ticket.announce']], $deadLetter['routingSlip']);
    }

    public function test_a_failure_in_a_later_step_of_the_consumed_message_reports_the_step_its_replay_starts_from(): void
    {
        $this->issuance->failingStep = 'ticket.register';
        $this->ticketService->sendCommandWithRouting('tickets.issue', 'order-1');
        $this->ticketService->run('issuance', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        $deadLetter = $this->snapshot()['deadLetters']['recent'][0];

        self::assertSame(['done' => ['ticket.allocate'], 'stoppedAt' => 'ticket.render', 'remaining' => ['ticket.register', 'ticket.announce']], $deadLetter['routingSlip']);
    }

    public function test_a_step_that_is_an_orchestrator_itself_puts_its_steps_where_it_stood_in_the_slip(): void
    {
        $this->issuance->failingStep = 'ticket.render';
        $this->ticketService->sendCommandWithRouting('tickets.issue_in_two_stages', 'order-1');
        $this->ticketService->run('issuance', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        $deadLetter = $this->snapshot()['deadLetters']['recent'][0];

        self::assertSame(['done' => ['ticket.allocate', 'ticket.production'], 'stoppedAt' => 'ticket.render', 'remaining' => ['ticket.register', 'ticket.announce']], $deadLetter['routingSlip']);
    }

    public function test_a_failed_message_of_a_slip_started_through_an_orchestrator_gateway_reports_its_routing_slip(): void
    {
        $this->issuance->failingStep = 'ticket.render';
        $this->ticketService->getGateway(PulseTicketIssuanceWorkflow::class)->start(['ticket.allocate', 'ticket.render', 'ticket.register', 'ticket.announce'], 'order-1');
        $this->ticketService->run('issuance', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        $deadLetter = $this->snapshot()['deadLetters']['recent'][0];

        self::assertSame(['done' => ['ticket.allocate'], 'stoppedAt' => 'ticket.render', 'remaining' => ['ticket.register', 'ticket.announce']], $deadLetter['routingSlip']);
    }

    public function test_a_failed_message_that_follows_no_routing_slip_reports_none(): void
    {
        $this->ticketService->sendCommandWithRouting('tickets.reissue', 'order-1');
        $this->ticketService->run('issuance', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        $deadLetter = $this->snapshot()['deadLetters']['recent'][0];

        self::assertNull($deadLetter['routingSlip']);
    }

    private function snapshot(): array
    {
        $received = count($this->pulse->snapshots);
        $this->pulseService->getDistributedBus()->sendMessage(targetServiceName: 'ticket_service', routingKey: 'ecotone.pulse.snapshot', payload: '{}', sourceMediaType: MediaType::APPLICATION_JSON, replyRoutingKey: 'ecotone.pulse.snapshot_received');
        $this->ticketService->run('ticket_channel', ExecutionPollingMetadata::createWithTestingSetup());
        $this->pulseService->run('pulse_channel', ExecutionPollingMetadata::createWithTestingSetup());
        self::assertCount($received + 1, $this->pulse->snapshots);

        return json_decode($this->pulse->snapshots[$received], true, flags: JSON_THROW_ON_ERROR);
    }
}

interface PulseTicketIssuanceWorkflow
{
    #[OrchestratorGateway]
    public function start(array $steps, string $orderId): void;
}
