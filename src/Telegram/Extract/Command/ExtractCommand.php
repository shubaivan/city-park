<?php

namespace App\Telegram\Extract\Command;

use App\Entity\Account;
use App\Entity\PropertyExtract;
use App\Entity\TelegramUser;
use App\Service\PropertyExtractService;
use App\Service\TelegramUserService;
use App\Telegram\Start\Command\StartCommand;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «📄 Витяг» — each of the resident's objects, with or without its extract.
 *
 * Optional, and the screen says so first, the same call as «🚗 Мої авто»: a resident who
 * reads it as an obligation rings the ОСББ to ask whether they must. Status only for an
 * object that has one — once uploaded, only the panel changes it.
 */
class ExtractCommand
{
    public const MENU_CALLBACK = 'extract:list';
    public const OWNER_UPLOADS = 'ℹ️ Витяг завантажує власник.';

    public function __construct(
        private TelegramUserService $telegramUserService,
        private PropertyExtractService $extracts,
    ) {
    }

    public function __invoke(Nutgram $bot): void
    {
        $bot->isCallbackQuery() && $bot->answerCallbackQuery();

        $user = $this->currentUser();
        $account = $user ? $this->telegramUserService->resolveAccount($user) : null;

        if (!$account instanceof Account) {
            $bot->sendMessage(
                text: "📄 <b>Витяг з реєстру</b>\n\n"
                    . "Завантажити витяг можуть мешканці, яких бот уже знає.\n"
                    . 'Натисніть /phone і поділіться номером телефону.',
                parse_mode: ParseMode::HTML,
                reply_markup: InlineKeyboardMarkup::make()->addRow(StartCommand::homeButton()),
            );

            return;
        }

        $this->list($bot, $account, $user);
    }

    public function list(Nutgram $bot, Account $account, ?TelegramUser $user, string $notice = ''): void
    {
        $objects = $this->extracts->objectsFor($account, $user);
        $uploaded = $this->extracts->forAccounts($objects);
        $markup = InlineKeyboardMarkup::make();
        $lines = [];
        $uploads = PropertyExtractService::uploadsExtracts($user);

        foreach ($objects as $object) {
            $extract = $uploaded[(int)$object->getId()] ?? null;
            $lines[] = self::statusLine($object, $extract);

            if ($extract === null && $uploads) {
                $markup->addRow(InlineKeyboardButton::make(
                    '📎 Завантажити: ' . $object->getPlaceLabel(),
                    callback_data: ExtractUpload::START_PREFIX . $object->getId(),
                ));
            }
        }

        $markup->addRow(StartCommand::homeButton());

        $bot->sendMessage(
            text: ($notice !== '' ? $notice . "\n\n" : '')
                . self::intro()
                . "\n\n" . (count($objects) > 1 ? "Ваші об'єкти:\n" : '')
                . implode("\n", $lines)
                . ($uploads ? '' : "\n\n" . self::OWNER_UPLOADS),
            parse_mode: ParseMode::HTML,
            reply_markup: $markup,
        );
    }

    public static function intro(): string
    {
        return "📄 <b>Витяг з реєстру</b>\n\n"
            . "<b>За бажанням, не обов'язково.</b> Витяг з Державного реєстру речових прав "
            . "допомагає ОСББ перевірити, що об'єкт справді ваш.\n\n"
            . "Підходить PDF-файл або фото (JPG, PNG), до 12 МБ. Для кожного об'єкта витяг "
            . "завантажується <b>один раз</b> — замінити чи видалити його може лише адміністрація ОСББ.\n\n"
            . '<i>Витяг бачить лише адміністрація ОСББ. Сусіди його не бачать.</i>';
    }

    public static function statusLine(Account $object, ?PropertyExtract $extract): string
    {
        return sprintf(
            '• <b>%s</b> — %s',
            htmlspecialchars($object->getPlaceLabel(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $extract !== null
                ? '✅ Витяг завантажено ' . $extract->getUploadedAt()->format('d.m.Y')
                : '❌ Витяг не завантажено',
        );
    }

    /** getCurrentUser() throws, not returns null, when RequestSubscriber never ran. */
    private function currentUser(): ?TelegramUser
    {
        try {
            return $this->telegramUserService->getCurrentUser();
        } catch (\Throwable) {
            return null;
        }
    }
}
