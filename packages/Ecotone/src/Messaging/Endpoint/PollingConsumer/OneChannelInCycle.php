<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

/**
 * licence Apache-2.0
 */
final class OneChannelInCycle implements ChannelsInCycle
{
    public function numberFor(string $channelName): int
    {
        return 1;
    }
}
