<?php

declare(strict_types=1);

namespace Ecotone\Mcp;

use Ecotone\Composable\ComposableParticipantDescription;
use Ecotone\Composable\ComposableRegistration;
use Ecotone\Messaging\Config\Container\Definition;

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
 *
 * @internal
 */
final class McpComposedSystem
{
    /**
     * @param list<string> $queuesOfOtherParticipants
     * @param array<string, array{owner: string, queue: string, handler: string}> $commandsOfOtherParticipants
     * @param list<array{pattern: string, handler: string, owner: string, queue: string}> $subscriptionsOfUnits
     * @param array<string, array{owner: string, queue: string}> $handlersOfOtherParticipants
     * @param array<string, array{owner: string, queue: string}> $handlersReachedOnlyByName
     * @param array<string, array{owner: string, transport: string, handlers: list<string>}> $queuesOfKnownHandlers
     * @param array<string, string> $handlersAUnitReturnsTo
     * @param array<string, string> $commandsUnitsSend
     */
    public function __construct(
        public readonly string $unitName,
        public readonly array $queuesOfOtherParticipants,
        public readonly array $commandsOfOtherParticipants,
        public readonly array $subscriptionsOfUnits,
        public readonly array $handlersOfOtherParticipants,
        public readonly array $handlersReachedOnlyByName,
        public readonly array $queuesOfKnownHandlers,
        public readonly array $handlersAUnitReturnsTo,
        public readonly array $commandsUnitsSend,
    ) {
    }

    /**
     * @param list<ComposableParticipantDescription> $participants
     */
    public static function definitionFor(array $participants): Definition
    {
        $unitName = '';
        $queuesOfOtherParticipants = [];
        $commands = [];
        $subscriptions = [];
        $handlers = [];
        $handlersOfCommandsAndSubscriptions = [];
        $queues = [];
        $handlersAUnitReturnsTo = [];
        $commandsUnitsSend = [];
        foreach ($participants as $participant) {
            $unitName = $participant->unitName;
            $queuesOfOtherParticipants = [...$queuesOfOtherParticipants, ...$participant->queuesOfOtherParticipants];
            $handlersAUnitReturnsTo = [...$handlersAUnitReturnsTo, ...$participant->handlersAUnitReturnsTo];
            $commandsUnitsSend = [...$commandsUnitsSend, ...$participant->commandsUnitsSend];
            foreach ($participant->handlersOfOtherParticipants as $handler => $owner) {
                $handlers[$handler] = ['owner' => $owner['owner'], 'queue' => $owner['queue']];
                $queues[$owner['queue']] ??= ['owner' => $owner['owner'], 'transport' => str_replace('-', '_', $owner['transport']), 'handlers' => []];
                $queues[$owner['queue']]['handlers'][] = $handler;
            }
            foreach ($participant->commandsOfOtherParticipants as $routingKey => $handler) {
                $handlersOfCommandsAndSubscriptions[$handler] = true;
                $commands[$routingKey] = [...$handlers[$handler], 'handler' => $handler];
            }
            foreach ($participant->unitSubscriptions as $subscription) {
                $handlersOfCommandsAndSubscriptions[$subscription['handler']] = true;
                $subscriptions[] = [...$subscription, ...$handlers[$subscription['handler']]];
            }
        }

        return new Definition(self::class, [$unitName, array_values(array_diff($queuesOfOtherParticipants, array_keys($queues))), $commands, $subscriptions, $handlers, array_diff_key($handlers, $handlersOfCommandsAndSubscriptions), $queues, $handlersAUnitReturnsTo, $commandsUnitsSend]);
    }

    public function isAUnit(): bool
    {
        return $this->unitName !== '';
    }

    /**
     * @return list<array{pattern: string, handler: string, owner: string, queue: string}>
     */
    public function subscriptionsMatching(string $eventName): array
    {
        return array_values(array_filter(
            $this->subscriptionsOfUnits,
            static fn (array $subscription): bool => ComposableRegistration::patternMatches($subscription['pattern'], $eventName),
        ));
    }
}
