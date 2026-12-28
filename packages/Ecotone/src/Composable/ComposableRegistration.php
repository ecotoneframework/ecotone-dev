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
final class ComposableRegistration
{
    public const VERSION = 1;
    private const NAME = '/^[A-Za-z0-9_][A-Za-z0-9_.:\-]{0,254}$/D';
    private const PATTERN = '/^[A-Za-z0-9_*][A-Za-z0-9_.:*\-]{0,254}$/D';
    private const SECTIONS = ['unitVersion', 'service', 'unit', 'transport', 'handlers', 'commands', 'subscriptions'];

    /**
     * @return array<string, mixed>
     */
    public static function decoded(string $json): array
    {
        try {
            $configuration = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw ConfigurationException::create("ComposableUnit::fromJson() was given text that is not JSON ({$exception->getMessage()}). Pass the output of the console command ecotone:composable:config of the unit, unchanged, for example ComposableUnit::fromJson(file_get_contents(__DIR__ . '/units/printer.json')).", ComposableErrorCode::UnitConfigurationNotJson);
        }
        if (! is_array($configuration)) {
            throw ConfigurationException::create('ComposableUnit::fromJson() was given JSON that is not an object. Pass the output of the console command ecotone:composable:config of the unit, unchanged.', ComposableErrorCode::UnitConfigurationNotAnObject);
        }

        return $configuration;
    }

    /**
     * @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    public static function configurationOfAUnit(array $configuration): array
    {
        foreach (self::SECTIONS as $section) {
            if (! array_key_exists($section, $configuration)) {
                throw ConfigurationException::create("The configuration given to ComposableUnit has no `{$section}`, so it is not the configuration of a composable unit. Pass the output of the console command ecotone:composable:config of the unit, as ComposableUnit::fromJson() of that JSON or ComposableUnit::fromArray() of the same structure.", ComposableErrorCode::UnitConfigurationSectionMissing);
            }
        }
        foreach (['handlers', 'commands', 'subscriptions'] as $section) {
            if (! is_array($configuration[$section])) {
                throw ConfigurationException::create("The configuration given to ComposableUnit holds `{$section}` that is not a list or a map. Pass the output of the console command ecotone:composable:config of the unit, unchanged.", ComposableErrorCode::UnitConfigurationSectionMalformed);
            }
        }
        foreach ($configuration['subscriptions'] as $subscription) {
            if (! is_array($subscription) || ! isset($subscription['pattern'], $subscription['handler'])) {
                throw ConfigurationException::create('The configuration given to ComposableUnit holds a subscription without `pattern` and `handler`. Pass the output of the console command ecotone:composable:config of the unit, unchanged.', ComposableErrorCode::UnitConfigurationSubscriptionIncomplete);
            }
        }

        return $configuration;
    }

    /**
     * @param array<string, string> $applicationHandlers
     * @param array<string, string> $applicationQueues
     * @param list<string> $applicationTransports
     * @param list<array<string, mixed>> $units
     */
    public static function verify(string $serviceName, array $applicationHandlers, array $applicationQueues, array $applicationTransports, array $units): void
    {
        $errors = [];
        $unitNames = [];
        $ofTheApplication = static fn (string $handler): string => "the application ({$handler})";
        $handlerOwners = array_map($ofTheApplication, $applicationHandlers);
        $queueOwners = array_map($ofTheApplication, $applicationQueues);
        $commandOwners = [];
        $transports = [];

        foreach ($units as $unit) {
            $unitName = is_string($unit['unit']) ? $unit['unit'] : json_encode($unit['unit']);
            $owner = "unit `{$unitName}`";
            if ($unit['unitVersion'] !== self::VERSION) {
                $errors['unsupported-unit-version'][] = "{$owner} declares unitVersion " . json_encode($unit['unitVersion']) . ', only ' . self::VERSION . ' is supported';
            }
            if (! self::isName($unit['unit'])) {
                $errors['invalid-name'][] = "unit name `{$unitName}`";
            }
            if ($unit['service'] !== $serviceName) {
                $errors['service-mismatch'][] = "{$owner} is a participant of service " . json_encode($unit['service']) . ", and this application is service `{$serviceName}`";
            }
            if (isset($unitNames[$unitName])) {
                $errors['unit-duplicate'][] = "{$owner} is registered twice";
            }
            $unitNames[$unitName] = true;
            $transports[is_string($unit['transport']) ? $unit['transport'] : json_encode($unit['transport'])][] = $owner;

            $handlers = [];
            foreach ($unit['handlers'] as $handler => $queue) {
                $handler = (string) $handler;
                if (! self::isName($handler)) {
                    $errors['invalid-name'][] = "handler `{$handler}` of {$owner}";

                    continue;
                }
                if (! self::isName($queue)) {
                    $errors['invalid-name'][] = 'queue ' . json_encode($queue) . " of handler `{$handler}` of {$owner}";

                    continue;
                }
                $handlers[$handler] = $queue;
                if (isset($handlerOwners[$handler]) && $handlerOwners[$handler] !== $owner) {
                    $errors['handler-duplicate'][] = "handler `{$handler}` belongs to {$handlerOwners[$handler]} and to {$owner}";
                }
                $handlerOwners[$handler] ??= $owner;
                if (isset($queueOwners[$queue]) && $queueOwners[$queue] !== $owner) {
                    $errors['queue-duplicate'][] = "queue `{$queue}` is consumed by {$queueOwners[$queue]} and by {$owner}";
                }
                $queueOwners[$queue] ??= $owner;
            }
            foreach ($unit['commands'] as $routingKey => $handler) {
                $routingKey = (string) $routingKey;
                if (! self::isName($routingKey)) {
                    $errors['invalid-name'][] = "command `{$routingKey}` of {$owner}";

                    continue;
                }
                if (! is_string($handler) || ! isset($handlers[$handler])) {
                    $errors['handler-unknown'][] = "command `{$routingKey}` of {$owner} points at handler " . json_encode($handler) . ', which is not among its handlers';
                }
                if (isset($commandOwners[$routingKey]) && $commandOwners[$routingKey] !== $owner) {
                    $errors['command-duplicate'][] = "command `{$routingKey}` is handled by {$commandOwners[$routingKey]} and by {$owner}";
                }
                $commandOwners[$routingKey] ??= $owner;
            }
            foreach ($unit['subscriptions'] as $subscription) {
                if (! self::isPattern($subscription['pattern'])) {
                    $errors['invalid-name'][] = 'subscription pattern ' . json_encode($subscription['pattern']) . " of {$owner}";

                    continue;
                }
                if (! is_string($subscription['handler']) || ! isset($handlers[$subscription['handler']])) {
                    $errors['handler-unknown'][] = "subscription `{$subscription['pattern']}` of {$owner} points at handler " . json_encode($subscription['handler']) . ', which is not among its handlers';
                }
            }
        }

        foreach (array_keys(array_intersect_key($handlerOwners, $queueOwners)) as $name) {
            $errors['name-collision'][] = "`{$name}` is a handler of {$handlerOwners[$name]} and a queue of {$queueOwners[$name]}";
        }
        foreach ($transports as $transport => $owners) {
            if (! in_array($transport, $applicationTransports, true)) {
                $errors['transport-mismatch'][] = implode(', ', $owners) . " on transport `{$transport}`, and this application has queue channels on " . ($applicationTransports === [] ? 'no transport' : '`' . implode('`, `', $applicationTransports) . '`');
            }
        }
        if (count($transports) > 1 && ! isset($errors['transport-mismatch'])) {
            $errors['transport-mismatch'][] = 'the units are on transports `' . implode('`, `', array_keys($transports)) . '`, and a service has one transport';
        }

        if ($errors === []) {
            return;
        }

        $report = [];
        foreach ($errors as $code => $details) {
            $report[] = "`{$code}`: " . implode('; ', array_unique($details));
        }

        throw ConfigurationException::create("The composable units cannot be registered in service `{$serviceName}`. " . implode('. ', $report) . '. Correct the handlers of the unit or of this application named above, print the configuration of each changed unit again with its console command ecotone:composable:config, and pass the result to ComposableUnit::fromJson() or ComposableUnit::fromArray().', ComposableErrorCode::UnitsCannotBeRegistered);
    }

    public static function isName(mixed $name): bool
    {
        return is_string($name) && preg_match(self::NAME, $name) === 1;
    }

    public static function isPattern(mixed $pattern): bool
    {
        return is_string($pattern) && preg_match(self::PATTERN, $pattern) === 1;
    }

    public static function patternMatches(string $pattern, string $routingKey): bool
    {
        return preg_match('/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/Ds', $routingKey) === 1;
    }
}
