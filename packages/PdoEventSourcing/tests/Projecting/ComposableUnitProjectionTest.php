<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\Dbal\Attribute\CurrentConnection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\PartitionAggregateId;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionRebuild;
use Ecotone\Api\Projecting\ProjectionReset;
use Ecotone\Api\Projecting\Streaming;
use Ecotone\Messaging\Conversion\Converter as PayloadConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use Interop\Queue\ConnectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use Swoole\Coroutine;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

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
 * @internal
 */
final class ComposableUnitProjectionTest extends ProjectingTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->prepareDatabase($this->getConnection());
    }

    public function test_partitioned_projection_of_a_unit_projects_the_events_of_the_application_from_the_shared_event_store(): void
    {
        $unit = $this->unit($this->partitionedBalances());
        $shop = $this->application($unit);

        $shop->sendCommandWithRouting('wallet.open', 'wallet-1')->sendCommandWithRouting('wallet.open', 'wallet-2');
        $shop->sendCommandWithRouting('wallet.deposit', 10, metadata: ['aggregate.id' => 'wallet-1']);
        self::assertSame([], $unit->sendQueryWithRouting('balances'));
        $unit->run('unit_projections', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals(['wallet-1' => 10, 'wallet-2' => 0], $unit->sendQueryWithRouting('balances'));
    }

    public function test_partitioned_projection_of_a_unit_deployed_later_catches_up_on_the_events_recorded_before_it(): void
    {
        $this->application(null)->sendCommandWithRouting('wallet.open', 'wallet-1')->sendCommandWithRouting('wallet.deposit', 10, metadata: ['aggregate.id' => 'wallet-1']);
        $unit = $this->unit($this->partitionedBalances());

        $this->application($unit)->sendCommandWithRouting('wallet.deposit', 5, metadata: ['aggregate.id' => 'wallet-1']);
        $unit->run('unit_projections', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals(['wallet-1' => 15], $unit->sendQueryWithRouting('balances'));
    }

    public function test_event_delivered_twice_is_projected_once_by_a_unit(): void
    {
        $unit = $this->unit($this->partitionedBalances());
        $shop = $this->application($unit);
        $shop->sendCommandWithRouting('wallet.open', 'wallet-1')->sendCommandWithRouting('wallet.deposit', 10, metadata: ['aggregate.id' => 'wallet-1']);
        $unit->run('unit_projections', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $shop->publishEventWithRouting('wallet.was_credited', new WalletWasCredited('wallet-1', 10), metadata: ['_aggregate_id' => 'wallet-1', '_aggregate_type' => 'wallet', '_stream_name' => 'unit_wallet_stream']);
        $unit->run('unit_projections', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals(['wallet-1' => 10], $unit->sendQueryWithRouting('balances'));
    }

    public function test_projection_over_the_whole_stream_runs_in_a_unit(): void
    {
        $unit = $this->unit(new #[Projection('unit_balances'), Asynchronous('unit_projections'), FromStream('unit_wallet_stream'), Stream('unit_wallet_stream')] class () {
            #[EventHandler('wallet.was_opened')]
            public function whenOpened(array $event, #[CurrentConnection] Connection $connection): void
            {
                $connection->insert('unit_wallets', ['wallet_id' => $event['walletId'], 'balance' => 0]);
            }

            #[QueryHandler('balances')]
            public function balances(#[CurrentConnection] Connection $connection): array
            {
                return $connection->fetchAllKeyValue('SELECT wallet_id, balance FROM unit_wallets ORDER BY wallet_id');
            }
        });

        $this->application($unit)->sendCommandWithRouting('wallet.open', 'wallet-1')->sendCommandWithRouting('wallet.open', 'wallet-2');
        $unit->run('unit_projections', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals(['wallet-1' => 0, 'wallet-2' => 0], $unit->sendQueryWithRouting('balances'));
    }

    #[DataProvider('databasesOfCoroutines')]
    #[RequiresMethod(Coroutine::class, 'create')]
    public function test_unit_projects_several_partitions_at_once_on_coroutines_and_every_event_once(string $databaseDsn): void
    {
        $connectionFactory = new DbalConnectionFactory(['dsn' => $databaseDsn, 'connection_pool_size' => 10]);
        $this->prepareDatabase((new DbalConnectionFactory($databaseDsn))->createContext()->getDbalConnection());
        $projection = new #[Projection('unit_balances'), Partitioned, Asynchronous('unit_projections'), FromStream('unit_wallet_stream', 'wallet'), Stream('unit_wallet_stream')] class () {
            private int $projectedAtOnce = 0;
            private int $mostProjectedAtOnce = 0;
            private ?Coroutine\Channel $threePartitionsAreBeingProjected = null;

            #[EventHandler]
            public function whenOpened(WalletWasOpened $event, #[CurrentConnection] Connection $connection): void
            {
                $this->mostProjectedAtOnce = max($this->mostProjectedAtOnce, ++$this->projectedAtOnce);
                try {
                    $connection->insert('unit_wallets', ['wallet_id' => $event->walletId, 'balance' => 0]);
                    $this->threePartitionsAreBeingProjected ??= new Coroutine\Channel();
                    if ($this->projectedAtOnce < 3) {
                        $this->threePartitionsAreBeingProjected->pop(5);
                    } else {
                        $this->threePartitionsAreBeingProjected->close();
                    }
                } finally {
                    $this->projectedAtOnce--;
                }
            }

            #[EventHandler]
            public function whenCredited(WalletWasCredited $event, #[CurrentConnection] Connection $connection): void
            {
                $connection->executeStatement('UPDATE unit_wallets SET balance = balance + ? WHERE wallet_id = ?', [$event->amount, $event->walletId]);
            }

            #[QueryHandler('balances')]
            public function balances(#[CurrentConnection] Connection $connection): array
            {
                return $connection->fetchAllKeyValue('SELECT wallet_id, balance FROM unit_wallets ORDER BY wallet_id');
            }

            #[QueryHandler('mostProjectedAtOnce')]
            public function mostProjectedAtOnce(): int
            {
                return $this->mostProjectedAtOnce;
            }
        };
        $unit = $this->unitOn($connectionFactory, [$projection]);
        $shop = $this->applicationOn($connectionFactory, $unit, []);
        $balances = [];
        foreach (range(1, 6) as $wallet) {
            $shop->sendCommandWithRouting('wallet.open', "wallet-{$wallet}")->sendCommandWithRouting('wallet.deposit', $wallet, metadata: ['aggregate.id' => "wallet-{$wallet}"]);
            $balances["wallet-{$wallet}"] = $wallet;
        }

        $unit->run('unit_projections', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(3));

        self::assertEquals($balances, $unit->sendQueryWithRouting('balances'));
        self::assertSame(3, $unit->sendQueryWithRouting('mostProjectedAtOnce'));
    }

    public static function databasesOfCoroutines(): iterable
    {
        yield 'mysql' => [(string) getenv('DATABASE_MYSQL')];
        yield 'mariadb' => [(string) getenv('DATABASE_MARIADB')];
        if (extension_loaded('swoole')) {
            yield 'postgresql' => [str_starts_with((string) getenv('DATABASE_DSN'), 'pgsql') ? (string) getenv('DATABASE_DSN') : (string) getenv('SECONDARY_DATABASE_DSN')];
        }
    }

    public function test_asynchronous_rebuild_of_a_projection_runs_in_the_unit_on_a_channel_of_its_own(): void
    {
        $projection = new #[Projection('unit_balances'), Partitioned, Asynchronous('unit_projections'), ProjectionRebuild(partitionBatchSize: 1, asyncChannelName: 'unit_rebuild'), FromStream('unit_wallet_stream', 'wallet'), Stream('unit_wallet_stream')] class () {
            #[EventHandler]
            public function whenOpened(WalletWasOpened $event, #[CurrentConnection] Connection $connection): void
            {
                $connection->insert('unit_wallets', ['wallet_id' => $event->walletId, 'balance' => 0]);
            }

            #[ProjectionReset]
            public function reset(#[PartitionAggregateId] string $walletId, #[CurrentConnection] Connection $connection): void
            {
                $connection->delete('unit_wallets', ['wallet_id' => $walletId]);
            }

            #[QueryHandler('balances')]
            public function balances(#[CurrentConnection] Connection $connection): array
            {
                return $connection->fetchAllKeyValue('SELECT wallet_id, balance FROM unit_wallets ORDER BY wallet_id');
            }
        };
        $unit = $this->unitOn($this->getConnectionFactory(), [$projection], [DbalBackedMessageChannelBuilder::create('unit_rebuild')]);
        $this->application($unit)->sendCommandWithRouting('wallet.open', 'wallet-1')->sendCommandWithRouting('wallet.open', 'wallet-2');
        $unit->run('unit_projections', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->getConnection()->executeStatement('UPDATE unit_wallets SET balance = 99');

        $unit->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'unit_balances']);
        $unit->run('unit_rebuild', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals(['wallet-1' => 0, 'wallet-2' => 0], $unit->sendQueryWithRouting('balances'));
    }

    public function test_polling_projection_runs_in_a_unit_beside_its_handlers_and_is_not_offered_to_the_application(): void
    {
        $projection = new #[Projection('unit_balances'), Polling('unit_balances_poller'), FromStream('unit_wallet_stream'), Stream('unit_wallet_stream')] class () {
            #[EventHandler]
            public function whenOpened(WalletWasOpened $event, #[CurrentConnection] Connection $connection): void
            {
                $connection->insert('unit_wallets', ['wallet_id' => $event->walletId, 'balance' => 0]);
            }

            #[QueryHandler('balances')]
            public function balances(#[CurrentConnection] Connection $connection): array
            {
                return $connection->fetchAllKeyValue('SELECT wallet_id, balance FROM unit_wallets ORDER BY wallet_id');
            }
        };
        $printing = new class () {
            #[Asynchronous('unit_projections')]
            #[CommandHandler('statement.print', endpointId: 'statement.printing')]
            public function print(string $walletId): void
            {
            }
        };
        $unit = $this->unit($projection, $printing);
        $this->application($unit)->sendCommandWithRouting('wallet.open', 'wallet-1');

        $unit->run('unit_balances_poller', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertEquals(['wallet-1' => 0], $unit->sendQueryWithRouting('balances'));
        self::assertStringNotContainsString('unit_balances', $unit->getInMemoryConsoleWriter()->getWrittenContent());
    }

    #[DataProvider('projectionsAUnitRefuses')]
    public function test_projection_a_unit_cannot_run_is_refused(object $projection, string $message): void
    {
        $this->expectExceptionMessage('Projection ' . $projection::class . " of composable unit `projector` {$message}");

        $this->unit($projection);
    }

    public static function projectionsAUnitRefuses(): iterable
    {
        yield 'synchronous' => [
            new #[Projection('unit_balances'), FromStream('unit_wallet_stream'), Stream('unit_wallet_stream')] class () {
                #[EventHandler('wallet.was_opened')]
                public function whenOpened(array $event): void
                {
                }
            },
            "is not asynchronous, and a unit is reached through queues only: the service application could never trigger it. Add #[Asynchronous('projector')] to the projection class and register that queue channel, for example AmqpBackedMessageChannelBuilder::create('projector').",
        ];
        yield 'event without a name' => [
            new #[Projection('unit_balances'), Asynchronous('unit_projections'), FromStream('unit_wallet_stream'), Stream('unit_wallet_stream')] class () {
                #[EventHandler]
                public function whenClosed(WalletWithoutAName $event): void
                {
                }
            },
            "has an event handler for an event without a name: the service application triggers the projection by the name of the event, and a class name does not exist in another application. Give the event class a name with #[NamedEvent('order.was_placed')], or name the event in the handler, as in #[EventHandler('order.was_placed')].",
        ];
        yield 'event named by a regular expression' => [
            new #[Projection('unit_balances'), Asynchronous('unit_projections'), FromStream('unit_wallet_stream'), Stream('unit_wallet_stream')] class () {
                #[EventHandler('wallet.(opened|closed)')]
                public function whenChanged(array $event): void
                {
                }
            },
            "has an event handler for `wallet.(opened|closed)`, which is not an event name: the service application triggers the projection by the name of the event, and a class name does not exist in another application. Give the event class a name with #[NamedEvent('order.was_placed')], or name the event in the handler, as in #[EventHandler('order.was_placed')].",
        ];
        yield 'streaming' => [
            new #[Projection('unit_balances'), Streaming('unit_projections')] class () {
                #[EventHandler('wallet.was_opened')]
                public function whenOpened(array $event): void
                {
                }
            },
            'is #[Streaming], and a unit runs a projection when an event of the service application triggers it, while a #[Streaming] projection consumes a streaming channel by itself. Read the events with #[FromStream] or #[FromAggregateStream], add #[Partitioned] to project different aggregates at once, or keep this projection in the service application.',
        ];
    }

    public function test_projection_read_from_a_tagged_stream_is_refused_in_a_unit(): void
    {
        $projection = new #[Projection('unit_balances'), Partitioned, Asynchronous('unit_projections'), FromTaggedStream('wallet')] class () {
            #[EventHandler]
            public function whenTagged(WalletWasTagged $event): void
            {
            }
        };

        $this->expectExceptionMessage('Projection ' . $projection::class . ' of composable unit `projector` is #[FromTaggedStream], and a unit runs a projection when an event of the service application triggers it, while that event does not carry its tags. Read the events with #[FromStream] or #[FromAggregateStream], add #[Partitioned] to project different aggregates at once, or keep this projection in the service application.');

        EcotoneLite::composableUnitFlowTesting(
            'projector',
            [WalletWasTagged::class, $projection::class],
            [$projection, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), DbalBackedMessageChannelBuilder::create('unit_projections')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_unit_offers_a_projection_as_one_handler_subscribed_to_every_event_it_projects(): void
    {
        $unit = $this->unit($this->partitionedBalances());

        $unit->runConsoleCommand('ecotone:composable:config', []);
        $configuration = json_decode($unit->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['projection:unit_balances' => 'unit_projections'], $configuration['handlers']);
        self::assertSame([
            ['pattern' => 'wallet.was_credited', 'handler' => 'projection:unit_balances'],
            ['pattern' => 'wallet.was_opened', 'handler' => 'projection:unit_balances'],
        ], $configuration['subscriptions']);
        self::assertSame('dbal', $configuration['transport']);
    }

    public function test_projection_that_a_unit_and_the_application_both_have_is_refused(): void
    {
        $projection = $this->partitionedBalances();

        $this->expectExceptionMessage('`handler-duplicate`: handler `projection:unit_balances` belongs to the application (' . $projection::class . ') and to unit `projector`');

        $this->application($this->unit($projection), $projection);
    }

    private function partitionedBalances(): object
    {
        return new #[Projection('unit_balances'), Partitioned, Asynchronous('unit_projections'), FromStream('unit_wallet_stream', 'wallet'), Stream('unit_wallet_stream')] class () {
            #[EventHandler]
            public function whenOpened(WalletWasOpened $event, #[CurrentConnection] Connection $connection): void
            {
                $connection->insert('unit_wallets', ['wallet_id' => $event->walletId, 'balance' => 0]);
            }

            #[EventHandler]
            public function whenCredited(WalletWasCredited $event, #[CurrentConnection] Connection $connection): void
            {
                $connection->executeStatement('UPDATE unit_wallets SET balance = balance + ? WHERE wallet_id = ?', [$event->amount, $event->walletId]);
            }

            #[QueryHandler('balances')]
            public function balances(#[CurrentConnection] Connection $connection): array
            {
                return $connection->fetchAllKeyValue('SELECT wallet_id, balance FROM unit_wallets ORDER BY wallet_id');
            }
        };
    }

    private function unit(object ...$handlers): FlowTestSupport
    {
        return $this->unitOn($this->getConnectionFactory(), $handlers);
    }

    private function unitOn(ConnectionFactory $connectionFactory, array $handlers, array $extensionObjects = []): FlowTestSupport
    {
        $converter = $this->converter();

        return EcotoneLite::composableUnitFlowTesting(
            'projector',
            [WalletWasOpened::class, WalletWasCredited::class, WalletWithoutAName::class, $converter::class, ...array_map(static fn (object $handler): string => $handler::class, $handlers)],
            [...$handlers, $converter, DbalConnectionFactory::class => $connectionFactory],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                DbalBackedMessageChannelBuilder::create('unit_projections'),
                ...$extensionObjects,
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function application(?FlowTestSupport $unit, object ...$handlers): FlowTestSupport
    {
        return $this->applicationOn($this->getConnectionFactory(), $unit, $handlers);
    }

    private function applicationOn(ConnectionFactory $connectionFactory, ?FlowTestSupport $unit, array $handlers): FlowTestSupport
    {
        $converter = $this->converter();
        $unit?->runConsoleCommand('ecotone:composable:config', []);

        return EcotoneLite::bootstrapFlowTesting(
            [Wallet::class, WalletWasOpened::class, WalletWasCredited::class, $converter::class, ...array_map(static fn (object $handler): string => $handler::class, $handlers)],
            [...$handlers, $converter, DbalConnectionFactory::class => $connectionFactory],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                DbalBackedMessageChannelBuilder::create('unit_projections'),
                ...($unit === null ? [] : [ComposableUnit::fromJson($unit->getInMemoryConsoleWriter()->getWrittenContent())]),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function prepareDatabase(Connection $connection): void
    {
        EventSourcingMessagingTestCase::clearDataTables($connection);
        $connection->executeStatement('DROP TABLE IF EXISTS unit_wallets');
        $connection->executeStatement('CREATE TABLE unit_wallets (wallet_id VARCHAR(36) PRIMARY KEY, balance INT)');
    }

    private function converter(): object
    {
        return new #[MediaTypeConverter] class () implements PayloadConverter {
            public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
            {
                $isWalletEvent = static fn (Type $type): bool => $type->equals(Type::object(WalletWasOpened::class)) || $type->equals(Type::object(WalletWasCredited::class));

                return ($isWalletEvent($sourceType) && ! $targetType->isClassOrInterface()) || ($isWalletEvent($targetType) && ! $sourceType->isClassOrInterface());
            }

            public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
            {
                if (is_object($source)) {
                    return $targetMediaType->isCompatibleWith(MediaType::createApplicationJson()) ? json_encode($source, JSON_THROW_ON_ERROR) : get_object_vars($source);
                }
                $eventClass = $targetType->toString();

                return new $eventClass(...(is_array($source) ? $source : json_decode($source, true, flags: JSON_THROW_ON_ERROR)));
            }
        };
    }
}

#[NamedEvent('wallet.was_opened')]
final class WalletWasOpened
{
    public function __construct(public readonly string $walletId)
    {
    }
}

#[NamedEvent('wallet.was_credited')]
final class WalletWasCredited
{
    public function __construct(public readonly string $walletId, public readonly int $amount)
    {
    }
}

final class WalletWithoutAName
{
}

#[NamedEvent('wallet.was_tagged')]
final class WalletWasTagged
{
    public function __construct(#[EventTag('wallet')] public readonly string $walletId)
    {
    }
}

#[EventSourcingAggregate, Stream('unit_wallet_stream'), AggregateType('wallet')]
final class Wallet
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $walletId;

    #[CommandHandler('wallet.open')]
    public static function open(string $walletId): array
    {
        return [new WalletWasOpened($walletId)];
    }

    #[CommandHandler('wallet.deposit')]
    public function deposit(int $amount): array
    {
        return [new WalletWasCredited($this->walletId, $amount)];
    }

    #[Apply]
    public function whenOpened(WalletWasOpened $event): void
    {
        $this->walletId = $event->walletId;
    }
}
