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
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Kafka\Configuration\TopicConfiguration;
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

    public function test_a_confirmation_timeout_gives_the_kafka_timeout_left_unset_what_remains_of_it(): void
    {
        $ecotone = $this->bootstrapUnreachablePublisher(
            KafkaPublisherConfiguration::createWithDefaults(topicName: Uuid::v7()->toRfc4122())
                ->setConfiguration('message.timeout.ms', '800')
                ->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 1000),
        );

        $this->expectExceptionMessage('Local: Message timed out');

        $ecotone->sendCommandWithRouting('order.place', 'espresso');
    }

    public function test_both_kafka_timeouts_set_within_the_confirmation_timeout_are_applied(): void
    {
        $ecotone = $this->bootstrapUnreachablePublisher(
            KafkaPublisherConfiguration::createWithDefaults(topicName: Uuid::v7()->toRfc4122())
                ->setConfiguration('message.timeout.ms', '400')
                ->setConfiguration('request.timeout.ms', '200')
                ->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 1000),
        );

        $this->expectExceptionMessage('Local: Message timed out');

        $ecotone->sendCommandWithRouting('order.place', 'espresso');
    }

    public function test_a_confirmation_timeout_shorter_than_both_kafka_timeouts_set_beside_it_is_refused(): void
    {
        $this->expectExceptionCode(KafkaErrorCode::ConfirmationTimeoutShorterThanDeliveryTimeouts->value);
        $this->expectExceptionMessage('Kafka publisher `Ecotone\Api\Gateway\MessagePublisher` waits 10000 ms for delivery confirmation, but the Kafka timeouts set for it (message.timeout.ms 20000 ms, request.timeout.ms 5000 ms) leave Kafka no time to report within it whether the message was stored, so a publish could be reported as failed and retried while Kafka still delivers it. Raise confirmationTimeoutInMilliseconds of withHighThroughputPublishing() to at least 25000, lower message.timeout.ms and request.timeout.ms, or leave the confirmation timeout out to wait as long as the Kafka timeouts.');

        $this->bootstrapPublisher(
            KafkaPublisherConfiguration::createWithDefaults(topicName: Uuid::v7()->toRfc4122())
                ->setConfiguration('message.timeout.ms', '20000')
                ->setConfiguration('request.timeout.ms', '5000')
                ->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 10000),
        );
    }

    public function test_a_kafka_timeout_that_leaves_nothing_of_the_confirmation_timeout_to_the_other_is_refused(): void
    {
        $this->expectExceptionCode(KafkaErrorCode::ConfirmationTimeoutShorterThanDeliveryTimeouts->value);
        $this->expectExceptionMessage('Kafka publisher `Ecotone\Api\Gateway\MessagePublisher` waits 1000 ms for delivery confirmation, but the Kafka timeouts set for it (message.timeout.ms 1000 ms) leave Kafka no time to report within it whether the message was stored, so a publish could be reported as failed and retried while Kafka still delivers it. Raise confirmationTimeoutInMilliseconds of withHighThroughputPublishing() to at least 1001, lower message.timeout.ms, or leave the confirmation timeout out to wait as long as the Kafka timeouts.');

        $this->bootstrapPublisher(
            KafkaPublisherConfiguration::createWithDefaults(topicName: Uuid::v7()->toRfc4122())
                ->setConfiguration('message.timeout.ms', '1000')
                ->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 1000),
        );
    }

    public function test_the_kafka_timeouts_of_the_topic_count_against_the_confirmation_timeout(): void
    {
        $this->expectExceptionCode(KafkaErrorCode::ConfirmationTimeoutShorterThanDeliveryTimeouts->value);
        $this->expectExceptionMessage('the Kafka timeouts set for it (message.timeout.ms 20000 ms)');

        $this->bootstrapPublisher(
            KafkaPublisherConfiguration::createWithDefaults(topicName: $topic = Uuid::v7()->toRfc4122())
                ->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 10000),
            TopicConfiguration::createWithDefaults($topic)->setConfiguration('message.timeout.ms', '20000'),
        );
    }

    public function test_a_confirmation_timeout_that_leaves_kafka_no_longer_to_deliver_than_it_lingers_is_refused(): void
    {
        $this->expectExceptionCode(KafkaErrorCode::MessageTimeoutNotLongerThanLinger->value);
        $this->expectExceptionMessage('Kafka publisher `Ecotone\Api\Gateway\MessagePublisher` gives Kafka 4000 ms to deliver a message (message.timeout.ms), which is not longer than the 5000 ms Kafka waits to batch messages before it sends them (linger.ms), so Kafka would refuse every publish. Raise confirmationTimeoutInMilliseconds of withHighThroughputPublishing(), set message.timeout.ms above 5000 ms with setConfiguration(), or lower linger.ms with setConfiguration().');

        $this->bootstrapPublisher(
            KafkaPublisherConfiguration::createWithDefaults(topicName: Uuid::v7()->toRfc4122())
                ->setConfiguration('linger.ms', '5000')
                ->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 6000),
        );
    }

    public function test_the_kafka_timeouts_of_the_topic_count_against_the_confirmation_timeout_of_a_channel(): void
    {
        $this->expectExceptionCode(KafkaErrorCode::ConfirmationTimeoutShorterThanDeliveryTimeouts->value);
        $this->expectExceptionMessage('Kafka publisher `Ecotone\Api\Gateway\MessagePublisher::orders` waits 10000 ms for delivery confirmation, but the Kafka timeouts set for it (message.timeout.ms 20000 ms)');

        $this->bootstrapPublisher(
            KafkaMessageChannelBuilder::create('orders', topicName: $topic = Uuid::v7()->toRfc4122(), messageGroupId: $topic)
                ->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 10000),
            TopicConfiguration::createWithDefaults($topic)->setConfiguration('message.timeout.ms', '20000'),
        );
    }

    public function test_a_kafka_timeout_set_on_the_publisher_wins_over_the_one_of_its_topic(): void
    {
        $ecotone = $this->bootstrapUnreachablePublisher(
            KafkaPublisherConfiguration::createWithDefaults(topicName: $topic = Uuid::v7()->toRfc4122())
                ->setConfiguration('message.timeout.ms', '400')
                ->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 1000),
            TopicConfiguration::createWithDefaults($topic)->setConfiguration('message.timeout.ms', '20000'),
        );

        $this->expectExceptionMessage('Local: Message timed out');

        $ecotone->sendCommandWithRouting('order.place', 'espresso');
    }

    public function test_a_confirmation_timeout_of_a_channel_that_leaves_kafka_no_longer_to_deliver_than_batch_publishing_lingers_is_refused(): void
    {
        $this->expectExceptionCode(KafkaErrorCode::MessageTimeoutNotLongerThanLinger->value);
        $this->expectExceptionMessage('Kafka publisher `Ecotone\Api\Gateway\MessagePublisher::orders` gives Kafka 13 ms to deliver a message (message.timeout.ms), which is not longer than the 20 ms Kafka waits to batch messages before it sends them (linger.ms), so Kafka would refuse every publish.');

        $this->bootstrapPublisher(
            KafkaMessageChannelBuilder::create('orders', topicName: $topic = Uuid::v7()->toRfc4122(), messageGroupId: $topic)
                ->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 20),
        );
    }

    public function test_a_kafka_message_timeout_that_never_ends_is_refused(): void
    {
        $this->expectExceptionCode(KafkaErrorCode::MessageTimeoutNeverEnds->value);
        $this->expectExceptionMessage('Kafka publisher `Ecotone\Api\Gateway\MessagePublisher` sets message.timeout.ms to 0, so Kafka never stops trying to deliver a message and never reports a failure Ecotone could wait for: a publish reported as failed could still be delivered, and a retry would store it twice. Set message.timeout.ms to a positive number of milliseconds with setConfiguration(), or remove it to use the default of 20000 ms.');

        $this->bootstrapPublisher(
            KafkaPublisherConfiguration::createWithDefaults(topicName: Uuid::v7()->toRfc4122())
                ->setConfiguration('message.timeout.ms', '0'),
        );
    }

    private function bootstrapUnreachablePublisher(object ...$extensionObjects): FlowTestSupport
    {
        $handler = new class () {
            #[CommandHandler('order.place')]
            public function placeOrder(string $order, #[Reference(MessagePublisher::class)] MessagePublisher $publisher): void
            {
                $publisher->send($order);
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [$handler::class],
            [KafkaBrokerConfiguration::class => KafkaBrokerConfiguration::createWithDefaults(['unreachable:9092']), $handler],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function bootstrapPublisher(object ...$extensionObjects): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [],
            [KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection()],
            extensionObjects: $extensionObjects,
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
