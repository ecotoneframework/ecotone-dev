<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Config\Annotation\ModuleConfiguration;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Scheduling\Duration;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeliveryAttributesRefusedByChannelTest extends TestCase
{
    public function test_a_delayed_handler_on_a_channel_that_does_not_delay_messages_is_refused_at_bootstrap(): void
    {
        $handler = $this->delayedHandler();

        $this->expectExceptionMessage('Handler ' . $handler::class . '::handle (endpoint `orders.endpoint`) has #[Delayed], but message channel `orders` does not delay messages, so the message would be handled as soon as it is sent. Remove #[Delayed] from this handler, or send it through a message channel that delays messages.');

        EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders', delayable: false)],
            enabledModules: [],
        );
    }

    public function test_a_delayed_handler_on_a_channel_that_delays_messages_is_handled_after_the_delay(): void
    {
        $handler = $this->delayedHandler();

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders')],
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
        );

        $ecotone->sendCommandWithRouting('order', 'coffee')->run('orders');
        $this->assertSame([], $ecotone->sendQueryWithRouting('orders'));

        $ecotone->advanceTimeBy(Duration::seconds(1))->run('orders');
        $this->assertSame(['coffee'], $ecotone->sendQueryWithRouting('orders'));
    }

    private function delayedHandler(): object
    {
        return new class () {
            private array $orders = [];

            #[Delayed(1000)]
            #[Asynchronous('orders')]
            #[CommandHandler('order', endpointId: 'orders.endpoint')]
            public function handle(string $order): void
            {
                $this->orders[] = $order;
            }

            #[QueryHandler('orders')]
            public function orders(): array
            {
                return $this->orders;
            }
        };
    }
}
