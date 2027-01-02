<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

/**
 * licence Apache-2.0
 */
enum PollerShutdown: string
{
    case Always = 'always';
    case AfterFirstPoll = 'afterFirstPoll';
}
