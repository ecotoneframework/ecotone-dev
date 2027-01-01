<?php

declare(strict_types=1);

namespace Ecotone\Modelling\MessageHandling\Distribution;

use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Messaging\ErrorMessage;
use Ecotone\Api\Messaging\Message;

/**
 * licence Apache-2.0
 */
final class HeadersKeptInThisService
{
    /**
     * @param array<string, string|int> $keptHeaders
     * @return array<string, string>
     */
    public static function markFor(array $keptHeaders): array
    {
        return [DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE => json_encode((object) $keptHeaders, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    /**
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    public static function namedIn(array $headers): array
    {
        $mark = $headers[DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE] ?? null;
        $keptHeaders = is_string($mark) ? json_decode($mark, true) : null;

        return is_array($keptHeaders) ? $keptHeaders : [];
    }

    /**
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    public static function withTheirMarkIn(array $headers): array
    {
        return array_key_exists(DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE, $headers)
            ? array_replace(self::namedIn($headers), [DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE => $headers[DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE]])
            : [];
    }

    /**
     * @return list<string>
     */
    public static function namesToDropOnReceipt(Message $message): array
    {
        return ErrorMessage::isErrorMessage($message)
            ? []
            : array_map(strval(...), array_keys(self::withTheirMarkIn($message->getHeaders()->headers())));
    }
}
