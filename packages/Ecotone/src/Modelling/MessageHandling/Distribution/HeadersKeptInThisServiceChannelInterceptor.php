<?php

declare(strict_types=1);

namespace Ecotone\Modelling\MessageHandling\Distribution;

use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Messaging\Channel\AbstractChannelInterceptor;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\MessageWithLeftOutHeaders;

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
 */
final class HeadersKeptInThisServiceChannelInterceptor extends AbstractChannelInterceptor
{
    public function __construct(private bool $sendsToAnotherService, private MessageBuilder $messageBuilder)
    {
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        $headers = MessageWithLeftOutHeaders::everyHeaderOf($message);
        $isDistributed = HeadersKeptInThisService::isDistributed($headers);
        $keptHeaders = $this->keptHeadersIn($headers, $isDistributed);
        $messageToSend = $keptHeaders === [] ? $message : MessageWithLeftOutHeaders::movingBeside(message: $message, headers: $keptHeaders, messageBuilder: $this->messageBuilder);
        $payload = $messageToSend->getPayload();

        return $payload instanceof BatchMessage ? $this->withEntriesKeepingTheirHeaders(message: $messageToSend, batch: $payload, isBatchDistributed: $isDistributed) : $messageToSend;
    }

    /**
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    private function keptHeadersIn(array $headers, bool $isDistributed): array
    {
        if (! $isDistributed) {
            return array_intersect_key($headers, [DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE => true]);
        }

        return $this->sendsToAnotherService
            ? [...HeadersKeptInThisService::namedWithTheirMarkIn($headers), ...array_intersect_key($headers, array_flip(ErrorContext::WHOLE_ERROR_CONTEXT))]
            : [];
    }

    private function withEntriesKeepingTheirHeaders(Message $message, BatchMessage $batch, bool $isBatchDistributed): Message
    {
        return MessageWithLeftOutHeaders::keepingBeside(
            $this->messageBuilder->fromMessage(MessageWithLeftOutHeaders::withoutLeftOutHeaders($message))
                ->setPayload(BatchMessage::fromEntries(array_map(
                    function (array $entry) use ($isBatchDistributed): array {
                        $headers = MessageWithLeftOutHeaders::everyHeaderOfBatchEntry($entry);

                        return MessageWithLeftOutHeaders::movingBesideOfBatchEntry($entry, $this->keptHeadersIn($headers, $isBatchDistributed || HeadersKeptInThisService::isDistributed($headers)));
                    },
                    $batch->entries,
                )))
                ->build(),
            MessageWithLeftOutHeaders::leftOutHeadersOf($message),
        );
    }
}
