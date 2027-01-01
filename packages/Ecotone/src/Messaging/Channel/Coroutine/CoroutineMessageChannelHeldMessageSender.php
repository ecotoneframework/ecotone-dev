<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\Coroutine;

use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Channel\SendingInterceptorAdapter;
use Ecotone\Messaging\Endpoint\PollingConsumer\AsyncEndpointAnnotationContext;
use Ecotone\Messaging\Endpoint\PollingConsumer\AsyncHandlerAnnotationRegistry;
use Ecotone\Messaging\Execution\ExecutionScope;
use Ecotone\Messaging\Handler\Gateway\ErrorChannelService;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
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
final class CoroutineMessageChannelHeldMessageSender
{
    /**
     * @param array<string, string> $errorChannelNames
     * @param list<string> $channelsThatAreTheirOwnErrorChannel
     */
    public function __construct(
        private ConfiguredMessagingSystem $messagingSystem,
        private ErrorChannelService $errorChannelService,
        private LoggingGateway $logger,
        private CoroutineMessageChannelUnsentMessages $unsentMessages,
        private AsyncHandlerAnnotationRegistry $asynchronousHandlers,
        private AsyncEndpointAnnotationContext $asynchronousExecution,
        private array $errorChannelNames,
        private array $channelsThatAreTheirOwnErrorChannel,
    ) {
    }

    public function send(string $channelName, Message $message): void
    {
        /** @var SendingInterceptorAdapter $channel */
        $channel = $this->messagingSystem->getMessageChannelByName($channelName);
        $target = new CoroutineMessageChannelTarget($channelName, $channel->getInternalMessageChannel()->send(...));
        try {
            $channel->sendBehind(
                channelInterceptorClass: CoroutineMessageChannelHoldingInterceptor::class,
                message: $message,
                target: $target,
            );
        } catch (Throwable $failure) {
            $target->tookTheMessage()
                ? $this->logHandledAnyway(channelName: $channelName, message: $message, failure: $failure)
                : $this->keepFailed(channelName: $channelName, message: $this->unsentMessages->marked($channelName, $message), failure: $failure);
        }
    }

    private function keepFailed(string $channelName, Message $message, Throwable $failure): void
    {
        $errorChannelName = $this->errorChannelNames[$channelName] ?? null;
        $handover = $this->handover();
        if ($errorChannelName === null || $handover->active) {
            $this->logLost(channelName: $channelName, message: $message, failure: $failure, notKeptBecause: $this->reasonOfNoHandover($channelName, $errorChannelName));
            return;
        }

        $handover->active = true;
        try {
            $this->asynchronousExecution->executeWith(
                annotations: $message->getHeaders()->containsKey(MessageHeaders::ROUTING_SLIP) ? $this->asynchronousHandlers->getAnnotationsForChannel($message->getHeaders()->resolveRoutingSlip()[0]) : [],
                execute: fn () => $this->errorChannelService->forward(
                    requestMessage: $message,
                    cause: $failure,
                    errorChannel: $this->messagingSystem->getMessageChannelByName($errorChannelName),
                    relatedPolledChannelName: $channelName,
                ),
            );
        } catch (Throwable $handoverFailure) {
            $this->logLost(
                channelName: $channelName,
                message: $message,
                failure: $failure,
                notKeptBecause: "Its error channel `{$errorChannelName}` failed with {$this->describe($handoverFailure)}. Repair that channel or its handler to keep such messages.",
                context: ['error_channel' => $errorChannelName, ...$this->contextOf($handoverFailure, 'error_channel_exception')],
            );
        } finally {
            $handover->active = false;
        }
    }

    private function reasonOfNoHandover(string $channelName, ?string $errorChannelName): string
    {
        return match (true) {
            $errorChannelName !== null => "It was sent while another failed message was handled by error channel `{$errorChannelName}`, so it is not sent there again. Let the handler of `{$errorChannelName}` send to a channel that does not fail to keep such messages.",
            in_array(needle: $channelName, haystack: $this->channelsThatAreTheirOwnErrorChannel, strict: true) => "It was sent to the error channel itself, so it is not sent there again. Set another error channel for `{$channelName}` with PollableChannelConfiguration::createWithDefaults('{$channelName}')->withErrorChannel('failures') to keep such messages.",
            default => "No error channel is configured for a message the channel did not take. Set one for this channel with PollableChannelConfiguration::createWithDefaults('{$channelName}')->withErrorChannel('failures'), for every channel with GlobalPollableChannelConfiguration::createWithDefaults()->withErrorChannel('failures') or for the application with ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures'), and connect it to a dead letter to keep such messages. The error channel of PollingMetadata or #[ErrorChannel] is only for a failing handler and is not used here.",
        };
    }

    /**
     * @param array<string, scalar> $context
     */
    private function logLost(string $channelName, Message $message, Throwable $failure, string $notKeptBecause, array $context = []): void
    {
        $this->logger->error(
            message: "Coroutine message channel `{$channelName}` lost a message, because sending it after its sender had succeeded failed with {$this->describe($failure)}. The sender is not run again. {$notKeptBecause}",
            context: $message,
            additionalContext: ['channel' => $channelName, ...$this->contextOf($failure, 'exception'), ...$context],
        );
    }

    private function logHandledAnyway(string $channelName, Message $message, Throwable $failure): void
    {
        $this->logger->error(
            message: "Coroutine message channel `{$channelName}` took a message and handles it, but an interceptor of the channel failed after that with {$this->describe($failure)}. The message goes to no error channel and needs no replay. Repair the interceptor.",
            context: $message,
            additionalContext: ['channel' => $channelName, ...$this->contextOf($failure, 'exception')],
        );
    }

    private function describe(Throwable $failure): string
    {
        return $failure::class . " (code {$failure->getCode()}) in {$failure->getFile()}:{$failure->getLine()}";
    }

    /**
     * @return array<string, scalar>
     */
    private function contextOf(Throwable $failure, string $prefix): array
    {
        return ["{$prefix}_class" => $failure::class, "{$prefix}_code" => $failure->getCode(), "{$prefix}_file" => $failure->getFile(), "{$prefix}_line" => $failure->getLine()];
    }

    private function handover(): CoroutineMessageChannelHandover
    {
        return ExecutionScope::stateOf($this, static fn () => new CoroutineMessageChannelHandover());
    }
}
