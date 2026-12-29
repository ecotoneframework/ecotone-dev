<?php

declare(strict_types=1);

namespace Ecotone\Composable;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Handler\ChannelResolver;
use Ecotone\Messaging\Handler\MessageProcessor;
use Ecotone\Modelling\Config\MessageBusChannel;
use Symfony\Component\Uid\Uuid;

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
final class ComposableEventPublisher implements MessageProcessor
{
    public const CHANNEL = 'ecotone.composable.publish_event';

    /**
     * @param list<array{pattern: string, handler: string}> $subscriptions
     * @param array<class-string, string> $eventNames
     */
    public function __construct(
        private array $subscriptions,
        private array $eventNames,
        private ChannelResolver $channelResolver,
        private MessageBuilder $messageBuilder,
    ) {
    }

    public function process(Message $message): ?Message
    {
        $routingKey = $this->routingKeyOf($message);
        if ($routingKey === null) {
            return null;
        }

        $handlers = [];
        foreach ($this->subscriptions as $subscription) {
            if (ComposableRegistration::patternMatches($subscription['pattern'], $routingKey)) {
                $handlers[$subscription['handler']] = true;
            }
        }
        foreach (array_keys($handlers) as $handler) {
            $this->channelResolver->resolve($handler)->send(
                $this->messageBuilder->fromMessage($message)
                    ->setHeader(MessageHeaders::MESSAGE_ID, Uuid::v7()->toRfc4122())
                    ->removeHeader(MessageBusChannel::EVENT_CHANNEL_NAME_BY_NAME)
                    ->setRoutingSlip([])
                    ->build()
            );
        }

        return null;
    }

    private function routingKeyOf(Message $message): ?string
    {
        if ($message->getHeaders()->containsKey(MessageBusChannel::EVENT_CHANNEL_NAME_BY_NAME)) {
            return $message->getHeaders()->get(MessageBusChannel::EVENT_CHANNEL_NAME_BY_NAME);
        }

        return is_object($message->getPayload()) ? $this->eventNames[$message->getPayload()::class] ?? null : null;
    }
}
