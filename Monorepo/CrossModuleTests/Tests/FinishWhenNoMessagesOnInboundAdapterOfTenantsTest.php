<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests;

use DateTimeImmutable;
use Ecotone\Api\Amqp\AmqpQueue;
use Ecotone\Api\Amqp\RabbitConsumer;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\Attribute\WithTenantResolver;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaConsumer;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Kafka\Configuration\TopicConfiguration;
use Ecotone\Test\LicenceTesting;
use Ecotone\Api\Amqp\AmqpConnectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;
use Test\Ecotone\EventSourcing\SecondaryTestDatabaseConnectionFactory;
use Test\Ecotone\Kafka\ConnectionTestCase;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 *
 * @internal
 */
#[RunTestsInSeparateProcesses]
final class FinishWhenNoMessagesOnInboundAdapterOfTenantsTest extends TestCase
{
    public static function inboundAdapters(): iterable
    {
        yield 'KafkaConsumer' => ['kafka_prices'];
        yield 'RabbitConsumer' => ['rabbit_prices'];
    }

    #[DataProvider('inboundAdapters')]
    public function test_an_idle_run_of_a_consumer_with_a_tenant_resolver_ends_after_one_receive(string $endpointId): void
    {
        $prices = new class () {
            #[KafkaConsumer('kafka_prices', topics: ['prices_topic'])]
            #[WithTenantResolver(expression: "'tenant_a'")]
            public function fromKafka(string $price): void
            {
            }

            #[RabbitConsumer('rabbit_prices', 'prices_of_tenants')]
            #[WithTenantResolver(expression: "'tenant_a'")]
            public function fromRabbit(string $price): void
            {
            }
        };
        $orders = new class () {
            private array $placed = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.placing')]
            public function place(string $order): void
            {
                $this->placed[] = $order;
            }

            #[QueryHandler('order.placed')]
            public function placed(): array
            {
                return $this->placed;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$prices::class, $orders::class],
            containerOrAvailableServices: [
                $prices,
                $orders,
                KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection(),
                AmqpConnectionFactory::class => AmqpMessagingTestCase::getRabbitConnectionFactory(),
                'tenant_a_connection' => new DbalConnectionFactory(getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone'),
                'tenant_b_connection' => SecondaryTestDatabaseConnectionFactory::create(),
            ],
            extensionObjects: [
                TopicConfiguration::createWithReferenceName('prices_topic', 'prices_' . Uuid::v7()->toRfc4122()),
                AmqpQueue::createWith('prices_of_tenants'),
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection']),
                DbalBackedMessageChannelBuilder::create('orders'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::KAFKA_PACKAGE, ModulePackageList::AMQP_PACKAGE],
            initialTime: new DateTimeImmutable('2026-01-01 00:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->sendCommandWithRouting('order.place', 'milk of tenant_a', metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommandWithRouting('order.place', 'milk of tenant_b', metadata: ['tenant' => 'tenant_b']);

        $ecotone->run($endpointId, ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionAmountLimit(1));

        $this->assertSame(['milk of tenant_b'], $ecotone->sendQueryWithRouting('order.placed'));
    }
}
