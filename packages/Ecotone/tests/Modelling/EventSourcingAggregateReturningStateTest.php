<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InitState;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Version;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Support\InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Apache-2.0
 *
 * @internal
 */
final class EventSourcingAggregateReturningStateTest extends TestCase
{
    public function test_the_first_event_is_applied_on_the_initial_state_of_a_readonly_aggregate(): void
    {
        $ecotone = $this->bootstrap();

        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));

        $this->assertSame(0, $ecotone->sendQuery(new GetWalletBalanceForReturningStateTest('w-1')));
    }

    public function test_a_readonly_aggregate_is_folded_by_the_state_each_apply_returns(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));
        $ecotone->sendCommand(new DepositForReturningStateTest('w-1', 100));
        $ecotone->sendCommand(new WithdrawForReturningStateTest('w-1', 30));
        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-2'));
        $ecotone->sendCommand(new DepositForReturningStateTest('w-2', 5));

        $this->assertSame(70, $ecotone->sendQuery(new GetWalletBalanceForReturningStateTest('w-1')));
        $this->assertSame(5, $ecotone->sendQuery(new GetWalletBalanceForReturningStateTest('w-2')));
    }

    public function test_a_command_decides_on_the_state_folded_from_earlier_events(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));
        $ecotone->sendCommand(new DepositForReturningStateTest('w-1', 10));

        $this->expectException(InsufficientFundsForReturningStateTest::class);

        $ecotone->sendCommand(new WithdrawForReturningStateTest('w-1', 11));
    }

    public function test_a_readonly_aggregate_seeded_with_events_is_folded_from_them(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->withEventsFor('w-1', WalletForReturningStateTest::class, [
            new WalletOpenedForReturningStateTest('w-1'),
            new MoneyDepositedForReturningStateTest('w-1', 40),
        ]);

        $ecotone->sendCommand(new WithdrawForReturningStateTest('w-1', 15));

        $this->assertSame(25, $ecotone->sendQuery(new GetWalletBalanceForReturningStateTest('w-1')));
    }

    public function test_events_of_a_readonly_aggregate_without_a_version_property_carry_consecutive_versions(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));
        $ecotone->sendCommand(new DepositForReturningStateTest('w-1', 100));
        $ecotone->sendCommand(new DepositTwiceForReturningStateTest('w-1', 10));
        $ecotone->sendCommand(new WithdrawForReturningStateTest('w-1', 30));

        $this->assertSame(
            [1, 2, 3, 4, 5],
            array_map(
                static fn (MessageHeaders $headers): int => $headers->get(MessageHeaders::EVENT_AGGREGATE_VERSION),
                $ecotone->popRecordedEventHeaders(),
            ),
        );
    }

    public function test_the_readonly_aggregate_instance_is_available_with_its_folded_state(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));
        $ecotone->sendCommand(new DepositForReturningStateTest('w-1', 100));

        $wallet = $ecotone->getAggregate(WalletForReturningStateTest::class, 'w-1');

        $this->assertSame('w-1', $wallet->walletId);
        $this->assertSame(100, $wallet->balance);
    }

    public function test_a_version_property_on_a_readonly_aggregate_is_refused_because_ecotone_tracks_its_version(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            VersionedWalletForReturningStateTest::class . ' has #[Apply] methods returning the next state, so every state is a new readonly object that Ecotone cannot write a version into. Remove the #[Version] property $version: Ecotone tracks the version of such an aggregate itself.'
        );

        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [VersionedWalletForReturningStateTest::class],
            enabledModules: [],
        );
    }

    public function test_reading_metadata_in_an_apply_method_returning_the_next_state_without_licence_names_the_open_source_alternative(): void
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [WalletReadingRevisionForReturningStateTest::class],
            enabledModules: [],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Using more parameters than the event and the current state for #[Apply] method: ' . WalletReadingRevisionForReturningStateTest::class . '::opened is part of Enterprise features. Without Enterprise, keep the event and the current state as the only parameters and carry the value you need (for example the time of the change) in the event itself.');

        $ecotone->sendCommand(new OpenWalletForReturningStateTest('w-1'));
    }

    private function bootstrap(): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [WalletForReturningStateTest::class],
            enabledModules: [],
        );
    }
}

final readonly class OpenWalletForReturningStateTest
{
    public function __construct(public string $walletId)
    {
    }
}

final readonly class DepositForReturningStateTest
{
    public function __construct(
        public string $walletId,
        public int $amount,
    ) {
    }
}

final readonly class DepositTwiceForReturningStateTest
{
    public function __construct(
        public string $walletId,
        public int $amount,
    ) {
    }
}

final readonly class WithdrawForReturningStateTest
{
    public function __construct(
        public string $walletId,
        public int $amount,
    ) {
    }
}

final readonly class GetWalletBalanceForReturningStateTest
{
    public function __construct(public string $walletId)
    {
    }
}

final readonly class WalletOpenedForReturningStateTest
{
    public function __construct(public string $walletId)
    {
    }
}

final readonly class MoneyDepositedForReturningStateTest
{
    public function __construct(
        public string $walletId,
        public int $amount,
    ) {
    }
}

final readonly class MoneyWithdrawnForReturningStateTest
{
    public function __construct(
        public string $walletId,
        public int $amount,
    ) {
    }
}

/**
 * @internal
 */
final class InsufficientFundsForReturningStateTest extends RuntimeException
{
}

#[EventSourcingAggregate]
final readonly class WalletForReturningStateTest
{
    public function __construct(
        #[Identifier] public string $walletId,
        public int $balance,
    ) {
    }

    #[InitState]
    public static function initialState(): self
    {
        return new self('', 0);
    }

    #[CommandHandler]
    public static function open(OpenWalletForReturningStateTest $command): array
    {
        return [new WalletOpenedForReturningStateTest($command->walletId)];
    }

    #[CommandHandler]
    public function deposit(DepositForReturningStateTest $command): array
    {
        return [new MoneyDepositedForReturningStateTest($this->walletId, $command->amount)];
    }

    #[CommandHandler]
    public function depositTwice(DepositTwiceForReturningStateTest $command): array
    {
        return [
            new MoneyDepositedForReturningStateTest($this->walletId, $command->amount),
            new MoneyDepositedForReturningStateTest($this->walletId, $command->amount),
        ];
    }

    #[CommandHandler]
    public function withdraw(WithdrawForReturningStateTest $command): array
    {
        if ($command->amount > $this->balance) {
            throw new InsufficientFundsForReturningStateTest();
        }

        return [new MoneyWithdrawnForReturningStateTest($this->walletId, $command->amount)];
    }

    #[QueryHandler]
    public function balance(GetWalletBalanceForReturningStateTest $query): int
    {
        return $this->balance;
    }

    #[Apply]
    public static function opened(WalletOpenedForReturningStateTest $event, self $state): self
    {
        return new self($event->walletId, 0);
    }

    #[Apply]
    public static function deposited(MoneyDepositedForReturningStateTest $event, self $state): self
    {
        return new self($state->walletId, $state->balance + $event->amount);
    }

    #[Apply]
    public static function withdrawn(MoneyWithdrawnForReturningStateTest $event, self $state): self
    {
        return new self($state->walletId, $state->balance - $event->amount);
    }
}

#[EventSourcingAggregate]
final readonly class VersionedWalletForReturningStateTest
{
    public function __construct(
        #[Identifier] public string $walletId,
        #[Version] public int $version,
    ) {
    }

    #[InitState]
    public static function initialState(): self
    {
        return new self('', 0);
    }

    #[CommandHandler]
    public static function open(OpenWalletForReturningStateTest $command): array
    {
        return [new WalletOpenedForReturningStateTest($command->walletId)];
    }

    #[Apply]
    public static function opened(WalletOpenedForReturningStateTest $event, self $state): self
    {
        return new self($event->walletId, 0);
    }
}

#[EventSourcingAggregate]
final readonly class WalletReadingRevisionForReturningStateTest
{
    public function __construct(
        #[Identifier] public string $walletId,
        public int $openedWithRevision,
    ) {
    }

    #[InitState]
    public static function initialState(): self
    {
        return new self('', 0);
    }

    #[CommandHandler]
    public static function open(OpenWalletForReturningStateTest $command): array
    {
        return [new WalletOpenedForReturningStateTest($command->walletId)];
    }

    #[Apply]
    public static function opened(
        WalletOpenedForReturningStateTest $event,
        self $state,
        #[Header(MessageHeaders::REVISION)] int $revision,
    ): self {
        return new self($event->walletId, $revision);
    }
}
