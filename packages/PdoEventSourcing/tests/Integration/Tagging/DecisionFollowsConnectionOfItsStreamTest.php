<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration\Tagging;

use Closure;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\InMemoryDocumentStore;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\MessagingSystemContainer;
use Ecotone\Messaging\Conversion\Converter as MediaTypeAwareConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Test\LicenceTesting;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;
use Throwable;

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
final class DecisionFollowsConnectionOfItsStreamTest extends EventSourcingMessagingTestCase
{
    public function test_a_decision_on_a_connection_without_a_transaction_names_the_connection_and_how_to_open_one(): void
    {
        $handler = $this->handlerAppendingOnTheSecondConnection();
        $ecotone = $this->bootstrapOutsideOfFlowTesting($handler, $this->dbalConfiguration());

        $exception = $this->refusalOf(fn () => $ecotone->getCommandBus()->sendWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first')));

        self::assertSame(DbalEventSourcingErrorCode::TaggedAppendWithoutTransaction->value, $exception->getCode());
        self::assertStringContainsString('requires an active database transaction on the connection `second_connection`', $exception->getMessage());
        self::assertStringContainsString('DbalConfiguration opens the transaction of a message on `' . DbalConnectionFactory::class . '`', $exception->getMessage());
        self::assertStringContainsString("DbalConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames([DbalConnectionFactory::class, 'second_connection'])", $exception->getMessage());
        self::assertStringNotContainsString('withTransactionOnCommandBus', $exception->getMessage());
    }

    public function test_a_decision_on_a_connection_with_transactions_switched_off_is_told_to_switch_them_on(): void
    {
        $handler = $this->handlerAppendingOnTheSecondConnection();
        $ecotone = $this->bootstrapOutsideOfFlowTesting($handler, $this->dbalConfiguration()->withDefaultConnectionReferenceNames([DbalConnectionReference::DEFAULT, 'second_connection'])->withTransactionOnCommandBus(false));

        $exception = $this->refusalOf(fn () => $ecotone->getCommandBus()->sendWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first')));

        self::assertStringContainsString('on the connection `second_connection`', $exception->getMessage());
        self::assertStringContainsString('withTransactionOnCommandBus(true)', $exception->getMessage());
        self::assertStringNotContainsString('withDefaultConnectionReferenceNames', $exception->getMessage());
    }

    public function test_a_tag_backfill_on_a_connection_without_a_transaction_names_the_connection_and_how_to_open_one(): void
    {
        $ecotone = $this->bootstrap([$this->handlerAppendingOnTheSecondConnection()]);

        $exception = $this->refusalOf(fn () => $ecotone->runConsoleCommand('ecotone:event-store:backfill-tags', ['stream' => 'second_stream']));

        self::assertSame(DbalEventSourcingErrorCode::TagBackfillWithoutTransaction->value, $exception->getCode());
        self::assertStringContainsString('requires an active database transaction on the connection `second_connection`', $exception->getMessage());
        self::assertStringContainsString("withDefaultConnectionReferenceNames([DbalConnectionFactory::class, 'second_connection'])", $exception->getMessage());
    }

    private function handlerAppendingOnTheSecondConnection(): object
    {
        return new class () {
            public array $seen = [];
            public ?Closure $whileDeciding = null;

            #[CommandHandler('use')]
            #[Stream('second_stream', connectionReferenceName: 'second_connection')]
            public function use(UseVoucherOnAnotherConnection $command, VoucherUsesOnAnotherConnection $uses): array
            {
                $this->seen[] = $uses->notes;
                $this->whileDeciding?->__invoke();

                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };
    }

    private function refusalOf(callable $operation): ConfigurationException|InvalidArgumentException
    {
        try {
            $operation();
        } catch (ConfigurationException|InvalidArgumentException $exception) {
            return $exception;
        } catch (Throwable $exception) {
            self::fail($exception::class . ': ' . $exception->getMessage());
        }

        self::fail('Nothing was refused');
    }

    /**
     * @param object[] $handlers
     * @param class-string[] $classes
     */
    private function bootstrap(array $handlers, bool $inMemory = false, array $classes = [], bool $withModel = true, ?InMemoryDocumentStore $snapshots = null): FlowTestSupport
    {
        if ($inMemory) {
            return $this->flowTestOf($handlers, $classes, [], [], setUpTables: false, withModel: $withModel, snapshots: $snapshots);
        }

        $this->setUpTagTablesOnTheSecondConnection();

        return $this->flowTestOf(
            handlers: $handlers,
            classes: $classes,
            connections: $this->bothConnections(),
            extensionObjects: [EventSourcingConfiguration::createWithDefaults(), $this->dbalConfiguration()],
            setUpTables: true,
            withModel: $withModel,
            snapshots: $snapshots,
        );
    }

    private function bootstrapOutsideOfFlowTesting(object $handler, DbalConfiguration $dbalConfiguration): MessagingSystemContainer
    {
        $this->bootstrap([$handler]);
        $stream = $this->secondStream();

        return EcotoneLite::bootstrap(
            classesToResolve: [$stream::class, $handler::class, VoucherConvertersOnAnotherConnection::class, VoucherUsedOnAnotherConnection::class, VoucherUsesOnAnotherConnection::class],
            containerOrAvailableServices: [$stream, $handler, new VoucherConvertersOnAnotherConnection(), ...$this->bothConnections()],
            extensionObjects: [EventSourcingConfiguration::createWithDefaults(), DynamicConsistencyBoundaryConfiguration::createWithDefaults(), $dbalConfiguration],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function setUpTagTablesOnTheSecondConnection(): void
    {
        $this->flowTestOf(
            handlers: [],
            classes: [],
            connections: $this->bothConnections(),
            extensionObjects: [EventSourcingConfiguration::create('second_connection'), $this->dbalConfiguration()],
            setUpTables: true,
        );
    }

    private function setUpStreamAndTagTablesOn(object $connection): void
    {
        $stream = new #[Stream('tenant_stream', connectionReferenceName: DbalConnectionReference::DEFAULT)] class () {
        };

        $this->flowTestOf(
            handlers: [$stream],
            classes: [],
            connections: [DbalConnectionFactory::class => $connection, 'second_connection' => $connection],
            extensionObjects: [EventSourcingConfiguration::createWithDefaults(), $this->dbalConfiguration()],
            setUpTables: true,
        );
    }

    private function secondStream(): object
    {
        return new #[Stream('second_stream', connectionReferenceName: 'second_connection')] class () {
        };
    }

    /**
     * @return array<string, object>
     */
    private function bothConnections(): array
    {
        return [DbalConnectionFactory::class => $this->connectionForTenantA(), 'second_connection' => $this->connectionForTenantB()];
    }

    private function dbalConfiguration(): DbalConfiguration
    {
        return DbalConfiguration::createWithDefaults()->withDeduplication(false)->withDeadLetter(false);
    }

    /**
     * @param object[] $handlers
     * @param class-string[] $classes
     * @param array<string, object> $connections
     * @param object[] $extensionObjects
     */
    private function flowTestOf(array $handlers, array $classes, array $connections, array $extensionObjects, bool $setUpTables, bool $withModel = true, ?InMemoryDocumentStore $snapshots = null): FlowTestSupport
    {
        $services = [...$handlers, new VoucherConvertersOnAnotherConnection(), ...($snapshots !== null ? [new VoucherUsesConverterOnAnotherConnection()] : [])];
        if (! isset($connections['tenant_a_connection'])) {
            $services[] = $this->secondStream();
        }
        $boundary = DynamicConsistencyBoundaryConfiguration::createWithDefaults();

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [
                ...array_map(static fn (object $service): string => $service::class, $services),
                ...$classes,
                VoucherUsedOnAnotherConnection::class,
                ...($withModel ? [VoucherUsesOnAnotherConnection::class] : []),
            ],
            containerOrAvailableServices: [...$services, ...$connections, ...($snapshots === null ? [] : ['snapshot_documents' => $snapshots])],
            extensionObjects: [
                $snapshots === null ? $boundary : $boundary->withSnapshotsFor(VoucherUsesOnAnotherConnection::class, 1, 'snapshot_documents'),
                ...$extensionObjects,
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap($setUpTables)->withDefaultInstantRetries(false),
        );
    }
}

final readonly class UseVoucherOnAnotherConnection
{
    public function __construct(#[EventTag('voucher')] public string $voucherId, public string $note)
    {
    }
}

final readonly class VoucherRequestedOnAnotherConnection
{
    public function __construct(#[EventTag('voucher')] public string $voucherId, public string $note)
    {
    }
}

final readonly class PlainBookOpenedOnAnotherConnection
{
    public function __construct(public string $voucherId)
    {
    }
}

final readonly class VoucherUsedOnAnotherConnection
{
    public function __construct(#[EventTag('voucher')] public string $voucherId, public string $note)
    {
    }
}

#[DecisionModel]
final class VoucherUsesOnAnotherConnection
{
    public array $notes = [];

    #[Apply]
    public function used(VoucherUsedOnAnotherConnection $event): void
    {
        $this->notes[] = $event->note;
    }
}

#[DecisionModel(aggregate: VoucherBookOnAnotherConnection::class)]
final class NotesOfBookOnAnotherConnection
{
    public array $notes = [];

    #[Apply]
    public function used(VoucherUsedOnAnotherConnection $event): void
    {
        $this->notes[] = $event->note;
    }
}

#[EventSourcingAggregate]
#[AggregateType('voucher_book')]
#[Stream('second_books', connectionReferenceName: 'second_connection')]
final class VoucherBookOnAnotherConnection
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $voucherId;

    #[CommandHandler('book.open')]
    public static function open(UseVoucherOnAnotherConnection $command): array
    {
        return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
    }

    #[CommandHandler('book.rename')]
    public function rename(UseVoucherOnAnotherConnection $command): array
    {
        return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
    }

    #[CommandHandler('book.use')]
    public function use(UseVoucherOnAnotherConnection $command, VoucherUsesOnAnotherConnection $uses): array
    {
        return [new VoucherUsedOnAnotherConnection($command->voucherId, 'seen ' . count($uses->notes))];
    }

    #[Apply]
    public function used(VoucherUsedOnAnotherConnection $event): void
    {
        $this->voucherId = $event->voucherId;
    }
}

#[EventSourcingAggregate]
#[AggregateType('plain_voucher_book')]
#[Stream('second_books', connectionReferenceName: 'second_connection')]
final class PlainVoucherBookOnAnotherConnection
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $voucherId;

    #[Apply]
    public function opened(PlainBookOpenedOnAnotherConnection $event): void
    {
        $this->voucherId = $event->voucherId;
    }
}

#[Aggregate]
#[AggregateType('voucher_card')]
final class VoucherCardOnDefaultConnection
{
    #[Identifier]
    private string $voucherId;

    #[CommandHandler('card.open')]
    public static function open(UseVoucherOnAnotherConnection $command): self
    {
        $card = new self();
        $card->voucherId = $command->voucherId;

        return $card;
    }
}

final class VoucherConvertersOnAnotherConnection
{
    #[Converter]
    public function fromEvent(VoucherUsedOnAnotherConnection $event): array
    {
        return ['voucherId' => $event->voucherId, 'note' => $event->note];
    }

    #[Converter]
    public function toEvent(array $event): VoucherUsedOnAnotherConnection
    {
        return new VoucherUsedOnAnotherConnection($event['voucherId'], $event['note']);
    }
}

#[MediaTypeConverter]
final class VoucherUsesConverterOnAnotherConnection implements MediaTypeAwareConverter
{
    public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
    {
        if ($targetMediaType->isCompatibleWith(MediaType::createApplicationJson())) {
            return json_encode($source->notes, JSON_THROW_ON_ERROR);
        }

        $uses = new VoucherUsesOnAnotherConnection();
        $uses->notes = json_decode($source, true, 512, JSON_THROW_ON_ERROR);

        return $uses;
    }

    public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
    {
        return $sourceType->getTypeHint() === VoucherUsesOnAnotherConnection::class || $targetType->getTypeHint() === VoucherUsesOnAnotherConnection::class;
    }
}
