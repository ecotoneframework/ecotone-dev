<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\DynamicChannel;

use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Messaging\Endpoint\PollingConsumer\ChannelsInCycle;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 */
final class ChannelsOfDynamicChannelInCycle implements ChannelsInCycle
{
    /**
     * @param array<string, int> $channelsByDynamicChannelName
     */
    public function __construct(private readonly array $channelsByDynamicChannelName)
    {
    }

    public function numberFor(string $channelName): int
    {
        return $this->channelsByDynamicChannelName[$channelName] ?? 1;
    }

    /**
     * @param DynamicMessageChannelBuilder[] $dynamicChannels
     * @return array<string, int>
     */
    public static function countedByName(array $dynamicChannels): array
    {
        $dynamicChannelsByName = [];
        foreach ($dynamicChannels as $dynamicChannel) {
            $dynamicChannelsByName[$dynamicChannel->getMessageChannelName()] = $dynamicChannel;
        }

        return array_map(
            static fn (DynamicMessageChannelBuilder $dynamicChannel): int => self::channelsReachedThrough(dynamicChannel: $dynamicChannel, dynamicChannelsByName: $dynamicChannelsByName, alreadyFollowed: []),
            $dynamicChannelsByName,
        );
    }

    /**
     * @param array<string, DynamicMessageChannelBuilder> $dynamicChannelsByName
     * @param DynamicMessageChannelBuilder[] $alreadyFollowed
     */
    private static function channelsReachedThrough(DynamicMessageChannelBuilder $dynamicChannel, array $dynamicChannelsByName, array $alreadyFollowed): int
    {
        if ($dynamicChannel->receivingChannelNames === [] || in_array(needle: $dynamicChannel, haystack: $alreadyFollowed, strict: true)) {
            return 1;
        }

        $internalChannels = self::internalChannelsByName($dynamicChannel);
        $channelsOfInnerChannels = [1];
        foreach ($dynamicChannel->receivingChannelNames as $receivingChannelName) {
            $innerChannel = $internalChannels[$receivingChannelName] ?? $dynamicChannelsByName[$receivingChannelName] ?? null;
            if ($innerChannel instanceof DynamicMessageChannelBuilder) {
                $channelsOfInnerChannels[] = self::channelsReachedThrough(
                    dynamicChannel: $innerChannel,
                    dynamicChannelsByName: $dynamicChannelsByName,
                    alreadyFollowed: [...$alreadyFollowed, $dynamicChannel],
                );
            }
        }

        return count($dynamicChannel->receivingChannelNames) * max($channelsOfInnerChannels);
    }

    /**
     * @return array<string, MessageChannelBuilder>
     */
    private static function internalChannelsByName(DynamicMessageChannelBuilder $dynamicChannel): array
    {
        $internalChannels = [];
        foreach ($dynamicChannel->internalMessageChannels as $name => $internalChannel) {
            $internalChannels[is_int($name) ? $internalChannel->getMessageChannelName() : $name] = $internalChannel;
        }

        return $internalChannels;
    }
}
