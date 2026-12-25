<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Pulse\DelayedMessages;

use DateTimeInterface;
use Ecotone\Api\Attribute\Priority;
use Ecotone\Api\Dbal\ErrorCode\DbalPulseErrorCode;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\DatePoint;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Modelling\Config\MessageBusChannel;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseRequest;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseSnapshot;
use JsonException;
use stdClass;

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
final class PulseDelayedMessages
{
    public const ROUTING_KEY = 'ecotone.pulse.channels.delayed';
    public const MAX_PER_PAGE = 25;
    public const MAX_SEARCH_LENGTH = 200;
    private const EXAMPLE = '{"channel": "orders", "search": "order-123", "page": 1, "perPage": 25}';
    private const BUILT_IN_TYPES = ['string', 'array', 'int', 'integer', 'float', 'double', 'bool', 'boolean', 'null', 'mixed', 'object', 'iterable'];
    private const TRUNCATION_LIMIT_IN_BYTES = 4096;
    private const TRUNCATION_MARKER = "\n... [truncated]";

    /**
     * @param array<string, DbalDelayedMessages> $delayedMessagesByChannel
     */
    public function __construct(private array $delayedMessagesByChannel, private string $serviceName)
    {
    }

    /**
     * @param array<string, mixed> $headers
     */
    public function list(string $payload, ?string $sourceService, array $headers, ?string $queryId, PulseSnapshot $snapshot): string
    {
        $snapshot->authorizeRequestFrom($sourceService);
        $tenant = $snapshot->tenantOfScopedRequest($headers);
        $queryId = $this->queryIdOf($queryId);
        $query = $this->objectOf($payload);
        $channel = $this->channelOf($query);
        $search = $this->searchOf($query);
        $page = $this->pageOf($query);
        $perPage = $this->perPageOf($query);

        $delayed = $this->delayedMessagesByChannel[$channel]->pageOf(queue: $channel, search: $search, page: $page, perPage: $perPage);

        return json_encode([
            'queryId' => $queryId,
            ...($tenant === null ? [] : ['tenant' => $tenant]),
            'channel' => $channel,
            'search' => $search,
            'page' => $page,
            'perPage' => $perPage,
            'total' => $delayed['total'],
            'messages' => array_map(self::messageOf(...), $delayed['rows']),
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    private function queryIdOf(?string $queryId): string
    {
        if ($queryId === null || $queryId === '') {
            throw InvalidArgumentException::create("Service {$this->serviceName} was asked by Pulse for delayed messages without the query id in header `" . PulseRequest::QUERY_ID_HEADER . "`, so Pulse could not match the result to its question. Send the request with metadata: ['" . PulseRequest::QUERY_ID_HEADER . "' => '<unique id>'] on DistributedBus::sendMessage().", DbalPulseErrorCode::DelayedMessagesQueryIdMissing);
        }

        return $queryId;
    }

    private function objectOf(string $payload): stdClass
    {
        try {
            $query = json_decode($payload, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $query = null;
        }
        if (! $query instanceof stdClass) {
            throw InvalidArgumentException::create('A Pulse delayed messages query payload must be a JSON object such as ' . self::EXAMPLE . ", but `{$payload}` was sent.", DbalPulseErrorCode::DelayedMessagesPayloadNotJsonObject);
        }

        return $query;
    }

    private function channelOf(stdClass $query): string
    {
        $channel = $query->channel ?? null;
        if (! is_string($channel) || $channel === '') {
            throw InvalidArgumentException::create('A Pulse delayed messages query needs a `channel`, but the payload had none. Send ' . self::EXAMPLE . ', taking the channel from `channels` of the Pulse snapshot.', DbalPulseErrorCode::DelayedMessagesChannelMissing);
        }
        if (! isset($this->delayedMessagesByChannel[$channel])) {
            $dbalChannels = $this->delayedMessagesByChannel === [] ? 'It has no DBAL channel.' : 'Ask for one of its DBAL channels: ' . implode(', ', array_keys($this->delayedMessagesByChannel)) . '.';
            throw InvalidArgumentException::create("Service {$this->serviceName} was asked by Pulse for the delayed messages of channel `{$channel}`, but it has no DBAL message channel of that name. {$dbalChannels} A new one is registered with DbalBackedMessageChannelBuilder::create('{$channel}') in a #[ServiceContext].", DbalPulseErrorCode::DelayedMessagesChannelNotDbal);
        }

        return $channel;
    }

    private function searchOf(stdClass $query): ?string
    {
        $search = $query->search ?? null;
        if ($search !== null && (! is_string($search) || mb_strlen($search) > self::MAX_SEARCH_LENGTH)) {
            throw InvalidArgumentException::create('The `search` of a Pulse delayed messages query is `' . self::truncated(self::printable($search)) . '`, but it must be text of at most ' . self::MAX_SEARCH_LENGTH . ' characters. Send ' . self::EXAMPLE . ', or leave `search` out to list every delayed message.', DbalPulseErrorCode::DelayedMessagesSearchInvalid);
        }

        return $search === null || trim($search) === '' ? null : trim($search);
    }

    private function pageOf(stdClass $query): int
    {
        $page = $query->page ?? 1;
        if (! is_int($page) || $page < 1) {
            throw InvalidArgumentException::create('The `page` of a Pulse delayed messages query is `' . self::printable($page) . '`, but pages start at 1. Send ' . self::EXAMPLE . '.', DbalPulseErrorCode::DelayedMessagesPageInvalid);
        }

        return $page;
    }

    private function perPageOf(stdClass $query): int
    {
        $perPage = $query->perPage ?? self::MAX_PER_PAGE;
        if (! is_int($perPage) || $perPage < 1 || $perPage > self::MAX_PER_PAGE) {
            throw InvalidArgumentException::create('The `perPage` of a Pulse delayed messages query is `' . self::printable($perPage) . '`, but it must be a number from 1 to ' . self::MAX_PER_PAGE . '. Send a smaller `perPage`, or ask for the next `page`.', DbalPulseErrorCode::DelayedMessagesPerPageInvalid);
        }

        return $perPage;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function messageOf(array $row): array
    {
        $headers = [...self::decoded($row['headers']), ...self::decoded($row['properties'])];

        return [
            'id' => (string) $row['id'],
            'messageId' => is_string($headers[MessageHeaders::MESSAGE_ID] ?? null) ? $headers[MessageHeaders::MESSAGE_ID] : null,
            'messageName' => self::messageNameOf($headers),
            'delayedUntil' => self::timeOf((int) $row['delayed_until'] * 1_000_000),
            'publishedAt' => self::timeOf((int) $row['published_at'] * 100),
            'expiresAt' => $row['time_to_live'] === null ? null : self::timeOf((int) $row['time_to_live'] * 1_000_000),
            'priority' => $row['priority'] === null ? null : Priority::DEFAULT_PRIORITY - (int) $row['priority'],
            'headers' => (object) self::boundedValues($headers),
            'payload' => self::truncated((string) $row['body']),
        ];
    }

    /**
     * @param array<string, mixed> $headers
     */
    private static function messageNameOf(array $headers): string
    {
        foreach ([DistributedBusHeader::DISTRIBUTED_ROUTING_KEY, MessageBusChannel::ROUTING_KEY_HEADER] as $header) {
            if (is_string($headers[$header] ?? null) && $headers[$header] !== '') {
                return $headers[$header];
            }
        }
        $typeId = $headers[MessageHeaders::TYPE_ID] ?? null;
        if (is_string($typeId) && preg_match('/^[A-Za-z_\\\\][\w\\\\.:-]*$/', $typeId) === 1 && ! in_array($typeId, self::BUILT_IN_TYPES, true)) {
            return $typeId;
        }

        return '';
    }

    /**
     * @return array<string, mixed>
     */
    private static function decoded(mixed $json): array
    {
        $decoded = is_string($json) && $json !== '' ? json_decode($json, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private static function timeOf(int $unixTimeInMicroseconds): string
    {
        return (new DatePoint('@0'))->setUnixTime(Duration::microseconds($unixTimeInMicroseconds))->format(DateTimeInterface::ATOM);
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function boundedValues(array $values): array
    {
        return array_map(static fn (mixed $value): mixed => is_string($value) ? self::truncated($value) : (is_array($value) ? self::boundedValues($value) : $value), $values);
    }

    private static function truncated(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        if (strlen($text) <= self::TRUNCATION_LIMIT_IN_BYTES) {
            return $text;
        }

        return mb_strcut($text, 0, self::TRUNCATION_LIMIT_IN_BYTES - strlen(self::TRUNCATION_MARKER), 'UTF-8') . self::TRUNCATION_MARKER;
    }

    private static function printable(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR);
    }
}
