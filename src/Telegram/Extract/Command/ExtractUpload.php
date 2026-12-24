<?php

namespace App\Telegram\Extract\Command;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\AccountRepository;
use App\Service\PhotoUploadFlow;
use App\Service\PropertyExtractRules;
use App\Service\PropertyExtractService;
use App\Service\TelegramUserService;
use Psr\Log\LoggerInterface;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📎 Завантажити» under one object: the next PDF or picture becomes its extract.
 *
 * **A photo here is still pavilion evidence first.** The rule every conversation in this
 * bot carries is that a photo sent while one is live must not be swallowed when it may be
 * the photo a booking owes. So a photo from somebody with a pavilion booking behind it
 * (`PhotoUploadFlow::hasPavilionContext()`) goes to the pavilion flow, and they are asked
 * to send the extract as a file; from everybody else — nearly everybody — the photo is the
 * extract. A document is never pavilion evidence and is always taken.
 *
 * An album is several messages: the first file is kept and the rest of the same album is
 * passed over quietly (`albumTail`), rather than reaching the global photo handler one by
 * one as pavilion photos.
 */
class ExtractUpload extends Conversation
{
    public const START_PREFIX = 'extract:up:';

    public const PROMPT = "📎 <b>Надішліть витяг прямо сюди, у цей чат</b>, наступним повідомленням.\n\n"
        . "Як це зробити:\n"
        . "1. Натисніть <b>скрепку 📎</b> внизу, поруч із полем для тексту.\n"
        . "2. Виберіть <b>фото</b> витягу (або файл PDF).\n"
        . "3. Натисніть <b>Надіслати</b>.\n\n"
        . 'Підійде фото паперового витягу, зроблене телефоном. Головне, щоб текст було добре видно.';

    protected ?string $step = 'start';

    public ?int $accountId = null;

    public ?string $albumId = null;

    public function __construct(
        private TelegramUserService $telegramUserService,
        private PropertyExtractService $extracts,
        private ExtractCommand $menu,
        private PhotoUploadFlow $photoUploadFlow,
        private AccountRepository $accounts,
        private ?LoggerInterface $photoLogger = null,
    ) {
    }

    /** The guard every multi-step conversation carries — see the class comment. */
    public function __invoke(Nutgram $bot, ...$parameters): mixed
    {
        if (PhotoUploadFlow::isIncomingPhoto($bot) && $this->photoUploadFlow->hasPavilionContext()) {
            try {
                $this->photoUploadFlow->interceptConversationPhoto(
                    $bot,
                    $this->step,
                    '📷 Це фото зараховано як фото альтанки — у вас є бронювання, яке на нього чекає. '
                        . 'Витяг надішліть, будь ласка, PDF-файлом або фото «як файл», відкривши «📄 Витяг» ще раз: /extract',
                );
            } catch (\Throwable $e) {
                $this->photoLogger?->error('photo interception failed outright', [
                    'chat_id' => $bot->chatId(),
                    'error' => $e->getMessage(),
                ]);
            }

            return null;
        }

        return parent::__invoke($bot, ...$parameters);
    }

    public function start(Nutgram $bot): void
    {
        $bot->isCallbackQuery() && $bot->answerCallbackQuery();

        $data = $bot->isCallbackQuery() ? (string)($bot->callbackQuery()->data ?? '') : '';
        $this->accountId = (int)substr($data, strlen(self::START_PREFIX));

        [$user, $own, $object] = $this->context();

        if (!$own instanceof Account || !$user instanceof TelegramUser) {
            $this->end();
            $bot->sendMessage(text: 'Спершу підтвердіть номер телефону: /phone');

            return;
        }

        if (!$object instanceof Account || !$this->extracts->mayUpload($own, $user, $object)) {
            $this->end();
            $this->menu->list($bot, $own, $user, "⚠️ Завантажити витяг можна лише для свого об'єкта.");

            return;
        }

        if ($this->extracts->forAccount($object) !== null) {
            $this->end();
            $this->menu->list($bot, $own, $user, sprintf(
                'ℹ️ Витяг для <b>%s</b> уже завантажено. Замінити його може лише адміністрація ОСББ.',
                self::esc($object->getPlaceLabel()),
            ));

            return;
        }

        $bot->sendMessage(
            text: self::PROMPT,
            parse_mode: ParseMode::HTML,
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('⬅️ Скасувати', callback_data: ExtractCommand::MENU_CALLBACK)),
        );

        $this->next('receive');
    }

    public function receive(Nutgram $bot): void
    {
        // Any tap while this is live means «скасувати»: Nutgram routes every update from
        // this user here, so an unhandled callback would spin forever.
        if ($bot->isCallbackQuery()) {
            $this->end();
            ($this->menu)($bot);

            return;
        }

        [$user, $own, $object] = $this->context();

        if (!$own instanceof Account || !$user instanceof TelegramUser || !$object instanceof Account) {
            $this->end();
            $bot->sendMessage(text: 'Спершу підтвердіть номер телефону: /phone');

            return;
        }

        $incoming = self::incomingFile($bot);

        if ($incoming === null) {
            $bot->sendMessage(
                text: '📄 Чекаю на витяг — PDF-файл або фото. Надішліть його сюди або натисніть «Скасувати» вище.',
            );

            return;
        }

        $problem = PropertyExtractRules::declaredProblem($incoming['mime'], $incoming['name'], $incoming['size']);

        if ($problem !== null) {
            $bot->sendMessage(text: $problem);

            return;
        }

        $tmp = $this->download($bot, $incoming['file_id']);

        if ($tmp === null) {
            $bot->sendMessage(text: '⚠️ Не вдалося отримати файл від Telegram. Спробуйте, будь ласка, надіслати ще раз.');

            return;
        }

        try {
            $result = $this->extracts->uploadFromBot($own, $user, $object, $tmp, $incoming['name']);
        } finally {
            @unlink($tmp);
        }

        $this->photoLogger?->info('extract upload', [
            'chat_id' => $bot->chatId(),
            'account_id' => $object->getId(),
            'result' => $result,
        ]);

        if ($result === PropertyExtractService::TOO_BIG || $result === PropertyExtractService::BAD_TYPE || $result === PropertyExtractService::FAILED) {
            // Stay on this step: the person is holding the file and can send another.
            $bot->sendMessage(text: match ($result) {
                PropertyExtractService::TOO_BIG => PropertyExtractRules::TOO_BIG,
                PropertyExtractService::BAD_TYPE => PropertyExtractRules::BAD_TYPE,
                default => '⚠️ Не вдалося зберегти файл. Спробуйте, будь ласка, ще раз трохи згодом.',
            });

            return;
        }

        $album = $bot->message()?->media_group_id;

        if ($album !== null && $result === PropertyExtractService::SAVED) {
            $this->albumId = (string)$album;
            $this->next('albumTail');
        } else {
            $this->end();
        }

        $place = self::esc($object->getPlaceLabel());

        $notice = match ($result) {
            PropertyExtractService::SAVED => sprintf('✅ Витяг для <b>%s</b> завантажено. Дякуємо!', $place)
                . ($album !== null ? "\n<i>Ви надіслали кілька файлів — збережено перший.</i>" : ''),
            PropertyExtractService::ALREADY => sprintf('ℹ️ Витяг для <b>%s</b> уже завантажено. Замінити його може лише адміністрація ОСББ.', $place),
            default => "⚠️ Завантажити витяг можна лише для свого об'єкта.",
        };

        $this->menu->list($bot, $own, $user, $notice);
    }

    /** The rest of an album whose first file was just saved: passed over, once. */
    public function albumTail(Nutgram $bot): void
    {
        if (!$bot->isCallbackQuery() && $this->albumId !== null && (string)$bot->message()?->media_group_id === $this->albumId) {
            return;
        }

        $this->end();

        if ($bot->isCallbackQuery()) {
            ($this->menu)($bot);
        }
    }

    /**
     * The file this message carries, as Telegram describes it, or null when it carries none.
     * Never for a callback: the message under a button may itself have a picture.
     *
     * @return array{file_id: string, name: string, mime: ?string, size: ?int}|null
     */
    public static function incomingFile(Nutgram $bot): ?array
    {
        if ($bot->isCallbackQuery()) {
            return null;
        }

        $message = $bot->message();

        if ($message?->document !== null) {
            return [
                'file_id' => (string)$message->document->file_id,
                'name' => (string)($message->document->file_name ?? 'vytyah'),
                'mime' => $message->document->mime_type,
                'size' => $message->document->file_size,
            ];
        }

        $photos = $message?->photo ?? [];

        if ($photos !== []) {
            // Telegram sends several sizes; the last is the largest.
            $largest = end($photos);

            return [
                'file_id' => (string)$largest->file_id,
                'name' => 'vytyah-foto.jpg',
                'mime' => 'image/jpeg',
                'size' => $largest->file_size,
            ];
        }

        return null;
    }

    private function download(Nutgram $bot, string $fileId): ?string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'extract_');

        if ($tmp === false) {
            return null;
        }

        try {
            $file = $bot->getFile($fileId);

            if ($file !== null && $bot->downloadFile($file, $tmp)) {
                return $tmp;
            }
        } catch (\Throwable $e) {
            // Nutgram's message quotes the bot url, token included — not logged verbatim.
            $this->photoLogger?->error('extract download failed', [
                'chat_id' => $bot->chatId(),
                'error' => get_class($e),
            ]);
        }

        @unlink($tmp);

        return null;
    }

    /** @return array{0: ?TelegramUser, 1: ?Account, 2: ?Account} */
    private function context(): array
    {
        try {
            $user = $this->telegramUserService->getCurrentUser();
        } catch (\Throwable) {
            $user = null;
        }

        $own = $user ? $this->telegramUserService->resolveAccount($user) : null;
        $object = $this->accountId ? $this->accounts->find($this->accountId) : null;

        return [$user, $own, $object instanceof Account ? $object : null];
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
