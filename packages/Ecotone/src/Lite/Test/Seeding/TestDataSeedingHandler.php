<?php

declare(strict_types=1);

namespace Ecotone\Lite\Test\Seeding;

use Closure;

/**
 * licence Apache-2.0
 */
final class TestDataSeedingHandler
{
    public function seed(Closure $seed): void
    {
        $seed();
    }
}
