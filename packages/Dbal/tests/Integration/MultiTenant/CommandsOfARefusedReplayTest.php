<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\MultiTenant;

use Closure;
use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\ChannelRefusingSends;
use Ecotone\Test\LicenceTesting;
use Fiber;
use PHPUnit\Framework\Attributes\DataProvider;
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
final class CommandsOfARefusedReplayTest extends DbalMessagingTestCase
{
    public static function commands(): iterable
    {
        yield 'synchronous command' => ['report.now'];
        yield 'asynchronous command' => ['report.later'];
    }

    #[DataProvider('commands')]
    public function test_command_sent_for_another_tenant_while_a_replay_is_refused_again_uses_the_database_of_that_tenant(string $command): void
    {
        $this->storeRefused(['printer' => 'tenant_b']);
        $reports = $this->reports();
        $refused = $this->refusedMessages(static fn (string $ticket, CommandBus $commandBus): mixed => $commandBus->sendWithRouting(routingKey: $command, command: $ticket, metadata: ['tenant' => 'tenant_a']));
        $process = $this->processRefusedAgain([$refused, $reports]);

        $process->getGateway(DeadLetterGateway::class)->replayAll();

        $this->assertSame(['printer'], $refused->tickets);
        $this->assertReported([['printer', 'tenant_a']], $reports, $command);
    }

    #[DataProvider('commands')]
    public function test_commands_sent_while_two_refused_replays_run_inside_each_other_use_the_database_of_their_own_tenant(string $command): void
    {
        $messageIds = $this->storeRefused(['printer' => 'tenant_b', 'scanner' => 'tenant_a']);
        $reports = $this->reports();
        $refused = $this->refusedMessages(static function (string $ticket, CommandBus $commandBus, DeadLetterGateway $deadLetter) use ($messageIds, $command): void {
            if ($ticket === 'printer') {
                $deadLetter->replay($messageIds['scanner']);
            }
            $commandBus->sendWithRouting(routingKey: $command, command: $ticket, metadata: ['tenant' => $ticket === 'printer' ? 'tenant_a' : 'tenant_b']);
        });
        $process = $this->processRefusedAgain([$refused, $reports]);

        $process->getGateway(DeadLetterGateway::class)->replay($messageIds['printer']);

        $this->assertSame(['printer', 'scanner'], $refused->tickets);
        $this->assertReported([['printer', 'tenant_a'], ['scanner', 'tenant_b']], $reports, $command);
    }

    public function test_replays_of_two_tenants_running_at_the_same_time_store_each_message_in_the_database_of_its_sender(): void
    {
        $messageIds = $this->storeRefused(['printer' => 'tenant_b', 'scanner' => 'tenant_a']);
        $interruption = new class () {
            #[ChannelInterceptor('tickets', precedence: -2000000)]
            public function duringTheSend(): void
            {
                if (Fiber::getCurrent() !== null) {
                    Fiber::suspend();
                }
            }
        };
        $process = $this->service([$interruption], [DbalBackedMessageChannelBuilder::create('tickets'), DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection')]);
        $deadLetter = $process->getGateway(DeadLetterGateway::class);

        $replays = array_map(static fn (string $messageId): Fiber => new Fiber(static fn () => $deadLetter->replay($messageId)), array_values($messageIds));
        foreach ($replays as $replay) {
            $replay->start();
        }
        foreach ($replays as $replay) {
            $replay->resume();
        }

        $this->assertSame([true, true], array_map(static fn (Fiber $replay): bool => $replay->isTerminated(), $replays));
        $this->assertSame([['scanner', 'tenant_a'], ['printer', 'tenant_b']], $this->storedIn(DbalBackedMessageChannelBuilder::create('tickets')));
    }

    /**
     * @param array<string, string> $tenantsOfTickets
     * @return array<string, string>
     */
    private function storeRefused(array $tenantsOfTickets): array
    {
        $messageIds = [];
        $sender = $this->service([], [
            SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')),
            PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('dbal_dead_letter'),
            DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection'),
        ]);
        $deadLetter = $sender->getGateway(DeadLetterGateway::class);
        foreach ($tenantsOfTickets as $ticket => $tenant) {
            $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: $ticket, metadata: ['tenant' => $tenant], targetTenant: 'south');
            foreach ($deadLetter->list(10, 0) as $stored) {
                if (! in_array($stored->getMessageId(), $messageIds, true)) {
                    $messageIds[$ticket] = $stored->getMessageId();
                }
            }
        }

        return $messageIds;
    }

    private function processRefusedAgain(array $handlers): FlowTestSupport
    {
        return $this->service($handlers, [
            SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')),
            DbalBackedMessageChannelBuilder::create('reports'),
            PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused'),
            DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection'),
        ]);
    }

    /**
     * @param list<array{string, string}> $expected
     */
    private function assertReported(array $expected, object $reports, string $command): void
    {
        $reported = $command === 'report.later' ? $this->storedIn(DbalBackedMessageChannelBuilder::create('reports')) : $reports->reported;
        sort($reported);

        $this->assertSame($expected, $reported);
    }

    /**
     * @return list<array{string, string}>
     */
    private function storedIn(MessageChannelBuilder $channel): array
    {
        $stored = [];
        foreach (['tenant_a' => $this->connectionForTenantA(), 'tenant_b' => $this->connectionForTenantB()] as $tenant => $connection) {
            $reader = new class () {
                public array $payloads = [];

                #[Asynchronous('reports')]
                #[CommandHandler('report.later', endpointId: 'report_later')]
                public function later(string $ticket): void
                {
                    $this->payloads[] = $ticket;
                }

                #[Distributed]
                #[CommandHandler('ticket.register')]
                public function register(string $ticket): void
                {
                    $this->payloads[] = $ticket;
                }
            };
            $process = $this->boot(
                serviceName: 'ticket_service',
                handlers: [$reader],
                extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel($channel->getMessageChannelName() === 'reports' ? 'tickets' : 'reports'), $channel],
                services: [DbalConnectionFactory::class => $connection],
            );
            $process->run($channel->getMessageChannelName(), ExecutionPollingMetadata::createWithFinishWhenNoMessages());
            array_push($stored, ...array_map(static fn (string $payload): array => [$payload, $tenant], $reader->payloads));
        }

        return $stored;
    }

    private function refusedMessages(Closure $whenRefused): object
    {
        return new class ($whenRefused) {
            public array $tickets = [];

            public function __construct(private Closure $whenRefused)
            {
            }

            #[InternalHandler('refused')]
            public function take(string $ticket, CommandBus $commandBus, DeadLetterGateway $deadLetter): void
            {
                $this->tickets[] = $ticket;
                ($this->whenRefused)($ticket, $commandBus, $deadLetter);
            }
        };
    }

    private function reports(): object
    {
        return new class () {
            public array $reported = [];

            #[CommandHandler('report.now')]
            public function now(string $ticket, #[Header('tenant')] string $tenant, #[Reference] MultiTenantConnectionFactory $tenants): void
            {
                $this->reported[] = [$ticket, $tenants->currentActiveTenant() === $tenant ? $tenant : "{$tenant} on the database of {$tenants->currentActiveTenant()}"];
            }

            #[Asynchronous('reports')]
            #[CommandHandler('report.later', endpointId: 'report_later')]
            public function later(string $ticket): void
            {
            }
        };
    }

    private function service(array $handlers, array $extensionObjects): FlowTestSupport
    {
        return $this->boot(
            serviceName: 'billing',
            handlers: $handlers,
            extensionObjects: [
                ...$extensionObjects,
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets'),
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'connection_a', 'tenant_b' => 'connection_b']),
            ],
            services: ['connection_a' => $this->connectionForTenantA(), 'connection_b' => $this->connectionForTenantB(), 'shared_connection' => $this->connectionForTenantA()],
        );
    }

    private function boot(string $serviceName, array $handlers, array $extensionObjects, array $services): FlowTestSupport
    {
        $service = $this->bootstrapFlowTesting(
            classesToResolve: array_map(static fn (object $handler): string => $handler::class, $handlers),
            containerOrAvailableServices: [...$handlers, ...$services],
            extensionObjects: [...$extensionObjects, ServiceConfiguration::createWithDefaults()->withServiceName($serviceName)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $service->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        return $service;
    }
}
