<?php

declare(strict_types=1);

namespace Ecotone\Composable;

use Ecotone\Api\ErrorCode\ComposableErrorCode;
use Ecotone\Messaging\Config\ConfigurationException;
use JsonException;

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
final class ComposableApplicationCommands
{
    public const VERSION = 1;
    private const SECTIONS = ['applicationVersion', 'service', 'transport', 'handlers', 'commands'];

    /**
     * @return array<string, mixed>
     */
    public static function decoded(string $json): array
    {
        try {
            $configuration = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw ConfigurationException::create("ApplicationCommands::fromJson() was given text that is not JSON ({$exception->getMessage()}). Pass the output of the console command ecotone:composable:config of the service application, unchanged, for example ApplicationCommands::fromJson(file_get_contents(__DIR__ . '/application.json')).", ComposableErrorCode::ApplicationCommandsNotJson);
        }
        if (! is_array($configuration)) {
            throw ConfigurationException::create('ApplicationCommands::fromJson() was given JSON that is not an object. Pass the output of the console command ecotone:composable:config of the service application, unchanged.', ComposableErrorCode::ApplicationCommandsNotAnObject);
        }

        return $configuration;
    }

    /**
     * @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    public static function configurationOfAnApplication(array $configuration): array
    {
        foreach (self::SECTIONS as $section) {
            if (! array_key_exists($section, $configuration)) {
                throw ConfigurationException::create("The configuration given to ApplicationCommands has no `{$section}`, so it does not hold the commands of a service application. Pass the output of the console command ecotone:composable:config of the service application, as ApplicationCommands::fromJson() of that JSON or ApplicationCommands::fromArray() of the same structure.", ComposableErrorCode::ApplicationCommandsSectionMissing);
            }
        }
        if (! is_string($configuration['transport'])) {
            throw ConfigurationException::create('The configuration given to ApplicationCommands holds `transport` that is not a text. Pass the output of the console command ecotone:composable:config of the service application, unchanged.', ComposableErrorCode::ApplicationCommandsSectionMalformed);
        }
        foreach (['handlers', 'commands'] as $section) {
            if (! is_array($configuration[$section])) {
                throw ConfigurationException::create("The configuration given to ApplicationCommands holds `{$section}` that is not a map. Pass the output of the console command ecotone:composable:config of the service application, unchanged.", ComposableErrorCode::ApplicationCommandsSectionMalformed);
            }
        }

        return $configuration;
    }

    /**
     * @param list<array<string, mixed>> $configurations
     * @return array{handlers: array<string, string>, commands: array<string, string>}
     */
    public static function routesTo(array $configurations): array
    {
        $handlers = [];
        $commands = [];
        foreach ($configurations as $configuration) {
            foreach (array_filter($configuration['handlers'], is_string(...)) as $handler => $queue) {
                $handlers[(string) $handler] = $queue;
            }
            foreach ($configuration['commands'] as $routingKey => $handler) {
                if (is_string($handler) && isset($configuration['handlers'][$handler])) {
                    $commands[(string) $routingKey] = $handler;
                }
            }
        }

        return ['handlers' => $handlers, 'commands' => $commands];
    }

    /**
     * @param array<string, string> $unitHandlers
     * @param array<string, string> $unitCommands
     * @param array<string, string> $unitQueues
     * @param list<array<string, mixed>> $configurations
     */
    public static function verify(string $serviceName, string $unitName, array $unitHandlers, array $unitCommands, array $unitQueues, ?string $unitTransport, array $configurations): void
    {
        $errors = [];
        $handlers = [];
        $queues = [];
        $commands = [];
        $transports = $unitTransport === null ? [] : [$unitTransport => true];
        foreach ($configurations as $configuration) {
            if ($configuration['applicationVersion'] !== self::VERSION) {
                $errors['unsupported-application-version'][] = 'they declare applicationVersion ' . json_encode($configuration['applicationVersion']) . ', only ' . self::VERSION . ' is supported';
            }
            if ($configuration['service'] !== $serviceName) {
                $errors['service-mismatch'][] = 'they belong to service ' . json_encode($configuration['service']) . ", and this unit is a participant of service `{$serviceName}`";
            }
            $transports[$configuration['transport']] = true;
            foreach ($configuration['handlers'] as $handler => $queue) {
                $handler = (string) $handler;
                if (! ComposableRegistration::isName($handler) || ! ComposableRegistration::isName($queue)) {
                    $errors['invalid-name'][] = "handler `{$handler}` on queue " . json_encode($queue);

                    continue;
                }
                if (isset($unitHandlers[$handler])) {
                    $errors['handler-duplicate'][] = "handler `{$handler}` belongs to the service application and to this unit ({$unitHandlers[$handler]})";
                }
                if (isset($unitQueues[$queue])) {
                    $errors['queue-duplicate'][] = "queue `{$queue}` is consumed by the service application and by this unit ({$unitQueues[$queue]})";
                }
                $handlers[$handler] = true;
                $queues[$queue] = true;
            }
            foreach ($configuration['commands'] as $routingKey => $handler) {
                $routingKey = (string) $routingKey;
                if (! ComposableRegistration::isName($routingKey)) {
                    $errors['invalid-name'][] = "command `{$routingKey}`";

                    continue;
                }
                if (! is_string($handler) || ! isset($configuration['handlers'][$handler])) {
                    $errors['handler-unknown'][] = "command `{$routingKey}` points at handler " . json_encode($handler) . ', which is not among the handlers given with it';
                }
                if (isset($unitCommands[$routingKey])) {
                    $errors['command-duplicate'][] = "command `{$routingKey}` is handled by the service application and by this unit";
                }
                if (isset($commands[$routingKey])) {
                    $errors['command-duplicate'][] = "command `{$routingKey}` is given twice";
                }
                $commands[$routingKey] = true;
            }
        }
        foreach (array_keys(array_intersect_key($handlers, $queues + $unitQueues) + array_intersect_key($unitHandlers, $queues)) as $name) {
            $errors['name-collision'][] = "`{$name}` is a handler and a queue";
        }
        if (count($transports) > 1) {
            $errors['transport-mismatch'][] = 'this unit and the commands are on transports `' . implode('`, `', array_keys($transports)) . '`, and a service has one transport';
        }
        if ($errors === []) {
            return;
        }

        $report = [];
        foreach ($errors as $code => $details) {
            $report[] = "`{$code}`: " . implode('; ', array_unique($details));
        }

        throw ConfigurationException::create("The commands of the service application cannot be registered in composable unit `{$unitName}`. " . implode('. ', $report) . '. Correct the handlers of this unit or the ExposedCommandHandler of the application named above, print the commands again with the console command ecotone:composable:config of the application, and pass each command once to ApplicationCommands::fromJson() or ApplicationCommands::fromArray().', ComposableErrorCode::ApplicationCommandsCannotBeRegistered);
    }
}
