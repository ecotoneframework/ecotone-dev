<?php

declare(strict_types=1);

namespace Ecotone\Tracing;

use DateTimeInterface;
use Ecotone\Api\Messaging\Message;

use function is_bool;
use function is_scalar;

use Stringable;
use Throwable;

/**
 * licence Apache-2.0
 */
final class HeaderText
{
    public static function in(Message $message, string $headerName): ?string
    {
        $headers = $message->getHeaders();

        return $headers->containsKey($headerName) ? self::of($headers->get($headerName)) : null;
    }

    public static function of(mixed $value): ?string
    {
        try {
            return match (true) {
                is_bool($value) => null,
                is_scalar($value) => (string) $value,
                $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
                $value instanceof Stringable => (string) $value,
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }
}
