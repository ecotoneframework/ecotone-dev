<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\ErrorCode\MessagingSystemErrorCode;
use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\RejectMessageException;
use Ecotone\Api\Modelling\AggregateNotFoundException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class ExceptionCodeTest extends TestCase
{
    public function test_a_failure_raised_by_ecotone_carries_the_code_of_that_failure(): void
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting([OrderWithExceptionCode::class]);

        try {
            $ecotone->sendCommandWithRouting('order.cancel', metadata: ['aggregate.id' => 'missing']);
            self::fail('The order does not exist, so cancelling it has to fail');
        } catch (AggregateNotFoundException $exception) {
            self::assertSame(30013, $exception->getCode());
            self::assertSame(ModellingErrorCode::AggregateNotFound, $exception->errorCode());
        }
    }

    public function test_a_configuration_mistake_is_refused_with_its_own_code(): void
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting([OrderWithExceptionCode::class]);

        try {
            $ecotone->getGateway(GatewayNobodyRegistered::class);
            self::fail('The gateway is not registered, so asking for it has to fail');
        } catch (Throwable $exception) {
            self::assertSame(MessagingSystemErrorCode::GatewayNotRegistered->value, $exception->getCode());
            self::assertSame(10, intdiv($exception->getCode(), 1000));
        }
    }

    public function test_the_error_message_of_a_failed_message_carries_the_code_of_the_ecotone_failure(): void
    {
        $handlers = $this->handlersFailingWith(AggregateNotFoundException::create('The order was not found'));
        $ecotone = $this->ecotoneWithErrorChannel($handlers);

        $ecotone->sendCommandWithRouting('order.place', 'order-1');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        self::assertSame([ModellingErrorCode::AggregateNotFound->value], $handlers->codes);
    }

    public function test_the_exception_of_the_application_keeps_its_own_code(): void
    {
        $handlers = $this->handlersFailingWith(new RuntimeException('The warehouse is closed', 7));
        $ecotone = $this->ecotoneWithErrorChannel($handlers);

        $ecotone->sendCommandWithRouting('order.place', 'order-1');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        self::assertSame([7], $handlers->codes);
    }

    public function test_an_exception_the_application_throws_needs_no_code_from_it(): void
    {
        self::assertSame(ModellingErrorCode::AggregateNotFound->value, AggregateNotFoundException::create('The order was not found')->getCode());
        self::assertSame(2, strlen((string) intdiv((new RejectMessageException('The order is a duplicate'))->getCode(), 1000)));
    }

    private function handlersFailingWith(Throwable $failure): object
    {
        return new class ($failure) {
            /** @var list<int> */
            public array $codes = [];

            public function __construct(private Throwable $failure)
            {
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'placeOrder')]
            public function place(string $order): void
            {
                throw $this->failure;
            }

            #[InternalHandler('errors')]
            public function remember(Message $error): void
            {
                $this->codes[] = $error->getHeaders()->get(ErrorContext::EXCEPTION_CODE);
            }
        };
    }

    private function ecotoneWithErrorChannel(object $handlers): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [$handlers::class],
            [$handlers],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('orders'),
                ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('errors'),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false),
            ],
        );
    }
}

interface GatewayNobodyRegistered
{
    public function call(): void;
}

#[Aggregate]
final class OrderWithExceptionCode
{
    #[Identifier]
    private string $orderId = '';

    #[CommandHandler('order.cancel')]
    public function cancel(): void
    {
    }
}
