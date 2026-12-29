<?php

declare(strict_types=1);

namespace Ecotone\Composable;

use Ecotone\Api\ErrorCode\ComposableErrorCode;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Handler\ChannelResolver;
use Ecotone\Messaging\Handler\ServiceActivator\MessageProcessorActivatorBuilder;
use Ecotone\Modelling\Config\Routing\BusRoutingExtension;
use Ecotone\Modelling\Config\Routing\BusRoutingMapBuilder;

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
final class ComposableBusRouting implements BusRoutingExtension
{
    public const COMMAND_HINT_IN_THE_APPLICATION = ' This application sends to composable units (ComposableUnit): a command handled by a unit is reached by its routing key only, so send it with CommandBus::sendWithRouting(), and make sure the configuration of that unit, printed with its console command ecotone:composable:config, lists the command and is the one passed to ComposableUnit.';
    public const QUERY_HINT_IN_THE_APPLICATION = ' This application sends to composable units (ComposableUnit): queries do not cross between the participants of a service, so a Query Handler is reached only inside the participant that owns it. Ask the unit with a command and continue with its result in a handler of this application, as an #[Orchestrator] returning the handler of the unit followed by a handler of this application does.';
    public const COMMAND_HINT_IN_A_UNIT = ' This application is a composable unit (EcotoneLite::composableUnit()): a command sent inside it is handled by the unit itself, or by the service application when the application exposed that command handler. Handle the command in this unit, or expose the handler in the application with ExposedCommandHandler, print it there with ecotone:composable:config and pass the output to ApplicationCommands in this unit.';
    public const QUERY_HINT_IN_A_UNIT = ' This application is a composable unit (EcotoneLite::composableUnit()): a query sent inside a unit is answered inside it and never reaches the service application or another unit. Add the Query Handler to this unit, or let the service application pass the data in the message.';

    /**
     * @param array<string, string> $commandHandlers
     * @param array<string, string> $refusalsWhenHandledHere
     * @param list<array{pattern: string, handler: string}> $subscriptions
     */
    public function __construct(
        private array $commandHandlers,
        private array $refusalsWhenHandledHere,
        private array $subscriptions,
        private string $commandHint,
        private string $queryHint,
    ) {
    }

    /**
     * @param array<string, class-string> $eventClassesByName
     */
    public function extend(Configuration $messagingConfiguration, BusRoutingMapBuilder $commandBusRouting, BusRoutingMapBuilder $eventBusRouting, array $eventClassesByName): void
    {
        if ($this->commandHandlers !== []) {
            $handledHere = $commandBusRouting->getRoutingKeys();
            foreach ($this->commandHandlers as $routingKey => $handler) {
                if (in_array($routingKey, $handledHere, true)) {
                    if (isset($this->refusalsWhenHandledHere[$routingKey])) {
                        throw ConfigurationException::create($this->refusalsWhenHandledHere[$routingKey], ComposableErrorCode::CommandHandledByApplicationAndUnit);
                    }

                    continue;
                }
                $commandBusRouting->addRoute($routingKey, ComposableCommandSender::CHANNEL);
            }
            $messagingConfiguration->registerMessageHandler(
                MessageProcessorActivatorBuilder::create()
                    ->withInputChannelName(ComposableCommandSender::CHANNEL)
                    ->chain(new Definition(ComposableCommandSender::class, [$this->commandHandlers, Reference::to(MessageBuilder::class)]))
            );
        }
        if ($this->subscriptions !== []) {
            foreach (array_unique(array_column($this->subscriptions, 'pattern')) as $pattern) {
                $eventBusRouting->addRoute($pattern, ComposableEventPublisher::CHANNEL);
            }
            $messagingConfiguration->registerMessageHandler(
                MessageProcessorActivatorBuilder::create()
                    ->withInputChannelName(ComposableEventPublisher::CHANNEL)
                    ->chain(new Definition(ComposableEventPublisher::class, [
                        $this->subscriptions,
                        array_flip($eventClassesByName),
                        new Reference(ChannelResolver::class),
                        Reference::to(MessageBuilder::class),
                    ]))
            );
        }
    }

    public function hintForCommandWithoutHandler(): string
    {
        return $this->commandHint;
    }

    public function hintForQueryWithoutHandler(): string
    {
        return $this->queryHint;
    }
}
