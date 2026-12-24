<?php

namespace App\Telegram\Household\Command;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\OwnerGroupService;
use App\Service\OsbbContacts;
use App\Service\ResidentUnlink;
use App\Service\TelegramUserService;
use App\Telegram\Start\Command\StartCommand;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «👥 Мешканці об'єкта» — who is linked to the reader's object, and for the owner a way to
 * take somebody off it: the tenant he no longer rents to, a family member who moved out.
 *
 * Removing only. Adding a person stays the accountant's work in the panel (Иван,
 * 24.12.2026) — the bot never links anybody, so this cannot become a way into the chat.
 * Only role «Власник» removes, never another owner and never himself, and every press is
 * checked again on the server: a button can be replayed after roles changed.
 */
class HouseholdCommand
{
    public const MENU_CALLBACK = 'people:list';
    public const ASK_PREFIX = 'people:rm:';
    public const DO_PREFIX = 'people:ok:';

    public function __construct(
        private TelegramUserService $telegramUserService,
        private TelegramUserRepository $users,
        private OwnerGroupService $ownerGroups,
        private ResidentUnlink $unlink,
    ) {
    }

    public function __invoke(Nutgram $bot): void
    {
        $bot->isCallbackQuery() && $bot->answerCallbackQuery();

        $data = $bot->isCallbackQuery() ? (string)($bot->callbackQuery()->data ?? '') : '';
        $me = $this->currentUser();
        $account = $me ? $this->telegramUserService->resolveAccount($me) : null;

        if (!$me instanceof TelegramUser || !$account instanceof Account) {
            $bot->sendMessage(
                text: "👥 <b>Мешканці об'єкта</b>\n\nСпершу підтвердіть номер телефону: /phone",
                parse_mode: ParseMode::HTML,
                reply_markup: InlineKeyboardMarkup::make()->addRow(StartCommand::homeButton()),
            );

            return;
        }

        if (str_starts_with($data, self::ASK_PREFIX) || str_starts_with($data, self::DO_PREFIX)) {
            $confirmed = str_starts_with($data, self::DO_PREFIX);
            $targetId = (int)substr($data, strlen($confirmed ? self::DO_PREFIX : self::ASK_PREFIX));
            $target = $this->users->find($targetId);

            if (!$target instanceof TelegramUser || !$this->mayRemove($me, $account, $target)) {
                $this->list($bot, $me, $account, '⚠️ Цю людину ви відвʼязати не можете.');

                return;
            }

            $confirmed ? $this->remove($bot, $me, $account, $target) : $this->ask($bot, $target);

            return;
        }

        $this->list($bot, $me, $account);
    }

    /**
     * The objects the owner speaks for: his own and the rest of its owner group.
     *
     * @return Account[]
     */
    public function objectsOf(TelegramUser $me, Account $account): array
    {
        return $me->getRole() === TelegramUser::ROLE_OWNER
            ? [$account, ...$this->ownerGroups->siblings($account)]
            : [$account];
    }

    public function mayRemove(TelegramUser $me, Account $account, TelegramUser $target): bool
    {
        if ($me->getRole() !== TelegramUser::ROLE_OWNER
            || $target->getId() === $me->getId()
            || $target->getRole() === TelegramUser::ROLE_OWNER
        ) {
            return false;
        }

        $targetAccount = $target->getAccount();

        foreach ($this->objectsOf($me, $account) as $object) {
            if ($targetAccount instanceof Account && $targetAccount->getId() === $object->getId()) {
                return true;
            }
        }

        return false;
    }

    private function list(Nutgram $bot, TelegramUser $me, Account $account, string $notice = ''): void
    {
        $objects = $this->objectsOf($me, $account);
        $people = $this->users->linkedTo(array_map(static fn (Account $a): int => (int)$a->getId(), $objects));
        $markup = InlineKeyboardMarkup::make();
        $lines = [];

        foreach ($people as $person) {
            $lines[] = sprintf(
                '• %s — %s%s%s',
                self::esc($person->getDisplayName()),
                self::esc($person->getRoleLabel()),
                count($objects) > 1 ? ', ' . self::esc((string)$person->getAccount()?->getPlaceLabel()) : '',
                $person->getId() === $me->getId() ? ' (ви)' : '',
            );

            if ($this->mayRemove($me, $account, $person)) {
                $markup->addRow(InlineKeyboardButton::make(
                    '➖ Відвʼязати: ' . $person->getDisplayName(),
                    callback_data: self::ASK_PREFIX . $person->getId(),
                ));
            }
        }

        $markup->addRow(StartCommand::homeButton());

        $bot->sendMessage(
            text: ($notice !== '' ? $notice . "\n\n" : '')
                . "👥 <b>Мешканці об'єкта</b>\n\n"
                . implode("\n", $lines)
                . "\n\n"
                . ($me->getRole() === TelegramUser::ROLE_OWNER
                    ? '<i>Ви можете відвʼязати орендаря чи члена сімʼї, який тут більше не живе. Щоб додати людину, ' . OsbbContacts::VERIFY . '.</i>'
                    : '<i>Відвʼязати людину може власник. Щоб додати, ' . OsbbContacts::VERIFY . '.</i>'),
            parse_mode: ParseMode::HTML,
            reply_markup: $markup,
        );
    }

    private function ask(Nutgram $bot, TelegramUser $target): void
    {
        $bot->sendMessage(
            text: sprintf(
                "Відвʼязати <b>%s</b> від <b>%s</b>?\n\n"
                    . 'Людина більше не зможе користуватися ботом як мешканець і буде видалена з чату мешканців. '
                    . 'Повернути привʼязку можна лише через ' . OsbbContacts::VERIFY_LINK . '.',
                self::esc($target->getDisplayName()),
                self::esc((string)$target->getAccount()?->getPlaceLabel()),
            ),
            parse_mode: ParseMode::HTML,
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ Так, відвʼязати', callback_data: self::DO_PREFIX . $target->getId()))
                ->addRow(InlineKeyboardButton::make('⬅️ Ні, назад', callback_data: self::MENU_CALLBACK)),
        );
    }

    private function remove(Nutgram $bot, TelegramUser $me, Account $account, TelegramUser $target): void
    {
        $place = (string)$target->getAccount()?->getPlaceLabel();
        $kicked = $this->unlink->unlink($bot, $target, sprintf('відвʼязав власник %s у боті', $me->getDisplayName()));

        // Somebody kicked from the chat has just been told, with the reason; one message is enough.
        if (!$kicked) {
            try {
                $bot->sendMessage(
                    text: sprintf(ResidentUnlink::OWNER_NOTICE, htmlspecialchars($place, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
                    chat_id: (int)$target->getChatId(),
                    parse_mode: ParseMode::HTML,
                );
            } catch (\Throwable) {
                // They may have blocked the bot; the unlink stands either way.
            }
        }

        $this->list($bot, $me, $account, sprintf('✅ %s відвʼязано.', self::esc($target->getDisplayName())));
    }

    private function currentUser(): ?TelegramUser
    {
        try {
            return $this->telegramUserService->getCurrentUser();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
