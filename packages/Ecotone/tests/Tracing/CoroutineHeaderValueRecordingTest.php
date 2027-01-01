<?php

declare(strict_types=1);

namespace Test\Ecotone\Tracing;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\ExtensionObject\CoroutineMessageChannelBuilder;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Api\Tracing\InMemorySpanRecorder;
use Ecotone\Api\Tracing\Span;
use Ecotone\Api\Tracing\SpanAttribute;
use Ecotone\Api\Tracing\TracingLevel;
use Ecotone\Test\CoroutineTesting;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use RuntimeException;
use stdClass;
use Swoole\Coroutine;

/**
 * licence Apache-2.0
 * @internal
 */
#[RequiresMethod(Coroutine::class, 'create')]
final class CoroutineHeaderValueRecordingTest extends TracingTestCase
{
    public function test_a_message_delayed_to_a_past_date_is_handled_and_its_trace_shows_the_date(): void
    {
        $recorded = $this->handledWith([MessageHeaders::DELIVERY_DELAY => new DateTimeImmutable('2026-12-31 15:00:00.123456+01:00')]);

        self::assertSame(['2027-01-01 12:00:00.000'], $recorded['handledAt']);
        self::assertContains('↳ received with: delay until 2026-12-31T15:00:00+01:00', $recorded['lines']);
    }

    public function test_a_message_delayed_to_a_future_date_is_handled_at_that_date_and_received_without_a_delay_left_to_wait(): void
    {
        $recorded = $this->handledWith([MessageHeaders::DELIVERY_DELAY => new DateTimeImmutable('2027-01-01 14:00:00+01:00')]);

        self::assertSame(['2027-01-01 13:00:00.000'], $recorded['handledAt']);
        self::assertContains('take from channel async', $recorded['lines']);
        self::assertSame([], array_values(preg_grep('/^↳ received with: /', $recorded['lines'])));
    }

    #[DataProvider('received_headers')]
    public function test_the_trace_shows_what_a_message_was_received_with_and_leaves_out_a_value_without_a_text(array $metadata, array $receivedWith): void
    {
        $recorded = $this->handledWith($metadata);

        self::assertCount(1, $recorded['handledAt']);
        self::assertSame($receivedWith, array_values(preg_grep('/^↳ received with: /', $recorded['lines'])));
    }

    public static function received_headers(): iterable
    {
        yield 'a delay of a negative number' => [[MessageHeaders::DELIVERY_DELAY => -500], ['↳ received with: delay -500 ms']];
        yield 'a delay of a negative fraction' => [[MessageHeaders::DELIVERY_DELAY => -0.5], ['↳ received with: delay -0.5 ms']];
        yield 'a delay of a text' => [[MessageHeaders::DELIVERY_DELAY => '0'], ['↳ received with: delay 0 ms']];
        yield 'a delay of a duration of zero' => [[MessageHeaders::DELIVERY_DELAY => Duration::zero()], ['↳ received with: delay 0 ms']];
        yield 'a delay of a negative duration' => [[MessageHeaders::DELIVERY_DELAY => Duration::milliseconds(-500)], ['↳ received with: delay -500 ms']];
        yield 'a delay of a boolean' => [[MessageHeaders::DELIVERY_DELAY => false], []];
        yield 'a priority and a time to live' => [[MessageHeaders::PRIORITY => 5, MessageHeaders::TIME_TO_LIVE => 1000], ['↳ received with: priority 5, time to live 1000 ms']];
        yield 'a time to live of a duration' => [[MessageHeaders::TIME_TO_LIVE => Duration::milliseconds(500)], ['↳ received with: time to live 500 ms']];
        yield 'a time to live of a duration with a fraction' => [[MessageHeaders::TIME_TO_LIVE => Duration::microseconds(500_500)], ['↳ received with: time to live 501 ms']];
        yield 'a time to live of a fraction' => [[MessageHeaders::TIME_TO_LIVE => 500.5], ['↳ received with: time to live 500.5 ms']];
        yield 'a time to live of a boolean' => [[MessageHeaders::PRIORITY => 5, MessageHeaders::TIME_TO_LIVE => true], ['↳ received with: priority 5']];
        yield 'a time to live of a date' => [[MessageHeaders::PRIORITY => 5, MessageHeaders::TIME_TO_LIVE => new DateTimeImmutable('2027-01-01 14:00:00+01:00')], ['↳ received with: priority 5, time to live 2027-01-01T14:00:00+01:00']];
        yield 'a time to live of an array' => [[MessageHeaders::PRIORITY => 5, MessageHeaders::TIME_TO_LIVE => [1000]], ['↳ received with: priority 5']];
        yield 'a time to live of an object' => [[MessageHeaders::PRIORITY => 5, MessageHeaders::TIME_TO_LIVE => new stdClass()], ['↳ received with: priority 5']];
        yield 'a time to live of an enum' => [[MessageHeaders::PRIORITY => 5, MessageHeaders::TIME_TO_LIVE => TracingLevel::Framework], ['↳ received with: priority 5']];
        yield 'a time to live of an object whose text fails' => [[MessageHeaders::PRIORITY => 5, MessageHeaders::TIME_TO_LIVE => self::objectWhoseTextFails()], ['↳ received with: priority 5']];
        yield 'a priority of an array' => [[MessageHeaders::PRIORITY => [5], MessageHeaders::TIME_TO_LIVE => 1000], ['↳ received with: time to live 1000 ms']];
        yield 'a priority of a boolean' => [[MessageHeaders::PRIORITY => true], []];
    }

    #[DataProvider('values_without_a_text')]
    public function test_a_message_whose_sender_headers_have_no_text_is_recorded_without_its_sender(mixed $value): void
    {
        $recorded = $this->handledWith([
            DistributedBusHeader::DISTRIBUTED_PAYLOAD_TYPE => $value,
            DistributedBusHeader::DISTRIBUTED_ROUTING_KEY => $value,
            DistributedBusHeader::DISTRIBUTED_SOURCE_SERVICE_NAME => $value,
        ]);

        self::assertCount(1, $recorded['handledAt']);
        self::assertContains('take from channel async', $recorded['lines']);
        self::assertSame([], $recorded['senders']);
    }

    #[DataProvider('values_without_a_text')]
    public function test_a_message_whose_source_service_has_no_text_is_recorded_as_sent_by_another_application(mixed $value): void
    {
        $recorded = $this->handledWith([
            DistributedBusHeader::DISTRIBUTED_PAYLOAD_TYPE => 'command',
            DistributedBusHeader::DISTRIBUTED_ROUTING_KEY => 'order.place',
            DistributedBusHeader::DISTRIBUTED_SOURCE_SERVICE_NAME => $value,
        ]);

        self::assertCount(1, $recorded['handledAt']);
        self::assertSame(['another application, the command order.place'], $recorded['senders']);
    }

    #[DataProvider('values_without_a_text')]
    public function test_the_trace_shows_no_retry_when_its_number_has_no_text(mixed $retryNumber): void
    {
        $recorded = $this->handledWith(['ecotone_retry_number' => $retryNumber]);

        self::assertCount(1, $recorded['handledAt']);
        self::assertContains('take from channel async', $recorded['lines']);
        self::assertSame([], preg_grep('/^↳ retry:/', $recorded['lines']));
    }

    public static function values_without_a_text(): iterable
    {
        yield 'an array' => [['a']];
        yield 'an object' => [new stdClass()];
        yield 'an enum' => [TracingLevel::Framework];
        yield 'an object whose text fails' => [self::objectWhoseTextFails()];
        yield 'true' => [true];
        yield 'false' => [false];
    }

    private function handledWith(array $metadata): array
    {
        $handler = new class () {
            public array $handledAt = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload, #[Reference] EcotoneClockInterface $clock): void
            {
                $this->handledAt[] = $clock->now()->format('Y-m-d H:i:s.v');
            }
        };
        $recorder = new InMemorySpanRecorder();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [],
            [$handler, ...self::recordingSpansInto($recorder)],
            extensionObjects: [CoroutineMessageChannelBuilder::create('async'), self::tracingConfiguration()->withLevel(TracingLevel::Framework)],
            licenceKey: LicenceTesting::VALID_LICENCE,
            initialTime: new DateTimeImmutable('2027-01-01 12:00:00+00:00'),
        );
        $ecotone->whenWaiting(static function (DateTimeImmutable $now) use ($ecotone): void {
            $ecotone->changeTimeTo($now);
        });

        $warnings = [];
        set_error_handler(static function (int $level, string $warning) use (&$warnings): bool {
            $warnings[] = $warning;

            return true;
        }, E_WARNING);

        try {
            CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload', metadata: $metadata));
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $warnings);

        return [
            'handledAt' => $handler->handledAt,
            'lines' => array_map(trim(...), $ecotone->popExecutionRecording()->linesWithEveryHint),
            'senders' => array_values(array_filter(array_map(static fn (Span $span): ?string => $span->attributes[SpanAttribute::EXECUTION_SENT_FROM_ANOTHER_APPLICATION] ?? null, $recorder->recordedSpans()))),
        ];
    }

    private static function objectWhoseTextFails(): object
    {
        return new class () {
            public function __toString(): string
            {
                throw new RuntimeException('no text');
            }
        };
    }
}
