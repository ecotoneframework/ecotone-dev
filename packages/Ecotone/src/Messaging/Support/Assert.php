<?php

namespace Ecotone\Messaging\Support;

use Ecotone\Api\ErrorCode\ErrorCode;
use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Apache-2.0
 */
class Assert
{
    public static function isTrue(bool $toCheck, string $message, ErrorCode $code, bool $configurationException = false): void
    {
        if (! $toCheck) {
            throw $configurationException ? ConfigurationException::create($message, $code) : InvalidArgumentException::create($message, $code);
        }
    }

    public static function isFalse(bool $toCheck, string $message, ErrorCode $code, bool $configurationException = false): void
    {
        self::isTrue(! $toCheck, $message, $code, $configurationException);
    }

    public static function notNullAndEmpty($valueToCheck, string $exceptionMessage, ErrorCode $code): void
    {
        if (empty($valueToCheck)) {
            throw InvalidArgumentException::create($exceptionMessage, $code);
        }
    }

    public static function keyExists(array $array, $requiredKey, string $exceptionMessage, ErrorCode $code): void
    {
        if (! array_key_exists($requiredKey, $array)) {
            throw InvalidArgumentException::create($exceptionMessage, $code);
        }
    }

    public static function keyNotExists(array $array, $key, string $exceptionMessage, ErrorCode $code): void
    {
        if (array_key_exists($key, $array)) {
            throw InvalidArgumentException::create($exceptionMessage, $code);
        }
    }

    public static function notNull($valueToCheck, string $exceptionMessage, ErrorCode $code): void
    {
        if (is_null($valueToCheck)) {
            throw InvalidArgumentException::create($exceptionMessage, $code);
        }
    }

    public static function null($valueToCheck, string $exceptionMessage, ErrorCode $code): void
    {
        if (! is_null($valueToCheck)) {
            throw InvalidArgumentException::create($exceptionMessage, $code);
        }
    }

    public static function allInstanceOfType(array $arrayToCheck, string $className, ErrorCode $code): void
    {
        foreach ($arrayToCheck as $classToCompare) {
            Assert::isSubclassOf($classToCompare, $className, '', $code);
        }
    }

    public static function allObjects(array $arrayToCheck, string $exceptionMessage, ErrorCode $code): void
    {
        foreach ($arrayToCheck as $potentialObject) {
            if (! is_object($potentialObject)) {
                throw InvalidArgumentException::create($exceptionMessage, $code);
            }
        }
    }

    public static function allStrings(array $arrayToCheck, string $exceptionMessage, ErrorCode $code): void
    {
        foreach ($arrayToCheck as $value) {
            Assert::isTrue(is_string($value), $exceptionMessage, $code);
        }
    }

    public static function isSubclassOf($objectToCheck, string $className, string $message, ErrorCode $code): void
    {
        $classToCheck = get_class($objectToCheck);
        if ($classToCheck !== $className && ! is_subclass_of($objectToCheck, $className)) {
            throw InvalidArgumentException::create("{$message}. Passed argument should be of type {$className} and got {$classToCheck}.", $code);
        }
    }

    public static function isObject($valueToCheck, string $exceptionMessage, ErrorCode $code): void
    {
        if (! is_object($valueToCheck)) {
            throw InvalidArgumentException::create($exceptionMessage, $code);
        }
    }

    public static function isIterable($valueToCheck, string $exceptionMessage, ErrorCode $code): void
    {
        if (! is_iterable($valueToCheck)) {
            throw InvalidArgumentException::create($exceptionMessage, $code);
        }
    }
}
