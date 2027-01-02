<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Handler\Logger;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\LogAfter;
use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Logging\LoggingLevel;
use Ecotone\Api\Messaging\MessageHeaders;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use stdClass;
use Stringable;
use Symfony\Component\Uid\Uuid;

/**
 * licence Apache-2.0
 * @internal
 */
final class LoggingInterceptorTest extends TestCase
{
    public function test_throwing_exception_if_wrong_log_level_passed(): void
    {
        $this->expectExceptionCode(MessagingErrorCode::LoggingLevelUnknown->value);

        LoggingLevel::create('bla', false);
    }

    public function test_after_logging_serializes_an_object_without_a_json_converter(): void
    {
        $payload = new stdClass();
        $payload->order = 'coffee';

        self::assertSame([addslashes(serialize($payload)), []], $this->loggedReply($payload));
    }

    public function test_after_logging_uses_the_string_representation_of_an_object(): void
    {
        $payload = Uuid::v7();

        self::assertSame([(string) $payload, []], $this->loggedReply($payload));
    }

    public function test_full_message_logging_includes_the_headers(): void
    {
        [$message, $context] = $this->loggedReply('coffee', 'order.full');
        self::assertSame('coffee', $message);
        $headers = json_decode($context['headers'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('order-1', $headers[MessageHeaders::MESSAGE_CORRELATION_ID]);
        self::assertArrayHasKey(MessageHeaders::MESSAGE_ID, $headers);
        self::assertArrayHasKey(MessageHeaders::TIMESTAMP, $headers);
    }

    private function loggedReply(mixed $payload, string $route = 'order.reply'): array
    {
        $handler = new class () {
            #[CommandHandler('order.reply')]
            #[LogAfter(LogLevel::DEBUG)]
            public function reply(mixed $order): mixed
            {
                return $order;
            }

            #[CommandHandler('order.full')]
            #[LogAfter(LogLevel::DEBUG, logFullMessage: true)]
            public function full(mixed $order): mixed
            {
                return $order;
            }
        };
        $logger = new class () extends AbstractLogger {
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ($level === LogLevel::DEBUG) {
                    $this->records[] = [(string) $message, $context];
                }
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([$handler::class], [$handler, 'logger' => $logger], enabledModules: []);
        $ecotone->sendCommandWithRouting($route, $payload, metadata: [MessageHeaders::MESSAGE_CORRELATION_ID => 'order-1']);

        self::assertCount(1, $logger->records);

        return $logger->records[0];
    }
}
