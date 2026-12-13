<?php

declare(strict_types=1);

namespace App\Graph;

final class PulseOwnParts
{
    /**
     * @return list<string>
     */
    public static function replyChannelsOf(mixed $serviceMaps, string $pulseServiceName): array
    {
        $channels = [];
        foreach (is_array($serviceMaps) ? $serviceMaps : [] as $serviceMap) {
            $channel = is_array($serviceMap) && is_array($serviceMap['commandMapping'] ?? null) ? $serviceMap['commandMapping'][$pulseServiceName] ?? null : null;
            if (is_string($channel)) {
                $channels[] = $channel;
            }
        }

        return array_values(array_unique($channels));
    }

    /**
     * @param array<string, mixed> $flowGraph
     * @param list<string> $replyChannels
     * @return array<string, mixed>
     */
    public static function removedFrom(array $flowGraph, array $replyChannels, string $pulseServiceName): array
    {
        if (! is_array($flowGraph['nodes'] ?? null) || ! is_array($flowGraph['edges'] ?? null)) {
            return $flowGraph;
        }
        $replyChannelIds = array_map(static fn (string $channel): string => 'channel:' . $channel, $replyChannels);
        $edges = array_values(array_filter($flowGraph['edges'], static fn (mixed $edge): bool => ! is_array($edge)
            || ($edge['attributes']['targetService'] ?? null) !== $pulseServiceName
            || ! in_array($edge['to'] ?? null, $replyChannelIds, true)));
        $connected = [];
        foreach ($edges as $edge) {
            if (is_array($edge)) {
                $connected[(string) ($edge['from'] ?? '')] = $connected[(string) ($edge['to'] ?? '')] = true;
            }
        }
        $nodes = [];
        foreach ($flowGraph['nodes'] as $node) {
            if (! is_array($node) || isset($connected[(string) ($node['id'] ?? '')])) {
                $nodes[] = self::withoutMappingToPulse($node, $pulseServiceName);
                continue;
            }
            if (in_array($node['id'] ?? null, $replyChannelIds, true) || self::onlyLeadsToPulse($node, $pulseServiceName)) {
                continue;
            }
            $nodes[] = self::withoutMappingToPulse($node, $pulseServiceName);
        }

        return [...$flowGraph, 'nodes' => $nodes, 'edges' => $edges];
    }

    private static function onlyLeadsToPulse(array $node, string $pulseServiceName): bool
    {
        $commandMapping = $node['attributes']['commandMapping'] ?? null;

        return ($node['kind'] ?? null) === 'distributedBus'
            && is_array($commandMapping)
            && array_keys($commandMapping) === [$pulseServiceName]
            && ($node['attributes']['eventSubscriptions'] ?? []) === [];
    }

    private static function withoutMappingToPulse(mixed $node, string $pulseServiceName): mixed
    {
        if (! is_array($node) || ! is_array($node['attributes']['commandMapping'] ?? null) || ! array_key_exists($pulseServiceName, $node['attributes']['commandMapping'])) {
            return $node;
        }
        unset($node['attributes']['commandMapping'][$pulseServiceName]);

        return $node;
    }
}
