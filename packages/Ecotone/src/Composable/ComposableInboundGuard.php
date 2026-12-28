<?php

declare(strict_types=1);

namespace Ecotone\Composable;

use Ecotone\Api\ErrorCode\ComposableErrorCode;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Endpoint\PollingConsumer\AsyncHandlerAnnotationRegistry;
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
final class ComposableInboundGuard
{
    /**
     * @param array<string, array<string, string>> $exportedHandlers
     * @param array<string, string> $privateHandlers
     * @param array<string, true> $queuesOfOtherParticipants
     * @param array<string, true> $handlersRunningInProcess
     */
    public function __construct(
        private string $participant,
        private array $exportedHandlers,
        private array $privateHandlers,
        private array $queuesOfOtherParticipants,
        private array $handlersRunningInProcess,
        private AsyncHandlerAnnotationRegistry $asynchronousHandlers,
        private MessageBuilder $messageBuilder,
        private ChannelResolver $channelResolver,
    ) {
    }

    public function dispatchToTheHandlerNamedFirst(MethodInvocation $methodInvocation, Message $message): mixed
    {
        $queue = $this->queueWithExportedHandlers($message);
        $routingSlip = $message->getHeaders()->containsKey(MessageHeaders::ROUTING_SLIP) ? $message->getHeaders()->get(MessageHeaders::ROUTING_SLIP) : null;
        $words = is_string($routingSlip) ? explode(',', $routingSlip) : [''];
        if ($queue === null || $this->isDeliveredByThisParticipant($message)) {
            return $methodInvocation->proceed();
        }

        foreach ($words as $word) {
            if (! ComposableRegistration::isName($word)) {
                $this->reject(message: $message, queue: $queue, reason: 'malformed-slip', code: ComposableErrorCode::RoutingSlipNotAList, explanation: 'Its routingSlip header is ' . json_encode($routingSlip) . ', and a routing slip is one or more names separated by single commas, with no empty word and no whitespace. Fix the sender so the first word is the handler to run.');
            }
        }
        $lastWord = $words[array_key_last($words)];
        if (isset($this->queuesOfOtherParticipants[$lastWord]) || isset($this->exportedHandlers[$lastWord])) {
            $this->reject(message: $message, queue: $queue, reason: 'malformed-slip', code: ComposableErrorCode::RoutingSlipEndsWithQueue, explanation: "Its routing slip `{$routingSlip}` ends with the queue `{$lastWord}`, and a queue is always followed by the handler to run there. Fix the sender so a handler follows `{$lastWord}`.");
        }
        if (! isset($this->exportedHandlers[$queue][$words[0]])) {
            $this->reject(message: $message, queue: $queue, reason: 'handler-not-exported', code: ComposableErrorCode::FirstHandlerNotExported, explanation: "Its routing slip `{$routingSlip}` starts with `{$words[0]}`, which is no handler reachable through `{$queue}`, so nothing was invoked. A handler is reached through the queue channel named in its #[Asynchronous]: send the message to that queue, or make the handler of `{$words[0]}` asynchronous on `{$queue}`, and when it belongs to a composable unit print its configuration again with ecotone:composable:config and pass it to the application." . $this->whyItMayHaveBeenWaiting($words[0], $queue));
        }
        foreach ($words as $word) {
            if (isset($this->privateHandlers[$word])) {
                $this->reject(message: $message, queue: $queue, reason: 'handler-not-exported', code: ComposableErrorCode::LaterHandlerNotExported, explanation: "Its routing slip `{$routingSlip}` names `{$word}`, the handler {$this->privateHandlers[$word]}, which runs in process only and is never invoked for a message from outside, so nothing was invoked. Make it #[Asynchronous] on a queue channel to reach it through that queue, or, when it is a command handler, name its queue channel with ExposedCommandHandler, or remove the word from the sender's routing slip.");
            }
        }
        $handlersOfThisApplication = array_merge(...array_values($this->exportedHandlers));
        for ($position = 1; $position < count($words); $position++) {
            $word = $words[$position];
            if (isset($this->queuesOfOtherParticipants[$word])) {
                break;
            }
            if (! isset($this->exportedHandlers[$word]) && ! isset($handlersOfThisApplication[$word])) {
                $this->reject(message: $message, queue: $queue, reason: 'unknown-word', code: ComposableErrorCode::RoutingSlipNamesUnknownWord, explanation: "Its routing slip `{$routingSlip}` names `{$word}`, which is neither a handler of {$this->participant} nor a queue it has a message channel for, so the message would stop half way and nothing was invoked. When `{$word}` is the queue of another participant of the service, register a message channel for it here, for example AmqpBackedMessageChannelBuilder::create('{$word}'), or SimpleMessageChannelBuilder::createQueueChannel('{$word}') shared between the applications of a test. Otherwise fix the routing slip the application writes.");
            }
        }

        if (isset($this->handlersRunningInProcess[$words[0]])) {
            return $methodInvocation->proceed();
        }

        $this->channelResolver->resolve($this->exportedHandlers[$queue][$words[0]])->send(
            $this->messageBuilder->fromMessage($message)
                ->removeHeader(MessageHeaders::DELIVERY_DELAY)
                ->setRoutingSlip(array_slice($words, 1))
                ->build()
        );

        return null;
    }

    private function isDeliveredByThisParticipant(Message $message): bool
    {
        return $message->getHeaders()->containsKey(ComposableLocalDelivery::LOCAL_HEADER) && $message->getHeaders()->get(ComposableLocalDelivery::LOCAL_HEADER) === $this->participant;
    }

    private function whyItMayHaveBeenWaiting(string $word, string $queue): string
    {
        return $this->asynchronousHandlers->runsHandlerOf($word)
            ? " `{$word}` is the internal name of an asynchronous handler here, which messages carry that this application queued before it was a participant of a composed service. Put such a message back on `{$queue}` from the dead letter of this application and it is handled."
            : '';
    }

    private function queueWithExportedHandlers(Message $message): ?string
    {
        $headers = $message->getHeaders();
        $queue = $headers->containsKey(MessageHeaders::POLLED_CHANNEL_NAME) ? $headers->get(MessageHeaders::POLLED_CHANNEL_NAME) : null;

        return is_string($queue) && isset($this->exportedHandlers[$queue]) ? $queue : null;
    }

    private function reject(Message $message, string $queue, string $reason, ComposableErrorCode $code, string $explanation): never
    {
        throw ComposableRejection::createWithFailedMessage(message: ucfirst($this->participant) . " rejected a message received on `{$queue}`: {$reason}. {$explanation}", code: $code, failedMessage: $message);
    }
}
