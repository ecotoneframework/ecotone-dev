<?php

declare(strict_types=1);

namespace Test\Ecotone\Tempest\Application;

use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Messaging\Handler\DestinationResolutionException;
use Ecotone\Tempest\EcotoneConfig;
use Test\Ecotone\Tempest\EcotoneIntegrationTestCase;
use Test\Ecotone\Tempest\TempestTestModulePackages;

/**
 * licence Apache-2.0
 * @internal
 */
final class CacheClearedUnderRunningApplicationTest extends EcotoneIntegrationTestCase
{
    private string|false $environmentBefore;
    private string $handlers = 'CachePing';

    protected function setUp(): void
    {
        $this->environmentBefore = getenv('APP_ENV');
        putenv('APP_ENV=production');
        parent::setUp();
        $this->console->call('ecotone:cache:clear');
    }

    protected function tearDown(): void
    {
        $this->console->call('ecotone:cache:clear');
        parent::tearDown();
        putenv($this->environmentBefore === false ? 'APP_ENV' : 'APP_ENV=' . $this->environmentBefore);
    }

    protected function ecotoneConfig(): EcotoneConfig
    {
        return new EcotoneConfig(
            namespaces: ["Test\\Ecotone\\Tempest\\Hardening\\Fixture\\{$this->handlers}\\"],
            enabledModulePackageNames: TempestTestModulePackages::all(),
        );
    }

    public function test_cache_cleared_twice_in_one_deploy_keeps_the_running_application_working_and_applies_the_changed_configuration(): void
    {
        $running = $this->bootedWithHandlers('CachePing');
        $this->console->call('ecotone:cache:clear')->assertSuccess();
        $this->bootedWithHandlers('NoHandlers');
        $this->console->call('ecotone:cache:clear')->assertSuccess();
        $reconfigured = $this->bootedWithHandlers('NoHandlers');

        self::assertSame('pong', $running->getCommandBus()->sendWithRouting('hardening.cache.ping'));
        $this->expectException(DestinationResolutionException::class);
        $reconfigured->getCommandBus()->sendWithRouting('hardening.cache.ping');
    }

    private function bootedWithHandlers(string $handlers): ConfiguredMessagingSystem
    {
        $this->handlers = $handlers;
        $this->setupKernel();

        return $this->container->get(ConfiguredMessagingSystem::class);
    }
}
