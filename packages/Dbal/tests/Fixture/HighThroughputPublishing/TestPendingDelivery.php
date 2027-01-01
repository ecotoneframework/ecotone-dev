<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Fixture\HighThroughputPublishing;

use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Channel\DeliveryConfirmation\DeliveryResult;
use Ecotone\Messaging\Channel\DeliveryConfirmation\FailedDelivery;
use Ecotone\Messaging\Channel\DeliveryConfirmation\PendingDelivery;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\MessageWithLeftOutHeaders;

/**
 * licence Apache-2.0
 */
final class TestPendingDelivery implements PendingDelivery
{
    private bool $awaited = false;

    public function __construct(
        private Message $message,
        private string $channelName,
        private MessageBuilder $messageBuilder,
        private ?string $failureReason = null,
    ) {
    }

    public function awaitDelivery(): DeliveryResult
    {
        $this->awaited = true;

        if ($this->failureReason !== null) {
            return DeliveryResult::withFailedDeliveries(array_map(
                fn (Message $message): FailedDelivery => new FailedDelivery(message: $message, failureReason: $this->failureReason, channelName: $this->channelName),
                $this->deliveredMessages(),
            ));
        }

        return DeliveryResult::successful();
    }

    public function isAwaited(): bool
    {
        return $this->awaited;
    }

    /**
     * @return Message[]
     */
    private function deliveredMessages(): array
    {
        $payload = $this->message->getPayload();

        return $payload instanceof BatchMessage
            ? array_map(fn (array $entry): Message => MessageWithLeftOutHeaders::fromBatchEntry($entry, $this->messageBuilder), $payload->entries)
            : [$this->message];
    }
}
