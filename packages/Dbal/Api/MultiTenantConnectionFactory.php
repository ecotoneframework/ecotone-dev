<?php

namespace Ecotone\Api\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ObjectManager;
use Interop\Queue\ConnectionFactory;

/**
 * licence Apache-2.0
 */
interface MultiTenantConnectionFactory extends \Ecotone\Enqueue\ConnectionFactory
{
    public function getManager(?string $tenant = null): ObjectManager;

    public function getConnection(?string $tenant = null): Connection;

    public function getConnectionFactory(): ConnectionFactory;

    public function currentActiveTenant(): string;

    public function hasActiveTenant(): bool;

    /**
     * @return array<string, Connection>
     */
    public function databaseConnectionsOfEveryTenant(): array;
}
