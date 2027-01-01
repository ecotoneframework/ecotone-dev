<?php

declare(strict_types=1);

namespace Ecotone\Dbal\DbalTransaction;

use Doctrine\DBAL\Connection;
use Ecotone\Dbal\Connection\ConnectionInUse;
use Ecotone\Dbal\Connection\ConnectionUsedByEcotone;
use Ecotone\Modelling\Config\DatabaseTransaction\OpenTransactions;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * licence Apache-2.0
 */
final class TransactionsOnConnections implements OpenTransactions
{
    /**
     * @param ConnectionUsedByEcotone[] $connectionsUsedByEcotone
     */
    public function __construct(private readonly array $connectionsUsedByEcotone, private readonly ContainerInterface $container)
    {
    }

    public function isAnyOpen(): bool
    {
        foreach ($this->connectionsUsedByEcotone as $connectionUsedByEcotone) {
            if ($this->isOpenOn($connectionUsedByEcotone->connectionReferenceName)) {
                return true;
            }
        }

        return false;
    }

    private function isOpenOn(string $connectionReferenceName): bool
    {
        if (! $this->container->has($connectionReferenceName)) {
            return false;
        }

        $connection = $this->connectionInUseOf($connectionReferenceName);
        if ($connection === null) {
            return false;
        }

        $driver = $connection->getDriver();

        return $connection->isTransactionActive()
            || ($driver instanceof LaravelOrTempestTransactionAwareDriver && $driver->isLaravelOrTempestTransactionOpen());
    }

    private function connectionInUseOf(string $connectionReferenceName): ?Connection
    {
        try {
            $connectionFactory = $this->container->get($connectionReferenceName);

            return $connectionFactory instanceof ConnectionInUse ? $connectionFactory->connectionInUse() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
