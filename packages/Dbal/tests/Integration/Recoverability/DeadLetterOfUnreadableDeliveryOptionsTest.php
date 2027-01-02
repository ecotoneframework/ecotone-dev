<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Recoverability;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ErrorChannel;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\ErrorMessage;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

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
final class DeadLetterOfUnreadableDeliveryOptionsTest extends DbalMessagingTestCase
{
    public static function unreadableDeliveryOptions(): iterable
    {
        yield 'delay' => [[MessageHeaders::DELIVERY_DELAY => 'tomorrow']];
        yield 'time to live' => [[MessageHeaders::TIME_TO_LIVE => 'tomorrow']];
        yield 'priority' => [[MessageHeaders::PRIORITY => 'high']];
        yield 'all of them' => [[MessageHeaders::DELIVERY_DELAY => 'tomorrow', MessageHeaders::TIME_TO_LIVE => 'tomorrow', MessageHeaders::PRIORITY => 'high']];
    }

    #[DataProvider('unreadableDeliveryOptions')]
    public function test_the_failed_message_is_listed_in_the_dead_letter_and_replayed(array $deliveryOptions): void
    {
        $orders = $this->orders();
        $ecotone = $this->bootstrap($orders, [DbalBackedMessageChannelBuilder::create('orders')]);

        $ecotone->getGateway(CommandBusWithDeadLetterForDeliveryOptions::class)->sendWithRouting('order.place', 'milk', metadata: $deliveryOptions);

        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $listed = $deadLetter->list(10, 0);
        self::assertCount(1, $listed);
        self::assertSame('handler failed', $listed[0]->getMessage());
        self::assertSame('milk', $deadLetter->show($listed[0]->getMessageId())->getPayload());

        $orders->isFailing = false;
        $deadLetter->replay($listed[0]->getMessageId());

        self::assertSame(['milk'], $orders->placed);
        self::assertSame(0, $deadLetter->count());
    }

    #[DataProvider('unreadableDeliveryOptions')]
    public function test_a_replayed_message_that_fails_again_is_back_in_the_dead_letter(array $deliveryOptions): void
    {
        $orders = $this->orders();
        $ecotone = $this->bootstrap($orders, [DbalBackedMessageChannelBuilder::create('orders')]);
        $ecotone->getGateway(CommandBusWithDeadLetterForDeliveryOptions::class)->sendWithRouting('order.place', 'milk', metadata: $deliveryOptions);
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $messageId = $deadLetter->list(10, 0)[0]->getMessageId();

        try {
            $deadLetter->replay($messageId);
            self::fail();
        } catch (RuntimeException $exception) {
            self::assertSame('handler failed', $exception->getMessage());
        }

        $listed = $deadLetter->list(10, 0);
        self::assertSame([[$messageId, 'handler failed']], array_map(static fn (ErrorContext $errorContext): array => [$errorContext->getMessageId(), $errorContext->getMessage()], $listed));

        $orders->isFailing = false;
        $deadLetter->replay($messageId);

        self::assertSame(['milk'], $orders->placed);
        self::assertSame(0, $deadLetter->count());
    }

    #[DataProvider('unreadableDeliveryOptions')]
    public function test_a_message_its_asynchronous_channel_refused_is_replayed_into_that_channel(array $deliveryOptions): void
    {
        $orders = $this->orders();
        $ecotone = $this->bootstrap($orders, [DbalBackedMessageChannelBuilder::create('orders')]);
        $ecotone->getGateway(CommandBusWithDeadLetterForDeliveryOptions::class)->sendWithRouting('order.placeAsynchronously', 'milk', metadata: $deliveryOptions);
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        self::assertSame(1, $deadLetter->count());

        $deadLetter->replay($deadLetter->list(10, 0)[0]->getMessageId());
        self::assertSame([], $orders->placed);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['milk'], $orders->placed);
        self::assertSame(0, $deadLetter->count());
    }

    #[DataProvider('unreadableDeliveryOptions')]
    public function test_the_failed_message_reaches_an_error_channel_kept_in_the_database(array $deliveryOptions): void
    {
        $orders = $this->orders();
        $ecotone = $this->bootstrap($orders, [DbalBackedMessageChannelBuilder::create('orders'), DbalBackedMessageChannelBuilder::create('orderErrors')]);

        $ecotone->getGateway(CommandBusWithDatabaseErrorChannelForDeliveryOptions::class)->sendWithRouting('order.place', 'milk', metadata: $deliveryOptions);
        $ecotone->run('orderErrorsEndpoint', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['handler failed'], $orders->errors);
    }

    private function orders(): object
    {
        return new class () {
            public bool $isFailing = true;
            public array $placed = [];
            public array $errors = [];

            #[CommandHandler('order.place')]
            public function place(string $order): void
            {
                if ($this->isFailing) {
                    throw new RuntimeException('handler failed');
                }

                $this->placed[] = $order;
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.placeAsynchronously', endpointId: 'order.placeAsynchronously.endpoint')]
            public function placeAsynchronously(string $order): void
            {
                $this->placed[] = $order;
            }

            #[InternalHandler('orderErrors', endpointId: 'orderErrorsEndpoint')]
            public function handleError(ErrorMessage $errorMessage): void
            {
                $this->errors[] = $errorMessage->getExceptionMessage();
            }
        };
    }

    private function bootstrap(object $orders, array $extensionObjects): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class, CommandBusWithDeadLetterForDeliveryOptions::class, CommandBusWithDatabaseErrorChannelForDeliveryOptions::class],
            containerOrAvailableServices: [$orders, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [DbalConfiguration::createWithDefaults(), ...$extensionObjects],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->setupDatabaseTables();
    }
}

#[ErrorChannel('dbal_dead_letter')]
interface CommandBusWithDeadLetterForDeliveryOptions extends CommandBus
{
}

#[ErrorChannel('orderErrors')]
interface CommandBusWithDatabaseErrorChannelForDeliveryOptions extends CommandBus
{
}
