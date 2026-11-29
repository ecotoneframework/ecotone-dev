<?php

declare(strict_types=1);

namespace App\Ui;

use ArrayAccess;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;

final readonly class LicenceExpiry
{
    private const WARNING_WITHIN_SECONDS = 14 * 86400;
    private const CRITICAL_WITHIN_SECONDS = 7 * 86400;

    private function __construct(
        private DateTimeImmutable $expiresAt,
        private int $secondsLeft,
    ) {
    }

    /**
     * @param array<string, mixed>|ArrayAccess<string, mixed> $snapshot
     */
    public static function of(array|ArrayAccess $snapshot, DateTimeInterface $now): ?self
    {
        $licence = $snapshot['overview']['licence'] ?? null;
        if (! is_array($licence) || (bool) ($licence['testing'] ?? false) || ! is_string($licence['expiresAt'] ?? null)) {
            return null;
        }
        try {
            $expiresAt = new DateTimeImmutable($licence['expiresAt']);
        } catch (Exception) {
            return null;
        }

        return new self($expiresAt, $expiresAt->getTimestamp() - $now->getTimestamp());
    }

    public function status(): Status
    {
        return match (true) {
            $this->secondsLeft <= self::CRITICAL_WITHIN_SECONDS => Status::Critical,
            $this->secondsLeft <= self::WARNING_WITHIN_SECONDS => Status::Warning,
            default => Status::Ok,
        };
    }

    public function sentence(): string
    {
        $day = $this->expiresAt->format('Y-m-d');
        if ($this->secondsLeft <= 0) {
            return sprintf('Ecotone Enterprise licence expired on %s', $day);
        }
        $days = (int) ceil($this->secondsLeft / 86400);

        return sprintf('Ecotone Enterprise licence expires on %s, in %d %s', $day, $days, $days === 1 ? 'day' : 'days');
    }
}
