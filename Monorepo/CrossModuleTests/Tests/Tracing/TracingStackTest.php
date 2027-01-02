<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests\Tracing;

use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\QueryBus;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Illuminate\Foundation\Http\Kernel as LaravelKernel;
use Monorepo\CrossModuleTests\Tests\FullAppTestCase;
use Monorepo\ExampleApp\Common\Domain\Order\Command\PlaceOrder;
use Monorepo\ExampleApp\Common\Domain\Order\ShippingAddress;
use Monorepo\ExampleApp\Common\Infrastructure\Configuration;
use Monorepo\ExampleApp\ExampleAppCaseTrait;
use OpenTelemetry\SDK\Trace\RandomIdGenerator;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerInterface;
use Test\Ecotone\OpenTelemetry\Integration\TracingTestCase;

/**
 * @internal
 */
final class TracingStackTest extends FullAppTestCase
{
    use ExampleAppCaseTrait;

    public static function enabledModulePackageNames(): array
    {
        return [
            ModulePackageList::TRACING_PACKAGE,
        ];
    }

    #[TestWith(['12345678901234'])]
    #[TestWith(['01234567890123'])]
    public function test_lite_links_received_notifications_to_digit_only_send_span_ids(string $prefix): void
    {
        $ids = new class ($prefix) extends RandomIdGenerator {
            private int $next = 1;

            public function __construct(private string $prefix)
            {
            }

            public function generateSpanId(): string
            {
                return $this->prefix . sprintf('%02d', $this->next++);
            }
        };
        self::clearLiteCache();
        $bootstrap = require self::getProjectDir() . '/Lite/app.php';
        $previous = getenv('APP_ENABLED_MODULE_PACKAGE_NAMES');
        putenv('APP_ENABLED_MODULE_PACKAGE_NAMES=' . json_encode(self::enabledModulePackageNames(), JSON_THROW_ON_ERROR));
        try {
            $this->executeForLite($bootstrap(useCachedVersion: true, idGenerator: $ids));
        } finally {
            putenv($previous === false ? 'APP_ENABLED_MODULE_PACKAGE_NAMES' : 'APP_ENABLED_MODULE_PACKAGE_NAMES=' . $previous);
        }
    }

    public function executeForSymfony(ContainerInterface $container, \Symfony\Component\HttpKernel\Kernel $kernel): void
    {
        $configuration = $container->get(Configuration::class);
        /** @var QueryBus $queryBus */
        $queryBus = $container->get(QueryBus::class);
        $commandBus = $container->get(CommandBus::class);
        /** @var InMemoryExporter $exporter */
        $exporter = $container->get(InMemoryExporter::class);

        $this->placeOrder($commandBus, $configuration);
        self::runConsumerForSymfony('notifications', $kernel);
        $this->assertCount(1, $queryBus->sendWithRouting('getMessages'));

        $this->assertTracing($exporter);
    }

    public function executeForLaravel(ContainerInterface $container, LaravelKernel $kernel): void
    {
        $configuration = $container->get(Configuration::class);
        /** @var QueryBus $queryBus */
        $queryBus = $container->get(QueryBus::class);
        $commandBus = $container->get(CommandBus::class);
        /** @var InMemoryExporter $exporter */
        $exporter = $container->get(InMemoryExporter::class);

        $this->placeOrder($commandBus, $configuration);
        self::runConsumerForLaravel('notifications');
        $this->assertCount(1, $queryBus->sendWithRouting('getMessages'));

        $this->assertTracing($exporter);
    }


    public function executeForLite(ConfiguredMessagingSystem $messagingSystem): void
    {
        /** @var Configuration $configuration */
        $configuration = $messagingSystem->getServiceFromContainer(Configuration::class);
        /** @var QueryBus $queryBus */
        $queryBus = $messagingSystem->getServiceFromContainer(QueryBus::class);
        /** @var InMemoryExporter $exporter */
        $exporter = $messagingSystem->getServiceFromContainer(InMemoryExporter::class);

        $this->placeOrder($messagingSystem->getCommandBus(), $configuration);
        self::runConsumerForMessaging('notifications', $messagingSystem);
        $this->assertCount(1, $queryBus->sendWithRouting('getMessages'));

        $this->assertTracing($exporter);
    }

    private function placeOrder(mixed $commandBus, Configuration $configuration): void
    {
        $commandBus->send(
            new PlaceOrder(
                \Ramsey\Uuid\Uuid::uuid4(),
                $configuration->userId(),
                new ShippingAddress(
                    'Washington',
                    '15',
                    '81-221',
                    'Netherlands'
                ),
                $configuration->productId()
            )
        );
    }

    private function assertTracing(InMemoryExporter $exporter): void
    {
        TracingTestCase::compareTreesByDetails(
            [
                [
                    'details' => ['name' => 'send command'],
                    'children' => [
                        [
                            'details' => ['name' => 'process Order::create'],
                            'children' => [],
                        ],
                        [
                            'details' => ['name' => 'send event'],
                            'children' => [],
                        ],
                        [
                            'details' => ['name' => 'send delivery'],
                            'children' => [],
                        ],
                        [
                            'details' => ['name' => 'send notifications'],
                            'children' => [
                                [
                                    'details' => ['name' => 'receive notifications'],
                                    'children' => [
                                        [
                                            'details' => ['name' => 'process NotificationSubscriber::whenOrderWasPlaced'],
                                            'children' => [],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    'details' => ['name' => 'send query'],
                    'children' => [
                        [
                            'details' => ['name' => 'process Output::getMessages'],
                            'children' => [],
                        ],
                    ],
                ],
            ],
            TracingTestCase::buildTree($exporter)
        );
    }
}
