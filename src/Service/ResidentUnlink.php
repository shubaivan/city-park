<?php

namespace App\Service;

use App\Entity\Account;
use App\Entity\TelegramUser;
use App\Repository\TelegramUserRepository;
use App\Service\ActionLog\AdminActionJournal;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use SergiX44\Nutgram\Nutgram;

/**
 * Take a person off their особовий рахунок — from the panel, or by the owner in the bot.
 *
 * Three things, or the unlink does not hold:
 *
 * - **The link itself.** The row stays (bookings, complaints and history keep their
 *   author); only the account goes.
 * - **Their phone in «Родичі» of that account.** `resolveAccount()` links anybody whose
 *   number a resident of the account lists there, so leaving it would link them straight
 *   back on their next tap — or in the nightly chat sweep, which asks the same question.
 * - **Their documents** (passport, contract): deleted, they are kept only while linked.
 * - **The residents' chat, right away.** Kick (ban + unban): they may ask again and the gate
 *   lets them in only if somebody links them again.
 *
 * Adding a person stays the accountant's: nothing here links anybody.
 */
class ResidentUnlink
{
    /** To somebody taken off at the owner's word who was not in the chat to be told there. */
    public const OWNER_NOTICE = 'ℹ️ Власник відвʼязав вас від обʼєкта %s. Якщо це помилка — ' . OsbbContacts::VERIFY . '.';

    public function __construct(
        private EntityManagerInterface $em,
        private TelegramUserRepository $users,
        private ResidentChatService $residentChat,
        private AdminActionJournal $journal,
        private LoggerInterface $chatLogger,
        private ?PersonDocumentService $documents = null,
    ) {
    }

    /** @return bool whether they were removed from the residents' chat */
    public function unlink(Nutgram $bot, TelegramUser $person, string $why): bool
    {
        $from = $person->getAccount();

        if (!$from instanceof Account) {
            return false;
        }

        $person->setAccount(null);
        $this->forgetPhone($person, $from);
        $this->em->flush();

        $this->journal->record([
            'summary' => sprintf('%s: %s — відвʼязано (%s)', $from->getPlaceLabel(), $person->getDisplayName(), $why),
            'target_type' => 'telegram_user',
            'target_id' => $person->getId(),
            'account_id' => $from->getId(),
            'user_id' => $person->getId(),
        ]);

        // Passport / contract are kept only while somebody is linked (one link per person).
        try {
            $this->documents?->purgeFor($person, 'bot', 'відвʼязано від обʼєкта');
        } catch (\Throwable $t) {
            $this->chatLogger->warning('person documents not purged on unlink', ['user_id' => $person->getId(), 'error' => $t->getMessage()]);
        }

        return $this->removeFromChat($bot, $person, $why);
    }

    private function forgetPhone(TelegramUser $person, Account $from): void
    {
        $key = PhoneKey::of($person->getPhoneNumber());

        if ($key === '') {
            return;
        }

        foreach ($this->users->linkedTo([(int)$from->getId()]) as $holder) {
            $phones = $holder->getAdditionalPhones();
            $kept = array_values(array_filter(
                $phones,
                static fn ($entry): bool => !is_array($entry) || PhoneKey::of((string)($entry['property_value'] ?? '')) !== $key,
            ));

            if (count($kept) !== count($phones)) {
                $holder->setAdditionalPhones($kept);
            }
        }
    }

    private function removeFromChat(Nutgram $bot, TelegramUser $person, string $why): bool
    {
        if ($this->residentChat->isMember($bot, $person) !== true) {
            return false;
        }

        try {
            $this->residentChat->moderate($bot, $person, ResidentChatService::MODERATION_KICK, $why, 'unlink');
            $this->residentChat->tellAboutModeration($bot, $person, ResidentChatService::MODERATION_KICK, $why);

            return true;
        } catch (\Throwable $t) {
            $this->chatLogger->error('unlink: chat kick failed: ' . $t->getMessage(), ['user_id' => $person->getId()]);

            return false;
        }
    }
}
