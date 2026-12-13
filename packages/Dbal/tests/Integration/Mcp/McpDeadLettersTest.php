<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Mcp;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\PartitionDeadLetter;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Test\LicenceTesting;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class McpDeadLettersTest extends DbalMessagingTestCase
{
    public function test_lists_a_failed_asynchronous_message_grouped_with_the_handler_it_failed_in(): void
    {
        $ecotone = $this->applicationWithOneFailedOrder(DbalConfiguration::createWithDefaults());

        $deadLetters = $this->callTool($ecotone, 'ecotone_dead_letters', []);

        self::assertStringContainsString('Dead letter of service `tickets`: 1 failed message(s).', $deadLetters);
        self::assertStringContainsString('RuntimeException: payment provider is down', $deadLetters);
        self::assertStringContainsString('Failed in handler: ', $deadLetters);
        self::assertStringContainsString('McpFailingOrderPlacement::placeOrder', $deadLetters);
    }

    public function test_shows_one_failed_message_in_full_with_its_payload_and_exception(): void
    {
        $ecotone = $this->applicationWithOneFailedOrder(DbalConfiguration::createWithDefaults());
        preg_match('/e\.g\. message (\S+)/', $this->callTool($ecotone, 'ecotone_dead_letters', []), $example);

        $failedMessage = $this->callTool($ecotone, 'ecotone_dead_letters', ['messageId' => $example[1]]);

        self::assertStringContainsString("Failed message {$example[1]}", $failedMessage);
        self::assertStringContainsString('Exception: RuntimeException: payment provider is down', $failedMessage);
        self::assertStringContainsString('order-1', $failedMessage);
    }

    public function test_an_empty_dead_letter_says_no_message_failed(): void
    {
        $ecotone = $this->application(DbalConfiguration::createWithDefaults());

        self::assertSame('The dead letter of service `tickets` is empty: no message failed after its retries.', $this->callTool($ecotone, 'ecotone_dead_letters', []));
    }

    public function test_an_empty_in_memory_dead_letter_says_no_message_failed(): void
    {
        $ecotone = $this->applicationWithoutConnection();

        self::assertSame('The dead letter of service `tickets` is empty: no message failed after its retries.', $this->callTool($ecotone, 'ecotone_dead_letters', []));
    }

    public function test_a_failed_message_kept_in_memory_is_listed(): void
    {
        $ecotone = $this->applicationWithoutConnection();
        $ecotone->sendCommandWithRouting('order.place', 'order-1');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));

        self::assertStringContainsString('Dead letter of service `tickets`: 1 failed message(s).', $this->callTool($ecotone, 'ecotone_dead_letters', []));
    }

    public function test_an_unknown_message_id_says_it_is_not_in_the_dead_letter(): void
    {
        $ecotone = $this->application(DbalConfiguration::createWithDefaults());

        $answer = $this->callTool($ecotone, 'ecotone_dead_letters', ['messageId' => 'missing-message']);

        self::assertStringStartsWith('No failed message `missing-message` in the dead letter of service `tickets`', $answer);
    }

    public function test_instructions_name_the_dead_letter_tool_when_the_dead_letter_is_enabled(): void
    {
        $ecotone = $this->application(DbalConfiguration::createWithDefaults());

        $instructions = $this->ask($ecotone, 'initialize', ['protocolVersion' => '2025-06-18'])['result']['instructions'];

        self::assertStringContainsString('ecotone_dead_letters shows each failure with the failing code', $instructions);
        self::assertStringNotContainsString('ecotone_query', $instructions);
    }

    public function test_lists_the_partitions_held_behind_a_failed_message_with_their_waiting_messages(): void
    {
        $orders = new class () {
            #[PartitionDeadLetter(partitionHeaderName: 'orderId', trackingName: 'mcpPartition.place.endpoint')]
            #[Asynchronous('orders')]
            #[CommandHandler('mcpPartition.place', endpointId: 'mcpPartition.place.endpoint')]
            public function place(string $item): void
            {
                if ($item === 'broken') {
                    throw new RuntimeException("cannot place {$item}");
                }
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                DbalConfiguration::createWithDefaults(),
                SimpleMessageChannelBuilder::createQueueChannel('orders'),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false),
                ServiceConfiguration::createWithDefaults()->withServiceName('tickets')->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->setupDatabaseTables();
        $ecotone->sendCommandWithRouting('mcpPartition.place', 'broken', metadata: ['orderId' => '1', MessageHeaders::MESSAGE_ID => 'm-1']);
        $ecotone->sendCommandWithRouting('mcpPartition.place', 'coffee', metadata: ['orderId' => '1', MessageHeaders::MESSAGE_ID => 'm-2']);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        $deadLetters = $this->callTool($ecotone, 'ecotone_dead_letters', []);

        self::assertStringContainsString('## Partitions held behind a failed message', $deadLetters);
        self::assertStringContainsString('- mcpPartition.place.endpoint / 1: 2 waiting, oldest m-1', $deadLetters);
    }

    public function test_on_a_multi_tenant_application_without_a_tenant_answers_with_the_tenants_to_choose_from(): void
    {
        $ecotone = $this->multiTenantApplication();

        $answer = $this->callTool($ecotone, 'ecotone_dead_letters', []);

        self::assertSame('Service `tickets` keeps a dead letter per tenant. Call ecotone_dead_letters again with `tenant`, one of: `tenant_a`, `tenant_b`.', $answer);
    }

    public function test_on_a_multi_tenant_application_reads_the_dead_letter_of_the_given_tenant_only(): void
    {
        $ecotone = $this->multiTenantApplication();
        $ecotone->sendCommandWithRouting('order.place', 'order-of-tenant-a', metadata: ['tenant' => 'tenant_a']);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));

        $ofTenantA = $this->callTool($ecotone, 'ecotone_dead_letters', ['tenant' => 'tenant_a']);
        $ofTenantB = $this->callTool($ecotone, 'ecotone_dead_letters', ['tenant' => 'tenant_b']);

        self::assertStringContainsString('Dead letter of service `tickets`: 1 failed message(s).', $ofTenantA);
        self::assertSame('The dead letter of service `tickets` is empty: no message failed after its retries.', $ofTenantB);
    }

    public function test_on_a_multi_tenant_application_an_unknown_tenant_is_named_with_the_tenants_to_choose_from(): void
    {
        $ecotone = $this->multiTenantApplication();

        $answer = $this->callTool($ecotone, 'ecotone_dead_letters', ['tenant' => 'tenant_c']);

        self::assertStringStartsWith('Service `tickets` has no tenant `tenant_c`.', $answer);
        self::assertStringContainsString('one of: `tenant_a`, `tenant_b`', $answer);
    }

    public function test_on_a_multi_tenant_application_the_tool_offers_the_tenants_as_an_argument(): void
    {
        $tools = array_column($this->ask($this->multiTenantApplication(), 'tools/list', [])['result']['tools'], null, 'name');

        self::assertSame(['tenant_a', 'tenant_b'], $tools['ecotone_dead_letters']['inputSchema']['properties']['tenant']['enum']);
    }

    public function test_with_pulse_configured_the_catalogue_lists_the_dead_letter_storage_in_the_configuration_in_effect(): void
    {
        $orders = new McpFailingOrderPlacement();
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                DbalConfiguration::createWithDefaults(),
                SimpleMessageChannelBuilder::createQueueChannel('orders'),
                SimpleMessageChannelBuilder::createQueueChannel('tickets'),
                SimpleMessageChannelBuilder::createQueueChannel('ecotone_pulse'),
                PulseConfiguration::createWithDefaults('ecotone_pulse'),
                ServiceConfiguration::createWithDefaults()->withServiceName('tickets')->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $catalogue = $this->callTool($ecotone, 'ecotone_catalogue', []);

        self::assertStringContainsString('## Configuration in effect (enabled features and their settings)', $catalogue);
        self::assertStringContainsString('Dead letter — Storage: database, connection', $catalogue);
    }

    private function multiTenantApplication(): FlowTestSupport
    {
        $orders = new McpFailingOrderPlacement();
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, 'tenant_a_connection' => $this->connectionForTenantA(), 'tenant_b_connection' => $this->connectionForTenantB()],
            extensionObjects: [
                DbalConfiguration::createWithDefaults(),
                SimpleMessageChannelBuilder::createQueueChannel('orders'),
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection']),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false),
                ServiceConfiguration::createWithDefaults()->withServiceName('tickets')->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap(false)->withDefaultInstantRetries(false),
        );
        $ecotone->runConsoleCommand('ecotone:migration:database:delete', ['force' => true]);
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        return $ecotone;
    }

    private function applicationWithOneFailedOrder(DbalConfiguration $dbalConfiguration): FlowTestSupport
    {
        $ecotone = $this->application($dbalConfiguration);
        $ecotone->sendCommandWithRouting('order.place', 'order-1');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));

        return $ecotone;
    }

    private function application(DbalConfiguration $dbalConfiguration): FlowTestSupport
    {
        return $this->applicationGiven($dbalConfiguration, [DbalConnectionFactory::class => $this->getConnectionFactory()])->setupDatabaseTables();
    }

    private function applicationWithoutConnection(): FlowTestSupport
    {
        return $this->applicationGiven(DbalConfiguration::createWithDefaults(), []);
    }

    private function applicationGiven(DbalConfiguration $dbalConfiguration, array $connections): FlowTestSupport
    {
        $orders = new McpFailingOrderPlacement();

        return $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, ...$connections],
            extensionObjects: [
                $dbalConfiguration,
                SimpleMessageChannelBuilder::createQueueChannel('orders'),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false),
                ServiceConfiguration::createWithDefaults()->withServiceName('tickets')->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function callTool(FlowTestSupport $ecotone, string $tool, array $arguments): string
    {
        $result = $this->ask($ecotone, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments])['result'];

        self::assertFalse($result['isError'], $result['content'][0]['text']);

        return $result['content'][0]['text'];
    }

    private function ask(FlowTestSupport $ecotone, string $method, array $params): array
    {
        $before = strlen($ecotone->getInMemoryConsoleWriter()->getWrittenContent());
        $ecotone->runConsoleCommand('ecotone:mcp', ['singleJsonRpcMessage' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR)]);

        return json_decode(substr($ecotone->getInMemoryConsoleWriter()->getWrittenContent(), $before), true, flags: JSON_THROW_ON_ERROR);
    }
}

final class McpFailingOrderPlacement
{
    #[Asynchronous('orders')]
    #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
    public function placeOrder(string $orderId): void
    {
        throw new RuntimeException('payment provider is down');
    }
}
