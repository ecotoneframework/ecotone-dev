<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\TimeToLive;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Test\LicenceTesting;
use Test\Ecotone\Kafka\ConnectionTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeliveryAttributesRefusedByKafkaTest extends ConnectionTestCase
{
    public function test_a_delayed_handler_on_a_kafka_channel_is_refused_at_bootstrap(): void
    {
        $handler = new class () {
            #[Delayed(seconds: 1)]
            #[Asynchronous('delivery_orders')]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . '::place (endpoint `place_order_handler`) has #[Delayed], but message channel `delivery_orders` does not delay messages, so the message would be handled as soon as it is sent. Remove #[Delayed] from this handler, or send it through a message channel that delays messages.');

        $this->bootstrap($handler);
    }

    public function test_a_handler_with_time_to_live_on_a_kafka_channel_is_refused_at_bootstrap(): void
    {
        $handler = new class () {
            #[TimeToLive(1000)]
            #[Asynchronous('delivery_orders')]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . '::place (endpoint `place_order_handler`) has #[TimeToLive], but message channel `delivery_orders` does not expire messages, so the message would stay in the channel until it is handled. Remove #[TimeToLive] from this handler, or send it through a message channel that expires messages.');

        $this->bootstrap($handler);
    }

    private function bootstrap(object $handler): void
    {
        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, KafkaBrokerConfiguration::class => self::getConnection()],
            extensionObjects: [KafkaMessageChannelBuilder::create('delivery_orders')],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
