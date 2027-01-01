<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionDelete;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;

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
final class ProjectionOfEventsStoredBeforeTheirNameTest extends ProjectingTestCase
{
    public static function projections(): iterable
    {
        yield 'global, handled by class' => [fn (): object => new #[Projection('payments'), FromAggregateStream(AccountOfLaterNamedEvents::class)] class () {
            public array $amounts = [];

            #[EventHandler]
            public function whenPaid(PaidLaterNamed $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
        yield 'global, handled by name' => [fn (): object => new #[Projection('payments'), FromAggregateStream(AccountOfLaterNamedEvents::class)] class () {
            public array $amounts = [];

            #[EventHandler('account.paid')]
            public function whenPaid(PaidLaterNamed $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
        yield 'global, two classes in one handler' => [fn (): object => new #[Projection('payments'), FromAggregateStream(AccountOfLaterNamedEvents::class)] class () {
            public array $amounts = [];

            #[EventHandler]
            public function whenBalanceChanged(PaidLaterNamed|RefundedWithoutName $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, -2, 7]];
        yield 'global over a stream by its name, handled by class' => [fn (): object => new #[Projection('payments'), FromStream(stream: 'ecotone_event_stream', aggregateType: 'AccountOfLaterNamedEvents')] class () {
            public array $amounts = [];

            #[EventHandler]
            public function whenPaid(PaidLaterNamed $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
        yield 'partitioned by aggregate, handled by class' => [fn (): object => new #[Projection('payments'), Partitioned, FromAggregateStream(AccountOfLaterNamedEvents::class)] class () {
            public array $amounts = [];

            #[EventHandler]
            public function whenPaid(PaidLaterNamed $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
        yield 'partitioned by aggregate, handled by name' => [fn (): object => new #[Projection('payments'), Partitioned, FromAggregateStream(AccountOfLaterNamedEvents::class)] class () {
            public array $amounts = [];

            #[EventHandler('account.paid')]
            public function whenPaid(PaidLaterNamed $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
        yield 'partitioned by aggregate, two classes in one handler' => [fn (): object => new #[Projection('payments'), Partitioned, FromAggregateStream(AccountOfLaterNamedEvents::class)] class () {
            public array $amounts = [];

            #[EventHandler]
            public function whenBalanceChanged(PaidLaterNamed|RefundedWithoutName $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, -2, 7]];
        yield 'partitioned by tag, handled by class' => [fn (): object => new #[Projection('payments'), Partitioned, FromTaggedStream('account')] class () {
            public array $amounts = [];

            #[EventHandler]
            public function whenPaid(PaidLaterNamed $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
        yield 'partitioned by tag, handled by name' => [fn (): object => new #[Projection('payments'), Partitioned, FromTaggedStream('account')] class () {
            public array $amounts = [];

            #[EventHandler('account.paid')]
            public function whenPaid(PaidLaterNamed $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
        yield 'global, handled by parent class' => [fn (): object => new #[Projection('payments'), FromAggregateStream(AccountOfLaterNamedEvents::class)] class () {
            public array $amounts = [];

            #[EventHandler]
            public function whenBalanceChanged(AccountCredited $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
        yield 'global, handled by interface' => [fn (): object => new #[Projection('payments'), FromAggregateStream(AccountOfLaterNamedEvents::class)] class () {
            public array $amounts = [];

            #[EventHandler]
            public function whenBalanceChanged(AccountCredit $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
        yield 'partitioned by aggregate, handled by parent class' => [fn (): object => new #[Projection('payments'), Partitioned, FromAggregateStream(AccountOfLaterNamedEvents::class)] class () {
            public array $amounts = [];

            #[EventHandler]
            public function whenBalanceChanged(AccountCredited $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
        yield 'partitioned by aggregate, handled by interface' => [fn (): object => new #[Projection('payments'), Partitioned, FromAggregateStream(AccountOfLaterNamedEvents::class)] class () {
            public array $amounts = [];

            #[EventHandler]
            public function whenBalanceChanged(AccountCredit $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
        yield 'partitioned by tag, handled by parent class' => [fn (): object => new #[Projection('payments'), Partitioned, FromTaggedStream('account')] class () {
            public array $amounts = [];

            #[EventHandler]
            public function whenBalanceChanged(AccountCredited $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
        yield 'partitioned by tag, handled by interface' => [fn (): object => new #[Projection('payments'), Partitioned, FromTaggedStream('account')] class () {
            public array $amounts = [];

            #[EventHandler]
            public function whenBalanceChanged(AccountCredit $event): void
            {
                $this->amounts[] = $event->amount;
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->amounts = [];
            }
        }, [5, 7]];
    }

    #[DataProvider('projections')]
    public function test_a_projection_built_again_after_the_event_was_named_gets_the_events_stored_before(callable $createProjection, array $amountsOfWholeHistory): void
    {
        $this->deploymentBeforeTheEventWasNamed([$createProjection()])
            ->sendCommandWithRouting('account.open', 'a-1')
            ->sendCommandWithRouting('account.refund', metadata: ['aggregate.id' => 'a-1']);
        $projection = $createProjection();
        $ecotone = $this->deployment([$projection])
            ->sendCommandWithRouting('account.pay', metadata: ['aggregate.id' => 'a-1']);

        $ecotone->deleteProjection('payments')->initializeProjection('payments')->triggerProjection('payments');

        self::assertSame($amountsOfWholeHistory, $projection->amounts);
    }

    #[DataProvider('projections')]
    public function test_a_projection_first_run_after_the_event_was_named_gets_the_events_stored_before(callable $createProjection, array $amountsOfWholeHistory): void
    {
        $this->deploymentBeforeTheEventWasNamed([])
            ->sendCommandWithRouting('account.open', 'a-1')
            ->sendCommandWithRouting('account.refund', metadata: ['aggregate.id' => 'a-1']);
        $projection = $createProjection();

        $this->deployment([$projection])->sendCommandWithRouting('account.pay', metadata: ['aggregate.id' => 'a-1']);

        self::assertSame($amountsOfWholeHistory, $projection->amounts);
    }

    private function deploymentBeforeTheEventWasNamed(array $projections): FlowTestSupport
    {
        return $this->bootstrap(projections: $projections, namedEvents: []);
    }

    private function deployment(array $projections): FlowTestSupport
    {
        $ecotone = $this->bootstrap(projections: $projections, namedEvents: [PaidLaterNamed::class]);
        $ecotone->runConsoleCommand('ecotone:event-store:backfill-tags');

        return $ecotone;
    }

    private function bootstrap(array $projections, array $namedEvents): FlowTestSupport
    {
        $converter = new class () {
            #[Converter]
            public function fromPaid(PaidLaterNamed $event): array
            {
                return ['accountId' => $event->accountId, 'amount' => $event->amount];
            }

            #[Converter]
            public function toPaid(array $event): PaidLaterNamed
            {
                return new PaidLaterNamed($event['accountId'], $event['amount']);
            }

            #[Converter]
            public function fromRefunded(RefundedWithoutName $event): array
            {
                return ['accountId' => $event->accountId, 'amount' => $event->amount];
            }

            #[Converter]
            public function toRefunded(array $event): RefundedWithoutName
            {
                return new RefundedWithoutName($event['accountId'], $event['amount']);
            }
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [AccountOfLaterNamedEvents::class, RefundedWithoutName::class, $converter::class, ...array_map(static fn (object $projection): string => $projection::class, $projections), ...$namedEvents],
            containerOrAvailableServices: [$converter, ...$projections, DbalConnectionFactory::class => self::getConnectionFactory()],
            extensionObjects: [DbalConfiguration::createWithDefaults(), DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->setupDatabaseTables();
    }
}

interface AccountCredit
{
}

readonly class AccountCredited implements AccountCredit
{
    public function __construct(#[EventTag('account')] public string $accountId, public int $amount)
    {
    }
}

#[NamedEvent('account.paid')]
final readonly class PaidLaterNamed extends AccountCredited
{
}

final readonly class RefundedWithoutName
{
    public function __construct(#[EventTag('account')] public string $accountId, public int $amount)
    {
    }
}

#[EventSourcingAggregate]
#[AggregateType('AccountOfLaterNamedEvents')]
final class AccountOfLaterNamedEvents
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $accountId;

    #[CommandHandler('account.open')]
    public static function open(string $accountId): array
    {
        return [new PaidLaterNamed($accountId, 5)];
    }

    #[CommandHandler('account.refund')]
    public function refund(): array
    {
        return [new RefundedWithoutName($this->accountId, -2)];
    }

    #[CommandHandler('account.pay')]
    public function pay(): array
    {
        return [new PaidLaterNamed($this->accountId, 7)];
    }

    #[Apply]
    public function paid(PaidLaterNamed $event): void
    {
        $this->accountId = $event->accountId;
    }

    #[Apply]
    public function refunded(RefundedWithoutName $event): void
    {
        $this->accountId = $event->accountId;
    }
}
