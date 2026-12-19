<?php

namespace App\Service;

use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\AdminActionJournal;
use Psr\Log\LoggerInterface;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;

/**
 * The exit half of the gate (Иван, 19.12.2026).
 *
 * `mayJoin()` decides who gets in; nothing used to decide who stays. Somebody the accountant
 * unlinks — a sold flat, a wrong link put right — kept reading the house chat for as long
 * as they liked. Once a night every bot user who no longer passes `mayJoin()` is looked up
 * in the chat, and those still inside are kicked: ban + unban, so the gate lets them back
 * the day they are linked again.
 *
 * Only people without an особовий рахунок are asked about: a linked user passes by
 * definition, and that keeps the night to a few hundred getChatMember calls. Admins and the
 * creator are never touched. Somebody added to the group by hand who never opened the bot
 * is invisible here — the Bot API has no member list — which is why only the creator may
 * add people.
 *
 * More than `limit` outsiders in one night is read as a broken import or a mass unlink,
 * not as that many people moving out: nobody is removed and main_admin is told instead.
 */
class ResidentChatSweep
{
    public const DEFAULT_LIMIT = 5;
    public const REASON = 'немає прив’язки до особового рахунку ОСББ';

    public const GOODBYE = "👋 <b>Вас видалено з чату мешканців ЖК</b>\n\n"
        . "Ваш Telegram більше не прив’язаний до жодного об’єкта нерухомості ОСББ, а чат — тільки для мешканців. До побачення.\n\n"
        . '<i>Якщо це помилка — зверніться до бухгалтера ОСББ: після прив’язки бот знову пустить вас до чату.</i>';

    public function __construct(
        private ResidentChatService $residentChat,
        private TelegramUserRepository $users,
        private AdminActionJournal $journal,
        private AdminTelegramChats $adminChats,
        private LoggerInterface $chatLogger,
        private int $pauseMicroseconds = 50000,
    ) {}

    /**
     * @return array{checked: int, unknown: int, outsiders: list<TelegramUser>, removed: list<TelegramUser>, failed: list<TelegramUser>, held: bool}
     */
    public function run(Nutgram $bot, bool $dryRun, int $limit = self::DEFAULT_LIMIT): array
    {
        $result = ['checked' => 0, 'unknown' => 0, 'outsiders' => [], 'removed' => [], 'failed' => [], 'held' => false];

        if (!$this->residentChat->isConfigured()) {
            throw new \RuntimeException('Чат мешканців не налаштований.');
        }

        $admins = $this->adminIds($bot);

        foreach ($this->users->findUnlinkedWithTelegram() as $user) {
            if ($this->residentChat->mayJoin($user) || isset($admins[(string)$user->getTelegramId()])) {
                continue;
            }

            ++$result['checked'];
            $member = $this->residentChat->isMember($bot, $user);
            usleep($this->pauseMicroseconds);

            if ($member === null) {
                ++$result['unknown'];
            } elseif ($member) {
                $result['outsiders'][] = $user;
            }
        }

        if (count($result['outsiders']) > $limit) {
            $result['held'] = true;
            $this->tellAdmin($bot, sprintf(
                "⚠️ Чат мешканців: за ніч знайшлося %d учасників без прив’язки до особового рахунку — більше за поріг %d. Нікого не видалено: схоже на збій імпорту або масову відв’язку, перевірте.\n\n%s",
                count($result['outsiders']),
                $limit,
                $this->listing($result['outsiders']),
            ));
            $this->chatLogger->warning('resident chat sweep held', ['outsiders' => count($result['outsiders']), 'limit' => $limit]);

            return $result;
        }

        if ($dryRun || $result['outsiders'] === []) {
            return $result;
        }

        foreach ($result['outsiders'] as $user) {
            try {
                $this->residentChat->moderate($bot, $user, ResidentChatService::MODERATION_KICK, self::REASON, 'cron:sweep');
                $this->sayGoodbye($bot, $user);
                $result['removed'][] = $user;
            } catch (\Throwable $t) {
                $this->chatLogger->error('resident chat sweep: kick failed: ' . $t->getMessage(), ['user_id' => $user->getId()]);
                $result['failed'][] = $user;
            }
        }

        $summary = sprintf('Чат мешканців: нічна перевірка видалила %d без прив’язки до особового рахунку', count($result['removed']))
            . ($result['failed'] !== [] ? sprintf(', не вдалося видалити %d', count($result['failed'])) : '');

        $this->journal->record([
            'summary' => $summary,
            'actor' => 'cron:sweep',
            'target_type' => 'resident_chat',
        ]);

        $this->tellAdmin($bot, '🧹 ' . $summary . ".\n\n" . $this->listing([...$result['removed'], ...$result['failed']]));

        return $result;
    }

    /** @return array<string, true> */
    private function adminIds(Nutgram $bot): array
    {
        $ids = [];

        foreach ($bot->getChatAdministrators($this->residentChat->chatId()) ?? [] as $admin) {
            $ids[(string)$admin->user->id] = true;
        }

        return $ids;
    }

    /** @param list<TelegramUser> $users */
    private function listing(array $users): string
    {
        return implode("\n", array_map(
            static fn (TelegramUser $u): string => sprintf(
                '• #%d %s · tg %s',
                (int)$u->getId(),
                $u->getDisplayName(),
                (string)$u->getTelegramId(),
            ),
            $users,
        ));
    }

    /** Never fatal: a resident who blocked the bot is still removed. */
    private function sayGoodbye(Nutgram $bot, TelegramUser $user): void
    {
        try {
            $bot->sendMessage(text: self::GOODBYE, chat_id: (int)($user->getChatId() ?: $user->getTelegramId()), parse_mode: ParseMode::HTML);
        } catch (\Throwable $t) {
            $this->chatLogger->info('resident chat sweep: goodbye not delivered: ' . $t->getMessage(), ['user_id' => $user->getId()]);
        }
    }

    private function tellAdmin(Nutgram $bot, string $text): void
    {
        $admin = $this->adminChats->chatFor('main_admin');

        if ($admin === null) {
            $this->chatLogger->warning('resident chat sweep: no main_admin chat in ADMIN_TELEGRAM_CHATS');

            return;
        }

        try {
            $bot->sendMessage(text: $text, chat_id: $admin);
        } catch (\Throwable $t) {
            $this->chatLogger->warning('resident chat sweep: admin notice not delivered: ' . $t->getMessage());
        }
    }
}
