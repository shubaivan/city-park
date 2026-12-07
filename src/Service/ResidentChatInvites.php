<?php

namespace App\Service;

use App\Entity\TelegramUser;
use App\Service\ActionLog\AdminActionJournal;
use Psr\Log\LoggerInterface;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatMemberStatus;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatInviteLink;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMember;
use SergiX44\Nutgram\Telegram\Types\Chat\ChatMemberUpdated;

/**
 * A personal door into the residents' chat (Иван, 07.12.2026).
 *
 * The shared link opens a join request, and Telegram shows «заявку надіслано, очікуйте»
 * even though the bot approves it in a third of a second — residents tapped twice and
 * thought the gate was slow. A verified resident now gets a link of their own, made on
 * the tap: one person, ten minutes, no request, so the first tap opens the chat.
 *
 * The gate moves from the join request to the join itself: the link's name carries the
 * telegram id it was made for, and when somebody comes in through it, the bot checks it
 * was that person. Anybody else is removed (ban + unban, so they may still ask the
 * ordinary way), the link revoked, a «Журнал дій» row written and main_admin told. The
 * link is revoked after a rightful use too, so it opens nothing twice.
 *
 * Unverified people, and the muted guard (whose join must go through the request so the
 * mute follows the approval), keep the shared join-request link. So does everyone when
 * Telegram refuses to make a link — never worse than before.
 */
class ResidentChatInvites
{
    public const NAME_PREFIX = 'cp-u';
    public const TTL_SECONDS = 600;

    public function __construct(
        private ResidentChatService $residentChat,
        private TelegramUserService $telegramUserService,
        private AdminActionJournal $journal,
        private AdminTelegramChats $adminChats,
        private LoggerInterface $chatLogger,
    ) {}

    /** A one-person link for a verified resident, or null for «use the shared link». */
    public function personalLink(Nutgram $bot, TelegramUser $user): ?string
    {
        $telegramId = (string)$user->getTelegramId();

        if (!$this->residentChat->isConfigured() || !ctype_digit($telegramId)) {
            return null;
        }

        if ($this->telegramUserService->resolveAccount($user) === null) {
            return null;
        }

        try {
            $link = $bot->createChatInviteLink(
                chat_id: $this->residentChat->chatId(),
                name: self::NAME_PREFIX . $telegramId,
                expire_date: time() + self::TTL_SECONDS,
                member_limit: 1,
                creates_join_request: false,
            );
        } catch (\Throwable $t) {
            $this->chatLogger->warning('personal invite link failed: ' . $t->getMessage(), [
                'telegram_id' => $telegramId,
            ]);

            return null;
        }

        if (!$link instanceof ChatInviteLink || $link->invite_link === '') {
            return null;
        }

        $this->chatLogger->info('personal invite link created', [
            'telegram_id' => $telegramId,
            'user_id' => $user->getId(),
        ]);

        return $link->invite_link;
    }

    /** The telegram id a link was made for, or null when it is not one of ours. */
    public static function intendedFor(?ChatInviteLink $link): ?string
    {
        if ($link === null || $link->name === null) {
            return null;
        }

        return preg_match('/^' . preg_quote(self::NAME_PREFIX, '/') . '(\d+)$/', $link->name, $m) === 1 ? $m[1] : null;
    }

    /** Somebody came in through one of our personal links: was it the right person? */
    public function handleChatMember(Nutgram $bot, ChatMemberUpdated $update): void
    {
        if ((string)$update->chat->id !== $this->residentChat->chatId()) {
            return;
        }

        $intended = self::intendedFor($update->invite_link);

        if ($intended === null || !self::isJoin($update)) {
            return;
        }

        $joined = (string)$update->new_chat_member->user->id;

        $this->revoke($bot, $update->invite_link);

        if ($joined === $intended) {
            $this->chatLogger->info('resident chat: joined via personal link', ['telegram_id' => $joined]);

            return;
        }

        try {
            $bot->banChatMember($update->chat->id, (int)$joined);
            $bot->unbanChatMember($update->chat->id, (int)$joined, only_if_banned: true);
            $removed = true;
        } catch (\Throwable $t) {
            $removed = false;
            $this->chatLogger->error('resident chat: could not remove a stranger: ' . $t->getMessage(), [
                'telegram_id' => $joined,
            ]);
        }

        $who = trim(($update->new_chat_member->user->first_name ?? '') . ' ' . ($update->new_chat_member->user->last_name ?? ''));
        $username = $update->new_chat_member->user->username;
        $summary = sprintf(
            'Чат мешканців: вхід за чужим особистим посиланням (зроблене для tg %s) — %s%s (tg %s) %s',
            $intended,
            $who !== '' ? $who : 'без імені',
            $username ? ' @' . $username : '',
            $joined,
            $removed ? 'видалено з чату' : 'НЕ вдалося видалити — перевірте чат',
        );

        $this->chatLogger->warning('resident chat: stranger via personal link', [
            'intended' => $intended,
            'joined' => $joined,
            'removed' => $removed,
        ]);

        $this->journal->record([
            'summary' => $summary,
            'actor' => 'bot:' . $joined,
            'target_type' => 'resident_chat',
        ]);

        $admin = $this->adminChats->chatFor('main_admin');

        if ($admin === null) {
            $this->chatLogger->warning('stranger alert: no main_admin chat in ADMIN_TELEGRAM_CHATS');
        } else {
            try {
                $bot->sendMessage(text: '⚠️ ' . $summary, chat_id: $admin);
            } catch (\Throwable $t) {
                $this->chatLogger->warning('stranger alert not delivered: ' . $t->getMessage());
            }
        }
    }

    private function revoke(Nutgram $bot, ChatInviteLink $link): void
    {
        try {
            $bot->revokeChatInviteLink($this->residentChat->chatId(), $link->invite_link);
        } catch (\Throwable $t) {
            // It expires in ten minutes and holds one person anyway.
            $this->chatLogger->info('personal invite link not revoked: ' . $t->getMessage());
        }
    }

    private static function isJoin(ChatMemberUpdated $update): bool
    {
        return !self::isInside($update->old_chat_member) && self::isInside($update->new_chat_member);
    }

    private static function isInside(ChatMember $member): bool
    {
        $status = $member->status;
        $status = $status instanceof ChatMemberStatus ? $status : ChatMemberStatus::tryFrom((string)$status);

        return match ($status) {
            ChatMemberStatus::CREATOR, ChatMemberStatus::ADMINISTRATOR, ChatMemberStatus::MEMBER => true,
            ChatMemberStatus::RESTRICTED => (bool)($member->is_member ?? false),
            default => false,
        };
    }
}
