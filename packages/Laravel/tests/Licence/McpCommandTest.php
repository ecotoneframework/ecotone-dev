<?php

declare(strict_types=1);

namespace Test\Ecotone\Laravel\Licence;

use Ecotone\Laravel\EcotoneCacheClear;
use Ecotone\Laravel\EcotoneProvider;
use Ecotone\Test\LicenceTesting;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Http\Kernel;
use PHPUnit\Framework\TestCase;
use Test\Ecotone\Laravel\RestoresLaravelHandlers;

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
    use RestoresLaravelHandlers;

    protected function setUp(): void
    {
        putenv('SHELL_VERBOSITY=0');
        $_ENV['SHELL_VERBOSITY'] = 0;
        $_SERVER['SHELL_VERBOSITY'] = 0;
    }

    protected function tearDown(): void
    {
        putenv('LARAVEL_LICENCE_KEY');
        putenv('SHELL_VERBOSITY=-1');
        $_ENV['SHELL_VERBOSITY'] = -1;
        $_SERVER['SHELL_VERBOSITY'] = -1;
    }

    public function test_artisan_passes_one_json_rpc_message_to_the_mcp_server_and_prints_its_answer(): void
    {
        putenv('LARAVEL_LICENCE_KEY=' . LicenceTesting::VALID_LICENCE);
        $app = require __DIR__ . '/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        EcotoneCacheClear::clearEcotoneCacheDirectories(EcotoneProvider::getCacheDirectoryPath());
        $console = $app->make(ConsoleKernel::class);

        $console->call('ecotone:mcp', ['--singleJsonRpcMessage' => '{"jsonrpc":"2.0","id":7,"method":"tools/list"}']);

        $answer = json_decode(trim($console->output()), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(7, $answer['id']);
        self::assertContains('ecotone_flow', array_column($answer['result']['tools'], 'name'));
    }

    public function test_in_production_the_mcp_server_says_code_changes_do_not_show_until_the_ecotone_cache_is_cleared(): void
    {
        putenv('LARAVEL_LICENCE_KEY=' . LicenceTesting::VALID_LICENCE);
        $_SERVER['APP_ENV'] = 'production';
        try {
            $this->bootstrappedApplication();
            EcotoneCacheClear::clearEcotoneCacheDirectories(EcotoneProvider::getCacheDirectoryPath());
            $this->bootstrappedApplication();
            $console = $this->bootstrappedApplication()->make(ConsoleKernel::class);

            $console->call('ecotone:mcp', ['--singleJsonRpcMessage' => '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}']);

            $instructions = json_decode(trim($console->output()), true, flags: JSON_THROW_ON_ERROR)['result']['instructions'];
            self::assertStringContainsString('The configuration of this application is cached', $instructions);
            self::assertStringContainsString('a code change does not show in them until the Ecotone cache is cleared', $instructions);
        } finally {
            $_SERVER['APP_ENV'] = null;
            EcotoneCacheClear::clearEcotoneCacheDirectories(EcotoneProvider::getCacheDirectoryPath());
        }
    }

    public function test_outside_production_the_mcp_server_does_not_speak_of_a_cached_configuration(): void
    {
        putenv('LARAVEL_LICENCE_KEY=' . LicenceTesting::VALID_LICENCE);
        $console = $this->bootstrappedApplication()->make(ConsoleKernel::class);

        $console->call('ecotone:mcp', ['--singleJsonRpcMessage' => '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}']);

        $instructions = json_decode(trim($console->output()), true, flags: JSON_THROW_ON_ERROR)['result']['instructions'];
        self::assertStringNotContainsString('cached', $instructions);
    }

    private function bootstrappedApplication(): object
    {
        $app = require __DIR__ . '/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
