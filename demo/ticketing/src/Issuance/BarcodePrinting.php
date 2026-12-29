<?php

declare(strict_types=1);

namespace App\Issuance;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Orchestrator;

final class BarcodePrinting
{
    public const INPUT_CHANNEL = 'ticketing.print_barcodes';

    public const PRINT_BARCODES_OF_THE_TICKET_PRINTER = 'ticket_printer.print_barcodes';

    /**
     * @param array{orderId: string, tickets: list<array{ticketNumber: string, entryCode: string}>} $issued
     * @return array{orderId: string, tickets: list<array{ticketNumber: string, entryCode: string}>}
     */
    #[Asynchronous('ticketing_async')]
    #[EventHandler(TicketIssuance::TICKETS_ISSUED, endpointId: 'print_barcodes_of_issued_tickets', outputChannelName: self::INPUT_CHANNEL)]
    public function whenTicketsAreIssued(array $issued): array
    {
        return $issued;
    }

    /**
     * @return list<string>
     */
    #[Orchestrator(inputChannelName: self::INPUT_CHANNEL, endpointId: 'barcode_printing')]
    public function printedByTheTicketPrinterThenKept(): array
    {
        return [self::PRINT_BARCODES_OF_THE_TICKET_PRINTER, TicketBarcodes::KEEP_BARCODES_CHANNEL];
    }
}
