<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Config;

use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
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
     */
    public static function assertNoEmittedStreamContradictsTheDefaultStream(array $emittedStreams, EventSourcingConfiguration $eventSourcingConfiguration): void
    {
        foreach ($emittedStreams as $emittingClass => $emittedStream) {
            if (! DefaultStreamDeclaration::namesTheDefaultStream($emittedStream) || DefaultStreamDeclaration::meansTheConfiguredDefaultStream($emittedStream, $eventSourcingConfiguration)) {
                continue;
            }

            throw ConfigurationException::create(
                '#[EmitToStream(' . self::arguments($emittedStream) . ")] on {$emittingClass} names the default stream '{$emittedStream->getName()}' and stores it in the table '{$emittedStream->getTableName()}' on the connection '{$emittedStream->getConnectionReferenceName()}', "
                . "while EventSourcingConfiguration stores the default stream in the table '{$eventSourcingConfiguration->getDefaultEventStreamTableName()}' on the connection '{$eventSourcingConfiguration->getConnectionReferenceName()}'. "
                . 'The default stream holds the events of every aggregate without #[Stream], so it has one table on one connection. '
                . "To emit to the default stream, use #[EmitToStream('{$emittedStream->getName()}')] or remove the attribute. "
                . 'To store the default stream elsewhere, use EventSourcingConfiguration::create($connectionReferenceName)->withDefaultEventStreamTableName($tableName). '
                . 'To emit to a stream of its own, name another stream.',
                DbalEventSourcingErrorCode::EmitToDefaultStreamStoredElsewhere
            );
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
