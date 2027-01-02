<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Handler\Gateway;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ErrorChannel;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ErrorMessage;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 *
 * @internal
 */
final class ErrorChannelOfUnreadableDeliveryOptionsTest extends TestCase
{
    public static function unreadableDeliveryOptions(): iterable
    {
        yield 'delay' => [[MessageHeaders::DELIVERY_DELAY => 'tomorrow']];
        yield 'time to live' => [[MessageHeaders::TIME_TO_LIVE => 'tomorrow']];
        yield 'priority' => [[MessageHeaders::PRIORITY => 'high']];
        yield 'all of them' => [[MessageHeaders::DELIVERY_DELAY => 'tomorrow', MessageHeaders::TIME_TO_LIVE => 'tomorrow', MessageHeaders::PRIORITY => 'high']];
    }

    #[DataProvider('unreadableDeliveryOptions')]
    public function test_the_error_of_the_handler_reaches_the_error_channel(array $deliveryOptions): void
    {
        $errors = $this->errorHandler();
        $ecotone = $this->bootstrap($errors, [SimpleMessageChannelBuilder::createQueueChannel('orders')]);

        $ecotone->getGateway(CommandBusWithErrorChannelForDeliveryOptions::class)->sendWithRouting('order.place', 'milk', metadata: [...$deliveryOptions, 'token' => '123']);

        $this->assertSame([['milk', 'handler failed', '123']], $errors->received);
    }

    #[DataProvider('unreadableDeliveryOptions')]
    public function test_the_error_of_the_handler_reaches_an_asynchronous_error_channel(array $deliveryOptions): void
    {
        $errors = $this->errorHandler();
        $ecotone = $this->bootstrap($errors, [SimpleMessageChannelBuilder::createQueueChannel('orders'), SimpleMessageChannelBuilder::createQueueChannel('orderErrors')]);

        $ecotone->getGateway(CommandBusWithErrorChannelForDeliveryOptions::class)->sendWithRouting('order.place', 'milk', metadata: [...$deliveryOptions, 'token' => '123']);
        $this->assertSame([], $errors->received);
        $ecotone->run('orderErrorsEndpoint', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['milk', 'handler failed', '123']], $errors->received);
    }

    #[DataProvider('unreadableDeliveryOptions')]
    public function test_a_command_its_asynchronous_channel_refused_reaches_the_error_channel(array $deliveryOptions): void
    {
        $errors = $this->errorHandler();
        $ecotone = $this->bootstrap($errors, [SimpleMessageChannelBuilder::createQueueChannel('orders')]);

        $ecotone->getGateway(CommandBusWithErrorChannelForDeliveryOptions::class)->sendWithRouting('order.placeAsynchronously', 'milk', metadata: [...$deliveryOptions, 'token' => '123']);

        $this->assertSame(['milk'], array_column($errors->received, 0));
        $this->assertSame(['123'], array_column($errors->received, 2));
    }

    public function test_a_priority_that_can_be_read_stays_on_the_failed_message(): void
    {
        $errors = $this->errorHandler();
        $ecotone = $this->bootstrap($errors, [SimpleMessageChannelBuilder::createQueueChannel('orders')]);

        foreach ([7, '7'] as $priority) {
            $ecotone->getGateway(CommandBusWithErrorChannelForDeliveryOptions::class)->sendWithRouting('order.place', 'milk', metadata: [MessageHeaders::PRIORITY => $priority]);
        }

        $this->assertSame([7, '7'], $errors->priorities);
    }

    private function errorHandler(): object
    {
        return new class () {
            public array $received = [];
            public array $priorities = [];

            #[InternalHandler('orderErrors', endpointId: 'orderErrorsEndpoint')]
            public function handle(ErrorMessage $errorMessage): void
            {
                $headers = $errorMessage->getHeaders();
                $this->received[] = [$errorMessage->getPayload(), $errorMessage->getExceptionMessage(), $headers->containsKey('token') ? $headers->get('token') : ''];
                $this->priorities[] = $headers->containsKey(MessageHeaders::PRIORITY) ? $headers->get(MessageHeaders::PRIORITY) : null;
            }
        };
    }

    private function bootstrap(object $errorHandler, array $extensionObjects): FlowTestSupport
    {
        $handler = new class () {
            #[CommandHandler('order.place')]
            public function place(string $order): void
            {
                throw new RuntimeException('handler failed');
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.placeAsynchronously', endpointId: 'order.placeAsynchronously.endpoint')]
            public function placeAsynchronously(string $order): void
            {
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class, $errorHandler::class, CommandBusWithErrorChannelForDeliveryOptions::class],
            containerOrAvailableServices: [$handler, $errorHandler],
            extensionObjects: $extensionObjects,
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

#[ErrorChannel('orderErrors')]
interface CommandBusWithErrorChannelForDeliveryOptions extends CommandBus
{
}
