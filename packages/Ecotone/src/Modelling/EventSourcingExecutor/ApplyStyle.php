<?php

declare(strict_types=1);

namespace Ecotone\Modelling\EventSourcingExecutor;

use function array_map;
use function count;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\InitState;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Handler\ClassDefinition;
use Ecotone\Messaging\Handler\InterfaceToCall;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Modelling\AggregateFlow\AggregateVersionProperty;

use function implode;
use function in_array;
use function ltrim;

use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

use function sprintf;

/**
 * licence Apache-2.0
 */
final class ApplyStyle
{
    private function __construct(
        public readonly ?string $initStateMethodName,
    ) {
    }

    public function returnsNextState(): bool
    {
        return $this->initStateMethodName !== null;
    }

    public static function resolveFor(ClassDefinition $classDefinition, InterfaceToCallRegistry $interfaceToCallRegistry): self
    {
        $className = $classDefinition->getClassType()->toString();
        $class = new ReflectionClass($className);

        $applyMethodsReturningNextState = [];
        $applyMethodsChangingTheObject = [];
        foreach ($classDefinition->getPublicMethodNames() as $methodName) {
            $applyMethod = $interfaceToCallRegistry->getFor($className, $methodName);
            if (! $applyMethod->hasMethodAnnotation(Type::object(Apply::class))) {
                continue;
            }

            if ($applyMethod->hasReturnTypeVoid()) {
                $applyMethodsChangingTheObject[] = $applyMethod;

                continue;
            }

            if (! self::returnsItsOwnClass($class->getMethod($methodName), $className)) {
                return new self(null);
            }

            $applyMethodsReturningNextState[] = $applyMethod;
        }

        $initStateMethods = self::initStateMethodsOf($class);

        if ($applyMethodsReturningNextState !== [] && $applyMethodsChangingTheObject !== []) {
            throw ConfigurationException::create(sprintf(
                '%s mixes #[Apply] methods returning the next state (%s) with #[Apply] methods returning void (%s). Use one style for the whole class: every #[Apply] static and returning the next state, or every #[Apply] non-static and void.',
                $className,
                self::namesOf($applyMethodsReturningNextState),
                self::namesOf($applyMethodsChangingTheObject),
            ));
        }

        if (count($initStateMethods) > 1) {
            throw ConfigurationException::create(sprintf(
                '%s declares more than one #[InitState] method (%s). Keep a single one: the state before the first event.',
                $className,
                implode(', ', array_map(static fn (ReflectionMethod $method): string => $method->getName(), $initStateMethods)),
            ));
        }

        if ($applyMethodsReturningNextState === []) {
            if ($initStateMethods !== []) {
                throw ConfigurationException::create(sprintf(
                    '%s::%s is an #[InitState] method, but the #[Apply] methods of %s return void and change the object, which starts from its parameterless constructor. Remove #[InitState], or make every #[Apply] static and return the next state.',
                    $className,
                    $initStateMethods[0]->getName(),
                    $className,
                ));
            }

            return new self(null);
        }

        foreach ($applyMethodsReturningNextState as $applyMethod) {
            if (! $applyMethod->isStaticallyCalled() || ! self::takesTheCurrentStateAsSecondParameter($applyMethod, $className)) {
                throw ConfigurationException::create(sprintf(
                    '%s is an #[Apply] method returning the next state, so it must be static and take the current state as its second parameter: public static function %s(%s $event, self $state): self.',
                    $applyMethod,
                    $applyMethod->getMethodName(),
                    $applyMethod->getInterfaceParameterAmount() > 0 && $applyMethod->getFirstParameter()->isClassOrInterface() ? ltrim($applyMethod->getFirstParameter()->getTypeHint(), '\\') : 'Event',
                ));
            }
        }

        if (! $class->isReadOnly()) {
            throw ConfigurationException::create(sprintf(
                '%s has #[Apply] methods returning the next state, so it must be declared as a readonly class. Add the readonly modifier to the class, or make its #[Apply] methods non-static and void so they change the object instead.',
                $className,
            ));
        }

        if ($initStateMethods === []) {
            throw ConfigurationException::create(sprintf(
                '%s has #[Apply] methods returning the next state, so it must declare the state before the first event: add #[InitState] public static function initialState(): self.',
                $className,
            ));
        }

        $versionProperty = AggregateVersionProperty::resolveFor($classDefinition);
        if ($versionProperty !== null) {
            throw ConfigurationException::create(sprintf(
                '%s has #[Apply] methods returning the next state, so every state is a new readonly object that Ecotone cannot write a version into. Remove the #[Version] property $%s: Ecotone tracks the version of such an aggregate itself.',
                $className,
                $versionProperty->propertyName,
            ));
        }

        $initStateMethod = $initStateMethods[0];
        if (! $initStateMethod->isPublic() || ! $initStateMethod->isStatic() || $initStateMethod->getNumberOfParameters() > 0 || ! self::returnsItsOwnClass($initStateMethod, $className)) {
            throw ConfigurationException::create(sprintf(
                '%s::%s is an #[InitState] method and must be public, static, take no parameters and return its own class: #[InitState] public static function %s(): self.',
                $className,
                $initStateMethod->getName(),
                $initStateMethod->getName(),
            ));
        }

        return new self($initStateMethod->getName());
    }

    public static function assertReturnsVoidOrItsOwnClass(InterfaceToCall $applyMethod): void
    {
        $className = $applyMethod->getInterfaceName();

        if ($applyMethod->hasReturnTypeVoid() || self::returnsItsOwnClass(new ReflectionMethod($className, $applyMethod->getMethodName()), $className)) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s is an #[Apply] method and must return either void, changing the object it is called on, or its own class (self, static or %s), returning the next state.',
            $applyMethod,
            $className,
        ));
    }

    private static function returnsItsOwnClass(ReflectionMethod $method, string $className): bool
    {
        $returnType = $method->getReturnType();

        return $returnType instanceof ReflectionNamedType
            && ! $returnType->allowsNull()
            && in_array(ltrim($returnType->getName(), '\\'), ['self', 'static', $className], true);
    }

    private static function takesTheCurrentStateAsSecondParameter(InterfaceToCall $applyMethod, string $className): bool
    {
        return $applyMethod->getInterfaceParameterAmount() >= 2
            && ltrim($applyMethod->getSecondParameter()->getTypeHint(), '\\') === $className;
    }

    /**
     * @return ReflectionMethod[]
     */
    private static function initStateMethodsOf(ReflectionClass $class): array
    {
        $initStateMethods = [];
        foreach ($class->getMethods() as $method) {
            if ($method->getAttributes(InitState::class) !== []) {
                $initStateMethods[] = $method;
            }
        }

        return $initStateMethods;
    }

    /**
     * @param InterfaceToCall[] $applyMethods
     */
    private static function namesOf(array $applyMethods): string
    {
        return implode(', ', array_map(static fn (InterfaceToCall $applyMethod): string => $applyMethod->getMethodName(), $applyMethods));
    }
}
