<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Config;

use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Apache-2.0
 */
final class StreamConfigurationGuard
{
    /**
     * @param StreamConfiguration[] $streamConfigurations
     * @return array<string, StreamConfiguration>
     */
    public static function indexedByStreamName(array $streamConfigurations): array
    {
        $configured = [];
        foreach ($streamConfigurations as $streamConfiguration) {
            self::assertDefaultStreamIsNotConfiguredByName($streamConfiguration);

            $first = $configured[$streamConfiguration->streamName] ?? null;
            if ($first !== null) {
                throw ConfigurationException::create(
                    ($streamConfiguration->isForDefault ? 'The default stream' : 'The stream') . " '{$streamConfiguration->streamName}' is configured twice: " . self::inPhp($first) . ' and ' . self::inPhp($streamConfiguration) . '. '
                    . 'A stream is in one table of one database, so one configuration says where, also when both say the same. Keep the one that names where its events are and remove the other.',
                    DbalEventSourcingErrorCode::StreamConfiguredTwice
                );
            }
            $configured[$streamConfiguration->streamName] = $streamConfiguration;
        }

        return $configured;
    }

    /**
     * @param array<string, array{table: string, connection: string}> $streams
     * @param array<string, StreamConfiguration> $configurations
     */
    public static function assertOneStreamPerTable(array $streams, array $configurations): void
    {
        $owners = [];
        foreach ($streams as $name => ['table' => $table, 'connection' => $connection]) {
            $first = $owners[$connection][$table] ?? null;
            if ($first !== null) {
                $legacyName = $first === $table ? $name : $first;
                if (! isset($configurations[$table]) && ($configurations[$legacyName]->isCreatedByEcotone1 ?? false)) {
                    continue;
                }

                $firstSetting = isset($configurations[$first]) ? self::inPhp($configurations[$first]) : "#[Stream('{$first}')]";
                $secondSetting = isset($configurations[$name]) ? self::inPhp($configurations[$name]) : "#[Stream('{$name}')]";
                throw ConfigurationException::create(
                    "Table '{$table}' on connection '{$connection}' would hold both '{$first}' and '{$name}' because of {$firstSetting} and {$secondSetting}. Each stream would read the other stream's events. "
                    . "Use a different table or connection for one stream. Set the default table with StreamConfiguration::forDefault(tableName: '<table>') or select another connection with ->withConnection('<connection>') on the named stream's StreamConfiguration.",
                    DbalEventSourcingErrorCode::StreamTableConfiguredTwice,
                );
            }
            $owners[$connection][$table] = $name;
        }
    }

    public static function connectionInPhp(string $connection): string
    {
        return $connection === DbalConnectionReference::DEFAULT ? 'DbalConnectionFactory::class' : "'{$connection}'";
    }

    private static function assertDefaultStreamIsNotConfiguredByName(StreamConfiguration $streamConfiguration): void
    {
        if ($streamConfiguration->isForDefault || $streamConfiguration->streamName !== StreamTableRegistry::DEFAULT_STREAM) {
            return;
        }

        $forDefault = StreamConfiguration::forDefault(connection: $streamConfiguration->connection, tableName: $streamConfiguration->tableName);

        throw ConfigurationException::create(
            self::inPhp($streamConfiguration) . ' names the default stream. It holds the events of every aggregate without #[Stream], and every stream without a configuration of its own is on its connection, so it is configured with ' . self::inPhp($forDefault)
            . ($streamConfiguration->isCreatedByEcotone1 ? '; ' : ". If its table has another name, add tableName: '<table>'; ")
            . "the stream keeps the name '{$streamConfiguration->streamName}'.",
            DbalEventSourcingErrorCode::DefaultStreamConfiguredByName
        );
    }

    public static function inPhp(StreamConfiguration $streamConfiguration): string
    {
        $connection = $streamConfiguration->connection === null ? null : self::connectionInPhp($streamConfiguration->connection);
        if ($streamConfiguration->isForDefault) {
            $name = $streamConfiguration->tableName === StreamTableRegistry::DEFAULT_STREAM ? null : "tableName: '{$streamConfiguration->tableName}'";

            return 'StreamConfiguration::forDefault(' . implode(', ', array_filter([$connection, $name])) . ')';
        }

        return 'StreamConfiguration::' . ($streamConfiguration->isCreatedByEcotone1 ? 'createdByEcotone1' : 'create') . "('{$streamConfiguration->streamName}')"
            . ($connection === null ? '' : "->withConnection({$connection})");
    }
}
