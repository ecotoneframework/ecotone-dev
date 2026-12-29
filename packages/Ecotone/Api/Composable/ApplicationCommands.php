<?php

declare(strict_types=1);

namespace Ecotone\Api\Composable;

use Ecotone\Composable\ComposableApplicationCommands;

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 */
final class ApplicationCommands
{
    /**
     * @param array{applicationVersion: int, service: string, transport: string, handlers: array<string, string>, commands: array<string, string>} $configuration
     */
    private function __construct(public readonly array $configuration)
    {
    }

    /**
     * @param array{applicationVersion: int, service: string, transport: string, handlers: array<string, string>, commands: array<string, string>} $configuration
     */
    public static function fromArray(array $configuration): self
    {
        return new self(ComposableApplicationCommands::configurationOfAnApplication($configuration));
    }

    public static function fromJson(string $json): self
    {
        return self::fromArray(ComposableApplicationCommands::decoded($json));
    }

    public function withInMemoryTransport(): self
    {
        return new self([...$this->configuration, 'transport' => 'in-memory']);
    }
}
