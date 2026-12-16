<?php

declare(strict_types=1);

namespace Test;

use Composer\Autoload\ClassLoader;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\QueryBus;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\SymfonyBundle\EcotoneSymfonyBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpKernel\Kernel;
use Test\CacheClearedUnderRunningApplication\Greeter;

/**
 * licence Apache-2.0
 * @internal
 */
final class CacheClearedUnderRunningApplicationTest extends TestCase
{
    private const CONSOLE_RUN_BY_A_DEPLOY = <<<'PHP'
        require $argv[1];
        require $argv[2];
        $application = new Symfony\Bundle\FrameworkBundle\Console\Application(new Test\GreeterKernel($argv[3], $argv[4]));
        $application->run(new Symfony\Component\Console\Input\ArgvInput(['console', ...array_slice($argv, 5)]));
        PHP;

    private string $cacheDirectory;

    protected function setUp(): void
    {
        $this->cacheDirectory = sys_get_temp_dir() . '/ecotone_symfony_cache_cleared_under_running/' . uniqid('', true) . '/prod';
        $this->bootedOnWarmCache('hello');
        $this->ageCache();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(dirname($this->cacheDirectory));
    }

    public static function cacheClearCommands(): iterable
    {
        yield 'with warm-up' => [['cache:clear']];
        yield 'without warm-up' => [['cache:clear', '--no-warmup']];
        yield 'without optional warmers' => [['cache:clear', '--no-optional-warmers']];
    }

    #[DataProvider('cacheClearCommands')]
    public function test_cleared_cache_serves_the_changed_configuration_and_holds_no_container_of_the_previous_one(array $cacheClear): void
    {
        $previousContainers = $this->cachedContainers();

        $this->runConsole('welcome', $cacheClear);

        self::assertSame('welcome', $this->bootedOnWarmCache('welcome')->getContainer()->get(QueryBus::class)->sendWithRouting('greeter.greet'));
        self::assertNotSame([], $previousContainers);
        self::assertSame([], array_intersect($previousContainers, $this->cachedContainers()));
        self::assertSame([$this->cacheDirectory], glob(dirname($this->cacheDirectory) . '/{,.}[!.]*', GLOB_BRACE));
    }

    #[DataProvider('cacheClearCommands')]
    public function test_application_running_while_the_cache_is_cleared_for_a_changed_configuration_asks_to_be_restarted(array $cacheClear): void
    {
        $running = $this->bootedOnWarmCache('hello');
        $running->getContainer()->get(CommandBus::class)->sendWithRouting('greeter.wakeUp');
        $this->runConsole('welcome', $cacheClear);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Restart the process');

        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $running->getContainer()->get(QueryBus::class)->sendWithRouting('greeter.greet');
        } finally {
            restore_error_handler();
        }
    }

    public function test_deleted_ecotone_cache_is_repaired_by_the_command_the_failure_names(): void
    {
        $running = $this->bootedOnWarmCache('hello');
        $running->getContainer()->get(CommandBus::class)->sendWithRouting('greeter.wakeUp');
        (new Filesystem())->remove($this->cacheDirectory . '/ecotone');

        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $running->getContainer()->get(QueryBus::class)->sendWithRouting('greeter.greet');
            self::fail();
        } catch (ConfigurationException $failure) {
            self::assertStringContainsString('In Symfony, if the cache was deleted by hand, run bin/console cache:clear before restarting it.', $failure->getMessage());
        } finally {
            restore_error_handler();
        }

        $this->runConsole('hello', ['cache:clear']);

        self::assertSame('hello', $this->bootedOnWarmCache('hello')->getContainer()->get(QueryBus::class)->sendWithRouting('greeter.greet'));
    }

    private function bootedOnWarmCache(string $greeting): GreeterKernel
    {
        $kernel = new GreeterKernel($this->cacheDirectory, $greeting);
        $kernel->boot();

        return $kernel;
    }

    private function ageCache(): void
    {
        (new Filesystem())->touch(Finder::create()->files()->in($this->cacheDirectory), time() - 3600);
        clearstatcache();
    }

    private function cachedContainers(): array
    {
        return glob($this->cacheDirectory . '/ecotone/Container*', GLOB_ONLYDIR) ?: [];
    }

    private function runConsole(string $greeting, array $command): void
    {
        $autoloadFile = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php';
        $process = proc_open(
            [PHP_BINARY, '-r', self::CONSOLE_RUN_BY_A_DEPLOY, '--', $autoloadFile, __FILE__, $this->cacheDirectory, $greeting, ...$command],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
        );
        $output = stream_get_contents($pipes[1]);

        self::assertSame(0, proc_close($process), $output);
    }
}

/**
 * licence Apache-2.0
 */
final class GreeterKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private string $cacheDirectory, private string $greeting)
    {
        parent::__construct('prod', false);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new EcotoneSymfonyBundle()];
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return $this->cacheDirectory;
    }

    public function getLogDir(): string
    {
        return $this->cacheDirectory . '/log';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->parameters()->set('greeting', $this->greeting);
        $container->extension('ecotone', ['loadSrcNamespaces' => false, 'namespaces' => ['Test\\CacheClearedUnderRunningApplication'], 'enabledModulePackageNames' => []]);
        $container->services()->set('logger', NullLogger::class);
        $container->services()->set(Greeter::class)->public();
    }
}
