<?php

declare(strict_types=1);

namespace Test\Ecotone\JMSConverter\Integration;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class StoredEventForProjectionHandlerTypeTest extends TestCase
{
    private string $databaseFile;

    protected function setUp(): void
    {
        $this->databaseFile = sys_get_temp_dir() . '/' . uniqid('ecotone_jms_handler_types_', true) . '.db';
    }

    protected function tearDown(): void
    {
        if (is_file($this->databaseFile)) {
            unlink($this->databaseFile);
        }
    }

    public function test_each_type_of_a_global_projection_handler_receives_the_class_of_the_event_stored_in_a_database(): void
    {
        $object = new #[Projection('any_change'), FromAggregateStream(StoredBasket::class)] class () {
            public array $received = [];

            #[EventHandler]
            public function onChange(object $event): void
            {
                $this->received[] = $event;
            }
        };
        $interface = new #[Projection('basket_changes'), FromAggregateStream(StoredBasket::class)] class () {
            public array $received = [];

            #[EventHandler]
            public function onChange(StoredBasketChanged $event): void
            {
                $this->received[] = $event;
            }
        };
        $nullable = new #[Projection('added_products'), FromAggregateStream(StoredBasket::class)] class () {
            public array $received = [];

            #[EventHandler]
            public function onChange(?ProductAddedToStoredBasket $event): void
            {
                $this->received[] = $event;
            }
        };
        $union = new #[Projection('added_and_removed_products'), FromAggregateStream(StoredBasket::class)] class () {
            public array $received = [];

            #[EventHandler]
            public function onChange(ProductAddedToStoredBasket|ProductRemovedFromStoredBasket $event): void
            {
                $this->received[] = $event;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [StoredBasket::class],
            containerOrAvailableServices: [$object, $interface, $nullable, $union, DbalConnectionFactory::class => new DbalConnectionFactory('sqlite:///' . $this->databaseFile)],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('storedBasket.addProduct', ['basketId' => 'basket-1', 'productId' => 'product-1']);

        $expected = [new ProductAddedToStoredBasket('basket-1', 'product-1')];
        self::assertEquals([$expected, $expected, $expected, $expected], [$object->received, $interface->received, $nullable->received, $union->received]);
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
interface StoredBasketChanged
{
}

/**
 * licence Apache-2.0
 * @internal
 */
#[EventSourcingAggregate]
final class StoredBasket
{
    use WithAggregateVersioning;

    #[Identifier]
    public string $basketId;

    #[CommandHandler('storedBasket.addProduct')]
    public static function addProduct(array $payload): array
    {
        return [new ProductAddedToStoredBasket($payload['basketId'], $payload['productId'])];
    }

    #[Apply]
    public function applyProductAdded(ProductAddedToStoredBasket $event): void
    {
        $this->basketId = $event->basketId;
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final class ProductAddedToStoredBasket implements StoredBasketChanged
{
    public function __construct(public string $basketId, public string $productId)
    {
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final class ProductRemovedFromStoredBasket implements StoredBasketChanged
{
    public function __construct(public string $basketId, public string $productId)
    {
    }
}
