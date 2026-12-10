<?php

declare(strict_types=1);

namespace Test;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\TimeToLive;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Symfony\SymfonyMessengerMessageChannelBuilder;
use Ecotone\Messaging\Config\ConfigurationException;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeliveryAttributesRefusedBySymfonyMessengerTest extends WebTestCase
{
    public function test_a_handler_with_time_to_live_on_a_symfony_messenger_channel_is_refused_at_bootstrap(): void
    {
        $handler = new class () {
            #[TimeToLive(1000)]
            #[Asynchronous('messenger_async')]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Handler ' . $handler::class . '::place (endpoint `place_order_handler`) has #[TimeToLive], but message channel `messenger_async` does not expire messages, so the message would stay in the channel until it is handled. Remove #[TimeToLive] from this handler, or send it through a message channel that expires messages.');

        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $this->bootKernel()->getContainer(),
            extensionObjects: [SymfonyMessengerMessageChannelBuilder::create('messenger_async')],
            enabledModules: [],
        );
    }
}
