<?php

declare(strict_types=1);

namespace Ecotone\Tempest;

use const DIRECTORY_SEPARATOR;

use Ecotone\SymfonyContainer\DumpedContainerDirectory;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;

/**
 * licence Apache-2.0
 */
final class EcotoneCacheClearCommand
{
    public function __construct(private readonly Console $console)
    {
    }

    #[ConsoleCommand(name: 'ecotone:cache:clear')]
    public function __invoke(): void
    {
        (new DumpedContainerDirectory(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ecotone_tempest'))->clear();

        $this->console->writeln('Ecotone cache cleared.');
    }
}
