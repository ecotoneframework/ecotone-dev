<?php

declare(strict_types=1);

namespace Ecotone\Enqueue;

use Ecotone\Api\ErrorCode\HandlerAttributeErrorCode;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TimeToLiveMessageChannelBuilder;
use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Apache-2.0
 * @internal
 */
final class DefaultTimeToLiveOnChannels
{
    /**
     * @param class-string<EnqueueMessageChannelBuilder&TimeToLiveMessageChannelBuilder> $channelBuilderClass
     * @param object[] $extensionObjects
     */
    public static function refuseUnsupported(string $channelBuilderClass, array $extensionObjects): void
    {
        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof DynamicMessageChannelBuilder) {
                self::refuseUnsupported($channelBuilderClass, $extensionObject->internalMessageChannels);
            }
            if (! $extensionObject instanceof $channelBuilderClass || $extensionObject->supportsTimeToLive()) {
                continue;
            }
            if (! in_array(needle: $extensionObject->getOutboundChannelAdapter()->getDefaultTimeToLive(), haystack: [null, 0], strict: true)) {
                throw ConfigurationException::create("Message channel `{$extensionObject->getMessageChannelName()}` has a default time to live, set with withDefaultTimeToLive(), but it does not expire messages, so a message would stay in the channel until it is handled. Remove withDefaultTimeToLive() from the channel, or use a message channel that expires messages. To have old messages dropped anyway, limit at the broker how long it keeps them.", HandlerAttributeErrorCode::TimeToLiveOnChannelThatDoesNotExpire);
            }
        }
    }
}
