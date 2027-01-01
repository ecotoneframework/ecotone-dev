<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Fixture\HighThroughputPublishing;

use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\PollableChannel;
use Ecotone\Messaging\Channel\BatchSupportingMessageChannel;
use Ecotone\Messaging\Channel\DeliveryConfirmation\PendingDeliveryRegistry;
use Ecotone\Messaging\Channel\DeliveryConfirmation\PublishingFailedException;
use Ecotone\Test\StaticMessageBuilder;

/**
 * licence Apache-2.0
 */
final class HighThroughputTestChannel implements PollableChannel, BatchSupportingMessageChannel
{
    /** @var Message[] */
    private array $queue = [];

    public function __construct(
        private string $channelName,
        private PendingDeliveryRegistry $pendingDeliveryRegistry,
        private MessageBuilder $messageBuilder,
        private ?string $deliveryFailureReason = null,
    ) {
    }

    public function send(Message $message): void
    {
        $payload = $message->getPayload();

        if ($payload instanceof BatchMessage) {
            foreach ($payload->entries as $entry) {
                $this->queue[] = StaticMessageBuilder::withPayload($entry['payload'])
                    ->setMultipleHeaders($entry['headers'])
                    ->build();
            }
        } else {
            $this->queue[] = $message;
        }

        $pendingDelivery = new TestPendingDelivery(message: $message, channelName: $this->channelName, messageBuilder: $this->messageBuilder, failureReason: $this->deliveryFailureReason);

        if (! $this->pendingDeliveryRegistry->isScopeActive()) {
            $deliveryResult = $pendingDelivery->awaitDelivery();
            if (! $deliveryResult->isSuccessful()) {
                throw PublishingFailedException::withFailedDeliveries($deliveryResult->getFailedDeliveries());
            }

            return;
        }

        $this->pendingDeliveryRegistry->register($this->channelName, $pendingDelivery);
    }

    public function receive(): ?Message
    {
        return array_shift($this->queue) ?: null;
    }

    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        return $this->receive();
    }

    public function onConsumerStop(): void
    {
    }

    public function supportsBatchMessages(): bool
    {
        return true;
    }

    public function __toString(): string
    {
        return 'high throughput test: ' . $this->channelName;
    }
}
