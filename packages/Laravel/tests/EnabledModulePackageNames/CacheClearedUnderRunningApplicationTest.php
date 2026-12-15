<?php

declare(strict_types=1);

namespace Test\Ecotone\Laravel\EnabledModulePackageNames;

use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\CommandBus;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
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
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->storagePath);
    }

    public static function clearCommands(): iterable
    {
        yield 'cache:clear' => ['cache:clear'];
        yield 'optimize:clear' => ['optimize:clear'];
    }

    #[DataProvider('clearCommands')]
    public function test_cache_cleared_twice_in_one_deploy_keeps_the_running_application_working_and_applies_the_changed_configuration(string $clearCommand): void
    {
        $running = $this->bootInProductionWith([ModulePackageList::LARAVEL_PACKAGE, ModulePackageList::DBAL_PACKAGE]);
        $this->bootInProductionWith([ModulePackageList::LARAVEL_PACKAGE])->make(Kernel::class)->call($clearCommand);
        $this->bootInProductionWith([ModulePackageList::LARAVEL_PACKAGE])->make(Kernel::class)->call($clearCommand);
        $reconfigured = $this->bootInProductionWith([ModulePackageList::LARAVEL_PACKAGE]);

        self::assertInstanceOf(CommandBus::class, $reconfigured->get(CommandBus::class));
        self::assertFalse($reconfigured->bound(DeadLetterGateway::class));
        self::assertInstanceOf(DeadLetterGateway::class, $running->get(DeadLetterGateway::class));
    }

    public function test_application_flushing_its_own_file_cache_leaves_the_cached_container_in_place(): void
    {
        $running = $this->bootInProductionWith([ModulePackageList::LARAVEL_PACKAGE, ModulePackageList::DBAL_PACKAGE]);

        $running->make('cache')->flush();

        self::assertInstanceOf(DeadLetterGateway::class, $running->get(DeadLetterGateway::class));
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
                'ecotone' => ['enabledModulePackageNames' => $enabledModulePackageNames],
                'cache.default' => 'file',
                'cache.stores.file' => ['driver' => 'file', 'path' => storage_path('framework/cache/data')],
            ]),
        );
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
