<?php

declare(strict_types=1);

namespace App\Campaign;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Gathered;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\Splitter;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\QueryBus;
use Ecotone\Api\Messaging\GatheredParts;

final class ConcertCampaign
{
    #[Distributed]
    #[EventHandler('concert.scheduled', endpointId: 'concert_campaign.on_concert_scheduled')]
    public function whenScheduled(array $event, #[Reference] CommandBus $commandBus): void
    {
        if ($event['seeded'] ?? false) {
            return;
        }
        $commandBus->sendWithRouting('concert_campaign.send', [
            'concertId' => $event['concertId'],
            'subject' => sprintf('%s play %s on %s', $event['artist'], $event['venueName'], (new DateTimeImmutable($event['startsAt']))->format('Y-m-d')),
        ]);
    }

    #[CommandHandler('concert_campaign.send', endpointId: 'concert_campaign.sender', outputChannelName: 'concert_campaign.recipients')]
    public function send(array $campaign, #[Reference] QueryBus $queryBus): array
    {
        return array_map(
            static fn (array $customer): array => [...$campaign, 'customerId' => $customer['customerId'], 'name' => $customer['name'], 'email' => $customer['email']],
            $queryBus->sendWithRouting('customers.list'),
        );
    }

    #[Splitter('concert_campaign.recipients', endpointId: 'concert_campaign.splitter', outputChannelName: 'concert_campaign.email', gatherChannelName: 'concert_campaign.emails_sent')]
    public function split(array $recipients): array
    {
        return $recipients;
    }

    #[Asynchronous('storefront_async')]
    #[InternalHandler('concert_campaign.email', endpointId: 'concert_campaign.emailer')]
    public function email(array $recipient, #[Reference] CampaignEmails $campaignEmails): string
    {
        $campaignEmails->record(
            concertId: $recipient['concertId'],
            customerId: $recipient['customerId'],
            recipient: $recipient['email'],
            subject: $recipient['subject'],
            body: sprintf("Hello %s,\n\n%s. Tickets are on sale in the storefront.", $recipient['name'], $recipient['subject']),
        );

        return $recipient['customerId'];
    }

    #[Gathered]
    #[Asynchronous('storefront_async')]
    #[InternalHandler('concert_campaign.emails_sent', endpointId: 'concert_campaign.finisher')]
    public function finish(GatheredParts $parts, #[Reference] CampaignEmails $campaignEmails): void
    {
        $concertId = $parts->originalPayload[0]['concertId'] ?? null;
        if ($concertId === null) {
            return;
        }
        $campaignEmails->finish(concertId: $concertId, recipients: $parts->size, sent: count($parts->results));
    }

    #[QueryHandler('concert_campaign.summary')]
    public function summary(string $concertId, #[Reference] CampaignEmails $campaignEmails): ?array
    {
        $summary = $campaignEmails->summaryOf($concertId);

        return $summary === false ? null : ['concertId' => $summary['concert_id'], 'recipients' => (int) $summary['recipients'], 'sent' => (int) $summary['sent']];
    }
}
