<?php

declare(strict_types=1);

namespace Ecotone\Tempest\Config\PDO;

use Doctrine\DBAL\Driver\AbstractSQLiteDriver;
use Ecotone\Dbal\DbalTransaction\LaravelOrTempestTransactionAwareDriver;
use Ecotone\Tempest\Config\PDO\Concerns\ConnectsThroughTempestConnection;

/**
 * licence Apache-2.0
 */
final class SQLiteDriver extends AbstractSQLiteDriver implements LaravelOrTempestTransactionAwareDriver
{
    use ConnectsThroughTempestConnection;
}
