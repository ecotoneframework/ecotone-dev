<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\DynamicChannel\ReceivingStrategy;

use Ecotone\Messaging\Channel\DynamicChannel\ChannelReceivingStrategy;
use Ecotone\Messaging\Endpoint\PollingConsumer\PollTurn;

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
final class RoundRobinReceivingStrategy implements ChannelReceivingStrategy
{
    private const TURN_OF_POLLS_WITHOUT_ONE = '';

    /** @var array<string, int> */
    private array $nextChannelIndexes = [];

    /**
     * @param string[] $channelNames
     */
    public function __construct(
        private readonly array $channelNames,
        private readonly PollTurn $pollTurn,
    ) {
    }

    public function decide(): string
    {
        $turn = $this->pollTurn->running() ?? self::TURN_OF_POLLS_WITHOUT_ONE;
        $channelIndex = $this->nextChannelIndexes[$turn] ?? 0;
        $this->nextChannelIndexes[$turn] = ($channelIndex + 1) % count($this->channelNames);

        return $this->channelNames[$channelIndex];
    }
}
