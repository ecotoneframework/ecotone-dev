<?php

declare(strict_types=1);

namespace Ecotone\Dbal\MultiTenant;

/**
 * licence Apache-2.0
 */
final class RoundRobinOfTenants
{
    private int $nextTenantIndex = 0;

    /**
     * @param string[] $tenants
     */
    public function __construct(private readonly array $tenants)
    {
    }

    public function takeNextTenant(): string
    {
        $tenant = $this->tenants[$this->nextTenantIndex];
        $this->nextTenantIndex = ($this->nextTenantIndex + 1) % count($this->tenants);

        return $tenant;
    }
}
