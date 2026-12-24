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
 * Set a resident's ПІБ the way the panel's «ПІБ (з реєстру)» field does — from the витяг,
 * which is the proof (Иван, 24.12.2026); the Telegram name stays as it is. `who` is a
 * Telegram id, or `#<resident id>`. `--account` refuses a person not linked to that object.
 *
 *   bin/console resident:set-name 251768306 "Ворона Ірина Олегівна" --account=210010 --note="з витягу 24.12" --dry-run
 */
#[AsCommand(
    name: 'resident:set-name',
    description: 'Set a resident ПІБ (from the extract), journalled as a panel login',
)]
class ResidentSetNameCommand extends Command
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
            ->addArgument('who', InputArgument::REQUIRED, 'Telegram id, or #<resident id>')
            ->addArgument('name', InputArgument::REQUIRED, 'ПІБ as on the extract')
            ->addOption('account', null, InputOption::VALUE_REQUIRED, 'Особовий рахунок the person must be linked to')
            ->addOption('admin', null, InputOption::VALUE_REQUIRED, 'Panel login the change is credited to', 'main_admin')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Why, for the journal', '')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check everything and write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $who = trim((string)$input->getArgument('who'));
        $name = trim((string)$input->getArgument('name'));

        $user = str_starts_with($who, '#')
            ? $this->users->find((int)substr($who, 1))
            : $this->users->findOneBy(['telegram_id' => $who]);

        if (!$user instanceof TelegramUser || $name === '') {
            $io->error($name === '' ? 'Порожнє ПІБ.' : 'Немає такого мешканця.');

            return Command::FAILURE;
        }

        $account = $user->getAccount();
        $expected = $input->getOption('account');

        if ($expected !== null && (string)$account?->getAccountNumber() !== (string)$expected) {
            $io->error(sprintf('#%d привʼязаний до %s — не до %s. Нічого не змінено.', (int)$user->getId(), $account?->getAccountNumber() ?? 'жодного обʼєкта', $expected));

            return Command::FAILURE;
        }

        $old = $user->getFullName();
        $line = sprintf('#%d %s (%s): ПІБ «%s» → «%s»', (int)$user->getId(), $user->getDisplayName(), $account?->getAccountNumber() ?? '—', $old ?? '—', $name);

        if ($old === $name) {
            $io->writeln($line . ' — вже так, пропущено.');

            return Command::SUCCESS;
        }

        if ($input->getOption('dry-run')) {
            $io->writeln('[dry run] ' . $line);

            return Command::SUCCESS;
        }

        $admin = (string)$input->getOption('admin');
        $this->actor->actAs($admin);
        $user->setFullName($name);
        $this->em->flush();

        $note = trim((string)$input->getOption('note'));
        $this->journal->record([
            'actor' => $admin,
            'kind' => 'manual',
            'summary' => sprintf('%s: ПІБ «%s» → «%s»%s', $account?->getPlaceLabel() ?? '—', $old ?? '—', $name, $note !== '' ? ' — ' . $note : ''),
            'target_type' => 'telegram_user',
            'target_id' => $user->getId(),
            'account_id' => $account?->getId(),
            'user_id' => $user->getId(),
        ]);

        $io->writeln($line);

        return Command::SUCCESS;
    }
}
