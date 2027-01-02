<?php

declare(strict_types=1);

namespace Ecotone\Laravel\Config\PDO;

use Illuminate\Support\Facades\DB;

/**
 * licence Apache-2.0
 */
final class LaravelTransaction
{
    public static function isOpenOn(string $laravelConnectionName): bool
    {
        return DB::connection($laravelConnectionName)->transactionLevel() > 0;
    }
}
