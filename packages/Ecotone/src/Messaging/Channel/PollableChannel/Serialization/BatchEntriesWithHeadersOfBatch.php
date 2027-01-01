<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\PollableChannel\Serialization;

use DateTimeInterface;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\DatePoint;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\Support\FrameworkHeaders;

/**
 * licence Apache-2.0
 */
final class BatchEntriesWithHeadersOfBatch
{
    private const HEADERS_OF_THE_BATCH_ITSELF = [
        MessageHeaders::MESSAGE_ID => true,
        MessageHeaders::TIMESTAMP => true,
        MessageHeaders::CONTENT_TYPE => true,
        MessageHeaders::TYPE_ID => true,
        MessageHeaders::CONTENT_ENCODING => true,
        MessageHeaders::SEQUENCE_NUMBER => true,
        MessageHeaders::SEQUENCE_SIZE => true,
        MessageHeaders::TRACING_DELIVERY => true,
    ];

    public function __construct(private MessageBuilder $messageBuilder)
    {
    }

    public function of(Message $message, BatchMessage $batch): Message
    {
        if (! $message->getHeaders()->containsKey(MessageHeaders::ROUTING_SLIP)) {
            return $message;
        }

        $givenHeaders = $this->headersGivenToEntries($message);

        return $this->messageBuilder->fromMessage($message)
            ->setPayload(BatchMessage::fromEntries(array_map(
                fn (array $entry): array => [...$entry, 'headers' => [MessageHeaders::CONTENT_TYPE => $this->contentTypeOf($entry['payload']), ...$givenHeaders, ...$entry['headers']]],
                $batch->entries,
            )))
            ->build();
    }

    private function contentTypeOf(mixed $payload): string
    {
        return MediaType::createApplicationXPHPWithTypeParameter(Type::createFromVariable($payload)->getTypeHint())->toString();
    }

    /**
     * @return array<string, mixed>
     */
    private function headersGivenToEntries(Message $message): array
    {
        $headers = $message->getHeaders()->headers();

        return [
            ...array_diff_key(FrameworkHeaders::unsetAggregateKeys(FrameworkHeaders::unsetEnqueueMetadata($headers)), self::HEADERS_OF_THE_BATCH_ITSELF),
            ...array_intersect_key($headers, [MessageHeaders::TIME_TO_LIVE => true]),
            ...$this->deliveryDelayOf($message),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deliveryDelayOf(Message $message): array
    {
        if (! $message->getHeaders()->containsKey(MessageHeaders::DELIVERY_DELAY)) {
            return [];
        }

        $delay = $message->getHeaders()->get(MessageHeaders::DELIVERY_DELAY);
        if ($delay instanceof DateTimeInterface) {
            $delay = DatePoint::createFromInterface($delay)->durationSince(DatePoint::createFromTimestamp($message->getHeaders()->getTimestamp()));
        }

        return [MessageHeaders::DELIVERY_DELAY => $delay instanceof Duration ? max(0, $delay->inMilliseconds()) : $delay];
    }
}
