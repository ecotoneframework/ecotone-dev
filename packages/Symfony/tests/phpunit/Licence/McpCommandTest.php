<?php

declare(strict_types=1);

namespace Test\Licence;

use Composer\Autoload\ClassLoader;
use Ecotone\SymfonyBundle\DependencyInjection\Compiler\CacheClearer;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use Symfony\App\Licence\Configuration\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Test\RestoresGlobalHandlers;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 *
 * @internal
 */
final class McpCommandTest extends TestCase
{
    use RestoresGlobalHandlers;

    protected function tearDown(): void
    {
        putenv('SYMFONY_LICENCE_KEY');
    }

    public function test_bin_console_passes_one_json_rpc_message_to_the_mcp_server_and_prints_its_answer(): void
    {
        putenv('SYMFONY_LICENCE_KEY=' . LicenceTesting::VALID_LICENCE);
        $kernel = new Kernel('dev', true);
        $kernel->boot();
        $kernel->getContainer()->get(CacheClearer::class)->clear('');
        $command = new CommandTester((new Application($kernel))->find('ecotone:mcp'));

        $command->execute(['--singleJsonRpcMessage' => '{"jsonrpc":"2.0","id":7,"method":"tools/list"}']);

        $answer = json_decode(trim($command->getDisplay()), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(7, $answer['id']);
        self::assertContains('ecotone_flow', array_column($answer['result']['tools'], 'name'));
    }

    public function test_in_debug_mode_the_mcp_server_does_not_speak_of_a_cached_configuration(): void
    {
        $instructions = $this->initializeWith(new Kernel('dev', true))['result']['instructions'];

        self::assertStringNotContainsString('cached', $instructions);
    }

    public function test_without_debug_mode_the_mcp_server_says_code_changes_do_not_show_until_the_ecotone_cache_is_cleared(): void
    {
        $instructions = $this->initializeWith(new Kernel('prod', false))['result']['instructions'];

        self::assertStringContainsString('The configuration of this application is cached', $instructions);
        self::assertStringContainsString('a code change does not show in them until the Ecotone cache is cleared', $instructions);
    }

    public function test_the_server_process_without_debug_mode_says_an_answer_after_a_code_change_shows_the_configuration_from_before_it(): void
    {
        putenv('SYMFONY_LICENCE_KEY=' . LicenceTesting::VALID_LICENCE);
        $kernel = new Kernel('prod', false);
        (new Filesystem())->remove($kernel->getCacheDir());
        $kernel->boot();
        $kernel->getContainer()->get(CacheClearer::class)->clear('');
        $workingDirectory = sys_get_temp_dir() . '/ecotone-mcp-symfony-' . bin2hex(random_bytes(6));
        mkdir($workingDirectory);
        file_put_contents($workingDirectory . '/serve.php', '<?php
            require ' . var_export(array_key_first(array_filter(ClassLoader::getRegisteredLoaders(), fn (ClassLoader $loader): bool => $loader->findFile(Application::class) !== false)) . '/autoload.php', true) . ';
            $application = new Symfony\Bundle\FrameworkBundle\Console\Application(new Symfony\App\Licence\Configuration\Kernel("prod", false));
            $application->setAutoExit(false);
            $application->run(new Symfony\Component\Console\Input\ArgvInput(["console", "ecotone:mcp"]));
        ');
        $process = proc_open([PHP_BINARY, 'serve.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workingDirectory, ['SYMFONY_LICENCE_KEY' => LicenceTesting::VALID_LICENCE] + getenv());
        $flow = json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'ecotone_flow', 'arguments' => ['of' => 'CustomerService', 'code' => false]]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        fwrite($pipes[0], '{"jsonrpc":"2.0","id":1,"method":"ping"}' . "\n");
        fflush($pipes[0]);
        self::assertSame(1, json_decode((string) fgets($pipes[1]), true)['id'] ?? stream_get_contents($pipes[2]));

        file_put_contents($workingDirectory . '/OrderShipping.php', '<?php final class OrderShipping {}');
        fwrite($pipes[0], $flow . "\n");
        fflush($pipes[0]);
        $answer = json_decode((string) fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
        array_map('unlink', glob($workingDirectory . '/*.php'));
        rmdir($workingDirectory);

        self::assertStringContainsString('The code changed since this server started, but the configuration of this application is cached', $answer['result']['content'][0]['text']);
    }

    private function initializeWith(Kernel $kernel): array
    {
        putenv('SYMFONY_LICENCE_KEY=' . LicenceTesting::VALID_LICENCE);
        (new Filesystem())->remove($kernel->getCacheDir());
        $kernel->boot();
        $kernel->getContainer()->get(CacheClearer::class)->clear('');
        $command = new CommandTester((new Application($kernel))->find('ecotone:mcp'));

        $command->execute(['--singleJsonRpcMessage' => '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}']);

        return json_decode(trim($command->getDisplay()), true, flags: JSON_THROW_ON_ERROR);
    }
}
