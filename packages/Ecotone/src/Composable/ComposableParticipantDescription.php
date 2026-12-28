<?php

declare(strict_types=1);

namespace Ecotone\Composable;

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
final class ComposableParticipantDescription
{
    /**
     * @param list<string> $queuesOfOtherParticipants
     * @param array<string, array{owner: string, queue: string, transport: string}> $handlersOfOtherParticipants
     * @param array<string, string> $commandsOfOtherParticipants
     * @param list<array{pattern: string, handler: string}> $unitSubscriptions
     * @param array<string, string> $handlersAUnitReturnsTo
     * @param array<string, string> $commandsUnitsSend
     */
    public function __construct(
        public readonly string $unitName,
        public readonly array $queuesOfOtherParticipants,
        public readonly array $handlersOfOtherParticipants,
        public readonly array $commandsOfOtherParticipants,
        public readonly array $unitSubscriptions,
        public readonly array $handlersAUnitReturnsTo,
        public readonly array $commandsUnitsSend,
    ) {
    }
}
