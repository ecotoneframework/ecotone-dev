<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Connection;

use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Dbal\DbalReconnectableConnectionFactory;
use Ecotone\Enqueue\CachedConnectionFactory;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;

/**
 * licence Apache-2.0
 */
final class ConnectionUsedByEcotone
{
    public function __construct(public readonly string $connectionReferenceName)
    {
    }

    public static function registerIn(Configuration $configuration, string $connectionReferenceName): Reference
    {
        self::declareIn($configuration, $connectionReferenceName);

        return CachedConnectionFactory::registerIn(
            configuration: $configuration,
            connectionKey: $connectionReferenceName,
            reconnectableConnectionFactory: self::reconnectable($connectionReferenceName),
        );
    }

    public static function compileIn(MessagingContainerBuilder $builder, string $connectionReferenceName): Reference
    {
        if (! $builder->has(self::serviceId($connectionReferenceName))) {
            $builder->register(self::serviceId($connectionReferenceName), self::declarationOf($connectionReferenceName));
        }

        return CachedConnectionFactory::compileIn(
            builder: $builder,
            connectionKey: $connectionReferenceName,
            reconnectableConnectionFactory: self::reconnectable($connectionReferenceName),
        );
    }

    public static function declareIn(Configuration $configuration, string $connectionReferenceName): void
    {
        $configuration->registerServiceDefinition(self::serviceId($connectionReferenceName), self::declarationOf($connectionReferenceName));
    }

    private static function declarationOf(string $connectionReferenceName): Definition
    {
        return new Definition(self::class, [$connectionReferenceName]);
    }

    private static function reconnectable(string $connectionReferenceName): Definition
    {
        return new Definition(DbalReconnectableConnectionFactory::class, [new Reference($connectionReferenceName), new Reference(EcotoneClockInterface::class)]);
    }

    private static function serviceId(string $connectionReferenceName): string
    {
        return self::class . '.' . $connectionReferenceName;
    }
}
