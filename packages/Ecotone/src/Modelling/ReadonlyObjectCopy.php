<?php

declare(strict_types=1);

namespace Ecotone\Modelling;

use function array_key_exists;

use ReflectionClass;

/**
 * licence Apache-2.0
 */
final class ReadonlyObjectCopy
{
    /**
     * @template T of object
     * @param T $object
     * @param array<string, mixed> $changedProperties
     * @return T
     */
    public static function with(object $object, array $changedProperties): object
    {
        return self::copy(object: $object, changedProperties: $changedProperties, omittedProperty: null);
    }

    /**
     * @template T of object
     * @param T $object
     * @return T
     */
    public static function without(object $object, string $propertyName): object
    {
        return self::copy(object: $object, changedProperties: [], omittedProperty: $propertyName);
    }

    /**
     * @param array<string, mixed> $changedProperties
     */
    private static function copy(object $object, array $changedProperties, ?string $omittedProperty): object
    {
        $copiedClass = new ReflectionClass($object);
        $copy = $copiedClass->newInstanceWithoutConstructor();

        for ($declaringClass = $copiedClass; $declaringClass !== false; $declaringClass = $declaringClass->getParentClass()) {
            foreach ($declaringClass->getProperties() as $property) {
                $propertyName = $property->getName();
                if ($property->isStatic() || $propertyName === $omittedProperty || $property->getDeclaringClass()->getName() !== $declaringClass->getName()) {
                    continue;
                }
                if (array_key_exists($propertyName, $changedProperties)) {
                    $property->setValue($copy, $changedProperties[$propertyName]);
                } elseif ($property->isInitialized($object)) {
                    $property->setValue($copy, $property->getValue($object));
                }
            }
        }

        return $copy;
    }
}
