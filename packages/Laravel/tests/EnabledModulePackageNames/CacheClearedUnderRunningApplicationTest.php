<?php

declare(strict_types=1);

namespace Test\Ecotone\Laravel\EnabledModulePackageNames;

use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Messaging\Config\ConfigurationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SplFileInfo;
use Test\Ecotone\Laravel\RestoresLaravelHandlers;

/**
 * licence Apache-2.0
 * @internal
 */
#[RunTestsInSeparateProcesses]
final class CacheClearedUnderRunningApplicationTest extends TestCase
{
    use RestoresLaravelHandlers;

    private string $storagePath;

    protected function setUp(): void
    {
        $this->storagePath = sys_get_temp_dir() . '/ecotone_laravel_cache_cleared_under_running/' . uniqid('', true);
        mkdir($this->storagePath . '/framework/cache/data', 0777, true);
        mkdir($this->storagePath . '/framework/views', 0777, true);
        foreach (['APP_CONFIG_CACHE' => 'config.php', 'APP_ROUTES_CACHE' => 'routes.php', 'APP_EVENTS_CACHE' => 'events.php'] as $variable => $file) {
            putenv($variable . '=' . $this->storagePath . '/' . $file);
            $_ENV[$variable] = $_SERVER[$variable] = $this->storagePath . '/' . $file;
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->storagePath);
        foreach (['APP_CONFIG_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE'] as $variable) {
            putenv($variable);
            unset($_ENV[$variable], $_SERVER[$variable]);
        }
    }

    public static function clearCommands(): iterable
    {
        yield 'cache:clear' => ['cache:clear'];
        yield 'optimize:clear' => ['optimize:clear'];
        yield 'config:clear' => ['config:clear'];
        yield 'config:cache' => ['config:cache'];
        yield 'optimize' => ['optimize'];
    }

    #[DataProvider('clearCommands')]
    public function test_cleared_cache_leaves_no_container_behind_and_the_next_boot_applies_the_changed_configuration(string $clearCommand): void
    {
        $running = $this->bootInProductionWith([ModulePackageList::LARAVEL_PACKAGE, ModulePackageList::DBAL_PACKAGE]);
        self::assertNotSame([], $this->cachedContainerFiles());

        $running->make(Kernel::class)->call($clearCommand);
        self::assertSame([], $this->cachedContainerFiles());

        $reconfigured = $this->bootInProductionWith([ModulePackageList::LARAVEL_PACKAGE]);
        self::assertInstanceOf(CommandBus::class, $reconfigured->get(CommandBus::class));
        self::assertFalse($reconfigured->bound(DeadLetterGateway::class));
    }

    #[DataProvider('clearCommands')]
    public function test_application_running_while_the_cache_is_cleared_asks_to_be_restarted(string $clearCommand): void
    {
        $running = $this->bootInProductionWith([ModulePackageList::LARAVEL_PACKAGE, ModulePackageList::DBAL_PACKAGE]);
        $this->bootInProductionWith([ModulePackageList::LARAVEL_PACKAGE, ModulePackageList::DBAL_PACKAGE])->make(Kernel::class)->call($clearCommand);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Restart the process');

        $running->get(DeadLetterGateway::class);
    }

    public function test_application_flushing_its_own_file_cache_leaves_the_cached_container_in_place(): void
    {
        $running = $this->bootInProductionWith([ModulePackageList::LARAVEL_PACKAGE, ModulePackageList::DBAL_PACKAGE]);

        $running->make('cache')->flush();

        self::assertInstanceOf(DeadLetterGateway::class, $running->get(DeadLetterGateway::class));
    }

    public function test_cache_that_lost_files_not_loaded_yet_is_rebuilt_by_the_boot_after_the_failure(): void
    {
        $modules = [ModulePackageList::LARAVEL_PACKAGE, ModulePackageList::DBAL_PACKAGE];
        $this->bootInProductionWith($modules);
        $running = $this->bootInProductionWith($modules);
        array_map(unlink(...), array_diff($this->cachedContainerFiles(), get_included_files()));

        try {
            $running->get(DeadLetterGateway::class);
            self::fail();
        } catch (ConfigurationException) {
        }

        self::assertInstanceOf(DeadLetterGateway::class, $this->bootInProductionWith($modules)->get(DeadLetterGateway::class));
    }

    private function cachedContainerFiles(): array
    {
        $cacheDirectory = $this->storagePath . '/framework/cache/ecotone';

        return is_dir($cacheDirectory)
            ? array_map(static fn (SplFileInfo $file): string => $file->getPathname(), (new Filesystem())->allFiles($cacheDirectory))
            : [];
    }

    private function bootInProductionWith(array $enabledModulePackageNames): Application
    {
        putenv('APP_ENV=production');
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';
        $app = require __DIR__ . '/bootstrap/app.php';
        $app->useStoragePath($this->storagePath);
        $app->afterBootstrapping(
            LoadConfiguration::class,
            fn (Application $app) => $app['config']->set([
                'ecotone.enabledModulePackageNames' => $enabledModulePackageNames,
                'cache.default' => 'file',
                'cache.stores.file' => ['driver' => 'file', 'path' => storage_path('framework/cache/data')],
            ]),
        );
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
