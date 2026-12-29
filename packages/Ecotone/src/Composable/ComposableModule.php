<?php

declare(strict_types=1);

namespace Ecotone\Composable;

use Ecotone\AnnotationFinder\AnnotatedFinding;
use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\AsynchronousRunningEndpoint;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Gathered;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MessageGateway;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\Scheduled;
use Ecotone\Api\Attribute\Splitter;
use Ecotone\Api\Composable\ApplicationCommands;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\Composable\ExposedCommandHandler;
use Ecotone\Api\ErrorCode\ComposableErrorCode;
use Ecotone\Api\ErrorCode\LicenceErrorCode;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Interceptor\Precedence;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionBackfill;
use Ecotone\Api\Projecting\ProjectionRebuild;
use Ecotone\Api\Projecting\Streaming;
use Ecotone\Messaging\Attribute\EndpointAnnotation;
use Ecotone\Messaging\Attribute\InputOutputEndpointAnnotation;
use Ecotone\Messaging\Channel\MessageChannelBuilderOnSameConnection;
use Ecotone\Messaging\Channel\SimpleChannelInterceptorBuilder;
use Ecotone\Messaging\Channel\TransportTypedMessageChannelBuilder;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ConsoleCommandModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\SplitterModule;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\InterfaceToCallReference;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Endpoint\PollingConsumer\AsyncHandlerAnnotationRegistry;
use Ecotone\Messaging\Handler\Bridge\BridgeBuilder;
use Ecotone\Messaging\Handler\ChannelResolver;
use Ecotone\Messaging\Handler\InterfaceToCall;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundInterceptorBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\MethodInterceptorBuilder;
use Ecotone\Messaging\Handler\ServiceActivator\MessageProcessorActivatorBuilder;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\Handler\Type\UnionType;
use Ecotone\Messaging\NullableMessageChannel;
use Ecotone\Messaging\PrecedenceChannelInterceptor;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Modelling\Config\Routing\BusRoutingMapBuilder;
use Ecotone\Projecting\Config\ProjectingModule;

#[ModuleAnnotation]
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
final class ComposableModule implements AnnotationModule
{
    private const IN_MEMORY_TRANSPORT = 'in-memory';
    private const INNERMOST_PRECEDENCE = PHP_INT_MAX;
    private const TRANSPORTS_OF_ONE_APPLICATION = ['laravel-queue', 'symfony-messenger'];
    private const HANDLER_ATTRIBUTES = [CommandHandler::class, EventHandler::class, InternalHandler::class, Orchestrator::class];

    /**
     * @param list<array{kind: string, name: string, method: string, className: class-string, methodName: string, inputChannel: string, pattern: ?string, queues: list<string>, endpointIds: list<string>, projectedEvents: list<?string>}> $handlers
     * @param array<string, string> $outputChannels
     * @param array<string, true> $inputChannels
     * @param array<string, string> $gatewaysExpectingReply
     * @param array<string, string> $asynchronousChannels
     * @param list<string> $gatheringSplitterChannels
     */
    private function __construct(
        private array $handlers,
        private array $outputChannels,
        private array $inputChannels,
        private array $gatewaysExpectingReply,
        private array $asynchronousChannels,
        private array $gatheringSplitterChannels,
    ) {
    }

    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        [$outputChannels, $gatewaysExpectingReply] = self::outputChannelsOf($annotationRegistrationService, $interfaceToCallRegistry);

        return new self(
            handlers: self::handlersOf($annotationRegistrationService, $interfaceToCallRegistry),
            outputChannels: $outputChannels,
            inputChannels: self::inputChannelsOf($annotationRegistrationService),
            gatewaysExpectingReply: $gatewaysExpectingReply,
            asynchronousChannels: self::asynchronousChannelsOf($annotationRegistrationService),
            gatheringSplitterChannels: self::gatheringSplitterChannelsOf($annotationRegistrationService),
        );
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        $queueChannels = self::queueChannelsOf($serviceExtensions);
        $unitBoots = ExtensionObjectResolver::resolve(ComposableUnitBoot::class, $serviceExtensions);
        if ($unitBoots !== []) {
            return $this->unitExtensions(unitName: $unitBoots[0]->unitName, queueChannels: $queueChannels, applicationCommands: self::applicationCommandsIn($serviceExtensions));
        }
        $units = ExtensionObjectResolver::resolve(ComposableUnit::class, $serviceExtensions);
        $exposures = ExtensionObjectResolver::resolve(ExposedCommandHandler::class, $serviceExtensions);
        if ($units === [] && $exposures === []) {
            return [];
        }

        return $this->applicationExtensions(serviceName: $serviceConfiguration->serviceName, units: $units, queueChannels: $queueChannels, exposedHandlers: ComposableExposedHandlers::resolve($exposures, $this->handlers));
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $unitBoots = ExtensionObjectResolver::resolve(ComposableUnitBoot::class, $extensionObjects);
        $units = ExtensionObjectResolver::resolve(ComposableUnit::class, $extensionObjects);
        $exposures = ExtensionObjectResolver::resolve(ExposedCommandHandler::class, $extensionObjects);
        $applicationCommands = self::applicationCommandsIn($extensionObjects);
        if ($unitBoots === [] && $units === [] && $exposures === [] && $applicationCommands === []) {
            return;
        }
        if (! $messagingConfiguration->isRunningForEnterpriseLicence()) {
            throw match (true) {
                $unitBoots !== [] => LicensingException::create('EcotoneLite::composableUnit() requires an Ecotone Enterprise licence. Without one, boot the application with EcotoneLite::bootstrap(): its handlers stay reachable inside it.', LicenceErrorCode::ComposableUnitBoot),
                $units === [] && $exposures !== [] => LicensingException::create('ExposedCommandHandler requires an Ecotone Enterprise licence. Without one, remove the #[ServiceContext] method returning ExposedCommandHandler: the command handler stays reachable inside this application.', LicenceErrorCode::ComposableCommandHandlerExposure),
                default => LicensingException::create('ComposableUnit requires an Ecotone Enterprise licence. Without one, remove the #[ServiceContext] method returning ComposableUnit.', LicenceErrorCode::ComposableUnitRegistration),
            };
        }

        $serviceName = self::serviceNameOf($extensionObjects);
        $queueChannels = self::queueChannelsOf($extensionObjects);
        if ($unitBoots === []) {
            if ($applicationCommands !== []) {
                throw ConfigurationException::create("Service application `{$serviceName}` was given ApplicationCommands, which hold the command handlers a service application exposes to its units. Remove them here and pass them to the unit, as an extension object of EcotoneLite::composableUnit(). To expose a command handler of this application, return ExposedCommandHandler from a #[ServiceContext] method.", ComposableErrorCode::ApplicationGivenApplicationCommands);
            }
            $this->prepareApplication(
                messagingConfiguration: $messagingConfiguration,
                interfaceToCallRegistry: $interfaceToCallRegistry,
                serviceName: $serviceName,
                queueChannels: $queueChannels,
                units: array_map(static fn (ComposableUnit $unit): array => $unit->configuration, $units),
                exposures: $exposures,
            );

            return;
        }

        $unitName = $unitBoots[0]->unitName;
        if ($units !== []) {
            throw ConfigurationException::create("Composable unit `{$unitName}` was given the configuration of a composable unit (ComposableUnit), and a unit holds none: it handles what it is sent and passes the result along the routing slip the service application wrote. Remove the ComposableUnit from this unit and register it in the service application instead. To pass a result on to another participant of the service, register a message channel for its queue here, for example AmqpBackedMessageChannelBuilder::create('ticketing_app').", ComposableErrorCode::UnitGivenUnitConfiguration);
        }
        if ($exposures !== []) {
            throw ConfigurationException::create("Composable unit `{$unitName}` was given ExposedCommandHandler for endpoint `{$exposures[0]->endpointId}`, and every handler of a unit is already reachable by the service application through its queue. Remove it: the application reaches the handler with the configuration this unit prints with ecotone:composable:config.", ComposableErrorCode::UnitExposesCommandHandler);
        }
        $this->prepareUnit(
            messagingConfiguration: $messagingConfiguration,
            interfaceToCallRegistry: $interfaceToCallRegistry,
            serviceName: $serviceName,
            unitName: $unitName,
            queueChannels: $queueChannels,
            messageChannels: array_fill_keys(array_map(static fn (MessageChannelBuilder $channelBuilder): string => $channelBuilder->getMessageChannelName(), ExtensionObjectResolver::resolve(MessageChannelBuilder::class, $extensionObjects)), true),
            applicationCommands: $applicationCommands,
        );
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::CORE_PACKAGE;
    }

    /**
     * @param array<object> $extensionObjects
     * @return list<array<string, mixed>>
     */
    private static function applicationCommandsIn(array $extensionObjects): array
    {
        return array_map(static fn (ApplicationCommands $commands): array => $commands->configuration, ExtensionObjectResolver::resolve(ApplicationCommands::class, $extensionObjects));
    }

    /**
     * @param array<string, MessageChannelBuilder> $queueChannels
     * @param list<array<string, mixed>> $applicationCommands
     * @return list<object>
     */
    private function unitExtensions(string $unitName, array $queueChannels, array $applicationCommands): array
    {
        $routes = ComposableApplicationCommands::routesTo($applicationCommands);
        $transports = $this->transportTypesOfHandlerQueues($queueChannels);

        return [
            new ComposableBusRouting(
                commandHandlers: $routes['commands'],
                refusalsWhenHandledHere: [],
                subscriptions: [],
                commandHint: ComposableBusRouting::COMMAND_HINT_IN_A_UNIT,
                queryHint: ComposableBusRouting::QUERY_HINT_IN_A_UNIT,
            ),
            new ComposableParticipantDescription(
                unitName: $unitName,
                queuesOfOtherParticipants: array_keys($this->queuesOfOtherParticipants($queueChannels, $transports === [] ? self::transportsOfApplicationCommands($applicationCommands) : $transports)),
                handlersOfOtherParticipants: array_map(static fn (string $queue): array => ['owner' => 'the service application', 'queue' => $queue, 'transport' => $applicationCommands[0]['transport']], $routes['handlers']),
                commandsOfOtherParticipants: $routes['commands'],
                unitSubscriptions: [],
                handlersAUnitReturnsTo: [],
                commandsUnitsSend: [],
            ),
        ];
    }

    /**
     * @param list<array<string, mixed>> $applicationCommands
     * @return list<string>
     */
    private static function transportsOfApplicationCommands(array $applicationCommands): array
    {
        return array_values(array_unique(array_column($applicationCommands, 'transport')));
    }

    /**
     * @param list<ComposableUnit> $units
     * @param array<string, MessageChannelBuilder> $queueChannels
     * @param array<string, array{name: string, queue: string, inputChannel: string, method: string, className: class-string, methodName: string, asynchronous: bool}> $exposedHandlers
     * @return list<object>
     */
    private function applicationExtensions(string $serviceName, array $units, array $queueChannels, array $exposedHandlers): array
    {
        $routes = self::routesToUnits($units);
        $refusals = [];
        foreach ($routes['commandHandlers'] as $routingKey => $handler) {
            $refusals[$routingKey] = "The composable units cannot be registered in service `{$serviceName}`. `command-duplicate`: command `{$routingKey}` has a #[CommandHandler] in this application and is handled by `{$handler}` of unit `{$routes['handlerUnits'][$handler]}`. A command is handled by exactly one handler in the whole service. Remove the #[CommandHandler] here, or remove it from unit `{$routes['handlerUnits'][$handler]}`, print that unit's configuration again with its console command ecotone:composable:config and pass the result to ComposableUnit.";
        }

        return [
            new ComposableBusRouting(
                commandHandlers: $routes['commandHandlers'],
                refusalsWhenHandledHere: $refusals,
                subscriptions: $routes['subscriptions'],
                commandHint: ComposableBusRouting::COMMAND_HINT_IN_THE_APPLICATION,
                queryHint: ComposableBusRouting::QUERY_HINT_IN_THE_APPLICATION,
            ),
            new ComposableParticipantDescription(
                unitName: '',
                queuesOfOtherParticipants: [],
                handlersOfOtherParticipants: $routes['unitHandlers'],
                commandsOfOtherParticipants: array_intersect($routes['commandHandlers'], array_keys($routes['unitHandlers'])),
                unitSubscriptions: array_values(array_filter($routes['subscriptions'], static fn (array $subscription): bool => isset($routes['unitHandlers'][$subscription['handler']]))),
                handlersAUnitReturnsTo: [...$this->handlersAUnitReturnsTo($queueChannels), ...array_column($exposedHandlers, 'queue', 'name')],
                commandsUnitsSend: array_column($exposedHandlers, 'queue', 'name'),
            ),
        ];
    }

    /**
     * @param list<ComposableUnit> $units
     * @return array{commandHandlers: array<string, string>, handlerUnits: array<string, string>, unitHandlers: array<string, array{owner: string, queue: string, transport: string}>, subscriptions: list<array{pattern: string, handler: string}>}
     */
    private static function routesToUnits(array $units): array
    {
        $commandHandlers = [];
        $handlerUnits = [];
        $unitHandlers = [];
        $subscriptions = [];
        foreach ($units as $unit) {
            $unitName = trim((string) json_encode($unit->configuration['unit']), '"');
            foreach ($unit->configuration['handlers'] as $handler => $queue) {
                $handlerUnits[(string) $handler] = $unitName;
                if (is_string($queue)) {
                    $unitHandlers[(string) $handler] = ['owner' => "composable unit `{$unitName}`", 'queue' => $queue, 'transport' => is_string($unit->configuration['transport']) ? $unit->configuration['transport'] : ''];
                }
            }
            foreach ($unit->configuration['commands'] as $routingKey => $handler) {
                if (is_string($handler) && isset($unit->configuration['handlers'][$handler])) {
                    $commandHandlers[(string) $routingKey] = $handler;
                }
            }
            foreach ($unit->configuration['subscriptions'] as $subscription) {
                if (ComposableRegistration::isPattern($subscription['pattern']) && is_string($subscription['handler']) && isset($unit->configuration['handlers'][$subscription['handler']])) {
                    $subscriptions[] = ['pattern' => $subscription['pattern'], 'handler' => $subscription['handler']];
                }
            }
        }

        return ['commandHandlers' => $commandHandlers, 'handlerUnits' => $handlerUnits, 'unitHandlers' => $unitHandlers, 'subscriptions' => $subscriptions];
    }

    /**
     * @param array<string, MessageChannelBuilder> $queueChannels
     * @return array<string, string>
     */
    private function handlersAUnitReturnsTo(array $queueChannels): array
    {
        $handlersAUnitReturnsTo = [];
        foreach ($this->handlers as $handler) {
            $queue = self::queueAUnitReturnsTo($handler, $queueChannels);
            if ($queue !== null) {
                $handlersAUnitReturnsTo[$handler['name']] = $queue;
            }
        }

        return $handlersAUnitReturnsTo;
    }

    /**
     * @param array<string, MessageChannelBuilder> $queueChannels
     * @param array<string, true> $messageChannels
     * @param list<array<string, mixed>> $applicationCommands
     */
    private function prepareUnit(Configuration $messagingConfiguration, InterfaceToCallRegistry $interfaceToCallRegistry, string $serviceName, string $unitName, array $queueChannels, array $messageChannels, array $applicationCommands): void
    {
        self::refuseUnitNameTheApplicationCannotAddress($unitName);
        $handlers = $this->handlersOfTheUnit(unitName: $unitName, queueChannels: $queueChannels, interfaceToCallRegistry: $interfaceToCallRegistry);
        $toTheApplication = ComposableApplicationCommands::routesTo($applicationCommands);
        self::refuseUnitWithNothingToDo(unitName: $unitName, handlerQueues: $handlers['queues'], applicationCommands: $toTheApplication['commands']);
        self::refuseHandlersOnSeveralTransports($unitName, $handlers['transports']);
        ComposableApplicationCommands::verify(
            serviceName: $serviceName,
            unitName: $unitName,
            unitHandlers: $handlers['methods'],
            unitCommands: $handlers['commands'],
            unitQueues: $this->asynchronousChannels,
            unitTransport: array_key_first($handlers['transports']),
            configurations: $applicationCommands,
        );
        $transport = array_key_first($handlers['transports']) ?? $applicationCommands[0]['transport'];
        $queuesOfTheApplication = array_fill_keys(array_values($toTheApplication['handlers']), 'the service application');
        $queuesOfOtherParticipants = [...$this->queuesOfOtherParticipants($queueChannels, [$transport]), ...array_fill_keys(array_keys($queuesOfTheApplication), true)];
        self::refuseHandlerNamedAsAQueue(unitName: $unitName, handlerMethods: $handlers['methods'], queueChannels: $queueChannels);
        $this->refuseOutputChannelsLeavingTheUnit(unitName: $unitName, queuesOfOtherParticipants: $queuesOfOtherParticipants, messageChannels: [...$messageChannels, ...array_fill_keys(array_keys($toTheApplication['handlers']), true)]);
        $this->refuseGatewaysExpectingAReply(handlerOwners: array_fill_keys(array_keys($toTheApplication['handlers']), 'a command handler of the service application'), wayToContinue: '', code: ComposableErrorCode::GatewayToApplicationExpectsReply);

        self::registerQueuesConsumedElsewhere(messagingConfiguration: $messagingConfiguration, refusal: "The commands of the service application cannot be registered in composable unit `{$unitName}`", queueChannels: $queueChannels, queueOwners: $queuesOfTheApplication, transport: $transport);
        self::registerOutboundRoutes(
            messagingConfiguration: $messagingConfiguration,
            handlerQueues: $toTheApplication['handlers'],
            queueOwners: $queuesOfTheApplication,
            wayBack: [...$handlers['queues'], ...$toTheApplication['handlers']],
            queues: array_fill_keys([...array_keys($queuesOfOtherParticipants), ...array_keys($this->asynchronousChannels)], true),
            handlersOnNoSingleQueue: [],
        );
        self::registerBridgesToEventHandlers($messagingConfiguration, $handlers['eventHandlerChannels']);
        self::registerConsoleCommand(
            messagingConfiguration: $messagingConfiguration,
            interfaceToCallRegistry: $interfaceToCallRegistry,
            className: ComposableConsoleCommands::class,
            arguments: [self::configurationJsonOf(serviceName: $serviceName, unitName: $unitName, transport: $transport, handlers: $handlers)],
            description: 'Prints the configuration of this composable unit as JSON: its service, its name, the queue each handler sits on, the commands it handles and the events it subscribes to. Pass it to ComposableUnit::fromJson() in the service application',
        );
        self::registerQueuesOfOtherParticipants($messagingConfiguration, array_keys($queuesOfOtherParticipants));
        $this->registerGatheredReturn(messagingConfiguration: $messagingConfiguration, interfaceToCallRegistry: $interfaceToCallRegistry, queuesOfOtherParticipants: $queuesOfOtherParticipants);
        $this->registerInboundGuard(
            messagingConfiguration: $messagingConfiguration,
            interfaceToCallRegistry: $interfaceToCallRegistry,
            participant: "composable unit `{$unitName}`",
            exportedHandlers: $handlers['exported'],
            privateHandlers: [],
            queuesOfOtherParticipants: $queuesOfOtherParticipants,
            handlersRunningInProcess: [],
        );
    }

    private static function refuseUnitNameTheApplicationCannotAddress(string $unitName): void
    {
        if (! ComposableRegistration::isName($unitName)) {
            throw ConfigurationException::create("EcotoneLite::composableUnit() was given the unit name `{$unitName}`, which cannot name a unit: it is the name the service application knows this unit by. Use letters, digits, `_`, `.`, `:` and `-`, as in EcotoneLite::composableUnit('printer', ...).", ComposableErrorCode::UnitNameInvalid);
        }
    }

    /**
     * @param array<string, MessageChannelBuilder> $queueChannels
     * @return array{methods: array<string, string>, queues: array<string, string>, commands: array<string, string>, subscriptions: list<array{pattern: ?string, handler: string}>, exported: array<string, array<string, string>>, eventHandlerChannels: array<string, string>, transports: array<string, list<string>>}
     */
    private function handlersOfTheUnit(string $unitName, array $queueChannels, InterfaceToCallRegistry $interfaceToCallRegistry): array
    {
        $handlerQueues = [];
        $handlerMethods = [];
        $commands = [];
        $subscriptions = [];
        $exportedHandlers = [];
        $eventHandlerChannels = [];
        $transports = [];
        foreach ($this->handlers as $handler) {
            $queue = $this->queueOfAUnitHandler(unitName: $unitName, handler: $handler, queueChannels: $queueChannels, interfaceToCallRegistry: $interfaceToCallRegistry);
            $name = $handler['name'];
            if (isset($handlerMethods[$name])) {
                if ($handler['kind'] === 'command' && isset($commands[$name]) && str_starts_with($handlerMethods[$name], $handler['className'] . '::')) {
                    continue;
                }

                throw ConfigurationException::create("Handlers {$handlerMethods[$name]} and {$handler['method']} of composable unit `{$unitName}` both have the name `{$name}`. The service application addresses a handler by its name, so a name belongs to exactly one handler. Give one of them another routing key, endpointId or inputChannelName.", ComposableErrorCode::HandlerNameUsedTwiceInUnit);
            }
            $handlerMethods[$name] = $handler['method'];
            $handlerQueues[$name] = $queue;
            $transports[self::transportOf($queueChannels[$queue])][] = $queue;
            $exportedHandlers[$queue][$name] = $handler['inputChannel'];
            if ($handler['kind'] === 'command') {
                $commands[$name] = $name;
            } elseif ($handler['kind'] === 'event') {
                $subscriptions[] = ['pattern' => $handler['pattern'], 'handler' => $name];
                $eventHandlerChannels[$name] = $handler['inputChannel'];
            } elseif ($handler['kind'] === 'projection') {
                foreach (array_unique($handler['projectedEvents']) as $eventName) {
                    $subscriptions[] = ['pattern' => $eventName, 'handler' => $name];
                }
                $eventHandlerChannels[$name] = $handler['inputChannel'];
            }
        }

        return [
            'methods' => $handlerMethods,
            'queues' => $handlerQueues,
            'commands' => $commands,
            'subscriptions' => $subscriptions,
            'exported' => $exportedHandlers,
            'eventHandlerChannels' => $eventHandlerChannels,
            'transports' => $transports,
        ];
    }

    /**
     * @param array<string, string> $handlerQueues
     * @param array<string, string> $applicationCommands
     */
    private static function refuseUnitWithNothingToDo(string $unitName, array $handlerQueues, array $applicationCommands): void
    {
        if ($handlerQueues === [] && $applicationCommands === []) {
            throw ConfigurationException::create("Composable unit `{$unitName}` has no handler, so the service application has nothing to send it. Add a #[CommandHandler], #[EventHandler] or #[InternalHandler] with #[Asynchronous] to the classes passed to EcotoneLite::composableUnit(). A unit that only sends commands to the service application needs those commands: pass them as ApplicationCommands.", ComposableErrorCode::UnitWithoutHandler);
        }
    }

    /**
     * @param array<string, list<string>> $transports
     */
    private static function refuseHandlersOnSeveralTransports(string $unitName, array $transports): void
    {
        if (count($transports) > 1) {
            throw ConfigurationException::create("Composable unit `{$unitName}` has handlers on queue channels of " . implode(' and ', array_map(static fn (string $transport, array $queues): string => "`{$transport}` (" . implode(', ', array_unique($queues)) . ')', array_keys($transports), $transports)) . ', and a service has one transport. Register every queue channel of the unit on the same transport.', ComposableErrorCode::UnitHandlersOnSeveralTransports);
        }
    }

    /**
     * @param array<string, string> $handlerMethods
     * @param array<string, MessageChannelBuilder> $queueChannels
     */
    private static function refuseHandlerNamedAsAQueue(string $unitName, array $handlerMethods, array $queueChannels): void
    {
        foreach ($handlerMethods as $name => $method) {
            if (isset($queueChannels[$name])) {
                throw ConfigurationException::create("Handler {$method} of composable unit `{$unitName}` has the name `{$name}`, and `{$name}` is also a queue channel registered in this unit. A routing slip is a list of names, so a name is either a handler or a queue, never both. Rename the handler's routing key, endpointId or inputChannelName, or the queue channel.", ComposableErrorCode::HandlerNamedAsQueueChannel);
            }
        }
    }

    /**
     * @param array<string, true> $queuesOfOtherParticipants
     * @param array<string, true> $messageChannels
     */
    private function refuseOutputChannelsLeavingTheUnit(string $unitName, array $queuesOfOtherParticipants, array $messageChannels): void
    {
        foreach ($this->outputChannels as $outputChannel => $declaredBy) {
            if (isset($queuesOfOtherParticipants[$outputChannel])) {
                throw ConfigurationException::create("Composable unit `{$unitName}` sends to `{$outputChannel}` from an outputChannelName, a gateway or a scheduled method, and `{$outputChannel}` is the queue of another participant of the service. A unit starts nothing outside itself: it returns a result, which follows the routing slip the service application wrote. Remove the output channel and return the result from the handler; in the service application, continue with it in an #[Orchestrator] returning the handler of this unit followed by a handler of the application. To send a command to the service application from here, expose its handler there with ExposedCommandHandler and pass the printed output to ApplicationCommands in this unit.", ComposableErrorCode::UnitSendsToQueueOfAnotherParticipant);
            }
            if (! isset($this->inputChannels[$outputChannel]) && ! isset($messageChannels[$outputChannel]) && ! str_starts_with($declaredBy, 'Ecotone\\')) {
                throw ConfigurationException::create("{$declaredBy} of composable unit `{$unitName}` sends to `{$outputChannel}`, and this unit has no handler and no message channel of that name, so the message would be lost. When `{$outputChannel}` is a handler of the service application or of another unit: a unit starts nothing outside itself, it returns a result, which follows the routing slip the service application wrote. Remove the output channel and return the result from the handler; in the service application, continue with it in an #[Orchestrator] returning the handler of this unit followed by `{$outputChannel}`. To send a command to the service application from here, expose its handler there with ExposedCommandHandler and pass the printed output to ApplicationCommands in this unit. When `{$outputChannel}` is a step of this unit, add the handler to the classes passed to EcotoneLite::composableUnit(), for example #[Asynchronous('{$unitName}')] #[InternalHandler('{$outputChannel}')].", ComposableErrorCode::UnitOutputChannelUnknown);
            }
        }
    }

    /**
     * @param array<string, string> $eventHandlerChannels
     */
    private static function registerBridgesToEventHandlers(Configuration $messagingConfiguration, array $eventHandlerChannels): void
    {
        foreach ($eventHandlerChannels as $name => $inputChannel) {
            $messagingConfiguration->registerMessageHandler(
                BridgeBuilder::create()
                    ->withInputChannelName((string) $name)
                    ->withOutputMessageChannel($inputChannel)
            );
        }
    }

    /**
     * @param array{methods: array<string, string>, queues: array<string, string>, commands: array<string, string>, subscriptions: list<array{pattern: ?string, handler: string}>, exported: array<string, array<string, string>>, eventHandlerChannels: array<string, string>, transports: array<string, list<string>>} $handlers
     */
    private static function configurationJsonOf(string $serviceName, string $unitName, string $transport, array $handlers): string
    {
        $handlerQueues = $handlers['queues'];
        $commands = $handlers['commands'];
        $subscriptions = $handlers['subscriptions'];
        ksort($handlerQueues, SORT_STRING);
        ksort($commands, SORT_STRING);
        usort($subscriptions, static fn (array $left, array $right): int => [$left['pattern'], $left['handler']] <=> [$right['pattern'], $right['handler']]);

        return json_encode([
            'unitVersion' => ComposableRegistration::VERSION,
            'service' => $serviceName,
            'unit' => $unitName,
            'transport' => $transport,
            'handlers' => (object) $handlerQueues,
            'commands' => (object) $commands,
            'subscriptions' => $subscriptions,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, MessageChannelBuilder> $queueChannels
     * @param list<array<string, mixed>> $units
     * @param list<ExposedCommandHandler> $exposures
     */
    private function prepareApplication(Configuration $messagingConfiguration, InterfaceToCallRegistry $interfaceToCallRegistry, string $serviceName, array $queueChannels, array $units, array $exposures): void
    {
        $exposedHandlers = $this->exposedHandlers(messagingConfiguration: $messagingConfiguration, interfaceToCallRegistry: $interfaceToCallRegistry, serviceName: $serviceName, queueChannels: $queueChannels, exposures: $exposures);
        $handlers = $this->exportedHandlersOfTheApplication($queueChannels, $exposedHandlers);
        ComposableRegistration::verify(
            serviceName: $serviceName,
            applicationHandlers: $handlers['methods'],
            applicationQueues: [...array_column($exposedHandlers, 'method', 'queue'), ...$this->asynchronousChannels],
            applicationTransports: $exposedHandlers === [] ? self::transportsOf($queueChannels) : [self::transportOf($queueChannels[$exposedHandlers[array_key_first($exposedHandlers)]['queue']])],
            units: $units,
        );

        $unitQueues = self::queuesOfUnits($units);
        if ($units !== []) {
            self::registerQueuesConsumedElsewhere(messagingConfiguration: $messagingConfiguration, refusal: "The composable units cannot be registered in service `{$serviceName}`", queueChannels: $queueChannels, queueOwners: $unitQueues, transport: $units[0]['transport']);
            self::registerQueuesOfOtherParticipants($messagingConfiguration, array_keys($unitQueues));
        }
        $handlersOfUnits = array_reduce($units, static fn (array $handlersOfUnits, array $unit): array => $handlersOfUnits + $unit['handlers'], []);
        $this->refuseGatewaysExpectingAReply(handlerOwners: array_map(static fn (string $queue): string => "a handler of {$unitQueues[$queue]}", $handlersOfUnits), wayToContinue: ', or continue with the result in a handler of this application: an #[Orchestrator] returning `%s` followed by that handler', code: ComposableErrorCode::GatewayToUnitExpectsReply);
        self::registerOutboundRoutes(
            messagingConfiguration: $messagingConfiguration,
            handlerQueues: $handlersOfUnits,
            queueOwners: $unitQueues,
            wayBack: [...$handlers['exportedQueues'], ...$handlersOfUnits],
            queues: array_fill_keys([...array_keys($unitQueues), ...array_keys($this->asynchronousChannels), ...array_column($exposedHandlers, 'queue')], true),
            handlersOnNoSingleQueue: $handlers['onNoSingleQueue'],
        );
        if ($handlers['exported'] !== []) {
            $this->registerInboundGuard(
                messagingConfiguration: $messagingConfiguration,
                interfaceToCallRegistry: $interfaceToCallRegistry,
                participant: "service application `{$serviceName}`",
                exportedHandlers: array_map(static fn (array $handlersOfTheQueue): array => [...$handlersOfTheQueue, DistributedBusHeader::DISTRIBUTED_ROUTING_SLIP_VALUE => DistributedBusHeader::DISTRIBUTED_ROUTING_SLIP_VALUE], $handlers['exported']),
                privateHandlers: array_diff_key($handlers['methods'], $handlers['exportedQueues']),
                queuesOfOtherParticipants: array_fill_keys(array_keys($unitQueues), true),
                handlersRunningInProcess: array_fill_keys(array_column(array_filter($exposedHandlers, static fn (array $exposed): bool => ! $exposed['asynchronous']), 'name'), true),
            );
        }
    }

    /**
     * @param array<string, MessageChannelBuilder> $queueChannels
     * @param list<ExposedCommandHandler> $exposures
     * @return array<string, array{name: string, queue: string, inputChannel: string, method: string, className: class-string, methodName: string, asynchronous: bool}>
     */
    private function exposedHandlers(Configuration $messagingConfiguration, InterfaceToCallRegistry $interfaceToCallRegistry, string $serviceName, array $queueChannels, array $exposures): array
    {
        if ($exposures === []) {
            return [];
        }
        ComposableExposedHandlers::verify(serviceName: $serviceName, exposures: $exposures, handlers: $this->handlers, transportsOfQueues: array_map(self::transportOf(...), $queueChannels));
        $exposedHandlers = ComposableExposedHandlers::resolve($exposures, $this->handlers);
        foreach ($exposedHandlers as $endpointId => $exposed) {
            self::verifyTheMessageCanBeDecoded(
                handlerDescription: "Command handler {$exposed['method']} (endpointId `{$endpointId}`) is exposed by service application `{$serviceName}` and",
                sender: 'a unit',
                handler: $interfaceToCallRegistry->getFor($exposed['className'], $exposed['methodName']),
                interfaceToCallRegistry: $interfaceToCallRegistry,
                code: ComposableErrorCode::ExposedHandlerMessageTypeUndecodable,
            );
        }
        self::registerConsoleCommand(
            messagingConfiguration: $messagingConfiguration,
            interfaceToCallRegistry: $interfaceToCallRegistry,
            className: ComposableApplicationConsoleCommands::class,
            arguments: [$serviceName, self::transportOf($queueChannels[$exposedHandlers[array_key_first($exposedHandlers)]['queue']]), array_map(static fn (array $exposed): array => ['name' => $exposed['name'], 'queue' => $exposed['queue']], $exposedHandlers)],
            description: 'Prints the command handlers this application exposes to its composable units as JSON: the service, the transport and the queue each command is sent to. Pass it to ApplicationCommands::fromJson() in the unit. Name one of them with --endpointId to print only that one',
        );

        return $exposedHandlers;
    }

    /**
     * @param array<string, MessageChannelBuilder> $queueChannels
     * @param array<string, array{name: string, queue: string, inputChannel: string, method: string, className: class-string, methodName: string, asynchronous: bool}> $exposedHandlers
     * @return array{methods: array<string, string>, exported: array<string, array<string, string>>, exportedQueues: array<string, string>, onNoSingleQueue: array<string, string>}
     */
    private function exportedHandlersOfTheApplication(array $queueChannels, array $exposedHandlers): array
    {
        $handlerMethods = [];
        $exportedHandlers = [];
        $exportedQueues = [];
        $handlersOnNoSingleQueue = [];
        foreach ($this->handlers as $handler) {
            if ($handler['name'] === '' || ! ComposableRegistration::isName($handler['name'])) {
                continue;
            }
            $handlerMethods[$handler['name']] = $handler['method'];
            $queue = $handler['queues'][0] ?? null;
            if (self::queueAUnitReturnsTo($handler, $queueChannels) !== null) {
                $exportedHandlers[$queue][$handler['name']] = $handler['inputChannel'];
                $exportedQueues[$handler['name']] = $queue;
            } elseif (count($handler['queues']) > 1) {
                $handlersOnNoSingleQueue[$handler['name']] = "`{$handler['name']}` is #[Asynchronous] on " . implode(', ', $handler['queues']) . ', and a handler a unit returns a result to sits on exactly one queue. Name one queue channel on that handler, for example #[Asynchronous(\'' . $handler['queues'][array_key_last($handler['queues'])] . '\')] on a queue channel of the transport the units are on';
            } elseif (count($handler['queues']) === 1 && isset($queueChannels[$queue])) {
                $handlersOnNoSingleQueue[$handler['name']] = "`{$handler['name']}` is #[Asynchronous] on `{$queue}`, registered with " . $queueChannels[$queue]::class . ", which is not a queue channel separate applications can share: the participants of a service meet on a message broker or a database each of them connects to, so a unit has no queue to send to. Register the channel as a queue channel of the transport the units are on, for example AmqpBackedMessageChannelBuilder::create('{$queue}'), or SimpleMessageChannelBuilder::createQueueChannel('{$queue}') in tests";
            }
        }

        foreach ($exposedHandlers as $exposed) {
            $exportedHandlers[$exposed['queue']][$exposed['name']] = $exposed['inputChannel'];
            $exportedQueues[$exposed['name']] = $exposed['queue'];
        }

        return ['methods' => $handlerMethods, 'exported' => $exportedHandlers, 'exportedQueues' => $exportedQueues, 'onNoSingleQueue' => $handlersOnNoSingleQueue];
    }

    /**
     * @param array<string, MessageChannelBuilder> $queueChannels
     * @return list<string>
     */
    private static function transportsOf(array $queueChannels): array
    {
        $transports = [];
        foreach ($queueChannels as $channelBuilder) {
            if (self::transportOf($channelBuilder) !== null) {
                $transports[self::transportOf($channelBuilder)] = true;
            }
        }

        return array_keys($transports);
    }

    /**
     * @param list<array<string, mixed>> $units
     * @return array<string, string>
     */
    private static function queuesOfUnits(array $units): array
    {
        $unitQueues = [];
        foreach ($units as $unit) {
            foreach ($unit['handlers'] as $queue) {
                $unitQueues[$queue] = "composable unit `{$unit['unit']}`";
            }
        }

        return $unitQueues;
    }

    /**
     * @param array<string, string> $handlerOwners
     */
    private function refuseGatewaysExpectingAReply(array $handlerOwners, string $wayToContinue, ComposableErrorCode $code): void
    {
        foreach ($handlerOwners as $handler => $owner) {
            if (isset($this->gatewaysExpectingReply[$handler])) {
                throw ConfigurationException::create("Gateway method {$this->gatewaysExpectingReply[$handler]} sends to `{$handler}`, {$owner}, and it declares a return value. Communication between the participants of a service is asynchronous, so the caller never receives a reply. Declare the method as void, or as nullable to always receive null" . sprintf($wayToContinue, $handler) . '.', $code);
            }
        }
    }

    /**
     * @param array<string, string> $handlerQueues
     * @param array<string, string> $queueOwners
     * @param array<string, string> $wayBack
     * @param array<string, true> $queues
     * @param array<string, string> $handlersOnNoSingleQueue
     */
    private static function registerOutboundRoutes(Configuration $messagingConfiguration, array $handlerQueues, array $queueOwners, array $wayBack, array $queues, array $handlersOnNoSingleQueue): void
    {
        foreach ($handlerQueues as $handler => $queue) {
            $messagingConfiguration->registerMessageHandler(
                MessageProcessorActivatorBuilder::create()
                    ->withInputChannelName((string) $handler)
                    ->withOutputMessageChannel($queue)
                    ->chain(new Definition(ComposableOutboundProcessor::class, [(string) $handler, $queueOwners[$queue], $wayBack, $queues, $handlersOnNoSingleQueue, Reference::to(MessageBuilder::class)]))
            );
        }
    }

    /**
     * @param array<string, MessageChannelBuilder> $queueChannels
     * @param list<string> $transportsOfTheUnit
     * @return array<string, true>
     */
    private function queuesOfOtherParticipants(array $queueChannels, array $transportsOfTheUnit): array
    {
        $queuesOfOtherParticipants = [];
        foreach ($queueChannels as $channelName => $channelBuilder) {
            if (count($transportsOfTheUnit) === 1 && ! isset($this->asynchronousChannels[$channelName]) && self::transportOf($channelBuilder) === $transportsOfTheUnit[0]) {
                $queuesOfOtherParticipants[$channelName] = true;
            }
        }

        return $queuesOfOtherParticipants;
    }

    /**
     * @param array<string, MessageChannelBuilder> $queueChannels
     * @return list<string>
     */
    private function transportTypesOfHandlerQueues(array $queueChannels): array
    {
        $transportTypes = [];
        foreach ($this->handlers as $handler) {
            foreach ($handler['queues'] as $queue) {
                if (isset($queueChannels[$queue]) && self::transportOf($queueChannels[$queue]) !== null) {
                    $transportTypes[self::transportOf($queueChannels[$queue])] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($transportTypes));
    }

    /**
     * @param array{kind: string, name: string, method: string, className: class-string, methodName: string, inputChannel: string, pattern: ?string, queues: list<string>, endpointIds: list<string>, projectedEvents: list<?string>} $handler
     * @param array<string, MessageChannelBuilder> $queueChannels
     */
    private static function queueAUnitReturnsTo(array $handler, array $queueChannels): ?string
    {
        if ($handler['kind'] === 'projection' || $handler['name'] === '' || ! ComposableRegistration::isName($handler['name']) || count($handler['queues']) !== 1) {
            return null;
        }
        $queue = $handler['queues'][0];

        return isset($queueChannels[$queue]) && self::transportOf($queueChannels[$queue]) !== null ? $queue : null;
    }

    /**
     * @param array{kind: string, name: string, method: string, className: class-string, methodName: string, inputChannel: string, pattern: ?string, queues: list<string>, endpointIds: list<string>, projectedEvents: list<?string>} $handler
     * @param array<string, MessageChannelBuilder> $queueChannels
     */
    private function queueOfAUnitHandler(string $unitName, array $handler, array $queueChannels, InterfaceToCallRegistry $interfaceToCallRegistry): string
    {
        $method = $handler['method'];
        if ($handler['kind'] === 'command' && $handler['name'] === '') {
            throw ConfigurationException::create("Command handler {$method} of composable unit `{$unitName}` has no routing key, so the service application has no name to send its command by: a class name does not exist in another application. Give it one, as in #[CommandHandler('ticket.print')].", ComposableErrorCode::UnitCommandHandlerWithoutRoutingKey);
        }
        if ($handler['kind'] === 'event' && ($handler['name'] === '' || $handler['pattern'] === null)) {
            throw ConfigurationException::create("Event handler {$method} of composable unit `{$unitName}` needs the event name it listens to and an endpointId, which becomes the name the service application delivers the event to: a class name does not exist in another application. Declare both, as in #[EventHandler('order.was_placed', endpointId: 'printer.whenOrderWasPlaced')], or type the first parameter with an event class carrying #[NamedEvent] and declare the endpointId.", ComposableErrorCode::UnitEventHandlerWithoutNameOrEndpointId);
        }
        if ($handler['kind'] === 'event' && ! ComposableRegistration::isPattern($handler['pattern'])) {
            throw ConfigurationException::create("Event handler {$method} of composable unit `{$unitName}` listens to `{$handler['pattern']}`, which is not an event name the service application can publish: a class name or a regular expression does not exist in another application. Listen to the name of the event, with `*` as the only wildcard, as in #[EventHandler('order.*', endpointId: '{$handler['name']}')], and give the event class that name with #[NamedEvent('order.was_placed')].", ComposableErrorCode::UnitEventHandlerPatternNotPublishable);
        }
        if (! ComposableRegistration::isName($handler['name'])) {
            throw ConfigurationException::create("Handler {$method} of composable unit `{$unitName}` has the name `{$handler['name']}`, which the service application cannot address: a name holds letters, digits, `_`, `.`, `:` and `-` only. Rename the routing key, endpointId or inputChannelName.", ComposableErrorCode::UnitHandlerNameInvalid);
        }
        if ($handler['kind'] === 'projection') {
            self::refuseProjectionAUnitCannotRun(unitName: $unitName, projection: $handler, interfaceToCallRegistry: $interfaceToCallRegistry);
        }
        if ($interfaceToCallRegistry->getFor($handler['className'], $handler['methodName'])->hasAnnotation(Type::object(Distributed::class))) {
            throw ConfigurationException::create("Handler {$method} (`{$handler['name']}`) of composable unit `{$unitName}` is #[Distributed], and a unit receives messages from its own service application only: a Distributed Bus message of another service would be rejected on the queue of the unit. Remove #[Distributed] from it, and receive the message of the other service in a #[Distributed] handler of the service application, which passes it on with an outputChannelName or a command naming `{$handler['name']}`.", ComposableErrorCode::DistributedHandlerInUnit);
        }
        if ($handler['queues'] === []) {
            throw ConfigurationException::create("Handler {$method} (`{$handler['name']}`) of composable unit `{$unitName}` is not asynchronous, and a unit is reached through queues only: the service application could never run it. Add #[Asynchronous('{$unitName}')] to it and register that queue channel, for example AmqpBackedMessageChannelBuilder::create('{$unitName}'). Code that only this unit calls belongs in a plain method or a #[QueryHandler], which stay in process.", ComposableErrorCode::UnitHandlerNotAsynchronous);
        }
        if (count($handler['queues']) > 1) {
            throw ConfigurationException::create("Handler {$method} (`{$handler['name']}`) of composable unit `{$unitName}` is #[Asynchronous] on " . implode(', ', $handler['queues']) . ', and a handler of a unit sits on exactly one queue, the one the service application sends its messages to. Name one queue channel, as in #[Asynchronous(\'' . $handler['queues'][0] . '\')].', ComposableErrorCode::UnitHandlerOnSeveralQueues);
        }
        $queue = $handler['queues'][0];
        if (! isset($queueChannels[$queue])) {
            throw ConfigurationException::create("Handler {$method} (`{$handler['name']}`) of composable unit `{$unitName}` is #[Asynchronous] on `{$queue}`, and no queue channel of that name is registered. Register it, for example AmqpBackedMessageChannelBuilder::create('{$queue}'), or SimpleMessageChannelBuilder::createQueueChannel('{$queue}') in tests.", ComposableErrorCode::UnitHandlerQueueChannelMissing);
        }
        if (self::transportOf($queueChannels[$queue]) === null) {
            throw ConfigurationException::create("Handler {$method} (`{$handler['name']}`) of composable unit `{$unitName}` is #[Asynchronous] on `{$queue}`, registered with " . $queueChannels[$queue]::class . ', which is not a queue channel separate applications can share: the participants of a service meet on a message broker or a database each of them connects to, so the service application has no queue to send to. Register it as a queue channel of the transport the service is on, for example AmqpBackedMessageChannelBuilder::create(\'' . $queue . '\'), or SimpleMessageChannelBuilder::createQueueChannel(\'' . $queue . '\') in tests.', ComposableErrorCode::UnitHandlerQueueOnUnsupportedTransport);
        }
        if ($handler['kind'] === 'projection') {
            return $queue;
        }
        self::verifyTheMessageCanBeDecoded(handlerDescription: "Handler {$method} of composable unit `{$unitName}`", sender: 'the service application', handler: $interfaceToCallRegistry->getFor($handler['className'], $handler['methodName']), interfaceToCallRegistry: $interfaceToCallRegistry, code: ComposableErrorCode::UnitHandlerMessageTypeUndecodable);

        return $queue;
    }

    /**
     * @param array{kind: string, name: string, method: string, className: class-string, methodName: string, inputChannel: string, pattern: ?string, queues: list<string>, endpointIds: list<string>, projectedEvents: list<?string>} $projection
     */
    private static function refuseProjectionAUnitCannotRun(string $unitName, array $projection, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $projectionClass = $interfaceToCallRegistry->getClassDefinitionFor(Type::object($projection['className']));
        $described = "Projection {$projection['className']} of composable unit `{$unitName}`";
        if ($projectionClass->hasClassAnnotation(Type::object(Streaming::class)) || $projectionClass->hasClassAnnotation(Type::object(FromTaggedStream::class))) {
            throw ConfigurationException::create($described . ($projectionClass->hasClassAnnotation(Type::object(Streaming::class)) ? ' is #[Streaming], and a unit runs a projection when an event of the service application triggers it, while a #[Streaming] projection consumes a streaming channel by itself.' : ' is #[FromTaggedStream], and a unit runs a projection when an event of the service application triggers it, while that event does not carry its tags.') . ' Read the events with #[FromStream] or #[FromAggregateStream], add #[Partitioned] to project different aggregates at once, or keep this projection in the service application.', ComposableErrorCode::ProjectionInUnit);
        }
        if ($projection['queues'] === []) {
            throw ConfigurationException::create("{$described} is not asynchronous, and a unit is reached through queues only: the service application could never trigger it. Add #[Asynchronous('{$unitName}')] to the projection class and register that queue channel, for example AmqpBackedMessageChannelBuilder::create('{$unitName}').", ComposableErrorCode::UnitHandlerNotAsynchronous);
        }
        foreach ($projection['projectedEvents'] as $eventName) {
            if (! ComposableRegistration::isPattern($eventName)) {
                throw ConfigurationException::create("{$described} has an event handler for " . ($eventName === null ? 'an event without a name' : "`{$eventName}`, which is not an event name") . ': the service application triggers the projection by the name of the event, and a class name does not exist in another application. Give the event class a name with #[NamedEvent(\'order.was_placed\')], or name the event in the handler, as in #[EventHandler(\'order.was_placed\')].', ComposableErrorCode::UnitEventHandlerPatternNotPublishable);
            }
        }
    }

    /**
     * @return list<array{kind: string, name: string, method: string, className: class-string, methodName: string, inputChannel: string, pattern: ?string, queues: list<string>, endpointIds: list<string>, projectedEvents: list<?string>}>
     */
    private static function handlersOf(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): array
    {
        $handlers = [];
        $aggregateFactories = [];
        $aggregateActions = [];
        $projections = [];
        foreach (self::HANDLER_ATTRIBUTES as $handlerAttribute) {
            foreach ($annotationRegistrationService->findAnnotatedMethods($handlerAttribute) as $registration) {
                if (str_starts_with($registration->getClassName(), 'Ecotone\\')) {
                    continue;
                }
                $annotation = $registration->getAnnotationForMethod();
                if ($annotation instanceof EventHandler && $registration->hasClassAnnotation(Projection::class)) {
                    if (! $registration->hasClassAnnotation(Polling::class)) {
                        $projections[$registration->getClassName()][] = $registration;
                    }

                    continue;
                }
                $queues = [];
                foreach ($registration->hasAnnotation(Asynchronous::class) ? $registration->getAnnotationsByImportanceOrder(Asynchronous::class) : [] as $asynchronous) {
                    $queues = [...$queues, ...$asynchronous->getChannelName()];
                }
                $handler = [
                    'kind' => 'internal',
                    'name' => $annotation instanceof EventHandler ? '' : $annotation->getInputChannelName(),
                    'method' => "{$registration->getClassName()}::{$registration->getMethodName()}",
                    'className' => $registration->getClassName(),
                    'methodName' => $registration->getMethodName(),
                    'inputChannel' => $annotation instanceof EventHandler ? '' : $annotation->getInputChannelName(),
                    'pattern' => null,
                    'queues' => array_values($queues),
                    'endpointIds' => $annotation->isEndpointIdGenerated() ? [] : [$annotation->getEndpointId()],
                    'projectedEvents' => [],
                ];
                if ($annotation instanceof CommandHandler) {
                    $handler['kind'] = 'command';
                    $handler['inputChannel'] = BusRoutingMapBuilder::destinationChannelFor($annotation->getEndpointId());
                } elseif ($annotation instanceof EventHandler) {
                    $handler['kind'] = 'event';
                    $handler['name'] = $annotation->isEndpointIdGenerated() ? '' : $annotation->getEndpointId();
                    $handler['inputChannel'] = BusRoutingMapBuilder::destinationChannelFor($annotation->getEndpointId());
                    $handler['pattern'] = $annotation->listenTo !== ''
                        ? $annotation->listenTo
                        : self::eventNameOfFirstParameter($interfaceToCallRegistry->getFor($registration->getClassName(), $registration->getMethodName()), $interfaceToCallRegistry);
                }
                $isOnAnAggregate = $registration->hasAnnotation(Aggregate::class) && ($annotation instanceof CommandHandler || $annotation instanceof EventHandler);
                $sharedRoute = $handler['kind'] === 'event' ? (string) $handler['pattern'] : $handler['name'];
                if ($isOnAnAggregate && $sharedRoute !== '') {
                    if ($interfaceToCallRegistry->getFor($registration->getClassName(), $registration->getMethodName())->isFactoryMethod()) {
                        $aggregateFactories[$registration->getClassName()][$handler['kind']][$sharedRoute] = true;
                    } else {
                        $aggregateActions[count($handlers)] = $sharedRoute;
                    }
                }
                $handlers[] = $handler;
            }
        }

        $handlersReachedByName = [];
        $endpointIdsReachedThroughAFactory = [];
        foreach ($handlers as $position => $handler) {
            if (! isset($aggregateActions[$position]) || ! isset($aggregateFactories[$handler['className']][$handler['kind']][$aggregateActions[$position]])) {
                $handlersReachedByName[] = $handler;
            } elseif ($handler['kind'] === 'command') {
                $endpointIdsReachedThroughAFactory[$handler['className']][$handler['name']] = [...$endpointIdsReachedThroughAFactory[$handler['className']][$handler['name']] ?? [], ...$handler['endpointIds']];
            }
        }
        foreach ($handlersReachedByName as $position => $handler) {
            if ($handler['kind'] === 'command') {
                $handlersReachedByName[$position]['endpointIds'] = [...$handler['endpointIds'], ...$endpointIdsReachedThroughAFactory[$handler['className']][$handler['name']] ?? []];
            }
        }

        return [...$handlersReachedByName, ...self::projectionsOf($projections, $interfaceToCallRegistry)];
    }

    /**
     * @param array<class-string, list<AnnotatedFinding>> $projections
     * @return list<array{kind: string, name: string, method: string, className: class-string, methodName: string, inputChannel: string, pattern: ?string, queues: list<string>, endpointIds: list<string>, projectedEvents: list<?string>}>
     */
    private static function projectionsOf(array $projections, InterfaceToCallRegistry $interfaceToCallRegistry): array
    {
        $handlers = [];
        foreach ($projections as $className => $eventHandlers) {
            $projectionName = $eventHandlers[0]->getClassAnnotationsWithType(Projection::class)[0]->name;
            $handlers[] = [
                'kind' => 'projection',
                'name' => "projection:{$projectionName}",
                'method' => $className,
                'className' => $className,
                'methodName' => $eventHandlers[0]->getMethodName(),
                'inputChannel' => ProjectingModule::inputChannelForProjectingManager($projectionName),
                'pattern' => null,
                'queues' => $eventHandlers[0]->hasClassAnnotation(Asynchronous::class) ? array_values($eventHandlers[0]->getClassAnnotationsWithType(Asynchronous::class)[0]->getChannelName()) : [],
                'endpointIds' => [],
                'projectedEvents' => array_map(
                    static fn (AnnotatedFinding $eventHandler): ?string => $eventHandler->getAnnotationForMethod()->listenTo !== ''
                        ? $eventHandler->getAnnotationForMethod()->listenTo
                        : self::eventNameOfFirstParameter($interfaceToCallRegistry->getFor($eventHandler->getClassName(), $eventHandler->getMethodName()), $interfaceToCallRegistry),
                    $eventHandlers,
                ),
            ];
        }

        return $handlers;
    }

    /**
     * @return array{array<string, string>, array<string, string>}
     */
    private static function outputChannelsOf(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): array
    {
        $outputChannels = [];
        foreach ([InputOutputEndpointAnnotation::class, EventHandler::class] as $handlerAttribute) {
            foreach ($annotationRegistrationService->findAnnotatedMethods($handlerAttribute) as $registration) {
                if ($registration->getAnnotationForMethod()->getOutputChannelName() !== '') {
                    $outputChannels[$registration->getAnnotationForMethod()->getOutputChannelName()] ??= "{$registration->getClassName()}::{$registration->getMethodName()}";
                }
            }
        }
        foreach ($annotationRegistrationService->findAnnotatedMethods(Scheduled::class) as $registration) {
            if ($registration->getAnnotationForMethod()->requestChannelName !== NullableMessageChannel::CHANNEL_NAME) {
                $outputChannels[$registration->getAnnotationForMethod()->requestChannelName] ??= "{$registration->getClassName()}::{$registration->getMethodName()}";
            }
        }
        $gatewaysExpectingReply = [];
        foreach ($annotationRegistrationService->findAnnotatedMethods(MessageGateway::class) as $registration) {
            $requestChannel = $registration->getAnnotationForMethod()->requestChannel;
            $outputChannels[$requestChannel] ??= "{$registration->getClassName()}::{$registration->getMethodName()}";
            $gateway = $interfaceToCallRegistry->getFor($registration->getClassName(), $registration->getMethodName());
            if ($gateway->canReturnValue() && ! $gateway->canItReturnNull()) {
                $gatewaysExpectingReply[$requestChannel] = "{$registration->getClassName()}::{$registration->getMethodName()}";
            }
        }

        return [$outputChannels, $gatewaysExpectingReply];
    }

    /**
     * @return array<string, true>
     */
    private static function inputChannelsOf(AnnotationFinder $annotationRegistrationService): array
    {
        $inputChannels = [NullableMessageChannel::CHANNEL_NAME => true];
        foreach ($annotationRegistrationService->findAnnotatedMethods(EndpointAnnotation::class) as $registration) {
            $inputChannels[$registration->getAnnotationForMethod()->getInputChannelName()] = true;
        }

        return $inputChannels;
    }

    /**
     * @return array<string, string>
     */
    private static function asynchronousChannelsOf(AnnotationFinder $annotationRegistrationService): array
    {
        $asynchronousChannels = [];
        foreach ($annotationRegistrationService->findAnnotatedMethods(Asynchronous::class) as $registration) {
            foreach ($registration->getAnnotationForMethod()->getChannelName() as $asynchronousChannel) {
                $asynchronousChannels[$asynchronousChannel] = "{$registration->getClassName()}::{$registration->getMethodName()}";
            }
        }
        foreach ($annotationRegistrationService->findAnnotatedClasses(Asynchronous::class) as $asynchronousClass) {
            foreach ($annotationRegistrationService->getAttributeForClass($asynchronousClass, Asynchronous::class)->getChannelName() as $asynchronousChannel) {
                $asynchronousChannels[$asynchronousChannel] = $asynchronousClass;
            }
        }

        foreach ([ProjectionBackfill::class, ProjectionRebuild::class] as $operation) {
            foreach ($annotationRegistrationService->findAnnotatedClasses($operation) as $projectionClass) {
                $attribute = $annotationRegistrationService->getAttributeForClass($projectionClass, $operation);
                foreach (array_filter([$attribute->asyncChannelName, $attribute->batchCompletionChannelName]) as $asynchronousChannel) {
                    $asynchronousChannels[$asynchronousChannel] ??= $projectionClass;
                }
            }
        }

        return $asynchronousChannels;
    }

    /**
     * @return list<string>
     */
    private static function gatheringSplitterChannelsOf(AnnotationFinder $annotationRegistrationService): array
    {
        $channels = [];
        foreach ($annotationRegistrationService->findAnnotatedMethods(Splitter::class) as $registration) {
            if ($registration->getAnnotationForMethod()->gatherChannelName !== '' && ! SplitterModule::isStacked($registration)) {
                $channels[$registration->getAnnotationForMethod()->getInputChannelName()] = true;
            }
        }
        foreach ([CommandHandler::class, EventHandler::class, InternalHandler::class] as $handlerAttribute) {
            foreach ($annotationRegistrationService->findAnnotatedMethods($handlerAttribute) as $registration) {
                if ($registration->hasMethodAnnotation(Splitter::class) && $registration->getMethodAnnotationsWithType(Splitter::class)[0]->gatherChannelName !== '') {
                    $channels[SplitterModule::outputChannelOf($registration)] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($channels));
    }

    /**
     * @param array<object> $extensionObjects
     */
    private static function serviceNameOf(array $extensionObjects): string
    {
        $serviceName = ExtensionObjectResolver::resolveUnique(className: ServiceConfiguration::class, extensionObjects: $extensionObjects, default: ServiceConfiguration::createWithDefaults())->serviceName;
        if ($serviceName === ServiceConfiguration::DEFAULT_SERVICE_NAME || ! ComposableRegistration::isName($serviceName)) {
            throw ConfigurationException::create("The service name `{$serviceName}` cannot name a service built from composable units: the service application and every unit carry the same name, and it is how they tell they belong together. Set it in each of them with ServiceConfiguration::createWithDefaults()->withServiceName('ticketing'), using letters, digits, `_`, `.`, `:` and `-`.", ComposableErrorCode::ServiceNameInvalid);
        }

        return $serviceName;
    }

    /**
     * @param array<object> $extensionObjects
     * @return array<string, MessageChannelBuilder>
     */
    private static function queueChannelsOf(array $extensionObjects): array
    {
        $queueChannels = [];
        foreach (ExtensionObjectResolver::resolve(MessageChannelBuilder::class, $extensionObjects) as $channelBuilder) {
            if ($channelBuilder->isPollable()) {
                $queueChannels[$channelBuilder->getMessageChannelName()] = $channelBuilder;
            }
        }

        return $queueChannels;
    }

    private static function transportOf(MessageChannelBuilder $channelBuilder): ?string
    {
        if (! $channelBuilder instanceof TransportTypedMessageChannelBuilder) {
            return null;
        }
        $transport = str_replace('_', '-', $channelBuilder->transportType());

        return in_array($transport, self::TRANSPORTS_OF_ONE_APPLICATION, true) ? null : $transport;
    }

    /**
     * @param class-string $className
     * @param list<mixed> $arguments
     */
    private static function registerConsoleCommand(Configuration $messagingConfiguration, InterfaceToCallRegistry $interfaceToCallRegistry, string $className, array $arguments, string $description): void
    {
        $messagingConfiguration->registerServiceDefinition($className, new Definition($className, $arguments));
        [$messageHandlerBuilder, $consoleCommandConfiguration] = ConsoleCommandModule::prepareConsoleCommandForReference(
            reference: new Reference($className),
            interfaceToCallReference: new InterfaceToCallReference($className, 'config'),
            commandName: 'ecotone:composable:config',
            interfaceToCallRegistry: $interfaceToCallRegistry,
            description: $description,
        );
        $messagingConfiguration
            ->registerMessageHandler($messageHandlerBuilder)
            ->registerConsoleCommand($consoleCommandConfiguration);
    }

    /**
     * @param array<string, MessageChannelBuilder> $queueChannels
     * @param array<string, string> $queueOwners
     */
    private static function registerQueuesConsumedElsewhere(Configuration $messagingConfiguration, string $refusal, array $queueChannels, array $queueOwners, string $transport): void
    {
        foreach ($queueOwners as $queue => $owner) {
            if (! isset($queueChannels[$queue]) && $transport === self::IN_MEMORY_TRANSPORT) {
                $messagingConfiguration->registerMessageChannel(SimpleMessageChannelBuilder::createQueueChannel($queue));
            } elseif (! isset($queueChannels[$queue])) {
                $messagingConfiguration->registerMessageChannel(self::channelOnAConnectionRegisteredHere(refusal: $refusal, queueChannels: $queueChannels, owner: $owner, queue: $queue, transport: $transport));
            } elseif (self::transportOf($queueChannels[$queue]) !== $transport) {
                throw ConfigurationException::create("{$refusal}. `transport-mismatch`: {$owner} listens on queue `{$queue}` over `{$transport}`, and the message channel `{$queue}` registered in this application is " . $queueChannels[$queue]::class . ". Return the message channel builder {$owner} registers for `{$queue}` from a #[ServiceContext] method of this application instead.", ComposableErrorCode::UnitTransportMismatch);
            }
        }
    }

    /**
     * @param array<string, MessageChannelBuilder> $queueChannels
     */
    private static function channelOnAConnectionRegisteredHere(string $refusal, array $queueChannels, string $owner, string $queue, string $transport): MessageChannelBuilder
    {
        foreach ($queueChannels as $channelBuilder) {
            if ($channelBuilder instanceof MessageChannelBuilderOnSameConnection && self::transportOf($channelBuilder) === $transport) {
                return $channelBuilder->forSendOnlyChannelOnSameConnection($queue);
            }
        }

        throw ConfigurationException::create("{$refusal}. " . ucfirst($owner) . " listens on queue `{$queue}` over `{$transport}`, and this application has no message channel of that name: a `{$transport}` channel cannot be derived from another one, because it needs its own settings. Return the message channel builder {$owner} registers for `{$queue}` from a #[ServiceContext] method of this application too, with the same settings.", ComposableErrorCode::UnitQueueChannelNotRegistered);
    }

    /**
     * @param list<string> $queues
     */
    private static function registerQueuesOfOtherParticipants(Configuration $messagingConfiguration, array $queues): void
    {
        foreach ($queues as $queue) {
            $wireMessage = ComposableWireMessage::class . '.' . $queue;
            $messagingConfiguration->registerMessageChannelConsumedElsewhere($queue);
            $messagingConfiguration->registerServiceDefinition($wireMessage, new Definition(ComposableWireMessage::class, [$queue, Reference::to(MessageBuilder::class), Reference::to(ConversionService::REFERENCE_NAME)]));
            $messagingConfiguration->registerChannelInterceptor(SimpleChannelInterceptorBuilder::create($queue, $wireMessage)->withPrecedence(PrecedenceChannelInterceptor::MESSAGE_SERIALIZATION + 1));
        }
    }

    /**
     * @param array<string, true> $queuesOfOtherParticipants
     */
    private function registerGatheredReturn(Configuration $messagingConfiguration, InterfaceToCallRegistry $interfaceToCallRegistry, array $queuesOfOtherParticipants): void
    {
        $messagingConfiguration->registerServiceDefinition(ComposableGatheredReturn::class, new Definition(ComposableGatheredReturn::class, [$queuesOfOtherParticipants, Reference::to(MessageBuilder::class)]));
        foreach ($this->gatheringSplitterChannels as $splitterChannel) {
            $messagingConfiguration->registerChannelInterceptor(SimpleChannelInterceptorBuilder::create($splitterChannel, ComposableGatheredReturn::class));
        }
        $messagingConfiguration->registerBeforeMethodInterceptor(
            MethodInterceptorBuilder::create(
                interceptorReference: Reference::to(ComposableGatheredReturn::class),
                interceptorInterface: $interfaceToCallRegistry->getFor(ComposableGatheredReturn::class, 'continueOnTheWayBack'),
                precedence: Precedence::DEFAULT_PRECEDENCE,
                pointcut: Gathered::class,
            )
        );
    }

    /**
     * @param array<string, array<string, string>> $exportedHandlers
     * @param array<string, string> $privateHandlers
     * @param array<string, true> $queuesOfOtherParticipants
     * @param array<string, true> $handlersRunningInProcess
     */
    private function registerInboundGuard(Configuration $messagingConfiguration, InterfaceToCallRegistry $interfaceToCallRegistry, string $participant, array $exportedHandlers, array $privateHandlers, array $queuesOfOtherParticipants, array $handlersRunningInProcess): void
    {
        $messagingConfiguration->registerServiceDefinition(
            ComposableInboundGuard::class,
            new Definition(ComposableInboundGuard::class, [$participant, $exportedHandlers, $privateHandlers, $queuesOfOtherParticipants, new Reference(AsyncHandlerAnnotationRegistry::class)])
        );
        $messagingConfiguration->registerServiceDefinition(ComposableLocalDelivery::class, new Definition(ComposableLocalDelivery::class, [$participant, Reference::to(MessageBuilder::class)]));
        foreach (array_keys($exportedHandlers) as $queue) {
            $messagingConfiguration->registerChannelInterceptor(SimpleChannelInterceptorBuilder::create($queue, ComposableLocalDelivery::class));
        }
        $messagingConfiguration->registerAroundMethodInterceptor(
            AroundInterceptorBuilder::create(
                referenceName: ComposableInboundGuard::class,
                interfaceToCall: $interfaceToCallRegistry->getFor(ComposableInboundGuard::class, 'checkMessageOfAnotherParticipant'),
                precedence: Precedence::ERROR_CHANNEL_PRECEDENCE + 1,
                pointcut: AsynchronousRunningEndpoint::class,
            )
        );
        $messagingConfiguration->registerServiceDefinition(
            ComposableInboundDispatch::class,
            new Definition(ComposableInboundDispatch::class, [$participant, array_map(static fn (array $handlersOfTheQueue): array => array_diff_key($handlersOfTheQueue, $handlersRunningInProcess), $exportedHandlers), Reference::to(MessageBuilder::class), new Reference(ChannelResolver::class)])
        );
        $messagingConfiguration->registerAroundMethodInterceptor(
            AroundInterceptorBuilder::create(
                referenceName: ComposableInboundDispatch::class,
                interfaceToCall: $interfaceToCallRegistry->getFor(ComposableInboundDispatch::class, 'sendToTheChannelOfAnAsynchronousHandler'),
                precedence: self::INNERMOST_PRECEDENCE,
                pointcut: AsynchronousRunningEndpoint::class,
            )
        );
    }

    private static function verifyTheMessageCanBeDecoded(string $handlerDescription, string $sender, InterfaceToCall $handler, InterfaceToCallRegistry $interfaceToCallRegistry, ComposableErrorCode $code): void
    {
        if ($handler->hasNoParameters() || $handler->getFirstParameter()->isAnnotation() || $handler->getFirstParameter()->isMessage()) {
            return;
        }
        $declared = $handler->getFirstParameter()->getTypeDescriptor();
        $decoded = $declared instanceof UnionType ? $declared->withoutNull() : $declared;
        if (! $decoded->isClassOrInterface()) {
            return;
        }
        if ($decoded === $declared && $decoded->isClassNotInterface() && ! $interfaceToCallRegistry->getClassDefinitionFor($decoded)->isAbstract()) {
            return;
        }

        throw ConfigurationException::create("{$handlerDescription} declares its message as `{$declared->toString()}`, and a message from {$sender} carries no class name, so there is no telling which class to decode it into. Declare one concrete class holding the fields this handler reads, declare `array` or `string` to receive the body without a class, or read only headers with #[Header].", $code);
    }

    private static function eventNameOfFirstParameter(InterfaceToCall $handler, InterfaceToCallRegistry $interfaceToCallRegistry): ?string
    {
        if ($handler->hasNoParameters() || $handler->getFirstParameter()->getTypeDescriptor() instanceof UnionType || ! $handler->getFirstParameter()->getTypeDescriptor()->isClassNotInterface()) {
            return null;
        }

        return $interfaceToCallRegistry->getClassDefinitionFor($handler->getFirstParameter()->getTypeDescriptor())
            ->findSingleClassAnnotation(Type::object(NamedEvent::class))
            ?->getName();
    }
}
