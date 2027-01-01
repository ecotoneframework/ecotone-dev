<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Recoverability;

use Ecotone\Api\Dbal\ErrorCode\DeadLetterErrorCode;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Messaging\PollableChannel;
use Ecotone\Dbal\Tracing\FlowTrackingScope;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ErrorChannelExceptionMessages;
use Ecotone\Messaging\Gateway\HeadersGivenToConsoleCommand;
use Ecotone\Messaging\Gateway\MessagingEntrypointService;
use Ecotone\Messaging\Handler\ChannelResolver;
use Ecotone\Messaging\Handler\Recoverability\ReplayChannels;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Modelling\MessageHandling\Distribution\HeadersKeptInThisService;

/**
 * licence Apache-2.0
 */
final class DeadLetterHandler
{
    private const LISTED_AT_ONCE = 100;

    public function __construct(
        private DeadLetterStore $deadLetterStore,
        private MessageBuilder $messageBuilder,
        private FlowTrackingScope $flowTracking,
        private ChannelResolver $channelResolver,
        private ReplayChannels $replayChannels,
        private DeadLetterReplayOrder $replayOrder,
        private HeadersGivenToConsoleCommand $headersGivenToConsoleCommand,
    ) {
    }

    /**
     * @return ErrorContext[]
     */
    public function list(int $limit, int $offset): array
    {
        return $this->deadLetterStore->list($limit, $offset);
    }

    public function show(string $messageId, ?MessageChannel $replyChannel = null): Message
    {
        $message = $this->deadLetterStore->find($messageId);
        if ($message === null) {
            throw InvalidArgumentException::create(
                "The dead letter holds no message with id {$messageId}: it was replayed or deleted already, or it was never stored here. "
                . 'List the messages it holds with DeadLetterGateway::list() or the ecotone:deadletter:list console command, '
                . 'and check that you are asking the dead letter gateway the message was stored through.',
                DeadLetterErrorCode::DeadLetterMessageNotFound
            );
        }

        if (! $replyChannel) {
            return $message;
        }

        return $this->messageBuilder->fromMessage($message)
            ->removeHeader(MessageHeaders::ROUTING_SLIP)
            ->setHeader(MessageHeaders::REPLY_CHANNEL, $replyChannel)
            ->build();
    }

    public function count(): int
    {
        return $this->deadLetterStore->count();
    }

    public function replay(string|array $messageId, MessagingEntrypointService $messagingEntrypoint, ?string $targetChannel = null, bool $ignorePartitionOrder = false): void
    {
        $this->assertTargetChannelExists($targetChannel);

        foreach ($ignorePartitionOrder ? (array) $messageId : $this->startsOf((array) $messageId) as $id) {
            $this->replayMessage(messageId: $id, messagingEntrypoint: $messagingEntrypoint, targetChannel: $targetChannel, ignorePartitionOrder: $ignorePartitionOrder);
        }
    }

    public function replayAll(MessagingEntrypointService $messagingEntrypoint, ?string $targetChannel = null): void
    {
        $this->assertTargetChannelExists($targetChannel);

        foreach ($this->replayOrder->replayableOf($this->storedMessageIds()) as $messageId) {
            $this->replayMessage(messageId: $messageId, messagingEntrypoint: $messagingEntrypoint, targetChannel: $targetChannel, ignorePartitionOrder: false);
        }
    }

    /**
     * @param list<string> $messageIds
     * @return list<string>
     */
    public function startsOf(array $messageIds): array
    {
        return array_values(array_unique(array_map($this->replayOrder->startOf(...), $messageIds)));
    }

    /**
     * @return list<string>
     */
    private function storedMessageIds(): array
    {
        $messageIds = [];
        for ($offset = 0; $errorContexts = $this->deadLetterStore->list(self::LISTED_AT_ONCE, $offset); $offset += self::LISTED_AT_ONCE) {
            foreach ($errorContexts as $errorContext) {
                $messageIds[] = $errorContext->getMessageId();
            }
        }

        return $messageIds;
    }

    public function delete(string|array $messageId): void
    {
        foreach ((array) $messageId as $id) {
            $this->deadLetterStore->delete($id);
        }
    }

    public function deleteAll(): void
    {
        $this->deadLetterStore->deleteAll();
    }

    public function store(Message $message): void
    {
        $this->deadLetterStore->store($message);
    }

    public function assertTargetChannelExists(?string $targetChannel): void
    {
        if ($targetChannel === null) {
            return;
        }
        if (! $this->channelResolver->hasChannelWithName($targetChannel)) {
            throw InvalidArgumentException::create(ErrorChannelExceptionMessages::cannotReplayToUnknownChannel($targetChannel), DeadLetterErrorCode::DeadLetterReplayToUnknownChannel);
        }
        if (! $this->channelResolver->resolve($targetChannel) instanceof PollableChannel) {
            throw InvalidArgumentException::create(ErrorChannelExceptionMessages::cannotReplayToNonAsynchronousChannel($targetChannel), DeadLetterErrorCode::DeadLetterReplayToNonAsynchronousChannel);
        }
    }

    /**
     * @return array<string, string>
     */
    private function missingHeadersGivenAtTheReplayOf(Message $message): array
    {
        return array_intersect_key(
            $this->headersGivenToConsoleCommand->stillInForce(),
            array_flip(HeadersKeptInThisService::namesWithoutHeaderIn($message->getHeaders()->headers())),
        );
    }

    private function replayMessage(string $messageId, MessagingEntrypointService $messagingEntrypoint, ?string $targetChannel, bool $ignorePartitionOrder): void
    {
        $message = $ignorePartitionOrder
            ? $this->replayOrder->ignoringPartitionOrder($messageId, $this->show($messageId))
            : $this->replayOrder->releasing($messageId, $this->show($messageId));
        $hasPolledChannel = $message->getHeaders()->containsKey(MessageHeaders::POLLED_CHANNEL_NAME);
        $hasInboundRequestChannel = $message->getHeaders()->containsKey(MessageHeaders::INBOUND_REQUEST_CHANNEL);
        $hasRoutingSlip = $message->getHeaders()->containsKey(MessageHeaders::ROUTING_SLIP);

        if ($targetChannel === null && ! $hasPolledChannel && ! $hasInboundRequestChannel && ! $hasRoutingSlip) {
            throw InvalidArgumentException::create(ErrorChannelExceptionMessages::cannotReplyToDeadLetterMessage($messageId), DeadLetterErrorCode::DeadLetterReplayWithoutTargetChannel);
        }

        if ($targetChannel !== null) {
            $entrypoint = $targetChannel;
            $message = $this->messageBuilder->fromMessage($message)->removeHeader(ReplayChannels::NOT_SENT)->build();
        } elseif ($hasPolledChannel) {
            $entrypoint = $message->getHeaders()->get(MessageHeaders::POLLED_CHANNEL_NAME);
        } elseif ($hasInboundRequestChannel) {
            $entrypoint = $message->getHeaders()->get(MessageHeaders::INBOUND_REQUEST_CHANNEL);
        } else {
            $routingSlip = $message->getHeaders()->resolveRoutingSlip();
            $entrypoint = array_shift($routingSlip);

            $message = $this->messageBuilder->fromMessage($message)
                ->setRoutingSlip($routingSlip)
                ->build();
        }

        $message = $this->messageBuilder->fromMessage($message)
            ->removeHeaders(ErrorContext::WHOLE_ERROR_CONTEXT)
            ->setMultipleHeaders($this->missingHeadersGivenAtTheReplayOf($message))
            ->setHeader(ErrorContext::DLQ_MESSAGE_REPLIED, '1')
            ->setHeader(
                MessagingEntrypointService::ENTRYPOINT,
                $this->replayChannels->of($entrypoint)
            )
            ->build();

        $this->flowTracking->publishingStepsAfterCommit(fn () => $this->flowTracking->storingSpansOf(function () use ($messagingEntrypoint, $message, $messageId): void {
            $messagingEntrypoint->sendMessage($message);
            $this->deadLetterStore->delete($messageId);
        }));
    }
}
