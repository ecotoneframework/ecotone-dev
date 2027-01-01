<?php

declare(strict_types=1);

namespace Test\Ecotone\Tracing;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Api\Tracing\InMemorySpanRecorder;
use Ecotone\Api\Tracing\TracingLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;

/**
 * licence Apache-2.0
 * @internal
 */
final class HeaderValueRecordingTest extends TracingTestCase
{
    #[DataProvider('delays_of_a_retry')]
    public function test_the_trace_shows_the_delay_of_a_retry_as_it_was_sent(mixed $delay, string $shown): void
    {
        $handled = $this->handledWith(TracingLevel::Framework, ['ecotone_retry_number' => 1, MessageHeaders::DELIVERY_DELAY => $delay]);

        self::assertSame(['payload'], $handled['payloads']);
        self::assertSame($shown, array_values(preg_grep('/^↳ retry: /', $handled['lines']))[0]);
    }

    public static function delays_of_a_retry(): iterable
    {
        yield 'a number' => [500, '↳ retry: 1, delayed 500 ms'];
        yield 'a duration' => [Duration::milliseconds(500), '↳ retry: 1, delayed 500 ms'];
        yield 'a past date' => [new DateTimeImmutable('2026-12-31 15:00:00+01:00'), '↳ retry: 1, delayed until 2026-12-31T15:00:00+01:00'];
        yield 'a future date' => [new DateTimeImmutable('2027-01-01 08:00:00-05:00'), '↳ retry: 1, delayed until 2027-01-01T08:00:00-05:00'];
        yield 'a boolean' => [true, '↳ retry: 1'];
    }

    public function test_the_trace_shows_a_retry_number_given_as_a_date_as_its_text(): void
    {
        $handled = $this->handledWith(TracingLevel::Framework, ['ecotone_retry_number' => new DateTimeImmutable('2026-12-31 15:00:00+01:00')]);

        self::assertSame(['payload'], $handled['payloads']);
        self::assertContains('↳ retry: 2026-12-31T15:00:00+01:00', $handled['lines']);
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

    #[DataProvider('unreadable_trace_headers')]
    public function test_a_trace_header_that_cannot_be_read_leaves_the_message_handled(TracingLevel $level, string $header, mixed $value): void
    {
        self::assertSame(['payload'], $this->handledWith($level, [$header => $value])['payloads']);
    }

    public static function unreadable_trace_headers(): iterable
    {
        foreach (TracingLevel::cases() as $level) {
            foreach ([MessageHeaders::TRACEPARENT, MessageHeaders::TRACESTATE, MessageHeaders::TRACING_DELIVERY] as $header) {
                foreach ([...self::values_without_a_text(), 'a date' => [new DateTimeImmutable('2027-01-01')], 'a text without a colon' => ['async']] as $kind => [$value]) {
                    yield $level->name . ', ' . $header . ', ' . $kind => [$level, $header, $value];
                }
            }
        }
    }

    #[DataProvider('tracing_ids_without_a_text')]
    public function test_a_tracing_id_without_a_text_is_refused_naming_what_it_is(mixed $tracingId, string $what): void
    {
        $this->expectExceptionMessage("tracingId ({$what}) is neither 32 hexadecimal characters nor a UUID. Pass a UUID such as Uuid::v7()->toRfc4122(), or a W3C trace id.");

        $this->handledWith(TracingLevel::Application, [MessageHeaders::TRACING_ID => $tracingId]);
    }

    public static function tracing_ids_without_a_text(): iterable
    {
        yield 'an array' => [['a'], 'a value of type `array`'];
        yield 'a boolean' => [true, 'a value of type `bool`'];
        yield 'an object' => [new stdClass(), 'an object of type `stdClass`'];
    }

    public function test_a_tracing_id_given_as_the_name_of_a_class_is_refused_as_a_malformed_text(): void
    {
        $this->expectExceptionMessage('tracingId `stdClass` is neither 32 hexadecimal characters nor a UUID. Pass a UUID such as Uuid::v7()->toRfc4122(), or a W3C trace id.');

        $this->handledWith(TracingLevel::Application, [MessageHeaders::TRACING_ID => 'stdClass']);
    }

    private function handledWith(TracingLevel $level, array $metadata): array
    {
        $handler = new class () {
            public array $payloads = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->payloads[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [],
            [$handler, ...self::recordingSpansInto(new InMemorySpanRecorder())],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('async', delayable: false), self::tracingConfiguration()->withLevel($level)],
            initialTime: new DateTimeImmutable('2027-01-01 12:00:00+00:00'),
        );

        $warnings = [];
        set_error_handler(static function (int $level, string $warning) use (&$warnings): bool {
            $warnings[] = $warning;

            return true;
        }, E_WARNING);

        try {
            $ecotone
                ->sendCommandWithRouting('handle', 'payload', metadata: $metadata)
                ->run('async', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $warnings);

        return ['payloads' => $handler->payloads, 'lines' => $level === TracingLevel::Framework ? array_map(trim(...), $ecotone->popExecutionRecording()->linesWithEveryHint) : []];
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
