<?php

declare(strict_types=1);

namespace App\Ordering;

use DomainException;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Gateway\CommandBus;

final class TicketingEvents
{
    #[Distributed]
    #[EventHandler('tickets.held')]
    public function whenSeatHeld(array $event, #[Reference] CommandBus $commandBus): void
    {
        $commandBus->send(new MarkSeatHeld(orderId: $event['orderId'], seatId: $event['seatId'], holdId: $event['holdId'], expiresAt: (string) $event['expiresAt']));
    }

    #[Distributed]
    #[EventHandler('tickets.hold_refused')]
    public function whenHoldRefused(array $event, #[Reference] CommandBus $commandBus): void
    {
        $commandBus->send(new RecordSeatRefusal(orderId: $event['orderId'], seatId: $event['seatId'], holdId: $event['holdId'], reason: (string) $event['reason'], reasonCode: self::reasonCodeOf($event)));
    }

    #[Distributed]
    #[EventHandler('tickets.confirmed')]
    public function whenSeatsConfirmed(array $event, #[Reference] CommandBus $commandBus): void
    {
        $commandBus->send(new MarkSeatsSold(orderId: $event['orderId']));
    }

    #[Distributed]
    #[EventHandler('tickets.confirmation_refused')]
    public function whenConfirmationRefused(array $event, #[Reference] CommandBus $commandBus): void
    {
        $commandBus->send(new RecordConfirmationRefusal(orderId: $event['orderId'], reason: sprintf('Ticketing refused to confirm the seats: %s. A refund of the payment is queued.', rtrim((string) $event['reason'], '.'))));
    }

    #[Distributed]
    #[EventHandler('tickets.hold_expired')]
    public function whenHoldExpired(array $event, #[Reference] CommandBus $commandBus): void
    {
        $commandBus->send(new DropExpiredSeat(orderId: $event['orderId'], seatId: $event['seatId'], holdId: $event['holdId']));
    }

    #[Distributed]
    #[EventHandler('tickets.issued')]
    public function whenTicketsIssued(array $event, #[Reference] CommandBus $commandBus): void
    {
        $commandBus->send(new MarkTicketsIssued(orderId: $event['orderId'], tickets: $event['tickets']));
    }

    private static function reasonCodeOf(array $event): string
    {
        if (! is_string($event['reasonCode'] ?? null) || $event['reasonCode'] === '') {
            throw new DomainException(sprintf(
                'tickets.hold_refused for seat %s of order %s carries no reasonCode, so the storefront cannot tell why ticketing refused the seat. Publish the reasonCode of the refusal next to its reason, one of the codes the service contract in demo/README.md lists, and replay this message from the dead letters in Ecotone Pulse or with php artisan ecotone:deadletter:replay <messageId>.',
                $event['seatId'],
                $event['orderId'],
            ));
        }

        return $event['reasonCode'];
    }
}
