<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Config;

use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Messaging\Config\BootstrapConfiguration;
use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Apache-2.0
 */
final class DatabaseEventStoreDbalModuleGuard
{
    public static function assertDbalModuleIsEnabled(bool $eventStoreKeptInMemory, BootstrapConfiguration $bootstrapConfiguration): void
    {
        if ($eventStoreKeptInMemory || $bootstrapConfiguration->isModulePackageEnabled(ModulePackageList::DBAL_PACKAGE)) {
            return;
        }

        throw ConfigurationException::create(
            'Event sourcing is configured to store events in the database, but the DBAL module is not enabled. '
            . 'The event stream, projection state and tag tables belong to the DBAL module: without it nothing can create them '
            . '(ecotone:migration:database:setup and $ecotone->setupDatabaseTables() are the DBAL module\'s), '
            . 'so every append and every projection would fail on a missing table. '
            . 'Enable it by adding ModulePackageList::DBAL_PACKAGE to the module packages - '
            . 'EcotoneLite::bootstrap(..., enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE, ...]), '
            . "or 'dbal' in enabledModulePackageNames - the Symfony bundle option, the config/ecotone.php key in Laravel or the EcotoneConfig argument in Tempest. "
            . 'Events are kept in memory only in a flow test that is given no database connection: EcotoneLite::bootstrapFlowTesting() without a DbalConnectionFactory.',
            DbalEventSourcingErrorCode::DbalModuleNotEnabled
        );
    }
}
