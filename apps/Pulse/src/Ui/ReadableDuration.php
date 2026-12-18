<?php

declare(strict_types=1);

namespace App\Ui;

final readonly class ReadableDuration
{
    private const SECONDS_FROM_MICRO = 2_000_000;

    private function __construct(public string $label, public ?string $exact)
    {
    }

    public static function ofMicroseconds(int $microseconds): self
    {
        $milliseconds = self::trimmed($microseconds / 1000) . ' ms';

        return $microseconds < self::SECONDS_FROM_MICRO
            ? new self($milliseconds, null)
            : new self(self::trimmed($microseconds / 1_000_000) . ' s', $milliseconds);
    }

    private static function trimmed(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }
}
