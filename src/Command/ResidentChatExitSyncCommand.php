<?php

namespace App\Command;

use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\AdminActionJournal;
use App\Service\AdminTelegramChats;
use App\Service\GuardService;
use App\Service\ResidentChatService;
use App\Service\TelegramUserService;
use Psr\Log\LoggerInterface;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatMemberStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The exit half of the residents' chat gate (Иван, 07.12.2026): once a night, remove from
 * the chat everybody who is no longer linked to a flat.
 *
 * The bot cannot list a chat's members, but nobody gets in without a `telegram_user` row
 * (the join request and the personal link both need one), so the people to look at are
 * the rows without a flat — `TelegramUserService::hasFlat()`, read-only, the same three
 * doors the gate uses. For each of them one `getChatMember`; whoever is inside is kicked
 * (ban + unban via `ResidentChatService::moderate()`), so an ex-owner who buys another
 * flat here can ask again and the gate lets him in.
 *
 * Never touched: the chat's creator and admins (checked on Telegram's answer), the bot,
 * `GUARD_TELEGRAM_IDS` (the gate admits the guard as a muted observer) and
 * `RESIDENT_CHAT_KEEP_TELEGRAM_IDS` — the exceptions live in config, not here.
 *
 * Every removal is a «Журнал дій» row; main_admin gets one summary, only when there is
 * something to say (removed, failed or stopped). More than `--max` people at once is not
 * a night's natural churn but a broken registry or a bug, so then nobody is removed and
 * main_admin is told instead.
 *
 * `--dry-run` asks Telegram and prints the list; no removal, no journal row, no message.
 */
#[AsCommand(
    name: 'resident-chat:exit-sync',
    description: 'Remove from the residents\' chat everybody no longer linked to a flat (nightly)',
)]
class ResidentChatExitSyncCommand extends Command
{
    public const PAUSE_MS = 100;
    public const DEFAULT_MAX = 10;
    public const ACTOR = 'cron:resident-chat:exit-sync';

    public function __construct(
        private Nutgram $bot,
        private ResidentChatService $residentChat,
        private TelegramUserRepository $users,
        private TelegramUserService $telegramUserService,
        private GuardService $guards,
        private AdminActionJournal $journal,
        private AdminTelegramChats $adminChats,
        private LoggerInterface $chatLogger,
        private string $residentChatKeepIds = '',
        private int $pauseMs = self::PAUSE_MS,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show who would be removed; remove, write and send nothing')
            ->addOption('max', null, InputOption::VALUE_REQUIRED, 'Remove nobody if more than this many would go', (string)self::DEFAULT_MAX);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool)$input->getOption('dry-run');
        $max = (int)$input->getOption('max');

        if (!$this->residentChat->isConfigured()) {
            $io->error('RESIDENT_CHAT_ID is empty — there is no chat to sync.');

            return Command::FAILURE;
        }

        $keep = $this->keepIds();
        $checked = 0;
        $unknown = [];
        /** @var TelegramUser[] $outsiders */
        $outsiders = [];

        foreach ($this->users->findBy([], ['id' => 'ASC']) as $user) {
            $telegramId = (string)$user->getTelegramId();

            if (!ctype_digit($telegramId) || in_array($telegramId, $keep, true) || $this->guards->isGuard($user)) {
                continue;
            }

            if ($this->telegramUserService->hasFlat($user)) {
                continue;
            }

            if ($checked++ > 0) {
                usleep($this->pauseMs * 1000);
            }

            $status = $this->memberStatus((int)$telegramId);

            if ($status === null) {
                $unknown[] = $user;
            } elseif ($status === true) {
                $outsiders[] = $user;
            }
        }

        $io->writeln(sprintf('Без квартири перевірено: %d; у чаті без квартири: %d; Telegram не відповів: %d.', $checked, count($outsiders), count($unknown)));

        if ($outsiders !== []) {
            $io->table(['#', 'telegram_id', 'хто', 'телефон'], array_map(
                static fn (TelegramUser $u): array => [$u->getId(), $u->getTelegramId(), self::name($u), $u->getPhoneNumber() ?: '—'],
                $outsiders,
            ));
        }

        if ($dryRun) {
            $io->note('--dry-run: нікого не видалено, нічого не записано і не надіслано.');

            return Command::SUCCESS;
        }

        if (count($outsiders) > $max) {
            $text = sprintf(
                '⚠️ Чат мешканців: нічний звірок знайшов %d людей без квартири (більше за ліміт %d) — нікого не видалено. Перевірте реєстр: resident-chat:exit-sync --dry-run',
                count($outsiders),
                $max,
            );
            $this->chatLogger->warning('exit sync stopped: too many', ['count' => count($outsiders), 'max' => $max]);
            $this->tellAdmin($text);
            // Without the emoji: SymfonyStyle measures widths with \p{…}, which the old PCRE on prod lacks.
            $io->writeln(ltrim(mb_substr($text, 2)));

            return Command::FAILURE;
        }

        $removed = [];
        $failed = [];

        foreach ($outsiders as $user) {
            try {
                $this->residentChat->moderate($this->bot, $user, ResidentChatService::MODERATION_KICK, 'не прив’язаний до жодної квартири', self::ACTOR);
            } catch (\Throwable $t) {
                $failed[] = $user;
                $this->chatLogger->error('exit sync: could not remove: ' . $t->getMessage(), ['telegram_id' => $user->getTelegramId()]);
                continue;
            }

            $removed[] = $user;
            $this->journal->record([
                'actor' => self::ACTOR,
                'target_type' => 'telegram_user',
                'target_id' => $user->getId(),
                'user_id' => $user->getId(),
                'summary' => sprintf(
                    'Чат мешканців: видалено %s (#%d, tg %s) — не прив’язаний до жодної квартири',
                    self::name($user),
                    (int)$user->getId(),
                    $user->getTelegramId(),
                ),
            ]);
        }

        if ($removed !== [] || $failed !== []) {
            $lines = ['🚪 Чат мешканців, нічний звірок: видалено ' . count($removed) . ' (без квартири).'];
            foreach ($removed as $user) {
                $lines[] = '• ' . self::name($user) . ' (#' . $user->getId() . ')';
            }
            if ($failed !== []) {
                $lines[] = '❗ Не вдалося видалити: ' . implode(', ', array_map(static fn (TelegramUser $u): string => self::name($u) . ' (#' . $u->getId() . ')', $failed));
            }
            $this->tellAdmin(implode("\n", $lines));
        }

        $io->success(sprintf('Видалено %d, не вдалося %d.', count($removed), count($failed)));

        return $failed === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /** true inside, false outside, null when Telegram did not say. Admins count as outside: never removed. */
    private function memberStatus(int $telegramId): ?bool
    {
        try {
            $member = $this->bot->getChatMember((int)$this->residentChat->chatId(), $telegramId);
        } catch (\Throwable $t) {
            $this->chatLogger->info('exit sync: getChatMember failed: ' . $t->getMessage(), ['telegram_id' => $telegramId]);

            return null;
        }

        if ($member === null) {
            return null;
        }

        $status = $member->status;
        $status = $status instanceof ChatMemberStatus ? $status : ChatMemberStatus::tryFrom((string)$status);

        return match ($status) {
            ChatMemberStatus::MEMBER => true,
            ChatMemberStatus::RESTRICTED => (bool)($member->is_member ?? false),
            default => false,
        };
    }

    /** @return string[] */
    private function keepIds(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->residentChatKeepIds))));
    }

    private function tellAdmin(string $text): void
    {
        $chat = $this->adminChats->chatFor('main_admin');

        if ($chat === null) {
            $this->chatLogger->warning('exit sync: no main_admin chat in ADMIN_TELEGRAM_CHATS');

            return;
        }

        try {
            $this->bot->sendMessage(text: $text, chat_id: $chat);
        } catch (\Throwable $t) {
            $this->chatLogger->warning('exit sync summary not delivered: ' . $t->getMessage());
        }
    }

    private static function name(TelegramUser $user): string
    {
        $name = trim($user->getFirstName() . ' ' . $user->getLastName());
        $name = $name !== '' ? $name : 'без імені';

        return $user->getUsername() ? $name . ' @' . $user->getUsername() : $name;
    }
}
