<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Settings\PulseEnvironment;
use Ecotone\Test\LicenceTesting;
use RuntimeException;

trait PulseEnvironmentTrait
{
    private const INTERNAL_DATABASE = 'pulse_internal';

    /**
     * @param array<string, string|null> $overrides
     */
    private function configurePulse(array $overrides = []): void
    {
        $this->resetSharedState();
        $environment = [
            'ECOTONE_LICENCE_KEY' => LicenceTesting::VALID_LICENCE,
            'PULSE_VERSION' => 'test',
            'PULSE_SERVICE_NAME' => 'ecotone_pulse',
            'PULSE_CHANNEL' => 'ecotone_pulse',
            'PULSE_TRANSPORT_DSN' => getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@database:5432/ecotone?serverVersion=16',
            'PULSE_SERVICES' => 'orders:orders_channel,billing:billing_channel',
            'PULSE_REPLY_TIMEOUT' => '10',
            'PULSE_AWAIT_TIMEOUT' => '0',
            'PULSE_INTERNAL_DATABASE_DSN' => self::internalDatabaseDsn(),
            ...$overrides,
        ];

        $connectionVariables = array_filter(
            array_unique([...array_keys($_SERVER), ...array_keys($_ENV), ...array_keys(getenv()), ...array_keys($environment)]),
            static fn (int|string $name) => str_starts_with((string) $name, 'PULSE_CONNECTION_')
        );

        foreach ([...PulseEnvironment::VARIABLES, ...$connectionVariables] as $name) {
            $value = $environment[$name] ?? null;
            if ($value === null) {
                unset($_SERVER[$name], $_ENV[$name]);
                putenv($name);
                continue;
            }
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv($name . '=' . $value);
        }
    }

    private function exportPulseVariable(string $name, string $value): void
    {
        $_SERVER[$name] = $_ENV[$name] = $value;
        putenv($name . '=' . $value);
    }

    private function resetSharedState(): void
    {
        $dsn = getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@database:5432/ecotone?serverVersion=16';
        if (! str_starts_with($dsn, 'pgsql:') && ! str_starts_with($dsn, 'postgres')) {
            throw new RuntimeException(
                'The Pulse app tests reset a dedicated PostgreSQL database per test (DROP SCHEMA public CASCADE), but DATABASE_DSN is "' . $dsn . '". '
                . 'Point DATABASE_DSN at a PostgreSQL database, as .github/workflows/pulse.yml and the README do: '
                . 'DATABASE_DSN=pgsql://ecotone:secret@127.0.0.1:5432/ecotone?serverVersion=16'
            );
        }
        $connection = OpenedConnections::factory($dsn)->createContext()->getDbalConnection();
        $connection->executeStatement('DROP SCHEMA public CASCADE');
        $connection->executeStatement('CREATE SCHEMA public');
        if ($connection->fetchOne('SELECT 1 FROM pg_database WHERE datname = ?', [self::INTERNAL_DATABASE]) === false) {
            $connection->executeStatement('CREATE DATABASE ' . self::INTERNAL_DATABASE);
        }
        OpenedConnections::closeAll();
        $this->emptyInternalDatabase();
    }

    private function emptyInternalDatabase(): void
    {
        $connection = OpenedConnections::factory(self::internalDatabaseDsn())->createContext()->getDbalConnection();
        $connection->executeStatement('DROP SCHEMA public CASCADE');
        $connection->executeStatement('CREATE SCHEMA public');
        OpenedConnections::closeAll();
    }

    private static function internalDatabaseDsn(): string
    {
        $dsn = getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@database:5432/ecotone?serverVersion=16';

        return (string) preg_replace('#^([^:]+://[^/]+)/[^/?]*#', '$1/' . self::INTERNAL_DATABASE, $dsn);
    }
}
