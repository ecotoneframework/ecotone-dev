<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Config;

use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Dbal\Database\DatabaseSetupNotice;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Projecting\StreamFilter;

/**
 * licence Apache-2.0
 */
final class StreamConnectionNotices
{
    /**
     * @param array<string, array{stream: string, configuration: string}> $streamsWithoutConnection
     * @param array<string, StreamFilter[]> $projectionStreamFilters
     * @return DatabaseSetupNotice[]
     */
    public static function of(array $streamsWithoutConnection, array $projectionStreamFilters, StreamTableRegistry $streamTableRegistry): array
    {
        $connection = $streamTableRegistry->connectionReferenceFor(StreamTableRegistry::DEFAULT_STREAM);
        $otherConnections = array_values(array_diff($streamTableRegistry->connectionReferenceNames(), [$connection]));

        $notices = [];
        if ($streamsWithoutConnection !== []) {
            $streamNames = implode("', '", array_column($streamsWithoutConnection, 'stream'));
            $default = DbalConnectionReference::DEFAULT;
            $notices[] = new DatabaseSetupNotice(
                "These streams have no StreamConfiguration with a connection, so they are on connection '{$connection}', where the default stream is: '{$streamNames}'. Before, a #[Stream] without a connection was on the default connection '{$default}'. "
                . "If the events of one are there, add StreamConfiguration::create('<stream>')->withConnection('{$default}'); otherwise StreamConfiguration::create('<stream>')->withConnection('{$connection}') ends this line for it."
            );
        }

        $alsoOn = implode("', '", $otherConnections);
        foreach ($otherConnections === [] ? [] : $projectionStreamFilters as $projectionName => $filters) {
            foreach ($filters as $filter) {
                if ($filter->tag !== null && $filter->connection === null) {
                    $notices[] = new DatabaseSetupNotice(
                        "Projection '{$projectionName}' reads the tag '{$filter->tag}' on connection '{$connection}', where the default stream is, but streams are also on '{$alsoOn}', and it does not see events with the tag there. "
                        . "If it is to read those instead, use #[FromTaggedStream('{$filter->tag}', connection: '{$otherConnections[0]}')]. If not, #[FromTaggedStream('{$filter->tag}', connection: '{$connection}')] ends this line."
                    );
                }
            }
        }

        return $notices;
    }
}
