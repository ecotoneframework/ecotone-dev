<?php

declare(strict_types=1);

namespace Ecotone\Dbal\MultiTenant;

/**
 * licence Apache-2.0
 */
final class TenantOfSend
{
    public function __construct(public readonly mixed $tenant, public readonly int $messagesInHandling)
    {
    }
}
