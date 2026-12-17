<?php

namespace Ecotone\Laravel;

use Ecotone\Messaging\Config\ServiceCacheConfiguration;
use Ecotone\SymfonyContainer\DumpedContainerDirectory;

/**
 * licence Apache-2.0
 */
class EcotoneCacheClear
{
    public static function clearEcotoneCacheDirectories(string $storagePath): void
    {
        (new DumpedContainerDirectory($storagePath . DIRECTORY_SEPARATOR . 'ecotone'))->clear();
        (new DumpedContainerDirectory(ServiceCacheConfiguration::defaultCachePath() . DIRECTORY_SEPARATOR . 'ecotone'))->clear();
    }
}
