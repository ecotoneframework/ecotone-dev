<?php

declare(strict_types=1);

namespace Test\Ecotone\JMSConverter\Integration;

use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\SerializerGateway;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class EnumConverterPrecedenceTest extends TestCase
{
    public static function payloads(): iterable
    {
        yield 'single property' => [new ParcelShipped(ParcelStatus::Shipped), '{"status":"S1"}'];
        yield 'nullable property with a value' => [new ParcelChecked(ParcelStatus::Lost), '{"status":"L1"}'];
        yield 'nullable property without a value' => [new ParcelChecked(null), '{"status":null}'];
        yield 'list' => [new ParcelHistory([ParcelStatus::Shipped, ParcelStatus::Lost]), '{"statuses":["S1","L1"]}'];
        yield 'pure enum' => [new ParcelSized(ParcelSize::Large), '{"size":"size-Large"}'];
        yield 'int backed enum' => [new ParcelPrioritised(ParcelPriority::High), '{"priority":102}'];
    }

    #[DataProvider('payloads')]
    public function test_a_registered_converter_is_used_for_its_enum_in_json(object $payload, string $json): void
    {
        $serializer = $this->serializerWith($this->parcelConverters());

        self::assertSame($json, $serializer->convertFromPHP($payload, MediaType::APPLICATION_JSON));
        self::assertEquals($payload, $serializer->convertToPHP($json, MediaType::APPLICATION_JSON, $payload::class));
    }

    #[DataProvider('payloads')]
    public function test_a_registered_converter_is_used_for_its_enum_in_an_array(object $payload, string $json): void
    {
        $serializer = $this->serializerWith($this->parcelConverters());
        $array = json_decode($json, true);

        self::assertSame($array, $serializer->convertFromPHP($payload, MediaType::APPLICATION_X_PHP_ARRAY));
        self::assertEquals($payload, $serializer->convertToPHP($array, MediaType::APPLICATION_X_PHP_ARRAY, $payload::class));
    }

    public function test_a_registered_converter_is_used_for_its_enum_in_xml(): void
    {
        $serializer = $this->serializerWith($this->parcelConverters());

        foreach ([[new ParcelShipped(ParcelStatus::Shipped), 'S1'], [new ParcelPrioritised(ParcelPriority::High), '102']] as [$payload, $converted]) {
            $xml = $serializer->convertFromPHP($payload, MediaType::APPLICATION_XML);

            self::assertStringContainsString($converted, $xml);
            self::assertEquals($payload, $serializer->convertToPHP($xml, MediaType::APPLICATION_XML, $payload::class));
        }
    }

    public function test_an_enum_without_a_converter_keeps_the_default_handling(): void
    {
        $serializer = $this->serializerWith($this->parcelStatusWriter());

        self::assertSame('{"size":"Large"}', $serializer->convertFromPHP(new ParcelSized(ParcelSize::Large), MediaType::APPLICATION_JSON));
        self::assertEquals(new ParcelSized(ParcelSize::Large), $serializer->convertToPHP('{"size":"Large"}', MediaType::APPLICATION_JSON, ParcelSized::class));
        self::assertEquals(new ParcelPrioritised(ParcelPriority::High), $serializer->convertToPHP('{"priority":2}', MediaType::APPLICATION_JSON, ParcelPrioritised::class));
    }

    public function test_a_list_of_enums_without_a_converter_is_read_back_from_what_was_written(): void
    {
        $serializer = $this->serializerWith($this->parcelStatusWriter());
        $sizes = new ParcelSizes([ParcelSize::Small, ParcelSize::Large], ['first' => ParcelPriority::High]);

        self::assertSame('{"sizes":["Small","Large"],"priorities":{"first":2}}', $serializer->convertFromPHP($sizes, MediaType::APPLICATION_JSON));
        self::assertEquals($sizes, $serializer->convertToPHP('{"sizes":["Small","Large"],"priorities":{"first":2}}', MediaType::APPLICATION_JSON, ParcelSizes::class));
        self::assertEquals(new ParcelHistory([ParcelStatus::Lost]), $serializer->convertToPHP(['statuses' => ['lost']], MediaType::APPLICATION_X_PHP_ARRAY, ParcelHistory::class));
    }

    public function test_the_direction_without_a_converter_keeps_the_default_handling(): void
    {
        $writing = $this->serializerWith($this->parcelStatusWriter());
        $reading = $this->serializerWith($this->parcelStatusReader());

        self::assertSame('{"status":"S1"}', $writing->convertFromPHP(new ParcelShipped(ParcelStatus::Shipped), MediaType::APPLICATION_JSON));
        self::assertEquals(new ParcelShipped(ParcelStatus::Shipped), $writing->convertToPHP('{"status":"shipped"}', MediaType::APPLICATION_JSON, ParcelShipped::class));
        self::assertSame('{"status":"shipped"}', $reading->convertFromPHP(new ParcelShipped(ParcelStatus::Shipped), MediaType::APPLICATION_JSON));
        self::assertEquals(new ParcelShipped(ParcelStatus::Shipped), $reading->convertToPHP('{"status":"S1"}', MediaType::APPLICATION_JSON, ParcelShipped::class));
    }

    public function test_a_converter_accepting_both_forms_reads_an_enum_written_by_ecotone_1x_without_a_converter(): void
    {
        $converter = new class () {
            #[Converter]
            public function toStatus(string|array $status): ParcelStatus
            {
                return ParcelStatus::from(is_array($status) ? $status['value'] : $status);
            }
        };
        $serializer = $this->serializerWith($converter);

        foreach (['{"status":{"name":"Lost","value":"lost"}}', '{"status":"lost"}'] as $stored) {
            self::assertEquals(new ParcelShipped(ParcelStatus::Lost), $serializer->convertToPHP($stored, MediaType::APPLICATION_JSON, ParcelShipped::class));
        }
    }

    public function test_a_converter_is_used_the_same_way_with_enum_support_switched_off(): void
    {
        $serializer = $this->serializerWith($this->parcelConverters(), [JMSConverterConfiguration::createWithDefaults()->withDefaultEnumSupport(false)]);

        self::assertSame('{"statuses":["S1","L1"]}', $serializer->convertFromPHP(new ParcelHistory([ParcelStatus::Shipped, ParcelStatus::Lost]), MediaType::APPLICATION_JSON));
        self::assertEquals(new ParcelShipped(ParcelStatus::Shipped), $serializer->convertToPHP('{"status":"S1"}', MediaType::APPLICATION_JSON, ParcelShipped::class));
    }

    private function serializerWith(object $converters, array $extensionObjects = []): SerializerGateway
    {
        return EcotoneLite::bootstrapFlowTesting(
            [$converters::class],
            [$converters],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE],
        )->getGateway(SerializerGateway::class);
    }

    private function parcelConverters(): object
    {
        return new class () {
            #[Converter]
            public function fromStatus(ParcelStatus $status): string
            {
                return $status === ParcelStatus::Shipped ? 'S1' : 'L1';
            }

            #[Converter]
            public function toStatus(string $status): ParcelStatus
            {
                return $status === 'S1' ? ParcelStatus::Shipped : ParcelStatus::Lost;
            }

            #[Converter]
            public function fromSize(ParcelSize $size): string
            {
                return 'size-' . $size->name;
            }

            #[Converter]
            public function toSize(string $size): ParcelSize
            {
                return $size === 'size-Large' ? ParcelSize::Large : ParcelSize::Small;
            }

            #[Converter]
            public function fromPriority(ParcelPriority $priority): int
            {
                return $priority->value + 100;
            }

            #[Converter]
            public function toPriority(int $priority): ParcelPriority
            {
                return ParcelPriority::from($priority - 100);
            }
        };
    }

    private function parcelStatusWriter(): object
    {
        return new class () {
            #[Converter]
            public function fromStatus(ParcelStatus $status): string
            {
                return $status === ParcelStatus::Shipped ? 'S1' : 'L1';
            }
        };
    }

    private function parcelStatusReader(): object
    {
        return new class () {
            #[Converter]
            public function toStatus(string $status): ParcelStatus
            {
                return $status === 'S1' ? ParcelStatus::Shipped : ParcelStatus::Lost;
            }
        };
    }
}

/** licence Apache-2.0 @internal */
enum ParcelStatus: string
{
    case Shipped = 'shipped';
    case Lost = 'lost';
}

/** licence Apache-2.0 @internal */
enum ParcelSize
{
    case Small;
    case Large;
}

/** licence Apache-2.0 @internal */
enum ParcelPriority: int
{
    case Low = 1;
    case High = 2;
}

/** licence Apache-2.0 @internal */
final class ParcelShipped
{
    public function __construct(public ParcelStatus $status)
    {
    }
}

/** licence Apache-2.0 @internal */
final class ParcelChecked
{
    public function __construct(public ?ParcelStatus $status)
    {
    }
}

/** licence Apache-2.0 @internal */
final class ParcelHistory
{
    /**
     * @param ParcelStatus[] $statuses
     */
    public function __construct(public array $statuses)
    {
    }
}

/** licence Apache-2.0 @internal */
final class ParcelSizes
{
    /**
     * @param ParcelSize[] $sizes
     * @param array<string, ParcelPriority> $priorities
     */
    public function __construct(public array $sizes, public array $priorities)
    {
    }
}

/** licence Apache-2.0 @internal */
final class ParcelSized
{
    public function __construct(public ParcelSize $size)
    {
    }
}

/** licence Apache-2.0 @internal */
final class ParcelPrioritised
{
    public function __construct(public ParcelPriority $priority)
    {
    }
}
