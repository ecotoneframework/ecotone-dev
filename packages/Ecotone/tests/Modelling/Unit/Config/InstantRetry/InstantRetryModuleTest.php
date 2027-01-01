<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling\Unit\Config\InstantRetry;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Config\ConfigurationException;
use Exception;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Test\Ecotone\Modelling\Fixture\Retry\InterceptorAfterRetryHandler;
use Test\Ecotone\Modelling\Fixture\Retry\RetriedCommandHandler;

/**
 * licence Apache-2.0
 * @internal
 */
final class InstantRetryModuleTest extends TestCase
{
    public function test_retrying_with_command_bus()
    {
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new RetriedCommandHandler(),
            ],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3),
            ],
            enabledModules: [],
        );

        $this->assertEquals(
            4,
            $ecotoneLite
                ->sendCommandWithRouting('retried.synchronous', 4)
                ->sendQueryWithRouting('retried.getCallCount')
        );
    }

    public function test_retrying_with_command_bus_and_ignoring_retries_on_nested_command_bus()
    {
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new RetriedCommandHandler(),
            ],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3),
            ],
            enabledModules: [],
        );

        $this->assertEquals(
            4,
            $ecotoneLite
                ->sendCommandWithRouting('retried.nested.sync', 4)
                ->sendQueryWithRouting('retried.getCallCount')
        );
    }

    public function test_exceeding_retries_with_command_bus()
    {
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new RetriedCommandHandler(),
            ],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 2),
            ],
            enabledModules: [],
        );

        $this->expectException(RuntimeException::class);

        $ecotoneLite->sendCommandWithRouting('retried.synchronous', 4);
    }

    public function test_retrying_with_command_bus_for_concrete_exception()
    {
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new RetriedCommandHandler(),
            ],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3, [RuntimeException::class]),
            ],
            enabledModules: [],
        );

        $this->assertEquals(
            4,
            $ecotoneLite
                ->sendCommandWithRouting('retried.synchronous', 4)
                ->sendQueryWithRouting('retried.getCallCount')
        );
    }

    public function test_retrying_with_command_bus_for_concrete_exception_when_different_thrown()
    {
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new RetriedCommandHandler(),
            ],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3, [InvalidArgumentException::class]),
            ],
            enabledModules: [],
        );

        $exceptionThrown = false;
        try {
            $ecotoneLite->sendCommandWithRouting('retried.synchronous', 2);
        } catch (RuntimeException $e) {
            $exceptionThrown = true;
            $this->assertInstanceOf(RuntimeException::class, $e);
        }

        if (! $exceptionThrown) {
            $this->fail('RuntimeException was not thrown');
        }

        $this->assertEquals(1, $ecotoneLite->sendQueryWithRouting('retried.getCallCount'));
    }

    public function test_retrying_with_asynchronous_handler()
    {
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new RetriedCommandHandler(),
            ],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(true, 3),
            ],
            enabledModules: [],
        );

        $this->assertEquals(
            4,
            $ecotoneLite
                ->sendCommandWithRouting('retried.asynchronous', 4)
                ->run('async', ExecutionPollingMetadata::createWithDefaults()->withTestingSetup())
                ->sendQueryWithRouting('retried.getCallCount')
        );
    }

    public function test_retrying_with_asynchronous_handler_and_ignoring_retries_on_nested_command_bus()
    {
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new RetriedCommandHandler(),
            ],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(true, 3)->withCommandBusRetry(true, 3),
            ],
            enabledModules: [],
        );

        $this->assertEquals(
            4,
            $ecotoneLite
                ->sendCommandWithRouting('retried.nested.async', 4)
                ->run('async', ExecutionPollingMetadata::createWithDefaults()->withTestingSetup())
                ->sendQueryWithRouting('retried.getCallCount')
        );
    }

    public function test_exceeding_retries_with_asynchronous_handler()
    {
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new RetriedCommandHandler(),
            ],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(true, 2),
            ],
            enabledModules: [],
        );

        $this->expectException(RuntimeException::class);

        $ecotoneLite
            ->sendCommandWithRouting('retried.asynchronous', 4)
            ->run('async', ExecutionPollingMetadata::createWithDefaults()->withTestingSetup());
    }

    public function test_interceptors_after_instant_retry_are_triggered_with_each_retry_for_command_bus()
    {
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new InterceptorAfterRetryHandler(),
            ],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3),
            ],
            enabledModules: [],
        );

        $ecotoneLite->sendCommandWithRouting('interceptor.after.retry', 3);

        $this->assertEquals(
            [
                'preRetryInterceptor',
                'interceptor',
                'commandHandler',
                'interceptor',
                'commandHandler',
                'interceptor',
                'commandHandler',
                'interceptor',
                'commandHandler',
            ],
            $ecotoneLite->sendQueryWithRouting('interceptor.getCalls')
        );
    }

    public function test_interceptors_after_instant_retry_are_triggered_with_each_retry_for_asynchronous_handlers()
    {
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new InterceptorAfterRetryHandler(),
            ],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(true, 3),
            ],
            enabledModules: [],
        );

        $ecotoneLite
            ->sendCommandWithRouting('interceptor.after.retry.async', 3)
            ->run('async', ExecutionPollingMetadata::createWithDefaults()->withTestingSetup());

        $this->assertEquals(
            [
                'preRetryInterceptor',
                'interceptor',
                'asyncPreRetryInterceptor',
                'asyncInterceptor',
                'asyncCommandHandler',
                'asyncInterceptor',
                'asyncCommandHandler',
                'asyncInterceptor',
                'asyncCommandHandler',
                'asyncInterceptor',
                'asyncCommandHandler',
            ],
            $ecotoneLite->sendQueryWithRouting('interceptor.getCalls')
        );
    }

    public function test_without_a_database_transaction_neither_the_command_bus_nor_an_asynchronous_endpoint_is_retried_by_default()
    {
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new RetriedCommandHandler(),
            ],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
            ],
            enabledModules: [],
        );

        try {
            $ecotoneLite->sendCommandWithRouting('retried.synchronous', 2);
            $this->fail('RuntimeException was not thrown');
        } catch (RuntimeException) {
        }
        $this->assertEquals(1, $ecotoneLite->sendQueryWithRouting('retried.getCallCount'));

        $ecotoneLite
            ->sendCommandWithRouting('retried.asynchronous', 3)
            ->run('async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false));
        $this->assertEquals(2, $ecotoneLite->sendQueryWithRouting('retried.getCallCount'));
    }

    public function test_a_configuration_exception_is_never_retried_on_the_command_bus_nor_on_an_asynchronous_endpoint()
    {
        $handler = new class () {
            public int $attempts = 0;

            #[CommandHandler('misconfigured')]
            public function misconfigured(): void
            {
                $this->attempts++;
                throw ConfigurationException::create('misconfigured', MessagingErrorCode::BatchPublishingNotEnabled);
            }

            #[Asynchronous('async')]
            #[CommandHandler('misconfigured.async', endpointId: 'misconfigured.async.endpoint')]
            public function misconfiguredAsynchronous(): void
            {
                $this->attempts++;
                throw ConfigurationException::create('misconfigured', MessagingErrorCode::BatchPublishingNotEnabled);
            }
        };
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3)->withAsynchronousEndpointsRetry(true, 3),
            ],
            enabledModules: [],
        );

        try {
            $ecotoneLite->sendCommandWithRouting('misconfigured');
            $this->fail('ConfigurationException was not thrown');
        } catch (ConfigurationException) {
        }
        $this->assertSame(1, $handler->attempts);

        $ecotoneLite->sendCommandWithRouting('misconfigured.async');
        try {
            $ecotoneLite->run('async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
            $this->fail('ConfigurationException was not thrown');
        } catch (ConfigurationException) {
        }
        $this->assertSame(2, $handler->attempts);
    }

    #[DataProvider('failures_of_a_handler')]
    public function test_an_invalid_message_header_is_never_retried_even_when_the_configuration_lists_every_exception(string $routingKey, bool $isHeaderInvalid, int $code, int $attempts): void
    {
        $handler = self::failing_handler();
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                InstantRetryConfiguration::createWithDefaults()
                    ->withCommandBusRetry(isEnabled: true, retryTimes: 3, retryExceptions: [Exception::class])
                    ->withAsynchronousEndpointsRetry(isEnabled: true, retryTimes: 3, retryExceptions: [Exception::class]),
            ],
            enabledModules: [],
        );

        $failure = null;
        try {
            $ecotoneLite->sendCommandWithRouting($routingKey, $isHeaderInvalid);
            $ecotoneLite->run('async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        } catch (Exception $exception) {
            $failure = $exception;
        }

        $this->assertSame($code, $failure?->getCode());
        $this->assertSame($attempts, $handler->attempts);
    }

    public static function failures_of_a_handler(): array
    {
        return [
            'invalid header on the command bus' => ['fail', true, MessagingErrorCode::HeaderNameEmpty->value, 1],
            'other failure on the command bus' => ['fail', false, 503, 4],
            'invalid header on an asynchronous endpoint' => ['fail.async', true, MessagingErrorCode::HeaderNameEmpty->value, 1],
            'other failure on an asynchronous endpoint' => ['fail.async', false, 503, 4],
        ];
    }

    public function test_an_invalid_message_header_still_goes_through_the_delayed_retry_to_the_dead_letter_channel(): void
    {
        $handler = self::failing_handler();
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$handler],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                PollingMetadata::create('async')->withErrorChannelName('failed'),
                ErrorHandlerConfiguration::createWithDeadLetterChannel(errorChannelName: 'failed', delayedRetryTemplate: RetryTemplateBuilder::fixedBackOff(1)->maxRetries(2), deadLetterChannel: 'dead'),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(true, 3),
            ],
            enabledModules: [],
        );

        $ecotoneLite->sendCommandWithRouting('fail.async', true);
        foreach ([1, 2, 3, 4] as $_) {
            $ecotoneLite->run('async', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));
            $ecotoneLite->advanceTimeBy(Duration::seconds(1));
        }

        $this->assertSame(3, $handler->attempts);
        $this->assertSame([MessagingErrorCode::HeaderNameEmpty->value], $handler->dead);
    }

    private static function failing_handler(): object
    {
        return new class () {
            public int $attempts = 0;
            public array $dead = [];

            #[CommandHandler('fail')]
            public function fail(bool $isHeaderInvalid, #[Reference] CommandBus $commandBus): void
            {
                $this->attempts++;
                if ($isHeaderInvalid) {
                    $commandBus->sendWithRouting('notify', metadata: ['' => 'value']);
                }
                throw new RuntimeException('unavailable', 503);
            }

            #[CommandHandler('notify')]
            public function notify(): void
            {
            }

            #[Asynchronous('async')]
            #[CommandHandler('fail.async', endpointId: 'fail.async.endpoint')]
            public function fail_asynchronously(bool $isHeaderInvalid, #[Reference] CommandBus $commandBus): void
            {
                $this->fail($isHeaderInvalid, $commandBus);
            }

            #[InternalHandler('dead')]
            public function dead(#[Header(ErrorContext::EXCEPTION_CODE)] int $code): void
            {
                $this->dead[] = $code;
            }
        };
    }
}
