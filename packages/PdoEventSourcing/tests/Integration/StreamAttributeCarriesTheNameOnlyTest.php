<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration;

use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\Api\EventSourcing\EmitToStream;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Messaging\Config\ConfigurationException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class StreamAttributeCarriesTheNameOnlyTest extends EventSourcingMessagingTestCase
{
    private const ONE_DATABASE = ' carries the name of the stream only: a stream is in one database, so it is configured once. Write ';
    private const SERVICE_CONTEXT = ', returned from a #[ServiceContext] method.';

    #[DataProvider('settingsOnAttributes')]
    public function test_a_setting_of_the_stream_on_an_attribute_is_refused_naming_the_configuration_with_the_values_found(object $declaring, string $message): void
    {
        $exception = $this->refusalOf($declaring);

        self::assertSame(EventSourcingErrorCode::StreamSettingOnAttribute->value, $exception->getCode());
        self::assertSame($message, $exception->getMessage());
    }

    public static function settingsOnAttributes(): iterable
    {
        yield 'a connection' => [
            new #[Stream('orders', connectionReferenceName: 'second_connection')] class () {
            },
            "#[Stream('orders', connectionReferenceName: 'second_connection')]: #[Stream]" . self::ONE_DATABASE
            . "#[Stream('orders')] and give Ecotone StreamConfiguration::create('orders')->withConnection('second_connection')" . self::SERVICE_CONTEXT,
        ];
        yield 'a connection by position' => [
            new #[Stream('orders', null, 'second_connection')] class () {
            },
            "#[Stream('orders', connectionReferenceName: 'second_connection')]: #[Stream]" . self::ONE_DATABASE
            . "#[Stream('orders')] and give Ecotone StreamConfiguration::create('orders')->withConnection('second_connection')" . self::SERVICE_CONTEXT,
        ];
        yield 'the default connection' => [
            new #[Stream('orders', connectionReferenceName: DbalConnectionReference::DEFAULT)] class () {
            },
            "#[Stream('orders', connectionReferenceName: DbalConnectionFactory::class)]: #[Stream]" . self::ONE_DATABASE
            . "#[Stream('orders')] and give Ecotone StreamConfiguration::create('orders')->withConnection(DbalConnectionFactory::class)" . self::SERVICE_CONTEXT,
        ];
        yield 'a connection of the default stream' => [
            new #[Stream('ecotone_event_stream', connectionReferenceName: 'second_connection')] class () {
            },
            "#[Stream('ecotone_event_stream', connectionReferenceName: 'second_connection')]: #[Stream]" . self::ONE_DATABASE
            . "#[Stream('ecotone_event_stream')] and give Ecotone StreamConfiguration::forDefault('second_connection')" . self::SERVICE_CONTEXT,
        ];
        yield 'legacy stream zero' => [
            new #[Stream('orders', legacyStreamName: '0')] class () {
            },
            "#[Stream('orders', legacyStreamName: '0')]: #[Stream]" . self::ONE_DATABASE
            . "#[Stream('0')] and give Ecotone StreamConfiguration::createdByEcotone1('0')" . self::SERVICE_CONTEXT
            . " Keep the name '0' wherever the stream is named, in #[FromStream] for example: projections keep their position under it.",
        ];
        yield 'legacy emitted stream zero' => [
            new #[Projection('order_list'), FromStream('ecotone_event_stream'), EmitToStream(legacyStreamName: '0')] class () {
                #[EventHandler]
                public function when(stdClass $event): void
                {
                }
            },
            "#[EmitToStream(legacyStreamName: '0')]: #[EmitToStream]" . self::ONE_DATABASE
            . "#[EmitToStream('0')] and give Ecotone StreamConfiguration::createdByEcotone1('0')" . self::SERVICE_CONTEXT,
        ];
        yield 'a stream of Ecotone 1.x' => [
            new #[Stream(legacyStreamName: 'App\Order')] class () {
            },
            "#[Stream(legacyStreamName: 'App\Order')]: #[Stream]" . self::ONE_DATABASE
            . "#[Stream('App\Order')] and give Ecotone StreamConfiguration::createdByEcotone1('App\Order')" . self::SERVICE_CONTEXT,
        ];
        yield 'a stream of Ecotone 1.x on a method and under a new name' => [
            new class () {
                #[Stream('orders', legacyStreamName: 'App\Order', connectionReferenceName: 'second_connection')]
                public function declared(): void
                {
                }
            },
            "#[Stream('orders', legacyStreamName: 'App\Order', connectionReferenceName: 'second_connection')]: #[Stream]" . self::ONE_DATABASE
            . "#[Stream('App\Order')] and give Ecotone StreamConfiguration::createdByEcotone1('App\Order')->withConnection('second_connection')" . self::SERVICE_CONTEXT
            . " Keep the name 'App\Order' wherever the stream is named, in #[FromStream] for example: projections keep their position under it.",
        ];
        yield 'on #[EmitToStream]' => [
            new #[Projection('order_list'), FromStream('ecotone_event_stream'), EmitToStream('order_list_updates', connectionReferenceName: 'second_connection')] class () {
                #[EventHandler]
                public function when(stdClass $event): void
                {
                }
            },
            "#[EmitToStream('order_list_updates', connectionReferenceName: 'second_connection')]: #[EmitToStream]" . self::ONE_DATABASE
            . "#[EmitToStream('order_list_updates')] and give Ecotone StreamConfiguration::create('order_list_updates')->withConnection('second_connection')" . self::SERVICE_CONTEXT,
        ];
        yield 'a stream of Ecotone 1.x on #[EmitToStream]' => [
            new #[Projection('order_list'), FromStream('ecotone_event_stream'), EmitToStream(legacyStreamName: 'projection_order_list')] class () {
                #[EventHandler]
                public function when(stdClass $event): void
                {
                }
            },
            "#[EmitToStream(legacyStreamName: 'projection_order_list')]: #[EmitToStream]" . self::ONE_DATABASE
            . "#[EmitToStream('projection_order_list')] and give Ecotone StreamConfiguration::createdByEcotone1('projection_order_list')" . self::SERVICE_CONTEXT,
        ];
    }

    public function test_an_attribute_without_the_name_of_a_stream_is_refused(): void
    {
        $withoutName = $this->refusalOf(new #[Stream] class () {
        });
        $withEmptyName = $this->refusalOf(new #[Stream('')] class () {
        });

        self::assertSame(DbalEventSourcingErrorCode::StreamWithoutName->value, $withoutName->getCode());
        self::assertSame("#[Stream] names no stream. Name it: #[Stream('orders')].", $withoutName->getMessage());
        self::assertSame(DbalEventSourcingErrorCode::StreamNameEmpty->value, $withEmptyName->getCode());
        self::assertSame("#[Stream('')] names no stream. Name it: #[Stream('orders')].", $withEmptyName->getMessage());
    }

    public function test_a_stream_without_a_configuration_is_stored_where_the_default_stream_is(): void
    {
        $stream = new #[Stream('orders')] class () {
        };
        $this->bootstrap($stream, [StreamConfiguration::forDefault('second_connection')])
            ->getGateway(EventStore::class)->appendTo('orders', [Event::createWithType('order.placed', ['orderId' => 'o-1'])]);

        self::assertCount(1, $this->bootstrap($stream, [StreamConfiguration::create('orders')->withConnection('second_connection')])->getGateway(EventStore::class)->load('orders'));
    }

    private function refusalOf(object $declaring): ConfigurationException
    {
        try {
            $this->bootstrap($declaring, []);
        } catch (ConfigurationException $exception) {
            return $exception;
        }

        self::fail('The attribute was accepted');
    }

    /**
     * @param object[] $extensionObjects
     */
    private function bootstrap(object $declaring, array $extensionObjects): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: [$declaring::class],
            containerOrAvailableServices: [$declaring, DbalConnectionFactory::class => self::getConnectionFactory(), 'second_connection' => $this->connectionForTenantB()],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
        );
    }
}
