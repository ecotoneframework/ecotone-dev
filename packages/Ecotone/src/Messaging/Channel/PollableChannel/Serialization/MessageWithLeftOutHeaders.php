<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\PollableChannel\Serialization;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;

/**
 * licence Apache-2.0
 */
final class MessageWithLeftOutHeaders implements Message
{
    private const LEFT_OUT_HEADERS = 'leftOutHeaders';

    /**
     * @param array<string, mixed> $leftOutHeaders
     */
    private function __construct(private readonly Message $sentMessage, private readonly array $leftOutHeaders)
    {
    }

    /**
     * @param array<string, mixed> $leftOutHeaders
     */
    public static function keepingBeside(Message $sentMessage, array $leftOutHeaders): Message
    {
        $sentMessage = self::withoutLeftOutHeaders($sentMessage);

        return $leftOutHeaders === [] ? $sentMessage : new self($sentMessage, $leftOutHeaders);
    }

    /**
     * @return array<string, mixed>
     */
    public static function leftOutHeadersOf(Message $message): array
    {
        return $message instanceof self ? $message->leftOutHeaders : [];
    }

    /**
     * @return array<string, mixed>
     */
    public static function everyHeaderOf(Message $message): array
    {
        return array_replace(self::leftOutHeadersOf($message), $message->getHeaders()->headers());
    }

    /**
     * @param array{payload: mixed, headers: array<string, mixed>, leftOutHeaders?: array<string, mixed>} $entry
     * @return array<string, mixed>
     */
    public static function everyHeaderOfBatchEntry(array $entry): array
    {
        return array_replace($entry[self::LEFT_OUT_HEADERS] ?? [], $entry['headers']);
    }

    /**
     * @param array<string, mixed> $headers
     */
    public static function movingBeside(Message $message, array $headers, MessageBuilder $messageBuilder): Message
    {
        return self::keepingBeside(
            $messageBuilder->fromMessage(self::withoutLeftOutHeaders($message))->removeHeaders(array_keys($headers))->build(),
            array_replace(self::leftOutHeadersOf($message), $headers),
        );
    }

    /**
     * @param array{payload: mixed, headers: array<string, mixed>, leftOutHeaders?: array<string, mixed>} $entry
     * @param array<string, mixed> $headers
     * @return array{payload: mixed, headers: array<string, mixed>, leftOutHeaders?: array<string, mixed>}
     */
    public static function movingBesideOfBatchEntry(array $entry, array $headers): array
    {
        return $headers === [] ? $entry : [
            ...$entry,
            'headers' => array_diff_key($entry['headers'], $headers),
            self::LEFT_OUT_HEADERS => array_replace($entry[self::LEFT_OUT_HEADERS] ?? [], $headers),
        ];
    }

    public static function withoutLeftOutHeaders(Message $message): Message
    {
        return $message instanceof self ? $message->sentMessage : $message;
    }

    public static function withLeftOutHeadersLaidBack(Message $message, MessageBuilder $messageBuilder): Message
    {
        return $message instanceof self
            ? $messageBuilder->fromMessage($message->sentMessage)->setMultipleHeaders($message->leftOutHeaders)->build()
            : $message;
    }

    public static function keepingBesideHeadersTheInterceptorDidNotChange(Message $beforeInterceptor, Message $afterInterceptor): Message
    {
        if (! $beforeInterceptor instanceof self || $afterInterceptor instanceof self) {
            return $afterInterceptor;
        }

        $headersBefore = $beforeInterceptor->getHeaders()->headers();
        $headersAfter = $afterInterceptor->getHeaders()->headers();

        return self::keepingBeside($afterInterceptor, array_filter(
            $beforeInterceptor->leftOutHeaders,
            static fn (string $name): bool => array_key_exists($name, $headersBefore) === array_key_exists($name, $headersAfter)
                && ($headersBefore[$name] ?? null) === ($headersAfter[$name] ?? null),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * @return array{payload: mixed, headers: array<string, mixed>, leftOutHeaders?: array<string, mixed>}
     */
    public static function toBatchEntry(Message $message): array
    {
        $entry = ['payload' => $message->getPayload(), 'headers' => $message->getHeaders()->headers()];

        return $message instanceof self ? [...$entry, self::LEFT_OUT_HEADERS => $message->leftOutHeaders] : $entry;
    }

    /**
     * @param array{payload: mixed, headers: array<string, mixed>, leftOutHeaders?: array<string, mixed>} $entry
     */
    public static function fromBatchEntry(array $entry, MessageBuilder $messageBuilder): Message
    {
        return self::keepingBeside(
            $messageBuilder->withPayload($entry['payload'])->setMultipleHeaders($entry['headers'])->build(),
            $entry[self::LEFT_OUT_HEADERS] ?? [],
        );
    }

    public function getHeaders(): MessageHeaders
    {
        return $this->sentMessage->getHeaders();
    }

    public function getPayload(): mixed
    {
        return $this->sentMessage->getPayload();
    }

    public function __toString(): string
    {
        return (string) $this->sentMessage;
    }
}
