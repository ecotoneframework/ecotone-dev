<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Mcp;

use Ecotone\Mcp\McpTool;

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
final class McpMultiTenantDeadLettersTool implements McpTool
{
    public const TENANT_CHANNEL = 'ecotone.mcp.dead_letters_of_tenant';

    /**
     * @param list<string> $tenants
     */
    public function __construct(private McpDeadLettersTool $deadLettersTool, private McpDeadLettersOfTenant $deadLettersOfTenant, private string $serviceName, private array $tenants)
    {
    }

    public function name(): string
    {
        return $this->deadLettersTool->name();
    }

    public function description(): string
    {
        return $this->deadLettersTool->description() . ' Each tenant has its own dead letter: pass `tenant`.';
    }

    public function inputSchema(): array
    {
        $schema = $this->deadLettersTool->inputSchema();
        $schema['properties']['tenant'] = ['type' => 'string', 'enum' => $this->tenants, 'description' => 'The tenant whose dead letter to read'];

        return $schema;
    }

    public function call(array $arguments): string
    {
        $tenant = $arguments['tenant'] ?? null;
        if (! is_string($tenant) || ! in_array($tenant, $this->tenants, true)) {
            return (is_string($tenant) && $tenant !== '' ? "Service `{$this->serviceName}` has no tenant `{$tenant}`. " : '')
                . "Service `{$this->serviceName}` keeps a dead letter per tenant. Call ecotone_dead_letters again with `tenant`, one of: `" . implode('`, `', $this->tenants) . '`.';
        }

        return $this->deadLettersOfTenant->answer(arguments: $arguments, tenant: $tenant);
    }
}
