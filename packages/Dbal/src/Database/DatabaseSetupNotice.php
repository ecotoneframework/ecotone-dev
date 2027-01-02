<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Database;

/**
 * licence Apache-2.0
 */
final class DatabaseSetupNotice
{
    public function __construct(public readonly string $message)
    {
    }
}
