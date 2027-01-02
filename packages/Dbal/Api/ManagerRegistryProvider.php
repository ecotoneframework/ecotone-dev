<?php

declare(strict_types=1);

namespace Ecotone\Api\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ecotone\Dbal\EcotoneManagerRegistryConnectionFactory;
use Ecotone\Dbal\EntityManagerRegistryEmulator;
use Ecotone\Dbal\ManagerRegistryEmulator;

/**
 * licence Apache-2.0
 */
final class ManagerRegistryProvider
{
    /**
     * @param string[] $pathsToMapping
     */
    public static function fromDsnAndConfig(string $dsn, array $pathsToMapping = []): ManagerRegistryConnectionFactory
    {
        $dbalConnectionFactory = new DbalConnectionFactory($dsn);

        return new EcotoneManagerRegistryConnectionFactory(
            new ManagerRegistryEmulator(connectionOfCurrentExecution: $dbalConnectionFactory->establishConnection(...), connectionInUse: $dbalConnectionFactory->connectionInUse(...), pathsToMapping: $pathsToMapping),
        );
    }

    public static function fromConnectionFactory(DbalConnectionFactory $dbalConnectionFactory): ManagerRegistryConnectionFactory
    {
        return new EcotoneManagerRegistryConnectionFactory(new ManagerRegistryEmulator($dbalConnectionFactory->establishConnection(...), $dbalConnectionFactory->connectionInUse(...)));
    }

    /**
     * @param string[] $pathsToMapping
     */
    public static function create(Connection $connection, array $pathsToMapping = []): ManagerRegistryConnectionFactory
    {
        return new EcotoneManagerRegistryConnectionFactory(new ManagerRegistryEmulator(connectionOfCurrentExecution: static fn (): Connection => $connection, connectionInUse: static fn (): Connection => $connection, pathsToMapping: $pathsToMapping));
    }

    public static function createEntityManager(EntityManagerInterface $entityManager): ManagerRegistryConnectionFactory
    {
        return new EcotoneManagerRegistryConnectionFactory(new EntityManagerRegistryEmulator($entityManager));
    }

    public static function createForManagerRegistry(ManagerRegistry $managerRegistry, string $connectionName): ManagerRegistryConnectionFactory
    {
        return new EcotoneManagerRegistryConnectionFactory($managerRegistry, ['connection_name' => $connectionName]);
    }
}
