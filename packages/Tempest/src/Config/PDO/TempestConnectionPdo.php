<?php

declare(strict_types=1);

namespace Ecotone\Tempest\Config\PDO;

use PDO;
use PDOException;
use ReflectionProperty;
use Tempest\Container\GenericContainer;
use Tempest\Database\Config\DatabaseConfig;
use Tempest\Database\Connection\Connection as TempestConnection;
use Tempest\Database\Connection\PDOConnection;

/**
 * licence Apache-2.0
 */
final class TempestConnectionPdo
{
    public static function connect(?string $configTag): PDO
    {
        $tempestConnection = self::tempestConnection($configTag);
        $tempestConnection->connect();

        return (new ReflectionProperty($tempestConnection, 'pdo'))->getValue($tempestConnection);
    }

    public static function isTransactionOpen(?string $configTag): bool
    {
        $container = GenericContainer::instance();

        return $container->has(TempestConnection::class, tag: $configTag)
            && $container->get(TempestConnection::class, tag: $configTag)->inTransaction();
    }

    public static function beginTransaction(PDO $pdo): void
    {
        try {
            $pdo->beginTransaction();
        } catch (PDOException $refused) {
            throw self::lostConnectionBehind($refused, $pdo);
        }
    }

    public static function disconnect(?string $configTag): void
    {
        self::tempestConnection($configTag)->close();
    }

    private static function lostConnectionBehind(PDOException $refused, PDO $pdo): PDOException
    {
        try {
            $pdo->query('SELECT 1');
        } catch (PDOException $probeFailure) {
            return LostTempestConnectionExceptionConverter::isCausedByLostConnection($probeFailure) ? $probeFailure : $refused;
        }

        return $refused;
    }

    private static function tempestConnection(?string $configTag): TempestConnection
    {
        $container = GenericContainer::instance();
        if ($configTag !== null && ! $container->has(TempestConnection::class, tag: $configTag)) {
            $connection = new PDOConnection($container->get(DatabaseConfig::class, tag: $configTag));
            $connection->connect();
            $container->singleton(TempestConnection::class, $connection, tag: $configTag);
        }

        return $container->get(TempestConnection::class, tag: $configTag);
    }
}
