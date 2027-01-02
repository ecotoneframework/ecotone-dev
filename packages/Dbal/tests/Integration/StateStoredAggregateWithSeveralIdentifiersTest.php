<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Closure;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Fetch;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\Repository;
use Ecotone\Api\Attribute\Saga;
use Ecotone\Api\Attribute\Version;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Api\Modelling\AggregateNotFoundException;
use Ecotone\Messaging\Conversion\Converter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\MessagingException;
use Ecotone\Test\LicenceTesting;

use function json_decode;
use function json_encode;

use PHPUnit\Framework\Attributes\DataProvider;

use function str_repeat;

use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class StateStoredAggregateWithSeveralIdentifiersTest extends DbalMessagingTestCase
{
    private const LINE_SEPARATOR = "\u{2028}";
    private const PARAGRAPH_SEPARATOR = "\u{2029}";

    public static function storages(): iterable
    {
        yield 'in memory' => [false];
        yield 'document store' => [true];
    }

    public static function identifiersOfTwoAggregates(): iterable
    {
        foreach (self::storages() as $storage => [$inDocumentStore]) {
            yield "{$storage}, differing in the first" => [$inDocumentStore, ['w1', 'p1'], ['w2', 'p1']];
            yield "{$storage}, differing in the last" => [$inDocumentStore, ['w1', 'p1'], ['w1', 'p2']];
            yield "{$storage}, equal when joined without a separator" => [$inDocumentStore, ['a', 'bc'], ['ab', 'c']];
            yield "{$storage}, equal when joined with a comma" => [$inDocumentStore, ['a', 'b,c'], ['a,b', 'c']];
            yield "{$storage}, swapped" => [$inDocumentStore, ['a', 'b'], ['b', 'a']];
        }
    }

    #[DataProvider('identifiersOfTwoAggregates')]
    public function test_two_aggregates_are_created_changed_and_loaded_apart(bool $inDocumentStore, array $first, array $second): void
    {
        $ecotone = $this->bootstrap($inDocumentStore);

        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: $first[0], productId: $first[1], quantity: 10));
        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: $second[0], productId: $second[1], quantity: 20));
        $ecotone->sendCommand(new TakeFromStockForStateStoredTest(warehouseId: $first[0], productId: $first[1], quantity: 1));
        $ecotone->sendCommand(new TakeFromStockForStateStoredTest(warehouseId: $second[0], productId: $second[1], quantity: 2));

        self::assertSame(9, $this->quantityOf($ecotone, $first[0], $first[1]));
        self::assertSame(18, $this->quantityOf($ecotone, $second[0], $second[1]));
    }

    #[DataProvider('storages')]
    public function test_identifiers_in_the_aggregate_id_metadata_are_accepted_in_any_order(bool $inDocumentStore): void
    {
        $ecotone = $this->bootstrap($inDocumentStore);
        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: 'w1', productId: 'p1', quantity: 10));

        $ecotone->sendCommandWithRouting('stock.empty', metadata: ['aggregate.id' => ['productId' => 'p1', 'warehouseId' => 'w1']]);

        self::assertSame(0, $this->quantityOf($ecotone, 'w1', 'p1'));
        self::assertSame(0, $ecotone->sendQueryWithRouting('stock.quantity', metadata: ['aggregate.id' => ['productId' => 'p1', 'warehouseId' => 'w1']]));
    }

    #[DataProvider('storages')]
    public function test_identifiers_of_a_fetched_aggregate_are_accepted_in_any_order(bool $inDocumentStore): void
    {
        $ecotone = $this->bootstrap($inDocumentStore);
        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: 'w1', productId: 'p1', quantity: 10));

        self::assertSame(10, $ecotone->sendQuery(new CountStockForStateStoredTest('w1', 'p1')));
    }

    #[DataProvider('storages')]
    public function test_a_business_repository_saves_and_finds_by_several_identifiers(bool $inDocumentStore): void
    {
        $ecotone = $this->bootstrap($inDocumentStore);
        $repository = $ecotone->getGateway(StockItemRepositoryForStateStoredTest::class);

        $repository->save(StockItemForStateStoredTest::stock(new StockProductForStateStoredTest(warehouseId: 'w1', productId: 'p1', quantity: 10)));
        $repository->save(StockItemForStateStoredTest::stock(new StockProductForStateStoredTest(warehouseId: 'w2', productId: 'p1', quantity: 20)));

        self::assertSame(10, $repository->find(['productId' => 'p1', 'warehouseId' => 'w1'])->quantity);
        self::assertSame(20, $repository->find(['productId' => 'p1', 'warehouseId' => 'w2'])->quantity);
    }

    #[DataProvider('storages')]
    public function test_identifiers_of_zero_are_values(bool $inDocumentStore): void
    {
        $ecotone = $this->bootstrap($inDocumentStore);

        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: '0', productId: '0', quantity: 10));

        self::assertSame(10, $this->quantityOf($ecotone, '0', '0'));
    }

    #[DataProvider('storages')]
    public function test_two_aggregates_changed_at_the_same_time_do_not_conflict(bool $inDocumentStore): void
    {
        $ecotone = $this->bootstrap($inDocumentStore);
        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: 'w1', productId: 'p1', quantity: 10));
        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: 'w2', productId: 'p1', quantity: 20));

        $ecotone->sendCommandWithRouting(
            'stock.takeWhile',
            fn (CommandBus $commandBus) => $commandBus->send(new TakeFromStockForStateStoredTest(warehouseId: 'w2', productId: 'p1', quantity: 2)),
            metadata: ['aggregate.id' => ['warehouseId' => 'w1', 'productId' => 'p1']],
        );

        self::assertSame(9, $this->quantityOf($ecotone, 'w1', 'p1'));
        self::assertSame(18, $this->quantityOf($ecotone, 'w2', 'p1'));
    }

    public function test_one_aggregate_changed_twice_at_the_same_time_is_refused_naming_both_identifiers(): void
    {
        $ecotone = $this->bootstrap(inDocumentStore: true);
        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: 'w1', productId: 'p1', quantity: 10));

        $this->expectException(ConcurrencyException::class);
        $this->expectExceptionMessage('Aggregate ' . StockItemForStateStoredTest::class . ' {"productId":"p1","warehouseId":"w1"} was loaded at version 1');

        $ecotone->sendCommandWithRouting(
            'stock.takeWhile',
            fn (CommandBus $commandBus) => $commandBus->send(new TakeFromStockForStateStoredTest(warehouseId: 'w1', productId: 'p1', quantity: 2)),
            metadata: ['aggregate.id' => ['productId' => 'p1', 'warehouseId' => 'w1']],
        );
    }

    #[DataProvider('storages')]
    public function test_loading_without_one_of_the_identifiers_is_refused_naming_it(bool $inDocumentStore): void
    {
        $ecotone = $this->bootstrap($inDocumentStore);
        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: 'w1', productId: 'p1', quantity: 10));

        $this->assertRefusedForItsIdentifiers(
            'and productId has no value.',
            fn () => $ecotone->sendQueryWithRouting('stock.quantity', metadata: ['aggregate.id' => ['warehouseId' => 'w1']]),
        );
    }

    #[DataProvider('storages')]
    public function test_loading_by_a_list_of_identifiers_without_names_is_refused_asking_to_name_them(bool $inDocumentStore): void
    {
        $ecotone = $this->bootstrap($inDocumentStore);
        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: 'w1', productId: 'p1', quantity: 10));

        $this->assertRefusedForItsIdentifiers(
            'and they have to be named, but were given as a list, where nothing tells which value belongs to which identifier.',
            fn () => $ecotone->sendQueryWithRouting('stock.quantity', metadata: ['aggregate.id' => ['w1', 'p1']]),
        );
    }

    public static function emptyAggregateIds(): iterable
    {
        foreach (self::storages() as $storage => [$inDocumentStore]) {
            yield "{$storage}, empty array" => [$inDocumentStore, []];
            yield "{$storage}, empty JSON object" => [$inDocumentStore, '{}'];
        }
    }

    #[DataProvider('emptyAggregateIds')]
    public function test_loading_by_an_empty_aggregate_id_is_refused_naming_every_identifier(bool $inDocumentStore, array|string $aggregateId): void
    {
        $ecotone = $this->bootstrap($inDocumentStore);
        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: 'w1', productId: 'p1', quantity: 10));

        $this->assertRefusedForItsIdentifiers(
            'and warehouseId, productId have no value.',
            fn () => $ecotone->sendQueryWithRouting('stock.quantity', metadata: ['aggregate.id' => $aggregateId]),
        );
    }

    #[DataProvider('storages')]
    public function test_fetching_with_a_null_identifier_is_refused_naming_it(bool $inDocumentStore): void
    {
        $ecotone = $this->bootstrap($inDocumentStore);

        $this->assertRefusedForItsIdentifiers(
            'and productId has no value.',
            fn () => $ecotone->sendQuery(new CountStockForStateStoredTest('w1', null)),
        );
    }

    #[DataProvider('storages')]
    public function test_saving_with_a_null_identifier_is_refused_naming_it(bool $inDocumentStore): void
    {
        $ecotone = $this->bootstrap($inDocumentStore);

        $this->assertRefusedForItsIdentifiers(
            'and productId has no value.',
            fn () => $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: 'w1', productId: null, quantity: 10)),
        );
    }

    #[DataProvider('storages')]
    public function test_a_saga_with_several_identifiers_is_kept_apart_from_another(bool $inDocumentStore): void
    {
        $ecotone = $this->bootstrap($inDocumentStore);

        $ecotone->sendCommandWithRouting('transfer.start', new StartTransferForStateStoredTest('w1', 'w2'));
        $ecotone->sendCommandWithRouting('transfer.start', new StartTransferForStateStoredTest('w3', 'w2'));
        $ecotone->sendCommandWithRouting('transfer.finish', metadata: ['aggregate.id' => ['target' => 'w2', 'source' => 'w1']]);

        self::assertTrue($ecotone->getSaga(TransferForStateStoredTest::class, ['source' => 'w1', 'target' => 'w2'])->finished);
        self::assertFalse($ecotone->getSaga(TransferForStateStoredTest::class, ['source' => 'w3', 'target' => 'w2'])->finished);
    }

    public function test_the_document_id_is_a_json_object_of_every_identifier_in_alphabetical_order_of_their_names(): void
    {
        $ecotone = $this->bootstrap(inDocumentStore: true);
        $warehouseId = 'w"1/' . 'ż' . self::LINE_SEPARATOR . self::PARAGRAPH_SEPARATOR;

        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: $warehouseId, productId: 'p1', quantity: 10));

        $documentId = '{"productId":"p1","warehouseId":"w\"1/' . 'ż' . self::LINE_SEPARATOR . self::PARAGRAPH_SEPARATOR . '"}';
        self::assertSame(10, $this->storedUnder($ecotone, StockItemForStateStoredTest::class, $documentId)->quantity);
        self::assertSame(10, $this->quantityOf($ecotone, $warehouseId, 'p1'));
    }

    public function test_an_integer_identifier_is_a_string_in_the_document_id(): void
    {
        $ecotone = $this->bootstrap(inDocumentStore: true);

        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: 'w1', productId: 7, quantity: 10));

        self::assertSame(10, $this->storedUnder($ecotone, StockItemForStateStoredTest::class, '{"productId":"7","warehouseId":"w1"}')->quantity);
        self::assertSame(10, $ecotone->sendQueryWithRouting('stock.quantity', metadata: ['aggregate.id' => ['warehouseId' => 'w1', 'productId' => '7']]));
    }

    public function test_the_document_id_of_an_aggregate_with_one_identifier_is_its_plain_value(): void
    {
        $ecotone = $this->bootstrap(inDocumentStore: true);

        $ecotone->sendCommandWithRouting('warehouse.open', 'w"1');

        self::assertSame('w"1', $this->storedUnder($ecotone, WarehouseForStateStoredTest::class, 'w"1')->warehouseId);
        self::assertSame('w"1', $ecotone->getAggregate(WarehouseForStateStoredTest::class, 'w"1')->warehouseId);
    }

    public function test_identifiers_whose_document_id_has_255_characters_are_stored(): void
    {
        $ecotone = $this->bootstrap(inDocumentStore: true);
        $warehouseId = $this->warehouseIdForADocumentIdOf(255);

        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: $warehouseId, productId: 'p1', quantity: 10));

        self::assertSame(10, $this->quantityOf($ecotone, $warehouseId, 'p1'));
    }

    public function test_saving_identifiers_whose_document_id_is_over_255_characters_is_refused(): void
    {
        $ecotone = $this->bootstrap(inDocumentStore: true);

        $this->assertRefusedForTooLongDocumentId(
            fn () => $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: $this->warehouseIdForADocumentIdOf(256), productId: 'p1', quantity: 10)),
        );
    }

    public function test_loading_identifiers_whose_document_id_is_over_255_characters_is_refused(): void
    {
        $ecotone = $this->bootstrap(inDocumentStore: true);

        $this->assertRefusedForTooLongDocumentId(
            fn () => $this->quantityOf($ecotone, $this->warehouseIdForADocumentIdOf(256), 'p1'),
        );
    }

    public function test_a_document_stored_under_the_last_identifier_only_is_not_found_and_creating_stores_a_new_one(): void
    {
        $ecotone = $this->bootstrap(inDocumentStore: true);
        $documentStore = $ecotone->getGateway(DocumentStore::class);
        $documentStore->addDocument(
            collectionName: 'aggregates_' . StockItemForStateStoredTest::class,
            documentId: 'p1',
            document: StockItemForStateStoredTest::stock(new StockProductForStateStoredTest(warehouseId: 'w1', productId: 'p1', quantity: 10)),
        );

        try {
            $this->quantityOf($ecotone, 'w1', 'p1');
            self::fail('Expected the document stored under the last identifier not to be found');
        } catch (AggregateNotFoundException $exception) {
            self::assertStringContainsString('{"warehouseId":"w1","productId":"p1"}', $exception->getMessage());
        }

        $ecotone->sendCommand(new StockProductForStateStoredTest(warehouseId: 'w1', productId: 'p1', quantity: 30));

        self::assertSame(30, $this->quantityOf($ecotone, 'w1', 'p1'));
        self::assertSame(10, $this->storedUnder($ecotone, StockItemForStateStoredTest::class, 'p1')->quantity);
        self::assertSame(2, $documentStore->countDocuments('aggregates_' . StockItemForStateStoredTest::class));
    }

    private function assertRefusedForItsIdentifiers(string $reason, Closure $action): void
    {
        try {
            $action();
        } catch (MessagingException $exception) {
            self::assertSame(ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, ($exception->getPrevious() ?? $exception)->errorCode());
            self::assertStringContainsString('Aggregate ' . StockItemForStateStoredTest::class . ' has several identifiers (warehouseId, productId), ' . $reason, $exception->getMessage());
            self::assertStringContainsString("metadata as ['aggregate.id' => ['warehouseId' => ..., 'productId' => ...]]", $exception->getMessage());

            return;
        }

        self::fail('Expected the identifiers to be refused');
    }

    private function assertRefusedForTooLongDocumentId(Closure $action): void
    {
        try {
            $action();
        } catch (MessagingException $exception) {
            self::assertSame(DatabaseErrorCode::DocumentStoreAggregateIdTooLong, $exception->errorCode());
            self::assertStringContainsString('The identifiers of aggregate ' . StockItemForStateStoredTest::class . ' (warehouseId, productId) make a document id of 256 characters', $exception->getMessage());
            self::assertStringContainsString('holds at most 255', $exception->getMessage());
            self::assertStringContainsString('Use shorter identifier values', $exception->getMessage());

            return;
        }

        self::fail('Expected the too long document id to be refused');
    }

    private function warehouseIdForADocumentIdOf(int $characters): string
    {
        return str_repeat('ż', $characters - mb_strlen('{"productId":"p1","warehouseId":""}'));
    }

    private function quantityOf(FlowTestSupport $ecotone, string $warehouseId, string $productId): int
    {
        return $ecotone->sendQueryWithRouting('stock.quantity', metadata: ['aggregate.id' => ['warehouseId' => $warehouseId, 'productId' => $productId]]);
    }

    private function storedUnder(FlowTestSupport $ecotone, string $aggregateClass, string $documentId): object
    {
        return $ecotone->getGateway(DocumentStore::class)->getDocument('aggregates_' . $aggregateClass, $documentId);
    }

    private function bootstrap(bool $inDocumentStore): FlowTestSupport
    {
        $stockCounter = new class () {
            #[QueryHandler]
            public function count(CountStockForStateStoredTest $query, #[Fetch("{'productId': payload.productId, 'warehouseId': payload.warehouseId}")] ?StockItemForStateStoredTest $item): ?int
            {
                return $item?->quantity;
            }
        };
        $converter = new StockJsonConverterForStateStoredTest();

        return EcotoneLite::bootstrapFlowTesting(
            [StockItemForStateStoredTest::class, StockItemRepositoryForStateStoredTest::class, WarehouseForStateStoredTest::class, TransferForStateStoredTest::class, StockJsonConverterForStateStoredTest::class, $stockCounter::class],
            [$converter, $stockCounter, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDocumentStore(enableDocumentStoreStateStoredRepository: $inDocumentStore)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class StockProductForStateStoredTest
{
    public function __construct(
        public readonly string $warehouseId,
        public readonly string|int|null $productId,
        public readonly int $quantity,
    ) {
    }
}

final class TakeFromStockForStateStoredTest
{
    public function __construct(
        public readonly string $warehouseId,
        public readonly string $productId,
        public readonly int $quantity,
    ) {
    }
}

final class CountStockForStateStoredTest
{
    public function __construct(
        public readonly string $warehouseId,
        public readonly ?string $productId,
    ) {
    }
}

interface StockItemRepositoryForStateStoredTest
{
    #[Repository]
    public function find(array $identifiers): ?StockItemForStateStoredTest;

    #[Repository]
    public function save(StockItemForStateStoredTest $item): void;
}

#[Aggregate]
final class StockItemForStateStoredTest
{
    #[Version]
    public ?int $version = null;

    public function __construct(
        #[Identifier] public string $warehouseId,
        #[Identifier] public string|int|null $productId,
        public int $quantity,
    ) {
    }

    #[CommandHandler]
    public static function stock(StockProductForStateStoredTest $command): self
    {
        return new self(warehouseId: $command->warehouseId, productId: $command->productId, quantity: $command->quantity);
    }

    #[CommandHandler]
    public function take(TakeFromStockForStateStoredTest $command): void
    {
        $this->quantity -= $command->quantity;
    }

    #[CommandHandler('stock.empty')]
    public function empty(): void
    {
        $this->quantity = 0;
    }

    #[CommandHandler('stock.takeWhile')]
    public function takeWhile(Closure $anotherChange, #[Reference] CommandBus $commandBus): void
    {
        $anotherChange($commandBus);
        $this->quantity--;
    }

    #[QueryHandler('stock.quantity')]
    public function quantity(): int
    {
        return $this->quantity;
    }
}

#[Aggregate]
final class WarehouseForStateStoredTest
{
    #[Version]
    public ?int $version = null;

    public function __construct(#[Identifier] public string $warehouseId)
    {
    }

    #[CommandHandler('warehouse.open')]
    public static function open(string $warehouseId): self
    {
        return new self($warehouseId);
    }
}

final class StartTransferForStateStoredTest
{
    public function __construct(
        public readonly string $source,
        public readonly string $target,
    ) {
    }
}

#[Saga]
final class TransferForStateStoredTest
{
    #[Version]
    public ?int $version = null;

    public function __construct(
        #[Identifier] public string $source,
        #[Identifier] public string $target,
        public bool $finished = false,
    ) {
    }

    #[CommandHandler('transfer.start')]
    public static function start(StartTransferForStateStoredTest $command): self
    {
        return new self($command->source, $command->target);
    }

    #[CommandHandler('transfer.finish')]
    public function finish(): void
    {
        $this->finished = true;
    }
}

#[MediaTypeConverter]
final class StockJsonConverterForStateStoredTest implements Converter
{
    private const STORED_CLASSES = [StockItemForStateStoredTest::class, WarehouseForStateStoredTest::class, TransferForStateStoredTest::class];

    public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
    {
        if ($sourceMediaType->isCompatibleWith(MediaType::createApplicationXPHP())) {
            return json_encode($source, JSON_THROW_ON_ERROR);
        }

        $stored = json_decode($source, associative: true, flags: JSON_THROW_ON_ERROR);
        $version = $stored['version'];
        unset($stored['version']);
        $aggregate = new ($targetType->getTypeHint())(...$stored);
        $aggregate->version = $version;

        return $aggregate;
    }

    public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
    {
        return (in_array($sourceType->getTypeHint(), self::STORED_CLASSES, true) && $targetMediaType->isCompatibleWith(MediaType::createApplicationJson()))
            || ($sourceMediaType->isCompatibleWith(MediaType::createApplicationJson()) && in_array($targetType->getTypeHint(), self::STORED_CLASSES, true));
    }
}
