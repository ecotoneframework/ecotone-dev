<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Distributed;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
final class DistributedTargetTenantTest extends TestCase
{
    public static function distributedBusMethods(): iterable
    {
        yield 'sendCommand' => ['sendCommand'];
        yield 'convertAndSendCommand' => ['convertAndSendCommand'];
        yield 'publishEvent' => ['publishEvent'];
        yield 'convertAndPublishEvent' => ['convertAndPublishEvent'];
        yield 'sendMessage' => ['sendMessage'];
    }

    #[DataProvider('distributedBusMethods')]
    public function test_target_tenant_travels_as_a_header_of_its_own(string $method): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        [$receiver, $tickets] = $this->receiver($channel);
        $bus = $this->sender($channel)->getDistributedBus();

        self::send(bus: $bus, method: $method, metadata: ['given' => 'yes'], targetTenant: 'tenant_of_tickets');
        self::send(bus: $bus, method: $method, metadata: [], targetTenant: 12);
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['tenant_of_tickets', 12], array_column($tickets->received, DistributedBusHeader::DISTRIBUTED_TARGET_TENANT));
        self::assertSame('yes', $tickets->received[0]['given']);
    }

    #[DataProvider('distributedBusMethods')]
    public function test_target_tenant_is_named_by_the_parameter_only(string $method): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        [$receiver, $tickets] = $this->receiver($channel);
        $bus = $this->sender($channel)->getDistributedBus();

        self::send(bus: $bus, method: $method, metadata: [DistributedBusHeader::DISTRIBUTED_TARGET_TENANT => 'from_metadata'], targetTenant: null);
        self::send(bus: $bus, method: $method, metadata: [DistributedBusHeader::DISTRIBUTED_TARGET_TENANT => 'from_metadata'], targetTenant: 'from_parameter');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertCount(2, $tickets->received);
        self::assertArrayNotHasKey(DistributedBusHeader::DISTRIBUTED_TARGET_TENANT, $tickets->received[0]);
        self::assertSame('from_parameter', $tickets->received[1][DistributedBusHeader::DISTRIBUTED_TARGET_TENANT]);
    }

    public function test_target_tenant_does_not_go_on_to_following_messages(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        [$receiver, $tickets] = $this->receiver($channel);

        self::send(bus: $this->sender($channel)->getDistributedBus(), method: 'sendCommand', metadata: ['given' => 'yes'], targetTenant: 'tenant_of_tickets');
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertCount(1, $tickets->following);
        self::assertSame('yes', $tickets->following[0]['given']);
        self::assertArrayNotHasKey(DistributedBusHeader::DISTRIBUTED_TARGET_TENANT, $tickets->following[0]);
    }

    private static function send(DistributedBus $bus, string $method, array $metadata, string|int|null $targetTenant): void
    {
        match ($method) {
            'sendCommand' => $bus->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'Printer is broken', metadata: $metadata, targetTenant: $targetTenant),
            'convertAndSendCommand' => $bus->convertAndSendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: ['Printer is broken'], metadata: $metadata, targetTenant: $targetTenant),
            'publishEvent' => $bus->publishEvent(routingKey: 'invoice.paid', event: 'invoice-1', metadata: $metadata, targetTenant: $targetTenant),
            'convertAndPublishEvent' => $bus->convertAndPublishEvent(routingKey: 'invoice.paid', event: ['invoice-1'], metadata: $metadata, targetTenant: $targetTenant),
            'sendMessage' => $bus->sendMessage(targetServiceName: 'ticket_service', routingKey: 'ticket.check', payload: 'ticket-1', metadata: $metadata, targetTenant: $targetTenant),
        };
    }

    private function sender(SimpleMessageChannelBuilder $channel): FlowTestSupport
    {
        return $this->service(serviceName: 'billing', handlers: [], extensionObjects: [
            $channel,
            DistributedServiceMap::initialize()
                ->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets')
                ->withEventMapping(channelName: 'tickets', subscriptionKeys: ['invoice.*']),
        ]);
    }

    private function receiver(SimpleMessageChannelBuilder $channel): array
    {
        $tickets = new class () {
            public array $received = [];
            public array $following = [];

            #[Distributed]
            #[CommandHandler('ticket.register')]
            public function register(#[Headers] array $headers, EventBus $eventBus): void
            {
                $this->received[] = $headers;
                $eventBus->publishWithRouting('ticket.registered', 'ticket-1');
            }

            #[EventHandler('ticket.registered')]
            public function registered(#[Headers] array $headers): void
            {
                $this->following[] = $headers;
            }

            #[Distributed]
            #[EventHandler('invoice.paid')]
            public function invoicePaid(#[Headers] array $headers): void
            {
                $this->received[] = $headers;
            }

            #[Distributed]
            #[InternalHandler('ticket.check')]
            public function check(#[Headers] array $headers): void
            {
                $this->received[] = $headers;
            }
        };

        return [$this->service(serviceName: 'ticket_service', handlers: [$tickets], extensionObjects: [$channel]), $tickets];
    }

    private function service(string $serviceName, array $handlers, array $extensionObjects): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: array_map(static fn (object $handler): string => $handler::class, $handlers),
            containerOrAvailableServices: $handlers,
            extensionObjects: [...$extensionObjects, ServiceConfiguration::createWithDefaults()->withServiceName($serviceName)],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
