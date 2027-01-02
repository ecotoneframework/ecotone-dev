<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling\DecisionModel;

use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\InMemoryDocumentStore;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Messaging\Conversion\Converter as MediaTypeAwareConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;

use function json_decode;
use function json_encode;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
final class AggregateBackedDecisionModelOfNamedEventsTest extends TestCase
{
    public static function histories(): iterable
    {
        yield 'named events only' => [[new WalletCreditedUnderAName('w-1', 100), new WalletCreditedUnderAName('w-1', 10)], [110, 110, 0]];
        yield 'unnamed events only' => [[new WalletRewardedWithoutAName('w-1', 5), new WalletRewardedWithoutAName('w-1', 2)], [7, 0, 7]];
        yield 'named and unnamed events' => [[new WalletCreditedUnderAName('w-1', 100), new WalletRewardedWithoutAName('w-1', 5), new WalletCreditedUnderAName('w-1', 10)], [115, 110, 5]];
    }

    #[DataProvider('histories')]
    public function test_models_backed_by_one_aggregate_fold_its_events_whether_they_are_named_or_not(array $events, array $expectedSums): void
    {
        $reviews = $this->reviews();
        $ecotone = $this->bootstrap($reviews, DynamicConsistencyBoundaryConfiguration::createWithDefaults())
            ->withEventsFor(identifiers: 'w-1', aggregateClass: WalletOfNamedEvents::class, events: $events);

        $ecotone->sendCommand(new ReviewWalletOfNamedEvents('w-1'));

        $this->assertSame([$expectedSums], $reviews->observedSums);
    }

    #[DataProvider('histories')]
    public function test_snapshots_continue_over_named_and_unnamed_events(array $events, array $expectedSums): void
    {
        $reviews = $this->reviews();
        $ecotone = $this->bootstrap($reviews, $this->snapshotsOfEveryModel())
            ->withEventsFor(identifiers: 'w-1', aggregateClass: WalletOfNamedEvents::class, events: $events);
        $ecotone->sendCommand(new ReviewWalletOfNamedEvents('w-1'));

        $ecotone->sendCommand(new CreditWalletOfNamedEvents('w-1', 1000));
        $ecotone->sendCommand(new ReviewWalletOfNamedEvents('w-1'));

        $this->assertSame([$expectedSums, [$expectedSums[0] + 1000, $expectedSums[1] + 1000, $expectedSums[2]]], $reviews->observedSums);
        $this->assertSame(1, $reviews->observedFoldedEvents[1][0]);
    }

    public function test_a_snapshot_taken_before_the_event_was_named_is_continued_only_by_a_model_folding_no_named_event(): void
    {
        $reviews = $this->reviews();
        $documentStore = InMemoryDocumentStore::createEmpty();
        $history = [new WalletCreditedUnderAName('w-1', 100), new WalletRewardedWithoutAName('w-1', 5)];
        $this->bootstrapDeployment(reviews: $reviews, boundaryConfiguration: $this->snapshotsOfEveryModel(), documentStore: $documentStore, namedEventClasses: [])
            ->withEventsFor(identifiers: 'w-1', aggregateClass: WalletOfNamedEvents::class, events: $history)
            ->sendCommand(new ReviewWalletOfNamedEvents('w-1'));

        $this->bootstrapDeployment(reviews: $reviews, boundaryConfiguration: $this->snapshotsOfEveryModel(), documentStore: $documentStore, namedEventClasses: [WalletCreditedUnderAName::class])
            ->withEventsFor(identifiers: 'w-1', aggregateClass: WalletOfNamedEvents::class, events: $history)
            ->sendCommand(new ReviewWalletOfNamedEvents('w-1'));

        $this->assertSame([[105, 100, 5], [105, 100, 5]], $reviews->observedSums);
        $this->assertSame([[2, 1, 1], [2, 1, 0]], $reviews->observedFoldedEvents);
    }

    private function snapshotsOfEveryModel(): DynamicConsistencyBoundaryConfiguration
    {
        return DynamicConsistencyBoundaryConfiguration::createWithDefaults()
            ->withSnapshotsFor(SumOfNamedAndUnnamedEvents::class, thresholdTrigger: 1)
            ->withSnapshotsFor(SumOfNamedEvents::class, thresholdTrigger: 1)
            ->withSnapshotsFor(SumOfUnnamedEvents::class, thresholdTrigger: 1);
    }

    private function bootstrap(object $reviews, DynamicConsistencyBoundaryConfiguration $boundaryConfiguration): FlowTestSupport
    {
        return $this->bootstrapDeployment(reviews: $reviews, boundaryConfiguration: $boundaryConfiguration, documentStore: InMemoryDocumentStore::createEmpty(), namedEventClasses: [WalletCreditedUnderAName::class]);
    }

    private function bootstrapDeployment(object $reviews, DynamicConsistencyBoundaryConfiguration $boundaryConfiguration, DocumentStore $documentStore, array $namedEventClasses): FlowTestSupport
    {
        $sumConverter = $this->sumConverter();

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [
                WalletOfNamedEvents::class,
                WalletRewardedWithoutAName::class,
                WalletOfNamedEventsReviewed::class,
                SumOfNamedAndUnnamedEvents::class,
                SumOfNamedEvents::class,
                SumOfUnnamedEvents::class,
                $reviews::class,
                $sumConverter::class,
                ...$namedEventClasses,
            ],
            containerOrAvailableServices: [$reviews, $sumConverter, DocumentStore::class => $documentStore],
            extensionObjects: [$boundaryConfiguration],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function reviews(): object
    {
        return new class () {
            public array $observedSums = [];
            public array $observedFoldedEvents = [];

            #[CommandHandler]
            public function review(ReviewWalletOfNamedEvents $command, SumOfNamedAndUnnamedEvents $all, SumOfNamedEvents $named, SumOfUnnamedEvents $unnamed): array
            {
                $this->observedSums[] = [$all->sum, $named->sum, $unnamed->sum];
                $this->observedFoldedEvents[] = [$all->foldedEvents, $named->foldedEvents, $unnamed->foldedEvents];

                return [new WalletOfNamedEventsReviewed($command->walletId)];
            }
        };
    }

    private function sumConverter(): object
    {
        return new #[MediaTypeConverter] class () implements MediaTypeAwareConverter {
            public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
            {
                if ($targetMediaType->isCompatibleWith(MediaType::createApplicationJson())) {
                    return json_encode(['sum' => $source->sum]);
                }

                $modelClass = $targetType->getTypeHint();
                $model = new $modelClass();
                $model->sum = json_decode($source, true)['sum'];

                return $model;
            }

            public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
            {
                return array_intersect([$sourceType->getTypeHint(), $targetType->getTypeHint()], [SumOfNamedAndUnnamedEvents::class, SumOfNamedEvents::class, SumOfUnnamedEvents::class]) !== [];
            }
        };
    }
}

#[NamedEvent('wallet.credited')]
final readonly class WalletCreditedUnderAName
{
    public function __construct(public string $walletId, public int $amount)
    {
    }
}

final readonly class WalletRewardedWithoutAName
{
    public function __construct(public string $walletId, public int $amount)
    {
    }
}

final readonly class WalletOfNamedEventsReviewed
{
    public function __construct(#[EventTag('wallet')] public string $walletId)
    {
    }
}

final readonly class CreditWalletOfNamedEvents
{
    public function __construct(public string $walletId, public int $amount)
    {
    }
}

final readonly class ReviewWalletOfNamedEvents
{
    public function __construct(public string $walletId)
    {
    }
}

#[EventSourcingAggregate]
#[AggregateType('WalletOfNamedEvents')]
final class WalletOfNamedEvents
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $walletId;

    #[CommandHandler]
    public function credit(CreditWalletOfNamedEvents $command): array
    {
        return [new WalletCreditedUnderAName($command->walletId, $command->amount)];
    }

    #[Apply]
    public function credited(WalletCreditedUnderAName $event): void
    {
        $this->walletId = $event->walletId;
    }

    #[Apply]
    public function rewarded(WalletRewardedWithoutAName $event): void
    {
        $this->walletId = $event->walletId;
    }
}

#[DecisionModel(aggregate: WalletOfNamedEvents::class)]
final class SumOfNamedAndUnnamedEvents
{
    public int $sum = 0;
    public int $foldedEvents = 0;

    #[Apply]
    public function credited(WalletCreditedUnderAName $event): void
    {
        $this->sum += $event->amount;
        $this->foldedEvents++;
    }

    #[Apply]
    public function rewarded(WalletRewardedWithoutAName $event): void
    {
        $this->sum += $event->amount;
        $this->foldedEvents++;
    }
}

#[DecisionModel(aggregate: WalletOfNamedEvents::class)]
final class SumOfNamedEvents
{
    public int $sum = 0;
    public int $foldedEvents = 0;

    #[Apply]
    public function credited(WalletCreditedUnderAName $event): void
    {
        $this->sum += $event->amount;
        $this->foldedEvents++;
    }
}

#[DecisionModel(aggregate: WalletOfNamedEvents::class)]
final class SumOfUnnamedEvents
{
    public int $sum = 0;
    public int $foldedEvents = 0;

    #[Apply]
    public function rewarded(WalletRewardedWithoutAName $event): void
    {
        $this->sum += $event->amount;
        $this->foldedEvents++;
    }
}
