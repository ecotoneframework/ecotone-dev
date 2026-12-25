<?php

declare(strict_types=1);

namespace Ecotone\Api\EventSourcing;

use Attribute;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Messaging\Support\Assert;

use function sha1;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
/**
 * licence Apache-2.0
 */
final class Stream
{
    public function __construct(
        private ?string $name = null,
        public readonly ?string $legacyStreamName = null,
        private string $connectionReferenceName = DbalConnectionReference::DEFAULT,
    ) {
        Assert::isTrue(
            $name !== null || $legacyStreamName !== null,
            'Stream attribute requires either a name or a legacyStreamName',
            code: DbalEventSourcingErrorCode::StreamWithoutName
        );
        Assert::isTrue($name !== '', "Stream name can't be empty", code: DbalEventSourcingErrorCode::StreamNameEmpty);
        Assert::isTrue($legacyStreamName !== '', "Legacy stream name can't be empty", code: DbalEventSourcingErrorCode::LegacyStreamNameEmpty);
    }

    public function getName(): string
    {
        return $this->name ?? $this->legacyStreamName;
    }

    public function getTableName(): string
    {
        if ($this->legacyStreamName !== null) {
            return '_' . sha1($this->legacyStreamName);
        }

        return $this->name;
    }

    public function getConnectionReferenceName(): string
    {
        return $this->connectionReferenceName;
    }
}
