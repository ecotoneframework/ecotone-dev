<?php

declare(strict_types=1);

namespace Ecotone\Projecting;

use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Apache-2.0
 */
final class EventStoreNameGuard
{
    /**
     * @param array<string, ?string> $arguments
     */
    public static function assertNamesNoEventStore(string $attribute, string $source, array $arguments, ?string $eventStoreReferenceName): void
    {
        if ($eventStoreReferenceName === null) {
            return;
        }

        $written = "'{$source}'";
        foreach (array_filter($arguments, is_string(...)) as $name => $value) {
            $written .= ", {$name}: '{$value}'";
        }

        throw ConfigurationException::create(
            "#[{$attribute}({$written}, eventStoreReferenceName: '{$eventStoreReferenceName}')] names an event store" . self::oneEventStore("#[{$attribute}({$written})]", $eventStoreReferenceName),
            EventSourcingErrorCode::EventStoreNameOnAttribute,
        );
    }

    public static function oneEventStore(string $toWrite, string $eventStoreReferenceName): string
    {
        return ', but there is one event store, always injected as ' . EventStore::class . ", and every projection reads it. Write {$toWrite}."
            . ($eventStoreReferenceName === EventStore::class ? '' : " If your application injects the event store as '{$eventStoreReferenceName}', inject " . EventStore::class . " there, or make '{$eventStoreReferenceName}' an alias of it in your own container.");
    }
}
