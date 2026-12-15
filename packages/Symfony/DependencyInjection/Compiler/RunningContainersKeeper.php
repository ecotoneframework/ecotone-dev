<?php

declare(strict_types=1);

namespace Ecotone\SymfonyBundle\DependencyInjection\Compiler;

use const DIRECTORY_SEPARATOR;

use Ecotone\SymfonyContainer\DumpedContainerDirectory;
use Symfony\Component\Filesystem\Filesystem;

/**
 * licence Apache-2.0
 * @internal
 */
final class RunningContainersKeeper
{
    public static function putBackWhenProcessEnds(string $ecotoneDirectory): void
    {
        $buildDirectory = dirname($ecotoneDirectory);
        $setAsideDirectory = dirname($buildDirectory) . DIRECTORY_SEPARATOR . '.ecotone_' . basename($buildDirectory) . '_' . bin2hex(random_bytes(6));
        (new DumpedContainerDirectory($ecotoneDirectory))->copyContainersTo($setAsideDirectory);

        $clearingProcess = getmypid();
        register_shutdown_function(static function () use ($clearingProcess, $buildDirectory, $ecotoneDirectory, $setAsideDirectory): void {
            if (getmypid() !== $clearingProcess) {
                return;
            }
            if (is_dir($buildDirectory)) {
                (new DumpedContainerDirectory($setAsideDirectory))->copyContainersTo($ecotoneDirectory);
            }
            (new Filesystem())->remove($setAsideDirectory);
        });
    }
}
