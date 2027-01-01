<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests\DataProtection;

use Closure;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\DataSubjectId;
use Ecotone\Api\DataProtection\DataSubjects;
use Ecotone\Api\DataProtection\EncryptionKeys;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Test\LicenceTesting;
use Fiber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class DataSubjectKeyStorageTest extends TestCase
{
    private const KEY_OF_THE_PROJECTED_STREAM = 'def0000050557c9085f9e3fadc3a5a88a1ce6d38f32b2ad10d16c449b9337f8664272fcfdf07418b44bcb7fcc149bebdd926f569c52a326dc796e9e671217e799bee8318';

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

    public function test_a_flow_test_with_the_database_module_and_no_connection_keeps_subject_keys_in_memory(): void
    {
        $members = $this->members();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [EnrolMember::class],
            [$members],
            [
                DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
                SimpleMessageChannelBuilder::createQueueChannel('members', conversionMediaType: MediaType::APPLICATION_JSON),
                SimpleMessageChannelBuilder::createQueueChannel('members_in_the_database'),
                SimpleMessageChannelBuilder::createQueueChannel('invitations'),
                JMSConverterConfiguration::createWithDefaults(),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE, ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        [$forgotten, $remembered] = [$this->newMemberId(), $this->newMemberId()];

        $ecotone->sendCommand(new EnrolMember($forgotten, 'Anna Nowak'));
        $ecotone->sendCommand(new EnrolMember($remembered, 'Ben Kowalski'));
        $ecotone->getGateway(DataSubjects::class)->forget($forgotten);
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($forgotten, 'forgotten member'), new EnrolMember($remembered, 'Ben Kowalski')], $members->enrolled);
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

    #[DataProvider('storages')]
    public function test_data_subjects_whose_ids_differ_only_by_case_are_forgotten_separately(bool $inTheDatabase): void
    {
        $members = $this->members();
        $ecotone = $this->bootstrap($members, $inTheDatabase);
        $forgotten = $this->newMemberId();
        $remembered = strtoupper($forgotten);

        $ecotone->sendCommand(new EnrolMember($forgotten, 'Anna Nowak'));
        $ecotone->sendCommand(new EnrolMember($remembered, 'Ben Kowalski'));
        $ecotone->getGateway(DataSubjects::class)->forget($forgotten);
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($forgotten, 'forgotten member'), new EnrolMember($remembered, 'Ben Kowalski')], $members->enrolled);
    }

    public function test_an_application_losing_the_key_of_a_data_subject_to_another_one_is_retried_and_both_messages_are_handled(): void
    {
        $members = $this->members();
        $vault = $this->vault();
        $ecotone = $this->bootstrap($members, true, $vault);
        $anotherApplication = $this->bootstrap($this->members(), true, $vault);
        $member = $this->newMemberId();
        $vault->beforeTheDefaultKeyIsNamed = static fn () => $anotherApplication->sendCommand(new EnrolMember($member, 'Anna Nowak, sent by another application'));

        $ecotone->sendCommand(new EnrolMember($member, 'Anna Nowak'));
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($member, 'Anna Nowak, sent by another application'), new EnrolMember($member, 'Anna Nowak')], $members->enrolled);
    }

    public function test_a_data_subject_forgotten_by_another_application_while_their_first_message_is_sent_stays_forgotten(): void
    {
        $members = $this->members();
        $vault = $this->vault();
        $ecotone = $this->bootstrap($members, true, $vault);
        $anotherApplication = $this->bootstrap($this->members(), true, $vault);
        $member = $this->newMemberId();
        $vault->beforeTheDefaultKeyIsNamed = static fn () => $anotherApplication->getGateway(DataSubjects::class)->forget($member);

        $ecotone->sendCommand(new EnrolMember($member, 'Anna Nowak'));
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($member, 'forgotten member')], $members->enrolled);
    }

    public function test_a_sender_losing_the_key_of_a_data_subject_without_a_transaction_to_retry_in_is_told_to_send_again(): void
    {
        $members = $this->members();
        $vault = $this->vault();
        $ecotone = $this->bootstrap($members, false, $vault);
        $member = $this->newMemberId();
        $vault->beforeTheDefaultKeyIsNamed = static fn () => Fiber::suspend();

        $losingExecution = new Fiber(static fn () => $ecotone->sendCommand(new EnrolMember($member, 'Anna Nowak')));
        $losingExecution->start();
        $ecotone->sendCommand(new EnrolMember($member, 'Anna Nowak, sent meanwhile'));
        try {
            $losingExecution->resume();
            self::fail('The execution that lost the key was expected to be refused');
        } catch (ConcurrencyException $lost) {
            self::assertSame(
                'The key of data subject ' . $member . ' was created by another process at the same moment, so this one cannot record its own. '
                . 'The command bus and an asynchronous endpoint running in the DbalConfiguration database transaction retry by default, each attempt in a new transaction that reads the key the other process created; '
                . 'raise those attempts with InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 5) and ->withAsynchronousEndpointsRetry(true, 5). '
                . 'A command sent inside a transaction that is already open is not retried by Ecotone: retry the work that opened the transaction. '
                . 'Where the message is sent without a database transaction it is not retried by default: send it again, or configure delayed retries with ErrorHandlerConfiguration.',
                $lost->getMessage(),
            );
        }
        $ecotone->sendCommand(new EnrolMember($member, 'Anna Nowak'));
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($member, 'Anna Nowak, sent meanwhile'), new EnrolMember($member, 'Anna Nowak')], $members->enrolled);
    }

    public function test_a_consumer_losing_the_key_of_a_data_subject_with_no_attempt_left_goes_to_the_dead_letter_and_is_handled_when_replayed(): void
    {
        $members = $this->members();
        $vault = $this->vault();
        $ecotone = $this->bootstrap(
            $members,
            true,
            $vault,
            InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)->withCommandBusRetry(false),
            PollingMetadata::create('invitations')->withErrorChannelName(DbalDeadLetterBuilder::STORE_CHANNEL),
        );
        $anotherApplication = $this->bootstrap($this->members(), true, $vault);
        $member = $this->newMemberId();
        $vault->beforeTheDefaultKeyIsNamed = static fn () => $anotherApplication->sendCommand(new EnrolMember($member, 'Anna Nowak, sent by another application'));
        $ecotone->getGateway(DeadLetterGateway::class)->deleteAll();

        $ecotone->sendCommandWithRouting('member.invite', $member);
        $ecotone->run('invitations', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));
        $inTheDeadLetter = $ecotone->getGateway(DeadLetterGateway::class)->count();
        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $ecotone->run('invitations', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(1, $inTheDeadLetter);
        self::assertEquals([new EnrolMember($member, 'Anna Nowak, sent by another application'), new EnrolMember($member, 'invited member')], $members->enrolled);
    }

    public function test_a_message_waiting_in_the_dead_letter_is_replayed_with_the_replacement_once_its_data_subject_is_forgotten(): void
    {
        $members = $this->members();
        $ecotone = $this->bootstrap($members, true, null, PollingMetadata::create('members')->withErrorChannelName(DbalDeadLetterBuilder::STORE_CHANNEL));
        $member = $this->newMemberId();
        $ecotone->getGateway(DeadLetterGateway::class)->deleteAll();

        $members->failing = true;
        $ecotone->sendCommand(new EnrolMember($member, 'Anna Nowak'));
        $ecotone->run('members', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));
        $ecotone->getGateway(DataSubjects::class)->forget($member);
        $members->failing = false;
        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($member, 'forgotten member')], $members->enrolled);
    }

    public function test_forgetting_a_data_subject_in_a_command_that_fails_is_rolled_back(): void
    {
        $members = $this->members();
        $ecotone = $this->bootstrap($members, true);
        $member = $this->newMemberId();
        $ecotone->sendCommand(new EnrolMember($member, 'Anna Nowak'));

        try {
            $ecotone->sendCommandWithRouting('member.forgetAndFail', $member);
            self::fail('The command was expected to fail');
        } catch (RuntimeException) {
        }
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($member, 'Anna Nowak')], $members->enrolled);
    }

    public function test_an_application_reading_other_subject_keys_than_the_sender_wrote_refuses_the_message_instead_of_reading_it_as_forgotten(): void
    {
        $vault = $this->vault();
        $sender = $this->bootstrap($this->members(), true, $vault);
        $receiverWithItsOwnSubjectKeys = $this->bootstrap($this->members(), false, $vault);
        $member = $this->newMemberId();
        $sender->sendCommand(new EnrolMember($member, 'Anna Nowak'));

        $this->expectExceptionMessage('A value was encrypted for the data subject `' . $member . '`, who was not forgotten and whose key is not among the stored subject keys, so the value cannot be read. Either the key was never stored, because the transaction that created it was rolled back after its message was already sent, or this application reads the subject keys of another database than the sender wrote them to: check the connection, and with multi-tenancy the tenant header of the message.');

        $receiverWithItsOwnSubjectKeys->run('members', ExecutionPollingMetadata::createWithTestingSetup());
    }

    public function test_sending_for_a_data_subject_before_the_table_of_subject_keys_exists_names_the_command_that_creates_it(): void
    {
        $ecotone = $this->bootstrap($this->members(), true);
        $ecotone->runConsoleCommand('ecotone:migration:database:delete', ['feature' => ['data_subject_keys'], 'force' => true]);

        try {
            $ecotone->sendCommand(new EnrolMember($this->newMemberId(), 'Anna Nowak'));
            self::fail('Sending without the table was expected to be refused');
        } catch (Throwable $refused) {
            self::assertStringContainsString("The 'ecotone_data_subject_keys' table required by the 'data_subject_keys' feature does not exist.", $refused->getMessage());
            self::assertStringContainsString("->initialize('data_subject_keys')", $refused->getMessage());
        } finally {
            $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true, 'feature' => ['data_subject_keys']]);
        }
    }

    public function test_a_data_subject_is_forgotten_in_the_tenant_it_was_forgotten_for_and_stays_readable_in_the_others(): void
    {
        $dsnOfTenantA = getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone';
        $dsnOfTenantB = current(array_filter(
            [getenv('SECONDARY_DATABASE_DSN'), getenv('DATABASE_MARIADB'), getenv('DATABASE_MYSQL')],
            static fn (string|false $dsn): bool => $dsn !== false && $dsn !== '' && $dsn !== $dsnOfTenantA,
        ));
        if ($dsnOfTenantB === false) {
            self::markTestSkipped('Two tenants need two databases: set SECONDARY_DATABASE_DSN, DATABASE_MARIADB or DATABASE_MYSQL to a DSN other than DATABASE_DSN. docker-compose.yml sets all three.');
        }
        $members = $this->members();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [EnrolMember::class],
            [
                $members,
                'tenant_a_connection' => new DbalConnectionFactory($dsnOfTenantA),
                'tenant_b_connection' => new DbalConnectionFactory($dsnOfTenantB),
            ],
            [
                DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
                SimpleMessageChannelBuilder::createQueueChannel('members', conversionMediaType: MediaType::APPLICATION_JSON),
                JMSConverterConfiguration::createWithDefaults(),
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection']),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE, ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $member = $this->newMemberId();

        $ecotone->sendCommand(new EnrolMember($member, 'Anna of tenant a'), metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommand(new EnrolMember($member, 'Anna of tenant b'), metadata: ['tenant' => 'tenant_b']);
        $ecotone->runConsoleCommand('ecotone:data-protection:forget-subject', ['subjectId' => $member, 'header' => ['tenant:tenant_a']]);
        $ecotone->run('members', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($member, 'forgotten member'), new EnrolMember($member, 'Anna of tenant b')], $members->enrolled);
    }

    public function test_a_message_waiting_on_a_database_channel_is_read_with_the_replacement_once_its_data_subject_is_forgotten(): void
    {
        $members = $this->members();
        $ecotone = $this->bootstrap($members, true, null, DbalBackedMessageChannelBuilder::create('members_in_the_database'));
        [$forgotten, $remembered] = [$this->newMemberId(), $this->newMemberId()];

        $ecotone->sendCommandWithRouting('member.enrolThroughTheDatabase', new EnrolMember($forgotten, 'Anna Nowak'));
        $ecotone->sendCommandWithRouting('member.enrolThroughTheDatabase', new EnrolMember($remembered, 'Ben Kowalski'));
        $ecotone->getGateway(DataSubjects::class)->forget($forgotten);
        $ecotone->run('members_in_the_database', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new EnrolMember($forgotten, 'forgotten member'), new EnrolMember($remembered, 'Ben Kowalski')], $members->enrolled);
    }

    public function test_a_projection_built_after_a_data_subject_was_forgotten_sees_the_replacement(): void
    {
        $dataProtection = DataProtectionConfiguration::create('primary', Key::loadFromAsciiSafeString(self::KEY_OF_THE_PROJECTED_STREAM));
        $ecotone = $this->bootstrapSubscriptions($dataProtection, []);
        $ecotone->deleteEventStream('subscriptions_of_data_protection_tests')->setupDatabaseTables();
        [$forgotten, $remembered] = [$this->newMemberId(), $this->newMemberId()];
        $ecotone->sendCommand(new Subscribe($forgotten, 'anna@example.com'));
        $ecotone->sendCommand(new Subscribe($remembered, 'ben@example.com'));
        $ecotone->getGateway(DataSubjects::class)->forget($forgotten);

        $subscribers = new #[Projection('subscribers'), FromAggregateStream(Subscription::class)] class () {
            public array $emails = [];

            #[EventHandler]
            public function whenSubscribed(Subscribed $event): void
            {
                $this->emails[$event->memberId] = $event->email;
            }
        };
        $this->bootstrapSubscriptions($dataProtection, [$subscribers::class => $subscribers])->resetProjection('subscribers')->triggerProjection('subscribers');

        self::assertSame('forgotten@example.com', $subscribers->emails[$forgotten]);
        self::assertSame('ben@example.com', $subscribers->emails[$remembered]);
    }

    private function newMemberId(): string
    {
        return 'member-' . bin2hex(random_bytes(8));
    }

    private function members(): object
    {
        return new class () {
            public array $enrolled = [];
            public bool $failing = false;

            #[Asynchronous('members')]
            #[CommandHandler(endpointId: 'enrolMember')]
            public function enrol(EnrolMember $command): void
            {
                if ($this->failing) {
                    throw new RuntimeException('The enrolment failed');
                }
                $this->enrolled[] = $command;
            }

            #[Asynchronous('members_in_the_database')]
            #[CommandHandler('member.enrolThroughTheDatabase', endpointId: 'enrolMemberThroughTheDatabase')]
            public function enrolThroughTheDatabase(EnrolMember $command): void
            {
                $this->enrolled[] = $command;
            }

            #[Asynchronous('invitations')]
            #[CommandHandler('member.invite', endpointId: 'inviteMember')]
            public function invite(string $memberId, CommandBus $commandBus): void
            {
                $commandBus->send(new EnrolMember($memberId, 'invited member'));
            }

            #[CommandHandler('member.forgetAndFail')]
            public function forgetAndFail(string $memberId, DataSubjects $dataSubjects): void
            {
                $dataSubjects->forget($memberId);

                throw new RuntimeException('The command failed after forgetting');
            }
        };
    }

    private function vault(): object
    {
        return new class (Key::createNewRandomKey()) implements EncryptionKeys {
            public ?Closure $beforeTheDefaultKeyIsNamed = null;

            public function __construct(private Key $key)
            {
            }

            public function defaultKeyName(): string
            {
                [$interleaved, $this->beforeTheDefaultKeyIsNamed] = [$this->beforeTheDefaultKeyIsNamed, null];
                if ($interleaved !== null) {
                    $interleaved();
                }

                return 'primary';
            }

            public function key(string $name): Key
            {
                return $this->key;
            }
        };
    }

    private function bootstrap(object $members, bool $inTheDatabase, ?object $vault = null, object ...$extensions): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [EnrolMember::class, OpenMembership::class, MembershipOpened::class, Membership::class],
            [
                $members,
                ...($vault === null ? [] : ['vault' => $vault]),
                ...($inTheDatabase ? [DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone')] : []),
            ],
            [
                $vault === null ? DataProtectionConfiguration::create('primary', Key::createNewRandomKey()) : DataProtectionConfiguration::createWithKeysFrom('vault'),
                $this->membersChannel ??= SimpleMessageChannelBuilder::createQueueChannel('members', conversionMediaType: MediaType::APPLICATION_JSON),
                SimpleMessageChannelBuilder::createQueueChannel('invitations'),
                JMSConverterConfiguration::createWithDefaults(),
                ...($inTheDatabase ? [EventSourcingConfiguration::createWithDefaults()] : []),
                ...$extensions,
            ],
            enabledModules: [
                ModulePackageList::DATA_PROTECTION_PACKAGE,
                ModulePackageList::JMS_CONVERTER_PACKAGE,
                ...($inTheDatabase ? [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE] : []),
            ],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function bootstrapSubscriptions(DataProtectionConfiguration $dataProtection, array $projections): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [Subscribe::class, Subscribed::class, Subscription::class, ...array_keys($projections)],
            [DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone'), ...$projections],
            [$dataProtection, JMSConverterConfiguration::createWithDefaults(), EventSourcingConfiguration::createWithDefaults()],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE, ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private ?SimpleMessageChannelBuilder $membersChannel = null;
}

final class Subscribe
{
    public function __construct(public string $memberId, public string $email)
    {
    }
}

final class Subscribed
{
    public function __construct(#[DataSubjectId] public string $memberId, #[Sensitive(replacement: 'forgotten@example.com')] public string $email)
    {
    }
}

#[EventSourcingAggregate]
#[Stream('subscriptions_of_data_protection_tests')]
final class Subscription
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $memberId;

    #[CommandHandler]
    public static function subscribe(Subscribe $command): array
    {
        return [new Subscribed($command->memberId, $command->email)];
    }

    #[Apply]
    public function applySubscribed(Subscribed $event): void
    {
        $this->memberId = $event->memberId;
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
