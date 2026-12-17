<?php

declare(strict_types=1);

namespace Test\Ecotone\Tempest\Application;

use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Handler\DestinationResolutionException;
use Ecotone\Tempest\EcotoneConfig;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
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

    public function test_cleared_cache_leaves_no_container_behind_and_the_next_boot_applies_the_changed_configuration(): void
    {
        $this->bootedWithHandlers('CachePing');
        self::assertNotSame([], $this->cachedFiles());

        $this->console->call('ecotone:cache:clear')->assertSuccess();
        self::assertSame([], $this->cachedFiles());

        $reconfigured = $this->bootedWithHandlers('NoHandlers');
        $this->expectException(DestinationResolutionException::class);
        $reconfigured->getCommandBus()->sendWithRouting('hardening.cache.ping');
    }

    public function test_application_running_while_the_cache_is_cleared_asks_to_be_restarted(): void
    {
        $running = $this->bootedWithHandlers('CachePing');
        $this->bootedWithHandlers('CachePing');
        $this->console->call('ecotone:cache:clear')->assertSuccess();

        $failure = null;
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $running->getCommandBus()->sendWithRouting('hardening.cache.ping');
        } catch (ConfigurationException $failure) {
        } finally {
            restore_error_handler();
        }

        self::assertStringContainsString('Restart the process', (string) $failure?->getMessage());
    }

    public function test_cache_that_lost_files_not_loaded_yet_is_rebuilt_by_the_boot_after_the_failure(): void
    {
        $this->bootedWithHandlers('CachePing');
        $running = $this->bootedWithHandlers('CachePing');
        array_map(unlink(...), array_diff($this->cachedFiles(), get_included_files()));

        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $running->getCommandBus()->sendWithRouting('hardening.cache.ping');
            self::fail();
        } catch (ConfigurationException) {
        } finally {
            restore_error_handler();
        }

        self::assertSame('pong', $this->bootedWithHandlers('CachePing')->getCommandBus()->sendWithRouting('hardening.cache.ping'));
    }

    private function cachedFiles(): array
    {
        $cacheDirectory = sys_get_temp_dir() . '/ecotone_tempest';

        return is_dir($cacheDirectory)
            ? array_map(
                static fn (SplFileInfo $file): string => $file->getPathname(),
                array_values(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cacheDirectory, FilesystemIterator::SKIP_DOTS)))),
            )
            : [];
    }

    private function bootedWithHandlers(string $handlers): ConfiguredMessagingSystem
    {
        $this->handlers = $handlers;
        $this->setupKernel();

        return $this->container->get(ConfiguredMessagingSystem::class);
    }
}
