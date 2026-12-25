<?php

namespace App\Telegram\Tenant\Command;

use App\Entity\TelegramUser;
use App\Service\TelegramUserService;
use App\Service\TenantConfirmation;
use App\Telegram\Start\Command\StartCommand;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;

/** The owner's ✅/❌ under «Підтвердіть орендаря» (TenantConfirmation), or on «Головна» (`:home`). */
class TenantConfirmCommand
{
    public function __construct(
        private TelegramUserService $telegramUserService,
        private TenantConfirmation $tenants,
    ) {
    }

    public function __invoke(Nutgram $bot): void
    {
        if (preg_match('/^' . TenantConfirmation::CALLBACK . ':(yes|no):(\d+)(:home)?$/', (string)($bot->callbackQuery()?->data ?? ''), $m) !== 1) {
            return;
        }

        $owner = $this->telegramUserService->getCurrentUser();
        $answer = $owner instanceof TelegramUser
            ? $this->tenants->decide($bot, (int)$m[2], $owner, $m[1] === 'yes')
            : 'Підтвердити може лише власник цього обʼєкта.';

        if (($m[3] ?? '') !== '') {
            try {
                $bot->answerCallbackQuery(text: $answer, show_alert: true);
            } catch (\Throwable) {
            }

            StartCommand::send($bot, edit: true);

            return;
        }

        try {
            $bot->answerCallbackQuery(text: $answer);
            $message = $bot->callbackQuery()?->message;
            $bot->editMessageText(text: ($message?->text ?? '') . "\n\n" . $answer, parse_mode: null, reply_markup: null);
        } catch (\Throwable) {
            // the decision is saved; a stale button on screen is cosmetic
        }
    }
}
