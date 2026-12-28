<?php

declare(strict_types=1);

namespace Ecotone\Composable;

use Ecotone\Api\ErrorCode\ComposableErrorCode;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Handler\MessageProcessor;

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
final class ComposableOutboundProcessor implements MessageProcessor
{
    /**
     * @param array<string, string> $handlerQueues
     * @param array<string, true> $queues
     * @param array<string, string> $handlersOnNoSingleQueue
     */
    public function __construct(
        private string $handlerName,
        private string $owner,
        private array $handlerQueues,
        private array $queues,
        private array $handlersOnNoSingleQueue,
        private MessageBuilder $messageBuilder,
    ) {
    }

    public function process(Message $message): ?Message
    {
        $builder = $this->messageBuilder->fromMessage($message);
        $routingSlip = [$this->handlerName];
        $followsAQueue = false;
        foreach ($builder->getRoutingSlip() as $word) {
            if ($followsAQueue || isset($this->queues[$word])) {
                $routingSlip[] = $word;
                $followsAQueue = ! $followsAQueue;

                continue;
            }
            if (! isset($this->handlerQueues[$word])) {
                $reason = $this->handlersOnNoSingleQueue[$word] ?? "`{$word}` runs in process in this application and is reached through no queue. Make that handler asynchronous, for example #[Asynchronous('async')] on a queue channel of the transport the units are on, so the unit returns the result to its queue, or, when it is a command handler of the service application, name its queue channel with ExposedCommandHandler";

                throw ComposableRejection::createWithFailedMessage(message: "Message was not sent to handler `{$this->handlerName}` of {$this->owner}: after it the message has to visit `{$word}`, which it cannot be sent back to, because {$reason}, or end the flow in the unit and continue from an event or command this application handles.", code: ComposableErrorCode::MessageCannotReturnFromUnit, failedMessage: $message);
            }
            array_push($routingSlip, $this->handlerQueues[$word], $word);
        }

        return $builder->setRoutingSlip($routingSlip)->build();
    }
}
