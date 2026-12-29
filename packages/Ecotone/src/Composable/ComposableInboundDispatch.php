<?php

declare(strict_types=1);

namespace Ecotone\Composable;

use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Handler\ChannelResolver;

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
final class ComposableInboundDispatch
{
    /**
     * @param array<string, array<string, string>> $asynchronousHandlers
     */
    public function __construct(
        private string $participant,
        private array $asynchronousHandlers,
        private MessageBuilder $messageBuilder,
        private ChannelResolver $channelResolver,
    ) {
    }

    public function sendToTheChannelOfAnAsynchronousHandler(MethodInvocation $methodInvocation, Message $message): mixed
    {
        $headers = $message->getHeaders();
        $queue = $headers->containsKey(MessageHeaders::POLLED_CHANNEL_NAME) ? $headers->get(MessageHeaders::POLLED_CHANNEL_NAME) : '';
        $words = $headers->containsKey(MessageHeaders::ROUTING_SLIP) ? explode(',', (string) $headers->get(MessageHeaders::ROUTING_SLIP)) : [''];
        if (! isset($this->asynchronousHandlers[$queue][$words[0]]) || ComposableLocalDelivery::isDeliveredBy($this->participant, $message)) {
            return $methodInvocation->proceed();
        }

        $this->channelResolver->resolve($this->asynchronousHandlers[$queue][$words[0]])->send(
            $this->messageBuilder->fromMessage($message)
                ->removeHeader(MessageHeaders::DELIVERY_DELAY)
                ->setRoutingSlip(array_slice($words, 1))
                ->build()
        );

        return null;
    }
}
