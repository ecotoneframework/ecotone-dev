<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration;

use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class StreamConfigurationTest extends EventSourcingMessagingTestCase
{
    public function test_two_service_context_methods_cannot_configure_the_same_stream(): void
    {
        $services = new class () {
            #[ServiceContext]
            public function orders(): StreamConfiguration
            {
                return StreamConfiguration::create('orders');
            }

            #[ServiceContext]
            public function otherOrders(): StreamConfiguration
            {
                return StreamConfiguration::create('orders')->withConnection('second_connection');
            }
        };

        $exception = $this->refusalOf(fn () => $this->bootstrapFlowTesting(
            classesToResolve: [$services::class],
            containerOrAvailableServices: [$services, self::getConnectionFactory(), 'second_connection' => $this->connectionForTenantB()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
        ));

        self::assertSame(DbalEventSourcingErrorCode::StreamConfiguredTwice->value, $exception->getCode());
        self::assertStringContainsString("The stream 'orders' is configured twice", $exception->getMessage());
    }

    #[DataProvider('streamsSharingATable')]
    public function test_two_streams_cannot_own_one_table_on_the_same_connection(array $settings, string $table, string $first, string $second): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap($settings, setUpTables: false));

        self::assertSame(DbalEventSourcingErrorCode::StreamTableConfiguredTwice->value, $exception->getCode());
        self::assertStringContainsString("Table '{$table}' on connection", $exception->getMessage());
        self::assertStringContainsString($first, $exception->getMessage());
        self::assertStringContainsString($second, $exception->getMessage());
        self::assertStringContainsString('Use a different table or connection', $exception->getMessage());
    }

    public static function streamsSharingATable(): iterable
    {
        $legacy = StreamConfiguration::createdByEcotone1('App\Order');
        $table = '_' . sha1('App\Order');

        yield 'attribute and moved default' => [[StreamConfiguration::forDefault('second_connection', 'orders')], 'orders', "StreamConfiguration::forDefault('second_connection', tableName: 'orders')", "#[Stream('orders')]"];
        yield 'named and default' => [[StreamConfiguration::forDefault(tableName: 'invoices'), StreamConfiguration::create('invoices')], 'invoices', "StreamConfiguration::forDefault(tableName: 'invoices')", "StreamConfiguration::create('invoices')"];
        yield 'legacy and default' => [[StreamConfiguration::forDefault(tableName: $table), $legacy], $table, "StreamConfiguration::forDefault(tableName: '{$table}')", "StreamConfiguration::createdByEcotone1('App\Order')"];
        yield 'legacy and named' => [[$legacy, StreamConfiguration::create($table)], $table, "StreamConfiguration::createdByEcotone1('App\Order')", "StreamConfiguration::create('{$table}')"];
    }

    public function test_one_table_name_on_two_connections_keeps_separate_histories(): void
    {
        $store = $this->bootstrap([StreamConfiguration::forDefault(tableName: 'orders'), StreamConfiguration::create('orders')->withConnection('second_connection')])->getGateway(EventStore::class);
        $store->appendTo('orders', [self::orderPlaced()]);

        self::assertCount(1, $store->load('orders'));
        self::assertCount(0, $store->load('ecotone_event_stream'));
    }

    public function test_a_numeric_legacy_name_keeps_its_identity_on_the_moved_default_connection(): void
    {
        $ecotone = $this->bootstrap([StreamConfiguration::forDefault('second_connection'), StreamConfiguration::createdByEcotone1('0')]);
        $store = $ecotone->getGateway(EventStore::class);
        $store->appendTo('0', [self::orderPlaced()]);

        self::assertCount(1, $store->load('0'));
        self::assertSame('0', (new Stream('0'))->name);
        self::assertSame('0', (new Stream('0'))->getName());
    }

    public function test_a_stream_is_stored_on_the_connection_of_its_configuration(): void
    {
        $this->bootstrap([StreamConfiguration::create('orders')->withConnection('second_connection')])
            ->getGateway(EventStore::class)->appendTo('orders', [self::orderPlaced()]);

        self::assertCount(1, $this->bootstrap([StreamConfiguration::create('orders')->withConnection('second_connection')])->getGateway(EventStore::class)->load('orders'));
        self::assertCount(0, $this->bootstrap([])->getGateway(EventStore::class)->load('orders'));
    }

    public function test_a_configuration_declares_a_stream_no_attribute_names(): void
    {
        $ecotone = $this->bootstrap([StreamConfiguration::create('invoices')]);

        $ecotone->getGateway(EventStore::class)->appendTo('invoices', [self::orderPlaced()]);

        self::assertCount(1, $ecotone->getGateway(EventStore::class)->load('invoices'));
    }

    public function test_a_stream_created_by_ecotone_1_keeps_its_name_and_its_table(): void
    {
        $ecotone = $this->bootstrap([StreamConfiguration::createdByEcotone1('App\Order')]);

        $ecotone->getGateway(EventStore::class)->appendTo('App\Order', [self::orderPlaced()]);

        self::assertCount(1, $ecotone->getGateway(EventStore::class)->load('App\Order'));
        self::assertStringContainsString('_' . sha1('App\Order'), $this->setUpStatementsOf($ecotone));
    }

    public function test_a_stream_created_by_ecotone_1_is_stored_on_the_connection_of_its_configuration(): void
    {
        $configuration = StreamConfiguration::createdByEcotone1('App\Order')->withConnection('second_connection');
        $this->bootstrap([$configuration])->getGateway(EventStore::class)->appendTo('App\Order', [self::orderPlaced()]);

        self::assertCount(1, $this->bootstrap([$configuration])->getGateway(EventStore::class)->load('App\Order'));
        self::assertCount(0, $this->bootstrap([StreamConfiguration::createdByEcotone1('App\Order')])->getGateway(EventStore::class)->load('App\Order'));
    }

    public function test_the_default_stream_is_stored_on_the_connection_and_in_the_table_of_its_configuration(): void
    {
        $configuration = StreamConfiguration::forDefault('second_connection', 'shop_events');
        $ecotone = $this->bootstrap([$configuration]);
        $ecotone->getGateway(EventStore::class)->appendTo('ecotone_event_stream', [self::orderPlaced()]);

        self::assertCount(1, $this->bootstrap([$configuration])->getGateway(EventStore::class)->load('ecotone_event_stream'));
        self::assertCount(0, $this->bootstrap([])->getGateway(EventStore::class)->load('ecotone_event_stream'));
        self::assertCount(0, $this->bootstrap([StreamConfiguration::forDefault('second_connection')])->getGateway(EventStore::class)->load('ecotone_event_stream'));
    }

    public function test_the_default_stream_given_only_a_table_stays_on_the_default_connection(): void
    {
        $statements = $this->setUpStatementsOf($this->bootstrap([StreamConfiguration::forDefault(tableName: 'shop_events')]));

        self::assertStringContainsString('shop_events', $statements);
        self::assertStringNotContainsString('ecotone_event_stream', $statements);
    }

    public function test_a_stream_configured_without_a_connection_is_stored_where_the_default_stream_is(): void
    {
        $configurations = [StreamConfiguration::forDefault('second_connection'), StreamConfiguration::create('invoices')];
        $this->bootstrap($configurations)->getGateway(EventStore::class)->appendTo('invoices', [self::orderPlaced()]);

        self::assertCount(1, $this->bootstrap([StreamConfiguration::create('invoices')->withConnection('second_connection')])->getGateway(EventStore::class)->load('invoices'));
    }

    #[DataProvider('streamsConfiguredTwice')]
    public function test_two_configurations_of_one_stream_are_refused(array $configurations, string $message): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap($configurations));

        self::assertSame(DbalEventSourcingErrorCode::StreamConfiguredTwice->value, $exception->getCode());
        self::assertSame($message, $exception->getMessage());
    }

    public static function streamsConfiguredTwice(): iterable
    {
        $why = ' A stream is in one table of one database, so one configuration says where, also when both say the same. Keep the one that names where its events are and remove the other.';

        yield 'on two connections' => [
            [StreamConfiguration::create('orders')->withConnection('second_connection'), StreamConfiguration::create('orders')->withConnection('third_connection')],
            "The stream 'orders' is configured twice: StreamConfiguration::create('orders')->withConnection('second_connection') and StreamConfiguration::create('orders')->withConnection('third_connection')." . $why,
        ];
        yield 'saying the same' => [
            [StreamConfiguration::create('orders'), StreamConfiguration::create('orders')],
            "The stream 'orders' is configured twice: StreamConfiguration::create('orders') and StreamConfiguration::create('orders')." . $why,
        ];
        yield 'as new and as created by Ecotone 1.x' => [
            [StreamConfiguration::create('orders')->withConnection(DbalConnectionFactory::class), StreamConfiguration::createdByEcotone1('orders')],
            "The stream 'orders' is configured twice: StreamConfiguration::create('orders')->withConnection(DbalConnectionFactory::class) and StreamConfiguration::createdByEcotone1('orders')." . $why,
        ];
        yield 'the default stream' => [
            [StreamConfiguration::forDefault('second_connection'), StreamConfiguration::forDefault(tableName: 'shop_events')],
            "The default stream 'ecotone_event_stream' is configured twice: StreamConfiguration::forDefault('second_connection') and StreamConfiguration::forDefault(tableName: 'shop_events')." . $why,
        ];
    }

    #[DataProvider('defaultStreamConfiguredByItsName')]
    public function test_the_default_stream_configured_by_its_name_is_refused(StreamConfiguration $configuration, string $message): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$configuration]));

        self::assertSame(DbalEventSourcingErrorCode::DefaultStreamConfiguredByName->value, $exception->getCode());
        self::assertSame($message, $exception->getMessage());
    }

    public static function defaultStreamConfiguredByItsName(): iterable
    {
        $why = ' names the default stream. It holds the events of every aggregate without #[Stream], and every stream without a configuration of its own is on its connection, so it is configured with ';

        yield 'with a connection' => [
            StreamConfiguration::create('ecotone_event_stream')->withConnection('second_connection'),
            "StreamConfiguration::create('ecotone_event_stream')->withConnection('second_connection')" . $why
            . "StreamConfiguration::forDefault('second_connection'). If its table has another name, add tableName: '<table>'; the stream keeps the name 'ecotone_event_stream'.",
        ];
        yield 'without a connection' => [
            StreamConfiguration::create('ecotone_event_stream'),
            "StreamConfiguration::create('ecotone_event_stream')" . $why
            . "StreamConfiguration::forDefault(). If its table has another name, add tableName: '<table>'; the stream keeps the name 'ecotone_event_stream'.",
        ];
        yield 'as created by Ecotone 1.x' => [
            StreamConfiguration::createdByEcotone1('ecotone_event_stream')->withConnection('second_connection'),
            "StreamConfiguration::createdByEcotone1('ecotone_event_stream')->withConnection('second_connection')" . $why
            . "StreamConfiguration::forDefault('second_connection', tableName: '_" . sha1('ecotone_event_stream') . "'); the stream keeps the name 'ecotone_event_stream'.",
        ];
    }

    public function test_a_configuration_without_the_name_of_a_stream_or_a_table_is_refused(): void
    {
        $withoutName = $this->refusalOf(static fn () => StreamConfiguration::create(''));
        $withoutLegacyName = $this->refusalOf(static fn () => StreamConfiguration::createdByEcotone1(''));
        $withoutTable = $this->refusalOf(static fn () => StreamConfiguration::forDefault(tableName: ''));

        self::assertSame(DbalEventSourcingErrorCode::StreamNameEmpty->value, $withoutName->getCode());
        self::assertSame("StreamConfiguration::create('') names no stream. Pass the name the stream has in #[Stream], such as StreamConfiguration::create('orders'); the default stream is configured with StreamConfiguration::forDefault().", $withoutName->getMessage());
        self::assertSame(DbalEventSourcingErrorCode::LegacyStreamNameEmpty->value, $withoutLegacyName->getCode());
        self::assertSame("StreamConfiguration::createdByEcotone1('') names no stream. Pass the name the stream had in Ecotone 1.x, such as StreamConfiguration::createdByEcotone1('App\\Order'); its table is found by it.", $withoutLegacyName->getMessage());
        self::assertSame(DbalEventSourcingErrorCode::DefaultStreamTableNameEmpty->value, $withoutTable->getCode());
        self::assertSame("StreamConfiguration::forDefault(tableName: '') names no table for the default stream. Pass the name of its table, or leave tableName out to keep 'ecotone_event_stream'.", $withoutTable->getMessage());
    }

    public function test_the_set_up_makes_no_empty_table_for_a_stream_whose_table_is_on_the_default_connection(): void
    {
        $this->bootstrap([])->getGateway(EventStore::class)->appendTo('orders', [self::orderPlaced()]);
        $moved = $this->bootstrap([StreamConfiguration::forDefault('second_connection')], setUpTables: false);

        foreach ([['initialize' => true], ['sql' => true], ['sql' => true, 'missing' => true]] as $options) {
            $exception = $this->refusalOf(fn () => $moved->resultOfConsoleCommand('ecotone:migration:database:setup', $options));

            self::assertSame(DbalEventSourcingErrorCode::StreamTableOnDefaultConnection->value, $exception->getCode());
            self::assertSame(
                "The table 'orders' of the stream 'orders' does not exist on connection 'second_connection', but a table of that name exists on the default connection '" . DbalConnectionFactory::class . "'. "
                . "A stream without a connection of its own is on the connection of the default stream, StreamConfiguration::forDefault('second_connection'), so the set-up would create an empty table there and the events in the other one would not be read. "
                . "If they are the events of this stream, say so: StreamConfiguration::create('orders')->withConnection('" . DbalConnectionFactory::class . "'). "
                . "If they are not, or have been moved, use StreamConfiguration::create('orders')->withConnection('second_connection'), and the set-up creates the table.",
                $exception->getMessage(),
            );
        }
    }

    public function test_naming_the_connection_of_the_stream_ends_the_refusal_of_the_set_up_either_way(): void
    {
        $this->bootstrap([])->getGateway(EventStore::class)->appendTo('orders', [self::orderPlaced()]);
        $moved = StreamConfiguration::forDefault('second_connection');

        $whereItIs = $this->bootstrap([$moved, StreamConfiguration::create('orders')->withConnection(DbalConnectionFactory::class)]);
        $whereItWasMoved = $this->bootstrap([$moved, StreamConfiguration::create('orders')->withConnection('second_connection')]);

        self::assertCount(1, $whereItIs->getGateway(EventStore::class)->load('orders'));
        self::assertCount(0, $whereItWasMoved->getGateway(EventStore::class)->load('orders'));
    }

    public function test_the_set_up_refusal_names_a_stream_created_by_ecotone_1_as_it_is_configured(): void
    {
        $stream = StreamConfiguration::createdByEcotone1('App\Order');
        $this->bootstrap([$stream]);

        $exception = $this->refusalOf(fn () => $this->bootstrap([$stream, StreamConfiguration::forDefault('second_connection'), StreamConfiguration::create('orders')->withConnection('second_connection')]));

        self::assertStringContainsString("StreamConfiguration::createdByEcotone1('App\Order')->withConnection('second_connection')", $exception->getMessage());
    }

    public function test_an_append_to_a_missing_table_names_the_connection_of_the_stream_as_a_way_out(): void
    {
        $ecotone = $this->bootstrap([StreamConfiguration::forDefault('second_connection')], setUpTables: false);

        $exception = $this->refusalOf(fn () => $ecotone->getGateway(EventStore::class)->appendTo('orders', [self::orderPlaced()]));

        self::assertSame(DbalEventSourcingErrorCode::EventStreamTableMissing->value, $exception->getCode());
        self::assertStringContainsString("If the events of the stream 'orders' are on another connection, name it: StreamConfiguration::create('orders')->withConnection('<connection>').", $exception->getMessage());
    }

    public function test_the_set_up_command_lists_the_streams_that_follow_the_moved_default_stream(): void
    {
        $line = "Add StreamConfiguration::create('orders')->withConnection(DbalConnectionFactory::class)";
        $moved = StreamConfiguration::forDefault('second_connection');

        foreach ([[], ['initialize' => true]] as $options) {
            self::assertStringContainsString($line, $this->linesOfTheSetUp([$moved], $options));
        }
        self::assertSame('', $this->linesOfTheSetUp([], []));
        self::assertSame('', $this->linesOfTheSetUp([$moved, StreamConfiguration::create('orders')->withConnection('second_connection')], []));
    }

    public function test_setup_advice_preserves_the_existing_stream_configuration_even_when_both_tables_exist(): void
    {
        $this->bootstrap([]);
        $moved = StreamConfiguration::forDefault('second_connection');
        $this->bootstrap([$moved, StreamConfiguration::create('orders')->withConnection('second_connection')]);

        $lines = $this->linesOfTheSetUp([$moved, StreamConfiguration::create('orders'), StreamConfiguration::createdByEcotone1('App\Order')], []);

        self::assertStringContainsString("Change the existing configuration to StreamConfiguration::create('orders')->withConnection(DbalConnectionFactory::class)", $lines);
        self::assertStringContainsString("Change the existing configuration to StreamConfiguration::createdByEcotone1('App\Order')->withConnection(DbalConnectionFactory::class)", $lines);
        self::assertStringContainsString('If the table exists on both connections, check both histories', $lines);
    }

    public function test_the_set_up_command_keeps_its_lines_out_of_the_sql_and_logs_them(): void
    {
        $logger = new class () extends AbstractLogger {
            public array $warnings = [];

            public function log($level, $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[] = (string) $message;
                }
            }
        };
        $ecotone = $this->bootstrap([StreamConfiguration::forDefault('second_connection')], services: ['logger' => $logger]);

        $statements = $this->setUpStatementsOf($ecotone);

        self::assertStringNotContainsString('StreamConfiguration', $statements);
        self::assertSame('', implode("\n", $ecotone->getInMemoryConsoleWriter()->getWarningLines()));
        self::assertStringContainsString("where the default stream is: 'orders'", implode("\n", $logger->warnings));
    }

    private function linesOfTheSetUp(array $extensionObjects, array $options): string
    {
        $ecotone = $this->bootstrap($extensionObjects);
        $ecotone->resultOfConsoleCommand('ecotone:migration:database:setup', $options);

        return implode("\n", $ecotone->getInMemoryConsoleWriter()->getWarningLines());
    }

    private static function orderPlaced(): Event
    {
        return Event::createWithType('order.placed', ['orderId' => 'o-1']);
    }

    private function setUpStatementsOf(FlowTestSupport $ecotone): string
    {
        return implode("\n", array_column($ecotone->resultOfConsoleCommand('ecotone:migration:database:setup', ['sql' => true])->rows, 0));
    }

    private function refusalOf(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $exception) {
            return $exception;
        }

        self::fail();
    }

    private function bootstrap(array $extensionObjects, bool $setUpTables = true, array $services = []): FlowTestSupport
    {
        $stream = new #[Stream('orders')] class () {
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [$stream::class],
            containerOrAvailableServices: [...$services, DbalConnectionFactory::class => self::getConnectionFactory(), 'second_connection' => $this->connectionForTenantB()],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap($setUpTables),
        );
    }
}
