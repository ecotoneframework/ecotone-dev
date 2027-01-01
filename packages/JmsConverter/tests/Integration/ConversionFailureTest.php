<?php

declare(strict_types=1);

namespace Test\Ecotone\JMSConverter\Integration;

use DateTimeImmutable;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\ErrorCode\HandlerErrorCode;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\SerializerGateway;
use Ecotone\Api\JMSConverter\ErrorCode\JMSConverterErrorCode;
use Ecotone\Api\Lite\EcotoneLite;
use Exception;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Apache-2.0
 * @internal
 */
final class ConversionFailureTest extends TestCase
{
    public function test_an_invalid_date_names_the_property_and_expected_type_without_quoting_the_value(): void
    {
        $serializer = EcotoneLite::bootstrapFlowTesting(enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE])->getGateway(SerializerGateway::class);

        foreach ([
            [MediaType::APPLICATION_JSON, '{"delivery":{"due":"private-date"}}'],
            [MediaType::APPLICATION_X_PHP_ARRAY, ['delivery' => ['due' => 'private-date']]],
            [MediaType::APPLICATION_XML, '<order><delivery><due>private-date</due></delivery></order>'],
        ] as [$format, $data]) {
            try {
                $serializer->convertToPHP($data, $format, OrderForConversionFailure::class);
                self::fail();
            } catch (Exception $failure) {
                self::assertSame(JMSConverterErrorCode::ConversionFailed->value, $failure->getCode());
                self::assertStringContainsString('delivery.due', $failure->getMessage());
                self::assertStringContainsString(DateTimeImmutable::class, $failure->getMessage());
                self::assertStringNotContainsString('private-date', $failure->getMessage());
                self::assertNull($failure->getPrevious());
            }
        }
    }

    public function test_malformed_xml_keeps_the_line_and_column_without_the_element_name(): void
    {
        $serializer = EcotoneLite::bootstrapFlowTesting(enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE])->getGateway(SerializerGateway::class);

        try {
            $serializer->convertToPHP("<order>\n<private></order>", MediaType::APPLICATION_XML, OrderForConversionFailure::class);
            self::fail();
        } catch (Exception $failure) {
            self::assertSame(JMSConverterErrorCode::ConversionFailed->value, $failure->getCode());
            self::assertMatchesRegularExpression('/line 2, column [0-9]+/', $failure->getMessage());
            self::assertStringNotContainsString('private', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    public function test_the_handler_parameter_and_conversion_failure_chain_leave_out_the_value(): void
    {
        $handler = new class () {
            #[CommandHandler('order.place')]
            public function place(OrderForConversionFailure $order): void
            {
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([$handler::class], [$handler], enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE]);

        try {
            $ecotone->sendCommandWithRouting('order.place', ['delivery' => ['due' => 'private-date']]);
            self::fail();
        } catch (Exception $failure) {
            self::assertSame(HandlerErrorCode::MethodParameterNotResolved->value, $failure->getCode());
            self::assertStringContainsString('order', $failure->getMessage());
            self::assertStringContainsString('delivery.due', $failure->getMessage());
            do {
                self::assertStringNotContainsString('private-date', $failure->getMessage());
            } while ($failure = $failure->getPrevious());
        }
    }

    public function test_an_application_converter_keeps_its_own_exception(): void
    {
        $converter = new class () {
            #[Converter]
            public function read(string $value): DeliveryForConversionFailure
            {
                throw new RuntimeException('Delivery unavailable');
            }
        };
        $serializer = EcotoneLite::bootstrapFlowTesting([$converter::class], [$converter], enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE])->getGateway(SerializerGateway::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Delivery unavailable');
        $serializer->convertToPHP('{"delivery":"tomorrow"}', MediaType::APPLICATION_JSON, OrderForConversionFailure::class);
    }
}

final class OrderForConversionFailure
{
    public DeliveryForConversionFailure $delivery;
}

final class DeliveryForConversionFailure
{
    public DateTimeImmutable $due;
}
