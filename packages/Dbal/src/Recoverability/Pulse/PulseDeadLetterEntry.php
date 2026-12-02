<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Recoverability\Pulse;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Tracing\SpanContext;
use Ecotone\Modelling\Config\MessageBusChannel;
use Ecotone\Tracing\TracingId;
use Stringable;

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
 *
 * @internal
 */
final class PulseDeadLetterEntry
{
    private const TRUNCATION_LIMIT_IN_BYTES = 4096;
    private const HEADER_TRUNCATION_LIMIT_IN_BYTES = 1024;
    private const BUILT_IN_TYPES = ['array', 'string', 'int', 'float', 'bool', 'null', 'mixed', 'object', 'iterable', 'callable'];
    private const TRUNCATION_MARKER = "\n... [truncated]";

    private function __construct(private Message $message)
    {
    }

    public static function from(Message $message): self
    {
        return new self($message);
    }

    public function messageId(): string
    {
        return (string) $this->message->getHeaders()->getMessageId();
    }

    public function messageName(): string
    {
        $headers = $this->message->getHeaders();
        if ($headers->containsKey(DistributedBusHeader::DISTRIBUTED_ROUTING_KEY)) {
            return (string) $headers->get(DistributedBusHeader::DISTRIBUTED_ROUTING_KEY);
        }

        if ($headers->containsKey(MessageBusChannel::ROUTING_KEY_HEADER)) {
            return (string) $headers->get(MessageBusChannel::ROUTING_KEY_HEADER);
        }

        $typeId = $this->header(MessageHeaders::TYPE_ID) ?? '';

        return preg_match('/^[A-Za-z_\\\\][\w\\\\.:-]*$/', $typeId) === 1 && ! in_array($typeId, self::BUILT_IN_TYPES, true) ? $typeId : '';
    }

    public function exceptionClass(): string
    {
        return $this->header(ErrorContext::EXCEPTION_CLASS) ?? '';
    }

    public function exceptionFile(): string
    {
        return $this->header(ErrorContext::EXCEPTION_FILE) ?? '';
    }

    public function exceptionLine(): int
    {
        return (int) $this->header(ErrorContext::EXCEPTION_LINE);
    }

    public function exceptionMessage(): string
    {
        return $this->header(ErrorContext::EXCEPTION_MESSAGE) ?? '';
    }

    public function failureId(): string
    {
        return substr(sha1(implode("\0", [$this->messageName(), $this->exceptionClass(), $this->exceptionFile(), $this->exceptionLine()])), 0, 12);
    }

    public function failedAt(): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . (int) $this->message->getHeaders()->get(MessageHeaders::TIMESTAMP)))->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @return array{trackingName: string, partitionKey: string, position: int}|null
     */
    public function heldPartition(): ?array
    {
        $partitionKey = $this->header(MessageHeaders::DEAD_LETTER_PARTITION_KEY);
        if ($partitionKey === null) {
            return null;
        }

        return [
            'trackingName' => $this->header(MessageHeaders::DEAD_LETTER_PARTITION_TRACKING_NAME) ?? '',
            'partitionKey' => $partitionKey,
            'position' => (int) $this->header(MessageHeaders::DEAD_LETTER_PARTITION_POSITION),
        ];
    }

    /**
     * @return array{messageId: string, failureId: string, messageName: string, failedAt: string, exceptionClass: string, exceptionFile: string, exceptionLine: int, exceptionMessage: string, stackTrace: string, payload: string, contentType: string|null, channel: string|null, traceId: string|null, headers: array<string, string>, routingSlip: array{done: list<string>, stoppedAt: string, remaining: list<string>}|null}
     */
    public function toArray(): array
    {
        return [
            'messageId' => $this->messageId(),
            'failureId' => $this->failureId(),
            'messageName' => $this->messageName(),
            'failedAt' => $this->failedAt()->format(DateTimeInterface::ATOM),
            'exceptionClass' => $this->exceptionClass(),
            'exceptionFile' => $this->exceptionFile(),
            'exceptionLine' => $this->exceptionLine(),
            'exceptionMessage' => $this->exceptionMessage(),
            'stackTrace' => self::truncated($this->header(ErrorContext::EXCEPTION_STACKTRACE) ?? ''),
            'payload' => self::truncated($this->payloadAsText()),
            'contentType' => $this->header(MessageHeaders::CONTENT_TYPE),
            'channel' => $this->header(MessageHeaders::POLLED_CHANNEL_NAME) ?? $this->header(MessageHeaders::INBOUND_REQUEST_CHANNEL),
            'traceId' => $this->traceId(),
            'headers' => $this->headersWithoutStackTrace(),
            'routingSlip' => $this->routingSlip(),
        ];
    }

    /**
     * @return array{done: list<string>, stoppedAt: string, remaining: list<string>}|null
     */
    private function routingSlip(): ?array
    {
        $steps = array_values(array_filter(explode(',', $this->header(MessageHeaders::ORCHESTRATOR_SLIP_STEPS) ?? '')));
        $stillToRun = count(array_filter(explode(',', $this->header(MessageHeaders::ROUTING_SLIP) ?? '')));
        if ($steps === [] || $stillToRun === 0 || $stillToRun > count($steps)) {
            return null;
        }
        $stoppedAt = count($steps) - $stillToRun;

        return ['done' => array_slice($steps, 0, $stoppedAt), 'stoppedAt' => $steps[$stoppedAt], 'remaining' => array_slice($steps, $stoppedAt + 1)];
    }

    /**
     * @return array<string, string>
     */
    private function headersWithoutStackTrace(): array
    {
        $headers = [];
        foreach ($this->message->getHeaders()->headers() as $name => $value) {
            if ($name === ErrorContext::EXCEPTION_STACKTRACE) {
                continue;
            }
            $headers[(string) $name] = self::truncated(self::headerAsText($value), self::HEADER_TRUNCATION_LIMIT_IN_BYTES);
        }

        return $headers;
    }

    private static function headerAsText(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value) || $value === null) {
            return (string) $value;
        }
        if ($value instanceof Stringable) {
            return (string) $value;
        }

        $encoded = json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $encoded === false ? get_debug_type($value) : $encoded;
    }

    private function traceId(): ?string
    {
        $traceparent = SpanContext::fromTraceparent($this->header(MessageHeaders::TRACEPARENT));
        if ($traceparent !== null) {
            return $traceparent->traceId;
        }

        $tracingId = $this->header(MessageHeaders::TRACING_ID);

        return $tracingId === null ? null : TracingId::normalizedOrNull($tracingId);
    }

    private function header(string $name): ?string
    {
        return $this->message->getHeaders()->containsKey($name) ? (string) $this->message->getHeaders()->get($name) : null;
    }

    private function payloadAsText(): string
    {
        $payload = $this->message->getPayload();

        if (is_string($payload)) {
            return $payload;
        }

        $encoded = json_encode($payload, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? get_debug_type($payload) : $encoded;
    }

    private static function truncated(string $text, int $limitInBytes = self::TRUNCATION_LIMIT_IN_BYTES): string
    {
        $text = mb_scrub($text, 'UTF-8');
        if (strlen($text) <= $limitInBytes) {
            return $text;
        }

        return mb_strcut($text, 0, $limitInBytes - strlen(self::TRUNCATION_MARKER), 'UTF-8') . self::TRUNCATION_MARKER;
    }
}
