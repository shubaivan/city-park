<?php

namespace App\Command;

use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ActionLog\AdminActionJournal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Set a resident's role the way the panel's «Роль» field does, for requests that arrive by
 * message: the change is journalled under the panel login it is done for, with a note.
 * `--account` refuses when the person is not linked to the object they named.
 *
 *   bin/console resident:set-role 251768306 owner --account=210010 --note="за зверненням у Telegram 24.12" --dry-run
 */
#[AsCommand(
    name: 'resident:set-role',
    description: 'Set a resident role (owner|family|tenant|none) by Telegram id, journalled as a panel login',
)]
class ResidentSetRoleCommand extends Command
{
    public function __construct(
        private TelegramUserRepository $users,
        private EntityManagerInterface $em,
        private ActorContext $actor,
        private AdminActionJournal $journal,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('telegramId', InputArgument::REQUIRED, 'Telegram id of the resident')
            ->addArgument('role', InputArgument::REQUIRED, 'owner, family, tenant or none')
            ->addOption('account', null, InputOption::VALUE_REQUIRED, 'Особовий рахунок the person must be linked to')
            ->addOption('admin', null, InputOption::VALUE_REQUIRED, 'Panel login the change is credited to', 'main_admin')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Why, for the journal', '')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check everything and write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $role = (string)$input->getArgument('role');
        $role = $role === 'none' ? null : $role;

        if ($role !== null && !isset(TelegramUser::ROLES[$role])) {
            $io->error('Роль: owner, family, tenant або none.');

            return Command::FAILURE;
        }

        $user = $this->users->findOneBy(['telegram_id' => (string)$input->getArgument('telegramId')]);

        if (!$user instanceof TelegramUser) {
            $io->error('Немає мешканця з таким Telegram id.');

            return Command::FAILURE;
        }

        $account = $user->getAccount();
        $expected = $input->getOption('account');

        if ($account === null || ($expected !== null && (string)$account->getAccountNumber() !== (string)$expected)) {
            $io->error(sprintf(
                '#%d %s привʼязаний до %s — не до %s. Нічого не змінено.',
                (int)$user->getId(),
                $user->getDisplayName(),
                $account?->getAccountNumber() ?? 'жодного обʼєкта',
                $expected ?? 'обʼєкта',
            ));

            return Command::FAILURE;
        }

        $old = $user->getRoleLabel();
        $new = TelegramUser::ROLES[(string)$role] ?? 'Не вказано';
        $line = sprintf('#%d %s, %s (%s): %s → %s', (int)$user->getId(), $user->getDisplayName(), $account->getPlaceLabel(), $account->getAccountNumber(), $old, $new);

        if ($user->getRole() === $role) {
            $io->writeln($line . ' — вже так, пропущено.');

            return Command::SUCCESS;
        }

        if ($input->getOption('dry-run')) {
            $io->writeln('[dry run] ' . $line);

            return Command::SUCCESS;
        }

        $admin = (string)$input->getOption('admin');
        $this->actor->actAs($admin);
        $user->setRole($role);
        $this->em->flush();

        $note = trim((string)$input->getOption('note'));
        $this->journal->record([
            'actor' => $admin,
            'kind' => 'manual',
            'summary' => sprintf('%s: роль %s → %s%s', $account->getPlaceLabel(), mb_strtolower($old), mb_strtolower($new), $note !== '' ? ' — ' . $note : ''),
            'target_type' => 'telegram_user',
            'target_id' => $user->getId(),
            'account_id' => $account->getId(),
            'user_id' => $user->getId(),
        ]);

        $io->writeln($line);

        return Command::SUCCESS;
    }
}
