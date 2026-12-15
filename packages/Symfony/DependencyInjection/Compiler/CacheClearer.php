<?php

namespace Ecotone\SymfonyBundle\DependencyInjection\Compiler;

use Ecotone\Messaging\Config\ServiceCacheConfiguration;
use Ecotone\SymfonyContainer\DumpedContainerDirectory;
use Symfony\Component\HttpKernel\CacheClearer\CacheClearerInterface;

/**
 * licence Apache-2.0
 */
class CacheClearer implements CacheClearerInterface
{
    public function __construct(
        private ServiceCacheConfiguration $serviceCacheConfiguration
    ) {
    }

    public function isOptional(): bool
    {
        return true;
    }

    /**
     * Clears any caches necessary.
     */
    public function clear(string $cacheDir): void
    {
        $ecotoneDirectory = $this->serviceCacheConfiguration->getPath();
        (new DumpedContainerDirectory($ecotoneDirectory))->clearKeepingContainerLoadable();
        RunningContainersKeeper::putBackWhenProcessEnds($ecotoneDirectory);
        (new DumpedContainerDirectory(ServiceCacheConfiguration::defaultCachePath() . DIRECTORY_SEPARATOR . 'ecotone'))->clear();
    }
}
