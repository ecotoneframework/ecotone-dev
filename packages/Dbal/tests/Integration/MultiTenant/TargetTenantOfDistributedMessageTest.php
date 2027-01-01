<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\MultiTenant;

use Closure;
use DateTimeImmutable;
use Ecotone\Api\Attribute\Around;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\AsynchronousRunningEndpoint;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Modelling\MessageHandling\Distribution\DistributionEntrypoint;
use Ecotone\Test\ChannelRefusingSends;
use Ecotone\Test\LicenceTesting;
use Exception;
use Fiber;
use Interop\Queue\ConnectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Test\Ecotone\Dbal\DbalMessagingTestCase;
use Test\Ecotone\Dbal\Fixture\HighThroughputPublishing\HighThroughputTestChannelBuilder;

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
final class TargetTenantOfDistributedMessageTest extends DbalMessagingTestCase
{
    public static function channelsBetweenTheServices(): iterable
    {
        yield 'in memory' => [SimpleMessageChannelBuilder::createQueueChannel('tickets')];
        yield 'database channel with a connection of its own' => [DbalBackedMessageChannelBuilder::create('tickets', 'shared_connection')];
    }

    #[DataProvider('channelsBetweenTheServices')]
    public function test_message_is_handled_for_the_target_tenant_under_the_header_of_the_receiving_service(MessageChannelBuilder $channel): void
    {
        $sender = $this->sender([$channel]);
        [$receiver, $tickets] = $this->receiver([$channel]);

        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', metadata: ['tenant' => 'tenant_a'], targetTenant: 'south');
        $sender->getDistributedBus()->publishEvent(routingKey: 'invoice.paid', event: 'invoice', targetTenant: 7);
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', 'south', 'south'], ['invoice', '7', '7']], $tickets->handled);
        $this->assertArrayNotHasKey('tenant', $tickets->headers[0]);
    }

    #[DataProvider('channelsBetweenTheServices')]
    public function test_target_tenant_wins_over_a_tenant_header_that_arrives_with_it(MessageChannelBuilder $channel): void
    {
        $sender = $this->sender([$channel]);
        [$receiver, $tickets] = $this->receiver([$channel]);

        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', metadata: ['customer' => 'north'], targetTenant: 'south');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', 'south', 'south']], $tickets->handled);
    }

    #[DataProvider('channelsBetweenTheServices')]
    public function test_tenant_header_of_an_older_sender_is_still_honoured(MessageChannelBuilder $channel): void
    {
        $sender = $this->sender([$channel]);
        [$receiver, $tickets] = $this->receiver([$channel]);

        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', metadata: ['customer' => 'north']);
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', 'north', 'north']], $tickets->handled);
    }

    public function test_event_reaches_two_services_that_name_their_tenant_header_differently(): void
    {
        $channels = [SimpleMessageChannelBuilder::createQueueChannel('tickets'), SimpleMessageChannelBuilder::createQueueChannel('mails')];
        $sender = $this->sender($channels);
        [$ticketService, $tickets] = $this->receiver($channels);
        [$mailService, $mails] = $this->receiver(channels: $channels, tenantHeaderName: 'client', serviceName: 'mail_service');

        $sender->getDistributedBus()->publishEvent(routingKey: 'invoice.paid', event: 'invoice', targetTenant: 'south');
        $ticketService->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $mailService->run('mails', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['invoice', 'south', 'south']], $tickets->handled);
        $this->assertSame([['invoice', 'south', 'south']], $mails->handled);
        $this->assertArrayNotHasKey('client', $tickets->headers[0]);
        $this->assertArrayNotHasKey('customer', $mails->headers[0]);
    }

    public static function outboxesOfTheSender(): iterable
    {
        yield 'outbox of the tenants' => [DbalBackedMessageChannelBuilder::create('outbox')];
        yield 'outbox in memory' => [SimpleMessageChannelBuilder::createQueueChannel('outbox')];
        yield 'outbox with a connection of its own' => [DbalBackedMessageChannelBuilder::create('outbox', 'shared_connection')];
    }

    #[DataProvider('outboxesOfTheSender')]
    public function test_tenant_that_only_the_receiving_service_knows_passes_an_outbox_of_the_sender(MessageChannelBuilder $outbox): void
    {
        $channel = DbalBackedMessageChannelBuilder::create('tickets', 'shared_connection');
        $sender = $this->sender(channels: [$channel, $outbox], asynchronousChannel: 'outbox');
        [$receiver, $tickets] = $this->receiver([$channel]);

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: true);
        $sender->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', 'south', 'south']], $tickets->handled);
    }

    #[DataProvider('channelsBetweenTheServices')]
    public function test_target_tenant_the_receiving_service_does_not_map_is_refused_and_the_message_stays_in_the_channel(MessageChannelBuilder $channel): void
    {
        [$receiver, $tickets] = $this->receiver([$channel]);
        $this->sender([$channel])->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', targetTenant: 'west');
        $refusals = [];

        foreach ([1, 2] as $run) {
            try {
                $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
            } catch (Exception $exception) {
                $refusals[$run] = $exception->getCode();
                $this->assertStringContainsString('Lack of mapping for tenant `west`', $exception->getMessage());
            }
        }

        $this->assertSame([1 => DatabaseErrorCode::MultiTenantMappingMissing->value, 2 => DatabaseErrorCode::MultiTenantMappingMissing->value], $refusals);
        $this->assertSame([], $tickets->handled);
    }

    #[DataProvider('channelsBetweenTheServices')]
    public function test_target_tenant_the_receiving_service_does_not_map_is_handled_on_its_default_connection(MessageChannelBuilder $channel): void
    {
        [$receiver, $tickets] = $this->receiver(channels: [$channel], defaultConnection: 'connection_a');
        $usedConnections = [];
        $tickets->duringHandling = static function (MultiTenantConnectionFactory $tenants) use (&$usedConnections): void {
            $usedConnections[] = $tenants->getConnection()->getParams();
        };
        $sender = $this->sender([$channel]);

        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', targetTenant: 'west');
        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'scanner', targetTenant: 'south');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', 'west', 'west'], ['scanner', 'south', 'south']], $tickets->handled);
        $this->assertEquals([
            $this->connectionForTenantA()->createContext()->getDbalConnection()->getParams(),
            $this->connectionForTenantB()->createContext()->getDbalConnection()->getParams(),
        ], $usedConnections);
    }

    public function test_service_without_tenants_handles_the_message_as_any_other(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        $sender = $this->sender([$channel]);
        [$receiver, $tickets] = $this->receiverWithoutTenants($channel, 'tenant_a');

        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', metadata: ['tenant' => 'tenant_a'], targetTenant: 'south');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', null]], $tickets->handled);
    }

    public static function waysOutOfTheSender(): iterable
    {
        $outboxes = [
            'without an outbox' => null,
            'outbox of the tenants' => DbalBackedMessageChannelBuilder::create('outbox'),
            'outbox in memory' => SimpleMessageChannelBuilder::createQueueChannel('outbox'),
            'outbox with a connection of its own' => DbalBackedMessageChannelBuilder::create('outbox', 'shared_connection'),
        ];
        foreach ($outboxes as $name => $outbox) {
            foreach (['outside a handler' => false, 'inside a handler' => true] as $place => $insideHandler) {
                yield "{$name}, {$place}, to a channel with tenants" => [$outbox, $insideHandler, true];
                yield "{$name}, {$place}, to a channel without tenants" => [$outbox, $insideHandler, false];
            }
        }
    }

    #[DataProvider('waysOutOfTheSender')]
    public function test_only_the_target_tenant_leaves_the_sender(?MessageChannelBuilder $outbox, bool $insideHandler, bool $targetWithTenants): void
    {
        $tickets = $targetWithTenants ? DbalBackedMessageChannelBuilder::create('tickets') : SimpleMessageChannelBuilder::createQueueChannel('tickets');
        $sender = $this->sender(channels: $outbox === null ? [$tickets] : [$tickets, $outbox], asynchronousChannel: $outbox === null ? null : 'outbox');

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: $insideHandler);
        if ($outbox !== null) {
            $sender->run('outbox', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));
        }

        $this->assertOnlyTheTargetTenantArrived($tickets, $targetWithTenants);
    }

    public static function outboxesThatFail(): iterable
    {
        foreach ([true, false] as $targetWithTenants) {
            $target = $targetWithTenants ? 'to a channel with tenants' : 'to a channel without tenants';
            yield "outbox of the tenants {$target}" => [DbalBackedMessageChannelBuilder::create('outbox'), $targetWithTenants];
            yield "outbox in memory {$target}" => [SimpleMessageChannelBuilder::createQueueChannel('outbox'), $targetWithTenants];
            yield "outbox with a connection of its own {$target}" => [DbalBackedMessageChannelBuilder::create('outbox', 'shared_connection'), $targetWithTenants];
        }
    }

    #[DataProvider('outboxesThatFail')]
    public function test_only_the_target_tenant_leaves_after_a_delayed_retry_of_the_outbox(MessageChannelBuilder $outbox, bool $targetWithTenants): void
    {
        $failure = $this->failureOfAnEndpoint();
        $tickets = $targetWithTenants ? DbalBackedMessageChannelBuilder::create('tickets') : SimpleMessageChannelBuilder::createQueueChannel('tickets');
        $sender = $this->sender(channels: [$tickets, $outbox, $this->delayedRetry()], asynchronousChannel: 'outbox', handlers: [$failure], errorChannel: 'errors');

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: true);
        $sender->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $sender->advanceTimeBy(Duration::seconds(10));
        $sender->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame(0, $failure->left);
        $this->assertOnlyTheTargetTenantArrived($tickets, $targetWithTenants);
    }

    #[DataProvider('outboxesThatFail')]
    public function test_only_the_target_tenant_leaves_after_a_replay_from_the_dead_letter_of_the_outbox(MessageChannelBuilder $outbox, bool $targetWithTenants): void
    {
        $failure = $this->failureOfAnEndpoint();
        $tickets = $targetWithTenants ? DbalBackedMessageChannelBuilder::create('tickets') : SimpleMessageChannelBuilder::createQueueChannel('tickets');
        $sender = $this->sender(channels: [$tickets, $outbox], asynchronousChannel: 'outbox', handlers: [$failure], errorChannel: 'dbal_dead_letter');

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: true);
        $sender->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $sender->runConsoleCommand('ecotone:deadletter:replay-all', ['header' => ['tenant:tenant_b']]);
        $sender->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame(0, $failure->left);
        $this->assertOnlyTheTargetTenantArrived($tickets, $targetWithTenants);
    }

    public function test_message_that_failed_in_the_receiving_service_keeps_its_tenant_on_an_instant_retry(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        [$receiver, $tickets] = $this->receiver(channels: [$channel], instantRetries: true);
        $tickets->failures = 1;

        $this->sender([$channel])->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', targetTenant: 'south');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', 'south', 'south']], $tickets->handled);
    }

    #[DataProvider('channelsBetweenTheServices')]
    public function test_message_that_failed_in_the_receiving_service_keeps_its_tenant_on_a_delayed_retry(MessageChannelBuilder $channel): void
    {
        [$receiver, $tickets] = $this->receiver(channels: [$channel, $this->delayedRetry()], errorChannel: 'errors');
        $tickets->failures = 1;

        $this->sender([$channel])->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', targetTenant: 'south');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $this->assertSame([], $tickets->handled);
        $receiver->advanceTimeBy(Duration::seconds(10));
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', 'south', 'south']], $tickets->handled);
    }

    #[DataProvider('channelsBetweenTheServices')]
    public function test_message_that_failed_in_the_receiving_service_waits_in_the_dead_letter_of_its_target_tenant(MessageChannelBuilder $channel): void
    {
        [$receiver, $tickets] = $this->receiver(channels: [$channel], errorChannel: 'dbal_dead_letter');
        $tickets->failures = 1;

        $this->sender([$channel])->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', targetTenant: 'south');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $receiver->runConsoleCommand('ecotone:deadletter:replay-all', ['header' => ['customer:north']]);
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->assertSame([], $tickets->handled);

        $receiver->runConsoleCommand('ecotone:deadletter:replay-all', ['header' => ['customer:south']]);
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', 'south', 'south']], $tickets->handled);
    }

    public static function errorQueues(): iterable
    {
        yield 'in memory' => [SimpleMessageChannelBuilder::createQueueChannel('errors')];
        yield 'database channel with a connection of its own' => [DbalBackedMessageChannelBuilder::create('errors', 'shared_connection')];
    }

    public static function errorQueuesOfTheSender(): iterable
    {
        foreach (self::errorQueues() as $name => [$errors]) {
            yield "{$name}, sent outside a handler" => [$errors, false];
            yield "{$name}, sent inside a handler" => [$errors, true];
        }
    }

    #[DataProvider('errorQueuesOfTheSender')]
    public function test_message_that_could_not_be_sent_is_not_taken_from_the_error_queue_of_the_sender_for_its_target_tenant(MessageChannelBuilder $errors, bool $insideHandler): void
    {
        $failedMessages = $this->failedMessages('tenant');
        $sender = $this->sender(
            channels: [
                SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')),
                $errors,
                PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('errors'),
                DbalConfiguration::createWithDefaults()->withTransactionOnAsynchronousEndpoints(false)->withDeduplication(false)->withClearAndFlushObjectManagerOnAsynchronousEndpoints(false),
            ],
            handlers: [$failedMessages],
        );

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_a', insideHandler: $insideHandler, targetTenant: 'tenant_b');
        $sender->run('failed_messages', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertCount(1, $failedMessages->tenants);
        $this->assertNotContains('tenant_b', $failedMessages->tenants[0]);
    }

    #[DataProvider('errorQueues')]
    public function test_message_that_failed_in_the_receiving_service_keeps_its_tenant_in_an_error_queue(MessageChannelBuilder $errors): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        $failedMessages = $this->failedMessages('customer');
        [$receiver, $tickets] = $this->receiver(channels: [$channel, $errors], errorChannel: 'errors', handlers: [$failedMessages]);
        $tickets->failures = 1;

        $this->sender([$channel])->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', targetTenant: 'south');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $receiver->run('failed_messages', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([], $tickets->handled);
        $this->assertSame([['south', 'south']], $failedMessages->tenants);
    }

    #[DataProvider('channelsBetweenTheServices')]
    public function test_delayed_message_is_handled_for_its_target_tenant(MessageChannelBuilder $channel): void
    {
        [$receiver, $tickets] = $this->receiver([$channel]);

        $this->sender([$channel])->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', metadata: [MessageHeaders::DELIVERY_DELAY => 5000], targetTenant: 'south');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->assertSame([], $tickets->handled);
        $receiver->advanceTimeBy(Duration::seconds(10));
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', 'south', 'south']], $tickets->handled);
    }

    public function test_messages_handled_at_the_same_time_keep_their_own_target_tenant(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        $sender = $this->sender([$channel]);
        [$receiver, $tickets] = $this->receiver([$channel]);
        $tickets->duringHandling = static function (): void {
            if (Fiber::getCurrent() !== null) {
                Fiber::suspend();
            }
        };
        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', targetTenant: 'south');
        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'scanner', targetTenant: 'north');

        $suspended = new Fiber(static fn () => $receiver->run('tickets', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)));
        $suspended->start();
        $receiver->run('tickets', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $suspended->resume();

        $this->assertTrue($suspended->isTerminated());
        $this->assertSame([['scanner', 'north', 'north'], ['printer', 'south', 'south']], $tickets->handled);
    }

    public function test_message_received_by_hand_is_handled_for_its_target_tenant(): void
    {
        [$receiver, $tickets] = $this->receiver([SimpleMessageChannelBuilder::createQueueChannel('tickets')]);
        $entrypoint = $receiver->getGateway(DistributionEntrypoint::class);
        $target = [DistributedBusHeader::DISTRIBUTED_TARGET_TENANT => 'south', 'customer' => 'north'];

        $entrypoint->distribute(payload: 'printer', metadata: $target, payloadType: 'command', routingKey: 'ticket.register', mediaType: 'text/plain');
        $entrypoint->distributeMessage(payload: 'scanner', metadata: [...$target, DistributedBusHeader::DISTRIBUTED_PAYLOAD_TYPE => 'command', DistributedBusHeader::DISTRIBUTED_ROUTING_KEY => 'ticket.register'], mediaType: 'text/plain');
        $entrypoint->distribute(payload: 'plotter', metadata: ['customer' => 'north'], payloadType: 'command', routingKey: 'ticket.register', mediaType: 'text/plain');

        $this->assertSame([['printer', 'south', 'south'], ['scanner', 'south', 'south'], ['plotter', 'north', 'north']], $tickets->handled);
    }

    public function test_target_tenant_that_arrives_with_another_type_is_refused(): void
    {
        [$receiver, $tickets] = $this->receiver([SimpleMessageChannelBuilder::createQueueChannel('tickets')]);
        $refusal = null;

        try {
            $receiver->getGateway(DistributionEntrypoint::class)
                ->distribute(payload: 'printer', metadata: [DistributedBusHeader::DISTRIBUTED_TARGET_TENANT => 1.5], payloadType: 'command', routingKey: 'ticket.register', mediaType: 'text/plain');
        } catch (Exception $exception) {
            $refusal = $exception;
        }

        $this->assertSame(DatabaseErrorCode::MultiTenantHeaderInvalid->value, $refusal?->getCode());
        $this->assertStringContainsString("targetTenant: 'tenant_a'", $refusal->getMessage());
        $this->assertSame([], $tickets->handled);
    }

    public function test_reply_carries_the_target_tenant_of_its_request_and_no_tenant_of_the_answering_service(): void
    {
        $channels = [SimpleMessageChannelBuilder::createQueueChannel('tickets'), SimpleMessageChannelBuilder::createQueueChannel('replies')];
        $replies = new class () {
            public array $headers = [];

            #[Distributed]
            #[InternalHandler('ticket.checked')]
            public function checked(string $answer, #[Headers] array $headers): void
            {
                $this->headers[] = $headers;
            }
        };
        $requester = $this->service(
            serviceName: 'billing',
            handlers: [$replies],
            extensionObjects: [...$channels, DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets')],
            services: [DbalConnectionFactory::class => $this->connectionForTenantA()],
        );
        [$receiver, $tickets] = $this->receiver([...$channels, DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'billing', channelName: 'replies')]);

        $requester->getDistributedBus()->sendMessage(targetServiceName: 'ticket_service', routingKey: 'ticket.check', payload: 'printer', replyRoutingKey: 'ticket.checked', targetTenant: 'south');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $requester->run('replies', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', 'south', 'south']], $tickets->handled);
        $this->assertCount(1, $replies->headers);
        $this->assertSame('south', $replies->headers[0][DistributedBusHeader::DISTRIBUTED_TARGET_TENANT]);
        $this->assertArrayNotHasKey('customer', $replies->headers[0]);
    }

    public static function batchesOfTheSender(): iterable
    {
        foreach (['outside a handler' => false, 'inside a handler' => true] as $place => $insideHandler) {
            yield "{$place}, without an outbox, to a channel with tenants" => [$insideHandler, null, DbalBackedMessageChannelBuilder::create('tickets')->withHighThroughputPublishing(), true];
            yield "{$place}, without an outbox, to a channel without tenants" => [$insideHandler, null, SimpleMessageChannelBuilder::createQueueChannel('tickets'), false];
            yield "{$place}, outbox of the tenants, to a channel with tenants" => [$insideHandler, DbalBackedMessageChannelBuilder::create('outbox')->withHighThroughputPublishing(), DbalBackedMessageChannelBuilder::create('tickets'), true];
            yield "{$place}, outbox in memory, to a channel with tenants" => [$insideHandler, SimpleMessageChannelBuilder::createQueueChannel('outbox'), DbalBackedMessageChannelBuilder::create('tickets'), true];
        }
    }

    #[DataProvider('batchesOfTheSender')]
    public function test_no_tenant_of_the_sender_leaves_with_the_entries_of_a_batch(bool $insideHandler, ?MessageChannelBuilder $outbox, MessageChannelBuilder $tickets, bool $targetWithTenants): void
    {
        $sender = $this->sender(channels: $outbox === null ? [$tickets] : [$tickets, $outbox], asynchronousChannel: $outbox === null ? null : 'outbox');

        if ($insideHandler) {
            $sender->sendCommandWithRouting(routingKey: 'relay.batch', command: 'printer', metadata: ['tenant' => 'tenant_b']);
        } else {
            $sender->getDistributedBus()->convertAndSendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: BatchMessage::constructEmpty()->append('printer', ['tenant' => 'tenant_b']), metadata: ['tenant' => 'tenant_b'], targetTenant: 'south');
        }
        if ($outbox !== null) {
            $sender->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        }

        $this->assertOnlyTheTargetTenantArrived($tickets, $targetWithTenants);
    }

    public static function refusedMessagesOfTheSender(): iterable
    {
        $outboxes = [
            'without an outbox' => null,
            'outbox of the tenants' => DbalBackedMessageChannelBuilder::create('outbox'),
            'outbox in memory' => SimpleMessageChannelBuilder::createQueueChannel('outbox'),
            'outbox with a connection of its own' => DbalBackedMessageChannelBuilder::create('outbox', 'shared_connection'),
        ];
        $refusingChannels = [
            'every header mapped' => static fn (): MessageChannelBuilder => SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')),
            'no application header mapped' => static fn (): MessageChannelBuilder => SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets'))->withHeaderMapping('ecotone.distributed.target*'),
            'delivery not confirmed' => static fn (): MessageChannelBuilder => HighThroughputTestChannelBuilder::create('tickets', deliveryFailureReason: 'broker not available'),
        ];
        foreach ($outboxes as $outboxName => $outbox) {
            foreach ($refusingChannels as $channelName => $channel) {
                foreach (['outside a handler' => false, 'inside a handler' => true] as $place => $insideHandler) {
                    yield "{$outboxName}, {$channelName}, {$place}" => [$outbox, $channel(), $insideHandler];
                }
            }
        }
    }

    #[DataProvider('refusedMessagesOfTheSender')]
    public function test_message_the_channel_refused_has_the_tenant_of_the_sender_again(?MessageChannelBuilder $outbox, MessageChannelBuilder $tickets, bool $insideHandler): void
    {
        $refused = $this->refusedMessages();
        $sender = $this->sender(
            channels: [$tickets, ...($outbox === null ? [] : [$outbox]), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')],
            asynchronousChannel: $outbox === null ? null : 'outbox',
            handlers: [$refused],
        );

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: $insideHandler);
        if ($outbox !== null) {
            $sender->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        }

        $this->assertSame([['printer', 'tenant_b', '["tenant"]', 'south']], $refused->messages);
    }

    public function test_tenant_given_as_a_whole_number_stays_a_number_on_the_refused_message(): void
    {
        $refused = $this->refusedMessages();
        $sender = $this->sender(
            channels: [SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')],
            handlers: [$refused],
        );

        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', metadata: ['tenant' => 7], targetTenant: 'south');

        $this->assertSame([['printer', 7, '["tenant"]', 'south']], $refused->messages);
    }

    public static function channelsRefusingABatch(): iterable
    {
        yield 'refused at the send' => [static fn (): MessageChannelBuilder => SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets'))];
        yield 'delivery not confirmed' => [static fn (): MessageChannelBuilder => HighThroughputTestChannelBuilder::create('tickets', deliveryFailureReason: 'broker not available')];
    }

    #[DataProvider('channelsRefusingABatch')]
    public function test_each_refused_entry_of_a_batch_has_its_own_tenant_or_that_of_the_batch(callable $tickets): void
    {
        $refused = $this->refusedMessages();
        $sender = $this->sender(channels: [$tickets(), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')], handlers: [$refused]);
        $batch = BatchMessage::constructEmpty()->append('printer', ['tenant' => 'tenant_a'])->append('scanner', ['tenant' => 'tenant_b'])->append('plotter');

        $sender->getDistributedBus()->convertAndSendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: $batch, metadata: ['tenant' => 'tenant_b'], targetTenant: 'south');
        $sender->getDistributedBus()->convertAndSendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: $batch, targetTenant: 'south');

        $this->assertSame([
            ['printer', 'tenant_a', '["tenant"]'],
            ['scanner', 'tenant_b', '["tenant"]'],
            ['plotter', 'tenant_b', '["tenant"]'],
            ['printer', 'tenant_a', '["tenant"]'],
            ['scanner', 'tenant_b', '["tenant"]'],
            ['plotter', null, null],
        ], array_map(static fn (array $message): array => array_slice($message, 0, 3), $refused->messages));
    }

    #[DataProvider('channelsRefusingABatch')]
    public function test_each_refused_entry_of_a_batch_sent_in_a_handler_has_the_running_tenant(callable $tickets): void
    {
        $refused = $this->refusedMessages();
        $sender = $this->sender(channels: [$tickets(), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')], handlers: [$refused]);

        $sender->sendCommandWithRouting(routingKey: 'relay.batch', command: 'printer', metadata: ['tenant' => 'tenant_b']);

        $this->assertSame([['printer', 'tenant_b', '["tenant"]']], array_map(static fn (array $message): array => array_slice($message, 0, 3), $refused->messages));
    }

    public static function channelsSendingAgain(): iterable
    {
        $channels = [
            'channel with tenants' => [static fn (): MessageChannelBuilder => DbalBackedMessageChannelBuilder::create('tickets'), true],
            'channel with tenants that maps the tenant header' => [static fn (): MessageChannelBuilder => DbalBackedMessageChannelBuilder::create('tickets')->withHeaderMapping('tenant,contentType,routingSlip,ecotone.distributed.*'), true],
            'channel without tenants' => [static fn (): MessageChannelBuilder => SimpleMessageChannelBuilder::createQueueChannel('tickets'), false],
            'channel without tenants that maps the tenant header' => [static fn (): MessageChannelBuilder => SimpleMessageChannelBuilder::createQueueChannel('tickets')->withHeaderMapping('tenant,contentType,routingSlip,ecotone.distributed.*'), false],
        ];
        foreach ($channels as $name => [$channel, $targetWithTenants]) {
            yield "{$name}, sent outside a handler" => [$channel(), $targetWithTenants, false];
            yield "{$name}, sent inside a handler" => [$channel(), $targetWithTenants, true];
        }
    }

    #[DataProvider('channelsSendingAgain')]
    public function test_only_the_target_tenant_leaves_when_sending_is_repeated_at_once(MessageChannelBuilder $tickets, bool $targetWithTenants, bool $insideHandler): void
    {
        $refusal = $this->refusalOfTheFirstSend();
        $sender = $this->sender(channels: [$tickets, PollableChannelConfiguration::create('tickets', RetryTemplateBuilder::fixedBackOff(1)->maxRetries(1))], handlers: [$refusal]);

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: $insideHandler);

        $this->assertSame(0, $refusal->left);
        $this->assertOnlyTheTargetTenantArrived($tickets, $targetWithTenants);
    }

    #[DataProvider('channelsSendingAgain')]
    public function test_only_the_target_tenant_leaves_with_a_delayed_retry_of_a_refused_message(MessageChannelBuilder $tickets, bool $targetWithTenants, bool $insideHandler): void
    {
        $refusal = $this->refusalOfTheFirstSend();
        $sender = $this->sender(
            channels: [$tickets, $this->delayedRetry(), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('errors')],
            handlers: [$refusal],
        );

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: $insideHandler);

        $this->assertSame(0, $refusal->left);
        $this->assertOnlyTheTargetTenantArrived($tickets, $targetWithTenants);
    }

    #[DataProvider('channelsSendingAgain')]
    public function test_only_the_target_tenant_leaves_with_a_replay_of_a_refused_message_by_a_process_without_a_tenant(MessageChannelBuilder $tickets, bool $targetWithTenants, bool $insideHandler): void
    {
        $refusal = $this->refusalOfTheFirstSend();
        $sender = $this->sender(
            channels: [
                $tickets,
                PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('dbal_dead_letter'),
                DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection'),
            ],
            handlers: [$refusal],
        );
        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: $insideHandler);
        $deadLetter = $sender->getGateway(DeadLetterGateway::class);
        $stored = $deadLetter->show($deadLetter->list(10, 0)[0]->getMessageId())->getHeaders();

        $deadLetter->replayAll();

        $this->assertSame('tenant_b', $stored->get('tenant'));
        $this->assertSame('["tenant"]', $stored->get(DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE));
        $this->assertSame(0, $deadLetter->count());
        $this->assertOnlyTheTargetTenantArrived($tickets, $targetWithTenants);
    }

    public function test_replay_by_a_process_of_another_tenant_stores_the_message_for_the_tenant_of_the_sender(): void
    {
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $sender = $this->sender(
            channels: [
                $tickets,
                PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('dbal_dead_letter'),
                DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection'),
            ],
            handlers: [$this->refusalOfTheFirstSend()],
        );
        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: false);

        $sender->runConsoleCommand('ecotone:deadletter:replay-all', ['header' => ['tenant:tenant_a']]);

        $this->assertOnlyTheTargetTenantArrived($tickets, targetWithTenants: true);
    }

    public function test_refused_message_waits_in_the_dead_letter_of_the_tenant_of_the_sender(): void
    {
        $sender = $this->sender(channels: [
            SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')),
            PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('dbal_dead_letter'),
        ]);

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: false);

        $storedFor = fn (ConnectionFactory $connection): int => $this->service(serviceName: 'billing', handlers: [], extensionObjects: [], services: [DbalConnectionFactory::class => $connection])
            ->getGateway(DeadLetterGateway::class)->count();
        $this->assertSame([0, 1], [$storedFor($this->connectionForTenantA()), $storedFor($this->connectionForTenantB())]);
    }

    public function test_handler_of_an_error_queue_of_the_sender_runs_for_the_tenant_of_the_sender(): void
    {
        $failedMessages = $this->failedMessages('tenant');
        $sender = $this->sender(
            channels: [
                SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')),
                SimpleMessageChannelBuilder::createQueueChannel('errors'),
                PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('errors'),
            ],
            handlers: [$failedMessages],
        );

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_a', insideHandler: false, targetTenant: 'tenant_b');
        $sender->run('failed_messages', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['tenant_a', 'tenant_a']], $failedMessages->tenants);
    }

    public function test_tenant_of_the_sender_is_not_in_the_logs_of_a_refused_message(): void
    {
        $logger = new class () extends AbstractLogger {
            public array $lines = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = [(string) $message, $context];
            }
        };
        $sender = $this->sender(
            channels: [SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')],
            handlers: [$this->refusedMessages()],
            services: ['logger' => $logger],
        );

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: false);

        $linesOfTheRefusal = array_values(array_filter($logger->lines, static fn (array $line): bool => str_contains($line[0], 'Error Channel')));
        $this->assertCount(2, $linesOfTheRefusal);
        foreach ($linesOfTheRefusal as [$text, $context]) {
            $this->assertArrayNotHasKey('tenant', $context);
        }
        $this->assertStringNotContainsString('keptInThisService', implode("\n", array_map(static fn (array $line): string => $line[0] . implode(',', array_keys($line[1])), $logger->lines)));
    }

    public function test_message_the_handler_of_a_refused_message_sends_has_the_tenant_but_not_the_mark(): void
    {
        $reports = new class () {
            public array $headers = [];

            #[InternalHandler('refused')]
            public function report(string $ticket, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('ticket.refused', $ticket);
            }

            #[EventHandler('ticket.refused')]
            public function reported(#[Headers] array $headers): void
            {
                $this->headers[] = $headers;
            }
        };
        $sender = $this->sender(
            channels: [SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')],
            handlers: [$reports],
        );

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: false);

        $this->assertSame(['tenant_b'], array_column($reports->headers, 'tenant'));
        $this->assertArrayNotHasKey(DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE, $reports->headers[0]);
    }

    #[DataProvider('channelsBetweenTheServices')]
    public function test_headers_another_service_should_have_kept_are_dropped_on_receipt(MessageChannelBuilder $channel): void
    {
        [$receiver, $tickets] = $this->receiver([$channel]);

        $this->sendTicketWithHeadersOfTheSender($channel);
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', 'south', 'south']], $tickets->handled);
        $this->assertArrayNotHasKey('region', $tickets->headers[0]);
        $this->assertArrayNotHasKey(DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE, $tickets->headers[0]);
    }

    public function test_service_without_tenants_drops_the_headers_another_service_should_have_kept(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        [$receiver, $tickets] = $this->receiverWithoutTenants($channel, 'tenant_a');

        $this->sendTicketWithHeadersOfTheSender($channel);
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', null]], $tickets->handled);
        $this->assertArrayNotHasKey('region', $tickets->headers[0]);
        $this->assertArrayNotHasKey(DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE, $tickets->headers[0]);
    }

    public static function waysToHandInAMessage(): iterable
    {
        yield 'distribute' => [static fn (DistributionEntrypoint $entrypoint, array $metadata) => $entrypoint->distribute(payload: 'printer', metadata: $metadata, payloadType: 'command', routingKey: 'ticket.register', mediaType: 'text/plain')];
        yield 'distributeMessage' => [static fn (DistributionEntrypoint $entrypoint, array $metadata) => $entrypoint->distributeMessage(payload: 'printer', metadata: [...$metadata, DistributedBusHeader::DISTRIBUTED_PAYLOAD_TYPE => 'command', DistributedBusHeader::DISTRIBUTED_ROUTING_KEY => 'ticket.register'], mediaType: 'text/plain')];
    }

    #[DataProvider('waysToHandInAMessage')]
    public function test_headers_another_service_should_have_kept_are_dropped_from_a_message_received_by_hand(callable $handIn): void
    {
        [$receiver, $tickets] = $this->receiver([SimpleMessageChannelBuilder::createQueueChannel('tickets')]);
        $refusal = null;

        $handIn($receiver->getGateway(DistributionEntrypoint::class), [...$this->headersTheSenderShouldHaveKept(), DistributedBusHeader::DISTRIBUTED_TARGET_TENANT => 'south']);
        try {
            $handIn($receiver->getGateway(DistributionEntrypoint::class), $this->headersTheSenderShouldHaveKept());
        } catch (Exception $exception) {
            $refusal = $exception->getCode();
        }

        $this->assertSame([['printer', 'south', 'south']], $tickets->handled);
        $this->assertSame(DatabaseErrorCode::MultiTenantHeaderMissing->value, $refusal);
        $this->assertArrayNotHasKey('region', $tickets->headers[0]);
        $this->assertArrayNotHasKey(DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE, $tickets->headers[0]);
    }

    #[DataProvider('waysToHandInAMessage')]
    public function test_service_without_tenants_drops_the_headers_another_service_should_have_kept_from_a_message_received_by_hand(callable $handIn): void
    {
        [$receiver, $tickets] = $this->receiverWithoutTenants(SimpleMessageChannelBuilder::createQueueChannel('tickets'), 'tenant_a');

        $handIn($receiver->getGateway(DistributionEntrypoint::class), $this->headersTheSenderShouldHaveKept());

        $this->assertSame([['printer', null]], $tickets->handled);
        $this->assertArrayNotHasKey('region', $tickets->headers[0]);
        $this->assertArrayNotHasKey(DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE, $tickets->headers[0]);
    }

    public static function namesOfATenantHeaderLikeThoseOfTheFramework(): iterable
    {
        foreach (['_tenant', 'ecotone_tenant', 'ecotone.tenant', 'ecotoneTenant'] as $tenantHeaderName) {
            yield "{$tenantHeaderName}, sent outside a handler" => [$tenantHeaderName, false];
            yield "{$tenantHeaderName}, sent inside a handler" => [$tenantHeaderName, true];
        }
    }

    #[DataProvider('namesOfATenantHeaderLikeThoseOfTheFramework')]
    public function test_tenant_of_the_sender_stays_in_its_service_when_its_header_is_named_like_one_of_the_framework(string $tenantHeaderName, bool $insideHandler): void
    {
        $deadLetter = DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection');
        $sent = new class () {
            public array $headers = [];

            #[ChannelInterceptor('tickets', precedence: -2000000)]
            public function take(#[Headers] array $headers): void
            {
                $this->headers[] = $headers;
            }
        };
        $refusing = $this->senderWithTenantHeader($tenantHeaderName, [], SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')), $deadLetter, PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('dbal_dead_letter'));
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $replaying = $this->senderWithTenantHeader($tenantHeaderName, [$sent], $tickets, $deadLetter);

        foreach ([$refusing, $replaying] as $sender) {
            $insideHandler
                ? $sender->sendCommandWithRouting(routingKey: 'relay', command: 'printer', metadata: [$tenantHeaderName => 'tenant_b', 'relayFor' => 'south'])
                : $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', metadata: [$tenantHeaderName => 'tenant_b'], targetTenant: 'south');
        }
        $replaying->getGateway(DeadLetterGateway::class)->replayAll();

        $this->assertSame(['south', 'south'], array_column($sent->headers, DistributedBusHeader::DISTRIBUTED_TARGET_TENANT));
        $this->assertSame([[], []], array_map(static fn (array $headers): array => array_intersect_key($headers, [$tenantHeaderName => true, DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE => true]), $sent->headers));
        [$receiver, $registered] = $this->receiverWithoutTenants($tickets, 'tenant_b');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->assertSame([['printer', null], ['printer', null]], $registered->handled);
    }

    private function senderWithTenantHeader(string $tenantHeaderName, array $handlers, object ...$extensionObjects): FlowTestSupport
    {
        $relay = new class () {
            #[CommandHandler('relay')]
            public function relay(string $ticket, DistributedBus $bus, #[Header('relayFor')] string $targetTenant): void
            {
                $bus->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: $ticket, targetTenant: $targetTenant);
            }
        };

        return $this->service(
            serviceName: 'billing',
            handlers: [$relay, ...$handlers],
            extensionObjects: [
                ...$extensionObjects,
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets'),
                MultiTenantConfiguration::create(tenantHeaderName: $tenantHeaderName, tenantToConnectionMapping: ['tenant_a' => 'connection_a', 'tenant_b' => 'connection_b']),
            ],
            services: $this->connections(),
        );
    }

    public static function marksThatAreNoListOfApplicationHeaders(): iterable
    {
        yield 'no JSON' => ['tenant'];
        yield 'a number' => ['7'];
        yield 'a list of lists' => ['[["tenant"],7,null]'];
        yield 'headers of the framework' => [json_encode([MessageHeaders::MESSAGE_ID, MessageHeaders::CONTENT_TYPE, MessageHeaders::ROUTING_SLIP, MessageHeaders::EVENT_AGGREGATE_ID, MessageHeaders::EVENT_STREAM_NAME, MessageHeaders::REVISION, DistributedBusHeader::DISTRIBUTED_TARGET_TENANT, DistributedBusHeader::DISTRIBUTED_PAYLOAD_TYPE, DistributedBusHeader::DISTRIBUTED_ROUTING_KEY])];
    }

    #[DataProvider('marksThatAreNoListOfApplicationHeaders')]
    public function test_mark_that_is_no_list_of_application_headers_breaks_nothing(string $mark): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        $this->service(
            serviceName: 'billing',
            handlers: [],
            extensionObjects: [$channel, DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets')],
            services: [DbalConnectionFactory::class => $this->connectionForTenantA()],
        )->getDistributedBus()->sendCommand(
            targetServiceName: 'ticket_service',
            routingKey: 'ticket.register',
            command: 'printer',
            metadata: [MessageHeaders::EVENT_AGGREGATE_ID => '7', MessageHeaders::EVENT_STREAM_NAME => 'tickets', DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE => $mark],
            targetTenant: 'south',
        );
        [$receiver, $tickets] = $this->receiver([$channel]);

        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['printer', 'south', 'south']], $tickets->handled);
        $this->assertSame(['7', 'tickets'], [$tickets->headers[0][MessageHeaders::EVENT_AGGREGATE_ID] ?? null, $tickets->headers[0][MessageHeaders::EVENT_STREAM_NAME] ?? null]);
        $this->assertArrayNotHasKey(DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE, $tickets->headers[0]);
    }

    private function headersTheSenderShouldHaveKept(): array
    {
        return ['customer' => 'north', 'region' => 'east', DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE => '["customer","region"]'];
    }

    public function test_neither_the_tenant_of_the_sender_nor_the_mark_reaches_the_handler_of_a_direct_channel(): void
    {
        $tickets = new class () {
            public array $headers = [];

            #[InternalHandler('tickets')]
            public function take(#[Headers] array $headers): void
            {
                $this->headers[] = $headers;
            }
        };
        $sender = $this->sender(channels: [SimpleMessageChannelBuilder::createDirectMessageChannel('tickets')], handlers: [$tickets]);

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: false);
        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: true);

        $this->assertSame(['south', 'south'], array_column($tickets->headers, DistributedBusHeader::DISTRIBUTED_TARGET_TENANT));
        $this->assertSame([], [...array_column($tickets->headers, 'tenant'), ...array_column($tickets->headers, DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE)]);
    }

    public static function waysToSend(): iterable
    {
        yield 'event' => [static fn (DistributedBus $bus) => $bus->publishEvent(routingKey: 'invoice.paid', event: 'printer', metadata: ['tenant' => 'tenant_b'], targetTenant: 'south')];
        yield 'message' => [static fn (DistributedBus $bus) => $bus->sendMessage(targetServiceName: 'ticket_service', routingKey: 'ticket.check', payload: 'printer', metadata: ['tenant' => 'tenant_b'], targetTenant: 'south')];
    }

    #[DataProvider('waysToSend')]
    public function test_refused_event_or_message_has_the_tenant_of_the_sender_again(callable $send): void
    {
        $refused = $this->refusedMessages();
        $sender = $this->sender(
            channels: [SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')],
            handlers: [$refused],
        );

        $send($sender->getDistributedBus());

        $this->assertSame([['printer', 'tenant_b', '["tenant"]', 'south']], $refused->messages);
    }

    public function test_refused_reply_has_the_tenant_of_the_answering_service(): void
    {
        $refused = new class () {
            public array $tenants = [];

            #[InternalHandler('refused')]
            public function take(#[Headers] array $headers, #[Reference] MultiTenantConnectionFactory $tenants): void
            {
                $this->tenants[] = [$headers['customer'] ?? null, $tenants->currentActiveTenant()];
            }
        };
        $tickets = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        $requester = $this->service(
            serviceName: 'billing',
            handlers: [],
            extensionObjects: [$tickets, DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets')],
            services: [DbalConnectionFactory::class => $this->connectionForTenantA()],
        );
        [$receiver] = $this->receiver(
            channels: [
                $tickets,
                SimpleMessageChannelBuilder::create('replies', ChannelRefusingSends::always('replies')),
                PollableChannelConfiguration::neverRetry('replies')->withErrorChannel('refused'),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'billing', channelName: 'replies'),
            ],
            handlers: [$refused],
        );

        $requester->getDistributedBus()->sendMessage(targetServiceName: 'ticket_service', routingKey: 'ticket.check', payload: 'printer', replyRoutingKey: 'ticket.checked', targetTenant: 'south');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['south', 'south']], $refused->tenants);
    }

    public static function notesOfTheSender(): iterable
    {
        yield 'channel with tenants' => [DbalBackedMessageChannelBuilder::create('notes')];
        yield 'channel without tenants' => [SimpleMessageChannelBuilder::createQueueChannel('notes')];
    }

    #[DataProvider('notesOfTheSender')]
    public function test_message_sent_with_every_header_of_a_refused_message_has_the_tenant_but_not_the_mark(MessageChannelBuilder $channel): void
    {
        $notes = new class () {
            public array $headers = [];

            #[InternalHandler('refused')]
            public function take(string $ticket, #[Headers] array $headers, #[Reference] CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting(routingKey: 'note.take', command: $ticket, metadata: $headers);
            }

            #[Asynchronous('notes')]
            #[CommandHandler('note.take', endpointId: 'take_note')]
            public function note(string $ticket, #[Headers] array $headers): void
            {
                $this->headers[] = $headers;
            }
        };
        $sender = $this->sender(
            channels: [$channel, SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')],
            handlers: [$notes],
        );

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: false);
        $sender->run('notes', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame(['tenant_b'], array_column($notes->headers, 'tenant'));
        $this->assertArrayNotHasKey(DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE, $notes->headers[0]);
    }

    public function test_replay_refused_again_keeps_the_message_when_its_error_handler_sends_a_command_in_a_process_of_another_tenant(): void
    {
        $reports = new class () {
            public int $reported = 0;

            #[InternalHandler('refused')]
            public function report(string $ticket, #[Reference] CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting(routingKey: 'ticket.report', command: $ticket);
            }

            #[CommandHandler('ticket.report')]
            public function reported(string $ticket): void
            {
                $this->reported++;
            }
        };
        $sharedDeadLetter = DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection');
        $channel = SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets'));
        $storing = $this->sender(channels: [$channel, $sharedDeadLetter, PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('dbal_dead_letter')]);
        $this->registerTicketFor(sender: $storing, tenant: 'tenant_b', insideHandler: false);
        $reporting = $this->sender(channels: [$channel, $sharedDeadLetter, PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')], handlers: [$reports]);
        $refusal = null;

        try {
            $reporting->runConsoleCommand('ecotone:deadletter:replay-all', ['header' => ['tenant:tenant_a']]);
        } catch (Exception $exception) {
            $refusal = $exception->getMessage();
        }

        $this->assertSame(['Broker refused the message', 0], [$refusal, $reports->reported]);
        $this->assertSame(1, $storing->getGateway(DeadLetterGateway::class)->count());
    }

    public static function headersOfAChannel(): iterable
    {
        yield 'the headers a distributed message needs' => ['routingSlip,contentType,__TypeId__,ecotone_retry_number,ecotone.distributed.*', [['printer', 'south', 'south']]];
        yield 'without the content type' => ['routingSlip,ecotone.distributed.*', []];
        yield 'without the routing slip' => ['contentType,ecotone.distributed.*', []];
    }

    #[DataProvider('headersOfAChannel')]
    public function test_channel_that_lists_its_headers_lists_those_of_a_distributed_message(string $headerMapping, array $handled): void
    {
        $channel = DbalBackedMessageChannelBuilder::create('tickets')->withHeaderMapping($headerMapping);
        $this->registerTicketFor(sender: $this->sender(channels: [$channel]), tenant: 'tenant_b', insideHandler: false);
        [$receiver, $tickets] = $this->receiver([$channel]);

        try {
            $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        } catch (Exception) {
        }

        $this->assertSame($handled, $tickets->handled);
    }

    public static function dynamicChannelsToAnotherService(): iterable
    {
        $inner = [
            'channels with tenants' => [static fn (string $name): MessageChannelBuilder => DbalBackedMessageChannelBuilder::create($name), true],
            'channels without tenants' => [static fn (string $name): MessageChannelBuilder => DbalBackedMessageChannelBuilder::create($name, 'shared_connection'), false],
        ];
        $dynamic = [
            'round robin' => [DynamicMessageChannelBuilder::createRoundRobin('tickets', ['tickets_a'])],
            'nested' => [DynamicMessageChannelBuilder::createRoundRobin('tickets', ['tickets_inside']), DynamicMessageChannelBuilder::createRoundRobin('tickets_inside', ['tickets_a'])],
            'strategy of the application' => [DynamicMessageChannelBuilder::createRoundRobin('tickets', ['tickets_a'])->withCustomSendingStrategy('channel_of_ticket')],
            'chosen by the tenant of the sender' => [DynamicMessageChannelBuilder::createWithHeaderBasedStrategy('tickets', 'tenant', ['tenant_b' => 'tickets_a'])],
        ];
        foreach ($inner as $innerName => [$channel, $withTenants]) {
            foreach ($dynamic as $dynamicName => $channels) {
                foreach (['outside a handler' => false, 'inside a handler' => true] as $place => $insideHandler) {
                    yield "{$dynamicName}, {$innerName}, {$place}" => [$channels, $channel, $withTenants ? 'tenant_b' : 'tenant_a', $insideHandler];
                }
            }
        }
    }

    #[DataProvider('dynamicChannelsToAnotherService')]
    public function test_only_the_target_tenant_leaves_through_a_dynamic_channel(array $dynamicChannels, Closure $channel, string $databaseOf, bool $insideHandler): void
    {
        $broker = new class () {
            public array $headers = [];

            #[ChannelInterceptor('tickets_a', precedence: -2000000)]
            public function take(#[Headers] array $headers): void
            {
                $this->headers[] = [$headers[DistributedBusHeader::DISTRIBUTED_TARGET_TENANT] ?? null, $headers['tenant'] ?? null, $headers[DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE] ?? null];
            }
        };
        $this->registerTicketFor(sender: $this->sender(channels: [...$dynamicChannels, $channel('tickets_a')], handlers: [$this->channelOfTicket(), $broker]), tenant: 'tenant_b', insideHandler: $insideHandler);
        [$receiver, $tickets] = $this->receiverWithoutTenants(DbalBackedMessageChannelBuilder::create('tickets_a'), $databaseOf);
        $receiver->run('tickets_a', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['south', null, null]], $broker->headers);
        $this->assertSame([['printer', null]], $tickets->handled);
    }

    #[DataProvider('dynamicChannelsToAnotherService')]
    public function test_message_refused_behind_a_dynamic_channel_has_the_tenant_of_the_sender_again(array $dynamicChannels, Closure $channel, string $databaseOf, bool $insideHandler): void
    {
        $refused = $this->refusedMessages();
        $sender = $this->sender(
            channels: [...$dynamicChannels, SimpleMessageChannelBuilder::create('tickets_a', ChannelRefusingSends::always('tickets_a')), PollableChannelConfiguration::neverRetry('tickets_a')->withErrorChannel('refused')],
            handlers: [$refused, $this->channelOfTicket()],
        );

        $this->registerTicketFor(sender: $sender, tenant: 'tenant_b', insideHandler: $insideHandler);

        $this->assertSame([['printer', 'tenant_b', '["tenant"]']], array_map(static fn (array $message): array => array_slice($message, 0, 3), $refused->messages));
    }

    private function channelOfTicket(): object
    {
        return new class () {
            #[InternalHandler('channel_of_ticket')]
            public function decide(): string
            {
                return 'tickets_a';
            }
        };
    }

    public static function mappingsOfAServiceThatRetries(): iterable
    {
        yield 'with the number of the retry' => ['routingSlip,contentType,__TypeId__,ecotone_retry_number,ecotone.distributed.*', 3];
        yield 'without the number of the retry' => ['routingSlip,contentType,ecotone.distributed.*', 6];
    }

    #[DataProvider('mappingsOfAServiceThatRetries')]
    public function test_message_that_always_fails_ends_its_retries_when_the_channel_lists_their_number(string $headerMapping, int $deliveries): void
    {
        $channel = DbalBackedMessageChannelBuilder::create('tickets')->withHeaderMapping($headerMapping);
        $this->registerTicketFor(sender: $this->sender(channels: [$channel]), tenant: 'tenant_b', insideHandler: false);
        [$receiver, $tickets] = $this->receiver(channels: [$channel, ErrorHandlerConfiguration::createWithDeadLetterChannel('errors', RetryTemplateBuilder::fixedBackOff(1000)->maxRetries(2), 'dbal_dead_letter')], errorChannel: 'errors');
        $tickets->failures = 100;

        for ($run = 1; $run <= 6; $run++) {
            $receiver->run('tickets', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));
            $receiver->advanceTimeBy(Duration::seconds(10));
        }

        $this->assertSame($deliveries, 100 - $tickets->failures);
    }

    private function sendTicketWithHeadersOfTheSender(MessageChannelBuilder $channel): void
    {
        $sender = $this->service(
            serviceName: 'billing',
            handlers: [],
            extensionObjects: [$channel, DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets')],
            services: [DbalConnectionFactory::class => $this->connectionForTenantA(), 'shared_connection' => $this->connectionForTenantA()],
        );

        $sender->getDistributedBus()->sendCommand(
            targetServiceName: 'ticket_service',
            routingKey: 'ticket.register',
            command: 'printer',
            metadata: $this->headersTheSenderShouldHaveKept(),
            targetTenant: 'south',
        );
    }

    private function registerTicketFor(FlowTestSupport $sender, string $tenant, bool $insideHandler, string $targetTenant = 'south'): void
    {
        if ($insideHandler) {
            $sender->sendCommandWithRouting(routingKey: 'relay', command: 'printer', metadata: ['tenant' => $tenant, 'relayFor' => $targetTenant]);

            return;
        }

        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', metadata: ['tenant' => $tenant], targetTenant: $targetTenant);
    }

    private function assertOnlyTheTargetTenantArrived(MessageChannelBuilder $channel, bool $targetWithTenants): void
    {
        $received = [];
        foreach ($targetWithTenants ? ['tenant_a', 'tenant_b'] : ['tenant_b'] as $tenant) {
            [$receiver, $tickets] = $this->receiverWithoutTenants($channel, $tenant);
            $receiver->advanceTimeBy(Duration::seconds(10));
            $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
            foreach ($tickets->headers as $headers) {
                $received[] = [$tenant, $headers['tenant'] ?? null, $headers[DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE] ?? null, $headers[DistributedBusHeader::DISTRIBUTED_TARGET_TENANT] ?? null];
            }
        }

        $this->assertSame([['tenant_b', null, null, 'south']], $received);
    }

    private function failedMessages(string $tenantHeaderName): object
    {
        return new class ($tenantHeaderName) {
            public array $tenants = [];

            public function __construct(private string $tenantHeaderName)
            {
            }

            #[InternalHandler(inputChannelName: 'errors', endpointId: 'failed_messages')]
            public function take(#[Headers] array $headers, #[Reference] MultiTenantConnectionFactory $tenants): void
            {
                $this->tenants[] = [$headers[$this->tenantHeaderName] ?? null, $tenants->hasActiveTenant() ? $tenants->currentActiveTenant() : null];
            }
        };
    }

    private function refusedMessages(): object
    {
        return new class () {
            public array $messages = [];

            #[InternalHandler('refused')]
            public function take(string $ticket, #[Headers] array $headers): void
            {
                $this->messages[] = [$ticket, $headers['tenant'] ?? null, $headers[DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE] ?? null, $headers[DistributedBusHeader::DISTRIBUTED_TARGET_TENANT] ?? null];
            }
        };
    }

    private function refusalOfTheFirstSend(): object
    {
        return new class () {
            public int $left = 1;

            #[ChannelInterceptor('tickets', precedence: -10)]
            public function refuse(): void
            {
                if ($this->left > 0) {
                    $this->left--;

                    throw new RuntimeException('Channel refused the message');
                }
            }
        };
    }

    private function failureOfAnEndpoint(): object
    {
        return new class () {
            public int $left = 1;

            #[Around(pointcut: AsynchronousRunningEndpoint::class)]
            public function fail(MethodInvocation $invocation): mixed
            {
                if ($this->left > 0) {
                    $this->left--;

                    throw new RuntimeException('Sending failed');
                }

                return $invocation->proceed();
            }
        };
    }

    private function delayedRetry(): ErrorHandlerConfiguration
    {
        return ErrorHandlerConfiguration::create('errors', RetryTemplateBuilder::fixedBackOff(1000)->maxRetries(2));
    }

    private function sender(array $channels, ?string $asynchronousChannel = null, array $handlers = [], ?string $errorChannel = null, array $services = []): FlowTestSupport
    {
        $relay = new class () {
            #[CommandHandler('relay')]
            public function relay(string $ticket, DistributedBus $bus, #[Header('relayFor')] string $targetTenant): void
            {
                $bus->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: $ticket, targetTenant: $targetTenant);
            }

            #[CommandHandler('relay.batch')]
            public function relayBatch(string $ticket, DistributedBus $bus): void
            {
                $bus->convertAndSendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: BatchMessage::constructEmpty()->append($ticket, ['tenant' => 'tenant_a']), targetTenant: 'south');
            }
        };
        $serviceMap = DistributedServiceMap::initialize()
            ->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets')
            ->withEventMapping(channelName: 'tickets', subscriptionKeys: ['invoice.*']);
        if (in_array('mails', array_map(static fn (object $channel): string => $channel instanceof MessageChannelBuilder ? $channel->getMessageChannelName() : '', $channels), true)) {
            $serviceMap = $serviceMap->withEventMapping(channelName: 'mails', subscriptionKeys: ['invoice.*']);
        }

        return $this->service(
            serviceName: 'billing',
            handlers: [$relay, ...$handlers],
            extensionObjects: [
                ...$channels,
                $asynchronousChannel === null ? $serviceMap : $serviceMap->withAsynchronousChannel($asynchronousChannel),
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'connection_a', 'tenant_b' => 'connection_b']),
            ],
            services: [...$this->connections(), ...$services],
            errorChannel: $errorChannel,
        );
    }

    private function receiver(array $channels, string $tenantHeaderName = 'customer', string $serviceName = 'ticket_service', ?string $errorChannel = null, bool $instantRetries = false, ?string $defaultConnection = null, array $handlers = []): array
    {
        $tickets = $this->tickets();
        $tickets->tenantHeaderName = $tenantHeaderName;
        $mapping = ['north' => 'connection_a', 'south' => 'connection_b', '7' => 'connection_b'];

        return [$this->service(
            serviceName: $serviceName,
            handlers: [$tickets, ...$handlers],
            extensionObjects: [
                ...$channels,
                $defaultConnection === null
                    ? MultiTenantConfiguration::create(tenantHeaderName: $tenantHeaderName, tenantToConnectionMapping: $mapping)
                    : MultiTenantConfiguration::createWithDefaultConnection(tenantHeaderName: $tenantHeaderName, tenantToConnectionMapping: $mapping, defaultConnectionName: $defaultConnection),
            ],
            services: $this->connections(),
            errorChannel: $errorChannel,
            instantRetries: $instantRetries,
        ), $tickets];
    }

    private function receiverWithoutTenants(MessageChannelBuilder $channel, string $databaseOf): array
    {
        $tickets = new class () {
            public array $handled = [];
            public array $headers = [];

            #[Distributed]
            #[CommandHandler('ticket.register')]
            public function register(string $ticket, #[Headers] array $headers): void
            {
                $this->handled[] = [$ticket, $headers['customer'] ?? null];
                $this->headers[] = $headers;
            }
        };

        return [$this->service(
            serviceName: 'ticket_service',
            handlers: [$tickets],
            extensionObjects: [$channel],
            services: [DbalConnectionFactory::class => $databaseOf === 'tenant_a' ? $this->connectionForTenantA() : $this->connectionForTenantB()],
        ), $tickets];
    }

    private function tickets(): object
    {
        return new class () {
            public array $handled = [];
            public array $headers = [];
            public string $tenantHeaderName = 'customer';
            public int $failures = 0;
            public mixed $duringHandling = null;

            #[Distributed]
            #[CommandHandler('ticket.register')]
            public function register(string $ticket, #[Headers] array $headers, ?MultiTenantConnectionFactory $tenants): void
            {
                $this->handle(ticket: $ticket, headers: $headers, tenants: $tenants);
            }

            #[Distributed]
            #[EventHandler('invoice.paid')]
            public function invoicePaid(string $invoice, #[Headers] array $headers, ?MultiTenantConnectionFactory $tenants): void
            {
                $this->handle(ticket: $invoice, headers: $headers, tenants: $tenants);
            }

            #[Distributed]
            #[InternalHandler('ticket.check')]
            public function check(string $ticket, #[Headers] array $headers, ?MultiTenantConnectionFactory $tenants): string
            {
                $this->handle(ticket: $ticket, headers: $headers, tenants: $tenants);

                return 'checked';
            }

            private function handle(string $ticket, array $headers, ?MultiTenantConnectionFactory $tenants): void
            {
                if ($this->failures-- > 0) {
                    throw new RuntimeException('Registering the ticket failed');
                }
                if ($this->duringHandling !== null) {
                    ($this->duringHandling)($tenants);
                }
                $this->handled[] = [$ticket, $headers[$this->tenantHeaderName] ?? null, $tenants?->currentActiveTenant()];
                $this->headers[] = $headers;
            }
        };
    }

    private function service(string $serviceName, array $handlers, array $extensionObjects, array $services, ?string $errorChannel = null, bool $instantRetries = false): FlowTestSupport
    {
        $configuration = ServiceConfiguration::createWithDefaults()->withServiceName($serviceName);
        $service = $this->bootstrapFlowTesting(
            classesToResolve: array_map(static fn (object $handler): string => $handler::class, $handlers),
            containerOrAvailableServices: [...$handlers, ...$services],
            extensionObjects: [...$extensionObjects, $errorChannel === null ? $configuration : $configuration->withDefaultErrorChannel($errorChannel)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries($instantRetries),
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $service->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        return $service;
    }

    private function connections(): array
    {
        return ['connection_a' => $this->connectionForTenantA(), 'connection_b' => $this->connectionForTenantB(), 'shared_connection' => $this->connectionForTenantA()];
    }
}
