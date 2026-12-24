<?php

namespace App\Telegram\Photo\Command;

use App\Service\PhotoUploadFlow;
use Psr\Log\LoggerInterface;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📷 Завантажити фото альтанки» (24.12.2026): the pavilion photo, asked for explicitly like
 * the extract. Opens only while an open request still takes a photo; otherwise the status
 * screen (`PhotoUploadInfo`) says why not. The photo goes through `PhotoUploadFlow::process()`
 * — the same obligation, cutoff and auto-unblock logic as a photo just sent to the chat,
 * which keeps working as before.
 */
class PavilionPhotoUpload extends Conversation
{
    public const START = 'pavilion-photo:start';
    public const LABEL = '📷 Завантажити фото альтанки';
    public const PROMPT = "📷 <b>Надішліть фото альтанки прямо сюди</b>, наступним повідомленням.\n\n"
        . 'Одне фото загального вигляду після прибирання — ми прикріпимо його до вашого бронювання.';
    public const WAITING = '📷 Чекаю на фото альтанки — надішліть його сюди або натисніть «Скасувати» вище.';
    public const AS_PHOTO = '📷 Надішліть, будь ласка, звичайним фото, не файлом.';

    protected ?string $step = 'start';

    public function __construct(
        private PhotoUploadFlow $flow,
        private PhotoUploadInfo $info,
        private ?LoggerInterface $photoLogger = null,
    ) {
    }

    public static function button(): InlineKeyboardButton
    {
        return InlineKeyboardButton::make(self::LABEL, callback_data: self::START);
    }

    public static function markup(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(self::button());
    }

    public function start(Nutgram $bot): void
    {
        $this->answer($bot);

        if (!$this->flow->hasActiveRequest()) {
            $this->end();
            ($this->info)($bot);

            return;
        }

        $bot->sendMessage(
            text: self::PROMPT,
            parse_mode: ParseMode::HTML,
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('⬅️ Скасувати', callback_data: 'photo-upload-info')),
        );

        $this->next('receive');
    }

    public function receive(Nutgram $bot): void
    {
        // Any tap while this is live is «скасувати»: Nutgram routes every update here.
        if ($bot->isCallbackQuery()) {
            $this->end();
            $this->answer($bot);
            ($this->info)($bot);

            return;
        }

        if (PhotoUploadFlow::isIncomingPhoto($bot)) {
            $this->end();

            try {
                $this->flow->process($bot);
            } catch (\Throwable $e) {
                // never a webhook 500: Telegram would retry the same photo for an hour
                $this->photoLogger?->error('explicit pavilion photo failed', ['chat_id' => $bot->chatId(), 'error' => $e->getMessage()]);

                try {
                    $bot->sendMessage(text: '⚠️ Не вдалося зберегти фото. Будь ласка, надішліть його ще раз.');
                } catch (\Throwable) {
                }
            }

            return;
        }

        $bot->sendMessage(text: $bot->message()?->document !== null ? self::AS_PHOTO : self::WAITING);
    }

    private function answer(Nutgram $bot): void
    {
        try {
            $bot->isCallbackQuery() && $bot->answerCallbackQuery();
        } catch (\Throwable) {
        }
    }
}
