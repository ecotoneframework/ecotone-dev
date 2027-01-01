<?php

declare(strict_types=1);

namespace Test\Ecotone\Laravel\Application\Execution;

use Composer\Autoload\ClassLoader;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class CacheAfterCodeChangeTest extends TestCase
{
    private const ANSWERING_BEFORE = "{ #[\\Ecotone\\Api\\Attribute\\QueryHandler('orders.status')] public function status(): string { return 'before'; } }";
    private const ANSWERING_AFTER = "{ #[\\Ecotone\\Api\\Attribute\\QueryHandler('orders.archived')] public function status(): string { return 'before'; } #[\\Ecotone\\Api\\Attribute\\QueryHandler('orders.status')] public function current(): string { return 'after'; } }";

    private string $applicationDirectory;

    protected function setUp(): void
    {
        $this->applicationDirectory = sys_get_temp_dir() . '/ecotone-laravel-cache-after-code-change-' . bin2hex(random_bytes(6));
        foreach (['app', 'shared', 'vendor/composer', 'bootstrap/cache', 'storage/framework/cache', 'storage/framework/views', 'storage/logs'] as $directory) {
            mkdir($this->applicationDirectory . '/' . $directory, recursive: true);
        }
        $vendorDirectory = array_key_first(array_filter(ClassLoader::getRegisteredLoaders(), fn (ClassLoader $loader): bool => $loader->findFile(Application::class) !== false));
        file_put_contents($this->applicationDirectory . '/composer.json', json_encode(['name' => 'acme/shop'], JSON_THROW_ON_ERROR));
        file_put_contents($this->applicationDirectory . '/vendor/autoload.php', '<?php return require ' . var_export($vendorDirectory . '/autoload.php', true) . ';');
        file_put_contents($this->applicationDirectory . '/vendor/composer/autoload_psr4.php', "<?php return ['Acme\\\\Shop\\\\' => [dirname(__DIR__, 2) . '/app'], 'Acme\\\\Shared\\\\' => [dirname(__DIR__, 2) . '/shared']];");
        file_put_contents($this->applicationDirectory . '/vendor/composer/autoload_namespaces.php', '<?php return [];');
        file_put_contents($this->applicationDirectory . '/run.php', <<<'PHP'
            <?php
            $loader = require __DIR__ . '/vendor/autoload.php';
            foreach (require __DIR__ . '/vendor/composer/autoload_psr4.php' as $namespace => $directories) {
                $loader->addPsr4($namespace, $directories);
            }
            putenv('APP_ENV=local');
            $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'local';
            $_ENV['APP_BASE_PATH'] = __DIR__;
            $application = require $argv[1] . '/bootstrap/app.php';
            $application->useConfigPath($argv[1] . '/config');
            $application->afterBootstrapping(
                Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
                fn ($application) => $application['config']->set('ecotone', [
                    'namespaces' => ['Acme\Shop'],
                    'loadAppNamespaces' => false,
                    'enabledModulePackageNames' => [Ecotone\Api\ExtensionObject\ModulePackageList::LARAVEL_PACKAGE],
                ]),
            );
            $application->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            echo $application->get(Ecotone\Api\Gateway\QueryBus::class)->sendWithRouting('orders.status');
            PHP);
        $this->write('app/BuildLog', <<<'PHP'
            namespace Acme\Shop;

            final class BuildLog
            {
                #[\Ecotone\Api\Attribute\ServiceContext]
                public function built(): array
                {
                    file_put_contents(dirname(__DIR__) . '/builds', '.', FILE_APPEND);

                    return [];
                }
            }
            PHP);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->applicationDirectory);
    }

    public static function declarationsOutsideOfTheScannedNamespaces(): iterable
    {
        yield 'an abstract parent' => ['final class Orders extends \Acme\Shared\SharedOrders {}', 'abstract class SharedOrders '];
        yield 'a trait' => ['final class Orders { use \Acme\Shared\SharedOrders; }', 'trait SharedOrders '];
    }

    #[DataProvider('declarationsOutsideOfTheScannedNamespaces')]
    public function test_a_fresh_process_outside_of_production_uses_the_cache_until_a_declaration_outside_of_the_scanned_namespaces_changes(string $orders, string $sharedOrders): void
    {
        $this->write('app/Orders', "namespace Acme\\Shop; {$orders}");
        $this->write('shared/SharedOrders', "namespace Acme\\Shared; {$sharedOrders}" . self::ANSWERING_BEFORE);
        self::assertSame('before', $this->runInAFreshProcess());
        $buildsOfTheFirstRun = $this->builds();
        self::assertNotSame('', $buildsOfTheFirstRun);

        self::assertSame('before', $this->runInAFreshProcess());
        self::assertSame($buildsOfTheFirstRun, $this->builds());

        $this->write('shared/SharedOrders', "namespace Acme\\Shared; {$sharedOrders}" . self::ANSWERING_AFTER);
        self::assertSame('after', $this->runInAFreshProcess());
    }

    private function builds(): string
    {
        return file_get_contents($this->applicationDirectory . '/builds');
    }

    private function write(string $file, string $code): void
    {
        file_put_contents("{$this->applicationDirectory}/{$file}.php", "<?php\n{$code}\n");
    }

    private function runInAFreshProcess(): string
    {
        exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, $this->applicationDirectory . '/run.php', dirname(__DIR__, 2) . '/EnabledModulePackageNames'])) . ' 2>&1', $output);

        return implode("\n", $output);
    }
}
