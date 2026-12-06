<?php

namespace App\Command;

use App\ClientConfig\SecretBox;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:secret:generate-key', description: 'Print a new MONITOR_SECRET_KEY value (put it in .env.local, never in git).')]
final class SecretGenerateKeyCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(SecretBox::generateKey());

        return Command::SUCCESS;
    }
}
