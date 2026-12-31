<?php

declare(strict_types=1);

namespace Test\Ecotone\JMSConverter\Integration;

use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use Test\Ecotone\JMSConverter\Fixture\InterfacePayload\BasketContentChanged;
use Test\Ecotone\JMSConverter\Fixture\InterfacePayload\EventSourcedBasket;
use Test\Ecotone\JMSConverter\Fixture\InterfacePayload\ProductAddedToBasket;
use Test\Ecotone\JMSConverter\Fixture\InterfacePayload\ProductRemovedFromBasket;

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
        $object = new #[Projection('any_change'), FromAggregateStream(EventSourcedBasket::class)] class () {
            public array $received = [];

            #[EventHandler]
            public function onChange(object $event): void
            {
                $this->received[] = $event;
            }
        };
        $interface = new #[Projection('basket_changes'), FromAggregateStream(EventSourcedBasket::class)] class () {
            public array $received = [];

            #[EventHandler]
            public function onChange(BasketContentChanged $event): void
            {
                $this->received[] = $event;
            }
        };
        $nullable = new #[Projection('added_products'), FromAggregateStream(EventSourcedBasket::class)] class () {
            public array $received = [];

            #[EventHandler]
            public function onChange(?ProductAddedToBasket $event): void
            {
                $this->received[] = $event;
            }
        };
        $union = new #[Projection('added_and_removed_products'), FromAggregateStream(EventSourcedBasket::class)] class () {
            public array $received = [];

            #[EventHandler]
            public function onChange(ProductAddedToBasket|ProductRemovedFromBasket $event): void
            {
                $this->received[] = $event;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [EventSourcedBasket::class],
            containerOrAvailableServices: [$object, $interface, $nullable, $union, DbalConnectionFactory::class => new DbalConnectionFactory('sqlite:///' . $this->databaseFile)],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('eventSourcedBasket.addProduct', ['basketId' => 'basket-1', 'productId' => 'product-1']);

        $expected = [new ProductAddedToBasket('basket-1', 'product-1')];
        self::assertEquals([$expected, $expected, $expected, $expected], [$object->received, $interface->received, $nullable->received, $union->received]);
    }
}
