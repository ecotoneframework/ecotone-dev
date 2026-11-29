<?php

declare(strict_types=1);

namespace Test\Ecotone\Laravel\Queue;

use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Laravel\LaravelQueueMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Test\LicenceTesting;
use Illuminate\Foundation\Http\Kernel;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Test\Ecotone\Laravel\RestoresLaravelHandlers;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 *
 * @internal
 */
final class LaravelQueuePulseTest extends TestCase
{
    use RestoresLaravelHandlers;

    public function test_a_laravel_queue_channel_reports_its_final_failure_strategy_to_pulse(): void
    {
        $snapshot = $this->snapshotWith([
            LaravelQueueMessageChannelBuilder::create('async', 'database'),
            LaravelQueueMessageChannelBuilder::create('notifications', 'database')->withFinalFailureStrategy(FinalFailureStrategy::STOP),
        ]);

        $failure = array_column(array_column($snapshot['packages'], 'features', 'name')['core'], null, 'name')['Final failure strategy'];
        self::assertSame('resend', $failure['settings']['Channel async']);
        self::assertSame('stop', $failure['settings']['Channel notifications']);
        $consumers = array_column($snapshot['consumers'], 'features', 'name');
        self::assertContains(['name' => 'Final failure strategy', 'value' => 'resend', 'scope' => 'global', 'handler' => null], $consumers['async']);
        self::assertContains(['name' => 'Final failure strategy', 'value' => 'stop', 'scope' => 'consumer-level config', 'handler' => null], $consumers['notifications']);
    }

    public function test_the_channel_names_its_transport_while_an_in_memory_queue_says_in_memory(): void
    {
        $snapshot = $this->snapshotWith([LaravelQueueMessageChannelBuilder::create('async', 'database')]);

        $transports = array_column($snapshot['channels'], 'transport', 'name');
        self::assertSame('laravel_queue', $transports['async']);
        self::assertSame('in_memory', $transports['order_channel']);
    }

    /**
     * @param object[] $extensionObjects
     * @return array<string, mixed>
     */
    private function snapshotWith(array $extensionObjects): array
    {
        $pulse = new class () {
            public array $snapshots = [];

            #[InternalHandler('ecotone.pulse.snapshot_received')]
            public function received(string $snapshot): void
            {
                $this->snapshots[] = $snapshot;
            }
        };
        $channels = [SimpleMessageChannelBuilder::createQueueChannel('order_channel'), SimpleMessageChannelBuilder::createQueueChannel('pulse_channel')];
        $orderService = EcotoneLite::bootstrapFlowTesting(
            [],
            $this->getContainer(),
            extensionObjects: [
                ...$channels,
                ...$extensionObjects,
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ecotone_pulse', channelName: 'pulse_channel'),
                ServiceConfiguration::createWithDefaults()->withServiceName('order_service'),
                PulseConfiguration::createWithDefaults('ecotone_pulse'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $pulseService = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$pulse],
            extensionObjects: [
                ...$channels,
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'order_service', channelName: 'order_channel'),
                ServiceConfiguration::createWithDefaults()->withServiceName('ecotone_pulse'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $pulseService->getDistributedBus()->sendMessage('order_service', 'ecotone.pulse.snapshot', '{}', MediaType::APPLICATION_JSON, replyRoutingKey: 'ecotone.pulse.snapshot_received');
        $orderService->run('order_channel', ExecutionPollingMetadata::createWithTestingSetup());
        $pulseService->run('pulse_channel', ExecutionPollingMetadata::createWithTestingSetup());

        return json_decode($pulse->snapshots[0], true, flags: JSON_THROW_ON_ERROR);
    }

    private function getContainer(): ContainerInterface
    {
        $app = require __DIR__ . '/../Application/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
