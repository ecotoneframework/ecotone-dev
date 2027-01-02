<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Test\LicenceTesting;
use Error;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * licence Apache-2.0
 * @internal
 */
final class KafkaBrokerConfigurationTest extends TestCase
{
    public function test_the_bootstrap_servers_are_the_only_broker_setting_needed_to_send_and_receive(): void
    {
        $servers = [getenv('KAFKA_DSN') ?: 'localhost:9094'];
        $broker = KafkaBrokerConfiguration::createWithDefaults($servers);
        $orders = new class () {
            private array $placed = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'place_order')]
            public function place(string $orderId): void
            {
                $this->placed[] = $orderId;
            }

            #[QueryHandler('order.placed')]
            public function placed(): array
            {
                return $this->placed;
            }
        };
        $topic = Uuid::v7()->toRfc4122();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, $broker],
            extensionObjects: [KafkaMessageChannelBuilder::create(channelName: 'orders', topicName: $topic, messageGroupId: $topic)],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('order.place', 'order-1');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));

        self::assertSame(['order-1'], $ecotone->sendQueryWithRouting('order.placed'));
        self::assertSame(['bootstrapServers' => $servers], get_object_vars($broker));
    }

    public function test_the_constructor_no_longer_accepts_the_ignored_testing_option(): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Unknown named parameter $setupForTesting');

        new KafkaBrokerConfiguration(['broker:9092'], ...$this->obsoleteTestingOption());
    }

    public function test_the_factory_no_longer_accepts_the_ignored_testing_option(): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Unknown named parameter $setupForTesting');

        KafkaBrokerConfiguration::createWithDefaults(...$this->obsoleteTestingOption());
    }

    private function obsoleteTestingOption(): array
    {
        return ['setupForTesting' => true];
    }
}
