<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\PollableChannel\InMemory;

use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Channel\DelayableQueueChannel;
use Ecotone\Messaging\Channel\QueueChannel;
use Ecotone\Messaging\Endpoint\AcknowledgementCallback;
use Ecotone\Messaging\MessagingException;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Messaging\Support\GenericMessage;

/**
 * licence Apache-2.0
 */
final class InMemoryAcknowledgeCallback implements AcknowledgementCallback
{
    public function __construct(
        private QueueChannel|DelayableQueueChannel $queueChannel,
        private Message                   $message,
        private FinalFailureStrategy      $failureStrategy = FinalFailureStrategy::RESEND,
        private bool                      $isAutoAcked = true,
        private InMemoryAcknowledgeStatus $status = InMemoryAcknowledgeStatus::AWAITING,
        private int                       $requeueCount = 0,
    ) {
    }

    public static function attachedTo(Message $message, QueueChannel|DelayableQueueChannel $queueChannel, FinalFailureStrategy $failureStrategy, bool $isAutoAcked, int $requeueCount = 0): Message
    {
        return GenericMessage::createWithArrayHeaders($message->getPayload(), [
            ...$message->getHeaders()->headers(),
            MessageHeaders::CONSUMER_ACK_HEADER_LOCATION => InMemoryQueueAcknowledgeInterceptor::ECOTONE_IN_MEMORY_QUEUE_ACK,
            InMemoryQueueAcknowledgeInterceptor::ECOTONE_IN_MEMORY_QUEUE_ACK => new self(
                queueChannel: $queueChannel,
                message: $message,
                failureStrategy: $failureStrategy,
                isAutoAcked: $isAutoAcked,
                requeueCount: $requeueCount,
            ),
        ]);
    }

    public function redeliverAsPutOn(MessageChannel $channel, Message $message): void
    {
        if ($channel === $this->queueChannel) {
            $this->message = $message;
        }
    }

    /**
     * @inheritDoc
     */
    public function getFailureStrategy(): FinalFailureStrategy
    {
        return $this->failureStrategy;
    }

    /**
     * @inheritDoc
     */
    public function isAutoAcked(): bool
    {
        return $this->isAutoAcked;
    }

    public function getStatus(): InMemoryAcknowledgeStatus
    {
        return $this->status;
    }

    /**
     * Mark the message as accepted
     */
    public function accept(): void
    {
        Assert::isTrue(in_array($this->status, [InMemoryAcknowledgeStatus::AWAITING, InMemoryAcknowledgeStatus::RESENT], true), 'Message was already acknowledged.', code: MessagingErrorCode::ChannelMessageAlreadyAcknowledged);
        $this->status = InMemoryAcknowledgeStatus::ACKED;
    }

    /**
     * Mark the message as rejected
     */
    public function reject(): void
    {
        Assert::isTrue(in_array($this->status, [InMemoryAcknowledgeStatus::AWAITING, InMemoryAcknowledgeStatus::RESENT], true), 'Message was already acknowledged.', code: MessagingErrorCode::ChannelMessageAlreadyAcknowledged);
        $this->status = InMemoryAcknowledgeStatus::IGNORED;
    }

    /**
     * Reject the message and requeue so that it will be redelivered
     */
    public function resend(): void
    {
        Assert::isTrue(in_array($this->status, [InMemoryAcknowledgeStatus::AWAITING, InMemoryAcknowledgeStatus::RESENT], true), 'Message was already acknowledged.', code: MessagingErrorCode::ChannelMessageAlreadyAcknowledged);

        $this->status = InMemoryAcknowledgeStatus::RESENT;
        $this->requeueCount++;

        if ($this->requeueCount > 100) {
            throw new MessagingException('Requeue loop was detected', MessagingErrorCode::ChannelRequeueLoopDetected);
        }

        $this->queueChannel->send($this->messageToRedeliver());
    }

    /**
     * Release the message back to the end of the channel
     */
    public function release(): void
    {
        Assert::isTrue(in_array($this->status, [InMemoryAcknowledgeStatus::AWAITING, InMemoryAcknowledgeStatus::RESENT], true), 'Message was already acknowledged.', code: MessagingErrorCode::ChannelMessageAlreadyAcknowledged);

        $this->status = InMemoryAcknowledgeStatus::RESENT;
        $this->requeueCount++;

        if ($this->requeueCount > 100) {
            throw new MessagingException('Requeue loop was detected', MessagingErrorCode::ChannelRequeueLoopDetected);
        }

        $this->queueChannel->sendToBeginning($this->messageToRedeliver());
    }

    /**
     * Requeue the message using the original mechanism
     */
    public function requeue(): void
    {
        Assert::isTrue(in_array($this->status, [InMemoryAcknowledgeStatus::AWAITING, InMemoryAcknowledgeStatus::RESENT], true), 'Message was already acknowledged.', code: MessagingErrorCode::ChannelMessageAlreadyAcknowledged);

        $this->status = InMemoryAcknowledgeStatus::RESENT;
        $this->requeueCount++;

        if ($this->requeueCount > 100) {
            throw new MessagingException('Requeue loop was detected', MessagingErrorCode::ChannelRequeueLoopDetected);
        }

        $this->queueChannel->send($this->messageToRedeliver());
    }

    private function messageToRedeliver(): Message
    {
        return self::attachedTo(
            message: $this->message,
            queueChannel: $this->queueChannel,
            failureStrategy: $this->failureStrategy,
            isAutoAcked: $this->isAutoAcked,
            requeueCount: $this->requeueCount,
        );
    }
}
