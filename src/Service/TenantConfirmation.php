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
 * - **family** (same day): the same two questions about a member of the owner's family —
 *   «Так» links a new one as «Член сім'ї», «Ні» works as above. Silence costs a family member
 *   nothing once the object has an owner in the bot (Иван, 25.12.2026): the request stays
 *   pending, also after TENANT_NO_EXPIRY_BEFORE.
 */
class TenantConfirmation
{
    public const CALLBACK = 'tenant';
    public const TIMEOUT_HOURS = 24;

    private const MONTHS = ['січня', 'лютого', 'березня', 'квітня', 'травня', 'червня', 'липня', 'серпня', 'вересня', 'жовтня', 'листопада', 'грудня'];

    public const PROPOSED = 'proposed';
    public const NO_OWNER = 'no_owner';
    public const ALREADY_LINKED = 'already_linked';
    public const ALREADY_PENDING = 'already_pending';
    public const IS_OWNER = 'is_owner';
    public const NOT_LINKED = 'not_linked';
    public const WRONG_ROLE = 'wrong_role';
    public const ALREADY_ASKED = 'already_asked';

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
        private ?PersonDocumentService $documents = null,
        private string $tenantNoExpiryBefore = '',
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

    /** @return TenantRequest[] pending requests this owner was asked and has not answered */
    public function awaitingOwner(TelegramUser $owner): array
    {
        if ($owner->getRole() !== TelegramUser::ROLE_OWNER || $owner->getAccount() === null) {
            return [];
        }

        return array_values(array_filter(
            $this->requests->pendingAsked(),
            fn (TenantRequest $r): bool => in_array($owner->getId(), array_map(static fn (TelegramUser $u) => $u->getId(), $this->owners($r->getAccount())), true),
        ));
    }

    /** The ✅/❌ pair for a request; `$fromHome` brings the owner back to «Головна» after the press. */
    public static function buttons(TenantRequest $request, bool $fromHome = false, ?string $label = null): array
    {
        $suffix = $fromHome ? ':home' : '';
        $tail = $label !== null ? ' — ' . $label : '';

        return [
            InlineKeyboardButton::make('✅ Так' . $tail, callback_data: self::CALLBACK . ':yes:' . $request->getId() . $suffix),
            InlineKeyboardButton::make('❌ Ні' . $tail, callback_data: self::CALLBACK . ':no:' . $request->getId() . $suffix),
        ];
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

    public function propose(Nutgram $bot, TelegramUser $person, Account $account, string $admin, string $role = TelegramUser::ROLE_TENANT): string
    {
        $problem = $this->problem($person, $account);

        if ($problem !== null) {
            return $problem;
        }

        $kind = $role === TelegramUser::ROLE_FAMILY ? TenantRequest::KIND_FAMILY : TenantRequest::KIND_NEW;
        $request = new TenantRequest($person, $account, $kind, $admin);
        $this->em->persist($request);
        $this->em->flush();
        $this->record($request, $admin, 'запит на підтвердження ' . self::whom($request));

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

    /** Why a linked person cannot be rechecked, or null: only tenants and family, and only once. */
    public function recheckProblem(TelegramUser $person): ?string
    {
        return match (true) {
            $person->getAccount() === null => self::NOT_LINKED,
            !in_array($person->getRole(), [TelegramUser::ROLE_TENANT, TelegramUser::ROLE_FAMILY], true) => self::WRONG_ROLE,
            $this->requests->pendingFor($person) !== null => self::ALREADY_PENDING,
            $this->requests->wasRechecked($person) => self::ALREADY_ASKED,
            default => null,
        };
    }

    public function recheck(Nutgram $bot, TelegramUser $person, string $admin): string
    {
        $problem = $this->recheckProblem($person);

        if ($problem !== null) {
            return $problem;
        }

        $account = $person->getAccount();

        if ($this->owners($account) === []) {
            return self::NO_OWNER;
        }

        $kind = $person->getRole() === TelegramUser::ROLE_FAMILY ? TenantRequest::KIND_FAMILY_RECHECK : TenantRequest::KIND_RECHECK;
        $request = new TenantRequest($person, $account, $kind, $admin);
        $this->em->persist($request);
        $this->em->flush();
        $this->record($request, $admin, 'перевірка ' . self::whom($request) . ' власником');

        return $this->ask($bot, $request);
    }

    private function ask(Nutgram $bot, TenantRequest $request): string
    {
        $owners = $this->owners($request->getAccount());

        if ($owners === []) {
            $this->tellIvan($bot, sprintf(
                '%s чекає підтвердження, але в боті немає власника обʼєкта %s: %s. Запит лишається відкритим.',
                $request->isFamily() ? '👪 Член родини' : '🏠 Орендар',
                $request->getAccount()->getPlaceLabel(),
                self::who($request->getPerson()),
            ));

            return self::NO_OWNER;
        }

        $markup = InlineKeyboardMarkup::make()->addRow(...self::buttons($request));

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
            $until = $request->isFamily() ? null : $this->holdUntilLabel();
            $this->tell($bot, $request->getPerson(), sprintf(
                $request->isFamily()
                    ? '⏳ Ми надіслали власнику <b>%s</b> запит підтвердити, що ви член його родини. Щойно власник відповість, бот вам напише.'
                    : '⏳ Ми надіслали власнику <b>%s</b> запит підтвердити, що ви орендуєте цей обʼєкт. Щойно він відповість, бот вам напише.',
                self::esc($request->getAccount()->getPlaceLabel()),
            ) . ($until !== null ? sprintf(' Власник може підтвердити запит до %s включно.', $until) : ''));
        }

        return self::PROPOSED;
    }

    public static function question(TenantRequest $request): string
    {
        $place = self::esc($request->getAccount()->getPlaceLabel());

        if ($request->isFamily()) {
            return $request->isRecheck()
                ? sprintf("👪 <b>Підтвердіть члена родини</b>\n\n%s вказаний(а) в боті як член вашої родини в обʼєкті <b>%s</b>. Підтверджуєте?", self::who($request->getPerson(), true), $place)
                : sprintf("👪 <b>Підтвердіть члена родини</b>\n\n%s просить додати його/її як члена вашої родини до <b>%s</b>. Підтверджуєте?", self::who($request->getPerson(), true), $place);
        }

        return $request->isRecheck()
            ? sprintf("🏠 <b>Підтвердіть орендаря</b>\n\n%s вказаний(а) в боті як орендар вашого обʼєкта <b>%s</b>. Підтверджуєте, що ця людина зараз його орендує?", self::who($request->getPerson()), $place)
            : sprintf("🏠 <b>Підтвердіть орендаря</b>\n\n%s вказав(ла), що орендує ваш обʼєкт <b>%s</b>. Підтверджуєте?", self::who($request->getPerson()), $place);
    }

    /** «Поліна (+380 ** *** 37 59)» — the registry ПІБ when we have it, the number masked; @username on request. */
    public static function who(TelegramUser $person, bool $withUsername = false): string
    {
        $name = self::esc($person->getFullName() ?? $person->getDisplayName());
        $username = ltrim((string)$person->getUsername(), '@');

        if ($withUsername && $username !== '') {
            $name .= ' @' . self::esc($username);
        }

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

        // Linked early (holidays, 24.12.2026): the person already has the rights on this object
        // and the owner's answer only confirms or takes them back.
        $provisional = !$request->isRecheck() && self::linkedHere($request);

        if ($yes) {
            if (!$request->isRecheck() && !$provisional) {
                if ($person->getAccount() !== null) {
                    return 'Ця людина вже привʼязана до іншого обʼєкта — запит не застосовано.';
                }

                $person->setAccount($request->getAccount())->setRole($request->getRole());
            }

            $request->decide(TenantRequest::CONFIRMED, $owner);
            $this->em->flush();
            $this->record($request, $actor, 'власник підтвердив ' . self::whom($request));

            if ($provisional) {
                $this->tell($bot, $person, sprintf(
                    $request->isFamily() ? '✅ Власник підтвердив вас як члена родини в <b>%s</b>.' : '✅ Власник підтвердив, що ви орендуєте <b>%s</b>.',
                    self::esc($place),
                ));
            } elseif (!$request->isRecheck()) {
                $link = $this->invites?->personalLink($bot, $person);
                $this->tell($bot, $person, sprintf(
                    $request->isFamily()
                        ? '✅ Власник підтвердив вас як члена родини в <b>%s</b>. Тепер вам відкриті можливості мешканця ЖК — натисніть /start.'
                        : '✅ Власник підтвердив, що ви орендуєте <b>%s</b>. Тепер вам відкриті можливості мешканця ЖК — натисніть /start.',
                    self::esc($place),
                ) . ($link !== null ? "\n\nВхід до чату мешканців: <a href=\"" . self::esc($link) . '">приєднатися</a>' : ''));
            }

            return $request->isFamily() ? '✅ Дякуємо, члена родини підтверджено.' : '✅ Дякуємо, орендаря підтверджено.';
        }

        $request->decide(TenantRequest::REJECTED, $owner);
        $this->em->flush();
        $this->record($request, $actor, 'власник не підтвердив ' . self::whom($request));
        $what = self::notConfirmed($request);

        if ($request->isRecheck() || $provisional) {
            $this->unlinkFor($bot, $request, $what);
        } else {
            $this->tell($bot, $person, sprintf('❌ %s. Якщо це помилка — %s.', $what, OsbbContacts::VERIFY));
            $this->forgetDocuments($person, 'власник не підтвердив');
        }

        return '❌ Зрозуміло, запит відхилено.';
    }

    /**
     * Holidays (Ivan, 24.12.2026): nobody loses a new request for an owner's silence before
     * `TENANT_NO_EXPIRY_BEFORE` (Kyiv wall clock, default 2027-01-21 00:00). The requests stay
     * pending and the first run after that date drops whatever is still unanswered.
     */
    public function noExpiryBefore(): ?\DateTimeImmutable
    {
        if (trim($this->tenantNoExpiryBefore) === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($this->tenantNoExpiryBefore, new \DateTimeZone('Europe/Kyiv'));
        } catch (\Throwable) {
            $this->logger?->warning('TENANT_NO_EXPIRY_BEFORE is not a date', ['value' => $this->tenantNoExpiryBefore]);

            return null;
        }
    }

    public function isHeld(?\DateTimeInterface $now = null): bool
    {
        $until = $this->noExpiryBefore();

        return $until !== null && ($now ?? TenantRequest::now()) < $until;
    }

    /** «20 січня 2027» — the last day an owner surely can answer, while the hold lasts. */
    public function holdUntilLabel(?\DateTimeInterface $now = null): ?string
    {
        if (!$this->isHeld($now)) {
            return null;
        }

        $last = $this->noExpiryBefore()->modify('-1 minute');

        return sprintf('%d %s %s', (int)$last->format('j'), self::MONTHS[(int)$last->format('n') - 1], $last->format('Y'));
    }

    /** Whether the hold date is set and already behind us: from then on silence costs the rights. */
    public function holdIsOver(?\DateTimeInterface $now = null): bool
    {
        return $this->noExpiryBefore() !== null && !$this->isHeld($now);
    }

    /**
     * - new / family: expire after 24 h of silence (not during the hold); a person linked early
     *   to that object is unlinked.
     * - recheck: during the hold (or with no hold set) listed for Ivan once; once the hold date
     *   is over, unlinked — the owner did not confirm by then (Ivan, 24.12.2026).
     * - In the first hour after the hold date Ivan gets the tenants nobody could be asked about.
     * - A request that waited for an owner is asked as soon as the object has one in the bot,
     *   whatever linked him (panel, resident:link, set-role, owner group) — 09:00–21:00 Kyiv.
     *
     * @return array{expired: int, unanswered: int, held: int, unlinked: int, asked: int}
     */
    public function expire(Nutgram $bot, ?\DateTimeInterface $now = null, bool $dryRun = false): array
    {
        $before = \DateTime::createFromInterface($now ?? TenantRequest::now())->modify('-' . self::TIMEOUT_HOURS . ' hours');
        $expired = $this->withoutOwnedFamily($this->requests->askedBefore([TenantRequest::KIND_NEW, TenantRequest::KIND_FAMILY], $before));
        $held = 0;

        if ($this->isHeld($now)) {
            $held = count($expired);
            $expired = [];
        }

        $recheckKinds = [TenantRequest::KIND_RECHECK, TenantRequest::KIND_FAMILY_RECHECK];
        $over = $this->holdIsOver($now);
        $unanswered = $over ? [] : $this->requests->askedBefore($recheckKinds, $before);
        $dropped = $over ? $this->withoutOwnedFamily($this->requests->askedBefore($recheckKinds, $before, false)) : [];

        $askable = self::isDaytime($now) ? array_values(array_filter($this->requests->neverAsked(), fn (TenantRequest $r): bool => $this->owners($r->getAccount()) !== [])) : [];

        if ($dryRun) {
            return ['expired' => count($expired), 'unanswered' => count($unanswered), 'held' => $held, 'unlinked' => count($dropped), 'asked' => count($askable)];
        }

        foreach ($askable as $request) {
            $this->record($request, 'bot', 'зʼявився власник у боті — запит надіслано');
            $this->ask($bot, $request);
        }

        foreach ($dropped as $request) {
            $request->decide(TenantRequest::EXPIRED, null);
            $this->em->flush();
            $this->record($request, 'bot', 'власник не підтвердив до ' . $this->noExpiryBefore()->format('d.m.Y') . ' — відвʼязано');
            $this->unlinkFor($bot, $request, self::notConfirmed($request));
        }

        if ($dropped !== []) {
            $lines = array_map(static fn (TenantRequest $r): string => '• ' . $r->getAccount()->getPlaceLabel() . ' — ' . self::who($r->getPerson()) . ($r->isFamily() ? ' (член родини)' : ' (орендар)'), $dropped);
            $this->tellIvan($bot, "🏠 Власники не підтвердили цих людей — їх відвʼязано:\n" . implode("\n", $lines));
        }

        if ($over && $this->firstHourAfterHold($now)) {
            $noOwner = array_filter($this->uncheckedTenants(), fn (TelegramUser $u): bool => $this->owners($u->getAccount()) === []);
            $left = array_map(static fn (TelegramUser $u): string => '• ' . $u->getAccount()->getPlaceLabel() . ' — ' . self::who($u), $noOwner);

            // Linked early on an object that still has nobody to ask: they stay, Ivan sees them.
            foreach ($this->requests->neverAsked() as $r) {
                if (self::linkedHere($r) && $this->owners($r->getAccount()) === []) {
                    $left[] = '• ' . $r->getAccount()->getPlaceLabel() . ' — ' . self::who($r->getPerson()) . ($r->isFamily() ? ' (член родини, запит чекає власника)' : ' (запит чекає власника)');
                }
            }

            if ($left !== []) {
                $this->tellIvan($bot, "🏠 Орендарі без запиту власнику (власника в боті немає) — лишаються привʼязаними:\n" . implode("\n", $left));
            }
        }

        foreach ($expired as $request) {
            $request->decide(TenantRequest::EXPIRED, null);
            $this->em->flush();
            $this->record($request, 'bot', 'власник не відповів за добу — запит знято');
            $place = $request->getAccount()->getPlaceLabel();

            if (self::linkedHere($request)) {
                $this->unlinkFor($bot, $request, self::notConfirmed($request));
                $this->tellIvan($bot, sprintf('⌛ Власник %s не підтвердив %s — відвʼязано: %s.', $place, self::whom($request), self::who($request->getPerson())));

                continue;
            }

            $this->tell($bot, $request->getPerson(), $request->isFamily()
                ? sprintf('⌛ Власник не підтвердив вас як члена родини в <b>%s</b> — запит знято. Якщо ви член родини власника — %s.', self::esc($place), OsbbContacts::VERIFY)
                : sprintf('⌛ Власник не підтвердив оренду <b>%s</b> — запит знято. Якщо ви орендуєте цей обʼєкт — %s.', self::esc($place), OsbbContacts::VERIFY));
            $this->tellIvan($bot, sprintf('⌛ Власник %s не відповів за добу — запит %s знято: %s.', $place, self::whom($request), self::who($request->getPerson())));
            $this->forgetDocuments($request->getPerson(), 'власник не відповів за добу');
        }

        if ($unanswered !== []) {
            $lines = array_map(static fn (TenantRequest $r): string => '• ' . $r->getAccount()->getPlaceLabel() . ' — ' . self::who($r->getPerson()) . ($r->isFamily() ? ' (член родини)' : ' (орендар)'), $unanswered);
            $this->tellIvan($bot, "🏠 Власники не відповіли за добу про цих людей (лишаються привʼязаними):\n" . implode("\n", $lines));

            foreach ($unanswered as $request) {
                $request->markReported();
            }

            $this->em->flush();
        }

        return ['expired' => count($expired), 'unanswered' => count($unanswered), 'held' => $held, 'unlinked' => count($dropped), 'asked' => count($askable)];
    }

    /**
     * Family requests on an object with an owner in the bot never run out.
     *
     * @param TenantRequest[] $requests
     *
     * @return TenantRequest[]
     */
    private function withoutOwnedFamily(array $requests): array
    {
        return array_values(array_filter($requests, fn (TenantRequest $r): bool => !$r->isFamily() || $this->owners($r->getAccount()) === []));
    }

    /**
     * An owner who answered outside the bot (a DM): Ivan records the answer, nobody gets a message.
     *
     * @return string what was done, or why not
     */
    public function confirmByOwnerReply(int $requestId, string $note, string $admin, bool $dryRun = false): string
    {
        $request = $this->requests->find($requestId);

        if (!$request instanceof TenantRequest) {
            return sprintf('Запиту #%d немає.', $requestId);
        }

        if (!$request->isPending()) {
            return sprintf('Запит #%d уже вирішено (%s).', $requestId, $request->getStatus());
        }

        $person = $request->getPerson();
        $link = !$request->isRecheck() && !self::linkedHere($request);

        if ($link && $person->getAccount() !== null) {
            return sprintf('Запит #%d: людина вже привʼязана до іншого обʼєкта — не застосовано.', $requestId);
        }

        $owners = $this->owners($request->getAccount());
        $summary = sprintf(
            '#%d %s: %s %s підтверджено%s',
            $requestId,
            $request->getAccount()->getPlaceLabel(),
            self::whom($request),
            html_entity_decode(strip_tags(self::who($person)), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $link ? ' і привʼязано' : '',
        );

        if ($dryRun) {
            return '[dry run] ' . $summary;
        }

        if ($link) {
            $person->setAccount($request->getAccount())->setRole($request->getRole());
        }

        $request->decide(TenantRequest::CONFIRMED, count($owners) === 1 ? $owners[0] : null);
        $this->em->flush();
        $this->record($request, $admin, 'власник підтвердив у ЛС: ' . $note);

        return $summary;
    }

    /** Owners are not woken: a waiting request goes out between 09:00 and 21:00 Kyiv. */
    private static function isDaytime(?\DateTimeInterface $now): bool
    {
        $hour = (int)\DateTime::createFromInterface($now ?? TenantRequest::now())->setTimezone(new \DateTimeZone('Europe/Kyiv'))->format('G');

        return $hour >= 9 && $hour < 21;
    }

    /** The hourly cron's single run inside [hold date, +1 h). */
    private function firstHourAfterHold(?\DateTimeInterface $now): bool
    {
        $until = $this->noExpiryBefore();

        return $until !== null && ($now ?? TenantRequest::now()) < $until->modify('+1 hour');
    }

    /** The person is linked to the very object the request is about. */
    private static function linkedHere(TenantRequest $request): bool
    {
        $account = $request->getPerson()->getAccount();

        return $account !== null && $account->getId() === $request->getAccount()->getId();
    }

    private static function notConfirmed(TenantRequest $request): string
    {
        $place = self::esc($request->getAccount()->getPlaceLabel());

        return $request->isFamily()
            ? sprintf('Власник не підтвердив вас як члена родини в <b>%s</b>', $place)
            : sprintf('Власник не підтвердив, що ви орендуєте <b>%s</b>', $place);
    }

    /** Off the object the owner did not confirm (documents go with the unlink). */
    private function unlinkFor(Nutgram $bot, TenantRequest $request, string $what): void
    {
        $person = $request->getPerson();

        if (!self::linkedHere($request)) {
            return;
        }

        $kicked = $this->unlink->unlink($bot, $person, $request->isFamily() ? 'власник не підтвердив члена родини' : 'власник не підтвердив оренду');

        if (!$kicked) {
            $this->tell($bot, $person, sprintf('ℹ️ %s, тому вас відвʼязано. Якщо це помилка — %s.', $what, OsbbContacts::VERIFY));
        }
    }

    /** A declined or expired new request leaves the person unlinked: their documents go too. */
    private function forgetDocuments(TelegramUser $person, string $why): void
    {
        if ($person->getAccount() !== null || $this->requests->pendingFor($person) !== null) {
            return;
        }

        try {
            $this->documents?->purgeFor($person, 'bot', $why);
        } catch (\Throwable $t) {
            $this->logger?->warning('person documents not purged', ['user_id' => $person->getId(), 'error' => $t->getMessage()]);
        }
    }

    /** «орендаря» / «члена родини» */
    private static function whom(TenantRequest $request): string
    {
        return $request->isFamily() ? 'члена родини' : 'орендаря';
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
