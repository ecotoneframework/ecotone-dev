<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Config;

use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Apache-2.0
 */
final class RenamedLegacyStreamGuard
{
    /**
     * @param array<string, Stream> $streamAttributes
     */
    public static function assertLegacyStreamsKeepTheirName(array $streamAttributes): void
    {
        foreach ($streamAttributes as $declaredOn => $stream) {
            $legacyStreamName = $stream->legacyStreamName;
            if ($legacyStreamName === null || $legacyStreamName === $stream->getName()) {
                continue;
            }

            throw ConfigurationException::create(
                "{$declaredOn} declares the stream '{$legacyStreamName}' of Ecotone 1.x under the new name '{$stream->getName()}'. "
                . 'Projections keep their position under the stream name, so under a new one they would not find it and would project the whole stream again, on top of the read model they already filled. '
                . "Keep the 1.x name: #[Stream(legacyStreamName: '{$legacyStreamName}')], and use '{$legacyStreamName}' wherever the stream is named, in #[FromStream] for example. "
                . "For a new, empty stream, drop legacyStreamName: #[Stream('{$stream->getName()}')].",
                DbalEventSourcingErrorCode::LegacyStreamRenamed
            );
        }
    }
}
