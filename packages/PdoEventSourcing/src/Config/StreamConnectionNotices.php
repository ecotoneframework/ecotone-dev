<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Config;

use Ecotone\Dbal\Database\DatabaseSetupNotice;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Projecting\StreamFilter;

/**
 * licence Apache-2.0
 */
final class StreamConnectionNotices
{
    /**
     * @param array<string, array{stream: string, configuration: string, configured: bool}> $streamsWithoutConnection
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
            $advice = [];
            foreach ($streamsWithoutConnection as $stream) {
                $action = $stream['configured'] ? 'Change the existing configuration to' : 'Add';
                $advice[] = "{$action} {$stream['configuration']}->withConnection(DbalConnectionFactory::class) to keep the stream on the default connection, or use {$stream['configuration']}->withConnection('{$connection}') to select the new one.";
            }
            $notices[] = new DatabaseSetupNotice(
                "These streams follow connection '{$connection}', where the default stream is: '{$streamNames}'. A #[Stream] without a connection used to select the default connection. "
                . 'If the table exists on both connections, check both histories before starting the application. Reading the other table can hide existing events. '
                . implode(' ', $advice)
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
