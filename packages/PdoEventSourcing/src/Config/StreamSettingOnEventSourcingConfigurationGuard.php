<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Config;

use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Projecting\EventStoreNameGuard;

/**
 * licence Apache-2.0
 */
final class StreamSettingOnEventSourcingConfigurationGuard
{
    private const ONE_DATABASE = ', but EventSourcingConfiguration configures no stream: a stream is in one database, so it is configured once, with StreamConfiguration. ';

    public static function assertNoConnectionIsNamed(?string $connectionReferenceName): void
    {
        if ($connectionReferenceName === null) {
            return;
        }

        throw self::refusal(
            'EventSourcingConfiguration::create(' . StreamConfigurationGuard::connectionInPhp($connectionReferenceName) . ') names a connection' . self::ONE_DATABASE
            . ($connectionReferenceName === DbalConnectionReference::DEFAULT
                ? 'Leave the connection out: the default stream is on the default connection unless StreamConfiguration::forDefault(..) names another one.'
                : 'Leave the connection out and give Ecotone ' . StreamConfigurationGuard::inPhp(StreamConfiguration::forDefault($connectionReferenceName)) . ', returned from a #[ServiceContext] method: the default stream and every stream without a configuration of its own are on that connection. '
                    . "If the table of the default stream has another name, add name: '<table>'.")
        );
    }

    public static function assertNoEventStoreIsNamed(?string $eventStoreReferenceName): void
    {
        if ($eventStoreReferenceName !== null) {
            throw self::refusal("EventSourcingConfiguration::create(eventStoreReferenceName: '{$eventStoreReferenceName}') names the event store" . EventStoreNameGuard::oneEventStore('EventSourcingConfiguration::createWithDefaults()', $eventStoreReferenceName));
        }
    }

    public static function tableOfDefaultStreamIsNamed(string $tableName): ConfigurationException
    {
        return self::refusal(
            "EventSourcingConfiguration::withDefaultEventStreamTableName('{$tableName}') names a table" . self::ONE_DATABASE
            . "Remove the call and give Ecotone StreamConfiguration::forDefault(name: '{$tableName}'), returned from a #[ServiceContext] method. "
            . "If the default stream is on another connection than the default one, name it there too: StreamConfiguration::forDefault('<connection>', '{$tableName}')."
        );
    }

    private static function refusal(string $message): ConfigurationException
    {
        return ConfigurationException::create($message, DbalEventSourcingErrorCode::StreamSettingOnEventSourcingConfiguration);
    }
}
