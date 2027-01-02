<?php

declare(strict_types=1);

namespace Ecotone\Kafka\Inbound;

use Ecotone\Kafka\Configuration\KafkaAdmin;
use Symfony\Component\Uid\Uuid;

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
final class KafkaConsumptionOfExecution
{
    /**
     * @var array<string, array{endpointId: string, channelNames: array<string, string>}>
     */
    private array $consumersByLastPoll = [];

    public readonly bool $sharesTheProcessWithOtherCoroutines;

    private function __construct(
        public readonly string $groupMember,
        public readonly int $coroutines,
        public readonly IntervalCommit $intervalCommit,
    ) {
        $this->sharesTheProcessWithOtherCoroutines = $coroutines > 1;
    }

    public static function onCoroutines(int $coroutines): self
    {
        return new self(
            groupMember: $coroutines > 1 ? Uuid::v7()->toRfc4122() : KafkaAdmin::PROCESS_GROUP_MEMBER,
            coroutines: $coroutines,
            intervalCommit: $coroutines > 1 && CommitWithoutWaitingForTheBroker::isSupportedByTheExtension() ? new CommitWithoutWaitingForTheBroker() : new CommitWaitingForTheBroker(),
        );
    }

    public function consumes(string $endpointId, string $channelName): void
    {
        $consumer = $this->consumersByLastPoll[$endpointId] ?? ['endpointId' => $endpointId, 'channelNames' => []];
        $consumer['channelNames'][$channelName] = $channelName;
        unset($this->consumersByLastPoll[$endpointId]);
        $this->consumersByLastPoll[$endpointId] = $consumer;
    }

    /**
     * @return array{endpointId: string, channelNames: array<string, string>}|null
     */
    public function takeConsumerThatPolledLast(): ?array
    {
        return array_pop($this->consumersByLastPoll);
    }
}
