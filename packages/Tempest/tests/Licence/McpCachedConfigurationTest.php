<?php

declare(strict_types=1);

namespace Test\Ecotone\Tempest\Licence;

use const DIRECTORY_SEPARATOR;

use Ecotone\Api\Console\InMemoryConsoleWriter;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Tempest\EcotoneConfig;
use Ecotone\Tempest\EcotoneServiceInitializer;
use Ecotone\Tempest\MessagingSystemInitializer;
use Ecotone\Test\LicenceTesting;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tempest\Container\GenericContainer;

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
final class McpCachedConfigurationTest extends TestCase
{
    private string $cacheDirectory;

    private string|false $originalAppEnv = false;

    private string|false $originalEnvironment = false;

    protected function setUp(): void
    {
        $this->cacheDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ecotone_tempest';
        $this->wipeCacheDirectory();
        $this->originalAppEnv = getenv('APP_ENV');
        $this->originalEnvironment = getenv('ENVIRONMENT');
        EcotoneServiceInitializer::clearCache();
        MessagingSystemInitializer::clearDefinitionHolder();
    }

    protected function tearDown(): void
    {
        putenv($this->originalAppEnv === false ? 'APP_ENV' : 'APP_ENV=' . $this->originalAppEnv);
        putenv($this->originalEnvironment === false ? 'ENVIRONMENT' : 'ENVIRONMENT=' . $this->originalEnvironment);
        EcotoneServiceInitializer::clearCache();
        MessagingSystemInitializer::clearDefinitionHolder();
        $this->wipeCacheDirectory();
    }

    public function test_with_the_production_cache_the_mcp_server_says_code_changes_do_not_show_until_the_ecotone_cache_is_cleared(): void
    {
        putenv('APP_ENV=production');
        $this->initializedMessagingSystem();
        EcotoneServiceInitializer::clearCache();
        MessagingSystemInitializer::clearDefinitionHolder();

        $instructions = $this->mcpInstructionsOf($this->initializedMessagingSystem());

        self::assertStringContainsString('The configuration of this application is cached', $instructions);
        self::assertStringContainsString('a code change does not show in them until the Ecotone cache is cleared', $instructions);
    }

    public function test_outside_production_the_mcp_server_does_not_speak_of_a_cached_configuration(): void
    {
        putenv('APP_ENV');
        putenv('ENVIRONMENT=local');

        $instructions = $this->mcpInstructionsOf($this->initializedMessagingSystem());

        self::assertStringNotContainsString('cached', $instructions);
    }

    private function initializedMessagingSystem(): ConfiguredMessagingSystem
    {
        $container = new GenericContainer();
        $container->config(new EcotoneConfig(
            namespaces: ['Test\\Ecotone\\Tempest\\Hardening\\Fixture\\CachePing\\'],
            enabledModulePackageNames: \Test\Ecotone\Tempest\TempestTestModulePackages::all(),
            test: true,
            licenceKey: LicenceTesting::VALID_LICENCE,
        ));

        return (new MessagingSystemInitializer())->initialize($container);
    }

    private function mcpInstructionsOf(ConfiguredMessagingSystem $messagingSystem): string
    {
        $messagingSystem->runConsoleCommand('ecotone:mcp', ['singleJsonRpcMessage' => '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}']);

        return json_decode($messagingSystem->getServiceFromContainer(InMemoryConsoleWriter::class)->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR)['result']['instructions'];
    }

    private function wipeCacheDirectory(): void
    {
        if (! is_dir($this->cacheDirectory)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->cacheDirectory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->cacheDirectory);
    }
}
