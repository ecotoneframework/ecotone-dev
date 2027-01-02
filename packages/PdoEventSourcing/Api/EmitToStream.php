<?php

declare(strict_types=1);

namespace Ecotone\Api\EventSourcing;

use Attribute;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\EventSourcing\Config\StreamSettingOnAttributeGuard;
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
        ?string $legacyStreamName = null,
        ?string $connectionReferenceName = null,
    ) {
        StreamSettingOnAttributeGuard::assertCarriesTheNameOnly(attribute: 'EmitToStream', streamName: $stream, legacyStreamName: $legacyStreamName, connectionReferenceName: $connectionReferenceName);
        if (($stream ?? '') === '') {
            throw ConfigurationException::create(
                '#[EmitToStream] names no stream, so EventStreamEmitter::emit() has nowhere to write. '
                . "Name the stream: #[EmitToStream('order_list_updates')]. "
                . 'To emit to the default stream ecotone_event_stream, remove the attribute.',
                DbalEventSourcingErrorCode::EmitToStreamWithoutStream
            );
        }
    }
}
