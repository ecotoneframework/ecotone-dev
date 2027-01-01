<?php

declare(strict_types=1);

namespace Test\Ecotone\Lite;

use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ErrorCode\MessagingSystemErrorCode;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Exception;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class UnknownModulePackageNamesTest extends TestCase
{
    private const AVAILABLE = '`core`, `amqp`, `redis`, `sqs`, `kafka`, `dbal`, `eventSourcing`, `jmsConverter`, `tracing`, `laravel`, `symfony`, `tempest`, `dataProtection`';

    public function test_an_unknown_module_name_is_refused_at_bootstrap(): void
    {
        $this->expectUnknownName();

        EcotoneLite::bootstrap(enabledModules: ['nonsense']);
    }

    public function test_all_unknown_module_names_are_listed_once_at_bootstrap(): void
    {
        $this->expectUnknownNames();

        EcotoneLite::bootstrap(enabledModules: ['asynchronous', ModulePackageList::CORE_PACKAGE, 'Dbal', 'asynchronous']);
    }

    public function test_an_unknown_module_name_is_refused_when_booting_flow_testing(): void
    {
        $this->expectUnknownName();

        EcotoneLite::bootstrapFlowTesting(enabledModules: ['nonsense']);
    }

    public function test_all_unknown_module_names_are_listed_once_when_booting_flow_testing(): void
    {
        $this->expectUnknownNames();

        EcotoneLite::bootstrapFlowTesting(enabledModules: ['asynchronous', ModulePackageList::CORE_PACKAGE, 'Dbal', 'asynchronous']);
    }

    public function test_an_unknown_module_name_is_refused_when_booting_a_composable_unit(): void
    {
        $this->expectUnknownName();

        EcotoneLite::composableUnit('orders', enabledModules: ['nonsense']);
    }

    public function test_all_unknown_module_names_are_listed_once_when_booting_a_composable_unit(): void
    {
        $this->expectUnknownNames();

        EcotoneLite::composableUnit('orders', enabledModules: ['asynchronous', ModulePackageList::CORE_PACKAGE, 'Dbal', 'asynchronous']);
    }

    public function test_an_unknown_module_name_is_refused_when_booting_a_composable_unit_in_flow_testing(): void
    {
        $this->expectUnknownName();

        EcotoneLite::composableUnitFlowTesting('orders', enabledModules: ['nonsense']);
    }

    public function test_all_unknown_module_names_are_listed_once_when_booting_a_composable_unit_in_flow_testing(): void
    {
        $this->expectUnknownNames();

        EcotoneLite::composableUnitFlowTesting('orders', enabledModules: ['asynchronous', ModulePackageList::CORE_PACKAGE, 'Dbal', 'asynchronous']);
    }

    public function test_the_names_of_module_packages_are_accepted_also_of_packages_that_are_not_installed(): void
    {
        $handler = new class () {
            #[QueryHandler('is_running')]
            public function isRunning(): bool
            {
                return true;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler],
            enabledModules: [ModulePackageList::CORE_PACKAGE, ModulePackageList::TEST_PACKAGE, ModulePackageList::REDIS_PACKAGE, ModulePackageList::SQS_PACKAGE],
        );

        self::assertTrue($ecotone->sendQueryWithRouting('is_running'));
    }

    private function expectUnknownName(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode(MessagingSystemErrorCode::UnknownPackageName->value);
        $this->expectExceptionMessage('The module packages to load (`enabledModulePackageNames` in the framework configuration, `enabledModules:` of EcotoneLite) were given `nonsense`, which is not the name of a module package, so it would load nothing. Correct the name or remove it. The packages that can be loaded are: ' . self::AVAILABLE . '. Take the name from ModulePackageList.');
    }

    private function expectUnknownNames(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode(MessagingSystemErrorCode::UnknownPackageName->value);
        $this->expectExceptionMessage('The module packages to load (`enabledModulePackageNames` in the framework configuration, `enabledModules:` of EcotoneLite) were given `asynchronous`, `Dbal`, which are not names of module packages, so they would load nothing. Correct the names or remove them. The packages that can be loaded are: ' . self::AVAILABLE . '. Take the name from ModulePackageList.');
    }
}
