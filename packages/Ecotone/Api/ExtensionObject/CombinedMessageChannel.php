<?php

declare(strict_types=1);

namespace Ecotone\Api\ExtensionObject;

use Ecotone\Api\ErrorCode\MessagingSystemErrorCode;
use Ecotone\Messaging\Support\Assert;

/**
 * licence Apache-2.0
 */
class CombinedMessageChannel
{
    protected function __construct(private string $referenceName, public readonly array $combinedChannels)
    {
        Assert::notNull($referenceName, 'Reference name can not be null', code: MessagingSystemErrorCode::CombinedChannelReferenceNameMissing);
        Assert::notNullAndEmpty($this->combinedChannels, 'Combined channels can not be empty', code: MessagingSystemErrorCode::CombinedChannelsEmpty);
        foreach ($this->combinedChannels as $combinedChannel) {
            Assert::isTrue(is_string($combinedChannel), sprintf('Combined channel for %s should be a name (string). Register concrete Message Channel implementations in Service Context.', $this->referenceName), code: MessagingSystemErrorCode::CombinedChannelNotAName);
        }
    }

    public static function create(string $referenceName, array $combinedChannels): self
    {
        return new self($referenceName, $combinedChannels);
    }

    public function getReferenceName(): string
    {
        return $this->referenceName;
    }
}
