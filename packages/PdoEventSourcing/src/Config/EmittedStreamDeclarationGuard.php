<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Config;

use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Apache-2.0
 */
final class EmittedStreamDeclarationGuard
{
    /**
     * @param array<class-string, Stream> $emittedStreams
     * @param array<string, Stream> $streamAttributes
     */
    public static function assertEveryEmittedStreamIsStoredInOnePlace(array $emittedStreams, array $streamAttributes): void
    {
        foreach ($emittedStreams as $emittingClass => $emittedStream) {
            foreach ($streamAttributes as $declaredOn => $stream) {
                if ($declaredOn === $emittingClass || $stream->getName() !== $emittedStream->getName()) {
                    continue;
                }
                if ($stream->getTableName() === $emittedStream->getTableName() && $stream->getConnectionReferenceName() === $emittedStream->getConnectionReferenceName()) {
                    continue;
                }
                $otherAttribute = isset($emittedStreams[$declaredOn]) ? 'EmitToStream' : 'Stream';

                throw ConfigurationException::create(
                    "The stream '{$emittedStream->getName()}' is declared in two ways that store it in different places: "
                    . '#[EmitToStream(' . self::arguments($emittedStream) . ")] on {$emittingClass} in the table '{$emittedStream->getTableName()}' on the connection '{$emittedStream->getConnectionReferenceName()}', and "
                    . "#[{$otherAttribute}(" . self::arguments($stream) . ")] on {$declaredOn} in the table '{$stream->getTableName()}' on the connection '{$stream->getConnectionReferenceName()}'. "
                    . 'A stream has one table on one connection, so the events written through one declaration would never be read through the other. '
                    . 'Declare it the same way in both places: #[EmitToStream(' . self::arguments($stream) . ")] on the first or #[{$otherAttribute}(" . self::arguments($emittedStream) . ')] on the second. '
                    . 'Or name another stream in one of them.',
                    DbalEventSourcingErrorCode::EmittedStreamDeclaredInTwoPlaces
                );
            }
        }
    }

    /**
     * @param array<class-string, Stream> $emittedStreams
     * @param array<class-string, string> $projectionNames
     * @param array<class-string, array<string, string>> $streamsReadByEmittingProjections
     */
    public static function assertNoProjectionEmitsToAStreamItReads(array $emittedStreams, array $projectionNames, array $streamsReadByEmittingProjections): void
    {
        foreach ($emittedStreams as $projectionClass => $emittedStream) {
            foreach ($streamsReadByEmittingProjections[$projectionClass] ?? [] as $sourceAttribute => $streamName) {
                if ($streamName !== $emittedStream->getName()) {
                    continue;
                }

                throw ConfigurationException::create(
                    "Projection `{$projectionNames[$projectionClass]}` ({$projectionClass}) emits to the stream '{$streamName}' with #[EmitToStream] and reads that same stream through {$sourceAttribute}. "
                    . 'The events it emits would be stored among the events it projects and come back to it. '
                    . "Emit to a stream the projection does not read, for example #[EmitToStream('{$streamName}_updates')], and read that one from the projection that needs the emitted events.",
                    DbalEventSourcingErrorCode::EmitToStreamTheProjectionReads
                );
            }
        }
    }

    private static function arguments(Stream $stream): string
    {
        $arguments = $stream->legacyStreamName !== null ? "legacyStreamName: '{$stream->legacyStreamName}'" : "'{$stream->getName()}'";

        return $stream->getConnectionReferenceName() === DbalConnectionReference::DEFAULT
            ? $arguments
            : "{$arguments}, connectionReferenceName: '{$stream->getConnectionReferenceName()}'";
    }
}
