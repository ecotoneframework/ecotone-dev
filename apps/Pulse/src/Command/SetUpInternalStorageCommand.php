<?php

declare(strict_types=1);

namespace App\Command;

use App\Storage\InternalDatabase;
use App\Storage\InternalTables;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'ecotone:pulse:setup', description: 'Creates the tables Pulse keeps its own state in, in the PostgreSQL database of PULSE_INTERNAL_DATABASE_DSN')]
final class SetUpInternalStorageCommand extends Command
{
    public function __construct(
        private readonly InternalDatabase $database,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $connection = $this->database->connection();
        $database = (string) $connection->fetchOne('SELECT current_database()');
        $missingBefore = InternalTables::missingOn($connection);
        foreach (InternalTables::createStatements() as $statement) {
            $connection->executeStatement($statement);
        }
        $created = count($missingBefore) - count(InternalTables::missingOn($connection));
        $output->writeln($created === 0
            ? sprintf('Pulse internal database "%s" is already set up, nothing changed.', $database)
            : sprintf('Pulse internal database "%s": created %d tables for the snapshots, queries and heartbeats Pulse keeps. Running ecotone:pulse:setup again changes nothing.', $database, $created));
        $output->writeln(sprintf('PostgreSQL runs with lock_timeout=%s, so a statement waiting for a lock another process holds fails instead of stopping Pulse.', $connection->fetchOne('SHOW lock_timeout')));
        $output->writeln('Next: run ecotone:pulse:reply-channels and start one ecotone:run consumer for each channel it prints.');

        return Command::SUCCESS;
    }
}
