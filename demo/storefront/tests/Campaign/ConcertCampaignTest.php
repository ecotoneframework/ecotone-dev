<?php

declare(strict_types=1);

namespace Tests\Campaign;

use App\Campaign\CampaignEmails;
use App\Campaign\ConcertCampaign;
use App\Concert\ConcertCatalogue;
use App\Concert\ConcertProjector;
use App\Customer\RegisterCustomer;
use Ecotone\Api\Gateway\GatheredGroups;
use Illuminate\Support\Facades\DB;
use Tests\Ordering\StorefrontFlowTestCase;

/**
 * @internal
 */
final class ConcertCampaignTest extends StorefrontFlowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('campaign_emails')->delete();
        DB::table('concert_campaigns')->delete();
    }

    protected function storefrontServices(): array
    {
        return [ConcertProjector::class, ConcertCatalogue::class, ConcertCampaign::class, CampaignEmails::class];
    }

    public function test_a_new_concert_sends_its_campaign_to_every_registered_customer_as_one_message_group(): void
    {
        $this->storefront->getCommandBus()->send(new RegisterCustomer(name: 'Ada Lovelace', email: 'ada@example.com'));
        $this->storefront->getCommandBus()->send(new RegisterCustomer(name: 'Grace Hopper', email: 'grace@example.com'));

        $this->ticketingAnnounces('concert.scheduled', $this->scheduled(seeded: false));
        $this->storefrontAsyncRuns();

        self::assertSame(
            [
                ['recipient' => 'ada@example.com', 'subject' => 'The Night Owls play Ecotone Hall on 2026-12-01'],
                ['recipient' => 'grace@example.com', 'subject' => 'The Night Owls play Ecotone Hall on 2026-12-01'],
            ],
            $this->campaignEmails(),
        );
        self::assertSame(['concertId' => self::CONCERT_ID, 'recipients' => 2, 'sent' => 2], $this->storefront->sendQueryWithRouting('concert_campaign.summary', self::CONCERT_ID));
        $groups = $this->storefront->getGateway(GatheredGroups::class)->listClosedGroups('concert_campaign.finisher');
        self::assertSame(['released'], array_column($groups, 'state'));
        self::assertSame([2], array_column($groups, 'recorded'));
    }

    public function test_a_concert_the_demo_seeded_sends_no_campaign(): void
    {
        $this->storefront->getCommandBus()->send(new RegisterCustomer(name: 'Ada Lovelace', email: 'ada@example.com'));

        $this->ticketingAnnounces('concert.scheduled', $this->scheduled(seeded: true));
        $this->storefrontAsyncRuns();

        self::assertSame([], $this->campaignEmails());
        self::assertNull($this->storefront->sendQueryWithRouting('concert_campaign.summary', self::CONCERT_ID));
    }

    private function campaignEmails(): array
    {
        return array_map(static fn (object $row): array => ['recipient' => $row->recipient, 'subject' => $row->subject], DB::table('campaign_emails')->orderBy('recipient')->get()->all());
    }

    private function scheduled(bool $seeded): array
    {
        return [
            'concertId' => self::CONCERT_ID,
            'version' => 1,
            'venueName' => 'Ecotone Hall',
            'artist' => 'The Night Owls',
            'startsAt' => '2026-12-01T20:00:00+00:00',
            'currency' => 'EUR',
            'tiers' => ['standard' => 4500, 'vip' => 12000],
            'seats' => [['seatId' => self::CONCERT_ID . '/A-1', 'seatCode' => 'A-1', 'tier' => 'vip']],
            'seeded' => $seeded,
        ];
    }
}
