<?php

declare(strict_types=1);

namespace App\Issuance;

use App\Infrastructure\MessagingInfrastructure;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ConfigurationVariable;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Symfony\Component\Uid\Uuid;

final class TicketBarcodes
{
    public const KEEP_BARCODES_CHANNEL = 'ticketing.keep_barcodes';

    /**
     * @param array{orderId: string, barcodes: list<array{ticketNumber: string, barcode: string}>} $printed
     */
    #[Asynchronous(MessagingInfrastructure::PRINTED_BARCODES_CHANNEL)]
    #[InternalHandler(inputChannelName: self::KEEP_BARCODES_CHANNEL, endpointId: 'keep_ticket_barcodes')]
    public function keep(array $printed, #[ConfigurationVariable('ticketFilesDirectory')] string $ticketFilesDirectory): void
    {
        foreach ($printed['barcodes'] as $printedBarcode) {
            if (Uuid::isValid($printedBarcode['ticketNumber']) && preg_match('/^[01]+$/', $printedBarcode['barcode']) === 1) {
                file_put_contents(self::fileOf($ticketFilesDirectory, $printedBarcode['ticketNumber']), $printedBarcode['barcode']);
            }
        }
    }

    #[QueryHandler('ticket.barcode')]
    public function barcodeOf(string $ticketNumber, #[ConfigurationVariable('ticketFilesDirectory')] string $ticketFilesDirectory): ?string
    {
        if (! Uuid::isValid($ticketNumber) || ! is_file(self::fileOf($ticketFilesDirectory, $ticketNumber))) {
            return null;
        }

        return file_get_contents(self::fileOf($ticketFilesDirectory, $ticketNumber));
    }

    private static function fileOf(string $ticketFilesDirectory, string $ticketNumber): string
    {
        return $ticketFilesDirectory . '/' . $ticketNumber . '.barcode.txt';
    }
}
