<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Unit;

use Closure;
use Ecotone\Api\Amqp\AmqpConfiguration;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class AmqpConfigurationCopyTest extends TestCase
{
    public function test_amqp_configuration_copy_changes_only_the_named_field(): void
    {
        $original = AmqpConfiguration::createWithDefaults()
            ->withTransactionOnAsynchronousEndpoints(true)
            ->withTransactionOnCommandBus(true)
            ->withTransactionOnConsoleCommands(true)
            ->withDefaultConnectionReferenceNames(['main_connection']);

        self::assertEqualsCanonicalizing(
            ['transactionOnAsynchronousEndpoints', 'transactionOnCommandBus', 'transactionOnConsoleCommands', 'defaultConnectionReferenceNames'],
            array_keys(get_object_vars($original)),
        );
        self::assertCopyChangesOnly($original, fn (AmqpConfiguration $configuration) => $configuration->withTransactionOnAsynchronousEndpoints(false), ['transactionOnAsynchronousEndpoints' => false]);
        self::assertCopyChangesOnly($original, fn (AmqpConfiguration $configuration) => $configuration->withTransactionOnCommandBus(false), ['transactionOnCommandBus' => false]);
        self::assertCopyChangesOnly($original, fn (AmqpConfiguration $configuration) => $configuration->withTransactionOnConsoleCommands(false), ['transactionOnConsoleCommands' => false]);
        self::assertCopyChangesOnly($original, fn (AmqpConfiguration $configuration) => $configuration->withDefaultConnectionReferenceNames(['other_connection']), ['defaultConnectionReferenceNames' => ['other_connection']]);
    }

    private static function assertCopyChangesOnly(AmqpConfiguration $original, Closure $with, array $changedFields): void
    {
        $fieldsBefore = get_object_vars($original);

        $copy = $with($original);

        self::assertNotSame($original, $copy);
        self::assertEquals($fieldsBefore, get_object_vars($original));
        self::assertEquals(array_replace($fieldsBefore, $changedFields), get_object_vars($copy));
    }
}
