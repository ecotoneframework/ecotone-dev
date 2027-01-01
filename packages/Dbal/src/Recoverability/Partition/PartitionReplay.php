<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Recoverability\Partition;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Dbal\Recoverability\DeadLetterHandler;
use Ecotone\Dbal\Recoverability\DeadLetterStore;
use Ecotone\Messaging\Gateway\MessagingEntrypointService;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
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
final class PartitionReplay
{
    public function __construct(
        private HeldPartitions $heldPartitions,
        private DeadLetterStore $deadLetterStore,
        private DeadLetterHandler $deadLetterHandler,
        private MessagingEntrypointService $messagingEntrypoint,
        private LoggingGateway $logger,
    ) {
    }

    public function complete(Message $handledMessage, DeadLetterPartition $partition): void
    {
        if ($handledMessage->getHeaders()->containsKey(MessageHeaders::DEAD_LETTER_PARTITION_RELEASED_ID)) {
            $id = (string) $handledMessage->getHeaders()->get(MessageHeaders::DEAD_LETTER_PARTITION_RELEASED_ID);
            if ($this->heldPartitions->oldestOf($partition) !== $id) {
                return;
            }
            $this->deadLetterStore->delete($id);
        }

        try {
            $nextDeadLetterId = $this->heldPartitions->oldestOf($partition);
            if ($nextDeadLetterId !== null) {
                $this->deadLetterHandler->replay($nextDeadLetterId, $this->messagingEntrypoint);
            }
        } catch (Throwable $failure) {
            $this->logger->error(
                message: "The replayed message was handled, but releasing the next message of partition key `{$partition->partitionKey}` of `{$partition->trackingName}` failed. Check the channel and resume with ecotone:deadletter:replay <messageId> for the oldest remaining message of this key.",
                context: $handledMessage,
                additionalContext: ['exception' => $failure],
            );
        }
    }
}
