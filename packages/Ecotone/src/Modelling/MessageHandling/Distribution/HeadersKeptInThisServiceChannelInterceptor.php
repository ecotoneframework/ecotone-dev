<?php

declare(strict_types=1);

namespace Ecotone\Modelling\MessageHandling\Distribution;

use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\ErrorMessage;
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
    public function __construct(private MessageBuilder $messageBuilder)
    {
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        if (ErrorMessage::isErrorMessage($message)) {
            return $message;
        }

        $keptHeaders = HeadersKeptInThisService::withTheirMarkIn(MessageWithLeftOutHeaders::everyHeaderOf($message));
        $messageToSend = $keptHeaders === [] ? $message : MessageWithLeftOutHeaders::movingBeside($message, $keptHeaders, $this->messageBuilder);
        $payload = $messageToSend->getPayload();

        return $payload instanceof BatchMessage ? $this->withEntriesKeepingTheirHeaders($messageToSend, $payload) : $messageToSend;
    }

    private function withEntriesKeepingTheirHeaders(Message $message, BatchMessage $batch): Message
    {
        return MessageWithLeftOutHeaders::keepingBeside(
            $this->messageBuilder->fromMessage(MessageWithLeftOutHeaders::withoutLeftOutHeaders($message))
                ->setPayload(BatchMessage::fromEntries(array_map(
                    static fn (array $entry): array => MessageWithLeftOutHeaders::movingBesideOfBatchEntry($entry, HeadersKeptInThisService::withTheirMarkIn(MessageWithLeftOutHeaders::everyHeaderOfBatchEntry($entry))),
                    $batch->entries,
                )))
                ->build(),
            MessageWithLeftOutHeaders::leftOutHeadersOf($message),
        );
    }
}
