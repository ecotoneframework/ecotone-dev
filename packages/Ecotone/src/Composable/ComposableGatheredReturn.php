<?php

declare(strict_types=1);

namespace Ecotone\Composable;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Messaging\Channel\AbstractChannelInterceptor;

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
final class ComposableGatheredReturn extends AbstractChannelInterceptor
{
    public const WAY_BACK_HEADER = 'ecotone_composable_gathering_way_back';

    /**
     * @param array<string, true> $queuesOfOtherParticipants
     */
    public function __construct(
        private array $queuesOfOtherParticipants,
        private MessageBuilder $messageBuilder,
    ) {
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        $builder = $this->messageBuilder->fromMessage($message)->removeHeader(self::WAY_BACK_HEADER);
        $routingSlip = $builder->getRoutingSlip();
        foreach ($routingSlip as $position => $word) {
            if (isset($this->queuesOfOtherParticipants[$word])) {
                return $builder
                    ->setRoutingSlip(array_slice($routingSlip, 0, $position))
                    ->setHeader(self::WAY_BACK_HEADER, implode(',', array_slice($routingSlip, $position)))
                    ->build();
            }
        }

        return $builder->build();
    }

    public function continueOnTheWayBack(Message $gathered): Message
    {
        if (! $gathered->getHeaders()->containsKey(self::WAY_BACK_HEADER)) {
            return $gathered;
        }

        return $this->messageBuilder->fromMessage($gathered)
            ->setRoutingSlip(explode(',', $gathered->getHeaders()->get(self::WAY_BACK_HEADER)))
            ->removeHeader(self::WAY_BACK_HEADER)
            ->build();
    }
}
