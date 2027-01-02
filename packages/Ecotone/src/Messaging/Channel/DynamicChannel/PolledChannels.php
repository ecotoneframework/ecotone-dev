<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\DynamicChannel;

use Ecotone\Api\Messaging\PollableChannel;
use Throwable;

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
final class PolledChannels
{
    /** @var array<string, array<string, array<int, PollableChannel>>> */
    private array $byEndpoint = [];

    public function beginPoll(string $endpointId, string $dynamicChannel): void
    {
        $polled = $this->byEndpoint[$endpointId] ?? [];
        unset($this->byEndpoint[$endpointId]);
        $polled[$dynamicChannel] ??= [];
        $this->byEndpoint[$endpointId] = $polled;
    }

    public function record(string $endpointId, string $dynamicChannel, PollableChannel $channel): void
    {
        $this->byEndpoint[$endpointId][$dynamicChannel][spl_object_id($channel)] = $channel;
    }

    public function stopLastConsumer(string $dynamicChannel): void
    {
        $failure = null;
        foreach ($this->takeChannels($dynamicChannel) as $channel) {
            try {
                $channel->onConsumerStop();
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @return array<int, PollableChannel> */
    private function takeChannels(string $dynamicChannel): array
    {
        foreach (array_reverse($this->byEndpoint, preserve_keys: true) as $endpointId => $polled) {
            if (! isset($polled[$dynamicChannel])) {
                continue;
            }

            $channels = $polled[$dynamicChannel];
            unset($this->byEndpoint[$endpointId][$dynamicChannel]);
            foreach ($this->byEndpoint[$endpointId] as $name => $remaining) {
                $this->byEndpoint[$endpointId][$name] = array_diff_key($remaining, $channels);
            }
            if ($this->byEndpoint[$endpointId] === []) {
                unset($this->byEndpoint[$endpointId]);
            }

            return $channels;
        }

        return [];
    }
}
