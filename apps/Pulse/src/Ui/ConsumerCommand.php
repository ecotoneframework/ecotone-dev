<?php

declare(strict_types=1);

namespace App\Ui;

use App\Snapshot\ServiceSnapshot;

final readonly class ConsumerCommand
{
    private function __construct(private ?string $framework)
    {
    }

    public static function inServiceOf(ServiceSnapshot $service): self
    {
        $framework = $service->snapshot['overview']['framework'] ?? null;

        return new self(is_string($framework) ? $framework : null);
    }

    public function of(string $consumer): string
    {
        return match ($this->framework) {
            'symfony' => 'bin/console ecotone:run ' . $consumer,
            'laravel' => 'php artisan ecotone:run ' . $consumer,
            'tempest' => './tempest ecotone:run ' . $consumer,
            'lite' => sprintf("\$ecotone->run('%s');", $consumer),
            default => 'ecotone:run ' . $consumer,
        };
    }
}
