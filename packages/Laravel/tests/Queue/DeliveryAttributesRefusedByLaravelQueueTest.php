<?php

declare(strict_types=1);

namespace Test\Ecotone\Laravel\Queue;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\TimeToLive;
use Ecotone\Api\Laravel\LaravelQueueMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Messaging\Config\ConfigurationException;
use Illuminate\Foundation\Http\Kernel;
use PHPUnit\Framework\TestCase;
use Test\Ecotone\Laravel\RestoresLaravelHandlers;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeliveryAttributesRefusedByLaravelQueueTest extends TestCase
{
    use RestoresLaravelHandlers;

    public function test_a_handler_with_time_to_live_on_a_laravel_queue_channel_is_refused_at_bootstrap(): void
    {
        $handler = new class () {
            #[TimeToLive(1000)]
            #[Asynchronous('orders')]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
            }
        };
        $app = require __DIR__ . '/../Application/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->instance($handler::class, $handler);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Handler ' . $handler::class . '::place (endpoint `place_order_handler`) has #[TimeToLive], but message channel `orders` does not expire messages, so the message would stay in the channel until it is handled. Remove #[TimeToLive] from this handler, or send it through a message channel that expires messages.');

        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $app,
            extensionObjects: [LaravelQueueMessageChannelBuilder::create('orders', 'database')],
            enabledModules: [],
        );
    }
}
