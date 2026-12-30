<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Config;

use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\EventSourcing\EmitToStream;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Apache-2.0
 */
final class EmitToStreamPlacementGuard
{
    /**
     * @param array<class-string, Stream> $streamsDeclaredOnProjections
     */
    public static function assertNoProjectionDeclaresAStream(array $streamsDeclaredOnProjections): void
    {
        foreach ($streamsDeclaredOnProjections as $projectionClass => $stream) {
            $arguments = self::arguments(stream: $stream->legacyStreamName === null ? $stream->getName() : null, legacyStreamName: $stream->legacyStreamName, connectionReferenceName: $stream->getConnectionReferenceName());

            throw ConfigurationException::create(
                "#[Stream] is declared on the projection {$projectionClass}, where it could be read as the stream the projection reads or as the stream it emits to. "
                . "Replace it with #[EmitToStream({$arguments})] to make EventStreamEmitter::emit() write there, which also declares the stream for EventStreamEmitter::linkTo(). "
                . "The streams the projection reads are named with #[FromStream] or #[FromAggregateStream]; to declare a stream it reads, move #[Stream({$arguments})] to the class that owns the stream's events, or to any other class Ecotone scans.",
                DbalEventSourcingErrorCode::StreamDeclaredOnProjection
            );
        }
    }

    /**
     * @param array<class-string, EmitToStream> $emitToStreamOutsideProjections
     */
    public static function assertEmitToStreamIsDeclaredOnProjections(array $emitToStreamOutsideProjections): void
    {
        foreach ($emitToStreamOutsideProjections as $class => $emitToStream) {
            $arguments = self::arguments(stream: $emitToStream->stream, legacyStreamName: $emitToStream->legacyStreamName, connectionReferenceName: $emitToStream->connectionReferenceName);
            $streamName = $emitToStream->stream ?? $emitToStream->legacyStreamName;

            throw ConfigurationException::create(
                "#[EmitToStream] is declared on {$class}, which is not a projection. "
                . 'It names the stream EventStreamEmitter::emit() writes to, and emit() works only where a projection handles an event. '
                . "Add #[Projection] to the class, or declare the stream with #[Stream({$arguments})] and write to it with EventStreamEmitter::linkTo('{$streamName}', \$events).",
                DbalEventSourcingErrorCode::EmitToStreamOutsideProjection
            );
        }
    }

    private static function arguments(?string $stream, ?string $legacyStreamName, string $connectionReferenceName): string
    {
        $arguments = $legacyStreamName !== null ? "legacyStreamName: '{$legacyStreamName}'" : "'{$stream}'";

        return $connectionReferenceName === DbalConnectionReference::DEFAULT
            ? $arguments
            : "{$arguments}, connectionReferenceName: '{$connectionReferenceName}'";
    }
}
