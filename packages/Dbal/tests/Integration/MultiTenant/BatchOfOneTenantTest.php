<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\MultiTenant;

use Closure;
use DateTimeImmutable;
use Ecotone\Api\Attribute\AddHeader;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Test\LicenceTesting;
use Exception;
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
final class BatchOfOneTenantTest extends DbalMessagingTestCase
{
    private const REFUSAL = 'The batch is sent for tenant `second`, but one of its entries names tenant `first`. A batch is stored in the database of one tenant. Send one batch for each tenant, or leave the `tenant` header out of the entries.';

    public static function buses(): iterable
    {
        yield 'command bus' => [static fn (CommandBus $commandBus, EventBus $eventBus, DistributedBus $distributedBus, BatchMessage $batch, array $metadata) => $commandBus->sendWithRouting(routingKey: 'order.place', command: $batch, metadata: $metadata)];
        yield 'event bus' => [static fn (CommandBus $commandBus, EventBus $eventBus, DistributedBus $distributedBus, BatchMessage $batch, array $metadata) => $eventBus->publishWithRouting(routingKey: 'order.placed', event: $batch, metadata: $metadata)];
        yield 'distributed bus' => [static fn (CommandBus $commandBus, EventBus $eventBus, DistributedBus $distributedBus, BatchMessage $batch, array $metadata) => $distributedBus->convertAndSendCommand(targetServiceName: 'billing', routingKey: 'order.receive', command: $batch, metadata: $metadata)];
    }

    public static function refusedSends(): iterable
    {
        foreach (self::buses() as $bus => [$send]) {
            yield "{$bus}, outside a handler" => [$send, false];
            if ($bus !== 'distributed bus') {
                yield "{$bus}, inside a handler" => [$send, true];
            }
        }
    }

    #[DataProvider('refusedSends')]
    public function test_batch_with_an_entry_of_another_tenant_is_refused_and_nothing_is_stored(Closure $send, bool $insideHandler): void
    {
        [$service, $orders] = $this->service($send);

        $refusal = $this->refusalOf(service: $service, send: $send, batch: BatchMessage::constructEmpty()->append('bread', ['tenant' => 'second'])->append('milk', ['tenant' => 'first'])->append('eggs'), tenant: 'second', insideHandler: $insideHandler);

        $this->assertSame([DatabaseErrorCode::MultiTenantAnotherTenantActive->value, self::REFUSAL], [$refusal?->getCode(), $refusal?->getMessage()]);
        $this->assertSame([], $this->handledBy($service, $orders));
    }

    #[DataProvider('refusedSends')]
    public function test_batch_with_an_entry_of_another_tenant_is_refused_by_a_dynamic_channel_over_tenants(Closure $send, bool $insideHandler): void
    {
        [$service, $orders] = $this->service($send, ...$this->dynamicChannelWithAnInternalOne());

        $refusal = $this->refusalOf(service: $service, send: $send, batch: BatchMessage::constructEmpty()->append('bread', ['tenant' => 'second'])->append('milk', ['tenant' => 'first']), tenant: 'second', insideHandler: $insideHandler);

        $this->assertSame([DatabaseErrorCode::MultiTenantAnotherTenantActive->value, self::REFUSAL], [$refusal?->getCode(), $refusal?->getMessage()]);
        $this->assertSame([], $this->handledBy($service, $orders));
    }

    #[DataProvider('acceptedSends')]
    public function test_batch_over_a_dynamic_channel_is_stored_for_its_tenant_and_each_entry_is_handled_for_it(Closure $send, bool $insideHandler): void
    {
        [$service, $orders] = $this->service($send, ...$this->dynamicChannelWithAnInternalOne());

        foreach (['first', 'second'] as $tenant) {
            $this->assertNull($this->refusalOf(service: $service, send: $send, batch: BatchMessage::constructEmpty()->append("bread of {$tenant}", ['tenant' => $tenant])->append("eggs of {$tenant}"), tenant: $tenant, insideHandler: $insideHandler));
        }

        $this->assertSame([['bread of first', 'first'], ['bread of second', 'second'], ['eggs of first', 'first'], ['eggs of second', 'second']], $this->handledBy($service, $orders));
    }

    public static function channelsForTheOutputOfAHandler(): iterable
    {
        yield 'sent one by one' => [DbalBackedMessageChannelBuilder::create('orders')];
        yield 'sent in batches' => [DbalBackedMessageChannelBuilder::create('orders')->withHighThroughputPublishing()];
    }

    #[DataProvider('channelsForTheOutputOfAHandler')]
    public function test_output_of_a_handler_that_names_another_tenant_is_handled_for_it_and_not_refused_as_a_batch(MessageChannelBuilder $channel): void
    {
        [$service, $orders] = $this->service(static fn () => null, $channel);

        $service->sendCommandWithRouting(routingKey: 'order.accept', command: 'milk', metadata: ['tenant' => 'second']);

        $this->assertSame([['milk', 'first']], $this->handledBy($service, $orders));
    }

    public static function acceptedSends(): iterable
    {
        foreach (self::buses() as $bus => [$send]) {
            yield "{$bus}, outside a handler" => [$send, false];
            yield "{$bus}, inside a handler" => [$send, true];
        }
    }

    #[DataProvider('acceptedSends')]
    public function test_batch_whose_entries_name_its_tenant_or_none_is_stored_for_that_tenant(Closure $send, bool $insideHandler): void
    {
        [$service, $orders] = $this->service($send);

        $refusal = $this->refusalOf(service: $service, send: $send, batch: BatchMessage::constructEmpty()->append('bread', ['tenant' => 'second'])->append('eggs'), tenant: 'second', insideHandler: $insideHandler);

        $this->assertNull($refusal);
        $this->assertSame([['bread', 'second'], ['eggs', 'second']], $this->handledBy($service, $orders));
    }

    public function test_batch_over_the_distributed_bus_inside_a_handler_is_stored_for_the_running_tenant(): void
    {
        $send = iterator_to_array(self::buses())['distributed bus'][0];
        [$service, $orders] = $this->service($send);

        $refusal = $this->refusalOf(service: $service, send: $send, batch: BatchMessage::constructEmpty()->append('milk', ['tenant' => 'first']), tenant: 'second', insideHandler: true);

        $this->assertNull($refusal);
        $this->assertSame([['milk', 'second']], $this->handledBy($service, $orders));
    }

    public static function batchesWithoutATenant(): iterable
    {
        foreach (self::buses() as $bus => [$send]) {
            yield "{$bus}, entries of two tenants" => [$send, BatchMessage::constructEmpty()->append('bread', ['tenant' => 'second'])->append('milk', ['tenant' => 'first'])];
            yield "{$bus}, entries without a tenant" => [$send, BatchMessage::constructEmpty()->append('bread')];
        }
    }

    #[DataProvider('batchesWithoutATenant')]
    public function test_batch_without_a_tenant_is_refused(Closure $send, BatchMessage $batch): void
    {
        [$service, $orders] = $this->service($send);

        $refusal = $this->refusalOf(service: $service, send: $send, batch: $batch, tenant: null, insideHandler: false);

        $this->assertSame(DatabaseErrorCode::MultiTenantHeaderMissing->value, $refusal?->getCode());
        $this->assertSame([], $this->handledBy($service, $orders));
    }

    public static function outcomesOfABatchWhoseEntriesNameTheSameTenant(): iterable
    {
        foreach (self::buses() as $bus => [$send]) {
            yield $bus => $bus === 'distributed bus' ? [$send, [null, [['bread', 'second'], ['milk', 'second']]]] : [$send, [DatabaseErrorCode::MultiTenantHeaderMissing->value, []]];
        }
    }

    #[DataProvider('outcomesOfABatchWhoseEntriesNameTheSameTenant')]
    public function test_batch_without_a_tenant_whose_entries_name_the_same_one_is_stored_for_it_over_the_distributed_bus_only(Closure $send, array $outcome): void
    {
        [$service, $orders] = $this->service($send);

        $refusal = $this->refusalOf(service: $service, send: $send, batch: BatchMessage::constructEmpty()->append('bread', ['tenant' => 'second'])->append('milk', ['tenant' => 'second']), tenant: null, insideHandler: false);

        $this->assertSame($outcome, [$refusal?->getCode(), $this->handledBy($service, $orders)]);
    }

    private function refusalOf(FlowTestSupport $service, Closure $send, BatchMessage $batch, ?string $tenant, bool $insideHandler): ?Exception
    {
        $metadata = $tenant === null ? [] : ['tenant' => $tenant];
        try {
            if ($insideHandler) {
                $service->getGateway(CommandBus::class)->sendWithRouting(routingKey: 'orders.relay', command: $batch->entries, metadata: $metadata);
            } else {
                $send($service->getGateway(CommandBus::class), $service->getGateway(EventBus::class), $service->getDistributedBus(), $batch, $metadata);
            }
        } catch (Exception $exception) {
            return $exception;
        }

        return null;
    }

    /**
     * @return list<array{string, string}>
     */
    private function handledBy(FlowTestSupport $service, object $orders): array
    {
        $service->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        sort($orders->handled);

        return $orders->handled;
    }

    /**
     * @return list<MessageChannelBuilder>
     */
    private function dynamicChannelWithAnInternalOne(): array
    {
        return [
            DynamicMessageChannelBuilder::createRoundRobin('orders', ['stored_orders'])->withInternalChannels([
                DbalBackedMessageChannelBuilder::create('stored_orders')->withHighThroughputPublishing(),
            ]),
            DbalBackedMessageChannelBuilder::create('channel_that_sets_up_the_table'),
        ];
    }

    private function service(Closure $send, MessageChannelBuilder ...$channels): array
    {
        $orders = new class ($send) {
            public array $handled = [];

            public function __construct(private Closure $send)
            {
            }

            #[CommandHandler('orders.relay')]
            public function relay(array $entries, CommandBus $commandBus, EventBus $eventBus, DistributedBus $distributedBus): void
            {
                ($this->send)($commandBus, $eventBus, $distributedBus, BatchMessage::fromEntries($entries), []);
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order_place')]
            public function place(string $order, #[Reference] MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[] = [$order, $tenants->currentActiveTenant()];
            }

            #[Asynchronous('orders')]
            #[EventHandler('order.placed', endpointId: 'order_placed')]
            public function placed(string $order, #[Reference] MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[] = [$order, $tenants->currentActiveTenant()];
            }

            #[CommandHandler('order.accept', outputChannelName: 'order.pack')]
            public function accept(string $order): string
            {
                return $order;
            }

            #[Asynchronous('orders')]
            #[AddHeader('tenant', 'first')]
            #[InternalHandler('order.pack', endpointId: 'order_pack')]
            public function pack(string $order, #[Reference] MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[] = [$order, $tenants->currentActiveTenant()];
            }

            #[Distributed]
            #[CommandHandler('order.receive')]
            public function receive(string $order, #[Reference] MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[] = [$order, $tenants->currentActiveTenant()];
            }
        };
        $service = $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, 'connection_a' => $this->connectionForTenantA(), 'connection_b' => $this->connectionForTenantB()],
            extensionObjects: [
                ...($channels === [] ? [DbalBackedMessageChannelBuilder::create('orders')->withHighThroughputPublishing()] : $channels),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'billing', channelName: 'orders'),
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['first' => 'connection_a', 'second' => 'connection_b']),
                ServiceConfiguration::createWithDefaults()->withServiceName('billing'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $service->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        return [$service, $orders];
    }
}
