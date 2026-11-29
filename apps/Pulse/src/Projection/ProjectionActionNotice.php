<?php

declare(strict_types=1);

namespace App\Projection;

final readonly class ProjectionActionNotice
{
    public const REQUESTED = 'requested';
    public const NOT_CONFIRMED = 'not_confirmed';
    public const UNKNOWN_PROJECTION = 'unknown_projection';
    public const SEND_FAILED = 'send_failed';

    private const CODES = [self::REQUESTED, self::NOT_CONFIRMED, self::UNKNOWN_PROJECTION, self::SEND_FAILED];
    private const QUERY_KEYS = [Rebuild::REBUILD => 'rebuild', Rebuild::BACKFILL => 'backfill'];

    private const TRACING_ID_KEY = 'tracingId';

    private function __construct(public string $action, public string $code, public string $projection, public ?string $tracingId)
    {
    }

    public static function of(string $action, string $code, string $projection): self
    {
        return new self(action: $action, code: $code, projection: $projection, tracingId: null);
    }

    public static function requested(string $action, string $projection, string $tracingId): self
    {
        return new self(action: $action, code: self::REQUESTED, projection: $projection, tracingId: $tracingId);
    }

    public function isRecordedBy(?Rebuild $rebuild): bool
    {
        return $this->tracingId !== null && $rebuild !== null && $rebuild->tracingId === $this->tracingId;
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query): ?self
    {
        $projection = $query['projection'] ?? null;
        if (! is_string($projection) || mb_strlen($projection) > 255) {
            return null;
        }
        foreach (self::QUERY_KEYS as $action => $key) {
            if (is_string($query[$key] ?? null) && in_array($query[$key], self::CODES, true)) {
                $tracingId = $query[self::TRACING_ID_KEY] ?? null;

                return new self(action: $action, code: $query[$key], projection: $projection, tracingId: is_string($tracingId) && preg_match('/^[A-Za-z0-9-]{1,64}$/', $tracingId) === 1 ? $tracingId : null);
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        return [self::QUERY_KEYS[$this->action] => $this->code, 'projection' => $this->projection, ...($this->tracingId === null ? [] : [self::TRACING_ID_KEY => $this->tracingId])];
    }

    public function isError(): bool
    {
        return $this->code !== self::REQUESTED;
    }

    public function noun(): string
    {
        return match ($this->action) {
            Rebuild::BACKFILL => 'backfill',
            default => 'rebuild',
        };
    }
}
