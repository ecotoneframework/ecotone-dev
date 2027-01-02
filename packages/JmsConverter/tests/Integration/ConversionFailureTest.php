<?php

declare(strict_types=1);

namespace Test\Ecotone\JMSConverter\Integration;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\ErrorCode\HandlerErrorCode;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\SerializerGateway;
use Ecotone\Api\JMSConverter\ErrorCode\JMSConverterErrorCode;
use Ecotone\Api\Lite\EcotoneLite;
use Exception;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class ConversionFailureTest extends TestCase
{
    public function test_an_invalid_enum_value_is_omitted_from_every_cause(): void
    {
        $serializer = EcotoneLite::bootstrapFlowTesting(enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE])->getGateway(SerializerGateway::class);

        foreach ([
            [MediaType::APPLICATION_JSON, '{"status":"private-status"}'],
            [MediaType::APPLICATION_XML, '<delivery><status>private-status</status></delivery>'],
            [MediaType::APPLICATION_X_PHP_ARRAY, ['status' => 'private-status']],
        ] as [$format, $data]) {
            try {
                $serializer->convertToPHP(data: $data, sourceMediaType: $format, targetType: DeliveryForConversionFailure::class);
                self::fail();
            } catch (Throwable $failure) {
                self::assertSame(JMSConverterErrorCode::ConversionFailed->value, $failure->getCode());
                self::assertStringContainsString('status', $failure->getMessage());
                self::assertStringContainsString(StatusForConversionFailure::class, $failure->getMessage());
                do {
                    self::assertStringNotContainsString('private-status', $failure->getMessage());
                } while ($failure = $failure->getPrevious());
            }
        }
    }

    public function test_consumer_failure_logs_omit_the_rejected_enum_in_every_record_and_cause(): void
    {
        $logger = new class () extends AbstractLogger {
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $handler = new class () {
            #[Asynchronous('deliveries')]
            #[CommandHandler('delivery.schedule', endpointId: 'scheduleDelivery')]
            public function schedule(DeliveryForConversionFailure $delivery): void
            {
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$handler::class],
            [$handler, 'logger' => $logger],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('deliveries')],
            enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE],
        );
        $ecotone->sendCommandWithRouting('delivery.schedule', ['status' => 'private-status']);
        $ecotone->run('deliveries', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false));

        self::assertContains('critical', array_column($logger->records, 0));
        foreach ($logger->records as [$level, $message, $context]) {
            self::assertStringNotContainsString('private-status', $message);
            if ($level === 'critical') {
                self::assertArrayNotHasKey('payload', $context);
                self::assertStringContainsString(StatusForConversionFailure::class, $message);
            }
            foreach ($context as $value) {
                if ($value instanceof Throwable) {
                    do {
                        self::assertStringNotContainsString('private-status', $value->getMessage());
                    } while ($value = $value->getPrevious());
                } else {
                    self::assertStringNotContainsString('private-status', print_r($value, true));
                }
            }
        }
    }

    public function test_an_invalid_date_names_the_property_and_expected_type_without_quoting_the_value(): void
    {
        $serializer = EcotoneLite::bootstrapFlowTesting(enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE])->getGateway(SerializerGateway::class);

        foreach ([
            [MediaType::APPLICATION_JSON, '{"delivery":{"due":"private-date"}}'],
            [MediaType::APPLICATION_X_PHP_ARRAY, ['delivery' => ['due' => 'private-date']]],
            [MediaType::APPLICATION_XML, '<order><delivery><due>private-date</due></delivery></order>'],
        ] as [$format, $data]) {
            try {
                $serializer->convertToPHP(data: $data, sourceMediaType: $format, targetType: OrderForConversionFailure::class);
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

    public function test_a_non_castable_property_names_the_expected_input_without_quoting_the_value(): void
    {
        $serializer = EcotoneLite::bootstrapFlowTesting(enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE])->getGateway(SerializerGateway::class);

        try {
            $serializer->convertToPHP(data: '{"name":{"private-name":"private-value"}}', sourceMediaType: MediaType::APPLICATION_JSON, targetType: RecipientForConversionFailure::class);
            self::fail();
        } catch (Exception $failure) {
            self::assertSame(JMSConverterErrorCode::ConversionFailed->value, $failure->getCode());
            self::assertStringContainsString('Cannot convert array at name to string. Check that name matches string', $failure->getMessage());
            self::assertStringNotContainsString('private-name', $failure->getMessage());
            self::assertStringNotContainsString('private-value', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    public function test_malformed_xml_keeps_the_line_and_column_without_the_element_name(): void
    {
        $serializer = EcotoneLite::bootstrapFlowTesting(enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE])->getGateway(SerializerGateway::class);

        try {
            $serializer->convertToPHP(data: "<order>\n<private></order>", sourceMediaType: MediaType::APPLICATION_XML, targetType: OrderForConversionFailure::class);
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
        $serializer->convertToPHP(data: '{"delivery":"tomorrow"}', sourceMediaType: MediaType::APPLICATION_JSON, targetType: OrderForConversionFailure::class);
    }
}

final class RecipientForConversionFailure
{
    public string $name;
}

final class OrderForConversionFailure
{
    public DeliveryForConversionFailure $delivery;
}

final class DeliveryForConversionFailure
{
    public DateTimeImmutable $due;
    public StatusForConversionFailure $status;
}

enum StatusForConversionFailure: string
{
    case Sent = 'sent';
}
