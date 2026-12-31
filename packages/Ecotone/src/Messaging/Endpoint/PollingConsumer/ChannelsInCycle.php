<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

/**
 * licence Apache-2.0
 */
interface ChannelsInCycle
{
    public function numberFor(string $channelName): int;
}
