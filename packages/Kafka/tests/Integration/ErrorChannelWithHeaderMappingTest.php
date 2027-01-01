<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaHeader;
use Ecotone\Api\Kafka\KafkaMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Kafka\Configuration\TopicConfiguration;
use Ecotone\Test\LicenceTesting;
use Ecotone\Test\StubLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Kafka\ConnectionTestCase;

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
 * @internal
 */
#[RunTestsInSeparateProcesses]
final class ErrorChannelWithHeaderMappingTest extends ConnectionTestCase
{
    public static function keyHeaders(): iterable
    {
        yield 'target partition key' => [KafkaHeader::KAFKA_TARGET_PARTITION_KEY_HEADER_NAME, 'customer-1', 'customer-1'];
        yield 'aggregate id of a command' => ['ecotone.modelling.aggregate.id', '{"orderId":"order-1"}', 'order-1'];
        yield 'aggregate id of an event' => ['_aggregate_id', 'order-1', 'order-1'];
    }

    #[DataProvider('keyHeaders')]
    public function test_key_header_left_out_by_the_mapping_is_not_the_partition_key_of_an_error_message(string $header, string $value, string $key): void
    {
        $received = $this->errorMessageOfFailedHandler('tenant', [$header => $value, 'tenant' => 'acme', 'secret' => 'left-out']);

        self::assertSame($received[MessageHeaders::MESSAGE_ID], $received[KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME]);
        self::assertSame('acme', $received['tenant']);
        self::assertArrayNotHasKey('secret', $received);
        self::assertArrayNotHasKey($header, $received);
    }

    #[DataProvider('keyHeaders')]
    public function test_key_header_the_mapping_lets_through_is_the_partition_key_of_an_error_message(string $header, string $value, string $key): void
    {
        $received = $this->errorMessageOfFailedHandler('tenant,' . $header, [$header => $value]);

        self::assertSame($key, $received[KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME]);
    }

    public function test_error_message_with_an_unreadable_aggregate_id_is_kept_with_its_message_id_as_key(): void
    {
        $logger = StubLogger::create();

        $received = $this->errorMessageOfFailedHandler(mapping: '*', metadata: ['ecotone.modelling.aggregate.id' => 'unreadable-value'], logger: $logger);

        self::assertSame($received[MessageHeaders::MESSAGE_ID], $received[KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME]);
        $lines = array_values(array_filter($logger->getError(), fn (string $line): bool => str_contains($line, '`ecotone.modelling.aggregate.id`')));
        self::assertCount(1, $lines);
        self::assertStringNotContainsString('unreadable-value', $lines[0]);
    }

    public function test_error_message_whose_event_aggregate_id_is_an_array_is_kept_with_its_message_id_as_key(): void
    {
        $received = $this->errorMessageOfFailedHandler('tenant', ['_aggregate_id' => ['order-1']]);

        self::assertSame($received[MessageHeaders::MESSAGE_ID], $received[KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME]);
    }

    public static function mappingsOfOrdinaryMessages(): iterable
    {
        foreach (self::keyHeaders() as $name => [$header, $value, $key]) {
            foreach (['one by one' => false, 'in a batch' => true] as $sent => $highThroughput) {
                yield "{$name}, no mapping, {$sent}" => [null, $highThroughput, $header, $value, $key];
                yield "{$name}, let through, {$sent}" => ['tenant,' . $header, $highThroughput, $header, $value, $key];
                yield "{$name}, left out, {$sent}" => ['tenant', $highThroughput, $header, $value, null];
            }
        }
    }

    #[DataProvider('mappingsOfOrdinaryMessages')]
    public function test_partition_key_of_an_ordinary_message_is_the_key_header_the_channel_sends_otherwise_its_message_id(?string $mapping, bool $highThroughput, string $header, string $value, ?string $key): void
    {
        $shop = new class () {
            private array $received = [];

            #[CommandHandler('order.place')]
            public function place(#[Headers] array $headers, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('order.placed', 'espresso', metadata: $headers['of_event']);
                $eventBus->publishWithRouting('order.placed', 'latte', metadata: $headers['of_event']);
            }

            #[Asynchronous('orders')]
            #[EventHandler('order.placed', endpointId: 'order.placed.endpoint')]
            public function onPlaced(string $order, #[Headers] array $headers): void
            {
                $this->received[] = $headers;
            }

            #[QueryHandler('received.headers')]
            public function receivedHeaders(): array
            {
                return $this->received;
            }
        };
        $channel = KafkaMessageChannelBuilder::create('orders', topicName: Uuid::v7()->toRfc4122());
        $channel = $mapping === null ? $channel : $channel->withHeaderMapping($mapping);
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$shop::class],
            containerOrAvailableServices: [$shop, KafkaBrokerConfiguration::class => self::getConnection()],
            extensionObjects: [$highThroughput ? $channel->withHighThroughputPublishing() : $channel],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('order.place', 'both', metadata: ['of_event' => [$header => $value, 'tenant' => 'acme']]);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithDefaults()->withHandledMessageLimit(2)->withExecutionTimeLimitInMilliseconds(20000)->withStopOnError(true));

        $received = $ecotone->sendQueryWithRouting('received.headers');
        self::assertCount(2, $received);
        foreach ($received as $headers) {
            self::assertSame($key ?? $headers[MessageHeaders::MESSAGE_ID], $headers[KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME]);
        }
    }

    public function test_failure_at_the_delivery_confirmation_brings_the_left_out_headers_to_the_error_channel(): void
    {
        $shop = new class () {
            private array $failed = [];

            #[CommandHandler('order.place')]
            public function place(string $order, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('order.placed', 'small', metadata: ['tenant' => 'acme', 'secret' => 'secret of small']);
                $eventBus->publishWithRouting('order.placed', 'large', metadata: ['tenant' => 'acme', 'secret' => 'secret of large']);
            }

            #[Asynchronous('orders')]
            #[EventHandler('order.placed', endpointId: 'order.placed.endpoint')]
            public function onPlaced(string $order): void
            {
            }

            #[InternalHandler('failed_orders')]
            public function failed(Message $message): void
            {
                $this->failed[] = $message->getHeaders()->headers();
            }

            #[QueryHandler('failed.headers')]
            public function failedHeaders(): array
            {
                return $this->failed;
            }
        };
        $topicName = Uuid::v7()->toRfc4122();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$shop::class],
            containerOrAvailableServices: [$shop, KafkaBrokerConfiguration::class => KafkaBrokerConfiguration::createWithDefaults(['localhost:1'])],
            extensionObjects: [
                KafkaMessageChannelBuilder::create('orders', topicName: $topicName)->withHeaderMapping('tenant')->withHighThroughputPublishing(),
                TopicConfiguration::createWithDefaults($topicName)->setConfiguration('message.timeout.ms', '1000'),
                PollableChannelConfiguration::create('orders', RetryTemplateBuilder::fixedBackOff(1)->maxRetries(1))->withErrorChannel('failed_orders'),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: [MessageHeaders::MESSAGE_ID => 'command-id', MessageHeaders::MESSAGE_CORRELATION_ID => 'correlation-id']);

        $failed = $ecotone->sendQueryWithRouting('failed.headers');
        self::assertSame(['secret of small', 'secret of large'], array_column($failed, 'secret'));
        self::assertSame('correlation-id', $failed[0][MessageHeaders::MESSAGE_CORRELATION_ID]);
        self::assertSame('command-id', $failed[0][MessageHeaders::PARENT_MESSAGE_ID]);
    }

    private function errorMessageOfFailedHandler(string $mapping, array $metadata, ?StubLogger $logger = null): array
    {
        $topicName = Uuid::v7()->toRfc4122();
        $failing = new class () {
            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                throw new RuntimeException('refused');
            }
        };
        $sender = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$failing::class],
            containerOrAvailableServices: [$failing, 'logger' => $logger ?? StubLogger::create(), KafkaBrokerConfiguration::class => self::getConnection()],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('orders'),
                KafkaMessageChannelBuilder::create('failed_orders', topicName: $topicName)->withHeaderMapping($mapping),
                PollingMetadata::create('orders')->withErrorChannelName('failed_orders')->withHandledMessageLimit(1),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $sender->sendCommandWithRouting('order.place', 'espresso', metadata: $metadata);
        $sender->run('orders');

        $reader = new class () {
            private array $headers = [];

            #[InternalHandler('failed_orders', endpointId: 'failed_orders.reader')]
            public function read(Message $message): void
            {
                $this->headers = $message->getHeaders()->headers();
            }

            #[QueryHandler('read.headers')]
            public function headers(): array
            {
                return $this->headers;
            }
        };
        $receiver = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$reader::class],
            containerOrAvailableServices: [$reader, KafkaBrokerConfiguration::class => self::getConnection()],
            extensionObjects: [KafkaMessageChannelBuilder::create('failed_orders', topicName: $topicName)],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $receiver->run('failed_orders.reader', ExecutionPollingMetadata::createWithDefaults()->withHandledMessageLimit(1)->withExecutionTimeLimitInMilliseconds(20000)->withStopOnError(true));

        return $receiver->sendQueryWithRouting('read.headers');
    }
}
