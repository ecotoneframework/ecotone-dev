<?php

declare(strict_types=1);

namespace Ecotone\Dbal\DbalTransaction;

use Ecotone\Dbal\Connection\ConnectionUsedByEcotone;
use Ecotone\Messaging\Config\Container\Compiler\CompilerPass;
use Ecotone\Messaging\Config\Container\ContainerBuilder;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Psr\Container\ContainerInterface;

/**
 * licence Apache-2.0
 */
final class AskEveryConnectionForItsTransaction implements CompilerPass
{
    public function process(ContainerBuilder $builder): void
    {
        $connectionsUsedByEcotone = [];
        foreach ($builder->getDefinitions() as $id => $definition) {
            if ($definition instanceof Definition && $definition->getClassName() === ConnectionUsedByEcotone::class) {
                $connectionsUsedByEcotone[] = new Reference($id);
            }
        }

        $builder->replace(TransactionsOnConnections::class, new Definition(TransactionsOnConnections::class, [
            $connectionsUsedByEcotone,
            new Reference(ContainerInterface::class),
            new Reference(LoggingGateway::class),
        ]));
    }
}
