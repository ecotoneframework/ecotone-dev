<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Conformance;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\TransactionIsolationLevel;
use Ecotone\Api\Attribute\Around;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\AsynchronousRunningEndpoint;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Gathered;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\PropagateHeaders;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\Router;
use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\Api\Attribute\Splitter;
use Ecotone\Api\Dbal\Attribute\DbalTransaction;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ErrorCode\HandlerErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\GatheringConfiguration;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Gateway\GatheredGroups;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Interceptor\Precedence;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Api\Messaging\GatheredParts;
use Ecotone\Api\Messaging\GatheredReleaseReason;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionRebuild;
use Ecotone\Api\Scheduling\Duration;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class GatheringConformanceTest extends TestCase
{
    use ConcurrentConsumers;
    private const ENTERPRISE_LICENCE = 'eyJzaWduYXR1cmUiOiJxRmtrSDdCQkxzdUlTRzExZmVXeHVKVTY3bGZScmFSTFBpb0VUaGdoZTAyYWRjajlVRkNWWXhvaGl4YXhoaEFlNzU5aExOT0R5NXo1T2N2eFppUGQyemRRblYrb1dNZjFwM2lqbFN4cUg1MDhVV1wvOG90TllkM28wMVRZRmdMSjU4RXJzYThLcUJib0Z1MmhaZW9lczQ3elM2VHR5TzFGV2pOeWxlbG1aRWNLUHFydFhzOTNcL1YxY0wwWVg4UFBOZDl6bVRPOWxyc3UzM3F1anBXVlB4eVRMTW4yK3lPc3Jxa2pJZDArSU1LSWl0dG1IZGlBcml6NnZIXC93RnFKTU5Od2JKWnFsUXRNa3pQc3pvRlFseVgyZnNPTG5CTWNCajA5S0VnNjhVcG14OVwvUnBHZXBNV2UzcThYeFZMa3laOEtXdndEN2JBZDZPSXVoejlxRThyamVQVVVsbUxybm0wd3ZFYjV6UVZEbU5OY21uZnNkMEYyazJhSldySzc5VXlEWVY3UFNvVkZiM0diV0VNN2p1STVFV2w5cTVaWXJiOGxFcmxTTmNpYmQwbCttMWkzUWk1TnZhU1RscHBTV1BGS0g4c2x5dDhKRzV4YXZqQlJFU3BJWGVDNE9VREdoZDRJNEhaaEpDXC9Wcm9Nb0FRNzBMaXRrUHcxWkdWQ1dqTURucHdNdWRyWThpMVQwak5MRytXYlpYckpvRHZxd0x4SENKdU9EWnhuYVNISkVVSVFndGViUXZPRURIKzBjN0o0VVJMWkV2NnU2d2tcL1F6TzlPVnVVS1BubDkzK1dVam8xVDZqOEJ0MEtSeHhsMmtBY2pQcE9wWTg5Q25BQlBtckF4THJhYkxXeThpZmxVQ0cwUjNmZzB4UnpiMjlMSENvUW95b2NmRStzYjhFYz0iLCJkYXRhIjp7ImVtYWlsIjoiam9obnlAd3AucGwiLCJleHBpcmVBdCI6IjIwMzItMTAtMTEgMDA6MDA6MDAiLCJpc0VudGVycHJpc2VQbHVzIjpmYWxzZX19';

    public function test_gathered_flow_with_dbal_is_accepted_without_test_configuration(): void
    {
        $handler = new class () {
            #[Splitter('parts', endpointId: 'parts.split', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
            }
        };

        $ecotone = EcotoneLite::bootstrap(
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
        );

        self::assertInstanceOf(GatheredGroups::class, $ecotone->getServiceFromContainer(GatheredGroups::class));
    }

    public function test_group_lookup_before_split_transaction_commits_names_outbox_and_replay(): void
    {
        $handler = new class () {
            public array $gathered = [];
            public FlowTestSupport $other;
            public ?string $failure = null;

            #[DbalTransaction]
            #[CommandHandler('split', endpointId: 'start.split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'visibility.split', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work', endpointId: 'visibility.work')]
            public function work(int $part, #[Header('ecotone_gathering_group_id')] string $groupId): int
            {
                if ($part === 20) {
                    try {
                        $this->other->getGateway(GatheredGroups::class)->requestRelease($groupId);
                    } catch (Throwable $failure) {
                        $this->failure = $failure->getMessage();
                    }
                }

                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'visibility.summary')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };
        $channels = [
            SimpleMessageChannelBuilder::createQueueChannel('summaries', isAutoAcked: false),
        ];
        $bootstrap = static fn (): FlowTestSupport => EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [...$channels, DbalConfiguration::createWithDefaults()->withDeduplication(isDeduplicatedEnabled: false)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $other = $bootstrap();
        $handler->other = $other;
        $splitter = $bootstrap();
        $splitter->sendCommandWithRouting('split', [10, 20]);

        self::assertNotNull($handler->failure);
        self::assertStringContainsString('transaction has not committed yet', $handler->failure);
        self::assertStringContainsString('outbox', $handler->failure);
        self::assertStringContainsString('replay the report', $handler->failure);
        self::assertSame([], $handler->gathered);
        $other->run('summaries');
        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 10, 2 => 20], $handler->gathered[0]->results);
    }

    public function test_open_group_survives_application_restart(): void
    {
        $handler = new class () {
            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'work.handler')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $previousGroups = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler');
        $ecotone->sendCommandWithRouting('split', [10, 20]);

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $groups = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler');
        self::assertCount(count($previousGroups) + 1, $groups);
        $groups = array_values(array_filter($groups, static fn (array $group): bool => ! in_array($group['groupId'], array_column($previousGroups, 'groupId'), true)));
        self::assertSame(2, $groups[0]['expectedSize']);
        self::assertSame(0, $groups[0]['recorded']);
        self::assertSame([1, 2], $groups[0]['missingPartNumbers']);
    }

    #[DataProvider('implementations')]
    public function test_timeout_trigger_outlives_the_split_messages_time_to_live(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered(timeout: new Duration(minutes: 30))]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                $durable ? DbalBackedMessageChannelBuilder::create('summaries') : SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20], metadata: [MessageHeaders::TIME_TO_LIVE => 60_000]);
        $ecotone->run('workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('summaries');
        self::assertSame([], $handler->gathered);
        $ecotone->advanceTimeBy(new Duration(minutes: 29));
        $ecotone->run('summaries');
        self::assertSame([], $handler->gathered);
        $ecotone->advanceTimeBy(new Duration(minutes: 1));
        $ecotone->run('summaries');
        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 20], $handler->gathered[0]->results);
        self::assertSame([2], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(2, $handler->gathered[0]->size);
        self::assertSame([10, 20], $handler->gathered[0]->originalPayload);
        self::assertSame(GatheredReleaseReason::TIMEOUT, $handler->gathered[0]->releaseReason);
    }

    #[DataProvider('implementations')]
    public function test_timeout_releases_group_with_missing_parts_reported(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered(timeout: new Duration(minutes: 30))]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                $durable ? DbalBackedMessageChannelBuilder::create('summaries') : SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->run('workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('summaries');
        self::assertSame([], $handler->gathered);
        $ecotone->advanceTimeBy(new Duration(minutes: 29));
        $ecotone->run('summaries');
        self::assertSame([], $handler->gathered);
        $ecotone->advanceTimeBy(new Duration(minutes: 1));
        $ecotone->run('summaries');
        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 20], $handler->gathered[0]->results);
        self::assertSame([2], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(2, $handler->gathered[0]->size);
        self::assertSame([10, 20], $handler->gathered[0]->originalPayload);
        self::assertSame(GatheredReleaseReason::TIMEOUT, $handler->gathered[0]->releaseReason);
    }

    #[DataProvider('implementations')]
    public function test_late_part_is_dropped_and_noted_on_closed_group(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered(timeout: new Duration(minutes: 30))]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $before = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $groups = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler');
        $groupId = array_values(array_diff(array_column($groups, 'groupId'), array_column($before, 'groupId')))[0];
        $ecotone->advanceTimeBy(new Duration(minutes: 30));
        $ecotone->run('summaries');
        self::assertCount(1, $handler->gathered);
        self::assertSame([1, 2], $handler->gathered[0]->missingPartNumbers);
        $ecotone->run('workers');
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        $closed = array_values(array_filter($ecotone->getGateway(GatheredGroups::class)->listClosedGroups('timeout.summary.handler'), static fn (array $group): bool => $group['groupId'] === $groupId));
        self::assertCount(1, $closed);
        self::assertSame('released', $closed[0]['state']);
        self::assertSame(2, $closed[0]['latePartCount']);
        self::assertSame(0, $closed[0]['recorded']);
    }

    #[DataProvider('implementations')]
    public function test_cleanup_retains_closed_groups_for_seven_days_from_release_and_never_removes_open_groups(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $before = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler');
        $ecotone->sendCommandWithRouting('split', []);
        $groups = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler');
        $closedGroupId = array_values(array_diff(array_column($groups, 'groupId'), array_column($before, 'groupId')))[0];
        $ecotone->advanceTimeBy(new Duration(days: 6));
        $ecotone->run('summaries');
        $ecotone->sendCommandWithRouting('split', [10]);
        $groups = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler');
        $openGroupId = array_values(array_diff(array_column($groups, 'groupId'), array_column($before, 'groupId')))[0];
        $ecotone->advanceTimeBy(new Duration(days: 1));
        $ecotone->runConsoleCommand('ecotone:gathering:remove-expired-groups');
        self::assertContains($closedGroupId, array_column($ecotone->getGateway(GatheredGroups::class)->listClosedGroups('timeout.summary.handler'), 'groupId'));
        $ecotone->advanceTimeBy(new Duration(days: 6));
        $ecotone->runConsoleCommand('ecotone:gathering:remove-expired-groups');

        self::assertNotContains($closedGroupId, array_column($ecotone->getGateway(GatheredGroups::class)->listClosedGroups('timeout.summary.handler'), 'groupId'));
        self::assertContains($openGroupId, array_column($ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler'), 'groupId'));
    }

    #[DataProvider('implementations')]
    public function test_configured_retention_applies_to_gateway_cleanup(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[ServiceContext]
            public function gathering(): array
            {
                return [GatheringConfiguration::createWithDefaults()->withRetention(new Duration(days: 2))];
            }

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $before = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler');
        $ecotone->sendCommandWithRouting('split', []);
        $groups = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler');
        $groupId = array_values(array_diff(array_column($groups, 'groupId'), array_column($before, 'groupId')))[0];
        $ecotone->run('summaries');
        $ecotone->advanceTimeBy(new Duration(days: 1));
        $ecotone->getGateway(GatheredGroups::class)->removeExpiredGroups();
        self::assertContains($groupId, array_column($ecotone->getGateway(GatheredGroups::class)->listClosedGroups('timeout.summary.handler'), 'groupId'));
        $ecotone->advanceTimeBy(new Duration(days: 1));
        $ecotone->getGateway(GatheredGroups::class)->removeExpiredGroups();
        self::assertNotContains($groupId, array_column($ecotone->getGateway(GatheredGroups::class)->listClosedGroups('timeout.summary.handler'), 'groupId'));
    }

    #[DataProvider('implementations')]
    public function test_part_for_cleaned_up_group_is_refused_with_the_retention_setting(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered(timeout: new Duration(minutes: 30))]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $before = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $groups = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler');
        $groupId = array_values(array_diff(array_column($groups, 'groupId'), array_column($before, 'groupId')))[0];
        $ecotone->advanceTimeBy(new Duration(minutes: 30));
        $ecotone->run('summaries');
        self::assertCount(1, $handler->gathered);
        self::assertSame([1, 2], $handler->gathered[0]->missingPartNumbers);
        $ecotone->advanceTimeBy(new Duration(days: 7));
        $ecotone->getGateway(GatheredGroups::class)->removeExpiredGroups();
        $ecotone->run('workers');

        $this->expectExceptionCode(HandlerErrorCode::GatheringGroupNotFound->value);
        $this->expectExceptionMessage("Gathering group '{$groupId}' was not found. Its closed-group retention may have expired, or the split's transaction has not committed yet. Increase GatheringConfiguration::withRetention(...) or replay failed parts before running ecotone:gathering:remove-expired-groups. For non-transactional part/report channels, send the split through an outbox / combined channel so parts are published with the commit, then replay the report.");
        $ecotone->run('summaries');
    }

    #[DataProvider('implementations')]
    public function test_timeout_deadline_is_measured_from_the_split(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered(timeout: new Duration(minutes: 30))]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $before = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->advanceTimeBy(new Duration(minutes: 29));
        $groups = array_values(array_filter($ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], array_column($before, 'groupId'), true)));

        self::assertCount(1, $groups);
        self::assertSame((new DateTimeImmutable('2026-01-01 12:30:00 UTC'))->getTimestamp() * 1000, $groups[0]['deadline']);
    }

    #[DataProvider('implementations')]
    public function test_replayed_split_schedules_only_one_timeout(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];
            public int $summaryDeliveries = 0;

            #[Around(precedence: Precedence::DATABASE_TRANSACTION_PRECEDENCE - 1, pointcut: AsynchronousRunningEndpoint::class)]
            public function replaySplit(MethodInvocation $invocation, AsynchronousRunningEndpoint $endpoint): mixed
            {
                $again = $invocation->cloneCurrentState();
                if ($endpoint->getEndpointId() === 'summaries') {
                    $this->summaryDeliveries++;
                }
                $result = $invocation->proceed();
                if ($endpoint->getEndpointId() === 'splits') {
                    $again->proceed();
                }

                return $result;
            }

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('splits')]
            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered(timeout: new Duration(minutes: 30))]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                ...($durable ? [DbalConfiguration::createWithDefaults()->withDeduplication(isDeduplicatedEnabled: false)] : []),
                SimpleMessageChannelBuilder::createQueueChannel('splits'),
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->run('splits');
        $ecotone->advanceTimeBy(new Duration(minutes: 30));
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame(1, $handler->summaryDeliveries);
    }

    public function test_failed_part_of_a_gathering_split_handler_is_replayed_from_the_dead_letter(): void
    {
        $handler = new class () {
            public array $gathered = [];
            public bool $fail = true;

            #[CommandHandler('split', endpointId: 'stacked.split', outputChannelName: 'work')]
            #[Splitter(gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('replay_workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                if ($part === 20 && $this->fail) {
                    throw new RuntimeException('Part needs repair');
                }

                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('dbal_dead_letter'),
                DbalBackedMessageChannelBuilder::create('replay_workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $before = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler');
        $deadLetters = $ecotone->getGateway(DeadLetterGateway::class);
        $previousFailures = array_map(static fn ($failure): string => $failure->getMessageId(), $deadLetters->list(1000, 0));
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->run('replay_workers', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $ecotone->run('summaries');
        self::assertSame([], $handler->gathered);
        $groups = array_values(array_filter($ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], array_column($before, 'groupId'), true)));
        self::assertCount(1, $groups);
        self::assertSame(1, $groups[0]['recorded']);
        self::assertSame([2], $groups[0]['missingPartNumbers']);
        $ecotone->advanceTimeBy(new Duration(days: 30));
        $ecotone->run('summaries');
        self::assertSame([], $handler->gathered);
        $failures = array_values(array_filter($deadLetters->list(1000, 0), static fn ($failure): bool => ! in_array($failure->getMessageId(), $previousFailures, true)));
        self::assertCount(1, $failures);
        $handler->fail = false;
        $deadLetters->replay($failures[0]->getMessageId());
        $ecotone->run('replay_workers');
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 20, 2 => 40], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(GatheredReleaseReason::ALL_PARTS_ACCOUNTED_FOR, $handler->gathered[0]->releaseReason);
    }

    public function test_asynchronous_split_handler_on_a_dbal_channel_gathers_every_part(): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[Asynchronous('stacked_gather_workers')]
            #[CommandHandler('split.gather', endpointId: 'split.gather.handler', outputChannelName: 'gather.parts')]
            #[Splitter(gatherChannelName: 'gather.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('gather.parts')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('stacked_gather_summaries')]
            #[InternalHandler('gather.summary', endpointId: 'gather.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts->results;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [
                DbalBackedMessageChannelBuilder::create('stacked_gather_workers'),
                DbalBackedMessageChannelBuilder::create('stacked_gather_summaries'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $ecotone->sendCommandWithRouting('split.gather', [10, 20]);
        self::assertSame([], $handler->gathered);
        $ecotone->run('stacked_gather_workers');
        self::assertSame([], $handler->gathered);
        $ecotone->run('stacked_gather_summaries');
        self::assertSame([[1 => 20, 2 => 40]], $handler->gathered);
    }

    public function test_generator_result_of_a_gathering_split_handler_gathers_every_part(): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[Asynchronous('generator_gather_workers')]
            #[CommandHandler('generator.gather', endpointId: 'generator.gather.handler', outputChannelName: 'generator.parts')]
            #[Splitter(gatherChannelName: 'generator.summary')]
            public function split(): Generator
            {
                yield 'second' => 20;
                yield 'first' => 10;
            }

            #[InternalHandler('generator.parts')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('generator_gather_summaries')]
            #[InternalHandler('generator.summary', endpointId: 'generator.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [
                DbalBackedMessageChannelBuilder::create('generator_gather_workers'),
                DbalBackedMessageChannelBuilder::create('generator_gather_summaries'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $ecotone->sendCommandWithRouting('generator.gather');
        self::assertSame([], $handler->gathered);
        $ecotone->run('generator_gather_workers');
        self::assertSame([], $handler->gathered);
        $ecotone->run('generator_gather_summaries');
        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 40, 2 => 20], $handler->gathered[0]->results);
        self::assertSame([20, 10], $handler->gathered[0]->originalPayload);
    }

    public function test_asynchronous_split_handler_and_its_parts_share_the_consumer_transaction(): void
    {
        $handler = new class () {
            #[Asynchronous('stacked_transaction_workers')]
            #[CommandHandler('split.transaction', endpointId: 'split.transaction.handler', outputChannelName: 'transaction.parts')]
            #[Splitter]
            public function split(string $id, #[Reference] DocumentStore $documents): array
            {
                $documents->addDocument('split_transaction', $id, '{"handled":true}');
                return [[$id, 1], [$id, 2]];
            }

            #[InternalHandler('transaction.parts')]
            public function work(array $part, #[Reference] DocumentStore $documents): void
            {
                if ($part[1] === 2) {
                    throw new RuntimeException('Roll back the handler and its first part');
                }
                $documents->addDocument('split_transaction_parts', $part[0], '{"part":1}');
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('dbal_dead_letter'),
                DbalBackedMessageChannelBuilder::create('stacked_transaction_workers'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $id = $ecotone->now()->format('Y-m-d') . '.split.transaction';
        $deadLetters = $ecotone->getGateway(DeadLetterGateway::class);
        $previousFailures = array_map(static fn ($failure): string => $failure->getMessageId(), $deadLetters->list(1000, 0));
        $ecotone->sendCommandWithRouting('split.transaction', $id);
        $ecotone->run('stacked_transaction_workers', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $failures = array_values(array_filter($deadLetters->list(1000, 0), static fn ($failure): bool => ! in_array($failure->getMessageId(), $previousFailures, true)));
        self::assertCount(1, $failures);
        self::assertSame('Roll back the handler and its first part', $failures[0]->getMessage());
        self::assertNull($ecotone->getGateway(DocumentStore::class)->findDocument('split_transaction', $id));
        self::assertNull($ecotone->getGateway(DocumentStore::class)->findDocument('split_transaction_parts', $id));
    }

    public function test_replayed_failed_part_completes_group_without_timeout(): void
    {
        $handler = new class () {
            public array $gathered = [];
            public bool $fail = true;

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('replay_workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                if ($part === 20 && $this->fail) {
                    throw new RuntimeException('Part needs repair');
                }

                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('dbal_dead_letter'),
                DbalBackedMessageChannelBuilder::create('replay_workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $before = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler');
        $deadLetters = $ecotone->getGateway(DeadLetterGateway::class);
        $previousFailures = array_map(static fn ($failure): string => $failure->getMessageId(), $deadLetters->list(1000, 0));
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->run('replay_workers', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $ecotone->run('summaries');
        self::assertSame([], $handler->gathered);
        $groups = array_values(array_filter($ecotone->getGateway(GatheredGroups::class)->listOpenGroups('timeout.summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], array_column($before, 'groupId'), true)));
        self::assertCount(1, $groups);
        self::assertSame(1, $groups[0]['recorded']);
        self::assertSame([2], $groups[0]['missingPartNumbers']);
        $ecotone->advanceTimeBy(new Duration(days: 30));
        $ecotone->run('summaries');
        self::assertSame([], $handler->gathered);
        $failures = array_values(array_filter($deadLetters->list(1000, 0), static fn ($failure): bool => ! in_array($failure->getMessageId(), $previousFailures, true)));
        self::assertCount(1, $failures);
        $handler->fail = false;
        $deadLetters->replay($failures[0]->getMessageId());
        $ecotone->run('replay_workers');
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 20, 2 => 40], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(GatheredReleaseReason::ALL_PARTS_ACCOUNTED_FOR, $handler->gathered[0]->releaseReason);
    }

    #[DataProvider('implementations')]
    public function test_timeout_after_completion_does_not_invoke_a_retained_group_again(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered(timeout: new Duration(days: 30))]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->run('workers');
        $ecotone->run('summaries');
        self::assertCount(1, $handler->gathered);
        $ecotone->advanceTimeBy(new Duration(days: 30));
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame(GatheredReleaseReason::ALL_PARTS_ACCOUNTED_FOR, $handler->gathered[0]->releaseReason);
    }

    #[DataProvider('implementations')]
    public function test_timeout_after_retention_cleanup_does_not_recreate_the_group(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered(timeout: new Duration(days: 30))]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->run('workers');
        $ecotone->run('summaries');
        self::assertCount(1, $handler->gathered);
        $ecotone->advanceTimeBy(new Duration(days: 7));
        $ecotone->getGateway(GatheredGroups::class)->removeExpiredGroups();
        $ecotone->advanceTimeBy(new Duration(days: 23));
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame(GatheredReleaseReason::ALL_PARTS_ACCOUNTED_FOR, $handler->gathered[0]->releaseReason);
    }

    #[DataProvider('implementations')]
    public function test_two_manual_release_requests_invoke_the_gathered_handler_once(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $groups = $ecotone->getGateway(GatheredGroups::class);
        $before = $groups->listOpenGroups('timeout.summary.handler');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $opened = array_values(array_filter($groups->listOpenGroups('timeout.summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], array_column($before, 'groupId'), true)));
        self::assertSame('open', $opened[0]['state']);
        $groupId = $opened[0]['groupId'];
        $ecotone->run('workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('summaries');

        $groups->requestRelease($groupId);
        $groups->requestRelease($groupId);
        self::assertSame([], $handler->gathered);
        self::assertContains($groupId, array_column($groups->listOpenGroups('timeout.summary.handler'), 'groupId'));
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 20], $handler->gathered[0]->results);
        self::assertSame([2], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(GatheredReleaseReason::MANUAL_RELEASE, $handler->gathered[0]->releaseReason);
        self::assertNotContains($groupId, array_column($groups->listOpenGroups('timeout.summary.handler'), 'groupId'));
    }

    #[DataProvider('implementations')]
    public function test_manual_release_is_requested_until_its_trigger_is_consumed(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $groups = $ecotone->getGateway(GatheredGroups::class);
        $before = $groups->listOpenGroups('timeout.summary.handler');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $opened = array_values(array_filter($groups->listOpenGroups('timeout.summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], array_column($before, 'groupId'), true)));
        self::assertSame('open', $opened[0]['state']);
        $groupId = $opened[0]['groupId'];
        $ecotone->run('workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('summaries');

        self::assertNull($groups->requestRelease($groupId));
        self::assertSame([], $handler->gathered);
        self::assertContains($groupId, array_column($groups->listOpenGroups('timeout.summary.handler'), 'groupId'));
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 20], $handler->gathered[0]->results);
        self::assertSame([2], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(GatheredReleaseReason::MANUAL_RELEASE, $handler->gathered[0]->releaseReason);
        self::assertNotContains($groupId, array_column($groups->listOpenGroups('timeout.summary.handler'), 'groupId'));
    }

    #[DataProvider('implementations')]
    public function test_discard_closes_the_group_without_invoking_its_handler(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $groups = $ecotone->getGateway(GatheredGroups::class);
        $before = $groups->listOpenGroups('timeout.summary.handler');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $opened = array_values(array_filter($groups->listOpenGroups('timeout.summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], array_column($before, 'groupId'), true)));
        $groupId = $opened[0]['groupId'];
        $ecotone->run('workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('summaries');

        $groups->discard($groupId);
        self::assertSame([], $handler->gathered);
        self::assertNotContains($groupId, array_column($groups->listOpenGroups('timeout.summary.handler'), 'groupId'));
        $closed = array_values(array_filter($groups->listClosedGroups('timeout.summary.handler'), static fn (array $group): bool => $group['groupId'] === $groupId));
        self::assertSame('discarded', $closed[0]['state']);
        self::assertSame(1, $closed[0]['recorded']);
        self::assertSame([2], $closed[0]['missingPartNumbers']);
        self::assertSame($ecotone->now()->unixTime()->inMilliseconds(), $closed[0]['closedAt']);
        $ecotone->advanceTimeBy(new Duration(days: 1));
        $groups->discard($groupId);
        $groups->requestRelease($groupId);
        $ecotone->run('workers');
        $ecotone->run('summaries');
        $after = array_values(array_filter($groups->listClosedGroups('timeout.summary.handler'), static fn (array $group): bool => $group['groupId'] === $groupId));

        self::assertSame([], $handler->gathered);
        self::assertSame($closed[0]['closedAt'], $after[0]['closedAt']);
        self::assertSame(1, $after[0]['latePartCount']);
    }

    #[DataProvider('implementations')]
    public function test_console_lists_open_group_progress(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $groups = $ecotone->getGateway(GatheredGroups::class);
        $before = $groups->listOpenGroups('timeout.summary.handler');
        $ecotone->sendCommandWithRouting('split', [10, 20], metadata: ['correlationId' => 'c0ffee00-0000-4000-8000-000000000003']);
        $opened = array_values(array_filter($groups->listOpenGroups('timeout.summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], array_column($before, 'groupId'), true)));
        $groupId = $opened[0]['groupId'];
        $ecotone->run('workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('summaries');

        $listing = $ecotone->getServiceFromContainer(ConfiguredMessagingSystem::class)->runConsoleCommand('ecotone:gathering:list', ['endpointId' => 'timeout.summary.handler']);
        $row = array_values(array_filter($listing->rows, static fn (array $row): bool => $row[0] === $groupId));

        self::assertSame(['Group id', 'Endpoint id', 'Group key', 'Correlation id', 'State', 'Expected size', 'Recorded', 'Missing parts', 'Late parts', 'Opened at', 'Deadline', 'Closed at', 'Release reason'], $listing->columnHeaders);
        self::assertSame([[$groupId, 'timeout.summary.handler', '', 'c0ffee00-0000-4000-8000-000000000003', 'open', 2, 1, '2', 0, '2026-01-01T12:00:00+00:00', 'no deadline', '', '']], $row);
    }

    #[DataProvider('implementations')]
    public function test_console_release_reports_requested_before_handler_consumption(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $groups = $ecotone->getGateway(GatheredGroups::class);
        $before = $groups->listOpenGroups('timeout.summary.handler');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $opened = array_values(array_filter($groups->listOpenGroups('timeout.summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], array_column($before, 'groupId'), true)));
        $groupId = $opened[0]['groupId'];
        $ecotone->run('workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('summaries');

        $result = $ecotone->getServiceFromContainer(ConfiguredMessagingSystem::class)->runConsoleCommand('ecotone:gathering:release', ['groupId' => $groupId]);
        self::assertSame(['Group id', 'Status'], $result->columnHeaders);
        self::assertSame([[$groupId, 'release requested']], $result->rows);
        self::assertSame([], $handler->gathered);
        self::assertContains($groupId, array_column($groups->listOpenGroups('timeout.summary.handler'), 'groupId'));
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 20], $handler->gathered[0]->results);
        self::assertSame([2], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(GatheredReleaseReason::MANUAL_RELEASE, $handler->gathered[0]->releaseReason);
        self::assertNotContains($groupId, array_column($groups->listOpenGroups('timeout.summary.handler'), 'groupId'));
    }

    #[DataProvider('implementations')]
    public function test_console_discards_a_group_without_invoking_its_handler(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $groups = $ecotone->getGateway(GatheredGroups::class);
        $before = $groups->listOpenGroups('timeout.summary.handler');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $opened = array_values(array_filter($groups->listOpenGroups('timeout.summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], array_column($before, 'groupId'), true)));
        $groupId = $opened[0]['groupId'];
        $ecotone->run('workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('summaries');

        $result = $ecotone->getServiceFromContainer(ConfiguredMessagingSystem::class)->runConsoleCommand('ecotone:gathering:discard', ['groupId' => $groupId]);
        self::assertSame([[$groupId, 'discarded']], $result->rows);
        self::assertSame([], $handler->gathered);
        self::assertNotContains($groupId, array_column($groups->listOpenGroups('timeout.summary.handler'), 'groupId'));
        $closed = array_values(array_filter($groups->listClosedGroups('timeout.summary.handler'), static fn (array $group): bool => $group['groupId'] === $groupId));
        self::assertSame('discarded', $closed[0]['state']);
        self::assertSame(1, $closed[0]['recorded']);
        self::assertSame([2], $closed[0]['missingPartNumbers']);
        self::assertSame($ecotone->now()->unixTime()->inMilliseconds(), $closed[0]['closedAt']);
        $ecotone->advanceTimeBy(new Duration(days: 1));
        $groups->discard($groupId);
        $groups->requestRelease($groupId);
        $ecotone->run('workers');
        $ecotone->run('summaries');
        $after = array_values(array_filter($groups->listClosedGroups('timeout.summary.handler'), static fn (array $group): bool => $group['groupId'] === $groupId));

        self::assertSame([], $handler->gathered);
        self::assertSame($closed[0]['closedAt'], $after[0]['closedAt']);
        self::assertSame(1, $after[0]['latePartCount']);
    }

    #[DataProvider('releaseTriggers')]
    public function test_failed_release_handler_keeps_group_open_until_normal_retry(bool $durable, string $trigger): void
    {
        $handler = new class () {
            public array $gathered = [];
            public bool $fail = true;

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'timeout.split', outputChannelName: 'work', gatherChannelName: 'timeout.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'timeout.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered(timeout: new Duration(minutes: 30))]
            #[Asynchronous('summaries')]
            #[InternalHandler('timeout.summary', endpointId: 'timeout.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                if ($this->fail) {
                    throw new RuntimeException('Summary failed');
                }
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries', isAutoAcked: false),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $groups = $ecotone->getGateway(GatheredGroups::class);
        $before = $groups->listOpenGroups('timeout.summary.handler');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $opened = array_values(array_filter($groups->listOpenGroups('timeout.summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], array_column($before, 'groupId'), true)));
        $groupId = $opened[0]['groupId'];
        $ecotone->run('workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('summaries');
        if ($trigger === 'timeout') {
            $ecotone->advanceTimeBy(new Duration(minutes: 30));
        } else {
            $groups->requestRelease($groupId);
        }
        try {
            $ecotone->run('summaries', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
            self::fail();
        } catch (RuntimeException $failure) {
            self::assertSame('Summary failed', $failure->getMessage());
        }
        $stillOpen = array_values(array_filter($groups->listOpenGroups('timeout.summary.handler'), static fn (array $group): bool => $group['groupId'] === $groupId));
        self::assertCount(1, $stillOpen);
        self::assertSame(1, $stillOpen[0]['recorded']);
        self::assertSame([2], $stillOpen[0]['missingPartNumbers']);
        self::assertSame([], $handler->gathered);
        $handler->fail = false;
        $ecotone->run('summaries', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 20], $handler->gathered[0]->results);
        self::assertSame([2], $handler->gathered[0]->missingPartNumbers);
        self::assertSame($trigger === 'timeout' ? GatheredReleaseReason::TIMEOUT : GatheredReleaseReason::MANUAL_RELEASE, $handler->gathered[0]->releaseReason);
    }

    public static function releaseTriggers(): iterable
    {
        foreach ([false, true] as $durable) {
            foreach (['timeout', 'manual'] as $trigger) {
                yield ($durable ? 'dbal' : 'in-memory') . ': ' . $trigger => [$durable, $trigger];
            }
        }
    }

    #[DataProvider('implementations')]
    public function test_gathered_parts_restore_typed_results_and_original_payload(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('typed.split', outputChannelName: 'typed.parts')]
            public function start(GatheringImport $command): GatheringImport
            {
                return $command;
            }

            #[Splitter('typed.parts', endpointId: 'typed.splitter', outputChannelName: 'typed.work', gatherChannelName: 'typed.summary')]
            public function split(GatheringImport $command): array
            {
                return $command->parts;
            }

            #[InternalHandler('typed.work')]
            public function work(int $part): GatheringPartResult
            {
                return new GatheringPartResult($part * 2);
            }

            #[Gathered]
            #[Asynchronous('typed.summaries')]
            #[InternalHandler('typed.summary', endpointId: 'typed.summary.handler')]
            public function summary(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('typed.summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $command = new GatheringImport('import-1', [10, 20]);
        $ecotone->sendCommandWithRouting('typed.split', $command);
        $ecotone->run('typed.summaries');

        self::assertCount(1, $handler->gathered);
        self::assertEquals($command, $handler->gathered[0]->originalPayload);
        self::assertEquals([1 => new GatheringPartResult(20), 2 => new GatheringPartResult(40)], $handler->gathered[0]->results);
    }

    #[DataProvider('implementations')]
    public function test_original_payload_is_a_snapshot_of_the_message_at_the_split(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('typed.split', outputChannelName: 'typed.parts')]
            public function start(GatheringImport $command): GatheringImport
            {
                return $command;
            }

            #[Splitter('typed.parts', endpointId: 'typed.splitter', outputChannelName: 'typed.work', gatherChannelName: 'typed.summary')]
            public function split(GatheringImport $command): array
            {
                return $command->parts;
            }

            #[InternalHandler('typed.work')]
            public function work(int $part): GatheringPartResult
            {
                return new GatheringPartResult($part * 2);
            }

            #[Gathered]
            #[Asynchronous('typed.summaries')]
            #[InternalHandler('typed.summary', endpointId: 'typed.summary.handler')]
            public function summary(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('typed.summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $command = new GatheringImport('import-1', [10, 20]);
        $ecotone->sendCommandWithRouting('typed.split', $command);
        $command->parts = [99];
        $ecotone->run('typed.summaries');

        self::assertCount(1, $handler->gathered);
        self::assertEquals(new GatheringImport('import-1', [10, 20]), $handler->gathered[0]->originalPayload);
        self::assertEquals([1 => new GatheringPartResult(20), 2 => new GatheringPartResult(40)], $handler->gathered[0]->results);
    }

    #[DataProvider('implementations')]
    public function test_progress_lists_accounted_parts_in_split_order(bool $durable): void
    {
        $handler = new class () {
            #[CommandHandler('progress.split', outputChannelName: 'progress.parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('progress.parts', endpointId: 'progress.splitter', outputChannelName: 'progress.work', gatherChannelName: 'progress.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Router('progress.work')]
            public function route(int $part): string
            {
                return match ($part) {
                    1 => 'progress.slow',
                    2 => 'progress.medium',
                    default => 'progress.fast',
                };
            }

            #[Asynchronous('slow_workers')]
            #[InternalHandler('progress.slow', endpointId: 'progress.slow.handler')]
            public function slow(int $part): int
            {
                return $part;
            }

            #[Asynchronous('medium_workers')]
            #[InternalHandler('progress.medium', endpointId: 'progress.medium.handler')]
            public function medium(int $part): int
            {
                return $part;
            }

            #[InternalHandler('progress.fast')]
            public function fast(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('progress_summaries')]
            #[InternalHandler('progress.summary', endpointId: 'progress.summary.handler')]
            public function summary(GatheredParts $parts): void
            {
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $groups = $ecotone->getGateway(GatheredGroups::class);
        $before = $groups->listOpenGroups('progress.summary.handler');
        $ecotone->sendCommandWithRouting('progress.split', [1, 2, 3]);
        $ecotone->run('progress_summaries');
        $ecotone->run('medium_workers');
        $ecotone->run('progress_summaries');
        $opened = array_values(array_filter($groups->listOpenGroups('progress.summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], array_column($before, 'groupId'), true)));

        self::assertCount(1, $opened);
        self::assertSame(2, $opened[0]['recorded']);
        self::assertSame([1], $opened[0]['missingPartNumbers']);
        $groups->requestRelease($opened[0]['groupId']);
        $ecotone->run('progress_summaries');
        $closed = array_values(array_filter($groups->listClosedGroups('progress.summary.handler'), static fn (array $group): bool => $group['groupId'] === $opened[0]['groupId']));
        self::assertSame(2, $closed[0]['recorded']);
    }

    public static function implementations(): iterable
    {
        yield 'in-memory' => [false];
        yield 'dbal' => [true];
    }

    #[DataProvider('implementations')]
    public function test_asynchronous_projection_rebuild_is_one_group_under_its_endpoint_id_that_closes_once(bool $durable): void
    {
        $projection = new #[Projection('gathered_run_orders'), FromStream('gathered_run_orders_stream'), ProjectionRebuild(asyncChannelName: 'gathered_run_rebuilds')] class () {
            public int $placed = 0;

            #[EventHandler('gathered_run.order_placed')]
            public function whenPlaced(array $event): void
            {
                $this->placed++;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$projection::class],
            containerOrAvailableServices: $durable ? [$projection, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$projection],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('gathered_run_rebuilds')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $ecotone->withEventStream('gathered_run_orders_stream', [Event::createWithType('gathered_run.order_placed', ['orderId' => '1'])]);
        $groups = $ecotone->getGateway(GatheredGroups::class);
        $earlier = array_column([...$groups->listOpenGroups('gathered_run_orders.rebuild'), ...$groups->listClosedGroups('gathered_run_orders.rebuild')], 'groupId');
        $groupsOfThisRun = static fn (array $listed): array => array_values(array_map(static fn (array $group): array => [$group['state'], $group['expectedSize'], $group['recorded']], array_filter($listed, static fn (array $group): bool => ! in_array($group['groupId'], $earlier, true))));

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'gathered_run_orders']);

        self::assertSame([['open', 1, 0]], $groupsOfThisRun($groups->listOpenGroups('gathered_run_orders.rebuild')));

        $ecotone->run('gathered_run_rebuilds', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame([], $groupsOfThisRun($groups->listOpenGroups('gathered_run_orders.rebuild')));
        self::assertSame([['released', 1, 1]], $groupsOfThisRun($groups->listClosedGroups('gathered_run_orders.rebuild')));
        self::assertSame(1, $projection->placed);
    }

    #[DataProvider('implementations')]
    public function test_listing_a_gather_channel_name_names_its_gathered_handler_endpoint_id(bool $durable): void
    {
        $handler = new class () {
            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work', endpointId: 'work.handler')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $groups = $ecotone->getGateway(GatheredGroups::class);
        $expected = "'summary' is the gather channel of the gathered handler with endpointId 'summary.handler'. Groups are listed by the handler's endpointId: pass 'summary.handler'.";
        $failures = [];
        foreach ([static fn () => $groups->listOpenGroups('summary'), static fn () => $groups->listClosedGroups('summary'), static fn () => $ecotone->runConsoleCommand('ecotone:gathering:list', ['endpointId' => 'summary'])] as $listing) {
            try {
                $listing();
            } catch (Throwable $failure) {
                $failures[] = $failure->getMessage();
            }
        }

        self::assertSame([$expected, $expected, $expected], $failures);
    }

    #[DataProvider('implementations')]
    public function test_gathered_group_listing_rows_use_the_shared_group_shape(bool $durable): void
    {
        $handler = new class () {
            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'work.handler')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $groups = $ecotone->getGateway(GatheredGroups::class);
        $previous = array_column([...$groups->listOpenGroups('summary.handler'), ...$groups->listClosedGroups('summary.handler')], 'groupId');
        $ecotone->sendCommandWithRouting('split', [10, 20], metadata: ['correlationId' => 'c0ffee00-0000-4000-8000-000000000001']);
        $ecotone->run('workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('summaries');
        $group = array_values(array_filter($groups->listOpenGroups('summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], $previous, true)))[0];
        $expected = [
            'groupId' => $group['groupId'],
            'endpointId' => 'summary.handler',
            'groupKey' => null,
            'state' => 'open',
            'expectedSize' => 2,
            'recorded' => 1,
            'missingPartNumbers' => [2],
            'latePartCount' => 0,
            'openedAt' => 1767268800000,
            'deadline' => null,
            'closedAt' => null,
            'releaseReason' => null,
            'correlationId' => 'c0ffee00-0000-4000-8000-000000000001',
        ];
        self::assertSame($expected, $group);

        $ecotone->advanceTimeBy(new Duration(seconds: 3));
        $ecotone->run('workers');
        $ecotone->run('summaries');
        $closed = array_values(array_filter($groups->listClosedGroups('summary.handler'), static fn (array $candidate): bool => $candidate['groupId'] === $group['groupId']))[0];
        self::assertSame([...$expected, 'state' => 'released', 'recorded' => 2, 'missingPartNumbers' => [], 'closedAt' => 1767268803000, 'releaseReason' => GatheredReleaseReason::ALL_PARTS_ACCOUNTED_FOR->value], $closed);
    }

    #[DataProvider('implementations')]
    public function test_each_group_opened_by_one_consumer_process_carries_the_correlation_id_of_the_message_that_opened_it(bool $durable): void
    {
        $handler = new class () {
            #[Asynchronous('splits')]
            #[CommandHandler('split', endpointId: 'split.handler', outputChannelName: 'parts')]
            #[Splitter(gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('parts', endpointId: 'parts.handler')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('splits'),
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $groups = $ecotone->getGateway(GatheredGroups::class);
        $earlier = array_column($groups->listOpenGroups('summary.handler'), 'groupId');
        $ecotone->sendCommandWithRouting('split', [10], metadata: ['correlationId' => 'c0ffee00-0000-4000-8000-00000000000a']);
        $ecotone->sendCommandWithRouting('split', [20], metadata: ['correlationId' => 'c0ffee00-0000-4000-8000-00000000000b']);

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'splits', 'finishWhenNoMessages' => true]);

        $opened = array_values(array_filter($groups->listOpenGroups('summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], $earlier, true)));
        $correlationIds = array_column($opened, 'correlationId');
        sort($correlationIds);
        self::assertSame(['c0ffee00-0000-4000-8000-00000000000a', 'c0ffee00-0000-4000-8000-00000000000b'], $correlationIds);
    }

    #[DataProvider('implementations')]
    public function test_split_opens_a_group_until_all_parts_are_accounted_for(bool $durable): void
    {
        $handler = new class () {
            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'work.handler')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $previousGroups = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler');
        $ecotone->sendCommandWithRouting('split', [10, 20]);

        $groups = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler');
        self::assertCount(count($previousGroups) + 1, $groups);
        $groups = array_values(array_filter($groups, static fn (array $group): bool => ! in_array($group['groupId'], array_column($previousGroups, 'groupId'), true)));
        self::assertSame(2, $groups[0]['expectedSize']);
        self::assertSame(0, $groups[0]['recorded']);
        self::assertSame([1, 2], $groups[0]['missingPartNumbers']);
    }

    #[DataProvider('implementations')]
    public function test_open_group_lists_accounted_and_missing_parts(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $previousGroupIds = array_column($ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler'), 'groupId');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        self::assertSame([], $handler->gathered);

        $ecotone->run('summaries', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));

        $groups = $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler');
        $groups = array_values(array_filter($groups, static fn (array $group): bool => ! in_array($group['groupId'], $previousGroupIds, true)));
        self::assertCount(1, $groups);
        self::assertSame(1, $groups[0]['recorded']);
        self::assertSame([2], $groups[0]['missingPartNumbers']);
    }

    public function test_gathered_handler_database_failure_is_not_rewritten_as_missing_gathering_tables(): void
    {
        $handler = new class () {
            public array $gathered = [];
            public bool $shouldFail = true;

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                if ($this->shouldFail) {
                    (new DbalConnectionFactory(getenv('DATABASE_DSN')))->createContext()->getDbalConnection()->executeQuery('SELECT * FROM application_missing_summary_table');
                }
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries', isAutoAcked: false)],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $previousGroupIds = array_column($ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler'), 'groupId');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->run('summaries', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        try {
            $ecotone->run('summaries', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
            self::fail();
        } catch (Throwable $failure) {
            self::assertStringContainsString('application_missing_summary_table', $failure->getMessage());
        }
        $groups = array_values(array_filter($ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], $previousGroupIds, true)));
        self::assertCount(1, $groups);
        self::assertSame(1, $groups[0]['recorded']);
        self::assertSame([2], $groups[0]['missingPartNumbers']);
        self::assertSame([], $handler->gathered);

        $handler->shouldFail = false;
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 10, 2 => 20], $handler->gathered[0]->results);
    }

    public function test_gathered_handler_runs_without_a_transaction_when_asynchronous_endpoints_run_without_one(): void
    {
        $handler = new class () {
            public DbalConnectionFactory $connectionFactory;
            public array $transactionActive = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->transactionActive[] = $this->connectionFactory->createContext()->getDbalConnection()->isTransactionActive();
            }
        };
        $handler->connectionFactory = new DbalConnectionFactory(getenv('DATABASE_DSN'));

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => $handler->connectionFactory],
            extensionObjects: [
                DbalConfiguration::createWithDefaults()->withTransactionOnAsynchronousEndpoints(false),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->run('summaries');

        self::assertSame([false], $handler->transactionActive);
    }

    public function test_failing_gathered_handler_without_a_transaction_leaves_its_group_released_without_running_it_again(): void
    {
        $handler = new class () {
            public array $gathered = [];
            public bool $shouldFail = true;

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                if ($this->shouldFail) {
                    throw new RuntimeException('Gathered handler failed');
                }
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [
                DbalConfiguration::createWithDefaults()->withTransactionOnAsynchronousEndpoints(false),
                SimpleMessageChannelBuilder::createQueueChannel('summaries', isAutoAcked: false),
            ],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $previousGroupIds = array_column($ecotone->getGateway(GatheredGroups::class)->listClosedGroups('summary.handler'), 'groupId');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->run('summaries', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        try {
            $ecotone->run('summaries', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
            self::fail();
        } catch (RuntimeException $failure) {
            self::assertSame('Gathered handler failed', $failure->getMessage());
        }
        $handler->shouldFail = false;
        $ecotone->run('summaries');

        $groups = array_values(array_filter($ecotone->getGateway(GatheredGroups::class)->listClosedGroups('summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], $previousGroupIds, true)));
        self::assertCount(1, $groups);
        self::assertSame('released', $groups[0]['state']);
        self::assertSame([], $handler->gathered);
    }

    public function test_gathering_console_commands_run_inside_the_database_transaction(): void
    {
        $handler = new class () {
            public DbalConnectionFactory $connectionFactory;
            public array $transactionActive = [];

            #[Around(precedence: Precedence::DATABASE_TRANSACTION_PRECEDENCE + 1, pointcut: ConsoleCommand::class)]
            public function record(MethodInvocation $invocation, ConsoleCommand $consoleCommand): mixed
            {
                $this->transactionActive[$consoleCommand->getName()] = $this->connectionFactory->createContext()->getDbalConnection()->isTransactionActive();

                return $invocation->proceed();
            }

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'work.handler')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
            }
        };
        $handler->connectionFactory = new DbalConnectionFactory(getenv('DATABASE_DSN'));

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => $handler->connectionFactory],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $groupId = array_column($ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler'), 'groupId')[0];

        $ecotone->runConsoleCommand('ecotone:gathering:list', ['endpointId' => 'summary.handler']);
        $ecotone->runConsoleCommand('ecotone:gathering:release', ['groupId' => $groupId]);
        $ecotone->runConsoleCommand('ecotone:gathering:discard', ['groupId' => $groupId]);
        $ecotone->runConsoleCommand('ecotone:gathering:remove-expired-groups');

        self::assertSame(['ecotone:gathering:list' => true, 'ecotone:gathering:release' => true, 'ecotone:gathering:discard' => true, 'ecotone:gathering:remove-expired-groups' => true], $handler->transactionActive);
    }

    public function test_dbal_report_channel_redelivers_the_completing_part_with_its_group_transaction(): void
    {
        $handler = new class () {
            public array $gathered = [];
            public bool $shouldFail = true;

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('transaction_summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                if ($this->shouldFail) {
                    throw new RuntimeException('Gathered handler failed');
                }
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [DbalBackedMessageChannelBuilder::create('transaction_summaries')],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $previousGroupIds = array_column($ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler'), 'groupId');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->run('transaction_summaries', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        try {
            $ecotone->run('transaction_summaries', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
            self::fail();
        } catch (RuntimeException $failure) {
            self::assertSame('Gathered handler failed', $failure->getMessage());
        }
        $groups = array_values(array_filter($ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], $previousGroupIds, true)));
        self::assertCount(1, $groups);
        self::assertSame(1, $groups[0]['recorded']);
        self::assertSame([2], $groups[0]['missingPartNumbers']);
        self::assertSame([], $handler->gathered);

        $handler->shouldFail = false;
        $ecotone->run('transaction_summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 10, 2 => 20], $handler->gathered[0]->results);
    }

    #[DataProvider('implementations')]
    public function test_gathered_handler_failure_rolls_back_the_completing_part(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];
            public bool $shouldFail = true;

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                if ($this->shouldFail) {
                    throw new RuntimeException('Gathered handler failed');
                }
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries', isAutoAcked: false)],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $previousGroupIds = array_column($ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler'), 'groupId');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->run('summaries', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        try {
            $ecotone->run('summaries', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
            self::fail();
        } catch (RuntimeException $failure) {
            self::assertSame('Gathered handler failed', $failure->getMessage());
        }
        $groups = array_values(array_filter($ecotone->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], $previousGroupIds, true)));
        self::assertCount(1, $groups);
        self::assertSame(1, $groups[0]['recorded']);
        self::assertSame([2], $groups[0]['missingPartNumbers']);
        self::assertSame([], $handler->gathered);

        $handler->shouldFail = false;
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 10, 2 => 20], $handler->gathered[0]->results);
    }

    public function test_gathering_store_and_setup_follow_the_configured_default_connection(): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler, 'reporting' => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames(['reporting']), SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        self::assertSame([], $handler->gathered);

        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 10, 2 => 20], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(2, $handler->gathered[0]->size);
        self::assertSame([10, 20], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_gathered_handler_receives_all_part_results_in_split_order(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        self::assertSame([], $handler->gathered);

        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 10, 2 => 20], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(2, $handler->gathered[0]->size);
        self::assertSame([10, 20], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_duplicate_part_is_not_counted_twice(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];
            public int $workCalls = 0;

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'work.handler')]
            public function work(int $part): int
            {
                $this->workCalls++;

                return $part;
            }

            #[Around(precedence: Precedence::DATABASE_TRANSACTION_PRECEDENCE - 1, pointcut: AsynchronousRunningEndpoint::class)]
            public function duplicateWorkerDelivery(MethodInvocation $invocation, AsynchronousRunningEndpoint $endpoint): mixed
            {
                $again = $invocation->cloneCurrentState();
                $result = $invocation->proceed();
                if ($endpoint->getEndpointId() === 'workers') {
                    $again->proceed();
                }

                return $result;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [...($durable ? [DbalConfiguration::createWithDefaults()->withDeduplication(isDeduplicatedEnabled: false)] : []), SimpleMessageChannelBuilder::createQueueChannel('summaries'), SimpleMessageChannelBuilder::createQueueChannel('workers')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $before = array_column($ecotone->getGateway(GatheredGroups::class)->listClosedGroups('summary.handler'), 'groupId');
        $ecotone->sendCommandWithRouting('split', [10, 20]);
        self::assertSame([], $handler->gathered);

        $ecotone->run('workers')->run('summaries');
        self::assertSame(4, $handler->workCalls);
        $closed = array_values(array_filter($ecotone->getGateway(GatheredGroups::class)->listClosedGroups('summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], $before, true)));
        self::assertSame(0, $closed[0]['latePartCount']);

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 10, 2 => 20], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(2, $handler->gathered[0]->size);
        self::assertSame([10, 20], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_part_returning_nothing_counts_as_done(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): void
            {
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        self::assertSame([], $handler->gathered);

        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => null, 2 => null], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(2, $handler->gathered[0]->size);
        self::assertSame([10, 20], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_splitter_endpoint_ids_can_contain_another_endpoint_id_followed_by_core(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'outer.parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('outer.parts', endpointId: 'outer.split.endpoint', outputChannelName: 'inner.parts', gatherChannelName: 'outer.summary')]
            public function outer(array $parts): array
            {
                return $parts;
            }

            #[Splitter('inner.parts', endpointId: 'outer.split.endpoint.core', outputChannelName: 'work', gatherChannelName: 'inner.summary')]
            public function inner(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('inner.summary', endpointId: 'inner.summary.handler')]
            public function summarizeInner(GatheredParts $parts): int
            {
                return array_sum($parts->results);
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('outer.summary', endpointId: 'outer.summary.handler')]
            public function summarizeOuter(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [[10, 20], [30]])->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 30, 2 => 30], $handler->gathered[0]->results);
        self::assertSame([[10, 20], [30]], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_empty_inner_split_becomes_an_accounted_outer_part(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'outer.parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('outer.parts', endpointId: 'outer.split.endpoint', outputChannelName: 'inner.parts', gatherChannelName: 'outer.summary')]
            public function outer(array $parts): array
            {
                return $parts;
            }

            #[Splitter('inner.parts', endpointId: 'inner.split.endpoint', outputChannelName: 'work', gatherChannelName: 'inner.summary')]
            public function inner(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('inner.summary', endpointId: 'inner.summary.handler')]
            public function summarizeInner(GatheredParts $parts): int
            {
                return array_sum($parts->results);
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('outer.summary', endpointId: 'outer.summary.handler')]
            public function summarizeOuter(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [[], [30]])->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 0, 2 => 30], $handler->gathered[0]->results);
        self::assertSame([[], [30]], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_inner_timeout_result_becomes_an_accounted_outer_part(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'outer.parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('outer.parts', endpointId: 'outer.split.endpoint', outputChannelName: 'inner.parts', gatherChannelName: 'outer.summary')]
            public function outer(array $parts): array
            {
                return $parts;
            }

            #[Splitter('inner.parts', endpointId: 'inner.split.endpoint', outputChannelName: 'work', gatherChannelName: 'inner.summary')]
            public function inner(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'inner.work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered(timeout: new Duration(minutes: 30))]
            #[Asynchronous('summaries')]
            #[InternalHandler('inner.summary', endpointId: 'inner.summary.handler')]
            public function summarizeInner(GatheredParts $parts): int
            {
                return array_sum($parts->results);
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('outer.summary', endpointId: 'outer.summary.handler')]
            public function summarizeOuter(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries'), SimpleMessageChannelBuilder::createQueueChannel('workers')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [[10, 20], [30]]);
        $ecotone->advanceTimeBy(new Duration(minutes: 30));
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 0, 2 => 0], $handler->gathered[0]->results);
        self::assertSame([[10, 20], [30]], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_inner_gathered_handler_failure_replays_before_completing_the_outer_group(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];
            public bool $shouldFail = true;

            #[CommandHandler('split', outputChannelName: 'outer.parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('outer.parts', endpointId: 'outer.split.endpoint', outputChannelName: 'inner.parts', gatherChannelName: 'outer.summary')]
            public function outer(array $parts): array
            {
                return $parts;
            }

            #[Splitter('inner.parts', endpointId: 'inner.split.endpoint', outputChannelName: 'work', gatherChannelName: 'inner.summary')]
            public function inner(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('inner.summary', endpointId: 'inner.summary.handler')]
            public function summarizeInner(GatheredParts $parts): int
            {
                if ($this->shouldFail) {
                    throw new RuntimeException('Inner summary needs repair');
                }

                return array_sum($parts->results);
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('outer.summary', endpointId: 'outer.summary.handler')]
            public function summarizeOuter(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries', isAutoAcked: false)],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [[10, 20], [30]]);
        try {
            $ecotone->run('summaries');
            self::fail();
        } catch (RuntimeException $failure) {
            self::assertSame('Inner summary needs repair', $failure->getMessage());
        }
        self::assertSame([], $handler->gathered);
        $handler->shouldFail = false;
        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 30, 2 => 30], $handler->gathered[0]->results);
        self::assertSame([[10, 20], [30]], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_inner_gathered_result_becomes_outer_part_result(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'outer.parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('outer.parts', endpointId: 'outer.split.endpoint', outputChannelName: 'inner.parts', gatherChannelName: 'outer.summary')]
            public function outer(array $parts): array
            {
                return $parts;
            }

            #[Splitter('inner.parts', endpointId: 'inner.split.endpoint', outputChannelName: 'work', gatherChannelName: 'inner.summary')]
            public function inner(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('inner.summary', endpointId: 'inner.summary.handler')]
            public function summarizeInner(GatheredParts $parts): int
            {
                return array_sum($parts->results);
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('outer.summary', endpointId: 'outer.summary.handler')]
            public function summarizeOuter(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [[10, 20], [30]])->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 30, 2 => 30], $handler->gathered[0]->results);
        self::assertSame([[10, 20], [30]], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_redelivered_empty_split_trigger_is_not_counted_as_a_late_part(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Around(precedence: Precedence::DATABASE_TRANSACTION_PRECEDENCE - 1, pointcut: AsynchronousRunningEndpoint::class)]
            public function duplicateWorkerDelivery(MethodInvocation $invocation, AsynchronousRunningEndpoint $endpoint): mixed
            {
                $again = $invocation->cloneCurrentState();
                $result = $invocation->proceed();
                if ($endpoint->getEndpointId() === 'summaries') {
                    $again->proceed();
                }

                return $result;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [...($durable ? [DbalConfiguration::createWithDefaults()->withDeduplication(isDeduplicatedEnabled: false)] : []), SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $before = array_column($ecotone->getGateway(GatheredGroups::class)->listClosedGroups('summary.handler'), 'groupId');
        $ecotone->sendCommandWithRouting('split', []);
        self::assertSame([], $handler->gathered);

        $ecotone->run('summaries');

        $closed = array_values(array_filter($ecotone->getGateway(GatheredGroups::class)->listClosedGroups('summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], $before, true)));
        self::assertSame(0, $closed[0]['latePartCount']);
        self::assertCount(1, $handler->gathered);
        self::assertSame([], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(0, $handler->gathered[0]->size);
        self::assertSame([], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_direct_gathered_command_names_the_supported_ways_out(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[CommandHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('summary', new GatheredParts(
            results: [],
            missingPartNumbers: [],
            size: 0,
            originalPayload: [],
            releaseReason: GatheredReleaseReason::ALL_PARTS_ACCOUNTED_FOR,
        ));
        try {
            $ecotone->run('summaries');
            self::fail();
        } catch (Throwable $failure) {
            self::assertStringContainsString('Send a message to the splitter', $failure->getMessage());
            self::assertStringContainsString('remove #[Gathered]', $failure->getMessage());
        }
    }

    #[DataProvider('implementations')]
    public function test_empty_split_trigger_does_not_inherit_the_split_messages_delivery_delay(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [], metadata: [MessageHeaders::DELIVERY_DELAY => 60_000]);
        self::assertSame([], $handler->gathered);

        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(0, $handler->gathered[0]->size);
        self::assertSame([], $handler->gathered[0]->originalPayload);
    }

    public function test_missing_gathering_tables_name_setup_and_migration_instructions(): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory('sqlite:///:memory:')],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap(false),
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        try {
            $ecotone->sendCommandWithRouting('split', []);
            self::fail();
        } catch (Throwable $failure) {
            self::assertStringContainsString("'gathering' feature", $failure->getMessage());
            self::assertStringContainsString("initialize('gathering')", $failure->getMessage());
            self::assertStringContainsString("getCreateSqlStatementsForFeatures(['gathering'])", $failure->getMessage());
            self::assertStringContainsString('Ecotone never creates a table while it handles a message', $failure->getMessage());
        }
    }

    #[DataProvider('implementations')]
    public function test_empty_split_runs_gathered_handler_with_zero_parts(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', []);
        self::assertSame([], $handler->gathered);

        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(0, $handler->gathered[0]->size);
        self::assertSame([], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_released_message_carries_application_headers_but_not_the_split_requests_routing(bool $durable): void
    {
        $handler = new class () {
            public array $worked = [];
            public array $summarized = [];

            #[CommandHandler('split', outputChannelName: 'flow')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Orchestrator('flow')]
            public function flow(): array
            {
                return ['parts', 'work'];
            }

            #[Splitter('parts', endpointId: 'split.parts', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                $this->worked[] = $part;

                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts, #[Header('importId')] string $importId): int
            {
                $this->summarized[] = $importId;

                return 100;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [], metadata: ['importId' => 'import-1'])->run('summaries');

        self::assertSame(['import-1'], $handler->summarized);
        self::assertSame([], $handler->worked);
    }

    #[DataProvider('implementations')]
    public function test_group_headers_do_not_cross_a_command_bus_hop(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[PropagateHeaders]
            #[InternalHandler('work')]
            public function work(int $part, #[Reference] CommandBus $commands): int
            {
                $commands->sendWithRouting('audit', $part);

                return $part;
            }

            #[CommandHandler('audit')]
            public function audit(int $part): void
            {
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        self::assertSame([], $handler->gathered);

        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 10, 2 => 20], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(2, $handler->gathered[0]->size);
        self::assertSame([10, 20], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_group_headers_do_not_cross_an_event_bus_hop(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[PropagateHeaders]
            #[InternalHandler('work')]
            public function work(int $part, #[Reference] EventBus $events): int
            {
                $events->publishWithRouting('audit', $part);

                return $part;
            }

            #[EventHandler('audit')]
            public function audit(int $part): void
            {
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        self::assertSame([], $handler->gathered);

        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 10, 2 => 20], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(2, $handler->gathered[0]->size);
        self::assertSame([10, 20], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_gathered_command_handler_receives_all_part_results(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[CommandHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        self::assertSame([], $handler->gathered);

        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => 10, 2 => 20], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(2, $handler->gathered[0]->size);
        self::assertSame([10, 20], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_gathered_parts_report_all_parts_accounted_for_release_reason(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        self::assertSame([], $handler->gathered);

        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame('all_parts_accounted_for', $handler->gathered[0]->releaseReason->value ?? null);
        self::assertInstanceOf(GatheredReleaseReason::class, $handler->gathered[0]->releaseReason);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(2, $handler->gathered[0]->size);
        self::assertSame([10, 20], $handler->gathered[0]->originalPayload);
    }

    #[DataProvider('implementations')]
    public function test_optional_router_with_no_match_counts_as_done_without_result(bool $durable): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Router('work', isResolutionRequired: false)]
            public function route(int $part): array
            {
                return [];
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $durable ? [$handler, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))] : [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            enabledModules: $durable ? [ModulePackageList::DBAL_PACKAGE] : [],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        self::assertSame([], $handler->gathered);

        $ecotone->run('summaries');

        self::assertCount(1, $handler->gathered);
        self::assertSame([1 => null, 2 => null], $handler->gathered[0]->results);
        self::assertSame([], $handler->gathered[0]->missingPartNumbers);
        self::assertSame(2, $handler->gathered[0]->size);
        self::assertSame([10, 20], $handler->gathered[0]->originalPayload);
    }

    public function test_gathered_handler_runs_once_when_last_two_parts_are_recorded_concurrently(): void
    {
        if ((new DbalConnectionFactory(getenv('DATABASE_DSN')))->createContext()->getDbalConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite serialises writers with a database-wide lock, so this two-connection race is proved on PostgreSQL, MySQL and MariaDB only.');
        }

        self::concurrentApplication()->run('gathering_concurrency', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $testId = bin2hex(random_bytes(16));
        self::concurrentApplication()->sendCommandWithRouting('split', [10, 20], metadata: ['testId' => $testId]);
        $this->runConcurrentConsumers(2, __FILE__, 'consumeConcurrentPart');
        self::concurrentApplication()->run('gathering_concurrency', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        self::assertJsonStringEqualsJsonString('{"results":{"1":10,"2":20},"runs":1}', self::concurrentApplication()->getGateway(DocumentStore::class)->getDocument('gathering_concurrency', $testId));
    }

    public function test_concurrent_part_reports_complete_once_after_replaying_any_exhausted_conflicts_in_a_real_database_race(): void
    {
        if ((new DbalConnectionFactory(getenv('DATABASE_DSN')))->createContext()->getDbalConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite serialises writers with a database-wide lock, so this two-connection race is proved on PostgreSQL, MySQL and MariaDB only.');
        }

        $application = self::concurrentApplication();
        $application->run('gathering_concurrency', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $deadLetters = $application->getGateway(DeadLetterGateway::class);
        $previousFailures = array_map(static fn ($failure): string => $failure->getMessageId(), $deadLetters->list(1000, 0));
        $testId = bin2hex(random_bytes(16));
        $parts = range(1, 8);
        $previousGroups = array_column($application->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler'), 'groupId');
        $application->sendCommandWithRouting('split', $parts, metadata: ['testId' => $testId]);

        $this->runConcurrentConsumers(count($parts), __FILE__, 'consumeConcurrentPart');

        $failures = array_filter($deadLetters->list(1000, 0), static fn ($failure): bool => ! in_array($failure->getMessageId(), $previousFailures, true));
        foreach ($failures as $failure) {
            $deadLetters->replay($failure->getMessageId());
        }
        $application->run('gathering_concurrency', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $groups = array_values(array_filter($application->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], $previousGroups, true)));
        self::assertSame([], $groups);
        $deliveries = array_values(array_filter($application->getGateway(DocumentStore::class)->getAllDocuments('gathering_deliveries'), static fn (string $delivery): bool => json_decode($delivery, true, flags: JSON_THROW_ON_ERROR)['testId'] === $testId));
        self::assertCount(count($parts), $deliveries);
        $result = json_decode($application->getGateway(DocumentStore::class)->getDocument('gathering_concurrency', $testId), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(array_combine($parts, $parts), $result['results']);
        self::assertSame(1, $result['runs']);
        $failures = array_values(array_filter($deadLetters->list(1000, 0), static fn ($failure): bool => ! in_array($failure->getMessageId(), $previousFailures, true)));
        self::assertSame([], $failures);
    }

    public function test_releasing_transaction_sees_a_part_committed_after_its_snapshot_was_established(): void
    {
        if ((new DbalConnectionFactory(getenv('DATABASE_DSN')))->createContext()->getDbalConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite serialises writers with a database-wide lock, so this two-connection race is proved on PostgreSQL, MySQL and MariaDB only.');
        }

        $other = self::concurrentApplication();
        $other->run('gathering_concurrency', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $testId = bin2hex(random_bytes(16));
        $other->getGateway(DocumentStore::class)->addDocument('gathering_snapshot', $testId, '{"ready":true}');
        $other->sendCommandWithRouting('split', [10, 20], metadata: ['testId' => $testId]);
        $interceptor = new class ($other, $testId) {
            public bool $interleaved = false;
            public array $messageIds = [];

            public function __construct(private FlowTestSupport $other, private string $testId)
            {
            }

            #[Around(precedence: Precedence::DATABASE_TRANSACTION_PRECEDENCE + 101, pointcut: AsynchronousRunningEndpoint::class)]
            public function recordOtherPartAfterSnapshot(MethodInvocation $invocation, Message $message, #[Reference] DocumentStore $documents): mixed
            {
                $this->messageIds[] = $message->getHeaders()->getMessageId();
                if (! $this->interleaved) {
                    $documents->getDocument('gathering_snapshot', $this->testId);
                    $this->other->run('gathering_concurrency', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)->withExecutionAmountLimit(1));
                    $this->interleaved = true;
                }

                return $invocation->proceed();
            }
        };

        $consumer = self::concurrentApplication([$interceptor]);
        $consumer->run('gathering_concurrency', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)->withExecutionAmountLimit(1));

        self::assertTrue($interceptor->interleaved);
        if (! str_starts_with(getenv('DATABASE_DSN'), 'pgsql:')) {
            self::assertCount(2, $interceptor->messageIds);
            self::assertSame($interceptor->messageIds[0], $interceptor->messageIds[1]);
        }
        self::assertJsonStringEqualsJsonString('{"results":{"1":10,"2":20},"runs":1}', self::concurrentApplication()->getGateway(DocumentStore::class)->getDocument('gathering_concurrency', $testId));
    }

    public function test_exhausted_gathering_conflicts_reach_the_dead_letter_and_replay_completes_the_group_in_a_real_database_race(): void
    {
        if ((new DbalConnectionFactory(getenv('DATABASE_DSN')))->establishConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('The stale-snapshot race requires PostgreSQL, MySQL or MariaDB.');
        }
        $other = self::concurrentApplication();
        $other->run('gathering_concurrency', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $testId = bin2hex(random_bytes(16));
        $other->getGateway(DocumentStore::class)->addDocument('gathering_snapshot', $testId, '{}');
        $other->sendCommandWithRouting('split', [10, 20, 30], metadata: ['testId' => $testId]);
        $interceptor = new class ($other, $testId) {
            public bool $compete = true;
            public array $messageIds = [];

            public function __construct(private FlowTestSupport $other, private string $testId)
            {
            }

            #[Around(precedence: Precedence::DATABASE_TRANSACTION_PRECEDENCE + 101, pointcut: AsynchronousRunningEndpoint::class)]
            public function recordCompetingPart(MethodInvocation $invocation, Message $message, #[Reference] DocumentStore $documents): mixed
            {
                $this->messageIds[] = $message->getHeaders()->getMessageId();
                if ($this->compete) {
                    $documents->getDocument('gathering_snapshot', $this->testId);
                    $this->other->run('gathering_concurrency', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)->withExecutionAmountLimit(1));
                }
                return $invocation->proceed();
            }
        };
        $connection = new DbalConnectionFactory(getenv('DATABASE_DSN'));
        $connection->establishConnection()->setTransactionIsolation(TransactionIsolationLevel::REPEATABLE_READ);
        $consumer = self::concurrentApplication(additionalServices: [$interceptor, DbalConnectionFactory::class => $connection], extensionObjects: [InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(true, 1)]);
        $consumer->run('gathering_concurrency', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false)->withExecutionAmountLimit(1));
        self::assertCount(2, $interceptor->messageIds);
        self::assertSame($interceptor->messageIds[0], $interceptor->messageIds[1]);
        $deadLetters = $consumer->getGateway(DeadLetterGateway::class);
        $failure = array_values(array_filter($deadLetters->list(1000, 0), static fn ($failure): bool => $failure->getMessageId() === $interceptor->messageIds[0]));
        self::assertCount(1, $failure);
        self::assertSame(ConcurrencyException::class, $failure[0]->getExceptionClass());
        self::assertStringContainsString('withAsynchronousEndpointsRetry(true, 5)', $failure[0]->getMessage());
        self::assertNull($consumer->getGateway(DocumentStore::class)->findDocument('gathering_concurrency', $testId));
        $interceptor->compete = false;
        $deadLetters->replay($interceptor->messageIds[0]);
        $consumer->run('gathering_concurrency');
        self::assertSame([], array_values(array_filter($deadLetters->list(1000, 0), static fn ($failure): bool => $failure->getMessageId() === $interceptor->messageIds[0])));
        self::assertJsonStringEqualsJsonString('{"results":{"1":10,"2":20,"3":30},"runs":1}', $consumer->getGateway(DocumentStore::class)->getDocument('gathering_concurrency', $testId));
    }

    #[DataProvider('conflictingGroupOperations')]
    public function test_conflicting_group_operation_retries_the_original_message_in_a_fresh_transaction(string $trigger): void
    {
        if ((new DbalConnectionFactory(getenv('DATABASE_DSN')))->createContext()->getDbalConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite serialises writers with a database-wide lock, so this two-connection race is proved on PostgreSQL, MySQL and MariaDB only.');
        }

        $channels = [SimpleMessageChannelBuilder::createQueueChannel('gathering_release'), SimpleMessageChannelBuilder::createQueueChannel('gathering_release_workers')];
        $other = self::releaseApplication([], $channels);
        $testId = bin2hex(random_bytes(16));
        $other->getGateway(DocumentStore::class)->addDocument('gathering_snapshot', $testId, '{"ready":true}');
        $previousGroups = array_column($other->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler'), 'groupId');
        $other->sendCommandWithRouting('split', [10, 20], metadata: ['testId' => $testId]);
        $groups = array_values(array_filter($other->getGateway(GatheredGroups::class)->listOpenGroups('summary.handler'), static fn (array $group): bool => ! in_array($group['groupId'], $previousGroups, true)));
        $groupId = $groups[0]['groupId'];
        if (in_array($trigger, ['manual', 'discard_release'], true)) {
            $other->getGateway(GatheredGroups::class)->requestRelease($groupId);
        } elseif (in_array($trigger, ['report', 'discard_part'], true)) {
            $other->run('gathering_release_workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)->withExecutionAmountLimit(1));
        }
        $interceptor = new class ($other, $testId, $groupId, $trigger) {
            public bool $interleaved = false;
            public array $messageIds = [];

            public function __construct(private FlowTestSupport $other, private string $testId, private string $groupId, private string $trigger)
            {
            }

            #[Around(precedence: Precedence::DATABASE_TRANSACTION_PRECEDENCE + 101, pointcut: AsynchronousRunningEndpoint::class)]
            public function recordPartAfterSnapshot(MethodInvocation $invocation, Message $message, #[Reference] DocumentStore $documents): mixed
            {
                $this->messageIds[] = $message->getHeaders()->getMessageId();
                if (! $this->interleaved) {
                    $documents->getDocument('gathering_snapshot', $this->testId);
                    if (str_starts_with($this->trigger, 'discard_')) {
                        $this->other->getGateway(GatheredGroups::class)->discard($this->groupId);
                    } else {
                        $this->other->run('gathering_release_workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)->withExecutionAmountLimit(1));
                        $this->other->run('gathering_release', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)->withExecutionAmountLimit(1));
                    }
                    $this->interleaved = true;
                }

                return $invocation->proceed();
            }
        };
        $consumer = self::releaseApplication([$interceptor], $channels);
        if ($trigger === 'timeout') {
            $consumer->advanceTimeBy(new Duration(seconds: 30));
        }
        $consumer->run('gathering_release', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)->withExecutionAmountLimit(1));

        self::assertTrue($interceptor->interleaved);
        if (! str_starts_with(getenv('DATABASE_DSN'), 'pgsql:')) {
            self::assertCount(2, $interceptor->messageIds);
            self::assertSame($interceptor->messageIds[0], $interceptor->messageIds[1]);
        }
        if (str_starts_with($trigger, 'discard_')) {
            self::assertNull($consumer->getGateway(DocumentStore::class)->findDocument('gathering_release', $testId));
            $closed = array_values(array_filter($consumer->getGateway(GatheredGroups::class)->listClosedGroups('summary.handler'), static fn (array $group): bool => $group['groupId'] === $groupId));
            self::assertSame('discarded', $closed[0]['state']);
            self::assertSame(0, $closed[0]['recorded']);

            return;
        }
        $result = json_decode($consumer->getGateway(DocumentStore::class)->getDocument('gathering_release', $testId), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($trigger === 'report' ? [1 => 10, 2 => 20] : [1 => 10], $result['results']);
        self::assertSame($trigger === 'report' ? [] : [2], $result['missing']);
        self::assertSame((match ($trigger) {
            'manual' => GatheredReleaseReason::MANUAL_RELEASE, 'timeout' => GatheredReleaseReason::TIMEOUT, default => GatheredReleaseReason::ALL_PARTS_ACCOUNTED_FOR
        })->value, $result['reason']);
    }

    public function test_gathering_conflict_on_an_endpoint_without_the_framework_transaction_reaches_the_error_channel_without_a_retry(): void
    {
        if ((new DbalConnectionFactory(getenv('DATABASE_DSN')))->createContext()->getDbalConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite serialises writers with a database-wide lock, so this two-connection race is proved on PostgreSQL, MySQL and MariaDB only.');
        }
        $channels = [SimpleMessageChannelBuilder::createQueueChannel('gathering_release'), SimpleMessageChannelBuilder::createQueueChannel('gathering_release_workers')];
        $other = self::releaseApplication([], $channels);
        $testId = bin2hex(random_bytes(16));
        $other->getGateway(DocumentStore::class)->addDocument('gathering_snapshot', $testId, '{"ready":true}');
        $other->sendCommandWithRouting('split', [10, 20], metadata: ['testId' => $testId]);
        $other->run('gathering_release_workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)->withExecutionAmountLimit(1));
        $connectionFactory = new DbalConnectionFactory(getenv('DATABASE_DSN'));
        $connectionFactory->establishConnection()->setTransactionIsolation(TransactionIsolationLevel::REPEATABLE_READ);
        $interceptor = new class ($other, $testId, $connectionFactory) {
            public bool $interleaved = false;
            public array $messageIds = [];

            public function __construct(private FlowTestSupport $other, private string $testId, private DbalConnectionFactory $connectionFactory)
            {
            }

            #[Around(precedence: Precedence::DATABASE_TRANSACTION_PRECEDENCE + 101, pointcut: AsynchronousRunningEndpoint::class)]
            public function recordPartAfterOwnSnapshot(MethodInvocation $invocation, Message $message, #[Reference] DocumentStore $documents): mixed
            {
                $this->messageIds[] = $message->getHeaders()->getMessageId();
                if ($this->interleaved) {
                    return $invocation->proceed();
                }
                $connection = $this->connectionFactory->createContext()->getDbalConnection();
                $connection->beginTransaction();
                try {
                    $documents->getDocument('gathering_snapshot', $this->testId);
                    $this->other->run('gathering_release_workers', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)->withExecutionAmountLimit(1));
                    $this->other->run('gathering_release', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)->withExecutionAmountLimit(1));
                    $this->interleaved = true;
                    $result = $invocation->proceed();
                    $connection->commit();

                    return $result;
                } catch (Throwable $failure) {
                    $connection->rollBack();
                    throw $failure;
                }
            }
        };
        $consumer = self::releaseApplication(additionalServices: [$interceptor], channels: [...$channels, DbalConfiguration::createWithDefaults()->withTransactionOnAsynchronousEndpoints(false), ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('dbal_dead_letter')], connectionFactory: $connectionFactory);
        $consumer->run('gathering_release', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false)->withExecutionAmountLimit(1));

        self::assertTrue($interceptor->interleaved);
        self::assertCount(1, $interceptor->messageIds);
        $failure = array_values(array_filter($consumer->getGateway(DeadLetterGateway::class)->list(1000, 0), static fn ($failure): bool => $failure->getMessageId() === $interceptor->messageIds[0]));
        self::assertCount(1, $failure);
        self::assertSame(ConcurrencyException::class, $failure[0]->getExceptionClass());
        self::assertStringContainsString('An endpoint running without a database transaction (DbalConfiguration::withTransactionOnAsynchronousEndpoints(false) or #[WithoutDatabaseTransaction]) is not retried by default: turn its transaction back on, or configure delayed retries with ErrorHandlerConfiguration', $failure[0]->getMessage());
        self::assertNull($consumer->getGateway(DocumentStore::class)->findDocument('gathering_release', $testId));
    }

    public static function conflictingGroupOperations(): iterable
    {
        yield 'manual' => ['manual'];
        yield 'timeout' => ['timeout'];
        yield 'report_conflict' => ['report'];
        yield 'discard_racing_a_part' => ['discard_part'];
        yield 'discard_racing_a_release' => ['discard_release'];
    }

    public static function consumeConcurrentPart(): void
    {
        $barrier = self::concurrentConsumerBarrier();
        self::concurrentApplication([$barrier])->run('gathering_concurrency', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false)->withExecutionAmountLimit(1));
    }

    private static function concurrentApplication(array $additionalServices = [], array $extensionObjects = []): FlowTestSupport
    {
        $handler = new class () {
            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[InternalHandler('work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered]
            #[Asynchronous('gathering_concurrency')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts, #[Header('testId')] string $testId, #[Reference] DocumentStore $documents): void
            {
                $previous = $documents->findDocument('gathering_concurrency', $testId);
                $runs = $previous === null ? 1 : json_decode($previous, true, flags: JSON_THROW_ON_ERROR)['runs'] + 1;
                $documents->upsertDocument('gathering_concurrency', $testId, json_encode(['results' => $parts->results, 'runs' => $runs], JSON_THROW_ON_ERROR), DocumentStore::LAST_WRITE_WINS);
            }
        };
        $deliveries = new class () {
            #[Around(precedence: Precedence::DATABASE_TRANSACTION_PRECEDENCE + 102, pointcut: AsynchronousRunningEndpoint::class)]
            public function recordDelivery(MethodInvocation $invocation, Message $message, #[Reference] DocumentStore $documents): mixed
            {
                $result = $invocation->proceed();
                $documents->addDocument('gathering_deliveries', $message->getHeaders()->getMessageId(), json_encode(['testId' => $message->getHeaders()->get('testId')], JSON_THROW_ON_ERROR));

                return $result;
            }
        };
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [...array_map(static fn (object $service): string => $service::class, $additionalServices)],
            containerOrAvailableServices: [$handler, $deliveries, DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN')), ...$additionalServices],
            extensionObjects: [DbalBackedMessageChannelBuilder::create('gathering_concurrency'), ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('dbal_dead_letter'), ...$extensionObjects],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults(),
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
    }

    private static function releaseApplication(array $additionalServices, array $channels, ?DbalConnectionFactory $connectionFactory = null): FlowTestSupport
    {
        $handler = new class () {
            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'split.parts', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('gathering_release_workers')]
            #[InternalHandler('work', endpointId: 'release.work')]
            public function work(int $part): int
            {
                return $part;
            }

            #[Gathered(timeout: new Duration(seconds: 30))]
            #[Asynchronous('gathering_release')]
            #[InternalHandler('summary', endpointId: 'summary.handler')]
            public function summarize(GatheredParts $parts, #[Header('testId')] string $testId, #[Reference] DocumentStore $documents): void
            {
                $documents->addDocument('gathering_release', $testId, json_encode(['results' => $parts->results, 'missing' => $parts->missingPartNumbers, 'reason' => $parts->releaseReason->value], JSON_THROW_ON_ERROR));
            }
        };
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [...array_map(static fn (object $service): string => $service::class, $additionalServices)],
            containerOrAvailableServices: [$handler, ...$additionalServices, DbalConnectionFactory::class => $connectionFactory ?? new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: $channels,
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults(),
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
    }
}

final class GatheringImport
{
    public function __construct(public readonly string $importId, public array $parts)
    {
    }
}

final class GatheringPartResult
{
    public function __construct(public readonly int $value)
    {
    }
}
