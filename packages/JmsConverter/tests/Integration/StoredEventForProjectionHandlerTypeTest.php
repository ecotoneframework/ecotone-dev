<?php

declare(strict_types=1);

namespace Test\Ecotone\JMSConverter\Integration;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\ErrorCode\HandlerErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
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

    public function test_a_stored_event_that_does_not_fit_its_class_is_refused_with_the_class_named(): void
    {
        $projection = new #[Projection('added_products'), FromStream('ecotone_event_stream')] class () {
            #[EventHandler]
            public function onChange(?ProductAddedToStoredBasket $event): void
            {
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$projection, DbalConnectionFactory::class => new DbalConnectionFactory('sqlite:///' . $this->databaseFile)],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->withEventStream('ecotone_event_stream', [Event::createWithType(ProductAddedToStoredBasket::class, ['basketId' => ['not', 'a', 'string'], 'productId' => 'product-1'])]);

        $this->expectExceptionCode(HandlerErrorCode::PayloadConversionFailed->value);
        $this->expectExceptionMessage(
            'Cannot build ' . ProductAddedToStoredBasket::class . " from the stored event '" . ProductAddedToStoredBasket::class . "': "
            . "Can't convert from application/x-php:array to application/x-php:" . ProductAddedToStoredBasket::class . '. Cannot convert array at basketId to string. Check that basketId matches string. '
            . 'Add a #[Converter] method that takes the stored array, in each shape it was stored in, and returns ' . ProductAddedToStoredBasket::class . ', '
            . "or type the handler as array and name the event, #[EventHandler('" . ProductAddedToStoredBasket::class . "')], to receive what is stored; "
            . 'a second parameter #[Header(\'revision\')] int $revision then tells which #[Revision] of the event that is.'
        );

        $ecotone->triggerProjection('added_products');
    }

    public function test_a_converter_of_the_application_builds_the_event_from_each_shape_it_was_stored_in(): void
    {
        $projection = new #[Projection('added_products'), FromStream('ecotone_event_stream')] class () {
            public array $received = [];

            #[EventHandler]
            public function onChange(?ProductAddedToStoredBasket $event): void
            {
                $this->received[] = $event;
            }
        };
        $converter = new class () {
            #[Converter]
            public function toProductAdded(array $stored): ProductAddedToStoredBasket
            {
                return new ProductAddedToStoredBasket($stored['basketId']['id'] ?? $stored['basketId'], $stored['productId']);
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$projection, $converter, DbalConnectionFactory::class => new DbalConnectionFactory('sqlite:///' . $this->databaseFile)],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->withEventStream('ecotone_event_stream', [
            Event::createWithType(eventType: ProductAddedToStoredBasket::class, event: ['basketId' => ['id' => 'basket-1'], 'productId' => 'product-1'], metadata: [MessageHeaders::REVISION => 1]),
            Event::createWithType(eventType: ProductAddedToStoredBasket::class, event: ['basketId' => 'basket-2', 'productId' => 'product-2'], metadata: [MessageHeaders::REVISION => 2]),
        ]);

        $ecotone->triggerProjection('added_products');

        self::assertEquals([new ProductAddedToStoredBasket('basket-1', 'product-1'), new ProductAddedToStoredBasket('basket-2', 'product-2')], $projection->received);
    }

    public function test_a_handler_of_a_named_array_receives_what_is_stored_and_its_revision(): void
    {
        $projection = new #[Projection('added_products'), FromStream('ecotone_event_stream')] class () {
            public array $received = [];

            #[EventHandler(ProductAddedToStoredBasket::class)]
            public function onChange(array $event, #[Header('revision')] int $revision): void
            {
                $this->received[] = [$event, $revision];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$projection, DbalConnectionFactory::class => new DbalConnectionFactory('sqlite:///' . $this->databaseFile)],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->withEventStream('ecotone_event_stream', [Event::createWithType(eventType: ProductAddedToStoredBasket::class, event: ['basketId' => ['id' => 'basket-1'], 'productId' => 'product-1'], metadata: [MessageHeaders::REVISION => 1])]);

        $ecotone->triggerProjection('added_products');

        self::assertSame([[['basketId' => ['id' => 'basket-1'], 'productId' => 'product-1'], 1]], $projection->received);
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
