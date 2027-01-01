<?php

declare(strict_types=1);

namespace Test\Ecotone\Tempest\Repository;

use Closure;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Repository;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\StateStoredRepository;
use Ecotone\Api\Tempest\ErrorCode\TempestErrorCode;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Tempest\TempestRepositoryBuilder;
use PHPUnit\Framework\TestCase;
use Tempest\Database\IsDatabaseModel;

/**
 * licence Apache-2.0
 * @internal
 */
final class TempestModelWithSeveralIdentifiersTest extends TestCase
{
    public function test_a_model_with_several_identifiers_stored_by_an_application_repository_is_saved_and_loaded_by_all_of_them(): void
    {
        $shelf = $this->shelfWithSeveralIdentifiers();
        $ecotone = $this->bootstrapWithApplicationRepository($shelf, takesTheModel: true);

        $ecotone->sendCommandWithRouting('shelf.add', metadata: ['warehouseId' => 'w1', 'shelfId' => 's1']);
        $ecotone->sendCommandWithRouting('shelf.add', metadata: ['warehouseId' => 'w2', 'shelfId' => 's1']);
        $ecotone->sendCommandWithRouting('shelf.empty', metadata: ['aggregate.id' => ['shelfId' => 's1', 'warehouseId' => 'w1']]);

        $this->assertTrue($ecotone->sendQueryWithRouting('shelf.isEmpty', metadata: ['aggregate.id' => ['warehouseId' => 'w1', 'shelfId' => 's1']]));
        $this->assertFalse($ecotone->sendQueryWithRouting('shelf.isEmpty', metadata: ['aggregate.id' => ['warehouseId' => 'w2', 'shelfId' => 's1']]));
    }

    public function test_saving_a_model_with_several_identifiers_left_by_the_application_repository_is_refused(): void
    {
        $shelf = $this->shelfWithSeveralIdentifiers();
        $ecotone = $this->bootstrapWithApplicationRepository($shelf, takesTheModel: false);

        $this->assertRefusedForItsIdentifiers(
            model: $shelf,
            identifiers: 'warehouseId, shelfId',
            action: fn () => $ecotone->sendCommandWithRouting('shelf.add', metadata: ['warehouseId' => 'w1', 'shelfId' => 's1']),
        );
    }

    public function test_loading_a_model_with_several_identifiers_left_by_the_application_repository_is_refused(): void
    {
        $shelf = $this->shelfWithSeveralIdentifiers();
        $ecotone = $this->bootstrapWithApplicationRepository($shelf, takesTheModel: false);

        $this->assertRefusedForItsIdentifiers(
            model: $shelf,
            identifiers: 'warehouseId, shelfId',
            action: fn () => $ecotone->sendCommandWithRouting('shelf.empty', metadata: ['aggregate.id' => ['warehouseId' => 'w1', 'shelfId' => 's1']]),
        );
    }

    private function shelfWithSeveralIdentifiers(): object
    {
        return new #[Aggregate] class () {
            use IsDatabaseModel;

            #[Identifier]
            private string $warehouseId;
            #[Identifier]
            private string $shelfId;
            private bool $isEmpty = false;

            #[CommandHandler('shelf.add')]
            public static function add(#[Header('warehouseId')] string $warehouseId, #[Header('shelfId')] string $shelfId): self
            {
                $shelf = new self();
                $shelf->warehouseId = $warehouseId;
                $shelf->shelfId = $shelfId;

                return $shelf;
            }

            #[CommandHandler('shelf.empty')]
            public function empty(): void
            {
                $this->isEmpty = true;
            }

            #[QueryHandler('shelf.isEmpty')]
            public function isEmpty(): bool
            {
                return $this->isEmpty;
            }
        };
    }

    private function bootstrapWithApplicationRepository(object $shelf, bool $takesTheModel): FlowTestSupport
    {
        $repository = new #[Repository] class ($shelf::class, $takesTheModel) implements StateStoredRepository {
            private array $stored = [];

            public function __construct(private string $shelfClass, private bool $takesTheModel)
            {
            }

            public function canHandle(string $aggregateClassName): bool
            {
                return $this->takesTheModel && $aggregateClassName === $this->shelfClass;
            }

            public function findBy(string $aggregateClassName, array $identifiers): ?object
            {
                return $this->stored[$identifiers['warehouseId']][$identifiers['shelfId']] ?? null;
            }

            public function save(array $identifiers, object $aggregate, array $metadata, ?int $versionBeforeHandling): void
            {
                $this->stored[$identifiers['warehouseId']][$identifiers['shelfId']] = $aggregate;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$shelf::class, $repository::class],
            containerOrAvailableServices: [$repository],
            extensionObjects: [new TempestRepositoryBuilder()],
            enabledModules: [],
        );
    }

    private function assertRefusedForItsIdentifiers(object $model, string $identifiers, Closure $action): void
    {
        try {
            $action();
            $this->fail('A model with several identifiers was not refused');
        } catch (ConfigurationException $exception) {
            $this->assertSame(TempestErrorCode::TempestModelWithSeveralIdentifiers, $exception->errorCode());
            $this->assertSame(
                $model::class . " is stored as a Tempest model and has several identifiers: {$identifiers}. Tempest finds a model by one primary key, so all but one of them would be ignored and another record could be loaded. Either keep one #[Identifier], the primary key of the model, and leave the other values as plain properties without #[Identifier], or store it with your own #[Repository] implementing StateStoredRepository, which is asked before Tempest: its canHandle() has to return true for this class, or remove the " . IsDatabaseModel::class . ' trait from the class and use the document store (DbalConfiguration::withDocumentStore(enableDocumentStoreStateStoredRepository: true)).',
                $exception->getMessage(),
            );
        }
    }
}
