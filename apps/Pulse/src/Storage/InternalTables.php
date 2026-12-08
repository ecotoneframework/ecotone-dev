<?php

declare(strict_types=1);

namespace App\Storage;

use Doctrine\DBAL\Connection;

final readonly class InternalTables
{
    public const SERVICE_RECORD = 'pulse_service_record';
    public const SERVICE_SECTION = 'pulse_service_section';
    public const QUERY_RECORD = 'pulse_query_record';
    public const QUERY_POINTER = 'pulse_query_pointer';
    public const HEARTBEAT = 'pulse_heartbeat';

    /**
     * @return list<string>
     */
    public static function createStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS ' . self::SERVICE_RECORD . ' (service TEXT NOT NULL, tenant TEXT NOT NULL, record TEXT NOT NULL, PRIMARY KEY (service, tenant))',
            'CREATE TABLE IF NOT EXISTS ' . self::SERVICE_SECTION . ' (service TEXT NOT NULL, tenant TEXT NOT NULL, section TEXT NOT NULL, digest TEXT, content TEXT NOT NULL, PRIMARY KEY (service, tenant, section))',
            'CREATE TABLE IF NOT EXISTS ' . self::QUERY_RECORD . ' (service TEXT NOT NULL, tenant TEXT NOT NULL, query_key TEXT NOT NULL, record TEXT NOT NULL, expires_at BIGINT NOT NULL, PRIMARY KEY (service, tenant, query_key))',
            'CREATE TABLE IF NOT EXISTS ' . self::QUERY_POINTER . ' (query_id TEXT NOT NULL PRIMARY KEY, service TEXT NOT NULL, tenant TEXT NOT NULL, query_key TEXT NOT NULL, expires_at BIGINT NOT NULL)',
            'CREATE TABLE IF NOT EXISTS ' . self::HEARTBEAT . ' (process TEXT NOT NULL PRIMARY KEY, beat_at BIGINT NOT NULL)',
        ];
    }

    /**
     * @return list<string>
     */
    public static function missingOn(Connection $connection): array
    {
        $names = [self::SERVICE_RECORD, self::SERVICE_SECTION, self::QUERY_RECORD, self::QUERY_POINTER, self::HEARTBEAT];
        $existing = $connection->fetchFirstColumn(
            sprintf('SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name IN (%s)', implode(', ', array_fill(0, count($names), '?'))),
            $names,
        );

        return array_values(array_diff($names, $existing));
    }
}
