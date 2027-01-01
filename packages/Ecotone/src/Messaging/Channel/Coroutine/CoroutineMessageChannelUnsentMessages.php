<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\Coroutine;

use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Channel\SendingInterceptorAdapter;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Handler\Recoverability\ReplayChannels;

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
final class CoroutineMessageChannelUnsentMessages
{
    private const ENCODED = ['%' => '%25', ',' => '%2C'];
    private const HEADERS_OF_THE_CONSUMER = [MessageHeaders::MESSAGE_ID, MessageHeaders::POLLED_CHANNEL_NAME, MessageHeaders::CONSUMER_POLLING_METADATA, MessageHeaders::CONSUMER_ACK_HEADER_LOCATION];

    /**
     * @param list<string> $channelNames
     */
    public function __construct(private ConfiguredMessagingSystem $messagingSystem, private MessageBuilder $messageBuilder, private array $channelNames)
    {
    }

    public function marked(string $channelName, Message $message): Message
    {
        return $this->markedWith([...$this->channelsThatRefused($message), $channelName], $message);
    }

    public function isMarked(Message $message): bool
    {
        return $message->getHeaders()->containsKey(ReplayChannels::NOT_SENT);
    }

    public function refuseItsReturnTo(string $channelName, Message $message): void
    {
        $headers = $message->getHeaders();
        if ($this->isMarked($message) && $headers->containsKey(ErrorContext::EXCEPTION_CLASS) && $headers->containsKey(MessageHeaders::POLLED_CHANNEL_NAME) && $headers->get(MessageHeaders::POLLED_CHANNEL_NAME) === $channelName) {
            $refusedBy = $this->channelsThatRefused($message);
            throw ConfigurationException::create('The interceptors of coroutine message ' . (count($refusedBy) === 1 ? 'channel' : 'channels') . ' `' . implode('`, `', $refusedBy) . "` refused a message. It failed again on coroutine message channel `{$channelName}` with {$headers->get(ErrorContext::EXCEPTION_CLASS)} (code {$headers->get(ErrorContext::EXCEPTION_CODE)}) and is not handled. The error channel of `{$channelName}` is `{$channelName}` itself, so the message is not sent there again. Set another error channel with PollingMetadata::create('{$channelName}')->withErrorChannelName('failures') and connect it to a dead letter to keep such messages.", MessagingErrorCode::CoroutineChannelIsItsOwnErrorChannel);
        }
    }

    public function passedByInterceptors(Message $message, int $fromPosition): ?Message
    {
        $refusedBy = $this->channelsThatRefused($message);
        $passed = $this->markedWith(array_slice(array: $refusedBy, offset: 0, length: $fromPosition), $message);
        foreach (array_slice($refusedBy, $fromPosition) as $channelName) {
            $passed = $passed === null ? null : $this->passedByInterceptorsOf($channelName, $passed);
        }

        return $passed === null ? null : $this->withHeadersOfTheConsumer(passed: $passed, received: $message);
    }

    /**
     * @return list<string>
     */
    public function channelsThatRefused(Message $message): array
    {
        $names = $this->isMarked($message) ? $message->getHeaders()->get(ReplayChannels::NOT_SENT) : null;

        return $names === null ? [] : array_map(static fn (string $name): string => strtr($name, array_flip(self::ENCODED)), explode(',', is_string($names) ? $names : ''));
    }

    /**
     * @param list<string> $channelNames
     */
    private function markedWith(array $channelNames, Message $message): Message
    {
        $builder = $this->messageBuilder->fromMessage($message);

        return $channelNames === []
            ? $builder->removeHeader(ReplayChannels::NOT_SENT)->build()
            : $builder->setHeader(ReplayChannels::NOT_SENT, implode(',', array_map(static fn (string $name): string => strtr($name, self::ENCODED), array_unique($channelNames))))->build();
    }

    private function withHeadersOfTheConsumer(Message $passed, Message $received): Message
    {
        $headers = $received->getHeaders();
        $namesOfTheConsumer = [...self::HEADERS_OF_THE_CONSUMER, $headers->containsKey(MessageHeaders::CONSUMER_ACK_HEADER_LOCATION) ? $headers->get(MessageHeaders::CONSUMER_ACK_HEADER_LOCATION) : ''];

        return $this->messageBuilder->fromMessage($passed)->setMultipleHeaders(array_intersect_key($headers->headers(), array_flip($namesOfTheConsumer)))->build();
    }

    public function refuseUnknownChannels(Message $message): void
    {
        foreach (array_diff($this->channelsThatRefused($message), $this->channelNames) as $channelName) {
            throw ConfigurationException::create("A message names `{$channelName}` in its header `" . ReplayChannels::NOT_SENT . "` as the coroutine message channel whose interceptors it still has to pass, but no coroutine message channel of that name is registered, so the message is not handled. Register CoroutineMessageChannelBuilder::create('{$channelName}') again, or send the message on without that check by naming a target channel at its replay from the dead letter: DeadLetterGateway::replay(\$messageId, targetChannel: '<channel>').", MessagingErrorCode::CoroutineChannelOfUnsentMessageUnknown);
        }
    }

    private function passedByInterceptorsOf(string $channelName, Message $message): ?Message
    {
        $passed = null;
        /** @var SendingInterceptorAdapter $channel */
        $channel = $this->messagingSystem->getMessageChannelByName($channelName);
        $channel->sendBehind(
            channelInterceptorClass: CoroutineMessageChannelHoldingInterceptor::class,
            message: $message,
            target: new CoroutineMessageChannelTarget($channelName, static function (Message $message) use (&$passed): void {
                $passed = $message;
            }),
        );

        return $passed;
    }
}
