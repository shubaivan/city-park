<?php

namespace App\Command;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\AccountRepository;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\ActorContext;
use App\Service\ActionLog\AdminActionJournal;
use App\Service\ResidentChatInvites;
use Doctrine\ORM\EntityManagerInterface;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Link a verified person to an object (витяг + паспорт, 24.12.2026): the panel's
 * «Прив’язати / перенести» write — account and role, journalled as `--admin` — then the
 * person is told, with a personal link into the residents' chat.
 *
 *   bin/console resident:link 256456538 --account=525110 --role=owner --move --note="витяг 24.12" --dry-run
 */
#[AsCommand(name: 'resident:link', description: 'Link a verified person to an object with a role, journalled as a panel login')]
class ResidentLinkCommand extends Command
{
    public function __construct(
        private TelegramUserRepository $users,
        private AccountRepository $accounts,
        private EntityManagerInterface $em,
        private ActorContext $actor,
        private AdminActionJournal $journal,
        private ResidentChatInvites $invites,
        private Nutgram $bot,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('telegramId', InputArgument::REQUIRED, 'Telegram id of the person')
            ->addOption('account', null, InputOption::VALUE_REQUIRED, 'Особовий рахунок to link to')
            ->addOption('role', null, InputOption::VALUE_REQUIRED, 'owner|family|tenant')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Why, for the journal')
            ->addOption('move', null, InputOption::VALUE_NONE, 'Allow moving somebody already linked to another object')
            ->addOption('quiet-person', null, InputOption::VALUE_NONE, 'Do not message the person')
            ->addOption('admin', null, InputOption::VALUE_REQUIRED, 'Panel login the change is credited to', 'main_admin')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check everything and change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $role = (string)$input->getOption('role');
        $note = trim((string)$input->getOption('note'));
        $person = $this->users->findOneBy(['telegram_id' => (string)$input->getArgument('telegramId')]);
        $target = $this->accounts->findOneBy(['account_number' => (string)$input->getOption('account')]);

        $error = match (true) {
            !$person instanceof TelegramUser => 'Немає такого мешканця.',
            !$target instanceof Account => 'Немає такого особового рахунку (--account).',
            !isset(TelegramUser::ROLES[$role]) => '--role: owner|family|tenant.',
            $note === '' => 'Потрібна --note.',
            $person->getAccount()?->getId() === $target->getId() => 'Вже привʼязаний до цього обʼєкта — нічого не змінено.',
            $person->getAccount() !== null && !$input->getOption('move') => sprintf('Привʼязаний до %s. Щоб перенести, додайте --move. Нічого не змінено.', $person->getAccount()->getAccountNumber()),
            default => null,
        };

        if ($error !== null) {
            $io->error($error);

            return Command::FAILURE;
        }

        $from = $person->getAccount();
        $line = sprintf('#%d %s: %s → %s (%s), роль %s', (int)$person->getId(), $person->getDisplayName(), $from?->getAccountNumber() ?? '—', $target->getAccountNumber(), $target->getPlaceLabel(), TelegramUser::ROLES[$role]);

        if ($input->getOption('dry-run')) {
            $io->writeln('[dry run] ' . $line);

            return Command::SUCCESS;
        }

        $admin = (string)$input->getOption('admin');
        $this->actor->actAs($admin);
        $person->setAccount($target)->setRole($role);
        $this->em->flush();

        $this->journal->record([
            'actor' => $admin,
            'kind' => 'manual',
            'summary' => sprintf('%s: привʼязано %s як «%s»%s — %s', $target->getPlaceLabel(), $person->getDisplayName(), TelegramUser::ROLES[$role], $from !== null ? ' (з ' . $from->getPlaceLabel() . ')' : '', $note),
            'target_type' => 'telegram_user',
            'target_id' => $person->getId(),
            'account_id' => $target->getId(),
            'user_id' => $person->getId(),
        ]);

        if (!$input->getOption('quiet-person')) {
            $this->tell($person, $target, $role);
        }

        $io->writeln($line);

        return Command::SUCCESS;
    }

    private function tell(TelegramUser $person, Account $target, string $role): void
    {
        $link = null;

        try {
            $link = $this->invites->personalLink($this->bot, $person);
        } catch (\Throwable) {
        }

        try {
            $this->bot->sendMessage(
                text: sprintf(
                    '✅ Вас привʼязано до <b>%s</b>. Ви — <b>%s</b>. Тепер вам відкриті можливості мешканця ЖК — натисніть /start.',
                    htmlspecialchars($target->getPlaceLabel(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    mb_strtolower(TelegramUser::ROLES[$role]),
                ) . ($link !== null ? "\n\nВхід до чату мешканців: <a href=\"" . htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">приєднатися</a>' : ''),
                chat_id: (int)$person->getChatId(),
                parse_mode: ParseMode::HTML,
                disable_web_page_preview: true,
            );
        } catch (\Throwable) {
        }
    }
}
