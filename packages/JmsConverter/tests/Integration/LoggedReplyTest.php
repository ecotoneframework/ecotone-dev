<?php

declare(strict_types=1);

namespace Test\Ecotone\JMSConverter\Integration;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\LogAfter;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Stringable;

/**
 * licence Apache-2.0
 * @internal
 */
final class LoggedReplyTest extends TestCase
{
    public function test_after_logging_converts_an_array_to_json(): void
    {
        $handler = new class () {
            #[CommandHandler('order.reply')]
            #[LogAfter(LogLevel::DEBUG)]
            public function reply(string $order): array
            {
                return [$order];
            }
        };
        $logger = new class () extends AbstractLogger {
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ($level === LogLevel::DEBUG) {
                    $this->records[] = [(string) $message, $context];
                }
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$handler::class],
            [$handler, 'logger' => $logger],
            enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE],
        );
        $ecotone->sendCommandWithRouting('order.reply', 'coffee');

        self::assertSame([['["coffee"]', []]], $logger->records);
    }
}
