<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Config\Annotation\ModuleConfiguration;

use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\TimeToLive;
use Ecotone\Api\ExtensionObject\DelayedMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TimeToLiveMessageChannelBuilder;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Handler\InterfaceToCall;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeliveryAttributesOnChannels
{
    /**
     * @param string[] $channelNames
     * @param MessageChannelBuilder[] $channelBuilders
     */
    public static function refuseUnsupported(InterfaceToCall $handler, string $endpointId, array $channelNames, array $channelBuilders): void
    {
        $channels = [];
        foreach ($channelBuilders as $channelBuilder) {
            if (in_array($channelBuilder->getMessageChannelName(), $channelNames, true)) {
                $channels[] = $channelBuilder;
            }
        }
        if (count($channels) !== count($channelNames)) {
            return;
        }
        $described = "Handler {$handler->getInterfaceName()}::{$handler->getMethodName()} (endpoint `{$endpointId}`)";
        $listed = 'message channel `' . implode('`, `', $channelNames) . '`';

        if ($handler->hasAnnotation(Delayed::class)) {
            $declaring = array_filter($channels, static fn (MessageChannelBuilder $channel): bool => $channel instanceof DelayedMessageChannelBuilder);
            if (count($declaring) === count($channels) && array_filter($declaring, static fn (DelayedMessageChannelBuilder $channel): bool => $channel->supportsDelayedMessages()) === []) {
                throw ConfigurationException::create("{$described} has #[Delayed], but {$listed} does not delay messages, so the message would be handled as soon as it is sent. Remove #[Delayed] from this handler, or send it through a message channel that delays messages.");
            }
            $delay = self::fixedDelayOf($handler);
            foreach ($declaring as $channel) {
                $maximumDelay = $channel->maximumDelay();
                if ($delay !== null && $maximumDelay !== null && $channel->supportsDelayedMessages() && $delay->isGreaterThan($maximumDelay)) {
                    throw ConfigurationException::create("{$described} has #[Delayed] of {$delay->inSeconds()} seconds, but message channel `{$channel->getMessageChannelName()}` delays a message for at most {$maximumDelay->inSeconds()} seconds. Lower the delay to {$maximumDelay->inSeconds()} seconds or less, or send it through a message channel without that limit.");
                }
            }
        }

        if ($handler->hasAnnotation(TimeToLive::class)) {
            $declaring = array_filter($channels, static fn (MessageChannelBuilder $channel): bool => $channel instanceof TimeToLiveMessageChannelBuilder);
            if (count($declaring) === count($channels) && array_filter($declaring, static fn (TimeToLiveMessageChannelBuilder $channel): bool => $channel->supportsTimeToLive()) === []) {
                throw ConfigurationException::create("{$described} has #[TimeToLive], but {$listed} does not expire messages, so the message would stay in the channel until it is handled. Remove #[TimeToLive] from this handler, or send it through a message channel that expires messages.");
            }
        }
    }

    private static function fixedDelayOf(InterfaceToCall $handler): ?Duration
    {
        foreach ($handler->getAnnotationsByImportanceOrder(Delayed::class) as $delayed) {
            if ($delayed->headerValue instanceof Duration) {
                return $delayed->headerValue;
            }
            if (is_int($delayed->headerValue)) {
                return Duration::milliseconds($delayed->headerValue);
            }

            return null;
        }

        return null;
    }
}
