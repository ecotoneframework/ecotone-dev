<?php

declare(strict_types=1);

namespace Ecotone\Api\EventSourcing;

use Attribute;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\EventSourcing\Config\StreamSettingOnAttributeGuard;
use Ecotone\Messaging\Config\ConfigurationException;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
/**
 * licence Apache-2.0
 */
final class Stream
{
    public function __construct(
        public readonly ?string $name = null,
        ?string $legacyStreamName = null,
        ?string $connectionReferenceName = null,
    ) {
        StreamSettingOnAttributeGuard::assertCarriesTheNameOnly(attribute: 'Stream', streamName: $name, legacyStreamName: $legacyStreamName, connectionReferenceName: $connectionReferenceName);
        if ($name === null) {
            throw ConfigurationException::create("#[Stream] names no stream. Name it: #[Stream('orders')].", DbalEventSourcingErrorCode::StreamWithoutName);
        }
        if ($name === '') {
            throw ConfigurationException::create("#[Stream('')] names no stream. Name it: #[Stream('orders')].", DbalEventSourcingErrorCode::StreamNameEmpty);
        }
    }

    public function getName(): string
    {
        return $this->name;
    }
}
