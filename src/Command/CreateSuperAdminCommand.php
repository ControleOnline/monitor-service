<?php

namespace App\Command;

use App\Setup\AdminInstaller;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:user:create-super-admin', description: 'Create a super-admin user (password asked interactively).')]
final class CreateSuperAdminCommand extends Command
{
    public function __construct(private readonly AdminInstaller $installer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED)->addArgument('name', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $password = (string) $io->askHidden('Senha (mínimo 12 caracteres)');

        $errors = $this->installer->createSuperAdmin($input->getArgument('email'), $input->getArgument('name'), $password);
        if ($errors) {
            $io->error($errors);

            return Command::FAILURE;
        }
        $io->success('Super-admin criado.');

        return Command::SUCCESS;
    }
}
