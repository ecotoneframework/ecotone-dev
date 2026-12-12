<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure;

use App\Infrastructure\EcotoneConfiguration;
use App\Ping\PingHandler;
use App\Sales\HoldExpired;
use App\Sales\HoldReleased;
use App\Sales\SeatHeld;
use App\Sales\SeatSold;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class EcotoneConfigurationTest extends TestCase
{
    public function test_ticketing_answers_a_distributed_ping_command_with_a_ponged_event_carrying_the_id_of_the_ping(): void
    {
        $channels = [
            SimpleMessageChannelBuilder::createQueueChannel('ticketing'),
            SimpleMessageChannelBuilder::createQueueChannel('storefront'),
            SimpleMessageChannelBuilder::createQueueChannel('ticketing_async'),
            SimpleMessageChannelBuilder::createQueueChannel('ecotone_pulse'),
        ];
        $storefront = new class () {
            public array $pongs = [];

            #[Distributed]
            #[EventHandler('demo.ponged')]
            public function ponged(string $pong, #[Header('demo_ping_id')] string $pingId): void
            {
                $this->pongs[] = [$pingId, $pong];
            }
        };
        $ticketing = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [EcotoneConfiguration::class, PingHandler::class, SeatHeld::class, HoldReleased::class, HoldExpired::class, SeatSold::class],
            containerOrAvailableServices: [new EcotoneConfiguration(), new PingHandler(), DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN'))],
            extensionObjects: $channels,
            pathToRootCatalog: dirname(__DIR__, 2),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $storefrontService = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$storefront::class],
            containerOrAvailableServices: [$storefront],
            extensionObjects: [
                ...$channels,
                ServiceConfiguration::createWithDefaults()->withServiceName('storefront'),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticketing', channelName: 'ticketing'),
            ],
            enabledModules: [],
            pathToRootCatalog: dirname(__DIR__, 2),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $storefrontService->getDistributedBus()->sendCommand(targetServiceName: 'ticketing', routingKey: 'demo.ping', command: 'storefront', metadata: ['demo_ping_id' => 'ping-1']);
        $ticketing->run('ticketing', ExecutionPollingMetadata::createWithTestingSetup());
        $storefrontService->run('storefront', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame([['ping-1', 'pong from ticketing to storefront']], $storefront->pongs);
    }
}
