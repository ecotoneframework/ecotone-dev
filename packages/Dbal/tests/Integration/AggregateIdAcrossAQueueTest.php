<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\PartitionDeadLetter;
use Ecotone\Api\Attribute\Saga;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Modelling\AggregateNotFoundException;
use Ecotone\Messaging\MessagingException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class AggregateIdAcrossAQueueTest extends DbalMessagingTestCase
{
    public static function ordersOfTheIdentifiers(): iterable
    {
        yield 'declared order' => [['warehouseId' => 'hall/Łódź', 'shelfId' => 7]];
        yield 'another order' => [['shelfId' => 7, 'warehouseId' => 'hall/Łódź']];
    }

    #[DataProvider('ordersOfTheIdentifiers')]
    public function test_an_aggregate_is_found_by_the_identifiers_sent_by_a_service_that_does_not_know_it(array $identifiers): void
    {
        [$shop, $warehouse] = $this->shopAndWarehouse();
        $warehouse->sendCommandWithRouting('queueShelf.add', metadata: ['warehouseId' => 'hall/Łódź', 'shelfId' => '7']);
        $warehouse->sendCommandWithRouting('queueShelf.add', metadata: ['warehouseId' => 'hall', 'shelfId' => '7']);

        $this->sendToWarehouse(shop: $shop, warehouse: $warehouse, routingKey: 'queueShelf.empty', aggregateId: $identifiers);

        self::assertTrue($warehouse->getAggregate(QueueShelf::class, ['warehouseId' => 'hall/Łódź', 'shelfId' => '7'])->isEmpty);
        self::assertFalse($warehouse->getAggregate(QueueShelf::class, ['warehouseId' => 'hall', 'shelfId' => '7'])->isEmpty);
    }

    #[DataProvider('ordersOfTheIdentifiers')]
    public function test_a_saga_is_found_by_the_identifiers_sent_by_a_service_that_does_not_know_it(array $identifiers): void
    {
        [$shop, $warehouse] = $this->shopAndWarehouse();
        $warehouse->sendCommandWithRouting('queueRestock.start', metadata: ['warehouseId' => 'hall/Łódź', 'shelfId' => '7']);

        $this->sendToWarehouse(shop: $shop, warehouse: $warehouse, routingKey: 'queueRestock.finish', aggregateId: $identifiers);

        self::assertTrue($warehouse->getSaga(QueueRestock::class, ['warehouseId' => 'hall/Łódź', 'shelfId' => '7'])->isFinished);
    }

    public function test_an_identifier_left_out_by_the_sending_service_is_refused_naming_it(): void
    {
        [$shop, $warehouse] = $this->shopAndWarehouse();

        try {
            $this->sendToWarehouse(shop: $shop, warehouse: $warehouse, routingKey: 'queueShelf.empty', aggregateId: ['shelfId' => '7']);
            self::fail('Expected a command without one of the identifiers to be refused');
        } catch (MessagingException $exception) {
            self::assertSame(ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, $exception->errorCode());
            self::assertStringContainsString('has several identifiers (warehouseId, shelfId), and warehouseId has no value', $exception->getMessage());
        }
    }

    public function test_an_identifier_sent_as_null_is_refused_like_a_null_in_the_array(): void
    {
        [$shop, $warehouse] = $this->shopAndWarehouse();

        try {
            $this->sendToWarehouse(shop: $shop, warehouse: $warehouse, routingKey: 'queueShelf.empty', aggregateId: '{"warehouseId":"hall","shelfId":null}');
            self::fail('Expected a command with a null identifier to be refused');
        } catch (MessagingException $exception) {
            self::assertSame(ModellingErrorCode::AggregateIdentifierValueMissing, $exception->errorCode());
            self::assertStringContainsString('as value for identifier `shelfId` is missing', $exception->getMessage());
        }
    }

    public function test_a_json_list_is_not_read_as_the_identifiers(): void
    {
        [$shop, $warehouse] = $this->shopAndWarehouse();

        try {
            $this->sendToWarehouse(shop: $shop, warehouse: $warehouse, routingKey: 'queueShelf.empty', aggregateId: '["hall","7"]');
            self::fail('Expected a list to be refused');
        } catch (MessagingException $exception) {
            self::assertSame(ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, $exception->errorCode());
            self::assertStringContainsString('has several identifiers (warehouseId, shelfId), and shelfId has no value', $exception->getMessage());
        }
    }

    public function test_a_json_object_stays_the_value_of_the_only_identifier(): void
    {
        [$shop, $warehouse] = $this->shopAndWarehouse();
        $warehouse->sendCommandWithRouting('queueLabel.print', metadata: ['labelId' => '{"shelfId":"7"}']);

        $this->sendToWarehouse(shop: $shop, warehouse: $warehouse, routingKey: 'queueLabel.remove', aggregateId: '{"shelfId":"7"}');

        self::assertTrue($warehouse->getAggregate(QueueLabel::class, '{"shelfId":"7"}')->isRemoved);
    }

    public function test_a_json_object_naming_no_stored_aggregate_with_one_identifier_is_looked_up_as_it_is(): void
    {
        [$shop, $warehouse] = $this->shopAndWarehouse();

        $this->expectException(AggregateNotFoundException::class);
        $this->expectExceptionMessage('{"labelId":"{\"labelId\":\"7\"}"}');

        $this->sendToWarehouse(shop: $shop, warehouse: $warehouse, routingKey: 'queueLabel.remove', aggregateId: '{"labelId":"7"}');
    }

    #[DataProvider('ordersOfTheIdentifiers')]
    public function test_a_composable_unit_holds_the_partition_of_the_aggregate_the_application_named(array $identifiers): void
    {
        $channel = DbalBackedMessageChannelBuilder::create('partitionedShelves')->withReceiveTimeout(1);
        $extensionObjects = [
            ServiceConfiguration::createWithDefaults()->withServiceName('shop')->withDefaultErrorChannel('dbal_dead_letter'),
            DbalConfiguration::createWithDefaults()->withDeadLetter(true),
            $channel,
        ];
        $services = [DbalConnectionFactory::class => $this->getConnectionFactory()];
        $modules = [ModulePackageList::DBAL_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE];
        $shelves = EcotoneLite::composableUnitFlowTesting(
            unitName: 'shelves',
            classesToResolve: [PartitionedQueueShelf::class],
            containerOrAvailableServices: $services,
            extensionObjects: $extensionObjects,
            enabledModules: $modules,
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $shelves->setupDatabaseTables();
        $shelves->runConsoleCommand('ecotone:composable:config', []);
        $shop = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: $services,
            extensionObjects: [...$extensionObjects, ComposableUnit::fromJson($shelves->getInMemoryConsoleWriter()->getWrittenContent())],
            enabledModules: $modules,
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $shop->sendCommandWithRouting('partitionedShelf.add', 'add', commandMediaType: MediaType::TEXT_PLAIN, metadata: ['warehouseId' => 'hall/Łódź', 'shelfId' => '7']);
        $shop->sendCommandWithRouting('partitionedShelf.empty', 'empty', commandMediaType: MediaType::TEXT_PLAIN, metadata: ['aggregate.id' => $identifiers]);
        $shelves->run('partitionedShelves', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        self::assertSame(
            [PartitionedQueueShelf::class . ':{"shelfId":"7","warehouseId":"hall/Łódź"}'],
            array_map(static fn (ErrorContext $errorContext): ?string => $errorContext->partitionKey, $shelves->getGateway(DeadLetterGateway::class)->list(10, 0)),
        );
    }

    private function sendToWarehouse(FlowTestSupport $shop, FlowTestSupport $warehouse, string $routingKey, array|string $aggregateId): void
    {
        $shop->getDistributedBus()->sendCommand(targetServiceName: 'warehouse', routingKey: $routingKey, command: 'command', metadata: ['aggregate.id' => $aggregateId]);
        $warehouse->run('warehouse', ExecutionPollingMetadata::createWithTestingSetup(executionTimeLimitInMilliseconds: 5000));
    }

    /**
     * @return array{FlowTestSupport, FlowTestSupport}
     */
    private function shopAndWarehouse(): array
    {
        $warehouse = $this->service('warehouse', [QueueShelf::class, QueueRestock::class, QueueLabel::class]);
        $warehouse->setupDatabaseTables();

        return [$this->service('shop', [], DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'warehouse', channelName: 'warehouse')), $warehouse];
    }

    private function service(string $name, array $classes, object ...$extensionObjects): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: $classes,
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName($name),
                DbalBackedMessageChannelBuilder::create('warehouse')->withReceiveTimeout(1),
                ...$extensionObjects,
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

#[Aggregate]
final class QueueShelf
{
    public bool $isEmpty = false;

    private function __construct(
        #[Identifier] public string $warehouseId,
        #[Identifier] public string $shelfId,
    ) {
    }

    #[CommandHandler('queueShelf.add')]
    public static function add(#[Header('warehouseId')] string $warehouseId, #[Header('shelfId')] string $shelfId): self
    {
        return new self($warehouseId, $shelfId);
    }

    #[Distributed]
    #[CommandHandler('queueShelf.empty')]
    public function empty(): void
    {
        $this->isEmpty = true;
    }
}

#[Saga]
final class QueueRestock
{
    public bool $isFinished = false;

    private function __construct(
        #[Identifier] public string $warehouseId,
        #[Identifier] public string $shelfId,
    ) {
    }

    #[CommandHandler('queueRestock.start')]
    public static function start(#[Header('warehouseId')] string $warehouseId, #[Header('shelfId')] string $shelfId): self
    {
        return new self($warehouseId, $shelfId);
    }

    #[Distributed]
    #[CommandHandler('queueRestock.finish')]
    public function finish(): void
    {
        $this->isFinished = true;
    }
}

#[Aggregate]
final class QueueLabel
{
    public bool $isRemoved = false;

    private function __construct(#[Identifier] public string $labelId)
    {
    }

    #[CommandHandler('queueLabel.print')]
    public static function print(#[Header('labelId')] string $labelId): self
    {
        return new self($labelId);
    }

    #[Distributed]
    #[CommandHandler('queueLabel.remove')]
    public function remove(): void
    {
        $this->isRemoved = true;
    }
}

#[Aggregate]
final class PartitionedQueueShelf
{
    private function __construct(
        #[Identifier] private string $warehouseId,
        #[Identifier] private string $shelfId,
    ) {
    }

    #[Asynchronous('partitionedShelves')]
    #[CommandHandler('partitionedShelf.add', endpointId: 'partitionedShelf.add.endpoint')]
    public static function add(#[Header('warehouseId')] string $warehouseId, #[Header('shelfId')] string $shelfId): self
    {
        return new self($warehouseId, $shelfId);
    }

    #[PartitionDeadLetter]
    #[Asynchronous('partitionedShelves')]
    #[CommandHandler('partitionedShelf.empty', endpointId: 'partitionedShelf.empty.endpoint')]
    public function empty(): void
    {
        throw new RuntimeException('cannot empty the shelf');
    }
}
