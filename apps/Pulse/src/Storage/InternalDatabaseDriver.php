<?php

declare(strict_types=1);

namespace App\Storage;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver;
use Doctrine\DBAL\Exception\DriverException;

final class InternalDatabaseDriver extends AbstractDriverMiddleware
{
    public const LOCK_TIMEOUT = '5s';
    private const LOCK_NOT_AVAILABLE = '55P03';

    public function __construct()
    {
        parent::__construct(new Driver());
    }

    public static function isLockTimeout(DriverException $exception): bool
    {
        return $exception->getSQLState() === self::LOCK_NOT_AVAILABLE;
    }

    public function connect(array $params): Connection
    {
        $connection = parent::connect($params);
        $connection->exec("SET lock_timeout = '" . self::LOCK_TIMEOUT . "'");

        return $connection;
    }
}
