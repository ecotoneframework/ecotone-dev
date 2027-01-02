<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Config;

use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Apache-2.0
 */
final class StreamSettingOnAttributeGuard
{
    public static function assertCarriesTheNameOnly(string $attribute, ?string $streamName, ?string $legacyStreamName, ?string $connectionReferenceName): void
    {
        $isLegacy = $legacyStreamName !== null && $legacyStreamName !== '';
        $storedUnder = $isLegacy ? $legacyStreamName : $streamName;
        if (($legacyStreamName === null && $connectionReferenceName === null) || $storedUnder === null || $storedUnder === '') {
            return;
        }

        throw ConfigurationException::create(
            "#[{$attribute}(" . self::argumentsFound(streamName: $streamName, legacyStreamName: $legacyStreamName, connectionReferenceName: $connectionReferenceName) . ")]: #[{$attribute}] carries the name of the stream only: a stream is in one database, so it is configured once. "
            . "Write #[{$attribute}('{$storedUnder}')] and give Ecotone " . StreamConfigurationGuard::inPhp(self::configurationOf(streamName: $storedUnder, isCreatedByEcotone1: $isLegacy, connectionReferenceName: $connectionReferenceName)) . ', returned from a #[ServiceContext] method.'
            . ($streamName !== null && $streamName !== $storedUnder ? " Keep the name '{$storedUnder}' wherever the stream is named, in #[FromStream] for example: projections keep their position under it." : ''),
            EventSourcingErrorCode::StreamSettingOnAttribute
        );
    }

    private static function argumentsFound(?string $streamName, ?string $legacyStreamName, ?string $connectionReferenceName): string
    {
        return implode(', ', array_filter([
            $streamName === null ? null : "'{$streamName}'",
            $legacyStreamName === null ? null : "legacyStreamName: '{$legacyStreamName}'",
            $connectionReferenceName === null ? null : 'connectionReferenceName: ' . StreamConfigurationGuard::connectionInPhp($connectionReferenceName),
        ]));
    }

    private static function configurationOf(string $streamName, bool $isCreatedByEcotone1, ?string $connectionReferenceName): StreamConfiguration
    {
        $streamConfiguration = $isCreatedByEcotone1 ? StreamConfiguration::createdByEcotone1($streamName) : StreamConfiguration::create($streamName);
        if ($streamName === StreamTableRegistry::DEFAULT_STREAM) {
            return StreamConfiguration::forDefault(connection: $connectionReferenceName, tableName: $streamConfiguration->tableName);
        }

        return $connectionReferenceName === null ? $streamConfiguration : $streamConfiguration->withConnection($connectionReferenceName);
    }
}
