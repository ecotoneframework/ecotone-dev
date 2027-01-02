<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Recoverability;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\PartitionDeadLetter;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Apache-2.0
 * @internal
 */
final class PartitionReplayPhpPayloadTest extends TestCase
{
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_held_in_memory_order_can_be_replayed_with_its_items_intact(bool $withObject): void
    {
        $handler = new class () {
            public bool $fail = true;
            public array $received = [];

            #[PartitionDeadLetter(partitionHeaderName: 'orderId', trackingName: 'orders')]
            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(array $items): void
            {
                if ($this->fail) {
                    throw new RuntimeException('shop offline');
                }
                $this->received[] = $items;
            }
        };
        $line = $withObject ? new class () {
            public string $product = 'coffee';

            public function __serialize(): array
            {
                throw new RuntimeException('An in-memory order line cannot be serialized.');
            }
        } : ['product' => 'coffee'];
        $items = ['lines' => [$line], 'quantity' => 2];

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('orders', conversionMediaType: MediaType::APPLICATION_X_PHP),
                ServiceConfiguration::createWithDefaults()->withDefaultSerializationMediaType(MediaType::APPLICATION_X_PHP)->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
                DbalConfiguration::createWithDefaults()->withDeadLetter(true),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $ecotone->sendCommandWithRouting(routingKey: 'order.place', command: $items, metadata: ['orderId' => 'order-1', MessageHeaders::MESSAGE_ID => 'a']);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        self::assertSame(1, $deadLetter->count());
        self::assertSame($items, $deadLetter->show('a')->getPayload());

        $handler->fail = false;
        $deadLetter->replay('a');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame([$items], $handler->received);
        self::assertSame(0, $deadLetter->count());
    }
}
