<?php

declare(strict_types=1);

namespace Ecotone\Dbal\BatchForwarding;

use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Endpoint\PollingConsumer\MessagePoller\PollOutcome;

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
final class DbalBatchPublisher
{
    private const PAUSE_AFTER_MESSAGES_TAKEN_BY_ANOTHER_FORWARDER_IN_MILLISECONDS = 100;

    /**
     * @param DbalOutboxPublisher[] $outboxPublishers
     */
    public function __construct(private array $outboxPublishers, private EcotoneClockInterface $clock)
    {
    }

    public function publish(): int|PollOutcome|null
    {
        $publishedAmount = 0;
        $removedOnlyExpired = false;
        $takenByAnotherForwarder = false;
        foreach ($this->outboxPublishers as $outboxPublisher) {
            $publishedBatch = $outboxPublisher->publishBatch();
            $publishedAmount += $publishedBatch->forwardedAmount;
            $removedOnlyExpired = $removedOnlyExpired || $publishedBatch->removedOnlyExpired;
            $takenByAnotherForwarder = $takenByAnotherForwarder || $publishedBatch->takenByAnotherForwarder;
        }

        if ($publishedAmount > 0) {
            return $publishedAmount;
        }
        if ($removedOnlyExpired) {
            return PollOutcome::nothingReceivedButMessagesMayBeLeft();
        }
        if ($takenByAnotherForwarder) {
            $this->clock->sleep(Duration::milliseconds(self::PAUSE_AFTER_MESSAGES_TAKEN_BY_ANOTHER_FORWARDER_IN_MILLISECONDS));

            return PollOutcome::nothingReceivedButMessagesMayBeLeft();
        }

        return null;
    }
}
