<?php

declare(strict_types=1);

namespace Test\CacheClearedUnderRunningApplication;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ConfigurationVariable;
use Ecotone\Api\Attribute\QueryHandler;

/**
 * licence Apache-2.0
 */
final class Greeter
{
    #[CommandHandler('greeter.wakeUp')]
    public function wakeUp(): void
    {
    }

    #[QueryHandler('greeter.greet')]
    public function greet(#[ConfigurationVariable('greeting')] string $greeting): string
    {
        return $greeting;
    }
}
