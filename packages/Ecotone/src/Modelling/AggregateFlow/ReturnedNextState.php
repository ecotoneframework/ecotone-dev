<?php

declare(strict_types=1);

namespace Ecotone\Modelling\AggregateFlow;

use function array_filter;
use function array_values;
use function count;

use Ecotone\Api\Attribute\AggregateEvents;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Saga;
use Ecotone\Api\Attribute\Splitter;
use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\Modelling\WithEvents;
use Ecotone\Api\Modelling\WithImmutableEvents;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Handler\ClassDefinition;
use Ecotone\Messaging\Handler\InterfaceToCall;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Modelling\ImmutableEventsProperty;
use Ecotone\Modelling\RepositoryChangingLoadedObject;

use function in_array;

use ReflectionMethod;

use function sprintf;

/**
 * licence Apache-2.0
 */
final class ReturnedNextState
{
    public static function isReturnedBy(InterfaceToCall $handler): bool
    {
        return ! self::isEventSourced($handler)
            && ! $handler->isFactoryMethod()
            && self::possibleNextStatesOf($handler) !== [];
    }

    public static function immutableEventsPropertyOf(ClassDefinition $aggregateClass): ?string
    {
        foreach ($aggregateClass->getProperties() as $property) {
            if ($property->hasAnnotation(Type::attribute(ImmutableEventsProperty::class))) {
                return $property->getName();
            }
        }

        return null;
    }

    /**
     * @param RepositoryChangingLoadedObject[] $repositoriesChangingLoadedObject
     */
    public static function assertCanBeSaved(ClassDefinition $aggregateClass, InterfaceToCallRegistry $interfaceToCallRegistry, array $repositoriesChangingLoadedObject): void
    {
        self::assertImmutableEventsAreRead($aggregateClass);
        self::assertNoEventsMethodBesideImmutableEvents($aggregateClass, $interfaceToCallRegistry);

        foreach (self::handlersReturningNextState($aggregateClass, $interfaceToCallRegistry) as $handler) {
            self::assertRepositoryReplacesLoadedObject(handler: $handler, aggregateClass: $aggregateClass, repositoriesChangingLoadedObject: $repositoriesChangingLoadedObject);
            self::assertNextStateIsTheOnlyResult($handler);
            self::assertReadonly($handler, $aggregateClass);
            self::assertNoSplitter($handler);
            self::assertNoOutputChannel($handler);
            self::assertNoOwnEventsMethod(handler: $handler, aggregateClass: $aggregateClass, interfaceToCallRegistry: $interfaceToCallRegistry);
        }
    }

    public static function assertFactorySharingTheMessageHasNoOutputChannel(InterfaceToCall $factory, string $factoryOutputChannelName, InterfaceToCall $action): void
    {
        if ($factoryOutputChannelName === '' || ! self::isReturnedBy($action)) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s returns the next state of the %s and shares its message with the factory %s, whose output channel `%s` is used for both, so it is unclear what to send there. Remove outputChannelName from the factory and record an event the next step handles (use the %s trait), or give the action its own message.',
            $action,
            self::kindOf($action),
            $factory,
            $factoryOutputChannelName,
            WithImmutableEvents::class,
        ), ModellingErrorCode::NextStateFactorySharingMessageHasOutputChannel);
    }

    /**
     * @return InterfaceToCall[]
     */
    private static function handlersReturningNextState(ClassDefinition $aggregateClass, InterfaceToCallRegistry $interfaceToCallRegistry): array
    {
        $handlers = [];
        foreach ($aggregateClass->getPublicMethodNames() as $methodName) {
            $method = $interfaceToCallRegistry->getFor($aggregateClass->getClassType()->toString(), $methodName);
            if (self::messageHandlerAttributesOf($method) !== [] && self::isReturnedBy($method)) {
                $handlers[] = $method;
            }
        }

        return $handlers;
    }

    /**
     * @return array<CommandHandler|EventHandler>
     */
    private static function messageHandlerAttributesOf(InterfaceToCall $method): array
    {
        return array_values(array_filter(
            $method->getMethodAnnotations(),
            static fn (object $attribute): bool => $attribute instanceof CommandHandler || $attribute instanceof EventHandler,
        ));
    }

    /**
     * @return Type[]
     */
    private static function possibleNextStatesOf(InterfaceToCall $handler): array
    {
        $ownClasses = [
            $handler->getInterfaceName(),
            (new ReflectionMethod($handler->getInterfaceName(), $handler->getMethodName()))->getDeclaringClass()->getName(),
        ];

        return array_values(array_filter(
            $handler->getReturnType()?->getUnionTypes() ?? [],
            static fn (Type $returnType): bool => $returnType->isClassNotInterface() && in_array($returnType->toString(), $ownClasses, true),
        ));
    }

    private static function kindOf(InterfaceToCall $handler): string
    {
        return $handler->hasClassAnnotation(Type::attribute(Saga::class)) ? 'saga' : 'aggregate';
    }

    private static function isEventSourced(InterfaceToCall $handler): bool
    {
        return $handler->hasClassAnnotation(Type::attribute(EventSourcingAggregate::class));
    }

    private static function assertImmutableEventsAreRead(ClassDefinition $aggregateClass): void
    {
        if (self::immutableEventsPropertyOf($aggregateClass) === null) {
            return;
        }

        if ($aggregateClass->hasClassAnnotation(Type::attribute(EventSourcingAggregate::class))) {
            throw ConfigurationException::create(sprintf(
                '%s is event sourced and uses %s, which only state-based aggregates and sagas read. Remove the trait and return the events from the handler as an array.',
                $aggregateClass->getClassType()->toString(),
                WithImmutableEvents::class,
            ), ModellingErrorCode::ImmutableEventsOnEventSourcedAggregate);
        }

        if (! $aggregateClass->isReadonly()) {
            throw ConfigurationException::create(sprintf(
                '%s uses %s, whose recordThat() returns a new object, so its class must be declared readonly. Add the readonly modifier to the class, or use %s, which records the events on $this.',
                $aggregateClass->getClassType()->toString(),
                WithImmutableEvents::class,
                WithEvents::class,
            ), ModellingErrorCode::ImmutableEventsOnNonReadonlyClass);
        }
    }

    private static function assertNoEventsMethodBesideImmutableEvents(ClassDefinition $aggregateClass, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        if (self::immutableEventsPropertyOf($aggregateClass) === null) {
            return;
        }

        foreach ($aggregateClass->getPublicMethodNames() as $methodName) {
            $method = $interfaceToCallRegistry->getFor($aggregateClass->getClassType()->toString(), $methodName);
            if ($methodName === 'recordedEvents' || ! $method->hasMethodAnnotation(Type::attribute(AggregateEvents::class))) {
                continue;
            }

            throw ConfigurationException::create(sprintf(
                '%s is a second #[AggregateEvents] method beside recordedEvents() of %s, and the events of only one of them would be published. Remove the method and record its events with recordThat(), or remove the trait.',
                $method,
                WithImmutableEvents::class,
            ), ModellingErrorCode::ImmutableEventsBesideAnotherAggregateEventsMethod);
        }
    }

    /**
     * @param RepositoryChangingLoadedObject[] $repositoriesChangingLoadedObject
     */
    private static function assertRepositoryReplacesLoadedObject(InterfaceToCall $handler, ClassDefinition $aggregateClass, array $repositoriesChangingLoadedObject): void
    {
        foreach ($repositoriesChangingLoadedObject as $repository) {
            if (! $repository->changesLoadedObjectOf($aggregateClass)) {
                continue;
            }

            throw ConfigurationException::create(sprintf(
                '%1$s returns the next state of the %2$s, which is stored with %3$s. %3$s saves the changes made to the object it loaded and cannot replace it with another one. Return void on a class that is not readonly and change $this instead, or store it elsewhere: %4$s, then use the document store (DbalConfiguration::withDocumentStore(enableDocumentStoreStateStoredRepository: true)) or your own #[Repository].',
                $handler,
                self::kindOf($handler),
                $repository->getStorageName(),
                $repository->howToStoreElsewhere(),
            ), ModellingErrorCode::NextStateRepositoryCannotReplaceLoadedObject);
        }
    }

    private static function assertNextStateIsTheOnlyResult(InterfaceToCall $handler): void
    {
        if (! $handler->canItReturnNull() && count($handler->getReturnType()->getUnionTypes()) === 1) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s may return the next state of the %s or something else, so it is unclear what to save. Return self on every path (return $this keeps the state), or return void on a class that is not readonly and change $this instead.',
            $handler,
            self::kindOf($handler),
        ), ModellingErrorCode::NextStateNotTheOnlyResult);
    }

    private static function assertReadonly(InterfaceToCall $handler, ClassDefinition $aggregateClass): void
    {
        if ($aggregateClass->isReadonly()) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s returns the next state of the %s, so its class must be declared readonly: otherwise the loaded object could be changed too, and it would be unclear which of the two is saved. Add the readonly modifier to the class, or return void on a class that is not readonly and change $this instead.',
            $handler,
            self::kindOf($handler),
        ), ModellingErrorCode::NextStateOnNonReadonlyClass);
    }

    private static function assertNoSplitter(InterfaceToCall $handler): void
    {
        if (! $handler->hasMethodAnnotation(Type::attribute(Splitter::class))) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s returns the next state of the %s and is marked #[Splitter], so there is nothing to split. Remove #[Splitter], or move the split to a handler that does not return self.',
            $handler,
            self::kindOf($handler),
        ), ModellingErrorCode::NextStateWithSplitter);
    }

    private static function assertNoOutputChannel(InterfaceToCall $handler): void
    {
        foreach (self::messageHandlerAttributesOf($handler) as $attribute) {
            if ($attribute->getOutputChannelName() === '') {
                continue;
            }

            throw ConfigurationException::create(sprintf(
                '%s returns the next state of the %s and has the output channel `%s`, so it is unclear what to send there. Remove outputChannelName and record an event the next step handles (use the %s trait), or move the message for `%3$s` to a handler that does not return self.',
                $handler,
                self::kindOf($handler),
                $attribute->getOutputChannelName(),
                WithImmutableEvents::class,
            ), ModellingErrorCode::NextStateWithOutputChannel);
        }
    }

    private static function assertNoOwnEventsMethod(InterfaceToCall $handler, ClassDefinition $aggregateClass, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $eventsMethodName = $aggregateClass->getMethodWithAnnotation(Type::attribute(AggregateEvents::class), $interfaceToCallRegistry);
        if ($eventsMethodName === null || self::immutableEventsPropertyOf($aggregateClass) !== null) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s is an #[AggregateEvents] method of %s returning its next state. A readonly object cannot forget the events it returned, so they would be stored with the state and published again. Remove the method and use the %s trait, whose events Ecotone publishes and leaves out of the stored state.',
            $interfaceToCallRegistry->getFor($aggregateClass->getClassType()->toString(), $eventsMethodName),
            self::kindOf($handler) === 'saga' ? 'a saga' : 'an aggregate',
            WithImmutableEvents::class,
        ), ModellingErrorCode::NextStateWithOwnAggregateEventsMethod);
    }
}
