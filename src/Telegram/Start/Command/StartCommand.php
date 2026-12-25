<?php

namespace App\Telegram\Start\Command;

use App\Service\OsbbContacts;
use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Service\BlockVoteService;
use App\Service\CleaningStaffService;
use App\Repository\ComplaintRepository;
use App\Telegram\Cleaning\Command\CleaningReportCommand;
use App\Service\ComplaintService;
use App\Service\PropertyRegistry;
use App\Service\DebtBoardService;
use App\Service\GuardService;
use App\Service\SchedulePavilionService;
use App\Service\TelegramUserService;
use App\Service\TenantConfirmation;
use App\Entity\TenantRequest;
use App\Telegram\ApprovePhone\Service\ContactKeyboard;
use App\Telegram\Guard\Command\GuardCommand;
use App\Telegram\Guard\Command\GuardPanelLoginCommand;
use App\Telegram\CarPlate\Command\CarPlateCheck;
use App\Telegram\ApprovePhone\Command\ApprovePhoneCommand;
use SergiX44\Nutgram\Handlers\Type\Command;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class StartCommand extends Command
{
    protected string $command = 'start';
    protected ?string $description = 'Початок спілкування';

    public const MAIN_MENU_CALLBACK = 'main-menu';
    public const PAVILION_MENU_CALLBACK = 'pavilion-menu';

    public function handle(Nutgram $bot): void
    {
        self::send($bot, edit: false);
    }

    public function __invoke(Nutgram $bot): mixed
    {
        $edit = $bot->isCallbackQuery();
        self::send($bot, edit: $edit);
        return null;
    }

    public static function send(Nutgram $bot, bool $edit = false): void
    {
        // Resolved once and passed down: the header, the debtors' board and the menu
        // all need it, and each lookup is a DB round-trip on every menu render.
        $account = self::currentAccount($bot);
        self::clearStaleContactKeyboard($bot);

        // The cleaning crew (service_staff, 16.11.2026): staff, not residents — no flat, no
        // debts, no chat, no contacts block. Two buttons and one line of explanation.
        if (!$account instanceof Account && self::isCleaning($bot)) {
            $text = "🧹 <b>Клінінг ЖК City Park</b>\n\n"
                . "Надсилайте сюди фото виконаної роботи — бот опублікує їх у темі «🧹 Прибирання» чату мешканців.\n\n"
                . 'Оберіть:';
            $markup = self::cleaningMenuMarkup();
        } else {
            $awaiting = self::awaitingOwner($bot, $account);
            $text = self::whoLine($bot, $account) . self::renderAwaiting($awaiting) . self::header($bot, $account) . self::phoneHint($bot, $account) . self::chairBlock($account) . self::debtBlock($bot, $account) . self::countersLine($bot, $account) . self::menuPointer($bot, $account);
            $markup = self::mainMenuMarkup($bot, $account);

            foreach (self::awaitingRows($awaiting) as $row) {
                $markup->addRow(...$row);
            }
        }

        if ($edit) {
            try {
                $bot->editMessageText(text: $text, parse_mode: ParseMode::HTML, reply_markup: $markup);
                return;
            } catch (\Throwable) {
                // fall through to a new message
            }
        }

        // A confirmed resident's «Головна» has no buttons at all: send no keyboard rather
        // than an empty one. The edit above keeps the empty markup — that is what clears
        // the previous screen's buttons.
        $bot->sendMessage(
            text: $text,
            parse_mode: ParseMode::HTML,
            reply_markup: ($markup->inline_keyboard ?? []) === [] ? null : $markup,
        );
    }

    /**
     * Requests the owner was asked about and has not answered stay on «Головна» with the
     * same ✅/❌ until he does (Иван, 25.12.2026). Rendered only when he opens it.
     *
     * @return TenantRequest[]
     */
    private static function awaitingOwner(Nutgram $bot, ?Account $account): array
    {
        if (!$account instanceof Account) {
            return [];
        }

        try {
            $user = $bot->getContainer()->get(TelegramUserService::class)->getCurrentUser();

            return $user instanceof TelegramUser ? $bot->getContainer()->get(TenantConfirmation::class)->awaitingOwner($user) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param TenantRequest[] $requests */
    public static function renderAwaiting(array $requests): string
    {
        $lines = array_map(static fn (TenantRequest $r): string => sprintf(
            '%s Чекає вашого підтвердження: <b>%s</b> — %s',
            $r->isFamily() ? '👪' : '🏠',
            self::esc($r->getPerson()->getFullName() ?? $r->getPerson()->getDisplayName()),
            $r->isFamily() ? 'член родини' : 'орендар',
        ), $requests);

        return $lines === [] ? '' : implode("\n", $lines) . "\n\n";
    }

    /**
     * @param TenantRequest[] $requests
     *
     * @return list<list<InlineKeyboardButton>>
     */
    public static function awaitingRows(array $requests): array
    {
        $several = count($requests) > 1;

        return array_map(static fn (TenantRequest $r): array => TenantConfirmation::buttons(
            $r,
            true,
            $several ? ($r->getPerson()->getFullName() ?? $r->getPerson()->getDisplayName()) : null,
        ), $requests);
    }

    /**
     * Address + особовий рахунок block shown above the menu.
     *
     * Residents kept confusing "рахунок" with a bank account (pasting IBANs when asked
     * for it), so the number is spelled out on every menu render — tap-to-copy via
     * <code>, and explicitly labelled as not-a-bank-account.
     *
     * Renders nothing when the account can't be resolved (unconfirmed phone, or a
     * family member not yet linked) so the menu never breaks.
     */
    private static function header(Nutgram $bot, ?Account $account): string
    {
        return self::renderHeader(
            self::objects($bot, $account),
            self::debtFiguresArePublishable($bot) && self::owesForTheFlat($bot),
            self::household($bot, $account),
            self::phoneState($bot, $account) === ApprovePhoneCommand::STATE_CONFIRMED && self::hasPhone($bot),
        );
    }

    /**
     * «Добрий день! Ви — <b>власник</b>» — the first line of «Головна» (Иван, 24.12.2026).
     *
     * What the reader may do now depends on the role the accountant set (only the owner
     * uploads an extract, only the owner removes people), so the screen says which one they
     * have, with the same labels as the panel. Staff with no flat get nothing: the
     * question does not apply to them.
     */
    private static function whoLine(Nutgram $bot, ?Account $account): string
    {
        if (self::phoneState($bot, $account) === null) {
            return '';
        }

        try {
            $users = $bot->getContainer()->get(TelegramUserService::class);
            $user = $users instanceof TelegramUserService ? $users->getCurrentUser() : null;
        } catch (\Throwable) {
            $user = null;
        }

        $pending = null;

        try {
            $pending = $user !== null && !$account instanceof Account ? $users->pendingRequest($user) : null;
        } catch (\Throwable) {
        }

        return self::renderWho($account instanceof Account, $user?->getRole(), $pending?->getAccount()->getPlaceLabel(), (bool)$pending?->isFamily());
    }

    public static function renderWho(bool $linked, ?string $role, ?string $pendingPlace = null, bool $pendingFamily = false): string
    {
        if (!$linked && $pendingPlace !== null) {
            return '👋 Добрий день! ⏳ <b>Очікує підтвердження власника</b>: ви вказали, що '
                . ($pendingFamily ? 'ви член родини власника <b>' : 'орендуєте <b>')
                . self::esc($pendingPlace) . "</b>. Щойно власник підтвердить у боті, вам відкриються всі можливості мешканця.\n\n";
        }

        if (!$linked) {
            return "👋 Добрий день! Ви — <b>не підтверджений мешканець</b>.\n\n";
        }

        $label = TelegramUser::ROLES[(string)$role] ?? null;

        // Only an administrator sets a role — the owner cannot — so the line says who to ask.
        // Ivan only (24.12.2026): the accountant got 60 role messages in a day.
        return $label === null
            ? "👋 Добрий день! Ваш статус ще не визначено. Щоб актуалізувати свою роль (<b>власник</b>, "
                . "<b>орендар</b> чи <b>член сім'ї</b>), напишіть в Telegram: "
                . OsbbContacts::VERIFY_LINK . "\n\n"
            : '👋 Добрий день! Ви — <b>' . self::esc(mb_strtolower($label)) . "</b>.\n\n";
    }

    /**
     * Whether the reader has a number on record. Somebody the accountant linked by hand
     * may never have shared one, and «телефон підтверджено» would then be untrue.
     */
    private static function hasPhone(Nutgram $bot): bool
    {
        try {
            $users = $bot->getContainer()->get(TelegramUserService::class);
            $user = $users instanceof TelegramUserService ? $users->getCurrentUser() : null;

            return $user instanceof TelegramUser && trim((string)$user->getPhoneNumber()) !== '';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * **Every object the household owns, not just the one the person is linked to.**
     *
     * `TelegramUser.account_id` points at exactly one Account, but a person may own a
     * flat, a parking space and a комірчина — three особові рахунки, because that is how
     * the ОСББ bills them, tied together by `owner_group_id`. Until this listed them all,
     * the bot printed one number and the other objects existed nowhere in it: their
     * особовий рахунок is what the accountant asks for on the phone, and their owner had
     * no way to read it back.
     *
     * The one-object wording is kept word for word — 172 of the 173 objects on prod are
     * somebody's only one, and the singular sentence is what residents have been reading
     * since the number was first put on the menu.
     *
     * Every label goes through `getStreetPlaceLabel()`, so a комірчина is named
     * «комірчина 168» and not «кв. 168». The header used to build that string itself with
     * a hardcoded "кв. %s", which was right for a flat and wrong for everything else —
     * the same mistake the debtors' board was corrected for on 03.09.2026.
     *
     * `$phoneConfirmed` adds one green line under the особовий рахунок (23.10.2026, Иван):
     * the first screen is where a resident looks to see whether they still have to do
     * anything, and after the Viber question about /phone «чи я вже підтвердив номер?» is
     * exactly what it should answer without a tap.
     *
     * @param Account[] $objects
     */
    public static function renderHeader(
        array $objects,
        bool $withDebt = false,
        array $household = [],
        bool $phoneConfirmed = false,
    ): string {
        $phoneLine = $phoneConfirmed ? "✅ Ваш телефон підтверджено — усе гаразд.\n" : '';

        $objects = array_values(array_filter(
            $objects,
            static fn (Account $account): bool => (string)$account->getAccountNumber() !== '',
        ));

        if ($objects === []) {
            return '';
        }

        if (count($objects) === 1) {
            return sprintf(
                "🏠 <b>%s</b>\n"
                . "🧾 Ваш особовий рахунок: <code>%s</code>\n"
                . "<i>Це ваш номер в ОСББ (не банківський) — називайте його, коли звертаєтесь до бухгалтера.</i>\n%s%s\n",
                self::esc($objects[0]->getStreetPlaceLabel()),
                self::esc((string)$objects[0]->getAccountNumber()),
                $phoneLine,
                self::householdLine($household),
            );
        }

        $lines = ['🧾 <b>Ваші об’єкти в ОСББ:</b>'];

        foreach ($objects as $object) {
            $lines[] = sprintf(
                '%s %s — <code>%s</code>%s',
                $object->getUnitTypeIcon(),
                self::esc($object->getStreetPlaceLabel()),
                self::esc((string)$object->getAccountNumber()),
                $withDebt ? self::debtSuffix($object) : '',
            );
        }

        $lines[] = '<i>Це ваші номери в ОСББ (не банківські) — називайте той, про який питаєте бухгалтера.</i>';

        if ($phoneLine !== '') {
            $lines[] = rtrim($phoneLine, "\n");
        }

        $others = self::householdLine($household);

        if ($others !== '') {
            $lines[] = rtrim($others, "\n");
        }

        return implode("\n", $lines) . "\n\n";
    }

    /**
     * «👥 На цьому рахунку також: Марина (родич)».
     *
     * The bot is the only place a resident can check that the accountant's linking actually
     * happened. Vitalii asked on 08.09.2026 to have his wife added; she was added, and
     * nothing on his screen changed — so the next thing he does is ask again. One line
     * closes that loop, and it also lets somebody notice a name that should not be on their
     * flat, which is otherwise visible only to an admin.
     *
     * Names go through `TelegramUser::getDisplayName()` — the registry name when the ОСББ
     * knows it, the Telegram one otherwise. `full_name` is what the accountant typed off a
     * квитанція, while the other is whatever the person chose to call themselves, and
     * «Vitalii» is a worse answer to «хто ще на моєму рахунку» than «Конакбаєв Віталій
     * Петрович». The role is appended when it is known, because
     * «орендар» is exactly the kind of thing an owner should see and be able to correct.
     *
     * Silent for a household of one — «на рахунку більше нікого» is noise on 268 of the
     * rows that have anybody at all.
     *
     * @param TelegramUser[] $household everyone on the account except the reader
     */
    private static function householdLine(array $household): string
    {
        $names = [];

        foreach ($household as $person) {
            if (!$person instanceof TelegramUser) {
                continue;
            }

            // getDisplayName() is the one definition of "the registry name when the ОСББ
            // knows it, the Telegram one otherwise", and it also survives an entity whose
            // last_name was never initialised.
            $name = $person->getDisplayName();

            // Without a registry name all we have is whatever the person called themselves
            // in Telegram, and that is sometimes «💰» — a real row on прод, and a useless
            // answer to «хто ще на моєму рахунку». The @username is the one other handle a
            // reader can actually match to a person, so it goes alongside. When the
            // accountant has typed the ПІБ there is nothing to add.
            $username = $person->getUsername();

            if ($person->getFullName() === null && $username !== null && $username !== '') {
                $name .= ' (@' . $username . ')';
            }

            $role = TelegramUser::ROLES[(string)$person->getRole()] ?? null;
            $names[] = self::esc($name) . ($role !== null ? ' <i>(' . self::esc(mb_strtolower($role)) . ')</i>' : '');
        }

        return $names === []
            ? ''
            : '👥 <i>На цьому рахунку також:</i> ' . implode(', ', $names) . "\n";
    }

    /**
     * Everyone else on the reader's account.
     *
     * Resolved through the container at render time like the other menu lookups, and
     * failing to an empty list: a decoration must never cost somebody the menu.
     *
     * @return TelegramUser[]
     */
    private static function household(Nutgram $bot, ?Account $account): array
    {
        if (!$account instanceof Account) {
            return [];
        }

        try {
            $me = $bot->getContainer()->get(TelegramUserService::class);
            $current = $me instanceof TelegramUserService ? $me->getCurrentUser() : null;

            return array_values(array_filter(
                $account->getUsers()->toArray(),
                static fn (TelegramUser $u): bool => $u->getId() !== $current?->getId(),
            ));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * What this particular object owes, beside its own особовий рахунок.
     *
     * Each object is billed separately and has its own threshold, and a debt on **any** of
     * them blocks booking for the whole household — so "which of my objects owes" is a
     * real question the resident could not answer anywhere in the bot. The board below
     * names only objects that reach the published list; this says it per рахунок.
     *
     * «без боргу» is spelled out rather than left blank: on a list of two lines, a missing
     * annotation reads as missing data, not as zero.
     *
     * Rendered only when the caller says the figures are fresh (`DebtBoardService::isAvailable()`).
     * The «станом на» date lives one block below in the same message, and a sum published
     * without one is the thing the board's staleness rule exists to prevent.
     */
    private static function debtSuffix(Account $account): string
    {
        $debt = (float)($account->getDebt() ?? 0);

        // Signed, because the bare number reads as anything — a charge, a payment, a
        // tariff. A minus beside the рахунок says which direction it goes without a word
        // of explanation, and it is the shape a receipt uses.
        return $debt >= 1
            ? sprintf(' · 💸 <b>−%s грн</b>', number_format($debt, 0, '.', ' '))
            : ' · ✅ без боргу';
    }

    /**
     * Wrapped in a catch-all like every other block on this menu: the owner group is one
     * more DB round-trip, and nothing on the header may stop /start from rendering.
     *
     * @return Account[]
     */
    /**
     * Whether the debt figures are fresh enough to print. Same answer the debtors' board
     * gives itself, so the header cannot show a sum on a day the board has gone quiet.
     */
    /**
     * Whether the arrears on this flat are this reader's business.
     *
     * False for a tenant. They are linked to the account so the bot knows where they live —
     * that is what admits them to the house chat, lets them book the альтанка and lets them
     * report a broken lift — and none of it makes the owner's debt theirs. Until 08.09.2026
     * the bot said otherwise on every /start: the figure sat beside their особовий рахунок
     * and the board marked it «📌 Ваша квартира».
     *
     * The board itself still renders for them: it names every flat in the house to every
     * resident, so their neighbour reads the same line, and hiding it would leave a tenant
     * less informed than anybody else while protecting nothing.
     */
    public static function owesForTheFlat(Nutgram $bot): bool
    {
        try {
            $users = $bot->getContainer()->get(TelegramUserService::class);
            $user = $users instanceof TelegramUserService ? $users->getCurrentUser() : null;

            // Unknown reader: say nothing about anybody's debt rather than guess.
            return $user?->owesForTheFlat() ?? false;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function debtFiguresArePublishable(Nutgram $bot): bool
    {
        try {
            $board = $bot->getContainer()->get(DebtBoardService::class);

            return $board instanceof DebtBoardService && $board->isAvailable();
        } catch (\Throwable) {
            return false;
        }
    }

    private static function objects(Nutgram $bot, ?Account $account): array
    {
        if (!$account instanceof Account) {
            return [];
        }

        try {
            $registry = $bot->getContainer()->get(PropertyRegistry::class);

            if ($registry instanceof PropertyRegistry) {
                return $registry->objectsOfAccount($account);
            }
        } catch (\Throwable) {
            // fall through to the account we already have
        }

        return [$account];
    }

    /**
     * Dependencies are pulled from the bot container instead of the constructor:
     * Nutgram's registerCommand() instantiates Command subclasses with a plain
     * `new $class()` (MessageListeners::registerCommand), so a required constructor
     * argument would blow up at bot boot for every update. Method injection is out
     * too — Handler::__invoke(Nutgram $bot) fixes the signature. TelegramUserService
     * is therefore declared public in config/services.yaml so the delegated Symfony
     * container hands back the same shared instance RequestSubscriber init'd.
     */
    /**
     * Who runs the ОСББ, and how to reach them.
     *
     * Residents kept asking the bot things only a person can answer, so the people are
     * named on the menu rather than buried in the FAQ. Neither has a Telegram @username —
     * checked against the registry, both fields are empty — so the links are the
     * phone-number form, which opens a Telegram chat without one, and the numbers
     * themselves are in <code> for tap-to-copy in case they would rather ring.
     *
     * The accountant is named alongside the chair because they answer different questions
     * and residents cannot be expected to know which: Людмила decides, Аліна holds the
     * registry, and «немає номера в базі» is hers. Her number was already in the block and
     * unblock messages before this — but only somebody already blocked ever saw it.
     *
     * Shown only to a linked resident: an unlinked visitor browsing 🔑 Оренда is not owed
     * the officers' phones.
     */
    private static function chairBlock(?Account $account): string
    {
        if (!$account instanceof Account) {
            return '';
        }

        return OsbbContacts::chair() . "\n"
            . OsbbContacts::accountant() . "\n"
            . "<i>Особові рахунки, нарахування, борги — до бухгалтера. Прив'язка до квартири та ролі — " . OsbbContacts::VERIFY_LINK . ".</i>\n"
            . OsbbContacts::repairs() . "\n"
            . "<i>Що зламалось у будинку і що з цим робиться — до нього, або через «🔧 Заявки».</i>\n"
            . OsbbContacts::developer() . "\n"
            . "<i>Не працює кнопка, дивна відповідь бота, помилка в даних — до нього.</i>\n"
            . OsbbContacts::guard() . "\n"
            . "<i>Сторонні у дворі, проблеми на в'їзді — дзвоніть на пост охорони.</i>\n\n"
            . self::GATES_NOTICE . "\n\n";
    }

    /**
     * Ворота ЖК відчиняються з додатку McLaut «Ворота», а номер туди вносить ОСББ — і до
     * 28.09.2026 бот про це не казав ніде. Мешканка дізналась від McLaut і спитала в чаті
     * «чому про це ніде ні слова?». Під контактами, бо відповідь на це — «зверніться в ОСББ».
     */
    public const GATES_NOTICE = "🚧 <b>Ворота</b> відчиняються з додатку <b>McLaut «Ворота»</b>. "
        . 'Щоб ваш номер додали в додаток — зверніться в ОСББ (контакти вище).';

    /**
     * The house's total debt and the three largest debtors, above the menu.
     *
     * Asked for by the head of the ОСББ as a nudge towards paying: the total is there so
     * every resident knows what the house is short of, and the top three are named by
     * apartment — no names, no phone numbers. Verified residents only, and the service
     * itself falls silent when the figures are too old to stand behind.
     *
     * Wrapped in a catch-all for the same reason header() is: a debtors' board is a
     * decoration on the menu, and no decoration may ever stop /start from rendering.
     */
    private static function debtBlock(Nutgram $bot, ?Account $account): string
    {
        if (!$account instanceof Account) {
            return '';
        }

        try {
            $board = $bot->getContainer()->get(DebtBoardService::class);

            if (!$board instanceof DebtBoardService) {
                return '';
            }

            return $board->menuBlock($account, self::owesForTheFlat($bot));
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Where the reader stands with their phone number, or null when the question does not
     * apply to them: the guard and the complaint managers are staff with no особовий
     * рахунок by design, and «ваш номер не знайдено в реєстрі» would tell them something
     * true and useless every time they open the bot.
     */
    private static function phoneState(Nutgram $bot, ?Account $account): ?string
    {
        if (!$account instanceof Account && (self::isGuard($bot) || self::isComplaintManager($bot) || self::isCleaning($bot))) {
            return null;
        }

        try {
            $users = $bot->getContainer()->get(TelegramUserService::class);
            $user = $users instanceof TelegramUserService ? $users->getCurrentUser() : null;
        } catch (\Throwable) {
            $user = null;
        }

        return ApprovePhoneCommand::state($user, $account);
    }

    /**
     * One line above the menu for somebody the bot does not know yet. Their header is
     * empty — there is no flat to name — so without this the first screen says nothing
     * about why half the buttons are missing or what opens them, and the only pointer to
     * /phone was a blue word inside other messages (Helen G, Viber, 23.10.2026).
     */
    private static function phoneHint(Nutgram $bot, ?Account $account): string
    {
        return match (self::phoneState($bot, $account)) {
            ApprovePhoneCommand::STATE_NONE => "📱 <b>Бот вас ще не впізнав.</b> Поділіться номером телефону "
                . "(кнопка нижче) — і відкриються бронювання альтанки, заявки, чат мешканців та інше.\n\n",
            ApprovePhoneCommand::STATE_UNKNOWN => "📕 <b>Ваш номер не знайдено в реєстрі ОСББ.</b> "
                . "Натисніть кнопку нижче — там написано, що робити.\n\n",
            default => '',
        };
    }

    /** The leftover «поділитися номером» keyboard, once per person (ContactKeyboard). Never fails the menu. */
    private static function clearStaleContactKeyboard(Nutgram $bot): void
    {
        try {
            $bot->getContainer()->get(ContactKeyboard::class)
                ->clearIfStale($bot, $bot->getContainer()->get(TelegramUserService::class)->getCurrentUser());
        } catch (\Throwable) {
        }
    }

    private static function currentAccount(Nutgram $bot): ?Account
    {
        try {
            $telegramUserService = $bot->getContainer()->get(TelegramUserService::class);

            if (!$telegramUserService instanceof TelegramUserService) {
                return null;
            }

            // getCurrentUser() reads an uninitialised typed property when
            // RequestSubscriber never ran (CLI / non-webhook contexts) — that is an
            // Error, not a null, so it has to be caught rather than checked.
            $user = $telegramUserService->getCurrentUser();
            if (!$user) {
                return null;
            }

            return $telegramUserService->resolveAccount($user);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * «🗳 Відкрите голосування: 1 · 📝 Ваші заявки: 2» — what the counts on the old
     * buttons said, as one line (Иван, 07.12.2026). Only non-zero items; nothing at all
     * when both are zero or the reader has no flat. Votes are the ones this flat may vote
     * in; заявки are this flat's own that are not closed.
     *
     * Decoration: a failed count drops its item, never the screen.
     */
    private static function countersLine(Nutgram $bot, ?Account $account): string
    {
        if (!$account instanceof Account) {
            return '';
        }

        $items = [];

        try {
            $votes = $bot->getContainer()->get(BlockVoteService::class);
            $open = $votes instanceof BlockVoteService ? $votes->openVoteCount($account) : 0;

            if ($open > 0) {
                $items[] = sprintf('🗳 Відкрите голосування: <b>%d</b>', $open);
            }
        } catch (\Throwable) {
        }

        try {
            $complaints = $bot->getContainer()->get(ComplaintRepository::class);
            $mine = $complaints instanceof ComplaintRepository ? $complaints->countOpen($account) : 0;

            if ($mine > 0) {
                $items[] = sprintf('📝 Ваші заявки: <b>%d</b>', $mine);
            }
        } catch (\Throwable) {
        }

        return $items === [] ? '' : implode(' · ', $items) . "\n\n";
    }

    /**
     * The last line of «Головна»: where the sections went. The guard's post phone (a guard
     * id with no flat) keeps «Оберіть:» — its whole screen is the one button under it.
     */
    private static function menuPointer(Nutgram $bot, ?Account $account): string
    {
        return !$account instanceof Account && self::isGuard($bot)
            ? 'Оберіть:'
            : '📋 Усі розділи — у кнопці «Меню» ліворуч від поля введення.';
    }

    public static function homeButton(): InlineKeyboardButton
    {
        return InlineKeyboardButton::make('🏠 На головну', callback_data: self::MAIN_MENU_CALLBACK);
    }

    /**
     * «📅 Бронювання альтанки» — the one screen for everything about the pavilion: who is
     * in it now, booking, your own bookings, the history and the photo. Reached from the
     * main menu and from `/schedule`.
     *
     * «Хто зараз в альтанці» leads, because that is the sequence: look, then book. Same
     * gate as it always had — a confirmed resident or the guard.
     */
    public static function pavilionMenu(Nutgram $bot): void
    {
        $account = self::currentAccount($bot);
        $markup = InlineKeyboardMarkup::make();

        if ($account instanceof Account || self::isGuard($bot)) {
            $markup->addRow(InlineKeyboardButton::make(
                '🏛 Хто зараз в альтанці',
                callback_data: GuardCommand::MENU_CALLBACK,
            ));
        }

        $markup
            ->addRow(
                InlineKeyboardButton::make('📅 Забронювати', callback_data: 'schedule-pavilion'),
                InlineKeyboardButton::make('📋 Мої бронювання', callback_data: 'own-schedule'),
            )
            ->addRow(
                InlineKeyboardButton::make('📜 Історія бронювань', callback_data: 'booking-history'),
                InlineKeyboardButton::make('📸 Завантажити фото', callback_data: 'photo-upload-info'),
            )
            ->addRow(self::homeButton());

        $text = "📅 <b>Бронювання альтанки</b>\n\n"
            . "Дві альтанки, з 09:00 до 23:00. Після кожного бронювання — фото альтанки в бот.";

        if ($bot->isCallbackQuery()) {
            try {
                $bot->editMessageText(text: $text, parse_mode: ParseMode::HTML, reply_markup: $markup);

                return;
            } catch (\Throwable) {
                // fall through to a new message
            }
        }

        $bot->sendMessage(text: $text, parse_mode: ParseMode::HTML, reply_markup: $markup);
    }

    private static function mainMenuMarkup(Nutgram $bot, ?Account $account = null): InlineKeyboardMarkup
    {
        // The post's phone (a guard id with no flat of its own) gets the guard's menu and
        // nothing else (Иван, 15.11.2026).
        if (!$account instanceof Account && self::isGuard($bot)) {
            return self::guardMenuMarkup();
        }

        if (!$account instanceof Account && self::isCleaning($bot)) {
            return self::cleaningMenuMarkup();
        }

        // «Головна» is the info block only (Иван, 07.12.2026): a dozen buttons under it
        // that repeated the bot's slash menu were all anybody looked at, and the flat, the
        // debt and the contacts above them went unread. Every section is opened from the
        // menu (BotMenuUpdateCommand::MENU), /route and /car included. What stays here is a
        // linked guard's two tools and the phone button of somebody the bot does not know
        // yet: the hint above it says «кнопка нижче», and it is the step that opens the rest.
        // Usually that is nothing; Nutgram leaves the row list uninitialised until the first
        // addRow(), so it is set here for send() to be able to ask.
        $markup = InlineKeyboardMarkup::make();
        $markup->inline_keyboard = [];

        $phoneState = self::phoneState($bot, $account);

        if ($phoneState !== null && $phoneState !== ApprovePhoneCommand::STATE_CONFIRMED) {
            $markup->addRow(InlineKeyboardButton::make(
                ApprovePhoneCommand::menuLabel($phoneState),
                callback_data: ApprovePhoneCommand::MENU_CALLBACK,
            ));
        }

        // A guard who also lives here: his two tools are not in the residents' slash menu.
        if (self::isGuard($bot)) {
            $markup->addRow(InlineKeyboardButton::make(
                '🚗 Перевірити номер авто',
                callback_data: CarPlateCheck::START_CALLBACK,
            ));
            $markup->addRow(InlineKeyboardButton::make(
                '🔐 Вхід у панель',
                callback_data: GuardPanelLoginCommand::MENU_CALLBACK,
            ));
        }

        return $markup;
    }

    /**
     * The whole main menu of the post's phone: «🔐 Вхід у панель», nothing else.
     * Its slash menu is the same two lines — `bot:menu:update` pushes /start + /panel to
     * that chat alone (BotMenuUpdateCommand::GUARD_MENU).
     */
    public static function guardMenuMarkup(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            '🔐 Вхід у панель',
            callback_data: GuardPanelLoginCommand::MENU_CALLBACK,
        ));
    }

    /**
     * The cleaning crew's whole menu: «📷 Фотозвіт». «Головне» is /start and the
     * «🏠 На головну» button on the report screen.
     */
    public static function cleaningMenuMarkup(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            '📷 Фотозвіт',
            callback_data: CleaningReportCommand::MENU_CALLBACK,
        ));
    }

    /**
     * The guard is staff, not a resident: he has no особовий рахунок and the ordinary menu
     * would offer him booking, debts and a chat he is not part of. Resolved through the
     * container like the other two menu checks, and failing closed — a container that
     * cannot answer must not hand somebody the flat-by-flat board.
     */
    private static function isGuard(Nutgram $bot): bool
    {
        try {
            $guard = $bot->getContainer()->get(GuardService::class);
            $users = $bot->getContainer()->get(TelegramUserService::class);

            return $guard instanceof GuardService
                && $users instanceof TelegramUserService
                && $guard->isGuard($users->getCurrentUser());
        } catch (\Throwable) {
            return false;
        }
    }

    /** Cleaning crew without a flat (service_staff). Fails closed, like isGuard(). */
    private static function isCleaning(Nutgram $bot): bool
    {
        try {
            $staff = $bot->getContainer()->get(CleaningStaffService::class);
            $users = $bot->getContainer()->get(TelegramUserService::class);

            return $staff instanceof CleaningStaffService
                && $users instanceof TelegramUserService
                && $staff->isCleaning($users->getCurrentUser());
        } catch (\Throwable) {
            return false;
        }
    }

    /** Same shape and same fail-closed reading as isGuard(). */
    private static function isComplaintManager(Nutgram $bot): bool
    {
        try {
            $complaints = $bot->getContainer()->get(ComplaintService::class);
            $users = $bot->getContainer()->get(TelegramUserService::class);

            return $complaints instanceof ComplaintService
                && $users instanceof TelegramUserService
                && $complaints->isManager($users->getCurrentUser());
        } catch (\Throwable) {
            return false;
        }
    }

}
