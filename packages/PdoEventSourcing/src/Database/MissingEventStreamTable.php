<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Database;

use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Dbal\Database\MissingTableInstructions;
use Ecotone\Messaging\Config\ConfigurationException;

use function implode;

/**
 * licence Apache-2.0
 */
final class MissingEventStreamTable
{
    /**
     * @param array<string, array{stream: string, configuration: string, configured: bool}> $streamsWithoutConnection
     */
    public function __construct(private ?string $consoleInvocationPrefix = null, private array $streamsWithoutConnection = [])
    {
    }

    /**
     * @param string[] $declaredStreamNames
     */
    public function undeclaredStreamReadByProjectionException(string $projectionName, string $streamName, array $declaredStreamNames): ConfigurationException
    {
        return ConfigurationException::create(
            "Projection `{$projectionName}` reads event stream `{$streamName}` through #[FromStream('{$streamName}')], " . $this->undeclaredStreamInstructions($streamName, $declaredStreamNames),
            DbalEventSourcingErrorCode::UndeclaredStreamReadByProjection
        );
    }

    /**
     * @param string[] $declaredStreamNames
     */
    public function undeclaredStreamAppendedToException(string $streamName, array $declaredStreamNames): ConfigurationException
    {
        return ConfigurationException::create(
            "Event stream `{$streamName}` is appended to, " . $this->undeclaredStreamInstructions($streamName, $declaredStreamNames),
            DbalEventSourcingErrorCode::UndeclaredStreamAppendedTo
        );
    }

    public function exceptionFor(string $tableName, ?string $connectionReferenceName = null): ConfigurationException
    {
        $stream = $this->streamsWithoutConnection[$tableName] ?? null;

        return ConfigurationException::create(
            MissingTableInstructions::build(EventStreamTableManager::FEATURE_NAME, $tableName, $this->consoleInvocationPrefix, $connectionReferenceName)
            . ($stream === null ? '' : "\n\nThe stream '{$stream['stream']}' names no connection, so it was looked for on '{$connectionReferenceName}', where the default stream is. If the events of the stream '{$stream['stream']}' are on another connection, name it: {$stream['configuration']}->withConnection('<connection>')."),
            DbalEventSourcingErrorCode::EventStreamTableMissing
        );
    }

    /**
     * @param string[] $declaredStreamNames
     */
    private function undeclaredStreamInstructions(string $streamName, array $declaredStreamNames): string
    {
        $setupCommand = ($this->consoleInvocationPrefix === null ? '' : $this->consoleInvocationPrefix . ' ') . 'ecotone:migration:database:setup --initialize';

        return 'but nothing declares that stream, so no migration will ever create its table: ecotone:migration:database:setup creates the tables of the default stream and of every stream a #[Stream], a #[EmitToStream] or a StreamConfiguration declares. '
            . "Declare it with #[Stream('{$streamName}')] on the class that owns its events - an event-sourced aggregate or any class Ecotone scans - or with #[EmitToStream('{$streamName}')] on the projection that emits to it, or with StreamConfiguration::create('{$streamName}') in a #[ServiceContext] method, "
            . "and create its table with {$setupCommand} (in an EcotoneLite flow test, \$ecotone->setupDatabaseTables()). "
            . 'Or use a declared stream: ' . implode(', ', $declaredStreamNames) . '.';
    }
}
