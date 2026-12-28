<?php

declare(strict_types=1);

namespace Ecotone\Api\Composable;

use Ecotone\Composable\ComposableRegistration;

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 */
final class ComposableUnit
{
    /**
     * @param array{unitVersion: int, service: string, unit: string, transport: string, handlers: array<string, string>, commands: array<string, string>, subscriptions: list<array{pattern: string, handler: string}>} $configuration
     */
    private function __construct(public readonly array $configuration)
    {
    }

    /**
     * @param array{unitVersion: int, service: string, unit: string, transport: string, handlers: array<string, string>, commands: array<string, string>, subscriptions: list<array{pattern: string, handler: string}>} $configuration
     */
    public static function fromArray(array $configuration): self
    {
        return new self(ComposableRegistration::configurationOfAUnit($configuration));
    }

    public static function fromJson(string $json): self
    {
        return self::fromArray(ComposableRegistration::decoded($json));
    }

    public function withInMemoryTransport(): self
    {
        return new self([...$this->configuration, 'transport' => 'in-memory']);
    }
}
