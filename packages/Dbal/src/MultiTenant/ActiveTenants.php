<?php

declare(strict_types=1);

namespace Ecotone\Dbal\MultiTenant;

/**
 * licence Apache-2.0
 */
final class ActiveTenants
{
    public ?string $currentActiveTenant = null;
    public mixed $tenantOfDistributedSend = null;

    /**
     * @var array<int, string|null>
     */
    public array $tenantsOfSends = [];

    public function __construct(public ?string $pollingConsumerTenant)
    {
    }
}
