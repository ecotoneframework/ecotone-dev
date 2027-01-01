<?php

declare(strict_types=1);

namespace Ecotone\Kafka\Outbound;

use Ecotone\Api\Kafka\KafkaHeader;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\OutboundMessage;
use Ecotone\Modelling\AggregateFlow\AggregateIdMetadata;
use Ecotone\Modelling\AggregateIdString;
use Ecotone\Modelling\AggregateMessage;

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
final class PartitionKeyOfMessage implements PartitionKey
{
    public function of(Message $message, OutboundMessage $outboundMessage): mixed
    {
        return self::from($message->getHeaders()->headers());
    }

    /**
     * @param array<string, mixed> $headers
     */
    public static function from(array $headers): mixed
    {
        if (array_key_exists(KafkaHeader::KAFKA_TARGET_PARTITION_KEY_HEADER_NAME, $headers)) {
            return $headers[KafkaHeader::KAFKA_TARGET_PARTITION_KEY_HEADER_NAME];
        }
        if (array_key_exists(AggregateMessage::AGGREGATE_ID, $headers)) {
            $identifiers = AggregateIdMetadata::createFrom($headers[AggregateMessage::AGGREGATE_ID])->getIdentifiers();

            return implode(',', AggregateIdString::inAlphabeticalOrderOfNames($identifiers));
        }
        if (array_key_exists(MessageHeaders::EVENT_AGGREGATE_ID, $headers)) {
            return $headers[MessageHeaders::EVENT_AGGREGATE_ID];
        }

        return $headers[MessageHeaders::MESSAGE_ID];
    }
}
