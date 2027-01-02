<?php

declare(strict_types=1);

namespace Ecotone\Dbal\DbalTransaction;

use Ecotone\Dbal\Connection\ConnectionInUse;
use Ecotone\Dbal\Connection\ConnectionUsedByEcotone;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * licence Apache-2.0
 */
final class TransactionsOnConnections
{
    /**
     * @param ConnectionUsedByEcotone[] $connectionsUsedByEcotone
     */
    public function __construct(
        private readonly array $connectionsUsedByEcotone,
        private readonly ContainerInterface $container,
        private readonly LoggingGateway $logger,
    ) {
    }

    public function mayHaveOpenTransaction(): bool
    {
        foreach ($this->connectionsUsedByEcotone as $connectionUsedByEcotone) {
            $reference = $connectionUsedByEcotone->connectionReferenceName;
            try {
                if ($this->isOpenOn($reference)) {
                    return true;
                }
            } catch (Throwable $failure) {
                $this->logInspectionFailure($reference, $failure);

                return true;
            }
        }

        return false;
    }

    private function isOpenOn(string $reference): bool
    {
        try {
            $factory = $this->container->get($reference);
        } catch (Throwable) {
            return false;
        }

        $connection = $factory instanceof ConnectionInUse ? $factory->connectionInUse() : null;
        if ($connection === null) {
            return false;
        }

        $driver = $connection->getDriver();

        return $connection->isTransactionActive()
            || ($driver instanceof LaravelOrTempestTransactionAwareDriver && $driver->isLaravelOrTempestTransactionOpen());
    }

    private function logInspectionFailure(string $reference, Throwable $failure): void
    {
        $name = preg_match('/^[a-zA-Z0-9_.\\\\-]+$/D', $reference) ? $reference : '[redacted]';
        $cause = get_debug_type($failure);
        $this->logger->error("Could not inspect the transaction on connection \"{$name}\" ({$cause}). Instant retries are disabled for this dispatch. Check the connection factory and roll back before retrying.");
    }
}
