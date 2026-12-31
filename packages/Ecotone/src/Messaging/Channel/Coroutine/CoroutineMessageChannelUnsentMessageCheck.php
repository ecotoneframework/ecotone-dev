<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\Coroutine;

use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Endpoint\PollingConsumer\AsyncHandlerAnnotationRegistry;
use Ecotone\Messaging\Execution\ExecutionScope;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundMethodInvocation;
use Ecotone\Modelling\MessageHandling\MetadataPropagator\MessageHeadersPropagatorInterceptor;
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
final class CoroutineMessageChannelUnsentMessageCheck
{
    public function __construct(private CoroutineMessageChannelUnsentMessages $unsentMessages, private MessageHeadersPropagatorInterceptor $headersPropagator, private AsyncHandlerAnnotationRegistry $asynchronousHandlers)
    {
    }

    public function askInterceptors(MethodInvocation $invocation, Message $message): mixed
    {
        if (! $this->unsentMessages->isMarked($message)) {
            return $invocation->proceed();
        }

        try {
            $this->unsentMessages->refuseUnknownChannels($message);
            $fromPosition = $this->positionOfTheFirstChannelToAsk($message);
            $passed = $fromPosition === null
                ? $message
                : $this->headersPropagator->storeHeaders(fn (): ?Message => $this->unsentMessages->passedByInterceptors($message, $fromPosition), $message);
        } catch (Throwable $failure) {
            return $this->proceedRefused(invocation: $invocation, message: $message, failure: $failure);
        }

        /** @var AroundMethodInvocation $invocation */
        return $passed === null ? null : $invocation->proceedWith($passed);
    }

    public function failRefused(Message $message): void
    {
        $failure = $this->refusals()->failuresByMessageId[$message->getHeaders()->getMessageId()] ?? null;
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function proceedRefused(MethodInvocation $invocation, Message $message, Throwable $failure): mixed
    {
        $refusals = $this->refusals();
        $messageId = $message->getHeaders()->getMessageId();
        $refusals->failuresByMessageId[$messageId] = $failure;
        try {
            return $invocation->proceed();
        } finally {
            unset($refusals->failuresByMessageId[$messageId]);
        }
    }

    private function positionOfTheFirstChannelToAsk(Message $message): ?int
    {
        $handler = $message->getHeaders()->resolveRoutingSlip()[0] ?? '';
        foreach ($this->unsentMessages->channelsThatRefused($message) as $position => $channelName) {
            if ($this->asynchronousHandlers->isConsumedFrom($handler, $channelName)) {
                return $position;
            }
        }
        $polledChannelName = $message->getHeaders()->containsKey(MessageHeaders::POLLED_CHANNEL_NAME) ? $message->getHeaders()->get(MessageHeaders::POLLED_CHANNEL_NAME) : '';

        return $this->asynchronousHandlers->isConsumedFrom($handler, $polledChannelName) ? null : 0;
    }

    private function refusals(): CoroutineMessageChannelRefusals
    {
        return ExecutionScope::stateOf($this, static fn () => new CoroutineMessageChannelRefusals());
    }
}
