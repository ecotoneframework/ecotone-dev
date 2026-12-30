<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Config;

use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\EventSourcing\StreamTableRegistry;

use function in_array;

/**
 * licence Apache-2.0
 */
final class DefaultStreamDeclaration
{
    public static function namesTheDefaultStream(Stream $stream): bool
    {
        return $stream->getName() === StreamTableRegistry::DEFAULT_STREAM;
    }

    public static function meansTheConfiguredDefaultStream(Stream $stream, EventSourcingConfiguration $eventSourcingConfiguration): bool
    {
        return self::namesTheDefaultStream($stream)
            && $stream->legacyStreamName === null
            && in_array($stream->getConnectionReferenceName(), [DbalConnectionReference::DEFAULT, $eventSourcingConfiguration->getConnectionReferenceName()], true);
    }
}
