<?php

declare(strict_types=1);

namespace App\Ping;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Gateway\DistributedBus;

final class PingHandler
{
    public const PING_ID_HEADER = 'demo_ping_id';

    #[Distributed]
    #[CommandHandler('demo.ping')]
    public function ping(string $sender, #[Header(self::PING_ID_HEADER)] string $pingId, DistributedBus $distributedBus): void
    {
        $distributedBus->publishEvent('demo.ponged', sprintf('pong from ticketing to %s', $sender), metadata: [self::PING_ID_HEADER => $pingId]);
    }
}
