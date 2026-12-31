<?php

declare(strict_types=1);

namespace Ecotone\Kafka\Outbound;

use Ecotone\Api\Messaging\ErrorMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\OutboundMessage;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Modelling\AggregateMessage;
use Throwable;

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
final class PartitionKeyOfChannelMessage implements PartitionKey
{
    public function __construct(
        private readonly PartitionKeyOfMessage $partitionKeyOfMessage,
        private readonly LoggingGateway $logger,
        private readonly string $channelName,
    ) {
    }

    public function of(Message $message, OutboundMessage $outboundMessage): mixed
    {
        if (! ErrorMessage::isErrorMessage($message)) {
            return $this->partitionKeyOfMessage->of($message, $outboundMessage);
        }

        try {
            return PartitionKeyOfMessage::from($outboundMessage->getHeaders());
        } catch (Throwable) {
            $messageId = $message->getHeaders()->getMessageId();
            $this->logger->error(sprintf(
                'Header `%s` of the Error Message `%s` sent to `%s` does not hold readable aggregate identifiers, so its message id is used as the partition key.',
                AggregateMessage::AGGREGATE_ID,
                $messageId,
                $this->channelName,
            ));

            return $messageId;
        }
    }
}
