<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Lite\InMemoryPSRContainer;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use Test\Ecotone\Dbal\DbalMessagingTestCase;
use Test\Ecotone\Dbal\Fixture\Calendar\Meeting;

/**
 * @internal
 */
final class DbalConnectionRequirementTest extends TestCase
{
    public function test_throws_configuration_exception_when_dbal_connection_factory_is_not_configured(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("Dbal module requires 'Ecotone\Api\Dbal\DbalConnectionFactory' to be configured");

        EcotoneLite::bootstrap(
            classesToResolve: [Meeting::class],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            namespaces: [],
            environment: 'prod',
        );
    }

    public function test_tenants_registered_under_a_name_of_their_own_are_told_how_to_become_the_missing_default_connection(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("This application registers its tenants as 'tenants'. If what Ecotone stores is to be kept per tenant, such as events and the state of projections, use the tenants as the default connection by leaving the reference name out of MultiTenantConfiguration: MultiTenantConfiguration::create('tenant', [...]). If it is to be shared by all tenants, register the connection they share as the default one.");

        $this->bootstrapWithoutTheDefaultConnection(MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection'], referenceName: 'tenants'));
    }

    public function test_tenants_with_a_fallback_connection_are_told_to_keep_it_when_they_become_the_missing_default_connection(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("leaving the reference name out of MultiTenantConfiguration: MultiTenantConfiguration::createWithDefaultConnection('tenant', [...], 'tenant_a_connection').");

        $this->bootstrapWithoutTheDefaultConnection(MultiTenantConfiguration::createWithDefaultConnection(
            tenantHeaderName: 'tenant',
            tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection'],
            defaultConnectionName: 'tenant_a_connection',
            referenceName: 'tenants',
        ));
    }

    public function test_does_not_throw_when_dbal_connection_factory_is_configured(): void
    {
        $connectionFactory = DbalMessagingTestCase::prepareConnection();

        $ecotone = EcotoneLite::bootstrap(
            classesToResolve: [Meeting::class],
            containerOrAvailableServices: [DbalConnectionFactory::class => $connectionFactory],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            namespaces: [],
            environment: 'prod',
        );

        self::assertNotNull($ecotone);
    }

    public function test_does_not_throw_when_dbal_connection_factory_is_configured_using_container(): void
    {
        $connectionFactory = DbalMessagingTestCase::prepareConnection();

        $ecotone = EcotoneLite::bootstrap(
            classesToResolve: [Meeting::class],
            containerOrAvailableServices: InMemoryPSRContainer::createFromAssociativeArray([DbalConnectionFactory::class => $connectionFactory]),
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            namespaces: [],
            environment: 'prod',
        );

        self::assertNotNull($ecotone);
    }

    private function bootstrapWithoutTheDefaultConnection(MultiTenantConfiguration $multiTenantConfiguration): void
    {
        EcotoneLite::bootstrap(
            classesToResolve: [Meeting::class],
            containerOrAvailableServices: ['tenant_a_connection' => DbalMessagingTestCase::prepareConnection()],
            extensionObjects: [$multiTenantConfiguration],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            namespaces: [],
            environment: 'prod',
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
