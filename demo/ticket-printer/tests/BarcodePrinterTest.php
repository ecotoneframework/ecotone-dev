<?php

declare(strict_types=1);

namespace TicketPrinter\Tests;

use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use TicketPrinter\BarcodePrinter;
use TicketPrinter\TicketPrinterUnit;

/**
 * @internal
 */
final class BarcodePrinterTest extends TestCase
{
    private const SLIP_WRITTEN_BY_TICKETING = 'ticket_printer.print_barcodes,ticketing_printed_barcodes,ticketing.keep_barcodes';

    public function test_tickets_sent_by_ticketing_go_back_to_its_queue_as_one_barcode_per_ticket_with_the_rest_of_the_slip(): void
    {
        $printer = $this->printer();

        $printer->sendDirectToChannel(
            'ticket_printer',
            '{"orderId":"order-1","tickets":[{"ticketNumber":"ticket-1","entryCode":"AB"},{"ticketNumber":"ticket-2","entryCode":"C9"}]}',
            [MessageHeaders::ROUTING_SLIP => self::SLIP_WRITTEN_BY_TICKETING, MessageHeaders::CONTENT_TYPE => MediaType::APPLICATION_JSON],
        );
        $printer->run('ticket_printer', ExecutionPollingMetadata::createWithTestingSetup());

        $returned = $printer->popRecordedMessagesFrom('ticketing_printed_barcodes');
        self::assertCount(1, $returned);
        self::assertSame(
            ['orderId' => 'order-1', 'barcodes' => [
                ['ticketNumber' => 'ticket-1', 'barcode' => '1010100000101000010101'],
                ['ticketNumber' => 'ticket-2', 'barcode' => '1010100001100111001101'],
            ]],
            json_decode($returned[0]->getPayload(), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame(MediaType::APPLICATION_JSON, $returned[0]->getHeaders()->get(MessageHeaders::CONTENT_TYPE));
        self::assertSame('ticketing.keep_barcodes', $returned[0]->getHeaders()->get(MessageHeaders::ROUTING_SLIP));
    }

    public function test_the_same_entry_code_always_gets_the_same_barcode_and_another_code_another_one(): void
    {
        $printer = $this->printer();

        $printer->sendDirectToChannel(
            'ticket_printer',
            '{"orderId":"order-1","tickets":[{"ticketNumber":"ticket-1","entryCode":"K7QW2M9X"},{"ticketNumber":"ticket-2","entryCode":"K7QW2M9X"},{"ticketNumber":"ticket-3","entryCode":"K7QW2M9Y"}]}',
            [MessageHeaders::ROUTING_SLIP => self::SLIP_WRITTEN_BY_TICKETING, MessageHeaders::CONTENT_TYPE => MediaType::APPLICATION_JSON],
        );
        $printer->run('ticket_printer', ExecutionPollingMetadata::createWithTestingSetup());

        $barcodes = array_column(json_decode($printer->popRecordedMessagesFrom('ticketing_printed_barcodes')[0]->getPayload(), true, flags: JSON_THROW_ON_ERROR)['barcodes'], 'barcode', 'ticketNumber');
        self::assertSame($barcodes['ticket-1'], $barcodes['ticket-2']);
        self::assertNotSame($barcodes['ticket-1'], $barcodes['ticket-3']);
        self::assertMatchesRegularExpression('/^101[01]{64}101$/', $barcodes['ticket-1']);
    }

    public function test_the_printer_narrates_each_order_it_prints(): void
    {
        $narration = new class () {
            public array $lines = [];
        };
        $printer = $this->printer(static function (string $line) use ($narration): void {
            $narration->lines[] = $line;
        });

        $printer->sendDirectToChannel(
            'ticket_printer',
            '{"orderId":"order-1","tickets":[{"ticketNumber":"ticket-1","entryCode":"AB"}]}',
            [MessageHeaders::ROUTING_SLIP => self::SLIP_WRITTEN_BY_TICKETING, MessageHeaders::CONTENT_TYPE => MediaType::APPLICATION_JSON],
        );
        $printer->run('ticket_printer', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(['printing 1 barcodes of order order-1', 'printed 1 barcodes of order order-1'], $narration->lines);
    }

    public function test_the_printer_boots_as_it_is_deployed_with_a_consumer_for_its_queue(): void
    {
        $printer = TicketPrinterUnit::boot(['AMQP_DSN' => 'amqp://guest:guest@localhost:5672', 'ECOTONE_LICENCE_KEY' => LicenceTesting::VALID_LICENCE]);

        self::assertContains(TicketPrinterUnit::QUEUE, $printer->list());
    }

    public function test_the_unit_offers_its_barcode_handler_on_its_own_queue_as_a_participant_of_ticketing(): void
    {
        $printer = $this->printer();

        $printer->runConsoleCommand('ecotone:composable:config', []);

        self::assertSame(
            [
                'unitVersion' => 1,
                'service' => 'ticketing',
                'unit' => 'ticket-printer',
                'transport' => 'in-memory',
                'handlers' => ['ticket_printer.print_barcodes' => 'ticket_printer'],
                'commands' => [],
                'subscriptions' => [],
            ],
            json_decode($printer->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function test_the_configuration_checked_in_for_ticketing_is_what_the_printer_prints_but_for_the_rabbitmq_transport_it_runs_on(): void
    {
        $printer = $this->printer();

        $printer->runConsoleCommand('ecotone:composable:config', []);

        self::assertSame(
            str_replace('"transport": "amqp"', '"transport": "in-memory"', file_get_contents(__DIR__ . '/../../composable/ticket-printer.json')),
            $printer->getInMemoryConsoleWriter()->getWrittenContent(),
        );
    }

    private function printer(?callable $narrate = null): FlowTestSupport
    {
        $narrate ??= static function (): void {
        };

        return EcotoneLite::composableUnitFlowTesting(
            unitName: TicketPrinterUnit::UNIT,
            classesToResolve: [BarcodePrinter::class],
            containerOrAvailableServices: [new BarcodePrinter(millisecondsPerBarcode: 0, narrate: $narrate(...))],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName(TicketPrinterUnit::SERVICE),
                SimpleMessageChannelBuilder::createQueueChannel(TicketPrinterUnit::QUEUE),
                SimpleMessageChannelBuilder::createQueueChannel(TicketPrinterUnit::QUEUE_OF_TICKETING),
            ],
            enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withSpyOnChannel(TicketPrinterUnit::QUEUE_OF_TICKETING),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
