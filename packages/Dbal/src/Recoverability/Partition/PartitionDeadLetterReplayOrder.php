<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Recoverability\Partition;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Dbal\Recoverability\DeadLetterReplayOrder;
use Ecotone\Dbal\Recoverability\DeadLetterStore;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;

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
final class PartitionDeadLetterReplayOrder implements DeadLetterReplayOrder
{
    public function __construct(
        private HeldPartitions $heldPartitions,
        private MessageBuilder $messageBuilder,
        private LoggingGateway $logger,
    ) {
    }

    public function replayableOf(array $deadLetterIds): array
    {
        return array_values(array_filter($deadLetterIds, function (string $deadLetterId): bool {
            $partition = $this->heldPartitions->partitionOf($deadLetterId);

            return $partition === null || $this->heldPartitions->oldestOf($partition) === $deadLetterId;
        }));
    }

    public function startOf(string $deadLetterId): string
    {
        $partition = $this->heldPartitions->partitionOf($deadLetterId);
        $oldestDeadLetterId = $partition === null ? null : $this->heldPartitions->oldestOf($partition);
        if ($oldestDeadLetterId === null || $oldestDeadLetterId === $deadLetterId) {
            return $deadLetterId;
        }

        $this->logger->info(
            "Replaying dead letter message `{$deadLetterId}` starts with message `{$oldestDeadLetterId}`, the oldest one of partition key `{$partition->partitionKey}` of `{$partition->trackingName}` in the dead letter, so the messages of the partition key are handled in the order they failed. "
            . "To replay only message `{$deadLetterId}`, out of that order, pass ignorePartitionOrder: true to DeadLetterGateway::replay() or --ignorePartitionOrder to the ecotone:deadletter:replay console command."
        );

        return $oldestDeadLetterId;
    }

    public function releasing(string $deadLetterId, Message $message): Message
    {
        return $this->returningToItsPosition(deadLetterId: $deadLetterId, message: $message, positionHeader: MessageHeaders::DEAD_LETTER_PARTITION_RELEASE);
    }

    public function ignoringPartitionOrder(string $deadLetterId, Message $message): Message
    {
        return $this->returningToItsPosition(deadLetterId: $deadLetterId, message: $message, positionHeader: MessageHeaders::DEAD_LETTER_PARTITION_ORDER_IGNORED);
    }

    private function returningToItsPosition(string $deadLetterId, Message $message, string $positionHeader): Message
    {
        $position = $this->heldPartitions->positionOf($deadLetterId);
        if ($position === null) {
            return $message;
        }

        $headers = [$positionHeader => (string) $position];
        if ($positionHeader === MessageHeaders::DEAD_LETTER_PARTITION_RELEASE) {
            $headers[MessageHeaders::DEAD_LETTER_PARTITION_RELEASED_ID] = $deadLetterId;
            $headers[MessageHeaders::DEAD_LETTER_PARTITION_EXPECTED_ENTRY] = ReleasedPartitionEntry::fingerprint($message);
        }

        return $this->messageBuilder->fromMessage($message)
            ->removeHeaders([MessageHeaders::DEAD_LETTER_PARTITION_TRACKING_NAME, MessageHeaders::DEAD_LETTER_PARTITION_KEY, MessageHeaders::DEAD_LETTER_PARTITION_POSITION])
            ->setMultipleHeaders($headers)
            ->build();
    }

    public function afterSending(string $deadLetterId, Message $message, DeadLetterStore $store): void
    {
        if (! $message->getHeaders()->containsKey(MessageHeaders::DEAD_LETTER_PARTITION_RELEASED_ID)) {
            $store->delete($deadLetterId);
        }
    }
}
