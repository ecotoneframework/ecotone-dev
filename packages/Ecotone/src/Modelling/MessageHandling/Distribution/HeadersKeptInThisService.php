<?php

declare(strict_types=1);

namespace Ecotone\Modelling\MessageHandling\Distribution;

use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Handler\Recoverability\DelayedRetryErrorHandler;
use Ecotone\Messaging\Support\FrameworkHeaders;

/**
 * licence Apache-2.0
 */
final class HeadersKeptInThisService
{
    private const HEADERS_OF_THE_FRAMEWORK = [
        MessageHeaders::EVENT_AGGREGATE_TYPE,
        MessageHeaders::EVENT_AGGREGATE_ID,
        MessageHeaders::EVENT_AGGREGATE_VERSION,
        MessageHeaders::EVENT_STREAM_NAME,
        MessageHeaders::REVISION,
        DelayedRetryErrorHandler::ECOTONE_RETRY_HEADER,
        ErrorContext::DLQ_MESSAGE_REPLIED,
    ];

    /**
     * @return array<string, string>
     */
    public static function markFor(string $headerName): array
    {
        return [DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE => json_encode([$headerName], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    /**
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    public static function namedWithTheirMarkIn(array $headers): array
    {
        $applicationHeaders = array_diff_key(
            FrameworkHeaders::unsetHeadersNotPropagatedToFollowingMessages($headers),
            array_flip([...self::HEADERS_OF_THE_FRAMEWORK, ...ErrorContext::WHOLE_ERROR_CONTEXT]),
        );
        $namesOfApplicationHeaders = array_filter(self::namesIn($headers), static fn (string $name): bool => array_key_exists($name, $applicationHeaders));

        return array_intersect_key($headers, array_fill_keys([DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE, ...$namesOfApplicationHeaders], true));
    }

    /**
     * @param array<string, mixed> $headers
     * @return list<string>
     */
    public static function namesWithoutHeaderIn(array $headers): array
    {
        return array_values(array_filter(self::namesIn($headers), static fn (string $name): bool => ! isset($headers[$name])));
    }

    /**
     * @param array<string, mixed> $headers
     */
    public static function isDistributed(array $headers): bool
    {
        return in_array(DistributedBusHeader::DISTRIBUTED_ROUTING_SLIP_VALUE, self::routingSlipOf($headers), true);
    }

    /**
     * @param array<string, mixed> $headers
     */
    public static function isNextToDistribute(array $headers): bool
    {
        return self::routingSlipOf($headers)[0] === DistributedBusHeader::DISTRIBUTED_ROUTING_SLIP_VALUE;
    }

    /**
     * @param array<string, mixed> $headers
     * @return non-empty-list<string>
     */
    private static function routingSlipOf(array $headers): array
    {
        return explode(',', (string) ($headers[MessageHeaders::ROUTING_SLIP] ?? ''));
    }

    /**
     * @param array<string, mixed> $headers
     * @return list<string>
     */
    private static function namesIn(array $headers): array
    {
        $mark = $headers[DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE] ?? null;
        $headerNames = is_string($mark) ? json_decode($mark, true) : null;

        return array_values(array_filter(is_array($headerNames) ? $headerNames : [], is_string(...)));
    }
}
