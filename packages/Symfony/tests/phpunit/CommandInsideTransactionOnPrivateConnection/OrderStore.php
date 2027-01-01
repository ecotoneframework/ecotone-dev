<?php

declare(strict_types=1);

namespace Test\CommandInsideTransactionOnPrivateConnection;

use Closure;
use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\CommandHandler;
use Interop\Queue\ConnectionFactory;
use RuntimeException;

/**
 * licence Apache-2.0
 */
final class OrderStore
{
    private int $attempts = 0;

    public function __construct(private readonly ConnectionFactory $connectionFactory)
    {
    }

    #[CommandHandler('order.store')]
    public function store(): void
    {
        $this->connection()->insert('private_connection_orders', ['order_id' => 1]);
        if (++$this->attempts === 1) {
            throw new RuntimeException('the order failed');
        }
    }

    public function createTable(): void
    {
        $this->connection()->executeStatement('DROP TABLE IF EXISTS private_connection_orders');
        $this->connection()->executeStatement('CREATE TABLE private_connection_orders (order_id INT)');
    }

    public function insideTransaction(Closure $work): mixed
    {
        return $this->connection()->transactional($work);
    }

    public function attempts(): int
    {
        return $this->attempts;
    }

    public function stored(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM private_connection_orders');
    }

    private function connection(): Connection
    {
        return $this->connectionFactory->createContext()->getDbalConnection();
    }
}
