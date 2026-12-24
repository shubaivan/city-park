<?php

namespace App\Service;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Entity\TenantRequest;
use App\Repository\AccountRepository;
use App\Repository\TelegramUserRepository;
use App\Repository\TenantRequestRepository;
use App\Service\ActionLog\AdminActionJournal;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The owner confirms the tenant (Иван, 24.12.2026). We identify the person (passport) and
 * name the object; the owners of that object — role «Власник», on it or in its owner
 * group — get «… орендує ваш об'єкт. Підтверджуєте?» with ✅/❌ in the bot.
 *
 * - **new**: the person stays unlinked until «Так» (then: linked, role орендар, a chat link).
 *   «Ні» or 24 h of silence drops the request and tells the person; silence also tells Ivan.
 * - **recheck**: a tenant linked before this existed. «Так» confirms, «Ні» unlinks, silence
 *   changes nothing and is listed for Ivan.
 * - An object with no owner in the bot: nobody is asked, Ivan is told, the request waits.
 */
class TenantConfirmation
{
    public const CALLBACK = 'tenant';
    public const TIMEOUT_HOURS = 24;

    public const PROPOSED = 'proposed';
    public const NO_OWNER = 'no_owner';
    public const ALREADY_LINKED = 'already_linked';
    public const ALREADY_PENDING = 'already_pending';
    public const IS_OWNER = 'is_owner';

    public function __construct(
        private EntityManagerInterface $em,
        private TenantRequestRepository $requests,
        private TelegramUserRepository $users,
        private AccountRepository $accounts,
        private AdminActionJournal $journal,
        private AdminTelegramChats $adminChats,
        private ResidentUnlink $unlink,
        private ?ResidentChatInvites $invites = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** @return TelegramUser[] owners in the bot of this object or its owner group */
    public function owners(Account $account): array
    {
        $ids = array_map(static fn (Account $a): int => (int)$a->getId(), $this->accounts->findGroupSiblings($account));

        return array_values(array_filter(
            $this->users->linkedTo($ids === [] ? [(int)$account->getId()] : $ids),
            static fn (TelegramUser $u): bool => $u->getRole() === TelegramUser::ROLE_OWNER,
        ));
    }

    /** Why this person cannot be proposed for this object, or null. */
    public function problem(TelegramUser $person, Account $account): ?string
    {
        return match (true) {
            $person->getAccount() !== null => self::ALREADY_LINKED,
            $this->requests->pendingFor($person) !== null => self::ALREADY_PENDING,
            default => null,
        };
    }

    public function propose(Nutgram $bot, TelegramUser $person, Account $account, string $admin): string
    {
        $problem = $this->problem($person, $account);

        if ($problem !== null) {
            return $problem;
        }

        $request = new TenantRequest($person, $account, TenantRequest::KIND_NEW, $admin);
        $this->em->persist($request);
        $this->em->flush();
        $this->record($request, $admin, 'запит на підтвердження орендаря');

        return $this->ask($bot, $request);
    }

    /** @return TelegramUser[] linked tenants whose owner was never asked about them */
    public function uncheckedTenants(): array
    {
        return array_values(array_filter(
            $this->users->findBy(['role' => TelegramUser::ROLE_TENANT]),
            fn (TelegramUser $u): bool => $u->getAccount() !== null && !$this->requests->wasRechecked($u),
        ));
    }

    public function recheck(Nutgram $bot, TelegramUser $tenant, string $admin): string
    {
        $account = $tenant->getAccount();

        if ($account === null || $tenant->getRole() !== TelegramUser::ROLE_TENANT) {
            return self::ALREADY_LINKED;
        }

        if ($this->owners($account) === []) {
            return self::NO_OWNER;
        }

        $request = new TenantRequest($tenant, $account, TenantRequest::KIND_RECHECK, $admin);
        $this->em->persist($request);
        $this->em->flush();
        $this->record($request, $admin, 'перевірка орендаря власником');

        return $this->ask($bot, $request);
    }

    private function ask(Nutgram $bot, TenantRequest $request): string
    {
        $owners = $this->owners($request->getAccount());

        if ($owners === []) {
            $this->tellIvan($bot, sprintf(
                '🏠 Орендар чекає підтвердження, але в боті немає власника обʼєкта %s: %s. Запит лишається відкритим.',
                $request->getAccount()->getPlaceLabel(),
                self::who($request->getPerson()),
            ));

            return self::NO_OWNER;
        }

        $markup = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('✅ Так', callback_data: self::CALLBACK . ':yes:' . $request->getId()),
            InlineKeyboardButton::make('❌ Ні', callback_data: self::CALLBACK . ':no:' . $request->getId()),
        );

        foreach ($owners as $owner) {
            try {
                $bot->sendMessage(text: self::question($request), chat_id: (int)$owner->getChatId(), parse_mode: ParseMode::HTML, reply_markup: $markup);
            } catch (\Throwable $t) {
                $this->logger?->warning('tenant question not delivered', ['owner' => $owner->getId(), 'error' => $t->getMessage()]);
            }
        }

        $request->markAsked();
        $this->em->flush();

        if (!$request->isRecheck()) {
            $this->tell($bot, $request->getPerson(), sprintf(
                '⏳ Ми надіслали власнику <b>%s</b> запит підтвердити, що ви орендуєте цей обʼєкт. Щойно він відповість, бот вам напише.',
                self::esc($request->getAccount()->getPlaceLabel()),
            ));
        }

        return self::PROPOSED;
    }

    public static function question(TenantRequest $request): string
    {
        $place = self::esc($request->getAccount()->getPlaceLabel());

        return $request->isRecheck()
            ? sprintf("🏠 <b>Підтвердіть орендаря</b>\n\n%s вказаний(а) в боті як орендар вашого обʼєкта <b>%s</b>. Підтверджуєте, що ця людина зараз його орендує?", self::who($request->getPerson()), $place)
            : sprintf("🏠 <b>Підтвердіть орендаря</b>\n\n%s вказав(ла), що орендує ваш обʼєкт <b>%s</b>. Підтверджуєте?", self::who($request->getPerson()), $place);
    }

    /** «Поліна (+380 ** *** 37 59)» — the registry ПІБ when we have it, the number masked. */
    public static function who(TelegramUser $person): string
    {
        $name = self::esc($person->getFullName() ?? $person->getDisplayName());
        $digits = preg_replace('/\D/', '', (string)$person->getPhoneNumber()) ?? '';

        return strlen($digits) >= 4
            ? sprintf('%s (+380 ** *** %s %s)', $name, substr($digits, -4, 2), substr($digits, -2))
            : $name;
    }

    /** @return string the answer for the owner who pressed */
    public function decide(Nutgram $bot, int $requestId, TelegramUser $owner, bool $yes): string
    {
        $request = $this->requests->find($requestId);

        if (!$request instanceof TenantRequest || !$request->isPending()) {
            return 'Цей запит уже вирішено.';
        }

        if (!in_array($owner->getId(), array_map(static fn (TelegramUser $u) => $u->getId(), $this->owners($request->getAccount())), true)) {
            return 'Підтвердити може лише власник цього обʼєкта.';
        }

        $person = $request->getPerson();
        $place = $request->getAccount()->getPlaceLabel();
        $actor = 'bot:' . $owner->getTelegramId();

        if ($yes) {
            if (!$request->isRecheck()) {
                if ($person->getAccount() !== null) {
                    return 'Ця людина вже привʼязана до іншого обʼєкта — запит не застосовано.';
                }

                $person->setAccount($request->getAccount())->setRole(TelegramUser::ROLE_TENANT);
            }

            $request->decide(TenantRequest::CONFIRMED, $owner);
            $this->em->flush();
            $this->record($request, $actor, 'власник підтвердив орендаря');

            if (!$request->isRecheck()) {
                $link = $this->invites?->personalLink($bot, $person);
                $this->tell($bot, $person, sprintf('✅ Власник підтвердив, що ви орендуєте <b>%s</b>. Тепер вам відкриті можливості мешканця ЖК — натисніть /start.', self::esc($place))
                    . ($link !== null ? "\n\nВхід до чату мешканців: <a href=\"" . self::esc($link) . '">приєднатися</a>' : ''));
            }

            return '✅ Дякуємо, орендаря підтверджено.';
        }

        $request->decide(TenantRequest::REJECTED, $owner);
        $this->em->flush();
        $this->record($request, $actor, 'власник не підтвердив орендаря');

        if ($request->isRecheck()) {
            $kicked = $person->getAccount() !== null && $this->unlink->unlink($bot, $person, 'власник не підтвердив оренду');

            if (!$kicked) {
                $this->tell($bot, $person, sprintf('ℹ️ Власник не підтвердив, що ви орендуєте <b>%s</b>, тому вас відвʼязано. Якщо це помилка — %s.', self::esc($place), OsbbContacts::VERIFY));
            }
        } else {
            $this->tell($bot, $person, sprintf('❌ Власник не підтвердив, що ви орендуєте <b>%s</b>. Якщо це помилка — %s.', self::esc($place), OsbbContacts::VERIFY));
        }

        return '❌ Зрозуміло, запит відхилено.';
    }

    /** @return array{expired: int, unanswered: int} */
    public function expire(Nutgram $bot, ?\DateTimeInterface $now = null): array
    {
        $before = \DateTime::createFromInterface($now ?? TenantRequest::now())->modify('-' . self::TIMEOUT_HOURS . ' hours');
        $expired = $this->requests->askedBefore(TenantRequest::KIND_NEW, $before);

        foreach ($expired as $request) {
            $request->decide(TenantRequest::EXPIRED, null);
            $this->em->flush();
            $this->record($request, 'bot', 'власник не відповів за добу — запит знято');
            $place = $request->getAccount()->getPlaceLabel();
            $this->tell($bot, $request->getPerson(), sprintf('⌛ Власник не підтвердив оренду <b>%s</b> протягом доби — запит знято. Якщо ви орендуєте цей обʼєкт — %s.', self::esc($place), OsbbContacts::VERIFY));
            $this->tellIvan($bot, sprintf('⌛ Власник %s не відповів за добу — запит орендаря знято: %s.', $place, self::who($request->getPerson())));
        }

        $unanswered = $this->requests->askedBefore(TenantRequest::KIND_RECHECK, $before);

        if ($unanswered !== []) {
            $lines = array_map(static fn (TenantRequest $r): string => '• ' . $r->getAccount()->getPlaceLabel() . ' — ' . self::who($r->getPerson()), $unanswered);
            $this->tellIvan($bot, "🏠 Власники не відповіли за добу про цих орендарів (лишаються привʼязаними):\n" . implode("\n", $lines));

            foreach ($unanswered as $request) {
                $request->markReported();
            }

            $this->em->flush();
        }

        return ['expired' => count($expired), 'unanswered' => count($unanswered)];
    }

    private function record(TenantRequest $request, string $actor, string $what): void
    {
        $this->journal->record([
            'actor' => $actor,
            'kind' => 'manual',
            'summary' => sprintf('%s: %s — %s', $request->getAccount()->getPlaceLabel(), $what, html_entity_decode(strip_tags(self::who($request->getPerson())), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            'target_type' => 'tenant_request',
            'target_id' => $request->getId(),
            'account_id' => $request->getAccount()->getId(),
            'user_id' => $request->getPerson()->getId(),
        ]);
    }

    private function tell(Nutgram $bot, TelegramUser $person, string $text): void
    {
        try {
            $bot->sendMessage(text: $text, chat_id: (int)$person->getChatId(), parse_mode: ParseMode::HTML, disable_web_page_preview: true);
        } catch (\Throwable $t) {
            $this->logger?->info('tenant notice not delivered', ['user_id' => $person->getId(), 'error' => $t->getMessage()]);
        }
    }

    private function tellIvan(Nutgram $bot, string $text): void
    {
        $chat = $this->adminChats->chatFor('main_admin');

        if ($chat === null) {
            $this->logger?->warning('tenant: no main_admin chat in ADMIN_TELEGRAM_CHATS', ['text' => $text]);

            return;
        }

        try {
            $bot->sendMessage(text: html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'), chat_id: $chat);
        } catch (\Throwable $t) {
            $this->logger?->warning('tenant: admin notice not delivered: ' . $t->getMessage());
        }
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
