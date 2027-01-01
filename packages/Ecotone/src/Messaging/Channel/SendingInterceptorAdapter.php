<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel;

use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Messaging\Channel\PollableChannel\SendRetries\SendRecovery;
use Ecotone\Messaging\Channel\PollableChannel\SendRetries\SendRetryChannelInterceptor;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\ChannelReleasingLeftOutHeaders;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\MessageWithLeftOutHeaders;
use Ecotone\Messaging\Support\Assert;
use Throwable;

/**
 * Class ChannelInterceptorAdapter
 * @package Ecotone\Messaging\Config
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 * @internal
 */
/**
 * licence Apache-2.0
 */
abstract class SendingInterceptorAdapter implements MessageChannelInterceptorAdapter
{
    /**
     * @var MessageChannel|MessageChannelInterceptorAdapter
     */
    protected $messageChannel;
    /**
     * @var ChannelInterceptor[]
     */
    protected array $sortedChannelInterceptors;
    private readonly MessageChannel $sendingChannel;

    /**
     * ChannelInterceptorAdapter constructor.
     * @param MessageChannel $messageChannel
     * @param ChannelInterceptor[] $sortedChannelInterceptors
     * @throws \Ecotone\Messaging\MessagingException
     */
    public function __construct(MessageChannel $messageChannel, array $sortedChannelInterceptors)
    {
        Assert::allInstanceOfType($sortedChannelInterceptors, ChannelInterceptor::class, code: MessagingErrorCode::ChannelInterceptorOfWrongType);
        $this->sortedChannelInterceptors = $sortedChannelInterceptors;

        $this->initialize($messageChannel);
        $this->sendingChannel = ChannelReleasingLeftOutHeaders::unlessDeliveriesAreHandedBackBy($messageChannel);
    }

    /**
     * @inheritDoc
     */
    public function send(Message $message): void
    {
        $this->sendThrough(channelInterceptors: $this->sortedChannelInterceptors, message: $message, target: $this->messageChannel, sendingChannel: $this->sendingChannel);
    }

    /**
     * @param class-string<ChannelInterceptor> $channelInterceptorClass
     */
    public function sendBehind(string $channelInterceptorClass, Message $message, MessageChannel $target): void
    {
        $position = array_search(needle: $channelInterceptorClass, haystack: array_map(static fn (ChannelInterceptor $channelInterceptor): string => $channelInterceptor::class, $this->sortedChannelInterceptors), strict: true);
        $behind = array_filter(array_slice($this->sortedChannelInterceptors, $position === false ? 0 : $position + 1), static fn (ChannelInterceptor $channelInterceptor): bool => ! $channelInterceptor instanceof CollectingChannelInterceptor);
        $this->sendThrough(channelInterceptors: $behind, message: $message, target: $target, sendingChannel: $target);
    }

    /**
     * @param ChannelInterceptor[] $channelInterceptors
     */
    private function sendThrough(array $channelInterceptors, Message $message, MessageChannel $target, MessageChannel $sendingChannel): void
    {
        $messageToSend = $message;
        $executedInterceptors = [];
        $isMessageDropped = false;
        try {
            foreach ($channelInterceptors as $channelInterceptor) {
                $transformedMessage = $channelInterceptor->preSend($messageToSend, $target);

                if ($transformedMessage === null) {
                    $isMessageDropped = true;

                    break;
                }

                $messageToSend = MessageWithLeftOutHeaders::keepingBesideHeadersTheInterceptorDidNotChange(beforeInterceptor: $messageToSend, afterInterceptor: $transformedMessage);
                $executedInterceptors[] = $channelInterceptor;
            }

            if (! $isMessageDropped) {
                $sendingChannel->send($messageToSend);
            }
        } catch (Throwable $exception) {
            $shouldThrow = true;
            $firstCleanupFailure = null;
            $reportedFailure = $exception;
            foreach ($executedInterceptors as $channelInterceptor) {
                try {
                    if ($reportedFailure !== null && $channelInterceptor instanceof SendRetryChannelInterceptor) {
                        $recovery = $this->recoverPrepared(
                            sendRetry: $channelInterceptor,
                            notExecutedPreparations: array_filter($channelInterceptors, static fn (ChannelInterceptor $preparation): bool => $preparation instanceof SendRetryPreparingChannelInterceptor && ! in_array($preparation, $executedInterceptors, true)),
                            message: $messageToSend,
                            target: $target,
                            sendingChannel: $sendingChannel,
                            failure: $reportedFailure,
                        );
                        $shouldThrow = $shouldThrow && $recovery === SendRecovery::Failed;
                        $reportedFailure = $recovery === SendRecovery::Delivered ? null : $reportedFailure;

                        continue;
                    }
                    if ($channelInterceptor->afterSendCompletion($messageToSend, $target, $reportedFailure)) {
                        $shouldThrow = false;
                    }
                } catch (Throwable $cleanupFailure) {
                    $firstCleanupFailure ??= $cleanupFailure;
                }
            }

            if ($shouldThrow) {
                throw $exception;
            }

            $this->executePostSend(messageToSend: $messageToSend, executedInterceptors: $executedInterceptors, firstCleanupFailure: $firstCleanupFailure, target: $target);

            return;
        }

        $firstCleanupFailure = null;
        foreach ($executedInterceptors as $channelInterceptor) {
            try {
                $channelInterceptor->afterSendCompletion($messageToSend, $target, null);
            } catch (Throwable $cleanupFailure) {
                $firstCleanupFailure ??= $cleanupFailure;
            }
        }

        $this->executePostSend(messageToSend: $messageToSend, executedInterceptors: $executedInterceptors, firstCleanupFailure: $firstCleanupFailure, target: $target);
    }

    /**
     * @param ChannelInterceptor[] $notExecutedPreparations
     */
    private function recoverPrepared(SendRetryChannelInterceptor $sendRetry, array $notExecutedPreparations, Message $message, MessageChannel $target, MessageChannel $sendingChannel, Throwable $failure): SendRecovery
    {
        $executedPreparations = [];
        try {
            foreach ($notExecutedPreparations as $preparation) {
                $preparation->preSend($message, $target);
                $executedPreparations[] = $preparation;
            }

            return $sendRetry->recover($message, $sendingChannel, $failure);
        } finally {
            foreach (array_reverse($executedPreparations) as $preparation) {
                $preparation->afterSendCompletion($message, $target, null);
            }
        }
    }

    /**
     * @param ChannelInterceptor[] $executedInterceptors
     */
    private function executePostSend(Message $messageToSend, array $executedInterceptors, ?Throwable $firstCleanupFailure, MessageChannel $target): void
    {
        foreach ($executedInterceptors as $channelInterceptor) {
            try {
                $channelInterceptor->postSend($messageToSend, $target);
            } catch (Throwable $cleanupFailure) {
                $firstCleanupFailure ??= $cleanupFailure;
            }
        }

        if ($firstCleanupFailure !== null) {
            throw $firstCleanupFailure;
        }
    }

    /**
     * @inheritDoc
     */
    public function getInternalMessageChannel(): MessageChannel
    {
        if ($this->messageChannel instanceof MessageChannelInterceptorAdapter) {
            return $this->messageChannel->getInternalMessageChannel();
        }

        return $this->messageChannel;
    }

    /**
     * @param MessageChannel $messageChannel
     */
    protected function initialize(MessageChannel $messageChannel): void
    {
        $this->messageChannel = $messageChannel;
    }
}
