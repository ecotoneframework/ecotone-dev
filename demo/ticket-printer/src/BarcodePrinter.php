<?php

declare(strict_types=1);

namespace TicketPrinter;

use Closure;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\InternalHandler;

final class BarcodePrinter
{
    public const PRINT_BARCODES = 'ticket_printer.print_barcodes';

    /**
     * @param Closure(string): void $narrate
     */
    public function __construct(private readonly int $millisecondsPerBarcode, private readonly Closure $narrate)
    {
    }

    /**
     * @param array{orderId: string, tickets: list<array{ticketNumber: string, entryCode: string}>} $issued
     * @return array{orderId: string, barcodes: list<array{ticketNumber: string, barcode: string}>}
     */
    #[Asynchronous(TicketPrinterUnit::QUEUE)]
    #[InternalHandler(self::PRINT_BARCODES, endpointId: 'ticket_printer.print_barcodes.endpoint')]
    public function printBarcodes(array $issued): array
    {
        ($this->narrate)(sprintf('printing %d barcodes of order %s', count($issued['tickets']), $issued['orderId']));
        $barcodes = [];
        foreach ($issued['tickets'] as $ticket) {
            usleep($this->millisecondsPerBarcode * 1000);
            $barcodes[] = ['ticketNumber' => $ticket['ticketNumber'], 'barcode' => self::barcodeOf($ticket['entryCode'])];
        }
        ($this->narrate)(sprintf('printed %d barcodes of order %s', count($barcodes), $issued['orderId']));

        return ['orderId' => $issued['orderId'], 'barcodes' => $barcodes];
    }

    private static function barcodeOf(string $entryCode): string
    {
        return '101' . implode('', array_map(static fn (string $character): string => sprintf('%08b', ord($character)), str_split($entryCode))) . '101';
    }
}
