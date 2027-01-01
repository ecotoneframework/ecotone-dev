<?php

declare(strict_types=1);

namespace Test\Ecotone\Lite;

use Composer\Autoload\ClassLoader;
use Ecotone\Api\Lite\EcotoneLite;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * licence Apache-2.0
 * @internal
 */
final class CacheAfterCodeChangeTest extends TestCase
{
    private const ORDERS_ANSWERING_BEFORE = <<<'PHP'
        {
            #[\Ecotone\Api\Attribute\QueryHandler('orders.status')]
            public function previous(): string { return 'before'; }

            #[\Ecotone\Api\Attribute\QueryHandler('orders.archived')]
            public function next(): string { return 'after'; }
        }
        PHP;
    private const ORDERS_ANSWERING_AFTER = <<<'PHP'
        {
            #[\Ecotone\Api\Attribute\QueryHandler('orders.archived')]
            public function previous(): string { return 'before'; }

            #[\Ecotone\Api\Attribute\QueryHandler('orders.status')]
            public function next(): string { return 'after'; }
        }
        PHP;
    private const ORDERS_ROUTED_BY_CONSTANTS = <<<'PHP'
        {
            #[\Ecotone\Api\Attribute\QueryHandler(self::PREVIOUS)]
            public function previous(): string { return 'before'; }

            #[\Ecotone\Api\Attribute\QueryHandler(self::NEXT)]
            public function next(): string { return 'after'; }
        }
        PHP;
    private const CONSTANTS_BEFORE = "{ const PREVIOUS = 'orders.status'; const NEXT = 'orders.archived'; }";
    private const CONSTANTS_AFTER = "{ const PREVIOUS = 'orders.archived'; const NEXT = 'orders.status'; }";

    private string $temporaryDirectory;
    private string $applicationDirectory;

    protected function setUp(): void
    {
        $this->temporaryDirectory = sys_get_temp_dir() . '/ecotone-cache-after-code-change-' . bin2hex(random_bytes(6));
        $this->applicationDirectory = $this->temporaryDirectory . '/shop';
        mkdir($this->applicationDirectory . '/src', recursive: true);
        mkdir($this->applicationDirectory . '/vendor');
        file_put_contents($this->applicationDirectory . '/composer.json', json_encode(['name' => 'acme/shop'], JSON_THROW_ON_ERROR));
        file_put_contents($this->applicationDirectory . '/vendor/autoload.php', '<?php return require ' . var_export(array_key_first(array_filter(ClassLoader::getRegisteredLoaders(), fn (ClassLoader $loader): bool => $loader->findFile(EcotoneLite::class) !== false)) . '/autoload.php', true) . ';');
        file_put_contents($this->applicationDirectory . '/run.php', <<<'PHP'
            <?php
            use Ecotone\Api\Lite\EcotoneLite;

            require __DIR__ . '/vendor/autoload.php';
            spl_autoload_register(function (string $class): void {
                if (is_file($file = __DIR__ . '/src/' . basename(strtr($class, '\\', '/')) . '.php')) {
                    require $file;
                }
            });
            $application = EcotoneLite::{$argv[1]}(
                classesToResolve: [Acme\Orders::class, Acme\OrderApi::class, Acme\BuildLog::class],
                containerOrAvailableServices: [new Acme\Orders(), new Acme\BuildLog()],
                enabledModules: [],
                pathToRootCatalog: __DIR__,
                cacheDirectoryPath: dirname(__DIR__) . '/cache',
            );
            echo $application->getGatewayByName(Acme\OrderApi::class)->status();
            PHP);
        $this->write([
            'OrderApi' => "interface OrderApi { #[\\Ecotone\\Api\\Attribute\\BusinessMethod('orders.status')] public function status(): string; }",
            'BuildLog' => <<<'PHP'
                final class BuildLog
                {
                    #[\Ecotone\Api\Attribute\ServiceContext]
                    public function built(): array
                    {
                        file_put_contents(dirname(__DIR__) . '/builds', '.', FILE_APPEND);

                        return [];
                    }
                }
                PHP,
        ]);
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->temporaryDirectory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->temporaryDirectory);
    }

    public static function changedDeclarations(): iterable
    {
        $changes = [
            'the registered class' => [
                [],
                ['Orders' => 'final class Orders ' . self::ORDERS_ANSWERING_BEFORE],
                ['Orders' => 'final class Orders ' . self::ORDERS_ANSWERING_AFTER],
            ],
            'an abstract parent' => [
                ['Orders' => 'final class Orders extends BaseOrders {}'],
                ['BaseOrders' => 'abstract class BaseOrders ' . self::ORDERS_ANSWERING_BEFORE],
                ['BaseOrders' => 'abstract class BaseOrders ' . self::ORDERS_ANSWERING_AFTER],
            ],
            'a grandparent' => [
                ['Orders' => 'final class Orders extends BaseOrders {}', 'BaseOrders' => 'abstract class BaseOrders extends RootOrders {}'],
                ['RootOrders' => 'abstract class RootOrders ' . self::ORDERS_ANSWERING_BEFORE],
                ['RootOrders' => 'abstract class RootOrders ' . self::ORDERS_ANSWERING_AFTER],
            ],
            'a trait' => [
                ['Orders' => 'final class Orders { use AnswersOrders; }'],
                ['AnswersOrders' => 'trait AnswersOrders ' . self::ORDERS_ANSWERING_BEFORE],
                ['AnswersOrders' => 'trait AnswersOrders ' . self::ORDERS_ANSWERING_AFTER],
            ],
            'a trait used by a trait' => [
                ['Orders' => 'final class Orders { use AnswersOrders; }', 'AnswersOrders' => 'trait AnswersOrders { use AnswersStatus; }'],
                ['AnswersStatus' => 'trait AnswersStatus ' . self::ORDERS_ANSWERING_BEFORE],
                ['AnswersStatus' => 'trait AnswersStatus ' . self::ORDERS_ANSWERING_AFTER],
            ],
            'a trait of a parent' => [
                ['Orders' => 'final class Orders extends BaseOrders {}', 'BaseOrders' => 'abstract class BaseOrders { use AnswersOrders; }'],
                ['AnswersOrders' => 'trait AnswersOrders ' . self::ORDERS_ANSWERING_BEFORE],
                ['AnswersOrders' => 'trait AnswersOrders ' . self::ORDERS_ANSWERING_AFTER],
            ],
            'a constant of an interface used in an attribute' => [
                ['Orders' => 'final class Orders implements OrderRoutes ' . self::ORDERS_ROUTED_BY_CONSTANTS],
                ['OrderRoutes' => 'interface OrderRoutes ' . self::CONSTANTS_BEFORE],
                ['OrderRoutes' => 'interface OrderRoutes ' . self::CONSTANTS_AFTER],
            ],
            'an interface extended by an interface of a parent' => [
                ['Orders' => 'final class Orders extends BaseOrders ' . self::ORDERS_ROUTED_BY_CONSTANTS, 'BaseOrders' => 'abstract class BaseOrders implements OrderRoutes {}', 'OrderRoutes' => 'interface OrderRoutes extends SharedRoutes {}'],
                ['SharedRoutes' => 'interface SharedRoutes ' . self::CONSTANTS_BEFORE],
                ['SharedRoutes' => 'interface SharedRoutes ' . self::CONSTANTS_AFTER],
            ],
            'an attribute on an interface a gateway extends' => [
                ['Orders' => 'final class Orders ' . self::ORDERS_ANSWERING_BEFORE, 'OrderApi' => 'interface OrderApi extends BaseApi {}'],
                ['BaseApi' => "interface BaseApi { #[\\Ecotone\\Api\\Attribute\\BusinessMethod('orders.status')] public function status(): string; }"],
                ['BaseApi' => "interface BaseApi { #[\\Ecotone\\Api\\Attribute\\BusinessMethod('orders.archived')] public function status(): string; }"],
            ],
            'a signature on an interface a gateway extends' => [
                ['Orders' => "final class Orders { #[\\Ecotone\\Api\\Attribute\\QueryHandler('orders.status')] public function status(#[\\Ecotone\\Api\\Attribute\\Header('state')] string \$state = 'before'): string { return \$state; } }", 'OrderApi' => 'interface OrderApi extends BaseApi {}'],
                ['BaseApi' => "interface BaseApi { #[\\Ecotone\\Api\\Attribute\\BusinessMethod('orders.status')] public function status(): string; }"],
                ['BaseApi' => "interface BaseApi { #[\\Ecotone\\Api\\Attribute\\BusinessMethod('orders.status')] public function status(#[\\Ecotone\\Api\\Attribute\\Header('state')] string \$state = 'after'): string; }"],
            ],
            'the class an alias used as the parent stands for' => [
                ['Orders' => 'final class Orders extends BaseOrders {}', 'OrdersOfBothReleases' => 'abstract class PreviousOrders ' . self::ORDERS_ANSWERING_BEFORE . ' abstract class NextOrders ' . self::ORDERS_ANSWERING_AFTER],
                ['BaseOrders' => "require __DIR__ . '/OrdersOfBothReleases.php'; class_alias(PreviousOrders::class, 'Acme\\BaseOrders');"],
                ['BaseOrders' => "require __DIR__ . '/OrdersOfBothReleases.php'; class_alias(NextOrders::class, 'Acme\\BaseOrders');"],
            ],
            'a parent generated to the file another class was loaded from' => [
                ['GeneratedStock' => 'final class GeneratedStock {}', 'Orders' => <<<'PHP'
                    copy(__DIR__ . '/GeneratedStock.php', __DIR__ . '/Generated.php');
                    require __DIR__ . '/Generated.php';
                    \Ecotone\Api\Lite\EcotoneLite::bootstrapFlowTesting([GeneratedStock::class], enabledModules: [], pathToRootCatalog: dirname(__DIR__), cacheDirectoryPath: dirname(__DIR__, 2) . '/cache');
                    copy(__DIR__ . '/GeneratedOrders.php', __DIR__ . '/Generated.php');
                    require __DIR__ . '/Generated.php';
                    final class Orders extends GeneratedOrders {}
                    PHP],
                ['GeneratedOrders' => 'abstract class GeneratedOrders ' . self::ORDERS_ANSWERING_BEFORE],
                ['GeneratedOrders' => 'abstract class GeneratedOrders ' . self::ORDERS_ANSWERING_AFTER],
            ],
        ];

        foreach ($changes as $changed => $declarations) {
            yield "{$changed}, in a flow test" => ['bootstrapFlowTesting', ...$declarations];
        }
        foreach (['the registered class', 'an abstract parent', 'a trait', 'a constant of an interface used in an attribute'] as $changed) {
            yield "{$changed}, outside of tests" => ['bootstrap', ...$changes[$changed]];
        }
    }

    #[DataProvider('changedDeclarations')]
    public function test_a_fresh_process_uses_the_cache_until_the_code_a_registered_class_is_made_of_changes(string $bootstrap, array $unchanged, array $before, array $after): void
    {
        $this->write([...$unchanged, ...$before]);
        self::assertSame('before', $this->runInAFreshProcess($bootstrap));
        $buildsOfTheFirstRun = $this->builds();
        self::assertNotSame('', $buildsOfTheFirstRun);

        self::assertSame('before', $this->runInAFreshProcess($bootstrap));
        self::assertSame($buildsOfTheFirstRun, $this->builds());

        $this->write($after);
        self::assertSame('after', $this->runInAFreshProcess($bootstrap));
    }

    public static function parentsWithoutAReadableFile(): iterable
    {
        yield 'a class built into PHP' => ['final class Orders extends \ArrayObject implements \Stringable ' . substr(self::ORDERS_ANSWERING_BEFORE, 0, -1) . " public function __toString(): string { return 'orders'; } }"];
        yield 'evaluated code' => ["eval('namespace Acme; abstract class EvaluatedOrders {} trait EvaluatedTrait {}'); final class Orders extends EvaluatedOrders { use EvaluatedTrait; " . substr(self::ORDERS_ANSWERING_BEFORE, 1)];
        yield 'a file deleted after it was loaded' => ["file_put_contents(__DIR__ . '/Generated.php', '<?php namespace Acme; abstract class GeneratedOrders {}'); require __DIR__ . '/Generated.php'; unlink(__DIR__ . '/Generated.php'); final class Orders extends GeneratedOrders " . self::ORDERS_ANSWERING_BEFORE];
    }

    #[DataProvider('parentsWithoutAReadableFile')]
    public function test_a_fresh_process_uses_the_cache_when_a_parent_has_no_readable_file(string $orders): void
    {
        $this->write(['Orders' => $orders]);
        self::assertSame('before', $this->runInAFreshProcess('bootstrapFlowTesting'));
        $buildsOfTheFirstRun = $this->builds();

        self::assertSame('before', $this->runInAFreshProcess('bootstrapFlowTesting'));
        self::assertSame($buildsOfTheFirstRun, $this->builds());
    }

    public function test_a_fresh_process_uses_the_cache_when_the_application_was_moved_to_another_directory(): void
    {
        $this->write([
            'Orders' => 'final class Orders extends BaseOrders { use AnswersOrders; }',
            'BaseOrders' => 'abstract class BaseOrders implements OrderRoutes {}',
            'OrderRoutes' => 'interface OrderRoutes {}',
            'AnswersOrders' => 'trait AnswersOrders ' . self::ORDERS_ANSWERING_BEFORE,
        ]);
        self::assertSame('before', $this->runInAFreshProcess('bootstrap'));
        $buildsOfTheFirstRun = $this->builds();

        rename($this->applicationDirectory, $this->temporaryDirectory . '/moved-shop');
        $this->applicationDirectory = $this->temporaryDirectory . '/moved-shop';
        self::assertSame('before', $this->runInAFreshProcess('bootstrap'));
        self::assertSame($buildsOfTheFirstRun, $this->builds());
    }

    private function builds(): string
    {
        return file_get_contents($this->applicationDirectory . '/builds');
    }

    private function write(array $declarations): void
    {
        foreach ($declarations as $name => $declaration) {
            file_put_contents("{$this->applicationDirectory}/src/{$name}.php", "<?php\nnamespace Acme;\n{$declaration}\n");
        }
    }

    private function runInAFreshProcess(string $bootstrap): string
    {
        exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, $this->applicationDirectory . '/run.php', $bootstrap])) . ' 2>&1', $output);

        return implode("\n", $output);
    }
}
