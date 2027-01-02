<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Conformance;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\Tracing\FlowTrackingConfiguration;
use Ecotone\Api\Dbal\Tracing\TracingGateway;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Tracing\InMemorySpanRecorder;
use Ecotone\Api\Tracing\TracingConfiguration;
use Ecotone\Dbal\Test\StoredFlowVerifier;
use Ecotone\Test\Flow\FlowScenario;
use Ecotone\Test\Flow\FlowScenarioCatalogue;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class FlowTrackingScenarioConformanceTest extends DbalMessagingTestCase
{
    public static function scenariosOnEveryStore(): iterable
    {
        foreach (['in-memory', 'dbal'] as $implementation) {
            foreach (FlowScenarioCatalogue::runningOnThisPhp() as $scenario) {
                yield "{$scenario->name} [{$implementation}]" => [$scenario, $implementation];
            }
        }
    }

    #[DataProvider('scenariosOnEveryStore')]
    public function test_every_catalogued_flow_stores_its_spans_except_failed_ones_and_completes_once_no_work_is_pending_and_nothing_failed(FlowScenario $scenario, string $implementation): void
    {
        $recorder = new InMemorySpanRecorder();
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: $scenario->classesToResolve,
            containerOrAvailableServices: [...$scenario->services, InMemorySpanRecorder::class => $recorder, ...($implementation === 'in-memory' ? [] : [DbalConnectionFactory::class => $this->getConnectionFactory()])],
            extensionObjects: [
                FlowTrackingConfiguration::createWithDefaults()->withEveryFlowTracked(true),
                TracingConfiguration::createWithDefaults()->withSpanRecorder(InMemorySpanRecorder::class),
                ...$scenario->extensionObjects,
            ],
            enabledModules: array_unique([...$scenario->enabledModules, ModulePackageList::DBAL_PACKAGE]),
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        )->setupDatabaseTables(initializeProjections: false);
        $recorder->clear();
        $tracing = $ecotone->getGateway(TracingGateway::class);

        foreach (array_keys($scenario->stages) as $index) {
            self::assertNull($scenario->runStage($index, $ecotone));

            self::assertNull(StoredFlowVerifier::mismatchAfterStage($scenario, $index, $tracing, $recorder->recordedSpans()));
        }
    }

    public function test_the_failed_command_reaches_the_caller_once_before_the_caller_retries_the_whole_transaction(): void
    {
        [$scenario] = iterator_to_array(FlowScenarioCatalogue::dataProvider())['caller sends a command again after the first attempt fails'];
        $recorder = new InMemorySpanRecorder();
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: $scenario->classesToResolve,
            containerOrAvailableServices: [
                ...$scenario->services,
                DbalConnectionFactory::class => $this->getConnectionFactory(),
                InMemorySpanRecorder::class => $recorder,
            ],
            extensionObjects: [
                ...$scenario->extensionObjects,
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 2),
                FlowTrackingConfiguration::createWithDefaults()->withEveryFlowTracked(true),
                TracingConfiguration::createWithDefaults()->withSpanRecorder(InMemorySpanRecorder::class),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->setupDatabaseTables(initializeProjections: false);
        $recorder->clear();
        $tracing = $ecotone->getGateway(TracingGateway::class);
        $connection = $this->getConnection();
        $connection->executeStatement('DROP TABLE IF EXISTS orders_in_caller_transaction');
        $connection->executeStatement('CREATE TABLE orders_in_caller_transaction (order_id VARCHAR(50))');
        $placeOrder = static function (int $stage) use ($scenario, $ecotone, $connection): void {
            $connection->transactional(static function (Connection $connection) use ($scenario, $ecotone, $stage): void {
                $connection->insert('orders_in_caller_transaction', ['order_id' => '1']);
                ($scenario->stages[$stage]->action)($ecotone, []);
            });
        };

        $failure = null;
        try {
            $placeOrder(0);
        } catch (RuntimeException $exception) {
            $failure = $exception;
        }

        self::assertSame('Order storage busy', $failure?->getMessage());
        self::assertSame([], $connection->fetchFirstColumn('SELECT order_id FROM orders_in_caller_transaction'));
        self::assertNull($scenario->mismatchAfterStage(0, $recorder->recordedSpans()));
        self::assertNull(StoredFlowVerifier::mismatchAfterStage(scenario: $scenario, stageIndex: 0, tracing: $tracing, recordedSpans: $recorder->recordedSpans()));

        $placeOrder(1);

        self::assertSame(['1'], $connection->fetchFirstColumn('SELECT order_id FROM orders_in_caller_transaction'));
        self::assertNull($scenario->mismatchAfterStage(1, $recorder->recordedSpans()));
        self::assertNull(StoredFlowVerifier::mismatchAfterStage(scenario: $scenario, stageIndex: 1, tracing: $tracing, recordedSpans: $recorder->recordedSpans()));
    }
}
