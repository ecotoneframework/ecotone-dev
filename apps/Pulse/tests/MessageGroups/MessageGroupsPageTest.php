<?php

declare(strict_types=1);

namespace App\Tests\MessageGroups;

use App\Tests\Support\PulseServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\Collected;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Gathered;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Splitter;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\GatheredGroups;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\CollectedMessages;
use Ecotone\Api\Messaging\GatheredParts;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Api\Scheduling\Duration;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * licence Apache-2.0
 * @internal
 */
final class MessageGroupsPageTest extends ReleasingWebTestCase
{
    use PulseServicesTrait;

    private const ENTERPRISE_LICENCE = 'eyJzaWduYXR1cmUiOiJxRmtrSDdCQkxzdUlTRzExZmVXeHVKVTY3bGZScmFSTFBpb0VUaGdoZTAyYWRjajlVRkNWWXhvaGl4YXhoaEFlNzU5aExOT0R5NXo1T2N2eFppUGQyemRRblYrb1dNZjFwM2lqbFN4cUg1MDhVV1wvOG90TllkM28wMVRZRmdMSjU4RXJzYThLcUJib0Z1MmhaZW9lczQ3elM2VHR5TzFGV2pOeWxlbG1aRWNLUHFydFhzOTNcL1YxY0wwWVg4UFBOZDl6bVRPOWxyc3UzM3F1anBXVlB4eVRMTW4yK3lPc3Jxa2pJZDArSU1LSWl0dG1IZGlBcml6NnZIXC93RnFKTU5Od2JKWnFsUXRNa3pQc3pvRlFseVgyZnNPTG5CTWNCajA5S0VnNjhVcG14OVwvUnBHZXBNV2UzcThYeFZMa3laOEtXdndEN2JBZDZPSXVoejlxRThyamVQVVVsbUxybm0wd3ZFYjV6UVZEbU5OY21uZnNkMEYyazJhSldySzc5VXlEWVY3UFNvVkZiM0diV0VNN2p1STVFV2w5cTVaWXJiOGxFcmxTTmNpYmQwbCttMWkzUWk1TnZhU1RscHBTV1BGS0g4c2x5dDhKRzV4YXZqQlJFU3BJWGVDNE9VREdoZDRJNEhaaEpDXC9Wcm9Nb0FRNzBMaXRrUHcxWkdWQ1dqTURucHdNdWRyWThpMVQwak5MRytXYlpYckpvRHZxd0x4SENKdU9EWnhuYVNISkVVSVFndGViUXZPRURIKzBjN0o0VVJMWkV2NnU2d2tcL1F6TzlPVnVVS1BubDkzK1dVam8xVDZqOEJ0MEtSeHhsMmtBY2pQcE9wWTg5Q25BQlBtckF4THJhYkxXeThpZmxVQ0cwUjNmZzB4UnpiMjlMSENvUW95b2NmRStzYjhFYz0iLCJkYXRhIjp7ImVtYWlsIjoiam9obnlAd3AucGwiLCJleHBpcmVBdCI6IjIwMzItMTAtMTEgMDA6MDA6MDAiLCJpc0VudGVycHJpc2VQbHVzIjpmYWxzZX19';

    private FlowTestSupport $orders;
    private object $handler;

    public function test_page_lists_collected_batches_by_endpoint_and_key_without_an_unknown_size(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('collect', ['tenant' => 'one']);
        $this->orders->run('summaries');
        $batchId = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.collect')[0]['groupId'];
        $crawler = $this->observe($client);

        self::assertResponseIsSuccessful();
        $row = $crawler->filter('[data-message-group="' . $batchId . '"]');
        self::assertCount(1, $row);
        self::assertSame('dashboard.collect', $row->filter('[data-group-endpoint]')->text());
        self::assertSame('one', $row->filter('[data-group-key]')->text());
        self::assertSame('No expected size', $row->filter('[data-group-expected-size]')->text());
        self::assertSame('1', $row->filter('[data-group-recorded]')->text());
        self::assertSame('2026-10-20 12:00:00 UTC', $row->filter('[data-group-opened]')->text());
        self::assertCount(1, $row->filter('[data-release-group]'));
        self::assertCount(1, $row->filter('[data-discard-group]'));
    }

    public function test_collected_batch_release_control_waits_for_handler_consumption(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('collect', ['tenant' => 'one']);
        $this->orders->run('summaries');
        $batchId = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.collect')[0]['groupId'];
        $crawler = $this->observe($client);
        $this->release(client: $client, page: $crawler, groupId: $batchId);
        self::assertSame([], $this->handler->batches);
        $this->runService($this->orders, 'orders');
        self::assertSame([], $this->handler->batches);
        $this->orders->run('summaries');
        self::assertCount(1, $this->handler->batches);
        self::assertSame([['tenant' => 'one']], array_column($this->handler->batches[0]->messages, 'payload'));
    }

    public function test_collected_batch_discard_control_does_not_invoke_the_handler(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('collect', ['tenant' => 'one']);
        $this->orders->run('summaries');
        $batchId = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.collect')[0]['groupId'];
        $crawler = $this->observe($client);
        $this->discard($client, $crawler, $batchId);
        $this->runService($this->orders, 'orders');
        $this->orders->advanceTimeBy(new Duration(seconds: 10));
        $this->orders->run('summaries');
        self::assertSame([], $this->handler->batches);
        self::assertSame([], $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.collect'));
    }

    public function test_page_waits_for_the_first_snapshot_before_reporting_groups(): void
    {
        $client = $this->pulseWithMessageGroups();

        $crawler = $client->request('GET', '/services/orders/message-groups');

        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('Message groups · orders', $crawler->filter('title')->text());
        self::assertStringEndsWith('· Message groups', $crawler->filter('h1')->text());
        self::assertStringContainsString('Waiting for the first answer of orders', $crawler->text());
        self::assertStringNotContainsString('No gathered groups or collected batches reported.', $crawler->text());
    }

    public function test_page_distinguishes_a_service_that_does_not_report_message_groups(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders = $this->realService('orders');

        $crawler = $this->observe($client);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('orders does not report message groups.', $crawler->text());
        self::assertStringNotContainsString('No gathered groups or collected batches reported.', $crawler->text());
    }

    public function test_a_group_is_found_by_the_correlation_id_of_the_message_that_opened_it(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10, 20], metadata: ['correlationId' => '7d4e5a50-2b1f-4a0e-9f63-0c1d2e3f4a5b']);
        $this->orders->sendCommandWithRouting('split', [30, 40], metadata: ['correlationId' => '0a9b8c7d-6e5f-4a3b-8c2d-1e0f9a8b7c6d']);
        $wanted = array_values(array_filter($this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary'), static fn (array $group): bool => $group['correlationId'] === '7d4e5a50-2b1f-4a0e-9f63-0c1d2e3f4a5b'))[0]['groupId'];
        $this->observe($client);

        $crawler = $client->request('GET', '/services/orders/message-groups?find=7d4e5a50-2b1f-4a0e-9f63-0c1d2e3f4a5b');

        self::assertSame([$wanted], $crawler->filter('[data-message-group]')->each(static fn (Crawler $row): string => (string) $row->attr('data-message-group')));
        self::assertSame('7d4e5a50-2b1f-4a0e-9f63-0c1d2e3f4a5b', $crawler->filter('[data-message-group] [data-group-correlation-id]')->text());
        self::assertSame('7d4e5a50-2b1f-4a0e-9f63-0c1d2e3f4a5b', $crawler->filter('form[data-group-find] input[name="find"]')->attr('value'));
    }

    public function test_a_group_is_found_by_part_of_its_group_id(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10, 20]);
        $this->orders->sendCommandWithRouting('split', [30, 40]);
        $groupId = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary')[0]['groupId'];
        $this->observe($client);

        $crawler = $client->request('GET', '/services/orders/message-groups?find=' . strtoupper(substr($groupId, 0, 16)));

        self::assertSame([$groupId], $crawler->filter('[data-message-group]')->each(static fn (Crawler $row): string => (string) $row->attr('data-message-group')));
    }

    public function test_a_lookup_that_matches_no_group_says_what_it_searched(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10, 20]);
        $this->observe($client);

        $crawler = $client->request('GET', '/services/orders/message-groups?find=no-such-correlation-id');

        self::assertCount(0, $crawler->filter('[data-message-group]'));
        self::assertStringContainsString('No message group of orders matches "no-such-correlation-id"', $crawler->filter('[data-group-find-none]')->text());
        self::assertStringContainsString('correlation id', $crawler->filter('[data-group-find-none]')->text());
        self::assertSame('/services/orders/message-groups', $crawler->filter('[data-group-find-none] a')->attr('href'));
    }

    public function test_a_lookup_counts_only_the_groups_it_matches_and_never_claims_that_nothing_waits(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10, 20]);
        $this->orders->sendCommandWithRouting('split', [30, 40]);
        [$open, $closed] = array_column($this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary'), 'groupId');
        $this->orders->getGateway(GatheredGroups::class)->discard($closed);
        $this->observe($client);

        $closedOnly = $client->request('GET', '/services/orders/message-groups?find=' . $closed);
        $openOnly = $client->request('GET', '/services/orders/message-groups?find=' . $open);

        self::assertSame('1 matching group: 0 open · 1 closed', $closedOnly->filter('[data-verdict-sentence]')->text());
        self::assertSame('1 matching group: 1 open · 0 closed', $openOnly->filter('[data-verdict-sentence]')->text());
    }

    public function test_page_shows_open_group_progress_and_operations(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10, 20]);
        $groupId = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary')[0]['groupId'];

        $crawler = $this->observe($client);

        self::assertResponseIsSuccessful();
        $row = $crawler->filter('[data-message-group="' . $groupId . '"]');
        self::assertCount(1, $row);
        self::assertSame('dashboard.summary', $row->filter('[data-group-endpoint]')->text());
        self::assertSame('2', $row->filter('[data-group-expected-size]')->text());
        self::assertSame('open', $row->filter('[data-group-state]')->text());
        self::assertSame('1, 2', $row->filter('[data-missing-parts]')->text());
        self::assertCount(1, $row->filter('button[data-release-group]'));
        self::assertCount(1, $row->filter('button[data-discard-group]'));
        self::assertSame('page', $crawler->filter('[data-service-tab="message-groups"]')->attr('aria-current'));
        self::assertSame('1 open group waits for its parts or its release · 0 closed', $crawler->filter('[data-verdict-sentence]')->text());
        self::assertSame($groupId, $row->filter('details [data-group-id]')->text());
        self::assertStringContainsString(substr($groupId, 0, 12) . '…', $row->filter('details summary')->text());
        self::assertStringContainsString('A message group holds related messages', $crawler->filter('p.lead')->text());
        self::assertStringContainsString('Discard closes the group without running its handler', $crawler->filter('[data-message-group-actions-note]')->text());
    }

    public function test_group_opened_between_two_seconds_shows_the_second_it_opened_in(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->advanceTimeBy(Duration::milliseconds(752));
        $this->orders->sendCommandWithRouting('split', [10, 20]);
        $groupId = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary')[0]['groupId'];

        $crawler = $this->observe($client);

        self::assertResponseIsSuccessful();
        self::assertSame('2026-10-20 12:00:00 UTC', $crawler->filter('[data-message-group="' . $groupId . '"] [data-group-opened]')->text());
    }

    public function test_a_requested_release_stays_marked_after_discarding_another_group(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10, 20]);
        $this->orders->sendCommandWithRouting('split', [30, 40]);
        [$released, $discarded] = array_column($this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary'), 'groupId');
        $crawler = $this->observe($client);

        $this->release(client: $client, page: $crawler, groupId: $released);
        $this->discard($client, $client->followRedirect(), $discarded);
        $crawler = $client->followRedirect();

        self::assertStringContainsString('Discard requested', $crawler->filter('[data-message-group-notice]')->text());
        self::assertSame('release requested, waiting for its consumer', $crawler->filter('[data-message-group="' . $released . '"] [data-release-requested]')->text());
        self::assertCount(0, $crawler->filter('[data-message-group="' . $released . '"] button[data-release-group]'));
    }

    public function test_release_control_requests_release_before_handler_consumption(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10, 20]);
        $groupId = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary')[0]['groupId'];
        $crawler = $this->observe($client);

        $this->release(client: $client, page: $crawler, groupId: $groupId);
        self::assertResponseRedirects();
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Release requested', $crawler->filter('[data-message-group-notice]')->text());
        self::assertStringContainsString('with only the parts that have arrived by then', $crawler->filter('[data-message-group-notice]')->text());
        $requested = $crawler->filter('[data-message-group="' . $groupId . '"]');
        self::assertSame('release requested, waiting for its consumer', $requested->filter('[data-release-requested]')->text());
        self::assertCount(0, $requested->filter('button[data-release-group]'));
        self::assertSame([], $this->handler->gathered);
        $this->runService($this->orders, 'orders');
        $this->runPulseWorker($client->getKernel());
        self::assertSame([], $this->handler->gathered);
        $this->orders->run('summaries');
        self::assertCount(1, $this->handler->gathered);
        self::assertSame([1, 2], $this->handler->gathered[0]->missingPartNumbers);
        $this->orders->run('workers');
        $this->orders->run('summaries');
        $crawler = $this->observe($client);
        $row = $crawler->filter('[data-message-group="' . $groupId . '"]');

        self::assertSame('released', $row->filter('[data-group-state]')->text());
        self::assertSame('2', $row->filter('[data-late-parts]')->text());
        self::assertCount(0, $row->filter('button'));
        self::assertSame('No group is open, so nothing waits · 1 closed', $crawler->filter('[data-verdict-sentence]')->text());
        self::assertCount(0, $crawler->filter('[data-message-group-actions-note]'));
    }

    public function test_a_group_with_every_part_shows_no_empty_missing_late_or_deadline_facts(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10, 20]);
        $groupId = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary')[0]['groupId'];
        $this->orders->run('workers');
        $this->orders->run('summaries');

        $row = $this->observe($client)->filter('[data-message-group="' . $groupId . '"]');

        self::assertSame('every part arrived', $row->filter('[data-group-release-reason]')->text());
        self::assertSame('2 of 2 recorded', $row->filter('[data-group-parts]')->text());
        self::assertCount(0, $row->filter('[data-missing-parts], [data-late-parts], [data-group-deadline]'));
    }

    public function test_discard_control_closes_group_without_running_handler(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10, 20]);
        $groupId = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary')[0]['groupId'];
        $crawler = $this->observe($client);

        $this->discard($client, $crawler, $groupId);
        self::assertResponseRedirects();
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Discard requested', $crawler->filter('[data-message-group-notice]')->text());
        self::assertCount(1, $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary'));
        $this->runService($this->orders, 'orders');
        $this->runPulseWorker($client->getKernel());
        $this->orders->run('workers');
        $this->orders->run('summaries');
        $crawler = $this->observe($client);
        $row = $crawler->filter('[data-message-group="' . $groupId . '"]');

        self::assertSame([], $this->handler->gathered);
        self::assertSame('discarded', $row->filter('[data-group-state]')->text());
        self::assertSame('2', $row->filter('[data-late-parts]')->text());
        self::assertCount(0, $row->filter('button'));
    }

    public function test_discard_asks_for_confirmation_saying_the_handler_will_not_run_before_closing_the_group(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10, 20], metadata: ['correlationId' => 'c0ffee00-0000-4000-8000-000000000007']);
        $groupId = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary')[0]['groupId'];
        $crawler = $this->observe($client);

        $confirmation = $client->submit($crawler->filter('[data-message-group="' . $groupId . '"]')->selectButton('Discard')->form());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('its handler does not run', $confirmation->filter('[data-confirm-discard]')->text());
        self::assertStringNotContainsString($groupId, $confirmation->filter('[data-confirm-discard]')->text());
        self::assertSame('dashboard.summary', $confirmation->filter('[data-confirm-discard] [data-group-endpoint]')->text());
        self::assertSame('c0ffee00-0000-4000-8000-000000000007', $confirmation->filter('[data-confirm-discard] [data-group-correlation-id]')->text());
        self::assertSame('2026-10-20 12:00:00 UTC', $confirmation->filter('[data-confirm-discard] [data-group-opened]')->text());
        self::assertCount(1, $confirmation->filter('a[data-cancel-discard]'));
        self::assertCount(1, $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary'));
        $client->submit($confirmation->filter('[data-confirm-discard]')->selectButton('Discard the group')->form());
        self::assertResponseRedirects();
        self::assertStringContainsString('Discard requested', $client->followRedirect()->filter('[data-message-group-notice]')->text());
    }

    public function test_request_release_asks_for_confirmation_naming_the_group_by_its_handler_before_running_it(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10, 20], metadata: ['correlationId' => 'c0ffee00-0000-4000-8000-000000000008']);
        $groupId = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.summary')[0]['groupId'];
        $crawler = $this->observe($client);

        $confirmation = $client->submit($crawler->filter('[data-message-group="' . $groupId . '"]')->selectButton('Request release')->form());

        self::assertResponseIsSuccessful();
        $form = $confirmation->filter('[data-confirm-release]');
        self::assertStringContainsString('its handler runs with only the parts that have arrived by then', $form->text());
        self::assertStringNotContainsString($groupId, $form->text());
        self::assertSame('dashboard.summary', $form->filter('[data-group-endpoint]')->text());
        self::assertSame('c0ffee00-0000-4000-8000-000000000008', $form->filter('[data-group-correlation-id]')->text());
        self::assertSame('2026-10-20 12:00:00 UTC', $form->filter('[data-group-opened]')->text());
        self::assertCount(1, $confirmation->filter('a[data-cancel-release]'));
        self::assertSame([], $this->handler->gathered);
        $client->submit($form->selectButton('Release the group')->form());
        self::assertResponseRedirects();
        self::assertStringContainsString('Release requested', $client->followRedirect()->filter('[data-message-group-notice]')->text());
    }

    public function test_a_confirmation_names_a_collected_batch_by_its_key(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('collect', ['tenant' => 'one']);
        $this->orders->run('summaries');
        $batch = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.collect')[0];
        $crawler = $this->observe($client);

        $confirmation = $client->submit($crawler->filter('[data-message-group="' . $batch['groupId'] . '"]')->selectButton('Discard')->form());

        self::assertSame('dashboard.collect', $confirmation->filter('[data-confirm-discard] [data-group-endpoint]')->text());
        self::assertSame((string) $batch['groupKey'], $confirmation->filter('[data-confirm-discard] [data-group-key]')->text());
    }

    public function test_a_confirmation_for_a_group_pulse_does_not_list_is_not_found_saying_where_to_look(): void
    {
        $this->configurePulseWithServices('orders');
        $client = static::createClient(['debug' => false]);
        $this->setUpPulseDatabase($client->getKernel());

        $page = $client->request('GET', '/services/orders/message-groups/unknown-group/release');

        self::assertResponseStatusCodeSame(404);
        self::assertSame('orders lists no message group with this id in its last answer: it may have been cleaned up since the page was opened. Open the Message groups of orders to see the groups it lists now.', $page->filter('[data-error-message]')->text());
    }

    public static function actions(): iterable
    {
        yield 'release' => ['Request release'];
        yield 'discard' => ['Discard'];
    }

    #[DataProvider('actions')]
    public function test_page_displays_service_refusal_for_a_cleaned_up_group(string $button): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10]);
        $groups = $this->orders->getGateway(GatheredGroups::class);
        $groupId = $groups->listOpenGroups('dashboard.summary')[0]['groupId'];
        $crawler = $this->observe($client);
        $groups->discard($groupId);
        $this->orders->advanceTimeBy(new Duration(days: 7));
        $groups->removeExpiredGroups();

        if ($button === 'Discard') {
            $this->discard($client, $crawler, $groupId);
        } else {
            $this->release(client: $client, page: $crawler, groupId: $groupId);
        }
        self::assertResponseRedirects();
        $this->runService($this->orders, 'orders');
        $this->runPulseWorker($client->getKernel());
        $crawler = $client->followRedirect();

        self::assertCount(1, $crawler->filter('[data-message-group-error]'));
        self::assertStringContainsString('GatheringConfiguration::withRetention(...)', $crawler->filter('[data-message-group-error]')->text());
        self::assertSame([], $this->handler->gathered);
    }

    public function test_service_with_only_collected_handlers_shows_the_shared_empty_state(): void
    {
        $client = $this->pulseWithMessageGroups(gathers: false);
        $client->catchExceptions(false);
        $crawler = $this->observe($client);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-no-message-groups]'));
        self::assertSame('orders has no gathered group or collected batch right now. A group opens when a #[Splitter] with a gatherChannelName splits a message, when a collected handler starts a batch, or when an asynchronous projection rebuild or backfill runs; closed groups stay listed until the retention cleanup removes them.', $crawler->filter('[data-no-message-groups]')->text());
        self::assertCount(1, $crawler->filter('section[aria-label="Gathered groups and collected batches"]'));
    }

    public function test_page_lists_gathered_groups_and_collected_batches_in_one_table(): void
    {
        $client = $this->pulseWithMessageGroups();
        $this->orders->sendCommandWithRouting('split', [10, 20]);
        $this->orders->sendCommandWithRouting('collect', ['tenant' => 'one']);
        $this->orders->run('summaries');
        $groups = $this->orders->getGateway(GatheredGroups::class);
        $groupId = $groups->listOpenGroups('dashboard.summary')[0]['groupId'];
        $batchId = $groups->listOpenGroups('dashboard.collect')[0]['groupId'];
        $crawler = $this->observe($client);

        $table = $crawler->filter('table');
        self::assertCount(1, $table);
        self::assertCount(1, $table->filter('[data-message-group="' . $groupId . '"]'));
        self::assertCount(1, $table->filter('[data-message-group="' . $batchId . '"]'));
    }

    public function test_closed_collected_batch_displays_its_release_reason(): void
    {
        $client = $this->pulseWithMessageGroups();
        $client->catchExceptions(false);
        $this->orders->sendCommandWithRouting('collect', ['tenant' => 'one']);
        $this->orders->run('summaries');
        $batchId = $this->orders->getGateway(GatheredGroups::class)->listOpenGroups('dashboard.collect')[0]['groupId'];
        $this->orders->getGateway(GatheredGroups::class)->requestRelease($batchId);
        $this->orders->run('summaries');
        $crawler = $this->observe($client);
        self::assertSame('released by hand', $crawler->filter('[data-message-group="' . $batchId . '"] [data-group-release-reason]')->text());
    }

    private function pulseWithMessageGroups(bool $gathers = true): KernelBrowser
    {
        $this->configurePulseWithServices('orders');
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());
        $this->pinnedWaitClock();
        $this->handler = $handler = new class () {
            public array $gathered = [];
            public array $batches = [];

            #[Collected(maxWait: new Duration(seconds: 10), groupBy: 'payload["tenant"]')]
            #[Asynchronous('summaries')]
            #[CommandHandler('collect', endpointId: 'dashboard.collect')]
            public function collect(CollectedMessages $batch): void
            {
                $this->batches[] = $batch;
            }

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'dashboard.split', outputChannelName: 'work', gatherChannelName: 'summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'dashboard.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('summary', endpointId: 'dashboard.summary')]
            public function summary(GatheredParts $parts): void
            {
                $this->gathered[] = $parts;
            }
        };
        if (! $gathers) {
            $this->handler = $handler = new class () {
                #[Collected(maxWait: new Duration(seconds: 10))]
                #[Asynchronous('summaries')]
                #[CommandHandler('collect', endpointId: 'dashboard.collect.only')]
                public function collect(CollectedMessages $batch): void
                {
                }
            };
        }
        $this->orders = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => new DbalConnectionFactory($_SERVER['PULSE_TRANSPORT_DSN'])],
            extensionObjects: [
                DbalBackedMessageChannelBuilder::create($this->serviceChannels['orders'])->withReceiveTimeout(1),
                DbalBackedMessageChannelBuilder::create($this->pulseChannel),
                SimpleMessageChannelBuilder::createQueueChannel('workers'),
                SimpleMessageChannelBuilder::createQueueChannel('summaries'),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ecotone_pulse', channelName: $this->pulseChannel),
                ServiceConfiguration::createWithDefaults()->withServiceName('orders'),
                PulseConfiguration::createWithDefaults('ecotone_pulse'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: self::ENTERPRISE_LICENCE,
            initialTime: new DateTimeImmutable('2026-10-20 12:00:00 UTC'),
        );

        return $client;
    }

    private function observe(KernelBrowser $client): Crawler
    {
        $client->request('POST', '/refresh');
        $this->runService($this->orders, 'orders');
        $this->runPulseWorker($client->getKernel());

        return $client->request('GET', '/services/orders/message-groups');
    }

    private function release(KernelBrowser $client, Crawler $page, string $groupId): void
    {
        $confirmation = $client->submit($page->filter('[data-message-group="' . $groupId . '"]')->selectButton('Request release')->form());
        $client->submit($confirmation->filter('[data-confirm-release]')->selectButton('Release the group')->form());
    }

    private function discard(KernelBrowser $client, Crawler $page, string $groupId): void
    {
        $confirmation = $client->submit($page->filter('[data-message-group="' . $groupId . '"]')->selectButton('Discard')->form());
        $client->submit($confirmation->filter('[data-confirm-discard]')->selectButton('Discard the group')->form());
    }
}
