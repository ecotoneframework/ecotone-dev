<?php

declare(strict_types=1);

namespace Ecotone\Composable;

use Ecotone\Api\Composable\ExposedCommandHandler;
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
final class ComposableExposedHandlers
{
    /**
     * @param list<ExposedCommandHandler> $exposures
     * @param list<array{kind: string, name: string, method: string, className: class-string, methodName: string, inputChannel: string, pattern: ?string, queues: list<string>, endpointIds: list<string>}> $handlers
     * @param array<string, ?string> $transportsOfQueues
     */
    public static function verify(string $serviceName, array $exposures, array $handlers, array $transportsOfQueues): void
    {
        $exposedNames = [];
        $transports = [];
        foreach ($exposures as $exposure) {
            $handler = self::commandHandlerOf($exposure, $handlers);
            $endpointId = $exposure->endpointId;
            if ($handler === null) {
                throw ConfigurationException::create("ExposedCommandHandler names endpoint `{$endpointId}`, and service application `{$serviceName}` has no #[CommandHandler] with that endpointId. Only a command handler is exposed, and by an endpointId written on it, as in #[CommandHandler('ticket.issue', endpointId: '{$endpointId}')]: a generated one changes. Declare it on the handler, or correct the endpoint id.", ComposableErrorCode::ExposedEndpointNotACommandHandler);
            }
            $name = $handler['name'];
            $described = "Command handler {$handler['method']} (endpointId `{$endpointId}`)";
            if (! ComposableRegistration::isName($name)) {
                throw ConfigurationException::create("{$described} is exposed by service application `{$serviceName}` and has " . ($name === '' ? 'no routing key, so a unit has no name to send its command by: a class name does not exist in another application' : "the routing key `{$name}`, which a unit cannot address: a name holds letters, digits, `_`, `.`, `:` and `-` only") . ". Give it one, as in #[CommandHandler('ticket.print', endpointId: '{$endpointId}')].", ComposableErrorCode::ExposedHandlerWithoutRoutingKey);
            }
            if (isset($exposedNames[$name])) {
                throw ConfigurationException::create("Endpoint `{$endpointId}` is exposed twice in service application `{$serviceName}`. A command handler is reached on exactly one queue. Keep one ExposedCommandHandler for it.", ComposableErrorCode::ExposedHandlerTwice);
            }
            $exposedNames[$name] = true;
            if (array_key_exists($name, $transportsOfQueues)) {
                throw ConfigurationException::create("{$described} has the routing key `{$name}`, and `{$name}` is also a queue channel of service application `{$serviceName}`. A routing slip is a list of names, so a name is either a handler or a queue, never both. Rename the routing key or the queue channel.", ComposableErrorCode::ExposedHandlerNamedAsQueueChannel);
            }
            if ($handler['queues'] === [] && $exposure->channelName === null) {
                throw ConfigurationException::create("{$described} is synchronous, so it has no queue a unit could send its command to. Name the queue channel its commands arrive on, as in ExposedCommandHandler::create('{$endpointId}', '" . (array_key_first(array_filter($transportsOfQueues)) ?? $serviceName) . "'): it stays synchronous for this application.", ComposableErrorCode::ExposedSynchronousHandlerWithoutChannel);
            }
            if (count($handler['queues']) > 1 || ($handler['queues'] !== [] && $exposure->channelName !== null && $exposure->channelName !== $handler['queues'][0])) {
                throw ConfigurationException::create("{$described} is #[Asynchronous] on " . implode(', ', $handler['queues']) . ' and is exposed on `' . ($exposure->channelName ?? implode('`, `', $handler['queues'])) . "`, and a handler is reached on exactly one queue. Leave the channel out, as in ExposedCommandHandler::create('{$endpointId}'), when the handler runs on one queue channel, or remove #[Asynchronous] to expose it on `" . ($exposure->channelName ?? $handler['queues'][0]) . '`.', ComposableErrorCode::ExposedHandlerRunsOnAnotherChannel);
            }
            $queue = $exposure->channelName ?? $handler['queues'][0];
            if (! isset($transportsOfQueues[$queue])) {
                throw ConfigurationException::create("Endpoint `{$endpointId}` is exposed on `{$queue}`, and service application `{$serviceName}` has no queue channel of that name separate applications can share. Register one from a #[ServiceContext] method, for example AmqpBackedMessageChannelBuilder::create('{$queue}'), or SimpleMessageChannelBuilder::createQueueChannel('{$queue}') in tests.", ComposableErrorCode::ExposedChannelNotShareable);
            }
            $transports[$transportsOfQueues[$queue]][] = $queue;
        }
        if (count($transports) > 1) {
            throw ConfigurationException::create("Service application `{$serviceName}` exposes command handlers on queue channels of " . implode(' and ', array_map(static fn (string $transport, array $queues): string => "`{$transport}` (" . implode(', ', array_unique($queues)) . ')', array_keys($transports), $transports)) . ', and a service has one transport. Name queue channels of the same transport in every ExposedCommandHandler.', ComposableErrorCode::ExposedHandlersOnSeveralTransports);
        }
    }

    /**
     * @param list<ExposedCommandHandler> $exposures
     * @param list<array{kind: string, name: string, method: string, className: class-string, methodName: string, inputChannel: string, pattern: ?string, queues: list<string>, endpointIds: list<string>}> $handlers
     * @return array<string, array{name: string, queue: string, inputChannel: string, method: string, className: class-string, methodName: string, asynchronous: bool}>
     */
    public static function resolve(array $exposures, array $handlers): array
    {
        $exposed = [];
        foreach ($exposures as $exposure) {
            $handler = self::commandHandlerOf($exposure, $handlers);
            $queue = $exposure->channelName ?? $handler['queues'][0] ?? null;
            if ($handler !== null && $queue !== null) {
                $exposed[$exposure->endpointId] = ['name' => $handler['name'], 'queue' => $queue, 'inputChannel' => $handler['inputChannel'], 'method' => $handler['method'], 'className' => $handler['className'], 'methodName' => $handler['methodName'], 'asynchronous' => $handler['queues'] !== []];
            }
        }

        return $exposed;
    }

    /**
     * @param list<array{kind: string, name: string, method: string, className: class-string, methodName: string, inputChannel: string, pattern: ?string, queues: list<string>, endpointIds: list<string>}> $handlers
     * @return array{kind: string, name: string, method: string, className: class-string, methodName: string, inputChannel: string, pattern: ?string, queues: list<string>, endpointIds: list<string>}|null
     */
    private static function commandHandlerOf(ExposedCommandHandler $exposure, array $handlers): ?array
    {
        foreach ($handlers as $handler) {
            if ($handler['kind'] === 'command' && in_array($exposure->endpointId, $handler['endpointIds'], true)) {
                return $handler;
            }
        }

        return null;
    }
}
