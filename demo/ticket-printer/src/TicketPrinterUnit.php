<?php

declare(strict_types=1);

namespace TicketPrinter;

use Ecotone\Api\Amqp\AmqpConfiguration;
use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpLibConnectionFactory;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use RuntimeException;

final class TicketPrinterUnit
{
    public const SERVICE = 'ticketing';

    public const UNIT = 'ticket-printer';

    public const QUEUE = 'ticket_printer';

    public const QUEUE_OF_TICKETING = 'ticketing_printed_barcodes';

    /**
     * @param array<string, string|false> $environment
     */
    public static function boot(array $environment): ConfiguredMessagingSystem
    {
        foreach (['AMQP_DSN', 'ECOTONE_LICENCE_KEY'] as $variable) {
            if (($environment[$variable] ?? '') == '') {
                throw new RuntimeException(sprintf('The ticket printer cannot start, because %s is not set. Set it in the environment of the ticket-printer service in demo/docker-compose.yml, or run the printer through that compose file, which sets it.', $variable));
            }
        }
        return EcotoneLite::composableUnit(
            unitName: self::UNIT,
            classesToResolve: [BarcodePrinter::class],
            containerOrAvailableServices: [
                new BarcodePrinter(
                    millisecondsPerBarcode: (int) ($environment['TICKET_PRINTER_MILLISECONDS_PER_BARCODE'] ?? 0),
                    narrate: static function (string $line): void {
                        fwrite(STDERR, sprintf('ticket-printer: %s%s', $line, PHP_EOL));
                    },
                ),
                AmqpLibConnectionFactory::class => new AmqpLibConnectionFactory(['dsn' => $environment['AMQP_DSN']]),
            ],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName(self::SERVICE),
                AmqpConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames([AmqpLibConnectionFactory::class]),
                AmqpBackedMessageChannelBuilder::create(self::QUEUE, AmqpLibConnectionFactory::class),
                AmqpBackedMessageChannelBuilder::create(self::QUEUE_OF_TICKETING, AmqpLibConnectionFactory::class),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            pathToRootCatalog: dirname(__DIR__),
            licenceKey: $environment['ECOTONE_LICENCE_KEY'],
        );
    }
}
