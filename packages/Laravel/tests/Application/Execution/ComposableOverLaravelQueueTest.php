<?php

declare(strict_types=1);

namespace Test\Ecotone\Laravel\Application\Execution;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Laravel\LaravelQueueMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ComposableOverLaravelQueueTest extends TestCase
{
    public function test_composable_unit_with_a_handler_on_a_laravel_queue_channel_is_refused(): void
    {
        $handlers = new class () {
            #[Asynchronous('composable_printer')]
            #[CommandHandler('ticket.print', endpointId: 'ticket.print.endpoint')]
            public function print(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handlers::class . '::print (`ticket.print`) of composable unit `printer` is #[Asynchronous] on `composable_printer`, registered with ' . LaravelQueueMessageChannelBuilder::class . ", which is not a queue channel separate applications can share: the participants of a service meet on a message broker or a database each of them connects to, so the service application has no queue to send to. Register it as a queue channel of the transport the service is on, for example AmqpBackedMessageChannelBuilder::create('composable_printer'), or SimpleMessageChannelBuilder::createQueueChannel('composable_printer') in tests.");

        EcotoneLite::composableUnitFlowTesting(
            'printer',
            [$handlers::class],
            [$handlers],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'),
                LaravelQueueMessageChannelBuilder::create('composable_printer', 'database'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
