<?php

declare(strict_types=1);

namespace App\Infrastructure;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Attribute\Environment;
use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Symfony\SymfonyConnectionReference;
use Ecotone\Api\Symfony\SymfonyMessengerMessageChannelBuilder;

final class MessagingInfrastructure
{
    public const PRINTED_BARCODES_CHANNEL = 'ticketing_printed_barcodes';

    public const TICKET_PRINTER_CHANNEL = 'ticket_printer';

    public const TICKET_PRINTER_CONFIGURATION_FILE = __DIR__ . '/../../../composable/ticket-printer.json';

    #[ServiceContext]
    public function databaseConnection(): SymfonyConnectionReference
    {
        return SymfonyConnectionReference::defaultManagerRegistry('default');
    }

    #[ServiceContext]
    #[Environment(['dev', 'prod'])]
    public function channels(): array
    {
        return [
            AmqpBackedMessageChannelBuilder::create('ticketing'),
            AmqpBackedMessageChannelBuilder::create('storefront'),
            SymfonyMessengerMessageChannelBuilder::create('ticketing_async'),
            SymfonyMessengerMessageChannelBuilder::create('ticketing_batch_completions'),
            AmqpBackedMessageChannelBuilder::create(self::PRINTED_BARCODES_CHANNEL),
        ];
    }

    #[ServiceContext]
    #[Environment(['dev', 'prod'])]
    public function ticketPrinter(): ComposableUnit
    {
        return ComposableUnit::fromJson(file_get_contents(self::TICKET_PRINTER_CONFIGURATION_FILE));
    }

    #[ServiceContext]
    #[Environment(['test'])]
    public function ticketPrinterWithInMemoryTransport(): ComposableUnit
    {
        return ComposableUnit::fromJson(file_get_contents(self::TICKET_PRINTER_CONFIGURATION_FILE))->withInMemoryTransport();
    }

    #[ServiceContext]
    #[Environment(['test'])]
    public function testChannels(): array
    {
        return [
            SimpleMessageChannelBuilder::createQueueChannel('ticketing'),
            SimpleMessageChannelBuilder::createQueueChannel('storefront'),
            SimpleMessageChannelBuilder::createQueueChannel('ecotone_pulse'),
            SymfonyMessengerMessageChannelBuilder::create('ticketing_async'),
            SymfonyMessengerMessageChannelBuilder::create('ticketing_batch_completions'),
            SimpleMessageChannelBuilder::createQueueChannel(self::PRINTED_BARCODES_CHANNEL),
        ];
    }
}
