<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\RemoveHeader;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\GlobalPollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\ChannelRefusingSends;
use Ecotone\Test\StubLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeadLetterOfFailedSendTest extends DbalMessagingTestCase
{
    public static function storages(): iterable
    {
        yield 'database' => [true];
        yield 'in memory' => [false];
    }

    #[DataProvider('storages')]
    public function test_dead_letter_of_a_failed_send_has_the_headers_the_mapping_left_out(bool $inDatabase): void
    {
        $ecotone = $this->bootstrapShop(inDatabase: $inDatabase, logger: StubLogger::create(), failedSends: 100);

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: [
            MessageHeaders::MESSAGE_ID => 'command-id',
            MessageHeaders::MESSAGE_CORRELATION_ID => 'correlation-id',
            'tenant' => 'acme',
            'secret' => 'left-out',
        ]);

        $deadLetter = $this->onlyDeadLetter($ecotone);
        self::assertSame('acme', $deadLetter->getHeaders()->get('tenant'));
        self::assertSame('left-out', $deadLetter->getHeaders()->get('secret'));
        self::assertSame('correlation-id', $deadLetter->getHeaders()->get(MessageHeaders::MESSAGE_CORRELATION_ID));
        self::assertSame('command-id', $deadLetter->getHeaders()->get(MessageHeaders::PARENT_MESSAGE_ID));
        self::assertSame('{"order":"espresso"}', $deadLetter->getPayload());
    }

    #[DataProvider('storages')]
    public function test_receiver_of_a_replayed_dead_letter_gets_only_mapped_headers(bool $inDatabase): void
    {
        $ecotone = $this->bootstrapShop(inDatabase: $inDatabase, logger: StubLogger::create(), failedSends: 1);
        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['tenant' => 'acme', 'secret' => 'left-out']);
        self::assertSame('left-out', $this->onlyDeadLetter($ecotone)->getHeaders()->get('secret'));

        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $ecotone->run('orders');

        $received = $ecotone->sendQueryWithRouting('received.headers');
        self::assertCount(1, $received);
        self::assertSame('acme', $received[0]['tenant']);
        self::assertArrayNotHasKey('secret', $received[0]);
        self::assertSame(0, $ecotone->getGateway(DeadLetterGateway::class)->count());
    }

    public static function configurationsOfTheErrorChannel(): iterable
    {
        foreach (self::storages() as $storage => [$inDatabase]) {
            yield 'set for the channel, ' . $storage => [$inDatabase, PollableChannelConfiguration::neverRetry('orders')->withErrorChannel('failed_orders')];
            yield 'set for all channels, ' . $storage => [$inDatabase, GlobalPollableChannelConfiguration::neverRetry()->withErrorChannel('failed_orders')];
        }
    }

    #[DataProvider('configurationsOfTheErrorChannel')]
    public function test_header_removed_in_front_of_the_dead_letter_is_not_stored(bool $inDatabase, PollableChannelConfiguration|GlobalPollableChannelConfiguration $errorChannel): void
    {
        $ecotone = $this->bootstrapShop(inDatabase: $inDatabase, logger: StubLogger::create(), failedSends: 1, errorChannel: $errorChannel);

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['tenant' => 'acme', 'secret' => 'left-out', 'note' => 'kept']);

        $deadLetter = $this->onlyDeadLetter($ecotone);
        self::assertFalse($deadLetter->getHeaders()->containsKey('secret'));
        self::assertSame('kept', $deadLetter->getHeaders()->get('note'));
        self::assertSame('Broker refused the message', $deadLetter->getHeaders()->get(ErrorContext::EXCEPTION_MESSAGE));

        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $ecotone->run('orders');
        self::assertSame(['acme'], array_column($ecotone->sendQueryWithRouting('received.headers'), 'tenant'));
    }

    public static function headersThatCanNotBeStored(): iterable
    {
        foreach (self::storages() as $storage => [$inDatabase]) {
            yield 'converter that throws, ' . $storage => [$inDatabase, static fn (): mixed => new FailedSendSession('hidden-token'), 'hidden-token'];
            yield 'resource, ' . $storage => [$inDatabase, static fn (): mixed => fopen('php://memory', 'r'), 'resource'];
            yield 'infinite number, ' . $storage => [$inDatabase, static fn (): mixed => INF, 'INF'];
            yield 'not a number, ' . $storage => [$inDatabase, static fn (): mixed => NAN, 'NAN'];
        }
    }

    #[DataProvider('headersThatCanNotBeStored')]
    public function test_left_out_header_that_can_not_be_stored_is_dropped_alone(bool $inDatabase, callable $value, string $textOfValue): void
    {
        $logger = StubLogger::create();
        $ecotone = $this->bootstrapShop(inDatabase: $inDatabase, logger: $logger, failedSends: 100);

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['secret' => 'left-out', 'broken' => $value()]);

        $deadLetter = $this->onlyDeadLetter($ecotone);
        self::assertSame('left-out', $deadLetter->getHeaders()->get('secret'));
        self::assertFalse($deadLetter->getHeaders()->containsKey('broken'));
        $linesNamingTheHeader = array_values(array_filter($logger->getError(), fn (string $line): bool => str_contains($line, '`broken`')));
        self::assertCount(1, $linesNamingTheHeader);
        self::assertStringNotContainsString($textOfValue, implode("\n", [...$logger->getError(), ...$logger->getInfo()]));
    }

    private function onlyDeadLetter(FlowTestSupport $ecotone): Message
    {
        $deadLetters = $ecotone->getGateway(DeadLetterGateway::class);
        $list = $deadLetters->list(10, 0);
        self::assertCount(1, $list);

        return $deadLetters->show($list[0]->getMessageId());
    }

    private function bootstrapShop(bool $inDatabase, StubLogger $logger, int $failedSends, PollableChannelConfiguration|GlobalPollableChannelConfiguration|null $errorChannel = null): FlowTestSupport
    {
        $shop = new class () {
            private array $received = [];

            #[CommandHandler('order.place')]
            public function place(string $order, EventBus $eventBus): void
            {
                $eventBus->publish(new FailedSendOrderPlaced($order));
            }

            #[Asynchronous('orders')]
            #[EventHandler(endpointId: 'order.placed.endpoint')]
            public function onPlaced(FailedSendOrderPlaced $event, Message $message): void
            {
                $this->received[] = $message->getHeaders()->headers();
            }

            #[InternalHandler('failed_orders', outputChannelName: DbalDeadLetterBuilder::STORE_CHANNEL)]
            #[RemoveHeader('secret')]
            public function withoutSecret(Message $message): Message
            {
                return $message;
            }

            #[QueryHandler('received.headers')]
            public function receivedHeaders(): array
            {
                return $this->received;
            }

            #[Converter]
            public function sessionToText(FailedSendSession $session): string
            {
                throw new RuntimeException('can not read ' . $session->token);
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$shop::class],
            containerOrAvailableServices: [$shop, 'logger' => $logger, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                SimpleMessageChannelBuilder::create('orders', ChannelRefusingSends::forFirst($failedSends, 'orders'))->withDefaultConversionMediaType('application/json')->withHeaderMapping('tenant'),
                $errorChannel ?? PollableChannelConfiguration::neverRetry('orders')->withErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
                JMSConverterConfiguration::createWithDefaults(),
                ...($inDatabase ? [DbalConfiguration::createWithDefaults()] : []),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
        );
        $ecotone->setupDatabaseTables();

        return $ecotone;
    }
}

final class FailedSendOrderPlaced
{
    public function __construct(public string $order)
    {
    }
}

final class FailedSendSession
{
    public function __construct(public string $token)
    {
    }
}
