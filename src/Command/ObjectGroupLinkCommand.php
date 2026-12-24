<?php

namespace App\Command;

use App\Entity\Account;
use App\Repository\AccountRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ActionLog\AdminActionJournal;
use App\Service\OwnerGroupService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The panel's «Це той самий власник», from the console: once a витяг proves one person owns
 * both objects (Иван, 24.12.2026). Goes through OwnerGroupService like the panel does.
 * Refuses a partner that already has people linked or sits in another group, because that
 * is a decision about somebody else's household, not a formality.
 *
 *   bin/console object:group-link 410026 310054 --note="з витягу 24.12" --dry-run
 */
#[AsCommand(
    name: 'object:group-link',
    description: 'Put a second object into an owner group, journalled as a panel login',
)]
class ObjectGroupLinkCommand extends Command
{
    public function __construct(
        private AccountRepository $accounts,
        private OwnerGroupService $ownerGroups,
        private ActorContext $actor,
        private AdminActionJournal $journal,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('account', InputArgument::REQUIRED, 'Особовий рахунок of the object the owner already has')
            ->addArgument('partner', InputArgument::REQUIRED, 'Особовий рахунок of the object to add')
            ->addOption('admin', null, InputOption::VALUE_REQUIRED, 'Panel login the change is credited to', 'main_admin')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Why, for the journal', '')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check everything and write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $source = $this->accounts->findOneBy(['account_number' => (string)$input->getArgument('account')]);
        $partner = $this->accounts->findOneBy(['account_number' => (string)$input->getArgument('partner')]);

        if (!$source instanceof Account || !$partner instanceof Account) {
            $io->error('Немає такого особового рахунку.');

            return Command::FAILURE;
        }

        if (!$partner->getUsers()->isEmpty() || ($partner->getOwnerGroupId() !== null && $partner->getOwnerGroupId() !== $source->getOwnerGroupId())) {
            $io->error(sprintf('%s вже має привʼязаних людей або іншу групу — нічого не змінено.', $partner->getAccountNumber()));

            return Command::FAILURE;
        }

        $line = sprintf('%s (%s) + %s (%s)', $source->getAccountNumber(), $source->getPlaceLabel(), $partner->getAccountNumber(), $partner->getPlaceLabel());

        if ($input->getOption('dry-run')) {
            $io->writeln('[dry run] ' . $line);

            return Command::SUCCESS;
        }

        $admin = (string)$input->getOption('admin');
        $this->actor->actAs($admin);
        $error = $this->ownerGroups->link($source, $partner);

        if ($error !== null) {
            $io->error($error);

            return Command::FAILURE;
        }

        $note = trim((string)$input->getOption('note'));
        $this->journal->record([
            'actor' => $admin,
            'kind' => 'manual',
            'summary' => sprintf('Один власник: %s%s', $line, $note !== '' ? ' — ' . $note : ''),
            'target_type' => 'account',
            'target_id' => $partner->getId(),
            'account_id' => $partner->getId(),
        ]);

        $io->writeln($line . ' — одна група ' . $source->getOwnerGroupId());

        return Command::SUCCESS;
    }
}
