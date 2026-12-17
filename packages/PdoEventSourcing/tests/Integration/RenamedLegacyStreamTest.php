<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration;

use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Messaging\Config\ConfigurationException;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class RenamedLegacyStreamTest extends EventSourcingMessagingTestCase
{
    public function test_a_legacy_stream_given_a_new_name_is_refused(): void
    {
        $renamed = new #[Stream('orders', legacyStreamName: 'order_stream')] class () {
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($renamed::class . " declares the stream 'order_stream' of Ecotone 1.x under the new name 'orders'");
        $this->expectExceptionMessage("#[Stream(legacyStreamName: 'order_stream')]");
        $this->expectExceptionMessage("#[Stream('orders')]");

        $this->bootstrapWith($renamed::class);
    }

    public function test_a_legacy_stream_given_a_new_name_on_a_method_is_refused(): void
    {
        $renamed = new class () {
            #[Stream('orders', legacyStreamName: 'order_stream')]
            public function stream(): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($renamed::class . "::stream declares the stream 'order_stream' of Ecotone 1.x under the new name 'orders'");

        $this->bootstrapWith($renamed::class);
    }

    public function test_a_legacy_stream_repeating_its_own_name_is_accepted(): void
    {
        $this->expectNotToPerformAssertions();

        $sameName = new #[Stream('order_stream', legacyStreamName: 'order_stream')] class () {
        };

        $this->bootstrapWith($sameName::class);
    }

    private function bootstrapWith(string $class): void
    {
        $this->bootstrapFlowTesting(
            classesToResolve: [$class],
            containerOrAvailableServices: [$this->getConnectionFactory()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
        );
    }
}
