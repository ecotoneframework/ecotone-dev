<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure;

use App\Infrastructure\EcotoneConfiguration;
use App\Infrastructure\MessagingInfrastructure;
use App\Issuance\BarcodePrinting;
use App\Issuance\TicketBarcodes;
use App\Issuance\TicketIssuance;
use App\Sales\HoldExpired;
use App\Sales\HoldReleased;
use App\Sales\SeatHeld;
use App\Sales\SeatSold;
use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpExtConnectionFactory;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\QueryBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * @internal
 */
final class TicketPrinterUnitTest extends KernelTestCase
{
    public function test_ticketing_boots_with_the_checked_in_configuration_of_the_ticket_printer(): void
    {
        self::bootKernel();

        self::assertNull(self::getContainer()->get(QueryBus::class)->sendWithRouting('ticket.barcode', Uuid::v7()->toRfc4122()));
    }

    public function test_ticketing_on_rabbitmq_accepts_the_checked_in_configuration_of_the_ticket_printer(): void
    {
        $ticketing = $this->ticketing([
            AmqpBackedMessageChannelBuilder::create(MessagingInfrastructure::PRINTED_BARCODES_CHANNEL),
            SimpleMessageChannelBuilder::createQueueChannel('ticketing_async'),
            (new MessagingInfrastructure())->ticketPrinter(),
        ]);

        self::assertNull($ticketing->sendQueryWithRouting('ticket.barcode', Uuid::v7()->toRfc4122()));
    }

    public function test_issued_tickets_are_sent_to_the_queue_of_the_ticket_printer_with_the_way_back_to_ticketing_in_the_slip(): void
    {
        $ticketing = $this->ticketing([
            SimpleMessageChannelBuilder::createQueueChannel(MessagingInfrastructure::PRINTED_BARCODES_CHANNEL),
            SimpleMessageChannelBuilder::createQueueChannel(MessagingInfrastructure::TICKET_PRINTER_CHANNEL),
            SimpleMessageChannelBuilder::createQueueChannel('ticketing_async'),
            (new MessagingInfrastructure())->ticketPrinterWithInMemoryTransport(),
        ]);
        $issued = ['orderId' => 'order-1', 'tickets' => [['ticketNumber' => 'ticket-1', 'entryCode' => 'K7QW2M9X'], ['ticketNumber' => 'ticket-2', 'entryCode' => 'AB']]];

        $ticketing->publishEventWithRouting(TicketIssuance::TICKETS_ISSUED, $issued);
        self::assertSame([], $ticketing->popRecordedMessagesFrom(MessagingInfrastructure::TICKET_PRINTER_CHANNEL));
        $ticketing->run('ticketing_async', ExecutionPollingMetadata::createWithTestingSetup());

        $sent = $ticketing->popRecordedMessagesFrom(MessagingInfrastructure::TICKET_PRINTER_CHANNEL);
        self::assertCount(1, $sent);
        self::assertSame($issued, json_decode($sent[0]->getPayload(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(MediaType::APPLICATION_JSON, $sent[0]->getHeaders()->get(MessageHeaders::CONTENT_TYPE));
        self::assertSame('ticket_printer.print_barcodes,ticketing_printed_barcodes,ticketing.keep_barcodes', $sent[0]->getHeaders()->get(MessageHeaders::ROUTING_SLIP));
    }

    private function ticketing(array $extensionObjects): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [EcotoneConfiguration::class, BarcodePrinting::class, TicketBarcodes::class, SeatHeld::class, HoldReleased::class, HoldExpired::class, SeatSold::class],
            containerOrAvailableServices: [
                new EcotoneConfiguration(),
                new BarcodePrinting(),
                new TicketBarcodes(),
                DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN')),
                AmqpExtConnectionFactory::class => new AmqpExtConnectionFactory(getenv('AMQP_DSN')),
            ],
            configurationVariables: ['ticketFilesDirectory' => sys_get_temp_dir() . '/ticketing-tickets-' . Uuid::v7()->toRfc4122()],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('ticketing'),
                SimpleMessageChannelBuilder::createQueueChannel('storefront'),
                SimpleMessageChannelBuilder::createQueueChannel('ecotone_pulse'),
                ...$extensionObjects,
            ],
            pathToRootCatalog: dirname(__DIR__, 2),
            testConfiguration: TestConfiguration::createWithDefaults()->withSpyOnChannel(MessagingInfrastructure::TICKET_PRINTER_CHANNEL),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
