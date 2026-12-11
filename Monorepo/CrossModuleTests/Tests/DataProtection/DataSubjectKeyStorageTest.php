<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests\DataProtection;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\DataSubjectId;
use Ecotone\Api\DataProtection\DataSubjects;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DataSubjectKeyStorageTest extends TestCase
{
    public static function storages(): iterable
    {
        yield 'subject keys kept in memory' => [false];
        yield 'subject keys kept in the database' => [true];
    }

    #[DataProvider('storages')]
    public function test_a_forgotten_data_subject_reads_as_the_replacement_and_other_subjects_are_untouched(bool $inTheDatabase): void
    {
        $members = $this->members();
        $ecotone = $this->bootstrap($members, $inTheDatabase);
        [$forgotten, $remembered] = [$this->newMemberId(), $this->newMemberId()];

        $ecotone->sendCommand(new EnrolMember($forgotten, 'Anna Nowak'));
        $ecotone->sendCommand(new EnrolMember($remembered, 'Ben Kowalski'));
        $ecotone->getGateway(DataSubjects::class)->forget($forgotten);
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($forgotten, 'forgotten member'), new EnrolMember($remembered, 'Ben Kowalski')], $members->enrolled);
    }

    #[DataProvider('storages')]
    public function test_what_is_recorded_for_an_already_forgotten_data_subject_stays_unreadable(bool $inTheDatabase): void
    {
        $members = $this->members();
        $ecotone = $this->bootstrap($members, $inTheDatabase);
        $forgotten = $this->newMemberId();

        $ecotone->getGateway(DataSubjects::class)->forget($forgotten);
        $ecotone->sendCommand(new EnrolMember($forgotten, 'Anna Nowak'));
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($forgotten, 'forgotten member')], $members->enrolled);
    }

    #[DataProvider('storages')]
    public function test_a_data_subject_is_forgotten_with_the_console_command(bool $inTheDatabase): void
    {
        $members = $this->members();
        $ecotone = $this->bootstrap($members, $inTheDatabase);
        $forgotten = $this->newMemberId();

        $ecotone->sendCommand(new EnrolMember($forgotten, 'Anna Nowak'));
        $ecotone->runConsoleCommand('ecotone:data-protection:forget-subject', ['subjectId' => $forgotten]);
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($forgotten, 'forgotten member')], $members->enrolled);
    }

    #[DataProvider('storages')]
    public function test_forgetting_a_data_subject_twice_or_one_never_seen_changes_nothing(bool $inTheDatabase): void
    {
        $members = $this->members();
        $ecotone = $this->bootstrap($members, $inTheDatabase);
        [$forgotten, $remembered] = [$this->newMemberId(), $this->newMemberId()];

        $ecotone->sendCommand(new EnrolMember($remembered, 'Ben Kowalski'));
        $ecotone->getGateway(DataSubjects::class)->forget($forgotten);
        $ecotone->getGateway(DataSubjects::class)->forget($forgotten);
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($remembered, 'Ben Kowalski')], $members->enrolled);
    }

    public function test_the_stored_events_of_a_forgotten_data_subject_rebuild_the_aggregate_with_the_replacement(): void
    {
        $ecotone = $this->bootstrap($this->members(), inTheDatabase: true);
        [$forgotten, $remembered] = [$this->newMemberId(), $this->newMemberId()];

        $ecotone->sendCommand(new OpenMembership($forgotten, 'Anna Nowak'));
        $ecotone->sendCommand(new OpenMembership($remembered, 'Ben Kowalski'));
        $ecotone->getGateway(DataSubjects::class)->forget($forgotten);

        self::assertSame('forgotten member', $ecotone->sendQueryWithRouting('membership.holder', metadata: ['aggregate.id' => $forgotten]));
        self::assertSame('Ben Kowalski', $ecotone->sendQueryWithRouting('membership.holder', metadata: ['aggregate.id' => $remembered]));
    }

    private function newMemberId(): string
    {
        return 'member-' . bin2hex(random_bytes(8));
    }

    private function members(): object
    {
        return new class () {
            public array $enrolled = [];

            #[Asynchronous('members')]
            #[CommandHandler(endpointId: 'enrolMember')]
            public function enrol(EnrolMember $command): void
            {
                $this->enrolled[] = $command;
            }
        };
    }

    private function bootstrap(object $members, bool $inTheDatabase): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [EnrolMember::class, OpenMembership::class, MembershipOpened::class, Membership::class],
            [
                $members,
                ...($inTheDatabase ? [DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone')] : []),
            ],
            [
                DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
                SimpleMessageChannelBuilder::createQueueChannel('members', conversionMediaType: MediaType::APPLICATION_JSON),
                JMSConverterConfiguration::createWithDefaults(),
                ...($inTheDatabase ? [EventSourcingConfiguration::createWithDefaults()] : []),
            ],
            enabledModules: [
                ModulePackageList::DATA_PROTECTION_PACKAGE,
                ModulePackageList::JMS_CONVERTER_PACKAGE,
                ...($inTheDatabase ? [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE] : []),
            ],
            addInMemoryEventSourcedRepository: ! $inTheDatabase,
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class EnrolMember
{
    public function __construct(#[DataSubjectId] public string $memberId, #[Sensitive(replacement: 'forgotten member')] public string $name)
    {
    }
}

final class OpenMembership
{
    public function __construct(public string $memberId, public string $name)
    {
    }
}

final class MembershipOpened
{
    public function __construct(#[DataSubjectId] public string $memberId, #[Sensitive(replacement: 'forgotten member')] public string $name)
    {
    }
}

#[EventSourcingAggregate]
final class Membership
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $memberId;
    private string $holder;

    #[CommandHandler]
    public static function open(OpenMembership $command): array
    {
        return [new MembershipOpened($command->memberId, $command->name)];
    }

    #[QueryHandler('membership.holder')]
    public function holder(): string
    {
        return $this->holder;
    }

    #[Apply]
    public function applyMembershipOpened(MembershipOpened $event): void
    {
        $this->memberId = $event->memberId;
        $this->holder = $event->name;
    }
}
