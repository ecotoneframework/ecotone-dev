<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Conformance;

use Closure;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\Saga;
use Ecotone\Api\Attribute\TargetIdentifier;
use Ecotone\Api\Attribute\TargetVersion;
use Ecotone\Api\Attribute\Version;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Api\Modelling\WithEvents;
use Ecotone\Api\Modelling\WithImmutableEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class StateStoredRepositoryConformanceTest extends DbalMessagingTestCase
{
    private const KNOWN_DIVERGENCES = [
        'R1' => [
            'sides' => 'a save refused for a stale version — the in-memory repository hands the handler the stored instance, so the change the handler made stays in it; both document stores hand it a copy, so the stored aggregate is unchanged',
            'cases' => ['test_a_refused_save_leaves_the_stored_aggregate_as_it_was' => ['in-memory']],
        ],
    ];

    public static function implementations(): iterable
    {
        yield 'in-memory' => ['in-memory'];
        yield 'document-store-in-memory' => ['document-store-in-memory'];
        yield 'document-store-dbal' => ['document-store-dbal'];
    }

    public function test_every_known_divergence_names_a_case_of_this_suite(): void
    {
        foreach (self::KNOWN_DIVERGENCES as $knownDivergence) {
            foreach (array_keys($knownDivergence['cases']) as $case) {
                self::assertContains($case, get_class_methods($this));
            }
        }
    }

    #[DataProvider('implementations')]
    public function test_a_command_carrying_the_current_version_changes_the_aggregate(string $implementation): void
    {
        $this->conformanceCase($implementation, function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommand(new OpenTicketForRepositoryConformance('t-1', 'One'));

            $ecotone->sendCommand(new RenameTicketForRepositoryConformance('t-1', 1, 'Renamed'));

            self::assertSame('Renamed', $ecotone->sendQueryWithRouting('repositoryConformance.title', metadata: ['aggregate.id' => 't-1']));
            self::assertSame(2, $ecotone->sendQueryWithRouting('repositoryConformance.version', metadata: ['aggregate.id' => 't-1']));
        });
    }

    #[DataProvider('implementations')]
    public function test_a_command_carrying_a_stale_version_is_refused(string $implementation): void
    {
        $this->conformanceCase($implementation, function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommand(new OpenTicketForRepositoryConformance('t-1', 'One'));
            $ecotone->sendCommand(new RenameTicketForRepositoryConformance('t-1', 1, 'Renamed'));

            try {
                $ecotone->sendCommand(new RenameTicketForRepositoryConformance('t-1', 1, 'Renamed again'));
                self::fail('Expected the stale version to be refused');
            } catch (ConcurrencyException $exception) {
                self::assertStringContainsString('Aggregate ' . TicketForRepositoryConformance::class . ' t-1 was loaded at version 1, but it is at version 2 now', $exception->getMessage());
                self::assertStringContainsString('Load it again and retry the command', $exception->getMessage());
                self::assertStringContainsString('A command sent inside a transaction that is already open is not retried by Ecotone: retry the work that opened the transaction.', $exception->getMessage());
            }

            self::assertSame(2, $ecotone->sendQueryWithRouting('repositoryConformance.version', metadata: ['aggregate.id' => 't-1']));
        });
    }

    #[DataProvider('implementations')]
    public function test_a_refused_save_leaves_the_stored_aggregate_as_it_was(string $implementation): void
    {
        $this->conformanceCase($implementation, function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommand(new OpenTicketForRepositoryConformance('t-1', 'One'));
            $ecotone->sendCommand(new RenameTicketForRepositoryConformance('t-1', 1, 'Renamed'));

            try {
                $ecotone->sendCommand(new RenameTicketForRepositoryConformance('t-1', 1, 'Renamed again'));
            } catch (ConcurrencyException) {
            }

            self::assertSame('Renamed', $ecotone->sendQueryWithRouting('repositoryConformance.title', metadata: ['aggregate.id' => 't-1']));
        });
    }

    #[DataProvider('implementations')]
    public function test_creating_an_aggregate_under_an_id_that_is_already_stored_is_refused(string $implementation): void
    {
        $this->conformanceCase($implementation, function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommand(new OpenTicketForRepositoryConformance('t-1', 'One'));

            try {
                $ecotone->sendCommand(new OpenTicketForRepositoryConformance('t-1', 'Two'));
                self::fail('Expected the stored aggregate to be kept');
            } catch (ConcurrencyException) {
            }

            self::assertSame('One', $ecotone->sendQueryWithRouting('repositoryConformance.title', metadata: ['aggregate.id' => 't-1']));
        });
    }

    #[DataProvider('implementations')]
    public function test_a_handler_chained_after_creating_a_versioned_aggregate_saves_it_again(string $implementation): void
    {
        $this->conformanceCase($implementation, function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('repositoryConformance.openLabelled', metadata: ['ticketId' => 't-1', 'label' => 'Labelled']);

            self::assertSame('Labelled', $ecotone->sendQueryWithRouting('repositoryConformance.title', metadata: ['aggregate.id' => 't-1']));
            self::assertSame(2, $ecotone->sendQueryWithRouting('repositoryConformance.version', metadata: ['aggregate.id' => 't-1']));
        });
    }

    #[DataProvider('implementations')]
    public function test_a_handler_chained_after_changing_a_versioned_aggregate_saves_it_again(string $implementation): void
    {
        $this->conformanceCase($implementation, function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommand(new OpenTicketForRepositoryConformance('t-1', 'One'));

            $ecotone->sendCommandWithRouting('repositoryConformance.relabel', metadata: ['ticketId' => 't-1', 'label' => 'Relabelled']);

            self::assertSame('Relabelled', $ecotone->sendQueryWithRouting('repositoryConformance.title', metadata: ['aggregate.id' => 't-1']));
            self::assertSame(3, $ecotone->sendQueryWithRouting('repositoryConformance.version', metadata: ['aggregate.id' => 't-1']));
        });
    }

    #[DataProvider('implementations')]
    public function test_a_handler_chained_after_creating_an_aggregate_without_a_version_saves_it_again(string $implementation): void
    {
        $this->conformanceCase($implementation, function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('repositoryConformance.note.openLabelled', metadata: ['noteId' => 'n-1', 'label' => 'Labelled']);

            self::assertSame('Labelled', $ecotone->sendQueryWithRouting('repositoryConformance.note.text', metadata: ['aggregate.id' => 'n-1']));
        });
    }

    #[DataProvider('implementations')]
    public function test_a_handler_chained_after_changing_an_aggregate_without_a_version_saves_it_again(string $implementation): void
    {
        $this->conformanceCase($implementation, function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('repositoryConformance.note.openLabelled', metadata: ['noteId' => 'n-1', 'label' => 'Labelled']);

            $ecotone->sendCommandWithRouting('repositoryConformance.note.relabel', metadata: ['noteId' => 'n-1', 'label' => 'Relabelled']);

            self::assertSame('Relabelled', $ecotone->sendQueryWithRouting('repositoryConformance.note.text', metadata: ['aggregate.id' => 'n-1']));
        });
    }

    #[DataProvider('implementations')]
    public function test_an_aggregate_recording_events_is_loaded_back_after_it_was_saved(string $implementation): void
    {
        $this->conformanceCase($implementation, function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('repositoryConformance.journal.open', metadata: ['journalId' => 'j-1']);

            $ecotone->sendCommandWithRouting('repositoryConformance.journal.write', metadata: ['journalId' => 'j-1', 'entry' => 'first']);
            $ecotone->sendCommandWithRouting('repositoryConformance.journal.write', metadata: ['journalId' => 'j-1', 'entry' => 'second']);

            self::assertSame(['first', 'second'], $ecotone->sendQueryWithRouting('repositoryConformance.journal.entries', metadata: ['aggregate.id' => 'j-1']));
        });
    }

    #[DataProvider('implementations')]
    public function test_a_saga_recording_events_is_loaded_back_after_it_was_saved(string $implementation): void
    {
        $this->conformanceCase($implementation, function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('repositoryConformance.journal.open', metadata: ['journalId' => 'j-1']);

            $ecotone->sendCommandWithRouting('repositoryConformance.journal.write', metadata: ['journalId' => 'j-1', 'entry' => 'first']);
            $ecotone->sendCommandWithRouting('repositoryConformance.journal.write', metadata: ['journalId' => 'j-1', 'entry' => 'second']);

            self::assertSame(2, $ecotone->sendQueryWithRouting('repositoryConformance.journey.entriesSeen', metadata: ['aggregate.id' => 'j-1']));
        });
    }

    #[DataProvider('implementations')]
    public function test_the_state_an_aggregate_and_a_saga_return_is_stored_with_its_version_and_without_the_published_events(string $implementation): void
    {
        $this->conformanceCase($implementation, function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('repositoryConformance.parcel.open', 'p-1');
            $ecotone->sendCommandWithRouting('repositoryConformance.parcel.weigh', 5, metadata: ['aggregate.id' => 'p-1']);
            $ecotone->sendCommandWithRouting('repositoryConformance.parcel.weigh', 7, metadata: ['aggregate.id' => 'p-1']);

            self::assertEquals(
                [new ParcelOpenedForRepositoryConformance('p-1'), new ParcelWeighedForRepositoryConformance('p-1', 5), new ParcelWeighedForRepositoryConformance('p-1', 7)],
                $ecotone->popRecordedEvents(),
            );
            self::assertEquals(new ParcelForRepositoryConformance(parcelId: 'p-1', weight: 7, version: 3), $ecotone->getAggregate(ParcelForRepositoryConformance::class, 'p-1'));
            self::assertEquals(new ParcelScaleForRepositoryConformance('p-1', 2), $ecotone->getSaga(ParcelScaleForRepositoryConformance::class, 'p-1'));
        });
    }

    #[DataProvider('implementations')]
    public function test_a_returned_state_decided_on_a_stale_version_is_refused(string $implementation): void
    {
        $this->conformanceCase($implementation, function (FlowTestSupport $ecotone): void {
            $ecotone->sendCommandWithRouting('repositoryConformance.parcel.open', 'p-1');

            try {
                $ecotone->sendCommandWithRouting('repositoryConformance.parcel.weighWhileAnotherWeighingLands', metadata: ['aggregate.id' => 'p-1']);
                self::fail('Expected the stale state to be refused');
            } catch (ConcurrencyException $exception) {
                self::assertStringContainsString('Aggregate ' . ParcelForRepositoryConformance::class . ' p-1 was loaded at version 1, but it is at version 2 now', $exception->getMessage());
            }
        });
    }

    public function test_a_returned_state_is_rolled_back_when_a_subscriber_of_its_event_fails(): void
    {
        $subscriber = $this->subscriberFailingOnTheFirstWeighing();
        $ecotone = $this->bootstrapParcelWith($subscriber, instantRetries: false);
        $ecotone->sendCommandWithRouting('repositoryConformance.parcel.open', 'p-1');

        try {
            $ecotone->sendCommandWithRouting('repositoryConformance.parcel.weigh', 5, metadata: ['aggregate.id' => 'p-1']);
            self::fail('Expected the subscriber to fail');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('the scale is offline', $exception->getMessage());
        }
        self::assertEquals(new ParcelForRepositoryConformance(parcelId: 'p-1', weight: 0, version: 1), $ecotone->getAggregate(ParcelForRepositoryConformance::class, 'p-1'));

        $ecotone->sendCommandWithRouting('repositoryConformance.parcel.weigh', 5, metadata: ['aggregate.id' => 'p-1']);

        self::assertEquals(new ParcelForRepositoryConformance(parcelId: 'p-1', weight: 5, version: 2), $ecotone->getAggregate(ParcelForRepositoryConformance::class, 'p-1'));
        self::assertSame([5], $subscriber->weighed);
    }

    public function test_a_retried_command_saves_the_returned_state_once(): void
    {
        $subscriber = $this->subscriberFailingOnTheFirstWeighing();
        $ecotone = $this->bootstrapParcelWith($subscriber, instantRetries: true);
        $ecotone->sendCommandWithRouting('repositoryConformance.parcel.open', 'p-1');

        $ecotone->sendCommandWithRouting('repositoryConformance.parcel.weigh', 5, metadata: ['aggregate.id' => 'p-1']);

        self::assertEquals(new ParcelForRepositoryConformance(parcelId: 'p-1', weight: 5, version: 2), $ecotone->getAggregate(ParcelForRepositoryConformance::class, 'p-1'));
        self::assertSame(2, $subscriber->attempts);
        self::assertSame([5], $subscriber->weighed);
    }

    private function subscriberFailingOnTheFirstWeighing(): object
    {
        return new class () {
            public int $attempts = 0;

            public array $weighed = [];

            #[EventHandler]
            public function whenWeighed(ParcelWeighedForRepositoryConformance $event): void
            {
                if (++$this->attempts === 1) {
                    throw new RuntimeException('the scale is offline');
                }

                $this->weighed[] = $event->weight;
            }
        };
    }

    private function bootstrapParcelWith(object $subscriber, bool $instantRetries): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: [ParcelForRepositoryConformance::class, $subscriber::class],
            containerOrAvailableServices: [$subscriber, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                DbalConfiguration::createWithDefaults()
                    ->withDocumentStore(enableDocumentStoreStateStoredRepository: true)
                    ->withTransactionOnCommandBus(true),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries($instantRetries),
        );
    }

    private function conformanceCase(string $implementation, Closure $case): void
    {
        $target = $this->targetOf($implementation);
        $knownDivergence = $this->knownDivergenceOf($this->name(), $target);
        if ($knownDivergence === null) {
            $case($this->bootstrap($implementation));

            return;
        }

        try {
            $case($this->bootstrap($implementation));
        } catch (Throwable $divergence) {
            self::markTestSkipped("Known divergence {$knownDivergence['id']} on {$target}: {$knownDivergence['sides']}. This run: " . strtok($divergence->getMessage(), "\n"));
        }

        self::fail(
            "Known divergence {$knownDivergence['id']} is recorded for '{$knownDivergence['selector']}' on {$this->name()}, but the case now passes on {$target}. "
            . "Remove '{$knownDivergence['selector']}' from {$knownDivergence['id']} in KNOWN_DIVERGENCES, so the case runs there and a new divergence fails the suite again."
        );
    }

    /**
     * @return array{id: string, selector: string, sides: string}|null
     */
    private function knownDivergenceOf(string $case, string $target): ?array
    {
        foreach (self::KNOWN_DIVERGENCES as $id => $knownDivergence) {
            foreach ($knownDivergence['cases'][$case] ?? [] as $selector) {
                if ($selector === $target || str_starts_with($target, $selector . ':')) {
                    return ['id' => $id, 'selector' => $selector, 'sides' => $knownDivergence['sides']];
                }
            }
        }

        return null;
    }

    private function targetOf(string $implementation): string
    {
        if ($implementation !== 'document-store-dbal') {
            return $implementation;
        }

        $platform = $this->getConnection()->getDatabasePlatform();

        return 'document-store-dbal:' . match (true) {
            $platform instanceof MariaDBPlatform => 'mariadb',
            $platform instanceof AbstractMySQLPlatform => 'mysql',
            $platform instanceof PostgreSQLPlatform => 'pgsql',
            $platform instanceof SQLitePlatform => 'sqlite',
        };
    }

    private function bootstrap(string $implementation): FlowTestSupport
    {
        $classesToResolve = [TicketForRepositoryConformance::class, OpenTicketForRepositoryConformance::class, RenameTicketForRepositoryConformance::class, NoteForRepositoryConformance::class, JournalForRepositoryConformance::class, JourneyForRepositoryConformance::class, ParcelForRepositoryConformance::class, ParcelScaleForRepositoryConformance::class];

        if ($implementation === 'in-memory') {
            return $this->bootstrapFlowTesting(classesToResolve: $classesToResolve, enabledModules: [], testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false));
        }

        return $this->bootstrapFlowTesting(
            classesToResolve: $classesToResolve,
            containerOrAvailableServices: $implementation === 'document-store-in-memory' ? [] : [DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDocumentStore(enableDocumentStoreStateStoredRepository: true)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
    }
}

#[Aggregate]
final class TicketForRepositoryConformance
{
    #[Version]
    private int $version = 0;

    private function __construct(
        #[Identifier] private string $ticketId,
        private string $title,
    ) {
    }

    #[CommandHandler]
    public static function open(OpenTicketForRepositoryConformance $command): self
    {
        return new self($command->ticketId, $command->title);
    }

    #[CommandHandler]
    public function rename(RenameTicketForRepositoryConformance $command): void
    {
        $this->title = $command->title;
    }

    #[CommandHandler(routingKey: 'repositoryConformance.openLabelled', outputChannelName: 'repositoryConformance.label', identifierMetadataMapping: ['ticketId' => 'ticketId'])]
    public static function openLabelled(#[Header('ticketId')] string $ticketId): self
    {
        return new self($ticketId, 'Untitled');
    }

    #[CommandHandler(routingKey: 'repositoryConformance.relabel', outputChannelName: 'repositoryConformance.label', identifierMetadataMapping: ['ticketId' => 'ticketId'])]
    public function relabel(#[Header('label')] string $label): string
    {
        return $label;
    }

    #[CommandHandler(routingKey: 'repositoryConformance.label')]
    public function label(#[Header('label')] string $label): void
    {
        $this->title = $label;
    }

    #[QueryHandler('repositoryConformance.title')]
    public function title(): string
    {
        return $this->title;
    }

    #[QueryHandler('repositoryConformance.version')]
    public function version(): int
    {
        return $this->version;
    }
}

#[Aggregate]
final class NoteForRepositoryConformance
{
    private function __construct(
        #[Identifier] private string $noteId,
        private string $text,
    ) {
    }

    #[CommandHandler(routingKey: 'repositoryConformance.note.openLabelled', outputChannelName: 'repositoryConformance.note.label', identifierMetadataMapping: ['noteId' => 'noteId'])]
    public static function openLabelled(#[Header('noteId')] string $noteId): self
    {
        return new self($noteId, 'Untitled');
    }

    #[CommandHandler(routingKey: 'repositoryConformance.note.relabel', outputChannelName: 'repositoryConformance.note.label', identifierMetadataMapping: ['noteId' => 'noteId'])]
    public function relabel(#[Header('label')] string $label): string
    {
        return $label;
    }

    #[CommandHandler(routingKey: 'repositoryConformance.note.label')]
    public function label(#[Header('label')] string $label): void
    {
        $this->text = $label;
    }

    #[QueryHandler('repositoryConformance.note.text')]
    public function text(): string
    {
        return $this->text;
    }
}

final readonly class OpenTicketForRepositoryConformance
{
    public function __construct(public string $ticketId, public string $title)
    {
    }
}

final readonly class RenameTicketForRepositoryConformance
{
    public function __construct(
        #[TargetIdentifier] public string $ticketId,
        #[TargetVersion] public int $version,
        public string $title,
    ) {
    }
}

#[Aggregate]
final class JournalForRepositoryConformance
{
    use WithEvents;

    /**
     * @param string[] $entries
     */
    private function __construct(
        #[Identifier] private string $journalId,
        private array $entries,
    ) {
    }

    #[CommandHandler(routingKey: 'repositoryConformance.journal.open', identifierMetadataMapping: ['journalId' => 'journalId'])]
    public static function open(#[Header('journalId')] string $journalId): self
    {
        $journal = new self($journalId, []);
        $journal->recordThat(new JournalOpenedForRepositoryConformance($journalId));

        return $journal;
    }

    #[CommandHandler(routingKey: 'repositoryConformance.journal.write', identifierMetadataMapping: ['journalId' => 'journalId'])]
    public function write(#[Header('entry')] string $entry): void
    {
        $this->entries[] = $entry;
        $this->recordThat(new JournalEntryWrittenForRepositoryConformance($this->journalId, $entry));
    }

    /**
     * @return string[]
     */
    #[QueryHandler('repositoryConformance.journal.entries')]
    public function entries(): array
    {
        return $this->entries;
    }
}

#[Saga]
final class JourneyForRepositoryConformance
{
    use WithEvents;

    private function __construct(
        #[Identifier] private string $journalId,
        private int $entriesSeen,
    ) {
    }

    #[EventHandler]
    public static function start(JournalOpenedForRepositoryConformance $event): self
    {
        return new self($event->journalId, 0);
    }

    #[EventHandler]
    public function whenEntryWritten(JournalEntryWrittenForRepositoryConformance $event): void
    {
        $this->entriesSeen++;
    }

    #[QueryHandler('repositoryConformance.journey.entriesSeen')]
    public function entriesSeen(): int
    {
        return $this->entriesSeen;
    }
}

final readonly class JournalOpenedForRepositoryConformance
{
    public function __construct(public string $journalId)
    {
    }
}

final readonly class JournalEntryWrittenForRepositoryConformance
{
    public function __construct(public string $journalId, public string $entry)
    {
    }
}

#[Aggregate]
final readonly class ParcelForRepositoryConformance
{
    use WithImmutableEvents;

    public function __construct(
        #[Identifier] public string $parcelId,
        public int $weight,
        #[Version] public int $version = 0,
    ) {
    }

    #[CommandHandler('repositoryConformance.parcel.open')]
    public static function open(string $parcelId): self
    {
        return (new self($parcelId, 0))->recordThat(new ParcelOpenedForRepositoryConformance($parcelId));
    }

    #[CommandHandler('repositoryConformance.parcel.weigh')]
    public function weigh(int $weight): self
    {
        return (new self($this->parcelId, $weight))->recordThat(new ParcelWeighedForRepositoryConformance($this->parcelId, $weight));
    }

    #[CommandHandler('repositoryConformance.parcel.weighWhileAnotherWeighingLands')]
    public function weighWhileAnotherWeighingLands(#[Reference] CommandBus $commandBus): self
    {
        $commandBus->sendWithRouting('repositoryConformance.parcel.weigh', 5, metadata: ['aggregate.id' => $this->parcelId]);

        return new self($this->parcelId, 9);
    }
}

#[Saga]
final readonly class ParcelScaleForRepositoryConformance
{
    public function __construct(#[Identifier] public string $parcelId, public int $weighings)
    {
    }

    #[EventHandler]
    public static function start(ParcelOpenedForRepositoryConformance $event): self
    {
        return new self($event->parcelId, 0);
    }

    #[EventHandler]
    public function whenWeighed(ParcelWeighedForRepositoryConformance $event): self
    {
        return new self($this->parcelId, $this->weighings + 1);
    }
}

final readonly class ParcelOpenedForRepositoryConformance
{
    public function __construct(public string $parcelId)
    {
    }
}

final readonly class ParcelWeighedForRepositoryConformance
{
    public function __construct(public string $parcelId, public int $weight)
    {
    }
}
