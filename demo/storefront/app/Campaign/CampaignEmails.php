<?php

declare(strict_types=1);

namespace App\Campaign;

use Ecotone\Api\Dbal\Attribute\DbalQuery;
use Ecotone\Api\Dbal\Attribute\DbalWrite;
use Ecotone\Api\Dbal\FetchMode;

interface CampaignEmails
{
    #[DbalWrite('INSERT INTO campaign_emails (concert_id, customer_id, recipient, subject, body) VALUES (:concertId, :customerId, :recipient, :subject, :body) ON CONFLICT (concert_id, customer_id) DO NOTHING')]
    public function record(string $concertId, string $customerId, string $recipient, string $subject, string $body): void;

    #[DbalWrite('INSERT INTO concert_campaigns (concert_id, recipients, sent) VALUES (:concertId, :recipients, :sent) ON CONFLICT (concert_id) DO UPDATE SET recipients = EXCLUDED.recipients, sent = EXCLUDED.sent, finished_at = now()')]
    public function finish(string $concertId, int $recipients, int $sent): void;

    #[DbalQuery('SELECT concert_id, recipients, sent FROM concert_campaigns WHERE concert_id = :concertId', fetchMode: FetchMode::FIRST_ROW)]
    public function summaryOf(string $concertId): array|false;
}
