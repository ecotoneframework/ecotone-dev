<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

use Ecotone\Api\Messaging\MessagePoller;

/**
 * licence Apache-2.0
 */
interface PollerShutdown
{
    public function stop(MessagePoller $poller, bool $hasPolled): void;
}
