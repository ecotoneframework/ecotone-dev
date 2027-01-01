<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka\Integration;

use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class KafkaBrokerConfigurationTest extends TestCase
{
    public function test_the_broker_configuration_holds_nothing_but_the_bootstrap_servers(): void
    {
        self::assertSame(
            ['bootstrapServers' => ['broker-one:9092', 'broker-two:9092']],
            get_object_vars(KafkaBrokerConfiguration::createWithDefaults(['broker-one:9092', 'broker-two:9092'])),
        );
    }
}
