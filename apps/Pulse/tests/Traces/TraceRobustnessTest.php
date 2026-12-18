<?php

declare(strict_types=1);

namespace App\Tests\Traces;

use App\Tests\Support\ReleasingWebTestCase;
use App\Tests\Support\TracedServicesTrait;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Tracing\SpanContext;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class TraceRobustnessTest extends ReleasingWebTestCase
{
    use TracedServicesTrait;

    private const TRACE = '66666666666666666666666666666666';

    public function test_markup_in_span_names_attributes_events_and_failures_is_escaped(): void
    {
        $hostile = '<img src=x onerror=alert(1)>';
        $span = [
            'spanId' => 'aaaaaaaaaaaaaaa1', 'parentSpanId' => null, 'name' => $hostile, 'kind' => 'server', 'status' => 'error', 'statusDescription' => $hostile,
            'startedAt' => '2026-10-20T12:00:00.000000+00:00', 'endedAt' => '2026-10-20T12:00:00.100000+00:00',
            'attributes' => ['ecotone.endpoint.id' => $hostile, 'custom' => $hostile],
            'events' => [['name' => $hostile, 'at' => '2026-10-20T12:00:00.000000+00:00', 'attributes' => ['exception.message' => $hostile, 'exception.type' => $hostile]]],
        ];
        $client = $this->pulseWithFakeService([$span], truncated: false);

        $crawler = $this->traceView($client);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('img'));
        self::assertStringNotContainsString('<img', $client->getResponse()->getContent());
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $client->getResponse()->getContent());
        self::assertSame(1, $crawler->filter('[data-span]')->count());
    }

    public function test_a_large_trace_shows_the_first_steps_and_says_how_many_were_left_out(): void
    {
        $spans = [['spanId' => 'bbbbbbbbbbbbbbb0', 'parentSpanId' => null, 'name' => 'root', 'kind' => 'server', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => '2026-10-20T12:00:00.000000+00:00', 'endedAt' => '2026-10-20T12:00:01.000000+00:00', 'attributes' => [], 'events' => []]];
        for ($step = 1; $step <= 349; $step++) {
            $spans[] = ['spanId' => sprintf('bbbbbbbbbbbbb%03d', $step), 'parentSpanId' => 'bbbbbbbbbbbbbbb0', 'name' => 'step ' . $step, 'kind' => 'internal', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => sprintf('2026-10-20T12:00:00.%06d+00:00', $step), 'endedAt' => sprintf('2026-10-20T12:00:00.%06d+00:00', $step + 1), 'attributes' => [], 'events' => []];
        }
        $client = $this->pulseWithFakeService($spans, truncated: false);

        $crawler = $this->traceView($client);

        self::assertCount(300, $crawler->filter('[data-span]'));
        self::assertSame('Showing 300 of 350 steps: every failed step and the steps that led to it are included.', $crawler->filter('[data-rows-capped]')->text());
        self::assertSame('The other steps shown are the first of the trace. 50 steps are left out of the graph and of the step list, at every zoom.', $crawler->filter('details[data-steps-missing] [data-steps-left-out]')->text());
        self::assertStringStartsWith('300 of 350 steps', $crawler->filter('#step-list > summary [data-summary-state]')->text());
    }

    public function test_a_failed_step_beyond_the_first_steps_of_a_large_trace_is_shown_with_the_steps_that_led_to_it(): void
    {
        $at = static fn (int $step): string => sprintf('2026-10-20T12:00:00.%06d+00:00', $step);
        $spans = [['spanId' => 'bbbbbbbbbbbbbbb0', 'parentSpanId' => null, 'name' => 'root', 'kind' => 'server', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => $at(0), 'endedAt' => '2026-10-20T12:00:01.000000+00:00', 'attributes' => [], 'events' => []]];
        for ($step = 1; $step <= 347; $step++) {
            $spans[] = ['spanId' => sprintf('bbbbbbbbbbbbb%03d', $step), 'parentSpanId' => 'bbbbbbbbbbbbbbb0', 'name' => 'step ' . $step, 'kind' => 'internal', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => $at($step), 'endedAt' => $at($step + 1), 'attributes' => [], 'events' => []];
        }
        $spans[] = ['spanId' => 'bbbbbbbbbbbbb348', 'parentSpanId' => 'bbbbbbbbbbbbbbb0', 'name' => 'send command', 'kind' => 'internal', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => $at(348), 'endedAt' => $at(360), 'attributes' => [], 'events' => []];
        $spans[] = ['spanId' => 'bbbbbbbbbbbbb349', 'parentSpanId' => 'bbbbbbbbbbbbb348', 'name' => 'process Orders::place', 'kind' => 'server', 'status' => 'error', 'statusDescription' => 'boom', 'startedAt' => $at(349), 'endedAt' => $at(355), 'attributes' => [], 'events' => []];
        $client = $this->pulseWithFakeService($spans, truncated: false);

        $crawler = $this->traceView($client);

        self::assertCount(300, $crawler->filter('[data-span]'));
        self::assertSame(['step 298' => 0, 'step 297' => 1, 'send command' => 1, 'process Orders::place' => 1], array_map(
            static fn (string $name): int => $crawler->filter('[data-flame-span][data-name="' . $name . '"]')->count(),
            ['step 298' => 'step 298', 'step 297' => 'step 297', 'send command' => 'send command', 'process Orders::place' => 'process Orders::place'],
        ));
        self::assertSame($crawler->filter('[data-flame-span][data-failed]')->attr('href'), $crawler->filter('a[data-failing-step]')->attr('href'));
        self::assertStringContainsString('in the failing handler Orders::place', $crawler->filter('[data-summary="ownTime"]')->text());
        self::assertSame(['50 steps of this trace are not shown here'], $crawler->filter('#step-list [data-steps-not-shown]')->each(static fn (Crawler $gap): string => $gap->text()));
        self::assertSame('300 of 350 steps', $crawler->filter('[data-flame] [data-steps-shown]')->text());
    }

    public function test_every_other_failed_step_of_a_trace_is_linked_from_the_failure(): void
    {
        $at = static fn (int $step): string => sprintf('2026-10-20T12:00:00.%06d+00:00', $step);
        $failed = static fn (string $id, string $name, int $from): array => ['spanId' => $id, 'parentSpanId' => null, 'name' => $name, 'kind' => 'server', 'status' => 'error', 'statusDescription' => 'boom', 'startedAt' => $at($from), 'endedAt' => $at($from + 5), 'attributes' => [], 'events' => []];
        $client = $this->pulseWithFakeService([$failed('bbbbbbbbbbbbbbb0', 'process Orders::place', 0), $failed('bbbbbbbbbbbbbbb1', 'process Orders::ship', 10)], truncated: false);

        $crawler = $this->traceView($client);

        self::assertSame('2 steps of this trace failed.', $crawler->filter('[data-verdict-sentence]')->text());
        self::assertSame('Failure 1 of 2 · Orders::place in orders failed, 0 ms into the flow', $crawler->filter('[data-failure-banner] [data-described-failure]')->text());
        self::assertStringStartsWith('Failure 2 of 2 · Orders::ship in orders failed, ', $crawler->filter('[data-other-failure] h2')->text());
        $other = $crawler->filter('[data-failure-banner] [data-other-failure]');
        self::assertCount(1, $other);
        self::assertStringContainsString('Orders::ship', $other->text());
        self::assertCount(1, $crawler->filter($other->filter('a[data-other-step]')->attr('href') . '[data-span-panel]'));
        self::assertCount(0, $other->filter('[data-other-relation]'));
    }

    public function test_another_failed_step_says_why_it_failed_and_whether_it_is_the_same_message_again(): void
    {
        $at = static fn (int $step): string => sprintf('2026-10-20T12:00:00.%06d+00:00', $step);
        $failed = static fn (string $id, string $name, int $from, string $messageId): array => ['spanId' => $id, 'parentSpanId' => null, 'name' => $name, 'kind' => 'server', 'status' => 'error', 'statusDescription' => 'boom', 'startedAt' => $at($from), 'endedAt' => $at($from + 5), 'attributes' => ['id' => $messageId], 'events' => [['name' => 'exception', 'at' => $at($from + 5), 'attributes' => ['exception.type' => 'App\\CardDeclined', 'exception.message' => 'card of order ' . $messageId . ' declined']]]];
        $client = $this->pulseWithFakeService([$failed('bbbbbbbbbbbbbbb0', 'process Orders::place', 0, 'message-1'), $failed('bbbbbbbbbbbbbbb1', 'process Orders::place', 10, 'message-1'), $failed('bbbbbbbbbbbbbbb2', 'process Orders::ship', 20, 'message-2')], truncated: false);

        $crawler = $this->traceView($client);
        $others = $crawler->filter('[data-failure-banner] [data-other-failure]');

        self::assertSame('card of order message-1 declined', $others->eq(0)->filter('[data-other-exception]')->text());
        self::assertSame('Another failed attempt of the same message as the failure above.', $others->eq(0)->filter('[data-other-relation]')->text());
        self::assertSame(['orders', 'Orders::place'], $others->eq(0)->filter('[data-other-where] li')->each(static fn (Crawler $place): string => $place->text()));
        self::assertSame('App\\CardDeclined', $others->eq(0)->filter('[data-other-class]')->text());
        self::assertStringContainsString('First failure ran for', $crawler->filter('[data-summary="ownTime"]')->text());
        self::assertStringContainsString('orders, at 0 ms', $crawler->filter('[data-summary="ownTime"]')->text());
        self::assertSame('card of order message-2 declined', $others->eq(1)->filter('[data-other-exception]')->text());
        self::assertSame('A different message than the failure above: replaying that one does not run this one again.', $others->eq(1)->filter('[data-other-relation]')->text());
    }

    public function test_the_failure_that_happened_first_is_the_one_described_even_when_another_branch_is_listed_before_it(): void
    {
        $at = static fn (int $millisecond): string => sprintf('2026-10-20T12:00:00.%03d000+00:00', $millisecond);
        $step = static fn (string $id, ?string $parent, string $name, string $status, int $from, int $to): array => ['spanId' => $id, 'parentSpanId' => $parent, 'name' => $name, 'kind' => 'server', 'status' => $status, 'statusDescription' => $status === 'error' ? 'boom' : null, 'startedAt' => $at($from), 'endedAt' => $at($to), 'attributes' => [], 'events' => []];
        $client = $this->pulseWithFakeService([
            $step('bbbbbbbbbbbbbbb0', null, 'process Orders::start', 'ok', 0, 900),
            $step('bbbbbbbbbbbbbbb1', 'bbbbbbbbbbbbbbb0', 'process Orders::confirm', 'ok', 10, 800),
            $step('bbbbbbbbbbbbbbb2', 'bbbbbbbbbbbbbbb1', 'process Orders::mail', 'error', 700, 710),
            $step('bbbbbbbbbbbbbbb3', 'bbbbbbbbbbbbbbb0', 'process Orders::charge', 'error', 100, 110),
        ], truncated: false);

        $crawler = $this->traceView($client);

        self::assertStringContainsString('Orders::charge', $crawler->filter('[data-described-failure]')->text());
        self::assertStringContainsString('Orders::mail', $crawler->filter('[data-other-failure]')->text());
    }

    public function test_a_long_trace_is_told_in_seconds_with_the_exact_milliseconds_beside_it(): void
    {
        $client = $this->pulseWithFakeService([
            ['spanId' => 'bbbbbbbbbbbbbbb0', 'parentSpanId' => null, 'name' => 'send q', 'kind' => 'producer', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => '2026-10-20T12:00:00.000000+00:00', 'endedAt' => '2026-10-20T12:00:00.001000+00:00', 'attributes' => ['ecotone.channel.name' => 'q'], 'events' => []],
            ['spanId' => 'bbbbbbbbbbbbbbb1', 'parentSpanId' => 'bbbbbbbbbbbbbbb0', 'name' => 'receive q', 'kind' => 'consumer', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => '2026-10-20T12:02:22.268000+00:00', 'endedAt' => '2026-10-20T12:02:27.497600+00:00', 'attributes' => ['ecotone.channel.name' => 'q'], 'events' => []],
        ], truncated: false);

        $crawler = $this->traceView($client);

        self::assertSame('147.5 s', $crawler->filter('[data-summary="total"] b')->text());
        self::assertStringContainsString('147497.6 ms', $crawler->filter('#step-list .timeline-head')->text());
        self::assertSame('142.3 s', $crawler->filter('[data-summary="queueWait"] b')->text());
        self::assertStringContainsString('Longest queue wait', $crawler->filter('[data-summary="queueWait"]')->text());
        self::assertStringContainsString('Longest handling', $crawler->filter('[data-summary="ownTime"]')->text());
        self::assertStringStartsWith('Completed in 147.5 s', $crawler->filter('[data-verdict-sentence]')->text());
    }

    public function test_a_run_chosen_from_the_list_is_shown_with_the_steps_it_started_even_when_it_is_beyond_the_first_steps(): void
    {
        $spans = [['spanId' => 'bbbbbbbbbbbbbbb0', 'parentSpanId' => null, 'name' => 'root', 'kind' => 'server', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => '2026-10-20T12:00:00.000000+00:00', 'endedAt' => '2026-10-20T12:00:01.000000+00:00', 'attributes' => [], 'events' => []]];
        for ($step = 1; $step <= 349; $step++) {
            $spans[] = ['spanId' => sprintf('bbbbbbbbbbbbb%03d', $step), 'parentSpanId' => $step === 341 ? 'bbbbbbbbbbbbb340' : 'bbbbbbbbbbbbbbb0', 'name' => 'step ' . $step, 'kind' => 'internal', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => sprintf('2026-10-20T12:00:00.%06d+00:00', $step), 'endedAt' => sprintf('2026-10-20T12:00:00.%06d+00:00', $step + 1), 'attributes' => [], 'events' => []];
        }
        $client = $this->pulseWithFakeService($spans, truncated: false);
        $this->traceView($client);

        $crawler = $client->request('GET', '/traces/trace/' . self::TRACE . '?run=bbbbbbbbbbbbb340');

        self::assertCount(300, $crawler->filter('[data-span]'));
        $opened = $crawler->filter('[data-span-id="bbbbbbbbbbbbb340"]');
        self::assertCount(1, $opened);
        self::assertSame('#' . $opened->attr('id'), $crawler->filter('[data-flame]')->attr('data-open-step'));
        self::assertCount(1, $crawler->filter('[data-span-id="bbbbbbbbbbbbb341"]'));
        self::assertSame('Showing 300 of 350 steps: every failed step and the steps that led to it are included, and the run you chose with the steps it started.', $crawler->filter('[data-rows-capped]')->text());
        self::assertStringContainsString('Opened at the run you chose: step 340', $crawler->filter('details[data-steps-missing] [data-opened-run]')->text());
        self::assertStringContainsString('is not among the steps shown', $client->request('GET', '/traces/trace/' . self::TRACE . '?run=ffffffffffffffff')->filter('details[data-steps-missing] [data-opened-run]')->text());
    }

    public function test_a_service_that_cut_its_reply_says_so(): void
    {
        $span = ['spanId' => 'ccccccccccccccc1', 'parentSpanId' => null, 'name' => 'root', 'kind' => 'server', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => '2026-10-20T12:00:00.000000+00:00', 'endedAt' => '2026-10-20T12:00:00.100000+00:00', 'attributes' => [], 'events' => []];
        $client = $this->pulseWithFakeService([$span], truncated: true, totalSpans: 5000);

        $crawler = $this->traceView($client);

        self::assertStringContainsString('5000', $crawler->filter('[data-reply-truncated]')->text());
        self::assertSame('warning', $crawler->filter('details[data-section="trace.answers"]')->attr('data-section-status'));
        self::assertSame('orders recorded 5000 steps of this trace and sent Pulse the first 1.', $crawler->filter('[data-flame] details[data-steps-missing] [data-steps-not-sent]')->text());
        self::assertStringStartsWith('Showing 1 of 5000 steps', $crawler->filter('[data-rows-capped]')->text());
        self::assertSame('Services in this trace 1 orders', $crawler->filter('[data-summary="services"]')->text());
        self::assertStringContainsString('5000 steps recorded', $crawler->filter('[data-summary="total"]')->text());
        self::assertStringNotContainsString('sent to Pulse', $crawler->filter('[data-summary-strip]')->text());
        self::assertStringContainsString('none found in the 1 of 5000 steps Pulse received', $crawler->filter('[data-summary="failed"]')->text());
        self::assertSame('1 of 5000 steps', $crawler->filter('[data-flame] [data-steps-shown]')->text());
        self::assertStringStartsWith('1 of 5000 steps', $crawler->filter('#step-list > summary [data-summary-state]')->text());
        self::assertStringContainsString('Pulse asked 1 service and it answered · orders sent only part of its steps', $crawler->filter('details[data-section="trace.answers"] summary')->text());
    }

    public function test_a_pending_step_of_a_service_that_cut_its_reply_may_have_been_handled(): void
    {
        $send = ['spanId' => 'abababababab0001', 'parentSpanId' => null, 'name' => 'send q', 'kind' => 'producer', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => '2026-10-20T12:00:00.000000+00:00', 'endedAt' => '2026-10-20T12:00:00.010000+00:00', 'attributes' => ['ecotone.channel.name' => 'q'], 'events' => []];
        $client = $this->pulseWithFakeService([$send], truncated: true, totalSpans: 5000);

        $crawler = $this->traceView($client);

        $explainer = $crawler->filter('details[data-section="trace.answers"] [data-pending-explainer]');
        self::assertSame('1 step shows as pending, but may have been handled: orders did not send every step of this trace, so the step that consumed it may be missing. Show the pending step in the graph', $explainer->text());
        self::assertCount(1, $crawler->filter('[data-pending-explainer]'));
        self::assertCount(0, $crawler->filter('[data-pending-lead], [data-pending-actions]'));
        self::assertCount(1, $crawler->filter('[data-flame-legend] [data-legend-pending]'));
        self::assertSame('#span-0', $explainer->filter('a[data-pending-step]')->attr('href'));
    }

    public function test_pending_steps_that_are_not_among_the_steps_shown_take_one_line_without_a_consumer_hint(): void
    {
        $spans = [];
        for ($step = 0; $step <= 349; $step++) {
            $spans[] = ['spanId' => sprintf('bbbbbbbbbbbbb%03d', $step), 'parentSpanId' => null, 'name' => 'send q', 'kind' => $step === 349 ? 'producer' : 'internal', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => sprintf('2026-10-20T12:00:00.%06d+00:00', $step), 'endedAt' => sprintf('2026-10-20T12:00:00.%06d+00:00', $step + 1), 'attributes' => $step === 349 ? ['ecotone.channel.name' => 'q'] : [], 'events' => []];
        }
        $client = $this->pulseWithFakeService($spans, truncated: true, totalSpans: 5000);

        $crawler = $this->traceView($client);
        $answers = $crawler->filter('details[data-section="trace.answers"]');

        self::assertStringContainsString('1 step shows as pending but may have been handled', $answers->filter('summary')->text());
        self::assertSame('1 step shows as pending, but may have been handled: orders did not send every step of this trace, so the step that consumed it may be missing. It is not among the 300 steps shown.', $answers->filter('[data-pending-explainer]')->text());
        self::assertCount(1, $crawler->filter('[data-pending-explainer]'));
        self::assertCount(0, $crawler->filter('[data-pending-actions], [data-flame-legend] [data-legend-pending]'));
    }

    public function test_a_receiver_that_started_before_its_sender_ended_is_reported_as_clock_skew_not_as_no_wait(): void
    {
        $send = ['spanId' => 'dddddddddddddd01', 'parentSpanId' => null, 'name' => 'send q', 'kind' => 'producer', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => '2026-10-20T12:00:00.000000+00:00', 'endedAt' => '2026-10-20T12:00:01.000000+00:00', 'attributes' => ['ecotone.channel.name' => 'q'], 'events' => []];
        $receive = ['spanId' => 'dddddddddddddd02', 'parentSpanId' => 'dddddddddddddd01', 'name' => 'receive q', 'kind' => 'consumer', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => '2026-10-20T12:00:00.500000+00:00', 'endedAt' => '2026-10-20T12:00:00.600000+00:00', 'attributes' => ['ecotone.channel.name' => 'q'], 'events' => []];
        $client = $this->pulseWithFakeService([$send, $receive], truncated: false);

        $crawler = $this->traceView($client);

        $wait = $crawler->filter('[data-span]')->last()->filter('[data-column="queueWait"]');
        self::assertSame('clock skew between services (−500 ms)', $wait->text());
        self::assertCount(1, $crawler->filter('[data-clock-skew]'));
    }

    public function test_a_failed_message_of_a_service_that_stored_no_step_of_the_failed_attempt_marks_its_send_failed(): void
    {
        $send = ['spanId' => 'abababababab0001', 'parentSpanId' => null, 'name' => 'send q', 'kind' => 'producer', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => '2026-10-20T12:00:00.000000+00:00', 'endedAt' => '2026-10-20T12:00:00.010000+00:00', 'attributes' => ['ecotone.channel.name' => 'q', 'id' => 'message-1'], 'events' => []];
        $deadLetter = ['messageId' => 'message-1', 'messageName' => 'order.place', 'exceptionClass' => 'App\\PaymentFailed', 'exceptionMessage' => 'card declined', 'failedAt' => '2026-10-20T12:00:01+00:00'];
        $client = $this->pulseWithFakeService([$send], truncated: false, deadLetters: [$deadLetter]);

        $crawler = $this->traceView($client);

        $failed = $crawler->filter('[data-span][data-failed]');
        self::assertCount(1, $failed);
        self::assertSame('send q', trim($failed->filter('[data-column="name"]')->text()));
        self::assertStringContainsString('PaymentFailed: card declined', $failed->filter('[data-column="error"]')->text());
        self::assertStringStartsWith('Failed in orders at step send q', $crawler->filter('[data-verdict-sentence]')->text());
    }

    public function test_a_failure_that_passed_through_enclosing_steps_counts_once_at_the_step_that_threw(): void
    {
        $root = ['spanId' => 'acacacacacac0001', 'parentSpanId' => null, 'name' => 'command order.place', 'kind' => 'server', 'status' => 'error', 'statusDescription' => 'boom', 'startedAt' => '2026-10-20T12:00:00.000000+00:00', 'endedAt' => '2026-10-20T12:00:00.100000+00:00', 'attributes' => [], 'events' => []];
        $handler = ['spanId' => 'acacacacacac0002', 'parentSpanId' => 'acacacacacac0001', 'name' => 'process Orders::place', 'kind' => 'internal', 'status' => 'error', 'statusDescription' => 'boom', 'startedAt' => '2026-10-20T12:00:00.010000+00:00', 'endedAt' => '2026-10-20T12:00:00.090000+00:00', 'attributes' => [], 'events' => [['name' => 'exception', 'at' => '2026-10-20T12:00:00.090000+00:00', 'attributes' => ['exception.type' => 'RuntimeException', 'exception.message' => 'boom']]]];
        $client = $this->pulseWithFakeService([$root, $handler], truncated: false);

        $crawler = $this->traceView($client);

        self::assertSame('1', $crawler->filter('[data-summary="failed"] b')->text());
        self::assertSame('process Orders::place', trim($crawler->filter('[data-span][data-failed] [data-column="name"]')->text()));
        self::assertStringStartsWith('Failed in orders at handler Orders::place, 10 ms into the flow: RuntimeException.', $crawler->filter('[data-verdict-sentence]')->text());
    }

    public function test_a_span_with_a_malformed_time_is_shown_with_a_notice_and_does_not_break_the_page(): void
    {
        $root = ['spanId' => 'eeeeeeeeeeeeee01', 'parentSpanId' => null, 'name' => 'root', 'kind' => 'server', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => '2026-10-20T12:00:00.000000+00:00', 'endedAt' => '2026-10-20T12:00:00.100000+00:00', 'attributes' => [], 'events' => []];
        $malformed = [...$root, 'spanId' => 'eeeeeeeeeeeeee02', 'parentSpanId' => 'eeeeeeeeeeeeee01', 'name' => 'garbled', 'startedAt' => 'garbage'];
        $client = $this->pulseWithFakeService([$root, $malformed], truncated: false);

        $crawler = $this->traceView($client);

        self::assertResponseIsSuccessful();
        self::assertSame(2, $crawler->filter('[data-span]')->count());
        $row = $crawler->filter('[data-span]')->reduce(fn (Crawler $span) => str_contains($span->text(), 'garbled'));
        self::assertStringContainsString('time is missing or invalid', $row->filter('[data-time-invalid]')->text());
        self::assertCount(0, $row->filter('[data-bar]'));
        self::assertCount(0, $crawler->filter('[data-span]')->first()->filter('[data-time-invalid]'));
        self::assertSame('100 ms', $crawler->filter('[data-summary="total"] b')->text());
    }

    public function test_a_span_without_a_start_time_is_shown_with_a_notice_and_does_not_skew_the_trace(): void
    {
        $root = ['spanId' => 'ffffffffffffff01', 'parentSpanId' => null, 'name' => 'root', 'kind' => 'server', 'status' => 'ok', 'statusDescription' => null, 'startedAt' => '2026-10-20T12:00:00.000000+00:00', 'endedAt' => '2026-10-20T12:00:00.100000+00:00', 'attributes' => [], 'events' => []];
        $timeless = ['spanId' => 'ffffffffffffff02', 'parentSpanId' => 'ffffffffffffff01', 'name' => 'timeless', 'kind' => 'internal', 'status' => 'ok', 'statusDescription' => null, 'attributes' => [], 'events' => []];
        $client = $this->pulseWithFakeService([$root, $timeless], truncated: false);

        $crawler = $this->traceView($client);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-time-invalid]'));
        self::assertSame('100 ms', $crawler->filter('[data-summary="total"] b')->text());
    }

    public function test_traces_stored_in_the_database_are_listed_and_shown(): void
    {
        $this->configurePulseWithServices('orders', 'billing', 'shipping');
        $client = $this->pulseWebClient();
        $traceId = bin2hex(random_bytes(16));
        $orders = $this->tracedService('orders', $this->ordersHandler(), \Ecotone\Api\ExtensionObject\DistributedServiceMap::initialize());
        $orders->sendCommandWithRouting('order.persisted', ['orderId' => 1], metadata: [MessageHeaders::TRACEPARENT => (new SpanContext($traceId, 'aaaaaaaaaaaaaaaa'))->toTraceparent()]);
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $overview = $client->request('GET', '/traces');
        self::assertGreaterThanOrEqual(1, (int) $overview->filter('[data-flow-type="order.persisted"] [data-stat="runs"]')->text());
        $client->request('GET', '/traces/orders/order.persisted');
        $this->runService($orders, 'orders');
        $this->runPulseWorker($client->getKernel());
        $list = $client->request('GET', '/traces/orders/order.persisted');
        self::assertContains($traceId, $list->filter('[data-trace]')->each(fn (Crawler $trace) => $trace->attr('data-trace-id')));
        $detail = $this->traceView($client, $orders, $traceId);

        self::assertCount(2, $detail->filter('[data-span][data-service="orders"]'));
        self::assertCount(1, $detail->filter('[data-trace-status="completed"]'));
    }

    private function ordersHandler(): object
    {
        return new class () {
            #[CommandHandler('order.persisted', endpointId: 'order.persisted.handler')]
            public function persisted(array $order): void
            {
            }
        };
    }

    /**
     * @param list<array<string, mixed>> $spans
     * @param list<array<string, mixed>> $deadLetters
     */
    private function pulseWithFakeService(array $spans, bool $truncated, ?int $totalSpans = null, array $deadLetters = []): KernelBrowser
    {
        $this->configurePulseWithServices('orders', 'billing', 'shipping');
        $client = $this->pulseWebClient();
        $snapshot = json_encode(['schemaVersion' => 2, 'serviceName' => 'orders', 'overview' => [], 'tracing' => ['storage' => 'dbal', 'retention' => 604800, 'statsWindow' => 1000, 'flowTypes' => []], ...($deadLetters === [] ? [] : ['deadLetters' => ['total' => count($deadLetters), 'groups' => [], 'recent' => $deadLetters]])], JSON_THROW_ON_ERROR);
        $trace = json_encode(['queryId' => 'QUERY_ID', 'traceId' => self::TRACE, 'totalSpans' => $totalSpans ?? count($spans), 'truncated' => $truncated, 'spans' => $spans], JSON_THROW_ON_ERROR);
        $handler = new class ($snapshot, $trace) {
            public function __construct(private string $snapshot, private string $trace)
            {
            }

            #[Distributed]
            #[CommandHandler('ecotone.pulse.snapshot')]
            public function snapshot(string $request): string
            {
                return $this->snapshot;
            }

            #[Distributed]
            #[CommandHandler('ecotone.pulse.traces.trace')]
            public function trace(string $request, #[Header('ecotone_pulse_query_id')] string $queryId): string
            {
                return str_replace('QUERY_ID', $queryId, $this->trace);
            }
        };
        $this->fake = $this->serviceApplication('orders', [$handler::class], [$handler], false);
        $this->pulseHavingHeardFrom($client, ['orders' => $this->fake]);

        return $client;
    }

    private ?FlowTestSupport $fake = null;

    private function traceView(KernelBrowser $client, ?FlowTestSupport $service = null, string $traceId = self::TRACE): Crawler
    {
        $client->request('GET', '/traces/trace/' . $traceId);
        $this->runService($service ?? $this->fake, 'orders');
        $this->runPulseWorker($client->getKernel());

        return $client->request('GET', '/traces/trace/' . $traceId);
    }
}
