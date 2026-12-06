<?php

namespace App\Command;

use App\ClientConfig\SecretBox;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:secret:encrypt', description: 'Encrypt a secret (asked hidden) into an enc:v1: value for a client file.')]
final class SecretEncryptCommand extends Command
{
    public function __construct(private readonly SecretBox $box)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $plain = (string) (new SymfonyStyle($input, $output))->askHidden('Segredo');
        $output->writeln($this->box->encrypt($plain));

        return Command::SUCCESS;
    }
}
