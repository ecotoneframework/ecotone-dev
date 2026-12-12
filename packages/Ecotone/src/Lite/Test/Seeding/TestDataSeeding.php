<?php

declare(strict_types=1);

namespace Ecotone\Lite\Test\Seeding;

use Closure;

/**
 * licence Apache-2.0
 */
interface TestDataSeeding
{
    public function seed(Closure $seed): void;
}
