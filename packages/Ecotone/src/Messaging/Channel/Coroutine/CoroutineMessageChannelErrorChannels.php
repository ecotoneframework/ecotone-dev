<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\Coroutine;

use Ecotone\Api\ExtensionObject\GlobalPollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Handler\Recoverability\DeadLetterChannels;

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
final class CoroutineMessageChannelErrorChannels
{
    /**
     * @param list<string> $channelNames
     * @param object[] $extensionObjects
     * @return array<string, string>
     */
    public static function configuredFor(array $channelNames, array $extensionObjects): array
    {
        $ofEveryChannel = ExtensionObjectResolver::resolveUnique(className: GlobalPollableChannelConfiguration::class, extensionObjects: $extensionObjects, default: GlobalPollableChannelConfiguration::createWithDefaults())->errorChannelName
            ?? ExtensionObjectResolver::resolveUnique(className: ServiceConfiguration::class, extensionObjects: $extensionObjects, default: ServiceConfiguration::createWithDefaults())->defaultErrorChannel;
        $ofChannels = array_column(array: ExtensionObjectResolver::resolve(PollableChannelConfiguration::class, $extensionObjects), column_key: 'errorChannelName', index_key: 'channelName');

        $configured = array_filter(array_combine($channelNames, array_map(static fn (string $channelName): ?string => $ofChannels[$channelName] ?? $ofEveryChannel, $channelNames)));
        $deadLetterChannels = new DeadLetterChannels(DeadLetterChannels::configuredBy($extensionObjects));

        return array_map($deadLetterChannels->of(...), $configured);
    }

    /**
     * @param array<string, string> $errorChannelNames
     * @return array<string, string>
     */
    public static function apartFromTheirChannel(array $errorChannelNames): array
    {
        return array_filter(array: $errorChannelNames, callback: static fn (string $errorChannelName, string $channelName): bool => $errorChannelName !== $channelName, mode: ARRAY_FILTER_USE_BOTH);
    }
}
