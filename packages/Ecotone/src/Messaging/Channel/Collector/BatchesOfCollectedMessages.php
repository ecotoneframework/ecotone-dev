<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\Collector;

use ArrayObject;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\MessageWithLeftOutHeaders;
use Ecotone\Messaging\Execution\ExecutionScope;
use Ecotone\Modelling\MessageHandling\Distribution\HeadersKeptInThisService;

/**
 * licence Apache-2.0
 */
final class BatchesOfCollectedMessages
{
    public function __construct(private MessageBuilder $messageBuilder)
    {
    }

    /**
     * @param Message[] $collectedMessages
     */
    public function send(array $collectedMessages, MessageChannel $messageChannel): void
    {
        $idsOfBatchesInSending = $this->idsOfBatchesInSending();
        foreach ($this->entriesByKeptHeaders($collectedMessages) as $entries) {
            $batch = $this->messageBuilder->withPayload(BatchMessage::fromEntries($entries))->build();
            $batchId = $batch->getHeaders()->getMessageId();
            $idsOfBatchesInSending[$batchId] = true;
            try {
                $messageChannel->send($batch);
            } finally {
                unset($idsOfBatchesInSending[$batchId]);
            }
        }
    }

    public function isCombined(Message $batch): bool
    {
        return isset($this->idsOfBatchesInSending()[$batch->getHeaders()->getMessageId()]);
    }

    /**
     * @param Message[] $collectedMessages
     * @return array<string, list<array{payload: mixed, headers: array<string, mixed>, leftOutHeaders?: array<string, mixed>}>>
     */
    private function entriesByKeptHeaders(array $collectedMessages): array
    {
        $entriesByKeptHeaders = [];
        foreach ($collectedMessages as $collectedMessage) {
            $payload = $collectedMessage->getPayload();
            foreach ($payload instanceof BatchMessage ? $payload->entries : [MessageWithLeftOutHeaders::toBatchEntry($collectedMessage)] as $entry) {
                $keptHeaders = HeadersKeptInThisService::namedWithTheirMarkIn(MessageWithLeftOutHeaders::everyHeaderOfBatchEntry($entry));
                ksort($keptHeaders);
                $entriesByKeptHeaders[serialize($keptHeaders)][] = $entry;
            }
        }

        return $entriesByKeptHeaders;
    }

    /**
     * @return ArrayObject<string, true>
     */
    private function idsOfBatchesInSending(): ArrayObject
    {
        return ExecutionScope::stateOf($this, static fn (): ArrayObject => new ArrayObject());
    }
}
