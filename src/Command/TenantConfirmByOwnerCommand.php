<?php

namespace App\Command;

use App\Service\TenantConfirmation;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The owner answered outside the bot: confirm the request on his behalf. Sends nothing.
 *
 *   bin/console tenant:confirm 11 --by-owner-reply="«Так», ЛС 25.12 19:27" --dry-run
 */
#[AsCommand(name: 'tenant:confirm', description: 'Confirm a pending tenant/family request on the owner\'s behalf (his reply outside the bot); sends nothing')]
class TenantConfirmByOwnerCommand extends Command
{
    public function __construct(private TenantConfirmation $tenants)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('requestId', InputArgument::REQUIRED, 'Tenant request id')
            ->addOption('by-owner-reply', null, InputOption::VALUE_REQUIRED, 'What the owner answered and where, for the journal')
            ->addOption('admin', null, InputOption::VALUE_REQUIRED, 'Panel login the confirmation is credited to', 'main_admin')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would happen, change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $note = trim((string)$input->getOption('by-owner-reply'));

        if ($note === '') {
            $output->writeln('--by-owner-reply is required.');

            return Command::INVALID;
        }

        $output->writeln($this->tenants->confirmByOwnerReply(
            (int)$input->getArgument('requestId'),
            $note,
            (string)$input->getOption('admin'),
            (bool)$input->getOption('dry-run'),
        ));

        return Command::SUCCESS;
    }
}
