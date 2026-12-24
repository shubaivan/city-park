<?php

namespace App\Telegram\ApprovePhone\Service;

use App\Entity\TelegramUser;
use Doctrine\ORM\EntityManagerInterface;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\KeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardRemove;

/**
 * The «поділитися номером» reply keyboard: offered to somebody the bot cannot recognise,
 * taken away once it can. Telegram removes a reply keyboard only with a message that says
 * so, and the menu is an inline-keyboard message that cannot carry both — hence a short
 * message that removes it and is deleted at once, once per person.
 */
class ContactKeyboard
{
    public const SHARE_LABEL = '📱 Поділитися номером телефону';

    public function __construct(private EntityManagerInterface $em) {}

    public function offer(?TelegramUser $user): ReplyKeyboardMarkup
    {
        if ($user instanceof TelegramUser && !$user->isContactKeyboardOpen()) {
            $user->setContactKeyboardOpen(true);
            $this->em->flush();
        }

        return ReplyKeyboardMarkup::make(one_time_keyboard: true, resize_keyboard: true)
            ->addRow(KeyboardButton::make(self::SHARE_LABEL, true));
    }

    /** After a message that itself carried ReplyKeyboardRemove. */
    public function removed(?TelegramUser $user): void
    {
        if ($user instanceof TelegramUser && $user->isContactKeyboardOpen()) {
            $user->setContactKeyboardOpen(false);
            $this->em->flush();
        }
    }

    /** For somebody the bot already knows: a number on record or a linked object. */
    public function clearIfStale(Nutgram $bot, ?TelegramUser $user): void
    {
        if (!$user instanceof TelegramUser || !$user->isContactKeyboardOpen()) {
            return;
        }

        if (trim((string)$user->getPhoneNumber()) === '' && $user->getAccount() === null) {
            return;
        }

        $message = $bot->sendMessage(text: '🏠 Головне меню', reply_markup: ReplyKeyboardRemove::make(true));

        try {
            if ($message !== null) {
                $bot->deleteMessage($bot->chatId(), $message->message_id);
            }
        } catch (\Throwable) {
            // the keyboard is gone either way; a leftover «Головне меню» line is harmless
        }

        $this->removed($user);
    }
}
