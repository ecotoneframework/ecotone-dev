<?php

declare(strict_types=1);

namespace App\Tests\Console;

use App\Tests\Support\PulseServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;

/**
 * @internal
 */
final class CommandNamesTest extends ReleasingWebTestCase
{
    use PulseServicesTrait;

    public static function pulseCommands(): iterable
    {
        foreach (['doctor', 'refresh', 'setup', 'reply-channels', 'banner'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('pulseCommands')]
    public function test_every_pulse_command_carries_the_ecotone_prefix_and_the_unprefixed_name_is_gone(string $name): void
    {
        $this->configurePulseWithServices('orders');
        $application = new Application(self::bootKernel());

        self::assertTrue($application->has('ecotone:pulse:' . $name));
        self::assertFalse($application->has('pulse:' . $name));
    }
}
