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
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Gateway\ConsoleCommandRunner;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\TestWith;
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
final class TagTablesOnConnectionsOfStreamsTest extends EventSourcingMessagingTestCase
{
    public function test_the_flow_test_setup_creates_the_tag_tables_on_the_event_store_connection(): void
    {
        $ecotone = $this->bootstrap(StreamConfiguration::forDefault('second_connection'), setUpTables: false);

        $ecotone->setupDatabaseTables();

        self::assertSame(['voucher-1'], $this->vouchersFoundByTagAfterAppendTo($ecotone, 'ecotone_event_stream'));
    }

    public function test_the_setup_command_creates_the_tag_tables_on_the_event_store_connection(): void
    {
        $ecotone = $this->bootstrap(StreamConfiguration::forDefault('second_connection'), setUpTables: false);

        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        self::assertSame(['voucher-1'], $this->vouchersFoundByTagAfterAppendTo($ecotone, 'ecotone_event_stream'));
    }

    public function test_the_setup_lists_the_tag_tables_on_every_connection_with_a_stream(): void
    {
        $setup = $this->bootstrap(StreamConfiguration::forDefault('second_connection'), setUpTables: false)->getServiceFromContainer(DatabaseSetupManagerRegistry::class);

        self::assertContains('event_tags', $setup->getManagerFor('second_connection')->getFeatureNames());
        self::assertContains('event_tags', $setup->getManagerFor(DbalConnectionFactory::class)->getFeatureNames());
    }

    #[TestWith(['ecotone_event_stream'])]
    #[TestWith(['voucher_stream'])]
    public function test_the_setup_command_creates_the_tag_tables_on_every_connection_with_a_stream(string $stream): void
    {
        $ecotone = $this->bootstrap(StreamConfiguration::forDefault(), setUpTables: false);

        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $ecotone->getGateway(EventStore::class)->appendTo($stream, [new VoucherWasIssuedForTagTablesTest('voucher-1')]);

        self::assertCount(1, $ecotone->getGateway(EventStore::class)->load($stream));
    }

    public function test_missing_tag_tables_name_the_event_store_connection_and_the_setup_that_creates_them(): void
    {
        $ecotone = $this->bootstrap(StreamConfiguration::forDefault('second_connection'), setUpTables: false);

        $exception = $this->refusalOf(fn () => $ecotone->getGateway(EventStore::class)->loadByCriteria(EventCriteria::tag('voucher', 'voucher-1')));

        self::assertSame(DbalEventSourcingErrorCode::TagTablesMissing->value, $exception->getCode());
        self::assertStringContainsString("does not exist on connection 'second_connection'", $exception->getMessage());
        self::assertStringContainsString("getManagerFor('second_connection')->initialize('event_tags')", $exception->getMessage());
    }

    public function test_missing_tag_tables_name_the_connection_of_the_stream_a_tagged_event_is_appended_to(): void
    {
        $this->bootstrap(StreamConfiguration::forDefault(), setUpTables: true, withDynamicConsistencyBoundary: false);
        $ecotone = $this->bootstrap(StreamConfiguration::forDefault(), setUpTables: false);

        $exception = $this->refusalOf(fn () => $ecotone->getGateway(EventStore::class)->appendTo('voucher_stream', [new VoucherWasIssuedForTagTablesTest('voucher-1')]));

        self::assertSame(DbalEventSourcingErrorCode::TagTablesMissing->value, $exception->getCode());
        self::assertStringContainsString("does not exist on connection 'second_connection'", $exception->getMessage());
        self::assertStringContainsString("getManagerFor('second_connection')->initialize('event_tags')", $exception->getMessage());
    }

    public function test_a_tagged_event_is_stored_on_the_default_connection_while_the_default_stream_is_on_another(): void
    {
        $ecotone = $this->bootstrap(StreamConfiguration::forDefault('second_connection'), setUpTables: true);

        $ecotone->getGateway(EventStore::class)->appendTo('letter_stream', [new VoucherWasIssuedForTagTablesTest('voucher-1')]);

        self::assertCount(1, $ecotone->getGateway(EventStore::class)->load('letter_stream'));
    }

    public function test_an_aggregate_on_another_connection_than_the_default_stream_is_stored_with_its_tags(): void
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
        $ecotone = $this->bootstrap(configuration: StreamConfiguration::forDefault(), setUpTables: true, classes: [$aggregate::class]);

        $ecotone->sendCommandWithRouting('voucher.issue', 'voucher-1');

        self::assertCount(1, $ecotone->getGateway(EventStore::class)->load('voucher_stream'));
    }

    public function test_the_tag_backfill_indexes_events_of_an_event_store_on_a_second_connection(): void
    {
        $ecotone = $this->bootstrap(configuration: StreamConfiguration::forDefault('second_connection'), setUpTables: true, transactionsOn: [DbalConnectionReference::DEFAULT, 'second_connection']);
        $ecotone->getGateway(EventStore::class)->appendTo('ecotone_event_stream', [Event::createWithType('voucher.was_issued', ['voucherId' => 'voucher-1'])]);
        self::assertSame([], $this->vouchersFoundByTag($ecotone));

        $ecotone->runConsoleCommand('ecotone:event-store:backfill-tags');

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    public function test_the_tag_backfill_indexes_a_stream_on_another_connection_than_the_default_stream(): void
    {
        $ecotone = $this->bootstrap(configuration: StreamConfiguration::forDefault(), setUpTables: true, transactionsOn: [DbalConnectionReference::DEFAULT, 'second_connection']);
        $ecotone->getGateway(EventStore::class)->appendTo('voucher_stream', [Event::createWithType('voucher.was_issued', ['voucherId' => 'voucher-1'])]);

        $ecotone->runConsoleCommand('ecotone:event-store:backfill-tags', ['stream' => 'voucher_stream']);

        $reader = $this->bootstrap(configuration: StreamConfiguration::forDefault('second_connection'), setUpTables: false);
        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($reader));
    }

    public function test_the_schema_check_looks_at_the_tag_tables_of_every_connection_with_a_stream(): void
    {
        $verify = fn (FlowTestSupport $ecotone): string => implode("\n", array_merge(...$ecotone->getGateway(ConsoleCommandRunner::class)->execute('ecotone:event-store:verify-schema', [])->rows));
        $this->bootstrapWithTheDefaultStreamOnly();

        self::assertStringContainsString("On connection 'second_connection': Table 'ecotone_tagged_events' does not exist", $verify($this->bootstrap(StreamConfiguration::forDefault(), setUpTables: false)));
        self::assertStringNotContainsString("On connection '" . DbalConnectionFactory::class . "'", $verify($this->bootstrap(StreamConfiguration::forDefault(), setUpTables: false)));
        self::assertSame('Schema is consistent with the DCB tag-table requirements.', $verify($this->bootstrap(StreamConfiguration::forDefault(), setUpTables: true)));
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

    private function bootstrapWithTheDefaultStreamOnly(): void
    {
        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [VoucherWasIssuedForTagTablesTest::class],
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->connectionForTenantA()],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function bootstrap(StreamConfiguration $configuration, bool $setUpTables, array $transactionsOn = [DbalConnectionReference::DEFAULT], array $classes = [], bool $withDynamicConsistencyBoundary = true): FlowTestSupport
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
            public function toUntagged(array $event): UntaggedVoucherWasIssuedForTagTablesTest
            {
                return new UntaggedVoucherWasIssuedForTagTablesTest($event['voucherId']);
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
                ...($withDynamicConsistencyBoundary ? [DynamicConsistencyBoundaryConfiguration::createWithDefaults()] : []),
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
