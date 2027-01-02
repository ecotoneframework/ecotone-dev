<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration\Tagging;

use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Messaging\Conversion\Converter as MediaTypeAwareConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;

use function json_decode;
use function json_encode;

use PHPUnit\Framework\Attributes\DataProvider;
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
 *
 * @internal
 */
final class AggregateBackedDecisionModelOfNamedEventsDbalTest extends EventSourcingMessagingTestCase
{
    public static function histories(): iterable
    {
        yield 'named events only' => [[new WalletCreditedUnderANameInDatabase('w-1', 100), new WalletCreditedUnderANameInDatabase('w-1', 10)], [110, 110, 0]];
        yield 'unnamed events only' => [[new WalletRewardedWithoutANameInDatabase('w-1', 5), new WalletRewardedWithoutANameInDatabase('w-1', 2)], [7, 0, 7]];
        yield 'named and unnamed events' => [[new WalletCreditedUnderANameInDatabase('w-1', 100), new WalletRewardedWithoutANameInDatabase('w-1', 5), new WalletCreditedUnderANameInDatabase('w-1', 10)], [115, 110, 5]];
    }

    #[DataProvider('histories')]
    public function test_models_backed_by_one_aggregate_fold_its_events_whether_they_are_named_or_not(array $events, array $expectedSums): void
    {
        $reviews = $this->reviews();
        $ecotone = $this->bootstrap($reviews, DynamicConsistencyBoundaryConfiguration::createWithDefaults())
            ->withEventsFor(identifiers: 'w-1', aggregateClass: WalletOfNamedEventsInDatabase::class, events: $events);

        $ecotone->sendCommand(new ReviewWalletOfNamedEventsInDatabase('w-1'));

        $this->assertSame([$expectedSums], $reviews->observedSums);
    }

    #[DataProvider('histories')]
    public function test_snapshots_continue_over_named_and_unnamed_events(array $events, array $expectedSums): void
    {
        $reviews = $this->reviews();
        $ecotone = $this->bootstrap($reviews, $this->snapshotsOfEveryModel())
            ->withEventsFor(identifiers: 'w-1', aggregateClass: WalletOfNamedEventsInDatabase::class, events: $events);
        $ecotone->sendCommand(new ReviewWalletOfNamedEventsInDatabase('w-1'));

        $ecotone->sendCommand(new CreditWalletOfNamedEventsInDatabase('w-1', 1000));
        $ecotone->sendCommand(new ReviewWalletOfNamedEventsInDatabase('w-1'));

        $this->assertSame([$expectedSums, [$expectedSums[0] + 1000, $expectedSums[1] + 1000, $expectedSums[2]]], $reviews->observedSums);
        $this->assertSame(1, $reviews->observedFoldedEvents[1][0]);
    }

    public function test_a_snapshot_taken_before_the_event_was_named_is_continued_only_by_a_model_folding_no_named_event(): void
    {
        $reviews = $this->reviews();
        $this->bootstrapDeploymentWithoutTheEventName($reviews, $this->snapshotsOfEveryModel())
            ->withEventsFor(identifiers: 'w-1', aggregateClass: WalletOfNamedEventsInDatabase::class, events: [new WalletCreditedUnderANameInDatabase('w-1', 100), new WalletRewardedWithoutANameInDatabase('w-1', 5)])
            ->sendCommand(new ReviewWalletOfNamedEventsInDatabase('w-1'));

        $this->bootstrap($reviews, $this->snapshotsOfEveryModel())->sendCommand(new ReviewWalletOfNamedEventsInDatabase('w-1'));

        $this->assertSame([[105, 100, 5], [105, 100, 5]], $reviews->observedSums);
        $this->assertSame([[2, 1, 1], [2, 1, 0]], $reviews->observedFoldedEvents);
    }

    public function test_events_stored_before_their_class_was_given_a_name_are_folded_as_the_aggregate_reads_them(): void
    {
        $reviews = $this->reviews();
        $this->bootstrapDeploymentWithoutTheEventName($reviews, DynamicConsistencyBoundaryConfiguration::createWithDefaults())
            ->withEventsFor(identifiers: 'w-1', aggregateClass: WalletOfNamedEventsInDatabase::class, events: [new WalletCreditedUnderANameInDatabase('w-1', 100)])
            ->sendCommand(new ReviewWalletOfNamedEventsInDatabase('w-1'));

        $this->bootstrap($reviews, DynamicConsistencyBoundaryConfiguration::createWithDefaults())
            ->sendCommand(new CreditWalletOfNamedEventsInDatabase('w-1', 10))
            ->sendCommand(new ReviewWalletOfNamedEventsInDatabase('w-1'));

        $this->assertSame([[100, 100, 0], [110, 110, 0]], $reviews->observedSums);
    }

    private function snapshotsOfEveryModel(): DynamicConsistencyBoundaryConfiguration
    {
        return DynamicConsistencyBoundaryConfiguration::createWithDefaults()
            ->withSnapshotsFor(SumOfNamedAndUnnamedEventsInDatabase::class, thresholdTrigger: 1)
            ->withSnapshotsFor(SumOfNamedEventsInDatabase::class, thresholdTrigger: 1)
            ->withSnapshotsFor(SumOfUnnamedEventsInDatabase::class, thresholdTrigger: 1);
    }

    private function bootstrap(object $reviews, DynamicConsistencyBoundaryConfiguration $boundaryConfiguration): FlowTestSupport
    {
        return $this->bootstrapDeployment(reviews: $reviews, boundaryConfiguration: $boundaryConfiguration, namedEventClasses: [WalletCreditedUnderANameInDatabase::class]);
    }

    private function bootstrapDeploymentWithoutTheEventName(object $reviews, DynamicConsistencyBoundaryConfiguration $boundaryConfiguration): FlowTestSupport
    {
        return $this->bootstrapDeployment(reviews: $reviews, boundaryConfiguration: $boundaryConfiguration, namedEventClasses: []);
    }

    private function bootstrapDeployment(object $reviews, DynamicConsistencyBoundaryConfiguration $boundaryConfiguration, array $namedEventClasses): FlowTestSupport
    {
        $sumConverter = $this->sumConverter();
        $eventConverter = $this->eventConverter();

        return $this->bootstrapFlowTesting(
            classesToResolve: [
                $reviews::class,
                $sumConverter::class,
                $eventConverter::class,
                WalletOfNamedEventsInDatabase::class,
                WalletOfNamedEventsReviewedInDatabase::class,
                SumOfNamedAndUnnamedEventsInDatabase::class,
                SumOfNamedEventsInDatabase::class,
                SumOfUnnamedEventsInDatabase::class,
                ...$namedEventClasses,
            ],
            containerOrAvailableServices: [
                $reviews,
                $sumConverter,
                $eventConverter,
                DbalConnectionFactory::class => self::getConnectionFactory(),
            ],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDocumentStore(), $boundaryConfiguration],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->setupDatabaseTables();
    }

    private function reviews(): object
    {
        return new class () {
            public array $observedSums = [];
            public array $observedFoldedEvents = [];

            #[CommandHandler]
            public function review(ReviewWalletOfNamedEventsInDatabase $command, SumOfNamedAndUnnamedEventsInDatabase $all, SumOfNamedEventsInDatabase $named, SumOfUnnamedEventsInDatabase $unnamed): array
            {
                $this->observedSums[] = [$all->sum, $named->sum, $unnamed->sum];
                $this->observedFoldedEvents[] = [$all->foldedEvents, $named->foldedEvents, $unnamed->foldedEvents];

                return [new WalletOfNamedEventsReviewedInDatabase($command->walletId)];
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
                return array_intersect([$sourceType->getTypeHint(), $targetType->getTypeHint()], [SumOfNamedAndUnnamedEventsInDatabase::class, SumOfNamedEventsInDatabase::class, SumOfUnnamedEventsInDatabase::class]) !== [];
            }
        };
    }

    private function eventConverter(): object
    {
        return new class () {
            #[Converter]
            public function fromCredited(WalletCreditedUnderANameInDatabase $event): array
            {
                return ['walletId' => $event->walletId, 'amount' => $event->amount];
            }

            #[Converter]
            public function toCredited(array $event): WalletCreditedUnderANameInDatabase
            {
                return new WalletCreditedUnderANameInDatabase($event['walletId'], $event['amount']);
            }

            #[Converter]
            public function fromRewarded(WalletRewardedWithoutANameInDatabase $event): array
            {
                return ['walletId' => $event->walletId, 'amount' => $event->amount];
            }

            #[Converter]
            public function toRewarded(array $event): WalletRewardedWithoutANameInDatabase
            {
                return new WalletRewardedWithoutANameInDatabase($event['walletId'], $event['amount']);
            }

            #[Converter]
            public function fromReviewed(WalletOfNamedEventsReviewedInDatabase $event): array
            {
                return ['walletId' => $event->walletId];
            }

            #[Converter]
            public function toReviewed(array $event): WalletOfNamedEventsReviewedInDatabase
            {
                return new WalletOfNamedEventsReviewedInDatabase($event['walletId']);
            }
        };
    }
}

#[NamedEvent('wallet.credited')]
final readonly class WalletCreditedUnderANameInDatabase
{
    public function __construct(public string $walletId, public int $amount)
    {
    }
}

final readonly class WalletRewardedWithoutANameInDatabase
{
    public function __construct(public string $walletId, public int $amount)
    {
    }
}

final readonly class WalletOfNamedEventsReviewedInDatabase
{
    public function __construct(#[EventTag('wallet')] public string $walletId)
    {
    }
}

final readonly class CreditWalletOfNamedEventsInDatabase
{
    public function __construct(public string $walletId, public int $amount)
    {
    }
}

final readonly class ReviewWalletOfNamedEventsInDatabase
{
    public function __construct(public string $walletId)
    {
    }
}

#[EventSourcingAggregate]
#[AggregateType('WalletOfNamedEvents')]
final class WalletOfNamedEventsInDatabase
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $walletId;

    #[CommandHandler]
    public function credit(CreditWalletOfNamedEventsInDatabase $command): array
    {
        return [new WalletCreditedUnderANameInDatabase($command->walletId, $command->amount)];
    }

    #[Apply]
    public function credited(WalletCreditedUnderANameInDatabase $event): void
    {
        $this->walletId = $event->walletId;
    }

    #[Apply]
    public function rewarded(WalletRewardedWithoutANameInDatabase $event): void
    {
        $this->walletId = $event->walletId;
    }
}

#[DecisionModel(aggregate: WalletOfNamedEventsInDatabase::class)]
final class SumOfNamedAndUnnamedEventsInDatabase
{
    public int $sum = 0;
    public int $foldedEvents = 0;

    #[Apply]
    public function credited(WalletCreditedUnderANameInDatabase $event): void
    {
        $this->sum += $event->amount;
        $this->foldedEvents++;
    }

    #[Apply]
    public function rewarded(WalletRewardedWithoutANameInDatabase $event): void
    {
        $this->sum += $event->amount;
        $this->foldedEvents++;
    }
}

#[DecisionModel(aggregate: WalletOfNamedEventsInDatabase::class)]
final class SumOfNamedEventsInDatabase
{
    public int $sum = 0;
    public int $foldedEvents = 0;

    #[Apply]
    public function credited(WalletCreditedUnderANameInDatabase $event): void
    {
        $this->sum += $event->amount;
        $this->foldedEvents++;
    }
}

#[DecisionModel(aggregate: WalletOfNamedEventsInDatabase::class)]
final class SumOfUnnamedEventsInDatabase
{
    public int $sum = 0;
    public int $foldedEvents = 0;

    #[Apply]
    public function rewarded(WalletRewardedWithoutANameInDatabase $event): void
    {
        $this->sum += $event->amount;
        $this->foldedEvents++;
    }
}
