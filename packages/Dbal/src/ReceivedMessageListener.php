<?php

declare(strict_types=1);

namespace Ecotone\Dbal;

/**
 * licence Apache-2.0
 */
interface ReceivedMessageListener
{
    public function messageReceived(): void;
}
