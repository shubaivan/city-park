<?php

namespace App\Telegram\ApprovePhone\Command;

use App\Service\OsbbContacts;
use App\Entity\Account;
use App\Service\TelegramUserService;
use App\Service\CleaningStaffService;
use App\Telegram\ApprovePhone\Service\ContactKeyboard;
use App\Telegram\Start\Command\StartCommand;
use App\Telegram\Location\Repository\OfficeRepository;
use Doctrine\ORM\EntityManagerInterface;
use SergiX44\Nutgram\Handlers\Type\Command;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\KeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardRemove;

class EventApprovePhoneCommand extends Command
{
    protected string $command = 'eventContact';
    protected ?string $description = '📱 Підтвердити номер телефону';

    public function __construct(
        private TelegramUserService $telegramUserService,
        private EntityManagerInterface $em,
        private CleaningStaffService $cleaningStaff,
        private ContactKeyboard $contactKeyboard,
        $callable = null, ?string $command = null)
    {
        parent::__construct($callable, $command);
    }

    /**
     * Saving the number is not the same as being recognised, and until 02.09.2026 this
     * said otherwise: it answered «Підтверджено, дякуємо, тепер можете бронювати» to
     * everyone, including people whose number is in no ОСББ record at all. They then went
     * to the residents' chat and were refused at the door, believing they had just been
     * confirmed. Every such person is a support call, and the one who gives up instead is
     * a resident lost to the bot entirely.
     *
     * So the answer now depends on whether an Account actually resolved.
     */
    public function handle(Nutgram $bot): void
    {
        // Only the sender's own number. A contact card of somebody else (attach → contact)
        // would otherwise claim their flat — or their cleaning-staff row. The share button
        // always sends the sender's own contact with their user_id.
        $contactUserId = $bot->message()->contact->user_id ?? null;

        if ($contactUserId === null || (int)$contactUserId !== (int)$bot->userId()) {
            $bot->sendMessage(
                text: '📱 Будь ласка, надішліть <b>свій</b> номер — кнопкою «Поділитися номером» нижче.',
                parse_mode: ParseMode::HTML,
            );

            return;
        }

        $this->telegramUserService->savePhone($bot->message()->contact->phone_number);
        $this->em->flush();

        $user = $this->telegramUserService->getCurrentUser();
        $account = $user ? $this->telegramUserService->resolveAccount($user) : null;

        // The cleaning crew: recognised by the number the ОСББ wrote into service_staff,
        // linked by Telegram id here, and sent straight to their two-button menu.
        $staff = !$account instanceof Account ? $this->cleaningStaff->staffFor($user) : null;

        if ($staff !== null) {
            $bot->sendMessage(
                text: sprintf('✅ <b>Вас впізнано: %s.</b>', htmlspecialchars($staff->getLabel(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
                parse_mode: ParseMode::HTML,
                reply_markup: ReplyKeyboardRemove::make(true),
            );
            $this->contactKeyboard->removed($user);
            $this->pushStaffSlashMenu($bot);
            StartCommand::send($bot);

            return;
        }

        // The keyboard is taken away by the answer itself. It used to be a second message
        // reading «Removing keyboard...» — English, in a Ukrainian bot, on the screen a
        // resident sees once and judges the whole thing by — which was then deleted; on a
        // phone it still flashes, and a delete that fails leaves it standing.
        $bot->sendMessage(
            text: $account instanceof Account ? $this->confirmedText($account) : self::notFoundText(),
            parse_mode: ParseMode::HTML,
            reply_markup: ReplyKeyboardRemove::make(true),
        );
        $this->contactKeyboard->removed($user);
    }

    /** /start + /report for this chat only, like the guard's GUARD_MENU. Decoration: never fails the reply. */
    private function pushStaffSlashMenu(Nutgram $bot): void
    {
        try {
            $bot->sendRequest('setMyCommands', [
                'commands' => json_encode([
                    ['command' => 'start', 'description' => '🏠 Головне меню'],
                    ['command' => 'report', 'description' => '📷 Фотозвіт'],
                ], JSON_UNESCAPED_UNICODE),
                'scope' => json_encode(['type' => 'chat', 'chat_id' => (int)$bot->chatId()]),
            ]);
        } catch (\Throwable) {
        }
    }

    /**
     * Names what was matched. A resident who sees their own address knows the bot found
     * the right record — and a family member who sees somebody else's says so immediately,
     * instead of discovering it a month later through a booking made on the wrong flat.
     */
    private function confirmedText(Account $account): string
    {
        // getStreetPlaceLabel(), never a hand-built «кв. %s»: this line is read by the
        // owner of a паркомісце or a комірчина too, and telling them the bot matched
        // "кв. 138" is exactly the confirmation they would (correctly) dispute.
        $where = $account->getStreetPlaceLabel();

        return sprintf(
            "✅ <b>Підтверджено, дякуємо!</b>\n\n"
            . "🏠 %s\n"
            . "🧾 Особовий рахунок: <code>%s</code>\n\n"
            . 'Тепер вам відкриті всі можливості для мешканців ЖК. Натисніть /start.',
            htmlspecialchars($where, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            htmlspecialchars((string)$account->getAccountNumber(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );
    }

    public static function notFoundText(): string
    {
        return "📕 <b>Номер збережено, але в реєстрі ОСББ його немає</b>\n\n"
            . "Це не помилка з вашого боку — просто цей номер не записаний за жодною квартирою, "
            . "тому можливості для мешканців ЖК поки закриті.\n\n"
            . "Що зробити:\n"
            . "• якщо ви <b>власник</b> — напишіть бухгалтеру ОСББ:\n" . OsbbContacts::accountant() . "\n"
            . "і <b>одразу вкажіть</b>:\n"
            . "   – адресу (або всі адреси, якщо об’єктів кілька — квартира, паркомісце, комора);\n"
            . "   – на кого оформлено;\n"
            . "   – номер телефону, який треба додати.\n"
            . "Так вона додасть номер до вашого рахунку без зайвих уточнень;\n"
            . "• якщо ви <b>член сім'ї або орендар</b> — попросіть власника написати бухгалтеру з цими ж "
            . "даними та вашим номером телефону.\n\n"
            // No «натисніть /phone ще раз»: resolveAccount() links the resident on whatever
            // they open next, whether the accountant added the number to the account or
            // wrote it down as an expected resident. Pressing /phone again was never needed.
            . '<i>Щойно бухгалтер додасть ваш номер, бот прив’яже вас сам — наступного разу, '
            . 'коли ви його відкриєте. Натискати /phone ще раз не потрібно.</i>';
    }
}