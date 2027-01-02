<?php

declare(strict_types=1);

namespace Test\Ecotone\JMSConverter\Integration;

use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MessageGateway;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\JMSConverter\ErrorCode\JMSConverterErrorCode;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Exception;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class UnsupportedReplyFormatTest extends TestCase
{
    public function test_an_unsupported_gateway_reply_format_keeps_the_conversion_error_code_and_cause(): void
    {
        $handler = new class () {
            #[InternalHandler('order.summary')]
            public function summary(#[Reference] MessageBuilder $builder): Message
            {
                return $builder->withPayload('{"order":"private"}')->setContentType(MediaType::createApplicationJson())->build();
            }
        };
        $gateway = EcotoneLite::bootstrapFlowTesting(
            [OrderSummaryAsText::class],
            [$handler],
            enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE],
        )->getGateway(OrderSummaryAsText::class);

        try {
            $gateway->summary();
            self::fail();
        } catch (Exception $failure) {
            self::assertSame(JMSConverterErrorCode::ConversionFailed->value, $failure->getCode());
            self::assertSame(JMSConverterErrorCode::UnsupportedConversion->value, $failure->getPrevious()?->getCode());
            self::assertStringContainsString('text/plain', $failure->getMessage());
            self::assertStringNotContainsString('private', $failure->getMessage());
        }
    }
}

interface OrderSummaryAsText
{
    #[MessageGateway('order.summary', replyContentType: 'text/plain')]
    public function summary(): string;
}
