<?php

declare(strict_types=1);

namespace App\Command;

use App\Settings\PulseSettings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'ecotone:pulse:reply-channels', description: 'Prints, one per line, the reply channel Pulse consumes on every connection')]
final class ListReplyChannelsCommand extends Command
{
    public function __construct(private readonly PulseSettings $settings)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $guide = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : null;
        $guide?->writeln('Pulse reads the answers of the services from these reply channels, one per connection. Start one consumer for each:');
        foreach ($this->settings->connections as $connection) {
            $channel = PulseSettings::replyChannelName($connection, $this->settings->channel);
            $output->writeln($channel);
            $guide?->writeln(sprintf('  connection %s (%s), start its consumer with: php bin/console ecotone:run %s', $connection->name, strtolower($connection->transport->name), $channel));
        }

        return Command::SUCCESS;
    }
}
