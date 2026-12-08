<?php

declare(strict_types=1);

namespace App\Storage;

use Ecotone\Api\Dbal\DbalConnectionFactory;

final class InternalDatabaseConnectionFactory extends DbalConnectionFactory
{
    public function __construct(string $dsn)
    {
        parent::__construct(['dsn' => $dsn, 'connection' => ['driverClass' => InternalDatabaseDriver::class]]);
    }
}
