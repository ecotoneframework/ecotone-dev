<?php

declare(strict_types=1);

namespace Ecotone\Api\EventSourcing;

use Attribute;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Messaging\Config\ConfigurationException;

#[Attribute(Attribute::TARGET_CLASS)]
/**
 * licence Apache-2.0
 *
 * @link https://docs.ecotone.tech/modelling/event-sourcing/setting-up-projections/emitting-events
 */
final class EmitToStream
{
    public function __construct(
        public readonly ?string $stream = null,
        public readonly ?string $legacyStreamName = null,
        public readonly string $connectionReferenceName = DbalConnectionReference::DEFAULT,
    ) {
        if ($stream !== null && $legacyStreamName !== null) {
            throw ConfigurationException::create(
                "#[EmitToStream] names both the stream '{$stream}' and the Ecotone 1.x stream '{$legacyStreamName}', and EventStreamEmitter::emit() writes to one stream. "
                . "A stream Ecotone 1.x created keeps its name, because the projections reading it store their position under it: use #[EmitToStream(legacyStreamName: '{$legacyStreamName}')]. "
                . "For a new, empty stream use #[EmitToStream('{$stream}')].",
                DbalEventSourcingErrorCode::EmitToStreamNamingTwoStreams
            );
        }
        if (($stream ?? $legacyStreamName ?? '') === '') {
            throw ConfigurationException::create(
                '#[EmitToStream] names no stream, so EventStreamEmitter::emit() has nowhere to write. '
                . "Name the stream: #[EmitToStream('order_list_updates')], or for a stream Ecotone 1.x created, #[EmitToStream(legacyStreamName: 'projection_order_list')]. "
                . 'To emit to the default stream ecotone_event_stream, remove the attribute.',
                DbalEventSourcingErrorCode::EmitToStreamWithoutStream
            );
        }
    }
}
