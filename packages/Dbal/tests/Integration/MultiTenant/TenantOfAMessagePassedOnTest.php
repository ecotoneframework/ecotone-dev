<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\MultiTenant;

use Closure;
use DateTimeImmutable;
use Ecotone\Api\Attribute\AddHeader;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Payload;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\RemoveHeader;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Gateway\ConsoleCommandRunner;
use Ecotone\Test\ChannelRefusingSends;
use Ecotone\Test\LicenceTesting;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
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
final class TenantOfAMessagePassedOnTest extends DbalMessagingTestCase
{
    public static function sendsWithoutTheNamedTenant(): iterable
    {
        foreach (['without a default connection' => false, 'beside a default connection' => true] as $connection => $withDefaultConnection) {
            yield "outside a handler, {$connection}" => [false, $withDefaultConnection];
            yield "inside a handler, {$connection}" => [true, $withDefaultConnection];
        }
    }

    #[DataProvider('sendsWithoutTheNamedTenant')]
    public function test_caller_gets_the_refusal_of_a_message_whose_tenant_an_interceptor_took_away(bool $insideHandler, bool $withDefaultConnection): void
    {
        $interceptor = new class () {
            #[ChannelInterceptor('tickets', precedence: 3000, changeHeaders: true)]
            public function withoutTenant(): array
            {
                return ['tenant' => null];
            }
        };
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $sender = $this->sender(
            extensionObjects: [$tickets, $this->sharedDeadLetter(), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('dbal_dead_letter')],
            handlers: [$interceptor],
            withDefaultConnection: $withDefaultConnection,
        );

        $refusal = $this->refusalOf(fn () => $this->registerTicket($sender, $insideHandler));

        $this->assertSame(DatabaseErrorCode::MultiTenantHeaderMissing->value, $refusal?->getCode());
        $this->assertStringContainsString('was taken away', (string) $refusal?->getMessage());
        $this->assertStringNotContainsString('createWithDefaultConnection', (string) $refusal?->getMessage());
        $this->assertSame([], $this->arrivedIn($tickets));
        $this->assertSame(0, $sender->getGateway(DeadLetterGateway::class)->count());
    }

    public static function connectionsOfTheSender(): iterable
    {
        yield 'without a default connection' => [false];
        yield 'beside a default connection' => [true];
    }

    #[DataProvider('connectionsOfTheSender')]
    public function test_message_a_consumer_of_an_error_queue_passes_on_without_its_tenant_goes_to_the_dead_letter_of_that_consumer(bool $withDefaultConnection): void
    {
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $sender = $this->sender(
            extensionObjects: [
                $tickets,
                SimpleMessageChannelBuilder::createQueueChannel('errors'),
                $this->sharedDeadLetter(),
                PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('errors'),
                PollingMetadata::create('pass_on')->withErrorChannelName('dbal_dead_letter'),
            ],
            handlers: [$this->refusalOfTheFirstSend(), $this->consumerPassingOnWithoutTenant()],
            withDefaultConnection: $withDefaultConnection,
        );
        $this->registerTicket($sender, insideHandler: false);

        $sender->run('pass_on', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));

        $deadLetter = $sender->getGateway(DeadLetterGateway::class);
        $this->assertSame([], $this->arrivedIn($tickets));
        $this->assertSame(1, $deadLetter->count());
        $message = $deadLetter->show($deadLetter->list(10, 0)[0]->getMessageId());
        $this->assertSame(['printer', 'tenant_b'], [$message->getPayload(), $message->getHeaders()->get('tenant')]);
    }

    public function test_message_a_consumer_of_an_error_queue_passes_on_without_its_tenant_returns_to_that_queue(): void
    {
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $errors = SimpleMessageChannelBuilder::createQueueChannel('errors', finalFailureStrategy: FinalFailureStrategy::RELEASE);
        $extensionObjects = [$tickets, $errors, PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('errors')];
        $sender = $this->sender(extensionObjects: $extensionObjects, handlers: [$this->refusalOfTheFirstSend(), $this->consumerPassingOnWithoutTenant()]);
        $errorsLeft = new class () {
            public array $messages = [];

            #[InternalHandler(inputChannelName: 'errors', endpointId: 'errors_left')]
            public function take(string $ticket, #[Headers] array $headers): void
            {
                $this->messages[] = [$ticket, $headers['tenant'] ?? null];
            }
        };
        $this->registerTicket($sender, insideHandler: false);

        $refusal = $this->refusalOf(static fn () => $sender->run('pass_on', ExecutionPollingMetadata::createWithTestingSetup()));
        $this->sender(extensionObjects: $extensionObjects, handlers: [$errorsLeft])->run('errors_left', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame(DatabaseErrorCode::MultiTenantHeaderMissing->value, $refusal?->getCode());
        $this->assertSame([], $this->arrivedIn($tickets));
        $this->assertSame([['printer', 'tenant_b']], $errorsLeft->messages);
    }

    public function test_message_passed_on_without_its_tenant_in_a_process_of_another_tenant_is_not_stored_for_that_one(): void
    {
        $handler = new class () {
            #[InternalHandler('refused', outputChannelName: 'later')]
            #[RemoveHeader('tenant')]
            public function passOn(string $ticket): string
            {
                return $ticket;
            }
        };
        $tickets = SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets'));
        $later = DbalBackedMessageChannelBuilder::create('later');
        $storing = $this->sender(extensionObjects: [$tickets, $this->sharedDeadLetter(), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('dbal_dead_letter')]);
        $this->registerTicket($storing, insideHandler: false);
        $passingOn = $this->sender(extensionObjects: [$tickets, $later, $this->sharedDeadLetter(), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')], handlers: [$handler]);

        $refusal = $this->refusalOf(static fn () => $passingOn->runConsoleCommand('ecotone:deadletter:replay-all', ['header' => ['tenant:tenant_a']]));

        $this->assertSame('Broker refused the message', $refusal?->getMessage());
        $this->assertSame([], $this->arrivedIn($later));
        $this->assertSame(1, $storing->getGateway(DeadLetterGateway::class)->count());
    }

    public static function replaysOfAMessageKeptWithoutItsTenant(): iterable
    {
        yield 'console command for one message' => [static fn (FlowTestSupport $sender, string $messageId) => $sender->runConsoleCommand('ecotone:deadletter:replay', ['messageId' => $messageId, 'header' => ['tenant:tenant_b']]), true];
        yield 'console command for all messages' => [static fn (FlowTestSupport $sender, string $messageId) => $sender->runConsoleCommand('ecotone:deadletter:replay-all', ['header' => ['tenant:tenant_b']]), true];
        yield 'console command run by a handler' => [static fn (FlowTestSupport $sender, string $messageId) => $sender->sendCommandWithRouting(routingKey: 'replay', command: ['tenant:tenant_b'], metadata: ['tenant' => 'tenant_b']), true];
        yield 'console command without a tenant' => [static fn (FlowTestSupport $sender, string $messageId) => $sender->runConsoleCommand('ecotone:deadletter:replay-all', []), false];
        yield 'console command without a tenant, run by a handler of another one' => [static fn (FlowTestSupport $sender, string $messageId) => $sender->sendCommandWithRouting(routingKey: 'replay', command: [], metadata: ['tenant' => 'tenant_a']), false];
        yield 'dead letter gateway in a handler of another tenant' => [static fn (FlowTestSupport $sender, string $messageId) => $sender->sendCommandWithRouting(routingKey: 'replay.gateway', command: [], metadata: ['tenant' => 'tenant_a']), false];
    }

    #[DataProvider('replaysOfAMessageKeptWithoutItsTenant')]
    public function test_message_kept_without_its_tenant_is_stored_only_for_the_one_given_at_its_replay(Closure $replay, bool $isTenantGiven): void
    {
        $removing = new class () {
            #[InternalHandler(inputChannelName: 'errors', endpointId: 'pass_on', outputChannelName: 'tickets')]
            #[RemoveHeader('tenant')]
            public function passOn(string $ticket): string
            {
                return $ticket;
            }
        };
        $repaired = new class () {
            #[InternalHandler(inputChannelName: 'errors', endpointId: 'pass_on', outputChannelName: 'tickets')]
            public function passOn(string $ticket): string
            {
                return $ticket;
            }

            #[CommandHandler('replay')]
            public function replay(array $headers, #[Reference] ConsoleCommandRunner $console): void
            {
                $console->execute('ecotone:deadletter:replay-all', $headers === [] ? [] : ['header' => $headers]);
            }

            #[CommandHandler('replay.gateway')]
            public function replayOverTheGateway(#[Reference] DeadLetterGateway $deadLetter): void
            {
                $deadLetter->replayAll();
            }
        };
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $extensionObjects = [
            $tickets,
            SimpleMessageChannelBuilder::createQueueChannel('errors'),
            DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection')->withTransactionOnAsynchronousEndpoints(false)->withDeduplication(false),
            PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('errors'),
            PollingMetadata::create('pass_on')->withErrorChannelName('dbal_dead_letter'),
        ];
        $failing = $this->sender(extensionObjects: $extensionObjects, handlers: [$this->refusalOfTheFirstSend(), $removing]);
        $this->registerTicket($failing, insideHandler: false);
        $failing->run('pass_on', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $messageId = $failing->getGateway(DeadLetterGateway::class)->list(10, 0)[0]->getMessageId();
        $kept = $failing->getGateway(DeadLetterGateway::class)->show($messageId)->getHeaders();
        $sender = $this->sender(extensionObjects: $extensionObjects, handlers: [$repaired]);

        $refusal = $this->refusalOf(static function () use ($replay, $sender, $messageId): void {
            $replay($sender, $messageId);
            $sender->run('pass_on', ExecutionPollingMetadata::createWithTestingSetup());
        });

        $this->assertFalse($kept->containsKey('tenant'));
        $this->assertSame($isTenantGiven ? [['tenant_b', 'printer', null, null]] : [], $this->arrivedIn($tickets));
        $this->assertSame($isTenantGiven ? null : DatabaseErrorCode::MultiTenantHeaderMissing->value, $refusal?->getCode());
        $this->assertStringContainsString($isTenantGiven ? '' : 'ecotone:deadletter:replay <messageId> --header=tenant:<tenant>', (string) $refusal?->getMessage());
    }

    public static function waysBackToTheErrorQueue(): iterable
    {
        $deadLetter = PollingMetadata::create('pass_on')->withErrorChannelName('dbal_dead_letter');
        $ways = [
            'replay' => [[$deadLetter], static fn (FlowTestSupport $sender) => $sender->getGateway(DeadLetterGateway::class)->replay($sender->getGateway(DeadLetterGateway::class)->list(10, 0)[0]->getMessageId()), 'errors'],
            'replay of all' => [[$deadLetter], static fn (FlowTestSupport $sender) => $sender->getGateway(DeadLetterGateway::class)->replayAll(), 'errors'],
            'delayed retry' => [[PollingMetadata::create('pass_on')->withErrorChannelName('retries'), ErrorHandlerConfiguration::create('retries', RetryTemplateBuilder::fixedBackOff(1000)->maxRetries(2))], static fn (FlowTestSupport $sender) => $sender->advanceTimeBy(Duration::seconds(10)), 'errors'],
            'another error queue' => [[PollingMetadata::create('pass_on')->withErrorChannelName('failures'), SimpleMessageChannelBuilder::createQueueChannel('failures')], static fn (FlowTestSupport $sender) => null, 'failures'],
        ];
        foreach ($ways as $way => $case) {
            yield "{$way}, target tenant only the receiving service knows" => [...$case, 'south'];
            yield "{$way}, target tenant of the same name in both services" => [...$case, 'tenant_a'];
        }
    }

    #[DataProvider('waysBackToTheErrorQueue')]
    public function test_message_a_failed_consumer_of_an_error_queue_gets_again_belongs_to_the_tenant_of_the_sender(array $extensionObjects, Closure $bringBack, string $channelOfTheSecondTry, string $targetTenant): void
    {
        $handler = new class () {
            public bool $fails = true;
            public array $activeTenants = [];

            #[InternalHandler(inputChannelName: 'errors', endpointId: 'pass_on', outputChannelName: 'tickets')]
            #[InternalHandler(inputChannelName: 'failures', endpointId: 'pass_on_failures', outputChannelName: 'tickets')]
            public function passOn(string $ticket, #[Reference] MultiTenantConnectionFactory $tenants): string
            {
                $this->activeTenants[] = $tenants->currentActiveTenant();
                if ($this->fails) {
                    throw new RuntimeException('The consumer failed');
                }

                return $ticket;
            }
        };
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $sender = $this->sender(
            extensionObjects: [
                $tickets,
                DbalBackedMessageChannelBuilder::create('errors', 'shared_connection'),
                ...($channelOfTheSecondTry === 'failures' ? [] : [SimpleMessageChannelBuilder::createQueueChannel('failures')]),
                $this->sharedDeadLetter(),
                PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('errors'),
                ...$extensionObjects,
            ],
            handlers: [$this->refusalOfTheFirstSend(), $handler],
        );
        $this->registerTicket(sender: $sender, insideHandler: false, targetTenant: $targetTenant);
        $sender->run('pass_on', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $handler->fails = false;

        $bringBack($sender);
        $sender->run($channelOfTheSecondTry === 'errors' ? 'pass_on' : 'pass_on_failures', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame(['tenant_b'], array_values(array_unique($handler->activeTenants)));
        $this->assertSame([['tenant_b', 'printer', null, null]], $this->arrivedIn($tickets));
    }

    public function test_message_a_service_sends_to_itself_arrives_for_the_target_tenant(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[Distributed]
            #[CommandHandler('ticket.register')]
            public function register(string $ticket, #[Header('tenant')] string $tenant, #[Headers] array $headers): void
            {
                $this->handled[] = [$ticket, $tenant, $headers[DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE] ?? null];
            }
        };
        $service = $this->service(
            serviceName: 'billing',
            handlers: [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('billing'),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'billing', channelName: 'billing'),
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'connection_a', 'tenant_b' => 'connection_b']),
            ],
            services: ['connection_a' => $this->connectionForTenantA(), 'connection_b' => $this->connectionForTenantB()],
        );

        $service->getDistributedBus()->sendCommand(targetServiceName: 'billing', routingKey: 'ticket.register', command: 'printer', metadata: ['tenant' => 'tenant_b'], targetTenant: 'tenant_a');
        $service->run('billing', ExecutionPollingMetadata::createWithTestingSetup());

        $this->assertSame([['printer', 'tenant_a', null]], $handler->handled);
    }

    public static function busesOfTheErrorHandler(): iterable
    {
        yield 'command bus' => [static fn (string $ticket, array $headers, CommandBus $commandBus, DistributedBus $distributedBus) => $commandBus->sendWithRouting(routingKey: 'note.take', command: $ticket, metadata: $headers)];
        yield 'distributed bus' => [static fn (string $ticket, array $headers, CommandBus $commandBus, DistributedBus $distributedBus) => $distributedBus->sendCommand(targetServiceName: 'mail_service', routingKey: 'ticket.register', command: $ticket, metadata: $headers, targetTenant: 'south')];
    }

    #[DataProvider('busesOfTheErrorHandler')]
    public function test_bus_call_with_the_headers_of_a_refused_message_but_without_its_tenant_is_refused(Closure $send): void
    {
        $handler = new class ($send) {
            public function __construct(private Closure $send)
            {
            }

            #[InternalHandler('refused')]
            public function passOn(string $ticket, #[Headers] array $headers, #[Reference] CommandBus $commandBus, #[Reference] DistributedBus $distributedBus): void
            {
                ($this->send)($ticket, array_diff_key($headers, ['tenant' => true]), $commandBus, $distributedBus);
            }

            #[Asynchronous('later')]
            #[CommandHandler('note.take', endpointId: 'take_note')]
            public function note(string $ticket): void
            {
            }
        };
        $later = DbalBackedMessageChannelBuilder::create('later');
        $sender = $this->sender(
            extensionObjects: [SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')), $later, PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')],
            handlers: [$handler],
        );

        $refusal = $this->refusalOf(fn () => $this->registerTicket($sender, insideHandler: false));

        $this->assertSame('Broker refused the message', $refusal?->getMessage());
        $this->assertSame([], $this->arrivedIn($later));
    }

    public function test_tenant_a_handler_of_the_error_channel_corrects_is_the_one_the_message_is_stored_for(): void
    {
        $handler = new class () {
            #[InternalHandler('refused', outputChannelName: 'later')]
            #[AddHeader('tenant', 'tenant_a')]
            public function correct(string $ticket): string
            {
                return $ticket;
            }
        };
        $later = DbalBackedMessageChannelBuilder::create('later');
        $sender = $this->sender(
            extensionObjects: [SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')), $later, PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')],
            handlers: [$handler],
        );

        $this->registerTicket($sender, insideHandler: false);

        $this->assertSame([['tenant_a', 'printer', null, null]], $this->arrivedIn($later));
    }

    #[DataProvider('connectionsOfTheSender')]
    public function test_message_passed_on_without_its_tenant_through_a_queue_of_this_service_is_refused_too(bool $withDefaultConnection): void
    {
        $handler = new class () {
            #[InternalHandler('refused', outputChannelName: 'send_again', changingHeaders: true)]
            public function passOn(): array
            {
                return ['tenant' => null, ...array_fill_keys(ErrorContext::WHOLE_ERROR_CONTEXT, null)];
            }

            #[Asynchronous('outbox')]
            #[InternalHandler('send_again', endpointId: 'send_again_later', outputChannelName: 'tickets')]
            public function sendAgain(string $ticket): string
            {
                return $ticket;
            }
        };
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $sender = $this->sender(
            extensionObjects: [
                $tickets,
                SimpleMessageChannelBuilder::createQueueChannel('outbox'),
                $this->withoutNeedOfATenant(),
                PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused'),
            ],
            handlers: [$this->refusalOfTheFirstSend(), $handler],
            withDefaultConnection: $withDefaultConnection,
        );
        $this->registerTicket($sender, insideHandler: false);

        $refusal = $this->refusalOf(static fn () => $sender->run('outbox', ExecutionPollingMetadata::createWithTestingSetup()));

        $this->assertSame(DatabaseErrorCode::MultiTenantHeaderMissing->value, $refusal?->getCode());
        $this->assertSame([], $this->arrivedIn($tickets));
    }

    public static function messagesOfAnErrorHandlerToAnotherService(): iterable
    {
        yield 'a command' => [static fn (string $ticket, array $headers, DistributedBus $bus) => $bus->sendCommand(targetServiceName: 'mail_service', routingKey: 'ticket.register', command: $ticket, metadata: $headers, targetTenant: 'tenant_b')];
        yield 'a batch' => [static fn (string $ticket, array $headers, DistributedBus $bus) => $bus->convertAndSendCommand(targetServiceName: 'mail_service', routingKey: 'ticket.register', command: BatchMessage::constructEmpty()->append($ticket, array_intersect_key($headers, array_flip(ErrorContext::WHOLE_ERROR_CONTEXT))), targetTenant: 'tenant_b')];
    }

    #[DataProvider('messagesOfAnErrorHandlerToAnotherService')]
    public function test_exception_of_a_refused_message_stays_in_the_service_whose_error_handler_sends_it_to_another_one(Closure $send): void
    {
        $handler = new class ($send) {
            public array $headersSentToAnotherService = [];

            public function __construct(private Closure $send)
            {
            }

            #[InternalHandler('refused')]
            public function report(string $ticket, #[Headers] array $headers, #[Reference] DistributedBus $distributedBus): void
            {
                ($this->send)($ticket, $headers, $distributedBus);
            }

            #[ChannelInterceptor('later', precedence: -2000000)]
            public function take(#[Payload] mixed $payload, #[Headers] array $headers): void
            {
                $this->headersSentToAnotherService = array_keys(array_merge($headers, ...($payload instanceof BatchMessage ? array_column($payload->entries, 'headers') : [])));
            }
        };
        $mails = new class () {
            public array $handled = [];

            #[Distributed]
            #[CommandHandler('ticket.register')]
            public function register(string $ticket, #[Header('tenant')] ?string $tenant): void
            {
                $this->handled[] = [$ticket, $tenant];
            }
        };
        $later = DbalBackedMessageChannelBuilder::create('later')->withHighThroughputPublishing();
        $sender = $this->sender(
            extensionObjects: [SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets')), $later, PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')],
            handlers: [$handler],
        );
        $receiver = $this->service(
            serviceName: 'mail_service',
            handlers: [$mails],
            extensionObjects: [$later, MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_b' => 'connection_b'])],
            services: ['connection_b' => $this->connectionForTenantB()],
        );

        $this->registerTicket($sender, insideHandler: false);
        $receiver->run('later', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([], array_intersect(ErrorContext::WHOLE_ERROR_CONTEXT, $handler->headersSentToAnotherService));
        $this->assertSame([['printer', 'tenant_b']], $mails->handled);
    }

    private function withoutNeedOfATenant(): DbalConfiguration
    {
        return DbalConfiguration::createWithDefaults()->withDeduplication(false)->withTransactionOnAsynchronousEndpoints(false);
    }

    private function consumerPassingOnWithoutTenant(): object
    {
        return new class () {
            #[InternalHandler(inputChannelName: 'errors', endpointId: 'pass_on', outputChannelName: 'tickets', changingHeaders: true)]
            public function passOn(): array
            {
                return ['tenant' => null];
            }
        };
    }

    private function refusalOfTheFirstSend(): object
    {
        return new class () {
            private int $left = 1;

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

    private function refusalOf(Closure $send): ?Exception
    {
        try {
            $send();
        } catch (Exception $exception) {
            return $exception;
        }

        return null;
    }

    private function registerTicket(FlowTestSupport $sender, bool $insideHandler, string $targetTenant = 'south'): void
    {
        if ($insideHandler) {
            $sender->sendCommandWithRouting(routingKey: 'relay', command: 'printer', metadata: ['tenant' => 'tenant_b']);

            return;
        }

        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', metadata: ['tenant' => 'tenant_b'], targetTenant: $targetTenant);
    }

    private function arrivedIn(DbalBackedMessageChannelBuilder $channel): array
    {
        $arrived = [];
        foreach (['tenant_a' => $this->connectionForTenantA(), 'tenant_b' => $this->connectionForTenantB()] as $tenant => $connection) {
            $receiver = new class () {
                public array $tickets = [];

                #[Distributed]
                #[CommandHandler('ticket.register')]
                public function register(string $ticket, #[Headers] array $headers): void
                {
                    $this->tickets[] = [$ticket, $headers['tenant'] ?? null, $headers[DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE] ?? null];
                }
            };
            $this->service(serviceName: 'ticket_service', handlers: [$receiver], extensionObjects: [$channel], services: [DbalConnectionFactory::class => $connection])
                ->run($channel->getMessageChannelName(), ExecutionPollingMetadata::createWithFinishWhenNoMessages());
            foreach ($receiver->tickets as $ticket) {
                $arrived[] = [$tenant, ...$ticket];
            }
        }

        return $arrived;
    }

    private function sharedDeadLetter(): DbalConfiguration
    {
        return DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection');
    }

    private function sender(array $extensionObjects, array $handlers = [], bool $withDefaultConnection = false): FlowTestSupport
    {
        $relay = new class () {
            #[CommandHandler('relay')]
            public function relay(string $ticket, DistributedBus $bus): void
            {
                $bus->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: $ticket, targetTenant: 'south');
            }
        };
        $mapping = ['tenant_a' => 'connection_a', 'tenant_b' => 'connection_b'];
        $serviceMap = DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets');
        $hasLaterChannel = array_filter($extensionObjects, static fn (object $extensionObject): bool => $extensionObject instanceof DbalBackedMessageChannelBuilder && $extensionObject->getMessageChannelName() === 'later') !== [];

        return $this->service(
            serviceName: 'billing',
            handlers: [$relay, ...$handlers],
            extensionObjects: [
                ...$extensionObjects,
                $hasLaterChannel ? $serviceMap->withCommandMapping(targetServiceName: 'mail_service', channelName: 'later') : $serviceMap,
                $withDefaultConnection
                    ? MultiTenantConfiguration::createWithDefaultConnection(tenantHeaderName: 'tenant', tenantToConnectionMapping: $mapping, defaultConnectionName: 'shared_connection')
                    : MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: $mapping),
            ],
            services: ['connection_a' => $this->connectionForTenantA(), 'connection_b' => $this->connectionForTenantB(), 'shared_connection' => $this->connectionForTenantA()],
        );
    }

    private function service(string $serviceName, array $handlers, array $extensionObjects, array $services): FlowTestSupport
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
