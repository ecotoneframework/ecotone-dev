<?php

declare(strict_types=1);

namespace Ecotone\Composable;

use Ecotone\Api\Attribute\ConsoleParameterOption;
use Ecotone\Api\Console\ConsoleWriter;
use Ecotone\Api\ErrorCode\ComposableErrorCode;
use Ecotone\Messaging\Config\ConfigurationException;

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
 */
final class ComposableApplicationConsoleCommands
{
    /**
     * @param array<string, array{name: string, queue: string}> $exposedHandlers
     */
    public function __construct(private string $serviceName, private string $transport, private array $exposedHandlers)
    {
    }

    public function config(ConsoleWriter $writer, #[ConsoleParameterOption] string $endpointId = ''): void
    {
        if ($endpointId !== '' && ! isset($this->exposedHandlers[$endpointId])) {
            throw ConfigurationException::create("Endpoint `{$endpointId}` is not exposed by service application `{$this->serviceName}`, which exposes `" . implode('`, `', array_keys($this->exposedHandlers)) . "`. Return ExposedCommandHandler::create('{$endpointId}', '<queue channel>') from a #[ServiceContext] method, or pass one of the exposed endpoint ids to --endpointId.", ComposableErrorCode::PrintedEndpointNotExposed);
        }
        $exposed = $endpointId === '' ? $this->exposedHandlers : [$this->exposedHandlers[$endpointId]];
        $handlers = array_column($exposed, 'queue', 'name');
        ksort($handlers, SORT_STRING);
        $names = array_map(strval(...), array_keys($handlers));

        $writer->write(json_encode([
            'applicationVersion' => ComposableApplicationCommands::VERSION,
            'service' => $this->serviceName,
            'transport' => $this->transport,
            'handlers' => (object) $handlers,
            'commands' => (object) array_combine($names, $names),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }
}
