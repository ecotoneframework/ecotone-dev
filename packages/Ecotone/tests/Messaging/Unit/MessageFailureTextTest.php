<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit;

use Ecotone\Api\Attribute\Around;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MessageGateway;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\Splitter;
use Ecotone\Api\ErrorCode\HandlerErrorCode;
use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use Exception;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class MessageFailureTextTest extends TestCase
{
    public function test_a_required_reply_without_a_destination_identifies_the_message_only(): void
    {
        $handler = new class () {
            #[InternalHandler('orders.reply', requiresReply: true)]
            public function reply(string $order): string
            {
                return $order;
            }
        };
        $gateway = EcotoneLite::bootstrapFlowTesting([OrdersForFailureText::class], [$handler])->getGateway(OrdersForFailureText::class);

        $this->expectExceptionCode(HandlerErrorCode::HandlerOutputChannelMissing->value);
        $this->expectExceptionMessageMatches('/^Cannot deliver the reply for message `order-1` from (?!.*private).* Set outputChannelName on #\[InternalHandler\] or use a gateway with a return value\.$/s');
        $gateway->reply('private-order', 'order-1', recipient: 'private-email');
    }

    public function test_a_splitter_interceptor_returning_a_scalar_is_reported_without_the_input(): void
    {
        $handler = new class () {
            #[Splitter('orders.split', outputChannelName: 'orders.done')]
            public function split(string $order): array
            {
                return [$order];
            }

            #[Around(pointcut: Splitter::class)]
            public function interrupt(MethodInvocation $invocation): string
            {
                return 'private-result';
            }

            #[InternalHandler('orders.done')]
            public function done(string $order): void
            {
            }
        };
        $gateway = EcotoneLite::bootstrapFlowTesting([SplitOrdersForFailureText::class], [$handler])->getGateway(SplitOrdersForFailureText::class);

        $this->expectExceptionCode(HandlerErrorCode::SplitterPayloadNotIterable->value);
        $this->expectExceptionMessageMatches('/^Cannot split message `order-2` in (?!.*private).* Return an iterable such as an array of items from the splitter and its interceptors\.$/s');
        $gateway->split('private-order', 'order-2', recipient: 'private-email');
    }

    public function test_a_nested_message_is_identified_without_its_payload_or_headers(): void
    {
        $builder = EcotoneLite::bootstrapFlowTesting([])->getServiceFromContainer(MessageBuilder::class);
        $message = $builder->withPayload('private')->setHeader('recipient', 'private@example.org')->build();

        foreach ([$builder->withPayload(...), $builder->withPayload('outer')->setPayload(...)] as $setPayload) {
            try {
                $setPayload($message);
                self::fail();
            } catch (Exception $exception) {
                self::assertSame('A message cannot contain another message as its payload. Pass the payload of Message with id `' . $message->getHeaders()->getMessageId() . '` using getPayload().', $exception->getMessage());
            }
        }
    }

    public function test_a_nested_message_in_a_batch_is_identified_without_its_payload_or_headers(): void
    {
        $handler = new class () {
            #[CommandHandler('orders.batch', outputChannelName: 'orders')]
            public function batch(string $order, #[Reference] MessageBuilder $builder): BatchMessage
            {
                return BatchMessage::constructEmpty()->append(
                    $builder->withPayload($order)->setHeader(MessageHeaders::MESSAGE_ID, 'nested-order')->setHeader('recipient', 'private@example.org')->build()
                );
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$handler::class],
            [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders')],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        try {
            $ecotone->sendCommandWithRouting('orders.batch', 'private-order');
            self::fail();
        } catch (Exception $exception) {
            self::assertSame(MessagingErrorCode::GenericMessagePayloadIsAnotherMessage->value, $exception->getCode());
            self::assertSame('A message cannot contain another message as its payload. Pass the payload of Message with id `nested-order` using getPayload().', $exception->getMessage());
        }
    }

    public function test_an_invalid_header_name_is_reported_without_its_value(): void
    {
        $builder = EcotoneLite::bootstrapFlowTesting([])->getServiceFromContainer(MessageBuilder::class);

        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches('/^Header name `42` is an integer. Use a string as the header name\.$/');
        MessageHeaders::create([42 => 'private', MessageHeaders::TIMESTAMP => $builder->withPayload('order')->build()->getHeaders()->getTimestamp()]);
    }
}

interface OrdersForFailureText
{
    #[MessageGateway('orders.reply')]
    public function reply(string $order, #[Header(MessageHeaders::MESSAGE_ID)] string $id, #[Header('recipient')] string $recipient): void;

}

interface SplitOrdersForFailureText
{
    #[MessageGateway('orders.split')]
    public function split(string $order, #[Header(MessageHeaders::MESSAGE_ID)] string $id, #[Header('recipient')] string $recipient): void;
}
