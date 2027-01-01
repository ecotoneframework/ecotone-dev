<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests\DataProtection;

use Closure;
use DateTimeImmutable;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\RemoveHeader;
use Ecotone\Api\DataProtection\ChannelProtectionConfiguration;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\Api\DataProtection\Key;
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
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Scheduling\Duration;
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
final class SensitiveTenantOfARefusedMessageTest extends DbalMessagingTestCase
{
    private Key $key;

    public function setUp(): void
    {
        parent::setUp();
        $this->key = Key::createNewRandomKey();
    }

    public static function places(): iterable
    {
        yield 'sent outside a handler' => [false];
        yield 'sent inside a handler' => [true];
    }

    #[DataProvider('places')]
    public function test_tenant_is_unreadable_on_the_error_channel_and_its_handler_runs_for_it(bool $insideHandler): void
    {
        $refused = $this->failedMessages();
        $sender = $this->sender([$this->refusingChannel(), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')], [$refused]);

        $this->registerTicket($sender, $insideHandler);

        $this->assertSame(['tenant_b'], $refused->activeTenants);
        $this->assertTenantIsProtectedIn($refused->headers);
    }

    #[DataProvider('places')]
    public function test_message_waits_unreadable_in_the_dead_letter_of_its_tenant_and_is_replayed_for_it(bool $insideHandler): void
    {
        $this->registerTicket($this->sender([$this->refusingChannel(), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('dbal_dead_letter')]), $insideHandler);
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');

        $this->assertSame(0, $this->deadLetterOf('tenant_a')->count());
        $this->assertSame(1, $this->deadLetterOf('tenant_b')->count());
        $this->assertTenantIsProtectedIn([$this->onlyStoredIn($this->deadLetterOf('tenant_b'))]);
        $this->sender([$tickets])->runConsoleCommand('ecotone:deadletter:replay-all', ['header' => ['tenant:tenant_b']]);
        $this->assertOnlyTheTargetTenantArrived($tickets);
    }

    #[DataProvider('places')]
    public function test_message_from_a_dead_letter_of_its_own_connection_is_replayed_for_its_tenant_also_when_it_is_refused_twice(bool $insideHandler): void
    {
        $deadLetter = DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection');
        $refusing = $this->sender([$this->refusingChannel(), $deadLetter, PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('dbal_dead_letter')]);
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');

        $this->registerTicket($refusing, $insideHandler);
        $refusing->getGateway(DeadLetterGateway::class)->replayAll();
        $this->assertTenantIsProtectedIn([$this->onlyStoredIn($this->deadLetterOf('tenant_a'))]);
        $this->sender([$tickets, $deadLetter])->getGateway(DeadLetterGateway::class)->replayAll();

        $this->assertOnlyTheTargetTenantArrived($tickets);
    }

    public static function errorQueues(): iterable
    {
        foreach (self::places() as $place => [$insideHandler]) {
            yield "error queue of the tenants, {$place}" => [DbalBackedMessageChannelBuilder::create('errors'), 'tenant_b', $insideHandler];
            yield "error queue with a connection of its own, {$place}" => [DbalBackedMessageChannelBuilder::create('errors', 'shared_connection'), 'tenant_a', $insideHandler];
        }
    }

    #[DataProvider('errorQueues')]
    public function test_tenant_is_unreadable_in_an_error_queue_and_the_message_is_handled_for_it(MessageChannelBuilder $errors, string $databaseOf, bool $insideHandler): void
    {
        $extensions = [$this->refusingChannel(), $errors, PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('errors')];
        $stored = new class () {
            public array $headers = [];

            #[InternalHandler(inputChannelName: 'errors', endpointId: 'failed_messages')]
            public function failed(#[Headers] array $headers): void
            {
                $this->headers[] = $headers;
            }
        };
        $failed = $this->failedMessages();

        $this->registerTicket($this->sender($extensions), $insideHandler);
        $this->serviceWithoutKeys(databaseOf: $databaseOf, channels: [DbalBackedMessageChannelBuilder::create('errors')], handlers: [$stored])->run('failed_messages', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->registerTicket($this->sender($extensions), $insideHandler);
        $this->sender($extensions, [$failed])->run('failed_messages', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertTenantIsProtectedIn($stored->headers);
        $this->assertSame(['tenant_b'], $failed->activeTenants);
        $this->assertTenantIsProtectedIn($failed->headers);
    }

    #[DataProvider('places')]
    public function test_delayed_retry_stores_the_message_for_its_tenant(bool $insideHandler): void
    {
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $refusal = $this->refusalOfTheFirstSend();
        $queue = new class () {
            public array $headers = [];

            #[ChannelInterceptor('tickets', precedence: -2000000)]
            public function see(#[Headers] array $headers): void
            {
                $this->headers[] = $headers;
            }
        };
        $sender = $this->sender([
            $tickets,
            ErrorHandlerConfiguration::create('errors', RetryTemplateBuilder::fixedBackOff(1000)->maxRetries(2)),
            PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('errors'),
        ], [$refusal, $queue]);

        $this->registerTicket($sender, $insideHandler);

        $this->assertSame(0, $refusal->left);
        $this->assertSame(['south'], array_column($queue->headers, DistributedBusHeader::DISTRIBUTED_TARGET_TENANT));
        $this->assertSame([], array_intersect_key($queue->headers[0], ['tenant' => true, DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE => true]));
        $this->assertOnlyTheTargetTenantArrived($tickets);
    }

    public static function keysWithoutTheOneOfTheTenant(): iterable
    {
        foreach (['in a process without a tenant' => false, 'in a handler of another tenant' => true] as $place => $insideHandler) {
            yield "another key, {$place}" => [DataProtectionConfiguration::create('secondary', Key::createNewRandomKey()), DataProtectionErrorCode::KeyOfEncryptedValueNotConfigured, '`primary`', $insideHandler];
            yield "another key of the same name, {$place}" => [DataProtectionConfiguration::create('primary', Key::createNewRandomKey()), DataProtectionErrorCode::WrongKeyOrModifiedCiphertext, '', $insideHandler];
            yield "no keys, {$place}" => [null, DataProtectionErrorCode::KeyOfEncryptedValueNotConfigured, 'The value of the `tenant` header was encrypted with the key `primary`', $insideHandler];
        }
    }

    #[DataProvider('keysWithoutTheOneOfTheTenant')]
    public function test_tenant_that_can_not_be_decrypted_is_refused_and_not_taken_for_a_tenant(?DataProtectionConfiguration $keys, DataProtectionErrorCode $expectedRefusal, string $expectedText, bool $insideHandler): void
    {
        $deadLetter = DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection');
        $this->registerTicket($this->sender([$this->refusingChannel(), $deadLetter, PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('dbal_dead_letter')]), insideHandler: false);
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $replaying = $this->boot(
            serviceName: 'billing',
            handlers: [$this->replayingHandler()],
            extensionObjects: [
                $tickets,
                $deadLetter,
                ...($keys === null ? [] : [$keys]),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets'),
                MultiTenantConfiguration::createWithDefaultConnection(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'shared_connection', 'tenant_b' => 'connection_b'], defaultConnectionName: 'shared_connection'),
            ],
            services: ['connection_b' => $this->connectionForTenantB(), 'shared_connection' => $this->connectionForTenantA()],
        );
        $refusal = null;

        try {
            $insideHandler
                ? $replaying->sendCommandWithRouting(routingKey: 'replay', metadata: ['tenant' => 'tenant_a'])
                : $replaying->getGateway(DeadLetterGateway::class)->replayAll();
        } catch (Exception $exception) {
            $refusal = $exception;
        }

        $this->assertSame([], $this->ticketsArrived($tickets));
        $this->assertSame($expectedRefusal, DataProtectionErrorCode::tryFrom((int) $refusal?->getCode()));
        $this->assertStringContainsString($expectedText, (string) $refusal?->getMessage());
        $this->assertSame(1, $replaying->getGateway(DeadLetterGateway::class)->count());
    }

    public function test_replay_in_a_handler_of_another_tenant_that_an_interceptor_stops_once_is_stored_for_its_own_tenant(): void
    {
        $deadLetter = DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection');
        $this->registerTicket($this->sender([$this->refusingChannel(), $deadLetter, PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('dbal_dead_letter')]), insideHandler: false);
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $refusal = $this->refusalOfTheFirstSend();

        $this->sender([$tickets, $deadLetter], [$this->replayingHandler(), $refusal])->sendCommandWithRouting(routingKey: 'replay', metadata: ['tenant' => 'tenant_a']);

        $this->assertSame(0, $refusal->left);
        $this->assertOnlyTheTargetTenantArrived($tickets);
    }

    public function test_tenant_is_unreadable_to_an_interceptor_of_the_application_right_after_the_protection(): void
    {
        $application = new class () {
            public array $seen = [];

            #[ChannelInterceptor('tickets', precedence: 1998)]
            public function see(#[Headers] array $headers): void
            {
                $this->seen[] = implode(',', array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $headers));
            }
        };

        $this->registerTicket($this->sender([SimpleMessageChannelBuilder::createQueueChannel('tickets')], [$application]), insideHandler: true);

        $this->assertCount(1, $application->seen);
        $this->assertStringNotContainsString('tenant_b', $application->seen[0]);
    }

    public function test_sensitive_tenant_given_at_the_replay_of_a_message_kept_without_it_is_used_and_does_not_leave_the_service(): void
    {
        $removing = new class () {
            #[InternalHandler('refused', outputChannelName: 'dbal_dead_letter')]
            #[RemoveHeader('tenant')]
            public function passOn(string $ticket): string
            {
                return $ticket;
            }
        };
        $deadLetter = DbalConfiguration::createWithDefaults()->withDeadLetter(true, 'shared_connection');
        $refused = $this->sender([$this->refusingChannel(), $deadLetter, PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')], [$removing]);
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $this->registerTicket($refused, insideHandler: false);
        $this->assertArrayNotHasKey('tenant', $this->onlyStoredIn($this->deadLetterOf('tenant_a')));

        $this->sender([$tickets, $deadLetter])->runConsoleCommand('ecotone:deadletter:replay-all', ['header' => ['tenant:tenant_b']]);

        $this->assertOnlyTheTargetTenantArrived($tickets);
    }

    public static function connectionsOfTheSender(): iterable
    {
        yield 'without a default connection' => [false];
        yield 'beside a default connection' => [true];
    }

    #[DataProvider('connectionsOfTheSender')]
    public function test_encrypted_tenant_given_to_the_distributed_bus_chooses_the_outbox_of_its_tenant(bool $withDefaultConnection): void
    {
        $refused = $this->failedMessages();
        $this->registerTicket($this->sender([$this->refusingChannel(), PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')], [$refused]), insideHandler: false);
        $tickets = DbalBackedMessageChannelBuilder::create('tickets');
        $outbox = new class () {
            public array $activeTenants = [];

            #[ChannelInterceptor('outbox', precedence: -2000000)]
            public function see(#[Reference] MultiTenantConnectionFactory $tenants): void
            {
                $this->activeTenants[] = $tenants->currentActiveTenant();
            }
        };
        $sender = $this->senderOverAnOutbox(extensionObjects: [$tickets], handlers: [$outbox], withDefaultConnection: $withDefaultConnection);

        $this->sendFor(sender: $sender, tenant: $refused->headers[0]['tenant']);
        $sender->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame(['tenant_b'], $outbox->activeTenants);
        $this->assertOnlyTheTargetTenantArrived($tickets);
    }

    public function test_refusal_of_an_unknown_sensitive_tenant_does_not_show_it(): void
    {
        $refusal = $this->refusalOf(fn () => $this->sendFor(sender: $this->sender([DbalBackedMessageChannelBuilder::create('tickets')]), tenant: 'tenant_unknown'));

        $this->assertSame(DatabaseErrorCode::MultiTenantMappingMissing->value, $refusal?->getCode());
        $this->assertStringContainsString('`tenant`', (string) $refusal?->getMessage());
        $this->assertStringNotContainsString('tenant_unknown', (string) $refusal?->getMessage());
    }

    public function test_refusal_of_a_batch_with_an_entry_of_another_sensitive_tenant_shows_neither(): void
    {
        $sender = $this->sender([DbalBackedMessageChannelBuilder::create('tickets')]);

        $refusal = $this->refusalOf(static fn () => $sender->getDistributedBus()->convertAndSendCommand(
            targetServiceName: 'ticket_service',
            routingKey: 'ticket.register',
            command: BatchMessage::constructEmpty()->append('printer', ['tenant' => 'tenant_a']),
            metadata: ['tenant' => 'tenant_b'],
            targetTenant: 'south',
        ));

        $this->assertSame(DatabaseErrorCode::MultiTenantAnotherTenantActive->value, $refusal?->getCode());
        $this->assertStringNotContainsString('tenant_a', (string) $refusal?->getMessage());
        $this->assertStringNotContainsString('tenant_b', (string) $refusal?->getMessage());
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

    private function sendFor(FlowTestSupport $sender, string $tenant): void
    {
        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', metadata: ['tenant' => $tenant], targetTenant: 'south');
    }

    private function senderOverAnOutbox(array $extensionObjects, array $handlers, bool $withDefaultConnection): FlowTestSupport
    {
        $mapping = ['tenant_a' => 'connection_a', 'tenant_b' => 'connection_b'];

        return $this->boot(
            serviceName: 'billing',
            handlers: $handlers,
            extensionObjects: [
                ...$extensionObjects,
                DbalBackedMessageChannelBuilder::create('outbox'),
                DataProtectionConfiguration::create('primary', $this->key),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets')->withAsynchronousChannel('outbox'),
                $withDefaultConnection
                    ? MultiTenantConfiguration::createWithDefaultConnection(tenantHeaderName: 'tenant', tenantToConnectionMapping: $mapping, defaultConnectionName: 'shared_connection')
                    : MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: $mapping),
            ],
            services: ['connection_a' => $this->connectionForTenantA(), 'connection_b' => $this->connectionForTenantB(), 'shared_connection' => $this->connectionForTenantA()],
        );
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

    private function replayingHandler(): object
    {
        return new class () {
            #[CommandHandler('replay')]
            public function replay(#[Reference] DeadLetterGateway $deadLetter): void
            {
                $deadLetter->replayAll();
            }
        };
    }

    private function assertTenantIsProtectedIn(array $headersOfMessages): void
    {
        $this->assertCount(1, $headersOfMessages);
        $this->assertArrayHasKey('tenant', $headersOfMessages[0]);
        $this->assertArrayHasKey(DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE, $headersOfMessages[0]);
        foreach (['tenant', DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE] as $header) {
            $this->assertStringNotContainsString('tenant_b', (string) $headersOfMessages[0][$header]);
        }
    }

    private function assertOnlyTheTargetTenantArrived(MessageChannelBuilder $tickets): void
    {
        $this->assertSame([['tenant_b', ['printer', DistributedBusHeader::DISTRIBUTED_TARGET_TENANT => 'south']]], $this->ticketsArrived($tickets));
    }

    private function ticketsArrived(MessageChannelBuilder $tickets): array
    {
        $arrived = [];
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $receiver = new class () {
                public array $headers = [];

                #[Distributed]
                #[CommandHandler('ticket.register')]
                public function register(string $ticket, #[Headers] array $headers): void
                {
                    $this->headers[] = [$ticket, ...array_intersect_key($headers, ['tenant' => true, DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE => true, DistributedBusHeader::DISTRIBUTED_TARGET_TENANT => true])];
                }
            };
            $service = $this->serviceWithoutKeys(databaseOf: $tenant, channels: [$tickets], handlers: [$receiver]);
            $service->advanceTimeBy(Duration::seconds(10));
            $service->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
            foreach ($receiver->headers as $headers) {
                $arrived[] = [$tenant, $headers];
            }
        }

        return $arrived;
    }

    private function onlyStoredIn(DeadLetterGateway $deadLetter): array
    {
        $stored = $deadLetter->list(10, 0);
        $this->assertCount(1, $stored);

        return $deadLetter->show($stored[0]->getMessageId())->getHeaders()->headers();
    }

    private function deadLetterOf(string $tenant): DeadLetterGateway
    {
        return $this->serviceWithoutKeys(databaseOf: $tenant)->getGateway(DeadLetterGateway::class);
    }

    private function refusingChannel(): MessageChannelBuilder
    {
        return SimpleMessageChannelBuilder::create('tickets', ChannelRefusingSends::always('tickets'));
    }

    private function registerTicket(FlowTestSupport $sender, bool $insideHandler): void
    {
        if ($insideHandler) {
            $sender->sendCommandWithRouting(routingKey: 'relay', command: 'printer', metadata: ['tenant' => 'tenant_b']);

            return;
        }

        $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', metadata: ['tenant' => 'tenant_b'], targetTenant: 'south');
    }

    private function failedMessages(): object
    {
        return new class () {
            public array $headers = [];
            public array $activeTenants = [];

            #[InternalHandler('refused')]
            public function refused(#[Headers] array $headers, ?MultiTenantConnectionFactory $tenants): void
            {
                $this->record($headers, $tenants);
            }

            #[InternalHandler(inputChannelName: 'errors', endpointId: 'failed_messages')]
            public function failed(#[Headers] array $headers, ?MultiTenantConnectionFactory $tenants): void
            {
                $this->record($headers, $tenants);
            }

            private function record(array $headers, ?MultiTenantConnectionFactory $tenants): void
            {
                $this->headers[] = $headers;
                $this->activeTenants[] = $tenants?->currentActiveTenant();
            }
        };
    }

    private function sender(array $extensionObjects, array $handlers = []): FlowTestSupport
    {
        $relay = new class () {
            #[CommandHandler('relay')]
            public function relay(string $ticket, DistributedBus $bus): void
            {
                $bus->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: $ticket, targetTenant: 'south');
            }
        };

        return $this->boot(
            serviceName: 'billing',
            handlers: [$relay, ...$handlers],
            extensionObjects: [
                ...$extensionObjects,
                DataProtectionConfiguration::create('primary', $this->key),
                ChannelProtectionConfiguration::create('tickets')->withSensitivePayload(false)->withSensitiveHeader('tenant'),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets'),
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'connection_a', 'tenant_b' => 'connection_b']),
            ],
            services: ['connection_a' => $this->connectionForTenantA(), 'connection_b' => $this->connectionForTenantB(), 'shared_connection' => $this->connectionForTenantA()],
        );
    }

    private function serviceWithoutKeys(string $databaseOf, array $channels = [], array $handlers = []): FlowTestSupport
    {
        return $this->boot(
            serviceName: 'ticket_service',
            handlers: $handlers,
            extensionObjects: $channels,
            services: [DbalConnectionFactory::class => $databaseOf === 'tenant_a' ? $this->connectionForTenantA() : $this->connectionForTenantB()],
        );
    }

    private function boot(string $serviceName, array $handlers, array $extensionObjects, array $services): FlowTestSupport
    {
        $service = $this->bootstrapFlowTesting(
            classesToResolve: array_map(static fn (object $handler): string => $handler::class, $handlers),
            containerOrAvailableServices: [...$handlers, ...$services],
            extensionObjects: [...$extensionObjects, ServiceConfiguration::createWithDefaults()->withServiceName($serviceName)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::DATA_PROTECTION_PACKAGE],
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $service->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        return $service;
    }
}
