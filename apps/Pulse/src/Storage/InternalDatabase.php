<?php

declare(strict_types=1);

namespace App\Storage;

use Closure;
use Doctrine\DBAL\Connection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Throwable;

final readonly class InternalDatabase
{
    public function __construct(private DbalConnectionFactory $connectionFactory)
    {
    }

    public function connection(): Connection
    {
        return $this->connectionFactory->createContext()->getDbalConnection();
    }

    /**
     * @template T
     * @param Closure(Connection): T $work
     * @return T
     */
    public function inTransactionHolding(string $subject, Closure $work): mixed
    {
        return $this->inTransaction(static function (Connection $connection) use ($subject, $work): mixed {
            $connection->executeQuery('SELECT pg_advisory_xact_lock(hashtext(?))', [$subject]);

            return $work($connection);
        });
    }

    /**
     * @template T
     * @param Closure(Connection): T $work
     * @return T
     */
    public function inTransaction(Closure $work): mixed
    {
        $connection = $this->connection();
        $startsTheTransaction = ! $connection->isTransactionActive();
        try {
            return $connection->transactional($work);
        } catch (Throwable $exception) {
            if ($startsTheTransaction && $connection->isTransactionActive()) {
                $connection->close();
            }

            throw $exception;
        }
    }
}
