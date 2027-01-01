<?php

declare(strict_types=1);

namespace Test\Ecotone\Lite;

use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ErrorCode\MessagingSystemErrorCode;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Messaging\Config\ConfigurationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class UnknownModulePackageNamesTest extends TestCase
{
    private const AVAILABLE = '`core`, `amqp`, `redis`, `sqs`, `kafka`, `dbal`, `eventSourcing`, `jmsConverter`, `tracing`, `laravel`, `symfony`, `tempest`, `dataProtection`';

    public static function ways_to_boot_ecotone_lite(): iterable
    {
        yield 'bootstrap' => [static fn (array $enabledModules) => EcotoneLite::bootstrap(enabledModules: $enabledModules)];
        yield 'bootstrapFlowTesting' => [static fn (array $enabledModules) => EcotoneLite::bootstrapFlowTesting(enabledModules: $enabledModules)];
        yield 'composableUnit' => [static fn (array $enabledModules) => EcotoneLite::composableUnit('orders', enabledModules: $enabledModules)];
        yield 'composableUnitFlowTesting' => [static fn (array $enabledModules) => EcotoneLite::composableUnitFlowTesting('orders', enabledModules: $enabledModules)];
    }

    #[DataProvider('ways_to_boot_ecotone_lite')]
    public function test_a_name_that_is_no_module_package_is_refused_at_bootstrap(callable $boot): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(MessagingSystemErrorCode::UnknownPackageName->value);
        $this->expectExceptionMessage('The module packages to load (`enabledModulePackageNames` in the framework configuration, `enabledModules:` of EcotoneLite) were given `nonsense`, which is not the name of a module package, so it would load nothing. Correct the name or remove it. The packages that can be loaded are: ' . self::AVAILABLE . '. Take the name from ModulePackageList.');

        $boot(['nonsense']);
    }

    #[DataProvider('ways_to_boot_ecotone_lite')]
    public function test_every_name_that_is_no_module_package_is_named_once_in_one_refusal(callable $boot): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(MessagingSystemErrorCode::UnknownPackageName->value);
        $this->expectExceptionMessage('The module packages to load (`enabledModulePackageNames` in the framework configuration, `enabledModules:` of EcotoneLite) were given `asynchronous`, `Dbal`, which are not names of module packages, so they would load nothing. Correct the names or remove them. The packages that can be loaded are: ' . self::AVAILABLE . '. Take the name from ModulePackageList.');

        $boot(['asynchronous', ModulePackageList::CORE_PACKAGE, 'Dbal', 'asynchronous']);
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
}
