<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration;

use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Messaging\Config\ConfigurationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class EventSourcingConfigurationConfiguresNoStreamTest extends EventSourcingMessagingTestCase
{
    private const ONE_DATABASE = ', but EventSourcingConfiguration configures no stream: a stream is in one database, so it is configured once, with StreamConfiguration. ';

    #[DataProvider('settingsOfAStream')]
    public function test_a_setting_of_a_stream_on_event_sourcing_configuration_is_refused_at_start(object $configuration, string $message, DbalEventSourcingErrorCode $code = DbalEventSourcingErrorCode::StreamSettingOnEventSourcingConfiguration): void
    {
        try {
            $this->bootstrapFlowTesting(
                classesToResolve: [$configuration::class],
                containerOrAvailableServices: [$configuration, DbalConnectionFactory::class => $this->getConnectionFactory()],
                enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            );
        } catch (ConfigurationException $exception) {
            self::assertSame($code->value, $exception->getCode());
            self::assertSame($message, $exception->getMessage());

            return;
        }

        self::fail('A setting of a stream was accepted');
    }

    public static function settingsOfAStream(): iterable
    {
        yield 'another connection' => [
            new class () {
                #[ServiceContext]
                public function eventSourcing(): EventSourcingConfiguration
                {
                    return EventSourcingConfiguration::create('second_connection');
                }
            },
            "EventSourcingConfiguration::create('second_connection') names a connection" . self::ONE_DATABASE
            . "Leave the connection out and give Ecotone StreamConfiguration::forDefault('second_connection'), returned from a #[ServiceContext] method: the default stream and every stream without a configuration of its own are on that connection. "
            . "If the table of the default stream has another name, add tableName: '<table>'.",
        ];
        yield 'the default connection' => [
            new class () {
                #[ServiceContext]
                public function eventSourcing(): EventSourcingConfiguration
                {
                    return EventSourcingConfiguration::create(DbalConnectionReference::DEFAULT);
                }
            },
            'EventSourcingConfiguration::create(DbalConnectionFactory::class) names a connection' . self::ONE_DATABASE
            . 'Leave the connection out: the default stream is on the default connection unless StreamConfiguration::forDefault(..) names another one.',
        ];
        yield 'the table of the default stream' => [
            new class () {
                #[ServiceContext]
                public function eventSourcing(): EventSourcingConfiguration
                {
                    return EventSourcingConfiguration::createWithDefaults()->withDefaultEventStreamTableName('shop_events');
                }
            },
            "EventSourcingConfiguration::withDefaultEventStreamTableName('shop_events') names a table" . self::ONE_DATABASE
            . "Remove the call and give Ecotone StreamConfiguration::forDefault(tableName: 'shop_events'), returned from a #[ServiceContext] method. "
            . "If the default stream is on another connection than the default one, name it there too: StreamConfiguration::forDefault('<connection>', 'shop_events').",
            DbalEventSourcingErrorCode::DefaultStreamTableOnEventSourcingConfiguration,
        ];
    }

    public function test_event_sourcing_configuration_stands_beside_the_configuration_of_the_default_stream(): void
    {
        $bootstrap = fn (array $extensionObjects) => $this->bootstrapFlowTesting(
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->connectionForTenantA(), 'second_connection' => $this->connectionForTenantB()],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
        )->getGateway(EventStore::class);
        $extensionObjects = [EventSourcingConfiguration::create()->withLoadBatchSize(1), StreamConfiguration::forDefault('second_connection')];

        $bootstrap($extensionObjects)->appendTo('ecotone_event_stream', [Event::createWithType('order.placed', ['orderId' => '1']), Event::createWithType('order.placed', ['orderId' => '2'])]);

        self::assertCount(2, $bootstrap($extensionObjects)->load('ecotone_event_stream'));
        self::assertCount(0, $bootstrap([])->load('ecotone_event_stream'));
    }
}
