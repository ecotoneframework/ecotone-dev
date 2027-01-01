<?php

declare(strict_types=1);

namespace Ecotone\SymfonyContainer;

use Ecotone\Api\ErrorCode\MessagingSystemErrorCode;
use Ecotone\Messaging\Config\Container\Compiler\ContainerImplementation;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Psr\Container\ContainerInterface;

/**
 * licence Apache-2.0
 */
final class ExternalReferenceResolver
{
    public const TESTING_ALIAS_PREFIX = 'ecotone.testing.';

    public static function canResolve(ContainerInterface $externalContainer, string $id): bool
    {
        return $externalContainer->has($id) || $externalContainer->has(self::TESTING_ALIAS_PREFIX . $id);
    }

    public static function resolve(ContainerInterface $externalContainer, string $id, int $invalidBehavior): mixed
    {
        if ($externalContainer->has($id)) {
            return $externalContainer->get($id);
        }
        if ($externalContainer->has(self::TESTING_ALIAS_PREFIX . $id)) {
            return $externalContainer->get(self::TESTING_ALIAS_PREFIX . $id);
        }
        if ($invalidBehavior === ContainerImplementation::NULL_ON_INVALID_REFERENCE) {
            return null;
        }

        throw InvalidArgumentException::create("Reference {$id} was not found in definitions", MessagingSystemErrorCode::ExternalReferenceNotFound);
    }
}
