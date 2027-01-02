<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Handler\Logger;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\LogAfter;
use Ecotone\Api\Attribute\LogBefore;
use Ecotone\Api\Attribute\LogError;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Poller;
use Ecotone\Api\Attribute\Scheduled;
use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class ConsumerFailureLogTest extends TestCase
{
    private const PAYLOAD = 'anna@example.com';

    #[DataProvider('media_types_of_the_channel')]
    public function test_a_failed_message_is_logged_with_what_names_it_and_without_its_payload(?string $mediaTypeOfTheChannel): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger, mediaTypeOfTheChannel: $mediaTypeOfTheChannel);

        $ecotone->sendCommandWithRouting('customer.register', self::PAYLOAD, metadata: ['id' => 'message-1', 'correlationId' => 'correlation-1', 'parentId' => 'parent-1']);
        $this->runUntilItFails($ecotone);

        $failure = $logger->failure();
        self::assertSame('critical', $failure['level']);
        self::assertSame('Registration is closed', $failure['message']);
        self::assertSame('Registration is closed', $failure['context']['exception']->getMessage());
        unset($failure['context']['exception']);
        self::assertSame([
            'message_id' => 'message-1',
            'correlation_id' => 'correlation-1',
            'parent_id' => 'parent-1',
            'channel' => 'customers',
            'endpoint_id' => 'customers',
            'routing_key' => 'customer.register',
        ], $failure['context']);
    }

    public static function media_types_of_the_channel(): iterable
    {
        yield 'not serialized' => [null];
        yield 'PHP serialization' => [MediaType::APPLICATION_X_PHP_SERIALIZED];
        yield 'JSON' => [MediaType::APPLICATION_JSON];
    }

    public function test_a_class_routed_command_identifies_the_failed_message_without_its_payload(): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger);
        $ecotone->sendCommand(new RegisterCustomerForFailureLog(self::PAYLOAD), ['id' => 'register-1']);
        $this->runUntilItFails($ecotone);

        $context = $logger->failure()['context'];
        self::assertSame('register-1', $context['message_id']);
        self::assertSame(RegisterCustomerForFailureLog::class, $context['message_type']);
        self::assertArrayNotHasKey('payload', $context);
        self::assertSame([], $logger->linesHolding(self::PAYLOAD));
    }

    public function test_a_class_routed_event_identifies_the_failed_message_without_its_payload(): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger);
        $ecotone->publishEvent(new CustomerWasRegisteredForFailureLog(self::PAYLOAD), ['id' => 'welcome-1']);
        $this->runUntilItFails($ecotone);

        $context = $logger->failure()['context'];
        self::assertSame('welcome-1', $context['message_id']);
        self::assertSame(CustomerWasRegisteredForFailureLog::class, $context['message_type']);
        self::assertArrayNotHasKey('payload', $context);
        self::assertSame([], $logger->linesHolding(self::PAYLOAD));
    }

    public function test_explicit_error_logging_on_an_async_handler_keeps_only_its_own_payload(): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger);
        $ecotone->sendCommandWithRouting('customer.archive', self::PAYLOAD);
        $this->runUntilItFails($ecotone);

        self::assertSame(self::PAYLOAD, $logger->failure('error')['context']['payload']);
        self::assertSame('customers', $logger->failure()['context']['endpoint_id']);
        self::assertArrayNotHasKey('payload', $logger->failure()['context']);
    }

    public function test_enabling_payloads_on_a_copy_preserves_log_headers_and_leaves_the_original_unchanged(): void
    {
        $original = ServiceConfiguration::createWithDefaults()->withHeadersInLogContext(['tenant']);
        $copy = $original->withPayloadInFailureLogs();
        foreach ([$original, $copy] as $configuration) {
            $logger = $this->recordingLogger();
            $ecotone = $this->bootstrap($logger, [$configuration]);
            $ecotone->sendCommandWithRouting('customer.register', self::PAYLOAD, metadata: ['tenant' => 'tenant-a']);
            $this->runUntilItFails($ecotone);

            self::assertSame('tenant-a', $logger->failure()['context']['tenant']);
            self::assertSame($configuration === $copy ? self::PAYLOAD : null, $logger->failure()['context']['payload'] ?? null);
        }
    }

    public function test_a_failed_message_of_a_class_is_logged_with_the_class_and_without_a_routing_key(): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger);

        $ecotone->sendCommandWithRouting('customer.register', new RegisterCustomerForFailureLog(self::PAYLOAD));
        $this->runUntilItFails($ecotone);

        self::assertSame(RegisterCustomerForFailureLog::class, $logger->failure()['context']['message_type']);
        self::assertArrayNotHasKey('routing_key', $logger->failure()['context']);
        self::assertArrayNotHasKey('payload', $logger->failure()['context']);
    }

    public function test_a_failed_message_of_a_class_sent_to_a_serializing_channel_is_logged_with_the_class(): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger, mediaTypeOfTheChannel: MediaType::APPLICATION_X_PHP_SERIALIZED);

        $ecotone->sendCommandWithRouting('customer.register', new RegisterCustomerForFailureLog(self::PAYLOAD));
        $this->runUntilItFails($ecotone);

        self::assertSame(RegisterCustomerForFailureLog::class, $logger->failure()['context']['message_type']);
        self::assertArrayNotHasKey('routing_key', $logger->failure()['context']);
    }

    public function test_a_failed_event_published_under_its_name_is_logged_with_the_name_only(): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger);

        $ecotone->publishEventWithRouting('customer.was_registered', new CustomerWasRegisteredForFailureLog(self::PAYLOAD));
        $this->runUntilItFails($ecotone);

        self::assertSame('customer.was_registered', $logger->failure()['context']['message_type']);
        self::assertArrayNotHasKey('routing_key', $logger->failure()['context']);
    }

    public function test_a_failed_message_of_an_array_is_logged_with_its_type_and_its_routing_key(): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger, mediaTypeOfTheChannel: MediaType::APPLICATION_X_PHP_SERIALIZED);

        $ecotone->sendCommandWithRouting('customer.register', ['email' => self::PAYLOAD]);
        $this->runUntilItFails($ecotone);

        self::assertSame('array<string,string>', $logger->failure()['context']['message_type']);
        self::assertSame('customer.register', $logger->failure()['context']['routing_key']);
    }

    public function test_a_failed_message_of_a_scheduled_method_is_logged_with_the_channel_it_was_sent_to(): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger);

        $this->runUntilItFails($ecotone, 'customer.import.endpoint');

        $context = $logger->failure()['context'];
        self::assertSame('customer.imported', $context['channel']);
        self::assertSame('customer.import.endpoint', $context['endpoint_id']);
        self::assertArrayNotHasKey('payload', $context);
    }

    public function test_a_failed_message_is_logged_with_the_headers_of_the_log_context(): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger, [ServiceConfiguration::createWithDefaults()->withHeadersInLogContext(['tenant'])]);

        $ecotone->sendCommandWithRouting('customer.register', self::PAYLOAD, metadata: ['tenant' => 'tenant-a', 'secret' => 'hidden']);
        $this->runUntilItFails($ecotone);

        self::assertSame('tenant-a', $logger->failure()['context']['tenant']);
        self::assertArrayNotHasKey('secret', $logger->failure()['context']);
    }

    public function test_the_payload_of_a_failed_message_is_logged_once_it_is_switched_on(): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger, [ServiceConfiguration::createWithDefaults()->withPayloadInFailureLogs()]);

        $ecotone->sendCommandWithRouting('customer.register', self::PAYLOAD);
        $this->runUntilItFails($ecotone);

        self::assertSame(self::PAYLOAD, $logger->failure()['context']['payload']);
        self::assertSame('customer.register', $logger->failure()['context']['routing_key']);
    }

    public function test_the_payload_in_failure_logs_is_switched_on_in_a_service_context(): void
    {
        $logger = $this->recordingLogger();
        $serviceContext = new class () {
            #[ServiceContext]
            public function serviceConfiguration(): ServiceConfiguration
            {
                return ServiceConfiguration::createWithDefaults()->withPayloadInFailureLogs();
            }
        };
        $ecotone = $this->bootstrap($logger, serviceContexts: [$serviceContext]);

        $ecotone->sendCommandWithRouting('customer.register', self::PAYLOAD);
        $this->runUntilItFails($ecotone);

        self::assertSame(self::PAYLOAD, $logger->failure()['context']['payload']);
    }

    public function test_the_payload_in_failure_logs_is_switched_off_again(): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger, [ServiceConfiguration::createWithDefaults()->withPayloadInFailureLogs()->withPayloadInFailureLogs(false)]);

        $ecotone->sendCommandWithRouting('customer.register', self::PAYLOAD);
        $this->runUntilItFails($ecotone);

        self::assertArrayNotHasKey('payload', $logger->failure()['context']);
    }

    public function test_the_logging_attributes_keep_the_payload(): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger);

        $ecotone->sendCommandWithRouting('customer.rename', 'renamed@example.com');
        try {
            $ecotone->sendCommandWithRouting('customer.remove', self::PAYLOAD);
        } catch (RuntimeException) {
        }

        self::assertSame(['renamed@example.com', 'renamed@example.com'], $logger->messagesHolding('renamed@example.com'));
        self::assertSame(self::PAYLOAD, $logger->failure()['context']['payload']);
        self::assertArrayNotHasKey('message_id', $logger->failure()['context']);
    }

    #[DataProvider('ways_a_failed_message_can_go')]
    public function test_no_log_line_about_a_failed_message_holds_its_payload(array $extensionObjects, string $expectedLine): void
    {
        $logger = $this->recordingLogger();
        $ecotone = $this->bootstrap($logger, $extensionObjects);

        $ecotone->sendCommandWithRouting('customer.register', self::PAYLOAD);
        for ($delivery = 1; $delivery <= 3; $delivery++) {
            $this->runUntilItFails($ecotone);
        }

        self::assertNotSame([], $logger->messagesHolding($expectedLine));
        self::assertSame([], $logger->linesHolding(self::PAYLOAD));
    }

    public static function ways_a_failed_message_can_go(): iterable
    {
        $twoInstantRetries = InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(true, 2);

        yield 'instant retry' => [[$twoInstantRetries], 'Registration is closed'];
        yield 'delayed retry, then dead letter' => [
            [
                ErrorHandlerConfiguration::createWithDeadLetterChannel(errorChannelName: 'errors', delayedRetryTemplate: RetryTemplateBuilder::fixedBackOff(1)->maxRetries(1), deadLetterChannel: 'dead_letter'),
                PollingMetadata::create('customers')->withErrorChannelName('errors'),
                SimpleMessageChannelBuilder::createQueueChannel('dead_letter'),
            ],
            'Retrying message with id',
        ];
        yield 'delayed retry without a dead letter' => [
            [
                ErrorHandlerConfiguration::create('errors', RetryTemplateBuilder::fixedBackOff(1)->maxRetries(1)),
                PollingMetadata::create('customers')->withErrorChannelName('errors'),
            ],
            'Retrying message with id',
        ];
        foreach (FinalFailureStrategy::cases() as $finalFailureStrategy) {
            yield 'final failure strategy ' . $finalFailureStrategy->name => [
                [SimpleMessageChannelBuilder::createQueueChannel('customers', finalFailureStrategy: $finalFailureStrategy)],
                'Registration is closed',
            ];
        }
    }

    private function runUntilItFails(FlowTestSupport $ecotone, string $endpointId = 'customers'): void
    {
        try {
            $ecotone->run($endpointId, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false));
        } catch (Throwable) {
        }
    }

    private function bootstrap(AbstractLogger $logger, array $extensionObjects = [], array $serviceContexts = [], ?string $mediaTypeOfTheChannel = null): FlowTestSupport
    {
        $customers = new class () {
            #[Asynchronous('customers')]
            #[CommandHandler('customer.register', endpointId: 'customer.register.endpoint')]
            public function register(mixed $customer): void
            {
                throw new RuntimeException('Registration is closed');
            }

            #[Asynchronous('customers')]
            #[EventHandler(endpointId: 'customer.welcome.endpoint')]
            public function welcome(CustomerWasRegisteredForFailureLog $event): void
            {
                throw new RuntimeException('Registration is closed');
            }

            #[Scheduled('customer.imported', endpointId: 'customer.import.endpoint')]
            #[Poller(fixedRateInMilliseconds: 1)]
            public function import(): string
            {
                return 'anna@example.com';
            }

            #[CommandHandler('customer.imported')]
            public function whenImported(string $customer): void
            {
                throw new RuntimeException('Import is closed');
            }

            #[Asynchronous('customers')]
            #[CommandHandler(endpointId: 'registerByClass')]
            public function registerByClass(RegisterCustomerForFailureLog $command): void
            {
                throw new RuntimeException('Registration is closed');
            }

            #[Asynchronous('customers')]
            #[LogError('error')]
            #[CommandHandler('customer.archive', endpointId: 'archiveCustomer')]
            public function archive(string $customer): void
            {
                throw new RuntimeException('Archiving is closed');
            }

            #[LogBefore]
            #[LogAfter]
            #[CommandHandler('customer.rename')]
            public function rename(string $customer): string
            {
                return $customer;
            }

            #[LogError]
            #[CommandHandler('customer.remove')]
            public function remove(string $customer): void
            {
                throw new RuntimeException('Removal is closed');
            }
        };
        $configuresTheChannel = array_filter($extensionObjects, static fn (object $extensionObject): bool => $extensionObject instanceof SimpleMessageChannelBuilder && $extensionObject->getMessageChannelName() === 'customers') !== [];

        return EcotoneLite::bootstrapFlowTesting(
            [CustomerWasRegisteredForFailureLog::class, ...array_map(static fn (object $serviceContext): string => $serviceContext::class, $serviceContexts)],
            [$customers, 'logger' => $logger, ...$serviceContexts],
            extensionObjects: [
                ...$extensionObjects,
                ...($configuresTheChannel ? [] : [SimpleMessageChannelBuilder::createQueueChannel('customers', conversionMediaType: $mediaTypeOfTheChannel)]),
            ],
            enabledModules: [],
        );
    }

    private function recordingLogger(): AbstractLogger
    {
        return new class () extends AbstractLogger {
            private array $lines = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }

            public function failure(string $level = 'critical'): array
            {
                foreach ($this->lines as $line) {
                    if ($line['level'] === $level) {
                        return $line;
                    }
                }

                throw new RuntimeException('No failure was logged');
            }

            public function messagesHolding(string $text): array
            {
                return array_values(array_filter(array_column($this->lines, 'message'), static fn (string $message): bool => str_contains($message, $text)));
            }

            public function linesHolding(string $text): array
            {
                $lines = array_map(static function (array $line): string {
                    $context = array_map(static fn (mixed $value): string => $value instanceof Throwable ? $value->getMessage() : print_r($value, true), $line['context']);

                    return $line['message'] . ' ' . implode(' ', $context);
                }, $this->lines);

                return array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, $text)));
            }
        };
    }
}

final class RegisterCustomerForFailureLog
{
    public function __construct(public string $email)
    {
    }
}

#[NamedEvent('customer.was_registered')]
final class CustomerWasRegisteredForFailureLog
{
    public function __construct(public string $email)
    {
    }
}
