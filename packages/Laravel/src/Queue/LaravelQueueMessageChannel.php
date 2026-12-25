<?php

declare(strict_types=1);

namespace Ecotone\Laravel\Queue;

use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Laravel\ErrorCode\LaravelErrorCode;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Messaging\PollableChannel;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\OutboundMessage;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\OutboundMessageConverter;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Support\Assert;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\SyncQueue;

use function json_decode;
use function json_encode;

/**
 * licence Apache-2.0
 */
final class LaravelQueueMessageChannel implements PollableChannel
{
    public const ECOTONE_LARAVEL_ACKNOWLEDGE_HEADER = 'ecotone_laravel_consumer_acknowledge';

    private const PAYLOAD = 'payload';
    private const HEADERS = 'headers';

    public function __construct(
        private Factory $queueFactory,
        private string $connectionName,
        private string $queueName,
        private string $acknowledgeMode,
        private OutboundMessageConverter $outboundMessageConverter,
        private ConversionService $conversionService,
        private MessageBuilder $messageBuilder,
        private FinalFailureStrategy $finalFailureStrategy = FinalFailureStrategy::RESEND
    ) {

    }

    public function send(Message $message): void
    {
        $connection = $this->getConnection();

        $outboundMessage = $this->outboundMessageConverter->prepare($message, $this->conversionService);
        $jobName = $this->prepareJobName($message);
        $jobPayload = $this->prepareJobPayload($outboundMessage);

        if ($outboundMessage->getDeliveryDelay()) {
            $connection->laterOn(
                $this->queueName,
                ceil($outboundMessage->getDeliveryDelay() / 1000),
                $jobName,
                $jobPayload
            );

            return;
        }

        Assert::isTrue(! $connection instanceof SyncQueue, 'Sync mode is not supported for Laravel Queue Message Channel.', code: LaravelErrorCode::QueueSyncModeNotSupported);
        $connection->pushOn(
            $this->queueName,
            $jobName,
            $jobPayload
        );
    }

    public function receive(): ?Message
    {
        $connection = $this->getConnection();

        $job = $connection->pop($this->queueName);

        if (! $job) {
            return null;
        }

        $message = json_decode($job->getRawBody(), true, 512, JSON_THROW_ON_ERROR);
        $message = json_decode($message['data'], true, 512, JSON_THROW_ON_ERROR);
        $messageBuilder = $this->messageBuilder->withPayload($message[self::PAYLOAD])
            ->setMultipleHeaders($message[self::HEADERS]);

        $messageBuilder = $messageBuilder
            ->setHeader(
                MessageHeaders::CONSUMER_ACK_HEADER_LOCATION,
                self::ECOTONE_LARAVEL_ACKNOWLEDGE_HEADER
            )
            ->setHeader(
                self::ECOTONE_LARAVEL_ACKNOWLEDGE_HEADER,
                LaravelQueueAcknowledgementCallback::create($job, $this->finalFailureStrategy, $this->acknowledgeMode === LaravelQueueAcknowledgementCallback::AUTO_ACK)
            );

        return $messageBuilder
            ->build();
    }

    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        return $this->receive();
    }

    public function onConsumerStop(): void
    {
        // No cleanup needed for Laravel queue channels
    }

    private function getConnection(): Queue
    {
        return $this->queueFactory->connection($this->connectionName);
    }

    private function prepareJobPayload(OutboundMessage $outboundMessage): string|false
    {
        return json_encode([
            self::PAYLOAD => $outboundMessage->getPayload(),
            self::HEADERS => array_merge(
                $outboundMessage->getHeaders(),
                [MessageHeaders::CONTENT_TYPE => $outboundMessage->getContentType()]
            ),
        ], JSON_THROW_ON_ERROR);
    }

    private function prepareJobName(Message $message): mixed
    {
        return $message->getHeaders()->containsKey(MessageHeaders::ROUTING_SLIP)
            ? $message->getHeaders()->get(MessageHeaders::ROUTING_SLIP)
            : 'ecotone';
    }

    public function __toString(): string
    {
        return "laravel queue: {$this->connectionName}/{$this->queueName}";
    }
}
