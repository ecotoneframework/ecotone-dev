<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Gateway\MessagePublisher;
use Ecotone\Api\Kafka\ErrorCode\KafkaErrorCode;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaMessageChannelBuilder;
use Ecotone\Api\Kafka\KafkaPublisherConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Kafka\ConnectionTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
#[RunTestsInSeparateProcesses]
final class DeliveryTimeoutsTest extends TestCase
{
    public function test_a_deferred_publish_with_a_confirmation_timeout_fails_with_the_reason_kafka_reports(): void
    {
        $handler = new class () {
            #[CommandHandler('order.place')]
            public function placeOrder(string $order, #[Reference(MessagePublisher::class)] MessagePublisher $publisher): void
            {
                $publisher->send($order);
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$handler::class],
            [KafkaBrokerConfiguration::class => KafkaBrokerConfiguration::createWithDefaults(['unreachable:9092']), $handler],
            extensionObjects: [
                KafkaPublisherConfiguration::createWithDefaults(topicName: Uuid::v7()->toRfc4122())
                    ->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 600),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $this->expectExceptionMessage('Local: Message timed out');

        $ecotone->sendCommandWithRouting('order.place', 'espresso');
    }

    public function test_a_deferred_publish_to_a_channel_with_a_confirmation_timeout_fails_with_the_reason_kafka_reports(): void
    {
        $handler = new class () {
            #[CommandHandler('order.place')]
            public function placeOrder(string $order, EventBus $eventBus): void
            {
                $eventBus->publish(new OrderWasPlaced($order));
            }

            #[Asynchronous('orders')]
            #[EventHandler(endpointId: 'orders.notify')]
            public function notify(OrderWasPlaced $event): void
            {
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$handler::class, OrderWasPlaced::class],
            [KafkaBrokerConfiguration::class => KafkaBrokerConfiguration::createWithDefaults(['unreachable:9092']), $handler],
            extensionObjects: [
                KafkaMessageChannelBuilder::create('orders', topicName: $topic = Uuid::v7()->toRfc4122(), messageGroupId: $topic)
                    ->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 600),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $this->expectExceptionMessage('Local: Message timed out');

        $ecotone->sendCommandWithRouting('order.place', 'espresso');
    }

    public function test_a_publish_waits_for_the_message_timeout_set_in_the_configuration(): void
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [],
            [KafkaBrokerConfiguration::class => KafkaBrokerConfiguration::createWithDefaults(['unreachable:9092'])],
            extensionObjects: [
                KafkaPublisherConfiguration::createWithDefaults(topicName: Uuid::v7()->toRfc4122())
                    ->setConfiguration('message.timeout.ms', '13000'),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $this->expectExceptionMessage('Local: Message timed out');

        $ecotone->getGateway(MessagePublisher::class)->send('espresso');
    }

    public function test_a_confirmation_timeout_shorter_than_the_kafka_timeouts_set_beside_it_is_refused(): void
    {
        $this->expectExceptionCode(KafkaErrorCode::ConfirmationTimeoutShorterThanDeliveryTimeouts->value);
        $this->expectExceptionMessage("Kafka publisher `Ecotone\Api\Gateway\MessagePublisher` waits 10000 ms for delivery confirmation, but Kafka may take message.timeout.ms (20000 ms) plus request.timeout.ms (5000 ms) before it reports whether the message was stored, so a publish could be reported as failed and retried while Kafka still delivers it. Raise confirmationTimeoutInMilliseconds of withHighThroughputPublishing() to at least 25000, lower message.timeout.ms and request.timeout.ms with setConfiguration() so they add up to at most 10000, or leave the confirmation timeout out to wait as long as the Kafka timeouts.");

        EcotoneLite::bootstrapFlowTesting(
            [],
            [KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection()],
            extensionObjects: [
                KafkaPublisherConfiguration::createWithDefaults(topicName: Uuid::v7()->toRfc4122())
                    ->setConfiguration('message.timeout.ms', '20000')
                    ->setConfiguration('request.timeout.ms', '5000')
                    ->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 10000),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class OrderWasPlaced
{
    public function __construct(public readonly string $order)
    {
    }
}
