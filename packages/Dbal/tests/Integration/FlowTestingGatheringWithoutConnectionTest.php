<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\Collected;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Gathered;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Splitter;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\CollectedMessages;
use Ecotone\Api\Messaging\GatheredParts;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class FlowTestingGatheringWithoutConnectionTest extends TestCase
{
    public function test_flow_test_with_the_dbal_package_and_no_connection_gathers_split_parts_in_memory(): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('split', outputChannelName: 'parts')]
            public function start(array $parts): array
            {
                return $parts;
            }

            #[Splitter('parts', endpointId: 'order.split', outputChannelName: 'work', gatherChannelName: 'order.summary')]
            public function split(array $parts): array
            {
                return $parts;
            }

            #[Asynchronous('workers')]
            #[InternalHandler('work', endpointId: 'order.work')]
            public function work(int $part): int
            {
                return $part * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('order.summary', endpointId: 'order.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts->results;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$handler::class],
            [$handler],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('workers'), SimpleMessageChannelBuilder::createQueueChannel('summaries')],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('split', [10, 20]);
        $ecotone->run('workers');
        $ecotone->run('summaries');

        self::assertSame([[1 => 20, 2 => 40]], $handler->gathered);
    }

    public function test_flow_test_with_the_dbal_package_and_no_connection_collects_a_batch_in_memory(): void
    {
        $handler = new class () {
            public array $batches = [];

            #[Collected(maxSize: 2)]
            #[Asynchronous('batches')]
            #[CommandHandler('collect', endpointId: 'collect.handler')]
            public function collect(CollectedMessages $batch): void
            {
                $this->batches[] = array_column($batch->messages, 'payload');
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$handler::class],
            [$handler],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('batches')],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('collect', 'first');
        $ecotone->sendCommandWithRouting('collect', 'second');
        $ecotone->run('batches');

        self::assertSame([['first', 'second']], $handler->batches);
    }
}
