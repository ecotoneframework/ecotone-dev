<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration\Tagging;

use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DatabaseSetupManagerRegistry;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;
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
final class TagTablesOnEventStoreConnectionTest extends EventSourcingMessagingTestCase
{
    public function test_the_flow_test_setup_creates_the_tag_tables_on_the_event_store_connection(): void
    {
        $ecotone = $this->bootstrap(EventSourcingConfiguration::create('second_connection'), setUpTables: false);

        $ecotone->setupDatabaseTables();

        self::assertSame(['voucher-1'], $this->vouchersFoundByTagAfterAppendTo($ecotone, 'ecotone_event_stream'));
    }

    public function test_the_setup_command_creates_the_tag_tables_on_the_event_store_connection(): void
    {
        $ecotone = $this->bootstrap(EventSourcingConfiguration::create('second_connection'), setUpTables: false);

        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        self::assertSame(['voucher-1'], $this->vouchersFoundByTagAfterAppendTo($ecotone, 'ecotone_event_stream'));
    }

    public function test_the_setup_lists_the_tag_tables_on_the_event_store_connection_only(): void
    {
        $setup = $this->bootstrap(EventSourcingConfiguration::create('second_connection'), setUpTables: false)->getServiceFromContainer(DatabaseSetupManagerRegistry::class);

        self::assertContains('event_tags', $setup->getManagerFor('second_connection')->getFeatureNames());
        self::assertNotContains('event_tags', $setup->getManagerFor(DbalConnectionFactory::class)->getFeatureNames());
    }

    public function test_the_tag_tables_stay_on_the_default_connection_when_the_event_store_is_there(): void
    {
        $ecotone = $this->bootstrap(EventSourcingConfiguration::createWithDefaults(), setUpTables: false);
        $setup = $ecotone->getServiceFromContainer(DatabaseSetupManagerRegistry::class);

        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        self::assertContains('event_tags', $setup->getManagerFor(DbalConnectionFactory::class)->getFeatureNames());
        self::assertNotContains('event_tags', $setup->getManagerFor('second_connection')->getFeatureNames());
        self::assertSame(['voucher-1'], $this->vouchersFoundByTagAfterAppendTo($ecotone, 'ecotone_event_stream'));
    }

    public function test_missing_tag_tables_name_the_event_store_connection_and_the_setup_that_creates_them(): void
    {
        $ecotone = $this->bootstrap(EventSourcingConfiguration::create('second_connection'), setUpTables: false);

        $exception = $this->refusalOf(fn () => $ecotone->getGateway(EventStore::class)->loadByCriteria(EventCriteria::tag('voucher', 'voucher-1')));

        self::assertSame(DbalEventSourcingErrorCode::TagTablesMissing->value, $exception->getCode());
        self::assertStringContainsString("does not exist on connection 'second_connection'", $exception->getMessage());
        self::assertStringContainsString("getManagerFor('second_connection')->initialize('event_tags')", $exception->getMessage());
    }

    public function test_a_tagged_event_on_a_stream_of_another_connection_names_both_connections_and_the_way_out(): void
    {
        $ecotone = $this->bootstrap(EventSourcingConfiguration::createWithDefaults(), setUpTables: true);

        $exception = $this->refusalOf(fn () => $ecotone->getGateway(EventStore::class)->appendTo('voucher_stream', [new VoucherWasIssuedForTagTablesTest('voucher-1')]));

        self::assertSame(DbalEventSourcingErrorCode::TaggedEventOnOtherConnectionThanEventStore->value, $exception->getCode());
        self::assertStringContainsString("does not exist on connection 'second_connection', where event stream 'voucher_stream' is stored", $exception->getMessage());
        self::assertStringContainsString('Ecotone sets the tag tables up on the default connection only', $exception->getMessage());
        self::assertStringContainsString("does not create them on connection 'second_connection', and although a decision appending there reads its tags there, #[FromTaggedStream] projections do not, nor does EventStore::loadByCriteria() with a plain tag", $exception->getMessage());
        self::assertStringNotContainsString('would not be read by decision models', $exception->getMessage());
        self::assertStringContainsString("configure it with StreamConfiguration::create('voucher_stream')->withConnection(DbalConnectionFactory::class), or append", $exception->getMessage());
        self::assertStringContainsString('Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history.', $exception->getMessage());
        self::assertStringNotContainsString("'" . DbalConnectionFactory::class . "'", $exception->getMessage());
    }

    public function test_a_tagged_event_on_a_stream_of_the_default_connection_is_told_to_move_to_the_connection_of_the_event_store(): void
    {
        $ecotone = $this->bootstrap(EventSourcingConfiguration::create('second_connection'), setUpTables: true);

        $exception = $this->refusalOf(fn () => $ecotone->getGateway(EventStore::class)->appendTo('letter_stream', [new VoucherWasIssuedForTagTablesTest('voucher-1')]));

        self::assertSame(DbalEventSourcingErrorCode::TaggedEventOnOtherConnectionThanEventStore->value, $exception->getCode());
        self::assertStringContainsString("does not exist on the default connection, where event stream 'letter_stream' is stored", $exception->getMessage());
        self::assertStringContainsString("configure it with StreamConfiguration::create('letter_stream')->withConnection('second_connection')", $exception->getMessage());
        self::assertStringNotContainsString("'" . DbalConnectionFactory::class . "'", $exception->getMessage());
    }

    public function test_an_aggregate_stored_on_another_connection_than_the_event_store_is_told_why_it_writes_tags(): void
    {
        $aggregate = new #[EventSourcingAggregate(), AggregateType('voucher'), Stream('voucher_stream')] class () {
            use WithAggregateVersioning;

            #[Identifier]
            private string $voucherId;

            #[CommandHandler('voucher.issue')]
            public static function issue(string $voucherId): array
            {
                return [new UntaggedVoucherWasIssuedForTagTablesTest($voucherId)];
            }

            #[Apply]
            public function whenIssued(UntaggedVoucherWasIssuedForTagTablesTest $event): void
            {
                $this->voucherId = $event->voucherId;
            }
        };
        $ecotone = $this->bootstrap(configuration: EventSourcingConfiguration::createWithDefaults(), setUpTables: true, classes: [$aggregate::class]);

        $exception = $this->refusalOf(fn () => $ecotone->sendCommandWithRouting('voucher.issue', 'voucher-1'));

        self::assertSame(DbalEventSourcingErrorCode::TaggedEventOnOtherConnectionThanEventStore->value, $exception->getCode());
        self::assertStringContainsString('An event-sourced aggregate always writes tags while Dynamic Consistency Boundary is enabled: keep its stream there too, or remove DynamicConsistencyBoundaryConfiguration', $exception->getMessage());
    }

    public function test_the_tag_backfill_indexes_events_of_an_event_store_on_a_second_connection(): void
    {
        $ecotone = $this->bootstrap(configuration: EventSourcingConfiguration::create('second_connection'), setUpTables: true, transactionsOn: [DbalConnectionReference::DEFAULT, 'second_connection']);
        $ecotone->getGateway(EventStore::class)->appendTo('ecotone_event_stream', [Event::createWithType('voucher.was_issued', ['voucherId' => 'voucher-1'])]);
        self::assertSame([], $this->vouchersFoundByTag($ecotone));

        $ecotone->runConsoleCommand('ecotone:event-store:backfill-tags');

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    public function test_the_tag_backfill_of_a_stream_on_another_connection_names_both_connections_and_the_way_out(): void
    {
        $ecotone = $this->bootstrap(configuration: EventSourcingConfiguration::createWithDefaults(), setUpTables: true, transactionsOn: [DbalConnectionReference::DEFAULT, 'second_connection']);
        $ecotone->getGateway(EventStore::class)->appendTo('voucher_stream', [Event::createWithType('voucher.was_issued', ['voucherId' => 'voucher-1'])]);

        $exception = $this->refusalOf(fn () => $ecotone->runConsoleCommand('ecotone:event-store:backfill-tags', ['stream' => 'voucher_stream']));

        self::assertSame(DbalEventSourcingErrorCode::TaggedEventOnOtherConnectionThanEventStore->value, $exception->getCode());
        self::assertStringContainsString("does not exist on connection 'second_connection', where event stream 'voucher_stream' is stored", $exception->getMessage());
        self::assertStringContainsString("configure it with StreamConfiguration::create('voucher_stream')->withConnection(DbalConnectionFactory::class), or append", $exception->getMessage());
    }

    private function refusalOf(callable $operation): ConfigurationException
    {
        try {
            $operation();
        } catch (ConfigurationException $exception) {
            return $exception;
        }

        self::fail();
    }

    private function vouchersFoundByTagAfterAppendTo(FlowTestSupport $ecotone, string $stream): array
    {
        $ecotone->getGateway(EventStore::class)->appendTo($stream, [new VoucherWasIssuedForTagTablesTest('voucher-1'), new VoucherWasIssuedForTagTablesTest('voucher-2')]);

        return $this->vouchersFoundByTag($ecotone);
    }

    private function vouchersFoundByTag(FlowTestSupport $ecotone): array
    {
        return array_map(
            static fn ($event): string => $event->getPayload()->voucherId,
            $ecotone->getGateway(EventStore::class)->loadByCriteria(EventCriteria::tag('voucher', 'voucher-1'))->events,
        );
    }

    private function bootstrap(EventSourcingConfiguration $configuration, bool $setUpTables, array $transactionsOn = [DbalConnectionReference::DEFAULT], array $classes = []): FlowTestSupport
    {
        $stream = new #[Stream('voucher_stream')] class () {
        };
        $streamOnTheDefaultConnection = new #[Stream('letter_stream')] class () {
        };
        $converter = new class () {
            #[Converter]
            public function from(VoucherWasIssuedForTagTablesTest $event): array
            {
                return ['voucherId' => $event->voucherId];
            }

            #[Converter]
            public function fromUntagged(UntaggedVoucherWasIssuedForTagTablesTest $event): array
            {
                return ['voucherId' => $event->voucherId];
            }

            #[Converter]
            public function to(array $event): VoucherWasIssuedForTagTablesTest
            {
                return new VoucherWasIssuedForTagTablesTest($event['voucherId']);
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$stream::class, $streamOnTheDefaultConnection::class, $converter::class, VoucherWasIssuedForTagTablesTest::class, ...$classes],
            containerOrAvailableServices: [
                $stream,
                $streamOnTheDefaultConnection,
                $converter,
                DbalConnectionFactory::class => $this->connectionForTenantA(),
                'second_connection' => $this->connectionForTenantB(),
            ],
            extensionObjects: [
                $configuration,
                StreamConfiguration::create('voucher_stream')->withConnection('second_connection'),
                StreamConfiguration::create('letter_stream')->withConnection(DbalConnectionReference::DEFAULT),
                DynamicConsistencyBoundaryConfiguration::createWithDefaults(),
                DbalConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames($transactionsOn)->withDeduplication(false)->withDeadLetter(false),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap($setUpTables),
        );
    }
}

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
#[NamedEvent('voucher.was_issued')]
final readonly class VoucherWasIssuedForTagTablesTest
{
    public function __construct(#[EventTag('voucher')] public string $voucherId)
    {
    }
}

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
#[NamedEvent('voucher.was_issued_without_tag')]
final readonly class UntaggedVoucherWasIssuedForTagTablesTest
{
    public function __construct(public string $voucherId)
    {
    }
}
