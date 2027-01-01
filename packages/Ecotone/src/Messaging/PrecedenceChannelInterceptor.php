<?php

declare(strict_types=1);

namespace Ecotone\Messaging;

/**
 * licence Apache-2.0
 */
interface PrecedenceChannelInterceptor
{
    public const DEFAULT_PRECEDENCE = 0;

    public const TRACING_PRECEDENCE = -1000000;

    public const MESSAGE_SERIALIZATION = 2000;

    public const KEPT_IN_THIS_SERVICE_PRECEDENCE = self::MESSAGE_SERIALIZATION - 1;

    public const COLLECTOR_PRECEDENCE = self::MESSAGE_SERIALIZATION - 2;

    public const DATABASE_OF_SEND_PRECEDENCE = self::TRACING_PRECEDENCE + 1;

    public const TRACE_OF_SENDER_PRECEDENCE = self::MESSAGE_SERIALIZATION + 2;
}
